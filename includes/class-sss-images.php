<?php
/**
 * WebP copies: a WebP file beside every PNG/JPEG in uploads, and page images pointed at it.
 *
 * - A copy is saved as <file>.<ext>.webp (photo.png -> photo.png.webp), only when it is at least 10% smaller
 *   (otherwise a <file>.<ext>.webp-no marker remembers that).
 * - Page views: <img>/<source> tags, inline styles and <style> blocks that use an uploads image get the copy.
 *   Links, Open Graph tags and structured data keep the original file. Originals are never changed.
 * - New uploads get their copies a minute later (WP-Cron). Existing images: the Speed screen's "Make copies"
 *   (background batches) or `wp shield images build`.
 * - An original replaced in place is shown until its copy has been remade (about a minute).
 * - Skipped: wp-admin, REST, AJAX, feeds, the Customizer and page-builder previews. Off for one view:
 *   ?sss-webp=off. Off for good: the Speed screen, or define('SSS_WEBP_OFF', true).
 *
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package SimplyServicesShield
 */

defined( 'ABSPATH' ) || exit;

final class SSS_Images {

	const QUALITY    = 82;
	const MIN_BYTES  = 8192;  // Smaller files are not worth a copy.
	const MIN_SAVING = 0.10;  // Keep a copy only if it is 10% smaller or better.
	const CRON_HOOK  = 'sss_images_attachment';
	const FILE_HOOK  = 'sss_images_file';
	const BATCH_HOOK = 'sss_images_batch';
	const STATUS     = 'sss_images_status';

	/** @var array<string,bool> */
	private static $exists   = array();
	private static $base_url = '';
	private static $base_dir = '';

