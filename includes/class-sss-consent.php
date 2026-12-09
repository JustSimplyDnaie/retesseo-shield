<?php
/**
 * Cookie consent manager.
 *
 * - Holds back trackers until the visitor agrees: the page's HTML is checked on its way out and any
 *   script from a known service (Google Tag Manager / Analytics, Microsoft Clarity, Jetpack Stats,
 *   Meta, TikTok, ...) or matching the site's own patterns is switched off (type="text/plain"); the
 *   browser script turns it back on, in page order, once its category is allowed. Embedded maps and
 *   videos get a "Show map" placeholder in the same frame, so the layout doesn't move.
 * - Banner with equal "Accept all" / "Reject all", plus "Choose" for each category. Choice kept in the
 *   first-party cookie sss_consent (12 months by default); "Cookie settings" re-opens it.
 * - Every choice goes to the consent log (IP shortened). Changing the policy revision asks everyone again.
 * - Google Consent Mode v2 signals, Global Privacy Control, WooCommerce order attribution switched on
 *   only with marketing consent; an earlier SureCookie choice is carried over.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Consent {

	const COOKIE = 'sss_consent';
	const SEEN   = 'sss_seen'; // service => last seen (unix time).

	/** @var array Services found on this page. */
	private static $found = array();

	/** @var bool The page goes through filter_html (so the settings can be written after it is scanned). */
	private static $buffering = false;

	/**
	 * Known services: label, category, provider, src/inline patterns (scripts), frame patterns (embeds),
	 * cookies (names; * = prefix), privacy link.
	 */
	public static function services() {
		$s = array(
			'google-tag-manager' => array( 'Google Tag Manager', 'analytics', 'Google', array( 'googletagmanager.com/gtm.js' ), array(), array( '_gcl_au', '_gcl_*' ), 'https://policies.google.com/privacy' ),
			'google-analytics'   => array( 'Google Analytics', 'analytics', 'Google', array( 'googletagmanager.com/gtag/js', 'google-analytics.com/', "gtag('config'", 'gtag("config"' ), array(), array( '_ga', '_ga_*', '_gid', '_gat*' ), 'https://policies.google.com/privacy' ),
			'google-ads'         => array( 'Google Ads', 'marketing', 'Google', array( 'googleadservices.com', 'googlesyndication.com', 'doubleclick.net' ), array( 'doubleclick.net' ), array( '_gcl_*' ), 'https://policies.google.com/privacy' ),
			'clarity'            => array( 'Microsoft Clarity', 'analytics', 'Microsoft', array( 'clarity.ms/tag' ), array(), array( '_clck', '_clsk', 'CLID', 'ANONCHK', 'MR', 'MUID', 'SM' ), 'https://privacy.microsoft.com/privacystatement' ),
			'jetpack-stats'      => array( 'Jetpack Stats and WooCommerce Analytics', 'analytics', 'Automattic (WordPress.com)', array( 'stats.wp.com', 'pixel.wp.com' ), array(), array( 'tk_ai', 'tk_qs', 'tk_lr', 'tk_r3d', 'tk_or' ), 'https://automattic.com/privacy/' ),
			'hotjar'             => array( 'Hotjar', 'analytics', 'Hotjar', array( 'static.hotjar.com' ), array(), array( '_hj*' ), 'https://www.hotjar.com/legal/policies/privacy/' ),
			'meta-pixel'         => array( 'Meta (Facebook) Pixel', 'marketing', 'Meta', array( 'connect.facebook.net', 'fbq(' ), array( 'facebook.com/tr' ), array( '_fbp', '_fbc' ), 'https://www.facebook.com/privacy/policy/' ),
			'tiktok-pixel'       => array( 'TikTok Pixel', 'marketing', 'TikTok', array( 'analytics.tiktok.com' ), array(), array( '_ttp', '_tt_enable_cookie', 'ttcsid*' ), 'https://www.tiktok.com/legal/privacy-policy' ),
			'linkedin'           => array( 'LinkedIn Insight', 'marketing', 'LinkedIn', array( 'snap.licdn.com' ), array(), array( 'li_*', 'lidc', 'bcookie' ), 'https://www.linkedin.com/legal/privacy-policy' ),
			'pinterest'          => array( 'Pinterest Tag', 'marketing', 'Pinterest', array( 's.pinimg.com/ct' ), array(), array( '_pin_unauth', '_pinterest_ct*' ), 'https://policy.pinterest.com/privacy-policy' ),
			'snapchat'           => array( 'Snapchat Pixel', 'marketing', 'Snap', array( 'sc-static.net/scevent' ), array(), array( '_scid*' ), 'https://values.snap.com/privacy/privacy-policy' ),
			'hubspot'            => array( 'HubSpot', 'marketing', 'HubSpot', array( 'js.hs-scripts.com', 'js.hs-analytics.net', 'js.hsforms.net' ), array(), array( 'hubspotutk', '__hs*' ), 'https://legal.hubspot.com/privacy-policy' ),
			'wc-attribution'     => array( 'WooCommerce order attribution', 'marketing', 'This site (WooCommerce)', array(), array(), array( 'sbjs_*' ), '' ),
			'google-maps'        => array( 'Google Maps', 'functional', 'Google', array( 'maps.googleapis.com/maps/api/js' ), array( 'google.com/maps', 'maps.google.' ), array(), 'https://policies.google.com/privacy' ),
			'youtube'            => array( 'YouTube videos', 'marketing', 'Google', array( 'youtube.com/iframe_api' ), array( 'youtube.com/embed', 'youtube-nocookie.com/embed' ), array(), 'https://policies.google.com/privacy' ),
			'vimeo'              => array( 'Vimeo videos', 'marketing', 'Vimeo', array(), array( 'player.vimeo.com' ), array(), 'https://vimeo.com/privacy' ),
			'instagram'          => array( 'Instagram posts', 'marketing', 'Meta', array( 'instagram.com/embed.js' ), array( 'instagram.com/p/', 'instagram.com/reel/' ), array(), 'https://privacycenter.instagram.com/policy' ),
			'tiktok-embed'       => array( 'TikTok videos', 'marketing', 'TikTok', array( 'tiktok.com/embed.js' ), array( 'tiktok.com/embed' ), array(), 'https://www.tiktok.com/legal/privacy-policy' ),
			'facebook-embed'     => array( 'Facebook posts', 'marketing', 'Meta', array( 'connect.facebook.net/en_' ), array( 'facebook.com/plugins' ), array(), 'https://www.facebook.com/privacy/policy/' ),
		);
		$out = array();
		foreach ( $s as $k => $v ) {
			$out[ $k ] = array( 'label' => $v[0], 'cat' => $v[1], 'provider' => $v[2], 'scripts' => $v[3], 'frames' => $v[4], 'cookies' => $v[5], 'privacy' => $v[6] );
		}
		// The site's own patterns: "category | text in the script address or code".
		foreach ( preg_split( '/\R/', (string) SSS_Settings::get( 'consent' )['custom_block'] ) as $i => $line ) {
			if ( preg_match( '/^\s*(functional|analytics|marketing)\s*\|\s*(.+?)\s*$/i', $line, $m ) ) {
				$out[ 'custom-' . $i ] = array( 'label' => 'Custom: ' . $m[2], 'cat' => strtolower( $m[1] ), 'provider' => '', 'scripts' => array( $m[2] ), 'frames' => array( $m[2] ), 'cookies' => array(), 'privacy' => '' );
			}
		}
		return apply_filters( 'sss_consent_services', $out );
	}

	public static function on() {
		return (bool) SSS_Settings::get( 'consent' )['enabled'];
	}

	public static function init() {
		add_shortcode( 'sss_cookie_settings', array( __CLASS__, 'sc_settings' ) );
		add_shortcode( 'sss_cookie_table', array( __CLASS__, 'sc_table' ) );
		if ( ! self::on() ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'buffer' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 1 );
		add_filter( 'wc_order_attribution_allow_tracking', array( __CLASS__, 'wc_attribution' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'gate_server_side' ), 99 );
	}

	/**
	 * True when the visitor's sss_consent cookie (current policy revision) allows this category.
	 * Same rule as the browser side: a cookie from an older revision counts as no choice.
	 */
	public static function granted( $cat ) {
		if ( empty( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return false;
		}
		$s = self::valid( json_decode( wp_unslash( $_COOKIE[ self::COOKIE ] ), true ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return $s && ! empty( $s['c'][ $cat ] );
	}

	/**
	 * A saved choice that still counts: under 12 months old (the site's lifetime), made after the last
	 * "Ask everyone again", well formed. Returns it cleaned ({id, t (ms), c, v}) or null.
	 */
	public static function valid( $s ) {
		$c = SSS_Settings::get( 'consent' );
		if ( ! is_array( $s ) || ! is_array( $s['c'] ?? null ) || ! is_numeric( $s['t'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9-]{8,40}$/', (string) ( $s['id'] ?? '' ) ) ) {
			return null;
		}
		$t = (float) $s['t'];
		if ( $t > ( time() + 600 ) * 1000 || $t < ( time() - DAY_IN_SECONDS * max( 1, (int) $c['duration'] ) ) * 1000 || $t < (int) $c['ask_after'] * 1000 ) {
			return null;
		}
		$out = array( 'id' => (string) $s['id'], 't' => (int) $t, 'c' => array(), 'v' => array() );
		foreach ( SSS_Consent_Log::CATS as $k ) {
			if ( array_key_exists( $k, $s['c'] ) ) {
				$out['c'][ $k ] = empty( $s['c'][ $k ] ) ? 0 : 1;
			}
		}
		foreach ( array_slice( (array) ( $s['v'] ?? array() ), 0, 60 ) as $v ) {
			if ( is_string( $v ) && preg_match( '/^[a-z0-9-]{2,40}$/', $v ) ) {
				$out['v'][] = $v;
			}
		}
		return $out;
	}

	/** The parent domain this site shares choices with (setting "family"), if this site is on it. */
	public static function family() {
		$f    = strtolower( trim( (string) SSS_Settings::get( 'consent' )['family'], ". \t" ) );
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return ( '' !== $f && false !== strpos( $f, '.' ) && ( $host === $f || str_ends_with( $host, '.' . $f ) ) ) ? $f : '';
	}

	/**
	 * Server-side trackers: the Microsoft Clarity plugin sends page events from PHP on shutdown
	 * (clarity_collect_event). Only let it run with analytics consent.
	 */
	public static function gate_server_side() {
		if ( function_exists( 'clarity_collect_event' ) && ! self::granted( 'analytics' ) ) {
			remove_action( 'shutdown', 'clarity_collect_event' );
		}
	}

	/** Public front-end pages only: not admin, sign-in, REST, feeds or editors (filter: sss_consent_applies). */
	public static function applies() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( ( function_exists( 'is_feed' ) && did_action( 'wp' ) && is_feed() ) || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return false;
		}
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['fl_builder'] ) || isset( $_GET['bricks'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return false;
		}
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security
		if ( false !== strpos( $path, 'wp-login.php' ) ) {
			return false;
		}
		return (bool) apply_filters( 'sss_consent_applies', true );
	}

	public static function wc_attribution( $allow ) {
		return self::applies() ? false : $allow; // Switched on in the browser with marketing consent.
	}

	/** Categories offered: the ones ticked in settings plus any with services seen on the site. */
	public static function shown() {
		$c    = SSS_Settings::get( 'consent' );
		$show = array_keys( array_filter( (array) $c['show'] ) );
		$svc  = self::services();
		foreach ( self::seen() as $k => $t ) {
			if ( isset( $svc[ $k ] ) && ! in_array( $k, (array) $c['off_services'], true ) ) {
				$show[] = $svc[ $k ]['cat'];
			}
		}
		foreach ( (array) $c['scripts'] as $cat => $html ) {
			if ( '' !== trim( (string) $html ) ) {
				$show[] = $cat;
			}
		}
		return array_values( array_intersect( SSS_Consent_Log::CATS, array_unique( $show ) ) );
	}

	/** Services seen on the site in the last 90 days. */
	public static function seen() {
		$s = get_option( self::SEEN, array() );
		$s = is_array( $s ) ? $s : array();
		foreach ( array_keys( self::$found ) as $k ) {
			$s[ $k ] = time();
		}
		return array_filter( $s, static function ( $t ) { return (int) $t > time() - 90 * DAY_IN_SECONDS; } );
	}

	/* ---------- holding back scripts and embeds ---------- */

	public static function buffer() {
		if ( self::applies() ) {
			self::$buffering = true;
			ob_start( array( __CLASS__, 'filter_html' ) );
		}
	}

	private static function match( $hay, array $needles ) {
		foreach ( $needles as $n ) {
			if ( '' !== $n && false !== stripos( $hay, $n ) ) {
				return true;
			}
		}
		return false;
	}

	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<html' ) || false === stripos( $html, '</body>' ) ) {
			return $html;
		}
		$svc = self::services();
		$off = (array) SSS_Settings::get( 'consent' )['off_services'];
		foreach ( $off as $k ) {
			unset( $svc[ $k ] );
		}
		// Scripts.
		$html = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			static function ( $m ) use ( $svc ) {
				$attrs = $m[1];
				if ( preg_match( '/\bdata-sss(-skip)?\b/i', $attrs ) || preg_match( '/\bid=["\']sss-/i', $attrs ) ) {
					return $m[0];
				}
				if ( preg_match( '/\btype=["\']?([^"\'\s>]+)/i', $attrs, $t ) && ! preg_match( '#^(text/javascript|application/javascript|module)$#i', $t[1] ) ) {
					return $m[0]; // JSON-LD, templates, already held.
				}
				$src = preg_match( '/\bsrc=(["\'])(.*?)\1/i', $attrs, $s ) ? $s[2] : '';
				foreach ( $svc as $key => $v ) {
					if ( ( '' !== $src && self::match( $src, $v['scripts'] ) ) || ( '' === $src && self::match( $m[2], $v['scripts'] ) ) ) {
						self::$found[ $key ] = 1;
						$module = isset( $t[1] ) && 'module' === strtolower( $t[1] ) ? ' data-sss-module' : '';
						$attrs  = preg_replace( '/\btype=(["\']?)[^"\'\s>]+\1/i', '', $attrs );
						$attrs  = '' !== $src ? preg_replace( '/\bsrc=(["\'])/i', 'data-sss-src=$1', $attrs, 1 ) : $attrs;
						return '<script type="text/plain" data-sss="' . esc_attr( $v['cat'] ) . '" data-sss-service="' . esc_attr( $key ) . '"' . $module . $attrs . '>' . $m[2] . '</script>';
					}
				}
				return $m[0];
			},
			$html
		);
		// Tracking pixels for people without JavaScript (GTM, Meta): dropped.
		$html = preg_replace( '#<noscript>(?:(?!</noscript>).)*(googletagmanager\.com/ns\.html|facebook\.com/tr|analytics\.tiktok\.com)(?:(?!</noscript>).)*</noscript>#is', '', $html );
		// Embedded maps and videos.
		$html = preg_replace_callback(
			'#<iframe\b([^>]*)>#i',
			static function ( $m ) use ( $svc ) {
				$attrs = $m[1];
				if ( preg_match( '/\bdata-sss/i', $attrs ) || ! preg_match( '/\bsrc=(["\'])(.*?)\1/i', $attrs, $s ) ) {
					return $m[0];
				}
				foreach ( $svc as $key => $v ) {
					if ( self::match( html_entity_decode( $s[2] ), $v['frames'] ) ) {
						self::$found[ $key ] = 1;
						$attrs = preg_replace( '/\bsrc=(["\'])/i', 'data-sss-src=$1', $attrs, 1 );
						$attrs = preg_replace( '/\bsrcdoc=(["\']).*?\1/is', '', $attrs );
						return '<iframe data-sss="' . esc_attr( $v['cat'] ) . '" data-sss-service="' . esc_attr( $key ) . '" srcdoc="' . esc_attr( self::placeholder( $key, $v, html_entity_decode( $s[2] ) ) ) . '"' . $attrs . '>';
					}
				}
				return $m[0];
			},
			$html
		);
		self::remember( array_keys( self::$found ) );
		// The settings go in now that the page has been scanned (so a map found on this page is offered).
		$pos = strpos( $html, '<!--sss-config-->' );
		if ( false !== $pos ) {
			$html = substr_replace( $html, self::config_script(), $pos, strlen( '<!--sss-config-->' ) );
		}
		return $html;
	}

	/** What a held map or video shows in its own frame until allowed. */
	private static function placeholder( $key, array $v, $src ) {
		$c     = SSS_Settings::get( 'consent' );
		$cat   = $c['labels'][ $v['cat'] ][0] ?? ucfirst( $v['cat'] );
		$thing = 'google-maps' === $key ? 'map' : ( false !== strpos( $key, 'tube' ) || 'vimeo' === $key || 'tiktok-embed' === $key ? 'video' : 'post' );
		$open  = 'google-maps' === $key ? str_replace( array( '&output=embed', 'output=embed&', '?output=embed' ), '', $src ) : $src;
		$open  = 0 === strpos( $open, 'http' ) ? $open : '';
		$a     = self::accent();
		$css   = 'html,body{height:100%;margin:0}body{display:flex;align-items:center;justify-content:center;text-align:center;font:15px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif;background:#eef0ee;color:#1d2420;padding:16px;box-sizing:border-box}'
			. '@media (prefers-color-scheme:dark){body{background:#1c2320;color:#e8ece9}a{color:#cfe3d8}}'
			. 'div{max-width:340px}p{margin:0 0 12px}button{font:inherit;font-weight:700;min-height:44px;padding:0 18px;border-radius:999px;border:0;background:' . $a . ';color:#fff;cursor:pointer}small{display:block;margin-top:10px;opacity:.8}a{color:inherit}';
		$body  = '<div><p>This ' . esc_html( $thing ) . ' comes from ' . esc_html( $v['label'] ) . ', which may set cookies.</p>'
			. '<button type="button" onclick="parent.postMessage({sss:\'allow\',cat:\'' . esc_js( $v['cat'] ) . '\'},\'*\')">Show ' . esc_html( $thing ) . '</button>'
			. '<small>This allows ' . esc_html( strtolower( $cat ) ) . ' cookies on this site. You can change it any time in Cookie settings.'
			. ( $open ? ' <a href="' . esc_url( $open ) . '" target="_blank" rel="noopener">Open in a new tab</a>' : '' ) . '</small></div>';
		return '<!doctype html><meta charset="utf-8"><style>' . $css . '</style>' . $body;
	}

	/** Note which services this site uses (at most once a day per service). */
	private static function remember( array $keys ) {
		if ( ! $keys ) {
			return;
		}
		$s     = get_option( self::SEEN, array() );
		$s     = is_array( $s ) ? $s : array();
		$dirty = false;
		foreach ( $keys as $k ) {
			if ( (int) ( $s[ $k ] ?? 0 ) < time() - DAY_IN_SECONDS ) {
				$s[ $k ] = time();
				$dirty   = true;
			}
		}
		if ( $dirty ) {
			update_option( self::SEEN, $s, false );
		}
	}

	/* ---------- the browser side ---------- */

	public static function accent() {
		$a = (string) SSS_Settings::get( 'consent' )['accent'];
		return preg_match( '/^#[0-9a-fA-F]{3,8}$/', $a ) ? $a : '#1f6f50';
	}

	/** Everything the browser script needs. */
	public static function config() {
		$c     = SSS_Settings::get( 'consent' );
		$svc   = self::services();
		$seen  = self::seen();
		$shown = self::shown();
		$cats  = array();
		foreach ( $shown as $cat ) {
			$names = array();
			foreach ( $svc as $k => $v ) {
				if ( $v['cat'] === $cat && isset( $seen[ $k ] ) && ! in_array( $k, (array) $c['off_services'], true ) ) {
					$names[] = $v['label'];
				}
			}
			if ( 'marketing' === $cat && class_exists( 'WooCommerce' ) && ! in_array( 'wc-attribution', (array) $c['off_services'], true ) ) {
				$names[] = $svc['wc-attribution']['label'];
			}
			$cats[] = array(
				'key'      => $cat,
				'label'    => $c['labels'][ $cat ][0] ?? ucfirst( $cat ),
				'desc'     => $c['labels'][ $cat ][1] ?? '',
				'services' => array_values( array_unique( $names ) ),
			);
		}
		$vend = array(); // Services in use per category: a new one in an accepted category is asked about.
		foreach ( $shown as $cat ) {
			foreach ( $svc as $k => $v ) {
				if ( $v['cat'] === $cat && isset( $seen[ $k ] ) && ! in_array( $k, (array) $c['off_services'], true ) && 0 !== strpos( $k, 'custom-' ) ) {
					$vend[ $cat ][] = $k;
				}
			}
		}
		$uid  = get_current_user_id();
		$acct = null; // Signed in on a site that shares choices: the choice saved on the person's account.
		if ( $uid && self::family() ) {
			$acct = self::valid( apply_filters( 'sss_account_consent', null, $uid ) );
		}
		$cookies = array();
		foreach ( $svc as $v ) {
			foreach ( $v['cookies'] as $name ) {
				$cookies[ $v['cat'] ][] = $name;
			}
		}
		$scripts = array();
		foreach ( (array) $c['scripts'] as $cat => $html ) {
			if ( '' !== trim( (string) $html ) && in_array( $cat, SSS_Consent_Log::CATS, true ) ) {
				$scripts[ $cat ] = (string) $html;
			}
		}
		return array(
			'v'        => SSS_VERSION,
			'rev'      => (int) $c['revision'],
			'days'     => max( 1, min( 395, (int) $c['duration'] ) ),
			'mode'     => 'embeds' === $c['mode'] ? 'embeds' : 'banner',
			'cats'     => $cats,
			'texts'    => array_map( 'wp_strip_all_tags', (array) $c['texts'] ),
			'message'  => wp_kses( (string) $c['texts']['message'], array( 'a' => array( 'href' => true ), 'strong' => array(), 'em' => array() ) ),
			'policy'   => SSS_Policies::urls(),
			'site'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'api'      => esc_url_raw( rest_url( 'sss/v1/consent' ) ),
			'log'      => (bool) $c['log'],
			'theme'    => in_array( $c['theme'], array( 'light', 'dark' ), true ) ? $c['theme'] : 'auto',
			'position' => in_array( $c['position'], array( 'bar', 'center' ), true ) ? $c['position'] : 'corner',
			'gpc'      => (bool) $c['gpc'],
			'gcm'      => (bool) $c['gcm'],
			'footer'   => (bool) $c['footer_link'],
			'floating' => (bool) $c['floating'],
			'cookies'  => $cookies,
			'scripts'  => $scripts,
			'wc'       => class_exists( 'WooCommerce' ),
			'after'    => (int) $c['ask_after'] * 1000,
			'domain'   => self::family(),
			'vend'     => $vend,
			'tint'     => (bool) $c['tint'],
			'acct'     => $acct,
			'nonce'    => $uid ? wp_create_nonce( 'wp_rest' ) : '',
			'needed'   => SSS_Turnstile::on() ? array( 'Cloudflare Turnstile (security, bot check)' ) : array(),
		);
	}

	public static function assets() {
		if ( ! self::applies() ) {
			return;
		}
		wp_enqueue_style( 'sss-consent', SSS_URL . 'assets/consent.css', array(), SSS_VERSION );
		wp_add_inline_style( 'sss-consent', ':root{--sss-accent:' . self::accent() . '}' );
		wp_enqueue_script( 'sss-consent', SSS_URL . 'assets/consent.js', array(), SSS_VERSION, array( 'in_footer' => true ) );
	}

	/** In <head>, before any tracker: the settings and Google Consent Mode defaults. */
	public static function head() {
		if ( ! self::applies() ) {
			return;
		}
		echo self::$buffering ? "<!--sss-config-->\n" : self::config_script(); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function config_script() {
		$cfg = self::config();
		$out = '<script id="sss-config" data-sss-skip>window.SSS_CONSENT=' . wp_json_encode( $cfg ) . ';';
		if ( $cfg['gcm'] ) {
			// Denied until the visitor agrees; a stored choice is applied straight away.
			$out .= 'window.dataLayer=window.dataLayer||[];if(typeof window.gtag!=="function"){window.gtag=function(){dataLayer.push(arguments)}}'
				. 'gtag("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500});'
				. '(function(){try{var m=document.cookie.match(/(?:^|; )' . self::COOKIE . '=([^;]+)/);if(!m)return;var s=JSON.parse(decodeURIComponent(m[1]));if(!s||s.rev!==window.SSS_CONSENT.rev)return;var g=function(k){return s.c&&s.c[k]?"granted":"denied"};'
				. 'gtag("consent","update",{analytics_storage:g("analytics"),ad_storage:g("marketing"),ad_user_data:g("marketing"),ad_personalization:g("marketing"),functionality_storage:g("functional"),personalization_storage:g("functional")})}catch(e){}})();';
		}
		return $out . '</script>' . "\n";
	}

	/* ---------- consent log endpoint ---------- */

	public static function routes() {
		register_rest_route(
			'sss/v1',
			'/consent',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'route_log' ),
			)
		);
	}

	public static function route_log( WP_REST_Request $r ) {
		$j  = json_decode( (string) $r->get_body(), true );
		$j  = is_array( $j ) ? $j : array();
		$id = is_string( $j['id'] ?? null ) ? $j['id'] : '';
		if ( ! SSS_Settings::get( 'consent' )['log'] && empty( $j['push'] ) ) {
			return rest_ensure_response( array( 'ok' => true, 'logged' => false ) );
		}
		if ( ! preg_match( '/^[a-zA-Z0-9-]{8,40}$/', $id ) ) {
			return new WP_Error( 'sss_bad', 'Bad consent id', array( 'status' => 400 ) );
		}
		$ip  = SSS_Consent_Log::anonymise( SSS_Consent_Log::visitor_ip() );
		$key = 'sss_rl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 30 ) {
			return new WP_Error( 'sss_slow', 'Too many requests', array( 'status' => 429 ) );
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		$c   = is_array( $j['c'] ?? null ) ? $j['c'] : array();
		$yes = array();
		foreach ( SSS_Consent_Log::CATS as $cat ) {
			$yes[ $cat ] = ! empty( $c[ $cat ] );
		}
		$src  = in_array( $j['source'] ?? '', array( 'banner', 'preferences', 'embed', 'carried-over', 'gpc', 'account', 'family' ), true ) ? $j['source'] : 'banner';
		$uid  = get_current_user_id(); // Only with the REST nonce (signed-in pages send it).
		if ( $uid && ! empty( $j['push'] ) && self::family() ) {
			$st = self::valid( array( 'id' => $id, 't' => $j['t'] ?? 0, 'c' => $c, 'v' => $j['v'] ?? array() ) );
			if ( $st ) {
				do_action( 'sss_account_consent_save', $uid, $st ); // Hubs / site-management plugins keep it on the account.
			}
		}
		$page = is_string( $j['page'] ?? null ) ? (string) wp_parse_url( $j['page'], PHP_URL_PATH ) : '';
		if ( ! SSS_Settings::get( 'consent' )['log'] ) {
			return rest_ensure_response( array( 'ok' => true, 'logged' => false ) );
		}
		SSS_Consent_Log::add(
			array(
				'id'       => $id,
				'c'        => $yes,
				'ip_anon'  => $ip,
				'revision' => (int) ( $j['rev'] ?? 0 ),
				'source'   => $src,
				'gpc'      => ! empty( $j['gpc'] ),
				'page'     => sanitize_text_field( $page ),
				'user_id'  => $uid,
			)
		);
		$res = rest_ensure_response( array( 'ok' => true ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/* ---------- shortcodes ---------- */

	public static function sc_settings( $atts ) {
		$a = shortcode_atts( array( 'label' => SSS_Settings::get( 'consent' )['texts']['settings'] ), $atts );
		return '<button type="button" class="sss-settings-link" data-cookie-settings>' . esc_html( $a['label'] ) . '</button>';
	}

	/** A table of the cookies this site may set, by category (for the cookie policy). */
	public static function sc_table() {
		$c     = SSS_Settings::get( 'consent' );
		$svc   = self::services();
		$seen  = self::seen();
		$out   = '<div class="sss-cookie-table">';
		$out  .= '<h3>' . esc_html__( 'Strictly necessary', 'retesseo-shield' ) . '</h3><p>These make the site work and keep it secure, so they don’t need your consent.</p>';
		$out  .= '<table><thead><tr><th>Name</th><th>What it does</th><th>How long</th></tr></thead><tbody>';
		$out  .= '<tr><td>' . esc_html( self::COOKIE ) . '</td><td>' . esc_html( self::family() ? 'Remembers your cookie choices on this site and the other sites on ' . self::family() . ' (signed in: on your account too, so you aren’t asked again on our other sites)' : 'Remembers your cookie choices on this site' ) . '</td><td>' . (int) $c['duration'] . ' days</td></tr>';
		if ( SSS_Turnstile::on() ) {
			$out .= '<tr><td>Cloudflare Turnstile (security, bot check)</td><td>Checks that a person, not a bot, is sending forms such as sign-in, sign-up, comments and contact forms. Runs only on pages with those forms; Cloudflare processes your IP address and browser signals for this, and sets no tracking cookies on this site. <a href="https://www.cloudflare.com/turnstile-privacy-policy/" rel="noopener">Cloudflare’s Turnstile privacy notice</a></td><td>While the form is open</td></tr>';
		}
		$out  .= '</tbody></table>';
		foreach ( self::shown() as $cat ) {
			$rows = '';
			foreach ( $svc as $k => $v ) {
				if ( $v['cat'] !== $cat || ! isset( $seen[ $k ] ) || in_array( $k, (array) $c['off_services'], true ) ) {
					if ( ! ( 'wc-attribution' === $k && 'marketing' === $cat && class_exists( 'WooCommerce' ) ) ) {
						continue;
					}
				}
				$cookies = $v['cookies'] ? implode( ', ', $v['cookies'] ) : 'Set by ' . $v['provider'] . ' on its own site';
				$rows   .= '<tr><td>' . esc_html( $v['label'] ) . '</td><td>' . esc_html( $v['provider'] ) . '</td><td><code>' . esc_html( $cookies ) . '</code></td><td>' . ( $v['privacy'] ? '<a href="' . esc_url( $v['privacy'] ) . '" rel="noopener">Privacy policy</a>' : '' ) . '</td></tr>';
			}
			$out .= '<h3>' . esc_html( $c['labels'][ $cat ][0] ?? ucfirst( $cat ) ) . '</h3><p>' . esc_html( $c['labels'][ $cat ][1] ?? '' ) . ' Only with your consent.</p>';
			$out .= $rows ? '<table><thead><tr><th>Service</th><th>Provider</th><th>Cookies</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>' : '<p><em>None in use at the moment.</em></p>';
		}
		return $out . '</div>';
	}
}
