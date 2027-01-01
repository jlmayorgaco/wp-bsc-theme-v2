<?php
/**
 * Calendario comercial colombiano (solo sugerencias en el admin).
 *
 * Edita este archivo para cambiar fechas, ventanas o agregar campañas. Nada de aquí
 * enciende ni apaga una oferta: el equipo elige la sugerencia y guarda las fechas.
 *
 * Tipos de regla:
 * - fixed:   'month' y 'day' (fecha fija).
 * - nth_dow: 'month', 'dow' (0 = domingo … 6 = sábado) y 'nth' (1..4; -1 = último).
 *
 * 'lead_days'  días antes de la fecha en que empieza la campaña (00:00, hora de Bogotá).
 * 'trail_days' días después de la fecha en que termina (23:59, hora de Bogotá).
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

return array(
	'san_valentin'     => array(
		'label'      => 'San Valentín',
		'rule'       => 'fixed',
		'month'      => 2,
		'day'        => 14,
		'lead_days'  => 7,
		'trail_days' => 0,
	),
	'dia_de_la_mujer'  => array(
		'label'      => 'Día de la Mujer',
		'rule'       => 'fixed',
		'month'      => 3,
		'day'        => 8,
		'lead_days'  => 3,
		'trail_days' => 0,
	),
	'dia_de_la_madre'  => array(
		'label'      => 'Día de la Madre (2.º domingo de mayo)',
		'rule'       => 'nth_dow',
		'month'      => 5,
		'dow'        => 0,
		'nth'        => 2,
		'lead_days'  => 10,
		'trail_days' => 0,
	),
	'amor_y_amistad'   => array(
		'label'      => 'Amor y Amistad (3.er sábado de septiembre)',
		'rule'       => 'nth_dow',
		'month'      => 9,
		'dow'        => 6,
		'nth'        => 3,
		'lead_days'  => 7,
		'trail_days' => 1,
	),
	'black_friday'     => array(
		'label'      => 'Black Friday (4.º viernes de noviembre)',
		'rule'       => 'nth_dow',
		'month'      => 11,
		'dow'        => 5,
		'nth'        => 4,
		'lead_days'  => 0,
		'trail_days' => 3,
	),
	'navidad'          => array(
		'label'      => 'Navidad',
		'rule'       => 'fixed',
		'month'      => 12,
		'day'        => 25,
		'lead_days'  => 24,
		'trail_days' => 0,
	),
);
