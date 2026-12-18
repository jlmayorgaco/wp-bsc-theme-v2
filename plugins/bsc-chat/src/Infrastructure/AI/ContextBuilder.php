<?php
/**
 * Preparación de contexto comercial.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder as ContextBuilderPort;
use InvalidArgumentException;
use SensitiveParameter;

/** Prepara exclusivamente texto comercial de vocabulario cerrado. */
final class ContextBuilder implements ContextBuilderPort {
	public const VERSION = 1;

	private const WORDS = array(
		'hola',
		'buenos',
		'buenas',
		'días',
		'tardes',
		'noches',
		'gracias',
		'sí',
		'si',
		'no',
		'tienen',
		'tiene',
		'hay',
		'queda',
		'quedan',
		'disponible',
		'disponibilidad',
		'precio',
		'cuánto',
		'cuesta',
		'vale',
		'crema',
		'cremas',
		'serum',
		'sérum',
		'limpiador',
		'protector',
		'solar',
		'aceite',
		'centella',
		'ampoule',
		'foam',
		'producto',
		'productos',
		'rutina',
		'quiero',
		'comprar',
		'comprarlo',
		'comprarla',
		'enlace',
		'link',
		'comparar',
		'tamaños',
		'presentaciones',
		'menor',
		'total',
		'por',
		'ml',
		'más',
		'barato',
		'caro',
		'prefiero',
		'pensarlo',
		'persona',
		'asesora',
		'asesor',
		'hablar',
		'con',
		'para',
		'el',
		'la',
		'un',
		'una',
		'de',
		'del',
		'me',
		'les',
		'qué',
		'es',
		'está',
		'busco',
		'empezar',
		'mi',
		'este',
		'esta',
		'ahora',
		'ayuda',
		'opciones',
	);

	/**
	 * Rechaza texto que no pueda verificarse íntegramente contra la lista pública.
	 *
	 * @param string $text Texto entrante sin autorización implícita.
	 * @throws InvalidArgumentException Si la entrada contiene datos desconocidos o privados.
	 */
	public function build( #[SensitiveParameter] string $text ): SafeContext {
		if ( strlen( $text ) > SafeContext::MAX_BYTES || 1 !== preg_match( '/^[\p{L}\s¿?¡!.,]+$/uD', $text ) ) {
			throw new InvalidArgumentException( 'context_v1_invalid_shape' );
		}
		$words = preg_split( '/[\s¿?¡!.,]+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $words || array() === $words ) {
			throw new InvalidArgumentException( 'context_v1_empty' );
		}
		foreach ( $words as $word ) {
			$word = strtr(
				strtolower( $word ),
				array(
					'Á' => 'á',
					'É' => 'é',
					'Í' => 'í',
					'Ó' => 'ó',
					'Ú' => 'ú',
					'Ñ' => 'ñ',
				)
			);
			if ( ! in_array( $word, self::WORDS, true ) ) {
				throw new InvalidArgumentException( 'context_v1_unknown_word' );
			}
		}
		return new SafeContext( trim( $text ) );
	}
}
