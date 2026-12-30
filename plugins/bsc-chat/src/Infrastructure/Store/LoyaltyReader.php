<?php
/**
 * Lecturas privadas de fidelización y abonos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\LoyaltyReader as ReaderPort;
use Closure;
use WC_Order;
use wpdb;

/** Lee exclusivamente vínculos verificados y pedidos del mismo titular. */
final readonly class LoyaltyReader implements ReaderPort {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param wpdb         $db Conexión WordPress.
	 * @param Closure|null $pickup_confirmed Confirmación interna de tienda para pedido y titular.
	 */
	public function __construct( private wpdb $db, private ?Closure $pickup_confirmed = null ) {}

	/**
	 * Obtiene los puntos disponibles y las instrucciones de canje.
	 *
	 * @param string $thread Conversación autorizada.
	 * @param int    $team Equipo del operador.
	 * @return array{points:int,redeem_url:string,redeem_help:string}
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function balance( string $thread, int $team ): array {
		$customer = $this->customer( $thread, $team );
		if ( ! function_exists( 'bsc_bp_get_balance' ) || ! function_exists( 'wc_get_account_endpoint_url' ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'points'      => bsc_bp_get_balance( $customer ),
			'redeem_url'  => wc_get_account_endpoint_url( 'bubble-points' ),
			'redeem_help' => 'Inicia sesión en tu cuenta, abre Bubble Points y elige el canje disponible.',
		);
	}

	/**
	 * Valida la titularidad antes de consultar el abono.
	 *
	 * @param string $thread Conversación autorizada.
	 * @param int    $team Equipo del operador.
	 * @param int    $order_id Número del pedido.
	 * @return array{order_id:int,initial_cents:int,balance_cents:int,currency:string,state:string,pickup:string}
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function deposit( string $thread, int $team, int $order_id ): array {
		$customer = $this->customer( $thread, $team );
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) || ! class_exists( 'BSC_Showroom_Deposits' ) ) {
			throw new OperationRejected( 'not_found' );
		}
		$table  = $this->db->prefix . 'bsc_chat_orders';
		$linked = $this->db->get_var(
			$this->db->prepare(
				"SELECT order_id FROM `{$table}` WHERE thread_id=%s AND order_id=%d LIMIT 1",
				$thread,
				$order_id
			)
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( (int) $linked !== $order_id ) {
			throw new OperationRejected( 'not_found' );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || (int) $order->get_customer_id() !== $customer
			|| ! \BSC_Showroom_Deposits::is_deposit_order( $order ) || 'COP' !== $order->get_currency() ) {
			throw new OperationRejected( 'not_found' );
		}
		$initial = self::cents( (string) $order->get_meta( '_bsc_showroom_initial_paid' ) );
		$balance = self::cents( wc_format_decimal( \BSC_Showroom_Deposits::balance( $order ), 2 ) );
		$state   = $order->get_status();
		if ( ! is_string( $state ) || ! preg_match( '/^[a-z0-9-]{1,32}$/D', $state ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'order_id'      => $order_id,
			'initial_cents' => $initial,
			'balance_cents' => $balance,
			'currency'      => 'COP',
			'state'         => $state,
			'pickup'        => null !== $this->pickup_confirmed && true === ( $this->pickup_confirmed )( $order_id, $customer ) ? 'confirmed' : 'unconfirmed',
		);
	}

	/**
	 * Resuelve la cuenta verificada de la conversación.
	 *
	 * @param string $thread Conversación autorizada.
	 * @param int    $team Equipo del operador.
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	private function customer( string $thread, int $team ): int {
		if ( ! CommandInput::uuid( $thread ) || $team < 1 ) {
			throw new OperationRejected( 'not_found' );
		}
		$threads    = $this->db->prefix . 'bsc_chat_threads';
		$identities = $this->db->prefix . 'bsc_chat_identities';
		$row        = $this->db->get_row(
			$this->db->prepare(
				"SELECT i.customer_id FROM `{$threads}` t JOIN `{$identities}` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.customer_id>0 AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6)",
				$thread,
				$team
			)
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! $row || (int) $row->customer_id < 1 ) {
			throw new OperationRejected( 'not_found' );
		}
		return (int) $row->customer_id;
	}

	/**
	 * Convierte el importe decimal en centavos sin redondeo binario.
	 *
	 * @param string $amount Importe decimal en pesos.
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	private static function cents( string $amount ): int {
		if ( ! preg_match( '/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', $amount, $parts ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return (int) $parts[1] * 100 + (int) str_pad( $parts[2] ?? '', 2, '0' );
	}
}
