<?php
/**
 * Project retained interaction facts into deterministic episodes.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\ResponseClock;
use BSC\Chat\Ports\InteractionProjectionStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Reconstruye episodios y relaciones entre comentarios sin conservar los textos. */
final class ProjectInteraction {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param EpisodePolicy $policy Política aplicable.
	 * @param ResponseClock $clock Reloj UTC.
	 */
	public function __construct(
		private readonly EpisodePolicy $policy,
		private readonly ResponseClock $clock
	) {}

	/**
	 * Construye episodios a partir de hechos verificados.
	 *
	 * @param array<int,array<string,mixed>> $events Normalized interaction facts.
	 * @return array<int,array<string,mixed>> Episode facts and timing metrics.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function project( array $events ): array {
		$result         = array();
		$by_purpose     = array();
		$event_purposes = array();
		$scope          = null;
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! isset( $event['thread_id'], $event['channel'], $event['purpose'], $event['event_key'] )
				|| ! is_string( $event['purpose'] ) || ! is_string( $event['event_key'] ) ) {
				throw new InvalidArgumentException( 'Invalid interaction scope.' );
			}
			if ( isset( $event_purposes[ $event['event_key'] ] ) && $event_purposes[ $event['event_key'] ] !== $event['purpose'] ) {
				throw new InvalidArgumentException( 'Conflicting interaction key.' );
			}
			$event_purposes[ $event['event_key'] ] = $event['purpose'];
			$current                               = array( $event['thread_id'], $event['channel'] );
			if ( null !== $scope && $scope !== $current ) {
				throw new InvalidArgumentException( 'Mixed interaction scope.' );
			}
			$scope                             = $current;
			$by_purpose[ $event['purpose'] ][] = $event;
		}
		$groups = array();
		foreach ( $by_purpose as $facts ) {
			array_push( $groups, ...$this->policy->split( $facts ) );
		}
		usort( $groups, static fn( array $a, array $b ): int => $a[0]['occurred_at'] <=> $b[0]['occurred_at'] );
		$previous = null;
		foreach ( $groups as $group ) {
			// El índice de episodios admite un solo inicio para cada instante del hilo.
			if ( $previous === $group[0]['occurred_at'] ) {
				throw new InvalidArgumentException( 'Ambiguous episode start.' );
			}
			$previous = $group[0]['occurred_at'];
			$first    = $group[0];
			$hex      = hash( 'sha256', 'bsc-bi-episode-v1:' . $first['thread_id'] . ':' . $first['event_key'] );
			$id       = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-5' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
			$fact     = array(
				'id'               => $id,
				'thread_id'        => $first['thread_id'],
				'channel'          => $first['channel'],
				'purpose'          => $first['purpose'],
				'started_at'       => $first['occurred_at'],
				'first_useful_at'  => null,
				'first_bot_at'     => null,
				'first_handoff_at' => null,
				'first_agent_at'   => null,
				'resolved_at'      => null,
				'outcome'          => 'open',
				'expires_at'       => ( new DateTimeImmutable( $first['occurred_at'], new DateTimeZone( 'UTC' ) ) )->modify( '+90 days' )->format( 'Y-m-d H:i:s.u' ),
			);
			foreach ( $group as $event ) {
				if ( 'reply.useful' === $event['kind'] ) {
					$fact['first_useful_at'] ??= $event['occurred_at'];
					if ( 'bot' === $event['actor'] ) {
						$fact['first_bot_at'] ??= $event['occurred_at'];
					} else {
						$fact['first_agent_at'] ??= $event['occurred_at'];
					}
				} elseif ( 'handoff.requested' === $event['kind'] ) {
					if ( null === $fact['first_handoff_at'] ) {
						$fact['first_handoff_at'] = $event['occurred_at'];
						// La espera humana empieza aquí: una respuesta anterior de asesora no la cierra ni la vuelve negativa.
						$fact['first_agent_at'] = null;
					}
				} elseif ( 'thread.resolved' === $event['kind'] ) {
					$fact['resolved_at'] = $event['occurred_at'];
					$fact['outcome']     = 'resolved';
				}
			}
			$result[] = array(
				'episode' => $fact,
				'metrics' => $this->clock->measure( $group ),
			);
		}
		usort( $result, static fn( $a, $b ) => array( $a['episode']['started_at'], $a['episode']['id'] ) <=> array( $b['episode']['started_at'], $b['episode']['id'] ) );
		return $result;
	}

	/**
	 * Reproduce el historial retenido del hilo.
	 *
	 * @param string                     $thread_id Internal thread UUID.
	 * @param callable                   $load Complete retained-history reader.
	 * @param InteractionProjectionStore $store Projection writer.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function rebuild( string $thread_id, callable $load, InteractionProjectionStore $store ): void {
		$store->replace(
			$thread_id,
			function () use ( $thread_id, $load ): array {
				$events = $load( $thread_id );
				if ( ! is_array( $events ) ) {
					throw new InvalidArgumentException( 'Invalid interaction history.' );
				}
				$result = $this->project( $events );
				foreach ( $events as $event ) {
					if ( $event['thread_id'] !== $thread_id ) {
						throw new InvalidArgumentException( 'Invalid interaction scope.' );
					}
				}
				return array_column( $result, 'episode' );
			}
		);
	}

	/**
	 * Relaciona respuestas y ediciones con su comentario original.
	 *
	 * @param array<int,array<string,mixed>> $events Structured comment lifecycle facts.
	 * @return array<int,array<string,mixed>> Internal pseudonymous root summaries.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function comments( array $events ): array {
		$fields = array( 'event_key', 'account_key', 'media_key', 'object_key', 'parent_key', 'kind', 'actor', 'occurred_at', 'received_at', 'topic', 'label_source' );
		$unique = array();
		foreach ( $events as $event ) {
			if ( array_diff( array_keys( $event ), $fields ) || array_diff( $fields, array_keys( $event ) ) ) {
				throw new InvalidArgumentException( 'Invalid comment fields.' );
			}
			foreach ( array( 'event_key', 'account_key', 'media_key', 'object_key', 'parent_key' ) as $field ) {
				if ( 'parent_key' === $field && null === $event[ $field ] ) {
					continue;
				}
				if ( ! is_string( $event[ $field ] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $event[ $field ] ) ) {
					throw new InvalidArgumentException( 'Invalid comment key.' );
				}
			}
			if ( ! in_array( $event['kind'], array( 'comment.created', 'comment.replied', 'comment.edited', 'comment.deleted', 'private.message' ), true )
				|| ! in_array( $event['actor'], array( 'customer', 'agent', 'bot', 'system' ), true )
				|| ! in_array( $event['topic'], array( null, 'price', 'stock', 'shipping', 'payment', 'product', 'other' ), true )
				|| ! in_array( $event['label_source'], array( null, 'rules', 'human', 'model' ), true )
				|| ( null === $event['topic'] ) !== ( null === $event['label_source'] )
				|| ( 'comment.created' === $event['kind'] && null !== $event['parent_key'] )
				|| ( in_array( $event['kind'], array( 'comment.replied', 'private.message' ), true ) && null === $event['parent_key'] ) ) {
				throw new InvalidArgumentException( 'Invalid comment fact.' );
			}
			EpisodePolicy::micros( $event['occurred_at'] );
			EpisodePolicy::micros( $event['received_at'] );
			$key = $event['event_key'];
			if ( isset( $unique[ $key ] ) ) {
				$old                  = $unique[ $key ];
				$received             = $event['received_at'];
				$event['received_at'] = $old['received_at'];
				ksort( $old );
				ksort( $event );
				if ( $old !== $event ) {
					throw new InvalidArgumentException( 'Conflicting comment key.' );
				}
				$unique[ $key ]['received_at'] = min( $received, $old['received_at'] );
			} else {
				$unique[ $key ] = $event;
			}
		}
		$ordered  = array_values( $unique );
		$priority = array_flip( array( 'comment.created', 'comment.replied', 'private.message', 'comment.edited', 'comment.deleted' ) );
		usort( $ordered, static fn( $a, $b ) => array( $a['occurred_at'], $priority[ $a['kind'] ], $a['event_key'] ) <=> array( $b['occurred_at'], $priority[ $b['kind'] ], $b['event_key'] ) );
		$objects = array();
		$roots   = array();
		foreach ( $ordered as $event ) {
			$scope = $event['account_key'] . ':' . $event['media_key'] . ':';
			$key   = $scope . $event['object_key'];
			if ( 'comment.created' === $event['kind'] ) {
				if ( 'customer' !== $event['actor'] ) {
					continue;
				}
				if ( ! isset( $objects[ $key ] ) ) {
					$objects[ $key ] = $key;
					$roots[ $key ]   = array(
						'account_key'      => $event['account_key'],
						'media_key'        => $event['media_key'],
						'object_key'       => $event['object_key'],
						'topic'            => $event['topic'],
						'label_source'     => $event['label_source'],
						'deleted'          => false,
						'team_replies'     => 0,
						'public_replies'   => 0,
						'private_messages' => 0,
					);
				}
			} elseif ( in_array( $event['kind'], array( 'comment.replied', 'private.message' ), true ) ) {
				if ( ! in_array( $event['actor'], array( 'customer', 'agent' ), true ) ) {
					continue;
				}
				$parent = $scope . $event['parent_key'];
				if ( isset( $objects[ $parent ] ) && ! isset( $objects[ $key ] ) ) {
					$root            = $objects[ $parent ];
					$objects[ $key ] = $root;
					$field           = 'private.message' === $event['kind'] ? 'private_messages' : ( 'agent' === $event['actor'] ? 'team_replies' : 'public_replies' );
					++$roots[ $root ][ $field ];
				}
			} elseif ( isset( $roots[ $key ] ) ) {
				if ( 'comment.deleted' === $event['kind'] ) {
					$roots[ $key ]['deleted'] = true;
				} elseif ( ! $roots[ $key ]['deleted'] ) {
					$roots[ $key ]['topic']        = $event['topic'];
					$roots[ $key ]['label_source'] = $event['label_source'];
				}
			}
		}
		ksort( $roots );
		return array_values( $roots );
	}
}
