<?php
/**
 * Concilia un pedido tras el evento verificado de Wompi o una devolución: libro de cobros y confirmación, una sola vez.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Analytics\ReconcilePayments;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\PaymentReviews;
use Closure;
use Throwable;

/**
 * Une dos efectos que hasta ahora corrían por separado: el asiento del cobro o la devolución en el libro (`ReconcilePayments`) y
 * el aviso a la clienta (`OnPaid`). Ninguno decide el pago: la entrada es el estado que WooCommerce ya guardó tras el webhook
 * firmado de Wompi (el tema verifica firma, importe y moneda antes de emitir `bsc_wompi_payment_verified`). Lo que diga la clienta
 * («ya pagué») ni lo que genere un modelo llega aquí.
 *
 * Reglas:
 * - Pedido sin cobro (pendiente tardío, declinado, sin pagar): no escribe ni avisa.
 * - Cobro sin prueba externa o con importe aprobado distinto del total: a revisión (solo si el pedido viene del chat), sin asiento
 *   ni aviso. Un asiento guardado con otro importe para la misma prueba también va a revisión.
 * - El asiento y el aviso llevan clave única (`evidence_key` del libro y huella del pago en `OnPaid`): aprobado dos veces, evento
 *   más barrido o dos procesos dejan un asiento y un aviso. El asiento no depende del aviso ni al revés: si falla el libro el aviso
 *   se intenta igual y el error se relanza después; el barrido diario del libro rehace lo que falte.
 * - Una devolución solo toca el libro. Nunca envía mensajes. Las salidas que superen lo cobrado quedan retenidas y no asientan,
 *   así que parcial más total no dejan la cuenta en negativo.
 */
final class ReconcileOrder {
	public const IGNORED  = 'ignored';
	public const UNPAID   = 'unpaid';
	public const REVIEW   = 'review';
	public const SETTLED  = 'settled';
	public const RECORDED = 'recorded';
	public const OFF      = 'off';

	/**
	 * Reúne la lectura del pedido, el libro y el aviso.
	 *
	 * @param Closure(int):?array $orders Pedido normalizado (contrato de `ReconcilePayments`) o null.
	 * @param ReconcilePayments|null $ledger Libro de cobros. Null con la analítica apagada.
	 * @param Closure(int):string $confirm Aviso de pago (`OnPaid::handle`).
	 * @param PaidLedger          $paid Estado del chat del pedido y marca de revisión.
	 * @param PaymentReviews|null $reviews Nota privada y contador de pagos por revisar, también para pedidos sin marcas del chat.
	 */
	public function __construct(
		private readonly Closure $orders,
		private readonly ?ReconcilePayments $ledger,
		private readonly Closure $confirm,
		private readonly PaidLedger $paid,
		private readonly ?PaymentReviews $reviews = null
	) {}

	/**
	 * Cobro verificado por Wompi (evento, retorno o barrido). Se puede repetir sin efecto.
	 *
	 * @param int $order_id Pedido.
	 * @return array{status:string,reason:string,confirmation:string,written:int,duplicates:int,pending:int}
	 * @throws Throwable Lo que falle el libro o el aviso, tras intentar ambos.
	 */
	public function paid( int $order_id ): array {
		$order = $order_id > 0 ? ( $this->orders )( $order_id ) : null;
		if ( null === $order ) {
			return $this->result( self::IGNORED );
		}
		if ( empty( $order['paid'] ) && ! isset( $order['unreadable'] ) ) {
			return $this->result( self::UNPAID );
		}
		$problem = $this->problem( $order );
		if ( '' !== $problem ) {
			return $this->review( $order_id, $problem, array() );
		}
		$report  = array();
		$failure = null;
		if ( null !== $this->ledger ) {
			try {
				$report = $this->ledger->reconcile_order( $order );
			} catch ( Throwable $error ) {
				$failure = $error;
			}
		}
		$this->settle_visibility( $order_id, $report );
		foreach ( (array) ( $report['conflicts'] ?? array() ) as $conflict ) {
			if ( 'payment' === ( $conflict['kind'] ?? '' ) ) {
				return $this->review( $order_id, 'ledger_conflict', $report );
			}
		}
		$confirmation = '';
		try {
			$confirmation = ( $this->confirm )( $order_id );
		} catch ( Throwable $error ) {
			$failure ??= $error;
		}
		if ( null !== $failure ) {
			throw $failure;
		}
		return $this->result( self::SETTLED, '', $confirmation, $report );
	}

	/**
	 * Devolución parcial o total: solo el libro. No envía nada.
	 *
	 * @param int $order_id Pedido.
	 * @return array{status:string,reason:string,confirmation:string,written:int,duplicates:int,pending:int}
	 * @throws Throwable Si falla el libro.
	 */
	public function refunded( int $order_id ): array {
		if ( null === $this->ledger ) {
			return $this->result( self::OFF );
		}
		$order = $order_id > 0 ? ( $this->orders )( $order_id ) : null;
		if ( null === $order ) {
			return $this->result( self::IGNORED );
		}
		$report = $this->ledger->reconcile_order( $order );
		$this->settle_visibility( $order_id, $report );
		return $this->result( self::RECORDED, '', '', $report );
	}

