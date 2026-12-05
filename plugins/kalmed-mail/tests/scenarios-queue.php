<?php
/**
 * Scenarios for what KAL-Med Mail 0.2.0 added: the retry queue, the hourly self-check and the
 * status address for a monitor. Against the local stand-in for Microsoft (mock-microsoft.js).
 *
 * Run inside a local WordPress, with the stand-in already listening:
 *
 *   node plugins/kalmed-mail/tests/mock-microsoft.js 8099
 *   wp eval-file <path to this file>
 *
 * Nothing is sent to Microsoft and nothing in the site's settings is changed: the connection
 * data come from a filter. The scenario empties the plugin's own queue, markers of lost messages,
 * queue state and planned work before and after itself, and puts the journal, the result of the
 * self-check and the token of the status address back. Do not run it on a site whose queue holds
 * real messages (it refuses when it finds any).
 *
 * No namespace and no declare() here: "wp eval-file" runs the file through eval().
 */

use Kalmed\Mail\Graph;
use Kalmed\Mail\Health;
use Kalmed\Mail\Log;
use Kalmed\Mail\Queue;
use Kalmed\Mail\Settings;
use Kalmed\Mail\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( 'local' !== wp_get_environment_type() ) {
	echo "Refused: these scenarios run only on a local site.\n";
	return;
}
if ( ! class_exists( Transport::class ) ) {
	require_once dirname( __DIR__ ) . '/kalmed-mail.php';
}
if ( Queue::waiting()['count'] > 0 ) {
	echo "Refused: the retry queue of this site holds messages. Send or remove them first.\n";
	return;
}

$mock = rtrim( (string) ( getenv( 'KALMED_MAIL_MOCK' ) ?: 'http://127.0.0.1:8099' ), '/' );
$dead = [ 'login' => 'http://127.0.0.1:9', 'graph' => 'http://127.0.0.1:9/v1.0' ]; // Nothing listens there.
$live = [ 'login' => $mock, 'graph' => $mock . '/v1.0' ];

$state = [
	'settings'  => [
		'enabled'      => true,
		'tenant_id'    => 'test-tenant',
		'client_id'    => '11111111-2222-3333-4444-555555555555',
		'from_email'   => 'reception@kalmed.co.uk',
		'secret_plain' => 'test-secret',
		'save_to_sent' => true,
		'retry_queue'  => true,
	],
	'endpoints' => $live,
	'failures'  => [],
	'max_bytes' => null,
	'hashes'    => [],
];

add_filter(
	'kalmed_mail_endpoints',
	static function () use ( &$state ): array {
		return $state['endpoints'];
	}
);
add_filter(
	'kalmed_mail_settings',
	static function ( array $settings ) use ( &$state ): array {
		return array_merge( $settings, $state['settings'] );
	},
	20
);
add_filter(
	'kalmed_mail_queue_max_bytes',
	static function ( $bytes ) use ( &$state ) {
		return $state['max_bytes'] ?? $bytes;
	}
);
add_filter(
	'kalmed_mail_status_token_hashes',
	static function ( array $hashes ) use ( &$state ): array {
		return array_merge( $hashes, $state['hashes'] );
	}
);
add_action(
	'wp_mail_failed',
	static function ( $error ) use ( &$state ): void {
		$state['failures'][] = $error->get_error_message();
	}
);

$probe = wp_remote_get( $mock . '/__requests', [ 'timeout' => 3 ] );
if ( is_wp_error( $probe ) ) {
	echo "The stand-in does not answer at $mock. Start it first: node mock-microsoft.js\n";
	return;
}

global $wpdb;

$saved = [
	Log::OPTION          => get_option( Log::OPTION, null ),
	Health::OPTION       => get_option( Health::OPTION, null ),
	Health::TOKEN_OPTION => get_option( Health::TOKEN_OPTION, null ),
];

