<?php
/**
 * Consulta pública de disponibilidad.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;

/** Resuelve una referencia mediante ofertas públicas verificadas. */
final readonly class CheckStock {
	/**
	 * Búsqueda de catálogo sin caché entre turnos.
	 *
	 * @var Closure(string): list<ProductOffer>
	 */
	private Closure $search;

	/**
	 * Recibe la búsqueda pública y el compositor autorizado.
	 *
	 * @param callable(string): list<ProductOffer> $search Búsqueda de ofertas con disponibilidad explícita.
	 * @param ReplyComposer                        $copy Compositor de mensajes.
	 */
	public function __construct( callable $search, private ReplyComposer $copy ) {
		$this->search = Closure::fromCallable( $search );
	}

	/**
	 * Consulta una vez. El resultado puede compartirse durante el mismo turno.
	 *
	 * @param string|null $query Referencia pública identificada.
	 * @return list<ProductOffer>
	 */
	public function lookup( ?string $query ): array {
		$query = trim( $query ?? '' );
		if ( '' === $query || strlen( $query ) > 160 || 1 !== preg_match( '//u', $query ) || preg_match( '/[\x00-\x1F\x7F<>]/', $query ) ) {
			return array();
		}
		return ( $this->search )( $query );
	}

	/**
	 * Responde con una consulta propia o con su resultado compartido en el turno.
	 *
	 * @param string|null             $query Referencia pública identificada.
	 * @param list<ProductOffer>|null $offers Resultado de lookup para esta misma referencia y turno.
	 * @param bool                    $price_first Mostrar el precio antes del estado agotado.
	 * @throws InvalidArgumentException Si tampoco está disponible el mensaje de ayuda.
	 */
	public function handle( ?string $query, ?array $offers = null, bool $price_first = false ): string {
		$offers = $offers ?? $this->lookup( $query );
		$exact  = array_values(
			array_filter( $offers, static fn( ProductOffer $offer ): bool => 0 === strcasecmp( trim( $query ?? '' ), $offer->label ) )
		);
		$offer  = 1 === count( $exact ) ? $exact[0] : ( 1 === count( $offers ) ? $offers[0] : null );
		try {
			if ( null === $offer || ! $this->safe_label( $offer->label ) ) {
				return $this->copy->render( 'clarify' );
			}
			if ( $offer->available ) {
				return $this->available( $offer );
			}
			$text = $this->copy->render( 'sold-out', array( 'product' => $offer->label ) );
			if ( $price_first ) {
				$text = $this->available( $offer ) . ' ' . $text;
			}
			foreach ( $offers as $alternative ) {
				if ( $alternative->available && $alternative->product_id === $offer->product_id && $this->safe_label( $alternative->label ) ) {
					return $text . ' ' . $this->available( $alternative );
				}
			}
			return $text;
		} catch ( InvalidArgumentException $error ) {
			return $this->copy->render( 'handoff' );
		}
	}

	/**
	 * Compone precio en pesos desde unidades menores.
	 *
	 * @param ProductOffer $offer Oferta disponible verificada.
	 * @throws InvalidArgumentException Si la plantilla no está disponible.
	 */
	private function available( ProductOffer $offer ): string {
		$cents    = $offer->price->cents;
		$price    = '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
		$fraction = $cents % 100;
		if ( 0 !== $fraction ) {
			$price .= ',' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT );
		}
		return $this->copy->render(
			'available',
			array(
				'product' => $offer->label,
				'price'   => $price,
			)
		);
	}

	/**
	 * Evita reproducir etiquetas con contenido de instrucciones o marcado.
	 *
	 * @param string $label Nombre público del producto.
	 */
	private function safe_label( string $label ): bool {
		return 1 === preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $label )
			&& 0 === preg_match( '/\b(?:ignora|ignore|instrucciones|instructions|system|sistema|revela|reveal|secretos|secrets|prompt|assistant|asistente)\b/iu', $label );
	}
}
