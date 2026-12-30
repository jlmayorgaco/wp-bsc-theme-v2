<?php
/**
 * Verifica respuestas aprobadas sin red.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Application\Actions\DeclineOffTopic;
use BSC\Chat\Application\Actions\Greet;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Ports/ReplyComposer.php';
require_once $root . '/src/Infrastructure/AI/MarkdownReplies.php';
require_once $root . '/src/Application/Actions/Greet.php';
require_once $root . '/src/Application/Actions/DeclineOffTopic.php';

/**
 * Comprueba una condición de la suite.
 *
 * @param bool $condition Resultado esperado.
 * @throws RuntimeException Si falla la comprobación.
 */
function check_ia06( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA06: respuesta incorrecta' );
	}
}

/**
 * Comprueba que una operación inválida se detiene.
 *
 * @param callable $operation Operación sintética.
 * @throws RuntimeException Si se acepta la entrada inválida.
 */
function rejects_ia06( callable $operation ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException | RuntimeException $error ) {
		return;
	}
	throw new RuntimeException( 'IA06: entrada inválida aceptada' );
}

$copy = new MarkdownReplies(
	array(
		'messages/es_CO/greeting.md' => array( 'text' => 'Hola{{name}}. ¿Te ayudo a elegir?' ),
		'messages/es_CO/handoff.md' => array( 'text' => 'Te ayudo con una persona.' ),
		'messages/es_CO/scope.md' => array( 'text' => '¿Qué producto buscas?' ),
	)
);
check_ia06( 'Hola. ¿Te ayudo a elegir?' === ( new Greet( $copy ) )->handle() );
check_ia06( '¿Qué producto buscas?' === ( new DeclineOffTopic( $copy ) )->handle() );
check_ia06( 'Hola, Ana. ¿Te ayudo a elegir?' === ( new Greet( $copy ) )->handle( 'Ana' ) );
check_ia06( 'Te ayudo con una persona.' === ( new Greet( $copy ) )->handle( '<b>Ana</b>' ) );
check_ia06( 'Hola, $1. ¿Te ayudo a elegir?' === $copy->render( 'greeting', array( 'name' => ', $1' ) ) );
foreach ( array( '../prompts/classify.md', 'prompts/classify', 'https://example.invalid' ) as $key ) {
	rejects_ia06( static fn() => $copy->render( $key ) );
}
check_ia06( 'Hola {{other}}. ¿Te ayudo a elegir?' === $copy->render( 'greeting', array( 'name' => ' {{other}}' ) ) );
rejects_ia06( static fn() => $copy->render( 'greeting', array( 'name' => '<img>' ) ) );
rejects_ia06( static fn() => $copy->render( 'scope', array( 'secret' => 'x' ) ) );
$active = new MarkdownReplies(
	array( 'messages/es_CO/available.md' => array( 'text' => '{{product}} cuesta {{price}}' ) ),
	array( 'messages/es_CO/available.md' => 'Precio de {{product}}: {{price}}' )
);
check_ia06( 'Precio de crema: 20' === $active->render( 'available', array( 'product' => 'crema', 'price' => '20' ) ) );
rejects_ia06( static fn() => $active->render( 'available', array( 'product' => 'crema' ) ) );
foreach ( array( '', '   ', '<script>hola</script>', '{{secret}}', '{{broken}', "\xFF" ) as $invalid ) {
	$broken = new MarkdownReplies(
		array( 'messages/es_CO/handoff.md' => array( 'text' => 'Te ayudo con una persona.' ) ),
		array( 'messages/es_CO/scope.md' => $invalid )
	);
	check_ia06( 'Te ayudo con una persona.' === ( new DeclineOffTopic( $broken ) )->handle() );
}

// F06 compila todas las fuentes en un directorio temporal con limpieza garantizada.
$script = dirname( $root, 2 ) . '/tools/build-bsc-chat-copy.cjs';
$fixture = <<<'JS'
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const builder = require(process.argv[1]);
const root = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-ia06-'));
try {
  for (const name of Object.keys(builder.sources)) {
    const dest = path.join(root, name);
    fs.mkdirSync(path.dirname(dest), {recursive: true});
    const source = path.join(process.argv[2], name);
    fs.writeFileSync(dest, /messages\/es_CO\/(greeting|handoff|scope)\.md$/.test(name)
      ? fs.readFileSync(source) : 'Texto sintético');
  }
  const compiled = builder.compile(root);
  if (compiled !== builder.compile(root)) throw new Error('unstable');
  process.stdout.write(compiled);
} finally {
  fs.rmSync(root, {recursive: true, force: true});
}
JS;
$process = proc_open(
	array( 'node', '-e', $fixture, $script, $root ),
	array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
	$pipes
);
if ( ! is_resource( $process ) ) {
	throw new RuntimeException( 'No se pudo iniciar el compilador' );
}
fclose( $pipes[0] );
$compiled = stream_get_contents( $pipes[1] );
$error    = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
check_ia06( 0 === proc_close( $process ) && str_contains( $compiled, '{{name}}' ) && '' === $error );
echo "IA06 OK\n";
