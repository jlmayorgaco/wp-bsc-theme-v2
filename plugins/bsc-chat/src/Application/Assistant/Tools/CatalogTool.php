<?php
/**
 * Herramienta de lectura: catálogo, precio y stock.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Application\Actions\CheckStock;

/** Consulta ofertas públicas de la tienda. No escribe nada. */
final readonly class CatalogTool {
	public const NAME = 'catalog';

	/** Máximo de ofertas que viajan al redactor. */
	private const MAX_ITEMS = 5;

	/**
	 * Recibe la consulta pública de disponibilidad.
	 *
	 * @param CheckStock $stock Búsqueda de ofertas del catálogo.
	 */
	public function __construct( private CheckStock $stock ) {}

	/**
	 * Busca ofertas por referencia pública. Una etiqueta con aspecto de instrucción se descarta.
	 *
	 * @param array<string,string> $args Solo `query`.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 */
	public function run( array $args, ?\Closure $remember = null ): array {
		$items = array();
		foreach ( $this->stock->lookup( $args['query'] ?? null ) as $offer ) {
			if ( count( $items ) >= self::MAX_ITEMS ) {
				break;
			}
			if ( ToolRegistry::is_injected( $offer->label ) || 1 !== preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $offer->label ) ) {
				continue;
			}
			$ref = 'p' . ( count( $items ) + 1 );
			if ( null !== $remember && $offer->available ) {
				$remember( $ref, $offer );
			}
			$items[] = array(
				'ref'         => $ref,
				'kind'        => 'product',
				'label'       => $offer->label,
				'price_cents' => $offer->price->cents,
				'available'   => $offer->available,
				'text'        => null,
				'source'      => null,
				'url'         => $offer->url,
				'entry_id'    => null,
			);
		}
		return array(
			'tool'       => self::NAME,
			'empty'      => array() === $items,
			'confidence' => array() === $items ? 0.0 : 1.0,
			'items'      => $items,
		);
	}
}