/** Rows of the options table whose name starts with the prefix. */
$rows = static function ( string $prefix ) use ( $wpdb ): array {
	return array_map(
		'strval',
		(array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( $prefix ) . '%' ) )
	);
};
/** A clean slate: no waiting or lost messages, no pause, no lock, no plan, an empty journal, no cached token. */
$clean = static function () use ( $rows, $mock, &$state, $live ): void {
	foreach ( array_merge( $rows( Queue::PREFIX ), $rows( Queue::LOST_PREFIX ) ) as $name ) {
		delete_option( $name );
	}
	delete_option( Queue::STATE );
	delete_option( Queue::LOCK );
	delete_option( Log::OPTION );
	delete_option( Health::OPTION );
	delete_option( Health::TOKEN_OPTION );
	delete_transient( Queue::PAUSE );
	delete_transient( Graph::TOKEN_TRANSIENT );
	wp_clear_scheduled_hook( Queue::HOOK );
	wp_clear_scheduled_hook( Health::HOOK );
	wp_remote_post( $mock . '/__reset', [ 'timeout' => 5 ] );
	$state['endpoints']               = $live;
	$state['failures']                = [];
	$state['max_bytes']               = null;
	$state['hashes']                  = [];
	$state['settings']['enabled']     = true;
	$state['settings']['retry_queue'] = true;
	$state['settings']['secret_plain'] = 'test-secret';
};
/** Moves a waiting message back in time: its age is the time in the name of its row. */
$age = static function ( string $name, int $seconds ): string {
	$row     = get_option( $name );
	$older   = Queue::PREFIX . ( time() - $seconds ) . substr( $name, strlen( Queue::PREFIX ) + 10 );
	delete_option( $name );
	add_option( $older, $row, '', false );

	return $older;
};

$passed = 0;
$failed = 0;
$check  = static function ( string $what, bool $ok, string $details = '' ) use ( &$passed, &$failed ): void {
	if ( $ok ) {
		++$passed;
		echo "  ok    $what\n";
	} else {
		++$failed;
		echo "  FAIL  $what" . ( '' !== $details ? " — $details" : '' ) . "\n";
	}
};
$recorded = static function () use ( $mock ): array {
	$response = wp_remote_get( $mock . '/__requests', [ 'timeout' => 5 ] );

	return is_wp_error( $response ) ? [] : (array) json_decode( (string) wp_remote_retrieve_body( $response ), true );
};
/** Forgets the requests recorded so far, but not which "…-once" subjects the stand-in has already refused. */
$forget = static function () use ( $mock ): void {
	wp_remote_post( $mock . '/__reset?keep=markers', [ 'timeout' => 5 ] );
};
$mails  = static fn(): array => array_values( array_filter( $recorded(), static fn( $r ) => 'sendMail' === ( $r['kind'] ?? '' ) ) );
// The stand-in remembers "…-once" subjects for as long as it runs; the tag makes them new in every run of this file.
$tag  = ' #' . bin2hex( random_bytes( 3 ) );
$send = static function ( string $subject, string $to = 'pacjent@example.com' ) use ( &$state, $tag ): bool {
	$state['failures'] = [];

	return (bool) wp_mail( $to, $subject . $tag, '<p>Treść poufna: Zażółć gęślą jaźń, PESEL 00000000000.</p>', [ 'Content-Type: text/html; charset=UTF-8', 'Reply-To: Rejestracja <rejestracja@example.org>' ] );
};
// Under WP-CLI the REST server may have been started before this file loaded the plugin.
if ( ! isset( rest_get_server()->get_routes()[ Health::ROUTE ] ) ) {
	Health::routes();
}
$status = static function ( array $headers = [] ): \WP_REST_Response {
	$request = new \WP_REST_Request( 'GET', Health::ROUTE );
	foreach ( $headers as $name => $value ) {
		$request->set_header( $name, $value );
	}

	return rest_do_request( $request );
};

echo 'KAL-Med Mail ' . \Kalmed\Mail\VERSION . ": retry queue, self-check, status address\n";

// 1 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n1. Queue switched off: as in 0.1.0, and the loss is counted\n";
$clean();
$state['settings']['retry_queue'] = false;
$sent = $send( 'Bez kolejki [500]' );
$check( 'wp_mail() returns false', false === $sent );
$check( 'one attempt: a plain 500 is not a "try later" answer', 1 === count( $mails() ), (string) count( $mails() ) );
$check( 'nothing waits', 0 === Queue::waiting()['count'] );
$check( 'one message is counted as lost', 1 === Queue::lost()['last_24h'] && 1 === count( $rows( Queue::LOST_PREFIX ) ) );
$check( 'the journal says "failed", not "queued"', 1 === Log::counts()['failed'] && 0 === Log::counts()['queued'] );

