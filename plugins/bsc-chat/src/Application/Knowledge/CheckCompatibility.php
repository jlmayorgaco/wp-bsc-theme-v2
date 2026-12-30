<?php
/**
 * Compatibilidad y orden de uso de dos productos, solo con datos curados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Knowledge;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Knowledge\Compatibility;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use InvalidArgumentException;
use Throwable;

/**
 * Responde «¿puedo usar esto con aquello?» y «¿qué va primero?».
 *
 * El modelo no decide nada. La afirmación sale de un par curado con fuente y, para el orden, del paso de rutina de la
 * ficha de cada producto. Sin dato curado, sin ficha, con una mención de salud o embarazo, con un texto que intenta
 * dirigir al asistente o con un ingrediente que la clienta evita, no se afirma: se deriva a una asesora. Nunca se
 * deduce de la química. Las lecturas llegan como funciones para no depender de Infrastructure (F03).
 *
 * La respuesta se entrega como partes (plantilla y variables) que el llamador compone con `MarkdownReplies`. Los
 * nombres de producto van como marcadores `[[name:REF]]` y las fuentes como lista aparte, para `GroundingGuard`.
 */
final class CheckCompatibility {
	/** Fuente de los datos de la ficha de producto (la misma de `ProductFacts::SOURCE`). */
	public const FACTS_SOURCE = 'Ficha de producto BSC';

	public const KINDS = array( 'compatibility', 'order' );

	/** Largo máximo de la pregunta que se revisa. */
	private const MAX_QUESTION = 500;

	/** Largo máximo de un nombre de producto. */
	private const MAX_NAME = 80;

	/** Menciones de salud, embarazo, medicamentos y reacciones. Segunda red, aparte de `RoutineQuestion`. Sin tildes. */
	private const HEALTH = '/\b(?:tretinoin\w*|isotretinoin\w*|accutane|receta\w*|doctor\w*|dermatolog\w*|medic\w*|embaraz\w*|gest(?:ando|acion|ante|ar)\w*|prenad\w*|lactan\w*|lactancia|amamant\w*|anticonceptiv\w*|pastilla\w*|antibiotic\w*|erupci\w*|hinch\w*|lastimad\w*|herid\w*|alergi\w*|reaccion\w*|sarpullid\w*|ronch\w*|dermatitis|eczema|eccema|rosacea|psoriasis|infecci\w*|quemadura\w*)\b/u';

	/**
	 * Comparador de pasos de rutina.
	 *
	 * @var RoutineOrder
	 */
	private RoutineOrder $order;

	/**
	 * Recibe las tres lecturas.
	 *
	 * @param callable(int):?array<string,mixed> $facts Ficha publicada (forma de `ProductFacts::for_product`) o null.
	 * @param callable(int,int):mixed            $pairs Registro curado del par (menor id primero) o null.
	 * @param callable(int):?string              $names Nombre público del producto o null.
	 * @param RoutineOrder|null                  $order Comparador de pasos; uno por defecto si falta.
	 */
	public function __construct( private $facts, private $pairs, private $names, ?RoutineOrder $order = null ) {
		$this->order = $order ?? new RoutineOrder();
	}

