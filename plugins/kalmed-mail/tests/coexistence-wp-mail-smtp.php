<?php
/**
 * KAL-Med Mail next to WP Mail SMTP Pro with its "Microsoft 365 / Outlook" mailer (the shop's setup).
 *
 * Question answered: when both plugins are active, which one sends? Expected: with sending switched
 * on in KAL-Med Mail, every message goes through KAL-Med Mail and WP Mail SMTP sends nothing; with
 * sending switched off, WP Mail SMTP sends as before.
 *
 * Run inside a local copy of the site, with the stand-in already listening:
 *
 *   node plugins/kalmed-mail/tests/mock-microsoft.js 8099 info@apteka.kalmed.co.uk
 *   wp eval-file <path to this file>
 *
 * The second argument of the stand-in is the only mailbox it accepts; it must be the sender used below.
 *
 * Nothing reaches Microsoft, although a copy of a production database holds WP Mail SMTP's real
 * authorization:
 *   - WP Mail SMTP is given dummy credentials and a dummy, not yet expired token through its filters,
 *     so the real ones are never read and no token refresh is attempted;
 *   - its token address is pointed at the stand-in, in case a refresh happens anyway;
 *   - every request of the WordPress HTTP API to a host other than the stand-in is caught and
 *     answered locally with "202 Accepted" (WP Mail SMTP sends its Graph requests this way).
 * Nothing in the site's settings is changed. The journal and the cached token are put back.
 *
 * No namespace and no declare() here: "wp eval-file" runs the file through eval().
 */

use Kalmed\Mail\Graph;
use Kalmed\Mail\Log;
use Kalmed\Mail\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( 'local' !== wp_get_environment_type() ) {
	echo "Refused: this scenario runs only on a local site.\n";
	return;
}
if ( ! function_exists( 'wp_mail_smtp' ) ) {
	echo "WP Mail SMTP is not active on this site: nothing to check.\n";
	return;
}
if ( ! class_exists( Transport::class ) ) {
	require_once dirname( __DIR__ ) . '/kalmed-mail.php';
}

// Since 0.2.0 a message that fails is counted as lost and sending plans the hourly self-check.
// Messages failed here on purpose are not real losses: both are undone at the end.
$scenario_started   = time();
$health_was_planned = false !== wp_next_scheduled( \Kalmed\Mail\Health::HOOK );
$mock      = rtrim( (string) ( getenv( 'KALMED_MAIL_MOCK' ) ?: 'http://127.0.0.1:8099' ), '/' );
$mock_host = (string) wp_parse_url( $mock, PHP_URL_HOST );

$state = [
	'kalmed_on' => false,
	'endpoints' => [ 'login' => $mock, 'graph' => $mock . '/v1.0' ],
	'outside'   => [], // requests that would have left the machine
	'failures'  => [],
];

// 1. Safety net: no WordPress HTTP request leaves for a host other than the stand-in.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$state, $mock_host ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( $host === $mock_host ) {
			return $pre;
		}
		$state['outside'][] = [
			'method' => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
			'host'   => $host,
			'path'   => (string) wp_parse_url( (string) $url, PHP_URL_PATH ),
		];

		return [
			'headers'  => [],
			'body'     => '',
			'response' => [ 'code' => 202, 'message' => 'Accepted' ],
			'cookies'  => [],
			'filename' => null,
		];
	},
	PHP_INT_MAX,
	3
);

