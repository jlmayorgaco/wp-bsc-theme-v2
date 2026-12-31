<?php
/** Compra dentro del hilo. El modelo nunca recibe los datos ni decide el cobro. */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Loyalty\ChatRedemption;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use Closure;
use RuntimeException;
use SensitiveParameter;

/** Guarda referencias a mensajes cifrados, nunca una segunda copia de la dirección. */
final class WhatsAppCheckout {
	public const PREFIX = 'Entrega WA · ';
	public const START = '¿Me autorizas a usar este celular y tus datos para la entrega y la factura? Si no hay dirección de facturación guardada, usaré la de entrega para esta compra. Puedes pedir una asesora. No envíes cédula, tarjetas ni claves.';
	public const REVIEW = 'Dejé tu selección lista para que una asesora revise contigo los datos de facturación. No envíes aquí tu cédula, tarjetas ni claves. Aún no se ha generado ningún cobro.';
	public const CONSUMER = 'Podemos facturar esta compra como consumidor final. Si estás de acuerdo, escribe «acepto consumidor final». Para una factura a tu nombre, pide una asesora. No envíes tu documento por aquí.';
	public const SAVED = '¿Quieres usar el destinatario y la dirección de envío de tu cuenta? Escribe «usar guardada» o «otra dirección».';

	private const QUESTIONS = array(
		'name'    => '¿Cuál es el nombre y apellido de quien recibe? Si quieres, envíame también ciudad y dirección, cada dato en una línea.',
		'city'    => '¿A qué ciudad lo enviamos? Si puedes, incluye el departamento.',
		'address' => '¿En qué dirección lo entregamos? Incluye el apartamento o una referencia si hace falta.',
		'email'   => '¿A qué correo te enviamos el comprobante?',
	);

	public static function start( Conversation $thread, Cart $cart, int $now, string $buyer, bool $consumer = false ): string {
		return self::marker( array(
			'id' => $cart->id, 'v' => $cart->version, 'g' => $thread->generation,
			'at' => $now, 'step' => 'consent', 'refs' => array(), 'tries' => 0, 'buyer' => $buyer,
			'consumer' => $consumer,
		) );
	}

	private static function marker( array $state ): string {
		return self::PREFIX . json_encode( $state, JSON_THROW_ON_ERROR );
	}

	/** Solo un evento interno inmediatamente seguido por nuestra pregunta puede abrir un paso. */
	public static function pending( array $history ): ?array {
		$state = null;
		$prompt = null;
		$inputs = array();
		foreach ( $history as $message ) {
			if ( 'system' === $message->author && 'event' === $message->kind && str_starts_with( $message->body, self::PREFIX ) ) {
				$state = json_decode( substr( $message->body, strlen( self::PREFIX ) ), true, 8, JSON_THROW_ON_ERROR );
				$prompt = null;
				$inputs = array();
			} elseif ( null !== $state && 'customer' === $message->author ) {
				$inputs[] = $message;
			} elseif ( null !== $state && 'system' !== $message->author ) {
				if ( null !== $prompt || 'bot' !== $message->author || 'text' !== $message->kind || $inputs ) {
					$state = null;
				} else {
					$prompt = $message;
				}
			}
		}
		return null === $state || ! $inputs ? null : array( $state, $prompt, $inputs );
	}

