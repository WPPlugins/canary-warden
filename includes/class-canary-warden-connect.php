<?php
/**
 * "Connect to Canary Warden": instead of pasting a key, an administrator
 * approves the site in Canary Warden, which sends them back with a
 * one-time code; the plugin trades the code for the connection key
 * directly with Canary Warden, so the key never passes through the
 * browser's address bar.
 *
 * A random `state`, kept for the administrator who started, makes sure
 * only a connection they started is finished, and only once.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Connect {

	const START = 'canary_warden_start_connect';

	const FINISH = 'canary_warden_finish_connect';

	/** Canary Warden's address when nothing else names it. */
	const DEFAULT_APP_URL = 'https://app.canarywarden.com';

	/** How long a started connection can be finished. */
	const STATE_TTL = 15 * MINUTE_IN_SECONDS;

	public static function boot() {
		add_action( 'admin_post_' . self::START, array( __CLASS__, 'start' ) );
		add_action( 'admin_post_' . self::FINISH, array( __CLASS__, 'finish' ) );
		// Signed out while approving (session expired): sign in, then finish.
		add_action( 'admin_post_nopriv_' . self::FINISH, 'auth_redirect' );
	}

	/**
	 * Where the administrator approves the site: `CANARY_WARDEN_APP_URL` in
	 * wp-config (local development), else Canary Warden's own address.
	 */
	public static function app_url() {
		if ( defined( 'CANARY_WARDEN_APP_URL' ) ) {
			return untrailingslashit( (string) CANARY_WARDEN_APP_URL );
		}

		return self::DEFAULT_APP_URL;
	}

	/**
	 * Where this server trades the code: the same, unless the server reaches
	 * Canary Warden at another address (`CANARY_WARDEN_APP_SERVER_URL`, for
	 * local development).
	 */
	public static function server_url() {
		return defined( 'CANARY_WARDEN_APP_SERVER_URL' ) ? untrailingslashit( (string) CANARY_WARDEN_APP_SERVER_URL ) : self::app_url();
	}

	/**
	 * The button: off to Canary Warden to approve the site.
	 */
	public static function start() {
		self::guard();
		check_admin_referer( self::START );

		$state = wp_generate_password( 40, false, false );
		set_transient( self::state_key(), $state, self::STATE_TTL );

		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url() ),
				'return' => rawurlencode( admin_url( 'admin-post.php?action=' . self::FINISH ) ),
				'state'  => $state,
			),
			self::app_url() . '/wordpress/connect'
		);

		// Canary Warden is another site: allow its host (only) for this redirect.
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * @param string[] $hosts Hosts wp_safe_redirect() may send to.
	 * @return string[]
	 */
	public static function allow_app_host( $hosts ) {
		$host = wp_parse_url( self::app_url(), PHP_URL_HOST );

		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}

		return $hosts;
	}

	/**
	 * Back from Canary Warden with a code (or canceled).
	 */
	public static function finish() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state below is this flow's nonce.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		$expected = get_transient( self::state_key() );

		// A wrong state (an old or someone else's link) leaves the connection in progress alone.
		if ( ! is_string( $expected ) || '' === $state || ! hash_equals( $expected, $state ) ) {
			self::back( 'connect_expired' );
		}

		delete_transient( self::state_key() );

		// Used once, atomically: two copies of the same return can't both finish.
		if ( ! Canary_Warden_Nonces::claim( 'connect|' . $state, self::STATE_TTL ) ) {
			self::back( 'connect_expired' );
		}

		if ( '' !== $error ) {
			self::back( 'connect_canceled' );
		}

		$key = '' !== $code ? self::trade( $code ) : null;

		self::back( null !== $key && Canary_Warden_Connection::connect( $key ) ? 'linked' : 'connect_failed' );
	}

	/**
	 * The code for the key, server to server.
	 *
	 * @param string $code One-time code from Canary Warden.
	 * @return string|null
	 */
	private static function trade( $code ) {
		$response = wp_remote_post(
			self::server_url() . '/wordpress/connect/token',
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => array(
					'code' => $code,
					'site' => home_url(),
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) && isset( $body['key'] ) && is_string( $body['key'] ) ? $body['key'] : null;
	}

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'canary-warden' ), 403 );
		}
	}

	private static function state_key() {
		return 'canary_warden_connect_' . get_current_user_id();
	}

	/**
	 * @param string $notice What the settings page says.
	 */
	private static function back( $notice ) {
		wp_safe_redirect( add_query_arg( 'canary_warden', $notice, admin_url( 'options-general.php?page=' . Canary_Warden_Admin::PAGE ) ) );
		exit;
	}
}
