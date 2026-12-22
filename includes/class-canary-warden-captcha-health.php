<?php
/**
 * Is the site's captcha set up so that it really protects its forms, and
 * so that it doesn't refuse real visitors? Checked without a visitor and
 * without paid calls:
 *
 * - Classic keys: the provider's siteverify with a made-up token. Free.
 *   Cloudflare Turnstile answers "invalid-input-secret" for a broken
 *   secret and "invalid-input-response" for a working one. Google
 *   (reCAPTCHA) and hCaptcha now check the token first and answer
 *   "invalid-input-response" whatever the secret: "untestable" (a secret
 *   they do reject still shows; real-visitor counters catch the rest).
 * - reCAPTCHA Enterprise (Gravity Forms' add-on, connected through Google
 *   Cloud): the add-on's own connection (its token refreshes), then the
 *   key itself from the reCAPTCHA Enterprise API (keys.get, not an
 *   assessment, so not billed): it exists, our token may read it, and
 *   which domains it allows.
 * - The providers' public test keys pass every visitor, bots included:
 *   reported as "test_keys" without asking anyone.
 *
 * Read from Gravity Forms (reCAPTCHA add-on and captcha field), Contact
 * Form 7 (reCAPTCHA v3 and Turnstile integrations, every form), WPForms
 * (one provider for the site, forms that turn it on), and the login
 * captcha plugins: Wordfence Login Security, Simple Cloudflare Turnstile,
 * hCaptcha for WP, Advanced Google reCAPTCHA and Login No Captcha
 * reCAPTCHA. Those protect WordPress's own forms and WooCommerce's, keyed
 * like `wp:login` or `woocommerce:checkout`.
 *
 * Gravity Forms lets submissions through without a captcha check when the
 * captcha can't be verified (not connected, quota reached, API error), so
 * "not connected" means forms are unprotected, not blocked.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Captcha_Health {

	const SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- server-side key check (wp_remote_post), nothing is loaded in the browser.

	/** Siteverify per provider. */
	const VERIFY_URLS = array(
		'recaptcha' => self::SITEVERIFY_URL,
		'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- server-side key check, nothing is loaded in the browser.
		'hcaptcha'  => 'https://api.hcaptcha.com/siteverify',
	);

	const ENTERPRISE_URL = 'https://recaptchaenterprise.googleapis.com/v1/';

	/** Not a real token: only the secret's verdict matters. */
	const DUMMY_TOKEN = 'canary-warden-health-check';

	/**
	 * Gravity Forms' entry meta values for a submission whose captcha was
	 * skipped because it couldn't be checked (not "disabled" for the form
	 * or "v2", which are choices).
	 */
	const UNPROTECTED_SCORES = array(
		'disconnected',
		'disabled (quota limit)',
		'disabled (token refresh in progress)',
		'disabled (token refresh failed)',
		'disconnected (reauthentication required)',
		'validation_bypassed',
	);

	/**
	 * Every captcha set up on the site, each with its verdict.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function check() {
		return array_values(
			array_filter(
				array_merge(
					self::gravity_forms(),
					self::contact_form_7(),
					self::wpforms(),
					self::wordfence_login(),
					self::simple_turnstile(),
					self::hcaptcha_wp(),
					self::advanced_google_recaptcha(),
					self::login_nocaptcha()
				)
			)
		);
	}

	/**
	 * Gravity Forms: the reCAPTCHA add-on (v3 or Enterprise) and the core
	 * captcha field (v2).
	 *
	 * @return array<int, array<string, mixed>|null>
	 */
	private static function gravity_forms() {
		if ( ! Canary_Warden_Gravity_Forms::is_available() ) {
			return array();
		}

		$found = array();
		$addon = function_exists( 'gf_recaptcha' ) ? gf_recaptcha() : null;

		// Older versions of the add-on had no connection types: classic v3 only.
		$connection = null !== $addon && method_exists( $addon, 'get_connection_type' ) ? $addon->get_connection_type() : 'classic';

		if ( null !== $addon && 'v2' !== $connection ) {
			$found[] = 'enterprise' === $connection ? self::enterprise( $addon ) : self::classic_v3( $addon );
		}

		$found[] = self::core_v2();

		return $found;
	}

	/**
	 * Contact Form 7's integrations: reCAPTCHA (v3) and Turnstile each
	 * protect every form once their keys are saved.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function contact_form_7() {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			return array();
		}

		$services = array(
			'cf7_recaptcha' => array( 'WPCF7_RECAPTCHA', 'recaptcha_v3', 'recaptcha' ),
			'cf7_turnstile' => array( 'WPCF7_Turnstile', 'turnstile', 'turnstile' ),
		);
		$found    = array();
		$forms    = null;

		foreach ( $services as $source => $service ) {
			list( $class, $kind, $provider ) = $service;

			if ( ! class_exists( $class ) ) {
				continue;
			}

			$instance = $class::get_instance();
			$site_key = (string) $instance->get_sitekey();

			if ( '' === $site_key ) {
				continue;
			}

			if ( null === $forms ) {
				$forms = array();

				foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => 200 ) ) as $form ) {
					$forms[] = 'cf7:' . absint( $form->id() );
				}
			}

			$found[] = self::verified( self::row( $source, $kind, $site_key, $forms ), $provider, (string) $instance->get_secret( $site_key ) );
		}

		return $found;
	}

	/**
	 * WPForms: one captcha provider for the site, used by the forms that
	 * turn it on.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function wpforms() {
		if ( ! function_exists( 'wpforms_get_captcha_settings' ) || ! function_exists( 'wpforms' ) ) {
			return array();
		}

		$settings = wpforms_get_captcha_settings();
		$provider = isset( $settings['provider'] ) ? $settings['provider'] : 'none';
		$site_key = isset( $settings['site_key'] ) ? (string) $settings['site_key'] : '';
		$secret   = isset( $settings['secret_key'] ) ? (string) $settings['secret_key'] : '';

		if ( ! in_array( $provider, array( 'recaptcha', 'hcaptcha', 'turnstile' ), true ) || ( '' === $site_key && '' === $secret ) ) {
			return array();
		}

		$kind = $provider;

		if ( 'recaptcha' === $provider ) {
			$kind = isset( $settings['recaptcha_type'] ) && 'v3' === $settings['recaptcha_type'] ? 'recaptcha_v3' : 'recaptcha_v2';
		}

		$forms = array();
		$posts = wpforms()->obj( 'form' )->get( '', array( 'posts_per_page' => 200 ) );

		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			$data = wpforms_decode( $post->post_content );

			if ( is_array( $data ) && isset( $data['settings']['recaptcha'] ) && '1' === (string) $data['settings']['recaptcha'] ) {
				$forms[] = 'wpforms:' . absint( $post->ID );
			}
		}

		return array( self::verified( self::row( 'wpforms', $kind, $site_key, $forms ), $provider, $secret ) );
	}

	/**
	 * Wordfence Login Security: reCAPTCHA v3 on login and registration.
	 * Its test mode only logs scores, it never blocks anyone.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function wordfence_login() {
		if ( ! class_exists( '\WordfenceLS\Controller_Settings' ) ) {
			return array();
		}

		$settings = \WordfenceLS\Controller_Settings::shared();

		if ( ! $settings->get_bool( 'enable-auth-captcha' ) ) {
			return array();
		}

		$health = self::verified(
			self::row( 'wordfence_login', 'recaptcha_v3', (string) $settings->get( 'recaptcha-site-key' ), array( 'wp:login', 'wp:register' ) ),
			'recaptcha',
			(string) $settings->get( 'recaptcha-secret' )
		);

		if ( $settings->get_bool( 'recaptcha-test-mode' ) && in_array( $health['result'], array( 'ok', 'untestable' ), true ) ) {
			$health['result'] = 'test_mode';
		}

		return array( $health );
	}

	/**
	 * Simple CAPTCHA with Cloudflare Turnstile: one key pair, switched on per
	 * WordPress and WooCommerce form.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function simple_turnstile() {
		if ( ! function_exists( 'cfturnstile_api_url' ) ) {
			return array();
		}

		$forms = self::switched_on(
			array(
				'cfturnstile_login'         => 'wp:login',
				'cfturnstile_register'      => 'wp:register',
				'cfturnstile_reset'         => 'wp:lost_pass',
				'cfturnstile_comment'       => 'wp:comment',
				'cfturnstile_woo_login'     => 'woocommerce:login',
				'cfturnstile_woo_register'  => 'woocommerce:register',
				'cfturnstile_woo_reset'     => 'woocommerce:lost_pass',
				'cfturnstile_woo_checkout'  => 'woocommerce:checkout',
			),
			function ( $option ) {
				return (bool) get_option( $option );
			}
		);

		return self::keys_row( 'simple_turnstile', 'turnstile', 'turnstile', (string) get_option( 'cfturnstile_key', '' ), (string) get_option( 'cfturnstile_secret', '' ), $forms );
	}

	/**
	 * hCaptcha for WP: one key pair (or its test mode's keys), forms picked
	 * per integration.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function hcaptcha_wp() {
		if ( ! function_exists( 'hcaptcha' ) ) {
			return array();
		}

		$settings = hcaptcha()->settings();
		$forms    = array();

		foreach ( array( 'wp_status' => 'wp', 'woo_status' => 'woocommerce' ) as $setting => $prefix ) {
			$value = $settings->get( $setting );

			foreach ( is_array( $value ) ? $value : array() as $form ) {
				if ( is_string( $form ) && 1 === preg_match( '/^[a-z_]{1,40}$/', $form ) ) {
					$forms[] = $prefix . ':' . $form;
				}
			}
		}

		return self::keys_row( 'hcaptcha_wp', 'hcaptcha', 'hcaptcha', (string) $settings->get_site_key(), (string) $settings->get_secret_key(), $forms );
	}

	/**
	 * Advanced Google reCAPTCHA (WP Captcha): reCAPTCHA v2 or v3 (or its own
	 * built-in captcha, which has no keys), forms switched on one by one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function advanced_google_recaptcha() {
		if ( ! defined( 'WPCAPTCHA_OPTIONS_KEY' ) ) {
			return array();
		}

		// Its own reader fills in the defaults (the form switches start on).
		$options = class_exists( 'WPCaptcha_Setup' ) && method_exists( 'WPCaptcha_Setup', 'get_options' ) ? WPCaptcha_Setup::get_options() : get_option( WPCAPTCHA_OPTIONS_KEY );
		$options = is_array( $options ) ? $options : array();
		$type    = isset( $options['captcha'] ) ? $options['captcha'] : 'disabled';

		if ( ! in_array( $type, array( 'recaptchav2', 'recaptchav3' ), true ) ) {
			return array();
		}

		$forms = self::switched_on(
			array(
				'captcha_show_login'             => 'wp:login',
				'captcha_show_wp_registration'   => 'wp:register',
				'captcha_show_wp_lost_password'  => 'wp:lost_pass',
				'captcha_show_wp_comment'        => 'wp:comment',
				'captcha_show_woo_registration'  => 'woocommerce:register',
				'captcha_show_woo_checkout'      => 'woocommerce:checkout',
			),
			function ( $option ) use ( $options ) {
				return ! empty( $options[ $option ] );
			}
		);

		return self::keys_row(
			'advanced_google_recaptcha',
			'recaptchav3' === $type ? 'recaptcha_v3' : 'recaptcha_v2',
			'recaptcha',
			isset( $options['captcha_site_key'] ) ? (string) $options['captcha_site_key'] : '',
			isset( $options['captcha_secret_key'] ) ? (string) $options['captcha_secret_key'] : '',
			$forms
		);
	}

	/**
	 * Login No Captcha reCAPTCHA: reCAPTCHA v2 on login, registration and
	 * lost password.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function login_nocaptcha() {
		if ( ! class_exists( 'LoginNocaptcha' ) ) {
			return array();
		}

		return self::keys_row( 'login_nocaptcha', 'recaptcha_v2', 'recaptcha', (string) get_option( 'login_nocaptcha_key', '' ), (string) get_option( 'login_nocaptcha_secret', '' ), array( 'wp:login', 'wp:register', 'wp:lost_pass' ) );
	}

	/**
	 * One checked row, or none when no key is set at all.
	 *
	 * @param string             $source   Where the captcha is set up.
	 * @param string             $kind     Like the app's CaptchaKind.
	 * @param string             $provider recaptcha / turnstile / hcaptcha.
	 * @param string             $site_key Public site key.
	 * @param string             $secret   Secret key.
	 * @param array<int, string> $forms    Keys of the forms it protects.
	 * @return array<int, array<string, mixed>>
	 */
	private static function keys_row( $source, $kind, $provider, $site_key, $secret, $forms ) {
		if ( '' === $site_key && '' === $secret ) {
			return array();
		}

		return array( self::verified( self::row( $source, $kind, $site_key, $forms ), $provider, $secret ) );
	}

	/**
	 * The form keys whose switch is on.
	 *
	 * @param array<string, string> $switches Setting => form key.
	 * @param callable              $is_on    Reads one setting.
	 * @return array<int, string>
	 */
	private static function switched_on( $switches, $is_on ) {
		$forms = array();

		foreach ( $switches as $setting => $form ) {
			if ( $is_on( $setting ) ) {
				$forms[] = $form;
			}
		}

		return $forms;
	}

	/**
	 * A row with the secret's verdict (test keys and missing keys known
	 * without asking).
	 *
	 * @param array<string, mixed> $health   Row.
	 * @param string               $provider recaptcha / turnstile / hcaptcha.
	 * @param string               $secret   Secret key.
	 * @return array<string, mixed>
	 */
	private static function verified( $health, $provider, $secret ) {
		$site_key = (string) $health['site_key'];

		if ( '' === $site_key || '' === $secret ) {
			return array_merge( $health, array( 'result' => 'not_configured' ) );
		}

		if ( self::is_test_key( $provider, $site_key, $secret ) ) {
			return array_merge( $health, array( 'result' => 'test_keys' ) );
		}

		return array_merge( $health, self::siteverify( $secret, $provider, $site_key ) );
	}

	/**
	 * The providers' published test keys, which pass every visitor.
	 *
	 * @param string $provider recaptcha / turnstile / hcaptcha.
	 * @param string $site_key Public site key.
	 * @param string $secret   Secret key.
	 * @return bool
	 */
	private static function is_test_key( $provider, $site_key, $secret ) {
		switch ( $provider ) {
			case 'recaptcha':
				return '6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI' === $site_key || '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe' === $secret;
			case 'turnstile':
				return 1 === preg_match( '/^[123]x0+[A-F]{2}$/', $site_key ) || 1 === preg_match( '/^[123]x0+[A-F]{2}$/', $secret );
			case 'hcaptcha':
				return 1 === preg_match( '/^[123]0000000-ffff-ffff-ffff-[0-9]{12}$/', $site_key ) || '0x0000000000000000000000000000000000000000' === $secret;
		}

		return false;
	}

	/**
	 * Whether a submission's captcha was skipped because it couldn't be
	 * checked (counted as `captcha_bypassed`).
	 *
	 * @param array $entry Gravity Forms entry.
	 * @return bool
	 */
	public static function was_bypassed( $entry ) {
		$score = rgar( $entry, 'gravityformsrecaptcha_score' );

		return is_string( $score ) && in_array( $score, self::UNPROTECTED_SCORES, true );
	}

	/**
	 * Gravity Forms reCAPTCHA add-on, classic v3 keys.
	 *
	 * @param object $addon GF_RECAPTCHA.
	 * @return array<string, mixed>|null
	 */
	private static function classic_v3( $addon ) {
		$keys     = $addon->get_plugin_settings_instance();
		$site_key = (string) $keys->get_recaptcha_key( 'site_key_v3' );
		$secret   = (string) $keys->get_recaptcha_key( 'secret_key_v3' );

		if ( '' === $site_key && '' === $secret ) {
			return null;
		}

		$health = self::row( 'gravityforms_recaptcha', 'recaptcha_v3', $site_key, self::forms_for_addon( $addon ) );

		if ( '' === $site_key || '' === $secret ) {
			return array_merge( $health, array( 'result' => 'not_configured' ) );
		}

		$health = self::verified( $health, 'recaptcha', $secret );

		// The add-on checks the keys when they're saved; until it accepts
		// them it skips the captcha on every submission.
		if ( in_array( $health['result'], array( 'ok', 'untestable' ), true ) && '1' !== (string) $addon->get_plugin_setting( 'recaptcha_keys_status_v3' ) ) {
			$health['result'] = 'not_connected';
			$health['reason'] = 'keys_invalid';
		}

		return $health;
	}

	/**
	 * Gravity Forms reCAPTCHA add-on connected to reCAPTCHA Enterprise.
	 *
	 * @param object $addon GF_RECAPTCHA.
	 * @return array<string, mixed>
	 */
	private static function enterprise( $addon ) {
		$keys     = $addon->get_plugin_settings_instance();
		$site_key = (string) $keys->get_recaptcha_key( 'site_key_v3_enterprise' );
		$type     = strtolower( (string) $keys->get_recaptcha_key( 'site_key_type_v3_enterprise' ) );
		$project  = (string) $keys->get_recaptcha_key( 'project_number' );
		$forms    = 'checkbox' === $type ? self::forms_with_captcha_field() : self::forms_for_addon( $addon );
		$health   = self::row( 'gravityforms_recaptcha', 'recaptcha_enterprise', $site_key, $forms );

		$health['key_type'] = in_array( $type, array( 'score', 'checkbox', 'invisible' ), true ) ? $type : null;

		if ( '' === $site_key || '' === $project ) {
			return array_merge( $health, array( 'result' => 'not_configured' ) );
		}

		// Refreshes the add-on's Google token when it's due, as a real
		// submission would (the add-on saves the new token in its own settings).
		if ( ! $addon->initialize_api( true ) ) {
			return array_merge( $health, array( 'result' => 'not_connected', 'reason' => self::init_status( $addon ) ) );
		}

		$token    = (string) rgar( $addon->get_plugin_settings(), 'access_token' );
		$response = wp_remote_get(
			self::ENTERPRISE_URL . 'projects/' . rawurlencode( $project ) . '/keys/' . rawurlencode( $site_key ),
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array_merge( $health, array( 'result' => 'unverified', 'message' => Canary_Warden_Errors::clean_message( $response->get_error_message() ) ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		if ( 200 === $status ) {
			$web = isset( $body['webSettings'] ) && is_array( $body['webSettings'] ) ? $body['webSettings'] : null;

			if ( null === $web ) {
				// An Android/iOS key can't work on a website.
				return array_merge( $health, array( 'result' => 'key_not_web' ) );
			}

			return array_merge(
				$health,
				array(
					'result'            => 'ok',
					'allow_all_domains' => ! empty( $web['allowAllDomains'] ),
					'allowed_domains'   => array_values( array_filter( isset( $web['allowedDomains'] ) && is_array( $web['allowedDomains'] ) ? $web['allowedDomains'] : array(), 'is_string' ) ),
				)
			);
		}

		$message = isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ? Canary_Warden_Errors::clean_message( $body['error']['message'] ) : null;

		if ( 404 === $status ) {
			return array_merge( $health, array( 'result' => 'key_not_found', 'message' => $message ) );
		}

		if ( 401 === $status || 403 === $status ) {
			return array_merge( $health, array( 'result' => 'permission_denied', 'message' => $message ) );
		}

		return array_merge( $health, array( 'result' => 'unverified', 'message' => null !== $message ? $message : 'HTTP ' . $status ) );
	}

	/**
	 * Gravity Forms' own captcha field (reCAPTCHA v2 checkbox or invisible).
	 *
	 * @return array<string, mixed>|null
	 */
	private static function core_v2() {
		$forms = self::forms_with_captcha_field();

		if ( array() === $forms ) {
			return null;
		}

		$site_key = (string) get_option( 'rg_gforms_captcha_public_key', '' );
		$secret   = (string) get_option( 'rg_gforms_captcha_private_key', '' );
		$health   = self::row( 'gravityforms_captcha_field', 'recaptcha_v2', $site_key, $forms );

		// Enterprise checkbox keys replace the field's own keys.
		// Older versions of the add-on have no Enterprise checkbox keys.
		$addon = function_exists( 'gf_recaptcha' ) ? gf_recaptcha() : null;

		if ( null !== $addon && method_exists( $addon, 'has_enterprise_checkbox_key' ) && $addon->has_enterprise_checkbox_key() ) {
			return null;
		}

		return self::verified( $health, 'recaptcha', $secret );
	}

	/**
	 * The secret's verdict from the provider's siteverify with a made-up
	 * token.
	 *
	 * @param string $secret   Secret key.
	 * @param string $provider recaptcha / turnstile / hcaptcha.
	 * @param string $site_key Public site key (hCaptcha checks they belong together).
	 * @return array{result: string, message: string|null}
	 */
	private static function siteverify( $secret, $provider = 'recaptcha', $site_key = '' ) {
		$body = array(
			'secret'   => $secret,
			'response' => self::DUMMY_TOKEN,
		);

		if ( 'hcaptcha' === $provider && '' !== $site_key ) {
			$body['sitekey'] = $site_key;
		}

		$response = wp_remote_post(
			self::VERIFY_URLS[ $provider ],
			array(
				'timeout' => 10,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'result' => 'unverified', 'message' => Canary_Warden_Errors::clean_message( $response->get_error_message() ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 429 === $status ) {
			return array( 'result' => 'quota_exceeded', 'message' => null );
		}

		$body  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$codes = is_array( $body ) && isset( $body['error-codes'] ) && is_array( $body['error-codes'] ) ? $body['error-codes'] : array();

		if ( in_array( 'invalid-input-secret', $codes, true ) || in_array( 'missing-input-secret', $codes, true ) ) {
			return array( 'result' => 'secret_rejected', 'message' => null );
		}

		if ( in_array( 'sitekey-secret-mismatch', $codes, true ) ) {
			return array( 'result' => 'key_mismatch', 'message' => null );
		}

		if ( array() !== array_intersect( array( 'invalid-input-response', 'missing-input-response', 'timeout-or-duplicate', 'invalid-or-already-seen-response' ), $codes ) ) {
			return array( 'result' => 'turnstile' === $provider ? 'ok' : 'untestable', 'message' => null );
		}

		// Our made-up token passed: keys that accept anything.
		if ( is_array( $body ) && ! empty( $body['success'] ) ) {
			return array( 'result' => 'test_keys', 'message' => null );
		}

		return array( 'result' => 'unverified', 'message' => 200 === $status ? implode( ', ', array_filter( $codes, 'is_string' ) ) : 'HTTP ' . $status );
	}

	/**
	 * @param string             $source   Where the captcha is set up.
	 * @param string             $kind     Like the app's CaptchaKind.
	 * @param string             $site_key Public site key.
	 * @param array<int, string> $forms    Keys of the forms it protects.
	 * @return array<string, mixed>
	 */
	private static function row( $source, $kind, $site_key, $forms ) {
		return array(
			'source'            => $source,
			'kind'              => $kind,
			'site_key'          => '' !== $site_key ? $site_key : null,
			'key_type'          => null,
			'forms'             => $forms,
			'result'            => 'unverified',
			'reason'            => null,
			'message'           => null,
			'allow_all_domains' => null,
			'allowed_domains'   => null,
		);
	}

	/**
	 * Why the add-on's Enterprise connection doesn't work, in its own words
	 * (the value it would store as a submission's score).
	 *
	 * @param object $addon GF_RECAPTCHA.
	 * @return string
	 */
	private static function init_status( $addon ) {
		try {
			$property = new ReflectionProperty( $addon, 'init_error_status' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true ); // Needed before PHP 8.1 only (deprecated in 8.5).
			}
			$status = $property->getValue( $addon );
		} catch ( ReflectionException $e ) {
			$status = null;
		}

		$reasons = array(
			'disconnected'                             => 'disconnected',
			'disabled (token refresh in progress)'     => 'token_refresh_in_progress',
			'disabled (token refresh failed)'          => 'token_refresh_failed',
			'disconnected (reauthentication required)' => 'reauth_required',
		);

		return is_string( $status ) && isset( $reasons[ $status ] ) ? $reasons[ $status ] : 'disconnected';
	}

	/**
	 * Active forms the add-on's v3/Enterprise score check covers (on
	 * unless a form turned it off, falling back to the global setting).
	 *
	 * @param object $addon GF_RECAPTCHA.
	 * @return array<int, string>
	 */
	private static function forms_for_addon( $addon ) {
		$global = '0' !== (string) $addon->get_plugin_setting( 'global' );
		$keys   = array();

		foreach ( GFAPI::get_forms( true, false ) as $form ) {
			$settings = rgar( $form, 'gravityformsrecaptcha' );
			$settings = is_array( $settings ) ? $settings : array();

			if ( array_key_exists( 'enable-recaptchav3', $settings ) ) {
				$on = '1' === (string) $settings['enable-recaptchav3'];
			} elseif ( array_key_exists( 'disable-recaptchav3', $settings ) ) {
				$on = '1' !== (string) $settings['disable-recaptchav3'];
			} else {
				$on = $global;
			}

			if ( $on ) {
				$keys[] = 'gravityforms:' . absint( $form['id'] );
			}
		}

		return $keys;
	}

	/**
	 * Active forms with a reCAPTCHA captcha field.
	 *
	 * @return array<int, string>
	 */
	private static function forms_with_captcha_field() {
		$keys = array();

		foreach ( GFAPI::get_forms( true, false ) as $form ) {
			foreach ( (array) rgar( $form, 'fields' ) as $field ) {
				$type = is_object( $field ) ? $field->type : rgar( (array) $field, 'type' );
				$kind = is_object( $field ) ? (string) $field->captchaType : (string) rgar( (array) $field, 'captchaType' );

				if ( 'captcha' === $type && in_array( $kind, array( '', 'recaptcha' ), true ) ) {
					$keys[] = 'gravityforms:' . absint( $form['id'] );
					break;
				}
			}
		}

		return $keys;
	}
}
