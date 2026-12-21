<?php
/**
 * KAL-Med Languages: checks of the writing side – language of new content, linking versions,
 * shared address names, stock and prices of a product's versions, trash and delete, e-mails in
 * the language of the order.
 *
 * WRITES to the database: creates products, terms, pages and orders named "KL test …" and deletes
 * them at the end. Sends no e-mail (the messages are caught before they leave). Runs only on a
 * local copy (localhost) where the plugin is working (WPML switched off, settings imported).
 *
 * Run from the site's directory:  wp eval-file wp-content/plugins/kalmed-languages/tests/test-write.php
 */

use Kalmed\Languages\Languages;
use Kalmed\Languages\ProductSync;
use Kalmed\Languages\Queries;
use Kalmed\Languages\Settings;
use Kalmed\Languages\Translations;
use Kalmed\Languages\Writer;

if ( ! class_exists( Languages::class ) || ! Languages::booted() ) {
	WP_CLI::error( 'Wtyczka KAL-Med Languages nie pracuje na tej kopii (brak ustawień albo aktywny WPML).' );
}
$host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
if ( ! in_array( $host, [ 'localhost', '127.0.0.1' ], true ) && ! str_ends_with( $host, '.test' ) && ! str_ends_with( $host, '.localhost' ) ) {
	WP_CLI::error( 'Ten test zapisuje w bazie i działa tylko na kopii lokalnej (adres strony: ' . $host . ').' );
}
if ( ! function_exists( 'wc_get_product' ) ) {
	WP_CLI::error( 'Test wymaga WooCommerce.' );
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

$default  = Languages::default();
$other    = array_values( array_diff( Languages::codes(), [ $default ] ) )[0];
$table    = Settings::table( 'translations' );
$settings = Settings::get();
$stamp    = 'KLT' . gmdate( 'His' ) . wp_rand( 100, 999 );

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$rows_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
$row         = static fn( string $kind, int $id ) => $wpdb->get_row( $wpdb->prepare( "SELECT trid, language_code, source_language_code FROM {$table} WHERE element_type = %s AND element_id = %d", $kind, $id ) );
$raw_meta    = static fn( int $id, string $key ) => $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, $key ) );
$lookup      = static fn( int $id ) => $wpdb->get_row( $wpdb->prepare( "SELECT stock_quantity, stock_status, sku, total_sales FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $id ) );
// phpcs:enable
$fresh = static function ( int $id ) {
	wp_cache_delete( $id, 'post_meta' );
	clean_post_cache( $id );
	return wc_get_product( $id );
};

$posts  = []; // Everything created, for the clean-up.
$terms  = [];
$orders = [];

// A category and an image that have versions in both languages (from the site's data).
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$cat_pair = $wpdb->get_row( $wpdb->prepare( "SELECT ta.term_id AS a, tb.term_id AS b FROM {$table} x JOIN {$table} y ON y.trid = x.trid AND y.element_type = x.element_type AND y.language_code = %s JOIN {$wpdb->term_taxonomy} ta ON ta.term_taxonomy_id = x.element_id AND ta.taxonomy = 'product_cat' JOIN {$wpdb->term_taxonomy} tb ON tb.term_taxonomy_id = y.element_id AND tb.taxonomy = 'product_cat' WHERE x.element_type = 'tax_product_cat' AND x.language_code = %s ORDER BY x.element_id LIMIT 1", $other, $default ) );
$img_pair = $wpdb->get_row( $wpdb->prepare( "SELECT x.element_id AS a, y.element_id AS b FROM {$table} x JOIN {$table} y ON y.trid = x.trid AND y.element_type = x.element_type AND y.language_code = %s JOIN {$wpdb->posts} pa ON pa.ID = x.element_id JOIN {$wpdb->posts} pb ON pb.ID = y.element_id WHERE x.element_type = 'post_attachment' AND x.language_code = %s AND pa.post_mime_type LIKE 'image/%%' ORDER BY x.element_id DESC LIMIT 1", $other, $default ) );
// phpcs:enable

$mails = [];
$catch = static function ( $short, $atts ) use ( &$mails ) {
	$mails[] = [
		'to'       => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
		'subject'  => (string) $atts['subject'],
		'message'  => (string) $atts['message'],
		'locale'   => determine_locale(),
		'language' => Languages::current(),
		'home'     => home_url( '/' ),
		'options'  => Queries::translates_options(),
	];
	return true; // Nothing is sent.
};
add_filter( 'pre_wp_mail', $catch, 1, 2 );

try {
	// 1. Settings.
	$check( 'ustawienia: lista pól kopiowanych zawiera _sku i _regular_price', in_array( '_sku', $settings['copied_meta'], true ) && in_array( '_regular_price', $settings['copied_meta'], true ), 'zaimportuj ustawienia ponownie: wp kalmed-languages import-wpml' );
	$check( 'ustawienia: kosz i usuwanie razem z wersjami', true === $settings['sync_delete'] );

	// 2. A new product gets its language and a group of its own.
	$max_trid = (int) $wpdb->get_var( "SELECT MAX(trid) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$make     = static function ( string $name, array $props = [] ) use ( &$posts ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_props( $props );
		$id      = $product->save();
		$posts[] = $id;
		return $id;
	};
	$a = $make(
		'KL test write ' . $stamp,
		[
			'regular_price' => '12.34',
			'sku'           => $stamp . '-A',
			'manage_stock'  => true,
			'stock_quantity' => 10,
			'weight'        => '0.25',
			'category_ids'  => $cat_pair ? [ (int) $cat_pair->a ] : [],
			'image_id'      => $img_pair ? (int) $img_pair->a : 0,
		]
	);
	$ra = $row( 'post_product', $a );
	$check( 'nowy produkt: wiersz w języku domyślnym, nowa grupa, bez źródła', $ra && $ra->language_code === $default && (int) $ra->trid > $max_trid && null === $ra->source_language_code, wp_json_encode( $ra ) );

	$b  = (int) Writer::with_language( $other, static fn() => $make( 'KL test write ' . $stamp ) );
	$rb = $row( 'post_product', $b );
	$check( 'Writer::with_language: produkt w drugim języku, własna grupa', $rb && $rb->language_code === $other && (int) $rb->trid > (int) $ra->trid );
	$check( 'ta sama nazwa w adresie w dwóch językach', get_post_field( 'post_name', $a ) === get_post_field( 'post_name', $b ), get_post_field( 'post_name', $a ) . ' / ' . get_post_field( 'post_name', $b ) );

	$c = $make( 'KL test write ' . $stamp );
	$check( 'ta sama nazwa w tym samym języku dostaje dopisek', get_post_field( 'post_name', $c ) === get_post_field( 'post_name', $a ) . '-2', (string) get_post_field( 'post_name', $c ) );

	// 3. Linking.
	$check( 'przed połączeniem: produkt bez wersji', 0 === Translations::version( 'post_product', $a, $other ) );
	$trid = Translations::link( 'post_product', $b, $a, $other );
	$rb   = $row( 'post_product', $b );
	$check( 'Translations::link: wspólna grupa, źródło = język domyślny', $trid === (int) $ra->trid && $rb && (int) $rb->trid === $trid && $rb->source_language_code === $default );
	$check( 'po połączeniu: wersje w obie strony', Translations::version( 'post_product', $a, $other ) === $b && Translations::version( 'post_product', $b, $default ) === $a );
	$rc_before = $row( 'post_product', $c );
	$check( 'link: zajęte miejsce języka – odmowa, nic nie zmienione', 0 === Translations::link( 'post_product', $c, $a, $other ) && wp_json_encode( $row( 'post_product', $c ) ) === wp_json_encode( $rc_before ) );
	$check( 'assign: nieznany język – odmowa', 0 === Translations::assign( 'post_product', $c, 'xx' ) );
	$check( 'filtr wpml_object_id widzi nową parę', (int) apply_filters( 'wpml_object_id', $a, 'product', false, $other ) === $b );

	// 4. The new version took the shared fields.
	$pb = $fresh( $b );
	$check( 'po połączeniu: cena, waga, SKU jak w oryginale', '12.34' === $pb->get_regular_price( 'edit' ) && '0.25' === $pb->get_weight( 'edit' ) && $stamp . '-A' === $pb->get_sku( 'edit' ), $pb->get_regular_price( 'edit' ) . ' / ' . $pb->get_weight( 'edit' ) . ' / ' . $pb->get_sku( 'edit' ) );
	$check( 'po połączeniu: _price wyliczone', '12.34' === (string) $raw_meta( $b, '_price' ), (string) $raw_meta( $b, '_price' ) );
	$check( 'po połączeniu: stan i dostępność', true === $pb->get_manage_stock( 'edit' ) && 10 === (int) $pb->get_stock_quantity( 'edit' ) && 'instock' === $pb->get_stock_status( 'edit' ) );
	if ( $cat_pair ) {
		$check( 'po połączeniu: kategoria zamieniona na wersję językową', $pb->get_category_ids( 'edit' ) === [ (int) $cat_pair->b ], implode( ',', $pb->get_category_ids( 'edit' ) ) . ' zamiast ' . $cat_pair->b );
	}
	if ( $img_pair ) {
		$check( 'po połączeniu: zdjęcie zamienione na wersję językową', (int) $pb->get_image_id( 'edit' ) === (int) $img_pair->b, $pb->get_image_id( 'edit' ) . ' zamiast ' . $img_pair->b );
	}
	$check( 'nazwa i adres wersji nietknięte', 'KL test write ' . $stamp === $pb->get_name( 'edit' ) && get_post_field( 'post_name', $b ) === get_post_field( 'post_name', $a ) );

	// 5. SKU: the same in the group, refused outside it.
	$check( 'SKU: wersje jednego produktu mogą mieć ten sam', wc_product_has_unique_sku( $a, $stamp . '-A' ) && wc_product_has_unique_sku( $b, $stamp . '-A' ) );
	$check( 'SKU: obcy produkt nie może go wziąć', ! wc_product_has_unique_sku( $c, $stamp . '-A' ) );

	// 6. Saving the original pushes; saving a version pulls.
	$pa = $fresh( $a );
	$pa->set_regular_price( '15.00' );
	$pa->set_sale_price( '13.00' );
	$pa->set_sku( $stamp . '-A2' );
	$pa->set_weight( '0.5' );
	$pa->set_featured( true );
	$pa->save();
	$pb = $fresh( $b );
	$check( 'zapis oryginału: cena, promocja, SKU, waga, wyróżnienie w wersji', '15.00' === $pb->get_regular_price( 'edit' ) && '13.00' === $pb->get_sale_price( 'edit' ) && $stamp . '-A2' === $pb->get_sku( 'edit' ) && '0.5' === $pb->get_weight( 'edit' ) && true === $pb->get_featured( 'edit' ) );
	$check( 'zapis oryginału: _price wersji = cena promocyjna', '13.00' === (string) $raw_meta( $b, '_price' ), (string) $raw_meta( $b, '_price' ) );
	$check( 'tabela wyszukiwania WooCommerce: SKU wersji', $lookup( $b ) && $stamp . '-A2' === $lookup( $b )->sku );

	$pb->set_regular_price( '99.00' );
	$pb->set_sale_price( '' );
	$pb->save();
	$check( 'zapis wersji z inną ceną: cena wraca z oryginału (także w zapisanym obiekcie)', '15.00' === $fresh( $b )->get_regular_price( 'edit' ) && '13.00' === $fresh( $b )->get_sale_price( 'edit' ) && '15.00' === $pb->get_regular_price( 'edit' ) );
	$check( 'zapis wersji: oryginał bez zmian', '15.00' === $fresh( $a )->get_regular_price( 'edit' ) && '13.00' === $fresh( $a )->get_sale_price( 'edit' ) );

	$pa = $fresh( $a );
	$pa->set_sale_price( '' );
	$pa->save();
	$check( 'koniec promocji w oryginale: wersja bez ceny promocyjnej, _price = cena zwykła', '' === $fresh( $b )->get_sale_price( 'edit' ) && '15.00' === (string) $raw_meta( $b, '_price' ) );

	// The report of differences, and what counts as one.
	$check( 'raport różnic: para po zapisie bez różnic', [] === ProductSync::differences( $a ), wp_json_encode( ProductSync::differences( $a ) ) );
	update_post_meta( $b, '_regular_price', '15.0' );
	$fresh( $b );
	$check( 'raport różnic: 15.00 i 15.0 to ta sama cena', [] === ProductSync::differences( $a ), wp_json_encode( ProductSync::differences( $a ) ) );
	update_post_meta( $b, '_weight', '9' );
	update_post_meta( $b, '_sku', $stamp . '-INNY' );
	$fresh( $b );
	$check( 'raport różnic: inna waga i SKU wersji wykryte', [ $other => [ 'sku', 'weight' ] ] === ProductSync::differences( $a ), wp_json_encode( ProductSync::differences( $a ) ) );
	$fresh( $a )->save();
	$check( 'zapis oryginału bez zmian naprawia rozjechaną wersję', [] === ProductSync::differences( $a ) && '0.5' === $fresh( $b )->get_weight( 'edit' ) && $stamp . '-A2' === $fresh( $b )->get_sku( 'edit' ), wp_json_encode( ProductSync::differences( $a ) ) );

	// 7. Stock.
	$pb = $fresh( $b );
	$pb->set_stock_quantity( 7 );
	$pb->save();
	$check( 'stan ustawiony w wersji przechodzi na oryginał', 7 === (int) $fresh( $a )->get_stock_quantity( 'edit' ) );

	$seen_sql = '';
	$spy      = static function ( $sql ) use ( &$seen_sql ) {
		$seen_sql = (string) $sql;
		return $sql;
	};
	add_filter( 'woocommerce_update_product_stock_query', $spy, 99 );
	wc_update_product_stock( $fresh( $b ), 2, 'decrease' );
	$check( 'zamówienie (wersja): jedno zapytanie obejmuje obie wersje', str_contains( $seen_sql, 'post_id IN (' . $b . ',' . $a . ')' ), $seen_sql );
	$check( 'zamówienie (wersja): stan 5 w obu wersjach', 5.0 === (float) $raw_meta( $a, '_stock' ) && 5.0 === (float) $raw_meta( $b, '_stock' ), $raw_meta( $a, '_stock' ) . ' / ' . $raw_meta( $b, '_stock' ) );
	$check( 'zamówienie (wersja): tabela wyszukiwania obu wersji', 5.0 === (float) $lookup( $a )->stock_quantity && 5.0 === (float) $lookup( $b )->stock_quantity );

	wc_update_product_stock( $fresh( $a ), 5, 'decrease' );
	$check( 'wyprzedane (oryginał): stan 0 i „brak w magazynie” w obu wersjach', 0.0 === (float) $raw_meta( $b, '_stock' ) && 'outofstock' === $raw_meta( $a, '_stock_status' ) && 'outofstock' === $raw_meta( $b, '_stock_status' ), $raw_meta( $a, '_stock_status' ) . ' / ' . $raw_meta( $b, '_stock_status' ) );
	$check( 'wyprzedane: tabela wyszukiwania obu wersji', 'outofstock' === $lookup( $a )->stock_status && 'outofstock' === $lookup( $b )->stock_status );
	$check( 'wyprzedane: wersja ukryta jak oryginał (pojęcie outofstock)', has_term( 'outofstock', 'product_visibility', $a ) === has_term( 'outofstock', 'product_visibility', $b ) && has_term( 'outofstock', 'product_visibility', $b ) );

	wc_update_product_stock( $fresh( $b ), 3, 'increase' );
	$check( 'zwrot na stan (wersja): 3 i „na stanie” w obu wersjach', 3.0 === (float) $raw_meta( $a, '_stock' ) && 3.0 === (float) $raw_meta( $b, '_stock' ) && 'instock' === $raw_meta( $a, '_stock_status' ) && 'instock' === $raw_meta( $b, '_stock_status' ) );

	// A drift made by hand is repaired by the next change.
	$wpdb->update( $wpdb->postmeta, [ 'meta_value' => '100' ], [ 'post_id' => $b, 'meta_key' => '_stock' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
	wp_cache_delete( $b, 'post_meta' );
	wc_update_product_stock( $fresh( $a ), 1, 'decrease' );
	$check( 'rozjechany stan wersji: po zamówieniu oba równe stanowi kupionej wersji (2)', 2.0 === (float) $raw_meta( $a, '_stock' ) && 2.0 === (float) $raw_meta( $b, '_stock' ), $raw_meta( $a, '_stock' ) . ' / ' . $raw_meta( $b, '_stock' ) );
	remove_filter( 'woocommerce_update_product_stock_query', $spy, 99 );

	// A product without versions is not touched by the stock filter.
	$seen_sql = '';
	add_filter( 'woocommerce_update_product_stock_query', $spy, 99 );
	$pc = $fresh( $c );
	$pc->set_manage_stock( true );
	$pc->set_stock_quantity( 4 );
	$pc->save();
	wc_update_product_stock( $fresh( $c ), 1, 'decrease' );
	remove_filter( 'woocommerce_update_product_stock_query', $spy, 99 );
	$check( 'produkt bez wersji: zapytanie WooCommerce bez zmian', str_contains( $seen_sql, 'post_id = ' . $c ) && ! str_contains( $seen_sql, ' IN (' ) && 3.0 === (float) $raw_meta( $c, '_stock' ), $seen_sql );

	// 8. Number of sales.
	WC_Data_Store::load( 'product' )->update_product_sales( $b, 4, 'increase' );
	$check( 'liczba sprzedaży: równa w obu wersjach', 4.0 === (float) $raw_meta( $a, 'total_sales' ) && 4.0 === (float) $raw_meta( $b, 'total_sales' ), $raw_meta( $a, 'total_sales' ) . ' / ' . $raw_meta( $b, 'total_sales' ) );

	// 9. Variations.
	$variable = static function ( string $name ) use ( &$posts ): array {
		$parent = new WC_Product_Variable();
		$parent->set_name( $name );
		$parent->set_status( 'publish' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Rozmiar' );
		$attribute->set_options( [ 'A', 'B' ] );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$parent->set_attributes( [ $attribute ] );
		$parent_id = $parent->save();
		$posts[]   = $parent_id;
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( [ 'rozmiar' => 'A' ] );
		$variation->set_status( 'publish' );
		$variation_id = $variation->save();
		$posts[]      = $variation_id;
		return [ $parent_id, $variation_id ];
	};
	[ $va, $v1 ] = $variable( 'KL test variable ' . $stamp );
	[ $vb, $v2 ] = Writer::with_language( $other, static fn() => $variable( 'KL test variable ' . $stamp ) );
	$v3          = new WC_Product_Variation();
	$v3->set_parent_id( $vb );
	$v3->set_attributes( [ 'rozmiar' => 'B' ] );
	$v3_id   = $v3->save();
	$posts[] = $v3_id;
	$check( 'wariant dostaje język swojego produktu (bez wymuszania)', $row( 'post_product_variation', $v1 )->language_code === $default && $row( 'post_product_variation', $v3_id )->language_code === $other );
	Translations::link( 'post_product', $vb, $va, $other );
	Translations::link( 'post_product_variation', $v2, $v1, $other );
	$p1 = $fresh( $v1 );
	$p1->set_regular_price( '21.00' );
	$p1->set_manage_stock( true );
	$p1->set_stock_quantity( 6 );
	$p1->save();
	$p2 = $fresh( $v2 );
	$check( 'wariant: cena i stan przechodzą na wersję wariantu', '21.00' === $p2->get_regular_price( 'edit' ) && true === $p2->get_manage_stock( 'edit' ) && 6 === (int) $p2->get_stock_quantity( 'edit' ) );
	wc_update_product_stock( $fresh( $v2 ), 6, 'decrease' );
	$check( 'wariant: wyprzedany w obu wersjach', 0.0 === (float) $raw_meta( $v1, '_stock' ) && 'outofstock' === $raw_meta( $v1, '_stock_status' ) && 'outofstock' === $raw_meta( $v2, '_stock_status' ) );

	// 10. Pages, files, terms.
	$page_a  = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'KL test page ' . $stamp, 'post_status' => 'publish' ] );
	$posts[] = $page_a;
	$page_b  = Writer::with_language( $other, static fn() => wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'KL test page ' . $stamp, 'post_status' => 'publish' ] ) );
	$posts[] = $page_b;
	$child   = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'KL test child ' . $stamp, 'post_status' => 'publish', 'post_parent' => $page_b ] );
	$posts[] = $child;
	$check( 'strony: ta sama nazwa w adresie w dwóch językach', get_post_field( 'post_name', $page_a ) === get_post_field( 'post_name', $page_b ) );
	$check( 'strona podrzędna dostaje język strony nadrzędnej', $row( 'post_page', $child )->language_code === $other );
	$file    = wp_insert_attachment( [ 'post_title' => 'KL test file ' . $stamp, 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], false, $b );
	$posts[] = $file;
	$check( 'plik dodany do wpisu dostaje jego język', $row( 'post_attachment', $file ) && $row( 'post_attachment', $file )->language_code === $other );

	$term_a  = wp_insert_term( 'KL test cat ' . $stamp, 'product_cat' );
	$term_b  = Writer::with_language( $other, static fn() => wp_insert_term( 'KL test cat ' . $stamp . ' wersja', 'product_cat' ) );
	$terms[] = [ (int) $term_a['term_id'], 'product_cat' ];
	$terms[] = [ (int) $term_b['term_id'], 'product_cat' ];
	$check( 'nowa kategoria: język domyślny; z wymuszeniem: drugi język', $row( 'tax_product_cat', (int) $term_a['term_taxonomy_id'] )->language_code === $default && $row( 'tax_product_cat', (int) $term_b['term_taxonomy_id'] )->language_code === $other );
	$term_c  = Writer::with_language( $other, static fn() => wp_insert_term( 'KL test cat ' . $stamp, 'product_cat' ) );
	$terms[] = [ is_array( $term_c ) ? (int) $term_c['term_id'] : 0, 'product_cat' ];
	$check( 'kategoria o tej samej nazwie w drugim języku: powstaje, nazwa w adresie z kodem języka', is_array( $term_c ) && get_term_field( 'slug', (int) $term_c['term_id'], 'product_cat' ) === get_term_field( 'slug', (int) $term_a['term_id'], 'product_cat' ) . '-' . $other, is_array( $term_c ) ? (string) get_term_field( 'slug', (int) $term_c['term_id'], 'product_cat' ) : 'wp_insert_term: ' . $term_c->get_error_message() );
	Translations::link( 'tax_product_cat', (int) $term_b['term_taxonomy_id'], (int) $term_a['term_taxonomy_id'], $other );
	$check( 'kategorie połączone: wersja po identyfikatorze pojęcia', Translations::term_version( (int) $term_a['term_id'], 'product_cat', $other ) === (int) $term_b['term_id'] );
	$pa = $fresh( $a );
	$pa->set_category_ids( [ (int) $term_a['term_id'] ] );
	$pa->save();
	$check( 'zmiana kategorii oryginału: wersja dostaje wersję kategorii', $fresh( $b )->get_category_ids( 'edit' ) === [ (int) $term_b['term_id'] ] );
	$check( 'usunięcie kategorii drugiego języka z ekranu języka domyślnego', true === wp_delete_term( (int) $term_b['term_id'], 'product_cat' ) );
	$check( 'usunięta kategoria traci wiersz', null === $row( 'tax_product_cat', (int) $term_b['term_taxonomy_id'] ) && 0 === Translations::term_version( (int) $term_a['term_id'], 'product_cat', $other ) );

	// 11. E-mails.
	WC()->mailer();
	$order_in = static function ( string $language ) use ( &$orders, $a, $stamp ): WC_Order {
		$order = wc_create_order();
		$order->add_product( wc_get_product( $a ), 1 );
		$order->set_billing_email( 'kl-test-' . $language . '@example.com' );
		$order->set_billing_first_name( 'KL' );
		$order->set_billing_last_name( 'Test ' . $stamp );
		$order->update_meta_data( 'wpml_language', $language );
		$order->calculate_totals();
		$order->save();
		$orders[] = $order->get_id();
		return $order;
	};
	$locale_before   = determine_locale();
	$language_before = Languages::current();
	$tag             = static fn( string $code ): string => 'lang="' . str_replace( '_', '-', Languages::locale( $code ) ) . '"';
	foreach ( [ $other, $default ] as $language ) {
		$mails = [];
		$order = $order_in( $language );
		do_action( 'woocommerce_order_status_pending_to_processing_notification', $order->get_id(), $order );
		$to_customer = array_values( array_filter( $mails, static fn( $m ) => str_contains( $m['to'], 'kl-test-' . $language . '@example.com' ) ) );
		$to_shop     = array_values( array_filter( $mails, static fn( $m ) => ! str_contains( $m['to'], 'kl-test-' ) ) );
		$check( "e-mail do klienta, zamówienie [{$language}]: wysłany", 1 === count( $to_customer ), 'wiadomości: ' . count( $mails ) );
		if ( $to_customer ) {
			$m = $to_customer[0];
			$check( "e-mail do klienta [{$language}]: teksty, język i adresy w języku zamówienia", $m['locale'] === Languages::locale( $language ) && $m['language'] === $language && $m['home'] === Kalmed\Languages\Links::home( $language ) && true === $m['options'], $m['locale'] . ' / ' . $m['language'] . ' / ' . $m['home'] );
			$check( "e-mail do klienta [{$language}]: treść oznaczona językiem zamówienia", str_contains( $m['message'], $tag( $language ) ), substr( $m['message'], 0, 120 ) );
		}
		if ( $to_shop ) {
			$m = $to_shop[0];
			$check( "e-mail do sklepu, zamówienie [{$language}]: w języku domyślnym", $m['locale'] === Languages::locale( $default ) && $m['language'] === $default && str_contains( $m['message'], $tag( $default ) ), $m['locale'] . ' / ' . $m['language'] );
		} else {
			WP_CLI::line( '—     e-mail do sklepu o nowym zamówieniu nie został wysłany (wyłączony w ustawieniach?) – pominięte' );
		}
		$check( "po e-mailach [{$language}]: język i teksty wróciły", determine_locale() === $locale_before && Languages::current() === $language_before, determine_locale() . ' / ' . Languages::current() );
	}
	// Subjects differ between the languages (the same e-mail, two orders).
	$mails = [];
	$order = $order_in( $other );
	do_action( 'woocommerce_order_status_pending_to_processing_notification', $order->get_id(), $order );
	$subject_other = (string) ( array_values( array_filter( $mails, static fn( $m ) => str_contains( $m['to'], 'kl-test-' ) ) )[0]['subject'] ?? '' );
	$mails         = [];
	$order         = $order_in( $default );
	do_action( 'woocommerce_order_status_pending_to_processing_notification', $order->get_id(), $order );
	$subject_default = (string) ( array_values( array_filter( $mails, static fn( $m ) => str_contains( $m['to'], 'kl-test-' ) ) )[0]['subject'] ?? '' );
	$strip           = static fn( string $s ): string => (string) preg_replace( '/[#0-9]+/', '', $s );
	$check( 'temat e-maila do klienta różni się między językami', '' !== $subject_other && $strip( $subject_other ) !== $strip( $subject_default ), $subject_other . ' / ' . $subject_default );
	WP_CLI::line( '      temat [' . $other . ']: ' . $subject_other );
	WP_CLI::line( '      temat [' . $default . ']: ' . $subject_default );

	// An e-mail that is not about an order: nothing is switched.
	$mails = [];
	do_action( 'woocommerce_created_customer_notification', $orders[0], [ 'user_pass' => 'x' ], false );
	$check( 'zdarzenie bez zamówienia (nowe konto, numer = numer zamówienia): język bez zmian', determine_locale() === $locale_before && Languages::current() === $language_before && ! array_filter( $mails, static fn( $m ) => $m['language'] !== $language_before ) );

	// 12. Trash and delete take the versions along.
	wp_trash_post( $a );
	$check( 'kosz: wersja idzie do kosza razem z oryginałem', 'trash' === get_post_status( $b ) );
	wp_untrash_post( $b );
	$check( 'przywrócenie wersji przywraca oryginał', 'trash' !== get_post_status( $a ) && 'trash' !== get_post_status( $b ) );
	wp_delete_post( $b, true );
	$check( 'usunięcie wersji usuwa oryginał i oba wiersze', null === get_post( $a ) && null === get_post( $b ) && null === $row( 'post_product', $a ) && null === $row( 'post_product', $b ) );
	$check( 'produkt spoza grupy zostaje', null !== get_post( $c ) && null !== $row( 'post_product', $c ) );
	wp_delete_post( $va, true );
	$check( 'usunięcie produktu z wariantami: wersja i warianty obu wersji usunięte', null === get_post( $vb ) && null === get_post( $v1 ) && null === get_post( $v2 ) && null === get_post( $v3_id ) && null === $row( 'post_product_variation', $v2 ) );
} finally {
	remove_filter( 'pre_wp_mail', $catch, 1 );

	// Clean-up: whatever is still there.
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	foreach ( array_reverse( $posts ) as $id ) {
		if ( is_int( $id ) && $id > 0 && get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
	}
	foreach ( $terms as [ $id, $taxonomy ] ) {
		if ( $id > 0 && term_exists( $id, $taxonomy ) ) {
			wp_delete_term( $id, $taxonomy );
		}
	}
}

// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$rows_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
$check( 'po sprzątaniu: tyle samo wierszy wersji językowych co przed testem', $rows_after === $rows_before, $rows_before . ' -> ' . $rows_after );
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( $stamp ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$check( 'po sprzątaniu: żadnego wpisu testu w bazie', 0 === $left, (string) $left );

WP_CLI::line( '' );
WP_CLI::line( "Wynik: {$pass} OK, {$fail} błędów." );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
