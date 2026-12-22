<?php
/**
 * Signs and checks the messages between Canary Warden and this plugin.
 *
 * Plain PHP with no WordPress functions, so the app's tests can load it and
 * prove both sides sign the same way (tests/Unit/WordPress/SignatureTest.php).
 * Keep it compatible with PHP 7.4: client sites run old versions.
 *
 * Requests: header "X-Canary-Warden-Signature: t={unix},n={nonce},v1={hmac}"
 * with hmac = HMAC-SHA256("{t}\n{nonce}\n{METHOD}\n{route}\n{body}", secret).
 * Responses: the same header with t and v1 only, over "{t}\n{request nonce}\n{body}",
 * so an old answer can't be replayed to a new request.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Signature {

	const HEADER = 'X-Canary-Warden-Signature';

	/** How far the request time may be from ours, in seconds. */
	const TOLERANCE = 300;

	/**
	 * @param string $secret Shared secret.
	 * @param int    $time   Unix time.
	 * @param string $nonce  Random, single use.
	 * @param string $method HTTP method.
	 * @param string $route  REST route, e.g. /canary-warden/v1/status.
	 * @param string $body   Raw request body.
	 */
	public static function request_header( $secret, $time, $nonce, $method, $route, $body ) {
		return 't=' . $time . ',n=' . $nonce . ',v1=' . self::request_hmac( $secret, $time, $nonce, $method, $route, $body );
	}

	public static function request_hmac( $secret, $time, $nonce, $method, $route, $body ) {
		return hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . strtoupper( $method ) . "\n" . $route . "\n" . $body, $secret );
	}

	public static function response_header( $secret, $time, $nonce, $body ) {
		return 't=' . $time . ',v1=' . self::response_hmac( $secret, $time, $nonce, $body );
	}

	public static function response_hmac( $secret, $time, $nonce, $body ) {
		return hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $body, $secret );
	}

	/**
	 * Splits a signature header into its parts.
	 *
	 * @param string $header Header value.
	 * @return array<string, string>
	 */
	public static function parse( $header ) {
		$parts = array();

		foreach ( explode( ',', (string) $header ) as $piece ) {
			$pair = explode( '=', trim( $piece ), 2 );

			if ( 2 === count( $pair ) && '' !== $pair[0] ) {
				$parts[ $pair[0] ] = $pair[1];
			}
		}

		return $parts;
	}

	/**
	 * Whether a request's signature is right and recent. The caller still
	 * has to make sure the nonce wasn't used before.
	 *
	 * @return string|null The nonce when valid, else null.
	 */
	public static function verify_request( $secret, $header, $method, $route, $body, $now ) {
		$parts = self::parse( $header );

		if ( ! isset( $parts['t'], $parts['n'], $parts['v1'] ) || ! ctype_digit( $parts['t'] ) ) {
			return null;
		}

		if ( abs( $now - (int) $parts['t'] ) > self::TOLERANCE || ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $parts['n'] ) ) {
			return null;
		}

		$expected = self::request_hmac( $secret, (int) $parts['t'], $parts['n'], $method, $route, $body );

		return hash_equals( $expected, $parts['v1'] ) ? $parts['n'] : null;
	}
}
