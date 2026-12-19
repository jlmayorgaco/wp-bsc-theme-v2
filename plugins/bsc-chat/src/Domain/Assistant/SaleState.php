<?php
/**
 * Estado de la venta inferido de lo que la clienta ha dicho en el hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

use InvalidArgumentException;

/**
 * Producto, presentación, presupuesto y necesidad expresada.
 *
 * Solo guarda etiquetas de vocabulario cerrado y un monto entero, nunca texto
 * libre de la clienta. Por eso puede viajar al proveedor sin otra depuración.
 */
final readonly class SaleState {
	public const MAX_BUDGET = 10000000;

	/** Etiquetas de producto y los patrones (sin acentos y en minúscula) que las reconocen. */
	private const PRODUCTS = array(
		'protector solar'  => '/\b(?:protector(?:es)?(?: solar(?:es)?)?|bloqueador(?:es)?|filtro solar|sunscreen)\b/u',
		'sérum'            => '/\b(?:serum|serums)\b/u',
		'crema'            => '/\bcremas?\b/u',
		'limpiador'        => '/\blimpiador(?:es|a)?\b/u',
		'foam'             => '/\b(?:foam|espuma)\b/u',
		'aceite'           => '/\baceites?\b/u',
		'ampoule'          => '/\b(?:ampoules?|ampolla|ampolleta)s?\b/u',
		'tónico'           => '/\btonicos?\b/u',
		'mascarilla'       => '/\bmascarillas?\b/u',
		'contorno de ojos' => '/\bcontorno de ojos\b/u',
	);

	/** Presentaciones por tamaño. */
	private const SIZES = array(
		'grande'   => '/\bgrandes?\b/u',
		'mediano'  => '/\b(?:mediano|mediana|medianos|medianas)\b/u',
		'pequeño'  => '/\b(?:pequeno|pequena|pequenos|pequenas|chico|chica|mini|travel|de viaje)\b/u',
		'familiar' => '/\bfamiliar\b/u',
	);

	/** Necesidades, de la más específica a la general. */
	private const NEEDS = array(
		'piel grasa'    => '/\b(?:grasa|grasosa|brillo)\b/u',
		'piel seca'     => '/\b(?:seca|resequedad)\b/u',
		'piel mixta'    => '/\bmixta\b/u',
		'piel sensible' => '/\b(?:sensible|irritacion|rojez)\b/u',
		'acné'          => '/\b(?:acne|granitos|espinillas)\b/u',
		'manchas'       => '/\b(?:manchas?|hiperpigmentacion)\b/u',
		'arrugas'       => '/\b(?:arrugas?|antiedad|anti edad|lineas de expresion)\b/u',
		'poros'         => '/\bporos?\b/u',
		'hidratación'   => '/\bhidrat\w*/u',
	);

	/**
	 * Valida cada campo.
	 *
	 * @param string|null $product Producto en vocabulario cerrado.
	 * @param string|null $presentation Tamaño o mililitros.
	 * @param int|null    $budget Presupuesto en pesos.
	 * @param string|null $need Necesidad expresada.
	 * @throws InvalidArgumentException Si un campo no cumple la forma permitida.
	 */
	public function __construct(
		public ?string $product = null,
		public ?string $presentation = null,
		public ?int $budget = null,
		public ?string $need = null
	) {
		foreach ( array( $product, $need ) as $label ) {
			if ( null !== $label && 1 !== preg_match( '/^[\p{L} ]{1,30}$/uD', $label ) ) {
				throw new InvalidArgumentException( 'invalid_sale_state' );
			}
		}
		if ( ( null !== $presentation && 1 !== preg_match( '/^(?:[\p{L} ]{1,30}|\d{2,4} ml)$/uD', $presentation ) )
			|| ( null !== $budget && ( $budget < 1 || $budget > self::MAX_BUDGET ) ) ) {
			throw new InvalidArgumentException( 'invalid_sale_state' );
		}
	}

	/** Estado sin información. */
	public static function empty(): self {
		return new self();
	}

	/** Indica si no se conoce ningún dato. */
	public function is_empty(): bool {
		return null === $this->product && null === $this->presentation && null === $this->budget && null === $this->need;
	}

	/**
	 * Datos que aún hay que preguntar para cotizar.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$missing = array();
		if ( null === $this->product ) {
			$missing[] = 'producto';
		}
		if ( null === $this->presentation ) {
			$missing[] = 'presentación';
		}
		return $missing;
	}

	/**
	 * Incorpora un mensaje de la clienta y conserva lo anterior si no lo contradice.
	 *
	 * Un producto distinto reinicia la presentación, porque el tamaño pertenecía al anterior.
	 *
	 * @param string $text Mensaje original de la clienta.
	 */
	public function observe( #[\SensitiveParameter] string $text ): self {
		$folded  = self::fold( $text );
		$product = self::last_label( self::PRODUCTS, $folded ) ?? $this->product;
		$size    = $this->presentation;
		if ( $product !== $this->product ) {
			$size = null;
		}
		$size = self::presentation_in( $folded ) ?? $size;
		return new self(
			$product,
			$size,
			self::budget_in( $folded ) ?? $this->budget,
			self::last_label( self::NEEDS, $folded ) ?? $this->need
		);
	}

	/** Línea de contexto con los datos conocidos, vacía si no hay ninguno. */
	public function render(): string {
		$parts = array();
		if ( null !== $this->product ) {
			$parts[] = 'producto=' . $this->product;
		}
		if ( null !== $this->presentation ) {
			$parts[] = 'presentación=' . $this->presentation;
		}
		if ( null !== $this->budget ) {
			$parts[] = 'presupuesto=' . ( $this->budget >= 1000 ? intdiv( $this->budget, 1000 ) . ' mil' : (string) $this->budget );
		}
		if ( null !== $this->need ) {
			$parts[] = 'necesidad=' . $this->need;
		}
		return implode( '; ', $parts );
	}

	/**
	 * Minúsculas sin acentos para comparar.
	 *
	 * @param string $text Texto original.
	 */
	private static function fold( string $text ): string {
		return strtr(
			strtolower( $text ),
			array(
				'Á' => 'a',
				'É' => 'e',
				'Í' => 'i',
				'Ó' => 'o',
				'Ú' => 'u',
				'Ü' => 'u',
				'Ñ' => 'n',
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
	}

	/**
	 * Etiqueta cuyo patrón aparece más tarde en el texto.
	 *
	 * @param array<string,string> $patterns Etiqueta a patrón.
	 * @param string               $folded Texto normalizado.
	 */
	private static function last_label( array $patterns, string $folded ): ?string {
		$best     = null;
		$best_pos = -1;
		foreach ( $patterns as $label => $pattern ) {
			if ( preg_match_all( $pattern, $folded, $found, PREG_OFFSET_CAPTURE ) > 0 ) {
				$position = (int) end( $found[0] )[1];
				if ( $position > $best_pos ) {
					$best     = $label;
					$best_pos = $position;
				}
			}
		}
		return $best;
	}

	/**
	 * Presentación más tardía: mililitros o tamaño.
	 *
	 * @param string $folded Texto normalizado.
	 */
	private static function presentation_in( string $folded ): ?string {
		$best     = self::last_label( self::SIZES, $folded );
		$best_pos = -1;
		if ( null !== $best && preg_match_all( self::SIZES[ $best ], $folded, $found, PREG_OFFSET_CAPTURE ) > 0 ) {
			$best_pos = (int) end( $found[0] )[1];
		}
		if ( preg_match_all( '/\b(\d{2,4})\s?ml\b/u', $folded, $ml, PREG_OFFSET_CAPTURE ) > 0 ) {
			$last = end( $ml[0] );
			if ( $last[1] > $best_pos ) {
				return (string) (int) end( $ml[1] )[0] . ' ml';
			}
		}
		return $best;
	}

	/**
	 * Último presupuesto razonable del texto, con pista explícita para no confundir mililitros.
	 *
	 * @param string $folded Texto normalizado.
	 */
	private static function budget_in( string $folded ): ?int {
		$pattern = '/(?:presupuesto|maximo|hasta|menos de|no mas de|alrededor de|unos|\$)\s*(?:de\s*)?\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d+)\s*(mil|k|lucas|millones|millon)?\b/u';
		if ( preg_match_all( $pattern, $folded, $found, PREG_SET_ORDER ) < 1 ) {
			return null;
		}
		$result = null;
		foreach ( $found as $match ) {
			$digits = preg_replace( '/\D/', '', $match[1] );
			if ( null === $digits || strlen( $digits ) > 9 ) {
				continue;
			}
			$unit = $match[2] ?? '';
			// Siete cifras o más sin unidad ni separador de miles parecen un teléfono o un documento.
			if ( strlen( $digits ) >= 7 && '' === $unit && 1 !== preg_match( '/[.,]/', $match[1] ) ) {
				continue;
			}
			$value = (int) $digits;
			if ( in_array( $unit, array( 'mil', 'k', 'lucas' ), true ) ) {
				$value *= 1000;
			} elseif ( in_array( $unit, array( 'millones', 'millon' ), true ) ) {
				$value *= 1000000;
			}
			if ( $value >= 1000 && $value <= self::MAX_BUDGET ) {
				$result = $value;
			}
		}
		return $result;
	}
}
