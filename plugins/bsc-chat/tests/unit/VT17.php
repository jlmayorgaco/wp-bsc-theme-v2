<?php
/**
 * VT17: atribución de la venta del chat a una sola campaña, retiro por reembolso y cuadre con ventas netas.
 * Datos sintéticos, sin WordPress, sin red ni proveedores.
 */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Domain/Analytics/EpisodePolicy.php';
require_once $root . '/src/Domain/Analytics/AttributionPolicy.php';
require_once $root . '/src/Application/Analytics/ChatAttribution.php';

use BSC\Chat\Application\Analytics\ChatAttribution;

$pass = 0;
$fail = 0;
function vt17_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) {
		++$pass;
		echo "PASS {$label}\n";
	} else {
		++$fail;
		echo "FAIL {$label}\n";
	}
}
function vt17_throws( callable $fn ): bool {
	try {
		$fn();
	} catch ( InvalidArgumentException ) {
		return true;
	}
	return false;
}

$ep = static fn( int $n ): string => sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
$ctwa = static fn( int $episode, string $ad, ?string $campaign, string $at, string $account = 'acct1' ): array => array(
	'episode_id'    => $GLOBALS['ep']( $episode ),
	'evidence'      => 'referral',
	'account_id'    => $account,
	'ad_id'         => $ad,
	'campaign_code' => $campaign,
	'occurred_at'   => $at,
);
$link = static fn( int $episode, string $campaign, string $at ): array => array(
	'episode_id'    => $GLOBALS['ep']( $episode ),
	'evidence'      => 'session',
	'account_id'    => null,
	'ad_id'         => null,
	'campaign_code' => $campaign,
	'occurred_at'   => $at,
);
$purchase = static fn( int $episode ): array => array(
	'id'      => $GLOBALS['ep']( $episode ),
	'purpose' => 'purchase',
);
$order = static fn( int $id, int $episode, string $paid_at = '2026-12-10 15:00:00.000000' ): array => array(
	'order_id'   => $id,
	'paid_at'    => $paid_at,
	'episode_id' => $GLOBALS['ep']( $episode ),
);

$rule = new ChatAttribution( array( 'acct1' ) );

// 0. Defecto reproducido: la regla solo-anuncio (BI04) deja sin atribuir una venta que llegó por enlace de campaña.
$legacy = ( new BSC\Chat\Domain\Analytics\AttributionPolicy( array( 'acct1' ) ) )->assign(
	$order( 1, 1 ),
	$purchase( 1 ),
	array( $link( 1, 'influencer-x', '2026-12-10 14:00:00.000000' ) + array( 'expires_at' => '2027-03-01 00:00:00.000000' ) )
);
vt17_check( 'defecto previo: enlace de campaña sin anuncio queda sin atribuir en last-ad-7d-v1', 'unattributed' === $legacy['outcome'] && null === $legacy['ad'] );

// 1. Prioridad: anuncio de clic a mensaje > enlace de campaña > orgánico.
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'anuncio de clic a mensaje acredita su campaña', 'ctwa' === $d['source'] && 'navidad' === $d['campaign'] && '111' === $d['ad_id'] );

$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-08 10:00:00.000000' ), $link( 1, 'influencer-x', '2026-12-10 14:00:00.000000' ) ) );
vt17_check( 'anuncio gana a enlace de campaña posterior y el enlace queda como asistencia', 'ctwa' === $d['source'] && 'navidad' === $d['campaign'] && 1 === $d['assists'] );

$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $link( 1, 'influencer-x', '2026-12-10 14:00:00.000000' ) ) );
vt17_check( 'enlace de campaña DEM-03 sin anuncio acredita el enlace', 'campaign_link' === $d['source'] && 'influencer-x' === $d['campaign'] && null === $d['ad_id'] );

$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array() );
vt17_check( 'episodio de compra sin toque es orgánico', 'organic' === $d['source'] && null === $d['campaign'] && 'no_campaign_touch' === $d['reason'] );

// 2. Último toque dentro del tipo ganador, con desempate estable.
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '222', 'rebajas', '2026-12-09 10:00:00.000000' ), $ctwa( 1, '111', 'navidad', '2026-12-07 10:00:00.000000' ) ) );
vt17_check( 'dos anuncios: gana el último', 'rebajas' === $d['campaign'] && 1 === $d['assists'] );
$tie = array( $ctwa( 1, '222', 'zeta', '2026-12-09 10:00:00.000000' ), $ctwa( 1, '111', 'alfa', '2026-12-09 10:00:00.000000' ) );
$d1  = $rule->decide( $order( 1, 1 ), $purchase( 1 ), $tie );
$d2  = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array_reverse( $tie ) );
vt17_check( 'empate de hora se resuelve por clave estable sin depender del orden', 'alfa' === $d1['campaign'] && $d1 === $d2 );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '333', null, '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'anuncio sin código de campaña se agrupa por anuncio', 'ad-333' === $d['campaign'] );

