<?php
/**
 * Retiro de vínculos personales de la analítica y purga de lo vencido (OPS05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Ports\AnalyticsErasure;
use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;

/**
 * Dos operaciones, ninguna borra una venta:
 *
 * - `unlink()`: tras un retiro o un borrado de privacidad, corta lo que une los hechos de unos hilos con la persona (clave de
 *   persona, hilo, sesión, comprobante de permiso y claves de objeto). Los cobros (`movements`), el crédito de cada pedido
 *   (`order_credit`), el gasto y los conteos agregados no cambian, así que la venta sigue conciliada y los reportes dan lo mismo.
 * - `purge()`: la purga por vencimiento de 90 días del almacén. Nunca toca cobros ni gasto.
 */
final class EraseSubject {
	/** Hilos por solicitud. Un titular real tiene muy pocos; el tope evita una consulta sin límite. */
	public const MAX_THREADS = 500;

	/**
	 * Recibe los puertos.
	 *
	 * @param AnalyticsErasure $erasure Corte de vínculos.
	 * @param AnalyticsStore   $store Almacén, solo para la purga.
	 */
	public function __construct( private readonly AnalyticsErasure $erasure, private readonly AnalyticsStore $store ) {}

	/**
	 * Corta los vínculos de unos hilos.
	 *
	 * @param array $thread_ids UUID de los hilos de la persona.
	 * @phpstan-param list<string> $thread_ids
	 * @return array{episodes:int,signals:int,touches:int}
	 * @throws InvalidArgumentException Si no son UUID o son demasiados.
	 */
	public function unlink( array $thread_ids ): array {
		$ids = array_values( array_unique( $thread_ids ) );
		if ( count( $ids ) > self::MAX_THREADS ) {
			throw new InvalidArgumentException( 'too_many_threads' );
		}
		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $id ) ) {
				throw new InvalidArgumentException( 'invalid_thread' );
			}
		}
		if ( array() === $ids ) {
			return array(
				'episodes' => 0,
				'signals'  => 0,
				'touches'  => 0,
			);
		}
		return $this->erasure->unlink_threads( $ids );
	}

	/**
	 * Purga lo vencido a las 90 días de su registro.
	 *
	 * @param string $now UTC `Y-m-d H:i:s.u`.
	 */
	public function purge( string $now ): void {
		$this->store->purge( $now );
	}
}
