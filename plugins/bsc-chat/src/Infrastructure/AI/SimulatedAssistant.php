<?php
/**
 * Asistente simulado y determinista para la demostración local.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Sales\BudgetMemory;
use BSC\Chat\Application\Sales\BuildSelection;
use BSC\Chat\Application\Sales\WithinBudget;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\ReplyWriter;

/**
 * Sin proveedor de IA: clasifica por reglas sobre el texto normalizado y redacta solo con frases fijas y marcadores.
 *
 * Como clasificador, lo que no reconoce o toca salud, reclamos o una persona devuelve `Human`: lo atiende una asesora.
 * Como redactor, nunca escribe un hecho. Pide herramientas de lectura (catálogo, conocimiento, envío, pedido, puntos) y compone
 * la respuesta con `[[price:]]`, `[[name:]]`, `[[url:]]` y `[[kb:]]`: `ComposeReply` los sustituye y `GroundingGuard` los revisa
 * igual que con un proveedor real. Si ninguna herramienta trae algo, responde sin hechos y `ComposeReply` deriva.
 */
final class SimulatedAssistant implements IntentClassifier, ReplyWriter {
	// La salud, la negación y los temas ajenos los decide `AssistantPolicy` (VENTA02): un solo léxico para todos los caminos.

	/** Reclamos y amenazas. */
	private const CLAIM = '/\b(?:devolv\w*|devoluc\w*|reembols\w*|estafa\w*|queja\w*|reclam\w*|denunc\w*|fraude\w*|robo|robaron|enga\w*|no me (?:llego|han enviado|respondieron)|nunca llego|mal servicio|defectuos\w*|danad\w*|abogad\w*|demanda\w*|cobraron)\b/u';

	/** Petición de una persona. */
	private const HUMAN = '/\b(?:asesor\w*|humano|persona real|agente|alguien del equipo|atencion al cliente|hablar con (?:alguien|una persona))\b/u';

	/** Palabras de saludo y cortesía que no piden nada. */
	private const GREETING = '/\b(?:hola|holi|hey|buenas|buenos|buen|dias|dia|tardes|noches|saludos|que|tal|como|estas|estan|todo|bien)\b/u';

	/** «Recomiéndame» por sí solo también puede introducir una búsqueda con límite de precio. */
	private const ROUTINE_CONTEXT = '/\b(?:rutinas?|paso a paso|piel|que (?:uso|usar|me sirve))\b/u';

	/** Temas por palabras clave, en orden de prioridad. */
	private const TOPICS = array(
		'points'   => '/\b(?:puntos?|bubble points|saldo|canje\w*)\b/u',
		'order'    => '/\b(?:pedido\w*|mi orden|rastre\w*|seguimiento|guia de|numero de guia)\b/u',
		'shipping' => '/\b(?:envio\w*|enviar\w*|domicilio|despach\w*|entrega\w*|flete)\b/u',
		'buy'      => '/\b(?:comprar\w*|compro|me lo llevo|lo llevo|link de pago|como pago|carrito)\b/u',
		'compare'  => '/\b(?:compar\w*|diferencia\w*|versus|vs|cual es mejor|mejor entre)\b/u',
		'lower'    => '/\b(?:presupuesto|gastar menos|barat\w*|econom\w*|menos de)\b/u',
		'concern'  => '/\b(?:caro|cara|costoso|costosa)\b/u',
		'routine'  => '/\b(?:rutina|paso a paso|recomiend\w*|recomendar\w*|sugier\w*|que (?:uso|usar|me sirve)|piel (?:grasa|seca|mixta|sensible))\b/u',
		'product'  => '/\b(?:precio\w*|cuesta\w*|cuanto|vale|valen|tienen|tiene|hay|venden|disponib\w*|stock|agotad\w*|busco|necesito|quiero)\b/u',
	);

	/** Palabras que no describen el producto. */
	private const STOP = 'hola buenas buenos dias tardes noches tienen tiene tienes hay tengan venden vende quiero quisiera necesito busco busca me puedes puede podrian ayudar ayudas con un una unos unas el la los las lo de del al para por que cual cuales cuanto cuanta cuesta cuestan vale valen precio precios valor tienen disponible disponibles stock favor gracias algo algun alguna alguno comprar compro llevar quedan mi mis tu tus a en y o si no es esta estan muy mas menos barato barata baratos baratas economico economica presupuesto gastar recomiendas recomiendame recomienda sugieres sugiere comparar compara diferencia entre versus vs pagar link carrito ver tengo son ser fue hoy ahora donde como cuando';

