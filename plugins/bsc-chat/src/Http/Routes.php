<?php
/**
 * Registro explícito de operaciones REST del panel.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Infrastructure\Db\ErasureRegister;
use Closure;
use Throwable;
use WeakMap;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registra únicamente operaciones conocidas y conectadas por el módulo.
 *
 * Las 35 operaciones del contrato inicial viven en OPERATIONS. Cada ticket nuevo
 * agrega las suyas con un archivo `routes/<area>.php`, sin editar esta clase.
 * El archivo solo hace `return array( ... )` (no declara funciones ni clases) y
 * devuelve una lista de descriptores, uno por operación.
 *
 * Ruta privada, con manejador. Pasa por RequestGuard: sesión, nonce, capacidad y
 * ámbito del objeto, y repetición de comandos con Idempotency-Key.
 *
 *     return array(
 *         array(
 *             'operation'  => 'Reports_summary',          // Área_acción, única en el módulo.
 *             'method'     => 'POST',                      // GET, POST, PUT, PATCH o DELETE.
 *             'path'       => '/reports/{report_id}/run',  // Bajo bsc-chat/v1. Sin '..' ni /webhooks.
 *             'markers'    => array( 'report_id' => '[0-9]{1,10}' ), // Opcional. Patrón propio por marcador.
 *             'capability' => 'bsc_chat_monitor',          // Una de Capabilities::ALL.
 *             'body'       => array(                       // Campos propios, o 'schema' => 'TextInput' (uno inicial).
 *                 'days'  => array( 'type' => 'int', 'min' => 1, 'max' => 90 ),
 *                 'kind'  => array( 'type' => 'enum', 'values' => array( 'daily', 'weekly' ), 'required' => false ),
 *             ),
 *             'status'     => 202,                         // 200, 201 o 202.
 *             'handler'    => array(
 *                 'class'  => 'BSC\Chat\Http\ReportsController', // Existente, implementa RouteHandler.
 *                 'method' => 'run',                       // ( int $actor, array $params, array $body, array $query ): array
 *             ),
 *         ),
 *     );
 *
 * Ruta pública. Sin sesión de WordPress: la autorización la aporta una guardia
 * propia que implementa PublicGuard (sesión firmada, límite de frecuencia). Nunca
 * queda abierta por omisión: `access` => `public` exige `guard` y no admite
 * `capability`. No hay recibos de repetición en rutas públicas; la guardia o el
 * manejador deben tratar la idempotencia.
 *
 *     return array(
 *         array(
 *             'operation' => 'Widget_session',
 *             'method'    => 'GET',
 *             'path'      => '/widget/session',
 *             'access'    => 'public',
 *             'guard'     => 'BSC\Chat\Http\WidgetGuard',    // Existente, implementa PublicGuard.
 *             'status'    => 200,
 *             'query'     => array( 'cursor', 'tag' => array( 'type' => 'string', 'max' => 40 ) ),
 *             'handler'   => array( 'class' => 'BSC\Chat\Http\WidgetController', 'method' => 'session' ),
 *         ),
 *     );
 *
 * Contrato cerrado. En lugar de editar CommandInput se declaran los campos:
 * `int` y `string` con `min` y `max` (max obligatorio), `bool`, `enum` con `values`
 * y `list` con `items` (`int` o `string`), `min` y `max`; `required` (por defecto
 * verdadero) en el cuerpo. `schema` admite los 13 esquemas iniciales. `query` mezcla
 * los 8 parámetros iniciales (cursor, limit, channel, state, query, mine, before,
 * status, como texto) con propios (`int`, `string`, `bool`, `enum`) con tipo y
 * límites; solo en GET. Los marcadores `{thread_id}`, `{job_id}` y `{version}` siguen
 * siendo los del contrato; uno propio `{nombre}` usa `[A-Za-z0-9_-]{1,64}` salvo que
 * `markers` declare una sola clase con repetición acotada, como `[0-9]{1,10}`.
 *
 * Manejador. Con `handler`, el módulo no necesita llamar a bind(): se pasa a
 * `Routes` un resolvedor `callable(string $class): object` (OPS03 lo conecta al
 * contenedor). Sin resolvedor, o con una clase que no está bajo `BSC\Chat\Http\`,
 * que no existe o que no implementa RouteHandler (privada) o PublicGuard (guardia),
 * el archivo se rechaza. Un descriptor sin `handler` se conecta con bind().
 *
 * Rechazos. El nombre del archivo es `[a-z][a-z0-9-]*.php`. Una clave desconocida,
 * capacidad ajena, operación repetida, ruta duplicada o ambigua (mismo método y
 * misma forma, o un literal que cabe en un marcador como `/settings/7/publish` frente
 * a `/settings/{version}/publish`), ruta bajo `/webhooks`, enlace simbólico o un solo
 * descriptor inválido rechazan el archivo completo con su nombre (ver rejected()).
 * Los demás y las operaciones iniciales siguen funcionando. Los archivos se leen en
 * orden alfabético: ante un conflicto gana el primero.
 *
 * Costo. El descubrimiento ocurre al construir Routes. Constrúyase solo en
 * `rest_api_init`, nunca en cada petición de página ni en el arranque del tema.
 */