	/**
	 * Cada presupuesto se calcula de nuevo antes de confirmar. La huella incluye
	 * datos de entrega, identidad, artículos, descuento, moneda y envío.
	 *
	 * @param list<Message> $history Mensajes en orden ascendente.
	 * @param Closure $price fn(array):array. Devuelve el resumen y su huella privada.
	 * @param Closure $place fn(array,array):int. Reserva y vincula el pedido.
	 * @param ChatRedemption|null $points VT11: canje de Bubble Points en la revisión. Sin él, «usar N puntos» no hace nada nuevo.
	 */
	public static function advance( Conversation $thread, Cart $cart, array $history, int $now, string $buyer, bool $needs_email, Closure $price, Closure $place, #[SensitiveParameter] array $saved = array(), ?ChatRedemption $points = null ): array {
		[ $state, $prompt, $inputs ] = self::pending( $history ) ?? throw new RuntimeException( 'missing_checkout' );
		if ( ! hash_equals( $state['buyer'], $buyer ) || $thread->id !== $cart->thread_id || $thread->generation !== $state['g'] || $cart->id !== $state['id'] ||
			$cart->version !== $state['v'] || $now < $state['at'] || $now - $state['at'] > 1800 ||
			! $prompt || ! in_array( $prompt->delivery, array( Delivery::Sent, Delivery::Delivered, Delivery::Read ), true ) ) {
			return array( 'review' => true );
		}
		$by_id = array();
		foreach ( $history as $message ) {
			if ( 'customer' === $message->author && 'text' === $message->kind && Delivery::Received === $message->delivery ) {
				$by_id[ $message->sequence_no ] = trim( $message->body );
			}
		}
		$fields = ! empty( $state['accepted_consumer'] ) ? array( 'consumer' => true ) : array();
		$profile = $needs_email ? array() : self::profile( $saved );
		foreach ( $state['profile'] ?? array() as $field ) {
			$fields[ $field ] = $profile[ $field ] ?? throw new RuntimeException( 'missing_saved_address' );
		}
		foreach ( $state['refs'] as $field => [ $ref, $line ] ) {
			$lines = self::lines( $by_id[ $ref ] ?? '' );
			$fields[ $field ] = self::value( $field, $lines[ $line ] ?? '' ) ?? throw new RuntimeException( 'missing_checkout_data' );
		}
		// El cupón del canje sale del sistema de puntos, nunca de un texto: un cupón escrito lo reemplaza.
		if ( null !== $points && isset( $state['bp']['code'] ) && ! isset( $fields['coupon'] ) ) {
			$fields['coupon'] = (string) $state['bp']['code'];
		}
		$notice = '';
		$step = $state['step'];
		$confirmed = false;
		$single = 1 === count( $inputs );
		foreach ( $inputs as $message ) {
			$text = $by_id[ $message->sequence_no ] ?? '';
			$plain = self::fold( $text );
			if ( '' === $text || preg_match( '/^no(?: |$)|\b(?:cedula|tarjeta|cvv|clave|contrasena|pin|otp|documento|asesora|humano|cancelar|cancela|detener)\b|(?:\d[ .-]?){7}/', $plain ) ) {
				return array( 'review' => true );
			}
			if ( 'consent' === $step ) {
				if ( ! $single || ! preg_match( '/^(?:si|de acuerdo|acepto|(?:si,? )?(?:te )?autorizo)$/D', $plain ) ) {
					return array( 'review' => true );
				}
				if ( ! empty( $state['consumer'] ) ) {
					return self::ask( $state, 'consumer' );
				}
				return self::ask( $state, $profile ? 'saved' : 'name' );
			}
			if ( 'consumer' === $step ) {
				if ( ! $single || ! $needs_email || 'acepto consumidor final' !== $plain ) {
					return array( 'review' => true );
				}
				$state['accepted_consumer'] = true;
				return self::ask( $state, 'name' );
			}
			if ( 'saved' === $step ) {
				if ( ! $single || ! $profile ) {
					return array( 'review' => true );
				}
				if ( in_array( $plain, array( 'otra', 'otra direccion', 'nueva direccion' ), true ) ) {
					return self::ask( $state, 'name' );
				}
				if ( ! in_array( $plain, array( 'usar guardada', 'usar la guardada', 'usar direccion guardada', 'la guardada' ), true ) ) {
					return self::retry( $state, self::SAVED );
				}
				$fields = $profile;
				$state['profile'] = array_keys( $profile );
				$state['step'] = $step = 'review';
				break;
			}
			if ( $single && preg_match( '/^(?:cambiar|cambia|corregir|corrige) (?:la |el |mi )?(nombre|ciudad|direccion|correo)$/', $plain, $match ) ) {
				$field = array( 'nombre' => 'name', 'ciudad' => 'city', 'direccion' => 'address', 'correo' => 'email' )[ $match[1] ];
				if ( 'email' === $field && ! $needs_email ) {
					return array( 'review' => true );
				}
				unset( $state['refs'][ $field ] );
				self::forget_profile_field( $state, $field );
				return self::ask( $state, $field );
			}
			if ( 'review' === $step ) {
				if ( ! $single ) {
					return array( 'review' => true );
				}
				$wanted = null !== $points ? ChatRedemption::intent( $text ) : null;
				if ( null !== $wanted ) {
					// Un solo canje por pedido. Tras un intento sin respuesta clara se conserva su identificador.
					if ( isset( $state['bp']['code'] ) || ! empty( $state['bp']['tried'] ) ) {
						return self::retry( $state, ChatRedemption::ONE );
					}
					$offer = $points->propose( $wanted, $now );
					if ( ! isset( $offer['offer'] ) ) {
						return self::retry( $state, $offer['text'] );
					}
					$state['bp'] = $offer['offer'];
					$state['tries'] = 0;
					unset( $state['digest'] );
					return array( 'event' => self::marker( $state ), 'text' => $offer['text'] );
				}
				if ( null !== $points && ChatRedemption::accepted( $text ) ) {
					if ( ! isset( $state['bp']['rid'] ) ) {
						return self::retry( $state, 'No hay un canje pendiente. Escribe por ejemplo «usar 1.000 puntos» para ver la propuesta.' );
					}
					$done = $points->accept( $state['bp'], $now );
					if ( 'redeemed' !== $done['status'] ) {
						if ( 'failed' === $done['status'] ) {
							// Sin certeza de que el débito no ocurrió: el mismo identificador se reutiliza o lo revisa una asesora.
							$state['bp']['tried'] = 1;
						} else {
							unset( $state['bp'] );
						}
						return self::retry( $state, $done['text'] );
					}
					$state['bp']['code'] = $done['code'];
					unset( $state['bp']['tried'], $state['refs']['coupon'], $state['digest'] );
					$fields['coupon'] = $done['code'];
					$notice = $done['text'] . "\n";
				} elseif ( 'quitar cupon' === $plain || 'sin cupon' === $plain ) {
					// El cupón canjeado sigue en la cuenta de la clienta según las reglas del programa.
					unset( $state['refs']['coupon'], $fields['coupon'], $state['digest'], $state['bp']['code'] );
				} elseif ( null !== self::value( 'coupon', $text ) ) {
					$fields['coupon'] = self::value( 'coupon', $text );
					$state['refs']['coupon'] = array( $message->sequence_no, 0 );
					unset( $state['digest'], $state['bp']['code'] );
				} elseif ( ! preg_match( '/^(?:si,? )?confirmo (?:(?:el|mi) )?pedido$/D', $plain ) ) {
					return self::retry( $state, 'Si todo está bien, escribe «confirmo el pedido». Para corregir algo, escribe por ejemplo «cambiar dirección». También puedes pedir una asesora.' );
				} else {
					$confirmed = true;
				}
				break;
			}
			foreach ( self::lines( $text ) as $line => $input ) {
				if ( 'review' === $step ) {
					return array( 'review' => true );
				}
				$value = self::value( $step, $input );
				if ( null === $value ) {
					return self::retry( $state, self::QUESTIONS[ $step ] );
				}
				$fields[ $step ] = $value;
				$state['refs'][ $step ] = array( $message->sequence_no, $line );
				$step = self::missing( $fields, $needs_email );
				$state['step'] = $step;
				$state['tries'] = 0;
			}
		}
		if ( 'review' !== $step ) {
			return self::ask( $state, $step );
		}
		$summary = $price( $fields );
		if ( isset( $summary['invalid'] ) ) {
			$error = $summary['invalid'];
			unset( $state['digest'], $state['refs'][ $error ] );
			if ( 'coupon' === $error ) {
				unset( $state['bp']['code'] );
			}
			self::forget_profile_field( $state, $error );
			$state['step'] = 'city' === $error ? 'city' : 'review';
			return self::retry( $state, 'city' === $error ? 'No pude identificar el destino. Escríbeme ciudad y departamento, por ejemplo «Medellín, Antioquia».' : 'No pude aplicar ese cupón. Escribe «cupón» y el código, o «sin cupón» para revisar el total.' );
		}
		if ( $confirmed && isset( $state['digest'] ) && hash_equals( $state['digest'], $summary['digest'] ) ) {
			return array( 'order' => $place( $fields, $summary ) );
		}
		$warning = isset( $state['digest'] ) ? "Algo cambió. Revisa el nuevo resumen antes de confirmar.\n" : '';
		$state['digest'] = $summary['digest'];
		$invoice = ! empty( $state['accepted_consumer'] ) ? "Factura · consumidor final\n" : '';
		return array( 'event' => self::marker( $state ), 'text' => $notice . $warning . $invoice . $summary['text'] . "\n\n¿Todo bien? Escribe «confirmo el pedido» para recibir el enlace de Wompi. También puedes escribir «cambiar dirección» o «cupón» y el código." );
	}

