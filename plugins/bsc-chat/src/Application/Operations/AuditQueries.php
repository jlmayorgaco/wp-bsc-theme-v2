<?php
/**
 * Registro de auditoría legible y privacidad de una clienta desde la interfaz (ADM13).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Lee el registro de cambios y orquesta la exportación y el borrado de una clienta.
 *
 * La exportación y el borrado no se reimplementan: se delegan en `Retention` (OPS02), que ya reparte el trabajo entre
 * el almacén de mensajes, el perfil de piel y la sombra (ADM19). Aquí solo se añade lo que pide una interfaz:
 * permiso, confirmación, huella de versión, idempotencia, expiración y auditoría.
 *
 * Qué se decide y por qué:
 * - La lista es de solo lectura y proyecta una lista cerrada de campos. Nunca devuelve el motivo crudo: los
 *   identificadores de clienta que algunos motivos antiguos llevan (`c12.skin`) salen como `c#`.
 * - Cada operación de privacidad deja primero su fila en la auditoría, confirmada en su propia transacción, y solo
 *   después toca los datos. Si la auditoría no se puede escribir, no se lee ni se borra nada.
 * - La auditoría no guarda el correo ni el nombre de la clienta: solo quién, cuándo, qué y un identificador de la
 *   solicitud (`ref`) que une sus filas.
 * - La clave de idempotencia se resuelve con la propia auditoría: una segunda fila `erase.requested` con el mismo
 *   identificador de solicitud se descubre bajo el bloqueo del equipo y se revierte.
 * - La exportación vive en una bóveda temporal, expira, se entrega una sola vez y se borra. Esta clase no tiene
 *   ninguna dependencia de canales, colas ni correo: no puede enviarla por el chat.
 * - La versión del borrado es una huella de los **identificadores** de los elementos (y su número), no de su contenido:
 *   un texto editado con el mismo identificador no la cambia. Se calcula en una sola pasada, sin guardar los datos, y
 *   para una clienta con más de `SNAPSHOT_PAGES` páginas cubre las primeras y se marca `truncated`. El borrado trabaja
 *   por lotes de identidades y no depende de ese tope: ninguna clienta queda imposible de borrar.
 * - La clave de borrado queda ligada a la carga: el motivo de `erase.requested` lleva una huella HMAC (`$fingerprint`)
 *   del correo normalizado y de la versión. La misma clave con otra carga responde `idempotency_mismatch`.
 *
 * Contrato obligatorio de la bóveda (`$vault`), que debe cumplir la implementación de producción:
 * - `put( token, team, actor, payload, expires_unix )`: guarda. El contenido se cifra con `Encryption` (nunca en claro) y
 *   vive fuera de la raíz web (o en una tabla propia), ligado a equipo y persona.
 * - `take( token, team, actor, now_unix ): ?string`: **atómico**. Devuelve el contenido y lo borra solo si esa
 *   llamada afectó exactamente una fila; con dos descargas simultáneas solo una lo recibe. Devuelve null si falta, venció,
 *   ya se tomó o es de otra persona (y en ese caso no lo borra).
 * - `purge( now_unix ): int`: borra lo vencido. Debe colgar de `periodic()` y llamar a `purge_expired()`.
 *
 * No debe ejecutarse dentro de `RequestGuard::command()`: esa guardia abre una transacción que impediría confirmar la
 * auditoría antes de borrar.
 */
final class AuditQueries {
	/** Filas por página por defecto. */
	public const PAGE = 50;

	/** Máximo de filas por página. */
	public const MAX_PAGE = 100;

	/** Vigencia de una exportación, en segundos. */
	public const EXPORT_TTL = 900;

	/** Páginas de exportación que se leen como máximo (PAGE_SIZE de OPS02 cada una). */
	public const MAX_EXPORT_PAGES = 200;

	/** Páginas que recorre la revisión para la huella de versión (la exportación usa `MAX_EXPORT_PAGES`). */
	public const SNAPSHOT_PAGES = 1000;

	/** Vueltas de borrado como máximo, de un lote de identidades cada una. */
	public const MAX_ERASE_BATCHES = 20;

	/** Entidad de las filas de auditoría de privacidad. */
	public const ENTITY = 'privacy';

	/** Primera palabra del texto que se escribe para confirmar el borrado. */
	public const CONFIRM_WORD = 'BORRAR';

