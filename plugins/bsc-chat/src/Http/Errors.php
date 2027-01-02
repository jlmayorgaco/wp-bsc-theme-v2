<?php
/**
 * Errores públicos de la frontera HTTP.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\OperationRejected;
use DomainException;
use RuntimeException;
use Throwable;
use WP_Error;

/** Error de negocio con código permitido y referencia independiente. */
final class Errors extends RuntimeException {
	private const MESSAGES = array(
		'unauthenticated'   => array( 401, 'Sesión requerida.' ),
		'forbidden'         => array( 403, 'Acceso denegado.' ),
		'invalid_request'   => array( 400, 'Solicitud inválida.' ),
		'not_found'         => array( 404, 'Recurso no encontrado.' ),
		'conflict'          => array( 409, 'La solicitud entra en conflicto.' ),
		'offer_unavailable' => array( 422, 'La presentación o cantidad solicitada no está disponible.' ),
		'price_changed'     => array( 422, 'El precio cambió. Revisa la cotización antes de continuar.' ),
		'window_closed'     => array( 422, 'La ventana de respuesta del canal está cerrada o no se pudo verificar. El texto libre no sale: hace falta una plantilla aprobada o esperar a que la clienta escriba. Puedes dejar una nota privada.' ),
		'rate_limited'      => array( 429, 'Demasiadas solicitudes. Espera un momento.' ),
		'unavailable'       => array( 503, 'Servicio no disponible.' ),
		'restore_pending'   => array( 503, 'Hay bajas sin aplicar. Los datos del chat quedan cerrados hasta reaplicarlas.' ),
	);

	/**
	 * Crea un error sin datos de la solicitud.
	 *
	 * @param string $code_name Código público permitido.
	 */
	public function __construct( private readonly string $code_name ) {
		parent::__construct( 'http_error' );
	}

	/**
	 * Convierte cualquier fallo en una respuesta segura.
	 *
	 * @param Throwable $error Fallo interno.
	 * @return WP_Error Error para WordPress.
	 */
	public static function response( Throwable $error ): WP_Error {
		$reason = $error instanceof self ? $error->code_name : ( $error instanceof OperationRejected ? $error->reason : 'unavailable' );
		if ( $error instanceof DomainException ) {
			$reason = match ( $error->getMessage() ) {
				'stale_thread', 'thread_already_owned', 'stale_sequence', 'invalid_transition' => 'conflict',
				'forbidden' => 'forbidden',
				'thread_not_found' => 'not_found',
				'window_closed' => 'window_closed',
				default => 'unavailable',
			};
		}
		$code      = isset( self::MESSAGES[ $reason ] ) ? $reason : 'unavailable';
		$reference = wp_generate_uuid4();
		return new WP_Error(
			'bsc_chat_' . $code,
			self::MESSAGES[ $code ][1],
			array(
				'status'     => self::MESSAGES[ $code ][0],
				'request_id' => $reference,
			)
		);
	}
}
