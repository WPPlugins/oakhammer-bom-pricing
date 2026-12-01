<?php
/**
 * Plugin Name:       Oakhammer BOM Pricing for WooCommerce
 * Plugin URI:        https://www.oakhammersoftware.com/bom-pricing/
 * Description:       Build products from components, roll component costs up into a cost of goods, and push the resulting price to WooCommerce. When a component cost changes, every kit that uses it is recalculated.
 * Version:           0.2.4
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Oakhammer Software LLC
 * Author URI:        https://www.oakhammersoftware.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       oakhammer-bom-pricing
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

define( 'OHBP_VERSION', '0.2.4' );
define( 'OHBP_DB_VERSION', '1' );
define( 'OHBP_FILE', __FILE__ );
define( 'OHBP_DIR', plugin_dir_path( __FILE__ ) );
define( 'OHBP_URL', plugin_dir_url( __FILE__ ) );

require_once OHBP_DIR . 'includes/class-ohbp-install.php';
require_once OHBP_DIR . 'includes/class-ohbp-settings.php';
require_once OHBP_DIR . 'includes/class-ohbp-bom.php';
require_once OHBP_DIR . 'includes/class-ohbp-cost.php';
require_once OHBP_DIR . 'includes/class-ohbp-pricing.php';
require_once OHBP_DIR . 'includes/class-ohbp-push.php';
require_once OHBP_DIR . 'includes/class-ohbp-cascade.php';
require_once OHBP_DIR . 'includes/class-ohbp-freemius.php';
require_once OHBP_DIR . 'includes/class-ohbp-feedback.php';
require_once OHBP_DIR . 'includes/class-ohbp-upsell.php';
require_once OHBP_DIR . 'includes/admin/class-ohbp-tips.php';

register_activation_hook( __FILE__, array( 'OHBP_Install', 'activate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage and the cart/checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', 'ohbp_bootstrap', 20 );

/**
 * BOM Pricing rows for the Help & feedback diagnostics (versions, settings and counts only).
 *
 * @param array $rows Rows.
 * @return array
 */
function ohbp_feedback_diagnostics( $rows ) {
	$rows['BOM Pricing Pro']  = defined( 'OHBP_PRO_VERSION' ) ? OHBP_PRO_VERSION : 'not installed';
	$rows['Cost source']      = OHBP_Settings::cost_source();
	$rows['BOM-priced items'] = count( OHBP_BOM::all_priced_assemblies() );
	$rows['Needs attention']  = OHBP_Cascade::attention_count();
	return $rows;
}

/**
 * Boot the plugin once WooCommerce is available.
 */
function ohbp_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			static function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Oakhammer BOM Pricing needs WooCommerce to be installed and active.', 'oakhammer-bom-pricing' ) . '</p></div>';
			}
		);
		return;
	}

	OHBP_Install::maybe_upgrade();
	OHBP_Cascade::init();
	OHBP_Feedback::setup(
		array(
			'slug'    => 'oakhammer-bom-pricing',
			'name'    => 'BOM Pricing',
			'version' => OHBP_VERSION,
		)
	);
	add_filter( 'ohbp_feedback_diagnostics', 'ohbp_feedback_diagnostics' );

	if ( is_admin() ) {
		require_once OHBP_DIR . 'includes/admin/class-ohbp-admin-product.php';
		require_once OHBP_DIR . 'includes/admin/class-ohbp-admin-review.php';
		require_once OHBP_DIR . 'includes/admin/class-ohbp-admin-columns.php';
		require_once OHBP_DIR . 'includes/admin/class-ohbp-admin-notices.php';
		require_once OHBP_DIR . 'includes/admin/class-ohbp-admin-help.php';
		OHBP_Settings::init_admin();
		OHBP_Admin_Product::init();
		OHBP_Admin_Review::init();
		OHBP_Admin_Columns::init();
		OHBP_Admin_Notices::init();
		OHBP_Admin_Help::init();
		OHBP_Tips::init();
	}

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once OHBP_DIR . 'includes/class-ohbp-cli.php';
		WP_CLI::add_command( 'ohbp', 'OHBP_CLI' );
	}

	/**
	 * Fires after BOM Pricing has loaded. Add-ons hook here.
	 */
	do_action( 'ohbp_loaded' );
}
