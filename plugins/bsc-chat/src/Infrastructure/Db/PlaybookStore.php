<?php
/**
 * Persistencia de las guías de venta: borrador por equipo e intención y versiones publicadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\Playbook;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Consultas preparadas sobre las tablas de la migración 013.
 *
 * Todo cambio toma primero la fila del borrador, así que guardar, publicar y despublicar la misma guía se encolan.
 * La revisión de contenido la aporta quien conecta el almacén (`ApplyPlaybook::review`) y corre dentro de ese
 * bloqueo: lo que se revisa es exactamente lo que se publica. Publicar y despublicar se unen a la transacción de la
 * solicitud si ya hay una (la guardia de las rutas abre una por comando) y abren la propia si no.
 */
final class PlaybookStore {
	/**
	 * Tabla de borradores.
	 *
	 * @var string
	 */
	private string $drafts;

	/**
	 * Tabla de versiones publicadas.
	 *
	 * @var string
	 */
	private string $versions;

	/**
	 * Usa la conexión del sitio, su unidad de trabajo y la revisión de publicación.
	 *
	 * @param wpdb         $db Conexión del sitio.
	 * @param UnitOfWork   $work Unidad de trabajo.
	 * @param Closure      $review Devuelve los problemas de una guía; vacío si se puede publicar.
	 * @param Closure|null $terms Devuelve cuáles de los IDs de término de `product_cat` existen. Sin él no se valida.
	 * @phpstan-param Closure(Playbook):list<array{field:string,code:string,line:int,fragment:string}> $review
	 * @phpstan-param (Closure(list<int>):list<int>)|null $terms
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Closure $review, private readonly ?Closure $terms = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_playbook_connection' );
		}
		$this->drafts   = $db->prefix . 'bsc_chat_playbook_drafts';
		$this->versions = $db->prefix . 'bsc_chat_playbook_versions';
	}

	/**
	 * Borrador de una intención.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @return array{playbook:Playbook,discarded:list<string>,version:int,updated_by:int,updated_at:int}|null
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	public function draft( int $team, string $intent ): ?array {
		self::assert_intent( $intent );
		$rows = $this->db->get_results( $this->db->prepare( "SELECT intent,content,version,updated_by,updated_at FROM `{$this->drafts}` WHERE team_id=%s AND intent=%s", (string) $team, $intent ), ARRAY_A );
		return 1 === count( $rows ) ? self::draft_from( $rows[0] ) : null;
	}

	/**
	 * Guarda el texto en edición si la versión leída sigue siendo la vigente.
	 *
	 * Un borrador puede contener texto que aún no se puede publicar: se corrige antes de publicar.
	 *
	 * @param int               $team Equipo.
	 * @param Playbook          $guide Guía.
	 * @param int               $expected Versión leída; 0 para crear.
	 * @param int               $actor Persona.
	 * @param DateTimeImmutable $at Instante.
	 * @return int Versión nueva.
	 * @throws OperationRejected Con `intent_invalid`, `too_long`, `term_invalid` o `version_conflict`.
	 */
	public function save_draft( int $team, Playbook $guide, int $expected, int $actor, DateTimeImmutable $at ): int {
		self::assert_intent( $guide->intent );
		if ( array() !== $guide->too_long() ) {
			throw new OperationRejected( 'too_long' );
		}
		if ( array() !== $this->missing_terms( $guide ) ) {
			throw new OperationRejected( 'term_invalid' );
		}
		$content = self::encode( $guide );
		if ( $expected < 0 ) {
			throw new OperationRejected( 'version_conflict' );
		}
		$stamp = (string) $at->getTimestamp();
		if ( 0 === $expected ) {
			// INSERT IGNORE: una fila ya creada por otra persona no es un error, es un conflicto de versión.
			$rows = $this->write( $this->db->prepare( "INSERT IGNORE INTO `{$this->drafts}` (team_id,intent,content,version,updated_by,updated_at) VALUES (%s,%s,%s,'1',%s,%s)", (string) $team, $guide->intent, $content, (string) $actor, $stamp ) );
			if ( 1 !== $rows ) {
				throw new OperationRejected( 'version_conflict' );
			}
			return 1;
		}
		$rows = $this->write( $this->db->prepare( "UPDATE `{$this->drafts}` SET content=%s,version=version+1,updated_by=%s,updated_at=%s WHERE team_id=%s AND intent=%s AND version=%s", $content, (string) $actor, $stamp, (string) $team, $guide->intent, (string) $expected ) );
		if ( 1 !== $rows ) {
			throw new OperationRejected( 'version_conflict' );
		}
		return $expected + 1;
	}

