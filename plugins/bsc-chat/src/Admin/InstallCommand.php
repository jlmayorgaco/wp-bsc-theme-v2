<?php
/**
 * Instalación y actualización explícitas del módulo: WP-CLI, aviso del administrador y salud del sitio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Infrastructure\Configuration;
use BSC\Chat\Module;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Único camino que crea o migra el esquema en producción (OPS12).
 *
 * Nada de lo que hay aquí corre en una petición pública: el comando exige WP-CLI, el aviso solo lee el estado del esquema
 * dentro del administrador y el botón de migrar exige `manage_options` y un nonce. Ningún mensaje contiene valores de claves,
 * tokens ni datos de clientas.
 */
final class InstallCommand {
	/** Acción de `admin-post.php` y nonce del botón de migración. */
	public const ACTION = 'bsc_chat_migrate';

	/** Resultado de la última migración pedida desde el administrador, por usuaria. */
	private const RESULT_PREFIX = 'bsc_chat_migrate_result_';

	/** OPS10: el mismo texto en el aviso del administrador y en la salud del sitio. */
	private const TEAM_PENDING = 'Falta la asignación inicial del equipo: nadie ve conversaciones ni recibe chats o avisos. Concede antes el permiso de lectura del chat a quien atiende, si nadie lo tiene.';

