<?php
/**
 * Compares WordPress's own files with the fingerprints wordpress.org
 * publishes for this version (the same list `wp core verify-checksums`
 * uses): changed core files and extra PHP files in wp-admin and
 * wp-includes are a classic sign of a break-in. wp-content (plugins,
 * themes, uploads) is never looked at.
 *
 * Runs at most once a day, inside the app's health call (nothing is
 * scheduled on the site), and keeps its answer in an option. The
 * fingerprints come from api.wordpress.org once per run; hashing the
 * ~2,000 core files takes about a second.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Core_Files {

	const OPTION = 'canary_warden_core_files';

	/** A saved answer older than this is redone (seconds). */
	const MAX_AGE = DAY_IN_SECONDS;

	/** At most this many paths are listed per kind (counts stay exact). */
	const MAX_LISTED = 50;

	/** Extra files only count with these extensions: code that can run. */
	const SCRIPT_EXTENSIONS = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phar', 'phps' );

	/** Core files sites often change or delete on purpose: ignored. */
	const IGNORED = array( 'wp-config-sample.php', 'readme.html', 'license.txt' );

	/**
	 * Today's answer, reusing a fresh one for the same WordPress version.
	 *
	 * @return array<string, mixed>
	 */
	public static function report() {
		global $wp_version;

		$saved = get_option( self::OPTION );

		if ( is_array( $saved ) && isset( $saved['checked_at'], $saved['version'] )
			&& $saved['version'] === $wp_version
			&& time() - (int) $saved['checked_at'] < self::MAX_AGE ) {
			return $saved;
		}

		$report = self::scan();

		// A failed download is retried at the next call, not tomorrow.
		if ( 'ok' === $report['status'] ) {
			update_option( self::OPTION, $report, false );
		}

		return $report;
	}

	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function scan() {
		global $wp_version, $wp_local_package;

		require_once ABSPATH . 'wp-admin/includes/update.php';

		$locale    = isset( $wp_local_package ) && is_string( $wp_local_package ) ? $wp_local_package : 'en_US';
		$checksums = get_core_checksums( $wp_version, $locale );

		if ( ! is_array( $checksums ) && 'en_US' !== $locale ) {
			$locale    = 'en_US';
			$checksums = get_core_checksums( $wp_version, $locale );
		}

		if ( ! is_array( $checksums ) || array() === $checksums ) {
			return array(
				'status'     => 'unavailable',
				'version'    => $wp_version,
				'checked_at' => time(),
			);
		}

		$modified = array();
		$missing  = 0;

		foreach ( $checksums as $file => $md5 ) {
			if ( 0 === strpos( $file, 'wp-content/' ) || in_array( $file, self::IGNORED, true ) ) {
				continue;
			}

			$path = ABSPATH . $file;

			if ( ! is_file( $path ) ) {
				++$missing;
				continue;
			}

			if ( md5_file( $path ) !== $md5 ) {
				$modified[] = $file;
			}
		}

		$extra = array();

		foreach ( array( 'wp-admin', 'wp-includes' ) as $folder ) {
			foreach ( self::files( ABSPATH . $folder ) as $relative ) {
				if ( ! isset( $checksums[ $relative ] ) && in_array( strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), self::SCRIPT_EXTENSIONS, true ) ) {
					$extra[] = $relative;
				}
			}
		}

		sort( $modified );
		sort( $extra );

		return array(
			'status'         => 'ok',
			'version'        => $wp_version,
			'locale'         => $locale,
			'checked_at'     => time(),
			'modified'       => array_slice( $modified, 0, self::MAX_LISTED ),
			'modified_count' => count( $modified ),
			'extra'          => array_slice( $extra, 0, self::MAX_LISTED ),
			'extra_count'    => count( $extra ),
			'missing_count'  => $missing,
		);
	}

	/**
	 * Every file under a folder, as paths relative to WordPress.
	 *
	 * @return list<string>
	 */
	private static function files( $folder ) {
		if ( ! is_dir( $folder ) ) {
			return array();
		}

		$files = array();
		$root  = strlen( wp_normalize_path( ABSPATH ) );

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$files[] = substr( wp_normalize_path( $file->getPathname() ), $root );
				}
			}
		} catch ( Exception $e ) {
			return $files;
		}

		return $files;
	}
}
