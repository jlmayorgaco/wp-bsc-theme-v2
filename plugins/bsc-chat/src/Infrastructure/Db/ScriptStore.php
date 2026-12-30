<?php
/**
 * Persistencia del libro de guiones por etapa de venta (IA27).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Assistant\PromptCatalog;
use BSC\Chat\Application\OperationRejected;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Una fila por equipo en la tabla de la migración 025.
 *
 * Todo cambio ocurre dentro de una unidad de trabajo: se asegura la fila, se lee con `FOR UPDATE` (dos cambios del mismo
 * equipo se encolan), se aplica la operación pura de `PromptCatalog` y se escribe con `UPDATE … WHERE version = leída`.
 * Si esa escritura no toca una fila, otra conexión llegó antes y es un conflicto de versión, nunca una pérdida silenciosa.
 * Lo guardado se normaliza al leerlo: una fila editada a mano con otra forma equivale al libro vacío.
 */
final class ScriptStore {
	/**
	 * Tabla del libro.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Usa la conexión del sitio y su unidad de trabajo.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Unidad de trabajo.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_script_connection' );
		}
		$this->table = $db->prefix . 'bsc_chat_script_books';
	}

	/**
	 * Libro vigente del equipo, sin bloquear. Sin fila, el libro vacío.
	 *
	 * @param int $team Equipo.
	 * @return array<string,mixed>
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function read( int $team ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT book FROM `{$this->table}` WHERE team_id=%s", (string) $team ), ARRAY_A );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'script_read_failed' );
		}
		return PromptCatalog::book( 1 === count( $rows ) ? json_decode( (string) $rows[0]['book'], true ) : null );
	}

	/**
	 * Aplica una operación sobre el libro bajo el bloqueo de su fila y guarda el resultado.
	 *
	 * La operación recibe el libro y devuelve el resultado de `PromptCatalog` (`ok`, `reason`, `problems`, `book`). Se
	 * guarda siempre el libro devuelto: un rechazo también deja su entrada de auditoría. Una operación que no cambia nada
	 * (por ejemplo, un conflicto de versión) no escribe.
	 *
	 * @param int     $team Equipo.
	 * @param int     $actor Persona.
	 * @param int     $at Momento (Unix).
	 * @param Closure $operation `( array $book ): array`.
	 * @phpstan-param Closure(array<string,mixed>):array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>} $operation
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 * @throws OperationRejected Con `version_conflict` si otra conexión guardó antes.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function mutate( int $team, int $actor, int $at, Closure $operation ): array {
		return $this->work->run_or_join(
			function () use ( $team, $actor, $at, $operation ): array {
				$stamp = array( (string) $team, (string) $actor, (string) $at );
				$this->write( $this->db->prepare( "INSERT IGNORE INTO `{$this->table}` (team_id,version,book,updated_by,updated_at) VALUES (%s,'0','{}',%s,%s)", $stamp[0], $stamp[1], $stamp[2] ) );
				$rows = $this->db->get_results( $this->db->prepare( "SELECT book,version FROM `{$this->table}` WHERE team_id=%s FOR UPDATE", $stamp[0] ), ARRAY_A );
				if ( '' !== (string) $this->db->last_error || 1 !== count( $rows ) ) {
					throw new RuntimeException( 'script_read_failed' );
				}
				$before = PromptCatalog::book( json_decode( (string) $rows[0]['book'], true ) );
				$result = $operation( $before );
				if ( $result['book'] === $before ) {
					return $result;
				}
				$encoded = json_encode( $result['book'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( ! is_string( $encoded ) ) {
					throw new RuntimeException( 'script_encode_failed' );
				}
				$changed = $this->write( $this->db->prepare( "UPDATE `{$this->table}` SET book=%s,version=version+1,updated_by=%s,updated_at=%s WHERE team_id=%s AND version=%s", $encoded, $stamp[1], $stamp[2], $stamp[0], (string) $rows[0]['version'] ) );
				if ( 1 !== $changed ) {
					throw new OperationRejected( 'version_conflict' );
				}
				return $result;
			}
		);
	}

	/**
	 * Ejecuta una escritura y falla si la base la rechaza.
	 *
	 * @param string $sql Consulta preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function write( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'script_write_failed' );
		}
		return (int) $result;
	}
}
