<?php
/**
 * Plugin Name:       FastFront Lite – Page Cache & Speed Check
 * Plugin URI:        https://fastfrontwp.com/
 * Description:       Fast page caching with pre-compressed pages, smarter image and iframe lazy-loading, and a speed check that runs on your own server. Works with Elementor, the block editor and other page builders.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Aitoolnavio Innovations Pvt. Ltd.
 * Author URI:        https://aitoolnavioinnovations.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fastfront-lite
 */

defined( 'ABSPATH' ) || exit;

define( 'FFLITE_VERSION', '1.0.0' );
define( 'FFLITE_FILE', __FILE__ );
define( 'FFLITE_DIR', plugin_dir_path( __FILE__ ) );
define( 'FFLITE_URL', plugin_dir_url( __FILE__ ) );

require_once FFLITE_DIR . 'includes/class-fflite-settings.php';
require_once FFLITE_DIR . 'includes/class-fflite-cache.php';
require_once FFLITE_DIR . 'includes/class-fflite-tweaks.php';
require_once FFLITE_DIR . 'includes/class-fflite-check.php';
require_once FFLITE_DIR . 'includes/class-fflite-admin.php';

/**
 * Whether the full FastFront plugin is active. Lite then steps aside completely.
 */
function fflite_pro_active() {
	$file = 'fastfront/fastfront.php';
	if ( in_array( $file, (array) get_option( 'active_plugins', array() ), true ) ) {
		return true;
	}
	return is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )[ $file ] );
}

// Serve a stored page as soon as this plugin loads, before the theme and other plugins.
// (The advanced-cache.php drop-in answers even earlier when it is installed.)
if ( ! fflite_pro_active() && ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && 'cli' !== PHP_SAPI ) {
	FFLite_Cache::maybe_serve_early();
}

add_action( 'plugins_loaded', static function () {
	FFLite_Admin::init();
	if ( fflite_pro_active() ) {
		FFLite_Cache::hand_over_to_pro(); // once: removes Lite's drop-in, WP_CACHE line and cache files
		return;
	}
	if ( get_option( 'fflite_handed_over' ) ) {
		delete_option( 'fflite_handed_over' ); // FastFront Pro was switched off again: take over
		if ( '' === FFLite_Cache::conflict() && ! is_file( FFLite_Cache::dropin_path() ) ) {
			FFLite_Cache::install_dropin();
		}
	}
	FFLite_Cache::init();
	FFLite_Tweaks::init();
	FFLite_Check::init();
} );

register_activation_hook( __FILE__, array( 'FFLite_Cache', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FFLite_Cache', 'deactivate' ) );
