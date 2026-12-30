<?php
/**
 * Agenda y envía la solicitud de reseña días después de la entrega confirmada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\AfterSales\AskAboutDelivery;
use BSC\Chat\Application\AfterSales\OfferGuide;
use BSC\Chat\Application\AfterSales\RequestReview;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\Clock;
use Closure;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Construye sobre `RequestReview` (POS03): ella sigue siendo dueña del estado de la solicitud, de las tres respuestas y del enlace
 * único. Esta clase añade lo de la ficha MKT04:
 * - **Agenda.** `plan()` revisa la entrega confirmada y, si nada lo impide, guarda un plan con la hora de envío y el producto al que
 *   quedará ligada la reseña. Con un reclamo, devolución, baja o incidencia abierta no se agenda y se cancela lo que hubiera.
 * - **Producto.** Se liga la primera referencia vigente del pedido (en el orden de las líneas). El enlace de evaluación que ofrece
 *   `RequestReview` sale de `review_url()`, que lo construye con ese producto; el texto lo nombra.
 * - **Un contacto por pedido.** El estado `review` de `RequestReview` ya impide repetir; aquí además el plan es único por pedido.
 * - **Arbitraje.** Antes de reservar consulta a `ArbitrateSend` (MKT10): prioridad frente a otras promociones del día, tope semanal
 *   y horario de silencio. Un `defer` o un `skip` temporal no marcan nada y el plan se reintenta hasta `RequestReview::EXPIRES_DAYS`.
 *
 * No escribe a la clienta, no publica reseñas y no ofrece nada a cambio: el código de referida lo ofrece `OfferReferral` en la
 * respuesta, no aquí.
 *
 * Cierres:
 * - `days(): ?int` días tras la confirmación (1 a 60), o null si la tienda no lo activó.
 * - `plan_read( int $order_id ): ?array{state:string,due_at:int,product_id:int,thread_id:string}` plan guardado; `state` es `planned` o `cancelled`.
 * - `plan_save( int $order_id, string $thread_id, int $due_at, int $product_id ): bool` guarda solo si no había plan (true si es nuevo).
 * - `plan_cancel( int $order_id, string $reason ): void` marca el plan como cancelado, sin borrarlo.
 * - `product_url( int $product_id, int $order_id ): ?string` enlace https de evaluación de ese producto para ese pedido.
 * - `contact( int $order_id ): ?array{person:string,rivals:list<array<string,mixed>>,history:array<int,mixed>}` persona (huella sha256), otros
 *   candidatos de la misma persona e instantes de promociones ya enviadas o reservadas. Nulo si no se pudo leer.
 */
final class AskReview {
	/** Origen con el que se arbitra: la solicitud se trata como una promoción de posventa. */
	public const SOURCE = 'repurchase';

	/**
	 * Reúne la guía, la solicitud de POS03, el árbitro y los cierres.
	 *
	 * @param OfferGuide    $guide Revisiones comunes (`screen`) y cancelación.
	 * @param RequestReview $review Solicitud voluntaria de POS03.
	 * @param ReplyComposer $copy Textos aprobados (`review-ask`).
	 * @param ArbitrateSend $arbiter Árbitro de MKT10.
	 * @param Clock         $clock Reloj.
	 * @param Closure       $read Estado de los pasos del pedido (el de `OfferGuide`).
	 * @param Closure       $days Días tras la confirmación.
	 * @param Closure       $plan_read Lectura del plan.
	 * @param Closure       $plan_save Alta condicional del plan.
	 * @param Closure       $plan_cancel Cancelación del plan.
	 * @param Closure       $product_url Enlace de evaluación del producto.
	 * @param Closure       $contact Persona, rivales e historia.
	 */
	public function __construct(
		private readonly OfferGuide $guide,
		private readonly RequestReview $review,
		private readonly ReplyComposer $copy,
		private readonly ArbitrateSend $arbiter,
		private readonly Clock $clock,
		private readonly Closure $read,
		private readonly Closure $days,
		private readonly Closure $plan_read,
		private readonly Closure $plan_save,
		private readonly Closure $plan_cancel,
		private readonly Closure $product_url,
		private readonly Closure $contact
	) {}