	/**
	 * Tipos de producto en español y su nombre en el catálogo de la tienda, cuyos nombres están en inglés.
	 *
	 * Solo se prueba después de la búsqueda tal cual: no cambia lo que la clienta ve, solo cómo se busca.
	 */
	private const ALIASES = array(
		'protector solar'  => 'sun',
		'bloqueador solar' => 'sun',
		'filtro solar'     => 'sun',
		'bloqueador'       => 'sun',
		'protector'        => 'sun',
		'solar'            => 'sun',
		'limpiador'        => 'cleanser',
		'limpiadora'       => 'cleanser',
		'desmaquillante'   => 'cleansing',
		'hidratante'       => 'moisturizer',
		'tonico'           => 'toner',
		'mascarilla'       => 'mask',
		'ampolla'          => 'ampoule',
		'esencia'          => 'essence',
		'crema'            => 'cream',
		'exfoliante'       => 'peeling',
		'contorno de ojos' => 'eye',
	);

	/**
	 * Consumo informado de la última llamada: sin proveedor real es simbólico.
	 *
	 * @var array{prompt_tokens:int,completion_tokens:int}|null
	 */
	private ?array $usage = null;

	/**
	 * Texto original del turno (VENTA04). El contexto del redactor llega con las cifras redactadas por la privacidad, así que el monto
	 * de un presupuesto («80 mil», «100.000») solo se lee del mensaje original, y solo para que `WithinBudget` filtre con él: nunca
	 * viaja a un proveedor ni se escribe en una respuesta. Sin esta lectura el redactor pide que la clienta repita su tope.
	 *
	 * @var (\Closure():string)|null
	 */
	private ?\Closure $turn = null;

	/** Memoria del tope del hilo (VENTA04): solo el número, con caducidad, calculado por el servidor. */
	private ?BudgetMemory $memory = null;

	/** Hilo del turno, para la memoria del tope. */
	private ?\Closure $thread = null;

	/**
	 * Da al redactor el lector del texto original del turno (solo `Module` y las pruebas lo conectan).
	 *
	 * @param callable():string $turn Texto original del turno, o vacío si no se conoce.
	 */
	public function read_turn( callable $turn ): self {
		$this->turn = \Closure::fromCallable( $turn );
		return $this;
	}

	/**
	 * Conecta la memoria del tope entre turnos (solo `Module` y las pruebas). El tope nunca pasa por el modelo.
	 *
	 * @param BudgetMemory      $memory Almacén del tope del hilo.
	 * @param callable():string $thread Identificador del hilo del turno, o vacío.
	 */
	public function keep_budget( BudgetMemory $memory, callable $thread ): self {
		$this->memory = $memory;
		$this->thread = \Closure::fromCallable( $thread );
		return $this;
	}

	/**
	 * Tema de un mensaje según palabras clave. Es la única fuente de verdad del clasificador y del redactor.
	 *
	 * @param string $message Mensaje de la clienta.
	 * @return string `health`, `claim`, `human`, `offtopic`, `decline`, `greet`, `points`, `order`, `shipping`, `buy`, `compare`, `lower`, `concern`, `routine`, `product`, `budget` (un tope de gasto, VENTA04) o `unknown`.
	 */
	public static function topic( #[\SensitiveParameter] string $message ): string {
		$text = self::plain( $message );
		if ( '' === $text ) {
			return 'unknown';
		}
		if ( null !== AssistantPolicy::health_risk( $message ) ) {
			return 'health';
		}
		if ( 1 === preg_match( self::CLAIM, $text ) ) {
			return 'claim';
		}
		if ( 1 === preg_match( self::HUMAN, $text ) ) {
			return 'human';
		}
		if ( AssistantPolicy::off_topic( $message ) ) {
			return 'offtopic';
		}
		// Una negación («no quiero comprar el aceite») nunca abre una compra ni un cambio.
		if ( AssistantPolicy::denies_action( $message ) ) {
			return 'decline';
		}
		if ( '' === trim( (string) preg_replace( self::GREETING, ' ', $text ) ) ) {
			return 'greet';
		}
		// Un tope de gasto («tengo 80 mil», «máximo 100.000», «entre 50 y 70 mil», «hasta 1 palo») es una recomendación dentro del presupuesto
		// (VENTA04), también si menciona el envío. La cuenta (puntos, pedidos) y la rutina siguen sus propios caminos.
		if ( 1 !== preg_match( self::TOPICS['points'], $text ) && 1 !== preg_match( self::TOPICS['order'], $text ) && 1 !== preg_match( self::ROUTINE_CONTEXT, $text ) && ( WithinBudget::mentions( $message ) || WithinBudget::clears( $message ) ) ) {
			return 'budget';
		}
		foreach ( self::TOPICS as $topic => $pattern ) {
			if ( 1 === preg_match( $pattern, $text ) ) {
				// «Quiero dos tónicos»: una cantidad y un producto son una compra aunque falte «comprar» (VENTA03).
				// «Quiero saber», «quiero información» no llevan cantidad ni producto y siguen siendo una consulta.
				return 'product' === $topic && BuildSelection::is_bare_order( $message ) ? 'buy' : $topic;
			}
		}
		// Una lista de cantidades y productos sin verbo («dos limpiadores y un tónico») es un pedido (VENTA03).
		return BuildSelection::is_bare_order( $message ) ? 'buy' : 'unknown';
	}

