<?php
/**
 * OPS-01: umbrales editables de las alertas de «Salud de la tienda».
 *
 * Edita los números de este archivo para ajustar cuándo se enciende una alerta.
 * Los valores se pueden sobrescribir desde código con el filtro `bsc_store_health_config`.
 * Todos son enteros positivos; un valor inválido se sustituye por 1.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

return array(
	// Pedidos detenidos.
	'pending_order_minutes'    => 180,  // «Pendiente de pago» más antiguo que esto.
	'on_hold_order_minutes'    => 720,  // «En espera» más antiguo que esto.
	'stuck_orders_critical'    => 10,   // Desde esta cantidad la alerta pasa a crítica.

	// Tareas programadas.
	'cron_overdue_minutes'     => 15,   // Evento de WP-Cron o acción pendiente con este retraso.
	'failed_actions_window_h'  => 24,   // Ventana para contar acciones fallidas de Action Scheduler.
	'failed_actions_warning'   => 1,    // Acciones fallidas que encienden «Atención».
	'failed_actions_critical'  => 10,   // Acciones fallidas que encienden «Crítico».
	'overdue_events_critical'  => 20,   // Eventos vencidos que encienden «Crítico».

	// Guía de envío incierta (módulo de seguimiento de envíos).
	'shipping_guide_hours'     => 72,   // Guía creada sin ningún movimiento posterior.

	// Errores de checkout (conteo agregado por hora, sin datos de clientes).
	'checkout_error_window_min' => 60,  // Ventana de revisión.
	'checkout_error_spike'     => 20,   // Errores de validación en la ventana que cuentan como pico.
	'checkout_failed_orders'   => 5,    // Pedidos «fallidos» en la ventana que cuentan como pico.

	// Fallos al abrir Wompi en el pago (WEB-04; conteo agregado, sin datos de clientes).
	'wompi_open_window_h'      => 24,   // Ventana de revisión en horas (máximo 48).
	'wompi_open_warning'       => 3,    // Fallos en la ventana que encienden «Atención».
	'wompi_open_critical'      => 10,   // Fallos en la ventana que encienden «Crítico».

	// Alcance de las lecturas.
	'scan_limit'               => 2000, // Máximo de productos o pedidos que revisa cada alerta.
	'sample_limit'             => 10,   // Máximo de referencias que se muestran por alerta.
);
