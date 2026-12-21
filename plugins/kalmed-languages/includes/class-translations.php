<?php
/**
 * Which element is the language version of which: reads the table icl_translations.
 *
 * One row of the table says: element (post, term), its kind ("post_product", "tax_product_cat"),
 * its language and its group (trid). Elements of one group are versions of each other. For a
 * term the table keeps the term_taxonomy_id, not the term_id; the term methods here take and
 * return term ids.
 *
 * Rows are remembered for the length of the request.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Translations {

	/** @var array<string,array<int,object|false>> Kind => element id => row, or false when there is none. */
	private static array $rows = [];

	/** @var array<string,array<int,array<string,int>>> Kind => trid => language => element id. */
	private static array $groups = [];

	public static function flush(): void {
		self::$rows   = [];
		self::$groups = [];
	}

	/**
	 * @return object|null Row with trid, language_code, source_language_code.
	 */
	public static function row( string $kind, int $id ): ?object {
		if ( $id <= 0 || '' === $kind ) {
			return null;
		}
		if ( ! isset( self::$rows[ $kind ][ $id ] ) ) {
			global $wpdb;
			$table = Settings::table( 'translations' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT trid, language_code, source_language_code FROM {$table} WHERE element_id = %d AND element_type = %s LIMIT 1", $id, $kind ) );
			self::$rows[ $kind ][ $id ] = $row && null !== $row->language_code ? $row : false;
		}

		return self::$rows[ $kind ][ $id ] ?: null;
	}

	public static function language( string $kind, int $id ): ?string {
		$row = self::row( $kind, $id );

		return $row ? (string) $row->language_code : null;
	}

	public static function trid( string $kind, int $id ): int {
		$row = self::row( $kind, $id );

		return $row ? (int) $row->trid : 0;
	}

	/**
	 * @return array<string,int> Language => element id, for every member of the group.
	 */
	public static function group( string $kind, int $trid ): array {
		if ( $trid <= 0 || '' === $kind ) {
			return [];
		}
		if ( ! isset( self::$groups[ $kind ][ $trid ] ) ) {
			global $wpdb;
			$table = Settings::table( 'translations' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT element_id, language_code, source_language_code FROM {$table} WHERE trid = %d AND element_type = %s AND element_id IS NOT NULL", $trid, $kind ) );
			$group = [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$group[ (string) $row->language_code ] = (int) $row->element_id;
				$row->trid                             = $trid;
				self::$rows[ $kind ][ (int) $row->element_id ] = $row;
			}
			self::$groups[ $kind ][ $trid ] = $group;
		}

		return self::$groups[ $kind ][ $trid ];
	}

	/**
	 * @return array<string,int> Language => element id of every version, the element itself included.
	 */
	public static function versions( string $kind, int $id ): array {
		return self::group( $kind, self::trid( $kind, $id ) );
	}

	/**
	 * @return int The element's version in the given language; 0 when there is none.
	 */
	public static function version( string $kind, int $id, string $language ): int {
		$row = self::row( $kind, $id );
		if ( ! $row ) {
			return 0;
		}
		if ( $row->language_code === $language ) {
			return $id;
		}

		return self::group( $kind, (int) $row->trid )[ $language ] ?? 0;
	}

	/**
	 * Reads the rows of many posts with one query, so that a list of posts does not cost a query
	 * per address.
	 *
	 * @param \WP_Post[] $posts
	 */
	public static function prime_posts( array $posts ): void {
		$missing = [];
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && ! isset( self::$rows[ 'post_' . $post->post_type ][ $post->ID ] ) ) {
				$missing[ (int) $post->ID ] = 'post_' . $post->post_type;
			}
		}
		if ( count( $missing ) < 2 ) {
			return;
		}
		global $wpdb;
		$table = Settings::table( 'translations' );
		$ids   = implode( ',', array_map( 'intval', array_keys( $missing ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT element_id, element_type, trid, language_code, source_language_code FROM {$table} WHERE element_id IN ({$ids}) AND element_type LIKE 'post\\_%'" );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$id = (int) $row->element_id;
			if ( isset( $missing[ $id ] ) && $missing[ $id ] === $row->element_type && null !== $row->language_code ) {
				self::$rows[ $row->element_type ][ $id ] = $row;
				unset( $missing[ $id ] );
			}
		}
		foreach ( $missing as $id => $kind ) {
			self::$rows[ $kind ][ $id ] = false;
		}
	}

	/**
	 * Reads every row of one kind with one query. For work that walks through a whole post type
	 * or taxonomy (a sitemap).
	 */
	public static function prime_kind( string $kind ): void {
		static $done = [];
		if ( '' === $kind || isset( $done[ $kind ] ) ) {
			return;
		}
		$done[ $kind ] = true;
		global $wpdb;
		$table = Settings::table( 'translations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT element_id, trid, language_code, source_language_code FROM {$table} WHERE element_type = %s AND element_id IS NOT NULL AND language_code IS NOT NULL", $kind ) );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$id   = (int) $row->element_id;
			$trid = (int) $row->trid;
			self::$rows[ $kind ][ $id ]                                   = $row;
			self::$groups[ $kind ][ $trid ][ (string) $row->language_code ] = $id;
		}
	}

	// Writing.

	/**
	 * Gives an element its language and its group.
	 *
	 * With $trid = 0 a new element starts a group of its own and an element that already has a row
	 * keeps its group. With a $trid the element joins that group, as the version in $language; the
	 * call fails when the group already has another element in that language.
	 *
	 * Finding the next free group number and inserting the row happen under one named database
	 * lock: two requests that created elements at the same moment would otherwise get the same
	 * number and become "versions" of each other.
	 *
	 * @param string|null $source Language the version was made from; null for the first element of a group.
	 * @return int The element's trid; 0 when nothing was written.
	 */
	public static function assign( string $kind, int $id, string $language, int $trid = 0, ?string $source = null ): int {
		global $wpdb;

		if ( $id <= 0 || '' === $kind || strlen( $kind ) > 60 || ! Languages::is_language( $language ) ) {
			return 0;
		}
		if ( null !== $source && ( ! Languages::is_language( $source ) || $source === $language ) ) {
			$source = null;
		}
		$table = Settings::table( 'translations' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK('kalmed_languages_trid', 10)" ) ) {
			return 0;
		}
		try {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT translation_id, trid, language_code, source_language_code FROM {$table} WHERE element_id = %d AND element_type = %s LIMIT 1", $id, $kind ) );
			if ( $existing && 0 === $trid && null === $source && $existing->source_language_code !== $language ) {
				// Only the language changes: what the element was made from stays as recorded.
				$source = $existing->source_language_code;
			}
			$target   = $trid > 0 ? $trid : ( $existing ? (int) $existing->trid : 0 );

			if ( $target > 0 ) {
				// The place of this language in the group must be free, or already this element's.
				$holder = $wpdb->get_var( $wpdb->prepare( "SELECT element_id FROM {$table} WHERE trid = %d AND language_code = %s AND element_type = %s LIMIT 1", $target, $language, $kind ) );
				if ( null !== $holder && (int) $holder !== $id ) {
					return 0;
				}
				// A group number belongs to one kind of element.
				$foreign = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE trid = %d AND element_type <> %s", $target, $kind ) );
				if ( (int) $foreign > 0 ) {
					return 0;
				}
			} else {
				$target = 1 + (int) $wpdb->get_var( "SELECT MAX(trid) FROM {$table}" );
			}

			if ( $existing ) {
				$done = $wpdb->update(
					$table,
					[
						'trid'                 => $target,
						'language_code'        => $language,
						'source_language_code' => $source,
					],
					[ 'translation_id' => (int) $existing->translation_id ]
				);
			} else {
				$done = $wpdb->insert(
					$table,
					[
						'element_type'         => $kind,
						'element_id'           => $id,
						'trid'                 => $target,
						'language_code'        => $language,
						'source_language_code' => $source,
					]
				);
			}
		} finally {
			$wpdb->query( "SELECT RELEASE_LOCK('kalmed_languages_trid')" );
		}
		// phpcs:enable

		self::flush();

		return false === $done ? 0 : $target;
	}

	/**
	 * Makes $id the version of $source_id in $language: same kind, the group of $source_id.
	 *
	 * @return int The group's trid; 0 when the source has no language or the place is taken.
	 */
	public static function link( string $kind, int $id, int $source_id, string $language ): int {
		$source = self::row( $kind, $source_id );
		if ( ! $source || $id === $source_id ) {
			return 0;
		}

		$trid = self::assign( $kind, $id, $language, (int) $source->trid, (string) $source->language_code );
		if ( $trid ) {
			/**
			 * An element has just become the language version of another one.
			 *
			 * @param string $kind      "post_product", "tax_product_cat" …
			 * @param int    $id        The new version (for a term: its term_taxonomy_id).
			 * @param int    $source_id The element it is a version of.
			 * @param string $language  Language of the new version.
			 */
			do_action( 'kalmed_languages_linked', $kind, $id, $source_id, $language );
		}

		return $trid;
	}

	/**
	 * Forgets an element that no longer exists.
	 */
	public static function remove( string $kind, int $id ): void {
		global $wpdb;

		if ( $id <= 0 || '' === $kind ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			Settings::table( 'translations' ),
			[
				'element_type' => $kind,
				'element_id'   => $id,
			]
		);
		self::flush();
	}

	// Posts.

	public static function post_kind( int $post_id ): string {
		$type = get_post_type( $post_id );

		return $type ? 'post_' . $type : '';
	}

	public static function post_language( int $post_id ): ?string {
		return self::language( self::post_kind( $post_id ), $post_id );
	}

	public static function post_version( int $post_id, string $language ): int {
		return self::version( self::post_kind( $post_id ), $post_id, $language );
	}

	// Terms.

	private static function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		$term = get_term( $term_id, $taxonomy );

		return $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
	}

	/**
	 * Read straight from the table: a term query would pass through this plugin's own language
	 * filter and hide the term of the other language.
	 */
	private static function term_id_of( int $term_taxonomy_id ): int {
		static $known = [];
		if ( ! isset( $known[ $term_taxonomy_id ] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$known[ $term_taxonomy_id ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $term_taxonomy_id ) );
		}

		return $known[ $term_taxonomy_id ];
	}

	public static function term_language( int $term_id, string $taxonomy ): ?string {
		return self::language( 'tax_' . $taxonomy, self::term_taxonomy_id( $term_id, $taxonomy ) );
	}

	/**
	 * @return int Term id of the term's version in the given language; 0 when there is none.
	 */
	public static function term_version( int $term_id, string $taxonomy, string $language ): int {
		$own = self::term_taxonomy_id( $term_id, $taxonomy );
		$tt  = self::version( 'tax_' . $taxonomy, $own, $language );
		if ( ! $tt ) {
			return 0;
		}
		if ( $tt === $own ) {
			return $term_id;
		}
		return self::term_id_of( $tt );
	}

	/**
	 * @return array<string,int> Language => term id of every version of the term.
	 */
	public static function term_versions( int $term_id, string $taxonomy ): array {
		$out = [];
		foreach ( self::versions( 'tax_' . $taxonomy, self::term_taxonomy_id( $term_id, $taxonomy ) ) as $language => $tt ) {
			$id = self::term_id_of( $tt );
			if ( $id ) {
				$out[ $language ] = $id;
			}
		}

		return $out;
	}
}
