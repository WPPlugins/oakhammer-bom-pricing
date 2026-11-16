<?php
/**
 * Freemius integration (opt-in usage insights, add-on store, contact form).
 *
 * Inactive until both of these exist:
 *   1. The Freemius SDK at vendor/freemius/start.php (download from https://github.com/Freemius/wordpress-sdk).
 *   2. OHBP_FS_ID and OHBP_FS_PUBLIC_KEY, from the Freemius dashboard for this plugin (Oakhammer Software LLC account),
 *      set in includes/freemius-config.php.
 * Without them the plugin runs normally and makes no outside connections.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

if ( file_exists( OHBP_DIR . 'includes/freemius-config.php' ) ) {
	require_once OHBP_DIR . 'includes/freemius-config.php';
}

if ( ! function_exists( 'ohbp_fs' ) ) {
	/**
	 * Freemius instance for the free plugin, or null when not configured.
	 *
	 * @return Freemius|null
	 */
	function ohbp_fs() {
		global $ohbp_fs;

		if ( isset( $ohbp_fs ) ) {
			return $ohbp_fs;
		}

		$sdk = OHBP_DIR . 'vendor/freemius/start.php';
		if ( ! file_exists( $sdk ) || ! defined( 'OHBP_FS_ID' ) || ! defined( 'OHBP_FS_PUBLIC_KEY' ) || '' === OHBP_FS_ID ) {
			$ohbp_fs = null;
			return null;
		}

		require_once $sdk;
		$ohbp_fs = fs_dynamic_init(
			array(
				'id'             => OHBP_FS_ID,
				'slug'           => 'oakhammer-bom-pricing',
				'type'           => 'plugin',
				'public_key'     => OHBP_FS_PUBLIC_KEY,
				'is_premium'     => false,
				'has_addons'     => true,
				'has_paid_plans' => false,
				'menu'           => array(
					'slug'    => 'ohbp-review',
					'account' => false,
					'contact' => true,
					'support' => false,
					'parent'  => array( 'slug' => 'woocommerce' ),
				),
			)
		);
		// Keep Freemius out of the way (Plugin Directory guideline 11): no redirect on activation,
		// no deactivation survey, no trial or affiliate notices. The opt-in is offered on our own page.
		$ohbp_fs->add_filter( 'redirect_on_activation', '__return_false' );
		$ohbp_fs->add_filter( 'show_deactivation_feedback_form', '__return_false' );
		$ohbp_fs->add_filter( 'show_trial', '__return_false' );
		$ohbp_fs->add_filter( 'show_affiliate_program_notice', '__return_false' );
		return $ohbp_fs;
	}

	if ( ohbp_fs() ) {
		/**
		 * Fires once Freemius is loaded for the free plugin. The Pro add-on initialises on this.
		 */
		do_action( 'ohbp_fs_loaded' );
	}
}