	/**
	 * Intención de posventa del mensaje (MVP01, solo simulación): `address` («cambiar la dirección»), `paylink` («me reenvías el link
	 * de pago») o vacío. Quien actúa es `Module`, que llama a `ChangeAddress` o `ResendPayLink`; ambos exigen una clienta verificada.
	 *
	 * @param string $message Mensaje de la clienta.
	 * @return string `address`, `paylink` o cadena vacía.
	 */
	public static function postsale( #[\SensitiveParameter] string $message ): string {
		$text = self::plain( $message );
		if ( null !== AssistantPolicy::health_risk( $message ) || 1 === preg_match( self::CLAIM, $text ) || AssistantPolicy::denies_action( $message ) ) {
			return '';
		}
		if ( 1 === preg_match( '/\b(?:cambi\w*|modific\w*|actualiz\w*|corrig\w*|corregir)\b.*\bdireccion\b|\bdireccion\b.*\b(?:cambi\w*|modific\w*|actualiz\w*|corrig\w*)\b/u', $text ) ) {
			return 'address';
		}
		if ( 1 === preg_match( '/\b(?:link|enlace)\b.*\bpago\b|\bpago\b.*\b(?:link|enlace)\b/u', $text )
			&& 1 === preg_match( '/\b(?:reenv\w*|envi\w*|mand\w*|pas\w*|dame|damelo|necesito|otra vez|de nuevo|nuevamente)\b/u', $text ) ) {
			return 'paylink';
		}
		return '';
	}

	/**
	 * Número de pedido que la clienta nombra («pedido 123», «pedido #123»), o cero.
	 *
	 * @param string $message Mensaje de la clienta.
	 */
	public static function order_number( #[\SensitiveParameter] string $message ): int {
		return 1 === preg_match( '/\b(?:pedido|orden)\s*(?:numero|no\.?|n[°º])?\s*#?\s*(\d{1,9})\b/iu', $message, $found ) ? (int) $found[1] : 0;
	}

	/**
	 * Número de pedido que pide la clienta en este mensaje, como texto, o vacío (VENTA07). Si nombra dos números distintos no se
	 * adivina cuál: vacío, y la herramienta pide el número. Solo cuenta el mensaje actual, nunca una compra anterior del hilo.
	 *
	 * @param string $message Mensaje de la clienta.
	 */
	public static function order_reference( #[\SensitiveParameter] string $message ): string {
		$found = array();
		if ( false === preg_match_all( '/\b(?:pedido|orden)\s*(?:numero|no\.?|n[°º])?\s*#?\s*(\d{1,9})\b/iu', $message, $found ) ) {
			return '';
		}
		$numbers = array_values( array_unique( array_map( static fn( string $number ): string => (string) (int) $number, $found[1] ) ) );
		return 1 === count( $numbers ) && '0' !== $numbers[0] ? $numbers[0] : '';
	}

	/**
	 * Dirección nueva escrita tras «a», «por», «es» o dos puntos («cambiar la dirección a Calle 1 # 2-3, Bogotá»). Vacía si no hay.
	 *
	 * @param string $message Mensaje de la clienta.
	 */
	public static function new_address( #[\SensitiveParameter] string $message ): string {
		if ( 1 === preg_match( '/direcci[oó]n(?:\s+d[eo]l?\s+(?:mi\s+)?(?:pedido|orden)\s*#?\s*\d+)?\s*(?::|\ba\b|\bpor\b|\bes\b|\bnueva\b:?)\s*(.{8,})$/iu', trim( $message ), $found ) ) {
			return trim( $found[1] );
		}
		return '';
	}

