<?php
/**
 * Interpretación y aprobación explícita de la selección de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use Closure;
use SensitiveParameter;

/**
 * Decide, sin modelo y sin escribir, qué hacer con la selección de la clienta antes del checkout.
 *
 * La oferta vigente es la cotización activa del hilo (`CartStore::current`). Sus líneas se citan con referencias
 * cerradas: `l1`, `l2`… (posición en la cotización) o `p<producto>` cuando el producto tiene una sola línea. Un nombre
 * libre, una referencia que no está en la cotización o una forma inesperada nunca se aceptan: se aclara. La propuesta
 * que devuelve el modelo o la clienta (`lines` con `ref` y `quantity` opcional, y `remove` con referencias) solo cambia
 * lo que nombra; lo demás se conserva. La clienta siempre ve el resultado antes de aprobar.
 *
 * El «sí» lo decide el servidor, no el modelo: solo cuenta un mensaje que sea únicamente una aceptación (`affirms`), y
 * solo con una propuesta pendiente de la misma cotización y la misma versión. El estado vive en eventos internos del
 * hilo (propuesta, aprobación, venta detenida), que la clienta no puede escribir, así que una repetición los encuentra
 * y no crea nada nuevo. La vigencia de la propuesta es la de la cotización: si venció, se aclara.
 *
 * Resultados (`status`): `none` (no es asunto de esta clase), `handoff` (pidió una persona: la venta se detiene),
 * `clarify` (con `reason` y `section`), `propose` (cotización por confirmar, con `lines`, `changed` y `section`),
 * `approved` y `duplicate` (ya estaba aprobada). Motivos de aclaración: `no_context`, `offer_expired`,
 * `version_changed`, `stock_changed`, `ambiguous_variant`, `unknown_reference`, `invalid_quantity`,
 * `invalid_proposal` y `empty_selection`. Un precio distinto no se aprueba: se vuelve a proponer con el de hoy.
 *
 * Las lecturas de existencias y de petición humana llegan como funciones: `Application` no conoce la tienda ni CX02.
 */
final class ConfirmSelection {
	/** Cuántos mensajes recientes se leen para encontrar el último evento de la venta. */
	public const WINDOW = 40;

	/** Vigencia de una propuesta, en segundos, además de la caducidad de la cotización. */
	public const MAX_AGE = 7200;

	/** Con tantos mensajes de la clienta tras la propuesta, repetirla otra vez pasa a una asesora. */
	public const REPEATS = 2;

	/** Palabras que, solas o encadenadas, son una aceptación. Sin acentos ni puntuación. */
	private const AFFIRM = '/^(?:si|sii+|claro|dale|listo|ok|okay|vale|perfecto|de acuerdo|de una|confirmo|confirmado|acepto|esta bien|hagale)(?: (?:si|claro|dale|listo|ok|vale|perfecto|por favor|gracias|confirmo|de una|quiero|asi))*$/D';

	/** Rótulos de los eventos internos de la venta. */
	private const LABELS = array(
		'proposed' => 'Propuesta de selección',
		'approved' => 'Selección aprobada por la clienta',
	);

	private const STOPPED = 'Venta detenida y pasada a una asesora';

	/**
	 * Recibe los puertos y las lecturas.
	 *
	 * @param CartStore         $carts Cotización vigente.
	 * @param Catalog           $catalog Oferta pública de este momento.
	 * @param ConversationStore $threads Historial con los eventos internos.
	 * @param Clock             $clock Reloj UTC para la vigencia de la propuesta.
	 * @param Closure           $can_fulfill Lectura de existencias para una oferta y una cantidad, sin reservar.
	 * @param Closure           $wants_human Indica si el texto pide una persona (CX02).
	 * @phpstan-param Closure(ProductOffer,int):bool $can_fulfill
	 * @phpstan-param Closure(string):bool $wants_human
	 */
	public function __construct(
		private CartStore $carts,
		private Catalog $catalog,
		private ConversationStore $threads,
		private Clock $clock,
		private Closure $can_fulfill,
		private Closure $wants_human
	) {}

