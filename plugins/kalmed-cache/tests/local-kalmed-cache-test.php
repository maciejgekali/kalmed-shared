<?php
/**
 * Plugin Name: Local – fake Site Tools for KAL-Med Cache
 * Description: LOCAL COPY ONLY. Points KAL-Med Cache's flush requests at the stand-in (tests/fake-site-tools.php) instead of the SiteGround server's socket.
 *
 * Copy to wp-content/mu-plugins/ for the time of the tests and remove it afterwards: with this
 * file in place and the stand-in not running, every flush waits about two seconds for a
 * connection. The name starts with "local-", which the sites' deploy scripts refuse to upload.
 * Without this file the plugin sends nothing on a local copy ("brak na tym serwerze"), which is
 * correct too.
 *
 * The port can be changed for one process with the environment variable KALMED_CACHE_TEST_PORT.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Safety: never on production.
$kalmed_cache_test_host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
if ( ! in_array( $kalmed_cache_test_host, [ 'localhost', '127.0.0.1' ], true ) ) {
	return;
}

add_filter(
	'kalmed_cache_socket',
	static function (): string {
		$port = (int) getenv( 'KALMED_CACHE_TEST_PORT' );
		return 'tcp://127.0.0.1:' . ( $port > 0 ? $port : 8097 );
	}
);
