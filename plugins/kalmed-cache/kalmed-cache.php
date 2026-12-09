<?php
/**
 * Plugin Name:       KAL-Med Cache
 * Description:       Czyści cache stron serwera SiteGround (Dynamic Cache) po każdej zmianie widocznej dla odwiedzających: treści, menu, ustawień i wdrożeniu plików, a w sklepie także po zmianie ceny i stanu produktu. Wspólna wtyczka kalmed.co.uk i Apteki KAL-Med.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Kalmed UK
 * Text Domain:       kalmed-cache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '1.1.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-cache.php';
require_once __DIR__ . '/includes/integrations/class-woocommerce.php';
require_once __DIR__ . '/includes/integrations/class-wpml.php';
require_once __DIR__ . '/includes/integrations/class-polylang.php';
require_once __DIR__ . '/includes/integrations/class-wp-optimize.php';

Cache::register();

// Integrations only add hooks and filters of the plugin they serve. Without that plugin on the
// site those hooks never fire, so there is nothing to switch on or off per site.
Woo_Integration::register();
Wpml_Integration::register();
Polylang_Integration::register();
Wpo_Integration::register();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
}
