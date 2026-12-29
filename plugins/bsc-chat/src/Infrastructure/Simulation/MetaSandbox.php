<?php
/**
 * Intercambio local de texto con los adaptadores de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Simulation;

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Meta\GraphHttp;
use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\Signature;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Meta\WhatsApp;
use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Doble aislado. Nunca construye un cliente HTTP con el transporte real. */
final class MetaSandbox {
	/** @return array{channel:string,incoming:string,reply:string,status:string,receipt:string,endpoint:string} */
	public static function exchange( string $channel, string $incoming, string $reply, string $eventId, string $scenario = 'ok' ): array {
		return self::scenario( $channel, $incoming, $reply, $eventId, $scenario );
	}

	/**
	 * Ejecuta también rechazos y respuestas ambiguas para pruebas locales.
	 *
	 * @param string $scenario ok, rate_limit, rejected, timeout o server_error.
	 * @return array{channel:string,incoming:string,reply:string,status:string,receipt:string,endpoint:string}
	 */
	public static function scenario( string $channel, string $incoming, string $reply, string $eventId, string $scenario ): array {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			|| 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $eventId )
			|| ! in_array( $scenario, array( 'ok', 'rate_limit', 'rejected', 'timeout', 'server_error' ), true )
			|| ( '' === trim( $incoming ) && '' === trim( $reply ) ) || strlen( $incoming ) > 8000 || 1 !== preg_match( '//u', $incoming ) ) {
			throw new InvalidArgumentException( 'invalid_sandbox_input' );
		}
		$clock = new class implements Clock {
			public function now(): DateTimeImmutable {
				return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
			}
		};
		$account = 'sandbox-' . $channel;
		$destination = '1000000001';
		$sender = 'whatsapp' === $channel ? '571000000001' : '17841400000001';
		$mid = 'in.' . $eventId;
		$out = 'out.' . $eventId;
		$time = $clock->now()->getTimestamp() - 1;
		$sent = null;
		$endpoint = '';
		// GraphHttp conserva su validación y serialización. Este POST solo existe en memoria.
		$http = new GraphHttp(
			static function ( string $url, array $args ) use ( &$sent, &$endpoint, $channel, $sender, $out, $scenario ): array {
				$payload = json_decode( $args['body'], true, 16, JSON_THROW_ON_ERROR );
				$sent = 'whatsapp' === $channel ? ( $payload['text']['body'] ?? null ) : ( $payload['message']['text'] ?? null );
				$endpoint = preg_replace( '#^/((?:v[0-9.]+))/[0-9]+/messages$#D', '/$1/{account-id}/messages', (string) parse_url( $url, PHP_URL_PATH ) ) ?? '';
				if ( 'timeout' === $scenario ) {
					throw new RuntimeException( 'sandbox_timeout' );
				}
				$code = array( 'rate_limit' => 429, 'rejected' => 400, 'server_error' => 503 )[ $scenario ] ?? 200;
				$body = 200 !== $code ? array( 'error' => array( 'code' => $code ) )
					: ( 'whatsapp' === $channel
						? array( 'messaging_product' => 'whatsapp', 'contacts' => array( array( 'input' => $sender, 'wa_id' => $sender ) ), 'messages' => array( array( 'id' => $out ) ) )
						: array( 'recipient_id' => $sender, 'message_id' => $out ) );
				return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $body, JSON_THROW_ON_ERROR ) );
			}
		);
		// Misma versión de los contratos CAN01/CAN02. El doble nunca lee la configuración de producción.
		$transport = new Transport( $channel, 'v22.0', array( $account => array( 'destination' => $destination, 'token' => 'local-test-only' ) ), $clock, $http(...), $eventId );
		$adapter = 'whatsapp' === $channel ? new WhatsApp( $transport ) : new Instagram( $transport );
		$wa = static fn( array $value ): array => array(
			'object' => 'whatsapp_business_account',
			'entry' => array( array( 'id' => 'sandbox-waba', 'changes' => array( array( 'field' => 'messages', 'value' => array_merge( array( 'messaging_product' => 'whatsapp' ), $value ) ) ) ) ),
		);
		$batch = 'whatsapp' === $channel
			? $wa( array( 'metadata' => array( 'phone_number_id' => $account ), 'messages' => array( array( 'from' => $sender, 'id' => $mid, 'timestamp' => (string) $time, 'type' => 'text', 'text' => array( 'body' => $incoming ) ) ) ) )
			: array( 'object' => 'instagram', 'entry' => array( array( 'id' => $account, 'time' => $time, 'messaging' => array( array( 'sender' => array( 'id' => $sender ), 'recipient' => array( 'id' => $account ), 'timestamp' => $time * 1000, 'message' => array( 'mid' => $mid, 'text' => $incoming ) ) ) ) ) );
		$decodedIncoming = '';
		if ( '' !== $incoming ) {
			$raw = json_encode( $batch, JSON_THROW_ON_ERROR );
			$secret = 'local-synthetic-signature';
			$signature = 'sha256=' . hash_hmac( 'sha256', $raw, $secret );
			if ( ! Signature::valid( $raw, $signature, $secret ) ) {
				throw new RuntimeException( 'sandbox_signature' );
			}
			$events = $adapter->parse( json_decode( $raw, true, 32, JSON_THROW_ON_ERROR ) );
			if ( 1 !== count( $events ) || 'message.text' !== $events[0]->kind ) {
				throw new RuntimeException( 'sandbox_inbound' );
			}
			// El formato persistido se reconstruye con el mismo códec de producción.
			$item = $events[0];
			$e = $item->event;
			$decoded = EventCodec::decode( json_encode( array(
				'channel' => $e->channel, 'account' => $e->account, 'sender' => $e->sender,
				'event_id' => $e->event_id, 'message_id' => $e->message_id,
				'occurred_at' => $e->occurred_at->format( 'Y-m-d\TH:i:s.u\Z' ),
				'kind' => $item->kind, 'text' => $item->text, 'opens_turn' => $item->opens_turn,
				'needs_review' => $item->needs_review, 'metadata' => $item->metadata,
			), JSON_THROW_ON_ERROR ) );
			$decodedIncoming = $decoded->text ?? '';
			$sender = $decoded->event->sender;
		}
		if ( '' === $reply ) {
			return array( 'channel' => $channel, 'incoming' => $decodedIncoming, 'reply' => '', 'status' => 'received', 'receipt' => '', 'endpoint' => '' );
		}
		$result = $adapter->send( $account, $sender, $reply );
		$receipt = '';
		if ( Delivery::Sent === $result->delivery ) {
			$ack = 'whatsapp' === $channel
				? $wa( array( 'metadata' => array( 'phone_number_id' => $account ), 'statuses' => array( array( 'id' => $out, 'recipient_id' => $sender, 'timestamp' => (string) $time, 'status' => 'read', 'biz_opaque_callback_data' => $eventId ) ) ) )
				: array( 'object' => 'instagram', 'entry' => array( array( 'id' => $account, 'time' => $time, 'messaging' => array( array( 'sender' => array( 'id' => $account ), 'recipient' => array( 'id' => $sender ), 'timestamp' => $time * 1000, 'message' => array( 'mid' => $out, 'is_echo' => true, 'text' => $sent ) ) ) ) ) );
			$receipts = $adapter->parse( $ack );
			$receipt = $receipts[0]->kind ?? '';
		}
		return array( 'channel' => $channel, 'incoming' => $decodedIncoming, 'reply' => $sent ?? '', 'status' => $result->delivery->value, 'receipt' => $receipt, 'endpoint' => $endpoint );
	}
}
