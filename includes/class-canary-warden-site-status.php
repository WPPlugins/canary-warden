<?php
/**
 * WordPress's own Tools → Site Health page: once the site is connected, a
 * test that says whether Canary Warden is still reaching the site (a security
 * plugin or firewall blocking its calls is the usual reason it stops),
 * and the connection in the Info tab for support requests. Reads only
 * what the plugin already keeps; never calls Canary Warden.
 *
 * Not to be confused with Canary_Warden_Site_Health, the report Canary
 * Warden reads from the site.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Site_Status {

	/** Canary Warden calls every hour; after this long without a call something is in the way. */
	const QUIET_AFTER = 3 * HOUR_IN_SECONDS;

	public static function boot() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'info' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $tests Site Health tests.
	 * @return array<string, array<string, mixed>>
	 */
	public static function tests( $tests ) {
		// Not connected: no test, so the plugin never lowers the site's health score to push a connection.
		if ( null === Canary_Warden_Connection::get() ) {
			return $tests;
		}

		$tests['direct']['canary_warden_connection'] = array(
			'label' => __( 'Canary Warden connection', 'canary-warden' ),
			'test'  => array( __CLASS__, 'test' ),
		);

		return $tests;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function test() {
		$connection = Canary_Warden_Connection::get();
		$settings   = sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'options-general.php?page=' . Canary_Warden_Admin::PAGE ) ),
			esc_html__( 'Open the Canary Warden settings', 'canary-warden' )
		);

		$result = array(
			'label'       => __( 'Canary Warden is checking this site', 'canary-warden' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Monitoring', 'canary-warden' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Canary Warden called this site recently.', 'canary-warden' ) . '</p>',
			'actions'     => '',
			'test'        => 'canary_warden_connection',
		);

		if ( null === $connection ) {
			return $result;
		}

		$last  = empty( $connection['last_call_at'] ) ? 0 : (int) $connection['last_call_at'];
		$since = max( $last, (int) $connection['connected_at'] );

		if ( time() - $since <= self::QUIET_AFTER ) {
			return $result;
		}

		$result['label']       = __( 'Canary Warden has not reached this site lately', 'canary-warden' );
		$result['status']      = 'recommended';
		$result['description'] = '<p>'
			. esc_html(
				0 === $last
					? __( 'The site is connected, but Canary Warden has not called it yet.', 'canary-warden' )
					: sprintf(
						/* translators: %s: how long ago, e.g. "5 hours" */
						__( 'Canary Warden last called this site %s ago. It normally calls every hour.', 'canary-warden' ),
						human_time_diff( $last )
					)
			)
			. '</p><p>'
			. esc_html__( 'A security plugin or firewall may be blocking its requests to the REST API, or the site was removed from Canary Warden. Click "Check connection" on the site\'s page in Canary Warden to see why.', 'canary-warden' )
			. '</p>';
		$result['actions']     = $settings;

		return $result;
	}

	/**
	 * The connection in Site Health → Info (copied into support requests).
	 * Never the secret.
	 *
	 * @param array<string, array<string, mixed>> $info Sections.
	 * @return array<string, array<string, mixed>>
	 */
	public static function info( $info ) {
		$connection = Canary_Warden_Connection::get();
		$format     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$fields     = array(
			'version'   => array(
				'label' => __( 'Plugin version', 'canary-warden' ),
				'value' => CANARY_WARDEN_VERSION,
			),
			'connected' => array(
				'label' => __( 'Connected to', 'canary-warden' ),
				'value' => null !== $connection ? (string) wp_parse_url( $connection['app'], PHP_URL_HOST ) : __( 'Not connected', 'canary-warden' ),
				'debug' => null !== $connection ? (string) wp_parse_url( $connection['app'], PHP_URL_HOST ) : 'not connected',
			),
		);

		if ( null !== $connection ) {
			$fields['site']      = array(
				'label' => __( 'Site ID', 'canary-warden' ),
				'value' => $connection['site'],
			);
			$fields['last_call'] = array(
				'label' => __( 'Last call from Canary Warden', 'canary-warden' ),
				'value' => empty( $connection['last_call_at'] ) ? __( 'None yet', 'canary-warden' ) : wp_date( $format, (int) $connection['last_call_at'] ),
				'debug' => empty( $connection['last_call_at'] ) ? 'none' : gmdate( 'c', (int) $connection['last_call_at'] ),
			);
		}

		$info['canary-warden'] = array(
			'label'  => 'Canary Warden',
			'fields' => $fields,
		);

		return $info;
	}
}
