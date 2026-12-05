<?php
/**
 * Every enabled WooCommerce e-mail, and the shop's own messages, sent through KAL-Med Mail.
 *
 * The transport is the same for all of them, so this looks for the unusual: a header, an encoding,
 * an attachment or a sender that one e-mail type sets and the others do not. For each message that
 * WordPress hands to wp_mail() the stand-in must receive exactly one accepted "sendMail" with the
 * same subject, an HTML body, at least one recipient and the mailbox as the sender.
 *
 * Run inside a local copy of a WooCommerce site, with the stand-in accepting that site's mailbox:
 *
 *   node plugins/kalmed-mail/tests/mock-microsoft.js 8099 info@apteka.kalmed.co.uk
 *   wp eval-file <path to this file>
 *
 * Real orders and accounts of the local database copy are used as material, so real addresses are
 * in the messages. They go to the stand-in on 127.0.0.1 only: every request of the WordPress HTTP
 * API to another host is caught and answered locally. Nothing personal is printed: counts and sizes.
 * Side effects stay in the local database (order notes, "e-mail sent" marks).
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
if ( ! function_exists( 'WC' ) ) {
	echo "WooCommerce is not active on this site: nothing to check.\n";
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
$mailbox   = (string) ( getenv( 'KALMED_MAIL_MAILBOX' ) ?: 'info@apteka.kalmed.co.uk' );

$state = [
	'outside'  => [], // requests that would have left the machine
	'handed'   => [], // what WordPress handed to wp_mail()
	'failures' => [],
];

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$state, $mock_host ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( $host === $mock_host ) {
			return $pre;
		}
		$state['outside'][] = strtoupper( (string) ( $args['method'] ?? 'GET' ) ) . ' ' . $host;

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
add_filter(
	'kalmed_mail_settings',
	static fn( array $settings ): array => array_merge(
		$settings,
		[
			'enabled'      => true,
			'tenant_id'    => 'test-tenant',
			'client_id'    => '11111111-2222-3333-4444-555555555555',
			'from_email'   => $mailbox,
			'secret_plain' => 'test-secret',
			'save_to_sent' => true,
		]
	)
);
add_filter( 'kalmed_mail_endpoints', static fn(): array => [ 'login' => $mock, 'graph' => $mock . '/v1.0' ] );
add_filter(
	'wp_mail',
	static function ( $atts ) use ( &$state ) {
		$state['handed'][] = [
			'subject'     => (string) ( $atts['subject'] ?? '' ),
			// WooCommerce's WC_Emails::send() passes an empty string when there is nothing to attach.
			'attachments' => count( array_filter( (array) ( $atts['attachments'] ?? [] ) ) ),
		];

		return $atts;
	},
	PHP_INT_MAX
);
add_action(
	'wp_mail_failed',
	static function ( $error ) use ( &$state ): void {
		$state['failures'][] = $error->get_error_message();
	}
);
// WooCommerce sends "new order" once per order; the material here is orders that already had theirs.
add_filter( 'woocommerce_new_order_email_allows_resend', '__return_true' );

$probe = wp_remote_get( $mock . '/__requests', [ 'timeout' => 3 ] );
if ( is_wp_error( $probe ) ) {
	echo "The stand-in does not answer at $mock. Start it first: node mock-microsoft.js 8099 $mailbox\n";
	return;
}

$saved_log = get_option( Log::OPTION, null );
delete_transient( Graph::TOKEN_TRANSIENT );

$passed  = 0;
$failed  = 0;
$skipped = [];

/**
 * Runs one e-mail and compares what WordPress handed over with what the stand-in received.
 */
