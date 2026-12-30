<?php
/** BI-04: goal panel inside WordPress with synthetic orders and option filters. Writes nothing. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
bsc_business_load();
foreach ( array( 'access-page', 'admin-menu' ) as $adm ) {
	if ( ! function_exists( 'bsc_current_user_has_bsc_page_access' ) || ! function_exists( 'bsc_dashboard_user_can_view_financials' ) ) {
		require_once dirname( __DIR__ ) . '/admin/bsc-' . $adm . '.php';
	}
}
foreach ( array( 'admin', 'finance-admin', 'goal-admin' ) as $part ) {
	require_once dirname( __DIR__ ) . '/plugins/bsc-business/' . $part . '.php';
}

// The Wompi flag comes from the payment gateway of the in-memory order.
$until = current_datetime()->setTime( 0, 0 );
$day = $until->modify( '-1 day' )->format( 'Y-m-d' );
foreach ( array( 'wompi' => true, 'cod' => false ) as $gateway => $expected ) {
	$o = new WC_Order();
	$o->set_payment_method( $gateway );
	$o->set_total( 100 );
	$engine = new BSC_Business_Economics( $until, array(), array() );
	$engine->payment( $o, $day, 'web', 0.0 );
	$rows = $engine->finish( array(), 0 )['orders'];
	$c( 1 === count( $rows ) && reset( $rows )['wompi'] === $expected, 'Order flag wompi=' . var_export( $expected, true ) . ' for gateway ' . $gateway );
}

// Panel for an administrator with a synthetic snapshot. Options are overridden by filters only.
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $admin[0] ?? 0 ) );
$c( bsc_business_can_manage_finance(), 'Administrator can manage the goal' );
$orders = array();
for ( $i = 1; $i <= 3; ++$i ) {
	$orders[ $i ] = array(
		'date' => $until->modify( '-1 day' )->format( 'Y-m-d' ), 'channel' => 'web', 'wompi' => true, 'paid' => 1000000, 'returned' => 0, 'tax' => 0,
		'discount' => 0, 'net' => 1000000, 'cogs' => 400000, 'recovered' => 0, 'freight' => 0, 'packing' => 0, 'fee' => 0, 'other' => 0,
		'margin' => 600000, 'missing' => array(),
	);
}
$orders[4] = array( 'margin' => null, 'net' => null, 'missing' => array( 'Guía' ) ) + $orders[1];
$report = array(
	'snapshot' => 'abc', 'timezone' => wp_timezone_string(), 'currency' => 'COP', 'current' => array( 'to' => $until->modify( '-1 day' )->format( 'Y-m-d' ) ),
);
$private = array( 'snapshot' => 'abc', 'finance' => array( 'orders' => $orders, 'revision' => BSC_Business_Ledger::revision() ) );
add_filter( 'pre_option_' . BSC_BUSINESS_PRIVATE, static fn() => $private );
add_filter( 'pre_option_' . BSC_Business_Goal::OPTION, static fn() => array( 'kind' => 'month', 'amount' => 1000000 ) );
add_filter( 'pre_option_' . BSC_Business_Goal::OWNERS, static fn() => array( 'gap' => 'Marta <b>Ruiz</b>' ) );
$display = static fn( $v ) => (string) $v;
$url = static fn( $v ) => admin_url( 'admin.php?page=bsc-reports&tab=negocio&bi=' . $v );
ob_start();
require dirname( __DIR__ ) . '/plugins/bsc-business/goal-view.php';
$html = ob_get_clean();
if ( $until->format( 'j' ) === '1' ) {
	$c( str_contains( $html, 'Meta y contribución' ), 'Panel renders on the first day of the period (no closed day in the month)' );
} else {
	$c( str_contains( $html, 'id="bsc-goal"' ) && str_contains( $html, '<progress' ) && str_contains( $html, 'for="bsc-goal-amount"' ), 'Panel renders progress and labelled fields' );
	$c( str_contains( $html, '1 pedidos sin costo' ) && str_contains( $html, 'Responsable: Sin asignar' ), 'Missing-cost order flagged and unassigned owner shown' );
}
$c( ! str_contains( $html, '<b>' ) && str_contains( $html, 'name="_wpnonce"' ), 'Owner text is escaped and nonce present' );

// Stale cutoff blocks details.
$report['current']['to'] = '2020-01-01';
ob_start();
require dirname( __DIR__ ) . '/plugins/bsc-business/goal-view.php';
$html = ob_get_clean();
$c( str_contains( $html, 'corte está incompleto' ) && ! str_contains( $html, '<progress' ), 'Stale cutoff blocks progress and projection' );

// Non-admin sees nothing.
wp_set_current_user( 0 );
ob_start();
require dirname( __DIR__ ) . '/plugins/bsc-business/goal-view.php';
$c( '' === ob_get_clean(), 'Visitors get no goal markup' );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
