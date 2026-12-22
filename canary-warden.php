<?php
/**
 * Plugin Name:       Canary Warden
 * Plugin URI:        https://canarywarden.com/help/wordpress
 * Description:       Lets Canary Warden check this site from the inside: its health (updates waiting, PHP and WordPress versions, administrators, risky settings, PHP errors, changed WordPress core files) and whether your forms really submit and their captcha works, without sending email. Shows this site's checks in the WordPress dashboard.
 * Version:           1.5.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Canary Warden
 * Author URI:        https://canarywarden.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       canary-warden
 *
 * @package CanaryWarden
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CANARY_WARDEN_VERSION', '1.5.1' );
define( 'CANARY_WARDEN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-canary-warden-signature.php';
require_once __DIR__ . '/includes/class-canary-warden-connection.php';
require_once __DIR__ . '/includes/class-canary-warden-nonces.php';
require_once __DIR__ . '/includes/class-canary-warden-test-mode.php';
require_once __DIR__ . '/includes/class-canary-warden-stats.php';
require_once __DIR__ . '/includes/class-canary-warden-mail.php';
require_once __DIR__ . '/includes/class-canary-warden-errors.php';
require_once __DIR__ . '/includes/forms/class-canary-warden-gravity-forms.php';
require_once __DIR__ . '/includes/forms/class-canary-warden-contact-form-7.php';
require_once __DIR__ . '/includes/forms/class-canary-warden-wpforms.php';
require_once __DIR__ . '/includes/class-canary-warden-captcha-health.php';
require_once __DIR__ . '/includes/class-canary-warden-captcha-answers.php';
require_once __DIR__ . '/includes/class-canary-warden-core-files.php';
require_once __DIR__ . '/includes/class-canary-warden-site-health.php';
require_once __DIR__ . '/includes/class-canary-warden-site-status.php';
require_once __DIR__ . '/includes/class-canary-warden-dashboard.php';
require_once __DIR__ . '/includes/class-canary-warden-admin-bar.php';
require_once __DIR__ . '/includes/class-canary-warden-updates.php';
require_once __DIR__ . '/includes/class-canary-warden-api.php';
require_once __DIR__ . '/includes/class-canary-warden-admin.php';
require_once __DIR__ . '/includes/class-canary-warden-connect.php';

Canary_Warden_Errors::boot();
Canary_Warden_Api::boot();
Canary_Warden_Stats::boot();
Canary_Warden_Mail::boot();
Canary_Warden_Captcha_Answers::boot();
Canary_Warden_Updates::boot();
Canary_Warden_Admin_Bar::boot();

// WordPress updated: its files changed on purpose, so look again at the next call.
add_action( '_core_updated_successfully', array( 'Canary_Warden_Core_Files', 'forget' ) );

add_action( 'plugins_loaded', array( 'Canary_Warden_Stats', 'maybe_install' ) );
add_action(
	'plugins_loaded',
	function () {
		foreach ( Canary_Warden_Api::form_adapters() as $adapter ) {
			if ( $adapter::is_available() ) {
				$adapter::count_traffic();
			}
		}
	},
	20
);

if ( is_admin() ) {
	Canary_Warden_Admin::boot();
	Canary_Warden_Connect::boot();
	Canary_Warden_Dashboard::boot();
	Canary_Warden_Site_Status::boot();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-canary-warden-cli.php';
	WP_CLI::add_command( 'canary-warden', 'Canary_Warden_Cli' );
}
