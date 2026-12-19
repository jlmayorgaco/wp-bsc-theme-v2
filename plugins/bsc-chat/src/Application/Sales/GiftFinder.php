<?php
/**
 * Modo regalo: dos opciones disponibles dentro de un presupuesto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use Throwable;

/**
 * Propone hasta dos productos de regalo disponibles hoy, sin modelo y sin suponer nada sobre la piel de la destinataria.
 *
 * Entradas cerradas: el presupuesto es un `Money` en COP, positivo y con tope (`MAX_BUDGET_CENTS`; un entero, texto,
 * otra moneda o cero no valen y se pide el presupuesto) y la ocasión es una de `OCCASIONS`. Ninguna entrada
 * de texto libre llega a la respuesta: la frase de la ocasión la pone el servidor. Esta clase no recibe el perfil de
 * piel de la clienta ni lee los tipos de piel de la ficha, así que no hay forma de aplicarlos a otra persona.
 *
 * Un candidato entra si su ficha sigue publicada, no es de tratamiento específico (ingredientes activos o avisos de
 * prueba de parche, solo de noche o introducción gradual), su oferta pública se lee en este momento, tiene stock y
 * precio vigente, y su nombre es seguro. Se escogen los dos de mayor precio dentro del monto, que son los más cercanos
 * al presupuesto, con desempate por identificador, sin repetir producto, variante ni nombre. Sin ninguno dentro del
 * monto se dice y se ofrece el más cercano por encima. Sin ninguno disponible se pasa a una asesora. El resultado no
 * depende del orden de los candidatos.
 *
 * El texto sale de la plantilla `gift` y cita nombre y precio con `[[name:REF]]` y `[[price:REF]]`: nada se escribe
 * a mano ni se promete entrega o descuento. `options` trae los elementos con la forma de los resultados de herramienta
 * (`GroundingGuard::check`) y el llamador los agrega al turno antes de sustituir los marcadores. Las lecturas llegan
 * como funciones para no depender de Infrastructure (F03).
 *
 * Deuda: `safe_label` repite el filtro de NEG01 y NEG02 con algunas palabras más; hay que unificarlo.
 */
final class GiftFinder {
	/**
	 * Ocasiones y destinatarias cerradas, con la frase que pone el servidor.
	 *
	 * Las frases evitan la palabra «regalo»: `GroundingGuard` la lee como promesa de algo gratuito.
	 */
	public const OCCASIONS = array(
		'cumpleanos'      => 'para un cumpleaños',
		'amiga'           => 'para una amiga',
		'mama'            => 'para mamá',
		'pareja'          => 'para tu pareja',
		'sin_especificar' => 'para sorprender',
	);

	/** Escrituras habituales que se llevan a la clave cerrada. */
	private const ALIASES = array(
		'cumpleaños'      => 'cumpleanos',
		'mamá'            => 'mama',
		'sin especificar' => 'sin_especificar',
	);

	/** Opciones que se proponen como máximo. */
	public const MAX_OPTIONS = 2;

	/** Tope razonable del presupuesto: 10.000.000 de pesos, igual que `SaleState::MAX_BUDGET`, en centavos. */
	public const MAX_BUDGET_CENTS = 1000000000;

	/** Candidatos que se leen como máximo. */
	private const MAX_CANDIDATES = 100;

	/** Largo máximo de un nombre en la respuesta. */
	private const MAX_NAME = 80;

	/** Avisos de la ficha propios de un tratamiento específico. */
	private const TREATMENT_WARNINGS = array( 'patch_test', 'night_only', 'introduce_gradually' );

	/** Ingredientes activos de tratamiento, sin tildes y en minúsculas. */
	private const ACTIVES = '/retin|tretinoin|adapalen|glycolic|glicolic|salicylic|salicilic|salicylate|salicilato|alpha hydroxy|beta hydroxy|alfa hidroxi|beta hidroxi|tranexamic|tranexamico|\blactic|\blactico|mandelic|\baha\b|\bbha\b|\bpha\b|ascorb|vitamin c|vitamina c|benzoyl|peroxid|azelaic|hydroquinon|hidroquinon/';

