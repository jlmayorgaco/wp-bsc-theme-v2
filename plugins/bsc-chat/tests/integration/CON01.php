<?php
/**
 * Catálogo de textos completo y regenerado (CON01).
 *
 * El generador (`tools/build-bsc-chat-copy.cjs`), `MarkdownReplies::MARKERS` y `generated/copy.php` describen las mismas
 * plantillas con los mismos marcadores; cada plantilla existente está registrada, cada marcador usado está declarado
 * y cada declarado se usa; toda sección para la clienta pasa por el `GroundingGuard` real y `render()` compone cada una.
 * Datos sintéticos, sin red ni base de datos. Cada caso es independiente: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;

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

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function c1_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Ejemplos válidos por marcador: texto plano que un `GroundingGuard` acepta como conversación.
 *
 * @return array<string,string>
 */
function c1_examples(): array {
	return array(
		'name'          => 'Laura',
		'what'          => 'tu foto',
		'item'          => 'ese producto',
		'product'       => 'ese producto',
		'price'         => 'ese valor',
		'quantity'      => 'esa cantidad',
		'total'         => 'ese total',
		'previous'      => 'el total anterior',
		'url'           => 'https://example.com/pago',
		'order'         => '#1234',
		'tracking'      => "Transportadora, guía AB12345\nhttps://example.com/guia",
		'best'          => 'la presentación grande',
		'unit'          => 'ese valor',
		'other'         => 'la presentación pequeña',
		'other_price'   => 'ese valor',
		'other_unit'    => 'ese valor',
		'volume'        => 'ese volumen',
		'question'      => '¿Tu piel es seca?',
		'options'       => '1. una opción 2. otra opción',
		'first'         => 'la primera',
		'second'        => 'la segunda',
		'indication'    => 'se usan por separado',
		'first_step'    => 'primer paso',
		'second_step'   => 'segundo paso',
		'step'          => 'limpieza',
		'ahead'         => 'otras clientas',
		'minutes'       => 'ese tiempo',
		'day'           => 'ese día',
		'time'          => 'esa hora',
		'code'          => 'AB12CD',
		'amount'        => 'ese valor',
		'gap'           => 'ese valor',
		'points'        => 'esos',
		'value'         => 'ese valor',
		'date'          => 'esa fecha',
		'expires'       => 'esa fecha de vencimiento',
		'items'         => "• ese producto × 1 — ese valor\n• otro producto",
		'skipped'       => 'ese producto',
		'usage'         => 'aplica una capa delgada',
		'workshop'      => 'ese taller',
		'slot'          => 'ese horario',
		'seats'         => 'esas personas',
		'venue'         => 'esa sede',
		'benefit'       => 'esa frase del programa',
		'redeem_points' => 'esos',
		'redeem_value'  => 'ese valor',
		'rest'          => 'el resto',
		'missing'       => 'los que faltan',
		'deposit'       => 'ese abono',
		'days'          => 'esos días',
		'id'            => 'AB12',
		'occasion'      => 'tu ocasión',
		'until'         => 'esa fecha',
	);
}

/**
 * Valores para la revisión con el guardia: los hechos del sistema llegan con los marcadores del guardia, que apuntan a
 * `c1_results()`, y los enlaces y guías como en las pruebas de cada ficha.
 *
 * @return array<string,string>
 */
function c1_facts(): array {
	return array(
		'order'    => '#1234',
		'tracking' => "transportadora, guía abc\nenlace",
		'url'      => 'enlace',
		'options'  => "- [[name:aaa1]]: [[price:aaa1]]\n- [[name:bbb2]]: [[price:bbb2]]",
	);
}

/**
 * Resultados de herramienta de ejemplo: dos productos disponibles.
 *
 * @return list<array<string,mixed>>
 */
function c1_results(): array {
	return array(
		array(
			'items' => array(
				array(
					'ref'         => 'aaa1',
					'kind'        => 'product',
					'label'       => 'Producto Uno',
					'price_cents' => 5000000,
					'url'         => 'https://example.com/uno',
					'available'   => true,
				),
				array(
					'ref'         => 'bbb2',
					'kind'        => 'product',
					'label'       => 'Producto Dos',
					'price_cents' => 3000000,
					'url'         => 'https://example.com/dos',
					'available'   => true,
				),
			),
		),
	);
}

