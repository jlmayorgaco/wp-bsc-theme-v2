<?php
/**
 * Página pública de revisión y canje del enlace de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Sales\RedeemCart;
use BSC\Chat\Domain\Sales\Redemption;
use BSC\Chat\Ports\StoreCart;
use Closure;
use Throwable;
use InvalidArgumentException;
use SensitiveParameter;

/** Adaptador de entrada: GET solo muestra; POST con desafío de sesión aplica. */
final readonly class CartPage {
	/**
	 * Fija las rutas y los datos que el servidor controla.
	 *
	 * @param RedeemCart $redeem Caso de uso del canje.
	 * @param Closure    $enabled Devuelve false cuando el módulo está apagado.
	 * @param StoreCart  $store Única fuente de la clave de sesión de tienda.
	 * @param Closure    $allow Limitador de intentos por clave.
	 * @param string     $secret Sal del servidor para el desafío de sesión.
	 * @param string     $page_url URL limpia del formulario, sin secreto.
	 * @param string     $checkout_url URL del checkout al terminar.
	 * @param string     $view Ruta absoluta de la vista.
	 * @phpstan-param Closure():bool $enabled
	 * @phpstan-param Closure(string):bool $allow
	 * @throws InvalidArgumentException Si la configuración no es segura.
	 */
	public function __construct(
		private RedeemCart $redeem,
		private Closure $enabled,
		private StoreCart $store,
		private Closure $allow,
		#[SensitiveParameter] private string $secret,
		private string $page_url,
		private string $checkout_url,
		private string $view,
		private ?Closure $coupon = null
	) {
		if ( strlen( $secret ) < 16 || ! str_starts_with( $page_url, 'https://' ) || ! str_starts_with( $checkout_url, 'https://' )
			|| 1 !== preg_match( '~^https://[a-zA-Z0-9.-]{1,128}(?::[0-9]{1,5})?(?:/|$)~D', $page_url ) ) {
			throw new InvalidArgumentException( 'invalid_cart_page' );
		}
	}

	/**
	 * Atiende una petición ya separada por la ruta.
	 *
	 * @param string               $method GET o POST.
	 * @param string               $token Secreto de la ruta (GET) o del cuerpo (POST).
	 * @param array<string,string> $post Campos del formulario.
	 * @param array<string,string> $headers Cabeceras en minúscula.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public function handle( string $method, #[SensitiveParameter] string $token, array $post, array $headers ): array {
		if ( ! ( $this->enabled )() ) {
			return $this->reply( 404, '' );
		}
		$key = $this->session_key();
		// Sin clave de sesión no hay desafío ni huella propios: respuesta genérica, sin tocar nada.
		if ( '' === $key ) {
			return $this->reply( 404, $this->render( $this->vars( new Redemption( Redemption::UNAVAILABLE ), '', '' ) ) );
		}
		$session = hash( 'sha256', $key );
		if ( ! ( $this->allow )( $session ) ) {
			return $this->reply( 429, '' );
		}
		// Todos los enlaces inválidos reciben la misma respuesta, sin pistas sobre el motivo.
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return $this->reply( 404, $this->render( $this->vars( new Redemption( Redemption::UNAVAILABLE ), '', '' ) ) );
		}
		if ( 'GET' === $method ) {
			return $this->show( $this->redeem->preview( $token ), $token );
		}
		if ( 'POST' !== $method || ! $this->same_origin( $headers ) || ! hash_equals( $this->challenge(), $post['csrf'] ?? '' ) ) {
			return $this->reply( 403, '' );
		}
		$result = $this->redeem->apply( $token, $post['seen'] ?? '', $post['mode'] ?? '' );
		if ( Redemption::APPLIED === $result->status ) {
			$code = trim( $post['coupon'] ?? '' );
			if ( $result->newly_applied && '' !== $code && null !== $this->coupon ) {
				try {
					$applied = true === ( $this->coupon )( $code );
				} catch ( \Throwable ) {
					$applied = false;
				}
				if ( ! $applied ) {
					// El carrito ya está guardado. No volver a agregar productos ni prometer un descuento.
					$vars = $this->vars( $result, '', '' );
					$vars['coupon_failed'] = true;
					return $this->reply( 200, $this->render( $vars ) );
				}
			}
			// URL limpia: el secreto no viaja en la redirección ni en el referer.
			return $this->reply( 303, '', array( 'Location' => $this->checkout_url ) );
		}
		return $this->show( $result, $token );
	}

	/**
	 * Convierte el resultado en respuesta.
	 *
	 * @param Redemption $result Resultado.
	 * @param string     $token Secreto reinyectado solo en el formulario.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function show( Redemption $result, #[SensitiveParameter] string $token ): array {
		$status = match ( $result->status ) {
			Redemption::UNAVAILABLE => 404,
			Redemption::BUSY, Redemption::FAILED => 409,
			Redemption::APPLIED => 200,
			default => 200,
		};
		return $this->reply( $status, $this->render( $this->vars( $result, $token, $this->challenge() ) ) );
	}

	/**
	 * Desafío único por sesión, derivado del servidor. Sin sesión de tienda no hay desafío válido.
	 */
	private function challenge(): string {
		return hash_hmac( 'sha256', 'bsc-chat-cart|' . $this->session_key(), $this->secret );
	}

	/**
	 * Clave de sesión de la tienda; vacía si la tienda no la entrega.
	 */
	private function session_key(): string {
		try {
			return $this->store->session_key();
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * Origen exacto de la tienda (esquema, host y puerto) derivado de la URL de la página.
	 */
	private function expected_origin(): string {
		preg_match( '~^https://([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?~', $this->page_url, $m );
		$port = isset( $m[2] ) && '443' !== $m[2] ? ':' . $m[2] : '';
		return 'https://' . strtolower( $m[1] ?? '' ) . $port;
	}

	/**
	 * Rechaza envíos desde otro sitio cuando el navegador informa su origen. Con Origin se exige el
	 * origen exacto de la tienda; same-site sin Origin no basta. Sin ninguna de las dos cabeceras
	 * (navegadores antiguos) solo protege el desafío de sesión: caso conservado y documentado.
	 *
	 * @param array<string,string> $headers Cabeceras.
	 */
	private function same_origin( array $headers ): bool {
		$site   = $headers['sec-fetch-site'] ?? '';
		$origin = $headers['origin'] ?? '';
		if ( 'cross-site' === $site || ( 'same-site' === $site && '' === $origin ) ) {
			return false;
		}
		// La página pide Referrer-Policy: no-referrer, y con ella el navegador envía `Origin: null` en su propio formulario.
		// Solo se acepta con Sec-Fetch-Site: same-origin; sin él `null` no prueba nada.
		if ( 'null' === $origin ) {
			return 'same-origin' === $site;
		}
		return '' === $origin || hash_equals( $this->expected_origin(), strtolower( $origin ) );
	}

	/**
	 * Agrupa los datos que la vista puede leer.
	 *
	 * @param Redemption $result Resultado.
	 * @param string     $token Secreto del formulario.
	 * @param string     $challenge Desafío de sesión.
	 * @return array{result:Redemption,token:string,challenge:string,page_url:string,checkout_url:string}
	 */
	private function vars( Redemption $result, #[SensitiveParameter] string $token, string $challenge ): array {
		return array(
			'result'       => $result,
			'token'        => $token,
			'challenge'    => $challenge,
			'page_url'     => $this->page_url,
			'checkout_url' => $this->checkout_url,
		);
	}

	/**
	 * Genera el HTML a partir de la vista.
	 *
	 * @param array{result:Redemption,token:string,challenge:string,page_url:string,checkout_url:string} $vars Datos de la vista.
	 */
	private function render( #[SensitiveParameter] array $vars ): string {
		$result       = $vars['result'];
		$token        = $vars['token'];
		$challenge    = $vars['challenge'];
		$page_url     = $vars['page_url'];
		$checkout_url = $vars['checkout_url'];
		$coupon_enabled = null !== $this->coupon;
		$coupon_failed = true === ( $vars['coupon_failed'] ?? false );
		ob_start();
		include $this->view;
		return (string) ob_get_clean();
	}

	/**
	 * Cabeceras que impiden caché, referer, indexación e incrustación.
	 *
	 * @param int                  $status Estado HTTP.
	 * @param string               $body HTML.
	 * @param array<string,string> $extra Cabeceras adicionales.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function reply( int $status, string $body, array $extra = array() ): array {
		return array(
			'status'  => $status,
			'headers' => array_merge(
				array(
					'Cache-Control'           => 'no-store, max-age=0',
					'Referrer-Policy'         => 'no-referrer',
					'X-Robots-Tag'            => 'noindex, nofollow',
					'Content-Security-Policy' => "default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'",
				),
				$extra
			),
			'body'    => $body,
		);
	}
}
