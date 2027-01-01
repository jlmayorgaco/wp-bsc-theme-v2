<?php
/**
 * AUT-01: reglas puras de la puerta única de contacto, sin WordPress. Contactos ficticios; nada se envía.
 * Uso: php tests/contact-permission.php
 */
define( 'ABSPATH', __DIR__ . '/' );
function apply_filters( $hook, $value ) {
	return $value;
}
require dirname( __DIR__ ) . '/inc/contact-permission.php';

$ok  = 0;
$bad = 0;
$c   = static function ( bool $r, string $d ) use ( &$ok, &$bad ): void {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? ++$ok : ++$bad;
};

$now   = 1_800_000_000;
$day   = 86400;
$ana   = hash( 'sha256', 'contacto-ficticio-ana' );
$state = array( 'paused' => false, 'sources' => array( 'fuente_ficticia' ), 'recent' => array(), 'limit' => 1, 'window' => 7 * $day, 'now' => $now );
$req   = static fn( string $automation, string $channel = 'email' ): array => array( 'person' => $ana, 'channel' => $channel, 'automation' => $automation, 'origin_at' => $now - 2 * $day );
$facts = static fn( array $over = array(), array $consent = array() ): array => $over + array(
	'consent'           => $consent + array( 'channel' => 'email', 'purpose' => 'commercial', 'source' => 'fuente_ficticia', 'granted_at' => $now - 30 * $day ),
	'withdrawn_at'      => 0,
	'paid_after_origin' => false,
	'issue_open'        => false,
);
$why = static fn( array $d ): string => ( $d['allowed'] ? 'allow:' : 'deny:' ) . $d['reason'];

// Sin fuente configurada la respuesta es no contactar.
$c( 'deny:no_source' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), null, $state ) ), 'Sin fuente de permisos no se contacta.' );
$c( 'deny:no_source' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), array( 'consent' => null ), $state ) ), 'Evidencia incompleta equivale a no tener fuente.' );
$c( 'deny:no_source' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array( 'issue_open' => 'no' ) ), $state ) ), 'Un dato no booleano no se interpreta.' );

// Alta con prueba.
$allowed = bsc_contact_gate_evaluate( $req( 'cart' ), $facts(), $state );
$c( 'allow:allowed' === $why( $allowed ), 'Alta con prueba (fuente y fecha) permite.' );
$c( 'fuente_ficticia' === $allowed['source'] && $now - 30 * $day === $allowed['proof_at'] && 'commercial' === $allowed['purpose'], 'La decisión conserva fuente, fecha y finalidad.' );

// Falta de prueba.
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array( 'consent' => null ) ), $state ) ), 'Sin autorización no se contacta.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array(), array( 'granted_at' => 0 ) ), $state ) ), 'Autorización sin fecha no es prueba.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array(), array( 'granted_at' => $now + 60 ) ), $state ) ), 'Fecha futura no es prueba.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array(), array( 'source' => 'casilla_facturacion' ) ), $state ) ), 'Fuente fuera de la lista verificable no es prueba.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts(), array( 'sources' => array() ) + $state ) ), 'Con la lista de fuentes vacía (por defecto) nada pasa.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart', 'whatsapp' ), $facts(), $state ) ), 'El permiso del correo no vale para WhatsApp.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'review' ), $facts(), $state ) ), 'El permiso comercial no vale para seguimiento.' );
$c( 'deny:no_proof' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array(), array( 'purpose' => 'followup' ) ), $state ) ), 'El permiso de seguimiento no vale para comercial.' );
$c( 'deny:expired' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array(), array( 'expires_at' => $now - 1 ) ), $state ) ), 'Autorización vencida no permite.' );

// Baja.
$c( 'deny:withdrawn' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array( 'withdrawn_at' => $now - $day ) ), $state ) ), 'Baja posterior al alta niega.' );
$c( 'allow:allowed' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array( 'withdrawn_at' => $now - 40 * $day ) ), $state ) ), 'Alta nueva posterior a una baja antigua permite.' );

// Pedido pagado e incidencia abierta.
$c( 'deny:paid_order' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts( array( 'paid_after_origin' => true ) ), $state ) ), 'Pedido pagado suprime el recordatorio de carrito.' );
$c( 'deny:paid_order' === $why( bsc_contact_gate_evaluate( $req( 'payment_reminder' ), $facts( array( 'paid_after_origin' => true ), array( 'purpose' => 'followup' ) ), $state ) ), 'Pedido pagado suprime el recordatorio de pago.' );
$c( 'allow:allowed' === $why( bsc_contact_gate_evaluate( $req( 'review' ), $facts( array( 'paid_after_origin' => true ), array( 'purpose' => 'followup' ) ), $state ) ), 'Pedido pagado no suprime la solicitud de reseña (no es de venta).' );
$c( 'deny:issue_open' === $why( bsc_contact_gate_evaluate( $req( 'repurchase' ), $facts( array( 'issue_open' => true ) ), $state ) ), 'Incidencia abierta suprime recompra.' );
$c( 'deny:issue_open' === $why( bsc_contact_gate_evaluate( $req( 'review' ), $facts( array( 'issue_open' => true ), array( 'purpose' => 'followup' ) ), $state ) ), 'Incidencia abierta suprime también el seguimiento.' );

// Límite de frecuencia compartido.
$c( 'deny:frequency_limit' === $why( bsc_contact_gate_evaluate( $req( 'inactive' ), $facts(), array( 'recent' => array( $now - $day ) ) + $state ) ), 'Un contacto en la ventana agota el cupo de otra automatización.' );
$c( 'allow:allowed' === $why( bsc_contact_gate_evaluate( $req( 'inactive' ), $facts(), array( 'recent' => array( $now - 8 * $day ) ) + $state ) ), 'Un contacto fuera de la ventana no cuenta.' );

// Pausa general.
$c( 'deny:paused' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts(), array( 'paused' => true ) + $state ) ), 'La pausa general niega aun con permiso.' );
$c( 'deny:paused' === $why( bsc_contact_gate_evaluate( $req( 'cart' ), $facts(), array_diff_key( $state, array( 'paused' => 1 ) ) ) ), 'Sin estado de pausa conocido se asume pausa.' );

// Operativos y entradas inválidas.
$op = bsc_contact_gate_evaluate( $req( 'order_update' ), null, array( 'paused' => true ) + $state );
$c( 'allow:operational' === $why( $op ), 'El mensaje operativo no depende del permiso comercial ni de la pausa.' );
$c( 'deny:invalid' === $why( bsc_contact_gate_evaluate( $req( 'campana_x' ), $facts(), $state ) ), 'Automatización desconocida se niega.' );
$c( 'deny:invalid' === $why( bsc_contact_gate_evaluate( $req( 'cart', 'sms' ), $facts(), $state ) ), 'Canal desconocido se niega.' );
$c( 'deny:invalid' === $why( bsc_contact_gate_evaluate( array( 'person' => 'ana@example.invalid' ) + $req( 'cart' ), $facts(), $state ) ), 'La persona debe llegar seudonimizada.' );

// El módulo no envía ni contiene llamadas de envío.
$src = (string) file_get_contents( dirname( __DIR__ ) . '/inc/contact-permission.php' );
$c( ! preg_match( '/\b(wp_mail|wp_remote_\w+|curl_\w+)\s*\(/', $src ), 'La puerta no envía correo ni hace llamadas de red.' );

echo PHP_EOL . "Resultado: {$ok} PASS, {$bad} FAIL" . PHP_EOL;
exit( $bad > 0 ? 1 : 0 );
