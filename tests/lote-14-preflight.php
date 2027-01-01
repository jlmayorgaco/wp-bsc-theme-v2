<?php
/**
 * Lote 14: evalúa una salida guardada de `wp bsc-chat preflight` con los criterios de `--check` del propio comando.
 *
 * No copia las condiciones: carga `Admin\InstallCommand` real y le entrega el diagnóstico del archivo por un `Module` y un
 * `WP_CLI` mínimos. Proceso aparte para que esos nombres no choquen con los reales. Solo lee; no abre red.
 *
 * Uso interno de `tests/lote-14-ensayo.php`: php tests/lote-14-preflight.php <preflight.json>
 * Salida 0 si `--check` pasaría, 1 si no, 2 si el archivo no sirve.
 */

declare(strict_types=1);

namespace BSC\Chat {
	if ( 'cli' !== \PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || \defined( 'ABSPATH' ) ) {
		exit( 2 );
	}

	/** Devuelve el diagnóstico guardado con la forma que lee el comando. */
	final class Module {
		/** @var array<string,mixed> */
		public static array $diagnostico = array();

		public static function integration_status(): array {
			$status = self::$diagnostico;
			unset( $status['service_ok'] );
			return $status;
		}

		public static function health( bool $fresh = false ): array {
			$ok = true === ( self::$diagnostico['service_ok'] ?? null );
			return array(
				'schema' => array( 'ready' => $ok, 'pending' => array() ),
				'key'    => array( 'state' => 'ok' ),
				'config' => array( 'problems' => array() ),
				'queue'  => array(
					'scheduler'      => true,
					'watchdog'       => 'scheduled',
					'readable'       => true,
					'late'           => false,
					'oldest_due_s'   => 0,
					'uncertain_jobs' => 0,
					'failed_jobs'    => 0,
				),
			);
		}
	}
}

namespace {
	/** Lo mínimo que usa `preflight()`. */
	final class WP_CLI {
		public static function line( string $text ): void {}

		public static function error( string $text ): void {
			exit( 1 );
		}
	}

	function wp_json_encode( mixed $value ): string|false {
		return json_encode( $value );
	}

	$archivo = $argv[1] ?? '';
	// Mismo límite y mismo recorte de BOM que `l14_json` en el ensayo.
	$texto = is_file( $archivo ) ? file_get_contents( $archivo, false, null, 0, 1048576 ) : false;
	$datos = false === $texto ? null : json_decode( ltrim( $texto, "\xEF\xBB\xBF" ), true );
	if ( ! is_array( $datos ) ) {
		exit( 2 );
	}
	define( 'ABSPATH', '/sintetico/' );
	require dirname( __DIR__ ) . '/plugins/bsc-chat/src/Admin/InstallCommand.php';
	\BSC\Chat\Module::$diagnostico = $datos;
	( new \BSC\Chat\Admin\InstallCommand() )->preflight( array(), array( 'check' => true ) );
	exit( 0 );
}
