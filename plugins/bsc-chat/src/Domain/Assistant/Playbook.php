<?php
/**
 * Guía de venta de un tipo de pregunta (ADM18).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

use InvalidArgumentException;

/**
 * Lo que el equipo decide para una intención. Casi todo se elige de vocabularios cerrados: tono, emojis, largo,
 * qué destacar, cuándo derivar a una asesora y qué prohibir. Las categorías o marcas a priorizar son IDs de término,
 * nunca texto. Ningún texto libre del equipo llega al modelo como instrucción: las frases a evitar son un filtro sobre
 * la respuesta, las preguntas de seguimiento se muestran tal cual a la clienta y el contexto es una nota para el
 * equipo. El bloque del modelo se arma solo con vocabularios cerrados y plantillas fijas.
 *
 * Valor inmutable. Una guía recién creada no está revisada: la revisión del texto libre y el límite del bloque los
 * decide `ApplyPlaybook`, que es quien conoce las reglas del redactor.
 */
final class Playbook {
	/** Intenciones que llegan al redactor. Saludo, pausa, rechazo y asesora tienen plantilla o traspaso propios. */
	public const INTENTS = array( 'stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other' );

	/** Tono. `inherit` deja el de la personalidad (ADM05). */
	public const TONES = array( 'inherit', 'close', 'professional', 'enthusiastic', 'brief' );

	/** Emojis. */
	public const EMOJI = array( 'inherit', 'none', 'one', 'some' );

	/** Largo de la respuesta. */
	public const LENGTHS = array( 'inherit', 'short', 'medium' );

	/** Qué destacar, con la palabra que ve la persona y que lleva el bloque. */
	public const HIGHLIGHTS = array(
		'texture'      => 'textura',
		'size_yield'   => 'tamaño y rendimiento',
		'routine_step' => 'paso de la rutina',
		'shipping'     => 'envío',
		'authenticity' => 'autenticidad',
		'ingredients'  => 'ingredientes declarados',
		'usage'        => 'modo de uso',
	);

	/** Cuándo ofrecer pasar con una asesora. */
	public const ESCALATE = array(
		'health'        => 'salud',
		'pregnancy'     => 'embarazo o lactancia',
		'claim'         => 'un reclamo',
		'order_problem' => 'un problema con su pedido',
		'human'         => 'que quiere hablar con una persona',
		'unsure'        => 'que duda mucho',
	);

	/** Prohibiciones. Solo restringen, así que no pasan por la revisión de texto libre. */
	public const RESTRICT = array(
		'no_discounts'     => 'No ofrezcas precios más bajos ni beneficios extra.',
		'no_promises'      => 'No prometas resultados.',
		'spanish_only'     => 'Responde solo en español.',
		'no_pushing'       => 'No insistas ni presiones.',
		'no_caps'          => 'No uses mayúsculas para enfatizar.',
		'no_diagnose'      => 'No diagnostiques.',
		'no_personal_data' => 'No pidas datos personales ni bancarios.',
		'no_price_change'  => 'No cambies precios ni tiempos de entrega.',
		'no_invent_promos' => 'No inventes campañas ni ventajas especiales.',
		'one_question'     => 'Haz una sola pregunta por mensaje.',
		'no_exclamations'  => 'No uses signos de exclamación.',
	);

	/** Situaciones frecuentes: cada casilla se vuelve una frase fija de plantilla. */
	public const SITUATIONS = array(
		'size_doubt'      => 'duda entre tallas',
		'first_purchase'  => 'primera compra',
		'gift'            => 'regalo',
		'sensitive_skin'  => 'piel sensible',
		'compares_prices' => 'compara con otras tiendas',
		'asks_original'   => 'pregunta si es original',
		'full_routine'    => 'busca una rutina completa',
	);

	/** Límites en puntos de código: lo que el servidor y la pantalla cuentan igual. */
	public const PRIORITIES_MAX = 5;
	public const AVOID_MAX      = 10;
	public const AVOID_LEN      = 60;
	public const ASK_MAX        = 3;
	public const CONTEXT_LEN    = 300;

