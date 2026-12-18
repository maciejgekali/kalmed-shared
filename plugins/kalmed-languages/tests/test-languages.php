<?php
/**
 * KAL-Med Languages: checks on a copy of the site where the plugin is working (WPML switched
 * off, settings imported). Reads only; changes nothing in the database.
 *
 * Run from the site's directory:  wp eval-file wp-content/plugins/kalmed-languages/tests/test-languages.php
 *
 * The test finds its own examples in the data (the first product and the first product category
 * that have versions in the default and in another language), so it works on any site with
 * WooCommerce. Checks marked "HTTP" ask the site itself for pages.
 */

use Kalmed\Languages\Languages;
use Kalmed\Languages\Links;
use Kalmed\Languages\Settings;
use Kalmed\Languages\Translations;

if ( ! class_exists( Languages::class ) || ! Languages::booted() ) {
	WP_CLI::error( 'Wtyczka KAL-Med Languages nie pracuje na tej kopii (brak ustawień albo aktywny WPML).' );
}

global $wpdb;

$pass  = 0;
$fail  = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		WP_CLI::line( 'OK    ' . $label );
	} else {
		++$fail;
		WP_CLI::line( 'BŁĄD  ' . $label . ( '' !== $detail ? ' — ' . $detail : '' ) );
	}
};

$default = Languages::default();
$others  = array_values( array_diff( Languages::codes(), [ $default ] ) );
$other   = $others[0];
$home    = untrailingslashit( (string) get_option( 'home' ) );
$table   = Settings::table( 'translations' );

// 1. No imitation of WPML.
$check( 'brak stałej ICL_SITEPRESS_VERSION', ! defined( 'ICL_SITEPRESS_VERSION' ) );
$check( 'brak klas SitePress i woocommerce_wpml', ! class_exists( 'SitePress', false ) && ! class_exists( 'woocommerce_wpml', false ) );
$check( 'brak globalnej $sitepress i funkcji icl_object_id()', empty( $GLOBALS['sitepress'] ) && ! function_exists( 'icl_object_id' ) );

// 2. Addresses (pure functions).
$check( 'adres domowy języka domyślnego', Links::home( $default ) === $home . '/', Links::home( $default ) );
$check( 'adres domowy drugiego języka', Links::home( $other ) === $home . '/' . $other . '/', Links::home( $other ) );
$check( 'katalog języka dodany', Links::convert( $home . '/abc/?x=1', $other ) === $home . '/' . $other . '/abc/?x=1' );
$check( 'katalog języka zdjęty', Links::convert( $home . '/' . $other . '/abc/', $default ) === $home . '/abc/' );
$check( 'katalog języka nie jest dublowany', Links::convert( $home . '/' . $other . '/abc/', $other ) === $home . '/' . $other . '/abc/' );
$check( 'adres względny', Links::convert( '/', $other ) === '/' . $other . '/' && Links::convert( '/?wc-ajax=x', $other ) === '/' . $other . '/?wc-ajax=x' );
$check( 'adres obcej strony bez zmian', Links::convert( 'https://example.org/abc/', $other ) === 'https://example.org/abc/' );
$check( 'pliki WordPressa bez katalogu języka', Links::convert( $home . '/wp-content/uploads/a.pdf', $other ) === $home . '/wp-content/uploads/a.pdf' && Links::convert( $home . '/wp-login.php', $other ) === $home . '/wp-login.php' );
$check( 'słowo zaczynające się jak kod języka to nie katalog', Links::convert( $home . '/' . $other . 'x/abc/', $default ) === $home . '/' . $other . 'x/abc/' );

$group = Links::group( 'post_type', 'product' );
if ( $group ) {
	$a = $group['variants'][ $default ] ?? '';
	$b = $group['variants'][ $other ] ?? '';
	$check( 'początek adresu produktu zamieniany na wariant języka', Links::convert( $home . '/' . $a . '/x/', $other, $group ) === $home . '/' . $other . '/' . $b . '/x/' && Links::convert( $home . '/' . $other . '/' . $b . '/x/', $default, $group ) === $home . '/' . $a . '/x/' );
	$rules = (array) get_option( 'rewrite_rules' );
	$has   = static fn( string $prefix ): bool => (bool) array_filter( array_keys( $rules ), static fn( $k ) => str_starts_with( (string) $k, $prefix . '/' ) );
	$check( 'reguły adresów znają oba warianty początku', $has( $a ) && $has( $b ), $a . ' / ' . $b );
}

