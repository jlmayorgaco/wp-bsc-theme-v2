<?php
/**
 * Adaptador REST de los guiones por etapa de venta (IA27).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Assistant\PromptCatalog;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Db\ScriptStore;
use BSC\Chat\Ports\Clock;
use Closure;

/**
 * Diez operaciones sobre el libro de guiones, todas con `bsc_chat_configure` (lo aplica `Routes` con el ámbito de `scope()`).
 *
 * Precio, stock y permisos no pasan por aquí: un guion solo es texto de estilo y la revisión rechaza lo demás. Un
 * conflicto de versión responde 409, un guion que no pasa la revisión al publicar o recuperar, 422 (el motivo se pide a la
 * vista previa con el mismo texto) y una etapa o versión inexistente, 404. Las respuestas no incluyen datos de clientas.
 */
final readonly class ScriptController implements RouteHandler {
	/** Versiones y entradas de auditoría que muestra el detalle. */
	private const AUDIT_SHOWN = 20;

	/**
	 * Fija el ámbito y las dependencias.
	 *
	 * @param ScriptStore $store Libro de guiones.
	 * @param Clock       $clock Reloj UTC.
	 * @param int         $account Cuenta autorizada.
	 * @param int         $team Equipo autorizado.
	 * @param string      $channel Canal que acota la autorización.
	 */
	public function __construct( private ScriptStore $store, private Clock $clock, private int $account, private int $team, private string $channel ) {}

	/**
	 * Ámbito de las rutas: el del módulo.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array{account:int,team:int,channel:string,assignee:null}
	 */
	public function scope( int $actor, array $params, array $body ): array {
		return array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
	}

	/**
	 * Una fila por etapa y las fuentes con su aprobación.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function list( int $actor, array $params, array $body, array $query ): array {
		return $this->guarded(
			function (): array {
				$book  = $this->store->read( $this->team );
				$items = array();
				foreach ( array_keys( PromptCatalog::STAGES ) as $stage ) {
					$items[] = $this->summary( $book, $stage );
				}
				return array(
					'items'   => $items,
					'sources' => PromptCatalog::sources( $book ),
				);
			}
		);
	}

	/**
	 * Detalle de una etapa: borrador, versión vigente, versiones y auditoría reciente.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function get( int $actor, array $params, array $body, array $query ): array {
		return $this->guarded( fn(): array => $this->detail( $this->store->read( $this->team ), $this->stage( $params ) ) );
	}

	/**
	 * Guarda el borrador con la versión leída.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `text`, `sources` y `version`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function draft( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		return $this->change( $actor, $stage, fn( array $book, int $at ): array => PromptCatalog::save_draft( $book, $stage, (string) $body['text'], (array) $body['sources'], (int) $body['version'], $actor, $at ) );
	}

	/**
	 * Revisa un texto y muestra lo que recibiría el modelo, sin escribir nada.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `text` y `sources`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function preview( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		return $this->guarded( fn(): array => PromptCatalog::preview( $stage, (string) $body['text'], (array) $body['sources'], $this->store->read( $this->team ) ) );
	}

	/**
	 * Publica el borrador si pasa la revisión y sus fuentes están aprobadas.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `version` (la publicada que la persona vio).
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function publish( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		return $this->change( $actor, $stage, fn( array $book, int $at ): array => PromptCatalog::publish( $book, $stage, (int) $body['version'], $actor, $at ) );
	}

	/**
	 * Publica una versión nueva con el texto de una anterior.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `number` y `version`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function revert( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		return $this->change( $actor, $stage, fn( array $book, int $at ): array => PromptCatalog::revert( $book, $stage, (int) $body['number'], (int) $body['version'], $actor, $at ) );
	}

	/**
	 * Retira el guion publicado: la etapa vuelve al de BSC.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `version` (la publicada que la persona vio).
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function retire( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		return $this->change( $actor, $stage, fn( array $book, int $at ): array => PromptCatalog::retire( $book, $stage, (int) $body['version'], $actor, $at ) );
	}

	/**
	 * Compara dos versiones de una etapa (0 es el guion de BSC).
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta con `from` y `to`.
	 * @return array<string,mixed>
	 */
	public function compare( int $actor, array $params, array $body, array $query ): array {
		$stage = $this->stage( $params );
		if ( ! isset( $query['from'], $query['to'] ) ) {
			throw new Errors( 'invalid_request' );
		}
		return $this->guarded(
			function () use ( $stage, $query ): array {
				$found = PromptCatalog::compare( $this->store->read( $this->team ), $stage, (int) $query['from'], (int) $query['to'] );
				if ( null === $found ) {
					throw new OperationRejected( 'not_found' );
				}
				return $found;
			}
		);
	}

	/**
	 * Aprueba una fuente externa con la persona, la fecha y la referencia de la autorización.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo con `reference`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function approve( int $actor, array $params, array $body, array $query ): array {
		$source = (string) ( $params['source'] ?? '' );
		return $this->sourced( $actor, fn( array $book, int $at ): array => PromptCatalog::approve_source( $book, $source, (string) $body['reference'], $actor, $at ) );
	}

	/**
	 * Retira la aprobación de una fuente: los guiones publicados que la citan dejan de usarse al instante.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function revoke( int $actor, array $params, array $body, array $query ): array {
		$source = (string) ( $params['source'] ?? '' );
		if ( true !== ( $body['revoke'] ?? null ) ) {
			throw new Errors( 'invalid_request' );
		}
		return $this->sourced( $actor, fn( array $book, int $at ): array => PromptCatalog::revoke_source( $book, $source, $actor, $at ) );
	}

	/**
	 * Aplica un cambio de aprobación y devuelve la lista actualizada de etapas y fuentes.
	 *
	 * @param int     $actor Persona.
	 * @param Closure $operation `( array $book, int $at ): array` con el resultado de `PromptCatalog`.
	 * @return array<string,mixed>
	 * @throws Errors Con `invalid_request` si la fuente no existe, es interna o no estaba aprobada.
	 */
	private function sourced( int $actor, Closure $operation ): array {
		return $this->guarded(
			function () use ( $actor, $operation ): array {
				$at     = $this->clock->now()->getTimestamp();
				$result = $this->store->mutate( $this->team, $actor, $at, static fn( array $book ): array => $operation( $book, $at ) );
				if ( ! $result['ok'] ) {
					throw new OperationRejected( $result['reason'] );
				}
				$items = array();
				foreach ( array_keys( PromptCatalog::STAGES ) as $stage ) {
					$items[] = $this->summary( $result['book'], $stage );
				}
				return array(
					'items'   => $items,
					'sources' => PromptCatalog::sources( $result['book'] ),
				);
			}
		);
	}

	/**
	 * Etapa del marcador, o 404 si no existe.
	 *
	 * @param array<string,mixed> $params Marcadores.
	 * @throws Errors Con `not_found`.
	 */
	private function stage( array $params ): string {
		$stage = (string) ( $params['stage'] ?? '' );
		if ( ! isset( PromptCatalog::STAGES[ $stage ] ) ) {
			throw new Errors( 'not_found' );
		}
		return $stage;
	}

	/**
	 * Aplica un cambio bajo el bloqueo del libro y devuelve el detalle de la etapa.
	 *
	 * @param int     $actor Persona.
	 * @param string  $stage Etapa.
	 * @param Closure $operation `( array $book, int $at ): array` con el resultado de `PromptCatalog`.
	 * @return array<string,mixed>
	 * @throws Errors Con `conflict`, `not_found`, `invalid_request` u `offer_unavailable` (422) según el motivo.
	 */
	private function change( int $actor, string $stage, Closure $operation ): array {
		return $this->guarded(
			function () use ( $actor, $stage, $operation ): array {
				$at     = $this->clock->now()->getTimestamp();
				$result = $this->store->mutate( $this->team, $actor, $at, static fn( array $book ): array => $operation( $book, $at ) );
				if ( ! $result['ok'] ) {
					throw new OperationRejected( 'rejected' === $result['reason'] ? 'rejected' : $result['reason'] );
				}
				return $this->detail( $result['book'], $stage );
			}
		);
	}

	/**
	 * Traduce los motivos de negocio al código público del contrato.
	 *
	 * @param Closure $run Operación.
	 * @return array<string,mixed>
	 * @throws Errors Con el código público.
	 */
	private function guarded( Closure $run ): array {
		try {
			return $run();
		} catch ( OperationRejected $error ) {
			throw new Errors(
				match ( $error->reason ) {
					'version_conflict', 'no_draft' => 'conflict',
					'not_found' => 'not_found',
					'invalid_request' => 'invalid_request',
					'rejected' => 'offer_unavailable',
					default => 'unavailable',
				}
			);
		}
	}

	/**
	 * Fila de la lista.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @return array<string,mixed>
	 */
	private function summary( array $book, string $stage ): array {
		$data     = PromptCatalog::STAGES[ $stage ];
		$row      = $book['stages'][ $stage ];
		$resolved = PromptCatalog::resolve( $stage, $book );
		$live     = 'published' === $resolved['origin'] ? $resolved : null;
		return array(
			'id'       => $stage,
			'label'    => $data['label'],
			'process'  => $data['process'],
			'tools'    => $data['tools'],
			'draft'    => null === $row['draft'] ? null : array( 'version' => $row['draft']['version'] ),
			'live'     => null === $live ? null : array(
				'number'      => $live['version'],
				'sources'     => $live['sources'],
				'attribution' => $live['attribution'],
			),
			'fallback' => $row['live'] > 0 ? $resolved['fallback'] : self::revoked( $book, $stage ),
		);
	}

	/**
	 * Detalle de una etapa.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @return array<string,mixed>
	 */
	private function detail( array $book, string $stage ): array {
		$data     = PromptCatalog::STAGES[ $stage ];
		$row      = $book['stages'][ $stage ];
		$resolved = PromptCatalog::resolve( $stage, $book );
		$live     = null;
		foreach ( $row['versions'] as $version ) {
			if ( $version['number'] === $row['live'] && 'published' === $resolved['origin'] ) {
				$live = array(
					'number'       => $version['number'],
					'text'         => $version['text'],
					'sources'      => $version['sources'],
					'attribution'  => $resolved['attribution'],
					'published_at' => self::iso( $version['at'] ),
				);
			}
		}
		$versions = array();
		foreach ( array_reverse( $row['versions'] ) as $version ) {
			$versions[] = array(
				'number'       => $version['number'],
				'kind'         => $version['kind'],
				'from'         => $version['from'],
				'sources'      => $version['sources'],
				'published_at' => self::iso( $version['at'] ),
				'hash'         => substr( hash( 'sha256', $version['text'] ), 0, 12 ),
			);
		}
		$audit = array();
		foreach ( array_reverse( array_slice( array_values( array_filter( $book['audit'], static fn( array $entry ): bool => $entry['target'] === $stage ) ), -self::AUDIT_SHOWN ) ) as $entry ) {
			$audit[] = array(
				'n'       => $entry['n'],
				'at'      => self::iso( $entry['at'] ),
				'actor'   => $entry['actor'],
				'action'  => $entry['action'],
				'version' => $entry['version'],
				'hash'    => $entry['hash'],
			);
		}
		return array(
			'id'           => $stage,
			'label'        => $data['label'],
			'process'      => $data['process'],
			'tools'        => $data['tools'],
			'default_text' => PromptCatalog::default_script( $stage ),
			'draft'        => null === $row['draft'] ? null : array(
				'version'    => $row['draft']['version'],
				'text'       => $row['draft']['text'],
				'sources'    => $row['draft']['sources'],
				'updated_at' => self::iso( $row['draft']['at'] ),
			),
			'live'         => $live,
			'fallback'     => $row['live'] > 0 ? $resolved['fallback'] : self::revoked( $book, $stage ),
			'versions'     => $versions,
			'audit'        => $audit,
			'sources'      => PromptCatalog::sources( $book ),
		);
	}

	/**
	 * `source_revoked` si la etapa quedó sin guion publicado porque se retiró la aprobación de una fuente y nadie ha vuelto a
	 * publicar o retirar desde entonces; vacío en otro caso.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 */
	private static function revoked( array $book, string $stage ): string {
		if ( $book['stages'][ $stage ]['live'] > 0 ) {
			return '';
		}
		$last = '';
		foreach ( $book['audit'] as $entry ) {
			if ( $entry['target'] === $stage && in_array( $entry['action'], array( 'publish', 'revert', 'retire', 'unpublish' ), true ) ) {
				$last = $entry['action'];
			}
		}
		return 'unpublish' === $last ? 'source_revoked' : '';
	}

	/**
	 * Fecha UTC de un instante Unix.
	 *
	 * @param int $at Instante.
	 */
	private static function iso( int $at ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $at );
	}
}
