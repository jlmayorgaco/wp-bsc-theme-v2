<?php
/**
 * Atribución de recomendaciones con evidencia permitida.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use Closure;

/** Registra únicamente un origen opaco verificado. */
final readonly class Referral {
	/**
	 * Exige autorización y evidencia verificada antes de atribuir el origen.
	 *
	 * @param Closure $authorize Verifica titular, equipo y finalidad.
	 * @param Closure $verify Resuelve evidencia permitida en un identificador opaco ligado a la conversación.
	 * @param Closure $save Persiste el evento de forma atómica e idempotente.
	 * @phpstan-param Closure(Actor,string,string):bool $authorize
	 * @phpstan-param Closure(string,string,int):?string $verify
	 * @phpstan-param Closure(int,string,string,string,array<string,mixed>):string $save
	 */
	public function __construct( private Closure $authorize, private Closure $verify, private Closure $save ) {}

	/**
	 * Registra atribución sin datos de contactos ni mensajes.
	 *
	 * @param Actor  $actor Operador autenticado.
	 * @param string $thread Conversación verificada.
	 * @param string $event Clave estable del evento.
	 * @param string $evidence Referencia de evidencia permitida.
	 * @throws OperationRejected Si falta autorización o evidencia.
	 */
	public function record( Actor $actor, string $thread, string $event, #[\SensitiveParameter] string $evidence ): string {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) || ! ( $this->authorize )( $actor, $thread, 'referral' ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,80}$/D', $event ) || '' === $evidence || strlen( $evidence ) > 256 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$origin = ( $this->verify )( $evidence, $thread, $actor->team_id );
		if ( ! is_string( $origin ) || ! preg_match( '/^[a-f0-9]{64}$/D', $origin ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		$token = ( $this->save )(
			$actor->team_id,
			$thread,
			'referral_' . $event,
			hash( 'sha256', 'referral:' . $origin ),
			array(
				'kind'   => 'referral',
				'origin' => $origin,
			)
		);
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $token;
	}
}
