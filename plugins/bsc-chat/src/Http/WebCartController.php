<?php
/**
 * Rutas públicas del chat web para el contexto de página y el carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Web\AddToCart;
use BSC\Chat\Application\Web\CheckoutAction;
use BSC\Chat\Application\Web\PageContext;
use BSC\Chat\Application\Web\WebNudge;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use Closure;
use InvalidArgumentException;
use JsonException;
use Throwable;
use WP_REST_Request;

/**
 * Guardia y manejador de las tres operaciones del descriptor `routes/web-cart.php` (WEB03).
 *
 * A diferencia de las rutas de mensajes de WEB01, estas actúan sobre una sesión de tienda que viaja en una cookie
 * (la de WooCommerce), así que además de la sesión firmada del chat (un secreto en el cuerpo que otra página no
 * conoce) se exige que la petición sea del propio sitio. La guardia decide en este orden y cualquier fallo detiene
 * la petición antes de escribir o de cargar nada de la tienda:
 *
 *  1. Módulo y canal web encendidos (`$enabled`).
 *  2. Origen. Con cabecera `Origin` debe ser uno de los permitidos. Sin ella solo se acepta `Sec-Fetch-Site:
 *     same-origin`: aquí no se admite la ausencia de pruebas. `Sec-Fetch-Site: cross-site` siempre se rechaza.
 *  3. Clienta con sesión de WordPress. Si la petición trae una cookie `wordpress_logged_in_*` se exige un
 *     `X-WP-Nonce` válido para `wp_rest`: solo así WordPress fija su usuario. Sin él, WooCommerce vería un
 *     usuario 0 con la cookie de una clienta y destruiría su sesión y su carrito, así que se responde 403 antes de
 *     tocar la tienda. (El código propio `nonce_required` necesita una entrada en `Errors::MESSAGES`; mientras
 *     no exista se usa `forbidden`.) Las invitadas no necesitan nonce: las protege el control de origen.
 *  4. IP presente y dentro del límite global; ruta conocida.
 *  5. Cuerpo acotado, sesión de chat válida y límite por sesión.
 *
 * El carrito nunca se identifica con un dato del cliente: lo resuelve `StoreCart` desde la cookie de la petición.
 * El cuerpo es cerrado (el descriptor rechaza cualquier campo de más, como `cart_id` o `customer_id`).
 *
 * Los rechazos de sesión son siempre `forbidden`, sin detalle. Superar un límite es `rate_limited`. Si el contador
 * no responde se niega: nunca se concede por omisión. Nada de lo que escribe la visitante se registra.
 */
final class WebCartController implements PublicGuard {
	/** Cuerpo máximo que la guardia acepta interpretar. */
	public const MAX_BODY = 4096;

	/** Operación y cubeta de límite por ruta (la ruta REST completa, sin consulta). */
	private const ROUTES = array(
		'/bsc-chat/v1/web/context'    => array( 'context', 'cartctx' ),
		'/bsc-chat/v1/web/cart/offer' => array( 'offer', 'cartoffer' ),
		'/bsc-chat/v1/web/cart/items' => array( 'add', 'cartadd' ),
		'/bsc-chat/v1/web/cart/checkout' => array( 'checkout', 'cartgo' ),
		'/bsc-chat/v1/web/nudge'      => array( 'nudge', 'nudge' ),
	);

	/** Límites por defecto: operaciones y segundos de ventana. `cartip` cubre todas las rutas. */
	private const LIMITS = array(
		'cartip'    => array( 240, 60 ),
		'cartctx'   => array( 30, 60 ),
		'cartoffer' => array( 30, 60 ),
		'cartadd'   => array( 12, 60 ),
		'cartgo'    => array( 20, 60 ),
		'nudge'     => array( 6, 60 ),
	);

	/**
	 * Límites por cubeta, ya combinados con los de fábrica.
	 *
	 * @var array<string,array{0:int,1:int}>
	 */
	private readonly array $limits;

	/**
	 * Lector de la IP del cliente.
	 *
	 * @var Closure():?string
	 */
	private readonly Closure $remote_ip;

	/**
	 * Orígenes permitidos, en minúsculas y sin barra final.
	 *
	 * @var list<string>
	 */
	private readonly array $origins;

