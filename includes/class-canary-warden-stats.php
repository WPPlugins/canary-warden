<?php
/**
 * Hourly counters of what real visitors do (submissions, spam, captcha
 * refusals, notification emails), in one small table. Canary Warden pulls
 * them (`/stats`); rows older than 35 days are dropped.
 *
 * Counting is a single atomic upsert per event, so busy forms can't lose
 * counts to races. Test submissions are never counted.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Stats {

	const DB_VERSION = '5';

	const DB_VERSION_OPTION = 'canary_warden_db_version';

	const KEEP_DAYS = 35;

	/** Most rows one pull returns. */
	const MAX_ROWS = 5000;

	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'canary_warden_stats';
	}

	/**
	 * Creates or upgrades the table when the plugin's schema changed (also
	 * covers updates by replacing the files, which skip activation hooks).
	 */
	public static function maybe_install() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			array(
				'CREATE TABLE ' . self::table() . ' (
					hour int unsigned NOT NULL,
					form varchar(64) NOT NULL,
					metric varchar(32) NOT NULL,
					count int unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (hour, form, metric)
				) ' . $wpdb->get_charset_collate() . ';',
				Canary_Warden_Errors::schema(),
				Canary_Warden_Nonces::schema(),
			)
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table name.
		Canary_Warden_Errors::uninstall();
		Canary_Warden_Nonces::uninstall();
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Empties the counters (on disconnect).
	 */
	public static function clear() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table name.
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Adds one to a counter for the current UTC hour.
	 *
	 * @param string $form   Form key like the app's ("gravityforms:1"), '' for the whole site.
	 * @param string $metric Counter name.
	 */
	public static function count( $form, $metric ) {
		if ( Canary_Warden_Test_Mode::is_active() || null === Canary_Warden_Connection::get() ) {
			return;
		}

		global $wpdb;
		$hour     = (int) ( floor( time() / 3600 ) * 3600 );
		$suppress = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . ' (hour, form, metric, count) VALUES (%d, %s, %s, 1) ON DUPLICATE KEY UPDATE count = count + 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
				$hour,
				substr( (string) $form, 0, 64 ),
				substr( (string) $metric, 0, 32 )
			)
		);

		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Counters from the hour containing $since on (the current hour is
	 * still filling up), oldest first.
	 *
	 * @param int $since Unix time.
	 * @return array<int, array{0: int, 1: string, 2: string, 3: int}> [hour, form, metric, count]
	 */
	public static function since( $since ) {
		global $wpdb;
		self::prune();

		$from = max( (int) ( floor( $since / 3600 ) * 3600 ), time() - self::KEEP_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT hour, form, metric, count FROM ' . self::table() . ' WHERE hour >= %d ORDER BY hour LIMIT %d', $from, self::MAX_ROWS ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
			ARRAY_N
		);

		return array_map(
			function ( $row ) {
				return array( (int) $row[0], (string) $row[1], (string) $row[2], (int) $row[3] );
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	private static function prune() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE hour < %d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
	}

	/**
	 * Site-wide: any email WordPress failed to hand to the mail server.
	 */
	public static function boot() {
		add_action(
			'wp_mail_failed',
			function () {
				Canary_Warden_Stats::count( '', 'emails_failed' );
			}
		);
	}
}
