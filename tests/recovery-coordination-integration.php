<?php
/**
 * SEG01 · Coordinación de recuperaciones y recompra contra el WordPress local.
 *
 * Datos sintéticos (correos `@example.invalid`, un pedido desechable sin productos), reloj controlado y bolsas de la
 * tienda en memoria. El correo y la red quedan bloqueados antes de cargar WordPress. Nada se envía.
 * Limpia el registro, el pedido y los filtros aunque falle. Solo imprime PASS/FAIL y conteos agregados.
 *
 * Uso: BSC_LOCAL_INTEGRATION=1 php tests/recovery-coordination-integration.php
 * (el modo `child` lo usa la propia prueba para las ejecuciones concurrentes).
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$seg01_child = 'child' === ( $argv[1] ?? '' );
if ( $seg01_child ) {
	// El proceso hijo carga este mismo tema, sea cual sea el activo.
	$seg01_theme = basename( dirname( __DIR__ ) );
	foreach ( array( 'pre_option_stylesheet', 'pre_option_template' ) as $seg01_hook ) {
		$GLOBALS['wp_filter'][ $seg01_hook ][10][] = array( 'function' => static fn() => $seg01_theme, 'accepted_args' => 1 );
	}
}
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked_in_test' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require_once dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
if ( ! function_exists( 'bsc_recovery_claim' ) ) {
	echo "FAIL El tema cargado no trae la coordinación\n";
	exit( 1 );
}
add_filter( 'bsc_recovery_coordination_enabled', static fn() => true === ( $GLOBALS['seg01_on'] ?? false ) );

// Ejecución concurrente: espera la misma marca de tiempo que sus hermanos, reserva el mismo objeto y, si gana, cierra.
if ( $seg01_child ) {
	$GLOBALS['seg01_on'] = true;
	$object  = (string) ( $argv[2] ?? '' );
	$start   = (float) ( $argv[3] ?? 0 );
	$subject = bsc_marketing_reminder_context( 'seg01-concurrent@example.invalid', 1000 );
	while ( microtime( true ) < $start ) {
		usleep( 2000 );
	}
	$claim = bsc_recovery_claim( $subject, $object, 'recovery', 0 === (int) ( $argv[4] ?? 0 ) % 2 ? 'email' : 'whatsapp', 0 === (int) ( $argv[4] ?? 0 ) % 2 ? 'store' : 'chat' );
	if ( 'won' === $claim['result'] ) {
		usleep( 150000 );
		bsc_recovery_finish( $claim, 'sent' );
	}
	echo 'RESULT ' . $claim['result'] . "\n";
	exit( 0 );
}

$passed = 0;
function seg01_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
	++$GLOBALS['passed'];
}

// Reloj controlado del registro.
$GLOBALS['seg01_now'] = 1798000000;
add_filter( 'bsc_recovery_now', static fn() => $GLOBALS['seg01_now'] );

// Bolsas de la tienda en memoria: nunca se leen ni se escriben las bolsas reales.
$GLOBALS['seg01_carts'] = array();
add_filter( 'pre_option_bsc_abandoned_carts', static fn() => $GLOBALS['seg01_carts'] );
add_filter(
	'pre_update_option_bsc_abandoned_carts',
	static function ( $next, $old ) {
		$GLOBALS['seg01_carts'] = $next;
		return $old;
	},
	10,
	2
);

// Envío simulado: cuenta los intentos que llegarían al transporte y no llama a wp_mail (el correo, además, está bloqueado).
$deliver = static function (): bool {
	++$GLOBALS['seg01_mails'];
	return true;
};
$GLOBALS['seg01_mails'] = 0;

$ledger_existed = false !== get_option( 'bsc_recovery_ledger', false );
$ledger_before  = get_option( 'bsc_recovery_ledger', null );
$switch_before  = get_option( 'bsc_recovery_coordination_enabled', null );
$order_id       = 0;
$exit           = 0;
$cancel_events  = array();
add_action(
	'bsc_recovery_followups_cancelled',
	static function ( $aliases, $reason, $count ) use ( &$cancel_events ) {
		$cancel_events[] = array( count( $aliases ), $reason, $count );
	},
	10,
	3
);

try {
	if ( $ledger_existed ) {
		throw new RuntimeException( 'FAIL El registro local ya tiene datos: la prueba no lo toca' );
	}
	$ana   = bsc_marketing_reminder_context( 'seg01-ana@example.invalid', $GLOBALS['seg01_now'] - 3600 );
	$bea   = bsc_marketing_reminder_context( 'seg01-bea@example.invalid', $GLOBALS['seg01_now'] - 3600 );
	$bag   = bsc_recovery_object( 'cart', 'seg01-bag', '2026-12-30 10:00:00' );
	$order = bsc_recovery_object( 'order', 990001 );

	// 1. Apagado de fábrica: nada cambia.
	$GLOBALS['seg01_on'] = false;
	seg01_check( null === $switch_before && ! bsc_recovery_coordination_enabled(), 'Interruptor apagado de fábrica' );
	$GLOBALS['seg01_on'] = 'yes' === get_option( 'bsc_recovery_coordination_enabled', 'no' );
	seg01_check( 'off' === bsc_recovery_claim( $ana, $bag, 'recovery', 'email' )['result'], 'Apagado: la reserva responde off y el llamador sigue como antes' );
	seg01_check( $ana === bsc_recovery_tag( $ana, $bag ), 'Apagado: el sujeto del recordatorio queda idéntico' );
	seg01_check( 'sent' === bsc_marketing_reminder_send( 'cart', bsc_recovery_tag( $ana, $bag ), $deliver ) && 1 === $GLOBALS['seg01_mails'], 'Apagado: el envío previo no cambia (simulado)' );
	seg01_check( false === get_option( 'bsc_recovery_ledger', false ), 'Apagado: no se escribe registro' );

	// 2. Encendido: una bolsa, una sola recuperación entre correo y WhatsApp, también en otra semana.
	$GLOBALS['seg01_on'] = true;
	$GLOBALS['seg01_mails'] = 0;
	$tagged = bsc_recovery_tag( $ana, $bag );
	seg01_check( $bag === ( $tagged['recovery_object'] ?? '' ), 'Encendido: el recordatorio lleva su objeto seudónimo' );
	seg01_check( 'sent' === bsc_marketing_reminder_send( 'cart', $tagged, $deliver ), 'Primer recordatorio de la bolsa por correo' );
	seg01_check( 'blocked' === bsc_marketing_reminder_send( 'cart', $tagged, $deliver ), 'Reintento del mismo correo: bloqueado' );
	seg01_check( 'sent' === bsc_recovery_claim( $ana, $bag, 'recovery', 'whatsapp', 'chat' )['result'], 'El chat no repite la bolsa ya recuperada' );
	$GLOBALS['seg01_now'] += 9 * DAY_IN_SECONDS;
	seg01_check( 'sent' === bsc_recovery_claim( $ana, $bag, 'recovery', 'whatsapp', 'chat' )['result'], 'Ni en otra semana: la clave es el objeto, no el período' );
	seg01_check( 1 === $GLOBALS['seg01_mails'], 'Exactamente un envío simulado para la bolsa' );

	// 3. La compuerta del chat recibe `aborted` cuando el registro niega: su reserva semanal se libera.
	$outcomes = array();
	$gate     = static fn() => true;
	$report   = static function ( $ref, $channel, $outcome ) use ( &$outcomes ) {
		$outcomes[] = $outcome;
	};
	add_filter( 'bsc_cart_reminder_allowed', $gate );
	add_action( 'bsc_cart_reminder_outcome', $report, 10, 3 );
	seg01_check( 'blocked' === bsc_marketing_reminder_send( 'cart', $tagged, $deliver ) && array( 'aborted' ) === $outcomes, 'Con compuerta: la negativa del registro libera la reserva del chat' );
	remove_filter( 'bsc_cart_reminder_allowed', $gate );
	remove_action( 'bsc_cart_reminder_outcome', $report, 10 );

	// 4. Interrupción: una ejecución que reservó y murió no deja repetir; pasa a conciliación.
	$order_b = bsc_recovery_object( 'order', 990002 );
	$dead    = bsc_recovery_claim( $bea, $order_b, 'recovery', 'email' );
	seg01_check( 'won' === $dead['result'], 'Ejecución que se interrumpe tras reservar' );
	seg01_check( 'taken' === bsc_recovery_claim( $bea, $order_b, 'recovery', 'whatsapp', 'chat' )['result'], 'Mientras sigue en curso, otro canal espera' );
	$GLOBALS['seg01_now'] += 16 * MINUTE_IN_SECONDS;
	seg01_check( 'reconcile' === bsc_recovery_claim( $bea, $order_b, 'recovery', 'email' )['result'], 'Sin cierre a los 15 minutos: conciliación, no reenvío' );
	seg01_check( 'not_held' === bsc_recovery_finish( $dead, 'sent' ), 'El proceso tardío ya no puede cerrar lo conciliado' );

	// 5. Fallo claro: se libera y un solo reintento gana.
	$order_c = bsc_recovery_object( 'order', 990003 );
	$fail    = bsc_recovery_claim( $bea, $order_c, 'recovery', 'email' );
	seg01_check( 'released' === bsc_recovery_finish( $fail, 'failed' ), 'Un fallo claro libera el objeto' );
	$retry = bsc_recovery_claim( $bea, $order_c, 'recovery', 'whatsapp', 'chat' );
	seg01_check( 'won' === $retry['result'] && 'sent' === bsc_recovery_finish( $retry, 'sent' ), 'El reintento gana una vez y queda enviado' );

	// 6. Recompra con una recuperación abierta (chat agendado o bolsa de la tienda): espera.
	$cami       = bsc_marketing_reminder_context( 'seg01-cami@example.invalid', $GLOBALS['seg01_now'] - 90 * DAY_IN_SECONDS );
	$quote      = bsc_recovery_object( 'quote', 'seg01-thread', 'q1', 1 );
	$repurchase = bsc_recovery_tag( $cami, bsc_recovery_object( 'repurchase', 990010 ) );
	seg01_check( 'opened' === bsc_recovery_open( $cami, $quote, 'chat' ) && 'exists' === bsc_recovery_open( $cami, $quote, 'chat' ), 'El chat registra su recuperación pendiente una sola vez' );
	$mails = $GLOBALS['seg01_mails'];
	seg01_check( 'suppressed' === bsc_marketing_reminder_send( 'repurchase', $repurchase, $deliver ) && $mails === $GLOBALS['seg01_mails'], 'Recompra por correo suprimida mientras la recuperación está abierta' );
	$facts = bsc_recovery_contact_facts( 'repurchase', bsc_recovery_aliases( $cami ) );
	seg01_check( true === $facts['recovery_open'], 'El chat ve la recuperación abierta antes de su recompra' );
	seg01_check( 'recovery_open' === bsc_recovery_claim( $cami, bsc_recovery_object( 'inactive', 990010 ), 'repurchase', 'whatsapp', 'chat' )['result'], 'Tampoco sale la reactivación por WhatsApp' );
	$sent = bsc_recovery_claim( $cami, $quote, 'recovery', 'whatsapp', 'chat' );
	bsc_recovery_finish( $sent, 'sent' );
	seg01_check( 'recovery_open' === bsc_recovery_claim( $cami, bsc_recovery_object( 'repurchase', 990010 ), 'repurchase', 'email' )['result'], 'Recién enviada la recuperación, la recompra sigue esperando' );
	$GLOBALS['seg01_now'] += 8 * DAY_IN_SECONDS;
	$late = bsc_recovery_claim( $cami, bsc_recovery_object( 'repurchase', 990010 ), 'repurchase', 'email' );
	seg01_check( 'won' === $late['result'], 'Pasada la vigencia del enlace, la recompra puede salir' );
	bsc_recovery_finish( $late, 'aborted' );

	$GLOBALS['seg01_carts'] = array(
		array(
			'cart_hash'     => 'seg01-store-bag',
			'customer_id'   => 0,
			'email'         => 'seg01-cami@example.invalid',
			'authorized_at' => current_time( 'mysql' ),
			'created_at'    => current_time( 'mysql' ),
			'updated_at'    => current_time( 'mysql' ),
			'items'         => array( array( 'product_id' => 1, 'quantity' => 1 ) ),
			'token'         => str_repeat( 'x', 32 ),
			'reminded_at'   => '',
			'converted_at'  => '',
		),
	);
	seg01_check( 'recovery_open' === bsc_recovery_claim( $cami, bsc_recovery_object( 'repurchase', 990010 ), 'repurchase', 'email' )['result'], 'Una bolsa pendiente en la tienda también frena la recompra' );

	// 7. Un pago en cualquier canal cancela lo pendiente de ambos lados, también en el mismo minuto.
	$quote2 = bsc_recovery_object( 'quote', 'seg01-thread', 'q2', 1 );
	bsc_recovery_open( $cami, $quote2, 'chat' );
	$inflight = bsc_recovery_claim( $cami, bsc_recovery_object( 'order', 990011 ), 'recovery', 'email' );
	$wc       = wc_create_order( array( 'customer_id' => 0 ) );
	$order_id = (int) $wc->get_id();
	$wc->set_billing_email( 'seg01-cami@example.invalid' );
	$wc->set_payment_method( 'bacs' );
	$wc->set_total( 50000 );
	$wc->save();
	$events = count( $cancel_events );
	$wc->payment_complete( 'seg01-sintetico' ); // Pago verificado: fija la fecha de pago y emite woocommerce_payment_complete.
	seg01_check( count( $cancel_events ) > $events && 'paid' === end( $cancel_events )[1], 'El pago verificado avisa a ambos lados (acción para el chat)' );
	seg01_check( 'cancelled' === bsc_recovery_claim( $cami, $quote2, 'recovery', 'whatsapp', 'chat' )['result'], 'El seguimiento pendiente del chat queda cancelado' );
	seg01_check( ! empty( $GLOBALS['seg01_carts'][0]['stopped_at'] ) && '' === $GLOBALS['seg01_carts'][0]['token'] && 'paid' === $GLOBALS['seg01_carts'][0]['stop_reason'], 'La bolsa pendiente de la tienda queda detenida y su enlace anulado' );
	seg01_check( 'cancelled' === bsc_recovery_finish( $inflight, 'failed' ), 'Un envío en curso que no salió termina cancelado, no disponible' );
	$changed = array_sum( array_column( array_slice( $cancel_events, $events ), 2 ) );
	bsc_recovery_on_paid( $order_id );
	seg01_check( 0 === end( $cancel_events )[2] && $changed > 0, 'Repetir el aviso de pago no cambia nada más' );

	// 8. Una baja en cualquier canal cancela; la evidencia de la baja no viaja.
	$dani  = bsc_marketing_reminder_context( 'seg01-dani@example.invalid', $GLOBALS['seg01_now'] );
	$quote3 = bsc_recovery_object( 'quote', 'seg01-thread', 'q3', 1 );
	bsc_recovery_open( $dani, $quote3, 'chat' );
	do_action( 'bsc_contact_withdrawn', array( 'email' => 'seg01-dani@example.invalid' ), 'whatsapp' );
	seg01_check( 'withdrawn' === end( $cancel_events )[1] && 'cancelled' === bsc_recovery_claim( $dani, $quote3, 'recovery', 'email' )['result'], 'La baja por WhatsApp cancela también el correo pendiente' );

	// 9. Bolsa recordada que se vuelve pedido: el pago fallido de esa compra no recibe un segundo aviso.
	$GLOBALS['seg01_carts'][] = array(
		'cart_hash'     => 'seg01-linked',
		'customer_id'   => 0,
		'email'         => 'seg01-eli@example.invalid',
		'authorized_at' => current_time( 'mysql' ),
		'created_at'    => '2026-12-30 09:00:00',
		'updated_at'    => current_time( 'mysql' ),
		'reminded_at'   => current_time( 'mysql' ),
		'order_id'      => 990020,
		'checkout_at'   => current_time( 'mysql' ),
		'stopped_at'    => current_time( 'mysql' ),
	);
	bsc_recovery_on_order_processed( 990020 );
	$eli = bsc_marketing_reminder_context( 'seg01-eli@example.invalid', $GLOBALS['seg01_now'] );
	seg01_check( 'sent' === bsc_recovery_claim( $eli, bsc_recovery_object( 'order', 990020 ), 'recovery', 'email' )['result'], 'El recordatorio de pago fallido no repite la bolsa ya recordada' );
	$facts = bsc_recovery_contact_facts( 'cart', bsc_recovery_aliases( $eli ), 990020 );
	seg01_check( true === $facts['object_sent'] && false === $facts['recovery_open'], 'El chat ve ese pedido como ya recuperado' );

	// 10. Ejecuciones concurrentes reales: cinco procesos, un solo ganador.
	$object = bsc_recovery_object( 'order', 990030 );
	$start  = microtime( true ) + 8;
	$procs  = array();
	$ini    = php_ini_loaded_file();
	for ( $i = 0; $i < 5; $i++ ) {
		$cmd = array( PHP_BINARY );
		if ( is_string( $ini ) && '' !== $ini ) {
			array_push( $cmd, '-c', $ini );
		}
		array_push( $cmd, __FILE__, 'child', $object, sprintf( '%.3F', $start ), (string) $i );
		$pipes     = array();
		$procs[ $i ] = array( proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ), $pipes );
	}
	$results = array();
	foreach ( $procs as list( $proc, $pipes ) ) {
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $proc );
		$results[] = preg_match( '/^RESULT ([a-z_]+)$/m', (string) $out, $m ) ? $m[1] : 'none';
	}
	$tally = array_count_values( $results );
	ksort( $tally );
	echo 'INFO concurrentes: ' . wp_json_encode( $tally ) . PHP_EOL;
	seg01_check( 1 === ( $tally['won'] ?? 0 ) && 5 === array_sum( array_intersect_key( $tally, array_flip( array( 'won', 'taken', 'sent' ) ) ) ), 'Cinco ejecuciones concurrentes: exactamente un ganador, ninguna duplica' );

	// 11. Rastro agregado, sin datos personales ni claves.
	$trace = bsc_recovery_trace();
	$json  = (string) wp_json_encode( $trace );
	echo 'INFO rastro: ' . $json . PHP_EOL;
	seg01_check( ! preg_match( '/@|[0-9a-f]{32}/', $json ) && isset( $trace['recovery.sent'], $trace['recovery.cancelled'], $trace['recovery.reconcile'] ), 'El rastro es trazable y agregado, sin correos ni claves' );
	$stored = (string) wp_json_encode( get_option( 'bsc_recovery_ledger' ) );
	seg01_check( ! str_contains( $stored, '@' ) && ! preg_match( '/(?<![0-9a-f])9900\\d\\d(?![0-9a-f])/', $stored ), 'El registro guardado no contiene correos ni números de pedido' );

	// 12. Apagar conserva las claves de deduplicación para cuando se vuelva a encender.
	$GLOBALS['seg01_on'] = false;
	$kept = count( (array) get_option( 'bsc_recovery_ledger', array() ) );
	seg01_check( 'off' === bsc_recovery_claim( $ana, $bag, 'recovery', 'email' )['result'] && $kept > 0, 'Apagado de nuevo: sin efecto y con el registro conservado' );
	$GLOBALS['seg01_on'] = true;
	seg01_check( 'sent' === bsc_recovery_claim( $ana, $bag, 'recovery', 'email' )['result'], 'Al volver a encender, la bolsa sigue recuperada' );
	echo "SEG01 integración OK ({$passed} comprobaciones)\n";
} catch ( Throwable $error ) {
	echo ( str_starts_with( $error->getMessage(), 'FAIL' ) ? $error->getMessage() : 'FAIL excepción ' . get_class( $error ) . ': ' . $error->getMessage() ) . PHP_EOL;
	$exit = 1;
} finally {
	if ( $order_id > 0 ) {
		$created = wc_get_order( $order_id );
		if ( $created ) {
			$created->delete( true );
		}
	}
	if ( ! $ledger_existed ) {
		delete_option( 'bsc_recovery_ledger' );
	} elseif ( null !== $ledger_before ) {
		update_option( 'bsc_recovery_ledger', $ledger_before, false );
	}
	if ( null === $switch_before ) {
		delete_option( 'bsc_recovery_coordination_enabled' );
	}
	echo 'CLEANUP ' . ( false === get_option( 'bsc_recovery_ledger', false ) && ( $order_id < 1 || ! wc_get_order( $order_id ) ) ? 'ok' : 'pendiente' ) . PHP_EOL;
}
exit( $exit );
