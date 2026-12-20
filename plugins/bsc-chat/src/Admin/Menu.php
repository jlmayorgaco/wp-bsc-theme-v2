<?php
/**
 * Entrada de Chat BSC en el administrador.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Module;

/** Registra la entrada de Chat BSC cuando el módulo está habilitado. */
final class Menu {
	public const READ      = 'bsc_chat_read';
	public const FOLLOWUPS = 'bsc-chat-followups';
	public const FOLLOWUP  = 'bsc_chat_followup';
	public const SLUG      = 'bsc-chat-inbox';
	public const ASSISTANT = 'bsc-chat-assistant';
	public const CONFIGURE = 'bsc_chat_configure';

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
	 * Registra la entrada del módulo: una sola, «Chat BSC», bajo BSC.
	 *
	 * Es la aplicación de una sola página (App, APP01). Desde APP05 las vistas PHP de Conversaciones, Asistente, Seguimiento,
	 * Inicio, Acciones internas, Ajustes y Equipo no existen: su `admin.php?page=<slug>` redirige a la aplicación. Lo que sí
	 * se registra son las pantallas declaradas con un descriptor en `screens/` (F09), ocultas, con su capacidad. Si la
	 * aplicación no existe para esta persona, la primera de ellas hace de entrada.
	 */
	public static function add_menu(): void {
		self::$entry  = '';
		self::$pages  = array();
		self::$titles = array();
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
		// APP05 retiró las vistas PHP: esas páginas ya no se registran, pero la redirección corre antes de que WordPress compruebe la página.
		if ( '' !== $app ) {
			App::redirect_legacy_inbox();
			// APP03: las cinco pantallas PHP del Asistente llevan a su ruta de la aplicación.
			App::redirect_legacy_assistant();
			// APP04: canales, proveedores, auditoría y privacidad, y horarios del equipo llevan a su ruta de la aplicación.
			App::redirect_legacy_settings();
			// APP05: seguimiento, acciones internas e inicio llevan a su ruta de la aplicación.
			App::redirect_legacy_automations();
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
}
