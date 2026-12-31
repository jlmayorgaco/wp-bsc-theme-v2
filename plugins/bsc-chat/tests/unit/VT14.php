<?php
/**
 * VT14: cambio de destino con revisión y casos de posventa sin duplicar, sin WordPress, red ni modelo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\AfterSales\DeliveryCase;
use BSC\Chat\Application\AfterSales\OpenIssue;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, 'BSC\\Chat\\Tests\\Fakes\\' ) ) {
			$file = __DIR__ . '/../Fakes/' . substr( $class, strlen( 'BSC\\Chat\\Tests\\Fakes\\' ) ) . '.php';
		} elseif ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		} else {
			return;
		}
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

$vt14_pass = 0;
$vt14_fail = 0;

/**
 * Registra una comprobación.
 *
 * @param bool   $ok Resultado.
 * @param string $label Qué se comprueba.
 */
function vt14_check( bool $ok, string $label ): void {
	global $vt14_pass, $vt14_fail;
	if ( $ok ) {
		++$vt14_pass;
		echo 'PASS ', $label, "\n";
		return;
	}
	++$vt14_fail;
	echo 'FAIL ', $label, "\n";
}

/**
 * Tienda simulada: pedidos, flete, casos y traza en memoria. Las direcciones son sintéticas.
 */
final class VT14World {
	/** @var array<int,array<string,mixed>> */
	public array $orders = array();
	/** @var array<string,string> Caso por pedido y motivo, con el hilo que lo abrió. */
	public array $cases = array();
	/** @var list<array<string,mixed>> */
	public array $audit = array();
	public int $writes   = 0;
	public int $reads    = 0;
	public bool $enabled = true;
	/** @var Closure|null Se ejecuta dentro de `write`, antes de comprobar la huella (otra operaria que despacha en ese instante). */
	public ?Closure $before_write = null;
	/** @var array<string,int> Clienta verificada por hilo. */
	public array $verified = array();
	/** @var array<string,int> Hilo dueño de cada pedido (para `OpenIssue`). */
	public array $owner = array();
	public bool $quote_fails = false;

	/**
	 * Huella con clave de prueba.
	 *
	 * @param string $address Dirección.
	 */
	public static function fp( string $address ): string {
		return hash_hmac( 'sha256', mb_strtolower( trim( $address ) ), 'vt14-test-key' );
	}

	/**
	 * Flete del servidor: Bogotá 9.000, otra ciudad 16.000.
	 *
	 * @param string $address Dirección.
	 */
	public static function rate( string $address ): int {
		return str_contains( mb_strtolower( $address ), 'bogotá' ) ? 9000 : 16000;
	}

	/**
	 * Lectura del servidor.
	 *
	 * @param int $id Pedido.
	 * @return array<string,mixed>|null
	 */
	public function facts( int $id ): ?array {
		++$this->reads;
		if ( ! isset( $this->orders[ $id ] ) ) {
			return null;
		}
		$o = $this->orders[ $id ];
		return array(
			'customer_id' => $o['customer'],
			'status'      => $o['status'],
			'kind'        => $o['kind'],
			'guide'       => $o['guide'],
			'disputed'    => $o['disputed'],
			'shipping'    => $o['shipping'],
			'total'       => $o['items'] + $o['shipping'],
			'destination' => self::fp( $o['address'] ),
		);
	}