// 3. Ventana de siete días y toques posteriores al pago.
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-03 15:00:00.000000' ) ) );
vt17_check( 'toque exactamente a siete días cuenta', 'ctwa' === $d['source'] );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-03 14:59:59.999999' ) ) );
vt17_check( 'toque vencido no hereda crédito: orgánico con razón', 'organic' === $d['source'] && 'touch_out_of_window' === $d['reason'] );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-10 15:00:00.000001' ) ) );
vt17_check( 'toque posterior al pago no cuenta', 'organic' === $d['source'] );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-03 14:00:00.000000' ), $link( 1, 'influencer-x', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'anuncio vencido no tapa un enlace vigente', 'campaign_link' === $d['source'] && 'influencer-x' === $d['campaign'] );

// 4. Desconocido cuando no hay señal; nunca se adivina.
$d = $rule->decide( $order( 1, 1 ), null, array( $ctwa( 1, '111', 'navidad', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'sin episodio el origen es desconocido aunque haya toques', 'unknown' === $d['source'] && null === $d['campaign'] && 'episode_missing' === $d['reason'] );
$d = $rule->decide( $order( 1, 1 ), array( 'id' => $ep( 1 ), 'purpose' => 'service' ), array( $ctwa( 1, '111', 'navidad', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'episodio de servicio no acredita campaña', 'unknown' === $d['source'] && 'purpose' === $d['reason'] );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 2, '111', 'navidad', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'toque de otro episodio no se vincula', 'organic' === $d['source'] );
$d = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $ctwa( 1, '111', 'navidad', '2026-12-09 10:00:00.000000', 'ajena' ) ) );
vt17_check( 'anuncio de cuenta no autorizada no acredita', 'organic' === $d['source'] );
$bad = array( 'evidence' => 'label' ) + $ctwa( 1, '111', 'navidad', '2026-12-09 10:00:00.000000' );
$d   = $rule->decide( $order( 1, 1 ), $purchase( 1 ), array( $bad, $link( 1, 'https://x.example/?a=1', '2026-12-09 10:00:00.000000' ) ) );
vt17_check( 'etiqueta ambigua o campaña con URL se descartan', 'organic' === $d['source'] );
vt17_check( 'pedido sin episodio válido es error', vt17_throws( static fn() => $rule->decide( array( 'order_id' => 1, 'paid_at' => '2026-12-10 15:00:00.000000', 'episode_id' => 'x' ), null, array() ) ) );

// 5. Informe: tres chats, dos campañas sobre la misma persona, reembolso total y parcial, dos monedas, desconocido.
$cop    = static fn( int $id, int $episode, int $paid, int $refunded = 0, string $currency = 'COP' ): array => $order( $id, $episode ) + array(
	'currency'       => $currency,
	'paid_minor'     => $paid,
	'refunded_minor' => $refunded,
);
$orders = array(
	$cop( 101, 1, 12000000 ),            // Anuncio "navidad" y luego enlace "influencer-x": un crédito para navidad.
	$cop( 101, 1, 12000000 ),            // Reentrega del mismo pago: no duplica.
	$cop( 102, 2, 8000000, 8000000 ),    // Enlace "influencer-x" con reembolso total: crédito retirado.
	$cop( 103, 3, 5000000, 1000000 ),    // Orgánico con devolución parcial: neto 4.000.000.
	$cop( 104, 9, 3000000 ),             // Episodio perdido: desconocido.
	$cop( 105, 2, 2500, 0, 'USD' ),      // Segunda moneda en el mismo episodio de enlace.
);
$episodes = array(
	$ep( 1 ) => $purchase( 1 ),
	$ep( 2 ) => $purchase( 2 ),
	$ep( 3 ) => $purchase( 3 ),
);
$touches = array(
	array( 'ctwa_clid' => 'ARAkLmSYNTHETICCLID', 'phone' => '573001112233', 'fbclid' => 'IwAR0SYNTHETIC' ) + $ctwa( 1, '111', 'navidad', '2026-12-08 10:00:00.000000' ),
	$link( 1, 'influencer-x', '2026-12-09 10:00:00.000000' ),
	$link( 2, 'influencer-x', '2026-12-09 11:00:00.000000' ),
);
$report = $rule->report( $orders, $episodes, $touches );
$rows   = array();
foreach ( $report['rows'] as $row ) {
	$rows[ $row['source'] . '|' . (string) $row['campaign'] . '|' . $row['currency'] ] = $row['orders'] . ':' . $row['net_minor'];
}
vt17_check( 'filas por origen, campaña y moneda', array(
	'campaign_link|influencer-x|USD' => '1:2500',
	'ctwa|navidad|COP'               => '1:12000000',
	'organic||COP'                   => '1:4000000',
	'unknown||COP'                   => '1:3000000',
) === $rows );
$single = $rule->report( array( $orders[0], $orders[1] ), $episodes, $touches );
vt17_check( 'dos campañas sobre la misma persona dejan un solo crédito', 1 === count( $single['rows'] ) && 1 === $single['rows'][0]['orders'] && 12000000 === $single['rows'][0]['net_minor'] && 'navidad' === $single['rows'][0]['campaign'] );
vt17_check( 'reembolso total retira el crédito y queda contado aparte', ! isset( $rows['campaign_link|influencer-x|COP'] ) && 1 === $report['totals']['COP']['withdrawn'] );
vt17_check( 'monedas separadas, nunca sumadas', array( 'COP', 'USD' ) === array_keys( $report['totals'] ) && 2500 === $report['totals']['USD']['net_minor'] );

// Cuadre independiente: ventas netas por moneda calculadas aparte de la clase.
$expected = array();
$seen     = array();
foreach ( $orders as $o ) {
	if ( isset( $seen[ $o['order_id'] ] ) ) {
		continue;
	}
	$seen[ $o['order_id'] ] = true;
	$net                    = $o['paid_minor'] - $o['refunded_minor'];
	$expected[ $o['currency'] ]['net'] = ( $expected[ $o['currency'] ]['net'] ?? 0 ) + $net;
	$expected[ $o['currency'] ]['orders'] = ( $expected[ $o['currency'] ]['orders'] ?? 0 ) + ( $net > 0 ? 1 : 0 );
}
$sums = array();
foreach ( $report['rows'] as $row ) {
	$sums[ $row['currency'] ]['net']    = ( $sums[ $row['currency'] ]['net'] ?? 0 ) + $row['net_minor'];
	$sums[ $row['currency'] ]['orders'] = ( $sums[ $row['currency'] ]['orders'] ?? 0 ) + $row['orders'];
}
ksort( $sums );
vt17_check( 'informe por campaña cuadra con las ventas netas', $expected === $sums && $report['reconciled'] );
vt17_check( 'total COP: neto 19.000.000, cobrado 28.000.000, reembolsado 9.000.000', 19000000 === $report['totals']['COP']['net_minor'] && 28000000 === $report['totals']['COP']['paid_minor'] && 9000000 === $report['totals']['COP']['refunded_minor'] );

// 6. Determinismo y privacidad.
$shuffled = array_reverse( $orders );
vt17_check( 'mismo informe sin importar el orden de llegada', $report === $rule->report( $shuffled, $episodes, array_reverse( $touches ) ) );
$json = (string) json_encode( $report );
$leak = false;
foreach ( array( 'SYNTHETICCLID', '573001112233', 'IwAR0', $ep( 1 ), '"101"', 'order_id', 'episode', 'ctwa_clid', 'phone' ) as $needle ) {
	$leak = $leak || str_contains( $json, $needle );
}
vt17_check( 'el informe no lleva clics, teléfonos, pedidos ni episodios', ! $leak );
vt17_check( 'mismo pedido con datos distintos es error', vt17_throws( static fn() => $rule->report( array( $cop( 101, 1, 100 ), $cop( 101, 1, 200 ) ), $episodes, array() ) ) );
vt17_check( 'reembolso mayor que el cobro es error', vt17_throws( static fn() => $rule->report( array( $cop( 101, 1, 100, 101 ) ), $episodes, array() ) ) );
vt17_check( 'moneda inválida es error', vt17_throws( static fn() => $rule->report( array( $cop( 101, 1, 100, 0, 'cop' ) ), $episodes, array() ) ) );
vt17_check( 'ventana fuera de rango es error', vt17_throws( static fn() => new ChatAttribution( array( 'acct1' ), 0 ) ) );
vt17_check( 'método publicado en el informe', ChatAttribution::MODEL === $report['model'] && 7 === $report['window_days'] );

echo "VT17: {$pass} PASS, {$fail} FAIL\n";
exit( 0 === $fail ? 0 : 1 );
