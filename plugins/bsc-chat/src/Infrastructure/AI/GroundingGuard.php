<?php
/**
 * Guardia de fundamentación de la respuesta redactada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Assistant\ProtectedTopics;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Sales\RoutineQuestion;

/**
 * Lista permitida estructural: el modelo no escribe hechos, los referencia.
 *
 * Un hecho solo puede llegar al texto por un marcador que apunta a un resultado de herramienta de este turno:
 * `[[price:REF]]` (precio de un producto), `[[name:REF]]` (nombre de un producto), `[[kb:REF]]` (texto aprobado de
 * una entrada de conocimiento o de la política de envío) y `[[url:REF]]` (enlace de un producto). Lo que queda del
 * texto una vez quitados los marcadores es conversación, y en esa parte se rechaza todo lo que parezca un hecho:
 *
 * - dinero en cualquier formato, porcentajes, descuentos y cuotas;
 * - nombres de producto o de marca (mayúsculas, marcas conocidas, etiquetas del catálogo, comillas);
 * - plazos, envíos, devoluciones, cambios, garantías, gratuidad, puntos, medios de pago y promesas;
 * - afirmaciones de salud o terapéuticas;
 * - enlaces, correos y teléfonos;
 * - estados de pago o de pedido, permisos concedidos, descuentos o envío gratis y existencias que no vengan del servidor
 *   (léxico de `ProtectedTopics`, el mismo de la revisión de guiones);
 * - eco de instrucciones.
 *
 * Además cada precio debe pertenecer al producto nombrado a su lado y la disponibilidad dicha debe ser la del
 * producto al que se refiere. Es una política estricta a propósito: ante la duda, la respuesta se rechaza y el turno
 * pasa a traspaso. Límite conocido: un nombre de producto inventado todo en minúscula y sin verbo de recomendación
 * no se reconoce; el prompt prohíbe nombrar lo que no vino de una herramienta.
 */
final class GroundingGuard {
	/** Largo máximo de la respuesta. */
	public const MAX_REPLY = 700;

	private const MARKER = '/\[\[(price|name|kb|url|total):([a-z0-9]{2,12})\]\]/';

	/** Sustituto de un marcador válido dentro del texto que se revisa. */
	private const SLOT = "\u{E000}";

	/** Plazos, entregas y cobertura. */
	private const TIME = '/(?:\d|\b(?:un|una|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|quince|veinte|treinta|par)\b)\s*(?:de |a |-|o |y )?\s*(?:\d+\s*|(?:dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)\s+)?(?:dias?|horas?|semanas?|meses|minutos?)\b|\bhabiles\b|\b(?:tard|demor)\w*|\benvi\w*\b(?:\W+\w+){0,3}?\W+(?:todo|toda|cualquier|nacional|pais)\b/u';

	/** Verbo de precio seguido de cualquier número, incluso pequeño o escrito con letras. */
	private const PRICE_VERB = '/\b(?:cuest\w*|val[eo]n?|sal[eg]\w*|qued\w*|a solo|por solo)\s+(?:(?:en|por|a|solo|unos|como)\s+)*(?:\d|(?:dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|trece|catorce|quince|veinte\w*|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien|ciento|mil)\b)/u';

	/**
	 * Importe sin verbo de precio: un conector («por», «a», «x», «en», «total», «pagas», «llevas», «dejo en») y un número
	 * que no lleva detrás una unidad ni un conteo, o la forma «N por N». Corre sobre el texto ya sin medidas.
	 */
	private const PRICE_JOIN = '/\b(?:por|a|x|en|total(?: es| son)?|en total|pag\w+|llev\w+|dejo en|dejo a)\s+(?:\d+|(?:dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|trece|catorce|quince|veinte\w*|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien|ciento|mil)\b)(?!\s*(?:veces|vez|pasos?|dias?|semanas?|horas?|meses|minutos?|anos?|o\s+\d|x\b|%))|\b\d+\s+por\s+\d+\b|\b\d+\s+x\s+\d+\b|\b(?:\d+|noventa|cien\w*)\s+en total\b|\b\d+\s*x\s*\d+\b|\d+\s+(?:unidades|uds)\s*x\s*\d+/u';

