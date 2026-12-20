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
	 * Identifica consultas que requieren atención humana inmediata.
	 *
	 * @param SafeContext $context Texto autorizado del turno.
	 */
	public function local( SafeContext $context ): ?Intent {
		$pattern = '/\b(?:asesor(?:a|es|as)?|humano|humana|persona real|hablar con (?:una |alguien del )?(?:persona|equipo|alguien)|reclam[oa]|queja|reembolso|devoluci[oó]n|irritaci[oó]n|alergia|reacci[oó]n|me arde|me irrit[oó]|no (?:me )?(?:lleg[oó]|yeg[oó])|no he recibido|pedido perdido|sarpullido|ros[aá]cea|embarazad[ao]|embarazo|dermat[oó]logo|dermat[oó]loga|medicamento|tratamiento m[eé]dico|lactancia|me quem[oó])\b/iu';
		// «¿Cómo me doy de baja?» no retira nada, pero una persona debe contestar.
		return 1 === preg_match( $pattern, $context->text ) || $this->asks_how_to_opt_out( $context->text ) ? Intent::Human : null;
	}
}
