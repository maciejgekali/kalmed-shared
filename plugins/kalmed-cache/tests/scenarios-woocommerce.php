<?php
/**
 * Scenarios of KAL-Med Cache on a real WooCommerce (and WPML, when present) – LOCAL COPY ONLY.
 *
 * Run from the site's directory, with the stand-in for Site Tools running (see README.md,
 * "Testy"):
 *   wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-woocommerce.php
 *
 * Each scenario performs a real shop action (product save, order, REST, review), then ends the
 * "request" the way WordPress does (WooCommerce's deferred sync of variable products, then the
 * plugin's queue) and compares the scope of the flush with the expected one:
 *   none     – nothing sent,
 *   targeted – the product's page in every published language version,
 *   full     – the whole site.
 * The data of the test products are put back at the end (post fields and all meta). The test
 * product of group F stays in the trash; the next run deletes it, or the clean-up alone:
 *   KC_CLEANUP=1 wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-woocommerce.php
 *
 * Environment variables:
 *   KC_SIMPLE    ID of a published simple product with managed stock above 3 (default 304)
 *   KC_VARIABLE  ID of a published variable product with two variations in stock (default 364)
 * The defaults are products of the pharmacy shop; with WPML both should have a translation.
 */

use Kalmed\Cache\Cache;

$kc_host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
if ( ! in_array( $kc_host, [ 'localhost', '127.0.0.1' ], true ) ) {
	echo "STOP: this script runs on a local copy only.\n";
	return;
}
if ( ! class_exists( Cache::class ) || ! function_exists( 'wc_get_product' ) ) {
	echo "STOP: KAL-Med Cache and WooCommerce must both be active.\n";
	return;
}

// Test products left in the trash by an earlier run.
$leftovers = get_posts( [ 'post_type' => 'product', 'post_status' => 'trash', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_kalmed_cache_test_product', 'meta_value' => '1', 'suppress_filters' => true ] );
if ( getenv( 'KC_CLEANUP' ) ) {
	foreach ( $leftovers as $id ) {
		wp_delete_post( (int) $id, true );
	}
	Cache::run_queue();
	echo 'Test products deleted from the trash: ' . count( $leftovers ) . "\n";
	return;
}

add_filter( 'pre_wp_mail', '__return_true' ); // no e-mails from test orders
$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ] );
wp_set_current_user( $admins ? (int) $admins[0] : 1 );

$S = (int) ( getenv( 'KC_SIMPLE' ) ?: 304 );
$V = (int) ( getenv( 'KC_VARIABLE' ) ?: 364 );
if ( ! wc_get_product( $S ) || ! wc_get_product( $V ) || count( wc_get_product( $V )->get_children() ) < 2 ) {
	echo "STOP: set KC_SIMPLE and KC_VARIABLE to a simple product and a variable product with two variations.\n";
	return;
}

// Every language version of a post (the post itself when the site has one language).
$versions = static function ( int $post_id ): array {
	$type         = 'post_' . (string) get_post_type( $post_id );
	$trid         = apply_filters( 'wpml_element_trid', null, $post_id, $type );
	$translations = $trid ? apply_filters( 'wpml_get_element_translations', null, $trid, $type ) : null;
	$ids          = [];
	foreach ( is_array( $translations ) ? $translations : [] as $translation ) {
		if ( is_object( $translation ) && ! empty( $translation->element_id ) && 'publish' === get_post_status( (int) $translation->element_id ) ) {
			$ids[] = (int) $translation->element_id;
		}
	}
	return $ids ? array_values( array_unique( $ids ) ) : [ $post_id ];
};
$S_versions = $versions( $S );
$V_versions = $versions( $V );
$S_other    = (int) ( array_values( array_diff( $S_versions, [ $S ] ) )[0] ?? 0 ); // a translation of the simple product, 0 = none
$min_paths  = min( count( $S_versions ), count( $V_versions ) );                   // a targeted flush must cover this many addresses

$vars = array_map( 'intval', wc_get_product( $V )->get_children() );
$va   = $vars[0];
$vb   = $vars[1];