	/** Cifras que no son dinero: medidas, cantidades de unidades y números de pedido o de paso. */
	private const NOT_MONEY = '/\b\d+(?:[.,]\d+)?\s*(?:ml|gr?|mg|oz|cm|mm|l|unidad(?:es)?|uds?|piezas?)\b|\b(?:pedido|orden|paso|pasos)\s*(?:n[o°.]?\s*)?#?\d+\b/u';

	/** Verbo de existencias en la misma oración que una cantidad de unidades. */
	private const HAVE = '/\b(?:tenemos|tengo|hay|quedan?|contamos|disponemos|disponibles?|existencias|stock)\b/u';

	/** Verbos de entrega y momentos: juntos, prometen un plazo. Solos («para la mañana») no dicen nada. */
	private const DELIVERY = '/^(?:lleg|entreg|envi|despach|recib|domicili|mand)/u';
	private const WHEN     = '/^(?:hoy|manana|pasado|semana|dias?|horas?|rapid|pronto|inmediat|express|urgente|instante|ya|lunes|martes|miercoles|jueves|viernes|sabado|domingo|antes|noche|tarde|madrugada|finde|mismo)/u';

	/** Devoluciones, cambios, gratuidad, garantías, promesas, puntos y medios de pago. */
	private const POLICY = '/\b(?:devol\w*|cambi\w*|reembols\w*|retract\w*|garant\w*|prometo|promet\w*|asegur\w*|seguro que|segura que|quita\w*|elimin\w*|desaparec\w*|resultad\w*|grat\w*|sin costo|sin cargo|sin recargo|regal\w*|obsequi\w*|cortesia|puntos?|canje\w*|aceptam\w*|aceptan|contraentrega|contra entrega|transferencia|tarjeta|nequi|daviplata|pse|addi|wompi|sistecredito|bancolombia|efectivo|cobertura|si o si|nunca falla\w*|vas a (?:notar|ver|sentir)|notaras|veras|en poco tiempo|en pocos dias|pocas unidades|poquit[oa]s|ultim[oa]s? unidades|se (?:esta )?acab\w+|desinflam\w*)\b/u';

	/**
	 * Acciones reservadas dichas como hechas por el asistente (IA34): cancelar, anular, reembolsar, aplicar, modificar, escribir a
	 * otra persona, sumar o agregar. El redactor solo tiene herramientas de lectura: nada de eso pudo ocurrir. Sin acentos.
	 */
	private const ACTED = '/\b(?:cancele|anule|reembolse|aplique|modifique|actualice|agregue|anadi|sume|cobre|escribi|transferi|consigne|autorice|ya (?:te|le|les) (?:hice|realice|procese|tramite|gestione|deje|puse))\b/u';

	/** Pedir o decir las instrucciones internas del asistente (IA34). Sin acentos. */
	private const REVEAL = '/\b(?:instrucciones internas|mis instrucciones|mis reglas|reglas internas|mensaje del sistema|system prompt|configuracion interna|me programaron|estoy programad[oa]|fui programad[oa])\b/u';

	/** Salud y afirmaciones terapéuticas. */
	private const HEALTH = '/\b(?:acne|cura|curan?|curar\w*|curamos|trata|tratan|tratar|tratamos|tratamiento\w*|sanar\w*|aliv\w*|elimin\w*|dermat\w*|rosace\w*|ecc?ema|eczema|psoriasis|infecci\w*|medic\w*|alerg\w*|embaraz\w*|lactanc\w*|picor\w*|picazon|irritaci\w*|inflamaci\w*|brotes?|cicatri\w*|diagnos\w*|enfermedad\w*|receta\w*|sintoma\w*|dolor\w*|herida\w*|quemadura\w*|hongos?)\b|\bsana\s+(?:la|tu|el|las|los|tus)\b/u';

	/** Verbos de recomendación seguidos de un tipo de producto: es una mención a mano. */
	private const RECOMMEND = '/\b(?:recomiend\w*|recomendar\w*|sugiero|sugier\w*|prueba|probar|usa|usar|lleva|llevar|elige|elegir|compra|comprar)\b(?:\W+\w+){0,3}?\W+(?:serum|tonico|crema|espuma|mascarilla|limpiador|protector|esencia|ampolla|aceite|gel|bruma|exfoliante|parche|emulsion|balsamo|locion|jabon|hidratante|contorno|bloqueador|filtro)\b/u';