// 3. A product pair from the data.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$pair = $wpdb->get_row(
	$wpdb->prepare(
		"SELECT a.element_id AS a_id, b.element_id AS b_id, a.trid
		 FROM {$table} a
		 JOIN {$table} b ON b.trid = a.trid AND b.element_type = a.element_type AND b.language_code = %s
		 JOIN {$wpdb->posts} pa ON pa.ID = a.element_id AND pa.post_status = 'publish'
		 JOIN {$wpdb->posts} pb ON pb.ID = b.element_id AND pb.post_status = 'publish'
		 WHERE a.element_type = 'post_product' AND a.language_code = %s
		 ORDER BY a.element_id LIMIT 1",
		$other,
		$default
	)
);
if ( ! $pair ) {
	WP_CLI::warning( 'Brak pary produktów w dwóch językach – część sprawdzeń pominięta.' );
} else {
	$a_id = (int) $pair->a_id;
	$b_id = (int) $pair->b_id;
	$check( 'wpml_object_id: wersja w drugim języku', (int) apply_filters( 'wpml_object_id', $a_id, 'product', false, $other ) === $b_id );
	$check( 'wpml_object_id: powrót do języka domyślnego', (int) apply_filters( 'wpml_object_id', $b_id, 'product', false, $default ) === $a_id );
	$check( 'wpml_object_id: typ „post” też działa', (int) apply_filters( 'wpml_object_id', $a_id, 'post', false, $other ) === $b_id );
	$check( 'wpml_element_trid', (int) apply_filters( 'wpml_element_trid', null, $a_id, 'post_product' ) === (int) $pair->trid );
	$translations = apply_filters( 'wpml_get_element_translations', null, (int) $pair->trid, 'post_product' );
	$check( 'wpml_get_element_translations: obie wersje', is_array( $translations ) && isset( $translations[ $default ], $translations[ $other ] ) && (int) $translations[ $other ]->element_id === $b_id && $translations[ $other ]->language_code === $other );
	$check( 'wpml_element_language_code', apply_filters( 'wpml_element_language_code', null, [ 'element_id' => $b_id, 'element_type' => 'product' ] ) === $other );
	$details = apply_filters( 'wpml_post_language_details', null, $b_id );
	$check( 'wpml_post_language_details', is_array( $details ) && $details['language_code'] === $other );

	$a_link = (string) get_permalink( $a_id );
	$b_link = (string) get_permalink( $b_id );
	$check( 'adres produktu w języku domyślnym bez katalogu', ! str_starts_with( $a_link, $home . '/' . $other . '/' ), $a_link );
	$check( 'adres wersji w drugim języku z katalogiem, niezależnie od języka żądania', str_starts_with( $b_link, $home . '/' . $other . '/' ), $b_link );
	if ( $group ) {
		$check( 'początki adresów produktu według języka', str_contains( $a_link, '/' . $group['variants'][ $default ] . '/' ) && str_contains( $b_link, '/' . $group['variants'][ $other ] . '/' ) );
	}

	// 4. Switching the language: queries and addresses follow.
	$count = static function ( string $language ) use ( $wpdb, $table ): int {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$table} t ON t.element_id = p.ID AND t.element_type = 'post_product' AND t.language_code = %s WHERE p.post_type = 'product' AND p.post_status = 'publish'", $language ) );
	};
	$found = static function (): int {
		$query = new WP_Query( [ 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids' ] );
		return (int) $query->found_posts;
	};
	$check( 'zapytanie o produkty w języku domyślnym', abs( $found() - $count( $default ) ) <= 0, $found() . ' / ' . $count( $default ) );
	do_action( 'wpml_switch_language', $other );
	$check( 'wpml_switch_language: język przełączony', apply_filters( 'wpml_current_language', null ) === $other );
	$check( 'home_url() po przełączeniu', home_url( '/' ) === $home . '/' . $other . '/', home_url( '/' ) );
	$check( 'zapytanie o produkty w drugim języku (z uzupełnieniem z domyślnego)', $found() >= $count( $other ), $found() . ' / ' . $count( $other ) );
	$check( 'adres produktu domyślnego nie zmienia się po przełączeniu', (string) get_permalink( $a_id ) === $a_link );
	do_action( 'wpml_switch_language', 'all' );
	$check( 'język „all”: zapytanie bez zawężenia', $found() >= $count( $default ) + $count( $other ) );
	do_action( 'wpml_switch_language', null );
	$check( 'wpml_switch_language( null ): powrót', apply_filters( 'wpml_current_language', null ) === $default && home_url( '/' ) === $home . '/' );
	do_action( 'wpml_switch_language', $other );
	do_action( 'wpml_switch_language', $default );
	$check( 'wpml_switch_language( kod poprzedni ): powrót', apply_filters( 'wpml_current_language', null ) === $default );

	// 5. HTTP: pages and redirects.
	$get = static function ( string $url ): array {
		$response = wp_remote_get( $url, [ 'redirection' => 0, 'timeout' => 60, 'sslverify' => false ] );
		if ( is_wp_error( $response ) ) {
			return [ 0, '', $response->get_error_message() ];
		}
		return [ (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_header( $response, 'location' ), (string) wp_remote_retrieve_body( $response ) ];
	};
	$locale_tag = static fn( string $code ): string => str_replace( '_', '-', Languages::locale( $code ) );

	[ $status, , $body ] = $get( $home . '/' );
	$check( 'HTTP: strona główna 200 w języku domyślnym', 200 === $status && str_contains( $body, 'lang="' . $locale_tag( $default ) . '"' ), (string) $status );
	$check( 'HTTP: hreflang na stronie głównej', str_contains( $body, 'hreflang="' . $other . '" href="' . $home . '/' . $other . '/"' ) && str_contains( $body, 'hreflang="x-default" href="' . $home . '/"' ) );
	[ $status, , $body ] = $get( $home . '/' . $other . '/' );
	$check( 'HTTP: strona główna drugiego języka 200', 200 === $status && str_contains( $body, 'lang="' . $locale_tag( $other ) . '"' ), (string) $status );
	[ $status, , $body ] = $get( $b_link );
	$check( 'HTTP: produkt w drugim języku 200', 200 === $status && str_contains( $body, 'hreflang="' . $default . '" href="' . $a_link . '"' ), (string) $status );
	$check( 'HTTP: brak śladów błędów PHP na stronie produktu', ! preg_match( '/<b>(Fatal error|Warning|Notice|Deprecated)<\/b>|critical error/', $body ) );

	[ $status, $location ] = $get( $home . '/' . $other . '/?p=' . $a_id );
	$check( 'HTTP: /' . $other . '/?p=<produkt domyślny> → wersja drugiego języka', 301 === $status && $location === $b_link, $status . ' ' . $location );
	[ $status, $location ] = $get( $home . '/?p=' . $b_id );
	$check( 'HTTP: /?p=<produkt drugiego języka> → wersja domyślna', 301 === $status && $location === $a_link, $status . ' ' . $location );
	if ( $group ) {
		$wrong = str_replace( '/' . $group['variants'][ $default ] . '/', '/' . $group['variants'][ $other ] . '/', $a_link );
		[ $status, $location ] = $get( $wrong );
		$check( 'HTTP: produkt domyślny pod początkiem adresu drugiego języka → właściwy adres', 301 === $status && $location === $a_link, $status . ' ' . $location );
	}
	[ $status ] = $get( $home . '/' . $other . '/nie-ma-takiej-strony-' . wp_rand( 1000, 9999 ) . '/' );
	$check( 'HTTP: nieistniejący adres w drugim języku → 404', 404 === $status, (string) $status );
}

// 6. A product category pair.
$term_pair = $wpdb->get_row(
	$wpdb->prepare(
		"SELECT ta.term_id AS a_id, tb.term_id AS b_id
		 FROM {$table} a
		 JOIN {$table} b ON b.trid = a.trid AND b.element_type = a.element_type AND b.language_code = %s
		 JOIN {$wpdb->term_taxonomy} ta ON ta.term_taxonomy_id = a.element_id
		 JOIN {$wpdb->term_taxonomy} tb ON tb.term_taxonomy_id = b.element_id
		 WHERE a.element_type = 'tax_product_cat' AND a.language_code = %s AND ta.count > 0
		 ORDER BY ta.term_id LIMIT 1",
		$other,
		$default
	)
);
// phpcs:enable
if ( $term_pair ) {
	$check( 'wpml_object_id dla kategorii', (int) apply_filters( 'wpml_object_id', (int) $term_pair->a_id, 'product_cat', false, $other ) === (int) $term_pair->b_id );
	$link = get_term_link( (int) $term_pair->b_id, 'product_cat' );
	$check( 'adres kategorii drugiego języka z katalogiem', is_string( $link ) && str_starts_with( $link, $home . '/' . $other . '/' ), is_string( $link ) ? $link : '' );
	$in_default = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'ids' ] );
	$check( 'lista kategorii w języku domyślnym nie zawiera kategorii drugiego języka', is_array( $in_default ) && in_array( (int) $term_pair->a_id, array_map( 'intval', $in_default ), true ) && ! in_array( (int) $term_pair->b_id, array_map( 'intval', $in_default ), true ) );
}

WP_CLI::line( '' );
WP_CLI::line( 'Sprawdzeń: ' . ( $pass + $fail ) . ', poprawnych: ' . $pass . ', błędnych: ' . $fail );
if ( $fail ) {
	WP_CLI::error( 'Są błędy.' );
}
WP_CLI::success( 'Wszystkie sprawdzenia poprawne.' );