	public static function init() {
		add_action( self::BATCH_HOOK, array( __CLASS__, 'batch' ) );
		if ( empty( SSS_Settings::get( 'speed' )['webp'] ) ) {
			return; // Off, or the old must-use plugin is still there and does it.
		}
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 0 );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'queue' ), 20, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'forget_attachment' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'build_attachment' ) );
		add_action( self::FILE_HOOK, array( __CLASS__, 'build_file' ) );
	}

	/* ---------- page output ---------- */

	public static function start() {
		if ( defined( 'SSS_WEBP_OFF' ) && SSS_WEBP_OFF ) {
			return;
		}
		if ( is_admin() || is_feed() || is_robots() || is_trackback() || is_customize_preview() || wp_doing_ajax() ) {
			return;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			return;
		}
		// Page builders and previews work on the original files.
		foreach ( array( 'sss-webp', 'elementor-preview', 'elementor_library', 'et_fb', 'fl_builder', 'preview', 'customize_changeset_uuid' ) as $q ) {
			if ( isset( $_GET[ $q ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				return;
			}
		}
		$up = wp_get_upload_dir();
		if ( ! empty( $up['error'] ) || empty( $up['baseurl'] ) ) {
			return;
		}
		self::$base_url = set_url_scheme( $up['baseurl'] );
		self::$base_dir = $up['basedir'];
		ob_start( array( __CLASS__, 'rewrite' ) );
	}

	public static function rewrite( $html ) {
		if ( ! is_string( $html ) || strlen( $html ) < 200 || false === stripos( $html, '<html' ) ) {
			return $html;
		}
		foreach ( headers_list() as $h ) {
			if ( 0 === stripos( $h, 'content-type:' ) && false === stripos( $h, 'text/html' ) ) {
				return $html;
			}
		}
		// The uploads address with or without the scheme, and as a root-relative path.
		$no_scheme = preg_replace( '#^https?:#i', '', self::$base_url );
		$path_only = (string) wp_parse_url( self::$base_url, PHP_URL_PATH );
		$alts      = array( preg_quote( 'https:' . $no_scheme, '#' ), preg_quote( 'http:' . $no_scheme, '#' ), preg_quote( $no_scheme, '#' ) );
		if ( '' !== $path_only ) {
			$alts[] = '(?<![\w.:/-])' . preg_quote( $path_only, '#' );
		}
		$url_re = '#(?:' . implode( '|', $alts ) . ')(/[^\s"\'()<>,?\#]+?\.(?:png|jpe?g))(?=[\s"\'),?\#]|$)#i';

		$swap = static function ( $chunk ) use ( $url_re ) {
			return preg_replace_callback(
				$url_re,
				static function ( $m ) {
					return SSS_Images::has_copy( $m[1] ) ? $m[0] . '.webp' : $m[0];
				},
				$chunk
			);
		};

		$out = preg_replace_callback(
			'#<(?:img|source)\b[^>]*>|<style\b[^>]*>.*?</style>|\sstyle=(?:"[^"]*"|\'[^\']*\')#is',
			static function ( $m ) use ( $swap ) {
				return ( false === stripos( $m[0], '.png' ) && false === stripos( $m[0], '.jp' ) ) ? $m[0] : $swap( $m[0] );
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	/** Is there an up-to-date WebP copy for this path (relative to uploads, starting with a slash)? */
	public static function has_copy( $rel ) {
		$rel = rawurldecode( $rel );
		if ( isset( self::$exists[ $rel ] ) ) {
			return self::$exists[ $rel ];
		}
		$ok = false;
		if ( false === strpos( $rel, '..' ) && false === strpos( $rel, "\0" ) ) {
			$copy = @filemtime( self::$base_dir . $rel . '.webp' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $copy ) {
				$orig = @filemtime( self::$base_dir . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$ok   = $orig && $copy >= $orig;
				// The original was replaced in place: show it, and remake the copy in the background.
				if ( $orig && ! $ok && ! wp_next_scheduled( self::FILE_HOOK, array( $rel ) ) ) {
					wp_schedule_single_event( time() + 30, self::FILE_HOOK, array( $rel ) );
				}
			}
		}
		return self::$exists[ $rel ] = $ok;
	}

	public static function build_file( $rel ) {
		$up = wp_get_upload_dir();
		if ( is_string( $rel ) && false === strpos( $rel, '..' ) && false === strpos( $rel, "\0" ) && preg_match( '/\.(png|jpe?g)$/i', $rel ) && ! empty( $up['basedir'] ) ) {
			self::make( $up['basedir'] . $rel );
		}
	}

	/* ---------- making copies ---------- */

	public static function queue( $meta, $attachment_id ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( (int) $attachment_id ) ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_HOOK, array( (int) $attachment_id ) );
		}
		return $meta;
	}

	public static function attachment_files( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return array();
		}
		$files = array( $file );
		$dir   = dirname( $file );
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $s ) {
				if ( ! empty( $s['file'] ) && is_string( $s['file'] ) ) {
					$files[] = $dir . '/' . wp_basename( $s['file'] ); // Sizes always sit beside the original.
				}
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = $dir . '/' . wp_basename( (string) $meta['original_image'] );
		}
		return array_unique( $files );
	}

	public static function build_attachment( $attachment_id ) {
		foreach ( self::attachment_files( (int) $attachment_id ) as $f ) {
			self::make( $f );
		}
	}

	public static function forget_attachment( $attachment_id ) {
		foreach ( self::attachment_files( (int) $attachment_id ) as $f ) {
			if ( is_file( $f . '.webp' ) ) {
				@unlink( $f . '.webp' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	/**
	 * Make (or refresh) the WebP copy of one file.
	 *
	 * @return string made|kept|skipped|bigger|failed
	 */
	public static function make( $file, $quality = self::QUALITY, $force = false ) {
		if ( ! preg_match( '/\.(png|jpe?g)$/i', $file ) || ! is_file( $file ) ) {
			return 'skipped';
		}
		$size = filesize( $file );
		if ( $size < self::MIN_BYTES ) {
			return 'skipped';
		}
		$dest = $file . '.webp';
		if ( ! $force && is_file( $dest ) && filemtime( $dest ) >= filemtime( $file ) ) {
			return 'kept';
		}
		$marker = $file . '.webp-no';
		if ( ! $force && is_file( $marker ) && filemtime( $marker ) >= filemtime( $file ) ) {
			return 'bigger';
		}
		$tmp = $dest . '.tmp';
		$ok  = false;
		try {
			if ( class_exists( 'Imagick' ) && in_array( 'WEBP', Imagick::queryFormats( 'WEBP' ), true ) ) {
				$im = new Imagick( $file );
				if ( $im->getNumberImages() > 1 ) { // Animated: leave alone.
					$im->clear();
					return 'skipped';
				}
				$im->setImageFormat( 'webp' );
				$im->setImageCompressionQuality( (int) $quality );
				$im->setOption( 'webp:method', '5' );
				$im->stripImage();
				$ok = $im->writeImage( 'webp:' . $tmp );
				$im->clear();
			} elseif ( function_exists( 'imagewebp' ) ) {
				$src = preg_match( '/\.png$/i', $file ) ? @imagecreatefrompng( $file ) : @imagecreatefromjpeg( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $src ) {
					imagepalettetotruecolor( $src );
					imagealphablending( $src, true );
					imagesavealpha( $src, true );
					$ok = imagewebp( $src, $tmp, (int) $quality );
					imagedestroy( $src );
				}
			}
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( ! $ok || ! is_file( $tmp ) || filesize( $tmp ) < 100 ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return 'failed';
		}
		if ( filesize( $tmp ) > $size * ( 1 - self::MIN_SAVING ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@touch( $marker ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return 'bigger';
		}
		@unlink( $marker ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		rename( $tmp, $dest );
		return 'made';
	}

	/** Every PNG/JPEG in uploads. */
	private static function each_image() {
		$up = wp_get_upload_dir();
		if ( empty( $up['basedir'] ) || ! is_dir( $up['basedir'] ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $up['basedir'], FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( preg_match( '/\.(png|jpe?g)$/i', $f->getFilename() ) ) {
				yield $f->getPathname();
			}
		}
	}

	/** Copies made so far: n with a copy, n without, bytes before and after. Cached for 10 minutes. */
	public static function status( $fresh = false ) {
		$s = $fresh ? false : get_transient( self::STATUS );
		if ( is_array( $s ) ) {
			return $s;
		}
		$s = array( 'with' => 0, 'without' => 0, 'before' => 0, 'after' => 0, 't' => time() );
		foreach ( self::each_image() as $p ) {
			if ( is_file( $p . '.webp' ) ) {
				$s['with']++;
				$s['before'] += filesize( $p );
				$s['after']  += filesize( $p . '.webp' );
			} else {
				$s['without']++;
			}
		}
		set_transient( self::STATUS, $s, 10 * MINUTE_IN_SECONDS );
		return $s;
	}

	/** Start making the missing copies in the background. */
	public static function schedule_batch() {
		if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::BATCH_HOOK );
		}
		update_option( 'sss_images_batch', array( 't' => time(), 'running' => 1 ), false );
	}

	/** One background batch: up to 20 seconds of work, then it books the next one. */
	public static function batch() {
		if ( empty( SSS_Settings::get( 'speed' )['webp'] ) ) {
			delete_option( 'sss_images_batch' );
			return;
		}
		$end  = microtime( true ) + 20;
		$more = false;
		$made = 0;
		foreach ( self::each_image() as $p ) {
			if ( microtime( true ) > $end ) {
				$more = true;
				break;
			}
			if ( 'made' === self::make( $p ) ) {
				$made++;
			}
		}
		$st         = get_option( 'sss_images_batch', array() );
		$st         = is_array( $st ) ? $st : array();
		$st['made'] = (int) ( $st['made'] ?? 0 ) + $made;
		$st['running'] = $more ? 1 : 0;
		$st['done']    = $more ? 0 : time();
		update_option( 'sss_images_batch', $st, false );
		delete_transient( self::STATUS );
		if ( $more ) {
			wp_schedule_single_event( time() + 30, self::BATCH_HOOK );
		}
	}

	/* ---------- WP-CLI: wp shield images build|status|clean ---------- */

	public static function cli( $action, $assoc ) {
		$count  = array( 'made' => 0, 'kept' => 0, 'skipped' => 0, 'bigger' => 0, 'failed' => 0 );
		$q      = max( 50, min( 95, (int) ( $assoc['quality'] ?? self::QUALITY ) ) );
		if ( 'clean' === $action ) {
			$up = wp_get_upload_dir();
			$n  = 0;
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $up['basedir'], FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( preg_match( '/\.(png|jpe?g)\.(webp|webp-no|webp\.tmp)$/i', $f->getFilename() ) ) {
					unlink( $f->getPathname() );
					$n++;
				}
			}
			delete_transient( self::STATUS );
			WP_CLI::success( "Removed $n files." );
			return;
		}
		if ( 'build' === $action ) {
			foreach ( self::each_image() as $p ) {
				$r = self::make( $p, $q, ! empty( $assoc['force'] ) );
				$count[ $r ]++;
				if ( 'failed' === $r ) {
					WP_CLI::warning( 'Could not convert ' . $p );
				}
			}
			WP_CLI::log( sprintf( 'made %d, already there %d, too small %d, no saving %d, failed %d', $count['made'], $count['kept'], $count['skipped'], $count['bigger'], $count['failed'] ) );
		}
		$s = self::status( true );
		WP_CLI::log( sprintf( '%d images have a copy, %d do not', $s['with'], $s['without'] ) );
		WP_CLI::success( sprintf( 'Images with a copy: %.1f MB as PNG/JPEG, %.1f MB as WebP (%.0f%% smaller). Serving copies: %s.', $s['before'] / 1048576, $s['after'] / 1048576, $s['before'] ? 100 - 100 * $s['after'] / $s['before'] : 0, empty( SSS_Settings::get( 'speed' )['webp'] ) ? 'no (Shield → Speed)' : 'yes' ) );
	}
}
