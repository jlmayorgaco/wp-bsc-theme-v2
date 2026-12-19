<?php
/**
 * Sugerencia del paso de rutina que le falta a un carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Knowledge\CheckCompatibility;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use Throwable;

/**
 * Ofrece un solo producto para el paso de rutina que falta, solo con datos curados y stock de hoy.
 *
 * El modelo no decide nada. El paso de cada línea sale de su ficha (ADM04). Un candidato entra si tiene ficha
 * publicada del paso que falta, oferta pública con stock leída en este momento, nombre seguro y cabe en el presupuesto.
 * La compatibilidad con cada línea del carrito la decide `CheckCompatibility` (IA20): un par curado como «evitar», un
 * una familia sensible (retinoide, ácido, vitamina C) sin par curado, un
 * ingrediente que la clienta evita o cualquier dato faltante dejan fuera al candidato. Se escoge el más barato (a
 * igualdad, el de menor identificador). Sin candidato válido no se dice nada.
 *
 * Es una oferta, no presión: una sola sugerencia por carrito, y después de ofrecerla o de un «no, gracias»
 * (`decline()`) no se vuelve a hacer en ese carrito, aunque cambie su contenido. Si no se puede leer o dejar esa marca,
 * no se sugiere. Las lecturas llegan como funciones para no depender de Infrastructure (F03).
 *
 * El texto sale siempre de las plantillas `complete-routine` y, si procede, `compatibility` y `compatibility-separate`
 * (IA20): nunca se compone dentro de un turno redactado ni lo escribe un modelo. Cita producto y precio con
 * `[[name:REF]]` y `[[price:REF]]`: nada se escribe a mano. `options` trae el elemento del candidato y, cuando la
 * indicación de un par alternado cita una línea del carrito, el de esa línea, con la forma de los resultados de
 * herramienta (`GroundingGuard::check`). El llamador los agrega al turno antes de sustituir los marcadores. Un par
 * `alternate` suma la indicación curada del momento de uso; un producto solo de noche frente al protector suma la
 * frase de `compatibility-separate`.
 *
 * Deuda: `safe_label` es copia fiel del filtro de NEG01 (`SuggestSubstitute`). Hay que unificarlo en un solo lugar y
 * endurecerlo contra tono comercial («el mejor», «garantiza», «100 % original») y afirmaciones de salud («cura»).
 */
final class CompleteRoutine {
	/** Pasos que se completan, por prioridad. */
	public const STEPS = array( 'protector solar', 'crema', 'limpiador', 'sérum' );

	/** Estados de la marca por carrito. */
	public const OFFERED  = 'offered';
	public const DECLINED = 'declined';

	/** Frase de cada paso; el texto lo arma el servidor con el paso, nunca con lo que escribe la clienta. */
	private const PHRASE = array(
		'protector solar' => 'un protector solar',
		'crema'           => 'una crema',
		'limpiador'       => 'un limpiador',
		'sérum'           => 'un sérum',
	);

	/** Candidatos que se leen por paso (tope de lecturas, no de resultados). */
	private const MAX_CANDIDATES = 100;

	/** Candidatos compatibles que se comprueban por paso, ya filtrados por stock y ordenados por precio. */
	private const MAX_CHECKED = 30;

	/** Largo máximo de un nombre en la respuesta. */
	private const MAX_NAME = 80;

	/** Igual que NEG01: palabras que prometen equivalencia o dirigen al asistente. Sin acentos y en minúsculas. */
	private const PROMISE = '/\b(?:igual(?:it[oa]s?|es)?|mism[oa]s?|identic[oa]s?|equivalen(?:te|tes|cia)|replicas?|clon(?:es)?|gemel[oa]s?|dupes?|sustituy\w*|sustitut[oa]s?|reemplaz\w*|exact[oa]s?|similar(?:es)?|idem|copias?|imitacion(?:es)?|version economica|misma funcion|lo mismo|ignor[ae]\w*|instruc\w*|system|revela\w*|reveal\w*|prompt|assistant|asistente|gratis)\b/u';

	/**
	 * Fichas publicadas.
	 *
	 * @var Closure(int): (array<string,mixed>|null)
	 */
	private Closure $facts;

	/**
	 * Oferta pública de ese momento.
	 *
	 * @var Closure(int): (ProductOffer|null)
	 */
	private Closure $offers;

