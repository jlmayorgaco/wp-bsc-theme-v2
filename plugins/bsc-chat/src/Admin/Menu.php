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

	/**
	 * Slug de la pantalla visible en el menú lateral, o vacío si no hay ninguna.
	 *
	 * @var string
	 */
	private static string $entry = '';

	/** Slug de la única entrada que el menú lateral muestra bajo BSC. */
	public static function entry(): string {
		return self::$entry;
	}

	/** Conecta el menú al administrador. */
	public static function register(): void {
		if ( 'off' !== Module::mode() && function_exists( 'add_action' ) ) {
			add_action( 'admin_menu', array( self::class, 'add_menu' ), 30 );
		}
	}

	/**
	 * Marca BSC como menú activo en cualquier pantalla del módulo.
	 *
	 * Las pantallas ocultas se registran sin menú padre, así que WordPress no sabría cuál resaltar.
	 *
	 * @param mixed $parent_file Menú padre que calculó WordPress.
	 * @return mixed
	 */
	public static function parent_file( mixed $parent_file ): mixed {
		return self::is_module_screen() ? Capabilities::MENU_PARENT : $parent_file;
	}

	/**
	 * Resalta «Chat BSC» en cualquier pantalla del módulo.
	 *
	 * @param mixed $submenu_file Submenú que calculó WordPress.
	 * @return mixed
	 */
	public static function submenu_file( mixed $submenu_file ): mixed {
		return self::is_module_screen() && '' !== self::$entry ? self::$entry : $submenu_file;
	}

	/** Indica si la página actual del administrador es una pantalla registrada del módulo. */
	private static function is_module_screen(): bool {
		$page = $GLOBALS['plugin_page'] ?? '';
		return is_string( $page ) && '' !== $page && '' !== self::$entry && in_array( $page, self::$pages, true );
	}

	/**
	 * Título de cada pantalla registrada, para la pestaña del navegador.
	 *
	 * @var array<string,string>
	 */
	private static array $titles = array();

	/**
	 * Completa el título de la pestaña en las pantallas ocultas.
	 *
	 * WordPress no calcula el título de una página registrada sin menú padre y deja la pestaña
	 * sin nombre. Aquí se antepone el título de la pantalla.
	 *
	 * @param mixed $admin_title Título completo calculado por WordPress.
	 * @param mixed $title       Título de la página, vacío en las pantallas ocultas.
	 * @return mixed
	 */
	public static function admin_title( mixed $admin_title, mixed $title = '' ): mixed {
		$page = $GLOBALS['plugin_page'] ?? '';
		if ( ! is_string( $admin_title ) || ( is_string( $title ) && '' !== trim( $title ) ) || ! self::is_module_screen() || ! is_string( $page ) || ! isset( self::$titles[ $page ] ) ) {
			return $admin_title;
		}
		return self::$titles[ $page ] . ' · Chat BSC' . $admin_title;
	}

	/**
	 * Slugs registrados para la persona actual.
	 *
	 * @var list<string>
	 */
	private static array $pages = array();

	/**
	 * Registra las pantallas del módulo con una sola entrada visible bajo BSC.
	 *
	 * Todas conservan su slug, su capacidad y su función de salida. Solo una cuelga de BSC y se llama
	 * «Chat BSC»: la aplicación de una sola página (App, APP01) y, donde la clase no existe, la pantalla de
	 * entrada (Inicio o la primera permitida). Las demás se registran sin menú padre, de modo que
	 * `admin.php?page=<slug>` sigue funcionando, el permiso se exige igual y `get_plugin_page_hook()` las
	 * resuelve, pero el lateral no las lista.
	 */
	public static function add_menu(): void {
		self::$entry          = '';
		self::$pages          = array();
		self::$titles         = array();
		self::$hook           = '';
		self::$assistant_hook = '';
		self::$followups_hook = '';
		if ( class_exists( App::class ) ) {
			App::reset();
		}
		if ( 'off' === Module::mode() ) {
			return;
		}
		$entry = Screens::entry();
		// La entrada visible es la aplicación (APP01) cuando existe; si no, la primera pantalla permitida (ADM21).
		// `class_exists` evita cargar la aplicación en un arranque que no la incluye.
		$app   = '' !== $entry && class_exists( App::class ) ? App::add_page() : '';
		$show  = static function ( string $slug, string $title, string $label ) use ( $entry, $app ): array {
			return '' === $app && $slug === $entry ? array( Capabilities::MENU_PARENT, $title, 'Chat BSC' ) : array( '', $title, $label );
		};
		$added = static function ( string $slug, mixed $hook, string $title = '' ) use ( $entry, $app ): string {
			if ( '' === $app && $slug === $entry ) {
				self::$entry = $slug;
			}
			self::$pages[] = $slug;
			if ( '' !== $title ) {
				self::$titles[ $slug ] = $title;
			}
			return is_string( $hook ) ? $hook : '';
		};
		if ( current_user_can( self::READ ) ) {
			list( $parent, $title, $label ) = $show( self::SLUG, 'Conversaciones', 'Conversaciones' );
			self::$hook                     = $added( self::SLUG, add_submenu_page( $parent, $title, $label, self::READ, self::SLUG, array( self::class, 'render' ) ), $title );
		}
		if ( current_user_can( self::CONFIGURE ) ) {
			list( $parent, $title, $label ) = $show( self::ASSISTANT, 'Asistente BSC', 'Asistente' );
			self::$assistant_hook           = $added( self::ASSISTANT, add_submenu_page( $parent, $title, $label, self::CONFIGURE, self::ASSISTANT, array( self::class, 'assistant' ) ), $title );
		}
		if ( current_user_can( self::FOLLOWUP ) ) {
			list( $parent, $title, $label ) = $show( self::FOLLOWUPS, 'Seguimiento BSC', 'Seguimiento' );
			self::$followups_hook           = $added( self::FOLLOWUPS, add_submenu_page( $parent, $title, $label, self::FOLLOWUP, self::FOLLOWUPS, array( self::class, 'followups' ) ), $title );
		}
		// Pantallas declaradas con un descriptor en screens/. Cada una exige su propia capacidad.
		foreach ( Screens::accepted() as $slug => $screen ) {
			if ( current_user_can( $screen['capability'] ) ) {
				list( $parent, $title, $label ) = $show( $slug, $screen['title'], $screen['label'] );
				$hook                           = $added(
					$slug,
					add_submenu_page(
						$parent,
						$title,
						$label,
						$screen['capability'],
						$slug,
						static function () use ( $slug ): void {
							self::screen( $slug );
						}
					),
					$title
				);
				Screens::set_hook( $slug, $hook );
			}
		}
		if ( '' !== $app ) {
			self::$entry   = App::SLUG;
			self::$pages[] = App::SLUG;
		}
		// Los filtros de resaltado se enganchan aquí, no en el arranque: solo existen si hay una entrada que resaltar.
		if ( '' !== self::$entry && function_exists( 'add_filter' ) ) {
			add_filter( 'parent_file', array( self::class, 'parent_file' ) );
			add_filter( 'submenu_file', array( self::class, 'submenu_file' ) );
			add_filter( 'admin_title', array( self::class, 'admin_title' ), 10, 2 );
		}
		// APP02: la bandeja PHP anterior lleva a la aplicación. Va aquí y no en un gancho nuevo: la lista de ganchos del módulo es exacta (F01).
		if ( '' !== $app ) {
			App::redirect_legacy_inbox();
			// APP03: las cinco pantallas PHP del Asistente llevan a su ruta de la aplicación.
			App::redirect_legacy_assistant();
			// APP04: canales, proveedores, auditoría y privacidad, y horarios del equipo llevan a su ruta de la aplicación.
			App::redirect_legacy_settings();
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
			self::ASSISTANT => array( 'Asistente', self::CONFIGURE ),
			self::FOLLOWUPS => array( 'Seguimiento', self::FOLLOWUP ),
		) as $slug => $destination ) {
			// Las pantallas están registradas aunque no cuelguen del lateral (ADM21): basta que esta persona las tenga.
			if ( in_array( $destination[1], $capabilities, true ) && in_array( $slug, self::$pages, true ) ) {
				$destinations[] = array(
					'label' => $destination[0],
					'slug'  => $slug,
				);
			}
		}
		require dirname( __DIR__, 2 ) . '/views/inbox.php';
	}
}