$run = static function ( string $label, callable $trigger, string $body_type = 'HTML' ) use ( &$state, &$passed, &$failed, &$skipped, $mock, $mailbox ): void {
	wp_remote_post( $mock . '/__reset', [ 'timeout' => 5 ] );
	$state['outside']  = [];
	$state['handed']   = [];
	$state['failures'] = [];

	try {
		$trigger();
	} catch ( \Throwable $e ) {
		++$failed;
		echo '  FAIL  ' . str_pad( $label, 44 ) . 'error: ' . get_class( $e ) . ': ' . $e->getMessage() . "\n";
		return;
	}

	if ( ! $state['handed'] ) {
		$skipped[] = $label;
		echo '  skip  ' . str_pad( $label, 44 ) . "WordPress sent nothing (the e-mail decided not to go out)\n";
		return;
	}

	$response = wp_remote_get( $mock . '/__requests', [ 'timeout' => 5 ] );
	$all      = is_wp_error( $response ) ? [] : (array) json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$mails    = array_values( array_filter( $all, static fn( $r ) => 'sendMail' === ( $r['kind'] ?? '' ) ) );

	$problems = [];
	if ( count( $mails ) !== count( $state['handed'] ) ) {
		$problems[] = count( $state['handed'] ) . ' handed to wp_mail(), ' . count( $mails ) . ' received';
	}
	if ( $state['failures'] ) {
		$problems[] = 'wp_mail_failed: ' . implode( ' | ', $state['failures'] );
	}
	if ( $state['outside'] ) {
		$problems[] = 'requests to other hosts: ' . implode( ', ', array_unique( $state['outside'] ) );
	}

	$bytes       = 0;
	$recipients  = 0;
	$reply_to    = 0;
	$attachments = 0;
	foreach ( $mails as $i => $mail ) {
		$message = (array) ( $mail['message'] ?? [] );
		$body    = (string) ( $message['body']['content'] ?? '' );
		$handed  = $state['handed'][ $i ] ?? [ 'subject' => '', 'attachments' => 0 ];
		$sent_at = count( (array) ( $message['attachments'] ?? [] ) );

		if ( 202 !== (int) ( $mail['status'] ?? 0 ) ) {
			$problems[] = 'answer ' . ( $mail['status'] ?? '?' );
		}
		if ( strtolower( (string) ( $mail['mailbox'] ?? '' ) ) !== strtolower( $mailbox ) ) {
			$problems[] = 'sent from another mailbox';
		}
		if ( isset( $message['from'] ) && strtolower( (string) ( $message['from']['emailAddress']['address'] ?? '' ) ) !== strtolower( $mailbox ) ) {
			$problems[] = 'the "from" address is not the mailbox';
		}
		if ( true !== ( $mail['saveToSentItems'] ?? null ) ) {
			$problems[] = 'not kept in Sent Items';
		}
		if ( '' === trim( (string) ( $message['subject'] ?? '' ) ) ) {
			$problems[] = 'empty subject';
		}
		// WordPress decodes entities in the subject on the way; compare what a reader would see.
		$seen   = static fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( $seen( (string) ( $message['subject'] ?? '' ) ) !== $seen( $handed['subject'] ) ) {
			$problems[] = 'subject changed on the way';
		}
		if ( $body_type !== ( $message['body']['contentType'] ?? '' ) ) {
			$problems[] = 'body type is ' . ( $message['body']['contentType'] ?? '?' ) . ', expected ' . $body_type;
		}
		if ( strlen( $body ) < 200 || ! mb_check_encoding( $body, 'UTF-8' ) || ( 'HTML' === $body_type && false === strpos( $body, '<' ) ) ) {
			$problems[] = 'body is empty, too short or not valid UTF-8';
		}
		if ( ! is_array( $message['toRecipients'] ?? null ) || 0 === count( $message['toRecipients'] ) ) {
			$problems[] = 'no recipient';
		}
		foreach ( (array) ( $message['toRecipients'] ?? [] ) as $recipient ) {
			if ( ! is_email( (string) ( $recipient['emailAddress']['address'] ?? '' ) ) ) {
				$problems[] = 'a recipient address is not valid';
			}
		}
		if ( $sent_at !== (int) $handed['attachments'] ) {
			$problems[] = $handed['attachments'] . ' attachments handed over, ' . $sent_at . ' sent';
		}

		$bytes       += strlen( $body );
		$recipients  += count( (array) ( $message['toRecipients'] ?? [] ) );
		$reply_to    += count( (array) ( $message['replyTo'] ?? [] ) );
		$attachments += $sent_at;
	}

	$summary = count( $mails ) . ' msg, ' . $recipients . ' to, reply-to ' . $reply_to . ', ' . $attachments . ' att., body ' . round( $bytes / 1024, 1 ) . ' KB';
	if ( $problems ) {
		++$failed;
		echo '  FAIL  ' . str_pad( $label, 44 ) . $summary . ' — ' . implode( '; ', array_unique( $problems ) ) . "\n";
	} else {
		++$passed;
		echo '  ok    ' . str_pad( $label, 44 ) . $summary . "\n";
	}
};

