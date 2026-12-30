<?php
/**
 * Persistencia de niveles de autonomía, historial y desenlaces.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Ports\AutonomyStore as Store;
use BSC\Chat\Ports\ContextMinimizer;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Consultas preparadas sobre las tablas de las migraciones 008 y 015.
 *
 * Además del contrato del puerto, ofrece lo que la pantalla de ADM02 necesita y el puerto no declara: el historial con la
 * versión de cada celda (`ledger`) y los ejemplos recientes ya redactados (`examples`, `remember_example`). No están en
 * el puerto para no obligar a otros implementadores (por ejemplo, el doble en memoria de ADM02) a ofrecerlos.
 */
final class AutonomyStore implements Store {
	/** Ejemplos que se conservan por intención y canal. */
	public const EXAMPLES_KEPT = 3;

	/** Largo máximo de un ejemplo guardado, en caracteres. */
	public const EXAMPLE_LENGTH = 280;

	/**
	 * Prefijo de las tablas del sitio.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Usa la conexión del sitio y su unidad de trabajo.
	 *
	 * @param wpdb                  $db Conexión del sitio.
	 * @param UnitOfWork            $work Unidad de trabajo.
	 * @param ContextMinimizer|null $minimizer Redacta el texto de un ejemplo antes de guardarlo. Sin él no se guarda ninguno.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly ?ContextMinimizer $minimizer = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_autonomy_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Nivel guardado para la intención y el canal. Un valor inválido en la base se lee como ausente.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si la intención o el canal no tienen el formato permitido.
	 */
	public function level( string $intent, string $channel ): ?AutonomyLevel {
		self::assert_scope( $intent, $channel );
		$table = $this->prefix . 'autonomy_levels';
		$value = $this->db->get_var( $this->db->prepare( "SELECT level FROM `{$table}` WHERE intent=%s AND channel=%s", $intent, $channel ) );
		return null === $value ? null : AutonomyLevel::tryFrom( (string) $value );
	}

	/**
	 * Bloquea la fila de la intención y el canal hasta confirmar o revertir la transacción y devuelve su nivel.
	 *
	 * Crea la fila en sugerencia si falta. `ON DUPLICATE KEY UPDATE` toma el bloqueo exclusivo tanto al insertar
	 * como con la fila ya existente, así que dos conexiones se encolan sin tomar antes un bloqueo compartido
	 * que luego deba ampliarse (esa ampliación es la que interbloquea). Un nivel inválido se lee como sugerencia.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $at Instante, solo para la fila inicial.
	 * @throws OperationRejected Si la intención o el canal no tienen el formato permitido.
	 * @throws RuntimeException Si falla una escritura.
	 */
	public function lock( string $intent, string $channel, DateTimeImmutable $at ): AutonomyLevel {
		self::assert_scope( $intent, $channel );
		$levels = $this->prefix . 'autonomy_levels';
		$this->write( $this->db->prepare( "INSERT INTO `{$levels}` (intent,channel,level,changed_by,changed_at) VALUES (%s,%s,%s,'0',%s) ON DUPLICATE KEY UPDATE intent=intent", $intent, $channel, AutonomyLevel::Suggest->value, $this->stamp( $at ) ) );
		$current = $this->db->get_var( $this->db->prepare( "SELECT level FROM `{$levels}` WHERE intent=%s AND channel=%s FOR UPDATE", $intent, $channel ) );
		return AutonomyLevel::tryFrom( (string) $current ) ?? AutonomyLevel::Suggest;
	}

