<?php
/**
 * The languages of the site and the language of the current request.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Languages {

	/** Pseudo-language of the panel and of maintenance code: queries are not narrowed to one language. */
	public const ALL = 'all';

	/** @var array<string,array{locale:string,name:string,english_name:string}> */
	private static array $list = [];

	private static string $default = '';

	/** The language the request arrived in. Never "all". */
	private static string $request = '';

	/** The language code currently in force; differs from $request only between two switches. */
	private static string $current = '';

	/** What $current was when the request was recognised: the language of the request, or "all". */
	private static string $initial = '';

	public static function boot(): void {
		$settings      = Settings::get() ?? [];
		self::$list    = $settings['languages'] ?? [];
		self::$default = (string) ( $settings['default'] ?? '' );
		self::$request = self::$default;
		self::$current = self::$default;
		self::$initial = self::$default;
	}

	public static function booted(): bool {
		return '' !== self::$default;
	}

	/**
	 * @return string[] Language codes in display order.
	 */
	public static function codes(): array {
		return array_keys( self::$list );
	}

	/**
	 * @return array<string,array{locale:string,name:string,english_name:string}>
	 */
	public static function all(): array {
		return self::$list;
	}

	public static function is_language( $code ): bool {
		return is_string( $code ) && isset( self::$list[ $code ] );
	}

	public static function default(): string {
		return self::$default;
	}

	/** The language in force: a language code, or "all". */
	public static function current(): string {
		return self::$current;
	}

	/** The language in force as a real language: "all" counts as the language of the request. */
	public static function current_code(): string {
		return self::ALL === self::$current ? self::$request : self::$current;
	}

	public static function request(): string {
		return self::$request;
	}

	public static function locale( string $code ): string {
		return self::$list[ $code ]['locale'] ?? '';
	}

	public static function name( string $code ): string {
		return self::$list[ $code ]['name'] ?? $code;
	}

	/**
	 * Sets the language of the request. Called once, when the request is recognised.
	 */
	public static function set_request( string $code, bool $all = false ): void {
		if ( ! self::is_language( $code ) ) {
			return;
		}
		self::$request = $code;
		self::$current = $all ? self::ALL : $code;
		self::$initial = self::$current;
	}

	/**
	 * Switches the language in force, as WPML's "wpml_switch_language" does: a language code,
	 * "all", or null to return to where the request started. Addresses and queries follow at
	 * once; the texts of WordPress (locale) stay in the language of the request.
	 *
	 * @param mixed $code
	 */
	public static function switch_to( $code ): void {
		if ( null === $code || '' === $code || false === $code ) {
			self::$current = self::$initial;
		} elseif ( self::ALL === $code || self::is_language( $code ) ) {
			self::$current = (string) $code;
		}
	}
}