	/**
	 * Responde una pregunta sobre dos productos.
	 *
	 * @param string           $kind `compatibility` u `order`.
	 * @param string           $question Texto de la clienta; solo se revisa, no se usa para buscar.
	 * @param int              $product_a Un producto.
	 * @param int              $product_b El otro producto.
	 * @param SkinProfile|null $profile Perfil de la clienta, si existe.
	 * @param string           $ref_prefix Prefijo de las referencias de producto (hasta 8 caracteres a-z y 0-9).
	 * @return array{status:string,reason:string,handoff:bool,verdict:?string,order:?array<string,mixed>,parts:list<array{template:string,variables:array<string,string>}>,products:list<array{ref:string,id:int,name:string}>,sources:string[]}
	 */
	public function check( string $kind, #[\SensitiveParameter] string $question, int $product_a, int $product_b, ?SkinProfile $profile = null, string $ref_prefix = '' ): array {
		if ( ! in_array( $kind, self::KINDS, true ) || $product_a < 1 || $product_b < 1 || $product_a === $product_b || 1 !== preg_match( '/^[a-z0-9]{0,8}$/D', $ref_prefix ) ) {
			return $this->derive( 'invalid' );
		}
		// La salud y el embarazo se revisan antes de leer nada: ni la ficha ni la tabla participan.
		if ( mb_strlen( $question, 'UTF-8' ) > self::MAX_QUESTION || ! mb_check_encoding( $question, 'UTF-8' ) ) {
			return $this->derive( 'invalid' );
		}
		if ( RoutineQuestion::is_health( $question ) || RoutineQuestion::is_persistent( $question ) || self::mentions_health( $question ) ) {
			return $this->derive( 'health' );
		}
		if ( RoutineQuestion::is_unsafe( $question ) || ToolRegistry::is_injected( $question ) ) {
			return $this->derive( 'unsafe' );
		}
		try {
			$facts_a = ( $this->facts )( $product_a );
			$facts_b = ( $this->facts )( $product_b );
		} catch ( Throwable ) {
			return $this->derive( 'no_facts' );
		}
		if ( ! self::usable( $facts_a, $product_a ) || ! self::usable( $facts_b, $product_b ) ) {
			return $this->derive( 'no_facts' );
		}
		$names = array(
			$this->name( $product_a ),
			$this->name( $product_b ),
		);
		if ( null === $names[0] || null === $names[1] ) {
			return $this->derive( 'no_name' );
		}
		if ( null !== $profile && $profile->conflicts( implode( ', ', $facts_a['ingredients'] ), implode( ', ', $facts_b['ingredients'] ) ) ) {
			return $this->derive( 'profile_conflict' );
		}
		try {
			$record = ( $this->pairs )( min( $product_a, $product_b ), max( $product_a, $product_b ) );
		} catch ( Throwable ) {
			return $this->derive( 'no_data' );
		}
		$pair      = Compatibility::from_record( $product_a, $product_b, $record );
		$sensitive = Compatibility::is_sensitive( $facts_a['ingredients'], $facts_b['ingredients'] );
		$products  = array(
			array(
				'ref'  => $ref_prefix . 'p1',
				'id'   => $product_a,
				'name' => $names[0],
			),
			array(
				'ref'  => $ref_prefix . 'p2',
				'id'   => $product_b,
				'name' => $names[1],
			),
		);
		if ( null === $pair ) {
			// Sin par curado, la compatibilidad no se afirma. El orden solo si ninguno trae una familia sensible.
			$guarded = $sensitive || Compatibility::has_sensitive_family( $facts_a['ingredients'] ) || Compatibility::has_sensitive_family( $facts_b['ingredients'] );
			if ( 'compatibility' === $kind || $guarded ) {
				return $this->derive( $sensitive || $guarded ? 'sensitive_unsourced' : 'no_data' );
			}
			$order = $this->order->compare( $facts_a, $facts_b );
			return 'unknown' === $order['status']
				? $this->derive( 'no_order' )
				: $this->answer( null, $order, '', $products, array( self::FACTS_SOURCE ) );
		}
		$order = 'avoid' === $pair->verdict ? null : $this->order->compare( $facts_a, $facts_b );
		return $this->answer( $pair->verdict, $order, $pair->note, $products, array( self::clean_source( $pair->source ), self::FACTS_SOURCE ) );
	}

	/**
	 * Respuesta afirmada, en partes.
	 *
	 * @param string|null                                $verdict Veredicto curado, o null si solo se pidió el orden.
	 * @param array<string,mixed>|null                   $order Resultado de `RoutineOrder::compare`; null si no hay orden que dar.
	 * @param string                                     $note Indicación aprobada del par.
	 * @param list<array{ref:string,id:int,name:string}> $products Productos en el orden de la pregunta.
	 * @param string[]                                   $sources Fuentes citables, la del par primero.
	 * @return array{status:string,reason:string,handoff:bool,verdict:?string,order:?array<string,mixed>,parts:list<array{template:string,variables:array<string,string>}>,products:list<array{ref:string,id:int,name:string}>,sources:string[]}
	 */
	private function answer( ?string $verdict, ?array $order, string $note, array $products, array $sources ): array {
		$mark = array();
		foreach ( $products as $product ) {
			$mark[ $product['id'] ] = '[[name:' . $product['ref'] . ']]';
		}
		$parts = array();
		if ( '' !== $note ) {
			$parts[] = array(
				'template'  => 'compatibility',
				'variables' => array(
					'first'      => $mark[ $products[0]['id'] ],
					'second'     => $mark[ $products[1]['id'] ],
					'indication' => $note,
				),
			);
		}
		if ( null !== $order ) {
			$parts[] = $this->order_part( $order, $mark );
		}
		return array(
			'status'   => 'answered',
			'reason'   => 'curated',
			'handoff'  => false,
			'verdict'  => $verdict,
			'order'    => $order,
			'parts'    => $parts,
			'products' => $products,
			'sources'  => array_values( array_unique( array_filter( $sources, static fn( string $source ): bool => '' !== $source ) ) ),
		);
	}

