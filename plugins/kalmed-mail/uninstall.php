<?php
/**
 * Runs when the plugin is deleted in the WordPress panel: removes its settings (with the
 * encrypted application secret), its journal, the cached token, the retry queue with every
 * waiting message, the markers of lost messages, the token of the status address and the
 * planned work.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

foreach ( [ 'kalmed_mail_q_', 'kalmed_mail_lost_' ] as $kalmed_mail_prefix ) {
	$kalmed_mail_names = $wpdb->get_col(
		$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $kalmed_mail_prefix ) . '%' )
	);
	foreach ( (array) $kalmed_mail_names as $kalmed_mail_name ) {
		delete_option( (string) $kalmed_mail_name );
	}
}

delete_option( 'kalmed_mail_settings' );
delete_option( 'kalmed_mail_log' );
delete_option( 'kalmed_mail_queue_state' );
delete_option( 'kalmed_mail_queue_lock' );
delete_option( 'kalmed_mail_health' );
delete_option( 'kalmed_mail_status_token' );
delete_transient( 'kalmed_mail_token' );
delete_transient( 'kalmed_mail_pause' );
wp_clear_scheduled_hook( 'kalmed_mail_queue_run' );
wp_clear_scheduled_hook( 'kalmed_mail_health_check' );