final class Routes {
	/** Operaciones de la bolsa: sin acceso responden siempre 404 (SEC01). */
	private const CART_OPERATIONS = array( 'Sales_quote', 'Sales_replace', 'Sales_cancel', 'Sales_link', 'Sales_share' );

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
	 * DAT01: únicas operaciones abiertas mientras haya bajas sin aplicar (copia restaurada). Ninguna devuelve contenido de
	 * conversaciones: sirven para pausar y diagnosticar, reponer claves, seguir recibiendo mensajes y no frenar el carrito
	 * ni el pago. Cualquier otra, incluidas las que se declaren después, queda cerrada.
	 */
	private const OPEN_WHILE_RESTORING = array(
		'Ops_status',
		'Ops_pause',
		'Providers_status',
		'Providers_save',
		'Providers_delete',
		'Providers_generate',
		'Web_open',
		'Web_send',
		'Web_contact',
		'Web_context',
		'Web_cartOffer',
		'Web_cartAdd',
		'Web_cartCheckout',
		'Web_nudge',
	);

	/**
	 * Funciones de aplicación registradas por operación.
	 *
	 * @var array<string,array{scope:Closure,handle:Closure,serialize:Closure,query:Closure,revision?:?Closure}>
	 */
	private array $bindings = array();

	/**
	 * Operaciones vigentes: las iniciales y las de los descriptores aceptados.
	 *
	 * @var array<string,array{0:string,1:string,2:string,3:string,4:int}>
	 */
	private array $operations = self::OPERATIONS;

	/**
	 * Datos de los descriptores aceptados, por operación.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $extra = array();

	/**
	 * Archivos de rutas rechazados y su motivo.
	 *
	 * @var array<string,string>
	 */
	private array $rejected = array();

	/**
	 * Guardias públicas ya resueltas por operación.
	 *
	 * @var array<string,PublicGuard>
	 */
	private array $public_guards = array();

	/** @var WeakMap<WP_REST_Request,array<string,Throwable|null>>|null Decisión de la guardia pública por petición. */
	private ?WeakMap $decisions = null;

	/**
	 * Resolvedor de manejadores y guardias.
	 *
	 * @var Closure|null
	 */
	private ?Closure $resolver;

	/**
	 * Recibe la protección de sesión y de repetición de comandos.
	 *
	 * @param RequestGuard  $guard Frontera de sesión y comandos.
	 * @param string|null   $root Raíz del módulo con la carpeta routes/. Por defecto, el módulo real.
	 * @param callable|null $resolver `callable(string $class): object` para manejadores y guardias.
	 */
	public function __construct( private readonly RequestGuard $guard, ?string $root = null, ?callable $resolver = null ) {
		self::support();
		$this->resolver = null === $resolver ? null : Closure::fromCallable( $resolver );
		$found          = self::discover( $root ?? dirname( __DIR__, 2 ), null !== $this->resolver );
		$this->rejected = $found['rejected'];
		foreach ( $found['accepted'] as $id => $descriptor ) {
			$this->operations[ $id ] = array( $descriptor['method'], $descriptor['path'], $descriptor['capability'], $descriptor['schema'], $descriptor['status'] );
			$this->extra[ $id ]      = $descriptor;
		}
	}

