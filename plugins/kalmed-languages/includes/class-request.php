<?php
/**
 * Recognises the language of the request.
 *
 * On the site the language is the first directory of the address: /en/… is English, everything
 * else is the default language. In the panel it is the default language unless the address says
 * otherwise (lang=en, lang=all) or one post is being edited (then: the language of that post).
 * A background call from a page (admin-ajax.php) takes the language of the page it came from.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Request {

	/** Whether the texts of WordPress (locale) follow the language of the request. */
	private static bool $locale_follows = false;

	public static function register(): void {
		self::detect();
		add_filter( 'locale', [ self::class, 'locale' ] );
	}

	private static function detect(): void {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return;
		}
		if ( is_admin() ) {
			self::detect_in_panel();
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$language = self::from_path( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' );
		Languages::set_request( $language ?? Languages::default() );
		self::$locale_follows = true;
	}

	private static function detect_in_panel(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$param = isset( $_REQUEST['lang'] ) && is_string( $_REQUEST['lang'] ) ? sanitize_key( wp_unslash( $_REQUEST['lang'] ) ) : '';

		if ( wp_doing_ajax() ) {
			if ( Languages::is_language( $param ) ) {
				Languages::set_request( $param );
				self::$locale_follows = true;
				return;
			}
			$referer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
			if ( '' !== $referer && ! str_contains( $referer, '/wp-admin/' ) && self::is_own_address( $referer ) ) {
				Languages::set_request( self::from_path( $referer ) ?? Languages::default() );
				self::$locale_follows = true;
				return;
			}
		}

		if ( Languages::ALL === $param ) {
			Languages::set_request( Languages::default(), true );
		} elseif ( Languages::is_language( $param ) ) {
			Languages::set_request( $param );
		} elseif ( isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ) {
			$language = Translations::post_language( (int) $_GET['post'] );
			if ( null !== $language ) {
				Languages::set_request( $language );
			}
		}
		// phpcs:enable
	}

	/**
	 * The language named by the first directory of an address; null for the default language.
	 */
	public static function from_path( string $address ): ?string {
		$path = wp_parse_url( $address, PHP_URL_PATH );
		$path = is_string( $path ) ? ltrim( $path, '/' ) : '';
		$home = trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home ) {
			if ( $path === $home ) {
				return null;
			}
			if ( ! str_starts_with( $path, $home . '/' ) ) {
				return null;
			}
			$path = substr( $path, strlen( $home ) + 1 );
		}
		$slash = strpos( $path, '/' );
		$first = strtolower( false === $slash ? $path : substr( $path, 0, $slash ) );

		return Languages::is_language( $first ) && Languages::default() !== $first ? $first : null;
	}

	private static function is_own_address( string $address ): bool {
		$host = wp_parse_url( $address, PHP_URL_HOST );
		$home = wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );

		return is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home );
	}

	/**
	 * @param mixed $locale
	 * @return mixed
	 */
	public static function locale( $locale ) {
		if ( ! self::$locale_follows ) {
			return $locale;
		}
		$own = Languages::locale( Languages::request() );

		return '' !== $own ? $own : $locale;
	}
}
