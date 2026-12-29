<?php
/**
 * Lecturas de bandeja con el ámbito de cuentas autorizado por el servidor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Inbox\Tags;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Security\Encryption;
use DateTimeImmutable;
use DateTimeZone;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Filtra equipo y cuentas antes de descifrar y proyectar el contenido. */
final readonly class InboxReader {
	/**
	 * Prefijo del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Predicado preparado con las cuentas otorgadas al agente del equipo.
	 *
	 * @var string
	 */
	private string $accounts;

	/**
	 * Acota una instancia a las cuentas concedidas a un agente.
	 *
	 * @param wpdb                                       $db Conexión del sitio.
	 * @param Encryption                                 $crypto Cifrado de mensajes e identificadores.
	 * @param int                                        $team Equipo de la sesión.
	 * @param int                                        $actor Agente de la sesión.
	 * @param list<array{channel:string,account:string}> $accounts Cuentas autorizadas.
	 * @param Closure|null                               $now Segundos Unix del reloj del módulo; sin él, la hora del sistema.
	 * @throws InvalidArgumentException Si falta el ámbito autorizado.
	 */
	public function __construct( private wpdb $db, private Encryption $crypto, private int $team, private int $actor, array $accounts, private ?Closure $now = null ) {
		if ( $team < 1 || $actor < 1 || ! $accounts || ! preg_match( '/^[a-zA-Z0-9_]{1,46}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_inbox_scope' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
		$parts        = array();
		foreach ( $accounts as $account ) {
			$channel = $account['channel'];
			if ( ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) || '' === $account['account'] ) {
				throw new InvalidArgumentException( 'invalid_inbox_scope' );
			}
			$key     = bin2hex( $crypto->fingerprint( $account['account'], 'account:' . $channel ) );
			$parts[] = $db->prepare( '(i.channel=%s AND i.account_key=UNHEX(%s))', $channel, $key );
		}
		$this->accounts = '(' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Lee una vista previa pública y cuenta únicamente mensajes de cliente.
	 *
	 * Sin `$page` devuelve todos los hilos del ámbito (uso heredado). Con `$page` (PERF03) aplica equipo, cuentas,
	 * estado, canal, responsable y búsqueda en SQL, ordena por espera y actividad con desempate por ID, aplica el cursor
	 * y trae como máximo `limit + 1` hilos; solo descifra la vista previa de los primeros `limit`.
	 *
	 * @param int                      $team Equipo seleccionado.
	 * @param int                      $actor Agente que consulta sus lecturas.
	 * @param string|null              $id Identificador para una consulta de detalle.
	 * @param string|null              $tag Etiqueta que debe tener el hilo (texto visible o clave). Solo en la lista.
	 * @param array<string,mixed>|null $page Página pedida: `limit`, `channel`, `state`, `mine`, `query`, `assign` y `after` (clave de orden `[grupo, fecha, id]`).
	 * @return list<array<string,mixed>>
	 */
	public function threads( int $team, int $actor, ?string $id = null, ?string $tag = null, ?array $page = null ): array {
		if ( $this->team !== $team || $this->actor !== $actor ) {
			return array();
		}
		$p = $this->prefix;
		if ( null === $id ) {
			$filter = $this->list_filter( $tag );
			if ( null === $filter ) {
				return array();
			}
			if ( null !== $page ) {
				return $this->page_threads( $team, $actor, $filter, $page );
			}
		} else {
			$filter = $this->db->prepare( ' AND t.id=%s', $id );
		}
		$sql    = $this->db->prepare(
			"SELECT t.*, i.channel, i.verified_at,i.customer_id, COALESCE(r.last_sequence,0) AS read_sequence,
			m.id AS message_id,m.author,m.actor_id,m.kind,m.body_cipher,m.delivery,m.sequence_no AS message_sequence,
			{$this->unread()} AS unread
			FROM {$p}threads t JOIN {$p}identities i ON i.id=t.identity_id
			LEFT JOIN {$p}reads r ON r.thread_id=t.id AND r.agent_id=%d
			LEFT JOIN {$p}messages m ON m.thread_id=t.id AND m.sequence_no=(
				SELECT MAX(v.sequence_no) FROM {$p}messages v WHERE v.thread_id=t.id AND v.delivery<>'internal'
			)
			WHERE t.team_id=%d AND {$this->accounts}{$filter}",
			$actor,
			$team
		);
		$result = array();
		foreach ( $this->rows( $sql ) as $row ) {
			$result[] = $this->entry( $row, true );
		}
		return $result;
	}

	/**
	 * Filtro de la lista: sin pospuestos y, si se pide, con la etiqueta indicada.
	 *
	 * @param string|null $tag Etiqueta visible o clave.
	 * @return string|null SQL preparado, o null si la etiqueta no es válida.
	 */
	private function list_filter( ?string $tag ): ?string {
		$p = $this->prefix;
		// La lista deja fuera los chats pospuestos; el detalle de uno concreto sigue disponible.
		$filter = $this->db->prepare( " AND NOT EXISTS (SELECT 1 FROM {$p}snoozes z WHERE z.thread_id=t.id AND z.woken_at IS NULL AND z.until_at>%d)", null === $this->now ? time() : (int) ( $this->now )() );
		if ( null !== $tag ) {
			try {
				$key = Tags::tag_key( Tags::normalize( $tag ) );
			} catch ( OperationRejected $error ) {
				return null;
			}
			$filter .= $this->db->prepare( " AND EXISTS (SELECT 1 FROM {$p}thread_tags g WHERE g.thread_id=t.id AND g.tag=%s)", $key );
		}
		return $filter;
	}

	/**
	 * Subconsulta de no leídos: solo mensajes públicos del cliente posteriores a la lectura (las notas y eventos no cuentan).
	 */
	private function unread(): string {
		$p = $this->prefix;
		return "(SELECT COUNT(*) FROM {$p}messages u WHERE u.thread_id=t.id AND u.author='customer' AND u.delivery<>'internal' AND u.kind NOT IN ('note','event') AND u.sequence_no>COALESCE(r.last_sequence,0))";
	}

	/** UX07: palabras del alias. El orden es parte del contrato: PHP y SQL eligen por la misma posición. */
	private const ALIAS_WORDS = array( 'Ámbar', 'Azul', 'Bambú', 'Cedro', 'Coral', 'Dalia', 'Fresa', 'Jade', 'Lirio', 'Menta', 'Nube', 'Oliva', 'Perla', 'Rosa', 'Sol', 'Tulipán' );

	/** UX07: nombre de canal en el alias. */
	private const ALIAS_CHANNELS = array(
		'whatsapp'  => 'WhatsApp',
		'instagram' => 'Instagram',
		'web'       => 'Web',
	);

	/**
	 * UX07: alias legible y estable de un hilo sin nombre autorizado. Sale solo del id de la identidad (CRC32), nunca de teléfono ni correo.
	 *
	 * @param string $identity_id Id de la identidad del hilo.
	 * @param string $channel Canal.
	 */
	public static function alias( string $identity_id, string $channel ): string {
		$crc = crc32( $identity_id );
		return 'Clienta de ' . ( self::ALIAS_CHANNELS[ $channel ] ?? 'otro canal' ) . ' · ' . self::ALIAS_WORDS[ $crc % 16 ] . ' ' . ( 10 + intdiv( $crc, 16 ) % 90 );
	}

	/** UX07: la misma expresión de {@see self::alias()} en SQL (tablas `t` hilos e `i` identidades), para buscar por alias sin tocar el esquema. */
	private static function alias_sql(): string {
		$words = implode( ',', array_map( static fn( string $w ): string => "'" . $w . "'", self::ALIAS_WORDS ) );
		$cases = '';
		foreach ( self::ALIAS_CHANNELS as $key => $name ) {
			$cases .= " WHEN '{$key}' THEN '{$name}'";
		}
		return "CONCAT('Clienta de ',CASE i.channel{$cases} ELSE 'otro canal' END,' · ',ELT(MOD(CRC32(t.identity_id),16)+1,{$words}),' ',10+MOD(FLOOR(CRC32(t.identity_id)/16),90))";
	}

	/**
	 * Convierte una fila de hilo en la entrada de la lista.
	 *
	 * @param array<string,mixed> $row Fila con la última vista previa cifrada.
	 * @param bool                $preview Si se descifra la vista previa.
	 * @return array<string,mixed>
	 */
	private function entry( array $row, bool $preview ): array {
		return array(
			'thread'        => ChatStore::hydrate( $row ),
			'channel'       => $row['channel'],
			'display_name'  => self::alias( (string) $row['identity_id'], (string) $row['channel'] ),
			'last_at'       => self::date( $row['last_activity_at'] )->format( 'Y-m-d\TH:i:s.u\Z' ),
			'verified'      => isset( $row['customer_id'], $row['verified_at'] ) && ( 'whatsapp' !== $row['channel']
				|| self::date( $row['verified_at'] )->getTimestamp() > time() - \BSC\Chat\Domain\Inbox\Identity::WHATSAPP_READ_TTL ),
			'read_sequence' => (int) $row['read_sequence'],
			'unread'        => (int) $row['unread'],
			'preview'       => $preview && isset( $row['message_id'] ) ? $this->message( $row['id'], $row ) : null,
		);
	}

	/**
	 * PERF03: una página de la lista, filtrada y ordenada en SQL antes de leer o descifrar mensajes.
	 *
	 * Orden: hilos en espera por antigüedad de la espera, luego el resto por actividad descendente; el ID desempata.
	 * La clave de orden coincide con la del cursor firmado de `InboxQueries`, así que dos lecturas seguidas no repiten
	 * ni saltan filas aunque entren hilos nuevos entre ambas.
	 *
	 * @param int                 $team Equipo.
	 * @param int                 $actor Agente.
	 * @param string              $filter Pospuestos y etiqueta, ya preparados.
	 * @param array<string,mixed> $page Página pedida.
	 * @return list<array<string,mixed>>
	 */
	private function page_threads( int $team, int $actor, string $filter, array $page ): array {
		$p     = $this->prefix;
		$limit = (int) ( $page['limit'] ?? 0 );
		if ( $limit < 1 || $limit > 50 ) {
			return array();
		}
		$channel = $page['channel'] ?? null;
		$state   = $page['state'] ?? null;
		$query   = $page['query'] ?? null;
		$after   = $page['after'] ?? null;
		$common  = $this->db->prepare( 't.team_id=%d AND ', $team ) . $this->accounts . $filter;
		if ( is_string( $channel ) ) {
			$common .= $this->db->prepare( ' AND i.channel=%s', $channel );
		}
		if ( empty( $page['assign'] ) ) {
			$common .= $this->db->prepare( ' AND (t.owner_id IS NULL OR t.owner_id=%d)', $actor );
		}
		if ( ! empty( $page['mine'] ) ) {
			$common .= $this->db->prepare( ' AND t.owner_id=%d', $actor );
		}
		if ( is_string( $query ) && '' !== $query ) {
			// Solo campos públicos: el nombre visible que se deriva del identificador. Nunca el texto de los mensajes.
			$needle  = addcslashes( mb_strtolower( $query ), '\\%_' );
			$common .= $this->db->prepare( ' AND LOWER(CONVERT(' . self::alias_sql() . ' USING utf8mb4)) COLLATE utf8mb4_bin LIKE %s', '%' . $needle . '%' );
		}
		$none     = '1000-01-01 00:00:00.000000';
		$wait_key = "CAST(COALESCE(t.waiting_since,'{$none}') AS DATETIME(6))";
		$from     = "FROM {$p}threads t JOIN {$p}identities i ON i.id=t.identity_id";
		$ahead    = null;
		if ( is_array( $after ) ) {
			$ahead = $this->after_key( $after );
			if ( null === $ahead ) {
				return array();
			}
		}
		$parts = array();
		if ( ( null === $state || 'waiting' === $state ) && ( null === $ahead || 0 === $ahead[0] ) ) {
			$cond = null === $ahead ? '' : $this->db->prepare( " AND ({$wait_key}>%s OR ({$wait_key}=%s AND t.id>%s))", $ahead[1], $ahead[1], $ahead[2] );
			$parts[] = "(SELECT t.id AS id,0 AS g,{$wait_key} AS sa,NULL AS sb {$from} WHERE {$common} AND t.state='waiting'{$cond} ORDER BY {$wait_key} ASC,t.id ASC LIMIT " . ( $limit + 1 ) . ')';
		}
		if ( 'waiting' !== $state ) {
			$cond = '';
			if ( null !== $ahead && 1 === $ahead[0] ) {
				$cond = $this->db->prepare( ' AND (t.last_activity_at<%s OR (t.last_activity_at=%s AND t.id>%s))', $ahead[1], $ahead[1], $ahead[2] );
			}
			if ( is_string( $state ) ) {
				$cond .= $this->db->prepare( ' AND t.state=%s', $state );
			}
			$parts[] = "(SELECT t.id AS id,1 AS g,NULL AS sa,t.last_activity_at AS sb {$from} WHERE {$common} AND t.state<>'waiting'{$cond} ORDER BY t.last_activity_at DESC,t.id ASC LIMIT " . ( $limit + 1 ) . ')';
		}
		if ( array() === $parts ) {
			return array();
		}
		// Sin segunda preparación: el texto de búsqueda ya viajó como valor escapado y puede contener «%s».
		$agent = (int) $actor;
		$sql   = "SELECT t.*, i.channel, i.verified_at,i.customer_id, COALESCE(r.last_sequence,0) AS read_sequence,
			m.id AS message_id,m.author,m.actor_id,m.kind,m.body_cipher,m.delivery,m.sequence_no AS message_sequence,
			{$this->unread()} AS unread
			FROM (" . implode( ' UNION ALL ', $parts ) . ' ORDER BY g ASC,sa ASC,sb DESC,id ASC LIMIT ' . ( $limit + 1 ) . ") pg
			JOIN {$p}threads t ON t.id=pg.id JOIN {$p}identities i ON i.id=t.identity_id
			LEFT JOIN {$p}reads r ON r.thread_id=t.id AND r.agent_id={$agent}
			LEFT JOIN {$p}messages m ON m.thread_id=t.id AND m.sequence_no=(
				SELECT MAX(v.sequence_no) FROM {$p}messages v WHERE v.thread_id=t.id AND v.delivery<>'internal'
			)
			ORDER BY pg.g ASC,pg.sa ASC,pg.sb DESC,pg.id ASC";
		$result = array();
		foreach ( $this->rows( $sql ) as $index => $row ) {
			// La fila adicional solo prueba que hay otra página: no se descifra su contenido.
			$result[] = $this->entry( $row, $index < $limit );
		}
		return $result;
	}

	/**
	 * Traduce la clave del cursor (`[grupo, fecha, id]`) a valores de columna.
	 *
	 * @param array<int,mixed> $key Clave ya autenticada por el cursor.
	 * @return array{int,string,string}|null Grupo, fecha SQL e ID; null si no se puede interpretar.
	 */
	private function after_key( array $key ): ?array {
		if ( 3 !== count( $key ) || ! is_int( $key[0] ) || ! is_string( $key[1] ) || ! is_string( $key[2] ) ) {
			return null;
		}
		$utc = new DateTimeZone( 'UTC' );
		if ( 0 === $key[0] ) {
			$date = '' === $key[1] ? false : DateTimeImmutable::createFromFormat( 'U.u', $key[1], $utc );
			return '' === $key[1] || false !== $date ? array( 0, '' === $key[1] ? '1000-01-01 00:00:00.000000' : $date->format( 'Y-m-d H:i:s.u' ), $key[2] ) : null;
		}
		$date = 1 === $key[0] ? DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s.u\Z', $key[1], $utc ) : false;
		return false === $date ? null : array( 1, $date->format( 'Y-m-d H:i:s.u' ), $key[2] );
	}

	/**
	 * Lee solo la página necesaria y separa las notas antes del descifrado.
	 *
	 * @param int      $team Equipo de la sesión.
	 * @param string   $id Hilo.
	 * @param int|null $before Secuencia anterior exclusiva.
	 * @param int      $limit Tamaño con fila adicional para detectar continuación.
	 * @param bool     $notes Vista privada ya autorizada.
	 * @return list<array{id:string,thread_id:string,message:Message,at:string}>
	 */
	public function messages( int $team, string $id, ?int $before, int $limit, bool $notes ): array {
		if ( $this->team !== $team || $limit < 1 || $limit > 51 ) {
			return array();
		}
		$p      = $this->prefix;
		$view   = $notes ? "m.kind='note' AND m.delivery='internal'" : "(m.delivery<>'internal' AND m.kind NOT IN ('note','event')) OR (m.kind='event' AND m.delivery='internal')";
		$sql    = $this->db->prepare(
			"SELECT m.*,m.id AS message_id,m.sequence_no AS message_sequence FROM {$p}messages m
			JOIN {$p}threads t ON t.id=m.thread_id JOIN {$p}identities i ON i.id=t.identity_id
			WHERE t.team_id=%d AND t.id=%s AND {$this->accounts} AND ({$view}) AND m.sequence_no<%d
			ORDER BY m.sequence_no DESC LIMIT %d",
			$team,
			$id,
			$before ?? PHP_INT_MAX,
			$limit
		);
		$result  = array();
		$rows    = $this->rows( $sql );
		$reasons = $this->cancel_reasons( $id, $rows );
		foreach ( $rows as $row ) {
			$entry = array(
				'id'        => $row['message_id'],
				'thread_id' => $id,
				'message'   => $this->message( $id, $row ),
				'at'        => self::date( $row['created_at'] )->format( 'Y-m-d\TH:i:s.u\Z' ),
			);
			if ( isset( $reasons[ $row['message_id'] ] ) ) {
				$entry['cancel_reason'] = $reasons[ $row['message_id'] ];
			}
			$result[] = $entry;
		}
		return $result;
	}

	/**
	 * CAN03: motivo con el que se canceló cada salida de la página, leído de la auditoría de entregas (sin contenido).
	 *
	 * @param string                    $thread Hilo.
	 * @param list<array<string,mixed>> $rows Filas de la página.
	 * @return array<string,string> Motivo por ID de mensaje cancelado.
	 */
	private function cancel_reasons( string $thread, array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( 'cancelled' === $row['delivery'] && 1 === preg_match( '/^[A-Za-z0-9-]{36}$/D', (string) $row['message_id'] ) ) {
				$ids[] = $row['message_id'];
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$list = "'" . implode( "','", $ids ) . "'";
		$sql  = $this->db->prepare(
			"SELECT ref_id,reason FROM {$this->prefix}changes WHERE team_id=%d AND thread_id=%s AND entity='delivery' AND reason IS NOT NULL AND ref_id IN ({$list}) ORDER BY change_id",
			$this->team,
			$thread
		);
		$out  = array();
		foreach ( $this->rows( $sql ) as $row ) {
			if ( in_array( $row['reason'], array( 'human_took_over', 'channel_paused', 'superseded', 'session_expired', 'authorization_denied' ), true ) ) {
				$out[ $row['ref_id'] ] = $row['reason'];
			}
		}
		return $out;
	}

	/**
	 * Oculta cambios de notas también para datos anteriores a su clasificación diferenciada.
	 *
	 * @param int  $team Equipo autorizado.
	 * @param int  $after Cursor verificado.
	 * @param int  $limit Tamaño de página más uno.
	 * @param bool $can_notes Permiso de notas ya comprobado.
	 * @return list<array{cursor:int,change:Change,owner_id:?int}>
	 */
	public function changes( int $team, int $after, int $limit, bool $can_notes = false ): array {
		if ( $team !== $this->team || $limit < 1 || $limit > 51 || $after < 0 ) {
			return array();
		}
		$p       = $this->prefix;
		$visible = $can_notes ? '' : " AND c.entity<>'note' AND (m.id IS NULL OR m.kind<>'note')";
		$sql     = $this->db->prepare(
			"SELECT c.*,m.kind,t.owner_id FROM {$p}changes c JOIN {$p}threads t ON t.id=c.thread_id AND t.team_id=c.team_id
			JOIN {$p}identities i ON i.id=t.identity_id LEFT JOIN {$p}messages m ON c.entity='message' AND c.ref_id=m.id
			WHERE c.team_id=%d AND c.change_id>%d AND {$this->accounts}{$visible}
			AND c.entity IN ('thread','message','cart','order','delivery','note','remove')
			ORDER BY c.change_id LIMIT %d",
			$team,
			$after,
			$limit
		);
		$result  = array();
		foreach ( $this->rows( $sql ) as $row ) {
			$result[] = array(
				'cursor'   => (int) $row['change_id'],
				'owner_id' => null === $row['owner_id'] ? null : (int) $row['owner_id'],
				'change'   => new Change( $team, 'note' === $row['kind'] ? 'note' : $row['entity'], (int) $row['version'], self::date( $row['recorded_at'] ), $row['thread_id'] ),
			);
		}
		return $result;
	}

	/**
	 * Reconstruye un mensaje del hilo con su contexto de cifrado.
	 *
	 * @param string              $id Hilo.
	 * @param array<string,mixed> $row Fila de mensaje o vista previa.
	 */
	private function message( string $id, array $row ): Message {
		$text = $this->crypto->decrypt( $row['body_cipher'], 'message:' . $id . ':' . $row['message_id'] );
		return new Message( (int) $row['message_sequence'], $row['author'], $row['kind'], $text, Delivery::from( $row['delivery'] ), isset( $row['actor_id'] ) ? (int) $row['actor_id'] : null );
	}

	/**
	 * Comprueba el error de lectura antes de exponer resultados.
	 *
	 * @param string $sql Consulta preparada.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'inbox_read_failed' );
		}
		return $rows;
	}

	/**
	 * Interpreta fechas de la base en UTC.
	 *
	 * @param string $value Fecha almacenada.
	 */
	private static function date( string $value ): DateTimeImmutable {
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}
}
