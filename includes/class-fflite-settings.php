<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings, stored in one option.
 */
class FFLite_Settings {

	const OPTION = 'fflite_settings';

	public static function defaults() {
		return array(
			'cache'         => 1,
			'lifespan'      => 10,
			'exclude_paths' => '',
			'lazy'          => 1,
			'lcp'           => 1,
			'emoji'         => 1,
			'embeds'        => 0,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Cleans values posted from the settings form. */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( array( 'cache', 'lazy', 'lcp', 'emoji', 'embeds' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}
		$out['lifespan'] = isset( $input['lifespan'] ) ? max( 1, min( 168, absint( $input['lifespan'] ) ) ) : 10;
		$paths           = isset( $input['exclude_paths'] ) ? explode( "\n", (string) $input['exclude_paths'] ) : array();
		$clean           = array();
		foreach ( $paths as $p ) {
			$p = trim( sanitize_text_field( $p ) );
			if ( '' !== $p ) {
				$clean[] = '/' . trim( (string) wp_parse_url( $p, PHP_URL_PATH ), '/' ) . '/';
			}
		}
		$out['exclude_paths'] = implode( "\n", array_unique( str_replace( '//', '/', $clean ) ) );
		return $out;
	}
}
