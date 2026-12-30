<?php
/**
 * Registro de plantillas de Meta que usa el envío de plantillas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Reserva el nombre, anota la respuesta de Meta y marca los envíos fallidos. */
interface TemplateStore {
	/** Categorías que se registran. */
	public const CATEGORIES = array( 'MARKETING', 'UTILITY' );

	/**
	 * Reserva el nombre antes de hablar con Meta.
	 *
	 * @param array{name:string,category:string,language:string,draft_id:string,text:string,variables:list<string>} $template Plantilla.
	 * @param int                                                                                                   $now Instante UTC.
	 * @return string `reserved`, `retry` o `exists`.
	 * @throws \BSC\Chat\Application\OperationRejected `invalid_request`, `conflict` o `unavailable`.
	 */
	public function reserve( array $template, int $now ): string;

	/**
	 * Anota la respuesta de Meta al envío.
	 *
	 * @param string      $name Plantilla reservada.
	 * @param string      $meta_id Identificador de Meta.
	 * @param string      $status Estado de Meta.
	 * @param string|null $category Categoría con la que Meta la dejó.
	 * @param int         $now Instante UTC.
	 * @throws \BSC\Chat\Application\OperationRejected `not_found`, `conflict`, `invalid_request` o `unavailable`.
	 */
	public function submitted( string $name, string $meta_id, string $status, ?string $category, int $now ): void;

	/**
	 * Marca que el envío a Meta falló, para poder reintentarlo.
	 *
	 * @param string $name Plantilla reservada.
	 * @param int    $now Instante UTC.
	 * @throws \BSC\Chat\Application\OperationRejected `not_found`, `conflict` o `unavailable`.
	 */
	public function submit_failed( string $name, int $now ): void;
}
