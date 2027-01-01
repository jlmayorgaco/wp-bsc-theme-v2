<?php
/**
 * Aviso a quienes preguntaron por un producto cuando ya está disponible.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RestockStore;
use Closure;
use InvalidArgumentException;

/**
 * Al publicarse el producto agenda un aviso por persona (propósito `replenish`, el mismo de OUT05) y, antes de enviar, relee
 * vigencia, permiso y existencias y deja que la agenda reaplique la política de contacto. El aviso sale una sola vez por
 * persona y producto: al entregar el trabajo al transporte la fila pasa a `notified`, aunque el proceso caiga después.
 * No arbitra topes ni reserva el contacto: eso ocurre en el punto único de envío (MKT10, `ReserveContact`).
 */
final readonly class NotifyInterested {
	/**
	 * Revalida el permiso vigente.
	 *
	 * @var Closure
	 */
	private Closure $authorized;

	/**
	 * Recibe las dependencias.
	 *
	 * @param RestockStore     $store Repositorio compartido con la agenda.
	 * @param Catalog          $catalog Catálogo de venta.
	 * @param Clock            $clock Reloj UTC.
	 * @param ScheduleFollowup $agenda Agenda de seguimientos.
	 * @param InterestList     $interests Lista de interés.
	 * @param callable         $authorized Devuelve true mientras el permiso siga vigente (ámbito, fila).
	 */
	public function __construct( private RestockStore $store, private Catalog $catalog, private Clock $clock, private ScheduleFollowup $agenda, private InterestList $interests, callable $authorized ) {
		$this->authorized = Closure::fromCallable( $authorized );
	}

	/**
	 * Agenda el aviso de cada persona en espera de un producto recién disponible.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param int                                        $product_id Producto publicado.
	 * @return array{scheduled:int,existing:int,expired:int,withdrawn:int,errors:int} Conteos.
	 */
	public function published( array $scope, int $product_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $product_id ): array {
				$result = array(
					'scheduled' => 0,
					'existing'  => 0,
					'expired'   => 0,
					'withdrawn' => 0,
					'errors'    => 0,
				);
				if ( null === $this->offer( $product_id ) ) {
					return $result;
				}
				$now = $this->clock->now()->getTimestamp();
				foreach ( $this->interests->members( $scope, $product_id ) as $row ) {
					if ( 'scheduled' === $row['status'] ) {
						++$result['existing'];
						continue;
					}
					if ( 'active' !== $row['status'] ) {
						continue;
					}
					if ( $row['expires_at'] <= $now ) {
						$this->close( $scope, $row['id'], 'expired' );
						++$result['expired'];
						continue;
					}
					if ( true !== ( $this->authorized )( $scope, $row ) ) {
						$this->close( $scope, $row['id'], 'withdrawal' );
						++$result['withdrawn'];
						continue;
					}
					$job_id = InterestList::job_id( $row['id'], (int) $row['gen'] );
					try {
						$this->agenda->handle(
							$scope,
							array(
								'id'        => $job_id,
								'thread_id' => $row['thread_id'],
								'purpose'   => 'replenish',
								'due_at'    => gmdate( 'Y-m-d\\TH:i:s\\Z', $now ),
							),
							'interest:' . $job_id
						);
					} catch ( OperationRejected ) {
						++$result['errors'];
						continue;
					}
					$row['status'] = 'scheduled';
					$row['job_id'] = $job_id;
					$this->store->save( $scope, $row );
					++$result['scheduled'];
				}
				return $result;
			}
		);
	}

	/**
	 * Última comprobación antes de entregar el aviso al transporte.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Interés.
	 * @return array{job_id:string,product_id:int,url:string,label:string}|null Datos del aviso, o null si no debe salir.
	 */
	public function before_send( array $scope, string $id ): ?array {
		return $this->store->transaction(
			function () use ( $scope, $id ): ?array {
				$row = $this->store->find( $scope, $id );
				if ( null === $row || 'scheduled' !== $row['status'] || ! isset( $row['job_id'] ) ) {
					return null;
				}
				if ( $row['expires_at'] <= $this->clock->now()->getTimestamp() ) {
					$this->close( $scope, $id, 'expired' );
					return null;
				}
				if ( true !== ( $this->authorized )( $scope, $row ) ) {
					$this->close( $scope, $id, 'withdrawal' );
					return null;
				}
				$offer = $this->offer( $row['product_id'] );
				if ( null === $offer ) {
					return null;
				}
				try {
					$job = $this->agenda->due( $scope, $row['job_id'] );
				} catch ( OperationRejected ) {
					return null;
				}
				if ( 'blocked' === $job['status'] && 'permission_missing' === $job['reason'] ) {
					$this->close( $scope, $id, 'withdrawal' );
					return null;
				}
				if ( 'blocked' === $job['status'] ) {
					// En la agenda un bloqueo es definitivo: la fila no queda esperando para siempre.
					$row['status']       = 'blocked';
					$row['block_reason'] = $job['reason'];
					$this->store->save( $scope, $row );
					return null;
				}
				if ( 'held' !== $job['status'] || 'allowed' !== $job['reason'] ) {
					return null;
				}
				// Una sola vez por persona y producto: la reserva pasa al transporte aunque el proceso caiga.
				$row['status'] = 'notified';
				$this->store->save( $scope, $row );
				return array(
					'job_id'     => $row['job_id'],
					'product_id' => $row['product_id'],
					'url'        => $offer->url,
					'label'      => $offer->label,
				);
			}
		);
	}

	/**
	 * Concilia la respuesta del transporte. Un rechazo claro devuelve la fila a `scheduled` para reintentar el mismo
	 * trabajo, salvo que durante el envío llegara un cierre: entonces cierra con ese motivo, aunque la agenda ya hubiera
	 * cancelado el trabajo (la baja lo hace). Un éxito o una respuesta dudosa la dejan avisada y no se repite.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Interés.
	 * @param string                                     $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `uncertain`, `released` o `not_held`.
	 */
	public function finished( array $scope, string $id, string $outcome ): string {
		return $this->store->transaction(
			function () use ( $scope, $id, $outcome ): string {
				$row = $this->store->find( $scope, $id );
				if ( null === $row || 'notified' !== ( $row['status'] ?? null ) || ! isset( $row['job_id'] ) || isset( $row['delivery'] ) ) {
					return 'not_held';
				}
				$result   = $this->agenda->settle( $scope, $row['job_id'], $outcome );
				$rejected = 'failed' === $outcome || 'aborted' === $outcome;
				if ( $rejected && isset( $row['close_reason'] ) ) {
					// Sin efecto si el trabajo ya estaba cancelado.
					$this->agenda->cancel_restock( $scope, $row['job_id'], $row['close_reason'] );
					$row['status'] = $row['close_reason'];
				} elseif ( 'released' === $result ) {
					$row['status'] = 'scheduled';
				} elseif ( 'not_held' !== $result ) {
					$row['delivery'] = $result;
				} elseif ( $rejected ) {
					return $result;
				} else {
					// La agenda ya no retiene el trabajo, pero el aviso pudo salir: un rechazo tardío no debe reabrirlo.
					$row['delivery'] = 'sent' === $outcome ? 'sent' : 'uncertain';
				}
				$this->store->save( $scope, $row );
				return $result;
			}
		);
	}

	/**
	 * Cierra el interés (compra, retiro del permiso o vigencia) y cancela el trabajo pendiente. Con el envío en curso la
	 * fila sigue `notified` y solo guarda el primer motivo, que {@see self::finished()} aplica si el transporte falla.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Interés.
	 * @param string                                     $reason `purchase`, `withdrawal` o `expired`.
	 * @throws InvalidArgumentException Si el motivo es desconocido.
	 */
	public function close( array $scope, string $id, string $reason ): void {
		if ( ! in_array( $reason, array( 'purchase', 'withdrawal', 'expired' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
		$this->store->transaction(
			function () use ( $scope, $id, $reason ): void {
				$row = $this->store->find( $scope, $id );
				if ( null !== $row && 'notified' === ( $row['status'] ?? null ) && ! isset( $row['delivery'] ) ) {
					$row['close_reason'] ??= $reason;
					$this->store->save( $scope, $row );
					return;
				}
				if ( null === $row || ! in_array( $row['status'] ?? null, array( 'active', 'scheduled' ), true ) ) {
					return;
				}
				if ( isset( $row['job_id'] ) ) {
					$this->agenda->cancel_restock( $scope, $row['job_id'], $reason );
				}
				$row['status'] = $reason;
				$this->store->save( $scope, $row );
			}
		);
	}

	/**
	 * Oferta disponible del producto, o null.
	 *
	 * @param int $product_id Producto.
	 * @return \BSC\Chat\Domain\Sales\ProductOffer|null
	 */
	private function offer( int $product_id ): ?\BSC\Chat\Domain\Sales\ProductOffer {
		try {
			$offer = $this->catalog->find( $product_id );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		return null !== $offer && $offer->available && $offer->product_id === $product_id ? $offer : null;
	}
}