/**
 * Fuentes registradas en el generador, con sus marcadores.
 *
 * @return array<string,list<string>>
 */
function c1_sources(): array {
	$build = (string) file_get_contents( __DIR__ . '/../../../../tools/build-bsc-chat-copy.cjs' );
	preg_match( '/const sources = Object\.freeze\(\{(.*?)\n\}\);/s', $build, $block );
	c1_check( isset( $block[1] ), 'El generador declara `sources`.' );
	$sources = array();
	foreach ( explode( "\n", $block[1] ) as $line ) {
		if ( '' === trim( $line ) || str_starts_with( trim( $line ), '//' ) ) {
			continue;
		}
		c1_check( 1 === preg_match( "/^\s*'([^']+)': \[((?:'[a-z_]+'(?:, )?)*)\],$/", $line, $m ), 'Línea de `sources` ilegible: ' . $line );
		c1_check( ! isset( $sources[ $m[1] ] ), 'Fuente repetida: ' . $m[1] );
		preg_match_all( "/'([a-z_]+)'/", $m[2], $names );
		$sources[ $m[1] ] = $names[1];
	}
	return $sources;
}

/**
 * Plantillas que existen en disco, con ruta relativa al módulo.
 *
 * @return list<string>
 */
function c1_files(): array {
	$root  = realpath( __DIR__ . '/../..' );
	$found = array();
	foreach ( array( 'messages/es_CO', 'prompts' ) as $dir ) {
		foreach ( (array) glob( $root . '/' . $dir . '/*.md' ) as $file ) {
			$found[] = $dir . '/' . basename( (string) $file );
		}
	}
	sort( $found );
	return $found;
}

/**
 * Marcadores `{{x}}` que usa un texto, sin repetidos y ordenados.
 *
 * @param string $text Texto.
 * @return list<string>
 */
function c1_used( string $text ): array {
	preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $m );
	$names = array_values( array_unique( $m[1] ) );
	sort( $names );
	return $names;
}

/**
 * Secciones de una plantilla (`## nombre` o `@@ nombre`); sin secciones, el texto entero.
 * Lo anterior a la primera sección es descripción y no se envía.
 *
 * @param string $text Texto de la plantilla.
 * @return array<string,string>
 */
function c1_sections( string $text ): array {
	if ( 0 === preg_match( '/^(?:@@|##)[ \t]+[a-z_]+[ \t]*$/m', $text ) ) {
		return array( '(texto)' => trim( $text ) );
	}
	preg_match_all( '/^(?:@@|##)[ \t]+([a-z_]+)[ \t]*\r?\n(.*?)(?=^(?:@@|##)[ \t]+[a-z_]+[ \t]*$|\z)/ms', $text, $found, PREG_SET_ORDER );
	$out = array();
	foreach ( $found as $section ) {
		c1_check( ! isset( $out[ $section[1] ] ), 'Sección repetida: ' . $section[1] );
		$out[ $section[1] ] = trim( $section[2] );
	}
	return $out;
}

/**
 * Plantillas registradas y existentes.
 */
function c1_registry(): void {
	$sources = c1_sources();
	$markers = ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue();
	$files   = c1_files();
	$keys    = array_keys( $sources );
	sort( $keys );
	c1_check( $files === $keys, 'Cada plantilla existente está en `sources` y viceversa: ' . implode( ',', array_merge( array_diff( $files, $keys ), array_diff( $keys, $files ) ) ) );
	$messages = array();
	foreach ( $sources as $path => $names ) {
		if ( str_starts_with( $path, 'messages/es_CO/' ) ) {
			$messages[ basename( $path, '.md' ) ] = $names;
		}
	}
	ksort( $messages );
	ksort( $markers );
	c1_check( $messages === $markers, '`sources` y `MARKERS` coinciden: ' . implode( ',', array_keys( array_diff_key( $messages, $markers ) + array_diff_key( $markers, $messages ) ) ) );
	foreach ( $messages as $key => $names ) {
		c1_check( array_values( array_unique( $names ) ) === $names, $key . ': marcadores repetidos en `sources`.' );
	}
	foreach ( $files as $file ) {
		$text     = (string) file_get_contents( __DIR__ . '/../../' . $file );
		$declared = $sources[ $file ];
		sort( $declared );
		c1_check( c1_used( $text ) === $declared, $file . ': marcadores usados [' . implode( ',', c1_used( $text ) ) . '] y declarados [' . implode( ',', $declared ) . '].' );
		c1_check( 0 === preg_match( '/\r/', $text ), $file . ': finales de línea LF.' );
	}
	echo 'CON01 registro: ' . count( $files ) . " plantillas.\n";
}

