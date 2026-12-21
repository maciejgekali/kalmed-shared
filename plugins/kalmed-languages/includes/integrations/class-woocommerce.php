<?php
/**
 * WooCommerce: the shop page as the archive of products in each language, the cart in the
 * language of the page, the language of an order, names of delivery methods.
 *
 * Keeping stock, prices and other shared fields equal between the language versions of a
 * product is in ProductSync; e-mails in the language of the order are in OrderEmails.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WooCommerce {

	public static function register(): void {
		add_filter( 'kalmed_languages_slug_groups', [ self::class, 'shop_slug_group' ] );
		add_filter( 'kalmed_languages_archive_page', [ self::class, 'archive_page' ], 10, 2 );
		add_action( 'woocommerce_cart_loaded_from_session', [ self::class, 'cart_in_current_language' ], 5 );
		add_action( 'woocommerce_checkout_create_order', [ self::class, 'order_language' ], 10, 1 );
		add_filter( 'woocommerce_package_rates', [ self::class, 'rate_labels' ], 20 );
		add_filter( 'woocommerce_attribute_label', [ self::class, 'attribute_label' ], 10, 3 );
		add_filter( 'woocommerce_gateway_title', [ self::class, 'gateway_title' ], 10, 2 );
		add_filter( 'woocommerce_gateway_description', [ self::class, 'gateway_description' ], 10, 2 );
	}

	private static function shop_page(): int {
		return (int) Queries::raw_option( 'woocommerce_shop_page_id' );
	}

	/**
	 * The archive of products lives at the address of the shop page, and that address differs
	 * between languages (/sklep/ and /en/shop/). WooCommerce builds the rewrite rules for the
	 * address of one language only – the language in force when the rules were built.
	 *
	 * @param mixed $groups
	 * @return mixed
	 */
	public static function shop_slug_group( $groups ) {
		$shop = self::shop_page();
		if ( ! is_array( $groups ) || ! $shop ) {
			return $groups;
		}
		$variants = [];
		foreach ( Translations::versions( 'post_page', $shop ) as $language => $page ) {
			$uri = get_page_uri( $page );
			if ( is_string( $uri ) && '' !== $uri ) {
				$variants[ $language ] = $uri;
			}
		}
		if ( count( $variants ) > 1 ) {
			$groups[] = [
				'kind'     => 'archive',
				'name'     => 'product',
				'variants' => $variants,
			];
		}

		return $groups;
	}

	/**
	 * @param mixed $page
	 * @param mixed $post_type
	 * @return mixed
	 */
	public static function archive_page( $page, $post_type ) {
		return 'product' === $post_type && self::shop_page() ? self::shop_page() : $page;
	}

	/**
	 * A product put in the cart on a Polish page is its Polish version; on an English page the
	 * same cart shows the English version (name, address, variation labels). Stock and price are
	 * shared between the versions, so the totals do not change.
	 *
	 * @param mixed $cart
	 */
	public static function cart_in_current_language( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || Languages::ALL === Languages::current() ) {
			return;
		}
		$language = Languages::current_code();
		$contents = $cart->get_cart_contents();
		$changed  = false;

		foreach ( $contents as $key => $item ) {
			$product_id   = (int) ( $item['product_id'] ?? 0 );
			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			if ( ! $product_id ) {
				continue;
			}
			$new_product   = Translations::version( 'post_product', $product_id, $language ) ?: $product_id;
			$new_variation = $variation_id ? ( Translations::version( 'post_product_variation', $variation_id, $language ) ?: $variation_id ) : 0;
			if ( $new_product === $product_id && $new_variation === $variation_id ) {
				continue;
			}
			// A product with variations moves only as a whole: both the product and the variation
			// must have the version.
			if ( $variation_id && ( $new_product === $product_id ) !== ( $new_variation === $variation_id ) ) {
				continue;
			}
			$product = wc_get_product( $new_variation ?: $new_product );
			if ( ! $product || 'publish' !== get_post_status( $new_product ) ) {
				continue;
			}
			$contents[ $key ]['product_id']   = $new_product;
			$contents[ $key ]['variation_id'] = $new_variation;
			$contents[ $key ]['data']         = $product;
			if ( $new_variation && $product instanceof \WC_Product_Variation ) {
				$contents[ $key ]['variation'] = $product->get_variation_attributes();
			}
			$changed = true;
		}

		if ( $changed ) {
			$cart->set_cart_contents( $contents );
		}
	}

	/**
	 * The language of the page the order was placed on, under the meta key WooCommerce
	 * Multilingual used, so that old and new orders are read the same way.
	 *
	 * @param mixed $order
	 */
	public static function order_language( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$order->update_meta_data( 'wpml_language', Languages::current_code() );
		}
	}

	/**
	 * The name of a product's own attribute ("Ilość tabletek"): WooCommerce Multilingual kept its
	 * translations in the product's meta "attr_label_translations" (language => attribute key =>
	 * name) and left the Polish name in the attributes of the English version.
	 *
	 * @param mixed $label
	 * @param mixed $name
	 * @param mixed $product
	 * @return mixed
	 */
	public static function attribute_label( $label, $name, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			// The templates of the product page ask for the label without naming the product.
			$product = $GLOBALS['product'] ?? null;
		}
		if ( ! $product instanceof \WC_Product || ! is_string( $name ) || Languages::ALL === Languages::current() ) {
			return $label;
		}
		$id   = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$map  = get_post_meta( $id, 'attr_label_translations', true );
		$key  = sanitize_title( $name );
		$code = Languages::current_code();

		return is_array( $map ) && isset( $map[ $code ][ $key ] ) && is_string( $map[ $code ][ $key ] ) && '' !== $map[ $code ][ $key ] ? $map[ $code ][ $key ] : $label;
	}

	/**
	 * Name and description of a payment method are typed in its settings in one language. Their
	 * translations come from two places: String Translation's context for payment methods, and –
	 * for a text typed in English – the site's own translations of the text domain "woocommerce"
	 * (see Packs).
	 *
	 * @param mixed $text
	 */
	private static function gateway_text( $text, string $name ) {
		if ( ! is_string( $text ) || '' === $text || Languages::ALL === Languages::current() ) {
			return $text;
		}
		$entry = Strings::entry( 'admin_texts_woocommerce_gateways', $name );
		if ( $entry && $entry['value'] === $text ) {
			return $entry['translation'];
		}

		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.TextDomainMismatch, WordPress.WP.I18n.LowLevelTranslationFunction
		return translate( $text, 'woocommerce' );
	}

	/**
	 * @param mixed $title
	 * @param mixed $gateway_id
	 * @return mixed
	 */
	public static function gateway_title( $title, $gateway_id ) {
		return self::gateway_text( $title, (string) $gateway_id . '_gateway_title' );
	}

	/**
	 * @param mixed $description
	 * @param mixed $gateway_id
	 * @return mixed
	 */
	public static function gateway_description( $description, $gateway_id ) {
		return self::gateway_text( $description, (string) $gateway_id . '_gateway_description' );
	}

	/**
	 * Names of delivery methods: WooCommerce Multilingual kept their translations in String
	 * Translation under the context "admin_texts_woocommerce_shipping", name
	 * "<method><instance>_shipping_method_title".
	 *
	 * A translation is used only while the name of the method is still the text that was
	 * translated. On the shop one of these translations belongs to an older name of the method and
	 * is itself Polish; WPML shows it on the English checkout. The name set in the method's own
	 * settings (translated as an option text) is the better source there.
	 *
	 * @param mixed $rates
	 * @return mixed
	 */
	public static function rate_labels( $rates ) {
		if ( ! is_array( $rates ) || Languages::ALL === Languages::current() ) {
			return $rates;
		}
		foreach ( $rates as $rate ) {
			if ( $rate instanceof \WC_Shipping_Rate ) {
				$entry = Strings::entry( 'admin_texts_woocommerce_shipping', $rate->get_method_id() . $rate->get_instance_id() . '_shipping_method_title' );
				if ( $entry && $entry['value'] === $rate->get_label() ) {
					$rate->set_label( $entry['translation'] );
				}
			}
		}

		return $rates;
	}
}
