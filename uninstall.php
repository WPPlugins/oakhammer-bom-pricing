<?php
/**
 * Uninstall: remove plugin data only when the owner opted in.
 *
 * Costs, BOMs and rules are business data, so they are kept unless
 * the constant OHBP_REMOVE_ALL_DATA is defined as true in wp-config.php.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'OHBP_REMOVE_ALL_DATA' ) || true !== OHBP_REMOVE_ALL_DATA ) {
	return;
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'ohbp_bom_lines' ) );
foreach ( array( '_ohbp_cost', '_ohbp_rolled_cost', '_ohbp_rule', '_ohbp_last_push' ) as $ohbp_meta_key ) {
	delete_post_meta_by_key( $ohbp_meta_key );
}
delete_option( 'ohbp_settings' );
delete_option( 'ohbp_db_version' );
delete_option( 'ohbp_attention' );
delete_metadata( 'user', 0, 'ohbp_attention_dismissed', '', true );
delete_metadata( 'user', 0, 'ohbp_upsell_dismissed', '', true );