// --- Copy of the data to put back -----------------------------------------------------------------
$watched = array_merge( $S_versions, $V_versions );
foreach ( $V_versions as $id ) {
	$watched = array_merge( $watched, array_map( 'intval', wc_get_product( $id )->get_children() ) );
}
$backup = [];
foreach ( array_unique( $watched ) as $id ) {
	$backup[ $id ] = [ 'post' => get_post( $id, ARRAY_A ), 'meta' => get_post_meta( $id ), 'cats' => wp_get_object_terms( $id, 'product_cat', [ 'fields' => 'ids' ] ) ];
}

// --- Tools ----------------------------------------------------------------------------------------
$end_request = static function (): ?array {
	if ( function_exists( 'wc_do_deferred_product_sync' ) ) {
		wc_do_deferred_product_sync(); // WooCommerce does this in "shutdown", before the plugin
	}
	return Cache::run_queue();
};
$results = [];
$run     = static function ( string $name, string $expect, callable $action ) use ( &$results, $end_request, $min_paths ): void {
	$end_request(); // empty the queue after the previous scenario
	try {
		$action();
		$entry = $end_request();
		$error = '';
	} catch ( \Throwable $e ) {
		$entry = null;
		$error = get_class( $e ) . ': ' . $e->getMessage();
	}
	$scope = null === $entry ? 'none' : (string) $entry['scope'];
	$ok    = '' === $error && $scope === $expect;
	$note  = '';
	if ( $ok && 'targeted' === $scope && (int) $entry['count'] < $min_paths ) {
		$ok   = false;
		$note = sprintf( 'only %d of %d language versions', (int) $entry['count'], $min_paths );
	}
	if ( $ok && null !== $entry && 'flushed' !== ( $entry['siteground'] ?? '' ) ) {
		$ok   = false;
		$note = 'the stand-in did not confirm: ' . ( $entry['siteground'] ?? '?' );
	}
	$results[] = $ok;
	printf(
		"%s %-64s expected %-8s got %-8s %s%s\n",
		$ok ? 'OK  ' : 'FAIL',
		$name,
		$expect,
		$scope,
		null !== $entry ? '[' . ( 'targeted' === $scope ? implode( ' ', (array) $entry['paths'] ) . '; ' : '' ) . $entry['reason'] . ']' : '',
		'' !== $error ? ' ERROR: ' . $error : ( '' !== $note ? ' NOTE: ' . $note : '' )
	);
};
$rest = static function ( string $method, string $route, array $params ): void {
	$request = new WP_REST_Request( $method, $route );
	$request->set_body_params( $params );
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		throw new RuntimeException( 'REST ' . $route . ': ' . $response->as_error()->get_error_message() );
	}
};
$make_order = static function ( int $product_id, int $qty ): WC_Order {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $product_id ), $qty );
	$order->set_billing_email( 'test-cache@example.com' );
	$order->calculate_totals();
	$order->save();
	return $order;
};

echo 'Post types with a page of their own (a change to a published post = whole site): ' . implode( ', ', array_filter( get_post_types(), 'is_post_type_viewable' ) ) . "\n";
printf( "Test products: simple #%d (versions: %s), variable #%d (versions: %s), variations #%d and #%d\n\n", $S, implode( ', ', $S_versions ), $V, implode( ', ', $V_versions ), $va, $vb );

$stock0 = (int) wc_get_product( $S )->get_stock_quantity();
$price0 = (string) wc_get_product( $S )->get_regular_price();
if ( $stock0 < 4 ) {
	echo "STOP: the simple product needs managed stock above 3.\n";
	return;
}

