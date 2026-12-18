<?php
/**
 * Verifica el compilador de textos con fuentes sintéticas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

$root = dirname( __DIR__, 4 );
$temp = sys_get_temp_dir() . '/bsc-copy-' . bin2hex( random_bytes( 12 ) );

/**
 * @param list<string> $command Arguments to execute.
 * @return array{int, string, string}
 */
function command_f06( array $command ): array {
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'No se pudo iniciar el proceso' );
	}
	fclose( $pipes[0] );
	$out = stream_get_contents( $pipes[1] );
	$err = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( proc_close( $process ), $out, $err );
}

function assert_f06( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function cleanup_f06( string $path ): void {
	if ( is_link( $path ) ) {
		unlink( $path );
	} elseif ( is_dir( $path ) ) {
		foreach ( new FilesystemIterator( $path ) as $entry ) {
			cleanup_f06( $entry->getPathname() );
		}
		rmdir( $path );
	} elseif ( is_file( $path ) ) {
		unlink( $path );
	}
}

try {
	mkdir( $temp );
	$script = $root . '/tools/build-bsc-chat-copy.cjs';
	$fixture = <<<'JS'
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const builder = require(process.argv[1]);
const temp = process.argv[2];
const reference = path.resolve(path.dirname(process.argv[1]), '../tests/bsc-chat-reference');
if (fs.existsSync(reference)) {
  for (const [name, markers] of Object.entries(builder.sources)) {
    if (fs.existsSync(path.join(reference, name))) builder.readSource(reference, name, markers);
  }
}
const root = path.join(temp, 'fixture');
fs.mkdirSync(root);
for (const name of Object.keys(builder.sources)) {
  const file = path.join(root, name);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, 'Texto válido');
}
const name = 'messages/es_CO/greeting.md';
const file = path.join(root, name);
fs.writeFileSync(file, 'Hola "Ñ" \' $valor \\ {{name}}');
const first = builder.compile(root);
assert.equal(first, builder.compile(root));
fs.writeFileSync(path.join(temp, 'result.php'), first);
assert.throws(() => builder.readSource(root, '../outside.md', []));
fs.writeFileSync(file, '{{intruso}}');
assert.throws(() => builder.compile(root));
fs.writeFileSync(file, '{{name}');
assert.throws(() => builder.compile(root));
fs.writeFileSync(file, '');
assert.throws(() => builder.compile(root));
fs.writeFileSync(file, Buffer.from([0xff]));
assert.throws(() => builder.compile(root));
fs.unlinkSync(file);
assert.throws(() => builder.compile(root));
const outside = path.join(temp, 'outside');
fs.mkdirSync(outside);
fs.writeFileSync(path.join(outside, 'greeting.md'), 'externo');
const dir = path.dirname(file);
fs.renameSync(dir, dir + '-saved');
fs.symlinkSync(outside, dir, 'junction');
try {
  assert.throws(() => builder.compile(root));
} finally {
  fs.unlinkSync(dir);
  fs.renameSync(dir + '-saved', dir);
}
fs.writeFileSync(file, 'Hola');
const project = path.join(temp, 'project');
const plugin = path.join(project, 'plugins', 'bsc-chat');
fs.mkdirSync(path.join(project, 'tools'), { recursive: true });
fs.mkdirSync(path.join(plugin, 'generated'), { recursive: true });
fs.cpSync(root, plugin, { recursive: true });
const tool = path.join(project, 'tools', 'build-bsc-chat-copy.cjs');
fs.copyFileSync(process.argv[1], tool);
const run = (...args) => require('node:child_process').spawnSync(process.execPath, [tool, ...args], { encoding: 'utf8' });
const output = path.join(plugin, 'generated', 'copy.php');
fs.writeFileSync(output, 'anterior');
assert.notEqual(run('--check').status, 0);
assert.equal(fs.readFileSync(output, 'utf8'), 'anterior');
assert.notEqual(run('../otro').status, 0);
assert.equal(run().status, 0);
const generated = fs.readFileSync(output, 'utf8');
assert.equal(run('--check').status, 0);
assert.equal(fs.readFileSync(output, 'utf8'), generated);
assert.equal(run().status, 0);
assert.equal(fs.readFileSync(output, 'utf8'), generated);
fs.unlinkSync(output);
assert.notEqual(run('--check').status, 0);
assert.equal(fs.existsSync(output), false);
assert.equal(run().status, 0);
assert.equal(fs.readFileSync(output, 'utf8'), generated);
JS;
	$result = command_f06( array( 'node', '-e', $fixture, $script, $temp ) );
	assert_f06( 0 === $result[0], $result[2] );
	$load = 'define("ABSPATH", __DIR__); $a = require $argv[1]; echo json_encode($a, JSON_UNESCAPED_UNICODE);';
	$result = command_f06( array( PHP_BINARY, '-r', $load, $temp . '/result.php' ) );
	assert_f06( 0 === $result[0], $result[2] );
	$catalog = json_decode( $result[1], true, 512, JSON_THROW_ON_ERROR );
	$entry = $catalog['messages/es_CO/greeting.md'] ?? array();
	$text = 'Hola "Ñ" \' $valor \\ {{name}}';
	assert_f06( ( $entry['text'] ?? null ) === $text && ( $entry['sha256'] ?? null ) === hash( 'sha256', $text ), 'Texto o huella alterados' );
	echo "F06 OK\n";
} finally {
	cleanup_f06( $temp );
}
