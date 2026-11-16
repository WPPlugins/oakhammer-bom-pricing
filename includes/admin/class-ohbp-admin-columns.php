<?php
/**
 * "BOM" column on the Products list.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product list column.
 */
class OHBP_Admin_Columns {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'add_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'render' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Styles on the product list.
	 */
	public static function enqueue() {
		$screen = get_current_screen();
		if ( $screen && 'edit-product' === $screen->id ) {
			wp_enqueue_style( 'ohbp-admin', OHBP_URL . 'assets/admin.css', array(), OHBP_VERSION );
		}
	}

	/**
	 * Insert after Price.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function add_column( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'price' === $k ) {
				$out['ohbp'] = __( 'BOM cost', 'oakhammer-bom-pricing' );
			}
		}
		if ( ! isset( $out['ohbp'] ) ) {
			$out['ohbp'] = __( 'BOM cost', 'oakhammer-bom-pricing' );
		}
		return $out;
	}

	/**
	 * Render.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Product id.
	 */
	public static function render( $col, $post_id ) {
		if ( 'ohbp' !== $col ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		$labels = OHBP_Push::status_labels();

		if ( $product->is_type( 'variable' ) ) {
			$costs  = array();
			$counts = array();
			foreach ( $product->get_children() as $vid ) {
				if ( ! OHBP_BOM::is_assembly( $vid ) ) {
					continue;
				}
				$s       = OHBP_Push::status( $vid );
				$costs[] = $s['cost'];
				$counts[ $s['status'] ] = ( $counts[ $s['status'] ] ?? 0 ) + 1;
			}
			if ( ! $costs ) {
				echo '<span class="na">–</span>';
				return;
			}
			$min = min( $costs );
			$max = max( $costs );
			echo '<span class="ohbp-col-cost">' . wp_kses_post( wc_price( $min ) ) . ( $max > $min ? ' – ' . wp_kses_post( wc_price( $max ) ) : '' ) . '</span><br />';
			$bad = ( $counts['drift'] ?? 0 ) + ( $counts['below_cost'] ?? 0 ) + ( $counts['unpriced'] ?? 0 );
			if ( $bad ) {
				/* translators: %d: count */
				echo '<span class="ohbp-status ohbp-status-drift">' . esc_html( sprintf( _n( '%d needs update', '%d need update', $bad, 'oakhammer-bom-pricing' ), $bad ) ) . '</span>';
			} else {
				echo '<span class="ohbp-status ohbp-status-in_sync">' . esc_html( $labels['in_sync'] ) . '</span>';
			}
			return;
		}

		if ( OHBP_BOM::is_assembly( $post_id ) ) {
			$s = OHBP_Push::status( $post_id );
			echo '<span class="ohbp-col-cost">' . wp_kses_post( wc_price( $s['cost'] ) ) . '</span>';
			if ( null !== $s['margin_current'] ) {
				echo ' <span class="ohbp-muted">' . esc_html( number_format_i18n( $s['margin_current'], 1 ) . '%' ) . '</span>';
			}
			echo '<br /><span class="ohbp-status ohbp-status-' . esc_attr( $s['status'] ) . '">' . esc_html( $labels[ $s['status'] ] ) . '</span>';
			return;
		}

		$unit = OHBP_Cost::get_unit_cost( $post_id );
		echo null === $unit ? '<span class="na">–</span>' : '<span class="ohbp-col-cost ohbp-muted">' . wp_kses_post( wc_price( $unit ) ) . '</span>';
	}
}
