<?php
/**
 * The logins of the accounts are not public.
 *
 * WordPress gives the list of users to anybody at /wp-json/wp/v2/users, puts the author's address
 * (with the login in it) into the oEmbed answer of every page, shows an archive page for every
 * author (/?author=1 leads to it) and its login form says whether a login exists. Here:
 *
 * - the user addresses of the REST API answer 404 to everybody who cannot edit content. On a shop
 *   anybody can register as a customer, so "logged in" is not enough: the list is for the people
 *   who work in the panel (the editor needs it). A logged-in customer still gets "me";
 * - the oEmbed answer has no author;
 * - the author archive answers 404 to the same people;
 * - the login form answers with one sentence for a wrong login and for a wrong password.
 *
 * Not done here, on purpose: the "lost password" form and the registration form of a shop still
 * say whether an address has an account.
 *
 * @package KalmedSecurity
 */

declare(strict_types=1);

namespace Kalmed\Security;

use WP_Error;
use WP_REST_Request;
use WP_REST_Users_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Logins {

	public static function register(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'hide_users' ], 10, 3 );
		add_filter( 'oembed_response_data', [ self::class, 'oembed_without_author' ], 20 );
		add_action( 'template_redirect', [ self::class, 'hide_author_archive' ], 1 );
		add_filter( 'wp_sitemaps_add_provider', [ self::class, 'sitemap_without_authors' ], 10, 2 );
		add_filter( 'authenticate', [ self::class, 'same_error_for_login_and_password' ], 100 );
	}

	/**
	 * Whether the person asking may see who the accounts of the site are.
	 */
	public static function may_see_accounts(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		/**
		 * The capability that opens the list of users and the author archives.
		 *
		 * @param string $capability Default "edit_posts": everybody who writes content.
		 */
		$capability = (string) apply_filters( 'kalmed_security_accounts_capability', 'edit_posts' );

		return current_user_can( $capability ) || current_user_can( 'list_users' );
	}

	/**
	 * The user addresses of the REST API answer as if they did not exist.
	 *
	 * The check is on the controller that would serve the request, not on the spelling of the
	 * address: WordPress matches routes without regard to letter case, and the same controller
	 * serves the list, a single user and "me".
	 *
	 * @param mixed           $response Result so far (null, a response or an error).
	 * @param mixed           $handler  The matched handler.
	 * @param WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function hide_users( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || self::may_see_accounts() ) {
			return $response;
		}
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof WP_REST_Users_Controller ) ) {
			return $response;
		}
		// A logged-in customer may read the own account, nothing else.
		if ( is_user_logged_in() && $request instanceof WP_REST_Request && 1 === preg_match( '#^/wp/v2/users/me/?$#i', $request->get_route() ) ) {
			return $response;
		}

		return new WP_Error(
			'rest_no_route',
			__( 'No route was found matching the URL and request method.' ), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- the core sentence, in the core translation.
			[ 'status' => 404 ]
		);
	}

	/**
	 * The oEmbed answer of a page names no author: the author's address holds the login.
	 *
	 * @param mixed $data The oEmbed data.
	 * @return mixed
	 */
	public static function oembed_without_author( $data ) {
		if ( is_array( $data ) ) {
			unset( $data['author_name'], $data['author_url'] );
		}

		return $data;
	}

	/**
	 * The archive of an author answers 404: its address holds the account's "nicename" (most often
	 * the login itself) and /?author=1, /?author=2 ... lead to it one account after another.
	 *
	 * Runs before the canonical redirect of WordPress (priority 10), so /?author=1 is not sent on
	 * to the address with the name in it.
	 */
	public static function hide_author_archive(): void {
		if ( ! is_author() || self::may_see_accounts() || ! self::author_archives_hidden() ) {
			return;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	private static function author_archives_hidden(): bool {
		/**
		 * A site that shows author pages to visitors on purpose switches this off.
		 *
		 * @param bool $hide Whether the author archives answer 404 to visitors.
		 */
		return (bool) apply_filters( 'kalmed_security_hide_author_archives', true );
	}

	/**
	 * The sitemap of WordPress (/wp-sitemap-users-1.xml) lists the author archives, so it would
	 * hand out the same addresses, and they answer 404 now. One sitemap is served to everybody, so
	 * this does not depend on who asks. A sitemap made by another plugin is that plugin's matter.
	 *
	 * @param mixed $provider The sitemap provider.
	 * @param mixed $name     Its name: "posts", "taxonomies" or "users".
	 * @return mixed
	 */
	public static function sitemap_without_authors( $provider, $name ) {
		return ( 'users' === $name && self::author_archives_hidden() ) ? false : $provider;
	}

	/**
	 * One sentence for a wrong login and for a wrong password.
	 *
	 * Runs after WordPress has checked the login and the password (priority 20) and after "Two
	 * Factor" (31). Only the three errors that tell the two cases apart are replaced; every other
	 * error (empty field, wrong second-step code, expired session) keeps its own text.
	 *
	 * @param mixed $user WP_User, WP_Error or null.
	 * @return mixed
	 */
	public static function same_error_for_login_and_password( $user ) {
		if ( ! is_wp_error( $user ) || ! in_array( $user->get_error_code(), [ 'invalid_username', 'invalid_email', 'incorrect_password' ], true ) ) {
			return $user;
		}
		$polish  = str_starts_with( determine_locale(), 'pl' );
		$message = $polish
			? '<strong>Błąd:</strong> nieprawidłowy login lub hasło.'
			: '<strong>Error:</strong> The username or password is incorrect.';
		$message .= ' <a href="' . esc_url( wp_lostpassword_url() ) . '">' . ( $polish ? 'Nie pamiętasz hasła?' : 'Lost your password?' ) . '</a>';

		// The code "incorrect_password" is kept: the login form shakes on it and other code may count failed logins by it.
		return new WP_Error( 'incorrect_password', $message );
	}
}
