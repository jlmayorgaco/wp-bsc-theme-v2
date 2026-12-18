<?php
/**
 * Registro explícito de operaciones REST del panel.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\CommandInput;
use Closure;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Registra únicamente operaciones conocidas y conectadas por el módulo. */
final class Routes {
	private const OPERATIONS = array(
		'Inbox_list'         => array( 'GET', '/threads', 'bsc_chat_read', '', 200 ),
		'Inbox_changes'      => array( 'GET', '/changes', 'bsc_chat_read', '', 200 ),
		'Inbox_agents'       => array( 'GET', '/agents', 'bsc_chat_assign', '', 200 ),
		'Inbox_get'          => array( 'GET', '/threads/{thread_id}', 'bsc_chat_read', '', 200 ),
		'Inbox_history'      => array( 'GET', '/threads/{thread_id}/messages', 'bsc_chat_read', '', 200 ),
		'Inbox_send'         => array( 'POST', '/threads/{thread_id}/messages', 'bsc_chat_reply', 'TextInput', 202 ),
		'Inbox_seen'         => array( 'POST', '/threads/{thread_id}/read', 'bsc_chat_read', 'Seen', 200 ),
		'Inbox_take'         => array( 'POST', '/threads/{thread_id}/take', 'bsc_chat_reply', 'Version', 200 ),
		'Inbox_handoff'      => array( 'POST', '/threads/{thread_id}/handoff', 'bsc_chat_reply', 'Transfer', 200 ),
		'Inbox_assign'       => array( 'POST', '/threads/{thread_id}/assign', 'bsc_chat_assign', 'Claim', 200 ),
		'Inbox_resume'       => array( 'POST', '/threads/{thread_id}/resume', 'bsc_chat_reply', 'Version', 200 ),
		'Inbox_resolve'      => array( 'POST', '/threads/{thread_id}/resolve', 'bsc_chat_reply', 'Version', 200 ),
		'Notes_list'         => array( 'GET', '/threads/{thread_id}/notes', 'bsc_chat_notes', '', 200 ),
		'Notes_create'       => array( 'POST', '/threads/{thread_id}/notes', 'bsc_chat_notes', 'TextInput', 201 ),
		'Sales_search'       => array( 'GET', '/products', 'bsc_chat_sell', '', 200 ),
		'Sales_quote'        => array( 'GET', '/threads/{thread_id}/cart', 'bsc_chat_sell', '', 200 ),
		'Sales_replace'      => array( 'PUT', '/threads/{thread_id}/cart', 'bsc_chat_sell', 'CartInput', 200 ),
		'Sales_cancel'       => array( 'POST', '/threads/{thread_id}/cart/cancel', 'bsc_chat_sell', 'LinkInput', 200 ),
		'Sales_link'         => array( 'POST', '/threads/{thread_id}/cart/link', 'bsc_chat_sell', 'LinkInput', 201 ),
		'Sales_share'        => array( 'POST', '/threads/{thread_id}/cart/share', 'bsc_chat_sell', 'Share', 202 ),
		'Sales_orders'       => array( 'GET', '/threads/{thread_id}/orders', 'bsc_chat_orders', '', 200 ),
		'Identity_request'   => array( 'POST', '/threads/{thread_id}/verify', 'bsc_chat_reply', 'Version', 202 ),
		'Privacy_list'       => array( 'GET', '/threads/{thread_id}/consents', 'bsc_chat_privacy', '', 200 ),
		'Privacy_withdraw'   => array( 'POST', '/threads/{thread_id}/withdraw', 'bsc_chat_privacy', 'Withdrawal', 200 ),
		'Assistant_get'      => array( 'GET', '/settings', 'bsc_chat_configure', '', 200 ),
		'Assistant_save'     => array( 'POST', '/settings/drafts', 'bsc_chat_configure', 'ConfigDraft', 201 ),
		'Assistant_simulate' => array( 'POST', '/settings/{version}/simulate', 'bsc_chat_configure', 'TestInput', 200 ),
		'Assistant_publish'  => array( 'POST', '/settings/{version}/publish', 'bsc_chat_configure', 'Version', 200 ),
		'Channels_status'    => array( 'GET', '/channels', 'bsc_chat_configure', '', 200 ),
		'Followups_list'     => array( 'GET', '/followups', 'bsc_chat_followup', '', 200 ),
		'Followups_cancel'   => array( 'POST', '/followups/{job_id}/cancel', 'bsc_chat_followup', 'Transfer', 200 ),
		'Followups_rules'    => array( 'GET', '/rules', 'bsc_chat_configure', '', 200 ),
		'Followups_update'   => array( 'PUT', '/rules', 'bsc_chat_configure', 'Rules', 200 ),
		'Ops_status'         => array( 'GET', '/health', 'bsc_chat_monitor', '', 200 ),
		'Ops_pause'          => array( 'POST', '/pause', 'bsc_chat_configure', 'Pause', 200 ),
	);

