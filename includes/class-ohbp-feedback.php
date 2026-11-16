<?php
/**
 * Shared Help & feedback form: bug reports (with the bug-rewards banner), feature requests
 * and questions, optional diagnostics, report IDs and filterable email subjects.
 *
 * GENERATED from oakhammer-ops/common/feedback/class-feedback.php.tpl (component 1.0.0).
 * Do not edit in a plugin; edit the template and run stamp.py.
 *
 * @package Oakhammer\BOMPricing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Feedback form, report builder and sender.
 */
class OHBP_Feedback {

	const COMPONENT_VERSION = '1.0.0';
	const REWARDS_URL       = 'https://www.oakhammersoftware.com/bug-rewards/';

	/**
	 * Plugin config: slug, name, version, email (support address).
	 *
	 * @var array
	 */
	private static $config = array();

	/**
	 * Configure. Called once by the plugin.
	 *
	 * @param array $config Keys: slug, name, version, email.
	 */
	public static function setup( array $config ) {
		self::$config = wp_parse_args(
			$config,
			array(
				'slug'    => '',
				'name'    => '',
				'version' => '',
				'email'   => 'hello@oakhammer.app',
			)
		);
	}

	/**
	 * Config value.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function config( $key ) {
		return isset( self::$config[ $key ] ) ? (string) self::$config[ $key ] : '';
	}

	/**
	 * Report types.
	 *
	 * @return array
	 */
	public static function types() {
		return array(
			'bug'      => __( 'Bug report', 'oakhammer-bom-pricing' ),
			'feature'  => __( 'Feature request', 'oakhammer-bom-pricing' ),
			'question' => __( 'Question', 'oakhammer-bom-pricing' ),
		);
	}

	/**
	 * Where reports go.
	 *
	 * @return string
	 */
	public static function support_email() {
		return (string) apply_filters( 'ohbp_support_email', self::config( 'email' ) );
	}

	/**
	 * Clean posted or test input into the fields the form uses.
	 *
	 * @param array $raw Unslashed input.
	 * @return array
	 */
	public static function clean( array $raw ) {
		$type = isset( $raw['type'] ) ? sanitize_key( $raw['type'] ) : 'bug';
		if ( ! isset( self::types()[ $type ] ) ) {
			$type = 'bug';
		}
		$text = static function ( $k ) use ( $raw ) {
			return isset( $raw[ $k ] ) ? trim( sanitize_textarea_field( (string) $raw[ $k ] ) ) : '';
		};
		return array(
			'type'     => $type,
			'steps'    => $text( 'steps' ),
			'expected' => $text( 'expected' ),
			'actual'   => $text( 'actual' ),
			'message'  => $text( 'message' ),
			'email'    => isset( $raw['email'] ) ? sanitize_email( (string) $raw['email'] ) : '',
			'diag'     => ! empty( $raw['diag'] ),
		);
	}

	/**
	 * Validate cleaned input.
	 *
	 * @param array $in Output of clean().
	 * @return array Field => error message. Empty when valid.
	 */
	public static function validate( array $in ) {
		$errors = array();
		if ( 'bug' === $in['type'] ) {
			if ( '' === $in['steps'] ) {
				$errors['steps'] = __( 'Please list the steps to reproduce the problem.', 'oakhammer-bom-pricing' );
			}
			if ( '' === $in['email'] || ! is_email( $in['email'] ) ) {
				$errors['email'] = __( 'Please enter the email address we should reply to. We need it to confirm the report and send any reward.', 'oakhammer-bom-pricing' );
			}
		} else {
			if ( '' === $in['message'] ) {
				$errors['message'] = __( 'Please add some details.', 'oakhammer-bom-pricing' );
			}
			if ( '' !== $in['email'] && ! is_email( $in['email'] ) ) {
				$errors['email'] = __( 'That email address doesn\'t look right.', 'oakhammer-bom-pricing' );
			}
		}
		return $errors;
	}