// --- A. Product save ------------------------------------------------------------------------------
$run( 'A1 product description (WooCommerce object)', 'targeted', static function () use ( $S ) {
	$p = wc_get_product( $S );
	$p->set_description( $p->get_description() . "\n<!-- cache test -->" );
	$p->save();
} );
$run( 'A2 product content as in the editor (wp_update_post)', 'targeted', static function () use ( $S ) {
	wp_update_post( [ 'ID' => $S, 'post_content' => get_post( $S )->post_content . ' ' ] );
} );
$run( 'A3 save with no change (same price in another form, 13.5 → 13.50)', 'targeted', static function () use ( $S, $price0 ) {
	$p = wc_get_product( $S );
	$p->set_regular_price( number_format( (float) $price0, 2, '.', '' ) );
	$p->save();
} );
$run( 'A4 regular price', 'full', static function () use ( $S, $price0 ) {
	$p = wc_get_product( $S );
	$p->set_regular_price( (string) ( (float) $price0 + 1 ) );
	$p->save();
} );
$run( 'A5 sale price', 'full', static function () use ( $S, $price0 ) {
	$p = wc_get_product( $S );
	$p->set_sale_price( (string) ( (float) $price0 - 1 ) );
	$p->save();
} );
$run( 'A6 price back, sale removed', 'full', static function () use ( $S, $price0 ) {
	$p = wc_get_product( $S );
	$p->set_regular_price( $price0 );
	$p->set_sale_price( '' );
	$p->save();
} );
$title0 = get_post( $S )->post_title;
$run( 'A7 product name (wp_update_post)', 'full', static function () use ( $S, $title0 ) {
	wp_update_post( [ 'ID' => $S, 'post_title' => $title0 . ' TEST' ] );
} );
$run( 'A8 name back', 'full', static function () use ( $S, $title0 ) {
	wp_update_post( [ 'ID' => $S, 'post_title' => $title0 ] );
} );
$run( 'A9 custom field through the object (update_meta_data + save)', 'targeted', static function () use ( $S ) {
	$p = wc_get_product( $S );
	$p->update_meta_data( '_kalmed_cache_test', (string) time() );
	$p->save();
} );
$run( 'A10 update_post_meta alone (behind WooCommerce) – not seen, by design', 'none', static function () use ( $S ) {
	update_post_meta( $S, '_kalmed_cache_test', 'x' );
} );
if ( $S_other ) {
	$run( 'A11 another language version: description', 'targeted', static function () use ( $S_other ) {
		$p = wc_get_product( $S_other );
		$p->set_short_description( $p->get_short_description() . ' ' );
		$p->save();
	} );
}

// --- B. Stock -------------------------------------------------------------------------------------
$run( 'B1 stock −1 (as an order), product still available', 'targeted', static function () use ( $S ) {
	wc_update_product_stock( wc_get_product( $S ), 1, 'decrease' );
} );
$run( 'B2 stock +1 (as a delivery)', 'targeted', static function () use ( $S ) {
	wc_update_product_stock( wc_get_product( $S ), 1, 'increase' );
} );
$run( 'B3 stock to zero – product stops being available', 'full', static function () use ( $S ) {
	wc_update_product_stock( wc_get_product( $S ), 0, 'set' );
} );
$run( 'B4 stock from zero – product available again', 'full', static function () use ( $S, $stock0 ) {
	wc_update_product_stock( wc_get_product( $S ), $stock0, 'set' );
} );
$run( 'B5 set_stock_quantity + save, still available', 'targeted', static function () use ( $S, $stock0 ) {
	$p = wc_get_product( $S );
	$p->set_stock_quantity( $stock0 - 1 );
	$p->save();
} );
$run( 'B6 stock back through the object', 'targeted', static function () use ( $S, $stock0 ) {
	$p = wc_get_product( $S );
	$p->set_stock_quantity( $stock0 );
	$p->save();
} );

