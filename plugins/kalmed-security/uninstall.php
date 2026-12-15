<?php
/**
 * Runs when the plugin is deleted in the WordPress panel: removes its settings. What each user
 * set up in "Two Factor" belongs to that plugin and stays.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kalmed_security_settings' );
