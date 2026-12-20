<?php
/**
 * Calendario comercial de Colombia para las campañas de temporada (MKT06).
 *
 * Solo datos, sin red ni año fijo: cada fecha es una regla que {@see \BSC\Chat\Application\Outreach\SeasonCalendar} calcula
 * para el año pedido. Reglas (`rule`):
 *  - `fixed`: `month` y `day`.
 *  - `nth_weekday`: `month`, `weekday` (ISO: 1 lunes … 7 domingo), `nth` (1 a 4) y `offset` opcional en días.
 *  - `easter`: `offset` en días desde el Domingo de Pascua (algoritmo gregoriano, sin extensión `calendar`).
 *  - `emiliani`: `month` y `day`; si no cae en lunes se traslada al lunes siguiente (Ley 51 de 1983).
 *  - `pending`: la fecha depende de una decisión del negocio o del Gobierno; no genera borrador hasta que se resuelva
 *    (con `reason`).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

return array(
	'version'  => 1,
	'zone'     => 'America/Bogota',
	'defaults' => array(
		// Días antes de la fecha en que se prepara el borrador.
		'lead_days'   => 21,
		// Días antes de la fecha en que se propone enviar (el borrador nunca sale sin aprobación).
		'send_before' => 2,
		'segment'     => array(
			'kind' => 'lapsed',
			'days' => 180,
		),
		'body'        => 'Hola, se acerca {name}. En Bubble Skin Care tenemos algo para ti. Si no quieres recibir más mensajes, responde BAJA.',
	),
	'dates'    => array(
		'san_valentin'    => array(
			'name'      => 'San Valentín',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'  => 'fixed',
				'month' => 2,
				'day'   => 14,
			),
			'lead_days' => 14,
		),
		'dia_mujer'       => array(
			'name'      => 'Día de la Mujer',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'  => 'fixed',
				'month' => 3,
				'day'   => 8,
			),
			'lead_days' => 14,
		),
		'dia_madre'       => array(
			'name'      => 'Día de la Madre',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'    => 'nth_weekday',
				'month'   => 5,
				'weekday' => 7,
				'nth'     => 2,
			),
			'lead_days' => 28,
		),
		'dia_padre'       => array(
			'name'      => 'Día del Padre',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'    => 'nth_weekday',
				'month'   => 6,
				'weekday' => 7,
				'nth'     => 3,
			),
			'lead_days' => 14,
		),
		'amor_amistad'    => array(
			'name'      => 'Amor y Amistad',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'    => 'nth_weekday',
				'month'   => 9,
				'weekday' => 6,
				'nth'     => 3,
			),
			'lead_days' => 28,
		),
		'halloween'       => array(
			'name'      => 'Halloween',
			'kind'      => 'commercial',
			'rule'      => array(
				'type'  => 'fixed',
				'month' => 10,
				'day'   => 31,
			),
			'lead_days' => 10,
		),
		'black_friday'    => array(
			'name'      => 'Black Friday',
			'kind'      => 'commercial',
			// Viernes siguiente al cuarto jueves de noviembre.
			'rule'      => array(
				'type'    => 'nth_weekday',
				'month'   => 11,
				'weekday' => 4,
				'nth'     => 4,
				'offset'  => 1,
			),
			'lead_days' => 21,
		),
		'cyber_monday'    => array(
			'name'      => 'Cyber Monday',
			'kind'      => 'commercial',
			// Lunes siguiente a Black Friday (cuarto jueves + 4).
			'rule'      => array(
				'type'    => 'nth_weekday',
				'month'   => 11,
				'weekday' => 4,
				'nth'     => 4,
				'offset'  => 4,
			),
			'lead_days' => 14,
		),
		'navidad'         => array(
			'name'        => 'Navidad',
			'kind'        => 'commercial',
			'rule'        => array(
				'type'  => 'fixed',
				'month' => 12,
				'day'   => 25,
			),
			'lead_days'   => 35,
			'send_before' => 3,
		),
		// Decisión del negocio o del Gobierno: sin fecha calculable.
		'dia_sin_iva'     => array(
			'name' => 'Día sin IVA',
			'kind' => 'commercial',
			'rule' => array(
				'type'   => 'pending',
				'reason' => 'El Gobierno fija estas fechas por decreto cada año; cargarlas a mano cuando se publiquen.',
			),
		),
		'aniversario_bsc' => array(
			'name' => 'Aniversario de BSC',
			'kind' => 'own',
			'rule' => array(
				'type'   => 'pending',
				'reason' => 'El negocio debe confirmar la fecha de aniversario y si habrá campaña.',
			),
		),
	),
	'holidays' => array(
		'anio_nuevo'       => array(
			'name' => 'Año Nuevo',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 1,
				'day'   => 1,
			),
		),
		'reyes_magos'      => array(
			'name' => 'Reyes Magos',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 1,
				'day'   => 6,
			),
		),
		'san_jose'         => array(
			'name' => 'San José',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 3,
				'day'   => 19,
			),
		),
		'jueves_santo'     => array(
			'name' => 'Jueves Santo',
			'rule' => array(
				'type'   => 'easter',
				'offset' => -3,
			),
		),
		'viernes_santo'    => array(
			'name' => 'Viernes Santo',
			'rule' => array(
				'type'   => 'easter',
				'offset' => -2,
			),
		),
		'dia_trabajo'      => array(
			'name' => 'Día del Trabajo',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 5,
				'day'   => 1,
			),
		),
		'ascension'        => array(
			'name' => 'Ascensión del Señor',
			'rule' => array(
				'type'   => 'easter',
				'offset' => 43,
			),
		),
		'corpus_christi'   => array(
			'name' => 'Corpus Christi',
			'rule' => array(
				'type'   => 'easter',
				'offset' => 64,
			),
		),
		'sagrado_corazon'  => array(
			'name' => 'Sagrado Corazón',
			'rule' => array(
				'type'   => 'easter',
				'offset' => 71,
			),
		),
		'san_pedro'        => array(
			'name' => 'San Pedro y San Pablo',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 6,
				'day'   => 29,
			),
		),
		'independencia'    => array(
			'name' => 'Independencia de Colombia',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 7,
				'day'   => 20,
			),
		),
		'batalla_boyaca'   => array(
			'name' => 'Batalla de Boyacá',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 8,
				'day'   => 7,
			),
		),
		'asuncion'         => array(
			'name' => 'Asunción de la Virgen',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 8,
				'day'   => 15,
			),
		),
		'dia_raza'         => array(
			'name' => 'Día de la Raza',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 10,
				'day'   => 12,
			),
		),
		'todos_santos'     => array(
			'name' => 'Todos los Santos',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 11,
				'day'   => 1,
			),
		),
		'independencia_ct' => array(
			'name' => 'Independencia de Cartagena',
			'rule' => array(
				'type'  => 'emiliani',
				'month' => 11,
				'day'   => 11,
			),
		),
		'inmaculada'       => array(
			'name' => 'Inmaculada Concepción',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 12,
				'day'   => 8,
			),
		),
		'navidad_festivo'  => array(
			'name' => 'Navidad',
			'rule' => array(
				'type'  => 'fixed',
				'month' => 12,
				'day'   => 25,
			),
		),
	),
);