	/**
	 * Indica si la petición trae la cookie de una clienta con sesión de WordPress.
	 *
	 * @var Closure():bool
	 */
	private readonly Closure $login_cookie;

	/**
	 * Valida un nonce de `wp_rest`.
	 *
	 * @var Closure(string):bool
	 */
	private readonly Closure $nonce_ok;

	/**
	 * Usuario que WordPress fijó en la petición (0 si no hay).
	 *
	 * @var Closure():int
	 */
	private readonly Closure $user_id;

	/**
	 * Conecta los servicios.
	 *
	 * @param VisitorSession                   $sessions Sesión firmada y contadores (WEB01).
	 * @param PageContext                      $context Contexto de página.
	 * @param AddToCart                        $cart Oferta y agregado al carrito.
	 * @param Closure                          $enabled `fn(): bool`, verdadero solo con el módulo y el canal web encendidos.
	 * @param Closure|null                     $remote_ip `fn(): ?string` con la IP del cliente. Por defecto REMOTE_ADDR.
	 * @param array<string,array{0:int,1:int}> $limits Límites propios por cubeta, sobre los de fábrica.
	 * @param list<string>|null                $origins Orígenes permitidos (`https://tienda.test`). Null los deriva de home_url().
	 * @param Closure|null                     $login_cookie `fn(): bool`: hay cookie `wordpress_logged_in_*`. Por defecto mira `$_COOKIE` por el nombre exacto.
	 * @param Closure|null                     $nonce_ok `fn(string): bool`: el nonce vale para `wp_rest`. Por defecto `wp_verify_nonce`.
	 * @param Closure|null                     $user_id `fn(): int`: usuario fijado por WordPress. Por defecto `get_current_user_id`.
	 * @param CheckoutAction|null              $checkout Acción de checkout del widget (VENTA06). Sin ella la ruta responde `unavailable`.
	 * @param WebNudge|null                    $nudge Invitación proactiva (CX09). Sin ella la ruta responde que no hay invitación.
	 * @throws InvalidArgumentException Si un límite u origen es inválido.
	 */
	public function __construct(
		private readonly VisitorSession $sessions,
		private readonly PageContext $context,
		private readonly AddToCart $cart,
		private readonly Closure $enabled,
		?Closure $remote_ip = null,
		array $limits = array(),
		?array $origins = null,
		?Closure $login_cookie = null,
		?Closure $nonce_ok = null,
		?Closure $user_id = null,
		private readonly ?CheckoutAction $checkout = null,
		private readonly ?WebNudge $nudge = null
	) {
		$merged = array_replace( self::LIMITS, $limits );
		foreach ( $merged as $name => $pair ) {
			if ( ! isset( self::LIMITS[ $name ] ) || ! is_array( $pair ) || 2 !== count( $pair ) || ! is_int( $pair[0] ) || ! is_int( $pair[1] ) || $pair[0] < 1 || $pair[1] < 1 ) {
				throw new InvalidArgumentException( 'invalid_rate_configuration' );
			}
		}
		$this->origins      = self::origin_list( $origins ?? self::site_origins() );
		$this->limits       = $merged;
		$this->remote_ip    = $remote_ip ?? static fn(): ?string => self::server_ip();
		$this->login_cookie = $login_cookie ?? static fn(): bool => self::has_login_cookie();
		$this->nonce_ok     = $nonce_ok ?? static fn( string $nonce ): bool => function_exists( 'wp_verify_nonce' ) && false !== wp_verify_nonce( $nonce, 'wp_rest' );
		$this->user_id      = $user_id ?? static fn(): int => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/**
	 * Nombre exacto de la cookie de clienta con sesión: `LOGGED_IN_COOKIE` si está definida; si no,
	 * `wordpress_logged_in_` seguido de `COOKIEHASH`. Null si no hay forma de saberlo.
	 *
	 * @param string|null $constant Valor de `LOGGED_IN_COOKIE`, si existe.
	 * @param string|null $hash Valor de `COOKIEHASH`, si existe.
	 */
	public static function login_cookie_name( ?string $constant, ?string $hash ): ?string {
		if ( null !== $constant && '' !== $constant ) {
			return $constant;
		}
		return null !== $hash && '' !== $hash ? 'wordpress_logged_in_' . $hash : null;
	}

	/**
	 * Indica si la petición trae la cookie de una clienta con sesión de WordPress. Se busca por su nombre exacto;
	 * si no se puede conocer (sin `COOKIEHASH`), por cualquier cookie con el prefijo, que es más estricto.
	 *
	 * @param string|null $constant Valor de `LOGGED_IN_COOKIE`; por defecto, la constante.
	 * @param string|null $hash Valor de `COOKIEHASH`; por defecto, la constante.
	 */
	public static function has_login_cookie( ?string $constant = null, ?string $hash = null ): bool {
		$constant ??= defined( 'LOGGED_IN_COOKIE' ) ? (string) constant( 'LOGGED_IN_COOKIE' ) : null;
		$hash     ??= defined( 'COOKIEHASH' ) ? (string) constant( 'COOKIEHASH' ) : null;
		$exact      = self::login_cookie_name( $constant, $hash );
		foreach ( array_keys( $_COOKIE ) as $name ) { // phpcs:ignore WordPress.Security.NonceVerification -- Solo se miran nombres para exigir el nonce.
			if ( is_string( $name ) && ( null !== $exact ? $name === $exact : str_starts_with( $name, 'wordpress_logged_in_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IP directa de la conexión. Si hay un proxy, el módulo inyecta un lector propio que valide su cadena.
	 */
	public static function server_ip(): ?string {
		$ip = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Se valida con filter_var en normalize_ip().
		return is_string( $ip ) ? $ip : null;
	}

	/**
	 * Decide si la petición puede continuar. Ver la descripción de la clase.
	 *
	 * @param WP_REST_Request $request Petición REST.
	 * @throws Errors Con `forbidden`, `invalid_request`, `rate_limited` o `unavailable`.
	 */
	public function allow( WP_REST_Request $request ): bool {
		if ( true !== ( $this->enabled )() ) {
			throw new Errors( 'forbidden' );
		}
		$origin = (string) $request->get_header( 'Origin' );
		$site   = strtolower( (string) $request->get_header( 'Sec-Fetch-Site' ) );
		if ( 'cross-site' === $site || ( '' !== $origin ? ! in_array( strtolower( $origin ), $this->origins, true ) : 'same-origin' !== $site ) ) {
			throw new Errors( 'forbidden' );
		}
		if ( true === ( $this->login_cookie )() ) {
			$nonce = (string) $request->get_header( 'X-WP-Nonce' );
			// Cookie inválida o caducada: WordPress deja el usuario en 0 aunque el nonce (de invitada) sea válido.
			if ( ( $this->user_id )() < 1 || '' === $nonce || true !== ( $this->nonce_ok )( $nonce ) ) {
				throw new Errors( 'forbidden' );
			}
		}
		$route = 'POST' === $request->get_method() ? ( self::ROUTES[ $request->get_route() ] ?? null ) : null;
		$ip    = self::normalize_ip( ( $this->remote_ip )() );
		if ( null === $route || null === $ip ) {
			throw new Errors( 'forbidden' );
		}
		try {
			$this->consume( 'cartip', $ip );
			if ( 'nudge' === $route[0] ) {
				// CX09: la invitación no necesita sesión de chat (la visitante aún no ha escrito): solo origen, cookie de la tienda e IP.
				$this->consume( 'nudge', $ip );
				return true;
			}
			$body = $request->get_body();
			if ( strlen( $body ) > self::MAX_BODY ) {
				throw new Errors( 'invalid_request' );
			}
			try {
				$data = json_decode( $body, true, 8, JSON_THROW_ON_ERROR );
			} catch ( JsonException $error ) {
				throw new Errors( 'invalid_request' );
			}
			if ( ! is_array( $data ) || array_is_list( $data ) ) {
				throw new Errors( 'invalid_request' );
			}
			$sid = is_string( $data['session'] ?? null ) ? $this->sessions->peek( $data['session'] ) : null;
			if ( null === $sid ) {
				throw new Errors( 'forbidden' );
			}
			$this->consume( $route[1], $sid );
		} catch ( Errors $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			// Un almacén caído niega la petición, sin exponer por qué.
			throw new Errors( 'unavailable' );
		}
		return true;
	}

	/**
	 * Registra la página que mira la visitante y devuelve su etiqueta y el resumen del carrito.
	 *
	 * @param int                 $actor Siempre 0: la ruta es pública.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session`, `kind`, `id`.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `context`, `cart` y, si la sesión rotó, la `session` nueva.
	 * @throws Errors Con `forbidden`.
	 */
	public function context( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		// El usuario solo existe si hay cookie de clienta, y la guardia ya exigió el nonce que lo fija.
		$user  = true === ( $this->login_cookie )() ? max( 0, ( $this->user_id )() ) : 0;
		$saved = $this->context->record( $touched['sid'], $body['kind'] ?? null, $body['id'] ?? null, $user );
		return array(
			'context' => array(
				'kind'  => $saved['kind'],
				'id'    => $saved['id'],
				'label' => $saved['label'],
			),
			'cart'    => array(
				'units' => $saved['units'],
				'lines' => $saved['lines'],
			),
		) + $this->rotation( $touched );
	}

	/**
	 * Devuelve la oferta vigente de una línea, firmada, para que la visitante la confirme.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session`, `product_id` y opcionales `variation_id`, `variant_key`, `quantity`.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `offer` y, si la sesión rotó, la `session` nueva.
	 * @throws Errors Con `forbidden`.
	 */
	public function offer( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		return array(
			'offer' => $this->cart->offer( $touched['sid'], $body['product_id'] ?? null, $body['variation_id'] ?? null, $body['variant_key'] ?? null, $body['quantity'] ?? null ),
		) + $this->rotation( $touched );
	}

	/**
	 * Agrega al carrito de la sesión de tienda lo que la visitante confirmó.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session`, `key`, `ticket`, `confirm`, `product_id`, `price_cents` y opcionales.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `status`, `cart` u `offer` y, si la sesión rotó, la `session` nueva.
	 * @throws Errors Con `forbidden`.
	 */
	public function add( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		$result  = $this->cart->add(
			$touched['sid'],
			$body['key'] ?? null,
			$body['confirm'] ?? null,
			$body['ticket'] ?? null,
			$body['product_id'] ?? null,
			$body['variation_id'] ?? null,
			$body['variant_key'] ?? null,
			$body['quantity'] ?? null,
			$body['price_cents'] ?? null
		);
		$out     = array( 'status' => $result['status'] );
		if ( isset( $result['offer'] ) ) {
			$out['offer'] = $result['offer'];
		} else {
			$out['cart'] = array(
				'units' => $result['units'],
				'lines' => $result['lines'],
			);
		}
		return $out + $this->rotation( $touched );
	}

	/**
	 * Estado y entrega de la acción de checkout de la sesión (VENTA06).
	 *
	 * Sin `confirm` solo informa (`none`, `ready`, `revoked`) y nunca devuelve la dirección. Con `confirm` verdadero y la
	 * clave del clic la entrega una sola vez (`go`, o `repeated`). La dirección la fija el servidor desde la bandeja de
	 * la propia sesión: el cuerpo no puede nombrarla. El secreto no se registra: ni en errores ni en la respuesta de estado.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session` y opcionales `confirm`, `key`, `after`.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `status`, `expires_in` o `url` y, si la sesión rotó, la `session` nueva.
	 * @throws Errors Con `forbidden` o `unavailable`.
	 */
	public function checkout( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		if ( null === $this->checkout ) {
			throw new Errors( 'unavailable' );
		}
		$touched = $this->touch( $body );
		$result  = true === ( $body['confirm'] ?? false )
			? $this->checkout->go( $touched['sid'], $body['key'] ?? null, $body['after'] ?? null )
			: $this->checkout->preview( $touched['sid'], $body['after'] ?? null );
		return $result + $this->rotation( $touched );
	}

	/**
	 * Decide si la visitante recibe una invitación de ayuda ahora (CX09).
	 *
	 * El cuerpo solo declara la página y la señal observada. El carrito, el umbral de envío gratis y el canal salen del servidor, y la
	 * respuesta no lleva datos de la visitante. Sin sesión de chat, sin datos personales y con el límite de la IP.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `page` y `signal`.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array{nudge:array<string,mixed>}
	 * @throws Errors Con `forbidden`.
	 */
	public function nudge( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		if ( null === $this->nudge ) {
			return array( 'nudge' => array( 'show' => false ) );
		}
		return array( 'nudge' => $this->nudge->decide( (string) ( $body['page'] ?? '' ), (string) ( $body['signal'] ?? '' ) ) );
	}

	/**
	 * Verifica de nuevo la sesión del cuerpo, rota si toca y devuelve su identificador.
	 *
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @return array{sid:string,token:string|null}
	 * @throws Errors Con `forbidden` si no vale, o `unavailable` si el almacén falla.
	 */
	private function touch( array $body ): array {
		$token = $body['session'] ?? null;
		if ( ! is_string( $token ) ) {
			throw new Errors( 'forbidden' );
		}
		try {
			$touched = $this->sessions->touch( $token );
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		if ( null === $touched ) {
			throw new Errors( 'forbidden' );
		}
		return $touched;
	}

	/**
	 * Parte de la respuesta con la sesión nueva, si la hay.
	 *
	 * @param array{sid:string,token:string|null} $touched Resultado de touch().
	 * @return array{}|array{session:string}
	 */
	private function rotation( array $touched ): array {
		return null === $touched['token'] ? array() : array( 'session' => $touched['token'] );
	}

	/**
	 * Consume una cubeta o lanza el error público de límite.
	 *
	 * @param string $bucket Cubeta de `$limits`.
	 * @param string $subject IP normalizada o `sid`.
	 * @throws Errors Con `rate_limited`.
	 */
	private function consume( string $bucket, string $subject ): void {
		if ( ! $this->sessions->hit( $bucket, $subject, $this->limits[ $bucket ][0], $this->limits[ $bucket ][1] ) ) {
			throw new Errors( 'rate_limited' );
		}
	}

	/**
	 * Vuelve a comprobar que el canal está encendido en el manejador, por si se invoca sin la guardia.
	 *
	 * @throws Errors Con `forbidden`.
	 */
	private function assert_enabled(): void {
		if ( true !== ( $this->enabled )() ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Orígenes del sitio: el de `home_url()`, su variante con y sin www y la misma con https.
	 *
	 * @return list<string>
	 */
	private static function site_origins(): array {
		$home   = function_exists( 'home_url' ) ? wp_parse_url( home_url( '/' ) ) : false;
		$scheme = is_array( $home ) ? strtolower( (string) ( $home['scheme'] ?? '' ) ) : '';
		$host   = is_array( $home ) ? strtolower( (string) ( $home['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return array();
		}
		$base  = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$port  = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$found = array();
		foreach ( array_unique( array( $scheme, 'https' ) ) as $kind ) {
			foreach ( array( $base, 'www.' . $base ) as $name ) {
				$found[] = $kind . '://' . $name . $port;
			}
		}
		return $found;
	}

	/**
	 * Valida y normaliza una lista de orígenes.
	 *
	 * @param array<int,string> $origins Orígenes con esquema y host, sin ruta.
	 * @return list<string>
	 * @throws InvalidArgumentException Si alguno no es un origen.
	 */
	private static function origin_list( array $origins ): array {
		$out = array();
		foreach ( $origins as $origin ) {
			if ( ! is_string( $origin ) || 1 !== preg_match( '#^https?://[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$#D', $origin ) ) {
				throw new InvalidArgumentException( 'invalid_origin' );
			}
			$out[] = strtolower( $origin );
		}
		return $out;
	}

	/**
	 * Normaliza una IP: IPv4 tal cual e IPv6 por su prefijo /64.
	 *
	 * @param string|null $ip Dirección leída del servidor.
	 */
	private static function normalize_ip( ?string $ip ): ?string {
		if ( null === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return null;
		}
		if ( 16 === strlen( $packed ) ) {
			if ( str_starts_with( $packed, str_repeat( "\x00", 10 ) . "\xff\xff" ) ) {
				return implode( '.', array_map( 'ord', str_split( substr( $packed, 12 ) ) ) );
			}
			return 'v6:' . bin2hex( substr( $packed, 0, 8 ) );
		}
		return implode( '.', array_map( 'ord', str_split( $packed ) ) );
	}
}
