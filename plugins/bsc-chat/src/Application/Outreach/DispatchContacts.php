<?php
/**
 * Despacho de los contactos que vencen: una sola acción promocional por persona y pasada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\FrequencyCap;
use BSC\Chat\Ports\Clock;
use Closure;
use Throwable;

/**
 * No agenda ni decide permisos: junta lo que vence de los planificadores existentes, pregunta a {@see ArbitrateSend} quién gana y
 * pide al ganador su última comprobación (`claim`), que es la del propio planificador con su reserva. Solo entonces usa el
 * transporte que se le inyecta y cierra la reserva con el resultado.
 *
 * Candidato: el de {@see ArbitrateSend} (`ref`, `source`, `class`, `person`, `due_at`, `rank?`, `campaign?`, `excluded?`) más
 * `claim`, un `Closure(): array{status:string,reason?:string,finish?:Closure(string):mixed}`. Solo `status` `send` autoriza a
 * enviar. La clave `person` de una clienta es la misma en todos sus orígenes y canales.
 *
 *  - Un candidato rechazado (`skip`, `blocked`, `cancelled`, `none`) deja competir al siguiente. Cualquier otra respuesta
 *    (conciliación, ya enviado, error) detiene a la persona: ante la duda no se prueba otro mensaje ni otro canal.
 *  - Un transporte que lanza o responde algo distinto de `sent` o `failed` es `ambiguous`: no se reenvía.
 *  - Repetir la pasada no duplica porque cada `claim` reserva en el libro de su planificador.
 */
final class DispatchContacts {
	/** Respuestas de `claim` que permiten probar con el siguiente candidato. */
	private const PASSABLE = array( 'skip', 'blocked', 'cancelled', 'none' );

	/**
	 * Inyecta las dependencias.
	 *
	 * @param ArbitrateSend $arbiter Prioridad, control, tope y horario.
	 * @param Clock         $clock Reloj UTC.
	 * @param Closure       $transport `fn( array $candidate, array $claim ): string` `sent`, `failed` o `ambiguous`.
	 * @param Closure|null  $history `fn( string $person, int $now ): array<int,int>` promociones ya enviadas o reservadas.
	 */
	public function __construct(
		private readonly ArbitrateSend $arbiter,
		private readonly Clock $clock,
		private readonly Closure $transport,
		private readonly ?Closure $history = null
	) {}

