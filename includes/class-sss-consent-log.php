<?php
/**
 * Consent log: one row per choice a visitor makes (proof of consent), with the IP address cut short
 * (IPv4 last part zeroed, IPv6 kept to its first three groups) and never stored in full.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package SimplyServicesShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Consent_Log {

	const CATS = array( 'functional', 'analytics', 'marketing' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sss_consent_log';
	}

	public static function init() {
		add_action( 'sss_daily', array( __CLASS__, 'prune' ) );
		add_action( 'admin_post_sss_log_csv', array( __CLASS__, 'csv' ) );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta(
			"CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			consent_id varchar(40) NOT NULL DEFAULT '',
			created datetime NOT NULL,
			action varchar(10) NOT NULL DEFAULT '',
			functional tinyint(1) NOT NULL DEFAULT 0,
			analytics tinyint(1) NOT NULL DEFAULT 0,
			marketing tinyint(1) NOT NULL DEFAULT 0,
			ip_anon varchar(45) NOT NULL DEFAULT '',
			country varchar(60) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			revision int(10) unsigned NOT NULL DEFAULT 0,
			source varchar(20) NOT NULL DEFAULT '',
			gpc tinyint(1) NOT NULL DEFAULT 0,
			page varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created (created),
			KEY action (action),
			KEY consent_id (consent_id)
		) " . $wpdb->get_charset_collate() . ';'
		);
	}

	/** Shorten an IP address so it no longer identifies one device. */
	public static function anonymise( $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return preg_replace( '/\.\d+$/', '.0', $ip );
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$hex = bin2hex( inet_pton( $ip ) ); // Fully expanded, so :: can't hide groups.
			$exp = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$g     = ltrim( substr( $hex, $i * 4, 4 ), '0' );
				$exp[] = '' === $g ? '0' : $g;
			}
			return implode( ':', $exp ) . '::';
		}
		return '';
	}

	/** The visitor's address. Behind Cloudflare (REMOTE_ADDR a private proxy address) its CF-Connecting-IP header is used. */
	public static function visitor_ip() {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security
		$cf = (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' ); // phpcs:ignore WordPress.Security
		if ( $cf && filter_var( $cf, FILTER_VALIDATE_IP ) && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return $cf;
		}
		return $ip;
	}

	public static function action_for( array $c ) {
		$show = array_keys( array_filter( SSS_Settings::get( 'consent' )['show'] ) );
		$show = $show ? $show : self::CATS;
		$yes  = count( array_filter( $show, static function ( $k ) use ( $c ) { return ! empty( $c[ $k ] ); } ) );
		return $yes === count( $show ) ? 'accepted' : ( 0 === $yes ? 'declined' : 'partial' );
	}

	public static function add( array $row ) {
		global $wpdb;
		$c   = (array) ( $row['c'] ?? array() );
		$ins = array(
			'consent_id' => substr( preg_replace( '/[^a-zA-Z0-9-]/', '', (string) ( $row['id'] ?? '' ) ), 0, 40 ),
			'created'    => $row['created'] ?? gmdate( 'Y-m-d H:i:s' ),
			'action'     => $row['action'] ?? self::action_for( $c ),
			'functional' => empty( $c['functional'] ) ? 0 : 1,
			'analytics'  => empty( $c['analytics'] ) ? 0 : 1,
			'marketing'  => empty( $c['marketing'] ) ? 0 : 1,
			'ip_anon'    => (string) ( $row['ip_anon'] ?? self::anonymise( self::visitor_ip() ) ),
			'country'    => substr( (string) ( $row['country'] ?? self::country() ), 0, 60 ),
			'user_id'    => (int) ( $row['user_id'] ?? get_current_user_id() ),
			'revision'   => (int) ( $row['revision'] ?? 0 ),
			'source'     => substr( sanitize_key( (string) ( $row['source'] ?? 'banner' ) ), 0, 20 ),
			'gpc'        => empty( $row['gpc'] ) ? 0 : 1,
			'page'       => substr( (string) ( $row['page'] ?? '' ), 0, 190 ),
		);
		return $wpdb->insert( self::table(), $ins ) ? (int) $wpdb->insert_id : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function country() {
		$cc = strtoupper( (string) ( $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '' ) ); // phpcs:ignore WordPress.Security
		return preg_match( '/^[A-Z]{2}$/', $cc ) && ! in_array( $cc, array( 'XX', 'T1' ), true ) ? $cc : '';
	}

	/** Copy SureCookie's consent log (if it has one) into ours, IPs shortened. Returns count, or false if no table. */
	public static function import_surecookie() {
		global $wpdb;
		$src = $wpdb->prefix . 'surecookie_consent_log';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $src ) ) !== $src ) { // phpcs:ignore WordPress.DB
			return false;
		}
		$rows = $wpdb->get_results( "SELECT * FROM $src ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
		$n    = 0;
		foreach ( (array) $rows as $r ) {
			$p   = json_decode( (string) $r['preferences'], true );
			$p   = is_array( $p ) ? $p : array();
			$act = array( 'accepted' => 'accepted', 'declined' => 'declined' )[ $r['action'] ] ?? 'partial';
			$id  = (string) $r['session_id'];
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE consent_id = %s AND created = %s AND source = %s', $id, $r['timestamp'], 'surecookie' ) ); // phpcs:ignore WordPress.DB
			if ( $exists ) {
				continue;
			}
			self::add(
				array(
					'id'       => $id,
					'created'  => get_gmt_from_date( $r['timestamp'] ),
					'action'   => $act,
					'c'        => array( 'functional' => ! empty( $p['functional'] ), 'analytics' => ! empty( $p['analytics'] ), 'marketing' => ! empty( $p['marketing'] ) || ! empty( $p['uncategorized'] ) ),
					'ip_anon'  => self::anonymise( (string) $r['ip_address'] ),
					'country'  => (string) $r['country'],
					'user_id'  => (int) $r['user_id'],
					'revision' => 0,
					'source'   => 'surecookie',
				)
			);
			++$n;
		}
		return $n;
	}

	public static function prune() {
		global $wpdb;
		$days = max( 30, (int) SSS_Settings::get( 'consent' )['keep_days'] );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}

	/* ---------- reading the log ---------- */

	/** Filters from the request: action, source, from, to, q. */
	public static function filters( array $src ) {
		$f = array(
			'action' => sanitize_key( (string) ( $src['act'] ?? '' ) ),
			'source' => sanitize_key( (string) ( $src['src'] ?? '' ) ),
			'from'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $src['from'] ?? '' ) ) ? $src['from'] : '',
			'to'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $src['to'] ?? '' ) ) ? $src['to'] : '',
			'q'      => sanitize_text_field( (string) ( $src['q'] ?? '' ) ),
		);
		return $f;
	}

	private static function where( array $f, $with_action = true ) {
		global $wpdb;
		$w = array( '1=1' );
		if ( $with_action && in_array( $f['action'], array( 'accepted', 'partial', 'declined' ), true ) ) {
			$w[] = $wpdb->prepare( 'action = %s', $f['action'] );
		}
		if ( '' !== $f['source'] ) {
			$w[] = $wpdb->prepare( 'source = %s', $f['source'] );
		}
		if ( $f['from'] ) {
			$w[] = $wpdb->prepare( 'created >= %s', $f['from'] . ' 00:00:00' );
		}
		if ( $f['to'] ) {
			$w[] = $wpdb->prepare( 'created <= %s', $f['to'] . ' 23:59:59' );
		}
		if ( '' !== $f['q'] ) {
			$like = '%' . $wpdb->esc_like( $f['q'] ) . '%';
			$w[]  = $wpdb->prepare( '(consent_id LIKE %s OR country LIKE %s OR ip_anon LIKE %s OR page LIKE %s)', $like, $like, $like, $like );
		}
		return implode( ' AND ', $w );
	}

	/** Counts by action (ignoring the action filter) plus per-category yes counts. */
	public static function counts( array $f ) {
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT COUNT(*) total, SUM(action="accepted") accepted, SUM(action="partial") partial, SUM(action="declined") declined, SUM(functional) functional, SUM(analytics) analytics, SUM(marketing) marketing FROM ' . self::table() . ' WHERE ' . self::where( $f, false ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( 'intval', (array) $row );
	}

	public static function rows( array $f, $page = 1, $per = 50 ) {
		global $wpdb;
		$off = max( 0, ( (int) $page - 1 ) * $per );
		return $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE ' . self::where( $f ) . ' ORDER BY created DESC, id DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public static function total( array $f ) {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . self::where( $f ) ); // phpcs:ignore WordPress.DB
	}

	public static function sources() {
		global $wpdb;
		return (array) $wpdb->get_col( 'SELECT DISTINCT source FROM ' . self::table() . ' ORDER BY source' ); // phpcs:ignore WordPress.DB
	}

	public static function csv() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'sss_log_csv' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		global $wpdb;
		$f    = self::filters( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE ' . self::where( $f ) . ' ORDER BY created DESC, id DESC', ARRAY_A ); // phpcs:ignore WordPress.DB
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="consent-log-' . sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Time (UTC)', 'Consent ID', 'Choice', 'Functional', 'Analytics', 'Marketing', 'IP (shortened)', 'Country', 'User ID', 'Policy revision', 'Source', 'GPC', 'Page' ) );
		foreach ( (array) $rows as $r ) {
			$line = array( $r['created'], $r['consent_id'], $r['action'], $r['functional'] ? 'yes' : 'no', $r['analytics'] ? 'yes' : 'no', $r['marketing'] ? 'yes' : 'no', $r['ip_anon'], $r['country'], $r['user_id'], $r['revision'], $r['source'], $r['gpc'] ? 'yes' : 'no', $r['page'] );
			// No spreadsheet formulas from visitor-supplied text.
			$line = array_map( static function ( $v ) { $v = (string) $v; return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v; }, $line );
			fputcsv( $out, $line );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
