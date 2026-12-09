<?php
/**
 * Admin screens: Retesseo Shield → Overview, Antispam, Cookies, Consent log, Policies, Hardening, Speed (site admins).
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Admin {

	const CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_sss_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_sss_reask', array( __CLASS__, 'reask' ) );
		add_action( 'admin_post_sss_images', array( __CLASS__, 'images' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'css' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SSS_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function links( $l ) {
		array_unshift( $l, '<a href="' . esc_url( admin_url( 'admin.php?page=sss' ) ) . '">Settings</a>' );
		return $l;
	}

	public static function menu() {
		$held = count( array_filter( SSS_Antispam::held(), static function ( $x ) { return 'held' === $x['state']; } ) );
		$bub  = $held ? ' <span class="awaiting-mod">' . (int) $held . '</span>' : '';
		add_menu_page( 'Retesseo Shield', 'Retesseo Shield' . $bub, self::CAP, 'sss', array( __CLASS__, 'page_overview' ), 'dashicons-shield', 80 );
		add_submenu_page( 'sss', 'Retesseo Shield overview', 'Overview', self::CAP, 'sss', array( __CLASS__, 'page_overview' ) );
		add_submenu_page( 'sss', 'Antispam', 'Antispam' . $bub, self::CAP, 'sss-antispam', array( __CLASS__, 'page_antispam' ) );
		add_submenu_page( 'sss', 'Cookies and consent', 'Cookies', self::CAP, 'sss-cookies', array( __CLASS__, 'page_cookies' ) );
		add_submenu_page( 'sss', 'Consent log', 'Consent log', self::CAP, 'sss-log', array( __CLASS__, 'page_log' ) );
		add_submenu_page( 'sss', 'Policies', 'Policies', self::CAP, 'sss-policies', array( __CLASS__, 'page_policies' ) );
		add_submenu_page( 'sss', 'Hardening', 'Hardening', self::CAP, 'sss-hardening', array( __CLASS__, 'page_hardening' ) );
		add_submenu_page( 'sss', 'Speed', 'Speed', self::CAP, 'sss-speed', array( __CLASS__, 'page_speed' ) );
		add_submenu_page( 'sss', 'Turnstile', 'Turnstile', self::CAP, 'sss-turnstile', array( __CLASS__, 'page_turnstile' ) );
	}

	public static function css( $hook ) {
		if ( false === strpos( (string) $hook, 'sss' ) ) {
			return;
		}
		wp_register_style( 'sss-admin', false, array(), SSS_VERSION );
		wp_enqueue_style( 'sss-admin' );
		wp_add_inline_style(
			'sss-admin',
			'.sss-wrap{max-width:1100px}.sss-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:14px 0}'
			. '.sss-card{border:1px solid rgba(128,128,128,.35);border-radius:12px;padding:14px 16px;background:rgba(128,128,128,.06)}.sss-card b{display:block;font-size:26px;line-height:1.2;margin:2px 0}'
			. '.sss-card small{opacity:.8}.sss-bars{display:flex;align-items:flex-end;gap:3px;height:90px;margin:8px 0 2px}.sss-bars span{flex:1;background:currentColor;opacity:.55;min-height:1px;border-radius:2px 2px 0 0}'
			. '.sss-bars span.ok{opacity:.18}.sss-box{border:1px solid rgba(128,128,128,.35);border-radius:12px;padding:6px 18px 14px;margin:0 0 16px}.sss-box h2{margin-top:14px}'
			. '.sss-pill{display:inline-block;padding:1px 9px;border-radius:99px;font-size:12px;border:1px solid currentColor}.sss-pill.accepted{color:#1b7f46}.sss-pill.declined{color:#b32d2e}.sss-pill.partial{color:#996800}'
			. '.sss-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:10px 0}.sss-filters label{display:flex;flex-direction:column;font-size:12px;gap:2px}'
			. '.sss-held{max-width:900px;padding:10px 16px;margin:0 0 10px}.sss-form th{width:220px}.sss-credit{opacity:.75;margin-top:24px}'
		);
	}

	private static function head( $title, $sub = '' ) {
		echo '<div class="wrap sss-wrap"><h1>' . esc_html( $title ) . '</h1>';
		if ( $sub ) {
			echo '<p>' . wp_kses_post( $sub ) . '</p>';
		}
		// Only our own messages, by key (a link can't put its own words on this screen).
		$msgs = array(
			'saved'  => 'Saved.',
			'reask'  => 'Everyone will be asked again.',
			'images' => 'Making copies in the background. This page shows the progress.',
		);
		$key  = isset( $_GET['sss_msg'] ) ? sanitize_key( wp_unslash( $_GET['sss_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $msgs[ $key ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msgs[ $key ] ) . '</p></div>';
		}
	}

	private static function foot() {
		echo '<p class="sss-credit">Retesseo Shield ' . esc_html( SSS_VERSION ) . ' · Made by <a href="https://dnaie.com" target="_blank" rel="noopener">JustSimplyDnaie</a> for <a href="https://retesseo.com" target="_blank" rel="noopener">Retesseo</a></p></div>';
	}

	private static function form_open( $part ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sss_save_' . $part );
		echo '<input type="hidden" name="action" value="sss_save"><input type="hidden" name="part" value="' . esc_attr( $part ) . '">';
	}

	private static function check( $name, $on, $label ) {
		printf( '<label><input type="checkbox" name="%s" value="1"%s> %s</label><br>', esc_attr( $name ), checked( (bool) $on, true, false ), wp_kses_post( $label ) );
	}

	/* ---------- Overview ---------- */

	public static function page_overview() {
		list( $h, $o ) = SSS_Antispam::totals();
		$waiting       = count( array_filter( SSS_Antispam::held(), static function ( $x ) { return 'held' === $x['state']; } ) );
		$c             = SSS_Settings::get( 'consent' );
		$f             = SSS_Consent_Log::filters( array( 'from' => gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ) ) );
		$n             = SSS_Consent_Log::counts( $f );
		$u             = SSS_Policies::urls();
		$hd            = SSS_Settings::get( 'hardening' );
		$sp            = SSS_Settings::get( 'speed' );
		$xm            = SSS_Hardening::xmlrpc_mode();
		$ts            = SSS_Settings::get( 'turnstile' );
		$tt            = SSS_Turnstile::totals();
		$on            = array_keys( array_filter( array( 'theme files by file time' => $sp['bust'], 'no emoji script' => $sp['emoji'], 'trackers after first interaction' => $sp['delay'], 'WebP images' => $sp['webp'] ) ) );
		self::head( 'Retesseo Shield', 'Antispam, cookie consent, policies, hardening and speed for this site.' );
		echo '<div class="sss-cards">';
		printf( '<div class="sss-card"><small>Spam held, last 30 days</small><b>%d</b><small>%d messages let through</small></div>', (int) $h, (int) $o );
		printf( '<div class="sss-card"><small>Waiting for review</small><b>%d</b><small><a href="%s">Open the spam folder</a></small></div>', (int) $waiting, esc_url( admin_url( 'admin.php?page=sss-antispam' ) ) );
		printf( '<div class="sss-card"><small>Cookie choices, last 30 days</small><b>%d</b><small>%d accepted · %d partly · %d declined</small></div>', (int) $n['total'], (int) $n['accepted'], (int) $n['partial'], (int) $n['declined'] );
		printf( '<div class="sss-card"><small>Cookie consent</small><b style="font-size:18px">%s</b><small>%s</small></div>', $c['enabled'] ? ( 'embeds' === $c['mode'] ? 'Embeds only' : 'Banner on' ) : 'Off', esc_html( $c['enabled'] ? 'Policy revision ' . (int) $c['revision'] : 'No trackers are held back' ) );
		printf(
			'<div class="sss-card"><small>Hardening</small><b style="font-size:18px">%s</b><small>User names %s · XML-RPC %s<br><a href="%s">Hardening settings</a></small></div>',
			( $hd['users'] && 'on' !== $xm ) ? 'On' : ( ( $hd['users'] || 'on' !== $xm ) ? 'Partly on' : 'Off' ),
			$hd['users'] ? 'private' : 'public',
			esc_html( $xm ),
			esc_url( admin_url( 'admin.php?page=sss-hardening' ) )
		);
		printf(
			'<div class="sss-card"><small>Speed</small><b style="font-size:18px">%d of 4 on</b><small>%s<br><a href="%s">Speed settings</a> · <a href="%s">Clear caches</a></small></div>',
			count( $on ),
			esc_html( $on ? ucfirst( implode( ', ', $on ) ) : 'Nothing switched on' ),
			esc_url( admin_url( 'admin.php?page=sss-speed' ) ),
			esc_url( SSS_Speed::clear_url( admin_url( 'admin.php?page=sss' ) ) )
		);
		printf(
			'<div class="sss-card"><small>Turnstile bot check</small><b style="font-size:18px">%s</b><small>%s<br><a href="%s">Turnstile settings</a></small></div>',
			SSS_Turnstile::on() ? 'On' : 'Off',
			esc_html( SSS_Turnstile::on() ? sprintf( '%d of %d forms · last 30 days: %d passed, %d refused', count( array_filter( (array) $ts['forms'] ) ), count( SSS_Turnstile::forms() ), $tt['passed'], $tt['refused'] ) : ( $ts['enabled'] ? 'Needs both keys' : 'No bot check on forms' ) ),
			esc_url( admin_url( 'admin.php?page=sss-turnstile' ) )
		);
		echo '</div>';
		echo '<div class="sss-box"><h2>Spam, last 30 days</h2>';
		self::bars();
		echo '<p class="description">Dark bars: held as spam. Light bars: let through. ' . ( SSS_Antispam::off() ? '<strong>Antispam is switched off.</strong>' : '' ) . '</p></div>';
		echo '<div class="sss-box"><h2>Policies</h2><p>Privacy policy: ' . ( $u['privacy'] ? '<a href="' . esc_url( $u['privacy'] ) . '">' . esc_html( $u['privacy'] ) . '</a>' : '<em>none set</em>' ) . '<br>Cookie policy: ' . ( $u['cookie'] ? '<a href="' . esc_url( $u['cookie'] ) . '">' . esc_html( $u['cookie'] ) . '</a>' : '<em>none set</em>' ) . '</p><p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=sss-policies' ) ) . '">Manage policies</a></p></div>';
		self::foot();
	}

	private static function bars() {
		$days = SSS_Antispam::days( 30 );
		$max  = 1;
		foreach ( $days as $d ) {
			$max = max( $max, $d[0] + $d[1] );
		}
		echo '<div class="sss-bars" role="img" aria-label="Spam held and messages let through per day">';
		foreach ( $days as $day => $d ) {
			printf( '<span title="%s: %d held, %d let through" style="height:%d%%"></span>', esc_attr( $day ), (int) $d[0], (int) $d[1], (int) round( 100 * $d[0] / $max ) );
		}
		echo '</div><div class="sss-bars" style="height:30px;margin-top:0">';
		foreach ( $days as $day => $d ) {
			printf( '<span class="ok" style="height:%d%%"></span>', (int) round( 100 * $d[1] / $max ) );
		}
		echo '</div>';
		$where = array();
		foreach ( $days as $d ) {
			foreach ( $d[2] as $w => $k ) {
				$where[ $w ] = ( $where[ $w ] ?? 0 ) + (int) $k;
			}
		}
		if ( $where ) {
			arsort( $where );
			echo '<p>Held by place: ' . esc_html( implode( ' · ', array_map( static function ( $w, $k ) { return ucfirst( $w ) . ' ' . $k; }, array_keys( $where ), $where ) ) ) . '</p>';
		}
	}

	/* ---------- Antispam ---------- */

	public static function page_antispam() {
		$s    = SSS_Settings::get( 'spam' );
		$r    = SSS_Antispam::rules();
		$held = SSS_Antispam::held();
		list( $h, $o ) = SSS_Antispam::totals();
		$show = isset( $_GET['show'] ) ? sanitize_key( wp_unslash( $_GET['show'] ) ) : 'held'; // phpcs:ignore WordPress.Security.NonceVerification
		$list = array_values( array_filter( $held, static function ( $x ) use ( $show ) { return 'all' === $show || $x['state'] === $show; } ) );
		self::head( 'Antispam', 'Retesseo Shield by <a href="https://dnaie.com" target="_blank" rel="noopener">JustSimplyDnaie</a> checks comments, sign-ups and contact forms. Nothing is deleted straight away: caught messages wait here for 30 days.' );
		if ( ! SSS_Antispam::takes_over() ) {
			echo '<div class="notice notice-warning"><p>Another plugin handles antispam on this site, so Shield’s antispam is waiting.</p></div>';
		}
		printf(
			'<p>Last 30 days: <strong>%d</strong> held as spam, %d let through. Rules: %s.%s</p>',
			(int) $h,
			(int) $o,
			empty( $r['at'] ) ? 'built-in' : 'shared (sent by a site-management plugin), updated ' . esc_html( human_time_diff( (int) $r['at'] ) ) . ' ago',
			SSS_Antispam::off() ? ' <strong>Antispam is switched off on this site.</strong>' : ''
		);
		$base = admin_url( 'admin.php?page=sss-antispam' );
		echo '<p>';
		foreach ( array( 'held' => 'Held', 'released' => 'Marked not spam', 'all' => 'Everything' ) as $k => $label ) {
			printf( '<a class="button%s" href="%s">%s</a> ', $k === $show ? ' button-primary' : '', esc_url( add_query_arg( 'show', $k, $base ) ), esc_html( $label ) );
		}
		echo '</p>';
		if ( ! $list ) {
			echo '<p><em>Nothing here.</em></p>';
		}
		foreach ( array_slice( $list, 0, 100 ) as $x ) {
			echo '<div class="card sss-held">';
			printf( '<p style="margin:4px 0"><strong>%s</strong> · %s ago · score %d · %s</p>', esc_html( ucfirst( $x['where'] ) ), esc_html( human_time_diff( (int) $x['t'] ) ), (int) $x['score'], esc_html( implode( ', ', (array) $x['why'] ) ) );
			echo '<table class="widefat striped" style="margin:6px 0">';
			foreach ( (array) $x['f'] as $k => $val ) {
				printf( '<tr><th style="width:120px">%s</th><td style="white-space:pre-wrap">%s</td></tr>', esc_html( ucfirst( $k ) ), esc_html( mb_substr( (string) $val, 0, 1500 ) ) );
			}
			echo '</table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px;flex-wrap:wrap">';
			wp_nonce_field( 'sss_spam' );
			echo '<input type="hidden" name="action" value="sss_spam"><input type="hidden" name="id" value="' . esc_attr( $x['id'] ) . '">';
			if ( 'held' === $x['state'] ) {
				echo '<button class="button button-primary" name="do" value="ham">Not spam</button>';
			}
			if ( ! empty( $x['f']['email'] ) && is_email( $x['f']['email'] ) ) {
				printf( '<a class="button" href="%s">Reply by email</a>', esc_url( 'mailto:' . $x['f']['email'] ) );
			}
			echo '<button class="button-link" style="color:#b32d2e" name="do" value="delete">Delete</button></form></div>';
		}
		echo '<div class="sss-box"><h2>Settings</h2>';
		self::form_open( 'spam' );
		echo '<table class="form-table sss-form"><tr><th>Check</th><td>';
		self::check( 'comments', $s['comments'], 'Comments and product reviews' );
		self::check( 'signups', $s['signups'], 'Account sign-ups (never sign-in or checkout)' );
		self::check( 'forms', $s['forms'], 'Contact forms (Contact Form 7, WPForms, Elementor). Themes can use the <code>sss_shield_check</code> filter too.' );
		echo '</td></tr><tr><th>Shared reputation</th><td>';
		self::check( 'share', $s['share'], 'Queue scrambled fingerprints of caught spam (never names, addresses or messages) for a site-management plugin that shares rules between your sites, so your other sites can block it too. Only used when such a plugin collects them (see <code>SSS_Antispam::receive()</code>).' );
		echo '</td></tr><tr><th><label for="sss-extra">This site’s own phrases</label></th><td><textarea id="sss-extra" name="extra" rows="5" class="large-text code" placeholder="4 | crypto investment">' . esc_textarea( $s['extra'] ) . '</textarea>';
		printf( '<p class="description">One per line: <code>score | words or pattern</code>. Added to the %s rules. A message is held at a score of %d.</p></td></tr></table>', empty( $r['at'] ) ? 'built-in' : 'shared', (int) ( $r['threshold'] ?? 4 ) );
		submit_button( 'Save antispam settings' );
		echo '</form><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sss_spam' );
		echo '<input type="hidden" name="action" value="sss_spam">';
		echo SSS_Antispam::off() ? '<button class="button" name="do" value="on">Switch antispam on</button>' : '<button class="button" name="do" value="off" onclick="return confirm(\'Switch spam protection off on this site?\')">Switch antispam off on this site</button>';
		echo '</form></div>';
		self::foot();
	}

	/* ---------- Cookies ---------- */

	public static function page_cookies() {
		$c    = SSS_Settings::get( 'consent' );
		$svc  = SSS_Consent::services();
		$seen = SSS_Consent::seen();
		self::head( 'Cookies and consent', 'Holds back trackers, maps and videos until visitors agree, and keeps a record of every choice.' );
		self::form_open( 'consent' );
		echo '<div class="sss-box"><h2>Consent</h2><table class="form-table sss-form"><tr><th>Status</th><td>';
		self::check( 'enabled', $c['enabled'], '<strong>Use Shield’s consent manager on this site</strong>' );
		echo '</td></tr><tr><th>How to ask</th><td>';
		foreach ( array( 'banner' => 'Banner: ask every visitor (for sites with analytics or advertising)', 'embeds' => 'No banner: only maps and videos ask, where they appear (for sites without trackers)' ) as $k => $l ) {
			printf( '<label><input type="radio" name="mode" value="%s"%s> %s</label><br>', esc_attr( $k ), checked( $c['mode'], $k, false ), esc_html( $l ) );
		}
		echo '</td></tr><tr><th>Categories</th><td>';
		foreach ( SSS_Consent_Log::CATS as $cat ) {
			echo '<p><label><input type="checkbox" name="show[' . esc_attr( $cat ) . ']" value="1"' . checked( ! empty( $c['show'][ $cat ] ), true, false ) . '> Always offer</label> ';
			echo '<input type="text" name="labels[' . esc_attr( $cat ) . '][0]" value="' . esc_attr( $c['labels'][ $cat ][0] ) . '" style="width:160px"> ';
			echo '<input type="text" name="labels[' . esc_attr( $cat ) . '][1]" value="' . esc_attr( $c['labels'][ $cat ][1] ) . '" class="large-text" style="margin-top:4px"></p>';
		}
		echo '<p class="description">Categories with services found on the site are offered anyway. Offered now: <strong>' . esc_html( implode( ', ', SSS_Consent::shown() ) ? implode( ', ', SSS_Consent::shown() ) : 'none' ) . '</strong>.</p></td></tr>';
		echo '<tr><th>Wording</th><td>';
		$labels = array( 'title' => 'Title', 'message' => 'Message (links allowed)', 'accept' => 'Accept button', 'reject' => 'Reject button', 'prefs' => 'Choose button', 'save' => 'Save button', 'settings' => 'Settings link' );
		foreach ( $labels as $k => $l ) {
			if ( 'message' === $k ) {
				printf( '<p><label>%s<br><textarea name="texts[message]" rows="3" class="large-text">%s</textarea></label></p>', esc_html( $l ), esc_textarea( $c['texts']['message'] ) );
			} else {
				printf( '<p><label>%s<br><input type="text" name="texts[%s]" value="%s" class="regular-text"></label></p>', esc_html( $l ), esc_attr( $k ), esc_attr( $c['texts'][ $k ] ) );
			}
		}
		echo '</td></tr><tr><th>Look</th><td>';
		echo '<label>Light / dark <select name="theme">';
		foreach ( array( 'auto' => 'Follow the site and device', 'light' => 'Always light', 'dark' => 'Always dark' ) as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $c['theme'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label> &nbsp; <label>Place <select name="position">';
		foreach ( array( 'corner' => 'Box in the corner', 'bar' => 'Bar along the bottom', 'center' => 'Box in the middle' ) as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $c['position'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label> &nbsp; <label>Button colour <input type="text" name="accent" value="' . esc_attr( $c['accent'] ) . '" placeholder="#1f6f50" style="width:100px"></label><br><br>';
		self::check( 'tint', $c['tint'], 'A small green dot on “Accept all” and a red one on “Reject all” (same size and strength; the buttons stay equal). Untick for plain buttons.' );
		self::check( 'footer_link', $c['footer_link'], '“Cookie settings” next to the privacy link in the footer (also: any element with <code>data-cookie-settings</code>, a link to <code>#cookie-settings</code>, or the <code>[sss_cookie_settings]</code> shortcode)' );
		self::check( 'floating', $c['floating'], 'Always show a small cookie button in the corner (it appears anyway when there’s no footer link)' );
		echo '</td></tr><tr><th>Rules</th><td>';
		printf( '<label>Remember choices for <input type="number" name="duration" min="30" max="395" value="%d" style="width:80px"> days</label><br>', (int) $c['duration'] );
		printf( '<label>Keep consent records for <input type="number" name="keep_days" min="30" max="3650" value="%d" style="width:80px"> days</label><br>', (int) $c['keep_days'] );
		self::check( 'log', $c['log'], 'Keep a consent log (random ID, choice, time, shortened IP address, country)' );
		self::check( 'gpc', $c['gpc'], 'Respect Global Privacy Control: visitors whose browser sends it get optional cookies off without a banner (recorded in the log)' );
		printf( '<label>Share choices across <input type="text" name="family" value="%s" placeholder="example.com" style="width:160px"></label>', esc_attr( $c['family'] ) );
		echo '<p class="description">Only for sites one organisation runs on the same domain: one choice then covers this domain and its subdomains, and signed-in people’s choice follows their account (when the sign-in plugin supports it). Leave empty for a site of its own. People are asked again only after 12 months, when a new kind of cookie or a new service in an accepted kind is added, or with “Ask everyone again”; policy wording changes don’t ask again.</p>';
		self::check( 'gcm', $c['gcm'], 'Send Google Consent Mode v2 signals' );
		echo '</td></tr></table></div>';
		echo '<div class="sss-box"><h2>Services</h2><p>Found on this site’s pages in the last 90 days are ticked as “found”. Untick “hold back” only for something you’re sure doesn’t need consent.</p><table class="widefat striped"><thead><tr><th>Service</th><th>Category</th><th>Found</th><th>Hold back</th></tr></thead><tbody>';
		foreach ( $svc as $k => $v ) {
			if ( 0 === strpos( $k, 'custom-' ) ) {
				continue;
			}
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td><input type="checkbox" name="hold[%s]" value="1"%s></td></tr>', esc_html( $v['label'] ), esc_html( ucfirst( $v['cat'] ) ), isset( $seen[ $k ] ) ? 'found ' . esc_html( human_time_diff( (int) $seen[ $k ] ) ) . ' ago' : '—', esc_attr( $k ), checked( ! in_array( $k, (array) $c['off_services'], true ), true, false ) );
		}
		echo '</tbody></table><h3>Your own patterns</h3><textarea name="custom_block" rows="3" class="large-text code" placeholder="analytics | plausible.io">' . esc_textarea( $c['custom_block'] ) . '</textarea><p class="description">One per line: <code>functional|analytics|marketing | text in the script or embed address</code>.</p>';
		echo '<h3>Scripts to load after consent</h3>';
		foreach ( SSS_Consent_Log::CATS as $cat ) {
			printf( '<p><label>%s<br><textarea name="scripts[%s]" rows="3" class="large-text code">%s</textarea></label></p>', esc_html( ucfirst( $cat ) ), esc_attr( $cat ), esc_textarea( $c['scripts'][ $cat ] ?? '' ) );
		}
		echo '</div>';
		submit_button( 'Save cookie settings' );
		echo '</form>';
		echo '<div class="sss-box"><h2>Ask everyone again</h2><p>Policy revision <strong>' . (int) $c['revision'] . '</strong>' . ( $c['revised_at'] ? ', since ' . esc_html( wp_date( get_option( 'date_format' ), (int) $c['revised_at'] ) ) . ( ! empty( $c['revised_why'] ) ? ' (' . esc_html( $c['revised_why'] ) . ')' : '' ) : '' ) . '. Raising it shows the banner again to everyone who already chose.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sss_reask' );
		echo '<input type="hidden" name="action" value="sss_reask"><button class="button" onclick="return confirm(\'Show the cookie banner again to every visitor?\')">Ask everyone again</button></form></div>';
		self::foot();
	}

	public static function reask() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'sss_reask' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		SSS_Policies::bump( 'asked again by ' . wp_get_current_user()->display_name );
		wp_safe_redirect( admin_url( 'admin.php?page=sss-cookies&sss_msg=reask' ) );
		exit;
	}

	/* ---------- Consent log ---------- */

	public static function page_log() {
		$g     = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$f     = SSS_Consent_Log::filters( $g );
		$page  = max( 1, (int) ( $g['paged'] ?? 1 ) );
		$n     = SSS_Consent_Log::counts( $f );
		$total = SSS_Consent_Log::total( $f );
		$rows  = SSS_Consent_Log::rows( $f, $page );
		self::head( 'Consent log', 'Every cookie choice made on this site. IP addresses are shortened before they are stored.' );
		$pct = static function ( $x ) use ( $n ) { return $n['total'] ? round( 100 * $x / $n['total'] ) . '%' : '–'; };
		echo '<div class="sss-cards">';
		printf( '<div class="sss-card"><small>Choices</small><b>%d</b></div>', (int) $n['total'] );
		printf( '<div class="sss-card"><small>Accepted</small><b>%d</b><small>%s</small></div>', (int) $n['accepted'], esc_html( $pct( $n['accepted'] ) ) );
		printf( '<div class="sss-card"><small>Partially</small><b>%d</b><small>%s</small></div>', (int) $n['partial'], esc_html( $pct( $n['partial'] ) ) );
		printf( '<div class="sss-card"><small>Declined</small><b>%d</b><small>%s</small></div>', (int) $n['declined'], esc_html( $pct( $n['declined'] ) ) );
		printf( '<div class="sss-card"><small>Said yes to</small><small style="display:block;margin-top:6px">Functional %s · Analytics %s · Marketing %s</small></div>', esc_html( $pct( $n['functional'] ) ), esc_html( $pct( $n['analytics'] ) ), esc_html( $pct( $n['marketing'] ) ) );
		echo '</div>';
		echo '<form method="get" class="sss-filters"><input type="hidden" name="page" value="sss-log">';
		echo '<label>Choice<select name="act"><option value="">All</option>';
		foreach ( array( 'accepted' => 'Accepted', 'partial' => 'Partially', 'declined' => 'Declined' ) as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $f['action'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label><label>Source<select name="src"><option value="">All</option>';
		foreach ( SSS_Consent_Log::sources() as $s ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $s ), selected( $f['source'], $s, false ), esc_html( $s ) );
		}
		printf( '</select></label><label>From<input type="date" name="from" value="%s"></label><label>To<input type="date" name="to" value="%s"></label>', esc_attr( $f['from'] ), esc_attr( $f['to'] ) );
		printf( '<label>Search<input type="search" name="q" value="%s" placeholder="Consent ID, country, page"></label>', esc_attr( $f['q'] ) );
		echo '<button class="button">Filter</button> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=sss-log' ) ) . '">Clear</a> ';
		$csv = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'sss_log_csv' ), array_filter( array( 'act' => $f['action'], 'src' => $f['source'], 'from' => $f['from'], 'to' => $f['to'], 'q' => $f['q'] ) ) ), admin_url( 'admin-post.php' ) ), 'sss_log_csv' );
		echo '<a class="button button-primary" href="' . esc_url( $csv ) . '">Export CSV</a></form>';
		echo '<table class="widefat striped"><thead><tr><th>When (site time)</th><th>Choice</th><th>Functional</th><th>Analytics</th><th>Marketing</th><th>Consent ID</th><th>IP (shortened)</th><th>Country</th><th>Source</th><th>Rev.</th><th>Page</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="11"><em>No choices match.</em></td></tr>';
		}
		$yn = static function ( $v ) { return $v ? '✓' : '–'; };
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td><span class="sss-pill %s">%s</span></td><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s%s</td><td>%d</td><td>%s</td></tr>',
				esc_html( get_date_from_gmt( $r['created'], 'Y-m-d H:i' ) ),
				esc_attr( $r['action'] ),
				esc_html( 'partial' === $r['action'] ? 'partially' : $r['action'] ),
				esc_html( $yn( $r['functional'] ) ),
				esc_html( $yn( $r['analytics'] ) ),
				esc_html( $yn( $r['marketing'] ) ),
				esc_html( substr( $r['consent_id'], 0, 13 ) ),
				esc_html( $r['ip_anon'] ),
				esc_html( $r['country'] ),
				esc_html( $r['source'] ),
				$r['gpc'] ? ' (GPC)' : '',
				(int) $r['revision'],
				esc_html( $r['page'] )
			);
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / 50 );
		if ( $pages > 1 ) {
			echo '<p>' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => $pages ) ) ) . '</p>';
		}
		$imp = get_option( 'sss_migrated', array() );
		if ( ! empty( $imp['surecookie']['n'] ) ) {
			echo '<p class="description">' . (int) $imp['surecookie']['n'] . ' earlier records were brought over from SureCookie (source “surecookie”, IPs shortened on import).</p>';
		}
		self::foot();
	}

	/* ---------- Policies ---------- */

	public static function page_policies() {
		$p    = SSS_Settings::get( 'policies' );
		$pid  = (int) get_option( 'wp_page_for_privacy_policy' );
		$cid  = (int) $p['cookie_page'];
		$page = static function ( $id, $what ) {
			if ( ! $id || ! get_post( $id ) || 'trash' === get_post_status( $id ) ) {
				return '<em>No ' . esc_html( $what ) . ' page yet.</em>';
			}
			$st = get_post_status( $id );
			return '<strong>' . esc_html( get_the_title( $id ) ) . '</strong> (' . esc_html( 'publish' === $st ? 'published' : $st ) . ', changed ' . esc_html( human_time_diff( (int) get_post_modified_time( 'U', true, $id ) ) ) . ' ago) '
				. '<a class="button" href="' . esc_url( get_edit_post_link( $id ) ) . '">Edit</a> <a class="button" href="' . esc_url( get_permalink( $id ) ) . '">View</a>';
		};
		self::head( 'Policies', 'Where this site’s privacy and cookie policies are. The cookie banner and WordPress’s privacy link use them.' );
		self::form_open( 'policies' );
		echo '<div class="sss-box"><table class="form-table sss-form"><tr><th>Policies</th><td>';
		printf( '<label><input type="radio" name="mode" value="own"%s> This site’s own pages</label><br>', checked( $p['mode'], 'own', false ) );
		printf( '<label><input type="radio" name="mode" value="external"%s> Another site’s policies (e.g. a company-wide policy)</label>', checked( $p['mode'], 'external', false ) );
		echo '</td></tr><tr><th>Own pages</th><td><p>Privacy policy: ' . $page( $pid, 'privacy policy' ) . ' <a href="' . esc_url( admin_url( 'options-privacy.php' ) ) . '">Choose another</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p>Cookie policy: ' . $page( $cid, 'cookie policy' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		wp_dropdown_pages( array( 'name' => 'cookie_page', 'selected' => $cid, 'show_option_none' => '— Cookie policy page —', 'option_none_value' => 0, 'post_status' => array( 'publish', 'draft', 'private' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="description">Tip: the <code>[sss_cookie_table]</code> shortcode lists the cookies Shield knows this site uses; <code>[sss_cookie_settings]</code> adds a “Cookie settings” button.</p></td></tr>';
		printf( '<tr><th>Another site</th><td><p><label>Privacy policy address<br><input type="url" name="privacy_url" value="%s" class="large-text" placeholder="https://example.com/privacy-policy/"></label></p>', esc_attr( $p['privacy_url'] ) );
		printf( '<p><label>Cookie policy address<br><input type="url" name="cookie_url" value="%s" class="large-text" placeholder="https://example.com/cookie-policy/"></label></p>', esc_attr( $p['cookie_url'] ) );
		self::check( 'redirect', $p['redirect'], 'Send this site’s /privacy/, /privacy-policy/, /cookies/ and /cookie-policy/ addresses there' );
		echo '</td></tr><tr><th>Way back</th><td>';
		self::check( 'back', $p['back'], 'Show a “back” button to visitors who came from another site' );
		printf( '<p><label>Button text <input type="text" name="back_label" value="%s" class="regular-text"></label></p>', esc_attr( $p['back_label'] ) );
		printf( '<p><label>Their site (host) <input type="text" name="back_host" value="%s" class="regular-text" placeholder="example.com"></label></p>', esc_attr( $p['back_host'] ) );
		printf( '<p><label>Link back to <input type="url" name="back_url" value="%s" class="regular-text"></label></p>', esc_attr( $p['back_url'] ) );
		printf( '<p><label>Also when links carry <code>?from=</code><input type="text" name="back_param" value="%s" style="width:120px"></label></p></td></tr></table></div>', esc_attr( $p['back_param'] ) );
		submit_button( 'Save policies' );
		echo '</form>';
		if ( ! $cid || ! get_post( $cid ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'sss_cookie_page' );
			echo '<input type="hidden" name="action" value="sss_cookie_page"><button class="button">Start a cookie policy page (draft)</button></form>';
		}
		self::foot();
	}

	/* ---------- Hardening ---------- */

	public static function page_hardening() {
		$h   = SSS_Settings::get( 'hardening' );
		$now = SSS_Hardening::xmlrpc_mode();
		self::head( 'Hardening', 'Small settings that make this site harder to attack.' );
		self::form_open( 'hardening' );
		echo '<div class="sss-box"><table class="form-table sss-form"><tr><th>User names</th><td>';
		self::check( 'users', $h['users'], 'Keep user names private: visitors can’t list users (REST API), look them up with <code>?author=</code>, or find them in the sitemap or embeds' );
		echo '<p class="description">Signed-in people who write posts, and admins, still see users (the block editor’s author list keeps working).</p></td></tr><tr><th>XML-RPC</th><td>';
		$opts = array(
			'auto'    => 'Automatic: limited when Jetpack is active, otherwise off',
			'off'     => 'Off (nothing uses it here)',
			'limited' => 'Limited: on, but without system.multicall and pingbacks (Jetpack keeps working)',
			'on'      => 'On (WordPress default)',
		);
		foreach ( $opts as $k => $label ) {
			printf( '<label><input type="radio" name="xmlrpc" value="%s"%s> %s</label><br>', esc_attr( $k ), checked( $h['xmlrpc'], $k, false ), esc_html( $label ) );
		}
		echo '<p class="description">Right now: <strong>' . esc_html( $now ) . '</strong>. XML-RPC is an old remote-publishing interface; Jetpack and some apps still use it.</p></td></tr></table></div>';
		submit_button( 'Save hardening' );
		echo '</form>';
		self::foot();
	}

	/* ---------- Speed ---------- */

	public static function page_speed() {
		$sp  = SSS_Settings::get( 'speed' );
		$cl  = get_option( SSS_Speed::CLEARED, array() );
		$img = SSS_Images::status();
		$bat = get_option( 'sss_images_batch', array() );
		$mb  = static function ( $b ) { return number_format_i18n( $b / 1048576, 1 ) . ' MB'; };
		self::head( 'Speed', 'Small things that make this site load faster. Each can be switched off on its own.' );
		$old = array_filter(
			array(
				'Clear Cache for Me'    => function_exists( 'ccfm_show_src_version' ),
			)
		);
		if ( $old ) {
			echo '<div class="notice notice-warning"><p>Still active here: <strong>' . esc_html( implode( ', ', array_keys( $old ) ) ) . '</strong>. Shield leaves that part to it until it is removed (Shield does the same job).</p></div>';
		}
		echo '<div class="sss-box"><h2>Clear caches</h2><p>Empties this site’s caches (object cache, Elementor CSS, any page cache plugin) and gives the theme’s CSS and JavaScript new addresses, so browsers and Cloudflare fetch them again. Also in the top bar: <strong>Clear caches</strong>.</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( SSS_Speed::clear_url( admin_url( 'admin.php?page=sss-speed' ) ) ) . '">Clear caches</a> ';
		if ( ! empty( $cl['t'] ) ) {
			echo '<span class="description">Last cleared ' . esc_html( human_time_diff( (int) $cl['t'] ) ) . ' ago' . ( ! empty( $cl['by'] ) ? ' by ' . esc_html( $cl['by'] ) : '' ) . ': ' . esc_html( implode( ', ', (array) ( $cl['what'] ?? array() ) ) ) . '.</span>';
		}
		echo '</p></div>';
		self::form_open( 'speed' );
		echo '<div class="sss-box"><table class="form-table sss-form"><tr><th>Theme files</th><td>';
		self::check( 'bust', $sp['bust'], 'Refresh the theme’s CSS and JavaScript in browsers as soon as a file changes (the file’s time goes into its address, <code>?ver=</code>)' );
		echo '<p class="description">No more clearing by hand after a theme edit. “Clear caches” moves every theme file on as well.</p></td></tr><tr><th>Emoji</th><td>';
		self::check( 'emoji', $sp['emoji'], 'Switch off WordPress’s emoji script and styles (browsers show emoji themselves)' );
		echo '</td></tr><tr><th>Trackers</th><td>';
		self::check( 'delay', $sp['delay'], 'Start HubSpot and Microsoft Clarity on the visitor’s first scroll, tap, mouse move or key press (or after 7 seconds), not during page load' );
		echo '<p class="description">' . ( SSS_Speed::has_delayed() ? 'HubSpot or Clarity is installed here.' : 'Neither HubSpot nor Clarity is installed here, so this has nothing to do.' ) . ' With the cookie banner on, they still wait for “Accept”. Visitors who leave within 7 seconds without touching the page are not recorded.</p></td></tr><tr><th>Images</th><td>';
		self::check( 'webp', $sp['webp'], 'Serve WebP copies of uploaded PNG and JPEG images (a copy is kept beside each original, only when it is at least 10% smaller; originals are never changed)' );
		printf(
			'<p class="description">%d images have a copy (%s as PNG/JPEG, %s as WebP), %d have none (small, already light, or not made yet).%s</p>',
			(int) $img['with'],
			esc_html( $mb( $img['before'] ) ),
			esc_html( $mb( $img['after'] ) ),
			(int) $img['without'],
			! empty( $bat['running'] ) ? ' <strong>Making copies in the background…</strong>' : ( ! empty( $bat['done'] ) ? ' Last run finished ' . esc_html( human_time_diff( (int) $bat['done'] ) ) . ' ago (' . (int) ( $bat['made'] ?? 0 ) . ' made).' : '' )
		);
		echo '</td></tr></table></div>';
		submit_button( 'Save speed settings' );
		echo '</form>';
		if ( $sp['webp'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'sss_images' );
			echo '<input type="hidden" name="action" value="sss_images"><button class="button">Make missing WebP copies now</button> <span class="description">Runs in the background in short batches.</span></form>';
		}
		self::foot();
	}

	public static function images() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'sss_images' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		SSS_Images::schedule_batch();
		wp_safe_redirect( admin_url( 'admin.php?page=sss-speed&sss_msg=images' ) );
		exit;
	}

	/* ---------- Turnstile ---------- */

	public static function page_turnstile() {
		$t   = SSS_Settings::get( 'turnstile' );
		$has = '' !== SSS_Turnstile::secret();
		$pr  = SSS_Turnstile::present();
		$tt  = SSS_Turnstile::totals();
		self::head( 'Turnstile', 'Cloudflare Turnstile checks that a person, not a bot, is sending a form. It adds to the antispam; it doesn’t replace it.' );
		if ( $t['enabled'] && ! SSS_Turnstile::on() ) {
			echo '<div class="notice notice-warning"><p>Switched on, but not working yet: it needs both the site key and the secret key.</p></div>';
		}
		self::form_open( 'turnstile' );
		echo '<div class="sss-box"><table class="form-table sss-form"><tr><th>Bot check</th><td>';
		self::check( 'enabled', $t['enabled'], 'Ask for Cloudflare Turnstile on the forms below' );
		echo '<p class="description">The Turnstile script only loads on pages that show one of these forms. It is a security service, so it needs no cookie consent; it is listed as strictly necessary in the cookie table.</p></td></tr>';
		echo '<tr><th><label for="sss-ts-key">Site key</label></th><td><input id="sss-ts-key" class="regular-text code" name="site_key" value="' . esc_attr( $t['site_key'] ) . '" autocomplete="off"></td></tr>';
		echo '<tr><th><label for="sss-ts-secret">Secret key</label></th><td><input id="sss-ts-secret" class="regular-text code" type="password" name="secret" value="" autocomplete="new-password" placeholder="' . esc_attr( $has ? 'Saved (leave empty to keep it)' : 'Not set' ) . '">';
		if ( $has ) {
			echo '<br>';
			self::check( 'secret_clear', 0, 'Remove the saved secret key' );
		}
		echo '<p class="description">Both keys come from Cloudflare (Turnstile → widget). The secret key is kept on this server and never shown again.</p></td></tr>';
		echo '<tr><th>Mode</th><td>';
		$modes = array(
			'managed'         => 'Managed: Cloudflare decides; most people just see a tick, a few get a checkbox (recommended)',
			'non-interactive' => 'Non-interactive: a small box that never asks anything',
			'invisible'       => 'Invisible: nothing shown unless something needs a look',
		);
		foreach ( $modes as $k => $label ) {
			printf( '<label><input type="radio" name="mode" value="%s"%s> %s</label><br>', esc_attr( $k ), checked( $t['mode'], $k, false ), esc_html( $label ) );
		}
		echo '<p class="description">Use the same mode as the widget on Cloudflare.</p></td></tr><tr><th>Forms</th><td>';
		$note = array(
			'register'        => $pr['register'] ? '' : 'sign-ups are closed here',
			'wc_login'        => $pr['wc'] ? '' : 'WooCommerce isn’t active here',
			'wc_register'     => $pr['wc'] ? '' : 'WooCommerce isn’t active here',
			'wc_lostpassword' => $pr['wc'] ? '' : 'WooCommerce isn’t active here',
			'wc_checkout'     => $pr['wc'] ? 'off by default: never stand between someone and paying' : 'WooCommerce isn’t active here',
			'contact'         => ( $pr['cf7'] || $pr['wpforms'] || $pr['elementor'] ) ? '' : 'none of these is active here',
		);
		foreach ( SSS_Turnstile::forms() as $k => $label ) {
			self::check( 'forms[' . $k . ']', ! empty( $t['forms'][ $k ] ), esc_html( $label ) . ( ! empty( $note[ $k ] ) ? ' <span class="description">(' . esc_html( $note[ $k ] ) . ')</span>' : '' ) );
		}
		echo '<p class="description">If Cloudflare can’t be reached, sign-in, comments, contact forms and checkout carry on (and it is logged below), so nobody is locked out; sign-up and lost password wait until it can. Never asked: the REST API, XML-RPC, app passwords, WP-CLI and scheduled jobs.</p></td></tr>';
		echo '<tr><th><label for="sss-ts-allow">Always allow</label></th><td><textarea id="sss-ts-allow" name="allow" rows="3" class="large-text code" placeholder="203.0.113.7&#10;2001:db8::/48">' . esc_textarea( $t['allow'] ) . '</textarea><p class="description">Optional: addresses or ranges that skip the check (one per line).</p></td></tr>';
		echo '</table></div>';
		submit_button( 'Save Turnstile settings' );
		echo '</form>';
		printf( '<div class="sss-box"><h2>Last 30 days</h2><p>%d passed · %d refused · %d let through because Cloudflare couldn’t be reached</p>', (int) $tt['passed'], (int) $tt['refused'], (int) $tt['open'] );
		$rows = array_slice( SSS_Turnstile::recent(), 0, 25 );
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th>When</th><th>Form</th><th>Result</th><th>Why</th><th>IP (shortened)</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				printf( '<tr><td>%s ago</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( human_time_diff( (int) $r['t'] ) ), esc_html( $r['form'] ), $r['ok'] ? 'let through' : 'refused', esc_html( $r['why'] . ( $r['codes'] ? ' (' . implode( ', ', $r['codes'] ) . ')' : '' ) ), esc_html( $r['ip'] ) );
			}
			echo '</tbody></table>';
		} else {
			echo '<p><em>Nothing refused yet.</em></p>';
		}
		echo '</div>';
		self::foot();
	}

	/* ---------- saving ---------- */

	public static function save() {
		$part = sanitize_key( wp_unslash( $_POST['part'] ?? '' ) );
		if ( ! current_user_can( self::CAP ) || ! in_array( $part, array( 'spam', 'consent', 'policies', 'hardening', 'speed', 'turnstile' ), true ) || ! check_admin_referer( 'sss_save_' . $part ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		$in  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security
		$cur = SSS_Settings::get( $part );
		$b   = static function ( $k ) use ( $in ) { return empty( $in[ $k ] ) ? 0 : 1; };
		$url = 'sss-antispam';
		if ( 'spam' === $part ) {
			$cur = array_merge( $cur, array( 'comments' => $b( 'comments' ), 'signups' => $b( 'signups' ), 'forms' => $b( 'forms' ), 'share' => $b( 'share' ), 'extra' => sanitize_textarea_field( (string) ( $in['extra'] ?? '' ) ) ) );
		} elseif ( 'consent' === $part ) {
			$url  = 'sss-cookies';
			$show = array();
			$lab  = array();
			foreach ( SSS_Consent_Log::CATS as $cat ) {
				$show[ $cat ] = empty( $in['show'][ $cat ] ) ? 0 : 1;
				$lab[ $cat ]  = array( sanitize_text_field( (string) ( $in['labels'][ $cat ][0] ?? '' ) ), sanitize_text_field( (string) ( $in['labels'][ $cat ][1] ?? '' ) ) );
			}
			$texts = array();
			foreach ( $cur['texts'] as $k => $v ) {
				$texts[ $k ] = 'message' === $k ? wp_kses( (string) ( $in['texts'][ $k ] ?? $v ), array( 'a' => array( 'href' => true ), 'strong' => array(), 'em' => array() ) ) : sanitize_text_field( (string) ( $in['texts'][ $k ] ?? $v ) );
			}
			$off = array();
			foreach ( array_keys( SSS_Consent::services() ) as $k ) {
				if ( 0 !== strpos( $k, 'custom-' ) && empty( $in['hold'][ $k ] ) ) {
					$off[] = $k;
				}
			}
			$scripts = array();
			foreach ( SSS_Consent_Log::CATS as $cat ) {
				$scripts[ $cat ] = current_user_can( 'unfiltered_html' ) ? (string) ( $in['scripts'][ $cat ] ?? '' ) : ( $cur['scripts'][ $cat ] ?? '' );
			}
			$cur = array_merge(
				$cur,
				array(
					'enabled'      => $b( 'enabled' ),
					'mode'         => 'embeds' === ( $in['mode'] ?? '' ) ? 'embeds' : 'banner',
					'show'         => $show,
					'labels'       => $lab,
					'texts'        => $texts,
					'theme'        => in_array( $in['theme'] ?? '', array( 'light', 'dark' ), true ) ? $in['theme'] : 'auto',
					'position'     => in_array( $in['position'] ?? '', array( 'bar', 'center' ), true ) ? $in['position'] : 'corner',
					'accent'       => preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) ( $in['accent'] ?? '' ) ) ? $in['accent'] : '',
					'footer_link'  => $b( 'footer_link' ),
					'floating'     => $b( 'floating' ),
					'duration'     => max( 30, min( 395, (int) ( $in['duration'] ?? 365 ) ) ),
					'keep_days'    => max( 30, min( 3650, (int) ( $in['keep_days'] ?? 730 ) ) ),
					'log'          => $b( 'log' ),
					'tint'         => $b( 'tint' ),
					'family'       => preg_replace( '/[^a-z0-9.-]/', '', strtolower( trim( (string) ( $in['family'] ?? '' ), ". \t" ) ) ),
					'gpc'          => $b( 'gpc' ),
					'gcm'          => $b( 'gcm' ),
					'off_services' => $off,
					'custom_block' => sanitize_textarea_field( (string) ( $in['custom_block'] ?? '' ) ),
					'scripts'      => $scripts,
				)
			);
		} elseif ( 'speed' === $part ) {
			$url = 'sss-speed';
			$was = ! empty( $cur['webp'] );
			$cur = array_merge( $cur, array( 'bust' => $b( 'bust' ), 'emoji' => $b( 'emoji' ), 'delay' => $b( 'delay' ), 'webp' => $b( 'webp' ) ) );
			if ( $cur['webp'] && ! $was ) {
				SSS_Settings::set( $part, $cur );
				SSS_Images::schedule_batch(); // Switched on: make the missing copies in the background.
			}
		} elseif ( 'turnstile' === $part ) {
			$url   = 'sss-turnstile';
			$forms = array();
			foreach ( array_keys( SSS_Turnstile::forms() ) as $k ) {
				$forms[ $k ] = empty( $in['forms'][ $k ] ) ? 0 : 1;
			}
			$cur = array_merge(
				$cur,
				array(
					'enabled'  => $b( 'enabled' ),
					'site_key' => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $in['site_key'] ?? '' ) ),
					'mode'     => in_array( $in['mode'] ?? '', array( 'non-interactive', 'invisible' ), true ) ? $in['mode'] : 'managed',
					'forms'    => $forms,
					'allow'    => sanitize_textarea_field( (string) ( $in['allow'] ?? '' ) ),
				)
			);
			$secret = trim( (string) ( $in['secret'] ?? '' ) );
			if ( '' !== $secret ) {
				SSS_Turnstile::set_secret( preg_replace( '/[^A-Za-z0-9_.-]/', '', $secret ) );
			} elseif ( ! empty( $in['secret_clear'] ) ) {
				SSS_Turnstile::set_secret( '' );
			}
		} elseif ( 'hardening' === $part ) {
			$url = 'sss-hardening';
			$x   = (string) ( $in['xmlrpc'] ?? 'auto' );
			$cur = array_merge( $cur, array( 'users' => $b( 'users' ), 'xmlrpc' => in_array( $x, array( 'off', 'limited', 'on' ), true ) ? $x : 'auto' ) );
		} else {
			$url = 'sss-policies';
			$cur = array_merge(
				$cur,
				array(
					'mode'        => 'external' === ( $in['mode'] ?? '' ) ? 'external' : 'own',
					'cookie_page' => (int) ( $in['cookie_page'] ?? 0 ),
					'privacy_url' => esc_url_raw( (string) ( $in['privacy_url'] ?? '' ) ),
					'cookie_url'  => esc_url_raw( (string) ( $in['cookie_url'] ?? '' ) ),
					'redirect'    => $b( 'redirect' ),
					'back'        => $b( 'back' ),
					'back_label'  => sanitize_text_field( (string) ( $in['back_label'] ?? '' ) ),
					'back_host'   => preg_replace( '/[^a-z0-9.-]/', '', strtolower( (string) ( $in['back_host'] ?? '' ) ) ),
					'back_url'    => esc_url_raw( (string) ( $in['back_url'] ?? '' ) ),
					'back_param'  => sanitize_key( (string) ( $in['back_param'] ?? '' ) ),
				)
			);
		}
		SSS_Settings::set( $part, $cur );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $url . '&sss_msg=saved' ) );
		exit;
	}
}
