<?php
/**
 * Respuesta a consultas fuera del alcance de BSC.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Ports\ReplyComposer;
use InvalidArgumentException;

/** Devuelve la conversación al alcance de la tienda. */
final readonly class DeclineOffTopic {
	/**
	 * Recibe el compositor de mensajes públicos.
	 *
	 * @param ReplyComposer $copy Compositor autorizado.
	 */
	public function __construct( private ReplyComposer $copy ) {}

	/**
	 * Ofrece ayuda dentro del alcance o solicita atención humana.
	 *
	 * @throws InvalidArgumentException Si tampoco está disponible la derivación.
	 */
	public function handle(): string {
		try {
			return $this->copy->render( 'scope' );
		} catch ( InvalidArgumentException $error ) {
			return $this->copy->render( 'handoff' );
		}
	}
}
