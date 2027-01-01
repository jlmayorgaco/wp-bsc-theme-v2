<?php
/**
 * BSC Contact Options — helper central para WhatsApp y datos de contacto.
 *
 * FUENTE ÚNICA DE VERDAD para el número de WhatsApp y los mensajes por contexto.
 * No hardcodear el número en ningún otro archivo del theme.
 *
 * @package BSC2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retorna el número de WhatsApp solo con dígitos.
 *
 * @return string
 */
function bsc_get_whatsapp_number() {
	$phone = (string) get_option( 'bsc_whatsapp_number', '' );
	$phone = preg_replace( '/\D+/', '', $phone );

	return $phone ?: '573156922859';
}

/** Editable storefront messages. Order, workshop and special-order links keep their own intent. */
function bsc_whatsapp_message_defaults(): array {
	return array(
		'general' => '¡Hola Bubble Skin Care! 🌈✨💗 Quiero más información sobre sus productos.',
		'product' => '¡Hola Bubble Skin Care! Tengo una pregunta sobre un producto de la tienda.',
		'support' => '¡Hola Bubble Skin Care! Necesito ayuda con mi pedido.',
	);
}

function bsc_clean_whatsapp_messages( array $input ): array {
	$messages = array();
	foreach ( bsc_whatsapp_message_defaults() as $key => $default ) {
		if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
			$value = sanitize_textarea_field( $input[ $key ] );
			if ( '' !== $value ) {
				$messages[ $key ] = $value;
			}
		}
	}
	return $messages;
}

function bsc_get_whatsapp_messages(): array {
	$saved = get_option( 'bsc_whatsapp_messages', array() );
	return bsc_clean_whatsapp_messages( is_array( $saved ) ? $saved : array() ) + bsc_whatsapp_message_defaults();
}

/** Return a prefilled link. Encode the message once, after choosing its context. */
function bsc_get_whatsapp_url( $context = 'general' ) {
	$phone    = bsc_get_whatsapp_number();
	$messages = bsc_get_whatsapp_messages() + array(
		'order'   => '¡Hola Bubble Skin Care! Tuve un problema con mi pedido y necesito ayuda.',
		'payment' => '¡Hola Bubble Skin Care! No pude abrir el pago en la web. ¿Me envían un enlace de pago?',
		'encargo' => '¡Hola Bubble Skin Care! 🌈✨💗 Quiero hacer un encargo.',
		'talleres' => '¡Hola Bubble Skin Care! Quiero más información sobre sus talleres coreanos.',
		'showroom' => '¡Hola Bubbles! Quiero agendar una visita al showroom de Bogotá y consultar la disponibilidad de un producto.',
		'pickup' => '¡Hola Bubbles! Ya pagué mi pedido en la web. ¿Me confirman cuándo puedo recogerlo en la oficina 101?',
		'asesoria' => '¡Hola Bubbles! Me gustaría agendar una asesoría de skincare online. ¿Qué horarios tienen disponibles?',
	);

	$msg = $messages[ $context ] ?? $messages['general'];

	return 'https://api.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode( $msg );
}

/**
 * Retorna el número de WhatsApp formateado para mostrar.
 *
 * @return string Número en formato +57 315 692 2859
 */
function bsc_get_whatsapp_display() {
	$phone = bsc_get_whatsapp_number();

	if ( 12 === strlen( $phone ) && 0 === strpos( $phone, '57' ) ) {
		return sprintf(
			'+%s %s %s %s',
			substr( $phone, 0, 2 ),
			substr( $phone, 2, 3 ),
			substr( $phone, 5, 3 ),
			substr( $phone, 8, 4 )
		);
	}

	return '+' . ltrim( $phone, '+' );
}
