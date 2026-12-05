<?php
/**
 * WP-Optimize, transition period: while its page cache still exists on a site, it is flushed
 * together with the server's cache, and before it (the core asks for "other caches" first).
 *
 * Once WP-Optimize is removed from the site, the class WPO_Page_Cache is gone and this
 * integration does nothing.
 *
 * Function names were read in WP-Optimize 4.7.1.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Wpo_Integration {

	private const NAME = 'WP-Optimize';

	public static function register(): void {
		add_filter( 'kalmed_cache_other_caches', [ self::class, 'flush' ], 10, 4 );
		add_filter( 'kalmed_cache_status_rows', [ self::class, 'status_row' ] );
	}

	/**
	 * @param mixed $results  Results of other integrations so far.
	 * @param mixed $scope    "full" or "targeted".
	 * @param mixed $post_ids Posts of a targeted flush (every language version).
	 * @param mixed $urls     Plain addresses of a targeted flush: URL => with children?
	 * @return array<int,array{name:string,result:string}>
	 */
	public static function flush( $results, $scope, $post_ids = [], $urls = [] ): array {
		$results = is_array( $results ) ? $results : [];
		if ( ! class_exists( '\WPO_Page_Cache' ) ) {
			return $results;
		}
		// A failure of the other cache plugin must never stop a product or an order from being saved.
		try {
			if ( 'full' === $scope ) {
				if ( ! function_exists( 'wpo_cache_flush' ) ) {
					return $results;
				}
				wpo_cache_flush();
			} else {
				if ( ! function_exists( 'wpo_delete_files' ) ) {
					return $results;
				}
				foreach ( (array) $post_ids as $post_id ) {
					if ( get_post( (int) $post_id ) ) {
						\WPO_Page_Cache::delete_single_post_cache( (int) $post_id );
					}
				}
				foreach ( (array) $urls as $url => $with_children ) {
					\WPO_Page_Cache::delete_cache_by_url( (string) $url, (bool) $with_children );
				}
			}
			$results[] = [ 'name' => self::NAME, 'result' => 'flushed' ];
		} catch ( \Throwable $e ) {
			$results[] = [ 'name' => self::NAME, 'result' => 'failed: ' . sanitize_text_field( $e->getMessage() ) ];
		}
		return $results;
	}

	/**
	 * A row for the status table on the plugin's screen, only while WP-Optimize is on the site.
	 *
	 * @param mixed $rows List of [ label, text ].
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function status_row( $rows ): array {
		$rows = is_array( $rows ) ? $rows : [];
		if ( class_exists( '\WPO_Page_Cache' ) ) {
			$config = get_option( 'wpo_cache_config' );
			$on     = is_array( $config ) && ! empty( $config['enable_page_caching'] );
			$rows[] = [ self::NAME, $on ? 'cache stron włączony – wtyczka czyści także jego kopie (okres przejściowy)' : 'wtyczka aktywna, cache stron wyłączony' ];
		}
		return $rows;
	}
}
