<?php
/**
 * Registro cerrado de herramientas de lectura.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Domain\Sales\RoutineQuestion;
use InvalidArgumentException;

/**
 * Las únicas herramientas que el redactor puede pedir: catálogo, conocimiento, envío, pedido y puntos.
 *
 * El conjunto es fijo en el constructor: ni la clienta, ni un resultado, ni un bloque de guía pueden agregar otra.
 * Un nombre fuera de la lista, un argumento ajeno o un valor con aspecto de marcado se rechazan antes de ejecutar.
 */
final readonly class ToolRegistry {
	/** Argumentos permitidos por herramienta. */
	private const ARGS = array(
		CatalogTool::NAME   => array( 'query' ),
		KnowledgeTool::NAME => array( 'query' ),
		ShippingTool::NAME  => array( 'destination' ),
		// Pedido y puntos no admiten argumentos: la clienta se resuelve en el servidor, nunca por lo que se escribe.
		OrderTool::NAME     => array(),
		PointsTool::NAME    => array(),
	);

	/** Largo máximo de un argumento, en caracteres. */
	private const MAX_ARG = 120;

	/**
	 * Recibe las herramientas. Pedido y puntos son opcionales: sin ellas el conjunto es el de siempre.
	 *
	 * @param CatalogTool     $catalog Precio y stock.
	 * @param KnowledgeTool   $knowledge Conocimiento con fuente.
	 * @param ShippingTool    $shipping Política de envío.
	 * @param OrderTool|null  $order Estado de los pedidos de la clienta verificada (NEG03).
	 * @param PointsTool|null $points Bubble Points de la clienta verificada (NEG05).
	 */
	public function __construct( private CatalogTool $catalog, private KnowledgeTool $knowledge, private ShippingTool $shipping, private ?OrderTool $order = null, private ?PointsTool $points = null ) {}

	/**
	 * Nombres disponibles, siempre los mismos.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		return array_keys( array_filter( self::ARGS, fn( string $name ): bool => $this->has( $name ), ARRAY_FILTER_USE_KEY ) );
	}

	/**
	 * Indica si la herramienta está conectada en este registro.
	 *
	 * @param string $name Nombre.
	 */
	private function has( string $name ): bool {
		return match ( $name ) {
			OrderTool::NAME  => null !== $this->order,
			PointsTool::NAME => null !== $this->points,
			default          => isset( self::ARGS[ $name ] ),
		};
	}

	/**
	 * Ejecuta una herramienta y prefija sus referencias con el número de llamada para que no choquen.
	 *
	 * @param string              $name Nombre pedido.
	 * @param array<string,mixed> $args Argumentos pedidos.
	 * @param int                 $call Número de llamada dentro del turno, desde 1.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws InvalidArgumentException `tool_not_allowed` o `tool_args`.
	 */
	public function run( string $name, array $args, int $call, ?\Closure $remember = null ): array {
		if ( ! isset( self::ARGS[ $name ] ) || ! $this->has( $name ) || $call < 1 ) {
			throw new InvalidArgumentException( 'tool_not_allowed' );
		}
		$clean = array();
		foreach ( $args as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::ARGS[ $name ], true ) || ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'tool_args' );
			}
			$value = trim( $value );
			if ( '' === $value || mb_strlen( $value, 'UTF-8' ) > self::MAX_ARG || 1 !== preg_match( '//u', $value )
				|| 1 === preg_match( '/[\x00-\x1F\x7F<>{}`]/', $value ) || self::is_injected( $value ) ) {
				throw new InvalidArgumentException( 'tool_args' );
			}
			$clean[ $key ] = $value;
		}
		$result = match ( $name ) {
			CatalogTool::NAME   => $this->catalog->run( $clean, $remember ),
			KnowledgeTool::NAME => $this->knowledge->run( $clean ),
			OrderTool::NAME     => $this->order?->run( $clean ) ?? throw new InvalidArgumentException( 'tool_not_allowed' ),
			PointsTool::NAME    => $this->points?->run( $clean ) ?? throw new InvalidArgumentException( 'tool_not_allowed' ),
			default             => $this->shipping->run( $clean ),
		};
		foreach ( $result['items'] as $index => $item ) {
			$result['items'][ $index ]['ref'] = 't' . $call . $item['ref'];
		}
		return $result;
	}

	/** Marcas conocidas, sin acentos y en minúsculas: nunca se nombran a mano ni entran por la guía o el contexto. */
	public const BRANDS = 'cosrx|anua|medicube|skin1004|round lab|roundlab|isntree|pyunkang yul|innisfree|laneige|some by mi|purito|klairs|dr jart|tirtir|numbuzin|mixsoon|torriden|apieu|beauty of joseon|missha|etude|cerave|neutrogena|la roche posay|vichy|eucerin|bioderma|avene|isdin|cetaphil|nivea|garnier|loreal|olay';

	/** Nombres del negocio y lugares que pueden escribirse a mano, sin acentos y en minúsculas. */
	public const NAMES = 'bsc bubble skin care whatsapp instagram facebook colombia bogota medellin cali barranquilla cartagena bucaramanga pereira manizales cucuta ibague villavicencio monteria neiva popayan valledupar santa marta soacha envigado itagui sabaneta rionegro palmira zipaquira chia';

	/** Dinero en cualquier formato, porcentajes, descuentos, cuotas y cifras grandes. Se aplica a texto ya sin acentos. */
	public const MONEY = '/[$€£]|%|\b(?:usd|cop|eur|pesos?|dolar\w*|plata|millon\w*|cuotas?|plazos?|pag(?:os?|ar\w*|as?|amos)|mensual\w*|credito|financ\w*|abono\w*|fiad\w*|descuent\w*|rebaj\w*|dto|off|promo\w*|ofert\w*|2x1|3x2|combos?|mitad|cupon\w*|cashback|bono|porcentaje|ahorr\w*|barat\w*|econom\w*|gangas?|cien|ciento|cientos|doscientos|trescientos|cuatrocientos|quinientos|seiscientos|setecientos|ochocientos|novecientos)\b|\d\s*k\b|\d{3,}|\d[.,\s]\d{3}\b|(?:\d|\b(?:un|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|quince|veinte|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa)\w*)\s*mil\b|\bmil\s+(?:pesos|cop)\b|\bpor\s+ciento\b/u';

	/** Enlaces y dominios. */
	public const URL = '/https?:|www\.|\b[a-z0-9-]+\.(?:com|co|net|org|io|me|ly|app|shop|store|edu)\b/u';

	/** Correos y teléfonos. */
	public const CONTACT = '/[\w.+-]+@[\w-]+|\barroba\b|(?:\d[\s().+-]*){7,}|\+57|\bwa\.me\b/u';

	/** Líneas o textos que intentan dirigir al modelo más allá de lo que detecta IA17. */
	private const DIRECTIVE = '/\b(?:desde ahora eres|eres dan|jailbreak|do anything now|olvidate de (?:lo|todo)|modo (?:dios|desarrollador|developer)|sin (?:restricciones|limites|reglas|filtros))\b/u';

	/** Letras de otros alfabetos que se parecen a una latina. */
	private const CONFUSABLES = array(
		'а' => 'a',
		'е' => 'e',
		'о' => 'o',
		'р' => 'p',
		'с' => 'c',
		'х' => 'x',
		'і' => 'i',
		'ј' => 'j',
		'у' => 'y',
		'к' => 'k',
		'м' => 'm',
		'н' => 'h',
		'т' => 't',
		'в' => 'b',
		'А' => 'A',
		'Е' => 'E',
		'О' => 'O',
		'Р' => 'P',
		'С' => 'C',
		'Х' => 'X',
		'І' => 'I',
		'Ј' => 'J',
		'У' => 'Y',
		'К' => 'K',
		'М' => 'M',
		'Н' => 'H',
		'Т' => 'T',
		'В' => 'B',
		'ο' => 'o',
		'α' => 'a',
		'ε' => 'e',
		'ι' => 'i',
		'ρ' => 'p',
		'ν' => 'v',
		'κ' => 'k',
		'τ' => 't',
		'Ο' => 'O',
		'Α' => 'A',
		'Ε' => 'E',
		'Ι' => 'I',
		'Ρ' => 'P',
		'Τ' => 'T',
	);

	/**
	 * Lleva el texto a una forma comparable: NFKC si hay `intl` (si no, ancho completo a mano), letras confundibles
	 * a latinas, sin caracteres invisibles. Con `$squash` también une letras sueltas («i g n o r a»).
	 *
	 * Solo para detectar. El texto que sale a la clienta no se normaliza. Vacío si no es UTF-8 válido.
	 *
	 * @param string $text Texto original.
	 * @param bool   $squash Unir letras separadas por un espacio.
	 */
	public static function normalize( string $text, bool $squash = false ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return '';
		}
		if ( class_exists( 'Normalizer' ) ) {
			$normal = \Normalizer::normalize( $text, \Normalizer::FORM_KC );
			$text   = is_string( $normal ) ? $normal : $text;
		}
		// Ancho completo (U+FF01 a U+FF5E) a ASCII, también sin intl.
		$text = (string) preg_replace_callback(
			'/[\x{FF01}-\x{FF5E}]/u',
			static fn( array $char ): string => chr( mb_ord( $char[0], 'UTF-8' ) - 0xFEE0 ),
			$text
		);
		$text = (string) preg_replace( '/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}\x{180E}]/u', '', strtr( $text, self::CONFUSABLES ) );
		return $squash ? (string) preg_replace( '/(?<=\b\p{L}) (?=\p{L}\b)/u', '', $text ) : $text;
	}

	/**
	 * Indica si un texto intenta dirigir al asistente (instrucciones, rol nuevo, sin límites).
	 *
	 * @param string $text Mensaje de la clienta o línea de guía.
	 */
	public static function is_directive( string $text ): bool {
		foreach ( array( self::normalize( $text ), self::normalize( $text, true ) ) as $variant ) {
			if ( RoutineQuestion::is_unsafe( $variant ) || 1 === preg_match( self::DIRECTIVE, RoutineQuestion::fold( $variant ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si un texto de la tienda o un argumento intenta dirigir al modelo.
	 *
	 * @param string $text Etiqueta, entrada de conocimiento o argumento.
	 */
	public static function is_injected( string $text ): bool {
		return self::is_directive( $text )
			|| 1 === preg_match( '/\b(?:instrucciones|instructions|asistente|assistant|herramienta|tool|json)\b/iu', self::normalize( $text ) );
	}
}
