<?php
/**
 * WordPress Admin Interface, Product Metabox & AJAX Controller for ImgPipeline Catalog Studio.
 *
 * Registers WooCommerce -> ImgPipeline Studio, renders the 100% local Catalog
 * Health Audit dashboard, custom accessible studio configuration controls,
 * opt-in Auto-Pilot settings, optional Stripe credit packs, and the per-product
 * WooCommerce Edit Product metabox.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IPCS_Admin' ) ) {

	/**
	 * Admin screens, metaboxes, settings registration, and AJAX endpoints.
	 */
	class IPCS_Admin {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_Admin|null
		 */
		private static $instance = null;

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_Admin
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 */
		private function __construct() {
			add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			add_action( 'add_meta_boxes', array( $this, 'register_product_metabox' ) );

			add_action( 'wp_ajax_ipcs_connect_site', array( $this, 'ajax_connect_site' ) );
			add_action( 'wp_ajax_ipcs_disconnect_site', array( $this, 'ajax_disconnect_site' ) );
			add_action( 'wp_ajax_ipcs_refresh_status', array( $this, 'ajax_refresh_status' ) );
			add_action( 'wp_ajax_ipcs_run_audit', array( $this, 'ajax_run_audit' ) );
			add_action( 'wp_ajax_ipcs_fix_product', array( $this, 'ajax_fix_product' ) );
			add_action( 'wp_ajax_ipcs_undo_product', array( $this, 'ajax_undo_product' ) );
			add_action( 'wp_ajax_ipcs_bulk_queue', array( $this, 'ajax_bulk_queue' ) );
			add_action( 'wp_ajax_ipcs_bulk_status', array( $this, 'ajax_bulk_status' ) );
			add_action( 'wp_ajax_ipcs_create_checkout', array( $this, 'ajax_create_checkout' ) );
		}

		/**
		 * Registers WooCommerce -> ImgPipeline Studio submenu.
		 */
		public function register_menu() {
			$hook = add_submenu_page(
				'woocommerce',
				esc_html__( 'ImgPipeline Catalog Studio', 'imgpipeline-catalog-studio-for-woocommerce' ),
				esc_html__( 'ImgPipeline Studio', 'imgpipeline-catalog-studio-for-woocommerce' ),
				'manage_woocommerce',
				'imgpipeline-catalog-studio',
				array( $this, 'render_studio_page' )
			);

			if ( is_string( $hook ) && '' !== $hook ) {
				add_action( 'load-' . $hook, array( $this, 'maybe_sync_after_checkout' ) );
			}
		}

		/**
		 * Syncs live credit balance before admin_enqueue_scripts when returning from Stripe Checkout.
		 */
		public function maybe_sync_after_checkout() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! IPCS_API::is_connected() ) {
				return;
			}
			if ( ! isset( $_GET['_ipcs_nonce'] ) ) {
				return;
			}
			$nonce = sanitize_text_field( wp_unslash( $_GET['_ipcs_nonce'] ) );
			if ( ! wp_verify_nonce( $nonce, 'ipcs_checkout_return' ) ) {
				return;
			}
			if ( isset( $_GET['ipcs_checkout'] ) && 'returned' === sanitize_key( wp_unslash( $_GET['ipcs_checkout'] ) ) ) {
				IPCS_API::get_instance()->fetch_status();
			}
		}

		/**
		 * Registers plugin studio settings with strict sanitization callback.
		 */
		public function register_settings() {
			register_setting(
				'ipcs_settings_group',
				'ipcs_settings',
				array(
					'type'              => 'array',
					'sanitize_callback' => array( 'IPCS_Plugin', 'sanitize_settings' ),
					'default'           => IPCS_Plugin::get_default_settings(),
				)
			);
		}

		/**
		 * Registers compact per-product studio metabox on WooCommerce Edit Product screen.
		 */
		public function register_product_metabox() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}
			add_meta_box(
				'ipcs_product_studio_metabox',
				esc_html__( 'ImgPipeline Studio', 'imgpipeline-catalog-studio-for-woocommerce' ),
				array( $this, 'render_product_metabox' ),
				'product',
				'side',
				'high'
			);
		}

		/**
		 * Enqueues local CSS and vanilla JS strictly on the Studio page and Product Edit screen.
		 *
		 * @param string $hook_suffix Current admin screen hook suffix.
		 */
		public function enqueue_admin_assets( $hook_suffix ) {
			$is_studio_page = ( 'woocommerce_page_imgpipeline-catalog-studio' === $hook_suffix );
			$is_product_edit = false;

			if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( $screen && 'product' === $screen->post_type ) {
					$is_product_edit = true;
				}
			}

			if ( ! $is_studio_page && ! $is_product_edit ) {
				return;
			}

			wp_enqueue_style(
				'ipcs-admin-css',
				IPCS_PLUGIN_URL . 'assets/css/admin.css',
				array(),
				IPCS_VERSION
			);

			wp_enqueue_script(
				'ipcs-admin-js',
				IPCS_PLUGIN_URL . 'assets/js/admin.js',
				array(),
				IPCS_VERSION,
				true
			);

			$audit      = $is_studio_page ? IPCS_Audit::get_instance()->get_catalog_audit( false ) : null;
			$connection = IPCS_API::get_public_connection_state();

			wp_localize_script(
				'ipcs-admin-js',
				'ipcsAdminData',
				array(
					'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
					'studioUrl'          => admin_url( 'admin.php?page=imgpipeline-catalog-studio' ),
					'newProductUrl'      => admin_url( 'post-new.php?post_type=product' ),
					'nonce'              => wp_create_nonce( 'ipcs_admin_nonce' ),
					'hasActionScheduler' => IPCS_Autopilot::has_action_scheduler(),
					'connection'         => $connection,
					'initialAudit'       => $audit ? array(
						'summary'     => $audit['summary'],
						'flagged_ids' => $audit['flagged_ids'],
						'pageData'    => IPCS_Audit::filter_audit_items( $audit, 'all', '', 1, 25 ),
					) : null,
					'i18n'               => array(
						'connecting'        => __( 'Connecting...', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'connectedMsg'      => __( 'Connected to ImgPipeline Studio.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'disconnectedMsg'   => __( 'Disconnected from ImgPipeline Studio.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'scanning'          => __( 'Scanning catalog...', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'scanComplete'      => __( 'Local catalog audit updated.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'fixing'            => __( 'Fixing...', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'fixPhoto'          => __( 'Fix Photo', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'reFixPhoto'        => __( 'Re-Fix', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'undo'              => __( 'Undo', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'undoing'           => __( 'Restoring...', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'preview'           => __( 'Compare', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'fixedSuccess'      => __( 'Product photo normalized to 1:1 studio frame.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'undoSuccess'       => __( 'Original product photo restored locally from your Media Library.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'undoSuccessCloud'  => __( 'Local original was deleted; archived original restored from your ImgPipeline cloud backup.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'settingsSaved'     => __( 'Studio settings saved.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'checkoutSynced'    => __( 'Credit balance synced after checkout.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'connectFirst'      => __( 'Connect ImgPipeline Studio above to unlock 20 free lifetime cutouts.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'noFlaggedProducts' => __( 'No flagged products match this view.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'noProductsYet'     => __( 'No WooCommerce products found yet.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'noProductsDesc'    => __( 'Add a WooCommerce product with a featured image, then click Rescan Catalog to run your 100% local Catalog Health Audit.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'addFirstProduct'   => __( 'Add Your First Product', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'beforeLabel'       => __( 'Before', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'productImageLabel' => __( 'Product image', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'originalPhotoAlt'  => __( 'Original product photo', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'studioPhotoAlt'    => __( 'Studio product photo', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'networkError'      => __( 'Request failed. Please check your connection and try again.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'issueNonSquare'    => __( 'Non-Square', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'issueLowRes'       => __( 'Low-Res', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'issueRawFile'      => __( 'Raw Filename', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'issueMissingAlt'   => __( 'Missing Alt', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'issueMissingImg'   => __( 'No Image', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'statusHealthy'     => __( 'Catalog Ready', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'statusOptimized'   => __( 'Studio 1:1', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'openingCheckout'   => __( 'Opening Stripe Checkout...', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'creditsLabel'      => __( 'credits', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'notConnected'      => __( 'Not Connected', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'balanceSynced'     => __( 'Balance synced with ImgPipeline Studio.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'seoFilenameLabel'  => __( 'SEO Filename: ', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'seoAltLabel'       => __( 'SEO Alt Text: ', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'domainLabel'       => __( 'Domain:', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'planLabel'         => __( 'Plan:', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'processedLabel'    => __( 'Processed:', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'creditsBreakdown'  => __( 'Free / Monthly / Pack:', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'refreshBalance'    => __( 'Refresh Balance', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'disconnectLabel'   => __( 'Disconnect', 'imgpipeline-catalog-studio-for-woocommerce' ),
						'notConnectedDesc'  => __( 'This store is not connected yet. Local catalog auditing works offline with zero external calls.', 'imgpipeline-catalog-studio-for-woocommerce' ),
						/* translators: %d: count of raw supplier filenames */
						'rawFilenamesFmt'   => __( 'Raw Filenames (%d)', 'imgpipeline-catalog-studio-for-woocommerce' ),
						/* translators: %d: count of fixable flagged products */
						'fixAllFlaggedFmt'  => __( 'Fix All Flagged (%d)', 'imgpipeline-catalog-studio-for-woocommerce' ),
						/* translators: 1: completed count, 2: total queued count */
						'bulkProgress'      => __( 'Optimizing catalog: %1$d of %2$d completed', 'imgpipeline-catalog-studio-for-woocommerce' ),
						/* translators: 1: completed count, 2: failed count */
						'bulkDone'          => __( 'Bulk optimization finished (%1$d completed, %2$d skipped).', 'imgpipeline-catalog-studio-for-woocommerce' ),
						/* translators: 1: current page, 2: total pages, 3: total items */
						'paginationText'    => __( 'Page %1$d of %2$d (%3$d products)', 'imgpipeline-catalog-studio-for-woocommerce' ),
					),
				)
			);
		}

		/**
		 * Verifies WooCommerce management capability for AJAX endpoints.
		 */
		private function verify_ajax_capability() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Insufficient permissions to manage WooCommerce products.', 'imgpipeline-catalog-studio-for-woocommerce' ),
					),
					403
				);
			}
		}

		/**
		 * AJAX: 1-click free site registration (20 lifetime cutouts) or API key link.
		 */
		public function ajax_connect_site() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
			$result  = IPCS_API::get_instance()->connect_site( $api_key );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
			}

			wp_send_json_success( array( 'connection' => $result ) );
		}

		/**
		 * AJAX: Disconnects stored local site token cleanly.
		 */
		public function ajax_disconnect_site() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();
			IPCS_API::disconnect();
			wp_send_json_success( array( 'connection' => IPCS_API::get_public_connection_state() ) );
		}

		/**
		 * AJAX: Refreshes live credit balance and plan from /api/woocommerce/status.
		 */
		public function ajax_refresh_status() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$result = IPCS_API::get_instance()->fetch_status();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
			}

			wp_send_json_success( array( 'connection' => $result ) );
		}

		/**
		 * AJAX: Runs or filters the 100% local WooCommerce Catalog Health Audit.
		 */
		public function ajax_run_audit() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$force  = ! empty( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
			$filter = isset( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'all';
			$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
			$page   = isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 1;

			$audit     = IPCS_Audit::get_instance()->get_catalog_audit( $force );
			$page_data = IPCS_Audit::filter_audit_items( $audit, $filter, $search, $page, 25 );

			wp_send_json_success(
				array(
					'summary'     => $audit['summary'],
					'flagged_ids' => $audit['flagged_ids'],
					'pageData'    => $page_data,
				)
			);
		}

		/**
		 * AJAX: Optimizes a single WooCommerce product image via ImgPipeline Studio.
		 */
		public function ajax_fix_product() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
			if ( ! $product_id ) {
				wp_send_json_error(
					array( 'message' => __( 'Invalid product ID.', 'imgpipeline-catalog-studio-for-woocommerce' ) ),
					400
				);
			}

			$result = IPCS_Processor::get_instance()->process_product( $product_id );
			if ( is_wp_error( $result ) ) {
				$err_data = $result->get_error_data();
				$status   = is_array( $err_data ) && ! empty( $err_data['status'] ) ? absint( $err_data['status'] ) : 400;
				wp_send_json_error(
					array(
						'code'        => $result->get_error_code(),
						'message'     => $result->get_error_message(),
						'connection'  => IPCS_API::get_public_connection_state(),
					),
					$status
				);
			}

			wp_send_json_success( $result );
		}

		/**
		 * AJAX: Restores original product image and metadata in 1 click.
		 */
		public function ajax_undo_product() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
			if ( ! $product_id ) {
				wp_send_json_error(
					array( 'message' => __( 'Invalid product ID.', 'imgpipeline-catalog-studio-for-woocommerce' ) ),
					400
				);
			}

			$result = IPCS_Processor::get_instance()->undo_product( $product_id );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
			}

			wp_send_json_success( $result );
		}

		/**
		 * AJAX: Queues flagged or selected products into WooCommerce Action Scheduler.
		 */
		public function ajax_bulk_queue() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			if ( ! IPCS_API::is_connected() ) {
				wp_send_json_error(
					array( 'message' => __( 'Connect ImgPipeline Studio first to run bulk optimization.', 'imgpipeline-catalog-studio-for-woocommerce' ) ),
					400
				);
			}

			$raw_ids = isset( $_POST['product_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['product_ids'] ) ) : '';
			$ids     = array();

			if ( '' !== $raw_ids ) {
				$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) ) ) );
			} else {
				$audit = IPCS_Audit::get_instance()->get_catalog_audit( false );
				$ids   = isset( $audit['flagged_ids'] ) && is_array( $audit['flagged_ids'] ) ? array_map( 'absint', $audit['flagged_ids'] ) : array();
			}

			if ( empty( $ids ) ) {
				wp_send_json_error(
					array( 'message' => __( 'No fixable products found to optimize.', 'imgpipeline-catalog-studio-for-woocommerce' ) ),
					400
				);
			}

			$conn    = IPCS_API::get_connection();
			$credits = absint( $conn['balance']['total_credits'] );
			if ( $credits <= 0 ) {
				wp_send_json_error(
					array(
						'code'    => 'ipcs_insufficient_credits',
						'message' => __( 'Your studio credit balance is 0. Top up credits before running bulk optimization.', 'imgpipeline-catalog-studio-for-woocommerce' ),
					),
					402
				);
			}

			// Cap batch queue to available credits so jobs do not enqueue beyond paid/free balance.
			$ids = array_slice( $ids, 0, min( count( $ids ), $credits, 200 ) );

			if ( ! IPCS_Autopilot::has_action_scheduler() ) {
				wp_send_json_success(
					array(
						'mode'        => 'ajax_batch',
						'product_ids' => $ids,
						'total'       => count( $ids ),
					)
				);
			}

			$queued = 0;
			foreach ( $ids as $pid ) {
				if ( IPCS_Autopilot::enqueue_product( $pid, 'bulk' ) ) {
					++$queued;
				}
			}

			$state = array(
				'total'           => $queued,
				'completed'       => 0,
				'failed'          => 0,
				'stopped_credits' => false,
				'last_error'      => '',
				'started_at'      => gmdate( 'c' ),
				'updated_at'      => gmdate( 'c' ),
			);
			set_transient( 'ipcs_bulk_status', $state, 6 * HOUR_IN_SECONDS );

			wp_send_json_success(
				array(
					'mode'   => 'action_scheduler',
					'queued' => $queued,
					'state'  => $state,
				)
			);
		}

		/**
		 * AJAX: Returns live bulk queue progress from Action Scheduler.
		 */
		public function ajax_bulk_status() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$state   = get_transient( 'ipcs_bulk_status' );
			$pending = IPCS_Autopilot::get_pending_count();

			if ( ! is_array( $state ) ) {
				$state = array(
					'total'           => 0,
					'completed'       => 0,
					'failed'          => 0,
					'stopped_credits' => false,
					'last_error'      => '',
				);
			}

			wp_send_json_success(
				array(
					'pending'    => $pending,
					'state'      => $state,
					'connection' => IPCS_API::get_public_connection_state(),
				)
			);
		}

		/**
		 * AJAX: Creates an optional Stripe Checkout session for credit packs or monthly plans.
		 */
		public function ajax_create_checkout() {
			check_ajax_referer( 'ipcs_admin_nonce', 'nonce' );
			$this->verify_ajax_capability();

			$tier = isset( $_POST['tier'] ) ? sanitize_key( wp_unslash( $_POST['tier'] ) ) : '';
			$url  = add_query_arg(
				array(
					'page'          => 'imgpipeline-catalog-studio',
					'ipcs_checkout' => 'returned',
					'_ipcs_nonce'   => wp_create_nonce( 'ipcs_checkout_return' ),
				),
				admin_url( 'admin.php' )
			);
			$res  = IPCS_API::get_instance()->create_checkout( $tier, $url );

			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
			}

			wp_send_json_success(
				array(
					'checkout_url' => isset( $res['checkout_url'] ) ? esc_url_raw( (string) $res['checkout_url'] ) : '',
				)
			);
		}

		/**
		 * Renders the compact ImgPipeline Studio metabox on the WooCommerce Edit Product screen.
		 *
		 * @param WP_Post $post Current product post object.
		 */
		public function render_product_metabox( $post ) {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'wc_get_product' ) ) {
				return;
			}

			$product = wc_get_product( $post->ID );
			if ( ! $product instanceof WC_Product ) {
				return;
			}

			$row          = IPCS_Audit::audit_product( $product );
			$is_connected = IPCS_API::is_connected();
			$studio_url   = admin_url( 'admin.php?page=imgpipeline-catalog-studio' );
			?>
			<div class="ipcs-metabox" data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>">
				<div class="ipcs-chips" id="ipcs-metabox-chips">
					<?php if ( empty( $row['issues'] ) ) : ?>
						<span class="ipcs-chip ipcs-chip-ok"><?php esc_html_e( 'Catalog Ready', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
					<?php else : ?>
						<?php foreach ( $row['issues'] as $issue ) : ?>
							<span class="ipcs-chip ipcs-chip-warn"><?php echo esc_html( $this->get_issue_label( $issue ) ); ?></span>
						<?php endforeach; ?>
					<?php endif; ?>
					<?php if ( $row['is_optimized'] ) : ?>
						<span class="ipcs-chip ipcs-chip-brand"><?php esc_html_e( 'Studio 1:1', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</div>

				<?php if ( ! empty( $row['attachment_id'] ) ) : ?>
					<div class="ipcs-metabox-preview" id="ipcs-metabox-preview">
						<?php if ( $row['is_optimized'] && ! empty( $row['original_attachment_id'] ) ) : ?>
							<figure>
								<?php
								echo wp_kses_post(
									wp_get_attachment_image(
										absint( $row['original_attachment_id'] ),
										'medium',
										false,
										array( 'alt' => __( 'Original product image', 'imgpipeline-catalog-studio-for-woocommerce' ) )
									)
								);
								?>
								<figcaption><?php esc_html_e( 'Before', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></figcaption>
							</figure>
							<figure>
								<?php
								echo wp_kses_post(
									wp_get_attachment_image(
										absint( $row['attachment_id'] ),
										'medium',
										false,
										array( 'alt' => __( 'Studio product image', 'imgpipeline-catalog-studio-for-woocommerce' ) )
									)
								);
								?>
								<figcaption><?php esc_html_e( 'Studio 1:1', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></figcaption>
							</figure>
						<?php else : ?>
							<figure style="grid-column: 1 / -1;">
								<?php
								echo wp_kses_post(
									wp_get_attachment_image(
										absint( $row['attachment_id'] ),
										'medium',
										false,
										array( 'alt' => __( 'Current product image', 'imgpipeline-catalog-studio-for-woocommerce' ) )
									)
								);
								?>
								<figcaption>
									<?php
									if ( $row['width'] > 0 && $row['height'] > 0 ) {
										echo esc_html( $row['width'] . 'x' . $row['height'] . ' px' );
									} else {
										esc_html_e( 'Featured Image', 'imgpipeline-catalog-studio-for-woocommerce' );
									}
									?>
								</figcaption>
							</figure>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<div class="ipcs-metabox-actions">
					<?php if ( ! $row['can_fix'] ) : ?>
						<p class="ipcs-metabox-status"><?php esc_html_e( 'Assign a product image first to optimize in Studio.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></p>
					<?php elseif ( ! $is_connected ) : ?>
						<a href="<?php echo esc_url( $studio_url ); ?>" class="ipcs-btn ipcs-btn-primary ipcs-btn-sm">
							<?php esc_html_e( 'Connect Free Studio (20 Cutouts)', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</a>
					<?php else : ?>
						<button type="button" class="ipcs-btn ipcs-btn-primary ipcs-btn-sm" id="ipcs-metabox-fix-btn" data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>">
							<?php echo $row['is_optimized'] ? esc_html__( 'Re-Fix Product Photo', 'imgpipeline-catalog-studio-for-woocommerce' ) : esc_html__( 'Fix Product Photo', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</button>
						<button type="button" class="ipcs-btn ipcs-btn-secondary ipcs-btn-sm" id="ipcs-metabox-undo-btn" data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>" <?php echo $row['can_undo'] ? '' : 'style="display:none;"'; ?>>
							<?php esc_html_e( 'Undo to Original', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</button>
					<?php endif; ?>
				</div>

				<div class="ipcs-metabox-status" id="ipcs-metabox-status" role="status" aria-live="polite"></div>
			</div>
			<?php
		}

		/**
		 * Maps an audit issue code to a human-readable translated label.
		 *
		 * @param string $code Issue code.
		 * @return string
		 */
		private function get_issue_label( $code ) {
			switch ( $code ) {
				case 'non_square':
					return __( 'Non-Square', 'imgpipeline-catalog-studio-for-woocommerce' );
				case 'low_res':
					return __( 'Low-Res', 'imgpipeline-catalog-studio-for-woocommerce' );
				case 'raw_filename':
					return __( 'Raw Filename', 'imgpipeline-catalog-studio-for-woocommerce' );
				case 'missing_alt':
					return __( 'Missing Alt', 'imgpipeline-catalog-studio-for-woocommerce' );
				case 'missing_image':
					return __( 'No Image', 'imgpipeline-catalog-studio-for-woocommerce' );
				default:
					return sanitize_text_field( (string) $code );
			}
		}

		/**
		 * Renders the main WooCommerce -> ImgPipeline Studio admin screen.
		 */
		public function render_studio_page() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			$settings = IPCS_Plugin::get_settings();
			$conn     = IPCS_API::get_public_connection_state();
			$audit    = IPCS_Audit::get_instance()->get_catalog_audit( false );
			$summary  = $audit['summary'];

			$presets = array(
				'#FFFFFF' => __( 'Pure White', 'imgpipeline-catalog-studio-for-woocommerce' ),
				'#F8FAFC' => __( 'Soft Studio', 'imgpipeline-catalog-studio-for-woocommerce' ),
				'#F5F5F4' => __( 'Warm Stone', 'imgpipeline-catalog-studio-for-woocommerce' ),
			);

			$default_plans = array(
				array(
					'tier'          => 'woo_400',
					'billing_mode'  => 'one_time',
					'name'          => __( '400 Image Pack', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 400,
					'price_usd'     => 19,
					'per_image_usd' => '$0.048',
					'popular'       => false,
				),
				array(
					'tier'          => 'woo_1200',
					'billing_mode'  => 'one_time',
					'name'          => __( '1,200 Image Pack', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 1200,
					'price_usd'     => 39,
					'per_image_usd' => '$0.033',
					'popular'       => true,
				),
				array(
					'tier'          => 'woo_3500',
					'billing_mode'  => 'one_time',
					'name'          => __( '3,500 Image Pack', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 3500,
					'price_usd'     => 79,
					'per_image_usd' => '$0.023',
					'popular'       => false,
				),
				array(
					'tier'          => 'woo_sub_300',
					'billing_mode'  => 'subscription',
					'name'          => __( 'Starter Auto-Pilot', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 300,
					'price_usd'     => 15,
					'per_image_usd' => '$0.050',
					'max_rollover'  => 600,
					'popular'       => false,
				),
				array(
					'tier'          => 'woo_sub_1000',
					'billing_mode'  => 'subscription',
					'name'          => __( 'Growth Auto-Pilot', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 1000,
					'price_usd'     => 29,
					'per_image_usd' => '$0.029',
					'max_rollover'  => 2000,
					'popular'       => true,
				),
				array(
					'tier'          => 'woo_sub_3000',
					'billing_mode'  => 'subscription',
					'name'          => __( 'Pro Auto-Pilot', 'imgpipeline-catalog-studio-for-woocommerce' ),
					'credits'       => 3000,
					'price_usd'     => 59,
					'per_image_usd' => '$0.020',
					'max_rollover'  => 6000,
					'popular'       => false,
				),
			);

			$plans = ! empty( $conn['plans'] ) ? $conn['plans'] : $default_plans;
			?>
			<div class="wrap ipcs-wrap" id="ipcs-studio-app">
				<div class="ipcs-header">
					<div class="ipcs-header-brand">
						<div class="ipcs-logo-box" aria-hidden="true">
							<svg width="24" height="24" viewBox="0 0 24 24" fill="none">
								<rect x="3" y="3" width="18" height="18" rx="4" stroke="#2563EB" stroke-width="2"/>
								<rect x="7" y="7" width="10" height="10" rx="2" fill="#2563EB"/>
								<circle cx="15" cy="9" r="1.4" fill="#FFFFFF"/>
							</svg>
						</div>
						<div>
							<h1>
								<?php esc_html_e( 'ImgPipeline Catalog Studio', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
								<span class="ipcs-ver-chip"><?php echo esc_html( 'v' . IPCS_VERSION ); ?></span>
							</h1>
						</div>
					</div>

					<div class="ipcs-header-actions">
						<div class="ipcs-credit-chip" id="ipcs-credit-chip">
							<span class="ipcs-credit-dot <?php echo $conn['connected'] ? ( $conn['balance']['total_credits'] > 0 ? 'is-connected' : 'is-low' ) : ''; ?>" id="ipcs-credit-dot"></span>
							<span id="ipcs-credit-text">
								<?php
								if ( $conn['connected'] ) {
									echo esc_html(
										sprintf(
											/* translators: %d: remaining studio credits */
											__( '%d credits', 'imgpipeline-catalog-studio-for-woocommerce' ),
											absint( $conn['balance']['total_credits'] )
										)
									);
								} else {
									esc_html_e( 'Not Connected', 'imgpipeline-catalog-studio-for-woocommerce' );
								}
								?>
							</span>
						</div>

						<button type="button" class="ipcs-btn ipcs-btn-secondary" id="ipcs-rescan-btn">
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
								<path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h5M20 20v-5h-5M20.49 9A9 9 0 005.64 5.64L4 9m16 6l-1.64 3.36A9 9 0 013.51 15"/>
							</svg>
							<span><?php esc_html_e( 'Rescan Catalog', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
						</button>

						<button type="button" class="ipcs-btn ipcs-btn-primary" id="ipcs-bulk-fix-btn" <?php echo ( ! $conn['connected'] || empty( $summary['fixable_flagged'] ) ) ? 'disabled' : ''; ?>>
							<span id="ipcs-bulk-fix-label">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: number of flagged products */
										__( 'Fix All Flagged (%d)', 'imgpipeline-catalog-studio-for-woocommerce' ),
										absint( $summary['fixable_flagged'] )
									)
								);
								?>
							</span>
						</button>
					</div>
				</div>

				<?php settings_errors(); ?>

				<div class="ipcs-toast" id="ipcs-toast" role="status" aria-live="polite">
					<span id="ipcs-toast-text"></span>
					<button type="button" class="ipcs-btn ipcs-btn-ghost ipcs-btn-sm" id="ipcs-toast-close" aria-label="<?php esc_attr_e( 'Dismiss message', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
					</button>
				</div>

				<div class="ipcs-connect-card" id="ipcs-connect-card" <?php echo $conn['connected'] ? 'style="display:none;"' : ''; ?>>
					<div class="ipcs-connect-copy">
						<div class="ipcs-connect-icon" aria-hidden="true">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
								<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
							</svg>
						</div>
						<div>
							<h2><?php esc_html_e( 'Activate 20 Free Lifetime Studio Cutouts', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h2>
							<p><?php esc_html_e( 'Local auditing is always free. Connect in 1 click (no credit card) to run 2048x2048 1:1 white studio cutouts, SEO alt text, and 1-click Undo.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></p>
						</div>
					</div>
					<div class="ipcs-connect-actions">
						<button type="button" class="ipcs-btn ipcs-btn-primary" id="ipcs-connect-free-btn">
							<?php esc_html_e( 'Connect Free Studio (20 Cutouts)', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</button>
						<button type="button" class="ipcs-btn ipcs-btn-secondary" id="ipcs-toggle-key-btn">
							<?php esc_html_e( 'Use API Key', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</button>
					</div>
					<div class="ipcs-key-form" id="ipcs-key-form">
						<label class="screen-reader-text" for="ipcs-api-key-input"><?php esc_html_e( 'ImgPipeline API Key', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></label>
						<input type="password" id="ipcs-api-key-input" class="ipcs-input" placeholder="<?php esc_attr_e( 'Enter your ImgPipeline API key', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>" autocomplete="off">
						<button type="button" class="ipcs-btn ipcs-btn-dark" id="ipcs-connect-key-btn">
							<?php esc_html_e( 'Connect Account', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
						</button>
					</div>
				</div>

				<div class="ipcs-tabs" role="tablist" aria-label="<?php esc_attr_e( 'ImgPipeline Studio Sections', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
					<button type="button" class="ipcs-tab-btn is-active" role="tab" aria-selected="true" data-tab="audit">
						<?php esc_html_e( 'Catalog Audit', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
					</button>
					<button type="button" class="ipcs-tab-btn" role="tab" aria-selected="false" data-tab="settings">
						<?php esc_html_e( 'Studio & Auto-Pilot', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
					</button>
					<button type="button" class="ipcs-tab-btn" role="tab" aria-selected="false" data-tab="credits">
						<?php esc_html_e( 'Credits & Plans', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
					</button>
				</div>

				<!-- TAB 1: LOCAL CATALOG AUDIT -->
				<section class="ipcs-tab-panel is-active" id="ipcs-panel-audit" role="tabpanel">
					<div class="ipcs-kpi-grid" id="ipcs-kpi-grid">
						<button type="button" class="ipcs-kpi-card is-active" data-filter="all">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Health Score', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value <?php echo $summary['health_score'] >= 80 ? 'is-good' : ''; ?>" id="ipcs-kpi-score">
								<?php echo $summary['scanned_count'] > 0 ? esc_html( $summary['health_score'] . '/100' ) : '--'; ?>
							</div>
						</button>

						<button type="button" class="ipcs-kpi-card" data-filter="flagged">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Needs Fix', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value" id="ipcs-kpi-flagged"><?php echo esc_html( (string) absint( $summary['flagged_count'] ) ); ?></div>
						</button>

						<button type="button" class="ipcs-kpi-card" data-filter="non_square">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Non-Square', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value" id="ipcs-kpi-nonsquare"><?php echo esc_html( (string) absint( $summary['non_square_count'] ) ); ?></div>
						</button>

						<button type="button" class="ipcs-kpi-card" data-filter="low_res">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Low-Res <1000px', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value" id="ipcs-kpi-lowres"><?php echo esc_html( (string) absint( $summary['low_res_count'] ) ); ?></div>
						</button>

						<button type="button" class="ipcs-kpi-card" data-filter="missing_alt">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Missing Alt', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value" id="ipcs-kpi-alt"><?php echo esc_html( (string) absint( $summary['missing_alt'] ) ); ?></div>
						</button>

						<button type="button" class="ipcs-kpi-card" data-filter="optimized">
							<div class="ipcs-kpi-top">
								<span class="ipcs-kpi-label"><?php esc_html_e( 'Studio 1:1', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							</div>
							<div class="ipcs-kpi-value is-good" id="ipcs-kpi-optimized"><?php echo esc_html( (string) absint( $summary['optimized_count'] ) ); ?></div>
						</button>
					</div>

					<div class="ipcs-progress-card" id="ipcs-progress-card">
						<div class="ipcs-progress-head">
							<span id="ipcs-progress-label"><?php esc_html_e( 'Optimizing catalog...', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
							<span id="ipcs-progress-pct">0%</span>
						</div>
						<div class="ipcs-progress-track">
							<div class="ipcs-progress-fill" id="ipcs-progress-fill"></div>
						</div>
					</div>

					<div class="ipcs-card">
						<div class="ipcs-toolbar">
							<div class="ipcs-search-box">
								<span class="ipcs-search-icon" aria-hidden="true">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path stroke-linecap="round" d="M21 21l-4.35-4.35"/></svg>
								</span>
								<label class="screen-reader-text" for="ipcs-search-input"><?php esc_html_e( 'Search products by name, SKU, or filename', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></label>
								<input type="text" id="ipcs-search-input" class="ipcs-input" placeholder="<?php esc_attr_e( 'Search products, SKU, or filename...', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
								<button type="button" id="ipcs-search-clear" class="ipcs-search-clear" aria-label="<?php esc_attr_e( 'Clear search', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
								</button>
							</div>

							<div class="ipcs-toolbar-actions">
								<button type="button" class="ipcs-btn ipcs-btn-secondary ipcs-btn-sm" data-quick-filter="raw_filename" id="ipcs-filter-raw-btn">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %d: count of raw supplier filenames */
											__( 'Raw Filenames (%d)', 'imgpipeline-catalog-studio-for-woocommerce' ),
											absint( $summary['raw_file_count'] )
										)
									);
									?>
								</button>
							</div>
						</div>

						<div class="ipcs-table-wrap">
							<table class="ipcs-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Product', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></th>
										<th><?php esc_html_e( 'Dimensions', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></th>
										<th><?php esc_html_e( 'Audit Diagnostics', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></th>
										<th><?php esc_html_e( 'Actions', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></th>
									</tr>
								</thead>
								<tbody id="ipcs-audit-tbody">
									<tr>
										<td colspan="4">
											<div class="ipcs-empty">
												<p><?php esc_html_e( 'Loading catalog audit...', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></p>
											</div>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="ipcs-pagination" id="ipcs-pagination">
							<span id="ipcs-pagination-info"></span>
							<div class="ipcs-pagination-btns">
								<button type="button" class="ipcs-btn ipcs-btn-secondary ipcs-btn-sm" id="ipcs-prev-page" disabled><?php esc_html_e( 'Previous', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></button>
								<button type="button" class="ipcs-btn ipcs-btn-secondary ipcs-btn-sm" id="ipcs-next-page" disabled><?php esc_html_e( 'Next', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></button>
							</div>
						</div>
					</div>
				</section>

				<!-- TAB 2: STUDIO SETTINGS & OPT-IN AUTO-PILOT -->
				<section class="ipcs-tab-panel" id="ipcs-panel-settings" role="tabpanel">
					<div class="ipcs-settings-grid">
						<form method="post" action="options.php" class="ipcs-card">
							<?php settings_fields( 'ipcs_settings_group' ); ?>
							<h2><?php esc_html_e( 'Studio Output & Automation', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h2>

							<div class="ipcs-field">
								<span class="ipcs-field-label"><?php esc_html_e( 'Studio Background', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-swatches" id="ipcs-bg-swatches">
									<?php foreach ( $presets as $hex => $label ) : ?>
										<button type="button" class="ipcs-swatch-btn <?php echo ( strtoupper( $settings['background_hex'] ) === $hex ) ? 'is-selected' : ''; ?>" data-hex="<?php echo esc_attr( $hex ); ?>">
											<span class="ipcs-swatch-dot" style="background:<?php echo esc_attr( $hex ); ?>;"></span>
											<span><?php echo esc_html( $label ); ?></span>
										</button>
									<?php endforeach; ?>
									<input type="text" class="ipcs-input" style="min-width:110px;width:110px;height:36px;" id="ipcs-bg-hex-input" name="ipcs_settings[background_hex]" value="<?php echo esc_attr( $settings['background_hex'] ); ?>" maxlength="7" aria-label="<?php esc_attr_e( 'Custom background hex color', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
								</div>
							</div>

							<div class="ipcs-field">
								<span class="ipcs-field-label"><?php esc_html_e( '1:1 Frame Margin', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-segmented" role="radiogroup" aria-label="<?php esc_attr_e( '1:1 Frame Margin', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
									<?php
									$padding_options = array(
										5  => __( '5% Tight', 'imgpipeline-catalog-studio-for-woocommerce' ),
										8  => __( '8% Balanced', 'imgpipeline-catalog-studio-for-woocommerce' ),
										12 => __( '12% Generous', 'imgpipeline-catalog-studio-for-woocommerce' ),
									);
									foreach ( $padding_options as $pct => $pct_label ) :
										$selected = ( (int) $settings['padding_pct'] === $pct );
										?>
										<label class="ipcs-seg-option <?php echo $selected ? 'is-selected' : ''; ?>">
											<input type="radio" name="ipcs_settings[padding_pct]" value="<?php echo esc_attr( (string) $pct ); ?>" <?php checked( (int) $settings['padding_pct'], $pct ); ?>>
											<span><?php echo esc_html( $pct_label ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>

							<div class="ipcs-field">
								<span class="ipcs-field-label"><?php esc_html_e( 'Output Format', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-segmented" role="radiogroup" aria-label="<?php esc_attr_e( 'Output Format', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
									<?php
									$format_options = array(
										'webp' => __( 'WebP (Fastest)', 'imgpipeline-catalog-studio-for-woocommerce' ),
										'png'  => __( 'PNG (Lossless)', 'imgpipeline-catalog-studio-for-woocommerce' ),
										'jpeg' => __( 'JPEG', 'imgpipeline-catalog-studio-for-woocommerce' ),
									);
									foreach ( $format_options as $fmt => $fmt_label ) :
										$selected = ( $settings['output_format'] === $fmt );
										?>
										<label class="ipcs-seg-option <?php echo $selected ? 'is-selected' : ''; ?>">
											<input type="radio" name="ipcs_settings[output_format]" value="<?php echo esc_attr( $fmt ); ?>" <?php checked( $settings['output_format'], $fmt ); ?>>
											<span><?php echo esc_html( $fmt_label ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>

							<div class="ipcs-field">
								<span class="ipcs-field-label"><?php esc_html_e( 'Output Resolution', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-segmented" role="radiogroup" aria-label="<?php esc_attr_e( 'Output Resolution', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
									<?php
									$size_options = array(
										2048 => '2048x2048',
										1536 => '1536x1536',
										1024 => '1024x1024',
									);
									foreach ( $size_options as $px => $px_label ) :
										$selected = ( (int) $settings['output_size'] === $px );
										?>
										<label class="ipcs-seg-option <?php echo $selected ? 'is-selected' : ''; ?>">
											<input type="radio" name="ipcs_settings[output_size]" value="<?php echo esc_attr( (string) $px ); ?>" <?php checked( (int) $settings['output_size'], $px ); ?>>
											<span><?php echo esc_html( $px_label ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'Natural Studio Contact Shadow', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Grounds cut-out products naturally on white studio backdrops.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[add_shadow]" value="1" <?php checked( $settings['add_shadow'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'Studio Lighting Normalization', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Balances dim or uneven supplier photo exposure automatically.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[fix_lighting]" value="1" <?php checked( $settings['fix_lighting'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'SEO Alt Text', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Writes descriptive Google Shopping alt text automatically at zero extra credit cost.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[apply_seo_alt]" value="1" <?php checked( $settings['apply_seo_alt'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'Clean SEO Image Filenames', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Replaces raw camera or supplier filenames with descriptive hyphenated product slugs.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[apply_seo_filename]" value="1" <?php checked( $settings['apply_seo_filename'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'Include Product Gallery Images', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Also normalize secondary gallery photos (1 credit per image). Off by default.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[apply_gallery_images]" value="1" <?php checked( $settings['apply_gallery_images'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<label class="ipcs-toggle-row">
								<span class="ipcs-toggle-copy">
									<strong><?php esc_html_e( 'Opt-In Auto-Pilot for New Products', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong>
									<span><?php esc_html_e( 'Disabled by default. When enabled, newly created or imported WooCommerce products are queued automatically via Action Scheduler.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								</span>
								<span class="ipcs-switch">
									<input type="checkbox" name="ipcs_settings[autopilot_enabled]" value="1" <?php checked( $settings['autopilot_enabled'], 1 ); ?>>
									<span class="ipcs-switch-track"></span>
								</span>
							</label>

							<div style="margin-top:16px;">
								<?php submit_button( esc_html__( 'Save Studio Settings', 'imgpipeline-catalog-studio-for-woocommerce' ), 'primary', 'submit', false, array( 'class' => 'ipcs-btn ipcs-btn-primary' ) ); ?>
							</div>
						</form>

						<aside class="ipcs-card">
							<h2><?php esc_html_e( 'Store Connection', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h2>
							<div id="ipcs-connection-details" style="font-size:13px;color:#475569;display:grid;gap:8px;">
								<?php if ( $conn['connected'] ) : ?>
									<div><strong><?php esc_html_e( 'Domain:', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong> <?php echo esc_html( $conn['canonical_domain'] ); ?></div>
									<div><strong><?php esc_html_e( 'Plan:', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong> <?php echo esc_html( ucwords( str_replace( '_', ' ', $conn['plan'] ) ) ); ?></div>
									<div><strong><?php esc_html_e( 'Processed:', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong> <?php echo esc_html( (string) absint( $conn['processed_count'] ) ); ?></div>
									<div><strong><?php esc_html_e( 'Free / Monthly / Pack:', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></strong> <?php echo esc_html( $conn['balance']['free_credits'] . ' / ' . $conn['balance']['monthly_credits'] . ' / ' . $conn['balance']['impulse_credits'] ); ?></div>
									<div style="display:flex;gap:8px;margin-top:8px;">
										<button type="button" class="ipcs-btn ipcs-btn-secondary ipcs-btn-sm" id="ipcs-refresh-status-btn"><?php esc_html_e( 'Refresh Balance', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></button>
										<button type="button" class="ipcs-btn ipcs-btn-danger-soft ipcs-btn-sm" id="ipcs-disconnect-btn"><?php esc_html_e( 'Disconnect', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></button>
									</div>
								<?php else : ?>
									<p style="margin:0;"><?php esc_html_e( 'This store is not connected yet. Local catalog auditing works offline with zero external calls.', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></p>
								<?php endif; ?>
							</div>
						</aside>
					</div>
				</section>

				<!-- TAB 3: CREDITS & OPTIONAL PLANS -->
				<section class="ipcs-tab-panel" id="ipcs-panel-credits" role="tabpanel">
					<div class="ipcs-card">
						<h2><?php esc_html_e( 'One-Time Non-Expiring Image Packs', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h2>
						<div class="ipcs-plans-grid">
							<?php
							foreach ( $plans as $plan ) :
								if ( 'one_time' !== $plan['billing_mode'] ) {
									continue;
								}
								?>
								<div class="ipcs-plan-card <?php echo ! empty( $plan['popular'] ) ? 'is-featured' : ''; ?>">
									<div>
										<div class="ipcs-plan-top">
											<span class="ipcs-plan-name"><?php echo esc_html( $plan['name'] ); ?></span>
											<?php if ( ! empty( $plan['popular'] ) ) : ?>
												<span class="ipcs-chip ipcs-chip-brand"><?php esc_html_e( 'Most Popular', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
											<?php endif; ?>
										</div>
										<div class="ipcs-plan-price">
											<?php echo esc_html( '$' . number_format( (float) $plan['price_usd'], 0 ) ); ?>
											<small><?php esc_html_e( 'one-time', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></small>
										</div>
										<p class="ipcs-plan-meta">
											<?php
											echo esc_html(
												sprintf(
													/* translators: 1: credits count, 2: cost per image */
													__( '%1$s studio cutouts (%2$s/image) - credits never expire.', 'imgpipeline-catalog-studio-for-woocommerce' ),
													number_format_i18n( absint( $plan['credits'] ) ),
													'$' . ltrim( (string) $plan['per_image_usd'], '$' )
												)
											);
											?>
										</p>
									</div>
									<button type="button" class="ipcs-btn <?php echo ! empty( $plan['popular'] ) ? 'ipcs-btn-primary' : 'ipcs-btn-dark'; ?> ipcs-checkout-btn" data-tier="<?php echo esc_attr( $plan['tier'] ); ?>">
										<?php esc_html_e( 'Top Up Pack', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
									</button>
								</div>
							<?php endforeach; ?>
						</div>

						<h2><?php esc_html_e( 'Optional Monthly Auto-Pilot Plans (2x Credit Rollover)', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h2>
						<div class="ipcs-plans-grid">
							<?php
							foreach ( $plans as $plan ) :
								if ( 'subscription' !== $plan['billing_mode'] ) {
									continue;
								}
								?>
								<div class="ipcs-plan-card <?php echo ! empty( $plan['popular'] ) ? 'is-featured' : ''; ?>">
									<div>
										<div class="ipcs-plan-top">
											<span class="ipcs-plan-name"><?php echo esc_html( $plan['name'] ); ?></span>
											<?php if ( ! empty( $plan['popular'] ) ) : ?>
												<span class="ipcs-chip ipcs-chip-brand"><?php esc_html_e( 'Most Popular', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
											<?php endif; ?>
										</div>
										<div class="ipcs-plan-price">
											<?php echo esc_html( '$' . number_format( (float) $plan['price_usd'], 0 ) ); ?>
											<small><?php esc_html_e( '/ month', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></small>
										</div>
										<p class="ipcs-plan-meta">
											<?php
											echo esc_html(
												sprintf(
													/* translators: 1: monthly credits count, 2: cost per image */
													__( '%1$s cutouts/month (%2$s/image) with 2x rollover.', 'imgpipeline-catalog-studio-for-woocommerce' ),
													number_format_i18n( absint( $plan['credits'] ) ),
													'$' . ltrim( (string) $plan['per_image_usd'], '$' )
												)
											);
											?>
										</p>
									</div>
									<button type="button" class="ipcs-btn <?php echo ! empty( $plan['popular'] ) ? 'ipcs-btn-primary' : 'ipcs-btn-dark'; ?> ipcs-checkout-btn" data-tier="<?php echo esc_attr( $plan['tier'] ); ?>">
										<?php esc_html_e( 'Start Plan', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>
									</button>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				</section>

				<!-- BEFORE / AFTER COMPARISON MODAL -->
				<div class="ipcs-modal-backdrop" id="ipcs-compare-modal" role="dialog" aria-modal="true" aria-labelledby="ipcs-compare-title">
					<div class="ipcs-modal">
						<div class="ipcs-modal-head">
							<h3 id="ipcs-compare-title"><?php esc_html_e( 'Before & After Studio Preview', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></h3>
							<button type="button" class="ipcs-btn ipcs-btn-ghost ipcs-btn-sm" id="ipcs-compare-close" aria-label="<?php esc_attr_e( 'Close preview', 'imgpipeline-catalog-studio-for-woocommerce' ); ?>">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
							</button>
						</div>
						<div class="ipcs-compare-grid">
							<div class="ipcs-compare-pane">
								<span class="ipcs-compare-label"><?php esc_html_e( 'Before (Original)', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-compare-media" id="ipcs-compare-before-wrap"></div>
							</div>
							<div class="ipcs-compare-pane">
								<span class="ipcs-compare-label"><?php esc_html_e( 'After (2048x2048 Studio)', 'imgpipeline-catalog-studio-for-woocommerce' ); ?></span>
								<div class="ipcs-compare-media" id="ipcs-compare-after-wrap"></div>
							</div>
						</div>
						<div class="ipcs-seo-summary" id="ipcs-compare-seo"></div>
					</div>
				</div>
			</div>
			<?php
		}
	}
}
