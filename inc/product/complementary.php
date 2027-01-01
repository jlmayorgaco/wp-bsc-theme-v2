<?php
/**
 * Bloque «Complétalo con» en la ficha de producto y en la bolsa.
 *
 * Apagado por defecto (opción bsc_complementary_enabled). Las reglas viven en
 * inc/product/complement-rules.php. La adición reutiliza el botón y el JS de la bolsa;
 * nada se agrega solo y nunca se limita la compra.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Interruptor general del bloque. */
function bsc_complementary_enabled(): bool {
	return (bool) get_option( 'bsc_complementary_enabled', 0 );
}

/** Reglas del dueño, con valores seguros por defecto. */
function bsc_complementary_config(): array {
	$file   = get_template_directory() . '/inc/product/complement-rules.php';
	$config = is_readable( $file ) ? include $file : array();
	$config = apply_filters( 'bsc_complementary_config', is_array( $config ) ? $config : array() );
	$max    = max( 1, min( 4, (int) ( $config['maximo'] ?? 4 ) ) );
	$min    = max( 1, min( $max, (int) ( $config['minimo'] ?? 2 ) ) );

	return array(
		'minimo' => $min,
		'maximo' => $max,
		'reglas' => is_array( $config['reglas'] ?? null ) ? $config['reglas'] : array(),
	);
}

/** Resuelve un SKU o un ID numérico a un ID de producto. */
function bsc_complementary_resolve_id( $reference ): int {
	if ( is_int( $reference ) ) {
		return max( 0, $reference );
	}
	if ( ! is_string( $reference ) || '' === trim( $reference ) ) {
		return 0;
	}
	$reference = trim( $reference );

	return ctype_digit( $reference ) ? (int) $reference : (int) wc_get_product_id_by_sku( $reference );
}

/** IDs de producto y variación presentes en la bolsa. */
function bsc_complementary_cart_ids(): array {
	$ids = array();
	if ( function_exists( 'WC' ) && WC()->cart instanceof WC_Cart ) {
		foreach ( WC()->cart->get_cart() as $line ) {
			$ids[] = (int) ( $line['product_id'] ?? 0 );
			$ids[] = (int) ( $line['variation_id'] ?? 0 );
		}
	}

	return array_values( array_unique( array_filter( $ids ) ) );
}

/** Convierte el archivo de reglas al formato revisado que entiende la vista previa. */
function bsc_complementary_rules( array $source_ids ): array {
	$rules = array();
	foreach ( bsc_complementary_config()['reglas'] as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$source  = bsc_complementary_resolve_id( $rule['producto'] ?? null );
		$product = bsc_complementary_resolve_id( $rule['complemento'] ?? null );
		$reason  = is_string( $rule['motivo'] ?? null ) ? trim( $rule['motivo'] ) : '';
		if ( ! $source || ! $product || ! in_array( $source, $source_ids, true ) ) {
			continue;
		}
		$rule = array(
			'source_id'  => $source,
			'product_id' => $product,
			'approved'   => true,
			'reason'     => '' !== $reason ? $reason : 'Combina bien con lo que estás viendo',
			'evidence'   => 'BSC-18',
		);
		// Una variación exacta (SKU o ID de la variación) se ofrece tal cual; el padre solo no.
		if ( 'product_variation' === get_post_type( $product ) ) {
			$variation = wc_get_product( $product );
			// Con un atributo «cualquiera» habría que elegir: no es exacta y no ocupa el lugar del producto.
			if ( ! $variation instanceof WC_Product_Variation || in_array( '', array_map( 'strval', $variation->get_variation_attributes() ), true ) ) {
				continue;
			}
			$rule['product_id']   = (int) wp_get_post_parent_id( $product );
			$rule['variation_id'] = $product;
		}
		$rules[] = $rule;
	}

	return $rules;
}

/**
 * Producto que se ofrece: simple o variación exacta, publicado, con precio y en stock.
 * Devuelve null si no se puede añadir con un toque sin elegir nada más.
 */
