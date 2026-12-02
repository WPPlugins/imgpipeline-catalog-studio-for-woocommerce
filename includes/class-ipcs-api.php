<?php
/**
 * WordPress HTTP API Client for ImgPipeline Studio API.
 *
 * Uses strictly native WordPress HTTP API functions (wp_remote_post /
 * wp_remote_get) to communicate with https://api.imgpipeline.com/api/woocommerce/*
 * only on explicit administrator action or opt-in Auto-Pilot events.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IPCS_API' ) ) {

	/**
	 * Handles connection registration, balance sync, studio cutout calls,
	 * cloud backup restore downloads, and optional Stripe checkout creation.
	 */
	class IPCS_API {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_API|null
		 */
		private static $instance = null;

		/**
		 * Option key storing connection credentials and cached credit balances.
		 *
		 * @var string
		 */
		const CONNECTION_OPTION = 'ipcs_connection';

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_API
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
			// Stateless HTTP client; initialized on demand.
		}

		/**
		 * Returns the stored connection payload merged with clean defaults.
		 *
		 * @return array
		 */
		public static function get_connection() {
			$defaults = array(
				'site_id'          => '',
				'canonical_domain' => '',
				'site_url'         => '',
				'site_name'        => '',
				'api_token'        => '',
				'linked_account'   => false,
				'plan'             => 'free',
				'processed_count'  => 0,
				'balance'          => array(
					'free_credits'    => 0,
					'monthly_credits' => 0,
					'impulse_credits' => 0,
					'total_credits'   => 0,
				),
				'upgrade_url'      => 'https://imgpipeline.com/tools/woocommerce-catalog-studio#pricing',
				'plans'            => array(),
				'connected_at'     => '',
				'last_synced_at'   => '',
			);

			$saved = get_option( self::CONNECTION_OPTION, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}

			$merged = wp_parse_args( $saved, $defaults );
			if ( ! is_array( $merged['balance'] ) ) {
				$merged['balance'] = $defaults['balance'];
			} else {
				$merged['balance'] = wp_parse_args( $merged['balance'], $defaults['balance'] );
			}

			return $merged;
		}

		/**
		 * Checks whether this WooCommerce site has an active API token stored.
		 *
		 * @return bool
		 */
		public static function is_connected() {
			$conn = self::get_connection();
			return ! empty( $conn['api_token'] ) && ! empty( $conn['site_id'] );
		}

		/**
		 * Returns sanitized public connection data safe to send to admin JS (never exposes raw api_token).
		 *
		 * @return array
		 */
		public static function get_public_connection_state() {
			$conn = self::get_connection();
			return array(
				'connected'        => ! empty( $conn['api_token'] ) && ! empty( $conn['site_id'] ),
				'site_id'          => sanitize_text_field( (string) $conn['site_id'] ),
				'canonical_domain' => sanitize_text_field( (string) $conn['canonical_domain'] ),
				'site_name'        => sanitize_text_field( (string) $conn['site_name'] ),
				'linked_account'   => ! empty( $conn['linked_account'] ),
				'plan'             => sanitize_key( (string) $conn['plan'] ),
				'processed_count'  => absint( $conn['processed_count'] ),
				'balance'          => array(
					'free_credits'    => absint( $conn['balance']['free_credits'] ),
					'monthly_credits' => absint( $conn['balance']['monthly_credits'] ),
					'impulse_credits' => absint( $conn['balance']['impulse_credits'] ),
					'total_credits'   => absint( $conn['balance']['total_credits'] ),
				),
				'upgrade_url'      => esc_url_raw( (string) $conn['upgrade_url'] ),
				'plans'            => is_array( $conn['plans'] ) ? $conn['plans'] : array(),
				'last_synced_at'   => sanitize_text_field( (string) $conn['last_synced_at'] ),
			);
		}

		/**
		 * Persists connection state returned by /connect or /status.
		 *
		 * @param array  $data          API response array.
		 * @param string $existing_token Existing API token to retain when response omits api_token.
		 * @return array
		 */
		public static function save_connection_from_response( $data, $existing_token = '' ) {
			$current = self::get_connection();
			$token   = ! empty( $data['api_token'] )
				? sanitize_text_field( (string) $data['api_token'] )
				: ( '' !== $existing_token ? $existing_token : $current['api_token'] );

			$raw_balance = isset( $data['balance'] ) && is_array( $data['balance'] ) ? $data['balance'] : $current['balance'];
			$balance     = array(
				'free_credits'    => isset( $raw_balance['free_credits'] ) ? absint( $raw_balance['free_credits'] ) : 0,
				'monthly_credits' => isset( $raw_balance['monthly_credits'] ) ? absint( $raw_balance['monthly_credits'] ) : 0,
				'impulse_credits' => isset( $raw_balance['impulse_credits'] ) ? absint( $raw_balance['impulse_credits'] ) : 0,
				'total_credits'   => isset( $raw_balance['total_credits'] ) ? absint( $raw_balance['total_credits'] ) : 0,
			);

			$plans = array();
			if ( isset( $data['plans'] ) && is_array( $data['plans'] ) ) {
				foreach ( $data['plans'] as $plan_item ) {
					if ( ! is_array( $plan_item ) || empty( $plan_item['tier'] ) ) {
						continue;
					}
					$plans[] = array(
						'tier'          => sanitize_key( (string) $plan_item['tier'] ),
						'billing_mode'  => isset( $plan_item['billing_mode'] ) ? sanitize_key( (string) $plan_item['billing_mode'] ) : 'one_time',
						'name'          => isset( $plan_item['name'] ) ? sanitize_text_field( (string) $plan_item['name'] ) : '',
						'credits'       => isset( $plan_item['credits'] ) ? absint( $plan_item['credits'] ) : 0,
						'price_usd'     => isset( $plan_item['price_usd'] ) ? (float) $plan_item['price_usd'] : 0.0,
						'per_image_usd' => isset( $plan_item['per_image_usd'] ) ? sanitize_text_field( (string) $plan_item['per_image_usd'] ) : '',
						'max_rollover'  => isset( $plan_item['max_rollover'] ) ? absint( $plan_item['max_rollover'] ) : 0,
						'popular'       => ! empty( $plan_item['popular'] ),
					);
				}
			} else {
				$plans = $current['plans'];
			}

			$next = array(
				'site_id'          => isset( $data['site_id'] ) ? sanitize_text_field( (string) $data['site_id'] ) : $current['site_id'],
				'canonical_domain' => isset( $data['canonical_domain'] ) ? sanitize_text_field( (string) $data['canonical_domain'] ) : $current['canonical_domain'],
				'site_url'         => isset( $data['site_url'] ) ? esc_url_raw( (string) $data['site_url'] ) : home_url( '/' ),
				'site_name'        => isset( $data['site_name'] ) ? sanitize_text_field( (string) $data['site_name'] ) : get_bloginfo( 'name' ),
				'api_token'        => $token,
				'linked_account'   => isset( $data['linked_account'] ) ? (bool) $data['linked_account'] : (bool) $current['linked_account'],
				'plan'             => isset( $data['plan'] ) ? sanitize_key( (string) $data['plan'] ) : $current['plan'],
				'processed_count'  => isset( $data['processed_count'] ) ? absint( $data['processed_count'] ) : $current['processed_count'],
				'balance'          => $balance,
				'upgrade_url'      => isset( $data['upgrade_url'] ) ? esc_url_raw( (string) $data['upgrade_url'] ) : $current['upgrade_url'],
				'plans'            => $plans,
				'connected_at'     => '' !== $current['connected_at'] ? $current['connected_at'] : gmdate( 'c' ),
				'last_synced_at'   => gmdate( 'c' ),
			);

			update_option( self::CONNECTION_OPTION, $next, false );
			return $next;
		}

		/**
		 * Updates cached local balance after a studio /fix response.
		 *
		 * @param array $balance         Balance array from API.
		 * @param bool  $increment_count Whether to increment local processed count.
		 */
		public static function update_cached_balance( $balance, $increment_count = false ) {
			if ( ! is_array( $balance ) ) {
				return;
			}
			$conn = self::get_connection();
			if ( empty( $conn['site_id'] ) ) {
				return;
			}

			$conn['balance'] = array(
				'free_credits'    => isset( $balance['free_credits'] ) ? absint( $balance['free_credits'] ) : 0,
				'monthly_credits' => isset( $balance['monthly_credits'] ) ? absint( $balance['monthly_credits'] ) : 0,
				'impulse_credits' => isset( $balance['impulse_credits'] ) ? absint( $balance['impulse_credits'] ) : 0,
				'total_credits'   => isset( $balance['total_credits'] ) ? absint( $balance['total_credits'] ) : 0,
			);
			if ( $increment_count ) {
				$conn['processed_count'] = absint( $conn['processed_count'] ) + 1;
			}
			$conn['last_synced_at'] = gmdate( 'c' );
			update_option( self::CONNECTION_OPTION, $conn, false );
		}

		/**
		 * Clears stored local connection credentials.
		 */
		public static function disconnect() {
			delete_option( self::CONNECTION_OPTION );
		}

		/**
		 * Registers this WooCommerce store for 20 free lifetime studio cutouts,
		 * or links an existing ImgPipeline account API key.
		 *
		 * @param string $api_key Optional existing ImgPipeline API key.
		 * @return array|WP_Error
		 */
		public function connect_site( $api_key = '' ) {
			global $wp_version;

			$conn    = self::get_connection();
			$headers = array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			);

			if ( ! empty( $conn['api_token'] ) ) {
				$headers['Authorization'] = 'Bearer ' . $conn['api_token'];
			}

			$payload = array(
				'site_url'       => home_url( '/' ),
				'site_name'      => sanitize_text_field( (string) get_bloginfo( 'name' ) ),
				'wp_version'     => isset( $wp_version ) ? sanitize_text_field( (string) $wp_version ) : '',
				'wc_version'     => defined( 'WC_VERSION' ) ? sanitize_text_field( (string) WC_VERSION ) : '',
				'plugin_version' => IPCS_VERSION,
			);

			$clean_key = trim( sanitize_text_field( (string) $api_key ) );
			if ( '' !== $clean_key ) {
				$payload['api_key'] = $clean_key;
			}

			$response = $this->request_json( 'POST', 'connect', $payload, $headers, 20 );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			self::save_connection_from_response( $response );
			return self::get_public_connection_state();
		}

		/**
		 * Refreshes live credit balance, plan, and available upgrade packs from /status.
		 *
		 * @return array|WP_Error
		 */
		public function fetch_status() {
			$conn = self::get_connection();
			if ( empty( $conn['api_token'] ) ) {
				return new WP_Error(
					'ipcs_not_connected',
					__( 'Connect this store to ImgPipeline Studio first.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$response = $this->request_json(
				'GET',
				'status',
				null,
				array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $conn['api_token'],
				),
				15
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			self::save_connection_from_response( $response, $conn['api_token'] );
			return self::get_public_connection_state();
		}

		/**
		 * Calls POST /api/woocommerce/fix to generate a 2048x2048 1:1 studio cutout and SEO package.
		 *
		 * @param array $payload Request fields matching /api/woocommerce/fix contract.
		 * @return array|WP_Error
		 */
		public function fix_image( $payload ) {
			$conn = self::get_connection();
			if ( empty( $conn['api_token'] ) ) {
				return new WP_Error(
					'ipcs_not_connected',
					__( 'Connect this store to ImgPipeline Studio before optimizing images.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$response = $this->request_json(
				'POST',
				'fix',
				$payload,
				array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $conn['api_token'],
				),
				65
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			if ( isset( $response['balance'] ) && is_array( $response['balance'] ) ) {
				self::update_cached_balance( $response['balance'], true );
			}

			return $response;
		}

		/**
		 * Downloads an archived original product image binary from GET /api/woocommerce/backup/:backupId.
		 *
		 * @param string $backup_id Cloud backup identifier.
		 * @return array|WP_Error Array with 'binary' and 'content_type' keys on success.
		 */
		public function download_backup( $backup_id ) {
			$conn = self::get_connection();
			if ( empty( $conn['api_token'] ) ) {
				return new WP_Error(
					'ipcs_not_connected',
					__( 'The original local Media Library attachment is no longer available. Reconnect this store to ImgPipeline Studio to restore the archived cloud backup.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$clean_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $backup_id );
			if ( '' === $clean_id ) {
				return new WP_Error(
					'ipcs_invalid_backup_id',
					__( 'Invalid backup identifier.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$url      = IPCS_API_BASE . 'backup/' . rawurlencode( $clean_id );
			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 30,
					'sslverify' => true,
					'headers'   => array(
						'Authorization' => 'Bearer ' . $conn['api_token'],
						'User-Agent'    => 'ImgPipeline-WooCommerce/' . IPCS_VERSION,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'ipcs_network_error',
					$response->get_error_message()
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );

			if ( 200 !== $code || '' === $body ) {
				return new WP_Error(
					'ipcs_backup_unavailable',
					__( 'Cloud backup image could not be retrieved.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );

			return array(
				'binary'       => $body,
				'content_type' => $content_type,
			);
		}

		/**
		 * Creates an optional Stripe Checkout session for credit packs or monthly Auto-Pilot plans.
		 *
		 * @param string $tier       Allowed tier identifier.
		 * @param string $return_url Admin URL to redirect after checkout.
		 * @return array|WP_Error
		 */
		public function create_checkout( $tier, $return_url ) {
			$conn = self::get_connection();
			if ( empty( $conn['api_token'] ) ) {
				return new WP_Error(
					'ipcs_not_connected',
					__( 'Connect this store before purchasing additional studio credits.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$allowed_tiers = array(
				'woo_400',
				'woo_1200',
				'woo_3500',
				'woo_sub_300',
				'woo_sub_1000',
				'woo_sub_3000',
			);
			$clean_tier    = sanitize_key( (string) $tier );
			if ( ! in_array( $clean_tier, $allowed_tiers, true ) ) {
				return new WP_Error(
					'ipcs_invalid_tier',
					__( 'Selected plan tier is not valid.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$safe_return = esc_url_raw( $return_url );

			return $this->request_json(
				'POST',
				'checkout',
				array(
					'tier'       => $clean_tier,
					'return_url' => $safe_return,
					'cancel_url' => $safe_return,
				),
				array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $conn['api_token'],
				),
				20
			);
		}

		/**
		 * Executes a JSON HTTP request against https://api.imgpipeline.com/api/woocommerce/*.
		 *
		 * @param string     $method   HTTP method ('GET' or 'POST').
		 * @param string     $endpoint Relative endpoint path.
		 * @param array|null $body     Optional JSON body array.
		 * @param array      $headers  HTTP headers.
		 * @param int        $timeout  Request timeout in seconds.
		 * @return array|WP_Error
		 */
		private function request_json( $method, $endpoint, $body = null, $headers = array(), $timeout = 20 ) {
			$url = IPCS_API_BASE . ltrim( (string) $endpoint, '/' );

			$headers['User-Agent'] = 'ImgPipeline-WooCommerce/' . IPCS_VERSION;

			$args = array(
				'method'    => $method,
				'timeout'   => absint( $timeout ),
				'sslverify' => true,
				'headers'   => $headers,
			);

			if ( 'POST' === $method && null !== $body ) {
				$encoded = wp_json_encode( $body );
				if ( false === $encoded ) {
					return new WP_Error(
						'ipcs_encode_error',
						__( 'Could not encode API request payload.', 'imgpipeline-catalog-studio-for-woocommerce' )
					);
				}
				$args['body'] = $encoded;
			}

			$response = ( 'GET' === $method ) ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'ipcs_network_error',
					$response->get_error_message()
				);
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$raw    = wp_remote_retrieve_body( $response );
			$data   = json_decode( $raw, true );

			if ( ! is_array( $data ) ) {
				return new WP_Error(
					'ipcs_invalid_response',
					__( 'Unexpected response from ImgPipeline Studio API.', 'imgpipeline-catalog-studio-for-woocommerce' ),
					array( 'status' => $status )
				);
			}

			$raw_code = '';
			if ( isset( $data['code'] ) && is_string( $data['code'] ) ) {
				$raw_code = strtoupper( trim( $data['code'] ) );
			} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) && preg_match( '/^[A-Z0-9_]+$/', trim( $data['error'] ) ) ) {
				$raw_code = strtoupper( trim( $data['error'] ) );
			}

			$human_msg = '';
			if ( isset( $data['message'] ) && '' !== trim( (string) $data['message'] ) ) {
				$human_msg = sanitize_text_field( (string) $data['message'] );
			} elseif ( isset( $data['error'] ) && '' !== trim( (string) $data['error'] ) && $raw_code !== strtoupper( trim( (string) $data['error'] ) ) ) {
				$human_msg = sanitize_text_field( (string) $data['error'] );
			}

			if ( 402 === $status || 'INSUFFICIENT_CREDITS' === $raw_code ) {
				if ( isset( $data['balance'] ) && is_array( $data['balance'] ) ) {
					self::update_cached_balance( $data['balance'], false );
				}
				return new WP_Error(
					'ipcs_insufficient_credits',
					'' !== $human_msg
						? $human_msg
						: __( 'Your studio credit balance is 0. Top up credits or choose a monthly Auto-Pilot plan to continue.', 'imgpipeline-catalog-studio-for-woocommerce' ),
					array(
						'status'      => 402,
						'upgrade_url' => isset( $data['upgrade_url'] ) ? esc_url_raw( (string) $data['upgrade_url'] ) : '',
					)
				);
			}

			if ( $status < 200 || $status >= 300 || empty( $data['ok'] ) ) {
				$err_code = '' !== $raw_code ? 'ipcs_' . strtolower( sanitize_key( $raw_code ) ) : 'ipcs_api_error';
				$err_msg  = '' !== $human_msg
					? $human_msg
					: __( 'ImgPipeline Studio API returned an error.', 'imgpipeline-catalog-studio-for-woocommerce' );
				return new WP_Error( $err_code, $err_msg, array( 'status' => $status ) );
			}

			return $data;
		}
	}
}
