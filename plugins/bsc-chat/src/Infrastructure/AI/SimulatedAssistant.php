<?php
/**
 * Asistente simulado y determinista para la demostración local.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Sales\BuildSelection;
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
	 * Tema de un mensaje según palabras clave. Es la única fuente de verdad del clasificador y del redactor.
	 *
	 * @param string $message Mensaje de la clienta.
	 * @return string `health`, `claim`, `human`, `offtopic`, `decline`, `greet`, `points`, `order`, `shipping`, `buy`, `compare`, `lower`, `concern`, `routine`, `product` o `unknown`.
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
			'lower'                              => Intent::LowerSpend,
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
						'kind' => 'tool',
						'tool' => 'catalog',
						'args' => array( 'query' => $query ),
					);
				}
				$result = $by_query[ $query ];
				if ( false === ( $result['empty'] ?? true ) && array() !== ( $result['items'] ?? array() ) ) {
					$chosen[ $index ] = array_values( array_filter( $result['items'], static fn( array $item ): bool => is_int( $item['price_cents'] ?? null ) ) );
				}
			}
		}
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
