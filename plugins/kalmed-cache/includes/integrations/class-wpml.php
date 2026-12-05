<?php
/**
 * WPML: addresses of every language version of a post, language roots, string translations.
 *
 * Only WPML's documented filters and actions are used ("wpml_*"). Without WPML they return
 * their default value and nothing changes.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Wpml_Integration {

	public static function register(): void {
		add_filter( 'kalmed_cache_post_urls', [ self::class, 'translation_urls' ], 10, 2 );
		add_filter( 'kalmed_cache_root_paths', [ self::class, 'language_roots' ], 10, 2 );
		// A string translation saved in the panel (WPML String Translation).
		add_action( 'wpml_st_add_string_translation', [ self::class, 'on_string_translated' ] );
	}

	/**
	 * Replaces the address of one post with the addresses of all its published language versions.
	 *
	 * In a request from the site or from the panel, get_permalink() under WPML returns the
	 * address in the language of the CURRENT request, also for a post in another language
	 * (checked on the shop's local copy, 2026-12-05, WPML 5.2.0: from a Polish request both
	 * versions of a product gave /produkt/…, from an English one /en/product/…; only REST gave
	 * both). So each translation's address is read after switching WPML to its language, and the
	 * language of the request is put back afterwards.
	 *
	 * @param mixed $urls    Post ID => URL, from the core.
	 * @param mixed $post_id
	 * @return array<int,string>
	 */
	public static function translation_urls( $urls, $post_id ): array {
		$urls    = is_array( $urls ) ? $urls : [];
		$post_id = (int) $post_id;
		$type    = 'post_' . (string) get_post_type( $post_id );
		$trid    = apply_filters( 'wpml_element_trid', null, $post_id, $type );
		if ( ! $trid ) {
			return $urls;
		}
		$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $type );
		$current      = apply_filters( 'wpml_current_language', null );
		if ( ! is_array( $translations ) || ! $translations || ! is_string( $current ) || '' === $current ) {
			return $urls;
		}

		$result = [];
		foreach ( $translations as $code => $translation ) {
			if ( ! is_object( $translation ) || empty( $translation->element_id ) ) {
				continue;
			}
			$id = (int) $translation->element_id;
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			do_action( 'wpml_switch_language', (string) ( $translation->language_code ?? $code ) );
			$url = get_permalink( $id );
			if ( is_string( $url ) && '' !== $url ) {
				$result[ $id ] = $url;
			}
		}
		do_action( 'wpml_switch_language', $current );

		return $result ? $result : $urls;
	}

	/**
	 * Adds the root of every language ("/en/", "/pl/"): such a path with everything below it is
	 * a whole language version, which only a full flush may clear.
	 *
	 * @param mixed $paths
	 * @param mixed $root  The site's own root path.
	 * @return string[]
	 */
	public static function language_roots( $paths, $root ): array {
		$paths     = is_array( $paths ) ? $paths : [];
		$languages = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
		foreach ( is_array( $languages ) ? array_keys( $languages ) : [] as $code ) {
			$paths[] = (string) $root . strtolower( (string) $code ) . '/';
		}
		return $paths;
	}

	public static function on_string_translated(): void {
		if ( is_admin() ) {
			Cache::flush_all( 'zmiana tłumaczenia tekstu (WPML)' );
		}
	}
}