	/** Carga las clases de apoyo mientras el módulo no tenga un cargador automático. */
	private static function support(): void {
		require_once dirname( __DIR__ ) . '/Infrastructure/DescriptorFiles.php';
		require_once __DIR__ . '/RouteDescriptors.php';
	}

	/**
	 * Descubre y valida los descriptores de `routes/` en una raíz de módulo.
	 *
	 * @param string $root Raíz del módulo.
	 * @param bool   $resolvable Si hay resolvedor para manejadores y guardias.
	 * @return array{accepted:array<string,array<string,mixed>>,rejected:array<string,string>}
	 */
	public static function discover( string $root, bool $resolvable = false ): array {
		self::support();
		return RouteDescriptors::discover( $root, self::OPERATIONS, $resolvable );
	}

	/**
	 * Identificadores de todas las operaciones vigentes.
	 *
	 * @return list<string>
	 */
	public function operation_ids(): array {
		return array_keys( $this->operations );
	}

	/**
	 * Definición de una operación vigente.
	 *
	 * @param string $id ID de operación.
	 * @return array<string,mixed>|null
	 */
	public function operation( string $id ): ?array {
		if ( ! isset( $this->operations[ $id ] ) ) {
			return null;
		}
		$tuple  = $this->operations[ $id ];
		$result = array(
			'method'     => $tuple[0],
			'path'       => $tuple[1],
			'capability' => $tuple[2],
			'schema'     => $tuple[3],
			'status'     => $tuple[4],
		);
		if ( ! isset( $this->extra[ $id ] ) ) {
			return $result;
		}
		$extra            = $this->extra[ $id ];
		$result['access'] = $extra['access'];
		foreach ( array(
			'guard'   => 'guard',
			'body'    => 'body',
			'handler' => 'handler',
		) as $key => $field ) {
			if ( null !== $extra[ $field ] ) {
				$result[ $key ] = $extra[ $field ];
			}
		}
		if ( array() !== $extra['markers'] ) {
			$result['markers'] = $extra['markers'];
		}
		if ( array() !== $extra['query'] ) {
			$result['query'] = $extra['query'];
		}
		return $result;
	}

	/**
	 * Archivos de rutas rechazados al arrancar o al registrar.
	 *
	 * @return array<string,string> Motivo por nombre de archivo.
	 */
	public function rejected(): array {
		return $this->rejected;
	}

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
	 * El validador de consulta rechaza parámetros desconocidos. Una operación con
	 * `handler` se conecta sola y no admite bind().
	 *
	 * @param string   $operation ID de OpenAPI.
	 * @param callable $scope Resolutor de ámbito actual del objeto.
	 * @param callable $handle Caso de uso local.
	 * @param callable $serialize Proyección pública del resultado.
	 * @param callable $query Validador de parámetros de consulta.
	 * @param callable|null $revision PERF04: huella barata (actor, consulta) de una lectura. Si coincide con If-None-Match se responde 304 sin ejecutar el caso de uso; null la desactiva.
	 * @throws Errors Si la operación no existe, ya está conectada o declara manejador.
	 */
	public function bind( string $operation, callable $scope, callable $handle, callable $serialize, callable $query, ?callable $revision = null ): void {
		if ( ! isset( $this->operations[ $operation ] ) || isset( $this->bindings[ $operation ] ) || isset( $this->extra[ $operation ]['handler'] ) ) {
			throw new Errors( 'invalid_request' );
		}
		$this->bindings[ $operation ] = array(
			'scope'     => Closure::fromCallable( $scope ),
			'handle'    => Closure::fromCallable( $handle ),
			'serialize' => Closure::fromCallable( $serialize ),
			'query'     => Closure::fromCallable( $query ),
			'revision'  => null === $revision ? null : Closure::fromCallable( $revision ),
		);
	}

