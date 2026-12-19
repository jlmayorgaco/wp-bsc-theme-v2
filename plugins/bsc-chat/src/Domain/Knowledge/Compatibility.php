<?php
/**
 * Veredicto curado de compatibilidad entre dos productos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Knowledge;

use BSC\Chat\Domain\Sales\RoutineQuestion;
use InvalidArgumentException;

/**
 * Un par de productos con lo que el equipo de BSC decidió y la fuente de esa decisión.
 *
 * El modelo no decide compatibilidades: un par existe solo si alguien del equipo lo cargó con una indicación aprobada
 * y una fuente. Sin fuente no hay veredicto. El par no tiene orden: (3, 7) y (7, 3) son el mismo. Dominio puro.
 */
final readonly class Compatibility {
	/** Se pueden usar juntos, se alternan (días o momentos distintos) o no deben usarse juntos. */
	public const VERDICTS = array( 'combine', 'alternate', 'avoid' );

	public const MAX_NOTE   = 300;
	public const MAX_SOURCE = 120;

	/** Familias de ingredientes cuya mezcla es sensible. Texto sin tildes y en minúsculas. */
	private const FAMILIES = array(
		'retinol' => '/retin|tretinoin|adapalen/',
		'acid'    => '/glycolic|glicolic|salicylic|salicilic|\blactic|\blactico|mandelic|\baha\b|\bbha\b|\bpha\b|exfoliant/',
		'vitamin' => '/ascorb|vitamin c|vitamina c/',
	);

	/** Combinaciones de familias que solo se afirman con una fuente curada. */
	private const SENSITIVE = array(
		array( 'retinol', 'acid' ),
		array( 'vitamin', 'acid' ),
		array( 'retinol', 'vitamin' ),
	);

	/**
	 * Primer producto del par (el de menor identificador).
	 *
	 * @var int
	 */
	public int $first;

	/**
	 * Segundo producto del par.
	 *
	 * @var int
	 */
	public int $second;

	/**
	 * Valida el conjunto completo; un veredicto inválido no existe.
	 *
	 * @param int    $product_a Un producto.
	 * @param int    $product_b El otro producto.
	 * @param string $verdict Uno de `VERDICTS`.
	 * @param string $note Indicación aprobada, en texto plano.
	 * @param string $source Fuente de la decisión; obligatoria.
	 * @throws InvalidArgumentException Con un código estable si algo no es válido.
	 */
	public function __construct( int $product_a, int $product_b, public string $verdict, public string $note, public string $source ) {
		if ( $product_a < 1 || $product_b < 1 || $product_a === $product_b ) {
			throw new InvalidArgumentException( 'invalid_pair' );
		}
		if ( ! in_array( $verdict, self::VERDICTS, true ) ) {
			throw new InvalidArgumentException( 'invalid_verdict' );
		}
		if ( ! self::clean( $note, self::MAX_NOTE ) || ! self::clean( $source, self::MAX_SOURCE ) ) {
			throw new InvalidArgumentException( 'invalid_text' );
		}
		$this->first  = min( $product_a, $product_b );
		$this->second = max( $product_a, $product_b );
	}

	/**
	 * Lee un registro guardado. Uno dañado o sin fuente se descarta entero: es lo mismo que no tener dato.
	 *
	 * @param int   $product_a Un producto.
	 * @param int   $product_b El otro producto.
	 * @param mixed $record Registro con `verdict`, `note` y `source`.
	 */
	public static function from_record( int $product_a, int $product_b, mixed $record ): ?self {
		if ( ! is_array( $record ) ) {
			return null;
		}
		$verdict = $record['verdict'] ?? null;
		$note    = $record['note'] ?? null;
		$source  = $record['source'] ?? null;
		if ( ! is_string( $verdict ) || ! is_string( $note ) || ! is_string( $source ) ) {
			return null;
		}
		try {
			return new self( $product_a, $product_b, $verdict, $note, $source );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Indica si la combinación de ingredientes es de las que solo se afirman con fuente curada.
	 *
	 * Solo sirve para endurecer la derivación y explicar el motivo: nunca para afirmar nada.
	 *
	 * @param string[] $ingredients_a Ingredientes del primer producto.
	 * @param string[] $ingredients_b Ingredientes del segundo producto.
	 */
	public static function is_sensitive( array $ingredients_a, array $ingredients_b ): bool {
		$a = self::present( $ingredients_a );
		$b = self::present( $ingredients_b );
		foreach ( self::SENSITIVE as list( $x, $y ) ) {
			if ( ( in_array( $x, $a, true ) && in_array( $y, $b, true ) ) || ( in_array( $y, $a, true ) && in_array( $x, $b, true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si un producto trae por sí solo una familia sensible (retinoide, ácido exfoliante o vitamina C).
	 *
	 * Sin un par curado, un producto así no se ordena con otro: ordenar es afirmar cómo se combinan.
	 *
	 * @param string[] $ingredients Ingredientes del producto.
	 */
	public static function has_sensitive_family( array $ingredients ): bool {
		return array() !== self::present( $ingredients );
	}

	/**
	 * Familias presentes en una lista de ingredientes.
	 *
	 * @param string[] $ingredients Ingredientes.
	 * @return list<string>
	 */
	private static function present( array $ingredients ): array {
		$text  = RoutineQuestion::fold( implode( ' ', array_filter( $ingredients, 'is_string' ) ) );
		$found = array();
		foreach ( self::FAMILIES as $name => $pattern ) {
			if ( 1 === preg_match( $pattern, $text ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Texto plano, no vacío, de una línea, acotado y sin aspecto de instrucción, enlace o marcador.
	 *
	 * @param string $text Texto.
	 * @param int    $max Largo máximo en caracteres.
	 */
	private static function clean( string $text, int $max ): bool {
		if ( '' === trim( $text ) || mb_strlen( $text, 'UTF-8' ) > $max || ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return false;
		}
		if ( 1 === preg_match( '/[\p{C}<>{}\[\]`]|https?:|www\./u', $text ) ) {
			return false;
		}
		return ! RoutineQuestion::is_unsafe( $text );
	}
}
