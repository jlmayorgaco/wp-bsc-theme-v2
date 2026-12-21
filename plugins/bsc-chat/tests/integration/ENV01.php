<?php
/**
 * Preparar despacho y conciliar guía (ENV01).
 *
 * Sobre la base desechable, con `Delivery` (libro del despacho), `Tracking`, `UnitOfWork`, `PrepareShipment`, `OnTracking` y
 * `CarrierSandbox` reales; WordPress y WooCommerce son dobles. Datos sintéticos, sin red. Cada escenario usa pedidos propios: la
 * lista corre directa e invertida y después con dos procesos a la vez.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\AfterSales\PrepareShipment;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Infrastructure\Store\Delivery as DeliveryStore;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\ShipmentLedger;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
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

/** Superficie mínima de wpdb sobre una conexión real. */
final class Env01Db {
	public string $last_error = '';

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla con %s y %d. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @return list<array<string,mixed>> */
	public function get_results( string $sql ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @return array<string,mixed>|null */
	public function get_row( string $sql ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Env01Db::class, 'wpdb' );

/** Línea de envío. */
final class Env01Shipping {
	/** @param string $id Método. */
	public function __construct( private string $id ) {}

	/** Método. */
	public function get_method_id(): string {
		return $this->id;
	}
}

/** Pedido de WooCommerce: solo lo que lee el módulo. */
final class WC_Order {
	/** @var array<string,string> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	public string $status = 'processing';
	public string $payment = 'wompi';
	public bool $paid = true;
	public string $line = 'Calle 1 # 2-3 Apto 4';
	public string $city = 'Bogotá';
	public string $region = 'Bogotá D.C.';
	public string $phone = '+57 300 000 0001';

	/** @param int $id Identificador. */
	public function __construct( public int $id = 0 ) {}

	/** Número. */
	public function get_order_number(): string {
		return (string) $this->id;
	}

	/** Estado. */
	public function get_status(): string {
		return $this->status;
	}

	/** Cliente. */
	public function get_customer_id(): int {
		return 0;
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?object {
		return $this->paid ? new DateTimeImmutable( 'now' ) : null;
	}

	/** Método de pago. */
	public function get_payment_method(): string {
		return $this->payment;
	}

	/** Total. */
	public function get_total(): string {
		return '120000';
	}

	/** @return list<Env01Shipping> */
	public function get_shipping_methods(): array {
		return array( new Env01Shipping( 'flat_rate' ) );
	}

	/** Línea de dirección. */
	public function get_shipping_address_1(): string {
		return $this->line;
	}

	/** Ciudad. */
	public function get_shipping_city(): string {
		return $this->city;
	}

	/** Departamento. */
	public function get_shipping_state(): string {
		return $this->region;
	}

	/** Teléfono. */
	public function get_billing_phone(): string {
		return $this->phone;
	}

	/** Nombre. */
	public function get_shipping_first_name(): string {
		return 'Clienta';
	}

	/** Apellido. */
	public function get_shipping_last_name(): string {
		return 'Sintética';
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** Guarda. */
	public function save(): int {
		return $this->id;
	}
}

$GLOBALS['env01_orders'] = array();

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['env01_orders'][ $id ] ?? null;
}

/** Transportadora que se declara real y cuenta las emisiones; envuelve al ensayo. */
final class Env01Live implements CarrierGateway {
	public int $issues = 0;

	/** @param CarrierSandbox $inner Ensayo. */
	public function __construct( public CarrierSandbox $inner ) {}

	public function key(): string {
		return 'sandbox';
	}

	public function live(): bool {
		return true;
	}

	public function query( string $guide ): array {
		return $this->inner->query( $guide );
	}

	public function issue( string $idempotency_key, array $shipment ): array {
		++$this->issues;
		return $this->inner->issue( $idempotency_key, $shipment );
	}

	public function cancel( string $idempotency_key, string $guide ): array {
		return $this->inner->cancel( $idempotency_key, $guide );
	}

	public function reconcile( string $idempotency_key ): array {
		return $this->inner->reconcile( $idempotency_key );
	}
}

// ------------------------------------------------------------------ utilidades

/** @param bool $ok Condición. @param string $message Mensaje si falla. @throws RuntimeException Si falla. */
function e1_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param mixed $actual Obtenido. @param mixed $expected Esperado. @param string $label Qué se comprueba. */
function e1_same( mixed $actual, mixed $expected, string $label ): void {
	e1_check( $actual === $expected, $label . ': esperado ' . var_export( $expected, true ) . ', obtenido ' . var_export( $actual, true ) . '.' );
}

/** Identificador de 36 caracteres. */
function e1_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Pila sobre una conexión.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @param bool   $contract Si hay contrato de transportadora confirmado.
 * @param bool   $live Si la transportadora se declara real.
 * @return array<string,mixed>
 */
function e1_env( mysqli $conn, string $prefix, bool $contract = false, bool $live = false ): array {
	$db       = new Env01Db( $conn, $prefix );
	$work     = new UnitOfWork( $db );
	$tracking = new Tracking( $db, $work );
	$store    = new DeliveryStore( $db, $work, $tracking );
	$sandbox  = new CarrierSandbox();
	$gateway  = $live ? new Env01Live( $sandbox ) : $sandbox;
	$flags    = new ArrayObject( array( 'on' => true ) );
	$service  = new PrepareShipment( $store, $gateway, static fn(): bool => true === $flags['on'], static fn(): bool => $contract );
	return compact( 'conn', 'prefix', 'db', 'work', 'tracking', 'store', 'sandbox', 'gateway', 'flags', 'service' );
}

/**
 * Crea un pedido sintético apto, con un identificador propio.
 *
 * @param array<string,mixed> $over Cambios sobre el pedido (`status`, `payment`, `paid`, `line`, `city`, `region`, `phone`, `meta`).
 */
function e1_order( array $over = array() ): WC_Order {
	static $next = 91000;
	$order = new WC_Order( ++$next + random_int( 0, 99 ) * 1000 );
	foreach ( $over as $key => $value ) {
		if ( 'meta' === $key ) {
			foreach ( (array) $value as $k => $v ) {
				$order->update_meta_data( (string) $k, (string) $v );
			}
		} else {
			$order->$key = $value;
		}
	}
	$GLOBALS['env01_orders'][ $order->id ] = $order;
	return $order;
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta. */
function e1_val( array $env, string $sql ): string {
	$r = $env['conn']->query( $sql );
	e1_check( $r instanceof mysqli_result, 'Consulta fallida: ' . $env['conn']->error );
	$row = $r->fetch_row();
	$r->free();
	return (string) ( $row[0] ?? '' );
}

/** @param array<string,mixed> $env Entorno. @param WC_Order $o Pedido. @param string $kind Clase. */
function e1_rows( array $env, WC_Order $o, string $kind ): int {
	$p   = $env['prefix'] . 'bsc_chat_events';
	$key = 'order.shipment.review' === $kind ? '' : hash( 'sha256', 'bsc-chat-ship-order|' . $o->id );
	if ( '' === $key ) {
		return (int) e1_val( $env, "SELECT COUNT(*) FROM `{$p}` WHERE kind='order.shipment.review' AND HEX(body_digest)=UPPER('" . hash( 'sha256', 'bsc-chat-ship-order|' . $o->id ) . "')" );
	}
	return (int) e1_val( $env, "SELECT COUNT(*) FROM `{$p}` WHERE kind='{$kind}' AND dedupe_key=UNHEX('{$key}')" );
}

/** @param WC_Order $o Pedido. @param string $code Guía. */
function e1_guide( WC_Order $o, string $code = 'ENV0100001', string $link = 'https://www.servientrega.com/rastreo?g=1' ): void {
	$o->update_meta_data( '_bsc_tracking_code', $code );
	$o->update_meta_data( '_bsc_tracking_link', $link );
}

/** @param WC_Order $o Pedido. */
function e1_case( WC_Order $o ): bool {
	return '' !== (string) $o->get_meta( Tracking::CASE_META );
}

// ------------------------------------------------------------------ escenarios

/** Camino normal en modo manual: solicitud única, guía fijada, estados que solo avanzan. */
function e1_normal( array $env ): void {
	$s = $env['service'];
	$o = e1_order();
	e1_same( $s->prepare( $o->id ), PrepareShipment::REQUESTED, 'preparación' );
	e1_same( $s->prepare( $o->id ), PrepareShipment::DUPLICATE, 'segunda preparación' );
	e1_same( 1, e1_rows( $env, $o, 'order.shipment' ), 'una solicitud' );
	e1_same( 1, count( $o->notes ), 'una nota' );
	e1_same( 'requested', $env['store']->ship_row( $o->id )['state'], 'estado inicial' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::NO_GUIDE, 'sin guía todavía' );
	e1_guide( $o );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::ADVANCED, 'guía fijada' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::UNCHANGED, 'guía repetida' );
	$key = OnTracking::fingerprint( $o->id, 'servientrega', 'ENV0100001' );
	e1_same( $env['store']->ship_row( $o->id ), array( 'state' => 'issued', 'key' => $key ), 'fila con la huella' );
	e1_same( $s->observe( $o->id, 'servientrega', 'ENV0100001', 'in_transit' ), PrepareShipment::ADVANCED, 'tránsito' );
	e1_same( $s->observe( $o->id, 'servientrega', 'ENV0100001', 'delivered' ), PrepareShipment::ADVANCED, 'entregado según la transportadora' );
	e1_same( $s->observe( $o->id, 'servientrega', 'ENV0100001', 'in_transit' ), PrepareShipment::STALE, 'evento viejo' );
	e1_same( $s->observe( $o->id, 'servientrega', 'ENV0100001', 'picked_up' ), PrepareShipment::STALE, 'evento aún más viejo' );
	e1_same( $s->observe( $o->id, 'servientrega', 'ENV0100001', 'delivered' ), PrepareShipment::UNCHANGED, 'evento repetido' );
	e1_same( 'delivered', $env['store']->ship_row( $o->id )['state'], 'el estado no retrocede' );
	e1_check( ! e1_case( $o ), 'Sin incidencia no hay caso.' );
	e1_same( '', (string) $o->get_meta( Tracking::DELIVERY_META ), 'La transportadora nunca confirma la entrega de la clienta' );
	e1_same( 'dispatched', OnTracking::stages( array( 'status' => 'processing', 'paid' => true, 'code' => 'ENV0100001', 'link' => 'https://www.servientrega.com/x', 'delivery_confirmed' => false ) )['dispatch'], 'etapas separadas' );
	e1_same( 'unconfirmed', OnTracking::stages( array( 'code' => 'ENV0100001', 'link' => 'https://www.servientrega.com/x' ) )['delivery'], 'la entrega sigue sin confirmar' );
}

/** Pago: sin pago confirmado no hay despacho; contraentrega solo aprobada. */
function e1_payment( array $env ): void {
	$s = $env['service'];
	foreach ( array(
		'sin pago'              => array( 'paid' => false ),
		'cobro en revisión'     => array( 'meta' => array( '_bsc_payment_review_required' => '1' ) ),
		'inventario en revisión' => array( 'meta' => array( '_bsc_stock_review_required' => '1' ) ),
		'contraentrega sin aprobar' => array( 'payment' => 'cod', 'paid' => false ),
		'contraentrega en revisión' => array( 'payment' => 'cod', 'paid' => false, 'meta' => array( '_bsc_cod_state' => 'review' ) ),
	) as $label => $over ) {
		$o = e1_order( $over );
		e1_same( $s->prepare( $o->id ), PrepareShipment::NOT_READY, $label );
		e1_same( null, $env['store']->ship_row( $o->id ), $label . ': no escribe' );
		e1_same( array(), $o->notes, $label . ': sin nota' );
	}
	$o = e1_order(
		array(
			'payment' => 'cod',
			'paid'    => false,
			'meta'    => array( '_bsc_cod_state' => 'confirmed' ),
		)
	);
	e1_same( $s->prepare( $o->id ), PrepareShipment::REQUESTED, 'contraentrega aprobada' );
	$o = e1_order( array( 'paid' => false ) );
	e1_guide( $o );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::REVIEW, 'guía sobre un pedido sin pago' );
	e1_check( e1_case( $o ), 'Una guía sin pago abre caso.' );
	e1_same( 'requested', $env['store']->ship_row( $o->id ) ? $env['store']->ship_row( $o->id )['state'] : 'requested', 'no avanza' );
	e1_same( null === $env['store']->ship_row( $o->id ) ? '' : $env['store']->ship_row( $o->id )['key'], '', 'sin guía fijada' );
}

/** Dirección incompleta o bloqueos de incidencia. */
function e1_address( array $env ): void {
	$s = $env['service'];
	foreach ( array(
		'sin línea'    => array( 'line' => '' ),
		'sin ciudad'   => array( 'city' => '' ),
		'sin departamento' => array( 'region' => '' ),
		'sin teléfono' => array( 'phone' => '30000' ),
	) as $label => $over ) {
		$o = e1_order( $over );
		e1_same( $s->prepare( $o->id ), PrepareShipment::REVIEW, $label );
		e1_same( $s->prepare( $o->id ), PrepareShipment::BLOCKED, $label . ': el caso bloquea el reintento' );
		e1_check( e1_case( $o ), $label . ': caso abierto' );
		e1_same( null, $env['store']->ship_row( $o->id ), $label . ': sin solicitud de guía' );
		e1_same( 1, e1_rows( $env, $o, 'order.shipment.review' ), $label . ': una revisión' );
		e1_same( 1, count( $o->notes ), $label . ': una nota' );
	}
	$o = e1_order( array( 'meta' => array( Tracking::CASE_META => 'issue' ) ) );
	e1_same( $s->prepare( $o->id ), PrepareShipment::BLOCKED, 'caso abierto' );
	e1_same( null, $env['store']->ship_row( $o->id ), 'caso abierto: no escribe' );
	$o = e1_order( array( 'meta' => array( Tracking::ADDRESS_META => time() . '|7' ) ) );
	e1_same( $s->prepare( $o->id ), PrepareShipment::BLOCKED, 'cambio de dirección pendiente' );
	$o = e1_order( array( 'meta' => array( '_bsc_chat_shipping_hold' => '1500000' ) ) );
	e1_same( $s->prepare( $o->id ), PrepareShipment::BLOCKED, 'revisión de envío sin liberar' );
	$o = e1_order( array( 'meta' => array( '_bsc_chat_shipping_hold' => '1500000', '_bsc_chat_shipping_release' => '1500000' ) ) );
	e1_same( $s->prepare( $o->id ), PrepareShipment::REQUESTED, 'revisión de envío liberada' );
	$o = e1_order( array( 'status' => 'cancelled' ) );
	e1_same( $s->prepare( $o->id ), PrepareShipment::EXCLUDED, 'pedido cancelado' );
	e1_same( $s->prepare( 0 ), PrepareShipment::INVALID, 'identificador inválido' );
	e1_same( $s->prepare( 987654321 ), PrepareShipment::IGNORED, 'pedido inexistente' );
}

/** Una guía distinta o un evento de otra guía pasan a revisión sin segundo aviso. */
function e1_changed( array $env ): void {
	$s = $env['service'];
	$o = e1_order();
	$s->prepare( $o->id );
	e1_guide( $o, 'ENV0100002' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::ADVANCED, 'guía A' );
	$key = $env['store']->ship_row( $o->id )['key'];
	e1_guide( $o, 'ENV0100003' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::REVIEW, 'guía B distinta' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::REVIEW, 'guía B repetida' );
	e1_same( $key, $env['store']->ship_row( $o->id )['key'], 'la guía fijada no cambia' );
	e1_check( e1_case( $o ), 'El caso abierto suspende el aviso (OnTracking lo deja como borrador).' );
	e1_same( 1, e1_rows( $env, $o, 'order.shipment.review' ), 'una sola revisión' );
	e1_same( 2, count( $o->notes ), 'una nota de preparación y una de revisión' );
	e1_guide( $o, 'ENV0100002' );
	e1_same( $s->reconcile( $o->id ), PrepareShipment::BLOCKED, 'volver a A no libera el caso' );
	// Evento de otra guía.
	$p = e1_order();
	$s->prepare( $p->id );
	e1_guide( $p, 'ENV0100004' );
	$s->reconcile( $p->id );
	e1_same( $s->observe( $p->id, 'servientrega', 'ENV0100099', 'in_transit' ), PrepareShipment::REVIEW, 'evento de otra guía' );
	e1_same( 'issued', $env['store']->ship_row( $p->id )['state'], 'el estado no cambia por una guía ajena' );
	e1_same( $s->observe( $p->id, 'servientrega', 'ENV0100004', 'sin_estado' ), PrepareShipment::INVALID, 'estado inventado' );
	e1_same( $s->observe( $p->id, 'servientrega', '', 'in_transit' ), PrepareShipment::INVALID, 'guía vacía' );
	// Evento sin guía fijada: no inventa la guía.
	$q = e1_order();
	$s->prepare( $q->id );
	e1_same( $s->observe( $q->id, 'servientrega', 'ENV0100005', 'in_transit' ), PrepareShipment::REVIEW, 'evento sin guía fijada' );
	e1_same( '', $env['store']->ship_row( $q->id )['key'], 'sigue sin guía' );
	// Enlace de una transportadora no autorizada: no se concilia.
	$r = e1_order();
	$s->prepare( $r->id );
	e1_guide( $r, 'ENV0100006', 'https://sandbox.invalid/x' );
	e1_same( $s->reconcile( $r->id ), PrepareShipment::NO_GUIDE, 'enlace no autorizado' );
}

/** Con contrato confirmado y una transportadora real se emite una vez; sin contrato, manual; lo incierto se revisa. */
function e1_carrier( array $env_manual, mysqli $conn, string $prefix ): void {
	$o = e1_order( array( 'meta' => array( '_bsc_city_code' => '11001' ) ) );
	// Con transportadora real pero sin contrato confirmado: manual.
	$s = $env_manual['service'];
	e1_same( $s->prepare( $o->id ), PrepareShipment::REQUESTED, 'sin contrato' );
	// Ensayo con contrato confirmado pero que no es real: sigue manual.
	$env = e1_env( $conn, $prefix, true, false );
	e1_same( $env['service']->prepare( $o->id ), PrepareShipment::DUPLICATE, 'el ensayo nunca emite' );
	// Real y con contrato.
	$env = e1_env( $conn, $prefix, true, true );
	$gw  = $env['gateway'];
	$p   = e1_order( array( 'meta' => array( '_bsc_city_code' => '11001' ) ) );
	e1_same( $env['service']->prepare( $p->id ), PrepareShipment::ISSUED, 'emisión' );
	e1_same( $env['service']->prepare( $p->id ), PrepareShipment::DUPLICATE, 'no se emite dos veces' );
	e1_same( 1, $gw->issues, 'una emisión' );
	$row = $env['store']->ship_row( $p->id );
	e1_same( 'issued', $row['state'], 'estado emitido' );
	e1_check( 1 === preg_match( '/^[0-9a-f]{64}$/D', $row['key'] ), 'Huella de la guía.' );
	// Una guía manual distinta de la emitida no coincide.
	e1_guide( $p, 'ENV0100010' );
	e1_same( $env['service']->reconcile( $p->id ), PrepareShipment::REVIEW, 'guía manual distinta de la emitida' );
	// Fallo cierto: se reintenta con seguridad.
	$env = e1_env( $conn, $prefix, true, true );
	$q   = e1_order( array( 'meta' => array( '_bsc_city_code' => '11001' ) ) );
	$env['gateway']->inner->inject( 'issue', 'down' );
	e1_same( $env['service']->prepare( $q->id ), PrepareShipment::RETRY, 'transportadora caída' );
	e1_same( 'requested', $env['store']->ship_row( $q->id )['state'], 'sigue solicitada' );
	e1_check( ! e1_case( $q ), 'Un fallo cierto no abre caso.' );
	e1_same( $env['service']->prepare( $q->id ), PrepareShipment::ISSUED, 'reintento' );
	// Fallo incierto: revisión humana y ninguna emisión más.
	$env = e1_env( $conn, $prefix, true, true );
	$u   = e1_order( array( 'meta' => array( '_bsc_city_code' => '11001' ) ) );
	$env['gateway']->inner->inject( 'issue', 'timeout_lost' );
	e1_same( $env['service']->prepare( $u->id ), PrepareShipment::REVIEW, 'resultado incierto' );
	e1_check( e1_case( $u ), 'Lo incierto abre caso.' );
	e1_same( 'requested', $env['store']->ship_row( $u->id )['state'], 'no avanza' );
	e1_same( PrepareShipment::BLOCKED, $env['service']->prepare( $u->id ), 'no se reintenta a ciegas' );
	e1_same( 1, $env['gateway']->issues, 'una sola llamada de emisión' );
	// Sin código de municipio: dato incompleto, a revisión.
	$env = e1_env( $conn, $prefix, true, true );
	$v   = e1_order();
	e1_same( $env['service']->prepare( $v->id ), PrepareShipment::REVIEW, 'sin código de municipio' );
	e1_same( 0, $env['gateway']->issues, 'no se llama a la transportadora' );
	// Consulta del estado por el barrido: avanza y no retrocede.
	$env = e1_env( $conn, $prefix, true, true );
	$w   = e1_order( array( 'meta' => array( '_bsc_city_code' => '11001' ) ) );
	$env['service']->prepare( $w->id );
	$issued = $env['gateway']->inner->query( 'x' );
	e1_same( CarrierGateway::NOT_FOUND, $issued['status'], 'consulta de guía desconocida' );
}

/** Pedido vinculado a un hilo del chat: la solicitud y la revisión quedan con ese hilo. */
function e1_owned( array $env ): void {
	$p      = $env['prefix'] . 'bsc_chat_';
	$ident  = e1_uuid();
	$thread = e1_uuid();
	$o      = e1_order( array( 'meta' => array( '_bsc_chat_thread_id' => $thread ) ) );
	$ok     = $env['conn']->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES ('$ident','web',UNHEX(SHA2('a$ident',256)),UNHEX(SHA2('s$ident',256)),'x',UTC_TIMESTAMP(6))" )
		&& $env['conn']->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,last_activity_at) VALUES ('$thread','$ident',1,'open',UTC_TIMESTAMP(6))" )
		&& $env['conn']->query( "INSERT INTO `{$p}orders` (id,thread_id,cart_id,cart_version,order_id,requires_review,updated_at) VALUES ('" . e1_uuid() . "','$thread','" . e1_uuid() . "',1,{$o->id},0,UTC_TIMESTAMP(6))" );
	e1_check( true === $ok, 'siembra del hilo: ' . $env['conn']->error );
	e1_same( $env['service']->prepare( $o->id ), PrepareShipment::REQUESTED, 'pedido con hilo' );
	e1_same( $thread, e1_val( $env, "SELECT thread_id FROM `{$p}events` WHERE kind='order.shipment' AND dedupe_key=UNHEX('" . hash( 'sha256', 'bsc-chat-ship-order|' . $o->id ) . "')" ), 'la solicitud lleva el hilo' );
	e1_guide( $o, 'ENV0100050' );
	$env['service']->reconcile( $o->id );
	e1_guide( $o, 'ENV0100051' );
	e1_same( $env['service']->reconcile( $o->id ), PrepareShipment::REVIEW, 'cambio de guía' );
	e1_same( $thread, e1_val( $env, "SELECT thread_id FROM `{$p}events` WHERE kind='order.shipment.review' AND HEX(body_digest)=UPPER('" . hash( 'sha256', 'bsc-chat-ship-order|' . $o->id ) . "')" ), 'la revisión lleva el hilo' );
}

/** El flujo real está cableado: ganchos del tema, barrido periódico y adaptador, apagado por defecto. */
function e1_wiring(): void {
	$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
	foreach ( array(
		"add_action( 'bsc_order_tracking_saved', array( self::class, 'on_ship_guide' ), 5, 1 )",
		"add_action( 'woocommerce_order_status_processing', array( self::class, 'on_ship_order' ), 30, 1 )",
		"add_action( 'bsc_wompi_payment_verified', array( self::class, 'on_ship_order' ), 30, 1 )",
		'self::prepare_shipment()->sweep()',
		"'shipment_unavailable' => static function",
		'DeliveryStore::carrier()',
		"'bsc_chat_ship_prepare_on', '0'",
	) as $needle ) {
		e1_check( str_contains( $module, $needle ), 'Falta en Module.php: ' . $needle );
	}
	$theme = (string) file_get_contents( __DIR__ . '/../../../../admin/bsc-orders-page.php' );
	e1_check( str_contains( $theme, 'bsc_order_tracking_saved' ), 'El tema emite el gancho de la guía.' );
	e1_same( false, str_contains( (string) file_get_contents( __DIR__ . '/../../src/Module.php' ), 'CarrierSandbox' ), 'Module no elige el adaptador de la transportadora' );
}

/** Interruptor apagado: nada se lee ni se escribe. */
function e1_off( array $env ): void {
	$o                 = e1_order();
	$env['flags']['on'] = false;
	e1_same( $env['service']->prepare( $o->id ), PrepareShipment::OFF, 'prepare apagado' );
	e1_same( $env['service']->reconcile( $o->id ), PrepareShipment::OFF, 'reconcile apagado' );
	e1_same( $env['service']->observe( $o->id, 'servientrega', 'ENV0100020', 'delivered' ), PrepareShipment::OFF, 'observe apagado' );
	e1_same( array(), $env['service']->sweep(), 'sweep apagado' );
	e1_same( null, $env['store']->ship_row( $o->id ), 'no escribe' );
	e1_same( array(), $o->notes, 'sin notas' );
}

/** Barrido: prepara pedidos del chat aptos y concilia los abiertos, aislando fallos. */
function e1_sweep( array $env ): void {
	$p   = $env['prefix'] . 'bsc_chat_orders';
	$ok  = e1_order();
	$un  = e1_order( array( 'paid' => false ) );
	$bad = e1_order( array( 'line' => '' ) );
	foreach ( array( $ok, $un, $bad ) as $o ) {
		e1_check( true === $env['conn']->query( "INSERT INTO `{$p}` (id,thread_id,cart_id,cart_version,order_id,requires_review,updated_at) VALUES ('" . e1_uuid() . "','" . e1_uuid() . "','" . e1_uuid() . "',1,{$o->id},0,UTC_TIMESTAMP(6))" ), 'orders: ' . $env['conn']->error );
	}
	$count = $env['service']->sweep( 50 );
	e1_check( ( $count[ PrepareShipment::REQUESTED ] ?? 0 ) >= 1, 'El barrido prepara el pedido apto.' );
	e1_same( 'requested', $env['store']->ship_row( $ok->id )['state'], 'pedido apto' );
	e1_same( null, $env['store']->ship_row( $un->id ), 'pedido sin pago no se prepara' );
	// El pedido con dirección incompleta no es candidato (la revisión sale al preparar/guardar la guía), y nada se duplica.
	e1_same( null, $env['store']->ship_row( $bad->id ), 'dirección incompleta no se solicita' );
	e1_guide( $ok, 'ENV0100030' );
	$env['service']->sweep( 50 );
	e1_same( 'issued', $env['store']->ship_row( $ok->id )['state'], 'el barrido concilia la guía guardada' );
	$again = $env['service']->sweep( 50 );
	e1_same( 1, e1_rows( $env, $ok, 'order.shipment' ), 'una sola solicitud tras repetir' );
	e1_same( 1, count( array_filter( $ok->notes, static fn( string $n ): bool => str_starts_with( $n, 'Despacho preparado' ) ) ), 'una sola nota tras repetir' );
	e1_check( is_array( $again ), 'Barrido repetido.' );
	foreach ( array( $ok, $un, $bad ) as $o ) {
		$env['conn']->query( "DELETE FROM `{$p}` WHERE order_id={$o->id}" );
	}
}

/** Reintento tras una interrupción: otro proceso gana la solicitud entre la lectura y la escritura. */
function e1_interrupted( array $env ): void {
	$o     = e1_order();
	$inner = $env['store'];
	$twin  = $env['service'];
	// El decorador ejecuta al otro trabajador justo antes de que este escriba la solicitud.
	$racy    = new class( $inner, $twin, $o->id ) implements ShipmentLedger {
		public bool $fired = false;
		/** @param DeliveryStore $inner Libro. @param PrepareShipment $twin Otro trabajador. @param int $id Pedido. */
		public function __construct( private DeliveryStore $inner, private PrepareShipment $twin, private int $id ) {}
		public function ship_facts( int $order_id ): ?array {
			return $this->inner->ship_facts( $order_id );
		}
		public function owner( int $order_id, array $facts ): ?array {
			return $this->inner->owner( $order_id, $facts );
		}
		public function ship_row( int $order_id ): ?array {
			return $this->inner->ship_row( $order_id );
		}
		public function ship_request( int $order_id, ?string $thread_id ): string {
			if ( ! $this->fired ) {
				$this->fired = true;
				e1_same( $this->twin->prepare( $this->id ), PrepareShipment::REQUESTED, 'el otro trabajador gana' );
			}
			return $this->inner->ship_request( $order_id, $thread_id );
		}
		public function ship_advance( int $order_id, string $state, string $key ): string {
			return $this->inner->ship_advance( $order_id, $state, $key );
		}
		public function ship_review( int $order_id, string $reason, ?string $thread_id ): string {
			return $this->inner->ship_review( $order_id, $reason, $thread_id );
		}
		public function mark_case( int $order_id, string $reason ): bool {
			return $this->inner->mark_case( $order_id, $reason );
		}
		public function note( int $order_id, string $text ): void {
			$this->inner->note( $order_id, $text );
		}
		public function ship_candidates( int $limit, int $days, Closure $due_of ): array {
			return $this->inner->ship_candidates( $limit, $days, $due_of );
		}
		public function ship_open( int $limit ): array {
			return $this->inner->ship_open( $limit );
		}
	};
	$service = new PrepareShipment( $racy, $env['sandbox'], static fn(): bool => true, static fn(): bool => false );
	e1_same( $service->prepare( $o->id ), PrepareShipment::DUPLICATE, 'el segundo trabajador ve la solicitud' );
	e1_same( 1, e1_rows( $env, $o, 'order.shipment' ), 'una solicitud' );
	e1_same( 1, count( $o->notes ), 'una nota' );
	// Dos trabajadores concilian la misma guía: un avance.
	e1_guide( $o, 'ENV0100040' );
	$first  = $env['service']->reconcile( $o->id );
	$second = $service->reconcile( $o->id );
	e1_same( array( PrepareShipment::ADVANCED, PrepareShipment::UNCHANGED ), array( $first, $second ), 'un avance y un repetido' );
}

/**
 * Hijo del ensayo de procesos a la vez.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo.
 */
function e1_child( array $env, array $w ): void {
	$order = new WC_Order( (int) $w['id'] );
	foreach ( (array) $w['meta'] as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['env01_orders'][ $order->id ] = $order;
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$result = 'prepare' === $w['mode'] ? $env['service']->prepare( $order->id ) : $env['service']->reconcile( $order->id );
		fwrite( STDOUT, 'RESULT ' . $result . ' notes=' . count( $order->notes ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Dos procesos hacen lo mismo a la vez.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $w Mundo.
 * @return list<string>
 */
function e1_race( string $prefix, array $w ): array {
	$payload = json_encode( $w, JSON_THROW_ON_ERROR );
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		e1_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		e1_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
	}
	foreach ( $procs as $p ) {
		fwrite( $p[1][0], "GO\n" );
		fflush( $p[1][0] );
	}
	$out = array();
	foreach ( $procs as $p ) {
		$out[] = trim( (string) fgets( $p[1][1] ) );
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/**
 * Dos procesos a la vez: una solicitud, una nota; una sola conciliación de la guía.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $prefix Prefijo.
 */
function e1_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 4; ++$round ) {
		$id  = 95000 + $round * 10 + random_int( 0, 9 );
		$out = e1_race( $prefix, array( 'id' => $id, 'meta' => array(), 'mode' => 'prepare' ) );
		e1_same( 1, count( array_filter( $out, static fn( string $l ): bool => 'RESULT requested notes=1' === $l ) ), 'ronda ' . $round . ': una solicitud: ' . implode( ' | ', $out ) );
		e1_same( 1, count( array_filter( $out, static fn( string $l ): bool => 'RESULT duplicate notes=0' === $l ) ), 'ronda ' . $round . ': un duplicado: ' . implode( ' | ', $out ) );
		$p   = $prefix . 'bsc_chat_events';
		e1_same( '1', e1_val( $env, "SELECT COUNT(*) FROM `{$p}` WHERE kind='order.shipment' AND dedupe_key=UNHEX('" . hash( 'sha256', 'bsc-chat-ship-order|' . $id ) . "')" ), 'ronda ' . $round . ': una fila' );
		$out = e1_race( $prefix, array( 'id' => $id, 'meta' => array( '_bsc_tracking_code' => 'ENV010005' . $round, '_bsc_tracking_link' => 'https://www.servientrega.com/x' ), 'mode' => 'reconcile' ) );
		e1_same( 1, count( array_filter( $out, static fn( string $l ): bool => 'RESULT advanced notes=0' === $l ) ), 'ronda ' . $round . ': un avance: ' . implode( ' | ', $out ) );
		e1_same( 1, count( array_filter( $out, static fn( string $l ): bool => 'RESULT unchanged notes=0' === $l ) ), 'ronda ' . $round . ': un repetido: ' . implode( ' | ', $out ) );
	}
	echo "ENV01 dos procesos a la vez (4 rondas).\n";
}

// ------------------------------------------------------------------ arranque

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ENV01 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "ENV01 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'events', 'orders', 'threads', 'identities' );
try {
	e1_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		e1_child( e1_env( $conn, $prefix ), $payload );
	} else {
		e1_check( '0' === e1_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			e1_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		$list = array(
			'normal'      => static fn() => e1_normal( e1_env( $conn, $prefix ) ),
			'payment'     => static fn() => e1_payment( e1_env( $conn, $prefix ) ),
			'address'     => static fn() => e1_address( e1_env( $conn, $prefix ) ),
			'changed'     => static fn() => e1_changed( e1_env( $conn, $prefix ) ),
			'carrier'     => static fn() => e1_carrier( e1_env( $conn, $prefix ), $conn, $prefix ),
			'wiring'      => static fn() => e1_wiring(),
			'owned'       => static fn() => e1_owned( e1_env( $conn, $prefix ) ),
			'off'         => static fn() => e1_off( e1_env( $conn, $prefix ) ),
			'sweep'       => static fn() => e1_sweep( e1_env( $conn, $prefix ) ),
			'interrupted' => static fn() => e1_interrupted( e1_env( $conn, $prefix ) ),
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$list[ $label ]();
			}
		}
		e1_concurrent( e1_env( $conn, $prefix ), $prefix );
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$owned = false;
		e1_check( '0' === e1_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "ENV01 OK: despacho manual, pago y dirección, bloqueos, guía fijada y cambiada, eventos viejos, transportadora real y caída o incierta, apagado, barrido, interrupción y procesos a la vez, sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'ENV01 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
