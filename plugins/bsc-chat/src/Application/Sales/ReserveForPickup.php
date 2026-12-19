<?php
/**
 * Consultar y apartar existencias del showroom para recoger.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;

/** Casos de uso de existencia y apartado en el showroom. */
final readonly class ReserveForPickup {
	/** Máximo de unidades por apartado. */
	public const MAX_UNITS = 2;

	/** Plazo máximo del apartado, en segundos (48 horas). */
	public const MAX_HOLD = 172800;

	/**
	 * Recibe las dependencias. Los cierres son los métodos de `ShowroomStock`: así la
	 * aplicación no depende de Infrastructure. Solo mueven el stock del showroom (la
	 * «tienda»); el de la tienda en línea (la «bodega») nunca se toca.
	 *
	 * @param Clock   $clock Reloj UTC.
	 * @param Closure $enabled Indica si el módulo está encendido.
	 * @param Closure $verified Clienta de la conversación solo si su identidad está verificada.
	 * @param Closure $units Unidades libres en el showroom, o null si el producto no se vende allí.
	 * @param Closure $reserve Aparta de forma atómica: duplicado, límites, existencia y registro.
	 * @param Closure $release_due Libera los apartados vencidos de forma idempotente.
	 * @param Closure $active_for Apartado activo de la clienta para un producto y variante.
	 * @param Closure $close Cierra un apartado activo como recogido o cancelado.
	 * @phpstan-param Closure():bool $enabled
	 * @phpstan-param Closure(string,int):?int $verified Hilo y equipo.
	 * @phpstan-param Closure(int,string):?int $units Producto y variante ('' si no hay). Lanza invalid_request si el producto exige variante y no llega.
	 * @phpstan-param Closure(int,int,string,int,int,int):array{state:string,id:string,expires_at:int,quantity:int} $reserve Clienta, producto, variante, unidades, ahora y vencimiento; estado reserved, already_reserved (con los datos originales), sold_out o limit.
	 * @phpstan-param Closure(int,int):int $release_due Ahora y máximo por pasada.
	 * @phpstan-param Closure(int,int,string):?array{id:string,expires_at:int,quantity:int} $active_for Clienta, producto y variante.
	 * @phpstan-param Closure(string,string,int,?int):string $close Apartado, `collected` o `cancelled`, ahora y clienta dueña (null si lo cierra el equipo); devuelve el estado final, `not_found` o `not_active`.
	 */
	public function __construct(
		private Clock $clock,
		private Closure $enabled,
		private Closure $verified,
		private Closure $units,
		private Closure $reserve,
		private Closure $release_due,
		private Closure $active_for,
		private Closure $close
	) {}

	/**
	 * Informa si hay unidades en el showroom. Sin ellas se ofrece el envío.
	 *
	 * Con el hilo, una clienta que ya tiene la unidad apartada ve su apartado, no el envío.
	 *
	 * @param int         $product_id Producto.
	 * @param string|null $variant_key Variante.
	 * @param string|null $thread Conversación, para reconocer un apartado propio.
	 * @param int         $team Equipo autorizado del hilo.
	 * @return array{state:string,units:int,reservation_id?:string,expires_at?:int} `in_showroom`, `reserved` u `offer_shipping`.
	 * @throws OperationRejected Si el módulo está apagado o los datos son inválidos.
	 */
	public function availability( int $product_id, ?string $variant_key = null, ?string $thread = null, int $team = 0 ): array {
		$this->guard();
		$variant = self::variant( $variant_key );
		self::product( $product_id );
		$units = ( $this->units )( $product_id, $variant ) ?? 0;
		if ( null !== $thread && $team > 0 && CommandInput::uuid( $thread ) ) {
			$customer = ( $this->verified )( $thread, $team );
			$mine     = null !== $customer && $customer > 0 ? ( $this->active_for )( $customer, $product_id, $variant ) : null;
			if ( null !== $mine ) {
				return array(
					'state'          => 'reserved',
					'units'          => $units,
					'reservation_id' => $mine['id'],
					'expires_at'     => $mine['expires_at'],
				);
			}
		}
		return $units > 0
			? array(
				'state' => 'in_showroom',
				'units' => $units,
			)
			: array(
				'state' => 'offer_shipping',
				'units' => 0,
			);
	}

	/**
	 * Aparta unidades del showroom a una clienta con identidad verificada.
	 *
	 * Repetir el apartado de la misma clienta devuelve el original sin descontar otra vez,
	 * incluso si era la última unidad.
	 *
	 * @param string            $thread Conversación.
	 * @param int               $team Equipo autorizado.
	 * @param int               $product_id Producto.
	 * @param string|null       $variant_key Variante.
	 * @param int               $quantity Unidades, de 1 a MAX_UNITS.
	 * @param DateTimeImmutable $until Hora de vencimiento.
	 * @return array{state:string,reservation_id:string,expires_at:int,quantity:int} `reserved` u `offer_shipping`.
	 * @throws OperationRejected Si falta identidad, se pasa un límite o los datos son inválidos.
	 */
	public function reserve( string $thread, int $team, int $product_id, ?string $variant_key, int $quantity, DateTimeImmutable $until ): array {
		$this->guard();
		$variant = self::variant( $variant_key );
		self::product( $product_id );
		if ( ! CommandInput::uuid( $thread ) || $team < 1 || $quantity < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( $quantity > self::MAX_UNITS ) {
			throw new OperationRejected( 'limit_exceeded' );
		}
		$now     = $this->clock->now()->getTimestamp();
		$expires = $until->getTimestamp();
		if ( $expires <= $now || $expires - $now > self::MAX_HOLD ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$customer = ( $this->verified )( $thread, $team );
		if ( null === $customer || $customer < 1 ) {
			throw new OperationRejected( 'identity_required' );
		}
		$result = ( $this->reserve )( $customer, $product_id, $variant, $quantity, $now, $expires );
		return match ( $result['state'] ) {
			'reserved', 'already_reserved' => array(
				'state'          => 'reserved',
				'reservation_id' => $result['id'],
				'expires_at'     => $result['expires_at'],
				'quantity'       => $result['quantity'],
			),
			'sold_out'                     => array(
				'state'          => 'offer_shipping',
				'reservation_id' => '',
				'expires_at'     => 0,
				'quantity'       => 0,
			),
			'limit'                        => throw new OperationRejected( 'limit_exceeded' ),
			default                        => throw new OperationRejected( 'unavailable' ),
		};
	}

	/**
	 * Cierra el apartado porque la clienta recogió la unidad. No devuelve stock: salió del showroom.
	 *
	 * La venta presencial de una unidad apartada debe pasar por aquí (la autorización es del adaptador).
	 * Es idempotente. Si el apartado ya se liberó, la unidad pudo venderse a otra persona y se rechaza.
	 *
	 * @param string $reservation_id Apartado.
	 * @return string `collected`.
	 * @throws OperationRejected Con `not_found` o `not_active`.
	 */
	public function collect( string $reservation_id ): string {
		$this->guard();
		return $this->finish( $reservation_id, 'collected', null );
	}

	/**
	 * Cancela el apartado de la propia clienta y libera la unidad exactamente una vez.
	 *
	 * @param string $thread Conversación.
	 * @param int    $team Equipo autorizado.
	 * @param string $reservation_id Apartado.
	 * @return string `cancelled`.
	 * @throws OperationRejected Con `identity_required`, `not_found` o `not_active`.
	 */
	public function cancel( string $thread, int $team, string $reservation_id ): string {
		$this->guard();
		if ( ! CommandInput::uuid( $thread ) || $team < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$customer = ( $this->verified )( $thread, $team );
		if ( null === $customer || $customer < 1 ) {
			throw new OperationRejected( 'identity_required' );
		}
		return $this->finish( $reservation_id, 'cancelled', $customer );
	}

	/**
	 * Libera los apartados vencidos para que la unidad vuelva a estar disponible.
	 *
	 * @param int $limit Máximo por pasada.
	 * @return int Apartados liberados.
	 * @throws OperationRejected Si el módulo está apagado.
	 */
	public function expire( int $limit = 100 ): int {
		$this->guard();
		return ( $this->release_due )( $this->clock->now()->getTimestamp(), max( 1, min( 500, $limit ) ) );
	}

	/**
	 * Cierra un apartado y traduce el resultado.
	 *
	 * @param string   $reservation_id Apartado.
	 * @param string   $mode `collected` o `cancelled`.
	 * @param int|null $customer Dueña, o null si cierra el equipo.
	 * @throws OperationRejected Con `invalid_request`, `not_found` o `not_active`.
	 */
	private function finish( string $reservation_id, string $mode, ?int $customer ): string {
		if ( ! CommandInput::uuid( $reservation_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = ( $this->close )( $reservation_id, $mode, $this->clock->now()->getTimestamp(), $customer );
		if ( $mode === $state ) {
			return $state;
		}
		throw new OperationRejected( 'not_found' === $state ? 'not_found' : 'not_active' );
	}

	/**
	 * Con el módulo apagado no se lee ni se escribe inventario.
	 *
	 * @throws OperationRejected Con `unavailable` si el módulo está apagado.
	 */
	private function guard(): void {
		if ( true !== ( $this->enabled )() ) {
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Valida el producto.
	 *
	 * @param int $product_id Producto.
	 * @throws OperationRejected Si es inválido.
	 */
	private static function product( int $product_id ): void {
		if ( $product_id < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
	}

	/**
	 * Normaliza la variante a una clave segura o cadena vacía.
	 *
	 * @param string|null $variant_key Variante.
	 * @throws OperationRejected Si la clave no es válida.
	 */
	private static function variant( ?string $variant_key ): string {
		if ( null === $variant_key ) {
			return '';
		}
		if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/D', $variant_key ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $variant_key;
	}
}