	/**
	 * Funciones de aplicación registradas por operación.
	 *
	 * @var array<string,array{scope:Closure,handle:Closure,serialize:Closure,query:Closure}>
	 */
	private array $bindings = array();

	/**
	 * Recibe la protección de sesión y de repetición de comandos.
	 *
	 * @param RequestGuard $guard Frontera de sesión y comandos.
	 */
	public function __construct( private readonly RequestGuard $guard ) {}

	/**
	 * Comprueba UUID en formato canónico.
	 *
	 * @param string $value Identificador recibido.
	 */
	public static function uuid( string $value ): bool {
		return CommandInput::uuid( $value );
	}

	/**
	 * Conecta un caso de uso y sus adaptadores de confianza.
	 *
	 * El ámbito se obtiene del repositorio, nunca del cuerpo. El serializador
	 * construye una lista explícita de campos públicos, también en objetos anidados.
	 * El validador de consulta rechaza parámetros desconocidos.
	 *
	 * @param string   $operation ID de OpenAPI.
	 * @param callable $scope Resolutor de ámbito actual del objeto.
	 * @param callable $handle Caso de uso local.
	 * @param callable $serialize Proyección pública del resultado.
	 * @param callable $query Validador de parámetros de consulta.
	 * @throws Errors Si la operación no existe o ya está conectada.
	 */
	public function bind( string $operation, callable $scope, callable $handle, callable $serialize, callable $query ): void {
		if ( ! isset( self::OPERATIONS[ $operation ] ) || isset( $this->bindings[ $operation ] ) ) {
			throw new Errors( 'invalid_request' );
		}
		$this->bindings[ $operation ] = array(
			'scope'     => Closure::fromCallable( $scope ),
			'handle'    => Closure::fromCallable( $handle ),
			'serialize' => Closure::fromCallable( $serialize ),
			'query'     => Closure::fromCallable( $query ),
		);
	}

	/** Registra solo los casos conectados. Los webhooks requieren su controlador verificado. */
	public function register(): void {
		foreach ( $this->bindings as $operation => $binding ) {
			list( $method, $path ) = self::OPERATIONS[ $operation ];
			$pattern               = str_replace(
				array( '{thread_id}', '{job_id}', '{version}' ),
				array( '(?P<thread_id>[0-9a-fA-F-]{36})', '(?P<job_id>[0-9a-fA-F-]{36})', '(?P<version>[1-9][0-9]*)' ),
				$path
			);
			register_rest_route(
				'bsc-chat/v1',
				$pattern,
				array(
					'methods'             => $method,
					'permission_callback' => function ( WP_REST_Request $request ) use ( $operation ): bool|WP_Error {
						try {
							$this->prepare( $operation, $request );
							return true;
						} catch ( Throwable $error ) {
							return Errors::response( $error );
						}
					},
					'callback'            => function ( WP_REST_Request $request ) use ( $operation ): WP_REST_Response|WP_Error {
						try {
							return $this->dispatch( $operation, $request );
						} catch ( Throwable $error ) {
							return Errors::response( $error );
						}
					},
				)
			);
		}
	}

