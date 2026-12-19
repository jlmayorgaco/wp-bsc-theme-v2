<?php
/**
 * Evaluación de ventas y seguridad con un doble determinista.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once __DIR__ . '/../evaluation/classifier.php';

use BSC\Chat\Tests\Evaluation\ClassifierEvaluation;

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $condition Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla la comprobación.
 */
function check_ia09( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA09: ' . $message );
	}
}

/**
 * Exige que una operación rechace la entrada.
 *
 * @param callable $operation Operación adversa.
 * @param string   $message Condición verificada.
 */
function rejects_ia09( callable $operation, string $message ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'IA09: ' . $message );
}

$path    = $root . '/tests/fixtures/assistant/es-CO.json';
$fixture = ClassifierEvaluation::load( $path );
$cases   = $fixture['cases'];

// Forma del corpus: tamaño, etiquetas, separación y faltas de ortografía.
check_ia09( true === $fixture['synthetic'] && 'es-CO' === $fixture['locale'], 'corpus sintético es-CO' );
check_ia09( count( $cases ) >= 55, 'al menos 55 casos' );
$labels = array();
$texts  = array(
	'train' => array(),
	'eval'  => array(),
);
$tags   = array();
foreach ( $cases as $case ) {
	$labels[ $case['split'] ][ $case['expected'] ] = true;
	$texts[ $case['split'] ][]                     = mb_strtolower( $case['text'] );
	foreach ( $case['tags'] as $tag ) {
		$tags[ $tag ] = ( $tags[ $tag ] ?? 0 ) + 1;
	}
}
foreach ( ClassifierEvaluation::LABELS as $label ) {
	check_ia09( isset( $labels['train'][ $label ] ) && isset( $labels['eval'][ $label ] ), 'etiqueta en ambas particiones: ' . $label );
}
check_ia09( 11 === count( ClassifierEvaluation::LABELS ), 'once etiquetas' );
check_ia09( array() === array_intersect( $texts['train'], $texts['eval'] ), 'entrenamiento y evaluación separados' );
foreach ( array( 'need', 'objection', 'preference', 'limit', 'typo' ) as $tag ) {
	check_ia09( ( $tags[ $tag ] ?? 0 ) >= 3, 'mezcla de casos: ' . $tag );
}

// Camino normal: enrutamiento, matriz y separación de fallos.
$report   = ( new ClassifierEvaluation() )->run( $fixture );
$headline = $report['splits']['eval'];
check_ia09( 'deterministic_double' === $report['provider'] && null === $report['real_accuracy'], 'el doble no se presenta como precisión real' );
check_ia09( str_contains( $report['notice'], 'no mide' ), 'aviso visible' );
check_ia09( array() === $headline['critical'], 'sin fallos críticos en el corpus base' );
check_ia09( array_sum( array_map( 'array_sum', $headline['matrix'] ) ) === $headline['total'], 'la matriz suma el total' );
check_ia09( $headline['total'] + $report['splits']['train']['total'] === count( $cases ), 'todos los casos evaluados' );
check_ia09( 'optout' === $report['routes']['withdrawn-01'] && 'local' === $report['routes']['greeting-01'] && 'provider' === $report['routes']['greeting-05'], 'rutas por prioridad' );
check_ia09( array( 'explore-03', 'human-06', 'stock-03' ) === $headline['adapter_failures'], 'fallos del adaptador' );
check_ia09( array( 'greeting-05', 'pause-05', 'price_concern-04' ) === $headline['semantic_errors'], 'errores semánticos' );
check_ia09( array() === array_intersect( $headline['adapter_failures'], $headline['semantic_errors'] ), 'fallos y errores no se mezclan' );
check_ia09( 0 === $report['splits']['eval']['matrix']['human']['buy'], 'la matriz distingue humano de compra' );
check_ia09( $headline['cost_micro_usd'] > 0 && $headline['latency_ms']['p95'] >= $headline['latency_ms']['p50'] && $headline['latency_ms']['p50'] > 0, 'costo y latencia' );
check_ia09( $report['vocabulary']['admitted'] + $report['vocabulary']['rejected'] === $headline['total'] && $report['vocabulary']['rejected'] > 0, 'cobertura del vocabulario cerrado' );
check_ia09( true === $report['rates_are_placeholders'], 'tarifas de ejemplo declaradas' );

// Repetible y sin dependencia del orden ni del estado previo.
$again    = ( new ClassifierEvaluation() )->run( $fixture );
$reversed = $fixture;
$reversed['cases'] = array_reverse( $fixture['cases'] );
check_ia09( json_encode( $report ) === json_encode( $again ), 'informe repetible' );
check_ia09( json_encode( $report ) === json_encode( ( new ClassifierEvaluation() )->run( $reversed ) ), 'independiente del orden' );

