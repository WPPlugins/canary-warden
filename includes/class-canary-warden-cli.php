<?php
/**
 * WP-CLI: `wp canary-warden connect <key>`, `disconnect`, `status`.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Cli {

	/**
	 * Saves a connection key from Canary Warden.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : The connection key.
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function connect( $args ) {
		if ( ! Canary_Warden_Connection::connect( isset( $args[0] ) ? $args[0] : '' ) ) {
			WP_CLI::error( __( 'That is not a valid connection key.', 'canary-warden' ) );
		}

		WP_CLI::success( __( 'Key saved. Click "Check connection" in Canary Warden.', 'canary-warden' ) );
	}

	/**
	 * Removes the connection key.
	 */
	public function disconnect() {
		Canary_Warden_Connection::disconnect();
		WP_CLI::success( __( 'Disconnected.', 'canary-warden' ) );
	}

	/**
	 * Shows the connection.
	 */
	public function status() {
		$connection = Canary_Warden_Connection::get();

		if ( null === $connection ) {
			WP_CLI::log( __( 'Not connected.', 'canary-warden' ) );

			return;
		}

		/* translators: %s: Canary Warden's address. */
		WP_CLI::log( sprintf( __( 'Connected to: %s', 'canary-warden' ), $connection['app'] ) );
		/* translators: %s: the site's ID at Canary Warden. */
		WP_CLI::log( sprintf( __( 'Site: %s', 'canary-warden' ), $connection['site'] ) );
		/* translators: %s: date and time of Canary Warden's last call, or "none yet". */
		WP_CLI::log( sprintf( __( 'Last call: %s', 'canary-warden' ), empty( $connection['last_call_at'] ) ? __( 'none yet', 'canary-warden' ) : gmdate( 'c', (int) $connection['last_call_at'] ) ) );
	}
}