	/**
	 * Conecta los manejadores y guardias declarados por descriptor.
	 *
	 * Una operación cuya clase no se resuelve, o no es del tipo esperado, queda sin
	 * registrar y su archivo figura en rejected().
	 *
	 * @throws Errors Solo dentro de la protección que registra el rechazo.
	 */
	private function resolve_declared(): void {
		foreach ( $this->extra as $id => $descriptor ) {
			if ( null === $descriptor['handler'] && null === $descriptor['guard'] ) {
				continue;
			}
			$public = 'public' === $descriptor['access'];
			$bound  = isset( $this->bindings[ $id ] );
			// Una ruta ya conectada con bind() solo necesita resolver su guardia, y solo si es pública.
			if ( $bound && ( ! $public || isset( $this->public_guards[ $id ] ) ) ) {
				continue;
			}
			try {
				if ( null === $this->resolver ) {
					throw new Errors( 'unavailable' );
				}
				if ( $public ) {
					$guard = ( $this->resolver )( $descriptor['guard'] );
					if ( ! $guard instanceof PublicGuard ) {
						throw new Errors( 'unavailable' );
					}
					$this->public_guards[ $id ] = $guard;
				}
				if ( ! $bound && null !== $descriptor['handler'] ) {
					$class  = $descriptor['handler']['class'];
					$object = ( $this->resolver )( $class );
					if ( ! $object instanceof $class || ( ! $public && ! $object instanceof RouteHandler ) ) {
						throw new Errors( 'unavailable' );
					}
					$this->bindings[ $id ] = array(
						'scope'     => $public ? static fn(): array => array() : Closure::fromCallable( array( $object, 'scope' ) ),
						'handle'    => Closure::fromCallable( array( $object, $descriptor['handler']['method'] ) ),
						'serialize' => static fn( mixed $raw ): mixed => $raw,
						'query'     => static fn( array $query ): array => $query,
					);
				}
			} catch ( Throwable $error ) {
				unset( $this->public_guards[ $id ] );
				$this->rejected[ $descriptor['file'] ] = 'manejador o guardia no resoluble';
			}
		}
	}

