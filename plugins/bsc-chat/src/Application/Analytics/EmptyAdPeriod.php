<?php
/**
 * Período publicitario sin filas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use RuntimeException;

/**
 * El proveedor respondió completo y sin error, pero sin ningún anuncio en el período. Es distinto de un fallo de
 * transporte, permiso o paginación, que nunca permiten avanzar el punto de control.
 */
final class EmptyAdPeriod extends RuntimeException {}
