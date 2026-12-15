<?php
/**
 * The settings of the site: whether the second step is required, and of which roles besides the
 * administrators.
 *
 * @package KalmedSecurity
 */

declare(strict_types=1);

namespace Kalmed\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	public const OPTION = 'kalmed_security_settings';

	/**
	 * @return array{require: bool, roles: string[]}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$roles  = [];
		foreach ( (array) ( $stored['roles'] ?? [] ) as $role ) {
			if ( is_string( $role ) && '' !== $role ) {
				$roles[] = $role;
			}
		}

		return [
			'require' => ! empty( $stored['require'] ),
			'roles'   => array_values( array_unique( $roles ) ),
		];
	}

	/**
	 * @param string[] $roles Role keys asked for; only roles offered by extra_role_choices() are kept.
	 */
	public static function save( bool $require, array $roles ): void {
		$allowed = array_keys( self::extra_role_choices() );
		$roles   = array_values( array_intersect( $allowed, array_map( 'strval', $roles ) ) );

		update_option(
			self::OPTION,
			[
				'require' => $require,
				'roles'   => $roles,
			]
		);
	}

	/**
	 * Roles that can work in the panel and are not administrators: the roles the requirement can
	 * be widened to. Administrators (the capability "manage_options") are always covered.
	 *
	 * @return array<string, string> Role key => translated name.
	 */
	public static function extra_role_choices(): array {
		$choices = [];
		foreach ( wp_roles()->roles as $key => $role ) {
			$caps = (array) ( $role['capabilities'] ?? [] );
			if ( ! empty( $caps['manage_options'] ) ) {
				continue;
			}
			if ( ! empty( $caps['edit_posts'] ) || ! empty( $caps['manage_woocommerce'] ) ) {
				$choices[ (string) $key ] = translate_user_role( (string) ( $role['name'] ?? $key ) );
			}
		}

		return $choices;
	}
}