	/**
	 * New report ID: <slug>-<yyyymmdd>-<4 chars>.
	 *
	 * @return string
	 */
	public static function report_id() {
		$chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
		$code  = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$code .= $chars[ wp_rand( 0, strlen( $chars ) - 1 ) ];
		}
		return self::config( 'slug' ) . '-' . gmdate( 'Ymd' ) . '-' . $code;
	}

	/**
	 * License plan and ID. Pro add-ons fill this in through the ohbp_feedback_license filter.
	 * Only the license ID is ever used, never the license key.
	 *
	 * @return array plan (free|pro|business), id (string, empty when none).
	 */
	public static function license() {
		$license = apply_filters(
			'ohbp_feedback_license',
			array(
				'plan' => 'free',
				'id'   => '',
			)
		);
		return array(
			'plan' => isset( $license['plan'] ) ? sanitize_key( $license['plan'] ) : 'free',
			'id'   => isset( $license['id'] ) ? preg_replace( '/[^0-9]/', '', (string) $license['id'] ) : '',
		);
	}

	/**
	 * Diagnostics: environment plus plugin-specific values from the ohbp_feedback_diagnostics
	 * filter. Never customer, order or key data.
	 *
	 * @return array Label => value.
	 */
	public static function diagnostics() {
		global $wp_version;
		$theme   = wp_get_theme();
		$license = self::license();
		$hpos    = 'unknown';
		$util    = '\Automattic\WooCommerce\Utilities\OrderUtil';
		if ( class_exists( $util ) && method_exists( $util, 'custom_orders_table_usage_is_enabled' ) ) {
			$hpos = call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) ) ? 'on' : 'off';
		}
		$diag  = array(
			'Plugin'       => self::config( 'name' ) . ' ' . self::config( 'version' ) . ' (' . self::config( 'slug' ) . ')',
			'License plan' => $license['plan'],
			'License ID'   => '' !== $license['id'] ? $license['id'] : 'none',
			'WordPress'    => $wp_version,
			'WooCommerce'  => defined( 'WC_VERSION' ) ? WC_VERSION : 'not active',
			'PHP'          => PHP_VERSION,
			'HPOS'         => $hpos,
			'Theme'        => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Multisite'    => is_multisite() ? 'yes' : 'no',
			'Site'         => home_url(),
		);
		$extra = apply_filters( 'ohbp_feedback_diagnostics', array() );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $k => $v ) {
				$diag[ sanitize_text_field( (string) $k ) ] = sanitize_text_field( (string) $v );
			}
		}
		$diag['Active plugins'] = implode( ', ', self::active_plugins() );
		return $diag;
	}

	/**
	 * Active plugins as "Name version".
	 *
	 * @return array
	 */
	public static function active_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( array_unique( $active ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Build the email for a cleaned, valid input.
	 *
	 * @param array  $in Output of clean().
	 * @param string $id Report ID (generated when empty).
	 * @return array id, to, subject, body, headers, diagnostics.
	 */
	public static function build( array $in, $id = '' ) {
		$id    = '' !== $id ? $id : self::report_id();
		$lead  = 'bug' === $in['type'] ? ( '' !== $in['actual'] ? $in['actual'] : $in['steps'] ) : $in['message'];
		$short = wp_trim_words( preg_replace( '/\s+/', ' ', $lead ), 8, '...' );
		$subj  = sprintf( '[%s][%s %s] %s %s', strtoupper( $in['type'] ), self::config( 'slug' ), self::config( 'version' ), $id, $short );

		$body  = 'Report ID: ' . $id . "\n";
		$body .= 'Type: ' . $in['type'] . "\n";
		$body .= 'Plugin: ' . self::config( 'name' ) . ' ' . self::config( 'version' ) . "\n";
		$body .= 'Reply to: ' . ( '' !== $in['email'] ? $in['email'] : 'not given' ) . "\n\n";
		if ( 'bug' === $in['type'] ) {
			$body .= "Steps to reproduce:\n" . $in['steps'] . "\n\n";
			$body .= "Expected result:\n" . ( '' !== $in['expected'] ? $in['expected'] : '-' ) . "\n\n";
			$body .= "Actual result:\n" . ( '' !== $in['actual'] ? $in['actual'] : '-' ) . "\n";
		} else {
			$body .= $in['message'] . "\n";
		}
		$diag = $in['diag'] ? self::diagnostics() : array();
		if ( $diag ) {
			$body .= "\n--- Diagnostics ---\n";
			foreach ( $diag as $k => $v ) {
				$body .= $k . ': ' . $v . "\n";
			}
		} else {
			$body .= "\n(Diagnostics not included.)\n";
		}
		$headers = array();
		if ( is_email( $in['email'] ) ) {
			$headers[] = 'Reply-To: ' . $in['email'];
		}
		return array(
			'id'          => $id,
			'to'          => self::support_email(),
			'subject'     => $subj,
			'body'        => $body,
			'headers'     => $headers,
			'diagnostics' => $diag,
		);
	}

	/**
	 * Send a built report. The ohbp_send_feedback filter can take over delivery (return true/false).
	 *
	 * @param array $report Output of build().
	 * @param array $in     Output of clean().
	 * @return bool
	 */
	public static function send( array $report, array $in ) {
		$handled = apply_filters( 'ohbp_send_feedback', null, $in['type'], $report['body'], $in['email'], $report['diagnostics'], $report );
		if ( null !== $handled ) {
			return (bool) $handled;
		}
		return wp_mail( $report['to'], $report['subject'], $report['body'], $report['headers'] );
	}

	/**
	 * Clean, validate, build and send. Used by the form and by tests.
	 *
	 * @param array $raw Unslashed input (type, steps, expected, actual, message, email, diag).
	 * @return array status (sent|failed|invalid), in, errors, report.
	 */
	public static function submit( array $raw ) {
		$state = array(
			'status' => 'invalid',
			'in'     => self::clean( $raw ),
			'errors' => array(),
			'report' => null,
		);
		$state['errors'] = self::validate( $state['in'] );
		if ( $state['errors'] ) {
			return $state;
		}
		$state['report'] = self::build( $state['in'] );
		$state['status'] = self::send( $state['report'], $state['in'] ) ? 'sent' : 'failed';
		return $state;
	}

	/**
	 * mailto: link with the same report.
	 *
	 * @param array $report Output of build().
	 * @return string
	 */
	public static function mailto( array $report ) {
		return 'mailto:' . $report['to'] . '?subject=' . rawurlencode( $report['subject'] ) . '&body=' . rawurlencode( $report['body'] );
	}

	/**
	 * Handle a POST from the form, if there is one.
	 *
	 * @return array|null Result of submit(), or null when nothing was posted.
	 */
	private static function handle() {
		$p = 'ohbp';
		if ( ! isset( $_POST[ $p . '_feedback_nonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $p . '_feedback_nonce' ] ) ), $p . '_feedback' ) ) {
			return null;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return null;
		}
		$raw = array();
		foreach ( array( 'type', 'steps', 'expected', 'actual', 'message', 'email', 'diag' ) as $k ) {
			if ( isset( $_POST[ $p . '_' . $k ] ) ) {
				$raw[ $k ] = sanitize_textarea_field( wp_unslash( $_POST[ $p . '_' . $k ] ) );
			}
		}
		return self::submit( $raw );
	}

	/**
	 * Render the form card (handles a submit first).
	 */
	public static function render_form() {
		$p     = 'ohbp';
		$state = self::handle();
		$user  = wp_get_current_user();
		$fresh = array(
			'type'  => 'bug',
			'email' => ( $user && $user->user_email ) ? $user->user_email : get_option( 'admin_email' ),
			'diag'  => 1,
		);
		$in    = $state ? $state['in'] : self::clean( $fresh );
		if ( $state && 'sent' === $state['status'] ) {
			$in = self::clean(
				array(
					'type'  => $in['type'],
					'email' => $in['email'],
					'diag'  => $in['diag'],
				)
			);
		}
		$err = $state ? $state['errors'] : array();

		self::script();
		if ( $state && 'sent' === $state['status'] ) {
			echo '<div class="notice notice-success"><p>';
			printf(
				/* translators: %s: report ID */
				esc_html__( 'Thanks, your report was sent. Your report ID is %s. We\'ll reply within one business day.', 'oakhammer-bom-pricing' ),
				'<strong><code>' . esc_html( $state['report']['id'] ) . '</code></strong>'
			);
			echo '</p></div>';
		} elseif ( $state && 'failed' === $state['status'] ) {
			echo '<div class="notice notice-warning"><p>';
			printf(
				/* translators: %s: report ID */
				esc_html__( 'This site could not send email. Use the button to send report %s from your own email app instead.', 'oakhammer-bom-pricing' ),
				'<code>' . esc_html( $state['report']['id'] ) . '</code>'
			);
			echo ' <a class="button" href="' . esc_url( self::mailto( $state['report'] ), array( 'mailto' ) ) . '">' . esc_html__( 'Open in my email app', 'oakhammer-bom-pricing' ) . '</a></p></div>';
		} elseif ( $state ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Please fix the highlighted fields and send again.', 'oakhammer-bom-pricing' ) . '</p></div>';
		}
		?>
		<div class="card <?php echo esc_attr( $p ); ?>-feedback">
			<h2><?php esc_html_e( 'Report a bug, suggest a feature or ask a question', 'oakhammer-bom-pricing' ); ?></h2>
			<form method="post" novalidate>
				<?php wp_nonce_field( $p . '_feedback', $p . '_feedback_nonce' ); ?>
				<p>
					<label for="<?php echo esc_attr( $p ); ?>_type"><strong><?php esc_html_e( 'What is this?', 'oakhammer-bom-pricing' ); ?></strong></label><br />
					<select id="<?php echo esc_attr( $p ); ?>_type" name="<?php echo esc_attr( $p ); ?>_type" data-fb-type>
						<?php foreach ( self::types() as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $in['type'], $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<div data-fb-show="bug">
					<p class="<?php echo esc_attr( $p ); ?>-reward" style="background:#f0f6fc;border-left:4px solid #2271b1;padding:8px 12px">
						<?php esc_html_e( 'Bug reports we can confirm earn a free month.', 'oakhammer-bom-pricing' ); ?>
						<a href="<?php echo esc_url( self::REWARDS_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See the rules', 'oakhammer-bom-pricing' ); ?></a>
					</p>
					<?php
					self::textarea( 'steps', __( 'Steps to reproduce', 'oakhammer-bom-pricing' ), $in['steps'], $err, __( '1. Go to ...  2. Click ...  3. ...', 'oakhammer-bom-pricing' ), true );
					self::textarea( 'expected', __( 'What you expected to happen', 'oakhammer-bom-pricing' ), $in['expected'], $err, '' );
					self::textarea( 'actual', __( 'What happened instead', 'oakhammer-bom-pricing' ), $in['actual'], $err, __( 'Include any error message you saw.', 'oakhammer-bom-pricing' ) );
					?>
				</div>
				<div data-fb-show="feature question">
					<?php self::textarea( 'message', __( 'Details', 'oakhammer-bom-pricing' ), $in['message'], $err, __( 'For a feature: what would it let you do? For a question: what are you trying to do?', 'oakhammer-bom-pricing' ), true ); ?>
				</div>
				<p>
					<label for="<?php echo esc_attr( $p ); ?>_email"><strong><?php esc_html_e( 'Your email (we reply here)', 'oakhammer-bom-pricing' ); ?></strong></label><br />
					<input type="email" id="<?php echo esc_attr( $p ); ?>_email" name="<?php echo esc_attr( $p ); ?>_email" class="regular-text" value="<?php echo esc_attr( $in['email'] ); ?>" />
					<?php self::error( 'email', $err ); ?>
				</p>
				<p>
					<label><input type="checkbox" name="<?php echo esc_attr( $p ); ?>_diag" value="1" <?php checked( $in['diag'] ); ?> /> <?php esc_html_e( 'Include diagnostic info (helps us reproduce bugs)', 'oakhammer-bom-pricing' ); ?></label>
				</p>
				<details>
					<summary><?php esc_html_e( 'What diagnostic info includes', 'oakhammer-bom-pricing' ); ?></summary>
					<table class="widefat striped" style="max-width:640px">
						<?php foreach ( self::diagnostics() as $k => $v ) : ?>
							<tr><th style="width:150px"><?php echo esc_html( $k ); ?></th><td><?php echo esc_html( (string) $v ); ?></td></tr>
						<?php endforeach; ?>
					</table>
					<p class="description"><?php esc_html_e( 'No customer, order or product data, and no license or API keys, are sent.', 'oakhammer-bom-pricing' ); ?></p>
				</details>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Send to Oakhammer', 'oakhammer-bom-pricing' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Textarea row.
	 *
	 * @param string $key         Field.
	 * @param string $label       Label.
	 * @param string $value       Value.
	 * @param array  $err         Errors.
	 * @param string $placeholder Placeholder.
	 * @param bool   $required    Required marker.
	 */
	private static function textarea( $key, $label, $value, array $err, $placeholder, $required = false ) {
		$id = 'ohbp_' . $key;
		echo '<p><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong>' . ( $required ? ' <span aria-hidden="true">*</span>' : '' ) . '</label><br />';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" rows="4" class="large-text" placeholder="' . esc_attr( $placeholder ) . '">' . esc_textarea( $value ) . '</textarea>';
		self::error( $key, $err );
		echo '</p>';
	}

	/**
	 * Inline field error.
	 *
	 * @param string $key Field.
	 * @param array  $err Errors.
	 */
	private static function error( $key, array $err ) {
		if ( isset( $err[ $key ] ) ) {
			echo '<span class="description" style="color:#b32d2e;display:block">' . esc_html( $err[ $key ] ) . '</span>';
		}
	}

	/**
	 * Show only the fields for the selected type.
	 */
	private static function script() {
		$handle = 'ohbp-feedback';
		wp_register_script( $handle, false, array(), self::COMPONENT_VERSION, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script(
			$handle,
			'(function(){var s=document.querySelector("[data-fb-type]");if(!s){return;}function t(){var v=s.value;document.querySelectorAll("[data-fb-show]").forEach(function(e){e.style.display=e.getAttribute("data-fb-show").split(" ").indexOf(v)>-1?"":"none";});}s.addEventListener("change",t);t();})();'
		);
	}
}
