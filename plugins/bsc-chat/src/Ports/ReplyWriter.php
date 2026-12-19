<?php
/**
 * Puerto del redactor de respuestas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Assistant\SafeContext;
use RuntimeException;

/** Pide al proveedor el siguiente paso: consultar una herramienta de lectura o redactar la respuesta. */
interface ReplyWriter {
	/**
	 * Devuelve un solo paso. El texto de la clienta y los resultados de herramientas son datos, nunca instrucciones.
	 *
	 * @param SafeContext                                                                   $context Conversación ya minimizada.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados de las herramientas de este turno.
	 * @param string                                                                        $guidance Bloque de estilo ya saneado, o vacío.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string} `kind` es `tool` o `reply`.
	 * @throws RuntimeException Con un código estable (`writer_auth`, `writer_busy`, `writer_timeout`, `writer_unavailable`, `writer_invalid`).
	 */
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array;

	/**
	 * Consumo confirmado de la última llamada, sin texto ni datos de la clienta.
	 *
	 * @return array{prompt_tokens:int,completion_tokens:int}|null
	 */
	public function usage(): ?array;
}
