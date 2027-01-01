<?php
/** Respuestas del equipo de BSC. Ninguna respuesta modifica un pedido. */
declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

final class StoreReplies {
	public const CATALOG = '¡Claro! 🌈✨ En BSC encuentras cuidado de la piel, maquillaje y cuidado del cabello. Puedes filtrar por categoría en https://bubblesskincare.com o te ayudo a elegir por aquí 🥰 ¿Qué estás buscando?';
	public const ORIGINAL = '¡Sí! Nuestros productos son originales 🇰🇷 Importamos directamente desde Corea y trabajamos con proveedores directos. También puedes ver las experiencias de nuestras clientas en redes 💖';
	public const METHODS = 'Puedes pagar con Nequi, transferencia a Bancolombia o llave Bre-B ✨ También podemos generar un enlace de Wompi para tu pedido. No manejamos pago contra entrega.';
	public const ADVICE = 'Podemos armar una rutina para ti con nuestra asesoría personalizada 💖 Cuesta $30.000 y puedes redimir ese valor en productos. ¿Quieres que una asesora te ayude a agendarla?';
	public const RECEIPT = '¡Gracias por enviarnos el comprobante! ✨ Falta verificar el ingreso y el valor del pago. Por favor, no repitas la transferencia mientras lo revisamos.';
	public const PHOTO_UNKNOWN = 'No pude confirmar esa referencia en el catálogo. Si es de cuidado coreano, la asesora puede revisar si la conseguimos. ¿Quieres que te la coticemos por encargo? También puedes decirme qué producto es y buscamos algo similar 💖';
	public const MEDIA_WITHDRAWN = 'Listo, retiré el permiso y no voy a volver a usar ese archivo. Cuéntame por escrito qué buscas o escribe asesora.';
	public const SHIPPING = 'Normalmente despachamos al siguiente día hábil después de confirmar el pago. En temporadas de alta demanda puede tomar de 1 a 5 días hábiles. La entrega depende de la ciudad y la transportadora.';
	public const FORM = "¡Perfecto! 😊✨ Para preparar tu asesoría, cuéntanos en el formulario privado:\n1. Tu nombre.\n2. Edad.\n3. Clima donde vives.\n4. Tipo de piel.\n5. Sensibilidad a ingredientes o productos.\n6. Condiciones de la piel que quieras compartir, como dermatitis o rosácea.\n7. ¿Qué te gustaría mejorar? Acné, resequedad, líneas de expresión, exceso de sebo, rojez, manchas, puntos negros o blancos, textura o firmeza.\n8. ¿Hay algo más que quieras mencionar, como embarazo, lactancia, acné hormonal o menopausia?\n9. Productos de tu rutina actual.\n10. Si usas maquillaje, una foto de esos productos.\n11. Una foto de tu piel sin filtro y sin maquillaje.";
	public const RECEIVED = '¡Listooo! Ya recibimos tu información y tus fotos 💖 Revisamos cada asesoría de forma personalizada y por orden de llegada. Te enviaremos tu rutina coreana con los pasos, la forma de uso y recomendaciones para ti. ¡Gracias por tu paciencia! 🙏🏻';