// 2. WP Mail SMTP: Outlook mailer with dummy credentials and a dummy token that has not expired.
$dummy_outlook = [
	'client_id'     => '00000000-0000-0000-0000-000000000000',
	'client_secret' => 'coexistence-test',
	'refresh_token' => 'coexistence-test',
	'access_token'  => [
		'token_type'    => 'Bearer',
		'scope'         => 'https://graph.microsoft.com/mail.send offline_access',
		'access_token'  => 'coexistence-test',
		'refresh_token' => 'coexistence-test',
		'expires'       => time() + 3600,
	],
	'user_details'  => [ 'display_name' => 'Coexistence Test', 'email' => 'test@example.invalid' ],
];
add_filter(
	'wp_mail_smtp_options_get',
	static function ( $value, $group, $key ) use ( $dummy_outlook ) {
		if ( 'mail' === $group && 'mailer' === $key ) {
			return 'outlook';
		}
		if ( 'outlook' === $group && array_key_exists( $key, $dummy_outlook ) ) {
			return $dummy_outlook[ $key ];
		}

		return $value;
	},
	PHP_INT_MAX,
	3
);
add_filter(
	'wp_mail_smtp_options_get_group',
	static function ( $options, $group ) use ( $dummy_outlook ) {
		return 'outlook' === $group ? array_merge( (array) $options, $dummy_outlook ) : $options;
	},
	PHP_INT_MAX,
	2
);
add_filter(
	'wp_mail_smtp_options_get_all',
	static function ( $options ) use ( $dummy_outlook ) {
		$options                    = (array) $options;
		$options['mail']['mailer']  = 'outlook';
		$options['outlook']         = array_merge( (array) ( $options['outlook'] ?? [] ), $dummy_outlook );

		return $options;
	},
	PHP_INT_MAX
);
add_filter( 'wp_mail_smtp_pro_providers_outlook_auth_access_token_url', static fn(): string => $mock . '/common/oauth2/v2.0/token', PHP_INT_MAX );

