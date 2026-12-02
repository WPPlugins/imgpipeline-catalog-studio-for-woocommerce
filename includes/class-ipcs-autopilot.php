<?php
/**
 * Opt-In Auto-Pilot Background Queue for ImgPipeline Catalog Studio.
 *
 * Strictly disabled by default (WordPress.org Guideline 7 compliance). When
 * explicitly enabled by a store administrator, newly created or imported
 * WooCommerce products are queued into WooCommerce Action Scheduler for
 * automatic 1:1 studio normalization and SEO metadata generation.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IPCS_Autopilot' ) ) {

	/**
	 * Manages opt-in Auto-Pilot hooks and Action Scheduler background processing.
	 */
	class IPCS_Autopilot {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_Autopilot|null
		 */
		private static $instance = null;

		/**
		 * Action Scheduler hook name for single-product background optimization.
		 *
		 * @var string
		 */
		const ACTION_HOOK = 'ipcs_process_product_action';

		/**
		 * Action Scheduler group identifier.
		 *
		 * @var string
		 */
		const ACTION_GROUP = 'ipcs_catalog_studio';

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_Autopilot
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
			add_action( self::ACTION_HOOK, array( $this, 'handle_scheduled_product' ), 10, 2 );
			add_action( 'woocommerce_new_product', array( $this, 'maybe_queue_new_product' ), 20, 1 );
			add_action( 'woocommerce_rest_insert_product_object', array( $this, 'maybe_queue_rest_product' ), 20, 3 );
		}

		/**
		 * Checks whether Action Scheduler is available in the current environment.
		 *
		 * @return bool
		 */
		public static function has_action_scheduler() {
			return function_exists( 'as_enqueue_async_action' );
		}

		/**
		 * Queues a product ID for background studio processing when Auto-Pilot is opted in.
		 *
		 * @param int $product_id WooCommerce product post ID.
		 */
		public function maybe_queue_new_product( $product_id ) {
			$this->enqueue_if_eligible( absint( $product_id ), 'autopilot' );
		}

		/**
		 * Queues newly imported REST API WooCommerce products when Auto-Pilot is opted in.
		 *
		 * @param WC_Product      $product  Inserted product object.
		 * @param WP_REST_Request $request  REST request instance.
		 * @param bool            $creating True when creating, false when updating.
		 */
		public function maybe_queue_rest_product( $product, $request, $creating ) {
			if ( ! $creating || ! $product instanceof WC_Product ) {
				return;
			}
			$this->enqueue_if_eligible( absint( $product->get_id() ), 'autopilot' );
		}

		/**
		 * Evaluates opt-in Auto-Pilot state, connection status, and credits before queuing.
		 *
		 * @param int    $product_id WooCommerce product post ID.
		 * @param string $source     Queue trigger source ('autopilot' or 'bulk').
		 * @return bool True when scheduled.
		 */
		public function enqueue_if_eligible( $product_id, $source = 'autopilot' ) {
			$product_id = absint( $product_id );
			if ( ! $product_id || ! class_exists( 'IPCS_Plugin' ) || ! class_exists( 'IPCS_API' ) ) {
				return false;
			}

			if ( 'autopilot' === $source ) {
				$settings = IPCS_Plugin::get_settings();
				if ( empty( $settings['autopilot_enabled'] ) ) {
					return false;
				}
			}

			if ( ! IPCS_API::is_connected() ) {
				return false;
			}

			if ( '1' === (string) get_post_meta( $product_id, '_ipcs_optimized', true ) ) {
				return false;
			}

			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			if ( ! $product || ! absint( $product->get_image_id() ) ) {
				return false;
			}

			return self::enqueue_product( $product_id, $source );
		}

		/**
		 * Enqueues a product optimization job via WooCommerce Action Scheduler.
		 *
		 * @param int    $product_id WooCommerce product post ID.
		 * @param string $source     Origin tag ('bulk' or 'autopilot').
		 * @return bool True when newly enqueued.
		 */
		public static function enqueue_product( $product_id, $source = 'bulk' ) {
			$product_id = absint( $product_id );
			$source     = sanitize_key( (string) $source );

			if ( ! $product_id || ! self::has_action_scheduler() ) {
				return false;
			}

			$args = array(
				'product_id' => $product_id,
				'source'     => $source,
			);

			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::ACTION_HOOK, $args, self::ACTION_GROUP ) ) {
				return false;
			}

			$action_id = as_enqueue_async_action( self::ACTION_HOOK, $args, self::ACTION_GROUP );
			return ! empty( $action_id );
		}

		/**
		 * Executes a scheduled single-product optimization job safely in the background.
		 *
		 * @param int    $product_id WooCommerce product post ID.
		 * @param string $source     Trigger source ('bulk' or 'autopilot').
		 */
		public function handle_scheduled_product( $product_id, $source = 'bulk' ) {
			$product_id = absint( $product_id );
			if ( ! $product_id || ! class_exists( 'IPCS_Processor' ) ) {
				return;
			}

			$result = IPCS_Processor::get_instance()->process_product( $product_id );
			$state  = get_transient( 'ipcs_bulk_status' );

			if ( is_array( $state ) && 'bulk' === $source ) {
				if ( is_wp_error( $result ) ) {
					$state['failed']     = isset( $state['failed'] ) ? absint( $state['failed'] ) + 1 : 1;
					$state['last_error'] = sanitize_text_field( $result->get_error_message() );

					// Stop remaining queued jobs if the site runs out of credits.
					if ( 'ipcs_insufficient_credits' === $result->get_error_code() && function_exists( 'as_unschedule_all_actions' ) ) {
						as_unschedule_all_actions( self::ACTION_HOOK, array(), self::ACTION_GROUP );
						$state['stopped_credits'] = true;
					}
				} else {
					$state['completed'] = isset( $state['completed'] ) ? absint( $state['completed'] ) + 1 : 1;
				}
				$state['updated_at'] = gmdate( 'c' );
				set_transient( 'ipcs_bulk_status', $state, 6 * HOUR_IN_SECONDS );
			}
		}

		/**
		 * Returns the current count of pending/in-progress Action Scheduler jobs.
		 *
		 * @return int
		 */
		public static function get_pending_count() {
			if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
				return 0;
			}

			$pending = as_get_scheduled_actions(
				array(
					'hook'     => self::ACTION_HOOK,
					'group'    => self::ACTION_GROUP,
					'status'   => array( 'pending', 'in-progress' ),
					'per_page' => 200,
				),
				'ids'
			);

			return is_array( $pending ) ? count( $pending ) : 0;
		}
	}
}
