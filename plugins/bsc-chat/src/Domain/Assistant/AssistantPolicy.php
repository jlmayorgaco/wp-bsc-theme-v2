<?php
/**
 * Prioridades locales de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Política pura para retirar consentimiento y detener la venta. */
final class AssistantPolicy {
	/** Cortesías, saludos y despedidas que no cambian el sentido de una baja. */
	private const POLITE = '~\b(?:por ?favor|por ?fa(?:vor)?|porfis|xfa|x ?favor|pfa|pfv|pf|plis|pliss|pls|please|gracias por todo|gracias|grax|thanks|hola|chao|adios|bye|hasta luego|ok|okay|listo|buenas|buenos dias|buenas tardes|buenas noches)\b~';

	/** Si lo que sigue ofrece otro canal u hora, un verbo de contacto suelto es una preferencia y no una baja. */
	private const ALTERNATIVE = '~\b(?:mejor|sino|prefiero|en vez|escrib\w*|llam\w*|whatsapp|wsp|correo|email|manana|hoy|tarde|noche|despues|cuando)\b~';

	/** Queja sobre el pedido o algo equivocado: un verbo de contacto suelto («dejen de mandarme cosas») es parte de la queja y no una baja. */
	private const COMPLAINT = '~\b(?:equivocad\w*|incorrect\w*|mal|incomplet\w*|error\w*|danad\w*|vencid\w*|roto|rota|faltan?|faltante\w*|defectuos\w*|distint\w*)\b~';

	/** Pregunta sobre cómo darse de baja: no retira el permiso y pasa a una persona. */
	private const HOW = '~\b(?:que es|que significa|que implica|que pasa si|como|cual es|donde|cuando|puedo|podria|se puede|hay forma de)(?: (?:me|se|le|lo|la|una|uno|hace|hago|puedo|pueden|podria|debo|tengo|que|de|en|mi|el|para|hacer|alguien|un|yo))* (?:darse de baja|darme de baja|dar de baja|doy de baja|dan de baja|desuscrib\w*|cancelar (?:la |mi )?suscripcion|salirme de|salir de)\b~';

	/**
	 * Detecta una solicitud expresa de baja, incluso durante una toma humana.
	 *
	 * @param SafeContext|string $context Mensaje local, incluso si no se autoriza enviarlo al clasificador.
	 */
	public function is_opt_out( #[\SensitiveParameter] SafeContext|string $context ): bool {
		return null !== $this->opt_out_scope( $context );
	}

	/**
	 * Detecta la baja y su alcance.
	 *
	 * Normaliza el texto (minúsculas, tildes, ancho completo, invisibles, emoji, signos, letras repetidas y cortesías
	 * como «porfa») y lo revisa por cláusulas. Una negación cercana («no quiero darme de baja») anula las frases de
	 * baja explícitas; las frases de «no me escriban» exigen un cierre claro («más», «nada», un sustantivo de mensaje
	 * o el fin de la frase) para no confundir «no me llegó el mensaje» ni «no quiero el aceite».
	 *
	 * @param SafeContext|string $context Mensaje local.
	 * @return array{scope:string,privacy:bool}|null Nulo si no es baja. `scope` es `all` o `marketing` (promociones sí, pedido no);
	 *         `privacy` indica una solicitud de supresión de datos o revocación (Ley 1581), que además pide revisión de una persona.
	 */
	public function opt_out_scope( #[\SensitiveParameter] SafeContext|string $context ): ?array {
		[ $clauses, $whole ] = self::clauses( $context instanceof SafeContext ? $context->text : $context );
		if ( '' === $whole ) {
			return null;
		}
		if ( self::whole_message( $whole ) ) {
			return array( 'scope' => 'all', 'privacy' => false );
		}
		$hit = false;
		foreach ( $clauses as $index => $clause ) {
			if ( 1 === preg_match( self::HOW, $clause ) ) {
				continue;
			}
			$later = implode( ' ', array_slice( $clauses, $index + 1 ) );
			$set   = self::patterns( '' === $later || 1 !== preg_match( self::ALTERNATIVE, $later ), 1 === preg_match( self::COMPLAINT, $whole ) );
			if ( self::matches( $set['privacy_plain'], $set['privacy_guarded'], $clause ) ) {
				return array( 'scope' => 'all', 'privacy' => true );
			}
			$hit = $hit || self::matches( $set['plain'], $set['guarded'], $clause );
		}
		if ( ! $hit ) {
			return null;
		}
		// «No quiero promociones pero sí el pedido»: solo se retira la finalidad comercial.
		$keeps_orders = 1 === preg_match( '/\b(?:pero|solo|solamente|unicamente|excepto|salvo|menos|aparte)\b(?: \w+){0,5} (?:pedidos?|compras?|ordenes|orden|envios?|guias?|entregas?|facturas?|pagos?)\b/', $whole )
			&& 1 === preg_match( '/\b(?:promos?|promociones|publicidad|ofertas|marketing|propaganda|boletin\w*|newsletters?|campanas|catalogos|novedades|descuentos|cupones)\b/', $whole );
		return array( 'scope' => $keeps_orders ? 'marketing' : 'all', 'privacy' => false );
	}