	/** Operaciones como las conecta el montaje. */
	public function case( Clock $clock ): DeliveryCase {
		return new DeliveryCase(
			$clock,
			array(
				'facts'       => fn( int $id ): ?array => $this->facts( $id ),
				'quote'       => function ( int $id, string $address ): ?array {
					if ( $this->quote_fails || ! isset( $this->orders[ $id ] ) ) {
						return null;
					}
					$ship = self::rate( $address );
					return array(
						'shipping' => $ship,
						'total'    => $this->orders[ $id ]['items'] + $ship,
					);
				},
				'write'       => function ( int $id, string $address, string $snapshot, array $quote ): bool {
					if ( null !== $this->before_write ) {
						( $this->before_write )();
						$this->before_write = null;
					}
					$fresh = $this->facts( $id );
					if ( null === $fresh || ! hash_equals( DeliveryCase::snapshot( $fresh ), $snapshot ) ) {
						return false;
					}
					$this->orders[ $id ]['address']  = $address;
					$this->orders[ $id ]['shipping'] = $quote['shipping'];
					++$this->writes;
					return true;
				},
				'incident'    => function ( int $id, string $reason, string $thread ): string {
					if ( ! in_array( $reason, OpenIssue::reasons(), true ) ) {
						return OpenIssue::INVALID;
					}
					if ( ( $this->owner[ $id ] ?? '' ) !== $thread ) {
						return OpenIssue::UNOWNED;
					}
					$key = $id . '|' . $reason;
					if ( isset( $this->cases[ $key ] ) ) {
						return OpenIssue::DUPLICATE;
					}
					$this->cases[ $key ] = $thread;
					return OpenIssue::OPENED;
				},
				'audit'       => function ( array $entry ): void {
					$this->audit[] = $entry;
				},
				'fingerprint' => static fn( string $address ): string => self::fp( $address ),
			),
			fn(): bool => $this->enabled,
			fn( string $thread ): ?int => $this->verified[ $thread ] ?? null,
			static fn( int $actor ): bool => in_array( $actor, array( 7, 8 ), true )
		);
	}
}


$old_address = 'Carrera 10 # 20-30 Barrio Prueba, Bogotá';
$same_city   = 'Calle 99 # 11-22 Barrio Ficticio, Bogotá';
$other_city  = 'Avenida 5 # 1-2 Barrio Simulado, Medellín';

/**
 * Mundo con tres pedidos sintéticos de la clienta 41 (hilo A) y uno de la clienta 42 (hilo B).
 */
function vt14_world(): VT14World {
	global $old_address;
	$w        = new VT14World();
	$base     = array(
		'customer' => 41,
		'status'   => 'processing',
		'kind'     => 'ship',
		'guide'    => false,
		'disputed' => false,
		'items'    => 120000,
		'shipping' => 9000,
		'address'  => $old_address,
	);
	$w->orders = array(
		101 => $base,
		102 => array_merge( $base, array( 'guide' => true ) ),
		103 => array_merge( $base, array( 'disputed' => true ) ),
		104 => array_merge( $base, array( 'kind' => 'pickup' ) ),
		105 => array_merge( $base, array( 'status' => 'cancelled' ) ),
		106 => array_merge( $base, array( 'status' => 'completed' ) ),
		201 => array_merge( $base, array( 'customer' => 42 ) ),
	);
	foreach ( array_keys( $w->orders ) as $id ) {
		$w->owner[ $id ] = $id < 200 ? 'thread-a' : 'thread-b';
	}
	$w->verified = array(
		'thread-a' => 41,
		'thread-b' => 42,
	);
	return $w;
}

// Secciones aprobadas que puede devolver el chat: existen y no prometen reembolso, cambio ni plazo.
$copy     = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' );
$parts    = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $copy, -1, PREG_SPLIT_DELIM_CAPTURE );
$sections = array();
for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
	$sections[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
}
foreach ( array( 'login', 'not_found', 'unavailable', 'pickup', 'address_closed', 'address_dispatched', 'link_paying_stale' ) as $name ) {
	vt14_check( isset( $sections[ $name ] ) && '' !== $sections[ $name ], "la sección {$name} existe en order-status.md" );
	vt14_check( 1 !== preg_match( '/reembols|te devolvemos|devoluci[oó]n de tu dinero|te cambiamos|garantizamos|hoy mismo|mañana/iu', $sections[ $name ] ?? '' ), "la sección {$name} no promete reembolso, cambio ni plazo" );
}

