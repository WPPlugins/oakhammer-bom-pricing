<?php
/**
 * WooCommerce > BOM Pricing: every BOM-priced item, its cost, computed vs current price.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The review list table.
 */
class OHBP_Review_Table extends WP_List_Table {

	/**
	 * All rows (before paging).
	 *
	 * @var array
	 */
	public $all_rows = array();

	/**
	 * Attention list.
	 *
	 * @var array
	 */
	private $attention = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'ohbp_item',
				'plural'   => 'ohbp_items',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Bulk actions (core has none; add-ons add them).
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return (array) apply_filters( 'ohbp_review_bulk_actions', array() );
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		$cols = array();
		if ( $this->get_bulk_actions() ) {
			$cols['cb'] = '<input type="checkbox" />';
		}
		return $cols + array(
			'product'  => __( 'Product', 'oakhammer-bom-pricing' ),
			'rule'     => __( 'Rule', 'oakhammer-bom-pricing' ),
			'cost'     => __( 'Cost', 'oakhammer-bom-pricing' ),
			'computed' => __( 'Computed', 'oakhammer-bom-pricing' ),
			'current'  => __( 'Current', 'oakhammer-bom-pricing' ),
			'diff'     => __( 'Change', 'oakhammer-bom-pricing' ),
			'margin'   => __( 'Margin', 'oakhammer-bom-pricing' ),
			'status'   => __( 'Status', 'oakhammer-bom-pricing' ),
			'actions'  => '',
		);
	}

	/**
	 * Views (status filters).
	 *
	 * @return array
	 */
	protected function get_views() {
		$counts = array(
			'all'       => count( $this->all_rows ),
			'attention' => 0,
			'in_sync'   => 0,
			'manual'    => 0,
		);
		foreach ( $this->all_rows as $r ) {
			if ( in_array( $r['status'], array( 'drift', 'below_cost', 'unpriced' ), true ) ) {
				++$counts['attention'];
			} elseif ( isset( $counts[ $r['status'] ] ) ) {
				++$counts[ $r['status'] ];
			}
		}
		$current = $this->current_view();
		$labels  = array(
			'all'       => __( 'All', 'oakhammer-bom-pricing' ),
			'attention' => __( 'Needs attention', 'oakhammer-bom-pricing' ),
			'in_sync'   => __( 'In sync', 'oakhammer-bom-pricing' ),
			'manual'    => __( 'Manual', 'oakhammer-bom-pricing' ),
		);
		$views   = array();
		foreach ( $labels as $k => $label ) {
			$url         = add_query_arg( 'ohbp_view', $k, admin_url( 'admin.php?page=ohbp-review' ) );
			$views[ $k ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$current === $k ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				(int) $counts[ $k ]
			);
		}
		return $views;
	}

	/**
	 * Current view.
	 *
	 * @return string
	 */
	public function current_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$v = isset( $_GET['ohbp_view'] ) ? sanitize_key( wp_unslash( $_GET['ohbp_view'] ) ) : '';
		if ( '' === $v ) {
			$v = 'attention';
			foreach ( $this->all_rows as $r ) {
				if ( in_array( $r['status'], array( 'drift', 'below_cost', 'unpriced' ), true ) ) {
					return 'attention';
				}
			}
			return 'all';
		}
		return in_array( $v, array( 'all', 'attention', 'in_sync', 'manual' ), true ) ? $v : 'all';
	}

	/**
	 * Load rows.
	 */
	public function prepare_items() {
		$this->attention = OHBP_Cascade::get_attention();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_REQUEST['s'] ) ? strtolower( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : '';

		$rows = array();
		foreach ( OHBP_BOM::all_priced_assemblies() as $id ) {
			if ( ! OHBP_BOM::is_assembly( $id ) || ! wc_get_product( $id ) ) {
				continue;
			}
			$d = OHBP_BOM::describe( $id );
			if ( '' !== $search && false === strpos( strtolower( $d['name'] . ' ' . $d['attributes'] . ' ' . $d['sku'] ), $search ) ) {
				continue;
			}
			$rows[] = OHBP_Push::status( $id ) + array( 'describe' => $d );
		}

		$order = array(
			'below_cost' => 0,
			'drift'      => 1,
			'unpriced'   => 2,
			'in_sync'    => 3,
			'manual'     => 4,
		);
		usort(
			$rows,
			static function ( $a, $b ) use ( $order ) {
				$c = $order[ $a['status'] ] <=> $order[ $b['status'] ];
				return 0 !== $c ? $c : strcasecmp( $a['describe']['name'] . $a['describe']['attributes'], $b['describe']['name'] . $b['describe']['attributes'] );
			}
		);
		$this->all_rows = $rows;

		$view = $this->current_view();
		if ( 'attention' === $view ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $r ) {
						return in_array( $r['status'], array( 'drift', 'below_cost', 'unpriced' ), true );
					}
				)
			);
		} elseif ( 'all' !== $view ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $r ) use ( $view ) {
						return $r['status'] === $view;
					}
				)
			);
		}

		$per_page    = $this->get_items_per_page( 'ohbp_per_page', 50 );
		$total       = count( $rows );
		$this->items = array_slice( $rows, ( $this->get_pagenum() - 1 ) * $per_page, $per_page );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), array() );
	}

	/**
	 * Checkbox.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="ids[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Product column: name, the specific variation, SKU, and why it changed.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_product( $item ) {
		$d   = $item['describe'];
		$out = '<strong><a href="' . esc_url( $d['edit_url'] ) . '">' . esc_html( $d['name'] ) . '</a></strong>';
		if ( '' !== $d['attributes'] ) {
			$out .= '<span class="ohbp-variant">' . esc_html( $d['attributes'] ) . '</span>';
		}
		$out .= '<span class="ohbp-sub">' . esc_html( '' !== $d['sku'] ? 'SKU ' . $d['sku'] : '#' . $d['id'] ) . '</span>';

		if ( isset( $this->attention[ $item['id'] ] ) ) {
			$a = $this->attention[ $item['id'] ];
			if ( ! empty( $a['trigger'] ) && (int) $a['trigger'] !== (int) $item['id'] ) {
				if ( null !== $a['trigger_old'] || null !== $a['trigger_new'] ) {
					$why = sprintf(
						/* translators: 1: component, 2: old cost, 3: new cost */
						__( '%1$s cost changed %2$s → %3$s', 'oakhammer-bom-pricing' ),
						OHBP_BOM::label( $a['trigger'] ),
						null === $a['trigger_old'] ? '—' : wp_strip_all_tags( wc_price( $a['trigger_old'] ) ),
						null === $a['trigger_new'] ? '—' : wp_strip_all_tags( wc_price( $a['trigger_new'] ) )
					);
				} else {
					/* translators: %s: item label */
					$why = sprintf( __( 'BOM changed on %s', 'oakhammer-bom-pricing' ), OHBP_BOM::label( $a['trigger'] ) );
				}
				$out .= '<span class="ohbp-trigger">' . esc_html( $why ) . '</span>';
			}
		}
		foreach ( $item['warnings'] as $w ) {
			$out .= '<span class="ohbp-trigger ohbp-warn">' . esc_html( $w ) . '</span>';
		}
		return $out;
	}

	/**
	 * Other columns.
	 *
	 * @param array  $item Row.
	 * @param string $col  Column.
	 * @return string
	 */
	protected function column_default( $item, $col ) {
		switch ( $col ) {
			case 'rule':
				$src = array(
					'default'   => __( 'store default', 'oakhammer-bom-pricing' ),
					'product'   => __( 'product', 'oakhammer-bom-pricing' ),
					'variation' => __( 'variation', 'oakhammer-bom-pricing' ),
				);
				return esc_html( OHBP_Pricing::describe_rule( $item['rule'] ) ) . '<span class="ohbp-sub">' . esc_html( $src[ $item['rule']['source'] ] ?? '' ) . '</span>';
			case 'cost':
				return wp_kses_post( wc_price( $item['cost'] ) );
			case 'computed':
				return null === $item['computed'] ? '—' : wp_kses_post( wc_price( $item['computed'] ) );
			case 'current':
				$s = null === $item['current'] ? '—' : wp_kses_post( wc_price( $item['current'] ) );
				if ( null !== $item['sale'] ) {
					/* translators: %s: sale price */
					$s .= '<span class="ohbp-sub">' . esc_html( sprintf( __( 'sale %s', 'oakhammer-bom-pricing' ), wp_strip_all_tags( wc_price( $item['sale'] ) ) ) ) . '</span>';
				}
				return $s;
			case 'diff':
				if ( null === $item['computed'] || null === $item['current'] ) {
					return '—';
				}
				$diff = $item['computed'] - $item['current'];
				if ( abs( $diff ) < 0.005 ) {
					return '—';
				}
				$pct = $item['current'] > 0 ? $diff / $item['current'] * 100 : 0;
				return sprintf(
					'<span class="%s">%s%s</span><span class="ohbp-sub">%s%%</span>',
					$diff > 0 ? 'ohbp-diff-up' : 'ohbp-diff-down',
					$diff > 0 ? '+' : '−',
					wp_kses_post( wc_price( abs( $diff ) ) ),
					esc_html( ( $diff > 0 ? '+' : '' ) . number_format_i18n( $pct, 1 ) )
				);
			case 'margin':
				$now = null === $item['margin_current'] ? '—' : number_format_i18n( $item['margin_current'], 1 ) . '%';
				$new = null === $item['margin_computed'] ? '' : number_format_i18n( $item['margin_computed'], 1 ) . '%';
				return esc_html( $now ) . ( '' !== $new && 'in_sync' !== $item['status'] ? '<span class="ohbp-sub">→ ' . esc_html( $new ) . '</span>' : '' );
			case 'status':
				$labels = OHBP_Push::status_labels();
				return '<span class="ohbp-status ohbp-status-' . esc_attr( $item['status'] ) . '">' . esc_html( $labels[ $item['status'] ] ) . '</span>';
			case 'actions':
				if ( null === $item['computed'] || 'in_sync' === $item['status'] ) {
					return '';
				}
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'ohbp_push',
							'id'     => (int) $item['id'],
						),
						admin_url( 'admin-post.php' )
					),
					'ohbp_push_' . (int) $item['id']
				);
				return '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html__( 'Apply price', 'oakhammer-bom-pricing' ) . '</a>';
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		if ( 'attention' === $this->current_view() ) {
			esc_html_e( 'Every BOM-priced item matches its computed price.', 'oakhammer-bom-pricing' );
			return;
		}
		esc_html_e( 'No BOM-priced products yet. Open a product, go to the BOM & Pricing tab, and add components.', 'oakhammer-bom-pricing' );
	}
}

