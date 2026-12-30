<?php
/**
 * Registro de pantallas del administrador declaradas por descriptor.
 *
 * Cada pantalla nueva se agrega con un archivo propio `screens/<nombre>.php`.
 * No hace falta editar Menu.php ni Assets.php: ambos consultan este registro.
 * El archivo solo hace `return array( ... )`: no declara funciones ni clases.
 *
 * El nombre del archivo es `[a-z0-9]+(-[a-z0-9]+)*` más `.php`, por ejemplo
 * `home.php` o `team.php`. El registro deriva el slug de WordPress como
 * `bsc-chat-<nombre>`; el archivo no repite el prefijo.
 *
 *     return array(
 *         'title'      => 'Informes de atención',   // Obligatoria. Título de la página.
 *         'label'      => 'Informes',               // Opcional. Texto del menú. Por defecto, el título.
 *         'section'    => 'informes',               // Obligatoria. Una de Screens::SECTIONS (PANEL.md).
 *         'capability' => 'bsc_chat_monitor',       // Obligatoria. Una de Capabilities::ALL.
 *         'view'       => 'views/informes.php',     // Obligatoria. Archivo .php dentro de views/.
 *         'order'      => 20,                       // Opcional, 0 a 1000, por defecto 100. Orden dentro de la sección.
 *         'assets'     => array(                    // Obligatoria, puede ir vacía.
 *             'styles'  => array( 'assets/css/informes.css' ),  // Archivos .css dentro de assets/.
 *             'scripts' => array( 'assets/js/informes.js' ),    // Archivos .js dentro de assets/, en orden.
 *         ),
 *     );
 *
 * La clave `slug` es opcional y, si se escribe, debe ser igual al derivado.
 * Reglas. El nombre derivado no coincide con una pantalla propia del módulo
 * (`inbox`, `followups`, `assistant`). La vista y los recursos deben existir
 * dentro del módulo, sin `..`, sin rutas absolutas, sin direcciones web y sin
 * enlaces simbólicos. Claves desconocidas, capacidades ajenas o secciones fuera
 * de las ocho de PANEL.md invalidan el archivo completo. Un archivo inválido se
 * rechaza con su nombre (ver `rejected()`) y el resto sigue funcionando. Retirar
 * el archivo retira la pantalla. Con el módulo apagado nada se monta ni se encola.
 *
 * La vista recibe $mode, $rest_url, $nonce y $back_url. Los recursos se encolan
 * solo en su pantalla y con la capacidad declarada, precedidos por los tokens
 * visuales del módulo, con un nombre único derivado del slug y la ruta.
 *
 * Navegación. `by_section()` devuelve las pantallas de una sección que la
 * persona puede ver, incluidas las tres históricas (Conversaciones, Asistente y
 * Seguimiento), ordenadas por `order` y luego por etiqueta. `navigation()` agrupa
 * las secciones en el orden de PANEL.md, con «inicio» primero y sin secciones
 * vacías. Las pantallas históricas valen 10 de `order`. `label` es el texto corto de
 * la pestaña: sin duplicados dentro de la sección ni nombres técnicos.
 *
 * Menú lateral. Solo una pantalla se ve bajo BSC, con el texto «Chat BSC» (ver
 * `entry()`); el resto se registra oculta y se llega por la navegación propia.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Infrastructure\DescriptorFiles;
use InvalidArgumentException;
use Throwable;

/** Descubre, valida y recuerda los descriptores de pantalla. */
final class Screens {
	/** Las ocho secciones de navegación de PANEL.md, en su orden. «inicio» va primero. */
	public const SECTIONS = array( 'inicio', 'conversaciones', 'campanas', 'automatizaciones', 'asistente', 'informes', 'equipo', 'ajustes' );

	/**
	 * Pantallas propias del módulo: etiqueta, sección y capacidad.
	 *
	 * @var array<string,array{0:string,1:string,2:string}>
	 */
	private const HISTORIC = array(
		Menu::SLUG      => array( 'Conversaciones', 'conversaciones', Menu::READ ),
		Menu::ASSISTANT => array( 'Personalidad', 'asistente', Menu::CONFIGURE ),
		Menu::FOLLOWUPS => array( 'Seguimiento', 'automatizaciones', Menu::FOLLOWUP ),
	);

