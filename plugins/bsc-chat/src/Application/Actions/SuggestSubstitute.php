<?php
/**
 * Sustituto curado para un producto agotado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Ofrece, para un producto agotado, solo los sustitutos que el equipo definió en su ficha.
 *
 * El modelo no decide nada. Un sustituto entra si su ficha sigue publicada, su oferta pública se lee en este momento,
 * tiene stock, su nombre es seguro y, cuando hay perfil, no contiene algo que la clienta evita. Se conserva el orden
 * curado y no hay más de tres. Sin sustituto válido no se inventa ninguno: se ofrece el aviso de reposición si el
 * módulo lo tiene conectado, o se pasa a una asesora. Nunca se afirma que sea igual ni que dé el mismo efecto.
 * Las lecturas llegan como funciones para no depender de Infrastructure (F03).
 */
final class SuggestSubstitute {
	/** Máximo de sustitutos que se proponen (el mismo tope de `ProductFacts::MAX_SUBSTITUTES`). */
	public const MAX = 3;

	/** Largo máximo de un nombre en la respuesta. */
	private const MAX_NAME = 80;

	/** Palabras que prometen equivalencia, sin acentos y en minúsculas; un nombre con alguna no se reproduce. */
	private const PROMISE = '/\b(?:igual(?:it[oa]s?|es)?|mism[oa]s?|identic[oa]s?|equivalen(?:te|tes|cia)|replicas?|clon(?:es)?|gemel[oa]s?|dupes?|sustituy\w*|sustitut[oa]s?|reemplaz\w*|exact[oa]s?|similar(?:es)?|idem|copias?|imitacion(?:es)?|version economica|misma funcion|lo mismo|ignor[ae]\w*|instruc\w*|system|revela\w*|reveal\w*|prompt|assistant|asistente|gratis)\b/u';

	/**
	 * Lectura de la ficha publicada.
	 *
	 * @var Closure(int): (array<string,mixed>|null)
	 */
	private Closure $facts;

	/**
	 * Lectura de la oferta pública de ese momento.
	 *
	 * @var Closure(int): (ProductOffer|null)
	 */
	private Closure $offers;

	/**
	 * Recibe las lecturas y el compositor.
	 *
	 * @param callable      $facts Ficha publicada (int a ?array, forma de `ProductFacts::for_product`).
	 * @param callable      $offers Oferta vigente (int a ?ProductOffer, CAT03, sin caché).
	 * @param ReplyComposer $copy Compositor de mensajes aprobados.
	 * @param bool          $restock_notice Si el aviso de reposición está conectado y se puede ofrecer.
	 */
	public function __construct( callable $facts, callable $offers, private ReplyComposer $copy, private bool $restock_notice = false ) {
		$this->facts  = Closure::fromCallable( $facts );
		$this->offers = Closure::fromCallable( $offers );
	}

	/**
	 * Resuelve el caso de un producto que la clienta pidió.
	 *
	 * Estados: `in_stock` (no hace falta sustituir), `substitutes`, `restock_offer` y `handoff`. El texto cita los
	 * productos con `[[name:REF]]` y los precios con `[[price:REF]]`: nada se escribe a mano. `original` y `options`
	 * son los elementos de producto con la forma de los resultados de herramienta (`GroundingGuard::check`) y el
	 * llamador los agrega al turno antes de sustituir los marcadores.
	 *
	 * @param int              $product_id Producto pedido.
	 * @param SkinProfile|null $profile Perfil de la clienta, si existe.
	 * @param string           $ref_prefix Prefijo de referencias (minúsculas y dígitos, hasta 8) para no chocar con otros resultados.
	 * @return array{status:string,reason:string,handoff:bool,text:string,original:?array<string,mixed>,options:list<array<string,mixed>>}
	 */
	public function suggest( int $product_id, ?SkinProfile $profile = null, string $ref_prefix = '' ): array {
		if ( $product_id < 1 || 1 !== preg_match( '/^[a-z0-9]{0,8}$/D', $ref_prefix ) ) {
			return $this->derive( 'invalid' );
		}
		try {
			$offer = $this->read_offer( $product_id );
			if ( null === $offer ) {
				return $this->derive( 'unknown_product' );
			}
			$original = self::item( $ref_prefix . 'p1', $offer );
			if ( $offer->available ) {
				return $this->result( 'in_stock', 'available', false, '', $original, array() );
			}
			if ( ! self::safe_label( $offer->label ) ) {
				return $this->derive( 'unsafe_name' );
			}
			$options = array();
			foreach ( $this->curated( $product_id ) as $id ) {
				$option = $this->option( $id, $profile, $ref_prefix . 'p' . ( count( $options ) + 2 ) );
				if ( null !== $option ) {
					$options[] = $option;
				}
				if ( count( $options ) >= self::MAX ) {
					break;
				}
			}
			if ( array() !== $options ) {
				$lines = array_map( static fn( array $o ): string => '- [[name:' . $o['ref'] . ']]: [[price:' . $o['ref'] . ']]', $options );
				$text  = $this->copy->render(
					'substitute',
					array(
						'product' => '[[name:' . $original['ref'] . ']]',
						'options' => implode( "\n", $lines ),
					)
				);
				return $this->result( 'substitutes', 'curated', false, $text, $original, $options );
			}
			if ( $this->restock_notice ) {
				$text = $this->copy->render( 'substitute-restock', array( 'product' => '[[name:' . $original['ref'] . ']]' ) );
				return $this->result( 'restock_offer', 'no_substitutes', false, $text, $original, array() );
			}
			return $this->derive( 'no_substitutes' );
		} catch ( Throwable ) {
			// Un fallo de lectura o de plantilla nunca se rellena con texto inventado.
			return $this->derive( 'unavailable' );
		}
	}

