<?php
/**
 * Trabajo pendiente de ejecución.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use DateTimeImmutable;
use InvalidArgumentException;

/** Intención de trabajo sin cargas de cliente ni credenciales. */
final readonly class Job {
	/**
	 * Define la ejecución sin asumir que la conversación sigue activa.
	 *
	 * @param string            $id         Identificador del trabajo.
	 * @param string            $dedupe_key Huella de la intención que se deduplica.
	 * @param string            $kind       Clase de trabajo.
	 * @param string            $ref_id     Referencia al recurso protegido.
	 * @param DateTimeImmutable $due_at     Instante desde el que se puede ejecutar.
	 * @param string|null       $thread_id  Conversación de origen.
	 * @param string|null       $purpose    Finalidad de contacto, si procede.
	 * @param int|null          $generation Generación válida para este turno.
	 * @param int               $version    Versión de la escritura del trabajo.
	 * @throws InvalidArgumentException Si el trabajo está incompleto.
	 */
	public function __construct(
		public string $id,
		public string $dedupe_key,
		public string $kind,
		public string $ref_id,
		public DateTimeImmutable $due_at,
		public ?string $thread_id = null,
		public ?string $purpose = null,
		public ?int $generation = null,
		public int $version = 1
	) {
		if ( '' === trim( $id ) || '' === trim( $dedupe_key ) || '' === trim( $kind ) || '' === trim( $ref_id )
			|| $version < 1 || ( null !== $generation && $generation < 1 )
			|| ( null !== $thread_id && '' === trim( $thread_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_job' );
		}
	}
}
