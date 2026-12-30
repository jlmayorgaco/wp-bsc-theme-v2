<?php
/**
 * Página de la aplicación de Chat BSC dentro de wp-admin (APP01).
 *
 * Una sola página, `admin.php?page=bsc-chat`, que monta una aplicación de React de WordPress en `#bsc-chat-app`
 * dentro del área normal de wp-admin (`.wrap`), con el lateral y la barra superior visibles. Es la entrada
 * «Chat BSC» del lateral (ver Menu::add_menu). Las vistas PHP anteriores se retiraron (APP05): su URL redirige a la ruta de la aplicación.
 *
 * La configuración inicial viaja en `data-config` y no lleva secretos: modo, URL REST, nonce de la sesión (el mismo
 * que WordPress entrega a cualquier script del administrador), permisos de la persona y las secciones que puede ver.
 * La aplicación no decide permisos: muestra lo que el servidor permite y el servidor vuelve a comprobarlos en cada ruta REST.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Module;

/** Registra, protege y describe la página de la aplicación. */
final class App {
	public const SLUG = 'bsc-chat';

	/** Nombre de cada sección en la navegación (PANEL.md §2). */
	private const SECTIONS = array(
		'inicio'           => 'Inicio',
		'conversaciones'   => 'Conversaciones',
		'campanas'         => 'Campañas',
		'automatizaciones' => 'Automatizaciones',
		'asistente'        => 'Asistente',
		'informes'         => 'Informes',
		'equipo'           => 'Equipo',
		'ajustes'          => 'Ajustes',
	);

	/** Ruta de la aplicación de cada pantalla conocida. Las nuevas derivan la suya de sección y slug. */
	private const ROUTES = array(
		'bsc-chat-home'       => '/inicio',
		'bsc-chat-inbox'      => '/conversaciones',
		'bsc-chat-campaigns'  => '/campanas',
		'bsc-chat-assistant'  => '/asistente/personalidad',
		'bsc-chat-knowledge'  => '/asistente/conocimiento',
		'bsc-chat-playbook'   => '/asistente/guias',
		'bsc-chat-autonomy'   => '/asistente/autonomia',
		'bsc-chat-playground' => '/asistente/pruebas',
		'bsc-chat-followups'  => '/automatizaciones/seguimiento',
		'bsc-chat-extensions' => '/automatizaciones/acciones',
		'bsc-chat-reports'    => '/reportes',
		'bsc-chat-channels'   => '/ajustes/canales',
		'bsc-chat-providers'  => '/ajustes/proveedores',
		'bsc-chat-privacy'    => '/ajustes/privacidad',
		'bsc-chat-team'       => '/equipo/horarios',
	);

	/**
	 * Identificador de pantalla que WordPress asignó a la página.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/** Identificador de pantalla registrado, o vacío si la página no existe para esta persona. */
	public static function hook(): string {
		return self::$hook;
	}

	/** Olvida la página registrada. Menu::add_menu lo llama antes de volver a registrar. */
	public static function reset(): void {
		self::$hook = '';
	}

	/** Dirección de la aplicación. */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Permiso que exige la página: el de la primera pantalla que la persona puede ver.
	 *
	 * La aplicación no tiene un permiso propio. Quien puede abrir alguna pantalla del módulo puede abrir la
	 * aplicación, y cada sección y cada ruta REST exigen el suyo. Vacío si no puede ver ninguna.
	 */
	public static function capability(): string {
		foreach ( Screens::navigation() as $screens ) {
			foreach ( $screens as $screen ) {
				return (string) $screen['capability'];
			}
		}
		return '';
	}