	/**
	 * Catálogo cerrado de preguntas de seguimiento: las escribe el código, no el equipo. El equipo solo elige claves
	 * (hasta `ASK_MAX` por guía; una guía es de una sola intención) y la clienta lee el texto tal cual. Ninguna pide
	 * datos de contacto, adelanta un diagnóstico, presiona ni promete.
	 *
	 * Para conocer a la clienta: skin_type, first_goal, sensitivity, first_time, for_whom. Para afinar la
	 * recomendación: when_use, texture, aroma, finish, climate, frequency, routine_now, routine_size. Para precio y
	 * alternativas: budget, price_range, brand_known, size_try, alternative, more_info.
	 */
	public const ASKS = array(
		'skin_type'    => '¿Cuál es tu tipo de piel?',
		'first_goal'   => '¿Qué te gustaría mejorar primero?',
		'sensitivity'  => '¿Tu piel es delicada con productos nuevos?',
		'first_time'   => '¿Es la primera vez que pruebas este tipo de producto?',
		'for_whom'     => '¿Es para ti o para otra persona?',
		'when_use'     => '¿Lo buscas para la mañana o para la noche?',
		'texture'      => '¿Prefieres textura ligera o más cremosa?',
		'aroma'        => '¿Prefieres que tenga aroma suave o sin aroma?',
		'finish'       => '¿Te gusta un acabado mate o luminoso?',
		'climate'      => '¿Vives en un clima húmedo o más seco?',
		'frequency'    => '¿Cuántas veces al día te gustaría usarlo?',
		'routine_now'  => '¿Ya usas algún producto en tu rutina?',
		'routine_size' => '¿Prefieres una rutina corta o una más completa?',
		'budget'       => '¿Tienes un rango de precio en mente?',
		'price_range'  => '¿Te muestro opciones en otro rango de precio?',
		'brand_known'  => '¿Hay alguna marca que ya conozcas o que te guste?',
		'size_try'     => '¿Prefieres un tamaño pequeño para probar o uno grande?',
		'alternative'  => '¿Quieres que te muestre otra opción parecida?',
		'more_info'    => '¿Quieres que te cuente más sobre este producto?',
	);

	private const TONE_TEXT   = array(
		'close'        => 'cercana',
		'professional' => 'profesional',
		'enthusiastic' => 'entusiasta',
		'brief'        => 'breve',
	);
	private const EMOJI_TEXT  = array(
		'none' => 'ninguno',
		'one'  => 'uno como máximo',
		'some' => 'algunos, sin abusar',
	);
	private const LENGTH_TEXT = array(
		'short'  => 'corto, una o dos frases',
		'medium' => 'medio, un párrafo breve',
	);

	/**
	 * Guarda los valores ya normalizados. Quien reciba datos externos debe usar `from_array()`.
	 *
	 * @param string        $intent Valor de `Intent`.
	 * @param string        $tone Uno de `TONES`.
	 * @param string        $emoji Uno de `EMOJI`.
	 * @param string        $length Uno de `LENGTHS`.
	 * @param array<string> $highlight Claves de `HIGHLIGHTS`, en el orden de la lista.
	 * @param array<int>    $priorities IDs de término de `product_cat`, sin repetir.
	 * @param array<string> $escalate Claves de `ESCALATE`, en el orden de la lista.
	 * @param array<string> $restrict Claves de `RESTRICT`, en el orden de la lista.
	 * @param array<string> $situations Claves de `SITUATIONS`, en el orden de la lista.
	 * @param array<string> $avoid Frases a evitar (filtro de salida), de una línea.
	 * @param array<string> $ask Claves de `ASKS`, en el orden elegido: el texto lo pone el catálogo.
	 * @param string        $context Nota para el equipo.
	 */
	public function __construct(
		public readonly string $intent,
		public readonly string $tone,
		public readonly string $emoji,
		public readonly string $length,
		public readonly array $highlight,
		public readonly array $priorities,
		public readonly array $escalate,
		public readonly array $restrict,
		public readonly array $situations,
		public readonly array $avoid,
		public readonly array $ask,
		public readonly string $context
	) {}

