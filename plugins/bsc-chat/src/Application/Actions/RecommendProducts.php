<?php
/**
 * Recomendaciones sobre ofertas públicas verificadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use Closure;

/** Selecciona ofertas a partir de referencias autorizadas. */
final readonly class RecommendProducts {
	/**
	 * Recibe una fuente de productos disponibles del catálogo.
	 *
	 * @param Closure $candidates Fuente de candidatos verificados.
	 */
	public function __construct( private Closure $candidates ) {}

	/**
	 * Devuelve hasta dos opciones dentro del límite en COP minor.
	 *
	 * @param string $need Necesidad comercial no médica.
	 * @param int    $budget Presupuesto en unidades menores.
	 * @param int[]  $owned IDs ya adquiridos.
	 * @param int[]  $proposal IDs propuestos por el modelo en orden de preferencia.
	 * @return list<\BSC\Chat\Domain\Sales\ProductOffer>
	 */
	public function handle( string $need, int $budget, array $owned, array $proposal ): array {
		if ( ! trim( $need ) || $budget < 1 || preg_match( '/diagn[oó]st|tratam|cura|embaraz|alerg|dermatit|garantiz|promesa/iu', $need )
			|| count( $proposal ) > 10 ) {
			return array();
		}
		$allowed = ( $this->candidates )( $need );
		$result  = array();
		foreach ( $proposal as $id ) {
			if ( ! is_int( $id ) || ! isset( $allowed[ $id ] ) || in_array( $id, $owned, true ) || isset( $result[ $id ] ) ) {
				continue;
			}
			$offer = $allowed[ $id ];
			if ( $offer->available && $id === $offer->product_id && $offer->price->cents <= $budget ) {
				$result[ $id ] = $offer;
			}
			if ( count( $result ) === 2 ) {
				break;
			}
		}
		return array_values( $result );
	}
}
