<?php
/**
 * Scenarios of the Polylang integration of KAL-Med Cache – LOCAL COPY ONLY. They need Polylang
 * with at least two languages (kalmed.co.uk).
 *
 * Run from the site's directory, with the stand-in for Site Tools running (see README.md,
 * "Testy lokalne"):
 *   wp eval-file wp-content/plugins/kalmed-cache/tests/scenarios-polylang.php
 *
 * The script creates two test pages, one per language, links them as translations of each
 * other, and deletes them again at the end. String translations are saved once with a test
 * entry and put back.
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
if ( ! function_exists( 'pll_languages_list' ) || count( (array) pll_languages_list() ) < 2 ) {
	echo "STOP: Polylang with at least two languages is needed.\n";
	return;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ] );
wp_set_current_user( $admins ? (int) $admins[0] : 1 );

$languages = array_values( array_map( 'strval', (array) pll_languages_list() ) );
$first     = (string) pll_default_language();
$second    = (string) current( array_diff( $languages, [ $first ] ) );

$results = [];
$check   = static function ( string $name, bool $ok, string $got ) use ( &$results ): void {
	$results[] = $ok;
	printf( "%s %-74s %s\n", $ok ? 'OK  ' : 'FAIL', $name, $got );
};

/**
 * Performs an action, sends the queue the way the end of a request does and compares the scope
 * (none, targeted, full) and, for a targeted flush, the exact list of paths.
 */
$run = static function ( string $name, string $expect, callable $action, ?array $expect_paths = null ) use ( $check ): void {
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
	$paths = null === $entry ? [] : array_map( 'strval', (array) $entry['paths'] );
	$ok    = '' === $error && $scope === $expect;
	$note  = '';
	if ( $ok && null !== $expect_paths ) {
		$want = $expect_paths;
		$have = $paths;
		sort( $want );
		sort( $have );
		if ( $want !== $have || count( $want ) !== (int) $entry['count'] ) {
			$ok   = false;
			$note = ' NOTE: expected paths ' . implode( ' ', $want );
		}
	}
	if ( $ok && null !== $entry && 'flushed' !== ( $entry['siteground'] ?? '' ) ) {
		$ok   = false;
		$note = ' NOTE: the stand-in did not confirm: ' . ( $entry['siteground'] ?? '?' );
	}
	$check(
		$name,
		$ok,
		sprintf( 'expected %s, got %s %s', $expect, $scope, null !== $entry ? '[' . ( 'targeted' === $scope ? implode( ' ', $paths ) . '; ' : '' ) . $entry['reason'] . ']' : '' )
			. ( '' !== $error ? ' ERROR: ' . $error : $note )
	);
};

$path_of = static fn( int $post_id ): string => (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ) . '(.*)';

printf( "Polylang %s, languages: %s (default: %s)\n\n", defined( 'POLYLANG_VERSION' ) ? POLYLANG_VERSION : '?', implode( ', ', $languages ), $first );

// --- I. The integration itself ----------------------------------------------------------------------
$check(
	'I1 the WPML integration stands down on a Polylang site',
	false === has_filter( 'kalmed_cache_post_urls', [ \Kalmed\Cache\Wpml_Integration::class, 'translation_urls' ] )
		&& false === has_filter( 'kalmed_cache_root_paths', [ \Kalmed\Cache\Wpml_Integration::class, 'language_roots' ] )
		&& false !== has_filter( 'kalmed_cache_post_urls', [ \Kalmed\Cache\Polylang_Integration::class, 'translation_urls' ] ),
	''
);
$roots = (array) apply_filters( 'kalmed_cache_root_paths', [ Cache::site_path() ], Cache::site_path() );
$want  = [];
foreach ( $languages as $slug ) {
	$want[] = Cache::site_path() . $slug . '/';
	$want[] = trailingslashit( (string) wp_parse_url( (string) pll_home_url( $slug ), PHP_URL_PATH ) );
}
$check( 'I2 language roots: the directory and the front page of every language', ! array_diff( $want, $roots ), implode( ' ', $roots ) );

