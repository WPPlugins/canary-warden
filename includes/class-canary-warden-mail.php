<?php
/**
 * Whether a notification email really left the site, whatever wp_mail()
 * answered, and which plugin (if any) replaces wp_mail().
 *
 * Some mail plugins replace wp_mail() and, when their service refuses an
 * email, send it through WordPress's own mailer (PHPMailer) instead but
 * still answer "failed" (wpMandrill 1.33 does this whenever Mandrill
 * rejects a message). Form plugins then report a failed notification
 * although it was delivered. So around each notification we watch the
 * PHPMailer send: prepared (phpmailer_init) and finished without an error
 * means it left the site, reported here as a fallback: the mail plugin's
 * service refused it and WordPress sent it itself.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Mail {

	/** @var object|null The PHPMailer instance prepared since begin(). */
	private static $mailer = null;

	public static function boot() {
		add_action( 'phpmailer_init', array( __CLASS__, 'note_send' ), PHP_INT_MAX );
	}

	/**
	 * Starts watching one email (call before it is handed to wp_mail()).
	 */
	public static function begin() {
		self::$mailer = null;
	}

	/**
	 * @param object $phpmailer PHPMailer about to send.
	 */
	public static function note_send( $phpmailer ) {
		self::$mailer = is_object( $phpmailer ) ? $phpmailer : null;
	}

	/**
	 * Whether WordPress's own mailer sent the email watched since begin()
	 * without an error (PHPMailer resets its error count for every send).
	 *
	 * @return bool
	 */
	public static function sent_by_wordpress() {
		$mailer = self::$mailer;
		self::$mailer = null;

		return null !== $mailer && method_exists( $mailer, 'isError' ) && ! $mailer->isError();
	}

	/**
	 * The plugin that replaces wp_mail() ("wpmandrill", "post-smtp"…), or
	 * "mu:{file}" / "other" when it isn't a regular plugin; null when
	 * WordPress's own wp_mail() is used.
	 *
	 * @return string|null
	 */
	public static function replaced_by() {
		if ( ! function_exists( 'wp_mail' ) ) {
			return null;
		}

		try {
			$file = ( new ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( ReflectionException $e ) {
			return null;
		}

		$file = wp_normalize_path( (string) $file );

		if ( wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' ) === $file ) {
			return null;
		}

		foreach ( array( '' => WP_PLUGIN_DIR, 'mu:' => WPMU_PLUGIN_DIR ) as $prefix => $dir ) {
			$dir = trailingslashit( wp_normalize_path( $dir ) );

			if ( 0 === strpos( $file, $dir ) ) {
				$slug = strtok( substr( $file, strlen( $dir ) ), '/' );

				return 1 === preg_match( '/^[A-Za-z0-9._-]{1,60}$/', (string) $slug ) ? $prefix . strtolower( (string) $slug ) : 'other';
			}
		}

		return 'other';
	}
}