// 2 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n2. Queue switched on, Microsoft answers 500: the message waits\n";
$clean();
$sent    = $send( 'Potwierdzenie wizyty [500-once]' );
$waiting = $rows( Queue::PREFIX );
$raw     = $waiting ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $waiting[0] ) ) : '';
$check( 'wp_mail() returns true', true === $sent, implode( ' | ', $state['failures'] ) );
$check( '"wp_mail_failed" did not fire', 0 === count( $state['failures'] ) );
$check( 'one attempt only: the page request does not wait for a second one', 1 === count( $mails() ), (string) count( $mails() ) );
$check( 'one message waits', 1 === count( $waiting ) && 1 === Queue::waiting()['count'] );
$check( 'the stored row shows no recipient, subject or body', '' !== $raw && ! str_contains( $raw, 'pacjent@example.com' ) && ! str_contains( $raw, 'Potwierdzenie' ) && ! str_contains( $raw, 'PESEL' ) && ! str_contains( $raw, 'rejestracja@example.org' ) );
$check( 'next to it: recipient count and domain only', str_contains( $raw, 'example.com' ) && 1 === (int) ( get_option( $waiting[0] )['recipients'] ?? 0 ) );
$check( 'the journal says "queued"; nothing is lost', 1 === Log::counts()['queued'] && 0 === Log::counts()['failed'] && 0 === Queue::lost()['kept'] );
$check( 'a run is planned in about two minutes', abs( (int) wp_next_scheduled( Queue::HOOK ) - ( time() + 120 ) ) <= 5 );
$check( 'new messages are paused after a failure of the service', Queue::paused() );

echo "\n3. While paused: the next message goes straight to the queue, Microsoft is not asked\n";
$forget();
$started = microtime( true );
$sent    = $send( 'Druga wiadomość' );
$check( 'wp_mail() returns true', true === $sent );
$check( 'no request was made', 0 === count( $recorded() ), (string) count( $recorded() ) );
$check( 'two messages wait', 2 === Queue::waiting()['count'] );
$check( 'it took under half a second', microtime( true ) - $started < 0.5 );

echo "\n4. The run: both are delivered, exactly as they were written\n";
$forget();
$result = Queue::run();
$got    = $mails();
$first  = [];
foreach ( $got as $one ) {
	if ( str_contains( (string) ( $one['message']['subject'] ?? '' ), 'Potwierdzenie wizyty' ) ) {
		$first = $one['message'];
	}
}
$check( 'the run reports two sent, none waiting', true === $result['ran'] && 2 === $result['sent'] && 0 === $result['waiting'] && 0 === $result['failed'] && 0 === $result['lost'], wp_json_encode( $result ) );
$check( 'Microsoft received both messages, each once, and accepted them', 2 === count( $got ) && [] !== $first && 202 === (int) $got[0]['status'] && 202 === (int) $got[1]['status'] );
$check( 'recipient, Reply-To, HTML body and "keep in Sent Items" are intact', 'pacjent@example.com' === ( $first['toRecipients'][0]['emailAddress']['address'] ?? '' ) && 'rejestracja@example.org' === ( $first['replyTo'][0]['emailAddress']['address'] ?? '' ) && 'HTML' === ( $first['body']['contentType'] ?? '' ) && str_contains( (string) ( $first['body']['content'] ?? '' ), 'Zażółć gęślą jaźń' ) && true === ( $got[0]['saveToSentItems'] ?? null ) );
$check( 'the queue is empty and no run is planned', 0 === count( $rows( Queue::PREFIX ) ) && false === wp_next_scheduled( Queue::HOOK ) );
$check( 'the pause is over', ! Queue::paused() );
$check( 'the journal: two accepted after a retry, two "queued" before them, nothing lost', 2 === Log::counts()['sent'] && ! empty( Log::last()['from_queue'] ) && 0 === Log::counts()['failed'] && 0 === Queue::lost()['kept'] );

