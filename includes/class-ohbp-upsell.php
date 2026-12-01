<?php
/**
 * Moment-based upgrade tips (PLUGIN-REQ-002).
 *
 * Shared Oakhammer component 1.1.0, stamped from oakhammer-ops/common/upsell. Edit the template
 * there and re-stamp; don't edit this copy.
 *
 * Rules this class enforces (WordPress.org guideline 11 and our own standard):
 * - Renders only on the plugin's own screens (the `is_own_screen` callback) and only for users who can
 *   manage the plugin. Never an admin-wide notice, never a dashboard widget.
 * - Plain text plus one link. Dismissible: once dismissed a tip stays gone for that user. "Don't show
 *   tips like this" turns every tip off for that user.
 * - Hidden once the matching paid plan is active.
 * - Never blocks anything: it only prints a box.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upgrade tips.
 */
class OHBP_Upsell {

	const VERSION = '1.1.0';

	/** User meta: tip id => time dismissed. The key `_all` turns every tip off. */
	const META = 'ohbp_upsell_dismissed';

	/** admin-post action for the dismiss links. */
	const ACTION = 'ohbp_upsell_dismiss';

	/** Dismissing this id turns all tips off. */
	const ALL = '_all';

	/**
	 * Settings from setup().
	 *
	 * @var array
	 */
	protected static $args = array();

	/**
	 * Tip ids already printed in this request (one box per tip per page).
	 *
	 * @var array
	 */
	protected static $printed = array();

	/**
	 * Configure once when the plugin boots.
	 *
	 * @param array $args {
	 *     @type callable $is_own_screen   (): bool — true only on the plugin's own admin screens.
	 *     @type callable $plan_active     ( string $plan ): bool — true when that plan (or higher) is licensed.
	 *     @type callable $trial_available (): bool — true when a free trial of Pro can still be started.
	 *     @type callable $cta_url         ( string $plan, bool $trial ): string — where the link goes.
	 *     @type string   $capability      Who sees tips. Default manage_options.
	 * }
	 */
	public static function setup( array $args ) {
		self::$args = wp_parse_args(
			$args,
			array(
				'is_own_screen'   => '__return_false',
				'plan_active'     => '__return_false',
				'trial_available' => '__return_false',
				'cta_url'         => null,
				'capability'      => 'manage_options',
			)
		);
		if ( ! has_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_dismiss' ) ) ) {
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_dismiss' ) );
		}
	}

	/**
	 * Print a tip if it should show. Call it from inside the plugin's own screen, at the moment the
	 * situation applies.
	 *
	 * @param string $id        Tip id (stable; used for dismissal).
	 * @param string $message   Plain-text message.
	 * @param string $cta_label Link text. Empty: the default ("Try Pro free for N days" / "See what Pro adds").
	 * @param string $cta_url   Link target. Empty: the configured cta_url callback.
	 * @param string $plan      Plan that removes the tip: pro or business.
	 * @return bool Whether it was printed.
	 */
	public static function maybe_show( $id, $message, $cta_label = '', $cta_url = '', $plan = 'pro' ) {
		$html = self::html( $id, $message, $cta_label, $cta_url, $plan );
		if ( '' === $html ) {
			return false;
		}
		self::$printed[ $id ] = true;
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
		return true;
	}

	/**
	 * Whether a tip may show to the current user right now (screen, capability, plan, dismissal).
	 *
	 * @param string $id   Tip id.
	 * @param string $plan pro or business.
	 * @return bool
	 */
	public static function should_show( $id, $plan = 'pro' ) {
		$user = get_current_user_id();
		if ( ! $user || ! current_user_can( self::arg( 'capability' ) ) ) {
			return false;
		}
		if ( ! self::call( 'is_own_screen' ) ) {
			return false;
		}
		if ( self::plan_active( $plan ) ) {
			return false;
		}
		if ( self::is_dismissed( $id, $user ) ) {
			return false;
		}
		/**
		 * Turn tips off entirely (e.g. for agencies), or one tip.
		 *
		 * @param bool   $show Whether to show.
		 * @param string $id   Tip id.
		 * @param string $plan Plan.
		 */
		return (bool) apply_filters( 'ohbp_upsell_show', true, $id, $plan );
	}

	/**
	 * The tip's HTML, or '' when it shouldn't show.
	 *
	 * @param string $id        Tip id.
	 * @param string $message   Plain-text message.
	 * @param string $cta_label Link text.
	 * @param string $cta_url   Link target.
	 * @param string $plan      pro or business.
	 * @return string
	 */
	public static function html( $id, $message, $cta_label = '', $cta_url = '', $plan = 'pro' ) {
		$id   = sanitize_key( $id );
		$plan = 'business' === $plan ? 'business' : 'pro';
		if ( '' === $id || isset( self::$printed[ $id ] ) || ! self::should_show( $id, $plan ) ) {
			return '';
		}
		$trial = 'pro' === $plan && self::trial_available();
		if ( '' === $cta_label ) {
			$cta_label = self::default_label( $plan, $trial );
		}
		if ( '' === $cta_url ) {
			$cta_url = (string) self::call( 'cta_url', array( $plan, $trial ) );
		}

		$out  = '<div class="notice notice-info inline ohbp-upsell" data-tip="' . esc_attr( $id ) . '" style="margin:12px 0">';
		$out .= '<p>' . esc_html( wp_strip_all_tags( $message ) );
		if ( '' !== $cta_url ) {
			$out .= ' <a class="ohbp-upsell-cta" href="' . esc_url( $cta_url ) . '">' . esc_html( $cta_label ) . '</a>';
		}
		$out .= '</p><p class="ohbp-upsell-actions" style="margin-top:0"><small>';
		$out .= '<a href="' . esc_url( self::dismiss_url( $id ) ) . '">' . esc_html__( 'Dismiss', 'oakhammer-bom-pricing' ) . '</a> · ';
		$out .= '<a href="' . esc_url( self::dismiss_url( self::ALL ) ) . '">' . esc_html__( "Don't show tips like this", 'oakhammer-bom-pricing' ) . '</a>';
		$out .= '</small></p></div>';
		return $out;
	}

