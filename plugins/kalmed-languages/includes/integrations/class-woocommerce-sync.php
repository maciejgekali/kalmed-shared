<?php
/**
 * WooCommerce: one product in two languages is two posts, and the shop must never show a
 * different price or stock in each of them.
 *
 * Three rules, the same WooCommerce Multilingual followed:
 *
 * 1. Stock belongs to the whole group. An order changes the stock of every version in the same
 *    database query, whichever version was bought; a stock or availability set on one version in
 *    the panel goes to the others.
 * 2. Everything else that is shared (prices, SKU, GTIN, tax, weight and size, images, categories,
 *    tags, delivery class, linked products, date, order on lists, visibility) belongs to the
 *    version in the default language – the original. Saving the original copies these fields to
 *    the other versions; saving another version brings them back from the original. Ids of images,
 *    terms and products are replaced by their versions in the language of the receiving product.
 * 3. A product that has just become the version of another one takes all of the above from it.
 *
 * Texts are never copied: name, descriptions, address name, attribute values, SEO fields.
 *
 * Not here yet: creating the missing versions of variations, copying the structure of attributes.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProductSync {

	/** Fields of the whole group: the version that was saved gives them to the others. */
	private const STOCK = [ 'stock_quantity', 'stock_status' ];

	/** Fields of the original, for products and variations alike. */
	private const SHARED = [
		'regular_price',
		'sale_price',
		'date_on_sale_from',
		'date_on_sale_to',
		'sku',
		'global_unique_id',
		'manage_stock',
		'backorders',
		'low_stock_amount',
		'weight',
		'length',
		'width',
		'height',
		'tax_class',
		'virtual',
		'downloadable',
		'download_limit',
		'download_expiry',
		'menu_order',
		'date_created',
		'image_id',
		'shipping_class_id',
	];

	/** Fields of the original that only a product has (a variation takes them from its product). */
	private const SHARED_PRODUCT = [
		'tax_status',
		'sold_individually',
		'catalog_visibility',
		'featured',
		'gallery_image_ids',
		'category_ids',
		'tag_ids',
		'brand_ids',
		'upsell_ids',
		'cross_sell_ids',
	];

	/** Fields of the original that only a variation has: switched on or off. */
	private const SHARED_VARIATION = [ 'status' ];

	/** Fields holding ids of terms: field => taxonomy. */
	private const TERMS = [
		'category_ids'      => 'product_cat',
		'tag_ids'           => 'product_tag',
		'brand_ids'         => 'product_brand',
		'shipping_class_id' => 'product_shipping_class',
	];

	/**
	 * Custom fields that the fields above already cover, or that are not this plugin's to copy.
	 * Whatever else the settings list as "copied" is copied as stored.
	 */
	private const COVERED_META = [
		'_sku', '_global_unique_id', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_price',
		'total_sales', '_tax_status', '_tax_class', '_manage_stock', '_backorders', '_low_stock_amount', '_sold_individually',
		'_weight', '_length', '_width', '_height', '_upsell_ids', '_crosssell_ids', '_virtual', '_downloadable',
		'_product_image_gallery', '_download_limit', '_download_expiry', '_thumbnail_id', '_stock', '_stock_status',
	];

	/** Fields that are numbers: "8.5" and "8.50" are the same price. A SKU is not one: "0123" is not "123". */
	private const NUMBERS = [ 'regular_price', 'sale_price', 'weight', 'length', 'width', 'height', 'stock_quantity', 'low_stock_amount', 'download_limit', 'download_expiry', 'menu_order' ];

	/** Fields that are one id: none is none, written as 0 or as an empty text. */
	private const IDS = [ 'image_id', 'shipping_class_id' ];

	/** Returned by in_language() for a field that should stay as it is on the receiving product. */
	private const LEAVE = "\0leave";

	/** True while this class itself saves a version, so that its own saves are not synchronised again. */
	private static bool $busy = false;

	public static function register(): void {
		add_filter( 'woocommerce_update_product_stock_query', [ self::class, 'stock_query' ], 10, 4 );
		add_action( 'woocommerce_updated_product_stock', [ self::class, 'stock_updated' ] );
		add_action( 'woocommerce_updated_product_sales', [ self::class, 'sales_updated' ] );
		add_action( 'woocommerce_update_product', [ self::class, 'saved' ], 20, 2 );
		add_action( 'woocommerce_update_product_variation', [ self::class, 'saved' ], 20, 2 );
		add_action( 'kalmed_languages_linked', [ self::class, 'linked' ], 10, 3 );
		add_filter( 'wc_product_has_unique_sku', [ self::class, 'sku_taken' ], 10, 3 );
		add_filter( 'wc_product_has_global_unique_id', [ self::class, 'global_unique_id_taken' ], 10, 3 );
	}

	// The group of a product.

	private static function kind( int $product_id ): string {
		$type = get_post_type( $product_id );

		return 'product' === $type || 'product_variation' === $type ? 'post_' . $type : '';
	}

	/**
	 * @return array<string,int> Language => id of every version that exists as a post of the same
	 *                           type, the product itself included; empty when it has no versions.
	 */
	private static function versions( int $product_id ): array {
		$kind = self::kind( $product_id );
		if ( '' === $kind ) {
			return [];
		}
		$versions = [];
		foreach ( Translations::versions( $kind, $product_id ) as $language => $id ) {
			if ( $id === $product_id || self::kind( $id ) === $kind ) {
				$versions[ $language ] = $id;
			}
		}

		return count( $versions ) > 1 && in_array( $product_id, $versions, true ) ? $versions : [];
	}

	/**
	 * @return int[] The other versions of a product.
	 */
	private static function others( int $product_id ): array {
		return array_values( array_diff( self::versions( $product_id ), [ $product_id ] ) );
	}

	// Stock.

	/**
	 * An order changes the stock with one query ("stock = stock - 2") so that two orders placed at
	 * the same moment cannot lose each other's change. The same query is made to cover every
	 * version of the product, so the versions cannot drift apart either.
	 *
	 * @param mixed $sql
	 * @param mixed $product_id
	 * @param mixed $new_stock
	 * @param mixed $operation
	 * @return mixed
	 */
	public static function stock_query( $sql, $product_id = 0, $new_stock = null, $operation = 'set' ) {
		global $wpdb;

		$product_id = (int) $product_id;
		$others     = is_string( $sql ) && $product_id > 0 ? self::others( $product_id ) : [];
		if ( ! $others ) {
			return $sql;
		}
		$list = implode( ',', array_map( 'intval', $others ) );

		// The query changes rows that exist.
		foreach ( $others as $other ) {
			add_post_meta( $other, '_stock', 0, true );
		}
		if ( 'set' !== $operation ) {
			// "Two fewer" is right only when every version starts from the same number.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "UPDATE {$wpdb->postmeta} t JOIN {$wpdb->postmeta} s ON s.post_id = {$product_id} AND s.meta_key = '_stock' SET t.meta_value = s.meta_value WHERE t.post_id IN ({$list}) AND t.meta_key = '_stock'" );
		}

		$rewritten = preg_replace( '/\bpost_id\s*=\s*' . $product_id . '\b/', 'post_id IN (' . $product_id . ',' . $list . ')', $sql, -1, $count );

		// A query of a shape not known here is left alone; stock_updated() then copies the result.
		return is_string( $rewritten ) && 1 === $count ? $rewritten : $sql;
	}

	/**
	 * After the query: the other versions get fresh caches and a fresh row in WooCommerce's lookup
	 * table – and the stock itself, should the query not have reached them.
	 *
	 * @param mixed $product_id
	 */
	public static function stock_updated( $product_id ): void {
		self::copy_raw_meta( (int) $product_id, '_stock' );
	}

	/**
	 * The number of sales (used for sorting by popularity) is changed with a query of its own.
	 *
	 * @param mixed $product_id
	 */
	public static function sales_updated( $product_id ): void {
		self::copy_raw_meta( (int) $product_id, 'total_sales' );
	}

	/**
	 * Gives the stored value of one single-row custom field to the other versions, straight in
	 * the database, without saving the products.
	 */
	private static function copy_raw_meta( int $product_id, string $key ): void {
		global $wpdb;

		$others = $product_id > 0 ? self::others( $product_id ) : [];
		if ( ! $others ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $product_id, $key ) );
		if ( null === $value ) {
			return;
		}
		$store = \WC_Data_Store::load( 'product' );
		foreach ( $others as $other ) {
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $other, $key ) );
			if ( null === $current ) {
				add_post_meta( $other, $key, wp_slash( $value ), true );
			} elseif ( (string) $current !== (string) $value ) {
				$wpdb->update(
					$wpdb->postmeta,
					[ 'meta_value' => $value ], // phpcs:ignore WordPress.DB.SlowDBQuery
					[
						'post_id'  => $other,
						'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
					]
				);
			}
			wp_cache_delete( $other, 'post_meta' );
			if ( $store->has_callable( 'refresh_product_lookup_table' ) ) {
				$store->refresh_product_lookup_table( $other );
			}
		}
		// phpcs:enable
	}

	// Saving.

	/**
	 * @return string[] The fields of the original for this kind of product.
	 */
	private static function shared_fields( \WC_Product $product ): array {
		$fields = array_merge( self::SHARED, $product->is_type( 'variation' ) ? self::SHARED_VARIATION : self::SHARED_PRODUCT );

		/**
		 * The fields a version takes from the original. Each needs get_<field>() and set_<field>().
		 *
		 * @param string[]    $fields
		 * @param \WC_Product $product The receiving product.
		 */
		$fields = apply_filters( 'kalmed_languages_product_shared_fields', $fields, $product );

		return is_array( $fields ) ? array_values( array_filter( $fields, 'is_string' ) ) : [];
	}

	/**
	 * A product or a variation was saved.
	 *
	 * @param mixed $product_id
	 * @param mixed $product
	 */
	public static function saved( $product_id, $product = null ): void {
		$product_id = (int) $product_id;
		if ( self::$busy || $product_id <= 0 ) {
			return;
		}
		$versions = self::versions( $product_id );
		if ( ! $versions ) {
			return;
		}

		self::$busy = true;
		try {
			$objects = [];
			foreach ( $versions as $language => $id ) {
				$object = $id === $product_id && $product instanceof \WC_Product && $product->get_id() === $id ? $product : wc_get_product( $id );
				if ( $object instanceof \WC_Product ) {
					$objects[ $language ] = $object;
				}
			}
			$saved_in = (string) array_search( $product_id, $versions, true );
			$saved    = $objects[ $saved_in ] ?? null;
			$original = $objects[ Languages::default() ] ?? null;
			if ( ! $saved ) {
				return;
			}

			$changed = [];
			foreach ( $objects as $language => $object ) {
				if ( $original && $object !== $original && self::copy( $original, $object, self::shared_fields( $object ), $language ) ) {
					$changed[ $language ] = true;
				}
				if ( $object !== $saved && self::copy( $saved, $object, self::STOCK, $language ) ) {
					$changed[ $language ] = true;
				}
			}
			foreach ( array_keys( $changed ) as $language ) {
				self::save_in( $objects[ $language ], (string) $language );
			}
			if ( $original ) {
				foreach ( $objects as $object ) {
					if ( $object !== $original ) {
						self::copy_listed_meta( $original->get_id(), $object->get_id() );
					}
				}
			}
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * A product has just become the version of another one: it takes every shared field, the
	 * stock and the number of sales from the product it was linked to.
	 *
	 * @param mixed $kind
	 * @param mixed $id
	 * @param mixed $source_id
	 */
	public static function linked( $kind, $id = 0, $source_id = 0 ): void {
		$id        = (int) $id;
		$source_id = (int) $source_id;
		if ( self::$busy || ! in_array( $kind, [ 'post_product', 'post_product_variation' ], true ) || ! in_array( $source_id, self::others( $id ), true ) ) {
			return;
		}
		$from     = wc_get_product( $source_id );
		$to       = wc_get_product( $id );
		$language = Translations::language( (string) $kind, $id );
		if ( ! $from instanceof \WC_Product || ! $to instanceof \WC_Product || null === $language ) {
			return;
		}

		self::$busy = true;
		try {
			if ( self::copy( $from, $to, array_merge( self::shared_fields( $to ), self::STOCK ), $language ) ) {
				self::save_in( $to, $language );
			}
			self::copy_listed_meta( $source_id, $id );
		} finally {
			self::$busy = false;
		}
		self::copy_raw_meta( $source_id, 'total_sales' );
	}

	/**
	 * What the next save of a product would change in its versions: for each version, the shared
	 * and stock fields that differ from the original's. Reads only. For a report before the plugin
	 * takes over from WPML, and for the panel.
	 *
	 * @return array<string,string[]> Language of the version => names of the fields; empty when all is equal.
	 */
	public static function differences( int $product_id ): array {
		$versions = self::versions( $product_id );
		$original = wc_get_product( $versions[ Languages::default() ] ?? 0 );
		if ( ! $original instanceof \WC_Product ) {
			return [];
		}
		$out = [];
		foreach ( $versions as $language => $id ) {
			$version = $id === $original->get_id() ? null : wc_get_product( $id );
			if ( ! $version instanceof \WC_Product ) {
				continue;
			}
			foreach ( array_merge( self::shared_fields( $version ), self::STOCK ) as $field ) {
				$getter = 'get_' . $field;
				if ( ! is_callable( [ $original, $getter ] ) || ! is_callable( [ $version, $getter ] ) ) {
					continue;
				}
				$value = self::in_language( $field, $original->{$getter}( 'edit' ), (string) $language );
				if ( self::LEAVE !== $value && ! self::same( $field, $value, $version->{$getter}( 'edit' ) ) ) {
					$out[ (string) $language ][] = $field;
				}
			}
		}

		return $out;
	}

	/**
	 * Saves a version with its own language in force: what WooCommerce looks up while saving (the
	 * default category, terms by name) is then found in the language of that version.
	 */
	private static function save_in( \WC_Product $product, string $language ): void {
		$in_force = Languages::current();
		Languages::switch_to( $language );
		try {
			$product->save();
		} finally {
			Languages::switch_to( $in_force );
		}
	}

	/**
	 * Sets on $to every listed field whose value differs from $from's.
	 *
	 * @param string[] $fields
	 * @return bool Whether anything was set; the caller saves.
	 */
	private static function copy( \WC_Product $from, \WC_Product $to, array $fields, string $language ): bool {
		$changed = false;
		foreach ( $fields as $field ) {
			$getter = 'get_' . $field;
			$setter = 'set_' . $field;
			if ( ! is_callable( [ $from, $getter ] ) || ! is_callable( [ $to, $getter ] ) || ! is_callable( [ $to, $setter ] ) ) {
				continue;
			}
			$value = self::in_language( $field, $from->{$getter}( 'edit' ), $language );
			if ( self::LEAVE === $value || self::same( $field, $value, $to->{$getter}( 'edit' ) ) ) {
				continue;
			}
			try {
				$to->{$setter}( $value instanceof \WC_DateTime ? clone $value : $value );
				$changed = true;
			} catch ( \Throwable $e ) {
				// WooCommerce refuses a value (a SKU taken by an unrelated product): the field
				// stays as it was and the rest is still copied.
				wc_get_logger()->warning(
					sprintf( 'KAL-Med Languages: pole "%s" produktu #%d nie zostało przeniesione na wersję #%d: %s', $field, $from->get_id(), $to->get_id(), $e->getMessage() ),
					[ 'source' => 'kalmed-languages' ]
				);
			}
		}

		return $changed;
	}

	/**
	 * A field's value as the version in $language should have it: ids of images, terms and
	 * products replaced by their versions.
	 *
	 * @param mixed $value
	 * @return mixed self::LEAVE when the field should be left alone on the receiving product.
	 */
	private static function in_language( string $field, $value, string $language ) {
		switch ( $field ) {
			case 'image_id':
				return self::image( (int) $value, $language );

			case 'gallery_image_ids':
				return array_values( array_filter( array_map( static fn( $id ): int => self::image( (int) $id, $language ), (array) $value ) ) );

			case 'upsell_ids':
			case 'cross_sell_ids':
				// A linked product without a version in this language has nothing to point at.
				return array_values( array_filter( array_map( static fn( $id ): int => Translations::post_version( (int) $id, $language ), (array) $value ) ) );

			case 'shipping_class_id':
				$term = self::term( (int) $value, self::TERMS[ $field ], $language );
				// A class without a version: better the receiving product's own than none.
				return (int) $value > 0 && 0 === $term ? self::LEAVE : $term;

			case 'category_ids':
			case 'tag_ids':
			case 'brand_ids':
				$terms = array_values( array_filter( array_map( static fn( $id ): int => self::term( (int) $id, self::TERMS[ $field ], $language ), (array) $value ) ) );
				// WooCommerce puts a product without a category into the default one; a product
				// whose categories have no versions keeps the categories it has.
				return 'category_ids' === $field && $value && ! $terms ? self::LEAVE : $terms;
		}

		return $value;
	}

	/** An image's version in the language, or the image itself: one file may serve every language. */
	private static function image( int $id, string $language ): int {
		return $id > 0 ? ( Translations::version( 'post_attachment', $id, $language ) ?: $id ) : 0;
	}

	/** A term's version in the language; the term itself in a taxonomy without versions; 0 when the version is missing. */
	private static function term( int $term_id, string $taxonomy, string $language ): int {
		if ( $term_id <= 0 || ! taxonomy_exists( $taxonomy ) ) {
			return 0;
		}

		return Queries::mode_of_taxonomy( $taxonomy ) ? Translations::term_version( $term_id, $taxonomy, $language ) : $term_id;
	}

	/**
	 * @param mixed $a
	 * @param mixed $b
	 */
	private static function same( string $field, $a, $b ): bool {
		$plain = static function ( $value ) {
			if ( $value instanceof \WC_DateTime ) {
				return (string) $value->getTimestamp();
			}
			if ( is_array( $value ) ) {
				return array_map( 'strval', array_values( $value ) );
			}
			if ( is_bool( $value ) ) {
				return $value ? '1' : '';
			}
			return null === $value ? '' : (string) $value;
		};
		$a = $plain( $a );
		$b = $plain( $b );
		if ( in_array( $field, self::IDS, true ) && ! is_array( $a ) && ! is_array( $b ) ) {
			return (int) $a === (int) $b;
		}
		if ( in_array( $field, self::NUMBERS, true ) && is_string( $a ) && is_string( $b ) && is_numeric( $a ) && is_numeric( $b ) ) {
			// "No number" (an empty text) is still different from zero.
			return (float) $a === (float) $b;
		}
		if ( is_array( $a ) && is_array( $b ) && isset( self::TERMS[ $field ] ) ) {
			// The order of terms means nothing; the order of images and linked products does.
			sort( $a );
			sort( $b );
		}

		return $a === $b;
	}

	/**
	 * The custom fields the settings list as "copied" and no product field covers (a shop's own
	 * fields, fields of other plugins): every value of the field, as stored.
	 */
	private static function copy_listed_meta( int $from, int $to ): void {
		$keys = ( Settings::get() ?? [] )['copied_meta'] ?? [];

		/**
		 * Custom fields copied as stored from the original to its versions.
		 *
		 * @param string[] $keys
		 * @param int      $from
		 * @param int      $to
		 */
		$keys = apply_filters( 'kalmed_languages_product_copied_meta', $keys, $from, $to );
		foreach ( is_array( $keys ) ? $keys : [] as $key ) {
			if ( ! is_string( $key ) || '' === $key || in_array( $key, self::COVERED_META, true ) || str_starts_with( $key, '_wpml_' ) ) {
				continue;
			}
			$values = get_post_meta( $from, $key, false );
			if ( $values === get_post_meta( $to, $key, false ) ) {
				continue;
			}
			delete_post_meta( $to, $key );
			foreach ( $values as $value ) {
				add_post_meta( $to, $key, wp_slash( $value ) );
			}
		}
	}

	// One SKU, one product – in all its languages.

	/**
	 * WooCommerce refuses a SKU that another product has. The versions of one product are meant
	 * to have the same SKU.
	 *
	 * @param mixed $found
	 * @param mixed $product_id
	 * @param mixed $sku
	 * @return mixed
	 */
	public static function sku_taken( $found, $product_id = 0, $sku = '' ) {
		return $found ? self::taken_outside_group( (int) $product_id, 'sku', (string) $sku ) : $found;
	}

	/**
	 * The same for the GTIN / EAN field.
	 *
	 * @param mixed $found
	 * @param mixed $product_id
	 * @param mixed $value
	 * @return mixed
	 */
	public static function global_unique_id_taken( $found, $product_id = 0, $value = '' ) {
		return $found ? self::taken_outside_group( (int) $product_id, 'global_unique_id', (string) $value ) : $found;
	}

	/**
	 * Whether a product that is not a version of $product_id has the value. Asked the way
	 * WooCommerce asks, of the same table.
	 */
	private static function taken_outside_group( int $product_id, string $column, string $value ): bool {
		global $wpdb;

		$own = $product_id > 0 ? self::others( $product_id ) : [];
		if ( ! $own ) {
			return true;
		}
		$column = 'sku' === $column ? 'sku' : 'global_unique_id';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$holders = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT posts.ID FROM {$wpdb->posts} AS posts
				 INNER JOIN {$wpdb->wc_product_meta_lookup} AS lookup ON posts.ID = lookup.product_id
				 WHERE posts.post_type IN ( 'product', 'product_variation' ) AND posts.post_status != 'trash'
				   AND lookup.{$column} = %s AND lookup.product_id <> %d",
				wp_slash( $value ),
				$product_id
			)
		);
		// phpcs:enable
		foreach ( is_array( $holders ) ? $holders : [] as $holder ) {
			if ( ! in_array( (int) $holder, $own, true ) ) {
				return true;
			}
		}

		return false;
	}
}