	private static function forget_profile_field( array &$state, string $field ): void {
		$state['profile'] = array_values( array_diff( $state['profile'] ?? array(), array( $field ) ) );
	}

	/** Usar la misma validación para cada dato, venga de la cuenta o del chat. */
	private static function profile( #[SensitiveParameter] array $saved ): array {
		$profile = array();
		foreach ( array( 'name', 'city', 'address' ) as $field ) {
			$value = self::value( $field, $saved[ $field ] ?? '' );
			if ( null === $value ) {
				return array();
			}
			$profile[ $field ] = $value;
		}
		return $profile;
	}

	private static function missing( array $fields, bool $needs_email ): string {
		foreach ( self::QUESTIONS as $key => $_ ) {
			if ( ! isset( $fields[ $key ] ) && ( 'email' !== $key || $needs_email ) ) {
				return $key;
			}
		}
		return 'review';
	}

	private static function lines( #[SensitiveParameter] string $text ): array {
		return array_map( 'trim', preg_split( '/\R+/u', $text ) ?: array( '' ) );
	}

	private static function retry( array $state, string $prompt ): array {
		if ( ++$state['tries'] > 2 ) {
			return array( 'review' => true );
		}
		return array( 'event' => self::marker( $state ), 'text' => $prompt );
	}

