<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small, safe front-end improvements:
 *  - lazy-loading for images and iframes that page builders print without it,
 *  - the largest image near the top loads first (no lazy-loading, fetchpriority="high"),
 *  - optional removal of the emoji and embed scripts most sites don't need.
 */
class FFLite_Tweaks {

	/** Images this close to the top of the page are never lazy-loaded. */
	const EAGER_IMAGES = 2;

	public static function init() {
		if ( FFLite_Settings::get( 'emoji' ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}
		if ( FFLite_Settings::get( 'embeds' ) ) {
			add_action( 'wp_footer', static function () {
				wp_dequeue_script( 'wp-embed' );
			} );
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		}
	}

	/** Runs on the finished page HTML (see FFLite_Cache::filter_page). */
	public static function filter_html( $html ) {
		$lazy = (bool) FFLite_Settings::get( 'lazy' );
		$lcp  = (bool) FFLite_Settings::get( 'lcp' );
		if ( ! $lazy && ! $lcp ) {
			return $html;
		}
		$body = stripos( $html, '<body' );
		if ( false === $body ) {
			return $html;
		}
		$head = substr( $html, 0, $body );
		$rest = substr( $html, $body );

		// Leave <noscript>, <script>, <template> and <textarea> contents exactly as they are.
		$keep = array();
		$rest = preg_replace_callback(
			'#<(noscript|script|template|textarea)\b[^>]*>.*?</\1>#is',
			static function ( $m ) use ( &$keep ) {
				$keep[] = $m[0];
				return '<!--fflite-keep-' . ( count( $keep ) - 1 ) . '-->';
			},
			$rest
		);

		$hero  = $lcp ? self::hero_index( $rest ) : -1;
		$index = -1;
		$rest  = preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( $m ) use ( &$index, $hero, $lazy ) {
				++$index;
				$tag = $m[0];
				if ( $index === $hero ) {
					$tag = preg_replace( '#\sloading=(["\']?)lazy\1#i', '', $tag );
					if ( ! preg_match( '#\sfetchpriority=#i', $tag ) ) {
						$tag = preg_replace( '#^<img\b#i', '<img fetchpriority="high"', $tag );
					}
					return $tag;
				}
				if ( $hero >= 0 ) {
					$tag = preg_replace( '#\sfetchpriority=(["\']?)high\1#i', '', $tag ); // only one image goes first
				}
				if ( $lazy && $index >= self::EAGER_IMAGES && ! preg_match( '#\sloading=#i', $tag ) && ! self::skip( $tag ) ) {
					$tag = preg_replace( '#^<img\b#i', '<img loading="lazy"', $tag );
					if ( ! preg_match( '#\sdecoding=#i', $tag ) ) {
						$tag = preg_replace( '#^<img\b#i', '<img decoding="async"', $tag );
					}
				}
				return $tag;
			},
			$rest
		);
		if ( $lazy ) {
			$rest = preg_replace_callback(
				'#<iframe\b[^>]*>#i',
				static function ( $m ) {
					return preg_match( '#\sloading=#i', $m[0] ) || self::skip( $m[0] ) ? $m[0] : preg_replace( '#^<iframe\b#i', '<iframe loading="lazy"', $m[0] );
				},
				$rest
			);
		}

		$rest = preg_replace_callback(
			'#<!--fflite-keep-(\d+)-->#',
			static function ( $m ) use ( $keep ) {
				return $keep[ (int) $m[1] ];
			},
			$rest
		);
		return $head . $rest;
	}

	/**
	 * Index of the image most likely to be the largest one in the first screen: the first of the
	 * first five images that is at least 400px wide, otherwise the first image outside the header.
	 */
	private static function hero_index( $html ) {
		if ( ! preg_match_all( '#<img\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return -1;
		}
		$header_end = false;
		if ( preg_match( '#</header>#i', $html, $h, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $h[0][1];
		}
		$fallback = -1;
		foreach ( array_slice( $m[0], 0, 5 ) as $i => $img ) {
			if ( self::skip( $img[0] ) ) {
				continue;
			}
			if ( preg_match( '#\swidth=["\']?(\d+)#i', $img[0], $w ) && (int) $w[1] >= 400 ) {
				return $i;
			}
			if ( -1 === $fallback && ( false === $header_end || $img[1] > $header_end ) && ! preg_match( '#logo#i', $img[0] ) ) {
				$fallback = $i;
			}
		}
		return $fallback;
	}

	/** Tags another script already handles, or that opt out with the "no-lazy" class. */
	private static function skip( $tag ) {
		return (bool) preg_match( '#data-(src|lazy|ll-status)|\bno-lazy\b|skip-lazy|data:image#i', $tag );
	}
}
