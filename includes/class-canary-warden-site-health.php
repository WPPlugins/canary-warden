<?php
/**
 * What the app's WordPress health check reads: versions, updates waiting,
 * administrators, risky settings, security plugins, recent PHP errors
 * (Canary_Warden_Errors) and changed core files (Canary_Warden_Core_Files, once a day). Changes no
 * settings or content (WordPress's own update checks may refresh their
 * cached answers from wordpress.org, as wp-admin would).
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Site_Health {

	/** Update information older than this is refreshed first (seconds). */
	const UPDATES_MAX_AGE = 12 * HOUR_IN_SECONDS;

	/** At most this many administrators are listed. */
	const MAX_ADMINS = 100;

	/**
	 * Security plugins we recognize, by folder: name.
	 */
	const SECURITY_PLUGINS = array(
		'wordfence'                          => 'Wordfence',
		'sucuri-scanner'                     => 'Sucuri Security',
		'better-wp-security'                 => 'Solid Security',
		'ithemes-security-pro'               => 'Solid Security Pro',
		'all-in-one-wp-security-and-firewall' => 'All-In-One Security',
		'wp-cerber'                          => 'WP Cerber',
		'ninjafirewall'                      => 'NinjaFirewall',
		'malcare-security'                   => 'MalCare',
		'defender-security'                  => 'Defender',
		'wp-simple-firewall'                 => 'Shield Security',
		'patchstack'                         => 'Patchstack',
		'jetpack-protect'                    => 'Jetpack Protect',
		'secupress'                          => 'SecuPress',
	);

	/**
	 * @return array<string, mixed>
	 */
	public static function check() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		self::refresh_updates();

		return array(
			'wordpress'        => self::core(),
			'php'              => PHP_VERSION,
			'plugins'          => self::plugins(),
			'themes'           => self::themes(),
			'admins'           => self::admins(),
			'settings'         => self::settings(),
			'security_plugins' => self::security_plugins(),
			'errors'           => Canary_Warden_Errors::recent(),
			'core_files'       => Canary_Warden_Core_Files::report(),
			'environment'      => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'multisite'        => is_multisite(),
			'updates_checked'  => self::updates_checked_at(),
			'time'             => time(),
		);
	}

	/**
	 * Asks wordpress.org again when WordPress's cached answers are old
	 * (WP-Cron may not run on quiet sites).
	 */
	private static function refresh_updates() {
		$stale = time() - self::UPDATES_MAX_AGE;

		foreach ( array(
			'update_core'    => 'wp_version_check',
			'update_plugins' => 'wp_update_plugins',
			'update_themes'  => 'wp_update_themes',
		) as $transient => $refresh ) {
			$current = get_site_transient( $transient );

			if ( ( ! is_object( $current ) || empty( $current->last_checked ) || $current->last_checked < $stale ) && function_exists( $refresh ) ) {
				$refresh();
			}
		}
	}

	/**
	 * @return int|null
	 */
	private static function updates_checked_at() {
		$plugins = get_site_transient( 'update_plugins' );

		return is_object( $plugins ) && ! empty( $plugins->last_checked ) ? (int) $plugins->last_checked : null;
	}

	/**
	 * The installed version and the newer ones wordpress.org offers.
	 *
	 * @return array<string, mixed>
	 */
	private static function core() {
		$offers  = array();
		$current = get_site_transient( 'update_core' );

		if ( is_object( $current ) && ! empty( $current->updates ) && is_array( $current->updates ) ) {
			foreach ( $current->updates as $offer ) {
				if ( isset( $offer->response, $offer->current ) && 'upgrade' === $offer->response ) {
					$offers[] = (string) $offer->current;
				}
			}
		}

		return array(
			'version' => get_bloginfo( 'version' ),
			'updates' => array_values( array_unique( $offers ) ),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function plugins() {
		$updates     = get_site_transient( 'update_plugins' );
		$auto        = (array) get_site_option( 'auto_update_plugins', array() );
		$auto_on     = function_exists( 'wp_is_auto_update_enabled_for_type' ) && wp_is_auto_update_enabled_for_type( 'plugin' );
		$plugins     = array();

		foreach ( get_plugins() as $file => $data ) {
			$update = is_object( $updates ) && isset( $updates->response[ $file ]->new_version ) ? (string) $updates->response[ $file ]->new_version : null;

			$plugins[] = array(
				'file'        => (string) $file,
				'slug'        => false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' ),
				'name'        => (string) $data['Name'],
				'version'     => (string) $data['Version'],
				'active'      => is_plugin_active( $file ),
				'update'      => $update,
				'auto_update' => $auto_on && in_array( $file, $auto, true ),
			);
		}

		return $plugins;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function themes() {
		$updates    = get_site_transient( 'update_themes' );
		$stylesheet = get_stylesheet();
		$template   = get_template();
		$themes     = array();

		foreach ( wp_get_themes() as $slug => $theme ) {
			$themes[] = array(
				'slug'    => (string) $slug,
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'active'  => $slug === $stylesheet || $slug === $template,
				'update'  => is_object( $updates ) && isset( $updates->response[ $slug ]['new_version'] ) ? (string) $updates->response[ $slug ]['new_version'] : null,
			);
		}

		return $themes;
	}

	/**
	 * Administrators (and super admins on multisite): no email addresses.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function admins() {
		$users = get_users(
			array(
				'role'    => 'administrator',
				'number'  => self::MAX_ADMINS,
				'orderby' => 'ID',
				'blog_id' => get_current_blog_id(),
			)
		);

		if ( is_multisite() ) {
			foreach ( array_slice( get_super_admins(), 0, self::MAX_ADMINS ) as $login ) {
				$user = get_user_by( 'login', $login );

				if ( $user ) {
					$users[] = $user;
				}
			}
		}

		$admins = array();

		foreach ( $users as $user ) {
			$admins[ $user->ID ] = array(
				'id'         => (int) $user->ID,
				'login'      => (string) $user->user_login,
				'name'       => (string) $user->display_name,
				'registered' => (string) $user->user_registered,
			);
		}

		return array_values( $admins );
	}

	/**
	 * Settings that make a site easier to break into or hurt it.
	 *
	 * @return array<string, bool>
	 */
	private static function settings() {
		$debug         = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$debug_log     = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		$log_in_public = true === $debug_log || ( is_string( $debug_log ) && 0 === strpos( wp_normalize_path( $debug_log ), wp_normalize_path( ABSPATH ) ) );

		return array(
			'debug'                  => $debug,
			'debug_display'          => $debug && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ),
			'debug_log_public'       => $debug && $log_in_public,
			'file_editing'           => ! ( ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ),
			'xmlrpc'                 => (bool) apply_filters( 'xmlrpc_enabled', true ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, read only.
			'search_engines_blocked' => '0' === (string) get_option( 'blog_public' ),
			'https'                  => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
			'user_named_admin'       => false !== username_exists( 'admin' ),
			'registration_as_admin'  => (bool) get_option( 'users_can_register' ) && 'administrator' === get_option( 'default_role' ),
		);
	}

	/**
	 * Active security plugins we recognize, by name.
	 *
	 * @return array<int, string>
	 */
	private static function security_plugins() {
		$found = array();

		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$folder = dirname( (string) $file );

			if ( isset( self::SECURITY_PLUGINS[ $folder ] ) ) {
				$found[] = self::SECURITY_PLUGINS[ $folder ];
			}
		}

		return array_values( array_unique( $found ) );
	}
}
