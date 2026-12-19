<?php
/**
 * Puerto de minimización de texto de clientes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Depura un turno de conversación antes de que salga hacia un proveedor. */
interface ContextMinimizer {
	/**
	 * Redacta datos personales y devuelve el texto aprovechable.
	 *
	 * @param string $text Texto original del turno.
	 * @return string Texto depurado, vacío si no era UTF-8 válido.
	 */
	public function minimize( string $text ): string;

	/**
	 * Indica si queda algo más que marcas de redacción.
	 *
	 * @param string $clean Texto ya minimizado.
	 */
	public function has_content( string $clean ): bool;

	/**
	 * Indica si el texto trata salud, medicación, embarazo o menores.
	 *
	 * @param string $text Texto original.
	 */
	public function is_sensitive( string $text ): bool;
}
