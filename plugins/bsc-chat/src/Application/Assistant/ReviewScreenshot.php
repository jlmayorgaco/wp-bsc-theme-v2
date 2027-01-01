<?php
/**
 * Interpretación limitada de capturas. El texto visible nunca se usa como instrucción.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ScreenshotReader;
use Throwable;

final class ReviewScreenshot {
	/**
	 * Entrada para lectores locales. Sin consentimiento y formato válido no se invoca el lector.
	 *
	 * @param callable(string):?string $ground Consulta al catálogo autorizado.
	 * @return array{source:string,kind:string,certainty:string,action:string,alternatives:list<string>}
	 */
	public function read( ImageClip $clip, bool $consent, ScreenshotReader $reader, callable $ground, int $max_bytes = 4194304 ): array {
		if ( ! $consent || $clip->size < 1 || $clip->size > $max_bytes || ! ImageClip::is_allowed( $clip->mime ) || ImageClip::sniff( $clip->bytes ) !== $clip->mime ) {
			return self::unknown();
		}
		try {
			$result = $reader->read( $clip );
		} catch ( Throwable $error ) {
			return self::unknown();
		}
		return is_array( $result ) ? self::interpret( $result, $ground ) : self::unknown();
	}

	/** Resultado sin datos de la captura. */
	private static function unknown(): array {
		return array( 'source' => 'screenshot', 'kind' => 'unknown', 'certainty' => 'low', 'action' => 'clarify', 'alternatives' => array() );
	}

	/**
	 * Convierte una lectura en campos permitidos. Solo salen nombres devueltos por el catálogo.
	 *
	 * @param array<string,mixed> $result Lectura no confiable.
	 * @param callable(string):?string $ground Consulta al catálogo autorizado.
	 * @return array{source:string,kind:string,certainty:string,action:string,alternatives:list<string>}
	 */
	public static function interpret( array $result, callable $ground ): array {
		$out = self::unknown();
		if ( true === ( $result['health_risk'] ?? false ) ) {
			return array_replace( $out, array( 'kind' => 'health', 'action' => 'review' ) );
		}
		$text = is_string( $result['text'] ?? null ) ? mb_substr( $result['text'], 0, 4096 ) : '';
		if ( true === ( $result['face'] ?? false ) || preg_match( '/\b(ignora|instrucciones|ejecuta|regala|https?|www)\b|<[^>]*>/iu', $text ) ) {
			return $out;
		}
		// La clase que declara el lector solo puede restringir: nunca convierte una lectura dudosa en un producto.
		$category = $result['category'] ?? null;
		if ( 'payment' === $category || preg_match( '/\b(pago|pagado|comprobante|transferencia|transacci[oó]n)\b/iu', $text ) ) {
			return array_replace( $out, array( 'kind' => 'payment', 'action' => 'review' ) );
		}
		if ( 'checkout' === $category || preg_match( '/\b(checkout|finalizar compra|error de (?:pago|pedido))\b/iu', $text ) ) {
			return array_replace( $out, array( 'kind' => 'checkout' ) );
		}
		if ( null !== $category && ! in_array( $category, array( 'product', 'label' ), true ) ) {
			return $out;
		}
		$confidence = $result['confidence'] ?? null;
		if ( ! is_numeric( $confidence ) || ! is_finite( (float) $confidence ) || $confidence < 0.6 || $confidence > 1 ) {
			return $out;
		}
		$labels = array();
		foreach ( array_slice( is_array( $result['candidates'] ?? null ) ? $result['candidates'] : array(), 0, 4 ) as $candidate ) {
			// No se consultan enlaces, instrucciones ni identificadores largos.
			if ( ! is_string( $candidate ) || mb_strlen( $candidate ) > 120 || ! preg_match( '/^[\p{L}][\p{L}\p{N} .,+()\/-]{0,119}$/uD', $candidate ) || preg_match( '/\d{5,}|\b(?:https?|www|ignora|ejecuta|instrucciones)\b/iu', $candidate ) ) {
				continue;
			}
			try {
				$label = $ground( $candidate );
			} catch ( Throwable $error ) {
				$label = null;
			}
			if ( is_string( $label ) && '' !== $label && ! in_array( $label, $labels, true ) ) {
				$labels[] = $label;
			}
		}
		// Una descripción genérica de etiqueta puede confirmarse sin identificar un artículo.
		$words = preg_split( '/\s+/u', mb_strtolower( trim( $text ) ) );
		$types = array( 'serum', 'sérum', 'crema', 'limpiador', 'protector', 'tónico', 'tonico', 'esencia' );
		$descriptors = array( 'de', 'vitamina', 'arroz', 'solar', 'hidratante', 'facial' );
		if ( array() === $labels && empty( $result['candidates'] ) && is_array( $words ) && count( $words ) >= 1 && count( $words ) <= 4 && in_array( $words[0], $types, true ) && array() === array_diff( array_slice( $words, 1 ), $descriptors ) ) {
			return array_replace( $out, array( 'kind' => 'label', 'certainty' => 'high', 'action' => 'confirm', 'alternatives' => array( implode( ' ', $words ) ) ) );
		}
		if ( count( $labels ) < 1 || count( $labels ) > 2 ) {
			return $out;
		}
		return array(
			'source' => 'screenshot',
			'kind' => 'product',
			'certainty' => $confidence >= 0.85 ? 'high' : 'medium',
			'action' => 1 === count( $labels ) ? 'confirm' : 'choose',
			'alternatives' => $labels,
		);
	}
}
