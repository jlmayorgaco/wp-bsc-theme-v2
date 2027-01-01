<?php
/**
 * Grupo de control estable por campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use InvalidArgumentException;

/**
 * La pertenencia sale de un HMAC de `campaña|persona` con un secreto de la cuenta: no depende del orden, del tamaño de la
 * audiencia ni del momento, se reproduce igual en cada ejecución y no se puede adivinar sin el secreto. Cambiar el secreto
 * o los puntos base reparte de nuevo, así que el módulo los guarda con la campaña al programarla.
 */
final class ControlGroup {
	/** Mayor proporción de control permitida: 50 %. */
	public const MAX_BASIS_POINTS = 5000;

	/**
	 * Configura el reparto.
	 *
	 * @param string $secret Secreto de la cuenta (16 bytes o más).
	 * @param int    $basis_points Proporción de control en puntos base (100 = 1 %). Cero apaga el control.
	 * @throws InvalidArgumentException Si el secreto es corto o la proporción sale de rango.
	 */
	public function __construct( private readonly string $secret, private readonly int $basis_points ) {
		if ( strlen( $secret ) < 16 || $basis_points < 0 || $basis_points > self::MAX_BASIS_POINTS ) {
			throw new InvalidArgumentException( 'invalid_control_group' );
		}
	}

	/**
	 * Clave seudónima estable de una clienta: la misma en todos los canales, para que quien queda en control no reciba ninguno.
	 *
	 * @param int $customer Cuenta de la tienda.
	 * @throws InvalidArgumentException Si no es una cuenta.
	 */
	public static function customer_key( int $customer ): string {
		if ( $customer < 1 ) {
			throw new InvalidArgumentException( 'invalid_control_key' );
		}
		return 'customer:' . $customer;
	}

	/**
	 * Indica si la persona queda en el grupo de control de la campaña.
	 *
	 * @param string $campaign Identificador de la campaña.
	 * @param string $person Clave seudónima de la persona (nunca teléfono ni correo).
	 * @return bool Verdadero si no debe recibir el mensaje.
	 * @throws InvalidArgumentException Si falta la campaña o la persona.
	 */
	public function holds_out( string $campaign, string $person ): bool {
		if ( '' === $campaign || '' === $person || str_contains( $campaign, '|' ) ) {
			throw new InvalidArgumentException( 'invalid_control_key' );
		}
		if ( 0 === $this->basis_points ) {
			return false;
		}
		$digest = hash_hmac( 'sha256', $campaign . '|' . $person, $this->secret );
		return hexdec( substr( $digest, 0, 8 ) ) % 10000 < $this->basis_points;
	}

	/**
	 * Reparte una audiencia. El resultado no depende del orden de entrada.
	 *
	 * @param string            $campaign Identificador de la campaña.
	 * @param array<int,string> $people Claves de persona.
	 * @return array{control:list<string>,treatment:list<string>} Grupos ordenados y sin repetidos.
	 */
	public function split( string $campaign, array $people ): array {
		$people = array_values( array_unique( $people ) );
		sort( $people, SORT_STRING );
		$out = array(
			'control'   => array(),
			'treatment' => array(),
		);
		foreach ( $people as $person ) {
			$out[ $this->holds_out( $campaign, $person ) ? 'control' : 'treatment' ][] = $person;
		}
		return $out;
	}
}
