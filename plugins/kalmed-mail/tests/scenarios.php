<?php
/**
 * Scenarios for KAL-Med Mail against the local stand-in for Microsoft (mock-microsoft.js).
 *
 * Run inside a local WordPress, with the stand-in already listening:
 *
 *   node plugins/kalmed-mail/tests/mock-microsoft.js 8099
 *   wp eval-file <path to this file>
 *
 * Nothing is sent to Microsoft and nothing in the site's settings is changed: the connection
 * data come from a filter, and the journal and the cached token are put back at the end.
 * The plugin does not have to be active; the file loads it when it is not.
 *
 * No namespace and no declare() here: "wp eval-file" runs the file through eval().
 */

use Kalmed\Mail\Graph;
use Kalmed\Mail\Log;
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

// Since 0.2.0 a message that fails is counted as lost and sending plans the hourly self-check.
// Messages failed here on purpose are not real losses: both are undone at the end.
$scenario_started   = time();
$health_was_planned = false !== wp_next_scheduled( \Kalmed\Mail\Health::HOOK );
$mock = rtrim( (string) ( getenv( 'KALMED_MAIL_MOCK' ) ?: 'http://127.0.0.1:8099' ), '/' );

$state = [
	'settings'  => [
		'enabled'      => true,
		'tenant_id'    => 'test-tenant',
		'client_id'    => '11111111-2222-3333-4444-555555555555',
		'from_email'   => 'reception@kalmed.co.uk',
		'secret_plain' => 'test-secret',
		'save_to_sent' => false,
	],
	'endpoints' => [ 'login' => $mock, 'graph' => $mock . '/v1.0' ],
	'failures'  => [],
];

add_filter(
	'kalmed_mail_settings',
	static function ( array $settings ) use ( &$state ): array {
		return array_merge( $settings, $state['settings'] );
	}
);
add_filter(
	'kalmed_mail_endpoints',
	static function () use ( &$state ): array {
		return $state['endpoints'];
	}
);
add_action(
	'wp_mail_failed',
	static function ( $error ) use ( &$state ): void {
		$state['failures'][] = $error->get_error_message();
	}
);

$saved_log = get_option( Log::OPTION, null );
delete_option( Log::OPTION );
delete_transient( Graph::TOKEN_TRANSIENT );

$passed = 0;
$failed = 0;

