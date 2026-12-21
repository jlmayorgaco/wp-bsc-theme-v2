<?php
/**
 * Liberación manual de un pedido en revisión de envío.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use Closure;

/**
 * Salida de `BindOrder::HOLD`: una persona con la capacidad del equipo revisa el pedido y libera esa tarifa exacta.
 * Queda constancia en el pedido (nota y persona), la liberación vale solo para la tarifa marcada y repetirla no hace nada nuevo.
 * Ni la nota ni el aviso al equipo llevan direcciones ni montos.
 */
final class ShippingRelease {
	public const ACTION = 'bsc_chat_release_shipping';
	public const BY     = '_bsc_chat_shipping_released_by';

	/**
	 * @param Closure $can Capacidad de la persona: `fn(int $user): bool`.
	 */
	public function __construct( private readonly Closure $can ) {}

	/** Cuelga el panel del pedido y la acción administrativa. */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ), 10, 0 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'panel' ), 10, 1 );
	}

	/**
	 * Libera el pedido. Sin capacidad, sin marca de revisión o con pedido inexistente no cambia nada.
	 *
	 * @param int $order_id Pedido en revisión.
	 * @param int $user Persona que libera.
	 * @return bool Verdadero si el pedido queda liberado (también si ya lo estaba).
	 */
	public function release( int $order_id, int $user ): bool {
		if ( $user < 1 || true !== ( $this->can )( $user ) ) {
			return false;
		}
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! is_object( $order ) ) {
			return false;
		}
		$hold = (string) $order->get_meta( WooCheckout::HOLD );
		if ( '' === $hold ) {
			return false;
		}
		if ( $hold === (string) $order->get_meta( WooCheckout::RELEASE ) ) {
			return true;
		}
		$order->update_meta_data( WooCheckout::RELEASE, $hold );
		$order->update_meta_data( self::BY, (string) $user );
		$order->add_order_note( 'Revisión de envío liberada por la usuaria #' . $user . '.' );
		$order->save();
		return true;
	}

	/** Atiende el formulario del pedido con nonce y capacidad. */
	public function handle(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$nonce    = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? wp_unslash( $_POST['_wpnonce'] ) : ''; // phpcs:ignore WordPress.Security
		$done     = false !== wp_verify_nonce( $nonce, self::ACTION . $order_id ) && $this->release( $order_id, get_current_user_id() );
		wp_safe_redirect( (string) add_query_arg( 'bsc_released', $done ? '1' : '0', (string) wp_get_referer() ) );
		exit;
	}

	/**
	 * Botón en la pantalla del pedido, solo si hay revisión pendiente y la persona puede liberarla.
	 *
	 * @param object $order Pedido.
	 */
	public function panel( $order ): void {
		if ( ! is_object( $order ) || '' === (string) $order->get_meta( WooCheckout::HOLD ) || (string) $order->get_meta( WooCheckout::HOLD ) === (string) $order->get_meta( WooCheckout::RELEASE ) || true !== ( $this->can )( get_current_user_id() ) ) {
			return;
		}
		$id = (int) $order->get_id();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p><strong>' . esc_html__( 'Envío en revisión', 'bsc-2-0' ) . '</strong></p>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="order_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( self::ACTION . $id );
		echo '<button type="submit" class="button">' . esc_html__( 'Liberar con la tarifa actual', 'bsc-2-0' ) . '</button></form>';
	}
}
