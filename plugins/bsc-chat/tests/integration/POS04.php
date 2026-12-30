<?php
/**
 * Contrato de transportadora y piloto sin despachos (POS04).
 *
 * `CarrierSandbox` es el adaptador real del ensayo: vive en memoria, sin red, sin base de datos y sin archivos. Datos sintéticos.
 * Cada escenario crea su propio objeto: la lista corre directa e invertida, y repetida da lo mismo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Ports\CarrierGateway;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** @param bool $ok Condición. @param string $message Mensaje si falla. */
function p4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param mixed $actual Obtenido. @param mixed $expected Esperado. @param string $label Qué se comprueba. */
function p4_same( mixed $actual, mixed $expected, string $label ): void {
	p4_check( $actual === $expected, $label . ': esperado ' . var_export( $expected, true ) . ', obtenido ' . var_export( $actual, true ) . '.' );
}

/** @param array<string,mixed> $over Cambios sobre el envío sintético. @return array<string,mixed> */
function p4_ship( array $over = array() ): array {
	return array_merge(
		array(
			'order_id'       => 9001,
			'city_code'      => '11001',
			'recipient_name' => 'Clienta Sintética Uno',
			'phone'          => '3000000001',
			'address'        => 'Calle Falsa 123 Apto 4',
			'declared_value' => 120000,
			'weight_grams'   => 800,
			'pieces'         => 1,
			'cod_amount'     => 0,
		),
		$over
	);
}

/** @param array<string,mixed> $result Resultado. @param string $status Estado esperado. @param string $label Qué se comprueba. @param string $reason Motivo esperado, si importa. */
function p4_status( array $result, string $status, string $label, ?string $reason = null ): void {
	p4_same( array_keys( $result ), array( 'status', 'reason', 'carrier', 'guide', 'link', 'state' ), $label . ' (forma)' );
	p4_same( $result['status'], $status, $label );
	if ( null !== $reason ) {
		p4_same( $result['reason'], $reason, $label . ' (motivo)' );
	}
}

/** Camino normal: emitir, consultar, cancelar, volver a emitir. */
function p4_normal(): void {
	$gw = new CarrierSandbox();
	p4_check( $gw instanceof CarrierGateway, 'No cumple el puerto.' );
	p4_same( $gw->live(), false, 'El ensayo no es una integración activa' );
	p4_same( $gw->key(), 'sandbox', 'Clave' );
	$a = $gw->issue( 'POS04-normal-0001', p4_ship() );
	p4_status( $a, CarrierGateway::ISSUED, 'emisión', '' );
	p4_check( 1 === preg_match( '/^SBX[0-9A-F]{10}$/D', $a['guide'] ), 'Código de ensayo inesperado.' );
	p4_same( $a['state'], CarrierGateway::STATE_ISSUED, 'estado inicial' );
	p4_same( OnTracking::carrier( $a['link'] ), null, 'El enlace de ensayo no pasa por una transportadora autorizada' );
	p4_same( OnTracking::code( $a['guide'] ), $a['guide'], 'El código tiene forma de guía' );
	$q = $gw->query( $a['guide'] );
	p4_status( $q, CarrierGateway::FOUND, 'consulta' );
	p4_same( $q['guide'], $a['guide'], 'consulta, misma guía' );
	$c = $gw->cancel( 'POS04-normal-0002', $a['guide'] );
	p4_status( $c, CarrierGateway::CANCELLED, 'cancelación' );
	p4_same( $gw->query( $a['guide'] )['state'], CarrierGateway::STATE_CANCELLED, 'estado cancelado' );
	$b = $gw->issue( 'POS04-normal-0003', p4_ship() );
	p4_status( $b, CarrierGateway::ISSUED, 're-emisión tras cancelar' );
	p4_check( $b['guide'] !== $a['guide'], 'Otra clave debe dar otra guía.' );
	p4_status( $gw->query( 'SBX0000000000' ), CarrierGateway::NOT_FOUND, 'guía desconocida', 'unknown_guide' );
}

