<?php
/**
 * Aviso a la lista de espera cuando un pedido de taller libera plazas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Une los pasos que siguen a un evento de pedido: cierra las esperas de quien ya reservó, lee las plazas liberadas (una sola vez por
 * pedido), agenda por orden de llegada a quien le cabe el grupo y trata de entregar cada aviso. Nunca reserva ni cobra.
 *
 * Si algo falla antes de agendar, devuelve la marca de liberación para que el siguiente evento del pedido lo reintente.
 */
final class AnnounceSeats {
	/**
	 * Reúne los servicios y lo que el módulo conecta.
	 *
	 * @param OnBookingConfirmed $booking Estado del pedido y plazas liberadas.
	 * @param NotifySeats        $seats Lista de espera.
	 * @param DeliverSeatNotice  $deliver Entrega del aviso.
	 * @param Closure            $lock `fn(string $key, callable $run): mixed` cerrojo por taller; falso o error si no se obtiene.
	 * @param Closure            $order `fn(int $order_id): ?array{thread_id:string,workshops:list<int>}` hilo y talleres del pedido.
	 * @param Closure            $waits `fn(array $scope, string $thread): list<array<string,mixed>>` esperas abiertas del hilo.
	 * @param int                $account Cuenta.
	 * @param int                $team Equipo.
	 */
	public function __construct(
		private readonly OnBookingConfirmed $booking,
		private readonly NotifySeats $seats,
		private readonly DeliverSeatNotice $deliver,
		private readonly Closure $lock,
		private readonly Closure $order,
		private readonly Closure $waits,
		private readonly int $account,
		private readonly int $team
	) {}

	/**
	 * Procesa un evento del pedido. Se puede repetir sin efecto.
	 *
	 * @param int $order_id Pedido.
	 * @return array{freed:list<int>,planned:list<string>,delivered:list<string>} Lo que hizo esta llamada.
	 * @throws Throwable Si falla antes de agendar (la marca ya se devolvió).
	 */
	public function handle( int $order_id ): array {
		$done = array(
			'freed'     => array(),
			'planned'   => array(),
			'delivered' => array(),
		);
		$this->close_waits( $order_id );
		$freed = $this->booking->released( $order_id );
		if ( array() === $freed ) {
			return $done;
		}
		$done['freed'] = $freed;
		try {
			foreach ( $freed as $workshop ) {
				foreach ( NotifySeats::CHANNELS as $channel ) {
					$scope = array(
						'account' => $this->account,
						'team'    => $this->team,
						'channel' => $channel,
					);
					// Un barrido por taller a la vez: cada plaza libre se ofrece una sola vez y por orden de llegada.
					$planned = ( $this->lock )( 'workshop-seats:' . $workshop, fn(): array => $this->seats->seats_changed( $scope, $workshop ) );
					if ( ! is_array( $planned ) ) {
						throw new RuntimeException( 'workshop_lock_timeout' );
					}
					foreach ( $planned as $wish ) {
						$done['planned'][] = (string) $wish;
						if ( DeliverSeatNotice::SENT === $this->deliver->handle( $scope, (string) $wish )['status'] ) {
							$done['delivered'][] = (string) $wish;
						}
					}
				}
			}
		} catch ( Throwable $error ) {
			$this->booking->forget_release( $order_id );
			throw $error;
		}
		return $done;
	}

	/**
	 * Una reserva pagada y confirmada cierra las esperas de ese hilo en esos talleres: ya no hay nada que avisar.
	 *
	 * @param int $order_id Pedido.
	 */
	private function close_waits( int $order_id ): void {
		if ( OnBookingConfirmed::CONFIRMED !== $this->booking->state( $order_id )['state'] ) {
			return;
		}
		$order = ( $this->order )( $order_id );
		if ( ! is_array( $order ) || '' === $order['thread_id'] ) {
			return;
		}
		foreach ( NotifySeats::CHANNELS as $channel ) {
			$scope = array(
				'account' => $this->account,
				'team'    => $this->team,
				'channel' => $channel,
			);
			foreach ( ( $this->waits )( $scope, $order['thread_id'] ) as $wish ) {
				if ( in_array( $wish['workshop'], $order['workshops'], true ) ) {
					$this->seats->close( $scope, (string) $wish['id'], 'purchase' );
				}
			}
		}
	}
}
