<?php
/**
 * Plugin Name:       KAL-Med Mail
 * Description:       Wysyła pocztę WordPressa (formularze, powiadomienia, sklep) przez Microsoft 365 z jednej wskazanej skrzynki. Wspólna wtyczka kalmed.co.uk i Apteki KAL-Med.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Kalmed UK
 * Text Domain:       kalmed-mail
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.1.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-graph.php';
require_once __DIR__ . '/includes/class-transport.php';

Transport::register();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
}
