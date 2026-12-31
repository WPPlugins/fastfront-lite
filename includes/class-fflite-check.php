<?php
defined( 'ABSPATH' ) || exit;

/**
 * Speed check. Loads one of the site's own pages from the site's own server (no outside
 * service), times it with and without the page cache, and looks at what the page loads.
 */
class FFLite_Check {

	const OPTION = 'fflite_last_check';

	public static function init() {
		add_action( 'wp_ajax_fflite_check', array( __CLASS__, 'ajax' ) );
	}

	public static function ajax() {
		check_ajax_referer( 'fflite_check' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'fastfront-lite' ) ), 403 );
		}
		$url    = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : home_url( '/' );
		$result = self::run( $url );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		update_option( self::OPTION, $result, false );
		FFLite_Admin::note_gain( $result );
		wp_send_json_success( array( 'html' => FFLite_Admin::check_report( $result ) ) );
	}

	/** Fetches a page and returns timings plus what the page loads. */
	private static function fetch( $url, $cookies ) {
		$start    = microtime( true );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, same as its own loopback requests
				'cookies'     => $cookies,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return array(
			'ms'     => $ms,
			'code'   => (int) wp_remote_retrieve_response_code( $response ),
			'header' => (string) wp_remote_retrieve_header( $response, 'x-fastfront-lite' ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	/** @return array|WP_Error */
	public static function run( $url ) {
		$url = $url ? $url : home_url( '/' );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return new WP_Error( 'fflite_host', __( 'Enter a page on this website.', 'fastfront-lite' ) );
		}
		// A cookie that every page cache skips gives the time WordPress needs to build the page.
		$no_cache = array( new WP_Http_Cookie( array( 'name' => 'wordpress_no_cache', 'value' => '1' ) ) );
		$fresh    = self::fetch( $url, $no_cache );
		if ( is_wp_error( $fresh ) ) {
			/* translators: %s: error message */
			return new WP_Error( 'fflite_fetch', sprintf( __( 'Your server could not load the page: %s', 'fastfront-lite' ), $fresh->get_error_message() ) );
		}
		if ( 200 !== $fresh['code'] ) {
			/* translators: %d: HTTP status code */
			return new WP_Error( 'fflite_fetch', sprintf( __( 'The page answered with status %d.', 'fastfront-lite' ), $fresh['code'] ) );
		}

		$cached = null;
		if ( 'off' !== FFLite_Cache::delivery() ) {
			$first = self::fetch( $url, array() );
			if ( ! is_wp_error( $first ) ) {
				$cached = 0 === strpos( $first['header'], 'HIT' ) ? $first : self::fetch( $url, array() );
				if ( is_wp_error( $cached ) || 0 !== strpos( $cached['header'], 'HIT' ) ) {
					$cached = null;
				}
			}
		}

		return array(
			'url'       => $url,
			'time'      => time(),
			'fresh_ms'  => $fresh['ms'],
			'cached_ms' => $cached ? $cached['ms'] : null,
			'cache'     => FFLite_Cache::delivery(),
			'conflict'  => FFLite_Cache::conflict(),
			'page'      => self::analyze( $fresh['body'] ),
		);
	}

	/** Counts what the page asks the browser to download. */
	public static function analyze( $html ) {
		$body_start = stripos( $html, '<body' );
		$body       = false === $body_start ? $html : substr( $html, $body_start );
		$clean      = preg_replace( '#<(noscript|template)\b.*?</\1>#is', '', $html );

		preg_match_all( '#<link\b[^>]*rel=["\']?stylesheet[^>]*>#i', $clean, $css );
		preg_match_all( '#<script\b[^>]*\bsrc=[^>]*>#i', $clean, $js );
		preg_match_all( '#<img\b[^>]*>#i', preg_replace( '#<(noscript|template)\b.*?</\1>#is', '', $body ), $imgs );

		$old_format = 0;
		$no_size    = 0;
		foreach ( $imgs[0] as $img ) {
			if ( preg_match( '#\ssrc=["\']?[^"\'\s>]+\.(jpe?g|png)(\?|["\'\s>])#i', $img ) ) {
				++$old_format;
			}
			if ( ! preg_match( '#\swidth=#i', $img ) || ! preg_match( '#\sheight=#i', $img ) ) {
				++$no_size;
			}
		}

		$builders = array(
			'Elementor'    => '#class=["\'][^"\']*\belementor-(?:\d|section|element)#',
			'Divi'         => '#\bet_pb_section\b#',
			'WPBakery'     => '#\bvc_row\b|\bwpb_wrapper\b#',
			'Bricks'       => '#\bbrxe-#',
			'Beaver Builder' => '#\bfl-builder-content\b#',
			'Oxygen'       => '#\bct-section\b|\boxy-#',
			'Breakdance'   => '#\bbde-section\b#',
			'Block editor' => '#\bwp-block-(?:group|columns|cover|image|heading)\b#',
		);
		$builder = '';
		foreach ( $builders as $name => $pattern ) {
			if ( preg_match( $pattern, $body ) ) {
				$builder = $name;
				break;
			}
		}

		return array(
			'bytes'        => strlen( $html ),
			'gzip_bytes'   => function_exists( 'gzencode' ) ? strlen( (string) gzencode( $html, 6 ) ) : 0,
			'css_files'    => count( $css[0] ),
			'inline_css'   => preg_match_all( '#<style\b#i', $clean ),
			'js_files'     => count( $js[0] ),
			'jquery'       => (bool) preg_match( '#/jquery(?:\.min)?\.js#i', implode( ' ', $js[0] ) ),
			'images'       => count( $imgs[0] ),
			'old_format'   => $old_format,
			'no_size'      => $no_size,
			'google_fonts' => (bool) preg_match( '#fonts\.(googleapis|gstatic)\.com#i', $clean ),
			'builder'      => $builder,
		);
	}
}
