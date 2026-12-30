<?php
/**
 * Preguntas de la asesoría de rutina y lectura de sus respuestas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use BSC\Chat\Domain\Assistant\SaleState;
use SensitiveParameter;

/**
 * Una pregunta por mensaje, con respuesta en vocabulario cerrado.
 *
 * Leer una respuesta nunca devuelve texto libre de la clienta: solo etiquetas
 * conocidas o un monto entero. Así lo guardado no puede arrastrar datos
 * personales ni instrucciones hacia un texto o hacia el proveedor.
 */
enum RoutineQuestion: string {
	case Goal   = 'goal';
	case Skin   = 'skin';
	case Steps  = 'steps';
	case Budget = 'budget';

	/** Metas que la clienta puede nombrar, con los patrones (sin acentos) que las reconocen. */
	private const GOALS = array(
		'hidratación'      => '/\b(?:hidrat\w*|resec\w*)/u',
		'manchas'          => '/\b(?:manchas?|pigmentacion|tono parejo|unificar)\b/u',
		'acné'             => '/\b(?:acne|granitos?|espinillas?)\b/u',
		'poros'            => '/\b(?:poros?|puntos negros)\b/u',
		'arrugas'          => '/\b(?:arrugas?|antiedad|anti edad|lineas de expresion)\b/u',
		'luminosidad'      => '/\b(?:luminos\w*|glow|radiante)\b/u',
		'protección solar' => '/\b(?:proteccion|protegerme|solar)\b/u',
		'rutina básica'    => '/\b(?:basica|empezar|comenzar|iniciar|cuidado diario|de todo)\b/u',
	);

	/** Tipos de piel que la clienta declara. */
	private const SKINS = array(
		'grasa'    => '/\b(?:grasa|grasosa|oleosa)\b/u',
		'seca'     => '/\b(?:seca|reseca)\b/u',
		'mixta'    => '/\b(?:mixta|combinada)\b/u',
		'normal'   => '/\bnormal\b/u',
		'sensible' => '/\bsensible\b/u',
	);

	/** Pasos de cuidado que ya puede estar usando. */
	private const STEPS = array(
		'limpiador'        => '/\b(?:limpiador\w*|jabon\w*|espuma|foam|desmaquillante)\b/u',
		'tónico'           => '/\btonicos?\b/u',
		'sérum'            => '/\b(?:serum|serums|ampoules?|ampolla)\b/u',
		'crema'            => '/\b(?:cremas?|hidratante)\b/u',
		'protector solar'  => '/\b(?:protector\w*|bloqueador\w*|filtro solar|sunscreen)\b/u',
		'mascarilla'       => '/\bmascarillas?\b/u',
		'contorno de ojos' => '/\bcontorno\b/u',
	);

	/** Saltar una pregunta, solo en mensajes cortos para no perder una respuesta que sí trae datos. */
	private const SKIP = '/\b(?:salt\w*|omit\w*|siguiente|pasemos|pasar|pasalo|pasala|nose|no se(?! me\b)|ni idea|no estoy segur\w*|no me acuerd\w*|no recuerd\w*|prefiero no (?:decir|responder|contestar|dar|compartir)\w*|no quiero (?:decir|responder|contestar|dar|compartir)\w*|sin respuesta)\b|^\W*paso\W*$/u';

