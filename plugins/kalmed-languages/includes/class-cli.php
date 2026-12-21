<?php
/**
 * WP-CLI commands of the plugin.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cli {

	/**
	 * Fills the plugin's settings from the configuration WPML left in the database.
	 *
	 * Reads WPML's options and tables; writes only the plugin's own option. WPML's data stay
	 * untouched. Safe to repeat: the settings are built anew each time.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show the settings without saving them.
	 *
	 * @subcommand import-wpml
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function import_wpml( $args, $assoc ): void {
		$result = Settings::from_wpml();
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::warning( $note );
		}
		if ( null === $result['settings'] ) {
			\WP_CLI::error( 'Nie udało się złożyć ustawień.' );
		}
		\WP_CLI::line( (string) wp_json_encode( $result['settings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( ! empty( $assoc['dry-run'] ) ) {
			\WP_CLI::success( 'Tylko podgląd, nic nie zapisano.' );
			return;
		}
		Settings::save( $result['settings'] );
		\WP_CLI::success( 'Ustawienia zapisane w opcji ' . Settings::OPTION . '.' );
	}

	/**
	 * Lists the products whose language versions differ in a field the plugin keeps equal
	 * (price, SKU, stock, images, categories …). Reads only.
	 *
	 * The next save of such a product copies the field from the version in the default language
	 * to the others. Run it before the plugin takes over from WPML to see what that would change.
	 *
	 * @subcommand check-products
	 */
	public function check_products(): void {
		global $wpdb;

		if ( ! Languages::booted() || ! class_exists( ProductSync::class ) || ! function_exists( 'wc_get_product' ) ) {
			\WP_CLI::error( 'Wtyczka nie pracuje na tej kopii albo brak WooCommerce.' );
		}
		$table = Settings::table( 'translations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT x.element_id FROM {$table} x JOIN {$wpdb->posts} p ON p.ID = x.element_id AND p.post_status <> 'trash' WHERE x.element_type IN ('post_product','post_product_variation') AND x.language_code = %s ORDER BY x.element_id", Languages::default() ) );
		$checked = 0;
		$fields  = [];
		foreach ( $ids as $id ) {
			$differences = ProductSync::differences( (int) $id );
			++$checked;
			foreach ( $differences as $language => $names ) {
				$other = Translations::post_version( (int) $id, (string) $language );
				\WP_CLI::line( '#' . $id . ' / #' . $other . ' [' . $language . ']: ' . implode( ', ', $names ) );
				foreach ( $names as $name ) {
					$fields[ $name ] = ( $fields[ $name ] ?? 0 ) + 1;
				}
			}
		}
		arsort( $fields );
		\WP_CLI::line( '' );
		\WP_CLI::line( 'Sprawdzonych produktów i wariantów w języku domyślnym: ' . $checked );
		\WP_CLI::line( 'Pola z różnicą: ' . ( $fields ? implode( ', ', array_map( static fn( $name, $count ) => $name . ' (' . $count . ')', array_keys( $fields ), $fields ) ) : 'brak – wszystkie wersje równe' ) );
	}

	/**
	 * Shows whether the plugin is working and with which settings.
	 */
	public function status(): void {
		foreach ( self::status_lines() as $label => $value ) {
			\WP_CLI::line( $label . ': ' . $value );
		}
	}

	/**
	 * @return array<string,string>
	 */
	public static function status_lines(): array {
		global $wpdb;

		$settings = Settings::get();
		$lines    = [
			'Wersja wtyczki'       => VERSION,
			'Ustawienia'           => $settings ? 'są (' . ( $settings['imported'] ?: 'bez daty' ) . ')' : 'brak – wtyczka nic nie robi',
			'WPML wśród aktywnych' => Settings::wpml_active() ? 'tak – wtyczka nic nie robi' : 'nie',
			'Wtyczka pracuje'      => Languages::booted() ? 'tak' : 'nie',
		];
		if ( $settings ) {
			$names = [];
			foreach ( $settings['languages'] as $code => $language ) {
				$names[] = $code . ' (' . $language['locale'] . ( $code === $settings['default'] ? ', domyślny' : ', katalog /' . $code . '/' ) . ')';
			}
			$lines['Języki']                        = implode( ', ', $names );
			$lines['Typy wpisów z wersjami']        = implode( ', ', array_keys( $settings['post_types'] ) );
			$lines['Taksonomie z wersjami']         = implode( ', ', array_keys( $settings['taxonomies'] ) );
			$lines['Tłumaczone początki adresów']   = implode( '; ', array_map( static fn( $g ) => $g['name'] . ': ' . implode( ' / ', $g['variants'] ), $settings['slugs'] ) );
			$lines['Opcje z tłumaczonym tekstem']   = implode( ', ', $settings['option_texts'] );
			$lines['Menu z pozycją zmiany języka']  = implode( ', ', array_map( static fn( $id, $position ) => $id . ' (' . ( 'before' === $position ? 'na początku' : 'na końcu' ) . ')', array_keys( $settings['switcher_menus'] ), $settings['switcher_menus'] ) ) ?: 'brak';
			$lines['Lista języków w stopce']        = $settings['switcher_footer'] ? 'tak' : 'nie';
			$lines['Pola kopiowane między wersjami'] = $settings['copied_meta'] ? count( $settings['copied_meta'] ) . ': ' . implode( ', ', $settings['copied_meta'] ) : 'brak (listę da się odczytać tylko przy włączonym WPML)';
			$lines['Kosz i usuwanie razem z wersjami'] = $settings['sync_delete'] ? 'tak' : 'nie';
		}
		$table = Settings::table( 'translations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$lines['Tabela wersji językowych'] = $exists ? $table . ', wierszy: ' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) : 'brak tabeli ' . $table;

		return $lines;
	}
}
