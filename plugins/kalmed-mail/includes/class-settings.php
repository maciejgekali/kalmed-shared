<?php
/**
 * Settings of KAL-Med Mail: where they live, how the application secret is protected, and when
 * the plugin considers itself ready to send.
 *
 * Every value is a setting of the site it runs on (sender mailbox, Entra application). Nothing
 * site-specific and no secret is kept in the plugin's files.
 *
 * Two safeguards against a copy of the database sending real mail from another machine:
 *  - the application secret is encrypted with a key derived from the salts in that site's
 *    wp-config.php, so a database dump alone cannot read it;
 *  - the settings remember which site address they were saved for and are ignored elsewhere.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	public const OPTION = 'kalmed_mail_settings';

	private const DEFAULTS = [
		'enabled'        => false,
		'tenant_id'      => '',
		'client_id'      => '',
		'secret_box'     => '', // The application secret, encrypted. Never the plain value.
		'secret_expires' => '', // Y-m-d, typed in by the owner; only used for the reminder.
		'from_email'     => '',
		'save_to_sent'   => false,
		'retry_queue'    => false, // Keep a message that was not accepted and offer it again (see Queue).
		'site_hash'      => '', // Which site address these settings were saved for.
	];

	/** @var array<string, mixed>|null */
	private static ?array $cache = null;

	/**
	 * Stored settings merged with defaults. Constants in wp-config.php take precedence, so a site
	 * can keep everything out of the database if its owner prefers.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, [] );
			$settings    = array_merge( self::DEFAULTS, is_array( $stored ) ? array_intersect_key( $stored, self::DEFAULTS ) : [] );
			self::$cache = $settings;
		}

		$settings = self::$cache;

		foreach ( [ 'tenant_id' => 'KALMED_MAIL_TENANT_ID', 'client_id' => 'KALMED_MAIL_CLIENT_ID', 'from_email' => 'KALMED_MAIL_FROM_EMAIL' ] as $key => $constant ) {
			if ( defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
				$settings[ $key ] = constant( $constant );
			}
		}

		/**
		 * Filters the effective settings. Meant for tests; a site should use the settings screen
		 * or the constants.
		 *
		 * @param array<string, mixed> $settings
		 */
		return (array) apply_filters( 'kalmed_mail_settings', $settings );
	}

	public static function get( string $key ): mixed {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * The application secret in plain text, or '' when there is none or it cannot be read
	 * (different salts: the database was copied from another site).
	 */
	public static function secret(): string {
		if ( defined( 'KALMED_MAIL_CLIENT_SECRET' ) && is_string( KALMED_MAIL_CLIENT_SECRET ) && '' !== KALMED_MAIL_CLIENT_SECRET ) {
			return KALMED_MAIL_CLIENT_SECRET;
		}

		$settings = self::all();
		if ( isset( $settings['secret_plain'] ) && is_string( $settings['secret_plain'] ) ) {
			return $settings['secret_plain']; // Only ever supplied through the test filter.
		}

		return self::decrypt( (string) $settings['secret_box'] );
	}

	public static function has_stored_secret(): bool {
		return '' !== (string) self::all()['secret_box'];
	}

	public static function secret_from_constant(): bool {
		return defined( 'KALMED_MAIL_CLIENT_SECRET' ) && '' !== (string) KALMED_MAIL_CLIENT_SECRET;
	}

	/**
	 * Why the plugin cannot send, in Polish, for the settings screen; null when it can.
	 */
	public static function problem(): ?string {
		$settings = self::all();

		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return 'Na tym serwerze brakuje rozszerzenia PHP „sodium”.';
		}
		foreach ( [ 'tenant_id' => 'identyfikatora katalogu (tenant ID)', 'client_id' => 'identyfikatora aplikacji (client ID)', 'from_email' => 'adresu skrzynki nadawczej' ] as $key => $label ) {
			if ( '' === (string) $settings[ $key ] ) {
				return 'Brakuje ' . $label . '.';
			}
		}
		if ( ! is_email( (string) $settings['from_email'] ) ) {
			return 'Adres skrzynki nadawczej jest niepoprawny.';
		}
		if ( ! isset( $settings['secret_plain'] ) && ! self::secret_from_constant() ) {
			if ( '' === (string) $settings['secret_box'] ) {
				return 'Brakuje hasła aplikacji.';
			}
			if ( (string) $settings['site_hash'] !== self::site_hash() ) {
				return 'Ustawienia zostały zapisane dla innego adresu strony (kopia bazy danych). Zapisz je ponownie, jeśli ta strona ma wysyłać pocztę przez Microsoft 365.';
			}
			if ( '' === self::secret() ) {
				return 'Hasła aplikacji nie da się odczytać (zmieniły się klucze w wp-config.php albo baza pochodzi z innej strony). Wpisz je ponownie.';
			}
		}

		return null;
	}

	/** True when sending through Microsoft 365 is switched on and everything needed is in place. */
	public static function active(): bool {
		return ! empty( self::all()['enabled'] ) && null === self::problem();
	}

	/**
	 * Saves values from the settings screen. An empty secret keeps the stored one.
	 *
	 * @param array<string, mixed> $input Already unslashed.
	 * @return string[] Problems found, in Polish; empty when everything was accepted.
	 */
	public static function save( array $input ): array {
		$errors  = [];
		$current = array_merge( self::DEFAULTS, (array) get_option( self::OPTION, [] ) );
		$new     = $current;

		$tenant = trim( (string) ( $input['tenant_id'] ?? '' ) );
		if ( '' !== $tenant && ! preg_match( '/^[A-Za-z0-9.\-]{3,253}$/', $tenant ) ) {
			$errors[] = 'Identyfikator katalogu (tenant ID) ma niepoprawny format.';
		} else {
			$new['tenant_id'] = $tenant;
		}

		$client = trim( (string) ( $input['client_id'] ?? '' ) );
		if ( '' !== $client && ! preg_match( '/^[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/', $client ) ) {
			$errors[] = 'Identyfikator aplikacji (client ID) ma niepoprawny format.';
		} else {
			$new['client_id'] = strtolower( $client );
		}

		$from = trim( (string) ( $input['from_email'] ?? '' ) );
		if ( '' !== $from && ! is_email( $from ) ) {
			$errors[] = 'Adres skrzynki nadawczej jest niepoprawny.';
		} else {
			$new['from_email'] = strtolower( $from );
		}

		$expires = trim( (string) ( $input['secret_expires'] ?? '' ) );
		if ( '' !== $expires && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires ) ) {
			$errors[] = 'Data ważności hasła aplikacji ma mieć postać RRRR-MM-DD.';
		} else {
			$new['secret_expires'] = $expires;
		}

		$secret = trim( (string) ( $input['client_secret'] ?? '' ) );
		if ( '' !== $secret ) {
			$box = self::encrypt( $secret );
			if ( '' === $box ) {
				$errors[] = 'Nie udało się zaszyfrować hasła aplikacji (brak rozszerzenia PHP „sodium”).';
			} else {
				$new['secret_box'] = $box;
			}
		}

		$new['save_to_sent'] = ! empty( $input['save_to_sent'] );
		$new['retry_queue']  = ! empty( $input['retry_queue'] );
		$new['enabled']      = ! empty( $input['enabled'] );
		$new['site_hash']    = self::site_hash();

		// Not autoloaded: the settings are needed only when a message is sent and on the settings screen.
		update_option( self::OPTION, $new, false );
		self::$cache = null;
		delete_transient( Graph::TOKEN_TRANSIENT );
		delete_transient( Queue::PAUSE );

		if ( $new['enabled'] ) {
			Health::ensure_scheduled();
		}

		return $errors;
	}

	/** Days until the application secret expires; null when no date was given. Negative = expired. */
	public static function secret_days_left(): ?int {
		$date = (string) self::all()['secret_expires'];
		if ( '' === $date ) {
			return null;
		}
		$expires = strtotime( $date . ' 23:59:59 UTC' );

		return false === $expires ? null : (int) floor( ( $expires - time() ) / DAY_IN_SECONDS );
	}

	public static function site_hash(): string {
		return hash( 'sha256', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	public static function encrypt( string $plain ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function decrypt( string $box ): string {
		if ( '' === $box || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$raw = base64_decode( $box, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);

		return false === $plain ? '' : $plain;
	}

	private static function key(): string {
		return sodium_crypto_generichash( 'kalmed-mail|' . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
