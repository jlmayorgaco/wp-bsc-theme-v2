<?php
/**
 * Ajustes versionados de las automatizaciones de seguimiento (ADM08, OPS05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Una fila por equipo, cuenta y canal. Sin fila, todas las automatizaciones están apagadas (versión 1). `save()` exige que la
 * versión anterior siga vigente: una escritura concurrente que perdió la carrera recibe `conflict`, no pisa a la otra. Debe
 * llamarse dentro de la transacción de la agenda, que ya serializa los cambios.
 */
final class AutomationSettings {
	/**
	 * Tabla de ajustes.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Quién guarda.
	 *
	 * @var Closure
	 */
	private Closure $actor;

	/**
	 * Vincula la conexión compartida.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Transacción compartida con la agenda.
	 * @param callable   $actor `fn(): int` persona que hace la petición (cero si no hay).
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son seguros.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, callable $actor ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_automation_connection' );
		}
		$this->table = $db->prefix . 'bsc_chat_automation_settings';
		$this->actor = Closure::fromCallable( $actor );
	}

	/**
	 * Estado guardado del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array{version:int,items:array<string,mixed>}
	 * @throws RuntimeException Si la lectura falla o el JSON está dañado.
	 */
	public function read( array $scope ): array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT version,items_json FROM `{$this->table}` WHERE team_id=%d AND account_id=%d AND channel=%s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado.
				$scope['team'],
				$scope['account'],
				$scope['channel']
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'automation_read_failed' );
		}
		if ( ! is_array( $row ) ) {
			return array(
				'version' => 1,
				'items'   => array(),
			);
		}
		$items = json_decode( (string) $row['items_json'], true );
		if ( ! is_array( $items ) || (int) $row['version'] < 1 ) {
			throw new RuntimeException( 'automation_corrupt' );
		}
		return array(
			'version' => (int) $row['version'],
			'items'   => $items,
		);
	}

	/**
	 * Guarda el estado completo con la versión ya incrementada.
	 *
	 * @param array{account:int,team:int,channel:string}   $scope Ámbito.
	 * @param array{version:int,items:array<string,mixed>} $state Estado nuevo.
	 * @throws OperationRejected `conflict` si otra escritura cambió la versión.
	 * @throws InvalidArgumentException Si la versión no es posterior a la inicial.
	 * @throws RuntimeException Si la escritura falla.
	 */
	public function save( array $scope, array $state ): void {
		if ( $state['version'] < 2 ) {
			throw new InvalidArgumentException( 'invalid_automation_version' );
		}
		$json = wp_json_encode( $state['items'], JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			throw new RuntimeException( 'automation_encode_failed' );
		}
		$conn = $this->work->connection_id();
		$now  = time();
		$by   = max( 0, (int) ( $this->actor )() );
		if ( 2 === $state['version'] ) {
			$sql = $this->db->prepare(
				"INSERT IGNORE INTO `{$this->table}` (team_id,account_id,channel,version,items_json,updated_by,updated_at) SELECT %d,%d,%s,%d,%s,%d,%d WHERE CONNECTION_ID()={$conn}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado.
				$scope['team'],
				$scope['account'],
				$scope['channel'],
				$state['version'],
				$json,
				$by,
				$now
			);
		} else {
			$sql = $this->db->prepare(
				"UPDATE `{$this->table}` SET version=%d,items_json=%s,updated_by=%d,updated_at=%d WHERE team_id=%d AND account_id=%d AND channel=%s AND version=%d AND CONNECTION_ID()={$conn}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado.
				$state['version'],
				$json,
				$by,
				$now,
				$scope['team'],
				$scope['account'],
				$scope['channel'],
				$state['version'] - 1
			);
		}
		$done = $this->db->query( $sql );
		if ( false === $done || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'automation_write_failed' );
		}
		if ( 1 !== $done ) {
			throw new OperationRejected( 'conflict' );
		}
	}
}
