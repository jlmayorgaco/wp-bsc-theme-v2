<?php
/**
 * Concesión explícita de capacidades a roles existentes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\Capabilities;

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * Apply a complete, explicit decision from an authorized setup operation.
 *
 * @param array<string,list<string>> $grants Capabilities indexed by existing role name.
 * @throws InvalidArgumentException When a role or capability is malformed.
 * @throws RuntimeException When a role does not exist.
 */
return static function ( array $grants ): void {
	// Validar toda la decisión antes de escribir.
	foreach ( $grants as $role_name => $caps ) {
		if ( ! is_string( $role_name ) || '' === $role_name || ! is_array( $caps ) ) {
			throw new InvalidArgumentException( 'invalid_role_grants' );
		}
		foreach ( $caps as $cap ) {
			if ( ! is_string( $cap ) || ! Capabilities::known( $cap ) ) {
				throw new InvalidArgumentException( 'invalid_capability' );
			}
		}
	}
	$roles = array();
	foreach ( $grants as $role_name => $caps ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			throw new RuntimeException( 'role_not_found' );
		}
		$roles[ $role_name ] = $role;
	}
	foreach ( $grants as $role_name => $caps ) {
		$role = $roles[ $role_name ];
		foreach ( $caps as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap, true );
			}
		}
	}
};
