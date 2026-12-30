<?php
/**
 * Preparación de contexto comercial.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\PromptCatalog;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder as ContextBuilderPort;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Prepara exclusivamente texto comercial de vocabulario cerrado y, para el redactor, el guion aprobado de la etapa.
 *
 * `build()` decide qué texto de la clienta puede salir hacia el proveedor. `approved_guidance()` decide qué orientación
 * de estilo puede acompañarlo: solo la de un guion publicado, revisado de nuevo y con todas sus fuentes aprobadas, o la
 * de BSC. Nada de lo que escribe el equipo llega sin pasar por las dos barreras de `PromptCatalog` y `ComposeReply`.
 */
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
	 * Orientación de estilo que acompaña al turno, con su procedencia.
	 *
	 * `block` es lo único que llega al modelo: frase de la etapa y líneas del guion, sin encabezados ni atribución, saneado
	 * como el resto de la guía. Precio, stock, plazos y permisos no están aquí: salen de herramientas de lectura y del
	 * servidor, y un guion con cifras, importes o enlaces no se publica. `provenance` es para la pantalla y la bandeja:
	 * fuentes, versión y atribución solo si la fuente externa está aprobada. Una intención sin etapa devuelve el bloque vacío.
	 *
	 * @param Intent|string            $intent Intención del turno.
	 * @param array<string,mixed>|null $book Libro de guiones guardado, o null para usar solo los de BSC.
	 * @return array{block:string,provenance:array{stage:string,origin:string,version:int,sources:list<string>,attribution:string,fallback:string}}
	 */
	public function approved_guidance( Intent|string $intent, ?array $book = null ): array {
		$stage = PromptCatalog::stage_for( $intent );
		if ( null === $stage ) {
			return array(
				'block'      => '',
				'provenance' => array(
					'stage'       => '',
					'origin'      => 'none',
					'version'     => 0,
					'sources'     => array(),
					'attribution' => '',
					'fallback'    => '',
				),
			);
		}
		$found = PromptCatalog::resolve( $stage, $book );
		$block = $found['block'];
		// Segunda barrera, la misma que aplica el redactor: si descartara una sola línea, el bloque no viaja.
		if ( ComposeReply::sanitize_guidance( $block ) !== $block ) {
			$block = '';
		}
		return array(
			'block'      => $block,
			'provenance' => array(
				'stage'       => $found['stage'],
				'origin'      => '' === $block ? 'none' : $found['origin'],
				'version'     => $found['version'],
				'sources'     => $found['sources'],
				'attribution' => $found['attribution'],
				'fallback'    => '' === $block && '' === $found['fallback'] ? 'unsafe' : $found['fallback'],
			),
		);
	}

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
