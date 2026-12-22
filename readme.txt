=== Canary Warden ===
Contributors: canarywarden
Tags: monitoring, site health, uptime, security, forms
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets Canary Warden check your site from the inside: health, updates, PHP errors, changed core files, and whether forms and captchas really work.

== Description ==

[Canary Warden](https://canarywarden.com) monitors websites for agencies and freelancers. This plugin connects a WordPress site to a Canary Warden account so it can check things only the site itself knows:

* The site's health: WordPress, plugin and theme updates waiting, PHP and WordPress versions, who is an administrator, and risky settings (debug output shown to visitors, file editing in wp-admin, search engines blocked…). Reading them changes none of your settings or content.
* Changed WordPress core files and extra PHP files in wp-admin and wp-includes, compared once a day with the fingerprints wordpress.org publishes.
* Test submissions of your Gravity Forms, Contact Form 7 and WPForms forms, without sending any email and without keeping the entry.
* PHP errors that stop a page (fatal errors, uncaught exceptions), counted per hour with the plugin or theme they come from. An error's message is kept only when it is one of PHP's own error texts, rebuilt with every name in it replaced. The page's path is kept without its query string, and only the parts that are the site's own (its published pages and posts, WordPress words) stay: anything else, such as an order number or a name, is replaced. See Privacy below.
* What real visitors run into: submissions, spam, captcha refusals and failed notification emails, counted per hour.
* Whether your reCAPTCHA, hCaptcha or Turnstile setup works, refuses every visitor, or lets submissions through unchecked.
* Once the site is connected: a status box in the WordPress dashboard with this site's checks and the WordPress problems found, and the site's status in the admin bar, for administrators.
* Checks right after updates: when WordPress, a plugin or a theme is updated, Canary Warden checks the site at once, so an update that breaks it is caught within a minute.
* Once the site is connected: a test on WordPress's own Site Health page that warns when Canary Warden stops reaching the site (a security plugin or firewall blocking it, for example).

The plugin needs a Canary Warden account (there is a free plan). It only answers calls signed with your site's connection key.

== Installation ==

1. Install and activate the plugin.
2. In WordPress, go to Settings → Canary Warden and click "Connect to Canary Warden".
3. Sign in to Canary Warden, pick the workspace and approve the site. You come back to WordPress connected, and Canary Warden checks the site within a minute.

You can also connect with a key: copy the connection key from the site's WordPress check in Canary Warden, then paste it under "Or paste a connection key" on the settings page, or run `wp canary-warden connect <key>`.

== Frequently Asked Questions ==

= Does it slow my site down? =

No. Until the site is connected it does nothing on normal page views. Once connected, it only adds to small counters: form submissions, fatal PHP errors, notification emails that failed, and what the captcha service answered when the site checked a visitor's captcha. The admin bar status and the dashboard box are read from a saved copy, so they never call Canary Warden. Checks run only when Canary Warden calls the site, and the core file comparison runs at most once a day.

= Does it change anything on my site? =

No. Health checks change none of your settings or content. Test form submissions are recognized and cleaned up: no email is sent, other plugins' integrations (CRMs, newsletters, webhooks) don't run for them, a post the form creates stays a draft, and the test entry is deleted right away.

= Canary Warden says it can't reach my site. What now? =

Open Tools → Site Health in WordPress: the plugin's test says when Canary Warden last called. Security plugins and firewalls (including your host's) sometimes block requests to the REST API; allow requests to `/?rest_route=/canary-warden/v1/`, the address Canary Warden calls. Every request is signed with your site's connection key, and anything unsigned is refused. Then click "Check connection" on the site's page in Canary Warden.

= What happens when I disconnect or delete the plugin? =

Disconnecting stops all checks and empties the plugin's counters and recorded PHP errors. Deleting the plugin removes its settings, counters and tables from the database (on every site of a network).

== Screenshots ==

1. The Canary Warden box in the WordPress dashboard: this site's checks and the WordPress problems found.
2. The site's status in the admin bar, with the checks that need a look.
3. Settings → Canary Warden once the site is connected.
4. Connecting a site: sign in to Canary Warden and pick the workspace, no key to copy.

== External services ==

This plugin connects to the following services. Nothing is sent until the site is connected to a Canary Warden account or an administrator clicks "Connect to Canary Warden".