	/**
	 * Pantallas que ya viven solo en la aplicación (APP05): título, etiqueta, sección, capacidad y orden.
	 *
	 * Su vista PHP, su JS y su CSS se retiraron: no se registran como página de WordPress ni se encolan. Siguen aquí para que
	 * la navegación de la aplicación las liste con su permiso; `App::redirect_legacy_*` lleva su URL antigua a la ruta nueva.
	 * Un descriptor en `screens/` no puede reutilizar estos slugs (ver RESERVED).
	 *
	 * @var array<string,array{0:string,1:string,2:string,3:string,4:int}>
	 */
	private const APP_ONLY = array(
		'bsc-chat-home'       => array( 'Centro de control', 'Inicio', 'inicio', 'bsc_chat_read', 0 ),
		'bsc-chat-campaigns'  => array( 'Campañas', 'Campañas', 'campanas', 'bsc_chat_followup', 10 ),
		'bsc-chat-knowledge'  => array( 'Conocimiento del asistente', 'Conocimiento', 'asistente', 'bsc_chat_configure', 20 ),
		'bsc-chat-playbook'   => array( 'Guías de venta del asistente', 'Guías de venta', 'asistente', 'bsc_chat_configure', 30 ),
		'bsc-chat-autonomy'   => array( 'Autonomía del asistente', 'Autonomía', 'asistente', 'bsc_chat_configure', 40 ),
		'bsc-chat-playground' => array( 'Campo de pruebas del asistente', 'Campo de pruebas', 'asistente', 'bsc_chat_configure', 50 ),
		'bsc-chat-extensions' => array( 'Acciones internas', 'Acciones internas', 'automatizaciones', 'bsc_chat_read', 50 ),
		'bsc-chat-reports'    => array( 'Reportes de campañas y atención', 'Reportes', 'informes', 'bsc_chat_monitor', 10 ),
		'bsc-chat-channels'   => array( 'Activación de canales', 'Canales', 'ajustes', 'bsc_chat_configure', 10 ),
		'bsc-chat-providers'  => array( 'Proveedores', 'Proveedores', 'ajustes', 'bsc_chat_configure', 20 ),
		'bsc-chat-privacy'    => array( 'Auditoría y privacidad', 'Auditoría y privacidad', 'ajustes', 'bsc_chat_configure', 30 ),
		'bsc-chat-team'       => array( 'Equipo', 'Horarios y asignación', 'equipo', 'bsc_chat_assign', 10 ),
	);

	/** Orden por defecto de una pantalla declarada. */
	private const DEFAULT_ORDER = 100;

	private const KEYS      = array( 'slug', 'title', 'label', 'section', 'capability', 'view', 'assets', 'order' );
	private const REQUIRED  = array( 'title', 'section', 'capability', 'view', 'assets' );
	private const RESERVED  = array( Menu::SLUG, Menu::FOLLOWUPS, Menu::ASSISTANT, 'bsc-chat-home', 'bsc-chat-campaigns', 'bsc-chat-knowledge', 'bsc-chat-playbook', 'bsc-chat-autonomy', 'bsc-chat-playground', 'bsc-chat-extensions', 'bsc-chat-reports', 'bsc-chat-channels', 'bsc-chat-providers', 'bsc-chat-privacy', 'bsc-chat-team' );
	private const MAX_ASSET = 10;

	/**
	 * Raíz del módulo cuyo registro está cargado.
	 *
	 * @var string
	 */
	private static string $root = '';

	/**
	 * Pantallas aceptadas por slug.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $accepted = array();

	/**
	 * Motivo de rechazo por nombre de archivo.
	 *
	 * @var array<string,string>
	 */
	private static array $rejected = array();

	/**
	 * Identificador de pantalla que WordPress asignó a cada slug.
	 *
	 * @var array<string,string>
	 */
	private static array $hooks = array();

