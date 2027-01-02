<?php
/**
 * DAT01: restaurar una copia y reaplicar las bajas con el módulo real y las herramientas de privacidad de WordPress.
 *
 * El registro externo se activa con la constante, como en un sitio. Se borra a una persona sintética por los ganchos de
 * WordPress, se «restaura» la copia previa de las tablas del chat y se comprueba que exportar queda bloqueado hasta
 * ejecutar `plugins/bsc-chat/ops/reapply-erasures.php`, y que ejecutarlo dos veces deja lo mismo.
 *
 * Uso: powershell -File tools/test-payment-lab.ps1 -Woo tests/dat01-reapply-erasures-integration.php -Hpos 1
 */
if ( 'cli' !== PHP_SAPI ) { exit( 1 ); }
putenv( 'BSC_CHAT_ENABLED=1' );
putenv( 'BSC_CHAT_SIMULATE=1' );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 32 ) ) );
$dat01_register = rtrim( str_replace( '\\', '/', (string) ( getenv( 'BSC_TEST_TMP' ) ?: sys_get_temp_dir() ) ), '/' ) . '/dat01-bajas-' . bin2hex( random_bytes( 6 ) ) . '.jsonl';
define( 'BSC_CHAT_ERASURE_REGISTER', $dat01_register );
require __DIR__ . '/support/isolated-wp.php';
require_once dirname( __DIR__ ) . '/plugins/bsc-chat/bootstrap.php';

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Module;

$GLOBALS['dat01_fail'] = 0;
$GLOBALS['dat01_ok']   = 0;
function dat01_chk( bool $ok, string $label ): void {
	++$GLOBALS[ $ok ? 'dat01_ok' : 'dat01_fail' ];
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
}
function dat01_message( callable $run ): string {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error->getMessage();
	}
	return '';
}

Module::boot();
$admin = get_user_by( 'login', 'lab-admin' )->ID;
wp_set_current_user( $admin );
Module::install();

global $wpdb;
$p        = $wpdb->prefix . 'bsc_chat_';
$email    = 'dat01-restauracion@example.invalid';
$customer = (int) wp_insert_user( array( 'user_login' => 'dat01-titular', 'user_email' => $email, 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ) );
$sentinel = 'Centinela privado dat01 ' . bin2hex( random_bytes( 6 ) );
Module::receive( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', '57300' . random_int( 1000000, 9999999 ), 'dat01-in-1', 'dat01-in-1', new DateTimeImmutable( '-1 minute' ) ), 'message.text', $sentinel, true ) ) );
foreach ( $wpdb->get_col( "SELECT id FROM `{$p}jobs` WHERE kind='meta_ingest_whatsapp' AND state='pending'" ) as $job ) {
	Module::run_job( (string) $job );
}
$wpdb->query( $wpdb->prepare( "UPDATE `{$p}identities` SET customer_id=%d,verified_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE", $customer ) );

/** Recorre las herramientas del chat por el filtro de WordPress, como la pantalla de privacidad. */
$run = static function ( string $filter, string $who ): string {
	$out = '';
	foreach ( apply_filters( $filter, array() ) as $key => $tool ) {
		if ( ! str_starts_with( (string) $key, 'bsc-chat' ) ) {
			continue;
		}
		$page = 1;
		do {
			$result = call_user_func( $tool['callback'], $who, $page );
			$out   .= wp_json_encode( $result, JSON_UNESCAPED_UNICODE );
		} while ( empty( $result['done'] ) && ++$page <= 20 );
	}
	return $out;
};
$export = static fn(): string => $run( 'wp_privacy_personal_data_exporters', $email );

dat01_chk( str_contains( $export(), $sentinel ), 'Fixture: la exportación de la titular trae su mensaje' );

$tables = $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s)', $wpdb->esc_like( $p ) . '%', $wpdb->esc_like( $wpdb->prefix . 'bsc_bi_' ) . '%' ) );
foreach ( $tables as $table ) {
	$wpdb->query( "CREATE TABLE `bk_{$table}` LIKE `{$table}`" );
	$wpdb->query( "INSERT INTO `bk_{$table}` SELECT * FROM `{$table}`" );
}
$state = static function () use ( $wpdb, $p ): string {
	return hash( 'sha256', wp_json_encode( array(
		$wpdb->get_results( "SELECT id,customer_id,verified_at FROM `{$p}identities` ORDER BY id" ),
		$wpdb->get_results( "SELECT id FROM `{$p}messages` ORDER BY id" ),
		$wpdb->get_results( "SELECT id,state,MD5(payload_cipher) AS body FROM `{$p}events` ORDER BY id" ),
		$wpdb->get_results( "SELECT id,state FROM `{$p}jobs` ORDER BY id" ),
		$wpdb->get_results( "SELECT version,decision,purpose FROM `{$p}consents` ORDER BY identity_id,purpose,version" ),
	) ) );
};

