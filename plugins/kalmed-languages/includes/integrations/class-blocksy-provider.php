<?php
/**
 * The language provider handed to Blocksy. Loaded only from inside the theme's registration
 * hook, when the theme's base class exists.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Blocksy_Provider extends \Blocksy\I18n\Provider {

	public function get_id() {
		return 'kalmed-languages';
	}

	public function is_active() {
		return Languages::booted();
	}

	public function get_current_language( $format = 'locale' ) {
		$code = Languages::current_code();
		if ( '' === $code ) {
			return self::NOT_KNOWN;
		}
		if ( 'slug' === $format ) {
			return $code;
		}
		$locale = Languages::locale( $code );

		return '' !== $locale ? $locale : self::NOT_KNOWN;
	}

	public function get_languages() {
		$result = [];
		foreach ( Languages::all() as $language ) {
			$result[] = [
				'id'   => $language['locale'],
				'name' => $language['name'],
			];
		}

		return $result;
	}

	public function translate_post_id( $post_id, $args = [] ) {
		$language = isset( $args['language'] ) && 'default' === $args['language'] ? Languages::default() : Languages::current_code();
		$version  = Translations::post_version( (int) $post_id, $language );

		return $version ? $version : $post_id;
	}

	public function get_switcher_descriptors( $args ) {
		$descriptors = [];
		foreach ( Switcher::languages( ! empty( $args['hide_missing_language'] ) ) as $language ) {
			$descriptor = [
				'url'              => $language['url'],
				'country_flag_url' => $language['country_flag_url'],
				'language_code'    => $language['language_code'],
				'native_name'      => $language['native_name'],
				'short_name'       => strtoupper( $language['language_code'] ),
			];
			if ( $language['active'] ) {
				$descriptors['current'] = $descriptor;
			} else {
				$descriptors[] = $descriptor;
			}
		}

		return $descriptors;
	}

	public function supports_hide_missing_language() {
		return true;
	}
}
