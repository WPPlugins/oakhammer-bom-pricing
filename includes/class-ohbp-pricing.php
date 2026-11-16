<?php
/**
 * Pricing rules: cost -> price.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the pricing rule for an item and computes its price.
 */
class OHBP_Pricing {

	const META_RULE = '_ohbp_rule';

	/**
	 * Rule stored on an item, or null if it inherits.
	 *
	 * @param int $id Product or variation id.
	 * @return array|null {mode, value, rounding}
	 */
	public static function get_own_rule( $id ) {
		$rule = get_post_meta( $id, self::META_RULE, true );
		if ( ! is_array( $rule ) || empty( $rule['mode'] ) || 'inherit' === $rule['mode'] ) {
			return null;
		}
		return self::normalize( $rule );
	}

	/**
	 * Save a rule on an item. Pass mode 'inherit' (or null) to remove it.
	 *
	 * @param int        $id   Product or variation id.
	 * @param array|null $rule Rule.
	 */
	public static function save_rule( $id, $rule ) {
		if ( ! is_array( $rule ) || empty( $rule['mode'] ) || 'inherit' === $rule['mode'] ) {
			delete_post_meta( $id, self::META_RULE );
			return;
		}
		update_post_meta( $id, self::META_RULE, self::normalize( $rule ) );
	}

	/**
	 * Clean a rule array.
	 *
	 * @param array $rule Raw rule.
	 * @return array
	 */
	public static function normalize( array $rule ) {
		$mode     = isset( $rule['mode'] ) && array_key_exists( $rule['mode'], OHBP_Settings::modes() ) ? $rule['mode'] : 'markup';
		$value    = isset( $rule['value'] ) && is_numeric( $rule['value'] ) ? max( 0.0, (float) $rule['value'] ) : 0.0;
		$rounding = isset( $rule['rounding'] ) && array_key_exists( $rule['rounding'], OHBP_Settings::roundings() ) ? $rule['rounding'] : 'none';
		if ( 'margin' === $mode ) {
			$value = min( $value, 99.0 );
		}
		return array(
			'mode'     => $mode,
			'value'    => $value,
			'rounding' => $rounding,
		);
	}

	/**
	 * Store-wide default rule.
	 *
	 * @return array
	 */
	public static function default_rule() {
		return self::normalize(
			array(
				'mode'     => OHBP_Settings::get( 'default_mode' ),
				'value'    => OHBP_Settings::get( 'default_value' ),
				'rounding' => OHBP_Settings::get( 'default_rounding' ),
			)
		);
	}

	/**
	 * Effective rule: variation -> parent product -> store default.
	 *
	 * @param int $id Product or variation id.
	 * @return array Rule plus 'source' => variation|product|default.
	 */
	public static function get_rule( $id ) {
		$own = self::get_own_rule( $id );
		if ( $own ) {
			$own['source'] = OHBP_BOM::variation_parent_id( $id ) ? 'variation' : 'product';
			return $own;
		}
		$parent_id = OHBP_BOM::variation_parent_id( $id );
		if ( $parent_id ) {
			$parent = self::get_own_rule( $parent_id );
			if ( $parent ) {
				$parent['source'] = 'product';
				return $parent;
			}
		}
		$d           = self::default_rule();
		$d['source'] = 'default';
		return apply_filters( 'ohbp_effective_rule', $d, $id );
	}

	/**
	 * Price from cost under a rule, before rounding.
	 *
	 * @param float $cost Cost.
	 * @param array $rule Rule.
	 * @return float|null Null for manual rules.
	 */
	public static function apply_rule( $cost, array $rule ) {
		$v = (float) $rule['value'];
		switch ( $rule['mode'] ) {
			case 'markup':
				return $cost * ( 1 + $v / 100 );
			case 'margin':
				return $cost / ( 1 - min( $v, 99.0 ) / 100 );
			case 'fixed':
				return $cost + $v;
			default:
				return null;
		}
	}

	/**
	 * Round a price per the rounding option. Rounding only ever goes up so a rule
	 * can't round a price below what it asked for.
	 *
	 * @param float  $price    Price.
	 * @param string $rounding Rounding key.
	 * @return float
	 */
	public static function round_price( $price, $rounding ) {
		$eps = 0.000001;
		switch ( $rounding ) {
			case 'up_1':
				return ceil( $price - $eps );
			case 'up_5':
				return ceil( ( $price - $eps ) / 5 ) * 5;
			case 'up_10':
				return ceil( ( $price - $eps ) / 10 ) * 10;
			case 'up_25':
				return ceil( ( $price - $eps ) / 25 ) * 25;
			case 'charm_99':
				// Smallest x.99 that is >= price.
				return ceil( $price + 0.01 - $eps ) - 0.01;
			case 'up_10_01':
				// Smallest (multiple of 10) - 0.01 that is >= price.
				return ceil( ( $price + 0.01 - $eps ) / 10 ) * 10 - 0.01;
			default:
				return round( $price, wc_get_price_decimals() );
		}
	}

	/**
	 * Computed price for an assembly.
	 *
	 * @param int        $id   Assembly id.
	 * @param float|null $cost Precomputed cost (optional).
	 * @return float|null Null when the rule is manual.
	 */
	public static function compute_price( $id, $cost = null ) {
		if ( null === $cost ) {
			$cost = OHBP_Cost::get_cost( $id );
		}
		$rule  = self::get_rule( $id );
		$price = self::apply_rule( (float) $cost, $rule );
		if ( null === $price ) {
			return null;
		}
		$price = self::round_price( $price, $rule['rounding'] );
		$price = (float) apply_filters( 'ohbp_computed_price', round( $price, wc_get_price_decimals() ), $id, $cost, $rule );
		return max( 0.0, $price );
	}

	/**
	 * Gross margin % for a price and cost.
	 *
	 * @param float $price Price.
	 * @param float $cost  Cost.
	 * @return float|null
	 */
	public static function margin_pct( $price, $cost ) {
		if ( $price <= 0 ) {
			return null;
		}
		return ( $price - $cost ) / $price * 100;
	}

	/**
	 * Short human description of a rule, e.g. "Markup 40% · Up to .99".
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	public static function describe_rule( array $rule ) {
		$rounds = OHBP_Settings::roundings();
		switch ( $rule['mode'] ) {
			case 'markup':
				/* translators: %s: percent */
				$s = sprintf( __( 'Markup %s%%', 'oakhammer-bom-pricing' ), wc_format_localized_decimal( $rule['value'] ) );
				break;
			case 'margin':
				/* translators: %s: percent */
				$s = sprintf( __( 'Margin %s%%', 'oakhammer-bom-pricing' ), wc_format_localized_decimal( $rule['value'] ) );
				break;
			case 'fixed':
				/* translators: %s: amount */
				$s = sprintf( __( 'Cost + %s', 'oakhammer-bom-pricing' ), wp_strip_all_tags( wc_price( $rule['value'] ) ) );
				break;
			default:
				return __( 'Manual', 'oakhammer-bom-pricing' );
		}
		if ( 'none' !== $rule['rounding'] && isset( $rounds[ $rule['rounding'] ] ) ) {
			$s .= ' · ' . $rounds[ $rule['rounding'] ];
		}
		return $s;
	}
}
