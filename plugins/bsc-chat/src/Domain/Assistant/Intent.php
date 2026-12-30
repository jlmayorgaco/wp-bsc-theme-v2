<?php
/**
 * Vocabulario compartido de intenciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/**
 * Los valores son el contrato v1. Para ampliarlo, añadir un valor sin renombrar
 * los existentes y actualizar conjuntamente el prompt, la política y sus pruebas.
 */
enum Intent: string {
	case Greet        = 'greeting';
	case Stock        = 'stock';
	case Human        = 'human';
	case Other        = 'other';
	case Explore      = 'explore';
	case PriceConcern = 'price_concern';
	case CompareSizes = 'compare_sizes';
	case LowerSpend   = 'lower_spend';
	case Pause        = 'pause';
	case Decline      = 'decline_offer';
	case Buy          = 'buy';

	public const VOCABULARY_VERSION = 1;

	/**
	 * Acepta únicamente un objeto JSON con una etiqueta literal conocida.
	 * La forma restringida también rechaza claves duplicadas.
	 *
	 * @param string $json Contenido del clasificador.
	 */
	public static function from_response( string $json ): ?self {
		if ( strlen( $json ) > 256 || ! preg_match( '/^[ \t\n\r]*\{[ \t\n\r]*"intent"[ \t\n\r]*:[ \t\n\r]*"([a-z_]+)"[ \t\n\r]*\}[ \t\n\r]*$/D', $json, $matches ) ) {
			return null;
		}
		return self::tryFrom( $matches[1] );
	}
}
