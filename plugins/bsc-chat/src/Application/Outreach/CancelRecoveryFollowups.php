<?php
/**
 * Cancela la agenda de recuperación del chat cuando el registro compartido la detiene (SEG01, conectado en QA12).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use Closure;
use Throwable;

/**
 * Recibe las claves seudónimas de una persona (las de `bsc_recovery_followups_cancelled`) y cancela sus seguimientos de
 * recuperación y recompra (`cart`, `replenish`) que todavía no salieron.
 *
 * Reglas:
 * - Solo claves de 64 hexadecimales; nada más se acepta.
 * - Solo trabajos `scheduled`, `held` o `blocked`: lo enviado o en curso no se toca (lo decide la entrega bajo su reserva).
 * - La persona de cada trabajo la resuelve quien conecta, desde la identidad verificada del hilo. Sin persona, el trabajo sigue:
 *   la revisión previa al envío (`ReserveContact`) vuelve a comprobar la compra y la baja.
 * - Repetir la llamada no cambia nada: lo cancelado ya no está pendiente.
 */
final class CancelRecoveryFollowups {
	/** Finalidades de la agenda que son recuperación o recompra. */
	public const PURPOSES = array( 'cart', 'replenish' );
	/** Estados pendientes que se pueden cancelar. */
	private const PENDING = array( 'scheduled', 'held', 'blocked' );
	/** Páginas como máximo por estado y ámbito. */
	private const PAGES = 20;

	/**
	 * @param Closure $jobs fn(array $scope, string $status, ?string $cursor): array{items:list<array<string,mixed>>,next_cursor?:string}
	 * @param Closure $person fn(string $thread_id): ?string Clave seudónima de la persona del hilo, o null.
	 * @param Closure $cancel fn(array $scope, array $job): void Cancela un trabajo con versión comprobada.
	 */
	public function __construct( private readonly Closure $jobs, private readonly Closure $person, private readonly Closure $cancel ) {}

	/**
	 * @param list<array{account:int,team:int,channel:string}> $scopes Ámbitos de la agenda.
	 * @param mixed                                            $aliases Claves seudónimas recibidas.
	 * @return int Trabajos cancelados.
	 */
	public function handle( array $scopes, mixed $aliases ): int {
		$keys = array();
		foreach ( is_array( $aliases ) ? $aliases : array() as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
				$keys[ $key ] = true;
			}
		}
		if ( array() === $keys ) {
			return 0;
		}
		$count  = 0;
		$people = array();
		foreach ( $scopes as $scope ) {
			foreach ( self::PENDING as $status ) {
				$cursor = null;
				$page   = 0;
				do {
					$found = ( $this->jobs )( $scope, $status, $cursor );
					foreach ( is_array( $found['items'] ?? null ) ? $found['items'] : array() as $job ) {
						if ( ! in_array( $job['purpose'] ?? null, self::PURPOSES, true ) || ! is_string( $job['thread_id'] ?? null ) ) {
							continue;
						}
						$thread = $job['thread_id'];
						if ( ! array_key_exists( $thread, $people ) ) {
							try {
								$people[ $thread ] = ( $this->person )( $thread );
							} catch ( Throwable $error ) {
								$people[ $thread ] = null;
							}
						}
						if ( ! is_string( $people[ $thread ] ) || ! isset( $keys[ $people[ $thread ] ] ) ) {
							continue;
						}
						try {
							( $this->cancel )( $scope, $job );
							++$count;
						} catch ( Throwable $error ) {
							unset( $error ); // Otro proceso lo cambió: la revisión previa al envío decide.
						}
					}
					$cursor = isset( $found['next_cursor'] ) && is_string( $found['next_cursor'] ) ? $found['next_cursor'] : null;
				} while ( null !== $cursor && ++$page < self::PAGES );
			}
		}
		return $count;
	}
}