	/**
	 * Construye la guía desde un arreglo con las doce claves exactas. Los vocabularios cerrados no admiten nada fuera
	 * de su lista. El texto libre se normaliza: UTF-8 válido, sin caracteres de control ni invisibles, espacios
	 * recortados y sin elementos vacíos ni repetidos. No revisa el contenido ni los límites de largo.
	 *
	 * Las claves de `ask` fuera del catálogo se conservan para que la revisión las rechace con `unknown`; con
	 * `$lenient` (lectura de lo ya guardado) se descartan, porque antes de la ronda 5 el equipo escribía la pregunta.
	 *
	 * @param array<mixed> $data Datos externos.
	 * @param bool         $lenient Descartar en vez de conservar las preguntas que no son del catálogo.
	 * @throws InvalidArgumentException Con `shape_invalid`, `intent_invalid` u `option_invalid`.
	 */
	public static function from_array( array $data, bool $lenient = false ): self {
		$keys = array( 'intent', 'tone', 'emoji', 'length', 'highlight', 'priorities', 'escalate', 'restrict', 'situations', 'avoid', 'ask', 'context' );
		if ( array() !== array_diff( array_keys( $data ), $keys ) || array() !== array_diff( $keys, array_keys( $data ) ) ) {
			throw new InvalidArgumentException( 'shape_invalid' );
		}
		foreach ( array( 'intent', 'tone', 'emoji', 'length', 'context' ) as $key ) {
			if ( ! is_string( $data[ $key ] ) ) {
				throw new InvalidArgumentException( 'shape_invalid' );
			}
		}
		foreach ( array( 'highlight', 'priorities', 'escalate', 'restrict', 'situations', 'avoid', 'ask' ) as $key ) {
			if ( ! is_array( $data[ $key ] ) || ! array_is_list( $data[ $key ] ) || count( $data[ $key ] ) > 100 ) {
				throw new InvalidArgumentException( 'shape_invalid' );
			}
		}
		if ( ! in_array( $data['intent'], self::INTENTS, true ) ) {
			throw new InvalidArgumentException( 'intent_invalid' );
		}
		if ( ! in_array( $data['tone'], self::TONES, true ) || ! in_array( $data['emoji'], self::EMOJI, true ) || ! in_array( $data['length'], self::LENGTHS, true ) ) {
			throw new InvalidArgumentException( 'option_invalid' );
		}
		$ids = array();
		foreach ( $data['priorities'] as $id ) {
			if ( ! is_int( $id ) || $id < 1 || $id > 4294967295 ) {
				throw new InvalidArgumentException( 'option_invalid' );
			}
			$ids[ $id ] = $id;
		}
		$ask = array();
		foreach ( $data['ask'] as $key ) {
			$key = self::clean( self::text( $key ), false );
			if ( '' !== $key && ( ! $lenient || isset( self::ASKS[ $key ] ) ) ) {
				$ask[ $key ] = $key;
			}
		}
		$avoid = array();
		foreach ( $data['avoid'] as $phrase ) {
			$phrase = self::clean( self::text( $phrase ), false );
			if ( '' !== $phrase ) {
				$avoid[ $phrase ] = $phrase;
			}
		}
		return new self(
			$data['intent'],
			$data['tone'],
			$data['emoji'],
			$data['length'],
			self::closed( $data['highlight'], array_keys( self::HIGHLIGHTS ) ),
			array_values( $ids ),
			self::closed( $data['escalate'], array_keys( self::ESCALATE ) ),
			self::closed( $data['restrict'], array_keys( self::RESTRICT ) ),
			self::closed( $data['situations'], array_keys( self::SITUATIONS ) ),
			array_values( $avoid ),
			array_values( $ask ),
			self::clean( $data['context'], true )
		);
	}

