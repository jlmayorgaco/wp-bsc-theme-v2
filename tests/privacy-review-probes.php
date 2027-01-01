<?php
/**
 * REV02: sondas sin WordPress sobre privacidad y autonomía del chat. Leen solo el código del repositorio.
 *
 * Dos clases de sonda:
 *  - GUARDIA: una defensa que hoy existe. Si desaparece, la sonda falla (salida 1).
 *  - HALLAZGO: un riesgo documentado en REV02 y aún abierto. Se imprime CONFIRMADO o DESCARTADO; con `--strict` un
 *    hallazgo confirmado también hace fallar la salida. Cuando se corrija, la sonda pasa a DESCARTADO sola.
 *
 * Uso: php tests/privacy-review-probes.php [--strict]
 */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
$root   = dirname( __DIR__ );
$chat   = $root . '/plugins/bsc-chat/src';
$strict = in_array( '--strict', $argv, true );
$fail   = 0;
$open   = 0;

function rev02_read( string $path ): string {
	$text = is_file( $path ) ? file_get_contents( $path ) : false;
	if ( false === $text ) {
		fwrite( STDERR, "No se pudo leer $path\n" );
		exit( 2 );
	}
	return $text;
}
/** Archivos PHP bajo un directorio, sin pruebas. */
function rev02_files( string $dir ): array {
	$out = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() && 'php' === $file->getExtension() ) {
			$out[] = $file->getPathname();
		}
	}
	sort( $out );
	return $out;
}
/** Coincidencias de un patrón en un conjunto de archivos como «archivo:línea». */
function rev02_where( array $files, string $pattern, string $root ): array {
	$hits = array();
	foreach ( $files as $file ) {
		foreach ( explode( "\n", rev02_read( $file ) ) as $index => $line ) {
			if ( preg_match( $pattern, $line ) ) {
				$hits[] = str_replace( '\\', '/', substr( $file, strlen( $root ) + 1 ) ) . ':' . ( $index + 1 );
			}
		}
	}
	return $hits;
}
function rev02_guard( bool $ok, string $label ): void {
	global $fail;
	echo ( $ok ? 'PASS' : 'FAIL' ) . " GUARDIA $label\n";
	$fail += $ok ? 0 : 1;
}
function rev02_finding( string $id, bool $confirmed, string $label, string $evidence ): void {
	global $open;
	echo ( $confirmed ? 'CONFIRMADO' : 'DESCARTADO' ) . " $id $label" . ( $confirmed && '' !== $evidence ? " [$evidence]" : '' ) . "\n";
	$open += $confirmed ? 1 : 0;
}

$src    = rev02_files( $chat );
$module = rev02_read( $chat . '/Module.php' );

// ------------------------------------------------------------------ Guardias de autonomía
// El sembrador de la tienda simulada (Infrastructure/Simulation) usa un doble de pagos; no cuenta como camino real.
$real = array_values( array_filter( $src, static fn( string $file ): bool => ! str_contains( str_replace( '\\', '/', $file ), '/Infrastructure/Simulation/' ) ) );
rev02_guard( array() === rev02_where( $real, '/wc_create_refund\s*\(|->refund\s*\(/', $root ), 'fuera de la simulación, el chat no emite reembolsos' );
rev02_guard( array() === rev02_where( $src, '/\bnew\s+(?:\\\\?BSC\\\\Chat\\\\Application\\\\Outreach\\\\)?(?:IssueOffer|OfferRecoveryCoupon)\s*\(/', $root ), 'la emisión automática de cupones de campaña no está conectada' );
rev02_guard( 1 === preg_match( "/public const ALLOWED = array\( 'greeting', 'stock', 'explore', 'compare_sizes' \);/", rev02_read( $chat . '/Application/Assistant/AutonomyPolicy.php' ) ), 'solo saludo, existencias, explorar y comparar tamaños admiten respuesta automática' );
rev02_guard( 1 === preg_match( "/'granted' => 'service' === \\\$purpose/", $module ), 'al enviar, solo la finalidad de servicio cuenta como permitida' );
rev02_guard( 1 === preg_match( "/if \( 'marketing' === \\\$context->purpose \) \{\s*\\\$guard = new CommercialDeliveryGuard\(/", $module ), 'un mensaje comercial pasa por la guardia de consentimiento al enviarse' );
$flags = rev02_read( $chat . '/Infrastructure/Configuration.php' );
rev02_guard( 1 === preg_match( '/function flag\(/', $flags ), 'las banderas del módulo se leen con un único lector' );

// ------------------------------------------------------------------ Hallazgos abiertos
rev02_finding(
	'REV02-C1',
	array() === rev02_where( $src, '/->register_retention\s*\(/', $root ),
	'la purga por antigüedad de mensajes y eventos del chat no se programa: PrivacyEraser::register_retention() no tiene llamador',
	implode( ',', rev02_where( array( $chat . '/Admin/PrivacyEraser.php' ), '/function register_retention/', $root ) )
);
rev02_finding(
	'REV02-C2',
	2 === preg_match_all( "/public static function privacy_(?:exporters|erasers)\( mixed \\\$\w+ \): mixed \{\s*if \( 'off' === self::\\\$mode/", $module ),
	'con el módulo apagado, exportar y borrar datos personales no ven las tablas del chat, que siguen guardadas',
	implode( ',', rev02_where( array( $chat . '/Module.php' ), "/'off' === self::\\\$mode \|\| ! is_array\( \\\$(?:exporters|erasers) \)/", $root ) )
);
rev02_finding(
	'REV02-C3',
	array() !== rev02_where( array( $chat . '/Infrastructure/Db/PrivacyStore.php' ), "/get_user_by\( 'email', \\\$email \)/", $root ),
	'el borrado del chat por correo solo alcanza identidades verificadas de una cuenta: invitadas y teléfonos sin cuenta quedan fuera',
	implode( ',', rev02_where( array( $chat . '/Infrastructure/Db/PrivacyStore.php' ), "/get_user_by\( 'email', \\\$email \)/", $root ) )
);
rev02_finding(
	'REV02-A1',
	1 === preg_match( "/if \( 'bot' === \\\$author \) \{\s*return true;/", $module ),
	'al enviar, un mensaje del bot no vuelve a comprobar el nivel de autonomía: bajar el nivel no retira lo ya encolado (la pausa del canal sí)',
	implode( ',', rev02_where( array( $chat . '/Module.php' ), "/if \( 'bot' === \\\$author \) \{/", $root ) )
);
rev02_finding(
	'REV02-A2',
	1 === preg_match( '/self::shopping_automatic\( self::thread_channel\( \$thread->id \) \) \)\s*\? AutonomyLevel::Drafted/', $module ),
	'el cierre de compra automático usa nivel Drafted por banderas y ajustes publicados, sin el umbral de aceptación de AutonomyPolicy',
	implode( ',', rev02_where( array( $chat . '/Module.php' ), '/\? AutonomyLevel::Drafted : \$autonomy->level\( Intent::Buy/', $root ) )
);

echo "Guardias fallidas: $fail. Hallazgos abiertos: $open.\n";
exit( $fail > 0 || ( $strict && $open > 0 ) ? 1 : 0 );
