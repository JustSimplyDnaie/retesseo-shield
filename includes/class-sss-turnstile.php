<?php
/**
 * Turnstile: Cloudflare's bot check on the site's forms.
 *
 * - Forms: wp-login.php sign-in, sign-up and lost password; comments; WooCommerce sign-in, sign-up and
 *   lost password (checkout optional, off by default); Contact Form 7, WPForms and Elementor forms.
 * - Checked on the server with Cloudflare's siteverify (5 s timeout, one retry with the same idempotency
 *   key), and the answer must be for this site's host name and for the same form.
 * - When Cloudflare can't be reached: sign-in, comments, contact forms and checkout carry on (logged), so
 *   nobody is locked out; sign-up and lost password are refused (fail closed).
 * - Never on the REST API, XML-RPC, application passwords, WP-CLI or cron (machine-to-machine requests).
 * - The Turnstile script loads only on pages with a protected form, never delayed, and follows the site's
 *   light/dark mode. It adds to Shield's antispam; it doesn't replace it.
 * - A small "Secured by Cloudflare" line goes under each widget (at the foot of the form on wp-login.php).
 * - The secret key is kept in its own option (not autoloaded) and never shown again after saving.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Turnstile {

	const SECRET = 'sss_turnstile_secret';
	const LOG    = 'sss_turnstile_log';   // Recent refusals and fail-open passes (last 100).
	const STATS  = 'sss_turnstile_stats'; // Per day: passed, refused, open (last 30 days).
	const API    = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
	const VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
	const FIELD  = 'cf-turnstile-response';

	/** Forms refused when Cloudflare can't be reached. Everything else carries on (and is logged). */
	const CLOSED = array( 'register', 'lostpassword', 'wc_register', 'wc_lostpassword' );

	/** @var bool A widget was printed on this page. */
	private static $need = false;

	/** @var array Verdicts already worked out in this request, by form. */
	private static $memo = array();

	/** The forms Shield can protect: key => label. */
	public static function forms() {
		return array(
			'login'           => 'Sign-in (wp-login.php)',
			'register'        => 'Sign-up (wp-login.php)',
			'lostpassword'    => 'Lost password (wp-login.php)',
			'comments'        => 'Comments and product reviews (people not signed in)',
			'wc_login'        => 'WooCommerce: sign-in (My Account)',
			'wc_register'     => 'WooCommerce: sign-up (My Account)',
			'wc_lostpassword' => 'WooCommerce: lost password',
			'wc_checkout'     => 'WooCommerce: checkout (classic checkout)',
			'contact'         => 'Contact forms: Contact Form 7, WPForms, Elementor',
		);
	}

	public static function secret() {
		return (string) get_option( self::SECRET, '' );
	}

	public static function set_secret( $s ) {
		$s = trim( (string) $s );
		if ( '' === $s ) {
			delete_option( self::SECRET );
		} else {
			update_option( self::SECRET, $s, false );
		}
	}

	/** Switched on, with both keys. */
	public static function on() {
		$t = SSS_Settings::get( 'turnstile' );
		return ! empty( $t['enabled'] ) && '' !== trim( (string) $t['site_key'] ) && '' !== self::secret();
	}

	public static function form_on( $k ) {
		$t = SSS_Settings::get( 'turnstile' );
		return self::on() && ! empty( $t['forms'][ $k ] );
	}

	public static function init() {
		if ( ! self::on() ) {
			return;
		}
		$t = SSS_Settings::get( 'turnstile' );
		$f = (array) $t['forms'];
		// wp-login.php (also sign-in plugins that use its screens and hooks).
		if ( ! empty( $f['login'] ) ) {
			add_action( 'login_form', static function () { self::widget( 'login' ); } );
		}
		if ( ! empty( $f['register'] ) ) {
			add_action( 'register_form', static function () { self::widget( 'register' ); } );
			add_filter( 'registration_errors', array( __CLASS__, 'check_register' ), 5, 3 );
		}
		if ( ! empty( $f['lostpassword'] ) || ! empty( $f['wc_lostpassword'] ) ) {
			add_action( 'lostpassword_post', array( __CLASS__, 'check_lostpassword' ), 5, 2 );
		}
		if ( ! empty( $f['lostpassword'] ) ) {
			add_action( 'lostpassword_form', static function () { self::widget( 'lostpassword' ); } );
		}
		if ( ! empty( $f['login'] ) || ! empty( $f['wc_login'] ) ) {
			add_filter( 'authenticate', array( __CLASS__, 'check_login' ), 30, 1 );
		}
		add_action( 'login_footer', array( __CLASS__, 'script' ), 99 );
		// Comments.
		if ( ! empty( $f['comments'] ) ) {
			add_filter( 'comment_form_submit_field', array( __CLASS__, 'comment_field' ), 5 );
			add_filter( 'preprocess_comment', array( __CLASS__, 'check_comment' ), 1 );
		}
		// WooCommerce.
		if ( ! empty( $f['wc_login'] ) ) {
			add_action( 'woocommerce_login_form', static function () { self::widget( 'wc_login' ); } );
		}
		if ( ! empty( $f['wc_register'] ) ) {
			add_action( 'woocommerce_register_form', static function () { self::widget( 'wc_register' ); } );
			add_filter( 'woocommerce_registration_errors', array( __CLASS__, 'check_wc_register' ), 5, 3 );
		}
		if ( ! empty( $f['wc_lostpassword'] ) ) {
			add_action( 'woocommerce_lostpassword_form', static function () { self::widget( 'wc_lostpassword' ); } );
		}
		if ( ! empty( $f['wc_checkout'] ) ) {
			add_action( 'woocommerce_review_order_before_submit', static function () { self::widget( 'wc_checkout' ); } );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_checkout' ), 5, 2 );
		}
		// Contact forms (the widget is added in the browser, before the form's send button).
		if ( ! empty( $f['contact'] ) ) {
			add_filter( 'wpcf7_spam', array( __CLASS__, 'check_cf7' ), 5, 2 );
			add_action( 'wpforms_process_before', array( __CLASS__, 'check_wpforms' ), 4, 2 );
			add_action( 'elementor_pro/forms/validation', array( __CLASS__, 'check_elementor' ), 4, 2 );
		}
		add_action( 'wp_footer', array( __CLASS__, 'script' ), 98 );
	}

	/* ---------- in the page ---------- */

	public static function widget( $action ) {
		self::$need = true;
		echo '<div class="sss-ts" data-action="' . esc_attr( $action ) . '"></div>';
	}

	public static function comment_field( $submit ) {
		if ( is_user_logged_in() ) {
			return $submit;
		}
		ob_start();
		self::widget( 'comment' );
		return ob_get_clean() . $submit;
	}

	/** The contact form plugins active here (their forms get the widget in the browser). */
	private static function contact_selectors() {
		if ( ! self::form_on( 'contact' ) ) {
			return array();
		}
		$s = array();
		if ( defined( 'WPCF7_VERSION' ) ) {
			$s[] = 'form.wpcf7-form';
		}
		if ( function_exists( 'wpforms' ) && ! self::wpforms_own_turnstile() ) {
			$s[] = 'form.wpforms-form';
		}
		if ( defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			$s[] = 'form.elementor-form';
		}
		return $s;
	}

	/** WPForms set up with its own Turnstile: leave its forms alone. */
	private static function wpforms_own_turnstile() {
		$o = get_option( 'wpforms_settings', array() );
		return is_array( $o ) && 'turnstile' === ( $o['captcha-provider'] ?? '' ) && ! empty( $o['turnstile-site-key'] );
	}

	/**
	 * A small loader: finds the protected forms on the page and only then loads Turnstile (explicit
	 * rendering, so each widget gets this site's light/dark mode and is redrawn when it changes).
	 */
	public static function script() {
		static $done = false;
		$sel = self::contact_selectors();
		if ( $done || ( ! self::$need && ! $sel ) || is_admin() ) {
			return;
		}
		$done = true;
		$t    = SSS_Settings::get( 'turnstile' );
		$cfg  = array(
			'k'   => trim( (string) $t['site_key'] ),
			'a'   => 'invisible' === $t['mode'] ? 'interaction-only' : 'always',
			'sel' => implode( ',', $sel ),
			'api' => self::API . '?render=explicit&onload=sssTsLoad',
		);
		$js   = '(function(){var C=' . wp_json_encode( $cfg ) . ',d=document,R=d.documentElement,L=0,T;'
			. 'function css(){if(d.getElementById("sss-ts-css"))return;var s=d.createElement("style");s.id="sss-ts-css";s.textContent=".sss-ts{margin:0 0 4px;min-height:65px;max-width:100%}.sss-ts:empty{min-height:65px}.sss-ts-by{margin:4px 0 12px;font-size:12px;line-height:1.4;opacity:.8;clear:both}.sss-ts-by a{color:inherit;text-decoration:underline;text-underline-offset:2px}.sss-ts-by a:hover,.sss-ts-by a:focus-visible{opacity:1;text-decoration-thickness:2px}form>.sss-ts-by:last-child{margin:14px 0 0;text-align:center}";d.head.appendChild(s)}'
			. 'function add(f){if(f.querySelector(".sss-ts"))return;var b=d.createElement("div");b.className="sss-ts";'
			. 'b.setAttribute("data-action",f.matches(".wpcf7-form")?"cf7":f.matches(".wpforms-form")?"wpforms":"elementor");'
			. 'var s=f.querySelector(".wpforms-submit-container,.e-form__buttons,.elementor-field-type-submit")||f.querySelector(".wpcf7-submit,[type=submit],button:not([type])"),w=b;'
			. 'if(f.matches(".elementor-form")){w=d.createElement("div");w.className="elementor-field-group elementor-column elementor-col-100";w.appendChild(b)}'
			. 'if(s&&f.matches(".wpcf7-form")){var p=s.closest("p");if(p&&f.contains(p))s=p}'
			. 'if(s&&s.parentNode)s.parentNode.insertBefore(w,s);else f.appendChild(w)}'
			. 'function boxes(){if(C.sel)d.querySelectorAll(C.sel).forEach(add);return d.querySelectorAll(".sss-ts")}'
			. 'function lum(c){var m=(c||"").match(/[\d.]+/g);if(!m||m.length<3||(m.length>3&&+m[3]<.5))return -1;return(.2126*m[0]+.7152*m[1]+.0722*m[2])/255}'
			. 'function dark(b){var e=b;while(e&&e.nodeType===1){var l=lum(getComputedStyle(e).backgroundColor);if(l>=0)return l<.5;e=e.parentElement}'
			. 'var A=["data-theme","data-mode","data-color-scheme","data-bs-theme","data-color-mode"],E=[R,d.body];for(var i=0;i<E.length;i++){if(!E[i])continue;for(var j=0;j<A.length;j++){var v=(E[i].getAttribute(A[j])||"").toLowerCase();if(v==="dark")return true;if(v==="light")return false}'
			. 'if(/(^|\\s)(dark|is-dark|dark-mode|theme-dark)(\\s|$)/.test(E[i].className||""))return true}return !!(window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches)}'
			. 'function draw(b){if(!window.turnstile)return;var t=dark(b)?"dark":"light";if(b._w!=null&&b.isConnected){if(b._t===t)return;try{turnstile.remove(b._w)}catch(x){}}'
			. 'b._t=t;b._w=turnstile.render(b,{sitekey:C.k,action:b.getAttribute("data-action"),theme:t,appearance:C.a,size:b.clientWidth>=300?"flexible":"compact","refresh-expired":"auto"})}'
			. 'function by(b){if(b._by&&b._by.isConnected)return;var p=d.createElement("p"),a=d.createElement("a");p.className="sss-ts-by";a.href="https://www.cloudflare.com/products/turnstile/";a.target="_blank";a.rel="noopener";a.textContent="Secured by Cloudflare";p.appendChild(a);var f=b.closest("form");if(f&&/^(loginform|registerform|lostpasswordform)$/.test(f.id))f.appendChild(p);else b.parentNode.insertBefore(p,b.nextSibling);b._by=p}function all(){boxes().forEach(function(b){draw(b);by(b)})}function later(){clearTimeout(T);T=setTimeout(function(){if(L)all();else go()},250)}'
			. 'function reset(f){var b=f&&f.querySelector&&f.querySelector(".sss-ts");if(b&&b._w!=null)setTimeout(function(){try{turnstile.reset(b._w)}catch(x){}},1500)}'
			. 'window.sssTsLoad=function(){L=1;all();new MutationObserver(later).observe(R,{attributes:true,attributeFilter:["class","data-theme","data-mode","data-color-scheme"]});'
			. 'if(d.body)new MutationObserver(later).observe(d.body,{attributes:true,attributeFilter:["class","data-theme"],childList:true,subtree:true});'
			. 'if(window.matchMedia)matchMedia("(prefers-color-scheme: dark)").addEventListener("change",later);'
			. 'd.addEventListener("submit",function(e){reset(e.target)},true);'
			. 'if(window.jQuery)jQuery(d.body).on("updated_checkout",all).on("checkout_error",function(){reset(d.querySelector("form.checkout"))})};'
			. 'function go(){if(L||!boxes().length)return;L=-1;css();var s=d.createElement("script");s.src=C.api;s.async=true;s.setAttribute("data-cfasync","false");s.setAttribute("data-sss-skip","");d.head.appendChild(s)}'
			. 'if(d.readyState==="loading")d.addEventListener("DOMContentLoaded",go);else go();'
			. 'if(d.body&&!L)new MutationObserver(function(){if(!L)later()}).observe(d.body,{childList:true,subtree:true})})();';
		echo '<script id="sss-turnstile" data-sss-skip data-cfasync="false">' . $js . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- built above from JSON-encoded values.
	}

	/* ---------- checking ---------- */

	/** Requests between machines: never asked for a bot check. */
	private static function machine() {
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
			|| wp_doing_cron() || did_action( 'application_password_did_authenticate' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ); // phpcs:ignore WordPress.Security
	}

	private static function on_login_page() {
		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' );
	}

	// phpcs:disable WordPress.Security.NonceVerification -- these run inside the forms' own handlers.

	/** Sign-in: after the password check, so a wrong password and a failed bot check look the same. */
	public static function check_login( $user ) {
		if ( null === $user || self::machine() ) {
			return $user;
		}
		if ( isset( $_POST['woocommerce-login-nonce'] ) ) {
			$k = 'wc_login';
		} elseif ( self::on_login_page() && isset( $_POST['log'] ) ) {
			$k = 'login';
		} else {
			return $user;
		}
		if ( ! self::form_on( $k ) ) {
			return $user;
		}
		$v = self::verify( $k );
		return $v['ok'] ? $user : new WP_Error( 'sss_turnstile', self::message() );
	}

	public static function check_register( $errors, $login = '', $email = '' ) {
		if ( ! self::machine() && self::on_login_page() && is_wp_error( $errors ) ) {
			$v = self::verify( 'register' );
			if ( ! $v['ok'] ) {
				$errors->add( 'sss_turnstile', self::message( $v ) );
			}
		}
		return $errors;
	}

	public static function check_wc_register( $errors, $login = '', $email = '' ) {
		if ( ! self::machine() && isset( $_POST['woocommerce-register-nonce'] ) && is_wp_error( $errors ) ) {
			$v = self::verify( 'wc_register' );
			if ( ! $v['ok'] ) {
				$errors->add( 'sss_turnstile', self::message( $v ) );
			}
		}
		return $errors;
	}

	public static function check_lostpassword( $errors, $user = null ) {
		if ( self::machine() || ! is_wp_error( $errors ) ) {
			return;
		}
		if ( isset( $_POST['woocommerce-lost-password-nonce'] ) ) {
			$k = 'wc_lostpassword';
		} elseif ( self::on_login_page() && isset( $_POST['user_login'] ) ) {
			$k = 'lostpassword';
		} else {
			return; // An admin sending a reset link, or another plugin.
		}
		if ( self::form_on( $k ) ) {
			$v = self::verify( $k );
			if ( ! $v['ok'] ) {
				$errors->add( 'sss_turnstile', self::message( $v ) );
			}
		}
	}

	public static function check_comment( $c ) {
		if ( self::machine() || is_user_logged_in() || ! empty( $c['user_id'] ) || in_array( $c['comment_type'] ?? '', array( 'pingback', 'trackback' ), true ) ) {
			return $c;
		}
		$v = self::verify( 'comment' );
		if ( ! $v['ok'] ) {
			wp_die( esc_html( self::message( $v ) ), 'Bot check', array( 'response' => 403, 'back_link' => true ) );
		}
		return $c;
	}

	public static function check_checkout( $data, $errors ) {
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_wp_error( $errors ) ) {
			return;
		}
		$v = self::verify( 'wc_checkout' );
		if ( ! $v['ok'] ) {
			$errors->add( 'sss_turnstile', self::message( $v ) );
		}
	}

	public static function check_cf7( $spam, $submission = null ) {
		if ( $spam ) {
			return $spam;
		}
		return ! self::verify( 'cf7' )['ok'];
	}

	public static function check_wpforms( $entry, $form ) {
		if ( self::wpforms_own_turnstile() ) {
			return;
		}
		$v = self::verify( 'wpforms' );
		if ( ! $v['ok'] && function_exists( 'wpforms' ) ) {
			wpforms()->process->errors[ $form['id'] ]['header'] = self::message( $v );
		}
	}

	public static function check_elementor( $record, $handler ) {
		$v = self::verify( 'elementor' );
		if ( ! $v['ok'] ) {
			$handler->add_error_message( self::message( $v ) );
			$handler->add_error( '__all__', '' );
			$handler->is_success = false;
		}
	}

	private static function message( $v = array() ) {
		if ( ! empty( $v['why'] ) && 'unreachable' === $v['why'] ) {
			return __( 'The bot check couldn’t be completed just now. Please try again in a minute.', 'retesseo-shield' );
		}
		return __( 'Please complete the bot check (Cloudflare Turnstile) and try again.', 'retesseo-shield' );
	}

	/**
	 * Check this request's Turnstile answer for one form.
	 *
	 * @return array {ok: bool, why: string}. why: passed | allow-list | missing | invalid | hostname | action | unreachable.
	 */
	public static function verify( $form ) {
		if ( isset( self::$memo[ $form ] ) ) {
			return self::$memo[ $form ];
		}
		$ip    = SSS_Consent_Log::visitor_ip();
		$token = isset( $_POST[ self::FIELD ] ) ? (string) wp_unslash( $_POST[ self::FIELD ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- opaque token, only sent to Cloudflare.
		$codes = array();
		if ( self::allowed( $ip ) ) {
			$why = 'allow-list';
		} elseif ( '' === $token || strlen( $token ) > 2048 ) {
			$why = 'missing';
		} else {
			$why  = 'unreachable';
			$body = array(
				'secret'          => self::secret(),
				'response'        => $token,
				'idempotency_key' => wp_generate_uuid4(), // A retry of the same check is answered, not refused as a reused token.
			);
			if ( $ip ) {
				$body['remoteip'] = $ip;
			}
			$url = (string) apply_filters( 'sss_turnstile_verify_url', self::VERIFY );
			$j   = null;
			for ( $i = 0; $i < 2 && null === $j; $i++ ) {
				$r = wp_remote_post( $url, array( 'timeout' => 5, 'redirection' => 0, 'body' => $body ) );
				if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
					$x = json_decode( (string) wp_remote_retrieve_body( $r ), true );
					$j = is_array( $x ) ? $x : null;
				}
			}
			if ( is_array( $j ) ) {
				$codes = array_map( 'strval', (array) ( $j['error-codes'] ?? array() ) );
				if ( ! empty( $j['success'] ) ) {
					$host = strtolower( (string) ( $j['hostname'] ?? '' ) );
					if ( ! in_array( $host, self::hosts(), true ) ) {
						$why = 'hostname';
					} elseif ( (string) ( $j['action'] ?? '' ) !== $form ) {
						$why = 'action';
					} else {
						$why = 'passed';
					}
				} else {
					$why = in_array( 'internal-error', $codes, true ) ? 'unreachable' : 'invalid';
				}
			}
		}
		$ok = in_array( $why, array( 'passed', 'allow-list' ), true ) || ( 'unreachable' === $why && ! in_array( $form, self::CLOSED, true ) );
		self::note( $form, $why, $ok, $codes, $ip );
		self::$memo[ $form ] = array( 'ok' => $ok, 'why' => $why );
		return self::$memo[ $form ];
	}

	// phpcs:enable

	/** Host names a Turnstile answer may come from: this site's addresses. */
	private static function hosts() {
		$h = array();
		foreach ( array( home_url(), site_url() ) as $u ) {
			$h[] = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
		}
		return array_values( array_unique( array_filter( (array) apply_filters( 'sss_turnstile_hosts', $h ) ) ) );
	}

	/** On the "always allow" list (addresses or ranges, one per line). */
	public static function allowed( $ip ) {
		$list = preg_split( '/[\s,]+/', (string) SSS_Settings::get( 'turnstile' )['allow'], -1, PREG_SPLIT_NO_EMPTY );
		$bin  = $ip ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $list || false === $bin ) {
			return false;
		}
		foreach ( $list as $e ) {
			$p    = explode( '/', $e, 2 );
			$net  = @inet_pton( $p[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = isset( $p[1] ) ? max( 0, min( strlen( $bin ) * 8, (int) $p[1] ) ) : strlen( $bin ) * 8;
			$full = intdiv( $bits, 8 );
			$rest = $bits % 8;
			if ( substr( $bin, 0, $full ) !== substr( $net, 0, $full ) ) {
				continue;
			}
			if ( $rest ) {
				$m = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
				if ( ( ord( $bin[ $full ] ) & $m ) !== ( ord( $net[ $full ] ) & $m ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}

	/** Count every check; keep the last 100 that didn't simply pass. */
	private static function note( $form, $why, $ok, array $codes, $ip ) {
		$day   = gmdate( 'Y-m-d' );
		$s     = get_option( self::STATS, array() );
		$s     = is_array( $s ) ? $s : array();
		$col   = 'passed' === $why || 'allow-list' === $why ? 'passed' : ( $ok ? 'open' : 'refused' );
		$s[ $day ][ $col ] = (int) ( $s[ $day ][ $col ] ?? 0 ) + 1;
		ksort( $s );
		update_option( self::STATS, array_slice( $s, -30, null, true ), false );
		if ( 'passed' !== $why ) {
			$log   = get_option( self::LOG, array() );
			$log   = is_array( $log ) ? $log : array();
			$log[] = array( 't' => time(), 'form' => $form, 'why' => $why, 'ok' => $ok ? 1 : 0, 'codes' => array_slice( $codes, 0, 4 ), 'ip' => SSS_Consent_Log::anonymise( $ip ) );
			update_option( self::LOG, array_slice( $log, -100 ), false );
		}
		if ( 'unreachable' === $why ) {
			error_log( 'Retesseo Shield: Cloudflare Turnstile could not be reached for ' . $form . ( $ok ? ' (let through)' : ' (refused)' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** Totals over the last 30 days: [passed, refused, open]. */
	public static function totals() {
		$s = get_option( self::STATS, array() );
		$t = array( 'passed' => 0, 'refused' => 0, 'open' => 0 );
		foreach ( is_array( $s ) ? $s : array() as $d ) {
			foreach ( $t as $k => $v ) {
				$t[ $k ] += (int) ( $d[ $k ] ?? 0 );
			}
		}
		return $t;
	}

	public static function recent() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? array_reverse( $log ) : array();
	}

	/** The plugins here whose forms can be protected (for the settings screen). */
	public static function present() {
		return array(
			'wc'        => class_exists( 'WooCommerce' ),
			'cf7'       => defined( 'WPCF7_VERSION' ),
			'wpforms'   => function_exists( 'wpforms' ),
			'elementor' => defined( 'ELEMENTOR_PRO_VERSION' ),
			'register'  => (bool) get_option( 'users_can_register' ),
		);
	}
}
