<?php
/**
 * Answers WPML's documented filters and actions ("wpml_*"), so that code written for WPML –
 * the site's own plugin, KAL-Med Cache, the theme – keeps working without changes.
 *
 * Deliberately NOT provided: the constant ICL_SITEPRESS_VERSION, the classes SitePress and
 * woocommerce_wpml, the global $sitepress and the functions icl_*(). Other plugins take any of
 * these as "WPML is installed" and then call WPML's internals directly: Advanced Custom Fields
 * calls methods of $sitepress on every page, All in One SEO reads WPML's constants, Blocksy runs
 * multi-currency code of WooCommerce Multilingual in the cart. A partial imitation would end in
 * a fatal error on the site. With filters only, such plugins simply see a site without WPML.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Compat {

	public static function register(): void {
		add_filter( 'wpml_current_language', [ self::class, 'current_language' ] );
		add_filter( 'wpml_default_language', [ self::class, 'default_language' ] );
		add_filter( 'wpml_active_languages', [ self::class, 'active_languages' ], 10, 2 );
		add_filter( 'wpml_object_id', [ self::class, 'object_id' ], 10, 4 );
		add_filter( 'wpml_element_trid', [ self::class, 'element_trid' ], 10, 3 );
		add_filter( 'wpml_get_element_translations', [ self::class, 'element_translations' ], 10, 3 );
		add_filter( 'wpml_element_language_code', [ self::class, 'element_language_code' ], 10, 2 );
		add_filter( 'wpml_element_language_details', [ self::class, 'element_language_details' ], 10, 2 );
		add_filter( 'wpml_post_language_details', [ self::class, 'post_language_details' ], 10, 2 );
		add_filter( 'wpml_is_translated_post_type', [ self::class, 'is_translated_post_type' ], 10, 2 );
		add_filter( 'wpml_is_translated_taxonomy', [ self::class, 'is_translated_taxonomy' ], 10, 2 );
		add_filter( 'wpml_permalink', [ self::class, 'permalink' ], 10, 2 );
		add_filter( 'wpml_home_url', [ self::class, 'home_url' ] );
		add_filter( 'wpml_translate_single_string', [ self::class, 'translate_single_string' ], 10, 4 );
		add_action( 'wpml_switch_language', [ Languages::class, 'switch_to' ] );
	}

	public static function current_language(): string {
		return Languages::current();
	}

	public static function default_language(): string {
		return Languages::default();
	}

	/**
	 * @param mixed $value
	 * @param mixed $args  Array or query string; only "skip_missing" is honoured.
	 * @return array<string,array<string,mixed>>
	 */
	public static function active_languages( $value, $args = '' ): array {
		$args = wp_parse_args( $args, [ 'skip_missing' => 0 ] );

		return Switcher::languages( ! empty( $args['skip_missing'] ) );
	}

	/**
	 * Kind of element as the table names it ("post_product", "tax_product_cat"), from what
	 * callers pass: a full kind, a post type or a taxonomy.
	 */
	private static function kind( string $type ): string {
		if ( post_type_exists( $type ) ) {
			return 'post_' . $type;
		}
		if ( taxonomy_exists( $type ) ) {
			return 'tax_' . $type;
		}

		return $type;
	}

	/**
	 * The id of an element's version in a language.
	 *
	 * @param mixed $id
	 * @param mixed $type            Post type, taxonomy, or "post" / "any" for whatever post it is.
	 * @param mixed $return_original Whether to answer with the given id when there is no version.
	 * @param mixed $language        Language code; the language in force when empty.
	 * @return int|null
	 */
	public static function object_id( $id, $type = 'post', $return_original = false, $language = null ) {
		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return null;
		}
		$id       = (int) $id;
		$language = Languages::is_language( $language ) ? (string) $language : Languages::current_code();
		$type     = is_string( $type ) ? $type : 'post';

		if ( taxonomy_exists( $type ) && ! post_type_exists( $type ) ) {
			if ( null === Translations::term_language( $id, $type ) ) {
				return $id;
			}
			$version = Translations::term_version( $id, $type, $language );
		} else {
			if ( null === Translations::post_language( $id ) ) {
				return $id;
			}
			$version = Translations::post_version( $id, $language );
		}
		if ( $version ) {
			return $version;
		}

		return $return_original ? $id : null;
	}

	/**
	 * @param mixed $value
	 * @param mixed $id           Post id, or term_taxonomy_id for a term.
	 * @param mixed $element_type Kind: "post_product", "tax_product_cat".
	 * @return int|null
	 */
	public static function element_trid( $value, $id, $element_type = 'post_post' ) {
		$trid = Translations::trid( self::kind( (string) $element_type ), (int) $id );

		return $trid ? $trid : null;
	}

	/**
	 * @param mixed $value
	 * @param mixed $trid
	 * @param mixed $element_type
	 * @return array<string,object> Language => object with element_id, language_code,
	 *                              source_language_code, element_type, original, trid.
	 */
	public static function element_translations( $value, $trid, $element_type = 'post_post' ): array {
		$kind = self::kind( (string) $element_type );
		$out  = [];
		foreach ( Translations::group( $kind, (int) $trid ) as $language => $element_id ) {
			$row              = Translations::row( $kind, $element_id );
			$out[ $language ] = (object) [
				'element_id'           => (string) $element_id,
				'language_code'        => $language,
				'source_language_code' => $row ? $row->source_language_code : null,
				'element_type'         => $kind,
				'original'             => $row && null === $row->source_language_code ? '1' : '0',
				'trid'                 => (string) (int) $trid,
			];
			if ( str_starts_with( $kind, 'post_' ) ) {
				$post = get_post( $element_id );
				if ( $post instanceof \WP_Post ) {
					$out[ $language ]->post_title  = $post->post_title;
					$out[ $language ]->post_status = $post->post_status;
				}
			}
		}

		return $out;
	}

	/**
	 * @param mixed $value
	 * @param mixed $args  [ 'element_id' => id, 'element_type' => kind, post type or taxonomy ].
	 * @return string|null
	 */
	public static function element_language_code( $value, $args ) {
		if ( ! is_array( $args ) || empty( $args['element_id'] ) ) {
			return null;
		}

		return Translations::language( self::kind( (string) ( $args['element_type'] ?? 'post' ) ), (int) $args['element_id'] );
	}

	/**
	 * @param mixed $value
	 * @param mixed $args
	 * @return object|null
	 */
	public static function element_language_details( $value, $args ) {
		if ( ! is_array( $args ) || empty( $args['element_id'] ) ) {
			return null;
		}
		$kind = self::kind( (string) ( $args['element_type'] ?? 'post' ) );
		$row  = Translations::row( $kind, (int) $args['element_id'] );
		if ( ! $row ) {
			return null;
		}

		return (object) [
			'element_id'           => (string) (int) $args['element_id'],
			'trid'                 => (string) $row->trid,
			'language_code'        => $row->language_code,
			'source_language_code' => $row->source_language_code,
		];
	}

	/**
	 * @param mixed $value
	 * @param mixed $post_id
	 * @return array<string,mixed>|null
	 */
	public static function post_language_details( $value, $post_id ) {
		$language = Translations::post_language( (int) $post_id );
		if ( null === $language || ! Languages::is_language( $language ) ) {
			return null;
		}
		$all = Languages::all();

		return [
			'language_code'      => $language,
			'locale'             => $all[ $language ]['locale'],
			'text_direction'     => false,
			'display_name'       => Languages::current_code() === $language ? $all[ $language ]['name'] : $all[ $language ]['english_name'],
			'native_name'        => $all[ $language ]['name'],
			'different_language' => Languages::current_code() !== $language,
		];
	}

	/**
	 * @param mixed $value
	 * @param mixed $post_type
	 */
	public static function is_translated_post_type( $value, $post_type ): bool {
		return (bool) Queries::mode_of_post_type( (string) $post_type );
	}

	/**
	 * @param mixed $value
	 * @param mixed $taxonomy
	 */
	public static function is_translated_taxonomy( $value, $taxonomy ): bool {
		return (bool) Queries::mode_of_taxonomy( (string) $taxonomy );
	}

	/**
	 * @param mixed $url
	 * @param mixed $language
	 * @return mixed
	 */
	public static function permalink( $url, $language = null ) {
		if ( ! is_string( $url ) ) {
			return $url;
		}

		return Links::convert( $url, Languages::is_language( $language ) ? (string) $language : Languages::current_code() );
	}

	/**
	 * @param mixed $url
	 */
	public static function home_url( $url ): string {
		return Links::home( Languages::current_code() );
	}

	/**
	 * @param mixed $original
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $language
	 * @return mixed
	 */
	public static function translate_single_string( $original, $context, $name, $language = null ) {
		if ( ! is_string( $context ) || ! is_string( $name ) ) {
			return $original;
		}

		return Strings::translate( $original, $context, $name, is_string( $language ) ? $language : null );
	}
}