$clock = new FixedClock( new DateTimeImmutable( '2026-12-31T15:00:00Z' ) );

// Apagado por defecto: no lee ni escribe.
$w          = vt14_world();
$w->enabled = false;
$case       = $w->case( $clock );
$r          = $case->from_chat( 'thread-a', 101, DeliveryCase::TOPIC_ADDRESS );
$a          = $case->apply( 7, 'thread-a', 101, $other_city, 'x' );
vt14_check( DeliveryCase::OFF === $r['status'] && DeliveryCase::OFF === $a['status'], 'apagado: from_chat y apply no hacen nada' );
vt14_check( 0 === $w->reads && 0 === $w->writes && array() === $w->cases && array() === $w->audit, 'apagado: cero lecturas, escrituras, casos y trazas' );

// Identidad y titularidad.
$w    = vt14_world();
$case = $w->case( $clock );
$r    = $case->from_chat( 'thread-x', 101, DeliveryCase::TOPIC_ADDRESS );
vt14_check( DeliveryCase::REFUSED === $r['status'] && 'unverified' === $r['reason'] && 'login' === $r['section'], 'sin verificar: pide verificación' );
vt14_check( 0 === $w->reads, 'sin verificar: ni siquiera lee el pedido' );
$foreign = $case->from_chat( 'thread-a', 201, DeliveryCase::TOPIC_ADDRESS );
$missing = $case->from_chat( 'thread-a', 999, DeliveryCase::TOPIC_ADDRESS );
vt14_check( $foreign === $missing && 'not_found' === $foreign['reason'], 'pedido ajeno e inexistente: la misma respuesta' );
vt14_check( 'not_found' === $case->from_chat( 'thread-a', '101', DeliveryCase::TOPIC_ADDRESS )['reason'], 'un número de pedido que no es entero no se acepta' );
vt14_check( array() === $w->cases, 'nada de lo anterior abrió casos' );

// Titular, pedido único sin guía: sigue a ChangeAddress.
$r = $case->from_chat( 'thread-a', 101, DeliveryCase::TOPIC_ADDRESS );
vt14_check( DeliveryCase::CHANGE === $r['status'] && '' === $r['section'] && array() === $w->cases, 'titular sin guía: pasa a la solicitud de cambio, sin caso' );

// Con guía o despachado: caso con motivo, un solo caso aunque se repita.
$r1 = $case->from_chat( 'thread-a', 102, DeliveryCase::TOPIC_ADDRESS );
$r2 = $case->from_chat( 'thread-a', 102, DeliveryCase::TOPIC_ADDRESS );
vt14_check( DeliveryCase::ESCALATED === $r1['status'] && OpenIssue::ADDRESS_GUIDE === $r1['case'] && 'address_dispatched' === $r1['section'], 'con guía: caso de cambio de destino con guía' );
vt14_check( '2026-12-31T19:00:00Z' === $r1['due_at'], 'con guía: plazo interno de 4 horas' );
vt14_check( DeliveryCase::ESCALATED === $r2['status'] && 'duplicate' === $r2['reason'] && 1 === count( $w->cases ), 'mensaje repetido: no duplica el caso' );
$r = $case->from_chat( 'thread-a', 106, DeliveryCase::TOPIC_ADDRESS );
vt14_check( OpenIssue::ADDRESS_GUIDE === $r['case'], 'despachado sin guía registrada: también va a caso' );

// Pago en disputa.
$r = $case->from_chat( 'thread-a', 103, DeliveryCase::TOPIC_ADDRESS );
vt14_check( DeliveryCase::ESCALATED === $r['status'] && OpenIssue::DISPUTE === $r['case'] && 'link_paying_stale' === $r['section'], 'pago en disputa: caso con motivo propio' );

