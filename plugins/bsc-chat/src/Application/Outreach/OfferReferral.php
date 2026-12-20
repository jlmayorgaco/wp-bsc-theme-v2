<?php
/**
 * Ofrece el código de referida junto a la respuesta de la reseña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\AfterSales\OfferGuide;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Añade el código de referida de la clienta a la respuesta que `RequestReview` ya le da cuando elige dejar su reseña o su opinión
 * privada. No es un contacto nuevo: es la misma conversación que ella inició.
 *
 * Reglas:
 * - **Sin condición.** El código no depende de lo que la clienta escriba ni de cuánto califique: esta clase no recibe texto, puntaje
 *   ni contenido de reseña, solo el resultado de la respuesta y el estado del pedido. Se ofrece igual con cualquier opinión.
 * - **Solo si participó.** Con enlace dado (`linked`) o opinión privada agradecida (`done`). Quien dijo «No, gracias» no recibe nada más.
 * - **Sin programa, sin incentivo.** Si la tienda no tiene programa de referidas vigente, o la frase del beneficio no es válida
 *   (menciona reseñas, calificaciones, premios o sorteos), no se ofrece nada y la respuesta sale tal cual.
 * - **Nunca con novedad abierta.** Repite las revisiones de `OfferGuide::screen` (devolución, reclamo, incidencia, baja, permiso) antes
 *   y después de reservar.
 * - **Sin contactos de terceros.** El texto no pide números, correos ni nombres: la clienta lo comparte si quiere.
 * - **Una vez por pedido** (escritura condicional `referral`: nada → reservado → enviado) y consulta a `ArbitrateSend` (MKT10) con la
 *   historia de promociones de la persona. Si el árbitro no deja salir, la respuesta sale sin código y no queda nada reservado.
 *
 * Cierres:
 * - `program( int $order_id, array $order ): ?array{code:string,benefit:string}` código de la clienta y frase aprobada del programa vigente;
 *   nulo si no hay programa o no hay código.
 * - `contact( int $order_id ): ?array{person:string,rivals:list<array<string,mixed>>,history:array<int,mixed>}` igual que en `AskReview`; la
 *   historia no debe contar la solicitud de reseña de este mismo pedido (es el mismo contacto).
 * - `read` y `move` son los de `OfferGuide`, con el paso `referral`.
 */
final class OfferReferral {
	/** Paso de estado del pedido. */
	public const STEP = 'referral';
	/** Origen con el que se arbitra. */
	public const SOURCE = 'repurchase';

	/** Palabras que atan el beneficio a una reseña, un puntaje o un premio. Comparadas sin tildes. */
	private const CONDITIONAL = '/(resena|calific|estrella|opinion|opinar|positiv|a cambio|si dejas|si escribes|si publicas|premio|sorteo|rifa|gana\w*|obligatori|requisito|condicion)/u';

	/**
	 * Tokens de las ofertas reservadas por este proceso, por pedido.
	 *
	 * @var array<int,string>
	 */
	private array $held = array();

	/**
	 * Reúne la guía, los textos, el árbitro y los cierres.
	 *
	 * @param OfferGuide    $guide Revisiones comunes.
	 * @param ReplyComposer $copy Textos aprobados (`review-ask`).
	 * @param ArbitrateSend $arbiter Árbitro de MKT10.
	 * @param Clock         $clock Reloj.
	 * @param Closure       $read Estado de los pasos del pedido (el de `OfferGuide`).
	 * @param Closure       $move Cambio condicional de estado (el de `OfferGuide`).
	 * @param Closure       $program Código y beneficio del programa vigente.
	 * @param Closure       $contact Persona, rivales e historia.
	 */
	public function __construct(
		private readonly OfferGuide $guide,
		private readonly ReplyComposer $copy,
		private readonly ArbitrateSend $arbiter,
		private readonly Clock $clock,
		private readonly Closure $read,
		private readonly Closure $move,
		private readonly Closure $program,
		private readonly Closure $contact
	) {}

	/**
	 * Valida lo que devuelve el programa: código con forma de código y beneficio sin condiciones.
	 *
	 * @param mixed $program Valor que devolvió el cierre.
	 * @return array{code:string,benefit:string}|null
	 */
	public static function valid_program( mixed $program ): ?array {
		if ( ! is_array( $program ) || ! is_string( $program['code'] ?? null ) || ! is_string( $program['benefit'] ?? null ) ) {
			return null;
		}
		$code    = $program['code'];
		$benefit = trim( $program['benefit'] );
		if ( 1 !== preg_match( '/^[A-Z0-9][A-Z0-9-]{3,23}$/D', $code ) || mb_strlen( $benefit, 'UTF-8' ) > 160
			|| 1 === preg_match( '/[<>{}@\x00-\x1F\x7F]|https?:|www\./i', $benefit ) || 1 !== preg_match( '//u', $benefit )
			|| 1 === preg_match( self::CONDITIONAL, OfferGuide::fold( $benefit ) ) ) {
			return null;
		}
		return array(
			'code'    => $code,
			'benefit' => $benefit,
		);
	}

