<?php
/**
 * AUT-01: puerta única de contacto contra el WordPress local. Contactos ficticios (@example.invalid) sin cuenta,
 * evidencia sintética por filtro, correo y red bloqueados. Restaura las opciones de la puerta al final.
 * Uso: BSC_LOCAL_INTEGRATION=1 php tests/contact-permission-integration.php
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );

$mails = 0;
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array(
	'function'      => static function () use ( &$mails ) {
		++$mails;
		return true;
	},
	'accepted_args' => 1,
);
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array(
	'function'      => static fn() => new WP_Error( 'blocked' ),
	'accepted_args' => 1,
);
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}

$ok  = 0;
$bad = 0;
$c   = static function ( bool $r, string $d ) use ( &$ok, &$bad ): void {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? ++$ok : ++$bad;
};

$keys  = array( 'bsc_contact_gate_log', 'bsc_contact_gate_ledger', 'bsc_contact_gate_paused', 'bsc_contact_gate_max_per_window', 'bsc_contact_gate_window_days' );
$saved = array();
foreach ( $keys as $key ) {
	$saved[ $key ] = get_option( $key, null );
}

try {
	foreach ( $keys as $key ) {
		delete_option( $key );
	}
	$now = time();
	add_filter( 'bsc_contact_gate_now', static fn() => $now );
	$tag     = strtolower( wp_generate_password( 6, false ) );
	$contact = static fn( string $name ): array => array( 'user_id' => 0, 'email' => "aut01-{$name}-{$tag}@example.invalid" );
	$why     = static fn( array $d ): string => ( $d['allowed'] ? 'allow:' : 'deny:' ) . $d['reason'];

	// Por defecto: sin fuente, no contactar; y la decisión queda registrada.
	$ana = $contact( 'ana' );
	$c( ! has_filter( 'bsc_contact_gate_facts' ), 'Sin configuración no hay fuente de permisos enganchada.' );
	$c( 'deny:no_source' === $why( bsc_contact_gate_plan( $ana, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Por defecto la planificación niega.' );
	$c( 'deny:no_source' === $why( bsc_contact_gate_confirm( $ana, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Por defecto la confirmación niega.' );
	$c( 2 === count( get_option( 'bsc_contact_gate_log', array() ) ), 'Las dos decisiones quedan en el registro.' );

	// Fuente sintética en memoria, por correo ficticio.
	$db = array();
	add_filter(
		'bsc_contact_gate_facts',
		static function ( $value, array $identity, string $channel, string $purpose ) use ( &$db ) {
			$row = $db[ $identity['email'] ] ?? null;
			if ( null === $row ) {
				return $value;
			}
			$consent = $row['consent'][ $channel . ':' . $purpose ] ?? null;
			return array( 'consent' => $consent ) + $row;
		},
		10,
		5
	);
	$grant = static fn( string $channel, string $purpose, string $source = 'fuente_ficticia' ): array => array( $channel . ':' . $purpose => compact( 'channel', 'purpose', 'source' ) + array( 'granted_at' => $now - 10 * DAY_IN_SECONDS ) );
	$put   = static function ( array $who, array $consent, array $over = array() ) use ( &$db ): void {
		$db[ $who['email'] ] = $over + array( 'consent' => $consent, 'withdrawn_at' => 0, 'paid_after_origin' => false, 'issue_open' => false );
	};

	$put( $ana, $grant( 'email', 'commercial' ) );
	$c( 'deny:no_proof' === $why( bsc_contact_gate_plan( $ana, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Con fuente pero sin lista de fuentes verificables se niega.' );
	add_filter( 'bsc_contact_gate_sources', static fn() => array( 'fuente_ficticia' ) );

	// Alta.
	$c( 'allow:allowed' === $why( bsc_contact_gate_plan( $ana, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Alta: la planificación permite.' );
	$c( array() === get_option( 'bsc_contact_gate_ledger', array() ), 'Planificar no consume el cupo.' );
	$dry = bsc_contact_gate_confirm( $ana, 'email', 'cart', $now - DAY_IN_SECONDS, true );
	$c( 'allow:allowed' === $why( $dry ) && '' === $dry['token'] && array() === get_option( 'bsc_contact_gate_ledger', array() ), 'Prueba sin salida decide sin reservar cupo.' );
	$sent = bsc_contact_gate_confirm( $ana, 'email', 'cart', $now - DAY_IN_SECONDS );
	$c( 'allow:allowed' === $why( $sent ) && 16 === strlen( $sent['token'] ), 'Alta: la confirmación permite y reserva.' );

	// Dos automatizaciones en conflicto: ambas planifican, solo una confirma.
	$put( $ana, $grant( 'email', 'commercial' ) + $grant( 'whatsapp', 'commercial' ) );
	$c( 'deny:frequency_limit' === $why( bsc_contact_gate_confirm( $ana, 'whatsapp', 'repurchase', $now - DAY_IN_SECONDS ) ), 'Otra automatización y otro canal para la misma persona ceden.' );
	$c( bsc_contact_gate_release( $ana, $sent['token'] ), 'Un fallo inequívoco devuelve el cupo.' );
	$eva = $contact( 'eva' );
	$put( $eva, $grant( 'email', 'commercial' ) );
	$p1 = bsc_contact_gate_plan( $eva, 'email', 'repurchase', $now - DAY_IN_SECONDS );
	$p2 = bsc_contact_gate_plan( $eva, 'email', 'inactive', $now - DAY_IN_SECONDS );
	$s1 = bsc_contact_gate_confirm( $eva, 'email', 'repurchase', $now - DAY_IN_SECONDS );
	$s2 = bsc_contact_gate_confirm( $eva, 'email', 'inactive', $now - DAY_IN_SECONDS );
	$c( $p1['allowed'] && $p2['allowed'], 'Conflicto: las dos automatizaciones planifican.' );
	$c( 1 === (int) $s1['allowed'] + (int) $s2['allowed'] && 'frequency_limit' === $s2['reason'], 'Conflicto: un solo contacto permitido.' );
	$c( 1 === count( get_option( 'bsc_contact_gate_ledger', array() )[ bsc_contact_gate_person( $eva ) ] ?? array() ), 'Conflicto: un solo cupo reservado.' );

	// Falta de prueba.
	$leo = $contact( 'leo' );
	$put( $leo, array() );
	$c( 'deny:no_proof' === $why( bsc_contact_gate_confirm( $leo, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Falta de prueba: no se contacta.' );
	$put( $leo, $grant( 'email', 'commercial', 'casilla_facturacion' ) );
	$c( 'deny:no_proof' === $why( bsc_contact_gate_confirm( $leo, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Fuente no verificable: no se contacta.' );

	// Baja entre planificación y envío.
	$sol = $contact( 'sol' );
	$put( $sol, $grant( 'email', 'commercial' ) );
	$plan = bsc_contact_gate_plan( $sol, 'email', 'repurchase', $now - DAY_IN_SECONDS );
	$put( $sol, $grant( 'email', 'commercial' ), array( 'withdrawn_at' => $now - 30 ) );
	$send = bsc_contact_gate_confirm( $sol, 'email', 'repurchase', $now - DAY_IN_SECONDS );
	$c( $plan['allowed'] && 'deny:withdrawn' === $why( $send ), 'Baja entre planificación y envío: gana la baja.' );

	// Pedido pagado e incidencia abierta.
	$max = $contact( 'max' );
	$put( $max, $grant( 'email', 'commercial' ) + $grant( 'email', 'followup' ), array( 'paid_after_origin' => true ) );
	$c( 'deny:paid_order' === $why( bsc_contact_gate_confirm( $max, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Pedido pagado: se suprime el recordatorio de carrito.' );
	$c( 'deny:paid_order' === $why( bsc_contact_gate_confirm( $max, 'email', 'payment_reminder', $now - DAY_IN_SECONDS ) ), 'Pedido pagado: se suprime el recordatorio de pago.' );
	$put( $max, $grant( 'email', 'commercial' ), array( 'issue_open' => true ) );
	$c( 'deny:issue_open' === $why( bsc_contact_gate_confirm( $max, 'email', 'repurchase', $now - DAY_IN_SECONDS ) ), 'Incidencia abierta: se suprime la recompra.' );

	// Fuente que falla.
	$err = $contact( 'err' );
	add_filter(
		'bsc_contact_gate_facts',
		static function ( $value, array $identity ) use ( $err ) {
			if ( $identity['email'] === $err['email'] ) {
				throw new RuntimeException( 'fuente caída' );
			}
			return $value;
		},
		20,
		2
	);
	$c( 'deny:no_source' === $why( bsc_contact_gate_confirm( $err, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Una fuente que falla niega.' );

	// Pausa general.
	$ivo = $contact( 'ivo' );
	$put( $ivo, $grant( 'email', 'commercial' ) );
	update_option( 'bsc_contact_gate_paused', '1', false );
	$c( 'deny:paused' === $why( bsc_contact_gate_confirm( $ivo, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Pausa general: niega con permiso vigente.' );
	$c( 'allow:operational' === $why( bsc_contact_gate_confirm( $ivo, 'email', 'order_update', $now ) ), 'Pausa general: el mensaje operativo sigue.' );
	delete_option( 'bsc_contact_gate_paused' );
	$c( 'allow:allowed' === $why( bsc_contact_gate_confirm( $ivo, 'email', 'cart', $now - DAY_IN_SECONDS ) ), 'Sin pausa vuelve a permitir.' );

	// Registro sin datos personales.
	$log  = get_option( 'bsc_contact_gate_log', array() );
	$json = (string) wp_json_encode( $log );
	$c( count( $log ) >= 20 && ! str_contains( $json, 'example.invalid' ) && ! str_contains( $json, 'aut01-' ), 'El registro tiene cada decisión y ningún correo.' );
	$c( array() === array_diff( array_unique( array_column( $log, 'stage' ) ), array( 'plan', 'send', 'dry_run' ) ) && in_array( 'dry_run', array_column( $log, 'stage' ), true ), 'El registro distingue planificación, envío y prueba sin salida.' );
	$c( array() === array_filter( array_column( $log, 'person' ), static fn( $p ): bool => 1 !== preg_match( '/^[0-9a-f]{16}$/D', (string) $p ) ), 'La persona queda como clave seudónima abreviada.' );
	$reasons = array_unique( array_column( $log, 'reason' ) );
	sort( $reasons );
	echo 'Motivos registrados: ' . implode( ', ', $reasons ) . PHP_EOL;
	$c( 0 === $mails, 'Ningún correo intentó salir.' );
} finally {
	foreach ( $saved as $key => $value ) {
		null === $value ? delete_option( $key ) : update_option( $key, $value, false );
	}
}
$c( null === get_option( 'bsc_contact_gate_ledger', null ) && null === get_option( 'bsc_contact_gate_log', null ), 'Opciones de la puerta restauradas.' );

echo PHP_EOL . "Resultado: {$ok} PASS, {$bad} FAIL" . PHP_EOL;
exit( $bad > 0 ? 1 : 0 );