// --- C. Orders ------------------------------------------------------------------------------------
$order = null;
$run( 'C1 new unpaid order (pending payment)', 'none', static function () use ( &$order, $make_order, $S ) {
	$order = $make_order( $S, 1 );
} );
$run( 'C2 order paid → "processing" (stock −1)', 'targeted', static function () use ( &$order ) {
	$order->update_status( 'processing' );
} );
$run( 'C3 status through REST, as a shipping integration: "completed"', 'none', static function () use ( &$order, $rest ) {
	$rest( 'PUT', '/wc/v3/orders/' . $order->get_id(), [ 'status' => 'completed' ] );
} );
$run( 'C4 order cancelled (stock returns)', 'targeted', static function () use ( &$order ) {
	$order = wc_get_order( $order->get_id() );
	$order->update_status( 'cancelled' );
} );
$run( 'C5 order deleted', 'none', static function () use ( &$order ) {
	$order->delete( true );
} );
$run( 'C6 preparation: one piece left', 'targeted', static function () use ( $S ) {
	wc_update_product_stock( wc_get_product( $S ), 1, 'set' );
} );
$run( 'C7 order for the last piece – product sells out', 'full', static function () use ( &$order, $make_order, $S ) {
	$order = $make_order( $S, 1 );
	$order->update_status( 'processing' );
} );
$run( 'C8 cancelled – product available again', 'full', static function () use ( &$order ) {
	$order->update_status( 'cancelled' );
	$order->delete( true );
} );
$run( 'C9 stock back', 'targeted', static function () use ( $S, $stock0 ) {
	wc_update_product_stock( wc_get_product( $S ), $stock0, 'set' );
} );

// --- D. Variations --------------------------------------------------------------------------------
$va_stock = (int) wc_get_product( $va )->get_stock_quantity();
$va_price = (string) wc_get_product( $va )->get_regular_price();
$run( 'D1 variation stock −1 (both variations still available)', 'targeted', static function () use ( $va ) {
	wc_update_product_stock( wc_get_product( $va ), 1, 'decrease' );
} );
$run( 'D2 order for a variation', 'targeted', static function () use ( &$order, $make_order, $va ) {
	$order = $make_order( $va, 1 );
	$order->update_status( 'processing' );
} );
$run( 'D3 order for a variation cancelled', 'targeted', static function () use ( &$order ) {
	$order->update_status( 'cancelled' );
	$order->delete( true );
} );
$run( 'D4 one variation sold out, the other available', 'targeted', static function () use ( $va ) {
	wc_update_product_stock( wc_get_product( $va ), 0, 'set' );
} );
$run( 'D5 variation back in stock', 'targeted', static function () use ( $va, $va_stock ) {
	wc_update_product_stock( wc_get_product( $va ), $va_stock, 'set' );
} );
$run( 'D6 variation price', 'full', static function () use ( $va, $va_price ) {
	$v = wc_get_product( $va );
	$v->set_regular_price( (string) ( (float) $va_price + 1 ) );
	$v->save();
} );
$run( 'D7 variation price back', 'full', static function () use ( $va, $va_price ) {
	$v = wc_get_product( $va );
	$v->set_regular_price( $va_price );
	$v->save();
} );

// --- E. REST (as external integrations) -----------------------------------------------------------
$run( 'E1 REST: product description', 'targeted', static function () use ( $rest, $S ) {
	$rest( 'PUT', '/wc/v3/products/' . $S, [ 'short_description' => wc_get_product( $S )->get_short_description() . ' ' ] );
} );
$run( 'E2 REST: product price', 'full', static function () use ( $rest, $S, $price0 ) {
	$rest( 'PUT', '/wc/v3/products/' . $S, [ 'regular_price' => (string) ( (float) $price0 + 2 ) ] );
} );
$run( 'E3 REST: price back', 'full', static function () use ( $rest, $S, $price0 ) {
	$rest( 'PUT', '/wc/v3/products/' . $S, [ 'regular_price' => $price0 ] );
} );
$run( 'E4 REST: product stock', 'targeted', static function () use ( $rest, $S, $stock0 ) {
	$rest( 'PUT', '/wc/v3/products/' . $S, [ 'stock_quantity' => $stock0 - 1 ] );
} );
$run( 'E5 REST: stock back', 'targeted', static function () use ( $rest, $S, $stock0 ) {
	$rest( 'PUT', '/wc/v3/products/' . $S, [ 'stock_quantity' => $stock0 ] );
} );

