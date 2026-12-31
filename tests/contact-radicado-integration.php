<?php
/**
 * #366: radicado de retracto, garantía y reclamo. Comprueba radicado único y estable, fecha y hora
 * de Bogotá, consulta solo para el titular, seguimiento de estados y que el aviso por correo
 * (capturado con pre_wp_mail, nunca enviado) dice lo mismo que la web. Solo datos sintéticos.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_mail_result'] = true;
$GLOBALS['bsc_mails']       = array();
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array(
	'function'      => static function ( $null, $atts ) {
		$GLOBALS['bsc_mails'][] = $atts;
		return $GLOBALS['bsc_mail_result'];
	},
	'accepted_args' => 2,
);
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
// Otro filtro local puede bloquear el correo con false en la misma prioridad: este va al final y decide.
add_filter( 'pre_wp_mail', static fn() => $GLOBALS['bsc_mail_result'], PHP_INT_MAX );
// Si algo llegara a PHPMailer, la prueba se corta antes de cualquier envío.
add_action( 'phpmailer_init', static function () { throw new RuntimeException( 'phpmailer alcanzado' ); }, PHP_INT_MIN );
add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'wp_die' ); }, PHP_INT_MAX );

$pass = 0;
$fail = 0;
function bsc_chk( bool $ok, string $label ): void {
	global $pass, $fail;
	if ( $ok ) { ++$pass; echo "PASS $label\n"; } else { ++$fail; echo "FAIL $label\n"; }
}
function bsc_submit( string $fn, array $post ): array {
	$_POST    = $post + array( 'nonce' => wp_create_nonce( 'bsc_ajax_action' ) );
	$_REQUEST = $_POST;
	ob_start();
	try { $fn(); } catch ( RuntimeException $e ) { /* wp_die tras el JSON */ }
	$json = json_decode( (string) ob_get_clean(), true );
	return is_array( $json ) ? $json : array( 'success' => null );
}
function bsc_reset_rl(): void {
	foreach ( array( 'contact', 'contact_status' ) as $scope ) { delete_transient( bsc_rate_limit_key( $scope ) ); }
}
function bsc_row( string $id ): array {
	foreach ( bsc_contact_get_messages() as $row ) { if ( $row['id'] === $id ) { return $row; } }
	return array();
}
function bsc_clean(): void {
	$rows = get_option( 'bsc_contact_messages', array() );
	$rows = array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn( $r ) => ! is_array( $r ) || false === strpos( (string) ( $r['email'] ?? '' ), '@example.invalid' ) ) );
	update_option( 'bsc_contact_messages', $rows, false );
}
function bsc_set_status( string $id, string $status ): bool {
	if ( ! bsc_form_data_lock() ) { return false; }
	try { return bsc_contact_update_status( $id, $status ); } finally { BSC_DB_Lock::release( 'form-data' ); }
}

require_once ABSPATH . 'wp-admin/includes/user.php';
$other_user = 0;
$before     = count( bsc_contact_get_messages() );
wp_set_current_user( 0 );
$_SERVER['REMOTE_ADDR'] = '203.0.113.66';
bsc_clean();

