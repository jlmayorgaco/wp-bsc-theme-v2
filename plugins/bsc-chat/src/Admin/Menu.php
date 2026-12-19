<?php
/**
 * Entrada de conversaciones en el administrador.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Module;

/** Registra la pantalla cuando el módulo está habilitado. */
final class Menu {
	public const READ      = 'bsc_chat_read';
	public const FOLLOWUPS = 'bsc-chat-followups';
	public const FOLLOWUP  = 'bsc_chat_followup';
	public const SLUG      = 'bsc-chat-inbox';
	public const ASSISTANT = 'bsc-chat-assistant';
	public const CONFIGURE = 'bsc_chat_configure';

	/**
	 * Página de seguimiento registrada por WordPress.
	 *
	 * @var string
	 */
	private static string $followups_hook = '';

	/** Devuelve el identificador de pantalla de la agenda. */
	public static function followups_hook(): string {
		return self::$followups_hook;
	}

	/**
	 * Identificador de la página de configuración.
	 *
	 * @var string
	 */
	private static string $assistant_hook = '';

	/** Devuelve el identificador autorizado de la página de configuración. */
	public static function assistant_hook(): string {
		return self::$assistant_hook;
	}

	/**
	 * Identificador devuelto por WordPress para esta pantalla.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/** Devuelve el identificador de pantalla registrado. */
	public static function hook(): string {
		return self::$hook;
	}

	/** Conecta el menú al administrador. */
	public static function register(): void {
		if ( 'off' !== Module::mode() && function_exists( 'add_action' ) ) {
			add_action( 'admin_menu', array( self::class, 'add_menu' ), 30 );
		}
	}

	/** Añade la entrada bajo BSC con su permiso específico. */
	public static function add_menu(): void {
		if ( 'off' !== Module::mode() && current_user_can( self::READ ) ) {
			$hook       = add_submenu_page( Capabilities::MENU_PARENT, 'Conversaciones', 'Conversaciones', self::READ, self::SLUG, array( self::class, 'render' ) );
			self::$hook = is_string( $hook ) ? $hook : '';
		}
		if ( 'off' !== Module::mode() && current_user_can( self::CONFIGURE ) ) {
			$hook                 = add_submenu_page( Capabilities::MENU_PARENT, 'Asistente BSC', 'Asistente', self::CONFIGURE, self::ASSISTANT, array( self::class, 'assistant' ) );
			self::$assistant_hook = is_string( $hook ) ? $hook : '';
		}
		if ( 'off' !== Module::mode() && current_user_can( self::FOLLOWUP ) ) {
			$hook                 = add_submenu_page( Capabilities::MENU_PARENT, 'Seguimiento BSC', 'Seguimiento', self::FOLLOWUP, self::FOLLOWUPS, array( self::class, 'followups' ) );
			self::$followups_hook = is_string( $hook ) ? $hook : '';
		}
		// Pantallas declaradas con un descriptor en screens/. Cada una exige su propia capacidad.
		foreach ( Screens::accepted() as $slug => $screen ) {
			if ( 'off' !== Module::mode() && current_user_can( $screen['capability'] ) ) {
				$hook = add_submenu_page(
					Capabilities::MENU_PARENT,
					$screen['title'],
					$screen['label'],
					$screen['capability'],
					$slug,
					static function () use ( $slug ): void {
						self::screen( $slug );
					}
				);
				Screens::set_hook( $slug, is_string( $hook ) ? $hook : '' );
			}
		}
	}

	/**
	 * Renderiza una pantalla declarada por descriptor con los datos comunes.
	 *
	 * @param string $slug Slug del descriptor aceptado.
	 */
	public static function screen( string $slug ): void {
		$screen = Screens::accepted()[ $slug ] ?? null;
		if ( null === $screen || 'off' === Module::mode() || ! current_user_can( $screen['capability'] ) ) {
			return;
		}
		$mode     = Module::mode();
		$rest_url = rest_url( 'bsc-chat/v1/' );
		$nonce    = wp_create_nonce( 'wp_rest' );
		$back_url = admin_url( 'index.php' );
		require Screens::root() . '/' . $screen['view'];
	}

	/** Renderiza la agenda y omite los controles sin permiso. */
	public static function followups(): void {
		if ( 'off' === Module::mode() || ! current_user_can( self::FOLLOWUP ) ) {
			return;
		}
		$mode          = Module::mode();
		$rest_url      = rest_url( 'bsc-chat/v1/' );
		$nonce         = wp_create_nonce( 'wp_rest' );
		$back_url      = admin_url( 'index.php' );
		$inbox_url     = current_user_can( self::READ ) ? admin_url( 'admin.php?page=' . self::SLUG ) : '';
		$can_configure = current_user_can( self::CONFIGURE );
		$assistant_url = $can_configure ? admin_url( 'admin.php?page=' . self::ASSISTANT ) : '';
		require dirname( __DIR__, 2 ) . '/views/followups.php';
	}

	/** Renderiza la configuración con la sesión actual. */
	public static function assistant(): void {
		if ( 'off' === Module::mode() || ! current_user_can( self::CONFIGURE ) ) {
			return;
		}
		$mode          = Module::mode();
		$rest_url      = rest_url( 'bsc-chat/v1/' );
		$nonce         = wp_create_nonce( 'wp_rest' );
		$back_url      = admin_url( 'index.php' );
		$inbox_url     = current_user_can( self::READ ) ? admin_url( 'admin.php?page=' . self::SLUG ) : '';
		$followups_url = current_user_can( self::FOLLOWUP ) ? admin_url( 'admin.php?page=' . self::FOLLOWUPS ) : '';
		require dirname( __DIR__, 2 ) . '/views/assistant.php';
	}

	/** Renderiza únicamente la estructura autorizada. */
	public static function render(): void {
		if ( ! current_user_can( self::READ ) || 'off' === Module::mode() ) {
			return;
		}
		$capabilities = array_values( array_filter( Capabilities::ALL, 'current_user_can' ) );
		$mode         = Module::mode();
		$rest_url     = rest_url( 'bsc-chat/v1/' );
		$nonce        = wp_create_nonce( 'wp_rest' );
		$back_url     = admin_url( 'index.php' );
		$destinations = array();
		foreach ( array(
			'bsc-chat-assistant' => array( 'Asistente', self::CONFIGURE ),
			self::FOLLOWUPS      => array( 'Seguimiento', self::FOLLOWUP ),
		) as $slug => $destination ) {
			if ( in_array( $destination[1], $capabilities, true ) && get_plugin_page_hook( $slug, Capabilities::MENU_PARENT ) ) {
				$destinations[] = array(
					'label' => $destination[0],
					'slug'  => $slug,
				);
			}
		}
		require dirname( __DIR__, 2 ) . '/views/inbox.php';
	}
}
