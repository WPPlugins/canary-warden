<?php
/**
 * Test submissions and real-traffic counters for Contact Form 7.
 *
 * A test fills every field with a plausible value and submits through
 * WPCF7_ContactForm::submit() (CF7's own validation, as for a visitor).
 * Spam checks (Akismet, Turnstile, reCAPTCHA…) are skipped for our request
 * only, no mail is built or sent (the notifications that would have gone
 * out are reported), and everything hooked to the submission afterwards
 * is skipped: CF7's own modules (Flamingo storage, Brevo, Stripe) silently,
 * other plugins' integrations (CRM add-ons…) reported. CF7
 * keeps no entries of its own, so there is nothing to delete.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Contact_Form_7 {

	/** Hooks that run integrations after a valid submission. */
	const MUTED_HOOKS = array( 'wpcf7_before_send_mail', 'wpcf7_mail_sent', 'wpcf7_mail_failed', 'wpcf7_submit' );

	public static function is_available() {
		return class_exists( 'WPCF7_ContactForm' ) && class_exists( 'WPCF7_Submission' );
	}

	/**
	 * Counts what real visitors do (Canary_Warden_Stats), per form key
	 * "cf7:{id}" like the app's.
	 */
	public static function count_traffic() {
		add_action( 'wpcf7_submit', array( __CLASS__, 'count_submission' ), 10, 2 );
		add_action( 'wpcf7_before_send_mail', array( 'Canary_Warden_Mail', 'begin' ), PHP_INT_MAX, 0 );
	}

	/**
	 * @param WPCF7_ContactForm    $contact_form Form.
	 * @param array<string, mixed> $result       Submission result.
	 */
	public static function count_submission( $contact_form, $result ) {
		$key    = 'cf7:' . absint( $contact_form->id() );
		$status = isset( $result['status'] ) ? (string) $result['status'] : '';
		$mails  = empty( $result['demo_mode'] ) && ! $contact_form->is_true( 'skip_mail' );

		switch ( $status ) {
			case 'mail_sent':
				Canary_Warden_Stats::count( $key, 'submissions' );

				if ( $mails ) {
					Canary_Warden_Stats::count( $key, 'notifications_sent' );
				}
				break;

			case 'mail_failed':
				Canary_Warden_Stats::count( $key, 'submissions' );

				// Refused by the mail plugin's service, sent by WordPress itself.
				if ( Canary_Warden_Mail::sent_by_wordpress() ) {
					Canary_Warden_Stats::count( $key, 'notifications_sent' );
					Canary_Warden_Stats::count( $key, 'notifications_fallback' );
				} else {
					Canary_Warden_Stats::count( $key, 'notifications_failed' );
				}
				break;

			case 'spam':
				// Counted like Gravity Forms does: a captcha refusal is a
				// refused attempt, not spam that got in.
				if ( self::captcha_refused() ) {
					Canary_Warden_Stats::count( $key, 'validation_failed' );
					Canary_Warden_Stats::count( $key, 'captcha_failed' );
				} else {
					Canary_Warden_Stats::count( $key, 'spam' );
				}
				break;

			case 'validation_failed':
			case 'acceptance_missing':
				Canary_Warden_Stats::count( $key, 'validation_failed' );
				break;
		}
	}

	/**
	 * Whether a captcha (Turnstile, reCAPTCHA, hCaptcha add-ons) is among
	 * the reasons CF7 called the submission spam.
	 */
	private static function captcha_refused() {
		$submission = WPCF7_Submission::get_instance();

		if ( ! $submission ) {
			return false;
		}

		foreach ( (array) $submission->get_spam_log() as $log ) {
			$agent = isset( $log['agent'] ) ? strtolower( (string) $log['agent'] ) : '';

			if ( false !== strpos( $agent, 'captcha' ) || 'turnstile' === $agent ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param int $form_id Contact form (post) ID.
	 * @return array<string, mixed>
	 */
	public static function test( $form_id ) {
		$form = WPCF7_ContactForm::get_instance( $form_id );

		if ( ! $form ) {
			return self::result( 'not_found', null );
		}

		$base = array(
			'form_title'    => (string) $form->title(),
			'keeps_entries' => false,
		);

		$values = array();

		foreach ( $form->scan_form_tags() as $tag ) {
			if ( 'stripe' === $tag->basetype ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'payment' ) );
			}

			$filled = self::fill( $tag );

			if ( false === $filled ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'field', 'field' => (string) $tag->name ) );
			}

			$values = array_merge( $values, $filled );
		}

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$_POST      = array_merge(
			array(
				'_wpcf7'                => (string) $form_id,
				'_wpcf7_version'        => defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : '',
				'_wpcf7_locale'         => (string) $form->locale(),
				'_wpcf7_unit_tag'       => 'wpcf7-f' . $form_id . '-canary-warden',
				'_wpcf7_container_post' => '0',
			),
			$values
		);

		$started = microtime( true );

		try {
			add_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX );
			add_filter( 'wpcf7_skip_mail', array( __CLASS__, 'hold_mail' ), PHP_INT_MAX, 2 );
			Canary_Warden_Test_Mode::start();
			Canary_Warden_Test_Mode::mute_hooks( self::MUTED_HOOKS, array( 'contact-form-7' ) );

			$submitted = $form->submit();
		} catch ( Throwable $e ) {
			$submitted = array(
				'status'  => 'exception',
				'message' => get_class( $e ) . ': ' . Canary_Warden_Errors::clean_message( $e->getMessage() ),
			);
		} finally {
			Canary_Warden_Test_Mode::stop();
			remove_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX );
			remove_filter( 'wpcf7_skip_mail', array( __CLASS__, 'hold_mail' ), PHP_INT_MAX );
			$_POST = $saved_post;
		}

		$report = array_merge(
			$base,
			array(
				'duration_ms'    => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'notifications'  => Canary_Warden_Test_Mode::$notifications,
				'other_emails'   => Canary_Warden_Test_Mode::$other_emails,
				'skipped_feeds'  => Canary_Warden_Test_Mode::$skipped_feeds,
				'spam_overruled' => false,
			)
		);

		$status  = isset( $submitted['status'] ) ? (string) $submitted['status'] : '';
		$message = isset( $submitted['message'] ) ? wp_strip_all_tags( (string) $submitted['message'] ) : null;

		switch ( $status ) {
			case 'mail_sent':
				$note = ! empty( $submitted['demo_mode'] ) ? __( 'The form is in demo mode: it never sends email.', 'canary-warden' ) : null;

				return array_merge( self::result( 'submitted', $note ), $report );

			case 'validation_failed':
			case 'acceptance_missing':
				$messages = array();

				foreach ( (array) ( isset( $submitted['invalid_fields'] ) ? $submitted['invalid_fields'] : array() ) as $name => $field ) {
					$messages[] = array(
						'field'   => (string) $name,
						'message' => Canary_Warden_Errors::clean_message( wp_strip_all_tags( (string) ( is_array( $field ) && isset( $field['reason'] ) ? $field['reason'] : '' ) ) ),
					);
				}

				$first = isset( $messages[0] ) ? $messages[0]['field'] . ': ' . $messages[0]['message'] : $message;

				return array_merge( self::result( 'invalid', $first ), $report, array( 'validation' => $messages ) );

			case 'spam':
				return array_merge( self::result( 'spam', $message ), $report );

			case 'aborted':
			case 'error':
				// "error" = only for logged-in users (subscribers_only).
				return array_merge( self::result( 'rejected', $message ), $report );

			default:
				return array_merge( self::result( 'error', '' !== (string) $message ? $message : $status ), $report );
		}
	}

	/**
	 * Instead of sending: notes the notifications CF7 would send (Mail, and
	 * Mail (2) when it's on) with their recipients counted, then tells CF7
	 * to skip mail. A form set to skip mail (demo mode) sends nothing.
	 *
	 * @param bool              $skip         Whether CF7 already skips mail.
	 * @param WPCF7_ContactForm $contact_form Form.
	 * @return bool
	 */
	public static function hold_mail( $skip, $contact_form ) {
		if ( $skip ) {
			return true;
		}

		$templates = array( 'Mail' => $contact_form->prop( 'mail' ) );
		$mail_2    = $contact_form->prop( 'mail_2' );

		if ( is_array( $mail_2 ) && ! empty( $mail_2['active'] ) ) {
			$templates['Mail (2)'] = $mail_2;
		}

		foreach ( $templates as $name => $template ) {
			$recipient = is_array( $template ) && isset( $template['recipient'] ) ? (string) $template['recipient'] : '';

			Canary_Warden_Test_Mode::record_notification( $name, wpcf7_mail_replace_tags( $recipient, array( 'html' => false ) ) );
		}

		return true;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function result( $result, $message ) {
		return array(
			'result'  => $result,
			'message' => null !== $message ? Canary_Warden_Errors::clean_message( wp_strip_all_tags( (string) $message ) ) : null,
		);
	}

	/**
	 * The posted value(s) for one form tag. Empty when it takes none (or an
	 * optional one we leave blank); false when it's required and we can't
	 * fill it (file uploads, quizzes, image captchas).
	 *
	 * @param WPCF7_FormTag $tag Form tag.
	 * @return array<string, mixed>|false
	 */
	private static function fill( $tag ) {
		$name     = (string) $tag->name;
		$required = $tag->is_required();

		if ( '' === $name || in_array( $tag->basetype, array( 'submit', 'hidden', 'response' ), true ) ) {
			return array();
		}

		// Always required, and only a person can answer them.
		if ( in_array( $tag->basetype, array( 'quiz', 'captchar' ), true ) ) {
			return false;
		}

		if ( 'captchac' === $tag->basetype ) {
			return array();
		}

		if ( 'file' === $tag->basetype ) {
			return $required ? false : array();
		}

		switch ( $tag->basetype ) {
			case 'email':
				return array( $name => Canary_Warden_Test_Mode::email() );

			case 'url':
				return array( $name => 'https://example.com' );

			case 'tel':
				return array( $name => '+1 555 555 0100' );

			case 'number':
			case 'range':
				$min = $tag->get_option( 'min', 'signed_num', true );

				return array( $name => false !== $min && '' !== $min ? (string) $min : '1' );

			case 'date':
				$min   = $tag->get_date_option( 'min' );
				$today = gmdate( 'Y-m-d' );

				return array( $name => $min && $min > $today ? $min : $today );

			case 'textarea':
				return array( $name => self::limit( Canary_Warden_Test_Mode::PARAGRAPH, $tag ) );

			case 'select':
			case 'radio':
			case 'checkbox':
				$choice = self::first_choice( $tag );

				if ( null === $choice ) {
					return array();
				}

				return array( $name => 'radio' === $tag->basetype || ( 'select' === $tag->basetype && ! $tag->has_option( 'multiple' ) ) ? $choice : array( $choice ) );

			case 'acceptance':
				return array( $name => '1' );

			case 'text':
				return array( $name => self::limit( Canary_Warden_Test_Mode::TEXT, $tag ) );

			default:
				// Fields from other plugins: a short text if it must have a value.
				return $required ? array( $name => self::limit( Canary_Warden_Test_Mode::TEXT, $tag ) ) : array();
		}
	}

	/**
	 * The first option's value (with pipes, what the visitor picks).
	 */
	private static function first_choice( $tag ) {
		$values = array_merge( (array) $tag->values, (array) $tag->get_data_option() );

		foreach ( $values as $value ) {
			if ( '' !== (string) $value ) {
				return (string) $value;
			}
		}

		return null;
	}

	private static function limit( $value, $tag ) {
		$max = (int) $tag->get_maxlength_option();
		$min = (int) $tag->get_minlength_option();

		if ( $min > mb_strlen( $value ) ) {
			$value = str_pad( $value, $min, '.' );
		}

		return $max > 0 ? mb_substr( $value, 0, $max ) : $value;
	}
}
