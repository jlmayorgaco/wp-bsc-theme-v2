<?php
/**
 * Contexto de página y carrito de la visitante del chat web.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use Closure;
use Throwable;

/**
 * Guarda qué está mirando la visitante (un producto o una categoría de la tienda) y qué hay en su carrito.
 *
 * El navegador solo aporta un tipo y un identificador entero. Nada más: ni HTML, ni URL, ni nombre, ni precio.
 * El tipo debe ser uno de la lista cerrada y el identificador se resuelve contra WooCommerce; la etiqueta que
 * se guarda es la del catálogo, limpia de marcado y de caracteres de control. Un producto despublicado, un
 * inexistente y una categoría de otra taxonomía son lo mismo: `not_found`.
 *
 * Quién lo lea (la asesora, el asistente) debe tratarlo como un dato y no como una instrucción: `current()` solo
 * devuelve valores de una forma cerrada y los vuelve a comprobar contra el catálogo cada vez que se leen, así que
 * un almacén alterado, un producto que dejó de ser público o un contexto vencido no llegan a nadie.
 *
 * El carrito se resume en identificadores y cantidades (sin precios ni nombres): las etiquetas se leen del
 * catálogo al mostrarlas. No guarda la clave de sesión de la tienda ni nada con lo que se pueda localizar el carrito.
 */
final class PageContext {
	/** Tipos de página admitidos. */
	public const KINDS = array( 'product', 'category' );
	/** Segundos que vale un contexto sin actualizarse. */
	public const TTL = 1800;

	private const SID       = '/^[0-9a-f]{32}$/D';
	private const MAX_ID    = 2147483647;
	private const MAX_LINES = 20;

	/**
	 * Conecta la tienda y el almacén.
	 *
	 * @param Closure $product `fn(int $id): ?array{label:string}` producto público o null.
	 * @param Closure $category `fn(int $id): ?array{label:string}` categoría de producto o null.
	 * @param Closure $read `fn(string $sid): ?array` lectura del almacén por sesión de chat.
	 * @param Closure $write `fn(string $sid, array $data, int $ttl): void` escritura con vida en segundos.
	 * @param Closure $lines `fn(): array` líneas del carrito de la sesión de tienda de la petición (ver StoreCart::lines()).
	 * @param Clock   $clock Reloj UTC.
	 * @phpstan-param Closure(int):?array{label:string} $product
	 * @phpstan-param Closure(int):?array{label:string} $category
	 * @phpstan-param Closure(string):?array<string,mixed> $read
	 * @phpstan-param Closure(string,array<string,mixed>,int):void $write
	 * @phpstan-param Closure():list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}> $lines
	 */
	public function __construct(
		private readonly Closure $product,
		private readonly Closure $category,
		private readonly Closure $read,
		private readonly Closure $write,
		private readonly Closure $lines,
		private readonly Clock $clock
	) {}

	/**
	 * Valida y guarda el contexto de una sesión.
	 *
	 * @param string $sid Sesión de chat, ya verificada por quien llama.
	 * @param mixed  $kind Tipo de página que dice el navegador.
	 * @param mixed  $id Identificador que dice el navegador.
	 * @param int    $user Usuario de WordPress con sesión iniciada, o 0. Solo lo da quien llama y solo tras un nonce válido: nunca el cliente.
	 * @return array{kind:string,id:int,label:string,units:int,lines:int}
	 * @throws OperationRejected Con `invalid_request`, `not_found` o `unavailable`.
	 */
	public function record( string $sid, mixed $kind, mixed $id, int $user = 0 ): array {
		if ( 1 !== preg_match( self::SID, $sid ) || ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true )
			|| ! is_int( $id ) || $id < 1 || $id > self::MAX_ID || $user < 0 || $user > self::MAX_ID ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$label = $this->label( $kind, $id );
		if ( null === $label ) {
			throw new OperationRejected( 'not_found' );
		}
		$cart = $this->cart();
		try {
			( $this->write )(
				$sid,
				array(
					'v'    => 1,
					'kind' => $kind,
					'id'   => $id,
					'at'   => $this->now(),
					'user' => $user,
					'cart' => $cart,
				),
				self::TTL
			);
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'kind'  => $kind,
			'id'    => $id,
			'label' => $label,
			'units' => array_sum( array_column( $cart, 'quantity' ) ),
			'lines' => count( $cart ),
		);
	}

