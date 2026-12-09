<?php
/**
 * Polylang: addresses of every language version of a post, language roots, string translations.
 *
 * Only Polylang's public functions are used ("pll_*"). Without Polylang they do not exist and
 * nothing changes.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Polylang_Integration {

	/** Term meta of a language in which Polylang keeps that language's string translations. */
	private const STRINGS_META = '_pll_strings_translations';

	public static function register(): void {
		add_filter( 'kalmed_cache_post_urls', [ self::class, 'translation_urls' ], 10, 2 );
		add_filter( 'kalmed_cache_root_paths', [ self::class, 'language_roots' ], 10, 2 );
		// A string translation saved in the panel (Języki → Tłumaczenia).
		add_action( 'added_term_meta', [ self::class, 'on_term_meta_saved' ], 10, 3 );
		add_action( 'updated_term_meta', [ self::class, 'on_term_meta_saved' ], 10, 3 );
		add_action( 'plugins_loaded', [ self::class, 'replace_wpml_integration' ] );
	}

	/**
	 * Polylang answers a part of WPML's filters too ("wpml_element_trid",
	 * "wpml_get_element_translations", "wpml_switch_language"), so on a Polylang site the WPML
	 * integration would run as well, switching the language of the request back and forth. This
	 * class does the same work with Polylang's own functions, so the WPML integration is taken
	 * off here. On a site with the real WPML, Polylang is not loaded and nothing is removed.
	 */
	public static function replace_wpml_integration(): void {
		if ( ! defined( 'POLYLANG_VERSION' ) ) {
			return;
		}
		remove_filter( 'kalmed_cache_post_urls', [ Wpml_Integration::class, 'translation_urls' ], 10 );
		remove_filter( 'kalmed_cache_root_paths', [ Wpml_Integration::class, 'language_roots' ], 10 );
	}

	/**
	 * Replaces the address of one post with the addresses of all its published language versions.
	 *
	 * Unlike under WPML, get_permalink() under Polylang returns the address in the language of
	 * the POST, whatever the language of the request (checked on the local copy of kalmed.co.uk,
	 * 2026-12-09, Polylang 3.9.3, language taken from the content: a Polish page, an English
	 * page, admin-ajax.php and WP-CLI gave the same pair of addresses). So nothing is switched.
	 *
	 * @param mixed $urls    Post ID => URL, from the core.
	 * @param mixed $post_id
	 * @return array<int,string>
	 */
	public static function translation_urls( $urls, $post_id ): array {
		$urls = is_array( $urls ) ? $urls : [];
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return $urls;
		}
		$translations = pll_get_post_translations( (int) $post_id );
		if ( ! is_array( $translations ) || ! $translations ) {
			// A post without a language (a post type Polylang does not translate).
			return $urls;
		}

		$result = [];
		foreach ( $translations as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			$url = get_permalink( $id );
			if ( is_string( $url ) && '' !== $url ) {
				$result[ $id ] = $url;
			}
		}

		return $result ? $result : $urls;
	}

	/**
	 * Adds, for every language, the paths under which the whole language version lives: its
	 * directory ("/en/") and the address of its front page. With the language taken from the
	 * content the front page of a language is an ordinary page with every other page of that
	 * language below it ("/home-page/", "/strona-glowna/"), so its path with everything below
	 * it is a whole language version, which only a full flush may clear.
	 *
	 * @param mixed $paths
	 * @param mixed $root  The site's own root path.
	 * @return string[]
	 */
	public static function language_roots( $paths, $root ): array {
		$paths = is_array( $paths ) ? $paths : [];
		if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_home_url' ) ) {
			return $paths;
		}
		try {
			foreach ( (array) pll_languages_list() as $slug ) {
				$slug = (string) $slug;
				if ( '' === $slug ) {
					continue;
				}
				$paths[] = (string) $root . strtolower( $slug ) . '/';
				$home    = wp_parse_url( (string) pll_home_url( $slug ), PHP_URL_PATH );
				if ( is_string( $home ) && '' !== $home ) {
					$paths[] = trailingslashit( $home );
				}
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Polylang not fully started in this request: the paths collected so far stand.
		}

		return array_values( array_unique( array_map( 'strval', $paths ) ) );
	}

	/**
	 * @param mixed $meta_id
	 * @param mixed $term_id
	 * @param mixed $meta_key
	 */
	public static function on_term_meta_saved( $meta_id, $term_id, $meta_key ): void {
		if ( self::STRINGS_META === $meta_key && is_admin() ) {
			Cache::flush_all( 'zmiana tłumaczenia tekstu (Polylang)' );
		}
	}
}