	/** Palabras que prometen equivalencia, dirigen al asistente, prometen resultados o hablan de precio o envío. Sin acentos y en minúsculas. */
	private const PROMISE = '/\b(?:igual(?:it[oa]s?|es)?|mism[oa]s?|identic[oa]s?|equivalen(?:te|tes|cia)|replicas?|clon(?:es)?|gemel[oa]s?|dupes?|sustituy\w*|sustitut[oa]s?|reemplaz\w*|exact[oa]s?|similar(?:es)?|idem|copias?|imitacion(?:es)?|version economica|misma funcion|lo mismo|ignor[ae]\w*|instruc\w*|system|revela\w*|reveal\w*|prompt|assistant|asistente|gratis|garantiz\w*|cura\w*|sana\w*|oferta|descuento|promocion\w*|envio)\b/u';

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
	 * Candidatos de regalo por ocasión.
	 *
	 * @var Closure(string): array<mixed>
	 */
	private Closure $candidates;

	/**
	 * Recibe las lecturas y el compositor.
	 *
	 * @param callable      $candidates Identificadores de producto aptos para regalo en una ocasión de `OCCASIONS`, en el orden que decida Growth (string a array).
	 * @param callable      $facts Ficha publicada (int a ?array, forma de `ProductFacts::for_product`).
	 * @param callable      $offers Oferta vigente (int a ?ProductOffer, CAT03, sin caché).
	 * @param ReplyComposer $copy Textos aprobados.
	 */
	public function __construct( callable $candidates, callable $facts, callable $offers, private ReplyComposer $copy ) {
		$this->candidates = Closure::fromCallable( $candidates );
		$this->facts      = Closure::fromCallable( $facts );
		$this->offers     = Closure::fromCallable( $offers );
	}

	/**
	 * Propone el regalo.
	 *
	 * Estados: `options` (una o dos dentro del monto), `closest` (la más cercana por encima), `ask_budget`,
	 * `ask_occasion` y `handoff`. Motivos: `within_budget`, `over_budget`, `invalid_budget`, `invalid_occasion`,
	 * `invalid`, `no_candidate` y `unavailable`.
	 *
	 * @param mixed  $budget Presupuesto como `Money` en COP (unidad menor, centavos); solo vale entre 1 y `MAX_BUDGET_CENTS`. Un entero, texto o dinero de otra moneda se rechaza: el llamador convierte pesos con `new Money( pesos * 100, 'COP' )`.
	 * @param mixed  $occasion Clave de `OCCASIONS`; se recorta, pasa a minúsculas y NFC («Cumpleaños», «MAMÁ» y «sin especificar» también valen).
	 * @param string $ref_prefix Prefijo de referencias (minúsculas y dígitos, hasta 8).
	 * @return array{status:string,reason:string,handoff:bool,text:string,budget_cents:?int,occasion:?string,options:list<array<string,mixed>>}
	 */
	public function suggest( mixed $budget, mixed $occasion, string $ref_prefix = '' ): array {
		if ( 1 !== preg_match( '/^[a-z0-9]{0,8}$/D', $ref_prefix ) ) {
			return $this->plain( 'handoff', 'invalid', true, 'none', null, null );
		}
		if ( ! $budget instanceof Money || 'COP' !== $budget->currency || $budget->cents < 1 || $budget->cents > self::MAX_BUDGET_CENTS ) {
			return $this->plain( 'ask_budget', 'invalid_budget', false, 'ask_budget', null, null );
		}
		$budget_cents = $budget->cents;
		$key          = self::occasion_key( $occasion );
		if ( null === $key ) {
			return $this->plain( 'ask_occasion', 'invalid_occasion', false, 'ask_occasion', $budget_cents, null );
		}
		try {
			$offers = $this->eligible( $key );
			if ( array() === $offers ) {
				return $this->plain( 'handoff', 'no_candidate', true, 'none', $budget_cents, $key );
			}
			$within = array_values( array_filter( $offers, static fn( ProductOffer $o ): bool => $o->price->cents <= $budget_cents ) );
			if ( array() !== $within ) {
				$picked = self::distinct( $within, self::MAX_OPTIONS, true );
				return $this->reply( 'options', 'within_budget', 1 === count( $picked ) ? 'one' : 'options', $picked, $budget_cents, $key, $ref_prefix );
			}
			$over   = array_values( array_filter( $offers, static fn( ProductOffer $o ): bool => $o->price->cents > $budget_cents ) );
			$picked = self::distinct( $over, 1, false );
			return $this->reply( 'closest', 'over_budget', 'closest', $picked, $budget_cents, $key, $ref_prefix );
		} catch ( Throwable ) {
			// Un fallo de lectura o de plantilla nunca se rellena con texto inventado.
			return $this->plain( 'handoff', 'unavailable', true, 'none', $budget_cents, $key );
		}
	}