	/**
	 * Hace visible lo que un informe del libro retuvo: pagos por revisar con nota privada y contador. No escribe en el chat.
	 *
	 * @param array<string,mixed> $report Informe de `ReconcilePayments`.
	 * @return array<int,list<string>> Motivos por pedido.
	 */
	public function reasons( array $report ): array {
		$out = array();
		$add = static function ( int $id, string $reason ) use ( &$out ): void {
			$clean = substr( (string) preg_replace( '/[^a-z_]/', '_', strtolower( $reason ) ), 0, 48 );
			if ( $id > 0 && '' !== $clean ) {
				$out[ $id ][ $clean ] = $clean;
			}
		};
		foreach ( (array) ( $report['pending'] ?? array() ) as $row ) {
			$add( (int) ( $row['order_id'] ?? 0 ), 'refund_held_' . (string) ( $row['reason'] ?? '' ) );
		}
		foreach ( (array) ( $report['unverified'] ?? array() ) as $row ) {
			$add( (int) ( $row['order_id'] ?? 0 ), (string) ( $row['reason'] ?? 'unverified' ) );
		}
		foreach ( (array) ( $report['conflicts'] ?? array() ) as $row ) {
			foreach ( (array) ( $row['order_ids'] ?? array() ) as $id ) {
				$add( (int) $id, (string) ( $row['reason'] ?? 'conflict' ) );
			}
		}
		foreach ( (array) ( $report['rejected'] ?? array() ) as $row ) {
			$add( (int) ( $row['order_id'] ?? 0 ), 'rejected_' . (string) ( $row['reason'] ?? '' ) );
		}
		return array_map( 'array_values', $out );
	}

	/**
	 * Marca los pedidos con algo retenido en un informe (barrido diario o recuperación). Idempotente por pedido y motivo.
	 *
	 * @param array<string,mixed> $report Informe de `ReconcilePayments`.
	 * @return int Pedidos con algo retenido.
	 */
	public function observe( array $report ): int {
		$by_order = $this->reasons( $report );
		foreach ( $by_order as $id => $reasons ) {
			foreach ( $reasons as $reason ) {
				$this->flag( $id, $reason );
			}
		}
		return count( $by_order );
	}

	/**
	 * Visibilidad de un pedido concreto: marca lo retenido o, si ya no hay nada, retira la marca anterior.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $report Informe de `reconcile_order()`.
	 */
	private function settle_visibility( int $order_id, array $report ): void {
		$reasons = $this->reasons( $report )[ $order_id ] ?? array();
		foreach ( $reasons as $reason ) {
			$this->flag( $order_id, $reason );
		}
		if ( array() === $reasons && null !== $this->reviews ) {
			try {
				$this->reviews->resolve( $order_id );
			} catch ( Throwable $error ) {
				unset( $error ); // La visibilidad no frena el libro ni el aviso; el barrido vuelve a intentarlo.
			}
		}
	}

	/**
	 * Registra un pago por revisar sin que un fallo de la nota frene el cobro.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 */
	private function flag( int $order_id, string $reason ): void {
		if ( null === $this->reviews ) {
			return;
		}
		try {
			$this->reviews->record( $order_id, $reason );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Motivo por el que un cobro marcado como pagado no puede acreditarse sin que alguien lo revise.
	 *
	 * @param array<string,mixed> $order Pedido normalizado.
	 */
	private function problem( array $order ): string {
		if ( isset( $order['unreadable'] ) ) {
			return 'amount_unreadable';
		}
		if ( ! is_string( $order['proof'] ?? null ) || '' === $order['proof'] ) {
			return 'no_external_proof';
		}
		if ( isset( $order['approved_minor'] ) && (int) $order['approved_minor'] !== (int) ( $order['total_minor'] ?? -1 ) ) {
			return 'amount_mismatch';
		}
		return '';
	}

	/**
	 * Deja el pedido en revisión, sin asiento ni aviso. Solo marca los pedidos del chat: no escribe notas en los demás.
	 *
	 * @param int                 $order_id Pedido.
	 * @param string              $reason Motivo.
	 * @param array<string,mixed> $report Informe del libro, si lo hubo.
	 * @return array{status:string,reason:string,confirmation:string,written:int,duplicates:int,pending:int}
	 */
	private function review( int $order_id, string $reason, array $report ): array {
		$this->flag( $order_id, $reason );
		$chat = $this->paid->order( $order_id );
		if ( null !== $chat && '' !== $chat['cart_id'] ) {
			$this->paid->review( $order_id, $reason );
		}
		return $this->result( self::REVIEW, $reason, '', $report );
	}

	/**
	 * Resultado sin datos personales.
	 *
	 * @param string              $status Estado.
	 * @param string              $reason Motivo.
	 * @param string              $confirmation Resultado de `OnPaid`.
	 * @param array<string,mixed> $report Informe del libro.
	 * @return array{status:string,reason:string,confirmation:string,written:int,duplicates:int,pending:int}
	 */
	private function result( string $status, string $reason = '', string $confirmation = '', array $report = array() ): array {
		return array(
			'status'       => $status,
			'reason'       => $reason,
			'confirmation' => $confirmation,
			'written'      => (int) ( $report['written']['movements'] ?? 0 ),
			'duplicates'   => (int) ( $report['duplicates'] ?? 0 ),
			'pending'      => count( (array) ( $report['pending'] ?? array() ) ),
		);
	}
}