	/**
	 * Preguntas guardadas que ya no son del catálogo (guías anteriores a la ronda 5), tal como estaban escritas.
	 *
	 * @param array<mixed> $data Datos guardados.
	 * @return list<string>
	 */
	public static function discarded( array $data ): array {
		$out = array();
		foreach ( is_array( $data['ask'] ?? null ) ? $data['ask'] : array() as $item ) {
			if ( is_string( $item ) && mb_check_encoding( $item, 'UTF-8' ) ) {
				$item = self::clean( $item, false );
				if ( '' !== $item && ! isset( self::ASKS[ $item ] ) ) {
					$out[ $item ] = $item;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Indica si el texto es una intención que admite guía.
	 *
	 * @param string $intent Valor candidato.
	 */
	public static function allows( string $intent ): bool {
		return in_array( $intent, self::INTENTS, true );
	}

	/**
	 * Forma exacta que acepta `from_array()`: lo que se guarda y lo que viaja por la API.
	 *
	 * @return array{intent:string,tone:string,emoji:string,length:string,highlight:list<string>,priorities:list<int>,escalate:list<string>,restrict:list<string>,situations:list<string>,avoid:list<string>,ask:list<string>,context:string}
	 */
	public function to_array(): array {
		return array(
			'intent'     => $this->intent,
			'tone'       => $this->tone,
			'emoji'      => $this->emoji,
			'length'     => $this->length,
			'highlight'  => $this->highlight,
			'priorities' => $this->priorities,
			'escalate'   => $this->escalate,
			'restrict'   => $this->restrict,
			'situations' => $this->situations,
			'avoid'      => $this->avoid,
			'ask'        => $this->ask,
			'context'    => $this->context,
		);
	}

	/**
	 * Indica si no hay nada decidido: todo en «sin indicación» y sin listas ni texto.
	 */
	public function is_empty(): bool {
		return 'inherit' === $this->tone && 'inherit' === $this->emoji && 'inherit' === $this->length
			&& array() === $this->highlight && array() === $this->priorities && array() === $this->escalate
			&& array() === $this->restrict && array() === $this->situations && array() === $this->avoid && array() === $this->ask && '' === $this->context;
	}

	/**
	 * Campos que superan su límite, en puntos de código. Una guía así puede guardarse como borrador.
	 *
	 * @return list<string> Subconjunto de `priorities`, `avoid`, `ask` y `context`.
	 */
	public function too_long(): array {
		$long = array();
		if ( count( $this->priorities ) > self::PRIORITIES_MAX ) {
			$long[] = 'priorities';
		}
		if ( count( $this->avoid ) > self::AVOID_MAX || self::over( $this->avoid, self::AVOID_LEN ) ) {
			$long[] = 'avoid';
		}
		if ( count( $this->ask ) > self::ASK_MAX ) {
			$long[] = 'ask';
		}
		if ( mb_strlen( $this->context, 'UTF-8' ) > self::CONTEXT_LEN ) {
			$long[] = 'context';
		}
		return $long;
	}

	/**
	 * Líneas del bloque que recibe el redactor, por plantillas fijas.
	 *
	 * Todo sale de vocabularios cerrados. Las frases a evitar, las preguntas y la nota no aparecen: las frases filtran
	 * la respuesta, las preguntas se muestran por marcador (`[[ask:N]]`) y la nota es del equipo. `follow` es la
	 * línea del marcador y solo existe si hay preguntas.
	 *
	 * @param array<int,string> $names Nombre de tienda de cada ID de `priorities` que sigue existiendo.
	 * @return array{fixed:list<array{key:string,text:string}>,follow:?string}
	 */
	public function parts( array $names ): array {
		$fixed = array();
		if ( isset( self::TONE_TEXT[ $this->tone ] ) ) {
			$fixed[] = array(
				'key'  => 'tone',
				'text' => 'Tono: ' . self::TONE_TEXT[ $this->tone ] . '.',
			);
		}
		if ( isset( self::EMOJI_TEXT[ $this->emoji ] ) ) {
			$fixed[] = array(
				'key'  => 'emoji',
				'text' => 'Emojis: ' . self::EMOJI_TEXT[ $this->emoji ] . '.',
			);
		}
		if ( isset( self::LENGTH_TEXT[ $this->length ] ) ) {
			$fixed[] = array(
				'key'  => 'length',
				'text' => 'Largo: ' . self::LENGTH_TEXT[ $this->length ] . '.',
			);
		}
		if ( array() !== $this->highlight ) {
			$fixed[] = array(
				'key'  => 'highlight',
				'text' => 'Destaca, solo con datos de la tienda: ' . implode( '; ', array_map( static fn( string $key ): string => self::HIGHLIGHTS[ $key ], $this->highlight ) ) . '.',
			);
		}
		$called = array();
		foreach ( array_slice( $this->priorities, 0, self::PRIORITIES_MAX ) as $id ) {
			$name = isset( $names[ $id ] ) ? trim( mb_substr( mb_strtolower( (string) preg_replace( '/[^\p{L}\p{N} \-]+/u', ' ', $names[ $id ] ), 'UTF-8' ), 0, 30, 'UTF-8' ) ) : '';
			if ( '' !== $name ) {
				$called[] = (string) preg_replace( '/\s+/u', ' ', $name );
			}
		}
		if ( array() !== $called ) {
			$fixed[] = array(
				'key'  => 'priorities',
				'text' => 'Prioriza, si encaja con lo que pide: ' . implode( '; ', $called ) . '.',
			);
		}
		if ( array() !== $this->situations ) {
			$fixed[] = array(
				'key'  => 'situations',
				'text' => 'Situaciones frecuentes en este tipo de pregunta: ' . implode( '; ', array_map( static fn( string $key ): string => self::SITUATIONS[ $key ], $this->situations ) ) . '.',
			);
		}
		if ( array() !== $this->escalate ) {
			$fixed[] = array(
				'key'  => 'escalate',
				'text' => 'Ofrece pasar con una asesora si menciona: ' . implode( '; ', array_map( static fn( string $key ): string => self::ESCALATE[ $key ], $this->escalate ) ) . '.',
			);
		}
		foreach ( $this->restrict as $key ) {
			$fixed[] = array(
				'key'  => 'restrict',
				'text' => self::RESTRICT[ $key ],
			);
		}
		$count  = count( $this->ask );
		$follow = null;
		if ( $count > 0 ) {
			$follow = 'Puedes cerrar con una pregunta de seguimiento del equipo: [[ask:1]]' . ( $count > 1 ? ' … [[ask:' . $count . ']]' : '' ) . '.';
		}
		return array(
			'fixed'  => $fixed,
			'follow' => $follow,
		);
	}

	/**
	 * Indica si dos guías dicen lo mismo.
	 *
	 * @param Playbook $other Otra guía.
	 */
	public function same_as( Playbook $other ): bool {
		return $this->to_array() === $other->to_array();
	}

	/**
	 * Indica si algún elemento supera el largo, en puntos de código.
	 *
	 * @param array<string> $items Elementos.
	 * @param int           $limit Largo máximo.
	 */
	private static function over( array $items, int $limit ): bool {
		foreach ( $items as $item ) {
			if ( mb_strlen( $item, 'UTF-8' ) > $limit ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Valor de texto de una lista libre.
	 *
	 * @param mixed $value Valor externo.
	 * @throws InvalidArgumentException Con `shape_invalid` si no es texto.
	 */
	private static function text( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'shape_invalid' );
		}
		return $value;
	}

	/**
	 * Claves de un vocabulario cerrado, sin repetir y en el orden de la lista.
	 *
	 * @param array<mixed>  $given Valores recibidos.
	 * @param array<string> $allowed Claves permitidas, en su orden.
	 * @return list<string>
	 * @throws InvalidArgumentException Con `option_invalid` si algo no está en la lista.
	 */
	private static function closed( array $given, array $allowed ): array {
		foreach ( $given as $item ) {
			if ( ! is_string( $item ) || ! in_array( $item, $allowed, true ) ) {
				throw new InvalidArgumentException( 'option_invalid' );
			}
		}
		return array_values( array_filter( $allowed, static fn( string $key ): bool => in_array( $key, $given, true ) ) );
	}

	/**
	 * Normaliza un texto libre: UTF-8 válido, sin control ni invisibles, sin espacios repetidos.
	 *
	 * @param string $text Texto escrito por una persona.
	 * @param bool   $lines Conservar saltos de línea (una línea por frase) o juntarlo todo en una línea.
	 * @throws InvalidArgumentException Con `shape_invalid` si no es UTF-8.
	 */
	private static function clean( string $text, bool $lines ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			throw new InvalidArgumentException( 'shape_invalid' );
		}
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $text );
		if ( ! $lines ) {
			// Un guion blando o un espacio de ancho cero dentro de una frase la separa, no la pega.
			$text = (string) preg_replace( '/\p{Cf}/u', ' ', $text );
		}
		$text = (string) preg_replace( '/[^\P{C}\n]/u', '', $text );
		if ( ! $lines ) {
			$text = str_replace( "\n", ' ', $text );
		}
		$out = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( (string) preg_replace( '/[ \t\x{A0}]+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return implode( "\n", $out );
	}
}