	/** Capacidad que habilita exportar y borrar. */
	public const PRIVACY = 'bsc_chat_privacy';

	/** Capacidades que habilitan leer el registro. */
	public const READ = array( 'bsc_chat_configure', 'bsc_chat_privacy' );

	/** Motivo base de la solicitud de borrado; el real lleva detrás un punto y la huella de la carga. */
	private const REQUESTED = 'erase.requested';

	/** Aviso fijo que acompaña a un borrado. */
	public const KEPT = 'Se conservan bajas y referencias contables.';

	/**
	 * Búsqueda en la tabla de cambios del equipo, con la misma conexión que `UnitOfWork`.
	 *
	 * @var Closure(int, array<string,mixed>, ?int, int): list<array<string,mixed>>
	 */
	private readonly Closure $search;

	/**
	 * Bóveda temporal de exportaciones.
	 *
	 * @var array{put:Closure(string,int,int,string,int):void,take:Closure(string,int,int,int):?string,purge:Closure(int):int}
	 */
	private readonly array $vault;

	/**
	 * Huella HMAC con la clave del sitio: `fn( string $data ): string` en hexadecimal (32 caracteres o más).
	 *
	 * @var Closure(string): string
	 */
	private readonly Closure $fingerprint;

	/**
	 * Nombre visible de una persona del equipo, o null si no se conoce.
	 *
	 * @var Closure(list<int>): array<int,string>
	 */
	private readonly Closure $names;

