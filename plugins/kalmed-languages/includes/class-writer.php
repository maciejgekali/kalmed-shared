<?php
/**
 * Keeps the table of language versions in step with what is created and deleted on the site.
 *
 * - A new post or term of a translated kind gets its language and a group of its own.
 * - A deleted post or term loses its row.
 * - Two posts may have the same address name when they are in different languages
 *   (/produkt/apap/ and /en/product/apap/).
 * - With "sync_delete" on (as it was in WPML), moving a post to the trash, restoring it and
 *   deleting it takes its language versions along.
 *
 * Making an element the version of another one is a separate, deliberate step:
 * Translations::link().
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Writer {

	/** Post types whose versions are never trashed or deleted together: each menu is edited on its own. */
	private const NOT_DELETED_TOGETHER = [ 'nav_menu_item' ];

	/** Language given to everything created inside with_language(). */
	private static ?string $forced = null;

	/** Above zero while this class itself trashes, restores or deletes the versions of a post. */
	private static int $busy = 0;

	/** @var array<int,int[]> Post being deleted => its versions, read before its row is gone. */
	private static array $doomed = [];

	public static function register(): void {
		add_action( 'wp_insert_post', [ self::class, 'post_saved' ], 1, 3 );
		add_action( 'add_attachment', [ self::class, 'attachment_added' ], 1 );
		add_action( 'wp_update_nav_menu_item', [ self::class, 'menu_item_saved' ], 1, 2 );
		add_action( 'created_term', [ self::class, 'term_created' ], 1, 3 );
		add_action( 'before_delete_post', [ self::class, 'before_delete' ], 1 );
		add_action( 'delete_attachment', [ self::class, 'before_delete' ], 1 );
		add_action( 'deleted_post', [ self::class, 'post_deleted' ], 10, 2 );
		add_action( 'delete_term', [ self::class, 'term_deleted' ], 10, 3 );
		add_action( 'trashed_post', [ self::class, 'post_trashed' ] );
		add_action( 'untrashed_post', [ self::class, 'post_untrashed' ] );
		add_filter( 'wp_unique_post_slug', [ self::class, 'unique_slug' ], 10, 6 );
		add_filter( 'wp_unique_term_slug', [ self::class, 'unique_term_slug' ], 10, 2 );
	}

	/**
	 * Runs $callback with every post and term it creates put in $language, whatever the language
	 * of the request: the way to create the English version of something from a Polish screen.
	 * The language in force is switched as well, so that what $callback looks up (categories,
	 * pages named in options) is found in that language – and only in that language: content of
	 * the default language shown elsewhere for want of a version is not found.
	 *
	 * @return mixed What $callback returned.
	 */
	public static function with_language( string $language, callable $callback ) {
		if ( ! Languages::is_language( $language ) ) {
			return $callback();
		}
		$previous     = self::$forced;
		$in_force     = Languages::current();
		self::$forced = $language;
		Languages::switch_to( $language );
		Queries::strict( true );
		try {
			return $callback();
		} finally {
			Queries::strict( false );
			self::$forced = $previous;
			Languages::switch_to( $in_force );
		}
	}

	/**
	 * The language a post without a row should have.
	 *
	 * @param bool $new False for a post that existed before without a row: such a post has counted
	 *                  as content of the default language all along.
	 */
	private static function language_for( int $post_parent, bool $new ): string {
		if ( null !== self::$forced ) {
			return self::$forced;
		}
		// A variation belongs to its product, a child page to its parent, a file to the post it
		// was added to.
		if ( $post_parent > 0 ) {
			$language = Translations::post_language( $post_parent );
			if ( null !== $language ) {
				return $language;
			}
		}

		return $new ? Languages::current_code() : Languages::default();
	}

	// Creating.

	/**
	 * @param mixed $post_id
	 * @param mixed $post
	 * @param mixed $update
	 */
	public static function post_saved( $post_id, $post = null, $update = false ): void {
		if ( ! $post instanceof \WP_Post || ! Queries::mode_of_post_type( $post->post_type ) ) {
			return;
		}
		$kind = 'post_' . $post->post_type;
		if ( null === Translations::row( $kind, (int) $post->ID ) ) {
			Translations::assign( $kind, (int) $post->ID, self::language_for( (int) $post->post_parent, ! $update ) );
		}
	}

	/**
	 * WordPress does not run "wp_insert_post" for a file added to the media library.
	 *
	 * @param mixed $post_id
	 */
	public static function attachment_added( $post_id ): void {
		self::post_saved( $post_id, get_post( (int) $post_id ), false );
	}

	/**
	 * An entry of a menu is in the language of its menu, whatever screen it was added on.
	 *
	 * @param mixed $menu_id
	 * @param mixed $item_id
	 */
	public static function menu_item_saved( $menu_id, $item_id ): void {
		if ( ! Queries::mode_of_post_type( 'nav_menu_item' ) || ! is_numeric( $menu_id ) || ! is_numeric( $item_id ) || (int) $menu_id <= 0 ) {
			return;
		}
		$language = Translations::term_language( (int) $menu_id, 'nav_menu' );
		if ( null !== $language && Translations::language( 'post_nav_menu_item', (int) $item_id ) !== $language ) {
			// Refused, and rightly, when the entry's group already has an entry in that language.
			Translations::assign( 'post_nav_menu_item', (int) $item_id, $language );
		}
	}

	/**
	 * @param mixed $term_id
	 * @param mixed $term_taxonomy_id
	 * @param mixed $taxonomy
	 */
	public static function term_created( $term_id, $term_taxonomy_id = 0, $taxonomy = '' ): void {
		if ( ! is_string( $taxonomy ) || ! Queries::mode_of_taxonomy( $taxonomy ) || (int) $term_taxonomy_id <= 0 ) {
			return;
		}
		$kind = 'tax_' . $taxonomy;
		if ( null === Translations::row( $kind, (int) $term_taxonomy_id ) ) {
			Translations::assign( $kind, (int) $term_taxonomy_id, self::$forced ?? Languages::current_code() );
		}
	}

	// Deleting.

	private static function deletes_together( string $post_type ): bool {
		return ! empty( ( Settings::get() ?? [] )['sync_delete'] ) && Queries::mode_of_post_type( $post_type ) && ! in_array( $post_type, self::NOT_DELETED_TOGETHER, true );
	}

	/**
	 * @return int[] The other versions of a post.
	 */
	private static function others( \WP_Post $post ): array {
		$others = [];
		foreach ( Translations::versions( 'post_' . $post->post_type, (int) $post->ID ) as $id ) {
			if ( $id !== (int) $post->ID && get_post_type( $id ) === $post->post_type ) {
				$others[] = $id;
			}
		}

		return $others;
	}

	/**
	 * Remembers the versions of a post that is about to be deleted; they are deleted once it is
	 * gone. Copies of one file in the media library go together (the file itself is deleted with
	 * the first of them); a version with a file of its own stays.
	 *
	 * @param mixed $post_id
	 */
	public static function before_delete( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( self::$busy || ! $post instanceof \WP_Post || ! self::deletes_together( $post->post_type ) ) {
			return;
		}
		$others = self::others( $post );
		if ( 'attachment' === $post->post_type ) {
			$file   = (string) get_post_meta( $post->ID, '_wp_attached_file', true );
			$others = array_values( array_filter( $others, static fn( int $id ): bool => '' !== $file && (string) get_post_meta( $id, '_wp_attached_file', true ) === $file ) );
		}
		if ( $others ) {
			self::$doomed[ (int) $post->ID ] = $others;
		}
	}

	/**
	 * @param mixed $post_id
	 * @param mixed $post
	 */
	public static function post_deleted( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post instanceof \WP_Post ) {
			Translations::remove( 'post_' . $post->post_type, $post_id );
		}
		$others = self::$doomed[ $post_id ] ?? [];
		unset( self::$doomed[ $post_id ] );
		if ( ! $others ) {
			return;
		}
		++self::$busy;
		try {
			foreach ( $others as $other ) {
				if ( get_post( $other ) ) {
					wp_delete_post( $other, true );
				}
			}
		} finally {
			--self::$busy;
		}
	}

	/**
	 * @param mixed $term_id
	 * @param mixed $term_taxonomy_id
	 * @param mixed $taxonomy
	 */
	public static function term_deleted( $term_id, $term_taxonomy_id = 0, $taxonomy = '' ): void {
		if ( is_string( $taxonomy ) && '' !== $taxonomy && (int) $term_taxonomy_id > 0 ) {
			Translations::remove( 'tax_' . $taxonomy, (int) $term_taxonomy_id );
		}
	}

	/**
	 * @param mixed $post_id
	 */
	public static function post_trashed( $post_id ): void {
		self::follow( (int) $post_id, true );
	}

	/**
	 * @param mixed $post_id
	 */
	public static function post_untrashed( $post_id ): void {
		self::follow( (int) $post_id, false );
	}

	private static function follow( int $post_id, bool $to_trash ): void {
		$post = get_post( $post_id );
		if ( self::$busy || ! $post instanceof \WP_Post || 'attachment' === $post->post_type || ! self::deletes_together( $post->post_type ) ) {
			return;
		}
		++self::$busy;
		try {
			foreach ( self::others( $post ) as $other ) {
				$in_trash = 'trash' === get_post_status( $other );
				if ( $to_trash && ! $in_trash ) {
					wp_trash_post( $other );
				} elseif ( ! $to_trash && $in_trash ) {
					wp_untrash_post( $other );
				}
			}
		} finally {
			--self::$busy;
		}
	}

	// Address names.

	/**
	 * WordPress adds "-2" to the address name of a post when another post of the same type has
	 * that name. Posts in different languages never meet at one address, so here they may share
	 * the name – as the Polish and the English version of a product named after its brand do.
	 *
	 * The original name is given back only when every post that has it is in another language and
	 * WordPress had no other reason to change it.
	 *
	 * @param mixed $slug
	 * @param mixed $post_id
	 * @param mixed $post_status
	 * @param mixed $post_type
	 * @param mixed $post_parent
	 * @param mixed $original_slug
	 * @return mixed
	 */
	public static function unique_slug( $slug, $post_id = 0, $post_status = '', $post_type = '', $post_parent = 0, $original_slug = '' ) {
		global $wpdb, $wp_rewrite;

		if ( ! is_string( $slug ) || ! is_string( $original_slug ) || '' === $original_slug || $slug === $original_slug ) {
			return $slug;
		}
		if ( ! is_string( $post_type ) || 'attachment' === $post_type || ! Queries::mode_of_post_type( $post_type ) ) {
			return $slug;
		}
		$post_id      = (int) $post_id;
		$post_parent  = (int) $post_parent;
		$hierarchical = is_post_type_hierarchical( $post_type );

		// The reasons WordPress has apart from another post with the same name.
		$feeds = $wp_rewrite instanceof \WP_Rewrite && is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : [];
		if ( in_array( $original_slug, $feeds, true ) || 'embed' === $original_slug || preg_match( '/^[0-9]+$/', $original_slug ) ) {
			return $slug;
		}
		if ( $hierarchical ) {
			$base = $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->pagination_base : 'page';
			if ( preg_match( '@^(' . preg_quote( $base, '@' ) . ')?\d+$@', $original_slug ) || apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $original_slug, $post_type, $post_parent ) ) {
				return $slug;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$holders = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_name = %s AND post_type IN ( %s, 'attachment' ) AND ID != %d AND post_parent = %d", $original_slug, $post_type, $post_id, $post_parent ) );
		} else {
			if ( apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $original_slug, $post_type ) ) {
				return $slug;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$holders = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID != %d", $original_slug, $post_type, $post_id ) );
		}
		if ( ! is_array( $holders ) || ! $holders ) {
			return $slug;
		}

		$language = $post_id > 0 ? Translations::language( 'post_' . $post_type, $post_id ) : null;
		$language = $language ?? self::language_for( $post_parent, 0 === $post_id );
		foreach ( $holders as $holder ) {
			if ( $holder->post_type !== $post_type ) {
				return $slug;
			}
			if ( ( Translations::language( 'post_' . $post_type, (int) $holder->ID ) ?? Languages::default() ) === $language ) {
				return $slug;
			}
		}

		return $original_slug;
	}

	/**
	 * A term's address name stays unique in its taxonomy across the languages, as WordPress
	 * expects and as WPML kept it: a category named the same in both languages gets the language
	 * code added ("uncategorized-en"). WordPress checks only the terms of the language in force.
	 *
	 * @param mixed $slug
	 * @param mixed $term Object with the term's fields; a new term has no term_id yet.
	 * @return mixed
	 */
	public static function unique_term_slug( $slug, $term = null ) {
		global $wpdb;

		$taxonomy = is_object( $term ) && isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
		if ( ! is_string( $slug ) || '' === $slug || '' === $taxonomy || ! Queries::mode_of_taxonomy( $taxonomy ) ) {
			return $slug;
		}
		$own   = isset( $term->term_id ) ? (int) $term->term_id : 0;
		$taken = static function ( string $candidate ) use ( $wpdb, $taxonomy, $own ): bool {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id <> %d LIMIT 1", $candidate, $taxonomy, $own ) );
		};
		if ( ! $taken( $slug ) ) {
			return $slug;
		}
		$base      = $slug . '-' . ( self::$forced ?? Languages::current_code() );
		$candidate = $base;
		for ( $n = 2; $taken( $candidate ) && $n < 100; $n++ ) {
			$candidate = $base . '-' . $n;
		}

		return $candidate;
	}
}
