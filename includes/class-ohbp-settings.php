<?php
/**
 * Plugin settings, stored in one option and edited under
 * WooCommerce > Settings > Products > BOM Pricing.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings access and the settings screen.
 */
class OHBP_Settings {

	const OPTION = 'ohbp_settings';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'default_mode'     => 'markup',  // markup | margin | fixed | manual.
			'default_value'    => '40',
			'default_rounding' => 'charm_99', // none | up_1 | up_5 | up_10 | up_25 | charm_99.
			'cost_source'      => 'ohbp',     // ohbp | wc_cogs.
			'write_cogs'       => 'yes',      // Write rolled-up cost into WooCommerce's Cost of Goods field when available.
			'push_on_save'     => 'no',       // Default state of the "apply price on save" box.
		);
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	/**
	 * Whether WooCommerce's built-in Cost of Goods Sold feature is on.
	 *
	 * @return bool
	 */
	public static function wc_cogs_enabled() {
		return 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' )
			&& method_exists( 'WC_Product', 'get_cogs_value' );
	}

	/**
	 * Effective cost source (falls back to our own field if Woo COGS is off).
	 *
	 * @return string
	 */
	public static function cost_source() {
		return ( 'wc_cogs' === self::get( 'cost_source' ) && self::wc_cogs_enabled() ) ? 'wc_cogs' : 'ohbp';
	}

	/**
	 * Labels for pricing modes.
	 *
	 * @return array
	 */
	public static function modes() {
		return array(
			'markup' => __( 'Markup % on cost', 'oakhammer-bom-pricing' ),
			'margin' => __( 'Target margin %', 'oakhammer-bom-pricing' ),
			'fixed'  => __( 'Cost + fixed amount', 'oakhammer-bom-pricing' ),
			'manual' => __( 'Manual (show cost only, never push)', 'oakhammer-bom-pricing' ),
		);
	}

	/**
	 * Labels for rounding options.
	 *
	 * @return array
	 */
	public static function roundings() {
		return array(
			'none'     => __( 'No rounding', 'oakhammer-bom-pricing' ),
			'charm_99' => __( 'Up to .99 (e.g. 1,234.99)', 'oakhammer-bom-pricing' ),
			'up_1'     => __( 'Up to whole number', 'oakhammer-bom-pricing' ),
			'up_5'     => __( 'Up to next 5', 'oakhammer-bom-pricing' ),
			'up_10'    => __( 'Up to next 10', 'oakhammer-bom-pricing' ),
			'up_25'    => __( 'Up to next 25', 'oakhammer-bom-pricing' ),
			'up_10_01' => __( 'Up to next 10, minus .01 (e.g. 1,239.99)', 'oakhammer-bom-pricing' ),
		);
	}

	/**
	 * Register the settings section.
	 */
	public static function init_admin() {
		add_filter( 'woocommerce_get_sections_products', array( __CLASS__, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_products', array( __CLASS__, 'section_settings' ), 10, 2 );
	}

	/**
	 * Add "BOM Pricing" to the Products settings tab.
	 *
	 * @param array $sections Sections.
	 * @return array
	 */
	public static function add_section( $sections ) {
		$sections['ohbp'] = __( 'BOM Pricing', 'oakhammer-bom-pricing' );
		return $sections;
	}

	/**
	 * Settings fields for our section.
	 *
	 * @param array  $settings Settings.
	 * @param string $section  Current section.
	 * @return array
	 */
	public static function section_settings( $settings, $section ) {
		if ( 'ohbp' !== $section ) {
			return $settings;
		}

		$cogs_note = self::wc_cogs_enabled()
			? __( 'WooCommerce Cost of Goods Sold is enabled on this store.', 'oakhammer-bom-pricing' )
			: __( 'WooCommerce Cost of Goods Sold is not enabled (WooCommerce > Settings > Advanced > Features), so the BOM Pricing unit cost field is used.', 'oakhammer-bom-pricing' );

		return apply_filters(
			'ohbp_settings_fields',
			array(
				array(
					'title' => __( 'BOM Pricing', 'oakhammer-bom-pricing' ),
					'type'  => 'title',
					'desc'  => __( 'Store-wide defaults. Every product and variation can override the pricing rule on its BOM tab.', 'oakhammer-bom-pricing' ),
					'id'    => 'ohbp_section',
				),
				array(
					'title'   => __( 'Default pricing rule', 'oakhammer-bom-pricing' ),
					'id'      => self::OPTION . '[default_mode]',
					'type'    => 'select',
					'options' => self::modes(),
					'default' => 'markup',
				),
				array(
					'title'             => __( 'Default rule value', 'oakhammer-bom-pricing' ),
					'desc'              => __( 'Percent for markup and margin, currency amount for cost + fixed.', 'oakhammer-bom-pricing' ),
					'id'                => self::OPTION . '[default_value]',
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
					'default'           => '40',
				),
				array(
					'title'   => __( 'Default rounding', 'oakhammer-bom-pricing' ),
					'id'      => self::OPTION . '[default_rounding]',
					'type'    => 'select',
					'options' => self::roundings(),
					'default' => 'charm_99',
				),
				array(
					'title'   => __( 'Component cost source', 'oakhammer-bom-pricing' ),
					'desc'    => $cogs_note,
					'id'      => self::OPTION . '[cost_source]',
					'type'    => 'select',
					'options' => array(
						'ohbp'    => __( 'BOM Pricing unit cost field', 'oakhammer-bom-pricing' ),
						'wc_cogs' => __( 'WooCommerce Cost of Goods field', 'oakhammer-bom-pricing' ),
					),
					'default' => 'ohbp',
				),
				array(
					'title'   => __( 'Write rolled-up cost to WooCommerce Cost of Goods', 'oakhammer-bom-pricing' ),
					'desc'    => __( 'Keeps WooCommerce\'s own cost field (and its margin reports) in step with the BOM. Only applies when the feature is enabled.', 'oakhammer-bom-pricing' ),
					'id'      => self::OPTION . '[write_cogs]',
					'type'    => 'checkbox',
					'default' => 'yes',
				),
				array(
					'title'   => __( 'Apply computed price on save', 'oakhammer-bom-pricing' ),
					'desc'    => __( 'Pre-tick "Set regular price to the computed price" when editing a product.', 'oakhammer-bom-pricing' ),
					'id'      => self::OPTION . '[push_on_save]',
					'type'    => 'checkbox',
					'default' => 'no',
				),
				array(
					'type' => 'sectionend',
					'id'   => 'ohbp_section',
				),
			)
		);
	}
}