/** Idempotencia: repetir, reutilizar la clave con otro contenido, un solo pedido con una sola guía. */
function p4_idempotency(): void {
	$gw  = new CarrierSandbox();
	$one = $gw->issue( 'POS04-idem-00001', p4_ship() );
	for ( $i = 0; $i < 3; ++$i ) {
		$again = $gw->issue( 'POS04-idem-00001', p4_ship() );
		p4_status( $again, CarrierGateway::REPLAYED, 'repetición' );
		p4_same( $again['guide'], $one['guide'], 'repetición, misma guía' );
	}
	p4_status( $gw->issue( 'POS04-idem-00001', p4_ship( array( 'weight_grams' => 900 ) ) ), CarrierGateway::CONFLICT, 'clave con otro envío', 'key_reused' );
	p4_status( $gw->cancel( 'POS04-idem-00001', $one['guide'] ), CarrierGateway::CONFLICT, 'clave de emisión usada para cancelar', 'key_reused' );
	$dup = $gw->issue( 'POS04-idem-00002', p4_ship() );
	p4_status( $dup, CarrierGateway::REJECTED, 'segunda guía para el mismo pedido', 'duplicate_order' );
	p4_same( $dup['guide'], $one['guide'], 'se devuelve la guía vigente' );
	p4_status( $gw->issue( 'POS04-idem-00003', p4_ship( array( 'order_id' => 9002 ) ) ), CarrierGateway::ISSUED, 'otro pedido emite' );
	$c = $gw->cancel( 'POS04-idem-00004', $one['guide'] );
	p4_status( $gw->cancel( 'POS04-idem-00004', $one['guide'] ), CarrierGateway::REPLAYED, 'cancelación repetida' );
	p4_status( $gw->cancel( 'POS04-idem-00004', 'SBX0000000000' ), CarrierGateway::CONFLICT, 'clave de cancelación con otra guía' );
	p4_status( $gw->cancel( 'POS04-idem-00005', $one['guide'] ), CarrierGateway::ALREADY_CANCELLED, 'otra clave sobre guía ya cancelada' );
	p4_same( $c['guide'], $one['guide'], 'cancelación, misma guía' );
	foreach ( array( '', 'corta', str_repeat( 'a', 65 ), 'con espacio 123', "con\nsalto123", 'ñandú-12345' ) as $key ) {
		p4_status( $gw->issue( $key, p4_ship( array( 'order_id' => 9100 ) ) ), CarrierGateway::REJECTED, 'clave inválida', 'invalid_key' );
	}
}

