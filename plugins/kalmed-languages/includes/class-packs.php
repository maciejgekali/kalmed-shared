<?php
/**
 * Texts of plugins, the theme and WordPress that were translated on the site itself (in WPML
 * String Translation) and are missing from the official language files.
 *
 * String Translation wrote its translations to files of its own: wp-content/languages/wpml/
 * <domain>-<locale>.mo. Those files stay on disk when WPML is switched off, but nothing reads
 * them any more, and a text translated only there – the description of a payment method, for
 * one – would turn back into English. Here each such file is loaded as a second source for its
 * text domain, AFTER the official language file: the official translation wins, the site's own
 * one fills the gaps. (WPML does the opposite: its own file wins, also where it is older than
 * the official one or simply wrong.)
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Packs {

	/** Not text domains of any code: contexts String Translation uses for other kinds of text. */
	private const NOT_DOMAINS = '/^(admin_texts_|gutenberg-|block-widget$|wordpress$|wp$|simple)/i';

	/** @var array<string,bool> "domain|locale" already given its second source. */
	private static array $done = [];

	private static bool $busy = false;

	public static function register(): void {
		add_action( 'load_textdomain', [ self::class, 'after_official' ], 10, 2 );
		add_action( 'init', [ self::class, 'remaining' ], 20 );
	}

	/**
	 * @return array<string,string> Text domain => path of the .mo file, for one locale.
	 */
	private static function files( string $locale ): array {
		static $cache = [];
		if ( ! isset( $cache[ $locale ] ) ) {
			$cache[ $locale ] = [];
			/** The directory with the site's own translation files. */
			$dir = apply_filters( 'kalmed_languages_own_translations_dir', WP_LANG_DIR . '/wpml' );
			if ( is_string( $dir ) && preg_match( '/^[A-Za-z_]{2,12}$/', $locale ) && is_dir( $dir ) ) {
				$suffix = '-' . $locale . '.mo';
				foreach ( (array) glob( $dir . '/*' . $suffix ) as $file ) {
					$domain = substr( basename( (string) $file ), 0, -strlen( $suffix ) );
					if ( '' !== $domain && ! preg_match( self::NOT_DOMAINS, $domain ) ) {
						$cache[ $locale ][ $domain ] = (string) $file;
					}
				}
			}
		}

		return $cache[ $locale ];
	}

	private static function add( string $domain, string $file, string $locale ): void {
		self::$done[ $domain . '|' . $locale ] = true;
		self::$busy                            = true;
		load_textdomain( $domain, $file, $locale );
		self::$busy = false;
	}

	/**
	 * Runs when WordPress is about to load a language file for a text domain. The official file
	 * is loaded here first, then the site's own; WordPress looks a text up in the files of a
	 * domain in the order they were loaded.
	 *
	 * @param mixed $domain
	 * @param mixed $mofile
	 */
	public static function after_official( $domain, $mofile ): void {
		if ( self::$busy || ! is_string( $domain ) || ! is_string( $mofile ) ) {
			return;
		}
		$locale = determine_locale();
		$file   = self::files( $locale )[ $domain ] ?? '';
		if ( '' === $file || isset( self::$done[ $domain . '|' . $locale ] ) || wp_normalize_path( $mofile ) === wp_normalize_path( $file ) ) {
			return;
		}
		self::$busy = true;
		load_textdomain( $domain, $mofile, $locale );
		self::$busy = false;
		self::add( $domain, $file, $locale );
	}

	/**
	 * Text domains the hook above never sees: loaded before this plugin, or without any official
	 * language file at all.
	 */
	public static function remaining(): void {
		global $l10n, $wp_textdomain_registry;

		$locale = determine_locale();
		foreach ( self::files( $locale ) as $domain => $file ) {
			if ( isset( self::$done[ $domain . '|' . $locale ] ) ) {
				continue;
			}
			if ( ! isset( $l10n[ $domain ] ) && $wp_textdomain_registry instanceof \WP_Textdomain_Registry && $wp_textdomain_registry->get( $domain, $locale ) ) {
				// WordPress knows where the domain's files are and loads them at first use; the hook
				// above adds the site's own file then.
				continue;
			}
			self::add( $domain, $file, $locale );
		}
	}
}