// --- T. Two test pages, translations of each other --------------------------------------------------
$page_a = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'KAL-Med Cache test ' . $first, 'post_content' => 'Test.', 'meta_input' => [ '_kalmed_cache_test_page' => '1' ] ] );
$page_b = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'KAL-Med Cache test ' . $second, 'post_content' => 'Test.', 'meta_input' => [ '_kalmed_cache_test_page' => '1' ] ] );
pll_set_post_language( $page_a, $first );
pll_set_post_language( $page_b, $second );
pll_save_post_translations( [ $first => $page_a, $second => $page_b ] );
Cache::run_queue();

$run( 'T1 both versions are drafts: purge_post does nothing', 'none', static function () use ( $page_a, $page_b ) {
	Cache::purge_post( $page_a, 'test: drafts' );
	Cache::purge_post( $page_b, 'test: drafts' );
} );

// Published the way the editor does it: wp_publish_post() alone leaves a draft without a slug, and a
// page without a slug has the address of the front page.
wp_update_post( [ 'ID' => $page_a, 'post_status' => 'publish' ] );
$run( 'T2 one version published: purge_post( published ) flushes its address only', 'targeted', static function () use ( $page_a ) {
	Cache::purge_post( $page_a, 'test: one version published' );
}, [ $path_of( $page_a ) ] );
$run( 'T3 one version published: purge_post( the draft version ) does nothing', 'none', static function () use ( $page_b ) {
	Cache::purge_post( $page_b, 'test: the draft version' );
} );

wp_update_post( [ 'ID' => $page_b, 'post_status' => 'publish' ] );
$both = [ $path_of( $page_a ), $path_of( $page_b ) ];
$run( 'T4 both published: purge_post( ' . $first . ' ) flushes both language versions', 'targeted', static function () use ( $page_a ) {
	Cache::purge_post( $page_a, 'test: both versions' );
}, $both );
$run( 'T5 both published: purge_post( ' . $second . ' ) flushes both language versions', 'targeted', static function () use ( $page_b ) {
	Cache::purge_post( $page_b, 'test: both versions' );
}, $both );
$run( 'T6 both versions asked for in one request: each address once', 'targeted', static function () use ( $page_a, $page_b ) {
	Cache::purge_post( $page_a, 'test: both asked' );
	Cache::purge_post( $page_b, 'test: both asked' );
}, $both );

// The same list whatever the language of the request (under WPML get_permalink() follows the
// language of the request; under Polylang it must not).
if ( function_exists( 'PLL' ) && is_object( PLL() ) && isset( PLL()->model ) ) {
	$before   = PLL()->curlang ?? null;
	$per_lang = [];
	foreach ( $languages as $slug ) {
		PLL()->curlang     = PLL()->model->get_language( $slug );
		$urls              = (array) apply_filters( 'kalmed_cache_post_urls', [ $page_a => get_permalink( $page_a ) ], $page_a );
		$per_lang[ $slug ] = wp_json_encode( $urls, JSON_UNESCAPED_SLASHES );
	}
	PLL()->curlang = $before;
	$check( 'T7 the same addresses whatever the language of the request', 1 === count( array_unique( $per_lang ) ) && 2 === count( (array) json_decode( (string) current( $per_lang ), true ) ), (string) current( $per_lang ) );
}

$comment_id = (int) wp_insert_comment( [ 'comment_post_ID' => $page_b, 'comment_content' => 'Cache test', 'comment_approved' => 0, 'comment_author' => 'Test', 'comment_author_email' => 'test-cache@example.com' ] );
$run( 'T8 comment approved under one version: both language versions', 'targeted', static function () use ( $comment_id ) {
	wp_set_comment_status( $comment_id, 'approve' );
}, $both );
wp_delete_comment( $comment_id, true );

