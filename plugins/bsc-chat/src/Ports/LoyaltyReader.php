<?php
/**
 * Lectura de fidelización limitada a la cuenta vinculada.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Consultas de solo lectura para atención al cliente. */
interface LoyaltyReader {
	/**
	 * Devuelve puntos e indicaciones de canje.
	 *
	 * @param string $thread Conversación verificada.
	 * @param int    $team Equipo autorizado.
	 * @return array{points:int,redeem_url:string,redeem_help:string}
	 */
	public function balance( string $thread, int $team ): array;

	/**
	 * Consulta el pedido vinculado al titular.
	 *
	 * @param string $thread Conversación verificada.
	 * @param int    $team Equipo autorizado.
	 * @param int    $order_id Pedido de showroom.
	 * @return array{order_id:int,initial_cents:int,balance_cents:int,currency:string,state:string,pickup:string}
	 */
	public function deposit( string $thread, int $team, int $order_id ): array;
}
