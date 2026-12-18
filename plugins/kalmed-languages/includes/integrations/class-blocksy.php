<?php
/**
 * Blocksy: registers this plugin as the theme's source of languages (language switcher of the
 * header, translated header texts, "current language" conditions of content blocks). The theme
 * has an official place for that since 2.1.64; older versions simply see no language plugin.
 *
 * @package KalmedLanguages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Blocksy {

	public static function register(): void {
		add_action( 'blocksy:i18n:register-providers', [ self::class, 'provide' ] );
	}

	/**
	 * @param mixed $registry
	 */
	public static function provide( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) || ! class_exists( '\Blocksy\I18n\Provider' ) ) {
			return;
		}
		// The theme's base class exists only now: plugins are loaded before the theme.
		require_once __DIR__ . '/class-blocksy-provider.php';
		$registry->register( new Blocksy_Provider() );
	}
}