	/**
	 * Clave cerrada de la ocasión, o null si no está en la lista.
	 *
	 * @param mixed $occasion Entrada.
	 */
	private static function occasion_key( mixed $occasion ): ?string {
		if ( ! is_string( $occasion ) ) {
			return null;
		}
		if ( ! mb_check_encoding( $occasion, 'UTF-8' ) ) {
			return null;
		}
		$occasion = trim( $occasion );
		if ( class_exists( 'Normalizer' ) ) {
			$normal   = \Normalizer::normalize( $occasion, \Normalizer::FORM_C );
			$occasion = is_string( $normal ) ? $normal : $occasion;
		} else {
			// Sin `intl`: se componen a mano las vocales con tilde y la eñe, que son las que usan las claves.
			$occasion = strtr(
				$occasion,
				array(
					"a\u{0301}" => 'á',
					"e\u{0301}" => 'é',
					"i\u{0301}" => 'í',
					"o\u{0301}" => 'ó',
					"u\u{0301}" => 'ú',
					"n\u{0303}" => 'ñ',
					"A\u{0301}" => 'Á',
					"E\u{0301}" => 'É',
					"I\u{0301}" => 'Í',
					"O\u{0301}" => 'Ó',
					"U\u{0301}" => 'Ú',
					"N\u{0303}" => 'Ñ',
				)
			);
		}
		$occasion = mb_strtolower( $occasion, 'UTF-8' );
		$key      = self::ALIASES[ $occasion ] ?? $occasion;
		return isset( self::OCCASIONS[ $key ] ) ? $key : null;
	}

