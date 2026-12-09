<?php
/**
 * Retesseo Shield WP-CLI commands (the command stays `wp shield`).
 *
 * WP-CLI: wp shield status | wp shield set <spam|consent|policies|hardening|speed|turnstile> < json | wp shield import-surecookie | wp shield reask
 *         wp shield clear-caches | wp shield images <build|status|clean> [--force] [--quality=82]
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_CLI {

	/** Show settings and figures as JSON. */
	public function status() {
		$f = SSS_Consent_Log::filters( array() );
		WP_CLI::line(
			wp_json_encode(
				array(
					'version'     => SSS_VERSION,
					'antispam'    => array( 'active' => SSS_Antispam::takes_over(), 'off' => SSS_Antispam::off(), 'totals30' => SSS_Antispam::totals(), 'held' => count( SSS_Antispam::held() ) ),
					'consent'     => SSS_Settings::get( 'consent' ),
					'shown'       => SSS_Consent::shown(),
					'seen'        => SSS_Consent::seen(),
					'log'         => SSS_Consent_Log::counts( $f ),
					'policies'    => SSS_Settings::get( 'policies' ),
					'policy_urls' => SSS_Policies::urls(),
					'hardening'   => SSS_Settings::get( 'hardening' ) + array( 'xmlrpc_now' => SSS_Hardening::xmlrpc_mode() ),
					'speed'       => SSS_Settings::get( 'speed' ) + array( 'stamp' => (int) get_option( SSS_Speed::STAMP, 0 ), 'cleared' => get_option( SSS_Speed::CLEARED ), 'old_plugins' => array_keys( array_filter( array( 'clear-cache-for-widgets' => function_exists( 'ccfm_show_src_version' ) ) ) ) ),
					'turnstile'   => SSS_Settings::get( 'turnstile' ) + array( 'secret_set' => '' !== SSS_Turnstile::secret(), 'working' => SSS_Turnstile::on(), 'totals30' => SSS_Turnstile::totals() ),
					'migrated'    => get_option( 'sss_migrated' ),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/**
	 * Merge JSON from stdin into one part of the settings.
	 *
	 * <part>
	 * : spam, consent, policies, hardening, speed or turnstile
	 *
	 * For turnstile, a "secret" key in the JSON is stored apart from the settings and never printed.
	 */
	public function set( $args ) {
		$part = $args[0] ?? '';
		if ( ! in_array( $part, array( 'spam', 'consent', 'policies', 'hardening', 'speed', 'turnstile' ), true ) ) {
			WP_CLI::error( 'Part must be spam, consent, policies, hardening, speed or turnstile.' );
		}
		$j = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $j ) ) {
			WP_CLI::error( 'Send a JSON object on stdin.' );
		}
		if ( 'turnstile' === $part && array_key_exists( 'secret', $j ) ) {
			SSS_Turnstile::set_secret( (string) $j['secret'] );
			unset( $j['secret'] );
		}
		SSS_Settings::patch( $part, $j );
		WP_CLI::success( $part . ' updated.' );
	}

	/**
	 * Clear this site's caches and move the theme files' ?ver= on.
	 *
	 * @subcommand clear-caches
	 */
	public function clear_caches() {
		WP_CLI::success( 'Cleared: ' . implode( ', ', SSS_Speed::clear( 'WP-CLI' ) ) );
	}

	/**
	 * WebP copies of uploads.
	 *
	 * <action>
	 * : build (make missing copies), status (count them) or clean (delete every copy).
	 *
	 * [--force]
	 * : With build: remake copies that already exist.
	 *
	 * [--quality=<n>]
	 * : With build: WebP quality, 50-95. Default 82.
	 */
	public function images( $args, $assoc ) {
		$a = $args[0] ?? 'status';
		if ( ! in_array( $a, array( 'build', 'status', 'clean' ), true ) ) {
			WP_CLI::error( 'build, status or clean.' );
		}
		SSS_Images::cli( $a, $assoc );
	}

	/** Copy SureCookie's consent log into Shield's (skips rows already copied). */
	public function import_surecookie() {
		$n = SSS_Consent_Log::import_surecookie();
		false === $n ? WP_CLI::warning( 'No SureCookie log table.' ) : WP_CLI::success( $n . ' records imported.' );
	}

	/** Ask every visitor again (new policy revision). */
	public function reask( $args, $assoc ) {
		SSS_Policies::bump( $assoc['why'] ?? 'asked again from WP-CLI' );
		WP_CLI::success( 'Revision now ' . SSS_Settings::get( 'consent' )['revision'] );
	}
}

WP_CLI::add_command( 'shield', 'SSS_CLI', array( 'shortdesc' => 'Retesseo Shield: antispam, cookie consent, policies, hardening, speed and Turnstile.' ) );