function bsc_complementary_sellable( array $suggestion ): ?WC_Product {
	if ( ! empty( $suggestion['variant_key'] ) ) {
		return null; // Las opciones BSC (tono, talla) se eligen en la ficha.
	}
	$parent_id    = (int) ( $suggestion['product_id'] ?? 0 );
	$variation_id = (int) ( $suggestion['variation_id'] ?? 0 );
	$product      = wc_get_product( $variation_id ?: $parent_id );
	if ( ! $product instanceof WC_Product ) {
		return null;
	}
	if ( $variation_id ) {
		if ( ! $product instanceof WC_Product_Variation || $product->get_parent_id() !== $parent_id || 'publish' !== $product->get_status() ) {
			return null;
		}
		// Un atributo «cualquiera» obligaría a elegir: no es la variante exacta.
		if ( in_array( '', array_map( 'strval', $product->get_variation_attributes() ), true ) ) {
			return null;
		}
	} elseif ( ! $product->is_type( 'simple' ) ) {
		return null;
	}
	if ( 'instock' !== $product->get_stock_status() || ! $product->is_purchasable() || (float) $product->get_price() <= 0
		|| $product->get_meta( '_bsc_workshop_id', true )
		|| '' !== (string) get_post_field( 'post_password', $parent_id, 'raw' ) ) {
		return null;
	}

	return $product;
}

/** Cuántas sugerencias caben: en la bolsa, como mucho 2, para no alejar el botón de pago. */
function bsc_complementary_limit( string $context ): int {
	$max = bsc_complementary_config()['maximo'];

	return 'bag' === $context ? min( 2, $max ) : $max;
}

/**
 * Sugerencias disponibles para unos productos fuente.
 *
 * @param int[]  $source_ids Productos que la clienta mira o lleva.
 * @param string $context    'product' (ficha) o 'bag' (bolsa).
 * @return array{items:array[],shipping:array}
 */
function bsc_complementary_suggestions( array $source_ids, string $context = 'product' ): array {
	$empty = array( 'items' => array(), 'shipping' => array() );
	if ( ! function_exists( 'bsc_build_complement_preview' ) ) {
		return $empty;
	}
	$source_ids = array_values( array_unique( array_filter( array_map( 'absint', $source_ids ) ) ) );
	$rules      = $source_ids ? bsc_complementary_rules( $source_ids ) : array();
	if ( ! $rules ) {
		return $empty;
	}
	$config  = bsc_complementary_config();
	$preview = bsc_build_complement_preview( $source_ids, $rules, bsc_complementary_cart_ids(), 20 );
	$items   = array();
	foreach ( $preview['suggestions'] as $suggestion ) {
		$product = bsc_complementary_sellable( $suggestion );
		if ( ! $product ) {
			continue;
		}
		$items[] = array(
			'product' => $product,
			'reason'  => $suggestion['reason'],
			'price'   => (float) bsc_storefront_price_amount( $product ),
		);
	}

	$shipping = array();
	$cart_has_items = function_exists( 'WC' ) && WC()->cart instanceof WC_Cart && ! WC()->cart->is_empty();
	if ( $cart_has_items && function_exists( 'bsc_get_free_shipping_progress_payload' ) ) {
		$payload = bsc_get_free_shipping_progress_payload();
		if ( empty( $payload['qualified'] ) && (float) $payload['remaining'] > 0 && WC()->cart->needs_shipping() ) {
			$shipping = $payload;
			$remaining = (float) $payload['remaining'];
			// Primero lo que cierra la diferencia (el más barato de ellos), luego el resto en el orden de las reglas.
			$index = 0;
			foreach ( $items as &$entry ) {
				$entry['order'] = $index++;
			}
			unset( $entry );
			usort(
				$items,
				static function ( array $a, array $b ) use ( $remaining ): int {
					$a_closes = $a['price'] >= $remaining;
					$b_closes = $b['price'] >= $remaining;
					if ( $a_closes !== $b_closes ) {
						return $a_closes ? -1 : 1;
					}

					return $a_closes ? ( $a['price'] <=> $b['price'] ?: $a['order'] <=> $b['order'] ) : $a['order'] <=> $b['order'];
				}
			);
		}
	}

	$limit = bsc_complementary_limit( $context );
	$items = array_slice( $items, 0, $limit );
	if ( count( $items ) < min( $config['minimo'], $limit ) ) {
		return $empty;
	}

	return array( 'items' => $items, 'shipping' => $shipping );
}

