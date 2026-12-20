<?php
/**
 * SEC01: la bolsa se autoriza en cada lectura y escritura.
 *
 * Reutiliza el arranque real de QA07 (módulo, rutas, base desechable y matriz de roles) y le suma escenarios propios. Corre
 * también la matriz completa de QA07, que ya no admite una lectura de la bolsa con solo el permiso de lectura.
 *
 * Comprueba:
 * - con solo lectura (o sin vender, o sin ser la responsable) no se consulta ni se escribe la bolsa, y la respuesta es el mismo
 *   404 que da un hilo inexistente, sin líneas ni importe;
 * - la responsable con permiso de venta lee; un hilo sin carrito activo da 200 con la bolsa vacía, no 404;
 * - cada petición vuelve a consultar permisos y titular: si cambian, la siguiente se rechaza;
 * - si cambian durante la lectura, la respuesta se descarta.
 *
 * Datos sintéticos y base desechable. Sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

/** Misma respuesta que un hilo inexistente: código, estado y mensaje, sin contar la referencia de la petición. */
function sec01_same_as_ghost( mixed $real, mixed $ghost, string $label ): void {
	qa07_check( $real instanceof WP_Error && $ghost instanceof WP_Error, $label . ': ambas respuestas deben ser error, llegó ' . qa07_label( $real ) . ' y ' . qa07_label( $ghost ) );
	qa07_check(
		$real->code === $ghost->code && $real->message === $ghost->message
			&& array_diff_key( $real->data, array( 'request_id' => 1 ) ) === array_diff_key( $ghost->data, array( 'request_id' => 1 ) ),
		$label . ': se distingue de un hilo inexistente: ' . qa07_label( $real ) . ' frente a ' . qa07_label( $ghost )
	);
	qa07_same( array( 404, 'bsc_chat_not_found' ), array( qa07_status( $real ), $real->code ), $label . ': debe ser 404 uniforme' );
	qa07_check( ! str_contains( (string) json_encode( $real->data ) . $real->message, 'lines' ) && ! str_contains( (string) json_encode( $real->data ), 'subtotal' ), $label . ': la denegación no trae líneas ni importe' );
}

