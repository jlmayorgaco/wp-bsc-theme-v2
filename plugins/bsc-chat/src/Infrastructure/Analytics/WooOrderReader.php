<?php
/**
 * Lector paginado de pedidos y devoluciones de WooCommerce para la conciliación.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use InvalidArgumentException;
use RuntimeException;

/**
 * Solo lectura. Usa el CRUD de WooCommerce (compatible con HPOS), el criterio común de pago de la tienda y devuelve
 * pedidos normalizados sin nombre, correo, teléfono, dirección ni IP. No escribe metadatos, notas ni estados.
 */
final class WooOrderReader {
	private const PER_PAGE = 100;
	private const CENTS    = '_bsc_wompi_approved_cents';
	private const APPROVED = '_bsc_wompi_approved_id';

	/**
	 * Criterio común de pago.
	 *
	 * @var callable(object):bool
	 */
	private $is_paid;

	/**
	 * Resuelve el criterio de pago.
	 *
	 * @param callable(object):bool|null $is_paid Criterio de pago. Sin él se usa `bsc_analytics_order_is_paid` del tema.
	 * @throws RuntimeException Si no hay criterio disponible: sin él no se asienta ningún cobro.
	 */
	public function __construct( ?callable $is_paid = null ) {
		if ( null === $is_paid ) {
			if ( ! function_exists( 'bsc_analytics_order_is_paid' ) ) {
				throw new RuntimeException( 'payment_rule_unavailable' );
			}
			$is_paid = 'bsc_analytics_order_is_paid';
		}
		$this->is_paid = $is_paid;
	}