	/**
	 * Parte de la respuesta con el orden de uso.
	 *
	 * @param array<string,mixed> $order Resultado de `RoutineOrder::compare`.
	 * @param array<int,string>   $mark Marcador de nombre por producto.
	 * @return array{template:string,variables:array<string,string>}
	 */
	private function order_part( array $order, array $mark ): array {
		switch ( $order['status'] ) {
			case 'ordered':
				return array(
					'template'  => 'compatibility-order',
					'variables' => array(
						'first'       => $mark[ $order['first'] ],
						'first_step'  => $order['steps'][ $order['first'] ],
						'second'      => $mark[ $order['second'] ],
						'second_step' => $order['steps'][ $order['second'] ],
					),
				);
			case 'tie':
				return array(
					'template'  => 'compatibility-tie',
					'variables' => array( 'step' => (string) reset( $order['steps'] ) ),
				);
			case 'separate':
				return array(
					'template'  => 'compatibility-separate',
					'variables' => array(),
				);
			default:
				return array(
					'template'  => 'compatibility-pending',
					'variables' => array(),
				);
		}
	}

	/**
	 * Deriva a una asesora, sin afirmar nada.
	 *
	 * @param string $reason Motivo estable.
	 * @return array{status:string,reason:string,handoff:bool,verdict:?string,order:?array<string,mixed>,parts:list<array{template:string,variables:array<string,string>}>,products:list<array{ref:string,id:int,name:string}>,sources:string[]}
	 */
	private function derive( string $reason ): array {
		return array(
			'status'   => 'handoff',
			'reason'   => $reason,
			'handoff'  => true,
			'verdict'  => null,
			'order'    => null,
			'parts'    => array(
				array(
					'template'  => 'handoff',
					'variables' => array(),
				),
			),
			'products' => array(),
			'sources'  => array(),
		);
	}

	/**
	 * Segunda comprobación de salud, propia de este caso de uso.
	 *
	 * Normaliza (NFKC si hay `intl`, letras confundibles a latinas, sin invisibles) y busca términos de salud con o sin
	 * letras sueltas. No entiende negaciones: ante la duda deriva.
	 *
	 * @param string $text Pregunta de la clienta.
	 */
	private static function mentions_health( #[\SensitiveParameter] string $text ): bool {
		foreach ( array( ToolRegistry::normalize( $text ), ToolRegistry::normalize( $text, true ) ) as $variant ) {
			if ( 1 === preg_match( self::HEALTH, RoutineQuestion::fold( $variant ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fuente apta para citar: sin dígitos (`GroundingGuard` los lee como importes o plazos) y con espacios simples.
	 *
	 * @param string $source Fuente del par.
	 */
	private static function clean_source( string $source ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/\d+/u', '', $source ) ) );
	}

	/**
	 * Nombre público apto para citar; null si falta o no sirve.
	 *
	 * @param int $id Producto.
	 */
	private function name( int $id ): ?string {
		try {
			$name = ( $this->names )( $id );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_string( $name ) ) {
			return null;
		}
		try {
			$name = Entry::plain( $name, true );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		$ok = '' !== $name && mb_strlen( $name, 'UTF-8' ) <= self::MAX_NAME && 1 === preg_match( '/^[\p{L}\p{N} .,+()\/%&\'-]+$/uD', $name )
			&& ! ToolRegistry::is_injected( $name ) && ! RoutineQuestion::is_unsafe( $name );
		return $ok ? $name : null;
	}

	/**
	 * Indica si la ficha es del producto pedido y trae lo mínimo para razonar sobre él.
	 *
	 * @param mixed $facts Lectura de la ficha.
	 * @param int   $id Producto pedido.
	 * @phpstan-assert-if-true array<string,mixed> $facts
	 */
	private static function usable( mixed $facts, int $id ): bool {
		if ( ! is_array( $facts ) || ( $facts['product_id'] ?? null ) !== $id || ! is_string( $facts['routine_step'] ?? null )
			|| ! is_array( $facts['ingredients'] ?? null ) || array() === $facts['ingredients'] ) {
			return false;
		}
		foreach ( $facts['ingredients'] as $ingredient ) {
			if ( ! is_string( $ingredient ) || '' === trim( $ingredient ) ) {
				return false;
			}
		}
		return true;
	}
}
