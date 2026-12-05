<?php
/**
 * Puts Microsoft 365 in place of the server's mail() for everything sent with wp_mail().
 *
 * WordPress prepares each message in its PHPMailer object (recipients, Reply-To, attachments)
 * and then asks that object to send. Just before a message is prepared, this module swaps the
 * object for its own subclass (Graph_Mailer), and just before sending it tells the object to use
 * the Microsoft Graph route and the configured sender mailbox. Whoever calls wp_mail() — Contact
 * Form 7, WooCommerce, WordPress itself — needs no change and gets the usual true / false back.
 *
 * When sending through Microsoft 365 is switched off or not fully configured, nothing is touched
 * and mail takes whatever route the site had before.
 *
 * A failed message is not re-sent by another route. With the retry queue switched off (the
 * default) wp_mail() returns false, "wp_mail_failed" fires and the journal records the reason; a
 * contact form then tells the visitor that the message was not sent, which is better than a
 * message that silently disappears. With the retry queue switched on, the message waits in the
 * queue (see Queue) and wp_mail() returns true.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Transport {

	public const MAILER = 'kalmedgraph';

	/** Set by the settings screen while it sends a test message with sending still switched off. */
	public static bool $force = false;

	public static function register(): void {
		// Last on both hooks: other code may still point PHPMailer at SMTP or change the sender.
		add_filter( 'pre_wp_mail', [ self::class, 'prepare_mailer' ], PHP_INT_MAX );
		add_action( 'phpmailer_init', [ self::class, 'configure_mailer' ], PHP_INT_MAX );
	}

	public static function sending(): bool {
		return Settings::active() || ( self::$force && null === Settings::problem() );
	}

	/**
	 * Makes sure wp_mail() works with a Graph_Mailer. Never short-circuits wp_mail().
	 *
	 * @param mixed $pre Null unless another plugin already handled the message.
	 * @return mixed Unchanged.
	 */
	public static function prepare_mailer( mixed $pre ): mixed {
		if ( null !== $pre || ! self::sending() ) {
			return $pre;
		}

		// Whenever the site sends through Microsoft 365, the hourly self-check is kept planned.
		if ( ! self::$force ) {
			Health::ensure_scheduled();
		}

		global $phpmailer;

		if ( ! ( $phpmailer instanceof Graph_Mailer ) ) {
			self::load_mailer_class();
			$phpmailer = new Graph_Mailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$phpmailer::$validator = static function ( $email ): bool {
				return (bool) is_email( $email );
			};
		}

		return $pre;
	}

	/**
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer
	 */
	public static function configure_mailer( $phpmailer ): void {
		if ( ! ( $phpmailer instanceof Graph_Mailer ) || ! self::sending() ) {
			return;
		}

		// Microsoft 365 sends only as the mailbox the application is allowed to use.
		// The display name and the Reply-To chosen by the caller are kept.
		$phpmailer->Mailer = self::MAILER;
		$phpmailer->From   = (string) Settings::get( 'from_email' );
		$phpmailer->Sender = '';
	}

	/**
	 * Graph_Mailer extends WordPress's own PHPMailer class (WP_PHPMailer since WordPress 6.8,
	 * plain PHPMailer before), so the parent is chosen here, when the class is first needed.
	 */
	private static function load_mailer_class(): void {
		if ( class_exists( Graph_Mailer::class, false ) ) {
			return;
		}

		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

		$parent = \PHPMailer\PHPMailer\PHPMailer::class;
		if ( file_exists( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
			$parent = \WP_PHPMailer::class;
		}
		if ( ! class_exists( __NAMESPACE__ . '\Base_Mailer', false ) ) {
			class_alias( $parent, __NAMESPACE__ . '\Base_Mailer' );
		}

		require_once __DIR__ . '/class-graph-mailer.php';
	}
}
