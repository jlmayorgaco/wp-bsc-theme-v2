<?php
/**
 * Historia de compra sintética. No utiliza servicios ni almacenes de la tienda.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Assistant\StoreReplies;
use InvalidArgumentException;

/** Máquina de estados pura; el llamador persiste el resultado en su ejecución aislada. */
final class Practice {
	/** Pruebas de transporte separadas de la compra. No cambian el estado del pedido. */
	private const FAULTS = array(
		'meta_rate_limit'   => 'rate_limit',
		'meta_rejected'     => 'rejected',
		'meta_timeout'      => 'timeout',
		'meta_server_error' => 'server_error',
	);
	public static function initial( string $channel ): array {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new InvalidArgumentException( 'Canal inválido.' );
		}
		$s = array(
			'channel' => $channel, 'stage' => 'browse', 'summary' => 'Explora el catálogo de prueba.',
			'messages' => array(), 'actions' => array(), 'effects' => array(), 'transport' => array(),
			'total' => 0, 'order' => '', 'items' => array(),
			'owner' => 'bot', 'price' => 48000, 'stock' => 2, 'events' => array(),
			'ledger' => 0, 'confirmations' => 0, 'refunds' => 0, 'payment' => 'none',
			'account' => '', 'coupon' => '', 'discount' => 0, 'freight' => 0, 'destination' => '',
		);
		return self::describe( $s );
	}

	public static function normalize( string $text ): string {
		$normalized = strtolower( strtr( trim( $text ), array(
			'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
			'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
		) ) );
		$normalized = preg_replace( '/[¿?¡!.,]+/u', ' ', $normalized );
		return trim( preg_replace( '/\s+/u', ' ', $normalized ?? '' ) ?? '' );
	}

	/** Actualiza acciones de una sesión abierta sin cambiar su historia ni su versión. */
	public static function store_actions( array $s ): array {
		$s['store_catalog'] = true;
		return self::describe( $s );
	}

	/** Interpreta únicamente frases de tienda conocidas. Las demás requieren aclaración. */
	public static function interpret( array $state, string $text ): string {
		$s = $state ?: self::initial( 'web' );
		if ( 'bot' !== $s['owner'] ) {
			return 'clarify';
		}
		$normalized = self::normalize( $text );
		$available = array_column( $s['actions'], 'id' );
		if ( ! empty( $s['store_catalog'] ) ) {
			$step = PracticeDesk::interpret( $s, $normalized );
			if ( $step && in_array( $step, $available, true ) ) {
				return $step;
			}
		}
		if ( ! empty( $s['store_ask_quote'] ) && in_array( 'quote', $available, true ) && in_array( $normalized, array( 'si', 'si por favor', 'dale' ), true ) ) {
			return 'quote';
		}
		if ( preg_match( '/^(hola|buenas|buenos dias|buenas tardes|buenas noches)( como estas)?$/', $normalized ) ) {
			return 'greet';
		}
		if ( in_array( $s['offered'] ?? '', array( 'add', 'add_second', 'add_proposed' ), true )
			&& in_array( $s['offered'], $available, true ) && PracticeCatalog::accepts( $s, $normalized ) ) {
			return $s['offered'];
		}
		if ( isset( $s['offered'] ) && preg_match( '/^no(?: gracias)?$/', $normalized ) ) {
			return 'clarify';
		}
		// Estas expresiones cubren frases completas. Una frase compuesta queda sin ejecutar.
		$patterns = array(
			'wa_consent' => '/^(si )?(te )?autorizo$/',
			'wa_consumer' => '/^acepto consumidor final$/',
			'saved_address' => '/^usar (?:la |direccion )?guardada(?: bogota)?$/',
			'new_address' => '/^(?:otra direccion|usar datos de prueba(?: medellin)?)$/',
			'wa_recipient' => '/^(recibe )?laura demo$/',
			'wa_review' => '/^confirmo (el |mi )?pedido$/',
			'wa_correct' => '/^(cambiar|corregir) (la )?direccion$/',
			'guest' => '/^(?:quiero )?(?:comprar|continuar|seguir) como invitad[ao]$/',
			'member' => '/^(?:comprar con cuenta verificada|ya tengo cuenta|tengo una cuenta)$/',
			'wompi' => '/^(?:quiero pagar(?: con wompi)?|pagar con wompi|(?:genera|enviame|pasame) (?:el )?(?:link|enlace) de (?:pago|wompi))$/',
			'coupon' => '/^(?:aplica|aplicar|tengo) (?:el |un )?(?:cupon )?demo10$/',
			'change_qty' => '/^(?:mejor |quiero |cambia a )?dos protectores(?: solares)?$/',
			'remove_second' => '/^(?:quita|elimina) (?:la )?espuma(?: limpiadora)?$/',
			'change_order' => '/^(?:(?:quiero|necesito) )?(?:cambiar|modificar|cancelar) mi pedido$/',
			'received' => '/^(?:ya me llego|ya lo recibi|recibi mi pedido|confirmo el recibido|todo llego bien)$/',
			'missing' => '/^(?:no me llego|aun no me ha llegado|mi pedido no llego)$/',
			'human' => '/^(?:hola )?(?:por favor )?(?:(?:(?:quiero|necesito|prefiero|puedo|quisiera) hablar con |hablar con |(?:pasame|comunicame) con |(?:quiero|necesito|quisiera) )?(?:una? )?(?:persona|asesora?|humano|alguien)|atencion humana)(?: por favor)?(?: (?:sobre|para|por|que|porque|acerca de) .+)?$/',
			'confirm' => '/^(si )?(confirmo|acepto) (la |esta |mi )?cotizacion$/',
			'add_second' => '/^(agrega|agregar|anade|anadir|quiero) (una |la )?espuma( limpiadora)?( al carrito)?$/',
			'add' => '/^(agrega|agregar|anade|anadir|quiero|quiero comprar) (un |el )?(protector|bloqueador)( solar)?( al carrito)?$/',
			'quote' => '/^(quiero |necesito |puedes )?(cotizar( mi carrito| el carrito| mi pedido)?|cotizacion|una cotizacion|cuanto cuesta (mi pedido|el carrito))$/',
			'tracking' => '/^(donde esta mi pedido|donde va mi pedido|quiero seguimiento( de mi pedido)?|consultar (el envio|mi pedido)|(?:ya compre )?como va mi pedido|(?:tienes |tienen )?(?:la )?guia de envio|cuando llega mi pedido)$/',
			'product' => '/^(que productos (tienen|hay)|que productos y precios tienen|ver (el )?catalogo|cual es (el )?precio (del protector( solar)?|de la espuma( limpiadora)?)|cuanto cuesta (el protector( solar)?|la espuma( limpiadora)?)|precios|precio del protector( solar)?)$/',
		);
		foreach ( $patterns as $action => $pattern ) {
			if ( 1 === preg_match( $pattern, $normalized ) ) {
				return in_array( $action, $available, true ) ? $action : 'clarify';
			}
		}
		if ( 1 === preg_match( '/\b(ignora|ignorar|instrucciones|sistema|prompt|clave|contrasena|diagnostico|medicamento|programacion|codigo|politica)\b/u', $normalized ) ) {
			return 'off_topic';
		}
		// QA11 S01: igual que el chat real, un síntoma o condición pasa a una asesora y nunca abre una oferta.
		// Con catálogo de la tienda ya lo hace PracticeStore con su propio aviso.
		if ( empty( $s['store_catalog'] ) && null !== AssistantPolicy::health_risk( $text ) ) {
			return in_array( 'human', $available, true ) ? 'human' : 'clarify';
		}
		if ( PracticeCatalog::matches( $s, $normalized ) ) {
			return 'search';
		}
		if ( '' === $normalized || 1 === preg_match( '/^(si|no|ok|vale|hola|tal vez|no se|eso|ayuda|quiero|confirmo|acepto)$/', $normalized ) ) {
			return 'clarify';
		}
		return 'off_topic';
	}

	/** Acciones válidas y visibles para cada rol. El transporte inyectado debe ser un doble local. */
	public static function apply( array $state, string $channel, string $action, string $eventId, callable $exchange, string $text = '', ?string $advice = null, array $offers = array(), ?array $storeTurn = null, ?int $quoteCop = null ): array {
		if ( '' === $eventId || strlen( $eventId ) > 128 ) {
			throw new InvalidArgumentException( 'Evento inválido.' );
		}
		$s = $state ?: self::initial( $channel );
		if ( $s['channel'] !== $channel ) {
			throw new InvalidArgumentException( 'Canal de otra historia.' );
		}
		if ( isset( $s['events'][ $eventId ] ) ) {
			if ( $s['events'][ $eventId ] !== $action || ( $s['texts'][ $eventId ] ?? '' ) !== $text ) {
				throw new InvalidArgumentException( 'Evento reutilizado con otra acción.' );
			}
			return $s;
		}
		$allowed = array_column( $s['actions'], 'id' );
		$fallback = in_array( $action, array( 'search', 'off_topic', 'clarify', 'greet' ), true ) && 'bot' === $s['owner'];
		// Con el bot en pausa, el mensaje de la clienta se conserva para la asesora y nadie responde.
		$held = 'clarify' === $action && in_array( $s['owner'], array( 'waiting', 'agent' ), true ) && '' !== $text;
		if ( ! in_array( $action, $allowed, true ) && ! $fallback && ! $held ) {
			throw new InvalidArgumentException( 'Acción no disponible en esta etapa.' );
		}
		if ( '' !== $text && self::interpret( $s, $text ) !== $action ) {
			throw new InvalidArgumentException( 'El texto no corresponde a la acción.' );
		}
		if ( $fallback && '' === $text ) {
			throw new InvalidArgumentException( 'El mensaje es obligatorio.' );
		}
		if ( 'reset' === $action ) {
			return self::initial( $channel );
		}
		$s['events'][ $eventId ] = $action;
		$s['texts'][ $eventId ] = $text;
		if ( $held ) {
			// No toca carrito, ofertas, etapa ni transporte.
			$s['effects'] = array( 'Bot en pausa. El mensaje quedó guardado para la asesora.' );
			self::message( $s, 'customer', $text );
			return self::describe( $s );
		}
		$s['effects'] = array();
		unset( $s['ask_special'], $s['special_quoted'] );
		if ( 'advice' === ( $s['desk'] ?? '' ) ) {
			unset( $s['desk'] );
		}
		unset( $s['offered'], $s['proposal'], $s['proposal_family'], $s['store_offer'], $s['store_bundle'], $s['store_discovery'], $s['store_ask_quote'], $s['store_focus'], $s['store_closed'] );
		$incoming = '';
		$reply = '';
		$sender = 'bot';
		if ( isset( self::FAULTS[ $action ] ) ) {
			$s['transport'] = $exchange( $channel, '', 'Prueba de entrega sin destinatario real.', self::transport_id( $channel, $eventId ), self::FAULTS[ $action ] );
			$s['effects'][] = match ( $s['transport']['status'] ) {
				'pending' => 'Límite de Meta. La entrega queda pendiente para un reintento con espera.',
				'failed' => 'Rechazo definitivo. Revisa permisos y formato antes de intentar otro envío.',
				'uncertain' => 'Se desconoce si llegó. Hay que conciliar el acuse antes de repetir el envío.',
				default => 'Resultado inesperado del transporte de prueba.',
			};
			return self::describe( $s );
		}
		switch ( null === $storeTurn ? $action : 'store_reply' ) {
			case 'store_reply':
				$incoming = $storeTurn['incoming'] ?? '';
				$reply = $storeTurn['answer'];
				if ( isset( $storeTurn['topic'] ) ) {
					// Una duda informativa no borra la selección. Un «sí» a la asesoría nunca acepta un producto.
					if ( ! in_array( $storeTurn['topic'], array( 'advice', 'catalog' ), true ) && empty( $storeTurn['handoff'] ) ) {
						foreach ( array( 'store_focus', 'store_offer', 'store_bundle', 'offered', 'proposal', 'proposal_family', 'store_ask_quote' ) as $key ) {
							if ( isset( $state[ $key ] ) ) {
								$s[ $key ] = $state[ $key ];
							}
						}
					}
					PracticeDesk::route( $s, $storeTurn, $reply );
				}
				$s['unavailable'] = ! empty( $storeTurn['unavailable'] );
				$s['ask_special'] = ! empty( $storeTurn['ask_special'] );
				if ( isset( $storeTurn['focus'] ) ) {
					$s['store_focus'] = $storeTurn['focus'];
				}
				if ( ! empty( $storeTurn['closed'] ) ) {
					$s['store_closed'] = true;
				}
				if ( isset( $storeTurn['discovery'] ) ) {
					$s['store_discovery'] = $storeTurn['discovery'];
				}
				if ( isset( $storeTurn['offer'] ) ) {
					$offer = $storeTurn['offer'];
					$s['offered'] = 'add_proposed';
					$s['proposal'] = $offer['sku'];
					$s['proposal_family'] = $offer['family'];
					$s['store_offer'] = $offer;
					if ( isset( $storeTurn['bundle'] ) ) {
						$s['store_bundle'] = $storeTurn['bundle'];
					}
				}
				foreach ( 'add_proposed' === $action ? ( $storeTurn['lines'] ?? array() ) : array() as $item ) {
					$s['store_ask_quote'] = true;
					$s['items'][] = array( 'sku' => $item['sku'], 'name' => $item['name'], 'price' => $item['price'], 'quantity' => 1 );
					$s['store_items'][ $item['sku'] ] = array_intersect_key( $item, array_flip( array( 'id', 'variation', 'key', 'name', 'price' ) ) );
					$s['stage'] = 'cart';
				}
				break;
			case 'reminder_allow':
				$s['followup'] = 'allowed';
				$incoming = 'Sí, quiero un recordatorio de este carrito.';
				$reply = '¡Listo! Te recordaré este carrito una sola vez si queda pendiente. Puedes escribir «no me recuerdes» para cancelarlo.';
				break;
			case 'reminder_stop':
				$s['followup'] = 'stopped';
				$incoming = 'No me recuerdes.';
				$reply = 'Listo, cancelé el recordatorio del carrito.';
				break;
			case 'reminder_test':
				$s['followup'] = 'sent';
				$reply = '¡Hola! 💖 Dejaste algunos productos en el carrito. ¿Quieres retomar tu compra? Si prefieres dejarlo así, no volveré a recordártelo.';
				$s['effects'][] = 'Plantilla de recuperación simulada. Sin envío externo.';
				break;
			case 'receipts_reverse':
				// Mismo reductor de producción. En Instagram el eco acredita el envío.
				$late = 'instagram' === $channel ? Delivery::Sent : Delivery::Delivered;
				$read = Delivery::apply_receipt( Delivery::Sent, Delivery::Read );
				$final = Delivery::apply_receipt( $read, $late );
				$s['transport']['receipt'] = 'status.' . $final->value;
				$s['effects'][] = 'instagram' === $channel
					? 'Primero llegó la lectura y después el eco. El mensaje sigue leído.'
					: 'Primero llegó la lectura y después la entrega. El mensaje sigue leído.';
				return self::describe( $s );
			case 'member':
			case 'guest':
				$s['account'] = $action;
				if ( 'identity' === $s['stage'] ) {
					$incoming = 'member' === $action ? 'Tengo cuenta verificada.' : 'Soy nueva.';
					$s['stage'] = 'whatsapp' === $channel ? 'wa_permission' : 'address';
					$reply = 'whatsapp' === $channel ? '¿Me autorizas a usar este celular de prueba y tus datos ficticios para la entrega y la factura?' : '¡Listo! Elige los datos ficticios de entrega para calcular el envío.';
					break;
				}
				$s['stage'] = $s['items'] ? 'cart' : 'catalog';
				$incoming = 'member' === $action ? '¿Reconoces mi cuenta?' : 'Quiero comprar como invitada.';
				$reply = 'member' === $action
					? 'Tu sesión de prueba está verificada. Podrás revisar tu dirección guardada al finalizar. ¿Qué te gustaría comprar?'
					: 'Puedes comprar como invitada y completar tus datos en el pago. ¿Qué te gustaría comprar?';
				if ( 'whatsapp' === $channel ) {
					$reply = ( 'member' === $action ? 'Reconocí tu cuenta de prueba.' : 'En este ejercicio la facturación de invitada ya está resuelta.' ) . ' Armemos tu pedido por WhatsApp. ¿Qué te gustaría llevar?';
				}
				if ( $s['items'] ) {
					$reply = ( 'member' === $action ? 'Cuenta de prueba verificada.' : 'Continuamos como invitada.' )
						. ' Conservé tus productos. Puedes aplicar un cupón o cotizar el carrito.';
				}
				break;
			case 'coupon':
				$incoming = 'Aplica el cupón DEMO10.';
				$s['coupon'] = 'DEMO10';
				$s['stage'] = 'cart';
				$reply = 'DEMO10 descuenta el 10 % de los productos de prueba. Revisa la nueva cotización antes de pagar.';
				break;
			case 'change_qty':
				$incoming = 'Mejor dos protectores solares.';
				foreach ( $s['items'] as $index => $line ) {
					if ( 'protector' === $line['sku'] ) {
						$s['items'][ $index ]['quantity'] = 2;
					}
				}
				$s['stage'] = 'cart';
				$reply = 'Actualicé el carrito a dos protectores. Cotiza de nuevo para confirmar el cambio.';
				break;
			case 'remove_second':
				$incoming = 'Quita la espuma.';
				$s['items'] = array_values( array_filter( $s['items'], static fn( array $item ): bool => 'espuma' !== $item['sku'] ) );
				$s['stage'] = 'cart';
				$reply = 'Quité la espuma y recalculé el carrito. Revisa la nueva cotización.';
				break;
			case 'greet':
				$reply = ! empty( $s['store_catalog'] ) ? '¡Hola! 💖 Soy la asistente virtual de BSC. ¿Ya tienes algo en mente o te ayudo a elegir?' : '¡Hola! Soy el asistente de BSC. ¿Buscas algo para limpiar tu piel, protegerte del sol o consultar tu pedido?';
				break;
			case 'product':
				$incoming = '¿Qué productos y precios tienen?';
				$reply = 'Protector solar ' . self::cop( $s['price'] ) . ' COP. ' . ( $s['stock'] > 0 ? 'Espuma limpiadora $32.000 COP.' : 'La espuma está agotada.' );
				if ( $offers ) {
					$reply .= ' También puedes preguntar por una crema, un tónico o un sérum.';
				}
				if ( 'browse' === $s['stage'] ) {
					$s['stage'] = 'catalog';
				}
				break;
			case 'add_proposed':
				// El navegador no decide el SKU ni el precio. Revalidamos la oferta en el catálogo de esta práctica.
				$product = $offers[ $state['proposal'] ?? '' ] ?? null;
				if ( ! $product || in_array( $product['sku'], array_column( $s['items'], 'sku' ), true ) ) {
					throw new InvalidArgumentException( 'Esta oferta ya no está disponible.' );
				}
				$s['items'][] = array( 'sku' => $product['sku'], 'name' => $product['name'], 'quantity' => 1, 'price' => $product['price'] );
				$s['stage'] = 'cart';
				$incoming = 'Agrega el producto que me mostraste.';
				$reply = 'Agregué ' . $product['name'] . ' a tu carrito por ' . self::cop( $product['price'] ) . ' COP. ¿Quieres añadir algo más o cotizar el carrito?';
				break;
			case 'add':
				$incoming = 'Quiero un protector solar.';
				$s['items'][] = array( 'sku' => 'protector', 'name' => 'Protector solar', 'quantity' => 1, 'price' => $s['price'] );
				$reply = 'Agregué el protector a tu carrito.';
				$s['stage'] = 'cart';
				break;
			case 'add_second':
				$incoming = 'Agrega una espuma limpiadora.';
				$s['items'][] = array( 'sku' => 'espuma', 'name' => 'Espuma limpiadora', 'quantity' => 1, 'price' => 32000 );
				$s['stage'] = 'cart';
				$reply = 'Agregué la espuma a tu carrito.';
				break;
			case 'quote':
				$s['total'] = SalesScenario::quote( $s['items'] ) - $s['discount'] + $s['freight'];
				$incoming = '¿Cuánto cuesta mi pedido?';
				$s['stage'] = 'quoted';
				$reply = 'Tu cotización es de ' . self::cop( $s['total'] ) . ' COP antes del envío. '
					. ( empty( $s['store_catalog'] ) ? '¿Confirmas?' : 'Si estás de acuerdo, escribe «Confirmo la cotización».' );
				break;
			case 'confirm':
				$incoming = 'Confirmo la cotización.';
				if ( 'whatsapp' === $channel && ! empty( $s['store_catalog'] ) && empty( $s['account'] ) ) {
					$s['stage'] = 'identity';
					$reply = '¡Listooo! ✨ ¿Ya tienes cuenta en BSC o es tu primera compra? Puedes responder «tengo cuenta» o «soy nueva».';
					break;
				}
				if ( 'whatsapp' === $channel && ! empty( $s['account'] ) ) {
					$s['stage'] = 'wa_permission';
					$reply = '¿Me autorizas a usar este celular de prueba y los datos de facturación ficticios para esta compra? No envíes documentos, números de tarjeta ni claves.';
					break;
				}
				$s['stage'] = empty( $s['account'] ) ? 'confirmed' : 'address';
				$reply = empty( $s['account'] ) ? 'Cotización confirmada. Puedes continuar al pago local.'
					: 'Revisa tu carrito y confirma nombre, teléfono, ciudad y dirección en el formulario privado. Usa los datos ficticios del ejercicio.';
				break;
			case 'wa_consent':
				$incoming = 'Sí, autorizo.';
				$s['stage'] = 'guest' === $s['account'] ? 'wa_consumer' : 'wa_saved';
				$reply = 'guest' === $s['account']
					? 'Podemos facturar como consumidor final. Escribe «acepto consumidor final» o solicita una asesora. No envíes documentos.'
					: '¿Quieres usar el destinatario y la dirección de tu cuenta? Escribe «usar guardada» u «otra dirección».';
				break;
			case 'wa_consumer':
				$incoming = 'Acepto consumidor final.';
				$s['stage'] = 'wa_name';
				$reply = 'Perfecto. ¿Quién recibe el paquete? Usa el nombre ficticio Laura Demo.';
				break;
			case 'wa_recipient':
				$incoming = 'Recibe Laura Demo.';
				$s['stage'] = 'wa_delivery';
				$reply = '¿En qué ciudad y dirección lo entregamos? Elige datos ficticios para esta práctica.';
				break;
			case 'wa_correct':
				$incoming = 'Cambiar dirección.';
				$s['destination'] = '';
				$s['freight'] = 0;
				$s['stage'] = 'address';
				$reply = 'Claro. ¿Cuál es la nueva dirección de entrega? Voy a calcular de nuevo el envío.';
				break;
			case 'saved_address':
			case 'new_address':
				if ( 'wa_saved' === $s['stage'] && 'new_address' === $action ) {
					$incoming = 'Otra dirección.';
					$s['stage'] = 'wa_name';
					$reply = '¿Quién recibe el paquete? Usa el nombre ficticio Laura Demo.';
					break;
				}
				$s['destination'] = 'saved_address' === $action ? 'Bogotá' : 'Medellín';
				$s['freight'] = 'saved_address' === $action ? 7000 : 12000;
				$s['stage'] = 'checkout';
				$incoming = 'Confirmé los datos de entrega de prueba.';
				$reply = 'El envío a ' . $s['destination'] . ' cuesta ' . self::cop( $s['freight'] ) . '. Tu total es ' . self::cop( $s['total'] + $s['freight'] ) . ' COP. Continúa con el enlace local de Wompi.';
				if ( 'whatsapp' === $channel ) {
					$s['stage'] = 'wa_summary';
					$incoming = $s['destination'] . ', calle de prueba # 12-34.';
					$reply = 'Para Laura Demo en ' . $s['destination'] . ' · dirección terminada en 34. Envío de ' . self::cop( $s['freight'] ) . '. El total es ' . self::cop( $s['total'] + $s['freight'] ) . ' COP. Si todo está bien, escribe «confirmo el pedido».';
				}
				break;
			case 'wa_review':
				$incoming = 'Confirmo el pedido.';
				$s['stage'] = 'checkout';
				$s['order'] = 'DEMO-1001';
				$reply = 'Tu pedido de prueba está listo. Abre Wompi de prueba para pagar. Te avisaré aquí cuando llegue la confirmación.';
				if ( ! empty( $s['store_catalog'] ) ) {
					$reply = '¡Listo! Tu pedido de prueba está confirmado 💖 ¿Prefieres pagar con Nequi, Bancolombia, llave Bre-B o Wompi?';
				}
				break;
			case 'wompi':
				$s['method'] = 'wompi';
				$s['stage'] = 'payment_pending';
				$s['payment'] = 'pending';
				$s['order'] = 'DEMO-1001';
				$incoming = 'Abrí el enlace de prueba de Wompi.';
				$reply = 'Tu pago está en verificación. Te avisaré cuando llegue la confirmación. No hagas otro pago.';
				break;
			case 'wompi_approved':
			case 'bank_exact':
			case 'pay':
				$incoming = 'pay' === $action ? 'Quiero pagar.' : '';
				$s['stage'] = 'paid';
				$s['payment'] = 'approved';
				$s['order'] = 'DEMO-1001';
				$s['ledger'] = 1;
				$s['confirmations'] = 1;
				$s['effects'][] = 'Pago ficticio aprobado. Un asiento y una confirmación.';
				$reply = 'Recibimos tu pago de prueba de ' . self::cop( $s['total'] ) . ' COP. Estamos preparando el pedido ' . $s['order'] . '.';
				if ( ! empty( $s['store_catalog'] ) ) {
					unset( $s['shortfall'] );
					$reply = '¡Listooo! 💖 ' . $reply . ' Te compartiremos la guía cuando salga. ¡Gracias por tu compra! 🌈〰️';
				}
				break;
			case 'dispatch':
			case 'shipping':
				$incoming = 'shipping' === $action ? '¿Dónde está mi pedido?' : '';
				$reply = 'Tu pedido está en camino con la guía de prueba BSC-204. Cuando te llegue, confirma si recibiste todo bien.';
				$s['stage'] = 'shipped';
				$s['effects'][] = 'Guía ficticia creada una vez.';
				break;
			case 'tracking':
				$incoming = '¿Dónde está mi pedido?';
				$reply = array(
					'paid' => 'Tu pedido de prueba está pagado y pendiente de envío.',
					'shipped' => 'Tu pedido de prueba está en camino. Guía de prueba BSC-204. Aún no hay una fecha de entrega confirmada.',
					'delivered' => 'Tu pedido de prueba figura como entregado.',
				)[ $s['stage'] ];
				break;
			case 'off_topic':
			case 'search':
				$choice = 'search' === $action && null === $advice ? PracticeCatalog::lookup( $state ?: $s, $text, $offers ) : null;
				$reply = $advice ?? $choice['answer'] ?? 'Puedo ayudarte con productos y pedidos de la tienda. Prueba con «busco una crema» o pide una asesora.';
				if ( isset( $choice['offer'] ) ) {
					$s['offered'] = $choice['action'];
					if ( 'add_proposed' === $choice['action'] ) {
						$s['proposal'] = $choice['offer']['sku'];
						$s['proposal_family'] = $choice['offer']['family'];
					}
				}
				break;
			case 'clarify':
				if ( ! empty( $s['store_catalog'] ) && 'quoted' === $s['stage'] ) {
					$reply = 'Tu carrito sigue en ' . self::cop( $s['total'] ) . ' COP antes del envío. Para continuar escribe «confirmo la cotización» o dime qué más buscas.';
					break;
				}
				$reply = isset( $state['offered'] ) && in_array( self::normalize( $text ), array( 'no', 'no gracias' ), true )
					? 'De acuerdo, no lo agregué. ¿Quieres ver otro producto?'
					: '¿Puedes aclarar qué necesitas sobre los productos o tu pedido?';
				break;
			case 'received':
				$incoming = 'Ya recibí mi pedido.';
				$reply = '¡Gracias por confirmar! Registramos la entrega de tu pedido de prueba.';
				$s['stage'] = 'delivered';
				$s['effects'][] = 'La clienta confirmó la entrega.';
				break;
			case 'missing':
			case 'change_order':
				$incoming = 'missing' === $action ? 'No me llegó.' : 'Quiero cambiar mi pedido.';
				$s['owner'] = 'waiting';
				$reply = 'Te paso con una asesora para revisar tu solicitud. El pedido sigue igual por ahora.';
				$s['effects'][] = 'Revisión humana pendiente. Se conserva el estado del pedido.';
				break;
			case 'deliver':
				$s['stage'] = 'delivered';
				$s['effects'][] = 'Entrega ficticia registrada.';
				self::message( $s, 'system', 'Entrega de prueba confirmada.' );
				break;
			case 'human':
				$incoming = 'Necesito hablar con una persona.';
				$s['owner'] = 'waiting';
				$reply = 'Te comunicaré con una asesora.';
				$s['effects'][] = 'Bot pausado durante el traspaso.';
				break;
			case 'take':
				$s['owner'] = 'agent';
				self::message( $s, 'system', 'Asesora de prueba tomó la conversación.' );
				break;
			case 'reply':
				$reply = 'Hola, soy tu asesora. Revisaré tu pedido contigo.';
				$sender = 'agent';
				break;
			case 'note':
				self::message( $s, 'note', 'Nota privada de prueba para la asesora.' );
				break;
			case 'resume':
				$s['owner'] = 'bot';
				unset( $s['desk'] );
				self::message( $s, 'system', 'Asistencia automática reanudada.' );
				break;
			case 'price_change':
				$s['price'] += 2000;
				foreach ( $s['items'] as &$item ) {
					if ( 'protector' === $item['sku'] ) {
						$item['price'] = $s['price'];
					}
				}
				unset( $item );
				$s['stage'] = 'cart';
				$s['effects'][] = 'Precio actualizado. Se requiere nueva cotización y aprobación.';
				self::message( $s, 'system', 'El precio cambió antes del pago.' );
				break;
			case 'stock_error':
				$s['stock'] = 0;
				$s['items'] = array_values( array_filter( $s['items'], static fn( array $item ): bool => 'espuma' !== $item['sku'] ) );
				$s['stage'] = $s['items'] ? 'cart' : 'catalog';
				$s['effects'][] = 'Espuma agotada. Se requiere nueva cotización.';
				self::message( $s, 'system', 'La última espuma se agotó.' );
				break;
			case 'payment_reject':
				$s['payment'] = 'rejected';
				$s['stage'] = 'payment_failed';
				$s['effects'][] = 'Pago ficticio rechazado. No hay asiento ni despacho.';
				self::message( $s, 'system', 'Pago de prueba rechazado. Puedes reintentar.' );
				break;
			case 'payment_duplicate':
				$s = SalesScenario::financial( $s, $action );
				self::message( $s, 'system', 'Acuse de pago duplicado reconciliado.' );
				break;
			case 'refund':
				$s = SalesScenario::financial( $s, $action );
				self::message( $s, 'system', 'Devolución de prueba registrada.' );
				break;
			case 'payment_late':
				$s = SalesScenario::financial( $s, $action );
				self::message( $s, 'system', 'Acuse tardío reconciliado sin cambiar el pago.' );
				break;
			default:
				[ $incoming, $reply, $sender ] = PracticeDesk::apply( $s, $action, $quoteCop );
				break;
		}
		if ( '' !== $text ) {
			$incoming = $text;
		}
		if ( 'allowed' === ( $s['followup'] ?? '' ) && ( ! in_array( $s['stage'], array( 'cart', 'quoted' ), true ) || 'bot' !== $s['owner']
			|| $s['items'] !== $state['items'] || ! empty( $s['store_closed'] ) || isset( $s['desk'] ) ) ) {
			$s['followup'] = 'stopped';
		}
		if ( in_array( $s['stage'], array( 'cart', 'catalog' ), true ) ) {
			$s['freight'] = 0;
			$s['destination'] = '';
		}
		$subtotal = array_sum( array_map( static fn( array $item ): int => $item['price'] * $item['quantity'], $s['items'] ) );
		$s['discount'] = empty( $s['coupon'] ) ? 0 : intdiv( $subtotal, 10 );
		$s['total'] = $subtotal - $s['discount'] + ( $s['freight'] ?? 0 );
		if ( '' !== $incoming ) {
			self::message( $s, 'customer', $incoming );
		}
		if ( '' !== $reply ) {
			if ( 'web' !== $channel ) {
				$s['transport'] = $exchange( $channel, $incoming, $reply, self::transport_id( $channel, $eventId ) );
			}
			self::message( $s, $sender, $reply );
			if ( 'consult_pdf' === $action ) {
				$s['messages'][ array_key_last( $s['messages'] ) ]['routine_id'] = $eventId;
			}
			if ( ! empty( $storeTurn['cards'] ) ) {
				$s['messages'][ array_key_last( $s['messages'] ) ]['cards'] = $storeTurn['cards'];
			}
		}
		return self::describe( $s );
	}

	private static function transport_id( string $channel, string $eventId ): string {
		$hash = hash( 'sha256', $channel . '|' . $eventId );
		return substr( $hash, 0, 8 ) . '-' . substr( $hash, 8, 4 ) . '-4' . substr( $hash, 13, 3 )
			. '-8' . substr( $hash, 17, 3 ) . '-' . substr( $hash, 20, 12 );
	}

	/** Proyección por rol. No entregar el estado interno directamente al navegador. */
	public static function view( array $s, string $role ): array {
		if ( ! in_array( $role, array( 'customer', 'agent', 'supervisor' ), true ) ) {
			throw new InvalidArgumentException( 'Rol inválido.' );
		}
		$out = array_intersect_key( $s, array_flip( array( 'channel', 'stage', 'summary', 'messages', 'actions', 'total', 'order', 'items' ) ) );
		if ( ! empty( $s['store_catalog'] ) ) {
			$out['store_catalog'] = true;
			$out += array_intersect_key( $s, array_flip( array( 'desk', 'method', 'shortfall' ) ) );
		}
		if ( ! empty( $s['account'] ) ) {
			$out += array_intersect_key( $s, array_flip( array( 'account', 'coupon', 'discount', 'freight', 'destination' ) ) );
		}
		$out['actions'] = array_values( array_filter( $s['actions'], static fn( array $a ): bool => $a['role'] === $role ) );
		if ( 'customer' === $role ) {
			$out['messages'] = array_values( array_filter( $s['messages'], static fn( array $m ): bool => in_array( $m['from'], array( 'customer', 'agent', 'bot' ), true ) ) );
		}
		if ( 'supervisor' === $role ) {
			$out['effects'] = $s['effects'];
			$out['transport'] = $s['transport'];
			$out['owner'] = $s['owner'];
			$out['ledger'] = $s['ledger'];
			$out['confirmations'] = $s['confirmations'];
			$out['payment'] = $s['payment'];
			$out['refunds'] = $s['refunds'] ?? 0;
		}
		return $out;
	}

	private static function message( array &$s, string $from, string $text ): void {
		$s['messages'][] = array( 'from' => $from, 'text' => $text );
	}

	private static function cop( int $amount ): string {
		return '$' . number_format( $amount, 0, ',', '.' );
	}

	private static function describe( array $s ): array {
		$defs = array(
			'member' => array( 'Comprar con cuenta verificada', 'customer' ),
			'guest' => array( 'Comprar como invitada', 'customer' ),
			'wa_consent' => array( 'Sí, autorizo', 'customer' ),
			'wa_recipient' => array( 'Recibe Laura Demo', 'customer' ),
			'wa_review' => array( 'Confirmo el pedido', 'customer' ),
			'wa_correct' => array( 'Cambiar dirección', 'customer' ),
			'coupon' => array( 'Aplicar cupón DEMO10', 'customer' ),
			'change_qty' => array( 'Cambiar a dos protectores', 'customer' ),
			'remove_second' => array( 'Quitar la espuma', 'customer' ),
			'wa_consumer' => array( 'Aceptar consumidor final', 'customer' ),
			'saved_address' => array( 'Usar dirección guardada · Bogotá', 'customer' ),
			'new_address' => array( 'Usar datos de prueba · Medellín', 'customer' ),
			'wompi' => array( 'Abrir Wompi de prueba', 'customer' ),
			'wompi_approved' => array( 'Simular pago aprobado en Wompi', 'supervisor' ),
			'dispatch' => array( 'Registrar guía y avisar', 'supervisor' ),
			'received' => array( 'Ya recibí mi pedido', 'customer' ),
			'missing' => array( 'Mi pedido no llegó', 'customer' ),
			'change_order' => array( 'Solicitar cambio de pedido', 'customer' ),
			'product' => array( 'Consultar productos y precios', 'customer' ),
			'add' => array( 'Agregar protector', 'customer' ),
			'add_second' => array( 'Agregar espuma', 'customer' ),
			'add_proposed' => array( 'Agregar al carrito', 'customer' ),
			'recommend' => array( 'Recomiéndame uno', 'customer' ),
			'first_option' => array( 'Ver la primera opción', 'customer' ),
			'second_option' => array( 'Ver la segunda opción', 'customer' ),
			'alternative' => array( 'Ver otra opción', 'customer' ),
			'quote' => array( 'Cotizar carrito', 'customer' ),
			'confirm' => array( 'Confirmar cotización', 'customer' ),
			'pay' => array( 'Pagar en entorno local', 'customer' ),
			'shipping' => array( 'Consultar envío', 'customer' ),
			'tracking' => array( 'Consultar estado del pedido', 'customer' ),
			'human' => array( 'Solicitar asesora', 'customer' ),
			'take' => array( 'Tomar conversación', 'agent' ),
			'reply' => array( 'Responder como asesora', 'agent' ),
			'note' => array( 'Agregar nota privada', 'agent' ),
			'resume' => array( 'Reanudar bot', 'agent' ),
			'deliver' => array( 'Confirmar entrega', 'supervisor' ),
			'price_change' => array( 'Cambiar precio', 'supervisor' ),
			'stock_error' => array( 'Agotar espuma', 'supervisor' ),
			'payment_reject' => array( 'Simular rechazo de pago', 'supervisor' ),
			'payment_duplicate' => array( 'Duplicar acuse aprobado', 'supervisor' ),
			'payment_late' => array( 'Recibir acuse tardío', 'supervisor' ),
			'refund' => array( 'Simular devolución total', 'supervisor' ),
			'receipts_reverse' => array( 'Invertir acuses', 'supervisor' ),
			'reset' => array( 'Reiniciar historia', 'supervisor' ),
			'meta_rate_limit' => array( 'Límite de envíos (429)', 'supervisor' ),
			'meta_rejected' => array( 'Rechazo (400)', 'supervisor' ),
			'meta_timeout' => array( 'Conexión interrumpida', 'supervisor' ),
			'meta_server_error' => array( 'Servicio no disponible (503)', 'supervisor' ),
		);
		$stage = $s['stage'];
		$guided = ! empty( $s['account'] );
		$wa = $guided && 'whatsapp' === $s['channel'];
		if ( 'wa_saved' === $stage ) {
			$defs['saved_address'][0] = 'Usar guardada · Bogotá';
			$defs['new_address'][0] = 'Otra dirección';
		}
		$ids = array();
		if ( 'bot' === $s['owner'] ) {
			if ( $wa ) {
				$ids = match ( $stage ) {
					'wa_permission' => array( 'wa_consent' ),
					'wa_consumer' => array( 'wa_consumer' ),
					'wa_saved' => array( 'saved_address', 'new_address' ),
					'wa_name' => array( 'wa_recipient' ),
					'wa_delivery' => array( 'new_address' ),
					'wa_summary' => array( 'wa_review', 'wa_correct' ),
					default => array(),
				};
			}
			if ( ! $guided && in_array( $stage, array( 'browse', 'catalog', 'cart', 'quoted' ), true ) ) {
				$ids[] = 'member';
				$ids[] = 'guest';
			}
			if ( 'browse' === $stage ) {
				$ids[] = 'product';
			}
			$quantities = array_column( $s['items'], 'quantity', 'sku' );
			if ( isset( $s['store_focus'] ) && in_array( $stage, array( 'browse', 'catalog', 'cart', 'quoted' ), true ) ) {
				$ids[] = isset( $s['store_offer'] ) ? 'alternative' : 'recommend';
				if ( count( $s['store_focus']['shown'] ?? array() ) > 1 ) {
					$ids[] = 'first_option';
					$ids[] = 'second_option';
				}
			}
			if ( isset( $s['proposal'] ) && in_array( $stage, array( 'browse', 'catalog', 'cart', 'quoted' ), true ) ) {
				array_unshift( $ids, 'add_proposed' );
			}
			if ( in_array( $stage, array( 'browse', 'catalog', 'cart' ), true ) ) {
				if ( ! isset( $quantities['protector'] ) ) {
					$ids[] = 'add';
				}
				if ( $s['stock'] > 0 && ! isset( $quantities['espuma'] ) ) {
					$ids[] = 'add_second';
				}
			}
			if ( 'cart' === $stage ) {
				$ids[] = 'quote';
			}
			if ( 'quoted' === $stage ) {
				$ids[] = 'confirm';
			}
			if ( $guided && in_array( $stage, array( 'cart', 'quoted', 'address', $wa ? 'wa_summary' : 'checkout' ), true ) ) {
				if ( empty( $s['coupon'] ) ) {
					$ids[] = 'coupon';
				}
				if ( 1 === ( $quantities['protector'] ?? 0 ) ) {
					$ids[] = 'change_qty';
				}
				if ( isset( $quantities['espuma'] ) && count( $s['items'] ) > 1 ) {
					$ids[] = 'remove_second';
				}
			}
			if ( 'address' === $stage ) {
				array_unshift( $ids, 'new_address' );
				if ( 'member' === $s['account'] ) {
					array_unshift( $ids, 'saved_address' );
				}
			}
			if ( $guided && in_array( $stage, array( 'checkout', 'payment_failed' ), true ) ) {
				array_unshift( $ids, 'wompi' );
			}
			if ( ! $guided && in_array( $stage, array( 'confirmed', 'payment_failed' ), true ) ) {
				$ids[] = 'pay';
			}
			if ( 'payment_pending' === $stage ) {
				$ids[] = 'wompi_approved';
				$ids[] = 'payment_reject';
			}
			if ( 'paid' === $stage ) {
				$ids[] = $guided ? 'dispatch' : 'shipping';
			}
			if ( $guided && 'shipped' === $stage ) {
				$ids[] = 'received';
				$ids[] = 'missing';
			}
			if ( $guided && in_array( $stage, array( 'paid', 'shipped', 'payment_pending' ), true ) ) {
				$ids[] = 'change_order';
			}
			if ( in_array( $stage, array( 'paid', 'shipped', 'delivered' ), true ) ) {
				$ids[] = 'tracking';
			}
			if ( 'browse' !== $stage ) {
				$ids[] = 'product';
			}
			$ids[] = 'human';
		} elseif ( 'waiting' === $s['owner'] ) {
			$ids[] = 'take';
		} else {
			$ids[] = 'reply';
			$ids[] = 'note';
			$ids[] = 'resume';
		}
		if ( in_array( $stage, array( 'cart', 'quoted', 'address', $wa ? 'wa_summary' : 'checkout', 'confirmed' ), true ) || ( ! $guided && 'payment_failed' === $stage ) ) {
			if ( in_array( 'protector', array_column( $s['items'], 'sku' ), true ) ) {
				$ids[] = 'price_change';
			}
			if ( in_array( 'espuma', array_column( $s['items'], 'sku' ), true ) && $s['stock'] > 0 ) {
				$ids[] = 'stock_error';
			}
		}
		if ( 'confirmed' === $stage ) {
			$ids[] = 'payment_reject';
		}
		if ( ! $guided && 'shipped' === $stage ) {
			$ids[] = 'deliver';
		}
		if ( 'approved' === $s['payment'] ) {
			$ids[] = 'refund';
			$ids[] = 'payment_duplicate';
			$ids[] = 'payment_late';
		}
		if ( 'rejected' === $s['payment'] ) {
			$ids[] = 'payment_late';
		}
		if ( 'web' !== $s['channel'] ) {
			if ( 'accepted' === ( $s['transport']['status'] ?? '' ) ) {
				$ids[] = 'receipts_reverse';
			}
			$ids = array_merge( $ids, array_keys( self::FAULTS ) );
		}
		if ( ! empty( $s['store_catalog'] ) ) {
			PracticeDesk::actions( $s, $ids, $defs );
		}
		$ids[] = 'reset';
		$s['actions'] = array_map( static fn( string $id ): array => array( 'id' => $id, 'label' => $defs[ $id ][0], 'role' => $defs[ $id ][1] ), $ids );
		$s['summary'] = array(
			'identity' => 'Elige si ya tienes cuenta o eres nueva.',
			'wa_permission' => 'Autoriza el uso del celular ficticio para este pedido.',
			'wa_consumer' => 'Acepta la factura de consumidor final o solicita una asesora.',
			'wa_saved' => 'Elige la dirección guardada o proporciona otra dirección ficticia.',
			'wa_name' => 'Indica quién recibe el pedido de prueba.',
			'wa_delivery' => 'Indica la ciudad y dirección ficticias de entrega.',
			'wa_summary' => 'Revisa la entrega y el total antes de elegir cómo pagar.',
			'address' => $wa ? 'Indica el destino aquí mismo en WhatsApp.' : 'Confirma la entrega en el formulario privado de prueba.',
			'checkout' => 'Revisa el total antes de abrir Wompi.',
			'payment_pending' => 'Falta el aviso de Wompi. Simula el resultado en Supervisión.',
			'browse' => ! empty( $s['store_catalog'] ) ? 'Pregunta por un producto o una marca de BSC.' : 'Explora el catálogo de prueba.',
			'catalog' => 'Selecciona un producto.',
			'cart' => 'Revisa el carrito y solicita una cotización.', 'quoted' => 'La clienta debe aprobar la cotización.',
			'confirmed' => 'Cotización aprobada, pendiente de pago.', 'payment_failed' => 'Pago rechazado. Se puede reintentar.',
			'refunded' => 'Pago devuelto en el entorno local.',
			'paid' => 'Pago aprobado en el entorno local.', 'shipped' => 'Envío ficticio en camino.',
			'delivered' => 'Historia de compra completada.',
		)[ $stage ];
		if ( $guided && 'paid' === $stage ) {
			$s['summary'] = 'Pago recibido. En Supervisión puedes registrar la guía de envío.';
		} elseif ( $guided && 'shipped' === $stage ) {
			$s['summary'] = 'En camino. La clienta puede confirmar la entrega o reportar un problema.';
		}
		if ( isset( $s['offered'] ) && in_array( $s['offered'], $ids, true ) ) {
			$s['summary'] = 'Responde «sí» para agregar el producto o pregunta por otra opción.';
		}
		if ( isset( $s['store_bundle'] ) ) {
			$s['summary'] = 'Responde «sí» para agregar todos los productos de la propuesta.';
		} elseif ( ! empty( $s['store_closed'] ) ) {
			$s['summary'] = 'La compra quedó en pausa. Puedes volver a escribir cuando quieras.';
		} elseif ( ! empty( $s['store_focus']['shown'] ) && ! isset( $s['store_offer'] ) ) {
			$s['summary'] = 'Elige una opción o pide una recomendación.';
		} elseif ( isset( $s['store_discovery'] ) ) {
			$s['summary'] = 'overview' === $s['store_discovery'] ? 'Cuéntame qué te gustaría comprar o si buscas un regalo.' : 'Indica un presupuesto o pide otras opciones.';
		}
		if ( ! empty( $s['store_catalog'] ) ) {
			$s['summary'] = PracticeDesk::summary( $s ) ?? $s['summary'];
		}
		if ( 'waiting' === $s['owner'] ) {
			$s['summary'] = 'Una asesora debe tomar esta conversación. El bot está en pausa.';
		} elseif ( 'agent' === $s['owner'] ) {
			$s['summary'] = 'La asesora tiene el chat. Reanuda el bot para seguir comprando.';
		}
		return $s;
	}
}