* **Canary Warden** (https://app.canarywarden.com, the service at https://canarywarden.com that the site is connected to). Canary Warden calls the site's REST API (`/?rest_route=/canary-warden/v1/…`) with requests signed with the site's connection key and receives only what is listed below. The plugin itself contacts Canary Warden in three cases: when an administrator clicks "Connect to Canary Warden" (the browser opens `/wordpress/connect` with the site's address, the address to come back to and a random one-time state; the plugin then sends the one-time code it got back and the site's address to `/wordpress/connect/token` to receive its connection key); when a PHP error stops a page (`/wordpress/errors`, at most 10 an hour); and after WordPress, a plugin or a theme is installed or updated (`/wordpress/updated`, at most 10 an hour). Those two notices carry only the site's ID, are signed and are sent over HTTPS only. [Terms of service](https://canarywarden.com/terms), [privacy policy](https://canarywarden.com/privacy).
* **WordPress.org** (api.wordpress.org), once a day, to download the official checksums of WordPress core files for your version (WordPress's own `get_core_checksums()`). No site data is sent. When Canary Warden reads the site's health and WordPress's own update check is more than 12 hours old, the plugin runs that check (`wp_version_check()`, `wp_update_plugins()`, `wp_update_themes()`), which sends what WordPress normally sends to look for updates. [Privacy policy](https://wordpress.org/about/privacy/).
* **Google reCAPTCHA** (www.google.com/recaptcha/api/siteverify and recaptchaenterprise.googleapis.com), only when the site uses reCAPTCHA and Canary Warden checks it. For reCAPTCHA v2 and v3 the plugin sends your secret key with a made-up test token to see whether the key works. For reCAPTCHA Enterprise set up in the Gravity Forms reCAPTCHA add-on, the plugin reads the key's settings (its type and allowed domains) from Google with the project number, the site key and the add-on's own Google access token; when that token is due, the plugin asks the add-on to renew it first, which the add-on does through Gravity Forms' own service (see Gravity Forms' [terms](https://www.gravityforms.com/terms-and-conditions/) and [privacy policy](https://www.gravityforms.com/privacy/)), as it does for a real submission. No visitor data is sent. [Terms](https://policies.google.com/terms), [privacy policy](https://policies.google.com/privacy).
* **Cloudflare Turnstile** (challenges.cloudflare.com), the same check for Turnstile keys: the secret key with a made-up test token. [Terms](https://www.cloudflare.com/website-terms/), [privacy policy](https://www.cloudflare.com/privacypolicy/).
* **hCaptcha** (api.hcaptcha.com), the same check for hCaptcha keys: the secret key with a made-up test token. [Terms](https://www.hcaptcha.com/terms), [privacy policy](https://www.hcaptcha.com/privacy).

= What Canary Warden receives =

Only when it asks, with a signed request:

* Status: the site's ID, the plugin, WordPress and PHP versions, the site's address, the active form plugins with their versions, and the plugin that replaces WordPress's wp_mail() function, if any (its folder name).
* Health report: WordPress's version and updates waiting; every installed plugin and theme (folder and file, name, version, active or not, update waiting, automatic updates on or off); the administrators' user ID, username, display name and sign-up date; settings (debug mode and whether its output or log is public, file editing in wp-admin, XML-RPC, search engines blocked, HTTPS, a user named "admin", sign-ups as administrator), the security plugins in use, the environment type, whether it is a network, when WordPress last looked for updates; changed and missing WordPress core files (paths only) and the language they were compared in; and the PHP errors of the last 7 days (see Privacy below), each with its type, kept message, file, line, plugin or theme, cleaned page path, kind of request (front, admin, AJAX, REST, cron, WP-CLI), first and last time seen, counts, and when Canary Warden last reloaded the page.
* Hourly counters per form: submissions, failed validations, spam, captchas refused, failed or skipped, captcha answers (accepted, refused, the site's key refused, unreachable, reCAPTCHA v3 score bands), notifications sent and failed, and those a mail plugin's service refused that WordPress sent itself; for the whole site, emails WordPress failed to send and PHP errors.
* Test submissions it asks for: the result, the form's title, whether the form keeps entries and whether the test entry was deleted, how long it took, field labels with validation messages, a field type the test can't fill, each notification's name with how many recipients it has (never the addresses), the other plugins' functions that were held back for the test, and messages from the form plugin.
* Captcha setup: for each captcha the form and login plugins use, the provider, the site key (never the secret key), which forms it protects, and whether the secret key works; for reCAPTCHA Enterprise, the key's type and allowed domains; and messages from the captcha service.

Messages from a form plugin or a captcha service are about the test's made-up values, and email addresses, web addresses' paths, IP addresses, long numbers and anything that looks like a token are removed from them.

== Privacy ==

Nothing is read, kept or sent before the site is connected. The plugin never sends what visitors type into forms, their IP addresses, cookies or user agents.

When a PHP error stops a page, the plugin keeps (and Canary Warden receives) only what finds the cause, cleaned before it is stored:

* The message, only when it is one of PHP's own error texts, and then rebuilt from PHP's template rather than copied: every name in it becomes "[name]", and only PHP's type names and the sizes PHP fills in stay. So "Call to undefined function acme_render()" is kept as "Call to undefined function [name]()" and "Allowed memory size of 134217728 bytes exhausted" stays as it is. Any other message, such as text a plugin or theme put in an exception or passed to trigger_error(), or a database error, is replaced by "[message removed]"; an exception keeps only its class name.
* The page's path, never its query string. A path stays whole only when it is the address of one of the site's published, public pages or posts (anyone can open it). Otherwise only the parts that are the site's own stay (WordPress and WooCommerce words, the site's post type and category bases, published pages' names, WordPress's own files such as wp-login.php or a file that exists in wp-admin, and sitemaps named after the site's content types), and every other part becomes "[part]": /my-account/view-order/4821/ is kept as /my-account/view-order/[part]/.
* The error's type, file (relative to WordPress), line, the plugin or theme it comes from, and how often it happened.

Captcha answers: when a form or login plugin checks a visitor's captcha, the plugin notes the service's verdict (accepted, refused, the site's key refused, unreachable, and reCAPTCHA v3 score bands) as a count. It never keeps the token, keys or anything about the visitor.

Test submissions use made-up values and an address on Canary Warden's domain; no email is sent and the test entry is deleted.

Disconnecting empties the counters and recorded errors; errors and counters are also deleted after 35 days. The admin bar item and the dashboard box can be turned off on the settings page. The plugin adds suggested text to the site's privacy policy guide (Settings → Privacy).

== Changelog ==

= 1.5.1 =

* Captcha health no longer stops with a PHP error on sites running an older version of Gravity Forms' reCAPTCHA add-on.

= 1.5.0 =

* Form notification emails count as sent when WordPress's own mailer sent them, even if a mail plugin that replaces wp_mail() answered "failed" (wpMandrill does this when Mandrill refuses an email and WordPress then sends it itself). Such emails are counted as a fallback, so Canary Warden can tell you the mail service refuses them.
* Canary Warden is told which plugin, if any, replaces WordPress's wp_mail() function.

= 1.4.1 =

* PHP errors: a message is kept only when it is one of PHP's own error texts, rebuilt from PHP's template with every name replaced; any other message (an exception's, trigger_error()'s or a database error's text) is replaced by "[message removed]". A page's path stays whole only for the site's published pages and posts; other parts, such as an order number or a name, become "[part]".
* Signed requests from Canary Warden are refused when they can't be remembered safely, instead of being checked another way, and Canary Warden's page rechecks are single use too.
* WPForms test submissions on forms set to "Go to URL" or "Show page" no longer end before the test entry is deleted.
* Nothing is shown in the admin bar or on the Site Health page, and no captcha answer is read, until the site is connected; the admin bar item and the dashboard box can be turned off on the settings page. Disconnecting empties the counters and recorded errors.
* The readme lists everything Canary Warden receives.
* The plugin's notices to Canary Warden go over HTTPS only, and a few limits and checks are now atomic.
* Deleting the plugin on a network cleans every site.

= 1.4.0 =

* Counts what reCAPTCHA (v2, v3, Enterprise), hCaptcha and Cloudflare Turnstile answer when the site checks a real visitor's captcha: accepted, refused, the site's key refused, or the service unreachable, plus reCAPTCHA v3 scores in five bands. Only the counts are kept, never the token, keys or anything about the visitor. Works with any form or login plugin that checks captchas through WordPress.

= 1.2.1 =

* PHP error messages are cleaned before they are kept: email addresses, IP addresses, query strings, long numbers, tokens and quoted text are removed.
* Gravity Forms test submissions no longer run other plugins' code that reacts to every submission (CRMs, webhooks, mailing lists); it is listed as skipped, as for Contact Form 7 and WPForms.
* Signed requests from Canary Warden are remembered in a small table, so two copies of one request can never both be accepted.
* Test submissions are safer: mail add-ons and mailer plugins can't send a test notification, Gravity Forms' Akismet check is skipped, a post the form creates stays a draft (and a test tag is removed with it), the test entry is deleted even when something fails after it was saved, and Gravity Forms credit card fields count as payment forms (never submitted).
* Error messages from a failed test submission are cleaned like PHP error messages.
* Settings page: the Disconnect confirmation is a script file, and the logo is escaped.

= 1.2.0 =

* The dashboard status box uses Canary Warden's words: website, server, heartbeat, form and SSL checks read Up, Degraded or Down, and all other checks read OK, Warning or Problem. The site reads Down only when one of those first checks is down.
* The dashboard box lists the problems Canary Warden's WordPress check found (updates waiting, PHP errors, known vulnerabilities, risky settings), and the admin bar shows the site's status with the checks that have a problem (a gray "Not connected" dot until the site is connected).
* After WordPress, a plugin or a theme is updated, Canary Warden checks the site right away.
* A Site Health test (Tools → Site Health) warns when the site isn't connected or Canary Warden hasn't reached it for 3 hours, and the Info tab shows the connection.
* A clearer settings page with the Canary Warden logo: the connection's state at a glance, and Disconnect asks before it acts.

= 1.1.0 =

* "Connect to Canary Warden" on the settings page: sign in to Canary Warden and approve the site, no key to copy. Pasting a key still works.
* "Use a new key" on a connected site, after making a new key in Canary Warden.

= 1.0.0 =
* First stable release: installation steps, FAQ, the external services this plugin talks to, and suggested privacy policy text in Settings → Privacy.

= 0.12.0 =
* Once a day, compares WordPress's own files with the fingerprints wordpress.org publishes for your version, and reports changed core files and extra PHP files in wp-admin and wp-includes (a common sign of a break-in). Plugins, themes and uploads are not looked at.

= 0.11.0 =
* Shows a status box in the WordPress dashboard for administrators: this site's checks, their status and open incidents, as last reported. Opening the dashboard never contacts the monitoring service. It can be turned off from the site's page in the app.

= 0.10.0 =
* Counts PHP errors that stop a page (fatal errors, uncaught exceptions) on every page, with the plugin or theme they come from, so Canary Warden can tell you when something breaks.

= 0.9.0 =
* Captcha checks also read the login captcha plugins: Wordfence Login Security (including its test mode, which blocks nobody), Simple Cloudflare Turnstile, hCaptcha for WP, Advanced Google reCAPTCHA and Login No Captcha reCAPTCHA, with the WordPress and WooCommerce forms each protects.

= 0.8.0 =
* Captcha checks also read Contact Form 7 (reCAPTCHA, Turnstile) and WPForms (reCAPTCHA, hCaptcha, Turnstile), test Turnstile secrets and spot the providers' public test keys, which let every visitor through.
* reCAPTCHA and hCaptcha secrets are no longer reported as working: those providers no longer say whether a secret is valid without a real visitor.

= 0.7.0 =
* Site health: updates waiting, PHP and WordPress versions, administrators, risky settings and security plugins in use.

= 0.6.0 =
* Test submissions and real-visitor counts for Contact Form 7 and WPForms forms.
* Integrations hooked to a test submission (Flamingo, newsletter and CRM add-ons) are skipped and listed.

= 0.4.0 =
* Checks whether reCAPTCHA works (secret key, Enterprise key and its domains).
* Counts submissions that went through without a captcha check.

= 0.3.0 =
* Counts real visitors' submissions, spam, captcha refusals and notification emails.

= 0.2.0 =
* Test submissions of Gravity Forms forms, with no email sent.

= 0.1.0 =
* Connection to Canary Warden with a signed key.
