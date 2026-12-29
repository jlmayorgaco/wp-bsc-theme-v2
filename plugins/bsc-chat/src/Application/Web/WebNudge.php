<?php
/**
 * Decisión de la invitación proactiva del widget web (CX09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use Closure;
use Throwable;

/**
 * Une `NudgeRules` con los hechos de la tienda de esta petición. El navegador solo declara la página y la señal; el carrito, el
 * umbral de envío gratis y el canal salen del servidor. La respuesta no lleva el motivo interno ni datos de la visitante.
 */
final class WebNudge {
	/**
	 * Conecta las reglas y la lectura de la tienda.
	 *
	 * @param NudgeRules $rules   Reglas.
	 * @param Closure    $facts   `fn(): array{units:int,threshold_cents:?int,subtotal_cents:?int,free_shipping_coupon:bool}`.
	 * @param Closure    $enabled `fn(): bool`, canal web encendido.
	 * @phpstan-param Closure():array<string,mixed> $facts
	 */
	public function __construct( private readonly NudgeRules $rules, private readonly Closure $facts, private readonly Closure $enabled ) {}

	/**
	 * Decide para una página y una señal.
	 *
	 * @param string $page   `product`, `category`, `cart`, `home` u `other`.
	 * @param string $signal `settled`, `dwell` o `cart_return`.
	 * @return array{show:bool,kind?:string,text?:string,action?:string,dismiss?:string}
	 */
	public function decide( string $page, string $signal ): array {
		try {
			$read = ( $this->facts )();
			$out  = $this->rules->decide(
				array(
					'enabled'              => true === ( $this->enabled )(),
					'page'                 => $page,
					'signal'               => $signal,
					'units'                => $read['units'] ?? 0,
					'threshold_cents'      => $read['threshold_cents'] ?? null,
					'subtotal_cents'       => $read['subtotal_cents'] ?? null,
					'free_shipping_coupon' => true === ( $read['free_shipping_coupon'] ?? false ),
				)
			);
		} catch ( Throwable $error ) {
			return array( 'show' => false );
		}
		if ( true !== $out['show'] ) {
			return array( 'show' => false );
		}
		return array(
			'show'    => true,
			'kind'    => (string) $out['kind'],
			'text'    => (string) $out['text'],
			'action'  => (string) $out['action'],
			'dismiss' => (string) $out['dismiss'],
		);
	}
}
