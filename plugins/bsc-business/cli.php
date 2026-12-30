<?php
/** Private historical export to standard output, one JSON object per local month. */
defined( 'ABSPATH' ) || exit;

function bsc_business_history_windows( array $options ): Generator {
	bsc_business_load();
	$today = current_datetime()->setTime( 0, 0 );
	$first = wc_get_orders( array( 'type' => 'shop_order', 'limit' => 1, 'orderby' => 'date', 'order' => 'ASC' ) );
	$oldest = $first ? $first[0]->get_date_created() : null;
	$default = $oldest ? wp_date( 'Y-m-01', $oldest->getTimestamp(), wp_timezone() ) : $today->modify( '-1 month' )->format( 'Y-m-01' );
	$from = $options['from'] ?? $default;
	$to = $options['to'] ?? $today->modify( '-1 day' )->format( 'Y-m-d' );
	$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, wp_timezone() );
	$end = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, wp_timezone() );
	if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $from || $end->format( 'Y-m-d' ) !== $to || $end < $start || $end >= $today ) {
		WP_CLI::error( 'Usa fechas completas --from=AAAA-MM-DD y --to=AAAA-MM-DD hasta ayer.' );
	}
	$until = $end->modify( '+1 day' );
	while ( $start < $until ) {
		$next = min( $until, $start->modify( 'first day of next month' ) );
		yield array( $start, $next );
		$start = $next;
		if ( function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}

WP_CLI::add_command( 'bsc-business export', static function ( $args, $options ): void {
	foreach ( bsc_business_history_windows( $options ) as [ $start, $next ] ) {
		$chunk = BSC_Business_Store::collect( $start, $next );
		$chunk['period'] = BSC_Business_Analysis::period( $chunk['days'] );
		$chunk['timezone'] = wp_timezone_string();
		$line = wp_json_encode( $chunk, JSON_UNESCAPED_UNICODE );
		if ( false === $line ) {
			WP_CLI::error( 'No se pudo codificar el mes ' . $start->format( 'Y-m' ) );
		}
		WP_CLI::line( $line );
		unset( $chunk, $line );
	}
} );

/** Separate, privileged extract. Link events only within the same run. */
WP_CLI::add_command( 'bsc-business mine', static function ( $args, $options ): void {
	$key = random_bytes( 32 );
	foreach ( bsc_business_history_windows( $options ) as [ $start, $next ] ) {
		foreach ( BSC_Business_Store::movements( $start, $next, $key ) as $row ) {
			$line = wp_json_encode( $row, JSON_UNESCAPED_UNICODE );
			if ( false === $line ) {
				WP_CLI::error( 'No se pudo codificar un movimiento de ' . $start->format( 'Y-m' ) );
			}
			WP_CLI::line( $line );
		}
	}
} );

/** Read a private CSV from standard input. Validate by default, commit only with --apply. */
WP_CLI::add_command( 'bsc-business ingest', static function ( $args, $options ): void {
	bsc_business_load();
	$kind = $args[0] ?? '';
	$apply = true === ( $options['apply'] ?? false );
	if ( ! isset( BSC_Business_Inputs::TYPES[ $kind ] ) ) {
		WP_CLI::error( 'Indica cost, quote, order, rule o budget.' );
	}
	if ( ! BSC_DB_Lock::acquire( BSC_BUSINESS_HOOK, 0 ) ) {
		WP_CLI::error( 'Hay otro cálculo en curso.' );
	}
	$error = null;
	try {
		$day = current_datetime()->setTime( 0, 0 );
		$report = get_option( BSC_BUSINESS_CACHE, array() );
		$private = get_option( BSC_BUSINESS_PRIVATE, array() );
		$f = $private['finance'] ?? array();
		if ( ! $f || 'COP' !== get_woocommerce_currency() || ( $report['snapshot'] ?? '' ) !== $private['snapshot'] ||
			$report['current']['to'] !== $day->modify( '-1 day' )->format( 'Y-m-d' ) || $report['timezone'] !== wp_timezone_string() ||
			$f['revision'] !== BSC_Business_Ledger::revision() ) {
			throw new InvalidArgumentException( 'Actualiza el informe comercial antes de importar.' );
		}
		$book = BSC_Business_Ledger::load( $report['previous']['from'] );
		$rows = BSC_Business_Inputs::csv( STDIN, $kind );
		$changes = BSC_Business_Inputs::changes( $kind, $rows, $f, $book, $day->format( 'Y-m-d' ) );
		if ( $changes && $apply ) {
			BSC_Business_Ledger::commit( $changes, $f['revision'], get_current_user_id() );
			bsc_business_refresh();
			if ( get_option( 'bsc_business_failed_at' ) ) {
				throw new InvalidArgumentException( 'Costos guardados. Falló la actualización del informe.' );
			}
		}
	} catch ( Throwable $e ) {
		$error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'No se pudo completar la carga.';
	} finally {
		BSC_DB_Lock::release( BSC_BUSINESS_HOOK );
	}
	if ( $error ) {
		WP_CLI::error( $error );
	}
	WP_CLI::success( count( $changes ) . ( $apply ? ' cambios guardados.' : ' cambios validados. No se modificaron datos.' ) );
} );