	/**
	 * Lo que la clienta nombra del producto, sin palabras de relleno. Vacío si no nombra nada.
	 *
	 * @param string $message Mensaje de la clienta.
	 */
	public static function product_query( #[\SensitiveParameter] string $message ): string {
		$stop  = array_fill_keys( explode( ' ', self::STOP ), 1 );
		$words = array();
		foreach ( (array) preg_split( '/\s+/', self::plain( $message ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			if ( ! isset( $stop[ $word ] ) && strlen( (string) $word ) > 1 ) {
				$words[] = $word;
			}
		}
		return implode( ' ', array_slice( $words, 0, 6 ) );
	}

	/**
	 * Consulta de catálogo con los tipos de producto en el idioma de los nombres de la tienda. Igual si no hay ninguno que traducir.
	 *
	 * @param string $query Lo que la clienta nombra, de `product_query()`.
	 */
	public static function catalog_alias( string $query ): string {
		foreach ( self::ALIASES as $spanish => $english ) {
			if ( 1 === preg_match( '/\b' . preg_quote( $spanish, '/' ) . '\b/u', $query ) ) {
				return $english;
			}
		}
		return $query;
	}

	/**
	 * Intención del turno. Salud, reclamos, personas y lo desconocido van a una asesora.
	 *
	 * @param SafeContext $context Texto autorizado.
	 */
	public function classify( SafeContext $context ): Intent {
		return match ( self::topic( self::message( $context ) ) ) {
			'greet'                              => Intent::Greet,
			'offtopic'                           => Intent::Other,
			'decline'                            => Intent::Decline,
			'buy'                                => Intent::Buy,
			'compare'                            => Intent::CompareSizes,
			'lower', 'budget'                    => Intent::LowerSpend,
			'concern'                            => Intent::PriceConcern,
			'product'                            => Intent::Stock,
			'points', 'order', 'shipping', 'routine' => Intent::Explore,
			default                              => Intent::Human,
		};
	}

	/**
	 * Siguiente paso: una herramienta que aún no se probó o la respuesta con marcadores.
	 *
	 * @param SafeContext                                                                   $context Conversación ya minimizada.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados del turno.
	 * @param string                                                                        $guidance Estilo: este redactor no lo usa.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 */
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
		$this->usage = array(
			'prompt_tokens'     => 1,
			'completion_tokens' => 1,
		);
		$message     = self::message( $context );
		$topic       = self::topic( $message );
		$query       = self::product_query( $message );
		$raw         = mb_substr( self::plain( $message ), 0, 100, 'UTF-8' );
		if ( in_array( $topic, array( 'health', 'claim', 'human', 'offtopic', 'decline' ), true ) ) {
			// Nunca se busca ni se vende sobre salud, reclamos, personas, temas ajenos o una negación.
			return $this->reply( 'No encuentro eso con seguridad.' );
		}
		if ( 'budget' === $topic ) {
			// Recomendar dentro del tope (VENTA04): el servidor lee el monto y filtra con precios y existencias reales.
			return $this->budgeted( $message, $observations );
		}
		if ( 'routine' === $topic && null !== $this->remembered() && 1 !== preg_match( self::ROUTINE_CONTEXT, $raw ) ) {
			// «¿Qué limpiador me recomiendas?» después de «tengo 80 mil»: se usa el tope del hilo si el mensaje nombra un producto.
			$rest = WithinBudget::strip( self::plain( $message ) );
			if ( '' !== $rest && array() !== BuildSelection::requests( $rest ) ) {
				return $this->budgeted( $message, $observations );
			}
		}
		$lines = 'buy' === $topic ? BuildSelection::requests( $message ) : array();
		if ( array() !== $lines && ( count( $lines ) > 1 || $lines[0]['explicit'] ) ) {
			// Un pedido con varias líneas o con cantidad (VENTA03): cada línea se consulta aparte y nunca se elige una variante por la clienta.
			return $this->order( $lines, $observations );
		}
		if ( in_array( $topic, array( 'buy', 'compare', 'lower', 'concern', 'product' ), true ) && '' === $query && array() === $observations ) {
			return $this->reply( '¿Qué producto o tipo de producto te interesa?' );
		}
		$alias = self::catalog_alias( $query );
		$plan  = match ( $topic ) {
			'points'   => array( array( 'points', array() ) ),
			'order'    => array( array( 'order', array() ) ),
			'shipping' => array( array( 'shipping', array() ) ),
			'routine'  => array( array( 'knowledge', array( 'query' => '' !== $query ? $query : $raw ) ), array( 'catalog', array( 'query' => '' !== $query ? $query : $raw ) ), array( 'catalog', array( 'query' => self::catalog_alias( '' !== $query ? $query : $raw ) ) ) ),
			'unknown'  => array( array( 'knowledge', array( 'query' => $raw ) ) ),
			default    => array( array( 'catalog', array( 'query' => $query ) ), array( 'catalog', array( 'query' => $alias ) ), array( 'knowledge', array( 'query' => $query ) ) ),
		};
		$tried = array_map( static fn( array $observation ): string => $observation['tool'] . '|' . wp_json_encode( $observation['args'] ), $observations );
		foreach ( $plan as $step ) {
			if ( in_array( $step[0] . '|' . wp_json_encode( $step[1] ), $tried, true ) ) {
				continue;
			}
			// Con un resultado ya utilizable no se prueba la alternativa.
			if ( null !== $this->usable( $observations ) ) {
				break;
			}
			if ( '' === ( $step[1]['query'] ?? 'x' ) ) {
				continue;
			}
			return array(
				'kind' => 'tool',
				'tool' => $step[0],
				'args' => $step[1],
			);
		}
		$found = $this->usable( $observations );
		return $this->reply( null === $found ? 'No encuentro eso con seguridad.' : $this->compose( $topic, $found ) );
	}

	/** Consumo de la última llamada. */
	public function usage(): ?array {
		return $this->usage;
	}

	/**
	 * Texto de la clienta: el último turno suyo si el contexto trae historial.
	 *
	 * @param SafeContext $context Contexto del turno.
	 */
	private static function message( #[\SensitiveParameter] SafeContext $context ): string {
		$text = $context->text;
		return 1 === preg_match( '/(?:^|\n)C: ([^\n]*)\s*$/u', $text, $last ) ? $last[1] : $text;
	}

	/**
	 * Minúsculas, sin acentos ni signos.
	 *
	 * @param string $text Texto original.
	 */
	private static function plain( #[\SensitiveParameter] string $text ): string {
		$fold = RoutineQuestion::fold( $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $fold ) ) );
	}

	/**
	 * Respuesta final con la forma del puerto.
	 *
	 * @param string $text Texto con marcadores.
	 * @return array{kind:string,text:string}
	 */
	private function reply( string $text ): array {
		return array(
			'kind' => 'reply',
			'text' => $text,
		);
	}

	/**
	 * Siguiente paso para un pedido de varias líneas: una consulta por línea (como mucho tres herramientas por turno) y, al
	 * terminar, una respuesta que lista las opciones reales de cada línea y pide la presentación que falte.
	 *
	 * Nunca escribe un precio, un total ni una existencia: solo marcadores sobre lo que trajo el catálogo. Las cantidades no se
	 * repiten aquí; las cotiza el servidor con `BuildSelection` y `QuoteCart`.
	 *
	 * @param list<array{quantity:?int,explicit:bool,phrase:string,queries:list<string>,singular:string,chunk:int,remove:bool}> $lines Líneas del pedido.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados del turno.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 */
	private function order( array $lines, array $observations ): array {
		if ( count( $lines ) > 3 || in_array( true, array_column( $lines, 'remove' ), true ) ) {
			return $this->reply( 'Son varios productos. ¿Me los das de a tres, con la presentación de cada uno, para cotizarlos con precisión?' );
		}
		$found = $this->gather( $lines, $observations );
		if ( null !== $found['tool'] ) {
			return $found['tool'];
		}
		$chosen   = $found['chosen'];
		$chains   = $found['chains'];
		$by_query = $found['by_query'];
		$ordinals = array( 'primer', 'segundo', 'tercer' );
		$body     = array();
		$asks     = false;
		$missing  = false;
		$skipped  = false;
		foreach ( array_keys( $lines ) as $index ) {
			$items = array_slice( $chosen[ $index ] ?? array(), 0, 4 );
			if ( array() === $items ) {
				// Sin resultados tras buscar es «no hay coincidencia»; sin alcanzar a buscar (tope de herramientas) es otra cosa.
				$searched = array() !== $chains[ $index ] && array() === array_diff( $chains[ $index ], array_keys( $by_query ) );
				$missing  = $missing || $searched;
				$skipped  = $skipped || ! $searched;
				continue;
			}
			if ( 1 === count( $items ) ) {
				$ref    = (string) $items[0]['ref'];
				$body[] = false === $items[0]['available'] ? '[[name:' . $ref . ']] está agotado por ahora.' : '[[name:' . $ref . ']] cuesta [[price:' . $ref . ']].';
				continue;
			}
			$asks   = true;
			$body[] = 'Para el ' . $ordinals[ $index ] . ' producto tengo más de una presentación. ¿Cuál prefieres?';
			foreach ( $items as $item ) {
				$ref    = (string) $item['ref'];
				$body[] = '- ' . ( false === $item['available'] ? '[[name:' . $ref . ']] está agotado por ahora.' : '[[name:' . $ref . ']] cuesta [[price:' . $ref . ']].' );
			}
		}
		if ( array() === $body && ! $skipped ) {
			return $this->reply( 'No encuentro eso con seguridad.' );
		}
		if ( $missing ) {
			$body[] = 'De alguno de los productos no encuentro coincidencia con seguridad.';
		}
		if ( $skipped ) {
			$body[] = 'No alcancé a revisar alguno de los productos. ¿Me lo confirmas en otro mensaje, con su presentación y cantidad?';
		}
		$body[] = $asks ? 'Dime cuál presentación quieres de cada uno y cuántas unidades, y te armo la cotización.' : 'Confírmame la presentación exacta y las cantidades de cada uno para cotizarlos.';
		return $this->reply( implode( "\n", $body ) );
	}

	/**
	 * Recomendación dentro de un tope de gasto (VENTA04): una consulta de catálogo por línea y, con sus resultados, la decisión de `WithinBudget`.
	 *
	 * El monto sale del mensaje original y solo lo usa el servidor. Esta respuesta no escribe un importe: cada precio es un marcador sobre
	 * lo que trajo el catálogo, y que algo quepa (o no) lo decide `WithinBudget`. No cotiza, no reserva y no elige una variante por la
	 * clienta: cotizar sigue siendo la selección explícita de VENTA03.
	 *
	 * @param string                                                                        $message Mensaje del turno (el del contexto, redactado).
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados del turno.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 */
	private function budgeted( string $message, array $observations ): array {
		return $this->budget_reply( $message, $observations );
	}

	/**
	 * Tope vigente del hilo en centavos (VENTA04), o nulo.
	 */
	private function remembered(): ?int {
		return null === $this->memory || null === $this->thread ? null : $this->memory->get( (string) ( $this->thread )() );
	}

	/**
	 * Cuerpo de `budgeted()`.
	 *
	 * @param string                                                                        $message Mensaje del turno.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 */
	private function budget_reply( string $message, array $observations ): array {
		$raw    = null === $this->turn ? '' : trim( (string) ( $this->turn )() );
		$source = '' !== $raw ? $raw : $message;
		$thread = null === $this->thread ? '' : (string) ( $this->thread )();
		// Sin el texto original las cifras llegan redactadas («máximo [número]»): no se adivina el monto.
		$budget = '' === $raw && 1 === preg_match( '/\bnumero\b/', self::plain( $message ) ) ? WithinBudget::parse( '' ) : WithinBudget::parse( $source );
		if ( WithinBudget::NONE === $budget['status'] && WithinBudget::clears( $source ) ) {
			null === $this->memory || $this->memory->clear( $thread );
			return $this->reply( 'Listo, ya no uso un tope de presupuesto para recomendarte.' );
		}
		if ( WithinBudget::OK === $budget['status'] ) {
			// Solo el número del tope, ya calculado por el servidor, se guarda: un tope nuevo reemplaza al anterior.
			null === $this->memory || $this->memory->set( $thread, $budget['high'] - ( $budget['strict'] ? 1 : 0 ) );
		} elseif ( WithinBudget::NONE === $budget['status'] && null !== $this->remembered() ) {
			$budget = array(
				'status'   => WithinBudget::OK,
				'why'      => '',
				'low'      => 0,
				'high'     => (int) $this->remembered(),
				'strict'   => false,
				'shipping' => 'unknown',
			);
		}
		if ( WithinBudget::AMBIGUOUS === $budget['status'] ) {
			return $this->reply( 'currency' === $budget['why'] ? 'Como manejo los precios en moneda colombiana, ¿me confirmas tu presupuesto en esa moneda?' : '¿Ese monto es en moneda colombiana? Escríbelo completo para no equivocarme.' );
		}
		if ( WithinBudget::OK !== $budget['status'] ) {
			return $this->reply( 'No alcancé a leer tu presupuesto con seguridad. ¿Me lo escribes completo y en moneda colombiana?' );
		}
		$rest  = WithinBudget::strip( $source );
		$lines = '' === $rest ? array() : BuildSelection::requests( $rest );
		if ( array() === $lines ) {
			return $this->reply( 'Con gusto. ¿Qué producto o tipo de producto buscas? Escríbelo junto con tu presupuesto y reviso lo que entra.' );
		}
		if ( count( $lines ) > 3 || in_array( true, array_column( $lines, 'remove' ), true ) ) {
			return $this->reply( 'Son varios productos. ¿Me los das de a tres, con la presentación de cada uno, para ver qué entra en tu presupuesto?' );
		}
		foreach ( $lines as $line ) {
			if ( null !== $line['quantity'] && ( $line['quantity'] < 1 || $line['quantity'] > 20 ) ) {
				return $this->reply( 'No entendí bien las cantidades. ¿Me las confirmas?' );
			}
		}
		$found = $this->gather( $lines, $observations );
		if ( null !== $found['tool'] ) {
			return $found['tool'];
		}
		$sets = array();
		foreach ( array_keys( $lines ) as $index ) {
			$items = array_map(
				static fn( array $item ): array => array(
					'ref'         => (string) $item['ref'],
					'price_cents' => (int) $item['price_cents'],
					'available'   => true === ( $item['available'] ?? null ),
				),
				$found['chosen'][ $index ] ?? array()
			);
			if ( array() === $items ) {
				$searched = array() !== $found['chains'][ $index ] && array() === array_diff( $found['chains'][ $index ], array_keys( $found['by_query'] ) );
				return $this->reply( $searched ? 'De alguno de los productos no encuentro coincidencia con seguridad. ¿Me lo confirmas con otro nombre?' : 'No alcancé a revisar alguno de los productos. ¿Me lo confirmas en otro mensaje?' );
			}
			$sets[] = array(
				'qty'   => max( 1, (int) ( $lines[ $index ]['quantity'] ?? 1 ) ),
				'items' => $items,
			);
		}
		$engine = new WithinBudget();
		$fact   = static fn( string $ref ): string => '- [[name:' . $ref . ']] cuesta [[price:' . $ref . ']] y está disponible.';
		// El servidor no calcula el envío: se dice que el precio es solo del producto y se ofrece una asesora para el total exacto.
		$note   = 'Ten en cuenta que el precio es solo del producto y el envío se calcula al finalizar la compra. Si necesitas el total exacto, te paso con una asesora.';
		$ask    = '¿Tu presupuesto incluye el envío? ' . $note;
		if ( 1 === count( $sets ) && 1 === $sets[0]['qty'] ) {
			$out    = $engine->select( $sets[0]['items'], $budget );
			$prices = array_column( $sets[0]['items'], 'price_cents', 'ref' );
			// «Menos de 50 mil» excluye 50 mil aunque el precio sea igual al límite.
			$at_limit = $budget['strict'] && ( $prices[ $out['nearest'] ] ?? null ) === $budget['high'];
			$above    = $at_limit ? 'no cumple el límite que pediste.' : 'supera tu presupuesto.';
			return match ( $out['status'] ) {
				WithinBudget::OK            => $this->reply( implode( "\n", array_merge( array( 'Para tu presupuesto tengo estas opciones:' ), array_map( $fact, $out['refs'] ), $out['ask_shipping'] ? array( $ask ) : ( $out['product_only'] ? array( $note ) : array() ), array( 'Dime cuál te interesa y la cotizo.' ) ) ) ),
				WithinBudget::IMPOSSIBLE    => $this->reply( 'Con ese presupuesto no encuentro una opción que quepa. Lo más cercano es [[name:' . $out['nearest'] . ']], que cuesta [[price:' . $out['nearest'] . ']] y ' . ( 'above' === $out['side'] ? $above : 'no llega al rango que buscabas.' ) . ' ¿Quieres que lo considere o prefieres ajustar el presupuesto?' ),
				default                     => $this->reply( 'No encuentro eso con seguridad.' ),
			};
		}
		$out  = $engine->combo( $sets, $budget );
		$fits = max( array_column( $sets, 'qty' ) ) > 1 ? 'Con las cantidades que pides, en conjunto entran en tu presupuesto.' : 'En conjunto entran en tu presupuesto.';
		return match ( $out['status'] ) {
			WithinBudget::OK            => $this->reply( implode( "\n", array_merge( array( 'Para tu presupuesto, esto es lo que mejor se ajusta:' ), array_map( $fact, $out['picks'] ), array( $fits ), $out['ask_shipping'] ? array( $ask ) : ( $out['product_only'] ? array( $note ) : array() ), array( 'Si te sirve, dime las cantidades y te armo la cotización.' ) ) ) ),
			WithinBudget::IMPOSSIBLE    => $this->reply( implode( "\n", array_merge( array( $out['each_fits'] ? 'Cada producto cabe por separado, pero juntos superan tu presupuesto, así que no armo la selección con ese tope.' : 'Con ese presupuesto no alcanza para todo lo que pides.', 'Lo más cercano sería:' ), array_map( $fact, $out['picks'] ), array( '¿Me autorizas a ampliar el presupuesto para armarla, o prefieres dejar uno por fuera?' ) ) ) ),
			default                     => $this->reply( 'No encuentro eso con seguridad.' ),
		};
	}

	/**
	 * Consultas de catálogo de un pedido de varias líneas: la siguiente herramienta que falta o, si ya se consultó todo, lo elegido por línea.
	 *
	 * Una consulta por línea y como mucho tres herramientas por turno. Nunca elige una variante por la clienta: devuelve todas las
	 * ofertas con precio de la primera consulta que trajo algo.
	 *
	 * @param list<array{quantity:?int,explicit:bool,phrase:string,queries:list<string>,singular:string,chunk:int,remove:bool}> $lines Líneas del pedido.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados del turno.
	 * @return array{tool:?array{kind:string,tool?:string,args?:array<string,string>,text?:string},chosen:array<int,list<array<string,mixed>>>,chains:array<int,list<string>>,by_query:array<string,array<string,mixed>>}
	 */
	private function gather( array $lines, array $observations ): array {
		$by_query = array();
		foreach ( $observations as $observation ) {
			if ( 'catalog' === $observation['tool'] && is_string( $observation['args']['query'] ?? null ) ) {
				$by_query[ $observation['args']['query'] ] = $observation['result'];
			}
		}
		$chains = array();
		foreach ( $lines as $index => $line ) {
			// Con varias líneas solo caben tres consultas: una frase sin medida se busca por su tipo de producto, que trae todas las presentaciones.
			$full  = (string) $line['singular'];
			$head  = self::head( $full );
			if ( 1 === count( $lines ) ) {
				$order = array( (string) $line['queries'][0], $full, $head );
			} else {
				$order = 1 === preg_match( '/\d/', $full ) ? array( $full, $head ) : array( $head, $full );
			}
			$chains[ $index ] = array_values( array_unique( array_merge( $order, array( self::catalog_alias( $head ) ) ) ) );
		}
		$chosen = array();
		for ( $round = 0; $round < 4; $round++ ) {
			foreach ( $lines as $index => $line ) {
				if ( isset( $chosen[ $index ] ) || ! isset( $chains[ $index ][ $round ] ) ) {
					continue;
				}
				$query = $chains[ $index ][ $round ];
				if ( ! isset( $by_query[ $query ] ) ) {
					if ( count( $observations ) >= 3 ) {
						continue;
					}
					return array(
						'tool'     => array(
							'kind' => 'tool',
							'tool' => 'catalog',
							'args' => array( 'query' => $query ),
						),
						'chosen'   => array(),
						'chains'   => $chains,
						'by_query' => $by_query,
					);
				}
				$result = $by_query[ $query ];
				if ( false === ( $result['empty'] ?? true ) && array() !== ( $result['items'] ?? array() ) ) {
					$chosen[ $index ] = array_values( array_filter( $result['items'], static fn( array $item ): bool => is_int( $item['price_cents'] ?? null ) ) );
				}
			}
		}
		return array(
			'tool'     => null,
			'chosen'   => $chosen,
			'chains'   => $chains,
			'by_query' => $by_query,
		);
	}

	/**
	 * Tipo de producto con el que empieza una frase en singular («protector solar suave» → «protector solar», «espuma calmante» → «espuma»).
	 *
	 * @param string $phrase Frase sin acentos y en singular.
	 */
	private static function head( string $phrase ): string {
		$best = '';
		foreach ( array_keys( self::ALIASES ) as $type ) {
			if ( strlen( $type ) > strlen( $best ) && 1 === preg_match( '/^' . preg_quote( $type, '/' ) . '\b/u', $phrase ) ) {
				$best = $type;
			}
		}
		return '' !== $best ? $best : (string) strtok( $phrase, ' ' );
	}

	/**
	 * Primer resultado con contenido.
	 *
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados.
	 * @return array{tool:string,items:list<array<string,mixed>>}|null
	 */
	private function usable( array $observations ): ?array {
		foreach ( $observations as $observation ) {
			if ( false === ( $observation['result']['empty'] ?? true ) && array() !== ( $observation['result']['items'] ?? array() ) ) {
				return array(
					'tool'  => $observation['tool'],
					'items' => $observation['result']['items'],
				);
			}
		}
		return null;
	}

	/**
	 * Frases fijas y marcadores sobre los resultados. Nunca un dato escrito a mano.
	 *
	 * @param string                                             $topic Tema del turno.
	 * @param array{tool:string,items:list<array<string,mixed>>} $found Resultado utilizable.
	 */
	private function compose( string $topic, array $found ): string {
		$items = $found['items'];
		if ( 'catalog' !== $found['tool'] ) {
			$lines = array();
			$links = array();
			foreach ( array_slice( $items, 0, 4 ) as $item ) {
				$lines[] = '[[kb:' . $item['ref'] . ']]';
				if ( in_array( $item['kind'], array( 'order', 'points' ), true ) && is_string( $item['url'] ?? null ) && '' !== $item['url'] && array() === $links ) {
					$links[] = 'Puedes ingresar aquí: [[url:' . $item['ref'] . ']]';
				}
				if ( 'knowledge' === $item['kind'] || 'shipping' === $item['kind'] ) {
					break;
				}
			}
			return implode( "\n", array_merge( $lines, $links ) );
		}
		$products = array_values( array_filter( $items, static fn( array $item ): bool => is_int( $item['price_cents'] ?? null ) ) );
		if ( 'lower' === $topic ) {
			usort( $products, static fn( array $first, array $second ): int => $first['price_cents'] <=> $second['price_cents'] );
		}
		// Lo que se puede comprar va primero. El orden entre iguales es el del catálogo.
		usort( $products, static fn( array $first, array $second ): int => (int) ( false === $first['available'] ) <=> (int) ( false === $second['available'] ) );
		$products = array_slice( $products, 0, 3 );
		if ( array() === $products ) {
			return 'No encuentro eso con seguridad.';
		}
		$lines = array(
			match ( $topic ) {
				'lower'   => 'Para gastar menos, mira estas opciones.',
				'compare' => 'Te dejo los precios para que compares.',
				'concern' => 'Te entiendo. Mira estas opciones.',
				default   => 'Claro, mira lo que encontré.',
			},
		);
		if ( 'buy' === $topic ) {
			// El enlace va justo después del producto al que pertenece, como exige el guardia.
			$products = array_slice( array_values( array_filter( $products, static fn( array $item ): bool => true === $item['available'] ) ), 0, 1 );
		}
		foreach ( $products as $item ) {
			$ref = (string) $item['ref'];
			if ( false === $item['available'] ) {
				$lines[] = '[[name:' . $ref . ']] está agotado por ahora.';
			} elseif ( true === $item['available'] ) {
				$lines[] = '[[name:' . $ref . ']] cuesta [[price:' . $ref . ']] y está disponible.';
			} else {
				$lines[] = '[[name:' . $ref . ']] cuesta [[price:' . $ref . ']].';
			}
			if ( 'buy' === $topic && is_string( $item['url'] ?? null ) && '' !== $item['url'] ) {
				$lines[] = 'Puedes verlo y comprarlo aquí: [[url:' . $ref . ']]';
			}
		}
		if ( 'buy' === $topic && 1 === count( $lines ) ) {
			return 'No encuentro eso disponible con seguridad.';
		}
		return implode( "\n", $lines );
	}
}
