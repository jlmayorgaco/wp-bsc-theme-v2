<?php
/**
 * Preparación de enlace de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\PreparedLink;
use BSC\Chat\Domain\Sales\SecureLink;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UnitOfWork;
use Closure;

/** Prepara una vista previa sin transmitir al cliente. */
final readonly class PrepareLink {
	/**
	 * Prepara un enlace temporal contra la cotización bloqueada.
	 *
	 * @param Checkout   $checkout Persistencia.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param LinkRules  $rules Validación de oferta y permisos.
	 * @param Clock      $clock Reloj UTC.
	 * @param Closure    $uuid Generador de UUID.
	 * @phpstan-param Closure():string $uuid
	 */
	public function __construct( private Checkout $checkout, private UnitOfWork $work, private LinkRules $rules, private Clock $clock, private Closure $uuid ) {}

	/**
	 * Valida el comando antes de ejecutarlo.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread_id Hilo autorizado.
	 * @param int    $version Versión del hilo.
	 * @param int    $cart_version Versión del carrito.
	 * @throws OperationRejected Si la cotización ya no es válida.
	 */
	public function handle( Actor $actor, string $thread_id, int $version, int $cart_version ): PreparedLink {
		return $this->work->run_or_join(
			function () use ( $actor, $thread_id, $version, $cart_version ): PreparedLink {
				$context = $this->checkout->context( $thread_id );
				if ( null === $context || $context->thread->team_id !== $actor->team_id ) {
					throw new OperationRejected( 'not_found' );
				}
				$this->rules->check( $context, $actor->id, $version, $cart_version );
				$expires = min( $context->expires_at, $this->clock->now()->modify( '+15 minutes' ) );
				$link    = new SecureLink( ( $this->uuid )(), $expires, bin2hex( random_bytes( 32 ) ) );
				$this->checkout->prepare( $context, $link );
				return new PreparedLink( $link->id, $context->binding(), $expires, 'active' );
			}
		);
	}
}
