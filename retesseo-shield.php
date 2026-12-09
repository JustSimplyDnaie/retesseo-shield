<?php
/**
 * Plugin Name:       Retesseo Shield - Antispam, privacy and cookies
 * Plugin URI:        https://github.com/JustSimplyDnaie/retesseo-shield
 * Description:       Spam protection for comments, sign-ups and forms (signed time stamp, hidden field and scored rules), a cookie consent manager that holds back trackers and embeds until visitors agree (with a consent log), one place for the site's privacy and cookie policies, hardening (private user names, XML-RPC off or limited), speed (theme files refreshed by file time, Clear caches, WebP images, no emoji script, trackers started after the first interaction) and Cloudflare Turnstile bot checks on sign-in, sign-up, comment and contact forms. Open source (GPL-2.0-or-later): a Retesseo project, maintained by JustSimplyDnaie (https://dnaie.com).
 * Version:           2026.12.11
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Retesseo
 * Author URI:        https://retesseo.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       retesseo-shield
 *
 * Retesseo Shield: a Retesseo project (https://retesseo.com), open source, maintained by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

define( 'SSS_VERSION', '2026.12.11' );
define( 'SSS_FILE', __FILE__ );
define( 'SSS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SSS_URL', plugin_dir_url( __FILE__ ) );

require_once SSS_DIR . 'includes/class-sss-settings.php';
require_once SSS_DIR . 'includes/class-sss-antispam.php';
require_once SSS_DIR . 'includes/class-sss-consent-log.php';
require_once SSS_DIR . 'includes/class-sss-consent.php';
require_once SSS_DIR . 'includes/class-sss-policies.php';
require_once SSS_DIR . 'includes/class-sss-hardening.php';
require_once SSS_DIR . 'includes/class-sss-speed.php';
require_once SSS_DIR . 'includes/class-sss-images.php';
require_once SSS_DIR . 'includes/class-sss-turnstile.php';
require_once SSS_DIR . 'includes/class-sss-admin.php';

register_activation_hook( __FILE__, array( 'SSS_Settings', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SSS_Settings', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'SSS_Settings', 'maybe_upgrade' ), 5 );
add_action( 'plugins_loaded', array( 'SSS_Antispam', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Consent', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Consent_Log', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Policies', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Hardening', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Speed', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Images', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Turnstile', 'init' ), 20 );
add_action( 'plugins_loaded', array( 'SSS_Admin', 'init' ), 20 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SSS_DIR . 'includes/class-sss-cli.php';
}
