<?php
/**
 * Database install and upgrades.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates the BOM line table.
 */
class OHBP_Install {

	/**
	 * Table name for BOM lines.
	 *
	 * @return string
	 */
	public static function lines_table() {
		global $wpdb;
		return $wpdb->prefix . 'ohbp_bom_lines';
	}

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		update_option( 'ohbp_db_version', OHBP_DB_VERSION );
		if ( false === get_option( 'ohbp_settings' ) ) {
			add_option( 'ohbp_settings', OHBP_Settings::defaults() );
		}
	}

	/**
	 * Run schema changes when the stored DB version is behind.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'ohbp_db_version' ) !== OHBP_DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Create or update tables with dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::lines_table();
		$charset = $wpdb->get_charset_collate();

		// assembly_id: the product or variation that is built from this line. A line on a
		// variable (parent) product is a shared line that applies to every variation.
		// component_id: a product or variation used as a part; NULL for a custom line
		// (labor, packaging, freight) that carries its own unit_cost.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			assembly_id bigint(20) unsigned NOT NULL,
			component_id bigint(20) unsigned DEFAULT NULL,
			label varchar(200) NOT NULL DEFAULT '',
			unit_cost decimal(19,4) DEFAULT NULL,
			qty decimal(19,4) NOT NULL DEFAULT 1.0000,
			sort_order int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY assembly_id (assembly_id),
			KEY component_id (component_id)
		) {$charset};";

		dbDelta( $sql );
	}
}
