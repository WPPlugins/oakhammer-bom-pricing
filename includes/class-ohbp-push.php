<?php
/**
 * Pushing computed prices to WooCommerce, and the per-item pricing status.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Price push.
 */
class OHBP_Push {

	const META_LAST_PUSH = '_ohbp_last_push'; // array{time:int, price:string, cost:string, user:int, context:string}.

	/**
	 * Snapshot of where an assembly stands.
	 *
	 * @param int $id Assembly id.
	 * @return array{
	 *   id:int, cost:float, rule:array, computed:float|null, current:float|null, sale:float|null,
	 *   margin_current:float|null, margin_computed:float|null, status:string, warnings:string[]
	 * }
	 */
	public static function status( $id ) {
		$product  = wc_get_product( $id );
		$rollup   = OHBP_Cost::rollup( $id );
		$cost     = $rollup['total'];
		$rule     = OHBP_Pricing::get_rule( $id );
		$computed = OHBP_Pricing::compute_price( $id, $cost );
		$current  = ( $product && '' !== $product->get_regular_price() ) ? (float) $product->get_regular_price() : null;
		$sale     = ( $product && '' !== $product->get_sale_price() ) ? (float) $product->get_sale_price() : null;

		$warnings = $rollup['warnings'];
		if ( null === $computed ) {
			$status = 'manual';
		} elseif ( null === $current ) {
			$status = 'unpriced';
		} elseif ( abs( $computed - $current ) < 0.005 ) {
			$status = 'in_sync';
		} else {
			$status = 'drift';
		}

		if ( null !== $current && $current < $cost ) {
			$status = 'below_cost';
		}
		if ( null !== $sale && $sale < $cost ) {
			/* translators: 1: sale price, 2: cost */
			$warnings[] = sprintf( __( 'Sale price %1$s is below cost %2$s.', 'oakhammer-bom-pricing' ), wp_strip_all_tags( wc_price( $sale ) ), wp_strip_all_tags( wc_price( $cost ) ) );
		}

		return array(
			'id'              => (int) $id,
			'cost'            => $cost,
			'rule'            => $rule,
			'computed'        => $computed,
			'current'         => $current,
			'sale'            => $sale,
			'margin_current'  => null !== $current ? OHBP_Pricing::margin_pct( $current, $cost ) : null,
			'margin_computed' => null !== $computed ? OHBP_Pricing::margin_pct( $computed, $cost ) : null,
			'status'          => $status,
			'warnings'        => $warnings,
		);
	}

	/**
	 * Status labels.
	 *
	 * @return array
	 */
	public static function status_labels() {
		return array(
			'in_sync'    => __( 'In sync', 'oakhammer-bom-pricing' ),
			'drift'      => __( 'Needs update', 'oakhammer-bom-pricing' ),
			'below_cost' => __( 'Below cost', 'oakhammer-bom-pricing' ),
			'unpriced'   => __( 'No price set', 'oakhammer-bom-pricing' ),
			'manual'     => __( 'Manual', 'oakhammer-bom-pricing' ),
		);
	}

	/**
	 * Set an assembly's regular price to its computed price.
	 *
	 * @param int    $id      Assembly id.
	 * @param string $context Why: manual|save|bulk|auto|cli.
	 * @return array{ok:bool, old:float|null, new:float|null, message:string}
	 */
	public static function push( $id, $context = 'manual' ) {
		$product = wc_get_product( $id );
		if ( ! $product || ! OHBP_BOM::is_assembly( $id ) ) {
			return array(
				'ok'      => false,
				'old'     => null,
				'new'     => null,
				'message' => __( 'Not a BOM-priced item.', 'oakhammer-bom-pricing' ),
			);
		}

		$cost  = OHBP_Cost::rollup( $id )['total'];
		$price = OHBP_Pricing::compute_price( $id, $cost );
		if ( null === $price ) {
			return array(
				'ok'      => false,
				'old'     => null,
				'new'     => null,
				'message' => __( 'Pricing rule is manual; nothing to push.', 'oakhammer-bom-pricing' ),
			);
		}

		/**
		 * Last chance to veto a push. Return a string to block it with that reason.
		 */
		$veto = apply_filters( 'ohbp_pre_push', null, $id, $price, $cost, $context );
		if ( is_string( $veto ) && '' !== $veto ) {
			return array(
				'ok'      => false,
				'old'     => null,
				'new'     => $price,
				'message' => $veto,
			);
		}

		$old     = '' !== $product->get_regular_price() ? (float) $product->get_regular_price() : null;
		$new_str = wc_format_decimal( $price, wc_get_price_decimals() );

		$product->set_regular_price( $new_str );
		// If a scheduled/active sale price is now >= the regular price, Woo would show no sale; leave it for the owner.
		$product->save();

		if ( $product->is_type( 'variation' ) && class_exists( 'WC_Product_Variable' ) ) {
			WC_Product_Variable::sync( $product->get_parent_id() );
			wc_delete_product_transients( $product->get_parent_id() );
		}

		update_post_meta(
			$id,
			self::META_LAST_PUSH,
			array(
				'time'    => time(),
				'price'   => $new_str,
				'cost'    => wc_format_decimal( $cost, 4 ),
				'user'    => get_current_user_id(),
				'context' => $context,
			)
		);

		/**
		 * Fires after a price push.
		 *
		 * @param int        $id      Assembly id.
		 * @param float|null $old     Previous regular price.
		 * @param float      $price   New regular price.
		 * @param float      $cost    Rolled-up cost used.
		 * @param string     $context manual|save|bulk|auto|cli.
		 */
		do_action( 'ohbp_price_pushed', $id, $old, (float) $new_str, $cost, $context );

		return array(
			'ok'      => true,
			'old'     => $old,
			'new'     => (float) $new_str,
			'message' => '',
		);
	}
}