	/**
	 * Contexto vigente de una sesión, o null.
	 *
	 * @param string $sid Sesión de chat.
	 * @return array{kind:string,id:int,label:string,cart:list<array{product_id:int,variation_id:?int,quantity:int}>,units:int,customer_signed_in:bool,customer_id:?int}|null
	 */
	public function current( string $sid ): ?array {
		if ( 1 !== preg_match( self::SID, $sid ) ) {
			return null;
		}
		try {
			$data = ( $this->read )( $sid );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! is_string( $data['kind'] ?? null ) || ! in_array( $data['kind'], self::KINDS, true )
			|| ! is_int( $data['id'] ?? null ) || $data['id'] < 1 || $data['id'] > self::MAX_ID || ! is_int( $data['at'] ?? null )
			|| ! is_int( $data['user'] ?? 0 ) || ( $data['user'] ?? 0 ) < 0 || $this->now() - $data['at'] >= self::TTL || $data['at'] > $this->now() + 60 || ! is_array( $data['cart'] ?? null ) ) {
			return null;
		}
		try {
			$label = $this->label( $data['kind'], $data['id'] );
		} catch ( OperationRejected $error ) {
			return null;
		}
		if ( null === $label ) {
			return null;
		}
		$cart = array();
		foreach ( array_slice( $data['cart'], 0, self::MAX_LINES ) as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['product_id'] ?? null ) || $row['product_id'] < 1 || ! is_int( $row['quantity'] ?? null ) || $row['quantity'] < 1 || $row['quantity'] > 999
				|| ( null !== ( $row['variation_id'] ?? null ) && ( ! is_int( $row['variation_id'] ) || $row['variation_id'] < 1 ) ) ) {
				return null;
			}
			$cart[] = array(
				'product_id'   => $row['product_id'],
				'variation_id' => $row['variation_id'] ?? null,
				'quantity'     => $row['quantity'],
			);
		}
		return array(
			'kind'               => $data['kind'],
			'id'                 => $data['id'],
			'label'              => $label,
			'cart'               => $cart,
			'units'              => array_sum( array_column( $cart, 'quantity' ) ),
			'customer_signed_in' => ( $data['user'] ?? 0 ) > 0,
			'customer_id'        => ( $data['user'] ?? 0 ) > 0 ? $data['user'] : null,
		);
	}

	/**
	 * Etiqueta pública y limpia de la página, o null si no es pública.
	 *
	 * @param string $kind Tipo validado.
	 * @param int    $id Identificador validado.
	 * @throws OperationRejected Con `unavailable` si la tienda no responde.
	 */
	private function label( string $kind, int $id ): ?string {
		try {
			$found = 'product' === $kind ? ( $this->product )( $id ) : ( $this->category )( $id );
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! is_array( $found ) || ! is_string( $found['label'] ?? null ) ) {
			return null;
		}
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[\p{C}<>\x{2028}\x{2029}]/u', ' ', $found['label'] ) ) );
		return '' === $clean ? null : mb_substr( $clean, 0, 120, 'UTF-8' );
	}

	/**
	 * Resumen del carrito en identificadores y cantidades. Una tienda sin carrito da una lista vacía.
	 *
	 * @return list<array{product_id:int,variation_id:?int,quantity:int}>
	 */
	private function cart(): array {
		try {
			$rows = ( $this->lines )();
		} catch ( Throwable $error ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $rows, 0, self::MAX_LINES ) as $row ) {
			$out[] = array(
				'product_id'   => (int) $row['product_id'],
				'variation_id' => isset( $row['variation_id'] ) ? (int) $row['variation_id'] : null,
				'quantity'     => min( 999, max( 1, (int) $row['quantity'] ) ),
			);
		}
		return $out;
	}

	/** Segundos Unix del reloj. */
	private function now(): int {
		return (int) $this->clock->now()->format( 'U' );
	}
}
