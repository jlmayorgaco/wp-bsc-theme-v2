<?php
/**
 * Metadatos de un enlace preparado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use DateTimeImmutable;

/** Metadatos sin el secreto de entrega. */
final readonly class PreparedLink {
	/**
	 * Conserva la referencia y el estado del enlace sin revelar su secreto.
	 *
	 * @param string            $id Identificador.
	 * @param string            $binding Huella de contexto.
	 * @param DateTimeImmutable $expires_at Vencimiento.
	 * @param string            $state Estado.
	 */
	public function __construct(
		public string $id,
		public string $binding,
		public DateTimeImmutable $expires_at,
		public string $state
	) {}
}
