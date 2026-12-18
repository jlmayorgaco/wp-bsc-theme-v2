<?php
/**
 * Deterministic episode boundaries for retained interaction facts.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Ordena hechos seudónimos y agrupa los turnos por inactividad. */
final class EpisodePolicy {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param int $inactivity_seconds Intervalo de inactividad en segundos.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function __construct( private readonly int $inactivity_seconds = 86400 ) {
		if ( $inactivity_seconds < 1 || $inactivity_seconds > 7776000 ) {
			throw new InvalidArgumentException( 'Invalid inactivity interval.' );
		}
	}

	/**
	 * Convierte una fecha UTC en microsegundos.
	 *
	 * @param string $time Fecha en UTC.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public static function micros( string $time ): int {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $time, new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d H:i:s.u' ) !== $time || (int) $date->format( 'Y' ) < 1000 ) {
			throw new InvalidArgumentException( 'Invalid UTC timestamp.' );
		}
		return (int) $date->format( 'U' ) * 1000000 + (int) $date->format( 'u' );
	}

	/**
	 * Ordena los hechos y separa episodios por inactividad.
	 *
	 * @param array<int,array<string,mixed>> $events Normalized facts.
	 * @return array<int,array<int,array<string,mixed>>> Episodes in event order.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function split( array $events ): array {
		$unique = array();
		$scope  = null;
		$fields = array( 'event_key', 'thread_id', 'channel', 'purpose', 'occurred_at', 'received_at', 'kind', 'actor', 'quality', 'ref' );
		$kinds  = array( 'message.in', 'reply.useful', 'handoff.requested', 'handoff.answered', 'thread.resolved' );
		foreach ( $events as $event ) {
			if ( array_diff( array_keys( $event ), $fields ) || array_diff( $fields, array_keys( $event ) )
				|| ! is_string( $event['event_key'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $event['event_key'] )
				|| ! is_string( $event['thread_id'] ) || ! preg_match( '/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $event['thread_id'] )
				|| ! in_array( $event['channel'], array( 'web', 'whatsapp', 'instagram', 'facebook' ), true )
				|| ! in_array( $event['purpose'], array( 'purchase', 'support', 'other' ), true )
				|| ! in_array( $event['kind'], $kinds, true )
				|| ! in_array( $event['actor'], array( 'customer', 'bot', 'agent', 'system' ), true )
				|| ! in_array( $event['quality'], array( 'useful', 'ack', 'empty', 'note', 'failed' ), true )
				|| ( null !== $event['ref'] && ( ! is_string( $event['ref'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $event['ref'] ) ) )
				|| ( str_starts_with( $event['kind'], 'handoff.' ) && null === $event['ref'] ) ) {
				throw new InvalidArgumentException( 'Invalid interaction fact.' );
			}
			self::micros( $event['occurred_at'] );
			self::micros( $event['received_at'] );
			$current = array( $event['thread_id'], $event['channel'], $event['purpose'] );
			if ( null !== $scope && $scope !== $current ) {
				throw new InvalidArgumentException( 'Mixed interaction scope.' );
			}
			$scope = $current;
			$key   = $event['event_key'];
			if ( isset( $unique[ $key ] ) ) {
				$old                  = $unique[ $key ];
				$received             = $event['received_at'];
				$event['received_at'] = $old['received_at'];
				ksort( $event );
				ksort( $old );
				if ( $event !== $old ) {
					throw new InvalidArgumentException( 'Conflicting interaction key.' );
				}
				$unique[ $key ]['received_at'] = min( $received, $old['received_at'] );
			} else {
				$unique[ $key ] = $event;
			}
		}
		$priority = array_flip( $kinds );
		$ordered  = array_values( $unique );
		usort( $ordered, static fn( $a, $b ) => array( $a['occurred_at'], $priority[ $a['kind'] ], $a['event_key'] ) <=> array( $b['occurred_at'], $priority[ $b['kind'] ], $b['event_key'] ) );
		$episodes = array();
		$last     = null;
		$closed   = false;
		foreach ( $ordered as $event ) {
			if ( 'useful' !== $event['quality'] ) {
				continue;
			}
			$kind = $event['kind'];
			if ( ( 'message.in' === $kind && 'customer' !== $event['actor'] )
				|| ( 'reply.useful' === $kind && ! in_array( $event['actor'], array( 'bot', 'agent' ), true ) )
				|| ( 'handoff.answered' === $kind && 'agent' !== $event['actor'] ) ) {
				continue;
			}
			$at = self::micros( $event['occurred_at'] );
			if ( 'message.in' === $kind && ( null === $last || $closed || $at - $last >= $this->inactivity_seconds * 1000000 ) ) {
				$episodes[] = array();
				$closed     = false;
				$last       = null;
			}
			if ( ( null === $last && 'message.in' !== $kind ) || $closed ) {
				continue;
			}
			if ( $episodes && null !== $last && $at - $last >= $this->inactivity_seconds * 1000000 ) {
				continue;
			}
			$episodes[ array_key_last( $episodes ) ][] = $event;
			$last                                      = $at;
			$closed                                    = 'thread.resolved' === $kind;
		}
		return $episodes;
	}
}
