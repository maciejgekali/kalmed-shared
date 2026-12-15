<?php
/**
 * Security headers on everything WordPress generates: no guessing of file types, no showing of
 * the site inside a frame of another site, the referrer rule and, on a site served over HTTPS,
 * "HTTPS only" for 180 days (sub-domains are not included).
 *
 * Files served by the web server itself (images, styles) do not pass through WordPress and do
 * not get them. A content security policy is not sent.
 *
 * @package KalmedSecurity
 */

declare(strict_types=1);

namespace Kalmed\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Headers {

	public static function register(): void {
		add_action( 'init', [ self::class, 'send' ], -10 );
		add_action( 'template_redirect', [ self::class, 'allow_embed_view' ], 0 );
	}

	/**
	 * The headers this site sends: name => value.
	 *
	 * @return array<string, string>
	 */
	public static function headers(): array {
		$headers = [
			'X-Content-Type-Options' => 'nosniff',
			'X-Frame-Options'        => 'SAMEORIGIN',
			'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		];
		if ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			$headers['Strict-Transport-Security'] = 'max-age=15552000';
		}

		/**
		 * A site takes a header out (unset) or changes its value here, for example when a payment
		 * method has to show a page of the site inside a frame of another site.
		 *
		 * @param array<string, string> $headers Name => value.
		 */
		$filtered = apply_filters( 'kalmed_security_headers', $headers );
		$clean    = [];
		foreach ( is_array( $filtered ) ? $filtered : $headers as $name => $value ) {
			// A header name or value with a line break in it would let one header smuggle in another.
			if ( is_string( $name ) && is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9-]+$/', $name ) && '' !== $value && 1 !== preg_match( '/[\r\n]/', $value ) ) {
				$clean[ $name ] = $value;
			}
		}

		return $clean;
	}

	public static function send(): void {
		if ( headers_sent() ) {
			return;
		}
		foreach ( self::headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * The small "embed" view of a page exists to be shown inside a frame on another site.
	 */
	public static function allow_embed_view(): void {
		if ( is_embed() && ! headers_sent() ) {
			header_remove( 'X-Frame-Options' );
		}
	}
}