	/**
	 * Texto del evento interno que deja constancia de la venta.
	 *
	 * @param string $kind `proposed`, `approved` o `stopped`.
	 * @param string $cart_id Cotización (se ignora en `stopped`).
	 * @param int    $version Versión de la cotización (se ignora en `stopped`).
	 * @param int    $generation Generación del hilo al proponer (solo `proposed`): cualquier cambio de estado la invalida.
	 * @param int    $at Instante UTC de la propuesta, en segundos (solo `proposed`).
	 */
	public static function marker( string $kind, string $cart_id, int $version, int $generation = 0, int $at = 0 ): string {
		if ( 'stopped' === $kind ) {
			return self::STOPPED;
		}
		$text = self::LABELS[ $kind ] . ' · cotización ' . $cart_id . ' v' . $version;
		return 'proposed' === $kind ? $text . ' g' . $generation . ' t' . $at : $text;
	}

	/**
	 * Indica si el mensaje es solo una aceptación («sí», «dale, listo»). Una condición («sí pero…») no lo es.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function affirms( #[SensitiveParameter] string $text ): bool {
		return self::yes_shaped( $text ) && self::clean( $text );
	}

	/**
	 * Tiene la forma de un «sí», con o sin pregunta o símbolos.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	private static function yes_shaped( #[SensitiveParameter] string $text ): bool {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text, 'UTF-8' ) > 40 ) {
			return false;
		}
		$plain = trim( (string) preg_replace( '/[^a-z0-9 ]+/', ' ', RoutineQuestion::fold( $text ) ) );
		$plain = (string) preg_replace( '/ +/', ' ', $plain );
		return '' !== $plain && ( 1 === preg_match( self::AFFIRM, $plain )
			|| 1 === preg_match( '/^(?:si )?(?:acepto|confirmo) (?:la (?:cotizacion|compra|seleccion)|el pedido)$/D', $plain ) );
	}

	/**
	 * Sin pregunta ni símbolos que no sean un visto bueno: letras, números, espacios, puntuación suave y emojis positivos.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	private static function clean( #[SensitiveParameter] string $text ): bool {
		$rest = (string) preg_replace( '/[\x{1F44D}\x{1F44C}\x{1F64C}\x{1F64F}\x{1F60A}\x{1F642}\x{2705}\x{2714}\x{2764}\x{2665}\x{1F495}\x{1F3FB}-\x{1F3FF}\x{FE0F}\x{200D}]/u', '', $text );
		return 1 === preg_match( '/^[\p{L}\p{M}\p{N}\p{Zs}.,!\x{A1};:\x{2026}\'-]*$/uD', $rest );
	}

	/**
	 * Indica si el mensaje es un «sí» dudoso: tiene forma de aceptación pero lleva una pregunta o un símbolo que no es un
	 * visto bueno («¿Sí?», «Dale?», «Sí 👎», «Sí ❌»). No aprueba nada: pide aclarar.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function doubtful( #[SensitiveParameter] string $text ): bool {
		return self::yes_shaped( $text ) && ! self::clean( $text );
	}

	/**
	 * Indica si el mensaje niega, corrige o aplaza («No quiero comprar el aceite», «No, quiero quitar el tónico»).
	 *
	 * Una negación nunca abre una compra y, después de una propuesta, la deja sin efecto: un «sí» posterior no la revive.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function rejects( #[SensitiveParameter] string $text ): bool {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return false;
		}
		$plain = trim( (string) preg_replace( '/[^a-z0-9 ]+/', ' ', RoutineQuestion::fold( $text ) ) );
		$plain = (string) preg_replace( '/ +/', ' ', $plain );
		return 1 === preg_match( '/(?:^| )(?:no|nop|nopo|nel|negativo|nunca|jamas|tampoco|ni|sin|quitar|quita|quito|quitame|cambiar|cambia|cambio|mejor|espera|esperate|olvida|olvidalo|cancela|cancelar|cancelalo|todavia|aun)(?: |$)/D', $plain );
	}

	/**
	 * Último evento de la venta en el hilo y, si es una propuesta, si la clienta puede estar respondiéndole.
	 *
	 * Una propuesta vale (`valid`) solo si su texto se entregó al canal (el primer mensaje saliente tras el evento está en
	 * `Sent`, `Delivered` o `Read`), no hubo después otro mensaje saliente del asistente o de una asesora (tampoco una
	 * nota), el hilo no cambió de estado (misma generación) y no pasaron más de `MAX_AGE` segundos. Con autonomía de
	 * sugerencia no sale nada y no se escribe el evento, así que no hay propuesta.
	 *
	 * @param Conversation $thread Hilo.
	 * @return array{kind:string,cart_id:string,version:int,valid:bool,customers:int,settled:bool}|null
	 */
	public function state( Conversation $thread ): ?array {
		$state = null;
		foreach ( $this->threads->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - self::WINDOW ) ) as $message ) {
			if ( 'customer' === $message->author ) {
				if ( null !== $state ) {
					++$state['customers'];
					// Una negación, corrección o aplazamiento deja sin efecto la propuesta: un «sí» posterior no la revive.
					if ( self::rejects( $message->body ) ) {
						$state['rejected'] = true;
					}
				}
				continue;
			}
			if ( in_array( $message->author, array( 'bot', 'agent' ), true ) ) {
				if ( null === $state ) {
					continue;
				}
				if ( 'agent' === $message->author ) {
					$state['agent'] = true;
				}
				if ( ! $state['seen'] ) {
					$state['seen']      = true;
					$state['delivered'] = in_array( $message->delivery, array( Delivery::Sent, Delivery::Delivered, Delivery::Read ), true );
				} else {
					$state['stale'] = true;
				}
				continue;
			}
			if ( 'system' !== $message->author || 'event' !== $message->kind ) {
				continue;
			}
			if ( self::STOPPED === $message->body ) {
				$state = self::blank( 'stopped', '', 0, 0, 0 );
				continue;
			}
			foreach ( self::LABELS as $kind => $label ) {
				if ( 1 === preg_match( '/^' . preg_quote( $label, '/' ) . ' · cotización ([A-Za-z0-9-]{1,64}) v([0-9]{1,9})(?: g([0-9]{1,9}) t([0-9]{1,12}))?$/Du', $message->body, $found ) ) {
					$state = self::blank( $kind, $found[1], (int) $found[2], (int) ( $found[3] ?? 0 ), (int) ( $found[4] ?? 0 ) );
				}
			}
		}
		if ( null === $state ) {
			return null;
		}
		$age   = $this->clock->now()->getTimestamp() - $state['at'];
		$valid = 'proposed' === $state['kind'] && $state['delivered'] && ! $state['stale'] && ! $state['rejected'] && $state['generation'] === $thread->generation && $age >= 0 && $age <= self::MAX_AGE;
		return array(
			'kind'      => $state['kind'],
			'cart_id'   => $state['cart_id'],
			'version'   => $state['version'],
			'valid'     => $valid,
			'customers' => $state['customers'],
			'settled'   => $state['stale'] || $state['agent'],
		);
	}

	/**
	 * Estado inicial de un evento de la venta.
	 *
	 * @param string $kind Tipo.
	 * @param string $cart_id Cotización.
	 * @param int    $version Versión.
	 * @param int    $generation Generación del hilo al proponer.
	 * @param int    $at Instante de la propuesta.
	 * @return array{kind:string,cart_id:string,version:int,generation:int,at:int,seen:bool,delivered:bool,stale:bool,rejected:bool,agent:bool,customers:int}
	 */
	private static function blank( string $kind, string $cart_id, int $version, int $generation, int $at ): array {
		return array(
			'kind'       => $kind,
			'cart_id'    => $cart_id,
			'version'    => $version,
			'generation' => $generation,
			'at'         => $at,
			'seen'       => false,
			'delivered'  => false,
			'stale'      => false,
			'rejected'   => false,
			'agent'      => false,
			'customers'  => 0,
		);
	}

	/**
	 * Decide el turno. No escribe nada.
	 *
	 * @param Conversation $thread Hilo leído en esta transacción.
	 * @param string       $text Mensaje de la clienta.
	 * @param mixed        $proposal Propuesta estructurada del modelo o de la clienta, o nulo si solo hay texto.
	 * @return array<string,mixed>
	 */
	public function evaluate( Conversation $thread, #[SensitiveParameter] string $text, #[SensitiveParameter] mixed $proposal = null ): array {
		$state = $this->state( $thread );
		$open  = null !== $state && ( 'approved' === $state['kind'] || ( 'proposed' === $state['kind'] && $state['valid'] ) );
		$doubt = null === $proposal && self::doubtful( $text );
		if ( ( null !== $proposal || $open || $doubt || self::affirms( $text ) ) && ( $this->wants_human )( $text ) ) {
			return array(
				'status' => 'handoff',
				'reason' => 'customer_request',
				'open'   => $open,
			);
		}
		if ( is_array( $proposal ) && array_key_exists( 'quote', $proposal ) ) {
			return $this->seed( $thread, $text, $proposal );
		}
		if ( is_array( $proposal ) && array_key_exists( 'add', $proposal ) ) {
			return $this->extend( $thread, $text, $proposal );
		}
		$affirm = null === $proposal && self::affirms( $text );
		$refresh = null === $proposal && 1 === preg_match( '/^¿?(?:(?:quiero|necesito|puedes) )?(?:cotizar|cotiza|cotizame|cuanto cuesta|cuanto vale|cuanto es|(?:una )?cotizacion de) (?:mi |el |la )?(?:carrito|seleccion|bolsa|combo)[?.! ]*$/uD', trim( RoutineQuestion::fold( $text ) ) );
		if ( null === $proposal && ! $affirm && ! $doubt && ! $refresh ) {
			return array( 'status' => 'not_applicable' );
		}
		$cart = $this->carts->current( $thread->id );
		if ( null === $cart ) {
			// Un «sí» sin cotización viva ni propuesta abierta no es asunto de esta clase: el flujo normal lo atiende.
			if ( ( $affirm || $doubt ) && ! $open ) {
				return array( 'status' => 'not_applicable' );
			}
			return $this->clarify( $open ? 'offer_expired' : 'no_context', $open ? 'expired' : 'ask', null, array() );
		}
		if ( $doubt ) {
			return $this->doubt( $cart, $state );
		}
		if ( $refresh && 'approved' !== ( $state['kind'] ?? '' ) ) {
			$wanted = array_map( static fn( CartLine $line ): int => $line->quantity, $cart->lines );
			$check = $this->recheck( $cart, $wanted );
			if ( array() !== $check['stock'] ) {
				return $this->clarify( 'stock_changed', 'stock', $cart, $check['stock'] );
			}
			$changed = array() !== $check['price'];
			return $this->requote( $cart, $wanted, $changed ? 'price_changed' : 'unchanged', $changed );
		}
		if ( $refresh ) {
			return array( 'status' => 'duplicate', 'reason' => 'already_approved', 'settled' => $state['settled'] );
		}
		return $affirm ? $this->accept( $cart, $state ) : $this->propose( $cart, $state, $proposal );
	}

	/**
	 * Un «sí» dudoso («¿Sí?», «Sí 👎»): nunca aprueba. Con la propuesta vigente de esta cotización se vuelve a pedir la
	 * confirmación sin cotizar de nuevo (queda como propuesta renovada, no como aprobación); sin ella se aclara.
	 *
	 * @param Cart                                                                                         $cart Cotización vigente.
	 * @param array{kind:string,cart_id:string,version:int,valid:bool,customers:int,settled:bool}|null $state Último evento de la venta.
	 * @return array<string,mixed>
	 */
	private function doubt( Cart $cart, ?array $state ): array {
		if ( null !== $state && 'approved' === $state['kind'] && $state['cart_id'] === $cart->id && $state['version'] === $cart->version ) {
			// Ya está aprobada: una duda sobre un «sí» no es asunto de la venta.
			return array( 'status' => 'not_applicable' );
		}
		if ( null === $state || 'proposed' !== $state['kind'] || ! $state['valid'] ) {
			return $this->clarify( 'no_context', 'ask', $cart, array() );
		}
		if ( $state['cart_id'] !== $cart->id || $state['version'] !== $cart->version ) {
			return $this->clarify( 'version_changed', 'outdated', $cart, array_keys( $cart->lines ) );
		}
		$wanted = array();
		foreach ( $cart->lines as $index => $line ) {
			$wanted[ $index ] = $line->quantity;
		}
		$check = $this->recheck( $cart, $wanted );
		if ( array() !== $check['stock'] ) {
			return $this->clarify( 'stock_changed', 'stock', $cart, $check['stock'] );
		}
		return $this->requote( $cart, $wanted, array() !== $check['price'] ? 'price_changed' : 'ambiguous_yes', array() !== $check['price'] );
	}

	/**
	 * Compra nueva a partir de un mensaje de compra («quiero comprar X»): la cotización se escribe después, dentro de la
	 * transacción de `AssistCheckout` y solo si el asistente aún puede responder. Aquí no se escribe nada.
	 *
	 * Una negación («no quiero comprar el aceite»), una oferta que ya no se puede surtir, una forma inesperada o una
	 * cotización viva no abren compra: el turno sigue su flujo normal.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $text Mensaje de la clienta.
	 * @param array        $proposal `array{quote:list<array{product_id:int,quantity:int,variation_id?:int,variant_key?:string}>}`.
	 * @return array<string,mixed>
	 */
	private function seed( Conversation $thread, #[SensitiveParameter] string $text, array $proposal, ?Cart $current = null ): array {
		$none = array( 'status' => 'not_applicable' );
		$list = $proposal['quote'];
		if ( self::rejects( $text ) || array_keys( $proposal ) !== array( 'quote' ) || ! is_array( $list ) || ! array_is_list( $list ) || array() === $list
			|| count( $list ) > Cart::MAX_LINES || ( null === $current && null !== $this->carts->current( $thread->id ) ) ) {
			return $none;
		}
		$lines = array();
		foreach ( $list as $entry ) {
			if ( ! is_array( $entry ) || array() !== array_diff( array_keys( $entry ), array( 'product_id', 'variation_id', 'variant_key', 'quantity' ) ) ) {
				return $none;
			}
			$product   = $entry['product_id'] ?? null;
			$variation = $entry['variation_id'] ?? null;
			$key       = $entry['variant_key'] ?? null;
			$quantity  = $entry['quantity'] ?? null;
			if ( ! is_int( $product ) || $product < 1 || ( null !== $variation && ! is_int( $variation ) ) || ( null !== $key && ! is_string( $key ) )
				|| ! is_int( $quantity ) || $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
				return $none;
			}
			$offer = $this->catalog->find( $product, $variation, $key );
			if ( null === $offer || ! $offer->available || $offer->product_id !== $product || $offer->variation_id !== $variation
				|| $offer->variant_key !== $key || true !== ( $this->can_fulfill )( $offer, $quantity ) ) {
				return $none;
			}
			$lines[] = array(
				'product_id'   => $product,
				'variation_id' => $variation,
				'variant_key'  => $key,
				'quantity'     => $quantity,
			);
		}
		return array(
			'status'  => 'propose',
			'reason'  => 'new_selection',
			'section' => 'confirm',
			'lines'   => $lines,
			'changed' => true,
			'cart'    => $current,
			'seed'    => null === $current,
		);
	}

	/** Suma unidades de la misma variante y conserva todas las líneas de la versión leída. */
	private function extend( Conversation $thread, string $text, array $proposal ): array {
		$cart = $this->carts->current( $thread->id );
		if ( null === $cart || $cart->id !== ( $proposal['cart'] ?? null ) || $cart->version !== ( $proposal['version'] ?? null )
			|| ! is_array( $proposal['add'] ) || ! array_is_list( $proposal['add'] ) || array() === $proposal['add']
			|| count( $proposal['add'] ) > BuildSelection::MAX_LINES ) {
			return array( 'status' => 'not_applicable' );
		}
		// «El segundo» solo amplía un carrito si coincide con la oferta entregada en este hilo.
		if ( ! BuildSelection::requested( $text ) && $proposal !== WhatsAppOptions::selection(
			$thread, $cart, $text, $this->clock->now()->getTimestamp(),
			fn(): array => $this->threads->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - 8 ) )
		) ) {
			return array( 'status' => 'not_applicable' );
		}
		$lines = array();
		foreach ( $cart->lines as $line ) {
			$offer = $line->offer;
			$lines[] = array( 'product_id' => $offer->product_id, 'variation_id' => $offer->variation_id, 'variant_key' => $offer->variant_key, 'quantity' => $line->quantity );
		}
		foreach ( $proposal['add'] as $extra ) {
			if ( ! is_array( $extra ) || ! is_int( $extra['quantity'] ?? null ) || $extra['quantity'] < 1 || $extra['quantity'] > CartLine::MAX_QUANTITY ) {
				return array( 'status' => 'not_applicable' );
			}
			foreach ( $lines as $i => $line ) {
				if ( $line['product_id'] === ( $extra['product_id'] ?? null ) && ( $line['variation_id'] ?? null ) === ( $extra['variation_id'] ?? null )
					&& ( $line['variant_key'] ?? null ) === ( $extra['variant_key'] ?? null ) ) {
					$lines[ $i ]['quantity'] += $extra['quantity'];
					continue 2;
				}
			}
			$lines[] = $extra;
		}
		return $this->seed( $thread, $text, array( 'quote' => $lines ), $cart );
	}

	/**
	 * Referencias de la oferta vigente para el modelo: una por línea, con la forma de los resultados de herramienta.
	 *
	 * @param Cart $cart Cotización vigente.
	 * @return list<array<string,mixed>>
	 */
	public static function items( Cart $cart ): array {
		$items = array();
		foreach ( $cart->lines as $index => $line ) {
			$items[] = self::item( 'l' . ( $index + 1 ), $line->offer );
		}
		return $items;
	}

	/**
	 * Elemento de producto con la forma de los resultados de herramienta.
	 *
	 * @param string       $ref Referencia del elemento.
	 * @param ProductOffer $offer Oferta.
	 * @return array<string,mixed>
	 */
	public static function item( string $ref, ProductOffer $offer ): array {
		return array(
			'ref'         => $ref,
			'kind'        => 'product',
			'label'       => $offer->label,
			'price_cents' => $offer->price->cents,
			'available'   => $offer->available,
			'text'        => null,
			'source'      => null,
			'url'         => $offer->url,
			'entry_id'    => null,
			'product_id'  => $offer->product_id,
		);
	}

	/**
	 * Resuelve un «sí».
	 *
	 * @param Cart                                                                        $cart Cotización vigente.
	 * @param array{kind:string,cart_id:string,version:int,valid:bool,customers:int,settled:bool}|null $state Último evento de la venta.
	 * @return array<string,mixed>
	 */
	private function accept( Cart $cart, ?array $state ): array {
		if ( null === $state || 'stopped' === $state['kind'] || ( 'proposed' === $state['kind'] && ! $state['valid'] ) ) {
			// La propuesta no se entregó, quedó atrás o cambió el estado del hilo: el «sí» no le responde.
			return $this->clarify( 'no_context', 'ask', $cart, array() );
		}
		if ( $state['cart_id'] !== $cart->id || $state['version'] !== $cart->version ) {
			return $this->clarify( 'version_changed', 'outdated', $cart, array_keys( $cart->lines ) );
		}
		if ( 'approved' === $state['kind'] ) {
			return array(
				'status'  => 'duplicate',
				'reason'  => 'already_approved',
				'settled' => $state['settled'],
			);
		}
		$wanted = array();
		foreach ( $cart->lines as $index => $line ) {
			$wanted[ $index ] = $line->quantity;
		}
		$check = $this->recheck( $cart, $wanted );
		if ( array() !== $check['stock'] ) {
			return $this->clarify( 'stock_changed', 'stock', $cart, $check['stock'] );
		}
		if ( array() !== $check['price'] ) {
			return $this->requote( $cart, $wanted, 'price_changed' );
		}
		return array(
			'status'  => 'approved',
			'reason'  => 'approved',
			'cart'    => $cart,
			'indices' => array_keys( $cart->lines ),
		);
	}

	/**
	 * Resuelve una propuesta de líneas contra la oferta vigente.
	 *
	 * @param Cart                                                                        $cart Cotización vigente.
	 * @param array{kind:string,cart_id:string,version:int,valid:bool,customers:int,settled:bool}|null $state Último evento de la venta.
	 * @param mixed                                                                       $proposal Propuesta sin validar.
	 * @return array<string,mixed>
	 */
	private function propose( Cart $cart, ?array $state, mixed $proposal ): array {
		$all = array_keys( $cart->lines );
		if ( ! is_array( $proposal ) || array() !== array_diff( array_keys( $proposal ), array( 'lines', 'remove' ) ) ) {
			return $this->clarify( 'invalid_proposal', 'ask_options', $cart, $all );
		}
		$lines  = $proposal['lines'] ?? array();
		$remove = $proposal['remove'] ?? array();
		if ( ! is_array( $lines ) || ! is_array( $remove ) || ! array_is_list( $lines ) || ! array_is_list( $remove ) || ( array() === $lines && array() === $remove ) ) {
			return $this->clarify( 'invalid_proposal', 'ask_options', $cart, $all );
		}
		$wanted = array();
		foreach ( $cart->lines as $index => $line ) {
			$wanted[ $index ] = $line->quantity;
		}
		$touched = array();
		foreach ( $lines as $entry ) {
			if ( ! is_array( $entry ) || array() !== array_diff( array_keys( $entry ), array( 'ref', 'quantity' ) ) || ! is_string( $entry['ref'] ?? null ) ) {
				return $this->clarify( 'invalid_proposal', 'ask_options', $cart, $all );
			}
			$found = $this->resolve( $cart, $entry['ref'] );
			if ( is_array( $found ) ) {
				return $this->clarify( 'ambiguous_variant', 'ambiguous', $cart, $found );
			}
			if ( null === $found ) {
				return $this->clarify( 'unknown_reference', 'ask_options', $cart, $all );
			}
			if ( isset( $touched[ $found ] ) ) {
				return $this->clarify( 'invalid_proposal', 'ask_options', $cart, $all );
			}
			$touched[ $found ] = true;
			$quantity          = $entry['quantity'] ?? $wanted[ $found ];
			if ( ! is_int( $quantity ) || $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
				return $this->clarify( 'invalid_quantity', 'ask_options', $cart, $all );
			}
			$wanted[ $found ] = $quantity;
		}
		foreach ( $remove as $ref ) {
			$found = is_string( $ref ) ? $this->resolve( $cart, $ref ) : null;
			if ( is_array( $found ) ) {
				return $this->clarify( 'ambiguous_variant', 'ambiguous', $cart, $found );
			}
			if ( null === $found ) {
				return $this->clarify( ! is_string( $ref ) ? 'invalid_proposal' : 'unknown_reference', 'ask_options', $cart, $all );
			}
			if ( isset( $touched[ $found ] ) ) {
				return $this->clarify( 'invalid_proposal', 'ask_options', $cart, $all );
			}
			$touched[ $found ] = true;
			unset( $wanted[ $found ] );
		}
		if ( array() === $wanted ) {
			return $this->clarify( 'empty_selection', 'ask_options', $cart, $all );
		}
		$check = $this->recheck( $cart, $wanted );
		if ( array() !== $check['stock'] ) {
			return $this->clarify( 'stock_changed', 'stock', $cart, $check['stock'] );
		}
		$same = count( $wanted ) === count( $cart->lines );
		foreach ( $wanted as $index => $quantity ) {
			$same = $same && $quantity === $cart->lines[ $index ]->quantity;
		}
		if ( array() !== $check['price'] ) {
			return $this->requote( $cart, $wanted, 'price_changed' );
		}
		// La misma selección ya propuesta y entregada, o ya aprobada, es una repetición: no se escribe nada. La segunda
		// repetición de la clienta pasa a una asesora. Si el texto anterior no se entregó, se vuelve a proponer.
		if ( $same && null !== $state && $state['cart_id'] === $cart->id && $state['version'] === $cart->version ) {
			if ( 'approved' === $state['kind'] ) {
				return array(
					'status'  => 'duplicate',
					'reason'  => 'already_approved',
					'settled' => $state['settled'],
				);
			}
			if ( 'proposed' === $state['kind'] && $state['valid'] ) {
				if ( $state['customers'] >= self::REPEATS ) {
					return array(
						'status' => 'handoff',
						'reason' => 'repeated_proposal',
						'open'   => true,
					);
				}
				return array(
					'status' => 'duplicate',
					'reason' => 'already_proposed',
				);
			}
		}
		return $this->requote( $cart, $wanted, $same ? 'unchanged' : 'selection', ! $same );
	}

	/**
	 * Referencia de la oferta: posición de línea o producto con una sola línea.
	 *
	 * @param Cart   $cart Cotización vigente.
	 * @param string $ref Referencia del modelo o de la clienta.
	 * @return int|list<int>|null Posición, posiciones ambiguas o nulo si la oferta no la contiene.
	 */
	private function resolve( Cart $cart, string $ref ): int|array|null {
		if ( 1 === preg_match( '/^l([1-9][0-9]?)$/D', $ref, $found ) ) {
			$index = (int) $found[1] - 1;
			return isset( $cart->lines[ $index ] ) ? $index : null;
		}
		if ( 1 === preg_match( '/^p([1-9][0-9]{0,9})$/D', $ref, $found ) ) {
			$matches = array();
			foreach ( $cart->lines as $index => $line ) {
				if ( $line->offer->product_id === (int) $found[1] ) {
					$matches[] = $index;
				}
			}
			if ( array() === $matches ) {
				return null;
			}
			return 1 === count( $matches ) ? $matches[0] : $matches;
		}
		return null;
	}

	/**
	 * Compara la oferta cotizada con la de este momento, sin reservar nada.
	 *
	 * @param Cart           $cart Cotización vigente.
	 * @param array<int,int> $wanted Cantidad por posición.
	 * @return array{stock:list<int>,price:list<int>} Posiciones cuya oferta ya no se puede confirmar y las de precio distinto.
	 */
	private function recheck( Cart $cart, array $wanted ): array {
		$stock = array();
		$price = array();
		foreach ( $wanted as $index => $quantity ) {
			$old = $cart->lines[ $index ]->offer;
			$new = $this->catalog->find( $old->product_id, $old->variation_id, $old->variant_key );
			if ( null === $new || ! $new->available || $new->product_id !== $old->product_id || $new->variation_id !== $old->variation_id
				|| $new->variant_key !== $old->variant_key || true !== ( $this->can_fulfill )( $new, $quantity ) ) {
				$stock[] = $index;
				continue;
			}
			if ( $new->price->currency !== $old->price->currency || $new->price->cents !== $old->price->cents ) {
				$price[] = $index;
			}
		}
		return array(
			'stock' => $stock,
			'price' => $price,
		);
	}

	/**
	 * Selección por confirmar con la clienta.
	 *
	 * @param Cart           $cart Cotización vigente.
	 * @param array<int,int> $wanted Cantidad por posición.
	 * @param string         $reason Motivo.
	 * @param bool           $changed Si hay que cotizar de nuevo.
	 * @return array<string,mixed>
	 */
	private function requote( Cart $cart, array $wanted, string $reason, ?bool $changed = null ): array {
		$lines = array();
		foreach ( $wanted as $index => $quantity ) {
			$offer   = $cart->lines[ $index ]->offer;
			$lines[] = array(
				'product_id'   => $offer->product_id,
				'variation_id' => $offer->variation_id,
				'variant_key'  => $offer->variant_key,
				'quantity'     => $quantity,
			);
		}
		return array(
			'status'  => 'propose',
			'reason'  => $reason,
			'section' => 'price_changed' === $reason ? 'repriced' : 'confirm',
			'lines'   => $lines,
			'changed' => $changed ?? true,
			'cart'    => $cart,
		);
	}

	/**
	 * Pide aclarar.
	 *
	 * @param string    $reason Motivo.
	 * @param string    $section Sección de la plantilla.
	 * @param Cart|null $cart Cotización vigente, si la hay.
	 * @param array     $indices Posiciones que se muestran (lista de enteros).
	 * @return array<string,mixed>
	 */
	private function clarify( string $reason, string $section, ?Cart $cart, array $indices ): array {
		// Sin cotización no hay nada que listar: el texto cambia a la sección sin opciones.
		return array(
			'status'  => 'clarify',
			'reason'  => $reason,
			'section' => null === $cart && 'ask_options' === $section ? 'ask' : $section,
			'cart'    => $cart,
			'indices' => $indices,
		);
	}
}
