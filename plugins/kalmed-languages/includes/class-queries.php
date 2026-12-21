<?php
/**
 * Narrows queries to the language in force: posts, terms, the pages named in options (start
 * page, shop, cart …) and the menus assigned to the theme's menu places.
 *
 * A post or term of a translated kind without a row in icl_translations counts as content of
 * the default language.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Queries {

	/** Options that hold the id of a page; each language gets its version of that page. */
	private const PAGE_OPTIONS = [
		'page_on_front',
		'page_for_posts',
		'wp_page_for_privacy_policy',
		'woocommerce_shop_page_id',
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
		'woocommerce_terms_page_id',
		'woocommerce_refund_returns_page_id',
	];

	/** Argument of a term query that asks for terms of every language. */
	public const ALL_LANGUAGES = 'kalmed_languages_all';

	/** Above zero while an option is read as stored. */
	private static int $raw = 0;

	/** Above zero while options are translated even on a screen of the panel. */
	private static int $forced = 0;

	/** Above zero while queries show only the content of the language in force, without the fallback. */
	private static int $strict = 0;

	public static function register(): void {
		add_filter( 'posts_join', [ self::class, 'posts_join' ], 10, 2 );
		add_filter( 'posts_where', [ self::class, 'posts_where' ], 10, 2 );
		add_filter( 'the_posts', [ self::class, 'prime' ], 1 );
		add_filter( 'terms_clauses', [ self::class, 'terms_clauses' ], 10, 3 );
		add_filter( 'term_exists_default_query_args', [ self::class, 'term_exists_args' ] );
		add_filter( 'theme_mod_nav_menu_locations', [ self::class, 'menu_locations' ] );
		add_filter( 'wp_nav_menu_args', [ self::class, 'menu_args' ] );
		add_filter( 'wp_get_nav_menu_object', [ self::class, 'menu_object' ] );

		/** Lets a site add its own options that hold a page id. */
		$options = apply_filters( 'kalmed_languages_page_options', self::PAGE_OPTIONS );
		foreach ( is_array( $options ) ? $options : [] as $option ) {
			add_filter( 'option_' . $option, [ self::class, 'page_option' ] );
		}
	}

	// Settings helpers.

	/**
	 * @return int 0 = the post type has no language versions, otherwise Settings::MODE_*.
	 */
	public static function mode_of_post_type( string $post_type ): int {
		return (int) ( ( Settings::get() ?? [] )['post_types'][ $post_type ] ?? 0 );
	}

	public static function mode_of_taxonomy( string $taxonomy ): int {
		return (int) ( ( Settings::get() ?? [] )['taxonomies'][ $taxonomy ] ?? 0 );
	}

	/**
	 * @param array<string,int> $modes
	 * @return array{0:string,1:string} SQL lists: every translated name, and the names with fallback.
	 */
	private static function sql_lists( array $modes ): array {
		$all      = [];
		$fallback = [];
		foreach ( $modes as $name => $mode ) {
			$all[] = "'" . esc_sql( (string) $name ) . "'";
			if ( Settings::MODE_FALLBACK === $mode ) {
				$fallback[] = "'" . esc_sql( (string) $name ) . "'";
			}
		}

		return [ implode( ',', $all ), implode( ',', $fallback ) ];
	}

	/**
	 * The condition "this element is shown in the language in force".
	 *
	 * @param string $alias   Alias of the joined row of icl_translations.
	 * @param string $column  Column holding the post type or taxonomy of the element.
	 * @param array<string,int> $modes
	 */
	private static function condition( string $alias, string $column, array $modes ): string {
		$language = esc_sql( Languages::current_code() );
		$default  = esc_sql( Languages::default() );
		$table    = Settings::table( 'translations' );

		[ $all, $fallback ] = self::sql_lists( $modes );
		if ( '' === $all ) {
			return '1=1';
		}

		$parts = [ "{$alias}.language_code = '{$language}'", "{$column} NOT IN ({$all})" ];
		if ( $language === $default ) {
			$parts[] = "{$alias}.language_code IS NULL";
		} elseif ( '' !== $fallback && 0 === self::$strict ) {
			// Kinds shown in the default language where the version is missing.
			$parts[] = "( {$column} IN ({$fallback}) AND ( {$alias}.language_code IS NULL OR ( {$alias}.language_code = '{$default}' AND NOT EXISTS ( SELECT 1 FROM {$table} kl_other WHERE kl_other.trid = {$alias}.trid AND kl_other.element_type = {$alias}.element_type AND kl_other.language_code = '{$language}' AND kl_other.element_id IS NOT NULL ) ) ) )";
		}

		return '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * While content is being created in a language, a lookup must find only what really is in that
	 * language. Without this the English category "Uncategorized" could not be created while the
	 * Polish one of the same name, shown on English pages for want of a version, is in the way.
	 * Every call with true needs its call with false.
	 */
	public static function strict( bool $on ): void {
		self::$strict = max( 0, self::$strict + ( $on ? 1 : -1 ) );
	}

	// Posts.

	/**
	 * Whether the query should be narrowed. Not when the caller asked for no filters, when all
	 * languages are in force, or when only untranslated post types are asked for (orders …).
	 */
	private static function applies_to( \WP_Query $query ): bool {
		if ( Languages::ALL === Languages::current() || $query->get( 'suppress_filters' ) ) {
			return false;
		}
		$types = $query->get( 'post_type' );
		if ( '' === $types || null === $types || 'any' === $types ) {
			return true;
		}
		foreach ( (array) $types as $type ) {
			if ( 'any' === $type || self::mode_of_post_type( (string) $type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $join
	 * @param mixed $query
	 * @return mixed
	 */
	public static function posts_join( $join, $query ) {
		if ( ! is_string( $join ) || ! $query instanceof \WP_Query || ! self::applies_to( $query ) ) {
			return $join;
		}
		global $wpdb;
		$table = Settings::table( 'translations' );

		return $join . " LEFT JOIN {$table} kl_t ON kl_t.element_id = {$wpdb->posts}.ID AND kl_t.element_type = CONCAT('post_', {$wpdb->posts}.post_type)";
	}

	/**
	 * @param mixed $where
	 * @param mixed $query
	 * @return mixed
	 */
	public static function posts_where( $where, $query ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || ! self::applies_to( $query ) ) {
			return $where;
		}
		global $wpdb;

		return $where . ' AND ' . self::condition( 'kl_t', "{$wpdb->posts}.post_type", ( Settings::get() ?? [] )['post_types'] ?? [] );
	}

	/**
	 * @param mixed $posts
	 * @return mixed
	 */
	public static function prime( $posts ) {
		if ( is_array( $posts ) ) {
			Translations::prime_posts( $posts );
		}

		return $posts;
	}

	// Terms.

	/**
	 * @param mixed $clauses
	 * @param mixed $taxonomies
	 * @param mixed $args
	 * @return mixed
	 */
	public static function terms_clauses( $clauses, $taxonomies, $args ) {
		if ( ! is_array( $clauses ) || Languages::ALL === Languages::current() ) {
			return $clauses;
		}
		// WordPress's own question "does the term with this id exist?" (term_exists(): asked before
		// a term is given to a post, changed or deleted) must see the terms of every language –
		// otherwise a category of the English version could not be set or deleted from a Polish
		// screen. The question is marked in term_exists_args(). Asked by name it stays narrowed: a
		// tag typed on an English product must not turn out to be the Polish tag of the same name.
		if ( is_array( $args ) && ! empty( $args[ self::ALL_LANGUAGES ] ) && ! empty( $args['include'] ) ) {
			return $clauses;
		}
		// Terms of given posts are already in the language of those posts.
		if ( is_array( $args ) && ! empty( $args['object_ids'] ) ) {
			return $clauses;
		}
		$modes = ( Settings::get() ?? [] )['taxonomies'] ?? [];
		$asked = array_filter( (array) $taxonomies, 'is_string' );
		if ( ! $modes || ( $asked && ! array_intersect( $asked, array_keys( $modes ) ) ) ) {
			return $clauses;
		}
		$table = Settings::table( 'translations' );

		$clauses['join']  = ( $clauses['join'] ?? '' ) . " LEFT JOIN {$table} kl_tt ON kl_tt.element_id = tt.term_taxonomy_id AND kl_tt.element_type = CONCAT('tax_', tt.taxonomy)";
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . self::condition( 'kl_tt', 'tt.taxonomy', $modes );

		return $clauses;
	}

	/**
	 * Marks the query term_exists() makes, so that terms_clauses() leaves it alone.
	 *
	 * @param mixed $defaults
	 * @return mixed
	 */
	public static function term_exists_args( $defaults ) {
		if ( is_array( $defaults ) ) {
			$defaults[ self::ALL_LANGUAGES ] = true;
		}

		return $defaults;
	}

	// Options and menus.

	/**
	 * An option exactly as stored, without the language version.
	 *
	 * @return mixed
	 */
	public static function raw_option( string $name ) {
		++self::$raw;
		try {
			return get_option( $name );
		} finally {
			--self::$raw;
		}
	}

	/**
	 * Whether texts and page ids of options are translated in this request: on the site and in
	 * background calls, never on the screens of the panel, where a settings form would otherwise
	 * save the translated value over the original.
	 */
	public static function translates_options(): bool {
		return 0 === self::$raw && Languages::ALL !== Languages::current() && ( self::$forced > 0 || ! is_admin() || wp_doing_ajax() );
	}

	/**
	 * Turns the translation of options on for a piece of work that runs on a screen of the panel
	 * but writes for a reader, not for a settings form: an e-mail sent when an order's status is
	 * changed. Every call with true needs its call with false.
	 */
	public static function force_options( bool $on ): void {
		self::$forced = max( 0, self::$forced + ( $on ? 1 : -1 ) );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function page_option( $value ) {
		if ( ! self::translates_options() || ! is_numeric( $value ) || (int) $value <= 0 ) {
			return $value;
		}
		$version = Translations::version( 'post_page', (int) $value, Languages::current_code() );

		return $version ? ( is_int( $value ) ? $version : (string) $version ) : $value;
	}

	/**
	 * @param mixed $locations Menu place => menu id (term id).
	 * @return mixed
	 */
	public static function menu_locations( $locations ) {
		if ( ! is_array( $locations ) || ! self::translates_options() ) {
			return $locations;
		}
		$language = Languages::current_code();
		foreach ( $locations as $place => $menu ) {
			if ( is_numeric( $menu ) && (int) $menu > 0 ) {
				$version = Translations::term_version( (int) $menu, 'nav_menu', $language );
				if ( $version ) {
					$locations[ $place ] = $version;
				}
			}
		}

		return $locations;
	}

	/**
	 * A menu asked for by id, name or address name comes back as its version in the language in
	 * force: a theme may remember the menu itself, not a menu place.
	 *
	 * @param mixed $menu
	 * @return mixed
	 */
	public static function menu_object( $menu ) {
		if ( ! $menu instanceof \WP_Term || ! self::translates_options() ) {
			return $menu;
		}
		$version = Translations::term_version( (int) $menu->term_id, 'nav_menu', Languages::current_code() );
		if ( $version && $version !== (int) $menu->term_id ) {
			$term = get_term( $version, 'nav_menu' );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}

		return $menu;
	}

	/**
	 * A menu named directly (a theme that remembers the menu itself, not a menu place) is replaced
	 * by its version in the language in force.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function menu_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['menu'] ) || ! self::translates_options() ) {
			return $args;
		}
		$menu = wp_get_nav_menu_object( $args['menu'] );
		if ( $menu instanceof \WP_Term ) {
			$version = Translations::term_version( (int) $menu->term_id, 'nav_menu', Languages::current_code() );
			if ( $version && $version !== (int) $menu->term_id ) {
				$args['menu'] = $version;
			}
		}

		return $args;
	}
}
