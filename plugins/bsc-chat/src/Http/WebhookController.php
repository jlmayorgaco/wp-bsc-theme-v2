<?php
/**
 * Entrada REST pública de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Infrastructure\Meta\Signature;
use BSC\Chat\Ports\BatchAdapter;
use Closure;
use InvalidArgumentException;
use JsonException;
use Throwable;
use WeakMap;
use WP_REST_Request;
use WP_REST_Response;

/** Verifica la suscripción y autentica cada entrega antes de procesarla. */
final class WebhookController {
	private const MAX_BYTES = 1048576;

	/** Respuestas de reto verificadas.
	 *
	 * @var WeakMap<WP_REST_Response,bool>
	 */
	private WeakMap $challenges;

	/**
	 * Configura las cuentas y el receptor.
	 *
	 * @param array<string,array{adapter:BatchAdapter,accounts:array<array-key,array{verify_token:string,app_secret:string,waba_id:?string}>}> $channels Configuración privada por cuenta.
	 * @param Closure                                                                                                                          $receive Receptor durable del lote.
	 * @phpstan-param Closure(list<ChannelEvent>):void $receive
	 */
	public function __construct( #[\SensitiveParameter] private array $channels, private Closure $receive, private ?Closure $observe = null ) {
		$this->challenges = new WeakMap();
	}