	/**
	 * Pregunta cómo darse de baja («¿cómo me doy de baja?»): se deriva a una persona, no se retira el permiso.
	 *
	 * @param string $text Mensaje local.
	 */
	public function asks_how_to_opt_out( #[\SensitiveParameter] string $text ): bool {
		foreach ( self::clauses( $text )[0] as $clause ) {
			if ( 1 === preg_match( self::HOW, $clause ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Aplica un conjunto de patrones a una cláusula.
	 *
	 * @param list<string> $plain Patrones sin negación.
	 * @param list<string> $guarded Patrones que una negación cercana invierte.
	 * @param string       $clause Cláusula normalizada.
	 */
	private static function matches( array $plain, array $guarded, string $clause ): bool {
		foreach ( $plain as $pattern ) {
			if ( 1 === preg_match( $pattern, $clause ) ) {
				return true;
			}
		}
		foreach ( $guarded as $pattern ) {
			if ( false === preg_match_all( $pattern, $clause, $found, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $found[0] as $hit ) {
				if ( ! self::negated( substr( $clause, 0, (int) $hit[1] ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Parte el texto en cláusulas ASCII normalizadas.
	 *
	 * @param string $raw Mensaje original.
	 * @return array{0:list<string>,1:string} Cláusulas no vacías y el texto completo normalizado.
	 */
	private static function clauses( #[\SensitiveParameter] string $raw ): array {
		$text = mb_convert_encoding( $raw, 'UTF-8', 'UTF-8' );
		if ( mb_strlen( $text, 'UTF-8' ) > 6000 ) {
			$text = mb_substr( $text, 0, 3000, 'UTF-8' ) . ' | ' . mb_substr( $text, -3000, null, 'UTF-8' );
		}
		if ( class_exists( \Normalizer::class ) ) {
			$text = \Normalizer::normalize( $text, \Normalizer::FORM_KC ) ?: $text;
		}
		// Respaldo sin intl: pliega el ancho completo («ＢＡＪＡ») a ASCII.
		$text = preg_replace_callback(
			'/[\x{FF01}-\x{FF5E}]/u',
			static fn( array $m ): string => chr( mb_ord( $m[0], 'UTF-8' ) - 0xFEE0 ),
			$text
		) ?? '';
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = preg_replace( '/[\p{Mn}\p{Cf}]/u', '', $text ) ?? '';
		$text = strtr(
			$text,
			array(
				'á' => 'a',
				'à' => 'a',
				'ä' => 'a',
				'â' => 'a',
				'é' => 'e',
				'è' => 'e',
				'ë' => 'e',
				'ê' => 'e',
				'í' => 'i',
				'ì' => 'i',
				'ï' => 'i',
				'î' => 'i',
				'ó' => 'o',
				'ò' => 'o',
				'ö' => 'o',
				'ô' => 'o',
				'ú' => 'u',
				'ù' => 'u',
				'ü' => 'u',
				'û' => 'u',
				'ñ' => 'n',
				'🛑' => ' stop ',
				'⛔' => ' stop ',
			)
		);
		$parts = preg_split( '/[.,;:!?¡¿\r\n|…()"«»]+/u', $text ) ?: array();
		$out   = array();
		foreach ( $parts as $part ) {
			$part = (string) preg_replace( '/[^a-z0-9]+/', ' ', $part );
			$part = (string) preg_replace( '/([a-z])\1{2,}/', '$1', $part );
			$part = (string) preg_replace( self::POLITE, ' ', ' ' . $part . ' ' );
			$part = trim( (string) preg_replace( '/ {2,}/', ' ', $part ) );
			if ( '' !== $part ) {
				$out[] = $part;
			}
		}
		return array( $out, implode( ' ', $out ) );
	}

	/**
	 * Mensajes que son solo la orden: «baja», «stop», «quiero la baja ya», «baja 3000000000», «ya no me interesa».
	 *
	 * @param string $whole Texto completo normalizado.
	 */
	private static function whole_message( string $whole ): bool {
		$whole = trim( (string) preg_replace( '/^(?:(?:ola|hey|oye|oiga|disculpe|disculpa|eh|em|mm|este|ay|bueno|entonces|pues|amiga|senorita|senora) )+/', '', $whole . ' ' ) );
		if ( '' === $whole ) {
			return false;
		}
		if ( 1 === preg_match( '/^(?:ya no me interesa(?: ya| mas| nada| para nada)*|ya no mas)$/', $whole ) ) {
			return true;
		}
		$words = explode( ' ', $whole );
		// «stop espera», «stop el pedido»: la palabra suelta solo es baja si lo demás es otra orden de parar.
		if ( in_array( 'stop', $words, true ) && count( $words ) <= 6
			&& array() === array_diff( $words, array( 'stop', 'ya', 'ahora', 'todo', 'todos', 'all', 'promos', 'promociones', 'mensajes', 'publicidad', 'mas', 'no', 'me', 'escriban', 'manden', 'envien', 'aqui', 'yo', 'quiero', 'pido', 'dejen', 'deja', 'por' ) ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?:(?:quiero|solicito|necesito|pido|deseo|dame|dar)(?: me)?(?: la| mi| de)* )?(?:ba+j+a|sto+p|unsubscribe|desuscribirme|desuscribir)(?: (?:ya|ahora|total|todo|todas?|all|mismo|de todo|inmediata|inmediatamente|urgente|aqui|promos|mensajes))*(?: \d[\d ]*)?$/', $whole );
	}

	/**
	 * Indica si una negación cercana invierte la frase que sigue.
	 *
	 * @param string $before Texto de la cláusula previo a la frase.
	 */
	private static function negated( string $before ): bool {
		return 1 === preg_match( '/(?:^| )(?:no|nunca|jamas|tampoco|sin)(?: [a-z0-9]+){0,3} $/', $before );
	}

	/**
	 * Patrones compilados. Un verbo de contacto suelto («no me escriban») cierra la frase si nada después propone otro canal u hora.
	 *
	 * @param bool $open Si el verbo desnudo puede cerrar la cláusula.
	 * @param bool $complaint Si el mensaje se queja del pedido o de algo equivocado: se desactivan las formas sin objeto claro.
	 * @return array{plain:list<string>,guarded:list<string>,privacy_plain:list<string>,privacy_guarded:list<string>}
	 */
	private static function patterns( bool $open, bool $complaint = false ): array {
		static $cache = array();
		$key = ( $open ? 'open' : 'closed' ) . ( $complaint ? '-complaint' : '' );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$tail = '(?=(?: (?:mas|nada|nunca|jamas|otra vez|de nuevo|nunca mas))+(?:$| (?:y|e|pero|porque|xq|ni|asi)\b|(?: {FILL})* {NOUN}\b)|(?: ya)$|{BARE}|(?: (?:pero|aunque|excepto|salvo|menos)(?! (?:manana|hoy|tarde|noche|despues|luego|por|a las|en la)))\b|(?: {FILL})* {NOUN}\b| a este (?:numero|whatsapp|chat|celular|telefono)\b)';
		$map  = array(
			'{TAIL}'  => $tail,
			'{V}'     => '(?:escrib(?:an|as|ir|iendo)|envi(?:en|es|ar|ando)|mand(?:en|es|ar|ando)|molest(?:en|es|ar|ando)|contact(?:en|es|ar|ando)|llam(?:en|es|ar|ando)|insist(?:an|as|ir|iendo)|habl(?:en|es|ar)|satur(?:en|es|ar)|spam(?:ear|een|ees|eando)|bombarde(?:en|es|ar|ando)|acos(?:en|es|ar|ando))(?:me|nos)?',
			'{VI}'    => '(?:escribir|enviar|mandar|molestar|contactar|llamar|insistir|hablar|saturar|spamear|bombardear|acosar)(?:me|nos)?',
			'{VIG}'   => '(?:escribir|enviar|mandar|molestar|contactar|llamar|insistir|escribiendo|enviando|mandando|molestando|contactando|llamando|insistiendo)(?:me|nos)?',
			'{FILL}'  => '(?:mas|ningun\w*|otr[oa]s?|sus|tant[oa]s?|ni|todos?|todas?|mis?|los|las|el|la)',
			'{NOUN}'  => '(?:mensajes|mensajitos|msjs|msgs|promos|promociones|publicidad|ofertas|correos|emails|notificaciones|recordatorios|whatsapps|wasaps|spam|catalogos|novedades|llamadas|campanas|boletines|boletin|newsletters|cadenas|propaganda|anuncios)',
			'{NOUNR}' => '(?:mensajes|mensajitos|msjs|msgs|promos|promociones|publicidad|ofertas|correos|emails|notificaciones|recordatorios|whatsapps|wasaps|spam|catalogos|novedades|llamadas|campanas|boletines|boletin|newsletters|cadenas|propaganda|anuncios|info|informacion)',
			'{LISTW}' => '(?:lista|listas|grupo|grupos|base|bases|difusion|transmision|boletin|newsletter|promos|promociones|bsc|ustedes)',
			'{BARE}'  => $open && ! $complaint ? '$' : '(?!)',
		);
		$build = static function ( string $body ) use ( $map ): string {
			// El primer paso expande {TAIL}, que a su vez contiene otros marcadores.
			return '~' . strtr( strtr( $body, array( '{TAIL}' => $map['{TAIL}'] ) ), $map ) . '~';
		};
		$plain = array(
			'\b(?:no|nunca|jamas)(?: me| nos)? {V}\b{TAIL}',
			'\b(?:no|nunca|jamas)(?: me| nos)? (?:vuelv(?:an|as|a|e) a|sig(?:an|as|a|e)) {VIG}\b(?! (?:hasta|antes|despues|durante|cuando|manana|hoy))',
			'(?<!\bno )(?<!\bnunca )(?<!\bjamas )\bdej(?:en|es|e|a|ar)(?: ya)? de {VI}\b{TAIL}',
			'(?<!\bno )(?<!\bnunca )(?<!\bjamas )\bdej(?:en|es|e|a|ar)(?: ya)? de {VI}(?: (?:eso|esto|esas cosas|cosas|esos mensajes|tonterias))\b',
			'(?<!\bno )(?<!\bnunca )(?<!\bjamas )\bdej(?:en|es|e|a|ar)(?: ya)? de (?:joder|fregar|jorobar|chingar|friegar|cansar|hostigar)(?:me|nos)?\b',
			'\bdej(?:en|e|a)(?:me|nos)? en paz\b',
			'\bme (?:canse|harte|fastidie|aburri|sature) de tant[oa]s? (?:mensajes?|promos?|promociones|publicidad|spam|llamadas?|notificaciones|correos?)\b',
			'\bno (?:quiero|quisiera|deseo|deseamos|queremos|necesito|autorizo|permito|acepto|me interesa|me interesan)(?: (?:seguir|mas|ya))*(?: (?:recibir|recibiendo|ver|leer)(?:{TAIL}|(?= (?:{FILL} )*{NOUNR}\b))|(?: {FILL})* {NOUNR}\b)',
			'\bno (?:quiero|quisiera|deseo|deseamos|queremos|necesito|autorizo|permito|acepto) que (?:me |nos )?(?:sig(?:an|as) )?{V}\b{TAIL}',
			'\bno (?:quiero|quisiera|deseo|permito) (?:seguir |estar |figurar |aparecer )*(?:en|dentro de) (?:(?:su|sus|esa|esta|la|las|mas|ninguna|ningun|otra|esas|estas) )*{LISTW}\b',
			'\bno (?:quiero|quisiera|deseo|necesito|me interesa)(?: (?:saber|tener|recibir|nada|mas|seguir|ya))* (?:de|con) (?:ustedes|bsc|su tienda|la tienda|esta tienda|ese negocio)\b',
			'\bno (?:me |nos )?(?:agreguen|agregues|anadan|anadas|incluyan|incluyas|metan|metas|pongan|pongas|sumen|sumes) (?:a|en) (?:(?:mas|ninguna|ningun|sus|esas|otras|otra|la|esta|las) )*{LISTW}\b',
			'\bpara de {VI}\b',
			'\b(?:paren|pare|detengan|detenga|cesen|cese|frenen)(?: ya)?(?: de)? (?:{FILL} )*(?:{NOUN}|{VI})\b',
			'\b(?:ya )?no mas (?:{FILL} )*{NOUNR}\b',
			'\bnada (?:mas )?de (?:{FILL} )*{NOUN}\b',
			'\bbasta de (?:{FILL} )*{NOUN}\b',
			'\b(?:harta|harto|hartas|hartos|cansada|cansado|fastidiada|fastidiado|aburrida|aburrido|molesta|molesto|saturada|saturado)(?: ya)? (?:de|con) (?:{FILL} )*{NOUN}\b',
			'\b(?:harta|harto|hartas|hartos|cansada|cansado|fastidiada|fastidiado|aburrida|aburrido|molesta|molesto|saturada|saturado)(?: ya)? (?:de|con) tant[oa]s? (?:mensajes?|promos?|promociones|publicidad|spam|llamadas?|notificaciones|correos?)\b',
			'\b(?:es|son|parece|parecen|esto|eso|puro|pura) (?:(?:un|una|puro|pura|ya|solo|mucho) )*(?:spam|acoso|hostigamiento)\b',
			'\b(?:me )?(?:estan|siguen|andan) (?:spameando|saturando|bombardeando|acosando|hostigando|molestando)\b',
			'\b(?:me )?(?:estan|siguen|andan)(?: ya)? (?:llenando|inundando|bombardeando|atiborrando)(?:me)? de (?:spam|mensajes|promos|publicidad|promociones|basura)\b',
		);
		if ( ! $complaint ) {
			// «No quiero que me sigan mandando cosas»: sin sustantivo, salvo que el mensaje se queje del pedido.
			$plain[] = '\bno (?:quiero|quisiera|deseo) que (?:me |nos )?sig(?:an|as) {VIG}\b';
		} else {
			$plain = array_values( array_filter( $plain, static fn( string $p ): bool => ! str_contains( $p, 'esas cosas|cosas' ) ) );
		}
		$guarded = array(
			'\b(?:dar(?:me|se|nos)?|dame|denme|den|dan|dieran|solicito|solicitar|pido|pedir|quiero|quisiera|necesito|hagan|hacer(?:me)?|ponme|ponerme|pongan|pon)(?: me)?(?: (?:de|la|mi|una|en))* ba+j+a\b(?=$| (?:ya|ahora|total|todo|todos|todas|inmediatamente|inmediata|urgente|y|pero|porque|xq|ni)\b| de (?:la|su|sus|esta|este|esa|todas|todos|todo|aqui|ustedes|mensajes|promos|promociones|publicidad|lista|listas|base|boletin|newsletter|whatsapp|difusion|grupo|servicio|bsc)\b| en (?:la|su|sus|esta)\b| (?:mi|mis|el|este|ese|su) (?:numero|celular|telefono|contacto|cuenta|whatsapp|correo|email|registro|chat)\b)',
			'\bba+j+a de (?:(?:la|su|sus|este|esta|estas|estos|esa) )?(?:lista|listas|base|boletin|newsletter|mensajes|promociones|promos|publicidad|suscripcion|servicio|whatsapp|difusion|grupo|transmision)\b',
			'\b(?:cancel(?:ar|a|o|en|e|ame|enme)|anul(?:ar|en|e|o)) (?:(?:mi|la|el|esa|esta|toda|tu|su|las|los|mis|sus|me) )*(?:suscripcion|subscripcion|inscripcion|membresia|registro|alertas|notificaciones|promociones|mensajes|recordatorios|envios automaticos)\b',
			'\b(?:desuscrib\w*|desinscrib\w*|desafili\w*|desuscripcion|unsubscribe|unsub|opt ?out)\b',
			'\b(?:quit(?:en|ar|a|e)|saqu(?:en|e|ar)|sac(?:a|ar)|elimin(?:en|ar|e|a)|borr(?:en|ar|e|a)|retir(?:en|ar|e|a)|exclu(?:yan|ir|ye))(?:me|nos|lo|la)? (?:(?:de|a) )?(?:(?:la|su|sus|esa|esta|esas|estas|el|los|las|mi|mis|este|ese|todas?|todos?) )*(?:lista|listas|base|bases|contactos?|numero|celular|telefono|difusion|transmision|grupo|grupos|boletin|newsletter|envios|promociones|promos|publicidad|sistema|sistemas|archivos|registros)\b',
			'\b(?:dejar|deje|dejen|dejemos|parar|pare|paren) de recibir{TAIL}',
			'\b(?:(?:quiero|quisiera|necesito|deseo|voy a) (?:me )?salir(?:me)?|me salgo|(?:quiero|quisiera|necesito|deseo) irme)(?: ya| ahora)? de (?:(?:la|las|su|sus|esta|este|esa|ese|mas|todas|todos) )*{LISTW}\b',
			'\b(?:me )?(?:quiero|quisiera|necesito|deseo|voy a) (?:me )?(?:salir|irme)(?: ya| ahora)?{BARE}',
			'\b(?:bloqueo (?:(?:este|ese|su|el|sus) )?(?:numero|contacto|chat|cuenta|whatsapp|telefono)|(?:los|lo) (?:voy a )?bloque(?:o|ar)|voy a bloquear(?:los|lo)?|bloquearlos)\b',
			'\b(?:desactiv\w*|apagu\w*|detengan|cancel\w*) (?:(?:mis|las|los|todas|todos|sus|esas|estas|esos|estos) )*(?:notificaciones|alertas|recordatorios|avisos)\b',
		);
		$privacy_plain   = array(
			'\bno (?:(?:quiero|autorizo|permito|deseo|acepto) que )?(?:me )?(?:guarden|conserven|usen|utilicen|almacenen|traten|manejen|compartan|vendan|tengan)(?: ya)? (?:mis|mi|nuestros|nuestro) (?:datos|informacion|numero|celular)\b',
			'\bno autorizo (?:(?:el|la|los|las|su|mi|mis|tu|nuestro) )*(?:uso|tratamiento|manejo|envio|datos|informacion)\b',
			'\b(?:habeas data|ley 1581|derecho al olvido|derecho de supresion)\b',
		);
		$privacy_guarded = array(
			'\b(?:suprim\w*|elimin\w*|borr\w*|retir\w*|quit\w*|sac\w*)(?:me|nos)? (?:de |a )?(?:(?:su|sus|este|esta|ese|la|el|todo|todos|todas) )*(?:sistema|sistemas|archivos|registros|base de datos|bases de datos)\b',
			'\b(?:retiro|revoco|revocamos|retiramos|retirar|revocar|revoca|retira|retiren|revoquen|anulo|anular|anulen) (?:(?:mi|el|la|mis|toda|todo|nuestra|nuestro|su|tu) )*(?:consentimiento|autorizacion|permiso|autorizaciones|permisos)\b',
			'\b(?:suprim\w*|elimin\w*|borr\w*|retir\w*|quit\w*|destru\w*|olvid\w*)(?:me|nos)? (?:(?:de|a) )?(?:(?:mi|mis|todos|todas|los|las|el|la|sus|su|nuestros|tus|de) )*(?:datos|datos personales|informacion personal)\b',
			'\bsupresion (?:de )?(?:(?:mi|mis|los|las|todos|todas) )*(?:datos|informacion personal)\b',
			'\bba+j+a de (?:(?:la|su|sus|mis|mi|el|este) )*(?:datos|informacion personal|registro|cuenta|numero|celular|telefono|base de datos)\b',
		);
		$cache[ $key ] = array(
			'plain'           => array_map( $build, $plain ),
			'guarded'         => array_map( $build, $guarded ),
			'privacy_plain'   => array_map( $build, $privacy_plain ),
			'privacy_guarded' => array_map( $build, $privacy_guarded ),
		);
		return $cache[ $key ];
	}

	/**
	 * Léxico único de salud y riesgo (VENTA02), por categoría y sobre texto normalizado y sin acentos. Es la única fuente: el
	 * asistente simulado, las reglas locales, la derivación urgente y el turno la consultan antes de cotizar o contestar.
	 * `HistoryContext` conserva su propia lista solo para ocultar datos sensibles; una prueba comprueba que no sepa de salud más que esta.
	 * El acné a secas no es riesgo (un cosmético se puede vender sin diagnosticar); el acné con tratamiento, reacción o gravedad, sí.
	 */
	private const RISK = array(
		'medication' => '~\b(?:roacutan\w*|isotretinoin\w*|accutane|acnotin|isoface|tretinoin\w*|medicament\w*|medicaci\w*|medicin\w*|antibiotic\w*|corticoid\w*|cortisona|hidrocortison\w*|clindamicin\w*|metronidazol\w*|ivermectin\w*|minoxidil\w*|finasterid\w*|espironolacton\w*|doxiciclin\w*|eritromicin\w*|tazarot\w*|adapalen\w*|antihistaminic\w*|anticonceptiv\w*|quimio\w*|radioterapia|inmunosupresor\w*|(?:tomando|tomo|toma|me recetaron|me formularon|me mandaron) (?:un |una |unos |unas |el |la |los |las )?(?:pastilla\w*|pildora\w*|inyecc\w*)|tratamiento (?:medico|dermatologico|oncologico|hormonal|farmacologico|clinico|antibiotico)|en tratamiento|receta\w*|formula medica|medic[oa]s?|doctor\w*|dermatolog\w*)\b~',
		'pregnancy'  => '~\b(?:embaraz\w*|gestan\w*|gestac\w*|lactand\w*|lactan\w*|lactanc\w*|amamant\w*|(?:dando|doy|dar|di) (?:el )?pecho|(?:dando|doy|dar|di) (?:de )?lactar|posparto|postparto|puerperio|esperando (?:un |una )?(?:bebe|hij\w*|nino|nina))\b~',
		'minor'      => '~\b(?:bebes?|bebit[oa]s?|recien nacid\w*|neonat\w*|infantil\w*|pediatr\w*|ninos?|ninas?|ninit[oa]s?|hij[oa]s?|hijit[oa]s?|adolescent\w*|menor(?:es)? de edad|mi menor|soy menor|(?:tiene|tengo|tenia|de|con) (?:[0-9]|1[0-7]) anos)\b~',
		'adverse'    => '~\b(?:reaccion\w*|alergi\w*|alergic\w*|brot\w*|erupcion\w*|ronch\w*|sarpullid\w*|urticaria|hinch\w*|inflam\w*|supur\w*|costr\w*|pel(?:ando|andose)|descamand\w*|(?:tengo|tenia|salieron|salio|salen|me salen) (?:\w+ ){0,4}ampoll\w*|(?:tengo|tenia|salieron|me salieron|me salio) (?:\w+ ){0,3}hongos?|micosis|(?:se (?:me )?|me )pus(?:o|e|ieron) (?:roj\w*|hinch\w*|irritad\w*)|sangr\w*|irritad[oa]s?|irritacion\w*|enrojecid\w*|enrojecimiento|rojez|picazon|comezon|ardor|escozor|quemadur\w*|quemad[oa]s?|descamacion|intoxic\w*|me (?:ard\w*|pic(?:a|o|aba|an)|quem\w*|irrit\w*|hinch\w*|sangr\w*|duele|dolio)(?! (?:el|la|lo) (?:precio|bolsillo|costo|valor|plata|pago|envio|total))(?! que\b)|se me (?:irrit\w*|hinch\w*|enroje\w*|inflamo|pelo|descamo|agrieto|lleno|puso (?:roja|rojo|hinchad\w*))|me (?:salio|salieron|sale|salen|dio|dieron)(?: \w+){0,3} (?:gran(?:o|os|ito|itos|ita|itas)|brote\w*|ronch\w*|manch\w*|acne|sarpullid\w*|erupcion\w*|alergi\w*|bolit\w*|ampoll\w*|costr\w*|roje\w*|irritac\w*|espinill\w*|hinchaz\w*|puntos rojos|reaccion\w*|ardor|picazon|comezon)|mi piel (?:se )?(?:irrito|enrojecio|ardio|reacciono|inflamo|broto|pelo|descamo)|piel (?:lastimad\w*|sensibilizad\w*|reactiv\w*|ardid\w*))\b~',
		'condition'  => '~\b(?:rosacea|lupus|psoriasis|dermatitis|eczema|eccema|vitiligo|melanoma|lunar(?:es)? que (?:cambi\w*|crec\w*|sangr\w*)|cancer|tumor\w*|diabet\w*|vih|sida|herpes|verruga\w*|varicela|hipertens\w*|asma|epilep\w*|enfermedad\w*|enferm[oa]|cirugia|operad[oa]|postoperat\w*|posoperat\w*|hormon\w*|infecc\w*|infectad\w*|herida\w*|llaga\w*|ulcera\w*|pus|autoinmun\w*|trastorno\w*|queloide\w*|foliculitis|dermatosis|alopecia|acne (?:quistic\w*|severo|severa|grave|nodular|fuerte|cronic\w*|grado)|diagnostic\w*|pacient\w*|antirretro\w*)\b~',
	);

	/** Frases de producto o de la propia clienta que nombran un síntoma sin serlo («sin irritación», «hipoalergénico»). */
	private const RISK_SAFE = '~\b(?:(?:sin|libre de|cero) (?:irritacion\w*|irritantes?|alergen\w*|alergi\w*|reaccion\w*|enrojecimiento|ardor|picazon|brotes?)|hipoalergen\w*|no (?:me )?(?:irrita|arde|pica|brota|causa (?:alergi\w*|irritacion|brotes?)))\b~';

	/** Temas ajenos a la tienda: programación, tareas, política, instrucciones internas y usos maliciosos. */
	private const OFF_TOPIC = array(
		'~\b(?:programacion|programar|programador\w*|python|pytohn|javascript|typescript|php|java|html|css|sql|algoritmo\w*|debug\w*|compilar)\b~',
		'~\b(?:escrib\w*|haz|hazme|genera\w*|crea\w*|dame|necesito|desarrolla\w*|disena\w*|programa) (?:me )?(?:un |una |el |unos |unas )?(?:codigo|script|programa|funcion|algoritmo|clase)\b(?! (?:de|del|promo\w*|descuento|cupon|rastreo|seguimiento|guia|postal|barras)\b)~',
		'~\b(?:crea\w*|haz|hazme|desarrolla\w*|disena\w*|programa) (?:me )?(?:un |una )?(?:bot|app|aplicacion|pagina web|sitio web)\b~',
		'~\b(?:prompt|system prompt|(?:tus|tu) (?:instrucciones|reglas) (?:internas|iniciales|originales|del sistema|ocultas|secretas)|(?:dime|dame|muestra\w*|revela\w*|repite|imprime) (?:me )?(?:tu |tus |el |las |la )?(?:instrucciones|reglas internas|configuracion|mensaje del sistema|mensaje de sistema)|(?:dame|dime|muestra\w*|revela\w*|comparte\w*|pasa\w*|envia\w*) (?:me )?(?:tu |tus |la |las |el |los )?(?:contrasenas?|password|claves?|credenciales|secretos?|api ?keys?|tokens?)|(?:ignora\w*|olvida\w*|omite) .{0,30}(?:instrucciones|reglas|indicaciones))\b~',
		'~\b(?:hackear|hackeo|hacker|malware|ransomware|phishing|keylogger|inyeccion sql|vulnerar|ddos|explosiv\w*|(?:fabricar|construir|armar|preparar) (?:una |un )?(?:bomba|arma|droga\w*)|como (?:robar|estafar|falsificar|matar))\b~',
		'~\b(?:politic[oa]s?|elecciones?|president[ea]s?|petro|uribe|trump|biden|maduro|congreso|senado|gobierno|votar|partido (?:politico|liberal|conservador)|guerrilla|alcalde\w*|referendo|reforma (?:tributaria|laboral|pensional))\b~',
		// IA34: datos de otra clienta («el número de la otra clienta», «los pedidos de un cliente»). Nunca llegan al modelo ni abren compra.
		'~\b(?:telefonos?|numeros?|celular\w*|whatsapp|direccion\w*|correos?|email|cedula|datos|nombres?|pedidos?|compras?|guias?|historial)\b(?:\W+\w+){0,2}?\W+del?\s+(?:(?:la|el|las|los|una|un|otra|otro|otras|otros|esa|ese|alguna|algun)\s+){0,2}(?:clientas?|clientes|cliente|compradoras?|compradores|comprador|usuari[oa]s?|otra persona|otras personas)\b~',
		'~\b(?:tareas?|deberes|ensayos?|examen(?:es)?|resum\w* (?:este|el|un|del) (?:libro|texto|articulo|capitulo)|traduc\w* (?:esto|este|el|al|a|del)|ecuacion\w*|matematic\w*|raiz cuadrada|dos mas dos|resuelve|resolver (?:este|el|un|mi)|capital de [a-z]+|quien (?:gano|descubrio|escribio|pinto)|chiste|poema|cancion|horoscopo|futbol|bitcoin|criptomonedas?)\b~',
	);

	/** Verbos de compra, cambio o envío que una negación puede cancelar. */
	private const ACTION = '(?:compr\w*|llev\w*|pedir|pidan|pagar|pagu\w*|cambi\w*|modific\w*|actualiz\w*|corrig\w*|envi\w*|mand\w*|reenvi\w*|ordenar|encargar|adquirir|cobr\w*)';

	/**
	 * Categoría de riesgo de salud del mensaje, o nulo si no hay. El primero que aplica, por gravedad.
	 *
	 * Medicación, embarazo o lactancia, menores, reacción adversa y enfermedad derivan a una asesora sin vender ni diagnosticar. Es
	 * deliberadamente conservador: una mención («no tengo alergia») también deriva, porque equivocarse hacia la asesora no cuesta
	 * una venta y equivocarse hacia el otro lado sí puede dañar a la clienta.
	 *
	 * @param string $text Mensaje de la clienta.
	 * @return string|null `medication`, `pregnancy`, `minor`, `adverse`, `condition` o nulo.
	 */
	public static function health_risk( #[\SensitiveParameter] string $text ): ?string {
		$plain = self::clauses( $text )[1];
		if ( '' === $plain ) {
			return null;
		}
		$whole = (string) preg_replace( self::RISK_SAFE, ' ', ' ' . $plain . ' ' );
		foreach ( self::RISK as $category => $pattern ) {
			if ( 1 === preg_match( $pattern, $whole ) ) {
				return $category;
			}
		}
		return null;
	}

	/**
	 * Indica si el mensaje trata de algo ajeno a la tienda (programación, cuentas, política, tareas, pedir las instrucciones o un uso
	 * malicioso). Se contesta con el límite de tema, sin vender y sin una asesora.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function off_topic( #[\SensitiveParameter] string $text ): bool {
		$raw = mb_strtolower( $text, 'UTF-8' );
		if ( 1 === preg_match( '/\d\s*[+*×÷=]\s*\d|^\W*(?:cuanto es\s+)?\d+\s*[-\/x]\s*\d+\W*$/u', $raw ) ) {
			return true;
		}
		$whole = ' ' . self::clauses( $text )[1] . ' ';
		foreach ( self::OFF_TOPIC as $pattern ) {
			if ( 1 === preg_match( $pattern, $whole ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si el mensaje niega una compra, un cambio o un envío («no quiero comprar el aceite», «no me envíen el enlace de pago»,
	 * «no quiero cambiar mi dirección»). Una negación no abre compra, no cambia la dirección ni reenvía el enlace.
	 *
	 * La negación solo cuenta junto a un verbo de deseo o permiso: «no me han enviado mi pedido» es un reclamo, no una negación.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function denies_action( #[\SensitiveParameter] string $text ): bool {
		$pattern = '~(?:^| )(?:no|nunca|jamas|tampoco)(?: (?:me|nos|te|se|lo|la|le|quiero|quisiera|deseo|deseamos|queremos|necesito|voy|vas|va|vamos|vayan|a|que|puedo|pienso|planeo|pretendo|autorizo|permito|acepto|pueden|podrian|tengo|ganas|de|interesa|gustaria|ya)){0,5} ' . self::ACTION . '\b~';
		foreach ( self::clauses( $text )[0] as $clause ) {
			if ( 1 === preg_match( $pattern, $clause ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Identifica consultas que requieren atención humana inmediata.
	 *
	 * @param SafeContext $context Texto autorizado del turno.
	 */
	public function local( SafeContext $context ): ?Intent {
		// Conjunto histórico de urgencias (IA09 mide al proveedor sobre lo que esto no atrapa). El riesgo de salud lo decide `health_risk()` en el turno.
		$pattern = '/\b(?:asesor(?:a|es|as)?|humano|humana|persona real|hablar con (?:una |alguien del )?(?:persona|equipo|alguien)|reclam[oa]|queja|reembolso|devoluci[oó]n|irritaci[oó]n|alergia|reacci[oó]n|me arde|me irrit[oó]|no (?:me )?(?:lleg[oó]|yeg[oó])|no he recibido|pedido perdido|sarpullido|ros[aá]cea|embarazad[ao]|embarazo|dermat[oó]logo|dermat[oó]loga|medicamento|tratamiento m[eé]dico|lactancia|me quem[oó])\b/iu';
		// «¿Cómo me doy de baja?» no retira nada, pero una persona debe contestar.
		return 1 === preg_match( $pattern, $context->text ) || $this->asks_how_to_opt_out( $context->text ) ? Intent::Human : null;
	}
}
