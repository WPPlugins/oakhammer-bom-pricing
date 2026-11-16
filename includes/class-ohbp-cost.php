<?php
/**
 * Unit costs and the BOM cost roll-up.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cost resolution.
 */
class OHBP_Cost {

	const META_COST   = '_ohbp_cost';        // Unit cost for a purchased component.
	const META_ROLLED = '_ohbp_rolled_cost'; // Last computed roll-up for an assembly.
	const WC_COGS_KEY = '_cogs_total_value'; // WooCommerce core COGS meta key.

	/**
	 * Per-request memo of rolled costs.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Clear memoized roll-ups.
	 */
	public static function flush_cache() {
		self::$memo = array();
	}

	/**
	 * Meta keys that hold a component's unit cost under the current settings.
	 *
	 * @return string[]
	 */
	public static function watched_meta_keys() {
		return 'wc_cogs' === OHBP_Settings::cost_source() ? array( self::WC_COGS_KEY ) : array( self::META_COST );
	}

	/**
	 * Unit cost as entered on a product or variation (not rolled up).
	 * A variation with no cost of its own falls back to the parent's.
	 *
	 * @param int $id Product or variation id.
	 * @return float|null Null when no cost has been entered.
	 */
	public static function get_unit_cost( $id ) {
		$key = 'wc_cogs' === OHBP_Settings::cost_source() ? self::WC_COGS_KEY : self::META_COST;
		$raw = get_post_meta( $id, $key, true );
		if ( '' === $raw || null === $raw || false === $raw ) {
			$parent_id = OHBP_BOM::variation_parent_id( $id );
			if ( $parent_id ) {
				$raw = get_post_meta( $parent_id, $key, true );
			}
		}
		if ( '' === $raw || null === $raw || false === $raw || ! is_numeric( $raw ) ) {
			return null;
		}
		return (float) $raw;
	}

	/**
	 * Set a component's unit cost (fires the cascade through the meta hooks).
	 *
	 * @param int        $id   Product or variation id.
	 * @param float|null $cost Cost, or null to clear.
	 */
	public static function set_unit_cost( $id, $cost ) {
		if ( null === $cost || '' === $cost ) {
			delete_post_meta( $id, self::META_COST );
			return;
		}
		update_post_meta( $id, self::META_COST, wc_format_decimal( $cost, 4 ) );
	}

	/**
	 * Cost of an item: rolled up if it has a BOM, else its unit cost.
	 *
	 * @param int   $id    Product or variation id.
	 * @param array $stack Ids being rolled up above this one (cycle guard).
	 * @return float
	 */
	public static function get_cost( $id, array $stack = array() ) {
		$id = (int) $id;
		if ( OHBP_BOM::is_assembly( $id ) ) {
			$r = self::rollup( $id, $stack );
			return $r['total'];
		}
		$c = self::get_unit_cost( $id );
		return null === $c ? 0.0 : $c;
	}

	/**
	 * Full roll-up with a line-by-line breakdown.
	 *
	 * @param int   $id    Assembly id.
	 * @param array $stack Cycle guard.
	 * @return array{total:float, lines:array, warnings:string[]}
	 */
	public static function rollup( $id, array $stack = array() ) {
		$id = (int) $id;
		if ( empty( $stack ) && isset( self::$memo[ $id ] ) ) {
			return self::$memo[ $id ];
		}

		$stack[]  = $id;
		$total    = 0.0;
		$lines    = array();
		$warnings = array();

		foreach ( OHBP_BOM::get_effective_lines( $id ) as $line ) {
			$unit  = 0.0;
			$kind  = 'custom';
			$label = $line['label'];

			if ( $line['component_id'] ) {
				$cid   = $line['component_id'];
				$label = OHBP_BOM::label( $cid );
				if ( in_array( $cid, $stack, true ) ) {
					/* translators: %s: component label */
					$warnings[] = sprintf( __( 'Circular BOM: %s contains this item. It was counted as zero.', 'oakhammer-bom-pricing' ), $label );
					$kind       = 'cycle';
				} elseif ( ! wc_get_product( $cid ) ) {
					/* translators: %s: component label */
					$warnings[] = sprintf( __( '%s no longer exists. Remove or replace this line.', 'oakhammer-bom-pricing' ), $label );
					$kind       = 'missing';
				} elseif ( OHBP_BOM::is_assembly( $cid ) ) {
					$sub  = self::rollup( $cid, $stack );
					$unit = $sub['total'];
					$kind = 'subassembly';
					foreach ( $sub['warnings'] as $w ) {
						$warnings[] = $w;
					}
				} else {
					$c = self::get_unit_cost( $cid );
					if ( null === $c ) {
						/* translators: %s: component label */
						$warnings[] = sprintf( __( '%s has no cost entered.', 'oakhammer-bom-pricing' ), $label );
						$c = 0.0;
					}
					$unit = $c;
					$kind = 'component';
				}
			} else {
				$unit = (float) $line['unit_cost'];
			}

			$ext     = $unit * (float) $line['qty'];
			$total  += $ext;
			$lines[] = array(
				'line_id'      => $line['id'],
				'scope'        => $line['scope'],
				'kind'         => $kind,
				'component_id' => $line['component_id'],
				'label'        => $label,
				'qty'          => (float) $line['qty'],
				'unit_cost'    => $unit,
				'extended'     => $ext,
			);
		}

		$result = array(
			'total'    => round( $total, 4 ),
			'lines'    => $lines,
			'warnings' => array_values( array_unique( $warnings ) ),
		);

		if ( 1 === count( $stack ) ) {
			self::$memo[ $id ] = $result;
		}
		return $result;
	}

	/**
	 * Last stored roll-up for an assembly.
	 *
	 * @param int $id Assembly id.
	 * @return float|null
	 */
	public static function get_stored_rollup( $id ) {
		$v = get_post_meta( $id, self::META_ROLLED, true );
		return ( '' === $v || ! is_numeric( $v ) ) ? null : (float) $v;
	}

	/**
	 * Store the roll-up (and mirror it into Woo COGS when configured).
	 *
	 * @param int   $id   Assembly id.
	 * @param float $cost Cost.
	 */
	public static function store_rollup( $id, $cost ) {
		update_post_meta( $id, self::META_ROLLED, wc_format_decimal( $cost, 4 ) );

		if ( 'yes' === OHBP_Settings::get( 'write_cogs' ) && OHBP_Settings::wc_cogs_enabled() ) {
			$product = wc_get_product( $id );
			if ( $product && method_exists( $product, 'set_cogs_value' ) ) {
				OHBP_Cascade::suspend();
				$product->set_cogs_value( (float) $cost );
				$product->save();
				OHBP_Cascade::resume();
			}
		}
	}
}