	/**
	 * Cambia el nivel bajo bloqueo de fila y escribe el historial en la misma transacción.
	 *
	 * Un cambio ya aplicado por otra conexión no es una excepción: devuelve false y no escribe nada,
	 * de modo que no marca como solo-reversión la transacción del llamador.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param AutonomyLevel     $from Nivel esperado.
	 * @param AutonomyLevel     $to Nivel nuevo.
	 * @param int               $actor Responsable, 0 para el sistema.
	 * @param string            $reason Motivo.
	 * @param DateTimeImmutable $at Instante.
	 * @return bool True si lo cambió, false si el nivel ya no era el esperado.
	 * @throws OperationRejected Si la intención o el canal no tienen el formato permitido.
	 * @throws RuntimeException Si falla una escritura.
	 */
	public function set_level( string $intent, string $channel, AutonomyLevel $from, AutonomyLevel $to, int $actor, string $reason, DateTimeImmutable $at ): bool {
		$levels  = $this->prefix . 'autonomy_levels';
		$changes = $this->prefix . 'autonomy_changes';
		return $this->work->run_or_join(
			function () use ( $levels, $changes, $intent, $channel, $from, $to, $actor, $reason, $at ): bool {
				if ( $from !== $this->lock( $intent, $channel, $at ) ) {
					return false;
				}
				$stamp = $this->stamp( $at );
				$this->write( $this->db->prepare( "UPDATE `{$levels}` SET level=%s, changed_by=%s, changed_at=%s WHERE intent=%s AND channel=%s", $to->value, (string) $actor, $stamp, $intent, $channel ) );
				$this->write( $this->db->prepare( "INSERT INTO `{$changes}` (intent,channel,from_level,to_level,reason,actor_id,changed_at) VALUES (%s,%s,%s,%s,%s,%s,%s)", $intent, $channel, $from->value, $to->value, $reason, (string) $actor, $stamp ) );
				return true;
			}
		);
	}

	/**
	 * Instante de la última bajada automática si es el cambio más reciente de la intención y el canal.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si la intención o el canal no tienen el formato permitido.
	 */
	public function last_auto_demotion( string $intent, string $channel ): ?DateTimeImmutable {
		self::assert_scope( $intent, $channel );
		$table = $this->prefix . 'autonomy_changes';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT actor_id,to_level,changed_at FROM `{$table}` WHERE intent=%s AND channel=%s ORDER BY id DESC LIMIT 1 LOCK IN SHARE MODE", $intent, $channel ), ARRAY_A );
		if ( 1 !== count( $rows ) || '0' !== (string) $rows[0]['actor_id'] || AutonomyLevel::Suggest->value !== (string) $rows[0]['to_level'] ) {
			return null;
		}
		return new DateTimeImmutable( (string) $rows[0]['changed_at'], new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Registra la sugerencia pendiente.
	 *
	 * @param string            $id Identificador estable.
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $at Instante.
	 * @throws OperationRejected Si la intención o el canal no tienen el formato permitido o el identificador no es un hash SHA-256 en hexadecimal.
	 */
	public function track( string $id, string $intent, string $channel, DateTimeImmutable $at ): void {
		self::assert_scope( $intent, $channel );
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $id ) ) {
			throw new OperationRejected( 'unknown_suggestion' );
		}
		$table = $this->prefix . 'autonomy_outcomes';
		$this->write( $this->db->prepare( "INSERT IGNORE INTO `{$table}` (suggestion_id,intent,channel,outcome,created_at) VALUES (%s,%s,%s,'pending',%s)", $id, $intent, $channel, $this->stamp( $at ) ) );
	}

	/**
	 * Fija el desenlace una sola vez. Bloquea antes la fila de nivel de su intención y canal: dentro de una
	 * transacción el bloqueo dura hasta confirmarla, y fuera de una equivale a un solo `UPDATE`.
	 *
	 * @param string            $id Identificador de la sugerencia.
	 * @param string            $outcome Desenlace.
	 * @param DateTimeImmutable $at Instante.
	 * @return array{intent:string,channel:string,applied:bool}|null
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function decide( string $id, string $outcome, DateTimeImmutable $at ): ?array {
		$table = $this->prefix . 'autonomy_outcomes';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT intent,channel FROM `{$table}` WHERE suggestion_id=%s", $id ), ARRAY_A );
		if ( 1 !== count( $rows ) ) {
			return null;
		}
		$intent  = (string) $rows[0]['intent'];
		$channel = (string) $rows[0]['channel'];
		// La intención y el canal no cambian. Se bloquea su fila antes de escribir para que cada desenlace
		// y su revisión posterior se serialicen con los de las demás conexiones.
		$this->lock( $intent, $channel, $at );
		$changed = $this->write( $this->db->prepare( "UPDATE `{$table}` SET outcome=%s, decided_at=%s WHERE suggestion_id=%s AND outcome='pending'", $outcome, $this->stamp( $at ), $id ) );
		return array(
			'intent'  => $intent,
			'channel' => $channel,
			'applied' => $changed > 0,
		);
	}

	/**
	 * Cuenta desenlaces decididos desde el instante dado. Es una lectura con bloqueo: ve lo último confirmado
	 * aunque la transacción ya tenga una instantánea, así que una revisión tras el bloqueo de nivel no queda ciega.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $since Inicio de la ventana.
	 * @return array{accepted:int,edited:int,discarded:int}
	 */
	public function stats( string $intent, string $channel, DateTimeImmutable $since ): array {
		self::assert_scope( $intent, $channel );
		$table = $this->prefix . 'autonomy_outcomes';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT outcome, COUNT(*) AS total FROM `{$table}` WHERE intent=%s AND channel=%s AND outcome<>'pending' AND decided_at>=%s GROUP BY outcome LOCK IN SHARE MODE", $intent, $channel, $this->stamp( $since ) ), ARRAY_A );
		$out   = array(
			'accepted'  => 0,
			'edited'    => 0,
			'discarded' => 0,
		);
		foreach ( $rows as $row ) {
			if ( isset( $out[ $row['outcome'] ] ) ) {
				$out[ $row['outcome'] ] = (int) $row['total'];
			}
		}
		return $out;
	}

