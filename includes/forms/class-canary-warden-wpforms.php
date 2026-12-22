<?php
/**
 * Test submissions and real-traffic counters for WPForms (Lite and Pro).
 *
 * A test fills every field with a plausible value and runs WPForms' own
 * processing (wpforms()->obj( 'process' )->process(), validation and
 * formatting as for a visitor). For our request only: the captcha, the
 * anti-spam token and honeypots are bypassed through WPForms' own filters,
 * notifications are noted instead of sent, and everything hooked to the
 * saved entry afterwards is skipped: WPForms' own (bundled providers, Lite
 * Connect backups, entry counters) silently, add-ons and other plugins'
 * integrations reported. WPForms Lite keeps no
 * entries; a Pro entry is deleted.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_WPForms {

	/** Fields that take payments: such forms are never submitted. */
	const PAYMENT_FIELDS = array( 'credit-card', 'stripe-credit-card', 'paypal-commerce', 'square', 'authorize_net' );

	/** Layout and content fields that take no value. */
	const NO_VALUE_FIELDS = array( 'hidden', 'html', 'divider', 'pagebreak', 'content', 'entry-preview', 'layout', 'repeater', 'internal-information' );

	public static function is_available() {
		return function_exists( 'wpforms' ) && class_exists( 'WPForms_Process' );
	}

	/**
	 * Counts what real visitors do (Canary_Warden_Stats), per form key
	 * "wpforms:{id}" like the app's. Notifications aren't counted per
	 * form: WPForms sends them later from a background task (failures still
	 * show in the site-wide emails_failed count).
	 */
	public static function count_traffic() {
		add_action( 'wpforms_process_complete', array( __CLASS__, 'count_submission' ), 10, 4 );
		add_action( 'wpforms_process_after', array( __CLASS__, 'count_refusal' ), 10, 3 );
	}

	public static function count_submission( $fields, $entry, $form_data, $entry_id ) {
		if ( ! empty( $form_data['id'] ) ) {
			Canary_Warden_Stats::count( 'wpforms:' . absint( $form_data['id'] ), 'submissions' );
		}
	}

	/**
	 * After a visitor's submission was processed: spam, captcha refusals and
	 * validation errors (WPForms puts captcha errors under "recaptcha", for
	 * every captcha provider).
	 */
	public static function count_refusal( $fields, $entry_id, $form_data ) {
		$form_id = is_array( $form_data ) && ! empty( $form_data['id'] ) ? absint( $form_data['id'] ) : 0;
		$process = $form_id ? wpforms()->obj( 'process' ) : null;

		if ( ! $process ) {
			return;
		}

		$key     = 'wpforms:' . $form_id;
		$errors  = isset( $process->errors[ $form_id ] ) ? (array) $process->errors[ $form_id ] : array();
		$captcha = ! empty( $errors['recaptcha'] );

		// Counted like Gravity Forms does: a captcha refusal is a refused
		// attempt (validation_failed and captcha_failed), not spam.
		if ( $captcha ) {
			Canary_Warden_Stats::count( $key, 'validation_failed' );
			Canary_Warden_Stats::count( $key, 'captcha_failed' );
		} elseif ( ! empty( $process->spam_reason ) ) {
			Canary_Warden_Stats::count( $key, 'spam' );
		} elseif ( $errors ) {
			Canary_Warden_Stats::count( $key, 'validation_failed' );
		}
	}

	/**
	 * @param int $form_id WPForms form (post) ID.
	 * @return array<string, mixed>
	 */
	public static function test( $form_id ) {
		$post = wpforms()->obj( 'form' )->get( $form_id );

		if ( ! $post || 'wpforms' !== $post->post_type ) {
			return self::result( 'not_found', null );
		}

		$form_data = wpforms_decode( $post->post_content );
		$form_data = is_array( $form_data ) ? $form_data : array();
		$base      = array(
			'form_title'    => isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : (string) $post->post_title,
			'keeps_entries' => wpforms()->is_pro() && empty( $form_data['settings']['disable_entries'] ),
		);

		if ( 'publish' !== $post->post_status ) {
			return array_merge( self::result( 'rejected', __( 'The form is not published.', 'canary-warden' ) ), $base );
		}

		$values = array();

		foreach ( (array) ( isset( $form_data['fields'] ) ? $form_data['fields'] : array() ) as $field ) {
			$type = isset( $field['type'] ) ? (string) $field['type'] : '';

			if ( 0 === strpos( $type, 'payment-' ) || in_array( $type, self::PAYMENT_FIELDS, true ) ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'payment' ) );
			}

			$filled = self::fill( $field );

			if ( false === $filled ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'field', 'field' => self::label( $field ) ) );
			}

			if ( null !== $filled ) {
				$values[ $field['id'] ] = $filled;
			}
		}

		$entry = array(
			'id'      => (string) $form_id,
			'fields'  => $values,
			'author'  => '0',
			'post_id' => '0',
		);

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		// Forms set to submit by AJAX only accept WPForms' AJAX action.
		$_POST = array(
			'action'  => 'wpforms_submit',
			'wpforms' => $entry,
		);

		$process   = wpforms()->obj( 'process' );
		$started   = microtime( true );
		$exception = null;

		// If anything ends the request during the test (exit, wp_die()), still
		// delete the test entry and leave test mode when PHP shuts down.
		register_shutdown_function(
			static function () use ( $process ) {
				if ( ! Canary_Warden_Test_Mode::is_active() ) {
					return;
				}

				Canary_Warden_Test_Mode::stop();
				self::remove_test_hooks();
				self::delete_entry( (int) $process->entry_id );
			}
		);

		try {
			self::add_test_hooks();
			Canary_Warden_Test_Mode::start();
			Canary_Warden_Test_Mode::mute_hooks( array( 'wpforms_process_entry_saved', 'wpforms_process_complete', 'wpforms_process_complete_' . $form_id ), array( 'wpforms-lite', 'wpforms' ) );
			// WPForms Pro saves the entry here: keep WPForms' own, mute other plugins'.
			Canary_Warden_Test_Mode::mute_hooks( array( 'wpforms_process_entry_save' ), array( 'wpforms-lite', 'wpforms' ), true );

			$process->process( $entry );
		} catch ( Throwable $e ) {
			$exception = get_class( $e ) . ': ' . Canary_Warden_Errors::clean_message( $e->getMessage() );
		} finally {
			Canary_Warden_Test_Mode::stop();
			self::remove_test_hooks();
			$_POST = $saved_post;
		}

		// Delete the entry first, whatever happened after it was saved.
		$entry_id = (int) $process->entry_id;
		$deleted  = self::delete_entry( $entry_id );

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

		if ( null !== $exception ) {
			return array_merge( self::result( 'error', $exception ), $report );
		}

		$errors = isset( $process->errors[ $form_id ] ) ? (array) $process->errors[ $form_id ] : array();

		if ( $errors ) {
			$fields   = isset( $form_data['fields'] ) ? (array) $form_data['fields'] : array();
			$messages = array();
			$general  = array();

			foreach ( $errors as $field_id => $error ) {
				if ( ! isset( $fields[ $field_id ] ) ) {
					$general[] = wp_strip_all_tags( is_array( $error ) ? implode( ' ', $error ) : (string) $error );
					continue;
				}

				$messages[] = array(
					'field'   => self::label( $fields[ $field_id ] ),
					'message' => Canary_Warden_Errors::clean_message( wp_strip_all_tags( is_array( $error ) ? implode( ' ', array_map( 'strval', $error ) ) : (string) $error ) ),
				);
			}

			if ( ! $messages ) {
				// Form-level only: closed, not published, a broken setup.
				return array_merge( self::result( 'rejected', implode( ' ', array_filter( $general ) ) ), $report );
			}

			return array_merge( self::result( 'invalid', $messages[0]['field'] . ': ' . $messages[0]['message'] ), $report, array( 'validation' => $messages ) );
		}

		return array_merge(
			self::result( 'submitted', null ),
			$report,
			array(
				'entry_saved'   => $entry_id > 0,
				'entry_deleted' => $deleted,
			)
		);
	}

	/**
	 * Deletes the test's entry (WPForms Pro keeps entries).
	 *
	 * @param int $entry_id Entry ID, 0 when none was saved.
	 * @return bool Whether it was deleted.
	 */
	private static function delete_entry( $entry_id ) {
		if ( $entry_id <= 0 ) {
			return false;
		}

		$entries = wpforms()->obj( 'entry' );

		return $entries && method_exists( $entries, 'delete' ) && false !== $entries->delete( $entry_id, array( 'cap' => false ) );
	}

	/**
	 * The test's confirmation is always a message: a "Go to URL" or "Show
	 * page" confirmation would redirect and end the request (WPForms calls
	 * exit) before the test entry is deleted.
	 *
	 * @param array $form_data Form data.
	 * @return array
	 */
	public static function message_confirmation( $form_data ) {
		if ( ! is_array( $form_data ) || ! isset( $form_data['settings'] ) || ! is_array( $form_data['settings'] ) ) {
			return $form_data;
		}

		$form_data['settings']['confirmation_type'] = 'message';

		if ( isset( $form_data['settings']['confirmations'] ) && is_array( $form_data['settings']['confirmations'] ) ) {
			$form_data['settings']['confirmations'] = self::message_confirmations( $form_data['settings']['confirmations'] );
		}

		return $form_data;
	}

	/**
	 * @param array $confirmations WPForms confirmations.
	 * @return array All of them messages.
	 */
	public static function message_confirmations( $confirmations ) {
		foreach ( (array) $confirmations as $id => $confirmation ) {
			if ( is_array( $confirmation ) ) {
				$confirmations[ $id ]['type'] = 'message';
			}
		}

		return (array) $confirmations;
	}

	private static function add_test_hooks() {
		add_filter( 'wpforms_process_before_form_data', array( __CLASS__, 'message_confirmation' ), PHP_INT_MAX );
		add_filter( 'wpforms_process_entry_confirmation_redirect_confirmations', array( __CLASS__, 'message_confirmations' ), PHP_INT_MAX );
		add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		add_filter( 'wpforms_process_bypass_captcha', '__return_true', PHP_INT_MAX );
		add_filter( 'wpforms_process_antispam', '__return_true', PHP_INT_MAX );
		add_filter( 'wpforms_process_anti_spam_honeypot_bypass', '__return_true', PHP_INT_MAX );
		add_filter( 'wpforms_process_anti_spam_direct_post_bypass', '__return_true', PHP_INT_MAX );
		add_filter( 'wpforms_entry_email_process', array( __CLASS__, 'hold_notification' ), PHP_INT_MAX, 5 );
	}

	private static function remove_test_hooks() {
		remove_filter( 'wpforms_process_before_form_data', array( __CLASS__, 'message_confirmation' ), PHP_INT_MAX );
		remove_filter( 'wpforms_process_entry_confirmation_redirect_confirmations', array( __CLASS__, 'message_confirmations' ), PHP_INT_MAX );
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wpforms_process_bypass_captcha', '__return_true', PHP_INT_MAX );
		remove_filter( 'wpforms_process_antispam', '__return_true', PHP_INT_MAX );
		remove_filter( 'wpforms_process_anti_spam_honeypot_bypass', '__return_true', PHP_INT_MAX );
		remove_filter( 'wpforms_process_anti_spam_direct_post_bypass', '__return_true', PHP_INT_MAX );
		remove_filter( 'wpforms_entry_email_process', array( __CLASS__, 'hold_notification' ), PHP_INT_MAX );
	}

	/**
	 * Notes a notification WPForms is about to send (its recipients
	 * resolved like WPForms does) and tells WPForms not to send it.
	 *
	 * @return bool
	 */
	public static function hold_notification( $process_email, $fields, $form_data, $notification_id, $context ) {
		if ( ! $process_email ) {
			return false;
		}

		$notification = isset( $form_data['settings']['notifications'][ $notification_id ] )
			? (array) $form_data['settings']['notifications'][ $notification_id ]
			: array( 'email' => isset( $form_data['settings']['notification_email'] ) ? $form_data['settings']['notification_email'] : '' );

		$to   = wpforms_process_smart_tags( (string) ( isset( $notification['email'] ) ? $notification['email'] : '' ), $form_data, $fields, 0, 'notification-send-to-email' );
		$name = ! empty( $notification['notification_name'] ) ? (string) $notification['notification_name'] : __( 'Default Notification', 'canary-warden' );

		Canary_Warden_Test_Mode::record_notification( $name, $to );

		return false;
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

	private static function label( $field ) {
		$label = isset( $field['label'] ) ? trim( wp_strip_all_tags( (string) $field['label'] ) ) : '';

		return '' !== $label ? $label : '#' . ( isset( $field['id'] ) ? $field['id'] : '?' );
	}

	/**
	 * The submitted value for one field, shaped like WPForms' own form posts
	 * it. Null when it takes none (or an optional one we leave blank); false
	 * when it's required and we can't fill it.
	 *
	 * @param array<string, mixed> $field Field settings.
	 * @return mixed
	 */
	private static function fill( $field ) {
		$type     = isset( $field['type'] ) ? (string) $field['type'] : '';
		$required = ! empty( $field['required'] );

		if ( in_array( $type, self::NO_VALUE_FIELDS, true ) ) {
			return null;
		}

		if ( in_array( $type, array( 'file-upload', 'signature', 'camera', 'captcha', 'likert_scale' ), true ) ) {
			return $required ? false : null;
		}

		switch ( $type ) {
			case 'name':
				$format = isset( $field['format'] ) ? $field['format'] : 'first-last';

				if ( 'simple' === $format ) {
					return 'Canary Test';
				}

				return 'first-middle-last' === $format
					? array( 'first' => 'Canary', 'middle' => 'W', 'last' => 'Test' )
					: array( 'first' => 'Canary', 'last' => 'Test' );

			case 'email':
				$email = Canary_Warden_Test_Mode::email();

				return ! empty( $field['confirmation'] ) ? array( 'primary' => $email, 'secondary' => $email ) : $email;

			case 'password':
				$password = 'Canary-Test-2468!';

				return ! empty( $field['confirmation'] ) ? array( 'primary' => $password, 'secondary' => $password ) : $password;

			case 'textarea':
				return self::limit( Canary_Warden_Test_Mode::PARAGRAPH, $field );

			case 'number':
				return '1';

			case 'number-slider':
				return (string) ( isset( $field['default_value'] ) && is_numeric( $field['default_value'] ) ? $field['default_value'] : ( isset( $field['min'] ) && is_numeric( $field['min'] ) ? $field['min'] : 0 ) );

			case 'phone':
				return isset( $field['format'] ) && 'us' === $field['format'] ? '(555) 555-0100' : '+15555550100';

			case 'url':
				return 'https://example.com';

			case 'select':
			case 'radio':
			case 'checkbox':
			case 'gdpr-checkbox':
				$choice = self::first_choice( $field );

				if ( null === $choice ) {
					return $required ? false : null;
				}

				return 'radio' === $type || ( 'select' === $type && empty( $field['multiple'] ) ) ? $choice : array( $choice );

			case 'address':
				$international = isset( $field['scheme'] ) && 'us' !== $field['scheme'];

				return array(
					'address1' => '1 Test Street',
					'city'     => 'Testville',
					'state'    => $international ? 'Test' : 'NY',
					'postal'   => '10001',
					'country'  => 'US',
				);

			case 'date-time':
				$date_format = ! empty( $field['date_format'] ) ? (string) $field['date_format'] : 'm/d/Y';
				$time_format = ! empty( $field['time_format'] ) ? (string) $field['time_format'] : 'g:i A';

				return array(
					'date' => gmdate( $date_format ),
					'time' => gmdate( $time_format, strtotime( 'today 10:30' ) ),
				);

			case 'rating':
				return (string) ( isset( $field['scale'] ) ? absint( $field['scale'] ) : 5 );

			case 'net_promoter_score':
				return '10';

			case 'text':
				return self::limit( ! empty( $field['input_mask'] ) ? self::from_mask( (string) $field['input_mask'] ) : Canary_Warden_Test_Mode::TEXT, $field );

			default:
				// Fields from add-ons: a short text if it must have a value.
				return $required ? Canary_Warden_Test_Mode::TEXT : null;
		}
	}

	/**
	 * The first choice as WPForms posts it: its label, or its value when
	 * the form shows values.
	 */
	private static function first_choice( $field ) {
		foreach ( (array) ( isset( $field['choices'] ) ? $field['choices'] : array() ) as $choice ) {
			$value = ! empty( $field['show_values'] ) && isset( $choice['value'] ) && '' !== (string) $choice['value']
				? $choice['value']
				: ( isset( $choice['label'] ) ? $choice['label'] : '' );

			if ( '' !== trim( (string) $value ) ) {
				return (string) $value;
			}
		}

		return null;
	}

	/**
	 * Characters (or words) a limited field allows.
	 */
	private static function limit( $value, $field ) {
		if ( empty( $field['limit_enabled'] ) || empty( $field['limit_count'] ) ) {
			return $value;
		}

		$count = absint( $field['limit_count'] );

		if ( isset( $field['limit_mode'] ) && 'words' === $field['limit_mode'] ) {
			return implode( ' ', array_slice( preg_split( '/\s+/', $value ), 0, $count ) );
		}

		return mb_substr( $value, 0, $count );
	}

	/**
	 * A value matching an input mask: 9 = digit, a = letter, * = either.
	 */
	private static function from_mask( $mask ) {
		$value = '';

		foreach ( str_split( $mask ) as $char ) {
			$value .= '9' === $char ? '5' : ( 'a' === $char || '*' === $char ? 'a' : $char );
		}

		return $value;
	}
}