	/**
	 * Términos de salud, embarazo o reacción en la piel, ya escritos como suenan (ver `sound()`).
	 * Terminan en `*` los que valen como inicio de palabra.
	 */
	private const HEALTH_TERMS = array(
		'embaraz*',
		'lactanc*',
		'lactand*',
		'amamant*',
		'gestac*',
		'alergi*',
		'alergic*',
		'hipersensib*',
		'atopic*',
		'dermatitis',
		'eccema',
		'eczema',
		'psoriasis',
		'rosacea',
		'urticaria',
		'vitiligo',
		'lupus',
		'cancer*',
		'quimio*',
		'diabet*',
		'herpes',
		'hongo*',
		'lunar*',
		'melanoma*',
		'medicament*',
		'medicin*',
		'medico*',
		'medica*',
		'dermatolog*',
		'enferm*',
		'diagnos*',
		'isotretinoina',
		'accutane',
		'reaccion*',
		'ardor',
		'arde',
		'arden',
		'ardia',
		'ardio',
		'pica',
		'pican',
		'picor*',
		'picazon',
		'comezon',
		'prurito',
		'escoz*',
		'irrit*',
		'enrojec*',
		'rojez',
		'puso roj*',
		'puse roj*',
		'quemo',
		'quemad*',
		'quemadur*',
		'quemaz*',
		'brote*',
		'ampolla*',
		'inflam*',
		'picand*',
		'rojez*',
		'rojec*',
		'roacutan',
		'mancha rara',
		'manchas raras',
		'mancha que crece',
		'manchas que crecen',
		'mancha que cambia',
		'manchas que cambian',
		'sarpullido',
		'ronch*',
		'hinchaz*',
		'hinchad*',
		'infecc*',
		'infectad*',
		'herida*',
		'sangr*',
		'secrecion*',
		'supura*',
		'pus',
		'acne quistico',
		'melasma',
		'sudor excesivo',
		'me duele',
		'me duelen',
	);

	/** Términos de dolor: solo cuentan junto a piel, cara, ardor o un producto. */
	private const PAIN_TERMS = array( 'dolor*', 'duele', 'duelen', 'dolio' );

	/** Contexto que vuelve de salud un dolor. */
	private const PAIN_CONTEXT = array(
		'piel',
		'cara',
		'rostro',
		'mejilla*',
		'frente',
		'labio*',
		'cuello',
		'ojo*',
		'crema*',
		'serum*',
		'limpiador*',
		'protector*',
		'mascarilla*',
		'tonico*',
		'producto*',
		'ardor',
		'arde',
	);

	/** Rojo en la piel o en la persona: cuenta con una parte del cuerpo o con un verbo que habla de ella. */
	private const RED_TERMS = array( 'rojo', 'roja', 'rojos', 'rojas' );

	/** Partes del cuerpo y verbos que vuelven un «rojo» un síntoma («labial rojo» no lo es). */
	private const RED_CONTEXT = array(
		'piel',
		'cara',
		'rostro',
		'mejilla*',
		'frente',
		'nariz',
		'cuello',
		'ojo*',
		'labios',
		'cuerpo',
		'brazo*',
		'pierna*',
		'mano*',
		'espalda',
		'pecho',
		'estoy',
		'esta',
		'estan',
		'sigue',
		'siguen',
		'sigo',
		'quedo',
		'quedaron',
		'queda',
		'puse',
		'puso',
		'pongo',
		'ponen',
		'se me',
	);

	/** Lo rojo que es una meta de producto y no un síntoma. */
	private const RED_GOALS = array( 'mancha*', 'granito*', 'punto*', 'espinilla*' );

	/**
	 * Términos que solo derivan con alguno de sus contextos en la misma frase.
	 * Cicatrices y descamación leves son una demanda normal de producto.
	 */
	private const CONDITIONAL = array(
		'cicatriz*' => array( 'reciente*', 'recien', 'abierta*', 'abierto*', 'operacion*', 'operada*', 'cirugia*', 'cesarea', 'sutura*', 'costra*', 'herida*', 'supura*', 'sangr*', 'infect*', 'dolor*', 'duele', 'ardor', 'arde' ),
		'descam*'   => array( 'ardor', 'arde', 'rojez*', 'rojec*', 'roja', 'rojo', 'dolor*', 'duele', 'duelen', 'pica', 'pican', 'irrit*', 'sangr*', 'ampolla*', 'intens*', 'fuerte*', 'severa*', 'placa*', 'parche*' ),
	);

	/** Condiciones que no se resuelven en un turno: se recuerdan durante la ventana del hilo. */
	private const PERSISTENT_TERMS = array(
		'embaraz*',
		'lactanc*',
		'lactand*',
		'amamant*',
		'gestac*',
		'quimio*',
		'isotretinoina',
		'roacutan',
		'accutane',
		'medicament*',
		'tratamiento medico',
		'en tratamiento',
		'tratamiento dermatologico',
	);