/**
 * The admin page wrapper.
 */
class OHBP_Admin_Review {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_ohbp_push', array( __CLASS__, 'handle_single_push' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Menu item.
	 */
	public static function menu() {
		$attention = OHBP_Cascade::attention_count();
		$bubble    = $attention ? ' <span class="awaiting-mod count-' . $attention . '"><span class="pending-count">' . number_format_i18n( $attention ) . '</span></span>' : '';
		add_submenu_page(
			'woocommerce',
			__( 'BOM Pricing', 'oakhammer-bom-pricing' ),
			__( 'BOM Pricing', 'oakhammer-bom-pricing' ) . $bubble,
			'manage_woocommerce',
			'ohbp-review',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Styles.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( $hook ) {
		if ( false !== strpos( (string) $hook, 'ohbp-review' ) ) {
			wp_enqueue_style( 'ohbp-admin', OHBP_URL . 'assets/admin.css', array(), OHBP_VERSION );
		}
	}

	/**
	 * Single-item push.
	 */
	public static function handle_single_push() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is per-id and checked on the next line.
		check_admin_referer( 'ohbp_push_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_product', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to change this price.', 'oakhammer-bom-pricing' ) );
		}
		$r    = OHBP_Push::push( $id, 'manual' );
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=ohbp-review' );
		$back = remove_query_arg( array( 'ohbp_msg', 'ohbp_err', 'ohbp_n' ), $back );
		$back = $r['ok']
			? add_query_arg(
				array(
					'ohbp_msg' => 'pushed',
					'ohbp_n'   => 1,
				),
				$back
			)
			: add_query_arg( 'ohbp_err', self::stash_error( $r['message'] ), $back );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Keep an error message server-side for the next page load (so URLs never carry message text).
	 *
	 * @param string $message Message.
	 * @return string Short key for the redirect URL.
	 */
	public static function stash_error( $message ) {
		$token = substr( md5( $message . microtime() ), 0, 10 );
		set_transient( 'ohbp_err_' . get_current_user_id() . '_' . $token, (string) $message, 5 * MINUTE_IN_SECONDS );
		return $token;
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$table = new OHBP_Review_Table();

		/**
		 * Let add-ons process bulk actions. Return a redirect URL to redirect.
		 */
		$action = $table->current_action();
		if ( $action ) {
			check_admin_referer( 'bulk-ohbp_items' );
			$ids = isset( $_REQUEST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() above.
			do_action( 'ohbp_review_handle_bulk_action', $action, $ids );
		}

		$table->prepare_items();
		?>
		<div class="wrap ohbp-review">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'BOM Pricing', 'oakhammer-bom-pricing' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=ohbp' ) ); ?>"><?php esc_html_e( 'Settings', 'oakhammer-bom-pricing' ); ?></a>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=ohbp-help' ) ); ?>"><?php esc_html_e( 'Help & feedback', 'oakhammer-bom-pricing' ); ?></a>
			<hr class="wp-header-end" />
			<?php self::messages(); ?>
			<p><?php esc_html_e( 'Every product and variation priced from a bill of materials. "Computed" is what the pricing rule gives from today\'s component costs; "Current" is the regular price customers see.', 'oakhammer-bom-pricing' ); ?></p>
			<?php do_action( 'ohbp_review_before_table' ); ?>
			<?php $table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="ohbp-review" />
				<input type="hidden" name="ohbp_view" value="<?php echo esc_attr( $table->current_view() ); ?>" />
				<?php $table->search_box( __( 'Search', 'oakhammer-bom-pricing' ), 'ohbp' ); ?>
			</form>
			<form method="post">
				<input type="hidden" name="page" value="ohbp-review" />
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Result messages.
	 */
	private static function messages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['ohbp_msg'] ) && 'pushed' === $_GET['ohbp_msg'] ) {
			$n = isset( $_GET['ohbp_n'] ) ? absint( $_GET['ohbp_n'] ) : 1;
			/* translators: %d: number of prices */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d price updated.', '%d prices updated.', $n, 'oakhammer-bom-pricing' ), $n ) ) . '</p></div>';
		}
		if ( isset( $_GET['ohbp_err'] ) ) {
			$key = 'ohbp_err_' . get_current_user_id() . '_' . sanitize_key( wp_unslash( $_GET['ohbp_err'] ) );
			$msg = get_transient( $key );
			if ( $msg ) {
				delete_transient( $key );
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
			}
		}
		// phpcs:enable
		do_action( 'ohbp_review_messages' );
	}
}
