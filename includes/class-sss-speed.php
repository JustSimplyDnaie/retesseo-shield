<?php
/**
 * Speed: theme files refreshed by file time, "Clear caches" (button + admin bar), the emoji script
 * switched off, and HubSpot + Microsoft Clarity started after the first interaction (or 7 s).
 *
 * - The theme's CSS/JS addresses carry the file's time (?ver=), so a changed file reaches browsers and
 *   CDNs without bumping anything by hand. "Clear caches" also moves that stamp on, empties the object
 *   cache, Elementor's CSS and any page cache plugin it knows. Steps aside while Clear Cache for Me is active.
 * - With Shield's consent banner the delayed HubSpot/Clarity loader still waits for "Accept".
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package SimplyServicesShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Speed {

	const STAMP   = 'sss_cache_stamp';   // Time of the last "Clear caches" (moves theme file versions on).
	const CLEARED = 'sss_cache_cleared'; // Last clear: t, by, what.

	/** @var array|null url (no scheme) => folder */
	private static $roots = null;

	public static function init() {
		$s = SSS_Settings::get( 'speed' );
		if ( ! empty( $s['emoji'] ) ) {
			add_action( 'init', array( __CLASS__, 'no_emoji' ) );
		}
		if ( ! empty( $s['delay'] ) ) {
			add_filter( 'script_loader_tag', array( __CLASS__, 'hold_hubspot' ), 20, 2 );
			add_action( 'wp_head', array( __CLASS__, 'hold_clarity' ), 0 );
			add_action( 'wp_footer', array( __CLASS__, 'loader' ), 100 );
		}
		// Clear Cache for Me still active: it sets the theme's ?ver= itself.
		if ( ! empty( $s['bust'] ) && ! function_exists( 'ccfm_show_src_version' ) ) {
			add_filter( 'style_loader_src', array( __CLASS__, 'bust' ), 20 );
			add_filter( 'script_loader_src', array( __CLASS__, 'bust' ), 20 );
		}
		add_action( 'admin_post_sss_clear_caches', array( __CLASS__, 'clear_request' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 95 );
		add_action( 'admin_notices', array( __CLASS__, 'cleared_notice' ) );
	}

	/** Public pages only: never wp-admin, AJAX, feeds or the REST API. */
	private static function front() {
		return ! is_admin() && ! wp_doing_ajax() && ! is_feed() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/* ---------- theme files by file time ---------- */

	private static function roots() {
		if ( null === self::$roots ) {
			self::$roots = array();
			foreach ( array( get_stylesheet_directory_uri() => get_stylesheet_directory(), get_template_directory_uri() => get_template_directory() ) as $u => $d ) {
				self::$roots[ preg_replace( '#^https?:#i', '', untrailingslashit( $u ) ) ] = untrailingslashit( $d );
			}
		}
		return self::$roots;
	}

	/** ?ver= of a theme CSS/JS file = the newer of its file time and the last "Clear caches". */
	public static function bust( $src ) {
		if ( ! is_string( $src ) || '' === $src || false === stripos( $src, '/themes/' ) ) {
			return $src;
		}
		$plain = preg_replace( '#^https?:#i', '', strtok( $src, '?#' ) );
		foreach ( self::roots() as $u => $dir ) {
			if ( 0 !== stripos( $plain, $u . '/' ) ) {
				continue;
			}
			$rel = rawurldecode( substr( $plain, strlen( $u ) ) );
			if ( false !== strpos( $rel, '..' ) || false !== strpos( $rel, "\0" ) ) {
				return $src;
			}
			$t = @filemtime( $dir . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $t ) {
				return $src;
			}
			return add_query_arg( 'ver', max( (int) $t, (int) get_option( self::STAMP, 0 ) ), $src );
		}
		return $src;
	}

	/* ---------- clear caches ---------- */

	/**
	 * Clear every cache this site has. Returns what was cleared.
	 *
	 * @param string $by Who asked (shown on the Speed screen).
	 */
	public static function clear( $by = '' ) {
		$done = array( 'theme file versions' );
		update_option( self::STAMP, time(), true );
		wp_cache_flush();
		$done[] = wp_using_ext_object_cache() ? 'object cache' : 'WordPress memory cache';
		if ( function_exists( 'delete_expired_transients' ) ) {
			delete_expired_transients( true );
			$done[] = 'expired transients';
		}
		if ( did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' ) ) {
			$e = \Elementor\Plugin::instance();
			if ( ! empty( $e->files_manager ) && method_exists( $e->files_manager, 'clear_cache' ) ) {
				$e->files_manager->clear_cache();
				$done[] = 'Elementor CSS';
			}
		}
		// Page cache plugins, if any are installed.
		$calls = array(
			'W3 Total Cache'  => function_exists( 'w3tc_flush_all' ) ? 'w3tc_flush_all' : null,
			'WP Super Cache'  => function_exists( 'wp_cache_clear_cache' ) ? 'wp_cache_clear_cache' : null,
			'WP Rocket'       => function_exists( 'rocket_clean_domain' ) ? 'rocket_clean_domain' : null,
			'SiteGround'      => function_exists( 'sg_cachepress_purge_cache' ) ? 'sg_cachepress_purge_cache' : null,
			'Autoptimize'     => class_exists( 'autoptimizeCache' ) ? array( 'autoptimizeCache', 'clearall' ) : null,
			'Cache Enabler'   => ( class_exists( 'Cache_Enabler' ) && method_exists( 'Cache_Enabler', 'clear_complete_cache' ) ) ? array( 'Cache_Enabler', 'clear_complete_cache' ) : null,
			'WP Fastest Cache' => ( isset( $GLOBALS['wp_fastest_cache'] ) && is_object( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) ? array( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) : null,
		);
		foreach ( $calls as $name => $fn ) {
			if ( $fn && is_callable( $fn ) ) {
				try {
					call_user_func( $fn );
					$done[] = $name;
				} catch ( \Throwable $x ) {
					unset( $x );
				}
			}
		}
		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' );
			$done[] = 'LiteSpeed';
		}
		if ( class_exists( '\Cloudflare\APO\WordPress\Hooks' ) && method_exists( '\Cloudflare\APO\WordPress\Hooks', 'purgeCacheEverything' ) ) {
			try {
				( new \Cloudflare\APO\WordPress\Hooks() )->purgeCacheEverything();
				$done[] = 'Cloudflare';
			} catch ( \Throwable $x ) {
				unset( $x );
			}
		}
		/** Other code can clear its own caches here. */
		do_action( 'sss_clear_caches', $by );
		update_option( self::CLEARED, array( 't' => time(), 'by' => (string) $by, 'what' => $done ), false );
		return $done;
	}

	public static function clear_url( $back = '' ) {
		$args = array( 'action' => 'sss_clear_caches' );
		if ( $back ) {
			$args['back'] = rawurlencode( $back );
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'sss_clear_caches' );
	}

	public static function clear_request() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'sss_clear_caches' ) ) {
			wp_die( 'Sorry, you are not allowed to do that.', 403 );
		}
		$u = wp_get_current_user();
		self::clear( $u->display_name );
		set_transient( 'sss_cleared_' . $u->ID, 1, 120 );
		$back = isset( $_GET['back'] ) ? esc_url_raw( wp_unslash( $_GET['back'] ) ) : ''; // phpcs:ignore WordPress.Security
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=sss-speed' ) );
		exit;
	}

	public static function admin_bar( $bar ) {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$scheme = is_ssl() ? 'https://' : 'http://';
		$here   = $scheme . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security
		$just   = get_transient( 'sss_cleared_' . get_current_user_id() );
		$bar->add_node(
			array(
				'id'    => 'sss-clear-caches',
				'title' => $just ? 'Caches cleared ✓' : 'Clear caches',
				'href'  => self::clear_url( $here ),
				'meta'  => array( 'title' => 'SimplyServices Shield: clear this site’s caches and refresh the theme’s CSS and JavaScript in browsers' ),
			)
		);
	}

	public static function cleared_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_transient( 'sss_cleared_' . get_current_user_id() ) ) {
			return;
		}
		delete_transient( 'sss_cleared_' . get_current_user_id() );
		$c = get_option( self::CLEARED, array() );
		echo '<div class="notice notice-success is-dismissible"><p>Caches cleared: ' . esc_html( implode( ', ', (array) ( $c['what'] ?? array() ) ) ) . '.</p></div>';
	}

	/* ---------- emoji ---------- */

	/** WordPress's emoji detection script and styles (browsers show emoji themselves). */
	public static function no_emoji() {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		add_filter( 'emoji_svg_url', '__return_false' );
	}

	/* ---------- HubSpot + Clarity after the first interaction ---------- */

	/** HubSpot (leadin): its loader <script src> becomes an inert placeholder; its inline settings stay. */
	public static function hold_hubspot( $tag, $handle ) {
		if ( 'leadin-script-loader-js' !== $handle || ! self::front() ) {
			return $tag;
		}
		return preg_replace(
			'#<script\b[^>]*\bsrc=(["\'])([^"\']+)\1[^>]*>\s*</script>#i',
			'<script type="text/plain" data-sss-delay-src="$2" id="leadin-script-loader-js-js"></script>',
			$tag,
			1
		);
	}

	/** Microsoft Clarity: the plugin's immediate tag is replaced by the same snippet, run by the loader. */
	public static function hold_clarity() {
		if ( self::front() && function_exists( 'clarity_add_script_to_header' ) ) {
			remove_action( 'wp_head', 'clarity_add_script_to_header' );
		}
	}

	public static function has_delayed() {
		return function_exists( 'clarity_add_script_to_header' ) || defined( 'LEADIN_PLUGIN_VERSION' ) || class_exists( '\Leadin\Leadin', false );
	}

	/** On the first scroll/tap/mouse/key, or after 7 s, start HubSpot and Clarity as their plugins would. */
	public static function loader() {
		if ( ! self::front() ) {
			return;
		}
		// With Shield's consent banner the loader is held as analytics and only runs after "Accept".
		$sss     = SSS_Consent::on() && SSS_Consent::applies();
		$clarity = function_exists( 'clarity_add_script_to_header' ) ? trim( (string) get_option( 'clarity_project_id', '' ) ) : '';
		?>
<script id="sss-delay-loader"<?php echo $sss ? ' type="text/plain" data-sss="analytics" data-sss-service="clarity"' : ''; ?>>
(function () {
	var done = false, events = ['scroll', 'pointerdown', 'keydown', 'touchstart', 'mousemove', 'wheel'];
	var clarityId = <?php echo wp_json_encode( $clarity ); ?>;
	function go() {
		if (done) { return; }
		done = true;
		for (var i = 0; i < events.length; i++) { window.removeEventListener(events[i], go, { passive: true }); }
		var held = document.querySelectorAll('script[data-sss-delay-src]');
		for (var j = 0; j < held.length; j++) {
			var s = document.createElement('script');
			s.src = held[j].getAttribute('data-sss-delay-src');
			s.async = true;
			if (held[j].id) { s.id = held[j].id; }
			held[j].parentNode.replaceChild(s, held[j]);
		}
		if (clarityId) {
			(function (c, l, a, r, i, t, y) {
				c[a] = c[a] || function () { (c[a].q = c[a].q || []).push(arguments); };
				t = l.createElement(r); t.async = 1; t.src = "https://www.clarity.ms/tag/" + i + "?ref=wordpress";
				y = l.getElementsByTagName(r)[0]; y.parentNode.insertBefore(t, y);
			})(window, document, "clarity", "script", clarityId);
		}
	}
	for (var k = 0; k < events.length; k++) { window.addEventListener(events[k], go, { passive: true }); }
	setTimeout(go, 7000);
})();
</script>
		<?php
	}
}
