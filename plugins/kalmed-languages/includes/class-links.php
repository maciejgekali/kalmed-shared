<?php
/**
 * Addresses: the language directory (/en/), translated address bases (/produkt/ and /product/),
 * the address of every element in its own language, and the hreflang tags of a page.
 *
 * How a request in /en/ reaches WordPress: home_url() answers with /en at the end while the
 * request is English, and WordPress itself cuts the home path off the requested address before
 * it matches the rewrite rules. So no rewrite rule knows about languages.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Links {

	/** Paths that never get a language directory: files and entry points of WordPress itself. */
	private const NO_LANGUAGE = '~^/(?:wp-admin|wp-content|wp-includes)(?:/|$)|^/[a-z0-9_\-]+\.php(?:[/?#]|$)~i';

	/** @var array<int,array{kind:string,name:string,variants:array<string,string>}>|null */
	private static ?array $groups = null;

	public static function register(): void {
		add_filter( 'home_url', [ self::class, 'home_url' ], 1 );
		add_filter( 'post_link', [ self::class, 'post_link' ], 1, 2 );
		add_filter( 'page_link', [ self::class, 'post_link' ], 1, 2 );
		add_filter( 'post_type_link', [ self::class, 'post_link' ], 1, 2 );
		add_filter( 'attachment_link', [ self::class, 'post_link' ], 1, 2 );
		add_filter( 'term_link', [ self::class, 'term_link' ], 1, 3 );
		add_filter( 'option_rewrite_rules', [ self::class, 'rewrite_rules' ] );
		add_filter( 'rewrite_rules_array', [ self::class, 'rewrite_rules' ] );
		add_filter( 'request', [ self::class, 'page_of_request_language' ] );
		add_action( 'template_redirect', [ self::class, 'redirect_to_request_language' ], 1 );
		add_action( 'wp_head', [ self::class, 'hreflang' ], 1 );
	}

	// Building blocks.

	/**
	 * Splits an address of this site into the part before the language directory and the rest.
	 *
	 * @return array{0:string,1:string}|null Null for an address that is not of this site.
	 */
	private static function split( string $url ): ?array {
		static $home = null;
		if ( null === $home ) {
			$raw  = (string) get_option( 'home' );
			$home = [
				'authority' => strtolower( (string) preg_replace( '~^(?:[a-z][a-z0-9+.\-]*:)?//~i', '', (string) preg_replace( '~^((?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*).*$~is', '$1', $raw ) ) ),
				'path'      => rtrim( (string) wp_parse_url( $raw, PHP_URL_PATH ), '/' ),
			];
		}
		if ( ! preg_match( '~^((?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*)?(.*)$~is', $url, $m ) ) {
			return null;
		}
		$origin = $m[1];
		$rest   = $m[2];
		if ( '' !== $origin ) {
			if ( strtolower( (string) preg_replace( '~^(?:[a-z][a-z0-9+.\-]*:)?//~i', '', $origin ) ) !== $home['authority'] ) {
				return null;
			}
		} elseif ( '' === $rest || '/' !== $rest[0] ) {
			return null;
		}
		if ( '' !== $home['path'] ) {
			if ( ! str_starts_with( $rest, $home['path'] ) ) {
				return null;
			}
			$after = substr( $rest, strlen( $home['path'] ) );
			if ( '' !== $after && ! in_array( $after[0], [ '/', '?', '#' ], true ) ) {
				return null;
			}
			$origin .= $home['path'];
			$rest    = $after;
		}

		return [ $origin, $rest ];
	}

	private static function without_language( string $rest ): string {
		if ( preg_match( '~^/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)(?=[/?#]|$)~i', $rest, $m ) ) {
			$code = strtolower( $m[1] );
			if ( Languages::is_language( $code ) && Languages::default() !== $code ) {
				return substr( $rest, strlen( $m[0] ) );
			}
		}

		return $rest;
	}

	/**
	 * Gives an address of this site the language directory of the given language, and, when a
	 * group of address bases is given, the base of that language (/produkt/… ↔ /product/…).
	 * An address of another site, a file of WordPress or an unknown language comes back unchanged.
	 *
	 * @param array{variants:array<string,string>}|null $group
	 */
	public static function convert( string $url, string $language, ?array $group = null ): string {
		if ( ! Languages::is_language( $language ) ) {
			return $url;
		}
		$parts = self::split( $url );
		if ( null === $parts ) {
			return $url;
		}
		[ $origin, $rest ] = $parts;
		$rest              = self::without_language( $rest );
		if ( preg_match( self::NO_LANGUAGE, $rest ) ) {
			return $origin . $rest;
		}

		if ( $group && isset( $group['variants'][ $language ] ) ) {
			$wanted = $group['variants'][ $language ];
			foreach ( array_unique( array_values( $group['variants'] ) ) as $variant ) {
				if ( $variant !== $wanted && preg_match( '~^/' . preg_quote( $variant, '~' ) . '(?=[/?#]|$)~', $rest, $m ) ) {
					$rest = '/' . $wanted . substr( $rest, strlen( $m[0] ) );
					break;
				}
			}
		}

		if ( Languages::default() !== $language ) {
			if ( '' === $rest ) {
				$rest = '/';
			} elseif ( '/' !== $rest[0] ) {
				$rest = '/' . $rest;
			}
			$rest = '/' . $language . $rest;
		}

		return $origin . $rest;
	}

	/**
	 * The start address of a language, with the closing slash.
	 */
	public static function home( string $language ): string {
		return self::convert( trailingslashit( (string) get_option( 'home' ) ), $language );
	}

	/**
	 * Groups of address bases that mean the same in different languages.
	 *
	 * @return array<int,array{kind:string,name:string,variants:array<string,string>}>
	 */
	public static function groups(): array {
		if ( null === self::$groups ) {
			$groups = ( Settings::get() ?? [] )['slugs'] ?? [];
			/**
			 * Lets an integration add a group, for example the address of the shop page, which is
			 * the archive of products: [ 'kind' => 'archive', 'name' => 'product',
			 * 'variants' => [ 'pl' => 'sklep', 'en' => 'shop' ] ].
			 */
			$groups       = apply_filters( 'kalmed_languages_slug_groups', $groups );
			self::$groups = [];
			foreach ( is_array( $groups ) ? $groups : [] as $group ) {
				if ( is_array( $group ) && isset( $group['kind'], $group['name'], $group['variants'] ) && is_array( $group['variants'] ) && count( array_unique( $group['variants'] ) ) > 1 ) {
					self::$groups[] = $group;
				}
			}
		}

		return self::$groups;
	}

	/**
	 * @return array{kind:string,name:string,variants:array<string,string>}|null
	 */
	public static function group( string $kind, string $name ): ?array {
		foreach ( self::groups() as $group ) {
			if ( $group['kind'] === $kind && $group['name'] === $name ) {
				return $group;
			}
		}

		return null;
	}

	// Filters.

	/**
	 * @param mixed $url
	 * @return mixed
	 */
	public static function home_url( $url ) {
		$language = Languages::current_code();
		if ( ! is_string( $url ) || Languages::default() === $language ) {
			return $url;
		}

		return self::convert( $url, $language );
	}

	/**
	 * The address of a post is always in the post's own language, whatever the language of the
	 * request: an English product linked from a Polish page still lives under /en/product/.
	 *
	 * @param mixed $link
	 * @param mixed $post Post object or id.
	 * @return mixed
	 */
	public static function post_link( $link, $post ) {
		$post = get_post( $post );
		if ( ! is_string( $link ) || ! $post instanceof \WP_Post || ! Queries::mode_of_post_type( $post->post_type ) ) {
			return $link;
		}
		$language = Translations::language( 'post_' . $post->post_type, (int) $post->ID ) ?? Languages::default();

		// The start page of each language is its version of the page chosen as the start page.
		if ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) ) {
			$front = (int) Queries::raw_option( 'page_on_front' );
			if ( $front && ( $front === (int) $post->ID || Translations::version( 'post_page', $front, $language ) === (int) $post->ID ) ) {
				return self::home( $language );
			}
		}

		return self::convert( $link, $language, self::group( 'post_type', $post->post_type ) );
	}

	/**
	 * @param mixed $link
	 * @param mixed $term
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public static function term_link( $link, $term, $taxonomy ) {
		if ( ! is_string( $link ) || ! $term instanceof \WP_Term || ! Queries::mode_of_taxonomy( (string) $taxonomy ) ) {
			return $link;
		}
		$language = Translations::language( 'tax_' . $taxonomy, (int) $term->term_taxonomy_id ) ?? Languages::default();

		return self::convert( $link, $language, self::group( 'taxonomy', (string) $taxonomy ) );
	}

	/**
	 * Every rewrite rule that starts with a translated base gets a twin for each other variant
	 * of the base, placed just before it. The rules are then the same in every language, and
	 * which post answers is decided by the language filter of the query.
	 *
	 * @param mixed $rules
	 * @return mixed
	 */
	public static function rewrite_rules( $rules ) {
		if ( ! is_array( $rules ) || ! $rules ) {
			return $rules;
		}
		$twins = [];
		foreach ( self::groups() as $group ) {
			$variants = array_unique( array_values( $group['variants'] ) );
			foreach ( $variants as $from ) {
				foreach ( $variants as $to ) {
					if ( $from !== $to ) {
						$twins[ $from . '/' ][] = $to . '/';
					}
				}
			}
		}
		if ( ! $twins ) {
			return $rules;
		}

		$out = [];
		foreach ( $rules as $pattern => $target ) {
			foreach ( $twins as $from => $targets ) {
				if ( str_starts_with( (string) $pattern, $from ) ) {
					foreach ( $targets as $to ) {
						$twin = $to . substr( (string) $pattern, strlen( $from ) );
						if ( ! isset( $rules[ $twin ] ) && ! isset( $out[ $twin ] ) ) {
							$out[ $twin ] = $target;
						}
					}
				}
			}
			$out[ $pattern ] = $target;
		}

		return $out;
	}

	/**
	 * Two pages of different languages may have the same address name ("checkout" in both).
	 * WordPress then finds one of them by name, not necessarily the one in the language of the
	 * request. When the page it found has a version in the language of the request with the
	 * very same address, that version is asked for by its id instead.
	 *
	 * @param mixed $vars
	 * @return mixed
	 */
	public static function page_of_request_language( $vars ) {
		if ( ! is_array( $vars ) || empty( $vars['pagename'] ) || ! is_string( $vars['pagename'] ) || is_admin() ) {
			return $vars;
		}
		$page = get_page_by_path( $vars['pagename'] );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return $vars;
		}
		$language = Languages::current_code();
		$own      = Translations::language( 'post_page', (int) $page->ID );
		if ( null === $own || $own === $language ) {
			return $vars;
		}
		$version = Translations::version( 'post_page', (int) $page->ID, $language );
		if ( $version && get_page_uri( $version ) === trim( $vars['pagename'], '/' ) ) {
			unset( $vars['pagename'] );
			$vars['page_id'] = $version;
		}

		return $vars;
	}

	/**
	 * Sends a visitor who asked, in one language, for an address that belongs to the other
	 * language to the right address in the language of the request:
	 *
	 * - /product/apap-noc/ on the Polish side (English base, Polish product) → /produkt/apap-noc/;
	 * - /en/produkt/apap-noc/ or /en/?p=<Polish product> → the English version of that product;
	 * - /en/koszyk/ → /en/cart/.
	 *
	 * Without this the first would be a second address of the same page, and the others a 404 or
	 * a jump to the other language. Runs before the canonical redirect of WordPress.
	 */
	public static function redirect_to_request_language(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) || is_admin() || is_feed() || is_preview() || is_customize_preview() || Languages::ALL === Languages::current() ) {
			return;
		}
		$language = Languages::current_code();
		$target   = '';

		if ( is_404() ) {
			$target = self::version_of_missing( $language );
		} else {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			$parts = explode( '?', $uri, 2 );
			foreach ( self::groups() as $group ) {
				$shown = ( 'post_type' === $group['kind'] && is_singular( $group['name'] ) )
					|| ( 'taxonomy' === $group['kind'] && ( is_tax( $group['name'] ) || ( 'category' === $group['name'] && is_category() ) || ( 'post_tag' === $group['name'] && is_tag() ) ) )
					|| ( 'archive' === $group['kind'] && is_post_type_archive( $group['name'] ) );
				if ( ! $shown ) {
					continue;
				}
				$fixed = self::convert( $parts[0], $language, $group );
				if ( $fixed !== $parts[0] ) {
					// The requested address is a path; the answer names the whole address.
					$origin = (string) preg_replace( '~^((?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*).*$~is', '$1', (string) get_option( 'home' ) );
					$target = $origin . $fixed . ( isset( $parts[1] ) && '' !== $parts[1] ? '?' . $parts[1] : '' );
					break;
				}
			}
		}

		if ( '' !== $target ) {
			wp_safe_redirect( $target, 301, 'KAL-Med Languages' );
			exit;
		}
	}

	/**
	 * For a request that found nothing: the address of the request-language version of the post
	 * the request names (by id or by address name), when that post exists in another language.
	 */
	private static function version_of_missing( string $language ): string {
		$post = null;
		$id   = max( (int) get_query_var( 'p' ), (int) get_query_var( 'page_id' ) );
		if ( $id ) {
			$post = get_post( $id );
		} elseif ( '' !== (string) get_query_var( 'pagename' ) ) {
			$post = get_page_by_path( (string) get_query_var( 'pagename' ) );
		} elseif ( '' !== (string) get_query_var( 'name' ) ) {
			$type = get_query_var( 'post_type' );
			$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
			$post = get_page_by_path( (string) get_query_var( 'name' ), OBJECT, '' !== $type ? $type : 'post' );
		}
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! Queries::mode_of_post_type( $post->post_type ) ) {
			return '';
		}
		$own = Translations::language( 'post_' . $post->post_type, (int) $post->ID );
		if ( null === $own || $own === $language ) {
			return '';
		}
		$version = Translations::version( 'post_' . $post->post_type, (int) $post->ID, $language );
		if ( ! $version || 'publish' !== get_post_status( $version ) ) {
			return '';
		}
		$link = get_permalink( $version );

		return is_string( $link ) ? $link : '';
	}

	// The page being shown, in every language.

	/**
	 * Addresses of the page being shown in each language that has it. Empty for a page that
	 * exists in one language only or has no counterpart (search results, 404).
	 *
	 * @return array<string,string> Language => address, in display order.
	 */
	public static function alternates(): array {
		static $cache = null;
		if ( null !== $cache && did_action( 'wp' ) ) {
			return $cache;
		}
		$found = [];

		if ( is_404() || is_search() ) {
			$found = [];
		} elseif ( is_front_page() ) {
			foreach ( Languages::codes() as $code ) {
				$found[ $code ] = self::home( $code );
			}
		} elseif ( is_singular() ) {
			$id = (int) get_queried_object_id();
			foreach ( Translations::versions( Translations::post_kind( $id ), $id ) as $code => $version ) {
				if ( in_array( get_post_status( $version ), [ 'publish', 'inherit' ], true ) ) {
					$link = get_permalink( $version );
					if ( is_string( $link ) && '' !== $link ) {
						$found[ $code ] = $link;
					}
				}
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				foreach ( Translations::term_versions( (int) $term->term_id, $term->taxonomy ) as $code => $version ) {
					$link = get_term_link( $version, $term->taxonomy );
					if ( is_string( $link ) ) {
						$found[ $code ] = $link;
					}
				}
			}
		} elseif ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
			$link = get_post_type_archive_link( $type );
			/**
			 * The archive of a post type may be a page that is the start page of the site (the
			 * shop of WooCommerce). An integration answers with the page id then.
			 */
			$page = (int) apply_filters( 'kalmed_languages_archive_page', 0, $type );
			foreach ( Languages::codes() as $code ) {
				if ( $page && Translations::version( 'post_page', $page, $code ) ) {
					$found[ $code ] = (string) get_permalink( Translations::version( 'post_page', $page, $code ) );
				} elseif ( is_string( $link ) ) {
					$found[ $code ] = self::convert( $link, $code, self::group( 'archive', $type ) );
				}
			}
		}

		// In display order.
		$ordered = [];
		foreach ( Languages::codes() as $code ) {
			if ( isset( $found[ $code ] ) ) {
				$ordered[ $code ] = $found[ $code ];
			}
		}
		if ( did_action( 'wp' ) ) {
			$cache = $ordered;
		}

		return $ordered;
	}

	/**
	 * Prints the hreflang tags of the page: one per language version and x-default for the
	 * default language. A later page of a list (page 2 and on) gets none, as under WPML.
	 */
	public static function hreflang(): void {
		if ( is_paged() ) {
			return;
		}
		$alternates = self::alternates();
		if ( count( $alternates ) < 2 ) {
			return;
		}
		foreach ( $alternates as $code => $url ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $code ), esc_url( $url ) );
		}
		if ( isset( $alternates[ Languages::default() ] ) ) {
			printf( '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", esc_url( $alternates[ Languages::default() ] ) );
		}
	}
}