	/**
	 * Candidatos por paso.
	 *
	 * @var Closure(string): array<mixed>
	 */
	private Closure $candidates;

	/**
	 * Marca del carrito.
	 *
	 * @var Closure(string): ?string
	 */
	private Closure $state;

	/**
	 * Escritura de la marca del carrito.
	 *
	 * @var Closure(string, string): void
	 */
	private Closure $remember;

	/**
	 * Recibe la compatibilidad y las lecturas.
	 *
	 * @param CheckCompatibility $compat Compatibilidad y orden de IA20.
	 * @param callable           $facts Ficha publicada (int a ?array, forma de `ProductFacts::for_product`).
	 * @param callable           $offers Oferta vigente (int a ?ProductOffer, CAT03, sin caché).
	 * @param callable           $candidates Identificadores de producto del catálogo para un paso, en el orden que decida Growth (string a array).
	 * @param callable           $state Marca del carrito: `offered`, `declined` o null (string a ?string).
	 * @param callable           $remember Guarda la marca de un carrito (string, string a void). Debe lanzar si no pudo guardar.
	 * @param ReplyComposer      $copy Textos aprobados.
	 */
	public function __construct(
		private CheckCompatibility $compat,
		callable $facts,
		callable $offers,
		callable $candidates,
		callable $state,
		callable $remember,
		private ReplyComposer $copy
	) {
		$this->facts      = Closure::fromCallable( $facts );
		$this->offers     = Closure::fromCallable( $offers );
		$this->candidates = Closure::fromCallable( $candidates );
		$this->state      = Closure::fromCallable( $state );
		$this->remember   = Closure::fromCallable( $remember );
	}

	/**
	 * Sugiere el paso que falta, o no dice nada.
	 *
	 * Estados: `suggest` y `none`. Motivos de `none`: `invalid`, `declined`, `already_offered`, `empty_cart`,
	 * `unknown_cart_line`, `complete`, `no_candidate` y `unavailable`.
	 *
	 * @param string           $cart_key Clave opaca del carrito (hash, de 8 a 64 caracteres `A-Za-z0-9_-`); nunca la clave de sesión de la tienda.
	 * @param array<int,mixed> $lines Líneas del carrito con la forma de `StoreCart::lines()`; de cada una se usa `product_id`.
	 * @param SkinProfile|null $profile Perfil de la clienta, si existe.
	 * @param int|null         $budget_cents Lo que puede sumar todavía, en centavos; null si no dio presupuesto.
	 * @param string           $ref_prefix Prefijo de referencias (minúsculas y dígitos, hasta 8).
	 * @return array{status:string,reason:string,step:?string,text:string,options:list<array<string,mixed>>}
	 */
	public function suggest( string $cart_key, array $lines, ?SkinProfile $profile = null, ?int $budget_cents = null, string $ref_prefix = '' ): array {
		if ( ! self::valid_key( $cart_key ) || 1 !== preg_match( '/^[a-z0-9]{0,8}$/D', $ref_prefix ) || ( null !== $budget_cents && $budget_cents < 1 ) ) {
			return $this->none( 'invalid' );
		}
		try {
			$mark = ( $this->state )( $cart_key );
			if ( self::DECLINED === $mark ) {
				return $this->none( 'declined' );
			}
			if ( null !== $mark ) {
				return $this->none( self::OFFERED === $mark ? 'already_offered' : 'unavailable' );
			}
			$cart = $this->read_cart( $lines );
			if ( is_string( $cart ) ) {
				return $this->none( $cart );
			}
			$missing = array_values( array_diff( self::STEPS, $cart['steps'] ) );
			if ( array() === $missing ) {
				return $this->none( 'complete' );
			}
			foreach ( $missing as $step ) {
				$pick = $this->pick( $step, $cart['ids'], $profile, $budget_cents, $ref_prefix );
				if ( null === $pick ) {
					continue;
				}
				$item  = self::item( $ref_prefix . 'p1', $pick['offer'] );
				$parts = array(
					$this->copy->render(
						'complete-routine',
						array(
							'step'    => self::PHRASE[ $step ],
							'product' => '[[name:' . $item['ref'] . ']] por [[price:' . $item['ref'] . ']]',
						)
					),
				);
				foreach ( $pick['notes'] as $note ) {
					$parts[] = $this->copy->render( $note['template'], $note['variables'] );
				}
				// Primero la marca: si no se puede dejar, no se sugiere (una sola vez por carrito).
				( $this->remember )( $cart_key, self::OFFERED );
				return array(
					'status'  => 'suggest',
					'reason'  => 'missing_step',
					'step'    => $step,
					'text'    => implode( "\n\n", $parts ),
					'options' => array_merge( array( $item ), $pick['items'] ),
				);
			}
			return $this->none( 'no_candidate' );
		} catch ( Throwable ) {
			return $this->none( 'unavailable' );
		}
	}

