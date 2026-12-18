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
use BSC\Chat\Application\Data\DeliveryResult;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/** Adaptador sin cliente HTTP que delega únicamente en un transporte inyectado. */
final readonly class Transport implements ChannelAdapter {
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
		private Closure $request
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
		$host     = $whatsapp ? 'https://graph.facebook.com/' : 'https://graph.instagram.com/';
		$url      = $host . $this->version . '/' . $config['destination'] . '/messages';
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
		try {
			$response = ( $this->request )( $url, $config['token'], $payload );
		} catch ( Throwable $error ) {
			return new DeliveryResult( Delivery::Uncertain );
		}
		$status = $response['status'] ?? null;
		if ( 429 === $status ) {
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
		$id = 1 === count( $result ) ? ( $result['message_id'] ?? null ) : null;
		if ( $whatsapp && 'whatsapp' === ( $result['messaging_product'] ?? null )
			&& ! array_diff( array_keys( $result ), array( 'messaging_product', 'contacts', 'messages' ) )
			&& is_array( $result['messages'] ?? null ) && 1 === count( $result['messages'] ) ) {
			$id = $result['messages'][0]['id'] ?? null;
		} elseif ( ! $whatsapp && 2 === count( $result ) && ( $result['recipient_id'] ?? null ) === $sender ) {
			$id = $result['message_id'] ?? null;
		}
		if ( is_string( $id ) && 1 === preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,300}$#D', $id ) ) {
			return new DeliveryResult( Delivery::Sent, $id );
		}
		return new DeliveryResult( Delivery::Uncertain );
	}
}