// Recogida y cancelado: no admite el cambio ni abre caso.
$before = count( $w->cases );
vt14_check( 'pickup' === $case->from_chat( 'thread-a', 104, DeliveryCase::TOPIC_ADDRESS )['reason'], 'recogida: no admite cambio de destino' );
vt14_check( 'closed' === $case->from_chat( 'thread-a', 105, DeliveryCase::TOPIC_ADDRESS )['reason'], 'cancelado: no admite cambio de destino' );
vt14_check( $before === count( $w->cases ), 'recogida y cancelado no abren casos' );

// Cancelación, daño, garantía y devolución: siempre a caso, sin prometer reembolso.
$expect = array(
	DeliveryCase::TOPIC_CANCEL   => array( OpenIssue::CANCELLATION, '2026-12-31T23:00:00Z' ),
	DeliveryCase::TOPIC_DAMAGED  => array( OpenIssue::DAMAGED, '2027-01-01T15:00:00Z' ),
	DeliveryCase::TOPIC_WARRANTY => array( OpenIssue::WARRANTY, '2027-01-02T15:00:00Z' ),
	DeliveryCase::TOPIC_RETURN   => array( OpenIssue::RETURN_ITEM, '2027-01-02T15:00:00Z' ),
);
foreach ( $expect as $topic => [ $reason, $due ] ) {
	$r = $case->from_chat( 'thread-a', 101, $topic );
	vt14_check( DeliveryCase::ESCALATED === $r['status'] && $reason === $r['case'] && 'unavailable' === $r['section'] && $due === $r['due_at'], "{$topic}: caso {$reason} con plazo {$due}" );
	$again = $case->from_chat( 'thread-a', 101, $topic );
	vt14_check( 'duplicate' === $again['reason'] && '' === $again['due_at'], "{$topic}: repetido no abre otro caso" );
}
vt14_check( 7 === count( $w->cases ), 'siete casos distintos en total (uno por pedido y motivo): ' . count( $w->cases ) );
vt14_check( DeliveryCase::REFUSED === $case->from_chat( 'thread-a', 101, 'refund_now' )['status'], 'tema desconocido: rechazado sin caso' );
vt14_check( 'not_found' === $case->from_chat( 'thread-b', 101, DeliveryCase::TOPIC_CANCEL )['reason'], 'otra clienta no puede abrir casos sobre un pedido ajeno' );

// Revisión y aplicación con el mismo flete: no pide confirmación.
$w    = vt14_world();
$case = $w->case( $clock );
vt14_check( 'forbidden' === $case->review( 99, 101, $same_city )['reason'], 'sin permiso del equipo: no revisa' );
vt14_check( 'forbidden' === $case->apply( 99, 'thread-a', 101, $same_city, 'x' )['reason'] && 0 === $w->writes, 'sin permiso del equipo: no escribe' );
$rev = $case->review( 7, 101, $same_city );
vt14_check( DeliveryCase::READY === $rev['status'] && 129000 === $rev['before']['total'] && 129000 === $rev['after']['total'], 'mismo flete: listo sin confirmación' );
$app = $case->apply( 7, 'thread-a', 101, $same_city, $rev['snapshot'] );
vt14_check( DeliveryCase::APPLIED === $app['status'] && 1 === $w->writes && $same_city === $w->orders[101]['address'], 'mismo flete: aplicado una vez' );
vt14_check( 1 === count( $w->audit ) && 'destination.changed' === $w->audit[0]['event'] && 7 === $w->audit[0]['actor_id'] && '2026-12-31T15:00:00Z' === $w->audit[0]['at'], 'traza: quién y cuándo' );
vt14_check( VT14World::fp( $old_address ) === $w->audit[0]['before'] && VT14World::fp( $same_city ) === $w->audit[0]['after'], 'traza: huellas antes y después' );
$again = $case->apply( 7, 'thread-a', 101, $same_city, $rev['snapshot'] );
vt14_check( DeliveryCase::UNCHANGED === $again['status'] && 1 === $w->writes && 1 === count( $w->audit ), 'reintento del mismo cambio: sin segunda escritura ni traza' );