	/**
	 * Pedidos con fecha de pago en `[from, until)`, página 1..n. Una página vacía indica el final.
	 *
	 * @param string $from Inicio UTC inclusivo.
	 * @param string $until Fin UTC exclusivo.
	 * @param int    $page Página desde 1.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si el período o la página no son válidos.
	 */
	public function paid_page( string $from, string $until, int $page ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'type'      => 'shop_order',
				'limit'     => self::PER_PAGE,
				'paged'     => $this->page( $page ),
				'orderby'   => 'ID',
				'order'     => 'ASC',
				'return'    => 'objects',
				'date_paid' => $this->range( $from, $until ),
			)
		);
		return $this->snapshots( is_array( $orders ) ? $orders : array() );
	}

	/**
	 * Pedidos con una devolución creada en `[from, until)`, aunque se cobraran antes. Página 1..n.
	 *
	 * @param string $from Inicio UTC inclusivo.
	 * @param string $until Fin UTC exclusivo.
	 * @param int    $page Página desde 1.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si el período o la página no son válidos.
	 */
	public function refunded_page( string $from, string $until, int $page ): array {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}
		$refunds = wc_get_orders(
			array(
				'type'         => 'shop_order_refund',
				'limit'        => self::PER_PAGE,
				'paged'        => $this->page( $page ),
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'return'       => 'objects',
				'date_created' => $this->range( $from, $until ),
			)
		);
		$parents = array();
		foreach ( is_array( $refunds ) ? $refunds : array() as $refund ) {
			$parent = (int) $refund->get_parent_id();
			if ( $parent > 0 && ! isset( $parents[ $parent ] ) ) {
				$order = wc_get_order( $parent );
				if ( is_object( $order ) && 'shop_order' === $order->get_type() ) {
					$parents[ $parent ] = $order;
				}
			}
		}
		ksort( $parents );
		return $this->snapshots( array_values( $parents ) );
	}

	/**
	 * Un pedido por identificador, con el mismo contrato que las páginas. Es la lectura del evento verificado de Wompi (PAGO01).
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed>|null Null si no existe o no es un pedido de tienda.
	 */
	public function order( int $order_id ): ?array {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return is_object( $order ) && 'shop_order' === $order->get_type() ? $this->safe( $order ) : null;
	}

	/**
	 * Valida la página.
	 *
	 * @param int $page Página.
	 * @throws InvalidArgumentException Si es menor que 1.
	 */
	private function page( int $page ): int {
		if ( $page < 1 ) {
			throw new InvalidArgumentException( 'page' );
		}
		return $page;
	}

	/**
	 * Rango `inicio...fin` en segundos UTC, ambos inclusivos en WooCommerce, así que el fin exclusivo resta un segundo.
	 *
	 * @param string $from Inicio.
	 * @param string $until Fin.
	 * @throws InvalidArgumentException Si el período no es válido.
	 */
	private function range( string $from, string $until ): string {
		$start = intdiv( EpisodePolicy::micros( $from ), 1000000 );
		$end   = intdiv( EpisodePolicy::micros( $until ) + 999999, 1000000 ) - 1;
		if ( $start > $end ) {
			throw new InvalidArgumentException( 'window' );
		}
		return $start . '...' . $end;
	}

	/**
	 * Normaliza una lista de pedidos.
	 *
	 * @param array<int,object> $orders Pedidos de WooCommerce.
	 * @return list<array<string,mixed>>
	 */
	private function snapshots( array $orders ): array {
		$out = array();
		foreach ( $orders as $order ) {
			if ( is_object( $order ) && 'shop_order' === $order->get_type() ) {
				$out[] = $this->safe( $order );
			}
		}
		return $out;
	}

	/**
	 * Lectura contenida por pedido: un importe ilegible no aborta la página. El pedido se devuelve marcado `unreadable` y la
	 * conciliación lo manda a revisión (`amount_unreadable`) sin asentar nada de él.
	 *
	 * @param object $order Pedido de WooCommerce.
	 * @return array<string,mixed>
	 */
	private function safe( object $order ): array {
		try {
			return $this->snapshot( $order );
		} catch ( InvalidArgumentException $error ) {
			return array(
				'order_id'   => (int) $order->get_id(),
				'unreadable' => 'amount_unreadable',
			);
		}
	}

	/**
	 * Un pedido sin datos personales. `paid` sigue el criterio común; sin él no hay cobro ni líneas vendidas.
	 *
	 * @param object $order Pedido de WooCommerce.
	 * @return array<string,mixed>
	 */
	private function snapshot( object $order ): array {
		$order->read_meta_data( true );
		$method  = (string) $order->get_payment_method();
		$wompi   = in_array( $method, array( 'wompi', 'wompi_wwp' ), true );
		$paid    = (bool) ( $this->is_paid )( $order );
		$proof   = $wompi ? (string) $order->get_meta( self::APPROVED, true ) : (string) $order->get_transaction_id();
		$cents   = (string) $order->get_meta( self::CENTS, true );
		$lines   = array();
		$refunds = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$lines[] = array(
				'item_id'      => (int) $item->get_id(),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'qty'          => max( 0, (int) $item->get_quantity() ),
				'net_minor'    => $this->minor( $item->get_total() ),
			);
		}
		foreach ( $order->get_refunds() as $refund ) {
			$refund_lines = array();
			foreach ( $refund->get_items( 'line_item' ) as $item ) {
				$refund_lines[] = array(
					'parent_item_id' => (int) $item->get_meta( '_refunded_item_id', true ),
					'product_id'     => (int) $item->get_product_id(),
					'variation_id'   => (int) $item->get_variation_id(),
					'qty'            => abs( (int) $item->get_quantity() ),
					'net_minor'      => abs( $this->minor( $item->get_total() ) ),
				);
			}
			$refunds[] = array(
				'refund_id'    => (int) $refund->get_id(),
				'at'           => $this->utc( $refund->get_date_created() ),
				'amount_minor' => abs( $this->minor( $refund->get_amount() ) ),
				'lines'        => $refund_lines,
			);
		}
		return array(
			'order_id'       => (int) $order->get_id(),
			'currency'       => (string) $order->get_currency(),
			'total_minor'    => $this->minor( $order->get_total() ),
			'source'         => $wompi ? 'wompi' : $this->source( $method ),
			'paid'           => $paid,
			'paid_at'        => $paid ? $this->utc( $order->get_date_paid() ) : null,
			'proof'          => '' !== $proof ? $proof : null,
			'approved_minor' => ctype_digit( $cents ) && '' !== $cents ? (int) $cents : null,
			'lines'          => $paid ? $lines : array(),
			'refunds'        => $refunds,
		);
	}

	/**
	 * Importe decimal a unidad menor (centavos) con aritmética de cadena: nunca pasa por un flotante. Redondea a medio hacia arriba
	 * en magnitud («19990.005» → 1999001). Acepta enteros, decimales con punto y miles con coma en grupos de tres («1,234.50»).
	 *
	 * @param mixed $amount Importe decimal tal como lo guarda WooCommerce.
	 * @throws InvalidArgumentException Si no es un número decimal sin ambigüedad: un importe dudoso no se asienta.
	 */
	public function minor( mixed $amount ): int {
		if ( is_float( $amount ) ) {
			$amount = rtrim( rtrim( sprintf( '%.8F', $amount ), '0' ), '.' );
		}
		if ( is_int( $amount ) ) {
			$amount = (string) $amount;
		}
		$text = is_string( $amount ) ? trim( $amount ) : '';
		if ( '' === $text && ( null === $amount || '' === $amount ) ) {
			return 0;
		}
		if ( 1 === preg_match( '/^[+-]?\d{1,3}(,\d{3})+(\.\d+)?$/D', $text ) ) {
			$text = str_replace( ',', '', $text );
		}
		if ( 1 !== preg_match( '/^([+-]?)(\d+)(?:\.(\d+))?$/D', $text, $m ) ) {
			throw new InvalidArgumentException( 'amount' );
		}
		$units = ltrim( $m[2], '0' );
		$frac  = str_pad( $m[3] ?? '', 3, '0' );
		$minor = ( '' === $units ? '0' : $units ) . substr( $frac, 0, 2 );
		if ( (int) $frac[2] >= 5 ) {
			$minor = self::increment( $minor );
		}
		$minor = ltrim( $minor, '0' );
		if ( '' === $minor ) {
			return 0;
		}
		if ( strlen( $minor ) > 18 ) {
			throw new InvalidArgumentException( 'amount' );
		}
		return ( '-' === $m[1] ? -1 : 1 ) * (int) $minor;
	}

	/**
	 * Suma uno a un entero decimal en cadena.
	 *
	 * @param string $digits Dígitos.
	 */
	private static function increment( string $digits ): string {
		$chars = str_split( $digits );
		for ( $i = count( $chars ) - 1; $i >= 0; --$i ) {
			if ( '9' !== $chars[ $i ] ) {
				++$chars[ $i ];
				return implode( '', $chars );
			}
			$chars[ $i ] = '0';
		}
		return '1' . implode( '', $chars );
	}

	/**
	 * Fecha de WooCommerce en UTC con microsegundos.
	 *
	 * @param object|null $date Fecha de WooCommerce.
	 */
	private function utc( ?object $date ): ?string {
		return null === $date ? null : gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) . '.000000';
	}

	/**
	 * Origen de la prueba para pasarelas que no son Wompi.
	 *
	 * @param string $method Identificador de pasarela.
	 */
	private function source( string $method ): string {
		$source = substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( $method ) ) ?? '', 0, 24 );
		return '' === $source ? 'other' : $source;
	}
}