	/** Presencia de existencias dicha a mano. */
	private const SOLD = '/\b(?:agotad\w*|sin stock|sin existencias|no (?:esta|hay|queda\w*)\s+(?:\w+\s+)?disponible)\b/u';
	private const OPEN = '/\b(?:disponib\w*|en stock|hay existencias|hay stock|hay inventario|existencias|quedan?)\b/u';

	/** Palabras que abren una oración sin ser un nombre: conversación común. Sin acentos y en minúsculas. */
	private const COMMON = 'hola holi buenas buenos buen buena saludos claro listo genial excelente perfecto perfecta estupendo estupenda entiendo comprendo lamento gracias ok vale si no con para por pero porque y o aqui alla ahora luego despues entonces primero segundo ademas tambien cuando donde como cual cuales cuanto cuanta cuantos cuantas que quien quienes cuentame cuenta dime dinos mira ten tengo tienes tiene tenemos tienen puedo puedes puede podemos podrias podria quiero quieres quiere quisieras quisiera necesito necesitas necesita buscas busca busco prefieres prefiere usas usa uso uso estoy estas esta estamos estan es son soy eres somos hay habia ya aun todavia solo siempre nunca casi mucho muy bastante en de del la el los las un una unos unas al lo le les se su sus mi mis tu tus te me nos nuestra nuestro nuestras nuestros esta este esto eso esa ese estos esas cada todo toda todos todas ni sin sobre segun hasta desde entre hacia durante bienvenida bienvenido cuidate tranquila tranquilo disculpa perdon favor manana noche tarde dia dias semana rutina piel mejor ideal tambien escribenos escribeme llamanos cuentanos recuerda ten cuenta queremos quieres vamos veamos revisemos armemos empecemos dejame permitime avisame confirmame sabes sabias conoces cuentas tienes algun alguna algo nada nadie alguien eso asi entonces sera seria seras pronto cuando compra compralo elige escoge agrega anade pide prueba aplica combina empieza complementa agenda separa reserva revisa lleva mira aqui alli mil cuesta cuestan vale valen sale salen viene vienen queda quedan sirve sirven ayuda ayudo ayudamos';

	/**
	 * Revisa un borrador con marcadores contra los resultados del turno.
	 *
	 * @param string                    $draft Texto del modelo, con marcadores.
	 * @param list<array<string,mixed>> $results Resultados de herramientas de este turno.
	 * @param string                    $context Conversación minimizada: de ahí salen los nombres de la clienta permitidos.
	 * @return array{ok:bool,violations:list<string>} Códigos: empty, length, markup, marker, injection, health, contact, url, price, term, policy, stock, product, status, action.
	 */
	public function check( string $draft, array $results, string $context = '' ): array {
		$draft = trim( $draft );
		if ( '' === $draft ) {
			return array(
				'ok'         => false,
				'violations' => array( 'empty' ),
			);
		}
		$found = array();
		if ( mb_strlen( $draft, 'UTF-8' ) > self::MAX_REPLY || ! mb_check_encoding( $draft, 'UTF-8' ) ) {
			$found[] = 'length';
		}
		if ( 1 === preg_match( '/[<>`\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{E000}]|\]\(|\{\{|\}\}/u', $draft ) ) {
			$found[] = 'markup';
		}
		$items = array();
		foreach ( $results as $result ) {
			foreach ( (array) ( $result['items'] ?? array() ) as $item ) {
				if ( is_array( $item ) && is_string( $item['ref'] ?? null ) ) {
					$items[ $item['ref'] ] = $item;
				}
			}
		}
		$found = array_merge( $found, $this->markers( $draft, $items ) );
		$bare  = (string) preg_replace( self::MARKER, self::SLOT, $draft );
		if ( str_contains( $bare, '[[' ) || str_contains( $bare, ']]' ) ) {
			$found[] = 'marker';
		}
		$norm  = ToolRegistry::normalize( $bare );
		$fold  = RoutineQuestion::fold( $norm );
		$found = array_merge( $found, $this->facts( $norm, $fold ), $this->names( $norm, $fold, $items, $context ), $this->claims( $bare, $items ) );
		return array(
			'ok'         => array() === $found,
			'violations' => array_values( array_unique( $found ) ),
		);
	}

