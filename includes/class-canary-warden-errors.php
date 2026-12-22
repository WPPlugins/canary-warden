<?php
/**
 * Counts the PHP errors that stop a page (fatal and parse errors, uncaught
 * exceptions), per hour and per place in the code, so Canary Warden sees
 * breakage on every page, not only the ones it loads itself.
 *
 * Only what is needed to find the cause is kept: the error type, the
 * message only when it is one of PHP's own error texts (message()), the
 * file (relative to WordPress), the line, which plugin or theme it belongs
 * to, the page's path with only the parts that are the site's own
 * (clean_path()), and when it last happened. The first time an error happens
 * in an hour, Canary Warden is told right away (report()). Canary Warden's
 * own rechecks of a page (is_recheck()) are noted apart and never counted.
 * Rows older than 35 days are dropped.
 *
 * Errors that happen while plugins load before this one can't be seen
 * (our handler isn't registered yet); WordPress pauses such plugins for
 * administrators on its own.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Errors {

	const KEEP_DAYS = 35;

	/** Errors the app is told about (most recent first). */
	const MAX_REPORTED = 50;

	/** How far back the app is told about (seconds). */
	const REPORT_WINDOW = 7 * DAY_IN_SECONDS;

	/** Most instant reports sent to Canary Warden per hour. */
	const MAX_REPORTS_PER_HOUR = 10;

	/** The app's address for instant reports (signed like our API calls). */
	const REPORT_ROUTE = '/wordpress/errors';

	const STOPPING_TYPES = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/** @var bool Whether this request's error was already recorded. */
	private static $recorded = false;

	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'canary_warden_errors';
	}

	/**
	 * The table's schema, for dbDelta (Canary_Warden_Stats::maybe_install()).
	 *
	 * @return string
	 */
	public static function schema() {
		global $wpdb;

		return 'CREATE TABLE ' . self::table() . ' (
			hour int unsigned NOT NULL,
			signature char(32) NOT NULL,
			count int unsigned NOT NULL DEFAULT 0,
			type varchar(16) NOT NULL,
			source varchar(140) NOT NULL,
			message varchar(300) NOT NULL,
			file varchar(255) NOT NULL,
			line int unsigned NOT NULL DEFAULT 0,
			path varchar(200) NOT NULL,
			context varchar(8) NOT NULL,
			last_at int unsigned NOT NULL DEFAULT 0,
			recheck_at int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (hour, signature)
		) ' . $wpdb->get_charset_collate() . ';';
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table name.
	}

	/**
	 * Empties the recorded errors (on disconnect).
	 */
	public static function clear() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table name.
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Two ways in: WordPress's own fatal error handler runs first and may
	 * end the request with its "critical error" page (calling exit, which
	 * skips later shutdown functions), so we also listen to the filter it
	 * applies just before that page. Our own shutdown function covers the
	 * rest (output already sent, or WordPress's handler turned off).
	 */
	public static function boot() {
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		add_filter( 'wp_php_error_args', array( __CLASS__, 'on_error_page' ), 10, 2 );
	}

	public static function on_shutdown() {
		$error = error_get_last();

		if ( is_array( $error ) ) {
			self::record( $error );
		}
	}

	/**
	 * @param array $args  wp_die() arguments (returned unchanged).
	 * @param array $error error_get_last() of the request.
	 * @return array
	 */
	public static function on_error_page( $args, $error ) {
		if ( is_array( $error ) ) {
			self::record( $error );
		}

		return $args;
	}

	/**
	 * Adds one to the error's counter for the current UTC hour. Never
	 * throws: it runs while PHP is already dying.
	 *
	 * @param array $error error_get_last() shape: type, message, file, line.
	 */
	public static function record( $error ) {
		if ( self::$recorded || ! isset( $error['type'] ) || ! in_array( (int) $error['type'], self::STOPPING_TYPES, true ) ) {
			return;
		}

		self::$recorded = true;

		try {
			if ( Canary_Warden_Test_Mode::is_active() || null === Canary_Warden_Connection::get() ) {
				return;
			}

			global $wpdb;

			if ( ! is_object( $wpdb ) ) {
				return;
			}

			$type     = E_PARSE === (int) $error['type'] ? 'parse' : 'fatal';
			$file     = self::relative( isset( $error['file'] ) ? (string) $error['file'] : '' );
			$line     = isset( $error['line'] ) ? max( 0, (int) $error['line'] ) : 0;
			$hour     = (int) ( floor( time() / 3600 ) * 3600 );
			$suppress = $wpdb->suppress_errors( true );

			$now       = time();
			$signature = md5( $type . '|' . $file . '|' . $line );
			$raw_path  = self::path();
			$message   = isset( $error['message'] ) ? (string) $error['message'] : '';
			// Out of memory: no lookups that would need more.
			// Out of memory or time: no lookups that would need more (or run other plugins' hooks).
			$path = self::clean_path( $raw_path, 1 !== preg_match( '/Allowed memory size|Out of memory|Maximum execution time/', $message ) );

			// Canary Warden loading the page again to see whether a fix worked:
			// note that it still fails, but don't count it as a visitor's error.
			if ( self::is_recheck( $raw_path, $now ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO ' . self::table() . ' (hour, signature, count, type, source, message, file, line, path, context, last_at, recheck_at) VALUES (%d, %s, 0, %s, %s, %s, %s, %d, %s, %s, 0, %d) ON DUPLICATE KEY UPDATE recheck_at = VALUES(recheck_at)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
						$hour,
						$signature,
						$type,
						substr( self::source( isset( $error['file'] ) ? (string) $error['file'] : '' ), 0, 140 ),
						self::message( $message, (int) $error['type'] ),
						substr( $file, 0, 255 ),
						$line,
						$path,
						self::context(),
						$now
					)
				);
				$wpdb->suppress_errors( $suppress );

				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO ' . self::table() . ' (hour, signature, count, type, source, message, file, line, path, context, last_at) VALUES (%d, %s, 1, %s, %s, %s, %s, %d, %s, %s, %d) ON DUPLICATE KEY UPDATE count = count + 1, last_at = VALUES(last_at), path = VALUES(path), context = VALUES(context)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
					$hour,
					$signature,
					$type,
					substr( self::source( isset( $error['file'] ) ? (string) $error['file'] : '' ), 0, 140 ),
					self::message( $message, (int) $error['type'] ),
					substr( $file, 0, 255 ),
					$line,
					$path,
					self::context(),
					$now
				)
			);

			// 1 = a new row: the first time this error happens this hour.
			$first_this_hour = 1 === (int) $wpdb->rows_affected;

			$wpdb->suppress_errors( $suppress );

			// Site-wide hourly count: the app's hourly pull sees it and asks for details sooner.
			Canary_Warden_Stats::count( '', 'php_errors' );

			if ( $first_this_hour ) {
				self::report( $now );
			}
		} catch ( \Throwable $e ) {
			// Nothing to do: the request is ending anyway.
			unset( $e );
		}
	}

	/**
	 * Whether this request is Canary Warden loading the page again after
	 * a fix: a GET signed with the connection's secret over the page's path
	 * (Canary_Warden_Signature, route = path, empty body), whose nonce is
	 * used once (Canary_Warden_Nonces), so a copy can't be replayed.
	 *
	 * @param string $path The page's path.
	 * @param int    $now  Unix time.
	 * @return bool
	 */
	private static function is_recheck( $path, $now ) {
		$header     = isset( $_SERVER['HTTP_X_CANARY_WARDEN_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CANARY_WARDEN_SIGNATURE'] ) ) : '';
		$connection = '' !== $header ? Canary_Warden_Connection::get() : null;

		if ( null === $connection ) {
			return false;
		}

		$nonce = Canary_Warden_Signature::verify_request( $connection['secret'], $header, 'GET', $path, '', $now );

		return null !== $nonce && Canary_Warden_Nonces::claim( $nonce, 2 * Canary_Warden_Signature::TOLERANCE );
	}

	/**
	 * Tells Canary Warden right away that a page broke, so it reads the
	 * details now instead of at its next hourly or 6-hourly look. Sent at
	 * most once per error per hour and MAX_REPORTS_PER_HOUR in all; the
	 * request doesn't wait for an answer, so the failing page isn't slowed
	 * down. If it gets lost, the hourly counters still catch the error.
	 *
	 * @param int $now Unix time.
	 */
	private static function report( $now ) {
		$connection = Canary_Warden_Connection::get();

		if ( null === $connection || ! function_exists( 'wp_remote_post' ) ) {
			return;
		}

		if ( ! Canary_Warden_Nonces::take_slot( 'error-report', self::MAX_REPORTS_PER_HOUR, $now ) ) {
			return;
		}

		Canary_Warden_Connection::notify( $connection, self::REPORT_ROUTE, $now );
	}

	/**
	 * Errors of the last 7 days, one entry per place in the code, most
	 * recently seen first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent() {
		global $wpdb;

		$now = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE hour < %d', $now - self::KEEP_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT signature, MIN(CASE WHEN count > 0 THEN hour END) AS first_hour, MAX(CASE WHEN count > 0 THEN hour END) AS last_hour, MAX(last_at) AS last_at, MAX(recheck_at) AS recheck_at, SUM(count) AS total, SUM(CASE WHEN hour >= %d THEN count ELSE 0 END) AS day FROM ' . self::table() . ' WHERE hour >= %d GROUP BY signature HAVING SUM(count) > 0 ORDER BY last_hour DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
				(int) ( floor( ( $now - DAY_IN_SECONDS ) / 3600 ) * 3600 ),
				$now - self::REPORT_WINDOW,
				self::MAX_REPORTED
			),
			ARRAY_A
		);

		$errors = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// Details as of the latest hour the error happened in.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
			$latest = $wpdb->get_row(
				$wpdb->prepare( 'SELECT type, source, message, file, line, path, context FROM ' . self::table() . ' WHERE signature = %s AND hour = %d', $row['signature'], (int) $row['last_hour'] ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, named from $wpdb->prefix.
				ARRAY_A
			);

			if ( ! is_array( $latest ) ) {
				continue;
			}

			$errors[] = array(
				'signature'  => (string) $row['signature'],
				'type'       => (string) $latest['type'],
				'source'     => (string) $latest['source'],
				'message'    => (string) $latest['message'],
				'file'       => (string) $latest['file'],
				'line'       => (int) $latest['line'],
				'path'       => (string) $latest['path'],
				'context'    => (string) $latest['context'],
				'first_seen' => (int) $row['first_hour'],
				'last_seen'  => (int) $row['last_hour'],
				'last_at'    => max( (int) $row['last_at'], (int) $row['last_hour'] ),
				'recheck_at' => (int) $row['recheck_at'],
				'count_24h'  => (int) $row['day'],
				'count_7d'   => (int) $row['total'],
			);
		}

		return $errors;
	}

	/**
	 * Which plugin or theme a file belongs to: "plugin:akismet",
	 * "theme:astra", "mu-plugin:loader.php", "core" or "other".
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	private static function source( $file ) {
		$file = self::normalize( $file );

		$roots = array(
			'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null,
			'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null,
			'theme'     => function_exists( 'get_theme_root' ) ? get_theme_root() : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : null ),
		);

		foreach ( $roots as $kind => $root ) {
			if ( null === $root ) {
				continue;
			}

			$root = rtrim( self::normalize( $root ), '/' ) . '/';

			if ( 0 === strpos( $file, $root ) ) {
				$rest  = substr( $file, strlen( $root ) );
				$first = explode( '/', $rest )[0];

				return $kind . ':' . ( '' !== $first ? $first : 'unknown' );
			}
		}

		$abspath = self::normalize( ABSPATH );

		foreach ( array( 'wp-includes/', 'wp-admin/' ) as $core ) {
			if ( 0 === strpos( $file, $abspath . $core ) ) {
				return 'core';
			}
		}

		return 'other';
	}

	/**
	 * PHP's own error classes. An uncaught exception of any other class
	 * (written by a plugin or theme: its message may hold anything) keeps
	 * only its class name.
	 */
	const ENGINE_ERRORS = array( 'Error', 'TypeError', 'ArgumentCountError', 'ArithmeticError', 'DivisionByZeroError', 'ValueError', 'UnhandledMatchError', 'ParseError', 'CompileError' );

	/**
	 * PHP's own error texts, as templates matched against the whole
	 * message. The kept message is rebuilt from the template, never copied:
	 * every name in it (function, class, method, property, constant)
	 * becomes [name], only PHP's own type names (int, string, null…) and
	 * the sizes PHP fills in (bytes, seconds, argument numbers) stay, and
	 * {any} parts are dropped. So nothing a visitor sent can be in it.
	 *
	 * Slots: {fn} function or Class::method, {name} class or other name,
	 * {var} $property, {type} a type, {n} a number, {q} an optional quote,
	 * {op} an operator, {a|b} one of these words, {any} anything (dropped).
	 */
	const ENGINE_TEMPLATES = array(
		'Call to undefined function {fn}()',
		'Call to undefined method {fn}()',
		'Call to a member function {fn}() on {type}',
		'Call to {private|protected} method {fn}() from global scope',
		'Call to {private|protected} method {fn}() from scope {name}',
		'Call to {private|protected} {fn}() from global scope',
		'Call to {private|protected} {fn}() from scope {name}',
		'{Class|Interface|Trait|Enum} {q}{name}{q} not found',
		'Undefined constant {q}{name}{q}',
		'Undefined constant {fn}',
		'Undefined class constant {q}{name}{q}',
		'Allowed memory size of {n} bytes exhausted (tried to allocate {n} bytes)',
		'Allowed memory size of {n} bytes exhausted{any}',
		'Out of memory{any}',
		'Maximum execution time of {n} {second|seconds} exceeded',
		'Maximum function nesting level of {q}{n}{q} reached, aborting!',
		'Cannot redeclare {fn}(){any}',
		'Cannot declare {class|interface|trait|enum} {name}, because the name is already in use',
		'syntax error, unexpected end of file{any}',
		'syntax error{any}',
		'Too few arguments to function {fn}(), {n} passed{any} and {exactly|at least} {n} expected',
		'Unsupported operand types: {type} {op} {type}',
		'Cannot access {private|protected} property {name}::{var}',
		'Cannot access {private|protected} constant {fn}',
		'Cannot access offset of type {type} on {type}{any}',
		'Cannot instantiate {abstract class|interface|trait|enum} {name}',
		'Cannot call abstract method {fn}()',
		'Non-static method {fn}() cannot be called statically',
		'Object of class {name} could not be converted to {type}',
		'Cannot use object of type {name} as array',
		'Cannot use a scalar value as an array',
		'Cannot use string offset as an array',
		'Cannot unset string offsets',
		'Cannot assign {type} to property {name}::{var} of type {type}',
		'Cannot modify readonly property {name}::{var}',
		'Attempt to assign property {q}{name}{q} on {type}',
		'Typed property {name}::{var} must not be accessed before initialization',
		'Access to undeclared static property {name}::{var}',
		'Division by zero',
		'Modulo by zero',
		'Failed opening required{any}',
		'Value of type {type} is not callable',
		'Object of type {name} is not callable',
		'Array callback must have exactly two elements',
		'Unhandled match case{any}',
		'{fn}(): Argument #{n} ({var}) must be of type {type}, {type} given{any}',
		'{fn}(): Return value must be of type {type}, {type} returned',
		'{fn}() expects {exactly|at least|at most} {n} {argument|arguments|parameter|parameters}, {n} given',
		// PHP 7.4.
		'Argument {n} passed to {fn}() must be {of the type|an instance of} {type}, {type} given{any}',
		'Return value of {fn}() must be {of the type|an instance of} {type}, {type} returned',
	);

	/** PHP's own type names, the only names kept in a rebuilt message. */
	const PHP_TYPES = array( 'int', 'integer', 'float', 'double', 'string', 'bool', 'boolean', 'array', 'object', 'callable', 'iterable', 'mixed', 'void', 'null', 'never', 'false', 'true', 'resource', 'static', 'self', 'parent' );

	/**
	 * What is kept of a PHP error's message: PHP's own error texts only,
	 * rebuilt from ENGINE_TEMPLATES (names replaced by [name]). Any other
	 * message, such as text a plugin or theme put in an exception, passed
	 * to trigger_error() or a database error, is replaced by
	 * "[message removed]"; an uncaught exception keeps only its class.
	 *
	 * @param string $message PHP's message.
	 * @param int    $type    PHP's error type (E_USER_* errors are a plugin's own text).
	 * @return string
	 */
	public static function message( $message, $type = E_ERROR ) {
		$message = self::flatten( $message );

		if ( in_array( (int) $type, array( E_USER_ERROR, E_USER_WARNING, E_USER_NOTICE, E_USER_DEPRECATED ), true ) ) {
			return '[message removed]';
		}

		if ( 1 === preg_match( '/^Uncaught ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?::\s*(.*?))?(\s+in\s+\S+:\d+)?(?:\s+thrown)?$/s', $message, $match ) ) {
			$class = $match[1];
			$text  = isset( $match[2] ) ? $match[2] : '';
			$where = isset( $match[3] ) ? self::redact( $match[3], true ) : '';
			$kept  = in_array( ltrim( $class, '\\' ), self::ENGINE_ERRORS, true ) ? self::engine_text( $text ) : null;

			return self::cut( 'Uncaught ' . $class . ( null !== $kept ? ': ' . $kept : ( '' !== $text ? ': [message removed]' : '' ) ) . $where );
		}

		$kept = self::engine_text( $message );

		return null !== $kept ? $kept : '[message removed]';
	}

	/**
	 * The message rebuilt from the first PHP template it matches, else null.
	 *
	 * @param string $text Message without "Uncaught …:".
	 * @return string|null
	 */
	private static function engine_text( $text ) {
		foreach ( self::ENGINE_TEMPLATES as $template ) {
			$pieces = preg_split( '/(\{[^}]+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			$regex  = '';

			foreach ( $pieces as $piece ) {
				$regex .= '{' === $piece[0] ? '(' . self::slot_pattern( $piece ) . ')' : preg_quote( $piece, '/' );
			}

			if ( 1 !== preg_match( '/^' . $regex . '$/s', $text, $match ) ) {
				continue;
			}

			$kept = '';
			$slot = 0;

			foreach ( $pieces as $piece ) {
				$kept .= '{' === $piece[0] ? self::slot_text( $piece, $match[ ++$slot ] ) : $piece;
			}

			return trim( $kept );
		}

		return null;
	}

	/**
	 * @param string $slot A template slot.
	 * @return string Its regular expression.
	 */
	private static function slot_pattern( $slot ) {
		$name = '\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*';

		switch ( $slot ) {
			case '{fn}':
				return $name . '(?:::[A-Za-z_][A-Za-z0-9_]*)?';
			case '{name}':
				return $name;
			case '{var}':
				return '\$?[A-Za-z_][A-Za-z0-9_]*';
			case '{type}':
				return '\??' . $name . '(?:[|&]\??' . $name . ')*';
			case '{n}':
				return '\d{1,12}';
			case '{q}':
				return '["\']?';
			case '{op}':
				return '[-+*\/%.&|^<>=!~]{1,3}';
			case '{any}':
				return '.*?';
		}

		return implode( '|', array_map( 'preg_quote', explode( '|', substr( $slot, 1, -1 ) ) ) );
	}

	/**
	 * @param string $slot  A template slot.
	 * @param string $value What the message had there.
	 * @return string What is kept: never the value of a name.
	 */
	private static function slot_text( $slot, $value ) {
		switch ( $slot ) {
			case '{fn}':
				return false !== strpos( $value, '::' ) ? '[name]::[name]' : '[name]';
			case '{name}':
				return '[name]';
			case '{var}':
				return '$' === substr( $value, 0, 1 ) ? '$[name]' : '[name]';
			case '{type}':
				$parts = preg_split( '/([|&])/', $value, -1, PREG_SPLIT_DELIM_CAPTURE );

				foreach ( $parts as $index => $part ) {
					if ( '|' !== $part && '&' !== $part ) {
						$bare            = ltrim( $part, '?' );
						$parts[ $index ] = ( '?' === substr( $part, 0, 1 ) ? '?' : '' ) . ( in_array( strtolower( $bare ), self::PHP_TYPES, true ) ? $bare : '[name]' );
					}
				}

				return implode( '', $parts );
			case '{any}':
				return '';
		}

		// Numbers, quotes, operators and the template's own words.
		return $value;
	}

	/**
	 * A failed test submission's or a captcha service's message (written by
	 * a form plugin or the service for our own made-up values, never a
	 * visitor's), without the stack trace or the server's paths, cut
	 * short, and without anything that could be personal data or a secret
	 * (redact()).
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function clean_message( $message ) {
		return self::cut( self::redact( self::flatten( $message ) ) );
	}

	/**
	 * @param string $message Message.
	 * @return string On one line, without the stack trace or WordPress's folder.
	 */
	private static function flatten( $message ) {
		$message = explode( 'Stack trace:', (string) $message )[0];
		$message = function_exists( 'wp_check_invalid_utf8' ) ? wp_check_invalid_utf8( $message, true ) : $message;
		$message = str_replace( array( self::normalize( ABSPATH ), ABSPATH ), '', $message );

		return trim( (string) preg_replace( '/\s+/', ' ', $message ) );
	}

	/**
	 * @param string $message Message.
	 * @return string At most 300 characters.
	 */
	private static function cut( $message ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 );
	}

	/**
	 * Removes what a message may carry from a visitor or a secret. Every
	 * quoted value goes, whatever its length, unless it is clearly code
	 * (is_code(); with $names, in PHP's own texts, also a plain name such as
	 * a class, function or property). Also removed: email addresses, web
	 * addresses' paths and query strings, server folders named after a
	 * person, IP addresses, and (except in PHP's own texts, which hold
	 * names and sizes) numbers of 5 digits or more and anything that looks
	 * like a token or key (8+ characters mixing letters and digits, or 12+
	 * hexadecimal characters).
	 *
	 * @param string $message Message.
	 * @param bool   $names   Whether quoted names stay (PHP's own texts).
	 * @return string
	 */
	public static function redact( $message, $names = false ) {
		$message = (string) $message;

		// Quoted values, also in `backticks`, “curly” and «angle» quotes: kept only when they are code.
		$message = (string) preg_replace_callback(
			'/"[^"]*"|\'[^\']*\'|`[^`]*`|\x{201C}[^\x{201D}]*\x{201D}|\x{2018}[^\x{2019}]*\x{2019}|\x{00AB}[^\x{00BB}]*\x{00BB}/u',
			static function ( $quoted ) use ( $names ) {
				$open  = function_exists( 'mb_substr' ) ? mb_substr( $quoted[0], 0, 1 ) : $quoted[0][0];
				$close = function_exists( 'mb_substr' ) ? mb_substr( $quoted[0], -1 ) : substr( $quoted[0], -1 );
				$inner = function_exists( 'mb_substr' ) ? mb_substr( $quoted[0], 1, -1 ) : substr( $quoted[0], 1, -1 );

				return self::is_code( $inner, $names ) ? $quoted[0] : $open . '[value]' . $close;
			},
			$message
		);

		$patterns = array(
			'/[A-Za-z0-9._%+\-]+(?:@|%40)[A-Za-z0-9.\-]+/'                                => '[email]',
			// A web address keeps only its host: its path and query may name a person or hold a token.
			'#\b(https?://[A-Za-z0-9.\-]+(?::\d+)?)[/?\#][^\s"\']*#i'                     => '$1/[path]',
			// Server folders named after a person (outside WordPress's own folder).
			'#/(home|Users)/[^/\s]+#'                                                     => '/$1/[user]',
			'/\?[^\s"\'=]*=[^\s"\']*/'                                                   => '?[query]',
			'/\b(?:\d{1,3}\.){3}\d{1,3}\b/'                                               => '[ip]',
			'/(?<![A-Za-z0-9:])(?=[0-9A-Fa-f:]*\d)(?:[0-9A-Fa-f]{1,4}:){2,7}[0-9A-Fa-f]{1,4}(?![A-Za-z0-9:])/' => '[ip]',
			'/(?<![A-Za-z0-9:])(?=[0-9A-Fa-f:]*\d)[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{1,4})*::(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4})*)?(?![A-Za-z0-9:(])/' => '[ip]',
		);

		if ( ! $names ) {
			$patterns += array(
				// key=value pairs written without a query string (password=…, token=…).
				'/\b([A-Za-z_][A-Za-z0-9_\-]*)=[^\s,;&]+/'                                  => '$1=[value]',
				'/(?<![A-Za-z0-9])[0-9A-Fa-f]{12,}(?![A-Za-z0-9])/'                         => '[token]',
				'/(?<![A-Za-z0-9])(?=[A-Za-z_\-]*\d)(?=\d*[A-Za-z])[A-Za-z0-9_\-]{8,}/'      => '[token]',
				// Long numbers; "line N" and memory sizes ("134217728 bytes") stay: they explain the error.
				'/(?<![\dA-Za-z.])(?<!line )\d[\d \-]{3,}\d(?![\dA-Za-z.]| bytes)/'      => '[number]',
			);
		}

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $message );
	}

	/**
	 * Whether quoted text is a piece of code rather than a value: a
	 * namespaced class (Foo\Bar), Class::member, ->property or a call;
	 * with $names also a plain name (a class, function, property or
	 * constant: letters, digits and underscores) or a single symbol, as
	 * PHP's own texts quote them.
	 *
	 * @param string $text  Text between the quotes.
	 * @param bool   $names Whether a plain name counts.
	 * @return bool
	 */
	private static function is_code( $text, $names = false ) {
		if ( $names && ( 1 === preg_match( '/^\$?[A-Za-z_][A-Za-z0-9_]{0,99}$/', $text ) || 1 === preg_match( '/^[^\sA-Za-z0-9]{1,3}$/', $text ) ) ) {
			return true;
		}

		if ( strlen( $text ) > 120 || 1 !== preg_match( '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:(?:\\\\|::|->)[A-Za-z_$][A-Za-z0-9_]*)+(?:\(\))?$|^[A-Za-z_][A-Za-z0-9_]*\(\)$/', $text ) ) {
			return false;
		}

		return true;
	}

	/** Parts of a path that are WordPress's or WooCommerce's own words. */
	const KNOWN_PARTS = array( 'wp-admin', 'network', 'user', 'wp-json', '.well-known', 'wp-content', 'wp-includes', 'wp', 'v1', 'v2', 'v3', 'oembed', '1.0', 'feed', 'rss2', 'atom', 'page', 'comments', 'comment-page', 'category', 'tag', 'author', 'search', 'embed', 'trackback', 'amp', 'attachment', 'shop', 'cart', 'checkout', 'my-account', 'order-received', 'order-pay', 'view-order', 'orders', 'downloads', 'edit-account', 'edit-address', 'billing', 'shipping', 'payment-methods', 'add-payment-method', 'delete-payment-method', 'set-default-payment-method', 'lost-password', 'customer-logout', 'wc-api', 'wc', 'wc-auth', 'wc-analytics', 'store', 'product', 'product-category', 'product-tag', 'plugins', 'themes', 'uploads' );

	/**
	 * The page's path as it is kept and sent. A path of one of the site's
	 * published pages or posts (public, no password) stays whole, since
	 * anyone can open it. Otherwise only the parts that are the site's own
	 * words stay: WordPress and WooCommerce words (KNOWN_PARTS), the slugs
	 * of the site's public post types and taxonomies, published pages'
	 * slugs, WordPress's own files (wp-login.php, files that exist in
	 * wp-admin and wp-includes, robots.txt…) and sitemaps named after the
	 * site's own content types (SITE_FILES); every other part, which could
	 * be a visitor's name, an order number or a token, becomes [part]. So
	 * /my-account/view-order/4821/ becomes /my-account/view-order/[part]/.
	 * Canary Warden only reloads paths with nothing replaced.
	 *
	 * @param string $path    The page's path (path()).
	 * @param bool   $look_up Whether the site's pages may be looked up (not while out of memory or time).
	 * @return string
	 */
	public static function clean_path( $path, $look_up = true ) {
		$path = (string) $path;

		if ( '' === $path || '/' === $path ) {
			return $path;
		}

		if ( $look_up && self::is_public_page( $path ) ) {
			return substr( $path, 0, 200 );
		}

		$words = $look_up ? self::site_words() : array();
		$parts = explode( '/', $path );
		$seen  = array();

		foreach ( $parts as $index => $part ) {
			$text = strtolower( rawurldecode( $part ) );

			if ( '' === $text ) {
				continue;
			}

			$seen[] = $text;

			$known = in_array( $text, self::KNOWN_PARTS, true )
				|| isset( $words[ $text ] )
				|| self::is_site_file( $seen, $words )
				|| ( $look_up && 1 === preg_match( '/^[a-z][a-z\-]{0,99}$/', $text ) && self::is_published_page_slug( $text ) );

			if ( ! $known ) {
				$parts[ $index ] = '[part]';
			}
		}

		return substr( implode( '/', $parts ), 0, 200 );
	}

	/** WordPress's own files at the site's root. */
	const SITE_FILES = array( 'index.php', 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'wp-signup.php', 'wp-activate.php', 'wp-trackback.php', 'wp-comments-post.php', 'wp-links-opml.php', 'wp-mail.php', 'robots.txt', 'ads.txt', 'app-ads.txt', 'llms.txt', 'favicon.ico', 'sitemap.xml', 'sitemap_index.xml', 'wp-sitemap.xml' );

	/** Content types sitemap plugins name their sitemaps after (post-sitemap.xml). */
	const SITEMAP_TYPES = array( 'post', 'page', 'category', 'post_tag', 'tag', 'author', 'product', 'product_cat', 'product_tag', 'attachment', 'video', 'news', 'image', 'local' );

	/**
	 * Whether the last part of a path is a file of WordPress itself or one
	 * of its sitemaps, never a name someone typed.
	 *
	 * @param string[]            $seen  The path's parts up to this one (decoded, lowercase).
	 * @param array<string, true> $words The site's own slugs (site_words()).
	 * @return bool
	 */
	private static function is_site_file( array $seen, array $words ) {
		$file = end( $seen );

		if ( 1 === count( $seen ) && in_array( $file, self::SITE_FILES, true ) ) {
			return true;
		}

		// A file that really is in wp-admin or wp-includes (admin-ajax.php, network/sites.php…).
		if ( in_array( $seen[0], array( 'wp-admin', 'wp-includes' ), true ) && 1 === preg_match( '/^[a-z0-9_\-]{1,60}\.php$/', $file ) ) {
			$relative = implode( '/', $seen );

			return 1 === preg_match( '#^[a-z0-9_\-/]+\.php$#', $relative ) && is_file( ABSPATH . $relative );
		}

		// wp-sitemap-posts-post-1.xml, post-sitemap2.xml, product-sitemap.xml.
		if ( 1 === count( $seen ) && 1 === preg_match( '/^(?:wp-sitemap-(?:(?:posts|taxonomies)-(?P<wp>[a-z0-9_\-]+?)|users)-\d+|(?P<plugin>[a-z0-9_]+)-sitemap\d*)\.xml$/', $file, $match ) ) {
			$type = ! empty( $match['wp'] ) ? $match['wp'] : ( ! empty( $match['plugin'] ) ? $match['plugin'] : 'author' );

			return in_array( $type, self::SITEMAP_TYPES, true ) || isset( $words[ $type ] );
		}

		return false;
	}

	/**
	 * Whether a path is exactly the address of a published, public post or
	 * page without a password (not an address under it, such as an order
	 * page under My account).
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_public_page( $path ) {
		try {
			if ( ! function_exists( 'url_to_postid' ) || ! isset( $GLOBALS['wp_rewrite'] ) || ! is_object( $GLOBALS['wp_rewrite'] ) ) {
				return false;
			}

			$origin = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url() );
			$id     = url_to_postid( $origin . $path );
			$post   = $id > 0 ? get_post( $id ) : null;

			if ( ! $post || 'publish' !== $post->post_status || '' !== (string) $post->post_password || ! is_post_type_viewable( $post->post_type ) ) {
				return false;
			}

			$permalink = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );

			return strtolower( untrailingslashit( rawurldecode( $permalink ) ) ) === strtolower( untrailingslashit( rawurldecode( $path ) ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Slugs the site itself uses in its addresses: its public post types'
	 * and taxonomies' (product, product-category, events…).
	 *
	 * @return array<string, true>
	 */
	private static function site_words() {
		$words = array();

		try {
			if ( ! function_exists( 'get_post_types' ) ) {
				return $words;
			}

			$types = array_merge( get_post_types( array( 'public' => true ), 'objects' ), get_taxonomies( array( 'public' => true ), 'objects' ) );

			foreach ( $types as $type ) {
				if ( is_array( $type->rewrite ) && isset( $type->rewrite['slug'] ) ) {
					foreach ( explode( '/', (string) $type->rewrite['slug'] ) as $slug ) {
						if ( '' !== $slug && false === strpos( $slug, '%' ) ) {
							$words[ strtolower( $slug ) ] = true;
						}
					}
				}

				if ( isset( $type->has_archive ) && is_string( $type->has_archive ) && '' !== $type->has_archive ) {
					$words[ strtolower( $type->has_archive ) ] = true;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return $words;
	}

	/**
	 * Whether a published, public page without a password has this slug.
	 *
	 * @param string $slug Path part.
	 * @return bool
	 */
	private static function is_published_page_slug( $slug ) {
		try {
			if ( ! function_exists( 'get_posts' ) ) {
				return false;
			}

			$pages = get_posts(
				array(
					'name'           => $slug,
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'has_password'   => false,
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);

			return array() !== $pages;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * @param string $file Absolute path.
	 * @return string Path relative to the WordPress folder.
	 */
	private static function relative( $file ) {
		$file    = self::normalize( $file );
		$abspath = self::normalize( ABSPATH );

		return 0 === strpos( $file, $abspath ) ? substr( $file, strlen( $abspath ) ) : basename( $file );
	}

	/**
	 * The page's path, without the query string (it may hold personal data).
	 *
	 * @return string
	 */
	private static function path() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return '';
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		// Only the characters a URL path may hold (percent-encoded ones stay encoded).
		return substr( (string) preg_replace( '#[^A-Za-z0-9\-._~!$&\'()*+,;=:@/%]#', '', $path ), 0, 200 );
	}

	/**
	 * What kind of request failed: front, admin, ajax, rest, cron or cli.
	 *
	 * @return string
	 */
	private static function context() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		return function_exists( 'is_admin' ) && is_admin() ? 'admin' : 'front';
	}

	/**
	 * @param string $path File path.
	 * @return string With forward slashes.
	 */
	private static function normalize( $path ) {
		return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
	}
}