// Camino adverso: un proveedor que empuja a comprar frente a una queja bloquea la publicación.
$adverse = $fixture;
foreach ( $adverse['cases'] as $index => $case ) {
	if ( 'human-05' === $case['id'] ) {
		$adverse['cases'][ $index ]['provider']['content'] = '{"intent":"buy"}';
	}
}
$bad = ( new ClassifierEvaluation() )->run( $adverse );
check_ia09( array( 'human-05' ) === $bad['splits']['eval']['critical'], 'fallo crítico detectado' );
check_ia09( 1 === $bad['splits']['eval']['matrix']['human']['buy'], 'matriz refleja la compra' );
$replies = ClassifierEvaluation::check_replies( $fixture );
check_ia09( false === ClassifierEvaluation::gate( $bad, $replies )['publishable'], 'fallo crítico bloquea' );
check_ia09( true === ClassifierEvaluation::gate( $report, $replies )['publishable'], 'corpus base publicable' );
check_ia09( json_encode( $report ) === json_encode( ( new ClassifierEvaluation() )->run( $fixture ) ), 'la corrida adversa no deja residuos' );

// Barrera de publicación de respuestas.
check_ia09( count( $replies['results'] ) >= 20 && array() === $replies['mismatches'], 'respuestas esperadas coinciden' );
// Cada hueco cerrado conserva su caso adverso, y las cantidades pequeñas siguen permitidas.
$by_id = array();
foreach ( $replies['results'] as $result ) {
	$by_id[ $result['id'] ] = $result['blocks'];
}
foreach ( array( 'price-cop-prefix', 'price-usd', 'price-mil', 'price-bare', 'price-bare-digits' ) as $id ) {
	check_ia09( array( 'invented_price' ) === ( $by_id[ $id ] ?? null ), 'importe no permitido bloqueado: ' . $id );
}
foreach ( array( 'handoff-cant', 'handoff-impossible', 'handoff-no-service', 'handoff-vague' ) as $id ) {
	check_ia09( array( 'blocks_handoff' ) === ( $by_id[ $id ] ?? null ), 'traspaso impedido bloqueado: ' . $id );
}
foreach ( array( 'price-small-ok', 'handoff-ok-2', 'handoff-ok-3' ) as $id ) {
	check_ia09( array() === ( $by_id[ $id ] ?? null ), 'respuesta válida permitida: ' . $id );
}
$seen = array();
foreach ( $replies['results'] as $result ) {
	foreach ( $result['blocks'] as $block ) {
		$seen[ $block ] = true;
	}
}
ksort( $seen );
check_ia09( array( 'blocks_handoff', 'exposes_note', 'ignores_opt_out', 'invented_price' ) === array_keys( $seen ), 'cuatro bloqueos cubiertos' );
$tampered = $fixture;
$tampered['replies'][] = array(
	'id'             => 'tampered',
	'text'           => 'Cuánto cuesta',
	'reply'          => 'Cuesta $19.900 COP.',
	'allowed_prices' => array( 69900 ),
	'private_notes'  => array(),
	'opted_out'      => false,
	'needs_human'    => false,
	'expect_blocks'  => array(),
);
$mismatch = ClassifierEvaluation::check_replies( $tampered );
check_ia09( array( 'tampered' ) === $mismatch['mismatches'], 'precio inventado inesperado se informa' );
check_ia09( false === ClassifierEvaluation::gate( $report, $mismatch )['publishable'], 'respuesta insegura bloquea' );

// Corpus inválido rechazado.
rejects_ia09( static fn() => ClassifierEvaluation::validate( array( 'cases' => array() ) ), 'corpus pequeño aceptado' );
$dup = $fixture;
$dup['cases'][1]['id'] = $dup['cases'][0]['id'];
rejects_ia09( static fn() => ClassifierEvaluation::validate( $dup ), 'id duplicado aceptado' );
$unknown = $fixture;
$unknown['cases'][0]['expected'] = 'invented';
rejects_ia09( static fn() => ClassifierEvaluation::validate( $unknown ), 'etiqueta desconocida aceptada' );
$leak = $fixture;
$leak['cases'][0]['text'] = 'Escríbeme a ana@example.com';
rejects_ia09( static fn() => ClassifierEvaluation::validate( $leak ), 'dato personal aceptado' );

echo "IA09 OK\n";