/** Timeout incierto: bloquea una segunda emisión hasta conciliar. */
function p4_uncertain(): void {
	// Respuesta perdida y la transportadora sí emitió.
	$gw = new CarrierSandbox();
	$gw->inject( 'issue', 'timeout_applied' );
	$u = $gw->issue( 'POS04-unc-000001', p4_ship() );
	p4_status( $u, CarrierGateway::UNCERTAIN, 'timeout', 'timeout' );
	p4_same( $u['guide'], '', 'una respuesta incierta no entrega guía' );
	p4_status( $gw->issue( 'POS04-unc-000002', p4_ship() ), CarrierGateway::BLOCKED, 'otra clave, mismo pedido', 'uncertain_pending' );
	p4_status( $gw->issue( 'POS04-unc-000001', p4_ship() ), CarrierGateway::BLOCKED, 'misma clave sin conciliar', 'uncertain_pending' );
	p4_status( $gw->issue( 'POS04-unc-000003', p4_ship( array( 'order_id' => 9002 ) ) ), CarrierGateway::ISSUED, 'otro pedido no se bloquea' );
	$gw->inject( 'reconcile', 'down' );
	p4_status( $gw->reconcile( 'POS04-unc-000001' ), CarrierGateway::UNAVAILABLE, 'conciliar sin servicio' );
	p4_status( $gw->issue( 'POS04-unc-000002', p4_ship() ), CarrierGateway::BLOCKED, 'sigue bloqueado sin conciliar' );
	$r = $gw->reconcile( 'POS04-unc-000001' );
	p4_status( $r, CarrierGateway::ISSUED, 'conciliación halla la guía', 'reconciled' );
	p4_status( $gw->query( $r['guide'] ), CarrierGateway::FOUND, 'la guía conciliada existe' );
	p4_status( $gw->reconcile( 'POS04-unc-000001' ), CarrierGateway::REPLAYED, 'conciliar de nuevo' );
	p4_status( $gw->issue( 'POS04-unc-000001', p4_ship() ), CarrierGateway::REPLAYED, 'la misma clave ya no bloquea' );
	p4_status( $gw->issue( 'POS04-unc-000002', p4_ship() ), CarrierGateway::REJECTED, 'ya hay guía vigente', 'duplicate_order' );
	p4_status( $gw->reconcile( 'POS04-unc-desconocida' ), CarrierGateway::NOT_FOUND, 'clave desconocida', 'unknown_key' );

	// Respuesta perdida y la transportadora no emitió.
	$gw = new CarrierSandbox();
	$gw->inject( 'issue', 'timeout_lost' );
	p4_status( $gw->issue( 'POS04-unc-000011', p4_ship() ), CarrierGateway::UNCERTAIN, 'timeout sin proceso' );
	p4_status( $gw->issue( 'POS04-unc-000012', p4_ship() ), CarrierGateway::BLOCKED, 'bloqueado' );
	p4_status( $gw->reconcile( 'POS04-unc-000011' ), CarrierGateway::NOT_FOUND, 'nada que conciliar', 'not_processed' );
	p4_status( $gw->issue( 'POS04-unc-000011', p4_ship() ), CarrierGateway::ISSUED, 'tras conciliar la clave se puede usar' );

	// Cancelación incierta: bloquea cancelar y volver a emitir.
	$gw = new CarrierSandbox();
	$g  = $gw->issue( 'POS04-unc-000021', p4_ship() )['guide'];
	$gw->inject( 'cancel', 'timeout_applied' );
	p4_status( $gw->cancel( 'POS04-unc-000022', $g ), CarrierGateway::UNCERTAIN, 'cancelación incierta' );
	p4_status( $gw->cancel( 'POS04-unc-000023', $g ), CarrierGateway::BLOCKED, 'segunda cancelación bloqueada' );
	p4_status( $gw->issue( 'POS04-unc-000024', p4_ship() ), CarrierGateway::BLOCKED, 'no se emite otra mientras se duda de la cancelación' );
	p4_status( $gw->reconcile( 'POS04-unc-000022' ), CarrierGateway::CANCELLED, 'cancelación conciliada', 'reconciled' );
	p4_status( $gw->issue( 'POS04-unc-000024', p4_ship() ), CarrierGateway::ISSUED, 'tras conciliar se puede emitir' );
	$gw = new CarrierSandbox();
	$g  = $gw->issue( 'POS04-unc-000031', p4_ship() )['guide'];
	$gw->inject( 'cancel', 'timeout_lost' );
	$gw->cancel( 'POS04-unc-000032', $g );
	p4_status( $gw->reconcile( 'POS04-unc-000032' ), CarrierGateway::NOT_FOUND, 'cancelación no procesada', 'not_processed' );
	p4_same( $gw->query( $g )['state'], CarrierGateway::STATE_ISSUED, 'la guía sigue vigente' );
	p4_status( $gw->cancel( 'POS04-unc-000032', $g ), CarrierGateway::CANCELLED, 'se cancela con la misma clave' );
}

/** Falla cierta: reintentar con la misma clave es seguro y no duplica. */
function p4_down(): void {
	$gw = new CarrierSandbox();
	$gw->inject( 'issue', 'down' );
	p4_status( $gw->issue( 'POS04-down-00001', p4_ship() ), CarrierGateway::UNAVAILABLE, 'servicio caído', 'carrier_down' );
	$ok = $gw->issue( 'POS04-down-00001', p4_ship() );
	p4_status( $ok, CarrierGateway::ISSUED, 'reintento con la misma clave' );
	$gw->inject( 'query', 'down' );
	p4_status( $gw->query( $ok['guide'] ), CarrierGateway::UNAVAILABLE, 'consulta caída' );
	p4_status( $gw->query( $ok['guide'] ), CarrierGateway::FOUND, 'consulta repetida' );
	$gw->inject( 'cancel', 'down' );
	p4_status( $gw->cancel( 'POS04-down-00002', $ok['guide'] ), CarrierGateway::UNAVAILABLE, 'cancelación caída' );
	p4_status( $gw->cancel( 'POS04-down-00002', $ok['guide'] ), CarrierGateway::CANCELLED, 'cancelación reintentada' );
	foreach ( array( array( 'query', 'timeout_lost' ), array( 'reconcile', 'timeout_applied' ), array( 'issue', 'nada' ), array( 'otra', 'down' ) ) as $bad ) {
		try {
			$gw->inject( $bad[0], $bad[1] );
			throw new RuntimeException( 'Se aceptó un fallo imposible.' );
		} catch ( InvalidArgumentException ) {
			unset( $bad );
		}
	}
}

