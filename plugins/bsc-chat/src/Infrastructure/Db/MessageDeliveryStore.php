<?php
/**
 * Reserva y registro de entregas en InnoDB.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\MessageDeliveryStore as StorePort;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Serializa reserva, cortesía y resultado con las escrituras del hilo. */
final class MessageDeliveryStore implements StorePort {
	/**
	 * Eventos entrantes procesados que habilitan una única cortesía por generación.
	 */
	private const COURTESY_EVENTS = array(
		'message.text',
		'message.unsupported',
		'message.audio',
		'message.image',
		'message.video',
		'message.location',
		'message.document',
	);

	/**
	 * Reconstruye los hechos vigentes del canal.
	 *
	 * @var Closure(Identity,\BSC\Chat\Domain\Inbox\Conversation,Message,string):array{paused:bool,purpose:string,grant:array<string,mixed>,events:list<array<string,mixed>>,template?:?string}
	 */
	private Closure $facts;
	/**
	 * Prefijo de las tablas del sitio.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param ChatStore  $chat Historial.
	 * @param Encryption $crypto Cifrado y huellas.
	 * @param AuditStore $audit Cambios visibles.
	 * @param callable   $facts Lee pausa, permiso y hechos bajo bloqueo en la transacción actual.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly ChatStore $chat,
		private readonly Encryption $crypto,
		private readonly AuditStore $audit,
		callable $facts
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,46}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
		$this->facts  = Closure::fromCallable( $facts );
	}

	/**
	 * Calcula la huella de correlación del proveedor.
	 *
	 * @param string $channel Canal.
	 * @param string $account Cuenta.
	 * @param string $remote_id Identificador validado del proveedor.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function provider_key( string $channel, string $account, string $remote_id ): string {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true )
			|| '' === $account || strlen( $account ) > 200
			|| ! preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,300}$#D', $remote_id ) ) {
			throw new InvalidArgumentException( 'invalid_provider_id' );
		}
		return bin2hex( $this->crypto->fingerprint( strlen( $channel ) . ':' . $channel . strlen( $account ) . ':' . $account . $remote_id, 'provider_message' ) );
	}

	/**
	 * Reserva el mensaje para una sola entrega.
	 *
	 * @param string   $job_id Trabajo reservado.
	 * @param callable $authorize Verificación del caso de uso.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext {
		$this->validate_id( $job_id );
		return $this->work->run(
			function () use ( $job_id, $authorize ): ?MessageDeliveryContext {
				$j    = $this->prefix . 'jobs';
				$t    = $this->prefix . 'threads';
				$m    = $this->prefix . 'messages';
				$i    = $this->prefix . 'identities';
				$conn = $this->work->connection_id();
				$job  = $this->one(
					$this->db->prepare(
						"SELECT * FROM {$j} WHERE id=%s AND kind='message.send' AND state='leased' AND lease_until>UTC_TIMESTAMP(6) FOR UPDATE",
						$job_id
					)
				);
				if ( null === $job || null === $job['thread_id'] || null === $job['generation'] ) {
					return null;
				}
				$thread = $this->one( $this->db->prepare( "SELECT * FROM {$t} WHERE id=%s FOR UPDATE", $job['thread_id'] ) );
				$msg    = $this->one( $this->db->prepare( "SELECT * FROM {$m} WHERE id=%s AND thread_id=%s FOR UPDATE", $job['ref_id'], $job['thread_id'] ) );
				if ( null === $thread || null === $msg || 'pending' !== $msg['delivery'] ) {
					return null;
				}
				$identity = $this->one( $this->db->prepare( "SELECT * FROM {$i} WHERE id=%s FOR UPDATE", $thread['identity_id'] ) );
				if ( null === $identity || '' === $identity['profile_cipher'] ) {
					return null;
				}
				$profile = json_decode( $this->crypto->decrypt( $identity['profile_cipher'], 'identity:' . $identity['id'] ), true, 512, JSON_THROW_ON_ERROR );
				$id      = new Identity( $identity['channel'], $profile[0], $profile[1], isset( $identity['customer_id'] ) ? (int) $identity['customer_id'] : null, isset( $identity['verified_at'] ) ? $this->date( $identity['verified_at'] ) : null, $identity['id'] );
				$current = $this->chat->get( $thread['id'], (int) $thread['team_id'] );
				if ( null === $current ) {
					throw new RuntimeException( 'thread_read_failed' );
				}
				$message  = new Message( (int) $msg['sequence_no'], $msg['author'], $msg['kind'], $this->crypto->decrypt( $msg['body_cipher'], 'message:' . $thread['id'] . ':' . $msg['id'] ), Delivery::from( $msg['delivery'] ), isset( $msg['actor_id'] ) ? (int) $msg['actor_id'] : null );
				// La calificación se trata como servicio dentro de la ventana: los hechos y el permiso son los de servicio.
				$rating   = 'rating' === ( $job['purpose'] ?? null );
				$facts    = ( $this->facts )( $id, $current, $message, $rating ? 'service' : (string) ( $job['purpose'] ?? 'service' ) );
				$courtesy = null;
				if ( 'courtesy' === $job['purpose'] ) {
					// Lista cerrada: el texto y los mensajes multimedia que pasan a una persona.
					$e     = $this->prefix . 'events';
					$kinds = "'" . implode( "','", self::COURTESY_EVENTS ) . "'";
					$event = isset( $msg['event_id'] ) ? $this->one(
						$this->db->prepare(
							"SELECT id FROM {$e} WHERE id=%s AND thread_id=%s AND kind IN ({$kinds}) AND state='processed' FOR UPDATE",
							$msg['event_id'],
							$thread['id']
						)
					) : null;
					// El bloqueo del hilo serializa las cortesías de una generación.
					$other = $this->one(
						$this->db->prepare(
							"SELECT m.id FROM {$j} j JOIN {$m} m ON m.id=j.ref_id AND m.thread_id=j.thread_id
						WHERE j.thread_id=%s AND j.generation=%d AND j.purpose='courtesy' AND j.id<>%s
						AND m.delivery IN ('in_flight','accepted','delivered','read','uncertain') LIMIT 1 FOR UPDATE",
							$thread['id'],
							(int) $job['generation'],
							$job_id
						)
					);
					if ( null === $other && null !== $event ) {
						$courtesy = $event['id'];
					}
				}
				$rating_once = true;
				if ( $rating ) {
					// El bloqueo del hilo serializa; el índice único de la cola ya impide un segundo trabajo.
					$other       = $this->one(
						$this->db->prepare(
							"SELECT m.id FROM {$j} j JOIN {$m} m ON m.id=j.ref_id AND m.thread_id=j.thread_id
						WHERE j.thread_id=%s AND j.purpose='rating' AND j.id<>%s
						AND m.delivery IN ('in_flight','accepted','delivered','read','uncertain') LIMIT 1 FOR UPDATE",
							$thread['id'],
							$job_id
						)
					);
					$rating_once = null === $other;
				}
				$context = new MessageDeliveryContext(
					$current,
					$id,
					$message,
					(int) $job['generation'],
					$message->actor_id,
					$facts['paused'],
					'courtesy' === $job['purpose'] ? ( null !== $courtesy ? 'service' : 'invalid' ) : ( $rating ? ( $rating_once ? 'rating' : 'invalid' ) : (string) ( $job['purpose'] ?? 'service' ) ),
					$facts['grant'],
					$facts['events'],
					$courtesy,
					$facts['template'] ?? null
				);
				if ( ! $authorize( $context ) ) {
					$this->write( $this->db->prepare( "UPDATE {$m} SET delivery='cancelled' WHERE id=%s AND delivery='pending' AND CONNECTION_ID()={$conn}", $msg['id'] ) );
					$this->audit->append( new Change( $current->team_id, 'delivery', $current->version, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $current->id, $msg['id'], null, $this->denial_reason( $context, $facts ) ) );
					return null;
				}
				$this->write( $this->db->prepare( "UPDATE {$m} SET delivery='in_flight' WHERE id=%s AND delivery='pending' AND CONNECTION_ID()={$conn}", $msg['id'] ) );
				return $context;
			}
		);
	}

	/**
	 * Registra el resultado sin reenviar el mensaje.
	 *
	 * @param string            $job_id Trabajo.
	 * @param DeliveryResult    $result Resultado del transporte.
	 * @param DateTimeImmutable $at Fecha del resultado.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function record( string $job_id, DeliveryResult $result, DateTimeImmutable $at ): void {
		$this->validate_id( $job_id );
		$this->work->run(
			function () use ( $job_id, $result, $at ): void {
				$j    = $this->prefix . 'jobs';
				$m    = $this->prefix . 'messages';
				$t    = $this->prefix . 'threads';
				$conn = $this->work->connection_id();
				// El hilo va primero, como en `start` y en el eco del canal: el JOIN podría tomar antes el mensaje e interbloquearse.
				$this->one( $this->db->prepare( "SELECT id FROM {$t} WHERE id=(SELECT thread_id FROM {$j} WHERE id=%s) FOR UPDATE", $job_id ) );
				$row = $this->one(
					$this->db->prepare(
						"SELECT m.id,m.delivery,t.team_id,t.id AS thread_id,t.version FROM {$j} j JOIN {$m} m ON m.id=j.ref_id AND m.thread_id=j.thread_id JOIN {$t} t ON t.id=j.thread_id WHERE j.id=%s AND j.kind='message.send' AND j.state='in_flight' FOR UPDATE",
						$job_id
					)
				);
				if ( null === $row || 'in_flight' !== $row['delivery'] ) {
					throw new RuntimeException( 'delivery_reservation_lost' );
				}
				$key = null;
				if ( null !== $result->remote_id ) {
					$identity = $this->prefix . 'identities';
					$profile  = $this->one( $this->db->prepare( "SELECT i.* FROM {$identity} i JOIN {$t} t ON t.identity_id=i.id WHERE t.id=%s", $row['thread_id'] ) );
					if ( null === $profile ) {
						throw new RuntimeException( 'identity_read_failed' );
					}
					$values = json_decode( $this->crypto->decrypt( $profile['profile_cipher'], 'identity:' . $profile['id'] ), true, 512, JSON_THROW_ON_ERROR );
					$key    = $this->provider_key( $profile['channel'], $values[0], $result->remote_id );
				}
				$key_sql  = null === $key ? 'NULL' : $this->db->prepare( 'UNHEX(%s)', $key );
				$date     = $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
				$sent_sql = Delivery::Sent === $result->delivery ? $this->db->prepare( '%s', $date ) : 'NULL';
				$this->write(
					$this->db->prepare(
						"UPDATE {$m} SET delivery=%s,provider_key={$key_sql},sent_at={$sent_sql} WHERE id=%s AND delivery='in_flight' AND CONNECTION_ID()={$conn}",
						$result->delivery->value,
						$row['id']
					)
				);
				$this->audit->append( new Change( (int) $row['team_id'], 'delivery', (int) $row['version'], $at, $row['thread_id'], $row['id'] ) );
			}
		);
	}

	/**
	 * Marca las reservas de transporte vencidas para conciliación.
	 *
	 * @param int $limit Máximo de referencias por lote.
	 * @return int Cantidad actualizada.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function recover_uncertain( int $limit = 100 ): int {
		if ( $limit < 1 || $limit > 1000 ) {
			throw new InvalidArgumentException( 'invalid_recovery_limit' );
		}
		return $this->work->run(
			function () use ( $limit ): int {
				$j    = $this->prefix . 'jobs';
				$m    = $this->prefix . 'messages';
				$t    = $this->prefix . 'threads';
				$conn = $this->work->connection_id();
				$rows = $this->db->get_results(
					"SELECT j.id AS job_id,m.id AS message_id,t.id AS thread_id,t.team_id,t.version
					FROM {$j} j JOIN {$m} m ON m.id=j.ref_id AND m.thread_id=j.thread_id
					JOIN {$t} t ON t.id=j.thread_id
					WHERE j.kind='message.send' AND m.delivery='in_flight'
					AND (j.state='uncertain' OR (j.state='in_flight' AND j.lease_until<=UTC_TIMESTAMP(6)))
					ORDER BY j.id LIMIT {$limit} FOR UPDATE",
					ARRAY_A
				);
				if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
					throw new RuntimeException( 'delivery_recovery_read_failed' );
				}
				foreach ( $rows as $row ) {
					$this->write(
						$this->db->prepare(
							"UPDATE {$m} SET delivery='uncertain' WHERE id=%s AND delivery='in_flight' AND CONNECTION_ID()={$conn}",
							$row['message_id']
						)
					);
					$this->db->query(
						$this->db->prepare(
							"UPDATE {$j} SET state='uncertain',lease_id=NULL,lease_until=NULL,last_reason='transport_abandoned',version=version+1
						WHERE id=%s AND state='in_flight' AND CONNECTION_ID()={$conn}",
							$row['job_id']
						)
					);
					if ( '' !== $this->db->last_error ) {
						throw new RuntimeException( 'delivery_recovery_write_failed' );
					}
					$this->audit->append( new Change( (int) $row['team_id'], 'delivery', (int) $row['version'], new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $row['thread_id'], $row['message_id'], null, 'transport_abandoned' ) );
				}
				return count( $rows );
			}
		);
	}

	/**
	 * CAN05: mensajes de un hilo cuyo estado de entrega cambió después de un punto del registro de cambios, aunque sean antiguos.
	 *
	 * Solo lectura y sin contenido: devuelve secuencias. Quien la use debe haber autorizado el hilo y leer el mensaje por la
	 * lectura autorizada. `head` es el último cambio del equipo en el instante de la lectura (el siguiente cursor).
	 *
	 * @param int      $team Equipo.
	 * @param string   $thread Hilo.
	 * @param int|null $after Último cambio ya recuperado; null solo pide `head`.
	 * @param int      $limit Máximo de secuencias; si hay más, `truncated` es verdadero.
	 * @return array{head:int,sequences:list<int>,truncated:bool}
	 * @throws InvalidArgumentException Si el hilo o el límite no son válidos.
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function delivery_changes( int $team, string $thread, ?int $after, int $limit = 100 ): array {
		$this->validate_id( $thread );
		if ( $team < 1 || $limit < 1 || $limit > 500 || ( null !== $after && $after < 0 ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_window' );
		}
		$c    = $this->prefix . 'changes';
		$m    = $this->prefix . 'messages';
		$top  = $this->one( $this->db->prepare( "SELECT COALESCE(MAX(change_id),0) AS head FROM {$c} WHERE team_id=%d", $team ) );
		$head = (int) ( $top['head'] ?? 0 );
		if ( null === $after || $after >= $head ) {
			return array(
				'head'      => max( $head, (int) $after ),
				'sequences' => array(),
				'truncated' => false,
			);
		}
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT DISTINCT m.sequence_no FROM {$c} c JOIN {$m} m ON m.id=c.ref_id AND m.thread_id=c.thread_id
				WHERE c.team_id=%d AND c.thread_id=%s AND c.entity='delivery' AND c.change_id>%d AND c.change_id<=%d
				ORDER BY m.sequence_no DESC LIMIT %d",
				$team,
				$thread,
				$after,
				$head,
				$limit + 1
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'delivery_changes_read_failed' );
		}
		$sequences = array_map( static fn( array $row ): int => (int) $row['sequence_no'], $rows );
		return array(
			'head'      => $head,
			'sequences' => array_slice( $sequences, 0, $limit ),
			'truncated' => count( $sequences ) > $limit,
		);
	}

	/**
	 * CAN03: motivo visible de una salida cancelada justo antes del transporte. Se calcula con el estado leído bajo el bloqueo del
	 * hilo, el mismo que decidió la cancelación, y no incluye contenido del mensaje.
	 *
	 * @param MessageDeliveryContext $context Estado vigente bajo bloqueo.
	 * @param array<string,mixed>    $facts Hechos del canal.
	 */
	private function denial_reason( MessageDeliveryContext $context, array $facts ): string {
		$thread  = $context->thread;
		$channel = $context->identity->channel;
		if ( 'web' === $channel && false === ( $facts['grant']['granted'] ?? null ) ) {
			return 'session_expired';
		}
		if ( $context->paused ) {
			return 'channel_paused';
		}
		if ( 'bot' === $context->message->author ) {
			if ( ConversationState::Human === $thread->state ) {
				return 'human_took_over';
			}
			if ( $context->generation !== $thread->generation || $context->message->sequence_no !== $thread->sequence_no ) {
				return 'superseded';
			}
		}
		return 'authorization_denied';
	}

	/**
	 * Lee una sola fila dentro de la transacción.
	 *
	 * @param string $sql Consulta preparada.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	private function one( string $sql ): ?array {
		$row = $this->db->get_row( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'delivery_read_failed' );
		}
		return $row;
	}

	/**
	 * Guarda la modificación dentro de la transacción vigente.
	 *
	 * @param string $sql Consulta preparada.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	private function write( string $sql ): void {
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'delivery_write_failed' );
		}
	}

	/**
	 * Interpreta la fecha UTC del registro.
	 *
	 * @param string $value Valor almacenado.
	 */
	private function date( string $value ): DateTimeImmutable {
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Valida el identificador del trabajo.
	 *
	 * @param string $id Identificador de la solicitud.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	private function validate_id( string $id ): void {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id ) ) {
			throw new InvalidArgumentException( 'invalid_job_id' );
		}
	}
}