$check = static function ( string $what, bool $ok, string $details = '' ) use ( &$passed, &$failed ): void {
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
$reset = static function () use ( $mock, &$state ): void {
	wp_remote_post( $mock . '/__reset', [ 'timeout' => 5 ] );
	$state['failures'] = [];
};
$of_kind = static fn( array $requests, string $kind ): array => array_values( array_filter( $requests, static fn( $r ) => ( $r['kind'] ?? '' ) === $kind ) );

$probe = wp_remote_get( $mock . '/__requests', [ 'timeout' => 3 ] );
if ( is_wp_error( $probe ) ) {
	echo "The stand-in does not answer at $mock. Start it first: node mock-microsoft.js\n";
	return;
}

echo "KAL-Med Mail " . \Kalmed\Mail\VERSION . " — scenarios against $mock\n\n";

// 1 ─────────────────────────────────────────────────────────────────────────────────────────
echo "1. Plain message with Reply-To, as a contact form sends it\n";
$reset();
$sent = wp_mail(
	'rejestracja@kalmed.co.uk',
	'Zapytanie ze strony: Żółć gęślą jaźń',
	"Imię: Jan Kowalski\nWiadomość: Dzień dobry, proszę o kontakt.",
	[ 'From: KAL-Med <rejestracja@kalmed.co.uk>', 'Reply-To: Jan Kowalski <jan@example.com>' ]
);
$all   = $recorded();
$mails = $of_kind( $all, 'sendMail' );
$msg   = $mails[0]['message'] ?? [];
$check( 'wp_mail() returns true', true === $sent );
$check( 'one token request, with the documented form fields', 1 === count( $of_kind( $all, 'token' ) ) && 'https://graph.microsoft.com/.default' === ( $of_kind( $all, 'token' )[0]['scope'] ?? '' ) && 'client_credentials' === ( $of_kind( $all, 'token' )[0]['grant_type'] ?? '' ) );
$check( 'one sendMail request, sent as JSON', 1 === count( $mails ) && str_starts_with( (string) ( $mails[0]['contentType'] ?? '' ), 'application/json' ) );
$check( 'sent from the configured mailbox, not from the address the form asked for', 'reception@kalmed.co.uk' === ( $mails[0]['mailbox'] ?? '' ) && 'reception@kalmed.co.uk' === ( $msg['from']['emailAddress']['address'] ?? '' ) );
$check( 'display name of the sender kept', 'KAL-Med' === ( $msg['from']['emailAddress']['name'] ?? '' ) );
$check( 'subject with Polish letters intact', 'Zapytanie ze strony: Żółć gęślą jaźń' === ( $msg['subject'] ?? '' ) );
$check( 'plain text body', 'Text' === ( $msg['body']['contentType'] ?? '' ) && str_contains( (string) ( $msg['body']['content'] ?? '' ), 'Dzień dobry' ) );
$check( 'recipient', 'rejestracja@kalmed.co.uk' === ( $msg['toRecipients'][0]['emailAddress']['address'] ?? '' ) && 1 === count( $msg['toRecipients'] ?? [] ) );
$check( 'Reply-To with name', 'jan@example.com' === ( $msg['replyTo'][0]['emailAddress']['address'] ?? '' ) && 'Jan Kowalski' === ( $msg['replyTo'][0]['emailAddress']['name'] ?? '' ) );
$check( 'no copy in Sent Items by default', false === ( $mails[0]['saveToSentItems'] ?? null ) );

// 2 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n2. HTML message with Cc and Bcc; the token is reused\n";
$reset();
$state['settings']['save_to_sent'] = true;
$sent  = wp_mail(
	[ 'a@example.com', 'B Person <b@example.com>' ],
	'Potwierdzenie zamówienia',
	'<p>Dziękujemy za <strong>zamówienie</strong>.</p>',
	[ 'Content-Type: text/html; charset=UTF-8', 'Cc: c@example.com', 'Bcc: d@example.com' ]
);
$state['settings']['save_to_sent'] = false;
$all   = $recorded();
$mails = $of_kind( $all, 'sendMail' );
$msg   = $mails[0]['message'] ?? [];
$check( 'wp_mail() returns true', true === $sent );
$check( 'no new token request', 0 === count( $of_kind( $all, 'token' ) ) );
$check( 'HTML body', 'HTML' === ( $msg['body']['contentType'] ?? '' ) && str_contains( (string) ( $msg['body']['content'] ?? '' ), '<strong>zamówienie</strong>' ) );
$check( 'two recipients, the second with its name', 2 === count( $msg['toRecipients'] ?? [] ) && 'B Person' === ( $msg['toRecipients'][1]['emailAddress']['name'] ?? '' ) );
$check( 'Cc and Bcc', 'c@example.com' === ( $msg['ccRecipients'][0]['emailAddress']['address'] ?? '' ) && 'd@example.com' === ( $msg['bccRecipients'][0]['emailAddress']['address'] ?? '' ) );
$check( 'copy in Sent Items when the setting is on', true === ( $mails[0]['saveToSentItems'] ?? null ) );

// 3 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n3. Attachments: a 300 KB file and a 5 MB file (a scan from the patient form)\n";
$reset();
$small = wp_tempnam( 'kalmed-mail-small' );
$large = wp_tempnam( 'kalmed-mail-large' );
file_put_contents( $small, random_bytes( 300 * 1024 ) );
file_put_contents( $large, random_bytes( 5 * 1024 * 1024 ) );
$sent  = wp_mail( 'rejestracja@kalmed.co.uk', 'Formularz z załącznikami', 'W załączeniu.', [], [ 'skan.jpg' => $small, 'dokument.pdf' => $large ] );
$mails = $of_kind( $recorded(), 'sendMail' );
$files = $mails[0]['message']['attachments'] ?? [];
$check( 'wp_mail() returns true', true === $sent );
$check( 'two attachments with their names', 2 === count( $files ) && 'skan.jpg' === ( $files[0]['name'] ?? '' ) && 'dokument.pdf' === ( $files[1]['name'] ?? '' ) );
$check( 'content arrives unchanged (size and checksum)', ( $files[0]['sha256'] ?? '' ) === hash_file( 'sha256', $small ) && ( $files[1]['sha256'] ?? '' ) === hash_file( 'sha256', $large ) && 5 * 1024 * 1024 === ( $files[1]['size'] ?? 0 ) );
$check( 'marked as file attachments', '#microsoft.graph.fileAttachment' === ( $files[0]['@odata.type'] ?? '' ) );
unlink( $small );
unlink( $large );

// 4 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n4. The cached token is refused once (expired): a new one is fetched and the message goes out\n";
$reset();
$sent  = wp_mail( 'rejestracja@kalmed.co.uk', 'Test [revoke-token]', 'x' );
$all   = $recorded();
$mails = $of_kind( $all, 'sendMail' );
$check( 'wp_mail() returns true', true === $sent );
$check( 'refused, then accepted', 2 === count( $mails ) && 401 === ( $mails[0]['status'] ?? 0 ) && 202 === ( $mails[1]['status'] ?? 0 ) );
$check( 'exactly one new token in between', 1 === count( $of_kind( $all, 'token' ) ) && ( $mails[0]['token'] ?? '' ) !== ( $mails[1]['token'] ?? '' ) );

// 5 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n5. \"Try later\" (429 with Retry-After): one more attempt after the wait\n";
$reset();
$started = microtime( true );
$sent    = wp_mail( 'rejestracja@kalmed.co.uk', 'Test [429-once]', 'x' );
$waited  = microtime( true ) - $started;
$mails   = $of_kind( $recorded(), 'sendMail' );
$check( 'wp_mail() returns true', true === $sent );
$check( 'throttled, then accepted, after waiting about a second', 2 === count( $mails ) && 429 === ( $mails[0]['status'] ?? 0 ) && 202 === ( $mails[1]['status'] ?? 0 ) && $waited >= 0.9 && $waited < 5 );

// 6 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n6. An error on Microsoft's side (500): the message fails loudly and is not sent twice\n";
$reset();
$sent  = wp_mail( 'rejestracja@kalmed.co.uk', 'Test [500]', 'x' );
$mails = $of_kind( $recorded(), 'sendMail' );
$check( 'wp_mail() returns false', false === $sent );
$check( 'one request only', 1 === count( $mails ) );
$check( '"wp_mail_failed" fired with the status in the message', 1 === count( $state['failures'] ) && str_contains( $state['failures'][0], 'HTTP 500' ) );
$check( 'journal shows the failure', false === ( Log::last()['ok'] ?? null ) && 500 === ( Log::last()['status'] ?? 0 ) );

// 7 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n7. The application may not send from this mailbox (403)\n";
$reset();
$state['settings']['from_email'] = 'rejestracja@kalmed.co.uk';
$sent  = wp_mail( 'someone@example.com', 'Wiadomość z innej skrzynki', 'x' );
$state['settings']['from_email'] = 'reception@kalmed.co.uk';
$mails = $of_kind( $recorded(), 'sendMail' );
$check( 'wp_mail() returns false', false === $sent );
$check( 'the request named the other mailbox and was refused', 'rejestracja@kalmed.co.uk' === ( $mails[0]['mailbox'] ?? '' ) && 403 === ( $mails[0]['status'] ?? 0 ) );
$check( 'the reason points at the permission', str_contains( $state['failures'][0] ?? '', 'nie ma prawa' ) && str_contains( $state['failures'][0] ?? '', 'ErrorAccessDenied' ) );

// 8 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n8. Wrong application secret: no message is attempted\n";
$reset();
delete_transient( Graph::TOKEN_TRANSIENT );
$state['settings']['secret_plain'] = 'wrong-secret';
$sent = wp_mail( 'rejestracja@kalmed.co.uk', 'Wiadomość ze złym hasłem', 'x' );
$state['settings']['secret_plain'] = 'test-secret';
$all  = $recorded();
$check( 'wp_mail() returns false', false === $sent );
$check( 'the token was refused and sendMail was never called', 1 === count( $of_kind( $all, 'token' ) ) && 0 === count( $of_kind( $all, 'sendMail' ) ) );
$check( 'the reason names the secret, without the trace lines', str_contains( $state['failures'][0] ?? '', 'Hasło aplikacji jest niepoprawne' ) && ! str_contains( $state['failures'][0] ?? '', 'Trace ID' ) );
$check( 'a refused token is not cached', false === get_transient( Graph::TOKEN_TRANSIENT ) );

// 9 ─────────────────────────────────────────────────────────────────────────────────────────
echo "\n9. Unknown tenant\n";
$reset();
$state['settings']['tenant_id'] = 'no-such-tenant';
$sent = wp_mail( 'rejestracja@kalmed.co.uk', 'Wiadomość do nieznanego katalogu', 'x' );
$state['settings']['tenant_id'] = 'test-tenant';
$check( 'wp_mail() returns false with a hint about the tenant ID', false === $sent && str_contains( $state['failures'][0] ?? '', 'tenant ID' ) );

// 10 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n10. Microsoft does not answer at all\n";
$reset();
$state['endpoints'] = [ 'login' => 'http://127.0.0.1:9', 'graph' => 'http://127.0.0.1:9/v1.0' ];
$sent               = wp_mail( 'rejestracja@kalmed.co.uk', 'Wiadomość bez połączenia', 'x' );
$state['endpoints'] = [ 'login' => $mock, 'graph' => $mock . '/v1.0' ];
$check( 'wp_mail() returns false and says there is no connection', false === $sent && str_contains( $state['failures'][0] ?? '', 'Brak połączenia' ) );

// 11 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n11. Sending switched off: the message takes the site's usual route\n";
$reset();
$state['settings']['enabled'] = false;
$sent = wp_mail( 'rejestracja@kalmed.co.uk', 'KAL-Med Mail scenario 11 (usual route)', 'x' );
$state['settings']['enabled'] = true;
$check( 'the stand-in was not contacted', 0 === count( $recorded() ) );
$check( 'wp_mail() still works (local Mailpit)', true === $sent, 'Mailpit may be stopped' );

// 12 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n12. Settings: the secret and the copy of a database\n";
$box = Settings::encrypt( 'Sekret~z.Entra_123' );
$check( 'the secret survives encryption and is not stored in plain text', 'Sekret~z.Entra_123' === Settings::decrypt( $box ) && ! str_contains( (string) base64_decode( $box ), 'Sekret' ) );
$check( 'a damaged or foreign value reads as empty', '' === Settings::decrypt( 'not-a-box' ) && '' === Settings::decrypt( base64_encode( random_bytes( 80 ) ) ) );
unset( $state['settings']['secret_plain'] );
$state['settings']['secret_box'] = $box;
$state['settings']['site_hash']  = hash( 'sha256', 'kalmed.co.uk' );
$check( 'settings saved for another site address are refused', null !== Settings::problem() && ! Settings::active() && str_contains( (string) Settings::problem(), 'innego adresu strony' ) );
$state['settings']['site_hash'] = Settings::site_hash();
$check( 'the same settings saved for this site are accepted', null === Settings::problem() && Settings::active() );
$state['settings']['secret_box'] = base64_encode( random_bytes( 80 ) );
$check( 'a secret encrypted with other keys is reported as unreadable', str_contains( (string) Settings::problem(), 'nie da się odczytać' ) );
$state['settings']['from_email'] = '';
$check( 'a missing sender mailbox is reported', str_contains( (string) Settings::problem(), 'skrzynki nadawczej' ) );
$state['settings']['from_email']   = 'reception@kalmed.co.uk';
$state['settings']['secret_plain'] = 'test-secret';

// 13 ────────────────────────────────────────────────────────────────────────────────────────
echo "\n13. The journal keeps no personal data\n";
$journal = wp_json_encode( Log::entries() );
$check( 'entries were written', count( Log::entries() ) >= 10 );
$check( 'no subject, no body text, no full address', ! str_contains( $journal, 'Zapytanie' ) && ! str_contains( $journal, 'Kowalski' ) && ! str_contains( $journal, 'jan@' ) && ! str_contains( $journal, 'rejestracja@' ) );
$check( 'recipient domains are kept', str_contains( $journal, 'kalmed.co.uk' ) && str_contains( $journal, 'example.com' ) );

// Put the site back as it was.
foreach ( (array) $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", $GLOBALS['wpdb']->esc_like( \Kalmed\Mail\Queue::LOST_PREFIX ) . '%' ) ) as $scenario_marker ) {
	if ( (int) substr( (string) $scenario_marker, strlen( \Kalmed\Mail\Queue::LOST_PREFIX ), 10 ) >= $scenario_started ) {
		delete_option( (string) $scenario_marker );
	}
}
if ( ! $health_was_planned ) {
	wp_clear_scheduled_hook( \Kalmed\Mail\Health::HOOK );
}
delete_transient( Graph::TOKEN_TRANSIENT );
if ( null === $saved_log ) {
	delete_option( Log::OPTION );
} else {
	update_option( Log::OPTION, $saved_log, false );
}
$reset();

echo "\n" . ( 0 === $failed ? "ALL PASSED" : "FAILED" ) . ": $passed ok, $failed failed\n";
