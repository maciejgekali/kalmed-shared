<?php
/**
 * Scenarios of the core of KAL-Med Cache (pages, menu, terms, comments, public functions) – LOCAL
 * COPY ONLY. They need no WooCommerce, so they run on every site.
 *
 * Run from the site's directory, with the stand-in for Site Tools running (see README.md,
 * "Testy"):
 *   wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-core.php
 *
 * Each scenario performs a real WordPress action, sends the plugin's queue the way the end of a
 * request does and compares the scope of the flush with the expected one (none, targeted, full).
 * The category and the comment the script creates it deletes again. The test page stays in the
 * trash: under WPML a post created and deleted for good in one request ends that request with a
 * fatal error (WPML's job for new posts at the end of the request). The next run deletes it, or
 * the clean-up alone:
 *   KC_CLEANUP=1 wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-core.php
 */

use Kalmed\Cache\Cache;

$kc_host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
if ( ! in_array( $kc_host, [ 'localhost', '127.0.0.1' ], true ) ) {
	echo "STOP: this script runs on a local copy only.\n";
	return;
}
if ( ! class_exists( Cache::class ) ) {
	echo "STOP: KAL-Med Cache is not active.\n";
	return;
}

// Test pages left in the trash by an earlier run.
$leftovers = get_posts( [ 'post_type' => 'page', 'post_status' => 'trash', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_kalmed_cache_test_page', 'meta_value' => '1', 'suppress_filters' => true ] );
if ( getenv( 'KC_CLEANUP' ) ) {
	foreach ( $leftovers as $id ) {
		wp_delete_post( (int) $id, true );
	}
	Cache::run_queue();
	echo 'Test pages deleted from the trash: ' . count( $leftovers ) . "\n";
	return;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ] );
wp_set_current_user( $admins ? (int) $admins[0] : 1 );

$results = [];
$run     = static function ( string $name, string $expect, callable $action, int $max_paths = 0 ) use ( &$results ): void {
	Cache::run_queue(); // empty the queue after the previous scenario
	try {
		$action();
		$entry = Cache::run_queue();
		$error = '';
	} catch ( \Throwable $e ) {
		$entry = null;
		$error = get_class( $e ) . ': ' . $e->getMessage();
	}
	$scope = null === $entry ? 'none' : (string) $entry['scope'];
	$ok    = '' === $error && $scope === $expect;
	$note  = '';
	if ( $ok && $max_paths > 0 && (int) $entry['count'] > $max_paths ) {
		$ok   = false;
		$note = sprintf( '%d paths, at most %d expected', (int) $entry['count'], $max_paths );
	}
	if ( $ok && null !== $entry && 'flushed' !== ( $entry['siteground'] ?? '' ) ) {
		$ok   = false;
		$note = 'the stand-in did not confirm: ' . ( $entry['siteground'] ?? '?' );
	}
	$results[] = $ok;
	printf(
		"%s %-66s expected %-8s got %-8s %s%s\n",
		$ok ? 'OK  ' : 'FAIL',
		$name,
		$expect,
		$scope,
		null !== $entry ? '[' . ( 'targeted' === $scope ? implode( ' ', (array) $entry['paths'] ) . '; ' : '' ) . $entry['reason'] . ']' : '',
		'' !== $error ? ' ERROR: ' . $error : ( '' !== $note ? ' NOTE: ' . $note : '' )
	);
};

echo 'Post types with a page of their own: ' . implode( ', ', array_filter( get_post_types(), 'is_post_type_viewable' ) ) . "\n\n";

// --- P. Pages -------------------------------------------------------------------------------------
$page_id = 0;
$run( 'P1 new page as a draft', 'none', static function () use ( &$page_id ) {
	$page_id = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'KAL-Med Cache test page', 'post_content' => 'Test.', 'meta_input' => [ '_kalmed_cache_test_page' => '1' ] ] );
} );
$run( 'P2 draft edited', 'none', static function () use ( &$page_id ) {
	wp_update_post( [ 'ID' => $page_id, 'post_content' => 'Test 2.' ] );
} );
$run( 'P3 draft published', 'full', static function () use ( &$page_id ) {
	wp_publish_post( $page_id );
} );
$run( 'P4 published page edited', 'full', static function () use ( &$page_id ) {
	wp_update_post( [ 'ID' => $page_id, 'post_content' => 'Test 3.' ] );
} );
$run( 'P5 custom field of the page alone (update_post_meta) – not seen, by design', 'none', static function () use ( &$page_id ) {
	update_post_meta( $page_id, '_kalmed_cache_test', 'x' );
} );
$run( 'P6 purge_post( page ): its address only', 'targeted', static function () use ( &$page_id ) {
	Cache::purge_post( $page_id, 'test: purge_post' );
}, 1 );
$run( 'P7 purge_url( page address )', 'targeted', static function () use ( &$page_id ) {
	Cache::purge_url( (string) get_permalink( $page_id ), 'test: purge_url' );
}, 1 );
$run( 'P8 purge_url: whole site, foreign host, address with a parameter', 'none', static function () use ( &$page_id ) {
	Cache::purge_url( (string) get_option( 'home' ) . '/', 'test: whole site' );
	Cache::purge_url( 'https://example.com/some-page/', 'test: foreign host' );
	Cache::purge_url( get_permalink( $page_id ) . '?a=1', 'test: parameter' );
} );
$run( 'P9 flush_all()', 'full', static function () {
	Cache::flush_all( 'test: flush_all' );
} );