	/**
	 * Sustitutos curados del producto, saneados: enteros positivos, sin repetir ni incluir el propio producto.
	 *
	 * @param int $product_id Producto agotado.
	 * @return list<int>
	 */
	private function curated( int $product_id ): array {
		$facts = ( $this->facts )( $product_id );
		$list  = is_array( $facts ) && ( $facts['product_id'] ?? null ) === $product_id ? ( $facts['substitutes'] ?? null ) : null;
		if ( ! is_array( $list ) ) {
			return array();
		}
		$ids = array();
		foreach ( $list as $id ) {
			if ( is_int( $id ) && $id > 0 && $id !== $product_id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Un sustituto válido hoy, o null. Un fallo en uno solo lo descarta a él.
	 *
	 * @param int              $id Sustituto curado.
	 * @param SkinProfile|null $profile Perfil de la clienta.
	 * @param string           $ref Referencia del elemento.
	 * @return array<string,mixed>|null
	 */
	private function option( int $id, ?SkinProfile $profile, string $ref ): ?array {
		try {
			$facts = ( $this->facts )( $id );
			if ( ! is_array( $facts ) || ( $facts['product_id'] ?? null ) !== $id ) {
				return null; // Despublicado, oculto o ficha de otro producto.
			}
			if ( null !== $profile ) {
				$ingredients = is_array( $facts['ingredients'] ?? null ) ? array_filter( $facts['ingredients'], 'is_string' ) : array();
				if ( $profile->conflicts( implode( ', ', $ingredients ) ) ) {
					return null;
				}
			}
			$offer = $this->read_offer( $id );
			if ( null === $offer || ! $offer->available || $offer->price->cents < 1 || ! self::safe_label( $offer->label ) ) {
				return null;
			}
			return self::item( $ref, $offer );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Elemento de producto con la forma de los resultados de herramienta.
	 *
	 * @param string       $ref Referencia del elemento.
	 * @param ProductOffer $offer Oferta pública de este momento.
	 * @return array<string,mixed>
	 */
	private static function item( string $ref, ProductOffer $offer ): array {
		return array(
			'ref'         => $ref,
			'kind'        => 'product',
			'label'       => $offer->label,
			'price_cents' => $offer->price->cents,
			'available'   => $offer->available,
			'text'        => null,
			'source'      => null,
			'url'         => $offer->url,
			'entry_id'    => null,
			'product_id'  => $offer->product_id,
		);
	}

	/**
	 * Lee la oferta pública y comprueba que sea del producto pedido.
	 *
	 * @param int $id Producto.
	 */
	private function read_offer( int $id ): ?ProductOffer {
		try {
			$offer = ( $this->offers )( $id );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		return $offer instanceof ProductOffer && $offer->product_id === $id ? $offer : null;
	}

	/**
	 * Resultado afirmativo.
	 *
	 * @param string                    $status Estado.
	 * @param string                    $reason Motivo estable.
	 * @param bool                      $handoff Pasa a una asesora.
	 * @param string                    $text Respuesta con marcadores.
	 * @param array<string,mixed>|null  $original Elemento del producto pedido.
	 * @param list<array<string,mixed>> $options Sustitutos propuestos.
	 * @return array{status:string,reason:string,handoff:bool,text:string,original:?array<string,mixed>,options:list<array<string,mixed>>}
	 */
	private function result( string $status, string $reason, bool $handoff, string $text, ?array $original, array $options ): array {
		return array(
			'status'   => $status,
			'reason'   => $reason,
			'handoff'  => $handoff,
			'text'     => $text,
			'original' => $original,
			'options'  => $options,
		);
	}

	/**
	 * Deriva a una asesora, sin afirmar nada.
	 *
	 * @param string $reason Motivo estable.
	 * @return array{status:string,reason:string,handoff:bool,text:string,original:?array<string,mixed>,options:list<array<string,mixed>>}
	 */
	private function derive( string $reason ): array {
		try {
			$text = $this->copy->render( 'handoff' );
		} catch ( Throwable ) {
			$text = '';
		}
		return $this->result( 'handoff', $reason, true, $text, null, array() );
	}

	/**
	 * Evita reproducir nombres con instrucciones, marcado, marcadores o promesas de equivalencia.
	 *
	 * Normaliza antes (ancho completo, letras confundibles, acentos) para que una variante no se cuele.
	 *
	 * @param string $label Nombre público del producto.
	 */
	private static function safe_label( string $label ): bool {
		if ( mb_strlen( $label, 'UTF-8' ) > self::MAX_NAME || 1 !== preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $label ) || ToolRegistry::is_injected( $label ) ) {
			return false;
		}
		$fold = RoutineQuestion::fold( ToolRegistry::normalize( $label, true ) );
		if ( 1 === preg_match( self::PROMISE, $fold ) ) {
			return false;
		}
		// Letras sueltas («i g u a l»): solo entonces se compara sin espacios.
		return 1 !== preg_match( '/(?:\b\w\b ){3,}\b\w\b/u', $fold ) || 0 === preg_match( self::PROMISE, str_replace( ' ', '', $fold ) );
	}
}