// --- F. Front pages and language roots --------------------------------------------------------------
$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
$fronts   = $front_id > 0 ? array_filter( array_map( 'intval', (array) pll_get_post_translations( $front_id ) ), static fn( int $id ): bool => 'publish' === get_post_status( $id ) ) : [];
if ( $fronts ) {
	foreach ( $fronts as $slug => $id ) {
		$run( 'F1 purge_post( front page, ' . $slug . ' ): the whole site', 'full', static function () use ( $id ) {
			Cache::purge_post( (int) $id, 'test: front page' );
		} );
	}
} else {
	echo "--   F1 purge_post( front page ): skipped (the front page is not a page)\n";
}
$run( 'F2 purge_url with children: front page and directory of every language refused', 'none', static function () use ( $languages ) {
	foreach ( $languages as $slug ) {
		Cache::purge_url( (string) pll_home_url( $slug ), 'test: language front page' );
		Cache::purge_url( rtrim( (string) get_option( 'home' ), '/' ) . '/' . $slug . '/', 'test: language directory' );
	}
} );
$home_second = (string) pll_home_url( $second );
if ( trailingslashit( (string) wp_parse_url( $home_second, PHP_URL_PATH ) ) !== Cache::site_path() ) {
	$run( 'F3 purge_url without children: the front page of a language alone is allowed', 'targeted', static function () use ( $home_second ) {
		Cache::purge_url( $home_second, 'test: language front page alone', false );
	}, [ (string) wp_parse_url( $home_second, PHP_URL_PATH ) ] );
}

// --- S. String translations -------------------------------------------------------------------------
if ( class_exists( 'PLL_MO' ) && function_exists( 'PLL' ) && isset( PLL()->model ) ) {
	$language = PLL()->model->get_language( $second );
	$original = get_term_meta( (int) $language->term_id, '_pll_strings_translations', true );
	$save     = static function ( bool $with_test_entry ) use ( $language ): void {
		$mo = new PLL_MO();
		$mo->import_from_db( $language );
		if ( $with_test_entry ) {
			$mo->add_entry( $mo->make_entry( 'KAL-Med Cache test string', 'KAL-Med Cache test translation ' . wp_rand( 1000, 9999 ) ) );
		}
		$mo->export_to_db( $language );
	};

	$run( 'S1 string translation saved outside the panel (WP-CLI, import): nothing', 'none', static function () use ( $save ) {
		$save( true );
	} );
	update_term_meta( (int) $language->term_id, '_pll_strings_translations', wp_slash( $original ) );

	// The panel, for is_admin(): a stand-in for the current screen.
	$screen_before             = $GLOBALS['current_screen'] ?? null;
	$GLOBALS['current_screen'] = new class() { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		public function in_admin(): bool {
			return true;
		}
	};
	$run( 'S2 string translation saved in the panel: the whole site', 'full', static function () use ( $save ) {
		$save( true );
	} );
	$run( 'S3 string translations saved in the panel without a change: nothing', 'none', static function () use ( $save ) {
		$save( false );
	} );
	update_term_meta( (int) $language->term_id, '_pll_strings_translations', wp_slash( $original ) );
	if ( null === $screen_before ) {
		unset( $GLOBALS['current_screen'] );
	} else {
		$GLOBALS['current_screen'] = $screen_before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	Cache::run_queue();
	$check( 'S4 string translations put back as they were', get_term_meta( (int) $language->term_id, '_pll_strings_translations', true ) === $original, '' );
} else {
	echo "--   S1–S4 string translations: skipped (Polylang's PLL_MO class is not loaded)\n";
}

// --- E. Clean-up ------------------------------------------------------------------------------------
wp_delete_post( $page_a, true );
wp_delete_post( $page_b, true );
Cache::run_queue();
$check( 'E1 test pages deleted', null === get_post( $page_a ) && null === get_post( $page_b ), '' );

$bad = count( array_filter( $results, static fn( $r ) => ! $r ) );
printf( "\nScenarios: %d, as expected: %d, not as expected: %d.\n", count( $results ), count( $results ) - $bad, $bad );
