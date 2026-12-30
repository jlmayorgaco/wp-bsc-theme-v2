<?php
/**
 * Validación y edición de rutinas voluntarias.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\OperationRejected;
use Closure;

/** Replace or erase explicitly declared preferences and routines. */
final readonly class SaveRoutine {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param Closure $write Atomic scoped writer.
	 */
	public function __construct( private Closure $write ) {}

	/**
	 * Ejecuta la operación dentro del ámbito autorizado.
	 *
	 * @param array<string,mixed> $scope Trusted authenticated scope.
	 * @param int                 $revision Expected revision, zero for creation.
	 * @param array<string,mixed> $preferences Declared preferences.
	 * @param array<int,int>      $morning Product IDs.
	 * @param array<int,int>      $night Product IDs.
	 * @param bool                $consent Explicit permission to save.
	 * @param bool                $erase Request deletion.
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function handle( array $scope, int $revision, array $preferences, array $morning, array $night, bool $consent, bool $erase = false ): int {
		if ( $revision < 0 || ( ! $erase && ! $consent ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$allowed = array(
			'fragrance' => array( 'free', 'neutral', 'scented' ),
			'texture'   => array( 'light', 'rich', 'gel' ),
		);
		foreach ( $preferences as $key => $value ) {
			if ( ! isset( $allowed[ $key ] ) || ! in_array( $value, $allowed[ $key ], true ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
		}
		foreach ( array( $morning, $night ) as $steps ) {
			if ( ! array_is_list( $steps ) || count( $steps ) > 12 ) {
				throw new OperationRejected( 'invalid_request' );
			}
			foreach ( $steps as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					throw new OperationRejected( 'invalid_request' );
				}
			}
		}
		$payload = $erase ? null : array(
			'preferences' => $preferences,
			'morning'     => $morning,
			'night'       => $night,
			'origin'      => 'customer_declared',
		);
		$result  = ( $this->write )( $scope, $revision, $payload );
		if ( null === $result ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $result;
	}
}
