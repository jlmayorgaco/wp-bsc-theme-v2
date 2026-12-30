<?php
/** Group existing WooCommerce order attributes without exposing the original UTM or URL. */
defined( 'ABSPATH' ) || exit;

/** @return array{string,string} Stable key and display name. */
function bsc_order_channel( string $type, string $source, string $medium ): array {
	$type   = strtolower( trim( $type ) );
	$source = strtolower( trim( $source ) );
	$medium = strtolower( trim( $medium ) );
	if ( 'typein' === $type ) {
		return array( 'direct', 'Directo' );
	}
	if ( ! in_array( $type, array( 'utm', 'organic', 'referral' ), true ) || in_array( $source, array( '', 'unknown', '(none)', '(not set)', '(direct)' ), true ) ) {
		return array( 'unknown', 'Sin origen' );
	}

	// An Instagram referrer by itself cannot distinguish a paid link from a profile visit.
	$paid = 'utm' === $type && in_array( $medium, array( 'paid_social', 'paidsocial', 'paid-social', 'cpc', 'ppc', 'paid', 'paid_search' ), true );
	if ( in_array( $source, array( 'ig', 'instagram', 'instagram.com', 'www.instagram.com', 'l.instagram.com', 'm.instagram.com' ), true ) ) {
		if ( $paid ) {
			return array( 'instagram_paid', 'Instagram · anuncio' );
		}
		if ( 'utm' === $type && in_array( $medium, array( 'social', 'organic', 'organic_social', 'bio' ), true ) ) {
			return array( 'instagram_social', 'Instagram · orgánico etiquetado' );
		}
		return array( 'instagram', 'Instagram · sin clasificar' );
	}
	if ( in_array( $source, array( 'tiktok', 'tiktok.com', 'www.tiktok.com', 'vm.tiktok.com', 'm.tiktok.com' ), true ) ) {
		if ( $paid ) {
			return array( 'tiktok_paid', 'TikTok · anuncio' );
		}
		return 'utm' === $type && in_array( $medium, array( 'social', 'organic', 'organic_social', 'bio' ), true )
			? array( 'tiktok_social', 'TikTok · orgánico etiquetado' )
			: array( 'tiktok', 'TikTok · sin clasificar' );
	}
	if ( in_array( $source, array( 'whatsapp', 'whatsapp.com', 'api.whatsapp.com', 'web.whatsapp.com', 'wa.me', 'wa.link' ), true ) ) {
		return array( 'whatsapp', 'WhatsApp · enlace entrante' );
	}
	if ( 'utm' === $type && in_array( $source, array( 'creators', 'bsc_creators' ), true ) ) {
		return array( 'creators', 'Creators' );
	}
	if ( 'utm' === $type && 'influencer' === $source ) {
		return array( 'influencer', 'Influencer' );
	}
	if ( 'utm' === $type && 'email' === $source ) {
		return array( 'email', 'Email' );
	}
	if ( in_array( $source, array( 'google', 'google.com', 'www.google.com', 'google.com.co', 'www.google.com.co' ), true ) ) {
		if ( $paid ) {
			return array( 'google_paid', 'Google · anuncio' );
		}
		if ( 'organic' === $type || 'organic' === $medium ) {
			return array( 'google_search', 'Google · búsqueda orgánica' );
		}
		return array( 'google', 'Google · sin clasificar' );
	}
	if ( in_array( $source, array( 'fb', 'facebook', 'facebook.com', 'l.facebook.com', 'm.facebook.com', 'www.facebook.com' ), true ) ) {
		return $paid ? array( 'facebook_paid', 'Facebook · anuncio' ) : array( 'facebook', 'Facebook · sin clasificar' );
	}
	return $paid ? array( 'other_paid', 'Otro anuncio etiquetado' ) : array( 'other', 'Otro origen registrado' );
}

/** No additional order query. Created orders and dated cash flows use separate columns. */
function bsc_count_web_channel( array &$sales, WC_Order $order, string $event, float $amount = 0.0 ): void {
	$meta = static function ( string $key ) use ( $order ): string {
		$value = $order->get_meta( '_wc_order_attribution_' . $key, true );
		return is_string( $value ) ? $value : '';
	};
	list( $channel, $label ) = bsc_order_channel( $meta( 'source_type' ), $meta( 'utm_source' ), $meta( 'utm_medium' ) );
	$devices = array( 'mobile' => 'Móvil', 'tablet' => 'Tableta', 'desktop' => 'Computador', 'unknown' => 'Sin dato' );
	$device  = strtolower( trim( $meta( 'device_type' ) ) );
	$device  = isset( $devices[ $device ] ) ? $device : 'unknown';
	$key     = $channel . '/' . $device;
	$sales['channels'][ $key ] ??= array(
		'channel'   => $label,
		'device'    => $devices[ $device ],
		'created'   => 0,
		'confirmed' => 0,
		'payments'  => 0,
		'gross'     => 0.0,
		'refunded'  => 0.0,
	);
	$row = &$sales['channels'][ $key ];
	if ( 'created' === $event ) {
		++$row['created'];
		if ( bsc_analytics_order_is_paid( $order ) ) {
			++$row['confirmed'];
		}
	} elseif ( 'payment' === $event ) {
		++$row['payments'];
		$row['gross'] += $amount;
		if ( 'unknown' !== $channel ) {
			++$sales['payments_with_source'];
		}
	} elseif ( 'refund' === $event ) {
		$row['refunded'] += $amount;
	}
}