// 3. KAL-Med Mail: connection data from a filter, switched on and off by the scenario.
add_filter(
	'kalmed_mail_settings',
	static function ( array $settings ) use ( &$state ): array {
		return array_merge(
			$settings,
			[
				'enabled'      => $state['kalmed_on'],
				'tenant_id'    => 'test-tenant',
				'client_id'    => '11111111-2222-3333-4444-555555555555',
				'from_email'   => 'info@apteka.kalmed.co.uk',
				'secret_plain' => 'test-secret',
				'save_to_sent' => true,
			]
		);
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
$of_kind = static fn( array $requests, string $kind ): array => array_values( array_filter( $requests, static fn( $r ) => ( $r['kind'] ?? '' ) === $kind ) );
$reset   = static function () use ( $mock, &$state ): void {
	wp_remote_post( $mock . '/__reset', [ 'timeout' => 5 ] );
	$state['outside']  = [];
	$state['failures'] = [];
};
$graph_calls = static fn( array $outside ): array => array_values( array_filter( $outside, static fn( $r ) => 'graph.microsoft.com' === $r['host'] && 'POST' === $r['method'] ) );
$describe    = static fn( array $outside ): string => implode( ', ', array_map( static fn( $r ) => $r['method'] . ' ' . $r['host'] . $r['path'], $outside ) ) ?: 'none';

// A fresh PHPMailer object for each case, the way a new page request starts: WP Mail SMTP puts its own in place.
$fresh_request = static function (): void {
	wp_mail_smtp()->replace_phpmailer();
};
$send = static fn(): bool => (bool) wp_mail(
	'klient@example.com',
	'Zamówienie nr 12345 – próba współistnienia',
	'<p>Dziękujemy za zamówienie. Zażółć gęślą jaźń.</p>',
	[ 'Content-Type: text/html; charset=UTF-8' ]
);

$probe = wp_remote_get( $mock . '/__requests', [ 'timeout' => 3 ] );
if ( is_wp_error( $probe ) ) {
	echo "The stand-in does not answer at $mock. Start it first: node mock-microsoft.js\n";
	return;
}

global $phpmailer, $wpdb;
$wpms_log_table = $wpdb->prefix . 'wpmailsmtp_emails_log';
$wpms_log_count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$wpms_log_table`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

echo 'KAL-Med Mail ' . \Kalmed\Mail\VERSION . ' next to WP Mail SMTP ' . ( defined( 'WPMS_PLUGIN_VER' ) ? WPMS_PLUGIN_VER : '?' ) . " (Outlook mailer, dummy credentials)\n\n";

// A ─────────────────────────────────────────────────────────────────────────────────────────
echo "A. KAL-Med Mail switched off: WP Mail SMTP sends as before\n";
$reset();
$state['kalmed_on'] = false;
$fresh_request();
$before = $wpms_log_count();
$sent   = $send();
$calls  = $graph_calls( $state['outside'] );
$check( 'wp_mail() returns true', true === $sent, implode( ' | ', $state['failures'] ) );
$check( 'WP Mail SMTP made one sendMail request to Microsoft Graph (caught locally)', 1 === count( $calls ) && str_ends_with( $calls[0]['path'], '/sendMail' ), $describe( $state['outside'] ) );
$check( 'KAL-Med Mail sent nothing', 0 === count( $of_kind( $recorded(), 'sendMail' ) ) );
$check( 'the mailer object is still WP Mail SMTP\'s', ! ( $phpmailer instanceof \Kalmed\Mail\Graph_Mailer ) && $phpmailer instanceof \WPMailSMTP\MailCatcherInterface );
$check( 'WP Mail SMTP wrote the message to its own log', $wpms_log_count() === $before + 1 );

// B ─────────────────────────────────────────────────────────────────────────────────────────
echo "\nB. KAL-Med Mail switched on: it sends, WP Mail SMTP stays silent\n";
$reset();
$state['kalmed_on'] = true;
$fresh_request();
$before = $wpms_log_count();
$sent   = $send();
$mails  = $of_kind( $recorded(), 'sendMail' );
$check( 'wp_mail() returns true', true === $sent, implode( ' | ', $state['failures'] ) );
$check( 'KAL-Med Mail made one sendMail request, from the shop\'s mailbox', 1 === count( $mails ) && 'info@apteka.kalmed.co.uk' === ( $mails[0]['mailbox'] ?? '' ) );
$check( 'the message is kept in Sent Items', true === ( $mails[0]['saveToSentItems'] ?? null ) );
$check( 'WP Mail SMTP made no request to Microsoft Graph', 0 === count( $graph_calls( $state['outside'] ) ), $describe( $state['outside'] ) );
$check( 'nothing else tried to leave the machine', 0 === count( $state['outside'] ), $describe( $state['outside'] ) );
$check( 'the message was sent once, not twice', 1 === count( $mails ) && 0 === count( $graph_calls( $state['outside'] ) ) );
$wpms_logged = $wpms_log_count() - $before;
echo '  note  rows added to WP Mail SMTP\'s own log: ' . $wpms_logged . "\n";

// C ─────────────────────────────────────────────────────────────────────────────────────────
echo "\nC. KAL-Med Mail switched on, Microsoft unreachable: no silent second route through WP Mail SMTP\n";
$reset();
$state['kalmed_on'] = true;
$state['endpoints'] = [ 'login' => 'http://127.0.0.1:9', 'graph' => 'http://127.0.0.1:9/v1.0' ];
delete_transient( Graph::TOKEN_TRANSIENT );
$fresh_request();
$sent = $send();
$check( 'wp_mail() returns false', false === $sent );
$check( 'the failure is reported through wp_mail_failed', 1 === count( $state['failures'] ), implode( ' | ', $state['failures'] ) );
$check( 'WP Mail SMTP did not send the message by its own route', 0 === count( $graph_calls( $state['outside'] ) ), $describe( $state['outside'] ) );
$state['endpoints'] = [ 'login' => $mock, 'graph' => $mock . '/v1.0' ];

// D ─────────────────────────────────────────────────────────────────────────────────────────
echo "\nD. Switched off again: WP Mail SMTP takes over on the next request\n";
$reset();
$state['kalmed_on'] = false;
$fresh_request();
$sent  = $send();
$calls = $graph_calls( $state['outside'] );
$check( 'wp_mail() returns true', true === $sent, implode( ' | ', $state['failures'] ) );
$check( 'WP Mail SMTP sent it', 1 === count( $calls ), $describe( $state['outside'] ) );
$check( 'KAL-Med Mail sent nothing', 0 === count( $of_kind( $recorded(), 'sendMail' ) ) );

// Put things back.
foreach ( (array) $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", $GLOBALS['wpdb']->esc_like( \Kalmed\Mail\Queue::LOST_PREFIX ) . '%' ) ) as $scenario_marker ) {
	if ( (int) substr( (string) $scenario_marker, strlen( \Kalmed\Mail\Queue::LOST_PREFIX ), 10 ) >= $scenario_started ) {
		delete_option( (string) $scenario_marker );
	}
}
if ( ! $health_was_planned ) {
	wp_clear_scheduled_hook( \Kalmed\Mail\Health::HOOK );
}
if ( null === $saved_log ) {
	delete_option( Log::OPTION );
} else {
	update_option( Log::OPTION, $saved_log, false );
}
delete_transient( Graph::TOKEN_TRANSIENT );
$state['kalmed_on'] = false;

echo "\n" . ( 0 === $failed ? 'ALL PASSED' : 'FAILURES' ) . ": $passed ok, $failed failed\n";
echo "Rows this scenario added to WP Mail SMTP's log stay there (test subject: \"próba współistnienia\").\n";