	/**
	 * Una pasada sobre los candidatos.
	 *
	 * @param list<array<string,mixed>> $candidates Candidatos de cualquier persona.
	 * @return array<string,array{outcome:string,reason:string}> Resultado por `ref`.
	 */
	public function run( array $candidates ): array {
		$now    = $this->clock->now()->getTimestamp();
		$out    = array();
		$people = array();
		foreach ( $candidates as $candidate ) {
			$ref = is_string( $candidate['ref'] ?? null ) ? $candidate['ref'] : '';
			if ( '' === $ref || isset( $out[ $ref ] ) || ! is_string( $candidate['person'] ?? null ) || '' === $candidate['person']
				|| ! is_int( $candidate['due_at'] ?? null ) || ! ( ( $candidate['claim'] ?? null ) instanceof Closure ) ) {
				if ( '' !== $ref && ! isset( $out[ $ref ] ) ) {
					$out[ $ref ] = self::result( 'error', 'invalid_candidate' );
				}
				continue;
			}
			if ( $candidate['due_at'] > $now ) {
				$out[ $ref ] = self::result( 'pending', 'not_due' );
				continue;
			}
			$out[ $ref ] = self::result( 'pending', 'queued' );
			// Todo lo vencido compite hoy, aunque se haya atrasado desde ayer.
			$candidate['due_at']                           = $now;
			$people[ $candidate['person'] ][ $ref ] = $candidate;
		}
		foreach ( $people as $person => $group ) {
			$this->person( (string) $person, $group, $now, $out );
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Resuelve los candidatos de una persona.
	 *
	 * @param string                                            $person Clave de persona.
	 * @param array<string,array<string,mixed>>                 $group Candidatos por `ref`.
	 * @param int                                               $now Instante UTC.
	 * @param array<string,array{outcome:string,reason:string}> $out Resultados.
	 */
	private function person( string $person, array $group, int $now, array &$out ): void {
		try {
			$history = null === $this->history ? array() : ( $this->history )( $person, $now );
		} catch ( Throwable ) {
			$history = null;
		}
		if ( ! is_array( $history ) ) {
			foreach ( array_keys( $group ) as $ref ) {
				$out[ $ref ] = self::result( 'error', 'history_unavailable' );
			}
			return;
		}
		// Servicio (pagos, envíos): sale sin competir ni consumir el cupo.
		foreach ( $group as $ref => $candidate ) {
			if ( FrequencyCap::SERVICE === ( $candidate['class'] ?? null ) ) {
				$out[ $ref ] = $this->deliver( $candidate )['result'];
				unset( $group[ $ref ] );
			}
		}
		while ( array() !== $group ) {
			$plan   = $this->arbiter->plan( array_values( $group ), array( $person => $history ), $now );
			$winner = null;
			foreach ( $group as $ref => $candidate ) {
				if ( ArbitrateSend::SEND === ( $plan[ $ref ]['outcome'] ?? null ) ) {
					$winner = $ref;
					break;
				}
			}
			if ( null === $winner ) {
				foreach ( $group as $ref => $candidate ) {
					if ( ! isset( $candidate['excluded'] ) || 'refused' !== $candidate['excluded'] ) {
						$out[ $ref ] = self::result( (string) ( $plan[ $ref ]['outcome'] ?? 'error' ), (string) ( $plan[ $ref ]['reason'] ?? 'invalid_candidate' ) );
					}
				}
				return;
			}
			$done           = $this->deliver( $group[ $winner ] );
			$out[ $winner ] = $done['result'];
			if ( $done['next'] ) {
				$group[ $winner ]['excluded'] = 'refused';
				continue;
			}
			foreach ( $group as $ref => $candidate ) {
				if ( $ref !== $winner && 'refused' !== ( $candidate['excluded'] ?? null ) ) {
					$out[ $ref ] = self::result( 'skip', 'one_action_per_person' );
				}
			}
			return;
		}
	}

	/**
	 * Última comprobación, transporte y cierre de la reserva.
	 *
	 * @param array<string,mixed> $candidate Candidato.
	 * @return array{result:array{outcome:string,reason:string},next:bool} `next` si puede competir otro.
	 */
	private function deliver( array $candidate ): array {
		try {
			$claim = $candidate['claim']();
		} catch ( Throwable ) {
			return array(
				'result' => self::result( 'error', 'claim_failed' ),
				'next'   => false,
			);
		}
		$status = is_array( $claim ) && is_string( $claim['status'] ?? null ) ? $claim['status'] : 'error';
		if ( 'send' !== $status ) {
			$reason = is_array( $claim ) && is_string( $claim['reason'] ?? null ) ? $claim['reason'] : 'unavailable';
			return array(
				'result' => self::result( $status, $reason ),
				'next'   => in_array( $status, self::PASSABLE, true ),
			);
		}
		try {
			$outcome = ( $this->transport )( $candidate, $claim );
		} catch ( Throwable ) {
			$outcome = 'ambiguous';
		}
		$outcome = in_array( $outcome, array( 'sent', 'failed' ), true ) ? $outcome : 'ambiguous';
		if ( ( $claim['finish'] ?? null ) instanceof Closure ) {
			try {
				$claim['finish']( $outcome );
			} catch ( Throwable ) {
				$outcome = 'ambiguous'; // No se pudo cerrar la reserva: queda para conciliar.
			}
		}
		return array(
			'result' => self::result( $outcome, 'allowed' ),
			'next'   => false,
		);
	}

	/**
	 * Forma del resultado.
	 *
	 * @param string $outcome Resultado.
	 * @param string $reason Motivo.
	 * @return array{outcome:string,reason:string}
	 */
	private static function result( string $outcome, string $reason ): array {
		return array(
			'outcome' => $outcome,
			'reason'  => $reason,
		);
	}
}