	/**
	 * Carga el registro desde una raíz de módulo. Sin argumento usa el módulo real.
	 *
	 * @param string|null $root Raíz del módulo.
	 */
	public static function load( ?string $root = null ): void {
		self::support();
		self::$root     = $root ?? dirname( __DIR__, 2 );
		$found          = self::discover( self::$root );
		self::$accepted = $found['accepted'];
		self::$rejected = $found['rejected'];
		self::$hooks    = array();
	}

	/** Raíz del módulo del registro cargado. */
	public static function root(): string {
		self::ensure();
		return self::$root;
	}

	/**
	 * Pantallas declaradas aceptadas, por slug.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function accepted(): array {
		self::ensure();
		return self::$accepted;
	}

	/**
	 * Archivos rechazados y su motivo.
	 *
	 * @return array<string,string>
	 */
	public static function rejected(): array {
		self::ensure();
		return self::$rejected;
	}

	/**
	 * Pantallas de una sección, históricas y declaradas, ordenadas.
	 *
	 * @param string $section Sección de PANEL.md.
	 * @param bool   $allowed_only Solo las que la persona actual puede ver.
	 * @return array<string,array<string,mixed>> Por slug: slug, title, label, section, capability, order, historic.
	 */
	public static function by_section( string $section, bool $allowed_only = true ): array {
		$entries = array();
		foreach ( self::HISTORIC as $slug => $screen ) {
			$entries[ $slug ] = array(
				'slug'       => $slug,
				'title'      => $screen[0],
				'label'      => $screen[0],
				'section'    => $screen[1],
				'capability' => $screen[2],
				'order'      => 10,
				'historic'   => true,
			);
		}
		foreach ( self::APP_ONLY as $slug => $screen ) {
			$entries[ $slug ] = array(
				'slug'       => $slug,
				'title'      => $screen[0],
				'label'      => $screen[1],
				'section'    => $screen[2],
				'capability' => $screen[3],
				'order'      => $screen[4],
				'historic'   => true,
			);
		}
		foreach ( self::accepted() as $slug => $screen ) {
			$entries[ $slug ] = array(
				'slug'       => $slug,
				'title'      => $screen['title'],
				'label'      => $screen['label'],
				'section'    => $screen['section'],
				'capability' => $screen['capability'],
				'order'      => $screen['order'],
				'historic'   => false,
			);
		}
		$entries = array_filter(
			$entries,
			static fn( array $entry ): bool => $entry['section'] === $section
				&& ( ! $allowed_only || ( function_exists( 'current_user_can' ) && current_user_can( $entry['capability'] ) ) )
		);
		uasort(
			$entries,
			static fn( array $a, array $b ): int => array( $a['order'], $a['label'], $a['slug'] ) <=> array( $b['order'], $b['label'], $b['slug'] )
		);
		return $entries;
	}

	/**
	 * Secciones con pantallas visibles, en el orden de PANEL.md.
	 *
	 * @return array<string,array<string,array<string,mixed>>> Sección y sus pantallas.
	 */
	public static function navigation(): array {
		$result = array();
		foreach ( self::SECTIONS as $section ) {
			$screens = self::by_section( $section );
			if ( array() !== $screens ) {
				$result[ $section ] = $screens;
			}
		}
		return $result;
	}

	/**
	 * Slug de la pantalla a la que apunta la única entrada del menú lateral.
	 *
	 * Es Inicio si la persona puede verlo; si no, la primera pantalla permitida de la primera sección.
	 * Vacío si no puede ver ninguna.
	 */
	public static function entry(): string {
		foreach ( self::navigation() as $screens ) {
			return (string) array_key_first( $screens );
		}
		return '';
	}

	/**
	 * Sección a la que pertenece una pantalla del módulo, propia o declarada.
	 *
	 * @param string $slug Slug de la pantalla.
	 * @return string Sección o vacío si el slug no es del módulo.
	 */
	public static function section_of( string $slug ): string {
		if ( isset( self::HISTORIC[ $slug ] ) ) {
			return self::HISTORIC[ $slug ][1];
		}
		if ( isset( self::APP_ONLY[ $slug ] ) ) {
			return self::APP_ONLY[ $slug ][2];
		}
		return (string) ( self::accepted()[ $slug ]['section'] ?? '' );
	}

