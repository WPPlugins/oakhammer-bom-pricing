<?php
/**
 * Upgrade tips at the moments Pro or Business would have helped (PLUGIN-REQ-002).
 *
 * Shown only on BOM Pricing's own screens (WooCommerce → BOM Pricing, and the BOM summary on the
 * product editor), one at a time, dismissible, and never once the matching plan is active.
 * Nothing in the free plugin is locked: these are plain text plus one link to the Add-Ons page.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * BOM Pricing tips.
 */
class OHBP_Tips {

	/**
	 * Free trial length of the Pro add-on, in days (0 = no trial offered).
	 */
	const TRIAL_DAYS = 14;

	/**
	 * Review list size from which the bulk-apply tip replaces the automatic-updates tip.
	 */
	const BULK_THRESHOLD = 5;

	/**
	 * Configure the shared component and hook the moments.
	 */
	public static function init() {
		OHBP_Upsell::setup(
			array(
				'is_own_screen'   => array( __CLASS__, 'is_own_screen' ),
				'plan_active'     => array( __CLASS__, 'plan_active' ),
				'trial_available' => array( __CLASS__, 'trial_available' ),
				'cta_url'         => array( __CLASS__, 'addons_url' ),
				'capability'      => 'manage_woocommerce',
			)
		);
		add_action( 'ohbp_review_before_table', array( __CLASS__, 'review_tip' ) );
		add_action( 'ohbp_summary_after', array( __CLASS__, 'summary_tip' ), 20, 1 );
	}

	/**
	 * BOM Pricing's own screens: WooCommerce → BOM Pricing, and the product editor (tips there render
	 * only inside the BOM summary box).
	 *
	 * @return bool
	 */
	public static function is_own_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, array( 'woocommerce_page_ohbp-review', 'product' ), true );
	}

	/**
	 * Active plan, as reported by the Pro add-on (free without it).
	 *
	 * @return string free|pro|business
	 */
	public static function active_plan() {
		$plan = (string) apply_filters( 'ohbp_upsell_active_plan', 'free' );
		return in_array( $plan, array( 'free', 'pro', 'business' ), true ) ? $plan : 'free';
	}

	/**
	 * Whether that plan (or higher) is active.
	 *
	 * @param string $plan pro or business.
	 * @return bool
	 */
	public static function plan_active( $plan ) {
		$rank = array(
			'free'     => 0,
			'pro'      => 1,
			'business' => 2,
		);
		return $rank[ self::active_plan() ] >= ( isset( $rank[ $plan ] ) ? $rank[ $plan ] : 1 );
	}

	/**
	 * Whether a free Pro trial can still be started (the add-on says false once it was used).
	 *
	 * @return bool
	 */
	public static function trial_available() {
		return self::TRIAL_DAYS > 0 && (bool) apply_filters( 'ohbp_upsell_trial_available', true );
	}

	/**
	 * Where tip links go: the Add-Ons page inside WordPress when Freemius is on, else the sales page.
	 *
	 * @return string
	 */
	public static function addons_url() {
		if ( function_exists( 'ohbp_fs' ) && ohbp_fs() && method_exists( ohbp_fs(), 'get_addons_url' ) ) {
			return (string) ohbp_fs()->get_addons_url();
		}
		return 'https://www.oakhammersoftware.com/bom-pricing/#pricing';
	}

	/**
	 * Which review-screen tip applies for N items needing attention: 'bulk_apply', 'auto_update' or ''.
	 *
	 * @param int $n Items whose price no longer matches.
	 * @return string
	 */
	public static function review_moment( $n ) {
		$n = (int) $n;
		if ( $n > self::BULK_THRESHOLD ) {
			return 'bulk_apply';
		}
		return $n > 0 ? 'auto_update' : '';
	}

	/**
	 * Review screen: prices need updating (1–5), or a long list (more than 5).
	 */
	public static function review_tip() {
		$n = (int) OHBP_Cascade::attention_count();
		switch ( self::review_moment( $n ) ) {
			case 'bulk_apply':
				OHBP_Upsell::maybe_show(
					'bulk_apply',
					/* translators: %d: number of prices that need updating */
					sprintf( _n( 'Apply all %d at once with Pro bulk apply.', 'Apply all %d at once with Pro bulk apply.', $n, 'oakhammer-bom-pricing' ), $n ),
					'',
					'',
					'pro'
				);
				break;
			case 'auto_update':
				OHBP_Upsell::maybe_show(
					'auto_update',
					/* translators: %d: number of prices that need updating */
					sprintf( _n( '%d price needs updating. Pro can apply cost changes automatically, with a safety limit.', '%d prices need updating. Pro can apply cost changes automatically, with a safety limit.', $n, 'oakhammer-bom-pricing' ), $n ),
					'',
					'',
					'pro'
				);
				break;
		}
	}

	/**
	 * Whether a BOM has at least one part that keeps a stock count.
	 *
	 * @param int $id Product or variation id.
	 * @return bool
	 */
	public static function has_stocked_parts( $id ) {
		if ( ! OHBP_BOM::is_assembly( $id ) ) {
			return false;
		}
		foreach ( OHBP_BOM::get_effective_lines( $id ) as $line ) {
			if ( empty( $line['component_id'] ) ) {
				continue;
			}
			$p = wc_get_product( (int) $line['component_id'] );
			if ( $p && $p->managing_stock() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Product editor BOM summary: the parts keep stock, so "how many can I still build" applies.
	 *
	 * @param int $id Item id.
	 */
	public static function summary_tip( $id ) {
		if ( ! self::has_stocked_parts( (int) $id ) ) {
			return;
		}
		OHBP_Upsell::maybe_show(
			'kits_buildable',
			__( 'See how many of this kit you can still build from parts on hand, and which part runs out first, with Business.', 'oakhammer-bom-pricing' ),
			'',
			'',
			'business'
		);
	}
}
