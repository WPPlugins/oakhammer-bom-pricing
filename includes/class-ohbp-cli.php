<?php
/**
 * WP-CLI commands.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage BOM pricing from the command line.
 */
class OHBP_CLI {

	/**
	 * List BOM-priced items.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only rows with this status (in_sync, drift, below_cost, unpriced, manual).
	 *
	 * [--format=<format>]
	 * : table, csv, json. Default table.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function list( $args, $assoc ) {
		$rows = array();
		foreach ( OHBP_BOM::all_priced_assemblies() as $id ) {
			if ( ! OHBP_BOM::is_assembly( $id ) ) {
				continue;
			}
			$s = OHBP_Push::status( $id );
			if ( ! empty( $assoc['status'] ) && $assoc['status'] !== $s['status'] ) {
				continue;
			}
			$rows[] = array(
				'id'       => $id,
				'item'     => OHBP_BOM::label( $id ),
				'cost'     => wc_format_decimal( $s['cost'], 2 ),
				'rule'     => OHBP_Pricing::describe_rule( $s['rule'] ),
				'computed' => null === $s['computed'] ? '' : wc_format_decimal( $s['computed'], 2 ),
				'current'  => null === $s['current'] ? '' : wc_format_decimal( $s['current'], 2 ),
				'status'   => $s['status'],
			);
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'item', 'cost', 'rule', 'computed', 'current', 'status' ) );
	}

	/**
	 * Show the cost roll-up for an item.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Product or variation id.
	 *
	 * [--format=<format>]
	 * : table or json.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function rollup( $args, $assoc ) {
		$id = (int) $args[0];
		$r  = OHBP_Cost::rollup( $id );
		if ( 'json' === ( $assoc['format'] ?? '' ) ) {
			WP_CLI::line( wp_json_encode( $r + array( 'status' => OHBP_Push::status( $id ) ) ) );
			return;
		}
		$rows = array_map(
			static function ( $l ) {
				return array(
					'scope'    => $l['scope'],
					'kind'     => $l['kind'],
					'line'     => $l['label'],
					'qty'      => $l['qty'],
					'unit'     => wc_format_decimal( $l['unit_cost'], 2 ),
					'extended' => wc_format_decimal( $l['extended'], 2 ),
				);
			},
			$r['lines']
		);
		WP_CLI\Utils\format_items( 'table', $rows, array( 'scope', 'kind', 'line', 'qty', 'unit', 'extended' ) );
		WP_CLI::line( 'Total cost: ' . wc_format_decimal( $r['total'], 2 ) );
		foreach ( $r['warnings'] as $w ) {
			WP_CLI::warning( $w );
		}
	}

	/**
	 * Set a component's unit cost (runs the cascade).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Product or variation id.
	 *
	 * <cost>
	 * : New unit cost.
	 *
	 * @subcommand set-cost
	 * @param array $args Args.
	 */
	public function set_cost( $args ) {
		OHBP_Cost::set_unit_cost( (int) $args[0], $args[1] );
		WP_CLI::success( sprintf( 'Cost of %s set to %s.', OHBP_BOM::label( (int) $args[0] ), $args[1] ) );
	}

	/**
	 * Replace the BOM lines on an item.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Product, variable parent (shared lines) or variation id.
	 *
	 * --lines=<json>
	 * : JSON array: [{"component_id":12,"qty":1},{"label":"Labor","unit_cost":45,"qty":1}]
	 *
	 * [--rule=<json>]
	 * : Optional rule: {"mode":"markup","value":35,"rounding":"charm_99"} or {"mode":"inherit"}.
	 *
	 * @subcommand set-bom
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function set_bom( $args, $assoc ) {
		$id    = (int) $args[0];
		$lines = json_decode( $assoc['lines'], true );
		if ( ! is_array( $lines ) ) {
			WP_CLI::error( '--lines must be a JSON array.' );
		}
		OHBP_BOM::save_lines( $id, $lines );
		if ( isset( $assoc['rule'] ) ) {
			OHBP_Pricing::save_rule( $id, json_decode( $assoc['rule'], true ) );
		}
		OHBP_Cascade::bom_changed( $id );
		WP_CLI::success( sprintf( 'BOM saved on %s (%d lines).', OHBP_BOM::label( $id ), count( OHBP_BOM::get_own_lines( $id ) ) ) );
	}

	/**
	 * Apply computed prices.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Items to push.
	 *
	 * [--all]
	 * : Push every item that isn't in sync.
	 *
	 * [--dry-run]
	 * : Show what would change.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function push( $args, $assoc ) {
		$ids = array_map( 'intval', $args );
		if ( ! empty( $assoc['all'] ) ) {
			$ids = OHBP_BOM::all_priced_assemblies();
		}
		if ( ! $ids ) {
			WP_CLI::error( 'Pass ids or --all.' );
		}
		$n = 0;
		foreach ( $ids as $id ) {
			$s = OHBP_Push::status( $id );
			if ( in_array( $s['status'], array( 'in_sync', 'manual' ), true ) ) {
				continue;
			}
			$label = OHBP_BOM::label( $id );
			if ( ! empty( $assoc['dry-run'] ) ) {
				WP_CLI::line( sprintf( '%s: %s -> %s', $label, null === $s['current'] ? '(none)' : $s['current'], $s['computed'] ) );
				continue;
			}
			$r = OHBP_Push::push( $id, 'cli' );
			if ( $r['ok'] ) {
				++$n;
				WP_CLI::line( sprintf( '%s: %s -> %s', $label, null === $r['old'] ? '(none)' : $r['old'], $r['new'] ) );
			} else {
				WP_CLI::warning( $label . ': ' . $r['message'] );
			}
		}
		WP_CLI::success( sprintf( '%d price(s) updated.', $n ) );
	}
}