// Flete distinto: confirmación con el importe del servidor.
$w    = vt14_world();
$case = $w->case( $clock );
$rev  = $case->review( 7, 101, $other_city );
vt14_check( DeliveryCase::CONFIRM === $rev['status'] && 9000 === $rev['before']['shipping'] && 16000 === $rev['after']['shipping'] && 136000 === $rev['after']['total'], 'flete distinto: pide confirmación con flete y total del servidor' );
$no = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'] );
vt14_check( DeliveryCase::CONFIRM === $no['status'] && 0 === $w->writes, 'sin confirmación de la clienta: no escribe' );
$cheap = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'], 129000 );
vt14_check( DeliveryCase::CONFIRM === $cheap['status'] && 'total_mismatch' === $cheap['reason'] && 0 === $w->writes, 'total confirmado distinto al del servidor: no escribe' );
$ok = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'], 136000 );
vt14_check( DeliveryCase::APPLIED === $ok['status'] && 16000 === $w->orders[101]['shipping'] && 1 === $w->writes, 'con el total del servidor confirmado: aplica destino y flete' );
vt14_check( 'confirmed_total' === $w->audit[0]['note'] && 9000 === $w->audit[0]['shipping_before'] && 16000 === $w->audit[0]['shipping_after'] && 129000 === $w->audit[0]['total_before'] && 136000 === $w->audit[0]['total_after'], 'traza: flete y total antes y después, con la confirmación' );

// Dos operarias: B aplica primero, A llega tarde con su revisión vieja.
$w     = vt14_world();
$case  = $w->case( $clock );
$rev_a = $case->review( 7, 101, $other_city );
$rev_b = $case->review( 8, 101, $same_city );
$b     = $case->apply( 8, 'thread-a', 101, $same_city, $rev_b['snapshot'] );
$a     = $case->apply( 7, 'thread-a', 101, $other_city, $rev_a['snapshot'], 136000 );
vt14_check( DeliveryCase::APPLIED === $b['status'] && DeliveryCase::STALE === $a['status'] && 'changed' === $a['reason'], 'orden B-A: la segunda escritura se rechaza' );
vt14_check( $same_city === $w->orders[101]['address'] && 9000 === $w->orders[101]['shipping'] && 1 === $w->writes && array() === $w->cases, 'orden B-A: domicilio de B, cobro sin cambio, una escritura, cero casos' );

// Dos operarias en orden inverso: B despacha (guía) mientras A revisa; A aplica después.
$w    = vt14_world();
$case = $w->case( $clock );
$rev  = $case->review( 7, 101, $other_city );
$w->orders[101]['guide'] = true;
$late = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'], 136000 );
vt14_check( DeliveryCase::STALE === $late['status'] && 'guide' === $late['reason'] && true === $late['state']['guide'], 'guía llegó durante la revisión: escritura tardía rechazada y estado actual visible' );
vt14_check( $old_address === $w->orders[101]['address'] && 9000 === $w->orders[101]['shipping'] && 0 === $w->writes, 'guía primero: domicilio y cobro intactos' );
vt14_check( 1 === count( $w->cases ) && isset( $w->cases[ '101|' . OpenIssue::ADDRESS_GUIDE ] ) && OpenIssue::ADDRESS_GUIDE === $late['case'], 'guía primero: un caso de cambio con guía' );
$retry = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'], 136000 );
$chat  = $case->from_chat( 'thread-a', 101, DeliveryCase::TOPIC_ADDRESS );
vt14_check( DeliveryCase::STALE === $retry['status'] && 'duplicate' === $chat['reason'] && 1 === count( $w->cases ), 'reintento de la asesora y mensaje de la clienta: el caso no se duplica' );
vt14_check( 2 === count( $w->audit ) && 'destination.stale' === $w->audit[0]['event'] && 'guide' === $w->audit[0]['note'], 'cada rechazo tardío queda en la traza' );

