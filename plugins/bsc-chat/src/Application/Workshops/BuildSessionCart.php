<?php
/**
 * Kit de una sesión de taller convertido en cotización.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\WorkshopBookings;
use Closure;

/**
 * Toma la lista curada de la sesión (`kit`), quita lo que la clienta ya tiene y pasa al cotizador solo las líneas elegidas.
 *
 * - Solo para una plaza `confirmed` y pagada del hilo. No exige asistencia (el kit sirve antes de la sesión) ni la infiere.
 * - La entrada al taller nunca es una línea: un producto que Talleres reconoce como entrada se descarta (`is_ticket`). El kit
 *   son productos físicos; quedan separados de las plazas.
 * - La clienta debe haber visto el kit vigente (`seen` = huella de `fingerprint`). Si el personal lo cambió, no se cotiza:
 *   se devuelve el kit nuevo (`changed`).
 * - Una variante agotada, retirada o sin existencias para la cantidad se omite y se informa (`unavailable`). Nunca se
 *   sustituye por otra ni se da por confirmada. Si ninguna línea elegida se puede cotizar, no se escribe nada.
 * - La cotización la crea `QuoteCart` (precios y existencias de hoy). Aprobarla sigue siendo de `ConfirmSelection`: la clienta
 *   dice «sí» sobre lo que ve. Esta clase no confirma ni cobra.
 * - La cotización queda marcada con su origen de taller (`origin`, un evento interno del hilo: `origin_text`). Sin esa marca
 *   devuelve `origin_failed` y quien llama no debe presentarla: repetir la misma petición reintenta la marca.
 *
 * Resultados (`status`): `quoted`, `nothing_to_quote` (ya tiene todo), `unavailable` (nada se puede cotizar), `changed`,
 * `not_booked`, `no_kit`, `invalid`, `rejected` (con `reason` del cotizador) y `origin_failed`.
 */
final class BuildSessionCart {
	/** Referencias que la clienta puede descartar como máximo. */
	public const MAX_HAVE = 20;

	/**
	 * Recibe los puertos y las lecturas.
	 *
	 * @param WorkshopBookings $books Lectura del pedido y sus plazas.
	 * @param Catalog          $catalog Oferta pública de este momento.
	 * @param QuoteCart        $quote Cotizador.
	 * @param Closure          $kit Lista curada de una sesión.
	 * @param Closure          $can_fulfill Lectura de existencias para una oferta y una cantidad, sin reservar.
	 * @param Closure          $is_ticket Indica si un producto es la entrada a un taller.
	 * @param Closure          $origin Marca la cotización con su origen de taller.
	 * @phpstan-param Closure(int,string):list<array<string,mixed>> $kit
	 * @phpstan-param Closure(ProductOffer,int):bool $can_fulfill
	 * @phpstan-param Closure(int):bool $is_ticket
	 * @phpstan-param Closure(Cart,array<string,mixed>):bool $origin
	 */
	public function __construct(
		private WorkshopBookings $books,
		private Catalog $catalog,
		private QuoteCart $quote,
		private Closure $kit,
		private Closure $can_fulfill,
		private Closure $is_ticket,
		private Closure $origin
	) {}

	/**
	 * Huella de una lista de kit. Cambia con cualquier producto, variante, cantidad o regla de la lista.
	 *
	 * @param list<array<string,mixed>> $kit Entradas del kit.
	 */
	public static function fingerprint( array $kit ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Application no depende de WordPress.
		$json = (string) json_encode( $kit, JSON_UNESCAPED_UNICODE );
		return substr( hash( 'sha256', $json ), 0, 16 );
	}

	/**
	 * Texto del evento interno que marca el origen de taller de la cotización. Sin datos personales.
	 *
	 * @param array<string,mixed> $origin Origen devuelto por `handle`.
	 */
	public static function origin_text( array $origin ): string {
		return 'Origen taller · taller ' . (int) ( $origin['workshop_id'] ?? 0 ) . ' sesión ' . (string) ( $origin['slot_key'] ?? '' )
			. ' · pedido ' . (int) ( $origin['order_id'] ?? 0 ) . ' · kit ' . (string) ( $origin['kit'] ?? '' );
	}