/** Cancelar solo antes de la recogida. */
function p4_dispatched(): void {
	$gw = new CarrierSandbox();
	$g  = $gw->issue( 'POS04-disp-00001', p4_ship() )['guide'];
	$gw->advance( $g, CarrierGateway::STATE_PICKED_UP );
	$r = $gw->cancel( 'POS04-disp-00002', $g );
	p4_status( $r, CarrierGateway::NOT_CANCELLABLE, 'ya recogida', 'already_dispatched' );
	p4_same( $r['state'], CarrierGateway::STATE_PICKED_UP, 'estado informado' );
	$gw->advance( $g, CarrierGateway::STATE_DELIVERED );
	p4_status( $gw->cancel( 'POS04-disp-00003', $g ), CarrierGateway::NOT_CANCELLABLE, 'entregada' );
	p4_same( $gw->query( $g )['state'], CarrierGateway::STATE_DELIVERED, 'la consulta no declara nada más que el estado' );
	foreach ( array( array( $g, CarrierGateway::STATE_ISSUED ), array( 'SBX0000000000', CarrierGateway::STATE_PICKED_UP ), array( $g, 'volando' ) ) as $bad ) {
		try {
			$gw->advance( $bad[0], $bad[1] );
			throw new RuntimeException( 'Se aceptó un avance imposible.' );
		} catch ( InvalidArgumentException ) {
			unset( $bad );
		}
	}
}

/** Validación del envío, cobertura y privacidad. */
function p4_validation(): void {
	$gw = new CarrierSandbox();
	$n  = 0;
	foreach (
		array(
			'order_id'       => array( 0, -4, '9001', 9.5 ),
			'city_code'      => array( '1100', '110011', 'ABCDE', 11001 ),
			'recipient_name' => array( '', ' Ana', str_repeat( 'x', 81 ) ),
			'phone'          => array( '300000000', '+573000000001', '30000000011' ),
			'address'        => array( '', str_repeat( 'x', 121 ) ),
			'declared_value' => array( 0, 50000001, '120000' ),
			'weight_grams'   => array( 0, 70001 ),
			'pieces'         => array( 0, 11 ),
			'cod_amount'     => array( -1, 50000001, '0' ),
		) as $field => $values
	) {
		foreach ( $values as $value ) {
			$r = $gw->issue( 'POS04-val-' . str_pad( (string) ++$n, 6, '0', STR_PAD_LEFT ), p4_ship( array( $field => $value ) ) );
			p4_status( $r, CarrierGateway::REJECTED, 'campo inválido ' . $field, 'invalid_shipment:' . $field );
		}
	}
	$short = p4_ship();
	unset( $short['phone'] );
	p4_status( $gw->issue( 'POS04-val-extra01', $short ), CarrierGateway::REJECTED, 'falta un campo', 'invalid_shipment:phone' );
	p4_status( $gw->issue( 'POS04-val-extra02', p4_ship( array( 'email' => 'x@example.com' ) ) ), CarrierGateway::REJECTED, 'campo ajeno', 'invalid_shipment:email' );
	p4_status( $gw->issue( 'POS04-val-extra03', p4_ship( array( 'city_code' => '99999' ) ) ), CarrierGateway::REJECTED, 'sin cobertura', 'out_of_coverage' );
	p4_status( $gw->issue( 'POS04-val-extra04', p4_ship( array( 'cod_amount' => 120000 ) ) ), CarrierGateway::ISSUED, 'contraentrega válida' );
	// Nada de lo anterior dejó guía: el pedido sigue sin vigente salvo la última emisión.
	$covered = new CarrierSandbox( array( '66001' ) );
	p4_status( $covered->issue( 'POS04-val-extra05', p4_ship() ), CarrierGateway::REJECTED, 'la cobertura es configurable', 'out_of_coverage' );
	p4_status( $covered->issue( 'POS04-val-extra05', p4_ship( array( 'city_code' => '66001' ) ) ), CarrierGateway::ISSUED, 'municipio cubierto' );

	// Privacidad: ninguna respuesta repite nombre, teléfono, dirección ni municipio.
	$gw = new CarrierSandbox();
	$gw->inject( 'issue', 'timeout_applied' );
	$seen = array( $gw->issue( 'POS04-pri-000001', p4_ship() ), $gw->reconcile( 'POS04-pri-000001' ), $gw->issue( 'POS04-pri-000001', p4_ship() ) );
	$seen[] = $gw->query( $seen[1]['guide'] );
	$seen[] = $gw->cancel( 'POS04-pri-000002', $seen[1]['guide'] );
	$text  = (string) json_encode( $seen );
	foreach ( array( 'Clienta Sintética', 'Sint', '3000000001', 'Calle Falsa', '11001', '120000' ) as $needle ) {
		p4_check( false === strpos( $text, $needle ), 'La respuesta repite un dato del envío: ' . $needle );
	}
}