	/**
	 * Publica el borrador de la versión indicada, tras revisarlo bajo el bloqueo de su fila.
	 *
	 * Si la revisión lo rechaza no se escribe nada. Si el texto ya es el vigente no se crea otra versión.
	 *
	 * @param int               $team Equipo.
	 * @param string            $intent Intención.
	 * @param int               $expected Versión del borrador que la persona vio y revisó.
	 * @param int               $actor Persona.
	 * @param DateTimeImmutable $at Instante.
	 * @return array{number:int,problems:list<array{field:string,code:string,line:int,fragment:string}>} Número publicado, o 0 con los problemas.
	 * @throws OperationRejected Con `intent_invalid` o `version_conflict`.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function publish( int $team, string $intent, int $expected, int $actor, DateTimeImmutable $at ): array {
		self::assert_intent( $intent );
		return $this->work->run_or_join(
			function () use ( $team, $intent, $expected, $actor, $at ): array {
				$row = $this->locked_draft( $team, $intent );
				if ( null === $row || (int) $row['version'] !== $expected ) {
					throw new OperationRejected( 'version_conflict' );
				}
				// Al publicar se lee sin indulgencia: una pregunta que no es del catálogo se rechaza, no se descarta en silencio.
				$guide = self::playbook_from( $row, false );
				if ( null === $guide ) {
					throw new RuntimeException( 'playbook_row_invalid' );
				}
				$problems = array();
				foreach ( $this->missing_terms( $guide ) as $id ) {
					$problems[] = array(
						'field'    => 'priorities',
						'code'     => 'term',
						'line'     => 0,
						'fragment' => '#' . $id,
					);
				}
				$problems = array_merge( $problems, ( $this->review )( $guide ) );
				if ( array() !== $problems ) {
					return array(
						'number'   => 0,
						'problems' => $problems,
					);
				}
				$live       = $this->live_row( $team, $intent, true );
				$live_guide = null === $live ? null : self::playbook_from( $live );
				if ( null !== $live && null !== $live_guide && $live_guide->same_as( $guide ) ) {
					return array(
						'number'   => (int) $live['number'],
						'problems' => array(),
					);
				}
				$next = (int) $this->db->get_var( $this->db->prepare( "SELECT COALESCE(MAX(`number`),0)+1 FROM `{$this->versions}` WHERE team_id=%s AND intent=%s", (string) $team, $intent ) );
				$this->write( $this->db->prepare( "INSERT INTO `{$this->versions}` (team_id,intent,`number`,content,published_by,published_at) VALUES (%s,%s,%s,%s,%s,%s)", (string) $team, $intent, (string) $next, self::encode( $guide ), (string) $actor, (string) $at->getTimestamp() ) );
				return array(
					'number'   => $next,
					'problems' => array(),
				);
			}
		);
	}

	/**
	 * Retira la versión vigente. Vuelve la anterior que siga sin retirar.
	 *
	 * @param int               $team Equipo.
	 * @param string            $intent Intención.
	 * @param int               $expected Número de la versión vigente que la persona vio.
	 * @param int               $actor Persona.
	 * @param DateTimeImmutable $at Instante.
	 * @return int Número que queda vigente, o 0 si ya no hay guía.
	 * @throws OperationRejected Con `intent_invalid` o `version_conflict`.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function unpublish( int $team, string $intent, int $expected, int $actor, DateTimeImmutable $at ): int {
		self::assert_intent( $intent );
		return $this->work->run_or_join(
			function () use ( $team, $intent, $expected, $actor, $at ): int {
				if ( null === $this->locked_draft( $team, $intent ) ) {
					throw new OperationRejected( 'version_conflict' );
				}
				$live = $this->live_row( $team, $intent, true );
				if ( null === $live || (int) $live['number'] !== $expected ) {
					throw new OperationRejected( 'version_conflict' );
				}
				$this->write( $this->db->prepare( "UPDATE `{$this->versions}` SET retired_at=%s,retired_by=%s WHERE id=%s", (string) $at->getTimestamp(), (string) $actor, (string) $live['id'] ) );
				$next = $this->live_row( $team, $intent, false );
				return null === $next ? 0 : (int) $next['number'];
			}
		);
	}

	/**
	 * Versión vigente de una intención.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @return array{playbook:Playbook,discarded:list<string>,number:int,published_by:int,published_at:int}|null
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	public function live( int $team, string $intent ): ?array {
		self::assert_intent( $intent );
		$row = $this->live_row( $team, $intent, false );
		return null === $row ? null : self::live_from( $row );
	}

	/**
	 * Guía vigente lista para aplicar. Una fila ilegible se lee como ausente.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	public function published( int $team, string $intent ): ?Playbook {
		$live = $this->live( $team, $intent );
		return null === $live ? null : $live['playbook'];
	}

	/**
	 * Una fila por intención permitida con su borrador, su versión vigente y cuántas versiones se publicaron.
	 * Tres consultas en total, sin una por intención.
	 *
	 * @param int $team Equipo.
	 * @return list<array{intent:string,draft:?array{playbook:Playbook,discarded:list<string>,version:int,updated_by:int,updated_at:int},live:?array{playbook:Playbook,discarded:list<string>,number:int,published_by:int,published_at:int},versions:int}>
	 */
	public function overview( int $team ): array {
		$drafts = array();
		foreach ( $this->db->get_results( $this->db->prepare( "SELECT intent,content,version,updated_by,updated_at FROM `{$this->drafts}` WHERE team_id=%s", (string) $team ), ARRAY_A ) as $row ) {
			$drafts[ (string) $row['intent'] ] = self::draft_from( $row );
		}
		$lives = array();
		foreach ( $this->db->get_results( $this->db->prepare( "SELECT id,intent,`number`,content,published_by,published_at FROM `{$this->versions}` WHERE team_id=%s AND retired_at=0 ORDER BY intent,`number` DESC", (string) $team ), ARRAY_A ) as $row ) {
			$lives[ (string) $row['intent'] ] ??= self::live_from( $row );
		}
		$counts = array();
		foreach ( $this->db->get_results( $this->db->prepare( "SELECT intent,COUNT(*) AS total FROM `{$this->versions}` WHERE team_id=%s GROUP BY intent", (string) $team ), ARRAY_A ) as $row ) {
			$counts[ (string) $row['intent'] ] = (int) $row['total'];
		}
		$out = array();
		foreach ( Playbook::INTENTS as $intent ) {
			$out[] = array(
				'intent'   => $intent,
				'draft'    => $drafts[ $intent ] ?? null,
				'live'     => $lives[ $intent ] ?? null,
				'versions' => $counts[ $intent ] ?? 0,
			);
		}
		return $out;
	}

