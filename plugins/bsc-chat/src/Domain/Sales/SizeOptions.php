<?php
/**
 * Presentaciones verificables para una comparación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use BSC\Chat\Domain\Inbox\Conversation;

/** Dos ofertas del turno con volumen y fórmula confirmados por el catálogo. */
final readonly class SizeOptions {
	/**
	 * Recibe metadatos de presentación verificados por el llamador.
	 *
	 * @param string       $thread_id Hilo consultado.
	 * @param int          $version Versión consultada.
	 * @param ProductOffer $first Primera oferta.
	 * @param int|null     $first_ml Volumen verificable en ml.
	 * @param string       $first_formula Identificador de fórmula.
	 * @param ProductOffer $second Segunda oferta.
	 * @param int|null     $second_ml Volumen verificable en ml.
	 * @param string       $second_formula Identificador de fórmula.
	 */
	public function __construct(
		public string $thread_id,
		public int $version,
		public ProductOffer $first,
		public ?int $first_ml,
		public string $first_formula,
		public ProductOffer $second,
		public ?int $second_ml,
		public string $second_formula
	) {}

	/**
	 * Comprueba vigencia, identidad, stock y límites de cálculo.
	 *
	 * @param Conversation $thread Hilo actual.
	 */
	public function usable_for( Conversation $thread ): bool {
		$a = $this->first;
		$b = $this->second;
		return $thread->id === $this->thread_id && $thread->version === $this->version
			&& $a->available && $b->available && $a->price->currency === $b->price->currency
			&& ( $a->product_id !== $b->product_id || $a->variation_id !== $b->variation_id )
			&& '' !== trim( $this->first_formula ) && $this->first_formula === $this->second_formula
			&& null !== $this->first_ml && null !== $this->second_ml
			&& $this->first_ml > 0 && $this->second_ml > 0
			&& $this->first_ml <= 1000000 && $this->second_ml <= 1000000
			&& $this->first_ml !== $this->second_ml
			&& $a->price->cents > 0 && $b->price->cents > 0
			&& $a->price->cents <= intdiv( PHP_INT_MAX, 1000000 )
			&& $b->price->cents <= intdiv( PHP_INT_MAX, 1000000 );
	}

	/**
	 * Ordena ofertas verificadas por precio total o por volumen.
	 *
	 * @param bool $per_ml Comparar valor por ml.
	 * @return array{ProductOffer, ProductOffer}|null
	 */
	public function ranked( bool $per_ml ): ?array {
		if ( null === $this->first_ml || null === $this->second_ml || $this->first_ml < 1 || $this->second_ml < 1
			|| $this->first_ml > 1000000 || $this->second_ml > 1000000
			|| $this->first->price->cents > intdiv( PHP_INT_MAX, 1000000 )
			|| $this->second->price->cents > intdiv( PHP_INT_MAX, 1000000 ) ) {
			return null;
		}
		$left  = $this->first->price->cents * ( $per_ml ? $this->second_ml : 1 );
		$right = $this->second->price->cents * ( $per_ml ? $this->first_ml : 1 );
		if ( $left === $right ) {
			return null;
		}
		return $left < $right ? array( $this->first, $this->second ) : array( $this->second, $this->first );
	}

	/**
	 * Volumen de una oferta perteneciente a estas opciones.
	 *
	 * @param ProductOffer $offer Oferta original.
	 */
	public function volume( ProductOffer $offer ): ?int {
		return $offer === $this->first ? $this->first_ml : ( $offer === $this->second ? $this->second_ml : null );
	}
}
