<?php
/**
 * Runs when the plugin is deleted in the WordPress panel: removes its journal, the saved
 * fingerprint of the code files and the pause marker.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kalmed_cache_code' );
delete_option( 'kalmed_cache_log' );
delete_transient( 'kalmed_cache_pause' );