$run( 'wp_privacy_personal_data_erasers', $email );
$messages = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$p}messages`" );
$linked   = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id=%d", $customer ) );
dat01_chk( 0 === $messages() && 0 === $linked(), 'El borrado de WordPress quita el mensaje y el vínculo' );
$lines = is_file( $dat01_register ) ? file_get_contents( $dat01_register ) : '';
dat01_chk( '' !== $lines && ! str_contains( $lines, $email ) && ! str_contains( $lines, $sentinel ) && ! str_contains( $lines, '@' ), 'El registro externo anota la baja sin correo ni texto' );

// Restaurar la copia previa: vuelven filas y vínculo; el registro, fuera de la base, no cambia.
foreach ( $tables as $table ) {
	$wpdb->query( "DELETE FROM `{$table}`" );
	$wpdb->query( "INSERT INTO `{$table}` SELECT * FROM `bk_{$table}`" );
}
wp_cache_flush();
dat01_chk( 1 === $messages() && 1 === $linked(), 'La copia restaurada trae de nuevo el mensaje y el vínculo' );
dat01_chk( 'privacy_restore_pending' === dat01_message( $export ), 'Exportar queda bloqueado hasta reaplicar' );

$tool = dirname( __DIR__ ) . '/plugins/bsc-chat/ops/reapply-erasures.php';
wp_set_current_user( $customer );
dat01_chk( str_starts_with( dat01_message( static function () use ( $tool ) { require $tool; } ), 'privacy_forbidden' ), 'La herramienta se niega sin permiso de privacidad' );
dat01_chk( 1 === $messages(), 'El intento sin permiso no borra nada' );

wp_set_current_user( $admin );
ob_start();
$count  = require $tool;
$output = (string) ob_get_clean();
dat01_chk( is_int( $count ) && $count >= 4 && ! str_contains( $output, '@' ), 'La herramienta recorre los borradores del chat y no imprime datos personales (' . var_export( $count, true ) . ')' );
dat01_chk( 0 === $messages() && 0 === $linked(), 'Tras reaplicar no quedan el mensaje ni el vínculo' );
$after = dat01_message( static function () use ( $export, $sentinel ) {
	if ( str_contains( $export(), $sentinel ) ) {
		throw new RuntimeException( 'sentinel' );
	}
} );
dat01_chk( '' === $after, 'Exportar vuelve a funcionar y no trae el texto borrado' );
$first = $state();
ob_start();
require $tool;
ob_end_clean();
dat01_chk( $first === $state(), 'Ejecutarla por segunda vez deja exactamente lo mismo' );

// `wp eval-file` no incluye el archivo: evalúa su contenido detrás de un cierre de PHP. `require` no reproduce eso.
foreach ( $tables as $table ) {
	$wpdb->query( "DELETE FROM `{$table}`" );
	$wpdb->query( "INSERT INTO `{$table}` SELECT * FROM `bk_{$table}`" );
}
wp_cache_flush();
ob_start();
$evaluated = eval( '?>' . (string) file_get_contents( $tool ) );
ob_end_clean();
dat01_chk( $evaluated >= 4 && 0 === $messages() && 0 === $linked(), 'Cargada como `wp eval-file` también reaplica las bajas' );

// Registro dañado: la recepción guarda el mensaje, el proceso no avanza y el procedimiento documentado lo recupera.
$good = (string) file_get_contents( $dat01_register );
file_put_contents( $dat01_register, "no es json\n" . $good );
$received = dat01_message( static function () {
	Module::receive( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', '57301' . random_int( 1000000, 9999999 ), 'dat01-in-2', 'dat01-in-2', new DateTimeImmutable( '-1 minute' ) ), 'message.text', 'Centinela en espera ' . bin2hex( random_bytes( 6 ) ), true ) ) );
} );
$waiting = (string) $wpdb->get_var( "SELECT j.id FROM `{$p}jobs` j INNER JOIN `{$p}events` e ON e.id=j.ref_id WHERE j.kind='meta_ingest_whatsapp' AND e.state='pending' AND e.payload_cipher IS NOT NULL" );
dat01_chk( '' === $received && '' !== $waiting, 'Con el registro dañado el mensaje se guarda' . ( '' === $received ? '' : " ({$received})" ) );
$job_state = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT state FROM `{$p}jobs` WHERE id=%s", $waiting ) );
for ( $attempt = 0; $attempt < 4 && '' !== $waiting; ++$attempt ) {
	$wpdb->query( $wpdb->prepare( "UPDATE `{$p}jobs` SET due_at=UTC_TIMESTAMP(6) WHERE id=%s", $waiting ) );
	Module::run_job( $waiting );
}
dat01_chk( 'failed' === $job_state() && 0 === $messages(), 'El proceso se intenta cuatro veces y queda en `failed` sin perder el hecho' );
file_put_contents( $dat01_register, $good );
// La sentencia se lee de la ficha para probar exactamente lo documentado.
preg_match( '/```sql\s+(UPDATE <prefijo>bsc_chat_jobs[^`]*?);\s*```/', (string) file_get_contents( dirname( __DIR__ ) . '/docs/chat-bsc/evidencia/aceptacion/DAT01.md' ), $recovery );
$requeued = isset( $recovery[1] ) ? $wpdb->query( str_replace( '<prefijo>', $wpdb->prefix, $recovery[1] ) ) : false;
if ( '' !== $waiting ) {
	Module::run_job( $waiting );
}
dat01_chk( 1 === $requeued && 'done' === $job_state() && 1 === $messages(), 'Reparado el registro, la sentencia documentada reencola el hecho y el mensaje entra' );

putenv( 'BSC_CHAT_ENABLED=0' );
Module::boot();
dat01_chk( str_starts_with( dat01_message( static function () use ( $tool ) { require $tool; } ), 'module_off' ), 'Con el chat apagado avisa en vez de dar la restauración por aplicada' );

unlink( $dat01_register );
echo wp_json_encode( array( 'pass' => $GLOBALS['dat01_ok'], 'fail' => $GLOBALS['dat01_fail'] ) ) . PHP_EOL;
exit( $GLOBALS['dat01_fail'] ? 1 : 0 );
