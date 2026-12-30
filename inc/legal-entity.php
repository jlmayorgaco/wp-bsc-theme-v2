<?php
/**
 * Datos legales del responsable del tratamiento de datos personales.
 *
 * ÚNICO LUGAR para completar la identificación legal que exige la Ley 1581 de 2012
 * (art. 17 y 18) y el Decreto 1377 de 2013 (compilado en el Decreto 1074 de 2015).
 * La política de privacidad (page-privacy.php) lee estos valores.
 *
 * Cómo completarlos: edita el arreglo de `bsc_legal_entity_defaults()` o, sin tocar el tema,
 * usa el filtro `bsc_legal_entity` desde un plugin propio:
 *
 *   add_filter( 'bsc_legal_entity', fn( $d ) => array_merge( $d, array( 'razon_social' => '...' ) ) );
 *
 * Mientras razón social y NIT estén vacíos, la página se identifica con el nombre
 * comercial "Bubbles Skin Care" y sus canales de contacto, y los administradores ven un
 * aviso con lo que falta. Los visitantes nunca ven marcadores vacíos.
 *
 * @package BSC2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valores por defecto. Déjalos vacíos hasta tener el dato confirmado.
 *
 * @return array<string,string>
 */
function bsc_legal_entity_defaults(): array {
	return array(
		// Nombre legal registrado en la Cámara de Comercio. Ej.: "Bubbles Skin Care S.A.S."
		'razon_social'      => '',
		// NIT con dígito de verificación. Ej.: "901.234.567-8"
		'nit'               => '',
		// Domicilio principal o dirección de notificación judicial. Ej.: "Calle 1 # 2-3, Bogotá, Colombia"
		'direccion'         => '',
		// Correo para consultas y reclamos sobre datos personales. Ej.: "datos@dominio.com"
		'correo_datos'      => 'info@bubblesskincare.com',
		// Celular o teléfono de atención. Vacío = se usa el número de WhatsApp configurado en el tema.
		'celular'           => '',
		// Fecha de entrada en vigencia de la política (texto visible).
		'fecha_vigencia'    => '30 de diciembre de 2026',
	);
}

/**
 * Datos legales ya resueltos (con contacto del tema como respaldo) y filtrables.
 *
 * @return array<string,string>
 */
function bsc_legal_entity(): array {
	$data = apply_filters( 'bsc_legal_entity', bsc_legal_entity_defaults() );
	$data = is_array( $data ) ? $data : array();
	$data = array_map(
		static fn( $value ) => is_scalar( $value ) ? trim( (string) $value ) : '',
		$data + bsc_legal_entity_defaults()
	);

	if ( '' === $data['celular'] && function_exists( 'bsc_get_whatsapp_display' ) ) {
		$data['celular'] = (string) bsc_get_whatsapp_display();
	}

	return $data;
}

/**
 * Campos legales que aún faltan (etiquetas en español), para el aviso de administración.
 *
 * @return string[]
 */
function bsc_legal_entity_missing(): array {
	$data    = bsc_legal_entity();
	$labels  = array(
		'razon_social' => 'razón social',
		'nit'          => 'NIT',
		'direccion'    => 'dirección',
		'correo_datos' => 'correo para datos personales',
	);
	$missing = array();
	foreach ( $labels as $key => $label ) {
		if ( '' === $data[ $key ] ) {
			$missing[] = $label;
		}
	}
	return $missing;
}

// Alias en español de la política de privacidad.
add_action(
	'template_redirect',
	static function () {
		$path = trim( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security
		if ( in_array( $path, array( 'politica-de-privacidad', 'politica-de-datos', 'politica-de-tratamiento-de-datos' ), true ) ) {
			wp_safe_redirect( function_exists( 'get_privacy_policy_url' ) && get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/privacy/' ), 301 );
			exit;
		}
	}
);
