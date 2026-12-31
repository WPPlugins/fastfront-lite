<?php
/**
 * Runs when FastFront Lite is deleted: removes its settings. Cache files and the drop-in were
 * already removed when the plugin was deactivated.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'fflite_settings', 'fflite_last_check', 'fflite_dropin_error', 'fflite_handed_over', 'fflite_review' ) as $fflite_option ) {
	delete_option( $fflite_option );
}
delete_transient( 'fflite_activated' );
