<?php
/**
 * The status box in the WordPress dashboard: this site's checks as
 * Canary Warden last reported them. Canary Warden sends the box's content
 * with its regular calls (hourly, and soon after a check goes down or
 * recovers); we keep the last copy, so opening the dashboard never calls
 * Canary Warden. Shown to administrators only.
 *
 * Words follow Canary Warden's: availability checks (website, server,
 * heartbeat, forms, SSL) read Up / Degraded / Down, every other check
 * OK / Warning / Problem; the site reads OK / Warning / Problem, and Down
 * only when an availability check is down. A copy from before 1.2.0 has
 * no `availability` flags and keeps the old words.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Dashboard {

	const OPTION = 'canary_warden_dashboard';

	/** After this long without news the box says it is out of date. */
	const STALE_AFTER = 3 * HOUR_IN_SECONDS;

	/** After this long without news the box is hidden. */
	const HIDE_AFTER = 7 * DAY_IN_SECONDS;

	const MAX_CHECKS = 30;

	const PROJECT_STATUSES = array( 'up', 'degraded', 'down', 'pending', 'paused', 'empty' );

	const CHECK_STATUSES = array( 'up', 'degraded', 'down', 'pending', 'paused' );

	const MAX_ISSUES = 11;

	public static function boot() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
	}

	/**
	 * Keeps the box Canary Warden sent with a call; `enabled: false`
	 * removes it. Only known values are kept: it is printed in wp-admin.
	 *
	 * @param mixed $data The `dashboard` part of the request body.
	 */
	public static function store( $data ) {
		if ( ! is_array( $data ) ) {
			return;
		}

		if ( empty( $data['enabled'] ) ) {
			delete_option( self::OPTION );

			return;
		}

		$checks = array();

		foreach ( array_slice( isset( $data['checks'] ) && is_array( $data['checks'] ) ? $data['checks'] : array(), 0, self::MAX_CHECKS ) as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['status'] ) || ! in_array( $check['status'], self::CHECK_STATUSES, true ) ) {
				continue;
			}

			$checks[] = array(
				'name'         => self::text( isset( $check['name'] ) ? $check['name'] : '', 120 ),
				'type'         => self::text( isset( $check['type'] ) ? $check['type'] : '', 60 ),
				'status'       => $check['status'],
				'availability' => ! isset( $check['availability'] ) || true === $check['availability'],
				'days_left'    => isset( $check['days_left'] ) && is_int( $check['days_left'] ) ? $check['days_left'] : null,
			);
		}

		$status = isset( $data['status'] ) && in_array( $data['status'], self::PROJECT_STATUSES, true ) ? $data['status'] : 'pending';

		$issues = array();

		foreach ( array_slice( isset( $data['issues'] ) && is_array( $data['issues'] ) ? $data['issues'] : array(), 0, self::MAX_ISSUES ) as $issue ) {
			if ( is_array( $issue ) && isset( $issue['code'] ) && is_string( $issue['code'] ) && null !== self::issue_text( $issue['code'], null ) ) {
				$issues[] = array(
					'code'  => $issue['code'],
					'count' => isset( $issue['count'] ) && is_int( $issue['count'] ) ? max( 0, $issue['count'] ) : null,
				);
			}
		}

		update_option(
			self::OPTION,
			array(
				'brand'          => self::text( isset( $data['brand'] ) ? $data['brand'] : '', 100 ),
				'project'        => self::text( isset( $data['project'] ) ? $data['project'] : '', 120 ),
				'status'         => $status,
				'words'          => isset( $data['availability_down'] ) ? 'site' : 'legacy',
				'down'           => ! isset( $data['availability_down'] ) || true === $data['availability_down'],
				'checks'         => $checks,
				'issues'         => $issues,
				'admin_bar'      => ! empty( $data['admin_bar'] ),
				'open_incidents' => isset( $data['open_incidents'] ) && is_int( $data['open_incidents'] ) ? max( 0, $data['open_incidents'] ) : 0,
				'link'           => self::link( isset( $data['link'] ) ? $data['link'] : null ),
				'received_at'    => time(),
			),
			false
		);
	}

	public static function forget() {
		delete_option( self::OPTION );
	}

	public static function register() {
		$box = self::get();

		if ( null === $box || ! current_user_can( 'manage_options' ) || ! Canary_Warden_Admin::shows( 'dashboard' ) ) {
			return;
		}

		$title = '' !== $box['brand'] ? $box['brand'] : 'Canary Warden';

		wp_add_dashboard_widget( 'canary_warden_status', esc_html( $title ), array( __CLASS__, 'render' ) );
	}

	public static function render() {
		$box = self::get();

		if ( null === $box ) {
			return;
		}

		$age = time() - (int) $box['received_at'];
		?>
		<div class="canary-warden-status">
			<p style="display:flex;align-items:center;gap:8px;margin-top:0;font-size:14px;">
				<?php self::dot( $box['status'] ); ?>
				<strong><?php echo esc_html( $box['project'] ); ?></strong>
				<span><?php echo esc_html( self::site_label( $box ) ); ?></span>
			</p>

			<?php if ( $box['open_incidents'] > 0 ) : ?>
				<p style="color:#b32d2e;">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of open incidents */
							_n( '%d open incident', '%d open incidents', $box['open_incidents'], 'canary-warden' ),
							$box['open_incidents']
						)
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! empty( $box['issues'] ) ) : ?>
				<ul style="margin:0 0 12px;padding:8px 12px;background:#fcf9e8;border-left:4px solid #dba617;">
					<?php foreach ( $box['issues'] as $issue ) : ?>
						<li style="margin:2px 0;"><?php echo esc_html( (string) self::issue_text( $issue['code'], $issue['count'] ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( array() === $box['checks'] ) : ?>
				<p><?php esc_html_e( 'No checks on this site yet.', 'canary-warden' ); ?></p>
			<?php else : ?>
				<ul style="margin:0;">
					<?php foreach ( $box['checks'] as $check ) : ?>
						<li style="display:flex;align-items:baseline;gap:8px;padding:4px 0;border-top:1px solid #f0f0f1;">
							<?php self::dot( $check['status'] ); ?>
							<span style="flex:1;min-width:0;">
								<?php echo esc_html( $check['name'] ); ?>
								<span style="color:#646970;"> · <?php echo esc_html( $check['type'] ); ?></span>
								<?php if ( null !== $check['days_left'] ) : ?>
									<span style="color:#646970;">
										·
										<?php
										echo esc_html(
											$check['days_left'] < 0
												? __( 'expired', 'canary-warden' )
												: sprintf(
													/* translators: %d: days until a certificate or domain expires */
													_n( 'expires in %d day', 'expires in %d days', $check['days_left'], 'canary-warden' ),
													$check['days_left']
												)
										);
										?>
									</span>
								<?php endif; ?>
							</span>
							<span><?php echo esc_html( self::check_label( $check ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<p style="color:#646970;margin-bottom:0;">
				<?php if ( $age > self::STALE_AFTER ) : ?>
					<span style="color:#996800;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: how long ago, e.g. "5 hours" */
								__( 'Not updated for %s: the site may not be reachable from the monitoring service.', 'canary-warden' ),
								human_time_diff( (int) $box['received_at'] )
							)
						);
						?>
					</span>
				<?php else : ?>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: how long ago, e.g. "5 mins" */
							__( 'Updated %s ago.', 'canary-warden' ),
							human_time_diff( (int) $box['received_at'] )
						)
					);
					?>
				<?php endif; ?>
				<?php if ( null !== $box['link'] ) : ?>
					<a href="<?php echo esc_url( $box['link'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in Canary Warden', 'canary-warden' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * A WordPress health problem in words, or null for a code this version
	 * doesn't know (sent by a newer Canary Warden).
	 *
	 * @param string   $code  Problem code (the app's HealthFindings).
	 * @param int|null $count How many, where it helps.
	 * @return string|null
	 */
	public static function issue_text( $code, $count ) {
		switch ( $code ) {
			case 'core_files_changed':
				return __( 'WordPress core files were changed or added to', 'canary-warden' );
			case 'vulnerable':
				return null === $count
					? __( 'Installed versions have known vulnerabilities', 'canary-warden' )
					/* translators: %d: number of known vulnerabilities */
					: sprintf( _n( '%d known vulnerability in installed versions', '%d known vulnerabilities in installed versions', $count, 'canary-warden' ), $count );
			case 'php_errors':
				return null === $count
					? __( 'PHP errors are stopping pages', 'canary-warden' )
					/* translators: %d: number of PHP errors */
					: sprintf( _n( '%d PHP error is stopping pages', '%d PHP errors are stopping pages', $count, 'canary-warden' ), $count );
			case 'debug_display':
				return __( 'PHP errors are shown to visitors', 'canary-warden' );
			case 'debug_log_public':
				return __( 'Anyone may download the debug log', 'canary-warden' );
			case 'registration_as_admin':
				return __( 'New sign-ups become administrators', 'canary-warden' );
			case 'search_engines_blocked':
				return __( 'Search engines are asked not to index the site', 'canary-warden' );
			case 'php_unsupported':
				return __( 'This PHP version no longer gets security fixes', 'canary-warden' );
			case 'core_update':
				return __( 'A WordPress security or maintenance release is waiting', 'canary-warden' );
			case 'plugin_updates':
				return __( 'Plugin updates have waited over a week', 'canary-warden' );
			case 'theme_updates':
				return __( 'Theme updates have waited over a week', 'canary-warden' );
			default:
				return null;
		}
	}

	/**
	 * The site's state for the admin bar (Canary_Warden_Admin_Bar), or null
	 * when there is no box or Canary Warden didn't ask for it.
	 *
	 * @return array{label: string, status: string, stale: bool, updated: string, brand: string, project: string, link: string|null, problems: list<array{name: string, type: string, label: string, status: string}>}|null
	 */
	public static function bar() {
		$box = self::get();

		if ( null === $box || empty( $box['admin_bar'] ) ) {
			return null;
		}

		$problems = array();

		foreach ( $box['checks'] as $check ) {
			if ( in_array( $check['status'], array( 'down', 'degraded' ), true ) ) {
				$problems[] = array(
					'name'   => $check['name'],
					'type'   => $check['type'],
					'label'  => self::check_label( $check ),
					'status' => $check['status'],
				);
			}
		}

		$stale = time() - (int) $box['received_at'] > self::STALE_AFTER;

		return array(
			'label'    => $stale ? __( 'Not updated', 'canary-warden' ) : self::site_label( $box ),
			'status'   => $stale ? 'pending' : $box['status'],
			'stale'    => $stale,
			/* translators: %s: how long ago, e.g. "5 mins" */
			'updated'  => sprintf( __( 'Updated %s ago', 'canary-warden' ), human_time_diff( (int) $box['received_at'] ) ),
			'brand'    => '' !== $box['brand'] ? $box['brand'] : 'Canary Warden',
			'project'  => $box['project'],
			'link'     => $box['link'],
			'problems' => $problems,
		);
	}

	/**
	 * The stored box, unless it is too old to show.
	 *
	 * @return array{brand: string, project: string, status: string, words?: string, down?: bool, issues?: list<array{code: string, count: int|null}>, admin_bar?: bool, checks: list<array{name: string, type: string, status: string, availability?: bool, days_left: int|null}>, open_incidents: int, link: string|null, received_at: int}|null
	 */
	private static function get() {
		$box = get_option( self::OPTION );

		if ( ! is_array( $box ) || ! isset( $box['received_at'] ) || time() - (int) $box['received_at'] > self::HIDE_AFTER ) {
			return null;
		}

		return $box;
	}

	/**
	 * @param mixed $value Text from Canary Warden.
	 * @param int   $max   Most characters kept.
	 * @return string
	 */
	private static function text( $value, $max ) {
		$text = is_string( $value ) ? sanitize_text_field( $value ) : '';

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * A link to the project, only on the Canary Warden address this site
	 * is connected to.
	 *
	 * @param mixed $value URL from Canary Warden.
	 * @return string|null
	 */
	private static function link( $value ) {
		$connection = Canary_Warden_Connection::get();

		if ( ! is_string( $value ) || null === $connection ) {
			return null;
		}

		$url    = esc_url_raw( $value, array( 'https', 'http' ) );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$app    = wp_parse_url( $connection['app'], PHP_URL_HOST );

		return '' !== $url && is_string( $host ) && $host === $app ? $url : null;
	}

	/**
	 * The site's word: OK / Warning / Problem, Down only when an
	 * availability check is down (a copy from before 1.2.0: Up / Degraded / Down).
	 *
	 * @param array<string, mixed> $box The stored box.
	 * @return string
	 */
	private static function site_label( $box ) {
		if ( ! isset( $box['words'] ) || 'site' !== $box['words'] ) {
			return self::status_label( $box['status'] );
		}

		switch ( $box['status'] ) {
			case 'up':
				return __( 'OK', 'canary-warden' );
			case 'degraded':
				return __( 'Warning', 'canary-warden' );
			case 'down':
				return empty( $box['down'] ) ? __( 'Problem', 'canary-warden' ) : __( 'Down', 'canary-warden' );
			default:
				return self::status_label( $box['status'] );
		}
	}

	/**
	 * A check's word: Up / Degraded / Down for availability checks,
	 * OK / Warning / Problem for checks that look for problems.
	 *
	 * @param array<string, mixed> $check A stored check.
	 * @return string
	 */
	private static function check_label( $check ) {
		if ( ! isset( $check['availability'] ) || $check['availability'] ) {
			return self::status_label( $check['status'] );
		}

		switch ( $check['status'] ) {
			case 'up':
				return __( 'OK', 'canary-warden' );
			case 'degraded':
				return __( 'Warning', 'canary-warden' );
			case 'down':
				return __( 'Problem', 'canary-warden' );
			default:
				return self::status_label( $check['status'] );
		}
	}

	/**
	 * @param string $status A status code.
	 * @return string
	 */
	private static function status_label( $status ) {
		switch ( $status ) {
			case 'up':
				return __( 'Up', 'canary-warden' );
			case 'degraded':
				return __( 'Degraded', 'canary-warden' );
			case 'down':
				return __( 'Down', 'canary-warden' );
			case 'paused':
				return __( 'Paused', 'canary-warden' );
			case 'empty':
				return __( 'No checks yet', 'canary-warden' );
			default:
				return __( 'Pending', 'canary-warden' );
		}
	}

	/**
	 * @param string $status A status code.
	 */
	public static function color( $status ) {
		$colors = array(
			'up'       => '#00a32a',
			'degraded' => '#dba617',
			'down'     => '#d63638',
		);

		return isset( $colors[ $status ] ) ? $colors[ $status ] : '#a7aaad';
	}

	/**
	 * @param string $status A status code.
	 */
	private static function dot( $status ) {
		$color = self::color( $status );

		echo '<span aria-hidden="true" style="display:inline-block;flex:none;width:8px;height:8px;border-radius:50%;background:' . esc_attr( $color ) . ';"></span>';
	}
}