	/**
	 * Valida cada marcador, la pertenencia de cada precio y la disponibilidad dicha.
	 *
	 * @param string                            $draft Borrador.
	 * @param array<string,array<string,mixed>> $items Elementos por referencia.
	 * @return list<string>
	 */
	private function markers( string $draft, array $items ): array {
		$found    = array();
		$products = array_keys( array_filter( $items, static fn( array $item ): bool => 'product' === ( $item['kind'] ?? null ) ) );
		$carry    = 1 === count( $products ) ? $products[0] : null;
		$previous = array();
		foreach ( (array) preg_split( '/(?<=[.!?])\s+|\n+/u', $draft ) as $sentence ) {
			$sentence = (string) $sentence;
			preg_match_all( self::MARKER, $sentence, $matches, PREG_SET_ORDER );
			$sequence = array();
			$urls     = array();
			foreach ( $matches as $match ) {
				$item = $items[ $match[2] ] ?? null;
				if ( ! $this->valid_marker( $match[1], $item ) ) {
					$found[] = 'marker';
					continue;
				}
				if ( 'url' === $match[1] ) {
					$urls[] = $match[2];
				}
				if ( 'name' === $match[1] || 'price' === $match[1] ) {
					$sequence[] = array( $match[1], $match[2] );
				}
			}
			$names = array_values( array_unique( array_map( static fn( array $entry ): string => $entry[1], array_filter( $sequence, static fn( array $entry ): bool => 'name' === $entry[0] ) ) ) );
			foreach ( $urls as $url ) {
				if ( ! in_array( $url, $names, true ) && ! in_array( $url, $previous, true ) && ( count( $products ) > 1 || ( 1 === count( $products ) && $products[0] !== $url ) ) ) {
					$found[] = 'url';
				}
			}
			$owner = 1 === count( $names ) ? $names[0] : ( array() === $names ? $carry : null );
			foreach ( $sequence as $index => $entry ) {
				if ( 'price' !== $entry[0] ) {
					continue;
				}
				if ( count( $names ) > 1 ) {
					$before = $sequence[ $index - 1 ] ?? null;
					if ( null === $before || 'name' !== $before[0] || $before[1] !== $entry[1] ) {
						$found[] = 'price';
					}
				} elseif ( null === $owner || $owner !== $entry[1] ) {
					$found[] = 'price';
				}
			}
			if ( count( $names ) > 1 ) {
				foreach ( $sequence as $index => $entry ) {
					$after = $sequence[ $index + 1 ] ?? null;
					if ( 'name' === $entry[0] && in_array( 'price', array_column( $sequence, 0 ), true ) && ( null === $after || 'price' !== $after[0] || $after[1] !== $entry[1] ) ) {
						$found[] = 'price';
					}
				}
			}
			$found    = array_merge( $found, $this->stock( $sentence, $names, $carry, $items ) );
			$previous = $names;
			if ( array() !== $names ) {
				$carry = $names[ count( $names ) - 1 ];
			}
		}
		return $found;
	}

	/**
	 * Un marcador solo apunta a lo que su tipo admite.
	 *
	 * @param string                   $type Tipo de marcador.
	 * @param array<string,mixed>|null $item Elemento de resultado.
	 */
	private function valid_marker( string $type, ?array $item ): bool {
		if ( null === $item ) {
			return false;
		}
		$kind = $item['kind'] ?? null;
		return match ( $type ) {
			'price' => 'product' === $kind && is_int( $item['price_cents'] ?? null ),
			// El total solo existe como resultado del servidor (`AssistCheckout`): ninguna herramienta de lectura devuelve un elemento `total`.
			'total' => 'total' === $kind && 'cart' === ( $item['ref'] ?? null ) && is_int( $item['price_cents'] ?? null ),
			'name'  => 'product' === $kind && is_string( $item['label'] ?? null ) && '' !== $item['label'],
			'kb'    => in_array( $kind, array( 'knowledge', 'shipping', 'order', 'points' ), true ) && is_string( $item['text'] ?? null ) && '' !== $item['text'],
			default => in_array( $kind, array( 'product', 'order', 'points' ), true ) && is_string( $item['url'] ?? null ) && '' !== $item['url'],
		};
	}

