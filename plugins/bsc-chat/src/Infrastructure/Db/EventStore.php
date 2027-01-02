<?php
/**
 * Recepción de hechos cifrados en InnoDB.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\EventStore as EventStorePort;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/** Persiste el evento y su trabajo en una transacción. */
final class EventStore implements EventStorePort {
	/**
	 * Tabla del registro de entrada.
	 *
	 * @var string
	 */
	private readonly string $events;

	/**
	 * Tabla de trabajos pendientes.
	 *
	 * @var string
	 */
	private readonly string $jobs;

	/**
	 * Registro de bajas ya resuelto (DAT01). Solo lo usa claim().
	 *
	 * @var ErasureRegister|null
	 */
	private ?ErasureRegister $register;

	/**
	 * Usa la misma conexión que la unidad de trabajo.
	 *
	 * @param wpdb       $db         Conexión de WordPress.
	 * @param UnitOfWork $work       Unidad de trabajo compartida.
	 * @param Encryption $encryption Cifrado y huellas con claves separadas.
	 * @param ErasureRegister|null $register Registro de bajas. Por omisión, el configurado por el sitio.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $encryption,
		?ErasureRegister $register = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix ) || strlen( $db->prefix . 'bsc_chat_events' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_table_prefix' );
		}
		$this->events = $db->prefix . 'bsc_chat_events';
		$this->jobs   = $db->prefix . 'bsc_chat_jobs';
		$this->register = $register;
	}

	/**
	 * Confirma un hecho o devuelve su referencia previa.
	 *
	 * El trabajo transaccional propaga RuntimeException ante conflictos o fallas de escritura.
	 *
	 * @param string $channel     Canal del proveedor.
	 * @param string $account     Cuenta del proveedor.
	 * @param string $provider_id Identificador del hecho.
	 * @param string $kind        Clase del hecho, incluido el discriminador de estado.
	 * @param string $payload     Cuerpo canónico del hecho.
	 * @param string $job_kind    Clase del trabajo.
	 * @return string UUID del evento confirmado.
	 * @throws InvalidArgumentException Si los datos son inválidos.
	 */
	public function record( string $channel, string $account, string $provider_id, string $kind, #[SensitiveParameter] string $payload, string $job_kind ): string {
		if ( ! preg_match( '/^[a-z0-9_-]{1,12}$/D', $channel ) || '' === $account || strlen( $account ) > 512
			|| '' === $provider_id || strlen( $provider_id ) > 1024 || ! preg_match( '/^[a-z0-9_.-]{1,48}$/D', $kind )
			|| ! preg_match( '/^[a-z0-9_.-]{1,32}$/D', $job_kind ) || '' === $payload || strlen( $payload ) > 1048576 ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		$key    = $this->encryption->fingerprint( self::frame( $channel, $account, $provider_id, $kind ), 'event_key' );
		$digest = $this->encryption->fingerprint( self::frame( $payload, $job_kind ), 'event_body' );
		// Preserve the authenticated envelope exactly as returned by Encryption.
		$cipher  = $this->encryption->encrypt( $payload, 'event:' . bin2hex( $key ) );
		$id      = self::uuid();
		$job_id  = self::uuid();
		$job_key = $this->encryption->fingerprint( $key . $job_kind, 'event_job' );
		return $this->work->run(
			function () use ( $key, $digest, $cipher, $id, $job_id, $job_key, $kind, $job_kind, $payload ): string {
				$connection = $this->work->connection_id();
				// wpdb may reconnect and replay a query. The connection predicate prevents an autocommit write.
				$sql = $this->db->prepare(
					"INSERT INTO `{$this->events}` (id,dedupe_key,kind,payload_cipher,body_digest,state,received_at) SELECT %s,UNHEX(%s),%s,UNHEX(%s),UNHEX(%s),'pending',UTC_TIMESTAMP(6) WHERE CONNECTION_ID() = {$connection} ON DUPLICATE KEY UPDATE id=id",
					$id,
					bin2hex( $key ),
					$kind,
					bin2hex( $cipher ),
					bin2hex( $digest )
				);
				if ( false === $this->db->query( $sql ) ) {
					throw new RuntimeException( 'event_insert_failed' );
				}
				$rows = $this->db->get_results(
					$this->db->prepare( "SELECT id,HEX(body_digest) AS digest FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) FOR UPDATE", bin2hex( $key ) ),
					ARRAY_A
				);
				if ( ! isset( $rows[0]['id'], $rows[0]['digest'] ) ) {
					throw new RuntimeException( 'event_lookup_failed' );
				}
				if ( ! hash_equals( bin2hex( $digest ), strtolower( $rows[0]['digest'] ) ) ) {
					if ( 'status.read' === $kind && 'meta_ingest_instagram' === $job_kind
						&& $this->same_instagram_read( $key, $rows[0]['digest'], $payload ) ) {
						return $rows[0]['id'];
					}
					throw new RuntimeException( 'event_content_conflict' );
				}
				if ( $id !== $rows[0]['id'] ) {
					return $rows[0]['id'];
				}
				$sql = $this->db->prepare(
					"INSERT INTO `{$this->jobs}` (id,dedupe_key,kind,ref_id,state,due_at,created_at) SELECT %s,UNHEX(%s),%s,%s,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) WHERE CONNECTION_ID() = {$connection}",
					$job_id,
					bin2hex( $job_key ),
					$job_kind,
					$id
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'job_insert_failed' );
				}
				return $id;
			}
		);
	}

