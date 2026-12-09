<?php
/**
 * Settings, defaults, activation and one-off migrations.
 *
 * Everything lives in one option (sss_settings) with parts: spam, consent, policies, hardening and speed.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Settings {

	const OPTION = 'sss_settings';
	const DBV    = 'sss_db_version';

	public static function defaults() {
		return array(
			'spam'     => array(
				'comments' => 1,
				'signups'  => 1,
				'forms'    => 1,
				'share'    => 1,
				'extra'    => '',
			),
			'consent'  => array(
				'enabled'      => 0,
				'mode'         => 'banner', // banner = ask with a banner; embeds = no banner, only "show map/video" placeholders.
				'show'         => array( 'functional' => 0, 'analytics' => 0, 'marketing' => 0 ), // Offered anyway when a service of that kind is found.
				'labels'       => array(
					'functional' => array( 'Functional', 'Maps and other content from other websites, and features that remember your choices.' ),
					'analytics'  => array( 'Analytics', 'Help us see how the site is used (which pages are visited, where people get stuck) so we can improve it.' ),
					'marketing'  => array( 'Marketing', 'Used by advertising and social media services to measure ads and show you relevant ones.' ),
				),
				'texts'        => array(
					'title'    => 'Cookies on this site',
					'message'  => 'We use essential cookies to make this site work. With your OK, we’d also like to use optional cookies to understand how the site is used and to improve it. They’re only set if you accept.',
					'accept'   => 'Accept all',
					'reject'   => 'Reject all',
					'prefs'    => 'Choose',
					'save'     => 'Save my choices',
					'settings' => 'Cookie settings',
				),
				'theme'        => 'auto', // auto (follow the site / device) | light | dark.
				'accent'       => '',
				'position'     => 'corner', // corner | bar | center.
				'duration'     => 365,
				'revision'     => 1,
				'revised_at'   => 0,
				'gpc'          => 1,
				'gcm'          => 1,
				'log'          => 1,
				'keep_days'    => 730,
				'reconsent'    => 0, // Off since 2026.12.9: a wording change never asks people again ("Ask everyone again" still can).
				'ask_after'    => 0, // Choices made before this time (the last "Ask everyone again") no longer count.
				'family'       => '', // Parent domain shared by sites one organisation runs (e.g. example.com): one choice covers them all, and signed-in people's choice follows their account.
				'tint'         => 1, // A small green dot on "Accept all" and red on "Reject all" (same size and strength); 0 = plain.
				'footer_link'  => 1,
				'floating'     => 0,
				'off_services' => array(),
				'custom_block' => '',
				'scripts'      => array( 'functional' => '', 'analytics' => '', 'marketing' => '' ),
			),
			'hardening' => array(
				'users'  => 1,      // Hide user names (REST user list, ?author=N, users sitemap, oEmbed author) from visitors.
				'xmlrpc' => 'auto', // auto (limited with Jetpack, otherwise off) | off | limited | on.
			),
			'speed'     => array(
				'bust'  => 1, // Theme CSS/JS ?ver= = file time (or the last "Clear caches"), so changes reach browsers.
				'emoji' => 1, // No WordPress emoji script/styles.
				'delay' => 0, // HubSpot + Clarity start on the first interaction or after 7 s.
				'webp'  => 0, // WebP copies of uploads served on pages.
			),
			'turnstile' => array(
				'enabled'  => 0,
				'site_key' => '',        // The secret key is kept in its own option (sss_turnstile_secret), never in here.
				'mode'     => 'managed', // managed | non-interactive | invisible (as set on the Cloudflare widget).
				'forms'    => array(
					'login'           => 1,
					'register'        => 1,
					'lostpassword'    => 1,
					'comments'        => 1,
					'wc_login'        => 1,
					'wc_register'     => 1,
					'wc_lostpassword' => 1,
					'wc_checkout'     => 0,
					'contact'         => 1,
				),
				'allow'    => '',        // Always allowed: addresses or ranges, one per line.
			),
			'policies' => array(
				'mode'        => 'own', // own | external.
				'cookie_page' => 0,
				'privacy_url' => '',
				'cookie_url'  => '',
				'redirect'    => 1,
				'back'        => 0,
				'back_label'  => '',
				'back_url'    => '',
				'back_host'   => '',
				'back_param'  => '',
			),
		);
	}

	/** One part of the settings, merged over the defaults. */
	/** @var array|null */
	private static $cache = null;

	public static function get( $part ) {
		if ( null === self::$cache ) {
			$c           = get_option( self::OPTION, array() );
			self::$cache = is_array( $c ) ? $c : array();
		}
		$d = self::defaults();
		return self::merge( $d[ $part ] ?? array(), self::$cache[ $part ] ?? array() );
	}

	private static function merge( array $d, $v ) {
		if ( ! is_array( $v ) ) {
			return $d;
		}
		foreach ( $v as $k => $x ) {
			$d[ $k ] = ( isset( $d[ $k ] ) && is_array( $d[ $k ] ) && is_array( $x ) && ! array_is_list( $d[ $k ] ) ) ? self::merge( $d[ $k ], $x ) : $x;
		}
		return $d;
	}

	public static function set( $part, array $values ) {
		$all          = get_option( self::OPTION, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $part ] = $values;
		update_option( self::OPTION, $all, true );
		self::$cache = null;
	}

	/** Change a few keys of one part. */
	public static function patch( $part, array $values ) {
		self::set( $part, array_merge( self::get( $part ), $values ) );
	}

	public static function activate() {
		SSS_Consent_Log::install();
		update_option( self::DBV, SSS_VERSION, false );
		self::migrate();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'sss_daily' );
	}

	public static function maybe_upgrade() {
		if ( get_option( self::DBV ) !== SSS_VERSION ) {
			SSS_Consent_Log::install();
			update_option( self::DBV, SSS_VERSION, false );
			self::migrate();
		}
	}

	/** One-off imports, each remembered so it runs once. */
	public static function migrate() {
		$done = get_option( 'sss_migrated', array() );
		$done = is_array( $done ) ? $done : array();
		if ( empty( $done['surecookie'] ) ) {
			$n = SSS_Consent_Log::import_surecookie();
			if ( false !== $n ) {
				$done['surecookie'] = array( 't' => time(), 'n' => $n );
			}
		}
		if ( empty( $done['policy_pages'] ) ) {
			$p = self::get( 'policies' );
			if ( ! $p['cookie_page'] ) {
				$page = get_page_by_path( 'cookie-policy' );
				if ( $page && 'trash' !== $page->post_status ) {
					$p['cookie_page'] = (int) $page->ID;
					self::set( 'policies', $p );
				}
			}
			$done['policy_pages'] = array( 't' => time() );
		}
		// 2026.12.9: ask as rarely as allowed: 12 months, no new question for policy wording changes.
		if ( empty( $done['consent_v2'] ) ) {
			$c = self::get( 'consent' );
			$c['duration']  = max( 365, (int) $c['duration'] );
			$c['reconsent'] = 0;
			self::set( 'consent', $c );
			$done['consent_v2'] = array( 't' => time() );
		}
		update_option( 'sss_migrated', $done, false );
	}
}
