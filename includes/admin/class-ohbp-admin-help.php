<?php
/**
 * Help & feedback page: links to the docs and an in-plugin form for bug reports,
 * feature requests and questions. Nothing is sent unless the user submits the form.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Help and feedback.
 */
class OHBP_Admin_Help {

	const DOCS_URL = 'https://www.oakhammersoftware.com/bom-pricing/docs/';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 70 );
		add_filter( 'plugin_action_links_' . plugin_basename( OHBP_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/**
	 * Where feedback goes.
	 *
	 * @return string
	 */
	public static function support_email() {
		return OHBP_Feedback::support_email();
	}

	/**
	 * Hidden submenu page (linked from the review screen and the plugins list).
	 */
	public static function menu() {
		add_submenu_page( '', __( 'BOM Pricing help & feedback', 'oakhammer-bom-pricing' ), '', 'manage_woocommerce', 'ohbp-help', array( __CLASS__, 'render' ) );
	}

	/**
	 * Links under the plugin name.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=ohbp' ) ) . '">' . esc_html__( 'Settings', 'oakhammer-bom-pricing' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=ohbp-review' ) ) . '">' . esc_html__( 'Review prices', 'oakhammer-bom-pricing' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Links in the plugin description row.
	 *
	 * @param array  $meta Meta links.
	 * @param string $file Plugin file.
	 * @return array
	 */
	public static function row_meta( $meta, $file ) {
		if ( plugin_basename( OHBP_FILE ) === $file ) {
			$meta[] = '<a href="' . esc_url( self::DOCS_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Docs', 'oakhammer-bom-pricing' ) . '</a>';
			$meta[] = '<a href="' . esc_url( admin_url( 'admin.php?page=ohbp-help' ) ) . '">' . esc_html__( 'Help & feedback', 'oakhammer-bom-pricing' ) . '</a>';
		}
		return $meta;
	}

	/**
	 * Render the page; the form (and its submit) is the shared OHBP_Feedback component.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="wrap ohbp-help">
			<h1><?php esc_html_e( 'BOM Pricing: help & feedback', 'oakhammer-bom-pricing' ); ?></h1>

			<div class="ohbp-help-grid">
				<div class="card">
					<h2><?php esc_html_e( 'Guides', 'oakhammer-bom-pricing' ); ?></h2>
					<ul>
						<li><a href="<?php echo esc_url( self::DOCS_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'User guide: parts, kits, variations, pricing rules', 'oakhammer-bom-pricing' ); ?></a></li>
						<li><a href="<?php echo esc_url( self::DOCS_URL . '#pro' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Pro: automatic updates, bulk apply, history, CSV import', 'oakhammer-bom-pricing' ); ?></a></li>
						<li><a href="<?php echo esc_url( self::DOCS_URL . '#developers' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Developers: hooks, data, WP-CLI, updating costs from other systems', 'oakhammer-bom-pricing' ); ?></a></li>
						<li><a href="<?php echo esc_url( OHBP_Feedback::REWARDS_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Bug rewards: a free month for bugs we can confirm', 'oakhammer-bom-pricing' ); ?></a></li>
					</ul>
					<h2><?php esc_html_e( 'Quick start', 'oakhammer-bom-pricing' ); ?></h2>
					<ol>
						<li><?php esc_html_e( 'Enter a Unit cost on each part you buy (General tab, or each variation\'s pricing fields).', 'oakhammer-bom-pricing' ); ?></li>
						<li><?php esc_html_e( 'Open a product you build, go to BOM & Pricing, and add its parts and labor.', 'oakhammer-bom-pricing' ); ?></li>
						<li><?php esc_html_e( 'Pick a pricing rule, then tick "Apply price" and update the product.', 'oakhammer-bom-pricing' ); ?></li>
						<li>
							<?php
							printf(
								/* translators: %s: link to the review screen */
								esc_html__( 'When a part cost changes, affected products show up on %s.', 'oakhammer-bom-pricing' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=ohbp-review' ) ) . '">' . esc_html__( 'WooCommerce → BOM Pricing', 'oakhammer-bom-pricing' ) . '</a>'
							);
							?>
						</li>
					</ol>
				</div>

				<?php OHBP_Feedback::render_form(); ?>
			</div>
		</div>
		<?php
	}
}
