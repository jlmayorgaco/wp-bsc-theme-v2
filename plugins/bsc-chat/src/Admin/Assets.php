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
			|| ( '' !== Menu::assistant_hook() && Menu::assistant_hook() === $screen->id && current_user_can( Menu::CONFIGURE ) );
	}

	/**
	 * Añade una clase de aislamiento a la pantalla propia.
	 *
	 * @param string $classes Clases actuales del administrador.
	 */
	public static function body_class( string $classes ): string {
		return self::active() ? $classes . ' bsc-chat-screen' : $classes;
	}

	/** Carga hojas y cliente de la bandeja. */
	public static function enqueue(): void {
		if ( ! self::active() ) {
			return;
		}
		$base = get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/';
		wp_enqueue_style( 'bsc-chat-tokens', $base . 'css/tokens.css', array(), '1.0.0' );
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
		foreach ( array( 'list', 'thread' ) as $style ) {
			wp_enqueue_style( 'bsc-chat-' . $style, $base . 'css/' . $style . '.css', array( 'bsc-chat-inbox' ), '1.1.0' );
		}
		$dependencies = array();
		foreach ( array( 'api', 'store', 'sync', 'inbox', 'thread' ) as $script ) {
			$handle = 'bsc-chat-' . $script;
			wp_enqueue_script( $handle, $base . 'js/' . $script . '.js', array(), '1.1.0', true );
			$dependencies[] = $handle;
		}
		wp_enqueue_script( 'bsc-chat-app', $base . 'js/app.js', $dependencies, '1.1.0', true );
	}
}
