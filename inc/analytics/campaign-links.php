<?php
/**
 * DEM-03: campaign links with a fixed UTM convention, a capped list of created links,
 * and paid-order results per campaign read from the attribution WooCommerce already saves.
 * Nothing here stores visitor data: the order keeps `_wc_order_attribution_utm_*` only when
 * the visitor granted consent (see order-attribution.php).
 */
defined( 'ABSPATH' ) || exit;

const BSC_CAMPAIGN_LINKS_OPTION = 'bsc_campaign_links';
const BSC_CAMPAIGN_LINKS_LIMIT  = 100;

/** @return array<string,array{label:string,source:string,medium:string}> Channel presets. */
function bsc_campaign_channel_presets(): array {
	return array(
		'instagram'  => array( 'label' => 'Instagram', 'source' => 'instagram', 'medium' => 'social' ),
		'tiktok'     => array( 'label' => 'TikTok', 'source' => 'tiktok', 'medium' => 'social' ),
		'whatsapp'   => array( 'label' => 'WhatsApp', 'source' => 'whatsapp', 'medium' => 'social' ),
		'influencer' => array( 'label' => 'Influencer', 'source' => 'influencer', 'medium' => 'referral' ),
		'google'     => array( 'label' => 'Google', 'source' => 'google', 'medium' => 'cpc' ),
		'email'      => array( 'label' => 'Email', 'source' => 'email', 'medium' => 'email' ),
	);
}

/** @return array<string,string> Fixed routes of the storefront that can receive a campaign. */
function bsc_campaign_route_choices(): array {
	return array(
		'shop'            => 'Tienda',
		'skin-quiz'       => 'Test de piel',
		'blog'            => 'Bubble blog',
		'bubble-creators' => 'Bubble Creators',
	);
}

/** Lowercase, no accents, hyphens instead of spaces and symbols. */
function bsc_campaign_normalize( string $value, int $max = 60 ): string {
	$value = strtolower( remove_accents( trim( $value ) ) );
	$value = preg_replace( '/[^a-z0-9]+/', '-', $value );
	$value = trim( (string) $value, '-' );
	return rtrim( substr( $value, 0, $max ), '-' );
}

/**
 * Validate the normalized name against what the order attribution filter keeps.
 *
 * @return string Empty when valid, otherwise the Spanish reason.
 */
function bsc_campaign_name_error( string $name ): string {
	if ( '' === $name ) {
		return 'Escribe un nombre de campaña con letras o números.';
	}
	if ( strlen( $name ) < 3 ) {
		return 'El nombre de campaña debe tener al menos 3 caracteres.';
	}
	if ( function_exists( 'bsc_campaign_sensitive_value' ) && bsc_campaign_sensitive_value( 'utm_campaign', $name ) ) {
		return 'El nombre parece contener un celular o un correo y el pedido no lo guardaría. Usa menos de 7 dígitos.';
	}
	return '';
}

/**
 * Build the final URL. The destination must belong to this site.
 *
 * @param array{source:string,medium:string,campaign:string,content?:string} $utm
 */
function bsc_campaign_build_url( string $destination, array $utm ): string {
	$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	if ( strtolower( (string) wp_parse_url( $destination, PHP_URL_HOST ) ) !== strtolower( $host ) ) {
		return '';
	}
	$destination = remove_query_arg( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content' ), $destination );
	$destination = strtok( $destination, '#' );
	$args        = array(
		'utm_source'   => $utm['source'],
		'utm_medium'   => $utm['medium'],
		'utm_campaign' => $utm['campaign'],
	);
	if ( '' !== ( $utm['content'] ?? '' ) ) {
		$args['utm_content'] = $utm['content'];
	}
	return add_query_arg( $args, $destination );
}

/** A product can be promoted only while published and not sold out. */
function bsc_campaign_product_is_available( int $product_id ): bool {
	if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) || 'publish' !== get_post_status( $product_id ) ) {
		return false;
	}
	if ( function_exists( 'bsc_catalog_product_is_sold_out' ) && bsc_catalog_product_is_sold_out( $product_id ) ) {
		return false;
	}
	return ! function_exists( 'bsc_catalog_id_is_sellable' ) || bsc_catalog_id_is_sellable( $product_id );
}

