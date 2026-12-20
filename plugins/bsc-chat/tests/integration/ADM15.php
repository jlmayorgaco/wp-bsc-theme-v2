<?php
/**
 * Datos del calendario de campañas en el arranque de la aplicación (ADM15).
 *
 * `App::calendar_data()` entrega las fechas comerciales y los festivos del año en curso y el siguiente solo a quien puede
 * configurar, sin servicios ni base de datos. Comprueba el permiso, la forma, que las fechas móviles caen donde deben, que los
 * festivos y las fechas pendientes llegan, que nada de lo entregado parece un secreto y que el texto propuesto lleva la baja.
 * La suite corre en orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\App;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ) use ( $module ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			$file = $module . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$GLOBALS['adm15'] = array( 'caps' => array() );
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['adm15']['caps'], true );
}
function adm15_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'ADM15: ' . $message );
	}
}

/** @return array<string,callable> */
function adm15_scenarios(): array {
	return array(
		'sin permiso de configurar no entrega nada' => static function (): void {
			foreach ( array( array(), array( 'bsc_chat_read' ), array( 'bsc_chat_followup', 'bsc_chat_read' ) ) as $caps ) {
				$GLOBALS['adm15']['caps'] = $caps;
				$data                     = App::calendar_data();
				adm15_check( false === $data['available'] && 'forbidden' === $data['reason'], 'Sin configurar no hay calendario.' );
				adm15_check( array() === $data['dates'] && array() === $data['holidays'] && array() === $data['years'], 'Ninguna fecha sin permiso.' );
			}
		},
		'quien configura recibe dos años de fechas y festivos' => static function (): void {
			$GLOBALS['adm15']['caps'] = array( 'bsc_chat_configure' );
			$data                     = App::calendar_data();
			adm15_check( true === $data['available'] && 'ok' === $data['reason'], 'Disponible: ' . $data['reason'] );
			$year = (int) ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Bogota' ) ) )->format( 'Y' );
			adm15_check( array( $year, $year + 1 ) === $data['years'], 'Año en curso y siguiente.' );
			$keys = array_column( $data['dates'], 'key' );
			adm15_check( 18 === count( $data['dates'] ) && in_array( 'dia_madre', $keys, true ) && in_array( 'navidad', $keys, true ), 'Nueve fechas con regla por año: ' . count( $data['dates'] ) );
			adm15_check( count( $data['holidays'] ) >= 34, 'Los festivos de ambos años: ' . count( $data['holidays'] ) );
			adm15_check( in_array( 'dia_sin_iva', array_column( $data['pending'], 'key' ), true ), 'Las fechas pendientes llegan con su motivo.' );
			foreach ( $data['pending'] as $pending ) {
				adm15_check( '' !== $pending['reason'], 'Cada pendiente trae motivo.' );
			}
		},
		'las fechas móviles caen donde deben y cada una trae su anticipación y su texto con baja' => static function (): void {
			$GLOBALS['adm15']['caps'] = array( 'bsc_chat_configure' );
			foreach ( App::calendar_data()['dates'] as $date ) {
				$day = new DateTimeImmutable( $date['date'], new DateTimeZone( 'America/Bogota' ) );
				if ( 'dia_madre' === $date['key'] ) {
					adm15_check( '7' === $day->format( 'N' ) && '05' === $day->format( 'm' ) && (int) $day->format( 'j' ) >= 8 && (int) $day->format( 'j' ) <= 14, 'Día de la Madre, segundo domingo de mayo: ' . $date['date'] );
				}
				if ( 'black_friday' === $date['key'] ) {
					adm15_check( '5' === $day->format( 'N' ) && '11' === $day->format( 'm' ), 'Black Friday cae en viernes de noviembre.' );
				}
				adm15_check( $date['prepare_from'] < $date['date'] && $date['send_day'] <= $date['date'], 'Preparar y enviar antes de la fecha: ' . $date['key'] );
				adm15_check( $date['lead_days'] >= 1 && $date['lead_days'] <= 60, 'Anticipación válida.' );
				adm15_check( 1 === preg_match( '/\bBAJA\b/', $date['body'] ) && ! str_contains( $date['body'], '{name}' ), 'El texto incluye BAJA y el nombre ya está puesto.' );
				adm15_check( is_array( $date['segment'] ) && isset( $date['segment']['kind'], $date['segment']['days'] ), 'Segmento propuesto.' );
			}
		},
		'nada de lo entregado parece un secreto ni una persona' => static function (): void {
			$GLOBALS['adm15']['caps'] = array( 'bsc_chat_configure' );
			$json                     = (string) json_encode( App::calendar_data() );
			adm15_check( 1 !== preg_match( '/secret|password|token|apikey|api_key|private|@|\+57/i', $json ), 'Sin claves ni datos personales.' );
		},
	);
}

try {
	$scenarios = adm15_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "ADM15 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
