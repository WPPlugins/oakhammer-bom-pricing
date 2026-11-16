<?php
/**
 * BOM line storage, lookups and component labels.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data access for BOM lines.
 */
class OHBP_BOM {

	/**
	 * Per-request cache of lines by assembly id.
	 *
	 * @var array
	 */
	private static $lines_cache = array();

	/**
	 * Clear the per-request cache.
	 */
	public static function flush_cache() {
		self::$lines_cache = array();
	}

	/**
	 * Lines stored directly on an assembly (product, variable parent, or variation).
	 *
	 * @param int $assembly_id Product or variation id.
	 * @return array[] Each: id, assembly_id, component_id, label, unit_cost, qty, sort_order.
	 */
	public static function get_own_lines( $assembly_id ) {
		global $wpdb;
		$assembly_id = (int) $assembly_id;
		if ( isset( self::$lines_cache[ $assembly_id ] ) ) {
			return self::$lines_cache[ $assembly_id ];
		}
		$table = OHBP_Install::lines_table();
		// Custom table; results are cached per request in self::$lines_cache.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE assembly_id = %d ORDER BY sort_order ASC, id ASC', $table, $assembly_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'           => (int) $row['id'],
				'assembly_id'  => (int) $row['assembly_id'],
				'component_id' => null === $row['component_id'] ? null : (int) $row['component_id'],
				'label'        => (string) $row['label'],
				'unit_cost'    => null === $row['unit_cost'] ? null : (float) $row['unit_cost'],
				'qty'          => (float) $row['qty'],
				'sort_order'   => (int) $row['sort_order'],
			);
		}
		self::$lines_cache[ $assembly_id ] = $out;
		return $out;
	}

	/**
	 * Lines that make up an item: for a variation, the parent's shared lines followed by
	 * its own lines; otherwise its own lines. Each line gets a 'scope' of shared|own.
	 *
	 * @param int $id Product or variation id.
	 * @return array[]
	 */
	public static function get_effective_lines( $id ) {
		$id    = (int) $id;
		$lines = array();
		$parent_id = self::variation_parent_id( $id );
		if ( $parent_id ) {
			foreach ( self::get_own_lines( $parent_id ) as $line ) {
				$line['scope'] = 'shared';
				$lines[]       = $line;
			}
		}
		foreach ( self::get_own_lines( $id ) as $line ) {
			$line['scope'] = 'own';
			$lines[]       = $line;
		}
		return $lines;
	}

	/**
	 * Parent id if the post is a product_variation, else 0.
	 *
	 * @param int $id Post id.
	 * @return int
	 */
	public static function variation_parent_id( $id ) {
		$post = get_post( $id );
		if ( $post && 'product_variation' === $post->post_type ) {
			return (int) $post->post_parent;
		}
		return 0;
	}

	/**
	 * Whether an item is priced from a BOM.
	 *
	 * @param int $id Product or variation id.
	 * @return bool
	 */
	public static function is_assembly( $id ) {
		if ( self::get_own_lines( $id ) ) {
			// A variable parent with shared lines is not itself priced; its variations are.
			$product = wc_get_product( $id );
			return ! ( $product && $product->is_type( 'variable' ) );
		}
		$parent_id = self::variation_parent_id( $id );
		return $parent_id && self::get_own_lines( $parent_id );
	}

	/**
	 * Replace every line on an assembly.
	 *
	 * @param int     $assembly_id Assembly id.
	 * @param array[] $lines       Each: component_id|null, label, unit_cost|null, qty.
	 */
	public static function save_lines( $assembly_id, array $lines ) {
		global $wpdb;
		$assembly_id = (int) $assembly_id;
		$table       = OHBP_Install::lines_table();

		$wpdb->delete( $table, array( 'assembly_id' => $assembly_id ), array( '%d' ) );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$sort = 0;
		foreach ( $lines as $line ) {
			$component_id = ! empty( $line['component_id'] ) ? (int) $line['component_id'] : null;
			$qty          = isset( $line['qty'] ) ? (float) $line['qty'] : 1.0;
			if ( $qty <= 0 ) {
				continue;
			}
			if ( $component_id ) {
				// A part can't be built from itself.
				if ( $component_id === $assembly_id ) {
					continue;
				}
				$data = array(
					'assembly_id'  => $assembly_id,
					'component_id' => $component_id,
					'label'        => '',
					'unit_cost'    => null,
					'qty'          => $qty,
					'sort_order'   => $sort++,
				);
			} else {
				$label = isset( $line['label'] ) ? sanitize_text_field( $line['label'] ) : '';
				if ( '' === $label ) {
					continue;
				}
				$data = array(
					'assembly_id'  => $assembly_id,
					'component_id' => null,
					'label'        => mb_substr( $label, 0, 200 ),
					'unit_cost'    => isset( $line['unit_cost'] ) ? (float) $line['unit_cost'] : 0.0,
					'qty'          => $qty,
					'sort_order'   => $sort++,
				);
			}
			$wpdb->insert( $table, $data );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		self::flush_cache();
		OHBP_Cost::flush_cache();
	}

	/**
	 * Delete every line on an assembly. Lines that use a deleted item as a component are
	 * kept on purpose and show as "Missing product" so the owner can fix the BOM.
	 *
	 * @param int $id Post id being deleted.
	 */
	public static function delete_for_item( $id ) {
		global $wpdb;
		$table = OHBP_Install::lines_table();
		$wpdb->delete( $table, array( 'assembly_id' => (int) $id ), array( '%d' ) );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::flush_cache();
	}

	/**
	 * Assemblies (as stored) that list a component directly.
	 *
	 * @param int $component_id Component id.
	 * @return int[]
	 */
	public static function direct_parents( $component_id ) {
		global $wpdb;
		$table = OHBP_Install::lines_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT assembly_id FROM %i WHERE component_id = %d', $table, (int) $component_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Expand a stored assembly id into the priced items it affects: a variable parent
	 * (shared lines) affects all its variations; anything else affects itself.
	 *
	 * @param int $assembly_id Stored assembly id.
	 * @return int[]
	 */
	public static function priced_targets( $assembly_id ) {
		$product = wc_get_product( $assembly_id );
		if ( $product && $product->is_type( 'variable' ) ) {
			return array_map( 'intval', $product->get_children() );
		}
		return array( (int) $assembly_id );
	}

	/**
	 * Every priced item whose cost depends, directly or through sub-assemblies, on $id.
	 *
	 * @param int $id Component or assembly id.
	 * @return int[]
	 */
	public static function where_used_closure( $id ) {
		$visited = array();
		$queue   = array( (int) $id );
		$out     = array();
		while ( $queue ) {
			$current = array_shift( $queue );
			foreach ( self::direct_parents( $current ) as $stored ) {
				foreach ( self::priced_targets( $stored ) as $target ) {
					if ( isset( $visited[ $target ] ) || $target === (int) $id ) {
						continue;
					}
					$visited[ $target ] = true;
					$out[]              = $target;
					$queue[]            = $target;
				}
			}
		}
		return $out;
	}

	/**
	 * All priced assemblies in the store.
	 *
	 * @return int[]
	 */
	public static function all_priced_assemblies() {
		global $wpdb;
		$table = OHBP_Install::lines_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT assembly_id FROM %i', $table ) ) );
		$out    = array();
		foreach ( $stored as $sid ) {
			if ( ! get_post( $sid ) ) {
				continue;
			}
			foreach ( self::priced_targets( $sid ) as $t ) {
				$out[ $t ] = $t;
			}
		}
		return array_values( $out );
	}

	/**
	 * Display parts for a component: product name, variation attributes, SKU.
	 * This is what makes a BOM line say "Frame — Size: Large, Color: Blue"
	 * instead of just the parent product.
	 *
	 * @param int $id Product or variation id.
	 * @return array{name:string, attributes:string, sku:string, id:int, exists:bool, edit_url:string}
	 */
	public static function describe( $id ) {
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product ) {
			return array(
				'name'       => sprintf( /* translators: %d: product id */ __( 'Missing product #%d', 'oakhammer-bom-pricing' ), (int) $id ),
				'attributes' => '',
				'sku'        => '',
				'id'         => (int) $id,
				'exists'     => false,
				'edit_url'   => '',
			);
		}

		$attributes = '';
		$name       = $product->get_name();
		$edit_id    = $product->get_id();
		if ( $product->is_type( 'variation' ) ) {
			$parent     = wc_get_product( $product->get_parent_id() );
			$name       = $parent ? $parent->get_name() : $name;
			$attributes = wc_get_formatted_variation( $product, true, true, false );
			$edit_id    = $product->get_parent_id();
		}

		return array(
			'name'       => wp_strip_all_tags( $name ),
			'attributes' => wp_strip_all_tags( $attributes ),
			'sku'        => (string) $product->get_sku(),
			'id'         => (int) $product->get_id(),
			'exists'     => true,
			'edit_url'   => (string) get_edit_post_link( $edit_id, 'raw' ),
		);
	}

	/**
	 * One-line label: "Name — Attr: Val, Attr: Val (SKU)".
	 *
	 * @param int $id Product or variation id.
	 * @return string
	 */
	public static function label( $id ) {
		$d     = self::describe( $id );
		$label = $d['name'];
		if ( '' !== $d['attributes'] ) {
			$label .= ' — ' . $d['attributes'];
		}
		$label .= ' (' . ( '' !== $d['sku'] ? $d['sku'] : '#' . $d['id'] ) . ')';
		return $label;
	}
}
