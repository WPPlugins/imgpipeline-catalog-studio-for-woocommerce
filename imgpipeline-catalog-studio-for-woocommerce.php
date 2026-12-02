<?php
/**
 * Plugin Name: ImgPipeline Catalog Studio for WooCommerce
 * Plugin URI: https://imgpipeline.com/tools/woocommerce-catalog-studio
 * Description: Local WooCommerce product photo auditor plus 1-click 2048x2048 1:1 studio cutouts, product-context SEO alt text, and non-destructive Undo.
 * Version: 1.0.0
 * Author: CodeWays
 * Author URI: https://imgpipeline.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: imgpipeline-catalog-studio-for-woocommerce
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'IPCS_VERSION' ) ) {
	define( 'IPCS_VERSION', '1.0.0' );
}
if ( ! defined( 'IPCS_PLUGIN_FILE' ) ) {
	define( 'IPCS_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'IPCS_PLUGIN_DIR' ) ) {
	define( 'IPCS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'IPCS_PLUGIN_URL' ) ) {
	define( 'IPCS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'IPCS_PLUGIN_BASENAME' ) ) {
	define( 'IPCS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}
if ( ! defined( 'IPCS_API_BASE' ) ) {
	define( 'IPCS_API_BASE', 'https://api.imgpipeline.com/api/woocommerce/' );
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

if ( ! class_exists( 'IPCS_Plugin' ) ) {

	/**
	 * Main ImgPipeline Catalog Studio for WooCommerce plugin bootstrapper.
	 */
	final class IPCS_Plugin {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_Plugin|null
		 */
		private static $instance = null;

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_Plugin
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Returns default plugin studio settings (Auto-Pilot strictly OFF by default).
		 *
		 * @return array
		 */
		public static function get_default_settings() {
			return array(
				'background_hex'       => '#FFFFFF',
				'padding_pct'          => 8,
				'output_format'        => 'webp',
				'output_size'          => 2048,
				'add_shadow'           => 1,
				'fix_lighting'         => 0,
				'apply_seo_alt'        => 1,
				'apply_seo_filename'   => 1,
				'apply_gallery_images' => 0,
				'autopilot_enabled'    => 0,
			);
		}

		/**
		 * Returns merged saved plugin settings.
		 *
		 * @return array
		 */
		public static function get_settings() {
			$defaults = self::get_default_settings();
			$saved    = get_option( 'ipcs_settings', array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}
			return wp_parse_args( $saved, $defaults );
		}

		/**
		 * Sanitizes a hex color string and guarantees uppercase #RRGGBB format.
		 *
		 * @param string $raw      Raw hex input.
		 * @param string $fallback Fallback hex color.
		 * @return string
		 */
		public static function sanitize_hex( $raw, $fallback = '#FFFFFF' ) {
			$clean = sanitize_hex_color( trim( (string) $raw ) );
			return $clean ? strtoupper( $clean ) : $fallback;
		}

		/**
		 * Sanitizes all plugin studio settings prior to persistence.
		 *
		 * @param array $input Raw settings input.
		 * @return array
		 */
		public static function sanitize_settings( $input ) {
			if ( ! is_array( $input ) ) {
				return self::get_settings();
			}

			$allowed_formats = array( 'webp', 'png', 'jpeg' );
			$allowed_sizes   = array( 1024, 1536, 2048 );

			$bg_hex = isset( $input['background_hex'] )
				? self::sanitize_hex( $input['background_hex'], '#FFFFFF' )
				: '#FFFFFF';

			$padding = isset( $input['padding_pct'] ) ? absint( $input['padding_pct'] ) : 8;
			if ( $padding > 35 ) {
				$padding = 8;
			}

			$format = isset( $input['output_format'] ) ? strtolower( sanitize_key( (string) $input['output_format'] ) ) : 'webp';
			if ( ! in_array( $format, $allowed_formats, true ) ) {
				$format = 'webp';
			}

			$size = isset( $input['output_size'] ) ? absint( $input['output_size'] ) : 2048;
			if ( ! in_array( $size, $allowed_sizes, true ) ) {
				$size = 2048;
			}

			return array(
				'background_hex'       => $bg_hex,
				'padding_pct'          => $padding,
				'output_format'        => $format,
				'output_size'          => $size,
				'add_shadow'           => ! empty( $input['add_shadow'] ) ? 1 : 0,
				'fix_lighting'         => ! empty( $input['fix_lighting'] ) ? 1 : 0,
				'apply_seo_alt'        => ! empty( $input['apply_seo_alt'] ) ? 1 : 0,
				'apply_seo_filename'   => ! empty( $input['apply_seo_filename'] ) ? 1 : 0,
				'apply_gallery_images' => ! empty( $input['apply_gallery_images'] ) ? 1 : 0,
				'autopilot_enabled'    => ! empty( $input['autopilot_enabled'] ) ? 1 : 0,
			);
		}

		/**
		 * Constructor.
		 */
		private function __construct() {
			add_filter( 'plugin_action_links_' . IPCS_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );

			if ( ! class_exists( 'WooCommerce' ) ) {
				add_action( 'admin_notices', array( $this, 'render_missing_woocommerce_notice' ) );
				return;
			}

			$this->load_dependencies();
			$this->init_components();
		}

		/**
		 * Loads all plugin class files.
		 */
		private function load_dependencies() {
			$files = array(
				'includes/class-ipcs-audit.php',
				'includes/class-ipcs-api.php',
				'includes/class-ipcs-processor.php',
				'includes/class-ipcs-autopilot.php',
				'includes/class-ipcs-admin.php',
			);

			foreach ( $files as $file ) {
				$path = IPCS_PLUGIN_DIR . $file;
				if ( file_exists( $path ) ) {
					require_once $path;
				}
			}
		}

		/**
		 * Initializes core plugin components.
		 */
		private function init_components() {
			if ( class_exists( 'IPCS_Audit' ) ) {
				IPCS_Audit::get_instance();
			}
			if ( class_exists( 'IPCS_API' ) ) {
				IPCS_API::get_instance();
			}
			if ( class_exists( 'IPCS_Processor' ) ) {
				IPCS_Processor::get_instance();
			}
			if ( class_exists( 'IPCS_Autopilot' ) ) {
				IPCS_Autopilot::get_instance();
			}
			if ( is_admin() && class_exists( 'IPCS_Admin' ) ) {
				IPCS_Admin::get_instance();
			}
		}

		/**
		 * Renders a graceful notice when WooCommerce is not installed or active.
		 */
		public function render_missing_woocommerce_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'ImgPipeline Catalog Studio for WooCommerce:', 'imgpipeline-catalog-studio-for-woocommerce' ),
				esc_html__( 'WooCommerce must be installed and active to audit and optimize product images.', 'imgpipeline-catalog-studio-for-woocommerce' )
			);
		}

		/**
		 * Adds a direct shortcut to WooCommerce -> ImgPipeline Studio on the Plugins screen.
		 *
		 * @param array $links Existing action links.
		 * @return array
		 */
		public function add_plugin_action_links( $links ) {
			if ( class_exists( 'WooCommerce' ) ) {
				$studio_url = admin_url( 'admin.php?page=imgpipeline-catalog-studio' );
				$studio_btn = '<a href="' . esc_url( $studio_url ) . '">' . esc_html__( 'Open Studio', 'imgpipeline-catalog-studio-for-woocommerce' ) . '</a>';
				array_unshift( $links, $studio_btn );
			}
			return $links;
		}
	}

	add_action(
		'plugins_loaded',
		function () {
			IPCS_Plugin::get_instance();
		},
		20
	);
}
