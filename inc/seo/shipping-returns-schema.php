<?php
/**
 * Envío y devoluciones en los datos estructurados de producto (Google Search y Merchant Center).
 *
 * Los textos de origen son la página «Política de envíos» (page-shipping-returns.php) y las tarifas
 * de inc/shipping-rates.php. Si cambian allí, actualiza también estos valores.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Valores editables. Se pueden sobrescribir con el filtro `bsc_seo_shipping_returns_config`.
 *
 * @return array
 */
function bsc_seo_shipping_returns_config(): array {
	$config = array(
		// País de destino y de aplicación de la política (ISO 3166-1 alfa-2).
		'country'               => 'CO',
		// Manejo: «se despachan al siguiente día hábil después de confirmado el pago».
		// En temporada alta la página indica hasta 5 días hábiles; aquí va el caso normal.
		'handling_days_min'     => 0,
		'handling_days_max'     => 1,
		// Tránsito: «Ciudades principales: 1 a 3 días hábiles; resto del país: 1 a 8 días hábiles».
		// Un único rango debe cubrir todo el país, por eso se usa el del resto del país.
		'transit_days_min'      => 1,
		'transit_days_max'      => 8,
		// Devolución: derecho de retracto de 5 días hábiles posteriores a la entrega.
		'return_days'           => 5,
		// «Puedes realizar el cambio en nuestro punto físico en Bogotá» o enviar el producto.
		'return_methods'        => array( 'https://schema.org/ReturnInStore', 'https://schema.org/ReturnByMail' ),
		// «El cliente debe asumir el costo del envío de devolución».
		'return_fees'           => 'https://schema.org/ReturnShippingFees',
		// Search does not support addressRegion for Colombia. Publish the actual
		// range as MonetaryAmount, with a single value only when the rate is flat.
		'shipping_rate_source'  => 'range',
	);
	return (array) apply_filters( 'bsc_seo_shipping_returns_config', $config );
}

/** Tarifa base en COP según la tarifa vigente (inc/shipping-rates.php). */
function bsc_seo_base_shipping_rate( array $config ): int {
	switch ( $config['shipping_rate_source'] ) {
		case 'bogota':
			return function_exists( 'bsc_get_bogota_shipping_price' ) ? bsc_get_bogota_shipping_price() : 10000;
		case 'san_andres':
			return function_exists( 'bsc_get_san_andres_shipping_price' ) ? bsc_get_san_andres_shipping_price() : 38000;
		default:
			return function_exists( 'bsc_get_other_shipping_price' ) ? bsc_get_other_shipping_price() : 18000;
	}
}

/**
 * OfferShippingDetails para un precio dado (el envío es gratis desde el umbral, inclusive).
 *
 * @param float $price Precio de la oferta en COP.
 */
function bsc_seo_offer_shipping_details( float $price ): array {
	$config    = bsc_seo_shipping_returns_config();
	$threshold = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) );
	$rates     = array( 0 );
	if ( $price < $threshold ) {
		$sources = 'range' === $config['shipping_rate_source'] ? array( 'bogota', 'other', 'san_andres' ) : array( $config['shipping_rate_source'] );
		$rates = array_map( static fn( $source ) => bsc_seo_base_shipping_rate( array( 'shipping_rate_source' => $source ) ), $sources );
	}
	$amount = min( $rates ) === max( $rates )
		? array( 'value' => min( $rates ) )
		: array( 'minValue' => min( $rates ), 'maxValue' => max( $rates ) );
	$days      = static fn( int $min, int $max ): array => array(
		'@type'    => 'QuantitativeValue',
		'minValue' => $min,
		'maxValue' => $max,
		'unitCode' => 'DAY',
	);

	return array(
		'@type'               => 'OfferShippingDetails',
		'shippingRate'        => $amount + array(
			'@type'    => 'MonetaryAmount',
			'currency' => get_woocommerce_currency(),
		),
		'shippingDestination' => array(
			'@type'          => 'DefinedRegion',
			'addressCountry' => $config['country'],
		),
		'deliveryTime'        => array(
			'@type'        => 'ShippingDeliveryTime',
			'handlingTime' => $days( (int) $config['handling_days_min'], (int) $config['handling_days_max'] ),
			'transitTime'  => $days( (int) $config['transit_days_min'], (int) $config['transit_days_max'] ),
		),
	);
}

/** MerchantReturnPolicy según la política publicada (retracto de 5 días hábiles, producto sin abrir). */
function bsc_seo_merchant_return_policy(): array {
	$config = bsc_seo_shipping_returns_config();
	return array(
		'@type'                => 'MerchantReturnPolicy',
		'applicableCountry'    => $config['country'],
		'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
		'merchantReturnDays'   => (int) $config['return_days'],
		'returnMethod'         => array_values( (array) $config['return_methods'] ),
		'returnFees'           => $config['return_fees'],
	);
}

/** Añade envío y devoluciones a una oferta ya construida. */
function bsc_seo_add_offer_policies( array $offer ): array {
	if ( isset( $offer['price'] ) && is_numeric( $offer['price'] ) ) {
		$offer['shippingDetails']        = bsc_seo_offer_shipping_details( (float) $offer['price'] );
		$offer['hasMerchantReturnPolicy'] = bsc_seo_merchant_return_policy();
	}
	return $offer;
}
