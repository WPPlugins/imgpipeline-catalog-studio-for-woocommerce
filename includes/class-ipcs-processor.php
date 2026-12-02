<?php
/**
 * Non-Destructive WooCommerce Product Image Processor & 1-Click Undo.
 *
 * Uses native WordPress Media APIs (WP_Filesystem, wp_upload_bits,
 * wp_insert_attachment, wp_generate_attachment_metadata) and WooCommerce
 * Product CRUD ($product->set_image_id, $product->set_gallery_image_ids).
 * Always preserves the original attachment ID locally for instant offline
 * 1-click Undo, with cloud archive backup restore fallback if deleted locally.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IPCS_Processor' ) ) {

	/**
	 * Processes WooCommerce product images through ImgPipeline Studio safely.
	 */
	class IPCS_Processor {

		/**
		 * Singleton instance.
		 *
		 * @var IPCS_Processor|null
		 */
		private static $instance = null;

		/**
		 * Maximum input image size accepted by the studio API (15 MB).
		 *
		 * @var int
		 */
		const MAX_IMAGE_BYTES = 15728640;

		/**
		 * Returns singleton instance.
		 *
		 * @return IPCS_Processor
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
			// Invoked on demand by Admin AJAX or Action Scheduler.
		}

		/**
		 * Optimizes a WooCommerce product's featured image (and optional gallery images).
		 *
		 * @param int   $product_id WooCommerce product post ID.
		 * @param array $overrides  Optional per-call setting overrides.
		 * @return array|WP_Error
		 */
		public function process_product( $product_id, $overrides = array() ) {
			$product_id = absint( $product_id );
			if ( ! $product_id || ! function_exists( 'wc_get_product' ) ) {
				return new WP_Error(
					'ipcs_invalid_product',
					__( 'Valid WooCommerce product ID required.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
				return new WP_Error(
					'ipcs_product_not_found',
					__( 'WooCommerce product not found.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$featured_id = absint( $product->get_image_id() );
			if ( ! $featured_id ) {
				return new WP_Error(
					'ipcs_no_featured_image',
					__( 'This product does not have a featured image assigned.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$settings = IPCS_Plugin::get_settings();
			if ( is_array( $overrides ) && ! empty( $overrides ) ) {
				$settings = wp_parse_args( IPCS_Plugin::sanitize_settings( wp_parse_args( $overrides, $settings ) ), $settings );
			}

			// Preserve original attachment ID before replacing so repeated optimizations never lose the original.
			$existing_original = absint( get_post_meta( $product_id, '_ipcs_original_attachment_id', true ) );
			$has_local_orig    = $existing_original > 0 && wp_attachment_is_image( $existing_original ) && 'trash' !== get_post_status( $existing_original );
			$source_att_id     = $has_local_orig ? $existing_original : $featured_id;

			$featured_res = $this->process_single_attachment( $product, $source_att_id, $settings );
			if ( is_wp_error( $featured_res ) ) {
				return $featured_res;
			}

			if ( ! $existing_original ) {
				update_post_meta( $product_id, '_ipcs_original_attachment_id', $featured_id );
				update_post_meta( $product_id, '_ipcs_original_alt', sanitize_text_field( (string) get_post_meta( $featured_id, '_wp_attachment_image_alt', true ) ) );
				update_post_meta( $product_id, '_ipcs_original_title', sanitize_text_field( (string) get_the_title( $featured_id ) ) );
			}

			$product->set_image_id( $featured_res['attachment_id'] );

			$gallery_processed = 0;
			if ( ! empty( $settings['apply_gallery_images'] ) ) {
				$gallery_ids = array_values( array_filter( array_map( 'absint', (array) $product->get_gallery_image_ids() ) ) );
				if ( ! empty( $gallery_ids ) ) {
					$saved_orig_gallery = (string) get_post_meta( $product_id, '_ipcs_original_gallery_ids', true );
					if ( '' === $saved_orig_gallery ) {
						update_post_meta( $product_id, '_ipcs_original_gallery_ids', implode( ',', $gallery_ids ) );
					}

					$new_gallery_ids   = array();
					$gallery_map       = array();
					$credits_exhausted = false;
					foreach ( $gallery_ids as $gid ) {
						$is_already_generated = '1' === (string) get_post_meta( $gid, '_ipcs_generated', true );
						if ( $credits_exhausted || $is_already_generated ) {
							$new_gallery_ids[] = $gid;
							continue;
						}
						$g_res = $this->process_single_attachment( $product, $gid, $settings );
						if ( is_wp_error( $g_res ) ) {
							$new_gallery_ids[] = $gid;
							if ( 'ipcs_insufficient_credits' === $g_res->get_error_code() ) {
								$credits_exhausted = true;
							}
							continue;
						}
						$new_gallery_ids[] = $g_res['attachment_id'];
						$gallery_map[ $gid ] = array(
							'new_id'    => $g_res['attachment_id'],
							'backup_id' => $g_res['backup_id'],
						);
						++$gallery_processed;
					}

					if ( ! empty( $gallery_map ) ) {
						update_post_meta( $product_id, '_ipcs_gallery_map', $gallery_map );
						$product->set_gallery_image_ids( $new_gallery_ids );
					}
				}
			}

			$product->save();

			update_post_meta( $product_id, '_ipcs_optimized', '1' );
			update_post_meta( $product_id, '_ipcs_optimized_at', gmdate( 'c' ) );
			update_post_meta( $product_id, '_ipcs_optimized_attachment_id', $featured_res['attachment_id'] );
			if ( ! empty( $featured_res['backup_id'] ) ) {
				update_post_meta( $product_id, '_ipcs_backup_id', sanitize_text_field( (string) $featured_res['backup_id'] ) );
			}
			if ( ! empty( $featured_res['seo'] ) && is_array( $featured_res['seo'] ) ) {
				update_post_meta( $product_id, '_ipcs_seo_meta', $featured_res['seo'] );
			}

			IPCS_Audit::get_instance()->invalidate_cache();

			$original_id  = absint( get_post_meta( $product_id, '_ipcs_original_attachment_id', true ) );
			$before_src   = $original_id ? wp_get_attachment_image_src( $original_id, 'medium' ) : false;
			$after_src    = wp_get_attachment_image_src( $featured_res['attachment_id'], 'medium' );
			$updated_row  = IPCS_Audit::audit_product( wc_get_product( $product_id ) );

			return array(
				'product_id'        => $product_id,
				'attachment_id'     => $featured_res['attachment_id'],
				'backup_id'         => $featured_res['backup_id'],
				'before_url'        => is_array( $before_src ) && ! empty( $before_src[0] ) ? esc_url_raw( $before_src[0] ) : '',
				'after_url'         => is_array( $after_src ) && ! empty( $after_src[0] ) ? esc_url_raw( $after_src[0] ) : '',
				'width'             => $featured_res['width'],
				'height'            => $featured_res['height'],
				'seo'               => $featured_res['seo'],
				'gallery_processed' => $gallery_processed,
				'product_row'       => $updated_row,
				'connection'        => IPCS_API::get_public_connection_state(),
			);
		}

		/**
		 * Restores the original product image and metadata in 1 click (offline local first, cloud archive fallback).
		 *
		 * @param int $product_id WooCommerce product post ID.
		 * @return array|WP_Error
		 */
		public function undo_product( $product_id ) {
			$product_id = absint( $product_id );
			if ( ! $product_id || ! function_exists( 'wc_get_product' ) ) {
				return new WP_Error(
					'ipcs_invalid_product',
					__( 'Valid WooCommerce product ID required.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
				return new WP_Error(
					'ipcs_product_not_found',
					__( 'WooCommerce product not found.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$original_att_id = absint( get_post_meta( $product_id, '_ipcs_original_attachment_id', true ) );
			$original_alt    = (string) get_post_meta( $product_id, '_ipcs_original_alt', true );
			$original_title  = sanitize_text_field( (string) get_post_meta( $product_id, '_ipcs_original_title', true ) );
			$backup_id       = sanitize_text_field( (string) get_post_meta( $product_id, '_ipcs_backup_id', true ) );
			$restored_from   = 'local';
			$restored_att_id = 0;

			if ( $original_att_id > 0 && wp_attachment_is_image( $original_att_id ) && 'trash' !== get_post_status( $original_att_id ) ) {
				$restored_att_id = $original_att_id;
				if ( '' !== $original_alt ) {
					update_post_meta( $restored_att_id, '_wp_attachment_image_alt', sanitize_text_field( $original_alt ) );
				}
			} elseif ( '' !== $backup_id ) {
				$cloud = IPCS_API::get_instance()->download_backup( $backup_id );
				if ( is_wp_error( $cloud ) ) {
					return $cloud;
				}

				$slug     = sanitize_title( $product->get_name() );
				$filename = ( '' !== $slug ? $slug : 'product-' . $product_id ) . '-original';
				$imported = $this->save_binary_as_attachment(
					$cloud['binary'],
					$filename,
					$product_id,
					'' !== $original_title ? $original_title : $product->get_name(),
					'',
					$original_alt
				);

				if ( is_wp_error( $imported ) ) {
					return $imported;
				}

				$restored_att_id = $imported['attachment_id'];
				$restored_from   = 'cloud_backup';
			} else {
				return new WP_Error(
					'ipcs_no_undo_backup',
					__( 'No original attachment or cloud backup is recorded for this product.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$product->set_image_id( $restored_att_id );

			$orig_gallery_csv = trim( (string) get_post_meta( $product_id, '_ipcs_original_gallery_ids', true ) );
			if ( '' !== $orig_gallery_csv ) {
				$orig_gallery_ids = array_values(
					array_filter(
						array_map( 'absint', explode( ',', $orig_gallery_csv ) ),
						function ( $id ) {
							return $id > 0 && wp_attachment_is_image( $id );
						}
					)
				);
				if ( ! empty( $orig_gallery_ids ) ) {
					$product->set_gallery_image_ids( $orig_gallery_ids );
				}
			}

			$product->save();

			delete_post_meta( $product_id, '_ipcs_optimized' );
			delete_post_meta( $product_id, '_ipcs_optimized_at' );
			delete_post_meta( $product_id, '_ipcs_optimized_attachment_id' );
			delete_post_meta( $product_id, '_ipcs_original_attachment_id' );
			delete_post_meta( $product_id, '_ipcs_original_alt' );
			delete_post_meta( $product_id, '_ipcs_original_title' );
			delete_post_meta( $product_id, '_ipcs_original_gallery_ids' );
			delete_post_meta( $product_id, '_ipcs_gallery_map' );
			delete_post_meta( $product_id, '_ipcs_backup_id' );
			delete_post_meta( $product_id, '_ipcs_seo_meta' );

			IPCS_Audit::get_instance()->invalidate_cache();

			$updated_row = IPCS_Audit::audit_product( wc_get_product( $product_id ) );

			return array(
				'product_id'    => $product_id,
				'attachment_id' => $restored_att_id,
				'restored_from' => $restored_from,
				'product_row'   => $updated_row,
			);
		}

		/**
		 * Sends a single attachment to /api/woocommerce/fix and saves the result as a new WP attachment.
		 *
		 * @param WC_Product $product       WooCommerce product object.
		 * @param int        $attachment_id Source attachment ID.
		 * @param array      $settings      Studio settings.
		 * @return array|WP_Error
		 */
		private function process_single_attachment( $product, $attachment_id, $settings ) {
			$product_id    = $product->get_id();
			$attachment_id = absint( $attachment_id );

			$cat_names = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );
			$category  = ( ! is_wp_error( $cat_names ) && ! empty( $cat_names ) ) ? sanitize_text_field( (string) $cat_names[0] ) : '';

			$payload = array(
				'product_title'        => sanitize_text_field( (string) $product->get_name() ),
				'product_category'     => $category,
				'sku'                  => sanitize_text_field( (string) $product->get_sku() ),
				'existing_description' => wp_strip_all_tags( (string) $product->get_short_description() ),
				'background_hex'       => IPCS_Plugin::sanitize_hex( $settings['background_hex'], '#FFFFFF' ),
				'padding_pct'          => absint( $settings['padding_pct'] ),
				'output_format'        => sanitize_key( (string) $settings['output_format'] ),
				'output_size'          => absint( $settings['output_size'] ),
				'add_shadow'           => ! empty( $settings['add_shadow'] ),
				'fix_lighting'         => ! empty( $settings['fix_lighting'] ),
				'generate_seo'         => ! empty( $settings['apply_seo_alt'] ) || ! empty( $settings['apply_seo_filename'] ),
				'wp_attachment_id'     => $attachment_id,
				'wp_product_id'        => $product_id,
			);

			$image_b64 = $this->read_local_attachment_base64( $attachment_id );
			if ( is_wp_error( $image_b64 ) ) {
				$public_url = wp_get_attachment_url( $attachment_id );
				if ( empty( $public_url ) ) {
					return $image_b64;
				}
				$payload['image_url'] = esc_url_raw( $public_url );
			} else {
				$payload['image_base64'] = $image_b64;
			}

			$api_res = IPCS_API::get_instance()->fix_image( $payload );
			if ( is_wp_error( $api_res ) ) {
				return $api_res;
			}

			$raw_b64 = isset( $api_res['processed_image_base64'] ) ? (string) $api_res['processed_image_base64'] : '';
			if ( '' === $raw_b64 ) {
				return new WP_Error(
					'ipcs_empty_image',
					__( 'Studio API returned an empty image payload.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes binary studio product image returned by ImgPipeline API.
			$binary = base64_decode( $raw_b64, true );
			if ( false === $binary || '' === $binary ) {
				return new WP_Error(
					'ipcs_decode_failed',
					__( 'Could not decode studio image payload.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$seo_raw = isset( $api_res['seo'] ) && is_array( $api_res['seo'] ) ? $api_res['seo'] : array();
			$seo     = array(
				'filename'         => isset( $seo_raw['filename'] ) ? sanitize_file_name( (string) $seo_raw['filename'] ) : '',
				'alt_text'         => isset( $seo_raw['alt_text'] ) ? sanitize_text_field( (string) $seo_raw['alt_text'] ) : '',
				'title'            => isset( $seo_raw['title'] ) ? sanitize_text_field( (string) $seo_raw['title'] ) : '',
				'caption'          => isset( $seo_raw['caption'] ) ? sanitize_text_field( (string) $seo_raw['caption'] ) : '',
				'meta_title'       => isset( $seo_raw['meta_title'] ) ? sanitize_text_field( (string) $seo_raw['meta_title'] ) : '',
				'meta_description' => isset( $seo_raw['meta_description'] ) ? sanitize_text_field( (string) $seo_raw['meta_description'] ) : '',
				'tags'             => isset( $seo_raw['tags'] ) && is_array( $seo_raw['tags'] ) ? array_values( array_map( 'sanitize_text_field', $seo_raw['tags'] ) ) : array(),
			);

			$base_slug = '';
			if ( ! empty( $settings['apply_seo_filename'] ) && '' !== $seo['filename'] ) {
				$base_slug = pathinfo( $seo['filename'], PATHINFO_FILENAME );
			}
			if ( '' === $base_slug ) {
				$base_slug = sanitize_title( $product->get_name() );
				if ( '' === $base_slug ) {
					$base_slug = 'product-' . $product_id;
				}
				$base_slug .= '-studio';
			}

			$att_title = '' !== $seo['title'] ? $seo['title'] : sanitize_text_field( (string) $product->get_name() );
			$att_alt   = '';
			if ( ! empty( $settings['apply_seo_alt'] ) && '' !== $seo['alt_text'] ) {
				$att_alt = $seo['alt_text'];
			} else {
				$existing_alt = sanitize_text_field( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
				$att_alt      = '' !== $existing_alt ? $existing_alt : sanitize_text_field( (string) $product->get_name() );
			}

			$saved = $this->save_binary_as_attachment(
				$binary,
				$base_slug,
				$product_id,
				$att_title,
				$seo['caption'],
				$att_alt
			);

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			update_post_meta( $saved['attachment_id'], '_ipcs_generated', '1' );
			update_post_meta( $saved['attachment_id'], '_ipcs_source_attachment_id', $attachment_id );
			update_post_meta( $saved['attachment_id'], '_ipcs_source_product_id', $product_id );

			return array(
				'attachment_id' => $saved['attachment_id'],
				'width'         => $saved['width'],
				'height'        => $saved['height'],
				'backup_id'     => isset( $api_res['backup_id'] ) ? sanitize_text_field( (string) $api_res['backup_id'] ) : '',
				'seo'           => $seo,
			);
		}

		/**
		 * Reads a local Media Library image safely via WP_Filesystem and base64-encodes it.
		 *
		 * @param int $attachment_id Attachment post ID.
		 * @return string|WP_Error
		 */
		private function read_local_attachment_base64( $attachment_id ) {
			$file_path = get_attached_file( $attachment_id );
			if ( ! is_string( $file_path ) || '' === $file_path || ! file_exists( $file_path ) ) {
				return new WP_Error(
					'ipcs_missing_local_file',
					__( 'Original product image file was not found on disk.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$uploads   = wp_upload_dir();
			$base_real = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
			$file_real = realpath( $file_path );

			if ( false === $base_real || false === $file_real || 0 !== strpos( $file_real, rtrim( $base_real, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
				return new WP_Error(
					'ipcs_invalid_file_path',
					__( 'Attachment file path is outside the WordPress uploads directory.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$size = filesize( $file_real );
			if ( false === $size || $size <= 0 || $size > self::MAX_IMAGE_BYTES ) {
				return new WP_Error(
					'ipcs_file_too_large',
					__( 'Product image exceeds the 15 MB studio processing limit.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			global $wp_filesystem;
			if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
				return new WP_Error(
					'ipcs_filesystem_unavailable',
					__( 'WordPress filesystem API is unavailable for reading the image.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$bytes = $wp_filesystem->get_contents( $file_real );
			if ( ! is_string( $bytes ) || '' === $bytes ) {
				return new WP_Error(
					'ipcs_read_failed',
					__( 'Could not read local product image bytes.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes local product image binary for studio API request.
			return base64_encode( $bytes );
		}

		/**
		 * Validates image binary bytes and inserts them cleanly into the WordPress Media Library.
		 *
		 * @param string $binary       Raw image bytes.
		 * @param string $base_name    Sanitized base filename without extension.
		 * @param int    $parent_id    Parent WooCommerce product ID.
		 * @param string $title        Attachment post title.
		 * @param string $caption      Attachment post excerpt/caption.
		 * @param string $alt_text     Attachment _wp_attachment_image_alt value.
		 * @return array|WP_Error
		 */
		private function save_binary_as_attachment( $binary, $base_name, $parent_id, $title, $caption, $alt_text ) {
			$mime = $this->detect_image_mime_from_bytes( $binary );
			if ( '' === $mime ) {
				return new WP_Error(
					'ipcs_unsupported_mime',
					__( 'Unsupported studio image format returned.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$info = getimagesizefromstring( $binary );
			if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
				return new WP_Error(
					'ipcs_invalid_image_binary',
					__( 'Returned file is not a valid image.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$mime_map = array(
				'image/webp' => 'webp',
				'image/png'  => 'png',
				'image/jpeg' => 'jpg',
				'image/gif'  => 'gif',
			);

			$ext       = $mime_map[ $mime ];
			$file_name = sanitize_file_name( $base_name . '.' . $ext );
			$upload    = wp_upload_bits( $file_name, null, $binary );

			if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
				return new WP_Error(
					'ipcs_upload_bits_failed',
					isset( $upload['error'] ) ? sanitize_text_field( (string) $upload['error'] ) : __( 'Could not write optimized image to Media Library.', 'imgpipeline-catalog-studio-for-woocommerce' )
				);
			}

			$attachment = array(
				'post_mime_type' => $mime,
				'post_title'     => sanitize_text_field( $title ),
				'post_excerpt'   => sanitize_text_field( $caption ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			);

			$attach_id = wp_insert_attachment( $attachment, $upload['file'], absint( $parent_id ), true );
			if ( is_wp_error( $attach_id ) ) {
				return $attach_id;
			}

			if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}

			$metadata = wp_generate_attachment_metadata( $attach_id, $upload['file'] );
			if ( is_array( $metadata ) ) {
				wp_update_attachment_metadata( $attach_id, $metadata );
			}

			if ( '' !== trim( (string) $alt_text ) ) {
				update_post_meta( $attach_id, '_wp_attachment_image_alt', sanitize_text_field( $alt_text ) );
			}

			return array(
				'attachment_id' => absint( $attach_id ),
				'width'         => absint( $info[0] ),
				'height'        => absint( $info[1] ),
				'mime'          => $mime,
			);
		}

		/**
		 * Verifies image magic bytes strictly against WebP, PNG, JPEG, and GIF signatures.
		 *
		 * @param string $binary Raw binary bytes.
		 * @return string Verified MIME type or empty string.
		 */
		private function detect_image_mime_from_bytes( $binary ) {
			if ( ! is_string( $binary ) || strlen( $binary ) < 12 ) {
				return '';
			}
			if ( 0 === strncmp( $binary, "\x89PNG\r\n\x1a\n", 8 ) ) {
				return 'image/png';
			}
			if ( 0 === strncmp( $binary, "\xFF\xD8\xFF", 3 ) ) {
				return 'image/jpeg';
			}
			if ( 0 === strncmp( $binary, 'RIFF', 4 ) && 'WEBP' === substr( $binary, 8, 4 ) ) {
				return 'image/webp';
			}
			if ( 0 === strncmp( $binary, 'GIF87a', 6 ) || 0 === strncmp( $binary, 'GIF89a', 6 ) ) {
				return 'image/gif';
			}
			return '';
		}
	}
}
