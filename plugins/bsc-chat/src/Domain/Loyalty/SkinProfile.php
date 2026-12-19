<?php
/**
 * Perfil de piel declarado por la clienta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Loyalty;

use BSC\Chat\Domain\Assistant\SaleState;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Tipo de piel, preocupaciones, ingredientes que evita y presupuesto habitual.
 *
 * Todo es vocabulario cerrado o un monto entero: no existe un campo de texto libre, así que ni un dato de salud
 * ni una instrucción pueden llegar al perfil, al almacén ni al asistente. Los tipos de piel y las preocupaciones
 * son exactamente las etiquetas que reconoce `RoutineQuestion`; «evita» es una preferencia de ingredientes, no una
 * condición médica.
 */
final readonly class SkinProfile {
	/** Versión del formato almacenado. */
	public const FORMAT = 1;

	/** Tamaño fijo en bytes del texto que se cifra: así la longitud del sobre no revela el contenido. */
	public const STORED_BYTES = 400;

	/** Presupuesto mínimo, igual que el que reconoce `SaleState`. */
	public const MIN_BUDGET = 1000;

	/** Máximo de preocupaciones. */
	public const MAX_CONCERNS = 4;

	/** Tipos de piel (las de `RoutineQuestion::Skin`). */
	public const SKINS = array( 'grasa', 'seca', 'mixta', 'normal', 'sensible' );

	/** Preocupaciones (las de `RoutineQuestion::Goal`), en orden canónico. */
	public const CONCERNS = array( 'hidratación', 'manchas', 'acné', 'poros', 'arrugas', 'luminosidad', 'protección solar', 'rutina básica' );

	/** Ingredientes que puede evitar, con lo que los reconoce en una lista de ingredientes (sin tildes, minúsculas). */
	private const AVOID_PATTERNS = array(
		'fragancia'          => '/fragran|parfum|perfume|fragancia|aroma|linalool|limonene|citronell|geraniol|eugenol|coumarin|citral|farnesol|cinnamal|cinnamyl|benzyl salicylate|benzyl benzoate|methylpropional|ionone|evernia|oakmoss/',
		'alcohol'            => '/\balcohol|ethanol|etanol/',
		'retinol'            => '/retin|tretinoin|adapalen/',
		'ácidos exfoliantes' => '/glycolic|glicolic|salicylic|salicilic|\blactic|\blactico|mandelic|\baha\b|\bbha\b|\bpha\b/',
		'aceites esenciales' => '/essential oil|aceites? esencial/',
		'siliconas'          => '/silicon|dimethicone|siloxane|methicone/',
		'parabenos'          => '/parabe/',
		'sulfatos'           => '/sulfat|\bsl[e]?s\b/',
		'vitamina c'         => '/ascorb|vitamin c|vitamina c/',
	);

	/** Ingredientes que puede evitar, en orden canónico. */
	public const AVOID = array( 'fragancia', 'alcohol', 'retinol', 'ácidos exfoliantes', 'aceites esenciales', 'siliconas', 'parabenos', 'sulfatos', 'vitamina c' );

	/**
	 * Construye un perfil ya validado.
	 *
	 * @param string|null $skin Tipo de piel.
	 * @param string[]    $concerns Preocupaciones.
	 * @param string[]    $avoid Ingredientes que evita.
	 * @param int|null    $budget Presupuesto habitual en pesos.
	 * @throws InvalidArgumentException Si algo sale del vocabulario o el perfil está vacío.
	 */
	public function __construct( public ?string $skin, public array $concerns, public array $avoid, public ?int $budget ) {
		if ( ( null !== $skin && ! in_array( $skin, self::SKINS, true ) )
			|| ! self::subset( $concerns, self::CONCERNS, self::MAX_CONCERNS )
			|| ! self::subset( $avoid, self::AVOID, count( self::AVOID ) )
			|| ( null !== $budget && ( $budget < self::MIN_BUDGET || $budget > SaleState::MAX_BUDGET ) )
			|| ( null === $skin && array() === $concerns && array() === $avoid && null === $budget ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
	}

	/**
	 * Valida una entrada de la clienta y la lleva al orden canónico.
	 *
	 * @param array<string,mixed> $input Claves `skin`, `concerns`, `avoid` y `budget`, todas opcionales.
	 * @throws InvalidArgumentException Si hay una clave desconocida o un valor fuera del vocabulario.
	 */
	public static function from_input( #[SensitiveParameter] array $input ): self {
		if ( array() !== array_diff( array_keys( $input ), array( 'skin', 'concerns', 'avoid', 'budget' ) ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		$concerns = $input['concerns'] ?? array();
		$avoid    = $input['avoid'] ?? array();
		if ( ! is_array( $concerns ) || ! array_is_list( $concerns ) || ! is_array( $avoid ) || ! array_is_list( $avoid ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		$skin   = $input['skin'] ?? null;
		$budget = $input['budget'] ?? null;
		if ( ( null !== $skin && ! is_string( $skin ) ) || ( null !== $budget && ! is_int( $budget ) ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		return new self(
			$skin,
			self::canonical( $concerns, self::CONCERNS ),
			self::canonical( $avoid, self::AVOID ),
			$budget
		);
	}

	/**
	 * Lee el contenido ya descifrado y sin relleno.
	 *
	 * Las etiquetas que ya no están en el vocabulario se ignoran, para que un cambio de vocabulario no deje la
	 * ficha ni la exportación sin leer. Si no queda nada vigente devuelve null. Un formato roto sigue siendo error.
	 *
	 * @param string $json Contenido guardado, con o sin relleno.
	 * @return self|null
	 * @throws InvalidArgumentException Si el formato o los tipos no son los esperados.
	 */
	public static function from_stored( #[SensitiveParameter] string $json ): ?self {
		$data = json_decode( rtrim( $json, ' ' ), true );
		if ( ! is_array( $data ) || ( $data['v'] ?? null ) !== self::FORMAT ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		$skin   = $data['skin'] ?? null;
		$budget = $data['budget'] ?? null;
		$lists  = array( $data['concerns'] ?? array(), $data['avoid'] ?? array() );
		foreach ( $lists as $list ) {
			if ( ! is_array( $list ) || ! array_is_list( $list ) || array() !== array_filter( $list, static fn( mixed $v ): bool => ! is_string( $v ) ) ) {
				throw new InvalidArgumentException( 'invalid_profile' );
			}
		}
		if ( ( null !== $skin && ! is_string( $skin ) ) || ( null !== $budget && ! is_int( $budget ) ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		$concerns = array_slice( array_values( array_intersect( self::CONCERNS, $lists[0] ) ), 0, self::MAX_CONCERNS );
		$avoid    = array_values( array_intersect( self::AVOID, $lists[1] ) );
		$skin     = in_array( $skin, self::SKINS, true ) ? $skin : null;
		$budget   = null !== $budget && $budget >= self::MIN_BUDGET && $budget <= SaleState::MAX_BUDGET ? $budget : null;
		return null === $skin && array() === $concerns && array() === $avoid && null === $budget ? null : new self( $skin, $concerns, $avoid, $budget );
	}

	/**
	 * Texto que se cifra: el contenido con relleno de espacios hasta un tamaño fijo.
	 *
	 * @throws InvalidArgumentException Si el contenido no cabe (no ocurre con el vocabulario actual).
	 */
	public function to_stored(): string {
		$json = $this->to_json();
		if ( strlen( $json ) > self::STORED_BYTES ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		return str_pad( $json, self::STORED_BYTES );
	}
	/** Contenido a cifrar, con orden canónico para que dos entradas iguales den el mismo texto. */
	public function to_json(): string {
		return json_encode( array( 'v' => self::FORMAT ) + $this->to_array(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- El dominio no depende de WordPress.
	}

	/**
	 * Proyección para la clienta, el asistente y la exportación.
	 *
	 * @return array{skin:?string,concerns:list<string>,avoid:list<string>,budget:?int}
	 */
	public function to_array(): array {
		return array(
			'skin'     => $this->skin,
			'concerns' => $this->concerns,
			'avoid'    => $this->avoid,
			'budget'   => $this->budget,
		);
	}

	/**
	 * Indica si alguna lista de ingredientes contiene algo que la clienta evita.
	 *
	 * Es conservador: ante la duda se excluye. Una lista vacía o ausente cuenta como conflicto si evita algo,
	 * porque no se sabe qué contiene el producto.
	 *
	 * @param string ...$ingredient_lists Listas de ingredientes de los productos.
	 */
	public function conflicts( string ...$ingredient_lists ): bool {
		if ( array() === $this->avoid ) {
			return false;
		}
		// Sin lista de ingredientes no se puede afirmar que el producto sea seguro: se excluye.
		if ( array() === $ingredient_lists ) {
			return true;
		}
		foreach ( $ingredient_lists as $list ) {
			if ( '' === trim( $list ) ) {
				return true;
			}
			foreach ( $this->avoid as $label ) {
				if ( 1 === preg_match( self::AVOID_PATTERNS[ $label ], self::fold( $list ) ) ) {
					return true;
				}
			}
		}
		return false;
	}
	/**
	 * Lleva una lista a orden canónico sin aceptar valores ajenos ni repetidos.
	 *
	 * @param array<int,mixed> $values Lista recibida.
	 * @param string[]         $order Vocabulario en orden canónico.
	 * @return list<string>
	 * @throws InvalidArgumentException Si hay un valor ajeno o repetido.
	 */
	private static function canonical( array $values, array $order ): array {
		if ( count( $values ) !== count( array_unique( array_map( static fn( mixed $v ): string => is_string( $v ) ? $v : "\0", $values ) ) ) ) {
			throw new InvalidArgumentException( 'invalid_profile' );
		}
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, $order, true ) ) {
				throw new InvalidArgumentException( 'invalid_profile' );
			}
		}
		return array_values( array_intersect( $order, $values ) );
	}

	/**
	 * Comprueba que una lista sea canónica, sin repetidos y dentro del vocabulario.
	 *
	 * @param array<mixed,mixed> $values Lista.
	 * @param string[]           $order Vocabulario en orden canónico.
	 * @param int                $max Máximo de elementos.
	 */
	private static function subset( array $values, array $order, int $max ): bool {
		return array_is_list( $values ) && count( $values ) <= $max && array_values( array_intersect( $order, $values ) ) === $values;
	}

	/**
	 * Minúsculas sin acentos para comparar listas de ingredientes.
	 *
	 * @param string $text Texto original.
	 */
	private static function fold( string $text ): string {
		return RoutineQuestion::fold( $text );
	}
}
