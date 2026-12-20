<?php
/**
 * Corte de vínculos personales de las tablas de analítica (OPS05).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Ports\AnalyticsErasure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Cuando un hilo se retira o se borra por privacidad, sus hechos analíticos pierden lo que permitía volver a la persona. Nunca
 * toca `movements`, `order_credit` ni `ad_day`: la venta sigue conciliada y los agregados dan lo mismo.
 *
 * - `episodes`: sin clave de persona; el hilo pasa a un valor fijo derivado del episodio (el índice único sigue siendo válido y
 *   nada apunta ya al hilo).
 * - `signals` de esos episodios: sin las claves de objeto, de padre ni de medio.
 * - `touches` de esos episodios: sin la sesión ni el comprobante del permiso.
 *
 * Repetirlo no encuentra nada que cambiar. Las señales sin episodio (comentarios públicos) no se pueden ligar a un hilo y
 * caducan por su vencimiento de 90 días.
 */
final class AnalyticsErasureStore implements AnalyticsErasure {
	private const UUID = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D';

	/**
	 * Tablas con el prefijo del sitio.
	 *
	 * @var array{episodes:string,signals:string,touches:string}
	 */
	private array $tables;

	/**
	 * Vincula la conexión del sitio.
	 *
	 * @param wpdb $db Conexión compartida con la transacción del llamador.
	 * @throws InvalidArgumentException Si el prefijo no es seguro.
	 */
	public function __construct( private readonly wpdb $db ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->tables = array(
			'episodes' => $db->prefix . 'bsc_bi_episodes',
			'signals'  => $db->prefix . 'bsc_bi_signals',
			'touches'  => $db->prefix . 'bsc_bi_touches',
		);
	}

	/**
	 * Corta los vínculos de unos hilos.
	 *
	 * @param array $thread_ids UUID de hilos.
	 * @phpstan-param list<string> $thread_ids
	 * @return array{episodes:int,signals:int,touches:int}
	 * @throws InvalidArgumentException Si algún identificador no es un UUID.
	 * @throws RuntimeException Si una escritura falla.
	 */
	public function unlink_threads( array $thread_ids ): array {
		$done = array(
			'episodes' => 0,
			'signals'  => 0,
			'touches'  => 0,
		);
		foreach ( $thread_ids as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::UUID, $id ) ) {
				throw new InvalidArgumentException( 'invalid_thread' );
			}
		}
		// Sin las tablas de analítica (el sitio nunca las instaló) no hay nada que cortar: el borrado de privacidad sigue su curso.
		if ( ! $this->installed() ) {
			return $done;
		}
		foreach ( array_chunk( array_values( $thread_ids ), 100 ) as $chunk ) {
			$threads  = $this->list( $chunk );
			$episodes = $this->db->get_col( "SELECT id FROM `{$this->tables['episodes']}` WHERE thread_id IN ({$threads}) FOR UPDATE" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia y UUID validados.
			if ( '' !== $this->db->last_error || ! is_array( $episodes ) ) {
				throw new RuntimeException( 'analytics_erasure_failed' );
			}
			if ( array() === $episodes ) {
				continue;
			}
			$ids               = $this->list( array_map( 'strval', $episodes ) );
			$done['signals']  += $this->change( "UPDATE `{$this->tables['signals']}` SET object_key = NULL, parent_key = NULL, media_key = NULL WHERE episode_id IN ({$ids}) AND (object_key IS NOT NULL OR parent_key IS NOT NULL OR media_key IS NOT NULL)" );
			$done['touches']  += $this->change( "UPDATE `{$this->tables['touches']}` SET session_key = NULL, receipt_ref = NULL WHERE episode_id IN ({$ids}) AND (session_key IS NOT NULL OR receipt_ref IS NOT NULL)" );
			$hash              = "SHA2(CONCAT('bsc-bi-erased:', id), 256)";
			$done['episodes'] += $this->change(
				"UPDATE `{$this->tables['episodes']}` SET subject_key = NULL, thread_id = CONCAT(SUBSTR({$hash}, 1, 8), '-', SUBSTR({$hash}, 9, 4), '-', SUBSTR({$hash}, 13, 4), '-', SUBSTR({$hash}, 17, 4), '-', SUBSTR({$hash}, 21, 12)) WHERE thread_id IN ({$threads})"
			);
		}
		return $done;
	}

	/**
	 * Si las tres tablas existen en la base actual.
	 *
	 * @throws RuntimeException Si la consulta falla.
	 */
	private function installed(): bool {
		$names = "'" . implode( "','", array_values( $this->tables ) ) . "'";
		$found = $this->db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$names})" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Nombres propios con prefijo validado.
		if ( '' !== $this->db->last_error || ! is_string( $found ) ) {
			throw new RuntimeException( 'analytics_erasure_failed' );
		}
		return count( $this->tables ) === (int) $found;
	}

	/**
	 * Lista SQL de UUID ya validados.
	 *
	 * @param array $uuids Identificadores.
	 * @phpstan-param list<string> $uuids
	 * @throws InvalidArgumentException Si alguno no es un UUID.
	 */
	private function list( array $uuids ): string {
		$quoted = array();
		foreach ( $uuids as $id ) {
			if ( 1 !== preg_match( self::UUID, $id ) ) {
				throw new InvalidArgumentException( 'invalid_thread' );
			}
			$quoted[] = "'" . $id . "'";
		}
		return implode( ',', $quoted );
	}

	/**
	 * Ejecuta una escritura ya validada y devuelve las filas cambiadas.
	 *
	 * @param string $sql Consulta construida con identificadores validados.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function change( string $sql ): int {
		$count = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Tablas propias y UUID validados.
		if ( false === $count || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'analytics_erasure_failed' );
		}
		return (int) $count;
	}
}