	/**
	 * Cotiza las líneas elegidas del kit.
	 *
	 * @param string   $thread_id Hilo.
	 * @param int      $version Versión del hilo.
	 * @param int      $cart_version Versión previa de la cotización, o cero.
	 * @param int      $order_id Pedido con la plaza.
	 * @param int      $workshop_id Taller.
	 * @param string   $slot_key Horario.
	 * @param string[] $have Referencias del kit que la clienta ya tiene.
	 * @param string   $seen Huella del kit que la clienta vio.
	 * @return array<string,mixed>
	 */
	public function handle( string $thread_id, int $version, int $cart_version, int $order_id, int $workshop_id, string $slot_key, array $have, string $seen ): array {
		$order = $this->books->order( $order_id );
		$line  = null;
		foreach ( null === $order ? array() : $order['lines'] as $candidate ) {
			if ( $candidate['workshop_id'] === $workshop_id && $candidate['slot_key'] === $slot_key ) {
				$line = $candidate;
			}
		}
		if ( null === $order || '' === $thread_id || $order['thread_id'] !== $thread_id || null === $line || true !== $order['paid'] || WorkshopBookings::CONFIRMED !== $line['state'] ) {
			return $this->done( 'not_booked' );
		}
		$kit = $this->clean( ( $this->kit )( $workshop_id, $slot_key ) );
		if ( array() === $kit ) {
			return $this->done( 'no_kit' );
		}
		$hash = self::fingerprint( $kit );
		if ( $seen !== $hash ) {
			return $this->done( 'changed', array( 'kit' => $kit ), $hash );
		}
		$refs = array_column( $kit, 'ref' );
		if ( count( $have ) > self::MAX_HAVE || array() !== array_filter( $have, static fn( mixed $ref ): bool => ! is_string( $ref ) || ! in_array( $ref, $refs, true ) ) ) {
			return $this->done( 'invalid', array(), $hash );
		}
		$have   = array_values( array_unique( $have ) );
		$lines  = array();
		$missed = array();
		$chosen = array();
		foreach ( $kit as $entry ) {
			if ( in_array( $entry['ref'], $have, true ) ) {
				continue;
			}
			$chosen[] = $entry['ref'];
			if ( true === ( $this->is_ticket )( $entry['product_id'] ) ) {
				// La entrada al taller no es un producto de kit: queda fuera, no se cotiza.
				$missed[] = $entry['ref'];
				continue;
			}
			$quantity = $entry['quantity'] * ( $entry['per_seat'] ? $line['seats'] : 1 );
			$offer    = $quantity > CartLine::MAX_QUANTITY ? null : $this->catalog->find( $entry['product_id'], $entry['variation_id'], $entry['variant_key'] );
			if ( null === $offer || ! $offer->available || $offer->product_id !== $entry['product_id'] || $offer->variation_id !== $entry['variation_id']
				|| $offer->variant_key !== $entry['variant_key'] || true !== ( $this->can_fulfill )( $offer, $quantity ) ) {
				$missed[] = $entry['ref'];
				continue;
			}
			$lines[] = array(
				'product_id'   => $entry['product_id'],
				'variation_id' => $entry['variation_id'],
				'variant_key'  => $entry['variant_key'],
				'quantity'     => $quantity,
			);
		}
		$extra = array(
			'have'        => $have,
			'unavailable' => $missed,
		);
		if ( array() === $chosen ) {
			return $this->done( 'nothing_to_quote', $extra, $hash );
		}
		if ( array() === $lines ) {
			return $this->done( 'unavailable', $extra, $hash );
		}
		try {
			$cart = $this->quote->handle( $thread_id, $version, $cart_version, $lines );
		} catch ( OperationRejected $rejected ) {
			return $this->done( 'rejected', $extra + array( 'reason' => $rejected->reason ), $hash );
		}
		$origin = array(
			'kind'        => 'workshop',
			'workshop_id' => $workshop_id,
			'slot_key'    => $slot_key,
			'order_id'    => $order_id,
			'kit'         => $hash,
		);
		if ( true !== ( $this->origin )( $cart, $origin ) ) {
			return $this->done( 'origin_failed', $extra + array( 'cart' => $cart ), $hash );
		}
		return $this->done(
			'quoted',
			$extra + array(
				'cart'   => $cart,
				'origin' => $origin,
			),
			$hash
		);
	}

	/**
	 * Descarta lo que no tenga la forma del kit.
	 *
	 * @param list<array<string,mixed>> $raw Lista leída.
	 * @return list<array{ref:string,product_id:int,variation_id:?int,variant_key:?string,quantity:int,per_seat:bool}>
	 */
	private function clean( array $raw ): array {
		$kit  = array();
		$refs = array();
		foreach ( $raw as $entry ) {
			$ref = $entry['ref'] ?? null;
			$pid = $entry['product_id'] ?? null;
			$var = $entry['variation_id'] ?? null;
			$key = $entry['variant_key'] ?? null;
			$qty = $entry['quantity'] ?? null;
			$per = $entry['per_seat'] ?? false;
			if ( ! is_string( $ref ) || 1 !== preg_match( '/^k[1-9][0-9]?$/D', $ref ) || isset( $refs[ $ref ] ) || ! is_int( $pid ) || $pid < 1
				|| ( null !== $var && ! is_int( $var ) ) || ( null !== $key && ! is_string( $key ) ) || ! is_int( $qty ) || $qty < 1 || $qty > CartLine::MAX_QUANTITY || ! is_bool( $per ) ) {
				continue;
			}
			$refs[ $ref ] = true;
			$kit[]        = array(
				'ref'          => $ref,
				'product_id'   => $pid,
				'variation_id' => $var,
				'variant_key'  => $key,
				'quantity'     => $qty,
				'per_seat'     => $per,
			);
		}
		return $kit;
	}

	/**
	 * Resultado con la forma fija.
	 *
	 * @param string              $status Estado.
	 * @param array<string,mixed> $extra Datos del estado.
	 * @param string              $hash Huella del kit vigente.
	 * @return array<string,mixed>
	 */
	private function done( string $status, array $extra = array(), string $hash = '' ): array {
		return array(
			'status' => $status,
			'print'  => $hash,
		) + $extra;
	}
}
