<?php
/**
 * Carrito de la tienda en la sesión actual.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\ProductOffer;
use RuntimeException;

/** Adaptador sobre el carrito de WooCommerce de la sesión del navegador. */
interface StoreCart {
	/**
	 * Identificador opaco y estable de la sesión de compra.
	 */
	public function session_key(): string;

	/**
	 * Líneas actuales del carrito de la tienda.
	 *
	 * @return array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}>
	 */
	public function lines(): array;

	/**
	 * Indica si la tienda puede vender la cantidad total indicada.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad total que quedaría en el carrito.
	 */
	public function can_buy( ProductOffer $offer, int $quantity ): bool;

	/**
	 * Copia restaurable del carrito completo.
	 */
	public function snapshot(): mixed;

	/**
	 * Restaura una copia tomada con snapshot().
	 *
	 * @param mixed $snapshot Copia previa.
	 */
	public function restore( mixed $snapshot ): void;

	/**
	 * Escribe de inmediato el marcador «en curso» con la copia previa, antes del primer add().
	 * Si el proceso cae a mitad, la recuperación restaura esa copia en vez de sumar encima.
	 *
	 * @param string $link_id Enlace.
	 * @param mixed  $baseline Copia de snapshot() anterior a cualquier cambio de este canje.
	 */
	public function begin( string $link_id, mixed $baseline ): void;

	/**
	 * Copia previa guardada por begin() si quedó un canje sin terminar, o null.
	 *
	 * @param string $link_id Enlace.
	 */
	public function pending( string $link_id ): mixed;

	/**
	 * Agrega una línea sumando a la existente.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad a sumar.
	 * @throws RuntimeException Si la tienda rechaza la línea.
	 */
	public function add( ProductOffer $offer, int $quantity ): void;

	/**
	 * Marca en la misma sesión del carrito que el enlace ya se aplicó.
	 *
	 * @param string $link_id Enlace.
	 */
	public function mark_applied( string $link_id ): void;

	/**
	 * Indica si esta sesión ya aplicó el enlace.
	 *
	 * @param string $link_id Enlace.
	 */
	public function applied( string $link_id ): bool;
}
