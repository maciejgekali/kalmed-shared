<?php
/**
 * Test accounts and facts about the site for tests/test-security.js. Local copy only.
 *
 *   wp eval-file <this file> create
 *   wp eval-file <this file> delete
 *
 * "create" makes accounts with made-up addresses and prints one line of JSON:
 *   kalmed-2fa-app      - administrator, authenticator app and recovery codes set up, one application password,
 *   kalmed-2fa-none     - administrator, no second step,
 *   kalmed-2fa-manager  - shop manager, no second step (only with WooCommerce),
 *   kalmed-2fa-customer - customer (only with WooCommerce).
 * "delete" removes them, and every account with an address at security-test.example.
 * The test script calls both by itself.
 */

if ( 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Local copy only.\n" );
	exit( 1 );
}
if ( ! class_exists( 'Two_Factor_Core' ) ) {
	fwrite( STDERR, "The plugin Two Factor is not active.\n" );
	exit( 1 );
}
if ( ! class_exists( '\Kalmed\Security\Two_Factor' ) ) {
	fwrite( STDERR, "The plugin KAL-Med Security is not active.\n" );
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/user.php';

$woocommerce = class_exists( 'WooCommerce' );
$logins      = [
	'kalmed-2fa-app'  => 'administrator',
	'kalmed-2fa-none' => 'administrator',
];
if ( $woocommerce ) {
	$logins['kalmed-2fa-manager']  = 'shop_manager';
	$logins['kalmed-2fa-customer'] = 'customer';
}
$action = $args[0] ?? '';

foreach ( array_keys( $logins ) as $login ) {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( $existing->ID );
	}
}
foreach ( get_users( [ 'search' => '*@security-test.example', 'search_columns' => [ 'user_email' ] ] ) as $leftover ) {
	wp_delete_user( $leftover->ID );
}
if ( 'delete' === $action ) {
	echo "deleted\n";
	return;
}
if ( 'create' !== $action ) {
	fwrite( STDERR, "Usage: eval-file test-accounts.php create|delete\n" );
	exit( 1 );
}

$password = wp_generate_password( 24, false );
$ids      = [];
foreach ( $logins as $login => $role ) {
	$id = wp_insert_user( [
		'user_login' => $login,
		'user_pass'  => $password,
		'user_email' => $login . '@security-test.example',
		'role'       => $role,
	] );
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() . "\n" );
		exit( 1 );
	}
	$ids[ $login ] = $id;
}

// The first account: authenticator app and recovery codes, the way the profile screen saves them.
Two_Factor_Core::get_providers();
$app_user = get_user_by( 'id', $ids['kalmed-2fa-app'] );
$totp     = Two_Factor_Totp::get_instance();
$secret   = Two_Factor_Totp::generate_key();
$totp->set_user_totp_key( $app_user->ID, $secret );
Two_Factor_Core::enable_provider_for_user( $app_user->ID, 'Two_Factor_Totp' );
$codes = Two_Factor_Backup_Codes::get_instance()->generate_codes( $app_user );
Two_Factor_Core::enable_provider_for_user( $app_user->ID, 'Two_Factor_Backup_Codes' );

// An application password, as a phone application or an integration would have.
$created      = WP_Application_Passwords::create_new_application_password( $app_user->ID, [ 'name' => 'kalmed-security-test' ] );
$app_password = is_wp_error( $created ) ? '' : (string) $created[0];

// Every REST route served by the users controller of WordPress: the routes the plugin closes.
$user_routes = [];
foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
	foreach ( $handlers as $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof WP_REST_Users_Controller ) {
			$user_routes[ $route ] = true;
		}
	}
}

// A published page to ask for: its oEmbed answer and its "embed" view.
$pages    = get_posts( [ 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] );
$page_url = $pages ? get_permalink( $pages[0] ) : '';

// An account with published content: the kind WordPress shows in the public list of users and
// gives an author archive to.
$author_id = (int) $GLOBALS['wpdb']->get_var(
	"SELECT post_author FROM {$GLOBALS['wpdb']->posts} WHERE post_status = 'publish' AND post_type IN ('post','page','product') GROUP BY post_author ORDER BY COUNT(*) DESC LIMIT 1"
);
$author    = $author_id ? get_userdata( $author_id ) : false;

$site = [
	'home'           => untrailingslashit( home_url() ),
	'woocommerce'    => $woocommerce,
	'wpml'           => defined( 'ICL_SITEPRESS_VERSION' ),
	'version'        => \Kalmed\Security\VERSION,
	'pause_file'     => \Kalmed\Security\Two_Factor::pause_file(),
	'mu_plugins'     => WPMU_PLUGIN_DIR,
	'page_url'       => $page_url,
	'user_routes'    => array_keys( $user_routes ),
	'author'         => $author ? [ 'id' => $author->ID, 'nicename' => $author->user_nicename, 'login' => $author->user_login, 'display' => $author->display_name ] : null,
	'setting_before' => get_option( \Kalmed\Security\Settings::OPTION, null ),
];
if ( $woocommerce ) {
	$account_pl = wc_get_page_permalink( 'myaccount' );
	$site['my_account']    = $account_pl;
	$site['my_account_en'] = '';
	if ( $site['wpml'] ) {
		// The address of a translation is read after WPML is switched to its language; the page
		// slug is translated too (/moje-konto/ and /en/my-account/).
		$account_en = (int) apply_filters( 'wpml_object_id', wc_get_page_id( 'myaccount' ), 'page', false, 'en' );
		if ( $account_en > 0 ) {
			$current = apply_filters( 'wpml_current_language', null );
			do_action( 'wpml_switch_language', 'en' );
			$site['my_account_en'] = (string) get_permalink( $account_en );
			do_action( 'wpml_switch_language', $current );
		}
		if ( $site['my_account_en'] === $account_pl ) {
			$site['my_account_en'] = '';
		}
	}
	$site['checkout']      = wc_get_page_permalink( 'checkout' );
	$site['cart']          = wc_get_page_permalink( 'cart' );
	$products              = wc_get_products( [ 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock', 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] );
	$site['product_id']    = $products ? $products[0]->get_id() : 0;
	$site['product_url']   = $products ? get_permalink( $products[0]->get_id() ) : '';
}

echo wp_json_encode( [
	'password' => $password,
	'app'      => [ 'login' => 'kalmed-2fa-app', 'id' => $app_user->ID, 'secret' => $secret, 'codes' => array_values( $codes ), 'app_password' => $app_password ],
	'none'     => [ 'login' => 'kalmed-2fa-none', 'id' => $ids['kalmed-2fa-none'], 'email' => 'kalmed-2fa-none@security-test.example' ],
	'manager'  => $woocommerce ? [ 'login' => 'kalmed-2fa-manager', 'id' => $ids['kalmed-2fa-manager'], 'email' => 'kalmed-2fa-manager@security-test.example' ] : null,
	'customer' => $woocommerce ? [ 'login' => 'kalmed-2fa-customer', 'id' => $ids['kalmed-2fa-customer'], 'email' => 'kalmed-2fa-customer@security-test.example' ] : null,
	'site'     => $site,
] ) . "\n";
