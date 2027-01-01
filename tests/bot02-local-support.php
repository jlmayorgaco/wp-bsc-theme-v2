<?php
/**
 * Arranque compartido de las pruebas BOT-02. Se incluye en el ámbito global, antes de WordPress.
 *
 * - solo CLI con `BSC_LOCAL_INTEGRATION=1`, entorno `local`, base de loopback y sitio bsc.local;
 * - correo y red bloqueados;
 * - la opción de Wompi se intercepta: las llaves instaladas no se leen ni se escriben.
 *
 * Cualquier requisito ausente termina con código 1.
 */

function bot02_abort( string $reason ): void {
	fwrite( STDERR, $reason . PHP_EOL );
	exit( 1 );
}

if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	bot02_abort( 'Local test opt-in required.' );
}

$bot02_wompi = array(
	'enabled'               => 'yes',
	'testmode'              => 'yes',
	'test_public_key'       => 'pub_test_bot02local',
	'test_private_key'      => 'prv_test_bot02local',
	'test_integrity_key'    => 'test_integrity_bot02local',
	'test_event_secret_key' => 'local-only-bot02-' . bin2hex( random_bytes( 12 ) ),
);

$bot02_local_db = static function (): void {
	if ( ! defined( 'DB_HOST' ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
		bot02_abort( 'Only a loopback database is allowed.' );
	}
	if ( 'local' !== wp_get_environment_type() ) {
		bot02_abort( 'Only a local environment is allowed.' );
	}
};

$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
// Corre con wp-config ya leído y antes de conectar a la base de datos.
$GLOBALS['wp_filter']['enable_wp_debug_mode_checks'][ PHP_INT_MAX ][] = array(
	'function'      => static function ( $enabled ) use ( $bot02_local_db ) {
		$bot02_local_db();
		return $enabled;
	},
	'accepted_args' => 1,
);
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'test_network_disabled', 'blocked' ), 'accepted_args' => 3 );
$GLOBALS['wp_filter']['pre_option_woocommerce_wompi_settings'][ PHP_INT_MAX ][] = array( 'function' => static fn() => $bot02_wompi, 'accepted_args' => 1 );
// Devolver el valor anterior impide que la configuración sintética llegue a la base.
$GLOBALS['wp_filter']['pre_update_option_woocommerce_wompi_settings'][ PHP_INT_MAX ][] = array( 'function' => static fn( $value, $old ) => $old, 'accepted_args' => 2 );

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'bsc.local';
require dirname( __DIR__, 4 ) . '/wp-load.php';
$bot02_local_db();
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	bot02_abort( 'Only bsc.local is allowed.' );
}
require_once ABSPATH . 'wp-admin/includes/user.php';

if ( ! class_exists( 'Wompi_Portal_Pagos_Main' ) || ! bsc_get_wompi_gateway() ) {
	bot02_abort( 'Wompi no disponible.' );
}

// El plugin y la pasarela pueden guardar copias en memoria: también quedan sintéticas.
$bot02_main_settings = Wompi_Portal_Pagos_Main::$settings;
Wompi_Portal_Pagos_Main::$settings = $bot02_wompi;
$bot02_gateway = bsc_get_wompi_gateway();
$bot02_gateway_original = array();
foreach ( array( 'enabled' => 'yes', 'public_key' => $bot02_wompi['test_public_key'], 'integrity_key' => $bot02_wompi['test_integrity_key'] ) as $bot02_property => $bot02_value ) {
	if ( isset( $bot02_gateway->{$bot02_property} ) ) {
		$bot02_gateway_original[ $bot02_property ] = $bot02_gateway->{$bot02_property};
		$bot02_gateway->{$bot02_property} = $bot02_value;
	}
}
if ( 'test' !== bsc_wompi_environment() ) {
	bot02_abort( 'Sandbox required.' );
}

/** Claves (hook y firma de argumentos) de los eventos de WP-Cron presentes. Se toma antes de crear datos. */
function bot02_cron_keys(): array {
	$keys = array();
	foreach ( _get_cron_array() ?: array() as $hooks ) {
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $signature => $event ) {
				$keys[ $hook . '|' . $signature ] = true;
			}
		}
	}
	return $keys;
}

/**
 * Retira solo eventos nuevos de la prueba: ausentes en `$before`, de un hook de pedido o pago y con un
 * pedido o transacción sintéticos como primer argumento. Devuelve cuántos de esos quedan.
 */
function bot02_unschedule_own_events( array $before, array $order_ids, array $transaction_ids = array() ): int {
	$order_hooks = array( 'bsc_order_email_job', 'bsc_expire_stock_reservation', 'bsc_wompi_check_order', 'bsc_nequi_recheck', 'bsc_ga4_deliver_order_event', 'bsc_meta_send_wompi_purchase', 'bsc_sale_backup_send', 'bsc_sync_showroom_customer' );
	if ( defined( 'BSC_REVIEW_REQUEST_HOOK' ) ) {
		$order_hooks[] = BSC_REVIEW_REQUEST_HOOK;
	}
	$own = static function () use ( $before, $order_ids, $transaction_ids, $order_hooks ): array {
		$found = array();
		foreach ( _get_cron_array() ?: array() as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				foreach ( $events as $signature => $event ) {
					$first = $event['args'][0] ?? null;
					$mine = 'bsc_wompi_retry_transaction' === $hook
						? is_string( $first ) && in_array( $first, $transaction_ids, true )
						: in_array( $hook, $order_hooks, true ) && is_numeric( $first ) && in_array( (int) $first, $order_ids, true );
					if ( $mine && ! isset( $before[ $hook . '|' . $signature ] ) ) {
						$found[] = array( $timestamp, $hook, $event['args'] );
					}
				}
			}
		}
		return $found;
	};
	foreach ( $own() as $event ) {
		wp_unschedule_event( ...$event );
	}
	return count( $own() );
}

/** Restaura las copias en memoria. La intercepción de la opción sigue hasta que termina el proceso. */
$bot02_restore_wompi = static function () use ( $bot02_gateway, $bot02_gateway_original, $bot02_main_settings ): void {
	foreach ( $bot02_gateway_original as $property => $value ) {
		$bot02_gateway->{$property} = $value;
	}
	Wompi_Portal_Pagos_Main::$settings = $bot02_main_settings;
};
