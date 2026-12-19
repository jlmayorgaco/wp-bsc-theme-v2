<?php
/**
 * Escritura de la base de conocimiento: crear, editar, publicar y cerrar preguntas sin respuesta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Knowledge;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\UnitOfWork;
use InvalidArgumentException;

/**
 * Todo cambio exige `bsc_chat_configure` en el actor, y el equipo sale del actor, nunca de la entrada.
 *
 * El texto se guarda como texto plano. Editar exige la versión leída: si otra persona guardó antes, se rechaza
 * con `version_conflict` en lugar de pisar su cambio. Publicar exige fuente. No se borra nada: despublicar es
 * volver a borrador, y una pregunta sin respuesta se cierra como resuelta o descartada sin perder su historial.
 * Una entrada puede vincularse a un grupo de preguntas sin respuesta al guardarla: publicada, el grupo pasa a
 * `resolved` en la misma transacción; como borrador, queda abierto y enlazado. Un borrador (no una publicada)
 * puede borrarse con la versión leída. Todo cambio con varias escrituras corre en una transacción.
 * Motivos de rechazo: `forbidden`, `invalid_request`, `not_found`, `not_draft`, `version_conflict`, `limit_reached`.
 */
final class SaveEntry {
	/**
	 * Recibe el almacén, el reloj y la unidad de trabajo.
	 *
	 * @param KnowledgeStore $store Almacén de entradas.
	 * @param Clock          $clock Reloj UTC.
	 * @param UnitOfWork     $work Transacción compartida con el almacén; se une a la de la solicitud si existe.
	 */
	public function __construct( private readonly KnowledgeStore $store, private readonly Clock $clock, private readonly UnitOfWork $work ) {}

	/**
	 * Crea una entrada o edita una existente.
	 *
	 * @param Actor               $actor Persona con `bsc_chat_configure`; su equipo es el de la entrada.
	 * @param int|null            $id Entrada que se edita, o null para crear una nueva.
	 * @param array<string,mixed> $input Campos `topic`, `title`, `body`, `source`, `status`, `valid_from` y `valid_until` (AAAA-MM-DD o vacío).
	 * @param int                 $version Versión que la persona leyó; obligatoria al editar.
	 * @param int                 $gap Grupo de preguntas sin respuesta que esta entrada cubre; cero si ninguno.
	 * @return array<string,mixed> Entrada guardada.
	 * @throws OperationRejected Con el motivo del rechazo.
	 */
	public function save( Actor $actor, ?int $id, array $input, int $version = 0, int $gap = 0 ): array {
		$result = $this->work->run_or_join( fn(): array => $this->write( $actor, $id, $input, $version, $gap ) );
		return is_array( $result ) ? $result : throw new OperationRejected( 'unavailable' );
	}

	/**
	 * Borra un borrador y suelta los grupos enlazados.
	 *
	 * @param Actor $actor Persona con `bsc_chat_configure`.
	 * @param int   $id Entrada.
	 * @param int   $version Versión que la persona leyó.
	 * @return array{id:int,deleted:bool}
	 * @throws OperationRejected Con `forbidden`, `not_found`, `not_draft` o `version_conflict`.
	 */
	public function delete( Actor $actor, int $id, int $version ): array {
		self::allow( $actor );
		$this->work->run_or_join(
			function () use ( $actor, $id, $version ): bool {
				$this->store->delete_draft( $actor->team_id, $id, $version );
				$this->store->unlink_gaps( $actor->team_id, $id );
				return true;
			}
		);
		return array(
			'id'      => $id,
			'deleted' => true,
		);
	}