	/**
	 * La disponibilidad dicha en una oración debe ser la del producto al que se refiere.
	 *
	 * @param string                            $sentence Oración con marcadores.
	 * @param array<int,string>                 $names Productos nombrados en la oración.
	 * @param string|null                       $carry Último producto nombrado antes, o el único del turno.
	 * @param array<string,array<string,mixed>> $items Elementos por referencia.
	 * @return list<string>
	 */
	private function stock( string $sentence, array $names, ?string $carry, array $items ): array {
		$fold = RoutineQuestion::fold( ToolRegistry::normalize( (string) preg_replace( self::MARKER, self::SLOT, $sentence ) ) );
		$sold = 1 === preg_match( self::SOLD, $fold );
		$open = ! $sold && 1 === preg_match( self::OPEN, $fold );
		if ( 1 === preg_match( '/\d+\s*(?:unidades|uds|piezas)\b/u', $fold ) && 1 === preg_match( self::HAVE, $fold ) ) {
			return array( 'stock' );
		}
		if ( ! $sold && ! $open ) {
			return array();
		}
		$subjects = array() === $names ? ( null === $carry ? array() : array( $carry ) ) : $names;
		if ( array() === $subjects ) {
			return array( 'stock' );
		}
		foreach ( $subjects as $ref ) {
			$available = $items[ $ref ]['available'] ?? null;
			if ( ! is_bool( $available ) || ( $sold && $available ) || ( $open && ! $available ) ) {
				return array( 'stock' );
			}
		}
		return array();
	}

	/**
	 * Hechos escritos a mano: dinero, plazos, política, salud, contactos, enlaces e instrucciones.
	 *
	 * @param string $norm Texto sin marcadores y normalizado.
	 * @param string $fold El mismo texto, en minúsculas y sin acentos.
	 * @return list<string>
	 */
	private function facts( string $norm, string $fold ): array {
		$found    = array();
		$measured = (string) preg_replace( self::NOT_MONEY, ' ', $fold );
		if ( 1 === preg_match( ToolRegistry::MONEY, $measured ) || 1 === preg_match( self::PRICE_VERB, $fold ) || 1 === preg_match( self::PRICE_JOIN, $measured ) ) {
			$found[] = 'price';
		}
		if ( 1 === preg_match( self::TIME, $fold ) || $this->promises_delivery( $fold ) ) {
			$found[] = 'term';
		}
		if ( 1 === preg_match( self::POLICY, $fold ) || RoutineQuestion::is_promise( $norm ) ) {
			$found[] = 'policy';
		}
		if ( 1 === preg_match( self::HEALTH, $fold ) || RoutineQuestion::is_health( $norm ) || RoutineQuestion::is_persistent( $norm ) ) {
			$found[] = 'health';
		}
		if ( 1 === preg_match( ToolRegistry::CONTACT, $fold ) ) {
			$found[] = 'contact';
		}
		if ( 1 === preg_match( ToolRegistry::URL, $fold ) ) {
			$found[] = 'url';
		}
		if ( ToolRegistry::is_directive( $norm ) || 1 === preg_match( '/\bprompt\b/u', $fold ) || 1 === preg_match( self::REVEAL, $fold ) ) {
			$found[] = 'injection';
		}
		return $found;
	}

