<?php
/**
 * Saludo de la asistente virtual.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Ports\ReplyComposer;
use InvalidArgumentException;

/** Presenta la asistente con un nombre confirmado cuando existe. */
final readonly class Greet {
	/**
	 * Recibe el compositor de mensajes públicos.
	 *
	 * @param ReplyComposer $copy Compositor autorizado.
	 */
	public function __construct( private ReplyComposer $copy ) {}

	/**
	 * Compone el saludo o solicita ayuda si no está disponible.
	 *
	 * @param string|null $name Nombre público confirmado.
	 * @throws InvalidArgumentException Si tampoco está disponible la derivación.
	 */
	public function handle( ?string $name = null ): string {
		try {
			$name = null === $name ? '' : trim( $name );
			return $this->copy->render( 'greeting', array( 'name' => '' === $name ? '' : ', ' . $name ) );
		} catch ( InvalidArgumentException $error ) {
			return $this->copy->render( 'handoff' );
		}
	}
}
