<?php
/**
 * Matriz de capacidades por canal y cuenta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** CAN06: lo que admite una cuenta en un momento dado. La única fuente de formatos, límites, ventana y notas de voz. */
interface ChannelCapabilities {
	/**
	 * Evalúa la matriz de una cuenta.
	 *
	 * @param string               $channel Canal.
	 * @param string               $account Cuenta empresarial.
	 * @param string               $window Estado de la ventana (`open`, `closing`, `closed`, `unknown`, `none`).
	 * @param array<string,mixed>  $context Hechos del hilo: `granted`, `payment`, `product_eligible`.
	 * @return array<string,mixed>
	 */
	public function capabilities( string $channel, string $account, string $window = 'open', array $context = array() ): array;
}