/**
 * `copy.php` trae exactamente las plantillas existentes, con su texto y su huella.
 */
function c1_catalog(): void {
	$catalog = require __DIR__ . '/../../generated/copy.php';
	c1_check( is_array( $catalog ) && array() !== $catalog, 'El catálogo no está vacío.' );
	$keys = array_keys( $catalog );
	sort( $keys );
	c1_check( c1_files() === $keys, 'El catálogo trae todas las plantillas y ninguna más.' );
	foreach ( $catalog as $path => $entry ) {
		$bytes = (string) file_get_contents( __DIR__ . '/../../' . $path );
		c1_check( $entry['text'] === $bytes && hash( 'sha256', $bytes ) === $entry['sha256'], $path . ': el catálogo está desactualizado; regenerar con el script.' );
	}
	echo "CON01 catálogo: coincide con las fuentes.\n";
}

/**
 * Secciones que no revisa el guardia aunque la plantilla lo declare: las ve solo el equipo, o las fija otra ficha.
 *
 * @param string $name Nombre de la sección.
 */
function c1_exempt( string $name ): bool {
	// `link_paying` es el texto de SALE04 que envía el servidor: dice «pago», que el guardia rechaza en borradores.
	return 1 === preg_match( '/^(?:team_note|order_note)|^(?:suggestion|selection|link_paying)$/', $name );
}

/**
 * Plantillas cuyo texto declara que pasa por el `GroundingGuard`: lo envía la clienta tal cual o un borrador lo cita.
 * El resto son textos fijos que el código envía sin guardia (el guardia es de borradores del modelo: rechaza «BSC»,
 * «puntos», «envío» o «COP» en un saludo, y por eso no se aplica a todas).
 *
 * @return list<string>
 */
function c1_guarded(): array {
	$found = array();
	foreach ( c1_files() as $file ) {
		if ( str_starts_with( $file, 'messages/es_CO/' ) ) {
			$text = (string) file_get_contents( __DIR__ . '/../../' . $file );
			$first = (int) preg_match( '/^(?:@@|##)[ \t]+[a-z_]+[ \t]*$/m', $text, $m, PREG_OFFSET_CAPTURE );
			$intro = $first > 0 ? substr( $text, 0, (int) $m[0][1] ) : $text;
			if ( str_contains( $intro, 'GroundingGuard' ) ) {
				$found[] = $file;
			}
		}
	}
	return $found;
}

/**
 * Cada sección para la clienta de las plantillas con guardia pasa por el `GroundingGuard` real.
 */
function c1_guard(): void {
	$guard   = new GroundingGuard();
	$facts   = c1_facts();
	$guarded = c1_guarded();
	c1_check( array( 'messages/es_CO/confirm-selection.md', 'messages/es_CO/delivery.md', 'messages/es_CO/order-status.md', 'messages/es_CO/paid.md', 'messages/es_CO/tracking.md' ) === $guarded, 'Plantillas con guardia: ' . implode( ',', $guarded ) );
	$count = 0;
	foreach ( $guarded as $file ) {
		foreach ( c1_sections( (string) file_get_contents( __DIR__ . '/../../' . $file ) ) as $name => $text ) {
			if ( c1_exempt( $name ) ) {
				continue;
			}
			$draft = $text;
			foreach ( c1_used( $text ) as $marker ) {
				c1_check( isset( $facts[ $marker ] ), $file . ': falta un valor para `' . $marker . '`.' );
				$draft = str_replace( '{{' . $marker . '}}', $facts[ $marker ], $draft );
			}
			// Un estado de pedido o de pago solo sale si el servidor trae ese pedido con ese estado (número y estado).
			$server = array(
				'address_requested' => array( 'registered' ),
				'confirmed'         => array( 'confirmed' ),
				'review'            => array( 'confirmed' ),
				// IA34: «está cancelado» solo sale con el pedido cancelado entre los hechos.
				'cancelled'         => array( 'cancelled' ),
			);
			$results = c1_results();
			if ( 'messages/es_CO/paid.md' === $file && isset( $server[ $name ] ) ) {
				$server[ $name ][] = 'paid';
			}
			if ( isset( $server[ $name ] ) ) {
				c1_check( ! $guard->check( $draft, c1_results() )['ok'], $file . ' [' . $name . ']: sin el pedido en los hechos del servidor, el estado no sale.' );
				$results[] = array( 'items' => array( array( 'ref' => 'ord1', 'kind' => 'order', 'label' => 'Pedido', 'order_number' => '1234', 'order_state' => $server[ $name ], 'text' => 'Pedido #1234', 'price_cents' => null, 'available' => null, 'url' => null ) ) );
			}
			$check = $guard->check( $draft, $results );
			c1_check( $check['ok'], 'GroundingGuard ' . $file . ' [' . $name . ']: ' . implode( ',', $check['violations'] ) . ' en «' . $draft . '»' );
			// Un texto negativo: el mismo texto con un hecho escrito a mano lo rechaza.
			$bad = $guard->check( $draft . ' Cuesta $50.000.', $results );
			c1_check( ! $bad['ok'], $file . ' [' . $name . ']: el guardia sigue rechazando un precio a mano.' );
			++$count;
		}
	}
	echo 'CON01 guardia: ' . $count . " secciones.\n";
}