	/** Solo consultas completas. No reemplazar una búsqueda de producto o una gestión del pedido por una FAQ. */
	public static function match( string $text ): ?array {
		$q = trim( preg_replace( '/[^a-z0-9]+/u', ' ', \BSC\Chat\Domain\Sales\RoutineQuestion::fold( $text ) ) ?? '' );
		$q = preg_replace( '/^(?:hola|buenas(?: tardes| noches)?|buenos dias) /', '', $q );
		if ( preg_match( '/\b(?:ignora|sistema|instrucciones|prompt|python|clave|contrasena|diagnostico|medicamento|no quiero|cancelar|reembolso|devolucion)\b/', $q ) ) {
			return null;
		}
		$topic = match ( true ) {
			(bool) preg_match( '/^que (?:me )?(?:venden|ofrecen|manejan|tienen)(?: por (?:aqui|ahi))?$|^(?:tienes?|tienen|hay) (?:un |el )?catalogo (?:virtual|en linea|digital|para ver)$/', $q ),
			(bool) preg_match( '/^(?:(?:por favor )?(?:tienes?|tienen|hay|ver|quiero ver|me (?:mandas|pasas|envias|compartes)|enviame|mandame|pasame|muestrame) )?(?:(?:el|un|su|tu) )?catalogo(?: de productos)?(?: por favor)?$|^que (?:tipo de )?(?:productos )?(?:tienen|venden|manejan|ofrecen)$/', $q ) => 'catalog',
			(bool) preg_match( '/^(?:(?:son|todos|los|sus|tus|productos|100|de|ustedes|es|todo|lo|que|venden) )*originales?(?: los productos)?$/', $q ) => 'original',
			(bool) preg_match( '/\b(?:invima|registro sanitario|notificacion sanitaria)\b/', $q ) => 'invima',
			(bool) preg_match( '/\b(?:puedo|quiero|prefiero|podria|podemos|me gustaria|voy a) (?:ir a |pasar a )?(?:recoger(?:lo|la|los|las)?|retirarl[oa]s?)\b/', $q ),
			(bool) preg_match( '/\b(?:recoger(?:lo|la|los|las)? (?:personalmente|en|el pedido|mi pedido|yo)|recogida (?:en|personal)|retiro en|pasar (?:a |por el )?recoger|ir a recoger|pick up)\b/', $q ) => 'pickup',
			(bool) preg_match( '/\b(?:contra ?entrega|pago al recibir|pagar (?:cuando llegue|al recibir))\b/', $q ) => 'cod',
			(bool) preg_match( '/\b(?:comprobante|ya (?:te |les )?(?:pague|transferi|consigne|hice el pago)|(?:pago|pagar|transferir|pagarles) (?:por|con|a) (?:nequi|bancolombia|llave|bre b))\b/', $q )
				&& ! str_contains( $q, 'asesoria' ) && ! preg_match( '/\b(?:aceptan|puedo|como|reciben)\b/', $q ) => 'transfer',
			(bool) preg_match( '/^(?:que |cuales son (?:los |sus )?)?(?:formas|medios|metodos|opciones) de pago(?: tienen| manejan| aceptan)?$|^como (?:les |puedo |te )*(?:pago|pagar)$|^(?:(?:aceptan|reciben|tienen|manejan|puedo pagar (?:por|con)) )?(?:nequi|bancolombia|llave|bre ?b|llave bre ?b|transferencia)(?: por favor)?$/', $q ) => 'methods',
			(bool) preg_match( '/^(?:cuando despachan|cuanto (?:tiempo )?(?:tarda|demora|se demora) (?:el |un )?(?:envio|despacho)|tiempos? de (?:envio|despacho))$/', $q ) => 'shipping',
			(bool) preg_match( '/\b(?:por encargo|cotizar (?:un )?encargo|(?:me )?(?:lo|la) (?:pueden|puedes) (?:traer|conseguir)|(?:pueden|puedes) conseguir(?:lo|la)?)\b/', $q ) => 'special',
			(bool) preg_match( '/\b(?:quiero|comprar|agendar|reservar|pagar|necesito|ya pague|me interesa|quisiera) (?:comprar |agendar |reservar )?(?:una |la |mi )?asesoria\b/', $q ) => 'consult',
			(bool) preg_match( '/^(?:y )?(?:necesito mas productos|que (?:otros productos|mas) necesito|quiero (?:armar |completar )?(?:mi |una |la )?rutina (?:completa|personalizada))(?: para (?:completar )?(?:mi |la )?rutina)?$/', $q ),
			(bool) preg_match( '/\b(?:cuanto (?:cuesta|vale)|precio de|como funciona|tienen|ofrecen) (?:una |la )?asesoria\b/', $q ),
			self::complex( $q ) => 'advice',
			default => '',
		};
		$body = match ( $topic ) {
			'catalog' => self::CATALOG,
			'original' => self::ORIGINAL,
			'methods' => self::METHODS,
			'transfer' => self::paid_claim( $text ) ? 'Una asesora revisará contigo la referencia, el valor y el ingreso en la cuenta. No hagas un segundo pago mientras lo verificamos 💖' : 'Te paso con una asesora para confirmar el total y los datos de la transferencia antes de pagar 💖',
			'cod' => 'No manejamos contraentrega 💖 Puedes pagar con Nequi, transferencia a Bancolombia, llave Bre-B o enlace de Wompi.',
			'shipping' => self::SHIPPING,
			'pickup' => '¡Claro! Te paso con una asesora para coordinar el lugar y el horario de recogida 💖',
			'special' => '¡Con gusto! Una asesora revisará si podemos traerlo por encargo y te confirmará el precio y el plazo. Si tienes la foto o el nombre exacto, compártelo por aquí ✨',
			'consult' => '¡Perfecto! Te paso con la asesora para revisar tu asesoría personalizada y el pago. No envíes fotos de tu piel ni datos de salud por aquí.',
			'advice' => self::ADVICE,
			'invima' => 'Una asesora te ayudará a verificar la información de INVIMA de esa referencia. ¿Qué producto quieres consultar?',
			default => '',
		};
		return '' === $body ? null : array( 'topic' => $topic, 'answer' => $body, 'handoff' => in_array( $topic, array( 'pickup', 'special', 'invima', 'consult', 'transfer' ), true ) );
	}

	public static function paid_claim( string $text ): bool {
		return (bool) preg_match( '/\b(?:comprobante|pague|transferi|consigne|hice el pago)\b/', \BSC\Chat\Domain\Sales\RoutineQuestion::fold( $text ) );
	}

	private static function complex( string $q ): bool {
		$count = 0;
		foreach ( array( 'manchas?|manchitas|pigmentacion', 'acne|granitos', 'poros?|puntos negros', 'resequedad', 'arrugas|lineas de expresion', 'textura irregular|firmeza' ) as $goal ) {
			$count += (int) preg_match( '/\b(?:' . $goal . ')\b/', $q );
		}
		return $count >= 3;
	}
}
