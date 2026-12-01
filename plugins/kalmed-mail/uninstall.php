<?php
/**
 * Runs when the plugin is deleted in the WordPress panel: removes its settings (with the
 * encrypted application secret), its journal and the cached token.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kalmed_mail_settings' );
delete_option( 'kalmed_mail_log' );
delete_transient( 'kalmed_mail_token' );