	/**
	 * Escribe la entrada y, si se pidió, resuelve el grupo en la misma transacción.
	 *
	 * @param Actor               $actor Persona.
	 * @param int|null            $id Entrada o null.
	 * @param array<string,mixed> $input Campos.
	 * @param int                 $version Versión leída.
	 * @param int                 $gap Grupo o cero.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con el motivo del rechazo.
	 */
	private function write( Actor $actor, ?int $id, array $input, int $version, int $gap ): array {
		self::allow( $actor );
		$now     = $this->clock->now()->getTimestamp();
		$current = null;
		if ( null !== $id ) {
			$current = $this->store->find( $actor->team_id, $id );
			if ( null === $current ) {
				throw new OperationRejected( 'not_found' );
			}
			if ( $version !== $current->version ) {
				throw new OperationRejected( 'version_conflict' );
			}
		}
		try {
			$entry = new Entry(
				$current->id ?? 0,
				$actor->team_id,
				self::text( $input, 'topic', true ),
				self::text( $input, 'title', true ),
				self::text( $input, 'body', false ),
				self::text( $input, 'source', true ),
				self::text( $input, 'status', true ),
				self::day( $input, 'valid_from', false ),
				self::day( $input, 'valid_until', true ),
				null === $current ? 1 : $current->version + 1,
				$actor->id,
				$now
			);
		} catch ( InvalidArgumentException $error ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$linked = $gap > 0 ? $this->store->gap( $actor->team_id, $gap ) : null;
		if ( $gap > 0 && null === $linked ) {
			throw new OperationRejected( 'not_found' );
		}
		// Un grupo descartado no se reabre al enlazarlo; antes de escribir, para que no quede nada.
		if ( null !== $linked && 'dismissed' === $linked['state'] ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( null === $current ) {
			$id = $this->store->insert( $entry );
		} else {
			$this->store->update( $entry );
		}
		if ( $gap > 0 && null !== $id ) {
			$this->store->close_gap( $actor->team_id, $gap, 'published' === $entry->status ? 'resolved' : 'open', $id, $actor->id, $now );
		}
		$saved = null === $id ? null : $this->store->find( $actor->team_id, $id );
		if ( null === $saved ) {
			throw new OperationRejected( 'not_found' );
		}
		return $saved->to_array();
	}

	/**
	 * Cierra un grupo de preguntas sin respuesta como resuelto o descartado, o lo reabre.
	 *
	 * @param Actor  $actor Persona con `bsc_chat_configure`.
	 * @param int    $gap_id Grupo.
	 * @param string $state `resolved`, `dismissed` u `open`.
	 * @param int    $entry_id Entrada que lo resuelve; cero si no hay.
	 * @return array<string,mixed> Grupo actualizado.
	 * @throws OperationRejected Con `forbidden`, `invalid_request` o `not_found`.
	 */
	public function close_gap( Actor $actor, int $gap_id, string $state, int $entry_id = 0 ): array {
		self::allow( $actor );
		if ( ! in_array( $state, array( 'open', 'resolved', 'dismissed' ), true ) || $entry_id < 0 || ( $entry_id > 0 && 'resolved' !== $state ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( $entry_id > 0 && null === $this->store->find( $actor->team_id, $entry_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( ! $this->store->close_gap( $actor->team_id, $gap_id, $state, $entry_id, $actor->id, $this->clock->now()->getTimestamp() ) ) {
			throw new OperationRejected( 'not_found' );
		}
		$gap = $this->store->gap( $actor->team_id, $gap_id );
		if ( null === $gap ) {
			throw new OperationRejected( 'not_found' );
		}
		return self::gap_view( $gap );
	}

	/**
	 * Lista explícita de campos públicos de un grupo de preguntas sin respuesta.
	 *
	 * @param array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int} $gap Fila del almacén.
	 * @return array{id:int,sample:string,topic:?string,hits:int,state:string,entry_id:?int,first_seen:string,last_seen:string}
	 */
	public static function gap_view( array $gap ): array {
		return array(
			'id'         => $gap['id'],
			'sample'     => $gap['sample'],
			'topic'      => '' === $gap['topic'] ? null : $gap['topic'],
			'hits'       => $gap['hits'],
			'state'      => $gap['state'],
			'entry_id'   => $gap['entry_id'] > 0 ? $gap['entry_id'] : null,
			'first_seen' => Entry::moment( $gap['first_seen'] ),
			'last_seen'  => Entry::moment( $gap['last_seen'] ),
		);
	}

	/**
	 * Exige `bsc_chat_configure`.
	 *
	 * @param Actor $actor Persona.
	 * @throws OperationRejected Con `forbidden`.
	 */
	private static function allow( Actor $actor ): void {
		if ( ! in_array( 'bsc_chat_configure', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/**
	 * Un campo de texto en texto plano.
	 *
	 * @param array<string,mixed> $input Campos recibidos.
	 * @param string              $key Campo.
	 * @param bool                $single_line Si va en una sola línea.
	 */
	private static function text( array $input, string $key, bool $single_line ): string {
		$value = $input[ $key ] ?? '';
		return is_string( $value ) ? Entry::plain( $value, $single_line ) : '';
	}

	/**
	 * Una fecha de Bogotá como segundos Unix; cero si viene vacía.
	 *
	 * @param array<string,mixed> $input Campos recibidos.
	 * @param string              $key Campo.
	 * @param bool                $end Si es el último día de la vigencia (fin exclusivo al día siguiente).
	 * @throws InvalidArgumentException Con `invalid_date`.
	 */
	private static function day( array $input, string $key, bool $end ): int {
		$value = $input[ $key ] ?? '';
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'invalid_date' );
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		return $end ? Entry::day_end( $value ) : Entry::day_start( $value );
	}
}
