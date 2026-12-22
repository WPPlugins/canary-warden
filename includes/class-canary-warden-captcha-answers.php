<?php
/**
 * What the captcha services answer when the site checks a real visitor's
 * captcha. Form and login plugins (Gravity Forms, Contact Form 7, WPForms,
 * Wordfence, hCaptcha, Simple Cloudflare Turnstile…) send each visitor's
 * token to the service with WordPress's own HTTP functions; this listens to
 * those answers (`http_api_debug`) and counts them per form:
 *
 *   captcha_ok          the service accepted the token
 *   captcha_token_bad   the token was refused (expired, reused, made up: visitors and bots)
 *   captcha_config_bad  the site's own setup was refused (wrong secret key, key pair
 *                       mismatch, Enterprise project or API key refused)
 *   captcha_unreachable the service couldn't be asked or failed (some plugins then let
 *                       every submission through)
 *   captcha_score_0…4   reCAPTCHA v3 / Enterprise scores in fifths (0–0.2 … 0.8–1)
 *
 * Only counters are kept: never the token, the secret, the visitor or the
 * answer itself. Our own key checks (a made-up token) and test submissions
 * are left out.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Captcha_Answers {

	/** Error codes that blame the site's setup, not the visitor. */
	const CONFIG_ERRORS = array(
		'missing-input-secret',
		'invalid-input-secret',
		'sitekey-secret-mismatch',
		'invalid-sitekey',
		'not-using-dummy-passcode',
		'not-using-dummy-secret',
	);

	public static function boot() {
		add_action( 'http_api_debug', array( self::class, 'record' ), 10, 5 );
	}

	/**
	 * @param array|WP_Error $response Response or error.
	 * @param string         $context  'response'.
	 * @param string         $transport Transport class.
	 * @param array          $args     Request arguments.
	 * @param string         $url      Request URL.
	 */
	public static function record( $response, $context, $transport, $args, $url ) {
		if ( 'response' !== $context || ! is_string( $url ) ) {
			return;
		}

		$service = self::service( $url );

		// Not connected: nothing is read or kept.
		if ( null === $service || null === Canary_Warden_Connection::get() || ! self::has_visitor_token( $service, is_array( $args ) ? $args : array(), $url ) ) {
			return;
		}

		$form = self::current_form();

		foreach ( self::outcome( $service, $response ) as $metric ) {
			Canary_Warden_Stats::count( $form, $metric );
		}
	}

	/**
	 * siteverify (reCAPTCHA, hCaptcha, Turnstile) or enterprise, null for
	 * any other request.
	 *
	 * @param string $url Request URL.
	 * @return string|null
	 */
	public static function service( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( in_array( $host, array( 'www.google.com', 'google.com', 'www.recaptcha.net', 'recaptcha.net' ), true ) && '/recaptcha/api/siteverify' === $path ) {
			return 'siteverify';
		}

		if ( in_array( $host, array( 'api.hcaptcha.com', 'hcaptcha.com' ), true ) && '/siteverify' === $path ) {
			return 'siteverify';
		}

		if ( 'challenges.cloudflare.com' === $host && '/turnstile/v0/siteverify' === $path ) { // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- recognizes the site's own server-side Turnstile check (http_api_debug); nothing is loaded.
			return 'siteverify';
		}

		if ( 'recaptchaenterprise.googleapis.com' === $host && preg_match( '#/assessments$#', $path ) ) {
			return 'enterprise';
		}

		return null;
	}

	/**
	 * Whether the request carries a visitor's token (not an empty status
	 * call from a settings page, not our own made-up token).
	 *
	 * @param string $service siteverify / enterprise.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL (some plugins put the token in the query).
	 * @return bool
	 */
	private static function has_visitor_token( $service, array $args, $url ) {
		$body = $args['body'] ?? '';

		if ( 'enterprise' === $service ) {
			$data  = is_string( $body ) ? json_decode( $body, true ) : $body;
			$token = is_array( $data ) ? ( $data['event']['token'] ?? '' ) : '';
		} else {
			if ( is_string( $body ) ) {
				parse_str( $body, $body );
			}

			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$token = is_array( $body ) && isset( $body['response'] ) ? $body['response'] : ( $query['response'] ?? '' );
		}

		return is_string( $token ) && '' !== $token && Canary_Warden_Captcha_Health::DUMMY_TOKEN !== $token;
	}

	/**
	 * The counters an answer adds.
	 *
	 * @param string         $service  siteverify / enterprise.
	 * @param array|WP_Error $response The answer.
	 * @return string[]
	 */
	public static function outcome( $service, $response ) {
		if ( is_wp_error( $response ) ) {
			return array( 'captcha_unreachable' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 429 === $status || $status >= 500 || 0 === $status ) {
			return array( 'captcha_unreachable' );
		}

		if ( 'enterprise' === $service ) {
			// 400/401/403/404: the API key, project or site key is refused.
			if ( $status >= 400 ) {
				return array( 'captcha_config_bad' );
			}

			if ( ! is_array( $data ) || ! isset( $data['tokenProperties'] ) ) {
				return array( 'captcha_unreachable' );
			}

			if ( empty( $data['tokenProperties']['valid'] ) ) {
				return array( 'captcha_token_bad' );
			}

			return array_merge( array( 'captcha_ok' ), self::score( $data['riskAnalysis']['score'] ?? null ) );
		}

		if ( ! is_array( $data ) || ! array_key_exists( 'success', $data ) ) {
			return array( $status >= 400 ? 'captcha_config_bad' : 'captcha_unreachable' );
		}

		if ( true === $data['success'] ) {
			return array_merge( array( 'captcha_ok' ), self::score( $data['score'] ?? null ) );
		}

		$codes = array_map( 'strval', (array) ( $data['error-codes'] ?? array() ) );

		return array( array() !== array_intersect( $codes, self::CONFIG_ERRORS ) ? 'captcha_config_bad' : 'captcha_token_bad' );
	}

	/**
	 * @param mixed $score 0–1, or null when the captcha gives none.
	 * @return string[]
	 */
	private static function score( $score ) {
		if ( ! is_numeric( $score ) ) {
			return array();
		}

		return array( 'captcha_score_' . min( 4, max( 0, (int) floor( (float) $score * 5 ) ) ) );
	}

	/**
	 * The form being sent, keyed like the app's forms and the captcha
	 * health rows; '' when it can't be told.
	 *
	 * @return string
	 */
	public static function current_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- only reads which form is being sent, to file a counter; the form plugin checks the request.
		if ( isset( $_POST['gform_submit'] ) ) {
			return 'gravityforms:' . absint( wp_unslash( $_POST['gform_submit'] ) );
		}

		if ( class_exists( 'WPCF7_Submission' ) ) {
			$submission = WPCF7_Submission::get_instance();

			if ( $submission && $submission->get_contact_form() ) {
				return 'cf7:' . absint( $submission->get_contact_form()->id() );
			}
		}

		if ( isset( $_POST['wpforms']['id'] ) ) {
			return 'wpforms:' . absint( wp_unslash( $_POST['wpforms']['id'] ) );
		}

		if ( isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return 'woocommerce:checkout';
		}

		if ( isset( $_POST['woocommerce-login-nonce'] ) ) {
			return 'woocommerce:login';
		}

		if ( isset( $_POST['woocommerce-register-nonce'] ) ) {
			return 'woocommerce:register';
		}

		if ( isset( $_POST['woocommerce-lost-password-nonce'] ) ) {
			return 'woocommerce:lost_pass';
		}

		$script = basename( (string) ( $GLOBALS['pagenow'] ?? '' ) );

		if ( 'wp-login.php' === $script ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';

			return 'register' === $action ? 'wp:register' : ( in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) ? 'wp:lost_pass' : 'wp:login' );
		}

		if ( 'wp-comments-post.php' === $script ) {
			return 'wp:comment';
		}
		// phpcs:enable

		return '';
	}
}
