<?php
/**
 * QA03: compra y taller de extremo a extremo.
 *
 * `commerce-race.php` no lleva identificador de ficha y `tests/run.php` solo ejecuta archivos `ID.php`: este archivo lo
 * incluye para que `bash tools/chat-test.sh QA03` y la suite completa lo corran. Toda la prueba vive en `commerce-race.php`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require __DIR__ . '/commerce-race.php';
