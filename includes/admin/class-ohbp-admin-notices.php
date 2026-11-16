<?php
/**
 * Admin notice when component cost changes left prices out of date.
 *
 * Shown only on WooCommerce product screens, only to users who can manage the store, and it can be
 * dismissed: it stays hidden until the number of out-of-date prices changes.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Notices.
 */
class OHBP_Admin_Notices {

	const DISMISS_META = 'ohbp_attention_dismissed';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'attention_notice' ) );
		add_action( 'admin_post_ohbp_dismiss_attention', array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * "N prices need updating" on the product list and product edit screens.
	 */
	public static function attention_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-product', 'product' ), true ) ) {
			return;
		}
		$n = (int) OHBP_Cascade::attention_count();
		if ( ! $n || (int) get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === $n ) {
			return;
		}
		$review  = admin_url( 'admin.php?page=ohbp-review&ohbp_view=attention' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=ohbp_dismiss_attention&n=' . $n ), 'ohbp_dismiss_attention' );
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a> &middot; <a href="%s">%s</a></p></div>',
			/* translators: %d: count */
			esc_html( sprintf( _n( 'A component cost changed and %d BOM-priced item no longer matches its computed price.', 'Component costs changed and %d BOM-priced items no longer match their computed price.', $n, 'oakhammer-bom-pricing' ), $n ) ),
			esc_url( $review ),
			esc_html__( 'Review prices', 'oakhammer-bom-pricing' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'oakhammer-bom-pricing' )
		);
	}

	/**
	 * Hide the notice for this user until the count changes.
	 */
	public static function dismiss() {
		check_admin_referer( 'ohbp_dismiss_attention' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'oakhammer-bom-pricing' ) );
		}
		$n = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		update_user_meta( get_current_user_id(), self::DISMISS_META, $n );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=product' ) );
		exit;
	}
}
