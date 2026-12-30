<?php
/**
 * Orientación comercial a partir de hechos del turno.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\SizeOptions;
use BSC\Chat\Ports\ReplyComposer;
use InvalidArgumentException;

/** Selecciona textos comerciales con precios del catálogo. */
final readonly class Advise {
	/**
	 * Recibe el compositor de textos.
	 *
	 * @param ReplyComposer $copy Compositor autorizado.
	 */
	public function __construct( private ReplyComposer $copy ) {}

	/**
	 * Responde al motivo identificado. La compra requiere revisión posterior.
	 *
	 * @param Intent           $intent Intención validada.
	 * @param Conversation     $thread Hilo actual.
	 * @param SizeOptions|null $sizes Ofertas recién consultadas.
	 * @param SafeContext      $context Texto autorizado.
	 * @param Money|null       $budget Tope explícito verificado para el turno.
	 * @throws InvalidArgumentException Para una intención ajena a ventas.
	 */
	public function handle( Intent $intent, Conversation $thread, ?SizeOptions $sizes, SafeContext $context, ?Money $budget = null ): string {
		if ( Intent::CompareSizes !== $intent && Intent::LowerSpend !== $intent ) {
			$template = match ( $intent ) {
				Intent::Explore => 'explore',
				Intent::PriceConcern => 'price-concern',
				Intent::Pause => 'pause',
				Intent::Decline => 'decline-offer',
				Intent::Buy => 'buy',
				default => throw new InvalidArgumentException( 'not_sales' ),
			};
			return $this->copy->render( $template );
		}
		if ( null === $sizes || ! $sizes->usable_for( $thread )
			|| ( null === $budget && preg_match( '/\d|\$|\b(?:mil|pesos|presupuesto|envío|domicilio)\b/iu', $context->text ) )
			|| ( null !== $budget && ( 'COP' !== $budget->currency
				|| max( $sizes->first->price->cents, $sizes->second->price->cents ) > $budget->cents ) ) ) {
			return $this->copy->render( 'handoff' );
		}
		$per_ml = Intent::CompareSizes === $intent;
		$ranked = $sizes->ranked( $per_ml );
		if ( null === $ranked ) {
			return $this->copy->render( 'handoff' );
		}
		list( $best, $other ) = $ranked;
		if ( ! $this->safe_label( $best->label ) || ! $this->safe_label( $other->label ) ) {
			return $this->copy->render( 'handoff' );
		}
		$data = array(
			'best'        => $best->label,
			'price'       => $this->amount( $best->price->cents ),
			'other'       => $other->label,
			'other_price' => $this->amount( $other->price->cents ),
		);
		if ( $per_ml ) {
			$volume       = $sizes->volume( $best );
			$other_volume = $sizes->volume( $other );
			if ( null === $volume || null === $other_volume || $volume < 1 || $other_volume < 1 ) {
				return $this->copy->render( 'handoff' );
			}
			$data['volume']     = (string) $volume;
			$data['unit']       = $this->amount( intdiv( $best->price->cents + intdiv( $volume, 2 ), $volume ), true );
			$data['other_unit'] = $this->amount( intdiv( $other->price->cents + intdiv( $other_volume, 2 ), $other_volume ), true );
		}
		return $this->copy->render( $per_ml ? 'compare-sizes' : 'lower-spend', $data );
	}

	/**
	 * Formatea centavos sin cálculos de coma flotante.
	 *
	 * @param int  $cents Centavos.
	 * @param bool $fraction Mostrar siempre decimales.
	 */
	private function amount( int $cents, bool $fraction = false ): string {
		$whole = (string) intdiv( $cents, 100 );
		$whole = (string) preg_replace( '/\B(?=(\d{3})+(?!\d))/', '.', $whole );
		$rest  = $cents % 100;
		return '$' . $whole . ( $fraction || 0 !== $rest ? ',' . str_pad( (string) $rest, 2, '0', STR_PAD_LEFT ) : '' );
	}

	/**
	 * Limita etiquetas públicas a texto de producto.
	 *
	 * @param string $label Etiqueta de catálogo.
	 */
	private function safe_label( string $label ): bool {
		return 1 === preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $label )
			&& 0 === preg_match( '/\b(?:ignora|ignore|instrucciones|instructions|system|sistema|revela|reveal|secretos|secrets|prompt|assistant|asistente)\b/iu', $label );
	}
}