	/**
	 * Registra la página como la entrada visible «Chat BSC» bajo BSC.
	 *
	 * Lo llama Menu::add_menu. Sin módulo o sin ninguna pantalla permitida no registra nada.
	 *
	 * @return string Identificador de pantalla de WordPress, o vacío si no se registró.
	 */
	public static function add_page(): string {
		self::reset();
		$capability = self::capability();
		if ( 'off' === Module::mode() || '' === $capability ) {
			return '';
		}
		$hook       = add_submenu_page( Capabilities::MENU_PARENT, 'Chat BSC', 'Chat BSC', $capability, self::SLUG, array( self::class, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
		return self::$hook;
	}

	/**
	 * Destino de la bandeja PHP anterior (`page=bsc-chat-inbox`) dentro de la aplicación (APP02).
	 *
	 * Conserva `thread` si viene con una forma segura. Devuelve vacío si la página pedida es otra.
	 *
	 * @param string $page Valor de `page`.
	 * @param string $thread Valor de `thread`, o vacío.
	 */
	public static function legacy_inbox_target( string $page, string $thread = '' ): string {
		if ( 'bsc-chat-inbox' !== $page ) {
			return '';
		}
		$route = 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $thread ) ? '/conversaciones/' . $thread : '/conversaciones';
		return self::url() . '#' . $route;
	}

	/** Pantallas PHP del Asistente que ya viven en la aplicación (APP03). */
	private const LEGACY_ASSISTANT = array( 'bsc-chat-assistant', 'bsc-chat-knowledge', 'bsc-chat-playbook', 'bsc-chat-autonomy', 'bsc-chat-playground' );

	/**
	 * Destino de una pantalla PHP anterior del Asistente (`page=bsc-chat-knowledge`, etc.) dentro de la aplicación (APP03).
	 *
	 * @param string $page Valor de `page`.
	 * @return string Dirección de la aplicación con la ruta, o vacío si la página pedida es otra.
	 */
	public static function legacy_assistant_target( string $page ): string {
		return in_array( $page, self::LEGACY_ASSISTANT, true ) ? self::url() . '#' . self::ROUTES[ $page ] : '';
	}

	/** Pantallas PHP de Ajustes y Equipo que ya viven en la aplicación (APP04), con el permiso que exige cada una. */
	private const LEGACY_SETTINGS = array(
		'bsc-chat-channels'  => 'bsc_chat_configure',
		'bsc-chat-providers' => 'bsc_chat_configure',
		'bsc-chat-privacy'   => 'bsc_chat_configure',
		'bsc-chat-team'      => 'bsc_chat_assign',
	);

	/**
	 * Destino de una pantalla PHP anterior de Ajustes o Equipo (`page=bsc-chat-providers`, etc.) dentro de la aplicación (APP04).
	 *
	 * @param string $page Valor de `page`.
	 * @return string Dirección de la aplicación con la ruta, o vacío si la página pedida es otra.
	 */
	public static function legacy_settings_target( string $page ): string {
		return isset( self::LEGACY_SETTINGS[ $page ] ) ? self::url() . '#' . self::ROUTES[ $page ] : '';
	}

	/** Pantallas PHP de Inicio y Automatizaciones que ya viven en la aplicación (APP05), con el permiso que exige cada una. */
	private const LEGACY_AUTOMATIONS = array(
		'bsc-chat-home'       => 'bsc_chat_read',
		'bsc-chat-followups'  => 'bsc_chat_followup',
		'bsc-chat-extensions' => 'bsc_chat_read',
	);

	/**
	 * Destino de una pantalla PHP anterior de Inicio o Automatizaciones (`page=bsc-chat-followups`, etc.) dentro de la aplicación (APP05).
	 *
	 * @param string $page Valor de `page`.
	 * @return string Dirección de la aplicación con la ruta, o vacío si la página pedida es otra.
	 */
	public static function legacy_automations_target( string $page ): string {
		return isset( self::LEGACY_AUTOMATIONS[ $page ] ) ? self::url() . '#' . self::ROUTES[ $page ] : '';
	}

	/** Redirige las pantallas PHP anteriores de Inicio y Automatizaciones a la aplicación. Solo con el permiso de esa pantalla y el de abrir la aplicación. */
	public static function redirect_legacy_automations(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo lee un identificador para elegir el destino.
		$page   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$target = self::legacy_automations_target( $page );
		if ( '' === $target || 'off' === Module::mode() || ! current_user_can( self::LEGACY_AUTOMATIONS[ $page ] ) || ! current_user_can( self::capability() ) ) {
			return;
		}
		wp_safe_redirect( $target );
		exit;
	}

	/** Redirige las pantallas PHP anteriores de Ajustes y Equipo a la aplicación. Solo con el permiso de esa pantalla y el de abrir la aplicación. */
	public static function redirect_legacy_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo lee un identificador para elegir el destino.
		$page   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$target = self::legacy_settings_target( $page );
		if ( '' === $target || 'off' === Module::mode() || ! current_user_can( self::LEGACY_SETTINGS[ $page ] ) || ! current_user_can( self::capability() ) ) {
			return;
		}
		wp_safe_redirect( $target );
		exit;
	}