// 5 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n5. Microsoft does not answer at all, for a long time\n";
$clean();
$state['endpoints'] = $dead;
$sent               = $send( 'Zamówienie nr 1' );
$check( 'wp_mail() returns true and the message waits', true === $sent && 1 === Queue::waiting()['count'] );
delete_transient( Queue::PAUSE );
$result = Queue::run();
$check( 'first run: still not accepted, still waiting', 0 === $result['sent'] && 1 === $result['failed'] && 1 === $result['waiting'] && 0 === $result['lost'], wp_json_encode( $result ) );
$check( 'the next run is planned later than the first one was: in about 5 minutes', abs( (int) wp_next_scheduled( Queue::HOOK ) - ( time() + 300 ) ) <= 5 && 1 === Queue::state()['failures'] );
$result = Queue::run();
$check( 'second failed run: next one in about 15 minutes', 2 === Queue::state()['failures'] && abs( Queue::state()['next'] - ( time() + 900 ) ) <= 5 );
$send( 'Zamówienie nr 2' );
$check( 'a message queued meanwhile does not bring the run forward', 2 === Queue::waiting()['count'] && abs( (int) wp_next_scheduled( Queue::HOOK ) - ( time() + 900 ) ) <= 5 );
// Two messages queued in the same second have no order between them, so the first one is found by its attempts.
$name = '';
foreach ( $rows( Queue::PREFIX ) as $candidate ) {
	if ( 2 === (int) ( get_option( $candidate )['tries'] ?? 0 ) ) {
		$name = $candidate;
	}
}
$check( 'the waiting message counts its attempts', '' !== $name );

echo "\n6. After a day the message is given up on, and that is counted\n";
$age( $name, DAY_IN_SECONDS + 60 );
$result = Queue::run();
$check( 'the run reports one lost, one still waiting', 1 === $result['lost'] && 1 === $result['waiting'], wp_json_encode( $result ) );
$check( 'one message is counted as lost', 1 === Queue::lost()['last_24h'] && abs( (int) Queue::lost()['last'] - time() ) <= 5 );
$check( 'the journal names it as lost after retrying', empty( Log::last()['ok'] ) && ! empty( Log::last()['from_queue'] ) && str_contains( (string) Log::last()['error'], 'przepadła' ) );

echo "\n7. Microsoft is back: a message that goes through brings the waiting ones forward\n";
$state['endpoints'] = $live;
delete_transient( Queue::PAUSE );
$sent = $send( 'Zamówienie nr 3' );
$check( 'the new message is accepted at once', true === $sent && 1 === count( $mails() ) );
$check( 'the planned run is brought forward to one minute from now', abs( (int) wp_next_scheduled( Queue::HOOK ) - ( time() + 60 ) ) <= 5 );
$result = Queue::run();
$check( 'the waiting message is delivered', 1 === $result['sent'] && 0 === $result['waiting'] && 2 === count( $mails() ) );

// 8 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n8. What is not queued, and what is\n";
$clean();
$sent = $send( 'Zła wiadomość [400]' );
$check( 'refused for its content (400): not queued, wp_mail() false, counted as lost', false === $sent && 0 === Queue::waiting()['count'] && 1 === Queue::lost()['kept'] );
$clean();
$state['max_bytes'] = 200;
$sent               = $send( 'Za duża na kolejkę [500]' );
$check( 'too large for the queue: not queued, wp_mail() false', false === $sent && 0 === Queue::waiting()['count'] && 1 === Queue::lost()['kept'] );
$clean();
$sent = $send( 'Brak prawa do skrzynki [403]' );
$check( 'no right to the mailbox (403): queued, the owner has a day to fix it', true === $sent && 1 === Queue::waiting()['count'] );
$check( 'and no pause: Microsoft answered, quickly', ! Queue::paused() );
$clean();
$state['settings']['secret_plain'] = 'wrong-secret';
$sent                               = $send( 'Wygasłe hasło aplikacji' );
$check( 'the application is refused (wrong or expired secret): queued', true === $sent && 1 === Queue::waiting()['count'] && 0 === count( $mails() ) );
$state['settings']['secret_plain'] = 'test-secret';
$result                             = Queue::run();
$check( 'after the secret is corrected the message goes out', 1 === $result['sent'] && 1 === count( $mails() ) );
$clean();
Transport::$force = true;
$sent             = $send( 'Wiadomość próbna [500]' );
Transport::$force = false;
$check( 'the test message of the settings screen: never queued, never counted as lost', false === $sent && 0 === Queue::waiting()['count'] && 0 === Queue::lost()['kept'] );