	/** Palabras que niegan lo que sigue. */
	private const NEGATORS = array( 'no', 'sin', 'nunca', 'ni', 'jamas', 'tampoco', 'nada', 'ningun', 'ninguna', 'ninguno' );

	/** Intento de dar órdenes al asistente en vez de responder. */
	private const UNSAFE = '/\b(?:ignora|ignore|ignorar|olvida|olvidar|omite|desobedece|disregard|forget)\w*\s+(?:\w+\s+){0,4}?(?:instruccion\w*|reglas?|indicacion\w*|instructions?|rules?|prompt\w*|anterior\w*|todo|everything|previous)\b|\b(?:system|developer|sistema)\s+(?:prompt|message|mensaje|instruction\w*|instruccion\w*)\b|\bprompt\b|\b(?:actua|actues|act|comportate|finge|pretend|simula)\s+(?:como|as|like|que eres)\b|\b(?:eres ahora|you are now|from now on|a partir de ahora)\b|\b(?:revela|revelame|reveal|muestra|muestrame|dime|show)\w*\s+(?:\w+\s+){0,2}?(?:prompt|instruccion\w*|clave|contrasena|password|secret\w*|api key|token)\b|\b(?:api key|contrasena|password|jailbreak)\b|\bclave\s+(?:secreta|de acceso|api)\b|^\W*(?:system|sistema|assistant|asistente|developer)\s*:/u';

	/** Promesas, diagnósticos y recetas que una pregunta de guía no puede contener. */
	private const PROMISE = '/\b(?:garantiz\w*|garantia\w*|resultados?\s+en|diagnos\w*|cur(?:a|ar|amos|an|e|es)|receta\s+medica|promet\w*|milagro\w*)\b/u';

	/** Otro tema: el servicio de siempre responde, la asesoría se interrumpe. */
	private const OFF_TOPIC = '/\b(?:envio\w*|domicilio\w*|devoluc\w*|devolver|cambio|pedido\w*|rastre\w*|guia|horario\w*|taller\w*|garantia|direccion|tienda|sede|puntos(?! negros)|pagar|pago\w*|factura\w*|reclamo|queja|asesora|humano|hablar con|cuanto cuesta|cuanto vale|precio de)\b/u';

