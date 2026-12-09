<?php
/**
 * Uninstall: removes Shield's settings, consent log, antispam data and scheduled jobs.
 * WebP copies (*.png.webp, *.jpg.webp) stay in uploads; run `wp shield images clean` first to remove them.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'sss_settings', 'sss_db_version', 'sss_seen', 'sss_migrated', 'sss_cache_stamp', 'sss_cache_cleared', 'sss_images_batch', 'sss_turnstile_secret', 'sss_turnstile_log', 'sss_turnstile_stats', 'sss_spam_held', 'sss_spam_out', 'sss_spam_fields' ) as $sss_option ) {
	delete_option( $sss_option );
}
foreach ( array( 'sss_spam_rules', 'sss_spam_stats', 'sss_spam_off' ) as $sss_option ) {
	delete_site_option( $sss_option );
}
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sss_consent_log' ); // phpcs:ignore WordPress.DB
wp_clear_scheduled_hook( 'sss_daily' );
wp_clear_scheduled_hook( 'sss_images_batch' );
wp_clear_scheduled_hook( 'sss_images_attachment' );
wp_clear_scheduled_hook( 'sss_images_file' );
