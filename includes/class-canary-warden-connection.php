<?php
/**
 * The link to a Canary Warden account: the connection key pasted in the
 * settings page (or `wp canary-warden connect <key>`), kept in one option.
 *
 * A key looks like "cw1_" + base64url(JSON {site, secret, app}): the site's
 * ID at Canary Warden, the shared secret that signs every call, and the
 * app's address (where the plugin sends its error and update notices).
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Connection {

	const OPTION = 'canary_warden_connection';

	const KEY_PREFIX = 'cw1_';

	/**
	 * Reads a pasted key.
	 *
	 * @param string $key Connection key.
	 * @return array{site: string, secret: string, app: string}|null
	 */
	public static function parse_key( $key ) {
		$key = trim( (string) $key );

		if ( 0 !== strpos( $key, self::KEY_PREFIX ) ) {
			return null;
		}

		$json = base64_decode( strtr( substr( $key, strlen( self::KEY_PREFIX ) ), '-_', '+/' ), true );
		$data = false !== $json ? json_decode( $json, true ) : null;

		if ( ! is_array( $data ) ) {
			return null;
		}

		foreach ( array( 'site', 'secret', 'app' ) as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) || '' === $data[ $field ] ) {
				return null;
			}
		}

		// Notices go to the app over HTTPS only (plain HTTP for a local copy named in wp-config).
		if ( strlen( $data['secret'] ) < 32 || ! preg_match( defined( 'CANARY_WARDEN_APP_URL' ) ? '#^https?://#' : '#^https://#', $data['app'] ) ) {
			return null;
		}

		return array(
			'site'   => $data['site'],
			'secret' => $data['secret'],
			'app'    => $data['app'],
		);
	}

	/**
	 * Saves a key. Returns false when it isn't a valid key.
	 *
	 * @param string $key Connection key.
	 */
	public static function connect( $key ) {
		$parsed = self::parse_key( $key );

		if ( null === $parsed ) {
			return false;
		}

		$parsed['connected_at'] = time();
		$parsed['last_call_at'] = null;

		// Not autoloaded: only our own requests need it.
		delete_option( self::OPTION );
		add_option( self::OPTION, $parsed, '', false );

		return true;
	}

	/**
	 * Removes the key and everything kept for Canary Warden: the dashboard
	 * box's copy, the counters and the recorded PHP errors.
	 */
	public static function disconnect() {
		delete_option( self::OPTION );
		Canary_Warden_Dashboard::forget();
		Canary_Warden_Stats::clear();
		Canary_Warden_Errors::clear();
	}

	/**
	 * @return array{site: string, secret: string, app: string, connected_at: int, last_call_at: int|null}|null
	 */
	public static function get() {
		$value = get_option( self::OPTION );

		return is_array( $value ) && isset( $value['site'], $value['secret'], $value['app'] ) ? $value : null;
	}

	/**
	 * Sends a short signed notice to Canary Warden without waiting for an
	 * answer: only over HTTPS (plain HTTP only for a local copy named in
	 * wp-config), and through wp_safe_remote_post() so it can't be pointed
	 * at the site's own network.
	 *
	 * @param array  $connection The connection (get()).
	 * @param string $route      The app's route, e.g. /wordpress/errors.
	 * @param int    $now        Unix time.
	 */
	public static function notify( $connection, $route, $now ) {
		$local = defined( 'CANARY_WARDEN_APP_URL' );

		if ( ! $local && 0 !== strpos( $connection['app'], 'https://' ) ) {
			return;
		}

		$body  = (string) wp_json_encode( array( 'site' => $connection['site'] ) );
		$nonce = wp_generate_password( 32, false );
		$args  = array(
			'blocking' => false,
			'timeout'  => 1,
			'headers'  => array(
				'Content-Type'                  => 'application/json',
				Canary_Warden_Signature::HEADER => Canary_Warden_Signature::request_header( $connection['secret'], $now, $nonce, 'POST', $route, $body ),
			),
			'body'     => $body,
		);
		$url   = rtrim( $connection['app'], '/' ) . $route;

		// A local copy talks to a development server on a private address.
		if ( $local ) {
			wp_remote_post( $url, $args );
		} else {
			wp_safe_remote_post( $url, $args );
		}
	}

	/**
	 * Remembers when Canary Warden last called (shown on the settings page).
	 * Written at most once a minute.
	 */
	public static function touch() {
		$connection = self::get();

		if ( null === $connection || ( isset( $connection['last_call_at'] ) && time() - (int) $connection['last_call_at'] < 60 ) ) {
			return;
		}

		$connection['last_call_at'] = time();
		update_option( self::OPTION, $connection, false );
	}
}
