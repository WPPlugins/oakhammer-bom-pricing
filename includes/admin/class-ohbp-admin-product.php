<?php
/**
 * Product editor: unit cost fields, BOM tab, per-variation BOM, saving.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product edit screen integration.
 */
class OHBP_Admin_Product {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );

		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'simple_cost_field' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_cost_field' ), 10, 3 );

		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_panel' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'render_variation_panel' ), 20, 3 );

		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product' ), 50 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation' ), 20, 2 );

		add_action( 'wp_ajax_ohbp_search_components', array( __CLASS__, 'ajax_search' ) );
	}

	/**
	 * Scripts and styles on the product editor.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}
		wp_enqueue_style( 'ohbp-admin', OHBP_URL . 'assets/admin.css', array(), OHBP_VERSION );
		wp_enqueue_script( 'ohbp-admin', OHBP_URL . 'assets/admin.js', array( 'jquery', 'jquery-ui-sortable', 'selectWoo', 'wc-enhanced-select' ), OHBP_VERSION, true );

		wp_localize_script(
			'ohbp-admin',
			'ohbpAdmin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'ohbp_search' ),
				'defaultRule'  => OHBP_Pricing::default_rule(),
				'defaultLabel' => OHBP_Pricing::describe_rule( OHBP_Pricing::default_rule() ),
				'money'        => array(
					'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
					'decimals'  => wc_get_price_decimals(),
					'decSep'    => wc_get_price_decimal_separator(),
					'thouSep'   => wc_get_price_thousand_separator(),
					'format'    => get_woocommerce_price_format(),
				),
				'i18n'         => array(
					'search'     => __( 'Search by name or SKU…', 'oakhammer-bom-pricing' ),
					'noCost'     => __( 'no cost', 'oakhammer-bom-pricing' ),
					'subAsm'     => __( 'sub-assembly', 'oakhammer-bom-pricing' ),
					'manual'     => __( 'Manual — no price is computed', 'oakhammer-bom-pricing' ),
					'margin'     => __( 'margin', 'oakhammer-bom-pricing' ),
					'belowCost'  => __( 'below cost', 'oakhammer-bom-pricing' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Unit cost fields                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Unit cost on simple products (General tab).
	 */
	public static function simple_cost_field() {
		if ( 'ohbp' !== OHBP_Settings::cost_source() ) {
			return;
		}
		global $post;
		woocommerce_wp_text_input(
			array(
				'id'          => '_ohbp_cost',
				'value'       => wc_format_localized_decimal( get_post_meta( $post->ID, OHBP_Cost::META_COST, true ) ),
				'label'       => __( 'Unit cost', 'oakhammer-bom-pricing' ) . ' (' . get_woocommerce_currency_symbol() . ')',
				'data_type'   => 'price',
				'desc_tip'    => true,
				'description' => __( 'What one of these costs you. Used when this item is a component in a BOM. Ignored if this product has its own BOM.', 'oakhammer-bom-pricing' ),
				'class'       => 'short ohbp-unit-cost',
			)
		);
	}

	/**
	 * Unit cost on each variation.
	 *
	 * @param int     $loop           Variation index.
	 * @param array   $variation_data Data.
	 * @param WP_Post $variation      Variation post.
	 */
	public static function variation_cost_field( $loop, $variation_data, $variation ) {
		if ( 'ohbp' !== OHBP_Settings::cost_source() ) {
			return;
		}
		woocommerce_wp_text_input(
			array(
				'id'            => "ohbp_var_cost_{$loop}",
				'name'          => "ohbp_var_cost[{$loop}]",
				'value'         => wc_format_localized_decimal( get_post_meta( $variation->ID, OHBP_Cost::META_COST, true ) ),
				'label'         => __( 'Unit cost', 'oakhammer-bom-pricing' ) . ' (' . get_woocommerce_currency_symbol() . ')',
				'data_type'     => 'price',
				'wrapper_class' => 'form-row form-row-first',
				'desc_tip'      => true,
				'description'   => __( 'What this specific variation costs you, when it is used as a component.', 'oakhammer-bom-pricing' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* BOM tab                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Add the tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function add_tab( $tabs ) {
		$tabs['ohbp'] = array(
			'label'    => __( 'BOM & Pricing', 'oakhammer-bom-pricing' ),
			'target'   => 'ohbp_product_data',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 25,
		);
		return $tabs;
	}

	/**
	 * Render the BOM tab panel.
	 */
	public static function render_panel() {
		global $post;
		$product = wc_get_product( $post->ID );
		$id      = $post->ID;
		$lines   = OHBP_BOM::get_own_lines( $id );
		$rule    = get_post_meta( $id, OHBP_Pricing::META_RULE, true );
		$push    = 'yes' === OHBP_Settings::get( 'push_on_save' );
		?>
		<div id="ohbp_product_data" class="panel woocommerce_options_panel hidden ohbp-panel" data-ohbp-scope="product">
			<div class="options_group ohbp-section">
				<h4 class="ohbp-h show_if_simple"><?php esc_html_e( 'Bill of materials', 'oakhammer-bom-pricing' ); ?></h4>
				<h4 class="ohbp-h show_if_variable"><?php esc_html_e( 'Shared lines — included in every variation', 'oakhammer-bom-pricing' ); ?></h4>
				<p class="ohbp-help show_if_variable"><?php esc_html_e( 'Put parts every variation uses here (common parts, packaging, labor). Add the parts that differ, such as a size- or color-specific part, on each variation under Variations → BOM & pricing.', 'oakhammer-bom-pricing' ); ?></p>
				<?php self::render_lines_editor( 'ohbp', $lines, $id ); ?>
			</div>

			<div class="options_group ohbp-section">
				<h4 class="ohbp-h"><?php esc_html_e( 'Pricing rule', 'oakhammer-bom-pricing' ); ?></h4>
				<?php self::render_rule_fields( 'ohbp[rule]', is_array( $rule ) ? $rule : array(), false ); ?>
			</div>

			<div class="options_group ohbp-section">
				<div class="show_if_simple"><?php self::render_summary( $id ); ?></div>
				<p class="form-field">
					<label for="ohbp_push"><?php esc_html_e( 'Apply price', 'oakhammer-bom-pricing' ); ?></label>
					<input type="checkbox" id="ohbp_push" name="ohbp[push]" value="1" <?php checked( $push ); ?> />
					<span class="description show_if_simple"><?php esc_html_e( 'Set the regular price to the computed price when I update this product', 'oakhammer-bom-pricing' ); ?></span>
					<span class="description show_if_variable"><?php esc_html_e( 'Set every BOM-priced variation\'s regular price to its computed price when I update this product', 'oakhammer-bom-pricing' ); ?></span>
				</p>
			</div>

			<?php self::render_where_used( $product ? $product : $id ); ?>
			<?php wp_nonce_field( 'ohbp_save_product', 'ohbp_nonce' ); ?>
		</div>
		<?php
	}

	/**
	 * Per-variation BOM section.
	 *
	 * @param int     $loop           Index.
	 * @param array   $variation_data Data.
	 * @param WP_Post $variation      Variation post.
	 */
	public static function render_variation_panel( $loop, $variation_data, $variation ) {
		$vid   = $variation->ID;
		$lines = OHBP_BOM::get_own_lines( $vid );
		$rule  = get_post_meta( $vid, OHBP_Pricing::META_RULE, true );
		$open  = $lines || is_array( $rule );
		$push  = 'yes' === OHBP_Settings::get( 'push_on_save' );
		?>
		<div class="ohbp-variation <?php echo $open ? 'is-open' : ''; ?>" data-ohbp-scope="variation" data-loop="<?php echo esc_attr( $loop ); ?>">
			<h4 class="ohbp-variation-toggle">
				<button type="button" class="button-link" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>">
					<?php esc_html_e( 'BOM & pricing', 'oakhammer-bom-pricing' ); ?>
					<span class="ohbp-variation-badge"></span>
				</button>
			</h4>
			<div class="ohbp-variation-body">
				<p class="ohbp-help"><?php esc_html_e( 'Parts specific to this variation. Shared lines from the BOM & Pricing tab are added automatically.', 'oakhammer-bom-pricing' ); ?></p>
				<?php self::render_lines_editor( "ohbp_var[{$loop}]", $lines, $vid ); ?>
				<div class="ohbp-rule-wrap">
					<strong><?php esc_html_e( 'Pricing rule', 'oakhammer-bom-pricing' ); ?></strong>
					<?php self::render_rule_fields( "ohbp_var[{$loop}][rule]", is_array( $rule ) ? $rule : array(), true ); ?>
				</div>
				<?php self::render_summary( $vid ); ?>
				<label class="ohbp-push-label">
					<input type="checkbox" name="ohbp_var[<?php echo esc_attr( $loop ); ?>][push]" value="1" <?php checked( $push ); ?> />
					<?php esc_html_e( 'Set this variation\'s regular price to the computed price when saved', 'oakhammer-bom-pricing' ); ?>
				</label>
				<?php self::render_where_used( $vid ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The editable lines table.
	 *
	 * @param string  $prefix      Input name prefix.
	 * @param array[] $lines       Stored lines.
	 * @param int     $assembly_id Owner id (excluded from search).
	 */
	private static function render_lines_editor( $prefix, array $lines, $assembly_id ) {
		?>
		<div class="ohbp-lines" data-prefix="<?php echo esc_attr( $prefix ); ?>" data-exclude="<?php echo esc_attr( $assembly_id ); ?>">
			<table class="widefat ohbp-lines-table">
				<thead>
					<tr>
						<th class="ohbp-col-handle"></th>
						<th class="ohbp-col-item"><?php esc_html_e( 'Component', 'oakhammer-bom-pricing' ); ?></th>
						<th class="ohbp-col-qty"><?php esc_html_e( 'Qty', 'oakhammer-bom-pricing' ); ?></th>
						<th class="ohbp-col-unit"><?php esc_html_e( 'Unit cost', 'oakhammer-bom-pricing' ); ?></th>
						<th class="ohbp-col-ext"><?php esc_html_e( 'Extended', 'oakhammer-bom-pricing' ); ?></th>
						<th class="ohbp-col-remove"></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $lines as $i => $line ) {
						self::render_line_row( $prefix, $i, $line );
					}
					?>
				</tbody>
				<tfoot>
					<tr>
						<td colspan="4" class="ohbp-add">
							<button type="button" class="button ohbp-add-component"><?php esc_html_e( 'Add component', 'oakhammer-bom-pricing' ); ?></button>
							<button type="button" class="button ohbp-add-custom"><?php esc_html_e( 'Add labor / other cost', 'oakhammer-bom-pricing' ); ?></button>
						</td>
						<td class="ohbp-col-ext ohbp-lines-total" colspan="2"></td>
					</tr>
				</tfoot>
			</table>
		</div>
		<?php
	}

	/**
	 * One line row. Component rows show the specific variation (attributes + SKU).
	 *
	 * @param string $prefix Name prefix.
	 * @param int    $i      Row index.
	 * @param array  $line   Line.
	 */
	private static function render_line_row( $prefix, $i, array $line ) {
		$name = $prefix . '[lines][' . (int) $i . ']';
		$qty  = wc_format_localized_decimal( (float) $line['qty'] );

		if ( $line['component_id'] ) {
			$cid  = (int) $line['component_id'];
			$d    = OHBP_BOM::describe( $cid );
			$unit = OHBP_Cost::get_cost( $cid );
			$sub  = OHBP_BOM::is_assembly( $cid );
			$none = ! $sub && null === OHBP_Cost::get_unit_cost( $cid );
			?>
			<tr class="ohbp-line" data-kind="component" data-unit="<?php echo esc_attr( $unit ); ?>">
				<td class="ohbp-col-handle"><span class="ohbp-handle" aria-hidden="true">⋮⋮</span></td>
				<td class="ohbp-col-item">
					<select class="ohbp-component-search" name="<?php echo esc_attr( $name ); ?>[component_id]" style="width:100%">
						<option value="<?php echo esc_attr( $cid ); ?>" selected="selected"><?php echo esc_html( OHBP_BOM::label( $cid ) ); ?></option>
					</select>
					<div class="ohbp-line-meta">
						<?php if ( '' !== $d['attributes'] ) : ?>
							<span class="ohbp-attrs"><?php echo esc_html( $d['attributes'] ); ?></span>
						<?php endif; ?>
						<span class="ohbp-sku"><?php echo esc_html( '' !== $d['sku'] ? 'SKU ' . $d['sku'] : '#' . $d['id'] ); ?></span>
						<?php if ( $sub ) : ?>
							<span class="ohbp-tag"><?php esc_html_e( 'sub-assembly', 'oakhammer-bom-pricing' ); ?></span>
						<?php endif; ?>
						<?php if ( ! $d['exists'] ) : ?>
							<span class="ohbp-tag ohbp-tag-warn"><?php esc_html_e( 'missing', 'oakhammer-bom-pricing' ); ?></span>
						<?php elseif ( $d['edit_url'] ) : ?>
							<a href="<?php echo esc_url( $d['edit_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'edit', 'oakhammer-bom-pricing' ); ?></a>
						<?php endif; ?>
					</div>
				</td>
				<td class="ohbp-col-qty"><input type="text" class="ohbp-qty wc_input_decimal" name="<?php echo esc_attr( $name ); ?>[qty]" value="<?php echo esc_attr( $qty ); ?>" /></td>
				<td class="ohbp-col-unit"><span class="ohbp-unit-display"><?php echo $none ? '<em class="ohbp-warn">' . esc_html__( 'no cost', 'oakhammer-bom-pricing' ) . '</em>' : wp_kses_post( wc_price( $unit ) ); ?></span></td>
				<td class="ohbp-col-ext ohbp-ext"></td>
				<td class="ohbp-col-remove"><button type="button" class="ohbp-remove" aria-label="<?php esc_attr_e( 'Remove line', 'oakhammer-bom-pricing' ); ?>">×</button></td>
			</tr>
			<?php
			return;
		}
		?>
		<tr class="ohbp-line" data-kind="custom">
			<td class="ohbp-col-handle"><span class="ohbp-handle" aria-hidden="true">⋮⋮</span></td>
			<td class="ohbp-col-item"><input type="text" class="ohbp-label" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $line['label'] ); ?>" placeholder="<?php esc_attr_e( 'Labor, packaging, freight…', 'oakhammer-bom-pricing' ); ?>" /></td>
			<td class="ohbp-col-qty"><input type="text" class="ohbp-qty wc_input_decimal" name="<?php echo esc_attr( $name ); ?>[qty]" value="<?php echo esc_attr( $qty ); ?>" /></td>
			<td class="ohbp-col-unit"><input type="text" class="ohbp-unit-input wc_input_price" name="<?php echo esc_attr( $name ); ?>[unit_cost]" value="<?php echo esc_attr( wc_format_localized_price( (float) $line['unit_cost'] ) ); ?>" /></td>
			<td class="ohbp-col-ext ohbp-ext"></td>
			<td class="ohbp-col-remove"><button type="button" class="ohbp-remove" aria-label="<?php esc_attr_e( 'Remove line', 'oakhammer-bom-pricing' ); ?>">×</button></td>
		</tr>
		<?php
	}

	/**
	 * Pricing rule inputs.
	 *
	 * @param string $name        Name prefix.
	 * @param array  $rule        Stored rule (may be empty).
	 * @param bool   $is_variation Whether inheriting from the product is possible.
	 */
	private static function render_rule_fields( $name, array $rule, $is_variation ) {
		$mode     = isset( $rule['mode'] ) ? $rule['mode'] : 'inherit';
		$value    = isset( $rule['value'] ) ? $rule['value'] : '';
		$rounding = isset( $rule['rounding'] ) ? $rule['rounding'] : OHBP_Settings::get( 'default_rounding' );
		$inherit  = $is_variation
			? __( 'Same as product', 'oakhammer-bom-pricing' )
			/* translators: %s: default rule description */
			: sprintf( __( 'Store default (%s)', 'oakhammer-bom-pricing' ), OHBP_Pricing::describe_rule( OHBP_Pricing::default_rule() ) );
		$uid      = 'ohbp' . md5( $name );
		?>
		<div class="ohbp-rule" data-variation="<?php echo $is_variation ? '1' : '0'; ?>">
			<p class="form-field">
				<label for="<?php echo esc_attr( $uid ); ?>_mode"><?php esc_html_e( 'Price by', 'oakhammer-bom-pricing' ); ?></label>
				<select id="<?php echo esc_attr( $uid ); ?>_mode" class="ohbp-rule-mode" name="<?php echo esc_attr( $name ); ?>[mode]">
					<option value="inherit" <?php selected( $mode, 'inherit' ); ?>><?php echo esc_html( $inherit ); ?></option>
					<?php foreach ( OHBP_Settings::modes() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $mode, $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="form-field ohbp-rule-detail">
				<label for="<?php echo esc_attr( $uid ); ?>_value"><?php esc_html_e( 'Value', 'oakhammer-bom-pricing' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $uid ); ?>_value" class="ohbp-rule-value wc_input_decimal short" name="<?php echo esc_attr( $name ); ?>[value]" value="<?php echo esc_attr( '' === $value ? '' : wc_format_localized_decimal( $value ) ); ?>" />
			</p>
			<p class="form-field ohbp-rule-detail">
				<label for="<?php echo esc_attr( $uid ); ?>_rounding"><?php esc_html_e( 'Rounding', 'oakhammer-bom-pricing' ); ?></label>
				<select id="<?php echo esc_attr( $uid ); ?>_rounding" class="ohbp-rule-rounding" name="<?php echo esc_attr( $name ); ?>[rounding]">
					<?php foreach ( OHBP_Settings::roundings() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $rounding, $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		</div>
		<?php
	}

	/**
	 * Live summary box (JS fills it; server values are the fallback).
	 *
	 * @param int $id Item id.
	 */
	private static function render_summary( $id ) {
		$product = wc_get_product( $id );
		$current = $product ? $product->get_regular_price() : '';
		$status  = OHBP_BOM::is_assembly( $id ) ? OHBP_Push::status( $id ) : null;
		?>
		<div class="ohbp-summary" data-current="<?php echo esc_attr( $current ); ?>">
			<div class="ohbp-summary-cell">
				<span class="ohbp-summary-label"><?php esc_html_e( 'Rolled-up cost', 'oakhammer-bom-pricing' ); ?></span>
				<span class="ohbp-summary-value ohbp-sum-cost"><?php echo $status ? wp_kses_post( wc_price( $status['cost'] ) ) : '—'; ?></span>
			</div>
			<div class="ohbp-summary-cell">
				<span class="ohbp-summary-label"><?php esc_html_e( 'Computed price', 'oakhammer-bom-pricing' ); ?></span>
				<span class="ohbp-summary-value ohbp-sum-price"><?php echo ( $status && null !== $status['computed'] ) ? wp_kses_post( wc_price( $status['computed'] ) ) : '—'; ?></span>
				<span class="ohbp-summary-sub ohbp-sum-rule"></span>
			</div>
			<div class="ohbp-summary-cell">
				<span class="ohbp-summary-label"><?php esc_html_e( 'Current regular price', 'oakhammer-bom-pricing' ); ?></span>
				<span class="ohbp-summary-value ohbp-sum-current"><?php echo '' !== $current ? wp_kses_post( wc_price( $current ) ) : '—'; ?></span>
				<span class="ohbp-summary-sub ohbp-sum-margin"></span>
			</div>
			<?php if ( $status && $status['warnings'] ) : ?>
				<ul class="ohbp-warnings">
					<?php foreach ( $status['warnings'] as $w ) : ?>
						<li><?php echo esc_html( $w ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php
			/**
			 * Fires at the end of the BOM summary box. Add-ons add lines here.
			 *
			 * @param int        $id     Item id.
			 * @param array|null $status OHBP_Push::status(), or null if the item has no BOM.
			 */
			do_action( 'ohbp_summary_after', $id, $status );
			?>
		</div>
		<?php
	}

	/**
	 * "Used in" list for an item that is a component elsewhere.
	 *
	 * @param WC_Product|int $product_or_id Product or id.
	 */
	private static function render_where_used( $product_or_id ) {
		$ids = array();
		if ( $product_or_id instanceof WC_Product ) {
			$ids[] = $product_or_id->get_id();
			if ( $product_or_id->is_type( 'variable' ) ) {
				$ids = array_merge( $ids, $product_or_id->get_children() );
			}
		} else {
			$ids[] = (int) $product_or_id;
		}

		$used = array();
		foreach ( $ids as $cid ) {
			foreach ( OHBP_BOM::direct_parents( $cid ) as $aid ) {
				$used[ $aid ][] = $cid;
			}
		}
		if ( ! $used ) {
			return;
		}
		?>
		<div class="options_group ohbp-section ohbp-where-used">
			<h4 class="ohbp-h"><?php esc_html_e( 'Used as a component in', 'oakhammer-bom-pricing' ); ?></h4>
			<ul>
				<?php foreach ( $used as $aid => $cids ) : ?>
					<?php $d = OHBP_BOM::describe( $aid ); ?>
					<li>
						<?php if ( $d['edit_url'] ) : ?>
							<a href="<?php echo esc_url( $d['edit_url'] ); ?>"><?php echo esc_html( OHBP_BOM::label( $aid ) ); ?></a>
						<?php else : ?>
							<?php echo esc_html( OHBP_BOM::label( $aid ) ); ?>
						<?php endif; ?>
						<?php if ( count( $ids ) > 1 ) : ?>
							<span class="ohbp-muted">
								<?php
								/* translators: %s: component labels */
								echo esc_html( sprintf( __( '(uses %s)', 'oakhammer-bom-pricing' ), implode( ', ', array_map( array( 'OHBP_BOM', 'label' ), $cids ) ) ) );
								?>
							</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Saving                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Parse posted lines.
	 *
	 * @param mixed $raw Raw posted lines.
	 * @return array[]
	 */
	private static function parse_lines( $raw ) {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$qty = isset( $row['qty'] ) ? (float) wc_format_decimal( $row['qty'] ) : 1.0;
			if ( ! empty( $row['component_id'] ) ) {
				$out[] = array(
					'component_id' => absint( $row['component_id'] ),
					'qty'          => $qty,
				);
			} elseif ( isset( $row['label'] ) ) {
				$out[] = array(
					'component_id' => null,
					'label'        => sanitize_text_field( $row['label'] ),
					'unit_cost'    => isset( $row['unit_cost'] ) ? (float) wc_format_decimal( $row['unit_cost'] ) : 0.0,
					'qty'          => $qty,
				);
			}
		}
		return $out;
	}

	/**
	 * Parse a posted rule.
	 *
	 * @param mixed $raw Raw rule.
	 * @return array|null
	 */
	private static function parse_rule( $raw ) {
		if ( ! is_array( $raw ) || empty( $raw['mode'] ) || 'inherit' === $raw['mode'] ) {
			return null;
		}
		return array(
			'mode'     => sanitize_key( $raw['mode'] ),
			'value'    => isset( $raw['value'] ) ? wc_format_decimal( $raw['value'] ) : 0,
			'rounding' => isset( $raw['rounding'] ) ? sanitize_key( $raw['rounding'] ) : 'none',
		);
	}

	/**
	 * Compare two sets of lines.
	 *
	 * @param array $a Parsed/new.
	 * @param array $b Stored.
	 * @return bool
	 */
	private static function lines_equal( array $a, array $b ) {
		$norm = static function ( $lines ) {
			return array_map(
				static function ( $l ) {
					return empty( $l['component_id'] )
						? array( 'c', (string) $l['label'], round( (float) $l['unit_cost'], 4 ), round( (float) $l['qty'], 4 ) )
						: array( 'p', (int) $l['component_id'], round( (float) $l['qty'], 4 ) );
				},
				array_values( $lines )
			);
		};
		return $norm( $a ) === $norm( $b );
	}

	/**
	 * Save simple or variable product.
	 *
	 * @param int $post_id Product id.
	 */
	public static function save_product( $post_id ) {
		if ( ! isset( $_POST['ohbp_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ohbp_nonce'] ) ), 'ohbp_save_product' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['_ohbp_cost'] ) && 'ohbp' === OHBP_Settings::cost_source() ) {
			$c = wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_ohbp_cost'] ) ) );
			OHBP_Cost::set_unit_cost( $post_id, '' === $c ? null : $c );
		}

		$data  = isset( $_POST['ohbp'] ) && is_array( $_POST['ohbp'] ) ? map_deep( wp_unslash( $_POST['ohbp'] ), 'sanitize_text_field' ) : array();
		$lines = self::parse_lines( isset( $data['lines'] ) ? $data['lines'] : array() );
		$rule  = self::parse_rule( isset( $data['rule'] ) ? $data['rule'] : null );

		OHBP_Pricing::save_rule( $post_id, $rule );

		if ( ! self::lines_equal( $lines, OHBP_BOM::get_own_lines( $post_id ) ) ) {
			OHBP_BOM::save_lines( $post_id, $lines );
		}
		// Always recompute so a rule change or a first save stores the roll-up.
		OHBP_Cascade::bom_changed( $post_id );

		if ( ! empty( $data['push'] ) ) {
			$product = wc_get_product( $post_id );
			$targets = ( $product && $product->is_type( 'variable' ) ) ? $product->get_children() : array( $post_id );
			foreach ( $targets as $t ) {
				if ( OHBP_BOM::is_assembly( $t ) ) {
					OHBP_Push::push( $t, 'save' );
				}
			}
		}
	}

	/**
	 * Save one variation.
	 *
	 * @param int $variation_id Variation id.
	 * @param int $i            Loop index.
	 */
	public static function save_variation( $variation_id, $i ) {
		// Nonce is verified by WooCommerce (save-variations) before this action fires.
		if ( ! current_user_can( 'edit_product', $variation_id ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the save-variations nonce before this action.
		if ( isset( $_POST['ohbp_var_cost'][ $i ] ) && 'ohbp' === OHBP_Settings::cost_source() ) {
			$c = wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['ohbp_var_cost'][ $i ] ) ) );
			OHBP_Cost::set_unit_cost( $variation_id, '' === $c ? null : $c );
		}

		if ( ! isset( $_POST['ohbp_var'][ $i ] ) || ! is_array( $_POST['ohbp_var'][ $i ] ) ) {
			return;
		}
		$data = map_deep( wp_unslash( $_POST['ohbp_var'][ $i ] ), 'sanitize_text_field' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$lines = self::parse_lines( isset( $data['lines'] ) ? $data['lines'] : array() );
		OHBP_Pricing::save_rule( $variation_id, self::parse_rule( isset( $data['rule'] ) ? $data['rule'] : null ) );
		if ( ! self::lines_equal( $lines, OHBP_BOM::get_own_lines( $variation_id ) ) ) {
			OHBP_BOM::save_lines( $variation_id, $lines );
		}
		OHBP_Cascade::bom_changed( $variation_id );

		if ( ! empty( $data['push'] ) && OHBP_BOM::is_assembly( $variation_id ) ) {
			OHBP_Push::push( $variation_id, 'save' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Component search                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * AJAX: search simple products and individual variations.
	 */
	public static function ajax_search() {
		check_ajax_referer( 'ohbp_search', 'security' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( null, 403 );
		}
		$term    = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
		$exclude = isset( $_GET['exclude'] ) ? absint( $_GET['exclude'] ) : 0;
		if ( strlen( $term ) < 2 && ! is_numeric( $term ) ) {
			wp_send_json( array() );
		}

		$store = WC_Data_Store::load( 'product' );
		$ids   = $store->search_products( $term, '', true, true, 30 );

		$exclude_ids = array( $exclude );
		$ex          = $exclude ? wc_get_product( $exclude ) : null;
		if ( $ex && $ex->is_type( 'variable' ) ) {
			$exclude_ids = array_merge( $exclude_ids, $ex->get_children() );
		}

		$results = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( ! $id || in_array( $id, $exclude_ids, true ) ) {
				continue;
			}
			$p = wc_get_product( $id );
			// Only things you can actually stock/buy one of: simple products and specific variations.
			if ( ! $p || ! ( $p->is_type( 'simple' ) || $p->is_type( 'variation' ) ) ) {
				continue;
			}
			$d         = OHBP_BOM::describe( $id );
			$is_asm    = OHBP_BOM::is_assembly( $id );
			$unit      = $is_asm ? OHBP_Cost::get_cost( $id ) : OHBP_Cost::get_unit_cost( $id );
			$results[] = array(
				'id'         => $id,
				'text'       => OHBP_BOM::label( $id ),
				'name'       => $d['name'],
				'attributes' => $d['attributes'],
				'sku'        => $d['sku'],
				'unit'       => null === $unit ? null : (float) $unit,
				'assembly'   => $is_asm,
				'edit_url'   => $d['edit_url'],
			);
		}
		wp_send_json( $results );
	}
}