	/**
	 * Últimos desenlaces decididos.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @param int    $limit Máximo de filas.
	 * @return list<string>
	 */
	public function recent( string $intent, string $channel, int $limit ): array {
		self::assert_scope( $intent, $channel );
		$table = $this->prefix . 'autonomy_outcomes';
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT outcome FROM `{$table}` WHERE intent=%s AND channel=%s AND outcome<>'pending' ORDER BY decided_at DESC, id DESC LIMIT {$limit} LOCK IN SHARE MODE", $intent, $channel ), ARRAY_A );
		return array_values( array_map( static fn( array $row ): string => (string) $row['outcome'], $rows ) );
	}

	/**
	 * Historial reciente de cambios y número de cambios de cada celda (su versión).
	 *
	 * @param int           $limit Máximo de cambios, el más reciente primero.
	 * @param callable|null $names Nombre de una persona por su ID, o null: (int) => ?string. El ID 0 es el sistema.
	 * @phpstan-param (callable(int):?string)|null $names
	 * @return array{versions:array<string,int>,changes:list<array{intent:string,channel:string,from:string,to:string,reason:string,actor_name:?string,at:string}>}
	 * @throws RuntimeException Si falla una lectura.
	 */
	public function ledger( int $limit, ?callable $names = null ): array {
		$table    = $this->prefix . 'autonomy_changes';
		$limit    = max( 1, min( 100, $limit ) );
		$versions = array();
		$totals   = $this->db->get_results( "SELECT intent,channel,COUNT(*) AS total FROM `{$table}` GROUP BY intent,channel", ARRAY_A );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'autonomy_read_failed' );
		}
		foreach ( $totals as $row ) {
			$versions[ $row['intent'] . ':' . $row['channel'] ] = (int) $row['total'];
		}
		$rows = $this->db->get_results( "SELECT intent,channel,from_level,to_level,reason,actor_id,changed_at FROM `{$table}` ORDER BY id DESC LIMIT {$limit}", ARRAY_A );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'autonomy_read_failed' );
		}
		$changes = array();
		foreach ( $rows as $row ) {
			$actor     = (int) $row['actor_id'];
			$changes[] = array(
				'intent'     => (string) $row['intent'],
				'channel'    => (string) $row['channel'],
				'from'       => (string) $row['from_level'],
				'to'         => (string) $row['to_level'],
				'reason'     => (string) $row['reason'],
				'actor_name' => $actor > 0 && null !== $names ? $names( $actor ) : null,
				'at'         => self::iso( (string) $row['changed_at'] ),
			);
		}
		return array(
			'versions' => $versions,
			'changes'  => $changes,
		);
	}

	/**
	 * Ejemplos recientes de sugerencias aceptadas, el más reciente primero. El texto ya viene redactado.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @param int    $limit Máximo de ejemplos.
	 * @return list<array{text:string,outcome:string,at:string}>
	 * @throws RuntimeException Si falla la lectura, o si la intención o el canal no tienen el formato permitido (`OperationRejected`).
	 */
	public function examples( string $intent, string $channel, int $limit ): array {
		self::assert_scope( $intent, $channel );
		$table = $this->prefix . 'autonomy_examples';
		$limit = max( 1, min( 10, $limit ) );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT body,outcome,created_at FROM `{$table}` WHERE intent=%s AND channel=%s ORDER BY id DESC LIMIT {$limit}", $intent, $channel ), ARRAY_A );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'autonomy_read_failed' );
		}
		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'text'    => (string) $row['body'],
					'outcome' => (string) $row['outcome'],
					'at'      => self::iso( (string) $row['created_at'] ),
				),
				$rows
			)
		);
	}

	/**
	 * Guarda el texto de una sugerencia que la asesora aceptó, como ejemplo para revisar antes de subir de nivel.
	 *
	 * Nunca se guarda texto sin redactar: pasa por `ContextMinimizer::minimize()` y solo se conserva si queda algo más
	 * que marcas. Un texto que trata salud, medicación, embarazo o menores no se guarda. Sin minimizador no se guarda
	 * nada. Solo una sugerencia ya decidida como aceptada puede ser ejemplo. Repetirla no duplica. De cada intención y
	 * canal se conservan los tres más recientes.
	 *
	 * @param string            $suggestion_id Identificador de `AutonomyPolicy::suggestion_id()`.
	 * @param string            $text Texto de la sugerencia, tal como la vio la asesora.
	 * @param DateTimeImmutable $at Instante.
	 * @return bool True si quedó guardado; false si no era elegible o ya estaba.
	 * @throws RuntimeException Si falla una escritura.
	 */
	public function remember_example( string $suggestion_id, #[\SensitiveParameter] string $text, DateTimeImmutable $at ): bool {
		if ( null === $this->minimizer || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $suggestion_id ) ) {
			return false;
		}
		$outcomes = $this->prefix . 'autonomy_outcomes';
		$rows     = $this->db->get_results( $this->db->prepare( "SELECT intent,channel FROM `{$outcomes}` WHERE suggestion_id=%s AND outcome='accepted'", $suggestion_id ), ARRAY_A );
		if ( 1 !== count( $rows ) || $this->minimizer->is_sensitive( $text ) ) {
			return false;
		}
		$clean = mb_substr( $this->minimizer->minimize( $text ), 0, self::EXAMPLE_LENGTH, 'UTF-8' );
		if ( ! $this->minimizer->has_content( $clean ) ) {
			return false;
		}
		$intent   = (string) $rows[0]['intent'];
		$channel  = (string) $rows[0]['channel'];
		$examples = $this->prefix . 'autonomy_examples';
		return $this->work->run_or_join(
			function () use ( $examples, $suggestion_id, $intent, $channel, $clean, $at ): bool {
				$added = $this->write( $this->db->prepare( "INSERT IGNORE INTO `{$examples}` (suggestion_id,intent,channel,outcome,body,created_at) VALUES (%s,%s,%s,'accepted',%s,%s)", $suggestion_id, $intent, $channel, $clean, $this->stamp( $at ) ) );
				if ( $added < 1 ) {
					return false;
				}
				$keep = self::EXAMPLES_KEPT;
				$this->write( $this->db->prepare( "DELETE FROM `{$examples}` WHERE intent=%s AND channel=%s AND id NOT IN (SELECT id FROM (SELECT id FROM `{$examples}` WHERE intent=%s AND channel=%s ORDER BY id DESC LIMIT {$keep}) AS kept)", $intent, $channel, $intent, $channel ) );
				return true;
			}
		);
	}

	/**
	 * Instante UTC de una columna DATETIME como texto ISO 8601.
	 *
	 * @param string $stamp Valor de la columna.
	 */
	private static function iso( string $stamp ): string {
		try {
			return ( new DateTimeImmutable( $stamp, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception ) {
			return '';
		}
	}

	/**
	 * Rechaza una intención o un canal que no cabría en las columnas, en lugar de truncarlos.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si alguno no tiene el formato permitido.
	 */
	private static function assert_scope( string $intent, string $channel ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z_]{0,31}$/D', $intent ) ) {
			throw new OperationRejected( 'unknown_intent' );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,11}$/D', $channel ) ) {
			throw new OperationRejected( 'invalid_channel' );
		}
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
			throw new RuntimeException( 'autonomy_write_failed' );
		}
		return (int) $result;
	}

	/**
	 * Formato UTC de DATETIME(6).
	 *
	 * @param DateTimeImmutable $at Instante.
	 */
	private function stamp( DateTimeImmutable $at ): string {
		return $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}
}
