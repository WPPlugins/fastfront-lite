<?php
/**
 * FastFront Lite early page delivery (advanced-cache.php drop-in). FFLITE_DROPIN
 * Sends pages stored by the FastFront Lite plugin before WordPress loads.
 * Copied unchanged from the FastFront Lite plugin and removed when it is deactivated. Safe to delete.
 * Its settings come from a small JSON data file that the plugin keeps in wp-content/cache/fastfront-lite/.
 */
defined( 'ABSPATH' ) || exit;
define( 'FFLITE_DROPIN', true );

/*
 * This file runs before WordPress loads its formatting and HTTP functions, so wp_unslash(),
 * sanitize_*() and wp_parse_url() don't exist yet. Request values are only read, never stored or
 * printed, and each is checked with plain PHP below: the host and method are reduced to safe
 * characters, the path must end in "/" and contain no "..", Accept-Encoding is only matched for
 * "br" or "gzip", and query and cookie names are only compared, so no nonce applies.
 */
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended

( function () {
	if ( 'cli' === PHP_SAPI || ! defined( 'WP_CONTENT_DIR' ) ) {
		return;
	}
	// One folder per site address, named the way the plugin names it (host, or host_port).
	$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';
	$host = preg_replace( '/[^a-z0-9.\-_]/', '', str_replace( ':', '_', $host ) );
	if ( '' === $host || '.' === $host[0] ) {
		return;
	}
	$base   = WP_CONTENT_DIR . '/cache/fastfront-lite';
	$config = is_readable( $base . '/' . $host . '.json' ) ? json_decode( (string) file_get_contents( $base . '/' . $host . '.json' ), true ) : null;
	if ( ! is_array( $config ) || empty( $config['on'] ) ) {
		return; // The plugin is off, or caching is switched off.
	}
	$cache_dir = $base . '/' . $host;
	$home_path = isset( $config['home_path'] ) ? (string) $config['home_path'] : '';
	$lifespan  = isset( $config['lifespan'] ) ? (int) $config['lifespan'] : 36000;
	$method    = isset( $_SERVER['REQUEST_METHOD'] ) ? preg_replace( '/[^A-Z]/', '', strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return;
	}
	foreach ( array_keys( $_GET ) as $k ) {
		if ( ! preg_match( '/^(utm_[a-z]+|fbclid|gclid|msclkid|mc_cid|mc_eid|_ga)$/', (string) $k ) ) {
			return;
		}
	}
	foreach ( array_keys( $_COOKIE ) as $c ) {
		if ( preg_match( '/(wordpress_logged_in_|wp-postpass_|comment_author_|woocommerce_items_in_cart|wp_woocommerce_session_|edd_items_in_cart|wordpress_no_cache)/', (string) $c ) ) {
			return;
		}
	}
	// This drop-in runs before WordPress loads functions.php and http.php, so wp_parse_url() and WP_Filesystem don't exist yet.
	$path = (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- runs before wp_parse_url() is loaded
	if ( $home_path && 0 === strpos( $path, $home_path ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}
	$path = '/' . ltrim( $path, '/' );
	if ( '/' !== substr( $path, -1 ) || false !== strpos( $path, '..' ) ) {
		return;
	}
	$file = $cache_dir . rtrim( $path, '/' ) . '/index.html';
	if ( ! is_readable( $file ) || filemtime( $file ) < time() - $lifespan ) {
		return;
	}
	$ae   = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? strtolower( (string) $_SERVER['HTTP_ACCEPT_ENCODING'] ) : '';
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
	header( 'X-FastFront-Lite: HIT-early' );
	header( 'Cache-Control: no-cache' );
	header( 'Vary: Accept-Encoding' );
	if ( $enc ) {
		ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- the stored file is already compressed
		header( 'Content-Encoding: ' . $enc );
		header( 'Content-Length: ' . filesize( $send ) );
	}
	if ( 'HEAD' !== $method ) {
		readfile( $send ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- runs before WP_Filesystem is loaded; streams a stored page
	}
	exit;
} )();
// phpcs:enable
