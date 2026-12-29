<?php
/**
 * Política de salida de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Ports\ChannelCapabilities;
use BSC\Chat\Ports\ChannelPolicy as ChannelPolicyPort;
use BSC\Chat\Ports\Clock;

/** Evalúa políticas versionadas por canal y cuenta. */
final readonly class ChannelPolicy implements ChannelPolicyPort, ChannelCapabilities {
	/** Mayor ampliación de la etiqueta de agente humano que admite Meta: siete días. */
	private const HUMAN_AGENT_MAX = 604800;

	/** Plazo de la única respuesta privada a un comentario: siete días. */
	private const PRIVATE_REPLY_SECONDS = 604800;

	/** CAN06: formatos que la matriz de capacidades evalúa, en el orden en que se muestran. */
	public const FORMATS = array( 'text', 'buttons', 'numbered_text', 'list', 'card', 'template', 'image_out', 'audio_out', 'document_out', 'voice_in', 'image_in' );

	/** CAN06: formatos de salida que dependen del permiso y de la ventana. */
	private const SEND_FORMATS = array( 'text', 'buttons', 'numbered_text', 'card', 'template' );

	/** CAN06: a qué se degrada cada formato, en orden. Nunca se pierde el sentido: el último escalón es el texto. */
	private const DEGRADE = array(
		'buttons'       => array( 'numbered_text', 'text' ),
		'list'          => array( 'numbered_text', 'text' ),
		'card'          => array( 'text' ),
		'numbered_text' => array( 'text' ),
	);

	/** Retención de un medio de WhatsApp en los servidores de Meta: 30 días. */
	private const WA_MEDIA_SECONDS = 2592000;

	/**
	 * CAN06: capacidades de cada canal en la política `v1` (límites de Meta; pueden cambiar). Un formato con `reason` no se admite.
	 * `not_sent_by_bsc`: Meta lo permite, pero BSC aún no lo envía. `not_in_channel`: el canal no lo ofrece.
	 *
	 * @var array<string,array<string,array{reason?:string,limits?:array<string,int>}>>
	 */
	private const CATALOG = array(
		'whatsapp'  => array(
			'text'          => array( 'limits' => array( 'max_chars' => 4096 ) ),
			'buttons'       => array( 'limits' => array( 'max_items' => 3, 'title_chars' => 20, 'body_chars' => 1024 ) ),
			'numbered_text' => array( 'limits' => array( 'max_chars' => 4096 ) ),
			'list'          => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_items' => 10, 'title_chars' => 24 ) ),
			'card'          => array( 'limits' => array( 'body_chars' => 1024 ) ),
			'template'      => array(),
			'image_out'     => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_bytes' => 5242880 ) ),
			'audio_out'     => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_bytes' => 16777216 ) ),
			'document_out'  => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_bytes' => 104857600 ) ),
			'voice_in'      => array( 'limits' => array( 'max_bytes' => 16777216, 'retention_seconds' => self::WA_MEDIA_SECONDS ) ),
			'image_in'      => array( 'limits' => array( 'max_bytes' => 5242880, 'retention_seconds' => self::WA_MEDIA_SECONDS ) ),
		),
		'instagram' => array(
			'text'          => array( 'limits' => array( 'max_bytes' => 1000 ) ),
			'buttons'       => array( 'limits' => array( 'max_items' => 3, 'title_chars' => 20 ) ),
			'numbered_text' => array( 'limits' => array( 'max_bytes' => 1000 ) ),
			'list'          => array( 'reason' => 'not_in_channel' ),
			'card'          => array( 'limits' => array( 'title_chars' => 80 ) ),
			'template'      => array( 'reason' => 'not_in_channel' ),
			'image_out'     => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_bytes' => 8388608 ) ),
			'audio_out'     => array( 'reason' => 'not_sent_by_bsc', 'limits' => array( 'max_bytes' => 26214400 ) ),
			'document_out'  => array( 'reason' => 'not_in_channel' ),
			'voice_in'      => array( 'reason' => 'not_retained' ),
			'image_in'      => array( 'reason' => 'not_retained' ),
		),
		'web'       => array(
			'text'          => array( 'limits' => array( 'max_chars' => 2000 ) ),
			'buttons'       => array( 'limits' => array( 'max_items' => 3, 'title_chars' => 20 ) ),
			'numbered_text' => array( 'limits' => array( 'max_chars' => 2000 ) ),
			'list'          => array( 'reason' => 'not_sent_by_bsc' ),
			'card'          => array(),
			'template'      => array( 'reason' => 'not_in_channel' ),
			'image_out'     => array( 'reason' => 'not_in_channel' ),
			'audio_out'     => array( 'reason' => 'not_in_channel' ),
			'document_out'  => array( 'reason' => 'not_in_channel' ),
			'voice_in'      => array( 'reason' => 'not_in_channel' ),
			'image_in'      => array( 'reason' => 'not_in_channel' ),
		),
	);

	/**
	 * CAN06: motivos cerrados con su texto en español para la asesora.
	 *
	 * @var array<string,string>
	 */
	private const REASONS = array(
		'unknown_policy'       => 'Esta cuenta no tiene una política de canal vigente: no se envía nada hasta que una persona la revise.',
		'permission_missing'   => 'Falta el permiso de salida de esta persona: no se envía ni el texto alternativo.',
		'session_expired'      => 'La visitante ya no tiene la sesión abierta: no recibiría la respuesta.',
		'window_closed'        => 'La ventana de 24 horas está cerrada: solo se admiten plantillas aprobadas.',
		'window_unknown'       => 'No se pudo verificar la ventana de respuesta: por seguridad no se envía texto libre.',
		'template_not_approved' => 'No hay plantilla aprobada para esta cuenta o finalidad.',
		'product_not_eligible' => 'El producto no se puede ofrecer ahora (agotado o no elegible): se envía solo el texto, sin botón de compra.',
		'account_lacks'        => 'Esta cuenta no tiene habilitado este formato.',
		'not_in_channel'       => 'Este canal no ofrece este formato.',
		'not_sent_by_bsc'      => 'Meta lo permite, pero BSC todavía no lo envía desde la bandeja: se usa texto.',
		'not_retained'         => 'El canal entrega este adjunto como un enlace temporal que BSC no abre ni conserva: una asesora debe verlo en la app del canal.',
		'file_expired'         => 'El archivo ya caducó en el canal y no se puede leer: pide a la clienta que lo envíe de nuevo.',
		'file_too_large'       => 'El archivo supera el tamaño que el canal permite leer.',
		'channel_limit'        => 'El mensaje no cabe en los límites del formato del canal: se envía como texto.',
		'full_identifier'      => 'No se envían números completos de tarjeta, cuenta o documento en una conversación de pago.',
	);
	/**
	 * Recibe el reloj y las reglas de las cuentas autorizadas.
	 *
	 * @param Clock                                                                                                        $clock Reloj de evaluación.
	 * @param array<string,array<array-key,array{version:string,window_seconds:int,templates:array<string,list<string>>}>> $policies Políticas aprobadas por canal y cuenta.
	 */
	public function __construct( private Clock $clock, private array $policies ) {}

	/** Solo WhatsApp admite adjuntos en este cálculo. El permiso de respuesta se verifica aparte. */
	public static function opens_window( string $channel, string $kind ): bool {
		return 'message.text' === $kind || ( 'whatsapp' === $channel && in_array( $kind, array( 'message.image', 'message.audio' ), true ) );
	}

	/**
	 * Decide justo antes del envío. Los hechos y permisos deben proceder del servidor.
	 *
	 * @param string                                                                                        $channel Canal de salida.
	 * @param string                                                                                        $account Cuenta empresarial.
	 * @param string                                                                                        $sender Destinatario opaco.
	 * @param string                                                                                        $purpose Finalidad de la comunicación.
	 * @param string|null                                                                                   $template Nombre exacto de plantilla, si se solicita.
	 * @param array{channel:string,account:string,sender:string,purpose:string,granted:bool}                $grant Permiso por finalidad.
	 * @param list<array{event:\BSC\Chat\Application\Data\InboundEvent,kind:string,echo:bool,private:bool}> $events Hechos recibidos.
	 * @return array{allowed:bool,reason:string,version:?string,suggest_review:bool} Decisión sin contenido privado.
	 */
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		$deny   = static fn( string $reason, ?string $version = null ): array => array(
			'allowed'        => false,
			'reason'         => $reason,
			'version'        => $version,
			'suggest_review' => true,
		);
		$policy = $this->policies[ $channel ][ $account ] ?? null;
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) || ! is_array( $policy )
			|| 'v1' !== ( $policy['version'] ?? null ) || ! is_int( $policy['window_seconds'] ?? null )
			|| $policy['window_seconds'] <= 0 || ! is_array( $policy['templates'] ?? null ) ) {
			return $deny( 'unknown_policy' );
		}
		$version = $policy['version'];
		if ( '' === $account || '' === $sender || ! in_array( $purpose, array( 'service', 'order', 'marketing' ), true )
			|| ( $grant['channel'] ?? null ) !== $channel || ( $grant['account'] ?? null ) !== $account
			|| ( $grant['sender'] ?? null ) !== $sender || ( $grant['purpose'] ?? null ) !== $purpose || true !== ( $grant['granted'] ?? null ) ) {
			return $deny( 'permission_missing', $version );
		}
		if ( null !== $template ) {
			$approved = $policy['templates'][ $purpose ] ?? array();
			if ( 'whatsapp' !== $channel || '' === $template || ! is_array( $approved ) || ! in_array( $template, $approved, true ) ) {
				return $deny( 'template_not_approved', $version );
			}
			return array(
				'allowed'        => true,
				'reason'         => 'template_approved',
				'version'        => $version,
				'suggest_review' => false,
			);
		}
		$now     = $this->clock->now();
		$last    = null;
		$comment = null;
		foreach ( $events as $entry ) {
			$event = $entry['event'] ?? null;
			$kind  = $entry['kind'] ?? null;
			if ( ! $event instanceof InboundEvent || ! is_string( $kind ) || ( 'comment' !== $kind && ! self::opens_window( $channel, $kind ) )
				|| false !== ( $entry['echo'] ?? null ) || true !== ( $entry['private'] ?? null )
				|| $channel !== $event->channel || $account !== $event->account || $sender !== $event->sender
				|| $event->occurred_at > $now ) {
				continue;
			}
			if ( 'comment' === $entry['kind'] ) {
				// CAN02: un comentario no abre la ventana de mensajes; solo habilita una respuesta privada, y solo en Instagram.
				if ( 'instagram' === $channel && ( null === $comment || $event->occurred_at > $comment ) ) {
					$comment = $event->occurred_at;
				}
				continue;
			}
			if ( null === $last || $event->occurred_at > $last ) {
				$last = $event->occurred_at;
			}
		}
		if ( null === $last || $now->getTimestamp() - $last->getTimestamp() >= $policy['window_seconds'] ) {
			// CAN02: solo una persona, solo Instagram y solo con la opción encendida pasan de las 24 h (hasta 7 días, nunca más).
			if ( 'instagram' === $channel && 'service' === $purpose && true === ( $grant['human'] ?? null ) ) {
				$extended = $policy['human_agent_seconds'] ?? 0;
				if ( null !== $last && is_int( $extended ) && $extended > 0 && $extended <= self::HUMAN_AGENT_MAX && $now->getTimestamp() - $last->getTimestamp() < $extended ) {
					return array(
						'allowed'        => true,
						'reason'         => 'human_agent',
						'version'        => $version,
						'suggest_review' => false,
					);
				}
				if ( null !== $comment && $now->getTimestamp() - $comment->getTimestamp() < self::PRIVATE_REPLY_SECONDS ) {
					return array(
						'allowed'        => true,
						'reason'         => 'private_reply',
						'version'        => $version,
						'suggest_review' => false,
					);
				}
			}
			return $deny( 'window_closed', $version );
		}
		return array(
			'allowed'        => true,
			'reason'         => 'window_open',
			'version'        => $version,
			'suggest_review' => false,
		);
	}

	/**
	 * Duración de la ventana de la política vigente, sin evaluar permisos ni hechos.
	 *
	 * @param string $channel Canal de salida.
	 * @param string $account Cuenta empresarial.
	 * @return int|null Segundos de ventana, o null si no hay política vigente.
	 */
	public function window_seconds( string $channel, string $account ): ?int {
		$policy = $this->policies[ $channel ][ $account ] ?? null;
		if ( ! is_array( $policy ) || 'v1' !== ( $policy['version'] ?? null ) || ! is_int( $policy['window_seconds'] ?? null ) || $policy['window_seconds'] <= 0 ) {
			return null;
		}
		return $policy['window_seconds'];
	}

	/**
	 * CAN06: matriz de capacidades de una cuenta, la única fuente de lo que cada canal admite.
	 *
	 * La bandeja, el compositor, la entrega y los tratamientos de adjuntos leen esta matriz; nadie más decide qué formatos hay.
	 * Los hechos de la conversación llegan ya calculados por el servidor: `$window` es el estado de `WindowStatus`
	 * (`open`, `closing`, `closed`, `unknown` o `none` para la web) y `$context` trae `granted` (permiso de salida), `payment`,
	 * `product_eligible` (null si no hay producto en juego) y `templates` (plantillas aprobadas, solo si se quiere afinar).
	 *
	 * Cada formato trae `allowed`, el motivo en código y en español cuando no se admite, a qué se degrada y sus límites.
	 * Los límites son los de Meta en la versión `v1` de la política y pueden cambiar: revisar al conectar la cuenta.
	 *
	 * @param string                                                                                                 $channel Canal.
	 * @param string                                                                                                 $account Cuenta empresarial.
	 * @param string                                                                                                 $window Estado de la ventana.
	 * @param array{granted?:bool,payment?:bool,product_eligible?:?bool,human?:bool,private_reply?:bool}              $context Hechos del hilo.
	 * @return array{version:?string,channel:string,account_known:bool,outbound:bool,review:bool,window:string,reason:?string,formats:array<string,array{allowed:bool,reason:?string,text:?string,degrade_to:?string,limits:array<string,int>}>}
	 */
	public function capabilities( string $channel, string $account, string $window = 'open', array $context = array() ): array {
		$window  = in_array( $window, array( 'open', 'closing', 'closed', 'unknown', 'none' ), true ) ? $window : 'unknown';
		$catalog = self::CATALOG[ $channel ] ?? null;
		$policy  = $this->policies[ $channel ][ $account ] ?? null;
		$web     = 'web' === $channel;
		$version = $web ? 'web1' : ( is_array( $policy ) && 'v1' === ( $policy['version'] ?? null ) ? 'v1' : null );
		$known   = null !== $catalog && null !== $version && '' !== $account && ( $web || is_array( $policy ) );
		$granted = true === ( $context['granted'] ?? true );
		// Una ventana cerrada solo se abre con la etiqueta de agente humano o la respuesta privada, que la entrega ya decidió.
		$open      = in_array( $window, array( 'open', 'closing', 'none' ), true ) || true === ( $context['human'] ?? false ) || true === ( $context['private_reply'] ?? false );
		$templates = ! $web && is_array( $policy ) && is_array( $policy['templates'] ?? null ) ? array_filter( $policy['templates'] ) : array();
		$blocked   = null;
		if ( ! $known ) {
			$blocked = 'unknown_policy';
		} elseif ( ! $granted ) {
			$blocked = $web ? 'session_expired' : 'permission_missing';
		}
		$formats = array();
		foreach ( self::FORMATS as $format ) {
			$spec   = $catalog[ $format ] ?? array( 'reason' => 'not_in_channel' );
			$reason = $spec['reason'] ?? null;
			$limits = $spec['limits'] ?? array();
			if ( null === $reason && ! $known ) {
				$reason = $blocked;
			} elseif ( null === $reason && false === ( is_array( $policy ) ? ( $policy['capabilities'][ $format ] ?? true ) : true ) ) {
				$reason = 'account_lacks';
			} elseif ( null === $reason && in_array( $format, self::SEND_FORMATS, true ) ) {
				if ( null !== $blocked ) {
					$reason = $blocked;
				} elseif ( 'template' === $format ) {
					$reason = array() === $templates ? 'template_not_approved' : null;
				} elseif ( ! $open ) {
					$reason = 'unknown' === $window ? 'window_unknown' : 'window_closed';
				} elseif ( 'card' === $format && false === ( $context['product_eligible'] ?? null ) ) {
					$reason = 'product_not_eligible';
				}
			} elseif ( null === $reason && null !== $blocked && 'voice_in' !== $format && 'image_in' !== $format ) {
				$reason = $blocked;
			}
			$formats[ $format ] = array(
				'allowed'    => null === $reason,
				'reason'     => $reason,
				'text'       => null === $reason ? null : self::reason_text( $reason ),
				'degrade_to' => null,
				'limits'     => $limits,
			);
		}
		foreach ( $formats as $format => $entry ) {
			if ( ! $entry['allowed'] ) {
				$formats[ $format ]['degrade_to'] = self::first_allowed( $format, $formats );
			}
		}
		$outbound = $formats['text']['allowed'] || $formats['template']['allowed'];
		return array(
			'version'       => $version,
			'channel'       => $channel,
			'account_known' => $known,
			'outbound'      => $outbound,
			'review'        => ! $outbound,
			'window'        => $window,
			'reason'        => $outbound ? null : ( $formats['text']['reason'] ?? 'unknown_policy' ),
			'formats'       => $formats,
		);
	}

	/**
	 * Resuelve un formato pedido contra una matriz: nativo, degradado o bloqueado con su motivo en español.
	 *
	 * Un formato degradado nunca cambia su sentido: los botones pasan a una lista numerada y la tarjeta a texto con enlace. Si
	 * ni el texto sale, el resultado es `blocked` con `review` verdadero: hay que dejarlo a una persona, sin enviar nada.
	 *
	 * @param string              $format Formato pedido.
	 * @param array<string,mixed> $matrix Resultado de `capabilities`.
	 * @return array{mode:string,format:?string,requested:string,reason:?string,text:?string,review:bool}
	 */
	public static function resolve( string $format, array $matrix ): array {
		$formats = is_array( $matrix['formats'] ?? null ) ? $matrix['formats'] : array();
		$entry   = $formats[ $format ] ?? null;
		$result  = static fn( string $mode, ?string $to, ?string $reason, bool $review ): array => array(
			'mode'      => $mode,
			'format'    => $to,
			'requested' => $format,
			'reason'    => $reason,
			'text'      => null === $reason ? null : self::reason_text( $reason ),
			'review'    => $review,
		);
		if ( ! is_array( $entry ) ) {
			return $result( 'blocked', null, 'not_in_channel', true );
		}
		if ( true === $entry['allowed'] ) {
			return $result( 'native', $format, null, false );
		}
		$to = $entry['degrade_to'] ?? null;
		if ( is_string( $to ) && true === ( $formats[ $to ]['allowed'] ?? false ) ) {
			return $result( 'degraded', $to, is_string( $entry['reason'] ) ? $entry['reason'] : 'not_in_channel', false );
		}
		return $result( 'blocked', null, is_string( $entry['reason'] ) ? $entry['reason'] : 'not_in_channel', true );
	}

	/**
	 * Texto en español de un motivo cerrado. Un código desconocido da una frase genérica, nunca el código.
	 *
	 * @param string $reason Motivo.
	 */
	public static function reason_text( string $reason ): string {
		return self::REASONS[ $reason ] ?? 'Este formato no está disponible en este canal.';
	}

	/**
	 * Comprueba un archivo recibido contra lo que el canal permite conservar y leer.
	 *
	 * @param string   $channel Canal.
	 * @param string   $kind `voice`, `image`, `document` o `video`.
	 * @param int|null $bytes Tamaño declarado, si se conoce.
	 * @param int|null $age Segundos desde que llegó, si se conocen.
	 * @return array{allowed:bool,reason:?string,text:?string}
	 */
	public static function check_media( string $channel, string $kind, ?int $bytes = null, ?int $age = null ): array {
		$format = match ( $kind ) {
			'voice'  => 'voice_in',
			'image'  => 'image_in',
			default  => null,
		};
		$spec   = null === $format ? null : ( self::CATALOG[ $channel ][ $format ] ?? null );
		$reason = null;
		if ( null === $spec || isset( $spec['reason'] ) ) {
			$reason = $spec['reason'] ?? 'not_in_channel';
		} elseif ( null !== $bytes && $bytes > ( $spec['limits']['max_bytes'] ?? PHP_INT_MAX ) ) {
			$reason = 'file_too_large';
		} elseif ( null !== $age && $age > ( $spec['limits']['retention_seconds'] ?? PHP_INT_MAX ) ) {
			$reason = 'file_expired';
		}
		return array(
			'allowed' => null === $reason,
			'reason'  => $reason,
			'text'    => null === $reason ? null : self::reason_text( $reason ),
		);
	}

	/**
	 * En una conversación de pago no sale ni se acepta un número completo de tarjeta, cuenta o documento.
	 *
	 * @param string $text Texto a revisar.
	 * @param bool   $payment La conversación trata un pago.
	 * @return string|null `full_identifier` si debe rechazarse, o null.
	 */
	public static function screen_identifiers( #[\SensitiveParameter] string $text, bool $payment ): ?string {
		if ( ! $payment ) {
			return null;
		}
		$long  = 1 === preg_match( '/(?<![0-9])(?:[0-9][ .-]?){13,19}(?![0-9])/', $text );
		$label = 1 === preg_match( '/(?:c[eé]dula|\bc\.?\s?c\.?|\bnit\b|documento|identificaci[oó]n|cuenta)[^0-9\n]{0,12}[0-9][0-9. -]{5,18}[0-9]/iu', $text );
		return $long || $label ? 'full_identifier' : null;
	}

	/**
	 * Primer formato permitido de la cadena de degradación.
	 *
	 * @param string                           $format Formato no admitido.
	 * @param array<string,array<string,mixed>> $formats Formatos evaluados.
	 */
	private static function first_allowed( string $format, array $formats ): ?string {
		foreach ( self::DEGRADE[ $format ] ?? array() as $to ) {
			if ( true === ( $formats[ $to ]['allowed'] ?? false ) ) {
				return $to;
			}
		}
		return null;
	}
}
