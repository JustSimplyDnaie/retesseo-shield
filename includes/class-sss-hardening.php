<?php
/**
 * Hardening: keep user names private and switch off (or tame) XML-RPC.
 *
 * Users: the REST user list, ?author=N look-ups, the users sitemap and author details in oEmbed
 * are hidden from visitors. Signed-in people who write (block editor author picker) and anyone
 * who can list users keep full access.
 * XML-RPC: off (403), limited (on, without system.multicall and pingbacks; Jetpack's own signed
 * requests are left alone) or on. "auto" = limited when Jetpack is active, otherwise off.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package SimplyServicesShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Hardening {

	const LIMITED_BLOCK = array( 'system.multicall', 'pingback.ping', 'pingback.extensions.getPingbacks' );

	public static function init() {
		$h = SSS_Settings::get( 'hardening' );
		if ( ! empty( $h['users'] ) ) {
			add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_users' ), 5, 3 );
			add_action( 'parse_request', array( __CLASS__, 'author_query' ), 1 );
			add_filter( 'redirect_canonical', array( __CLASS__, 'no_author_redirect' ), 1 );
			add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'no_user_sitemap' ), 10, 2 );
			add_filter( 'oembed_response_data', array( __CLASS__, 'oembed' ), 20 );
		}
		$mode = self::xmlrpc_mode();
		if ( 'on' !== $mode ) {
			add_filter( 'wp_headers', array( __CLASS__, 'no_pingback_header' ) );
			add_filter( 'xmlrpc_methods', array( __CLASS__, 'methods' ), 2000 );
		}
		if ( 'off' === $mode ) {
			remove_action( 'wp_head', 'rsd_link' );
			add_filter( 'xmlrpc_enabled', '__return_false' );
			if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				self::refuse( 403, 'XML-RPC is turned off on this site.' );
			}
		} elseif ( 'limited' === $mode && defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && ! self::jetpack_request() ) {
			$raw = $GLOBALS['HTTP_RAW_POST_DATA'] ?? file_get_contents( 'php://input' );
			if ( preg_match_all( '#<methodName>\s*([^<\s]+)\s*</methodName>#i', (string) $raw, $m ) ) {
				foreach ( $m[1] as $name ) {
					if ( in_array( $name, self::LIMITED_BLOCK, true ) ) {
						self::refuse( 403, 'This XML-RPC method is turned off on this site.' );
					}
				}
			}
		}
	}

	/** off | limited | on, with "auto" worked out. */
	public static function xmlrpc_mode() {
		$m = (string) SSS_Settings::get( 'hardening' )['xmlrpc'];
		if ( in_array( $m, array( 'off', 'limited', 'on' ), true ) ) {
			return $m;
		}
		return ( defined( 'JETPACK__VERSION' ) || class_exists( 'Jetpack', false ) ) ? 'limited' : 'off';
	}

	/**
	 * Jetpack's own requests (?for=jetpack): Jetpack then allows only its own signed methods, so they are
	 * left alone. Only while Jetpack is active: without it, ?for=jetpack must not skip the limits.
	 */
	private static function jetpack_request() {
		if ( ! isset( $_GET['for'] ) || 'jetpack' !== $_GET['for'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			return false;
		}
		return defined( 'JETPACK__VERSION' ) || class_exists( 'Jetpack', false ) || class_exists( '\Automattic\Jetpack\Connection\Manager', false );
	}

	private static function refuse( $code, $msg ) {
		status_header( $code );
		header( 'Content-Type: text/plain; charset=utf-8' );
		nocache_headers();
		echo esc_html( $msg );
		exit;
	}

	public static function methods( $methods ) {
		if ( 'off' === self::xmlrpc_mode() ) {
			return array();
		}
		if ( self::jetpack_request() ) {
			return $methods;
		}
		foreach ( self::LIMITED_BLOCK as $k ) {
			unset( $methods[ $k ] );
		}
		return $methods;
	}

	public static function no_pingback_header( $h ) {
		unset( $h['X-Pingback'] );
		return $h;
	}

	/* ---------- users ---------- */

	/** May the current person see user details? */
	private static function can_see_users( $route = '' ) {
		if ( current_user_can( 'list_users' ) ) {
			return true;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		// The block editor's author picker and "me" need this for writers.
		return current_user_can( 'edit_posts' ) || preg_match( '#^/wp/v2/users/me(/|$)#i', $route );
	}

	public static function rest_users( $result, $server, $request ) {
		// WordPress matches routes without regard to case (and tolerates repeated slashes), so compare the same way.
		$route = '/' . ltrim( (string) preg_replace( '#/+#', '/', (string) $request->get_route() ), '/' );
		if ( null !== $result || ! preg_match( '#^/wp/v2/users(/|$)#i', $route ) || self::can_see_users( $route ) ) {
			return $result;
		}
		return new WP_Error( 'rest_user_cannot_view', 'Sorry, you are not allowed to list users.', array( 'status' => rest_authorization_required_code() ) );
	}

	/** ?author=N (which redirects to /author/<login>/) gives a plain 404 to visitors. */
	public static function author_query( $wp ) {
		if ( is_admin() || ! isset( $_GET['author'] ) || self::can_see_users() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		unset( $wp->query_vars['author'], $wp->query_vars['author_name'] );
		$wp->query_vars['error'] = '404';
	}

	public static function no_author_redirect( $url ) {
		return ( isset( $_GET['author'] ) && ! self::can_see_users() ) ? false : $url; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function no_user_sitemap( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	public static function oembed( $data ) {
		if ( isset( $data['author_name'] ) || isset( $data['author_url'] ) ) {
			$data['author_name'] = get_bloginfo( 'name' );
			$data['author_url']  = home_url( '/' );
		}
		return $data;
	}
}
