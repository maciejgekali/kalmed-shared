<?php
/**
 * The list of languages with the address of the current page in each of them, the language
 * entry added to chosen menus and the list of languages in the footer.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Switcher {

	private const ITEM_TYPE = 'kalmed_language';

	public static function register(): void {
		add_filter( 'wp_nav_menu_objects', [ self::class, 'menu_items' ], 20, 2 );
		add_filter( 'nav_menu_link_attributes', [ self::class, 'menu_link_attributes' ], 10, 2 );
		if ( ! empty( ( Settings::get() ?? [] )['switcher_footer'] ) ) {
			add_action( 'wp_footer', [ self::class, 'footer_list' ], 19 );
		}
	}

	public static function flag_url( string $code ): string {
		$file = 'assets/flags/' . $code . '.svg';
		$url  = file_exists( dirname( FILE ) . '/' . $file ) ? plugins_url( $file, FILE ) : '';

		/** Lets a site use its own flag images. Empty = no flag. */
		return (string) apply_filters( 'kalmed_languages_flag_url', $url, $code );
	}

	/**
	 * "Switch to …" in the language of the page.
	 */
	private static function label( string $name ): string {
		return sprintf( str_starts_with( Languages::locale( Languages::current_code() ), 'pl' ) ? 'Przełącz na %s' : 'Switch to %s', $name );
	}

	/**
	 * Every language with the address of the page being shown in that language. A language
	 * without a version of the page points to its start page, or is left out when $skip_missing.
	 * The keys of each entry are those of WPML's "wpml_active_languages", because the theme and
	 * other plugins read that list.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function languages( bool $skip_missing = false ): array {
		$on_page    = did_action( 'wp' ) && ! is_admin();
		$alternates = $on_page ? Links::alternates() : [];
		$current    = Languages::current_code();
		$out        = [];
		$position   = 0;
		foreach ( Languages::all() as $code => $language ) {
			++$position;
			$missing = $on_page && ! isset( $alternates[ $code ] ) && $code !== $current;
			if ( $missing && $skip_missing ) {
				continue;
			}
			$out[ $code ] = [
				'code'             => $code,
				'id'               => $position,
				'native_name'      => $language['name'],
				'major'            => '1',
				'active'           => $code === $current ? '1' : 0,
				'default_locale'   => $language['locale'],
				'encode_url'       => '0',
				'tag'              => $code,
				'missing'          => $missing ? 1 : 0,
				'translated_name'  => $code === $current ? $language['name'] : $language['english_name'],
				'url'              => $alternates[ $code ] ?? Links::home( $code ),
				'country_flag_url' => self::flag_url( $code ),
				'language_code'    => $code,
			];
		}

		return $out;
	}

	/**
	 * Adds the other languages to the menus chosen in the settings (and to the language versions
	 * of those menus), at the start or at the end.
	 *
	 * @param mixed $items
	 * @param mixed $args
	 * @return mixed
	 */
	public static function menu_items( $items, $args ) {
		$chosen = ( Settings::get() ?? [] )['switcher_menus'] ?? [];
		if ( ! is_array( $items ) || ! $chosen || ! is_object( $args ) ) {
			return $items;
		}
		$menu = ! empty( $args->menu ) ? wp_get_nav_menu_object( $args->menu ) : false;
		if ( ! $menu && ! empty( $args->theme_location ) ) {
			$locations = get_nav_menu_locations();
			$menu      = isset( $locations[ $args->theme_location ] ) ? wp_get_nav_menu_object( $locations[ $args->theme_location ] ) : false;
		}
		if ( ! $menu instanceof \WP_Term ) {
			return $items;
		}
		$slot     = 0;
		$position = 'after';
		foreach ( $chosen as $candidate => $where ) {
			if ( (int) $candidate === (int) $menu->term_id || in_array( (int) $menu->term_id, Translations::term_versions( (int) $candidate, 'nav_menu' ), true ) ) {
				$slot     = (int) $candidate;
				$position = (string) $where;
				break;
			}
		}
		if ( ! $slot ) {
			return $items;
		}

		$added = [];
		foreach ( self::languages() as $code => $language ) {
			if ( $language['active'] ) {
				continue;
			}
			$flag = '' !== $language['country_flag_url']
				? '<img class="kalmed-language-flag" src="' . esc_url( $language['country_flag_url'] ) . '" alt="" width="18" height="12" loading="lazy" style="margin-right:6px;vertical-align:middle" />'
				: '';

			$item                        = new \stdClass();
			$item->ID                    = 'language-' . $slot . '-' . $code;
			$item->db_id                 = 'language-' . $slot . '-' . $code;
			$item->menu_item_parent      = '0';
			$item->object_id             = 'language-' . $code;
			$item->object                = self::ITEM_TYPE;
			$item->type                  = self::ITEM_TYPE;
			$item->type_label            = 'Language';
			$item->title                 = $flag . '<span lang="' . esc_attr( $code ) . '">' . esc_html( $language['native_name'] ) . '</span>';
			$item->url                   = $language['url'];
			$item->target                = '';
			$item->attr_title            = self::label( $language['native_name'] );
			$item->description           = '';
			$item->classes               = [ 'menu-item', 'kalmed-language-item', 'kalmed-language-item-' . $code ];
			$item->xfn                   = '';
			$item->current               = false;
			$item->current_item_ancestor = false;
			$item->current_item_parent   = false;
			$item->menu_order            = 0;
			$item->post_parent           = 0;
			$item->post_type             = 'nav_menu_item';
			$item->post_status           = 'publish';
			$item->post_title            = $language['native_name'];
			$item->post_excerpt          = $item->attr_title;
			$item->post_content          = '';
			$item->filter                = 'raw';

			$added[] = $item;
		}

		$items = 'before' === $position ? array_merge( $added, array_values( $items ) ) : array_merge( array_values( $items ), $added );
		$order = 0;
		foreach ( $items as $item ) {
			if ( is_object( $item ) ) {
				$item->menu_order = ++$order;
			}
		}

		return $items;
	}

	/**
	 * @param mixed $attributes
	 * @param mixed $item
	 * @return mixed
	 */
	public static function menu_link_attributes( $attributes, $item ) {
		if ( is_array( $attributes ) && is_object( $item ) && isset( $item->type ) && self::ITEM_TYPE === $item->type ) {
			$attributes['aria-label'] = $item->attr_title;
		}

		return $attributes;
	}

	/**
	 * A plain list of all languages at the very end of the page.
	 */
	public static function footer_list(): void {
		$languages = self::languages();
		if ( count( $languages ) < 2 ) {
			return;
		}
		$label = str_starts_with( Languages::locale( Languages::current_code() ), 'pl' ) ? 'Przełącznik języka' : 'Language Switcher';

		echo '<div class="kalmed-languages-footer" role="navigation" aria-label="' . esc_attr( $label ) . '" style="clear:both;padding:10px;text-align:center;font-size:14px"><ul style="list-style:none;margin:0;padding:0">';
		foreach ( $languages as $code => $language ) {
			$flag = '' !== $language['country_flag_url']
				? '<img src="' . esc_url( $language['country_flag_url'] ) . '" alt="" width="18" height="12" loading="lazy" style="margin-right:6px;vertical-align:middle" />'
				: '';
			printf(
				'<li style="display:inline-block;margin:0 10px"><a href="%1$s" hreflang="%2$s" lang="%2$s"%3$s aria-label="%4$s" title="%4$s">%5$s<span>%6$s</span></a></li>',
				esc_url( $language['url'] ),
				esc_attr( $code ),
				$language['active'] ? ' aria-current="page"' : '',
				esc_attr( self::label( $language['native_name'] ) ),
				$flag, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts.
				esc_html( $language['native_name'] )
			);
		}
		echo '</ul></div>';
	}
}