// --- F. Drafts, new and deleted products ----------------------------------------------------------
$draft_id = 0;
$run( 'F1 new product as a draft', 'none', static function () use ( &$draft_id ) {
	$p = new WC_Product_Simple();
	$p->set_name( 'Cache test – draft' );
	$p->set_status( 'draft' );
	$p->update_meta_data( '_kalmed_cache_test_product', '1' );
	$p->set_regular_price( '9.99' );
	$draft_id = $p->save();
} );
$run( 'F2 price of the draft', 'none', static function () use ( &$draft_id ) {
	$p = wc_get_product( $draft_id );
	$p->set_regular_price( '10.99' );
	$p->save();
} );
$run( 'F3 draft published', 'full', static function () use ( &$draft_id ) {
	$p = wc_get_product( $draft_id );
	$p->set_status( 'publish' );
	$p->save();
} );
$run( 'F4 published product to the trash', 'full', static function () use ( &$draft_id ) {
	wp_trash_post( $draft_id );
} );
// The product created in THIS request stays in the trash: for a new post WPML has a job at the end
// of the request (automatic translation) that ends in a fatal error when the post is gone. So the
// test product left in the trash by an earlier run is the one deleted for good here.
if ( $leftovers ) {
	$run( 'F5 product deleted from the trash for good (from an earlier run)', 'none', static function () use ( $leftovers ) {
		foreach ( $leftovers as $id ) {
			wp_delete_post( (int) $id, true );
		}
	} );
} else {
	echo "--   F5 product deleted from the trash for good: skipped (no test product in the trash; the next run has one)\n";
}

// --- G. Categories, pages, menu -------------------------------------------------------------------
$cats  = wp_get_object_terms( $S, 'product_cat', [ 'fields' => 'ids' ] );
$other = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'exclude' => $cats, 'number' => 1, 'fields' => 'ids' ] );
$run( 'G1 product in an additional category', 'full', static function () use ( $S, $cats, $other ) {
	wp_set_object_terms( $S, array_merge( $cats, $other ), 'product_cat' );
} );
$run( 'G2 categories back', 'full', static function () use ( $S, $cats ) {
	wp_set_object_terms( $S, $cats, 'product_cat' );
} );
$run( 'G3 the same categories saved again', 'none', static function () use ( $S, $cats ) {
	wp_set_object_terms( $S, $cats, 'product_cat' );
} );
$term = get_term( (int) $cats[0], 'product_cat' );
$run( 'G4 category edited (description)', 'full', static function () use ( $term ) {
	wp_update_term( $term->term_id, 'product_cat', [ 'description' => $term->description . ' ' ] );
} );
$run( 'G5 category description back', 'full', static function () use ( $term ) {
	wp_update_term( $term->term_id, 'product_cat', [ 'description' => $term->description ] );
} );
$page_id = (int) wc_get_page_id( 'myaccount' );
$run( 'G6 page saved (wp_update_post)', 'full', static function () use ( $page_id ) {
	wp_update_post( [ 'ID' => $page_id, 'post_content' => get_post( $page_id )->post_content ] );
} );
$menus = wp_get_nav_menus();
if ( $menus ) {
	$run( 'G7 menu saved', 'full', static function () use ( $menus ) {
		wp_update_nav_menu_object( (int) $menus[0]->term_id, [ 'menu-name' => $menus[0]->name ] );
	} );
}

// --- H. Reviews -----------------------------------------------------------------------------------
$comment_id = 0;
$run( 'H1 review waiting for approval', 'none', static function () use ( &$comment_id, $S ) {
	$comment_id = (int) wp_insert_comment( [ 'comment_post_ID' => $S, 'comment_content' => 'Cache test', 'comment_type' => 'review', 'comment_approved' => 0, 'comment_author' => 'Test', 'comment_author_email' => 'test-cache@example.com' ] );
} );
$run( 'H2 review approved', 'targeted', static function () use ( &$comment_id ) {
	wp_set_comment_status( $comment_id, 'approve' );
} );
$run( 'H3 review deleted', 'targeted', static function () use ( &$comment_id ) {
	wp_delete_comment( $comment_id, true );
} );