	/**
	 * Default link text.
	 *
	 * @param string $plan  pro or business.
	 * @param bool   $trial Whether a Pro trial is available.
	 * @return string
	 */
	public static function default_label( $plan, $trial ) {
		if ( 'pro' === $plan && $trial ) {
			$days = (int) apply_filters( 'ohbp_upsell_trial_days', 14 );
			/* translators: %d: number of days */
			return sprintf( __( 'Try Pro free for %d days', 'oakhammer-bom-pricing' ), $days );
		}
		return 'business' === $plan ? __( 'See what Business adds', 'oakhammer-bom-pricing' ) : __( 'See what Pro adds', 'oakhammer-bom-pricing' );
	}

	/**
	 * Whether that plan (or higher) is active.
	 *
	 * @param string $plan pro or business.
	 * @return bool
	 */
	public static function plan_active( $plan ) {
		return (bool) self::call( 'plan_active', array( $plan ) );
	}

	/**
	 * Whether a free Pro trial can still be started.
	 *
	 * @return bool
	 */
	public static function trial_available() {
		return (bool) self::call( 'trial_available' );
	}

	/**
	 * Whether a tip (or all tips) was dismissed by a user.
	 *
	 * @param string $id      Tip id.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function is_dismissed( $id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$done    = get_user_meta( $user_id, self::META, true );
		$done    = is_array( $done ) ? $done : array();
		return isset( $done[ self::ALL ] ) || isset( $done[ sanitize_key( $id ) ] );
	}

	/**
	 * Dismiss a tip (or `_all`) for a user.
	 *
	 * @param string $id      Tip id or `_all`.
	 * @param int    $user_id User.
	 */
	public static function dismiss( $id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$id      = self::ALL === $id ? self::ALL : sanitize_key( $id );
		if ( ! $user_id || '' === $id ) {
			return;
		}
		$done        = get_user_meta( $user_id, self::META, true );
		$done        = is_array( $done ) ? $done : array();
		$done[ $id ] = time();
		update_user_meta( $user_id, self::META, $done );
	}

	/**
	 * Bring every tip back for a user (tests, support).
	 *
	 * @param int $user_id User.
	 */
	public static function reset( $user_id = 0 ) {
		delete_user_meta( $user_id ? (int) $user_id : get_current_user_id(), self::META );
		self::$printed = array();
	}

	/**
	 * Forget which tips were printed in this request (tests).
	 */
	public static function reset_printed() {
		self::$printed = array();
	}

	/**
	 * Nonced link that dismisses a tip; the handler goes back to the screen it came from.
	 *
	 * @param string $id Tip id or `_all`.
	 * @return string
	 */
	public static function dismiss_url( $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'tip'    => $id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $id
		);
	}

	/**
	 * Check a dismiss request and store it. Separate from the redirect so it can be tested.
	 *
	 * @param array $req Request ($_GET).
	 * @return bool Whether it was stored.
	 */
	public static function process_dismiss( array $req ) {
		$id    = isset( $req['tip'] ) ? (string) wp_unslash( $req['tip'] ) : '';
		$id    = self::ALL === $id ? self::ALL : sanitize_key( $id );
		$nonce = isset( $req['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $req['_wpnonce'] ) ) : '';
		if ( '' === $id || ! get_current_user_id() || ! current_user_can( self::arg( 'capability' ) ) ) {
			return false;
		}
		if ( ! wp_verify_nonce( $nonce, self::ACTION . '_' . $id ) ) {
			return false;
		}
		self::dismiss( $id );
		return true;
	}

	/**
	 * admin-post handler for the dismiss links.
	 */
	public static function handle_dismiss() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in process_dismiss().
		$req = $_GET;
		if ( ! self::process_dismiss( $req ) ) {
			wp_die( esc_html__( 'That link has expired. Go back and try again.', 'oakhammer-bom-pricing' ), '', array( 'response' => 403 ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * A setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	protected static function arg( $key ) {
		return isset( self::$args[ $key ] ) ? self::$args[ $key ] : null;
	}

	/**
	 * Call a callback setting.
	 *
	 * @param string $key  Key.
	 * @param array  $args Arguments.
	 * @return mixed
	 */
	protected static function call( $key, array $args = array() ) {
		$cb = self::arg( $key );
		return is_callable( $cb ) ? call_user_func_array( $cb, $args ) : null;
	}
}
