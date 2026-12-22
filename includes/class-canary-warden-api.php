<?php
/**
 * The REST endpoints Canary Warden calls. Every call must be signed with
 * the connection's secret (Canary_Warden_Signature), recent, and not seen
 * before; every answer is signed back so the app knows it came from here.
 *
 * Canary Warden calls them as /?rest_route=/canary-warden/v1/…, which
 * works with and without pretty permalinks.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Api {

	const NAMESPACE_V1 = 'canary-warden/v1';

	/** @var string|null Nonce of the verified request being answered. */
	private static $nonce = null;

	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_signed' ), 10, 4 );
	}

	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/stats',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/forms/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'test_form' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/site/health',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'site_health' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/captcha/health',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'captcha_health' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	/**
	 * Versions, updates waiting, administrators and risky settings
	 * (Canary_Warden_Site_Health).
	 *
	 * @return WP_REST_Response
	 */
	public static function site_health() {
		return new WP_REST_Response( Canary_Warden_Site_Health::check() );
	}

	/**
	 * Every captcha set up on the site and whether it works
	 * (Canary_Warden_Captcha_Health).
	 *
	 * @return WP_REST_Response
	 */
	public static function captcha_health() {
		return new WP_REST_Response( array( 'captchas' => Canary_Warden_Captcha_Health::check() ) );
	}

	/**
	 * Real-traffic counters since an hour (Canary_Warden_Stats).
	 * Body: {"since": unix}. Rows: [hour, form, metric, count].
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function stats( $request ) {
		$body  = json_decode( (string) $request->get_body(), true );
		$since = is_array( $body ) && isset( $body['since'] ) && is_int( $body['since'] ) ? $body['since'] : 0;

		return new WP_REST_Response(
			array(
				'now'  => time(),
				'rows' => Canary_Warden_Stats::since( $since ),
			)
		);
	}

	/**
	 * Runs a test submission of one form (see Canary_Warden_Test_Mode).
	 * Body: {"plugin": "gravityforms", "form": "1"} (plugin keyed like the
	 * app's FormPlugin: gravityforms, cf7, wpforms).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function test_form( $request ) {
		$body   = json_decode( (string) $request->get_body(), true );
		$plugin = is_array( $body ) && isset( $body['plugin'] ) ? (string) $body['plugin'] : '';
		$form   = is_array( $body ) && isset( $body['form'] ) ? (string) $body['form'] : '';

		$adapters = self::form_adapters();

		if ( ! isset( $adapters[ $plugin ] ) ) {
			return new WP_REST_Response( array( 'result' => 'unsupported', 'unsupported' => 'plugin', 'message' => null ) );
		}

		$adapter = $adapters[ $plugin ];

		if ( ! $adapter::is_available() ) {
			return new WP_REST_Response( array( 'result' => 'plugin_inactive', 'message' => null ) );
		}

		if ( ! ctype_digit( $form ) ) {
			return new WP_REST_Response( array( 'result' => 'not_found', 'message' => null ) );
		}

		return new WP_REST_Response( $adapter::test( (int) $form ) );
	}

	/**
	 * The form plugins we can test-submit, keyed like the app's FormPlugin.
	 *
	 * @return array<string, string> Class names.
	 */
	public static function form_adapters() {
		return array(
			'gravityforms' => 'Canary_Warden_Gravity_Forms',
			'cf7'          => 'Canary_Warden_Contact_Form_7',
			'wpforms'      => 'Canary_Warden_WPForms',
		);
	}

	/**
	 * Lets a request through only when Canary Warden signed it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function authorize( $request ) {
		$connection = Canary_Warden_Connection::get();

		if ( null === $connection ) {
			return new WP_Error( 'canary_warden_not_connected', __( 'This site has no Canary Warden connection key.', 'canary-warden' ), array( 'status' => 409 ) );
		}

		// The signature covers the body, not WordPress's options that reshape the answer.
		foreach ( array( '_fields', '_envelope', '_embed', '_jsonp', '_method' ) as $reshaping ) {
			if ( null !== $request->get_param( $reshaping ) || isset( $_GET[ $reshaping ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only refuses the request.
				return new WP_Error( 'canary_warden_bad_request', __( 'This request carries options Canary Warden never sends.', 'canary-warden' ), array( 'status' => 400 ) );
			}
		}

		$nonce = Canary_Warden_Signature::verify_request(
			$connection['secret'],
			(string) $request->get_header( 'x_canary_warden_signature' ),
			$request->get_method(),
			$request->get_route(),
			(string) $request->get_body(),
			time()
		);

		if ( null === $nonce ) {
			return new WP_Error( 'canary_warden_bad_signature', __( 'The request is not signed with this site\'s connection key.', 'canary-warden' ), array( 'status' => 401 ) );
		}

		if ( ! Canary_Warden_Nonces::claim( $nonce, 2 * Canary_Warden_Signature::TOLERANCE ) ) {
			return new WP_Error( 'canary_warden_replayed', __( 'This request was already received.', 'canary-warden' ), array( 'status' => 401 ) );
		}

		self::$nonce = $nonce;
		Canary_Warden_Connection::touch();

		return true;
	}

	/**
	 * Versions and what this site has, so the app can show it and knows the
	 * plugin answers. The body may carry the dashboard box's content
	 * (Canary_Warden_Dashboard).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function status( $request ) {
		$connection = Canary_Warden_Connection::get();
		$body       = json_decode( (string) $request->get_body(), true );

		if ( is_array( $body ) && array_key_exists( 'dashboard', $body ) ) {
			Canary_Warden_Dashboard::store( $body['dashboard'] );
		}

		return new WP_REST_Response(
			array(
				'site'         => null !== $connection ? $connection['site'] : null,
				'plugin'       => CANARY_WARDEN_VERSION,
				'wordpress'    => get_bloginfo( 'version' ),
				'php'          => PHP_VERSION,
				'home_url'     => home_url( '/' ),
				'form_plugins' => (object) self::form_plugins(),
				'mailer'       => Canary_Warden_Mail::replaced_by(),
				'time'         => time(),
			)
		);
	}

	/**
	 * Active form plugins and their versions, keyed like the app's FormPlugin.
	 *
	 * @return array<string, string>
	 */
	private static function form_plugins() {
		$found = array();

		if ( class_exists( 'GFForms' ) && isset( GFForms::$version ) ) {
			$found['gravityforms'] = (string) GFForms::$version;
		}

		if ( defined( 'WPCF7_VERSION' ) ) {
			$found['cf7'] = (string) WPCF7_VERSION;
		}

		if ( defined( 'WPFORMS_VERSION' ) ) {
			$found['wpforms'] = (string) WPFORMS_VERSION;
		}

		if ( defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			$found['elementor'] = (string) ELEMENTOR_PRO_VERSION;
		}

		if ( class_exists( 'Ninja_Forms' ) && defined( 'Ninja_Forms::VERSION' ) ) {
			$found['ninjaforms'] = (string) constant( 'Ninja_Forms::VERSION' );
		}

		return $found;
	}

	/**
	 * Sends our answers ourselves so the signature covers the exact bytes.
	 * Errors (unsigned requests) are left to WordPress.
	 *
	 * @param bool             $served  Whether the response was already sent.
	 * @param WP_HTTP_Response $result  Response.
	 * @param WP_REST_Request  $request Request.
	 * @param WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public static function serve_signed( $served, $result, $request, $server ) {
		if ( $served || null === self::$nonce || 0 !== strpos( $request->get_route(), '/' . self::NAMESPACE_V1 . '/' ) ) {
			return $served;
		}

		$connection = Canary_Warden_Connection::get();

		if ( null === $connection ) {
			return $served;
		}

		$body = wp_json_encode( $server->response_to_data( $result, false ) );
		$body = false !== $body ? $body : '{}';

		header( 'Cache-Control: no-store' );
		header( Canary_Warden_Signature::HEADER . ': ' . Canary_Warden_Signature::response_header( $connection['secret'], time(), self::$nonce, $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON answer to a signed API call.

		return true;
	}
}
