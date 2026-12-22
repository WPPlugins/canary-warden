<?php
/**
 * What changes while Canary Warden's signed test submission runs, and
 * only then (never for real visitors):
 *
 * - no email leaves the site: wp_mail is short-circuited (pre_wp_mail) and
 *   reported as "would have been sent", so tests cost the site nothing;
 * - form plugins' add-on feeds and integrations (CRM, Zapier, payments,
 *   webhooks, storage add-ons…) are skipped and reported;
 * - captcha and spam checks pass for our request.
 *
 * Your own code can skip work for test submissions:
 *     if ( function_exists( 'canary_warden_is_test_submission' ) && canary_warden_is_test_submission() ) { return; }
 * or hook the `canary_warden_test_submission_start` action.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Test_Mode {

	/** Test values every form adapter uses. */
	const TEXT      = 'Canary Warden test';
	const PARAGRAPH = 'Test submission from Canary Warden, which checks that this form works. It is deleted right away and sends no email.';

	/** @var bool */
	private static $active = false;

	/** @var array<string, WP_Hook> Hooks taken away during the test, to put back after. */
	private static $muted = array();

	/** @var array<int, array<string, mixed>> Notifications the form plugin wanted to send. */
	public static $notifications = array();

	/** @var int Other emails something tried to send during the test. */
	public static $other_emails = 0;

	/** @var array<int, array{addon: string, name: string}> */
	public static $skipped_feeds = array();

	/** @var bool Whether a spam check flagged the test (and was overruled). */
	public static $spam_overruled = false;

	public static function is_active() {
		return self::$active;
	}

	public static function start() {
		self::$active         = true;
		self::$notifications  = array();
		self::$other_emails   = 0;
		self::$skipped_feeds  = array();
		self::$spam_overruled = false;

		// Ours only: a mailer plugin that sends from pre_wp_mail itself would
		// otherwise send before our filter runs. A plugin that replaces
		// wp_mail() entirely without applying pre_wp_mail can't be stopped
		// here; the form adapters hold their notifications before wp_mail.
		self::mute_hooks( array( 'pre_wp_mail' ), array(), false, false );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'block_mail' ), 10 );

		/**
		 * A Canary Warden test submission is about to run.
		 */
		do_action( 'canary_warden_test_submission_start' );
	}

	public static function stop() {
		remove_filter( 'pre_wp_mail', array( __CLASS__, 'block_mail' ), 10 );
		self::restore_hooks();
		self::$active = false;

		do_action( 'canary_warden_test_submission_end' );
	}

	/**
	 * Pretends the email went out. Mails the form plugin already reported
	 * as notifications are aborted before reaching here; anything else is
	 * counted.
	 *
	 * @param null|bool $return Short-circuit value.
	 * @return bool
	 */
	public static function block_mail( $return ) {
		if ( ! self::$active ) {
			return $return;
		}

		self::$other_emails++;

		return true;
	}

	/**
	 * Notes a notification and its recipients (counted, never sent back).
	 *
	 * @param string $name Notification name.
	 * @param string $to   Comma-separated recipients.
	 */
	public static function record_notification( $name, $to ) {
		$addresses = array_filter( array_map( 'trim', explode( ',', (string) $to ) ) );
		$valid     = array_filter( $addresses, 'is_email' );

		self::$notifications[] = array(
			'name'             => (string) $name,
			'recipients'       => count( $addresses ),
			'valid_recipients' => count( $valid ),
		);
	}

	/**
	 * An address on Canary Warden's own domain: some form plugins reject
	 * example.com (and nothing is ever sent to it anyway).
	 */
	public static function email() {
		$connection = Canary_Warden_Connection::get();
		$host       = null !== $connection ? (string) wp_parse_url( $connection['app'], PHP_URL_HOST ) : '';

		return 'form-test@' . ( false !== strpos( $host, '.' ) ? $host : 'canarywarden.com' );
	}

	/**
	 * Takes every callback off these hooks until restore_hooks(), reporting
	 * other plugins' ones as skipped integrations (CRM, newsletter, storage
	 * add-ons…). The form plugin's own callbacks (its counters, caches,
	 * bundled modules) and Canary Warden's are taken off silently.
	 *
	 * With $keep_own, the form plugin's own callbacks stay on (when the
	 * form plugin itself does needed work there, such as processing its
	 * add-on feeds, which are held and reported elsewhere).
	 *
	 * @param array<int, string> $hooks      Hook names.
	 * @param array<int, string> $own_addons Plugin folders of the form plugin itself.
	 * @param bool               $keep_own   Keep the form plugin's own callbacks.
	 * @param bool               $report     Report other plugins' callbacks as skipped.
	 */
	public static function mute_hooks( $hooks, $own_addons = array(), $keep_own = false, $report = true ) {
		global $wp_filter;

		foreach ( $hooks as $hook ) {
			if ( isset( self::$muted[ $hook ] ) || empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}

			$kept = new WP_Hook();

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$described = self::describe_callback( $callback['function'] );
					$is_own    = null === $described || in_array( $described['addon'], $own_addons, true );

					if ( $keep_own && null !== $described && $is_own ) {
						$kept->add_filter( $hook, $callback['function'], $priority, $callback['accepted_args'] );
					} elseif ( $report && ! $is_own ) {
						self::record_feed( $described['addon'], $described['name'] );
					}
				}
			}

			self::$muted[ $hook ] = $wp_filter[ $hook ];

			if ( $keep_own ) {
				$wp_filter[ $hook ] = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back in restore_hooks().
			} else {
				unset( $wp_filter[ $hook ] );
			}
		}
	}

	public static function restore_hooks() {
		global $wp_filter;

		foreach ( self::$muted as $hook => $wp_hook ) {
			$wp_filter[ $hook ] = $wp_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		self::$muted = array();
	}

	/**
	 * Which plugin (or theme) a callback comes from, and its name. Null for
	 * Canary Warden's own.
	 *
	 * @param callable $callback Callback.
	 * @return array{addon: string, name: string}|null
	 */
	private static function describe_callback( $callback ) {
		try {
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class      = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$name       = $class . '::' . $callback[1];
				$reflection = new ReflectionMethod( $class, (string) $callback[1] );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$name       = $callback;
				$reflection = new ReflectionMethod( $callback );
			} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
				$name       = is_string( $callback ) ? $callback : 'closure';
				$reflection = new ReflectionFunction( $callback );
			} else {
				return array(
					'addon' => '',
					'name'  => is_object( $callback ) ? get_class( $callback ) : 'callback',
				);
			}

			$file = wp_normalize_path( (string) $reflection->getFileName() );
		} catch ( ReflectionException $e ) {
			return array(
				'addon' => '',
				'name'  => isset( $name ) ? $name : 'callback',
			);
		}

		if ( 0 === strpos( $file, wp_normalize_path( dirname( CANARY_WARDEN_FILE ) ) . '/' ) ) {
			return null;
		}

		$addon = '';

		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root() ) as $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );

			if ( 0 === strpos( $file, $root ) ) {
				$parts = explode( '/', substr( $file, strlen( $root ) ) );
				$addon = preg_replace( '/\.php$/', '', $parts[0] );
				break;
			}
		}

		return array(
			'addon' => (string) $addon,
			'name'  => $name,
		);
	}

	public static function record_feed( $addon, $name ) {
		self::$skipped_feeds[] = array(
			'addon' => (string) $addon,
			'name'  => (string) $name,
		);
	}
}

/**
 * Whether a Canary Warden test submission is running right now.
 */
function canary_warden_is_test_submission() {
	return Canary_Warden_Test_Mode::is_active();
}