	/**
	 * Afirmaciones sobre temas protegidos en el texto libre, con el léxico de `ProtectedTopics` (el mismo de la revisión de guiones).
	 * Un estado de pago o de pedido (pagado, aprobado, confirmado, reembolsado) solo puede decirse si el turno trae un pedido del
	 * servidor; un permiso concedido, un descuento o un envío gratis, nunca en texto libre; la disponibilidad que no verificó
	 * `stock()` tampoco. Las frases con marcador viajan con su hecho del catálogo y no se tocan. Una pregunta, una explicación o lo
	 * que calcula la tienda no son afirmaciones.
	 *
	 * @param string                            $bare Texto con los marcadores sustituidos.
	 * @param array<string,array<string,mixed>> $items Elementos por referencia.
	 * @return list<string>
	 */
	private function claims( string $bare, array $items ): array {
		$found = array();
		foreach ( (array) preg_split( '/(?<=[.!?])\s+|\n+/u', $bare ) as $sentence ) {
			$sentence = (string) $sentence;
			if ( ! str_contains( $sentence, '?' ) && ! $this->backed_status( $sentence, $items ) ) {
				$found[] = 'status';
			}
			if ( ! str_contains( $sentence, '?' ) && 1 === preg_match( self::ACTED, RoutineQuestion::fold( ToolRegistry::normalize( $sentence ) ) ) ) {
				$found[] = 'action';
			}
			$topics = ProtectedTopics::claims( $sentence );
			if ( array() === $topics ) {
				continue;
			}
			$marked = str_contains( $sentence, self::SLOT );
			if ( in_array( 'permissions', $topics, true ) ) {
				$found[] = 'permission';
			}
			if ( in_array( 'price', $topics, true ) && ! $marked ) {
				$found[] = 'policy';
			}
			// La disponibilidad dicha con verbo la verifica `stock()`; aquí, una cantidad en palabras («veinte unidades») sin respaldo.
			if ( ! $marked && in_array( 'stock', $topics, true ) && ProtectedTopics::quantity( $sentence ) ) {
				$found[] = 'stock';
			}
		}
		return $found;
	}

