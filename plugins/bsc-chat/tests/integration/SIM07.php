<?php
/**
 * SIM07: ciclo de vida de una población sintética, con y sin automatizaciones, y comparación con grupo de control.
 *
 * Reproduce con semilla fija, cuadra el libro y la pasarela ficticios, comprueba que el grupo de control no recibe nada y queda
 * idéntico al mundo sin automatizaciones, que el árbitro respeta el tope y las bajas, que los intervalos contienen su estimación
 * y que el resultado no lleva datos personales ni toca red, Meta, IA, correo o analítica. Sin WordPress, sin red y sin base.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Simulation\LifecycleScenario;
use BSC\Chat\Infrastructure\Simulation\ScenarioData;

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$passed = 0;
function check_sim07( bool $condition, string $label ): void {
	global $passed;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$passed;
}

$started = microtime( true );
$seed    = 20270104;
$a       = LifecycleScenario::run( $seed, array(), true );
$other   = LifecycleScenario::run( $seed + 1 );
$again   = LifecycleScenario::run( $seed, array(), true );
$plain   = LifecycleScenario::run( $seed );

// 1. Reproducible: misma semilla, mismos bytes, mismo orden de eventos; otra semilla, otro mundo; correr otra antes no altera.
check_sim07( LifecycleScenario::encode( $a ) === LifecycleScenario::encode( $again ), 'misma semilla reproduce el resultado byte a byte' );
check_sim07( $a['trace'] === $again['trace'], 'misma semilla reproduce el orden de eventos' );
check_sim07( $a['event_digest'] === $plain['event_digest'] && $a['content_hash'] === $plain['content_hash'], 'la bitácora no cambia la huella' );
check_sim07( $a['content_hash'] !== $other['content_hash'] && $a['event_digest']['experiment'] !== $other['event_digest']['experiment'], 'otra semilla da otro mundo' );
check_sim07( hash( 'sha256', implode( "\n", $a['trace'] ) ) === $a['event_digest']['experiment'], 'huella de eventos coincide con la bitácora' );
check_sim07( ! array_key_exists( 'trace', $plain ), 'sin bitácora por defecto' );
check_sim07( true === $a['meta']['synthetic'] && 'SIM07' === $a['meta']['ticket'] && 180 === $a['meta']['days'] && 800 === $a['meta']['people'], 'meta del ensayo' );

// 2. Opciones fuera de rango se rechazan sin ejecutar nada.
foreach ( array( array( 'people' => 10 ), array( 'months' => 1 ), array( 'control_bp' => 100 ), array( 'control_bp' => 6000 ), array( 'start' => 'mañana' ), array( 'otra' => 1 ) ) as $bad ) {
	$rejected = false;
	try {
		LifecycleScenario::run( $seed, $bad );
	} catch ( InvalidArgumentException $e ) {
		$rejected = 'invalid_lifecycle' === $e->getMessage();
	}
	check_sim07( $rejected, 'rechaza ' . json_encode( $bad ) );
}
$rejected = false;
try {
	LifecycleScenario::run( -1 );
} catch ( InvalidArgumentException $e ) {
	$rejected = true;
}
check_sim07( $rejected, 'rechaza semilla negativa' );

// 3. Cuadre: cobros − reembolsos = pasarela ficticia = suma por persona = suma por grupo = suma mensual.
foreach ( array( 'experiment', 'counterfactual' ) as $world ) {
	$rec = $a['reconciliation'][ $world ];
	check_sim07( $rec['expected_net'] === $rec['gateway_net'] && $rec['gateway_net'] === $rec['people_net'], "$world: neto esperado = pasarela = personas" );
	check_sim07( $rec['ledger_orders'] === $rec['orders'] && $rec['orders'] > $a['meta']['people'], "$world: libro de pedidos completo" );
	$fx = $a['effects'][ $world ];
	check_sim07( 0 === $fx['network'] && 0 === $fx['meta'] && 0 === $fx['ai'] && 0 === $fx['mail'] && 0 === $fx['analytics'], "$world: cero red, Meta, IA, correo y analítica" );
	check_sim07( $fx['woo'] === $rec['orders'] && $fx['payments'] === $rec['orders'] + $rec['refunds'], "$world: solo libro y pasarela ficticios" );
}
$rec = $a['reconciliation']['experiment'];
check_sim07( $a['arms']['treatment']['net_cop'] + $a['arms']['control']['net_cop'] === $rec['expected_net'], 'neto por grupos cuadra' );
check_sim07( $a['arms']['treatment']['orders'] + $a['arms']['control']['orders'] === $rec['orders'], 'pedidos por grupos cuadran' );
check_sim07( $rec['refunds'] === $a['events']['experiment']['reembolso'] && $rec['refunds'] > 0, 'reembolsos en bitácora' );
foreach ( array( 'treatment', 'control' ) as $arm ) {
	$orders = 0;
	$net    = 0;
	$sent   = 0;
	foreach ( $a['monthly'] as $row ) {
		$orders += $row[ $arm ]['orders'];
		$net    += $row[ $arm ]['net_cop'];
		$sent   += $row[ $arm ]['contacts'];
	}
	check_sim07( $orders === $a['arms'][ $arm ]['orders'] && $net === $a['arms'][ $arm ]['net_cop'] && $sent === $a['arms'][ $arm ]['contacts'], "meses cuadran con el grupo $arm" );
}
check_sim07( 6 === count( $a['monthly'] ), 'seis meses de reloj virtual' );

// 4. Grupo de control: tamaño acorde al reparto, nada recibido e idéntico al mundo sin automatizaciones.
$people = $a['meta']['people'];
$share  = $a['arms']['control']['people'] / $people;
check_sim07( $a['arms']['control']['people'] + $a['arms']['treatment']['people'] === $people, 'cada persona en un grupo' );
check_sim07( abs( $share - 0.2 ) < 0.04, 'control cerca del 20 %: ' . round( $share, 3 ) );
check_sim07( 0 === $a['arms']['control']['contacts'] && 0 === $a['arms']['control']['opted_out'] && $a['arms']['control']['held'] > 0, 'control retenido sin mensajes ni bajas' );
check_sim07( $a['counterfactual']['control'] === $a['arms']['control'], 'control idéntico sin automatizaciones' );
foreach ( $a['truth_control'] as $metric => $value ) {
	check_sim07( 0.0 === (float) $value, "efecto verdadero nulo en control: $metric" );
}
check_sim07( 0 === $a['counterfactual']['treatment']['contacts'] + $a['counterfactual']['control']['contacts'], 'sin automatizaciones nadie recibe nada' );
check_sim07( $a['counterfactual']['treatment']['people'] === $a['arms']['treatment']['people'], 'mismas personas en el contrafactual' );

// 5. Árbitro: decisiones cuadran, tope de 1 en 7 días, nadie recibe tras su baja, motivos de exclusión conocidos.
$sends = 0;
$held  = 0;
$known = array( 'send:allowed', 'held:grupo_control', 'skip:outranked', 'skip:weekly_limit', 'skip:excluded:sin_permiso', 'skip:excluded:baja', 'skip:excluded:compra_reciente' );
foreach ( $a['decisions'] as $source => $rows ) {
	check_sim07( in_array( $source, array( 'cart', 'replenish', 'inactive', 'campaign' ), true ), "origen conocido $source" );
	foreach ( $rows as $key => $count ) {
		check_sim07( in_array( $key, $known, true ), "motivo conocido $key" );
		$sends += 'send:allowed' === $key ? $count : 0;
		$held  += 'held:grupo_control' === $key ? $count : 0;
	}
}
foreach ( array( 'cart', 'replenish', 'inactive', 'campaign' ) as $source ) {
	check_sim07( ( $a['decisions'][ $source ]['send:allowed'] ?? 0 ) > 0, "la automatización $source envía" );
}
check_sim07( $sends === $a['arms']['treatment']['contacts'] && $sends === $a['events']['experiment']['mensaje'], 'envíos = mensajes del grupo tratado' );
check_sim07( $held === $a['arms']['control']['held'], 'retenidos = control' );
check_sim07( $a['events']['experiment']['baja'] === $a['arms']['treatment']['opted_out'], 'bajas en bitácora' );
check_sim07( ( $a['decisions']['replenish']['skip:excluded:sin_permiso'] ?? 0 ) > 0 && ( $a['decisions']['replenish']['skip:excluded:baja'] ?? 0 ) > 0, 'exclusiones por permiso y por baja' );
$last  = array();
$quit  = array();
$kinds = array();
$prev  = -1;
foreach ( $a['trace'] as $line ) {
	$parts = explode( '|', $line );
	$day   = (int) $parts[0];
	check_sim07( $day >= $prev, 'bitácora en orden de reloj' );
	$prev                 = $day;
	$kinds[ $parts[2] ] = true;
	if ( 'mensaje' === $parts[2] ) {
		check_sim07( ! isset( $last[ $parts[1] ] ) || $day - $last[ $parts[1] ] >= 7, "tope semanal {$parts[1]} día $day" );
		check_sim07( ! isset( $quit[ $parts[1] ] ), "sin mensajes tras la baja {$parts[1]}" );
		$last[ $parts[1] ] = $day;
	}
	if ( 'baja' === $parts[2] ) {
		$quit[ $parts[1] ] = true;
	}
}
foreach ( array( 'pedido', 'entrega', 'mensaje', 'baja', 'reembolso', 'carrito_abandonado' ) as $kind ) {
	check_sim07( isset( $kinds[ $kind ] ), "evento de reloj $kind" );
}
check_sim07( 1 === preg_match( '/\|pedido\|carrito_recuperado\|/', implode( "\n", $a['trace'] ) ), 'hay carritos recuperados' );
check_sim07( 1 === preg_match( '/\|entrega\|guia SIM-GUIA-\d+-[0-9a-f]{8}$/m', implode( "\n", $a['trace'] ) ), 'entregas con guía ficticia' );

// 6. Primer mes: destinatarios, retenidos, motivo de cada exclusión, un pedido con guía y pago neto.
$one = $a['month_one'];
check_sim07( $one['eligible_people'] > 0 && $one['held_people'] > 0, 'primer mes con destinatarios y retenidos' );
foreach ( $one['excluded'] as $reason => $count ) {
	check_sim07( in_array( 'skip:' . $reason, $known, true ) && $count > 0, "motivo de exclusión del primer mes $reason" );
}
check_sim07( null !== $one['sample'] && 1 === preg_match( '/^SIM-GUIA-1-[0-9a-f]{8}$/D', $one['sample']['guide'] ) && 1 === preg_match( '/^p\d{4}$/D', $one['sample']['person'] ), 'pedido de muestra con guía' );
check_sim07( in_array( $one['sample']['net_cop'], array( 0, $one['sample']['total_cop'] ), true ) && $one['sample']['total_cop'] > 0, 'pago neto del pedido de muestra' );

// 7. Comparación: intervalo alrededor de la estimación, efecto verdadero cubierto con esta semilla y advertencias visibles.
foreach ( $a['comparison'] as $metric => $c ) {
	check_sim07( $c['low'] <= $c['difference'] && $c['difference'] <= $c['high'] && 0.95 === $c['confidence'], "intervalo de $metric" );
	check_sim07( null !== $c['truth'] && $c['covers'], "el intervalo de $metric cubre el efecto verdadero" );
	check_sim07( ! $c['small_arm'], "grupos suficientes en $metric" );
}
check_sim07( $a['comparison']['repurchase']['difference'] > 0 && $a['comparison']['contacts']['difference'] > 0 && $a['comparison']['opted_out']['difference'] > 0, 'automatizaciones: más recompra, más mensajes y más bajas' );
check_sim07( count( $a['warnings'] ) >= 4 && str_starts_with( $a['warnings'][0], 'Simulación' ), 'advertencias de simulación' );
$small = LifecycleScenario::run( $seed, array( 'people' => 60, 'months' => 2 ) );
check_sim07( in_array( true, array_column( $small['comparison'], 'small_arm' ), true ) && 5 === count( $small['warnings'] ), 'grupo chico se advierte' );

// 8. Sin datos personales ni direcciones: claves seudónimas y montos.
$json = LifecycleScenario::encode( $a ) . implode( "\n", $a['trace'] );
check_sim07( ! str_contains( $json, '@' ) && 1 !== preg_match( '#https?:|www\.#i', $json ), 'sin correos ni enlaces' );
check_sim07( 1 !== preg_match( '/\d{10,}/', $json ), 'sin números de teléfono' );
foreach ( array_merge( ScenarioData::FIRST, ScenarioData::LAST ) as $name ) {
	check_sim07( ! str_contains( $json, $name ), "sin nombre $name" );
}
$md = LifecycleScenario::markdown( $a );
check_sim07( str_starts_with( $md, '> **Simulación.**' ) && str_contains( $md, 'IC 95 %' ) && str_contains( $md, 'Efecto verdadero' ) && ! str_contains( $md, '@' ), 'informe legible con advertencia' );
check_sim07( ! function_exists( 'wp_mail' ) && ! function_exists( 'add_action' ) && ! class_exists( 'wpdb', false ), 'sin WordPress cargado' );
check_sim07( microtime( true ) - $started < 60, 'duración razonable' );

echo "PASS SIM07: $passed comprobaciones\n";