	/**
	 * Añade el código a una respuesta `send` de `RequestReview`, o la devuelve igual si no corresponde.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $reply Resultado de `RequestReview::reply`, `reply_text` o `private_text`.
	 * @return array<string,mixed> La misma respuesta, con `text` ampliado, `referral` y `referral_token` si se ofrece el código.
	 */
	public function attach( int $order_id, array $reply ): array {
		if ( 'send' !== ( $reply['status'] ?? null ) || OfferGuide::STEP_REVIEW !== ( $reply['step'] ?? null ) || ( $reply['order_id'] ?? null ) !== $order_id
			|| ! is_string( $reply['text'] ?? null ) || ! is_string( $reply['thread_id'] ?? null ) ) {
			return $reply;
		}
		$thread = $reply['thread_id'];
		try {
			$states = ( $this->read )( $order_id );
		} catch ( Throwable ) {
			return $reply;
		}
		$review = is_array( $states ) ? ( $states[ OfferGuide::STEP_REVIEW ]['state'] ?? null ) : null;
		if ( ! in_array( $review, array( OfferGuide::LINKED, OfferGuide::DONE ), true ) || null !== ( $states[ self::STEP ]['state'] ?? null ) ) {
			return $reply;
		}
		$offer = $this->evaluate( $order_id, $thread );
		if ( null === $offer ) {
			return $reply;
		}
		try {
			if ( true !== ( $this->move )( $order_id, self::STEP, null, OfferGuide::RESERVED, $thread ) ) {
				return $reply;
			}
		} catch ( Throwable ) {
			return $reply;
		}
		$again = $this->evaluate( $order_id, $thread );
		if ( null === $again || $again['code'] !== $offer['code'] ) {
			$this->release( $order_id, $thread );
			return $reply;
		}
		try {
			$text = $this->section( $order_id, $again );
		} catch ( InvalidArgumentException | DomainException ) {
			$this->release( $order_id, $thread );
			return $reply;
		}
		$token                   = bin2hex( random_bytes( 8 ) );
		$this->held[ $order_id ] = $token;
		$reply['text']          .= "\n\n" . $text;
		$reply['referral']       = $again['code'];
		$reply['referral_token'] = $token;
		return $reply;
	}

	/**
	 * Cierra la oferta con el resultado del envío de la respuesta.
	 *
	 * @param array<string,mixed> $reply Resultado de `attach()`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile`, `none` (la respuesta no llevaba código) o `not_held`.
	 */
	public function finished( array $reply, string $outcome ): string {
		$token = $reply['referral_token'] ?? null;
		if ( ! is_string( $token ) ) {
			return 'none';
		}
		$order_id = (int) ( $reply['order_id'] ?? 0 );
		$thread   = (string) ( $reply['thread_id'] ?? '' );
		if ( ( $this->held[ $order_id ] ?? null ) !== $token ) {
			return 'not_held';
		}
		unset( $this->held[ $order_id ] );
		try {
			if ( 'sent' === $outcome ) {
				return true === ( $this->move )( $order_id, self::STEP, OfferGuide::RESERVED, OfferGuide::SENT, $thread ) ? 'sent' : 'not_held';
			}
			if ( 'failed' === $outcome || 'aborted' === $outcome ) {
				return true === ( $this->move )( $order_id, self::STEP, OfferGuide::RESERVED, null, $thread ) ? 'released' : 'not_held';
			}
		} catch ( Throwable ) {
			return 'reconcile';
		}
		return 'reconcile';
	}

	/**
	 * Una evaluación completa, sin escribir: revisiones del pedido, programa vigente y árbitro.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread Hilo de la respuesta.
	 * @return array{code:string,benefit:string,order:mixed}|null Nulo si no corresponde ofrecer el código.
	 */
	private function evaluate( int $order_id, string $thread ): ?array {
		$screen = $this->guide->screen( $order_id, false );
		if ( 'ok' !== $screen['status'] || $screen['owner']['thread_id'] !== $thread ) {
			return null;
		}
		try {
			$program = self::valid_program( ( $this->program )( $order_id, $screen['order'] ) );
			$contact = ( $this->contact )( $order_id );
		} catch ( Throwable ) {
			return null;
		}
		if ( null === $program || ! is_array( $contact ) || ! is_string( $contact['person'] ?? null ) || ! is_array( $contact['rivals'] ?? null ) || ! is_array( $contact['history'] ?? null ) ) {
			return null;
		}
		$now      = $this->clock->now()->getTimestamp();
		$decision = $this->arbiter->decide(
			array(
				'ref'    => 'referral:' . $order_id,
				'source' => self::SOURCE,
				'class'  => 'marketing',
				'person' => $contact['person'],
				'due_at' => $now,
			),
			$contact['rivals'],
			$contact['history'],
			$now
		);
		return ArbitrateSend::SEND === $decision['outcome'] ? $program + array( 'order' => $screen['order'] ) : null;
	}

	/**
	 * Texto de la sección `referral` con el código y la frase del programa.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $offer Resultado de `evaluate()`.
	 * @throws DomainException Si falta la sección.
	 */
	private function section( int $order_id, array $offer ): string {
		$order  = $offer['order'];
		$number = is_array( $order ) && '' !== (string) ( $order['number'] ?? '' ) ? (string) $order['number'] : (string) $order_id;
		$text   = $this->copy->render(
			'review-ask',
			array(
				'order'   => '#' . $number,
				'product' => '',
				'code'    => (string) $offer['code'],
				'benefit' => (string) $offer['benefit'],
			)
		);
		$parts  = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			if ( 'referral' === $parts[ $i ] && '' !== trim( $parts[ $i + 1 ] ) ) {
				return trim( (string) preg_replace( '/ {2,}/', ' ', $parts[ $i + 1 ] ) );
			}
		}
		throw new DomainException( 'missing_section' );
	}

	/**
	 * Devuelve la reserva: borra la fila.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread Hilo.
	 */
	private function release( int $order_id, string $thread ): void {
		try {
			( $this->move )( $order_id, self::STEP, OfferGuide::RESERVED, null, $thread );
		} catch ( Throwable ) {
			// La reserva queda en conciliación: nadie reenvía el código y una persona la revisa.
			unset( $this->held[ $order_id ] );
		}
	}
}
