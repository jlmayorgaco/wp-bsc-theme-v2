<?php
/**
 * Persistencia de horarios, ajustes de reparto, esperas sin responsable y avisos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Domain\Inbox\Shift;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/** Consultas preparadas sobre las tablas de la migración 010 y lecturas de los hilos. */
final class TeamStore {
	/** Espera máxima antes de avisar cuando el equipo no la definió, en segundos. */
	private const DEFAULT_WAIT = 900;

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Usa la conexión del sitio.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_team_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Horarios del equipo. Una fila con datos que ya no son válidos se omite en lugar de romper la lista.
	 *
	 * @param int $team Equipo.
	 * @return list<Shift>
	 */
	public function shifts( int $team ): array {
		$table = $this->prefix . 'team_shifts';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT user_id,timezone,available,windows FROM `{$table}` WHERE team_id=%d ORDER BY user_id", $team ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			try {
				$out[] = Shift::from_strings( (int) $row['user_id'], (string) $row['timezone'], '' === (string) $row['windows'] ? array() : explode( ';', (string) $row['windows'] ), '1' === (string) $row['available'] );
			} catch ( InvalidArgumentException $error ) {
				continue;
			}
		}
		return $out;
	}

	/**
	 * Guarda el horario de una persona, reemplazando el anterior.
	 *
	 * @param int   $team Equipo.
	 * @param Shift $shift Horario validado.
	 * @param int   $actor Quien lo edita.
	 * @param int   $now Segundos Unix.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function save_shift( int $team, Shift $shift, int $actor, int $now ): void {
		$table = $this->prefix . 'team_shifts';
		$this->write(
			$this->db->prepare(
				"INSERT INTO `{$table}` (team_id,user_id,timezone,available,windows,updated_by,updated_at) VALUES (%d,%d,%s,%d,%s,%d,%d) ON DUPLICATE KEY UPDATE timezone=VALUES(timezone), available=VALUES(available), windows=VALUES(windows), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)",
				$team,
				$shift->user_id,
				$shift->timezone,
				$shift->available ? 1 : 0,
				implode( ';', $shift->window_strings() ),
				$actor,
				$now
			)
		);
	}

	/**
	 * Ajustes del equipo. Sin fila guardada, el reparto está apagado.
	 *
	 * @param int $team Equipo.
	 * @return array{auto_assign:bool,max_wait:int}
	 */
	public function settings( int $team ): array {
		$table = $this->prefix . 'team_settings';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT auto_assign,max_wait FROM `{$table}` WHERE team_id=%d", $team ), ARRAY_A );
		if ( 1 !== count( $rows ) ) {
			return array(
				'auto_assign' => false,
				'max_wait'    => self::DEFAULT_WAIT,
			);
		}
		return array(
			'auto_assign' => '1' === (string) $rows[0]['auto_assign'],
			'max_wait'    => (int) $rows[0]['max_wait'],
		);
	}

	/**
	 * Guarda los ajustes del equipo, reemplazando los anteriores.
	 *
	 * @param int  $team Equipo.
	 * @param bool $auto Si se reparte solo.
	 * @param int  $max_wait Segundos antes de avisar.
	 * @param int  $actor Quien lo edita.
	 * @param int  $now Segundos Unix.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function save_settings( int $team, bool $auto, int $max_wait, int $actor, int $now ): void {
		$table = $this->prefix . 'team_settings';
		$this->write(
			$this->db->prepare(
				"INSERT INTO `{$table}` (team_id,auto_assign,max_wait,updated_by,updated_at) VALUES (%d,%d,%d,%d,%d) ON DUPLICATE KEY UPDATE auto_assign=VALUES(auto_assign), max_wait=VALUES(max_wait), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)",
				$team,
				$auto ? 1 : 0,
				$max_wait,
				$actor,
				$now
			)
		);
	}

	/**
	 * Esperas del equipo sin responsable, de la más antigua a la más reciente.
	 *
	 * @param int $team Equipo.
	 * @param int $limit Máximo de filas.
	 * @return list<array{id:string,since:int,channel:string}>
	 */
	public function waiting( int $team, int $limit ): array {
		$threads    = $this->prefix . 'threads';
		$identities = $this->prefix . 'identities';
		$limit      = max( 1, min( 500, $limit ) );
		$rows       = $this->db->get_results( $this->db->prepare( "SELECT t.id AS id, t.waiting_since AS since, i.channel AS channel FROM `{$threads}` t JOIN `{$identities}` i ON i.id=t.identity_id WHERE t.team_id=%d AND t.state='waiting' AND t.owner_id IS NULL AND t.waiting_since IS NOT NULL ORDER BY t.waiting_since ASC, t.id ASC LIMIT {$limit}", $team ), ARRAY_A );
		$out        = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'      => (string) $row['id'],
				'since'   => ( new DateTimeImmutable( (string) $row['since'], new DateTimeZone( 'UTC' ) ) )->getTimestamp(),
				'channel' => (string) $row['channel'],
			);
		}
		return $out;
	}

	/**
	 * Chats que atiende cada persona.
	 *
	 * @param int $team Equipo.
	 * @return array<int,int>
	 */
	public function loads( int $team ): array {
		$threads = $this->prefix . 'threads';
		$rows    = $this->db->get_results( $this->db->prepare( "SELECT owner_id, COUNT(*) AS total FROM `{$threads}` WHERE team_id=%d AND state='human' AND owner_id IS NOT NULL GROUP BY owner_id", $team ), ARRAY_A );
		$out     = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['owner_id'] ] = (int) $row['total'];
		}
		return $out;
	}

	/**
	 * Registra el aviso de una espera. Solo el primer intento de cada espera lo consigue.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @param int    $since Inicio de la espera, en segundos Unix.
	 * @param int    $now Segundos Unix.
	 * @return bool Verdadero si era el primer aviso.
	 * @throws InvalidArgumentException Si el hilo no es un identificador válido.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function record_alert( string $thread, int $team, int $since, int $now ): bool {
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $thread ) ) {
			throw new InvalidArgumentException( 'invalid_id' );
		}
		$table = $this->prefix . 'team_alerts';
		return 1 === $this->write( $this->db->prepare( "INSERT IGNORE INTO `{$table}` (thread_id,waiting_since,team_id,alerted_at) VALUES (%s,%d,%d,%d)", $thread, $since, $team, $now ) );
	}

	/**
	 * Ejecuta una escritura y falla si la base la rechaza.
	 *
	 * @param string $sql Consulta preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function write( string $sql ): int {
		try {
			$result = $this->db->query( $sql );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'team_write_failed', 0, $error );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'team_write_failed' );
		}
		return (int) $result;
	}
}