	/**
	 * Recibe los puertos y los lectores propios del sitio.
	 *
	 * @param AuditStore    $audit Escritura de referencias de cambio.
	 * @param UnitOfWork    $work Transacciones cortas, una por fila de auditoría.
	 * @param Retention     $retention Exportación y borrado de OPS02.
	 * @param Clock         $clock Reloj UTC.
	 * @param callable      $search `fn( int $team, array $filter, ?int $before, int $limit ): list<row>`. Filas con change_id, entity, ref_id, version, actor_id, reason y recorded_at. Filtros: actor, entity y action (valor exacto o prefijo hasta un punto), ref, from y to (UTC `Y-m-d H:i:s`, to excluido). Más nuevas primero.
	 * @param array         $vault Bóveda temporal con el contrato de la clase: `put`, `take` (atómico) y `purge`.
	 * @phpstan-param array{put:callable,take:callable,purge:callable} $vault
	 * @param callable      $fingerprint Huella HMAC con clave: `fn( string $data ): string` en hexadecimal.
	 * @param callable|null $names `fn( list<int> $ids ): array<int,string>`. Opcional.
	 * @throws InvalidArgumentException Si la bóveda no tiene las tres operaciones.
	 */
	public function __construct(
		private readonly AuditStore $audit,
		private readonly UnitOfWork $work,
		private readonly Retention $retention,
		private readonly Clock $clock,
		callable $search,
		array $vault,
		callable $fingerprint,
		?callable $names = null
	) {
		foreach ( array( 'put', 'take', 'purge' ) as $operation ) {
			if ( ! isset( $vault[ $operation ] ) || ! is_callable( $vault[ $operation ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
		}
		$this->search      = Closure::fromCallable( $search );
		$this->vault       = array(
			'put'   => Closure::fromCallable( $vault['put'] ),
			'take'  => Closure::fromCallable( $vault['take'] ),
			'purge' => Closure::fromCallable( $vault['purge'] ),
		);
		$this->fingerprint = Closure::fromCallable( $fingerprint );
		$this->names       = null === $names ? static fn(): array => array() : Closure::fromCallable( $names );
	}

	/**
	 * Lista el registro de cambios, de lo más nuevo a lo más viejo.
	 *
	 * @param Actor               $actor Persona autenticada, con las capacidades verificadas por el adaptador.
	 * @param array<string,mixed> $query Filtros: actor, entity, action, from, to, cursor y limit.
	 * @return array{items:list<array{id:int,at:string,actor:array{id:?int,name:?string},entity:string,action:string,ref:?string,version:int}>,next_cursor:?string,limit:int,privacy:bool}
	 * @throws OperationRejected Con `forbidden` o `invalid_request`.
	 */
	public function list( Actor $actor, array $query ): array {
		if ( array() === array_intersect( self::READ, $actor->capabilities ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$unknown = array_diff( array_keys( $query ), array( 'actor', 'entity', 'action', 'from', 'to', 'cursor', 'limit' ) );
		if ( array() !== $unknown ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$limit  = self::number( $query['limit'] ?? self::PAGE, 1, self::MAX_PAGE );
		$before = isset( $query['cursor'] ) && '' !== $query['cursor'] ? self::number( $query['cursor'], 1, PHP_INT_MAX ) : null;
		$filter = array(
			'actor'  => isset( $query['actor'] ) && '' !== $query['actor'] ? self::number( $query['actor'], 1, 4294967295 ) : null,
			'entity' => self::code( $query['entity'] ?? null, 32 ),
			'action' => self::action_filter( $query['action'] ?? null ),
			'ref'    => null,
			'from'   => self::instant( $query['from'] ?? null ),
			'to'     => self::instant( $query['to'] ?? null ),
		);
		if ( null !== $filter['from'] && null !== $filter['to'] && $filter['from'] >= $filter['to'] ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$rows = $this->find( $actor->team_id, $filter, $before, $limit + 1 );
		$more = count( $rows ) > $limit;
		$rows = array_slice( array_values( $rows ), 0, $limit );
		$ids  = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['actor_id'] ) && null !== $row['actor_id'] ) {
				$ids[ (int) $row['actor_id'] ] = true;
			}
		}
		$names = array();
		if ( array() !== $ids ) {
			try {
				$names = ( $this->names )( array_keys( $ids ) );
			} catch ( Throwable ) {
				// Sin nombre la fila sigue siendo legible: se muestra el número de persona.
				$names = array();
			}
		}
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::item( $row, $names );
		}
		$last = array() === $rows ? null : (int) $rows[ count( $rows ) - 1 ]['change_id'];
		return array(
			'items'       => $items,
			'next_cursor' => $more && null !== $last ? (string) $last : null,
			'limit'       => $limit,
			'privacy'     => in_array( self::PRIVACY, $actor->capabilities, true ),
		);
	}

	/**
	 * Resume qué datos hay de una clienta sin mostrarlos y entrega la versión que exige el borrado.
	 *
	 * @param Actor  $actor Persona con `bsc_chat_privacy`.
	 * @param string $email Correo de la clienta.
	 * @return array{found:bool,total:int,truncated:bool,counts:list<array{label:string,count:int}>,version:string}
	 * @throws OperationRejected Con `forbidden` o `invalid_request`.
	 */
	public function review( Actor $actor, string $email ): array {
		$this->require_privacy( $actor );
		$email = self::email( $email );
		$this->record( $actor, 'review.requested', self::uuid() );
		$view = $this->snapshot( $email );
		return array(
			'found'     => $view['total'] > 0,
			'total'     => $view['total'],
			'truncated' => $view['truncated'],
			'counts'    => $view['counts'],
			'version'   => $view['version'],
		);
	}

	/**
	 * Prepara la exportación de una clienta en la bóveda temporal.
	 *
	 * @param Actor  $actor Persona con `bsc_chat_privacy`.
	 * @param string $email Correo de la clienta.
	 * @return array{export_id:string,expires_at:string,rows:int}
	 * @throws Throwable Con `OperationRejected` (`forbidden`, `invalid_request`, `export_too_large`) o si la auditoría no puede escribir; en ese caso la copia temporal se borra antes de propagarlo.
	 */
	public function export( Actor $actor, string $email ): array {
		$this->require_privacy( $actor );
		$email = self::email( $email );
		$ref   = self::uuid();
		$this->record( $actor, 'export.requested', $ref );
		$rows    = $this->collect( $email );
		$now     = $this->clock->now();
		$expires = $now->modify( '+' . self::EXPORT_TTL . ' seconds' );
		$id      = bin2hex( random_bytes( 16 ) );
		( $this->vault['put'] )(
			$id,
			$actor->team_id,
			$actor->id,
			json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Application no depende de WordPress.
				array(
					'team'    => $actor->team_id,
					'actor'   => $actor->id,
					'expires' => $expires->getTimestamp(),
					'ref'     => $ref,
					'rows'    => $rows,
				),
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
			),
			$expires->getTimestamp()
		);
		try {
			$this->record( $actor, 'export.ready', $ref );
		} catch ( Throwable $error ) {
			// Sin fila de auditoría no queda copia: se toma y se descarta.
			( $this->vault['take'] )( $id, $actor->team_id, $actor->id, $now->getTimestamp() );
			throw $error;
		}
		return array(
			'export_id'  => $id,
			'expires_at' => $expires->format( 'Y-m-d\TH:i:s\Z' ),
			'rows'       => count( $rows ),
		);
	}

	/**
	 * Entrega la exportación una sola vez y la borra.
	 *
	 * @param Actor  $actor Persona que la pidió.
	 * @param string $export_id Identificador de 32 caracteres hexadecimales.
	 * @return array{generated_for:int,expires_at:string,rows:list<array{id:string,label:string,value:string}>}
	 * @throws OperationRejected Con `forbidden`, `invalid_request` o `export_expired`.
	 */
	public function download( Actor $actor, string $export_id ): array {
		$this->require_privacy( $actor );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $export_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$now     = $this->clock->now()->getTimestamp();
		$payload = ( $this->vault['take'] )( $export_id, $actor->team_id, $actor->id, $now );
		$data    = is_string( $payload ) ? json_decode( $payload, true ) : null;
		if ( ! is_array( $data ) || ! is_int( $data['expires'] ?? null ) || $data['expires'] <= $now
			|| ! is_array( $data['rows'] ?? null ) || ! is_string( $data['ref'] ?? null ) ) {
			// Faltaba, venció, ya se tomó o es de otra persona. Si llegó algo ilegible o vencido, `take` ya lo consumió.
			throw new OperationRejected( 'export_expired' );
		}
		// `take` es atómico: solo quien lo recibe llega aquí. El acceso se registra antes de entregar; si no se puede,
		// no se entrega nada (la copia ya se consumió y se vuelve a exportar).
		$this->record( $actor, 'export.downloaded', $data['ref'] );
		return array(
			'generated_for' => $actor->id,
			'expires_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $data['expires'] ),
			'rows'          => $data['rows'],
		);
	}

	/**
	 * Borra las exportaciones vencidas.
	 *
	 * @return int Exportaciones borradas.
	 */
	public function purge_expired(): int {
		return (int) ( $this->vault['purge'] )( $this->clock->now()->getTimestamp() );
	}

	/**
	 * Borra los datos de una clienta con doble confirmación.
	 *
	 * Termina en `done` solo si el último lote no llenó la página. Si se agotan `MAX_ERASE_BATCHES` vueltas con la última
	 * llena, queda `erase.partial` y se devuelve `partial`: se repite con una clave nueva (tras revisar de nuevo) hasta
	 * que termine.
	 *
	 * @param Actor  $actor Persona con `bsc_chat_privacy`.
	 * @param string $email Correo de la clienta.
	 * @param string $confirmation Texto escrito: `BORRAR` y el correo.
	 * @param string $version Versión que devolvió `review`: si los datos cambiaron, se rechaza.
	 * @param string $key Idempotency-Key, un UUID.
	 * @return array{state:string,removed:int,replayed:bool,note:string}
	 * @throws OperationRejected Con `forbidden`, `invalid_request`, `confirmation_mismatch`, `version_conflict`, `idempotency_mismatch` o `request_unfinished`.
	 * @throws RuntimeException Con `erase_failed` si el borrado falló después de auditarse, `audit_unavailable` si no se pudo comprobar la unicidad o `resource_lock_timeout` si otro proceso tiene el bloqueo del equipo.
	 */
	public function erase( Actor $actor, string $email, string $confirmation, string $version, string $key ): array {
		$this->require_privacy( $actor );
		$email = self::email( $email );
		if ( 1 !== preg_match( '/^[a-f0-9]{16}$/D', $version ) || 1 !== preg_match( '/^[a-f0-9-]{36}$/D', strtolower( $key ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$typed = trim( $confirmation );
		if ( ! str_starts_with( $typed, self::CONFIRM_WORD . ' ' ) || strtolower( $typed ) !== strtolower( self::CONFIRM_WORD . ' ' . $email ) ) {
			throw new OperationRejected( 'confirmation_mismatch' );
		}
		// La solicitud la identifica la clave; la carga (correo y versión) va en el motivo como huella con clave.
		$ref     = self::uuid( hash( 'sha256', $actor->team_id . '|' . $actor->id . '|' . strtolower( $key ) ) );
		$payload = substr( ( $this->fingerprint )( 'erase|' . strtolower( $email ) . '|' . $version ), 0, 16 );
		if ( 1 !== preg_match( '/^[a-f0-9]{16}$/D', $payload ) ) {
			throw new RuntimeException( 'invalid_fingerprint' );
		}
		try {
			$this->work->run(
				function () use ( $actor, $ref, $payload ): void {
					$this->append( $actor, self::REQUESTED . '.' . $payload, $ref );
					// Con el bloqueo del equipo tomado por `append`, cualquier fila previa ya está confirmada y es visible.
					// Si la búsqueda falla, `find` lanza y la fila se revierte: sin unicidad comprobada no se borra.
					$rows = $this->find( $actor->team_id, self::only_ref( $ref ), null, 20 );
					if ( count( array_filter( $rows, static fn( array $row ): bool => str_starts_with( (string) ( $row['reason'] ?? '' ), self::REQUESTED ) ) ) > 1 ) {
						throw new OperationRejected( 'duplicate_request' );
					}
				}
			);
		} catch ( OperationRejected $error ) {
			if ( 'duplicate_request' !== $error->reason ) {
				throw $error;
			}
			return $this->replay( $actor, $ref, $payload );
		}
		try {
			$current = $this->snapshot( $email );
			if ( ! hash_equals( $current['version'], $version ) ) {
				$this->record( $actor, 'erase.conflict', $ref );
				throw new OperationRejected( 'version_conflict' );
			}
			$removed = 0;
			$full    = false;
			for ( $batch = 0; $batch < self::MAX_ERASE_BATCHES; ++$batch ) {
				$count    = $this->retention->erase( $email );
				$removed += $count;
				$full     = $count >= Retention::PAGE_SIZE;
				if ( ! $full ) {
					break;
				}
			}
		} catch ( OperationRejected $error ) {
			throw $error;
		} catch ( Throwable ) {
			$this->record( $actor, 'erase.failed', $ref );
			throw new RuntimeException( 'erase_failed' );
		}
		$this->record( $actor, $full ? 'erase.partial' : 'erase.done', $ref );
		return array(
			'state'    => $full ? 'partial' : 'done',
			'removed'  => $removed,
			'replayed' => false,
			'note'     => self::KEPT,
		);
	}

	/**
	 * Resuelve una repetición de la misma clave: el mismo resultado si la carga coincide, un error si no.
	 *
	 * @param Actor  $actor Persona que repite.
	 * @param string $ref Identificador de la solicitud.
	 * @param string $payload Huella de la carga actual.
	 * @return array{state:string,removed:int,replayed:bool,note:string}
	 * @throws OperationRejected Con `idempotency_mismatch` o `request_unfinished`.
	 */
	private function replay( Actor $actor, string $ref, string $payload ): array {
		$seen  = array_column( $this->find( $actor->team_id, self::only_ref( $ref ), null, 20 ), 'reason' );
		$first = '';
		foreach ( $seen as $reason ) {
			if ( str_starts_with( (string) $reason, self::REQUESTED . '.' ) ) {
				$first = substr( (string) $reason, strlen( self::REQUESTED ) + 1 );
			}
		}
		if ( ! hash_equals( $first, $payload ) ) {
			throw new OperationRejected( 'idempotency_mismatch' );
		}
		foreach ( array(
			'erase.done'    => 'done',
			'erase.partial' => 'partial',
		) as $reason => $state ) {
			if ( in_array( $reason, $seen, true ) ) {
				return array(
					'state'    => $state,
					'removed'  => 0,
					'replayed' => true,
					'note'     => self::KEPT,
				);
			}
		}
		throw new OperationRejected( 'request_unfinished' );
	}

	/**
	 * Busca en el registro y falla cerrado: un error de lectura nunca se toma por «no hay duplicados».
	 *
	 * @param int                 $team Equipo autorizado.
	 * @param array<string,mixed> $filter Filtros ya validados.
	 * @param int|null            $before Cursor.
	 * @param int                 $limit Máximo de filas.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Con `audit_unavailable` si la lectura falla o no devuelve una lista.
	 */
	private function find( int $team, array $filter, ?int $before, int $limit ): array {
		try {
			$rows = ( $this->search )( $team, $filter, $before, $limit );
		} catch ( Throwable ) {
			throw new RuntimeException( 'audit_unavailable' );
		}
		return array_values( $rows );
	}

	/**
	 * Exige la capacidad de privacidad.
	 *
	 * @param Actor $actor Persona autenticada.
	 * @throws OperationRejected Con `forbidden`.
	 */
	private function require_privacy( Actor $actor ): void {
		if ( ! in_array( self::PRIVACY, $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/**
	 * Confirma una fila de auditoría en su propia transacción.
	 *
	 * @param Actor  $actor Persona que actúa.
	 * @param string $reason Código de la acción.
	 * @param string $ref Identificador de la solicitud.
	 */
	private function record( Actor $actor, string $reason, string $ref ): void {
		$this->work->run( fn() => $this->append( $actor, $reason, $ref ) );
	}

	/**
	 * Escribe la fila dentro de la transacción en curso.
	 *
	 * @param Actor  $actor Persona que actúa.
	 * @param string $reason Código de la acción.
	 * @param string $ref Identificador de la solicitud.
	 */
	private function append( Actor $actor, string $reason, string $ref ): void {
		$this->audit->append( new Change( $actor->team_id, self::ENTITY, 1, $this->clock->now(), null, $ref, $actor->id, $reason ) );
	}

	/**
	 * Lee todas las páginas de exportación, con tope.
	 *
	 * @param string $email Correo validado.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws OperationRejected Con `export_too_large` o `invalid_request`.
	 */
	private function collect( string $email ): array {
		$all = array();
		for ( $page = 1; $page <= self::MAX_EXPORT_PAGES; ++$page ) {
			try {
				$rows = $this->retention->export( $email, $page );
			} catch ( InvalidArgumentException ) {
				throw new OperationRejected( 'invalid_request' );
			}
			array_push( $all, ...$rows );
			if ( count( $rows ) < Retention::PAGE_SIZE ) {
				return $all;
			}
		}
		throw new OperationRejected( 'export_too_large' );
	}

	/**
	 * Cuenta lo que hay por tipo y calcula, en una pasada y sin guardar los datos, una huella de los identificadores.
	 *
	 * Recorre hasta `SNAPSHOT_PAGES` páginas. Si la última aún estaba llena, la huella cubre solo lo leído y se marca
	 * `truncated`; el borrado funciona igual porque trabaja por lotes de identidades.
	 *
	 * @param string $email Correo validado.
	 * @return array{total:int,truncated:bool,counts:list<array{label:string,count:int}>,version:string}
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private function snapshot( string $email ): array {
		$hash      = hash_init( 'sha256' );
		$counts    = array();
		$total     = 0;
		$truncated = false;
		for ( $page = 1; $page <= self::SNAPSHOT_PAGES; ++$page ) {
			try {
				$rows = $this->retention->export( $email, $page );
			} catch ( InvalidArgumentException ) {
				throw new OperationRejected( 'invalid_request' );
			}
			foreach ( $rows as $row ) {
				hash_update( $hash, $row['id'] . "\n" );
				$counts[ $row['label'] ] = ( $counts[ $row['label'] ] ?? 0 ) + 1;
				++$total;
			}
			if ( count( $rows ) < Retention::PAGE_SIZE ) {
				break;
			}
			$truncated = self::SNAPSHOT_PAGES === $page;
		}
		hash_update( $hash, '#' . $total );
		ksort( $counts, SORT_STRING );
		$list = array();
		foreach ( $counts as $label => $count ) {
			$list[] = array(
				'label' => (string) $label,
				'count' => $count,
			);
		}
		return array(
			'total'     => $total,
			'truncated' => $truncated,
			'counts'    => $list,
			'version'   => substr( hash_final( $hash ), 0, 16 ),
		);
	}

	/**
	 * Proyecta una fila con una lista cerrada de campos.
	 *
	 * @param array<string,mixed> $row Fila de la tabla de cambios.
	 * @param array<int,string>   $names Nombres por persona.
	 * @return array{id:int,at:string,actor:array{id:?int,name:?string},entity:string,action:string,ref:?string,version:int}
	 */
	private static function item( array $row, array $names ): array {
		$actor = isset( $row['actor_id'] ) && null !== $row['actor_id'] ? (int) $row['actor_id'] : null;
		$utc   = new DateTimeZone( 'UTC' );
		$at    = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', (string) $row['recorded_at'], $utc );
		if ( ! $at ) {
			$at = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $row['recorded_at'], $utc );
		}
		$name   = null !== $actor && isset( $names[ $actor ] ) && is_string( $names[ $actor ] ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $names[ $actor ] ) ) : '';
		$entity = (string) ( $row['entity'] ?? '' );
		$reason = (string) ( $row['reason'] ?? '' );
		$ref    = $row['ref_id'] ?? null;
		return array(
			'id'      => (int) $row['change_id'],
			'at'      => $at ? $at->format( 'Y-m-d\TH:i:s\Z' ) : '',
			'actor'   => array(
				'id'   => $actor,
				'name' => '' === $name ? null : mb_substr( $name, 0, 80 ),
			),
			'entity'  => 1 === preg_match( '/^[a-z0-9_.-]{1,32}$/D', $entity ) ? $entity : 'unknown',
			// Algunos motivos antiguos llevan el número de clienta. El registro muestra el tipo de acción, no a quién.
			'action'  => 1 === preg_match( '/^[a-z0-9_.-]{1,64}$/D', $reason ) ? (string) preg_replace( array( '/^erase\.requested\.[a-f0-9]{16}$/D', '/(?<![a-z0-9])c[0-9]+(?![a-z0-9])/' ), array( 'erase.requested', 'c#' ), $reason ) : '',
			// El identificador de un hilo es una puerta a la conversación: no se muestra en el registro.
			'ref'     => 'thread' !== $entity && is_string( $ref ) && 1 === preg_match( '/^[a-f0-9-]{36}$/D', $ref ) ? $ref : null,
			'version' => (int) ( $row['version'] ?? 0 ),
		);
	}

	/**
	 * Filtro que solo busca una solicitud.
	 *
	 * @param string $ref Identificador de la solicitud.
	 * @return array<string,mixed>
	 */
	private static function only_ref( string $ref ): array {
		return array(
			'actor'  => null,
			'entity' => self::ENTITY,
			'action' => null,
			'ref'    => $ref,
			'from'   => null,
			'to'     => null,
		);
	}

	/**
	 * Entero acotado desde un número o un texto decimal.
	 *
	 * @param mixed $value Valor recibido.
	 * @param int   $min Mínimo.
	 * @param int   $max Máximo.
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private static function number( mixed $value, int $min, int $max ): int {
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,19}$/D', $value ) ) {
			$value = (int) $value;
		}
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $value;
	}

	/**
	 * Código de entidad o de acción en minúsculas.
	 *
	 * @param mixed $value Valor recibido.
	 * @param int   $max Largo máximo.
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private static function code( mixed $value, int $max ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-z0-9_.-]{1,' . $max . '}$/D', $value ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $value;
	}

	/**
	 * Filtro de acción: como `code`, pero no admite el número de una clienta (`c12`), que el registro enmascara.
	 *
	 * @param mixed $value Valor recibido.
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private static function action_filter( mixed $value ): ?string {
		$code = self::code( $value, 64 );
		if ( null !== $code && 1 === preg_match( '/(?<![a-z0-9])c[0-9]+(?![a-z0-9])/', $code ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $code;
	}

	/**
	 * Instante UTC como `Y-m-d H:i:s` desde `Y-m-dTH:i:sZ`.
	 *
	 * @param mixed $value Valor recibido.
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private static function instant( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$date = is_string( $value ) ? DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) ) : false;
		if ( ! $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $value ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Correo con la sintaxis que pide OPS02.
	 *
	 * @param string $email Correo recibido.
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private static function email( string $email ): string {
		$email = trim( $email );
		if ( strlen( $email ) > 254 || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $email;
	}

	/**
	 * UUID con forma de v4, aleatorio o derivado de una huella.
	 *
	 * @param string|null $seed Huella hexadecimal de al menos 32 caracteres; null para uno aleatorio.
	 */
	private static function uuid( ?string $seed = null ): string {
		$hex = null === $seed ? bin2hex( random_bytes( 16 ) ) : substr( $seed, 0, 32 );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
}