	private static function ask( array $state, string $step ): array {
		$state['step'] = $step;
		$state['tries'] = 0;
		unset( $state['digest'] );
		$question = match ( $step ) {
			'consumer' => self::CONSUMER,
			'saved' => self::SAVED,
			default => self::QUESTIONS[ $step ],
		};
		return array( 'event' => self::marker( $state ), 'text' => $question );
	}

	private static function fold( #[SensitiveParameter] string $text ): string {
		return strtr( trim( mb_strtolower( $text ), " \t.,!¡" ), array( 'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u' ) );
	}

	private static function value( string $field, #[SensitiveParameter] string $text ): ?string {
		if ( mb_strlen( $text ) > 150 || preg_match( '/[<>\r\n?¿]|https?:|www\./iu', $text ) ) {
			return null;
		}
		$labels = array( 'name' => 'nombre', 'email' => 'correo', 'city' => 'ciudad', 'address' => 'direcci[oó]n' );
		if ( isset( $labels[ $field ] ) ) {
			$text = (string) preg_replace( '/^' . $labels[ $field ] . '\s*:\s*/iu', '', $text );
		}
		if ( 'email' === $field ) {
			return filter_var( $text, FILTER_VALIDATE_EMAIL ) ? $text : null;
		}
		if ( 'coupon' === $field ) {
			return preg_match( '/^(?:aplica )?(?:el )?cup[oó]n[ :]+([a-z0-9_-]{2,40})$/iuD', $text, $match ) ? $match[1] : null;
		}
		$text = trim( (string) preg_replace( '/^(?:me llamo|a nombre de|recibe|mi nombre es|vivo en|la direcci[oó]n es|mi direcci[oó]n es|env[ií]alo a|soy de|soy)\s+/iu', '', $text ) );
		if ( preg_match( '/\b(?:confirmo|quiero|agrega|cambiar|quita|comprar|pedido|cupon|pagar|no|gracias|tengo|necesito|dame|si|dale)\b/u', self::fold( $text ) ) ) {
			return null;
		}
		$pattern = match ( $field ) {
			'name' => "/^\\p{L}[\\p{L}'-]+(?: +\\p{L}[\\p{L}'-]*){1,6}$/uD",
			'city' => '/^\p{L}[\p{L} .,-]{2,75}$/uD',
			'address' => '/^(?=.{7,150}$)(?=.*\p{L})(?=.*\d)[\p{L}0-9 #.,º°ª\/\-]+$/uD',
			default => throw new RuntimeException( 'invalid_field' ),
		};
		return preg_match( $pattern, $text ) ? $text : null;
	}
}