/**
 * Resolve a destination choice to a URL and a short label.
 *
 * @return array{url:string,label:string}|string Spanish error when invalid.
 */
function bsc_campaign_resolve_destination( string $type, string $value ) {
	switch ( $type ) {
		case 'home':
			return array( 'url' => home_url( '/' ), 'label' => 'Inicio' );
		case 'route':
			$routes = bsc_campaign_route_choices();
			return isset( $routes[ $value ] )
				? array( 'url' => home_url( '/' . $value . '/' ), 'label' => $routes[ $value ] )
				: 'Elige una ruta de la lista.';
		case 'category':
			$term = get_term( absint( $value ), 'product_cat' );
			if ( ! $term instanceof WP_Term || ( function_exists( 'bsc_catalog_term_has_sellable_products' ) && ! bsc_catalog_term_has_sellable_products( $term->term_id ) ) ) {
				return 'La categoría no existe o no tiene productos disponibles.';
			}
			$link = get_term_link( $term );
			return is_string( $link ) ? array( 'url' => $link, 'label' => 'Categoría: ' . $term->name ) : 'No se pudo generar el enlace de la categoría.';
		case 'landing':
			$id = absint( $value );
			if ( ! function_exists( 'bsc_campaign_landing_is_page' ) || ! bsc_campaign_landing_is_page( $id ) || 'publish' !== get_post_status( $id ) || '' !== (string) get_post_field( 'post_password', $id, 'raw' ) ) {
				return 'Elige una entrada de campaña publicada.';
			}
			if ( 'ended' === bsc_campaign_landing_state( bsc_campaign_landing_config( $id ) ) ) {
				return 'Esa entrada de campaña ya terminó. Cambia sus fechas o elige otra.';
			}
			return array( 'url' => (string) get_permalink( $id ), 'label' => 'Entrada de campaña: ' . get_the_title( $id ) );
		case 'product':
			$id = absint( $value );
			if ( ! bsc_campaign_product_is_available( $id ) ) {
				return 'Elige un producto disponible. Los agotados no se promocionan.';
			}
			return array( 'url' => (string) get_permalink( $id ), 'label' => 'Producto: ' . get_the_title( $id ) );
	}
	return 'Elige un destino.';
}

/**
 * Validate the form and return the link row, or a Spanish error.
 *
 * @param array<string,mixed> $input Unslashed form fields.
 * @return array<string,mixed>|string
 */
function bsc_campaign_make_link( array $input ) {
	$presets = bsc_campaign_channel_presets();
	$channel = sanitize_key( (string) ( $input['channel'] ?? '' ) );
	if ( ! isset( $presets[ $channel ] ) ) {
		return 'Elige un canal.';
	}
	// Check the original strings before a slug can disguise an email or truncate a phone.
	foreach ( array( 'campaign', 'content' ) as $field ) {
		$value = $input[ $field ] ?? '';
		if ( ! is_string( $value ) || bsc_campaign_sensitive_value( 'utm_' . $field, $value ) ) {
			return 'Usa un nombre y un contenido de campaña sin correos ni teléfonos.';
		}
		$input[ $field ] = sanitize_text_field( $value );
	}
	$campaign = bsc_campaign_normalize( $input['campaign'] );
	$error    = bsc_campaign_name_error( $campaign );
	if ( '' !== $error ) {
		return $error;
	}
	$content = bsc_campaign_normalize( $input['content'], 40 );
	if ( '' !== $content && function_exists( 'bsc_campaign_sensitive_value' ) && bsc_campaign_sensitive_value( 'utm_content', $content ) ) {
		return 'El contenido parece contener un celular o un correo. Quítalo.';
	}
	$destination = bsc_campaign_resolve_destination( sanitize_key( (string) ( $input['destination'] ?? '' ) ), (string) ( $input['destination_value'] ?? '' ) );
	if ( is_string( $destination ) ) {
		return $destination;
	}
	$utm = array(
		'source'   => $presets[ $channel ]['source'],
		'medium'   => $presets[ $channel ]['medium'],
		'campaign' => $campaign,
		'content'  => $content,
	);
	$url = bsc_campaign_build_url( $destination['url'], $utm );
	if ( '' === $url ) {
		return 'El destino debe ser una página de este sitio.';
	}
	return array(
		'url'         => $url,
		'channel'     => $channel,
		'source'      => $utm['source'],
		'medium'      => $utm['medium'],
		'campaign'    => $campaign,
		'content'     => $content,
		'destination' => $destination['label'],
		'created_at'  => current_time( 'mysql' ),
	);
}

