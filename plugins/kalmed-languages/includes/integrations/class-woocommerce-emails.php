<?php
/**
 * WooCommerce: an e-mail about an order is written in the language the order was placed in,
 * whoever caused it and on whatever screen – the customer on the English checkout, the owner
 * changing the order's status in the Polish panel, a payment provider calling back.
 *
 * - An e-mail to the customer: the language of the order (meta "wpml_language", written at the
 *   checkout; an order without it counts as placed in the default language).
 * - An e-mail to the shop (new order, cancelled, failed): the default language.
 * - An e-mail that is not about an order (new account, password): left to WooCommerce, which
 *   writes it in the language of the request.
 *
 * How: WooCommerce sends its e-mails from actions named "<event>_notification", and each e-mail
 * asks two filters whether it may switch the texts to the site's language before it is written
 * and back afterwards. The order is noted when the action starts; at the first filter the texts
 * (locale), the language in force (addresses, pages, translated options) are switched here and
 * WooCommerce is told not to switch anything itself; the second filter puts everything back.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OrderEmails {

	/** @var array<int,string|null> Open notifications, innermost last: the language of the order, null when there is no order. */
	private static array $contexts = [];

	/** @var array<int,array{language:string,locale:bool,email:\WC_Email}|null> Switches made for e-mails being written, innermost last; null where nothing was switched. */
	private static array $switches = [];

	/** @var array<int,array{0:int,1:int}> Depth of the two lists above when an event started. */
	private static array $marks = [];

	/** @var array<string,bool> */
	private static array $watched = [];

	public static function register(): void {
		// The list of events is asked for once, when WooCommerce hooks its own sender to them.
		add_filter( 'woocommerce_email_actions', [ self::class, 'watch' ], PHP_INT_MAX );
		// "Send order details to customer" and "Resend new order notification" on the order's screen.
		add_action( 'woocommerce_before_resend_order_emails', [ self::class, 'open' ], 0, 10 );
		add_action( 'woocommerce_after_resend_order_email', [ self::class, 'close' ], PHP_INT_MAX, 0 );
		add_filter( 'woocommerce_allow_switching_email_locale', [ self::class, 'before_email' ], PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_allow_restoring_email_locale', [ self::class, 'after_email' ], PHP_INT_MAX, 2 );
	}

	/**
	 * @param mixed $actions
	 * @return mixed
	 */
	public static function watch( $actions ) {
		foreach ( is_array( $actions ) ? $actions : [] as $action ) {
			if ( is_string( $action ) && '' !== $action && ! isset( self::$watched[ $action ] ) ) {
				self::$watched[ $action ] = true;
				add_action( $action . '_notification', [ self::class, 'open' ], 0, 10 );
				add_action( $action . '_notification', [ self::class, 'close' ], PHP_INT_MAX, 0 );
				// WooCommerce's own sender runs at priority 10 and swallows an error thrown while an
				// e-mail is written; close() is then never reached. The pair below puts things back.
				add_action( $action, [ self::class, 'mark' ], 9, 0 );
				add_action( $action, [ self::class, 'settle' ], 11, 0 );
			}
		}

		return $actions;
	}

	/**
	 * A notification starts: note the order it is about.
	 *
	 * @param mixed ...$args What the event passes; differs between events.
	 */
	public static function open( ...$args ): void {
		$order            = self::order_among( $args, (string) current_filter() );
		self::$contexts[] = $order ? self::language_of( $order ) : null;
	}

	/**
	 * A notification ends. Anything an e-mail left switched is put back here.
	 */
	public static function close(): void {
		array_pop( self::$contexts );
		if ( ! self::$contexts ) {
			while ( self::$switches ) {
				self::undo( array_pop( self::$switches ) );
			}
		}
	}

	public static function mark(): void {
		self::$marks[] = [ count( self::$contexts ), count( self::$switches ) ];
	}

	public static function settle(): void {
		[ $contexts, $switches ] = array_pop( self::$marks ) ?? [ 0, 0 ];
		while ( count( self::$switches ) > $switches ) {
			self::undo( array_pop( self::$switches ) );
		}
		self::$contexts = array_slice( self::$contexts, 0, $contexts );
	}

	/**
	 * @param array<int,mixed> $args
	 */
	private static function order_among( array $args, string $event ): ?\WC_Order {
		foreach ( $args as $arg ) {
			if ( $arg instanceof \WC_Order ) {
				return $arg;
			}
		}
		$first = $args[0] ?? null;
		$id    = 0;
		if ( is_array( $first ) && isset( $first['order_id'] ) && is_numeric( $first['order_id'] ) ) {
			// A note for the customer, a product on back-order.
			$id = (int) $first['order_id'];
		} elseif ( is_numeric( $first ) && str_contains( $event, '_order_' ) ) {
			// A number is the id of an order only in an event about an order; "new account"
			// passes the id of a customer.
			$id = (int) $first;
		}
		$order = $id > 0 ? wc_get_order( $id ) : null;
		if ( $order instanceof \WC_Order_Refund ) {
			$order = wc_get_order( $order->get_parent_id() );
		}

		return $order instanceof \WC_Order ? $order : null;
	}

	public static function language_of( \WC_Order $order ): string {
		$language = $order->get_meta( 'wpml_language' );

		return Languages::is_language( $language ) ? (string) $language : Languages::default();
	}

	/**
	 * An e-mail is about to be written.
	 *
	 * @param mixed $allow Whether WooCommerce may switch the texts to the site's language itself.
	 * @param mixed $email
	 * @return mixed
	 */
	public static function before_email( $allow, $email = null ) {
		$context = self::$contexts ? self::$contexts[ count( self::$contexts ) - 1 ] : null;
		if ( null === $context || ! $email instanceof \WC_Email ) {
			self::$switches[] = null;

			return $allow;
		}
		$language = $email->is_customer_email() ? $context : Languages::default();
		$state    = [
			'language' => Languages::current(),
			'locale'   => false,
			'email'    => $email,
		];

		$locale = Languages::locale( $language );
		if ( '' !== $locale && function_exists( 'switch_to_locale' ) && switch_to_locale( $locale ) ) {
			$state['locale'] = true;
			self::reload_woocommerce_texts( true );
		}
		Languages::switch_to( $language );
		Queries::force_options( true );
		// An e-mail keeps its settings, and with them a subject and a heading written once, in the
		// language of the first message of the request. They are read again for this message.
		$email->init_settings();
		self::$switches[] = $state;

		return false;
	}

	/**
	 * The e-mail has been sent.
	 *
	 * @param mixed $allow Whether WooCommerce may switch the texts back itself.
	 * @param mixed $email
	 * @return mixed
	 */
	public static function after_email( $allow, $email = null ) {
		if ( ! self::$switches ) {
			return $allow;
		}
		$state = array_pop( self::$switches );
		if ( null === $state ) {
			return $allow;
		}
		self::undo( $state );

		return false;
	}

	/**
	 * @param array{language:string,locale:bool,email:\WC_Email}|null $state
	 */
	private static function undo( ?array $state ): void {
		if ( null === $state ) {
			return;
		}
		Queries::force_options( false );
		Languages::switch_to( $state['language'] );
		if ( $state['locale'] ) {
			restore_previous_locale();
			self::reload_woocommerce_texts( false );
		}
		$state['email']->init_settings();
	}

	/**
	 * What WooCommerce does around its own switch (wc_switch_to_site_locale, wc_restore_locale):
	 * its texts are loaded again for the locale now in force.
	 */
	private static function reload_woocommerce_texts( bool $switched ): void {
		if ( $switched ) {
			add_filter( 'plugin_locale', 'get_locale' );
		} else {
			remove_filter( 'plugin_locale', 'get_locale' );
		}
		if ( function_exists( 'WC' ) ) {
			WC()->load_plugin_textdomain();
		}
	}
}
