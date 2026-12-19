<?php
/**
 * Enlace de compra visto desde la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use DateTimeImmutable;

/** Estado público de un enlace compartido. No contiene el secreto ni datos de la persona. */
final readonly class RedeemableLink {
	/**
	 * Describe el enlace y la cotización que se mostró a la clienta.
	 *
	 * @param string            $id Identificador público.
	 * @param Cart              $cart Cotización congelada al preparar el enlace.
	 * @param DateTimeImmutable $expires_at Vencimiento UTC.
	 * @param string            $state shared, claimed, applied u otro estado terminal.
	 * @param string|null       $claimed_by Huella de la sesión que lo canjeó, si existe.
	 */
	public function __construct(
		public string $id,
		public Cart $cart,
		public DateTimeImmutable $expires_at,
		public string $state,
		public ?string $claimed_by
	) {}
}
