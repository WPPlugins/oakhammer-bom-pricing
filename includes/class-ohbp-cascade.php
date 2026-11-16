<?php
/**
 * Cost cascade: when a component cost or a BOM changes, recompute every assembly
 * that depends on it (through any depth of sub-assemblies).
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Watches cost meta and BOM saves.
 */
class OHBP_Cascade {

	const OPTION_ATTENTION = 'ohbp_attention'; // assembly_id => array{time, trigger, trigger_old, trigger_new, old, new}.

	/**
	 * Old meta values captured before an update.
	 *
	 * @var array
	 */
	private static $before = array();

	/**
	 * Suspend depth (internal writes don't re-trigger).
	 *
	 * @var int
	 */
	private static $suspended = 0;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'update_post_meta', array( __CLASS__, 'capture_before' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta_written' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta_written' ), 10, 4 );
		add_action( 'delete_post_meta', array( __CLASS__, 'capture_before_delete' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta_deleted' ), 10, 4 );
		add_action( 'deleted_post', array( __CLASS__, 'on_post_deleted' ), 10, 2 );
	}

	/**
	 * Pause cascade handling.
	 */
	public static function suspend() {
		++self::$suspended;
	}

	/**
	 * Resume cascade handling.
	 */
	public static function resume() {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Whether a meta key is a watched cost key.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_watched( $key ) {
		return in_array( $key, OHBP_Cost::watched_meta_keys(), true );
	}

	/**
	 * Capture the value before an update.
	 *
	 * @param int    $meta_id   Meta id.
	 * @param int    $object_id Post id.
	 * @param string $key       Meta key.
	 * @param mixed  $value     New value.
	 */
	public static function capture_before( $meta_id, $object_id, $key, $value ) {
		if ( self::is_watched( $key ) ) {
			self::$before[ $object_id . '|' . $key ] = get_post_meta( $object_id, $key, true );
		}
	}

	/**
	 * Capture the value before a delete.
	 *
	 * @param array  $meta_ids  Meta ids.
	 * @param int    $object_id Post id.
	 * @param string $key       Meta key.
	 * @param mixed  $value     Value.
	 */
	public static function capture_before_delete( $meta_ids, $object_id, $key, $value ) {
		self::capture_before( 0, $object_id, $key, $value );
	}

	/**
	 * Cost meta added or updated.
	 *
	 * @param int    $meta_id   Meta id.
	 * @param int    $object_id Post id.
	 * @param string $key       Meta key.
	 * @param mixed  $value     New value.
	 */
	public static function on_meta_written( $meta_id, $object_id, $key, $value ) {
		if ( ! self::is_watched( $key ) ) {
			return;
		}
		$k   = $object_id . '|' . $key;
		$old = isset( self::$before[ $k ] ) ? self::$before[ $k ] : '';
		unset( self::$before[ $k ] );
		self::component_cost_changed( (int) $object_id, $old, $value );
	}

	/**
	 * Cost meta deleted.
	 *
	 * @param array  $meta_ids  Meta ids.
	 * @param int    $object_id Post id.
	 * @param string $key       Meta key.
	 * @param mixed  $value     Value.
	 */
	public static function on_meta_deleted( $meta_ids, $object_id, $key, $value ) {
		if ( ! self::is_watched( $key ) ) {
			return;
		}
		$k   = $object_id . '|' . $key;
		$old = isset( self::$before[ $k ] ) ? self::$before[ $k ] : '';
		unset( self::$before[ $k ] );
		self::component_cost_changed( (int) $object_id, $old, '' );
	}

	/**
	 * A product was deleted: drop its own BOM and recompute anything that used it.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function on_post_deleted( $post_id, $post = null ) {
		if ( $post && ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		OHBP_BOM::delete_for_item( $post_id );
		OHBP_Cost::flush_cache();
		self::run( (int) $post_id, OHBP_BOM::where_used_closure( (int) $post_id ), (int) $post_id );
	}

	/**
	 * Handle a unit cost change on a component.
	 *
	 * @param int   $id  Component id.
	 * @param mixed $old Old raw value.
	 * @param mixed $new New raw value.
	 */
	public static function component_cost_changed( $id, $old, $new ) {
		if ( self::$suspended ) {
			return;
		}
		$old_f = is_numeric( $old ) ? (float) $old : null;
		$new_f = is_numeric( $new ) ? (float) $new : null;
		if ( $old_f === $new_f || ( null !== $old_f && null !== $new_f && abs( $old_f - $new_f ) < 0.00001 ) ) {
			return;
		}

		OHBP_BOM::flush_cache();
		OHBP_Cost::flush_cache();

		/**
		 * Fires when a component's unit cost changes (before dependent assemblies are recomputed).
		 *
		 * @param int        $id  Component id.
		 * @param float|null $old Old cost.
		 * @param float|null $new New cost.
		 */
		do_action( 'ohbp_component_cost_changed', $id, $old_f, $new_f );

		// A variable parent's cost is the fallback for variations without their own cost.
		$product = wc_get_product( $id );
		$seeds   = array( $id );
		if ( $product && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child ) {
				if ( '' === get_post_meta( $child, OHBP_Cost::META_COST, true ) ) {
					$seeds[] = (int) $child;
				}
			}
		}

		$targets = array();
		foreach ( $seeds as $seed ) {
			$targets = array_merge( $targets, OHBP_BOM::where_used_closure( $seed ) );
		}
		self::run( $id, array_unique( $targets ), $id, $old_f, $new_f );
	}

	/**
	 * A BOM (lines on $stored_id) changed: recompute its priced targets and everything above them.
	 *
	 * @param int $stored_id Assembly id the lines are stored on.
	 */
	public static function bom_changed( $stored_id ) {
		if ( self::$suspended ) {
			return;
		}
		OHBP_BOM::flush_cache();
		OHBP_Cost::flush_cache();
		$targets = OHBP_BOM::priced_targets( $stored_id );
		foreach ( OHBP_BOM::priced_targets( $stored_id ) as $t ) {
			$targets = array_merge( $targets, OHBP_BOM::where_used_closure( $t ) );
		}
		self::run( $stored_id, array_unique( $targets ), $stored_id );
	}

	/**
	 * Recompute a set of assemblies and fire change events.
	 *
	 * @param int        $trigger     Id that caused the change.
	 * @param int[]      $targets     Assemblies to recompute.
	 * @param int        $trigger_id  Same as $trigger (kept for clarity in events).
	 * @param float|null $trigger_old Trigger's old cost, if a cost change.
	 * @param float|null $trigger_new Trigger's new cost, if a cost change.
	 * @return array[] Changes: id, old, new.
	 */
	private static function run( $trigger, array $targets, $trigger_id, $trigger_old = null, $trigger_new = null ) {
		if ( ! $targets ) {
			return array();
		}
		OHBP_Cost::flush_cache();
		$attention = (array) get_option( self::OPTION_ATTENTION, array() );
		$changes   = array();

		foreach ( $targets as $aid ) {
			$aid = (int) $aid;
			if ( ! OHBP_BOM::is_assembly( $aid ) ) {
				continue;
			}
			$old = OHBP_Cost::get_stored_rollup( $aid );
			$new = OHBP_Cost::rollup( $aid )['total'];
			if ( null !== $old && abs( $old - $new ) < 0.00001 ) {
				continue;
			}
			OHBP_Cost::store_rollup( $aid, $new );

			$attention[ $aid ] = array(
				'time'        => time(),
				'trigger'     => (int) $trigger_id,
				'trigger_old' => $trigger_old,
				'trigger_new' => $trigger_new,
				'old'         => $old,
				'new'         => $new,
			);
			$changes[]         = array(
				'id'  => $aid,
				'old' => $old,
				'new' => $new,
			);
		}

		update_option( self::OPTION_ATTENTION, $attention, false );

		foreach ( $changes as $c ) {
			/**
			 * Fires when an assembly's rolled-up cost changes.
			 *
			 * @param int        $assembly_id Assembly id.
			 * @param float|null $old         Previous stored cost (null if never stored).
			 * @param float      $new         New cost.
			 * @param int        $trigger_id  Component or BOM that caused it.
			 */
			do_action( 'ohbp_assembly_cost_changed', $c['id'], $c['old'], $c['new'], (int) $trigger_id );
		}

		return $changes;
	}

	/**
	 * Remove an item from the attention list (after a push or when it's in sync).
	 *
	 * @param int $id Assembly id.
	 */
	public static function clear_attention( $id ) {
		$attention = (array) get_option( self::OPTION_ATTENTION, array() );
		if ( isset( $attention[ $id ] ) ) {
			unset( $attention[ $id ] );
			update_option( self::OPTION_ATTENTION, $attention, false );
		}
	}

	/**
	 * Cached count of items needing attention (used by the menu badge and notice on every admin page).
	 *
	 * @return int
	 */
	public static function attention_count() {
		$n = get_transient( 'ohbp_attention_count' );
		if ( false === $n ) {
			$n = count( self::get_attention() );
			set_transient( 'ohbp_attention_count', $n, 10 * MINUTE_IN_SECONDS );
		}
		return (int) $n;
	}

	/**
	 * Drop the cached count.
	 */
	public static function flush_attention_count() {
		delete_transient( 'ohbp_attention_count' );
	}

	/**
	 * Attention list, pruned of items that are in sync or gone.
	 *
	 * @return array
	 */
	public static function get_attention() {
		$attention = (array) get_option( self::OPTION_ATTENTION, array() );
		$changed   = false;
		foreach ( array_keys( $attention ) as $id ) {
			if ( ! wc_get_product( $id ) || ! OHBP_BOM::is_assembly( $id ) ) {
				unset( $attention[ $id ] );
				$changed = true;
				continue;
			}
			$s = OHBP_Push::status( $id );
			if ( in_array( $s['status'], array( 'in_sync', 'manual' ), true ) ) {
				unset( $attention[ $id ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION_ATTENTION, $attention, false );
		}
		return $attention;
	}
}

add_action( 'ohbp_price_pushed', array( 'OHBP_Cascade', 'clear_attention' ), 5 );
add_action( 'ohbp_price_pushed', array( 'OHBP_Cascade', 'flush_attention_count' ), 6 );
add_action( 'update_option_' . OHBP_Cascade::OPTION_ATTENTION, array( 'OHBP_Cascade', 'flush_attention_count' ) );
add_action( 'add_option_' . OHBP_Cascade::OPTION_ATTENTION, array( 'OHBP_Cascade', 'flush_attention_count' ) );
// Regular price edited by hand: the item may now be in (or out of) sync.
add_action( 'woocommerce_update_product', array( 'OHBP_Cascade', 'flush_attention_count' ) );
add_action( 'woocommerce_update_product_variation', array( 'OHBP_Cascade', 'flush_attention_count' ) );
