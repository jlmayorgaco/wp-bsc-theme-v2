<?php
/** Aggregate, read-only queue checks for the monitoring page. Never fetch job arguments. */
defined( 'ABSPATH' ) || exit;

function bsc_monitoring_scheduler_counts( $store, string $hook, int $cutoff, int $since ): array {
	$due     = new DateTime( '@' . $cutoff );
	$queries = array(
		'pending' => array( 'date' => $due, 'date_compare' => '<=' ),
		'in-progress' => array( 'modified' => $due, 'modified_compare' => '<=' ),
		'failed' => array( 'modified' => new DateTime( '@' . $since ), 'modified_compare' => '>=' ),
	);
	$counts = array();
	foreach ( $queries as $status => $limits ) {
		$count = $store->query_actions( array( 'hook' => $hook, 'status' => $status ) + $limits, 'count' );
		if ( ! is_numeric( $count ) ) {
			throw new RuntimeException( 'Action Scheduler count unavailable' );
		}
		$counts[ $status ] = (int) $count;
	}
	return $counts;
}

function bsc_monitoring_queue_checks(): array {
	$now    = time();
	$crons  = _get_cron_array();
	$runner = 0;
	foreach ( $crons as $timestamp => $events ) {
		// Action Scheduler uses a context argument. A lookup with no arguments can give a false alarm.
		if ( ! empty( $events['action_scheduler_run_queue'] ) ) {
			$runner = (int) $timestamp;
			break;
		}
	}
	$external = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	$late     = $runner && $runner <= $now - 5 * MINUTE_IN_SECONDS;
	$url      = admin_url( 'admin.php?page=wc-status&tab=action-scheduler' );
	$checks   = array(
		array(
			'title'       => 'Ejecución de tareas',
			'status'      => ! $runner || $late ? 'warning' : 'ok',
			'value'       => ! $runner ? 'Sin programación en WP-Cron' : ( $late ? sprintf( 'Retraso de %d min', (int) ( ( $now - $runner ) / MINUTE_IN_SECONDS ) ) : 'Programación al día' ),
			'description' => $external ? 'El disparo por visitas está desactivado. Comprueba el ejecutor del servidor.' : 'Revisa WP-Cron y el ejecutor de Action Scheduler si el retraso alcanza cinco minutos.',
			'action'      => 'Ver tareas programadas',
			'url'         => $url,
		),
	);
	$groups = array(
		'Reintentos de Wompi' => array( 5, array( 'bsc_wompi_retry_transaction' ) ),
		'Correos en cola'     => array( 15, array( 'bsc_order_email_job', 'woocommerce_send_queued_transactional_email', 'bsc_form_mail_retry' ) ),
		'Envíos a GA4 y Meta' => array( 15, array( 'bsc_ga4_deliver_order_event', 'bsc_meta_send_wompi_purchase' ) ),
	);
	$store = null;
	try {
		if ( class_exists( 'ActionScheduler' ) && ActionScheduler::is_initialized() ) {
			$store = ActionScheduler::store();
		}
	} catch ( Throwable $error ) {
		// Keep the separate WP-Cron checks available.
	}
	foreach ( $groups as $title => [ $minutes, $hooks ] ) {
		$cutoff = $now - $minutes * MINUTE_IN_SECONDS;
		$cron   = 0;
		foreach ( $crons as $timestamp => $events ) {
			if ( (int) $timestamp > $cutoff ) {
				break;
			}
			foreach ( $hooks as $hook ) {
				$cron += count( $events[ $hook ] ?? array() );
			}
		}
		$late_jobs = $failed = 0;
		$available = null !== $store;
		if ( $available ) {
			try {
				foreach ( $hooks as $hook ) {
					$counts     = bsc_monitoring_scheduler_counts( $store, $hook, $cutoff, $now - DAY_IN_SECONDS );
					$late_jobs += $counts['pending'] + $counts['in-progress'];
					$failed    += $counts['failed'];
				}
			} catch ( Throwable $error ) {
				$available = false;
			}
		}
		$overdue = $late_jobs + $cron;
		$value   = $available
			? sprintf( '%d %s · %d %s en 24 h', $overdue, 1 === $overdue ? 'vencida' : 'vencidas', $failed, 1 === $failed ? 'fallida' : 'fallidas' )
			: sprintf( '%d %s en WP-Cron', $cron, 1 === $cron ? 'vencida' : 'vencidas' );
		$checks[] = array(
			'title'       => $title,
			'status'      => $overdue + $failed > 0 ? 'critical' : ( $available ? 'ok' : 'warning' ),
			'value'       => $value,
			'description' => $available
				? sprintf( 'Incluye tareas pendientes o en curso con al menos %d min de retraso. Hay %d en WP-Cron y %d en Action Scheduler.', $minutes, $cron, $late_jobs )
				: 'No se pudo leer toda la cola de Action Scheduler. Verifica el estado en WooCommerce.',
			'action'      => 'Revisar tareas',
			'url'         => $url,
		);
	}
	return $checks;
}
