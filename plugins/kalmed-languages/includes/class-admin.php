<?php
/**
 * The plugin's screen in the panel: state, settings in force, and the button that fills the
 * settings from the configuration of WPML.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	private const PAGE       = 'kalmed-languages';
	private const CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ], 20 );
		add_action( 'admin_post_kalmed_languages_import', [ self::class, 'handle_import' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
	}

	/**
	 * Under the site's own menu when the site's plugin names it (the constant, as for the other
	 * KAL-Med plugins, or the filter); otherwise under "Narzędzia".
	 */
	private static function parent_slug(): string {
		$default = defined( 'KALMED_CF_MENU_SLUG' ) ? (string) KALMED_CF_MENU_SLUG : 'tools.php';

		return (string) apply_filters( 'kalmed_languages_admin_parent', $default );
	}

	public static function menu(): void {
		$parent = self::parent_slug();
		add_submenu_page(
			$parent,
			'KAL-Med Languages',
			'tools.php' === $parent ? 'KAL-Med Languages' : 'Języki',
			self::CAPABILITY,
			self::PAGE,
			[ self::class, 'render' ]
		);
	}

	public static function page_url(): string {
		$parent = self::parent_slug();

		return add_query_arg( 'page', self::PAGE, admin_url( str_ends_with( $parent, '.php' ) ? $parent : 'admin.php' ) );
	}

	public static function handle_import(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		check_admin_referer( 'kalmed_languages_import_action', 'kalmed_languages_import_nonce' );

		$result = Settings::from_wpml();
		$saved  = null !== $result['settings'] && Settings::save( $result['settings'] );
		set_transient( 'kalmed_languages_import_notes_' . get_current_user_id(), $result['notes'], 60 );

		wp_safe_redirect( add_query_arg( 'kalmed_languages', $saved ? 'imported' : 'failed', self::page_url() ) );
		exit;
	}

	public static function notices(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		if ( Settings::ready() && Settings::wpml_active() ) {
			echo '<div class="notice notice-info"><p><strong>KAL-Med Languages</strong> ma zapisane ustawienia, ale nic nie robi, dopóki aktywny jest WPML. Dwie wtyczki językowe naraz nie mogą pracować.</p></div>';
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		require_once __DIR__ . '/class-cli.php';

		// phpcs:ignore WordPress.Security.NonceVerification
		$state = isset( $_GET['kalmed_languages'] ) ? sanitize_key( wp_unslash( $_GET['kalmed_languages'] ) ) : '';
		$notes = get_transient( 'kalmed_languages_import_notes_' . get_current_user_id() );

		echo '<div class="wrap"><h1>KAL-Med Languages</h1>';
		echo '<p>Wersja ' . esc_html( VERSION ) . ' – szkielet do prób na kopii lokalnej. Języki strony bez WPML, na tych samych tabelach z wersjami językowymi.</p>';

		if ( 'imported' === $state ) {
			echo '<div class="notice notice-success inline"><p>Ustawienia zapisane z konfiguracji WPML.</p></div>';
		} elseif ( 'failed' === $state ) {
			echo '<div class="notice notice-error inline"><p>Nie udało się złożyć ustawień z konfiguracji WPML.</p></div>';
		}
		if ( $state && is_array( $notes ) ) {
			foreach ( $notes as $note ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) $note ) . '</p></div>';
			}
		}

		echo '<table class="widefat striped" style="max-width:960px"><tbody>';
		foreach ( Cli::status_lines() as $label => $value ) {
			echo '<tr><th scope="row" style="width:260px">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>Ustawienia z konfiguracji WPML</h2>';
		echo '<p>Przycisk odczytuje ustawienia WPML z bazy (języki, typy wpisów i taksonomie z wersjami językowymi, tłumaczone początki adresów, opcje z tłumaczonym tekstem) i zapisuje je jako ustawienia tej wtyczki. Danych WPML nie zmienia. Można powtarzać.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kalmed_languages_import" />';
		wp_nonce_field( 'kalmed_languages_import_action', 'kalmed_languages_import_nonce' );
		submit_button( Settings::ready() ? 'Odczytaj ustawienia z WPML ponownie' : 'Odczytaj ustawienia z WPML', 'secondary' );
		echo '</form>';

		echo '<h2>Jak wrócić do WPML</h2>';
		echo '<p>Wyłącz tę wtyczkę i włącz WPML, String Translation oraz WooCommerce Multilingual. Ta wtyczka nie zmienia tabel WPML.</p>';
		echo '</div>';
	}
}
