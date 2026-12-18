<?php
/**
 * Runs when the plugin is deleted in the WordPress panel: removes its own settings. The tables
 * with language versions and translated texts (icl_*) are the site's content and are never
 * removed here.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kalmed_languages_settings' );
