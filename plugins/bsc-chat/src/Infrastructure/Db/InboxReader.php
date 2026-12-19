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
	 * @param int         $team Equipo seleccionado.
	 * @param int         $actor Agente que consulta sus lecturas.
	 * @param string|null $id Identificador para una consulta de detalle.
	 * @param string|null $tag Etiqueta que debe tener el hilo (texto visible o clave). Solo en la lista.
	 * @return list<array<string,mixed>>
	 */
	public function threads( int $team, int $actor, ?string $id = null, ?string $tag = null ): array {
		if ( $this->team !== $team || $this->actor !== $actor ) {
			return array();
		}
		$p = $this->prefix;
		if ( null === $id ) {
			// La lista deja fuera los chats pospuestos; el detalle de uno concreto sigue disponible.
			$filter = $this->db->prepare( " AND NOT EXISTS (SELECT 1 FROM {$p}snoozes z WHERE z.thread_id=t.id AND z.woken_at IS NULL AND z.until_at>%d)", null === $this->now ? time() : (int) ( $this->now )() );
			if ( null !== $tag ) {
				try {
					$key = Tags::tag_key( Tags::normalize( $tag ) );
				} catch ( OperationRejected $error ) {
					return array();
				}
				$filter .= $this->db->prepare( " AND EXISTS (SELECT 1 FROM {$p}thread_tags g WHERE g.thread_id=t.id AND g.tag=%s)", $key );
			}
		} else {
			$filter = $this->db->prepare( ' AND t.id=%s', $id );
		}
		$sql    = $this->db->prepare(
			"SELECT t.*, i.channel, i.verified_at,i.customer_id, COALESCE(r.last_sequence,0) AS read_sequence,
			m.id AS message_id,m.author,m.actor_id,m.kind,m.body_cipher,m.delivery,m.sequence_no AS message_sequence,
			(SELECT COUNT(*) FROM {$p}messages u WHERE u.thread_id=t.id AND u.author='customer' AND u.sequence_no>COALESCE(r.last_sequence,0)) AS unread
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
			$result[] = array(
				'thread'        => ChatStore::hydrate( $row ),
				'channel'       => $row['channel'],
				'display_name'  => 'Contacto ' . substr( $row['identity_id'], 0, 8 ),
				'last_at'       => self::date( $row['last_activity_at'] )->format( 'Y-m-d\TH:i:s.u\Z' ),
				'verified'      => isset( $row['customer_id'], $row['verified_at'] ),
				'read_sequence' => (int) $row['read_sequence'],
				'unread'        => (int) $row['unread'],
				'preview'       => isset( $row['message_id'] ) ? $this->message( $row['id'], $row ) : null,
			);
		}
		return $result;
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
		$view   = $notes ? "m.kind='note' AND m.delivery='internal'" : "m.delivery<>'internal' AND m.kind NOT IN ('note','event')";
		$sql    = $this->db->prepare(
			"SELECT m.*,m.id AS message_id,m.sequence_no AS message_sequence FROM {$p}messages m
			JOIN {$p}threads t ON t.id=m.thread_id JOIN {$p}identities i ON i.id=t.identity_id
			WHERE t.team_id=%d AND t.id=%s AND {$this->accounts} AND {$view} AND m.sequence_no<%d
			ORDER BY m.sequence_no DESC LIMIT %d",
			$team,
			$id,
			$before ?? PHP_INT_MAX,
			$limit
		);
		$result = array();
		foreach ( $this->rows( $sql ) as $row ) {
			$result[] = array(
				'id'        => $row['message_id'],
				'thread_id' => $id,
				'message'   => $this->message( $id, $row ),
				'at'        => self::date( $row['created_at'] )->format( 'Y-m-d\TH:i:s.u\Z' ),
			);
		}
		return $result;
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
