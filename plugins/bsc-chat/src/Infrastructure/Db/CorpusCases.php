<?php
/**
 * Casos del corpus guardados desde el campo de pruebas (ADM06, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Una fila por caso, con clave primaria por contenido: repetir un caso no lo duplica. */
final class CorpusCases {
	/**
	 * Tabla de casos.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Vincula la conexión del sitio.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->table = $db->prefix . 'bsc_chat_corpus_cases';
	}

	/**
	 * Agrega un caso. Devuelve falso si ya existía.
	 *
	 * @param int                 $team Equipo.
	 * @param array<string,mixed> $entry Caso de `ExplainTurn::to_case()`.
	 * @param int                 $actor Persona que lo guarda.
	 * @param int                 $at Instante Unix.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function add( int $team, array $entry, int $actor, int $at ): bool {
		$done = $this->db->query(
			$this->db->prepare(
				"INSERT IGNORE INTO `{$this->table}` (id,team_id,category,channel,expect_route,critical,body,created_by,created_at) SELECT %s,%d,%s,%s,%s,%d,CONVERT(UNHEX(%s) USING utf8mb4),%d,%d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado. El texto viaja en hexadecimal: wpdb rechaza una consulta cuyo texto no cabe en el juego de caracteres que deduce para cada columna.
				(string) $entry['id'],
				$team,
				(string) $entry['category'],
				(string) $entry['channel'],
				(string) $entry['expect_route'],
				true === $entry['critical'] ? 1 : 0,
				bin2hex( (string) $entry['text'] ),
				$actor,
				$at
			)
		);
		if ( false === $done || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'corpus_write_failed' );
		}
		return 1 === $done;
	}

	/**
	 * Casos guardados del equipo.
	 *
	 * @param int $team Equipo.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function total( int $team ): int {
		$count = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$this->table}` WHERE team_id=%d", $team ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado.
		if ( '' !== $this->db->last_error || null === $count ) {
			throw new RuntimeException( 'corpus_read_failed' );
		}
		return (int) $count;
	}
}
