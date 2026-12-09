<?php
/**
 * Policies: where this site's privacy and cookie policies live.
 *
 * - "own": the site's own pages (WordPress's privacy page + a cookie policy page). Editing either one
 *   can ask every visitor for their cookie choices again (new policy revision).
 * - "external": the policies of another site (e.g. one company-wide policy). /privacy/,
 *   /privacy-policy/, /cookie-policy/ ... redirect there and WordPress's privacy link points there.
 * - Optional "Back to ..." button for visitors who came from a given site (link with ?from=<param>,
 *   or that site as referrer), kept for the visit.
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package RetesseoShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Policies {

	public static function init() {
		$p = SSS_Settings::get( 'policies' );
		if ( 'external' === $p['mode'] && $p['privacy_url'] ) {
			add_filter( 'privacy_policy_url', array( __CLASS__, 'privacy_url' ) );
			if ( $p['redirect'] ) {
				add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 1 );
			}
		}
		if ( $p['back'] && $p['back_url'] ) {
			add_action( 'wp_footer', array( __CLASS__, 'back_button' ), 60 );
		}
		add_action( 'post_updated', array( __CLASS__, 'policy_changed' ), 10, 3 );
		add_action( 'admin_post_sss_cookie_page', array( __CLASS__, 'make_cookie_page' ) );
	}

	/** ['privacy' => url, 'cookie' => url] ('' when there is none). */
	public static function urls() {
		$p = SSS_Settings::get( 'policies' );
		if ( 'external' === $p['mode'] ) {
			return array( 'privacy' => esc_url_raw( $p['privacy_url'] ), 'cookie' => esc_url_raw( $p['cookie_url'] ? $p['cookie_url'] : $p['privacy_url'] ) );
		}
		$priv = get_privacy_policy_url();
		$cid  = (int) $p['cookie_page'];
		$cook = $cid && 'publish' === get_post_status( $cid ) ? get_permalink( $cid ) : $priv;
		return array( 'privacy' => (string) $priv, 'cookie' => (string) $cook );
	}

	public static function privacy_url() {
		return esc_url_raw( SSS_Settings::get( 'policies' )['privacy_url'] );
	}

	public static function redirect() {
		$p    = SSS_Settings::get( 'policies' );
		$path = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		$to = '';
		if ( in_array( $path, array( 'privacy', 'privacy-policy', 'privacy-and-policy' ), true ) ) {
			$to = $p['privacy_url'];
		} elseif ( in_array( $path, array( 'cookies', 'cookie-policy' ), true ) ) {
			$to = $p['cookie_url'] ? $p['cookie_url'] : $p['privacy_url'];
		}
		if ( $to ) {
			wp_redirect( esc_url_raw( $to ), 301, 'Retesseo Shield' ); // phpcs:ignore WordPress.Security.SafeRedirect -- set by the site's admin.
			exit;
		}
	}

	/** A published policy page's text changed: ask everyone for their cookie choices again. */
	public static function policy_changed( $id, $after, $before ) {
		$p = SSS_Settings::get( 'policies' );
		$c = SSS_Settings::get( 'consent' );
		if ( 'own' !== $p['mode'] || ! $c['enabled'] || ! $c['reconsent'] || 'publish' !== $after->post_status ) {
			return;
		}
		$ids = array_filter( array( (int) get_option( 'wp_page_for_privacy_policy' ), (int) $p['cookie_page'] ) );
		if ( ! in_array( (int) $id, $ids, true ) || trim( $after->post_content ) === trim( $before->post_content ) ) {
			return;
		}
		self::bump( 'policy page “' . $after->post_title . '” changed' );
	}

	public static function bump( $why ) {
		$c = SSS_Settings::get( 'consent' );
		SSS_Settings::patch( 'consent', array( 'revision' => (int) $c['revision'] + 1, 'revised_at' => time(), 'revised_why' => $why, 'ask_after' => time() ) );
	}

	public static function make_cookie_page() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'sss_cookie_page' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		$content = "<!-- wp:paragraph -->\n<p>This page explains the cookies and similar browser storage this website uses. Our <a href=\"" . esc_url( get_privacy_policy_url() ) . "\">privacy policy</a> explains how we use personal information.</p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:shortcode -->\n[sss_cookie_table]\n<!-- /wp:shortcode -->\n\n"
			. ( SSS_Turnstile::on() ? "<!-- wp:paragraph -->\n<p>Forms such as sign-in, sign-up and contact forms use Cloudflare Turnstile (security, bot check). It is strictly necessary to keep the site safe, so it doesn’t ask for consent; it sets no tracking cookies on this site.</p>\n<!-- /wp:paragraph -->\n\n" : '' )
			. "<!-- wp:heading -->\n<h2>Changing your mind</h2>\n<!-- /wp:heading -->\n\n"
			. "<!-- wp:paragraph -->\n<p>You can change your choices at any time:</p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:shortcode -->\n[sss_cookie_settings]\n<!-- /wp:shortcode -->\n\n"
			. "<!-- wp:paragraph -->\n<p>When you make a choice we keep a record of it (a random ID, the choice, the date, and your IP address with its last part removed) as proof of consent.</p>\n<!-- /wp:paragraph -->";
		$id      = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Cookie policy', 'post_name' => 'cookie-policy', 'post_content' => $content ) );
		if ( $id && ! is_wp_error( $id ) ) {
			SSS_Settings::patch( 'policies', array( 'cookie_page' => (int) $id ) );
			wp_safe_redirect( get_edit_post_link( $id, 'raw' ) );
			exit;
		}
		wp_die( 'Could not create the page.' );
	}

	/** "Back to ..." for visitors who came from the linked site (kept for the visit in sessionStorage). */
	public static function back_button() {
		if ( is_admin() ) {
			return;
		}
		$p    = SSS_Settings::get( 'policies' );
		$host = strtolower( preg_replace( '/[^a-z0-9.-]/i', '', (string) $p['back_host'] ) );
		$url  = esc_url( $p['back_url'] );
		if ( ! $host || ! $url ) {
			return;
		}
		?>
		<a id="sss-back" href="<?php echo esc_url( $url ); ?>" hidden>&larr; <?php echo esc_html( '' !== trim( (string) $p['back_label'] ) ? $p['back_label'] : __( 'Back', 'retesseo-shield' ) ); ?></a>
		<style>
			#sss-back{position:fixed;left:16px;bottom:16px;z-index:99990;display:inline-flex;align-items:center;gap:.4em;min-height:44px;padding:0 16px;border-radius:999px;background:#1d2420;color:#fff;border:1px solid rgb(255 255 255 / .35);font:600 14px/1 system-ui,-apple-system,"Segoe UI",sans-serif;text-decoration:none;box-shadow:0 10px 28px rgb(0 0 0 / .25)}
			#sss-back:hover,#sss-back:focus-visible{background:#000;outline:2px solid currentColor;outline-offset:2px}
			#sss-back[hidden]{display:none}
			@media (max-width:700px){#sss-back{position:static;display:flex;justify-content:center;width:100%;min-height:36px;border-radius:0;border:0;border-bottom:1px solid rgb(255 255 255 / .35);box-shadow:none;font-size:13px}#sss-back[hidden]{display:none}}
		</style>
		<script data-sss-skip>
		(function () {
			var K = 'sss-back', HOST = <?php echo wp_json_encode( $host ); ?>, PARAM = <?php echo wp_json_encode( (string) $p['back_param'] ); ?>, DEF = <?php echo wp_json_encode( $p['back_url'] ); ?>;
			var back = document.getElementById('sss-back'), url = null;
			try {
				var q = new URLSearchParams(location.search), ref = document.referrer ? new URL(document.referrer) : null;
				var fromRef = ref && ref.hostname === HOST && ref.pathname.indexOf('/wp-') !== 0;
				if ((PARAM && q.get('from') === PARAM) || fromRef) {
					url = fromRef ? ref.href.split('#')[0] + (DEF.indexOf('#') > -1 ? DEF.slice(DEF.indexOf('#')) : '') : DEF;
					sessionStorage.setItem(K, url);
				} else {
					url = sessionStorage.getItem(K);
				}
				if (PARAM && q.get('from') === PARAM) { q.delete('from'); var s = q.toString(); history.replaceState(null, '', location.pathname + (s ? '?' + s : '') + location.hash); }
			} catch (e) {}
			if (url && url.indexOf('https://' + HOST + '/') === 0) { back.href = url; back.hidden = false; if (window.matchMedia('(max-width:700px)').matches) { document.body.insertBefore(back, document.body.firstChild); } }
		})();
		</script>
		<?php
	}
}