	/**
	 * Recuerda el identificador que WordPress devolvió al registrar la página.
	 *
	 * @param string $slug Slug de la pantalla.
	 * @param string $hook Identificador de pantalla.
	 */
	public static function set_hook( string $slug, string $hook ): void {
		if ( isset( self::accepted()[ $slug ] ) && '' !== $hook ) {
			self::$hooks[ $slug ] = $hook;
		}
	}

	/**
	 * Descriptor de la pantalla con ese identificador de WordPress.
	 *
	 * @param string $hook Identificador de pantalla.
	 * @return array<string,mixed>|null
	 */
	public static function for_hook( string $hook ): ?array {
		$slug = array_search( $hook, self::$hooks, true );
		return false === $slug || '' === $hook ? null : ( self::accepted()[ $slug ] ?? null );
	}

	/**
	 * Descubre y valida los descriptores de una raíz de módulo.
	 *
	 * @param string $root Raíz del módulo.
	 * @return array{accepted:array<string,array<string,mixed>>,rejected:array<string,string>}
	 */
	public static function discover( string $root ): array {
		self::support();
		$accepted = array();
		$rejected = array();
		$real     = realpath( $root );
		foreach ( false === $real ? array() : DescriptorFiles::names( $root, 'screens' ) as $name ) {
			try {
				$descriptor                      = self::from_file( $root, $name, $real, $accepted );
				$accepted[ $descriptor['slug'] ] = $descriptor;
			} catch ( Throwable $error ) {
				$rejected[ $name ] = $error instanceof InvalidArgumentException ? $error->getMessage() : 'no se pudo cargar el descriptor';
			}
		}
		return array(
			'accepted' => $accepted,
			'rejected' => $rejected,
		);
	}

	/** Carga la clase de lectura mientras el módulo no tenga un cargador automático. */
	private static function support(): void {
		require_once dirname( __DIR__ ) . '/Infrastructure/DescriptorFiles.php';
	}

