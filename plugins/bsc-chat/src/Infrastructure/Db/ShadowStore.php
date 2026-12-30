<?php
/**
 * Registro del modo sombra en la base del sitio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Ports\ShadowStore as ShadowStorePort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Una fila por respuesta de asesora, solo con métricas y códigos. No hay columnas de texto: nada que cifrar.
 *
 * Retención de `RETENTION_DAYS` días (`prune`), exportación y borrado por titular a través de su identidad.
 */
final class ShadowStore implements ShadowStorePort {
	/** Estados con los que se cierra una fila. */
	private const STATES = array( 'done', 'budget', 'failed', 'skipped' );

	/** Columnas de texto cerradas y su largo máximo. */
	private const CODES = array(
		'intent'        => 32,
		'level'         => 10,
		'status'        => 10,
		'reason'        => 32,
		'violations'    => 120,
		'tools'         => 64,
		'assistant_act' => 10,
		'advisor_act'   => 10,
		'price_match'   => 14,
		'product_match' => 14,
	);

	/** Contadores y medidas con su máximo. */
	private const NUMBERS = array(
		'act_match'         => 1,
		'derived_match'     => 1,
		'assistant_derived' => 1,
		'advisor_derived'   => 1,
		'assistant_len'     => 65535,
		'advisor_len'       => 65535,
		'cost_micro'        => 1000000000000,
	);

	/** Campos que salen en la exportación de la titular. */
	private const EXPORT = 'created_at,period,state,intent,level,status,reason,violations,tools,assistant_act,advisor_act,act_match,derived_match,assistant_derived,advisor_derived,price_match,product_match,assistant_len,advisor_len,cost_micro';