	/** Registra rutas y la salida literal de retos válidos. */
	public function register(): void {
		foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
			register_rest_route(
				'bsc-chat/v1',
				'/webhooks/' . $channel,
				array(
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => fn( WP_REST_Request $request ): WP_REST_Response => $this->verify( $channel, $request ),
					),
					array(
						'methods'             => 'POST',
						'permission_callback' => '__return_true',
						'callback'            => fn( WP_REST_Request $request ): WP_REST_Response => $this->ingest( $channel, $request ),
					),
				)
			);
		}
		add_filter( 'rest_pre_serve_request', array( $this, 'challenge_text' ), 10, 3 );
	}

	/**
	 * Sirve únicamente respuestas de reto creadas por este controlador.
	 *
	 * @param bool            $served Estado previo.
	 * @param mixed           $result Respuesta REST.
	 * @param WP_REST_Request $request Solicitud REST.
	 */
	public function challenge_text( bool $served, mixed $result, WP_REST_Request $request ): bool {
		if ( $served || 'GET' !== $request->get_method() || ! in_array( $request->get_route(), array( '/bsc-chat/v1/webhooks/whatsapp', '/bsc-chat/v1/webhooks/instagram' ), true )
			|| ! $result instanceof WP_REST_Response || 200 !== $result->get_status() || ! isset( $this->challenges[ $result ] ) ) {
			return $served;
		}
		// WordPress ya envió las cabeceras de esta respuesta.
		echo esc_html( $result->get_data() );
		return true;
	}

	/**
	 * Verifica o recibe la solicitud del canal.
	 *
	 * @param string          $channel Canal de la ruta.
	 * @param WP_REST_Request $request Solicitud de verificación.
	 */
	private function verify( string $channel, WP_REST_Request $request ): WP_REST_Response {
		$query     = $request->get_query_params();
		$mode      = $query['hub_mode'] ?? $query['hub.mode'] ?? null;
		$token     = $query['hub_verify_token'] ?? $query['hub.verify_token'] ?? null;
		$challenge = $query['hub_challenge'] ?? $query['hub.challenge'] ?? null;
		if ( 'GET' !== $request->get_method() || 'subscribe' !== $mode || ! is_string( $token ) || '' === $token || strlen( $token ) > 512
			|| ! is_string( $challenge ) || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,512}$/D', $challenge ) ) {
			return $this->error( 403 );
		}
		foreach ( $this->channels[ $channel ]['accounts'] ?? array() as $id => $account ) {
			$expected = $account['verify_token'];
			if ( '' !== $expected && hash_equals( $expected, $token ) ) {
				try {
					if ( null !== $this->observe ) {
						( $this->observe )( 'challenge', $channel, (string) $id, array() );
					}
				} catch ( Throwable ) {
					return $this->error( 503 );
				}
				$response                      = new WP_REST_Response(
					$challenge,
					200,
					array(
						'Content-Type'  => 'text/plain; charset=UTF-8',
						'Cache-Control' => 'no-store',
					)
				);
				$this->challenges[ $response ] = true;
				return $response;
			}
		}
		return $this->error( 403 );
	}

	/**
	 * Verifica o recibe la solicitud del canal.
	 *
	 * @param string          $channel Canal de la ruta.
	 * @param WP_REST_Request $request Solicitud firmada.
	 */
	private function ingest( string $channel, WP_REST_Request $request ): WP_REST_Response {
		if ( 'POST' !== $request->get_method() ) {
			return $this->error( 403 );
		}
		$body = $request->get_body();
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return $this->error( 413 );
		}
		$config   = $this->channels[ $channel ] ?? null;
		$verified = array();
		foreach ( $config['accounts'] ?? array() as $id => $account ) {
			if ( Signature::valid( $body, (string) $request->get_header( 'X-Hub-Signature-256' ), $account['app_secret'] ) ) {
				$verified[ $id ] = $account;
			}
		}
		if ( array() === $verified || null === $config ) {
			return $this->error( 403 );
		}
		try {
			$batch = json_decode( $body, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $batch ) || ( $batch['object'] ?? null ) !== ( 'whatsapp' === $channel ? 'whatsapp_business_account' : 'instagram' )
				|| ! isset( $batch['entry'] ) || ! is_array( $batch['entry'] ) || ! array_is_list( $batch['entry'] ) || array() === $batch['entry'] ) {
				return $this->error( 400 );
			}
			foreach ( $batch['entry'] as $entry ) {
				if ( ! is_array( $entry ) || ! is_string( $entry['id'] ?? null ) ) {
					return $this->error( 400 );
				}
				if ( 'instagram' === $channel ) {
					if ( ! isset( $verified[ $entry['id'] ] ) ) {
						return $this->error( 403 );
					}
					continue;
				}
				if ( ! isset( $entry['changes'] ) || ! is_array( $entry['changes'] ) || ! array_is_list( $entry['changes'] ) || array() === $entry['changes'] ) {
					return $this->error( 400 );
				}
				foreach ( $entry['changes'] as $change ) {
					if ( ! is_array( $change ) ) {
						return $this->error( 400 );
					}
					// CAN01: un campo que no es `messages` (plantillas, calidad, cuenta) no trae número y el adaptador lo ignora. Si
					// se rechazara, Meta repetiría la entrega sin fin y acabaría desactivando la suscripción.
					if ( is_string( $change['field'] ?? null ) && 'messages' !== $change['field'] ) {
						continue;
					}
					if ( ! is_array( $change['value'] ?? null ) ) {
						return $this->error( 400 );
					}
					$phone = $change['value']['metadata']['phone_number_id'] ?? null;
					if ( ! is_string( $phone ) || ! isset( $verified[ $phone ] ) || $verified[ $phone ]['waba_id'] !== $entry['id'] ) {
						return $this->error( 403 );
					}
				}
			}
			$events = $config['adapter']->parse( $batch );
		} catch ( JsonException | InvalidArgumentException $error ) {
			return $this->error( 400 );
		} catch ( Throwable $error ) {
			return $this->error( 503 );
		}
		try {
			( $this->receive )( $events );
			if ( null !== $this->observe ) {
				foreach ( array_keys( $verified ) as $id ) {
					( $this->observe )( 'inbound', $channel, (string) $id, $events );
				}
			}
		} catch ( Throwable $error ) {
			return $this->error( 503 );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Construye un error sin contenido privado.
	 *
	 * @param int $status Estado HTTP permitido.
	 */
	private function error( int $status ): WP_REST_Response {
		$code = match ( $status ) {
			403 => 'forbidden',
			413 => 'too_large',
			503 => 'unavailable',
			default => 'invalid_batch',
		};
		return new WP_REST_Response( array( 'code' => $code ), $status, array( 'Cache-Control' => 'no-store' ) );
	}
}
