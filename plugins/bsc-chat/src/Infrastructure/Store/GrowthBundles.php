<?php
/**
 * Lectura de candidatos comerciales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use Closure;

/** Resuelve IDs sugeridos por Growth contra el catálogo público actual. */
final readonly class GrowthBundles {
	/**
	 * Obtiene candidatos únicamente del proveedor configurado.
	 *
	 * @param Catalog $catalog Catálogo autorizado.
	 * @param Closure $ids Fuente de candidatos Growth y catálogo.
	 * @phpstan-param Closure(string):list<int> $ids
	 */
	public function __construct( private Catalog $catalog, private Closure $ids ) {}

	/**
	 * Solo admite productos simples verificables por ID.
	 *
	 * @param string $need Necesidad comercial.
	 * @return array<int,ProductOffer>
	 */
	public function offers( string $need ): array {
		$result = array();
		foreach ( array_slice( ( $this->ids )( $need ), 0, 40 ) as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $result[ $id ] ) ) {
				continue;
			}
			$offer = $this->catalog->find( $id );
			if ( null !== $offer && $offer->product_id === $id && $offer->available
				&& null === $offer->variation_id && null === $offer->variant_key && ! $offer->requires_variation ) {
				$result[ $id ] = $offer;
			}
		}
		return $result;
	}
}
