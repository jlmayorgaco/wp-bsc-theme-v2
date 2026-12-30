<?php
/**
 * Memoria del tope de gasto de un hilo (VENTA04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use Closure;
use Throwable;

/**
 * Guarda solo el número del tope (centavos COP), calculado por el servidor con `WithinBudget`, con caducidad de dos horas.
 *
 * Nunca pasa por el modelo ni guarda texto de la clienta. Un tope nuevo reemplaza al anterior; borrarlo lo quita. Si la lectura o la
 * escritura fallan, no hay memoria (se pregunta de nuevo): nunca se inventa un tope.
 */
final class BudgetMemory {
	/** Vida de un tope guardado, en segundos. */
	public const TTL = 7200;

	/**
	 * Recibe el almacén (una opción transitoria del módulo) y el reloj.
	 *
	 * @param Closure $read Lee `array{cents:int,at:int}|null` de un hilo.
	 * @param Closure $write Escribe `array{cents:int,at:int}` o borra con `null` el de un hilo.
	 * @param Closure $now Segundos Unix actuales.
	 * @phpstan-param Closure(string):mixed $read
	 * @phpstan-param Closure(string,?array{cents:int,at:int}):void $write
	 * @phpstan-param Closure():int $now
	 */
	public function __construct( private Closure $read, private Closure $write, private Closure $now ) {}

	/**
	 * Tope vigente del hilo en centavos, o nulo si no hay o caducó (y entonces se borra).
	 *
	 * @param string $thread Hilo.
	 */
	public function get( string $thread ): ?int {
		if ( '' === $thread ) {
			return null;
		}
		try {
			$row = ( $this->read )( $thread );
			if ( ! is_array( $row ) || ! is_int( $row['cents'] ?? null ) || ! is_int( $row['at'] ?? null ) ) {
				return null;
			}
			$age = ( $this->now )() - $row['at'];
			if ( $age < 0 || $age >= self::TTL || $row['cents'] < 1 || $row['cents'] > WithinBudget::MAX_PESOS * 100 ) {
				( $this->write )( $thread, null );
				return null;
			}
			return $row['cents'];
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * Guarda el tope del hilo, en lugar del anterior.
	 *
	 * @param string $thread Hilo.
	 * @param int    $cents Tope inclusivo en centavos COP.
	 */
	public function set( string $thread, int $cents ): void {
		if ( '' === $thread || $cents < 1 || $cents > WithinBudget::MAX_PESOS * 100 ) {
			return;
		}
		try {
			( $this->write )(
				$thread,
				array(
					'cents' => $cents,
					'at'    => ( $this->now )(),
				)
			);
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Olvida el tope del hilo.
	 *
	 * @param string $thread Hilo.
	 */
	public function clear( string $thread ): void {
		if ( '' === $thread ) {
			return;
		}
		try {
			( $this->write )( $thread, null );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}
}