	/**
	 * Prefijo de las tablas del chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe la conexión y la transacción compartida.
	 *
	 * @param wpdb       $db Conexión WordPress.
	 * @param UnitOfWork $work Transacción compartida.
	 * @throws RuntimeException Si la conexión no es la de la transacción o el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new RuntimeException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Reclama la comparación con una inserción única por hilo y respuesta.
	 *
	 * @inheritDoc
	 * @param string $thread Hilo interno.
	 * @param string $ref Respuesta de la asesora.
	 * @param string $period Fecha del negocio.
	 * @param int    $now Instante UNIX.
	 * @throws InvalidArgumentException Si algún dato no tiene la forma esperada.
	 */
	public function claim( string $thread, string $ref, string $period, int $now ): bool {
		$this->check_ids( $thread, $ref );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $period ) || $now < 1 ) {
			throw new InvalidArgumentException( 'invalid_shadow' );
		}
		return $this->work->run_or_join(
			function () use ( $thread, $ref, $period, $now ): bool {
				$sql  = $this->db->prepare(
					"INSERT IGNORE INTO `{$this->prefix}shadow_runs` (thread_id,advisor_ref,period,state,intent,level,status,reason,violations,tools,assistant_act,advisor_act,price_match,product_match,created_at)
					SELECT %s,%s,%s,'running','','','','','','','','','','',%d WHERE CONNECTION_ID()=%d",
					$thread,
					$ref,
					$period,
					$now,
					$this->work->connection_id()
				);
				$done = $this->db->query( $sql );
				if ( '' !== $this->db->last_error || ! is_int( $done ) ) {
					throw new RuntimeException( 'shadow_write_failed' );
				}
				return 1 === $done;
			}
		);
	}

	/**
	 * Cierra la fila reclamada. Solo actualiza una fila que sigue en curso.
	 *
	 * @inheritDoc
	 * @param string              $thread Hilo interno.
	 * @param string              $ref Respuesta de la asesora.
	 * @param array<string,mixed> $metrics Métricas.
	 * @throws InvalidArgumentException Si el estado no es uno de los cerrados.
	 */
	public function finish( string $thread, string $ref, array $metrics ): void {
		$this->check_ids( $thread, $ref );
		$state = $metrics['state'] ?? null;
		if ( ! is_string( $state ) || ! in_array( $state, self::STATES, true ) ) {
			throw new InvalidArgumentException( 'invalid_shadow' );
		}
		$sets = array( $this->db->prepare( 'state=%s', $state ) );
		foreach ( self::CODES as $column => $max ) {
			$value  = is_string( $metrics[ $column ] ?? null ) ? $metrics[ $column ] : '';
			$value  = preg_match( '/^[a-z0-9_,]*$/D', $value ) ? substr( $value, 0, $max ) : '';
			$sets[] = $this->db->prepare( "{$column}=%s", $value );
		}
		foreach ( self::NUMBERS as $column => $max ) {
			$sets[] = $this->db->prepare( "{$column}=%d", max( 0, min( $max, (int) ( $metrics[ $column ] ?? 0 ) ) ) );
		}
		$this->work->run_or_join(
			function () use ( $thread, $ref, $sets ): void {
				$sql = $this->db->prepare(
					"UPDATE `{$this->prefix}shadow_runs` SET " . implode( ',', $sets ) . " WHERE thread_id=%s AND advisor_ref=%s AND state='running' AND CONNECTION_ID()=%d",
					$thread,
					$ref,
					$this->work->connection_id()
				);
				$this->db->query( $sql );
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'shadow_write_failed' );
				}
			}
		);
	}

	/**
	 * Costo de sombra del día.
	 *
	 * @inheritDoc
	 * @param string $period Fecha del negocio.
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function spent( string $period ): int {
		$sum = $this->db->get_var( $this->db->prepare( "SELECT COALESCE(SUM(cost_micro),0) FROM `{$this->prefix}shadow_runs` WHERE period=%s", $period ) );
		if ( '' !== $this->db->last_error || null === $sum ) {
			throw new RuntimeException( 'shadow_read_failed' );
		}
		return (int) $sum;
	}

	/**
	 * Agrupa por intención y estado.
	 *
	 * @inheritDoc
	 * @param int $from Instante UNIX inicial.
	 * @param int $to Instante UNIX final, excluido.
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function summary( int $from, int $to ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT intent,state,COUNT(*) AS runs,SUM(act_match) AS act_match,SUM(derived_match) AS derived_match,
				SUM(assistant_derived) AS assistant_derived,SUM(advisor_derived) AS advisor_derived,
				SUM(price_match='same') AS price_same,SUM(price_match='different') AS price_different,
				SUM(product_match='same') AS product_same,SUM(product_match='different') AS product_different,
				SUM(assistant_len) AS assistant_len,SUM(advisor_len) AS advisor_len,SUM(cost_micro) AS cost_micro
				FROM `{$this->prefix}shadow_runs` WHERE created_at>=%d AND created_at<%d GROUP BY intent,state ORDER BY intent,state",
				$from,
				$to
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'shadow_read_failed' );
		}
		return array_map(
			static fn( array $row ): array => array_map( static fn( mixed $value ): int|string => is_numeric( $value ) ? (int) $value : (string) $value, $row ),
			$rows
		);
	}

	/**
	 * Filas de una titular, sin identificadores internos, para la exportación.
	 *
	 * @param string $identity Identidad de la titular.
	 * @param int    $limit Máximo de filas.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function export_identity( string $identity, int $limit ): array {
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $identity ) || $limit < 1 ) {
			return array();
		}
		$columns = implode( ',', array_map( static fn( string $c ): string => 's.' . $c, explode( ',', self::EXPORT ) ) );
		$rows    = $this->db->get_results(
			$this->db->prepare(
				"SELECT {$columns} FROM `{$this->prefix}shadow_runs` s INNER JOIN `{$this->prefix}threads` t ON t.id=s.thread_id WHERE t.identity_id=%s ORDER BY s.created_at,s.advisor_ref LIMIT %d",
				$identity,
				$limit
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'shadow_read_failed' );
		}
		return $rows;
	}

	/**
	 * Borra todo lo de una titular.
	 *
	 * @param string $identity Identidad de la titular.
	 * @return int Filas borradas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	public function erase_identity( string $identity ): int {
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $identity ) ) {
			return 0;
		}
		return $this->work->run_or_join(
			function () use ( $identity ): int {
				$sql  = $this->db->prepare(
					"DELETE s FROM `{$this->prefix}shadow_runs` s INNER JOIN `{$this->prefix}threads` t ON t.id=s.thread_id WHERE t.identity_id=%s AND CONNECTION_ID()=%d",
					$identity,
					$this->work->connection_id()
				);
				$done = $this->db->query( $sql );
				if ( '' !== $this->db->last_error || ! is_int( $done ) ) {
					throw new RuntimeException( 'shadow_write_failed' );
				}
				return $done;
			}
		);
	}

	/**
	 * Purga las filas anteriores al corte, de a un lote.
	 *
	 * @param int $before Instante UNIX de corte.
	 * @param int $limit Máximo de filas por lote.
	 * @return int Filas borradas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	public function prune( int $before, int $limit ): int {
		if ( $before < 1 || $limit < 1 ) {
			return 0;
		}
		return $this->work->run_or_join(
			function () use ( $before, $limit ): int {
				$sql  = $this->db->prepare(
					"DELETE FROM `{$this->prefix}shadow_runs` WHERE created_at<%d AND CONNECTION_ID()=%d ORDER BY created_at LIMIT %d",
					$before,
					$this->work->connection_id(),
					$limit
				);
				$done = $this->db->query( $sql );
				if ( '' !== $this->db->last_error || ! is_int( $done ) ) {
					throw new RuntimeException( 'shadow_write_failed' );
				}
				return $done;
			}
		);
	}

	/**
	 * Valida los identificadores antes de usarlos.
	 *
	 * @param string $thread Hilo.
	 * @param string $ref Respuesta de la asesora.
	 * @throws InvalidArgumentException Si no tienen la forma esperada.
	 */
	private function check_ids( string $thread, string $ref ): void {
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $ref ) ) {
			throw new InvalidArgumentException( 'invalid_shadow' );
		}
	}
}
