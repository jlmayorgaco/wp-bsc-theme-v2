<?php
/**
 * DAT01: reaplica las bajas del registro externo después de restaurar una copia de la base.
 *
 * Uso, con el módulo encendido y antes de atender solicitudes de privacidad:
 *
 *     wp --user=<administradora> eval-file wp-content/themes/<tema>/plugins/bsc-chat/ops/reapply-erasures.php
 *
 * Recorre los mismos borradores de WordPress del chat con un correo que no pertenece a nadie, así que no borra nada nuevo:
 * solo ejecuta las bajas anotadas que la copia no tenía. Después comprueba con los exportadores que no queda ninguna
 * pendiente. Repetirlo no cambia nada. No imprime datos personales.
 *
 * Muestra los avisos de los borradores, entre ellos cuántos eventos no se pudieron leer.
 *
 * Devuelve el número de borradores recorridos. Un fallo lanza una excepción con un código fijo. Vive en el plugin y no en
 * `tools/` porque el despliegue elimina `tools/` en producción.
 *
 * Sin `declare(strict_types=1)`: `wp eval-file` evalúa el contenido del archivo y esa declaración termina en error fatal.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

return ( static function (): int {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_privacy_options' ) ) {
		throw new RuntimeException( 'privacy_forbidden: ejecutar con --user=<administradora>' );
	}
	if ( ! defined( 'BSC_CHAT_ERASURE_REGISTER' ) ) {
		throw new RuntimeException( 'privacy_register_unconfigured: definir BSC_CHAT_ERASURE_REGISTER' );
	}
	if ( ! class_exists( \BSC\Chat\Module::class, false ) ) {
		throw new RuntimeException( 'module_unavailable: el chat no está cargado' );
	}
	$email = 'reaplicar-bajas@example.invalid';
	$mine  = static fn( array $tools ): array => array_filter( $tools, static fn( string $key ): bool => str_starts_with( $key, 'bsc-chat' ), ARRAY_FILTER_USE_KEY );

	$erasers = $mine( \BSC\Chat\Module::privacy_erasers( array() ) );
	if ( array() === $erasers ) {
		throw new RuntimeException( 'module_off: con el chat apagado no se registran borradores; encenderlo y repetir' );
	}
	$notes = array();
	foreach ( $erasers as $eraser ) {
		$page = 1;
		do {
			$result = call_user_func( $eraser['callback'], $email, $page );
			$notes  = array_merge( $notes, (array) ( $result['messages'] ?? array() ) );
		} while ( empty( $result['done'] ) && ++$page <= 100 );
		if ( empty( $result['done'] ) ) {
			throw new RuntimeException( 'privacy_reapply_incomplete: repetir la ejecución' );
		}
	}
	// Los exportadores se niegan a leer mientras quede una baja sin aplicar.
	foreach ( $mine( \BSC\Chat\Module::privacy_exporters( array() ) ) as $exporter ) {
		call_user_func( $exporter['callback'], $email, 1 );
	}
	// Textos fijos de los borradores, sin datos personales.
	foreach ( array_unique( $notes ) as $note ) {
		echo $note . PHP_EOL;
	}
	echo 'Bajas del registro reaplicadas; no queda ninguna pendiente.' . PHP_EOL;
	return count( $erasers );
} )();