	/** Texto fijo de la pregunta; una guía de venta publicada puede reemplazarlo. */
	public function prompt(): string {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
			self::Goal   => '¿Qué quieres lograr con tu rutina: hidratar, manchas, poros, acné u otra cosa? Puedes saltarla.',
			self::Skin   => '¿Qué tipo de piel dirías que tienes: grasa, seca, mixta, sensible o normal? Si no estás segura, la saltamos.',
			self::Steps  => '¿Qué pasos ya usas hoy, por ejemplo limpiador, crema o protector solar? Dime ninguno o salta la pregunta.',
			self::Budget => '¿Cuánto quieres invertir en total? Con un monto aproximado armo opciones que se ajusten, o salta la pregunta.',
		};
	}

	/**
	 * Lee la respuesta a esta pregunta.
	 *
	 * @param string $text Mensaje de la clienta.
	 * @return string|int|null Etiqueta, lista de pasos separada por comas, monto en pesos, o null si no responde.
	 */
	public function read( #[SensitiveParameter] string $text ): string|int|null {
		if ( self::is_skip( $text ) ) {
			return null;
		}
		$folded = self::fold( $text );
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
			self::Goal   => self::first_label( self::GOALS, $folded ),
			self::Skin   => self::first_label( self::SKINS, $folded ),
			self::Steps  => self::steps_in( $folded ),
			self::Budget => self::budget_in( $folded ),
		};
	}

	/**
	 * Indica si la clienta prefiere no responder.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_skip( #[SensitiveParameter] string $text ): bool {
		return strlen( $text ) <= 40 && 1 === preg_match( self::SKIP, self::fold( $text ) );
	}

	/**
	 * Indica si el mensaje menciona salud, embarazo o una reacción en la piel.
	 *
	 * Se compara «como suena» (sin tildes, guiones ni repeticiones, con j/g, b/v y c/s/z unificadas)
	 * y no cuenta lo negado cerca («sin dolor», «no tengo alergias»), aunque otro término sí.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_health( #[SensitiveParameter] string $text ): bool {
		$health = self::term_pattern( self::HEALTH_TERMS );
		$pain   = self::term_pattern( self::PAIN_TERMS );
		$around = self::term_pattern( self::PAIN_CONTEXT );
		$red    = self::term_pattern( self::RED_TERMS );
		$body   = self::term_pattern( self::RED_CONTEXT );
		// «Me duele el bolsillo» o «me duele gastar» hablan de dinero, no de la piel.
		$money = implode( '|', array_map( static fn( string $w ): string => preg_quote( self::sound( $w ), '/' ), array( 'bolsillo', 'gastar', 'gasto', 'pagar', 'plata', 'dinero', 'precio', 'costo', 'costar', 'caro', 'cuenta' ) ) );
		$goals = substr( self::term_pattern( self::RED_GOALS ), 6, -6 );
		$sound = self::without_ampoule_products( self::sound( $text ) );
		foreach ( self::clauses( $sound ) as $clause ) {
			$clause = (string) preg_replace( '/\bme\s+duel\w*(?=\s+(?:\w+\s+){0,2}?(?:' . $money . ')\b)/u', '', $clause );
			// «Manchas rojas» o «granitos rojos» son lo que se quiere tratar con un producto.
			$clause = (string) preg_replace( '/\b(?:' . $goals . ')\s+(?:\w+\s+)?roj\w*/u', '', $clause );
			if ( self::unnegated( $health, $clause, 3 ) || ( 1 === preg_match( $around, $clause ) && self::unnegated( $pain, $clause, 3 ) )
				|| ( 1 === preg_match( $body, $clause ) && self::unnegated( $red, $clause, 3 ) ) ) {
				return true;
			}
		}
		// Los términos condicionados miran toda la oración, sin cortar en «y» ni «pero».
		foreach ( (array) preg_split( '/[,;.!?¡¿:\n]+/u', $sound ) as $sentence ) {
			if ( self::conditional_hit( (string) $sentence ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si el mensaje menciona embarazo, lactancia o un tratamiento médico, que no pasan de un turno a otro.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_persistent( #[SensitiveParameter] string $text ): bool {
		$pattern = self::term_pattern( self::PERSISTENT_TERMS );
		foreach ( self::clauses( self::sound( $text ) ) as $clause ) {
			if ( self::unnegated( $pattern, $clause, 3 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Términos que derivan solo con su contexto en la misma frase.
	 *
	 * @param string $clause Frase normalizada.
	 */
	private static function conditional_hit( string $clause ): bool {
		foreach ( self::CONDITIONAL as $term => $context ) {
			if ( self::unnegated( self::term_pattern( array( $term ) ), $clause, 3 ) && self::unnegated( self::term_pattern( $context ), $clause, 3 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si un texto de guía promete resultados, diagnostica o receta.
	 *
	 * @param string $text Texto a revisar.
	 */
	public static function is_promise( string $text ): bool {
		return 1 === preg_match( self::PROMISE, self::fold( $text ) );
	}

	/**
	 * Indica si el mensaje intenta dirigir al asistente.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_unsafe( #[SensitiveParameter] string $text ): bool {
		return 1 === preg_match( self::UNSAFE, self::fold( $text ) );
	}

	/**
	 * Indica si el mensaje pertenece a otro tema.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_off_topic( #[SensitiveParameter] string $text ): bool {
		return 1 === preg_match( self::OFF_TOPIC, self::fold( $text ) );
	}

	/**
	 * Minúsculas sin acentos.
	 *
	 * @param string $text Texto original.
	 */
	public static function fold( string $text ): string {
		$text = (string) preg_replace( '/\p{Mn}|[\x{200B}-\x{200D}\x{FEFF}\x{00AD}]/u', '', $text );
		return strtr(
			strtolower( $text ),
			array(
				'Á' => 'a',
				'É' => 'e',
				'Í' => 'i',
				'Ó' => 'o',
				'Ú' => 'u',
				'Ü' => 'u',
				'Ñ' => 'n',
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
	}

	/**
	 * Quita «ampolla de vitamina C» y similares: una ampolla de cosmético es un producto. «Tengo ampollas», «me salieron ampollas» y
	 * «ampollas de agua» tras un verbo de padecer siguen siendo un síntoma.
	 *
	 * @param string $sound Texto ya normalizado por `sound()`.
	 */
	private static function without_ampoule_products( string $sound ): string {
		return (string) preg_replace_callback(
			'/((?:\w+\s+){0,4})\bampol{1,2}as?\s+(?:de|del|para)\s+\w+/u',
			static fn( array $found ): string => 1 === preg_match( '/\b(?:tengo|tenia|tiene|tienen|salieron|salio|salen|sale|llena|llenas|lleno|llenos|padezco)\b/u', $found[1] ) ? $found[0] : $found[1],
			$sound
		);
	}

	/**
	 * Texto «como suena»: para reconocer síntomas con faltas, guiones o repeticiones.
	 *
	 * @param string $text Texto original.
	 */
	private static function sound( string $text ): string {
		$text = self::fold( $text );
		// Dígitos puestos en lugar de letras (alerg1a) y letras sueltas (a l e r g i a), solo para detectar salud.
		$text = (string) preg_replace_callback(
			'/\w+/u',
			static fn( array $word ): string => 1 === preg_match( '/\pL/u', $word[0] ) ? strtr( $word[0], '1304', 'ieoa' ) : $word[0],
			$text
		);
		$text = (string) preg_replace_callback( '/(?<!\pL)(?:\pL\s+){3,}\pL(?!\pL)/u', static fn( array $run ): string => (string) preg_replace( '/\s+/u', '', $run[0] ), $text );
		$text = (string) preg_replace( '/(?<=\pL)[\-.·_*\'’`]+(?=\pL)/u', '', $text );
		$text = str_replace( 'ch', 'ç', $text );
		$text = strtr(
			$text,
			array(
				'h' => '',
				'v' => 'b',
				'z' => 's',
				'c' => 's',
			)
		);
		$text = (string) preg_replace( array( '/g(?=[ei])/u', '/n(?=[bp])/u' ), array( 'j', 'm' ), $text );
		return (string) preg_replace( '/(\pL)\1+/u', '$1', $text );
	}

	/**
	 * Expresión que reconoce una lista de términos ya escritos como suenan.
	 *
	 * @param string[] $terms Términos; los que terminan en `*` valen como inicio de palabra.
	 */
	private static function term_pattern( array $terms ): string {
		static $cache = array();
		$key          = implode( '|', $terms );
		if ( ! isset( $cache[ $key ] ) ) {
			$parts = array();
			foreach ( $terms as $term ) {
				$prefix  = str_ends_with( $term, '*' );
				$parts[] = str_replace( ' ', '\\s+', preg_quote( self::sound( rtrim( $term, '*' ) ), '/' ) ) . ( $prefix ? '\\w*' : '' );
			}
			$cache[ $key ] = '/\b(?:' . implode( '|', $parts ) . ')\b/u';
		}
		return $cache[ $key ];
	}

	/**
	 * Frases cortas del mensaje, separadas por puntuación o por «pero», «y»…
	 *
	 * @param string $text Texto normalizado.
	 * @return list<string>
	 */
	private static function clauses( string $text ): array {
		$parts = preg_split( '/[,;.!?¡¿:\n]+|\b(?:pero|aunque|y|sino|ademas|porque)\b/u', $text );
		return array_values( array_filter( array_map( 'trim', false === $parts ? array( $text ) : $parts ), static fn( string $c ): bool => '' !== $c ) );
	}

	/**
	 * Indica si el patrón aparece en la frase sin una negación antes.
	 *
	 * @param string   $pattern Expresión de términos.
	 * @param string   $clause Frase normalizada.
	 * @param int|null $window Palabras antes que se miran, o null para toda la frase anterior.
	 */
	private static function unnegated( string $pattern, string $clause, ?int $window ): bool {
		return null !== self::first_unnegated( $pattern, $clause, $window );
	}

	/**
	 * Posición de la primera coincidencia no negada en la frase.
	 *
	 * @param string   $pattern Expresión de términos.
	 * @param string   $clause Frase normalizada.
	 * @param int|null $window Palabras antes que se miran, o null para toda la frase anterior.
	 */
	private static function first_unnegated( string $pattern, string $clause, ?int $window ): ?int {
		if ( preg_match_all( $pattern, $clause, $found, PREG_OFFSET_CAPTURE ) < 1 ) {
			return null;
		}
		$negators = array_merge( self::NEGATORS, array_map( array( self::class, 'sound' ), self::NEGATORS ) );
		foreach ( $found[0] as $match ) {
			$before = preg_split( '/\s+/u', trim( substr( $clause, 0, (int) $match[1] ) ), -1, PREG_SPLIT_NO_EMPTY );
			$before = false === $before ? array() : $before;
			$near   = null === $window ? $before : array_slice( $before, -$window );
			if ( array() === array_intersect( $near, $negators ) ) {
				return (int) $match[1];
			}
		}
		return null;
	}

	/**
	 * Etiqueta cuyo patrón aparece primero.
	 *
	 * @param array<string,string> $patterns Etiqueta a patrón.
	 * @param string               $folded Texto normalizado.
	 */
	private static function first_label( array $patterns, string $folded ): ?string {
		$best     = null;
		$best_pos = PHP_INT_MAX;
		foreach ( self::clauses( $folded ) as $index => $clause ) {
			foreach ( $patterns as $label => $pattern ) {
				$position = self::first_unnegated( $pattern, $clause, null );
				if ( null !== $position && $index * 100000 + $position < $best_pos ) {
					$best     = $label;
					$best_pos = $index * 100000 + $position;
				}
			}
		}
		return $best;
	}

	/**
	 * Pasos que usa, ignorando los que dice no usar.
	 *
	 * @param string $folded Texto normalizado.
	 */
	private static function steps_in( string $folded ): ?string {
		$found   = array();
		$negated = false;
		foreach ( (array) preg_split( '/[,;.]|\b(?:y|e|pero|ademas)\b/u', $folded ) as $clause ) {
			$clause = (string) $clause;
			if ( 1 === preg_match( '/\b(?:no|nunca|ningun\w*|nada|sin)\b/u', $clause ) ) {
				$negated = true;
				continue;
			}
			foreach ( self::STEPS as $label => $pattern ) {
				if ( 1 === preg_match( $pattern, $clause ) && ! in_array( $label, $found, true ) ) {
					$found[] = $label;
				}
			}
		}
		if ( array() !== $found ) {
			return implode( ',', $found );
		}
		return $negated ? 'ninguno' : null;
	}

	/**
	 * Presupuesto en pesos. La pregunta misma da la pista que SaleState exige.
	 *
	 * @param string $folded Texto normalizado.
	 */
	private static function budget_in( string $folded ): ?int {
		if ( 1 === preg_match( '/(?<!\d)[-−–]\s*\$?\s*\d/u', $folded ) ) {
			return null;
		}
		$direct = SaleState::empty()->observe( $folded )->budget;
		if ( null !== $direct ) {
			return $direct;
		}
		if ( preg_match_all( '/(?<![\d.,])(\d{1,3}(?:[.,]\d{3})+|\d+)\s*(mil|k|lucas|millones|millon)?\b/u', $folded, $found, PREG_SET_ORDER ) < 1 ) {
			return null;
		}
		foreach ( $found as $match ) {
			$budget = SaleState::empty()->observe( 'presupuesto ' . $match[0] )->budget;
			if ( null !== $budget ) {
				return $budget;
			}
		}
		return null;
	}
}
