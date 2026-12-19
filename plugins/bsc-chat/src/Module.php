<?php
/**
 * Bootstrap and configuration for BSC Chat.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat;

use BSC\Chat\Admin\Assets;
use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Admin\Menu;
use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Admin\PrivacyExporter;
use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\ConfigQueries;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\Assistant\PublishGate;
use BSC\Chat\Application\Assistant\RunCorpus;
use BSC\Chat\Application\Assistant\SaveDraft;
use BSC\Chat\Application\Assistant\Simulate;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\AddNote;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Application\Outreach\WithdrawConsent;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Http\AssistantController;
use BSC\Chat\Http\ChannelsController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\InboxController;
use BSC\Chat\Http\NotesController;
use BSC\Chat\Http\OpsController;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\AI\ContextBuilder;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\AutonomyStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ConfigStore;
use BSC\Chat\Infrastructure\Db\ConsentStore;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\MessageDeliveryStore;
use BSC\Chat\Infrastructure\Db\OperationsRecovery;
use BSC\Chat\Infrastructure\Db\OperationsStore;
use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Db\PrivacyStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Queue\Watchdog;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Registers the module once per WordPress request and composes its services.
 *
 * Reglas de la composición:
 * - Con el módulo apagado no se registra ningún gancho de operación y los que ya existieran salen sin hacer nada.
 * - Los servicios se construyen bajo demanda. El arranque no toca la base de datos, la red ni WooCommerce.
 * - Un fallo de dependencia (esquema, clave, base de datos) se contiene dentro de la operación del chat.
 *   Nunca se propaga a la tienda, la caja ni la portada.
 * - Ningún transporte real se construye aquí. El modo simulación usa un transporte sin red.
 */
final class Module {
	/** Equipo y cuenta del lanzamiento: un único equipo atiende una única cuenta. */
	private const TEAM    = 1;
	private const ACCOUNT = 1;
	/** Canal de los controles de operación y configuración del lanzamiento. */
	private const CHANNEL = 'whatsapp';
	/** Grupo de Action Scheduler y ganchos propios. */
	private const GROUP = 'bsc-chat';
	/** Tipos de trabajo que este módulo despacha. Los demás (p. ej. seguimiento) los atenderá su propio consumidor. */
	private const JOB_KINDS = array( 'meta_ingest_whatsapp', 'meta_ingest_instagram', 'assistant.turn', 'message.send' );

	/**
	 * Whether the theme hook is already registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Whether the operational hooks are already registered.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Whether the one-time retirement hook is registered.
	 *
	 * @var bool
	 */
	private static bool $retire_hooked = false;

	/**
	 * Mode selected once the theme dependencies are available.
	 *
	 * @var string
	 */
	private static string $mode = 'off';

	/**
	 * Servicios construidos bajo demanda en esta petición.
	 *
	 * @var array<string,mixed>
	 */
	private static array $services = array();

	/**
	 * Sustitutos permitidos solo en simulación: `transport` (ChannelAdapter) y `catalog` (textos).
	 *
	 * @var array<string,mixed>
	 */
	private static array $overrides = array();

	/**
	 * Hay trabajos nuevos por planificar al terminar la petición.
	 *
	 * @var bool
	 */
	private static bool $dirty = false;

	/**
	 * Última causa de fallo contenida, sin datos personales.
	 *
	 * @var string|null
	 */
	private static ?string $failure = null;

