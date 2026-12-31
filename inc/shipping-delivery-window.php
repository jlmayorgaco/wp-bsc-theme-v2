<?php
/**
 * Delivery dates from the ranges logistics configures (WEB-11).
 *
 * Pure functions: no options, no clock and no WordPress calls, so the rules
 * can be checked offline. A missing range, cut-off or calendar never becomes
 * an invented promise: without a range there is no date at all.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parse a configured range such as "2" or "1–3".
 *
 * @return array{0: int, 1: int}|null Minimum and maximum business days, or null when unset or malformed.
 */
function bsc_delivery_days_range( string $days ): ?array {
	if ( ! preg_match( '/^\s*(\d{1,2})(?:\s*[-–]\s*(\d{1,2}))?\s*$/u', $days, $match ) ) {
		return null;
	}
	$min = (int) $match[1];
	$max = isset( $match[2] ) ? (int) $match[2] : $min;

	return $min <= $max ? array( $min, $max ) : null;
}

/**
 * Valid Y-m-d dates from a list separated by commas, spaces or new lines.
 *
 * @return string[]
 */
function bsc_dispatch_holidays_from_text( string $text ): array {
	$dates = array();
	foreach ( preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $value ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		if ( $date && $date->format( 'Y-m-d' ) === $value ) {
			$dates[ $value ] = $value;
		}
	}
	ksort( $dates );

	return array_values( $dates );
}

/** Monday to Friday, except the dates in the dispatch calendar. */
function bsc_is_dispatch_business_day( DateTimeImmutable $day, array $holidays ): bool {
	return (int) $day->format( 'N' ) <= 5 && ! in_array( $day->format( 'Y-m-d' ), $holidays, true );
}

/** Move forward the given number of business days. */
function bsc_add_dispatch_business_days( DateTimeImmutable $day, int $days, array $holidays ): DateTimeImmutable {
	$day = $day->setTime( 0, 0 );
	while ( $days > 0 ) {
		$day = $day->modify( '+1 day' );
		if ( bsc_is_dispatch_business_day( $day, $holidays ) ) {
			--$days;
		}
	}

	return $day;
}

/**
 * Delivery window for one zone.
 *
 * Dispatch happens the same business day only when a cut-off is configured and
 * the payment arrives before it; otherwise on the next business day, as the
 * product page already says. Delivery days are counted after dispatch.
 *
 * @param string            $days     Configured range for the zone, for example "1–3".
 * @param DateTimeImmutable $now      Payment moment, in the store time zone.
 * @param string            $cutoff   Same-day dispatch cut-off as H:i, or an empty string.
 * @param string[]          $holidays Y-m-d dates without dispatch.
 * @return array{dispatch: string, from: string, to: string, min_days: int, max_days: int}|null
 */
function bsc_delivery_window( string $days, DateTimeImmutable $now, string $cutoff = '', array $holidays = array() ): ?array {
	$range = bsc_delivery_days_range( $days );
	if ( null === $range ) {
		return null;
	}
	$today    = $now->setTime( 0, 0 );
	$same_day = preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $cutoff )
		&& bsc_is_dispatch_business_day( $today, $holidays )
		&& $now->format( 'H:i' ) < $cutoff;
	$dispatch = $same_day ? $today : bsc_add_dispatch_business_days( $today, 1, $holidays );

	return array(
		'dispatch' => $dispatch->format( 'Y-m-d' ),
		'from'     => bsc_add_dispatch_business_days( $dispatch, $range[0], $holidays )->format( 'Y-m-d' ),
		'to'       => bsc_add_dispatch_business_days( $dispatch, $range[1], $holidays )->format( 'Y-m-d' ),
		'min_days' => $range[0],
		'max_days' => $range[1],
	);
}

/** Spanish date such as "martes 19 de enero", independent of the site locale. */
function bsc_delivery_date_label( string $date, bool $with_month = true ): string {
	$day    = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
	$days   = array( 1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo' );
	$months = array( 1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );
	if ( ! $day ) {
		return '';
	}
	$label = $days[ (int) $day->format( 'N' ) ] . ' ' . (int) $day->format( 'j' );

	return $with_month ? $label . ' de ' . $months[ (int) $day->format( 'n' ) ] : $label;
}

/** Sentence for a window, for example "Llega entre el martes 19 y el miércoles 20 de enero". */
function bsc_delivery_window_label( array $window ): string {
	if ( $window['from'] === $window['to'] ) {
		return 'Llega el ' . bsc_delivery_date_label( $window['from'] );
	}
	$same_month = substr( $window['from'], 0, 7 ) === substr( $window['to'], 0, 7 );

	return 'Llega entre el ' . bsc_delivery_date_label( $window['from'], ! $same_month ) . ' y el ' . bsc_delivery_date_label( $window['to'] );
}