	/**
	 * Lee un archivo de pantalla y devuelve su descriptor validado.
	 *
	 * @param string                            $root Raíz del módulo.
	 * @param string                            $name Nombre del archivo.
	 * @param string                            $real Raíz real del módulo.
	 * @param array<string,array<string,mixed>> $accepted Descriptores ya aceptados.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el archivo no cumple el formato.
	 */
	private static function from_file( string $root, string $name, string $real, array $accepted ): array {
		if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*\.php$/D', $name ) ) {
			throw new InvalidArgumentException( 'nombre de archivo no permitido' );
		}
		return self::validate( DescriptorFiles::load( $root, 'screens', $name ), $name, $real, $accepted );
	}

	/** Carga el registro real la primera vez que se consulta. */
	private static function ensure(): void {
		if ( '' === self::$root ) {
			self::load();
		}
	}

	/**
	 * Comprueba forma, capacidad, unicidad y rutas del descriptor.
	 *
	 * @param mixed                             $value Valor devuelto por el archivo.
	 * @param string                            $name Nombre del archivo.
	 * @param string                            $root Raíz real del módulo.
	 * @param array<string,array<string,mixed>> $accepted Descriptores ya aceptados.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si algo no cumple el formato.
	 */
	private static function validate( mixed $value, string $name, string $root, array $accepted ): array {
		if ( ! is_array( $value ) || ( array_is_list( $value ) && array() !== $value ) ) {
			throw new InvalidArgumentException( 'el archivo debe devolver un array asociativo' );
		}
		if ( array_diff( array_keys( $value ), self::KEYS ) ) {
			throw new InvalidArgumentException( 'clave desconocida en el descriptor' );
		}
		if ( array_diff( self::REQUIRED, array_keys( $value ) ) ) {
			throw new InvalidArgumentException( 'faltan claves obligatorias' );
		}
		$slug = 'bsc-chat-' . substr( $name, 0, -4 );
		if ( isset( $value['slug'] ) && $value['slug'] !== $slug ) {
			throw new InvalidArgumentException( 'el slug declarado no es el derivado del nombre del archivo' );
		}
		if ( in_array( $slug, self::RESERVED, true ) || isset( $accepted[ $slug ] ) ) {
			throw new InvalidArgumentException( 'slug duplicado o reservado' );
		}
		foreach ( array( 'title', 'label' ) as $field ) {
			if ( array_key_exists( $field, $value ) && ( ! is_string( $value[ $field ] ) || '' === trim( $value[ $field ] ) || mb_strlen( $value[ $field ], 'UTF-8' ) > 80 || ! mb_check_encoding( $value[ $field ], 'UTF-8' ) ) ) {
				throw new InvalidArgumentException( 'texto no válido' );
			}
		}
		$order = $value['order'] ?? self::DEFAULT_ORDER;
		if ( ! is_int( $order ) || $order < 0 || $order > 1000 ) {
			throw new InvalidArgumentException( 'order debe ser un entero de 0 a 1000' );
		}
		if ( ! is_string( $value['section'] ) || ! in_array( $value['section'], self::SECTIONS, true ) ) {
			throw new InvalidArgumentException( 'sección de navegación desconocida' );
		}
		if ( ! is_string( $value['capability'] ) || ! Capabilities::known( $value['capability'] ) ) {
			throw new InvalidArgumentException( 'capacidad desconocida' );
		}
		$view = self::inside( $root, $value['view'], 'views', 'php' );
		if ( null === $view ) {
			throw new InvalidArgumentException( 'vista fuera del módulo o inexistente' );
		}
		$assets = $value['assets'];
		if ( ! is_array( $assets ) || array_diff( array_keys( $assets ), array( 'styles', 'scripts' ) ) ) {
			throw new InvalidArgumentException( 'assets debe declarar solo styles y scripts' );
		}
		$clean = array(
			'styles'  => array(),
			'scripts' => array(),
		);
		foreach ( array(
			'styles'  => 'css',
			'scripts' => 'js',
		) as $kind => $extension ) {
			$list = $assets[ $kind ] ?? array();
			if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > self::MAX_ASSET ) {
				throw new InvalidArgumentException( 'lista de recursos no válida' );
			}
			foreach ( $list as $path ) {
				$resolved = self::inside( $root, $path, 'assets', $extension );
				if ( null === $resolved ) {
					throw new InvalidArgumentException( 'recurso fuera del módulo o inexistente' );
				}
				$clean[ $kind ][] = $resolved;
			}
		}
		return array(
			'slug'       => $slug,
			'title'      => $value['title'],
			'label'      => $value['label'] ?? $value['title'],
			'section'    => $value['section'],
			'capability' => $value['capability'],
			'view'       => $view,
			'assets'     => $clean,
			'order'      => $order,
		);
	}

	/**
	 * Resuelve un archivo relativo y confirma que vive dentro de una carpeta del módulo.
	 *
	 * @param string $root Raíz real del módulo.
	 * @param mixed  $path Ruta relativa declarada.
	 * @param string $folder Carpeta obligatoria (views o assets).
	 * @param string $extension Extensión obligatoria.
	 * @return string|null Ruta relativa normalizada o null si no es válida.
	 */
	private static function inside( string $root, mixed $path, string $folder, string $extension ): ?string {
		if ( ! is_string( $path ) || ! preg_match( '#^' . $folder . '/[A-Za-z0-9][A-Za-z0-9_./-]*\.' . $extension . '$#D', $path )
			|| str_contains( $path, '..' ) || str_contains( $path, '//' ) ) {
			return null;
		}
		$full = $root . '/' . $path;
		$base = realpath( $root . '/' . $folder );
		$real = realpath( $full );
		if ( false === $base || false === $real || is_link( $full ) || ! is_file( $real )
			|| ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return $path;
	}
}