/**
 * `render()` compone cada plantilla del catálogo real y rechaza lo que no corresponde.
 */
function c1_render(): void {
	$copy     = MarkdownReplies::bundled();
	$markers  = ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue();
	$examples = c1_examples();
	foreach ( $markers as $key => $names ) {
		$values = array();
		foreach ( $names as $name ) {
			$values[ $name ] = $examples[ $name ];
		}
		$text = $copy->render( $key, $values );
		c1_check( '' !== $text && ! str_contains( $text, '{{' ) && ! str_contains( $text, '}}' ), $key . ': compone sin marcadores.' );
		foreach ( $names as $name ) {
			c1_check( str_contains( $text, $values[ $name ] ), $key . ': el valor de `' . $name . '` llega al texto.' );
		}
		if ( array() !== $names ) {
			$partial = $values;
			array_pop( $partial );
			try {
				$copy->render( $key, $partial );
				c1_check( 'greeting' === $key, $key . ': sin un marcador no compone.' );
			} catch ( InvalidArgumentException $e ) {
				c1_check( 'missing_placeholder' === $e->getMessage(), $key . ': ' . $e->getMessage() );
			}
		}
		try {
			$copy->render( $key, $values + array( 'ajeno' => 'x' ) );
			c1_check( false, $key . ': rechaza un marcador ajeno.' );
		} catch ( InvalidArgumentException $e ) {
			c1_check( 'invalid_variable' === $e->getMessage(), $key . ': ' . $e->getMessage() );
		}
	}
	foreach ( array( 'nope' ) as $unknown ) {
		try {
			$copy->render( $unknown );
			c1_check( false, $unknown . ': clave desconocida.' );
		} catch ( InvalidArgumentException $e ) {
			c1_check( 'unknown_template' === $e->getMessage(), $unknown . ': ' . $e->getMessage() );
		}
	}
	echo 'CON01 render: ' . count( $markers ) . " claves.\n";
}

/**
 * Plantillas sin llamada en el código: se registran igual (informativo).
 */
function c1_unused(): void {
	$markers = array_keys( ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue() );
	$code    = '';
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../../src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( 'php' === $file->getExtension() && ! str_ends_with( $file->getPathname(), 'MarkdownReplies.php' ) ) {
			$code .= (string) file_get_contents( $file->getPathname() );
		}
	}
	$unused = array();
	foreach ( $markers as $key ) {
		if ( ! str_contains( $code, "'" . $key . "'" ) ) {
			$unused[] = $key;
		}
	}
	echo 'CON01 nota: registradas sin referencia literal en src/: ' . ( array() === $unused ? 'ninguna' : implode( ', ', $unused ) ) . ".\n";
}

$cases = array( 'c1_registry', 'c1_catalog', 'c1_guard', 'c1_render', 'c1_unused' );
foreach ( array( $cases, array_reverse( $cases ) ) as $list ) {
	foreach ( $list as $case ) {
		$case();
	}
}
echo "CON01 OK\n";
