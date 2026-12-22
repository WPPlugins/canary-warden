<?php
/**
 * Remembers which signed requests from Canary Warden were already received,
 * so a copy of one can't be replayed. Each request's nonce is stored once
 * in a table whose primary key is the nonce: two copies arriving at the same
 * moment can't both be accepted, since only one insert succeeds. Entries are
 * kept just longer than a signature stays valid, then removed.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Nonces {

	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'canary_warden_nonces';
	}

	/**
	 * The table's schema, for dbDelta (Canary_Warden_Stats::maybe_install()).
	 *
	 * @return string
	 */
	public static function schema() {
		global $wpdb;

		return 'CREATE TABLE ' . self::table() . ' (
			nonce char(32) NOT NULL,
			expires_at int unsigned NOT NULL,
			PRIMARY KEY  (nonce),
			KEY expires_at (expires_at)
		) ' . $wpdb->get_charset_collate() . ';';
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table name.
	}

	/** @var bool Whether this request already tried to create a missing table. */
	private static $repaired = false;

	/**
	 * Records a nonce. True the first time it is seen, false for a copy.
	 * The insert into a primary key is what makes this safe: of two copies
	 * arriving at once, only one insert succeeds. If the table is missing,
	 * it is created (once per request) and the insert tried once more; if
	 * the nonce still can't be stored, the request is refused (false)
	 * rather than checked some other, non-atomic way. Canary Warden simply
	 * tries again later.
	 *
	 * @param string $nonce Nonce from the request's signature.
	 * @param int    $ttl   How long to remember it (seconds).
	 * @return bool
	 */
	public static function claim( $nonce, $ttl ) {
		self::prune();

		return self::insert_once( md5( (string) $nonce ), time() + (int) $ttl );
	}

	/**
	 * Takes one of the $limit places of the current UTC hour for $kind
	 * (instant error and update notices): each place is a row claimed with
	 * the same atomic insert, so busy pages can't send more than $limit an
	 * hour between them. False when all are taken (one read, no writes).
	 *
	 * @param string $kind  What the places are for.
	 * @param int    $limit Places per hour.
	 * @param int    $now   Unix time.
	 * @return bool
	 */
	public static function take_slot( $kind, $limit, $now ) {
		global $wpdb;

		$hour = (int) floor( $now / 3600 );
		$keys = array();

		for ( $place = 0; $place < (int) $limit; $place++ ) {
			$keys[] = md5( 'slot|' . $kind . '|' . $hour . '|' . $place );
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$taken = $wpdb->get_col( $wpdb->prepare( 'SELECT nonce FROM ' . self::table() . ' WHERE nonce IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')', $keys ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table; one placeholder per key.
		$wpdb->suppress_errors( $suppress );

		foreach ( array_diff( $keys, is_array( $taken ) ? $taken : array() ) as $key ) {
			if ( self::insert_once( $key, $now + 2 * HOUR_IN_SECONDS ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drops expired entries (a few at a time).
	 */
	private static function prune() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE expires_at < %d LIMIT 100', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Inserts a key; true only when this call stored it. A missing table is
	 * created once per request, then the insert is tried once more.
	 *
	 * @param string $key        Hashed nonce.
	 * @param int    $expires_at Unix time.
	 * @return bool
	 */
	private static function insert_once( $key, $expires_at ) {
		global $wpdb;

		$inserted = self::insert( $key, $expires_at );

		if ( false === $inserted && ! self::$repaired && ! self::table_exists() ) {
			// The table isn't there (an update that skipped activation): create it.
			self::$repaired = true;
			delete_option( Canary_Warden_Stats::DB_VERSION_OPTION );
			Canary_Warden_Stats::maybe_install();
			$inserted = self::insert( $key, $expires_at );
		}

		return 1 === (int) $inserted;
	}

	/**
	 * @return bool
	 */
	private static function table_exists() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
	}

	/**
	 * @param string $key        Hashed nonce.
	 * @param int    $expires_at Unix time.
	 * @return int|false Rows inserted (0 for a copy), false on a database error.
	 */
	private static function insert( $key, $expires_at ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (nonce, expires_at) VALUES (%s, %d)', $key, $expires_at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->suppress_errors( $suppress );

		return $inserted;
	}
}