// Material: the newest order in each language of the site (one group when the site has one language).
$orders = [];
foreach ( [ 'pl', 'en' ] as $language ) {
	$found = wc_get_orders(
		[
			'limit'      => 1,
			'type'       => 'shop_order',
			'status'     => [ 'wc-completed', 'wc-processing' ],
			'orderby'    => 'date',
			'order'      => 'DESC',
			'meta_query' => [ [ 'key' => 'wpml_language', 'value' => $language ] ], // phpcs:ignore WordPress.DB.SlowDBQuery
		]
	);
	if ( $found ) {
		$orders[ $language ] = $found[0];
	}
}
if ( ! $orders ) {
	$found = wc_get_orders( [ 'limit' => 1, 'type' => 'shop_order', 'orderby' => 'date', 'order' => 'DESC' ] );
	if ( $found ) {
		$orders['–'] = $found[0];
	}
}
if ( ! $orders ) {
	echo "No orders in this database: nothing to build the e-mails from.\n";
	return;
}

$emails       = WC()->mailer()->get_emails();
$by_id        = [];
foreach ( $emails as $email ) {
	$by_id[ $email->id ] = $email;
}
$enabled      = array_filter( $by_id, static fn( $email ) => $email->is_enabled() );
$order_emails = [ 'new_order', 'cancelled_order', 'failed_order', 'customer_failed_order', 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order', 'customer_cancelled_order', 'customer_invoice' ];
$covered      = [];

echo 'KAL-Med Mail ' . \Kalmed\Mail\VERSION . ', WooCommerce ' . WC()->version . ', mailbox ' . $mailbox . "\n";
echo count( $enabled ) . ' of ' . count( $by_id ) . " WooCommerce e-mails are switched on.\n";

foreach ( $orders as $language => $order ) {
	echo "\nOrder e-mails, order language: $language\n";
	foreach ( $order_emails as $id ) {
		if ( ! isset( $enabled[ $id ] ) ) {
			continue;
		}
		$covered[ $id ] = true;
		$run( $id, static fn() => $enabled[ $id ]->trigger( $order->get_id(), $order ) );
	}
	if ( isset( $enabled['customer_note'] ) ) {
		$covered['customer_note'] = true;
		$run( 'customer_note', static fn() => $enabled['customer_note']->trigger( [ 'order_id' => $order->get_id(), 'customer_note' => 'Zażółć gęślą jaźń – paczka „A” & <B> wyjdzie jutro.' ] ) );
	}
	// The shop's own "ready for collection" message (plugin kalmed-custom-features), when present.
	if ( class_exists( '\Kalmed\CustomFeatures\CustomOrderStatuses' ) ) {
		$run( 'shop: ready for collection', static fn() => \Kalmed\CustomFeatures\CustomOrderStatuses::send_customer_ready_for_pickup_email( $order->get_id(), $order ) );
	}
}

echo "\nOther WooCommerce e-mails\n";
if ( isset( $enabled['customer_refunded_order'] ) ) {
	$refunds = wc_get_orders( [ 'limit' => 20, 'type' => 'shop_order_refund', 'orderby' => 'date', 'order' => 'DESC' ] );
	$refund  = null;
	foreach ( $refunds as $candidate ) {
		if ( $candidate instanceof \WC_Order_Refund && wc_get_order( $candidate->get_parent_id() ) ) {
			$refund = $candidate;
			break;
		}
	}
	if ( $refund ) {
		$covered['customer_refunded_order'] = true;
		$run( 'customer_refunded_order (full)', static fn() => $enabled['customer_refunded_order']->trigger( $refund->get_parent_id(), false, $refund->get_id() ) );
		$run( 'customer_refunded_order (partial)', static fn() => $enabled['customer_refunded_order']->trigger( $refund->get_parent_id(), true, $refund->get_id() ) );
	}
}

$first_order = reset( $orders );
$user        = $first_order->get_customer_id() ? get_user_by( 'id', $first_order->get_customer_id() ) : false;
if ( ! $user ) {
	$customers = get_users( [ 'role' => 'customer', 'number' => 1, 'orderby' => 'registered', 'order' => 'DESC' ] );
	$user      = $customers ? $customers[0] : false;
}
if ( $user ) {
	if ( isset( $enabled['customer_reset_password'] ) ) {
		$covered['customer_reset_password'] = true;
		$run( 'customer_reset_password', static fn() => $enabled['customer_reset_password']->trigger( $user->user_login, 'coexistence-test-key' ) );
	}
	if ( isset( $enabled['customer_new_account'] ) ) {
		$covered['customer_new_account'] = true;
		$run( 'customer_new_account', static fn() => $enabled['customer_new_account']->trigger( $user->ID, '', false ) );
	}
	if ( isset( $enabled['customer_verify_email'] ) ) {
		$covered['customer_verify_email'] = true;
		$run( 'customer_verify_email', static fn() => $enabled['customer_verify_email']->trigger( $user->ID, home_url( '/?verify=test' ) ) );
	}
}
if ( isset( $enabled['admin_payment_gateway_enabled'] ) ) {
	$gateways = WC()->payment_gateways()->payment_gateways();
	if ( $gateways ) {
		$covered['admin_payment_gateway_enabled'] = true;
		$run( 'admin_payment_gateway_enabled', static fn() => $enabled['admin_payment_gateway_enabled']->trigger( reset( $gateways ) ) );
	}
}
$products = wc_get_products( [ 'limit' => 1, 'status' => 'publish', 'type' => 'simple' ] );
foreach ( [ 'wc_ct_confirm_subscription', 'wc_ct_confirmed_subscription' ] as $id ) {
	if ( isset( $enabled[ $id ] ) && $products ) {
		$covered[ $id ] = true;
		$run( $id, static fn() => $enabled[ $id ]->trigger( 'klient@example.com', $products[0] ) );
	}
}

echo "\nMessages sent outside WooCommerce's e-mail classes\n";
$run(
	'plain wp_mail(), text, no headers',
	static fn() => wp_mail( 'klient@example.com', 'Alarm: błąd krytyczny w sklepie – próba', str_repeat( "Wiersz treści bez HTML. Zażółć gęślą jaźń.\n", 8 ) ),
	'Text'
);
$run(
	'contact form: own From and Reply-To headers',
	static fn() => wp_mail(
		'klient@example.com',
		'Formularz kontaktowy: pytanie o „Ibuvit D3”',
		'<p>' . str_repeat( 'Treść pytania z formularza. ', 12 ) . '</p>',
		[ 'Content-Type: text/html; charset=UTF-8', 'From: Jan Kowalski <wordpress@example.org>', 'Reply-To: Jan Kowalski <jan@example.com>' ]
	)
);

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

$not_exercised = array_diff( array_keys( $enabled ), array_keys( $covered ) );
echo "\nSwitched on but not exercised here (no material for them in the database): " . ( $not_exercised ? implode( ', ', $not_exercised ) : 'none' ) . "\n";
echo ( 0 === $failed ? 'ALL PASSED' : 'FAILURES' ) . ": $passed ok, $failed failed, " . count( $skipped ) . " sent nothing\n";
