<?php
/**
 * Página del QR de una sesión de taller: pública para ver, privada para registrar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Admin\WorkshopKits;
use BSC\Chat\Application\Workshops\CheckIn;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Adaptador de entrada del QR. Listo para que el módulo lo enganche en una ruta; no registra nada por sí mismo.
 *
 * - GET con el código: muestra el taller y el horario. Nunca registra asistencia. Un código inválido, de una plaza cancelada o
 *   sin pago recibe la misma respuesta 404, sin pistas.
 * - POST (código en el cuerpo, no en la URL): solo personal autorizado con sesión, desafío de sesión y origen exacto. Registra la
 *   asistencia una sola vez y muestra el resultado.
 * - El código viaja cifrado y opaco: la página no repite nombre, correo, teléfono ni número de pedido.
 * - Cabeceras sin caché, sin referer, sin indexación ni incrustación; solo la hoja de estilos `customer.css` del mismo origen.
 */
final readonly class WorkshopPage {
	/** Segmento de la ruta pública: `<tienda>/bsc-taller/`. */
	public const SEGMENT = 'bsc-taller';

	/** Forma del código en la ruta. */
	private const SHAPE = '/^[A-Za-z0-9_-]{60,240}$/D';

	/**
	 * Fija las rutas y las funciones que el servidor controla.
	 *
	 * @param CheckIn $check Caso de uso.
	 * @param Closure $enabled Devuelve false cuando el módulo está apagado.
	 * @param Closure $staff Persona y equipo de la sesión actual, o ceros.
	 * @param Closure $csrf_make Desafío de la sesión del personal.
	 * @param Closure $csrf_ok Valida el desafío.
	 * @param Closure $allow Limitador de intentos por clave del cliente.
	 * @param string  $page_url URL limpia de la página, sin código.
	 * @param string  $css URL de `customer.css`, del mismo origen.
	 * @param WorkshopKits|null $kits Entrega del kit (TAL05). Sin ella la página solo registra asistencia.
	 * @phpstan-param Closure():bool $enabled
	 * @phpstan-param Closure():array{user:int,team:int} $staff
	 * @phpstan-param Closure():string $csrf_make
	 * @phpstan-param Closure(string):bool $csrf_ok
	 * @phpstan-param Closure(string):bool $allow
	 * @throws InvalidArgumentException Si las URL no son seguras.
	 */
	public function __construct(
		private CheckIn $check,
		private Closure $enabled,
		private Closure $staff,
		private Closure $csrf_make,
		private Closure $csrf_ok,
		private Closure $allow,
		private string $page_url,
		private string $css,
		private ?WorkshopKits $kits = null
	) {
		foreach ( array( $page_url, $css ) as $url ) {
			if ( 1 !== preg_match( '~^https://[a-zA-Z0-9.-]{1,128}(?::[0-9]{1,5})?(?:/[^\s?#<>"\']*)?$~D', $url ) ) {
				throw new InvalidArgumentException( 'invalid_workshop_page' );
			}
		}
	}

	/**
	 * Atiende una petición ya separada por la ruta.
	 *
	 * @param string               $method GET o POST.
	 * @param string               $code Código de la ruta (solo GET).
	 * @param array<string,string> $post Campos del formulario.
	 * @param array<string,string> $headers Cabeceras en minúscula.
	 * @param string               $client Clave anónima del cliente para el limitador.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public function handle( string $method, #[SensitiveParameter] string $code, array $post, array $headers, string $client ): array {
		if ( ! ( $this->enabled )() ) {
			return $this->reply( 404, '' );
		}
		if ( ! ( $this->allow )( hash( 'sha256', $client ) ) ) {
			return $this->reply( 429, '' );
		}
		if ( 'GET' !== $method && 'POST' !== $method ) {
			return $this->reply( 405, '', array( 'Allow' => 'GET, POST' ) );
		}
		if ( 'POST' === $method ) {
			return $this->register( $post, $headers );
		}
		$view = 1 === preg_match( self::SHAPE, $code ) ? $this->check->preview( $code ) : array( 'status' => 'unavailable' );
		if ( 'ok' !== $view['status'] ) {
			return $this->reply( 404, $this->document( '<p role="alert">Este código ya no está disponible. Pregunta al equipo de BSC.</p>' ) );
		}
		$staff = ( $this->staff )();
		$body  = '<p>' . self::esc( $view['title'] ) . '</p><p>' . self::esc( $view['label'] ) . '</p>'
			. '<p>Muestra este código al equipo de BSC en la entrada. Escanearlo no registra tu asistencia.</p>';
		if ( $this->check->can_confirm( $staff['user'], $staff['team'] ) ) {
			$body .= $this->staff_panel( $code, $staff );
		}
		return $this->reply( 200, $this->document( $body ) );
	}

	/**
	 * Registra la asistencia desde un POST del personal.
	 *
	 * @param array<string,string> $post Campos.
	 * @param array<string,string> $headers Cabeceras.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function register( array $post, array $headers ): array {
		$staff = ( $this->staff )();
		if ( ! $this->same_origin( $headers ) || true !== ( $this->csrf_ok )( (string) ( $post['csrf'] ?? '' ) ) ) {
			return $this->reply( 403, '' );
		}
		$action = (string) ( $post['action'] ?? '' );
		if ( null !== $this->kits && in_array( $action, array( 'kit', 'kit_revert' ), true ) ) {
			return $this->kit_reply( 'kit' === $action ? 'deliver' : 'revert', $post, $staff );
		}
		$count   = (string) ( $post['present'] ?? '' );
		$present = 1 === preg_match( '/^[1-9][0-9]?$/D', $count ) ? (int) $count : 0;
		$result  = $this->check->confirm( (string) ( $post['code'] ?? '' ), $staff['user'], $staff['team'], $present );
		$status  = match ( $result['status'] ) {
			'recorded', 'duplicate' => 200,
			'denied' => 403,
			'invalid', 'off' => 404,
			'failed' => 503,
			default => 409,
		};
		$text = match ( $result['status'] ) {
			'recorded' => 'Asistencia registrada.',
			'duplicate' => 'La asistencia de esta plaza ya estaba registrada.',
			'not_confirmed' => 'Esta plaza no está confirmada. No se registró nada.',
			'outside_window' => 'Fuera del horario de la sesión. No se registró nada.',
			'failed' => 'No pudimos registrar. Intenta de nuevo.',
			default => 'No se pudo registrar.',
		};
		$body = '<p role="status">' . self::esc( $text ) . '</p>';
		if ( in_array( $result['status'], array( 'recorded', 'duplicate' ), true ) ) {
			$body .= '<p>' . self::esc( $result['title'] ) . ' · ' . self::esc( $result['label'] ) . '</p><p>Personas: ' . $result['present'] . ' de ' . $result['seats'] . '</p>';
			if ( $result['physical'] > 0 ) {
				$body .= '<p>El pedido incluye productos físicos: revisa el retiro por separado.</p>';
			}
		}
		return $this->reply( $status, $this->document( $body ) );
	}

	/**
	 * Entrega o corrige el kit desde un POST del personal (el origen y el desafío ya se comprobaron).
	 *
	 * @param string               $op `deliver` o `revert`.
	 * @param array<string,string> $post Campos.
	 * @param array{user:int,team:int} $staff Persona y equipo.
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private function kit_reply( string $op, array $post, array $staff ): array {
		$result = $this->kits?->act( $op, (string) ( $post['code'] ?? '' ), $staff['user'], $staff['team'], (string) ( $post['csrf'] ?? '' ) );
		if ( null === $result ) {
			return $this->reply( 404, '' );
		}
		$status = match ( $result['status'] ) {
			'delivered', 'duplicate', 'reverted', 'not_delivered' => 200,
			'denied' => 403,
			'invalid', 'off' => 404,
			'failed' => 503,
			default => 409,
		};
		$text = match ( $result['status'] ) {
			'delivered' => 'Kit entregado.',
			'duplicate' => 'El kit de esta plaza ya estaba entregado. No se descontó inventario otra vez.',
			'reverted' => 'Entrega corregida: el inventario volvió a la tienda. Se puede entregar de nuevo.',
			'not_delivered' => 'Este kit no estaba entregado. No se cambió nada.',
			'no_attendance' => 'Registra primero la asistencia. No se entregó nada.',
			'no_kit' => 'Esta sesión no tiene kit. No se entregó nada.',
			'out_of_stock' => 'No hay inventario suficiente para el kit. No se entregó nada.',
			'not_confirmed' => 'Esta plaza no está confirmada. No se entregó nada.',
			'failed' => 'No pudimos registrar. Intenta de nuevo.',
			default => 'No se pudo completar.',
		};
		$body = '<p role="status">' . self::esc( $text ) . '</p>';
		if ( '' !== $result['title'] && in_array( $result['status'], array( 'delivered', 'duplicate', 'reverted', 'not_delivered' ), true ) ) {
			$body .= '<p>' . self::esc( $result['title'] ) . ' · ' . self::esc( $result['label'] ) . '</p>';
		}
		return $this->reply( $status, $this->document( $body ) );
	}

	/**
	 * Formularios del personal: asistencia y, si la plaza ya asistió, entrega o corrección del kit.
	 *
	 * @param string                   $code Código del QR.
	 * @param array{user:int,team:int} $staff Persona y equipo.
	 */
	private function staff_panel( #[SensitiveParameter] string $code, array $staff ): string {
		$state = $this->kits?->state( $code, $staff['user'], $staff['team'] );
		$form  = function ( string $action, string $label, string $extra = '' ) use ( $code ): string {
			return '<form method="post" action="' . self::esc( $this->page_url ) . '"><input type="hidden" name="code" value="' . self::esc( $code ) . '">'
				. '<input type="hidden" name="csrf" value="' . self::esc( ( $this->csrf_make )() ) . '"><input type="hidden" name="action" value="' . $action . '">'
				. $extra . '<button type="submit">' . $label . '</button></form>';
		};
		$entry = $form( 'attend', 'Registrar asistencia', '<label>Personas que llegaron (vacío: todas) <input type="number" name="present" min="1" max="20"></label>' );
		if ( null === $state || 'ok' !== $state['status'] ) {
			return $entry;
		}
		if ( ! $state['attended'] ) {
			return $entry;
		}
		$html = '<p>Asistencia registrada: ' . $state['present'] . ' persona(s).</p>';
		if ( ! $state['configured'] ) {
			return $html . '<p>Esta sesión no tiene kit.</p>';
		}
		return $html . ( 'delivered' === $state['kit']
			? '<p>Kit entregado.</p>' . $form( 'kit_revert', 'Corregir entrega (devolver al inventario)' )
			: $form( 'kit', 'Entregar kit' ) );
	}

	/**
	 * Origen exacto de la tienda derivado de la URL de la página.
	 */
	private function expected_origin(): string {
		preg_match( '~^https://([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?~', $this->page_url, $m );
		$port = isset( $m[2] ) && '443' !== $m[2] ? ':' . $m[2] : '';
		return 'https://' . strtolower( $m[1] ?? '' ) . $port;
	}

	/**
	 * Rechaza envíos desde otro sitio. Con Origin se exige el origen exacto; `null` solo vale con Sec-Fetch-Site same-origin.
	 *
	 * @param array<string,string> $headers Cabeceras.
	 */
	private function same_origin( array $headers ): bool {
		$site   = $headers['sec-fetch-site'] ?? '';
		$origin = $headers['origin'] ?? '';
		if ( 'cross-site' === $site || ( 'same-site' === $site && '' === $origin ) ) {
			return false;
		}
		if ( 'null' === $origin ) {
			return 'same-origin' === $site;
		}
		return '' === $origin || hash_equals( $this->expected_origin(), strtolower( $origin ) );
	}

	/**
	 * Documento completo con la hoja de estilos del mismo origen.
	 *
	 * @param string $body HTML ya escapado.
	 */
	private function document( string $body ): string {
		$sheet = '<link rel="stylesheet" href="' . self::esc( $this->css ) . '">'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Página aislada sin WordPress: CSP solo admite esta hoja del mismo origen.
		return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow"><title>BSC · Taller</title>' . $sheet . '</head>'
			. '<body><main class="bsc-cart-review"><h1>Tu taller en BSC</h1>' . $body . '</main></body></html>';
	}

	/**
	 * Escapa texto para HTML.
	 *
	 * @param string $text Texto.
	 */
	private static function esc( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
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
