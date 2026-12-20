<?php
/**
 * Árbitro único antes de cada envío promocional.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\FrequencyCap;
use InvalidArgumentException;

/**
 * Decide, para un candidato y sus rivales del mismo día, si sale, espera o se descarta. No envía, no reserva y no escribe:
 * solo responde. Quien envía debe pasar después por `ContactPolicy` y `ReserveContact`, que siguen siendo la última palabra
 * sobre permiso, baja, incidencia y horario del canal.
 *
 * Orden: forma válida → servicio (pasa sin contar) → exclusión → prioridad entre rivales → grupo de control → tope → silencio.
 * El control se decide tras la prioridad para que el grupo de control sea exactamente quien habría recibido el mensaje ganador.
 * Ante cualquier dato mal formado la respuesta es `error` y no sale nada.
 *
 * Candidato: `ref`, `source` (cart, repurchase, replenish, inactive, campaign), `class` (marketing|service), `person`,
 * `due_at` (UTC), `rank` (0 a 9, opcional), `campaign` (obligatorio si `source` es campaign) y `excluded` (motivo o nulo).
 */
final class ArbitrateSend {
	/** Puede salir ahora. */
	public const SEND = 'send';
	/** Mensaje de servicio: pasa sin contar ni bloquearse. */
	public const SERVICE = 'service';
	/** Debe esperar al instante `retry_at`. */
	public const DEFER = 'defer';
	/** Se descarta en este ciclo. */
	public const SKIP = 'skip';
	/** La persona está en el grupo de control: no recibe nada. */
	public const CONTROL = 'control';
	/** Dato mal formado: no sale. */
	public const ERROR = 'error';

	/**
	 * Inyecta las reglas.
	 *
	 * @param FrequencyCap $cap Tope y horario.
	 * @param ControlGroup $control Reparto del control.
	 */
	public function __construct( private readonly FrequencyCap $cap, private readonly ControlGroup $control ) {}

	/**
	 * Decide un candidato.
	 *
	 * @param array<string,mixed>       $mine Candidato.
	 * @param list<array<string,mixed>> $rivals Otros candidatos de la misma persona (los de otro día se ignoran).
	 * @param array<int,mixed>          $history Instantes UTC de promociones ya enviadas o reservadas a la persona.
	 * @param int                       $now Instante UTC.
	 * @return array{outcome:string,reason:string,retry_at:?int,winner:?string} Decisión.
	 */
	public function decide( array $mine, array $rivals, array $history, int $now ): array {
		try {
			$me = $this->normalize( $mine );
			if ( FrequencyCap::SERVICE === $me['class'] ) {
				return $this->result( self::SERVICE, 'service_unrestricted', null, $me['ref'] );
			}
			if ( null !== $me['excluded'] ) {
				return $this->result( self::SKIP, 'excluded:' . $me['excluded'], null, null );
			}
			$day    = $this->cap->day( $me['due_at'] );
			$winner = $me;
			foreach ( $rivals as $rival ) {
				$other = $this->normalize( $rival );
				if ( $other['person'] !== $me['person'] ) {
					return $this->result( self::ERROR, 'rival_other_person', null, null );
				}
				if ( $other['ref'] === $me['ref'] || FrequencyCap::MARKETING !== $other['class']
					|| null !== $other['excluded'] || $this->cap->day( $other['due_at'] ) !== $day ) {
					continue;
				}
				if ( $this->beats( $other, $winner ) ) {
					$winner = $other;
				}
			}
			if ( $winner['ref'] !== $me['ref'] ) {
				return $this->result( self::SKIP, 'outranked', null, $winner['ref'] );
			}
			if ( 'campaign' === $me['source'] && $this->control->holds_out( (string) $me['campaign'], $me['person'] ) ) {
				return $this->result( self::CONTROL, 'control_group', null, $me['ref'] );
			}
			if ( ! $this->cap->allows( $history, $now ) ) {
				return $this->result( self::SKIP, 'weekly_limit', null, null );
			}
			if ( $this->cap->quiet( $now ) ) {
				return $this->result( self::DEFER, 'quiet_hours', $this->cap->next_open( $now ), null );
			}
			return $this->result( self::SEND, 'allowed', null, $me['ref'] );
		} catch ( InvalidArgumentException $e ) {
			return $this->result( self::ERROR, $e->getMessage(), null, null );
		}
	}