	/** Registra el comando solo bajo WP-CLI y el aviso solo en el administrador. Con el módulo apagado también: instalar precede a encender. */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'bsc-chat', self::class );
		}
		if ( function_exists( 'is_admin' ) && is_admin() && function_exists( 'add_action' ) ) {
			add_action( 'admin_notices', array( self::class, 'notice' ), 10, 0 );
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_migrate' ), 10, 0 );
			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'site_status_tests', array( self::class, 'site_status_tests' ), 10, 1 );
			}
		}
	}

	/**
	 * Comprueba y, con `--yes`, crea o completa el esquema. Idempotente: repetirlo no borra ni duplica nada.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Autoriza aplicar. Sin esto solo se hace la comprobación previa, de solo lectura.
	 *
	 * [--prefix=<prefijo>]
	 * : Prefijo de tablas esperado. Si no coincide con el del sitio, no se aplica nada. Obligatorio en producción.
	 *
	 * [--env=<entorno>]
	 * : Entorno esperado (`production`, `staging`, `development`, `local`). Obligatorio en producción.
	 *
	 * [--grants=<concesiones>]
	 * : Permisos mínimos para roles existentes, `rol:permiso,permiso;rol2:permiso`. Sin esto no se concede nada.
	 *
	 * @param list<string>          $args  Argumentos posicionales (sin uso).
	 * @param array<string,mixed>   $assoc Opciones.
	 */
	public function install( array $args = array(), array $assoc = array() ): void {
		self::apply( $assoc, true );
	}

	/**
	 * Lista los 50 incidentes más antiguos. Marca un fallo definitivo como revisado sin reenviar.
	 *
	 * ## OPTIONS
	 *
	 * [--ack=<id>]
	 * : Trabajo conciliado por una persona.
	 *
	 * [--version=<version>]
	 * : Versión de la fila revisada.
	 *
	 * [--yes]
	 * : Confirma la revisión del fallo.
	 *
	 * [--env=<entorno>]
	 * : Entorno del sitio.
	 *
	 * [--prefix=<prefijo>]
	 * : Prefijo del sitio.
	 */
	public function incidents( array $args = array(), array $assoc = array() ): void {
		$id = $assoc['ack'] ?? null;
		if ( null !== $id ) {
			if ( true !== ( $assoc['yes'] ?? false ) || ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]{0,14}$/D', (string) ( $assoc['version'] ?? '' ) ) ) {
				\WP_CLI::error( 'Revisar un fallo exige --ack, --version y --yes.' );
				return;
			}
			self::guard_target( $assoc );
		}
		try {
			$rows = Module::incidents( $id, (int) ( $assoc['version'] ?? 0 ) );
		} catch ( Throwable $error ) {
			\WP_CLI::error( 'No se pudo completar la revisión. Comprueba la versión y el estado. Las entregas inciertas requieren conciliación.' );
			return;
		}
		if ( null === $id ) {
			\WP_CLI::log( wp_json_encode( $rows, JSON_THROW_ON_ERROR ) );
		} else {
			\WP_CLI::success( 'Fallo revisado. Se conserva el registro sin reenvío.' );
		}
	}

	/**
	 * Aplica las migraciones pendientes del esquema sin conceder permisos. Mismo requisito `--yes` que `install`.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Autoriza aplicar.
	 *
	 * [--prefix=<prefijo>]
	 * : Prefijo de tablas esperado.
	 *
	 * [--env=<entorno>]
	 * : Entorno esperado.
	 *
	 * @param list<string>          $args  Argumentos posicionales (sin uso).
	 * @param array<string,mixed>   $assoc Opciones.
	 */
	public function migrate( array $args = array(), array $assoc = array() ): void {
		unset( $assoc['grants'] );
		self::apply( $assoc, false );
	}

	/**
	 * Recupera cobros y devoluciones de un rango de días (hasta 90) en el libro. Sin `--yes` solo calcula. No avisa a ninguna clienta:
	 * recuperar no es confirmar de nuevo. Repetirla no duplica. Escribe constancia en la auditoría.
	 *
	 * ## OPTIONS
	 *
	 * --from=<fecha>
	 * : Primer día (`YYYY-MM-DD`, hora de Bogotá).
	 *
	 * --to=<fecha>
	 * : Último día incluido.
	 *
	 * [--yes]
	 * : Autoriza escribir. Sin esto es un cálculo sin efectos.
	 *
	 * @param list<string>        $args  Argumentos posicionales (sin uso).
	 * @param array<string,mixed> $assoc Opciones.
	 */
	public function recover_payments( array $args = array(), array $assoc = array() ): void {
		try {
			$apply  = ! empty( $assoc['yes'] );
			$result = Module::recover_payments( (string) ( $assoc['from'] ?? '' ), (string) ( $assoc['to'] ?? '' ), $apply );
		} catch ( Throwable $error ) {
			\WP_CLI::error( 'No se pudo recuperar: ' . get_class( $error ) . ( $error instanceof \InvalidArgumentException ? ' (rango inválido o de más de 90 días)' : '' ) );
			return;
		}
		\WP_CLI::line( (string) wp_json_encode( $result ) );
		\WP_CLI::success( $apply ? 'Recuperación aplicada; no se avisó a ninguna clienta.' : 'Cálculo sin efectos; usa --yes para escribir.' );
	}

	/**
	 * Muestra el estado de configuración, esquema, clave y cola, sin valores.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<formato>]
	 * : `table` (por omisión) o `json`.
	 *
	 * [--check]
	 * : Comprueba el esquema en vivo y devuelve error si el servicio requiere intervención.
	 *
	 * @param list<string>          $args  Argumentos posicionales (sin uso).
	 * @param array<string,mixed>   $assoc Opciones.
	 */
	public function status( array $args = array(), array $assoc = array() ): void {
		$check  = ! empty( $assoc['check'] );
		$health = Module::health( $check );
		if ( 'json' === ( $assoc['format'] ?? '' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $health ) );
		} else {
			self::report( $health );
		}
		if ( $check && ( 'off' === $health['mode'] || ! $health['schema']['ready'] || $health['schema']['pending']
			|| 'ok' !== $health['key']['state'] || $health['config']['problems'] || 'blocked' === $health['ai_budget'] || self::queue_advice( $health['queue'] ) ) ) {
			\WP_CLI::error( 'Chat BSC requiere atención. Consulta el diagnóstico antes de activar los canales.' );
		}
	}

	/**
	 * Revisa conectores y evidencia del sitio sin contactar a Meta ni a los modelos.
	 *
	 * ## OPTIONS
	 *
	 * [--check]
	 * : Falla en simulación, con pendientes de cualquier canal o con IA habilitada y bloqueada.
	 */
	public function preflight( array $args = array(), array $assoc = array() ): void {
		try {
			$status = Module::integration_status();
			$health = Module::health( true );
		} catch ( Throwable ) {
			\WP_CLI::error( 'No se pudo leer el diagnóstico local.' );
			return;
		}
		$status['service_ok'] = $health['schema']['ready'] && ! $health['schema']['pending']
			&& 'ok' === $health['key']['state'] && ! $health['config']['problems'] && ! self::queue_advice( $health['queue'] );
		\WP_CLI::line( (string) wp_json_encode( $status ) );
		if ( ! empty( $assoc['check'] ) && ( ! $status['service_ok'] || 'supervised' !== $status['mode']
			|| in_array( false, array_column( $status['channels'], 'verified' ), true )
			|| in_array( 'blocked', $status['providers'], true )
			|| in_array( $status['budget'], array( 'unavailable', 'exhausted' ), true ) ) ) {
			\WP_CLI::error( 'Todavía hay comprobaciones pendientes. La simulación no acredita los canales reales.' );
		}
	}

	/**
	 * Consulta en Meta la aprobación de la plantilla de cupos. No envía mensajes.
	 *
	 * @subcommand sync-templates
	 */
	public function sync_templates( array $args = array(), array $assoc = array() ): void {
		try {
			$allowed = Module::sync_templates();
		} catch ( Throwable ) {
			\WP_CLI::error( 'No se pudo consultar la plantilla. Revisa modo supervisado, WABA, versión, ID de plantilla y permisos.' );
			return;
		}
		if ( ! $allowed ) {
			\WP_CLI::error( 'La plantilla de cupos no coincide con la versión aprobada. El envío permanece bloqueado.' );
			return;
		}
		\WP_CLI::success( 'Plantilla de cupos comprobada. No se envió ningún mensaje.' );
	}

	/** Los avisos de CLI y Salud del sitio usan los mismos umbrales. Nunca reintentar entregas inciertas. */
	private static function queue_advice( array $queue ): array {
		$messages = array();
		if ( ! $queue['scheduler'] || ! in_array( $queue['watchdog'], array( 'scheduled', 'running', 'overdue' ), true ) ) {
			$messages[] = 'Comprueba Action Scheduler y la programación de bsc_chat_watchdog.';
		}
		if ( ! $queue['readable'] ) {
			$messages[] = 'No se pudo leer la cola del chat.';
		} elseif ( $queue['late'] ) {
			$messages[] = sprintf(
				'La cola está atrasada. Hay %d trabajos de más de cinco minutos y %d reservas de ejecución vencidas. Revisa el cron del sistema y ejecuta «wp action-scheduler run --group=bsc-chat».',
				$queue['overdue_jobs'], $queue['expired_leases']
			);
		} elseif ( $queue['oldest_due_s'] >= 60 ) {
			$messages[] = sprintf( 'El trabajo más antiguo lleva %d s esperando. Revisa la frecuencia de ejecución de la cola.', $queue['oldest_due_s'] );
		}
		if ( $queue['uncertain_jobs'] ) {
			$messages[] = sprintf( 'Hay %d entregas inciertas. Verifica los acuses antes de repetir un envío.', $queue['uncertain_jobs'] );
		}
		if ( $queue['failed_jobs'] ) {
			$messages[] = sprintf( 'Hay %d trabajos fallidos. Revisa el canal y la causa con «wp bsc-chat incidents».', $queue['failed_jobs'] );
		}
		return $messages;
	}

	/**
	 * Aviso del administrador: solo a quien tiene `manage_options`, solo lee, y ofrece el botón con nonce.
	 */
	public static function notice(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$user   = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$result = function_exists( 'get_transient' ) ? get_transient( self::RESULT_PREFIX . $user ) : false;
		if ( function_exists( 'delete_transient' ) && false !== $result ) {
			delete_transient( self::RESULT_PREFIX . $user );
		}
		if ( 'ok' === $result ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( 'Chat BSC: el esquema quedó al día.' ) . '</p></div>';
		} elseif ( false !== $result ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'Chat BSC: la migración no terminó. Revisa Herramientas → Salud del sitio o ejecuta «wp bsc-chat status».' ) . '</p></div>';
		}
		$problems = Configuration::problems();
		if ( array() !== $problems ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'Chat BSC: estas banderas tienen un valor inválido o en conflicto y quedaron apagadas: ' . implode( ', ', $problems ) . '.' ) . '</p></div>';
		}
		// Quien no encendió el chat no ve avisos de esquema.
		if ( ! Configuration::flag( 'BSC_CHAT_ENABLED' )['value'] ) {
			return;
		}
		$schema      = Module::schema_status();
		$current     = $schema['ready'] && array() === $schema['pending'];
		$team_absent = TeamMembership::pending();
		if ( $current && ! $team_absent ) {
			return;
		}
		$detail = '';
		if ( ! $current ) {
			$detail = null !== $schema['error'] ? 'No se pudo comprobar el esquema.' : (
				$schema['ready'] ? count( $schema['pending'] ) . ' migración(es) pendiente(s).' : 'El esquema del chat falta o está incompleto.'
			);
			if ( $schema['missing'] ) {
				$detail .= ' Faltan las tablas ' . implode( ', ', $schema['missing'] ) . '.';
			}
		}
		if ( $team_absent ) {
			$detail = trim( $detail . ' ' . self::TEAM_PENDING );
		}
		echo '<div class="notice notice-warning"><p><strong>Chat BSC.</strong> ' . esc_html( $detail ) . ' ';
		if ( ! $schema['ready'] ) {
			echo 'El chat permanece en pausa. La tienda sigue funcionando. ';
		}
		echo 'Haz una copia de la base y pulsa el botón, o ejecuta «wp bsc-chat install --yes».</p>';
		echo '<form method="post" action="' . esc_url( function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php' ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::ACTION );
		}
		echo '<p><button type="submit" class="button button-primary">Aplicar migración</button></p></form></div>';
	}

	/** Manejador del botón: comprueba permiso y nonce, migra y vuelve a la pantalla de origen. */
	public static function handle_migrate(): void {
		self::apply_from_admin();
		if ( function_exists( 'wp_safe_redirect' ) && function_exists( 'admin_url' ) ) {
			$back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
			wp_safe_redirect( is_string( $back ) && '' !== $back ? $back : admin_url() );
			exit;
		}
	}

	/**
	 * Aplica la migración pedida desde el administrador.
	 *
	 * @return string `ok` o `fail` según el resultado.
	 */
	public static function apply_from_admin(): string {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html( 'No tienes permiso para esta acción.' ), '', array( 'response' => 403 ) );
			}
			return 'fail';
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION );
		}
		try {
			Module::install();
			$result = 'ok';
		} catch ( Throwable $error ) {
			$result = 'fail';
		}
		if ( function_exists( 'set_transient' ) && function_exists( 'get_current_user_id' ) ) {
			set_transient( self::RESULT_PREFIX . get_current_user_id(), $result, 60 );
		}
		return $result;
	}

	/**
	 * Añade la prueba de Chat BSC a Herramientas → Salud del sitio.
	 *
	 * @param array<string,mixed> $tests Pruebas registradas.
	 * @return array<string,mixed>
	 */
	public static function site_status_tests( array $tests ): array {
		$tests['direct']            = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();
		$tests['direct']['bsc_chat'] = array(
			'label' => 'Chat BSC',
			'test'  => array( self::class, 'site_health' ),
		);
		return $tests;
	}

	/**
	 * Resultado de la prueba de salud del sitio. Solo códigos y nombres de bandera, nunca valores.
	 *
	 * @return array{label:string,status:string,badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public static function site_health(): array {
		$health   = Module::health();
		$enabled  = Configuration::flag( 'BSC_CHAT_ENABLED' )['value'];
		$critical = array();
		$advice   = array();
		if ( array() !== $health['config']['problems'] ) {
			$advice[] = 'Banderas inválidas o en conflicto (apagadas): ' . implode( ', ', $health['config']['problems'] ) . '.';
		}
		if ( $enabled ) {
			if ( ! $health['schema']['ready'] ) {
				$critical[] = 'El esquema falta o está incompleto: ejecuta «wp bsc-chat install --yes».';
			} elseif ( array() !== $health['schema']['pending'] ) {
				$advice[] = count( $health['schema']['pending'] ) . ' migración(es) pendiente(s): ejecuta «wp bsc-chat migrate --yes».';
			}
			if ( TeamMembership::pending() ) {
				$critical[] = self::TEAM_PENDING . ' Ejecuta «wp bsc-chat install --yes».';
			}
			$key = $health['key']['state'];
			if ( in_array( $key, array( 'lost', 'mismatch', 'invalid' ), true ) ) {
				$critical[] = 'Clave de cifrado en estado «' . $key . '»: restaura la clave original; no se genera otra.';
			} elseif ( 'missing' === $key ) {
				$advice[] = 'Falta la clave de cifrado; el chat permanece apagado.';
			}
			$advice = array_merge( $advice, self::queue_advice( $health['queue'] ) );
			if ( 'blocked' === $health['ai_budget'] ) {
				$advice[] = 'Se bloqueó el uso de IA de pago. Revisa los topes diario y mensual en microdólares.';
			}
		}
		$status = array() !== $critical ? 'critical' : ( array() !== $advice ? 'recommended' : 'good' );
		$lines  = array_merge( $critical, $advice );
		return array(
			'label'       => 'good' === $status ? ( $enabled ? 'Chat BSC está al día' : 'Chat BSC está apagado' ) : 'Chat BSC necesita atención',
			'status'      => $status,
			'badge'       => array(
				'label' => 'Chat BSC',
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( array() === $lines ? 'Sin hallazgos. La tienda no depende del chat.' : implode( ' ', $lines ) ) . '</p>',
			'actions'     => '',
			'test'        => 'bsc_chat',
		);
	}

	/**
	 * Comprobación previa y aplicación.
	 *
	 * @param array<string,mixed> $assoc  Opciones del comando.
	 * @param bool                $grants Si se aceptan permisos.
	 */
	private static function apply( array $assoc, bool $grants ): void {
		$schema = Module::schema_status( true );
		\WP_CLI::log( 'Entorno: ' . self::environment() . ' · prefijo: ' . self::prefix() . ' · versión de esquema: ' . $schema['version'] );
		\WP_CLI::log( $schema['ready'] ? 'Esquema completo.' : 'Esquema ausente o incompleto.' );
		\WP_CLI::log( 'Migraciones pendientes: ' . ( array() === $schema['pending'] ? 'ninguna' : implode( ', ', $schema['pending'] ) ) );
		if ( null !== $schema['error'] ) {
			\WP_CLI::warning( 'No se pudo leer el estado del esquema (' . $schema['error'] . ').' );
		}
		foreach ( Configuration::problems() as $name ) {
			\WP_CLI::warning( 'Bandera inválida o en conflicto, apagada: ' . $name );
		}
		if ( true !== ( $assoc['yes'] ?? false ) ) {
			\WP_CLI::log( 'Comprobación previa de solo lectura: no se cambió nada. Para aplicar, repite con --yes.' );
			return;
		}
		$plan = self::grants( $grants ? ( $assoc['grants'] ?? null ) : null );
		self::guard_target( $assoc );
		try {
			Module::install( $plan );
		} catch ( Throwable $error ) {
			\WP_CLI::error( 'La instalación se detuvo: ' . self::code( $error ) . '. Los datos existentes no se tocaron; reintenta cuando se resuelva.' );
			return;
		}
		$after = Module::schema_status( true );
		if ( ! $after['ready'] || array() !== $after['pending'] ) {
			\WP_CLI::error( 'El esquema no quedó completo tras aplicar. Ejecuta «wp bsc-chat status».' );
			return;
		}
		\WP_CLI::success( 'Esquema al día (versión ' . $after['version'] . ').' . ( array() === $plan ? '' : ' Permisos concedidos a: ' . implode( ', ', array_keys( $plan ) ) . '.' ) );
		$key = Module::health()['key']['state'];
		if ( 'ok' === $key ) {
			\WP_CLI::log( 'Clave de cifrado verificada (ida y vuelta de un valor sintético).' );
		} elseif ( 'missing' === $key ) {
			\WP_CLI::warning( 'Falta BSC_CHAT_ENCRYPTION_KEY. El esquema está listo, pero el chat no arrancará hasta definirla. No se genera una clave automáticamente.' );
		} else {
			\WP_CLI::error( 'La clave de cifrado está en estado «' . $key . '». Restaura la clave original antes de encender el chat; no se generó ni se reemplazó ninguna.' );
		}
	}

	/**
	 * Cancela si el prefijo o el entorno indicados no son los del sitio, o si faltan en producción.
	 *
	 * @param array<string,mixed> $assoc Opciones.
	 */
	private static function guard_target( array $assoc ): void {
		$env    = self::environment();
		$prefix = self::prefix();
		$given  = isset( $assoc['env'] ) ? (string) $assoc['env'] : null;
		$pgiven = isset( $assoc['prefix'] ) ? (string) $assoc['prefix'] : null;
		if ( 'production' === $env && ( null === $given || null === $pgiven ) ) {
			\WP_CLI::error( 'En producción hay que indicar --env=production y --prefix=<prefijo> para aplicar.' );
		}
		if ( null !== $given && $given !== $env ) {
			\WP_CLI::error( 'El entorno indicado no coincide con el del sitio. No se aplicó nada.' );
		}
		if ( null !== $pgiven && $pgiven !== $prefix ) {
			\WP_CLI::error( 'El prefijo indicado no coincide con el del sitio. No se aplicó nada.' );
		}
	}

	/**
	 * Convierte `rol:permiso,permiso;rol2:permiso` en la decisión que espera `Module::install`.
	 *
	 * @param mixed $text Texto de la opción.
	 * @return array<string,list<string>>
	 */
	private static function grants( mixed $text ): array {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return array();
		}
		$plan = array();
		foreach ( explode( ';', $text ) as $part ) {
			$pair = explode( ':', $part, 2 );
			$role = trim( $pair[0] );
			$caps = isset( $pair[1] ) ? array_values( array_filter( array_map( 'trim', explode( ',', $pair[1] ) ), static fn( string $cap ): bool => '' !== $cap ) ) : array();
			if ( 1 !== preg_match( '/^[a-z0-9_-]{1,60}$/D', $role ) || array() === $caps ) {
				\WP_CLI::error( 'El formato de --grants es rol:permiso,permiso;rol2:permiso. No se aplicó nada.' );
				return array();
			}
			foreach ( $caps as $cap ) {
				if ( ! Capabilities::known( $cap ) ) {
					\WP_CLI::error( 'Permiso desconocido en --grants. No se aplicó nada.' );
					return array();
				}
			}
			$plan[ $role ] = $caps;
		}
		return $plan;
	}

	/**
	 * Imprime el diagnóstico saneado.
	 *
	 * @param array<string,mixed> $health Resultado de `Module::health()`.
	 */
	private static function report( array $health ): void {
		\WP_CLI::log( 'Modo: ' . $health['mode'] );
		foreach ( $health['config']['flags'] as $flag ) {
			\WP_CLI::log( sprintf( 'Bandera %s: %s (origen: %s)', $flag['name'], $flag['state'], $flag['source'] ) );
		}
		if ( array() !== $health['config']['problems'] ) {
			\WP_CLI::warning( 'Banderas inválidas o en conflicto, apagadas: ' . implode( ', ', $health['config']['problems'] ) );
		}
		$schema = $health['schema'];
		\WP_CLI::log( 'Esquema: ' . ( $schema['ready'] ? 'completo' : 'ausente o incompleto' ) . ' · pendientes: ' . ( array() === $schema['pending'] ? 'ninguna' : implode( ', ', $schema['pending'] ) ) );
		if ( $schema['missing'] ) {
			\WP_CLI::warning( 'Faltan las tablas ' . implode( ', ', $schema['missing'] ) . '.' );
		}
		\WP_CLI::log( 'Clave de cifrado: ' . $health['key']['state'] );
		\WP_CLI::log( 'Presupuesto de IA: ' . $health['ai_budget'] );
		$queue = $health['queue'];
		\WP_CLI::log( sprintf( 'Cola: planificador=%s · barrido=%s · vencidos=%d · más viejo=%d s · wp-cron desactivado=%s', $queue['scheduler'] ? 'sí' : 'no', $queue['watchdog'], $queue['overdue_jobs'], $queue['oldest_overdue_s'], $queue['wp_cron_disabled'] ? 'sí' : 'no' ) );
		if ( $queue['readable'] ) {
			\WP_CLI::log( sprintf( 'Listos para procesar: %d · espera máxima: %d s · reservas vencidas: %d · inciertos: %d · fallidos: %d', $queue['due_jobs'], $queue['oldest_due_s'], $queue['expired_leases'], $queue['uncertain_jobs'], $queue['failed_jobs'] ) );
		}
		foreach ( self::queue_advice( $queue ) as $advice ) {
			\WP_CLI::warning( $advice );
		}
	}

	/** Entorno del sitio. */
	private static function environment(): string {
		return function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
	}

	/** Prefijo de tablas del sitio. */
	private static function prefix(): string {
		$db = $GLOBALS['wpdb'] ?? null;
		return is_object( $db ) && isset( $db->prefix ) ? (string) $db->prefix : '';
	}

	/**
	 * Código fijo de una excepción, sin mensajes de la base.
	 *
	 * @param Throwable $error Fallo.
	 */
	private static function code( Throwable $error ): string {
		if ( str_contains( $error->getMessage(), 'migration lock' ) ) {
			return 'migration_locked'; // Otra ejecución migra a la vez: esperar a que termine y repetir.
		}
		return 1 === preg_match( '/^[a-z_]+(?::[a-z0-9_.-]+)?$/D', $error->getMessage() ) ? $error->getMessage() : 'install_failed';
	}
}