try {
	// WordPress en UTC durante la prueba: el radicado debe seguir en hora de Bogotá.
	add_filter( 'pre_option_timezone_string', static fn() => 'UTC' );
	add_filter( 'pre_option_gmt_offset', static fn() => '0' );
	$bogota = new DateTimeZone( 'America/Bogota' );

	$cases = array(
		'retracto' => 'qa-retracto@example.invalid',
		'garantia' => 'qa-garantia@example.invalid',
		'reclamo'  => 'qa-reclamo@example.invalid',
	);
	$types = bsc_contact_request_types();
	$refs  = array();
	$web   = array();
	foreach ( $cases as $type => $email ) {
		bsc_reset_rl();
		$GLOBALS['bsc_mails'] = array();
		$r    = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Prueba QA', 'bsc_email' => $email, 'bsc_type' => $type, 'bsc_message' => 'Solicitud sintética de prueba, sin datos reales.' ) );
		$ref  = (string) ( $r['data']['ref'] ?? '' );
		$row  = bsc_row( $ref );
		$mail = $GLOBALS['bsc_mails'][0] ?? array();
		$receipt = $row ? bsc_contact_receipt( $row ) : '-';
		$refs[ $type ] = $ref;
		$web[ $type ]  = (string) ( $r['data']['message'] ?? '' );

		bsc_chk( true === ( $r['success'] ?? null ) && wp_is_uuid( $ref, 4 ), "$type: radicado UUID v4 entregado" );
		bsc_chk( $row && $type === $row['type'] && 'new' === $row['status'] && true === $row['mail_sent'], "$type: guardado con su tipo, estado Recibido y aviso enviado" );
		$filed = $row ? DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $row['date'], $bogota ) : false;
		bsc_chk( $filed && abs( $filed->getTimestamp() - time() ) <= 120, "$type: fecha y hora en America/Bogota aunque WordPress esté en UTC" );
		bsc_chk( str_contains( $web[ $type ], $receipt ) && str_contains( $receipt, 'Tipo: ' . $types[ $type ] ) && str_contains( $receipt, '(hora de Colombia)' ), "$type: la web muestra radicado, tipo, fecha y hora" );
		bsc_chk( 1 === count( $GLOBALS['bsc_mails'] ) && str_starts_with( (string) ( $mail['message'] ?? '' ), $receipt . "\n" ), "$type: el correo abre con la misma constancia que la web" );
		bsc_chk( str_contains( (string) ( $mail['subject'] ?? '' ), $ref ) && str_contains( (string) ( $mail['subject'] ?? '' ), $types[ $type ] ) && ! str_contains( (string) ( $mail['subject'] ?? '' ), '&' ), "$type: asunto con radicado y tipo, sin entidades HTML" );
		$deadline = bsc_contact_request_deadline( $type );
		$in_web   = str_contains( $web[ $type ], 'Plazo:' );
		$in_mail  = str_contains( (string) ( $mail['message'] ?? '' ), 'Plazo:' );
		bsc_chk( $in_web === $in_mail && ( '' !== $deadline ) === $in_web && ( '' === $deadline || ( str_contains( $web[ $type ], $deadline ) && str_contains( $mail['message'], $deadline ) ) ), "$type: plazo igual en web y correo (" . ( $in_web ? 'publicado' : 'sin plazo publicado' ) . ')' );
	}
	bsc_chk( 3 === count( array_unique( array_filter( $refs ) ) ), 'Los tres radicados son distintos' );

	// El plazo de retracto repite el de la política publicada.
	ob_start();
	get_template_part( 'components/returns-policy' );
	$policy = wp_strip_all_tags( (string) ob_get_clean() );
	bsc_chk( str_contains( $policy, '15 días calendario' ) && str_contains( bsc_contact_request_deadline( 'retracto' ), '15 días calendario' ), 'Plazo de reintegro del radicado coincide con la política (15 días calendario)' );
	bsc_chk( '' === bsc_contact_request_deadline( 'garantia' ) && '' === bsc_contact_request_deadline( 'reclamo' ), 'Garantía y reclamo no prometen un plazo que la política no publica' );

	// Consulta del titular: mismo texto que la web, correo sin distinguir mayúsculas.
	bsc_reset_rl();
	$own = bsc_submit( 'bsc_contact_status', array( 'ref' => strtoupper( $refs['retracto'] ), 'email' => 'QA-Retracto@Example.invalid' ) );
	$receipt_retracto = bsc_contact_receipt( bsc_row( $refs['retracto'] ) );
	bsc_chk( true === ( $own['success'] ?? null ) && array( 'message' ) === array_keys( $own['data'] ) && $own['data']['message'] === 'Recibido. ' . $receipt_retracto, 'El titular consulta el estado con la misma constancia' );

	// Otro usuario o invitado sin el correo del titular no ve nada.
	$other_user = wp_insert_user( array( 'user_login' => 'qa366_' . wp_generate_password( 6, false ), 'user_email' => 'qa-366-otro@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ) );
	bsc_chk( is_int( $other_user ), 'Usuario sintético creado' );
	$denied = bsc_submit( 'bsc_contact_status', array( 'ref' => '00000000-0000-4000-8000-000000000000', 'email' => 'nadie@example.invalid' ) );
	wp_set_current_user( (int) $other_user );
	bsc_reset_rl();
	$as_other = bsc_submit( 'bsc_contact_status', array( 'ref' => $refs['retracto'], 'email' => 'qa-366-otro@example.invalid' ) );
	$no_mail  = bsc_submit( 'bsc_contact_status', array( 'ref' => $refs['retracto'] ) );
	wp_set_current_user( 0 );
	bsc_reset_rl();
	$cross = bsc_submit( 'bsc_contact_status', array( 'ref' => $refs['retracto'], 'email' => $cases['garantia'] ) );
	$ok_all = ! $as_other['success'] && ! $no_mail['success'] && ! $cross['success'];
	bsc_chk( $ok_all && $as_other['data'] === $denied['data'] && $cross['data'] === $denied['data'] && $no_mail['data'] === $denied['data'], 'Otro usuario, invitado con otro correo o sin correo: misma respuesta que un radicado inexistente' );
	bsc_chk( ! str_contains( wp_json_encode( array( $as_other, $no_mail, $cross ) ), $refs['retracto'] ), 'La respuesta negada no repite el radicado' );

	// Seguimiento: cada cambio queda con hora de Bogotá y es visible para el titular.
	bsc_chk( bsc_set_status( $refs['garantia'], 'in_progress' ), 'Cambio a En seguimiento aplicado por radicado' );
	bsc_reset_rl();
	$lookup = array( 'ref' => $refs['garantia'], 'email' => $cases['garantia'] );
	$r      = bsc_submit( 'bsc_contact_status', $lookup );
	$row    = bsc_row( $refs['garantia'] );
	bsc_chk( 1 === count( $row['history'] ) && 'new' === $row['history'][0]['from'] && 'in_progress' === $row['history'][0]['to'], 'Historial registra Recibido → En seguimiento' );
	$moved = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $row['history'][0]['at'], $bogota );
	bsc_chk( $moved && abs( $moved->getTimestamp() - time() ) <= 120, 'Hora del cambio en America/Bogota' );
	bsc_chk( str_starts_with( (string) $r['data']['message'], 'En seguimiento. ' . bsc_contact_receipt( $row ) . ' Último cambio de estado: ' . $row['history'][0]['at'] ), 'El titular ve el nuevo estado y la hora del cambio' );
	bsc_set_status( $refs['garantia'], 'in_progress' );
	bsc_set_status( $refs['garantia'], 'answered' );
	$row = bsc_row( $refs['garantia'] );
	bsc_chk( 2 === count( $row['history'] ) && 'answered' === $row['status'], 'Repetir el mismo estado no duplica el historial; Respondido queda segundo' );
	bsc_reset_rl();
	$r = bsc_submit( 'bsc_contact_status', $lookup );
	bsc_chk( str_starts_with( (string) $r['data']['message'], 'Respondido. ' ), 'El titular ve Respondido' );
	bsc_chk( str_contains( $web['garantia'], bsc_contact_receipt( $row ) ) && 'garantia' === $row['type'], 'Radicado, tipo y fecha no cambian con el seguimiento' );
	bsc_chk( 'new' === bsc_row( $refs['reclamo'] )['status'] && array() === bsc_row( $refs['reclamo'] )['history'], 'Las demás solicitudes no se tocan' );
	bsc_chk( ! bsc_set_status( '00000000-0000-4000-8000-000000000000', 'answered' ), 'Radicado inexistente no cambia nada' );

	// Fallo del aviso: la solicitud queda y el correo intentado lleva la misma constancia.
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = false;
	$GLOBALS['bsc_mails']       = array();
	$r   = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Prueba QA', 'bsc_email' => 'qa-tipo@example.invalid', 'bsc_type' => 'otro-tipo', 'bsc_message' => 'Tipo desconocido, sin datos reales.' ) );
	$row = bsc_row( (string) ( $r['data']['ref'] ?? '' ) );
	bsc_chk( $row && 'general' === $row['type'] && false === $row['mail_sent'], 'Tipo desconocido queda como Consulta general; fallo de correo no pierde la solicitud' );
	bsc_chk( $row && str_contains( (string) ( $GLOBALS['bsc_mails'][0]['message'] ?? '' ), bsc_contact_receipt( $row ) ) && str_contains( $r['data']['message'], bsc_contact_receipt( $row ) ), 'Aun con fallo, web y correo comparten constancia' );
	bsc_chk( 'general' === bsc_contact_normalize_message( array( 'id' => 'x', 'email' => 'a@example.invalid', 'message' => 'm' ) )['type'], 'Mensajes antiguos sin tipo se leen como Consulta general' );
} catch ( Throwable $e ) {
	bsc_chk( false, 'Excepción: ' . get_class( $e ) . ' ' . $e->getMessage() );
} finally {
	wp_set_current_user( 0 );
	bsc_reset_rl();
	bsc_clean();
	if ( $other_user && is_int( $other_user ) ) {
		wp_delete_user( $other_user );
	}
	$left = 0;
	foreach ( bsc_contact_get_messages() as $row ) { $left += false !== strpos( $row['email'], '@example.invalid' ) ? 1 : 0; }
	// Guardar aplica la retención normal; el total puede bajar pero nunca subir.
	$clean = 0 === $left && count( bsc_contact_get_messages() ) <= $before && ! get_user_by( 'email', 'qa-366-otro@example.invalid' );
	bsc_chk( $clean, 'Limpieza: sin filas ni usuario sintético' );
	echo "\nResumen: $pass PASS, $fail FAIL\n";
	exit( $fail ? 1 : 0 );
}
