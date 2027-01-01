<?php
/**
 * SIM07: simula el ciclo de vida de una población sintética con y sin automatizaciones y compara métricas.
 * Sin WordPress, base de datos, red ni proveedores. Solo agregados y claves seudónimas.
 *
 *   php tools/bsc-lifecycle-simulation.php                       Informe Markdown con la semilla 20270104.
 *   php tools/bsc-lifecycle-simulation.php --seed 7 --people 1200 --months 9 --control-bp 2500
 *   php tools/bsc-lifecycle-simulation.php --json                Resultado completo en JSON canónico.
 *
 * Código de salida 0 si cuadra (cobros − reembolsos = pasarela ficticia y cero efectos externos), 1 si no, 2 con opciones inválidas.
 */

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 2 );
}

$bsc_chat = dirname( __DIR__ ) . '/plugins/bsc-chat';
spl_autoload_register(
	static function ( string $class ) use ( $bsc_chat ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $bsc_chat . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$seed    = 20270104;
$options = array();
$json    = false;
$flags   = array(
	'--people'     => 'people',
	'--months'     => 'months',
	'--control-bp' => 'control_bp',
);
$args    = array_slice( $argv, 1 );
for ( $i = 0; $i < count( $args ); $i++ ) {
	$arg = $args[ $i ];
	if ( '--json' === $arg ) {
		$json = true;
	} elseif ( '--seed' === $arg && isset( $args[ $i + 1 ] ) && ctype_digit( $args[ $i + 1 ] ) ) {
		$seed = (int) $args[ ++$i ];
	} elseif ( isset( $flags[ $arg ], $args[ $i + 1 ] ) && ctype_digit( $args[ $i + 1 ] ) ) {
		$options[ $flags[ $arg ] ] = (int) $args[ ++$i ];
	} else {
		fwrite( STDERR, "Uso: php tools/bsc-lifecycle-simulation.php [--seed N] [--people N] [--months N] [--control-bp N] [--json]\n" );
		exit( 2 );
	}
}

try {
	$result = BSC\Chat\Infrastructure\Simulation\LifecycleScenario::run( $seed, $options );
} catch ( InvalidArgumentException $e ) {
	fwrite( STDERR, "Opciones fuera de rango.\n" );
	exit( 2 );
}

echo $json ? BSC\Chat\Infrastructure\Simulation\LifecycleScenario::encode( $result ) : BSC\Chat\Infrastructure\Simulation\LifecycleScenario::markdown( $result );

$ok = true;
foreach ( array( 'experiment', 'counterfactual' ) as $world ) {
	$rec = $result['reconciliation'][ $world ];
	$fx  = $result['effects'][ $world ];
	$ok  = $ok && $rec['expected_net'] === $rec['gateway_net'] && 0 === $fx['network'] + $fx['meta'] + $fx['ai'] + $fx['mail'] + $fx['analytics'];
}
exit( $ok ? 0 : 1 );