	/**
	 * Decide un lote. Agrupa por persona y cada candidato compite con los suyos.
	 *
	 * @param list<array<string,mixed>>      $candidates Candidatos de cualquier persona.
	 * @param array<string,array<int,mixed>> $history Historia de envíos por persona.
	 * @param int                            $now Instante UTC.
	 * @return array<string,array{outcome:string,reason:string,retry_at:?int,winner:?string}> Decisión por `ref`.
	 */
	public function plan( array $candidates, array $history, int $now ): array {
		$by_person = array();
		foreach ( $candidates as $candidate ) {
			$by_person[ is_string( $candidate['person'] ?? null ) ? $candidate['person'] : '' ][] = $candidate;
		}
		$out = array();
		foreach ( $by_person as $person => $group ) {
			foreach ( $group as $candidate ) {
				$ref = is_string( $candidate['ref'] ?? null ) ? $candidate['ref'] : '';
				if ( '' === $ref || isset( $out[ $ref ] ) ) {
					$out[ '' === $ref ? 'invalid:' . count( $out ) : $ref ] = $this->result( self::ERROR, 'invalid_candidate', null, null );
					continue;
				}
				$out[ $ref ] = $this->decide( $candidate, array_values( array_filter( $group, static fn( $c ): bool => $c !== $candidate ) ), $history[ $person ] ?? array(), $now );
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Gana quien tiene más prioridad; luego quien vence antes; luego la referencia menor (determinista).
	 *
	 * @param array<string,mixed> $a Candidato A.
	 * @param array<string,mixed> $b Candidato B.
	 */
	private function beats( array $a, array $b ): bool {
		return array( -$a['priority'], $a['due_at'], $a['ref'] ) < array( -$b['priority'], $b['due_at'], $b['ref'] );
	}

	/**
	 * Valida la forma de un candidato.
	 *
	 * @param array<string,mixed> $c Candidato.
	 * @return array{ref:string,source:string,class:string,person:string,due_at:int,priority:int,campaign:?string,excluded:?string}
	 * @throws InvalidArgumentException Si algún campo falta o es inválido.
	 */
	private function normalize( array $c ): array {
		$class  = $c['class'] ?? null;
		$source = $c['source'] ?? null;
		$prio   = is_string( $source ) ? FrequencyCap::priority( $source, is_int( $c['rank'] ?? 0 ) ? ( $c['rank'] ?? 0 ) : -1 ) : null;
		if ( ! is_string( $c['ref'] ?? null ) || '' === $c['ref'] || ! is_string( $c['person'] ?? null ) || '' === $c['person']
			|| ! in_array( $class, array( FrequencyCap::MARKETING, FrequencyCap::SERVICE ), true )
			|| ! is_int( $c['due_at'] ?? null ) || $c['due_at'] < 1 || null === $prio
			|| ( isset( $c['excluded'] ) && ( ! is_string( $c['excluded'] ) || '' === $c['excluded'] ) ) ) {
			throw new InvalidArgumentException( 'invalid_candidate' );
		}
		$campaign = $c['campaign'] ?? null;
		if ( 'campaign' === $source && ( ! is_string( $campaign ) || '' === $campaign ) ) {
			throw new InvalidArgumentException( 'invalid_candidate' );
		}
		return array(
			'ref'      => $c['ref'],
			'source'   => (string) $source,
			'class'    => (string) $class,
			'person'   => $c['person'],
			'due_at'   => $c['due_at'],
			'priority' => $prio,
			'campaign' => is_string( $campaign ) ? $campaign : null,
			'excluded' => $c['excluded'] ?? null,
		);
	}

	/**
	 * Arma la respuesta.
	 *
	 * @param string      $outcome Resultado.
	 * @param string      $reason Motivo.
	 * @param int|null    $retry_at Instante de reintento.
	 * @param string|null $winner Referencia ganadora.
	 * @return array{outcome:string,reason:string,retry_at:?int,winner:?string}
	 */
	private function result( string $outcome, string $reason, ?int $retry_at, ?string $winner ): array {
		return array(
			'outcome'  => $outcome,
			'reason'   => $reason,
			'retry_at' => $retry_at,
			'winner'   => $winner,
		);
	}
}
