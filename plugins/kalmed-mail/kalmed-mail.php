<?php
/**
 * Plugin Name:       KAL-Med Mail
 * Description:       Wysyła pocztę WordPressa (formularze, powiadomienia, sklep) przez Microsoft 365 z jednej wskazanej skrzynki. Wspólna wtyczka kalmed.co.uk i Apteki KAL-Med.
 * Version:           0.2.0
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

const VERSION = '0.2.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-graph.php';
require_once __DIR__ . '/includes/class-queue.php';
require_once __DIR__ . '/includes/class-health.php';
require_once __DIR__ . '/includes/class-transport.php';

Transport::register();
Queue::register();
Health::register();

// The planned work (hourly self-check, queue runs) stops with the plugin; waiting messages stay
// in the database and go out when the plugin is switched on again, if still younger than a day.
register_deactivation_hook( __FILE__, [ Health::class, 'unschedule' ] );

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::register();
}