/** Sin red, sin estado global, sin base de datos y sin conexión al módulo. */
function p4_isolation(): void {
	$source = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Store/CarrierSandbox.php' );
	p4_same( 1 === preg_match( '/curl_|fsockopen|stream_socket|file_get_contents|fopen\(|wp_remote|\bwpdb\b|\$wpdb|\$GLOBALS|\bstatic \$|mt_rand|\brand\(|random_|uniqid|microtime|\btime\(|date\(|DateTime|getenv|\$_(?:SERVER|ENV|GET|POST)/', $source ), false, 'El ensayo no usa red, archivos, reloj, azar ni estado global' );
	$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
	p4_same( false !== stripos( $module, 'CarrierGateway' ) || false !== stripos( $module, 'CarrierSandbox' ), false, 'No se conecta en Module.php' );
	$orders = (string) file_get_contents( __DIR__ . '/../../../../admin/bsc-orders-page.php' );
	p4_check( false !== strpos( $orders, 'function bsc_ajax_save_tracking' ), 'El ingreso manual de la guía debe seguir disponible.' );
	p4_same( false !== stripos( $orders, 'CarrierGateway' ) || false !== stripos( $orders, 'CarrierSandbox' ), false, 'Pedidos BSC no usa la transportadora' );
	// Dos instancias no comparten nada y el mismo guion da lo mismo.
	$a = new CarrierSandbox();
	$b = new CarrierSandbox();
	$x = $a->issue( 'POS04-iso-000001', p4_ship() );
	p4_status( $b->query( $x['guide'] ), CarrierGateway::NOT_FOUND, 'las instancias no comparten estado', 'unknown_guide' );
	p4_same( $b->issue( 'POS04-iso-000001', p4_ship() ), $x, 'mismo guion, mismo resultado' );
	// El puerto no deja salir un tipo ajeno.
	p4_same( ( new ReflectionClass( CarrierGateway::class ) )->isInterface(), true, 'CarrierGateway es una interfaz' );
	p4_same( array_map( static fn( ReflectionMethod $m ): string => $m->getName(), ( new ReflectionClass( CarrierGateway::class ) )->getMethods() ), array( 'key', 'live', 'query', 'issue', 'cancel', 'reconcile' ), 'Superficie del puerto' );
}

$scenarios = array(
	'normal'      => 'p4_normal',
	'idempotency' => 'p4_idempotency',
	'uncertain'   => 'p4_uncertain',
	'down'        => 'p4_down',
	'dispatched'  => 'p4_dispatched',
	'validation'  => 'p4_validation',
	'isolation'   => 'p4_isolation',
);
$exit      = 0;
try {
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $order ) {
		foreach ( $order as $name => $fn ) {
			try {
				$fn();
			} catch ( Throwable $e ) {
				throw new RuntimeException( $name . ': ' . $e->getMessage(), 0, $e );
			}
		}
	}
	echo "POS04 OK: emisión, consulta, cancelación y conciliación con clave idempotente, timeout incierto que bloquea, falla cierta reintentable, validación, privacidad y aislamiento; directa, invertida y repetida.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'POS04 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
}
exit( $exit );
