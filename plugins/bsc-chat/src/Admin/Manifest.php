<?php
/**
 * Instalación de la aplicación y entrega de su service worker (CNX06, UX14).
 *
 * El worker y el manifiesto salen por admin-ajax porque un service worker solo puede controlar direcciones bajo su
 * propia ruta: desde la carpeta del tema no alcanzaría wp-admin. Se registra con la dirección de la aplicación como
 * alcance, así que no controla la tienda pública ni otras pantallas del administrador. Ninguna de las dos respuestas
 * lleva datos personales, claves ni nonces.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Module;

/** Manifiesto, worker y limpieza del dispositivo al salir. */
final class Manifest {
	public const WORKER_ACTION   = 'bsc_chat_worker';
	public const MANIFEST_ACTION = 'bsc_chat_manifest';
	/** Prefijo de las cachés del worker (assets/js/notify-worker.js). */
	public const CACHE_PREFIX = 'bsc-chat-static-';
	/** Clave de localStorage con el extremo push de este navegador (assets/js/notify.js). */
	public const ENDPOINT_KEY = 'bsc-chat-push-endpoint';
	private const THEME_COLOR  = '#f7c0cd';
	/** Icono propio. Va dentro del manifiesto: no pide otro archivo ni otra dirección. */
	private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" width="512" height="512">'
		. '<rect width="512" height="512" fill="#f7c0cd"/>'
		. '<path d="M136 148h240a28 28 0 0 1 28 28v136a28 28 0 0 1-28 28H244l-72 56v-56h-36a28 28 0 0 1-28-28V176a28 28 0 0 1 28-28z" fill="#1f1f1f"/>'
		. '<circle cx="192" cy="244" r="22" fill="#fff"/><circle cx="256" cy="244" r="22" fill="#fff"/><circle cx="320" cy="244" r="22" fill="#fff"/>'
		. '</svg>';

	/** Engancha las respuestas. Solo con sesión: no hay variantes `nopriv`. */
	public static function register(): void {
		if ( 'off' === Module::mode() || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'wp_ajax_' . self::WORKER_ACTION, array( self::class, 'serve_worker' ) );
		add_action( 'wp_ajax_' . self::MANIFEST_ACTION, array( self::class, 'serve_manifest' ) );
		add_action( 'admin_head', array( self::class, 'head' ) );
		add_action( 'login_footer', array( self::class, 'signed_out' ) );
	}

	/** Indica si la persona actual puede instalar la aplicación y recibir su worker. */
	public static function allowed(): bool {
		return 'off' !== Module::mode() && function_exists( 'current_user_can' ) && current_user_can( Menu::READ );
	}

	/** Dirección del worker. */
	public static function worker_url(): string {
		return admin_url( 'admin-ajax.php?action=' . self::WORKER_ACTION );
	}

	/**
	 * Lo que la aplicación necesita para registrar el worker: dirección y alcance.
	 *
	 * @return array{workerUrl:string,scope:string}
	 */
	public static function device_config(): array {
		return array(
			'workerUrl' => self::worker_url(),
			'scope'     => App::url(),
		);
	}

	/** Código del worker con su configuración: qué carpeta puede guardar y qué dirección abre un aviso. */
	public static function worker_source(): string {
		$config = array(
			'assets' => get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/',
			'inbox'  => App::url() . '#/conversaciones',
		);
		$script = file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/notify-worker.js' );
		return "'use strict';\nself.BSC_CHAT_WORKER = " . json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR ) . ";\n" . (string) $script;
	}

	/**
	 * Manifiesto de la aplicación instalable.
	 *
	 * El alcance del manifiesto es el sitio para que el acceso de WordPress se abra dentro de la misma ventana. Eso no
	 * da al worker control sobre la tienda: su alcance es solo la dirección de la aplicación.
	 *
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		$icons = array(
			array(
				'src'   => 'data:image/svg+xml,' . rawurlencode( self::ICON_SVG ),
				'sizes' => 'any',
				'type'  => 'image/svg+xml',
			),
		);
		// El icono del sitio, si existe, cubre los navegadores que exigen imágenes de mapa de bits.
		foreach ( array( 192, 512 ) as $size ) {
			$url = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( $size ) : '';
			if ( '' !== $url ) {
				$icons[] = array(
					'src'   => $url,
					'sizes' => $size . 'x' . $size,
				);
			}
		}
		return array(
			'id'               => App::url(),
			'name'             => 'Chat BSC',
			'short_name'       => 'Chat BSC',
			'lang'             => 'es-CO',
			'start_url'        => App::url(),
			'scope'            => site_url( '/' ),
			'display'          => 'standalone',
			'theme_color'      => self::THEME_COLOR,
			'background_color' => '#ffffff',
			'icons'            => $icons,
		);
	}

	/** Responde el worker. El navegador lo revalida siempre (`no-cache`). */
	public static function serve_worker(): void {
		self::respond( 'text/javascript', self::allowed() ? self::worker_source() : null );
	}

	/** Responde el manifiesto. */
	public static function serve_manifest(): void {
		self::respond( 'application/manifest+json', self::allowed() ? (string) json_encode( self::manifest(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) : null );
	}

	/** Enlaza el manifiesto, solo en la pantalla de la aplicación. */
	public static function head(): void {
		if ( ! App::is_screen() || ! self::allowed() ) {
			return;
		}
		// `use-credentials`: el manifiesto solo se entrega con la sesión de WordPress.
		echo '<link rel="manifest" crossorigin="use-credentials" href="' . esc_url( admin_url( 'admin-ajax.php?action=' . self::MANIFEST_ACTION ) ) . '">' . "\n";
		echo '<meta name="theme-color" content="' . esc_attr( self::THEME_COLOR ) . '">' . "\n";
	}

	/** En la pantalla de acceso, tras cerrar sesión: borra lo que el módulo dejó en este navegador. */
	public static function signed_out(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo detecta que WordPress acaba de cerrar la sesión.
		if ( ! isset( $_GET['loggedout'] ) ) {
			return;
		}
		?>
		<script>
		(function () {
			try { localStorage.removeItem(<?php echo json_encode( self::ENDPOINT_KEY, JSON_HEX_TAG ); ?>); } catch (error) {}
			if (window.caches) caches.keys().then(function (keys) {
				keys.filter(function (key) { return key.indexOf(<?php echo json_encode( self::CACHE_PREFIX, JSON_HEX_TAG ); ?>) === 0; }).forEach(function (key) { caches.delete(key); });
			});
			if (navigator.serviceWorker) navigator.serviceWorker.getRegistrations().then(function (list) {
				list.filter(function (registration) { return registration.scope.indexOf(<?php echo json_encode( 'page=' . App::SLUG, JSON_HEX_TAG ); ?>) !== -1; }).forEach(function (registration) {
					if (registration.pushManager) registration.pushManager.getSubscription().then(function (subscription) { if (subscription) subscription.unsubscribe(); });
					if (registration.getNotifications) registration.getNotifications().then(function (shown) { shown.forEach(function (notice) { notice.close(); }); });
				});
			});
		})();
		</script>
		<?php
	}

	/**
	 * Escribe la respuesta y termina.
	 *
	 * @param string      $type Tipo de contenido.
	 * @param string|null $body Cuerpo, o null si la persona no tiene permiso.
	 */
	private static function respond( string $type, ?string $body ): void {
		if ( null === $body ) {
			status_header( 403 );
			exit;
		}
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Cache-Control: no-cache, private' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Código propio y JSON generado, no HTML.
		exit;
	}
}
