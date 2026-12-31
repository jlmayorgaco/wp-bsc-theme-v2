<?php
/**
 * VT11: adaptador del canje de Bubble Points para el chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Loyalty\ChatRedemption;
use BSC\Chat\Infrastructure\Configuration;
use Closure;

/**
 * Conecta `ChatRedemption` con `bsc_bp_redeem_for_request()` del plugin de puntos.
 *
 * `BSC_CHAT_POINTS_REDEEM` está apagada por omisión: apagada, el chat no lee saldo ni canjea. La clienta llega del
 * llamador (identidad verificada del hilo); este adaptador no la deduce del número ni de un correo escrito.
 */
final class ChatPointsRedeemer {
	public const FLAG = 'BSC_CHAT_POINTS_REDEEM';

	/** Bandera del canje en el chat y disponibilidad del sistema de puntos. */
	public static function enabled(): bool {
		return true === Configuration::flag( self::FLAG )['value'] && function_exists( 'bsc_bp_redeem_for_request' ) && function_exists( 'bsc_bp_get_balance' );
	}

	/**
	 * Canje idempotente con la forma que espera `ChatRedemption`.
	 *
	 * @param int    $customer Clienta verificada.
	 * @param int    $points Puntos del tramo.
	 * @param string $request_id Identificador de la propuesta.
	 * @param int    $expected Saldo mostrado en la propuesta.
	 * @return array<string,mixed>
	 */
	public static function redeem( int $customer, int $points, string $request_id, int $expected ): array {
		if ( ! self::enabled() ) {
			return array(
				'ok'    => false,
				'error' => 'disabled',
			);
		}
		$result = bsc_bp_redeem_for_request( $customer, $points, $request_id, $expected, 'chat_redeem' );
		if ( empty( $result['ok'] ) ) {
			return array(
				'ok'    => false,
				'error' => (string) ( $result['error'] ?? 'redeem_failed' ),
			);
		}
		return array(
			'ok'      => true,
			'code'    => (string) $result['coupon_code'],
			'cents'   => 100 * (int) $result['coupon_value'],
			'points'  => (int) $result['points_used'],
			'balance' => (int) $result['balance'],
			'replay'  => ! empty( $result['replay'] ),
		);
	}

	/**
	 * Caso de uso armado con la clienta verificada que entrega el llamador.
	 *
	 * @param Closure $customer `fn(): ?int`, por ejemplo `LinkThreads::recognise` del hilo.
	 * @param Closure $tiers `fn(): array` tramos de `config/coupons.php` (`PointsSource::tiers`).
	 */
	public static function use_case( Closure $customer, Closure $tiers ): ChatRedemption {
		return new ChatRedemption(
			static fn(): bool => self::enabled(),
			$customer,
			static fn( int $id ): int => (int) bsc_bp_get_balance( $id ),
			$tiers,
			static fn( int $id, int $points, string $request, int $expected ): array => self::redeem( $id, $points, $request, $expected ),
			static fn(): string => wp_generate_uuid4()
		);
	}
}
