<?php
/**
 * Translated texts that are not posts: reads the tables icl_strings and icl_string_translations.
 *
 * A text has a context ("Blocksy", "admin_texts_woocommerce_checkout_privacy_policy_text"), a
 * name, a value in its own language and translations. Used here for: texts kept in options
 * (site title, WooCommerce texts at the checkout), texts of block widgets, and any text another
 * plugin asks for through the filter "wpml_translate_single_string" (the theme's header texts).
 *
 * Texts of plugins and of WordPress itself are NOT handled here: they come from the ordinary
 * language files (.mo / .l10n.php) for the locale of the request.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Strings {

	/** Options whose text lives under a context of its own in String Translation. */
	private const SPECIAL_OPTIONS = [
		'blogname'        => [ 'WP', 'Blog Title' ],
		'blogdescription' => [ 'WP', 'Tagline' ],
	];

	/** @var array<string,array<string,array{value:string,translation:string}>> "context|language" => name => texts. */
	private static array $contexts = [];

	public static function register(): void {
		foreach ( ( Settings::get() ?? [] )['option_texts'] ?? [] as $option ) {
			add_filter( 'option_' . $option, [ self::class, 'option' ], 10, 2 );
		}
		add_filter( 'widget_block_content', [ self::class, 'block_widget' ], 5 );
	}

	/**
	 * All texts of one context that have a translation into the given language. One query per
	 * context and request. A translation marked "needs update" (status 3) is used too, as WPML
	 * does on the site.
	 *
	 * @return array<string,array{value:string,translation:string}> Name => original value and translation.
	 */
	private static function context( string $context, string $language ): array {
		$key = $context . '|' . $language;
		if ( ! isset( self::$contexts[ $key ] ) ) {
			global $wpdb;
			$strings      = Settings::table( 'strings' );
			$translations = Settings::table( 'string_translations' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.name, s.value, t.value AS translation
					 FROM {$strings} s
					 JOIN {$translations} t ON t.string_id = s.id AND t.language = %s AND t.status IN (3, 10)
					 WHERE s.context = %s AND s.language <> %s AND t.value IS NOT NULL AND t.value <> ''",
					$language,
					$context,
					$language
				)
			);
			$found = [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$found[ (string) $row->name ] = [
					'value'       => (string) $row->value,
					'translation' => (string) $row->translation,
				];
			}
			self::$contexts[ $key ] = $found;
		}

		return self::$contexts[ $key ];
	}

	/**
	 * The translation of one text, or the original when there is none.
	 *
	 * @param mixed $original
	 * @return mixed
	 */
	public static function translate( $original, string $context, string $name, ?string $language = null ) {
		$language = $language && Languages::is_language( $language ) ? $language : Languages::current_code();
		$texts    = self::context( $context, $language );

		return isset( $texts[ $name ] ) ? $texts[ $name ]['translation'] : $original;
	}

	/**
	 * One text with its original value, for a caller that wants to check that the translation
	 * still belongs to the text it has.
	 *
	 * @return array{value:string,translation:string}|null
	 */
	public static function entry( string $context, string $name, ?string $language = null ): ?array {
		$language = $language && Languages::is_language( $language ) ? $language : Languages::current_code();

		return self::context( $context, $language )[ $name ] ?? null;
	}

	/**
	 * Translates an option: a plain text, or texts inside an array (name "[option]key" or
	 * "[option][group]key").
	 *
	 * @param mixed $value
	 * @param mixed $option
	 * @return mixed
	 */
	public static function option( $value, $option ) {
		if ( ! is_string( $option ) || ! Queries::translates_options() ) {
			return $value;
		}
		$language = Languages::current_code();

		if ( isset( self::SPECIAL_OPTIONS[ $option ] ) ) {
			[ $context, $name ] = self::SPECIAL_OPTIONS[ $option ];

			return is_string( $value ) ? self::translate( $value, $context, $name, $language ) : $value;
		}

		$texts = self::context( 'admin_texts_' . $option, $language );
		if ( ! $texts ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return isset( $texts[ $option ] ) ? $texts[ $option ]['translation'] : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $texts as $name => $text ) {
			if ( ! preg_match( '/^((?:\[[^\]]+\])+)(.+)$/', $name, $m ) ) {
				continue;
			}
			$keys = explode( '][', trim( $m[1], '[]' ) );
			if ( array_shift( $keys ) !== $option ) {
				continue;
			}
			$keys[] = $m[2];
			$node   = &$value;
			foreach ( $keys as $i => $key ) {
				if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) {
					unset( $node );
					continue 2;
				}
				if ( $i === count( $keys ) - 1 ) {
					if ( is_string( $node[ $key ] ) ) {
						$node[ $key ] = $text['translation'];
					}
				} else {
					$node = &$node[ $key ];
				}
			}
			unset( $node );
		}

		return $value;
	}

	/**
	 * Texts of block widgets (footer columns): String Translation keeps each text of a widget
	 * under the context "block-widget"; the widget's HTML is the original with those texts in it.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public static function block_widget( $content ) {
		if ( ! is_string( $content ) || '' === $content || ! Queries::translates_options() ) {
			return $content;
		}
		$pairs = [];
		foreach ( self::context( 'block-widget', Languages::current_code() ) as $text ) {
			if ( $text['value'] !== $text['translation'] && '' !== $text['value'] ) {
				$pairs[ $text['value'] ] = $text['translation'];
			}
		}

		// strtr() replaces the longest match first, so a text that contains another is safe.
		return $pairs ? strtr( $content, $pairs ) : $content;
	}
}