	/**
	 * Valida y autoriza cada petición antes de cualquier lectura de recibos.
	 *
	 * @param string          $operation ID registrado.
	 * @param WP_REST_Request $request Petición REST.
	 * @return array{actor:int,params:array<string,mixed>,body:array<string,mixed>,query:array<string,mixed>,authorize:Closure}
	 * @throws Errors Si la petición o autorización no son válidas.
	 */
	private function prepare( string $operation, WP_REST_Request $request ): array {
		list( $method, $path, $capability, $schema ) = self::OPERATIONS[ $operation ];
		if ( $method !== $request->get_method() ) {
			throw new Errors( 'invalid_request' );
		}
		$actor  = $this->guard->actor( (string) $request->get_header( 'X-WP-Nonce' ) );
		$params = $request->get_url_params();
		foreach ( array( 'thread_id', 'job_id' ) as $field ) {
			if ( isset( $params[ $field ] ) && ( ! is_string( $params[ $field ] ) || ! self::uuid( $params[ $field ] ) ) ) {
				throw new Errors( 'invalid_request' );
			}
		}
		$body = array();
		$raw  = (string) $request->get_body();
		if ( 'GET' === $method ) {
			if ( '' !== $raw ) {
				throw new Errors( 'invalid_request' );
			}
		} else {
			if ( strlen( $raw ) > 65536 || ! preg_match( '/^application\/json(?:\s*;|$)/i', (string) $request->get_header( 'Content-Type' ) ) ) {
				throw new Errors( 'invalid_request' );
			}
			$object  = json_decode( $raw );
			$decoded = json_decode( $raw, true );
			if ( ! is_object( $object ) || ! is_array( $decoded ) || array_is_list( $decoded ) || ! self::valid_body( $schema, $decoded ) ) {
				throw new Errors( 'invalid_request' );
			}
			foreach ( array( 'lines', 'topics', 'channels' ) as $field ) {
				if ( property_exists( $object, $field ) && ! is_array( $object->$field ) ) {
					throw new Errors( 'invalid_request' );
				}
			}
			$body = $decoded;
		}
		$input_query = $request->get_query_params();
		if ( isset( $input_query['rest_route'] ) && $request->get_route() === $input_query['rest_route'] ) {
			unset( $input_query['rest_route'] );
		}
		if ( ! self::valid_query( $operation, $input_query ) ) {
			throw new Errors( 'invalid_request' );
		}
		$query = ( $this->bindings[ $operation ]['query'] )( $input_query );
		if ( ! is_array( $query ) || ( 'GET' !== $method && array() !== $query ) ) {
			throw new Errors( 'invalid_request' );
		}
		$authorize = function () use ( $operation, $request, $actor, $capability, $params, $body ): void {
			if ( $actor !== $this->guard->actor( (string) $request->get_header( 'X-WP-Nonce' ) ) ) {
				throw new Errors( 'unauthenticated' );
			}
			$scope = ( $this->bindings[ $operation ]['scope'] )( $actor, $params, $body );
			if ( ! is_array( $scope ) || ! isset( $scope['account'], $scope['team'], $scope['channel'] )
				|| ! is_int( $scope['account'] ) || ! is_int( $scope['team'] ) || ! is_string( $scope['channel'] )
				|| ! array_key_exists( 'assignee', $scope ) || ( null !== $scope['assignee'] && ! is_int( $scope['assignee'] ) ) ) {
				throw new Errors( 'forbidden' );
			}
			if ( 'Inbox_take' === $operation ) {
				$this->guard->authorize_take( $actor, $scope['account'], $scope['team'], $scope['channel'], (string) ( $scope['state'] ?? '' ), $scope['assignee'] );
			} else {
				$this->guard->authorize( $actor, $capability, $scope['account'], $scope['team'], $scope['channel'], $scope['assignee'] );
			}
			if ( 'Inbox_assign' === $operation ) {
				$this->guard->authorize_assign( $actor, $body['assignee_id'], $scope['account'], $scope['team'], $scope['channel'] );
			}
		};
		$authorize();
		return compact( 'actor', 'params', 'body', 'query', 'authorize' );
	}

