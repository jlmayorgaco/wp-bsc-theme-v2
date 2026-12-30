<?php
/** Validación de un nombre leído de una foto contra las ofertas de la tienda. */
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Sales\ProductOffer;

final class MatchProductName {
	/** @param list<ProductOffer> $offers */
	public static function available( string $candidate, array $offers ): ?string {
		return self::offer( $candidate, $offers )?->label;
	}

	/** @param list<ProductOffer> $offers */
	public static function offer( string $candidate, array $offers ): ?ProductOffer {
		$name = mb_strtolower( trim( $candidate ) );
		if ( '' === $name || mb_strlen( $name ) > 128 ) {
			return null;
		}
		$exact   = array();
		$partial = array();
		foreach ( $offers as $offer ) {
			$label = mb_strtolower( trim( $offer->label ) );
			if ( $name === $label ) {
				$exact[] = $offer;
			} elseif ( mb_strlen( $name ) >= 5 && str_contains( $label, $name ) ) {
				$partial[] = $offer;
			}
		}
		// Una coincidencia agotada o ambigua nunca se sustituye por la primera alternativa.
		$matches = $exact ?: $partial;
		return 1 === count( $matches ) && $matches[0]->available ? $matches[0] : null;
	}
}
