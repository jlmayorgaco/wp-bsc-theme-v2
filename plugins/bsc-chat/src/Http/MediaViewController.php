<?php
/**
 * Vista protegida de la foto de una clienta (IA33).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use Closure;
use Throwable;

/**
 * Entrega la imagen solo a la asesora responsable del hilo y con un propósito declarado.
 *
 * `Routes` exige sesión, nonce, capacidad y ámbito; aquí se exige además la titularidad vigente. La respuesta no lleva URL ni
 * referencia del canal: los bytes viajan en la propia respuesta, que `Routes` marca como `no-store`.
 */
final class MediaViewController implements RouteHandler {
	/** Únicos propósitos admitidos. */
	public const PURPOSES = array( 'atencion' );

	/**
	 * Conecta las lecturas del servidor.
	 *
	 * @param Closure $scope `fn(string $thread): array` con cuenta, equipo, canal y responsable actuales.
	 * @param Closure $view `fn(string $thread, string $event): array` con la respuesta de `MediaReview::view()`.
	 */
	public function __construct( private readonly Closure $scope, private readonly Closure $view ) {}

	/**
	 * Ámbito vigente del hilo.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Sin cuerpo.
	 * @return array<string,mixed>
	 */
	public function scope( int $actor, array $params, array $body ): array {
		return ( $this->scope )( (string) $params['thread_id'] );
	}

	/**
	 * Devuelve la imagen o el motivo del bloqueo.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params `thread_id` y `event`.
	 * @param array<string,mixed> $body Sin cuerpo.
	 * @param array<string,mixed> $query `purpose`.
	 * @return array<string,mixed>
	 * @throws Errors Si falta el propósito, el hilo no es suyo o la lectura falla.
	 */
	public function show( int $actor, array $params, array $body, array $query ): array {
		if ( ! in_array( $query['purpose'] ?? null, self::PURPOSES, true ) ) {
			throw new Errors( 'invalid_request' );
		}
		$scope = $this->scope( $actor, $params, $body );
		if ( ( $scope['assignee'] ?? null ) !== $actor ) {
			throw new Errors( 'forbidden' );
		}
		try {
			return ( $this->view )( (string) $params['thread_id'], (string) $params['event'] );
		} catch ( Errors $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			// La excepción podría arrastrar la referencia del canal: no se conserva.
			throw new Errors( 'unavailable' );
		}
	}
}
