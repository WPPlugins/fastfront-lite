<?php
defined( 'ABSPATH' ) || exit;

/**
 * Page cache. Pages seen by visitors who are not logged in are stored once as static HTML
 * (plus a gzip copy, and Brotli where PHP supports it) in wp-content/cache/fastfront-lite/
 * and sent straight from there to the next visitors.
 *
 * Delivery: the advanced-cache.php drop-in sends stored pages before WordPress loads. When the
 * drop-in can't be installed, the plugin sends them as soon as it loads.
 */
class FFLite_Cache {

	const BYPASS_COOKIES = '/(wordpress_logged_in_|wp-postpass_|comment_author_|woocommerce_items_in_cart|wp_woocommerce_session_|edd_items_in_cart|wordpress_no_cache)/';
	const IGNORED_QUERY  = '/^(utm_[a-z]+|fbclid|gclid|msclkid|mc_cid|mc_eid|_ga)$/';
	const DROPIN_MARK    = 'FFLITE_DROPIN';
	const CONFIG_LINE    = "define( 'WP_CACHE', true ); // Added by FastFront Lite";

	/** Set while the speed check fetches a page that must not be stored. */
	private static $skip_store = false;

	public static function init() {
		// WordPress (6.9+) buffers the finished page itself and hands it to this filter.
		add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_page' ) );
		add_action( 'fflite_cleanup', array( __CLASS__, 'cleanup' ) );
		add_action( 'fflite_preload', array( __CLASS__, 'preload' ) );
		if ( ! wp_next_scheduled( 'fflite_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'fflite_cleanup' );
		}

		// Anything that can change what visitors see clears the stored pages.
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status' ), 10, 3 );
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'purge_all' ) );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'purge_all' ) );
		add_action( 'edit_comment', array( __CLASS__, 'purge_all' ) );
		add_action( 'comment_post', array( __CLASS__, 'on_comment_post' ), 10, 2 );
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'edited_term', 'delete_term', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'purge_all' ) );
		}
		add_action( 'update_option_sidebars_widgets', array( __CLASS__, 'purge_all' ) );
		add_action( 'update_option_' . FFLite_Settings::OPTION, array( __CLASS__, 'on_settings_saved' ) );
		add_action( 'update_option_permalink_structure', array( __CLASS__, 'purge_all' ) );
		add_action( 'admin_init', array( __CLASS__, 'sync_config' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Where pages are stored                                             */
	/* ------------------------------------------------------------------ */

	public static function base_dir() {
		return WP_CONTENT_DIR . '/cache/fastfront-lite';
	}

	/** Folder name for this site address: host, or host_port. The drop-in works it out the same way. */
	public static function host_key() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		return preg_replace( '/[^a-z0-9.\-_]/', '', $host . ( $port ? '_' . $port : '' ) );
	}

	public static function dir() {
		return self::base_dir() . '/' . self::host_key();
	}

	/** The drop-in's settings: a plain JSON data file next to the cache folder (no code). */
	public static function config_file() {
		return self::base_dir() . '/' . self::host_key() . '.json';
	}

	/** Keeps the drop-in's settings current, e.g. when another caching plugin is switched on or off. */
	public static function sync_config() {
		if ( self::dropin_is_ours() && self::config_data() !== json_decode( (string) @file_get_contents( self::config_file() ), true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			self::write_config();
		}
	}

	private static function config_data() {
		return array(
			'on'        => self::enabled() && '' === self::conflict(),
			'home_path' => rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ),
			'lifespan'  => self::lifespan(),
		);
	}

	/** Writes the settings the drop-in reads, so the drop-in itself never has to change. */
	public static function write_config() {
		self::protect_dir();
		$data = self::config_data();
		return false !== file_put_contents( self::config_file(), wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	public static function file_for( $path ) {
		return self::dir() . rtrim( $path, '/' ) . '/index.html';
	}

	public static function lifespan() {
		return (int) FFLite_Settings::get( 'lifespan' ) * HOUR_IN_SECONDS;
	}

	/* ------------------------------------------------------------------ */
	/* Which requests can be cached                                       */
	/* ------------------------------------------------------------------ */

	/** Path relative to the home URL ("/about/"), or null for URLs that are never cached. */
	public static function request_path() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		$path = (string) wp_parse_url( sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '/' !== substr( $path, -1 ) || false !== strpos( $path, '..' ) || preg_match( '#[^\w\-/%.~]#u', rawurldecode( $path ) ) ) {
			return null;
		}
		if ( preg_match( '#^/(wp-admin|wp-login|wp-json|xmlrpc|wp-content|wp-includes|feed|comments/feed)#', $path ) ) {
			return null;
		}
		return $path;
	}

	/** Name of another active page-cache plugin, or '' when there is none. */
	public static function conflict() {
		$known = array(
			'WP_ROCKET_VERSION'     => 'WP Rocket',
			'W3TC'                  => 'W3 Total Cache',
			'WPCACHEHOME'           => 'WP Super Cache',
			'LSCWP_V'               => 'LiteSpeed Cache',
			'WPFC_WP_CONTENT_URL'   => 'WP Fastest Cache',
			'FLYING_PRESS_VERSION'  => 'FlyingPress',
			'BREEZE_VERSION'        => 'Breeze',
			'NITROPACK_VERSION'     => 'NitroPack',
			'WPHB_VERSION'          => 'Hummingbird',
			'COMET_CACHE_PLUGIN_FILE' => 'Comet Cache',
		);
		foreach ( $known as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		if ( class_exists( 'SiteGround_Optimizer\Loader\Loader' ) ) {
			return 'SiteGround Speed Optimizer';
		}
		return '';
	}

	public static function enabled() {
		return (bool) FFLite_Settings::get( 'cache' );
	}

	public static function request_cacheable() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the names are read, to decide whether the page is cacheable
		foreach ( array_keys( $_GET ) as $key ) {
			if ( ! preg_match( self::IGNORED_QUERY, (string) $key ) ) {
				return false;
			}
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( preg_match( self::BYPASS_COOKIES, (string) $name ) ) {
				return false;
			}
		}
		$path = self::request_path();
		return null !== $path && ! self::is_excluded( $path );
	}

	/** Paths from the settings plus WooCommerce's cart, checkout and account pages. */
	public static function excluded_paths() {
		$list = array_filter( array_map( 'trim', explode( "\n", (string) FFLite_Settings::get( 'exclude_paths' ) ) ) );
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$id = (int) wc_get_page_id( $page );
				if ( $id > 0 && 'publish' === get_post_status( $id ) && (int) get_option( 'page_on_front' ) !== $id ) {
					$link = get_permalink( $id );
					if ( $link && false === strpos( $link, '?' ) ) {
						$list[] = (string) wp_parse_url( $link, PHP_URL_PATH );
					}
				}
			}
		}
		return $list;
	}

	public static function is_excluded( $path ) {
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		foreach ( self::excluded_paths() as $p ) {
			if ( $home && 0 === strpos( $p, $home . '/' ) ) {
				$p = substr( $p, strlen( $home ) );
			}
			$p = '/' . trim( $p, '/' );
			if ( '/' === $p ? '/' === $path : ( 0 === strpos( $path, $p . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Sending stored pages (when the drop-in isn't installed)            */
	/* ------------------------------------------------------------------ */

	public static function maybe_serve_early() {
		if ( defined( 'FFLITE_DROPIN' ) || ! self::enabled() || '' !== self::conflict() || ! self::request_cacheable() ) {
			return;
		}
		$file = self::file_for( self::request_path() );
		if ( ! is_readable( $file ) || filemtime( $file ) < time() - self::lifespan() ) {
			return;
		}
		$ae   = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ) ) : '';
		$enc  = '';
		$send = $file;
		if ( preg_match( '/(^|[\s,])br($|[\s,;])/', $ae ) && is_readable( $file . '.br' ) ) {
			$enc  = 'br';
			$send = $file . '.br';
		} elseif ( preg_match( '/(^|[\s,])gzip($|[\s,;])/', $ae ) && is_readable( $file . '.gz' ) ) {
			$enc  = 'gzip';
			$send = $file . '.gz';
		}
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-FastFront-Lite: HIT' );
		header( 'Cache-Control: no-cache' );
		header( 'Vary: Accept-Encoding' );
		if ( $enc ) {
			ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- the file is already compressed, so PHP must not compress it again
			header( 'Content-Encoding: ' . $enc );
			header( 'Content-Length: ' . filesize( $send ) );
		}
		if ( 'HEAD' !== strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
			readfile( $send ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- sending a stored page
		}
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Storing pages                                                      */
	/* ------------------------------------------------------------------ */

	/** The finished page from WordPress' template output buffer: applies the tweaks, then stores the page when it may be shared. */
	public static function filter_page( $html ) {
		if ( is_admin() || is_feed() || is_robots() || is_trackback() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $html;
		}
		if ( ! is_string( $html ) || false === stripos( $html, '</html>' ) || false === stripos( $html, '<head' ) ) {
			return $html;
		}
		$html = FFLite_Tweaks::filter_html( $html );
		if ( self::should_store() ) {
			$stamp = '<!-- Page cached by FastFront Lite on ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC -->';
			self::store( self::request_path(), $html . "\n" . $stamp );
			if ( ! headers_sent() ) {
				header( 'X-FastFront-Lite: MISS' );
			}
		}
		return $html;
	}

	private static function should_store() {
		if ( self::$skip_store || ! self::enabled() || '' !== self::conflict() || ! self::request_cacheable() ) {
			return false;
		}
		if ( 200 !== http_response_code() || is_404() || is_search() || is_preview() || is_user_logged_in() || post_password_required() ) {
			return false;
		}
		if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) ) {
			return false;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'Set-Cookie:' ) ) {
				return false; // a page that starts a visitor session is personal
			}
			if ( 0 === stripos( $header, 'Content-Type:' ) && false === stripos( $header, 'text/html' ) ) {
				return false;
			}
			if ( 0 === stripos( $header, 'Cache-Control:' ) && preg_match( '/no-store|private/i', $header ) ) {
				return false;
			}
		}
		return true;
	}

	/** Writes the page and its compressed copies atomically. */
	public static function store( $path, $html ) {
		$file = self::file_for( $path );
		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}
		self::protect_dir();
		$copies = array( '' => $html );
		if ( function_exists( 'gzencode' ) ) {
			$copies['.gz'] = gzencode( $html, 9 );
		}
		if ( function_exists( 'brotli_compress' ) ) {
			$copies['.br'] = brotli_compress( $html, 11 );
		}
		foreach ( $copies as $ext => $data ) {
			if ( ! is_string( $data ) ) {
				continue;
			}
			$tmp = $file . $ext . '.' . wp_generate_password( 6, false ) . '.tmp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- cache file written during page output, WP_Filesystem may ask for credentials
			if ( false === file_put_contents( $tmp, $data ) || ! rename( $tmp, $file . $ext ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				wp_delete_file( $tmp );
				return false;
			}
		}
		return true;
	}

	/** Keeps the cache folder from being listed by the web server. */
	private static function protect_dir() {
		$base = self::base_dir();
		if ( ! is_file( $base . '/index.html' ) ) {
			wp_mkdir_p( $base );
			file_put_contents( $base . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/* ------------------------------------------------------------------ */
	/* Clearing                                                           */
	/* ------------------------------------------------------------------ */

	public static function on_post_status( $new, $old, $post ) {
		if ( ( 'publish' === $new || 'publish' === $old ) && is_post_type_viewable( $post->post_type ) ) {
			self::purge_all();
		}
	}

	public static function on_save_post( $post_id, $post ) {
		if ( ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			self::purge_all();
		}
	}

	public static function on_comment_post( $comment_id, $approved ) {
		if ( 1 === (int) $approved ) {
			self::purge_all();
		}
	}

	public static function on_settings_saved() {
		self::purge_all();
		self::write_config();
	}

	/** Deletes every stored page (once per request) and rebuilds the home page in the background. */
	public static function purge_all() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		self::delete_tree( self::dir() );
		if ( self::enabled() && ! wp_next_scheduled( 'fflite_preload' ) ) {
			wp_schedule_single_event( time() + 10, 'fflite_preload' );
		}
	}

	private static function delete_tree( $dir ) {
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( self::base_dir() ) ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/** Hourly: removes pages older than the lifespan. */
	public static function cleanup() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$limit = time() - self::lifespan();
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			if ( $item->isFile() && $item->getMTime() < $limit ) {
				wp_delete_file( $item->getPathname() );
			}
		}
	}

	/** Visits the home page so the first real visitor gets a stored copy. */
	public static function preload() {
		wp_remote_get( home_url( '/' ), array( 'timeout' => 20, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'cookies' => array(), 'headers' => array( 'Accept-Encoding' => 'gzip' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests
	}

	/** Number of stored pages and their size in bytes. */
	public static function stats() {
		$pages = 0;
		$bytes = 0;
		$dir   = self::dir();
		if ( is_dir( $dir ) ) {
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $items as $item ) {
				if ( $item->isFile() ) {
					$bytes += $item->getSize();
					if ( 'index.html' === $item->getFilename() ) {
						++$pages;
					}
				}
			}
		}
		return array( 'pages' => $pages, 'bytes' => $bytes );
	}

	/** Lets the speed check fetch a fresh page without storing it. */
	public static function skip_store() {
		self::$skip_store = true;
	}

	/* ------------------------------------------------------------------ */
	/* advanced-cache.php drop-in and WP_CACHE                            */
	/* ------------------------------------------------------------------ */

	public static function dropin_path() {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	public static function dropin_is_ours() {
		return is_file( self::dropin_path() ) && false !== strpos( (string) file_get_contents( self::dropin_path() ), self::DROPIN_MARK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/** 'early' (drop-in active), 'plugin' (sent by the plugin) or 'off'. */
	public static function delivery() {
		if ( ! self::enabled() || '' !== self::conflict() ) {
			return 'off';
		}
		return defined( 'FFLITE_DROPIN' ) && defined( 'WP_CACHE' ) && WP_CACHE ? 'early' : 'plugin';
	}

	/** @return true|WP_Error */
	public static function install_dropin() {
		if ( is_file( self::dropin_path() ) && ! self::dropin_is_ours() ) {
			return new WP_Error( 'fflite_dropin', __( 'Another plugin already uses wp-content/advanced-cache.php.', 'fastfront-lite' ) );
		}
		// The drop-in is a fixed file shipped in the plugin's dropin/ folder and copied unchanged.
		// Its settings live in a JSON data file (see write_config()), never in the PHP code.
		if ( ! wp_is_writable( WP_CONTENT_DIR ) || ! self::write_config() || ! copy( FFLITE_DIR . 'dropin/advanced-cache.php', self::dropin_path() ) ) {
			return new WP_Error( 'fflite_dropin', __( 'The wp-content folder is not writable.', 'fastfront-lite' ) );
		}
		self::opcache_refresh( self::dropin_path() );
		if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
			return self::set_wp_cache( true );
		}
		return true;
	}

	public static function uninstall_dropin() {
		if ( self::dropin_is_ours() ) {
			wp_delete_file( self::dropin_path() );
			self::opcache_refresh( self::dropin_path() );
		}
		self::set_wp_cache( false );
	}

	/**
	 * wp-config.php, found the same way WordPress' own wp-load.php finds it: in ABSPATH, or one
	 * level up when that folder isn't another WordPress install. Only used to add or remove our
	 * WP_CACHE line, which a page-cache drop-in needs; the file is never loaded by the plugin.
	 */
	private static function config_path() {
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		return is_file( $up ) && ! is_file( dirname( ABSPATH ) . '/wp-settings.php' ) ? $up : '';
	}

	/**
	 * Adds or removes our own `define( 'WP_CACHE', true );` line in wp-config.php.
	 * A WP_CACHE line written by someone else is never touched.
	 *
	 * @return true|WP_Error
	 */
	public static function set_wp_cache( $on ) {
		$file = self::config_path();
		if ( '' === $file || ! wp_is_writable( $file ) ) {
			return $on ? new WP_Error( 'fflite_config', __( 'wp-config.php is not writable, so stored pages are sent by the plugin instead. To send them even earlier, add define( \'WP_CACHE\', true ); to wp-config.php.', 'fastfront-lite' ) ) : true;
		}
		$config = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$new    = str_replace( "\n" . self::CONFIG_LINE, '', $config );
		if ( $on && ! preg_match( '/define\s*\(\s*[\'"]WP_CACHE[\'"]/', $new ) ) {
			$new = preg_replace( '/^<\?php\r?\n?/', "<?php\n" . self::CONFIG_LINE . "\n", $new, 1 );
		}
		if ( $new === $config ) {
			return true;
		}
		if ( strlen( $new ) < 100 || false === strpos( $new, 'DB_NAME' ) || 0 !== strpos( $new, '<?php' ) ) {
			return new WP_Error( 'fflite_config', __( 'wp-config.php has an unusual layout, so it was not changed.', 'fastfront-lite' ) );
		}
		// Written in place (no temporary copy), so the file keeps its owner and permissions.
		// If the saved file doesn't read back exactly as intended, the original is put back.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$written = file_put_contents( $file, $new, LOCK_EX );
		clearstatcache( true, $file );
		if ( strlen( $new ) !== $written || file_get_contents( $file ) !== $new ) {
			file_put_contents( $file, $config, LOCK_EX );
			self::opcache_refresh( $file );
			return new WP_Error( 'fflite_config', __( 'wp-config.php could not be saved, so it was left as it was.', 'fastfront-lite' ) );
		}
		// phpcs:enable
		self::opcache_refresh( $file );
		return true;
	}

	private static function opcache_refresh( $file ) {
		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $file, true );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Activation                                                         */
	/* ------------------------------------------------------------------ */

	public static function activate() {
		if ( fflite_pro_active() ) {
			return;
		}
		if ( false === get_option( FFLite_Settings::OPTION ) ) {
			add_option( FFLite_Settings::OPTION, FFLite_Settings::defaults() );
		}
		if ( '' === self::conflict() && ! is_file( self::dropin_path() ) ) {
			$result = self::install_dropin();
			update_option( 'fflite_dropin_error', is_wp_error( $result ) ? $result->get_error_message() : '', false );
		}
		set_transient( 'fflite_activated', 1, MINUTE_IN_SECONDS );
	}

	/** Undoes everything outside the plugin folder; settings stay until the plugin is deleted. */
	public static function deactivate() {
		self::uninstall_dropin();
		self::delete_tree( self::base_dir() );
		wp_clear_scheduled_hook( 'fflite_cleanup' );
		wp_clear_scheduled_hook( 'fflite_preload' );
	}

	/** Removes Lite's files when the full FastFront plugin takes over. */
	public static function hand_over_to_pro() {
		if ( get_option( 'fflite_handed_over' ) ) {
			return;
		}
		self::deactivate();
		update_option( 'fflite_handed_over', 1, false );
	}
}
