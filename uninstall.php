<?php
/**
 * Removes everything the plugin kept when it is deleted: the connection
 * key, the saved copies, its short-lived notes and its tables (counters,
 * errors, used request IDs), on every site of a network.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-canary-warden-stats.php';
require_once __DIR__ . '/includes/class-canary-warden-errors.php';
require_once __DIR__ . '/includes/class-canary-warden-nonces.php';

/**
 * Removes the plugin's data from the current site.
 */
function canary_warden_uninstall_site() {
	global $wpdb;

	delete_option( 'canary_warden_connection' );
	delete_option( 'canary_warden_dashboard' );
	delete_option( 'canary_warden_core_files' );
	delete_option( 'canary_warden_display' );

	// Short-lived notes (a connection in progress per administrator, older versions' hourly counters).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_canary_warden_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_canary_warden_' ) . '%'
		)
	);

	Canary_Warden_Stats::uninstall();
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $canary_warden_site_id ) {
		switch_to_blog( (int) $canary_warden_site_id );
		canary_warden_uninstall_site();
		restore_current_blog();
	}
} else {
	canary_warden_uninstall_site();
}
