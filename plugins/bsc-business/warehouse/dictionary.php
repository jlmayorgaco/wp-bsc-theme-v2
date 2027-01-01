<?php
/**
 * DW-01. Diccionario del contrato v1 con ejemplos sintéticos en pesos.
 *
 * Describe lo que hoy hace el código; no fija normas contables. tests/warehouse/regressions.php
 * ejecuta cada ejemplo contra Contract::movement, así que una diferencia rompe la prueba.
 */
declare(strict_types=1);

// Línea de ejemplo: [ es_entrada, cantidad, total de la línea ya descontado ].
return [
	'version' => 1,
	'approval' => 'pendiente de aprobación',
	'metrics' => [
		'products' => 'Total de las líneas de producto después de descuentos.',
		'workshops' => 'Total de las líneas de entrada a taller después de descuentos.',
		'net' => 'Productos netos más entradas netas.',
		'shipping' => 'Flete cobrado. No suma en la venta comercial.',
		'tax' => 'Impuestos cobrados. No suman en la venta comercial.',
		'fees' => 'Cargos del pedido.',
		'advances' => 'Sube al recibir un anticipo y baja al reconocer la venta.',
		'unassigned' => 'Caja sin desglose o de líneas sin clasificar. Impide cerrar.',
		'cash' => 'Cobros menos devoluciones.',
		'orders' => 'Un pedido al reconocer la venta.',
		'baskets' => 'Uno si la venta incluye productos.',
		'seats' => 'Plazas vendidas menos plazas devueltas.',
		'issues' => 'Movimientos que requieren revisión.',
	],
	'open' => [
		'Documento que acredita una transferencia. Propuesta: crédito en extracto bancario.',
		'Reconocimiento del anticipo y del saldo.',
		'La devolución resta en el mes en que se registra, no en el de la venta.',
		'IVA y flete fuera de la venta comercial.',
		'Reversión del descuento de la línea en una devolución. Hoy se registra en cero.',
		'Medio de la devolución. Hoy se toma el medio del pedido.',
	],
	// Cada movimiento: kind, cash, lines, shipping, tax, advance y las métricas distintas de cero.
	'examples' => [
		'producto' => [
			'kind' => 'sale', 'cash' => 120000, 'lines' => [ [ false, 1, 120000 ] ],
			'expect' => [ 'products' => 120000, 'net' => 120000, 'cash' => 120000, 'orders' => 1, 'baskets' => 1 ],
		],
		'entrada' => [
			'kind' => 'sale', 'cash' => 80000, 'lines' => [ [ true, 2, 80000 ] ],
			'expect' => [ 'workshops' => 80000, 'net' => 80000, 'cash' => 80000, 'orders' => 1, 'seats' => 2 ],
		],
		'mixto con flete' => [
			'kind' => 'sale', 'cash' => 210000, 'lines' => [ [ false, 1, 120000 ], [ true, 1, 80000 ] ], 'shipping' => 10000,
			'expect' => [
				'products' => 120000, 'workshops' => 80000, 'net' => 200000, 'shipping' => 10000, 'cash' => 210000,
				'orders' => 1, 'baskets' => 1, 'seats' => 1,
			],
		],
		'cupón' => [
			// Precio 150000 con cupón de 30000: la línea llega en 120000 y no se descuenta otra vez.
			'kind' => 'sale', 'cash' => 120000, 'lines' => [ [ false, 1, 120000 ] ],
			'expect' => [ 'products' => 120000, 'net' => 120000, 'cash' => 120000, 'orders' => 1, 'baskets' => 1 ],
		],
		'IVA' => [
			'kind' => 'sale', 'cash' => 139000, 'lines' => [ [ false, 1, 120000 ] ], 'tax' => 19000,
			'expect' => [ 'products' => 120000, 'net' => 120000, 'tax' => 19000, 'cash' => 139000, 'orders' => 1, 'baskets' => 1 ],
		],
		'anticipo' => [
			'kind' => 'deposit', 'cash' => 50000, 'lines' => [], 'advance' => 50000,
			'expect' => [ 'advances' => 50000, 'cash' => 50000 ],
		],
		'saldo del anticipo' => [
			'kind' => 'sale', 'cash' => 160000, 'lines' => [ [ false, 1, 210000 ] ], 'advance' => -50000,
			'expect' => [ 'products' => 210000, 'net' => 210000, 'advances' => -50000, 'cash' => 160000, 'orders' => 1, 'baskets' => 1 ],
		],
		'devolución parcial' => [
			'kind' => 'refund', 'cash' => -20000, 'lines' => [ [ false, 0, -20000 ] ],
			'expect' => [ 'products' => -20000, 'net' => -20000, 'cash' => -20000 ],
		],
		'devolución de una plaza' => [
			'kind' => 'refund', 'cash' => -40000, 'lines' => [ [ true, -1, -40000 ] ],
			'expect' => [ 'workshops' => -40000, 'net' => -40000, 'cash' => -40000, 'seats' => -1 ],
		],
		'devolución sin desglose' => [
			'kind' => 'refund', 'cash' => -20000, 'lines' => [],
			'expect' => [ 'unassigned' => -20000, 'cash' => -20000, 'issues' => 1 ],
		],
		// No genera movimiento: queda como exclusión con su causa.
		'gratuito' => [ 'excluded' => 'free' ],
	],
];