	/**
	 * Ejecuta el caso de uso con proyección explícita.
	 *
	 * @param string          $operation ID registrado.
	 * @param WP_REST_Request $request Petición REST.
	 * @throws Errors Si falla la validación.
	 */
	private function dispatch( string $operation, WP_REST_Request $request ): WP_REST_Response {
		list( $method, , , , $status ) = self::OPERATIONS[ $operation ];
		$prepared                      = $this->prepare( $operation, $request );
		$binding                       = $this->bindings[ $operation ];
		$command                       = function () use ( $binding, $prepared, $status ): array {
			$raw  = ( $binding['handle'] )( $prepared['actor'], $prepared['params'], $prepared['body'], $prepared['query'] );
			$data = ( $binding['serialize'] )( $raw );
			if ( ! is_array( $data ) ) {
				throw new Errors( 'unavailable' );
			}
			return array(
				'status' => $status,
				'data'   => $data,
			);
		};
		if ( 'Assistant_simulate' === $operation && ! self::uuid( (string) $request->get_header( 'Idempotency-Key' ) ) ) {
			throw new Errors( 'invalid_request' );
		}
		// La simulación es una consulta determinista. No escribe recibos en la tabla de eventos.
		if ( 'GET' === $method || 'Assistant_simulate' === $operation ) {
			$result = $command();
		} else {
			$result = $this->guard->command(
				$prepared['actor'],
				$request->get_route(),
				$method,
				(string) $request->get_header( 'Idempotency-Key' ),
				array(
					'body'  => $prepared['body'],
					'query' => $prepared['query'],
				),
				$prepared['authorize'],
				$command
			);
		}
		return new WP_REST_Response( $result['data'], $result['status'], array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Rechaza parámetros desconocidos y valores fuera del contrato.
	 *
	 * @param string              $operation ID de operación.
	 * @param array<string,mixed> $query Parámetros recibidos.
	 */
	public static function valid_query( string $operation, array $query ): bool {
		$fields = match ( $operation ) {
			'Inbox_list' => array( 'cursor', 'limit', 'channel', 'state', 'query', 'mine' ),
			'Inbox_changes', 'Sales_orders', 'Assistant_get' => array( 'cursor', 'limit' ),
			'Inbox_history', 'Notes_list' => array( 'before', 'limit' ),
			'Sales_search' => array( 'query', 'cursor', 'limit' ),
			'Followups_list' => array( 'cursor', 'limit', 'channel', 'status' ),
			default => array(),
		};
		if ( array_diff( array_keys( $query ), $fields ) ) {
			return false;
		}
		foreach ( $query as $field => $value ) {
			switch ( $field ) {
				case 'limit':
				case 'before':
					if ( ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) )
						|| (int) $value < 1 || ( 'limit' === $field && (int) $value > 50 ) ) {
						return false;
					}
					break;
				case 'mine':
					if ( ! in_array( $value, array( true, false, 'true', 'false', '0', '1' ), true ) ) {
						return false;
					}
					break;
				case 'channel':
					if ( ! in_array( $value, array( 'whatsapp', 'instagram' ), true ) ) {
						return false;
					}
					break;
				case 'state':
					if ( ! in_array( $value, array( 'bot', 'waiting', 'human', 'resolved' ), true ) ) {
						return false;
					}
					break;
				default:
					$max = 'cursor' === $field ? 512 : 128;
					if ( ! is_string( $value ) || '' === $value || ! mb_check_encoding( $value, 'UTF-8' ) || mb_strlen( $value, 'UTF-8' ) > $max ) {
						return false;
					}
			}
		}
		return true;
	}

	/**
	 * Valida los cuerpos cerrados de OpenAPI.
	 *
	 * @param string              $schema Esquema de entrada.
	 * @param array<string,mixed> $body Campos recibidos.
	 */
	public static function valid_body( string $schema, array $body ): bool {
		return CommandInput::valid_body( $schema, $body );
	}
}
