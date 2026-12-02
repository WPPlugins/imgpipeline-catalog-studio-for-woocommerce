<?php
/**
 * Local WooCommerce Catalog Health Auditor for ImgPipeline Catalog Studio.
 *
 * Scans product featured and gallery images 100% locally inside WordPress
 * with zero external API calls. Flags non-square aspect ratios, low-resolution
 * assets, raw camera/supplier filenames, and missing image alt text.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IPCS_Audit' ) ) {

	/**
	 * Performs 100% local WooCommerce product image health audits.
	 */
	class IPCS_Audit {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_Audit|null
		 */
		private static $instance = null;

		/**
		 * Transient key storing the latest cached catalog audit summary.
		 *
		 * @var string
		 */
		const CACHE_KEY = 'ipcs_audit_summary';

		/**
		 * Maximum products scanned per full audit pass to protect shared hosting memory.
		 *
		 * @var int
		 */
		const MAX_SCAN_PRODUCTS = 500;

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_Audit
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
			add_action( 'save_post_product', array( $this, 'invalidate_cache' ) );
			add_action( 'woocommerce_update_product', array( $this, 'invalidate_cache' ) );
			add_action( 'woocommerce_new_product', array( $this, 'invalidate_cache' ) );
			add_action( 'deleted_post', array( $this, 'invalidate_cache' ) );
		}

		/**
		 * Clears the cached catalog audit transient.
		 */
		public function invalidate_cache() {
			delete_transient( self::CACHE_KEY );
		}

		/**
		 * Evaluates whether a filename looks like a raw camera, phone, or supplier dump.
		 *
		 * @param string $filename File basename without directory path.
		 * @return bool
		 */
		public static function is_raw_filename( $filename ) {
			$basename = pathinfo( (string) $filename, PATHINFO_FILENAME );
			$basename = trim( $basename );

			if ( '' === $basename ) {
				return true;
			}

			// Purely numeric or hex hash filenames (e.g., 10492837, a8f9c2e1b4d3).
			if ( preg_match( '/^\d{3,}$/', $basename ) ) {
				return true;
			}
			if ( preg_match( '/^[0-9a-f]{10,}$/i', $basename ) ) {
				return true;
			}

			// Common camera, phone, messenger, screenshot, and generic supplier prefixes.
			if ( preg_match( '/^(img|dsc|dscn|dscf|pxl|mvimg|dcim|photo|image|pic|picture|whatsapp|screenshot|screen[\s_-]?shot|unnamed|untitled|capture|scan|snapseed|file|asset|media|product|sku|item|final|copy|temp|tmp)[\s_\-0-9]*$/i', $basename ) ) {
				return true;
			}

			// Explicit WhatsApp / Screenshot prefixes even with timestamps or suffixes.
			if ( preg_match( '/^(whatsapp[\s_-]?image|screenshot[\s_-]?\d|img[\s_-]\d{3,}|dsc[\s_-]?\d{3,}|pxl[\s_-]\d{4,})/i', $basename ) ) {
				return true;
			}

			// UUID-style filenames.
			if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $basename ) ) {
				return true;
			}

			return false;
		}

		/**
		 * Inspects a single WordPress media attachment locally without external requests.
		 *
		 * @param int $attachment_id Attachment post ID.
		 * @return array
		 */
		public static function inspect_attachment( $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! $attachment_id ) {
				return array(
					'attachment_id' => 0,
					'exists'        => false,
					'width'         => 0,
					'height'        => 0,
					'aspect_ratio'  => 0.0,
					'filename'      => '',
					'alt_text'      => '',
					'thumb_url'     => '',
					'full_url'      => '',
					'issues'        => array( 'missing_image' ),
				);
			}

			$meta      = wp_get_attachment_metadata( $attachment_id );
			$width     = is_array( $meta ) && isset( $meta['width'] ) ? absint( $meta['width'] ) : 0;
			$height    = is_array( $meta ) && isset( $meta['height'] ) ? absint( $meta['height'] ) : 0;
			$full_src  = wp_get_attachment_image_src( $attachment_id, 'full' );
			$thumb_src = wp_get_attachment_image_src( $attachment_id, 'woocommerce_thumbnail' );
			if ( ! $thumb_src ) {
				$thumb_src = wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
			}

			if ( ( 0 === $width || 0 === $height ) && is_array( $full_src ) ) {
				$width  = isset( $full_src[1] ) ? absint( $full_src[1] ) : $width;
				$height = isset( $full_src[2] ) ? absint( $full_src[2] ) : $height;
			}

			$file_path = get_attached_file( $attachment_id );
			if ( ( 0 === $width || 0 === $height ) && is_string( $file_path ) && '' !== $file_path && file_exists( $file_path ) ) {
				$img_size = wp_getimagesize( $file_path );
				if ( is_array( $img_size ) && ! empty( $img_size[0] ) && ! empty( $img_size[1] ) ) {
					$width  = absint( $img_size[0] );
					$height = absint( $img_size[1] );
				}
			}

			$filename = '';
			if ( is_string( $file_path ) && '' !== $file_path ) {
				$filename = wp_basename( $file_path );
			} elseif ( is_array( $meta ) && ! empty( $meta['file'] ) ) {
				$filename = wp_basename( (string) $meta['file'] );
			} elseif ( is_array( $full_src ) && ! empty( $full_src[0] ) ) {
				$parsed_path = wp_parse_url( $full_src[0], PHP_URL_PATH );
				$filename    = is_string( $parsed_path ) ? wp_basename( $parsed_path ) : '';
			}

			$alt_text = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
			$issues   = array();
			$ratio    = 0.0;

			if ( $width > 0 && $height > 0 ) {
				$max_dim = max( $width, $height );
				$ratio   = round( $width / $height, 2 );

				if ( ( abs( $width - $height ) / $max_dim ) > 0.05 ) {
					$issues[] = 'non_square';
				}
				if ( $width < 1000 || $height < 1000 ) {
					$issues[] = 'low_res';
				}
			} else {
				$issues[] = 'low_res';
			}

			if ( self::is_raw_filename( $filename ) ) {
				$issues[] = 'raw_filename';
			}

			if ( '' === $alt_text || self::is_raw_filename( $alt_text ) ) {
				$issues[] = 'missing_alt';
			}

			return array(
				'attachment_id' => $attachment_id,
				'exists'        => true,
				'width'         => $width,
				'height'        => $height,
				'aspect_ratio'  => $ratio,
				'filename'      => $filename,
				'alt_text'      => $alt_text,
				'thumb_url'     => is_array( $thumb_src ) && ! empty( $thumb_src[0] ) ? esc_url_raw( $thumb_src[0] ) : ( is_array( $full_src ) && ! empty( $full_src[0] ) ? esc_url_raw( $full_src[0] ) : '' ),
				'full_url'      => is_array( $full_src ) && ! empty( $full_src[0] ) ? esc_url_raw( $full_src[0] ) : '',
				'issues'        => array_values( array_unique( $issues ) ),
			);
		}

		/**
		 * Audits a single WooCommerce product (featured + gallery images).
		 *
		 * @param WC_Product $product WooCommerce product object.
		 * @return array
		 */
		public static function audit_product( $product ) {
			$product_id  = $product->get_id();
			$featured_id = absint( $product->get_image_id() );
			$gallery_ids = array_values( array_filter( array_map( 'absint', (array) $product->get_gallery_image_ids() ) ) );

			$featured = self::inspect_attachment( $featured_id );
			$issues   = $featured['issues'];

			$gallery_flagged_count = 0;
			$gallery_items         = array();

			foreach ( $gallery_ids as $gid ) {
				$g_info          = self::inspect_attachment( $gid );
				$gallery_items[] = $g_info;
				if ( ! empty( $g_info['issues'] ) ) {
					++$gallery_flagged_count;
					foreach ( $g_info['issues'] as $g_issue ) {
						if ( 'missing_image' !== $g_issue ) {
							$issues[] = $g_issue;
						}
					}
				}
			}

			$issues          = array_values( array_unique( $issues ) );
			$is_optimized    = '1' === (string) get_post_meta( $product_id, '_ipcs_optimized', true );
			$original_att_id = absint( get_post_meta( $product_id, '_ipcs_original_attachment_id', true ) );
			$backup_id       = sanitize_text_field( (string) get_post_meta( $product_id, '_ipcs_backup_id', true ) );
			$has_local_orig  = $original_att_id > 0 && wp_attachment_is_image( $original_att_id ) && 'trash' !== get_post_status( $original_att_id );
			$can_undo        = $is_optimized && ( $has_local_orig || '' !== $backup_id );
			$original_url    = '';

			if ( $has_local_orig ) {
				$orig_src = wp_get_attachment_image_src( $original_att_id, 'medium' );
				if ( ! $orig_src ) {
					$orig_src = wp_get_attachment_image_src( $original_att_id, 'full' );
				}
				if ( is_array( $orig_src ) && ! empty( $orig_src[0] ) ) {
					$original_url = esc_url_raw( $orig_src[0] );
				}
			}

			$score = 100;
			if ( in_array( 'missing_image', $issues, true ) ) {
				$score = 0;
			} else {
				if ( in_array( 'non_square', $issues, true ) ) {
					$score -= 35;
				}
				if ( in_array( 'low_res', $issues, true ) ) {
					$score -= 30;
				}
				if ( in_array( 'raw_filename', $issues, true ) ) {
					$score -= 15;
				}
				if ( in_array( 'missing_alt', $issues, true ) ) {
					$score -= 20;
				}
				$score = max( 0, $score );
			}

			$cat_names = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );
			$category  = ( ! is_wp_error( $cat_names ) && ! empty( $cat_names ) ) ? sanitize_text_field( (string) $cat_names[0] ) : '';

			return array(
				'product_id'            => $product_id,
				'title'                 => $product->get_name(),
				'sku'                   => (string) $product->get_sku(),
				'category'              => $category,
				'status'                 => $product->get_status(),
				'edit_url'               => (string) get_edit_post_link( $product_id, 'raw' ),
				'attachment_id'          => $featured_id,
				'original_attachment_id' => $has_local_orig ? $original_att_id : 0,
				'thumb_url'              => $featured['thumb_url'],
				'full_url'              => $featured['full_url'],
				'width'                 => $featured['width'],
				'height'                => $featured['height'],
				'filename'              => $featured['filename'],
				'alt_text'              => $featured['alt_text'],
				'gallery_count'         => count( $gallery_ids ),
				'gallery_flagged_count' => $gallery_flagged_count,
				'issues'                => $issues,
				'has_issues'            => ! empty( $issues ),
				'can_fix'               => $featured_id > 0,
				'score'                 => $score,
				'is_optimized'          => $is_optimized,
				'can_undo'              => $can_undo,
				'original_thumb_url'    => $original_url,
				'optimized_at'          => sanitize_text_field( (string) get_post_meta( $product_id, '_ipcs_optimized_at', true ) ),
			);
		}

		/**
		 * Runs or loads the 100% local catalog health audit across WooCommerce products.
		 *
		 * @param bool $force_refresh Bypass transient cache when true.
		 * @return array
		 */
		public function get_catalog_audit( $force_refresh = false ) {
			if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_products' ) ) {
				return $this->empty_audit();
			}

			if ( ! $force_refresh ) {
				$cached = get_transient( self::CACHE_KEY );
				if ( is_array( $cached ) && isset( $cached['summary'] ) && isset( $cached['items'] ) ) {
					return $cached;
				}
			}

			$items        = array();
			$batch_size   = 100;
			$page         = 1;
			$scanned      = 0;
			$total_found  = 0;
			$score_sum    = 0;
			$flagged_ids  = array();

			$counts = array(
				'total'         => 0,
				'healthy'       => 0,
				'flagged'       => 0,
				'non_square'    => 0,
				'low_res'       => 0,
				'raw_filename'  => 0,
				'missing_alt'   => 0,
				'missing_image' => 0,
				'optimized'     => 0,
			);

			while ( $scanned < self::MAX_SCAN_PRODUCTS ) {
				$query = wc_get_products(
					array(
						'status'   => array( 'publish', 'draft', 'private' ),
						'limit'    => $batch_size,
						'page'     => $page,
						'orderby'  => 'date',
						'order'    => 'DESC',
						'paginate' => true,
					)
				);

				if ( ! is_object( $query ) || empty( $query->products ) ) {
					break;
				}

				if ( 1 === $page && isset( $query->total ) ) {
					$total_found = absint( $query->total );
				}

				foreach ( $query->products as $product ) {
					if ( ! $product instanceof WC_Product ) {
						continue;
					}

					$row       = self::audit_product( $product );
					$items[]   = $row;
					$score_sum += $row['score'];
					++$scanned;
					++$counts['total'];

					if ( $row['is_optimized'] ) {
						++$counts['optimized'];
					}

					if ( $row['has_issues'] ) {
						++$counts['flagged'];
						if ( $row['can_fix'] ) {
							$flagged_ids[] = $row['product_id'];
						}
					} else {
						++$counts['healthy'];
					}

					foreach ( $row['issues'] as $issue_code ) {
						if ( isset( $counts[ $issue_code ] ) ) {
							++$counts[ $issue_code ];
						}
					}

					if ( $scanned >= self::MAX_SCAN_PRODUCTS ) {
						break;
					}
				}

				if ( count( $query->products ) < $batch_size ) {
					break;
				}
				++$page;
			}

			// Sort products with most issues first so store owners see highest-impact fixes immediately.
			usort(
				$items,
				function ( $a, $b ) {
					if ( $a['score'] !== $b['score'] ) {
						return $a['score'] <=> $b['score'];
					}
					return $b['product_id'] <=> $a['product_id'];
				}
			);

			$health_score = $counts['total'] > 0 ? (int) round( $score_sum / $counts['total'] ) : 0;

			$result = array(
				'summary'     => array(
					'health_score'     => $health_score,
					'total_catalog'    => max( $total_found, $counts['total'] ),
					'scanned_count'    => $counts['total'],
					'truncated'        => $total_found > self::MAX_SCAN_PRODUCTS,
					'healthy_count'    => $counts['healthy'],
					'flagged_count'    => $counts['flagged'],
					'non_square_count' => $counts['non_square'],
					'low_res_count'    => $counts['low_res'],
					'raw_file_count'   => $counts['raw_filename'],
					'missing_alt'      => $counts['missing_alt'],
					'missing_image'    => $counts['missing_image'],
					'optimized_count'  => $counts['optimized'],
					'fixable_flagged'  => count( $flagged_ids ),
					'scanned_at'       => gmdate( 'c' ),
				),
				'flagged_ids' => $flagged_ids,
				'items'       => $items,
			);

			set_transient( self::CACHE_KEY, $result, 15 * MINUTE_IN_SECONDS );
			return $result;
		}

		/**
		 * Filters and paginates audit rows for the admin table.
		 *
		 * @param array  $audit    Full catalog audit array.
		 * @param string $filter   Filter key (all|flagged|non_square|low_res|raw_filename|missing_alt|optimized).
		 * @param string $search   Optional search term matching product title or SKU.
		 * @param int    $page     1-based page index.
		 * @param int    $per_page Items per page.
		 * @return array
		 */
		public static function filter_audit_items( $audit, $filter = 'all', $search = '', $page = 1, $per_page = 25 ) {
			$items    = isset( $audit['items'] ) && is_array( $audit['items'] ) ? $audit['items'] : array();
			$filter   = sanitize_key( (string) $filter );
			$search   = strtolower( trim( sanitize_text_field( (string) $search ) ) );
			$page     = max( 1, absint( $page ) );
			$per_page = min( 100, max( 5, absint( $per_page ) ) );

			$filtered = array();
			foreach ( $items as $row ) {
				if ( 'flagged' === $filter && empty( $row['has_issues'] ) ) {
					continue;
				} elseif ( 'optimized' === $filter && empty( $row['is_optimized'] ) ) {
					continue;
				} elseif ( in_array( $filter, array( 'non_square', 'low_res', 'raw_filename', 'missing_alt', 'missing_image' ), true ) ) {
					if ( ! in_array( $filter, (array) $row['issues'], true ) ) {
						continue;
					}
				}

				if ( '' !== $search ) {
					$haystack = strtolower( (string) $row['title'] . ' ' . (string) $row['sku'] . ' ' . (string) $row['filename'] );
					if ( false === strpos( $haystack, $search ) ) {
						continue;
					}
				}

				$filtered[] = $row;
			}

			$total_filtered = count( $filtered );
			$total_pages    = max( 1, (int) ceil( $total_filtered / $per_page ) );
			$page           = min( $page, $total_pages );
			$offset         = ( $page - 1 ) * $per_page;

			return array(
				'items'          => array_slice( $filtered, $offset, $per_page ),
				'total_filtered' => $total_filtered,
				'page'           => $page,
				'per_page'       => $per_page,
				'total_pages'    => $total_pages,
			);
		}

		/**
		 * Returns an empty audit structure when WooCommerce is inactive or catalog has zero products.
		 *
		 * @return array
		 */
		private function empty_audit() {
			return array(
				'summary'     => array(
					'health_score'     => 0,
					'total_catalog'    => 0,
					'scanned_count'    => 0,
					'truncated'        => false,
					'healthy_count'    => 0,
					'flagged_count'    => 0,
					'non_square_count' => 0,
					'low_res_count'    => 0,
					'raw_file_count'   => 0,
					'missing_alt'      => 0,
					'missing_image'    => 0,
					'optimized_count'  => 0,
					'fixable_flagged'  => 0,
					'scanned_at'       => gmdate( 'c' ),
				),
				'flagged_ids' => array(),
				'items'       => array(),
			);
		}
	}
}