	/** Registra solo los casos conectados. Los webhooks requieren su controlador verificado. */
	public function register(): void {
		$this->resolve_declared();
		foreach ( $this->bindings as $operation => $binding ) {
			if ( 'public' === ( $this->extra[ $operation ]['access'] ?? 'private' ) && ! isset( $this->public_guards[ $operation ] ) ) {
				continue;
			}
			list( $method, $path ) = $this->operations[ $operation ];
			$patterns              = RouteDescriptors::BUILTIN_MARKERS + ( $this->extra[ $operation ]['markers'] ?? array() );
			$pattern               = preg_replace_callback(
				'/\{([a-z][a-z0-9_]*)\}/',
				static fn( array $found ): string => '(?P<' . $found[1] . '>' . $patterns[ $found[1] ] . ')',
				$path
			);
			register_rest_route(
				'bsc-chat/v1',
				(string) $pattern,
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
	 * Ejecuta la guardia pública una sola vez por petición.
	 *
	 * El permiso y el callback de WordPress reciben el mismo objeto de petición. La decisión,
	 * sea permitir o rechazar, se guarda en una tabla débil ligada a ese objeto: no sobrevive
	 * a la petición ni puede reutilizarse en otra.
	 *
	 * @param string          $operation ID registrado.
	 * @param WP_REST_Request $request Petición REST.
	 * @throws Errors Si la guardia rechaza la petición.
	 * @throws Throwable Lo que lance la guardia, repetido en las llamadas siguientes.
	 */
	private function allow_public( string $operation, WP_REST_Request $request ): void {
		$this->decisions ??= new WeakMap();
		$stored            = isset( $this->decisions[ $request ] ) ? $this->decisions[ $request ] : array();
		if ( ! array_key_exists( $operation, $stored ) ) {
			try {
				$stored[ $operation ] = true === $this->public_guards[ $operation ]->allow( $request ) ? null : new Errors( 'forbidden' );
			} catch ( Throwable $error ) {
				$stored[ $operation ] = $error;
			}
			$this->decisions[ $request ] = $stored;
		}
		if ( null !== $stored[ $operation ] ) {
			throw $stored[ $operation ];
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
		list( $method, , $capability, $schema ) = $this->operations[ $operation ];
		$declared                               = $this->extra[ $operation ] ?? null;
		$public                                 = null !== $declared && 'public' === $declared['access'];
		if ( $method !== $request->get_method() ) {
			throw new Errors( 'invalid_request' );
		}
		if ( $public ) {
			// La guardia propia de la ruta decide antes de leer cuerpo o consulta.
			$actor = 0;
			$this->allow_public( $operation, $request );
		} else {
			$actor = $this->guard->actor( (string) $request->get_header( 'X-WP-Nonce' ) );
			// SEC05: sin la capacidad de la ruta no se valida el cuerpo ni se busca el objeto: misma respuesta exista o no.
			try {
				$this->guard->require_capability( $actor, $capability );
			} catch ( Errors $error ) {
				// SEC01: la bolsa responde 404 uniforme también a quien no tiene ningún permiso.
				throw in_array( $operation, self::CART_OPERATIONS, true ) ? new Errors( 'not_found' ) : $error;
			}
		}
		$params = $request->get_url_params();
		foreach ( array( 'thread_id', 'job_id' ) as $field ) {
			if ( isset( $params[ $field ] ) && ( ! is_string( $params[ $field ] ) || ! self::uuid( $params[ $field ] ) ) ) {
				throw new Errors( 'invalid_request' );
			}
		}
		foreach ( $declared['markers'] ?? array() as $name => $marker ) {
			if ( ! isset( $params[ $name ] ) || ! is_string( $params[ $name ] ) || ! preg_match( '/^(?:' . $marker . ')$/D', $params[ $name ] ) ) {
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
			$valid   = is_array( $decoded ) && ( null !== ( $declared['body'] ?? null )
				? RouteDescriptors::valid_body( $declared['body'], $decoded )
				: self::valid_body( $schema, $decoded ) );
			if ( ! is_object( $object ) || ! is_array( $decoded ) || array_is_list( $decoded ) || ! $valid ) {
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
		// `wp.apiFetch` añade `_locale=user` a toda petición; es un parámetro de WordPress, no de la operación.
		if ( isset( $input_query['_locale'] ) && 'user' === $input_query['_locale'] ) {
			unset( $input_query['_locale'] );
		}
		if ( ! self::valid_query( $operation, $input_query, $declared['legacy_query'] ?? null, $declared['custom_query'] ?? array() ) ) {
			throw new Errors( 'invalid_request' );
		}
		$query = ( $this->bindings[ $operation ]['query'] )( $input_query );
		if ( ! is_array( $query ) || ( 'GET' !== $method && array() !== $query ) ) {
			throw new Errors( 'invalid_request' );
		}
		$authorize = function () use ( $operation, $request, $actor, $capability, $params, $body, $public ): void {
			if ( $public ) {
				return;
			}
			if ( $actor !== $this->guard->actor( (string) $request->get_header( 'X-WP-Nonce' ) ) ) {
				throw new Errors( 'unauthenticated' );
			}
			try {
				$scope = ( $this->bindings[ $operation ]['scope'] )( $actor, $params, $body );
				if ( ! is_array( $scope ) || ! isset( $scope['account'], $scope['team'], $scope['channel'] )
					|| ! is_int( $scope['account'] ) || ! is_int( $scope['team'] ) || ! is_string( $scope['channel'] )
					|| ! array_key_exists( 'assignee', $scope ) || ( null !== $scope['assignee'] && ! is_int( $scope['assignee'] ) ) ) {
					throw new Errors( 'forbidden' );
				}
				if ( 'Inbox_take' === $operation ) {
					$this->guard->authorize_take( $actor, $scope['account'], $scope['team'], $scope['channel'], (string) ( $scope['state'] ?? '' ), $scope['assignee'] );
				} else {
					// El catálogo no pertenece a un hilo: basta el permiso de vender. SEC01: la bolsa, al leer y al escribir, exige vender y ser la responsable vigente.
					$assignee = 'Sales_search' === $operation ? $actor : $scope['assignee'];
					$this->guard->authorize( $actor, $capability, $scope['account'], $scope['team'], $scope['channel'], $assignee );
				}
				if ( 'Inbox_assign' === $operation ) {
					$this->guard->authorize_assign( $actor, $body['assignee_id'], $scope['account'], $scope['team'], $scope['channel'] );
				}
			} catch ( Errors $error ) {
				// SEC01: con la bolsa, un hilo ajeno, uno inexistente y la falta de permiso dan la misma respuesta.
				if ( in_array( $operation, self::CART_OPERATIONS, true ) && in_array( Errors::response( $error )->get_error_code(), array( 'bsc_chat_forbidden', 'bsc_chat_not_found' ), true ) ) {
					throw new Errors( 'not_found' );
				}
				throw $error;
			}
		};
		$authorize();
		// DAT01: después de autorizar, para que quien no tiene acceso reciba la misma respuesta de siempre.
		$this->assert_restore_applied( $operation );
		return compact( 'actor', 'params', 'body', 'query', 'authorize' );
	}

	/**
	 * Cierra las operaciones con datos de chat mientras falten bajas por aplicar. Sin registro configurado no hace nada.
	 *
	 * @param string $operation ID registrado.
	 * @throws Errors Con `restore_pending`.
	 */
	private function assert_restore_applied( string $operation ): void {
		if ( ! defined( 'BSC_CHAT_ERASURE_REGISTER' ) || in_array( $operation, self::OPEN_WHILE_RESTORING, true ) ) {
			return;
		}
		require_once dirname( __DIR__ ) . '/Infrastructure/Db/ErasureRegister.php';
		if ( ErasureRegister::reads_blocked() ) {
			throw new Errors( 'restore_pending' );
		}
	}

	/**
	 * Ejecuta el caso de uso con proyección explícita.
	 *
	 * @param string          $operation ID registrado.
	 * @param WP_REST_Request $request Petición REST.
	 * @throws Errors Si falla la validación.
	 */
	private function dispatch( string $operation, WP_REST_Request $request ): WP_REST_Response {
		list( $method, , , , $status ) = $this->operations[ $operation ];
		$prepared                      = $this->prepare( $operation, $request );
		$binding                       = $this->bindings[ $operation ];
		$public                        = 'public' === ( $this->extra[ $operation ]['access'] ?? 'private' );
		// PERF04: con huella barata, un If-None-Match vigente se contesta antes de leer, descifrar o proyectar la página.
		$revision = null;
		if ( 'GET' === $method && ! $public && ! empty( $binding['revision'] ) ) {
			try {
				$stamp = ( $binding['revision'] )( $prepared['actor'], $prepared['query'] );
			} catch ( Throwable $error ) {
				$stamp = null;
			}
			if ( is_string( $stamp ) && '' !== $stamp ) {
				$revision = '"' . md5( $prepared['actor'] . ':rev:' . $stamp ) . '"';
				if ( self::matches( (string) $request->get_header( 'If-None-Match' ), $revision ) ) {
					return new WP_REST_Response( null, 304, array( 'Cache-Control' => 'no-store', 'ETag' => $revision ) );
				}
			}
		}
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
		// Las rutas públicas no tienen persona autenticada y no usan recibos.
		if ( 'GET' === $method || 'Assistant_simulate' === $operation || $public ) {
			$result = $command();
			// SEC01: la bolsa se vuelve a autorizar al terminar la lectura. Si el permiso o la titularidad cambiaron durante la carga, la respuesta se descarta.
			if ( ! $public && in_array( $operation, self::CART_OPERATIONS, true ) ) {
				( $prepared['authorize'] )();
			}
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
		$headers = array( 'Cache-Control' => 'no-store' );
		if ( 'GET' === $method && ! $public && 200 === $result['status'] ) {
			$tag             = $revision ?? self::etag( $prepared['actor'], $result['data'] );
			$headers['ETag'] = $tag;
			if ( self::matches( (string) $request->get_header( 'If-None-Match' ), $tag ) ) {
				return new WP_REST_Response( null, 304, $headers );
			}
		}
		return new WP_REST_Response( $result['data'], $result['status'], $headers );
	}

	/**
	 * Huella de una lectura privada: la misma persona y el mismo cuerpo dan la misma etiqueta.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $data Cuerpo ya proyectado.
	 */
	private static function etag( int $actor, array $data ): string {
		return '"' . md5( $actor . ':' . (string) json_encode( self::steady( $data ), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . '"';
	}

	/**
	 * Aplana los campos que cambian con el reloj, no con los datos, para que no invaliden la etiqueta en cada lectura.
	 *
	 * `checked_at` se corta al minuto y las edades en segundos (`oldest_seconds`, `queue_lag_seconds`) se agrupan de 60 en 60.
	 * El cuerpo que se envía no se toca: solo cambia lo que entra en la huella. Una pantalla que muestra la edad de una espera
	 * se retrasa como mucho un minuto respecto del servidor.
	 *
	 * @param array<mixed> $data Cuerpo proyectado.
	 * @return array<mixed>
	 */
	private static function steady( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::steady( $value );
			} elseif ( 'checked_at' === $key && is_string( $value ) ) {
				$data[ $key ] = substr( $value, 0, 16 );
			} elseif ( in_array( $key, array( 'oldest_seconds', 'queue_lag_seconds' ), true ) && is_int( $value ) ) {
				$data[ $key ] = intdiv( $value, 60 );
			}
		}
		return $data;
	}

	/**
	 * Indica si `If-None-Match` ya trae la etiqueta vigente (admite lista y prefijo débil `W/`).
	 *
	 * @param string $header Valor recibido.
	 * @param string $tag Etiqueta vigente.
	 */
	private static function matches( string $header, string $tag ): bool {
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate || ( str_starts_with( $candidate, 'W/' ) ? substr( $candidate, 2 ) : $candidate ) === $tag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rechaza parámetros desconocidos y valores fuera del contrato.
	 *
	 * @param string                            $operation ID de operación.
	 * @param array<string,mixed>               $query Parámetros recibidos.
	 * @param list<string>|null                 $declared Parámetros iniciales declarados por descriptor. Null usa los de la operación inicial.
	 * @param array<string,array<string,mixed>> $custom Parámetros propios con tipo y límites.
	 */
	public static function valid_query( string $operation, array $query, ?array $declared = null, array $custom = array() ): bool {
		$fields = null !== $declared ? $declared : match ( $operation ) {
			'Inbox_list' => array( 'cursor', 'limit', 'channel', 'state', 'query', 'mine' ),
			'Inbox_changes', 'Sales_orders', 'Assistant_get' => array( 'cursor', 'limit' ),
			'Inbox_history' => array( 'before', 'limit', 'sync' ),
			'Notes_list' => array( 'before', 'limit' ),
			'Sales_search' => array( 'query', 'cursor', 'limit' ),
			'Followups_list' => array( 'cursor', 'limit', 'channel', 'status' ),
			default => array(),
		};
		if ( array_diff( array_keys( $query ), $fields, array_keys( $custom ) ) ) {
			return false;
		}
		foreach ( $query as $field => $value ) {
			if ( isset( $custom[ $field ] ) ) {
				if ( ! RouteDescriptors::valid_value( $custom[ $field ], $value, true ) ) {
					return false;
				}
				continue;
			}
			switch ( $field ) {
				case 'limit':
				case 'before':
					if ( ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) )
						|| (int) $value < 1 || ( 'limit' === $field && (int) $value > ( 'Campaigns_list' === $operation ? 100 : 50 ) ) ) {
						return false;
					}
					break;
				case 'sync':
					// CAN05: cursor opaco de recuperación (o `start`); solo caracteres de un token firmado.
					if ( ! is_string( $value ) || 1 !== preg_match( '/^[A-Za-z0-9._-]{1,200}$/', $value ) ) {
						return false;
					}
					break;
				case 'mine':
					if ( ! in_array( $value, array( true, false, 'true', 'false', '0', '1' ), true ) ) {
						return false;
					}
					break;
				case 'channel':
					// La bandeja muestra también el canal web. Los seguimientos son contacto saliente de Meta y no.
					if ( ! in_array( $value, 'Inbox_list' === $operation ? array( 'whatsapp', 'instagram', 'web' ) : array( 'whatsapp', 'instagram' ), true ) ) {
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
