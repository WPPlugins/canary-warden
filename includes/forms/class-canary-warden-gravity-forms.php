<?php
/**
 * Test submissions for Gravity Forms: fills every field with a plausible
 * test value, submits through GFAPI::submit_form() (Gravity Forms' own
 * validation and processing, as for a visitor), reports what happened, and
 * deletes the entry (and any post it created).
 *
 * Forms that take payments are never submitted. Required file uploads and
 * signatures can't be filled, so those forms are reported as unsupported.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Gravity_Forms {

	const TEXT      = Canary_Warden_Test_Mode::TEXT;
	const PARAGRAPH = Canary_Warden_Test_Mode::PARAGRAPH;

	/** @var int The test entry's ID once Gravity Forms saved it. */
	private static $test_entry_id = 0;

	private static function email() {
		return Canary_Warden_Test_Mode::email();
	}

	public static function is_available() {
		return class_exists( 'GFAPI' ) && class_exists( 'GFCommon' );
	}

	/** @var array<int, bool> Whether each form's submission was valid before reCAPTCHA v3 looked at it. */
	private static $valid_before_captcha = array();

	/** @var bool Whether the notification being sent was canceled on purpose. */
	private static $email_aborted = false;

	/**
	 * Counts what real visitors do (Canary_Warden_Stats), per form key
	 * "gravityforms:{id}" like the app's.
	 */
	public static function count_traffic() {
		add_action( 'gform_after_submission', array( __CLASS__, 'count_submission' ), 10, 2 );

		// reCAPTCHA v3 (add-on, priority 19) refuses without marking a field:
		// compare the result just before and after it.
		add_filter( 'gform_validation', array( __CLASS__, 'before_captcha' ), 18 );
		add_filter( 'gform_validation', array( __CLASS__, 'count_validation' ), PHP_INT_MAX - 1 );

		add_filter( 'gform_pre_send_email', array( __CLASS__, 'note_abort' ), PHP_INT_MAX - 1 );
		add_action( 'gform_after_email', array( __CLASS__, 'count_email' ), 10, 12 );
	}

	private static function key( $form_id ) {
		return 'gravityforms:' . absint( $form_id );
	}

	public static function count_submission( $entry, $form ) {
		Canary_Warden_Stats::count( self::key( rgar( $form, 'id' ) ), 'spam' === rgar( $entry, 'status' ) ? 'spam' : 'submissions' );

		// Let through without a captcha check because the captcha couldn't
		// be verified (not connected, quota, API error).
		if ( Canary_Warden_Captcha_Health::was_bypassed( $entry ) ) {
			Canary_Warden_Stats::count( self::key( rgar( $form, 'id' ) ), 'captcha_bypassed' );
		}
	}

	/**
	 * @param array<string, mixed> $result Validation result.
	 * @return array<string, mixed>
	 */
	public static function before_captcha( $result ) {
		self::$valid_before_captcha[ absint( rgars( $result, 'form/id' ) ) ] = (bool) rgar( $result, 'is_valid' );

		return $result;
	}

	/**
	 * @param array<string, mixed> $result Validation result.
	 * @return array<string, mixed>
	 */
	public static function count_validation( $result ) {
		if ( rgar( $result, 'is_valid' ) ) {
			return $result;
		}

		$form_id = absint( rgars( $result, 'form/id' ) );
		$captcha = ! empty( self::$valid_before_captcha[ $form_id ] );

		foreach ( (array) rgars( $result, 'form/fields' ) as $field ) {
			if ( is_object( $field ) && 'captcha' === $field->type && ! empty( $field->failed_validation ) ) {
				$captcha = true;
			}
		}

		Canary_Warden_Stats::count( self::key( $form_id ), 'validation_failed' );

		if ( $captcha ) {
			Canary_Warden_Stats::count( self::key( $form_id ), 'captcha_failed' );
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $email Email about to be sent.
	 * @return array<string, mixed>
	 */
	public static function note_abort( $email ) {
		self::$email_aborted = ! empty( $email['abort_email'] );
		Canary_Warden_Mail::begin();

		return $email;
	}

	/**
	 * After Gravity Forms handed a notification to wp_mail (or gave up). A
	 * "failed" that WordPress's own mailer did send is a fallback: the mail
	 * plugin's service refused it (Canary_Warden_Mail).
	 */
	public static function count_email( $is_success, $to, $subject, $message, $headers, $attachments, $format, $from, $from_name, $bcc, $reply_to, $entry ) {
		if ( self::$email_aborted || ! is_array( $entry ) || empty( $entry['form_id'] ) ) {
			return;
		}

		$key = self::key( $entry['form_id'] );

		if ( $is_success ) {
			Canary_Warden_Stats::count( $key, 'notifications_sent' );
		} elseif ( Canary_Warden_Mail::sent_by_wordpress() ) {
			Canary_Warden_Stats::count( $key, 'notifications_sent' );
			Canary_Warden_Stats::count( $key, 'notifications_fallback' );
		} else {
			Canary_Warden_Stats::count( $key, 'notifications_failed' );
		}
	}

	/**
	 * @param int $form_id Gravity Forms form ID.
	 * @return array<string, mixed>
	 */
	public static function test( $form_id ) {
		$form = GFAPI::get_form( $form_id );

		if ( ! $form ) {
			return self::result( 'not_found', null );
		}

		$base = array(
			'form_title' => (string) rgar( $form, 'title' ),
		);

		if ( ! rgar( $form, 'is_active' ) || rgar( $form, 'is_trash' ) ) {
			return array_merge( self::result( 'rejected', __( 'The form is inactive or in the trash.', 'canary-warden' ) ), $base );
		}

		$values = array();

		foreach ( $form['fields'] as $field ) {
			if ( GFCommon::is_pricing_field( $field->type ) || in_array( $field->type, array( 'creditcard', 'stripe_creditcard', 'paypal', 'square_creditcard', 'mollie' ), true ) ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'payment' ) );
			}

			$filled = self::fill( $field );

			if ( false === $filled ) {
				return array_merge( self::result( 'unsupported', null ), $base, array( 'unsupported' => 'field', 'field' => self::label( $field ) ) );
			}

			$values = array_merge( $values, $filled );
		}

		$started             = microtime( true );
		self::$test_entry_id = 0;

		try {
			self::add_test_hooks();
			Canary_Warden_Test_Mode::start();
			// Other plugins' code that runs after every submission (CRMs, webhooks,
			// mailing lists) or sends notifications itself (mail add-ons sending
			// through an API) doesn't run for our test entry; recorded as skipped.
			Canary_Warden_Test_Mode::mute_hooks(
				array(
					'gform_entry_created',
					'gform_after_submission',
					'gform_after_submission_' . (int) $form_id,
					'gform_post_submission',
					'gform_post_submission_' . (int) $form_id,
					'gform_pre_send_email',
				),
				array( 'gravityforms' )
			);
			// Gravity Forms runs its add-on feeds here (held by skip_feeds()); others' code is muted.
			Canary_Warden_Test_Mode::mute_hooks( array( 'gform_entry_post_save' ), array( 'gravityforms' ), true );
			add_filter( 'gform_pre_send_email', array( __CLASS__, 'hold_notification' ), 10, 4 );
			add_action( 'gform_entry_created', array( __CLASS__, 'note_entry' ), 10, 1 );

			$submitted = GFAPI::submit_form( $form_id, $values );
		} catch ( Throwable $e ) {
			$submitted = new WP_Error( 'exception', get_class( $e ) . ': ' . $e->getMessage() );
		} finally {
			remove_filter( 'gform_pre_send_email', array( __CLASS__, 'hold_notification' ), 10 );
			remove_action( 'gform_entry_created', array( __CLASS__, 'note_entry' ), 10 );
			Canary_Warden_Test_Mode::stop();
			self::remove_test_hooks();
		}

		// Something failed after the entry was saved: never leave it behind.
		if ( is_wp_error( $submitted ) && self::$test_entry_id > 0 ) {
			self::delete_entry( self::$test_entry_id );
		}

		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
		$report   = array_merge(
			$base,
			array(
				'duration_ms'    => $duration,
				'notifications'  => Canary_Warden_Test_Mode::$notifications,
				'other_emails'   => Canary_Warden_Test_Mode::$other_emails,
				'skipped_feeds'  => Canary_Warden_Test_Mode::$skipped_feeds,
				'spam_overruled' => Canary_Warden_Test_Mode::$spam_overruled,
			)
		);

		if ( is_wp_error( $submitted ) ) {
			$code = $submitted->get_error_code();

			return array_merge(
				self::result( in_array( $code, array( 'form_restriction_error', 'form_level_error', 'form_not_active' ), true ) ? 'rejected' : 'error', Canary_Warden_Errors::clean_message( $submitted->get_error_message() ) ),
				$report
			);
		}

		if ( empty( $submitted['is_valid'] ) ) {
			$messages = array();

			foreach ( (array) rgar( $submitted, 'validation_messages' ) as $field_id => $message ) {
				$field      = GFAPI::get_field( $form, $field_id );
				$messages[] = array(
					'field'   => $field ? self::label( $field ) : (string) $field_id,
					'message' => Canary_Warden_Errors::clean_message( wp_strip_all_tags( (string) $message ) ),
				);
			}

			$first = isset( $messages[0] ) ? $messages[0]['field'] . ': ' . $messages[0]['message'] : null;

			return array_merge( self::result( 'invalid', $first ), $report, array( 'validation' => $messages ) );
		}

		$entry_id = (int) rgar( $submitted, 'entry_id' );
		$entry    = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
		$saved    = is_array( $entry );
		$deleted  = false;

		if ( $saved ) {
			$deleted = self::delete_entry( $entry_id );
		}

		$is_spam = ! empty( $submitted['is_spam'] ) || ( $saved && 'spam' === rgar( $entry, 'status' ) );

		return array_merge(
			self::result( $is_spam ? 'spam' : 'submitted', null ),
			$report,
			array(
				'entry_saved'   => $saved,
				'entry_deleted' => $deleted,
				'confirmation'  => (string) rgar( $submitted, 'confirmation_type', 'message' ),
			)
		);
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
		$label = trim( wp_strip_all_tags( (string) $field->label ) );

		return '' !== $label ? $label : '#' . $field->id;
	}

	/**
	 * Input values for one field, keyed like GFAPI::submit_form() wants
	 * (input_3, input_1_3). Empty when the field needs no value; false when
	 * it's required and we can't fill it.
	 *
	 * @param GF_Field $field Field.
	 * @return array<string, mixed>|false
	 */
	private static function fill( $field ) {
		$type     = $field->get_input_type();
		$required = ! empty( $field->isRequired );
		$name     = 'input_' . $field->id;

		if ( 'administrative' === $field->visibility || in_array( $type, array( 'html', 'section', 'page', 'captcha', 'hidden', 'calculation' ), true ) || ! empty( $field->enableCalculation ) ) {
			return array();
		}

		if ( in_array( $type, array( 'fileupload', 'post_image', 'signature' ), true ) ) {
			return $required ? false : array();
		}

		switch ( $type ) {
			case 'name':
				return self::fill_inputs(
					$field,
					array(
						'2' => self::first_choice( $field, '2', 'Mr.' ),
						'3' => 'Canary',
						'4' => 'W',
						'6' => 'Test',
						'8' => 'Jr.',
					)
				);

			case 'address':
				return self::fill_inputs(
					$field,
					array(
						'1' => '1 Test Street',
						'3' => 'Testville',
						'4' => 'canada' === $field->addressType ? 'Ontario' : ( 'us' === $field->addressType ? 'New York' : 'Test' ),
						'5' => 'canada' === $field->addressType ? 'K1A 0B1' : '10001',
						'6' => $field->defaultCountry ? $field->defaultCountry : ( 'canada' === $field->addressType ? 'Canada' : 'United States' ),
					)
				);

			case 'email':
				$values = array( $name => self::email() );

				if ( ! empty( $field->emailConfirmEnabled ) ) {
					$values[ $name . '_2' ] = self::email();
				}

				return $values;

			case 'password':
				return array(
					$name        => 'Canary-Test-2468!',
					$name . '_2' => 'Canary-Test-2468!',
				);

			case 'textarea':
			case 'post_content':
			case 'post_excerpt':
				return array( $name => self::limit( self::PARAGRAPH, $field ) );

			case 'number':
				$min = is_numeric( $field->rangeMin ) ? (float) $field->rangeMin : 1;

				return array( $name => (string) $min );

			case 'phone':
				return array( $name => 'standard' === $field->phoneFormat ? '(555) 555-0100' : '+1 555 555 0100' );

			case 'website':
				return array( $name => 'https://example.com' );

			case 'date':
				return self::fill_date( $field );

			case 'time':
				return array(
					$name . '_1' => '10',
					$name . '_2' => '30',
					$name . '_3' => 'am',
				);

			case 'select':
			case 'radio':
			case 'post_category':
				$choice = self::first_choice( $field );

				return null !== $choice ? array( $name => $choice ) : array();

			case 'multiselect':
				$choice = self::first_choice( $field );

				return null !== $choice ? array( $name => array( $choice ) ) : array();

			case 'checkbox':
				$choice = self::first_choice( $field );

				return null !== $choice && ! empty( $field->inputs ) ? array( 'input_' . str_replace( '.', '_', $field->inputs[0]['id'] ) => $choice ) : array();

			case 'consent':
				return array( $name . '_1' => '1' );

			case 'list':
				$columns = ! empty( $field->enableColumns ) && is_array( $field->choices ) ? count( $field->choices ) : 1;

				return array( $name => array_fill( 0, max( 1, $columns ), self::TEXT ) );

			default:
				if ( ! empty( $field->inputs ) && is_array( $field->inputs ) ) {
					// Unknown multi-input field: only required ones matter.
					return $required ? false : array();
				}

				$value = ! empty( $field->inputMask ) && ! empty( $field->inputMaskValue ) ? self::from_mask( $field->inputMaskValue ) : self::TEXT;

				return array( $name => self::limit( $value, $field ) );
		}
	}

	/**
	 * Values for a multi-input field's visible inputs, by input suffix.
	 *
	 * @param GF_Field              $field  Field.
	 * @param array<string, string> $values Value per suffix ("3" for 1.3).
	 * @return array<string, string>
	 */
	private static function fill_inputs( $field, $values ) {
		$filled = array();

		foreach ( (array) $field->inputs as $input ) {
			$parts  = explode( '.', (string) $input['id'] );
			$suffix = isset( $parts[1] ) ? $parts[1] : '';

			if ( ! empty( $input['isHidden'] ) || ! isset( $values[ $suffix ] ) || null === $values[ $suffix ] ) {
				continue;
			}

			$filled[ 'input_' . $field->id . '_' . $suffix ] = $values[ $suffix ];
		}

		return $filled;
	}

	/**
	 * The first choice with a value (placeholders have none).
	 */
	private static function first_choice( $field, $input_suffix = null, $default = null ) {
		$choices = $field->choices;

		if ( null !== $input_suffix ) {
			$choices = null;

			foreach ( (array) $field->inputs as $input ) {
				if ( substr( (string) $input['id'], -strlen( '.' . $input_suffix ) ) === '.' . $input_suffix ) {
					$choices = isset( $input['choices'] ) ? $input['choices'] : null;
				}
			}
		}

		foreach ( (array) $choices as $choice ) {
			$value = isset( $choice['value'] ) && '' !== (string) $choice['value'] ? $choice['value'] : ( isset( $choice['text'] ) ? $choice['text'] : '' );

			if ( '' !== (string) $value ) {
				return (string) $value;
			}
		}

		return $default;
	}

	/**
	 * Today, in the field's format.
	 *
	 * @return array<string, string>
	 */
	private static function fill_date( $field ) {
		$name   = 'input_' . $field->id;
		$format = $field->dateFormat ? $field->dateFormat : 'mdy';
		$today  = array(
			'y' => gmdate( 'Y' ),
			'm' => gmdate( 'm' ),
			'd' => gmdate( 'd' ),
		);
		$order  = 0 === strpos( $format, 'dmy' ) ? array( 'd', 'm', 'y' ) : ( 0 === strpos( $format, 'ymd' ) ? array( 'y', 'm', 'd' ) : array( 'm', 'd', 'y' ) );

		if ( 'datepicker' === $field->dateType || empty( $field->dateType ) ) {
			$separator = false !== strpos( $format, 'dash' ) ? '-' : ( false !== strpos( $format, 'dot' ) ? '.' : '/' );

			return array( $name => implode( $separator, array_map( function ( $part ) use ( $today ) { return $today[ $part ]; }, $order ) ) );
		}

		// Separate inputs: .1 month, .2 day, .3 year.
		return array(
			$name . '_1' => $today['m'],
			$name . '_2' => $today['d'],
			$name . '_3' => $today['y'],
		);
	}

	/**
	 * A value matching an input mask: 9 = digit, a = letter, * = either.
	 */
	private static function from_mask( $mask ) {
		$value    = '';
		$optional = false;

		foreach ( str_split( (string) $mask ) as $char ) {
			if ( '?' === $char ) {
				$optional = true;
				continue;
			}

			if ( $optional ) {
				break;
			}

			$value .= '9' === $char ? '5' : ( 'a' === $char || '*' === $char ? 'a' : $char );
		}

		return $value;
	}

	private static function limit( $value, $field ) {
		$max = (int) $field->maxLength;

		return $max > 0 ? mb_substr( $value, 0, $max ) : $value;
	}

	/**
	 * Deletes the test entry, the post it created (and a tag only it used).
	 *
	 * @param int $entry_id Entry ID.
	 * @return bool Whether the entry was deleted.
	 */
	private static function delete_entry( $entry_id ) {
		$entry = GFAPI::get_entry( $entry_id );

		if ( ! is_array( $entry ) ) {
			return false;
		}

		if ( ! empty( $entry['post_id'] ) ) {
			wp_delete_post( (int) $entry['post_id'], true );

			$tag = get_term_by( 'name', self::TEXT, 'post_tag' );

			if ( $tag && 0 === (int) $tag->count ) {
				wp_delete_term( (int) $tag->term_id, 'post_tag' );
			}
		}

		return true === GFAPI::delete_entry( $entry_id );
	}

	/**
	 * Remembers the test entry's ID as soon as it is saved.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	public static function note_entry( $entry ) {
		self::$test_entry_id = (int) rgar( $entry, 'id' );
	}

	/**
	 * A post the form creates stays a draft: publishing would let other
	 * plugins share it, email subscribers or ping search engines.
	 *
	 * @param array<string, mixed> $post_data Post about to be created.
	 * @return array<string, mixed>
	 */
	public static function draft_post( $post_data ) {
		$post_data['post_status'] = 'draft';

		return $post_data;
	}

	private static function add_test_hooks() {
		add_filter( 'gform_entry_is_spam', array( __CLASS__, 'not_spam' ), PHP_INT_MAX );
		add_filter( 'gform_akismet_enabled', '__return_false', PHP_INT_MAX );
		add_filter( 'gform_abort_submission_with_confirmation', '__return_false', PHP_INT_MAX );
		add_filter( 'gform_field_validation', array( __CLASS__, 'captcha_passes' ), PHP_INT_MAX, 4 );
		add_filter( 'gform_post_data', array( __CLASS__, 'draft_post' ), PHP_INT_MAX );
		add_filter( 'gform_addon_pre_process_feeds', array( __CLASS__, 'skip_feeds' ), PHP_INT_MAX, 3 );
		// Background notifications would run after the entry is gone (or, worse,
		// outside our test mode): handle them now, where they're held.
		add_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false', PHP_INT_MAX );
	}

	private static function remove_test_hooks() {
		remove_filter( 'gform_entry_is_spam', array( __CLASS__, 'not_spam' ), PHP_INT_MAX );
		remove_filter( 'gform_akismet_enabled', '__return_false', PHP_INT_MAX );
		remove_filter( 'gform_abort_submission_with_confirmation', '__return_false', PHP_INT_MAX );
		remove_filter( 'gform_field_validation', array( __CLASS__, 'captcha_passes' ), PHP_INT_MAX );
		remove_filter( 'gform_post_data', array( __CLASS__, 'draft_post' ), PHP_INT_MAX );
		remove_filter( 'gform_addon_pre_process_feeds', array( __CLASS__, 'skip_feeds' ), PHP_INT_MAX );
		remove_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false', PHP_INT_MAX );
	}

	public static function not_spam( $is_spam ) {
		if ( $is_spam ) {
			Canary_Warden_Test_Mode::$spam_overruled = true;
		}

		return false;
	}

	/**
	 * reCAPTCHA v2 fields pass for our request (v3 already skips REST requests).
	 */
	public static function captcha_passes( $result, $value, $form, $field ) {
		if ( 'captcha' === $field->type ) {
			return array(
				'is_valid' => true,
				'message'  => '',
			);
		}

		return $result;
	}

	/**
	 * Notes the notification and stops it: Gravity Forms logs it as aborted.
	 *
	 * @param array<string, mixed> $email        to, subject, message, headers, attachments, abort_email.
	 * @param string               $format       Message format.
	 * @param array<string, mixed> $notification Notification.
	 * @return array<string, mixed>
	 */
	public static function hold_notification( $email, $format, $notification ) {
		Canary_Warden_Test_Mode::record_notification( rgar( $notification, 'name' ), rgar( $email, 'to' ) );
		$email['abort_email'] = true;

		return $email;
	}

	/**
	 * @param array<int, array<string, mixed>> $feeds Feeds about to run.
	 * @return array<int, array<string, mixed>>
	 */
	public static function skip_feeds( $feeds ) {
		foreach ( (array) $feeds as $feed ) {
			Canary_Warden_Test_Mode::record_feed( rgar( $feed, 'addon_slug' ), rgars( $feed, 'meta/feedName' ) );
		}

		return array();
	}
}
