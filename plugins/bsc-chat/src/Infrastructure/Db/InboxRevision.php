<?php
/**
 * Revisión autorizada de la lista de conversaciones, sin leer ni descifrar mensajes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\Security\Encryption;
use Closure;
use InvalidArgumentException;
use wpdb;

/**
 * PERF04: huella barata de lo que vería una persona en la lista.
 *
 * Aplica el mismo ámbito que {@see InboxReader} (equipo, cuentas concedidas, responsable, pospuestos y filtros) y resume,
 * con una sola consulta agregada, los campos públicos que cambian la lista. No toca `messages` ni descifra nada. El
 * servidor la compara con `If-None-Match` antes de armar el DTO: si coincide responde 304 sin leer la página.
 *
 * Una revisión igual significa que el cuerpo sería igual salvo lo que depende del reloj (ventana de respuesta y nombres
 * de responsables), que entra en la huella por minutos. Ante cualquier duda devuelve null y el servidor arma la página completa.
 */
final readonly class InboxRevision {
	/**
	 * Prefijo del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Predicado preparado con las cuentas otorgadas al agente.
	 *
	 * @var string
	 */
	private string $accounts;

	/**
	 * Acota la huella a las cuentas concedidas a un agente.
	 *
	 * @param wpdb                                       $db Conexión del sitio.
	 * @param Encryption                                 $crypto Cifrado para derivar la huella de cada cuenta.
	 * @param int                                        $team Equipo de la sesión.
	 * @param int                                        $actor Agente de la sesión.
	 * @param list<array{channel:string,account:string}> $accounts Cuentas autorizadas.
	 * @param bool                                       $assign Si la persona puede ver hilos de otras responsables.
	 * @param Closure|null                               $now Segundos Unix del reloj del módulo.
	 * @throws InvalidArgumentException Si falta el ámbito autorizado.
	 */
	public function __construct( private wpdb $db, Encryption $crypto, private int $team, private int $actor, array $accounts, private bool $assign, private ?Closure $now = null ) {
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
	 * Huella de la lista para estos filtros, o null si no se puede calcular.
	 *
	 * @param array<string,mixed> $query Filtros ya validados: `channel`, `state`, `query`, `mine`, `cursor` y `limit`.
	 */
	public function tag( array $query ): ?string {
		$channel = $query['channel'] ?? null;
		$state   = $query['state'] ?? null;
		$text    = $query['query'] ?? null;
		if ( ( null !== $channel && ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) )
			|| ( null !== $state && ! in_array( $state, array( 'bot', 'waiting', 'human', 'resolved' ), true ) )
			|| ( null !== $text && ( ! is_string( $text ) || '' === trim( $text ) || mb_strlen( $text ) > 128 ) ) ) {
			return null;
		}
		$p     = $this->prefix;
		$clock = null === $this->now ? time() : (int) ( $this->now )();
		$where = $this->scope( $clock );
		if ( is_string( $channel ) ) {
			$where .= $this->db->prepare( ' AND i.channel=%s', $channel );
		}
		if ( is_string( $state ) ) {
			$where .= $this->db->prepare( ' AND t.state=%s', $state );
		}
		if ( in_array( $query['mine'] ?? false, array( true, 'true', '1' ), true ) ) {
			$where .= $this->db->prepare( ' AND t.owner_id=%d', $this->actor );
		}
		// El texto de búsqueda no se aplica en SQL: la huella cubre todo el ámbito (superconjunto de lo que devuelve la lista) y así
		// no repite la expresión del nombre visible, que vive en InboxReader. Un cambio fuera de la búsqueda solo cuesta una respuesta de más.
		$agent = (int) $this->actor;
		$team  = (int) $this->team;
		// Una fila por hilo con lo que se ve en la lista: versión, estado, responsable, secuencia (mensajes), actividad, espera,
		// verificación y lectura de esta persona. Los avisos de entrega y de carrito llegan por `changes` (último cambio del equipo).
		$sql = "SELECT COUNT(*) AS n,
			COALESCE(SUM(CAST(CONV(LEFT(MD5(CONCAT_WS('|',t.id,t.version,t.state,IFNULL(t.owner_id,''),t.sequence_no,t.last_activity_at,IFNULL(t.waiting_since,''),IFNULL(i.verified_at,''),IFNULL(r.last_sequence,0))),12),16,10) AS UNSIGNED)),0) AS h,
			(SELECT COALESCE(MAX(c.change_id),0) FROM {$p}changes c JOIN {$p}threads t ON t.id=c.thread_id AND t.team_id=c.team_id JOIN {$p}identities i ON i.id=t.identity_id LEFT JOIN {$p}messages m ON c.entity='message' AND c.ref_id=m.id WHERE c.team_id={$team} AND c.entity IN ('thread','message','cart','order','delivery','remove') AND (m.id IS NULL OR m.kind<>'note') AND {$where}) AS c
			FROM {$p}threads t JOIN {$p}identities i ON i.id=t.identity_id
			LEFT JOIN {$p}reads r ON r.thread_id=t.id AND r.agent_id={$agent}
			WHERE {$where}";
		$row = $this->db->get_row( $sql, ARRAY_A );
		if ( ! is_array( $row ) || ! isset( $row['n'], $row['h'], $row['c'] ) ) {
			return null;
		}
		// Ventana de respuesta y nombres de responsables dependen del reloj o de WordPress: la huella cambia cada minuto.
		$minute = intdiv( $clock, 60 );
		$page   = array( $query['cursor'] ?? '', (int) ( $query['limit'] ?? 0 ), is_string( $text ) ? $text : '' );
		return hash( 'sha256', implode( '|', array( $row['n'], $row['h'], $row['c'], $minute, $this->team, $this->actor, (int) $this->assign, (string) json_encode( $page, JSON_PARTIAL_OUTPUT_ON_ERROR ) ) ) );
	}

	/**
	 * Ámbito común de la lista: equipo, cuentas concedidas, sin pospuestos y, sin permiso de asignar, solo hilos sin dueño o propios.
	 *
	 * @param int $clock Segundos Unix del reloj del módulo.
	 */
	private function scope( int $clock ): string {
		$p     = $this->prefix;
		$where = $this->db->prepare( 't.team_id=%d AND ', $this->team ) . $this->accounts
			. $this->db->prepare( " AND NOT EXISTS (SELECT 1 FROM {$p}snoozes z WHERE z.thread_id=t.id AND z.woken_at IS NULL AND z.until_at>%d)", $clock );
		if ( ! $this->assign ) {
			$where .= $this->db->prepare( ' AND (t.owner_id IS NULL OR t.owner_id=%d)', $this->actor );
		}
		return $where;
	}

	/**
	 * UX08: cola de atención con el ámbito de la lista, en una sola consulta agregada (COUNT y MIN), sin leer mensajes.
	 *
	 * @return array{waiting:int,oldest_seconds:int|null,with_agent:int}|null Null si la lectura falla: nunca se informa cero sin leerlo.
	 */
	public function attention(): ?array {
		$p     = $this->prefix;
		$clock = null === $this->now ? time() : (int) ( $this->now )();
		$row   = $this->db->get_row(
			"SELECT COALESCE(SUM(t.state='waiting'),0) AS waiting,
				TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',MIN(CASE WHEN t.state='waiting' THEN t.waiting_since END)) AS since,
				COALESCE(SUM(t.state='human' AND t.owner_id IS NOT NULL),0) AS with_agent
			FROM {$p}threads t JOIN {$p}identities i ON i.id=t.identity_id
			WHERE t.state IN ('waiting','human') AND " . $this->scope( $clock ),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! isset( $row['waiting'], $row['with_agent'] ) || '' !== $this->db->last_error ) {
			return null;
		}
		$waiting = (int) $row['waiting'];
		return array(
			'waiting'        => $waiting,
			'oldest_seconds' => 0 === $waiting || null === ( $row['since'] ?? null ) ? null : max( 0, $clock - (int) $row['since'] ),
			'with_agent'     => (int) $row['with_agent'],
		);
	}
}
