<?php
/**
 * Fuentes de la tienda para las campañas: compradoras, puntos por vencer y compras de una audiencia (OPS05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use RuntimeException;
use wpdb;

/**
 * Solo lectura. Devuelve cuentas de la tienda (enteros) y compras sin datos de contacto. Cualquier fallo lanza: el paso que la
 * usa se cierra sin armar ni programar nada, nunca con una lista parcial.
 *
 * Una compra pagada es la que reconoce el tema (`bsc_analytics_order_is_paid`), el mismo criterio de los reportes. Si esa
 * regla no existe, las fuentes de compras se niegan a responder.
 */
final class CampaignSources {
	/** Pedidos examinados por consulta. Más allá de este tope la fuente falla en vez de truncar en silencio. */
	private const MAX_ORDERS = 5000;

	/**
	 * Recibe la conexión de WordPress, solo para los cupones de canje.
	 *
	 * @param wpdb $db Conexión del sitio.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Cuentas con una compra pagada desde un instante.
	 *
	 * @param int      $since Segundos Unix. Cero equivale a «alguna vez».
	 * @param int|null $product Producto (o variación) comprado.
	 * @param int|null $category Categoría de producto comprada.
	 * @return list<int>
	 * @throws RuntimeException Si la tienda no responde o hay más pedidos de los que se examinan.
	 */
	public function buyers( int $since, ?int $product, ?int $category ): array {
		$people = array();
		foreach ( $this->paid( $since, null ) as $order ) {
			$customer = (int) $order->get_customer_id();
			if ( $customer < 1 || isset( $people[ $customer ] ) ) {
				continue;
			}
			if ( ( null === $product && null === $category ) || $this->has_item( $order, $product, $category ) ) {
				$people[ $customer ] = true;
			}
		}
		$list = array_keys( $people );
		sort( $list );
		return $list;
	}

	/**
	 * Cuentas con un cupón de canje sin usar que vence dentro de los próximos días.
	 *
	 * Los puntos de BSC no vencen: lo que vence es el cupón que se canjeó con ellos (`bubble-points`).
	 *
	 * @param int $days Días hacia adelante.
	 * @return list<int>
	 * @throws RuntimeException Si la consulta falla.
	 */
	public function expiring( int $days ): array {
		if ( $days < 1 || $days > 730 ) {
			throw new RuntimeException( 'invalid_days' );
		}
		$posts = $this->db->posts;
		$meta  = $this->db->postmeta;
		$now   = time();
		$rows  = $this->db->get_col(
			$this->db->prepare(
				"SELECT DISTINCT CAST(o.meta_value AS UNSIGNED) FROM `{$posts}` p
				JOIN `{$meta}` o ON o.post_id=p.ID AND o.meta_key='_bsc_bp_user_id'
				JOIN `{$meta}` e ON e.post_id=p.ID AND e.meta_key='date_expires'
				LEFT JOIN `{$meta}` u ON u.post_id=p.ID AND u.meta_key='usage_count'
				WHERE p.post_type='shop_coupon' AND p.post_status='publish'
				AND CAST(e.meta_value AS UNSIGNED) > %d AND CAST(e.meta_value AS UNSIGNED) <= %d
				AND COALESCE(CAST(u.meta_value AS UNSIGNED),0)=0
				ORDER BY 1 LIMIT 5000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tablas de WordPress del propio sitio.
				$now,
				$now + $days * 86400
			)
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'coupon_read_failed' );
		}
		$out = array();
		foreach ( $rows as $id ) {
			if ( (int) $id > 0 ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Compras pagadas de unas cuentas dentro de una ventana, con el importe en unidad menor.
	 *
	 * @param array $customers Cuentas de la tienda.
	 * @phpstan-param list<int> $customers
	 * @param int   $start Inicio (segundos Unix).
	 * @param int   $end Fin exclusivo.
	 * @return list<array{customer:int,order:string,amount:int,at:int}>
	 * @throws RuntimeException Si la tienda no responde.
	 */
	public function purchases( array $customers, int $start, int $end ): array {
		$wanted = array_flip( $customers );
		$out    = array();
		foreach ( $this->paid( $start, $end ) as $order ) {
			$customer = (int) $order->get_customer_id();
			$paid     = $order->get_date_paid();
			if ( ! isset( $wanted[ $customer ] ) || ! is_object( $paid ) ) {
				continue;
			}
			$out[] = array(
				'customer' => $customer,
				'order'    => (string) $order->get_id(),
				'amount'   => (int) round( (float) $order->get_total() * 100 ),
				'at'       => (int) $paid->getTimestamp(),
			);
		}
		return $out;
	}

	/**
	 * Pedidos pagados desde un instante.
	 *
	 * @param int      $since Segundos Unix (cero: sin límite inferior).
	 * @param int|null $until Fin exclusivo, o null.
	 * @return list<object> Pedidos de WooCommerce.
	 * @throws RuntimeException Si falta WooCommerce o la regla de pago, o si hay demasiados pedidos.
	 */
	private function paid( int $since, ?int $until ): array {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'bsc_analytics_order_is_paid' ) ) {
			throw new RuntimeException( 'orders_unavailable' );
		}
		$args = array(
			'type'    => 'shop_order',
			'status'  => array( 'wc-processing', 'wc-completed', 'wc-preparing', 'wc-shipped' ),
			'limit'   => self::MAX_ORDERS + 1,
			'orderby' => 'date',
			'order'   => 'ASC',
			'return'  => 'objects',
		);
		if ( $since > 0 || null !== $until ) {
			$args['date_paid'] = ( $since > 0 ? $since : 0 ) . '...' . ( null === $until ? time() + 86400 : $until - 1 );
		}
		$orders = wc_get_orders( $args );
		if ( ! is_array( $orders ) || count( $orders ) > self::MAX_ORDERS ) {
			throw new RuntimeException( 'orders_too_many' );
		}
		return array_values(
			array_filter(
				$orders,
				static fn( $order ): bool => is_object( $order ) && bsc_analytics_order_is_paid( $order )
			)
		);
	}

	/**
	 * Si el pedido contiene el producto o la categoría.
	 *
	 * @param object   $order Pedido.
	 * @param int|null $product Producto o variación.
	 * @param int|null $category Categoría.
	 */
	private function has_item( object $order, ?int $product, ?int $category ): bool {
		foreach ( $order->get_items() as $item ) {
			$id        = (int) $item->get_product_id();
			$variation = (int) $item->get_variation_id();
			if ( null !== $product && ( $product === $id || $product === $variation ) ) {
				return true;
			}
			if ( null !== $category && function_exists( 'has_term' ) && has_term( $category, 'product_cat', $id ) ) {
				return true;
			}
		}
		return false;
	}
}
