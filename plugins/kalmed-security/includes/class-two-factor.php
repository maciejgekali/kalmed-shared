<?php
/**
 * Two-step login. The second step itself is done by the plugin "Two Factor" of the WordPress.org
 * contributors (each site installs it from wordpress.org; it is not in this repository). That
 * plugin lets each user switch the second step on in the profile, but it cannot require it.
 *
 * Here:
 *
 * - the requirement: with it switched on (setting of the site), an account that is covered and
 *   has set up no method is asked for a code sent to the e-mail address of the account, so a
 *   stolen password alone opens no such account. Covered are the administrators (capability
 *   "manage_options") and the roles the site added in the settings. A redirect to the profile
 *   instead of the e-mail code would not protect an account whose password leaked: the attacker
 *   would set up the second step himself;
 * - the plugin's test method ("Dummy Method": any click passes) is never offered;
 * - the emergency door, for somebody who lost the phone and the recovery codes. Whoever can put a
 *   file on the server (FTP) can pause the second step for at most 24 hours: the file
 *   two-factor-pause.php in the folder of this plugin, holding one line
 *
 *       <?php return '2026-12-15 14:00';
 *
 *   (the end of the pause, UTC). The pause ends at that time, or 24 hours after the file was
 *   written, whichever comes first; a file with a past time ends it at once.
 *
 * On a local copy (environment type "local") nothing is required: the local accounts and the
 * local tests log in with the password alone. An account that has set up its own method is asked
 * for it everywhere - that is "Two Factor" itself.
 *
 * @package KalmedSecurity
 */

declare(strict_types=1);

namespace Kalmed\Security;

