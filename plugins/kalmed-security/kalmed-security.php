<?php
/**
 * Plugin Name:       KAL-Med Security
 * Description:       Ochrona panelu: loginy kont nie są publiczne (REST API, oEmbed, archiwum autora, komunikat formularza logowania), nagłówki bezpieczeństwa i wymóg logowania dwuetapowego dla administratorów (drugi etap daje wtyczka „Two Factor”). Wspólna wtyczka kalmed.co.uk i Apteki KAL-Med.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Kalmed UK
 * Text Domain:       kalmed-security
 */

declare(strict_types=1);

namespace Kalmed\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '1.0.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-logins.php';
require_once __DIR__ . '/includes/class-headers.php';
require_once __DIR__ . '/includes/class-two-factor.php';

Logins::register();
Headers::register();

// The hooks of "Two Factor" never fire on a site without that plugin, so there is nothing to
// switch on or off per site.
Two_Factor::register();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
}
