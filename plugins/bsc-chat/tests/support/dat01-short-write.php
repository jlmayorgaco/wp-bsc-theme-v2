<?php
/**
 * DAT01: permite cortar a la mitad una escritura del registro de bajas, como un disco lleno. Sin la bandera escribe igual.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

/**
 * Sustituye a `fwrite` solo dentro de este espacio de nombres. Debe cargarse antes de la primera escritura del proceso.
 *
 * @param resource $stream Archivo abierto.
 * @param string   $data Contenido.
 */
function fwrite( $stream, string $data ): int|false {
	return \fwrite( $stream, empty( $GLOBALS['dat01_short_write'] ) ? $data : substr( $data, 0, intdiv( strlen( $data ), 2 ) ) );
}