// La guía llega entre la relectura y la escritura: la escritura condicional la rechaza.
$w               = vt14_world();
$case            = $w->case( $clock );
$rev             = $case->review( 7, 101, $same_city );
$w->before_write = function () use ( $w ): void {
	$w->orders[101]['guide'] = true;
};
$race            = $case->apply( 7, 'thread-a', 101, $same_city, $rev['snapshot'] );
vt14_check( DeliveryCase::STALE === $race['status'] && 'guide' === $race['reason'] && 0 === $w->writes && $old_address === $w->orders[101]['address'], 'guía en el último instante: la escritura condicional no aplica' );
vt14_check( 1 === count( $w->cases ), 'guía en el último instante: un caso' );

// El pago entra en disputa durante la revisión.
$w    = vt14_world();
$case = $w->case( $clock );
$rev  = $case->review( 7, 101, $same_city );
$w->orders[101]['disputed'] = true;
$d = $case->apply( 7, 'thread-a', 101, $same_city, $rev['snapshot'] );
vt14_check( DeliveryCase::STALE === $d['status'] && OpenIssue::DISPUTE === $d['case'] && 0 === $w->writes, 'disputa durante la revisión: no escribe y abre caso de disputa' );

// Revisión bloqueada, flete sin calcular y lecturas inválidas.
$w    = vt14_world();
$case = $w->case( $clock );
vt14_check( DeliveryCase::BLOCKED === $case->review( 7, 102, $same_city )['status'], 'revisión de un pedido con guía: bloqueada' );
vt14_check( DeliveryCase::UNCHANGED === $case->review( 7, 101, $old_address )['status'], 'la misma dirección del pedido: sin cambio' );
$w->quote_fails = true;
vt14_check( 'no_quote' === $case->review( 7, 101, $other_city )['reason'], 'sin tarifa del servidor: no se ofrece el cambio' );
$w->quote_fails = false;
$w->orders[101]['shipping'] = -1;
vt14_check( 'not_found' === $case->review( 7, 101, $other_city )['reason'], 'lectura inválida del pedido: no se usa' );

// Privacidad: ningún resultado ni traza lleva la dirección.
$w     = vt14_world();
$case  = $w->case( $clock );
$dump  = array();
$rev   = $case->review( 7, 101, $other_city );
$dump[] = $rev;
$dump[] = $case->apply( 7, 'thread-a', 101, $other_city, $rev['snapshot'], 136000 );
$dump[] = $case->from_chat( 'thread-a', 101, DeliveryCase::TOPIC_ADDRESS );
$dump[] = $w->audit;
$json  = (string) json_encode( $dump, JSON_UNESCAPED_UNICODE );
vt14_check( ! str_contains( $json, 'Medellín' ) && ! str_contains( $json, 'Avenida 5' ) && ! str_contains( $json, 'Carrera 10' ), 'resultados y traza sin direcciones' );

// Plazos de OpenIssue.
$t0 = new DateTimeImmutable( '2026-12-31T15:00:00Z' );
vt14_check( '2027-01-01T15:00:00Z' === OpenIssue::deadline( OpenIssue::NOT_ARRIVED, $t0 )->format( 'Y-m-d\TH:i:s\Z' ), 'motivo sin plazo propio: 24 horas' );
vt14_check( array() === array_diff( array( OpenIssue::CANCELLATION, OpenIssue::WARRANTY, OpenIssue::RETURN_ITEM, OpenIssue::DISPUTE, OpenIssue::ADDRESS_GUIDE ), OpenIssue::reasons() ), 'OpenIssue admite los motivos de VT14' );
foreach ( OpenIssue::reasons() as $reason ) {
	vt14_check( 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $reason ), "motivo {$reason} válido para el libro de casos" );
}

echo "VT14: {$vt14_pass} PASS, {$vt14_fail} FAIL\n";
exit( 0 === $vt14_fail ? 0 : 1 );
