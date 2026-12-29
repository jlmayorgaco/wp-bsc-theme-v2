<?php
/**
 * Resolución privada del enlace para el transporte.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UnitOfWork;
use InvalidArgumentException;

/** Produce contenido privado únicamente para el transporte autorizado. */
final readonly class ResolveLink {
	/**
	 * Valida la base HTTPS configurada para el canje.
	 *
	 * @param Checkout   $checkout Persistencia.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param LinkRules  $rules Reglas vigentes.
	 * @param Clock      $clock Reloj UTC.
	 * @param string     $base URL HTTPS de canje configurada en el servidor, terminada en barra.
	 * @throws InvalidArgumentException Si la URL no es segura.
	 */
	public function __construct(
		private Checkout $checkout,
		private UnitOfWork $work,
		private LinkRules $rules,
		private Clock $clock,
		private string $base
	) {
		if ( false === filter_var( $base, FILTER_VALIDATE_URL )
			|| ! preg_match( '~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?/(?:[a-zA-Z0-9._/-]+/)?$~D', $base ) ) {
			throw new InvalidArgumentException( 'invalid_checkout_url' );
		}
	}

	/**
	 * Revalida el enlace para la identidad reservada. El resultado contiene un secreto.
	 *
	 * @param MessageDeliveryContext $delivery Reserva del mensaje.
	 * @throws OperationRejected Si la salida perdió autorización.
	 */
	public function handle( MessageDeliveryContext $delivery ): string {
		return $this->work->run_or_join(
			fn(): string => $this->resolve( $delivery )
		);
	}

	/**
	 * Resuelve bajo la transacción de reserva existente.
	 *
	 * @param MessageDeliveryContext $delivery Reserva vigente.
	 */
	public function for_delivery( MessageDeliveryContext $delivery ): ?string {
		try {
			return $this->resolve( $delivery );
		} catch ( OperationRejected $error ) {
			return null;
		}
	}

	/**
	 * Comprueba la reserva antes de revelar el enlace.
	 *
	 * @param MessageDeliveryContext $delivery Reserva vigente.
	 * @throws OperationRejected Si el contexto ya no es válido.
	 */
	private function resolve( MessageDeliveryContext $delivery ): string {
		$m = $delivery->message;
		$bot = 'bot' === $m->author && null === $m->actor_id && 'service' === $delivery->purpose
			&& null === $delivery->courtesy_event && $m->sequence_no === $delivery->thread->sequence_no;
		if ( 'link' !== $m->kind || Delivery::Pending !== $m->delivery || ( ! $bot && ( 'agent' !== $m->author || null === $m->actor_id ) ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$c = $this->checkout->context( $delivery->thread->id );
		if ( null === $c || $c->thread->generation !== $delivery->generation || $c->thread->owner_id !== $delivery->owner_id
			|| $c->thread->team_id !== $delivery->thread->team_id || $c->identity->id !== $delivery->identity->id
			|| $c->identity->channel !== $delivery->identity->channel || $c->identity->account !== $delivery->identity->account
			|| $c->identity->subject !== $delivery->identity->subject ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( $bot ) {
			$this->rules->check_bot( $c, $delivery->thread->version, $c->cart->version );
		} else {
			$this->rules->check( $c, $m->actor_id, $c->thread->version, $c->cart->version );
		}
		$link = $this->checkout->link( $m->body );
		if ( null === $link || 'shared' !== $link->state || $link->expires_at <= $this->clock->now()
			|| ! hash_equals( $link->binding, $c->binding() ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$intro = $bot && 'web' !== $c->identity->channel
			? "Tu selección está lista. Revisa el carrito, aplica tu cupón y completa los datos de envío. Verás el total antes de elegir Wompi y pagar. Usa este enlace privado en los próximos minutos.\n"
			: 'Enlace de compra BSC: ';
		return $intro . $this->base . rawurlencode( $this->checkout->reveal( $link->id, $c ) );
	}
}
