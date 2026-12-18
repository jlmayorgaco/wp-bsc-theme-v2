<?php
/**
 * Lectura de la rutina declarada.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\OperationRejected;
use Closure;

/** Read only the authorized declared profile. */
final readonly class CustomerSummary {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param Closure $read Scoped profile reader.
	 */
	public function __construct( private Closure $read ) {}

	/**
	 * Ejecuta la operación dentro del ámbito autorizado.
	 *
	 * @param array<string,mixed> $scope Trusted authenticated scope.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function handle( array $scope ): array {
		$result = ( $this->read )( $scope );
		if ( null === $result ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $result;
	}
}
