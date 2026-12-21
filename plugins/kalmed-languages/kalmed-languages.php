<?php
/**
 * Plugin Name:       KAL-Med Languages
 * Description:       Dwa języki strony bez WPML: język z adresu (/en/), wersje językowe wpisów i kategorii z istniejących tabel icl_*, adresy, znaczniki hreflang, tłumaczenia tekstów, wspólny stan i cena wersji produktu, e-maile w języku zamówienia. Wersja 0.2.0 służy do prób na kopii lokalnej – nie włączać na produkcji. Wspólna wtyczka kalmed.co.uk i Apteki KAL-Med.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Kalmed UK
 * Text Domain:       kalmed-languages
 */

declare(strict_types=1);

namespace Kalmed\Languages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.2.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-languages.php';
require_once __DIR__ . '/includes/class-translations.php';
require_once __DIR__ . '/includes/class-request.php';
require_once __DIR__ . '/includes/class-links.php';
require_once __DIR__ . '/includes/class-queries.php';
require_once __DIR__ . '/includes/class-writer.php';
require_once __DIR__ . '/includes/class-strings.php';
require_once __DIR__ . '/includes/class-packs.php';
require_once __DIR__ . '/includes/class-switcher.php';
require_once __DIR__ . '/includes/class-compat.php';
require_once __DIR__ . '/includes/integrations/class-woocommerce.php';
require_once __DIR__ . '/includes/integrations/class-woocommerce-sync.php';
require_once __DIR__ . '/includes/integrations/class-woocommerce-emails.php';
require_once __DIR__ . '/includes/integrations/class-blocksy.php';
require_once __DIR__ . '/includes/integrations/class-aioseo.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-cli.php';
	\WP_CLI::add_command( 'kalmed-languages', Cli::class );
}

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
}

// The plugin works only with its own settings saved and with WPML switched off: two language
// plugins on one request would each rewrite the other's addresses and queries. In every other
// case it does nothing at all, so activating it by mistake changes nothing on the site.
if ( Settings::ready() && ! Settings::wpml_active() ) {
	Languages::boot();
	// The language of the request is needed before any other plugin loads its texts or builds
	// an address, so it is read here, while plugins are still being loaded.
	Request::register();
	Links::register();
	Queries::register();
	Writer::register();
	Strings::register();
	Packs::register();
	Switcher::register();
	Compat::register();
	WooCommerce::register();
	ProductSync::register();
	OrderEmails::register();
	Blocksy::register();
	Aioseo::register();
}