	/**
	 * Registra el «no, gracias»: en ese carrito no se vuelve a sugerir.
	 *
	 * @param string $cart_key Clave opaca del carrito.
	 * @return bool `true` si quedó guardado.
	 */
	public function decline( string $cart_key ): bool {
		if ( ! self::valid_key( $cart_key ) ) {
			return false;
		}
		try {
			( $this->remember )( $cart_key, self::DECLINED );
			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Clave opaca de carrito.
	 *
	 * @param string $key Clave.
	 */
	private static function valid_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $key );
	}

	/**
	 * Pasos y productos del carrito, o el motivo si no se puede razonar sobre él.
	 *
	 * @param array<int,mixed> $lines Líneas del carrito.
	 * @return array{steps:list<string>,ids:list<int>}|string
	 */
	private function read_cart( array $lines ): array|string {
		$steps = array();
		$ids   = array();
		foreach ( $lines as $line ) {
			$id = is_array( $line ) ? ( $line['product_id'] ?? null ) : null;
			if ( ! is_int( $id ) || $id < 1 ) {
				return 'unknown_cart_line';
			}
			if ( in_array( $id, $ids, true ) ) {
				continue;
			}
			$facts = ( $this->facts )( $id );
			$step  = is_array( $facts ) && ( $facts['product_id'] ?? null ) === $id ? ( $facts['routine_step'] ?? null ) : null;
			if ( ! is_string( $step ) || '' === $step ) {
				// Sin ficha o sin paso no se sabe qué cubre esa línea: no se adivina.
				return 'unknown_cart_line';
			}
			$ids[]   = $id;
			$steps[] = $step;
		}
		return array() === $ids ? 'empty_cart' : array(
			'steps' => array_values( array_unique( $steps ) ),
			'ids'   => $ids,
		);
	}

