<?php
/**
 * Manejador de una ruta privada declarada por descriptor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

/**
 * Aporta el ámbito del objeto que toca la operación.
 *
 * El método de acción que nombra el descriptor tiene la forma
 * `( int $actor, array $params, array $body, array $query ): array` y devuelve
 * la proyección pública ya construida. Routes aplica la capacidad del descriptor
 * con el ámbito que devuelve scope(), igual que en las operaciones iniciales.
 */
interface RouteHandler {
	/**
	 * Cuenta, equipo, canal y responsable actuales del objeto, leídos del servidor.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @return array{account:int,team:int,channel:string,assignee:int|null}
	 */
	public function scope( int $actor, array $params, array $body ): array;
}
