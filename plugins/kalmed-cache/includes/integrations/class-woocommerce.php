<?php
/**
 * WooCommerce: what a change to a product means for cached pages.
 *
 * - TARGETED (the product's page in every language): a stock change that does not change
 *   availability (order, refund, delivery), a product save with nothing that lists show
 *   (description, SKU, custom fields), a change to one variation's stock or availability.
 * - FULL: price, name, address, publication status, catalogue visibility, category or
 *   availability of a product. These data are also on lists, in "related products" on other
 *   product pages and in search results, and a shop is often the front page, whose sorting and
 *   filtering are the same address with parameters.
 *
 * All hooks below belong to WooCommerce or act on its post types, so on a site without
 * WooCommerce none of this runs.
 *
 * Hook names and arguments were checked against WooCommerce 11.3.1.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Woo_Integration {

	/**
	 * Product properties visible away from the product's own page (lists, related products,
	 * search). A change to any of them flushes the whole site.
	 */
	private const CATALOG_PROPS = [
		'name',
		'slug',
		'status',
		'catalog_visibility',
		'featured',
		'price',
		'regular_price',
		'sale_price',
		'date_on_sale_from',
		'date_on_sale_to',
		'tax_status',
		'tax_class',
		'stock_status',
		'image_id',
		'category_ids',
		'tag_ids',
		'brand_ids',
		'parent_id',
		'menu_order',
		'post_password',
	];

	/** The same for a variation: its price and status change the price range of the parent product. */
	private const VARIATION_CATALOG_PROPS = [
		'status',
		'price',
		'regular_price',
		'sale_price',
		'date_on_sale_from',
		'date_on_sale_to',
		'tax_class',
		'parent_id',
	];

	/** Fields of the product's post whose change (e.g. in the editor) flushes the whole site. */
	private const CATALOG_POST_FIELDS = [ 'post_title', 'post_name', 'post_status', 'post_password', 'post_parent', 'menu_order' ];

	private const PRODUCT_TAXONOMIES = [ 'product_cat', 'product_tag', 'product_brand' ];

	private const POST_TYPES = [ 'product', 'product_variation' ];

	public static function register(): void {
		// Products have their own rules; the core leaves their posts alone.
		add_filter( 'kalmed_cache_claimed_post_types', static fn( $types ) => array_merge( (array) $types, self::POST_TYPES ) );
		add_filter( 'kalmed_cache_site_taxonomies', static fn( $taxonomies ) => array_merge( (array) $taxonomies, self::PRODUCT_TAXONOMIES ) );
		add_filter( 'kalmed_cache_purge_post_id', [ self::class, 'variation_to_product' ] );
		add_filter( 'kalmed_cache_capability', static fn( $capability ) => class_exists( '\WooCommerce' ) ? 'manage_woocommerce' : $capability );

		// A save through WooCommerce from anywhere (editor, admin-ajax, REST, cron, own code).
		add_action( 'woocommerce_before_product_object_save', [ self::class, 'on_product_before_save' ], 10, 1 );
		add_action( 'woocommerce_new_product', [ self::class, 'on_product_created' ], 10, 1 );
		add_action( 'woocommerce_new_product_variation', [ self::class, 'on_product_created' ], 10, 1 );
		add_action( 'woocommerce_update_product', [ self::class, 'on_product_saved' ], 10, 1 );
		add_action( 'woocommerce_update_product_variation', [ self::class, 'on_product_saved' ], 10, 1 );

		// Stock: orders, refunds, deliveries (also WooCommerce's direct write to the database).
		add_action( 'woocommerce_product_set_stock', [ self::class, 'on_stock_changed' ], 10, 1 );
		add_action( 'woocommerce_variation_set_stock', [ self::class, 'on_stock_changed' ], 10, 1 );
		add_action( 'woocommerce_updated_product_stock', [ self::class, 'on_stock_changed' ], 10, 1 );
		add_action( 'woocommerce_product_set_stock_status', [ self::class, 'on_stock_status_changed' ], 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', [ self::class, 'on_stock_status_changed' ], 10, 3 );

		// The product's post: title and status changed in the classic editor go through wp_update_post().
		add_action( 'post_updated', [ self::class, 'on_post_updated' ], 10, 3 );
		add_action( 'transition_post_status', [ self::class, 'on_post_status' ], 10, 3 );
		add_action( 'before_delete_post', [ self::class, 'on_post_deleted' ], 10, 1 );

		// A product moves to another category, tag or brand.
		add_action( 'set_object_terms', [ self::class, 'on_terms_set' ], 10, 6 );

		add_action( 'woocommerce_settings_saved', static fn() => Cache::flush_all( 'zapis ustawień WooCommerce' ) );

		// The plugin never reads or writes orders, so it works with either order storage (HPOS).
		add_action(
			'before_woocommerce_init',
			static function (): void {
				if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FILE, true );
				}
			}
		);
	}

	/** A variation is shown on the page of its parent product. @param mixed $post_id */
	public static function variation_to_product( $post_id ): int {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'product_variation' === $post->post_type ) {
			return (int) $post->post_parent;
		}
		return (int) $post_id;
	}

	/**
	 * Right before a product is saved WooCommerce knows what is changing. A change visible on
	 * lists flushes the whole site, any other one only the product's page.
	 *
	 * The hook runs after validate_props(), so get_changes() already holds the automatic change
	 * of "stock_status" as well.
	 *
	 * @param mixed $product
	 */
	public static function on_product_before_save( $product ): void {
		if ( ! $product instanceof \WC_Product || $product->get_id() <= 0 ) {
			return; // A new product: on_product_created().
		}
		$id           = (int) $product->get_id();
		$is_variation = $product->is_type( 'variation' );
		$root_id      = $is_variation ? (int) $product->get_parent_id() : $id;

		// WooCommerce counts '10' → '10.00' as a change too; only real differences matter.
		$before  = $product->get_data();
		$changed = [];
		foreach ( $product->get_changes() as $prop => $value ) {
			if ( 'meta_data' !== $prop && ! self::same_value( $before[ $prop ] ?? null, $value ) ) {
				$changed[] = (string) $prop;
			}
		}
		if ( ! $changed ) {
			return; // A save with no change to the basic data: on_product_saved() flushes the product's page.
		}

		$was_public = 'publish' === get_post_status( $root_id );
		$is_public  = $was_public;
		if ( ! $is_variation && in_array( 'status', $changed, true ) ) {
			$is_public = 'publish' === $product->get_status( 'edit' );
		}
		if ( ! $was_public && ! $is_public ) {
			return; // A draft before and after: no cached page shows it.
		}

		$catalog = array_values( array_intersect( $changed, $is_variation ? self::VARIATION_CATALOG_PROPS : self::CATALOG_PROPS ) );
		if ( $catalog ) {
			Cache::flush_all( sprintf( 'produkt nr %d: zmiana %s', $root_id, implode( ', ', $catalog ) ) );
			return;
		}
		Cache::purge_post( $root_id, sprintf( 'produkt nr %d: zmiana %s', $root_id, implode( ', ', array_slice( $changed, 0, 4 ) ) ) );
	}

	/** @param mixed $product_id */
	public static function on_product_created( $product_id ): void {
		$post = get_post( (int) $product_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$root_id = 'product_variation' === $post->post_type ? (int) $post->post_parent : (int) $post->ID;
		if ( 'publish' === get_post_status( $root_id ) ) {
			Cache::flush_all( sprintf( 'nowy %s nr %d', 'product_variation' === $post->post_type ? 'wariant produktu' : 'produkt', $root_id ) );
		}
	}

	/** Every save of a product or a variation (also of custom fields alone) refreshes the product's page. @param mixed $product_id */
	public static function on_product_saved( $product_id ): void {
		Cache::purge_post( (int) $product_id, sprintf( 'zapis produktu nr %d', (int) $product_id ) );
	}

	/** @param mixed $product A product object or its ID. */
	public static function on_stock_changed( $product ): void {
		$id = $product instanceof \WC_Product ? (int) $product->get_id() : (int) $product;
		if ( $id > 0 ) {
			Cache::purge_post( $id, sprintf( 'zmiana stanu magazynowego produktu nr %d', $id ) );
		}
	}

	/**
	 * A product stopped or started being available: its tile on lists changes too. A variation
	 * changes only the product's page; when the availability of the whole product changes
	 * because of it, WooCommerce reports that separately for the parent product.
	 *
	 * @param mixed $product_id
	 * @param mixed $status
	 * @param mixed $product
	 */
	public static function on_stock_status_changed( $product_id, $status = '', $product = null ): void {
		$id = (int) $product_id;
		if ( 'product_variation' === get_post_type( $id ) ) {
			Cache::purge_post( $id, sprintf( 'zmiana dostępności wariantu nr %d', $id ) );
			return;
		}
		if ( 'publish' === get_post_status( $id ) ) {
			Cache::flush_all( sprintf( 'produkt nr %d: dostępność „%s”', $id, sanitize_key( (string) $status ) ) );
		}
	}

	/**
	 * @param mixed $post_id
	 * @param mixed $after
	 * @param mixed $before
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || ! in_array( $after->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		if ( 'publish' !== $after->post_status && 'publish' !== $before->post_status ) {
			return;
		}
		if ( 'product_variation' === $after->post_type ) {
			Cache::purge_post( (int) $after->ID, sprintf( 'zapis wariantu nr %d', (int) $after->ID ) );
			return;
		}
		$changed = [];
		foreach ( self::CATALOG_POST_FIELDS as $field ) {
			if ( (string) $after->$field !== (string) $before->$field ) {
				$changed[] = $field;
			}
		}
		if ( $changed ) {
			Cache::flush_all( sprintf( 'produkt nr %d: zmiana %s', (int) $after->ID, implode( ', ', $changed ) ) );
		} else {
			Cache::purge_post( (int) $after->ID, sprintf( 'edycja produktu nr %d', (int) $after->ID ) );
		}
	}

	/**
	 * A product or a variation starts or stops being published.
	 *
	 * @param mixed $new_status
	 * @param mixed $old_status
	 * @param mixed $post
	 */
	public static function on_post_status( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		if ( ( 'publish' === $new_status ) === ( 'publish' === $old_status ) ) {
			return;
		}
		if ( 'product_variation' === $post->post_type ) {
			if ( 'publish' === get_post_status( (int) $post->post_parent ) ) {
				Cache::flush_all( sprintf( 'produkt nr %d: wariant %s', (int) $post->post_parent, 'publish' === $new_status ? 'opublikowany' : 'zdjęty' ) );
			}
			return;
		}
		Cache::flush_all( sprintf( 'product nr %d: %s', (int) $post->ID, 'publish' === $new_status ? 'publikacja' : 'zdjęcie z publikacji' ) );
	}

	/** @param mixed $post_id */
	public static function on_post_deleted( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'product' === $post->post_type && 'publish' === $post->post_status ) {
			Cache::flush_all( sprintf( 'usunięcie: product nr %d', (int) $post->ID ) );
		}
	}

	/**
	 * @param mixed $object_id
	 * @param mixed $terms
	 * @param mixed $tt_ids
	 * @param mixed $taxonomy
	 * @param mixed $append
	 * @param mixed $old_tt_ids
	 */
	public static function on_terms_set( $object_id, $terms = [], $tt_ids = [], $taxonomy = '', $append = false, $old_tt_ids = [] ): void {
		if ( ! in_array( $taxonomy, self::PRODUCT_TAXONOMIES, true ) ) {
			return;
		}
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );
		sort( $new );
		sort( $old );
		if ( $new === $old || 'publish' !== get_post_status( (int) $object_id ) ) {
			return;
		}
		Cache::flush_all( sprintf( 'produkt nr %d: zmiana przypisania (%s)', (int) $object_id, (string) $taxonomy ) );
	}

	/**
	 * Whether the old and the new value of a product property mean the same.
	 *
	 * @param mixed $old
	 * @param mixed $new
	 */
	private static function same_value( $old, $new ): bool {
		if ( $old instanceof \DateTimeInterface ) {
			$old = $old->getTimestamp();
		}
		if ( $new instanceof \DateTimeInterface ) {
			$new = $new->getTimestamp();
		}
		if ( is_array( $old ) && is_array( $new ) ) {
			sort( $old );
			sort( $new );
			return $old == $new; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- '12' and 12 in a list of IDs are the same.
		}
		if ( is_numeric( $old ) && is_numeric( $new ) ) {
			return (float) $old === (float) $new;
		}
		if ( ( null === $old || is_scalar( $old ) ) && ( null === $new || is_scalar( $new ) ) ) {
			return (string) $old === (string) $new;
		}
		return $old == $new; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}
}