	/** Instagram puede volver a marcar el mismo mensaje como leído. Conservar el primer acuse y su hora. */
	private function same_instagram_read( string $key, string $digest, #[SensitiveParameter] string $payload ): bool {
		$cipher = $this->db->get_var(
			$this->db->prepare( "SELECT payload_cipher FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s)", bin2hex( $key ) )
		);
		if ( ! is_string( $cipher ) || '' === $cipher ) {
			return false;
		}
		$original = $this->encryption->decrypt( $cipher, 'event:' . bin2hex( $key ) );
		$expected = $this->encryption->fingerprint( self::frame( $original, 'meta_ingest_instagram' ), 'event_body' );
		if ( ! hash_equals( bin2hex( $expected ), strtolower( $digest ) ) ) {
			return false;
		}
		$first = json_decode( $original, true, 32, JSON_THROW_ON_ERROR );
		$again = json_decode( $payload, true, 32, JSON_THROW_ON_ERROR );
		if ( 'instagram' !== ( $first['channel'] ?? null ) || 'status.read' !== ( $first['kind'] ?? null )
			|| ! is_string( $first['occurred_at'] ?? null ) || ! is_string( $again['occurred_at'] ?? null ) ) {
			return false;
		}
		unset( $first['occurred_at'], $again['occurred_at'] );
		return $first === $again;
	}

