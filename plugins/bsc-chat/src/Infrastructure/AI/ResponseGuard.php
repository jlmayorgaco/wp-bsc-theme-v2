<?php
/**
 * Validación de respuestas del clasificador.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\Intent;
use SensitiveParameter;

/** Solo admite una etiqueta del vocabulario versionado. */
final class ResponseGuard {
	public const VERSION = 1;

	/**
	 * Valida el contenido completo y descarta cualquier campo adicional.
	 *
	 * @param string $json Contenido no confiable del proveedor.
	 * @return Intent|null Intención conocida o null para revisión local.
	 */
	public function parse( #[SensitiveParameter] string $json ): ?Intent {
		return Intent::from_response( $json );
	}
}
