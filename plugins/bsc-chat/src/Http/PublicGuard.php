<?php
/**
 * Guardia de una ruta pública declarada por descriptor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use WP_REST_Request;

/**
 * Autoriza una ruta con `'access' => 'public'`, que no tiene sesión de WordPress.
 *
 * Quien la implemente aporta la verificación propia de la ruta: sesión firmada,
 * límite de frecuencia, firma del origen. Sin esta guardia la ruta no se
 * registra, nunca queda abierta por omisión.
 */
interface PublicGuard {
	/**
	 * Decide si la petición puede continuar.
	 *
	 * @param WP_REST_Request $request Petición REST.
	 * @return bool Verdadero solo si la petición está autorizada.
	 * @throws Errors Para elegir el código público del rechazo (por ejemplo `forbidden`).
	 */
	public function allow( WP_REST_Request $request ): bool;
}