// --- C. Comments ----------------------------------------------------------------------------------
$comment_id = 0;
$run( 'C1 comment waiting for approval', 'none', static function () use ( &$comment_id, &$page_id ) {
	$comment_id = (int) wp_insert_comment( [ 'comment_post_ID' => $page_id, 'comment_content' => 'Cache test', 'comment_approved' => 0, 'comment_author' => 'Test', 'comment_author_email' => 'test-cache@example.com' ] );
} );
$run( 'C2 comment approved', 'targeted', static function () use ( &$comment_id ) {
	wp_set_comment_status( $comment_id, 'approve' );
}, 1 );
$run( 'C3 approved comment edited', 'targeted', static function () use ( &$comment_id ) {
	wp_update_comment( [ 'comment_ID' => $comment_id, 'comment_content' => 'Cache test 2' ] );
}, 1 );
$run( 'C4 comment deleted', 'targeted', static function () use ( &$comment_id ) {
	wp_delete_comment( $comment_id, true );
}, 1 );

// --- F. Front page --------------------------------------------------------------------------------
$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
if ( $front_id > 0 && 'publish' === get_post_status( $front_id ) ) {
	$run( 'F1 purge_post( front page ): the whole site', 'full', static function () use ( $front_id ) {
		Cache::purge_post( $front_id, 'test: front page' );
	} );
} else {
	echo "--   F1 purge_post( front page ): skipped (the front page is not a page)\n";
}

// --- T. Terms and menu ----------------------------------------------------------------------------
$term_id = 0;
$run( 'T1 new category', 'full', static function () use ( &$term_id ) {
	$term    = wp_insert_term( 'KAL-Med Cache test ' . wp_rand( 1000, 9999 ), 'category' );
	$term_id = is_array( $term ) ? (int) $term['term_id'] : 0;
	if ( ! $term_id ) {
		throw new RuntimeException( 'the category could not be created' );
	}
} );
$run( 'T2 category edited', 'full', static function () use ( &$term_id ) {
	wp_update_term( $term_id, 'category', [ 'description' => 'Test.' ] );
} );
$run( 'T3 category deleted', 'full', static function () use ( &$term_id ) {
	wp_delete_term( $term_id, 'category' );
} );
$menus = wp_get_nav_menus();
if ( $menus ) {
	$run( 'T4 menu saved', 'full', static function () use ( $menus ) {
		wp_update_nav_menu_object( (int) $menus[0]->term_id, [ 'menu-name' => $menus[0]->name ] );
	} );
} else {
	echo "--   T4 menu saved: skipped (the site has no menu)\n";
}

