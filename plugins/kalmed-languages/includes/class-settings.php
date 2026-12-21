<?php
/**
 * The plugin's settings: languages, which post types and taxonomies have language versions,
 * translated address bases, options with translated texts.
 *
 * The settings live in one option of their own. They are filled once from the configuration of
 * WPML (wp kalmed-languages import-wpml, or the button on the plugin's screen); after that the
 * plugin never reads WPML's options. What it does keep reading are WPML's data tables, which
 * stay exactly as they are: icl_translations (which post is the version of which) and
 * icl_strings / icl_string_translations (translated texts). That is what makes the way back
 * simple: switch this plugin off, switch WPML on.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	public const OPTION = 'kalmed_languages_settings';

	/** Every language has its own version; an element without a version is absent in that language. */
	public const MODE_TRANSLATED = 1;

	/** As above, but where a version is missing the default language's one is shown instead. */
	public const MODE_FALLBACK = 2;

	/** @var array<string,mixed>|null */
	private static ?array $settings = null;

	private static bool $loaded = false;

	/**
	 * @return array<string,mixed>|null Null until the settings are saved and valid.
	 */
	public static function get(): ?array {
		if ( ! self::$loaded ) {
			self::$settings = self::normalize( get_option( self::OPTION, null ) );
			self::$loaded   = true;
		}

		return self::$settings;
	}

	public static function ready(): bool {
		return null !== self::get();
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	public static function save( array $settings ): bool {
		$clean = self::normalize( $settings );
		if ( null === $clean ) {
			return false;
		}
		update_option( self::OPTION, $clean, true );
		self::$settings = $clean;
		self::$loaded   = true;

		return true;
	}

	/**
	 * Whether WPML is among the active plugins. Read from the list of active plugins and not from
	 * WPML's constant, because this plugin is loaded before WPML (alphabetical order).
	 */
	public static function wpml_active(): bool {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return true;
		}
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		foreach ( $active as $plugin ) {
			if ( is_string( $plugin ) && str_starts_with( $plugin, 'sitepress-multilingual-cms/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Name of a data table. The tables keep WPML's names and structure.
	 */
	public static function table( string $name ): string {
		global $wpdb;

		$names = [
			'translations'        => 'icl_translations',
			'strings'             => 'icl_strings',
			'string_translations' => 'icl_string_translations',
		];

		return $wpdb->prefix . ( $names[ $name ] ?? $name );
	}

	/**
	 * @param mixed $raw
	 * @return array<string,mixed>|null
	 */
	private static function normalize( $raw ): ?array {
		if ( ! is_array( $raw ) || empty( $raw['languages'] ) || ! is_array( $raw['languages'] ) ) {
			return null;
		}

		$languages = [];
		foreach ( $raw['languages'] as $code => $language ) {
			$code = strtolower( (string) $code );
			if ( ! preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code ) || ! is_array( $language ) ) {
				continue;
			}
			$locale             = isset( $language['locale'] ) ? (string) $language['locale'] : '';
			$languages[ $code ] = [
				'locale'       => preg_match( '/^[A-Za-z_]{2,12}$/', $locale ) ? $locale : $code,
				'name'         => isset( $language['name'] ) && '' !== (string) $language['name'] ? (string) $language['name'] : strtoupper( $code ),
				'english_name' => isset( $language['english_name'] ) && '' !== (string) $language['english_name'] ? (string) $language['english_name'] : strtoupper( $code ),
			];
		}
		$default = strtolower( (string) ( $raw['default'] ?? '' ) );
		if ( count( $languages ) < 2 || ! isset( $languages[ $default ] ) ) {
			return null;
		}

		$modes = static function ( $list ): array {
			$out = [];
			foreach ( is_array( $list ) ? $list : [] as $name => $mode ) {
				$mode = (int) $mode;
				if ( is_string( $name ) && '' !== $name && ( self::MODE_TRANSLATED === $mode || self::MODE_FALLBACK === $mode ) ) {
					$out[ $name ] = $mode;
				}
			}
			return $out;
		};

		$slugs = [];
		foreach ( is_array( $raw['slugs'] ?? null ) ? $raw['slugs'] : [] as $group ) {
			if ( ! is_array( $group ) || empty( $group['variants'] ) || ! is_array( $group['variants'] ) ) {
				continue;
			}
			$variants = [];
			foreach ( $group['variants'] as $code => $slug ) {
				$slug = trim( (string) $slug, '/' );
				if ( isset( $languages[ $code ] ) && '' !== $slug ) {
					$variants[ $code ] = $slug;
				}
			}
			if ( count( array_unique( $variants ) ) > 1 ) {
				$slugs[] = [
					'kind'     => in_array( $group['kind'] ?? '', [ 'post_type', 'taxonomy' ], true ) ? $group['kind'] : 'post_type',
					'name'     => (string) ( $group['name'] ?? '' ),
					'variants' => $variants,
				];
			}
		}

		$option_texts = [];
		foreach ( is_array( $raw['option_texts'] ?? null ) ? $raw['option_texts'] : [] as $option ) {
			if ( is_string( $option ) && preg_match( '/^[A-Za-z0-9_\-]+$/', $option ) ) {
				$option_texts[] = $option;
			}
		}

		$menus = [];
		foreach ( is_array( $raw['switcher_menus'] ?? null ) ? $raw['switcher_menus'] : [] as $menu => $position ) {
			if ( is_numeric( $menu ) && (int) $menu > 0 ) {
				$menus[ (int) $menu ] = 'before' === $position ? 'before' : 'after';
			}
		}

		$copied_meta = [];
		foreach ( is_array( $raw['copied_meta'] ?? null ) ? $raw['copied_meta'] : [] as $key ) {
			if ( is_string( $key ) && '' !== $key && strlen( $key ) <= 255 ) {
				$copied_meta[] = $key;
			}
		}

		return [
			'version'      => 1,
			'default'      => $default,
			'languages'    => $languages,
			'post_types'   => $modes( $raw['post_types'] ?? [] ),
			'taxonomies'   => $modes( $raw['taxonomies'] ?? [] ),
			'slugs'        => $slugs,
			'option_texts' => array_values( array_unique( $option_texts ) ),
			'switcher_menus'  => $menus,
			'switcher_footer' => ! empty( $raw['switcher_footer'] ),
			// Custom fields that are the same in every version of a post (WPML: "copy").
			'copied_meta'  => array_values( array_unique( $copied_meta ) ),
			// Whether moving a post to the trash, restoring it and deleting it takes its versions along.
			'sync_delete'  => ! empty( $raw['sync_delete'] ),
			'imported'     => isset( $raw['imported'] ) ? (string) $raw['imported'] : '',
		];
	}

	/**
	 * Builds the settings from the configuration WPML left in the database. Reads only.
	 *
	 * @return array{settings:array<string,mixed>|null,notes:string[]}
	 */
	public static function from_wpml(): array {
		global $wpdb;

		$notes = [];
		$wpml  = get_option( 'icl_sitepress_settings' );
		if ( ! is_array( $wpml ) || empty( $wpml['default_language'] ) ) {
			return [
				'settings' => null,
				'notes'    => [ 'Brak ustawień WPML w bazie (opcja icl_sitepress_settings).' ],
			];
		}
		$p = $wpdb->prefix;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			"SELECT l.code, l.english_name, l.default_locale, m.locale, n.name
			 FROM {$p}icl_languages l
			 LEFT JOIN {$p}icl_locale_map m ON m.code = l.code
			 LEFT JOIN {$p}icl_languages_translations n ON n.language_code = l.code AND n.display_language_code = l.code
			 WHERE l.active = 1"
		);
		$found = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$found[ (string) $row->code ] = [
				'locale'       => (string) ( $row->locale ?: $row->default_locale ),
				'name'         => (string) ( $row->name ?: $row->english_name ),
				'english_name' => (string) $row->english_name,
			];
		}
		// The order in which WPML lists the languages (switcher, hreflang).
		$languages = [];
		foreach ( is_array( $wpml['languages_order'] ?? null ) ? $wpml['languages_order'] : [] as $code ) {
			if ( isset( $found[ $code ] ) ) {
				$languages[ $code ] = $found[ $code ];
			}
		}
		$languages += $found;

		if ( 1 !== (int) ( $wpml['language_negotiation_type'] ?? 0 ) ) {
			$notes[] = 'WPML nie rozpoznaje języka po katalogu w adresie (ustawienie language_negotiation_type = ' . (int) ( $wpml['language_negotiation_type'] ?? 0 ) . '). Ta wtyczka zna tylko katalogi (/en/).';
		}
		if ( ! empty( $wpml['urls']['directory_for_default_language'] ) ) {
			$notes[] = 'W WPML język domyślny też ma katalog w adresie. Ta wtyczka podaje język domyślny bez katalogu.';
		}

		$modes = static function ( $list ): array {
			$out = [];
			foreach ( is_array( $list ) ? $list : [] as $name => $mode ) {
				if ( in_array( (int) $mode, [ self::MODE_TRANSLATED, self::MODE_FALLBACK ], true ) ) {
					$out[ (string) $name ] = (int) $mode;
				}
			}
			return $out;
		};
		// Menus are always translated in WPML and are not on its lists.
		$post_types = $modes( $wpml['custom_posts_sync_option'] ?? [] ) + [ 'nav_menu_item' => self::MODE_TRANSLATED ];
		$taxonomies = $modes( $wpml['taxonomies_sync_option'] ?? [] ) + [ 'nav_menu' => self::MODE_TRANSLATED ];

		// Translated address bases are texts of String Translation: "URL slug: product" for a post
		// type and "URL product_cat tax slug" for a taxonomy. The text is in the language of the
		// string, its translations in the others.
		$slugs   = [];
		$strings = $wpdb->get_results(
			"SELECT s.name, s.value, s.language, t.language AS t_language, t.value AS t_value
			 FROM {$p}icl_strings s
			 JOIN {$p}icl_string_translations t ON t.string_id = s.id AND t.value <> ''
			 WHERE s.name LIKE 'URL slug: %' OR s.name LIKE 'URL % tax slug'"
		);
		$by_name = [];
		foreach ( is_array( $strings ) ? $strings : [] as $row ) {
			$by_name[ (string) $row->name ][ (string) $row->language ]   = (string) $row->value;
			$by_name[ (string) $row->name ][ (string) $row->t_language ] = (string) $row->t_value;
		}
		foreach ( $by_name as $name => $variants ) {
			if ( preg_match( '/^URL slug: (.+)$/', $name, $m ) ) {
				if ( empty( $wpml['posts_slug_translation']['on'] ) || empty( $wpml['posts_slug_translation']['types'][ $m[1] ] ) ) {
					continue;
				}
				$slugs[] = [ 'kind' => 'post_type', 'name' => $m[1], 'variants' => $variants ];
			} elseif ( preg_match( '/^URL (.+) tax slug$/', $name, $m ) ) {
				$slugs[] = [ 'kind' => 'taxonomy', 'name' => $m[1], 'variants' => $variants ];
			}
		}

		// Options whose text has a translation ("admin texts"): context admin_texts_<option>, name
		// <option> for a plain text or [<option>]key for a text inside an array. The site title and
		// tagline have a context of their own.
		$option_texts = [];
		$contexts     = $wpdb->get_results(
			"SELECT DISTINCT s.context, s.name
			 FROM {$p}icl_strings s
			 JOIN {$p}icl_string_translations t ON t.string_id = s.id AND t.value <> '' AND t.status IN (3, 10)
			 WHERE s.context LIKE 'admin\\_texts\\_%' OR s.context = 'WP'"
		);
		foreach ( is_array( $contexts ) ? $contexts : [] as $row ) {
			if ( 'WP' === $row->context ) {
				if ( 'Blog Title' === $row->name ) {
					$option_texts[] = 'blogname';
				} elseif ( 'Tagline' === $row->name ) {
					$option_texts[] = 'blogdescription';
				}
				continue;
			}
			$option = preg_match( '/^\[([^\]]+)\]/', (string) $row->name, $m ) ? $m[1] : (string) $row->name;
			if ( 'admin_texts_' . $option === $row->context ) {
				$option_texts[] = $option;
			}
		}
		// phpcs:enable

		// Menus with the language entry and the list of languages in the footer. WPML keeps each
		// place as an object of its own class, which does not exist while WPML is switched off; the
		// values are read from the object cast to an array.
		$switcher = get_option( 'wpml_language_switcher' );
		$slot     = static function ( $object ): array {
			foreach ( (array) $object as $key => $value ) {
				if ( is_array( $value ) && str_ends_with( (string) $key, 'properties' ) && isset( $value['slot_group'] ) ) {
					return $value;
				}
			}
			return [];
		};
		$menus    = [];
		foreach ( is_array( $switcher ) && isset( $switcher['menus'] ) && is_array( $switcher['menus'] ) ? $switcher['menus'] : [] as $menu => $object ) {
			$properties = $slot( $object );
			if ( ! isset( $properties['show'] ) || $properties['show'] ) {
				$menus[ (int) $menu ] = 'before' === ( $properties['position_in_menu'] ?? '' ) ? 'before' : 'after';
			}
		}
		$footer = is_array( $switcher ) && isset( $switcher['statics']['footer'] ) && ! empty( $slot( $switcher['statics']['footer'] )['show'] );

		// Custom fields WPML copies from the original to its translations (mode 1 of 0 = leave,
		// 1 = copy, 2 = translate, 3 = copy once). WPML does not store this list: it puts it
		// together while it works, from the configuration files of the active plugins, and shows
		// it in its settings only then. With WPML switched off the list saved earlier is kept.
		$copied_meta = [];
		$fields      = $wpml['translation-management']['custom_fields_translation'] ?? null;
		if ( is_array( $fields ) ) {
			foreach ( $fields as $key => $mode ) {
				if ( 1 === (int) $mode ) {
					$copied_meta[] = (string) $key;
				}
			}
			sort( $copied_meta );
		} else {
			$copied_meta = ( self::get() ?? [] )['copied_meta'] ?? [];
			$notes[]     = 'Listy pól kopiowanych między wersjami nie da się odczytać przy wyłączonym WPML (WPML składa ją w trakcie pracy z plików konfiguracyjnych wtyczek). '
				. ( $copied_meta ? 'Zostaje lista zapisana wcześniej: ' . count( $copied_meta ) . ' pól.' : 'Lista jest pusta – uruchom import raz przy włączonym WPML. Pola WooCommerce (cena, stan, SKU…) są przenoszone niezależnie od tej listy.' );
		}

		$settings = self::normalize(
			[
				'default'      => (string) $wpml['default_language'],
				'languages'    => $languages,
				'post_types'   => $post_types,
				'taxonomies'   => $taxonomies,
				'slugs'        => $slugs,
				'option_texts' => $option_texts,
				'switcher_menus'  => $menus,
				'switcher_footer' => $footer,
				'copied_meta'  => $copied_meta,
				'sync_delete'  => ! empty( $wpml['sync_delete'] ),
				'imported'     => gmdate( 'Y-m-d H:i' ) . ' UTC, z ustawień WPML',
			]
		);
		if ( null === $settings ) {
			$notes[] = 'Z ustawień WPML nie da się złożyć co najmniej dwóch języków z językiem domyślnym.';
		}

		return [
			'settings' => $settings,
			'notes'    => $notes,
		];
	}
}
