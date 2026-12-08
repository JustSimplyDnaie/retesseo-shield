<?php
/**
 * Antispam.
 *
 * Layers:
 * 1. A gate on every POST form, added by a tiny script: a signed time stamp (3 s to 3 days old) and a
 *    hidden field people never see. Both field names are random per site. Checked on comments (incl.
 *    WooCommerce reviews), sign-ups (WordPress + WooCommerce), Contact Form 7, WPForms and Elementor forms.
 *    Never on sign-in or checkout: a wrong guess there would lock a real person out.
 * 2. Rules: phrases and patterns with scores. Built-in rules, plus each site's own phrases. A plugin that
 *    manages several sites can send shared rules instead (receive()).
 * 3. Optional shared reputation: with shared rules that carry a key, scrambled fingerprints (keyed HMAC of
 *    email, network, message) of caught spam are queued for that plugin; fingerprints it sends back are blocked.
 * 4. A spam folder, not deletion: held messages stay 30 days; "Not spam" releases them.
 * Themes and plugins: apply_filters( 'sss_shield_check', null, $fields, $where ).
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package SimplyServicesShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Antispam {

	const HELD    = 'sss_spam_held';   // [{id, t, where, score, why[], f{}, ref, fp[], state}].
	const OUT     = 'sss_spam_out';    // Reports waiting for the next sync.
	const RULES   = 'sss_spam_rules';  // Shared rules last received (site option).
	const STATS   = 'sss_spam_stats';  // day => [held, ok, where => held].
	const OFF     = 'sss_spam_off';    // true = switched off.
	const MIN_AGE = 3;
	const MAX_AGE = 259200;
	const KEEP    = 2592000;
	const HOLD_AT = 4;
	const FIELDS  = 'sss_spam_fields';    // This site's form field names: {ts: time stamp, hp: hidden field}.

	/** @var array|null The verdict for this request's form, once worked out. */
	private static $verdict = null;

	/** True unless another plugin says it handles antispam on this site (filter sss_antispam_active). */
	public static function takes_over() {
		return (bool) apply_filters( 'sss_antispam_active', true );
	}

	public static function init() {
		add_action( 'sss_daily', array( __CLASS__, 'prune' ) );
		if ( ! wp_next_scheduled( 'sss_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sss_daily' );
		}
		if ( ! self::takes_over() ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_sss_spam', array( __CLASS__, 'handle' ) );
		if ( self::off() ) {
			return;
		}
		$s = SSS_Settings::get( 'spam' );
		add_action( 'wp_footer', array( __CLASS__, 'script' ), 99 );
		add_action( 'register_form', array( __CLASS__, 'script' ), 99 );
		add_filter( 'sss_shield_check', array( __CLASS__, 'filter_check' ), 10, 3 );
		if ( $s['comments'] ) {
			add_filter( 'pre_comment_approved', array( __CLASS__, 'comment' ), 20, 2 );
		}
		if ( $s['signups'] ) {
			add_filter( 'registration_errors', array( __CLASS__, 'signup' ), 20, 3 );
			add_filter( 'woocommerce_registration_errors', array( __CLASS__, 'signup' ), 20, 3 );
		}
		if ( $s['forms'] ) {
			add_filter( 'wpcf7_spam', array( __CLASS__, 'cf7' ), 20, 2 );
			add_action( 'wpforms_process_before', array( __CLASS__, 'wpforms' ), 5, 2 );
			add_action( 'elementor_pro/forms/validation', array( __CLASS__, 'elementor' ), 5, 2 );
		}
	}

	public static function off() {
		return (bool) get_site_option( self::OFF, false );
	}

	public static function set_off( $off ) {
		update_site_option( self::OFF, (bool) $off );
	}

	/* ---------- 1. the gate ---------- */

	/** @var array|null */
	private static $fields = null;

	/**
	 * The names of the two form fields on this site: ['ts' => stamp field, 'hp' => hidden field].
	 * Random per site (made on first use), so bots can't be written against one fixed name.
	 */
	public static function fields() {
		if ( null === self::$fields ) {
			$f = get_option( self::FIELDS );
			if ( ! is_array( $f ) || ! self::field_ok( $f['ts'] ?? '' ) || ! self::field_ok( $f['hp'] ?? '' ) || $f['ts'] === $f['hp'] ) {
				$f = self::new_fields();
				update_option( self::FIELDS, $f, true );
			}
			self::$fields = array( 'ts' => (string) $f['ts'], 'hp' => (string) $f['hp'] );
		}
		return self::$fields;
	}

	private static function field_ok( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^[a-z][a-z0-9_]{2,31}$/', $name );
	}

	/** Fresh random names: the hidden field looks like an ordinary optional field. */
	public static function new_fields() {
		$words = array( 'website', 'homepage', 'company', 'url', 'fax', 'phone_alt', 'address2', 'nickname' );
		return array(
			'ts' => 'f' . bin2hex( random_bytes( 4 ) ),
			'hp' => $words[ random_int( 0, count( $words ) - 1 ) ] . '_' . bin2hex( random_bytes( 2 ) ),
		);
	}

	/** Is this one of the gate's own fields (never kept or scored as message text)? */
	private static function gate_field( $key ) {
		return in_array( strtolower( (string) $key ), self::fields(), true );
	}

	public static function stamp() {
		$t = (string) time();
		return $t . '.' . substr( wp_hash( 'sss_spam|' . $t, 'nonce' ), 0, 20 );
	}

	/** ok | missing | bad | fast | expired */
	public static function stamp_state( $stamp ) {
		if ( ! preg_match( '/^(\d{9,11})\.([a-f0-9]{20})$/', (string) $stamp, $m ) ) {
			return '' === (string) $stamp ? 'missing' : 'bad';
		}
		if ( ! hash_equals( substr( wp_hash( 'sss_spam|' . $m[1], 'nonce' ), 0, 20 ), $m[2] ) ) {
			return 'bad';
		}
		$age = time() - (int) $m[1];
		return $age < self::MIN_AGE ? 'fast' : ( $age > self::MAX_AGE ? 'expired' : 'ok' );
	}

	/** Adds the two fields to POST forms; fetches a fresh stamp on first use (pages may be cached). */
	public static function script() {
		$url = esc_url_raw( rest_url( 'sss-antispam/v1/stamp' ) );
		$fl  = self::fields();
		$js  = '(function(){var u=' . wp_json_encode( $url ) . ',t=' . wp_json_encode( self::stamp() ) . ',n=' . wp_json_encode( $fl['ts'] ) . ',p=' . wp_json_encode( $fl['hp'] ) . ',got=0;'
			. 'function post(f){return f&&f.tagName==="FORM"&&(f.getAttribute("method")||"").toLowerCase()==="post"}'
			. 'function add(f){if(!post(f)||f.querySelector("input[name="+n+"]"))return;var a=document.createElement("input");a.type="hidden";a.name=n;a.value=t;f.appendChild(a);'
			. 'var h=document.createElement("div");h.setAttribute("aria-hidden","true");h.style.cssText="position:absolute!important;left:-9999px!important;width:1px;height:1px;overflow:hidden";'
			. 'var l=document.createElement("label"),i=document.createElement("input");l.textContent="Leave this empty";i.type="text";i.name=p;i.value="";i.tabIndex=-1;i.autocomplete="off";l.appendChild(i);h.appendChild(l);f.appendChild(h)}'
			. 'function fresh(){if(got)return;got=1;fetch(u,{credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){if(j&&j.ts){t=j.ts;document.querySelectorAll("input[name="+n+"]").forEach(function(i){i.value=t})}}).catch(function(){})}'
			. 'function all(){document.querySelectorAll("form").forEach(add)}all();document.addEventListener("DOMContentLoaded",all);'
			. 'document.addEventListener("focusin",function(e){var f=e.target&&e.target.form;if(post(f)){add(f);fresh()}});'
			. 'document.addEventListener("submit",function(e){add(e.target)},true)})();';
		echo '<script id="sss-antispam" data-sss-skip>' . $js . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function routes() {
		register_rest_route(
			'sss-antispam/v1',
			'/stamp',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () {
					$r = rest_ensure_response( array( 'ts' => self::stamp() ) );
					$r->header( 'Cache-Control', 'no-store' );
					return $r;
				},
			)
		);
	}

	/* ---------- 2. scoring ---------- */

	public static function default_rules() {
		return array(
			'v'         => 0,
			'threshold' => self::HOLD_AT,
			'phrases'   => array(
				array( 'jackpot|casino|sweepstake|lottery|you have won|claim your (prize|reward)', 4 ),
				array( 'crypto|bitcoin|\bforex\b|binary options', 3 ),
				array( 'viagra|cialis|\bporn|\bescort|\bdating\b|hot girls', 5 ),
				array( 'seo services?|backlinks?|guest post|rank (your|ur) (site|website)|first page of google|da \d0\+', 4 ),
				array( 'telegra\.ph|\bt\.me/|bit\.ly|tinyurl|cutt\.ly', 3 ),
				array( '\$\s?[0-9][0-9,]{4,}|\bwin \$', 3 ),
				array( 'I wanted to know your price', 4 ),
			),
			'patterns'  => array(),
			'block'     => array(),
			'pepper'    => '',
		);
	}

	public static function rules() {
		$r = get_site_option( self::RULES, null );
		return is_array( $r ) && isset( $r['phrases'] ) ? $r : self::default_rules();
	}

	/** This site's own phrases: "score | pattern" lines. */
	public static function local_phrases() {
		$out = array();
		foreach ( preg_split( '/\R/', (string) SSS_Settings::get( 'spam' )['extra'] ) as $line ) {
			if ( preg_match( '/^\s*(-?\d{1,2})\s*\|\s*(.+?)\s*$/', $line, $m ) ) {
				$out[] = array( $m[2], (int) $m[1] );
			}
		}
		return $out;
	}

	/**
	 * Score a message. $f: name, email, message (anything else counts as message text).
	 *
	 * @return array {spam: bool, score: int, why: string[], fp: string[]}
	 */
	public static function score( array $f, $gate = true ) {
		$rules = self::rules();
		$name  = (string) ( $f['name'] ?? '' );
		$email = strtolower( trim( (string) ( $f['email'] ?? '' ) ) );
		$msg   = (string) ( $f['message'] ?? '' );
		$text  = $name . ' ' . $msg;
		$score = 0;
		$why   = array();
		$add   = static function ( $n, $reason ) use ( &$score, &$why ) {
			$score += $n;
			$why[]  = $reason;
		};
		if ( $gate ) {
			$fl = self::fields();
			$hp = $_POST[ $fl['hp'] ] ?? ''; // phpcs:ignore WordPress.Security
			if ( ! is_scalar( $hp ) || '' !== trim( (string) $hp ) ) {
				$add( 5, 'filled the hidden field' );
			}
			$ts = $_POST[ $fl['ts'] ] ?? ''; // phpcs:ignore WordPress.Security
			$st = self::stamp_state( is_scalar( $ts ) ? wp_unslash( (string) $ts ) : 'x' );
			if ( 'missing' === $st ) {
				$add( 2, 'sent without the page' );
			} elseif ( 'bad' === $st ) {
				$add( 4, 'forged page stamp' );
			} elseif ( 'fast' === $st ) {
				$add( 4, 'sent within 3 seconds' );
			}
		}
		foreach ( array_merge( (array) $rules['phrases'], self::local_phrases() ) as $p ) {
			if ( is_array( $p ) && 2 === count( $p ) && @preg_match( '~' . str_replace( '~', '\~', (string) $p[0] ) . '~iu', $text, $m ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$add( (int) $p[1], 'phrase "' . mb_strtolower( mb_substr( $m[0], 0, 40 ) ) . '"' );
			}
		}
		foreach ( (array) $rules['patterns'] as $p ) {
			if ( is_array( $p ) && 3 === count( $p ) && @preg_match( '~' . str_replace( '~', '\~', (string) $p[0] ) . '~u', $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$add( (int) $p[1], (string) $p[2] );
			}
		}
		$links = preg_match_all( '~https?://|www\.~i', $msg );
		if ( $links ) {
			$add( min( 4, 2 * $links - 1 ), $links . ' link' . ( 1 === $links ? '' : 's' ) );
		}
		if ( preg_match( '/[\p{Cyrillic}\p{Han}\p{Hangul}\p{Arabic}\p{Thai}]/u', $text ) ) {
			$add( 2, 'non-Latin script' );
		}
		if ( preg_match( '~https?://|www\.|\d{3,}~i', $name ) ) {
			$add( 2, 'link or numbers in the name' );
		}
		if ( preg_match( '/^[A-Z][a-z]+[A-Z][a-z]+$/', $name ) && mb_strlen( trim( $msg ) ) < 80 ) {
			$add( 2, 'joined-up name with a one-line message' );
		}
		$fp = self::fingerprints( $email, $msg );
		if ( $fp && array_intersect( $fp, (array) $rules['block'] ) ) {
			$add( 4, 'seen as spam on your other sites' );
		}
		$at = (int) ( $rules['threshold'] ?? self::HOLD_AT );
		return array( 'spam' => $score >= max( 2, $at ), 'score' => $score, 'why' => $why, 'fp' => $fp );
	}

	/** Keyed hashes (only when shared rules brought a key, "pepper"): sender email, network, message. */
	private static function fingerprints( $email, $msg ) {
		$pep = (string) ( self::rules()['pepper'] ?? '' );
		if ( '' === $pep ) {
			return array();
		}
		$h   = static function ( $kind, $v ) use ( $pep ) {
			return $kind . ':' . substr( hash_hmac( 'sha256', $kind . '|' . $v, $pep ), 0, 24 );
		};
		$out = array();
		if ( is_email( $email ) ) {
			$out[] = $h( 'e', $email );
		}
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$out[] = $h( 'n', preg_replace( '/\.\d+$/', '.0', $ip ) );
		} elseif ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$out[] = $h( 'n', implode( ':', array_slice( explode( ':', inet_ntop( inet_pton( $ip ) ) ), 0, 3 ) ) );
		}
		$norm = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^\p{L}\s]+/u', ' ', mb_strtolower( $msg ) ) ) );
		if ( mb_strlen( $norm ) >= 30 ) {
			$out[] = $h( 'c', mb_substr( $norm, 0, 400 ) );
		}
		return $out;
	}

	/* ---------- checking and holding ---------- */

	/** @return array {spam, score, why, id?} */
	public static function check( array $f, $where, $ref = '', $gate = true ) {
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return array( 'spam' => false, 'score' => 0, 'why' => array() ); // Staff are never held.
		}
		$v = self::score( $f, $gate );
		self::count( $v['spam'], $where );
		if ( $v['spam'] ) {
			$v['id'] = self::hold( $f, $where, $v, $ref );
			self::report( 'spam', $where, $v['why'], $v['fp'] );
		}
		return $v;
	}

	public static function filter_check( $res, $fields, $where ) {
		return null !== $res ? $res : self::check( (array) $fields, (string) $where );
	}

	private static function hold( array $f, $where, array $v, $ref ) {
		$held = self::held();
		$keep = array();
		$room = 3000;
		foreach ( $f as $k => $val ) {
			if ( is_scalar( $val ) && $room > 0 && ! self::gate_field( $k ) && ! preg_match( '/pass|card|cvv|token|nonce/i', (string) $k ) ) {
				$keep[ sanitize_key( (string) $k ) ] = mb_substr( (string) $val, 0, $room );
				$room -= mb_strlen( $keep[ sanitize_key( (string) $k ) ] );
			}
		}
		$id = bin2hex( random_bytes( 6 ) );
		array_unshift(
			$held,
			array( 'id' => $id, 't' => time(), 'where' => $where, 'score' => $v['score'], 'why' => $v['why'], 'f' => $keep, 'ref' => (string) $ref, 'fp' => $v['fp'], 'state' => 'held' )
		);
		update_option( self::HELD, array_slice( $held, 0, 300 ), false );
		return $id;
	}

	public static function held() {
		$h = get_option( self::HELD, array() );
		return is_array( $h ) ? $h : array();
	}

	private static function count( $spam, $where = '' ) {
		$s   = get_site_option( self::STATS, array() );
		$s   = is_array( $s ) ? $s : array();
		$day = gmdate( 'Y-m-d' );
		$row = $s[ $day ] ?? array();
		$row[0] = (int) ( $row[0] ?? 0 ) + ( $spam ? 1 : 0 );
		$row[1] = (int) ( $row[1] ?? 0 ) + ( $spam ? 0 : 1 );
		if ( $spam && '' !== $where ) {
			$w            = is_array( $row['w'] ?? null ) ? $row['w'] : array();
			$w[ $where ]  = (int) ( $w[ $where ] ?? 0 ) + 1;
			$row['w']     = $w;
		}
		$s[ $day ] = $row;
		ksort( $s );
		update_site_option( self::STATS, array_slice( $s, -31, null, true ) );
	}

	/** Totals for the last 30 days: [held, let through]. */
	public static function totals() {
		$h = 0;
		$o = 0;
		foreach ( self::days( 30 ) as $x ) {
			$h += $x[0];
			$o += $x[1];
		}
		return array( $h, $o );
	}

	/** Day-by-day figures for the last $n days (oldest first): date => [held, ok, where => held]. */
	public static function days( $n ) {
		$s   = get_site_option( self::STATS, array() );
		$s   = is_array( $s ) ? $s : array();
		$out = array();
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			$d         = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$out[ $d ] = array( (int) ( $s[ $d ][0] ?? 0 ), (int) ( $s[ $d ][1] ?? 0 ), (array) ( $s[ $d ]['w'] ?? array() ) );
		}
		return $out;
	}

	private static function report( $kind, $where, array $why, array $fp ) {
		if ( ! $fp || ! SSS_Settings::get( 'spam' )['share'] ) {
			return;
		}
		$q   = get_option( self::OUT, array() );
		$q   = is_array( $q ) ? $q : array();
		$q[] = array( 'k' => $kind, 't' => time(), 'w' => $where, 'why' => array_slice( $why, 0, 6 ), 'fp' => $fp );
		update_option( self::OUT, array_slice( $q, -200 ), false );
	}

	public static function prune() {
		$cut = time() - self::KEEP;
		update_option( self::HELD, array_values( array_filter( self::held(), static function ( $x ) use ( $cut ) { return (int) $x['t'] >= $cut; } ) ), false );
	}

	/* ---------- hooks into WordPress and form plugins ---------- */

	private static function verdict( array $f, $where, $ref = '', $gate = true ) {
		if ( null === self::$verdict ) {
			self::$verdict = self::check( $f, $where, $ref, $gate );
		}
		return self::$verdict;
	}

	public static function comment( $approved, $c ) {
		if ( 'spam' === $approved || 'trash' === $approved || ! empty( $c['user_id'] ) || in_array( $c['comment_type'] ?? '', array( 'pingback', 'trackback' ), true ) ) {
			return $approved;
		}
		$v = self::verdict( array( 'name' => $c['comment_author'] ?? '', 'email' => $c['comment_author_email'] ?? '', 'website' => $c['comment_author_url'] ?? '', 'message' => $c['comment_content'] ?? '' ), 'comment' );
		return $v['spam'] ? 'spam' : $approved;
	}

	public static function signup( $errors, $login = '', $email = '' ) {
		if ( did_action( 'woocommerce_checkout_process' ) || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return $errors; // Never get between someone and paying.
		}
		$v = self::verdict( array( 'name' => (string) $login, 'email' => (string) $email, 'message' => '' ), 'sign-up' );
		if ( $v['spam'] && is_wp_error( $errors ) ) {
			$errors->add( 'sss_spam', __( 'Sorry, that sign-up looked automated. Please reload the page and try again.', 'simplyservices-shield' ) );
		}
		return $errors;
	}

	/** Pick name/email/message out of a form plugin's fields, by their names. */
	private static function pick( array $data ) {
		$f = array( 'name' => '', 'email' => '', 'message' => '' );
		foreach ( $data as $k => $v ) {
			$v = is_array( $v ) ? implode( ', ', array_filter( $v, 'is_scalar' ) ) : (string) $v;
			$k = strtolower( (string) $k );
			if ( '' === $v || 0 === strpos( $k, '_' ) || self::gate_field( $k ) ) {
				continue;
			}
			if ( '' === $f['email'] && is_email( trim( $v ) ) ) {
				$f['email'] = trim( $v );
			} elseif ( '' === $f['name'] && preg_match( '/name/', $k ) ) {
				$f['name'] = $v;
			} else {
				$f['message'] .= ( '' === $f['message'] ? '' : "\n" ) . $v;
				$f[ $k ]       = $v;
			}
		}
		return $f;
	}

	public static function cf7( $spam, $submission = null ) {
		if ( $spam || ! $submission || ! method_exists( $submission, 'get_posted_data' ) ) {
			return $spam;
		}
		$v = self::verdict( self::pick( (array) $submission->get_posted_data() ), 'Contact Form 7' );
		return $v['spam'];
	}

	public static function wpforms( $entry, $form ) {
		$data = array();
		foreach ( (array) ( $entry['fields'] ?? array() ) as $id => $val ) {
			$label          = strtolower( (string) ( $form['fields'][ $id ]['label'] ?? ( 'field' . $id ) ) );
			$data[ $label ] = $val;
		}
		$v = self::verdict( self::pick( $data ), 'WPForms' );
		if ( $v['spam'] && function_exists( 'wpforms' ) ) {
			wpforms()->process->errors[ $form['id'] ]['header'] = __( 'Sorry, that message looked automated. Please reload the page and try again.', 'simplyservices-shield' );
		}
	}

	public static function elementor( $record, $handler ) {
		$data = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $fd ) {
			$data[ strtolower( (string) ( $fd['title'] ?? $id ) ) ] = $fd['value'] ?? '';
		}
		$v = self::verdict( self::pick( $data ), 'Elementor form' );
		if ( $v['spam'] ) {
			$handler->add_error_message( __( 'Sorry, that message looked automated. Please reload the page and try again.', 'simplyservices-shield' ) );
			$handler->add_error( '__all__', '' );
			$handler->is_success = false;
		}
	}

	/* ---------- optional: shared rules from a site-management plugin ---------- */

	/**
	 * Rules in; this site's reports and totals out. Not called by Shield itself: a plugin that manages several
	 * sites can call it (over its own authenticated channel) to share rules and fingerprints between them.
	 *
	 * @param array|null $rules {v, threshold, phrases[[regex, score]], patterns[[regex, score, why]], block[], pepper (64 hex)}.
	 */
	public static function receive( $rules ) {
		if ( is_array( $rules ) && isset( $rules['phrases'] ) ) {
			$clean = array(
				'v'         => (int) ( $rules['v'] ?? 0 ),
				'threshold' => max( 2, min( 20, (int) ( $rules['threshold'] ?? self::HOLD_AT ) ) ),
				'phrases'   => array_slice( array_values( array_filter( (array) $rules['phrases'], 'is_array' ) ), 0, 300 ),
				'patterns'  => array_slice( array_values( array_filter( (array) $rules['patterns'], 'is_array' ) ), 0, 100 ),
				'block'     => array_slice( array_values( array_filter( (array) ( $rules['block'] ?? array() ), 'is_string' ) ), 0, 20000 ),
				'pepper'    => preg_match( '/^[a-f0-9]{64}$/', (string) ( $rules['pepper'] ?? '' ) ) ? $rules['pepper'] : '',
				'at'        => time(),
			);
			update_site_option( self::RULES, $clean );
		}
		$out = get_option( self::OUT, array() );
		update_option( self::OUT, array(), false );
		list( $h, $o ) = self::totals();
		$waiting       = count( array_filter( self::held(), static function ( $x ) { return 'held' === $x['state']; } ) );
		return array(
			'reports' => is_array( $out ) ? $out : array(),
			'held30'  => $h,
			'ok30'    => $o,
			'waiting' => $waiting,
			'off'     => self::off(),
			'v'       => SSS_VERSION,
		);
	}

	/* ---------- actions from the admin page ---------- */

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'sss_spam' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		$do   = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$id   = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$held = self::held();
		if ( 'on' === $do || 'off' === $do ) {
			self::set_off( 'off' === $do );
			do_action( 'sss_spam_switched', $do );
		}
		foreach ( $held as $i => $x ) {
			if ( $x['id'] !== $id ) {
				continue;
			}
			if ( 'ham' === $do ) {
				$held[ $i ]['state'] = 'released';
				if ( 'comment' === $x['where'] ) {
					self::release_comment( $x );
				}
				self::report( 'ham', $x['where'], array(), (array) ( $x['fp'] ?? array() ) );
				do_action( 'sss_spam_released', $x );
			} elseif ( 'delete' === $do ) {
				unset( $held[ $i ] );
			}
		}
		update_option( self::HELD, array_values( $held ), false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=sss-antispam' ) );
		exit;
	}

	private static function release_comment( array $x ) {
		$c = get_comments( array( 'status' => 'spam', 'author_email' => (string) ( $x['f']['email'] ?? '' ), 'number' => 20 ) );
		foreach ( $c as $one ) {
			if ( trim( $one->comment_content ) === trim( (string) ( $x['f']['message'] ?? '' ) ) ) {
				wp_set_comment_status( $one->comment_ID, 'approve' );
				return;
			}
		}
	}
}