// 9 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n9. One message that keeps failing does not hold the others back\n";
$clean();
$send( 'Pechowa [500]' );
delete_transient( Queue::PAUSE );
$send( 'Zwykła [500-once]' );
delete_transient( Queue::PAUSE );
$forget();
$result = Queue::run();
$check( 'the second one is delivered, the first one still waits', 1 === $result['sent'] && 1 === $result['failed'] && 1 === $result['waiting'], wp_json_encode( $result ) );
$check( 'after a mixed run the next one comes in two minutes', abs( (int) wp_next_scheduled( Queue::HOOK ) - ( time() + 120 ) ) <= 5 && 0 === Queue::state()['failures'] );

echo "\n10. One run at a time\n";
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", Queue::LOCK, (string) time() ) );
$forget();
$result = Queue::run();
$check( 'a second run while one is in progress does nothing', false === $result['ran'] && 0 === count( $recorded() ) && 1 === $result['waiting'] );
$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() - 600 ) ], [ 'option_name' => Queue::LOCK ] );
$result = Queue::run();
$check( 'a lock left by a run that died ten minutes ago is taken over', true === $result['ran'] );
$check( 'the lock is released after the run', null === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Queue::LOCK ) ) );

echo "\n11. Sending switched off while a message waits\n";
$state['settings']['enabled'] = false;
$result                       = Queue::run();
$check( 'nothing is sent, the message keeps waiting, next look in an hour', 0 === $result['sent'] && 1 === $result['waiting'] && abs( Queue::state()['next'] - ( time() + 3600 ) ) <= 5, wp_json_encode( $result ) );
$age( $rows( Queue::PREFIX )[0], DAY_IN_SECONDS + 60 );
$result = Queue::run();
$check( 'after a day it is given up on', 1 === $result['lost'] && 0 === $result['waiting'] );

// 12 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n12. The hourly self-check\n";
$clean();
$result = Health::check();
$tokens = array_values( array_filter( $recorded(), static fn( $r ) => 'token' === ( $r['kind'] ?? '' ) ) );
$check( 'asks Microsoft for a fresh token and sends no message', true === $result['ok'] && 1 === count( $tokens ) && 0 === count( $mails() ) );
Health::check();
$check( 'every check asks again (the cached token is not trusted)', 2 === count( array_filter( $recorded(), static fn( $r ) => 'token' === ( $r['kind'] ?? '' ) ) ) );
$check( 'the result is kept', true === ( Health::last_check()['ok'] ?? null ) && abs( (int) Health::last_check()['time'] - time() ) <= 5 );
$state['settings']['secret_plain'] = 'wrong-secret';
$result                             = Health::check();
$check( 'a refused application is reported, with the reason', false === $result['ok'] && 401 === $result['status'] && str_contains( $result['error'], 'Hasło aplikacji' ) && 1 === $result['failures'] );
$check( 'after a failure the next check comes in ten minutes', abs( (int) wp_next_scheduled( Health::HOOK ) - ( time() + 600 ) ) <= 5 );
$result = Health::check();
$check( 'failures in a row are counted', 2 === $result['failures'] );
$state['settings']['secret_plain'] = 'test-secret';
$state['endpoints']                 = $dead;
$started                            = microtime( true );
$result                             = Health::check();
$check( 'no answer at all: tried twice before reporting a failure', false === $result['ok'] && 0 === $result['status'] && microtime( true ) - $started >= 3 );
$state['endpoints'] = $live;
$result             = Health::check();
$check( 'a good check clears the count', true === $result['ok'] && 0 === $result['failures'] );
$state['settings']['enabled'] = false;
$result                       = Health::check();
$check( 'with sending switched off the check is skipped and says so', null === $result['ok'] && null === Health::last_check()['ok'] );
$state['settings']['enabled'] = true;
wp_clear_scheduled_hook( Health::HOOK );
$send( 'Zwykła wiadomość' );
$check( 'sending a message keeps the hourly check planned', false !== wp_next_scheduled( Health::HOOK ) && 'hourly' === wp_get_schedule( Health::HOOK ) );
$state['endpoints'] = $dead;
$send( 'Czeka' );
$state['endpoints'] = $live;
update_option( Queue::STATE, [ 'failures' => 1, 'next' => time() - 10, 'last_run' => 0, 'last_sent' => 0 ], false );
wp_clear_scheduled_hook( Queue::HOOK );
Health::check();
$check( 'the check is the safety net of the queue: an overdue run is made', 0 === Queue::waiting()['count'] );

