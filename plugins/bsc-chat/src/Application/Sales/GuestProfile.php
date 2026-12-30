<?php
/** Reglas del alta voluntaria de una compra de invitada. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

/** Reglas sin acceso a cuentas, pedidos ni transporte. */
final class GuestProfile {
	public const TTL = 900;

	public static function eligible( bool $enabled, bool $authorised, bool $paid, int $customer, bool $consent ): bool {
		return $enabled && $authorised && $paid && 0 === $customer && $consent;
	}

	/** @return array{order:int,token:string}|null */
	public static function parse( string $value ): ?array {
		if ( 1 !== preg_match( '/^([1-9][0-9]{0,14})\.([a-f0-9]{64})$/D', $value, $match ) ) {
			return null;
		}
		return array( 'order' => (int) $match[1], 'token' => $match[2] );
	}
}