use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Two_Factor {

	/** The emergency pause: file name in the plugin folder and the longest pause, in seconds. */
	public const PAUSE_FILE        = 'two-factor-pause.php';
	public const PAUSE_MAX_SECONDS = 86400;

	public static function register(): void {
		add_filter( 'two_factor_providers', [ self::class, 'without_dummy_method' ], 99 );
		add_filter( 'two_factor_enabled_providers_for_user', [ self::class, 'email_code_for_unprotected_account' ], 10, 2 );
		add_filter( 'two_factor_is_required_for_user', [ self::class, 'pause_second_step' ], 99 );
	}

	/** Whether the plugin "Two Factor" is loaded. */
	public static function active(): bool {
		return class_exists( '\Two_Factor_Core' );
	}

	public static function is_local(): bool {
		return 'local' === wp_get_environment_type();
	}

	/**
	 * A debugging switch must not be able to open the panel: "Two Factor" shows its test method
	 * whenever WP_DEBUG is on.
	 *
	 * @param mixed $providers Class names of the methods, by key.
	 * @return mixed
	 */
	public static function without_dummy_method( $providers ) {
		if ( is_array( $providers ) ) {
			unset( $providers['Two_Factor_Dummy'] );
		}

		return $providers;
	}

	/** Whether the second step is required on this copy of the site. */
	public static function required(): bool {
		$required = Settings::get()['require'] && ! self::is_local();

		/**
		 * The last word on the requirement. The local test switches it on with this filter.
		 *
		 * @param bool $required Whether a covered account without a second step gets the e-mail code.
		 */
		return (bool) apply_filters( 'kalmed_security_require_two_factor', $required );
	}

	/**
	 * Roles covered by the requirement besides the administrators.
	 *
	 * @return string[]
	 */
	public static function extra_roles(): array {
		/**
		 * @param string[] $roles Role keys from the settings of the site.
		 */
		$roles = apply_filters( 'kalmed_security_required_roles', Settings::get()['roles'] );

		return array_values( array_filter( array_map( 'strval', is_array( $roles ) ? $roles : [] ) ) );
	}

	/** Whether the requirement covers this account. */
	public static function covers( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		$roles = self::extra_roles();
		if ( [] === $roles ) {
			return false;
		}
		$user = get_userdata( $user_id );

		return $user instanceof WP_User && [] !== array_intersect( $roles, (array) $user->roles );
	}

	/**
	 * A covered account that has set up no method gets the e-mail code.
	 *
	 * @param mixed $enabled Keys of the methods the user switched on.
	 * @param mixed $user_id User ID.
	 * @return mixed
	 */
	public static function email_code_for_unprotected_account( $enabled, $user_id ) {
		if ( ! is_array( $enabled ) || [] !== $enabled || ! self::required() ) {
			return $enabled;
		}

		return self::covers( (int) $user_id ) ? [ 'Two_Factor_Email' ] : $enabled;
	}

	/** Full path of the pause file. */
	public static function pause_file(): string {
		return dirname( FILE ) . '/' . self::PAUSE_FILE;
	}

	/**
	 * The end of the emergency pause as a Unix time, or 0 when there is no pause.
	 */
	public static function pause_until(): int {
		static $until = null;
		if ( null !== $until ) {
			return $until;
		}
		$until = 0;
		$file  = self::pause_file();
		if ( ! is_readable( $file ) ) {
			return $until;
		}
		// Read as text, not included: the PHP code cache of the server may keep an older copy of a
		// file for a while, and the pause has to start and end with the file on the disk.
		$written = (int) filemtime( $file );
		$text    = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of this plugin.
		if ( $written <= 0 || 1 !== preg_match( '/\'(\d{4}-\d{2}-\d{2} \d{2}:\d{2})\'/', $text, $found ) ) {
			return $until;
		}
		$end = strtotime( $found[1] . ' UTC' );
		if ( false === $end ) {
			return $until;
		}
		$end = min( $end, $written + self::PAUSE_MAX_SECONDS );
		if ( $end > time() ) {
			$until = $end;
		}

		return $until;
	}

	/**
	 * While the pause lasts nobody is asked for the second step.
	 *
	 * @param mixed $required Whether "Two Factor" would ask this user for the second step.
	 * @return mixed
	 */
	public static function pause_second_step( $required ) {
		return self::pause_until() > 0 ? false : $required;
	}

	/**
	 * The methods a user switched on and that work: [ 'Two_Factor_Totp' => 'Authenticator App', ... ].
	 * Read with the pause and the e-mail fallback left out, so it says what the user really set up.
	 *
	 * @return array<string, string>
	 */
	public static function own_methods( WP_User $user ): array {
		if ( ! self::active() ) {
			return [];
		}
		$stored    = (array) get_user_meta( $user->ID, \Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true );
		$providers = \Two_Factor_Core::get_supported_providers_for_user( $user );
		$methods   = [];
		foreach ( (array) $providers as $key => $provider ) {
			if ( in_array( $key, $stored, true ) && is_object( $provider ) && $provider->is_available_for_user( $user ) ) {
				$methods[ (string) $key ] = wp_strip_all_tags( (string) $provider->get_label() );
			}
		}

		return $methods;
	}

	/**
	 * The covered accounts: who they are, what each has set up and how many application passwords
	 * each has (an application password logs in without the second step - that is WordPress).
	 *
	 * @return array<int, array{id: int, name: string, roles: string[], methods: array<string, string>, app_passwords: int}>
	 */
	public static function accounts(): array {
		$users = get_users( [ 'capability__in' => [ 'manage_options' ] ] );
		$roles = self::extra_roles();
		if ( [] !== $roles ) {
			$users = array_merge( $users, get_users( [ 'role__in' => $roles ] ) );
		}
		$accounts = [];
		foreach ( $users as $user ) {
			if ( ! $user instanceof WP_User || isset( $accounts[ $user->ID ] ) ) {
				continue;
			}
			$accounts[ $user->ID ] = [
				'id'            => (int) $user->ID,
				'name'          => (string) $user->display_name,
				'roles'         => array_values( array_map( 'strval', (array) $user->roles ) ),
				'methods'       => self::own_methods( $user ),
				'app_passwords' => class_exists( '\WP_Application_Passwords' ) ? count( \WP_Application_Passwords::get_user_application_passwords( $user->ID ) ) : 0,
			];
		}

		return array_values( $accounts );
	}

	/**
	 * The state for the site's own screens (overview row, dashboard tile).
	 *
	 * @return array{active: bool, local: bool, setting: bool, required: bool, pause_until: int, total: int, protected: int, accounts: array<int, array<string, mixed>>, problem: bool}
	 */
	public static function status(): array {
		$accounts  = self::accounts();
		$protected = 0;
		foreach ( $accounts as $account ) {
			if ( [] !== $account['methods'] ) {
				++$protected;
			}
		}
		$active   = self::active();
		$required = self::required();
		$pause    = self::pause_until();

		return [
			'active'      => $active,
			'local'       => self::is_local(),
			'setting'     => Settings::get()['require'],
			'required'    => $required,
			'pause_until' => $pause,
			'total'       => count( $accounts ),
			'protected'   => $protected,
			'accounts'    => $accounts,
			// Something to act on: no second step at all, a pause, or an account that a password alone opens.
			'problem'     => ! $active || $pause > 0 || ( ! $required && ! self::is_local() && $protected < count( $accounts ) ),
		];
	}

	public static function pause_text(): string {
		$until = self::pause_until();

		return $until > 0 ? 'UWAGA: logowanie dwuetapowe jest wstrzymane plikiem na serwerze do ' . gmdate( 'Y-m-d H:i', $until ) . ' UTC. ' : '';
	}

	/** The state in one paragraph, for an overview row. */
	public static function status_text(): string {
		$text = 'Lista loginów zamknięta dla niezalogowanych; nagłówki bezpieczeństwa wysyłane. ';
		if ( ! self::active() ) {
			return $text . 'Logowanie dwuetapowe: NIE DZIAŁA – wtyczka „Two Factor” nie jest włączona.';
		}
		$status = self::status();
		$parts  = [];
		foreach ( $status['accounts'] as $account ) {
			$parts[] = $account['name'] . ': ' . ( [] !== $account['methods'] ? implode( ', ', $account['methods'] ) : 'BRAK drugiego etapu' )
				. ( $account['app_passwords'] > 0 ? ' (hasła aplikacji: ' . $account['app_passwords'] . ' – omijają drugi etap)' : '' );
		}
		$text .= self::pause_text();
		$text .= 'Logowanie dwuetapowe: ' . $status['protected'] . ' z ' . $status['total'] . ' kont objętych wymogiem. ' . implode( '; ', $parts ) . '. ';
		if ( $status['required'] ) {
			$text .= 'Konto bez drugiego etapu dostaje kod e-mailem na adres konta.';
		} elseif ( $status['local'] && $status['setting'] ) {
			$text .= 'Wymóg jest włączony w ustawieniach, ale na kopii lokalnej nie działa: konto bez drugiego etapu loguje się samym hasłem.';
		} else {
			$text .= 'Drugi etap nie jest jeszcze wymagany: konto bez niego loguje się samym hasłem.';
		}

		return $text;
	}
}