	/**
	 * Primera referencia vigente del pedido: la que tiene id de producto y nombre y no fue devuelta.
	 *
	 * @param mixed $lines Líneas del pedido.
	 * @return array{product_id:int,name:string}|null
	 */
	public static function pick_product( mixed $lines ): ?array {
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( ! is_array( $line ) || true === ( $line['returned'] ?? false ) ) {
				continue;
			}
			$id   = $line['product_id'] ?? null;
			$name = $line['name'] ?? null;
			if ( is_int( $id ) && $id > 0 && is_string( $name ) && '' !== trim( $name ) && mb_strlen( $name, 'UTF-8' ) <= 120
				&& 1 !== preg_match( '/[<>{}\x00-\x1F\x7F]/', $name ) ) {
				return array(
					'product_id' => $id,
					'name'       => trim( $name ),
				);
			}
		}
		return null;
	}

	/**
	 * Enlace de evaluación para `RequestReview`: el del producto ligado en el plan. Nulo si no hay plan o el enlace no es válido.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido (no se usa: el producto sale del plan).
	 */
	public function review_url( int $order_id, array $order = array() ): ?string {
		unset( $order );
		try {
			$plan = ( $this->plan_read )( $order_id );
			if ( ! is_array( $plan ) || 'planned' !== ( $plan['state'] ?? null ) || ! is_int( $plan['product_id'] ?? null ) ) {
				return null;
			}
			$url = ( $this->product_url )( $plan['product_id'], $order_id );
		} catch ( Throwable ) {
			return null;
		}
		return RequestReview::valid_url( $url ) ? (string) $url : null;
	}

	/**
	 * Agenda la solicitud de un pedido con entrega confirmada. Idempotente: repetir no cambia el plan.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed> `status` `scheduled` o `exists` (con `due_at`, `product_id`, `order_id`, `thread_id`), o una parada.
	 */
	public function plan( int $order_id ): array {
		$screen = $this->guide->screen( $order_id, false );
		if ( 'ok' !== $screen['status'] ) {
			if ( 'cancel' === $screen['status'] ) {
				$this->drop( $order_id, (string) $screen['reason'] );
			}
			return $this->guide->persist( $order_id, $screen );
		}
		$owner = $screen['owner'];
		try {
			$states = ( $this->read )( $order_id );
			$days   = ( $this->days )();
			$plan   = ( $this->plan_read )( $order_id );
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'read_failed', $owner );
		}
		$states = is_array( $states ) ? $states : array();
		if ( null !== ( $states[ OfferGuide::STEP_REVIEW ]['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'already_asked', $owner );
		}
		if ( OfferGuide::CANCELLED === ( $states[ OfferGuide::STEP_GUIDE ]['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'cancelled', $owner );
		}
		if ( is_array( $plan ) && 'cancelled' === ( $plan['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'plan_cancelled', $owner );
		}
		if ( ! is_int( $days ) || $days < 1 || $days > 60 ) {
			return OfferGuide::stop( 'skip', 'no_schedule', $owner );
		}
		$due = $screen['confirmed_at'] + $days * 86400;
		if ( $this->clock->now()->getTimestamp() > $screen['confirmed_at'] + RequestReview::EXPIRES_DAYS * 86400 ) {
			return OfferGuide::stop( 'skip', 'expired', $owner );
		}
		$product = self::pick_product( $screen['lines'] );
		if ( null === $product ) {
			return OfferGuide::stop( 'skip', 'no_product', $owner );
		}
		try {
			$url = ( $this->product_url )( $product['product_id'], $order_id );
			if ( ! RequestReview::valid_url( $url ) ) {
				return OfferGuide::stop( 'skip', 'no_link', $owner );
			}
			$new = true === ( $this->plan_save )( $order_id, (string) $owner['thread_id'], $due, $product['product_id'] );
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'plan_failed', $owner );
		}
		$saved = $new ? array(
			'due_at'     => $due,
			'product_id' => $product['product_id'],
		) : ( is_array( $plan ) ? $plan : array() );
		return array(
			'status'     => $new ? 'scheduled' : 'exists',
			'reason'     => $new ? 'planned' : 'already_planned',
			'review'     => null,
			'order_id'   => $order_id,
			'thread_id'  => (string) $owner['thread_id'],
			'team_id'    => (int) $owner['team_id'],
			'due_at'     => (int) ( $saved['due_at'] ?? $due ),
			'product_id' => (int) ( $saved['product_id'] ?? $product['product_id'] ),
		);
	}

	/**
	 * Un reclamo, devolución o baja posterior cancela el plan y todo el seguimiento del pedido.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread_id Hilo del pedido.
	 * @param string $reason Motivo.
	 */
	public function withdraw( int $order_id, string $thread_id, string $reason ): void {
		$this->drop( $order_id, $reason );
		try {
			$this->guide->cancel_all( $order_id, $thread_id );
		} catch ( Throwable ) {
			// Las revisiones de `before_send` siguen cerrando ante el caso abierto.
			return;
		}
	}

	/**
	 * Prepara la solicitud y reserva su envío. No escribe a la clienta.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed> `send` (con `message`, `text`, `product_id`, `token`) o una parada con su `reason` (y `retry_at` si `deferred`).
	 */
	public function before_send( int $order_id ): array {
		try {
			$plan = ( $this->plan_read )( $order_id );
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'read_failed' );
		}
		if ( ! is_array( $plan ) || ! is_int( $plan['due_at'] ?? null ) || ! is_int( $plan['product_id'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'not_planned' );
		}
		if ( 'planned' !== ( $plan['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'plan_cancelled' );
		}
		$now = $this->clock->now()->getTimestamp();
		if ( $now < $plan['due_at'] ) {
			return OfferGuide::stop( 'skip', 'not_due' );
		}
		$stop = $this->arbitrate( $order_id, $now );
		if ( null !== $stop ) {
			return $stop;
		}
		$result = $this->review->before_send( $order_id );
		if ( 'cancel' === ( $result['status'] ?? null ) ) {
			$this->drop( $order_id, (string) $result['reason'] );
		}
		if ( 'send' !== ( $result['status'] ?? null ) ) {
			return $result;
		}
		return $this->with_product( $order_id, $plan['product_id'], $result );
	}

	/**
	 * Cierra el paso con el resultado del envío (el de `RequestReview`).
	 *
	 * @param array<string,mixed> $result Resultado de `before_send()`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		return $this->review->finished( $result, $outcome );
	}

	/**
	 * Consulta al árbitro. Devuelve una parada, o null si puede salir.
	 *
	 * @param int $order_id Pedido.
	 * @param int $now Instante UTC.
	 * @return array<string,mixed>|null
	 */
	private function arbitrate( int $order_id, int $now ): ?array {
		try {
			$contact = ( $this->contact )( $order_id );
		} catch ( Throwable ) {
			$contact = null;
		}
		if ( ! is_array( $contact ) || ! is_string( $contact['person'] ?? null ) || ! is_array( $contact['rivals'] ?? null ) || ! is_array( $contact['history'] ?? null ) ) {
			return OfferGuide::stop( 'error', 'no_contact' );
		}
		$decision = $this->arbiter->decide(
			array(
				'ref'    => 'review-ask:' . $order_id,
				'source' => self::SOURCE,
				'class'  => 'marketing',
				'person' => $contact['person'],
				'due_at' => $now,
			),
			$contact['rivals'],
			$contact['history'],
			$now
		);
		if ( ArbitrateSend::SEND === $decision['outcome'] ) {
			return null;
		}
		$stop = OfferGuide::stop( ArbitrateSend::ERROR === $decision['outcome'] ? 'error' : 'skip', ArbitrateSend::DEFER === $decision['outcome'] ? 'deferred' : 'arbiter:' . $decision['reason'] );
		if ( null !== $decision['retry_at'] ) {
			$stop['retry_at'] = $decision['retry_at'];
		}
		return $stop;
	}

	/**
	 * Pone el texto de MKT04 (que nombra el producto) en el lugar del genérico de POS03. Si no se puede, libera la reserva.
	 *
	 * @param int                 $order_id Pedido.
	 * @param int                 $product_id Producto ligado en el plan.
	 * @param array<string,mixed> $result Resultado `send` de `RequestReview`.
	 * @return array<string,mixed>
	 */
	private function with_product( int $order_id, int $product_id, array $result ): array {
		$screen  = $this->guide->screen( $order_id );
		$product = 'ok' === $screen['status'] ? self::pick_product( $screen['lines'] ) : null;
		if ( null === $product || $product['product_id'] !== $product_id ) {
			$this->review->finished( $result, 'aborted' );
			return OfferGuide::stop( 'skip', 'product_changed' );
		}
		try {
			$text    = $this->section( 'ask', $order_id, $screen['order'], $product['name'] );
			$message = RequestReview::question( $order_id, $text );
		} catch ( InvalidArgumentException | DomainException ) {
			$this->review->finished( $result, 'aborted' );
			return OfferGuide::stop( 'error', 'copy_failed' );
		}
		$result['message']    = $message;
		$result['text']       = AskAboutDelivery::body( $message );
		$result['product_id'] = $product_id;
		return $result;
	}

	/**
	 * Una sección de `review-ask.md` con sus marcadores. Todos se pasan siempre.
	 *
	 * @param string $name Sección.
	 * @param int    $order_id Pedido.
	 * @param mixed  $order Lectura del pedido.
	 * @param string $product Nombre del producto.
	 * @throws DomainException Si falta la sección.
	 */
	private function section( string $name, int $order_id, mixed $order, string $product ): string {
		$number = is_array( $order ) && '' !== (string) ( $order['number'] ?? '' ) ? (string) $order['number'] : (string) $order_id;
		$text   = $this->copy->render(
			'review-ask',
			array(
				'order'   => '#' . $number,
				'product' => $product,
				'code'    => '',
				'benefit' => '',
			)
		);
		$parts  = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			if ( $parts[ $i ] === $name && '' !== trim( $parts[ $i + 1 ] ) ) {
				return trim( $parts[ $i + 1 ] );
			}
		}
		throw new DomainException( 'missing_section' );
	}

	/**
	 * Cancela el plan si existe, sin lanzar.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 */
	private function drop( int $order_id, string $reason ): void {
		try {
			if ( is_array( ( $this->plan_read )( $order_id ) ) ) {
				( $this->plan_cancel )( $order_id, $reason );
			}
		} catch ( Throwable ) {
			// Sin plan cancelado, `before_send` igualmente se detiene: `RequestReview` revisa el caso abierto en cada intento.
			return;
		}
	}
}
