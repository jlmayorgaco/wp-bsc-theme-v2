<?php
/**
 * Recursos exclusivos de la bandeja.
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
		return ( '' !== Menu::hook() && Menu::hook() === $screen->id && current_user_can( Menu::READ ) )
			|| ( '' !== Menu::followups_hook() && Menu::followups_hook() === $screen->id && current_user_can( Menu::FOLLOWUP ) )
			|| ( '' !== Menu::assistant_hook() && Menu::assistant_hook() === $screen->id && current_user_can( Menu::CONFIGURE ) )
			|| self::declared( $screen->id ) !== null;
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
		$base  = get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/';
		$asset = App::asset();
		wp_enqueue_style( 'bsc-chat-tokens', $base . 'css/tokens.css', array(), '1.0.0' );
		wp_enqueue_style( 'bsc-chat-spa', $base . 'css/app.css', array( 'bsc-chat-tokens' ), $asset['version'] );
		wp_enqueue_script( 'bsc-chat-spa', $base . 'app/app.js', $asset['dependencies'], $asset['version'], true );
	}

	/** Carga hojas y cliente de la bandeja. */
	public static function enqueue(): void {
		if ( self::app() ) {
			self::enqueue_app();
			return;
		}
		if ( ! self::active() ) {
			return;
		}
		$base = get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/';
		wp_enqueue_style( 'bsc-chat-tokens', $base . 'css/tokens.css', array(), '1.0.0' );
		$declared = self::declared( get_current_screen()->id );
		if ( null !== $declared ) {
			self::enqueue_declared( $declared );
			return;
		}
		if ( get_current_screen()->id === Menu::followups_hook() ) {
			wp_enqueue_style( 'bsc-chat-followups', $base . 'css/followups.css', array( 'bsc-chat-tokens' ), '1.0.0' );
			wp_enqueue_script( 'bsc-chat-api', $base . 'js/api.js', array(), '1.0.0', true );
			wp_enqueue_script( 'bsc-chat-followups', $base . 'js/followups.js', array( 'bsc-chat-api' ), '1.0.0', true );
			return;
		}
		if ( get_current_screen()->id === Menu::assistant_hook() ) {
			wp_enqueue_style( 'bsc-chat-assistant', $base . 'css/assistant.css', array( 'bsc-chat-tokens' ), '1.0.0' );
			wp_enqueue_script( 'bsc-chat-api', $base . 'js/api.js', array(), '1.0.0', true );
			wp_enqueue_script( 'bsc-chat-assistant', $base . 'js/assistant.js', array( 'bsc-chat-api' ), '1.0.0', true );
			return;
		}
		wp_enqueue_style( 'bsc-chat-inbox', $base . 'css/inbox.css', array( 'bsc-chat-tokens' ), '1.0.0' );
		foreach ( array( 'list', 'thread', 'responsive' ) as $style ) {
			wp_enqueue_style( 'bsc-chat-' . $style, $base . 'css/' . $style . '.css', array( 'bsc-chat-inbox' ), '1.1.0' );
		}
		$dependencies = array();
		foreach ( array( 'api', 'store', 'sync', 'inbox', 'thread', 'navigation' ) as $script ) {
			$handle = 'bsc-chat-' . $script;
			wp_enqueue_script( $handle, $base . 'js/' . $script . '.js', array(), '1.1.0', true );
			$dependencies[] = $handle;
		}
		wp_enqueue_script( 'bsc-chat-app', $base . 'js/app.js', $dependencies, '1.1.0', true );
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
