<?php
/**
 * Recursos de la aplicación y de las pantallas declaradas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Module;

/** Encola recursos solo en la pantalla autorizada. */
final class Assets {
	/** Registra los hooks de recursos. */
	public static function register(): void {
		if ( 'off' !== Module::mode() && function_exists( 'add_action' ) ) {
			add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
			add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		}
	}

	/** Comprueba la pantalla y el permiso actual. */
	private static function active(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'off' === Module::mode() ) {
			return false;
		}
		return self::declared( $screen->id ) !== null;
	}

	/**
	 * Descriptor de la pantalla declarada que el usuario actual puede ver.
	 *
	 * @param string $screen_id Identificador de pantalla de WordPress.
	 * @return array<string,mixed>|null
	 */
	private static function declared( string $screen_id ): ?array {
		$screen = Screens::for_hook( $screen_id );
		return null !== $screen && current_user_can( $screen['capability'] ) ? $screen : null;
	}

	/**
	 * Añade una clase de aislamiento a la pantalla propia.
	 *
	 * @param string $classes Clases actuales del administrador.
	 */
	public static function body_class( string $classes ): string {
		return self::active() ? $classes . ' bsc-chat-screen' : $classes;
	}

	/** Indica si la pantalla actual es la aplicación de una sola página (APP01). */
	private static function app(): bool {
		return class_exists( App::class ) && App::is_screen();
	}

	/**
	 * Carga el paquete compilado y su hoja, solo en la página de la aplicación.
	 *
	 * No añade la clase `bsc-chat-screen`: esa clase oculta el lateral y la barra de WordPress, y la aplicación
	 * vive dentro de ellos.
	 */
	private static function enqueue_app(): void {
		// LocalWP puede reciclar php-cgi al cargar la pantalla. Los ficheros estáticos
		// de WordPress evitan que load-scripts.php y load-styles.php dependan del proceso.
		if ( ! defined( 'CONCATENATE_SCRIPTS' ) && function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			$GLOBALS['concatenate_scripts'] = false;
		}
		$base  = get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/';
		$asset = App::asset();
		$css   = Screens::root() . '/assets/css/';
		wp_enqueue_style( 'bsc-chat-tokens', $base . 'css/tokens.css', array(), self::version( $css . 'tokens.css' ) );
		wp_enqueue_style( 'bsc-chat-spa', $base . 'css/app.css', array( 'bsc-chat-tokens' ), self::version( $css . 'app.css' ) );
		// CNX06/UX14: suscripción a avisos y registro del worker. Va antes del paquete, que lo usa desde Inicio.
		wp_enqueue_script( 'bsc-chat-notify', $base . 'js/notify.js', array(), self::version( Screens::root() . '/assets/js/notify.js' ), true );
		if ( function_exists( 'wp_add_inline_script' ) && Manifest::allowed() ) {
			wp_add_inline_script( 'bsc-chat-notify', 'window.bscChatDevice = ' . json_encode( Manifest::device_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR ) . ';', 'before' );
		}
		wp_enqueue_script( 'bsc-chat-spa', $base . 'app/app.js', $asset['dependencies'], $asset['version'], true );
		// PERF01: lo que WordPress y WooCommerce encolan para sus propias pantallas se retira al final, cuando ya todos encolaron.
		if ( function_exists( 'add_action' ) ) {
			add_action( 'admin_enqueue_scripts', array( self::class, 'trim_app' ), PHP_INT_MAX );
		}
	}

	/**
	 * Scripts de WordPress y WooCommerce que la aplicación no usa, por handle.
	 *
	 * La paleta de comandos de WordPress (`wp-commands`, `wp-core-commands`) y la de WooCommerce arrastran el editor de
	 * bloques, `core-data`, `components` y `rich-text`: unos 980 KB de los 1.277 KB que cargaba la pantalla. La aplicación
	 * solo depende de `wp-element` y `wp-api-fetch` (assets/app/app.asset.php). La barra de administración sigue entera:
	 * el botón de la paleta solo se dibuja si `wp-core-commands` está encolado, así que desaparece con ella.
	 *
	 * @var list<string>
	 */
	public const APP_UNUSED = array(
		'wp-commands',
		'wp-core-commands',
		'wp-abilities',
		'wc-admin-command-palette',
		'wc-admin-command-palette-analytics',
		'wc-entities',
	);

	/**
	 * Desencola y desregistra los scripts sobrantes, solo en la pantalla de la aplicación.
	 *
	 * Se desregistra solo lo que ningún script que se conserva necesita: si alguno lo pidiera, WordPress lo dejaría fuera
	 * en silencio. Por eso se comprueba contra las dependencias de lo que sigue encolado.
	 */
	public static function trim_app(): void {
		if ( ! self::app() || ! function_exists( 'wp_scripts' ) ) {
			return;
		}
		foreach ( self::APP_UNUSED as $handle ) {
			wp_dequeue_script( $handle );
		}
		$scripts = wp_scripts();
		$needed  = array();
		foreach ( $scripts->queue as $handle ) {
			$needed[] = $handle;
			foreach ( self::dependencies( $scripts, $handle ) as $dependency ) {
				$needed[] = $dependency;
			}
		}
		foreach ( self::APP_UNUSED as $handle ) {
			if ( ! in_array( $handle, $needed, true ) ) {
				wp_deregister_script( $handle );
			}
		}
	}

	/**
	 * Dependencias directas e indirectas de un script registrado.
	 *
	 * @param \WP_Scripts $scripts Registro de scripts.
	 * @param string      $handle Handle de partida.
	 * @return list<string>
	 */
	private static function dependencies( \WP_Scripts $scripts, string $handle ): array {
		$found = array();
		$todo  = array( $handle );
		while ( array() !== $todo ) {
			$current = array_pop( $todo );
			foreach ( $scripts->registered[ $current ]->deps ?? array() as $dependency ) {
				if ( ! in_array( $dependency, $found, true ) ) {
					$found[] = $dependency;
					$todo[]  = $dependency;
				}
			}
		}
		return $found;
	}

	/** Carga la aplicación o, en una pantalla declarada, sus hojas y scripts. */
	public static function enqueue(): void {
		if ( self::app() ) {
			self::enqueue_app();
			return;
		}
		$declared = self::active() ? self::declared( get_current_screen()->id ) : null;
		if ( null === $declared ) {
			return;
		}
		// Desde APP05 solo las pantallas declaradas con un descriptor traen recursos propios; las vistas PHP anteriores se retiraron.
		wp_enqueue_style( 'bsc-chat-tokens', get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/css/tokens.css', array(), '1.0.0' );
		self::enqueue_declared( $declared );
	}

	/**
	 * Encola los recursos que declara el descriptor, en el orden indicado.
	 *
	 * @param array<string,mixed> $screen Descriptor aceptado.
	 */
	private static function enqueue_declared( array $screen ): void {
		$root = Screens::root() . '/';
		$uri  = get_stylesheet_directory_uri() . '/plugins/bsc-chat/';
		foreach ( $screen['assets']['styles'] as $path ) {
			wp_enqueue_style( self::handle( $screen['slug'], $path ), $uri . $path, array( 'bsc-chat-tokens' ), self::version( $root . $path ) );
		}
		$previous = array();
		foreach ( $screen['assets']['scripts'] as $path ) {
			$handle = self::handle( $screen['slug'], $path );
			wp_enqueue_script( $handle, $uri . $path, $previous, self::version( $root . $path ), true );
			$previous = array( $handle );
		}
	}

	/**
	 * Nombre estable y único del recurso: slug, archivo y huella de la ruta completa.
	 *
	 * @param string $slug Slug de la pantalla.
	 * @param string $path Ruta relativa del recurso.
	 */
	private static function handle( string $slug, string $path ): string {
		return $slug . '-' . pathinfo( $path, PATHINFO_FILENAME ) . '-' . substr( hash( 'sha256', $path ), 0, 8 );
	}

	/**
	 * Versión por fecha de modificación para evitar cachés obsoletas.
	 *
	 * @param string $file Ruta absoluta.
	 */
	private static function version( string $file ): string {
		$time = filemtime( $file );
		return false === $time ? '1.0.0' : (string) $time;
	}
}
