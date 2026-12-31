<?php
/** WEB-11 offline: delivery windows from configured ranges, fixed clock, no WordPress. */
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/inc/shipping-delivery-window.php';

$failures = 0;
$passes   = 0;
function window_check( bool $ok, string $label ): void {
	global $failures, $passes;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$ok ? ++$passes : ++$failures;
}
function at( string $moment ): DateTimeImmutable {
	return new DateTimeImmutable( $moment, new DateTimeZone( 'America/Bogota' ) );
}
function span( ?array $window ): string {
	return $window ? $window['dispatch'] . ' ' . $window['from'] . ' ' . $window['to'] : 'none';
}

window_check( null === bsc_delivery_window( '', at( '2027-01-14 09:00' ) ), 'No configured range, no date' );
foreach ( array( 'x', '3-1', '1-', '123', '1 a 3' ) as $bad ) {
	window_check( null === bsc_delivery_window( $bad, at( '2027-01-14 09:00' ) ), "Malformed range «{$bad}» shows no date" );
}
window_check( array( 1, 3 ) === bsc_delivery_days_range( '1–3' ) && array( 2, 2 ) === bsc_delivery_days_range( '2' ) && array( 1, 3 ) === bsc_delivery_days_range( '1-3' ), 'Ranges stored by the settings panel parse' );

// Thursday 14 January 2027 without cut-off: dispatch the next business day.
window_check( '2027-01-15 2027-01-18 2027-01-19' === span( bsc_delivery_window( '1–2', at( '2027-01-14 09:00' ) ) ), 'Weekday without cut-off dispatches next business day and skips the weekend' );
// Saturday and Sunday never dispatch.
window_check( '2027-01-18 2027-01-19 2027-01-20' === span( bsc_delivery_window( '1–2', at( '2027-01-16 10:00' ) ) ), 'Saturday moves dispatch to Monday' );
window_check( '2027-01-18 2027-01-19 2027-01-20' === span( bsc_delivery_window( '1–2', at( '2027-01-17 23:59' ) ) ), 'Sunday moves dispatch to Monday' );
// A cut-off on the weekend does not create same-day dispatch.
window_check( '2027-01-18 2027-01-19 2027-01-20' === span( bsc_delivery_window( '1–2', at( '2027-01-16 08:00' ), '13:30' ) ), 'Cut-off ignored on Saturday' );
// Friday before and after the configured cut-off.
window_check( '2027-01-15 2027-01-18 2027-01-19' === span( bsc_delivery_window( '1–2', at( '2027-01-15 13:29' ), '13:30' ) ), 'Friday before cut-off dispatches the same day' );
window_check( '2027-01-18 2027-01-19 2027-01-20' === span( bsc_delivery_window( '1–2', at( '2027-01-15 13:30' ), '13:30' ) ), 'Friday at cut-off waits for Monday' );
window_check( '2027-01-18 2027-01-19 2027-01-20' === span( bsc_delivery_window( '1–2', at( '2027-01-15 10:00' ), '25:00' ) ), 'Malformed cut-off behaves as no cut-off' );
// Calendar: a configured holiday on Monday.
$holidays = bsc_dispatch_holidays_from_text( "2027-01-18\nnot-a-date, 2027-02-30 2027-01-18" );
window_check( array( '2027-01-18' ) === $holidays, 'Calendar keeps valid unique dates only' );
window_check( '2027-01-19 2027-01-20 2027-01-21' === span( bsc_delivery_window( '1–2', at( '2027-01-16 10:00' ), '', $holidays ) ), 'Holiday Monday moves dispatch to Tuesday' );
window_check( '2027-01-19 2027-01-21 2027-01-26' === span( bsc_delivery_window( '2–5', at( '2027-01-18 09:00' ), '13:30', $holidays ) ), 'No same-day dispatch on a holiday; holiday not counted' );
window_check( array() === bsc_dispatch_holidays_from_text( '' ), 'Empty calendar by default' );
// Labels.
$label = bsc_delivery_window_label( bsc_delivery_window( '1–2', at( '2027-01-16 10:00' ) ) );
window_check( 'Llega entre el martes 19 y el miércoles 20 de enero' === $label, 'Spanish range label' );
$label = bsc_delivery_window_label( bsc_delivery_window( '2', at( '2027-01-28 15:00' ) ) );
window_check( 'Llega el martes 2 de febrero' === $label, 'Single day label' );
$label = bsc_delivery_window_label( bsc_delivery_window( '1–3', at( '2026-12-28 09:00' ) ) );
window_check( 'Llega entre el miércoles 30 de diciembre y el viernes 1 de enero' === $label, 'Label across months and years' );

echo "Resumen: {$passes} PASS, {$failures} FAIL" . PHP_EOL;
exit( $failures ? 1 : 0 );
