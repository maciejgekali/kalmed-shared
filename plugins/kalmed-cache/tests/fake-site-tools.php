<?php
/**
 * Stand-in for the Site Tools socket of a SiteGround server, for tests on a local copy
 * (command line only).
 *
 * Listens on 127.0.0.1, prints every flush request KAL-Med Cache sends and answers as if the
 * flush had worked. This shows which paths the site would flush in production after a given
 * action (saving a product, an order, a deploy).
 *
 *   php fake-site-tools.php                 port 8097, every request succeeds
 *   php fake-site-tools.php 8098 fail       every request fails
 *   php fake-site-tools.php 8099 fail-path  only targeted flushes fail (tests the fallback to a full flush)
 *
 * The plugin is pointed here by the "kalmed_cache_socket" filter (local-kalmed-cache-test.php).
 * Stop with Ctrl+C.
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$port = isset( $argv[1] ) ? (int) $argv[1] : 8097;
$mode = $argv[2] ?? 'ok';

$server = @stream_socket_server( 'tcp://127.0.0.1:' . $port, $error_code, $error_message );
if ( ! $server ) {
	fwrite( STDERR, "Could not open port {$port}: {$error_message}\n" );
	exit( 1 );
}
echo "Fake Site Tools listening on 127.0.0.1:{$port} (mode: {$mode}). Ctrl+C stops it.\n";

while ( true ) {
	$connection = @stream_socket_accept( $server, 3600 );
	if ( ! $connection ) {
		continue;
	}
	stream_set_timeout( $connection, 5 );
	$line    = (string) fgets( $connection, 32 * 1024 );
	$request = json_decode( $line, true );
	$path    = is_array( $request ) ? (string) ( $request['params']['path'] ?? '' ) : '';
	$host    = is_array( $request ) ? (string) ( $request['params']['id'] ?? '' ) : '';

	$fail = 'fail' === $mode || ( 'fail-path' === $mode && '/(.*)' !== $path );
	echo date( 'H:i:s' ) . '  ' . str_pad( $host, 24 ) . '  ' . str_pad( $path, 60 ) . ( '/(.*)' === $path ? '  [WHOLE SITE]' : '' ) . ( $fail ? '  -> error' : '' ) . "\n";

	fwrite( $connection, ( $fail ? '{"err_code":"E_TEST","message":"fake: forced error"}' : '{"json":1,"result":"ok"}' ) . "\n" );
	fclose( $connection );
}