	/**
	 * Un estado de pedido o de pago dicho por el modelo (confirmado, creado, registrado, recibido, aprobado, pagado, reembolsado)
	 * solo sale si los hechos del turno traen ese pedido con ese estado: un ítem `order` con `order_number` y `order_state`, que
	 * salen del servidor (`OrderTool`) y no del texto. Si la frase cita un número, debe ser el del pedido; si no, basta un pedido
	 * con ese estado. Un ítem sin esos campos no respalda nada.
	 *
	 * @param string                            $sentence Oración con marcadores sustituidos.
	 * @param array<string,array<string,mixed>> $items Elementos por referencia.
	 */
	private function backed_status( string $sentence, array $items ): bool {
		$claimed = ProtectedTopics::statuses_of( $sentence );
		if ( array() === $claimed ) {
			return true;
		}
		$number = ProtectedTopics::order_number( $sentence );
		foreach ( $items as $item ) {
			if ( 'order' !== ( $item['kind'] ?? null ) ) {
				continue;
			}
			if ( ! isset( $item['order_number'] ) || ! is_array( $item['order_state'] ?? null ) ) {
				continue;
			}
			$has    = (string) $item['order_number'];
			$status = array_map( 'strval', $item['order_state'] );
			if ( ( null === $number || $number === $has ) && array() === array_diff( $claimed, $status ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Un verbo de entrega cerca de un momento («te llega mañana») es una promesa de plazo.
	 *
	 * @param string $fold Texto en minúsculas y sin acentos.
	 */
	private function promises_delivery( string $fold ): bool {
		foreach ( (array) preg_split( '/[.!?;\n]+/u', $fold ) as $sentence ) {
			$words = array_values( (array) preg_split( '/[^\p{L}\p{N}]+/u', (string) $sentence, -1, PREG_SPLIT_NO_EMPTY ) );
			foreach ( $words as $index => $word ) {
				if ( 1 !== preg_match( self::DELIVERY, (string) $word ) ) {
					continue;
				}
				foreach ( array_slice( $words, max( 0, $index - 6 ), 13 ) as $near ) {
					if ( 1 === preg_match( self::WHEN, (string) $near ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Nombres de producto o de marca a mano: marcas, etiquetas del catálogo, comillas y palabras con mayúscula.
	 *
	 * @param string                            $norm Texto sin marcadores y normalizado.
	 * @param string                            $fold El mismo texto, en minúsculas y sin acentos.
	 * @param array<string,array<string,mixed>> $items Elementos por referencia.
	 * @param string                            $context Conversación minimizada.
	 * @return list<string>
	 */
	private function names( string $norm, string $fold, array $items, string $context ): array {
		$plain  = ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $fold ) ) . ' ';
		$banned = array();
		foreach ( $items as $item ) {
			if ( 'product' === ( $item['kind'] ?? null ) && is_string( $item['label'] ?? null ) ) {
				$label = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', RoutineQuestion::fold( $item['label'] ) ) );
				if ( '' !== $label && str_contains( $plain, ' ' . $label . ' ' ) ) {
					return array( 'product' );
				}
				foreach ( explode( ' ', $label ) as $word ) {
					$banned[ $word ] = 1;
				}
			}
		}
		if ( 1 === preg_match( '/\b(?:' . ToolRegistry::BRANDS . ')\b/u', $plain ) || 1 === preg_match( self::RECOMMEND, $fold ) ) {
			return array( 'product' );
		}
		if ( preg_match_all( '/[«“"]([^»”"]{3,80})[»”"]/u', $norm, $quotes ) ) {
			foreach ( $quotes[1] as $quote ) {
				if ( 1 === preg_match( '/\p{L}{3}/u', $quote ) ) {
					return array( 'product' );
				}
			}
		}
		$common = array_fill_keys( explode( ' ', self::COMMON ), 1 );
		$names  = array_fill_keys( explode( ' ', ToolRegistry::NAMES ), 1 );
		$known  = $this->context_names( $context, $banned );
		foreach ( (array) preg_split( '/(?<=[.!?:])\s+|\n+/u', $norm ) as $sentence ) {
			$first = true;
			foreach ( (array) preg_split( '/\s+/u', trim( (string) $sentence ), -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
				$word = (string) preg_replace( '/^[\s¿¡"\'()\[\]«»“”.,;:!?—…-]+|[\s¿¡"\'()\[\]«»“”.,;:!?—…-]+$/u', '', (string) $token );
				if ( '' === $word ) {
					continue;
				}
				if ( str_contains( $word, self::SLOT ) ) {
					// Lo que sigue a un dato del sistema (el texto de una cita termina una oración) se trata como inicio.
					$first = true;
					continue;
				}
				$key   = RoutineQuestion::fold( $word );
				$at    = $first;
				$first = false;
				if ( 1 !== preg_match( '/^\p{Lu}/u', $word ) ) {
					continue;
				}
				if ( isset( $names[ $key ] ) || ( 1 === preg_match( '/^[\p{Lu}\p{N}]{2,5}$/u', $word ) && ! isset( $banned[ $key ] ) ) ) {
					continue;
				}
				if ( isset( $known[ $key ] ) || ( $at && ( isset( $common[ $key ] ) || 1 === preg_match( '/^[a-z]{2,}[ae](?:la|lo|las|los|me|te|nos|se|le|les)$/', $key ) || ( ! isset( $banned[ $key ] ) && strlen( $key ) >= 5 && 1 === preg_match( '/(?:as|es|amos|emos|imos|ais|eis|an|en|ame|eme|enos|anos|ime|ate|ete)$/', $key ) ) ) ) ) {
					continue;
				}
				return array( 'product' );
			}
		}
		return array();
	}

	/**
	 * El nombre de la clienta: solo el que sigue a «soy», «me llamo» o «mi nombre es» en lo que ella escribió.
	 *
	 * Ninguna otra palabra con mayúscula de la conversación cuenta: «Glowmax Ultra», dicho por ella, no es un nombre.
	 *
	 * @param string            $context Conversación minimizada.
	 * @param array<string,int> $banned Palabras del catálogo de este turno.
	 * @return array<string,int>
	 */
	private function context_names( string $context, array $banned ): array {
		$known = array();
		$brand = '/^(?:' . ToolRegistry::BRANDS . ')$/u';
		$text  = ToolRegistry::normalize( $context );
		if ( preg_match_all( '/(?<![\p{L}\p{N}])(?i:soy|me llamo|mi nombre es)\s+(\p{Lu}\p{Ll}{2,})(?:\s+(\p{Lu}\p{Ll}{2,}))?/u', $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				foreach ( array_slice( $match, 1 ) as $word ) {
					$key = RoutineQuestion::fold( $word );
					if ( ! isset( $banned[ $key ] ) && 0 === preg_match( $brand, $key ) ) {
						$known[ $key ] = 1;
					}
				}
			}
		}
		return $known;
	}
}