// --- I. The site's own code and the public functions ----------------------------------------------
// The pharmacy shop's delivery drafts: a post type without pages, so nothing may be flushed.
if ( class_exists( '\Kalmed\CustomFeatures\PurchaseOrders' ) ) {
	$po_id = 0;
	$run( 'I1 pharmacy shop: delivery draft (does not change the shop)', 'none', static function () use ( &$po_id, $S ) {
		$result = \Kalmed\CustomFeatures\PurchaseOrders::create_draft_from_products( [ $S => 5 ], 'doz.pl', 'test cache' );
		$po_id  = (int) $result['po_id'];
	} );
	$run( 'I2 pharmacy shop: delivery draft deleted', 'none', static function () use ( &$po_id ) {
		wp_delete_post( $po_id, true );
	} );
}
$run( 'I3 purge_post( variation ) flushes the parent product', 'targeted', static function () use ( $vb ) {
	Cache::purge_post( $vb, 'test: variation' );
} );
$many = get_posts( [ 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 45, 'fields' => 'ids', 'suppress_filters' => false, 'orderby' => 'ID', 'order' => 'ASC' ] );
$run( 'I5 45 products in one request (more than 40 addresses)', 'full', static function () use ( $many ) {
	foreach ( $many as $id ) {
		Cache::purge_post( (int) $id, 'test: many products' );
	}
} );

// purge_url apart: one path, no requirement of every language.
$end_request();
Cache::purge_url( (string) get_permalink( $S ), 'test: purge_url' );
$entry     = $end_request();
$ok        = is_array( $entry ) && 'targeted' === $entry['scope'] && 1 === (int) $entry['count'];
$results[] = $ok;
printf( "%s %-64s expected 1 path, got %s\n", $ok ? 'OK  ' : 'FAIL', 'I6 purge_url( product address )', is_array( $entry ) ? implode( ' ', (array) $entry['paths'] ) : 'nothing' );
Cache::purge_url( (string) get_option( 'home' ) . '/', 'test: address of the whole site' );
Cache::purge_url( 'https://example.com/produkt/x/', 'test: foreign host' );
Cache::purge_url( get_permalink( $S ) . '?a=1', 'test: address with a parameter' );
$entry     = $end_request();
$ok        = null === $entry;
$results[] = $ok;
printf( "%s %-64s expected nothing, got %s\n", $ok ? 'OK  ' : 'FAIL', 'I7 purge_url: whole site, foreign host, address with a parameter', null === $entry ? 'nothing' : wp_json_encode( $entry['paths'] ) );

// --- Putting the data back ------------------------------------------------------------------------
global $wpdb;
$restored = 0;
foreach ( $backup as $id => $b ) {
	$now_post = get_post( $id, ARRAY_A );
	$fields   = [];
	foreach ( [ 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_modified', 'post_modified_gmt' ] as $f ) {
		if ( (string) $now_post[ $f ] !== (string) $b['post'][ $f ] ) {
			$fields[ $f ] = $b['post'][ $f ];
		}
	}
	if ( $fields ) {
		$wpdb->update( $wpdb->posts, $fields, [ 'ID' => $id ] );
		++$restored;
	}
	$now_meta = get_post_meta( $id );
	foreach ( array_unique( array_merge( array_keys( $b['meta'] ), array_keys( $now_meta ) ) ) as $key ) {
		if ( ( $b['meta'][ $key ] ?? null ) === ( $now_meta[ $key ] ?? null ) || '_edit_lock' === $key ) {
			continue;
		}
		delete_post_meta( $id, $key );
		foreach ( $b['meta'][ $key ] ?? [] as $value ) {
			add_post_meta( $id, $key, wp_slash( maybe_unserialize( $value ) ) );
		}
		++$restored;
	}
	if ( 'product' === get_post_type( $id ) && wp_get_object_terms( $id, 'product_cat', [ 'fields' => 'ids' ] ) !== $b['cats'] ) {
		wp_set_object_terms( $id, $b['cats'], 'product_cat' );
		++$restored;
	}
	clean_post_cache( $id );
	wc_delete_product_transients( $id );
}
$end_request(); // putting data back may have queued something

$bad = count( array_filter( $results, static fn( $r ) => ! $r ) );
printf( "\nScenarios: %d, as expected: %d, not as expected: %d. Fields and meta put back: %d. Stock of product #%d: %s (was %d).\n", count( $results ), count( $results ) - $bad, $bad, $restored, $S, wp_json_encode( wc_get_product( $S )->get_stock_quantity() ), $stock0 );
