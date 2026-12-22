<?php
/**
 * Settings → Canary Warden: "Connect to Canary Warden" (Canary_Warden_Connect)
 * or paste the connection key, see whether Canary Warden has called,
 * disconnect.
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Canary_Warden_Admin {

	const PAGE = 'canary-warden';

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_canary_warden_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_canary_warden_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_canary_warden_display', array( __CLASS__, 'save_display' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CANARY_WARDEN_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide).
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p>' . esc_html__( 'This site uses Canary Warden to monitor that it works. The Canary Warden plugin reports to Canary Warden the site\'s technical health (versions, updates waiting, administrators\' user IDs, usernames, display names and sign-up dates), hourly counts of form submissions, spam, captcha answers and failed emails, and the PHP errors that stopped a page. It does not send what visitors type into forms, their IP addresses, cookies or user agents.', 'canary-warden' ) . '</p>'
			. '<p>' . esc_html__( 'For a PHP error, only PHP\'s own error text is kept, with every name in it replaced (any other message is removed), with the file, line and the page\'s path without its query string; a path is kept whole only for the site\'s published pages and posts, and other parts that are not WordPress\'s or the site\'s own words are replaced. When a form checks a visitor\'s captcha, only the service\'s verdict is counted, never the token or anything about the visitor.', 'canary-warden' ) . '</p>'
			. '<p>' . esc_html__( 'To check that forms work, Canary Warden sends test submissions with made-up values, which the plugin recognizes: no email is sent and the test entry is deleted right away.', 'canary-warden' ) . '</p>';

		wp_add_privacy_policy_content( 'Canary Warden', wp_kses_post( wpautop( $content, false ) ) );
	}

	public static function menu() {
		add_options_page( 'Canary Warden', 'Canary Warden', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * @param array<int|string, string> $links Links under the plugin's name.
	 * @return array<int|string, string>
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'canary-warden' ) . '</a>' );

		return $links;
	}

	public static function connect() {
		self::guard( 'canary_warden_connect' );

		$key = isset( $_POST['connection_key'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by guard() above (check_admin_referer).
		$ok  = Canary_Warden_Connection::connect( $key );

		wp_safe_redirect( add_query_arg( 'canary_warden', $ok ? 'connected' : 'invalid', self::url() ) );
		exit;
	}

	public static function disconnect() {
		self::guard( 'canary_warden_disconnect' );
		Canary_Warden_Connection::disconnect();

		wp_safe_redirect( add_query_arg( 'canary_warden', 'disconnected', self::url() ) );
		exit;
	}

	/** Where the site's status shows in WordPress: the administrators' own choice. */
	const DISPLAY_OPTION = 'canary_warden_display';

	/**
	 * Whether the site's status may show in a place (both on unless an
	 * administrator turned it off here).
	 *
	 * @param string $place admin_bar / dashboard.
	 * @return bool
	 */
	public static function shows( $place ) {
		$display = get_option( self::DISPLAY_OPTION, array() );

		return ! is_array( $display ) || ! isset( $display[ $place ] ) || (bool) $display[ $place ];
	}

	public static function save_display() {
		self::guard( 'canary_warden_display' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by guard() above (check_admin_referer).
		update_option(
			self::DISPLAY_OPTION,
			array(
				'admin_bar' => ! empty( $_POST['admin_bar'] ),
				'dashboard' => ! empty( $_POST['dashboard'] ),
			),
			false
		);
		// phpcs:enable

		wp_safe_redirect( add_query_arg( 'canary_warden', 'display_saved', self::url() ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$connection = Canary_Warden_Connection::get();
		$notice     = isset( $_GET['canary_warden'] ) ? sanitize_key( wp_unslash( $_GET['canary_warden'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$format     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="wrap cw-page">
			<div class="cw-header">
				<?php self::mark(); ?>
				<div>
					<h1>Canary Warden</h1>
					<p><?php esc_html_e( 'Checks this site from the inside: health, PHP errors, forms and captchas.', 'canary-warden' ); ?></p>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( 'connected' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Key saved. Go back to Canary Warden and click "Check connection".', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'invalid' === $notice ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'That is not a valid connection key. Copy it again from Canary Warden.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'linked' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Connected. Canary Warden checks the site within a minute.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'connect_canceled' === $notice ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Canceled. The site is not connected.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'connect_expired' === $notice ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'That took too long or was started elsewhere. Click "Connect to Canary Warden" again.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'connect_failed' === $notice ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Canary Warden could not be reached to finish connecting. Try again, or paste the connection key instead.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'display_saved' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Saved.', 'canary-warden' ); ?></p></div>
			<?php elseif ( 'disconnected' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Disconnected. Canary Warden can no longer call this site.', 'canary-warden' ); ?></p></div>
			<?php endif; ?>

			<?php if ( null !== $connection ) : ?>
				<?php
				$last  = empty( $connection['last_call_at'] ) ? 0 : (int) $connection['last_call_at'];
				$quiet = time() - max( $last, (int) $connection['connected_at'] ) > Canary_Warden_Site_Status::QUIET_AFTER;
				?>
				<div class="cw-card">
					<div class="cw-card-body">
						<p class="cw-status">
							<span class="cw-dot<?php echo $quiet ? ' is-quiet' : ''; ?>" aria-hidden="true"></span>
							<strong><?php echo $quiet ? esc_html__( 'Connected, but no call lately', 'canary-warden' ) : esc_html__( 'Connected', 'canary-warden' ); ?></strong>
						</p>
						<dl class="cw-facts">
							<dt><?php esc_html_e( 'Connected to', 'canary-warden' ); ?></dt>
							<dd><?php echo esc_html( (string) wp_parse_url( $connection['app'], PHP_URL_HOST ) ); ?></dd>
							<dt><?php esc_html_e( 'Key saved', 'canary-warden' ); ?></dt>
							<dd><?php echo esc_html( wp_date( $format, (int) $connection['connected_at'] ) ); ?></dd>
							<dt><?php esc_html_e( 'Last call from Canary Warden', 'canary-warden' ); ?></dt>
							<dd><?php echo 0 === $last ? esc_html__( 'None yet', 'canary-warden' ) : esc_html( wp_date( $format, $last ) ); ?></dd>
						</dl>
						<?php if ( $quiet ) : ?>
							<p class="cw-muted"><?php esc_html_e( 'Canary Warden normally calls every hour. A security plugin or firewall may be blocking it: see Tools → Site Health.', 'canary-warden' ); ?></p>
						<?php endif; ?>
					</div>
					<div class="cw-card-footer">
						<details class="cw-details">
							<summary><?php esc_html_e( 'Use a new key', 'canary-warden' ); ?></summary>
							<p class="cw-muted"><?php esc_html_e( 'After you made a new key in Canary Warden, connect again or paste the new key here. The old key stops working there as soon as the new one is made.', 'canary-warden' ); ?></p>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( Canary_Warden_Connect::START ); ?>">
								<?php wp_nonce_field( Canary_Warden_Connect::START ); ?>
								<button type="submit" class="button cw-button"><?php esc_html_e( 'Connect to Canary Warden again', 'canary-warden' ); ?></button>
							</form>
							<p class="cw-or"><?php esc_html_e( 'or paste the new key:', 'canary-warden' ); ?></p>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="canary_warden_connect">
								<?php wp_nonce_field( 'canary_warden_connect' ); ?>
								<textarea name="connection_key" rows="3" class="large-text code" required autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'New connection key', 'canary-warden' ); ?>"></textarea>
								<button type="submit" class="button cw-button"><?php esc_html_e( 'Save the new key', 'canary-warden' ); ?></button>
							</form>
						</details>
					</div>
				</div>

				<div class="cw-card">
					<div class="cw-card-body">
						<h2><?php esc_html_e( 'Show in WordPress', 'canary-warden' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="canary_warden_display">
							<?php wp_nonce_field( 'canary_warden_display' ); ?>
							<p><label><input type="checkbox" name="admin_bar" value="1" <?php checked( self::shows( 'admin_bar' ) ); ?>> <?php esc_html_e( 'The site\'s status in the admin bar, for administrators', 'canary-warden' ); ?></label></p>
							<p><label><input type="checkbox" name="dashboard" value="1" <?php checked( self::shows( 'dashboard' ) ); ?>> <?php esc_html_e( 'The status box on the dashboard, for administrators', 'canary-warden' ); ?></label></p>
							<button type="submit" class="button cw-button"><?php esc_html_e( 'Save', 'canary-warden' ); ?></button>
						</form>
					</div>
				</div>

				<div class="cw-disconnect">
					<span class="cw-muted"><?php esc_html_e( 'Disconnecting stops every check that looks inside this site.', 'canary-warden' ); ?></span>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cw-confirm="<?php esc_attr_e( 'Disconnect this site from Canary Warden?', 'canary-warden' ); ?>">
						<input type="hidden" name="action" value="canary_warden_disconnect">
						<?php wp_nonce_field( 'canary_warden_disconnect' ); ?>
						<button type="submit" class="button-link cw-link-delete"><?php esc_html_e( 'Disconnect', 'canary-warden' ); ?></button>
					</form>
				</div>
			<?php else : ?>
				<div class="cw-card">
					<div class="cw-card-body">
						<h2><?php esc_html_e( 'Connect this site', 'canary-warden' ); ?></h2>
						<p class="cw-muted"><?php esc_html_e( 'You sign in to Canary Warden, pick the workspace and come back here. No key to copy.', 'canary-warden' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Canary_Warden_Connect::START ); ?>">
							<?php wp_nonce_field( Canary_Warden_Connect::START ); ?>
							<button type="submit" class="button cw-button-brand"><?php self::mark(); ?><?php esc_html_e( 'Connect to Canary Warden', 'canary-warden' ); ?></button>
						</form>
					</div>
					<div class="cw-card-footer">
						<details class="cw-details">
							<summary><?php esc_html_e( 'Or paste a connection key', 'canary-warden' ); ?></summary>
							<p class="cw-muted"><?php esc_html_e( 'Paste the connection key from your site\'s page in Canary Warden.', 'canary-warden' ); ?></p>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="canary_warden_connect">
								<?php wp_nonce_field( 'canary_warden_connect' ); ?>
								<textarea name="connection_key" rows="3" class="large-text code" required autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Connection key', 'canary-warden' ); ?>"></textarea>
								<button type="submit" class="button cw-button"><?php esc_html_e( 'Connect', 'canary-warden' ); ?></button>
							</form>
						</details>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The Canary Warden mark (assets/logo-mark.svg): the bird in its own
	 * colors, the heartbeat line in the text color.
	 */
	private static function mark() {
		echo wp_kses( self::mark_svg( 'cw-mark' ), self::svg_tags() );
	}

	/**
	 * The tags and attributes the mark uses, for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function svg_tags() {
		return array(
			'svg'  => array(
				'xmlns'       => true,
				'viewbox'     => true,
				'class'       => true,
				'style'       => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'path' => array(
				'd'    => true,
				'fill' => true,
			),
		);
	}

	/**
	 * The mark's markup (our own static file), or '' when it can't be read.
	 *
	 * @param string $class CSS class.
	 * @param string $style Inline style.
	 * @return string
	 */
	public static function mark_svg( $class, $style = '' ) {
		$svg = file_get_contents( dirname( CANARY_WARDEN_FILE ) . '/assets/logo-mark.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own file.

		if ( false === $svg ) {
			return '';
		}

		return str_replace( '<svg ', '<svg class="' . esc_attr( $class ) . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . ' ', trim( $svg ) );
	}

	/**
	 * The page's styles, on that page only.
	 *
	 * @param string $hook_suffix The admin page.
	 */
	public static function styles( $hook_suffix ) {
		if ( 'settings_page_' . self::PAGE !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'canary-warden-admin', plugins_url( 'assets/admin.css', CANARY_WARDEN_FILE ), array(), CANARY_WARDEN_VERSION );
		wp_enqueue_script( 'canary-warden-admin', plugins_url( 'assets/admin.js', CANARY_WARDEN_FILE ), array(), CANARY_WARDEN_VERSION, true );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'canary-warden' ), 403 );
		}

		check_admin_referer( $action );
	}

	private static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}
}