	/** Wait until the theme and WooCommerce have loaded. */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'after_setup_theme', array( self::class, 'boot' ), 30, 0 );
		self::$registered = true;
	}

	/**
	 * Resolve configuration without exposing credential values.
	 *
	 * @return array{enabled:bool, simulate:bool, supervise:bool, deepseek:bool, meta:bool, missing:list<string>}
	 */
	public static function configuration(): array {
		$missing   = array();
		$enabled   = self::flag( 'BSC_CHAT_ENABLED', $missing );
		$simulate  = self::flag( 'BSC_CHAT_SIMULATE', $missing );
		$supervise = self::flag( 'BSC_CHAT_SUPERVISE', $missing, true );
		$deepseek  = self::flag( 'BSC_CHAT_DEEPSEEK_ENABLED', $missing );
		$meta      = self::flag( 'BSC_CHAT_META_ENABLED', $missing );
		$enabled   = $enabled && class_exists( 'WooCommerce' );
		// An invalid safety flag must never enable a live integration.
		if ( in_array( 'BSC_CHAT_SIMULATE', $missing, true ) || in_array( 'BSC_CHAT_SUPERVISE', $missing, true ) ) {
			$enabled = false;
		}
		// Only simulation and human-supervised operation are supported at launch.
		if ( $enabled && ! $simulate && ! $supervise ) {
			$enabled   = false;
			$missing[] = 'BSC_CHAT_SUPERVISE';
		}
		if ( $enabled && ! $simulate ) {
			if ( $deepseek && null === Secrets::get( 'deepseek' ) ) {
				$missing[] = Secrets::setting_name( 'deepseek' ) ?? 'deepseek';
				$deepseek  = false;
			}
			if ( $meta ) {
				foreach ( array( 'meta_token', 'meta_app', 'meta_verify' ) as $identifier ) {
					if ( null === Secrets::get( $identifier ) ) {
						$missing[] = Secrets::setting_name( $identifier ) ?? $identifier;
						$meta      = false;
					}
				}
			}
		}
		return array(
			'enabled'   => $enabled,
			'simulate'  => $enabled && $simulate,
			'supervise' => $enabled && ! $simulate && $supervise,
			'deepseek'  => $enabled && ! $simulate && $deepseek,
			'meta'      => $enabled && ! $simulate && $meta,
			'missing'   => array_values( array_unique( $missing ) ),
		);
	}

	/**
	 * Resolve the safe mode and register the operational hooks once.
	 *
	 * Puede llamarse varias veces: el modo se recalcula y los ganchos no se duplican.
	 * Con el módulo apagado no se registra nada.
	 */
	public static function boot(): void {
		self::$services = array();
		try {
			$config     = self::configuration();
			self::$mode = $config['enabled'] ? ( $config['simulate'] ? 'simulation' : 'supervised' ) : 'off';
			if ( 'simulation' !== self::$mode ) {
				self::$overrides = array();
			}
			if ( 'off' === self::$mode ) {
				// Una sola vez tras apagar: retira de Action Scheduler lo que dejó el módulo. Sin opción, sin gancho.
				if ( ! self::$retire_hooked && function_exists( 'add_action' ) && function_exists( 'get_option' ) && '1' !== get_option( 'bsc_chat_retired' ) ) {
					self::$retire_hooked = true;
					add_action( 'action_scheduler_init', array( self::class, 'retire' ), 20, 0 );
				}
				return;
			}
			if ( self::$hooked || ! function_exists( 'add_action' ) ) {
				return;
			}
			// Pantallas y recursos del administrador. Cada una vuelve a comprobar el modo al ejecutarse.
			Menu::register();
			if ( function_exists( 'add_filter' ) ) {
				Assets::register();
				add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'privacy_exporters' ) );
				add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'privacy_erasers' ) );
			}
			add_action( 'rest_api_init', array( self::class, 'rest' ), 10, 0 );
			add_action( 'action_scheduler_init', array( self::class, 'schedule' ), 20, 0 );
			add_action( 'bsc_chat_job', array( self::class, 'run_job' ), 10, 1 );
			add_action( 'bsc_chat_watchdog', array( self::class, 'watchdog' ), 10, 0 );
			add_action( 'shutdown', array( self::class, 'flush' ), 10, 0 );
			self::$hooked = true;
		} catch ( Throwable $error ) {
			// Un despliegue parcial no puede tumbar la tienda: el módulo queda apagado y los ganchos a medias salen sin hacer nada.
			self::$mode = 'off';
			self::contain( 'boot_unavailable' );
		}
	}

	/** Return the current mode without exposing integration settings. */
	public static function mode(): string {
		return self::$mode;
	}

	/**
	 * Causa contenida del último fallo de dependencia, o null.
	 *
	 * @return string|null Código fijo, sin datos personales.
	 */
	public static function failure(): ?string {
		return self::$failure;
	}

	/**
	 * Sustituye una pieza para ensayos. Solo existe en simulación.
	 *
	 * @param string $name `transport` (ChannelAdapter) o `catalog` (array de textos compilados).
	 * @param mixed  $value Sustituto.
	 * @throws LogicException Si el módulo no está en simulación o el nombre no es válido.
	 * @throws InvalidArgumentException Si el valor no tiene la forma esperada.
	 */
	public static function override( string $name, mixed $value ): void {
		if ( 'simulation' !== self::$mode ) {
			throw new LogicException( 'override_not_allowed' );
		}
		if ( ! ( ( 'transport' === $name && $value instanceof ChannelAdapter ) || ( 'catalog' === $name && is_array( $value ) ) ) ) {
			throw new InvalidArgumentException( 'invalid_override' );
		}
		self::$overrides[ $name ] = $value;
		// Solo se reconstruyen las piezas que capturan el sustituto. El resto sigue compartiendo la misma transacción.
		unset( self::$services['deliver'], self::$services['process_turn'] );
	}

	/**
	 * Crea o completa el esquema y, solo si se indican, concede capacidades a roles existentes.
	 *
	 * Operación explícita de instalación (WP-CLI o administrador). No se ejecuta sola ni borra datos.
	 *
	 * @param array<string,list<string>> $grants Capacidades por rol existente. Vacío no concede nada.
	 * @throws RuntimeException Si el esquema no se puede crear o verificar.
	 */
	public static function install( array $grants = array() ): void {
		if ( 'cli' !== PHP_SAPI && ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) ) {
			throw new RuntimeException( 'install_forbidden' );
		}
		( new Schema( self::db() ) )->migrate();
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'bsc_chat_schema_ok' );
		}
		if ( array() !== $grants ) {
			( require dirname( __DIR__ ) . '/migrations/002_capabilities.php' )( $grants );
		}
		self::$services = array();
	}

	/**
	 * Recibe hechos ya autenticados por un adaptador y agenda su procesamiento.
	 *
	 * Es la puerta única hacia el hilo: el webhook (cuando se active con firma) y la simulación
	 * entran por aquí. Rechaza cuentas no configuradas antes de guardar nada.
	 *
	 * @param list<ChannelEvent> $batch Hechos del mismo remitente.
	 * @throws RuntimeException Si el módulo está apagado o falta una dependencia.
	 * @throws InvalidArgumentException Si algún hecho pertenece a una cuenta no configurada.
	 */
	public static function receive( array $batch ): void {
		if ( 'off' === self::$mode ) {
			throw new RuntimeException( 'module_off' );
		}
		foreach ( $batch as $item ) {
			if ( ! $item instanceof ChannelEvent || ( self::accounts()[ $item->event->channel ] ?? null ) !== $item->event->account ) {
				throw new InvalidArgumentException( 'unknown_account' );
			}
		}
		self::schema_guard();
		( new IngestBatch( self::events(), static fn( ChannelEvent $item ): string => EventCodec::encode( $item ) ) )->handle( $batch );
		self::$dirty = true;
		self::flush();
	}

	/** Registra las rutas REST conectadas. Una dependencia ausente deja la superficie sin rutas. */
	public static function rest(): void {
		if ( 'off' === self::$mode || ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		try {
			self::schema_guard();
			$policy = TeamPolicy::wordpress(
				static fn( int $user, int $account, int $team, string $channel ): bool => self::member( $user, $account, $team, $channel )
			);
			$guard  = new RequestGuard( $policy, self::db(), self::work(), self::crypto() );
			$routes = new Routes( $guard, null, array( self::class, 'resolve' ) );
			$actor  = static fn( int $user ): Actor => new Actor(
				$user,
				self::TEAM,
				array_values( array_filter( Capabilities::ALL, static fn( string $capability ): bool => function_exists( 'user_can' ) && user_can( $user, $capability ) ) )
			);
			$scope  = static fn( int $user, array $params ): array => self::thread_scope( $params );
			$chat   = self::chat();
			$work   = self::work();
			$queries = new InboxQueries(
				static fn( int $team, int $user, ?string $id = null ): array => self::reader( $user )->threads( $team, $user, $id ),
				static fn( int $team, string $id, ?int $before, int $limit, bool $notes ): array => self::reader( self::current_user() )->messages( $team, $id, $before, $limit, $notes ),
				static fn( int $team, int $after, int $limit, bool $can_notes ): array => self::reader( self::current_user() )->changes( $team, $after, $limit, $can_notes ),
				static fn( int $team ): array => self::agents(),
				self::cursor_key()
			);
			$read     = new MarkRead(
				$queries,
				static fn( int $team, string $id ) => $chat->get( $id, $team ),
				static function ( int $team, string $id, int $user, int $sequence ) use ( $chat ): void {
					$chat->mark_read( $id, $team, $user, $sequence );
				}
			);
			$transfer = new Transfer( $chat, $work, $policy->allows( ... ), $policy->can_take( ... ), $policy->can_assign( ... ), self::clock(), static function (): void {} );
			$reply    = new SendReply(
				$chat,
				$work,
				$policy->allows( ... ),
				static function ( Conversation $thread ): void {
					self::replies()->enqueue( $thread );
					self::$dirty = true;
				}
			);
			( new InboxController( $routes, $queries, $read, $transfer, $reply, $actor, $scope ) )->bind();
			( new NotesController( $routes, new AddNote( $chat, $work, $policy->allows( ... ) ), $queries, $actor, $scope ) )->bind();
			$config = self::config();
			( new AssistantController(
				new ConfigQueries( $config ),
				new SaveDraft( $config ),
				new Simulate( $config ),
				new PublishConfig( $config, self::closed_gate( $config ) ),
				self::ACCOUNT,
				self::TEAM,
				self::CHANNEL
			) )->bind( $routes );
			$health = new HealthQueries( self::ops() );
			( new ChannelsController( $health, self::ACCOUNT, self::TEAM, array( self::CHANNEL, 'instagram' ), $policy ) )->bind( $routes );
			( new OpsController( $health, new PauseChannel( self::ops(), self::reconcile() ), self::ACCOUNT, self::TEAM, self::CHANNEL, 'suggest' ) )->bind( $routes );
			$routes->register();
		} catch ( Throwable $error ) {
			self::contain( 'rest_unavailable' );
		}
	}

	/**
	 * Resuelve manejadores y guardias declarados por descriptor.
	 *
	 * Ningún descriptor externo está conectado todavía: cada ticket que declare un manejador
	 * debe añadir aquí su fábrica. Mientras tanto la ruta se rechaza y consta en Routes::rejected().
	 *
	 * @param string $class Clase bajo BSC\Chat\Http.
	 * @throws RuntimeException Siempre, hasta que exista una fábrica registrada.
	 */
	public static function resolve( string $class ): object {
		throw new RuntimeException( 'handler_not_wired:' . substr( hash( 'sha256', $class ), 0, 8 ) );
	}

	/** Programa el barrido periódico una sola vez y solo si hay cola disponible. */
	public static function schedule(): void {
		if ( 'off' === self::$mode || ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'bsc_chat_watchdog', null, self::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, 'bsc_chat_watchdog', array(), self::GROUP );
		}
		// Al reactivar, la próxima vez que se apague se vuelve a retirar la cola.
		if ( function_exists( 'get_option' ) && function_exists( 'delete_option' ) && false !== get_option( 'bsc_chat_retired' ) ) {
			delete_option( 'bsc_chat_retired' );
		}
	}

	/**
	 * Retira de Action Scheduler el barrido y los trabajos del chat, una sola vez tras apagar el módulo.
	 *
	 * Solo cancela acciones del grupo del módulo. Los datos del chat (hilos, mensajes, trabajos en su tabla) no se tocan.
	 */
	public static function retire(): void {
		if ( 'off' !== self::$mode || ! function_exists( 'as_unschedule_all_actions' ) || ( function_exists( 'get_option' ) && '1' === get_option( 'bsc_chat_retired' ) ) ) {
			return;
		}
		as_unschedule_all_actions( '', array(), self::GROUP );
		if ( function_exists( 'update_option' ) ) {
			update_option( 'bsc_chat_retired', '1' );
		}
	}

	/**
	 * Ejecuta un trabajo reservado de la cola.
	 *
	 * @param string $job_id Identificador del trabajo.
	 */
	public static function run_job( string $job_id ): void {
		if ( 'off' === self::$mode ) {
			return;
		}
		try {
			self::schema_guard();
			$row = self::job( $job_id );
			if ( null === $row || ! in_array( $row['kind'], self::JOB_KINDS, true ) ) {
				return;
			}
			( new Worker( self::outbox() ) )->run(
				$job_id,
				static fn( string $id, callable $begin ): string => self::handle_job( $row, $id, $begin )
			);
		} catch ( Throwable $error ) {
			self::contain( 'job_unavailable' );
		}
		self::flush();
	}

	/** Barre trabajos vencidos y concilia el canal principal. */
	public static function watchdog(): void {
		if ( 'off' === self::$mode ) {
			return;
		}
		try {
			self::schema_guard();
			self::$dirty = true;
			self::flush();
			( new Watchdog(
				self::ops(),
				self::reconcile(),
				static function ( int $account, int $team, string $channel, string $reason ): void {
					if ( function_exists( 'do_action' ) ) {
						do_action( 'bsc_chat_ops_signal', $account, $team, $channel, $reason );
					}
				}
			) )->sweep( self::ACCOUNT, self::TEAM, self::CHANNEL );
		} catch ( Throwable $error ) {
			self::contain( 'watchdog_unavailable' );
		}
	}

	/** Agenda los trabajos vencidos tras confirmar la escritura. Los fallos se contienen. */
	public static function flush(): void {
		if ( 'off' === self::$mode || ! self::$dirty ) {
			return;
		}
		self::$dirty = false;
		try {
			self::outbox()->recover();
			$db  = self::db();
			$ids = $db->get_col(
				"SELECT id FROM `{$db->prefix}bsc_chat_jobs` WHERE state='pending' AND due_at<=UTC_TIMESTAMP(6) AND kind IN ('"
				. implode( "','", self::JOB_KINDS ) . "') ORDER BY due_at,id LIMIT 100"
			);
			foreach ( is_array( $ids ) ? $ids : array() as $job_id ) {
				if ( ! function_exists( 'as_enqueue_async_action' ) ) {
					throw new RuntimeException( 'job_schedule_unavailable' );
				}
				// Encolado único: un trabajo pendiente que ya tiene su acción no se vuelve a encolar.
				as_enqueue_async_action( 'bsc_chat_job', array( (string) $job_id ), self::GROUP, true );
			}
		} catch ( Throwable $error ) {
			self::contain( 'schedule_unavailable' );
		}
	}

	/**
	 * Añade el exportador de privacidad.
	 *
	 * @param mixed $exporters Exportadores registrados.
	 * @return mixed
	 */
	public static function privacy_exporters( mixed $exporters ): mixed {
		if ( 'off' === self::$mode || ! is_array( $exporters ) ) {
			return $exporters;
		}
		try {
			return ( new PrivacyExporter( self::retention() ) )->filter( $exporters );
		} catch ( Throwable $error ) {
			self::contain( 'privacy_unavailable' );
			return $exporters;
		}
	}

	/**
	 * Añade el borrador de privacidad.
	 *
	 * @param mixed $erasers Borradores registrados.
	 * @return mixed
	 */
	public static function privacy_erasers( mixed $erasers ): mixed {
		if ( 'off' === self::$mode || ! is_array( $erasers ) ) {
			return $erasers;
		}
		try {
			return ( new PrivacyEraser( self::retention() ) )->filter( $erasers );
		} catch ( Throwable $error ) {
			self::contain( 'privacy_unavailable' );
			return $erasers;
		}
	}

	/**
	 * Despacha un trabajo reservado por su tipo.
	 *
	 * @param array{kind:string,ref_id:string,thread_id:?string,generation:?int,version:?int} $row Trabajo.
	 * @param string                                                                           $job_id Identificador del trabajo.
	 * @param callable                                                                         $begin Inicio de transporte.
	 * @return string Resultado para la cola.
	 */
	private static function handle_job( array $row, string $job_id, callable $begin ): string {
		if ( str_starts_with( $row['kind'], 'meta_ingest_' ) ) {
			foreach ( self::events()->batches( array( $row['ref_id'] ) ) as $batch ) {
				self::process_event()->handle( $batch );
			}
			self::$dirty = true;
			return 'done';
		}
		if ( 'assistant.turn' === $row['kind'] ) {
			if ( null === $row['thread_id'] || null === $row['generation'] || null === $row['version'] ) {
				return 'done';
			}
			$text = self::turn_text( $row['ref_id'], $row['thread_id'] );
			if ( null !== $text ) {
				self::process_turn()->handle( $row['thread_id'], self::TEAM, $row['generation'], $row['version'], $text );
			}
			self::$dirty = true;
			return 'done';
		}
		return self::deliver()->handle( $job_id, $begin );
	}

	/**
	 * Lee el tipo y las referencias de un trabajo.
	 *
	 * @param string $job_id Identificador.
	 * @return array{kind:string,ref_id:string,thread_id:?string,generation:?int,version:?int}|null
	 */
	private static function job( string $job_id ): ?array {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $job_id ) ) {
			return null;
		}
		$db  = self::db();
		$row = $db->get_row(
			$db->prepare( "SELECT kind,ref_id,thread_id,generation,version FROM `{$db->prefix}bsc_chat_jobs` WHERE id=%s", $job_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'kind'       => (string) $row['kind'],
			'ref_id'     => (string) $row['ref_id'],
			'thread_id'  => isset( $row['thread_id'] ) ? (string) $row['thread_id'] : null,
			'generation' => isset( $row['generation'] ) ? (int) $row['generation'] : null,
			'version'    => isset( $row['version'] ) ? (int) $row['version'] : null,
		);
	}

	/**
	 * Descifra el texto del hecho que abrió el turno.
	 *
	 * @param string $event_id Evento de referencia del trabajo.
	 * @param string $thread_id Hilo del trabajo.
	 */
	private static function turn_text( string $event_id, string $thread_id ): ?string {
		$db  = self::db();
		$row = $db->get_row(
			$db->prepare( "SELECT HEX(dedupe_key) AS k,payload_cipher FROM `{$db->prefix}bsc_chat_events` WHERE id=%s AND thread_id=%s AND state='processed'", $event_id, $thread_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! isset( $row['payload_cipher'] ) ) {
			return null;
		}
		return EventCodec::decode( self::crypto()->decrypt( (string) $row['payload_cipher'], 'event:' . strtolower( (string) $row['k'] ) ) )->text;
	}

	/**
	 * Registra un fallo contenido para el diagnóstico, sin datos personales.
	 *
	 * @param string $code Código fijo.
	 */
	private static function contain( string $code ): void {
		self::$failure = $code;
	}

	/** Comprueba que el esquema esté completo. Un esquema ausente deja la operación sin servicio. */
	private static function schema_guard(): void {
		$ready = self::$services['schema_ready'] ?? null;
		if ( null === $ready ) {
			$cached = function_exists( 'get_transient' ) ? get_transient( 'bsc_chat_schema_ok' ) : false;
			$ready  = '1' === $cached ? true : ( '0' === $cached ? false : null );
			if ( null === $ready ) {
				$ready = ( new Schema( self::db() ) )->ready();
				// El resultado negativo se recuerda pocos segundos para no repetir la verificación completa en cada petición.
				if ( function_exists( 'set_transient' ) ) {
					set_transient( 'bsc_chat_schema_ok', $ready ? '1' : '0', $ready ? 300 : 15 );
				}
			}
			self::$services['schema_ready'] = $ready;
		}
		if ( true !== $ready ) {
			throw new RuntimeException( 'schema_unavailable' );
		}
	}

	/**
	 * Memoriza un servicio de la petición.
	 *
	 * @param string   $key Nombre.
	 * @param callable $make Fábrica.
	 */
	private static function once( string $key, callable $make ): mixed {
		return self::$services[ $key ] ??= $make();
	}

	/** Conexión del sitio. */
	private static function db(): wpdb {
		$db = $GLOBALS['wpdb'] ?? null;
		if ( ! $db instanceof wpdb ) {
			throw new RuntimeException( 'database_unavailable' );
		}
		return $db;
	}

	/** Reloj UTC del sistema. */
	private static function clock(): Clock {
		$clock = self::once(
			'clock',
			static fn(): Clock => new class() implements Clock {
				/** Instante actual en UTC. */
				public function now(): DateTimeImmutable {
					return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				}
			}
		);
		return $clock instanceof Clock ? $clock : throw new RuntimeException( 'clock_unavailable' );
	}

	/** Transacciones compartidas. */
	private static function work(): UnitOfWork {
		$work = self::once( 'work', static fn(): UnitOfWork => new UnitOfWork( self::db() ) );
		return $work instanceof UnitOfWork ? $work : throw new RuntimeException( 'work_unavailable' );
	}

	/**
	 * Cifrado derivado de una clave maestra en base64 de al menos 32 bytes.
	 *
	 * @throws RuntimeException Si la clave falta o no es válida.
	 */
	private static function crypto(): Encryption {
		$crypto = self::once(
			'crypto',
			static function (): Encryption {
				$master = Secrets::get( 'encryption' );
				$raw    = null === $master ? false : base64_decode( $master, true );
				if ( false === $raw || strlen( $raw ) < 32 ) {
					throw new RuntimeException( 'encryption_unavailable' );
				}
				return new Encryption(
					'v1',
					array( 'v1' => hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/encrypt/v1' ) ),
					hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/fingerprint/v1' )
				);
			}
		);
		return $crypto instanceof Encryption ? $crypto : throw new RuntimeException( 'encryption_unavailable' );
	}

	/** Clave privada para autenticar cursores, derivada de la misma clave maestra. */
	private static function cursor_key(): string {
		return hash_hmac( 'sha256', 'cursor', (string) Secrets::get( 'encryption' ), true );
	}

	/** Auditoría de cambios. */
	private static function audit(): AuditStore {
		$audit = self::once( 'audit', static fn(): AuditStore => new AuditStore( self::db(), self::work() ) );
		return $audit instanceof AuditStore ? $audit : throw new RuntimeException( 'audit_unavailable' );
	}

	/** Historial de conversaciones. */
	private static function chat(): ChatStore {
		$chat = self::once( 'chat', static fn(): ChatStore => new ChatStore( self::db(), self::work(), self::crypto(), self::audit() ) );
		return $chat instanceof ChatStore ? $chat : throw new RuntimeException( 'chat_unavailable' );
	}

	/** Registro de eventos con su trabajo. */
	private static function events(): EventStore {
		$events = self::once( 'events', static fn(): EventStore => new EventStore( self::db(), self::work(), self::crypto() ) );
		return $events instanceof EventStore ? $events : throw new RuntimeException( 'events_unavailable' );
	}

	/** Cola duradera. */
	private static function outbox(): Outbox {
		$outbox = self::once( 'outbox', static fn(): Outbox => new Outbox( self::db(), self::clock() ) );
		return $outbox instanceof Outbox ? $outbox : throw new RuntimeException( 'outbox_unavailable' );
	}

	/** Cola de respuestas. */
	private static function replies(): ReplyQueue {
		$replies = self::once( 'replies', static fn(): ReplyQueue => new ReplyQueue( self::db(), self::work() ) );
		return $replies instanceof ReplyQueue ? $replies : throw new RuntimeException( 'replies_unavailable' );
	}

	/** Versiones de configuración. */
	private static function config(): ConfigStore {
		$config = self::once( 'config', static fn(): ConfigStore => new ConfigStore( self::db(), self::work() ) );
		return $config instanceof ConfigStore ? $config : throw new RuntimeException( 'config_unavailable' );
	}

	/**
	 * Puerta de publicación cerrada: el corpus empaquetado de evaluación aún no existe.
	 *
	 * Sin él, publicar saltaría la evaluación de seguridad. El borrador y la simulación siguen disponibles.
	 *
	 * @param ConfigStore $config Almacén de versiones.
	 */
	private static function closed_gate( ConfigStore $config ): PublishGate {
		return new PublishGate(
			new RunCorpus( static fn(): string => 'handoff' ),
			$config,
			static fn(): mixed => null
		);
	}

	/** Estado y salud de los canales. */
	private static function ops(): OperationsStore {
		$ops = self::once(
			'ops',
			static fn(): OperationsStore => new OperationsStore(
				self::db(),
				self::work(),
				self::audit(),
				self::clock(),
				static fn( int $account, string $channel ): string => self::account_key( $channel ),
				static fn( int $account, string $channel ): array => self::probe( $channel )
			)
		);
		return $ops instanceof OperationsStore ? $ops : throw new RuntimeException( 'ops_unavailable' );
	}

	/** Conciliación de reservas, pagos y trabajos. */
	private static function reconcile(): Reconcile {
		$reconcile = self::once(
			'reconcile',
			static function (): Reconcile {
				$recovery = new OperationsRecovery(
					self::db(),
					self::work(),
					self::audit(),
					self::clock(),
					static fn( int $account, string $channel ): string => self::account_key( $channel ),
					// Sin lectura de pedidos conectada el estado es desconocido y no se concilia ningún pago.
					static fn( int $order ): ?bool => null
				);
				return new Reconcile( $recovery->reservations( ... ), $recovery->payments( ... ), $recovery->jobs( ... ) );
			}
		);
		return $reconcile instanceof Reconcile ? $reconcile : throw new RuntimeException( 'reconcile_unavailable' );
	}

	/** Exportación y borrado de privacidad. */
	private static function retention(): Retention {
		$retention = self::once( 'retention', static fn(): Retention => new Retention( new PrivacyStore( self::db(), self::work(), self::crypto() ) ) );
		return $retention instanceof Retention ? $retention : throw new RuntimeException( 'retention_unavailable' );
	}

	/** Procesa los hechos de entrada de un remitente. */
	private static function process_event(): ProcessEvent {
		$process = self::once(
			'process_event',
			static function (): ProcessEvent {
				$events   = self::events();
				$transfer = self::transfer();
				return new ProcessEvent(
					self::chat(),
					self::work(),
					static function ( string $channel, string $account ): int {
						if ( ( self::accounts()[ $channel ] ?? null ) !== $account ) {
							throw new InvalidArgumentException( 'unknown_account' );
						}
						return self::TEAM;
					},
					$events->claim( ... ),
					$events->fresh( ... ),
					static function ( Conversation $thread, Identity $identity ): void {
						self::withdraw( $thread, $identity->account, $identity->channel );
					},
					// Los acuses quedan en el registro de eventos para la conciliación. Aún no actualizan el mensaje.
					static function ( ChannelEvent $item ): void {},
					static function ( Conversation $thread, ChannelEvent $item ) use ( $transfer ): void {
						$transfer->request_from_turn( $thread, 'needs_review' );
					},
					$events->turn( ... ),
					static fn( string $channel, string $account ): bool => ( self::accounts()[ $channel ] ?? null ) === $account
				);
			}
		);
		return $process instanceof ProcessEvent ? $process : throw new RuntimeException( 'process_event_unavailable' );
	}

	/** Transiciones de traspaso sin permisos de sesión: solo las usa el flujo interno. */
	private static function transfer(): Transfer {
		$transfer = self::once(
			'transfer',
			static function (): Transfer {
				$deny = static fn(): bool => false;
				return new Transfer( self::chat(), self::work(), $deny, $deny, $deny, self::clock(), static function (): void {} );
			}
		);
		return $transfer instanceof Transfer ? $transfer : throw new RuntimeException( 'transfer_unavailable' );
	}

	/** Procesa el turno del asistente. En supervisión solo sugiere. */
	private static function process_turn(): ProcessTurn {
		$turn = self::once(
			'process_turn',
			static function (): ProcessTurn {
				$replies = self::replies();
				$copy    = self::copy();
				$rules   = new LocalRules();
				$actions = new ActionRegistry(
					array(
						Intent::Greet->value    => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'greeting' ),
						Intent::Other->value    => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'scope' ),
						Intent::Explore->value  => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'explore' ),
						Intent::Pause->value    => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'pause' ),
						Intent::Decline->value  => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'decline-offer' ),
						Intent::Buy->value      => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'buy' ),
					)
				);
				return new ProcessTurn(
					self::chat(),
					self::work(),
					self::clock(),
					new ContextBuilder(),
					$actions,
					static fn( SafeContext $context ): ?Intent => $rules->classify( $context ),
					// Sin proveedor de IA conectado: lo que las reglas locales no resuelven pasa a una persona.
					static fn( string $thread, string $request ) => null,
					static fn( Conversation $thread ): bool => true,
					static function ( Conversation $thread ) use ( $replies ): void {
						$replies->enqueue_bot( $thread );
						self::$dirty = true;
					},
					// El estado «en espera» ya es el aviso persistente que ve el panel.
					static function ( Conversation $thread ): void {},
					static function ( Conversation $thread, string $reason ): void {
						$channel = self::thread_channel( $thread->id );
						self::withdraw( $thread, self::accounts()[ $channel ] ?? '', $channel );
					},
					new AutonomyPolicy( new AutonomyStore( self::db(), self::work() ), self::clock(), work: self::work() ),
					static fn( Conversation $thread ): string => self::thread_channel( $thread->id )
				);
			}
		);
		return $turn instanceof ProcessTurn ? $turn : throw new RuntimeException( 'process_turn_unavailable' );
	}

	/** Textos compilados del módulo o el sustituto de ensayo. */
	private static function copy(): ReplyComposer {
		$override = self::$overrides['catalog'] ?? null;
		return is_array( $override ) ? new MarkdownReplies( $override ) : MarkdownReplies::bundled();
	}

	/** Entrega protegida con el transporte del modo. */
	private static function deliver(): DeliverMessage {
		$deliver = self::once(
			'deliver',
			static function (): DeliverMessage {
				$ops      = self::ops();
				$policies = array();
				foreach ( self::accounts() as $channel => $account ) {
					$policies[ $channel ][ $account ] = array(
						'version'        => 'v1',
						'window_seconds' => 86400,
						'templates'      => array(),
					);
				}
				$store = new MessageDeliveryStore(
					self::db(),
					self::work(),
					self::chat(),
					self::crypto(),
					self::audit(),
					static function ( Identity $identity, Conversation $thread, $message, string $purpose ) use ( $ops ): array {
						return array(
							'paused' => $ops->state( self::ACCOUNT, self::TEAM, $identity->channel )['paused'],
							'grant'  => array(
								'channel' => $identity->channel,
								'account' => $identity->account,
								'sender'  => $identity->subject,
								'purpose' => $purpose,
								// Solo el servicio dentro de la ventana está conectado. Pedidos y campañas exigen su consentimiento.
								'granted' => 'service' === $purpose,
							),
							'events' => self::window_events( $thread->id ),
						);
					}
				);
				return new DeliverMessage(
					$store,
					new ChannelPolicy( self::clock(), $policies ),
					self::clock(),
					static function ( MessageDeliveryContext $context ): bool {
						$author = $context->message->author;
						if ( 'bot' === $author ) {
							return true;
						}
						$actor = $context->message->actor_id;
						return null !== $actor && function_exists( 'user_can' ) && user_can( $actor, 'bsc_chat_reply' )
							&& self::member( $actor, self::ACCOUNT, self::TEAM, $context->identity->channel );
					},
					static fn( string $channel, string $account ): ?ChannelAdapter => self::adapter( $channel, $account ),
					null
				);
			}
		);
		return $deliver instanceof DeliverMessage ? $deliver : throw new RuntimeException( 'deliver_unavailable' );
	}

	/**
	 * Transporte del canal. Solo existe el simulado: no hay ningún transporte real conectado.
	 *
	 * @param string $channel Canal.
	 * @param string $account Cuenta del proveedor.
	 */
	private static function adapter( string $channel, string $account ): ?ChannelAdapter {
		if ( 'simulation' !== self::$mode || ( self::accounts()[ $channel ] ?? null ) !== $account ) {
			return null;
		}
		$override = self::$overrides['transport'] ?? null;
		if ( $override instanceof ChannelAdapter ) {
			return $override;
		}
		return new class() implements ChannelAdapter {
			/**
			 * La simulación no recibe tráfico del proveedor.
			 *
			 * @param array<string,mixed> $data Evento.
			 * @throws InvalidArgumentException Siempre.
			 */
			public function normalize( array $data ): InboundEvent {
				throw new InvalidArgumentException( 'simulation_has_no_inbound' );
			}

			/**
			 * Acepta el mensaje sin salir a la red.
			 *
			 * @param string $account Cuenta.
			 * @param string $sender Destinatario.
			 * @param string $body Texto.
			 */
			public function send( string $account, string $sender, string $body ): DeliveryResult {
				return new DeliveryResult( Delivery::Sent, 'sim-' . bin2hex( random_bytes( 8 ) ) );
			}
		};
	}

	/**
	 * Hechos recibidos que mantienen abierta la ventana de respuesta.
	 *
	 * @param string $thread_id Hilo.
	 * @return list<array{event:InboundEvent,kind:string,echo:bool,private:bool}>
	 */
	private static function window_events( string $thread_id ): array {
		$db   = self::db();
		$rows = $db->get_results(
			$db->prepare(
				"SELECT HEX(dedupe_key) AS k,payload_cipher FROM `{$db->prefix}bsc_chat_events` WHERE thread_id=%s AND kind='message.text' AND state='processed' ORDER BY occurred_at DESC LIMIT 5",
				$thread_id
			),
			ARRAY_A
		);
		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item     = EventCodec::decode( self::crypto()->decrypt( (string) $row['payload_cipher'], 'event:' . strtolower( (string) $row['k'] ) ) );
			$result[] = array(
				'event'   => $item->event,
				'kind'    => $item->kind,
				'echo'    => false,
				'private' => true,
			);
		}
		return $result;
	}

	/**
	 * Cuentas del proveedor por canal. En simulación son fijas y ficticias.
	 *
	 * @return array<string,string>
	 */
	private static function accounts(): array {
		if ( 'simulation' === self::$mode ) {
			return array(
				'whatsapp'  => 'bsc-simulacion-wa',
				'instagram' => 'bsc-simulacion-ig',
			);
		}
		$result = array();
		foreach ( array(
			'whatsapp'  => 'BSC_CHAT_WHATSAPP_ACCOUNT',
			'instagram' => 'BSC_CHAT_INSTAGRAM_ACCOUNT',
		) as $channel => $name ) {
			$value = getenv( $name );
			if ( is_string( $value ) && 1 === preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $value ) ) {
				$result[ $channel ] = $value;
			}
		}
		return $result;
	}

	/**
	 * Huella de la cuenta del canal, igual que la de las identidades guardadas.
	 *
	 * @param string $channel Canal.
	 */
	private static function account_key( string $channel ): string {
		$account = self::accounts()[ $channel ] ?? '';
		return '' === $account ? str_repeat( '0', 64 ) : bin2hex( self::crypto()->fingerprint( $account, 'account:' . $channel ) );
	}

	/**
	 * Estado observado del canal. Sin transporte real, solo la simulación figura conectada.
	 *
	 * @param string $channel Canal.
	 * @return array{connected:bool,inbound:bool,checked_at:string,review:bool}
	 */
	private static function probe( string $channel ): array {
		$live = 'simulation' === self::$mode && isset( self::accounts()[ $channel ] );
		return array(
			'connected'  => $live,
			'inbound'    => $live,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'review'     => false,
		);
	}

	/**
	 * Retira las finalidades comerciales del remitente.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $account Cuenta del proveedor.
	 * @param string       $channel Canal.
	 */
	private static function withdraw( Conversation $thread, string $account, string $channel ): void {
		$withdraw = new WithdrawConsent( new ConsentStore( self::db(), self::work(), self::crypto() ), self::clock() );
		$scope    = array(
			'thread_id'   => $thread->id,
			'identity_id' => $thread->identity_id,
			'account'     => $account,
			'channel'     => $channel,
			'team'        => self::TEAM,
		);
		foreach ( array( 'marketing', 'order_updates' ) as $purpose ) {
			$withdraw->handle( $scope, $purpose, $thread->version );
		}
	}

	/**
	 * Ámbito vigente de un objeto, leído del servidor y nunca del cuerpo.
	 *
	 * @param array<string,mixed> $params Parámetros de ruta.
	 * @return array{account:int,team:int,channel:string,assignee:?int,state:string}
	 * @throws Errors Si el hilo no existe en el equipo.
	 */
	private static function thread_scope( array $params ): array {
		$id = $params['thread_id'] ?? null;
		if ( ! is_string( $id ) ) {
			return array(
				'account'  => self::ACCOUNT,
				'team'     => self::TEAM,
				'channel'  => self::CHANNEL,
				'assignee' => null,
				'state'    => '',
			);
		}
		$thread = self::chat()->get( $id, self::TEAM ) ?? throw new Errors( 'not_found' );
		return array(
			'account'  => self::ACCOUNT,
			'team'     => self::TEAM,
			'channel'  => self::thread_channel( $id ),
			'assignee' => $thread->owner_id,
			'state'    => $thread->state->value,
		);
	}

	/**
	 * Canal de la identidad de un hilo.
	 *
	 * @param string $thread_id Hilo.
	 * @throws Errors Si el hilo no existe en el equipo.
	 */
	private static function thread_channel( string $thread_id ): string {
		$db      = self::db();
		$channel = $db->get_var(
			$db->prepare(
				"SELECT i.channel FROM `{$db->prefix}bsc_chat_threads` t JOIN `{$db->prefix}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d",
				$thread_id,
				self::TEAM
			)
		);
		if ( ! is_string( $channel ) || ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ) {
			throw new Errors( 'not_found' );
		}
		return $channel;
	}

	/**
	 * Lector de la bandeja acotado a las cuentas configuradas.
	 *
	 * @param int $user Usuario autenticado.
	 */
	private static function reader( int $user ): InboxReader {
		$accounts = array();
		foreach ( self::accounts() as $channel => $account ) {
			$accounts[] = array(
				'channel' => $channel,
				'account' => $account,
			);
		}
		return new InboxReader( self::db(), self::crypto(), self::TEAM, $user, $accounts );
	}

	/** Usuario autenticado de la petición. */
	private static function current_user(): int {
		return function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
	}

	/**
	 * Agentes del equipo que pueden responder.
	 *
	 * @return list<array{id:int,display_name:string}>
	 */
	private static function agents(): array {
		if ( ! function_exists( 'get_users' ) ) {
			return array();
		}
		$result = array();
		foreach ( get_users( array( 'capability' => 'bsc_chat_reply' ) ) as $user ) {
			$result[] = array(
				'id'           => (int) $user->ID,
				'display_name' => (string) $user->display_name,
			);
		}
		return $result;
	}

	/**
	 * Pertenencia al equipo: la capacidad de leer y un canal conocido.
	 *
	 * @param int    $user Usuario.
	 * @param int    $account Cuenta interna.
	 * @param int    $team Equipo.
	 * @param string $channel Canal.
	 */
	private static function member( int $user, int $account, int $team, string $channel ): bool {
		return self::ACCOUNT === $account && self::TEAM === $team && in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			&& function_exists( 'user_can' ) && user_can( $user, 'bsc_chat_read' );
	}

	/**
	 * Read a strict flag and record invalid configuration without its value.
	 *
	 * @param string   $name    Approved environment setting.
	 * @param string[] $missing Setting names requiring attention.
	 * @param bool     $fallback Value if the setting is absent.
	 */
	private static function flag( string $name, array &$missing, bool $fallback = false ): bool {
		$value = getenv( $name );
		if ( false === $value || '' === $value ) {
			return $fallback;
		}
		if ( '0' === $value || 'false' === $value ) {
			return false;
		}
		if ( '1' === $value || 'true' === $value ) {
			return true;
		}
		$missing[] = $name;
		return false;
	}
}
