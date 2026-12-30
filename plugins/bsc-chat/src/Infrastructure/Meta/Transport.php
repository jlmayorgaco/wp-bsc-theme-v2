<?php
/**
 * Transporte de prueba de Meta con destinos configurados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RichChannelAdapter;
use BSC\Chat\Application\Data\DeliveryResult;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/** Adaptador sin cliente HTTP que delega únicamente en un transporte inyectado. */
final readonly class Transport implements ChannelAdapter, RichChannelAdapter {
	/** Códigos de error de Graph que significan «demasiado rápido, vuelve a intentarlo»: tasa de la app, de la cuenta y por destinatario. */
	private const RATE_LIMIT_CODES = array( 4, 80007, 130429, 131056 );

	/**
	 * Configura cuentas aprobadas y un transporte de prueba.
	 *
	 * @param string                                                  $channel Canal configurado.
	 * @param string                                                  $version Versión de Graph.
	 * @param array<array-key,array{destination:string,token:string}> $accounts Destinos y credenciales opacas.
	 * @param Clock                                                   $clock Reloj del sistema.
	 * @param Closure                                                 $request Transporte inyectado.
	 * @phpstan-param Closure(string,string,array<string,mixed>):array<string,mixed> $request
	 * @throws InvalidArgumentException Si la configuración es inválida.
	 */
	public function __construct(
		private string $channel,
		private string $version,
		#[\SensitiveParameter] private array $accounts,
		private Clock $clock,
		private Closure $request,
		private ?string $reference = null,
		private ?Closure $accepted = null
	) {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) || 1 !== preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/D', $version ) ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		foreach ( $accounts as $account => $config ) {
			if ( 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', (string) $account )
				|| ! isset( $config['destination'], $config['token'] ) || ! is_string( $config['destination'] )
				|| 1 !== preg_match( '/^[0-9]{1,30}$/D', $config['destination'] ) || ! is_string( $config['token'] ) || preg_match( '/[\x00-\x20\x7F]/', $config['token'] ) ) {
				throw new InvalidArgumentException( 'invalid_configuration' );
			}
		}
	}

	/**
	 * CAN01: copia del transporte que adjunta `biz_opaque_callback_data` (el ID del trabajo) a cada envío de WhatsApp.
	 * Meta devuelve ese valor en los acuses, y así un envío incierto se concilia cuando el acuse llega.
	 *
	 * @param string $reference UUID del trabajo de envío.
	 * @throws InvalidArgumentException Si no es un UUID.
	 */
	public function with_reference( string $reference ): self {
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $reference ) ) {
			throw new InvalidArgumentException( 'invalid_reference' );
		}
		return new self( $this->channel, $this->version, $this->accounts, $this->clock, $this->request, $reference, $this->accepted );
	}

	/**
	 * Comprueba el ámbito de una cuenta antes de normalizar o enviar.
	 *
	 * @param string $channel Canal del adaptador.
	 * @param string $account Cuenta configurada.
	 */
	public function supports( string $channel, string $account ): bool {
		return $this->channel === $channel && isset( $this->accounts[ $account ] );
	}

	/**
	 * Normaliza únicamente los campos previstos para una cuenta aprobada.
	 *
	 * @param array<string,mixed> $data Evento de entrada.
	 * @throws InvalidArgumentException Si el evento es inválido.
	 */
	public function normalize( array $data ): InboundEvent {
		$keys = array( 'channel', 'account', 'sender', 'event_id', 'message_id', 'timestamp' );
		if ( count( $data ) !== count( $keys ) || array_diff( $keys, array_keys( $data ) ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $data[ $key ] ) ) {
				throw new InvalidArgumentException( 'invalid_event' );
			}
		}
		if ( ! $this->supports( $data['channel'], $data['account'] )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $data['timestamp'] ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $data['timestamp'], new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $data['timestamp'] || $date > $this->clock->now() ) {
			throw new InvalidArgumentException( 'invalid_timestamp' );
		}
		return new InboundEvent( $data['channel'], $data['account'], $data['sender'], $data['event_id'], $data['message_id'], $date );
	}

	/**
	 * Envía texto al destino fijo de la cuenta y clasifica la respuesta.
	 *
	 * @param string $account Cuenta empresarial.
	 * @param string $sender Destinatario.
	 * @param string $body Texto privado.
	 * @throws InvalidArgumentException Si el destinatario o texto son inválidos.
	 */
	public function send( string $account, #[\SensitiveParameter] string $sender, #[\SensitiveParameter] string $body ): DeliveryResult {
		if ( 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $sender ) || '' === trim( $body )
			|| strlen( $body ) > 8000 || 1 !== preg_match( '/^.{1,2000}$/usD', $body ) ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$config = $this->accounts[ $account ] ?? null;
		if ( null === $config || '' === trim( $config['token'] ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		$whatsapp = 'whatsapp' === $this->channel;
		$payload  = $whatsapp
			? array(
				'messaging_product' => 'whatsapp',
				'recipient_type'    => 'individual',
				'to'                => $sender,
				'type'              => 'text',
				'text'              => array( 'body' => $body ),
			)
			: array(
				'recipient' => array( 'id' => $sender ),
				'message'   => array( 'text' => $body ),
			);
		// Solo fichas públicas de la tienda. Ninguna vista previa de pagos, guías o rutinas privadas.
		if ( $whatsapp && 1 === preg_match_all( '~https?://~i', $body )
			&& preg_match( '~https://(?:www\.)?bubblesskincare\.com/(?:producto|product)/[a-zA-Z0-9_-]+/?(?=\s|$)~', $body ) ) {
			$payload['text']['preview_url'] = true;
		}
		return $this->post( $account, $sender, $payload );
	}

	/**
	 * CAN06: envía los fragmentos de un mensaje enriquecido ya codificado y respetado por la matriz de la cuenta.
	 *
	 * Hasta dos fragmentos (Instagram manda la pregunta y la tarjeta por separado). Si el primero sale y otro no, el resultado es
	 * incierto: reintentarlo duplicaría el primero.
	 *
	 * @param string              $account Cuenta empresarial.
	 * @param string              $sender Destinatario.
	 * @param array<string,mixed> $encoded Carga de `InteractiveCodec::encode` (`messages`).
	 * @throws InvalidArgumentException Si el destinatario o la carga son inválidos.
	 */
	public function send_rich( string $account, #[\SensitiveParameter] string $sender, array $encoded ): DeliveryResult {
		$fragments = $encoded['messages'] ?? null;
		if ( 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $sender ) || ! is_array( $fragments ) || ! array_is_list( $fragments ) || array() === $fragments || count( $fragments ) > 2 ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$config = $this->accounts[ $account ] ?? null;
		if ( null === $config || '' === trim( $config['token'] ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		$payloads = array();
		foreach ( $fragments as $fragment ) {
			$payloads[] = $this->rich_payload( $sender, is_array( $fragment ) ? $fragment : array() );
		}
		$first = null;
		foreach ( $payloads as $index => $payload ) {
			$result = $this->post( $account, $sender, $payload );
			if ( Delivery::Sent !== $result->delivery ) {
				return 0 === $index ? $result : new DeliveryResult( Delivery::Uncertain );
			}
			$first ??= $result;
		}
		return $first ?? new DeliveryResult( Delivery::Uncertain );
	}

	/**
	 * Carga de un fragmento para el canal del transporte. El texto sale con los mismos límites que `send()`.
	 *
	 * @param string              $sender Destinatario.
	 * @param array<string,mixed> $fragment Fragmento del codificador.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el fragmento no es de un tipo conocido.
	 */
	private function rich_payload( #[\SensitiveParameter] string $sender, array $fragment ): array {
		$whatsapp = 'whatsapp' === $this->channel;
		$body     = $fragment['body'] ?? null;
		if ( 'text' === ( $fragment['type'] ?? null ) ) {
			if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) > 8000 || 1 !== preg_match( '/^.{1,2000}$/usD', $body ) ) {
				throw new InvalidArgumentException( 'invalid_message' );
			}
			return $whatsapp
				? array(
					'messaging_product' => 'whatsapp',
					'recipient_type'    => 'individual',
					'to'                => $sender,
					'type'              => 'text',
					'text'              => array( 'body' => $body ),
				)
				: array(
					'recipient' => array( 'id' => $sender ),
					'message'   => array( 'text' => $body ),
				);
		}
		if ( $whatsapp && 'interactive' === ( $fragment['type'] ?? null ) && is_array( $fragment['interactive'] ?? null ) ) {
			return array(
				'messaging_product' => 'whatsapp',
				'recipient_type'    => 'individual',
				'to'                => $sender,
				'type'              => 'interactive',
				'interactive'       => $fragment['interactive'],
			);
		}
		if ( ! $whatsapp && is_array( $fragment['message'] ?? null ) ) {
			return array(
				'recipient' => array( 'id' => $sender ),
				'message'   => $fragment['message'],
			);
		}
		throw new InvalidArgumentException( 'invalid_message' );
	}

	/**
	 * CAN02: envía texto de Instagram con la etiqueta `HUMAN_AGENT` (respuesta humana tras la ventana de 24 h). Solo Instagram y
	 * solo esa etiqueta. Quién puede usarla y hasta cuándo lo decide la política antes de llegar aquí (`Instagram::send_human_agent`).
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $sender IGSID del destinatario.
	 * @param string $body Texto de una persona.
	 * @param string $tag Etiqueta permitida.
	 * @throws InvalidArgumentException Si el canal, la etiqueta o el mensaje son inválidos.
	 */
	public function send_tagged( string $account, #[\SensitiveParameter] string $sender, #[\SensitiveParameter] string $body, string $tag ): DeliveryResult {
		if ( 'instagram' !== $this->channel || 'HUMAN_AGENT' !== $tag || 1 !== preg_match( '/^[0-9]{1,30}$/D', $sender )
			|| '' === trim( $body ) || strlen( $body ) > 8000 || 1 !== preg_match( '/^.{1,1000}$/usD', $body ) ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		return $this->post(
			$account,
			$sender,
			array(
				'recipient'      => array( 'id' => $sender ),
				'message'        => array( 'text' => $body ),
				'messaging_type' => 'MESSAGE_TAG',
				'tag'            => $tag,
			)
		);
	}

	/**
	 * CAN02: respuesta privada a un comentario. El destinatario es el comentario, no una persona: la respuesta de Graph trae el IGSID.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $comment_id Comentario que se contesta.
	 * @param string $body Texto autorizado.
	 * @throws InvalidArgumentException Si el canal, el comentario o el texto son inválidos.
	 */
	public function send_private_reply( string $account, string $comment_id, #[\SensitiveParameter] string $body ): DeliveryResult {
		if ( 'instagram' !== $this->channel || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $comment_id )
			|| '' === trim( $body ) || strlen( $body ) > 8000 || 1 !== preg_match( '/^.{1,1000}$/usD', $body ) ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		return $this->post(
			$account,
			$comment_id,
			array(
				'recipient' => array( 'comment_id' => $comment_id ),
				'message'   => array( 'text' => $body ),
			),
			false
		);
	}

	/**
	 * CAN01: envía una plantilla estática ya aprobada. Solo WhatsApp. La autorización (plantilla aprobada y finalidad) la decide
	 * la política antes de llegar aquí; este método solo da forma al mensaje y clasifica la respuesta.
	 *
	 * @param string $account Cuenta empresarial.
	 * @param string $sender Destinatario.
	 * @param string $template Nombre de la plantilla.
	 * @param string $language Código de idioma aprobado de la plantilla.
	 * @param list<string> $variables Valores del cuerpo en orden; vacío si la plantilla no tiene variables.
	 * @throws InvalidArgumentException Si algún dato es inválido.
	 */
	public function send_template( string $account, #[\SensitiveParameter] string $sender, string $template, string $language, array $variables = array() ): DeliveryResult {
		if ( 'whatsapp' !== $this->channel || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $sender )
			|| 1 !== preg_match( '/^[a-z0-9_]{1,512}$/D', $template ) || 1 !== preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/D', $language ) || count( $variables ) > 10 ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$components = array();
		if ( array() !== $variables ) {
			$parameters = array();
			foreach ( $variables as $value ) {
				if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 1024 ) {
					throw new InvalidArgumentException( 'invalid_message' );
				}
				$parameters[] = array(
					'type' => 'text',
					'text' => $value,
				);
			}
			$components[] = array(
				'type'       => 'body',
				'parameters' => $parameters,
			);
		}
		return $this->post(
			$account,
			$sender,
			array(
				'messaging_product' => 'whatsapp',
				'recipient_type'    => 'individual',
				'to'                => $sender,
				'type'              => 'template',
				'template'          => array(
					'name'     => $template,
					'language' => array( 'code' => $language ),
				) + ( array() === $components ? array() : array( 'components' => $components ) ),
			)
		);
	}

	/**
	 * Hace la petición al proveedor y clasifica el resultado.
	 *
	 * - Excepción o tiempo agotado: incierto. Nadie sabe si el proveedor lo aceptó; no se repite sin conciliar.
	 * - 429 o un código de límite de tasa del proveedor: pendiente. La cola reintenta con espera creciente y se rinde tras pocos intentos.
	 * - 5xx, 408 o respuesta ilegible: incierto (podría haberse aceptado). No se repite a ciegas.
	 * - Cualquier otro 4xx (política, destinatario, plantilla, token): fallo definitivo, sin reintento.
	 *
	 * @param string              $account Cuenta empresarial.
	 * @param string              $sender Destinatario.
	 * @param array<string,mixed> $payload Cuerpo ya validado.
	 * @param bool                $same_recipient Instagram: la respuesta debe nombrar al destinatario. Falso en la respuesta privada, cuyo destino es un comentario.
	 */
	private function post( string $account, string $sender, array $payload, bool $same_recipient = true ): DeliveryResult {
		$config = $this->accounts[ $account ] ?? null;
		if ( null === $config || '' === trim( $config['token'] ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		$whatsapp = 'whatsapp' === $this->channel;
		$host     = $whatsapp ? 'https://graph.facebook.com/' : 'https://graph.instagram.com/';
		$url      = $host . $this->version . '/' . $config['destination'] . '/messages';
		if ( $whatsapp && null !== $this->reference ) {
			$payload['biz_opaque_callback_data'] = $this->reference;
		}
		try {
			$response = ( $this->request )( $url, $config['token'], $payload );
		} catch ( Throwable $error ) {
			return new DeliveryResult( Delivery::Uncertain );
		}
		$status = $response['status'] ?? null;
		$error_code = is_array( $response['body'] ?? null ) && is_array( $response['body']['error'] ?? null ) ? ( $response['body']['error']['code'] ?? null ) : null;
		// Solo un rechazo por tasa (429 o su código) deja claro que el proveedor NO aceptó el mensaje. Un 5xx no lo dice: la Cloud API
		// no tiene clave de idempotencia y repetirlo podría duplicar el envío, así que queda incierto y se concilia con el acuse.
		if ( 429 === $status || ( is_int( $status ) && $status >= 400 && $status < 500 && in_array( $error_code, self::RATE_LIMIT_CODES, true ) ) ) {
			return new DeliveryResult( Delivery::Pending );
		}
		if ( is_int( $status ) && $status >= 300 && $status < 500 && 408 !== $status ) {
			return new DeliveryResult( Delivery::Failed );
		}
		$result = $response['body'] ?? null;
		if ( 200 !== $status || 2 !== count( $response ) || ! is_array( $result ) ) {
			return new DeliveryResult( Delivery::Uncertain );
		}
		// El cliente de pruebas también admite un acuse normalizado.
		$native = false;
		$id = 1 === count( $result ) ? ( $result['message_id'] ?? null ) : null;
		if ( $whatsapp && 'whatsapp' === ( $result['messaging_product'] ?? null )
			&& ! array_diff( array_keys( $result ), array( 'messaging_product', 'contacts', 'messages' ) )
			&& is_array( $result['messages'] ?? null ) && 1 === count( $result['messages'] ) ) {
			// Una respuesta contradictoria no confirma la entrega ni se puede repetir a ciegas.
			if ( array_key_exists( 'contacts', $result ) ) {
				$contacts = $result['contacts'];
				if ( ! is_array( $contacts ) || 1 !== count( $contacts ) || ! is_array( $contacts[0] ?? null )
					|| ( $contacts[0]['input'] ?? $contacts[0]['wa_id'] ?? null ) !== $sender ) {
					return new DeliveryResult( Delivery::Uncertain );
				}
			}
			$id = $result['messages'][0]['id'] ?? null;
			$native = 'accepted' === ( $result['messages'][0]['message_status'] ?? 'accepted' );
		} elseif ( ! $whatsapp && 2 === count( $result ) && ( $same_recipient ? ( $result['recipient_id'] ?? null ) === $sender : 1 === preg_match( '/^[0-9]{1,30}$/D', (string) ( $result['recipient_id'] ?? '' ) ) ) ) {
			$id = $result['message_id'] ?? null;
			$native = true;
		}
		if ( is_string( $id ) && 1 === preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,300}$#D', $id ) ) {
			$sent = new DeliveryResult( Delivery::Sent, $id );
			if ( $native && null !== $this->accepted ) {
				try {
					// El observador recibe la configuración efectiva y debe cotejarla antes de guardar evidencia.
					( $this->accepted )( $this->channel, $account, $config['destination'], $config['token'], $this->version, $sent );
				} catch ( Throwable ) {
					// Un fallo de evidencia nunca debe provocar el reenvío de un mensaje aceptado.
				}
			}
			return $sent;
		}
		return new DeliveryResult( Delivery::Uncertain );
	}
}
