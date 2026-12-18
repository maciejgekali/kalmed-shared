<?php
/**
 * All in One SEO: every address in the sitemap lists its language versions (xhtml:link
 * rel="alternate" hreflang="…"), as it did under WPML. All in One SEO adds them itself only when
 * it finds WPML's class; here they are added through its sitemap filters.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Aioseo {

	public static function register(): void {
		add_filter( 'aioseo_sitemap_post', [ self::class, 'post_entry' ], 10, 3 );
		add_filter( 'aioseo_sitemap_term', [ self::class, 'term_entry' ], 10, 3 );
	}

	/**
	 * @param mixed                $entry
	 * @param array<string,string> $urls  Language => address.
	 * @return mixed
	 */
	private static function with_languages( $entry, array $urls ) {
		if ( ! is_array( $entry ) || count( $urls ) < 2 ) {
			return $entry;
		}
		$entry['languages'] = [];
		foreach ( Languages::codes() as $code ) {
			if ( isset( $urls[ $code ] ) ) {
				$entry['languages'][] = [
					'language' => $code,
					'location' => $urls[ $code ],
				];
			}
		}

		return $entry;
	}

	/**
	 * @param mixed $entry
	 * @param mixed $post_id
	 * @param mixed $post_type
	 * @return mixed
	 */
	public static function post_entry( $entry, $post_id, $post_type ) {
		if ( ! is_numeric( $post_id ) || ! is_string( $post_type ) || ! Queries::mode_of_post_type( $post_type ) ) {
			return $entry;
		}
		// A sitemap lists hundreds of posts of one type: read the whole type with one query.
		Translations::prime_kind( 'post_' . $post_type );
		$urls = [];
		foreach ( Translations::versions( 'post_' . $post_type, (int) $post_id ) as $code => $version ) {
			if ( 'publish' === get_post_status( $version ) ) {
				$link = get_permalink( $version );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[ $code ] = $link;
				}
			}
		}

		return self::with_languages( $entry, $urls );
	}

	/**
	 * @param mixed $entry
	 * @param mixed $term_id
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public static function term_entry( $entry, $term_id, $taxonomy ) {
		if ( ! is_numeric( $term_id ) || ! is_string( $taxonomy ) || ! Queries::mode_of_taxonomy( $taxonomy ) ) {
			return $entry;
		}
		Translations::prime_kind( 'tax_' . $taxonomy );
		$urls = [];
		foreach ( Translations::term_versions( (int) $term_id, $taxonomy ) as $code => $version ) {
			$link = get_term_link( $version, $taxonomy );
			if ( is_string( $link ) ) {
				$urls[ $code ] = $link;
			}
		}

		return self::with_languages( $entry, $urls );
	}
}