	/**
	 * Agrupa trabajos del mismo remitente por orden de recepción durable.
	 *
	 * @param string[] $ids Referencias internas de eventos autorizadas por el trabajador.
	 * @return list<list<ChannelEvent>>
	 * @throws RuntimeException Si no se puede validar la entrada.
	 */
	public function batches( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		if ( count( $ids ) > 100 ) {
			throw new RuntimeException( 'invalid_batch_size' );
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$sql          = $this->db->prepare(
			"SELECT e.id,HEX(e.dedupe_key) AS fingerprint,e.payload_cipher FROM `{$this->events}` e
			JOIN `{$this->jobs}` j ON j.ref_id=e.id AND j.kind IN ('meta_ingest_whatsapp','meta_ingest_instagram')
			WHERE e.id IN ({$placeholders}) AND e.state='pending' ORDER BY e.received_at,e.id",
			...$ids
		);
		$rows         = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'event_lookup_failed' );
		}
		$groups = array();
		foreach ( $rows as $row ) {
			$cipher = $this->encryption->decrypt( $row['payload_cipher'], 'event:' . strtolower( $row['fingerprint'] ) );
			$item   = EventCodec::decode( $cipher );
			$event  = $item->event;
			$groups[ self::frame( $event->channel, $event->account, $event->sender ) ][] = $item;
		}
		return array_values( $groups );
	}

	/**
	 * Marca únicamente entradas nuevas en la transacción que escribe el historial.
	 *
	 * @param ChannelEvent[] $batch Lote normalizado de un solo remitente.
	 * @return list<ChannelEvent>
	 * @throws RuntimeException Si un registro no coincide con el lote autenticado.
	 */
	public function claim( array $batch ): array {
		$conn     = $this->work->connection_id();
		$accepted = array();
		foreach ( $batch as $item ) {
			$event = $item->event;
			$this->work->lock( self::frame( 'inbound', $event->channel, $event->account, $event->sender ) );
			$key = $this->channel_key( $item );
			$row = $this->db->get_row( $this->db->prepare( "SELECT state,HEX(body_digest) AS digest FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) FOR UPDATE", $key ), ARRAY_A );
			if ( 'web' === $event->channel ) {
				// El canal web guarda un formato propio (`web_ingest`), no el de Meta.
				$web_payload = wp_json_encode(
					array(
						'v'    => 1,
						'sid'  => $event->sender,
						'key'  => $event->message_id,
						'text' => (string) $item->text,
					),
					JSON_UNESCAPED_UNICODE
				);
				$expected    = $this->encryption->fingerprint( self::frame( is_string( $web_payload ) ? $web_payload : '', 'web_ingest' ), 'event_body' );
			} else {
				$expected = $this->encryption->fingerprint( self::frame( EventCodec::encode( $item ), 'meta_ingest_' . $event->channel ), 'event_body' );
			}
			if ( ! is_array( $row ) || ! hash_equals( bin2hex( $expected ), strtolower( $row['digest'] ) ) ) {
				throw new RuntimeException( 'event_not_authenticated' );
			}
			if ( 'pending' !== $row['state'] ) {
				continue;
			}
			// DAT01: un hecho anterior a la baja que llega otra vez (reintento del proveedor o copia restaurada) se
			// da por procesado y pierde su contenido. No crea identidad, mensaje ni vínculo. Lo posterior sí entra.
			if ( $this->erased( $item ) ) {
				$sql = $this->db->prepare(
					"UPDATE `{$this->events}` SET state='processed',payload_cipher=NULL,occurred_at=%s WHERE dedupe_key=UNHEX(%s) AND state='pending' AND CONNECTION_ID()={$conn}",
					$event->occurred_at->format( 'Y-m-d H:i:s.u' ),
					$key
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'event_claim_failed' );
				}
				continue;
			}
			$sql = $this->db->prepare(
				"UPDATE `{$this->events}` SET state='processed',occurred_at=%s WHERE dedupe_key=UNHEX(%s) AND state='pending' AND CONNECTION_ID()={$conn}",
				$event->occurred_at->format( 'Y-m-d H:i:s.u' ),
				$key
			);
			if ( 1 !== $this->db->query( $sql ) ) {
				throw new RuntimeException( 'event_claim_failed' );
			}
			$accepted[] = $item;
		}
		return $accepted;
	}

	/**
	 * Vincula el hecho al hilo y preserva la marca de tiempo ante reintentos tardíos.
	 *
	 * @param Conversation $thread Hilo del remitente.
	 * @param ChannelEvent $item Entrada autenticada.
	 * @throws RuntimeException Si se perdió el bloqueo.
	 */
	public function fresh( Conversation $thread, ChannelEvent $item ): bool {
		$table = $this->db->prefix . 'bsc_chat_threads';
		$conn  = $this->work->connection_id();
		$sql   = $this->db->prepare( "SELECT last_inbound_at,resolved_at FROM `{$table}` WHERE id=%s AND team_id=%d FOR UPDATE", $thread->id, $thread->team_id );
		$row   = $this->db->get_row( $sql, ARRAY_A );
		$bind  = $this->db->prepare(
			"UPDATE `{$this->events}` SET thread_id=%s WHERE dedupe_key=UNHEX(%s) AND state='processed' AND thread_id IS NULL AND CONNECTION_ID()={$conn}",
			$thread->id,
			$this->channel_key( $item )
		);
		if ( ! is_array( $row ) || 1 !== $this->db->query( $bind ) ) {
			throw new RuntimeException( 'event_scope_failed' );
		}
		$time = $item->event->occurred_at->format( 'Y-m-d H:i:s.u' );
		if ( ( null !== $row['last_inbound_at'] && $time < $row['last_inbound_at'] ) || ( null !== $row['resolved_at'] && $time <= $row['resolved_at'] ) ) {
			return false;
		}
		$update = $this->db->prepare( "UPDATE `{$table}` SET last_inbound_at=%s WHERE id=%s AND CONNECTION_ID()={$conn}", $time, $thread->id );
		if ( false === $this->db->query( $update ) ) {
			throw new RuntimeException( 'event_timestamp_failed' );
		}
		return true;
	}

	/**
	 * Conserva únicamente el turno vigente y deja la llamada externa para otro trabajador.
	 *
	 * @param Conversation   $thread Hilo actualizado.
	 * @param ChannelEvent[] $items Mensajes nuevos.
	 * @throws RuntimeException Si no se puede registrar el turno completo.
	 */
	public function turn( Conversation $thread, array $items ): void {
		$conn = $this->work->connection_id();
		$last = end( $items );
		if ( false === $last || ! $thread->accepts_bot_reply( $thread->generation, $thread->version ) ) {
			throw new RuntimeException( 'invalid_turn' );
		}
		$cancel = $this->db->prepare( "UPDATE `{$this->jobs}` SET state='cancelled',last_reason='superseded' WHERE thread_id=%s AND kind='assistant.turn' AND state='pending' AND CONNECTION_ID()={$conn}", $thread->id );
		$insert = $this->db->prepare(
			"INSERT INTO `{$this->jobs}` (id,dedupe_key,thread_id,kind,ref_id,generation,version,state,due_at,created_at)
			SELECT %s,UNHEX(%s),thread_id,'assistant.turn',id,%d,%d,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND thread_id=%s AND CONNECTION_ID()={$conn}",
			self::uuid(),
			hash( 'sha256', 'turn:' . $thread->id . ':' . $thread->version ),
			$thread->generation,
			$thread->version,
			$this->channel_key( $last ),
			$thread->id
		);
		if ( false === $this->db->query( $cancel ) || 1 !== $this->db->query( $insert ) ) {
			throw new RuntimeException( 'turn_write_failed' );
		}
	}

	/**
	 * Si el hecho es anterior a una baja completa de su remitente. Usa las mismas huellas que la identidad del canal.
	 *
	 * @param ChannelEvent $item Entrada autenticada.
	 */
	private function erased( ChannelEvent $item ): bool {
		// Se resuelve aquí y no al construir: recibir y guardar un mensaje nunca depende del registro.
		$this->register ??= ErasureRegister::configured();
		if ( null === $this->register ) {
			return false;
		}
		$event   = $item->event;
		$account = bin2hex( $this->encryption->fingerprint( $event->account, 'account:' . $event->channel ) );
		$subject = bin2hex( $this->encryption->fingerprint( $event->sender, 'subject:' . $event->channel . ':' . $account ) );
		$until   = $this->register->erased_until( $event->channel, $account, $subject );
		return null !== $until && $event->occurred_at->format( 'Y-m-d H:i:s.u' ) <= $until;
	}

	/**
	 * Reproduce la misma clave de deduplicación que la recepción.
	 *
	 * @param ChannelEvent $item Entrada autenticada.
	 */
	private function channel_key( ChannelEvent $item ): string {
		$event = $item->event;
		return bin2hex( $this->encryption->fingerprint( self::frame( $event->channel, $event->account, $event->event_id, $item->kind ), 'event_key' ) );
	}

	/**
	 * Codifica partes con sus longitudes para evitar claves ambiguas.
	 *
	 * @param string ...$parts Componentes del identificador o contenido.
	 */
	private static function frame( string ...$parts ): string {
		$result = '';
		foreach ( $parts as $part ) {
			$result .= pack( 'N', strlen( $part ) ) . $part;
		}
		return $result;
	}

	/**
	 * Genera un UUID aleatorio de versión 4.
	 *
	 * @return string UUID.
	 * @throws \Random\RandomException Si falla la fuente aleatoria.
	 */
	private static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}
