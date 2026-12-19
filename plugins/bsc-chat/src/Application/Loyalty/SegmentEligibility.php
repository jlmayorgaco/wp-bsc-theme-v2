<?php
/**
 * Elegibilidad de beneficios de fidelización.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use Closure;

/** Evalúa reglas aprobadas sobre hechos del titular verificado. */
final readonly class SegmentEligibility {
	/**
	 * Evalúa únicamente las reglas vigentes para el perfil autorizado.
	 *
	 * @param Closure $authorize Verifica titular, equipo y finalidad.
	 * @param Closure $facts Lee hechos verificados y reglas vigentes del servidor.
	 * @param Closure $clock Reloj Unix.
	 * @phpstan-param Closure(Actor,string,string):bool $authorize
	 * @phpstan-param Closure(string,int):array<string,mixed> $facts
	 * @phpstan-param Closure():int $clock
	 */
	public function __construct( private Closure $authorize, private Closure $facts, private Closure $clock ) {}

	/**
	 * Devuelve el código de beneficio aprobado o ninguno.
	 *
	 * @param Actor  $actor Operador autenticado.
	 * @param string $thread Conversación verificada.
	 * @throws OperationRejected Si falta autorización.
	 */
	public function benefit( Actor $actor, string $thread ): ?string {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) || ! ( $this->authorize )( $actor, $thread, 'loyalty' ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$facts = ( $this->facts )( $thread, $actor->team_id );
		if ( true !== ( $facts['approved'] ?? false ) || ! is_int( $facts['expires'] ?? null ) || $facts['expires'] <= ( $this->clock )()
			|| ! is_int( $facts['points'] ?? null ) || ! is_int( $facts['threshold'] ?? null )
			|| $facts['threshold'] < 0 || $facts['points'] < $facts['threshold']
			|| ! is_string( $facts['benefit'] ?? null ) || ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $facts['benefit'] ) ) {
			return null;
		}
		return $facts['benefit'];
	}
}