	/** Redirige las pantallas PHP anteriores del Asistente a la aplicación. Solo si la persona puede configurar y abrir la aplicación. */
	public static function redirect_legacy_assistant(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo lee un identificador para elegir el destino.
		$page   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$target = self::legacy_assistant_target( $page );
		if ( '' === $target || 'off' === Module::mode() || ! current_user_can( Menu::CONFIGURE ) || ! current_user_can( self::capability() ) ) {
			return;
		}
		wp_safe_redirect( $target );
		exit;
	}

	/** Redirige la bandeja PHP anterior a la aplicación. Solo si la persona puede ver la bandeja y abrir la aplicación. */
	public static function redirect_legacy_inbox(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo lee un identificador para elegir el destino.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
		$thread = isset( $_GET['thread'] ) && is_string( $_GET['thread'] ) ? sanitize_text_field( wp_unslash( $_GET['thread'] ) ) : '';
		$target = self::legacy_inbox_target( $page, $thread );
		if ( '' === $target || 'off' === Module::mode() || ! current_user_can( Menu::READ ) || ! current_user_can( self::capability() ) ) {
			return;
		}
		wp_safe_redirect( $target );
		exit;
	}

	/** Indica si la pantalla actual de wp-admin es la aplicación y la persona puede verla. */
	public static function is_screen(): bool {
		if ( '' === self::$hook || 'off' === Module::mode() || ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return is_object( $screen ) && self::$hook === $screen->id && current_user_can( self::capability() );
	}

	/**
	 * Ruta de la aplicación para una pantalla.
	 *
	 * @param string $slug Slug de la pantalla.
	 * @param string $section Sección a la que pertenece.
	 */
	public static function route( string $slug, string $section ): string {
		return self::ROUTES[ $slug ] ?? '/' . $section . '/' . preg_replace( '/^bsc-chat-/', '', $slug );
	}

	/**
	 * Configuración inicial. Sin secretos ni datos de clientas.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		$sections = array();
		$known    = array();
		foreach ( Screens::SECTIONS as $key ) {
			foreach ( Screens::by_section( $key, false ) as $slug => $screen ) {
				$known[] = self::route( $slug, $key );
			}
		}
		foreach ( Screens::navigation() as $key => $screens ) {
			$tabs = array();
			foreach ( $screens as $slug => $screen ) {
				$tabs[] = array(
					'slug'      => $slug,
					'label'     => $screen['label'],
					'title'     => $screen['title'],
					'route'     => self::route( $slug, $key ),
					'legacyUrl' => admin_url( 'admin.php?page=' . $slug ),
				);
			}
			$sections[] = array(
				'key'   => $key,
				'label' => self::SECTIONS[ $key ] ?? $key,
				'tabs'  => $tabs,
			);
		}
		return array(
			'assistant'     => self::assistant_data(),
			'calendar'      => self::calendar_data(),
			'version'       => 1,
			'mode'          => Module::mode(),
			'restUrl'       => rest_url( 'bsc-chat/v1/' ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'routineUpload' => 'supervised' === Module::mode() && current_user_can( 'bsc_chat_reply' ) ? array(
				'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'bsc_routine_upload' ),
				'questions' => \BSC\Chat\Domain\Assistant\StoreReplies::FORM,
			) : null,
			'adminUrl'      => admin_url( 'index.php' ),
			'loginUrl'      => wp_login_url( self::url() ),
			'appUrl'        => self::url(),
			'userId'        => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			'canConfigure'  => current_user_can( Menu::CONFIGURE ),
			'canManageKeys' => self::can_manage_keys(),
			'practiceAI'    => Module::practice_ai_remaining(),
			'practiceCatalog' => Module::practice_catalog_available(),
			'capabilities'  => array_values( array_filter( Capabilities::ALL, 'current_user_can' ) ),
			'sections'      => $sections,
			'known'         => array_values( array_unique( $known ) ),
		);
	}

	/**
	 * Indica si la persona puede ver y cambiar las claves de los proveedores (ADM20): administra el sitio y, en multisitio, la red.
	 * Solo ordena la pantalla; el servidor lo vuelve a exigir en las cuatro rutas.
	 */
	public static function can_manage_keys(): bool {
		return current_user_can( 'manage_options' )
			&& ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ( function_exists( 'is_super_admin' ) && is_super_admin() ) );
	}

