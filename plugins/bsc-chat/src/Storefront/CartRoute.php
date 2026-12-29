<?php
/**
 * Ruta pública del enlace de compra: `<tienda>/bsc-compra/<token>` (CON03).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Storefront;

use BSC\Chat\Http\CartPage;
use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Conecta `CartPage` con WordPress sin reglas de reescritura: reconoce la ruta en `template_redirect` (antes que el 404)
 * y responde por su cuenta. El GET solo muestra; el POST va a `<tienda>/bsc-compra/` con el secreto en el cuerpo.
 *
 * Con la ruta ajena a este módulo no hace nada. La página se arma con las cabeceras de `CartPage` (sin caché, sin referer,
 * `style-src 'self'`): la única hoja de estilos es `customer.css`, de este mismo origen.
 */
final class CartRoute {
	/** Segmento de la ruta pública. */
	public const SEGMENT = 'bsc-compra';

	/**
	 * Recibe la fábrica de la página y la hoja de estilos.
	 *
	 * @param Closure $page `fn(): CartPage`, solo se llama con la ruta reconocida.
	 * @param string  $css URL de `customer.css`, del mismo origen.
	 * @param string  $home_path Ruta de la tienda, con barras en los extremos (`/` o `/subdirectorio/`).
	 * @phpstan-param Closure():CartPage $page
	 */
	public function __construct( private readonly Closure $page, private readonly string $css, private readonly string $home_path = '/' ) {}

	/** Registra el gancho. Lo llama `Module` solo con el interruptor del enlace de compra encendido. */
	public function register(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'template_redirect', array( $this, 'serve' ), 0, 0 );
		}
	}

	/**
	 * Secreto de la ruta, cadena vacía si es la ruta del formulario, o nulo si la ruta no es de este módulo.
	 *
	 * @param string $path Ruta de la petición, sin consulta.
	 */
	public function token( string $path ): ?string {
		$base = rtrim( $this->home_path, '/' ) . '/' . self::SEGMENT;
		if ( $path === $base || $path === $base . '/' ) {
			return '';
		}
		if ( 1 === preg_match( '~^' . preg_quote( $base . '/', '~' ) . '([a-zA-Z0-9]{1,128})/?$~D', $path, $found ) ) {
			return $found[1];
		}
		return null;
	}

	/**
	 * Resuelve una petición ya separada. Es pura: no escribe cabeceras ni cierra la petición.
	 *
	 * @param string               $method GET o POST.
	 * @param string               $path Ruta de la petición.
	 * @param array<string,string> $post Campos del formulario.
	 * @param array<string,string> $headers Cabeceras en minúscula.
	 * @return array{status:int,headers:array<string,string>,body:string}|null Nulo si la ruta no es de este módulo.
	 */
	public function respond( string $method, #[SensitiveParameter] string $path, #[SensitiveParameter] array $post, array $headers ): ?array {
		$token = $this->token( $path );
		if ( null === $token ) {
			return null;
		}
		if ( 'POST' === $method ) {
			// El secreto del formulario viaja en el cuerpo, nunca en la ruta.
			if ( '' !== $token ) {
				return $this->plain( 404 );
			}
			$token = (string) ( $post['token'] ?? '' );
		} elseif ( 'GET' !== $method && 'HEAD' !== $method ) {
			return $this->plain( 405 );
		}
		try {
			$page   = ( $this->page )();
			$result = $page->handle( 'HEAD' === $method ? 'GET' : $method, $token, $post, $headers );
		} catch ( Throwable $error ) {
			unset( $error );
			return $this->plain( 503 );
		}
		if ( '' !== $result['body'] ) {
			$result['body'] = $this->document( $result['body'] );
		}
		return $result;
	}

	/** Atiende la petición real y termina. Solo actúa si la ruta es la del enlace de compra. */
	public function serve(): void {
		$path   = rawurldecode( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( null === $this->token( $path ) ) {
			return;
		}
		$post = array();
		if ( 'POST' === $method ) {
			foreach ( array( 'token', 'csrf', 'seen', 'mode', 'coupon' ) as $field ) {
				if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					$post[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security
				}
			}
		}
		$headers = array();
		foreach ( array(
			'origin'         => 'HTTP_ORIGIN',
			'sec-fetch-site' => 'HTTP_SEC_FETCH_SITE',
		) as $name => $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$headers[ $name ] = strtolower( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security
			}
		}
		$out = $this->respond( $method, $path, $post, $headers );
		if ( null === $out ) {
			return;
		}
		status_header( $out['status'] );
		foreach ( $out['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( 'HEAD' !== $method ) {
			echo $out['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- HTML armado por la vista con esc_html y esc_attr.
		}
		exit;
	}

	/**
	 * Respuesta sin cuerpo con las cabeceras de seguridad de la página.
	 *
	 * @param int $status Estado HTTP.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function plain( int $status ): array {
		return array(
			'status'  => $status,
			'headers' => array(
				'Cache-Control'   => 'no-store, max-age=0',
				'Referrer-Policy' => 'no-referrer',
				'X-Robots-Tag'    => 'noindex, nofollow',
			),
			'body'    => '',
		);
	}

	/**
	 * Envuelve el fragmento de la vista en un documento con la única hoja de estilos permitida.
	 *
	 * @param string $fragment HTML de la vista.
	 */
	private function document( string $fragment ): string {
		return '<!DOCTYPE html><html lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex,nofollow"><title>Tu selección de BSC</title>'
			. '<link rel="stylesheet" href="' . htmlspecialchars( $this->css, ENT_QUOTES, 'UTF-8' ) . '"></head><body>' . $fragment . '</body></html>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Documento propio sin cabecera de WordPress.
	}
}