$GLOBALS['sec01_passed']    = 0;
$GLOBALS['sec01_scenarios'] = array(
	// Solo lectura, sin vender o sin ser la responsable: nada de la bolsa, ni en lectura ni en escritura, y sin pistas de existencia.
	'sec01_sin_acceso'           => static function (): void {
		$quote  = array( 'operation' => 'Sales_quote', 'method' => 'GET', 'path' => '/threads/{thread_id}/cart' );
		$writes = array(
			array( 'operation' => 'Sales_replace', 'method' => 'PUT', 'path' => '/threads/{thread_id}/cart' ),
			array( 'operation' => 'Sales_cancel', 'method' => 'POST', 'path' => '/threads/{thread_id}/cart/cancel' ),
			array( 'operation' => 'Sales_link', 'method' => 'POST', 'path' => '/threads/{thread_id}/cart/link' ),
			array( 'operation' => 'Sales_share', 'method' => 'POST', 'path' => '/threads/{thread_id}/cart/share' ),
		);
		$other  = qa07_thread( 'sec01-ajeno', 'Quiero comprar un protector', QA07_USER['asesora_b'] );
		$ghost  = qa07_uuid();
		$reader = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_assign' ) );
		$seller = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_sell' ) );
		$mine   = qa07_user_with( array( 'bsc_chat_read' ) );
		$mine_t = qa07_thread( 'sec01-propio-lectura', 'Hola', $mine );
		$cases  = array(
			'solo lectura y asignar, hilo ajeno'    => array( $reader, $other ),
			'vende pero no es la responsable'       => array( $seller, $other ),
			'supervisora, hilo ajeno'               => array( QA07_USER['supervisora'], $other ),
			'administradora, hilo ajeno'            => array( QA07_USER['administradora'], $other ),
			'otra asesora'                          => array( QA07_USER['asesora'], $other ),
			'sin permisos del chat'                 => array( QA07_USER['cliente'], $other ),
			'responsable con solo lectura (sin vender)' => array( $mine, $mine_t ),
		);
		foreach ( $cases as $label => list( $user, $thread ) ) {
			foreach ( array_merge( array( $quote ), $writes ) as $row ) {
				$name = $row['operation'] . ' · ' . $label;
				// Directo a la ruta, con el cuerpo válido de la operación y también ejecutándola.
				foreach ( array( false, true ) as $run ) {
					$real  = qa07_call( $row, $user, 'valid', null, array(), array( 'thread_id' => $thread ), $run );
					$none  = qa07_call( $row, $user, 'valid', null, array(), array( 'thread_id' => $ghost ), $run );
					sec01_same_as_ghost( $real, $none, $name . ( $run ? ' (ejecutada)' : '' ) );
				}
			}
		}
		qa07_same( qa07_count( 'carts' ), 0, 'ninguna bolsa creada por los intentos rechazados' );
		++$GLOBALS['sec01_passed'];
	},

	// La responsable con permiso de venta lee su bolsa; sin carrito activo es una bolsa vacía (200), no un 404.
	'sec01_responsable'          => static function (): void {
		$quote = array( 'operation' => 'Sales_quote', 'method' => 'GET', 'path' => '/threads/{thread_id}/cart' );
		$t     = qa07_thread( 'sec01-mia', 'Quiero un sérum', QA07_USER['asesora'] );
		$bag   = qa07_ok( qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $t ), true ), 200, 'la responsable lee su bolsa' );
		qa07_same(
			array( $bag['thread_id'], $bag['version'], $bag['status'], $bag['lines'], $bag['subtotal_cents'], $bag['currency'] ),
			array( $t, 0, 'draft', array(), 0, 'COP' ),
			'un hilo sin carrito da una bolsa vacía'
		);
		// El hilo sin responsable no abre la bolsa a nadie, ni a la asesora que podría tomarlo.
		$free = qa07_thread( 'sec01-libre', 'Hola', null );
		sec01_same_as_ghost(
			qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $free ), true ),
			qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => qa07_uuid() ), true ),
			'hilo sin responsable'
		);
		// Sin sesión o con nonce falso la respuesta sigue siendo 401 y no 404.
		qa07_error( qa07_call( $quote, 0, 'valid', null, array(), array( 'thread_id' => $t ), true ), 'unauthenticated', 401, 'sin sesión' );
		qa07_error( qa07_call( $quote, QA07_USER['asesora'], 'falso', null, array(), array( 'thread_id' => $t ), true ), 'unauthenticated', 401, 'nonce falso' );
		++$GLOBALS['sec01_passed'];
	},

	// Cada petición vuelve a comprobar permiso y titular: nada queda autorizado por una lectura anterior.
	'sec01_revalida_cada_peticion' => static function (): void {
		$quote = array( 'operation' => 'Sales_quote', 'method' => 'GET', 'path' => '/threads/{thread_id}/cart' );
		$db    = $GLOBALS['wpdb'];
		$t     = qa07_thread( 'sec01-cambia', 'Quiero un protector', QA07_USER['asesora'] );
		$call  = static fn( int $user ): mixed => qa07_call( $quote, $user, 'valid', null, array(), array( 'thread_id' => $t ), true );
		qa07_ok( $call( QA07_USER['asesora'] ), 200, 'antes del cambio' );
		// Se reasigna el hilo: la anterior responsable pierde la bolsa y la nueva la gana en la petición siguiente.
		$db->query( 'UPDATE `' . qa07_table( 'threads' ) . '` SET owner_id=' . QA07_USER['asesora_b'] . " WHERE id='{$t}'" );
		sec01_same_as_ghost( $call( QA07_USER['asesora'] ), qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => qa07_uuid() ), true ), 'anterior responsable' );
		qa07_ok( $call( QA07_USER['asesora_b'] ), 200, 'nueva responsable' );
		// Se le retira vender a la responsable vigente.
		$GLOBALS['caps'][ QA07_USER['asesora_b'] ] = array( 'bsc_chat_read', 'bsc_chat_reply' );
		sec01_same_as_ghost( $call( QA07_USER['asesora_b'] ), qa07_call( $quote, QA07_USER['asesora_b'], 'valid', null, array(), array( 'thread_id' => qa07_uuid() ), true ), 'sin permiso de venta' );
		// Se cierra su sesión aunque conserve los permisos.
		$GLOBALS['caps'][ QA07_USER['asesora_b'] ] = qa07_users()[ QA07_USER['asesora_b'] ];
		qa07_ok( $call( QA07_USER['asesora_b'] ), 200, 'con los permisos devueltos' );
		$GLOBALS['revoked'][ QA07_USER['asesora_b'] ] = true;
		qa07_check( $call( QA07_USER['asesora_b'] ) instanceof WP_Error, 'sesión cerrada no lee la bolsa' );
		++$GLOBALS['sec01_passed'];
	},

	// Si el titular o el permiso cambian mientras la bolsa se carga, la respuesta se descarta.
	'sec01_revocada_durante_la_carga' => static function (): void {
		$quote = array( 'operation' => 'Sales_quote', 'method' => 'GET', 'path' => '/threads/{thread_id}/cart' );
		$db    = $GLOBALS['wpdb'];
		$t     = qa07_thread( 'sec01-carga', 'Quiero un tónico', QA07_USER['asesora'] );
		$call  = static fn(): mixed => qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $t ), true );

		$GLOBALS['qa07_after_cart_read'] = static function () use ( $db, $t ): void {
			$db->query( 'UPDATE `' . qa07_table( 'threads' ) . '` SET owner_id=' . QA07_USER['asesora_b'] . " WHERE id='{$t}'" );
		};
		$reassigned = $call();
		qa07_check( ! isset( $GLOBALS['qa07_after_cart_read'] ), 'la lectura de la bolsa disparó el cambio durante la carga' );
		sec01_same_as_ghost( $reassigned, qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => qa07_uuid() ), true ), 'reasignada durante la carga' );

		$db->query( 'UPDATE `' . qa07_table( 'threads' ) . '` SET owner_id=' . QA07_USER['asesora'] . " WHERE id='{$t}'" );
		qa07_ok( $call(), 200, 'restablecida la titularidad' );
		$GLOBALS['qa07_after_cart_read'] = static function (): void {
			$GLOBALS['caps'][ QA07_USER['asesora'] ] = array( 'bsc_chat_read', 'bsc_chat_reply' );
		};
		$revoked = $call();
		qa07_check( ! isset( $GLOBALS['qa07_after_cart_read'] ), 'la lectura de la bolsa disparó la retirada durante la carga' );
		sec01_same_as_ghost( $revoked, qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => qa07_uuid() ), true ), 'permiso retirado durante la carga' );
		unset( $GLOBALS['qa07_after_cart_read'] );
		++$GLOBALS['sec01_passed'];
	},
);

register_shutdown_function(
	static function (): void {
		// QA07 termina con `exit`; el resultado propio se anuncia solo si ambos órdenes pasaron los escenarios de SEC01.
		if ( 0 === ( $GLOBALS['exit'] ?? 1 ) && 2 * count( $GLOBALS['sec01_scenarios'] ) === $GLOBALS['sec01_passed'] ) {
			echo 'SEC01 OK: ' . count( $GLOBALS['sec01_scenarios'] ) . ' escenarios en ambos órdenes, además de la matriz de QA07' . "\n";
		}
	}
);

require __DIR__ . '/QA07.php';