/** Texto de envío gratis para la bolsa actual, o cadena vacía. */
function bsc_complementary_shipping_message(): string {
	if ( ! function_exists( 'WC' ) || ! WC()->cart instanceof WC_Cart || WC()->cart->is_empty() || ! WC()->cart->needs_shipping()
		|| ! function_exists( 'bsc_get_free_shipping_progress_payload' ) ) {
		return '';
	}
	$payload = bsc_get_free_shipping_progress_payload();

	return empty( $payload['qualified'] ) && (float) $payload['remaining'] > 0 ? (string) $payload['message'] : '';
}

/**
 * Pinta el bloque. $context: 'product' (ficha) o 'bag' (bolsa).
 *
 * @param int[] $source_ids Solo para la ficha; en la bolsa se usan los productos de la bolsa.
 */
function bsc_render_complementary( string $context, array $source_ids = array() ): void {
	if ( ! bsc_complementary_enabled() || ! function_exists( 'WC' ) ) {
		return;
	}
	if ( 'bag' === $context ) {
		$source_ids = array();
		if ( WC()->cart instanceof WC_Cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				$source_ids[] = (int) ( $line['product_id'] ?? 0 );
			}
		}
	} else {
		$context = 'product';
	}
	$result = bsc_complementary_suggestions( $source_ids, $context );
	if ( ! $result['items'] ) {
		return;
	}
	// El script viaja solo si el bloque se pinta (va en el pie, así que llega a tiempo).
	bsc_complementary_register_script();
	wp_enqueue_script( 'bsc-2-0-complementary' );
	get_template_part( 'components/products/complementary', null, array( 'context' => $context ) + $result );
}

/** Refresca el texto de envío gratis y la lista de la bolsa tras añadir un complemento. */
function bsc_ajax_complementary_bag(): void {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'complementary_bag', 60, MINUTE_IN_SECONDS );
	}
	if ( ! bsc_complementary_enabled() || ! WC()->cart instanceof WC_Cart ) {
		wp_send_json_error( array(), 404 );
	}
	WC()->cart->calculate_totals();
	$cart_html = '';
	if ( ! empty( $_POST['with_cart'] ) && class_exists( 'BSC_Checkout_Cart' ) && ! WC()->cart->is_empty() ) {
		ob_start();
		( new BSC_Checkout_Cart() )->render();
		$cart_html = (string) ob_get_clean();
	}
	$message = bsc_complementary_shipping_message();
	wp_send_json_success(
		array(
			'shipping'  => '' !== $message ? $message : ( WC()->cart->is_empty() ? '' : 'Tu pedido ya tiene envío gratis.' ),
			'cart_html' => $cart_html,
		)
	);
}
add_action( 'wp_ajax_bsc_complementary_bag', 'bsc_ajax_complementary_bag' );
add_action( 'wp_ajax_nopriv_bsc_complementary_bag', 'bsc_ajax_complementary_bag' );

/**
 * Registra el script sin encolarlo. bsc_render_complementary() lo encola solo cuando hay
 * sugerencias que pintar: apagado o sin reglas, la página no descarga nada extra.
 * Los estilos van en el CSS general del tema, sin archivo propio.
 */
function bsc_complementary_register_script(): void {
	if ( wp_script_is( 'bsc-2-0-complementary', 'registered' ) ) {
		return;
	}
	wp_register_script(
		'bsc-2-0-complementary',
		get_template_directory_uri() . '/js/complementary.js',
		array( 'jquery', 'bsc-2-0-add-to-cart' ),
		bsc_get_asset_version( 'js/complementary.js' ),
		true
	);
}
add_action( 'wp_enqueue_scripts', 'bsc_complementary_register_script', 30 );
