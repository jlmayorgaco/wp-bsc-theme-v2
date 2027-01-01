<?php
/**
 * Aviso condicionado a disponibilidad y permiso.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);
namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RestockStore;
use Closure;

/** Prepara trabajos de agenda y revalida la variante antes del transporte. */
final readonly class NotifyRestock {
	/**
	 * Revalida la autorización del aviso.
	 *
	 * @var Closure
	 */
	private Closure $authorized;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param RestockStore     $store Repositorio de la operación.
	 * @param Catalog          $catalog Catálogo de venta web.
	 * @param Clock            $clock Reloj UTC.
	 * @param ScheduleFollowup $agenda Agenda de seguimientos.
	 * @param callable         $authorized Validador del permiso vigente.
	 */
	public function __construct( private RestockStore $store, private Catalog $catalog, private Clock $clock, private ScheduleFollowup $agenda, callable $authorized ) {
		$this->authorized = Closure::fromCallable( $authorized );
	}

	/**
	 * Programa una única alerta para la variante disponible.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @return array<string,mixed>|null Trabajo de agenda, si procede.
	 */
	public function inventory_changed( array $scope, string $id ): ?array {
		return $this->store->transaction(
			function () use ( $scope, $id ): ?array {
				$watch = $this->store->find( $scope, $id );
				if ( ! $this->active( $scope, $watch ) || null === $this->offer( $watch ) ) {
						return null;
				}
				$request = $watch['request'];
				$job     = $this->agenda->handle(
					$scope,
					array(
						'id'        => $id,
						'thread_id' => $request['thread_id'],
						'purpose'   => 'replenish',
						'due_at'    => $watch['scheduled_at'] ?? gmdate( 'Y-m-d\\TH:i:s\\Z', $this->clock->now()->getTimestamp() ),
					),
					'restock:' . $id
				);
				if ( ! isset( $watch['scheduled_at'] ) ) {
					$watch['scheduled_at'] = $job['due_at'];
					$this->store->save( $scope, $watch );
				}
				return $job;
			}
		);
	}

	/**
	 * Comprueba autorización y existencias antes de reservar la salida.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @return array<string,mixed>|null Datos para transporte después de reevaluar OUT02.
	 */
	public function before_send( array $scope, string $id ): ?array {
		return $this->store->transaction(
			function () use ( $scope, $id ): ?array {
				$watch = $this->store->find( $scope, $id );
				if ( ! $this->active( $scope, $watch ) ) {
						return null;
				}
				if ( ! isset( $watch['scheduled_at'] ) ) {
					return null;
				}
				$offer = $this->offer( $watch );
				if ( null === $offer ) {
					return null;
				}
				$job = $this->agenda->due( $scope, $id );
				if ( 'held' !== $job['status'] || 'allowed' !== $job['reason'] ) {
					return null;
				}
				// Transfiere una sola vez la reserva al transporte, incluso si el proceso cae.
				$watch['status'] = 'reserved';
				$this->store->save( $scope, $watch );
				return array(
					'job_id' => $id,
					'url'    => $offer->url,
					'label'  => $offer->label,
				);
			}
		);
	}

	/**
	 * Concilia la respuesta del transporte con la suscripción y la agenda.
	 *
	 * Un rechazo claro devuelve el aviso a `active` para reintentar el mismo trabajo. Un éxito o una respuesta dudosa lo dejan
	 * consumido. Una baja o compra registrada mientras tanto gana: no se reabre nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @param string                                     $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `uncertain`, `released` o `not_held`.
	 */
	public function finished( array $scope, string $id, string $outcome ): string {
		return $this->store->transaction(
			function () use ( $scope, $id, $outcome ): string {
				$watch = $this->store->find( $scope, $id );
				if ( null === $watch || 'reserved' !== $watch['status'] || isset( $watch['delivery'] ) ) {
					return 'not_held';
				}
				$result = $this->agenda->settle( $scope, $id, $outcome );
				if ( 'released' === $result ) {
					$watch['status'] = 'active';
				} elseif ( 'not_held' !== $result ) {
					$watch['delivery'] = $result;
				} else {
					return $result;
				}
				$this->store->save( $scope, $watch );
				return $result;
			}
		);
	}

	/**
	 * Existencias del artículo vinculado a un trabajo de reposición, o nulo si el trabajo no tiene suscripción vigente.
	 *
	 * @param array<string,mixed>|null $watch Suscripción guardada con el identificador del trabajo.
	 * @param array<string,mixed>      $job Trabajo de agenda.
	 * @param Catalog                  $catalog Catálogo de venta web.
	 * @param int                      $now Instante UTC.
	 */
	public static function linked_stock( ?array $watch, array $job, Catalog $catalog, int $now ): ?bool {
		$request = $watch['request'] ?? null;
		if ( ! is_array( $request ) || ( $watch['id'] ?? null ) !== ( $job['id'] ?? null )
			|| ( $request['thread_id'] ?? null ) !== ( $job['thread_id'] ?? null )
			|| ! in_array( $watch['status'] ?? null, array( 'active', 'reserved' ), true )
			|| ! is_int( $request['expires_at'] ?? null ) || $request['expires_at'] <= $now ) {
			return null;
		}
		return null !== self::sellable( $request, $catalog );
	}

	/**
	 * Cierra la suscripción y cancela el trabajo pendiente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @param string                                     $reason Motivo registrado.
	 * @throws \InvalidArgumentException Si no se puede completar la operación.
	 */
	public function close( array $scope, string $id, string $reason ): void {
		if ( ! in_array( $reason, array( 'purchase', 'withdrawal', 'expired' ), true ) ) {
			throw new \InvalidArgumentException( 'invalid_reason' );
		}
		$this->store->transaction(
			function () use ( $scope, $id, $reason ): void {
				$watch = $this->store->find( $scope, $id );
				if ( null !== $watch && in_array( $watch['status'], array( 'active', 'reserved' ), true ) ) {
					if ( isset( $watch['scheduled_at'] ) ) {
						$this->agenda->cancel_restock( $scope, $id, $reason );
					}
						$watch['status'] = $reason;
						$this->store->save( $scope, $watch );
				}
			}
		);
	}

	/**
	 * Comprueba vencimiento y autorización actuales.
	 *
	 * @param array<string,mixed>      $scope Ámbito.
	 * @param array<string,mixed>|null $watch Solicitud.
	 */
	private function active( array $scope, ?array $watch ): bool {
		if ( null === $watch || 'active' !== $watch['status'] ) {
			return false;
		}
		if ( $watch['request']['expires_at'] <= $this->clock->now()->getTimestamp() ) {
			$this->close( $scope, $watch['id'], 'expired' );
			return false;
		}
		if ( true !== ( $this->authorized )( $scope, $watch['request'] ) ) {
			$this->close( $scope, $watch['id'], 'withdrawal' );
			return false;
		}
		return true;
	}

	/**
	 * Obtiene la oferta exacta para venta web.
	 *
	 * @param array<string,mixed> $watch Solicitud.
	 * @return \BSC\Chat\Domain\Sales\ProductOffer|null
	 */
	private function offer( array $watch ): ?\BSC\Chat\Domain\Sales\ProductOffer {
		return self::sellable( $watch['request'], $this->catalog );
	}

	/**
	 * La variante exacta, disponible y con el mismo origen de existencias.
	 *
	 * @param array<string,mixed> $r Datos de la solicitud.
	 * @param Catalog             $catalog Catálogo de venta web.
	 * @return \BSC\Chat\Domain\Sales\ProductOffer|null
	 */
	private static function sellable( array $r, Catalog $catalog ): ?\BSC\Chat\Domain\Sales\ProductOffer {
		$offer = $catalog->find( $r['product_id'], $r['variation_id'] ?? null, $r['variant_key'] ?? null );
		return null !== $offer && $offer->available && $offer->product_id === $r['product_id']
			&& ( $r['variation_id'] ?? null ) === $offer->variation_id && ( $r['variant_key'] ?? null ) === $offer->variant_key
			&& $offer->stock_source === $r['stock_source'] ? $offer : null;
	}
}