/** @return array<int,array<string,mixed>> Newest first. */
function bsc_campaign_links(): array {
	$links = get_option( BSC_CAMPAIGN_LINKS_OPTION, array() );
	return is_array( $links ) ? array_values( array_filter( $links, 'is_array' ) ) : array();
}

function bsc_campaign_store_link( array $link ): void {
	$links = bsc_campaign_links();
	array_unshift( $links, $link );
	update_option( BSC_CAMPAIGN_LINKS_OPTION, array_slice( $links, 0, BSC_CAMPAIGN_LINKS_LIMIT ), false );
}

function bsc_campaign_delete_link( int $index ): void {
	$links = bsc_campaign_links();
	if ( isset( $links[ $index ] ) ) {
		unset( $links[ $index ] );
		update_option( BSC_CAMPAIGN_LINKS_OPTION, array_values( $links ), false );
	}
}

/**
 * Paid orders and revenue per source/medium/campaign for the stored links.
 * Only orders that bsc_analytics_order_is_paid accepts (Wompi approved id matching the
 * transaction) count; net of refunds.
 *
 * @param array<int,array<string,mixed>> $links
 * @return array<string,array{source:string,medium:string,campaign:string,orders:int,revenue:float}>
 */
function bsc_campaign_results( array $links ): array {
	$rows      = array();
	$campaigns = array();
	foreach ( $links as $link ) {
		$key = ( $link['source'] ?? '' ) . '|' . ( $link['medium'] ?? '' ) . '|' . ( $link['campaign'] ?? '' );
		if ( '||' === $key ) {
			continue;
		}
		$rows[ $key ] = array(
			'source'   => (string) $link['source'],
			'medium'   => (string) $link['medium'],
			'campaign' => (string) $link['campaign'],
			'orders'   => 0,
			'revenue'  => 0.0,
		);
		$campaigns[ (string) $link['campaign'] ] = true;
	}
	if ( ! $rows || ! function_exists( 'wc_get_orders' ) || ! function_exists( 'bsc_analytics_order_is_paid' ) ) {
		return $rows;
	}
	$args = array(
		'type'       => 'shop_order',
		'limit'      => 1000,
		'orderby'    => 'date',
		'order'      => 'DESC',
		'status'     => array_merge( wc_get_is_paid_statuses(), array( 'preparing', 'shipped', 'refunded' ) ),
		'meta_query' => array(
			array(
				'key'     => '_wc_order_attribution_utm_campaign',
				'value'   => array_keys( $campaigns ),
				'compare' => 'IN',
			),
		),
	);
	foreach ( wc_get_orders( $args ) as $order ) {
		if ( ! $order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! bsc_analytics_order_is_paid( $order ) ) {
			continue;
		}
		$key = strtolower( (string) $order->get_meta( '_wc_order_attribution_utm_source', true ) )
			. '|' . strtolower( (string) $order->get_meta( '_wc_order_attribution_utm_medium', true ) )
			. '|' . strtolower( (string) $order->get_meta( '_wc_order_attribution_utm_campaign', true ) );
		if ( ! isset( $rows[ $key ] ) ) {
			continue;
		}
		++$rows[ $key ]['orders'];
		$rows[ $key ]['revenue'] += max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
	}
	return $rows;
}