	/**
	 * Versiones publicadas, de la más nueva a la más vieja. La vigente lleva `active`.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{number:int,active:bool,published_by:int,published_at:int,retired_at:int}>
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	public function history( int $team, string $intent, int $limit ): array {
		self::assert_intent( $intent );
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT `number`,published_by,published_at,retired_at FROM `{$this->versions}` WHERE team_id=%s AND intent=%s ORDER BY `number` DESC LIMIT {$limit}", (string) $team, $intent ), ARRAY_A );
		$out   = array();
		$live  = false;
		foreach ( $rows as $row ) {
			$active = ! $live && 0 === (int) $row['retired_at'];
			$live   = $live || $active;
			$out[]  = array(
				'number'       => (int) $row['number'],
				'active'       => $active,
				'published_by' => (int) $row['published_by'],
				'published_at' => (int) $row['published_at'],
				'retired_at'   => (int) $row['retired_at'],
			);
		}
		return $out;
	}

	/**
	 * Lee y bloquea la fila del borrador hasta confirmar o revertir la transacción.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si la lectura falla (por ejemplo, por espera de bloqueo).
	 */
	private function locked_draft( int $team, string $intent ): ?array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT intent,content,version FROM `{$this->drafts}` WHERE team_id=%s AND intent=%s FOR UPDATE", (string) $team, $intent ), ARRAY_A );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'playbook_read_failed' );
		}
		return 1 === count( $rows ) ? $rows[0] : null;
	}

	/**
	 * Fila de la versión vigente: la de mayor número sin retirar.
	 *
	 * @param int    $team Equipo.
	 * @param string $intent Intención.
	 * @param bool   $lock Bloquear la fila hasta el final de la transacción.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si una lectura bloqueante falla.
	 */
	private function live_row( int $team, string $intent, bool $lock ): ?array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,intent,`number`,content,published_by,published_at FROM `{$this->versions}` WHERE team_id=%s AND intent=%s AND retired_at=0 ORDER BY `number` DESC LIMIT 1" . ( $lock ? ' FOR UPDATE' : '' ), (string) $team, $intent ), ARRAY_A );
		if ( $lock && '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'playbook_read_failed' );
		}
		return 1 === count( $rows ) ? $rows[0] : null;
	}

	/**
	 * Guía de una fila, o null si lo guardado no tiene la forma esperada.
	 *
	 * @param array<string,mixed> $row Fila.
	 * @param bool                $lenient Descartar las preguntas que no son del catálogo (lectura para mostrar o aplicar).
	 */
	private static function playbook_from( array $row, bool $lenient = true ): ?Playbook {
		$data = json_decode( (string) ( $row['content'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		try {
			// Lectura indulgente: las preguntas libres de antes de la ronda 5 se descartan (ver `discarded()`).
			return Playbook::from_array( array( 'intent' => (string) $row['intent'] ) + $data, $lenient );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Preguntas libres que se descartaron al leer una fila, para avisarlo en la vista previa.
	 *
	 * @param array<string,mixed> $row Fila.
	 * @return list<string>
	 */
	private static function discarded_from( array $row ): array {
		$data = json_decode( (string) ( $row['content'] ?? '' ), true );
		return is_array( $data ) ? Playbook::discarded( $data ) : array();
	}

	/**
	 * Contenido de una guía tal como se guarda: todo menos la intención, que va en su propia columna.
	 *
	 * @param Playbook $guide Guía.
	 */
	private static function encode( Playbook $guide ): string {
		$data = $guide->to_array();
		unset( $data['intent'] );
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * IDs de término de la guía que no existen en la tienda. Sin lector de términos no se valida.
	 *
	 * @param Playbook $guide Guía.
	 * @return list<int>
	 */
	private function missing_terms( Playbook $guide ): array {
		if ( null === $this->terms || array() === $guide->priorities ) {
			return array();
		}
		$exist = ( $this->terms )( $guide->priorities );
		return array_values( array_diff( $guide->priorities, $exist ) );
	}

	/**
	 * Borrador de una fila.
	 *
	 * @param array<string,mixed> $row Fila.
	 * @return array{playbook:Playbook,discarded:list<string>,version:int,updated_by:int,updated_at:int}|null
	 */
	private static function draft_from( array $row ): ?array {
		$guide = self::playbook_from( $row );
		return null === $guide ? null : array(
			'playbook'   => $guide,
			'discarded'  => self::discarded_from( $row ),
			'version'    => (int) $row['version'],
			'updated_by' => (int) $row['updated_by'],
			'updated_at' => (int) $row['updated_at'],
		);
	}

	/**
	 * Versión publicada de una fila.
	 *
	 * @param array<string,mixed> $row Fila.
	 * @return array{playbook:Playbook,discarded:list<string>,number:int,published_by:int,published_at:int}|null
	 */
	private static function live_from( array $row ): ?array {
		$guide = self::playbook_from( $row );
		return null === $guide ? null : array(
			'playbook'     => $guide,
			'discarded'    => self::discarded_from( $row ),
			'number'       => (int) $row['number'],
			'published_by' => (int) $row['published_by'],
			'published_at' => (int) $row['published_at'],
		);
	}

	/**
	 * Rechaza una intención que no admite guía.
	 *
	 * @param string $intent Valor candidato.
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	private static function assert_intent( string $intent ): void {
		if ( ! Playbook::allows( $intent ) ) {
			throw new OperationRejected( 'intent_invalid' );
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
			throw new RuntimeException( 'playbook_write_failed' );
		}
		return (int) $result;
	}
}