// --- W. WP-Optimize integration, against a stub ---------------------------------------------------
// Only where the real WP-Optimize is not loaded: the stub has the three entry points the integration
// calls and records the calls. This checks the integration's own logic, not WP-Optimize itself.
if ( ! class_exists( 'WPO_Page_Cache' ) && ! function_exists( 'wpo_cache_flush' ) && ! function_exists( 'wpo_delete_files' ) ) {
	// phpcs:disable
	class WPO_Page_Cache {
		public static array $calls = [];
		public static bool $fail   = false;
		public static function delete_single_post_cache( $post_id ) {
			if ( self::$fail ) {
				throw new RuntimeException( 'stub failure' );
			}
			self::$calls[] = 'post ' . $post_id;
		}
		public static function delete_cache_by_url( $url, $recursive = false ) {
			self::$calls[] = 'url ' . $url . ( $recursive ? ' +children' : '' );
		}
	}
	function wpo_cache_flush() {
		WPO_Page_Cache::$calls[] = 'all';
	}
	function wpo_delete_files( $src, $rmdir = true ) {}
	// phpcs:enable

	$check = static function ( string $name, bool $ok, string $got ) use ( &$results ): void {
		$results[] = $ok;
		printf( "%s %-66s %s\n", $ok ? 'OK  ' : 'FAIL', $name, $got );
	};
	$page_url = (string) get_permalink( $page_id );
	Cache::run_queue();

	Cache::flush_all( 'test: WP-Optimize, full' );
	$entry = Cache::run_queue();
	$check( 'W1 full flush also flushes the other cache, first', [ 'all' ] === WPO_Page_Cache::$calls && 'flushed' === ( $entry['other'][0]['result'] ?? '' ) && ! Cache::entry_failed( $entry ), wp_json_encode( WPO_Page_Cache::$calls ) . ' ' . Cache::result_label( $entry ) );

	WPO_Page_Cache::$calls = [];
	Cache::purge_post( $page_id, 'test: WP-Optimize, post' );
	$entry = Cache::run_queue();
	$check( 'W2 purge_post: the post in the other cache', [ 'post ' . $page_id ] === WPO_Page_Cache::$calls && 'targeted' === $entry['scope'], wp_json_encode( WPO_Page_Cache::$calls ) );

	WPO_Page_Cache::$calls = [];
	Cache::purge_url( $page_url, 'test: WP-Optimize, address' );
	$entry = Cache::run_queue();
	$check( 'W3 purge_url: the address with its children in the other cache', [ 'url ' . $page_url . ' +children' ] === WPO_Page_Cache::$calls, wp_json_encode( WPO_Page_Cache::$calls, JSON_UNESCAPED_SLASHES ) );

	WPO_Page_Cache::$calls = [];
	WPO_Page_Cache::$fail  = true;
	Cache::purge_post( $page_id, 'test: WP-Optimize, failure' );
	$entry = Cache::run_queue();
	$check( 'W4 a failure of the other cache: reported, server cache still flushed', Cache::entry_failed( $entry ) && 'flushed' === ( $entry['siteground'] ?? '' ) && str_contains( Cache::result_label( $entry ), 'WP-Optimize: błąd (stub failure)' ), Cache::result_label( $entry ) );
	WPO_Page_Cache::$fail = false;

	$rows = (array) apply_filters( 'kalmed_cache_status_rows', [] );
	$check( 'W5 status row on the screen while the other cache exists', 1 === count( $rows ) && 'WP-Optimize' === ( $rows[0][0] ?? '' ), wp_json_encode( $rows, JSON_UNESCAPED_UNICODE ) );

	// Leave a clean last journal entry (the dashboard tile shows the latest one).
	Cache::flush_all( 'test: koniec testu WP-Optimize' );
	Cache::run_queue();
} else {
	echo "--   W1–W5 WP-Optimize integration against a stub: skipped (the real WP-Optimize is loaded)\n";
}

// --- E. End of the life of the page ---------------------------------------------------------------
$run( 'E1 published page to the trash', 'full', static function () use ( &$page_id ) {
	wp_trash_post( $page_id );
} );
if ( $leftovers ) {
	$run( 'E2 page deleted from the trash for good (from an earlier run)', 'none', static function () use ( $leftovers ) {
		foreach ( $leftovers as $id ) {
			wp_delete_post( (int) $id, true );
		}
	} );
} else {
	echo "--   E2 page deleted from the trash for good: skipped (no test page in the trash; the next run has one)\n";
}

$bad = count( array_filter( $results, static fn( $r ) => ! $r ) );
printf( "\nScenarios: %d, as expected: %d, not as expected: %d.\n", count( $results ), count( $results ) - $bad, $bad );
