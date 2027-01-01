<?php
/**
 * Vincula un pedido pagado con su origen publicitario.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Escribe un solo crédito por pedido y modelo en `order_credit`, sin tocar cobros, líneas ni gasto.
 *
 * Los lectores llegan como cierres para no depender de Infrastructure (por ejemplo `TouchReader::for_episode(...)`).
 */
final class LinkOrder {
	/**
	 * Recibe las dependencias.
	 *
	 * @param AnalyticsStore                           $store Almacén analítico.
	 * @param AttributionPolicy                        $policy Regla de atribución.
	 * @param callable(string):array<int,array>        $touches Toques de un episodio.
	 * @param callable(string):?array                  $episode Fila del episodio, o null.
	 * @param callable(string,string):array<int,array> $credits Créditos del episodio para un modelo.
	 * @param (callable(int,string):bool)|null         $allowed Permiso vigente para enlazar el pedido de un episodio con un
	 *                                                          origen publicitario. Null no aplica compuerta.
	 */
	public function __construct(
		private readonly AnalyticsStore $store,
		private readonly AttributionPolicy $policy,
		private $touches,
		private $episode,
		private $credits,
		private $allowed = null
	) {}

	/**
	 * Si el pedido se puede enlazar con un origen publicitario. Con compuerta, solo un `true` explícito permite; si la
	 * compuerta falla, la excepción se propaga y no se escribe ni se publica nada.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $episode_id Episodio del pedido.
	 */
	public function allows( int $order_id, string $episode_id ): bool {
		return null === $this->allowed || true === ( $this->allowed )( $order_id, $episode_id );
	}

	/**
	 * Calcula y guarda el origen de un pedido pagado.
	 *
	 * Idempotente: repetir con los mismos datos no cambia nada. Un origen perdido se guarda como `unknown`, sin
	 * anuncio, y nunca degrada un crédito que ya tenía anuncio (por ejemplo porque el toque se purgó). La excepción es el
	 * permiso: sin él no se leen toques y el crédito, aunque ya tuviera anuncio, vuelve a `unknown`.
	 *
	 * @param int    $order_id Pedido de WooCommerce con pago verificado.
	 * @param string $paid_at Instante del pago, UTC.
	 * @param string $episode_id Episodio ligado al pedido por el carrito (SALE04/CON03).
	 * @return array{outcome:string,reason:string,ad:?string,assists:list<string>}
	 * @throws InvalidArgumentException Si los datos no son válidos.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function link( int $order_id, string $paid_at, string $episode_id ): array {
		$order = array(
			'order_id'   => $order_id,
			'paid_at'    => $paid_at,
			'episode_id' => $episode_id,
		);
		if ( null !== $this->allowed ) {
			// Sin episodio ni toques, la regla valida el pedido y entrega el crédito desconocido.
			$blank = $this->policy->assign( $order, null, array() );
			if ( ! $this->allows( $order_id, $episode_id ) ) {
				$this->store->put( 'order_credit', $blank['credit'] );
				return array(
					'outcome' => 'unattributed',
					'reason'  => 'no_permission',
					'ad'      => null,
					'assists' => array(),
				);
			}
		}
		$result = $this->policy->assign( $order, ( $this->episode )( $episode_id ), ( $this->touches )( $episode_id ) );
		$credit = $result['credit'];
		if ( 'credited' !== $result['outcome'] ) {
			foreach ( ( $this->credits )( $episode_id, AttributionPolicy::MODEL ) as $existing ) {
				if ( (int) ( $existing['order_id'] ?? 0 ) === $order_id && 'unknown' !== ( $existing['evidence'] ?? 'unknown' ) ) {
					return array(
						'outcome' => 'kept',
						'reason'  => $result['reason'],
						'ad'      => null,
						'assists' => array(),
					);
				}
			}
		}
		$this->store->put( 'order_credit', $credit );
		return array(
			'outcome' => $result['outcome'],
			'reason'  => $result['reason'],
			'ad'      => $result['ad'],
			'assists' => $result['assists'],
		);
	}
}
