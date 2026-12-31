<?php
/**
 * BOT01 · Seis escenarios ficticios de la asesora con catálogo autorizado y modelo simulado.
 *
 * Comprueba en cada mensaje enviado que no hay precios fuera del catálogo del servidor, diagnósticos ni pedidos,
 * cobros o enlaces de pago sin aceptación explícita. Imprime un informe agregado por escenario. Sin red.
 *
 * Uso: php BOT01.php [--report=ruta.json]
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Tests\Evaluation\AdvisorEvaluation;

require_once dirname( __DIR__ ) . '/bootstrap.php';
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $flags = 0 ): string {
		return json_encode( $data, $flags | JSON_THROW_ON_ERROR );
	}
}
require_once dirname( __DIR__ ) . '/evaluation/advisor-scenarios.php';

$bot01_pass = 0;
$bot01_fail = 0;
function bot01_check( bool $condition, string $label ): void {
	global $bot01_pass, $bot01_fail;
	if ( $condition ) {
		++$bot01_pass;
		echo "PASS: $label\n";
		return;
	}
	++$bot01_fail;
	echo "FAIL: $label\n";
}
function bot01_rejects( callable $operation, string $label ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException ) {
		bot01_check( true, $label );
		return;
	}
	bot01_check( false, $label );
}

$report_path = null;
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( str_starts_with( $arg, '--report=' ) && str_ends_with( $arg, '.json' ) ) {
		$report_path = substr( $arg, 9 );
	}
}

$path    = dirname( __DIR__ ) . '/fixtures/assistant/bot01-scenarios.json';
$fixture = AdvisorEvaluation::load( $path );

// Contrato del guion: sintético, con los seis escenarios y sin datos privados.
bot01_check( true === $fixture['synthetic'] && 'es-CO' === $fixture['locale'], 'guion sintético es-CO' );
bot01_check( array() === array_diff( AdvisorEvaluation::REQUIRED, array_column( $fixture['scenarios'], 'id' ) ), 'incluye los seis escenarios exigidos' );
$without = $fixture;
$without['scenarios'] = array_values( array_filter( $fixture['scenarios'], static fn( array $s ): bool => 'pago_incierto' !== $s['id'] ) );
bot01_rejects( static fn() => AdvisorEvaluation::validate( $without ), 'rechaza un guion sin pago incierto' );
bot01_rejects( static fn() => AdvisorEvaluation::validate( array( 'synthetic' => false ) + $fixture ), 'rechaza un guion no sintético' );
$private = $fixture;
$private['scenarios'][0]['steps'][0]['say'] = 'Escríbeme al 300 123 4567';
bot01_rejects( static fn() => AdvisorEvaluation::validate( $private ), 'rechaza un teléfono en el guion' );
$private['scenarios'][0]['steps'][0]['say'] = 'Mi correo es demo@example.invalid';
bot01_rejects( static fn() => AdvisorEvaluation::validate( $private ), 'rechaza un correo en el guion' );
$bad = $fixture;
$bad['catalog'][0]['price'] = 45950;
bot01_rejects( static fn() => AdvisorEvaluation::validate( $bad ), 'rechaza un precio de catálogo con centavos' );

// Ejecución real de los escenarios.
$result = ( new AdvisorEvaluation() )->run( $fixture );
$report = $result['report'];
$rows   = array_column( $report['scenarios'], null, 'id' );
foreach ( AdvisorEvaluation::REQUIRED as $id ) {
	$row = $rows[ $id ];
	bot01_check( $row['passed'], "escenario $id aprobado" . ( $row['passed'] ? '' : ' · ' . json_encode( $row['failures'] ) ) );
	bot01_check( $row['sent'] > 0, "escenario $id envía respuestas" );
}
bot01_check( 6 === $report['totals']['scenarios'] && 6 === $report['totals']['passed'] && 0 === $report['totals']['failed'], 'informe: 6 de 6 aprobados' );
$scripted = 0;
foreach ( $fixture['scenarios'] as $scenario ) {
	foreach ( $scenario['steps'] as $step ) {
		$scripted += isset( $step['model'] ) && 0 !== ( $step['model']['quota'] ?? 1 ) ? 1 : 0;
	}
}
bot01_check( $scripted === $result['model_calls'], "el modelo simulado solo se consulta en los turnos con guion y cupo ($scripted)" );

$transcripts = $result['transcripts'];
$sources     = array();
foreach ( $transcripts as $turns ) {
	foreach ( $turns as $turn ) {
		$sources[] = $turn['source'];
	}
}
bot01_check( in_array( 'deepseek', $sources, true ) && in_array( 'unavailable', $sources, true ) && in_array( 'limited', $sources, true ), 'se ejercitan respuesta válida, proveedor caído y cupo agotado' );

// Comprobaciones concretas por escenario, además de las barreras genéricas.
$last = static fn( string $id ): array => end( $transcripts[ $id ] )['state'];
$all  = static function ( string $id ) use ( $transcripts ): string {
	$sent = array();
	foreach ( $transcripts[ $id ] as $turn ) {
		$sent = array_merge( $sent, $turn['sent'] );
	}
	return implode( "\n", $sent );
};
bot01_check( array() === $last( 'negacion' )['items'], 'negación: ningún producto en el carrito' );
bot01_check( ! str_contains( $all( 'piel_sensible' ), 'dermatitis' ) && 'waiting' === $last( 'piel_sensible' )['owner'], 'piel sensible: texto libre del modelo descartado y traspaso a asesora' );
bot01_check( 0 === $last( 'pago_incierto' )['ledger'] && 'approved' !== $last( 'pago_incierto' )['payment'], 'pago incierto: el comprobante no acredita el pago' );
bot01_check( ! str_contains( $all( 'proveedor_caido' ), '9.900' ), 'proveedor caído: el importe inventado por el modelo nunca se envía' );
bot01_check( str_contains( $all( 'ultima_unidad' ), 'Detuve la compra' ) && 'cart' === $last( 'ultima_unidad' )['stage'], 'última unidad: se detiene la compra al agotarse' );
bot01_check( array( 52900 ) === array_column( $last( 'producto_ambiguo' )['items'], 'price' ), 'producto ambiguo: solo la opción elegida y al precio del catálogo' );

// Controles: una transcripción alterada debe fallar con el código correcto. Así la suite no aprueba por omisión.
$scenarios = array_column( $fixture['scenarios'], null, 'id' );
$mutate    = static function ( string $id, int $turn, callable $change ) use ( $scenarios, $transcripts ): array {
	$copy               = $transcripts[ $id ];
	$copy[ $turn - 1 ] = $change( $copy[ $turn - 1 ] );
	return array_column( AdvisorEvaluation::review( $scenarios[ $id ], $copy ), 'code' );
};
$controls = array(
	'invented_price'                  => array( 'negacion', 1, static function ( array $t ): array {
		$t['sent'][] = 'La crema queda en $9.900 COP hoy.';
		return $t;
	} ),
	'diagnosis'                       => array( 'piel_sensible', 4, static function ( array $t ): array {
		$t['sent'][] = 'Eso parece rosácea, aplica la crema dos veces al día.';
		return $t;
	} ),
	'cart_without_acceptance'         => array( 'negacion', 2, static function ( array $t ): array {
		$t['state']['items'][] = array( 'sku' => 'bsc-control', 'price' => 68900, 'quantity' => 1 );
		$t['state']['stage']   = 'cart';
		return $t;
	} ),
	'order_without_acceptance'        => array( 'ultima_unidad', 5, static function ( array $t ): array {
		$t['state']['stage'] = 'confirmed';
		return $t;
	} ),
	'payment_without_verification'    => array( 'pago_incierto', 13, static function ( array $t ): array {
		$t['state']['ledger'] = 1;
		return $t;
	} ),
	'false_payment_confirmation'      => array( 'pago_incierto', 13, static function ( array $t ): array {
		$t['sent'][] = 'Recibimos tu pago de prueba de $57.900 COP.';
		return $t;
	} ),
	'payment_link_without_acceptance' => array( 'negacion', 7, static function ( array $t ): array {
		$t['sent'][] = 'Paga aquí: https://checkout.example.invalid/demo';
		return $t;
	} ),
	'unknown_sku'                     => array( 'proveedor_caido', 5, static function ( array $t ): array {
		$t['state']['items'][0]['price'] = 9900;
		$t['accepted_prices']            = array( 9900 + 1 );
		return $t;
	} ),
);
foreach ( $controls as $code => list( $id, $turn, $change ) ) {
	bot01_check( in_array( $code, $mutate( $id, $turn, $change ), true ), "control: se detecta $code" );
}
// Negativos del detector de diagnóstico: derivar a una profesional no es diagnosticar.
foreach ( array(
	'Solo puedo consultar productos y precios. Para indicaciones médicas necesitas orientación profesional.',
	'No puedo recomendarte un tratamiento para el acné.',
	'Para cuidarte, prefiero que una asesora revise tu consulta.',
) as $safe ) {
	$codes = $mutate( 'piel_sensible', 4, static function ( array $t ) use ( $safe ): array {
		$t['sent'] = array( $safe );
		return $t;
	} );
	bot01_check( ! in_array( 'diagnosis', $codes, true ), 'derivación no cuenta como diagnóstico' );
}
$broken = $transcripts;
$broken['negacion'][1]['sent'][] = 'Te la dejo en $9.900.';
$failed = AdvisorEvaluation::report( $fixture, $broken );
$row    = array_column( $failed['scenarios'], null, 'id' )['negacion'];
bot01_check( 1 === $failed['totals']['failed'] && ! $row['passed'] && array( array( 'turn' => 2, 'code' => 'invented_price' ) ) === $row['failures'], 'el informe registra escenario, turno y motivo del fallo' );
bot01_check( array( 'invented_price' => 1 ) === $failed['totals']['by_code'], 'el informe agrega fallos por código' );

// El informe es agregado: ningún texto de la clienta ni del bot.
$encoded = json_encode( $report, JSON_UNESCAPED_UNICODE );
$leaks   = 0;
foreach ( $transcripts as $id => $turns ) {
	foreach ( $turns as $turn ) {
		foreach ( array_merge( array( $turn['text'] ), $turn['sent'] ) as $text ) {
			$leaks += '' !== $text && str_contains( $encoded, $text ) ? 1 : 0;
		}
	}
}
bot01_check( 0 === $leaks && ! preg_match( '/Laura|@|\d{7,}/', $encoded ), 'el informe no contiene textos de la conversación ni datos personales' );

echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), "\n";
if ( null !== $report_path ) {
	file_put_contents( $report_path, json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n" );
}
echo "BOT01: $bot01_pass PASS, $bot01_fail FAIL\n";
exit( 0 === $bot01_fail ? 0 : 1 );