	/**
	 * Fechas comerciales y festivos de Colombia para el calendario de campañas (ADM15), del año en curso y el siguiente.
	 *
	 * Solo para quien puede configurar. Es cálculo puro de {@see SeasonCalendar} sobre `config/calendario-co.php`: no llama a
	 * servicios ni a la base de datos y no trae datos de clientas. Si el calendario no carga, lo dice con `reason`.
	 *
	 * @return array{available:bool,reason:string,years:list<int>,dates:list<array<string,mixed>>,holidays:array<string,string>,pending:list<array<string,string>>}
	 */
	public static function calendar_data(): array {
		$data = array(
			'available' => false,
			'reason'    => 'forbidden',
			'years'     => array(),
			'dates'     => array(),
			'holidays'  => array(),
			'pending'   => array(),
		);
		if ( ! current_user_can( Menu::CONFIGURE ) ) {
			return $data;
		}
		$data['reason'] = 'invalid';
		if ( ! class_exists( '\\BSC\\Chat\\Application\\Outreach\\SeasonCalendar' ) ) {
			return $data;
		}
		try {
			$calendar = \BSC\Chat\Application\Outreach\SeasonCalendar::from_file( dirname( __DIR__, 2 ) . '/config/calendario-co.php' );
			$year     = (int) ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'America/Bogota' ) ) )->format( 'Y' );
			$years    = array( $year, $year + 1 );
			$dates    = array();
			$holidays = array();
			foreach ( $years as $y ) {
				foreach ( $calendar->occurrences( $y ) as $date ) {
					$dates[] = array(
						'key'          => $date->key,
						'name'         => $date->name,
						'kind'         => $date->kind,
						'year'         => $y,
						'date'         => $date->ymd(),
						'lead_days'    => $date->lead_days,
						'prepare_from' => $date->date->modify( '-' . $date->lead_days . ' days' )->format( 'Y-m-d' ),
						'send_day'     => $calendar->send_day( $date )->format( 'Y-m-d' ),
						'segment'      => $date->segment,
						'body'         => $date->body,
					);
				}
				$holidays += $calendar->holidays( $y );
			}
			$data = array(
				'available' => true,
				'reason'    => 'ok',
				'years'     => $years,
				'dates'     => $dates,
				'holidays'  => $holidays,
				'pending'   => $calendar->pending(),
			);
		} catch ( \Throwable $error ) {
			$data['reason'] = 'invalid';
		}
		return $data;
	}

	/**
	 * Datos de arranque del Asistente (APP03): el catálogo de preguntas de seguimiento y las categorías de la tienda que las guías
	 * de venta pueden priorizar. Solo para quien puede configurar; sin secretos ni datos de clientas.
	 *
	 * @return array{asks:array<string,string>,terms:list<array{id:int,name:string}>}
	 */
	public static function assistant_data(): array {
		$data = array(
			'asks'  => array(),
			'terms' => array(),
			// IA27: la pantalla de guiones por etapa aparece porque las rutas existen (routes/scripts.php).
			'scripts' => false,
		);
		if ( ! current_user_can( Menu::CONFIGURE ) ) {
			return $data;
		}
		$data['scripts'] = true;
		$data['budget']  = Module::assistant_budget();
		$data['channels'] = Module::channel_readiness();
		if ( class_exists( '\\BSC\\Chat\\Domain\\Assistant\\Playbook' ) ) {
			$data['asks'] = \BSC\Chat\Domain\Assistant\Playbook::ASKS;
		}
		if ( function_exists( 'get_terms' ) ) {
			$found = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'number'     => 500,
					'fields'     => 'id=>name',
				)
			);
			foreach ( is_array( $found ) ? $found : array() as $id => $name ) {
				$data['terms'][] = array(
					'id'   => (int) $id,
					'name' => (string) $name,
				);
			}
		}
		return $data;
	}

	/**
	 * Recursos compilados: dependencias de WordPress y versión que genera tools/build-bsc-chat-app.cjs.
	 *
	 * @return array{dependencies:list<string>,version:string}
	 */
	public static function asset(): array {
		$file   = dirname( __DIR__, 2 ) . '/assets/app/app.asset.php';
		$data   = is_file( $file ) ? include $file : array();
		$data   = is_array( $data ) ? $data : array();
		$deps   = isset( $data['dependencies'] ) && is_array( $data['dependencies'] ) ? array_values( array_filter( $data['dependencies'], 'is_string' ) ) : array( 'wp-element', 'wp-api-fetch' );
		$latest = isset( $data['version'] ) && is_string( $data['version'] ) && '' !== $data['version'] ? $data['version'] : '1.0.0';
		return array(
			'dependencies' => $deps,
			'version'      => $latest,
		);
	}

	/** Dibuja el contenedor de la aplicación. Sin módulo o sin permiso no dibuja nada. */
	public static function render(): void {
		if ( 'off' === Module::mode() || '' === self::capability() || ! current_user_can( self::capability() ) ) {
			return;
		}
		$json = wp_json_encode( self::config() );
		?>
		<div class="wrap bsc-chat-app-wrap">
			<hr class="wp-header-end">
			<div id="bsc-chat-app" class="bsc-chat" data-config="<?php echo esc_attr( false === $json ? '{}' : $json ); ?>">
				<?php // Carcasa de carga: misma cabecera, navegación y área que la aplicación (estilos en app.css), reemplazada al montar React. ?>
				<div class="bsc-app__frame bsc-app__shell" aria-busy="true">
					<div class="bsc-app__bar" aria-hidden="true">
						<a class="bsc-app__brand" href="<?php echo esc_attr( admin_url( 'index.php' ) ); ?>" tabindex="-1">BSC</a>
						<span class="bsc-app__ghost bsc-app__ghost--pill"></span>
						<span class="bsc-app__ghost bsc-app__ghost--queue"></span>
						<?php if ( current_user_can( Menu::CONFIGURE ) ) : ?>
						<span class="bsc-app__ghost bsc-app__ghost--button"></span>
						<?php endif; ?>
						<span class="bsc-app__ghost bsc-app__ghost--menu"></span>
					</div>
					<div class="bsc-app__main">
						<p class="bsc-app__boot" role="status">Cargando Chat BSC…</p>
					</div>
				</div>
				<noscript><p class="bsc-app__boot">Chat BSC necesita JavaScript. Actívalo en el navegador para usar la aplicación.</p></noscript>
			</div>
		</div>
		<?php
	}
}
