<?php
/**
 * Límite transaccional para operaciones del núcleo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface UnitOfWork {
	/**
	 * Ejecuta la operación y confirma sus escrituras juntas. Ante un error revierte y lo propaga.
	 *
	 * @template T
	 * @param callable(): T $operation Operación sin efectos externos.
	 * @return T
	 */
	public function run( callable $operation ): mixed;

	/**
	 * Participa en la operación exterior o crea una nueva si no hay ninguna activa.
	 *
	 * @template T
	 * @param callable(): T $operation Cambios sin efectos externos.
	 * @return T
	 */
	public function run_or_join( callable $operation ): mixed;
}
