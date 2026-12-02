<?php
/**
 * Uninstall routine for ImgPipeline Catalog Studio for WooCommerce.
 *
 * Removes plugin options, cached audit transients, and pending background
 * actions cleanly when uninstalled. Never deletes user product images or
 * Media Library attachments.
 *
 * @package ImgPipeline_Catalog_Studio
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ipcs_settings' );
delete_option( 'ipcs_connection' );

delete_transient( 'ipcs_audit_summary' );
delete_transient( 'ipcs_bulk_status' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'ipcs_process_product_action', array(), 'ipcs_catalog_studio' );
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_ipcs_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_ipcs_' ) . '%'
	)
);