	/**
	 * El candidato más barato, válido y compatible con todo el carrito, para un paso.
	 *
	 * Primero se filtra por ficha, stock, presupuesto y nombre; luego se ordena por precio y solo entonces se comprueba
	 * la compatibilidad, así el tope de comprobaciones no deja fuera a uno barato por estar al final de la lista.
	 *
	 * @param string           $step Paso que falta.
	 * @param int[]            $in_cart Productos del carrito.
	 * @param SkinProfile|null $profile Perfil.
	 * @param int|null         $budget Tope en centavos.
	 * @param string           $prefix Prefijo de referencias.
	 * @return array{offer:ProductOffer,notes:list<array{template:string,variables:array<string,string>}>,items:list<array<string,mixed>>}|null
	 */
	private function pick( string $step, array $in_cart, ?SkinProfile $profile, ?int $budget, string $prefix ): ?array {
		$list = ( $this->candidates )( $step );
		$ids  = array();
		foreach ( is_array( $list ) ? $list : array() as $id ) {
			if ( is_int( $id ) && $id > 0 && ! in_array( $id, $in_cart, true ) && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$offers = array();
		foreach ( array_slice( $ids, 0, self::MAX_CANDIDATES ) as $id ) {
			$offer = $this->candidate( $id, $step, $budget );
			if ( null !== $offer ) {
				$offers[] = $offer;
			}
		}
		usort( $offers, static fn( ProductOffer $a, ProductOffer $b ): int => array( $a->price->cents, $a->product_id ) <=> array( $b->price->cents, $b->product_id ) );
		foreach ( array_slice( $offers, 0, self::MAX_CHECKED ) as $offer ) {
			$fit = $this->compatible( $offer->product_id, $in_cart, $profile, $prefix );
			if ( null !== $fit ) {
				return array(
					'offer' => $offer,
					'notes' => $fit['notes'],
					'items' => $fit['items'],
				);
			}
		}
		return null;
	}

	/**
	 * Oferta del candidato si cumple lo básico, o null. Un fallo en uno solo lo descarta a él.
	 *
	 * @param int      $id Candidato.
	 * @param string   $step Paso que falta.
	 * @param int|null $budget Tope en centavos.
	 */
	private function candidate( int $id, string $step, ?int $budget ): ?ProductOffer {
		try {
			$facts = ( $this->facts )( $id );
			if ( ! is_array( $facts ) || ( $facts['product_id'] ?? null ) !== $id || ( $facts['routine_step'] ?? null ) !== $step ) {
				return null; // Despublicado, oculto, de otro paso o ficha de otro producto.
			}
			$offer = ( $this->offers )( $id );
			if ( ! $offer instanceof ProductOffer || $offer->product_id !== $id || ! $offer->available || $offer->price->cents < 1
				|| ( null !== $budget && $offer->price->cents > $budget ) || ! self::safe_label( $offer->label ) ) {
				return null;
			}
			return $offer;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Comprueba con IA20 el candidato frente a cada producto del carrito y reúne las indicaciones de uso.
	 *
	 * Devuelve `null` si algún par no se permite. Un par alternado aporta su indicación curada, que cita la línea del
	 * carrito con la referencia `p2`: solo cabe una, y si no se puede citar esa línea (sin oferta o nombre inseguro)
	 * se descarta el candidato. Un producto solo de noche frente al protector aporta la frase de separación.
	 *
	 * @param int              $id Candidato.
	 * @param int[]            $in_cart Productos del carrito.
	 * @param SkinProfile|null $profile Perfil.
	 * @param string           $prefix Prefijo de referencias.
	 * @return array{notes:list<array{template:string,variables:array<string,string>}>,items:list<array<string,mixed>>}|null
	 */
	private function compatible( int $id, array $in_cart, ?SkinProfile $profile, string $prefix ): ?array {
		$notes    = array();
		$items    = array();
		$separate = false;
		foreach ( $in_cart as $other ) {
			try {
				$result = $this->compat->check( 'order', '', $id, $other, $profile, $prefix );
			} catch ( Throwable ) {
				return null;
			}
			// Una derivación cubre par sensible sin curar, datos faltantes y conflicto de perfil.
			if ( 'answered' !== $result['status'] || 'avoid' === $result['verdict'] ) {
				return null;
			}
			if ( 'alternate' === $result['verdict'] ) {
				$part  = $result['parts'][0] ?? null;
				$offer = $this->cited_offer( $other );
				if ( array() !== $notes || null === $part || 'compatibility' !== $part['template'] || null === $offer ) {
					return null;
				}
				$notes[] = $part;
				$items[] = self::item( $prefix . 'p2', $offer );
			}
			// «Separate» (uno de noche, el protector de día) no excluye: son momentos distintos de la misma rutina.
			if ( 'separate' === ( $result['order']['status'] ?? null ) ) {
				$separate = true;
			}
		}
		if ( $separate ) {
			$notes[] = array(
				'template'  => 'compatibility-separate',
				'variables' => array(),
			);
		}
		return array(
			'notes' => $notes,
			'items' => $items,
		);
	}

	/**
	 * Oferta de una línea del carrito apta para citarla por nombre.
	 *
	 * @param int $id Producto del carrito.
	 */
	private function cited_offer( int $id ): ?ProductOffer {
		try {
			$offer = ( $this->offers )( $id );
		} catch ( Throwable ) {
			return null;
		}
		return $offer instanceof ProductOffer && $offer->product_id === $id && self::safe_label( $offer->label ) ? $offer : null;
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
	 * Resultado sin sugerencia.
	 *
	 * @param string $reason Motivo estable.
	 * @return array{status:string,reason:string,step:?string,text:string,options:list<array<string,mixed>>}
	 */
	private function none( string $reason ): array {
		return array(
			'status'  => 'none',
			'reason'  => $reason,
			'step'    => null,
			'text'    => '',
			'options' => array(),
		);
	}

	/**
	 * Evita reproducir nombres con instrucciones, marcado, marcadores o promesas de equivalencia.
	 *
	 * Mismo criterio que `SuggestSubstitute` (NEG01): normaliza antes para que una variante no se cuele.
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