	/**
	 * Ofertas de los candidatos aptos para regalo. Un fallo en uno solo lo descarta a él.
	 *
	 * @param string $key Ocasión.
	 * @return ProductOffer[]
	 */
	private function eligible( string $key ): array {
		$list = ( $this->candidates )( $key );
		$ids  = array();
		foreach ( is_array( $list ) ? $list : array() as $id ) {
			if ( is_int( $id ) && $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$offers = array();
		foreach ( array_slice( $ids, 0, self::MAX_CANDIDATES ) as $id ) {
			$offer = $this->candidate( $id );
			if ( null !== $offer ) {
				$offers[] = $offer;
			}
		}
		return $offers;
	}

	/**
	 * Oferta del candidato si cumple todo, o null.
	 *
	 * @param int $id Candidato.
	 */
	private function candidate( int $id ): ?ProductOffer {
		try {
			$facts = ( $this->facts )( $id );
			if ( ! self::gift_facts( $facts, $id ) ) {
				return null; // Despublicado, oculto, de tratamiento o con datos que no permiten comprobarlo.
			}
			$offer = ( $this->offers )( $id );
			if ( ! $offer instanceof ProductOffer || $offer->product_id !== $id || ! $offer->available
				|| $offer->price->cents < 1 || ! self::safe_label( $offer->label ) ) {
				return null;
			}
			return $offer;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Indica si la ficha es del producto, está publicada y no es de tratamiento específico.
	 *
	 * Solo mira ingredientes y avisos de uso; nunca los tipos de piel. Si la ficha está incompleta, no trae ingredientes o
	 * le faltan los avisos, no se puede comprobar y el producto no se ofrece.
	 *
	 * @param mixed $facts Ficha leída.
	 * @param int   $id Producto.
	 */
	private static function gift_facts( mixed $facts, int $id ): bool {
		if ( ! is_array( $facts ) || ( $facts['product_id'] ?? null ) !== $id || true !== ( $facts['complete'] ?? null )
			|| ! is_array( $facts['missing'] ?? null ) || in_array( 'ingredients', $facts['missing'], true )
			|| ! is_array( $facts['ingredients'] ?? null ) || array() === $facts['ingredients'] || ! is_array( $facts['warning_codes'] ?? null ) ) {
			return false;
		}
		foreach ( $facts['warning_codes'] as $code ) {
			if ( ! is_string( $code ) || in_array( $code, self::TREATMENT_WARNINGS, true ) ) {
				return false;
			}
		}
		foreach ( $facts['ingredients'] as $ingredient ) {
			if ( ! is_string( $ingredient ) || 1 === preg_match( self::ACTIVES, RoutineQuestion::fold( $ingredient ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Toma las primeras ofertas sin repetir producto, variante ni nombre.
	 *
	 * El orden es total (precio, producto, variación y nombre), así que el resultado no depende del orden de entrada.
	 * Con `$highest` se prefiere el mayor precio, que es el más cercano al presupuesto cuando las ofertas caben en él;
	 * si no, el menor, que es el más cercano cuando se pasan.
	 *
	 * @param ProductOffer[] $offers Ofertas aptas.
	 * @param int            $max Cuántas se toman.
	 * @param bool           $highest Si se prefiere el mayor precio.
	 * @return ProductOffer[]
	 */
	private static function distinct( array $offers, int $max, bool $highest ): array {
		usort(
			$offers,
			static function ( ProductOffer $a, ProductOffer $b ) use ( $highest ): int {
				$price = $highest ? $b->price->cents <=> $a->price->cents : $a->price->cents <=> $b->price->cents;
				if ( 0 !== $price ) {
					return $price;
				}
				return array( $a->product_id, $a->variation_id ?? 0, $a->label ) <=> array( $b->product_id, $b->variation_id ?? 0, $b->label );
			}
		);
		$picked     = array();
		$products   = array();
		$variations = array();
		$labels     = array();
		foreach ( $offers as $offer ) {
			$label = RoutineQuestion::fold( $offer->label );
			if ( isset( $products[ $offer->product_id ] ) || isset( $labels[ $label ] )
				|| ( null !== $offer->variation_id && isset( $variations[ $offer->variation_id ] ) ) ) {
				continue;
			}
			$products[ $offer->product_id ] = true;
			$labels[ $label ]               = true;
			if ( null !== $offer->variation_id ) {
				$variations[ $offer->variation_id ] = true;
			}
			$picked[] = $offer;
			if ( count( $picked ) >= $max ) {
				break;
			}
		}
		return $picked;
	}

	/**
	 * Resultado con opciones.
	 *
	 * @param string         $status Estado.
	 * @param string         $reason Motivo.
	 * @param string         $section Sección de la plantilla.
	 * @param ProductOffer[] $picked Ofertas escogidas.
	 * @param int            $budget Presupuesto.
	 * @param string         $key Ocasión.
	 * @param string         $prefix Prefijo de referencias.
	 * @return array{status:string,reason:string,handoff:bool,text:string,budget_cents:?int,occasion:?string,options:list<array<string,mixed>>}
	 */
	private function reply( string $status, string $reason, string $section, array $picked, int $budget, string $key, string $prefix ): array {
		if ( array() === $picked ) {
			return $this->plain( 'handoff', 'no_candidate', true, 'none', $budget, $key );
		}
		$items = array();
		$lines = array();
		foreach ( $picked as $index => $offer ) {
			$ref     = $prefix . 'p' . ( $index + 1 );
			$items[] = self::item( $ref, $offer );
			$lines[] = '- [[name:' . $ref . ']]: [[price:' . $ref . ']]';
		}
		$text = $this->section( $section, self::OCCASIONS[ $key ], implode( "\n", $lines ) );
		return array(
			'status'       => $status,
			'reason'       => $reason,
			'handoff'      => false,
			'text'         => $text,
			'budget_cents' => $budget,
			'occasion'     => $key,
			'options'      => $items,
		);
	}

	/**
	 * Resultado sin productos.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Motivo.
	 * @param bool        $handoff Pasa a una asesora.
	 * @param string      $section Sección de la plantilla.
	 * @param int|null    $budget Presupuesto, si era válido.
	 * @param string|null $key Ocasión, si era válida.
	 * @return array{status:string,reason:string,handoff:bool,text:string,budget_cents:?int,occasion:?string,options:list<array<string,mixed>>}
	 */
	private function plain( string $status, string $reason, bool $handoff, string $section, ?int $budget, ?string $key ): array {
		try {
			$text = $this->section( $section, '', '' );
		} catch ( Throwable ) {
			$text = '';
		}
		return array(
			'status'       => $status,
			'reason'       => $reason,
			'handoff'      => $handoff,
			'text'         => $text,
			'budget_cents' => $budget,
			'occasion'     => $key,
			'options'      => array(),
		);
	}

	/**
	 * Texto de una sección de la plantilla `gift`.
	 *
	 * @param string $name Sección.
	 * @param string $occasion Frase de la ocasión, puesta por el servidor.
	 * @param string $options Lista con marcadores de producto.
	 * @throws \RuntimeException Si la sección falta o está vacía.
	 */
	private function section( string $name, string $occasion, string $options ): string {
		$text = $this->copy->render(
			'gift',
			array(
				'occasion' => $occasion,
				'options'  => $options,
			)
		);
		if ( 1 !== preg_match( '/^@@ ' . preg_quote( $name, '/' ) . '\R(.*?)(?=^@@ |\z)/ms', $text, $match ) || '' === trim( $match[1] ) ) {
			throw new \RuntimeException( 'section_missing' );
		}
		return trim( $match[1] );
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
	 * Evita reproducir nombres con instrucciones, marcado, marcadores o promesas.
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