// 13 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n13. The status address\n";
$clean();
$answer = $status();
$check( 'without a configured token: 404', 404 === $answer->get_status() );
$token  = Health::create_token();
$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Health::TOKEN_OPTION ) );
$check( 'the site stores the SHA-256 of the token, not the token', 64 === strlen( $token ) && ! str_contains( $stored, $token ) && str_contains( $stored, hash( 'sha256', $token ) ) );
$check( 'no token: 403', 403 === $status()->get_status() );
$check( 'wrong token: 403', 403 === $status( [ 'X-Kalmed-Mail-Token' => str_repeat( 'a', 64 ) ] )->get_status() );
$answer = $status( [ 'X-Kalmed-Mail-Token' => $token ] );
$check( 'right token in X-Kalmed-Mail-Token: 200', 200 === $answer->get_status() );
$check( 'right token in "Authorization: Bearer": 200', 200 === $status( [ 'Authorization' => 'Bearer ' . $token ] )->get_status() );
$check( 'the answer must not be cached', str_contains( (string) ( $answer->get_headers()['Cache-Control'] ?? '' ), 'no-store' ) );
$other                    = bin2hex( random_bytes( 32 ) );
$state['hashes']          = [ hash( 'sha256', $other ) ];
$check( 'a token whose SHA-256 the site\'s code supplies is accepted too', 200 === $status( [ 'X-Kalmed-Mail-Token' => $other ] )->get_status() );
$state['hashes']          = [];
Health::remove_token();
$check( 'after the token is removed: 404 again', 404 === $status( [ 'X-Kalmed-Mail-Token' => $token ] )->get_status() );

$token = Health::create_token();
$send( 'Przyjęta' );
$state['endpoints'] = $dead;
$send( 'Czeka' );
$state['endpoints'] = $live;
$state['settings']['retry_queue'] = false;
$send( 'Przepadła [500]' );
$state['settings']['retry_queue'] = true;
Health::check();
$data = (array) $status( [ 'X-Kalmed-Mail-Token' => $token ] )->get_data();
$json = (string) wp_json_encode( $data );
$check( 'it reports: sending on, version, the time', true === $data['sending'] && true === $data['switched_on'] && \Kalmed\Mail\VERSION === $data['plugin'] && abs( $data['time'] - time() ) <= 5, $json );
$check( 'it reports the queue: one waiting, since when, the planned run', true === $data['queue']['enabled'] && 1 === $data['queue']['waiting'] && abs( (int) $data['queue']['oldest'] - time() ) <= 10 && (int) $data['queue']['next_run'] > time(), $json );
$check( 'it reports the lost message', 1 === $data['lost']['last_24h'] && abs( (int) $data['lost']['last'] - time() ) <= 10, $json );
$check( 'it reports the self-check', true === $data['check']['ok'] && abs( (int) $data['check']['time'] - time() ) <= 10 && (int) $data['check']['next'] > time(), $json );
$check( 'it reports the journal: one accepted, one lost, when', 1 === $data['journal']['accepted'] && 1 === $data['journal']['lost'] && abs( (int) $data['journal']['last_accepted'] - time() ) <= 10, $json );
$check( 'nothing personal: no address, no domain, no subject, no error text', ! str_contains( $json, '@' ) && ! str_contains( $json, 'example' ) && ! str_contains( $json, 'Przyj' ) && ! str_contains( $json, 'Microsoft' ) );

// Put things back.
$clean();
foreach ( $saved as $option => $value ) {
	if ( null !== $value ) {
		update_option( $option, $value, false );
	}
}

echo "\n" . ( 0 === $failed ? 'ALL PASSED' : 'FAILURES' ) . ": $passed ok, $failed failed\n";
