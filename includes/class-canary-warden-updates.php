<?php
/**
 * Tells Canary Warden when WordPress, a plugin or a theme was updated, so
 * the site's uptime and WordPress health checks run right away and an
 * update that breaks the site is caught within a minute.
 *
 * One report per request however many things were updated (bulk updates,
 * automatic updates), sent at the end of the request without waiting for
 * an answer, signed like the error reports, and at most
 * MAX_REPORTS_PER_HOUR an hour. It carries only the site's ID.
 * Translation updates are left out.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Updates {

	/** The app's address for update reports. */
	const REPORT_ROUTE = '/wordpress/updated';

	const MAX_REPORTS_PER_HOUR = 10;

	/** @var bool Whether this request already queued its report. */
	private static $queued = false;

	public static function boot() {
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_upgrade' ), 10, 2 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'queue' ) );
	}

	/**
	 * @param WP_Upgrader|null     $upgrader   The upgrader.
	 * @param array<string, mixed> $hook_extra What was done: type, action…
	 */
	public static function after_upgrade( $upgrader, $hook_extra ) {
		$type   = is_array( $hook_extra ) && isset( $hook_extra['type'] ) ? $hook_extra['type'] : '';
		$action = is_array( $hook_extra ) && isset( $hook_extra['action'] ) ? $hook_extra['action'] : '';

		if ( in_array( $type, array( 'plugin', 'theme', 'core' ), true ) && in_array( $action, array( 'update', 'install' ), true ) ) {
			self::queue();
		}
	}

	public static function queue() {
		if ( self::$queued || null === Canary_Warden_Connection::get() ) {
			return;
		}

		self::$queued = true;
		add_action( 'shutdown', array( __CLASS__, 'send' ) );
	}

	public static function send() {
		$connection = Canary_Warden_Connection::get();

		if ( null === $connection ) {
			return;
		}

		$now = time();
		if ( ! Canary_Warden_Nonces::take_slot( 'update-report', self::MAX_REPORTS_PER_HOUR, $now ) ) {
			return;
		}

		Canary_Warden_Connection::notify( $connection, self::REPORT_ROUTE, $now );
	}
}
