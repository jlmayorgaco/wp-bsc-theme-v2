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
use BSC\Chat\Admin\Manifest;
use BSC\Chat\Admin\Menu;
use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Admin\PrivacyExporter;
use BSC\Chat\Admin\PrivacyPurposes;
use BSC\Chat\Admin\TeamMembership;
use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\Admission;
use BSC\Chat\Application\Assistant\ApplyPlaybook;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\HandleMedia;
use BSC\Chat\Application\Assistant\MediaReview;
use BSC\Chat\Application\Assistant\TranscribeVoice;
use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\OrderTool;
use BSC\Chat\Application\Assistant\Tools\PointsTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Loyalty\PointsValue;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Infrastructure\AI\DeepSeekClassifier;
use BSC\Chat\Infrastructure\AI\GeminiMediaAnalyzer;
use BSC\Chat\Infrastructure\AI\MediaUsageStore;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MeteredClassifier;
use BSC\Chat\Infrastructure\AI\ModelReplyWriter;
use BSC\Chat\Infrastructure\AI\ResponseGuard;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Infrastructure\Db\UsageStore;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Infrastructure\Store\AddressRequests;
use BSC\Chat\Infrastructure\Store\ContactReservations;
use BSC\Chat\Infrastructure\Store\Delivery as DeliveryStore;
use BSC\Chat\Infrastructure\Store\ThreadLinks;
use BSC\Chat\Infrastructure\Store\WooPaid;
use BSC\Chat\Infrastructure\Store\WooPaymentReviews;
use BSC\Chat\Application\AfterSales\AskAboutDelivery;
use BSC\Chat\Application\AfterSales\DeliveryWatch;
use BSC\Chat\Application\Loyalty\ChatRedemption;
use BSC\Chat\Application\Outreach\CancelRecoveryFollowups;
use BSC\Chat\Infrastructure\Store\ChatPointsRedeemer;
use BSC\Chat\Application\AfterSales\OpenIssue;
use BSC\Chat\Application\AfterSales\PrepareShipment;
use BSC\Chat\Application\AfterSales\RecordDeliveryReply;
use BSC\Chat\Application\Inbox\LinkThreads;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Application\Sales\ChangeAddress;
use BSC\Chat\Application\Sales\OnPaid;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Application\Sales\ResendPayLink;
use BSC\Chat\Application\Web\ContinueOnWhatsApp;
use BSC\Chat\Application\Web\LeaveContact;
use BSC\Chat\Application\Web\RecordHandoffSummary;
use BSC\Chat\Application\Web\WhatsAppNumber;
use BSC\Chat\Infrastructure\Store\CommercialCommerce;
use BSC\Chat\Infrastructure\Store\CommercialContactFacts;
use BSC\Chat\Infrastructure\Store\ContactFactsAdapter;
use BSC\Chat\Infrastructure\Store\CommercialDeliveryGuard;
use BSC\Chat\Infrastructure\Store\FollowupRecipient;
use BSC\Chat\Application\Assistant\BusinessHours;
use BSC\Chat\Application\Assistant\ConfigQueries;
use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\Assistant\PublishGate;
use BSC\Chat\Application\Assistant\PublicationChecks;
use BSC\Chat\Application\Assistant\SaveDraft;
use BSC\Chat\Application\Assistant\Simulate;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\AddNote;
use BSC\Chat\Application\Inbox\AutoAssign;
use BSC\Chat\Application\Inbox\ConversationTurn;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\Inbox\QuickReplies;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\SyncConversation;
use BSC\Chat\Application\Inbox\Snooze;
use BSC\Chat\Application\Inbox\Tags;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Application\Knowledge\SaveEntry;
use BSC\Chat\Application\Knowledge\ApprovedPairs;
use BSC\Chat\Application\Knowledge\RoutineOrder;
use BSC\Chat\Application\Knowledge\CheckCompatibility;
use BSC\Chat\Application\Loyalty\SaveSkinProfile;
use BSC\Chat\Application\Sales\RoutineAdvisor;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Infrastructure\Store\GrowthBundles;
use BSC\Chat\Infrastructure\Store\ProductFacts;
use BSC\Chat\Application\Operations\ControlSummary;
use BSC\Chat\Application\Operations\DailyDigest;
use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\NotifyTeam;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\ProviderIncident;
use BSC\Chat\Application\Operations\ProviderKeys;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Application\Operations\PrivacyJobs;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\WithdrawConsent;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\Playbook;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Http\AssistantController;
use BSC\Chat\Http\AutonomyController;
use BSC\Chat\Http\ChannelsController;
use BSC\Chat\Http\ControlController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\InboxController;
use BSC\Chat\Http\InboxToolsController;
use BSC\Chat\Http\KnowledgeController;
use BSC\Chat\Http\NotifyController;
use BSC\Chat\Http\NotesController;
use BSC\Chat\Http\OpsController;
use BSC\Chat\Http\ProviderKeysController;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Http\TeamController;
use BSC\Chat\Http\WebChatController;
use BSC\Chat\Infrastructure\AI\ContextBuilder;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\AutonomyStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ConfigStore;
use BSC\Chat\Infrastructure\Db\ConsentStore;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\InboxRevision;
use BSC\Chat\Infrastructure\Db\InboxToolsStore;
use BSC\Chat\Infrastructure\Db\KnowledgeStore;
use BSC\Chat\Infrastructure\Db\MessageDeliveryStore;
use BSC\Chat\Infrastructure\Db\NotifyStore;
use BSC\Chat\Infrastructure\Db\OperationsRecovery;
use BSC\Chat\Infrastructure\Db\OperationsStore;
use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Db\TurnStore;
use BSC\Chat\Infrastructure\Db\PlaybookStore;
use BSC\Chat\Infrastructure\Db\ScriptStore;
use BSC\Chat\Http\ScriptController;
use BSC\Chat\Infrastructure\Db\PrivacyStore;
use BSC\Chat\Infrastructure\Db\PurposeStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\ShadowStore;
use BSC\Chat\Infrastructure\Db\SkinProfileStore;
use BSC\Chat\Infrastructure\Db\TeamStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Meta\ChannelEvidence;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Meta\MediaFetcher;
use BSC\Chat\Infrastructure\Meta\GraphTemplateHttp;
use BSC\Chat\Infrastructure\Meta\GraphTemplateReader;
use BSC\Chat\Infrastructure\Meta\SeatApproval;
use BSC\Chat\Infrastructure\AI\SpeechTranscriber;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Infrastructure\Meta\GraphHttp;
use BSC\Chat\Infrastructure\Meta\Instagram as MetaInstagram;
use BSC\Chat\Infrastructure\Meta\InstagramCredentials as MetaInstagramCredentials;
use BSC\Chat\Infrastructure\Meta\Receipts;
use BSC\Chat\Infrastructure\Meta\TemplateSender;
use BSC\Chat\Infrastructure\Meta\Transport as MetaTransport;
use BSC\Chat\Infrastructure\Meta\WhatsApp as MetaWhatsApp;
use BSC\Chat\Http\MetaEndpoints;
use BSC\Chat\Infrastructure\Notify\Mail;
use BSC\Chat\Infrastructure\Notify\WebPush;
use BSC\Chat\Infrastructure\Queue\Watchdog;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Infrastructure\Configuration;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Security\RequestOrigin;
use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Infrastructure\Store\BscCatalog;
use BSC\Chat\Infrastructure\Store\WhatsAppOrder;
use BSC\Chat\Infrastructure\Store\WooGuestProfile;
use BSC\Chat\Infrastructure\Store\WompiCheckout;
use BSC\Chat\Application\Sales\WhatsAppCheckout;
use BSC\Chat\Application\Sales\WhatsAppIdentity;
use BSC\Chat\Application\Sales\WhatsAppLink;
use BSC\Chat\Http\GuestProfileRoute;
use BSC\Chat\Http\WhatsAppVerificationRoute;
use BSC\Chat\Infrastructure\Db\WhatsAppIdentityStore;
use BSC\Chat\Infrastructure\Store\WooCheckout;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Infrastructure\Db\CartStore;
use BSC\Chat\Infrastructure\Db\CheckoutStore;
use BSC\Chat\Infrastructure\Db\RedeemLinks;
use BSC\Chat\Infrastructure\Web\WooSessionCart;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\BudgetMemory;
use BSC\Chat\Application\Sales\BuildSelection;
use BSC\Chat\Application\Sales\ApprovedCheckout;
use BSC\Chat\Application\Sales\OrderRequest;
use BSC\Chat\Application\Sales\BindOrder;
use BSC\Chat\Application\Sales\CancelCart;
use BSC\Chat\Application\Sales\ConfirmSelection;
use BSC\Chat\Application\Sales\ConfirmCod;
use BSC\Chat\Infrastructure\Store\CodConfirmations;
use BSC\Chat\Application\Sales\LinkRules;
use BSC\Chat\Application\Sales\PrepareLink;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Sales\ReconcileOrder;
use BSC\Chat\Application\Sales\RedeemCart;
use BSC\Chat\Application\Sales\ResolveLink;
use BSC\Chat\Application\Sales\SalesQueries;
use BSC\Chat\Application\Sales\ShareLink;
use BSC\Chat\Application\Web\AddToCart;
use BSC\Chat\Application\Web\CheckoutAction;
use BSC\Chat\Application\Web\PageContext;
use BSC\Chat\Domain\Sales\LinkContext;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\Redemption;
use BSC\Chat\Http\CartPage;
use BSC\Chat\Http\LinkController;
use BSC\Chat\Http\SalesController;
use BSC\Chat\Http\WebCartController;
use BSC\Chat\Application\Assistant\ExplainTurn;
use BSC\Chat\Application\Assistant\PlayTurn;
use BSC\Chat\Application\Extensions\ExtensionActions;
use BSC\Chat\Application\Operations\AuditQueries;
use BSC\Chat\Application\Operations\ChannelChecklist;
use BSC\Chat\Application\Outreach\CancelFollowup;
use BSC\Chat\Application\Outreach\OutreachQueries;
use BSC\Chat\Application\Outreach\UpdateRules;
use BSC\Chat\Http\AuditController;
use BSC\Chat\Http\ChannelSetupController;
use BSC\Chat\Http\ExtensionsController;
use BSC\Chat\Http\FollowupsController;
use BSC\Chat\Http\PlaygroundController;
use BSC\Chat\Http\SimulationController;
use BSC\Chat\Http\PracticeAdviceController;
use BSC\Chat\Http\SearchController;
use BSC\Chat\Application\Assistant\PracticeAdvice;
use BSC\Chat\Application\Assistant\PracticeStore;
use BSC\Chat\Application\Assistant\PracticeLanguage;
use BSC\Chat\Application\Assistant\PracticePlan;
use BSC\Chat\Infrastructure\AI\PracticeQuota;
use BSC\Chat\Infrastructure\AI\ConnectionDiagnostics;
use BSC\Chat\Infrastructure\Simulation\PersistentStore as SimulationPersistentStore;
use BSC\Chat\Infrastructure\Simulation\World as SimulationWorld;
use BSC\Chat\Infrastructure\Db\CorpusCases;
use BSC\Chat\Infrastructure\Db\FollowupStore;
use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Application\Analytics\EraseSubject;
use BSC\Chat\Application\Analytics\ExperimentReport;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\LostDemand;
use BSC\Chat\Application\Analytics\ObjectionReport;
use BSC\Chat\Application\Analytics\ReconcilePayments;
use BSC\Chat\Application\Analytics\RecoverPayments;
use BSC\Chat\Application\Outreach\AutomationQueries;
use BSC\Chat\Application\Outreach\BuildAudience;
use BSC\Chat\Application\Outreach\CampaignOutcome;
use BSC\Chat\Application\Outreach\CampaignResults;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Outreach\SeasonCalendar;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\CampaignLimits;
use BSC\Chat\Infrastructure\Meta\TemplateRegistry;
use BSC\Chat\Http\AutomationsController;
use BSC\Chat\Http\CampaignsController;
use BSC\Chat\Http\DemandController;
use BSC\Chat\Http\ReportsController;
use BSC\Chat\Infrastructure\Analytics\AnalyticsErasureStore;
use BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Infrastructure\Analytics\WooOrderReader;
use BSC\Chat\Infrastructure\Db\AutomationSettings;
use BSC\Chat\Infrastructure\Db\CampaignStore;
use BSC\Chat\Infrastructure\Store\CampaignSources;
use BSC\Chat\Application\Workshops\CheckIn;
use BSC\Chat\Application\Workshops\NotifySeats;
use BSC\Chat\Application\Workshops\OnBookingConfirmed;
use BSC\Chat\Admin\WorkshopKits;
use BSC\Chat\Http\WorkshopPage;
use BSC\Chat\Infrastructure\Db\Attendance;
use BSC\Chat\Infrastructure\Store\PointsSource;
use BSC\Chat\Infrastructure\Store\WorkshopCheckout;
use BSC\Chat\Storefront\CartRoute;
use BSC\Chat\Infrastructure\Web\ContactVault;
use BSC\Chat\Infrastructure\Web\HandoffVault;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use BSC\Chat\Infrastructure\Web\WebChannel;
use BSC\Chat\Infrastructure\Web\WebEvidence;
use BSC\Chat\Infrastructure\Web\WebHold;
use BSC\Chat\Infrastructure\Web\WooCardMedia;
use BSC\Chat\Infrastructure\Web\WooNudgeFacts;
use BSC\Chat\Application\Web\NudgeRules;
use BSC\Chat\Application\Web\ProductCards;
use BSC\Chat\Application\Web\WebNudge;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\ChannelPolicy as ChannelPolicyPort;
use BSC\Chat\Ports\AudioSource;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ImageSource;
use BSC\Chat\Ports\MediaAnalyzer;
use BSC\Chat\Ports\Transcriber;
use BSC\Chat\Ports\EventStore as EventStorePort;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Storefront\Widget;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use wpdb;

// `flag()` la necesita antes de que exista el autoload (arneses que cargan Module.php a mano).
require_once __DIR__ . '/Infrastructure/Configuration.php';

/**
 * Registers the module once per WordPress request and composes its services.
 *
 * Reglas de la composición:
 * - Con el módulo apagado no se registra ningún gancho de operación y los que ya existieran salen sin hacer nada.
 * - Los servicios se construyen bajo demanda. El arranque no toca la base de datos, la red ni WooCommerce.
 * - Un fallo de dependencia (esquema, clave, base de datos) se contiene dentro de la operación del chat.
 *   Nunca se propaga a la tienda, la caja ni la portada.
 * - Los transportes de red solo se construyen en modo supervisado. El modo simulación usa un transporte sin red.
 */
final class Module {
	/** Equipo y cuenta del lanzamiento: un único equipo atiende una única cuenta. */
	private const TEAM    = 1;
	private const ACCOUNT = 1;

	/**
	 * Columnas con datos cifrados con la clave maestra, por tabla `bsc_chat_<nombre>`. Lista explícita: una columna nueva
	 * cifrada debe añadirse aquí (la prueba ADM20 la compara con las migraciones).
	 *
	 * @var array<string,list<string>>
	 */
	private const ENCRYPTED_COLUMNS = array(
		'identities'   => array( 'profile_cipher' ),
		'events'       => array( 'payload_cipher' ),
		'messages'     => array( 'body_cipher' ),
		'links'        => array( 'secret_cipher' ),
		'consents'     => array( 'evidence_cipher' ),
		'prefs'        => array( 'profile_cipher' ),
		'restock'      => array( 'payload' ),
		'web_outbox'   => array( 'body_cipher' ),
		'skin_profile' => array( 'profile_cipher' ),
		'address_requests' => array( 'cipher' ),
		'special_orders'   => array( 'cipher' ),
		'web_contacts'     => array( 'contact_cipher' ),
		'web_handoff'      => array( 'summary_cipher', 'replay_cipher' ),
	);

	/** Opción con el testigo (HMAC) de la clave de cifrado de esta instalación. Nunca guarda la clave. */
	private const KEY_WITNESS = 'bsc_chat_key_witness';
	/** Canal de los controles de operación y configuración del lanzamiento. */
	private const CHANNEL = 'whatsapp';
	/** Grupo de Action Scheduler y ganchos propios. */
	private const GROUP = 'bsc-chat';
	/** Tipos de trabajo que este módulo despacha. Los demás (p. ej. seguimiento) los atenderá su propio consumidor. */
	private const JOB_KINDS = array( 'meta_ingest_whatsapp', 'meta_ingest_instagram', 'web_ingest', 'assistant.turn', 'assistant.media', 'message.send' );
	/** Cuenta interna del canal web: no es de un proveedor, así que no sale de la configuración ni del entorno. */
	private const WEB_ACCOUNT = 'bsc-web';
	/** Canales del equipo: los que el Centro de control resume y la pausa detiene. */
	private const CHANNELS = array( 'whatsapp', 'instagram' );
	/** Zona donde opera la tienda: define el día del resumen diario y del gasto de IA. */
	private const STORE_ZONE = 'America/Bogota';
	/** Hora local desde la que sale el resumen diario. */
	private const DIGEST_HOUR = 7;
	/** Vigencia de un aviso reclamado: un chat que vuelve a esperar después puede avisar otra vez. */
	private const NOTICE_TTL = 14400;
	/** Vigencia de los reclamos del resumen diario: sobrevive al día que protegen. */
	private const DIGEST_TTL = 259200;
	/** Umbrales de autonomía. La política y la pantalla los leen de aquí: no pueden diferir. */
	private const AUTONOMY = array(
		'min_sample'     => 20,
		'min_rate'       => 80,
		'discard_streak' => 5,
		'window_days'    => 30,
		'sample_every'   => 5,
	);
	/** Días que se conserva un grupo de preguntas sin respuesta que ya no hace falta. */
	private const GAP_DAYS = 90;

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
	 * Whether the storefront widget hooks are already registered.
	 *
	 * @var bool
	 */
	private static bool $widget_hooked = false;
	/** Si ya se engancharon pertenencia, bajas de acceso e instalación de la app (OPS10, CNX06, UX14). */
	private static bool $access_hooked = false;
	/** Si el filtro de pasarelas de la contraentrega ya se enganchó (PAGO02). */
	private static bool $cod_gate_hooked = false;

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
	 * Evento entrante del turno en curso. La cortesía de un traspaso se liga a él para entregarse con el hilo en espera.
	 *
	 * @var string|null
	 */
	private static ?string $turn_event = null;

	/**
	 * Hilo del turno del asistente en curso: de él depende la clienta verificada que lee la herramienta de pedidos (CON04).
	 *
	 * @var string|null
	 */
	private static ?string $turn_thread = null;

	/**
	 * Mensaje original del turno en curso, solo para extraer el número de pedido que la clienta nombra (VENTA07): el contexto del
	 * modelo lo trae enmascarado y la herramienta de pedidos no recibe argumentos. Nunca se registra ni se envía a un proveedor.
	 *
	 * @var string|null
	 */
	private static ?string $turn_text = null;

	/**
	 * Mensajes que cubre el turno en curso y el trabajo que responde: la respuesta los marca en su misma transacción (MSG02).
	 *
	 * @var array{thread:string,ids:list<string>,token:string}|null
	 */
	private static ?array $turn_cover = null;

	/**
	 * Turnos con espera que se despiertan al terminar la petición (MSG02).
	 *
	 * @var list<array{job:string,due:int}>
	 */
	private static array $turn_later = array();

	/**
	 * Evento que se está procesando en un trabajo de ingreso (IA31): enlaza un adjunto con su trabajo de revisión.
	 *
	 * @var string|null
	 */
	private static ?string $ingest_event = null;

	/**
	 * Hay trabajos nuevos por planificar al terminar la petición.
	 *
	 * @var bool
	 */
	private static bool $dirty = false;

	/**
	 * Esperas nuevas por avisar al terminar la petición, fuera de toda transacción.
	 *
	 * @var list<array{thread:string,team:int}>
	 */
	private static array $notices = array();

	/**
	 * Bajas comerciales del chat por anunciar al registro compartido (SEG01) al terminar la petición, fuera de toda transacción.
	 * Solo el hilo y el canal: la identidad se resuelve al anunciar.
	 *
	 * @var array<string,string>
	 */
	private static array $withdrawals = array();

	/**
	 * Hilos con un límite de gasto o de ráfaga superado (IA32): se avisa a supervisión al terminar la petición.
	 *
	 * @var list<string>
	 */
	private static array $limit_alerts = array();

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
			// PAGO02: la compuerta de la contraentrega no depende de la posventa ni del módulo: se engancha siempre y decide al ejecutarse.
			self::connect_cod_gate();
			if ( 'off' === self::$mode ) {
				// Una sola vez tras apagar: retira de Action Scheduler lo que dejó el módulo. Sin opción, sin gancho.
				if ( ! self::$retire_hooked && function_exists( 'add_action' ) && function_exists( 'get_option' ) && '1' !== get_option( 'bsc_chat_retired' ) ) {
					self::$retire_hooked = true;
					add_action( 'action_scheduler_init', array( self::class, 'retire' ), 20, 0 );
				}
				return;
			}
			// El widget de la tienda solo se engancha con el canal web encendido por configuración. Con la bandera apagada no
			// existe ni un gancho. Aun enganchado, solo emite algo si `web_on()` lo confirma en cada petición.
			if ( ! self::$widget_hooked && function_exists( 'add_action' ) && self::web_flag() ) {
				( new Widget( static fn(): bool => self::web_on(), static fn(): bool => self::web_photo_on() ) )->register();
				self::$widget_hooked = true;
			}
			if ( self::$hooked || ! function_exists( 'add_action' ) ) {
				return;
			}
			// Pantallas y recursos del administrador. Cada una vuelve a comprobar el modo al ejecutarse.
			Menu::register();
			if ( 'supervised' === self::$mode && class_exists( \BSC\Chat\Admin\ConsultationPdf::class ) ) {
				\BSC\Chat\Admin\ConsultationPdf::register( static function ( string $id ): bool {
					$user = get_current_user_id();
					if ( ! $user || ! current_user_can( 'bsc_chat_reply' ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $id ) ) {
						return false;
					}
					$thread = self::chat()->get( $id, self::TEAM );
					return null !== $thread && $user === $thread->owner_id && ConversationState::Human === $thread->state
						&& 'bsc_consult' === $thread->service_reason() && 'whatsapp' === self::thread_channel( $id )
						&& self::policy()->allows( $user, 'bsc_chat_reply', self::ACCOUNT, self::TEAM, 'whatsapp', $user )
						&& self::media_capability( $thread, 'whatsapp' )['outbound'];
				} );
			}
			self::connect_checkout();
			self::connect_postsale();
			// SEG01/QA12: oyente del registro compartido de recuperación, solo con la posventa y el interruptor del tema encendidos.
			self::connect_recovery();
			self::connect_workshops();
			self::connect_workshop_checkout();
			self::connect_workshop_attendance();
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
	 * @param string $name `transport` (ChannelAdapter), `catalog` (array de textos compilados), `push` (callable endpoint, carga y vigencia a estado HTTP),
	 *                     `mail` (callable destino, asunto y cuerpo a bool) o `clock` (Clock). Con `null` se retira el sustituto.
	 * @param mixed  $value Sustituto.
	 * @throws LogicException Si el módulo no está en simulación o el nombre no es válido.
	 * @throws InvalidArgumentException Si el valor no tiene la forma esperada.
	 */
	public static function override( string $name, mixed $value ): void {
		if ( 'simulation' !== self::$mode ) {
			throw new LogicException( 'override_not_allowed' );
		}
		// IA31: dobles de la descarga de audio e imagen, la transcripción, la visión y el catálogo de la foto. Solo existen en simulación.
		if ( in_array( $name, array( 'media_audio', 'media_images', 'media_transcriber', 'media_analyzer', 'media_ground' ), true ) ) {
			$types = array(
				'media_audio'       => AudioSource::class,
				'media_images'      => ImageSource::class,
				'media_transcriber' => Transcriber::class,
				'media_analyzer'    => MediaAnalyzer::class,
			);
			if ( null !== $value && ! ( 'media_ground' === $name ? is_callable( $value ) : $value instanceof $types[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_override' );
			}
			if ( null === $value ) {
				unset( self::$overrides[ $name ] );
			} else {
				self::$overrides[ $name ] = $value;
			}
			unset( self::$services['media_review'], self::$services['media_plain'], self::$services['media_voice'] );
			return;
		}
		if ( null === $value && in_array( $name, array( 'transport', 'catalog', 'push', 'mail', 'clock', 'meta', 'meta_instagram', 'http' ), true ) ) {
			unset( self::$overrides[ $name ] );
			unset( self::$services['deliver'], self::$services['process_turn'] );
			return;
		}
		// CAN01: `meta` (cuenta, secretos y plantillas ficticios de WhatsApp) y `http` (cliente HTTP falso del transporte) permiten
		// ensayar el camino real del webhook y de la salida sin credenciales ni red. Solo existen en simulación.
		if ( ! ( ( 'transport' === $name && $value instanceof ChannelAdapter ) || ( 'catalog' === $name && is_array( $value ) ) || ( in_array( $name, array( 'meta', 'meta_instagram' ), true ) && is_array( $value ) )
			|| ( in_array( $name, array( 'push', 'mail', 'http' ), true ) && is_callable( $value ) ) || ( 'clock' === $name && $value instanceof Clock ) ) ) {
			throw new InvalidArgumentException( 'invalid_override' );
		}
		self::$overrides[ $name ] = $value;
		// Solo se reconstruyen las piezas que capturan el sustituto. El resto sigue compartiendo la misma transacción.
		unset( self::$services['deliver'], self::$services['process_turn'] );
		// CAN04: la continuidad a WhatsApp y el canje de códigos capturan el catálogo de textos.
		unset( self::$services['continue_on_whatsapp'], self::$services['link_threads'] );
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
		try {
			// SEC05: cifra las suscripciones push que quedaron en claro. Sin clave de cifrado no hace nada.
			self::notify_store()->protect_legacy();
		} catch ( Throwable ) {
			// El mantenimiento periódico lo reintenta.
		}
		// Las seis tablas de analítica (003) tienen su propio instalador, idempotente y verificable (OPS05).
		( new MySqlAnalyticsStore( self::db() ) )->migrate();
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'bsc_chat_schema_ok' );
			delete_transient( 'bsc_chat_schema_notice' );
		}
		if ( array() !== $grants ) {
			( require dirname( __DIR__ ) . '/migrations/002_capabilities.php' )( $grants );
		}
		// OPS10: transición única al equipo explícito, después de conceder permisos.
		TeamMembership::seed( self::TEAM );
		self::$services = array();
	}

	/**
	 * Estado del esquema sin modificarlo (OPS12): lo usan el aviso del administrador, WP-CLI y la salud.
	 *
	 * @param bool $fresh Ignora el resultado recordado y vuelve a comprobar.
	 * @return array{ready:bool,pending:list<string>,missing:list<string>,error:?string,version:int} `error` es un código fijo, nunca un mensaje de la base.
	 */
	public static function schema_status( bool $fresh = false ): array {
		$status = array(
			'ready'   => false,
			'pending' => array(),
			'missing' => array(),
			'error'   => null,
			'version' => Schema::VERSION,
		);
		try {
			$tag    = self::once( 'schema_tag', Schema::cache_tag( ... ) );
			$cached = ! $fresh && function_exists( 'get_transient' ) ? get_transient( 'bsc_chat_schema_notice' ) : false;
			if ( is_array( $cached ) && ( $cached['tag'] ?? null ) === $tag && isset( $cached['ready'], $cached['pending'], $cached['missing'] ) ) {
				$status['ready']   = true === $cached['ready'];
				$status['pending'] = array_values( array_filter( (array) $cached['pending'], 'is_string' ) );
				$status['missing'] = array_values( array_filter( (array) $cached['missing'], 'is_string' ) );
				return $status;
			}
			$schema            = new Schema( self::db() );
			$status['ready']   = $schema->ready();
			$status['pending'] = $status['ready'] ? $schema->pending() : array();
			$status['missing'] = $status['ready'] ? array() : $schema->missing_tables();
			if ( function_exists( 'set_transient' ) ) {
				set_transient(
					'bsc_chat_schema_notice',
					array(
						'tag'     => $tag,
						'ready'   => $status['ready'],
						'pending' => $status['pending'],
						'missing' => $status['missing'],
					),
					$status['ready'] ? 300 : 15
				);
			}
		} catch ( Throwable $error ) {
			$status['error'] = 'schema_check_failed';
		}
		return $status;
	}

	/**
	 * Diagnóstico de instalación y operación, sin valores de claves, tokens ni datos de clientas (OPS12).
	 *
	 * Nunca lanza: cada bloque contiene su propio fallo. Con el chat apagado o roto la tienda sigue sirviendo.
	 *
	 * @return array{mode:string,config:array,ai_budget:string,schema:array,key:array,queue:array{scheduler:bool,watchdog:string,readable:bool,due_jobs:int,oldest_due_s:int,expired_leases:int,uncertain_jobs:int,failed_jobs:int,overdue_jobs:int,oldest_overdue_s:int,late:bool,wp_cron_disabled:bool},capabilities:array}
	 */
	public static function health( bool $fresh = false ): array {
		$queue = array(
			'scheduler'        => function_exists( 'as_enqueue_async_action' ),
			'watchdog'         => 'unknown',
			'readable'         => false,
			'due_jobs'         => 0,
			'oldest_due_s'     => 0,
			'expired_leases'   => 0,
			'uncertain_jobs'   => 0,
			'failed_jobs'      => 0,
			'overdue_jobs'     => 0,
			'oldest_overdue_s' => 0,
			'late'             => false,
			'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ),
		);
		try {
			$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( 'bsc_chat_watchdog', null, self::GROUP ) : null;
			if ( true === $next ) {
				$queue['watchdog'] = 'running';
			} elseif ( is_int( $next ) || ( is_string( $next ) && ctype_digit( $next ) ) ) {
				$queue['watchdog'] = (int) $next < time() - 300 ? 'overdue' : 'scheduled';
			} elseif ( false === $next ) {
				$queue['watchdog'] = 'missing';
			}
			$db       = self::db();
			$previous = $db->suppress_errors( true );
			try {
				// Incluye la entrada previa al hilo y distingue entregas ambiguas de trabajo recuperable.
				$row = $db->get_row(
					"SELECT COUNT(CASE WHEN state='pending' THEN 1 END) AS due_jobs,
						COUNT(CASE WHEN state='pending' AND due_at<=UTC_TIMESTAMP(6) - INTERVAL 300 SECOND THEN 1 END) AS n,
						TIMESTAMPDIFF(SECOND,MIN(CASE WHEN state='pending' THEN due_at END),UTC_TIMESTAMP(6)) AS age,
						COUNT(CASE WHEN state IN ('leased','in_flight') AND lease_until<=UTC_TIMESTAMP(6) THEN 1 END) AS expired_leases,
						COUNT(CASE WHEN state='uncertain' THEN 1 END) AS uncertain_jobs,
						COUNT(CASE WHEN state='failed' THEN 1 END) AS failed_jobs
					FROM `{$db->prefix}bsc_chat_jobs`
					WHERE ((state='pending' AND due_at<=UTC_TIMESTAMP(6))
						OR (state IN ('leased','in_flight') AND lease_until<=UTC_TIMESTAMP(6))
						OR state IN ('uncertain','failed')) AND kind IN ('"
					. implode( "','", self::JOB_KINDS ) . "')",
					ARRAY_A
				);
			} finally {
				$db->suppress_errors( $previous );
			}
			if ( is_array( $row ) && '' === (string) $db->last_error ) {
				$queue['readable']         = true;
				$queue['due_jobs']         = (int) ( $row['due_jobs'] ?? 0 );
				$queue['oldest_due_s']     = max( 0, (int) ( $row['age'] ?? 0 ) );
				$queue['expired_leases']   = (int) ( $row['expired_leases'] ?? 0 );
				$queue['uncertain_jobs']   = (int) ( $row['uncertain_jobs'] ?? 0 );
				$queue['failed_jobs']      = (int) ( $row['failed_jobs'] ?? 0 );
				$queue['overdue_jobs']     = (int) ( $row['n'] ?? 0 );
				$queue['oldest_overdue_s'] = $queue['overdue_jobs'] ? $queue['oldest_due_s'] : 0;
			}
		} catch ( Throwable $error ) {
			$queue['watchdog'] = 'unknown';
		}
		$queue['late'] = $queue['overdue_jobs'] > 0 || $queue['expired_leases'] > 0 || 'overdue' === $queue['watchdog'];
		$last_run = function_exists( 'get_option' ) ? (int) get_option( 'bsc_chat_watchdog_last_run', 0 ) : 0;
		$queue['watchdog_age_seconds'] = $last_run > 0 ? max( 0, time() - $last_run ) : null;
		$queue['late'] = $queue['late'] || ( null !== $queue['watchdog_age_seconds'] && $queue['watchdog_age_seconds'] > 300 );
		return array(
			'mode'   => self::$mode,
			'ai_budget' => ! self::paid_ai_enabled() ? 'inactive' : ( null === self::ai_budget() ? 'blocked' : 'configured' ),
			'config' => array(
				'problems' => Configuration::problems(),
				'flags'    => Configuration::report(),
			),
			'schema' => self::schema_status( $fresh ),
			'key'    => self::key_health(),
			'queue'  => $queue,
			// SEC05: capacidades del chat que ningún rol tiene asignadas (el mapa recomendado está en docs/chat-bsc/operacion/capacidades.md).
			'capabilities' => self::capability_health(),
		);
	}

	/**
	 * Qué capacidades del chat no tiene ningún rol de WordPress. Las capacidades se conceden fuera del código (`install` con
	 * concesiones explícitas o el administrador de roles): sin esta comprobación una ruta puede quedar sin nadie que la use.
	 * Solo lectura; no concede nada. `unknown` si WordPress no expone los roles.
	 *
	 * @return array{state:string,unassigned:list<string>}
	 */
	public static function capability_health(): array {
		try {
			$roles = function_exists( 'wp_roles' ) ? wp_roles() : null;
			if ( ! is_object( $roles ) || ! isset( $roles->role_objects ) || ! is_array( $roles->role_objects ) ) {
				return array(
					'state'      => 'unknown',
					'unassigned' => array(),
				);
			}
			$missing = array();
			foreach ( \BSC\Chat\Admin\Capabilities::ALL as $capability ) {
				$held = false;
				foreach ( $roles->role_objects as $role ) {
					if ( is_object( $role ) && method_exists( $role, 'has_cap' ) && $role->has_cap( $capability ) ) {
						$held = true;
						break;
					}
				}
				if ( ! $held ) {
					$missing[] = $capability;
				}
			}
			return array(
				'state'      => array() === $missing ? 'ok' : 'missing',
				'unassigned' => $missing,
			);
		} catch ( Throwable ) {
			return array(
				'state'      => 'unknown',
				'unassigned' => array(),
			);
		}
	}

	/**
	 * Estado de la clave de cifrado: `ok`, `missing`, `invalid`, `mismatch` o `lost` (falta con datos o testigo previos). Nunca se genera una.
	 *
	 * @return array{state:string,roundtrip:bool}
	 */
	private static function key_health(): array {
		try {
			$status = Secrets::status( 'encryption' );
			if ( ! $status['configured'] ) {
				// Sin esquema aún no hay datos que proteger: `key_install()` leería un error de tabla ausente como «hay datos».
				$install = get_option( self::KEY_WITNESS, '' );
				$lost    = ( is_string( $install ) && '' !== $install ) || ( self::schema_status()['ready'] && self::key_install()['data'] );
				return array(
					'state'     => $lost ? 'lost' : 'missing',
					'roundtrip' => false,
				);
			}
			if ( ! $status['usable'] ) {
				return array(
					'state'     => 'invalid',
					'roundtrip' => false,
				);
			}
			if ( false === self::key_install()['match'] ) {
				return array(
					'state'     => 'mismatch',
					'roundtrip' => false,
				);
			}
			$crypto = self::encryption();
			$probe  = 'bsc-chat/ops12-selftest';
			$round  = null !== $crypto && $probe === $crypto->decrypt( $crypto->encrypt( $probe, 'ops12' ), 'ops12' );
			return array(
				'state'     => $round ? 'ok' : 'invalid',
				'roundtrip' => $round,
			);
		} catch ( Throwable $error ) {
			return array(
				'state'     => 'invalid',
				'roundtrip' => false,
			);
		}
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
			$policy = self::policy();
			$guard  = new RequestGuard( $policy, self::db(), self::work(), self::crypto() );
			$routes = new Routes( $guard, null, array( self::class, 'resolve' ) );
			$actor  = static fn( int $user ): Actor => self::actor( $user );
			$scope  = static fn( int $user, array $params ): array => self::thread_scope( $params );
			$chat   = self::chat();
			$work   = self::work();
			$queries = new InboxQueries(
				// PERF03: la lista pide al lector una página ya filtrada y ordenada en SQL (sin descifrar el resto).
				static fn( int $team, int $user, ?string $id = null, ?array $page = null ): array => self::reader( $user )->threads( $team, $user, $id, null, $page ),
				static fn( int $team, string $id, ?int $before, int $limit, bool $notes ): array => self::reader( self::current_user() )->messages( $team, $id, $before, $limit, $notes ),
				static fn( int $team, int $after, int $limit, bool $can_notes ): array => self::reader( self::current_user() )->changes( $team, $after, $limit, $can_notes ),
				static fn( int $team ): array => self::agents(),
				self::cursor_key(),
				// SEC03: responsable y ventana reales por hilo, calculados aquí con la misma política que la entrega.
				static fn( array $channels ): array => self::thread_windows( $channels ),
				static fn( array $ids ): array => self::owner_names( $ids ),
				static fn( array $asks ): array => self::thread_capabilities( $asks ),
				static fn( string $id, int $team ): ?array => self::leave_contact()->contact_for_thread( $id, $team )
			);
			$read     = new MarkRead(
				$queries,
				static fn( int $team, string $id ) => $chat->get( $id, $team ),
				static function ( int $team, string $id, int $user, int $sequence ) use ( $chat ): void {
					$chat->mark_read( $id, $team, $user, $sequence );
				}
			);
			$transfer = new Transfer(
				$chat,
				$work,
				$policy->allows( ... ),
				$policy->can_take( ... ),
				$policy->can_assign( ... ),
				self::clock(),
				static function ( Conversation $thread ): void {
					self::queue_notice( $thread );
				}
			);
			$reply    = new SendReply(
				$chat,
				$work,
				$policy->allows( ... ),
				static function ( Conversation $thread ): void {
					// SEC03: el servidor rechaza el texto libre fuera de ventana (o con la ventana sin verificar) dentro de la
					// misma transacción que lo guardó: al lanzar, el mensaje no queda ni se encola. Las notas no pasan por aquí.
					self::assert_window_open( $thread );
					self::replies()->enqueue( $thread );
					self::$dirty = true;
				},
				\BSC\Chat\Admin\ConsultationPdf::allows( ... )
			);
			( new InboxController( $routes, $queries, $read, $transfer, $reply, $actor, $scope, static fn( Actor $who, array $filters ): ?string => self::inbox_revision( $who, $filters ), new SyncConversation( $queries, self::cursor_key(), static fn( int $team, string $thread, ?int $after ): array => ( new MessageDeliveryStore( self::db(), self::work(), self::chat(), self::crypto(), self::audit(), static fn(): array => array() ) )->delivery_changes( $team, $thread, $after ) ) ) )->bind();
			( new NotesController( $routes, new AddNote( $chat, $work, $policy->allows( ... ) ), $queries, $actor, $scope ) )->bind();
			$config = self::config();
			( new AssistantController(
				new ConfigQueries( $config ),
				new SaveDraft( $config ),
				new Simulate( $config ),
				new PublishConfig( $config, self::publication_gate( $config ) ),
				self::ACCOUNT,
				self::TEAM,
				self::CHANNEL
			) )->bind( $routes );
			$health = new HealthQueries( self::ops() );
			( new ChannelsController( $health, self::ACCOUNT, self::TEAM, array( self::CHANNEL, 'instagram' ), $policy ) )->bind( $routes );
			( new OpsController( $health, new PauseChannel( self::ops(), self::reconcile() ), self::ACCOUNT, self::TEAM, self::CHANNEL, 'suggest', array_merge( self::CHANNELS, array( 'web' ) ) ) )->bind( $routes );
			self::extend( $routes );
			try {
				self::bind_sales( $routes, $scope, $actor );
				$orders = new SalesQueries( self::carts(), static fn( string $term ): array => array(), self::order_summary( ... ) );
				( new SearchController( $queries, $orders, $actor, $scope ) )->bind( $routes );
			} catch ( Throwable $error ) {
				// La venta no puede tumbar el resto de rutas: sin ella el panel queda sin cotización, no sin bandeja.
				self::contain( 'sales_unavailable' );
			}
			$routes->register();
			self::connect_meta();
			self::connect_web_photo();
		} catch ( Throwable $error ) {
			self::contain( 'rest_unavailable' );
			self::rest_bootstrap();
		}
	}

	/**
	 * CAN01: cuenta de WhatsApp, secretos y versión de Graph, o null si algo falta.
	 *
	 * Supervisado: la bandera `BSC_CHAT_META_ENABLED` encendida, las tres claves del servidor y `BSC_CHAT_WHATSAPP_ACCOUNT`,
	 * `BSC_CHAT_WHATSAPP_WABA` y `BSC_CHAT_META_GRAPH_VERSION` definidos. Falta una: no hay webhook ni salida real. Simulación:
	 * solo lo que un ensayo declare con `override( 'meta' )`. Nunca devuelve nada fuera de esos dos casos.
	 *
	 * @return array{account:string,destination:string,waba_id:string,app_secret:string,verify_token:string,token:string,version:string,templates:array<string,string>}|null
	 */
	private static function meta_config(): ?array {
		$account = self::accounts()['whatsapp'] ?? null;
		if ( null === $account ) {
			return null;
		}
		if ( 'simulation' === self::$mode ) {
			$set = self::$overrides['meta'] ?? null;
			if ( ! is_array( $set ) ) {
				return null;
			}
			$values = array(
				'destination' => (string) ( $set['destination'] ?? $account ),
				'waba_id'     => (string) ( $set['waba_id'] ?? '' ),
				'app_secret'  => (string) ( $set['app_secret'] ?? '' ),
				'verify'      => (string) ( $set['verify_token'] ?? '' ),
				'token'       => (string) ( $set['token'] ?? '' ),
				'version'     => (string) ( $set['version'] ?? '' ),
			);
			$templates = is_array( $set['templates'] ?? null ) ? $set['templates'] : array();
		} else {
			if ( 'supervised' !== self::$mode || true !== self::configuration()['meta'] ) {
				return null;
			}
			$values    = array(
				'destination' => $account,
				'waba_id'     => (string) Configuration::value( 'BSC_CHAT_WHATSAPP_WABA' ),
				'app_secret'  => (string) Secrets::get( 'meta_app' ),
				'verify'      => (string) Secrets::get( 'meta_verify' ),
				'token'       => (string) Secrets::get( 'meta_token' ),
				'version'     => (string) Configuration::value( 'BSC_CHAT_META_GRAPH_VERSION' ),
			);
			$templates = array();
		}
		foreach ( $values as $value ) {
			if ( '' === $value ) {
				return null;
			}
		}
		$config = array(
			'account'      => $account,
			'destination'  => $values['destination'],
			'waba_id'      => $values['waba_id'],
			'app_secret'   => $values['app_secret'],
			'verify_token' => $values['verify'],
			'token'        => $values['token'],
			'version'      => $values['version'],
			'templates'    => array_filter( $templates, static fn( $language, $name ): bool => is_string( $name ) && is_string( $language ), ARRAY_FILTER_USE_BOTH ),
		);
		if ( 'supervised' === self::$mode ) {
			try {
				$config['templates'] = self::seat_approval( $config )?->approved( self::now() ) ?? array();
			} catch ( Throwable ) {
				$config['templates'] = array();
			}
		}
		return $config;
	}

	private static function seat_approval( array $config ): ?SeatApproval {
		$id = Configuration::value( 'BSC_CHAT_SEAT_TEMPLATE_ID' );
		if ( null === $id || 'supervised' !== self::$mode ) {
			return null;
		}
		$scope = self::evidence_scope( 'whatsapp', $config );
		return null === $scope ? null : SeatApproval::wordpress( $config['waba_id'], $id, $scope['fingerprint'] );
	}

	/** Consulta explícita por CLI, sin destinatarios y sin transporte de mensajes. */
	public static function sync_templates(): bool {
		if ( 'supervised' !== self::$mode || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			throw new RuntimeException( 'sync_not_available' );
		}
		$config = self::meta_config();
		$approval = null === $config ? null : self::seat_approval( $config );
		if ( null === $approval ) {
			throw new RuntimeException( 'invalid_seat_config' );
		}
		$reader = new GraphTemplateReader( ( new GraphTemplateHttp() )(...) );
		return $approval->refresh( $reader, $config['version'], $config['token'], self::now() );
	}

	/**
	 * CAN01: transporte de WhatsApp con el cliente HTTP del modo, o null si no hay cuenta, claves o cliente.
	 *
	 * El cliente real (`GraphHttp`) solo existe en modo supervisado con la configuración completa. En simulación el cliente es el
	 * que el ensayo inyecta con `override( 'http' )`: sin él no hay transporte y la salida se corta.
	 */
	private static function meta_transport(): ?MetaTransport {
		$config = self::meta_config();
		if ( null === $config ) {
			return null;
		}
		$http = 'simulation' === self::$mode ? ( self::$overrides['http'] ?? null ) : new GraphHttp();
		if ( ! is_callable( $http ) ) {
			return null;
		}
		return new MetaTransport(
			'whatsapp',
			$config['version'],
			array(
				$config['account'] => array(
					'destination' => $config['destination'],
					'token'       => $config['token'],
				),
			),
			self::clock(),
			Closure::fromCallable( $http ),
			accepted: self::observe_acceptance( 'whatsapp', $config )
		);
	}

	/** La aceptación de Graph pertenece a la conexión que hizo la petición, aunque cambien las claves durante el envío. */
	private static function observe_acceptance( string $channel, array $config ): ?Closure {
		$scope = self::evidence_scope( $channel, $config );
		if ( null === $scope ) {
			return null;
		}
		return static function ( string $source, string $account, string $destination, #[\SensitiveParameter] string $token, string $version, DeliveryResult $result ) use ( $channel, $config, $scope ): void {
			if ( 'supervised' === self::$mode && $channel === $source && $account === $scope['account']
				&& $config['destination'] === $destination && $config['version'] === $version && hash_equals( $config['token'], $token ) ) {
				ChannelEvidence::wordpress()->accepted( $channel, $account, $scope['fingerprint'], $result );
			}
		};
	}

	/**
	 * CAN02: cuenta de Instagram, secretos y versión de Graph, o null si algo falta.
	 *
	 * La identidad de Instagram es propia: cuenta profesional (ID numérico) y su IGSID por persona, sin relación con WhatsApp.
	 * Supervisado: la misma bandera y las mismas tres claves del servidor, más `BSC_CHAT_INSTAGRAM_ACCOUNT` y la versión de Graph.
	 * Simulación: solo lo que un ensayo declare con `override( 'meta_instagram' )`. Nunca devuelve nada fuera de esos dos casos.
	 *
	 * @return array{account:string,destination:string,app_secret:string,verify_token:string,token:string,version:string,human_agent_seconds:int}|null
	 */
	private static function instagram_config(): ?array {
		$account = self::accounts()['instagram'] ?? null;
		if ( null === $account ) {
			return null;
		}
		$destination = $account;
		if ( 'simulation' === self::$mode ) {
			$set = self::$overrides['meta_instagram'] ?? null;
			if ( ! is_array( $set ) ) {
				return null;
			}
			// La cuenta de simulación es un alias; el ID numérico de Graph lo aporta el ensayo.
			$destination = (string) ( $set['destination'] ?? $account );
			$values      = array(
				'app_secret' => (string) ( $set['app_secret'] ?? '' ),
				'verify'     => (string) ( $set['verify_token'] ?? '' ),
				'token'      => (string) ( $set['token'] ?? '' ),
				'version'    => (string) ( $set['version'] ?? '' ),
			);
			$human  = is_int( $set['human_agent_seconds'] ?? null ) ? $set['human_agent_seconds'] : 0;
		} else {
			// En producción la cuenta es el ID numérico de la cuenta profesional: el mismo que llega en cada `entry.id`.
			$unused = array();
			if ( 'supervised' !== self::$mode || ! self::flag( 'BSC_CHAT_META_ENABLED', $unused ) || 1 !== preg_match( '/^[0-9]{1,30}$/D', $account ) ) {
				return null;
			}
			// Credenciales propias de Instagram, las tres juntas o ninguna: nunca se completan con las de WhatsApp.
			$own = MetaInstagramCredentials::decide( Secrets::get( 'meta_ig_token' ), Secrets::get( 'meta_ig_app' ), Secrets::get( 'meta_ig_verify' ) );
			if ( MetaInstagramCredentials::COMPLETE !== $own['state'] ) {
				return null;
			}
			$values = array(
				'app_secret' => (string) $own['app_secret'],
				'verify'     => (string) $own['verify_token'],
				'token'      => (string) $own['token'],
				'version'    => (string) Configuration::value( 'BSC_CHAT_META_GRAPH_VERSION' ),
			);
			// La etiqueta de agente humano está apagada salvo que el titular indique de 1 a 7 días.
			$days  = Configuration::value( 'BSC_CHAT_INSTAGRAM_HUMAN_AGENT_DAYS' );
			$human = is_string( $days ) && 1 === preg_match( '/^[1-7]$/D', $days ) ? (int) $days * 86400 : 0;
		}
		foreach ( $values as $value ) {
			if ( '' === $value ) {
				return null;
			}
		}
		return array(
			'account'             => $account,
			'destination'         => $destination,
			'app_secret'          => $values['app_secret'],
			'verify_token'        => $values['verify'],
			'token'               => $values['token'],
			'version'             => $values['version'],
			'human_agent_seconds' => $human,
		);
	}

	/** CAN02: adaptador de Instagram con el cliente HTTP del modo, o null si no hay cuenta, claves o cliente. */
	private static function instagram_adapter(): ?MetaInstagram {
		$config = self::instagram_config();
		if ( null === $config ) {
			return null;
		}
		$http = 'simulation' === self::$mode ? ( self::$overrides['http'] ?? null ) : new GraphHttp();
		if ( ! is_callable( $http ) ) {
			return null;
		}
		try {
			return new MetaInstagram(
				new MetaTransport(
					'instagram',
					$config['version'],
					array(
						$config['account'] => array(
							'destination' => $config['destination'],
							'token'       => $config['token'],
						),
					),
					self::clock(),
					Closure::fromCallable( $http ),
					accepted: self::observe_acceptance( 'instagram', $config )
				),
				$config['human_agent_seconds'],
				// VT12: sin permiso de lectura el adaptador no conserva la URL de ninguna foto.
				null !== self::instagram_image_parts()
			);
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/** VT12: la subida de fotos es multipart y no cabe en un descriptor JSON. Apagada, la ruta no existe. Un fallo no afecta al resto. */
	private static function connect_web_photo(): void {
		try {
			if ( ! self::web_photo_on() ) {
				return;
			}
			$controller = self::web_controller();
			register_rest_route(
				'bsc-chat/v1',
				'/web/photo',
				array(
					'methods'             => 'POST',
					'permission_callback' => static function ( \WP_REST_Request $request ) use ( $controller ): bool|\WP_Error {
						try {
							return $controller->allow( $request );
						} catch ( Throwable $error ) {
							return Errors::response( $error );
						}
					},
					'callback'            => static function ( \WP_REST_Request $request ) use ( $controller ): \WP_REST_Response|\WP_Error {
						try {
							return new \WP_REST_Response( $controller->photo( $request->get_body_params(), $request->get_file_params() ), 202, array( 'Cache-Control' => 'no-store' ) );
						} catch ( Throwable $error ) {
							return Errors::response( $error );
						}
					},
				)
			);
		} catch ( Throwable $error ) {
			self::contain( 'web_photo_unavailable' );
		}
	}

	/** Registra el webhook de WhatsApp e Instagram si la cuenta y las claves están completas. Un fallo no afecta al resto de las rutas. */
	private static function connect_meta(): void {
		try {
			$config    = self::meta_config();
			$transport = self::meta_transport();
			$ig_config = self::instagram_config();
			$ig        = self::instagram_adapter();
			$scopes = 'supervised' === self::$mode ? array(
				'whatsapp'  => null === $config ? null : self::evidence_scope( 'whatsapp', $config ),
				'instagram' => null === $ig_config ? null : self::evidence_scope( 'instagram', $ig_config ),
			) : array();
			MetaEndpoints::connect(
				null === $config || null === $transport ? null : array(
					'config'  => $config,
					'adapter' => new MetaWhatsApp( $transport ),
				),
				null === $ig_config || null === $ig ? null : array(
					'config'  => $ig_config,
					'adapter' => $ig,
				),
				Closure::fromCallable( array( self::class, 'receive' ) ),
				'supervised' !== self::$mode ? null : static function ( string $kind, string $channel, string $account, array $events ) use ( $scopes ): void {
					$scope = $scopes[ $channel ] ?? null;
					if ( null === $scope || $scope['account'] !== $account ) {
						return;
					}
					$evidence = ChannelEvidence::wordpress();
					if ( 'challenge' === $kind ) {
						$evidence->verified( $channel, $account, $scope['fingerprint'] );
					} elseif ( 'inbound' === $kind ) {
						$evidence->received( $channel, $account, $scope['fingerprint'], $events );
					}
				}
			);
		} catch ( Throwable $error ) {
			self::contain( 'meta_unavailable' );
		}
	}

	/**
	 * CAN01: concilia los acuses de entrega (enviado, entregado, leído, fallido) con los mensajes que ya tienen ID de proveedor.
	 *
	 * Los acuses sin mensaje todavía se aparcan en una opción propia (200 como máximo, 24 h) y se aplican al guardarse el ID.
	 */
	private static function receipts(): Receipts {
		$receipts = self::once(
			'receipts',
			static function (): Receipts {
				$store = new MessageDeliveryStore( self::db(), self::work(), self::chat(), self::crypto(), self::audit(), static fn(): array => array() );
				return new Receipts(
					self::db(),
					self::work(),
					static fn( string $channel, string $account, string $id ): string => $store->provider_key( $channel, $account, $id ),
					static function ( int $team, int $version, string $thread, string $message ): void {
						self::audit()->append( new Change( $team, 'delivery', $version, self::clock()->now(), $thread, $message ) );
					},
					static fn(): int => self::clock()->now()->getTimestamp(),
					// CAN02: un eco de Instagram confirma el único envío incierto con ese texto para ese destinatario.
					static function ( string $channel, string $account, string $subject, string $text ): ?string {
						$db      = self::db();
						$crypto  = self::crypto();
						$account = bin2hex( $crypto->fingerprint( $account, 'account:' . $channel ) );
						$subject = bin2hex( $crypto->fingerprint( $subject, 'subject:' . $channel . ':' . $account ) );
						$p       = $db->prefix . 'bsc_chat_';
						$rows    = $db->get_results(
							$db->prepare(
								"SELECT m.id,m.thread_id,m.body_cipher FROM `{$p}messages` m JOIN `{$p}threads` t ON t.id=m.thread_id JOIN `{$p}identities` i ON i.id=t.identity_id WHERE i.channel=%s AND i.account_key=UNHEX(%s) AND i.subject_key=UNHEX(%s) AND m.provider_key IS NULL AND m.delivery='uncertain' AND m.author IN ('agent','bot') AND m.kind='text' ORDER BY m.sequence_no DESC LIMIT 10",
								$channel,
								$account,
								$subject
							),
							ARRAY_A
						);
						$found = null;
						foreach ( is_array( $rows ) ? $rows : array() as $row ) {
							if ( trim( $crypto->decrypt( (string) $row['body_cipher'], 'message:' . $row['thread_id'] . ':' . $row['id'] ) ) !== $text ) {
								continue;
							}
							if ( null !== $found ) {
								// Dos envíos inciertos con el mismo texto: no se adivina cuál confirma el eco.
								return null;
							}
							$found = (string) $row['id'];
						}
						return $found;
					}
				);
			}
		);
		return $receipts instanceof Receipts ? $receipts : throw new RuntimeException( 'receipts_unavailable' );
	}

	/**
	 * Sin clave de cifrado, o con una que no es la de esta instalación, deja solo las rutas de proveedores.
	 *
	 * Los comandos del panel guardan recibos cifrados con esa clave, así que sin ella no hay panel. Esta superficie
	 * mínima usa una clave efímera de la petición para sus propios recibos: son ilegibles después y no se reutilizan, y
	 * generar la clave es de una sola vez. Con la clave presente y correcta, o con cualquier otro fallo, no registra nada.
	 */
	private static function rest_bootstrap(): void {
		try {
			if ( null !== Secrets::get( 'encryption' ) && false !== ( self::key_install()['match'] ?? null ) ) {
				return;
			}
			self::schema_guard();
			$crypto = new Encryption( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) );
			$routes = new Routes( new RequestGuard( self::policy(), self::db(), self::work(), $crypto ), null, array( self::class, 'resolve' ) );
			self::providers_controller()->bind( $routes );
			$routes->register();
		} catch ( Throwable $error ) {
			self::contain( 'rest_unavailable' );
		}
	}

	/**
	 * Resuelve manejadores y guardias declarados por descriptor.
	 *
	 * Los descriptores de OPS07 se conectan con bind(). El de WEB01 (`routes/web.php`) declara `WebChatController` y solo
	 * se resuelve con el canal web encendido y conectado de verdad (`web_on()`): apagado, la clase se rechaza, consta en
	 * Routes::rejected() y no se registra ninguna ruta pública. Cada ticket que declare un manejador añade aquí su fábrica.
	 *
	 * @param string $class Clase bajo BSC\Chat\Http.
	 * @throws RuntimeException Si la clase no tiene fábrica o el canal web está apagado.
	 */
	public static function resolve( string $class ): object {
		if ( WebChatController::class === $class && self::web_on() ) {
			return self::web_controller();
		}
		if ( WebCartController::class === $class && self::web_on() ) {
			return self::web_cart_controller();
		}
		// OPS05: reportes agregados (BI10). Solo lectura; la exportación exige además su capacidad y deja constancia.
		if ( ReportsController::class === $class && 'off' !== self::$mode && null !== Secrets::get( 'encryption' ) ) {
			return self::reports_controller();
		}
		// OPS05: demanda perdida y objeciones (NEG09), sobre los reportes BI10 y BI12.
		if ( DemandController::class === $class && 'off' !== self::$mode && null !== Secrets::get( 'encryption' ) ) {
			return self::demand_controller();
		}
		// IA27: guiones por etapa de venta, sobre su propio almacén.
		if ( ScriptController::class === $class && 'off' !== self::$mode && null !== Secrets::get( 'encryption' ) ) {
			return new ScriptController( self::script_store(), self::clock(), self::ACCOUNT, self::TEAM, self::CHANNEL );
		}
		// IA33: vista protegida de una foto para la asesora responsable.
		if ( \BSC\Chat\Http\MediaViewController::class === $class && 'off' !== self::$mode && null !== Secrets::get( 'encryption' ) ) {
			return new \BSC\Chat\Http\MediaViewController(
				static fn( string $thread ): array => self::thread_scope( array( 'thread_id' => $thread ) ),
				static fn( string $thread, string $event ): array => self::media_view( $thread, $event )
			);
		}
		// SIM02: ejecuciones de ensayo aisladas. Solo con la bandera propia y el módulo activo; apagada, el archivo se rechaza y no hay rutas.
		if ( PracticeAdviceController::class === $class && 'simulation' === self::$mode && self::simulation_runs_flag()
			&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			$catalog = new BscCatalog();
			$practice = new PracticeStore(
				$catalog, $catalog->category_offers( ... ), $catalog->search_with_availability( ... ),
				SimulatedAssistant::product_query( ... ), $catalog->textures( ... ),
				static function ( int $id, ?int $variant ): string {
					$image = $variant ? get_the_post_thumbnail_url( $variant, 'woocommerce_thumbnail' ) : false;
					return (string) ( $image ?: get_the_post_thumbnail_url( $id, 'woocommerce_thumbnail' ) );
				}
			);
			return new PracticeAdviceController(
				self::simulation_controller(),
				static fn( int $actor ): bool => $actor === get_current_user_id() && self::practice_ai_available(),
				static function ( string $text, array $state, string $run, int $version ): array {
					$quota = new PracticeQuota( self::db() );
					$key = (string) Secrets::get( 'deepseek' );
					$post = static fn( string $url, array $args ): mixed => wp_remote_post( $url, $args );
					$classifier = new DeepSeekClassifier(
						$key, PracticeAdvice::PROMPT, $post,
						DeepSeekClassifier::MODEL, DeepSeekClassifier::URL, 10, 0, null, new PracticeLanguage()
					);
					$planner = new ModelReplyWriter( $key, PracticePlan::prompt(), $post, retries: 0, maxTokens: 96 );
					return ( new PracticeAdvice( $classifier, $quota->reserve( ... ), $planner ) )->answer( $text, $state, $run, $version );
				},
				static fn( int $actor ): bool => $actor === get_current_user_id() && self::practice_catalog_available(),
				$practice->turn( ... )
			);
		}
		if ( SimulationController::class === $class && 'off' !== self::$mode && self::simulation_runs_flag() ) {
			return self::simulation_controller();
		}
		throw new RuntimeException( 'handler_not_wired:' . substr( hash( 'sha256', $class ), 0, 8 ) );
	}

	/** Lectura de ofertas públicas para ensayar localmente sin activar un proveedor de IA. */
	public static function practice_catalog_available(): bool {
		return 'simulation' === self::$mode && self::simulation_runs_flag()
			&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type()
			&& function_exists( 'wc_get_product' ) && function_exists( 'get_woocommerce_currency' ) && 'COP' === get_woocommerce_currency()
			&& current_user_can( 'bsc_chat_simulate' ) && current_user_can( 'bsc_chat_sell' );
	}

	/** El ensayo de pago solo se ofrece en un WordPress local y a quien administra sus claves. */
	public static function practice_ai_available(): bool {
		return 'simulation' === self::$mode && function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type()
			&& self::simulation_runs_flag() && \BSC\Chat\Admin\App::can_manage_keys() && current_user_can( 'bsc_chat_simulate' )
			&& current_user_can( 'bsc_chat_configure' ) && null !== Secrets::get( 'deepseek' );
	}

	public static function practice_ai_remaining(): ?int {
		try {
			return self::practice_ai_available() ? ( new PracticeQuota( self::db() ) )->remaining() : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/** Bandera de las rutas de simulación aislada: apagada por defecto, y un valor inválido cuenta como apagado. */
	private static function simulation_runs_flag(): bool {
		$invalid = array();
		return self::flag( 'BSC_CHAT_SIMULATION_RUNS', $invalid );
	}

	/**
	 * SIM02: controlador de las ejecuciones de ensayo.
	 *
	 * Solo recibe el almacén propio (filas `bsc_chat_sim_*`), la fábrica de adaptadores falsos y el reloj: ni el catálogo, ni los
	 * pedidos, ni los transportes ni las claves del sitio.
	 */
	private static function simulation_controller(): SimulationController {
		$controller = self::once(
			'simulation_controller',
			static function (): SimulationController {
				$store = new SimulationPersistentStore( self::db(), self::clock() );
				$zone  = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : '';
				$zone  = in_array( $zone, \DateTimeZone::listIdentifiers(), true ) ? $zone : 'America/Bogota';
				return new SimulationController(
					$store,
					SimulationWorld::factory(),
					self::clock(),
					static fn( int $actor ): array => $store->runs_of( 'site-' . ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 ), $actor ),
					static function ( int $actor, string $operation, string $run_id, int $version, string $outcome ) use ( $store ): void {
						$store->audit( $actor, $operation, $run_id, $version, $outcome );
					},
					'site-' . ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 ),
					$zone,
					self::ACCOUNT,
					self::TEAM,
					self::CHANNEL
				);
			}
		);
		return $controller instanceof SimulationController ? $controller : throw new RuntimeException( 'simulation_unavailable' );
	}

	/** Programa el barrido periódico una sola vez y solo si hay cola disponible. */
	public static function schedule(): void {
		if ( 'off' === self::$mode ) {
			return;
		}
		self::connect_access();
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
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
	 * Ganchos de pertenencia, bajas de acceso e instalación de la aplicación (OPS10, CNX06, UX14).
	 *
	 * Se enganchan desde `action_scheduler_init`, que corre en `init`: antes del guardado de un perfil, de REST, de
	 * admin-ajax y de la pantalla de acceso. El arranque conserva así su lista exacta de ganchos (F01, OPS07).
	 */
	private static function connect_access(): void {
		if ( self::$access_hooked || ! function_exists( 'add_action' ) ) {
			return;
		}
		self::$access_hooked = true;
		try {
			TeamMembership::register( self::TEAM, static fn( int $user ) => self::forget_if_revoked( $user ) );
			add_action( 'remove_user_role', array( self::class, 'forget_if_revoked' ), 10, 1 );
			add_action( 'set_user_role', array( self::class, 'forget_after_role_change' ), 10, 3 );
			Manifest::register();
		} catch ( Throwable $error ) {
			self::contain( 'access_unavailable' );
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
			$watchdog = new Watchdog(
				self::ops(),
				self::reconcile(),
				static function ( int $account, int $team, string $channel, string $reason ): void {
					if ( function_exists( 'do_action' ) ) {
						do_action( 'bsc_chat_ops_signal', $account, $team, $channel, $reason );
					}
				}
			);
			// Conciliar las entregas y sus mensajes antes de despertar trabajo pendiente.
			$checked = true;
			foreach ( array( 'whatsapp', 'instagram', 'web' ) as $channel ) {
				try {
					$watchdog->sweep( self::ACCOUNT, self::TEAM, $channel );
				} catch ( Throwable $error ) {
					$checked = false;
					self::contain( 'watchdog_unavailable' );
				}
			}
			self::$dirty = true;
			self::flush();
			// El latido confirma que el barrido terminó, incluso si requiere revisión.
			if ( $checked && function_exists( 'update_option' ) ) {
				update_option( 'bsc_chat_watchdog_last_run', time(), false );
			}
		} catch ( Throwable $error ) {
			self::contain( 'watchdog_unavailable' );
		}
		self::periodic();
	}

	/** Agenda los trabajos vencidos tras confirmar la escritura. Los fallos se contienen. */
	public static function flush(): void {
		if ( 'off' === self::$mode || ( ! self::$dirty && array() === self::$notices && array() === self::$limit_alerts && array() === self::$withdrawals ) ) {
			return;
		}
		self::announce_withdrawals();
		self::$dirty = false;
		try {
			// Las reservas con hilo se recuperan en OperationsRecovery junto con el mensaje.
			self::outbox()->recover( true );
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
			// Un turno con espera se despierta cuando vence, sin esperar al barrido (MSG02).
			foreach ( self::$turn_later as $later ) {
				if ( function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( $later['due'] + 1, 'bsc_chat_job', array( $later['job'] ), self::GROUP, true );
				}
			}
			self::$turn_later = array();
		} catch ( Throwable $error ) {
			self::contain( 'schedule_unavailable' );
		}
		self::notify_waiting();
		self::notify_limits();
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
			$exporters = ( new PrivacyExporter( self::retention(), static fn( string $email ): array => self::privacy_web_contacts( $email, false ) ) )->filter( $exporters );
			// DAT01: un exportador por finalidad (venta, seguimiento comercial, analítica) además de la atención.
			return ( new PrivacyPurposes( self::privacy_jobs() ) )->exporters( $exporters );
		} catch ( Throwable $error ) {
			self::contain( 'privacy_unavailable' );
			return $exporters;
		}
	}

	/**
	 * Contactos y resúmenes de continuidad web de la titular de un correo confirmado por WordPress (CAN04).
	 *
	 * El teléfono sale de lo que la propia titular dejó en la tienda (cuenta y pedidos con ese correo); el correo ya lo confirmó
	 * WordPress. Nunca se busca por un número escrito por otra persona. Con `$erase` borra y devuelve una fila por contacto borrado.
	 *
	 * @param string $email Correo confirmado.
	 * @param bool   $erase Verdadero para borrar; falso para exportar.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	public static function privacy_web_contacts( string $email, bool $erase ): array {
		$email = strtolower( trim( $email ) );
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return array();
		}
		$phones = array();
		$user   = function_exists( 'get_user_by' ) ? get_user_by( 'email', $email ) : false;
		if ( is_object( $user ) && isset( $user->ID ) && function_exists( 'get_user_meta' ) ) {
			$phones[] = (string) get_user_meta( (int) $user->ID, 'billing_phone', true );
		}
		if ( function_exists( 'wc_get_orders' ) ) {
			foreach ( wc_get_orders( array( 'limit' => 20, 'return' => 'objects', 'billing_email' => $email ) ) as $order ) {
				$phones[] = (string) $order->get_billing_phone();
			}
		}
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$out   = array();
		$seen  = array();
		try {
			$contacts = self::leave_contact();
			foreach ( $phones as $raw ) {
				$normal = LeaveContact::normalize_phone( $raw );
				if ( null === $normal || isset( $seen[ $normal ] ) ) {
					continue;
				}
				$seen[ $normal ] = true;
				if ( $erase ) {
					$count = $contacts->erase( $normal, $actor );
					for ( $i = 0; $i < $count; ++$i ) {
						$out[] = array( 'id' => 'erased-' . count( $out ), 'label' => '', 'value' => '' );
					}
				} else {
					$out = array_merge( $out, $contacts->export( $normal, $actor ) );
				}
			}
		} catch ( Throwable $error ) {
			self::contain( 'privacy_unavailable' );
		}
		return array_merge( $out, self::privacy_workshop_rows( $email, $erase ) );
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
			// DAT01: los borradores por finalidad van antes que el completo de atención, que deja la identidad sin cuenta.
			$erasers = ( new PrivacyPurposes( self::privacy_jobs() ) )->erasers( $erasers );
			return ( new PrivacyEraser( self::retention(), static fn( string $email ): int => \BSC\Chat\Infrastructure\Store\WooProfile::erase( $email ), static fn( string $email ): int => count( self::privacy_web_contacts( $email, true ) ) ) )->filter( $erasers );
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
			self::$ingest_event = $row['ref_id'];
			try {
				foreach ( self::events()->batches( array( $row['ref_id'] ) ) as $batch ) {
					self::process_event()->handle( $batch );
				}
			} finally {
				self::$ingest_event = null;
			}
			self::drain_receipts();
			self::$dirty = true;
			return 'done';
		}
		if ( 'web_ingest' === $row['kind'] ) {
			// Canal apagado o sin conectar: no se consume ni se escribe nada. El trabajo se reintenta con espera y, si el canal
			// sigue apagado, termina en `failed` a la vista de la cola; el hecho queda pendiente y se puede reprocesar al encender.
			if ( ! self::web_on() ) {
				return 'retry';
			}
			self::ingest_web( $row['ref_id'] );
			if ( 'simulation' === self::$mode && self::simulated_drafted() ) {
				self::simulated_courtesy( $row['ref_id'] );
			}
			self::$dirty = true;
			return 'done';
		}
		if ( 'assistant.media' === $row['kind'] ) {
			return self::run_media_job( $row );
		}
		if ( 'assistant.turn' === $row['kind'] ) {
			if ( null === $row['thread_id'] || null === $row['generation'] || null === $row['version'] ) {
				return 'done';
			}
			// MSG02: el turno responde una vez a la ráfaga consolidada, no solo al último mensaje.
			$turns = self::turns();
			$burst = $turns->burst( $row['thread_id'] );
			if ( null === $burst ) {
				// Otro trabajador ya contestó estos mensajes, o no queda ninguno: nada que responder ni repetir.
				return 'done';
			}
			$turns->release( $row['thread_id'], $burst['skipped'] );
			$thread = self::chat()->get( $row['thread_id'], self::TEAM );
			// Una toma humana, un traspaso o una baja durante la espera invalidan la salida. Lo que llegó mientras tanto ya está en la
			// ráfaga: la versión vigente es la que se vuelve a validar al publicar.
			if ( array() === $burst['ids'] || null === $thread || $thread->generation !== $row['generation'] || ! $thread->accepts_bot_reply( $thread->generation, $thread->version ) ) {
				$turns->release( $row['thread_id'], $burst['ids'] );
				return 'done';
			}
			self::$turn_event  = $burst['last'];
			self::$turn_thread = $row['thread_id'];
			self::$turn_text   = $burst['text'];
			self::$turn_cover  = array(
				'thread' => $row['thread_id'],
				'ids'    => $burst['ids'],
				'token'  => $job_id,
			);
			try {
				// CAN04: un código de la web en el mensaje une los hilos si el teléfono coincide; no responde ni envía nada.
				self::continue_from_whatsapp( $row['thread_id'], $burst['text'] );
				// IA31: un sí o un no a la petición de permiso de un adjunto se atiende antes que el turno normal.
				$out = self::media_answer( $thread, $burst['text'] ) ?? self::process_turn()->handle( $row['thread_id'], self::TEAM, $thread->generation, $thread->version, $burst['text'], 'text', $burst['risky'] );
				if ( 'discarded' !== $out ) {
					// Un camino con su propia transacción (venta, baja) también deja cubiertos los mensajes, sin pisar los ya marcados.
					$turns->release( $row['thread_id'], $burst['ids'], $job_id );
				} elseif ( self::chat()->get( $row['thread_id'], self::TEAM )?->version === $thread->version ) {
					// Descartado sin que llegara nada nuevo (apagado, toma humana): no deben reaparecer en un turno posterior.
					$turns->release( $row['thread_id'], $burst['ids'] );
				}
			} catch ( RuntimeException $error ) {
				// Otro trabajador cubrió la ráfaga antes: la respuesta que escribió es la única.
				if ( 'turn_already_covered' !== $error->getMessage() ) {
					throw $error;
				}
			} finally {
				self::$turn_event  = null;
				self::$turn_thread = null;
				self::$turn_text   = null;
				self::$turn_cover  = null;
			}
			self::$dirty = true;
			return 'done';
		}
		$outcome = self::deliver()->handle( $job_id, $begin );
		if ( 'retry' === $outcome ) {
			self::fail_exhausted( $job_id );
		}
		// CAN01: el envío acaba de guardar el ID del proveedor; un acuse que llegó antes ya puede aplicarse.
		self::drain_receipts();
		return $outcome;
	}

	/**
	 * CAN01: en el último intento (la cola se rinde tras 4) el mensaje pasa a «fallido», que la bandeja distingue, en lugar de quedar
	 * «pendiente» para siempre. La asesora lo repite con un envío nuevo, el mecanismo que ya existe.
	 *
	 * @param string $job_id Trabajo de envío que acaba de pedir un reintento.
	 */
	private static function fail_exhausted( string $job_id ): void {
		try {
			$db  = self::db();
			$p   = $db->prefix . 'bsc_chat_';
			$row = $db->get_row( $db->prepare( "SELECT j.ref_id,j.thread_id,j.attempts,t.team_id,t.version FROM `{$p}jobs` j JOIN `{$p}threads` t ON t.id=j.thread_id WHERE j.id=%s AND j.kind='message.send'", $job_id ), ARRAY_A );
			if ( ! is_array( $row ) || (int) $row['attempts'] < 4 ) {
				return;
			}
			self::work()->run(
				static function () use ( $db, $p, $row ): void {
					$conn = self::work()->connection_id();
					if ( 1 === $db->query( $db->prepare( "UPDATE `{$p}messages` SET delivery='failed' WHERE id=%s AND delivery='pending' AND CONNECTION_ID()={$conn}", $row['ref_id'] ) ) ) {
						self::audit()->append( new Change( (int) $row['team_id'], 'delivery', (int) $row['version'], self::clock()->now(), (string) $row['thread_id'], (string) $row['ref_id'] ) );
					}
				}
			);
		} catch ( Throwable $error ) {
			self::contain( 'delivery_unavailable' );
		}
	}

	/** CAN01: aplica los acuses aparcados. Un fallo aquí nunca cambia el resultado del trabajo que lo invoca. */
	private static function drain_receipts(): void {
		try {
			self::receipts()->drain();
		} catch ( Throwable $error ) {
			self::contain( 'receipts_unavailable' );
		}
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
			$tag    = self::once( 'schema_tag', Schema::cache_tag( ... ) );
			$cached = function_exists( 'get_transient' ) ? get_transient( 'bsc_chat_schema_ok' ) : false;
			$ready  = $tag . ':1' === $cached ? true : ( $tag . ':0' === $cached ? false : null );
			if ( null === $ready ) {
				$ready = ( new Schema( self::db() ) )->ready();
				// El resultado negativo se recuerda pocos segundos para no repetir la verificación completa en cada petición.
				if ( function_exists( 'set_transient' ) ) {
					set_transient( 'bsc_chat_schema_ok', $tag . ( $ready ? ':1' : ':0' ), $ready ? 300 : 15 );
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
			static fn(): Clock => new class( static fn(): DateTimeImmutable => self::instant() ) implements Clock {
				/**
				 * Lee el instante del módulo.
				 *
				 * @param Closure $read Lector del instante actual.
				 */
				public function __construct( private Closure $read ) {}

				/** Instante actual en UTC. */
				public function now(): DateTimeImmutable {
					return ( $this->read )();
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
	 * Cifrado del módulo para quien lo necesite fuera de `Module` (Pedidos BSC, ficha de la clienta).
	 *
	 * Es el mismo de `crypto()`, ya validado contra el testigo de la instalación: nulo si la clave falta, no es válida o no
	 * coincide con la de esta instalación. Quien lo recibe nulo no muestra el chat ni escribe nada.
	 */
	public static function encryption(): ?Encryption {
		try {
			return self::crypto();
		} catch ( Throwable ) {
			return null;
		}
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
				self::bind_key_to_installation( (string) $master );
				return new Encryption(
					'v1',
					array( 'v1' => hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/encrypt/v1' ) ),
					hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/fingerprint/v1' )
				);
			}
		);
		return $crypto instanceof Encryption ? $crypto : throw new RuntimeException( 'encryption_unavailable' );
	}

	/**
	 * Asocia la clave de cifrado con esta instalación guardando su testigo (nunca la clave).
	 *
	 * La primera clave válida que se lee deja el testigo. Una distinta después no arranca el módulo: abrir los datos con
	 * otra clave los dejaría ilegibles o, peor, se escribirían datos nuevos con una clave que no es la de los viejos.
	 *
	 * @param string $master Clave maestra en base64, ya validada.
	 * @throws RuntimeException `encryption_mismatch` si no coincide con el testigo guardado.
	 */
	private static function bind_key_to_installation( #[SensitiveParameter] string $master ): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$stored = get_option( self::KEY_WITNESS, '' );
		$mine   = Secrets::witness( $master );
		if ( ! is_string( $stored ) || '' === $stored ) {
			update_option( self::KEY_WITNESS, $mine, false );
			return;
		}
		if ( ! hash_equals( $stored, $mine ) ) {
			throw new RuntimeException( 'encryption_mismatch' );
		}
	}

	/**
	 * Lo que se sabe de la clave de cifrado de esta instalación, para la pantalla de proveedores.
	 *
	 * @return array{witness:bool,data:bool,match:?bool}
	 */
	private static function key_install(): array {
		$stored  = function_exists( 'get_option' ) ? get_option( self::KEY_WITNESS, '' ) : '';
		$witness = is_string( $stored ) && '' !== $stored;
		$master  = Secrets::get( 'encryption' );
		$match   = null;
		if ( $witness && null !== $master && Secrets::status( 'encryption' )['usable'] ) {
			$match = hash_equals( (string) $stored, Secrets::witness( $master ) );
		}
		return array(
			'witness' => $witness,
			'data'    => null === $master && self::has_encrypted_rows(),
			'match'   => $match,
		);
	}

	/**
	 * Si alguna columna cifrada (`*_cipher`) de las tablas del módulo tiene datos.
	 *
	 * Los recibos de órdenes de la interfaz (`http_command`) no cuentan: sin clave se cifran con una efímera y no guardan
	 * nada que haya que poder leer. Ante cualquier fallo de la consulta responde que sí hay datos: es lo que impide generar.
	 */
	private static function has_encrypted_rows(): bool {
		try {
			$db = self::db();
			if ( 1 !== preg_match( '/^[A-Za-z0-9_$]{0,60}$/D', (string) $db->prefix ) ) {
				return true;
			}
			foreach ( self::ENCRYPTED_COLUMNS as $logical => $columns ) {
				foreach ( $columns as $name ) {
					$table = $db->prefix . 'bsc_chat_' . $logical;
					$extra = 'events' === $logical ? " AND kind<>'http_command'" : '';
					$found = $db->get_var( "SELECT 1 FROM `{$table}` WHERE `{$name}` IS NOT NULL AND `{$name}`<>''{$extra} LIMIT 1" );
					if ( '' !== (string) $db->last_error ) {
						return true;
					}
					if ( null !== $found && '' !== $found ) {
						return true;
					}
				}
			}
			return false;
		} catch ( Throwable ) {
			return true;
		}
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

	/** Memoria del tope de presupuesto por hilo (VENTA04): solo el número, dos horas, en una opción transitoria. */
	private static function budget_memory(): BudgetMemory {
		$key = static fn( string $thread ): string => 'bsc_chat_budget_' . substr( hash( 'sha256', $thread ), 0, 32 );
		return new BudgetMemory(
			static fn( string $thread ): mixed => function_exists( 'get_transient' ) ? get_transient( $key( $thread ) ) : false,
			static function ( string $thread, ?array $row ) use ( $key ): void {
				if ( null === $row && function_exists( 'delete_transient' ) ) {
					delete_transient( $key( $thread ) );
				} elseif ( null !== $row && function_exists( 'set_transient' ) ) {
					set_transient( $key( $thread ), $row, BudgetMemory::TTL );
				}
			},
			static fn(): int => self::clock()->now()->getTimestamp()
		);
	}

	/** Olvida el tope del hilo: al resolverlo, pasarlo a una asesora, retirar el consentimiento o borrar los datos. */
	private static function forget_budget( string $thread ): void {
		self::budget_memory()->clear( $thread );
	}

	/** Historial de conversaciones. */
	private static function chat(): ChatStore {
		$chat = self::once( 'chat', static fn(): ChatStore => new ChatStore( self::db(), self::work(), self::crypto(), self::audit(), static fn( string $thread ) => self::forget_budget( $thread ) ) );
		return $chat instanceof ChatStore ? $chat : throw new RuntimeException( 'chat_unavailable' );
	}

	/** Registro de eventos con su trabajo. */
	private static function events(): EventStore {
		$events = self::once( 'events', static fn(): EventStore => new EventStore( self::db(), self::work(), self::crypto() ) );
		return $events instanceof EventStore ? $events : throw new RuntimeException( 'events_unavailable' );
	}

	/** Ráfagas por hilo: espera, mensajes cubiertos y bloqueo (MSG02). */
	private static function turns(): TurnStore {
		$turns = self::once( 'turns', static fn(): TurnStore => new TurnStore( self::db(), self::work(), self::crypto(), self::clock(), static fn( string $plain, string $at ): string => self::event_item( $plain, $at )->text ?? '' ) );
		return $turns instanceof TurnStore ? $turns : throw new RuntimeException( 'turns_unavailable' );
	}

	/**
	 * Segundos de espera o de tope de la ráfaga (`BSC_CHAT_TURN_WAIT`, `BSC_CHAT_TURN_CAP`). Un valor ausente o inválido usa el de fábrica (en simulación, sin espera, para que la demostración conteste al instante).
	 *
	 * @param string $name Nombre de la opción.
	 * @param int    $default Valor de fábrica.
	 */
	private static function turn_seconds( string $name, int $default ): int {
		$value = Configuration::value( $name );
		return is_string( $value ) && 1 === preg_match( '/^\d{1,3}$/D', $value ) ? (int) $value : $default;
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
	 * Revisa la versión candidata con los casos críticos incorporados en la aplicación.
	 *
	 * @param ConfigStore $config Almacén de versiones.
	 */
	private static function publication_gate( ConfigStore $config ): PublishGate {
		return ( new PublicationChecks( $config ) )->gate(
			static function ( string $scope, array $entry ): void {
				// Únicamente recuentos del ensayo. Nunca registrar el texto ni las respuestas.
				$reason = sprintf(
					'%s_c%d_f%d_d%d', $entry['outcome'], $entry['total'], $entry['failed_count'], $entry['changed_count']
				);
				self::work()->run_or_join(
					static fn() => self::audit()->append(
						new Change( self::TEAM, 'assistant_corpus', $entry['version'], self::clock()->now(), null, null, $entry['actor'], $reason )
					)
				);
			}
		);
	}

	/** Operaciones de soporte por CLI. No ejecutan ni reenvían trabajos. */
	public static function incidents( ?string $id = null, int $version = 0 ): array {
		self::schema_guard();
		if ( null === $id ) {
			return self::outbox()->incidents( self::JOB_KINDS );
		}
		self::work()->run(
			static function () use ( $id, $version ): void {
				self::outbox()->acknowledge( $id, $version, self::work()->connection_id(), self::JOB_KINDS );
				self::audit()->append( new Change( self::TEAM, 'job_review', $version + 1, self::clock()->now(), null, $id, self::current_user() ?: null, 'reviewed' ) );
			}
		);
		return array();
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
				static fn( int $account, string $channel ): array => self::probe( $channel ),
				'supervised' === self::$mode ? static fn( string $channel ): ?string => self::evidence_scope( $channel )['fingerprint'] ?? null : null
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

	/**
	 * Retira los vínculos entre los canales del chat y la cuenta de un correo confirmado (DAT01). Los pedidos no cambian y el
	 * vínculo solo vuelve con una verificación nueva.
	 *
	 * @param string $email Correo confirmado por WordPress.
	 * @return int Identidades desvinculadas en el lote.
	 * @throws RuntimeException Si falta el permiso de privacidad.
	 */
	public static function privacy_unlink( string $email ): int {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_privacy_options' ) ) {
			throw new RuntimeException( 'privacy_forbidden' );
		}
		return self::privacy_jobs()->unlink( $email );
	}

	/** Exportación, borrado y retiro de vínculos por finalidad (DAT01). */
	private static function privacy_jobs(): PrivacyJobs {
		$jobs = self::once(
			'privacy_jobs',
			static fn(): PrivacyJobs => new PrivacyJobs(
				new PurposeStore(
					self::db(),
					self::work(),
					static fn( string $identity_id ): int => self::campaign_store()->release_identity( $identity_id, self::now() ),
					static fn( array $threads ): int => (int) array_sum( ( new EraseSubject( new AnalyticsErasureStore( self::db() ), self::analytics_store() ) )->unlink( $threads ) )
				)
			)
		);
		return $jobs instanceof PrivacyJobs ? $jobs : throw new RuntimeException( 'privacy_unavailable' );
	}

	/** Exportación y borrado de privacidad. */
	private static function retention(): Retention {
		$retention = self::once( 'retention', static fn(): Retention => new Retention( new PrivacyStore( self::db(), self::work(), self::crypto(), self::skin_store(), self::shadow_store(), self::unlink_identity( ... ) ) ) );
		return $retention instanceof Retention ? $retention : throw new RuntimeException( 'retention_unavailable' );
	}

	/** Procesa los hechos de entrada de un remitente (Meta o web: `EventStore::claim` reconoce ambos formatos). */
	private static function process_event(): ProcessEvent {
		$process = self::once( 'process_event', static fn(): ProcessEvent => self::build_process_event( self::events()->claim( ... ) ) );
		return $process instanceof ProcessEvent ? $process : throw new RuntimeException( 'process_event_unavailable' );
	}

	/**
	 * Construye el procesador de hechos de entrada. Solo cambia cómo se reclama el hecho en el registro de eventos.
	 *
	 * @param Closure $claim Reclamación: recibe el lote y devuelve los hechos nuevos.
	 */
	private static function build_process_event( Closure $claim ): ProcessEvent {
		$events   = self::events();
		$turns    = self::turns();
		$transfer = self::transfer();
		return new ProcessEvent(
			self::chat(),
			self::work(),
			static function ( string $channel, string $account ): int {
				if ( self::channel_account( $channel ) !== $account ) {
					throw new InvalidArgumentException( 'unknown_account' );
				}
				return self::TEAM;
			},
			$claim,
			static function ( Conversation $thread, ChannelEvent $item ) use ( $events, $turns ): bool {
				// Un mensaje fuera de orden dentro de la ráfaga también cuenta para el turno (MSG02).
				$fresh = $events->fresh( $thread, $item ) || $turns->late( $thread, $item );
				// Con el hilo en espera, con una asesora o resuelto, lo anterior sin responder no es de un turno futuro.
				if ( ConversationState::Bot !== $thread->state ) {
					$turns->close( $thread->id, ConversationState::Resolved === $thread->state && $fresh ? $item : null );
				}
				if ( $fresh ) {
					self::wake_on_message( $thread );
				}
				return $fresh;
			},
			static function ( Conversation $thread, Identity $identity, string $scope = 'all' ): void {
				self::withdraw( $thread, $identity->account, $identity->channel, $scope );
			},
			// CAN01: los acuses actualizan el mensaje sin retroceder. Uno que llega antes que el ID del proveedor se aparca.
			static function ( ChannelEvent $item ): void {
				self::receipts()->record( $item );
			},
			static function ( Conversation $thread, ChannelEvent $item ) use ( $transfer, $turns ): void {
				// IA31: una nota de voz o una foto de WhatsApp con referencia pasa primero por la revisión de adjuntos (permiso, límites, alternativa).
				if ( self::media_job( $thread, $item ) ) {
					return;
				}
				$transfer->request_from_turn( $thread, 'needs_review' );
				// El hilo pasa a una persona: nada de lo anterior se contesta después como turno del bot.
				$turns->close( $thread->id );
			},
			static function ( Conversation $thread, array $items ) use ( $turns ): void {
				$plan = $turns->schedule( $thread, $items, self::turn_seconds( 'BSC_CHAT_TURN_WAIT', 'simulation' === self::$mode ? 0 : ConversationTurn::WAIT ), self::turn_seconds( 'BSC_CHAT_TURN_CAP', 'simulation' === self::$mode ? 0 : ConversationTurn::CAP ) );
				self::$turn_later[] = array(
					'job' => $plan['job'],
					'due' => $plan['due']->getTimestamp(),
				);
				self::$dirty = true;
			},
			static fn( string $channel, string $account ): bool => self::channel_account( $channel ) === $account,
			MediaReview::intake( static fn(): MediaReview => self::media_review() )
		);
	}

	/** Transiciones de traspaso sin permisos de sesión: solo las usa el flujo interno. */
	private static function transfer(): Transfer {
		$transfer = self::once(
			'transfer',
			static function (): Transfer {
				$deny = static fn(): bool => false;
				return new Transfer(
					self::chat(),
					self::work(),
					$deny,
					$deny,
					$deny,
					self::clock(),
					static function ( Conversation $thread ): void {
						self::queue_notice( $thread );
					}
				);
			}
		);
		return $transfer instanceof Transfer ? $transfer : throw new RuntimeException( 'transfer_unavailable' );
	}

	/** Procesa el turno del asistente. En supervisión solo sugiere. */
	private static function process_turn(): ProcessTurn {
		$settings = self::config()->published( self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL );
		$turn = self::once(
			'process_turn:' . ( $settings['version'] ?? 0 ),
			static function () use ( $settings ): ProcessTurn {
				// Las versiones anteriores a la evaluación también deben cumplir las reglas actuales.
				if ( null !== $settings && ! PublicationChecks::safe( $settings ) ) {
					$settings = array( 'mode' => 'manual', 'channels' => array(), 'topics' => array() );
				}
				$replies = self::replies();
				$copy    = self::copy();
				$rules   = new LocalRules();
				// Solo en simulación hay asistente simulado (CON02). DeepSeek se construye aparte bajo configuración explícita.
				$sim     = 'simulation' === self::$mode ? new SimulatedAssistant() : null;
				// VENTA04: el monto de un presupuesto solo se lee del mensaje original (el contexto llega con las cifras redactadas).
				$sim?->read_turn( static fn(): string => self::$turn_text ?? '' );
				// VENTA04: solo el número del tope, con caducidad de dos horas, en una opción transitoria por hilo.
				$sim?->keep_budget( self::budget_memory(), static fn(): string => self::$turn_thread ?? '' );
				$actions = new ActionRegistry(
					array(
						Intent::Greet->value    => static fn( SafeContext $context, Conversation $thread ): string => $settings['greeting'] ?? $copy->render( 'greeting' ),
						Intent::Other->value    => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'scope' ),
						Intent::Explore->value  => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'explore' ),
						Intent::Pause->value    => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'pause' ),
						Intent::Decline->value  => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'decline-offer' ),
						Intent::Buy->value      => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'buy' ),
					) + ( null === $sim ? array() : self::simulated_actions( $copy ) )
				);
				// Salida a una asesora (CX02). La misma instancia reconoce el «quiero una asesora» de la venta (SALE08).
				$hatch = new EscapeHatch(
					self::chat(),
					self::work(),
					self::clock(),
					$copy,
					static fn( Conversation $thread ): ?array => null,
					static fn(): ?BusinessHours => isset( $settings['personality']['hours'] ) ? BusinessHours::from_array( $settings['personality']['hours'] ) : null,
					static function ( Conversation $thread ) use ( $replies ): void {
						// Tras un traspaso el hilo ya está en espera: el aviso va como cortesía ligada al evento del turno.
						if ( ConversationState::Waiting === $thread->state && null !== self::$turn_event ) {
							$replies->enqueue_courtesy( $thread, self::$turn_event );
						} else {
							$replies->enqueue_bot( $thread );
						}
						self::$dirty = true;
					},
					static function ( Conversation $thread ): void {
						self::queue_notice( $thread );
					},
					$settings['handoff'] ?? null,
					$settings['personality']['after_hours'] ?? null
				);
				$autonomy = null !== $sim && self::simulated_drafted() ? AutonomyPolicy::fixed( AutonomyLevel::Drafted ) : self::autonomy_policy();
				if ( 'suggest' === ( $settings['mode'] ?? null ) ) {
					$autonomy = $autonomy->suggestions_only();
				}
				$sales = self::sales_turn( $hatch, $autonomy, $sim, null === $settings || 'auto' === $settings['mode'] );
				return new ProcessTurn(
					self::chat(),
					self::work(),
					self::clock(),
					null !== self::deepseek() ? new HistoryContext() : ( null === $sim ? new ContextBuilder() : new HistoryContext() ),
					$actions,
					static fn( SafeContext $context ): ?Intent => $rules->classify( $context ),
					// Sin proveedor de IA conectado: lo que las reglas locales no resuelven pasa a una persona.
					// En simulación lo clasifica el asistente simulado, por reglas y sin red. Con DeepSeek habilitado (IA26) y presupuesto explícito, el clasificador medido.
					static fn( string $thread, string $request ) => $sim ?? self::live_classifier( $thread, $request ),
					static fn( Conversation $thread ): bool => true,
					static function ( Conversation $thread ) use ( $replies ): void {
						$replies->enqueue_bot( $thread );
						self::$dirty = true;
					},
					// El estado «en espera» ya es el aviso persistente que ve el panel; el aviso al equipo sale al terminar.
					static function ( Conversation $thread ): void {
						self::queue_notice( $thread );
					},
					static function ( Conversation $thread, string $reason, string $scope = 'all' ): void {
						$channel = self::thread_channel( $thread->id );
						self::withdraw( $thread, self::accounts()[ $channel ] ?? '', $channel, $scope );
					},
					// En simulación con la bandera de la demostración, las intenciones permitidas salen redactadas sin asesora.
					$autonomy,
					static fn( Conversation $thread ): string => self::thread_channel( $thread->id ),
					// Salida a una asesora (CX02), en unión con las reglas locales. Sin datos de cola ni horario configurados
					// responde con la plantilla sin estimación. El redactor, la asesoría y la guía solo se conectan al
					// configurar un proveedor (IA14, IA17): sin ellos el turno es el de siempre.
					$hatch,
					// IA26: con DeepSeek activo, el redactor ve el hilo minimizado (estado de la venta y turnos recientes).
					null !== self::deepseek() ? new ThreadMemory( self::chat(), new HistoryContext() ) : null,
					// IA30: asesoría de rutina curada. Solo en producción: la demostración no tiene fichas de WooCommerce.
					null === $sim ? self::routine_advisor() : null,
					self::live_compose( $copy ) ?? ( null === $sim ? null : self::simulated_compose( $sim, $copy ) ),
					null,
					// IA27: el guion aprobado de la etapa de la intención orienta el estilo del redactor. Nunca decide precios, stock ni permisos.
					self::script_style( $settings ),
					$sales['checkout'],
					$sales['live'],
					$sales['proposal'],
					self::postsale_on() || self::workshops_on() ? static fn( Conversation $thread, string $text ): ?string => self::after_sales_turn( $thread, $text ) : null,
					// La respuesta marca los mensajes que cubre en su misma transacción (MSG02).
					static function ( Conversation $thread ): void {
						$cover = self::$turn_cover;
						if ( null !== $cover && $cover['thread'] === $thread->id ) {
							self::turns()->cover( $cover['thread'], $cover['ids'], $cover['token'] );
						}
					},
					// Admisión (IA32): cuotas, repeticiones y tope de gasto antes de llamar al modelo.
					self::admission(),
					$settings,
					self::whatsapp_checkout_enabled()
				);
			}
		);
		return $turn instanceof ProcessTurn ? $turn : throw new RuntimeException( 'process_turn_unavailable' );
	}

	/**
	 * IA31: encola la revisión de una foto o nota de voz de WhatsApp dentro de la transacción del ingreso.
	 *
	 * Sin trabajo (sin referencia, otro canal o fuera de un ingreso real) devuelve falso y el hecho sigue el camino de siempre:
	 * pasa a una persona. El trabajo es único por evento, así que una segunda entrega no lo duplica.
	 *
	 * @param Conversation $thread Hilo con el adjunto ya registrado.
	 * @param ChannelEvent $item Hecho que pide revisión.
	 */
	private static function media_job( Conversation $thread, #[SensitiveParameter] ChannelEvent $item ): bool {
		$event = self::$ingest_event;
		if ( null === $event || ! in_array( $item->kind, array( EventCodec::VOICE_KIND, 'message.image' ), true ) ) {
			return false;
		}
		// VT12: Instagram solo entrega fotos y solo con su permiso de lectura propio.
		if ( 'whatsapp' !== $item->event->channel && ! ( 'instagram' === $item->event->channel && 'message.image' === $item->kind && null !== self::instagram_image_parts() ) ) {
			return false;
		}
		if ( ! MediaReview::queues( $item->event->channel, $thread ) ) {
			return false;
		}
		$ref = EventCodec::VOICE_KIND === $item->kind ? ( $item->metadata[ EventCodec::AUDIO_REF ] ?? null ) : ( $item->metadata[ MediaReview::IMAGE_REF ] ?? null );
		if ( ! is_string( $ref ) || '' === $ref ) {
			return false;
		}
		try {
			$db   = self::db();
			$jobs = $db->prefix . 'bsc_chat_jobs';
			$conn = self::work()->connection_id();
			$sql  = $db->prepare(
				"INSERT INTO `{$jobs}` (id,dedupe_key,thread_id,kind,ref_id,generation,version,state,due_at,created_at) SELECT %s,UNHEX(%s),%s,'assistant.media',%s,%d,%d,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE id=id",
				wp_generate_uuid4(),
				hash( 'sha256', 'media:' . $event ),
				$thread->id,
				$event,
				$thread->generation,
				$thread->version
			);
			if ( false === $db->query( $sql ) ) {
				return false;
			}
		} catch ( Throwable $error ) {
			return false;
		}
		self::$dirty = true;
		return true;
	}

	/**
	 * IA31: revisa el adjunto de un trabajo `assistant.media`.
	 *
	 * Cualquier falla pasa el hilo a una persona: un adjunto nunca queda sin atender.
	 *
	 * @param array{kind:string,ref_id:string,thread_id:?string,generation:?int,version:?int} $row Trabajo.
	 * @return string Resultado para la cola.
	 */
	private static function run_media_job( array $row ): string {
		$id     = $row['thread_id'];
		$thread = null === $id ? null : self::chat()->get( $id, self::TEAM );
		if ( null === $id || null === $thread ) {
			return 'done';
		}
		self::$turn_event  = $row['ref_id'];
		self::$turn_thread = $id;
		try {
			$source = self::media_source( $row['ref_id'] );
			$kind   = null === $source ? MediaKind::Unknown : ( EventCodec::VOICE_KIND === $source['kind'] ? MediaKind::Voice : MediaKind::Image );
			if ( null === $source ) {
				// El hecho ya no está (retención): no hay qué revisar, se atiende como un adjunto sin referencia.
				self::media_plain()->handle( $id, self::TEAM, $thread->generation, $thread->version, MediaKind::Image, $row['ref_id'] );
			} else {
				self::media_review_for( $source['channel'], $thread )->receive( $id, self::TEAM, $thread->generation, $thread->version, $kind, $row['ref_id'], $source['channel'], $source['ref'], $source['seconds'], $source['size'], $source['mime'] );
			}
		} catch ( Throwable $error ) {
			self::contain( 'media_unavailable' );
			try {
				$current = self::chat()->get( $id, self::TEAM );
				if ( null !== $current && ConversationState::Bot === $current->state ) {
					self::transfer()->request_from_turn( $current, 'needs_review' );
				}
			} catch ( Throwable $inner ) {
				self::contain( 'media_handoff_unavailable' );
			}
		} finally {
			self::$turn_event  = null;
			self::$turn_thread = null;
		}
		self::$dirty = true;
		return 'done';
	}

	/**
	 * IA31: referencia del medio de un evento ya procesado. El archivo nunca se guarda: solo esta referencia, cifrada con el hecho.
	 *
	 * @param string $event_id Evento interno.
	 * @return array{kind:string,channel:string,ref:string,seconds:?float,size:?int,mime:?string}|null
	 */
	private static function media_source( string $event_id ): ?array {
		try {
			$db  = self::db();
			$row = $db->get_row( $db->prepare( "SELECT HEX(dedupe_key) AS fingerprint,payload_cipher FROM `{$db->prefix}bsc_chat_events` WHERE id=%s", $event_id ), ARRAY_A );
			if ( ! is_array( $row ) || ! is_string( $row['payload_cipher'] ?? null ) || '' === $row['payload_cipher'] ) {
				return null;
			}
			$item = EventCodec::decode( self::crypto()->decrypt( $row['payload_cipher'], 'event:' . strtolower( $row['fingerprint'] ) ) );
		} catch ( Throwable $error ) {
			return null;
		}
		$voice = EventCodec::voice_ref( $item );
		if ( null !== $voice ) {
			return array(
				'kind'    => EventCodec::VOICE_KIND,
				'channel' => $item->event->channel,
				'ref'     => $voice['ref'],
				'seconds' => $voice['seconds'],
				'size'    => null,
				'mime'    => null,
			);
		}
		$ref = $item->metadata[ MediaReview::IMAGE_REF ] ?? null;
		if ( 'message.image' !== $item->kind || ! is_string( $ref ) || '' === $ref ) {
			return null;
		}
		$size = $item->metadata[ MediaReview::IMAGE_SIZE ] ?? null;
		return array(
			'kind'    => 'message.image',
			'channel' => $item->event->channel,
			'ref'     => $ref,
			'seconds' => null,
			'size'    => is_string( $size ) && 1 === preg_match( '/^[0-9]{1,9}$/D', $size ) ? (int) $size : null,
			'mime'    => $item->metadata[ MediaReview::IMAGE_MIME ] ?? null,
		);
	}

	/**
	 * IA31: atiende la respuesta de la clienta a una petición de permiso pendiente.
	 *
	 * @param Conversation $thread Hilo vigente del turno.
	 * @param string       $text Texto consolidado de la clienta.
	 * @return string|null Resultado, o nulo si no hay permiso pendiente y el turno sigue normal.
	 */
	private static function media_answer( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		// La retirada del permiso se atiende aunque el proveedor ya esté apagado.
		$instagram = null !== self::instagram_image_parts();
		if ( ! $instagram && ! self::media_any() && ! MediaReview::revokes( $text ) ) {
			return null;
		}
		try {
			$channel = $instagram ? self::thread_channel( $thread->id ) : 'whatsapp';
			return self::media_review_for( $channel, $thread )->answer( $thread->id, self::TEAM, $thread->generation, $text );
		} catch ( Throwable $error ) {
			self::contain( 'media_unavailable' );
			return null;
		}
	}

	/**
	 * IA31: indica si el análisis de voz o de fotos está encendido.
	 *
	 * Voz: simulación con transcriptor y audio de ensayo, o modo supervisado con `BSC_CHAT_VOICE_ENABLED`, la clave del
	 * transcriptor, el token de Meta y topes explícitos de gasto. Fotos: solo con un proveedor de visión conectado (hoy, un doble
	 * de ensayo): sin él, la foto sigue el camino de siempre.
	 *
	 * @param string|null $name `voice`, `image` o nulo para cualquiera.
	 */
	private static function media_any( ?string $name = null ): bool {
		$voice = static fn(): bool => null !== self::media_voice_parts();
		$image = static fn(): bool => null !== self::media_image_parts();
		return match ( $name ) {
			'voice' => $voice(),
			'image' => $image(),
			default => $voice() || $image(),
		};
	}

	/**
	 * IA31: piezas de la voz (descarga, transcriptor y presupuesto), o nulo si no está encendida.
	 *
	 * @return array{source:AudioSource,transcriber:Transcriber,budget:GuardBudget,model:string}|null
	 */
	private static function media_voice_parts(): ?array {
		$parts = self::once(
			'media_voice',
			static function (): array|false {
				try {
					if ( 'simulation' === self::$mode ) {
						$source      = self::$overrides['media_audio'] ?? null;
						$transcriber = self::$overrides['media_transcriber'] ?? null;
						$budget      = GuardBudget::explicit( '5000000', new DateTimeZone( self::STORE_ZONE ) );
						return $source instanceof AudioSource && $transcriber instanceof Transcriber && null !== $budget ? array(
							'source'      => $source,
							'transcriber' => $transcriber,
							'budget'      => $budget,
							'model'       => 'speech-test',
						) : false;
					}
					$token = Secrets::get( 'meta_token' );
					$key   = SpeechTranscriber::key_from_secrets();
					$base  = Configuration::value( 'BSC_CHAT_TRANSCRIBER_URL' );
					$model = Configuration::value( 'BSC_CHAT_TRANSCRIBER_MODEL' );
					$cap   = self::ai_budget();
					$flag  = Configuration::flag( 'BSC_CHAT_VOICE_ENABLED' )['value'];
					if ( 'supervised' !== self::$mode || ! $flag || null === $token || null === $key || null === $base || null === $model || null === $cap || ! function_exists( 'wp_remote_get' ) || ! function_exists( 'wp_remote_post' ) ) {
						return false;
					}
					return array(
						'source'      => new MediaFetcher( $token, (string) Configuration::value( 'BSC_CHAT_META_GRAPH_VERSION' ), static fn( string $url, array $args ): mixed => wp_remote_get( $url, $args ), 4194304, 10 ),
						'transcriber' => new SpeechTranscriber( $key, $base, $model, static fn( string $url, array $args ): mixed => wp_remote_post( $url, $args ), 4194304 ),
						'budget'      => $cap,
						'model'       => $model,
					);
				} catch ( Throwable $error ) {
					return false;
				}
			}
		);
		return is_array( $parts ) ? $parts : null;
	}

	/**
	 * IA31: piezas de la revisión de fotos (descarga, visión y presupuesto), o nulo si no hay proveedor de visión.
	 *
	 * @return array{source:ImageSource,analyzer:MediaAnalyzer,budget:GuardBudget,model?:string}|null
	 */
	private static function media_image_parts(): ?array {
		if ( 'supervised' === self::$mode && Configuration::flag( 'BSC_CHAT_VISION_ENABLED' )['value'] ) {
			try {
				$token  = Secrets::get( 'meta_token' );
				$key    = Secrets::get( 'gemini' );
				$budget = self::ai_budget();
				$model  = Configuration::value( 'BSC_CHAT_GEMINI_MODEL' ) ?? GeminiMediaAnalyzer::MODEL;
				if ( null === $token || null === $key || null === $budget || ! function_exists( 'wp_remote_get' ) || ! function_exists( 'wp_remote_post' ) ) {
					return null;
				}
				return array(
					'source'   => new MediaFetcher( $token, (string) Configuration::value( 'BSC_CHAT_META_GRAPH_VERSION' ), static fn( string $url, array $args ): mixed => wp_remote_get( $url, $args ), 4194304, 10 ),
					'analyzer' => new GeminiMediaAnalyzer( $key, static fn( string $url, array $args ): mixed => wp_remote_post( $url, $args ), 4194304, $model ),
					'budget'   => $budget,
					'model'    => $model,
				);
			} catch ( Throwable $error ) {
				return null;
			}
		}
		$analyzer = self::$overrides['media_analyzer'] ?? null;
		$source   = self::$overrides['media_images'] ?? null;
		if ( 'simulation' !== self::$mode || ! $analyzer instanceof MediaAnalyzer || ! $source instanceof ImageSource ) {
			return null;
		}
		$budget = GuardBudget::explicit( '5000000', new DateTimeZone( self::STORE_ZONE ) );
		return null === $budget ? null : array(
			'source'   => $source,
			'analyzer' => $analyzer,
			'budget'   => $budget,
		);
	}

	/**
	 * IA31: camino sin proveedor para una foto o una nota de voz: plantilla aprobada y traspaso (IA16).
	 *
	 * @param bool $with_voice Con la transcripción, solo para después del permiso.
	 */
	private static function media_handler( bool $with_voice, ?bool $automatic = null ): ?HandleMedia {
		$voice = $with_voice ? self::media_voice_parts() : null;
		if ( $with_voice && null === $voice ) {
			return null;
		}
		$transcribe = null;
		if ( null !== $voice ) {
			$budget     = $voice['budget'];
			$transcribe = new TranscribeVoice(
				$voice['source'],
				$voice['transcriber'],
				new MediaUsageStore( self::usage_ledger(), self::admission(), true ),
				self::clock(),
				$budget,
				static fn( string $channel ): bool => 'whatsapp' === $channel,
				100,
				90,
				4194304,
				0.5,
				$voice['model'],
				'voice-1'
			);
		}
		$replies = self::replies();
		return new HandleMedia(
			self::chat(),
			self::work(),
			self::clock(),
			static fn( string $key ): string => self::copy()->render( $key ),
			static fn( Conversation $thread ): bool => true,
			static function ( Conversation $thread, string $event ) use ( $replies ): void {
				$replies->enqueue_courtesy( $thread, $event );
				self::$dirty = true;
			},
			static function ( Conversation $thread ): void {
				self::queue_notice( $thread );
			},
			$automatic ?? self::media_automatic(),
			$transcribe,
			null === $transcribe ? null : static function ( string $thread, int $team, int $generation, int $version, string $text, string $origin ): string {
				$before          = self::$turn_text;
				self::$turn_text = $text;
				try {
					return self::process_turn()->handle( $thread, $team, $generation, $version, $text, $origin );
				} finally {
					self::$turn_text = $before;
				}
			},
			capability: static fn( Conversation $thread, MediaKind $kind, string $channel ): array => self::media_capability( $thread, $channel )
		);
	}

	/**
	 * IA31: indica si el bot puede escribirle por su cuenta a la clienta en el canal de los adjuntos.
	 *
	 * Sin envío automático no se pide permiso: pedirlo como sugerencia dejaría una petición que la clienta nunca vio.
	 */
	private static function media_automatic( string $channel = 'whatsapp' ): bool {
		if ( 'simulation' === self::$mode ) {
			return self::simulated_drafted();
		}
		try {
			$settings = self::config()->published( self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL );
			if ( null !== $settings && ( ! PublicationChecks::safe( $settings ) || 'auto' !== $settings['mode'] || ! in_array( $channel, $settings['channels'], true ) ) ) {
				return false;
			}
			return AutonomyLevel::Suggest !== self::autonomy_policy()->level( Intent::Greet->value, $channel );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** IA31: manejador de adjuntos sin proveedor. */
	private static function media_plain(): HandleMedia {
		$plain = self::once( 'media_plain', static fn(): ?HandleMedia => self::media_handler( false ) );
		return $plain instanceof HandleMedia ? $plain : throw new RuntimeException( 'media_unavailable' );
	}

	/**
	 * IA31: revisión de fotos y notas de voz con permiso y alternativa.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function media_review(): MediaReview {
		$review = self::once(
			'media_review',
			static fn(): MediaReview => self::build_media_review( 'whatsapp', self::media_image_parts(), self::media_automatic(), self::media_plain(), self::media_handler( true ) )
		);
		return $review instanceof MediaReview ? $review : throw new RuntimeException( 'media_unavailable' );
	}

	/**
	 * VT12: la misma revisión con las piezas y los permisos del canal. Instagram no usa las de WhatsApp.
	 *
	 * @param string       $channel Canal del hilo o del adjunto.
	 * @param Conversation $thread Hilo, para comprobar si el canal admite un texto automático.
	 */
	private static function media_review_for( string $channel, Conversation $thread ): MediaReview {
		$image = 'instagram' === $channel ? self::instagram_image_parts() : null;
		if ( null === $image ) {
			return self::media_review();
		}
		$automatic = self::media_automatic( 'instagram' ) && self::media_capability( $thread, 'instagram' )['outbound'];
		$plain     = self::media_handler( false, $automatic ) ?? throw new RuntimeException( 'media_unavailable' );
		return self::build_media_review( 'instagram', $image, $automatic, $plain, null );
	}

	/**
	 * Arma la revisión de adjuntos de un canal.
	 *
	 * @param string                   $channel Canal: `whatsapp`, `instagram` o `web`.
	 * @param array<string,mixed>|null $image Piezas de visión de ese canal.
	 * @param bool                     $automatic Si el canal admite escribir sin asesora.
	 * @param HandleMedia              $plain Camino sin proveedor.
	 * @param HandleMedia|null         $voice Camino con transcripción.
	 */
	private static function build_media_review( string $channel, ?array $image, bool $automatic, HandleMedia $plain, ?HandleMedia $voice ): MediaReview {
		$copy   = self::copy();
		$ground = self::$overrides['media_ground'] ?? null;
		return new MediaReview(
			self::chat(),
			self::work(),
			self::clock(),
			$plain,
			$voice,
			static fn( string $key, array $variables = array() ): string => $copy->render( $key, $variables ),
			static fn( Conversation $thread ): bool => true,
			static function ( Conversation $thread ): void {
				self::replies()->enqueue_bot( $thread );
				self::$dirty = true;
			},
			static function ( Conversation $thread ): void {
				self::queue_notice( $thread );
			},
			'whatsapp' === $channel ? static fn( string $name ): bool => self::media_any( $name ) : static fn( string $name ): bool => 'image' === $name && null !== $image,
			static function ( string $channel, string $thread, string $operation ): bool {
				// Cuotas de IA32 (ritmo, repeticiones y adjuntos por turno). El gasto lo reserva la revisión, una sola vez por adjunto.
				$decision = self::admission()->admit( $channel, $thread, $operation, '', 1, false );
				return in_array( $decision['action'], array( Admission::LOCAL, Admission::MODEL ), true );
			},
			static function ( string $text, array $labels ): bool {
				// Lo leído por el proveedor solo puede nombrar lo que se mostró: los nombres del catálogo entran como marcadores y lo demás
				// se revisa tal cual (comillas aparte, que son las de la plantilla), así que la guardia no deja pasar precios, salud ni promesas.
				$draft = str_replace( array( '«', '»' ), '', $text );
				$items = array();
				foreach ( array_values( $labels ) as $i => $label ) {
					$draft   = str_replace( $label, '[[name:p' . ( $i + 1 ) . ']]', $draft );
					$items[] = array(
						'ref'         => 'p' . ( $i + 1 ),
						'kind'        => 'product',
						'label'       => $label,
						'price_cents' => null,
						'available'   => null,
					);
				}
				return true === ( new GroundingGuard() )->check( $draft, array( array( 'items' => $items ) ) )['ok'];
			},
			static function ( string $candidate ) use ( $ground ): \BSC\Chat\Domain\Sales\ProductOffer|string|null {
				if ( is_callable( $ground ) ) {
					$label = $ground( $candidate );
					return is_string( $label ) && '' !== $label ? $label : null;
				}
				return \BSC\Chat\Application\Assistant\MatchProductName::offer( $candidate, ( new BscCatalog() )->search_with_availability( $candidate ) );
			},
			static function ( string $event ): ?array {
				$source = self::media_source( $event );
				return null === $source ? null : array(
					'ref'     => $source['ref'],
					'channel' => $source['channel'],
					'seconds' => $source['seconds'],
				);
			},
			$automatic,
			$image['source'] ?? null,
			$image['analyzer'] ?? null,
			new MediaUsageStore( self::usage_ledger(), self::admission() ),
			$image['budget'] ?? null,
			$image['model'] ?? 'media-vision',
			image_channels: array( $channel ),
			purge: static function ( string $event ): void {
				self::media_purge( $event );
			}
		);
	}

	/**
	 * VT12: piezas de las fotos de Instagram, con bandera propia. El descargador no recibe ningún token.
	 *
	 * @return array{source:ImageSource,analyzer:MediaAnalyzer,budget:GuardBudget,model?:string}|null
	 */
	private static function instagram_image_parts(): ?array {
		if ( ! Configuration::flag( 'BSC_CHAT_INSTAGRAM_VISION_ENABLED' )['value'] ) {
			return null;
		}
		$vision = self::channel_vision_parts();
		if ( null === $vision ) {
			return null;
		}
		if ( 'simulation' === self::$mode ) {
			$source = self::$overrides['media_images'] ?? null;
			return $source instanceof ImageSource ? $vision + array( 'source' => $source ) : null;
		}
		try {
			$version = (string) Configuration::value( 'BSC_CHAT_META_GRAPH_VERSION' );
			return $vision + array( 'source' => new MediaFetcher( '', $version, static fn( string $url, array $args ): mixed => wp_remote_get( $url, $args ), 4194304, 10, instagram_images: true ) );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * VT12: visión y presupuesto para Instagram y Web. Sin credenciales de Meta.
	 *
	 * @return array{analyzer:MediaAnalyzer,budget:GuardBudget,model?:string}|null
	 */
	private static function channel_vision_parts(): ?array {
		if ( 'simulation' === self::$mode ) {
			$analyzer = self::$overrides['media_analyzer'] ?? null;
			$budget   = GuardBudget::explicit( '5000000', new DateTimeZone( self::STORE_ZONE ) );
			return $analyzer instanceof MediaAnalyzer && null !== $budget ? array(
				'analyzer' => $analyzer,
				'budget'   => $budget,
			) : null;
		}
		if ( 'supervised' !== self::$mode ) {
			return null;
		}
		try {
			$key    = Secrets::get( 'gemini' );
			$budget = self::ai_budget();
			$model  = Configuration::value( 'BSC_CHAT_GEMINI_MODEL' ) ?? GeminiMediaAnalyzer::MODEL;
			if ( null === $key || null === $budget || ! function_exists( 'wp_remote_get' ) || ! function_exists( 'wp_remote_post' ) ) {
				return null;
			}
			return array(
				'analyzer' => new GeminiMediaAnalyzer( $key, static fn( string $url, array $args ): mixed => wp_remote_post( $url, $args ), 4194304, $model ),
				'budget'   => $budget,
				'model'    => $model,
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * IA33: borra la referencia y los metadatos de la imagen o la nota de voz guardados con el hecho cifrado. El resto del hecho se conserva.
	 *
	 * La huella de contenido no cambia: una reentrega del mismo hecho sigue reconociéndose y no restaura la referencia.
	 *
	 * @param string $event_id Evento interno.
	 */
	private static function media_purge( string $event_id ): void {
		$db  = self::db();
		$row = $db->get_row( $db->prepare( "SELECT HEX(dedupe_key) AS fingerprint,payload_cipher FROM `{$db->prefix}bsc_chat_events` WHERE id=%s", $event_id ), ARRAY_A );
		if ( ! is_array( $row ) || ! is_string( $row['payload_cipher'] ?? null ) || '' === $row['payload_cipher'] ) {
			return;
		}
		$scope = 'event:' . strtolower( $row['fingerprint'] );
		$item  = EventCodec::decode( self::crypto()->decrypt( $row['payload_cipher'], $scope ) );
		$keep  = array_diff_key( $item->metadata, array_flip( array( MediaReview::IMAGE_REF, MediaReview::IMAGE_MIME, MediaReview::IMAGE_SIZE, EventCodec::AUDIO_REF, EventCodec::AUDIO_SECONDS ) ) );
		if ( $keep === $item->metadata ) {
			return;
		}
		$clean  = new ChannelEvent( $item->event, $item->kind, null, false, $item->needs_review, $keep );
		$cipher = self::crypto()->encrypt( EventCodec::encode( $clean ), $scope );
		if ( false === $db->query( $db->prepare( "UPDATE `{$db->prefix}bsc_chat_events` SET payload_cipher=UNHEX(%s) WHERE id=%s", bin2hex( $cipher ), $event_id ) ) ) {
			self::contain( 'media_purge_unavailable' );
		}
	}

	/**
	 * IA33: vista de una imagen para la asesora. La ruta ya autorizó el hilo.
	 *
	 * @param string $thread Hilo.
	 * @param string $event Evento del adjunto.
	 * @return array<string,mixed>
	 * @throws Errors Si el hilo no existe.
	 */
	private static function media_view( string $thread, string $event ): array {
		$current = self::chat()->get( $thread, self::TEAM ) ?? throw new Errors( 'not_found' );
		return self::media_review_for( self::thread_channel( $thread ), $current )->view( $thread, self::TEAM, $event );
	}

	/**
	 * VT12: lectura de fotos del chat web. Apagada por defecto, con bandera propia y sin credenciales de Meta.
	 */
	private static function web_photo_on(): bool {
		return self::web_on() && Configuration::flag( 'BSC_CHAT_WEB_VISION_ENABLED' )['value'] && null !== self::channel_vision_parts();
	}

	/**
	 * VT12: lleva la foto de una sesión web verificada a la revisión de adjuntos. Los bytes no se guardan.
	 *
	 * @param string    $sid Sesión verificada.
	 * @param string    $key Clave UUID de la subida.
	 * @param ImageClip $clip Imagen en memoria.
	 * @return string Estado público: `unavailable`, `no_thread` o el de `MediaReview::review_upload()`.
	 */
	private static function web_photo( string $sid, string $key, ImageClip $clip ): string {
		$vision = self::channel_vision_parts();
		if ( null === $vision || ! self::web_photo_on() || self::web_bot_paused() || ! self::media_automatic( 'web' ) ) {
			return 'unavailable';
		}
		$db      = self::db();
		$p       = $db->prefix . 'bsc_chat_';
		$account = bin2hex( self::crypto()->fingerprint( self::WEB_ACCOUNT, 'account:web' ) );
		$subject = bin2hex( self::crypto()->fingerprint( $sid, 'subject:web:' . $account ) );
		$id      = $db->get_var( $db->prepare( "SELECT t.id FROM `{$p}threads` t JOIN `{$p}identities` i ON i.id=t.identity_id WHERE i.channel='web' AND i.account_key=UNHEX(%s) AND i.subject_key=UNHEX(%s) AND t.team_id=%d LIMIT 1", $account, $subject, self::TEAM ) );
		if ( ! is_string( $id ) || '' === $id ) {
			return 'no_thread';
		}
		// El identificador sale del servidor: una clave elegida por el navegador nunca puede apuntar al adjunto de otra persona.
		$hash  = hash( 'sha256', 'web-photo|' . $sid . '|' . $key );
		$event = substr( $hash, 0, 8 ) . '-' . substr( $hash, 8, 4 ) . '-' . substr( $hash, 12, 4 ) . '-' . substr( $hash, 16, 4 ) . '-' . substr( $hash, 20, 12 );
		self::$turn_thread = $id;
		try {
			return self::build_media_review( 'web', $vision, true, self::media_plain(), null )->review_upload( $id, self::TEAM, $event, $clip, true, 'web' );
		} finally {
			self::$turn_thread = null;
		}
	}

	/**
	 * Libro de reservas y admisión de la IA (IA32).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function usage_ledger(): UsageStore {
		$ledger = self::once( 'usage_ledger', static fn(): UsageStore => new UsageStore( self::db(), self::work(), self::crypto() ) );
		return $ledger instanceof UsageStore ? $ledger : throw new RuntimeException( 'usage_ledger_unavailable' );
	}

	/**
	 * Admisión de turnos (IA32): cuotas por visitante, contacto, cuenta, bolsa y global, con reserva atómica de gasto.
	 *
	 * Los topes global diario y mensual salen de `BSC_CHAT_AI_DAILY_CAP_MICRO` y `BSC_CHAT_AI_MONTHLY_CAP_MICRO` (microdólares);
	 * sin ellos valen los de fábrica de `Admission::defaults()`.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function admission(): Admission {
		$admission = self::once(
			'admission',
			static function (): Admission {
				$store  = self::usage_ledger();
				$limits = array();
				foreach ( array(
					'daily'   => 'BSC_CHAT_AI_DAILY_CAP_MICRO',
					'monthly' => 'BSC_CHAT_AI_MONTHLY_CAP_MICRO',
				) as $field => $name ) {
					$cap = Configuration::value( $name );
					if ( is_string( $cap ) && 1 === preg_match( '/^[0-9]{1,12}$/D', $cap ) ) {
						$limits['global'][ $field ] = (int) $cap;
					}
				}
				return new Admission(
					self::clock(),
					new GuardBudget( (int) ( $limits['global']['daily'] ?? 5000000 ), 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( self::STORE_ZONE ) ),
					static fn( array $request ): array => $store->admit( $request ),
					static function ( string $thread, string $operation ) use ( $store ): void {
						$store->release_admission( $thread, $operation );
					},
					$limits,
					static function ( string $scope, string $reason, string $channel ): void {
						if ( null !== self::$turn_thread ) {
							self::$limit_alerts[] = self::$turn_thread;
						}
						self::contain( 'ai_limit_' . $reason );
					},
					static fn( string $thread ): ?string => null === self::$turn_thread || self::$turn_thread !== $thread || null === self::turn_customer() ? null : 'customer:' . self::turn_customer()
				);
			}
		);
		return $admission instanceof Admission ? $admission : throw new RuntimeException( 'admission_unavailable' );
	}

	/** Avisa a supervisión de los hilos que superaron un límite. Un fallo se contiene: el hilo ya pasó a una asesora. */
	private static function notify_limits(): void {
		$threads             = array_values( array_unique( self::$limit_alerts ) );
		self::$limit_alerts = array();
		foreach ( $threads as $thread ) {
			try {
				self::alert_supervisors( self::TEAM, $thread );
			} catch ( Throwable $error ) {
				self::contain( 'ai_limit_alert_unavailable' );
			}
		}
	}

	/**
	 * Indica si la demostración local pide que el asistente simulado conteste sin asesora (`BSC_CHAT_SIMULATE_AUTONOMY=drafted`).
	 *
	 * Sin la bandera, la simulación conserva el nivel por defecto de ADM02 (sugerencia): así las pruebas de IA25 y ADM02 no cambian.
	 */
	private static function simulated_drafted(): bool {
		return 'drafted' === strtolower( (string) Configuration::value( 'BSC_CHAT_SIMULATE_AUTONOMY' ) );
	}

	/**
	 * Aviso de traspaso para una petición urgente (asesora, salud, reclamo) que `ProcessEvent` ya derivó sin pasar por el turno.
	 *
	 * Solo simulación con la bandera de la demostración. Sin él la clienta ve «Esperando respuesta» sin ningún texto. Se
	 * ejecuta cuando el evento ya está procesado: la cortesía exige un evento procesado del mismo hilo. Idempotente: no repite
	 * si la clienta ya tiene una respuesta posterior a su mensaje.
	 *
	 * @param string $event_id Evento web recién procesado.
	 */
	private static function simulated_courtesy( string $event_id ): void {
		$db        = self::db();
		$thread_id = $db->get_var( $db->prepare( "SELECT thread_id FROM `{$db->prefix}bsc_chat_events` WHERE id=%s AND state='processed'", $event_id ) );
		if ( ! is_string( $thread_id ) || '' === $thread_id ) {
			return;
		}
		$text = self::copy()->render( 'handoff' );
		self::work()->run(
			static function () use ( $thread_id, $event_id, $text ): void {
				$current = self::chat()->get( $thread_id, self::TEAM );
				if ( null === $current || ConversationState::Waiting !== $current->state || 'needs_review' !== $current->reason ) {
					return;
				}
				$last = array_slice( self::chat()->messages( $thread_id, self::TEAM, max( 0, $current->sequence_no - 1 ) ), -1 );
				if ( array() === $last || 'customer' !== $last[0]->author ) {
					return;
				}
				$next = self::chat()->append( $thread_id, self::TEAM, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				self::replies()->enqueue_courtesy( $next, $event_id );
			}
		);
	}

	/**
	 * Acciones de plantilla del asistente simulado para las intenciones que `LocalRules` deja sin acción (solo simulación).
	 *
	 * @param ReplyComposer $copy Textos aprobados.
	 * @return array<string,callable(SafeContext,Conversation):?string>
	 */
	private static function simulated_actions( ReplyComposer $copy ): array {
		$search = static function ( SafeContext $context ): array {
			$query = SimulatedAssistant::product_query( $context->text );
			return '' === $query ? array() : ( new BscCatalog() )->search_with_availability( $query );
		};
		return array(
			Intent::Stock->value        => static fn( SafeContext $context, Conversation $thread ): ?string => '' === SimulatedAssistant::product_query( $context->text ) ? null : ( new CheckStock( static fn( string $query ): array => ( new BscCatalog() )->search_with_availability( $query ), $copy ) )->handle( SimulatedAssistant::product_query( $context->text ) ),
			Intent::PriceConcern->value => static fn( SafeContext $context, Conversation $thread ): string => $copy->render( 'price-concern' ),
			// Menor precio entre las ofertas con existencias. Con menos de dos ofertas no hay comparación honesta: pasa a una asesora.
			Intent::LowerSpend->value   => static function ( SafeContext $context, Conversation $thread ) use ( $search, $copy ): ?string {
				$offers = array_values( array_filter( $search( $context ), static fn( $offer ): bool => $offer->available ) );
				usort( $offers, static fn( $first, $second ): int => $first->price->cents <=> $second->price->cents );
				if ( count( $offers ) < 2 ) {
					return null;
				}
				$money = static fn( int $cents ): string => '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
				return $copy->render(
					'lower-spend',
					array(
						'best'        => $offers[0]->label,
						'price'       => $money( $offers[0]->price->cents ),
						'other'       => $offers[1]->label,
						'other_price' => $money( $offers[1]->price->cents ),
					)
				);
			},
			// El precio por ml exige el volumen de cada oferta, que el catálogo aún no entrega: pasa a una asesora.
			Intent::CompareSizes->value => static fn( SafeContext $context, Conversation $thread ): ?string => null,
		);
	}

	/**
	 * Respuesta redactada del asistente simulado: herramientas de lectura reales, guardia real y redactor determinista (solo simulación).
	 *
	 * @param ReplyWriter        $sim Redactor: el simulado, o el de DeepSeek en supervisado (IA26).
	 * @param ReplyComposer      $copy Textos aprobados.
	 * @param ExplainTurn|null   $explain Observador del campo de pruebas (ADM06): hace de redactor y de reserva de uso en memoria.
	 * @param GuardBudget|null   $budget Presupuesto explícito (IA26). Sin él, el de la simulación.
	 * @param string             $model Modelo, para el registro de uso.
	 * @param string             $version Versión del contrato, para el registro de uso.
	 * @throws RuntimeException Si falta un servicio base del módulo.
	 */
	private static function simulated_compose( ReplyWriter $sim, ReplyComposer $copy, ?ExplainTurn $explain = null, ?GuardBudget $budget = null, string $model = 'simulated', string $version = 'sim-1' ): ComposeReply {
		$clock    = self::clock();
		$offset   = new DateTimeZone( 'America/Bogota' );
		$today    = $clock->now()->setTimezone( $offset );
		$stock    = new CheckStock( static fn( string $query ): array => ( new BscCatalog() )->search_with_availability( $query ), $copy );
		$shipping = new ExplainShipping( $copy, self::shipping_policy( $today ), $today );
		$orders   = new OrderTool(
			static fn(): bool => true,
			// Con la posventa encendida la clienta sale de `LinkThreads::recognise` (CON04); sin ella toda visitante es «no verificada».
			static fn(): ?int => self::turn_customer(),
			static fn( int $customer ): array => function_exists( 'wc_get_orders' ) ? array_values( array_map( 'intval', (array) wc_get_orders( self::orders_query( $customer ) ) ) ) : array(),
			new Tracking( self::db(), self::work() ),
			static fn(): ?string => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : null,
			$copy,
			// VENTA07: el estado de un pedido exige la cuenta verificada y el número exacto de un pedido suyo, que sale del mensaje original.
			static fn(): string => null === self::$turn_text ? '' : SimulatedAssistant::order_reference( self::$turn_text )
		);
		$points   = new PointsTool(
			static fn(): ?int => self::turn_customer(),
			static fn( int $customer ): int => function_exists( 'bsc_bp_get_balance' ) ? max( 0, (int) bsc_bp_get_balance( $customer ) ) : throw new RuntimeException( 'balance_unavailable' ),
			// Con la bandera de fidelización, los cupones de canje y los tramos salen de Bubble Points (CRM02). Sin ella, vacíos como siempre.
			self::loyalty_on() ? static fn( int $customer ): array => self::points_source()->expiries( $customer ) : static fn( int $customer ): array => array(),
			self::loyalty_on() ? static fn(): array => self::points_source()->tiers() : static fn(): array => array(),
			static fn( int $customer ): string => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : '',
			new PointsValue( function_exists( 'points_to_currency' ) ? 'points_to_currency' : null ),
			$clock,
			$copy
		);
		$registry = new ToolRegistry(
			new CatalogTool( $stock ),
			new KnowledgeTool( self::knowledge_read(), self::TEAM ),
			new ShippingTool( $shipping, $copy ),
			$orders,
			$points
		);
		return new ComposeReply(
			$explain ?? $sim,
			$registry,
			static fn( string $text, array $results, string $context ): array => ( new GroundingGuard() )->check( $text, $results, $context ),
			$copy,
			$explain ?? new UsageStore( self::db(), self::work(), self::crypto() ),
			$clock,
			$budget ?? new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, $offset ),
			new HistoryContext(),
			$model,
			$version,
			incidents: self::provider_incidents()
		);
	}

	/**
	 * Registro de caídas del modelo y de la tienda (SIM06). Apagado salvo `BSC_CHAT_PROVIDER_INCIDENTS` en verdadero.
	 * Cada línea lleva proveedor, código, huella del hilo y hora; nunca texto, contacto ni importes.
	 */
	private static function provider_incidents(): ?ProviderIncident {
		if ( ! defined( 'BSC_CHAT_PROVIDER_INCIDENTS' ) || true !== constant( 'BSC_CHAT_PROVIDER_INCIDENTS' ) ) {
			return null;
		}
		return new ProviderIncident(
			static function ( array $incident ): void {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Alerta operativa sin datos personales.
				error_log( 'bsc-chat incident: ' . (string) json_encode( $incident ) );
			},
			self::clock()
		);
	}

	/** Resumen de los límites efectivos del servidor para la persona que configura el asistente. */
	public static function assistant_budget(): array {
		$state = 'simulation' === self::$mode ? 'simulation' : 'disabled';
		try {
			$budget = self::ai_budget();
			if ( null === $budget ) {
				return array( 'state' => 'simulation' === $state ? $state : 'missing_caps' );
			}
			$now     = self::clock()->now();
			$monthly = (int) Configuration::value( 'BSC_CHAT_AI_MONTHLY_CAP_MICRO' );
			$usage   = self::usage_ledger()->global_usage( $budget->period( $now ), $budget->month( $now ) );
			if ( 'supervised' === self::$mode && ( null !== self::deepseek() || null !== self::media_image_parts() || null !== self::instagram_image_parts() || self::web_photo_on() || null !== self::media_voice_parts() ) ) {
				$remaining = min( $budget->daily - $usage['today'], $monthly - $usage['month'] );
				$state     = $remaining < $budget->reservation ? 'exhausted' : 'configured';
			}
			return array(
				'state'   => $state,
				'daily'   => $budget->daily,
				'monthly' => $monthly,
			) + $usage;
		} catch ( Throwable $error ) {
			return array( 'state' => 'unavailable' );
		}
	}

	/** Estado de los conectores sin exponer identificadores de Meta. */
	public static function channel_readiness(): array {
		$result = array();
		foreach ( self::CHANNELS as $channel ) {
			$result[ $channel ] = 'simulation' === self::$mode ? 'simulation' : ( self::probe( $channel )['reason'] ?? 'unconfigured' );
		}
		$result['web'] = ! self::web_on() ? 'disabled' : ( self::web_bot_paused() ? 'paused' : 'enabled' );
		return $result;
	}

	/** Diagnóstico local de conectores. Nunca llama al proveedor ni presenta los dobles como conexiones reales. */
	public static function integration_status(): array {
		$live = 'supervised' === self::$mode;
		$list = self::channel_checklist()->summarize( self::ACCOUNT, self::TEAM, ChannelChecklist::CHANNELS );
		$channels = array();
		foreach ( $list['channels'] as $channel ) {
			$id = $channel['channel'];
			$missing = array();
			foreach ( $channel['steps'] as $step ) {
				if ( ! in_array( $step['state'], array( 'done', 'not_applicable' ), true ) ) {
					$missing[] = $step['id'];
				}
			}
			$configured = $live && ( 'web' === $id ? self::web_on() : null !== self::evidence_scope( $id ) );
			$channels[ $id ] = array(
				'configured' => $configured,
				'pending'    => $missing,
				'verified'   => $configured && ! $missing,
			);
		}
		$providers = array();
		foreach ( array( 'deepseek' => 'deepseek', 'vision' => null, 'voice' => 'media_voice_parts' ) as $name => $factory ) {
			if ( null === $factory ) {
				$providers[ $name ] = ! $live ? 'inactive' : self::vision_state();
				continue;
			}
			$enabled = Configuration::flag( 'BSC_CHAT_' . strtoupper( $name ) . '_ENABLED' )['value'];
			$providers[ $name ] = ! $live ? 'inactive' : ( ! $enabled ? 'disabled' : ( null === self::$factory() ? 'blocked' : 'configured' ) );
		}
		return array( 'mode' => self::$mode, 'channels' => $channels, 'providers' => $providers, 'budget' => self::assistant_budget()['state'] );
	}

	/**
	 * Estado de la visión en el diagnóstico. WhatsApp, Instagram y Web tienen bandera propia: cualquiera la activa y cada
	 * canal encendido debe poder construir sus piezas. Sin red.
	 *
	 * @return string `disabled`, `blocked` o `configured`.
	 */
	private static function vision_state(): string {
		$channels = array(
			'BSC_CHAT_VISION_ENABLED'           => static fn(): bool => null !== self::media_image_parts(),
			'BSC_CHAT_INSTAGRAM_VISION_ENABLED' => static fn(): bool => null !== self::instagram_image_parts(),
			'BSC_CHAT_WEB_VISION_ENABLED'       => static fn(): bool => self::web_photo_on(),
		);
		$state = 'disabled';
		foreach ( $channels as $flag => $ready ) {
			if ( ! Configuration::flag( $flag )['value'] ) {
				continue;
			}
			if ( ! $ready() ) {
				return 'blocked';
			}
			$state = 'configured';
		}
		return $state;
	}

	/** Verdadero si, en supervisado, alguna bandera permite una llamada de IA con costo. */
	private static function paid_ai_enabled(): bool {
		if ( 'supervised' !== self::$mode ) {
			return false;
		}
		foreach ( array( 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_VOICE_ENABLED', 'BSC_CHAT_VISION_ENABLED', 'BSC_CHAT_INSTAGRAM_VISION_ENABLED', 'BSC_CHAT_WEB_VISION_ENABLED' ) as $flag ) {
			if ( Configuration::flag( $flag )['value'] ) {
				return true;
			}
		}
		return false;
	}

	/** Texto, voz y fotos requieren dos topes explícitos que permitan al menos una reserva. */
	private static function ai_budget(): ?GuardBudget {
		return GuardBudget::for_provider(
			Configuration::value( 'BSC_CHAT_AI_DAILY_CAP_MICRO' ),
			Configuration::value( 'BSC_CHAT_AI_MONTHLY_CAP_MICRO' ),
			new DateTimeZone( self::STORE_ZONE )
		);
	}

	/**
	 * Piezas de la conexión con DeepSeek (IA26), o nulo si no se cumple cada condición explícita.
	 *
	 * Exige el modo supervisado, la bandera `BSC_CHAT_DEEPSEEK_ENABLED` con su clave, los topes diario y mensual en
	 * microdólares (`BSC_CHAT_AI_DAILY_CAP_MICRO`, `BSC_CHAT_AI_MONTHLY_CAP_MICRO`) y los prompts compilados íntegros. Sin
	 * cualquiera de ellos el turno sigue con reglas locales y plantillas, como antes. El destino es fijo; solo el
	 * modelo sale de `BSC_CHAT_DEEPSEEK_MODEL`. La clave no se guarda aquí: se lee al construir cada cliente.
	 *
	 * @return array{budget:GuardBudget,model:string,classify:string,reply:string,post:Closure}|null
	 */
	private static function deepseek(): ?array {
		$live = self::once(
			'deepseek',
			static function (): array|false {
				try {
					$config = self::configuration();
					if ( 'supervised' !== self::$mode || ! $config['deepseek'] || null === Secrets::get( 'deepseek' ) || ! function_exists( 'wp_remote_post' ) ) {
						return false;
					}
					$budget = self::ai_budget();
					if ( null === $budget ) {
						return false;
					}
					$model   = Configuration::value( 'BSC_CHAT_DEEPSEEK_MODEL' );
					$catalog = require dirname( __DIR__ ) . '/generated/copy.php';
					$prompts = array();
					foreach ( array( 'classify', 'reply' ) as $name ) {
						$entry = $catalog[ 'prompts/' . $name . '.md' ] ?? null;
						if ( ! is_array( $entry ) || ! is_string( $entry['text'] ?? null ) || ! hash_equals( (string) ( $entry['sha256'] ?? '' ), hash( 'sha256', $entry['text'] ) ) ) {
							return false;
						}
						$prompts[ $name ] = $entry['text'];
					}
					return array(
						'budget'   => $budget,
						'model'    => null !== $model && DeepSeekClassifier::valid_target( DeepSeekClassifier::URL, $model ) ? $model : DeepSeekClassifier::MODEL,
						'classify' => $prompts['classify'],
						'reply'    => $prompts['reply'],
						'post'     => static fn( string $url, array $args ): mixed => wp_remote_post( $url, $args ),
					);
				} catch ( Throwable $error ) {
					return false;
				}
			}
		);
		return is_array( $live ) ? $live : null;
	}

	/**
	 * Clasificador de DeepSeek con admisión previa y conciliación de gasto, o nulo si la conexión no está habilitada.
	 *
	 * @param string $thread Hilo interno.
	 * @param string $request ID estable del turno.
	 */
	private static function live_classifier( string $thread, string $request ): ?IntentClassifier {
		$live = self::deepseek();
		$key  = null === $live ? null : Secrets::get( 'deepseek' );
		if ( null === $live || null === $key ) {
			return null;
		}
		try {
			$provider = new DeepSeekClassifier( $key, $live['classify'], $live['post'], $live['model'], DeepSeekClassifier::URL, 8, 2, null, new HistoryContext() );
			return new MeteredClassifier(
				$provider,
				self::usage_ledger(),
				self::clock(),
				$live['budget'],
				$thread,
				$request,
				$live['model'],
				'intent-v' . ResponseGuard::VERSION,
				static fn(): ?array => $provider->usage()
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Redactor de DeepSeek con las herramientas de lectura y el guardia reales, o nulo si la conexión no está habilitada.
	 *
	 * @param ReplyComposer $copy Textos aprobados.
	 */
	private static function live_compose( ReplyComposer $copy ): ?ComposeReply {
		$live = self::deepseek();
		$key  = null === $live ? null : Secrets::get( 'deepseek' );
		if ( null === $live || null === $key ) {
			return null;
		}
		try {
			return self::simulated_compose(
				new ModelReplyWriter( $key, $live['reply'], $live['post'], DeepSeekClassifier::URL, $live['model'] ),
				$copy,
				null,
				$live['budget'],
				$live['model'],
				'reply-1'
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Estilo del redactor por intención (IA27): el guion publicado y aprobado de su etapa, o el de BSC. Un fallo equivale a no tener guion.
	 *
	 * @return Closure(?Intent=):string
	 */
	private static function script_style( ?array $settings = null ): Closure {
		return static function ( ?Intent $intent = null ) use ( $settings ): string {
			if ( null === $intent ) {
				return '';
			}
			try {
				$script = ( new ContextBuilder() )->approved_guidance( $intent, self::script_store()->read( self::TEAM ) )['block'];
			} catch ( Throwable $error ) {
				// Sin poder leer el libro, el guion de BSC: nunca uno a medias ni uno sin aprobar.
				$script = ( new ContextBuilder() )->approved_guidance( $intent )['block'];
			}
			if ( null === $settings ) {
				return $script;
			}
			$style = ComposeReply::style_from( $settings['personality'] ?? array() );
			return ComposeReply::sanitize_guidance( implode( "\n", array( $style, $script, $settings['instructions'] ?? '' ) ) );
		};
	}

	/**
	 * Almacén del libro de guiones (IA27).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function script_store(): ScriptStore {
		$store = self::once( 'script_store', static fn(): ScriptStore => new ScriptStore( self::db(), self::work() ) );
		return $store instanceof ScriptStore ? $store : throw new RuntimeException( 'script_store_unavailable' );
	}

	/**
	 * Consulta de los pedidos de una clienta para WooCommerce: los diez más recientes, solo identificadores.
	 *
	 * @param int $customer Clienta verificada.
	 * @return array<string,mixed>
	 */
	private static function orders_query( int $customer ): array {
		return array(
			'customer_id' => $customer,
			'limit'       => 10,
			'return'      => 'ids',
		);
	}

	/**
	 * Política de envío vigente a partir de las tarifas del tema. Sin ellas, sin política: la herramienta se abstiene.
	 *
	 * @param DateTimeImmutable $today Hoy en la zona del negocio.
	 * @return array<string,string>
	 */
	private static function shipping_policy( DateTimeImmutable $today ): array {
		if ( ! function_exists( 'bsc_get_bogota_shipping_price' ) || ! function_exists( 'bsc_get_other_shipping_price' ) || ! function_exists( 'bsc_get_san_andres_shipping_price' ) || ! function_exists( 'bsc_format_cop_shipping_price' ) || ! function_exists( 'bsc_free_shipping_copy' ) || ! function_exists( 'home_url' ) ) {
			return array();
		}
		$day = $today->format( 'Y-m-d' );
		return array(
			'source'      => (string) home_url( '/shipping-returns/', 'https' ),
			'reviewed_by' => 'tarifas del tema',
			'reviewed_at' => $day,
			'starts_on'   => $day,
			'ends_on'     => $today->modify( '+1 day' )->format( 'Y-m-d' ),
			'text'        => 'Envío a Bogotá y Cundinamarca: ' . bsc_format_cop_shipping_price( bsc_get_bogota_shipping_price() ) . '. Al resto del país: ' . bsc_format_cop_shipping_price( bsc_get_other_shipping_price() ) . '. A San Andrés: ' . bsc_format_cop_shipping_price( bsc_get_san_andres_shipping_price() ) . '. Envío gratis: ' . bsc_free_shipping_copy() . '.',
		);
	}

	/** Textos compilados del módulo o el sustituto de ensayo. */
	private static function copy(): ReplyComposer {
		$override = self::$overrides['catalog'] ?? null;
		return is_array( $override ) ? new MarkdownReplies( $override ) : MarkdownReplies::bundled();
	}

	/**
	 * Política de ventana por canal y cuenta: la misma para la entrega y para lo que ve la bandeja (SEC03).
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private static function window_policies(): array {
		$policies = array();
		foreach ( self::accounts() as $channel => $account ) {
			$policies[ $channel ][ $account ] = array(
				'version'             => 'v1',
				'window_seconds'      => 86400,
				'templates'           => 'whatsapp' === $channel ? self::seat_templates() : array(),
				// CAN02: apagado salvo que Instagram esté conectado y el titular lo encienda (de 1 a 7 días).
				'human_agent_seconds' => 'instagram' === $channel ? ( self::instagram_config()['human_agent_seconds'] ?? 0 ) : 0,
			);
		}
		return $policies;
	}

	/** Entrega protegida con el transporte del modo. */
	private static function deliver(): DeliverMessage {
		$deliver = self::once(
			'deliver',
			static function (): DeliverMessage {
				$ops      = self::ops();
				$policies = self::window_policies();
				$store = new MessageDeliveryStore(
					self::db(),
					self::work(),
					self::chat(),
					self::crypto(),
					self::audit(),
					static function ( Identity $identity, Conversation $thread, $message, string $purpose ) use ( $ops ): array {
						// La cortesía tras un traspaso es servicio dentro de la ventana: lleva el mismo permiso que una respuesta de servicio.
						$purpose = 'courtesy' === $purpose ? 'service' : $purpose;
						return array(
							// La pausa de Meta frena toda salida del canal. La de Web (SUP02) frena solo al bot: la persona sigue respondiendo.
							'paused' => 'web' === $identity->channel
								? ( 'bot' === $message->author && self::web_bot_paused() )
								: ( $ops->state( self::ACCOUNT, self::TEAM, $identity->channel )['paused']
									|| ( 'supervised' === self::$mode && in_array( $identity->channel, array( 'whatsapp', 'instagram' ), true )
										&& ! self::meta_evidence_ready( $identity->channel ) ) ),
							'grant'  => array(
								'channel' => $identity->channel,
								'account' => $identity->account,
								'sender'  => $identity->subject,
								'purpose' => $purpose,
								// CAN02: la política solo amplía el plazo de Instagram para la respuesta escrita por una persona.
								'human'   => 'agent' === $message->author && null !== $message->actor_id,
								// Solo el servicio dentro de la ventana está conectado. Pedidos y campañas exigen su consentimiento.
								// En la web la «ventana» es la sesión de la visitante: sin ella la respuesta no tendría quién la lea.
								'granted' => 'service' === $purpose && ( 'web' !== $identity->channel || self::web_session_alive( $identity->subject ) ),
							),
							'events' => self::window_events( $thread->id ),
						);
					}
				);
				return new DeliverMessage(
					$store,
					self::delivery_policy( new ChannelPolicy( self::clock(), $policies ) ),
					self::clock(),
					static function ( MessageDeliveryContext $context ): bool {
						if ( 'marketing' === $context->purpose ) {
							$guard = new CommercialDeliveryGuard( self::db(), self::followup_recipient(), new ConsentStore( self::db(), self::work(), self::crypto() ), self::ACCOUNT, self::crypto() );
							if ( ! $guard->allows( $context ) ) {
								return false;
							}
						}
						$author = $context->message->author;
						if ( ! \BSC\Chat\Admin\ConsultationPdf::allows( $context->message->body, $context->thread->id, $context->identity->channel, $context->thread->service_reason() ) ) {
							return false;
						}
						if ( 'bot' === $author ) {
							return true;
						}
						$actor = $context->message->actor_id;
						return null !== $actor && function_exists( 'user_can' ) && user_can( $actor, 'bsc_chat_reply' )
							&& self::member( $actor, self::ACCOUNT, self::TEAM, $context->identity->channel );
					},
					static fn( string $channel, string $account ): ?ChannelAdapter => self::adapter( $channel, $account ),
					// El texto del enlace de compra se revela solo bajo la reserva de la entrega (SALE02).
					self::private_link( ... ),
					static function ( MessageDeliveryContext $context ): ?array {
						$channel = $context->identity->channel;
						$id = $context->thread->id;
						// La entrega ya comprobó la ventana de servicio y el permiso de la cuenta.
						$matrix = self::thread_capabilities( array( $id => array( 'channel' => $channel, 'window' => 'open' ) ) );
						return \BSC\Chat\Infrastructure\Meta\CatalogCards::for_store( $context->message->body, $channel, $matrix[ $id ] );
					}
				);
			}
		);
		return $deliver instanceof DeliverMessage ? $deliver : throw new RuntimeException( 'deliver_unavailable' );
	}

	/**
	 * Transporte web interno, Graph supervisado o dobles de simulación.
	 *
	 * @param string $channel Canal.
	 * @param string $account Cuenta del proveedor.
	 */
	private static function adapter( string $channel, string $account ): ?ChannelAdapter {
		if ( 'web' === $channel ) {
			// El canal web no sale a ninguna red: publica en su propia bandeja de salida. Funciona igual en simulación y supervisado.
			return self::WEB_ACCOUNT === $account && self::web_on() ? self::web_channel() : null;
		}
		// CAN01: WhatsApp con cuenta, claves y cliente HTTP completos sale por el transporte de Graph (con plantillas aprobadas).
		// Falta algo: sin transporte y la salida se corta; el cliente real jamás se construye a medias.
		if ( 'whatsapp' === $channel && ( self::accounts()['whatsapp'] ?? null ) === $account ) {
			$config    = self::meta_config();
			$transport = self::meta_transport();
			if ( null !== $config && null !== $transport ) {
				return new TemplateSender( $transport, $config['templates'] );
			}
		}
		// CAN02: Instagram con cuenta, claves y cliente HTTP completos sale por su propio transporte. Falta algo: la salida se corta.
		if ( 'instagram' === $channel && ( self::accounts()['instagram'] ?? null ) === $account ) {
			$instagram = self::instagram_adapter();
			if ( null !== $instagram ) {
				return $instagram;
			}
		}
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
	 * SEC03: estado de la ventana por hilo, con la política de salida de la entrega y el último mensaje entrante procesado.
	 *
	 * Una sola consulta para todos los hilos. Sin cuenta configurada, sin política o con un hilo sin mensaje entrante, el
	 * resultado nunca es «abierta»: WindowStatus lo marca cerrado o desconocido. El canal web no tiene ventana.
	 *
	 * @param array<string,string> $channels Canal por ID de hilo.
	 * @param bool                 $human Incluye los permisos exclusivos de una asesora.
	 * @return array<string,array<string,mixed>> Estado de WindowStatus por ID de hilo (ausente = no se pudo calcular).
	 */
	public static function thread_windows( array $channels, bool $human = true ): array {
		if ( array() === $channels ) {
			return array();
		}
		$db       = self::db();
		$last     = array();
		$meta_ids = array();
		foreach ( $channels as $thread => $channel ) {
			if ( 'web' !== $channel ) {
				$meta_ids[] = (string) $thread;
			}
		}
		if ( $meta_ids ) {
			$marks = implode( ',', array_fill( 0, count( $meta_ids ), '%s' ) );
			$rows  = $db->get_results(
				$db->prepare(
					"SELECT thread_id, kind, CAST(MAX(COALESCE(occurred_at,received_at)) AS CHAR) AS at FROM `{$db->prefix}bsc_chat_events` WHERE thread_id IN ({$marks}) AND kind IN ('message.text','message.image','message.audio') AND state='processed' GROUP BY thread_id,kind",
					...$meta_ids
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$id = (string) $row['thread_id'];
				if ( ! ChannelPolicy::opens_window( $channels[ $id ], $row['kind'] ) ) {
					continue;
				}
				$at = new DateTimeImmutable( (string) $row['at'], new DateTimeZone( 'UTC' ) );
				if ( ! isset( $last[ $id ] ) || $at > $last[ $id ] ) {
					$last[ $id ] = $at;
				}
			}
		}
		$comments = array();
		$ig_ids   = array_keys( array_filter( $channels, static fn( string $channel ): bool => 'instagram' === $channel ) );
		if ( $human && $ig_ids ) {
			$marks = implode( ',', array_fill( 0, count( $ig_ids ), '%s' ) );
			$rows  = $db->get_results(
				$db->prepare(
					"SELECT thread_id, CAST(MAX(COALESCE(occurred_at,received_at)) AS CHAR) AS at FROM `{$db->prefix}bsc_chat_events` WHERE thread_id IN ({$marks}) AND kind='comment' AND state='processed' GROUP BY thread_id",
					...array_map( 'strval', $ig_ids )
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$at = new DateTimeImmutable( (string) $row['at'], new DateTimeZone( 'UTC' ) );
				if ( self::comment_open( (string) $row['thread_id'], $at ) ) {
					$comments[ (string) $row['thread_id'] ] = $at;
				}
			}
		}
		$status = new WindowStatus( self::delivery_policy( new ChannelPolicy( self::clock(), self::window_policies() ) ), self::clock() );
		$result = array();
		foreach ( $channels as $thread => $channel ) {
			$account = self::channel_account( (string) $channel );
			if ( null === $account ) {
				continue;
			}
			try {
				$result[ (string) $thread ] = $status->for_thread( (string) $channel, $account, 'thread', $last[ (string) $thread ] ?? null, $comments[ (string) $thread ] ?? null, $human );
			} catch ( Throwable $error ) {
				continue;
			}
		}
		return $result;
	}

	/**
	 * SEC03: rechaza el texto libre de un hilo de WhatsApp o Instagram sin ventana abierta y verificada.
	 *
	 * @param Conversation $thread Hilo con la respuesta ya guardada en la transacción.
	 * @throws DomainException Con `window_closed` si no se puede enviar texto libre.
	 */
	private static function assert_window_open( Conversation $thread ): void {
		$db      = self::db();
		$channel = $db->get_var( $db->prepare( "SELECT channel FROM `{$db->prefix}bsc_chat_identities` WHERE id=%s", $thread->identity_id ) );
		if ( ! is_string( $channel ) || '' === $channel ) {
			throw new DomainException( 'window_closed' );
		}
		if ( 'web' === $channel ) {
			return;
		}
		$status = self::thread_windows( array( $thread->id => $channel ) )[ $thread->id ] ?? null;
		if ( null === $status || 'text' !== ( $status['can_send'] ?? '' ) ) {
			throw new DomainException( 'window_closed' );
		}
	}

	/**
	 * SEC03: nombre visible de los responsables. Sin usuario o sin nombre, cadena vacía.
	 *
	 * @param list<int> $ids Usuarios responsables.
	 * @return array<int,string>
	 */
	public static function owner_names( array $ids ): array {
		$names = array();
		foreach ( $ids as $id ) {
			$user = function_exists( 'get_userdata' ) ? get_userdata( (int) $id ) : false;
			if ( is_object( $user ) && isset( $user->display_name ) ) {
				$names[ (int) $id ] = (string) $user->display_name;
			}
		}
		return $names;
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
				"SELECT HEX(dedupe_key) AS k,payload_cipher,CAST(COALESCE(occurred_at,received_at) AS CHAR) AS at FROM `{$db->prefix}bsc_chat_events` WHERE thread_id=%s AND kind IN ('message.text','comment','message.image','message.audio') AND state='processed' ORDER BY occurred_at DESC LIMIT 10",
				$thread_id
			),
			ARRAY_A
		);
		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item = self::event_item( self::crypto()->decrypt( (string) $row['payload_cipher'], 'event:' . strtolower( (string) $row['k'] ) ), (string) $row['at'] );
			// CAN02: un comentario ya contestado no vuelve a habilitar la respuesta privada (Meta admite una sola).
			if ( 'comment' === $item->kind && ! self::comment_open( $thread_id, $item->event->occurred_at ) ) {
				continue;
			}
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
	 * CAN02: el comentario sigue sin contestar si ninguna persona ha escrito en el hilo después de él.
	 *
	 * @param string            $thread_id Hilo.
	 * @param DateTimeImmutable $at Instante del comentario.
	 */
	private static function comment_open( string $thread_id, DateTimeImmutable $at ): bool {
		$db   = self::db();
		$sent = $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_messages` WHERE thread_id=%s AND author='agent' AND kind IN ('text','link','product') AND delivery IN ('accepted','delivered','read','uncertain') AND created_at>=%s", $thread_id, $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ) ) );
		return 0 === (int) $sent;
	}

	/**
	 * Cuenta de un canal para procesar hechos ya aceptados: la del proveedor o, en el canal web, la interna.
	 *
	 * @param string $channel Canal.
	 */
	private static function channel_account( string $channel ): ?string {
		return 'web' === $channel ? self::WEB_ACCOUNT : ( self::accounts()[ $channel ] ?? null );
	}

	/** Usa la ventana ya calculada en bloque. La entrega vuelve a comprobar la autorización al enviar. */
	private static function thread_capabilities( array $asks ): array {
		$policy   = new ChannelPolicy( self::clock(), self::window_policies() );
		$accounts = self::accounts() + array( 'web' => self::WEB_ACCOUNT );
		$matrix   = array();
		foreach ( $asks as $id => $ask ) {
			$channel       = $ask['channel'];
			$matrix[ $id ] = $policy->capabilities( $channel, $accounts[ $channel ] ?? '', $ask['window'] );
		}
		return $matrix;
	}

	/** Un acuse automático requiere permiso de texto libre. Una plantilla disponible no lo sustituye. */
	private static function media_capability( Conversation $thread, string $channel ): array {
		$windows = self::thread_windows( array( $thread->id => $channel ), false );
		$window  = WindowStatus::public_view( $windows[ $thread->id ] ?? null );
		$matrix  = self::thread_capabilities( array( $thread->id => array( 'channel' => $channel, 'window' => $window['state'] ) ) );
		$text    = $matrix[ $thread->id ]['formats']['text'];
		$allowed = $text['allowed'] && 'text' === $window['can_send'];
		$reason  = $allowed ? null : ( $text['reason'] ?? 'window_closed' );
		return array( 'outbound' => $allowed, 'reason' => $reason, 'text' => $allowed ? null : ChannelPolicy::reason_text( $reason ) );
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
			$value = Configuration::value( $name );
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
		$account = self::channel_account( $channel ) ?? '';
		return '' === $account ? str_repeat( '0', 64 ) : bin2hex( self::crypto()->fingerprint( $account, 'account:' . $channel ) );
	}

	/**
	 * Identifica la configuración real completa sin conservar sus secretos.
	 *
	 * @return array{account:string,fingerprint:string}|null
	 */
	private static function evidence_scope( string $channel, ?array $config = null ): ?array {
		if ( 'supervised' !== self::$mode || ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) || ! function_exists( 'home_url' ) ) {
			return null;
		}
		$config ??= 'whatsapp' === $channel ? self::meta_config() : self::instagram_config();
		$key = Secrets::get( 'encryption' );
		$raw = is_string( $key ) ? base64_decode( $key, true ) : false;
		if ( null === $config || false === $raw || strlen( $raw ) < 32
			|| 1 !== preg_match( '/^[0-9]{1,30}$/D', $config['account'] )
			|| 1 !== preg_match( '/^[0-9]{1,30}$/D', $config['destination'] )
			|| ( 'whatsapp' === $channel && 1 !== preg_match( '/^[0-9]{1,30}$/D', $config['waba_id'] ) )
			|| 1 !== preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/D', $config['version'] )
			|| 1 !== preg_match( '/^[0-9a-fA-F]{32}$/D', $config['app_secret'] )
			|| 1 !== preg_match( '/^[\x21-\x7e]{8,128}$/D', $config['verify_token'] )
			|| 1 !== preg_match( '/^[A-Za-z0-9_|.\-]{20,512}$/D', $config['token'] ) ) {
			return null;
		}
		$fields = array(
			'site' => home_url( '/' ), 'channel' => $channel, 'account' => $config['account'],
			'destination' => $config['destination'], 'version' => $config['version'],
			'token' => $config['token'], 'app_secret' => $config['app_secret'], 'verify_token' => $config['verify_token'],
			'waba_id' => $config['waba_id'] ?? '-',
			'human_agent_seconds' => (string) ( $config['human_agent_seconds'] ?? 0 ),
		);
		return array( 'account' => $config['account'], 'fingerprint' => ChannelEvidence::fingerprint( $fields, $raw ) );
	}

	/**
	 * Estado observado del canal. En supervisado exige evidencia real ligada a la configuración.
	 *
	 * @param string $channel Canal.
	 * @return array{connected:bool,inbound:bool,checked_at:string,review:bool}
	 */
	private static function probe( string $channel ): array {
		if ( 'supervised' === self::$mode ) {
			try {
				$scope = self::evidence_scope( $channel );
				if ( null !== $scope ) {
					return ChannelEvidence::wordpress()->status( $channel, $scope['account'], $scope['fingerprint'] );
				}
			} catch ( Throwable ) {
				// Una sonda sin evidencia legible jamás habilita el canal.
			}
		}
		$live = 'simulation' === self::$mode && isset( self::accounts()[ $channel ] );
		return array(
			'connected'  => $live,
			'inbound'    => $live,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'review'     => ! $live,
		);
	}

	/** La salida real también se corta si caduca o cambia la evidencia tras reanudar. */
	private static function meta_evidence_ready( string $channel ): bool {
		$state = self::probe( $channel );
		return $state['connected'] && $state['inbound'] && ! $state['review'];
	}

	/**
	 * Retira las finalidades comerciales del remitente.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $account Cuenta del proveedor.
	 * @param string       $channel Canal.
	 * @param string       $retire all o marketing (conserva los avisos del pedido).
	 */
	private static function withdraw( Conversation $thread, string $account, string $channel, string $retire = 'all' ): void {
		self::forget_budget( $thread->id );
		// La visitante web es anónima y no concede finalidades comerciales: no hay nada que retirar.
		if ( 'web' === $channel ) {
			return;
		}
		$withdraw = new WithdrawConsent( new ConsentStore( self::db(), self::work(), self::crypto() ), self::clock() );
		$scope    = array(
			'thread_id'   => $thread->id,
			'identity_id' => $thread->identity_id,
			'account'     => $account,
			'channel'     => $channel,
			'team'        => self::TEAM,
		);
		$withdraw->handle_scope( $scope, $retire, $thread->version );
		// SEG01: la baja comercial también detiene la recuperación de la tienda. Se anuncia al terminar, fuera de la transacción.
		if ( self::recovery_sync_on() ) {
			self::$withdrawals[ $thread->id ] = $channel;
		}
	}

	/**
	 * Coordinación con el registro compartido de recuperación del tema (SEG01).
	 *
	 * Encendida solo con la posventa y el interruptor del tema (`bsc_recovery_coordination_enabled`, `no` de fábrica). Sin el
	 * tema o apagada, el chat no escucha ni anuncia nada.
	 */
	private static function recovery_sync_on(): bool {
		if ( ! self::postsale_on() || ! function_exists( 'bsc_recovery_coordination_enabled' ) ) {
			return false;
		}
		try {
			return true === bsc_recovery_coordination_enabled();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Cuelga el oyente de cancelaciones del registro compartido, una sola vez y solo con la coordinación encendida. */
	private static function connect_recovery(): void {
		if ( ! function_exists( 'add_action' ) || ! self::recovery_sync_on() ) {
			return;
		}
		self::once(
			'recovery_connected',
			static function (): bool {
				add_action( 'bsc_recovery_followups_cancelled', array( self::class, 'on_recovery_cancelled' ), 10, 2 );
				return true;
			}
		);
	}

	/**
	 * Gancho `bsc_recovery_followups_cancelled`: un pago o una baja en cualquier canal cancela la agenda de recuperación y recompra
	 * del chat de esa persona. Atrapa todo: el registro del tema ya canceló lo suyo.
	 *
	 * @param mixed $aliases Claves seudónimas de la persona.
	 * @param mixed $reason `paid` o `withdrawn`.
	 */
	public static function on_recovery_cancelled( mixed $aliases, mixed $reason = '' ): void {
		unset( $reason );
		if ( ! self::recovery_sync_on() ) {
			return;
		}
		try {
			self::schema_guard();
			$store  = self::followup_store();
			$scopes = array();
			foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
				$scopes[] = array(
					'account' => self::ACCOUNT,
					'team'    => self::TEAM,
					'channel' => $channel,
				);
			}
			$cancel = new CancelRecoveryFollowups(
				static function ( array $scope, string $status, ?string $cursor ) use ( $store ): array {
					$query = array(
						'status' => $status,
						'limit'  => 50,
					);
					if ( null !== $cursor ) {
						$query['cursor'] = $cursor;
					}
					return $store->jobs( $scope, $query );
				},
				static fn( string $thread ): ?string => self::thread_person( $thread ),
				static function ( array $scope, array $job ) use ( $store ): void {
					$store->transaction(
						static function () use ( $store, $scope, $job ): void {
							$job['status']  = 'cancelled';
							$job['reason']  = 'recovery_cancelled';
							$job['version'] = (int) $job['version'] + 1;
							$store->save_job( $scope, $job );
						}
					);
				}
			);
			$cancel->handle( $scopes, $aliases );
		} catch ( Throwable $error ) {
			self::contain( 'recovery_sync_unavailable' );
		}
	}

	/**
	 * Clave seudónima del tema para la clienta verificada del hilo, o null. No se guarda.
	 *
	 * @param string $thread Hilo.
	 */
	private static function thread_person( string $thread ): ?string {
		$user = self::thread_account( $thread );
		return null === $user || ! function_exists( 'bsc_marketing_reminder_person_key' ) ? null : (string) bsc_marketing_reminder_person_key( $user['email'], $user['user_id'] );
	}

	/**
	 * Cuenta verificada del hilo con su correo normalizado, o null.
	 *
	 * @param string $thread Hilo.
	 * @return array{user_id:int,email:string}|null
	 */
	private static function thread_account( string $thread ): ?array {
		if ( ! function_exists( 'get_userdata' ) ) {
			return null;
		}
		$id   = self::link_threads()->recognise( $thread );
		$user = null !== $id ? get_userdata( $id ) : null;
		$mail = is_object( $user ) ? strtolower( trim( (string) ( $user->user_email ?? '' ) ) ) : '';
		return '' === $mail ? null : array(
			'user_id' => (int) $id,
			'email'   => $mail,
		);
	}

	/** Anuncia las bajas del chat con `bsc_contact_withdrawn` (contrato del tema: `user_id`, `email` y canal). */
	private static function announce_withdrawals(): void {
		$pending            = self::$withdrawals;
		self::$withdrawals = array();
		if ( array() === $pending || ! self::recovery_sync_on() || ! function_exists( 'do_action' ) ) {
			return;
		}
		foreach ( $pending as $thread => $channel ) {
			try {
				$account = self::thread_account( (string) $thread );
				if ( null !== $account ) {
					do_action( 'bsc_contact_withdrawn', $account, $channel );
				}
			} catch ( Throwable $error ) {
				self::contain( 'recovery_sync_unavailable' );
			}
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
		if ( ! is_string( $channel ) || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new Errors( 'not_found' );
		}
		return $channel;
	}

	/**
	 * PERF04: huella barata de la lista para la persona y los filtros, con las mismas cuentas que el lector. Sin leer mensajes.
	 *
	 * @param Actor               $who Persona autenticada.
	 * @param array<string,mixed> $filters Filtros validados de la lista.
	 */
	private static function inbox_revision( Actor $who, array $filters ): ?string {
		return self::revision_reader( $who )?->tag( $filters );
	}

	/**
	 * Lector de huella y cola de atención con las cuentas del lector de la bandeja (PERF04, UX08).
	 *
	 * @param Actor $who Persona autenticada.
	 */
	private static function revision_reader( Actor $who ): ?InboxRevision {
		$accounts = array();
		foreach ( self::accounts() as $channel => $account ) {
			$accounts[] = array(
				'channel' => $channel,
				'account' => $account,
			);
		}
		if ( self::web_on() ) {
			$accounts[] = array(
				'channel' => 'web',
				'account' => self::WEB_ACCOUNT,
			);
		}
		if ( array() === $accounts || ! in_array( 'bsc_chat_read', $who->capabilities, true ) ) {
			return null;
		}
		return new InboxRevision( self::db(), self::crypto(), self::TEAM, $who->id, $accounts, in_array( 'bsc_chat_assign', $who->capabilities, true ), static fn(): int => self::now() );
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
		if ( self::web_on() ) {
			$accounts[] = array(
				'channel' => 'web',
				'account' => self::WEB_ACCOUNT,
			);
		}
		return new InboxReader( self::db(), self::crypto(), self::TEAM, $user, $accounts, static fn(): int => self::now() );
	}

	/**
	 * Conecta al registro de rutas el Centro de control, el equipo y las herramientas de la bandeja.
	 *
	 * Cada grupo se contiene por separado: si uno no puede construirse, los demás y las rutas iniciales siguen.
	 *
	 * @param Routes $routes Registro de rutas.
	 */
	private static function extend( Routes $routes ): void {
		$actor  = static fn( int $user ): Actor => self::actor( $user );
		$groups = array(
			'control_unavailable'   => static function () use ( $routes ): void {
				( new ControlController(
					new ControlSummary(
						self::ops(),
						// UX08: la cola se cuenta con el filtro de visibilidad de la bandeja para quien consulta.
						static fn( int $account, int $team ): ?array => self::revision_reader( self::actor( self::current_user() ) )?->attention(),
						static fn( int $account, int $team ): array => self::spend(),
						// IA32: resumen de admisión del día (alerta de tope y desglose por canal, motivo y bolsa).
						static fn(): array => self::usage_ledger()->summary( self::clock()->now()->setTimezone( new DateTimeZone( self::STORE_ZONE ) )->format( 'Y-m-d' ) ),
						// PAGO01: pagos por revisar, solo para quien configura o supervisa.
						static fn(): ?int => function_exists( 'user_can' ) && ( user_can( self::current_user(), 'bsc_chat_configure' ) || user_can( self::current_user(), 'bsc_chat_assign' ) ) ? ( new WooPaymentReviews() )->count() : null
					),
					self::ACCOUNT,
					self::TEAM,
					self::web_on() ? array_merge( self::CHANNELS, array( 'web' ) ) : self::CHANNELS,
					static fn(): string => self::$mode,
					static fn( int $user ): bool => function_exists( 'user_can' ) && user_can( $user, 'bsc_chat_configure' )
				) )->bind( $routes );
			},
			'team_unavailable'      => static function () use ( $routes, $actor ): void {
				( new TeamController( self::auto_assign(), $actor, self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
			'notify_unavailable'    => static function () use ( $routes ): void {
				self::notify_controller()->bind( $routes );
			},
			'knowledge_unavailable' => static function () use ( $routes, $actor ): void {
				( new KnowledgeController( self::knowledge_read(), self::knowledge_write(), $actor, self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
			'autonomy_unavailable'  => static function () use ( $routes, $actor ): void {
				( new AutonomyController(
					self::autonomy_policy(),
					self::autonomy_store(),
					self::clock(),
					static fn( int $limit ): array => self::autonomy_store()->ledger( $limit, static fn( int $id ): ?string => self::user_name( $id ) ),
					static fn( string $intent, string $channel, int $limit ): array => self::autonomy_store()->examples( $intent, $channel, $limit ),
					array_merge( self::CHANNELS, array( 'web' ) ),
					array(
						'min_sample'   => self::AUTONOMY['min_sample'],
						'min_rate'     => self::AUTONOMY['min_rate'],
						'window_days'  => self::AUTONOMY['window_days'],
						'sample_every' => self::AUTONOMY['sample_every'],
					),
					$actor,
					self::ACCOUNT,
					self::TEAM,
					self::CHANNEL
				) )->bind( $routes );
			},
			'playbook_unavailable'  => static function () use ( $routes, $actor ): void {
				self::bind_playbook( $routes, $actor );
			},
			'providers_unavailable' => static function () use ( $routes ): void {
				self::providers_controller()->bind( $routes );
			},
			'tools_unavailable'     => static function () use ( $routes, $actor ): void {
				( new InboxToolsController(
					self::quick_replies(),
					self::snoozes(),
					self::tags(),
					$actor,
					static fn( array $params ): array => self::thread_scope( $params ),
					self::ACCOUNT,
					self::TEAM,
					self::CHANNEL
				) )->bind( $routes );
			},
			// OPS04: las rutas que existían como descriptor o controlador y nadie enlazaba. Cada grupo se contiene por separado.
			'extension_unavailable' => static function () use ( $routes, $actor ): void {
				( new ExtensionsController( self::extension_actions(), $actor, self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
			'followups_unavailable' => static function () use ( $routes ): void {
				$store = self::followup_store();
				( new FollowupsController( new OutreachQueries( $store ), new CancelFollowup( $store ), new UpdateRules( $store ), self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
			'setup_unavailable'     => static function () use ( $routes ): void {
				$diagnostics = new ConnectionDiagnostics(
					self::ACCOUNT,
					static fn( string $channel ): array => 'web' === $channel ? self::web_evidence()->facts( true )
						: ( 'supervised' === self::$mode ? self::probe( $channel ) : array() ),
					self::evidence_scope( ... ),
					static fn(): ?string => Secrets::get( 'deepseek' ),
					self::web_on( ... )
				);
				( new ChannelSetupController(
					self::channel_checklist(), self::ACCOUNT, self::TEAM, self::CHANNELS, self::web_on( ... ),
					self::whatsapp_number(), $diagnostics->checks(), $diagnostics->context( ... )
				) )->bind( $routes );
			},
			'audit_unavailable'     => static function () use ( $routes, $actor ): void {
				( new AuditController( self::audit_queries(), $actor, self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
			'testbed_unavailable'   => static function () use ( $routes ): void {
				self::playground_controller()->bind( $routes );
			},
			// OPS05: campañas (MKT01 y resultados de MKT10) y automatizaciones (ADM08). Programar solo escribe en la agenda: ningún envío.
			'campaigns_unavailable' => static function () use ( $routes ): void {
				self::campaigns_controller()->bind( $routes );
			},
			'autom_unavailable'     => static function () use ( $routes ): void {
				( new AutomationsController( self::automation_queries(), self::ACCOUNT, self::TEAM, self::CHANNEL ) )->bind( $routes );
			},
		);
		foreach ( $groups as $code => $connect ) {
			try {
				$connect();
			} catch ( Throwable $error ) {
				self::contain( $code );
			}
		}
	}

	/**
	 * Acciones adicionales con contrato explícito (OPS06).
	 *
	 * Sin adaptadores ni libro durable todas quedan en «Atención manual»: la pantalla las lista, ninguna escribe. La función
	 * se enciende con `BSC_CHAT_EXTENSIONS` (apagada por defecto) y exige un secreto de firma derivado de la clave de cifrado.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function extension_actions(): ExtensionActions {
		$actions = self::once(
			'extension_actions',
			static function (): ExtensionActions {
				$invalid = array();
				return new ExtensionActions(
					array(),
					null,
					static function (): string {
						$key = (string) Secrets::get( 'encryption' );
						return strlen( $key ) < 32 ? '' : hash_hmac( 'sha256', 'bsc-chat-extensions', $key );
					},
					self::clock(),
					static fn(): bool => self::flag( 'BSC_CHAT_EXTENSIONS', $invalid )
				);
			}
		);
		return $actions instanceof ExtensionActions ? $actions : throw new RuntimeException( 'extensions_unavailable' );
	}

	/**
	 * Agenda de seguimientos (OUT08) para el panel: reglas, lista y cancelación.
	 *
	 * Los trabajos sin evidencia completa se bloquean. Se comprueba la identidad efectiva en cada reserva.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function followup_store(): FollowupStore {
		$store = self::once(
			'followup_store',
			static fn(): FollowupStore => new FollowupStore(
				self::db(),
				self::work(),
				self::crypto(),
				static fn( int $account, string $channel ): string => self::channel_account( $channel ) ?? 'none',
				self::followup_facts( ... ),
				static fn(): int => self::current_user(),
				self::followup_recipient()
			)
		);
		return $store instanceof FollowupStore ? $store : throw new RuntimeException( 'followups_unavailable' );
	}

	/** Releer la evidencia al vencer el trabajo. La simulación no consulta personas de la tienda. */
	private static function followup_facts( array $scope, array $job ): array {
		$now = self::clock()->now()->getTimestamp();
		$closed = array( 'evidence_complete' => false, 'expires_at' => $now );
		if ( self::ACCOUNT !== $scope['account'] || self::TEAM !== $scope['team'] || $scope['channel'] !== $job['channel'] ) {
			return $closed;
		}
		if ( 'seat_notice' === $job['purpose'] ) {
			return self::seat_job_facts( $job ) + array( 'expires_at' => $now + 60 );
		}
		if ( 'supervised' !== self::$mode || ! in_array( $job['purpose'], array( 'cart', 'replenish' ), true )
			|| ! is_int( $job['scheduled_at'] ?? null ) || ! self::postsale_on() ) {
			return $closed;
		}
		$adapter = new ContactFactsAdapter(
			self::commercial_contacts(), self::contact_origin( ... ), self::contact_channel( ... ), self::clock()
		);
		return $adapter->for_job( $scope, $job );
	}

	/** Datos efímeros de la identidad verificada. No se guardan en el trabajo. */
	private static function contact_origin( array $scope, array $job ): array {
		$thread = $job['thread_id'];
		$identity = self::seat_identity( $thread );
		if ( null === $identity || $scope['channel'] !== $identity['channel'] || $identity['account'] !== self::channel_account( $scope['channel'] )
			|| ! function_exists( 'bsc_marketing_reminder_person_key' ) ) {
			return array();
		}
		$id = self::link_threads()->recognise( $thread );
		$user = $id ? get_userdata( $id ) : null;
		if ( ! $user || empty( $user->user_email ) ) {
			return array();
		}
		$email = strtolower( trim( (string) $user->user_email ) );
		return array(
			'scope' => $scope, 'thread_id' => $thread, 'purpose' => $job['purpose'],
			'checked_at' => self::clock()->now()->getTimestamp(),
			'person' => (string) bsc_marketing_reminder_person_key( $email, $id ),
			'subject' => array( 'user_id' => $id, 'email' => $email, 'origin_at' => $job['scheduled_at'] ),
			'contact_purpose' => 'cart' === $job['purpose'] ? 'cart' : 'repurchase',
		);
	}

	/** Los datos de envío y el stock se comprueban aparte del permiso comercial. */
	private static function contact_channel( array $scope, array $job ): array {
		$thread = $job['thread_id'];
		$channel = $scope['channel'];
		$now = self::clock()->now()->getTimestamp();
		$window = self::thread_windows( array( $thread => $channel ), false )[ $thread ] ?? array();
		$open = 'text' === ( $window['can_send'] ?? '' ) && self::meta_evidence_ready( $channel );
		$paused = self::ops()->state( $scope['account'], $scope['team'], $channel )['paused'] ?? true;
		$cart = 'cart' === $job['purpose'] ? self::carts()->current( $thread ) : null;
		if ( null !== $cart && ( $cart->thread_id !== $thread || ! \BSC\Chat\Application\Outreach\RecoverCart::matches_cart( $cart, $job['id'] ) ) ) {
			return array();
		}
		$stock = null !== $cart && ! empty( $cart->lines );
		if ( $stock ) {
			$catalog = new BscCatalog();
			foreach ( $cart->lines as $line ) {
				$old = $line->offer;
				$offer = $catalog->find( $old->product_id, $old->variation_id, $old->variant_key );
				if ( null === $offer || ! self::can_fulfill( $offer, $line->quantity ) ) {
					$stock = false;
					break;
				}
			}
		}
		$linked = null !== $cart;
		if ( 'replenish' === $job['purpose'] ) {
			// El aviso de reposición vincula su artículo por la suscripción. Sin ella la evidencia queda incompleta.
			$watch     = ( new \BSC\Chat\Infrastructure\Db\RestockStore( self::db(), self::work(), self::crypto() ) )->find( $scope, $job['id'] );
			$available = \BSC\Chat\Application\Outreach\NotifyRestock::linked_stock( $watch, $job, new BscCatalog(), $now );
			$linked    = null !== $available;
			$stock     = true === $available;
		}
		// No se hereda la autorización de una plantilla de servicio para marketing fuera de ventana.
		return array(
			'scope' => $scope, 'thread_id' => $thread, 'purpose' => $job['purpose'], 'checked_at' => $now,
			'evidence_complete' => $linked, 'exclusions_checked' => true, 'stock_available' => $stock,
			'contact_available' => false === $paused, 'channel_allowed' => $open, 'template_allowed' => $open,
			'human_clear' => true, // FollowupStore vuelve a comprobar el propietario bajo bloqueo.
			'within_hours' => \BSC\Chat\Domain\Outreach\Campaign::in_window( $now ),
		);
	}

	/** Solo el equipo y la cuenta de esta instancia pueden resolver el destino. */
	private static function followup_recipient(): FollowupRecipient {
		return new FollowupRecipient(
			self::db(),
			self::crypto(),
			static fn( int $account, string $channel ): ?string => self::ACCOUNT === $account ? self::channel_account( $channel ) : null,
			static fn( array $scope ): bool => self::TEAM !== $scope['team'] || ( self::ops()->state( $scope['account'], $scope['team'], $scope['channel'] )['paused'] ?? true )
		);
	}

	/**
	 * Lista guiada de activación de canales (ADM14). Solo lee ajustes del servidor; no guarda ningún dato nuevo.
	 *
	 * Los hechos reales de conexión y aceptación corresponden a la huella vigente de cada canal.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function channel_checklist(): ChannelChecklist {
		$list = self::once(
			'channel_checklist',
			static function (): ChannelChecklist {
				$env = array(
					'whatsapp_account'  => 'BSC_CHAT_WHATSAPP_ACCOUNT',
					'instagram_account' => 'BSC_CHAT_INSTAGRAM_ACCOUNT',
					'web_enabled'       => 'BSC_CHAT_WEB_ENABLED',
				);
				return new ChannelChecklist(
					static function ( string $id ) use ( $env ): ?string {
						if ( isset( $env[ $id ] ) ) {
							return Configuration::value( $env[ $id ] );
						}
						return Secrets::get( $id );
					},
					static fn( string $id ): ?string => $env[ $id ] ?? Secrets::setting_name( $id ),
					static function ( string $channel ): array {
						if ( 'web' === $channel ) {
							return self::web_evidence()->facts( true );
						}
						$probe = self::probe( $channel );
						if ( 'supervised' !== self::$mode || ! array_key_exists( 'challenge_at', $probe ) ) {
							return array();
						}
						$facts = array(
							'webhook_verified_at' => $probe['challenge_at'],
							'last_inbound_at'     => $probe['inbound'] ? $probe['inbound_at'] : null,
							'last_outbound_at'    => $probe['outbound_at'] ?? null,
							'outbound_accepted'   => null !== ( $probe['outbound_at'] ?? null ),
						);
						if ( 'whatsapp' === $channel ) {
							$facts['templates'] = array(
								'expected' => null === Configuration::value( 'BSC_CHAT_SEAT_TEMPLATE_ID' ) ? 0 : 1,
								'approved' => count( self::meta_config()['templates'] ?? array() ),
							);
						}
						return $facts;
					}
				);
			}
		);
		return $list instanceof ChannelChecklist ? $list : throw new RuntimeException( 'channel_checklist_unavailable' );
	}

	/**
	 * Registro de auditoría (ADM13). Solo la lectura: la bóveda de exportaciones no existe, así que sus tres operaciones no se enlazan.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function audit_queries(): AuditQueries {
		$queries = self::once(
			'audit_queries',
			static function (): AuditQueries {
				$audit  = self::audit();
				$absent = static function (): never {
					throw new RuntimeException( 'vault_unavailable' );
				};
				return new AuditQueries(
					$audit,
					self::work(),
					self::retention(),
					self::clock(),
					static fn( int $team, array $filter, ?int $before, int $limit ): array => $audit->search( $team, $filter, $before, $limit ),
					array(
						'put'   => $absent,
						'take'  => $absent,
						'purge' => static fn(): int => 0,
					),
					static fn( string $data ): string => hash_hmac( 'sha256', $data, function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'bsc-chat' ),
					static function ( array $ids ): array {
						$names = array();
						foreach ( function_exists( 'get_users' ) ? get_users( array( 'include' => array_map( 'intval', $ids ) ) ) : array() as $user ) {
							$names[ (int) $user->ID ] = (string) $user->display_name;
						}
						return $names;
					}
				);
			}
		);
		return $queries instanceof AuditQueries ? $queries : throw new RuntimeException( 'audit_queries_unavailable' );
	}

	/**
	 * Campañas programables (OPS05): apagado por defecto solo el avance periódico; las rutas existen siempre.
	 *
	 * Con `BSC_CHAT_CAMPAIGNS` apagada (valor por defecto) las campañas se crean, se arman y se programan, pero nada las avanza
	 * ni las evalúa. El avance no autoriza el envío. Los trabajos comerciales sin evidencia se bloquean.
	 */
	private static function campaigns_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_CAMPAIGNS', $invalid );
	}

	/**
	 * Sincronización programada de la analítica (OPS05): conciliación diaria de cobros y purga de vínculos vencidos.
	 *
	 * Apagada por defecto (`BSC_CHAT_ANALYTICS`). Apagada, ningún barrido escribe en las tablas `bsc_bi_*`; los reportes siguen
	 * respondiendo con lo que haya. No llama a Meta ni a Google: el lector de gasto de anuncios y GA4 necesitan cuentas reales.
	 */
	private static function analytics_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_ANALYTICS', $invalid );
	}

	/**
	 * Almacén de la analítica (seis tablas `bsc_bi_*`).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function analytics_store(): MySqlAnalyticsStore {
		$store = self::once( 'analytics_store', static fn(): MySqlAnalyticsStore => new MySqlAnalyticsStore( self::db() ) );
		return $store instanceof MySqlAnalyticsStore ? $store : throw new RuntimeException( 'analytics_unavailable' );
	}

	/**
	 * Controlador de reportes (BI10): consulta con `bsc_chat_monitor` y exportación CSV agregada con `bsc_chat_configure`.
	 *
	 * El acceso se comprueba por canal con la política del equipo. La constancia de una exportación es un cambio de auditoría sin
	 * contenido (`report_export`, el tipo como motivo); si no se puede guardar, no hay archivo. Sin cuentas publicitarias
	 * conectadas, ningún toque se atribuye a un anuncio.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function reports_controller(): ReportsController {
		$controller = self::once(
			'reports_controller',
			static function (): ReportsController {
				$store  = self::analytics_store();
				$reader = new TouchReader( $store );
				$policy = new AttributionPolicy( array() );
				$assign = new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
				$team   = self::policy();
				return new ReportsController(
					new BuildReport( $store, $assign ),
					self::clock(),
					static fn( int $user, string $capability, string $channel ): bool => $team->allows( $user, $capability, self::ACCOUNT, self::TEAM, $channel, null ),
					static function ( int $user, string $kind, array $filters, int $rows ): void {
						self::work()->run_or_join(
							static fn() => self::audit()->append( new Change( self::TEAM, 'report_export', 1, self::clock()->now(), null, null, $user > 0 ? $user : null, 'export_' . $kind ) )
						);
					},
					self::ACCOUNT,
					self::TEAM
				);
			}
		);
		return $controller instanceof ReportsController ? $controller : throw new RuntimeException( 'reports_unavailable' );
	}

	/**
	 * Demanda perdida y objeciones (NEG09): lectores sobre los reportes de productos y de guiones.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function demand_controller(): DemandController {
		$controller = self::once(
			'demand_controller',
			static function (): DemandController {
				$store  = self::analytics_store();
				$reader = new TouchReader( $store );
				$policy = new AttributionPolicy( array() );
				$assign = new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
				$build  = new BuildReport( $store, $assign );
				$exp    = new ExperimentReport( $store );
				$team   = self::policy();
				return new DemandController(
					new LostDemand( static fn( string $from, string $until, array $channels, string $now ): array => $build->build( 'products', $from, $until, $channels, $now ) ),
					new ObjectionReport( static fn( string $from, string $until, string $now ): array => $exp->build( $from, $until, $now ) ),
					self::clock(),
					static fn( int $user, string $capability, string $channel ): bool => $team->allows( $user, $capability, self::ACCOUNT, self::TEAM, $channel, null ),
					self::ACCOUNT,
					self::TEAM
				);
			}
		);
		return $controller instanceof DemandController ? $controller : throw new RuntimeException( 'demand_unavailable' );
	}
	/**
	 * Fuentes de la tienda para campañas: compradoras, cupones por vencer y compras de una audiencia.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function campaign_sources(): CampaignSources {
		$sources = self::once( 'campaign_sources', static fn(): CampaignSources => new CampaignSources( self::db() ) );
		return $sources instanceof CampaignSources ? $sources : throw new RuntimeException( 'campaign_sources_unavailable' );
	}

	/**
	 * Campañas y audiencias congeladas (MKT01).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function campaign_store(): CampaignStore {
		$store = self::once(
			'campaign_store',
			static fn(): CampaignStore => new CampaignStore(
				self::db(),
				self::work(),
				self::crypto(),
				static fn( int $account, string $channel ): string => self::channel_account( $channel ) ?? 'none'
			)
		);
		return $store instanceof CampaignStore ? $store : throw new RuntimeException( 'campaign_store_unavailable' );
	}

	/**
	 * Programación de campañas: un trabajo por persona en la agenda de seguimientos, que decide con la política de contacto.
	 *
	 * Sin presupuesto, costo, tope de personas y plantilla aprobada no se programa nada. El grupo de control sale de
	 * `BSC_CHAT_CAMPAIGN_CONTROL_BP` (cero si no se define).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function campaign_planner(): ScheduleCampaign {
		$planner = self::once(
			'campaign_planner',
			static function (): ScheduleCampaign {
				$followups = self::followup_store();
				$points    = self::campaign_control_points();
				return new ScheduleCampaign(
					self::campaign_store(),
					$followups,
					new ScheduleFollowup( $followups, self::clock(), new ContactPolicy( 1 ), true ),
					self::clock(),
					static fn( int $since, ?int $product, ?int $category ): array => self::campaign_sources()->buyers( $since, $product, $category ),
					null === $points || 0 === $points ? null : new ControlGroup( self::campaign_control_secret(), $points ),
					self::campaign_approval( ... ),
					self::campaign_contact_cap( ... )
				);
			}
		);
		return $planner instanceof ScheduleCampaign ? $planner : throw new RuntimeException( 'campaign_planner_unavailable' );
	}

	/** Secreto del reparto de control, derivado de la clave de cifrado de la instalación. */
	private static function campaign_control_secret(): string {
		$key = (string) Secrets::get( 'encryption' );
		return hash_hmac( 'sha256', 'bsc-chat-campaign-control', '' === $key ? 'no-key' : $key );
	}

	/** Puntos base del grupo de control: 0 sin configurar, null si el valor no vale (y entonces no se programa). */
	private static function campaign_control_points(): ?int {
		$value = Configuration::value( 'BSC_CHAT_CAMPAIGN_CONTROL_BP' );
		if ( null === $value ) {
			return 0;
		}
		return 1 === preg_match( '/^[0-9]{1,4}$/D', $value ) && (int) $value <= ControlGroup::MAX_BASIS_POINTS ? (int) $value : null;
	}

	/** Presupuesto, costo por mensaje y tope de personas. Son decisiones del negocio: sin valor, se bloquea. */
	private static function campaign_limits(): CampaignLimits {
		return CampaignLimits::from_strings(
			Configuration::value( 'BSC_CHAT_CAMPAIGN_BUDGET_COP' ),
			Configuration::value( 'BSC_CHAT_CAMPAIGN_UNIT_COST_COP' ),
			Configuration::value( 'BSC_CHAT_CAMPAIGN_MAX_RECIPIENTS' )
		);
	}

	/**
	 * Aprobación de una campaña: control válido, límites y plantilla aprobada con el mismo texto. Nada escribe todavía el registro
	 * de plantillas (`bsc_chat_template_registry`), así que en una instalación real la respuesta es `template_missing`.
	 *
	 * @param array<string,mixed>                $scope Ámbito.
	 * @param \BSC\Chat\Domain\Outreach\Campaign $campaign Campaña.
	 * @param int                                $recipients Personas que recibirían.
	 */
	private static function campaign_approval( array $scope, \BSC\Chat\Domain\Outreach\Campaign $campaign, int $recipients ): string {
		if ( null === self::campaign_control_points() ) {
			return 'control_invalid';
		}
		$reason = self::campaign_limits()->reason( $recipients );
		if ( '' !== $reason ) {
			return $reason;
		}
		$rows = get_option( 'bsc_chat_template_registry', array() );
		$gate = ( new TemplateRegistry( is_array( $rows ) ? $rows : array() ) )->gate_campaign( $campaign->id, $campaign->body );
		return match ( $gate['code'] ) {
			'ok'               => '',
			'no_template'      => 'template_missing',
			'template_changed' => 'template_changed',
			default            => 'template_not_approved',
		};
	}

	/**
	 * Tope de contacto compartido con los correos del tema: la puerta de contacto (AUT-01) y la reserva única de contacto.
	 *
	 * @param array<string,mixed> $member Persona de la audiencia.
	 * @return string '', `weekly_limit` o `cap_unknown` si no se puede leer.
	 */
	private static function campaign_contact_cap( array $member ): string {
		$user = (int) ( $member['customer_id'] ?? 0 );
		if ( $user < 1 || ! function_exists( 'bsc_contact_gate_person' ) || ! function_exists( 'bsc_contact_gate_state' ) || ! function_exists( 'bsc_marketing_reminder_person_key' ) ) {
			return 'cap_unknown';
		}
		$data  = get_userdata( $user );
		$email = is_object( $data ) ? (string) $data->user_email : '';
		if ( '' === $email ) {
			return 'cap_unknown';
		}
		$person = bsc_contact_gate_person(
			array(
				'user_id' => $user,
				'email'   => $email,
			)
		);
		$since  = self::clock()->now()->getTimestamp() - 7 * 86400;
		foreach ( bsc_contact_gate_state( $person )['recent'] as $at ) {
			if ( (int) $at > $since ) {
				return 'weekly_limit';
			}
		}
		$keys = array_values( array_unique( array( bsc_marketing_reminder_person_key( $email, $user ), bsc_marketing_reminder_person_key( $email, 0 ) ) ) );
		return ( new ContactReservations( self::db() ) )->recent( $keys, hash( 'sha256', 'campaign|sin-reserva-propia' ), 7 ) ? 'weekly_limit' : '';
	}

	/**
	 * Depósito local de las pruebas de envío: guarda los diez últimos textos y no contacta a nadie.
	 *
	 * @param array<string,mixed> $scope Ámbito.
	 * @param string              $text Texto de la campaña.
	 */
	private static function campaign_test_sink( array $scope, string $text ): bool {
		$rows   = get_option( 'bsc_chat_campaign_test_sink', array() );
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array(
			'id'   => bin2hex( random_bytes( 8 ) ),
			'at'   => self::clock()->now()->getTimestamp(),
			'team' => (int) $scope['team'],
			'body' => $text,
		);
		return true === update_option( 'bsc_chat_campaign_test_sink', array_slice( $rows, -10 ), false );
	}

	/**
	 * Controlador de campañas con sus resultados.
	 *
	 * Los resultados comparan contra el control guardado al programar; sin él no se calcula ningún aumento.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function campaigns_controller(): CampaignsController {
		$store   = self::campaign_store();
		$outcome = new CampaignOutcome(
			$store,
			new CampaignResults(),
			new ControlGroup( self::campaign_control_secret(), 0 ),
			self::clock(),
			static fn( array $customers, int $start, int $end ): array => self::campaign_sources()->purchases( $customers, $start, $end )
		);
		return new CampaignsController(
			$store,
			new BuildAudience(
				$store,
				self::clock(),
				static fn( int $since, ?int $product, ?int $category ): array => self::campaign_sources()->buyers( $since, $product, $category ),
				static fn( int $days ): array => self::campaign_sources()->expiring( $days )
			),
			self::campaign_planner(),
			self::clock(),
			self::ACCOUNT,
			self::TEAM,
			static fn( array $scope, string $campaign_id ): array => $outcome->handle( $scope, $campaign_id ),
			self::campaign_limits(),
			self::campaign_test_sink( ... )
		);
	}

	/**
	 * Avanza las campañas programadas del equipo. Un error en una no detiene a las demás.
	 *
	 * @throws RuntimeException Si no se pueden listar.
	 */
	private static function advance_campaigns(): void {
		$scope = array(
			'account' => self::ACCOUNT,
			'team'    => self::TEAM,
			'channel' => 'whatsapp',
		);
		self::campaign_planner()->sweep(
			$scope,
			static function (): void {
				self::contain( 'campaigns_advance_unavailable' );
			}
		);
	}

	/**
	 * Ajustes y consultas de las automatizaciones de seguimiento (ADM08). Todas arrancan apagadas.
	 *
	 * Sin registro de plantillas de Meta, ninguna se puede encender en WhatsApp (`template_not_found`). Apagar una cancela lo
	 * agendado solo si su propósito es exclusivo (`cart`, `payment`, `review`, `shipping`); los siete con propósito `replenish` lo
	 * comparten con las campañas y no cancelan nada: los disparadores todavía no leen el interruptor, así que no hay trabajos suyos.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function automation_queries(): AutomationQueries {
		$queries = self::once(
			'automation_queries',
			static function (): AutomationQueries {
				$followups = self::followup_store();
				$settings  = new AutomationSettings( self::db(), self::work(), static fn(): int => self::current_user() );
				return new AutomationQueries(
					$followups,
					static fn( array $scope ): array => $settings->read( $scope ),
					static fn( array $scope, array $state ) => $settings->save( $scope, $state ),
					static fn( array $scope, string $name ): ?string => null,
					static function ( array $scope, string $key ) use ( $followups ): int {
						$purpose = AutomationQueries::CATALOG[ $key ]['purpose'] ?? '';
						return in_array( $purpose, array( 'cart', 'payment', 'review', 'shipping' ), true ) ? AutomationQueries::cancel_pending( $followups, $scope, $purpose ) : 0;
					}
				);
			}
		);
		return $queries instanceof AutomationQueries ? $queries : throw new RuntimeException( 'automations_unavailable' );
	}

	/**
	 * Retira los vínculos personales de una identidad en la analítica y en las campañas (OPS05). Corre dentro de la transacción del
	 * borrado de privacidad: si falla, el borrado entero se revierte.
	 *
	 * @param string $identity_id Identidad borrada.
	 * @param array  $thread_ids Sus hilos.
	 * @phpstan-param list<string> $thread_ids
	 * @throws RuntimeException Si no se puede cortar algún vínculo.
	 */
	private static function unlink_identity( string $identity_id, array $thread_ids ): void {
		foreach ( $thread_ids as $thread_id ) {
			self::forget_budget( $thread_id );
		}
		( new EraseSubject( new AnalyticsErasureStore( self::db() ), self::analytics_store() ) )->unlink( $thread_ids );
		self::campaign_store()->release_identity( $identity_id, self::now() );
	}

	/**
	 * Conciliación diaria de cobros y purga de lo vencido, sobre las tablas `bsc_bi_*`.
	 *
	 * Reprocesa los últimos dos días (idempotente: repetirlo escribe filas idénticas) y borra vínculos y señales vencidos a 90 días.
	 * No toca cobros ni gasto de anuncios al purgar y no hace ninguna llamada de red.
	 *
	 * @throws Throwable Lo que lance la conciliación, para que el reclamo diario se libere y se reintente.
	 */
	private static function sync_analytics(): void {
		$store  = self::analytics_store();
		$reader = new WooOrderReader();
		$now    = self::clock()->now()->setTimezone( new DateTimeZone( 'UTC' ) );
		$stamp  = static fn( DateTimeImmutable $at ): string => $at->format( 'Y-m-d H:i:s.u' );
		$report = ( new ReconcilePayments( $store, $reader->paid_page( ... ), $reader->refunded_page( ... ) ) )->reconcile( $stamp( $now->modify( '-2 days' ) ), $stamp( $now ), $stamp( $now ) );
		try {
			self::reconcile_order()->observe( $report );
		} catch ( Throwable $error ) {
			self::contain( 'payment_reviews_unavailable' );
		}
		( new EraseSubject( new AnalyticsErasureStore( self::db() ), $store ) )->purge( $stamp( $now ) );
	}
	/**
	 * Campo de pruebas con explicación (ADM06): estado, turno simulado y guardado de casos.
	 *
	 * El turno exige `simulation` y usa el redactor y el clasificador simulados, sin hilo, sin cola y con la reserva de uso en memoria.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function playground_controller(): PlaygroundController {
		$key     = self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL;
		$corpus  = new CorpusCases( self::db() );
		$state   = static function () use ( $key, $corpus ): array {
			$personality = array(
				'published' => null,
				'draft'     => null,
			);
			foreach ( (array) ( self::config()->versions( $key, null, 50 )['items'] ?? array() ) as $item ) {
				$slot = 'active' === ( $item['status'] ?? '' ) ? 'published' : ( 'draft' === ( $item['status'] ?? '' ) ? 'draft' : null );
				if ( null !== $slot && null === $personality[ $slot ] ) {
					$personality[ $slot ] = array( 'version' => (int) $item['version'] );
				}
			}
			$guides = array(
				'published' => 0,
				'draft'     => 0,
			);
			foreach ( self::playbook_store()->overview( self::TEAM ) as $row ) {
				$guides['published'] += null === $row['live'] ? 0 : 1;
				$guides['draft']     += null === $row['draft'] ? 0 : 1;
			}
			$fixture = dirname( __DIR__ ) . '/tests/fixtures/corpus/casos.json';
			$cases   = is_file( $fixture ) ? json_decode( (string) file_get_contents( $fixture ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo empaquetado local.
			return array(
				'simulate' => 'simulation' === self::$mode,
				'editions' => array(
					'personality' => $personality,
					'guides'      => array(
						'published' => $guides['published'] > 0 ? array( 'items' => $guides['published'] ) : null,
						'draft'     => $guides['draft'] > 0 ? array( 'items' => $guides['draft'] ) : null,
					),
				),
				'corpus'   => array( 'total' => $corpus->total( self::TEAM ) + ( is_array( $cases ) ? count( $cases['cases'] ?? $cases ) : 0 ) ),
			);
		};
		$turn    = static function ( array $body ) use ( $state ): array {
			return self::play_turn( $state )->run( (string) ( $body['text'] ?? '' ), (string) ( $body['channel'] ?? '' ), (string) ( $body['personality'] ?? '' ), (string) ( $body['guides'] ?? '' ) );
		};
		$save    = static function ( int $user, array $body ) use ( $corpus, $state ): array {
			$case    = ExplainTurn::to_case( (string) ( $body['text'] ?? '' ), (string) ( $body['channel'] ?? '' ), (string) ( $body['category'] ?? '' ), (string) ( $body['expect_route'] ?? '' ), true === ( $body['critical'] ?? null ), new HistoryContext() );
			$created = $corpus->add( self::TEAM, $case, $user, self::now() );
			return array(
				'id'      => $case['id'],
				'created' => $created,
				'total'   => (int) $state()['corpus']['total'],
			);
		};
		return new PlaygroundController( $state, $turn, $save, static fn(): bool => 'simulation' === self::$mode, self::ACCOUNT, self::TEAM, self::CHANNEL );
	}

	/**
	 * Un turno de prueba con las piezas del flujo real y el asistente simulado.
	 *
	 * @param Closure $state Estado del campo de pruebas, para validar la edición pedida.
	 * @throws RuntimeException Si el módulo no está en simulación.
	 */
	private static function play_turn( Closure $state ): PlayTurn {
		if ( 'simulation' !== self::$mode ) {
			throw new RuntimeException( 'playground_needs_simulation' );
		}
		$copy  = self::copy();
		$sim   = new SimulatedAssistant();
		$rules = new LocalRules();
		$ctx   = new HistoryContext();
		$store = self::playbook_store();
		return new PlayTurn(
			$ctx,
			static fn( SafeContext $context ): ?Intent => $rules->classify( $context ),
			$sim,
			$sim,
			new EscapeHatch( self::chat(), self::work(), self::clock(), $copy, static fn( Conversation $thread ): ?array => null, static fn(): ?BusinessHours => null, static function ( Conversation $thread ): void {}, static function ( Conversation $thread ): void {} ),
			self::autonomy_policy(),
			static fn( ExplainTurn $explain ): ComposeReply => self::simulated_compose( $sim, $copy, $explain ),
			static function ( Intent $intent, SafeContext $context ) use ( $copy ): ?string {
				$key = match ( $intent ) {
					Intent::Greet   => 'greeting',
					Intent::Other   => 'scope',
					Intent::Explore => 'explore',
					Intent::Pause   => 'pause',
					Intent::Decline => 'decline-offer',
					Intent::Buy     => 'buy',
					default         => null,
				};
				return null === $key ? null : $copy->render( $key );
			},
			static function ( Intent $intent, string $personality, string $guides ) use ( $store ): ?Closure {
				$style = static function () use ( $personality ): string {
					$wanted = 'draft' === $personality ? 'draft' : 'active';
					foreach ( (array) ( self::config()->versions( self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL, null, 50 )['items'] ?? array() ) as $item ) {
						$status = $item['status'] ?? '';
						if ( $status === $wanted && is_array( $item['personality'] ?? null ) ) {
							return ComposeReply::style_from( $item['personality'] );
						}
					}
					return '';
				};
				$live  = static function ( string $name ) use ( $store, $guides ): ?Playbook {
					if ( 'draft' === $guides ) {
						$draft = $store->draft( self::TEAM, $name );
						return is_array( $draft ) ? $draft['playbook'] : null;
					}
					return $store->published( self::TEAM, $name );
				};
				return ( new ApplyPlaybook( $live ) )->guidance( $intent, $style );
			},
			static function ( string $personality, string $guides ) use ( $state ): array {
				$editions = $state()['editions'];
				$out      = array();
				foreach ( array(
					'personality' => $personality,
					'guides'      => $guides,
				) as $name => $edition ) {
					$found = $editions[ $name ][ 'published' === $edition ? 'published' : 'draft' ] ?? null;
					if ( null === $found && 'draft' === $edition ) {
						throw new OperationRejected( 'edition_unavailable' );
					}
					$out[ $name ] = array(
						'edition' => $edition,
						'version' => is_array( $found ) && isset( $found['version'] ) ? (int) $found['version'] : null,
					);
				}
				return $out;
			}
		);
	}

	/** Rutas de las claves de proveedores (ADM20) con el ámbito de configuración. */
	private static function providers_controller(): ProviderKeysController {
		return new ProviderKeysController( self::provider_keys(), self::ACCOUNT, self::TEAM, self::CHANNEL );
	}

	/**
	 * Claves de proveedores: el archivo de entorno de `Secrets` y la auditoría del módulo, sin el valor en ninguna.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function provider_keys(): ProviderKeys {
		$keys = self::once(
			'provider_keys',
			static fn(): ProviderKeys => new ProviderKeys(
				static fn( string $id ): array => Secrets::status( $id ),
				static fn(): array => Secrets::location(),
				static fn( string $id, ?string $value, bool $create_only, ?Closure $before ): bool => Secrets::store( $id, $value, $create_only, $before, self::clock()->now() ),
				static fn( int $actor, string $reason ) => self::audit()->append( new Change( self::TEAM, 'provider_key', 1, self::clock()->now(), null, null, $actor, $reason ) ),
				null,
				static fn(): array => self::key_install(),
				static function ( string $key ): void {
					if ( function_exists( 'update_option' ) ) {
						update_option( self::KEY_WITNESS, Secrets::witness( $key ), false );
					}
				}
			)
		);
		return $keys instanceof ProviderKeys ? $keys : throw new RuntimeException( 'provider_keys_unavailable' );
	}

	/**
	 * Persona autenticada con las capacidades del módulo que tiene hoy.
	 *
	 * @param int $user Usuario.
	 */
	private static function actor( int $user ): Actor {
		return new Actor(
			$user,
			self::TEAM,
			array_values( array_filter( Capabilities::ALL, static fn( string $capability ): bool => function_exists( 'user_can' ) && user_can( $user, $capability ) ) )
		);
	}

	/** Política de acceso por equipo y canal, compartida por las rutas y las herramientas. */
	private static function policy(): TeamPolicy {
		$policy = self::once(
			'policy',
			static fn(): TeamPolicy => TeamPolicy::wordpress(
				static fn( int $user, int $account, int $team, string $channel ): bool => self::member( $user, $account, $team, $channel )
			)
		);
		return $policy instanceof TeamPolicy ? $policy : throw new RuntimeException( 'policy_unavailable' );
	}

	/** Instante actual en UTC, o el del reloj sustituto en simulación. */
	private static function instant(): DateTimeImmutable {
		$override = self::$overrides['clock'] ?? null;
		return $override instanceof Clock ? $override->now() : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/** Segundos Unix del reloj del módulo. */
	private static function now(): int {
		return self::clock()->now()->getTimestamp();
	}

	/** Horarios, ajustes y esperas del equipo. */
	private static function team_store(): TeamStore {
		$store = self::once( 'team_store', static fn(): TeamStore => new TeamStore( self::db() ) );
		return $store instanceof TeamStore ? $store : throw new RuntimeException( 'team_store_unavailable' );
	}

	/** Respuestas rápidas, etiquetas, filtros, pospuestos y cola de atención. */
	private static function tools(): InboxToolsStore {
		$store = self::once( 'tools', static fn(): InboxToolsStore => new InboxToolsStore( self::db() ) );
		return $store instanceof InboxToolsStore ? $store : throw new RuntimeException( 'tools_unavailable' );
	}

	/**
	 * Borra los dispositivos de aviso de las cuentas de WordPress que ya no existen (mantenimiento periódico).
	 *
	 * @return int Dispositivos borrados.
	 */
	public static function forget_removed_accounts(): int {
		if ( ! function_exists( 'get_userdata' ) ) {
			return 0;
		}
		$store   = self::notify_store();
		$removed = 0;
		foreach ( $store->subscribers() as $user ) {
			if ( false === get_userdata( $user ) ) {
				$removed += $store->delete_user( $user );
			}
		}
		return $removed;
	}

	/**
	 * Borra los dispositivos de una persona que ya no puede usar el chat (CNX06). Un fallo queda para el mantenimiento.
	 *
	 * Antes de la asignación inicial del equipo (OPS10) solo cuenta la pérdida del permiso: la falta de equipo no es una baja.
	 *
	 * @param int $user Persona.
	 * @return int Dispositivos borrados.
	 */
	public static function forget_if_revoked( int $user ): int {
		try {
			$keeps = TeamMembership::pending()
				? function_exists( 'user_can' ) && user_can( $user, 'bsc_chat_read' )
				: self::member( $user, self::ACCOUNT, self::TEAM, self::CHANNEL );
			return $keeps ? 0 : self::notify_store()->delete_user( $user );
		} catch ( Throwable ) {
			self::contain( 'notify_unavailable' );
			return 0;
		}
	}

	/**
	 * Cambio de rol. Una cuenta recién creada no tiene roles anteriores ni dispositivos que borrar.
	 *
	 * @param int          $user Persona.
	 * @param string       $role Rol nuevo.
	 * @param list<string> $old_roles Roles anteriores.
	 */
	public static function forget_after_role_change( int $user, string $role = '', array $old_roles = array() ): void {
		if ( array() !== $old_roles ) {
			self::forget_if_revoked( $user );
		}
	}

	/**
	 * Repaso periódico de los dispositivos de quien perdió el permiso o salió del equipo por otra vía.
	 *
	 * No corre hasta completar la asignación inicial del equipo: antes nadie figura en él y se borrarían todos.
	 *
	 * @return int Dispositivos borrados.
	 */
	public static function forget_revoked_accounts(): int {
		if ( ! function_exists( 'user_can' ) || TeamMembership::pending() ) {
			return 0;
		}
		$removed = 0;
		foreach ( self::notify_store()->subscribers() as $user ) {
			$removed += self::forget_if_revoked( $user );
		}
		return $removed;
	}

	/** Preferencias, suscripciones y reclamos de los avisos. */
	private static function notify_store(): NotifyStore {
		$store = self::once( 'notify_store', static fn(): NotifyStore => new NotifyStore( self::db(), self::encryption() ) );
		return $store instanceof NotifyStore ? $store : throw new RuntimeException( 'notify_store_unavailable' );
	}

	/** Reparto de esperas entre quienes están en turno. */
	private static function auto_assign(): AutoAssign {
		$assign = self::once(
			'auto_assign',
			static function (): AutoAssign {
				$team = self::team_store();
				return new AutoAssign(
					self::clock(),
					self::chat(),
					self::work(),
					$team->shifts( ... ),
					$team->settings( ... ),
					// Un chat pospuesto no se reparte ni avisa: se excluye en SQL, así no ocupa el límite de la cola.
					static fn( int $id, int $limit ): array => self::tools()->waiting( $id, $limit, self::now() ),
					$team->loads( ... ),
					static fn( int $agent, int $id, string $channel ): bool => self::eligible( $agent, $id, $channel ),
					$team->record_alert( ... ),
					static function ( int $id, string $thread, int $waited ): void {
						self::alert_supervisors( $id, $thread );
					},
					$team->save_shift( ... ),
					$team->save_settings( ... ),
					static fn( int $id ): array => self::people(),
					static fn( DateTimeImmutable $at ): bool => self::holiday( $at ),
					static fn( DateTimeImmutable $at ): bool => self::closed_day( $at )
				);
			}
		);
		return $assign instanceof AutoAssign ? $assign : throw new RuntimeException( 'auto_assign_unavailable' );
	}

	/**
	 * Personas del equipo que pueden recibir chats: leen y responden.
	 *
	 * @return list<array{user_id:int,name:string}>
	 */
	private static function people(): array {
		if ( ! function_exists( 'get_users' ) || ! function_exists( 'user_can' ) ) {
			return array();
		}
		$result = array();
		foreach ( get_users( array( 'capability' => 'bsc_chat_reply' ) ) as $user ) {
			if ( self::member( (int) $user->ID, self::ACCOUNT, self::TEAM, self::CHANNEL ) ) {
				$result[] = array(
					'user_id' => (int) $user->ID,
					'name'    => (string) $user->display_name,
				);
			}
		}
		return $result;
	}

	/**
	 * Personas del equipo con una capacidad.
	 *
	 * @param string       $capability Capacidad del módulo.
	 * @param list<string> $channels Canales: basta con atender uno. Quien no pertenece al equipo del canal del chat no recibe el aviso.
	 * @return list<int>
	 */
	private static function holders( string $capability, array $channels ): array {
		if ( ! function_exists( 'get_users' ) ) {
			return array();
		}
		$result = array();
		foreach ( get_users( array( 'capability' => $capability ) ) as $user ) {
			foreach ( $channels as $channel ) {
				if ( self::member( (int) $user->ID, self::ACCOUNT, self::TEAM, $channel ) ) {
					$result[] = (int) $user->ID;
					break;
				}
			}
		}
		return $result;
	}

	/**
	 * Si la persona atiende el canal: puede leer y responder. No exige la sesión activa de quien consulta.
	 *
	 * @param int    $agent Persona.
	 * @param int    $team Equipo.
	 * @param string $channel Canal.
	 */
	private static function eligible( int $agent, int $team, string $channel ): bool {
		return self::member( $agent, self::ACCOUNT, $team, $channel ) && function_exists( 'user_can' ) && user_can( $agent, 'bsc_chat_reply' );
	}

	/**
	 * Personas en turno ahora que atienden el canal.
	 *
	 * @param string $channel Canal del chat.
	 * @return list<int>
	 */
	private static function on_duty( string $channel ): array {
		$names = array_column( self::people(), 'name', 'user_id' );
		$now   = self::clock()->now();
		$ids   = array();
		if ( self::closed_day( $now ) ) {
			return $ids;
		}
		foreach ( self::team_store()->shifts( self::TEAM ) as $shift ) {
			if ( isset( $names[ $shift->user_id ] ) && $shift->on_duty( $now ) && self::eligible( $shift->user_id, self::TEAM, $channel ) ) {
				$ids[] = $shift->user_id;
			}
		}
		return $ids;
	}

	/**
	 * Festivo en Colombia según el calendario versionado. Sin calendario legible, no se descuenta ningún día.
	 *
	 * @param DateTimeImmutable $at Instante.
	 */
	private static function holiday( DateTimeImmutable $at ): bool {
		try {
			$calendar = self::once( 'store_calendar', static fn(): SeasonCalendar => SeasonCalendar::from_file( dirname( __DIR__ ) . '/config/calendario-co.php' ) );
			return $calendar instanceof SeasonCalendar && $calendar->is_holiday( $at );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Día sin atención. Que la tienda cierre en festivos lo decide BSC: apagado hasta que la opción
	 * `bsc_chat_holidays_closed` valga `1`.
	 *
	 * @param DateTimeImmutable $at Instante.
	 */
	private static function closed_day( DateTimeImmutable $at ): bool {
		return function_exists( 'get_option' ) && '1' === get_option( 'bsc_chat_holidays_closed' ) && self::holiday( $at );
	}

	/**
	 * Avisos a quien está en turno cuando un chat pasa a espera.
	 *
	 * @param Closure $audience Personas por canal: (string) => list<int>.
	 */
	private static function notifier( Closure $audience ): NotifyTeam {
		return new NotifyTeam(
			static fn( int $account, int $team, string $channel ): array => $audience( $channel ),
			static fn( int $user ): array => self::notify_store()->preferences( $user ),
			static fn( string $key ): bool => self::claim( $key ),
			static function ( string $key ): void {
				self::notify_store()->release( $key );
			},
			static fn( int $user, array $payload ): bool => self::web_push()->send( $user, $payload ),
			static fn( int $user, string $subject, string $body ): bool => self::mailer()->send( $user, $subject, $body )
		);
	}

	/** Aviso de turno: solo quien está en turno. */
	private static function notify_team(): NotifyTeam {
		$team = self::once( 'notify_team', static fn(): NotifyTeam => self::notifier( static fn( string $channel ): array => self::on_duty( $channel ) ) );
		return $team instanceof NotifyTeam ? $team : throw new RuntimeException( 'notify_team_unavailable' );
	}

	/** Aviso de espera larga: supervisión, es decir, quien puede asignar. */
	private static function alert_team(): NotifyTeam {
		$team = self::once( 'alert_team', static fn(): NotifyTeam => self::notifier( static fn( string $channel ): array => self::holders( 'bsc_chat_assign', array( $channel ) ) ) );
		return $team instanceof NotifyTeam ? $team : throw new RuntimeException( 'alert_team_unavailable' );
	}

	/**
	 * Reclamo atómico de un aviso. Los del resumen diario viven más que los de un chat.
	 *
	 * @param string $key Clave del aviso.
	 */
	private static function claim( string $key ): bool {
		return self::notify_store()->claim( $key, str_starts_with( $key, 'adm12d:' ) ? self::DIGEST_TTL : self::NOTICE_TTL, self::now() );
	}

	/** Push web. Sin transporte VAPID conectado no sale ningún envío real: el aviso cae al correo. */
	private static function web_push(): WebPush {
		$push = self::once(
			'web_push',
			static fn(): WebPush => new WebPush(
				static fn( int $user ): array => self::notify_store()->endpoints( $user ),
				static function ( string $endpoint, string $json, int $ttl ): int {
					$override = self::$overrides['push'] ?? null;
					return is_callable( $override ) ? (int) $override( $endpoint, $json, $ttl ) : 0;
				},
				static function ( int $user, string $endpoint ): void {
					self::notify_store()->unsubscribe( $user, $endpoint );
				}
			)
		);
		return $push instanceof WebPush ? $push : throw new RuntimeException( 'web_push_unavailable' );
	}

	/** Correo del equipo. Solo el modo supervisado usa wp_mail; la simulación solo entrega a un sustituto de ensayo. */
	private static function mailer(): Mail {
		$mail = self::once(
			'mailer',
			static fn(): Mail => new Mail(
				static function ( int $user ): ?string {
					$data = function_exists( 'get_userdata' ) ? get_userdata( $user ) : false;
					return is_object( $data ) && isset( $data->user_email ) ? (string) $data->user_email : null;
				},
				static function ( string $to, string $subject, string $body ): bool {
					$override = self::$overrides['mail'] ?? null;
					if ( is_callable( $override ) ) {
						return true === $override( $to, $subject, $body );
					}
					return 'supervised' === self::$mode && function_exists( 'wp_mail' ) && true === wp_mail( $to, $subject, $body );
				}
			)
		);
		return $mail instanceof Mail ? $mail : throw new RuntimeException( 'mailer_unavailable' );
	}

	/** Resumen diario por correo para quien monitorea. */
	private static function daily_digest(): DailyDigest {
		$digest = self::once(
			'daily_digest',
			static fn(): DailyDigest => new DailyDigest(
				self::clock(),
				static fn( int $account, int $team ): array => self::holders( 'bsc_chat_monitor', self::CHANNELS ),
				static fn( int $user ): array => self::notify_store()->preferences( $user ),
				static fn( int $account, int $team, string $from, string $to ): array => self::digest_figures( $team, $from, $to ),
				static fn( string $key ): bool => self::claim( $key ),
				static function ( string $key ): void {
					self::notify_store()->release( $key );
				},
				static fn( int $user, string $subject, string $body ): bool => self::mailer()->send( $user, $subject, $body ),
				self::STORE_ZONE
			)
		);
		return $digest instanceof DailyDigest ? $digest : throw new RuntimeException( 'digest_unavailable' );
	}

	/**
	 * Cifras del día para el resumen. Las ventas se leen del total de cada pedido de WooCommerce originado en un chat.
	 *
	 * @param int    $team Equipo.
	 * @param string $from Inicio UTC.
	 * @param string $to Fin exclusivo UTC.
	 * @return array{chats:int,waiting_episodes:int,orders:int,sales_minor:int,currency:string,unanswered:int}
	 */
	private static function digest_figures( int $team, string $from, string $to ): array {
		$store  = self::notify_store();
		$chat   = $store->chat_figures( $team, $from, $to );
		$orders = $store->chat_orders( $from, $to );
		$sales  = 0;
		if ( function_exists( 'wc_get_order' ) ) {
			foreach ( $orders as $id ) {
				$order = wc_get_order( $id );
				if ( is_object( $order ) && method_exists( $order, 'get_total' ) ) {
					$sales += (int) round( (float) $order->get_total() * 100 );
				}
			}
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'COP';
		return array(
			'chats'            => $chat['chats'],
			'waiting_episodes' => $chat['waiting_episodes'],
			'orders'           => count( $orders ),
			'sales_minor'      => max( 0, $sales ),
			'currency'         => 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : 'COP',
			'unanswered'       => $chat['unanswered'],
		);
	}

	/** Manejador REST de las preferencias y suscripciones de avisos. */
	private static function notify_controller(): NotifyController {
		$key    = Configuration::value( 'BSC_CHAT_VAPID_PUBLIC_KEY' );
		$public = is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{20,200}$/D', $key ) ? $key : null;
		$base   = function_exists( 'get_stylesheet_directory_uri' ) ? get_stylesheet_directory_uri() : '';
		$inbox  = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=bsc-chat-inbox' ) : '';
		return new NotifyController(
			self::notify_store(),
			static fn(): int => self::now(),
			self::ACCOUNT,
			self::TEAM,
			self::CHANNEL,
			$public,
			$base . '/plugins/bsc-chat/assets/js/notify-worker.js?inbox=' . rawurlencode( $inbox )
		);
	}

	/** Respuestas rápidas y adjuntos de producto y cupón. */
	private static function quick_replies(): QuickReplies {
		$replies = self::once(
			'quick_replies',
			static function (): QuickReplies {
				$tools = self::tools();
				return new QuickReplies(
					self::clock(),
					$tools->replies( ... ),
					$tools->put_reply( ... ),
					$tools->remove_reply( ... ),
					static fn(): string => function_exists( 'wp_generate_uuid4' ) ? strtolower( wp_generate_uuid4() ) : self::uuid(),
					new BscCatalog(),
					static fn( string $code ): ?array => self::coupon( $code )
				);
			}
		);
		return $replies instanceof QuickReplies ? $replies : throw new RuntimeException( 'quick_replies_unavailable' );
	}

	/** Chats pospuestos. */
	private static function snoozes(): Snooze {
		$snooze = self::once(
			'snooze',
			static function (): Snooze {
				$tools = self::tools();
				return new Snooze( self::clock(), self::policy()->allows( ... ), $tools->thread_scope( ... ), $tools->snooze( ... ), $tools->release( ... ), $tools->hidden( ... ), $tools->due( ... ) );
			}
		);
		return $snooze instanceof Snooze ? $snooze : throw new RuntimeException( 'snooze_unavailable' );
	}

	/** Etiquetas y filtros guardados. */
	private static function tags(): Tags {
		$tags = self::once(
			'tags',
			static function (): Tags {
				$tools = self::tools();
				return new Tags(
					self::policy()->allows( ... ),
					$tools->thread_scope( ... ),
					$tools->thread_tags( ... ),
					static function ( string $thread, int $team, array $list ) use ( $tools ): void {
						// Se une a la transacción del guardia de idempotencia; fuera de ella abre la suya. El almacén no abre ninguna.
						self::work()->run_or_join(
							static function () use ( $tools, $thread, $team, $list ): bool {
								$tools->put_thread_tags( $thread, $team, $list, self::now() );
								return true;
							}
						);
					},
					$tools->tag_catalog( ... ),
					$tools->filters( ... ),
					static function ( int $team, int $user, array $list ) use ( $tools ): void {
						$tools->put_filters( $team, $user, $list, self::now() );
					}
				);
			}
		);
		return $tags instanceof Tags ? $tags : throw new RuntimeException( 'tags_unavailable' );
	}

	/**
	 * Estado de un cupón de WooCommerce por su código, o null si no existe o WooCommerce no está disponible.
	 *
	 * @param string $code Código ya validado.
	 * @return array{valid:bool,reason:?string}|null
	 */
	private static function coupon( string $code ): ?array {
		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( 'WC_Coupon' ) ) {
			return null;
		}
		$id = (int) wc_get_coupon_id_by_code( $code );
		if ( $id < 1 ) {
			return null;
		}
		$coupon  = new \WC_Coupon( $id );
		$expires = $coupon->get_date_expires();
		if ( null !== $expires && $expires->getTimestamp() < self::now() ) {
			return array(
				'valid'  => false,
				'reason' => 'expired',
			);
		}
		$limit = (int) $coupon->get_usage_limit();
		if ( $limit > 0 && (int) $coupon->get_usage_count() >= $limit ) {
			return array(
				'valid'  => false,
				'reason' => 'usage_limit',
			);
		}
		return array(
			'valid'  => true,
			'reason' => null,
		);
	}

	/**
	 * Gasto de IA del día contra su tope, leído de las reservas del módulo.
	 *
	 * El tope sale de `BSC_CHAT_AI_DAILY_CAP_MICRO` (microdólares). Sin él vale 0 y el panel no calcula porcentaje.
	 *
	 * @return array{spent_micro:int,cap_micro:int,period:string}
	 * @throws RuntimeException Si las reservas no se pueden leer.
	 */
	private static function spend(): array {
		$period = self::clock()->now()->setTimezone( new DateTimeZone( self::STORE_ZONE ) )->format( 'Y-m-d' );
		$db     = self::db();
		$rows   = $db->get_results( $db->prepare( "SELECT HEX(dedupe_key) AS k,payload_cipher FROM `{$db->prefix}bsc_chat_events` WHERE kind='ai.usage' AND occurred_at=%s", $period . ' 00:00:00' ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $db->last_error ) {
			throw new RuntimeException( 'spend_unavailable' );
		}
		$total = 0;
		foreach ( $rows as $row ) {
			$data = json_decode( self::crypto()->decrypt( (string) $row['payload_cipher'], 'ai_usage:' . strtolower( (string) $row['k'] ) ), true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data ) || ! is_int( $data['charge'] ?? null ) || $data['charge'] < 0 ) {
				throw new RuntimeException( 'spend_unavailable' );
			}
			$total += $data['charge'];
		}
		$cap = Configuration::value( 'BSC_CHAT_AI_DAILY_CAP_MICRO' );
		return array(
			'spent_micro' => $total,
			'cap_micro'   => is_string( $cap ) && 1 === preg_match( '/^[0-9]{1,15}$/D', $cap ) ? (int) $cap : 0,
			'period'      => $period,
		);
	}

	/**
	 * Anota una espera nueva para avisar al terminar la petición, nunca dentro de la transacción que la creó.
	 *
	 * @param Conversation $thread Hilo que pasó a espera.
	 */
	private static function queue_notice( Conversation $thread ): void {
		self::$notices[] = array(
			'thread' => $thread->id,
			'team'   => $thread->team_id,
		);
		self::$dirty     = true;
	}

	/** Avisa de las esperas anotadas a quien está en turno. Un fallo se contiene y no vuelve a la tienda. */
	private static function notify_waiting(): void {
		$pending     = self::$notices;
		self::$notices = array();
		$seen        = array();
		foreach ( $pending as $item ) {
			if ( isset( $seen[ $item['thread'] ] ) ) {
				continue;
			}
			$seen[ $item['thread'] ] = true;
			try {
				$db  = self::db();
				$row = $db->get_row(
					$db->prepare(
						"SELECT i.channel AS channel,t.state AS state,t.owner_id AS owner,CAST(t.waiting_since AS CHAR) AS episode FROM `{$db->prefix}bsc_chat_threads` t JOIN `{$db->prefix}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d",
						$item['thread'],
						$item['team']
					),
					ARRAY_A
				);
				// Solo se avisa de lo que sigue esperando: una transacción revertida o una toma inmediata no avisan.
				if ( ! is_array( $row ) || 'waiting' !== $row['state'] || null !== $row['owner'] || ! ( in_array( $row['channel'], self::CHANNELS, true ) || 'web' === $row['channel'] ) ) {
					continue;
				}
				// El episodio de espera entra en la clave: un chat que vuelve a esperar avisa de nuevo aunque el reclamo anterior siga vivo.
				self::notify_team()->notify( self::ACCOUNT, $item['team'], (string) $row['channel'], $item['thread'] . '@' . (string) $row['episode'], 'waiting' );
			} catch ( Throwable $error ) {
				self::contain( 'notify_unavailable' );
			}
		}
	}

	/**
	 * Avisa a supervisión de una espera larga. Si nadie recibió el aviso lanza, y AutoAssign deshace su registro para reintentar.
	 *
	 * @param int    $team Equipo.
	 * @param string $thread Hilo.
	 * @throws RuntimeException Si ningún medio entregó el aviso.
	 */
	private static function alert_supervisors( int $team, string $thread ): void {
		try {
			$db      = self::db();
			$episode = $db->get_var( $db->prepare( "SELECT CAST(waiting_since AS CHAR) FROM `{$db->prefix}bsc_chat_threads` WHERE id=%s AND team_id=%d", $thread, $team ) );
			if ( ! is_string( $episode ) || '' === $episode ) {
				throw new RuntimeException( 'alert_failed' );
			}
			$result = self::alert_team()->notify( self::ACCOUNT, $team, self::thread_channel( $thread ), 'alert:' . $thread . '@' . $episode, 'waiting' );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'alert_failed' );
		}
		// Sin supervisora disponible o con todo fallido, la espera queda pendiente y la pasada siguiente reintenta.
		if ( NotifyTeam::reached_nobody( $result ) ) {
			throw new RuntimeException( 'alert_failed' );
		}
	}

	/**
	 * Un mensaje de la clienta despierta el chat pospuesto. Si falla, el mensaje se guarda igual.
	 *
	 * @param Conversation $thread Hilo que recibió el mensaje.
	 */
	private static function wake_on_message( Conversation $thread ): void {
		try {
			self::snoozes()->on_message( $thread->id, $thread->team_id );
		} catch ( Throwable $error ) {
			self::contain( 'snooze_unavailable' );
		}
	}

	/**
	 * Trabajos periódicos, fuera de toda transacción exterior: cada reclamo del reparto abre la suya.
	 *
	 * Corren dentro del barrido de un minuto: despertar pospuestos, repartir esperas, resumen diario y purga de reclamos.
	 * Cada paso se contiene por separado.
	 */
	private static function periodic(): void {
		try {
			self::schema_guard();
		} catch ( Throwable $error ) {
			return;
		}
		$steps = array(
			'wake_unavailable'   => static function (): void {
				self::snoozes()->wake_due( self::TEAM, InboxToolsStore::WAKE_LIMIT );
			},
			'assign_unavailable' => static function (): void {
				self::auto_assign()->distribute( self::TEAM );
			},
			'digest_unavailable' => static function (): void {
				self::send_digest();
			},
			'purge_unavailable'  => static function (): void {
				self::notify_store()->purge( self::now() );
				// SEC05: las suscripciones push anteriores al sobre cifrado se protegen poco a poco.
				self::notify_store()->protect_legacy();
				// SEC05: los dispositivos de una cuenta que ya no existe se borran.
				self::forget_removed_accounts();
				// CNX06: y los de quien perdió el permiso o dejó el equipo.
				self::forget_revoked_accounts();
			},
			'sales_unavailable'  => static function (): void {
				// Carritos con un intento de pedido vencido y sin pedido vuelven a cotizado (SALE04). Solo con el interruptor encendido.
				if ( self::checkout_link_on() ) {
					self::bind_order()->recover_stale();
				}
			},
			'quota_purge_unavailable' => static function (): void {
				// IA32: contadores de admisión vencidos, por lotes acotados.
				self::usage_ledger()->purge( self::clock()->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ), 500 );
			},
			'retention_unavailable' => static function (): void {
				// Retención de la posventa (CON04): solicitudes de dirección vencidas e intentos de canje viejos. No depende de la bandera.
				self::change_address()->purge();
				self::link_threads()->purge();
				self::wa_identity_store()->purge();
			},
			'cod_unavailable'    => static function (): void {
				// Confirmación de contraentrega (NEG04/PAGO02): preguntar a quien falta y pasar a revisión lo vencido.
				if ( self::cod_on() ) {
					self::confirm_cod()->sweep( 50 );
					// Reposición que falló al cancelar: reintento acotado e idempotente sobre reservas `held` de presupuestos cancelados.
					self::cod_store()->release_cancelled( 50 );
					self::$dirty = true;
				}
			},
			'paid_unavailable'   => static function (): void {
				// Red de los avisos de pago que `bsc_wompi_payment_verified` no pudo completar (SALE05).
				if ( self::postsale_on() ) {
					self::on_paid()->sweep( 50 );
					self::$dirty = true;
				}
			},
			'tracking_unavailable' => static function (): void {
				// Guías guardadas cuyo aviso no salió (POS01).
				if ( self::postsale_on() ) {
					self::on_tracking()->sweep();
					self::$dirty = true;
				}
			},
			'delivery_unavailable' => static function (): void {
				// Pregunta de entrega de los pedidos cuyo plazo ya venció (POS02).
				if ( self::postsale_on() ) {
					self::ask_delivery()->sweep();
					self::$dirty = true;
				}
			},
			'delivery_watch_unavailable' => static function (): void {
				// Retrasos y entrega reportada (VT15). Solo con `bsc_chat_delivery_watch_on` en `1`, además de la posventa.
				if ( self::delivery_watch_on() ) {
					self::delivery_watch()->sweep( 50 );
					self::$dirty = true;
				}
			},
			'shipment_unavailable' => static function (): void {
				// Preparación del despacho y conciliación de guías (ENV01). Solo con su interruptor encendido.
				if ( self::ship_on() ) {
					self::prepare_shipment()->sweep();
					self::$dirty = true;
				}
			},
			'reserve_unavailable' => static function (): void {
				// Reservas de contacto que un proceso caído dejó abiertas (OUT03).
				if ( self::postsale_on() ) {
					self::contact_reserve()->reconcile_stale( 900 );
				}
			},
			'contact_purge_unavailable' => static function (): void {
				// La retención de los teléfonos sigue vigente aunque se haya desactivado el widget.
				self::leave_contact()->purge();
			},
			'web_unavailable'    => static function (): void {
				// Retención del canal web: sesiones caducadas, sus respuestas y los contadores viejos. Solo con el canal encendido.
				if ( self::web_flag() ) {
					self::web_sessions()->purge();
				}
			},
			'gaps_unavailable'   => static function (): void {
				// Grupos de preguntas sin respuesta que ya no hacen falta (IA13), una vez al día.
				self::daily(
					'gaps',
					static function (): void {
						$pass = 0;
						do {
							$purged = self::knowledge_read()->purge_gaps( self::GAP_DAYS, 500 );
						} while ( 500 === $purged && ++$pass < 10 );
					}
				);
			},
			'campaigns_unavailable' => static function (): void {
				// Avanza las campañas programadas (MKT01): solo evalúa trabajos vencidos y dentro del horario 9 a 19. Apagado por defecto.
				if ( self::campaigns_on() ) {
					self::advance_campaigns();
				}
			},
			'analytics_unavailable' => static function (): void {
				// Conciliación de cobros y purga de vínculos vencidos de la analítica, una vez al día. Apagado por defecto.
				if ( self::analytics_on() ) {
					self::daily( 'analytics', static fn() => self::sync_analytics() );
				}
			},
			'shadow_unavailable' => static function (): void {
				// Comparaciones del modo sombra más viejas que su retención (IA19), una vez al día.
				self::daily(
					'shadow',
					static function (): void {
						$before = self::now() - ShadowStore::RETENTION_DAYS * 86400;
						$pass = 0;
						do {
							$purged = self::shadow_store()->prune( $before, 500 );
						} while ( 500 === $purged && ++$pass < 10 );
					}
				);
			},
		);
		foreach ( $steps as $code => $step ) {
			try {
				$step();
			} catch ( Throwable $error ) {
				self::contain( $code );
			}
		}
	}

	/**
	 * Ejecuta un trabajo una sola vez por día UTC. Un fallo libera el reclamo para reintentar y se propaga.
	 *
	 * @param string  $name Nombre corto del trabajo: `a-z 0-9 -`.
	 * @param Closure $run Trabajo.
	 * @throws Throwable Lo que lance el trabajo.
	 */
	private static function daily( string $name, Closure $run ): void {
		$key   = 'adm19-' . $name . ':' . self::clock()->now()->format( 'Y-m-d' );
		$store = self::notify_store();
		if ( ! $store->claim( $key, self::DIGEST_TTL, self::now() ) ) {
			return;
		}
		try {
			$run();
		} catch ( Throwable $error ) {
			$store->release( $key );
			throw $error;
		}
	}

	/**
	 * Niveles de autonomía, historial y ejemplos ya redactados (ADM02).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function autonomy_store(): AutonomyStore {
		$store = self::once( 'autonomy_store', static fn(): AutonomyStore => new AutonomyStore( self::db(), self::work(), new HistoryContext() ) );
		return $store instanceof AutonomyStore ? $store : throw new RuntimeException( 'autonomy_store_unavailable' );
	}

	/**
	 * Política de autonomía de IA15: la misma que decide cada turno y que aplica los cambios de la pantalla.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function autonomy_policy(): AutonomyPolicy {
		$policy = self::once(
			'autonomy_policy',
			static fn(): AutonomyPolicy => new AutonomyPolicy(
				self::autonomy_store(),
				self::clock(),
				self::AUTONOMY['min_sample'],
				self::AUTONOMY['min_rate'],
				self::AUTONOMY['discard_streak'],
				self::AUTONOMY['window_days'],
				null,
				self::AUTONOMY['sample_every'],
				self::work()
			)
		);
		return $policy instanceof AutonomyPolicy ? $policy : throw new RuntimeException( 'autonomy_policy_unavailable' );
	}

	/**
	 * Búsqueda y lectura de la base de conocimiento (IA13). Redacta las preguntas antes de guardarlas.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function knowledge_read(): FindAnswer {
		$read = self::once( 'knowledge_read', static fn(): FindAnswer => new FindAnswer( new KnowledgeStore( self::db() ), self::clock(), new HistoryContext() ) );
		return $read instanceof FindAnswer ? $read : throw new RuntimeException( 'knowledge_read_unavailable' );
	}

	/**
	 * Escritura de la base de conocimiento (IA13).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function knowledge_write(): SaveEntry {
		$write = self::once( 'knowledge_write', static fn(): SaveEntry => new SaveEntry( new KnowledgeStore( self::db() ), self::clock(), self::work() ) );
		return $write instanceof SaveEntry ? $write : throw new RuntimeException( 'knowledge_write_unavailable' );
	}

	/**
	 * Perfil de piel de la clienta (IA18).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function skin_store(): SkinProfileStore {
		$store = self::once( 'skin_store', static fn(): SkinProfileStore => new SkinProfileStore( self::db(), self::work(), self::crypto() ) );
		return $store instanceof SkinProfileStore ? $store : throw new RuntimeException( 'skin_store_unavailable' );
	}

	/**
	 * Asesoría de rutina curada (IA17, IA30): preguntas cortas y propuesta en orden de uso con fuente y total.
	 *
	 * Solo en producción: la demostración no tiene fichas de WooCommerce. Los candidatos salen de los combos de BSC
	 * Growth (`GrowthBundles`, resueltos contra el catálogo público), las fichas de `ProductFacts` y los pares de la
	 * base de conocimiento, aprobados por una persona (`ApprovedPairs`). Sin par aprobado solo se ordena lo que no
	 * trae una familia sensible; lo demás se deriva.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function routine_advisor(): RoutineAdvisor {
		$advisor = self::once(
			'routine_advisor',
			static function (): RoutineAdvisor {
				$chat   = self::chat();
				$facts  = static fn( int $id ): ?array => ProductFacts::for_product( $id );
				$pairs  = new ApprovedPairs( new KnowledgeStore( self::db() ), self::clock(), self::TEAM );
				$growth = new GrowthBundles(
					new BscCatalog(),
					static function ( string $need ): array {
						// Combos de Growth para la necesidad y el tipo de piel dichos por la clienta, en el vocabulario de Growth (sin tildes).
						if ( ! class_exists( 'BSC_Growth_Bundle_Repository' ) ) {
							return array();
						}
						$words = explode( ' ', remove_accents( $need ) );
						$skin  = array_values( array_intersect( $words, SkinProfile::SKINS ) );
						$needs = array_values( array_diff( $words, $skin, array( '' ) ) );
						$ids   = array();
						foreach ( ( new \BSC_Growth_Bundle_Repository() )->recommend_bundles( array( 'skin_type' => $skin[0] ?? '', 'needs' => $needs ), 3 ) as $bundle ) {
							foreach ( (array) ( $bundle['product_ids'] ?? array() ) as $id ) {
								$ids[] = (int) $id;
							}
						}
						return array_values( array_unique( $ids ) );
					}
				);
				return new RoutineAdvisor(
					$chat,
					new ThreadMemory( $chat, new HistoryContext() ),
					new HistoryContext(),
					self::copy(),
					static fn( string $need ): array => $growth->offers( $need ),
					null,
					new CheckCompatibility(
						$facts,
						static fn( int $a, int $b ): mixed => $pairs->record( $a, $b ),
						static fn( int $id ): ?string => ( new BscCatalog() )->find( $id )?->label
					),
					$facts,
					static function ( string $key, SkinProfile $profile, string $thread, int $team, string $policy ): void {
						self::keep_routine_profile( $profile, $thread, $team, $policy );
					},
					new RoutineOrder(),
					// Sin cuenta verificada no se pregunta por guardar: no se guardaría nada.
					static fn( string $thread, int $team ): bool => null !== self::routine_scope( $thread, $team )
				);
			}
		);
		return $advisor instanceof RoutineAdvisor ? $advisor : throw new RuntimeException( 'routine_advisor_unavailable' );
	}

	/**
	 * Ámbito verificado donde guardar el perfil de la rutina (IA30), o null si el hilo no tiene cuenta verificada.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @return array{thread:string,team:int,channel:string,account:string,customer:int}|null
	 */
	private static function routine_scope( string $thread, int $team ): ?array {
		$db  = self::db();
		$row = $db->get_row(
			$db->prepare(
				"SELECT i.id,i.channel,i.customer_id,i.profile_cipher FROM `{$db->prefix}bsc_chat_threads` t JOIN `{$db->prefix}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.customer_id IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6) AND (i.channel<>'whatsapp' OR i.verified_at>UTC_TIMESTAMP(6)-INTERVAL %d SECOND)",
				$thread,
				$team,
				Domain\Inbox\Identity::WHATSAPP_READ_TTL
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' === (string) $row['profile_cipher'] ) {
			return null;
		}
		$identity = json_decode( self::crypto()->decrypt( (string) $row['profile_cipher'], 'identity:' . $row['id'] ), true );
		if ( ! is_array( $identity ) || ! is_string( $identity[0] ?? null ) ) {
			return null;
		}
		return array(
			'thread'   => $thread,
			'team'     => $team,
			'channel'  => (string) $row['channel'],
			'account'  => $identity[0],
			'customer' => (int) $row['customer_id'],
		);
	}

	/**
	 * Guarda el perfil de la rutina, solo con cuenta verificada y sin repetir el mismo contenido (IA30).
	 *
	 * El permiso ya lo comprobó el asesor (la clienta respondió que sí a la pregunta de consentimiento). Ante un conflicto de
	 * versión no se guarda nada.
	 *
	 * @param SkinProfile $profile Perfil en vocabulario cerrado.
	 * @param string      $thread Hilo verificado.
	 * @param int         $team Equipo verificado.
	 * @param string      $policy Versión del texto de consentimiento que vio la clienta.
	 */
	private static function keep_routine_profile( SkinProfile $profile, string $thread, int $team, string $policy ): void {
		$scope = self::routine_scope( $thread, $team );
		if ( null === $scope ) {
			return;
		}
		$save = new SaveSkinProfile( self::skin_store() );
		try {
			$state = $save->read( $scope );
			if ( $state['profile'] === $profile->to_array() ) {
				return;
			}
			$save->handle( $scope, $state['revision'], $profile->to_array(), true, $policy );
		} catch ( OperationRejected ) {
			return;
		}
	}

	/**
	 * Comparaciones del modo sombra (IA19).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function shadow_store(): ShadowStore {
		$store = self::once( 'shadow_store', static fn(): ShadowStore => new ShadowStore( self::db(), self::work() ) );
		return $store instanceof ShadowStore ? $store : throw new RuntimeException( 'shadow_store_unavailable' );
	}

	/**
	 * Nombre público de una persona del equipo, o null si no existe.
	 *
	 * @param int $id Usuario.
	 */
	private static function user_name( int $id ): ?string {
		$user = function_exists( 'get_userdata' ) ? get_userdata( $id ) : false;
		return is_object( $user ) && '' !== trim( (string) $user->display_name ) ? (string) $user->display_name : null;
	}

	/**
	 * Categorías de producto que existen entre los IDs dados.
	 *
	 * Sin la taxonomía no se acepta ningún ID: la guía no se guarda con prioridades que no se pueden comprobar.
	 *
	 * @param array $ids IDs de término.
	 * @phpstan-param list<int> $ids
	 * @param bool  $names Devolver el nombre de cada una (ID => nombre) en lugar de solo el ID.
	 * @return array<int,mixed>
	 * @throws RuntimeException Si WooCommerce o la taxonomía no están disponibles.
	 */
	private static function product_terms( array $ids, bool $names ): array {
		if ( array() === $ids ) {
			return array();
		}
		$found = function_exists( 'get_terms' ) ? get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'include'    => $ids,
				'hide_empty' => false,
				'fields'     => $names ? 'id=>name' : 'ids',
			)
		) : null;
		if ( ! is_array( $found ) ) {
			throw new RuntimeException( 'terms_unavailable' );
		}
		if ( ! $names ) {
			return array_values( array_map( 'intval', $found ) );
		}
		$out = array();
		foreach ( $found as $id => $name ) {
			$out[ (int) $id ] = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
		}
		return $out;
	}

	/**
	 * Guías de venta por tipo de pregunta (ADM18). Las prioridades se validan contra las categorías de producto.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function playbook_store(): PlaybookStore {
		$store = self::once(
			'playbook_store',
			static fn(): PlaybookStore => new PlaybookStore(
				self::db(),
				self::work(),
				static fn( Playbook $guide ): array => ApplyPlaybook::review( $guide ),
				static fn( array $ids ): array => self::product_terms( $ids, false )
			)
		);
		return $store instanceof PlaybookStore ? $store : throw new RuntimeException( 'playbook_store_unavailable' );
	}

	/**
	 * Conecta las seis rutas de las guías de venta (ADM18).
	 *
	 * @param Routes  $routes Registro de rutas.
	 * @param Closure $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	private static function bind_playbook( Routes $routes, Closure $actor ): void {
		$store    = self::playbook_store();
		$scope    = static fn(): array => array(
			'account'  => self::ACCOUNT,
			'team'     => self::TEAM,
			'channel'  => self::CHANNEL,
			'assignee' => null,
		);
		$identity = static fn( array $data ): array => $data;
		$person   = static function ( int $user ) use ( $actor ): Actor {
			$who = $actor( $user );
			if ( ! $who instanceof Actor ) {
				throw new Errors( 'unavailable' );
			}
			if ( self::TEAM !== $who->team_id || ! in_array( 'bsc_chat_configure', $who->capabilities, true ) ) {
				throw new Errors( 'forbidden' );
			}
			return $who;
		};
		// Los motivos de negocio salen como el código público del contrato: 409 de versión, 400 de forma.
		$guarded = static function ( Closure $run ): array {
			try {
				return $run();
			} catch ( OperationRejected $error ) {
				throw new Errors(
					match ( $error->reason ) {
						'version_conflict' => 'conflict',
						'intent_invalid', 'too_long', 'term_invalid' => 'invalid_request',
						default => 'unavailable',
					}
				);
			} catch ( InvalidArgumentException ) {
				throw new Errors( 'invalid_request' );
			}
		};
		$guide   = static fn( string $intent, array $body ): Playbook => Playbook::from_array( array( 'intent' => $intent ) + array_diff_key( $body, array_flip( array( 'version', 'number' ) ) ) );
		$state   = static fn( string $intent ): array => self::playbook_state( $store, $intent );
		$now     = static fn(): DateTimeImmutable => self::clock()->now();
		$routes->bind(
			'Playbook_list',
			$scope,
			static fn( int $user ): array => $guarded(
				static function () use ( $person, $user, $store ): array {
					$person( $user );
					return array( 'items' => array_map( static fn( array $row ): array => self::playbook_summary( $row ), $store->overview( self::TEAM ) ) );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Playbook_get',
			$scope,
			static fn( int $user, array $params ): array => $guarded(
				static function () use ( $person, $user, $params, $state ): array {
					$person( $user );
					return $state( (string) $params['intent'] );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Playbook_draft',
			$scope,
			static fn( int $user, array $params, array $body ): array => $guarded(
				static function () use ( $person, $user, $params, $body, $store, $guide, $state, $now ): array {
					$who    = $person( $user );
					$intent = (string) $params['intent'];
					$store->save_draft( self::TEAM, $guide( $intent, $body ), (int) $body['version'], $who->id, $now() );
					return $state( $intent );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Playbook_preview',
			$scope,
			static fn( int $user, array $params, array $body ): array => $guarded(
				static function () use ( $person, $user, $params, $body, $guide ): array {
					$person( $user );
					return ApplyPlaybook::preview( $guide( (string) $params['intent'], $body ), static fn( array $ids ): array => self::product_terms( $ids, true ) );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Playbook_publish',
			$scope,
			static fn( int $user, array $params, array $body ): array => $guarded(
				static function () use ( $person, $user, $params, $body, $store, $state, $now ): array {
					$who    = $person( $user );
					$intent = (string) $params['intent'];
					$result = $store->publish( self::TEAM, $intent, (int) $body['version'], $who->id, $now() );
					if ( array() !== $result['problems'] ) {
						// El contrato responde 422 y el motivo se pide a la vista previa con el mismo texto. `Errors` solo tiene un 422.
						throw new Errors( 'offer_unavailable' );
					}
					return $state( $intent );
				}
			),
			$identity,
			$identity
		);
		$routes->bind(
			'Playbook_unpublish',
			$scope,
			static fn( int $user, array $params, array $body ): array => $guarded(
				static function () use ( $person, $user, $params, $body, $store, $state, $now ): array {
					$who    = $person( $user );
					$intent = (string) $params['intent'];
					$store->unpublish( self::TEAM, $intent, (int) $body['number'], $who->id, $now() );
					return $state( $intent );
				}
			),
			$identity,
			$identity
		);
	}

	/**
	 * Estado público de una intención: borrador, versión vigente, versiones publicadas e historial.
	 *
	 * @param PlaybookStore $store Guías.
	 * @param string        $intent Intención.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `intent_invalid`.
	 */
	private static function playbook_state( PlaybookStore $store, string $intent ): array {
		$history = $store->history( self::TEAM, $intent, 20 );
		return self::playbook_summary(
			array(
				'intent'   => $intent,
				'draft'    => $store->draft( self::TEAM, $intent ),
				'live'     => $store->live( self::TEAM, $intent ),
				'versions' => array() === $history ? 0 : $history[0]['number'],
			)
		) + array(
			'history' => array_map(
				static fn( array $row ): array => array(
					'number'       => $row['number'],
					'active'       => $row['active'],
					'published_at' => gmdate( 'Y-m-d\TH:i:s\Z', $row['published_at'] ),
				),
				$history
			),
		);
	}

	/**
	 * Fila pública de una guía. Los campos de la guía salen de `Playbook::to_array()`, sin la intención.
	 *
	 * @param array<string,mixed> $row Fila de `PlaybookStore::overview()` o del estado de una intención.
	 * @return array<string,mixed>
	 */
	private static function playbook_summary( array $row ): array {
		$fields = static function ( Playbook $guide ): array {
			$data = $guide->to_array();
			unset( $data['intent'] );
			return $data;
		};
		$draft  = $row['draft'];
		$live   = $row['live'];
		return array(
			'intent'   => (string) $row['intent'],
			'draft'    => null === $draft ? null : $fields( $draft['playbook'] ) + array(
				'version'    => $draft['version'],
				'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $draft['updated_at'] ),
			),
			'live'     => null === $live ? null : $fields( $live['playbook'] ) + array(
				'number'       => $live['number'],
				'published_at' => gmdate( 'Y-m-d\TH:i:s\Z', $live['published_at'] ),
			),
			'versions' => (int) $row['versions'],
		);
	}

	/**
	 * Envía el resumen del día anterior una vez al día, desde la hora local configurada.
	 *
	 * Un intento por cuarto de hora y un cierre al terminar sin fallos; cada persona recibe uno solo por día (reclamo propio).
	 */
	private static function send_digest(): void {
		$local = self::clock()->now()->setTimezone( new DateTimeZone( self::STORE_ZONE ) );
		$hour  = (int) $local->format( 'G' );
		if ( $hour < self::DIGEST_HOUR ) {
			return;
		}
		$day   = $local->format( 'Y-m-d' );
		$store = self::notify_store();
		$now   = self::now();
		if ( $store->holds( 'digest-done:' . $day, $now ) || ! $store->claim( 'digest-run:' . $day . ':' . intdiv( ( $hour - self::DIGEST_HOUR ) * 60 + (int) $local->format( 'i' ), 15 ), 900, $now ) ) {
			return;
		}
		$result = self::daily_digest()->send( self::ACCOUNT, self::TEAM );
		if ( 0 === $result['failed'] ) {
			$store->claim( 'digest-done:' . $day, self::DIGEST_TTL, $now );
		}
	}

	/** UUID versión 4 cuando WordPress no lo ofrece. */
	private static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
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
		return array_map(
			static fn( array $person ): array => array( 'id' => $person['user_id'], 'display_name' => $person['name'] ),
			self::people()
		);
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
		if ( $user < 1 || self::ACCOUNT !== $account || self::TEAM !== $team || ! function_exists( 'user_can' ) || ! user_can( $user, 'bsc_chat_read' ) ) {
			return false;
		}
		// OPS10: pertenencia explícita; sin asignación no se hereda ningún equipo. WordPress siempre tiene `get_user_option`:
		// la guarda solo cubre dobles mínimos sin almacén de asignaciones (véase la evidencia OPS10).
		if ( function_exists( 'get_user_option' ) && ! TeamMembership::belongs( get_user_option( TeamMembership::OPTION, $user ), $team ) ) {
			return false;
		}
		return in_array( $channel, self::CHANNELS, true ) || ( 'web' === $channel && self::web_on() );
	}

	/** Bandera del canal web: apagada por defecto, y un valor inválido cuenta como apagado. */
	private static function web_flag(): bool {
		$invalid = array();
		return self::flag( 'BSC_CHAT_WEB_ENABLED', $invalid );
	}

	/**
	 * El canal web está encendido y todo lo que necesita existe. Se decide en cada petición y no se guarda entre ellas.
	 *
	 * Exige el módulo activo, la bandera `BSC_CHAT_WEB_ENABLED`, el esquema completo y que el núcleo admita el canal en
	 * la bandeja, la entrega y los avisos. Sin cualquiera de ellos no se registra ninguna ruta pública ni el widget.
	 */
	private static function web_on(): bool {
		$on = self::once(
			'web_on',
			static function (): bool {
				if ( 'off' === self::$mode || ! self::web_flag() ) {
					return false;
				}
				try {
					self::schema_guard();
					return self::web_ready();
				} catch ( Throwable $error ) {
					return false;
				}
			}
		);
		return true === $on;
	}

	/**
	 * Si el bot web debe callar: pausa web vigente o estado que no se puede leer (desconocido es seguro).
	 * Es independiente de Meta y no afecta a las respuestas de una persona.
	 */
	private static function web_bot_paused(): bool {
		try {
			return true === self::ops()->state( self::ACCOUNT, self::TEAM, 'web' )['paused'];
		} catch ( Throwable ) {
			return true;
		}
	}

	/**
	 * Comprueba, sin escribir nada, que las piezas del núcleo que el canal web atraviesa admiten `web`.
	 *
	 * Es una sonda de conducta: la bandeja (InboxReader), el registro de la entrega (clave del proveedor) y el aviso al
	 * equipo. Si una pieza no lo admite, el canal no se enciende en lugar de aceptar mensajes que nadie vería.
	 */
	private static function web_ready(): bool {
		try {
			$crypto = self::crypto();
			$scope  = array(
				array(
					'channel' => 'web',
					'account' => self::WEB_ACCOUNT,
				),
			);
			new InboxReader( self::db(), $crypto, self::TEAM, 1, $scope );
			( new MessageDeliveryStore( self::db(), self::work(), self::chat(), $crypto, self::audit(), static fn(): array => array() ) )->provider_key( 'web', self::WEB_ACCOUNT, 'web:probe:1' );
			( new NotifyTeam(
				static fn(): array => array(),
				static fn(): array => array(),
				static fn(): bool => false,
				static function (): void {},
				static fn(): bool => false,
				static fn(): bool => false
			) )->notify( self::ACCOUNT, self::TEAM, 'web', 'probe', 'waiting' );
			return true;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Si la visitante todavía puede leer: la sesión no está revocada ni vencida y su cadena vigente no ha caducado.
	 *
	 * Es la «ventana» del canal web. Se lee dentro de la reserva de entrega, justo antes de publicar.
	 *
	 * @param string $sid Identificador de la sesión (el remitente del hilo).
	 */
	private static function web_session_alive( string $sid ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) ) {
			return false;
		}
		$db  = self::db();
		$row = $db->get_row( $db->prepare( "SELECT rotated_at,expires_at,revoked FROM `{$db->prefix}bsc_chat_web_sessions` WHERE sid=%s", $sid ), ARRAY_A );
		$now = self::now();
		return is_array( $row ) && 0 === (int) $row['revoked'] && (int) $row['expires_at'] > $now && (int) $row['rotated_at'] + VisitorSession::TOKEN_TTL > $now;
	}

	/**
	 * Sesiones firmadas de las visitantes.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function web_sessions(): VisitorSession {
		$sessions = self::once( 'web_sessions', static fn(): VisitorSession => new VisitorSession( self::db(), self::crypto(), self::clock(), self::WEB_ACCOUNT ) );
		return $sessions instanceof VisitorSession ? $sessions : throw new RuntimeException( 'web_sessions_unavailable' );
	}

	/**
	 * Canal web: publica las respuestas en la bandeja de salida de cada sesión.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function web_channel(): WebChannel {
		$channel = self::once( 'web_channel', static fn(): WebChannel => new WebChannel( self::db(), self::crypto(), self::clock(), self::WEB_ACCOUNT, self::web_evidence() ) );
		return $channel instanceof WebChannel ? $channel : throw new RuntimeException( 'web_channel_unavailable' );
	}

	/** Registro de eventos que avisa al módulo de que hay un trabajo nuevo, para que se agende al terminar la petición. */
	private static function web_events(): EventStorePort {
		$mark = static function (): void {
			self::$dirty = true;
		};
		return new class( self::events(), $mark ) implements EventStorePort {
			/**
			 * Envuelve el registro de eventos.
			 *
			 * @param EventStore $inner Registro idempotente.
			 * @param Closure    $after Aviso de trabajo nuevo.
			 */
			public function __construct( private EventStore $inner, private Closure $after ) {}

			/**
			 * Registra y avisa.
			 *
			 * @param string $channel Canal.
			 * @param string $account Cuenta.
			 * @param string $provider_id Identificador del hecho.
			 * @param string $kind Clase del hecho.
			 * @param string $payload Cuerpo.
			 * @param string $job_kind Clase de trabajo.
			 */
			public function record( string $channel, string $account, string $provider_id, string $kind, #[\SensitiveParameter] string $payload, string $job_kind ): string {
				$id = $this->inner->record( $channel, $account, $provider_id, $kind, $payload, $job_kind );
				( $this->after )();
				return $id;
			}
		};
	}

	/**
	 * IP del cliente web (IA32). Solo se confía en `X-Forwarded-For` cuando la conexión llega desde un proxy de `BSC_CHAT_TRUSTED_PROXIES` (IP o CIDR separados por comas); después aplica el filtro `bsc_chat_web_remote_ip`.
	 */
	private static function web_remote_ip(): ?string {
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? $_SERVER['HTTP_X_FORWARDED_FOR'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- RequestOrigin valida cada tramo con filter_var.
		$ip        = ( new RequestOrigin( RequestOrigin::proxies( (string) Configuration::value( 'BSC_CHAT_TRUSTED_PROXIES' ) ) ) )->resolve( WebChatController::server_ip(), $forwarded );
		$ip        = function_exists( 'apply_filters' ) ? apply_filters( 'bsc_chat_web_remote_ip', $ip ) : $ip;
		return is_string( $ip ) ? $ip : null;
	}

	/**
	 * Guardia y manejador de las rutas públicas del chat web.
	 *
	 * La IP del cliente es `REMOTE_ADDR`; detrás de un proxy, el sitio la sustituye con el filtro `bsc_chat_web_remote_ip` tras validar la cadena de su proxy.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function web_controller(): WebChatController {
		$controller = self::once(
			'web_controller',
			static function (): WebChatController {
				return new WebChatController(
					self::web_sessions(),
					self::web_channel(),
					self::web_events(),
					static fn(): bool => self::web_on(),
					static function (): ?string {
						$ip = self::web_remote_ip();
						return is_string( $ip ) ? $ip : null;
					},
					self::WEB_ACCOUNT,
					array(),
					null,
					// CAN03: con el bot web en pausa la visitante recibe un solo aviso del servidor, sin IA.
					new WebHold(
						self::db(),
						self::crypto(),
						self::WEB_ACCOUNT,
						static fn(): bool => self::web_bot_paused(),
						static fn(): string => self::copy()->render( 'web-hold' )
					),
					// CAN04: continuidad a WhatsApp.
					static fn( string $sid, bool $confirm, ?string $key ): array => self::web_continue( $sid, $confirm, $key ),
					new ProductCards(
						new BscCatalog(),
						( new WooCardMedia() )(...),
						function_exists( 'home_url' ) ? array( strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) : array()
					),
					static fn( string $sid, string $action, array $input ): array => match ( $action ) {
						'offer'    => self::leave_contact()->offer(),
						'withdraw' => self::leave_contact()->withdraw( $sid ),
						'save'     => self::leave_contact()->handle( $sid, self::TEAM, $input ),
					},
					self::web_evidence(),
					// VT12: foto de la visitante, solo con su bandera propia.
					static fn( string $sid, string $key, ImageClip $clip ): string => self::web_photo( $sid, $key, $clip )
				);
			}
		);
		return $controller instanceof WebChatController ? $controller : throw new RuntimeException( 'web_controller_unavailable' );
	}

	private static function web_evidence(): WebEvidence {
		return WebEvidence::wordpress( static fn(): bool => 'supervised' === self::$mode && self::web_on() );
	}

	/**
	 * Política de salida del núcleo: la de Meta para WhatsApp e Instagram y una propia para la web.
	 *
	 * Decisión de la ventana web: no hay 24 horas ni plantillas (son de Meta). Se puede responder con texto libre mientras
	 * la visitante haya escrito en el hilo y su sesión siga viva (`web_session_alive`, que llega como permiso). Una sesión
	 * caducada o revocada cancela la respuesta, igual que una ventana cerrada en WhatsApp. No hay contacto saliente: ni
	 * plantillas, ni finalidades de pedido o campaña.
	 *
	 * @param ChannelPolicy $meta Política de Meta.
	 */
	private static function delivery_policy( ChannelPolicy $meta ): ChannelPolicyPort {
		return new class( $meta, self::WEB_ACCOUNT ) implements ChannelPolicyPort {
			/**
			 * Compone ambas políticas.
			 *
			 * @param ChannelPolicy $meta Política de Meta.
			 * @param string        $web_account Cuenta interna del canal web.
			 */
			public function __construct( private ChannelPolicy $meta, private string $web_account ) {}

			/**
			 * Decide justo antes del envío.
			 *
			 * @param string                                                                                        $channel Canal.
			 * @param string                                                                                        $account Cuenta.
			 * @param string                                                                                        $sender Destinatario opaco.
			 * @param string                                                                                        $purpose Finalidad.
			 * @param string|null                                                                                   $template Plantilla.
			 * @param array{channel:string,account:string,sender:string,purpose:string,granted:bool}                $grant Permiso.
			 * @param list<array{event:\BSC\Chat\Application\Data\InboundEvent,kind:string,echo:bool,private:bool}> $events Hechos recibidos.
			 * @return array{allowed:bool,reason:string,version:?string,suggest_review:bool}
			 */
			public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
				if ( 'web' !== $channel ) {
					return $this->meta->decide( $channel, $account, $sender, $purpose, $template, $grant, $events );
				}
				$deny = static fn( string $reason ): array => array(
					'allowed'        => false,
					'reason'         => $reason,
					'version'        => 'web1',
					'suggest_review' => true,
				);
				if ( $account !== $this->web_account || '' === $sender ) {
					return $deny( 'unknown_policy' );
				}
				if ( 'service' !== $purpose ) {
					return $deny( 'purpose_not_supported' );
				}
				if ( null !== $template ) {
					return $deny( 'template_not_approved' );
				}
				if ( ( $grant['channel'] ?? null ) !== $channel || ( $grant['account'] ?? null ) !== $account || ( $grant['sender'] ?? null ) !== $sender
					|| ( $grant['purpose'] ?? null ) !== $purpose ) {
					return $deny( 'permission_missing' );
				}
				// La sesión de la visitante caducó o se revocó: nadie leería la respuesta.
				if ( true !== ( $grant['granted'] ?? null ) ) {
					return $deny( 'session_expired' );
				}
				foreach ( $events as $entry ) {
					$event = $entry['event'] ?? null;
					if ( $event instanceof \BSC\Chat\Application\Data\InboundEvent && 'message.text' === ( $entry['kind'] ?? null ) && false === ( $entry['echo'] ?? null )
						&& $channel === $event->channel && $account === $event->account && $sender === $event->sender ) {
						return array(
							'allowed'        => true,
							'reason'         => 'visitor_session',
							'version'        => 'web1',
							'suggest_review' => false,
						);
					}
				}
				return $deny( 'no_visitor_message' );
			}

			/**
			 * Duración de la ventana: el canal web no tiene.
			 *
			 * @param string $channel Canal.
			 * @param string $account Cuenta.
			 */
			public function window_seconds( string $channel, string $account ): ?int {
				return 'web' === $channel ? null : $this->meta->window_seconds( $channel, $account );
			}
		};
	}

	/**
	 * Hecho de entrada descifrado: el formato de Meta o el del canal web (`{v,sid,key,text}`).
	 *
	 * @param string $payload Contenido descifrado del registro.
	 * @param string $at Instante UTC del hecho (`Y-m-d H:i:s.u`), que el registro web guarda fuera del contenido.
	 * @throws InvalidArgumentException Si el contenido no es válido.
	 */
	private static function event_item( #[\SensitiveParameter] string $payload, string $at ): ChannelEvent {
		$data = json_decode( $payload, true, 32 );
		if ( is_array( $data ) && 1 === ( $data['v'] ?? null ) && isset( $data['sid'] ) ) {
			$sid  = $data['sid'];
			$key  = $data['key'] ?? null;
			$text = $data['text'] ?? null;
			if ( ! is_string( $sid ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || ! is_string( $key ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $key ) || ! is_string( $text ) || '' === $text ) {
				throw new InvalidArgumentException( 'invalid_event_payload' );
			}
			return new ChannelEvent( new InboundEvent( 'web', self::WEB_ACCOUNT, $sid, $sid . ':' . $key, $key, new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
		}
		return EventCodec::decode( $payload );
	}

	/**
	 * Consume un mensaje de la visitante registrado por `WebChatController`.
	 *
	 * Lee el hecho pendiente, lo autentica (descifrado con la clave del evento) y lo procesa como cualquier otro canal.
	 * Un contenido corrupto lanza y el trabajo falla a la vista de la cola: nunca se descarta en silencio.
	 *
	 * @param string $event_id Evento de referencia del trabajo.
	 * @throws RuntimeException Si el hecho no es del canal web.
	 */
	private static function ingest_web( string $event_id ): void {
		$db  = self::db();
		$row = $db->get_row(
			$db->prepare( "SELECT HEX(dedupe_key) AS k,payload_cipher,CAST(received_at AS CHAR) AS at FROM `{$db->prefix}bsc_chat_events` WHERE id=%s AND kind='message.text' AND state='pending'", $event_id ),
			ARRAY_A
		);
		// Ya procesado (reintento del trabajo) o inexistente: no hay nada que hacer.
		if ( ! is_array( $row ) ) {
			return;
		}
		$item = self::event_item( self::crypto()->decrypt( (string) $row['payload_cipher'], 'event:' . strtolower( (string) $row['k'] ) ), (string) $row['at'] );
		if ( 'web' !== $item->event->channel ) {
			throw new RuntimeException( 'event_not_web' );
		}
		self::process_event()->handle( array( $item ) );
	}

	/**
	 * Interruptor del enlace de compra de la tienda: página de canje, vínculo del pedido, recuperación y venta en el turno.
	 *
	 * Apagado por defecto (`BSC_CHAT_CHECKOUT_LINK`): sin él el checkout, los pedidos y el inventario son los de siempre.
	 */
	private static function checkout_link_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_CHECKOUT_LINK', $invalid );
	}

	/**
	 * Conecta la página de canje y el vínculo del pedido, una sola vez y solo con el interruptor encendido.
	 *
	 * `WooOrders::register()` cuelga sus ganchos del checkout clásico en las prioridades de ARQUITECTURA §5 (20 y 30), después
	 * de los de `BSC_Order_Stock` (20 al crear, que ya está cargado por el tema).
	 */
	private static function connect_checkout(): void {
		if ( ! function_exists( 'add_action' ) || ! self::checkout_link_on() ) {
			return;
		}
		try {
			$once = self::once(
				'checkout_connected',
				static function (): bool {
					$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
					( new CartRoute( static fn(): CartPage => self::cart_page(), get_template_directory_uri() . '/plugins/bsc-chat/assets/css/customer.css', '' === $host ? '/' : $host ) )->register();
					( new WooOrders( self::db(), self::work() ) )->register( self::bind_order() );
					self::connect_profile();
					return true;
				}
			);
			unset( $once );
		} catch ( Throwable $error ) {
			self::contain( 'checkout_unavailable' );
		}
	}

	/**
	 * Perfil opcional tras el pago (VENTA08): casilla sin marcar, desafío por correo una sola vez y vínculo con la cuenta
	 * autenticada. Estado y desafío viven en metadatos del pedido; nunca busca cuentas por correo ni por nombre.
	 */
	private static function connect_profile(): void {
		$key     = hash( 'sha256', 'bsc-chat-profile|' . wp_salt( 'auth' ) );
		$clock   = static fn(): int => time();
		\BSC\Chat\Infrastructure\Store\WooProfile::connect(
			$key,
			static fn(): bool => self::bind_order()->linked_session(),
			static fn(): bool => isset( $_POST[ \BSC\Chat\Infrastructure\Store\WooProfile::FIELD ] ) && 'yes' === $_POST[ \BSC\Chat\Infrastructure\Store\WooProfile::FIELD ], // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce valida el nonce del checkout antes de crear el pedido.
			static fn( string $to, string $subject, string $body ): bool => (bool) wp_mail( $to, $subject, $body ),
			$clock,
			home_url( '/verificar-chat/' ),
			self::db()
		);
		( new \BSC\Chat\Infrastructure\Store\ShippingRelease( static fn( int $user ): bool => user_can( $user, 'bsc_chat_assign' ) ) )->register();
		if ( self::wa_identity_enabled() ) {
			$store = self::wa_identity_store();
			$verify = $store->verifier( static function ( string $thread, int $account ): void {
				self::audit()->append( new Change( self::TEAM, 'identity', 1, self::clock()->now(), $thread, null, null, 'whatsapp_verified' ) );
			} );
			( new WhatsAppVerificationRoute( $verify, $store ) )->register();
			if ( self::wa_guest_profile_enabled() ) {
				( new GuestProfileRoute( self::wa_guest_profile() ) )->register();
			}
		}
	}

	/**
	 * Aviso al equipo de un pedido en revisión de envío (VENTA08). Reutiliza el canal de avisos de supervisión: solo dice que
	 * una clienta espera, sin dirección ni monto. Una vez por pedido y nunca falla el checkout.
	 *
	 * @param string $thread Hilo.
	 * @param int    $order Pedido pendiente de pago.
	 */
	private static function shipping_hold_alert( string $thread, int $order ): void {
		try {
			if ( ! self::claim( 'ship-hold:' . $order ) ) {
				return;
			}
			$db   = self::db();
			$team = (int) $db->get_var( $db->prepare( "SELECT team_id FROM `{$db->prefix}bsc_chat_threads` WHERE id=%s", $thread ) );
			if ( $team > 0 ) {
				self::alert_supervisors( $team, $thread );
			}
		} catch ( Throwable $error ) {
			self::contain( 'shipping_hold_alert_unavailable' );
		}
	}

	/**
	 * Vínculo entre el pedido de la tienda y la cotización del chat (SALE04).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function bind_order(): BindOrder {
		$bind = self::once(
			'bind_order',
			static function (): BindOrder {
				$orders = new WooOrders( self::db(), self::work() );
				return new BindOrder(
					$orders,
					new WooCheckout(),
					static fn(): bool => self::checkout_link_on(),
					static fn(): bool => WooOrders::is_classic_request(),
					static fn(): string => wp_generate_uuid4(),
					static fn( string $thread, int $order ) => self::shipping_hold_alert( $thread, $order )
				);
			}
		);
		return $bind instanceof BindOrder ? $bind : throw new RuntimeException( 'bind_order_unavailable' );
	}

	/**
	 * Cotizaciones del chat.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function carts(): CartStore {
		$store = self::once(
			'carts',
			static fn(): CartStore => new CartStore( self::db(), self::work(), self::audit(), self::describe( ... ) )
		);
		return $store instanceof CartStore ? $store : throw new RuntimeException( 'carts_unavailable' );
	}

	/**
	 * Enlaces de compra y su secreto cifrado.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function checkout_store(): CheckoutStore {
		$store = self::once(
			'checkout_store',
			static fn(): CheckoutStore => new CheckoutStore( self::db(), self::work(), self::chat(), self::carts(), self::crypto() )
		);
		return $store instanceof CheckoutStore ? $store : throw new RuntimeException( 'checkout_store_unavailable' );
	}

	/**
	 * Etiqueta y URL públicas de un producto, incluso si ya no se vende.
	 *
	 * @param int         $product Producto.
	 * @param int|null    $variation Variación.
	 * @param string|null $key Clave de la matriz de variantes.
	 * @return array{label:string,url:string}
	 */
	private static function describe( int $product, ?int $variation, ?string $key ): array {
		try {
			$offer = ( new BscCatalog() )->find( $product, $variation, $key );
		} catch ( Throwable $error ) {
			$offer = null;
		}
		if ( null !== $offer ) {
			return array(
				'label' => $offer->label,
				'url'   => $offer->url,
			);
		}
		$title = trim( wp_strip_all_tags( (string) get_the_title( $product ) ) );
		$url   = (string) get_permalink( $product );
		return array(
			'label' => '' === $title ? 'Producto' : mb_substr( $title, 0, 128 ),
			'url'   => '' === $url ? home_url( '/shop/', 'https' ) : set_url_scheme( $url, 'https' ),
		);
	}

	/**
	 * Existencias que sí puede despachar la web: bodega, no la tienda física (Showroom).
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad total.
	 */
	private static function can_fulfill( ProductOffer $offer, int $quantity ): bool {
		if ( ! $offer->available || ! ( new WooCheckout() )->can_buy( $offer, $quantity ) ) {
			return false;
		}
		$id = $offer->variation_id ?? $offer->product_id;
		if ( null === $offer->variant_key && class_exists( 'BSC_Stock' ) && \BSC_Stock::has_dual_stock( $id ) ) {
			return (int) get_post_meta( $id, '_stock_bodega', true ) >= $quantity;
		}
		return true;
	}

	/**
	 * Acción de cotizar, compartida por la asesora (REST) y el asistente (turno).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function quote_cart(): QuoteCart {
		$quote = self::once(
			'quote_cart',
			static fn(): QuoteCart => new QuoteCart(
				new BscCatalog(),
				self::carts(),
				static fn( ProductOffer $offer, int $quantity ): bool => self::can_fulfill( $offer, $quantity ),
				static fn(): string => wp_generate_uuid4()
			)
		);
		return $quote instanceof QuoteCart ? $quote : throw new RuntimeException( 'quote_unavailable' );
	}

	/**
	 * Reglas que revalidan titular, versión, precio y existencias antes de preparar o enviar un enlace.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function link_rules(): LinkRules {
		$rules = self::once(
			'link_rules',
			static fn(): LinkRules => new LinkRules(
				new BscCatalog(),
				self::clock(),
				static fn( ProductOffer $offer, int $quantity ): bool => self::can_fulfill( $offer, $quantity ),
				// La asesora que prepara el enlace tiene sesión viva y pasa la política completa. La entrega ocurre luego, en la
				// cola y sin sesión: ahí se exige lo mismo salvo la sesión (pertenencia, permiso de vender y ser la titular).
				static fn( int $actor, LinkContext $context ): bool => get_current_user_id() === $actor
					? self::policy()->allows( $actor, 'bsc_chat_sell', self::ACCOUNT, self::TEAM, $context->identity->channel, $context->thread->owner_id )
					: ( $context->thread->owner_id === $actor && self::member( $actor, self::ACCOUNT, self::TEAM, $context->identity->channel ) && user_can( $actor, 'bsc_chat_sell' ) ),
				self::shopping_automatic( ... )
			)
		);
		return $rules instanceof LinkRules ? $rules : throw new RuntimeException( 'link_rules_unavailable' );
	}

	/** Dirección base del canje que se entrega a la clienta: `<tienda>/bsc-compra/<token>`. */
	private static function redeem_base(): string {
		return (string) home_url( '/' . CartRoute::SEGMENT . '/', 'https' );
	}

	/**
	 * Revela el texto del enlace bajo la reserva de una entrega.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function resolve_link(): ResolveLink {
		$resolve = self::once(
			'resolve_link',
			static fn(): ResolveLink => new ResolveLink( self::checkout_store(), self::work(), self::link_rules(), self::clock(), self::redeem_base() )
		);
		return $resolve instanceof ResolveLink ? $resolve : throw new RuntimeException( 'resolve_link_unavailable' );
	}

	/** Solo el transporte autorizado recibe la URL de pago con la clave privada de WooCommerce. */
	private static function private_link( MessageDeliveryContext $context ): ?string {
		$message = $context->message;
		if ( preg_match( '/^wompi-([1-9][0-9]{0,12})$/D', $message->body, $match ) ) {
			$thread = $context->thread;
			$order = (int) $match[1];
			if ( 'supervised' !== self::$mode || ! self::whatsapp_checkout_enabled() || 'whatsapp' !== $context->identity->channel ||
				'bot' !== $message->author || null !== $message->actor_id || 'service' !== $context->purpose ||
				$thread->identity_id !== $context->identity->id || ! self::order_contactable( 'whatsapp', $thread->id, $thread->team_id ) ||
				! in_array( $order, self::carts()->order_ids( $thread->id, 0, 10 ), true ) ) {
				return null;
			}
			return WompiCheckout::message( $order, $thread->id, $thread->generation, self::clock()->now()->getTimestamp(), self::link_threads()->recognise( $thread->id ) );
		}
		if ( ! preg_match( '/^pay-([1-9][0-9]{0,8})$/D', $message->body, $found ) ) {
			return self::resolve_link()->for_delivery( $context );
		}
		if ( 'bot' !== $message->author || 'service' !== $context->purpose || null !== $message->actor_id
			|| $context->thread->identity_id !== $context->identity->id || ! self::shopping_automatic( $context->identity->channel ) ) {
			return null;
		}
		$result = self::resend_pay_link()->handle( $context->thread->id, $context->thread->team_id, (int) $found[1], false );
		if ( 'sent' !== $result['status'] ) {
			return null;
		}
		if ( 'whatsapp' === $context->identity->channel && self::whatsapp_checkout_enabled() ) {
			return 'supervised' === self::$mode ? WompiCheckout::message( (int) $found[1], $context->thread->id, $context->thread->generation, self::clock()->now()->getTimestamp(), self::link_threads()->recognise( $context->thread->id ) ) : null;
		}
		if ( 'web' === $context->identity->channel ) {
			// En el buzón web persiste una referencia autenticada, nunca la clave del pedido.
			return self::web_payment_marker( $context->identity->subject, (int) $found[1] );
		}
		return $result['message'];
	}

	private static function web_payment_marker( string $sid, int $order ): string {
		return 'Pago BSC ' . $order . ' ' . bin2hex( self::crypto()->fingerprint( $sid . '|' . $order, 'web_order_pay' ) );
	}

	/** Leer de nuevo sesión, titular y estado al mostrar el botón y al pulsarlo. */
	private static function web_payment_url( string $sid, int $order, string $marker ): ?string {
		if ( ! self::shopping_automatic( 'web' ) || ! hash_equals( self::web_payment_marker( $sid, $order ), $marker ) ) {
			return null;
		}
		$links = new ThreadLinks( self::db(), self::work(), self::crypto(), self::audit(), static fn( string $key ): ?array => self::page_context()->current( $key ), self::TEAM );
		$thread = $links->thread_of_session( $sid );
		if ( null === $thread || 'sent' !== self::resend_pay_link()->handle( $thread, self::TEAM, $order, false )['status'] ) {
			return null;
		}
		$live = wc_get_order( $order );
		return $live && $live->needs_payment() ? (string) $live->get_checkout_payment_url() : null;
	}

	/**
	 * Registra las rutas de venta de la asesora: productos, cotización, cancelación, pedidos, enlace y envío.
	 *
	 * Las siete operaciones ya figuran en `Routes` con su capacidad `bsc_chat_sell` (u `orders`): aquí solo se conectan.
	 *
	 * @param Routes  $routes Router protegido.
	 * @param Closure $scope Ámbito de hilo resuelto por el servidor.
	 * @param Closure $actor Actor del equipo a partir del usuario.
	 */
	private static function bind_sales( Routes $routes, Closure $scope, Closure $actor ): void {
		$catalog  = new BscCatalog();
		$checkout = self::checkout_store();
		// Las dos se construyen antes de registrar nada: o se conecta toda la venta o ninguna ruta.
		$sales = new SalesController(
			new SalesQueries(
				self::carts(),
				static fn( string $term ): array => '' === trim( $term ) ? array() : $catalog->search( $term ),
				self::order_summary( ... )
			),
			self::quote_cart(),
			new CancelCart( self::carts(), self::cod_on() ? static fn( string $cart_id ): bool => self::cod_store()->release_cart( $cart_id ) : null ),
			$scope,
			self::sales_cursor( ... )
		);
		$links = new LinkController(
			new PrepareLink( $checkout, self::work(), self::link_rules(), self::clock(), static fn(): string => wp_generate_uuid4() ),
			new ShareLink( $checkout, self::work(), self::chat(), self::link_rules(), self::clock() ),
			$scope,
			static fn( int $user, string $thread ): Actor => $actor( $user ),
			(string) wp_parse_url( home_url( '/' ), PHP_URL_HOST )
		);
		$sales->bind( $routes );
		$links->bind( $routes );
	}

	/**
	 * Cursor de páginas de productos y pedidos, autenticado y ligado a la persona y al ámbito.
	 *
	 * @param int        $actor Persona.
	 * @param string     $scope Ámbito del cursor.
	 * @param string|int $value Cursor recibido (decodifica) o posición (codifica).
	 * @param bool       $encode Verdadero para producir el cursor del siguiente tramo.
	 * @return int|string Posición, o cursor.
	 * @throws Errors Si el cursor recibido no es válido.
	 */
	private static function sales_cursor( int $actor, string $scope, string|int $value, bool $encode ): int|string {
		$sign = static fn( int $offset ): string => hash_hmac( 'sha256', $actor . '|' . $scope . '|' . $offset, self::cursor_key() );
		if ( $encode ) {
			$offset = (int) $value;
			return $offset . '.' . substr( $sign( $offset ), 0, 32 );
		}
		if ( '' === $value ) {
			return 0;
		}
		if ( 1 !== preg_match( '/^([0-9]{1,4})\.([a-f0-9]{32})$/D', (string) $value, $found ) || ! hash_equals( substr( $sign( (int) $found[1] ), 0, 32 ), $found[2] ) ) {
			throw new Errors( 'invalid_request' );
		}
		return (int) $found[1];
	}

	/**
	 * Resumen público de un pedido vinculado al hilo: sin datos de contacto ni dirección.
	 *
	 * @param int $order_id Pedido vinculado.
	 * @return array<string,mixed>|null
	 */
	private static function order_summary( int $order_id ): ?array {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$status  = $order->get_status();
		$payment = match ( true ) {
			'refunded' === $status => 'refunded',
			in_array( $status, array( 'failed', 'cancelled' ), true ) => 'failed',
			'on-hold' === $status => 'review',
			$order->is_paid() => 'paid',
			default => 'pending',
		};
		$total   = (float) $order->get_total();
		return array(
			'number'      => (string) $order->get_order_number(),
			'state'       => (string) wc_get_order_status_name( $status ),
			'payment'     => $payment,
			'total_cents' => max( 0, (int) round( $total * 100 ) ),
			'shipping'    => '' !== (string) $order->get_shipping_method() ? (string) $order->get_shipping_method() : 'Por definir',
		);
	}

	/**
	 * Piezas de la venta dentro del turno: aprobación, cotización viva y, en la demostración local, la cotización del asistente.
	 *
	 * Sin el interruptor del enlace de compra las tres son nulas y el turno es el de siempre.
	 *
	 * @param EscapeHatch             $hatch    Salida a una asesora, compartida con el turno.
	 * @param AutonomyPolicy          $autonomy Política del turno.
	 * @param SimulatedAssistant|null $sim Asistente simulado, solo en simulación.
	 * @return array{checkout:?AssistCheckout,live:?Closure,proposal:?Closure}
	 */
	private static function sales_turn( EscapeHatch $hatch, AutonomyPolicy $autonomy, ?SimulatedAssistant $sim, bool $allow_demo_auto = true ): array {
		$none = array(
			'checkout' => null,
			'live'     => null,
			'proposal' => null,
		);
		if ( ! self::checkout_link_on() ) {
			return $none;
		}
		$carts = self::carts();
		$demo  = $allow_demo_auto && null !== $sim && self::simulated_drafted();
		$manager = $allow_demo_auto && self::shopping_enabled();
		$guard = new GroundingGuard();
		$pick  = new ConfirmSelection(
			$carts,
			new BscCatalog(),
			self::chat(),
			self::clock(),
			static fn( ProductOffer $offer, int $quantity ): bool => self::can_fulfill( $offer, $quantity ),
			static fn( string $text ): bool => $hatch->is_request( $text )
		);
		$checkout = new AssistCheckout(
			$pick,
			self::quote_cart(),
			self::chat(),
			self::work(),
			self::copy(),
			self::clock(),
			// Solo el cierre determinista tiene esta autorización. El modelo conserva su política de sugerencias.
			static fn( Conversation $thread ): AutonomyLevel => $demo || ( $manager && self::shopping_automatic( self::thread_channel( $thread->id ) ) )
				? AutonomyLevel::Drafted : $autonomy->level( Intent::Buy->value, self::thread_channel( $thread->id ) ),
			static fn( string $draft, array $results ): bool => $guard->check( $draft, $results )['ok'],
			static function ( Conversation $thread ): void {
				self::queue_notice( $thread );
			},
			static function ( Conversation $thread ): void {
				// Tras pasar el hilo a una asesora (aprobación, existencias) el texto sale como cortesía ligada al evento del turno.
				if ( ConversationState::Waiting === $thread->state && null !== self::$turn_event ) {
					self::replies()->enqueue_courtesy( $thread, self::$turn_event );
				} else {
					self::replies()->enqueue_bot( $thread );
				}
				self::$dirty = true;
			},
			$manager ? new ApprovedCheckout( self::checkout_store(), self::chat(), self::link_rules(), self::clock(), self::uuid( ... ) ) : null,
			$manager ? static function ( Conversation $thread ): array|string|null {
				if ( 'whatsapp' !== self::thread_channel( $thread->id ) || ! self::whatsapp_checkout_enabled() ) {
					return null;
				}
				$buyer = self::whatsapp_buyer( $thread );
				if ( ! $buyer && self::wa_identity_enabled() && self::order_contactable( 'whatsapp', $thread->id, $thread->team_id )
					&& null === self::link_threads()->recognise( $thread->id ) && WompiCheckout::ready() ) {
					return array( 'verify' => true );
				}
				return $buyer?->checkout() ?? '';
			} : null
		);
		return array(
			'checkout' => $checkout,
			'live'     => static fn( string $thread ): bool => null !== $carts->current( $thread ),
			'proposal' => static fn( Conversation $thread, string $text ): mixed => self::selection_proposal( $thread, $text, $demo ),
		);
	}

	private static function shopping_enabled(): bool {
		return self::checkout_link_on() && self::postsale_on() && Configuration::flag( 'BSC_CHAT_SHOPPING_ASSISTANT' )['value'];
	}

	private static function whatsapp_checkout_enabled(): bool {
		return self::shopping_enabled() && Configuration::flag( 'BSC_CHAT_WHATSAPP_CHECKOUT', 'simulation' === self::$mode )['value'];
	}

	private static function whatsapp_buyer( Conversation $thread ): ?WhatsAppOrder {
		$who = self::seat_identity( $thread->id );
		if ( null === $who || $who['identity_id'] !== $thread->identity_id || 'whatsapp' !== $who['channel'] ||
			$who['account'] !== self::channel_account( 'whatsapp' ) || ! self::order_contactable( 'whatsapp', $thread->id, $thread->team_id ) ) {
			return null;
		}
		$demo = 'simulation' === self::$mode;
		return WhatsAppOrder::buyer( $who['sender'], $demo ? null : self::link_threads()->recognise( $thread->id ), $demo, self::crypto() );
	}

	private static function wa_identity_enabled(): bool {
		return 'supervised' === self::$mode && self::whatsapp_checkout_enabled()
			&& Configuration::flag( 'BSC_CHAT_WHATSAPP_IDENTITY' )['value']
			&& 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
	}

	private static function wa_identity_store(): WhatsAppIdentityStore {
		$key = hash( 'sha256', 'bsc-chat-wa-identity|' . wp_salt( 'auth' ) );
		return new WhatsAppIdentityStore(
			self::db(), self::work(), $key, self::TEAM, self::crypto(),
			static fn( string $id ): bool => self::wa_identity_enabled() && self::order_contactable( 'whatsapp', $id, self::TEAM )
		);
	}

	private static function wa_guest_profile_enabled(): bool {
		return self::wa_identity_enabled() && Configuration::flag( 'BSC_CHAT_WHATSAPP_GUEST_PROFILE' )['value'];
	}

	/** No ofrecer el alta para un pedido web, otro remitente o una conversación retomada. */
	private static function wa_guest_order( string $thread, int $id ): bool {
		if ( ! self::wa_guest_profile_enabled() || ! self::order_contactable( 'whatsapp', $thread, self::TEAM ) ) {
			return false;
		}
		$chat = self::chat()->get( $thread, self::TEAM );
		$who = self::seat_identity( $thread );
		$order = wc_get_order( $id );
		return $chat && $who && $order instanceof \WC_Order && 'bsc-whatsapp' === $order->get_created_via()
			&& 0 === (int) $order->get_customer_id() && $thread === $order->get_meta( '_bsc_chat_thread_id' )
			&& $chat->generation === (int) $order->get_meta( '_bsc_chat_generation' )
			&& preg_match( '/^\+?57(3[0-9]{9})$/D', $who['sender'], $match )
			&& hash_equals( $match[1], (string) $order->get_billing_phone() );
	}

	private static function wa_guest_profile(): WooGuestProfile {
		return new WooGuestProfile(
			self::db(),
			hash( 'sha256', 'bsc-chat-wa-profile|' . wp_salt( 'auth' ) ),
			self::wa_guest_profile_enabled( ... ),
			static fn( string $thread, int $order ): bool => self::wa_guest_order( $thread, $order )
				&& self::on_paid()->confirmed_for( $thread, self::TEAM, $order ),
			static fn( string $to, string $subject, string $body ): bool => (bool) wp_mail( $to, $subject, $body ),
			home_url( WooGuestProfile::PATH )
		);
	}

	private static function wa_identity_turn( Conversation $thread, #[SensitiveParameter] string $text, array $history ): ?string {
		$now = self::clock()->now()->getTimestamp();
		$reply = WhatsAppLink::answer( $thread, $history, $now );
		if ( ! $reply && ! WhatsAppLink::requested( $text ) ) {
			return null;
		}
		if ( ! self::wa_identity_enabled() || ! self::order_contactable( 'whatsapp', $thread->id, $thread->team_id ) || isset( $reply['review'] ) ) {
			return self::review_order( $thread );
		}
		$verified = null !== self::link_threads()->recognise( $thread->id );
		if ( ! $reply ) {
			return $verified ? self::order_reply( $thread, WhatsAppLink::LINKED )
				: self::order_reply( $thread, WhatsAppLink::ASK, event: WhatsAppLink::marker( $thread, $now ) );
		}
		$cart = null === $reply['cart'] ? null : self::carts()->current( $thread->id );
		if ( $cart?->id !== $reply['cart'] || $cart?->version !== $reply['version'] ) {
			return self::review_order( $thread );
		}
		if ( ! $verified && isset( $reply['email'] ) ) {
			$identity = new WhatsAppIdentity(
				self::wa_identity_store()->issue( ... ),
				static fn( string $to, string $subject, string $body ): bool =>
					null !== WhatsAppVerificationRoute::customer( $to ) && (bool) wp_mail( $to, $subject, $body ),
				home_url( WhatsAppVerificationRoute::PATH )
			);
			$identity->request( $thread->id, $thread->version, $reply['email'] );
			return self::order_reply( $thread, WhatsAppLink::CHECK, event: WhatsAppLink::marker( $thread, $now, $cart, 'check' ) );
		}
		if ( ! $verified ) {
			return self::review_order( $thread );
		}
		if ( ! $cart ) {
			return self::order_reply( $thread, WhatsAppLink::LINKED );
		}
		$buyer = self::whatsapp_buyer( $thread );
		return $buyer && ! $buyer->needs_email()
			? self::order_reply( $thread, WhatsAppCheckout::START, event: WhatsAppCheckout::start( $thread, $cart, $now, $buyer->binding() ) )
			: self::review_order( $thread );
	}

	/** La revisión y el mensaje de pago se comprometen junto con el pedido. */
	private static function whatsapp_checkout_turn( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		if ( ! self::whatsapp_checkout_enabled() || 'whatsapp' !== self::thread_channel( $thread->id ) ) {
			return null;
		}
		try {
			$history = self::chat()->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - 80 ) );
			if ( null === WhatsAppCheckout::pending( $history ) ) {
				return self::wa_identity_turn( $thread, $text, $history );
			}
			// Un cambio inequívoco vuelve al cotizador. La nueva versión exige otra aprobación.
			if ( preg_match( '/^(?:agrega|añade|quita|mejor dos|cambia la cantidad)\b/iu', trim( $text ) )
				&& null !== self::selection_proposal( $thread, $text, false ) ) {
				return null;
			}
			$result = self::work()->run(
				static function () use ( $thread, $history ): string {
					self::work()->lock( 'wa_checkout:' . $thread->id );
					$current = self::chat()->get( $thread->id, $thread->team_id );
					if ( ! $current || ! $current->accepts_bot_reply( $thread->generation, $thread->version ) ) {
						return 'discarded';
					}
					$cart = self::carts()->current( $thread->id );
					$buyer = self::whatsapp_buyer( $current );
					if ( null === $cart || null === $buyer ) {
						return 'review';
					}
					$out = WhatsAppCheckout::advance(
						$current, $cart, $history, self::clock()->now()->getTimestamp(), $buyer->binding(), $buyer->needs_email(),
						static fn( array $fields ): array => $buyer->price( $cart, $fields ),
						static fn( array $fields, array $summary ): int => 'simulation' === self::$mode ? 0 :
							\BSC_DB_Lock::within_existing_transaction(
								static fn(): int => $buyer->place( $cart, $fields, $summary, self::order_store(), $current->generation )
							),
						$buyer->saved_shipping(),
						// VT11/QA12: el canje de Bubble Points solo se compone con `BSC_CHAT_POINTS_REDEEM` encendida.
						self::points_redemption( $current->id )
					);
					if ( isset( $out['review'] ) ) {
						return 'review';
					}
					if ( isset( $out['event'] ) ) {
						$current = self::chat()->append( $thread->id, $thread->team_id, new Message( $current->sequence_no + 1, 'system', 'event', $out['event'], Delivery::Internal ), $current->version );
					}
					$kind = 'text';
					if ( isset( $out['order'] ) ) {
						$kind = $out['order'] > 0 ? 'link' : 'text';
						$out['text'] = $out['order'] > 0 ? 'wompi-' . $out['order'] : 'Simulación · Aquí recibirías el enlace directo a Wompi. No se creó un pedido real ni se hizo un cobro.';
					}
					$next = self::chat()->append( $thread->id, $thread->team_id, new Message( $current->sequence_no + 1, 'bot', $kind, $out['text'], Delivery::Pending ), $current->version );
					( self::say() )( $next );
					return 'pending';
				}
			);
		} catch ( Throwable ) {
			$result = 'review';
		}
		return 'review' === $result ? self::review_order( $thread ) : $result;
	}

	/**
	 * Canje de Bubble Points de la revisión del pedido (VT11). Apagado (`BSC_CHAT_POINTS_REDEEM`) o sin el plugin de puntos
	 * devuelve null y `WhatsAppCheckout::advance()` se comporta como antes. La clienta es la verificada del hilo, nunca un texto.
	 *
	 * @param string $thread_id Hilo del turno.
	 */
	private static function points_redemption( string $thread_id ): ?ChatRedemption {
		if ( ! ChatPointsRedeemer::enabled() ) {
			return null;
		}
		return ChatPointsRedeemer::use_case(
			static fn(): ?int => self::link_threads()->recognise( $thread_id ),
			static fn(): array => self::points_source()->tiers()
		);
	}

	/** Autorización explícita por canal y tema, también al entregar el enlace o una guía. */
	private static function shopping_automatic( string $channel ): bool {
		if ( ! self::shopping_enabled() || ! in_array( $channel, array( 'web', 'whatsapp', 'instagram' ), true ) ) {
			return false;
		}
		$config = self::config()->published( self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL );
		if ( null === $config ) {
			return 'simulation' === self::$mode && self::simulated_drafted();
		}
		return PublicationChecks::safe( $config ) && 'auto' === $config['mode'] && in_array( $channel, $config['channels'], true )
			&& in_array( 'catalog', $config['topics'], true );
	}

	/**
	 * «Quiero comprar X» o «dos limpiadores y un tónico» abre la cotización con todas las líneas.
	 *
	 * Devuelve las líneas por cotizar (`quote`): `AssistCheckout` las cotiza en su transacción, las ofrece a la clienta y espera su «sí». Con una
	 * cotización viva devuelve el cambio de cantidades o el «quita» como propuesta de referencias. Si algo es dudoso no hace nada y el turno sigue su flujo.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return array<string,mixed>|null
	 */
	private static function selection_proposal( Conversation $thread, #[\SensitiveParameter] string $text, bool $demo ): ?array {
		if ( self::whatsapp_checkout_enabled() && 'whatsapp' === self::thread_channel( $thread->id ) ) {
			$chosen = Application\Sales\WhatsAppOptions::selection(
				$thread, self::carts()->current( $thread->id ), $text, self::clock()->now()->getTimestamp(),
				static fn(): array => self::chat()->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - 8 ) )
			);
			if ( null !== $chosen ) {
				return $chosen;
			}
		}
		// VENTA03: varias líneas, variantes y cantidades. El texto solo aporta cantidades y nombres; la oferta, el precio y las existencias
		// salen del catálogo y de `can_fulfill`. Una línea dudosa, agotada o sin existencias suficientes no cotiza nada: el turno sigue su flujo.
		$catalog = new BscCatalog();
		$builder = new BuildSelection(
			$catalog,
			static function ( string $query ) use ( $catalog, $demo ): array {
				$offers = $catalog->search_with_availability( $query );
				return $demo && array() === $offers ? $catalog->search_with_availability( SimulatedAssistant::catalog_alias( $query ) ) : $offers;
			},
			static fn( ProductOffer $offer, int $quantity ): bool => self::can_fulfill( $offer, $quantity )
		);
		// Con una cotización viva, un cambio de cantidad o un «quita» sube su versión e invalida la aprobación anterior. No se escribe nada aquí:
		// `AssistCheckout` cotiza dentro de su transacción, tras comprobar que el bot aún responde.
		return $builder->proposal( self::carts()->current( $thread->id ), $text, BuildSelection::requested( $text ) || ( $demo && 'buy' === SimulatedAssistant::topic( $text ) ) );
	}

	/**
	 * Página pública de revisión y canje del enlace de compra.
	 *
	 * @throws RuntimeException Si la tienda o la clave del módulo no están disponibles.
	 */
	private static function cart_page(): CartPage {
		$page = self::once(
			'cart_page',
			static function (): CartPage {
				$key = (string) Secrets::get( 'encryption' );
				if ( '' === $key ) {
					throw new RuntimeException( 'cart_page_unavailable' );
				}
				$redeem = new RedeemCart(
					new RedeemLinks( self::db(), self::work(), self::describe( ... ) ),
					new WooCheckout(),
					new BscCatalog(),
					self::clock()
				);
				return new CartPage(
					$redeem,
					static fn(): bool => self::checkout_link_on(),
					new WooCheckout(),
					static function ( string $session ): bool {
						// Límite por sesión de tienda: 30 intentos cada 5 minutos.
						$name = 'bsc_chat_redeem_' . substr( $session, 0, 32 );
						$hits = (int) get_transient( $name );
						if ( $hits >= 30 ) {
							return false;
						}
						set_transient( $name, $hits + 1, 300 );
						return true;
					},
					hash_hmac( 'sha256', 'cart-page', $key ),
					self::redeem_base(),
					(string) wc_get_checkout_url(),
					dirname( __DIR__ ) . '/views/cart-review.php',
					function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled() ? ( new WooCheckout() )->apply_coupon( ... ) : null
				);
			}
		);
		return $page instanceof CartPage ? $page : throw new RuntimeException( 'cart_page_unavailable' );
	}

	/**
	 * Contexto de página y carrito del chat web (WEB03), con la sesión de tienda de la petición.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function web_cart_controller(): WebCartController {
		$controller = self::once(
			'web_cart_controller',
			static function (): WebCartController {
				$woo      = new WooSessionCart();
				$clock    = self::clock();
				$sessions = self::web_sessions();
				$crypto   = self::crypto();
				$context  = self::page_context();
				$add      = new AddToCart(
					$woo,
					new BscCatalog(),
					$clock,
					static fn( string $data ): string => bin2hex( $crypto->fingerprint( $data, 'web_cart_ticket' ) ),
					static fn( string $subject ): bool => $sessions->hit( 'cartkey', $subject, 1, 30 )
				);
				// VENTA06: la acción de checkout del widget solo existe con el enlace de compra encendido y la clave del módulo.
				$action = null;
				if ( self::checkout_link_on() && null !== Secrets::get( 'encryption' ) ) {
					$redeem = new RedeemCart( new RedeemLinks( self::db(), self::work(), self::describe( ... ) ), new WooCheckout(), new BscCatalog(), $clock );
					$web    = self::web_channel();
					$action = new CheckoutAction(
						static fn( string $sid, int $after, int $before, int $limit ): array => $web->recent( $sid, $after, $before, $limit ),
						static fn( string $token ): bool => Redemption::UNAVAILABLE !== $redeem->preview( $token )->status,
						static fn( string $subject ): bool => $sessions->hit( 'cartclick', $subject, 1, 30 ),
						$clock,
						self::redeem_base(),
						self::web_payment_url( ... )
					);
				}
				return new WebCartController(
					$sessions,
					$context,
					$add,
					static fn(): bool => self::web_on(),
					static function (): ?string {
						$ip = self::web_remote_ip();
						return is_string( $ip ) ? $ip : null;
					},
					array(),
					null,
					null,
					null,
					null,
					$action,
					new WebNudge(
						new NudgeRules( static fn( string $template, array $vars ): string => self::copy()->render( $template, $vars ) ),
						( new WooNudgeFacts() )(...),
						static fn(): bool => self::web_on() && ! self::web_bot_paused()
					)
				);
			}
		);
		return $controller instanceof WebCartController ? $controller : throw new RuntimeException( 'web_cart_controller_unavailable' );
	}

	/**
	 * Interruptor de la posventa conectada (CON04): aviso de pago, guía, pregunta de entrega, cambio de dirección, reenvío del enlace
	 * y reconocimiento de la clienta verificada.
	 *
	 * Apagado por defecto (`BSC_CHAT_POSTSALE`). Apagado, o con el chat apagado, no se cuelga ningún gancho del tema ni se hace
	 * ningún barrido: Wompi, los pedidos y los correos son los de siempre.
	 */
	private static function postsale_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_POSTSALE', $invalid );
	}

	/**
	 * Cuelga los ganchos del tema de la posventa, una sola vez y solo con el interruptor encendido.
	 *
	 * También fija `bsc_chat_tracking_activated_at` la primera vez: sin esa marca el barrido de guías no avisa a nadie, y con ella
	 * encender el aviso no despierta pedidos antiguos (POS01).
	 */
	private static function connect_postsale(): void {
		if ( ! function_exists( 'add_action' ) || ! self::postsale_on() ) {
			return;
		}
		try {
			$once = self::once(
				'postsale_connected',
				static function (): bool {
					if ( function_exists( 'get_option' ) && function_exists( 'add_option' ) && false === get_option( 'bsc_chat_tracking_activated_at' ) ) {
						add_option( 'bsc_chat_tracking_activated_at', (string) time(), '', false );
					}
					add_action( 'bsc_wompi_payment_verified', array( self::class, 'on_payment_verified' ), 20, 1 );
					add_action( 'woocommerce_order_refunded', array( self::class, 'on_order_refunded' ), 95, 1 );
					add_action( 'bsc_order_tracking_saved', array( self::class, 'on_tracking_saved' ), 10, 2 );
					if ( self::ship_on() ) {
						// ENV01: la conciliación corre antes del aviso de la guía (prioridad 10) para que una revisión lo suspenda.
						add_action( 'bsc_order_tracking_saved', array( self::class, 'on_ship_guide' ), 5, 1 );
						add_action( 'woocommerce_order_status_processing', array( self::class, 'on_ship_order' ), 30, 1 );
						add_action( 'bsc_wompi_payment_verified', array( self::class, 'on_ship_order' ), 30, 1 );
					}
					add_action( 'woocommerce_order_status_processing', array( self::class, 'on_cod_order' ), 20, 1 );
					add_action( 'woocommerce_order_status_on-hold', array( self::class, 'on_cod_order' ), 20, 1 );
					add_action( 'bsc_order_tracking_saved', array( self::class, 'on_cod_order' ), 20, 1 );
					add_action( 'bsc_address_change_validated', array( self::class, 'on_address_validated' ), 10, 2 );
					return true;
				}
			);
			unset( $once );
		} catch ( Throwable $error ) {
			self::contain( 'postsale_unavailable' );
		}
	}

	/**
	 * Gancho `bsc_wompi_payment_verified` (prioridad 20): confirma el pago a la clienta una sola vez (SALE05).
	 *
	 * Atrapa todo: una falla del chat nunca rompe la conciliación del pago. El barrido de `periodic()` reintenta lo que falte.
	 *
	 * @param mixed $order_id Pedido que Wompi acaba de verificar.
	 */
	public static function on_payment_verified( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::postsale_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::reconcile_order()->paid( (int) $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'paid_unavailable' );
		}
		// PAGO02: pago verificado sobre una reserva ya liberada y sin existencia: se detiene el despacho y se abre caso. Aparte de la
		// conciliación: una falla de una no impide la otra, y ninguna reembolsa.
		if ( self::cod_on() ) {
			try {
				self::confirm_cod()->late_payment( (int) $order_id );
				self::$dirty = true;
			} catch ( Throwable $error ) {
				self::contain( 'cod_unavailable' );
			}
		}
	}

	/**
	 * Engancha una sola vez el filtro de pasarelas de la contraentrega, solo si la opción `bsc_chat_cod_gate` vale 1 (se lee una vez
	 * por arranque). Independiente de la posventa y del módulo; con la opción apagada no registra ningún gancho.
	 */
	private static function connect_cod_gate(): void {
		if ( self::$cod_gate_hooked || ! function_exists( 'add_filter' ) || ! function_exists( 'get_option' ) || '1' !== (string) get_option( 'bsc_chat_cod_gate', '0' ) ) {
			return;
		}
		if ( function_exists( 'has_filter' ) && false !== has_filter( 'woocommerce_available_payment_gateways', array( self::class, 'filter_cod_gateway' ) ) ) {
			self::$cod_gate_hooked = true;
			return;
		}
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'filter_cod_gateway' ), 30, 1 );
		self::$cod_gate_hooked = true;
	}

	/**
	 * Ganchos de pedido y de guía guardada: pregunta la confirmación de contraentrega. Idempotente; el barrido es la red.
	 *
	 * @param mixed $order_id Pedido.
	 */
	public static function on_cod_order( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::cod_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::confirm_cod()->handle( (int) $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'cod_unavailable' );
		}
	}

	/**
	 * Filtro de pasarelas de WooCommerce: con la compuerta `bsc_chat_cod_gate` encendida, la contraentrega solo se ofrece si hay
	 * confirmación configurada (`ConfirmCod::offered`). Sin la compuerta no toca nada: la tienda sigue como estaba.
	 *
	 * @param mixed $gateways Pasarelas disponibles.
	 * @return mixed
	 */
	public static function filter_cod_gateway( mixed $gateways ): mixed {
		if ( ! is_array( $gateways ) || ! isset( $gateways['cod'] ) || ! function_exists( 'get_option' ) || '1' !== (string) get_option( 'bsc_chat_cod_gate', '0' ) ) {
			return $gateways;
		}
		try {
			if ( ! self::cod_on() || ! self::confirm_cod()->offered() ) {
				unset( $gateways['cod'] );
			}
		} catch ( Throwable $error ) {
			unset( $gateways['cod'] );
		}
		return $gateways;
	}

	/**
	 * Gancho `woocommerce_order_refunded` (PAGO01): asienta la devolución en el libro, una vez por devolución. No envía mensajes.
	 *
	 * @param mixed $order_id Pedido devuelto, parcial o totalmente.
	 */
	public static function on_order_refunded( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::postsale_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::reconcile_order()->refunded( (int) $order_id );
		} catch ( Throwable $error ) {
			self::contain( 'refund_ledger_unavailable' );
		}
	}

	/**
	 * Gancho `bsc_order_tracking_saved`: avisa la guía guardada en Pedidos BSC (POS01).
	 *
	 * @param mixed $order_id Pedido.
	 * @param mixed $digest Huella del código y el enlace guardados.
	 */
	public static function on_tracking_saved( mixed $order_id, mixed $digest = '' ): void {
		if ( ! is_numeric( $order_id ) || ! self::postsale_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::on_tracking()->handle( (int) $order_id, is_string( $digest ) ? $digest : '' );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'tracking_unavailable' );
		}
	}

	/**
	 * Gancho `bsc_order_tracking_saved` (prioridad 5, ENV01): concilia la guía guardada antes de que `on_tracking_saved` la avise.
	 *
	 * @param mixed $order_id Pedido.
	 */
	public static function on_ship_guide( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::ship_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::prepare_shipment()->reconcile( (int) $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'shipment_unavailable' );
		}
	}

	/**
	 * Ganchos de pedido en proceso y pago verificado (ENV01): prepara el despacho si el pedido ya es apto.
	 *
	 * @param mixed $order_id Pedido.
	 */
	public static function on_ship_order( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::ship_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::prepare_shipment()->prepare( (int) $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'shipment_unavailable' );
		}
	}

	/**
	 * Interruptor de la preparación del despacho (ENV01): necesita la posventa encendida y la opción `bsc_chat_ship_prepare_on` en
	 * `1`. Apagado no se cuelga ningún gancho ni corre el barrido.
	 */
	private static function ship_on(): bool {
		return self::postsale_on() && function_exists( 'get_option' ) && '1' === (string) get_option( 'bsc_chat_ship_prepare_on', '0' );
	}

	/**
	 * Preparación del despacho (ENV01). La transportadora es la de ensayo: sin un adaptador real (`live()`) y sin la opción
	 * `bsc_chat_carrier_contract_confirmed` en `1` el modo es manual y la guía la ingresa una persona en Pedidos BSC.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function prepare_shipment(): PrepareShipment {
		$service = self::once(
			'prepare_shipment',
			static fn(): PrepareShipment => new PrepareShipment(
				self::delivery(),
				DeliveryStore::carrier(),
				static fn(): bool => self::ship_on(),
				static fn(): bool => function_exists( 'get_option' ) && '1' === (string) get_option( 'bsc_chat_carrier_contract_confirmed', '0' )
			)
		);
		return $service instanceof PrepareShipment ? $service : throw new RuntimeException( 'shipment_unavailable' );
	}

	/**
	 * Gancho `bsc_address_change_validated`: bodega validó la dirección, así que la solicitud queda atendida (NEG03).
	 *
	 * @param mixed $order_id Pedido.
	 * @param mixed $request_id Solicitud que bodega validó.
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	public static function on_address_validated( mixed $order_id, mixed $request_id = 0 ): void {
		if ( ! is_numeric( $order_id ) || ! is_numeric( $request_id ) || (int) $request_id < 1 || ! self::postsale_on() ) {
			return;
		}
		try {
			self::schema_guard();
			$thread = self::address_requests()->thread_of( (int) $request_id );
			if ( null !== $thread ) {
				self::change_address()->resolve_request( $thread, self::TEAM, (int) $request_id );
			}
		} catch ( Throwable $error ) {
			self::contain( 'address_unavailable' );
		}
	}

	/**
	 * Interruptor de la fidelización (CRM02): la herramienta de puntos del asistente lee los cupones de canje y los tramos.
	 *
	 * Apagado por defecto (`BSC_CHAT_LOYALTY`). Apagado, o con el chat apagado, la herramienta sigue siendo la de siempre: saldo sin
	 * vencimientos ni tramos.
	 */
	private static function loyalty_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_LOYALTY', $invalid );
	}

	/**
	 * Lectura de cupones de canje y tramos de Bubble Points.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function points_source(): PointsSource {
		$source = self::once( 'points_source', static fn(): PointsSource => new PointsSource( self::db(), dirname( __DIR__, 2 ) . '/bubble-points/config/coupons.php' ) );
		return $source instanceof PointsSource ? $source : throw new RuntimeException( 'points_unavailable' );
	}

	/**
	 * Interruptor del aviso de reserva de talleres (TAL02): confirma o avisa del vencimiento por el chat.
	 *
	 * Apagado por defecto (`BSC_CHAT_WORKSHOPS`). Apagado, o con el chat apagado, no se cuelga ningún gancho: Talleres, sus correos y
	 * el cupo son los de siempre. Talleres decide el cupo; el chat solo lee el estado y avisa.
	 */
	private static function workshops_on(): bool {
		if ( 'off' === self::$mode ) {
			return false;
		}
		$invalid = array();
		return self::flag( 'BSC_CHAT_WORKSHOPS', $invalid );
	}

	/**
	 * Cuelga, una sola vez, los ganchos de pedido que dispara Talleres, con prioridad 20 (después de su sincronización, que corre a 10).
	 *
	 * Un pedido sin marca de hilo (`_bsc_chat_thread_id`) se ignora sin escribir nada: hoy ningún flujo la pone (ver OPS04).
	 */
	private static function connect_workshops(): void {
		if ( ! function_exists( 'add_action' ) || ! self::workshops_on() ) {
			return;
		}
		try {
			self::once(
				'workshops_connected',
				static function (): bool {
					foreach ( array( 'woocommerce_order_status_changed', 'woocommerce_payment_complete', 'bsc_wompi_payment_verified', 'woocommerce_order_refunded', 'bsc_workshops_expire_order', 'bsc_workshops_retry_order' ) as $hook ) {
						add_action( $hook, array( self::class, 'on_workshop_order' ), 20, 1 );
					}
					return true;
				}
			);
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
	}

	/**
	 * Cuelga, una sola vez, los ganchos que copian al pedido el hilo que armó el carrito de taller (CNX03).
	 *
	 * Sin esto Talleres confirma el cupo pero el chat nunca sabe a quién avisar. Con la bandera apagada no cuelga nada.
	 */
	private static function connect_workshop_checkout(): void {
		if ( ! function_exists( 'add_action' ) || ! self::workshops_on() ) {
			return;
		}
		try {
			self::once(
				'workshop_checkout_connected',
				static function (): bool {
					add_action( 'woocommerce_checkout_create_order', array( self::class, 'on_workshop_checkout' ), 20, 1 );
					add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'on_workshop_checkout_saved' ), 20, 1 );
					return true;
				}
			);
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
	}

	/**
	 * Asistencia por QR y entrega de kit de los talleres (TAL05), con la misma bandera `BSC_CHAT_WORKSHOPS`.
	 *
	 * Cuelga la página pública del personal (`<tienda>/bsc-taller/`) y la pantalla oculta de wp-admin que cura el kit y emite el
	 * enlace del QR. El arranque no toca la base ni WooCommerce: los servicios se construyen cuando la petición es de esas rutas.
	 * Con la bandera apagada no cuelga nada y los datos ya guardados se conservan.
	 */
	private static function connect_workshop_attendance(): void {
		if ( ! function_exists( 'add_action' ) || ! self::workshops_on() ) {
			return;
		}
		try {
			self::once(
				'workshop_attendance_connected',
				static function (): bool {
					add_action( 'template_redirect', array( self::class, 'serve_workshop_page' ), 0, 0 );
					add_action( 'admin_menu', array( self::class, 'workshop_admin_menu' ), 31, 0 );
					return true;
				}
			);
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
	}

	/**
	 * Código de la ruta del personal: vacío para la ruta del formulario, el código para la vista, nulo si la ruta no es de esta página.
	 *
	 * @param string $path Ruta de la petición, sin consulta.
	 */
	public static function workshop_route_code( #[SensitiveParameter] string $path ): ?string {
		$base = rtrim( (string) wp_parse_url( self::workshop_page_url(), PHP_URL_PATH ), '/' );
		if ( $path === $base || $path === $base . '/' ) {
			return '';
		}
		if ( 1 === preg_match( '~^' . preg_quote( $base . '/', '~' ) . '([A-Za-z0-9_-]{60,240})/?$~D', $path, $found ) ) {
			return $found[1];
		}
		return null;
	}

	/** Atiende `<tienda>/bsc-taller/…` y termina. Fuera de esa ruta no hace nada ni toca la base. */
	public static function serve_workshop_page(): void {
		if ( ! self::workshops_on() || ! function_exists( 'home_url' ) ) {
			return;
		}
		$path = rawurldecode( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$code = self::workshop_route_code( $path );
		if ( null === $code ) {
			return;
		}
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$post   = array();
		if ( 'POST' === $method ) {
			$code = '';
			foreach ( array( 'code', 'csrf', 'present', 'action' ) as $field ) {
				if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- El desafío lo valida `WorkshopPage` antes de actuar.
					$post[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security
				}
			}
		}
		$headers = array();
		foreach ( array(
			'origin'         => 'HTTP_ORIGIN',
			'sec-fetch-site' => 'HTTP_SEC_FETCH_SITE',
		) as $name => $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$headers[ $name ] = strtolower( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security
			}
		}
		try {
			self::schema_guard();
			$out = self::workshop_page()->handle( 'HEAD' === $method ? 'GET' : $method, $code, $post, $headers, (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
			$out = array(
				'status'  => 503,
				'headers' => array( 'Cache-Control' => 'no-store, max-age=0' ),
				'body'    => '',
			);
		}
		status_header( $out['status'] );
		foreach ( $out['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( 'HEAD' !== $method ) {
			echo $out['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- HTML armado por `WorkshopPage` con esc_html y esc_attr.
		}
		exit;
	}

	/** Pantalla oculta de wp-admin: kit de cada sesión y enlace del QR de un pedido. */
	public static function workshop_admin_menu(): void {
		if ( ! function_exists( 'add_submenu_page' ) ) {
			return;
		}
		add_submenu_page( '', 'Taller: kit y asistencia', 'Taller: kit y asistencia', 'bsc_chat_orders', 'bsc-chat-taller', array( self::class, 'workshop_admin_page' ) );
	}

	/** Dibuja la pantalla y atiende sus formularios (desafío y permiso propios de cada uno). */
	public static function workshop_admin_page(): void {
		if ( ! current_user_can( 'bsc_chat_orders' ) ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta pantalla.', 'bsc' ), '', array( 'response' => 403 ) );
		}
		$notice = '';
		try {
			self::schema_guard();
			$workshop = isset( $_GET['workshop'] ) ? absint( wp_unslash( $_GET['workshop'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- Solo selecciona qué mostrar.
			$slot     = isset( $_GET['slot'] ) ? sanitize_text_field( wp_unslash( $_GET['slot'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$kits     = self::workshop_kits();
			if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['bsc_action'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$nonce  = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
				$action = sanitize_key( wp_unslash( $_POST['bsc_action'] ) );
				if ( 'kit' === $action ) {
					$rows   = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- WorkshopKits valida cada campo con una expresión exacta.
					$saved  = $kits->save( $workshop, $slot, array_values( array_filter( $rows, 'is_array' ) ), $nonce );
					$notice = 'saved' === $saved['status'] ? 'Kit guardado.' : 'No se guardó el kit (' . $saved['reason'] . ').';
				} elseif ( 'link' === $action && false !== wp_verify_nonce( $nonce, 'bsc_chat_workshop_link' ) ) {
					$notice = self::workshop_link_notice( isset( $_POST['order'] ) ? absint( wp_unslash( $_POST['order'] ) ) : 0 );
				} else {
					$notice = 'No se hizo nada: el desafío no es válido.';
				}
			}
			echo '<div class="wrap"><h1>Taller: kit y asistencia</h1>';
			if ( '' !== $notice ) {
				echo '<div class="notice notice-info"><p>' . wp_kses( $notice, array( 'code' => array(), 'strong' => array() ) ) . '</p></div>';
			}
			if ( $workshop > 0 && '' !== $slot && function_exists( 'bsc_workshops_settings' ) && isset( bsc_workshops_settings( $workshop )['slots'][ $slot ] ) ) {
				echo '<h2>Kit de la sesión</h2>';
				echo $kits->render( $workshop, $slot, wp_create_nonce( 'bsc_chat_workshop_kit' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML armado con htmlspecialchars.
			} else {
				echo '<p>Elige una sesión para curar su kit.</p><ul>';
				foreach ( function_exists( 'bsc_workshops_posts' ) ? bsc_workshops_posts( array( 'publish' ) ) : array() as $post ) {
					foreach ( (array) ( bsc_workshops_settings( (int) $post->ID )['slots'] ?? array() ) as $key => $info ) {
						$url = add_query_arg( array( 'page' => 'bsc-chat-taller', 'workshop' => (int) $post->ID, 'slot' => (string) $key ), admin_url( 'admin.php' ) );
						echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( (string) $post->post_title . ' · ' . (string) ( $info['label'] ?? $key ) ) . '</a></li>';
					}
				}
				echo '</ul>';
			}
			echo '<h2>Enlace del QR de un pedido</h2><form method="post"><input type="hidden" name="bsc_action" value="link"><input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'bsc_chat_workshop_link' ) ) . '">'
				. '<label>Pedido <input type="number" min="1" name="order"></label> <button class="button" type="submit">Generar enlace</button></form></div>';
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
			echo '<div class="wrap"><p>La pantalla no está disponible ahora.</p></div>';
		}
	}

	/**
	 * Enlace del QR de cada plaza confirmada y pagada del pedido. Solo lo emite quien tiene permiso sobre pedidos.
	 *
	 * @param int $order Pedido.
	 */
	private static function workshop_link_notice( int $order ): string {
		$read = ( new WorkshopCheckout( self::db() ) )->order( $order );
		if ( null === $read || '' === $read['thread_id'] ) {
			return 'Ese pedido no tiene un taller confirmado con el chat.';
		}
		$out = array();
		foreach ( $read['lines'] as $line ) {
			$code = self::check_in()->issue( $order, $read['thread_id'], $line['workshop_id'], $line['slot_key'] );
			if ( null !== $code ) {
				$out[] = esc_html( $line['title'] . ' · ' . $line['label'] ) . ': <code>' . esc_html( self::workshop_page_url() . $code ) . '</code>';
			}
		}
		return array() === $out ? 'Ese pedido no tiene plazas confirmadas y pagadas.' : implode( '<br>', $out );
	}

	/** URL limpia de la página del personal, con barra final. */
	private static function workshop_page_url(): string {
		return (string) home_url( '/' . WorkshopPage::SEGMENT . '/', 'https' );
	}

	/** Libro de asistencia y entregas de kit, con el inventario de WooCommerce y el registro de cambios de la misma transacción. */
	private static function workshop_ledger(): Attendance {
		$ledger = self::once(
			'workshop_ledger',
			static fn(): Attendance => new Attendance(
				self::db(),
				self::work(),
				static function ( int $product, ?int $variation, int $quantity, string $direction ): ?int {
					if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_update_product_stock' ) ) {
						throw new RuntimeException( 'woocommerce_unavailable' );
					}
					$item = wc_get_product( $variation ?? $product );
					if ( ! is_object( $item ) || ! method_exists( $item, 'managing_stock' ) ) {
						throw new RuntimeException( 'product_unavailable' );
					}
					if ( ! $item->managing_stock() ) {
						return null;
					}
					$owner = wc_get_product( (int) $item->get_stock_managed_by_id() );
					if ( ! is_object( $owner ) ) {
						throw new RuntimeException( 'product_unavailable' );
					}
					$level = wc_update_product_stock( $owner, $quantity, 'increase' === $direction ? 'increase' : 'decrease' );
					if ( ! is_numeric( $level ) ) {
						throw new RuntimeException( 'stock_update_failed' );
					}
					if ( 'decrease' === $direction && (int) $level < 0 && ! $owner->backorders_allowed() ) {
						throw new RuntimeException( 'out_of_stock' );
					}
					return (int) $level;
				},
				static fn( string $entity, string $reason, int $actor ) => self::audit()->append( new Change( self::TEAM, $entity, 1, self::clock()->now(), null, null, $actor > 0 ? $actor : null, $reason ) )
			)
		);
		return $ledger instanceof Attendance ? $ledger : throw new RuntimeException( 'workshops_unavailable' );
	}

	/** Caso de uso del QR y de la asistencia, con permiso de pedidos para el equipo del lanzamiento. */
	private static function check_in(): CheckIn {
		$check = self::once(
			'workshop_check_in',
			static function (): CheckIn {
				$ledger = self::workshop_ledger();
				return new CheckIn(
					new WorkshopCheckout( self::db() ),
					self::clock(),
					(string) Secrets::get( 'encryption' ),
					static fn(): bool => self::workshops_on(),
					static fn( int $user, int $team ): bool => self::TEAM === $team && $user === self::current_user() && self::policy()->holds( $user, 'bsc_chat_orders' ),
					static fn( int $order, int $workshop, string $slot ): ?array => $ledger->find( $order, $workshop, $slot ),
					static fn( int $order, int $workshop, string $slot, int $staff, int $present, int $at ): bool => $ledger->claim( $order, $workshop, $slot, $staff, $present, $at )
				);
			}
		);
		return $check instanceof CheckIn ? $check : throw new RuntimeException( 'workshops_unavailable' );
	}

	/** Curaduría del kit y entrega al personal. El kit vive en un metadato del taller, con bloqueo por taller. */
	private static function workshop_kits(): WorkshopKits {
		$kits = self::once(
			'workshop_kits',
			static function (): WorkshopKits {
				$meta = '_bsc_chat_workshop_kits';
				$read = static function ( int $workshop ) use ( $meta ): array {
					$map = json_decode( (string) get_post_meta( $workshop, $meta, true ), true );
					return is_array( $map ) ? $map : array();
				};
				return new WorkshopKits(
					new BscCatalog(),
					static fn(): bool => function_exists( 'current_user_can' ) && current_user_can( 'bsc_chat_configure' ),
					static fn( string $nonce ): bool => false !== wp_verify_nonce( $nonce, 'bsc_chat_workshop_kit' ),
					static function ( int $workshop, string $slot ) use ( $read ): array {
						$list = $read( $workshop )[ $slot ] ?? array();
						return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
					},
					static function ( int $workshop, string $slot, array $list ) use ( $read, $meta ): bool {
						return (bool) \BSC_DB_Lock::run(
							'workshop-kit:' . $workshop,
							static function () use ( $workshop, $slot, $list, $read, $meta ): bool {
								$map          = $read( $workshop );
								$map[ $slot ] = $list;
								$json         = wp_json_encode( $map );
								update_post_meta( $workshop, $meta, wp_slash( (string) $json ) );
								return $read( $workshop ) === $map;
							}
						);
					},
					static fn( int $workshop, string $slot ): bool => function_exists( 'bsc_workshops_settings' ) && isset( bsc_workshops_settings( $workshop )['slots'][ $slot ] ),
					static fn( int $product ): bool => (int) get_post_meta( $product, '_bsc_workshop_id', true ) > 0,
					self::check_in(),
					self::workshop_ledger(),
					self::clock(),
					static fn( string $nonce ): bool => false !== wp_verify_nonce( $nonce, 'bsc_chat_workshop_page' )
				);
			}
		);
		return $kits instanceof WorkshopKits ? $kits : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Página pública del personal con el QR. Solo personal con permiso sobre pedidos registra asistencia y entrega el kit.
	 *
	 * @throws RuntimeException Si la tienda o la clave del módulo no están disponibles.
	 */
	private static function workshop_page(): WorkshopPage {
		$page = self::once(
			'workshop_page',
			static function (): WorkshopPage {
				return new WorkshopPage(
					self::check_in(),
					static fn(): bool => self::workshops_on(),
					static function (): array {
						$user = self::current_user();
						return array(
							'user' => $user,
							'team' => $user > 0 ? self::TEAM : 0,
						);
					},
					static fn(): string => wp_create_nonce( 'bsc_chat_workshop_page' ),
					static fn( string $nonce ): bool => false !== wp_verify_nonce( $nonce, 'bsc_chat_workshop_page' ),
					static function ( string $key ): bool {
						// Límite por cliente: 60 intentos cada 5 minutos.
						$name = 'bsc_chat_workshop_' . substr( $key, 0, 32 );
						$hits = (int) get_transient( $name );
						if ( $hits >= 60 ) {
							return false;
						}
						set_transient( $name, $hits + 1, 300 );
						return true;
					},
					self::workshop_page_url(),
					get_template_directory_uri() . '/plugins/bsc-chat/assets/css/customer.css',
					self::workshop_kits()
				);
			}
		);
		return $page instanceof WorkshopPage ? $page : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Asistencia y kit de la titular de un correo confirmado por WordPress, para el exportador y el borrador de privacidad (TAL05).
	 *
	 * Busca los pedidos con ese correo de facturación. Con `$erase` marca los registros como borrados y conserva la clave de
	 * deduplicación; una fila ya borrada no se exporta. Nunca muestra quién del personal marcó.
	 *
	 * @param string $email Correo confirmado.
	 * @param bool   $erase Verdadero para borrar; falso para exportar.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	private static function privacy_workshop_rows( string $email, bool $erase ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		try {
			$orders = array();
			foreach ( wc_get_orders( array( 'limit' => 200, 'return' => 'ids', 'billing_email' => $email ) ) as $id ) {
				$orders[] = (int) $id;
			}
			if ( array() === $orders ) {
				return array();
			}
			$ledger = self::workshop_ledger();
			$rows   = $ledger->export( $orders );
			if ( $erase ) {
				$ledger->erase( $orders, self::now() );
				return array_map( static fn( array $row ): array => array( 'id' => 'erased-workshop-' . $row['kind'] . '-' . $row['order_id'] . '-' . $row['workshop_id'], 'label' => '', 'value' => '' ), $rows );
			}
			$out = array();
			foreach ( $rows as $row ) {
				$title = function_exists( 'get_the_title' ) ? (string) get_the_title( $row['workshop_id'] ) : '';
				$out[] = array(
					'id'    => 'workshop-' . $row['kind'] . '-' . $row['order_id'] . '-' . $row['workshop_id'] . '-' . $row['slot_key'],
					'label' => 'attendance' === $row['kind'] ? 'Asistencia a taller' : 'Kit de taller',
					'value' => ( '' === $title ? 'Taller ' . $row['workshop_id'] : $title ) . ' · sesión ' . $row['slot_key'] . ' · pedido ' . $row['order_id'] . ' · ' . $row['present'] . ' persona(s) · ' . gmdate( 'Y-m-d H:i', $row['at'] ) . ' UTC' . ( 'attendance' === $row['kind'] ? '' : ' · ' . $row['state'] ),
				);
			}
			return $out;
		} catch ( Throwable $error ) {
			self::contain( 'privacy_unavailable' );
			return array();
		}
	}

	/**
	 * Gancho de pedido de Talleres: avisa a la clienta lo que Talleres ya decidió. Atrapa todo: nunca rompe el pedido ni el pago.
	 *
	 * @param mixed $order_id Pedido.
	 */
	public static function on_workshop_order( mixed $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! self::workshops_on() ) {
			return;
		}
		try {
			self::schema_guard();
			self::on_booking()->handle( (int) $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
		self::announce_seats( (int) $order_id );
	}

	/**
	 * Pedido de taller recién creado (ruta clásica): copia el hilo del carrito. El pedido lo guarda WooCommerce después.
	 *
	 * @param mixed $order Pedido.
	 */
	public static function on_workshop_checkout( mixed $order ): void {
		self::bind_workshop_order( $order, false );
	}

	/**
	 * Pedido de taller creado por la API de bloques: copia el hilo y guarda.
	 *
	 * @param mixed $order Pedido.
	 */
	public static function on_workshop_checkout_saved( mixed $order ): void {
		self::bind_workshop_order( $order, true );
	}

	/**
	 * Vincula el pedido al hilo. Atrapa todo: nunca rompe el pago.
	 *
	 * @param mixed $order Pedido.
	 * @param bool  $save Guardarlo.
	 */
	private static function bind_workshop_order( mixed $order, bool $save ): void {
		if ( ! is_object( $order ) || ! self::workshops_on() ) {
			return;
		}
		try {
			( new WorkshopCheckout( self::db() ) )->bind_session( $order, $save );
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
	}

	/**
	 * Una plaza se liberó: avisa a la lista de espera, por orden de llegada y sin apartar nada.
	 *
	 * Agenda el borrador de cada espera a la que ya cabe su grupo y trata de entregarlo en el acto (`AnnounceSeats`). Lo que decide si
	 * sale es `NotifySeats::before_send` (permiso, baja, un aviso por persona y taller, cupo vigente) y después la política de salida
	 * de cada canal. Una compra confirmada cierra primero las esperas de ese hilo y taller. Atrapa todo: nunca rompe el pedido.
	 *
	 * @param int $order_id Pedido.
	 */
	private static function announce_seats( int $order_id ): void {
		try {
			$book = new WorkshopCheckout( self::db() );
			( new \BSC\Chat\Application\Workshops\AnnounceSeats(
				self::on_booking(),
				self::seat_notifier(),
				self::deliver_seat_notice(),
				static fn( string $key, callable $run ): mixed => \BSC_DB_Lock::run( $key, $run ),
				static function ( int $id ) use ( $book ): ?array {
					$order = $book->order( $id );
					return null === $order ? null : array(
						'thread_id' => $order['thread_id'],
						'workshops' => array_column( $order['lines'], 'workshop_id' ),
					);
				},
				$book->for_thread( ... ),
				self::ACCOUNT,
				self::TEAM
			) )->handle( $order_id );
			self::$dirty = true;
		} catch ( Throwable $error ) {
			self::contain( 'workshops_unavailable' );
		}
	}
	/**
	 * Lista de espera de talleres (TAL03) con el libro en `WorkshopCheckout` y la evidencia real de contacto.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function seat_notifier(): NotifySeats {
		$seats = self::once(
			'seat_notifier',
			static function (): NotifySeats {
				$book      = new WorkshopCheckout( self::db() );
				$followups = self::followup_store();
				return new NotifySeats(
					array(
						'owner'         => static fn( string $thread ): ?int => self::seat_user( $thread ),
						'subject'       => static fn( int $user, string $thread ): ?array => self::seat_subject( $user, $thread ),
						'wish'          => $book->wish( ... ),
						'save_wish'     => $book->save_wish( ... ),
						'move'          => $book->move( ... ),
						'waiting'       => static fn( array $scope, int $workshop ): array => $book->waiting( $scope, $workshop ),
						'promised'      => $book->promised( ... ),
						'person_wishes' => $book->person_wishes( ... ),
						'title'         => $book->title( ... ),
						'allows'        => static fn( string $channel, string $thread, int $team ): bool|string => self::seat_window( $thread ),
					),
					new \BSC\Chat\Infrastructure\Store\WorkshopCatalog(),
					$followups,
					new ScheduleFollowup( $followups, self::clock(), new ContactPolicy( 1 ), true ),
					self::seat_facts(),
					self::copy(),
					self::clock(),
					static fn(): bool => self::workshops_on()
				);
			}
		);
		return $seats instanceof NotifySeats ? $seats : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Evidencia de contacto del aviso de cupos: petición explícita, baja (BAJA01), canal y sesión web.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function seat_facts(): \BSC\Chat\Infrastructure\Store\WorkshopContactFacts {
		$facts = self::once(
			'seat_facts',
			static function (): \BSC\Chat\Infrastructure\Store\WorkshopContactFacts {
				$book = new WorkshopCheckout( self::db() );
				return new \BSC\Chat\Infrastructure\Store\WorkshopContactFacts(
					new ConsentStore( self::db(), self::work(), self::crypto() ),
					static fn( string $thread ): ?array => self::seat_identity( $thread ),
					static fn( string $thread ): bool => $book->requested( $thread, self::now(), \BSC\Chat\Infrastructure\Store\WorkshopContactFacts::ttl() ),
					static fn( string $thread ): bool => false
				);
			}
		);
		return $facts instanceof \BSC\Chat\Infrastructure\Store\WorkshopContactFacts ? $facts : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Plantillas de WhatsApp aprobadas para el aviso de cupo: solo `workshop_seat_available` y solo si Meta la tiene aprobada.
	 *
	 * Mientras no figure en las plantillas aprobadas de la configuración, la política no la admite y el aviso fuera de las 24 h
	 * no sale (queda `template_not_approved`). Para activarla: registrarla en Meta (FIN02) con `SeatTemplate` y añadirla a la lista.
	 *
	 * @return array<string,list<string>>
	 */
	private static function seat_templates(): array {
		$config = self::meta_config();
		$names  = array_keys( array_intersect_key( $config['templates'] ?? array(), array( \BSC\Chat\Application\Workshops\SeatTemplate::NAME => true ) ) );
		return array() === $names ? array() : array( \BSC\Chat\Application\Workshops\SeatTemplate::PURPOSE => $names );
	}

	/**
	 * Hechos reales de un aviso de cupo para la agenda de seguimientos: petición explícita, baja, atención y ventana del canal.
	 *
	 * @param array<string,mixed> $job Trabajo de agenda (`seat_notice`).
	 * @return array<string,mixed>
	 */
	private static function seat_job_facts( array $job ): array {
		$thread = (string) ( $job['thread_id'] ?? '' );
		$open   = self::seat_window( $thread );
		$read   = self::seat_facts()->facts( NotifySeats::FACTS, '', (string) ( $job['channel'] ?? '' ), array( 'aliases' => array( 'thread:' . $thread ) ) );
		return array(
			'evidence_complete'  => true,
			'exclusions_checked' => true,
			'authorized'         => true === $read['authorized'],
			'explicit_request'   => true === $read['authorized'],
			'withdrawn'          => true === $read['withdrawn'],
			'human_clear'        => true,
			'contact_available'  => true,
			'channel_allowed'    => true === $open || 'template' === $open,
			'template_allowed'   => true,
			'within_hours'       => true,
		);
	}

	/**
	 * Envía el aviso de cupo por la plantilla aprobada de WhatsApp. Sin cuenta, transporte o plantilla no toca la red.
	 *
	 * @param string               $thread Hilo.
	 * @param string               $name Plantilla.
	 * @param array<string,string> $variables Valores por nombre.
	 * @return string `sent`, `failed` o `uncertain`.
	 */
	private static function send_seat_template( string $thread, string $name, array $variables ): string {
		$who = self::seat_identity( $thread );
		if ( null === $who || 'whatsapp' !== $who['channel'] || $who['account'] !== self::channel_account( 'whatsapp' )
			|| \BSC\Chat\Application\Workshops\SeatTemplate::NAME !== $name
			|| self::ops()->state( self::ACCOUNT, self::TEAM, 'whatsapp' )['paused'] ) {
			return 'failed';
		}
		$adapter = self::adapter( 'whatsapp', $who['account'] );
		if ( ! $adapter instanceof TemplateSender ) {
			return 'failed';
		}
		$values = array();
		foreach ( \BSC\Chat\Application\Workshops\SeatTemplate::VARIABLES as $key ) {
			$values[] = (string) ( $variables[ $key ] ?? '' );
		}
		$facts = self::seat_facts()->facts( NotifySeats::FACTS, '', 'whatsapp', array( 'aliases' => array( 'thread:' . $thread ) ) );
		if ( ! $facts['authorized'] || $facts['withdrawn'] || $facts['issue_open'] || $who !== self::seat_identity( $thread )
			|| ( 'supervised' === self::$mode && ! self::meta_evidence_ready( 'whatsapp' ) ) ) {
			return 'failed';
		}
		try {
			$result = $adapter->send_template( $who['account'], $who['sender'], $name, $values );
		} catch ( \InvalidArgumentException ) {
			return 'failed';
		}
		return match ( $result->delivery ) {
			Delivery::Sent, Delivery::Delivered, Delivery::Read => 'sent',
			Delivery::Uncertain => 'uncertain',
			default             => 'failed',
		};
	}
	/**
	 * Identidad de un hilo, leída del servidor: canal, cuenta y remitente.
	 *
	 * @param string $thread Hilo.
	 * @return array{identity_id:string,channel:string,account:string,sender:string,team:int}|null
	 */
	private static function seat_identity( string $thread ): ?array {
		$db  = self::db();
		$row = $db->get_row(
			$db->prepare(
				"SELECT t.identity_id AS identity_id,i.channel AS channel,i.profile_cipher AS cipher FROM `{$db->prefix}bsc_chat_threads` t JOIN `{$db->prefix}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d",
				$thread,
				self::TEAM
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' === (string) $row['cipher'] || ! in_array( $row['channel'], array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			return null;
		}
		$profile = json_decode( self::crypto()->decrypt( (string) $row['cipher'], 'identity:' . $row['identity_id'] ), true );
		if ( ! is_array( $profile ) || ! is_string( $profile[0] ?? null ) || ! is_string( $profile[1] ?? null ) ) {
			return null;
		}
		return array(
			'identity_id' => (string) $row['identity_id'],
			'channel'     => (string) $row['channel'],
			'account'     => $profile[0],
			'sender'      => $profile[1],
			'team'        => self::TEAM,
		);
	}

	/**
	 * Número estable de la persona de un hilo para la lista de espera: sale de su identidad, nunca de lo que escriba.
	 *
	 * @param string $thread Hilo.
	 */
	private static function seat_user( string $thread ): ?int {
		$identity = self::seat_identity( $thread );
		return null === $identity ? null : max( 1, (int) hexdec( substr( str_replace( '-', '', $identity['identity_id'] ), 0, 12 ) ) );
	}

	/**
	 * Persona de la espera: clave seudónima y, como alias, el hilo del que `WorkshopContactFacts` lee la evidencia.
	 *
	 * @param int    $user Número de la persona.
	 * @param string $thread Hilo.
	 * @return array{person:string,email:string,user_id:int,aliases:list<string>}|null
	 */
	private static function seat_subject( int $user, string $thread ): ?array {
		$identity = self::seat_identity( $thread );
		if ( null === $identity || self::seat_user( $thread ) !== $user ) {
			return null;
		}
		return array(
			'person'  => hash( 'sha256', 'bsc-chat-workshop-wait|' . $identity['identity_id'] ),
			'email'   => '',
			'user_id' => 0,
			'aliases' => array( 'thread:' . $thread ),
		);
	}

	/**
	 * Si se puede escribir ya en el hilo: verdadero, o el motivo. La decide la misma política de salida que usa la entrega.
	 *
	 * @param string $thread Hilo.
	 */
	private static function seat_window( string $thread ): bool|string {
		$window = new \BSC\Chat\Application\Workshops\SeatWindow(
			self::delivery_policy( new ChannelPolicy( self::clock(), self::window_policies() ) ),
			self::chat(),
			static fn( string $id ): ?array => self::seat_identity( $id ),
			static fn( string $id ): array => self::window_events( $id ),
			static fn( string $sender ): bool => self::web_session_alive( $sender ),
			self::TEAM
		);
		$who = self::seat_identity( $thread );
		return null === $who ? 'identity_unknown' : $window( $who['channel'], $thread, self::TEAM );
	}

	/**
	 * Entrega del aviso de cupo: escribe el texto aprobado en el hilo y lo encola. La salida real la decide `DeliverMessage`.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function deliver_seat_notice(): \BSC\Chat\Application\Workshops\DeliverSeatNotice {
		$deliver = self::once(
			'deliver_seat_notice',
			static function (): \BSC\Chat\Application\Workshops\DeliverSeatNotice {
				$book = new WorkshopCheckout( self::db() );
				return new \BSC\Chat\Application\Workshops\DeliverSeatNotice(
					self::seat_notifier(),
					self::chat(),
					self::work(),
					self::clock(),
					static function ( Conversation $thread ): void {
						self::replies()->enqueue_bot( $thread );
					},
					$book->note( ... ),
					static fn( array $scope, string $thread, string $name, array $variables ): string => self::send_seat_template( $thread, $name, $variables )
				);
			}
		);
		return $deliver instanceof \BSC\Chat\Application\Workshops\DeliverSeatNotice ? $deliver : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Entrada a la lista de espera desde el chat («avísame si se libera un cupo»).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function seat_requests(): \BSC\Chat\Application\Workshops\RequestSeatWait {
		$wait = self::once(
			'seat_requests',
			static function (): \BSC\Chat\Application\Workshops\RequestSeatWait {
				$book = new WorkshopCheckout( self::db() );
				return new \BSC\Chat\Application\Workshops\RequestSeatWait(
					self::seat_notifier(),
					self::copy(),
					$book->match_title( ... ),
					static function ( string $thread ): ?array {
						$identity = self::seat_identity( $thread );
						$user     = null === $identity ? null : self::seat_user( $thread );
						if ( null === $identity || null === $user ) {
							return null;
						}
						$read = self::seat_facts()->facts( NotifySeats::FACTS, '', $identity['channel'], array( 'aliases' => array( 'thread:' . $thread ) ) );
						return array(
							'channel'   => $identity['channel'],
							'user'      => $user,
							'withdrawn' => true === $read['withdrawn'],
						);
					},
					static fn( string $thread, int $workshop, int $seats ): bool => $book->record_request( $thread, $workshop, $seats, self::now() ),
					static fn(): bool => self::workshops_on()
				);
			}
		);
		return $wait instanceof \BSC\Chat\Application\Workshops\RequestSeatWait ? $wait : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Paso del turno de la clienta, antes del bot: la lista de espera de talleres y, después, la posventa.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null Resultado del turno, o nulo si el texto sigue su flujo normal.
	 */
	private static function after_sales_turn( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		if ( preg_match( '/^(?:quiero )?desvincular (?:mi |la )?cuenta(?: de bsc)?[.!]?$/iuD', trim( $text ) )
			&& 'whatsapp' === self::thread_channel( $thread->id ) ) {
			if ( ! self::wa_identity_store()->unlink( $thread->id, $thread->version ) ) {
				return 'discarded';
			}
			return self::order_contactable( 'whatsapp', $thread->id, $thread->team_id )
				? self::order_reply( $thread, 'Este chat ya no tiene acceso a tu cuenta. Tus pedidos siguen igual.' )
				: 'discarded';
		}
		$checkout = self::whatsapp_checkout_turn( $thread, $text );
		if ( null !== $checkout ) {
			return $checkout;
		}
		$wait = self::workshop_wait_reply( $thread, $text );
		if ( null !== $wait ) {
			return $wait;
		}
		return self::postsale_on() ? self::postsale_turn( $thread, $text ) : null;
	}

	/**
	 * «Avísame si se libera un cupo»: el servidor decide y redacta; la IA no interviene.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null `pending` si respondió, o nulo si el texto no es de esta lista.
	 */
	private static function workshop_wait_reply( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		if ( ! self::workshops_on() || ! \BSC\Chat\Application\Workshops\RequestSeatWait::asks( $text ) || ConversationState::Bot !== $thread->state ) {
			return null;
		}
		$answer = self::seat_requests()->handle(
			array(
				'account' => self::ACCOUNT,
				'team'    => self::TEAM,
			),
			$thread->id,
			$text
		);
		if ( null === $answer['text'] ) {
			return null;
		}
		self::work()->run(
			static function () use ( $thread, $answer ): void {
				$read = self::chat()->get( $thread->id, self::TEAM ) ?? throw new RuntimeException( 'thread_not_found' );
				$next = self::chat()->append( $thread->id, self::TEAM, new Message( $read->sequence_no + 1, 'bot', 'text', (string) $answer['text'], Delivery::Pending ), $read->version );
				self::replies()->enqueue_bot( $next );
			}
		);
		self::$dirty = true;
		return 'pending';
	}

	/**
	 * Aviso de reserva de taller (TAL02).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function on_booking(): OnBookingConfirmed {
		$booking = self::once(
			'on_booking',
			static fn(): OnBookingConfirmed => new OnBookingConfirmed( new WorkshopCheckout( self::db() ), self::chat(), self::work(), self::copy(), self::clock(), self::say(), static fn(): bool => self::workshops_on() )
		);
		return $booking instanceof OnBookingConfirmed ? $booking : throw new RuntimeException( 'workshops_unavailable' );
	}

	/**
	 * Lectura de pedidos de la posventa (guía, titularidad y marcas privadas).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function tracking_ledger(): Tracking {
		$ledger = self::once( 'tracking_ledger', static fn(): Tracking => new Tracking( self::db(), self::work() ) );
		return $ledger instanceof Tracking ? $ledger : throw new RuntimeException( 'tracking_unavailable' );
	}

	/**
	 * Lectura del cobro del pedido (SALE05).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function paid_ledger(): WooPaid {
		$ledger = self::once( 'paid_ledger', static fn(): WooPaid => new WooPaid( self::db(), self::work() ) );
		return $ledger instanceof WooPaid ? $ledger : throw new RuntimeException( 'paid_unavailable' );
	}

	/**
	 * Vínculo entre el pedido de la tienda y la cotización del chat, para el aviso de pago y el reenvío del enlace.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function order_store(): WooOrders {
		$orders = self::once( 'order_store', static fn(): WooOrders => new WooOrders( self::db(), self::work() ) );
		return $orders instanceof WooOrders ? $orders : throw new RuntimeException( 'orders_unavailable' );
	}

	/**
	 * Cierre que persiste el mensaje del bot de la posventa. Si el hilo quedó en espera dentro de un turno de la clienta (un caso
	 * recién abierto), el texto sale como cortesía de ese evento; fuera de un turno es un mensaje normal del bot.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function say(): Closure {
		return static function ( Conversation $thread ): void {
			if ( ConversationState::Waiting === $thread->state && null !== self::$turn_event ) {
				self::replies()->enqueue_courtesy( $thread, self::$turn_event );
			} else {
				self::replies()->enqueue_bot( $thread );
			}
			self::$dirty = true;
		};
	}

	/**
	 * Recuperación explícita de cobros y devoluciones de un rango de días de Bogotá (PAGO01), para `wp bsc-chat recover_payments`.
	 *
	 * Reconcilia con las mismas claves que el barrido diario (repetirla no duplica) y no avisa a ninguna clienta: no usa el aviso de
	 * pago. Escribe solo con la analítica encendida y deja constancia en la auditoría antes de empezar.
	 *
	 * @param string $from Primer día, `YYYY-MM-DD`.
	 * @param string $to Último día incluido, `YYYY-MM-DD`.
	 * @param bool   $apply Con `false` solo calcula.
	 * @return array<string,mixed> Conteos sin datos personales.
	 * @throws RuntimeException Si la analítica está apagada o el esquema no está listo.
	 * @throws InvalidArgumentException Si el rango no es válido o pasa de 90 días.
	 */
	public static function recover_payments( string $from, string $to, bool $apply ): array {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $from ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $to ) ) {
			throw new InvalidArgumentException( 'window' );
		}
		if ( ! self::analytics_on() ) {
			throw new RuntimeException( 'analytics_off' );
		}
		self::schema_guard();
		$zone  = new DateTimeZone( self::STORE_ZONE );
		$utc   = new DateTimeZone( 'UTC' );
		$stamp = static fn( DateTimeImmutable $at ): string => $at->setTimezone( $utc )->format( 'Y-m-d H:i:s.u' );
		$now   = self::clock()->now()->setTimezone( $utc );
		$start = new DateTimeImmutable( $from . ' 00:00:00', $zone );
		$end   = ( new DateTimeImmutable( $to . ' 00:00:00', $zone ) )->modify( '+1 day' );
		if ( $end > $now ) {
			$end = $now;
		}
		$reader = new WooOrderReader();
		$run    = new RecoverPayments(
			new ReconcilePayments( self::analytics_store(), $reader->paid_page( ... ), $reader->refunded_page( ... ) ),
			static fn( array $report ): int => self::reconcile_order()->observe( $report ),
			static fn( string $a, string $b ) => self::audit()->append( new Change( self::TEAM, 'payments_recover', 1, self::clock()->now(), null, null, self::current_user() > 0 ? self::current_user() : null, 'recover_' . substr( $a, 0, 10 ) . '_' . substr( $b, 0, 10 ) ) )
		);
		return $run->run( $stamp( $start ), $stamp( $end ), $stamp( $now ), $apply );
	}

	/**
	 * Conciliación del cobro y la devolución de un pedido (PAGO01): libro (solo con la analítica encendida) y aviso de pago.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function reconcile_order(): ReconcileOrder {
		$service = self::once(
			'reconcile_order',
			static function (): ReconcileOrder {
				$reader = new WooOrderReader();
				$none   = static fn(): array => array();
				return new ReconcileOrder(
					static fn( int $id ): ?array => $reader->order( $id ),
					self::analytics_on() ? new ReconcilePayments( self::analytics_store(), $none, $none ) : null,
					static fn( int $id ): string => self::on_paid()->handle( $id ),
					self::paid_ledger(),
					new WooPaymentReviews()
				);
			}
		);
		return $service instanceof ReconcileOrder ? $service : throw new RuntimeException( 'paid_unavailable' );
	}

	/**
	 * Aviso de pago confirmado (SALE05).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function on_paid(): OnPaid {
		$paid = self::once(
			'on_paid',
			static fn(): OnPaid => new OnPaid(
				self::paid_ledger(),
				self::order_store(),
				self::chat(),
				self::work(),
				self::copy(),
				self::say(),
				static fn(): bool => self::postsale_on(),
				static fn(): string => wp_generate_uuid4(),
				'COP',
				static fn( Conversation $thread ): bool => ! self::shopping_enabled() || self::order_contactable( self::thread_channel( $thread->id ), $thread->id, $thread->team_id ),
				self::wa_guest_order( ... )
			)
		);
		return $paid instanceof OnPaid ? $paid : throw new RuntimeException( 'paid_unavailable' );
	}

	/**
	 * Aviso de la guía (POS01). Sin permiso de texto automático se deja una sugerencia al equipo.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function on_tracking(): OnTracking {
		$tracking = self::once(
			'on_tracking',
			static fn(): OnTracking => new OnTracking(
				self::tracking_ledger(),
				self::chat(),
				self::work(),
				self::copy(),
				self::audit(),
				self::clock(),
				self::say(),
				static fn(): bool => self::postsale_on(),
				static fn( string $channel, string $id, int $team ): bool => self::shopping_enabled()
					? self::order_contactable( $channel, $id, $team )
					: 'simulation' === self::$mode && self::simulated_drafted(),
				static fn(): int => function_exists( 'get_option' ) ? max( 0, (int) get_option( 'bsc_chat_tracking_activated_at', 0 ) ) : 0
			)
		);
		return $tracking instanceof OnTracking ? $tracking : throw new RuntimeException( 'tracking_unavailable' );
	}

	/**
	 * Libro de entregas (POS02).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function delivery(): DeliveryStore {
		$delivery = self::once( 'delivery', static fn(): DeliveryStore => new DeliveryStore( self::db(), self::work(), self::tracking_ledger() ) );
		return $delivery instanceof DeliveryStore ? $delivery : throw new RuntimeException( 'delivery_unavailable' );
	}

	/**
	 * Tiempo estimado de tránsito de una transportadora, en días, de la opción `bsc_chat_delivery_transit_days`.
	 *
	 * La opción es un mapa `clave de transportadora => días` (arreglo o JSON). Sin ella, o sin esa transportadora, no hay plazo y
	 * la pregunta de entrega no sale (falla cerrada). En producción no se fija sola: la edita Operaciones.
	 *
	 * @param string $carrier Clave de `OnTracking::CARRIERS`.
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function transit_days( string $carrier ): ?int {
		$map = function_exists( 'get_option' ) ? get_option( 'bsc_chat_delivery_transit_days', array() ) : array();
		if ( is_string( $map ) ) {
			$decoded = json_decode( $map, true );
			$map     = is_array( $decoded ) ? $decoded : array();
		}
		$days = is_array( $map ) ? ( $map[ $carrier ] ?? null ) : null;
		return is_int( $days ) || ( is_string( $days ) && ctype_digit( $days ) ) ? (int) $days : null;
	}

	/**
	 * Apertura de casos de entrega (POS02).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function open_issue(): OpenIssue {
		$issue = self::once(
			'open_issue',
			static fn(): OpenIssue => new OpenIssue(
				self::delivery(),
				self::transfer(),
				self::chat(),
				self::work(),
				self::audit(),
				self::clock(),
				static fn(): bool => self::postsale_on(),
				static function ( int $order_id ): string {
					$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
					return is_object( $order ) && method_exists( $order, 'get_edit_order_url' ) ? (string) $order->get_edit_order_url() : '';
				}
			)
		);
		return $issue instanceof OpenIssue ? $issue : throw new RuntimeException( 'issue_unavailable' );
	}

	/** Respetar la pausa, la sesión y la ventana de servicio del bot sin usar permisos de una persona. */
	private static function order_contactable( string $channel, string $id, int $team ): bool {
		try {
			if ( self::TEAM !== $team || ! self::shopping_automatic( $channel ) ) {
				return false;
			}
			$thread = self::chat()->get( $id, $team );
			$who = self::seat_identity( $id );
			if ( null === $thread || ConversationState::Bot !== $thread->state || null === $who || $who['channel'] !== $channel
				|| $who['identity_id'] !== $thread->identity_id || $who['account'] !== self::channel_account( $channel ) ) {
				return false;
			}
			if ( 'web' === $channel ) {
				return ! self::web_bot_paused() && self::web_session_alive( $who['sender'] );
			}
			return ! self::ops()->state( self::ACCOUNT, $team, $channel )['paused']
				&& ( 'simulation' === self::$mode || self::meta_evidence_ready( $channel ) )
				&& self::media_capability( $thread, $channel )['outbound'];
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Pregunta por la entrega cuando vence el plazo de la guía y el canal permite contactarla (POS02).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function ask_delivery(): AskAboutDelivery {
		$ask = self::once(
			'ask_delivery',
			static fn(): AskAboutDelivery => new AskAboutDelivery(
				self::delivery(),
				self::chat(),
				self::work(),
				self::copy(),
				self::clock(),
				static function ( Conversation $thread, $question ): void {
					unset( $question );
					self::replies()->enqueue_bot( $thread );
					self::$dirty = true;
				},
				static fn(): bool => self::postsale_on(),
				static fn( string $channel, string $thread_id, int $team ): bool => self::shopping_enabled()
					? self::order_contactable( $channel, $thread_id, $team )
					: 'web' === $channel,
				static fn( string $carrier ): ?int => self::transit_days( $carrier )
			)
		);
		return $ask instanceof AskAboutDelivery ? $ask : throw new RuntimeException( 'delivery_unavailable' );
	}

	/**
	 * Vigilancia del envío (VT15): apagada salvo con la posventa y la opción `bsc_chat_delivery_watch_on` en `1`.
	 */
	private static function delivery_watch_on(): bool {
		return self::postsale_on() && function_exists( 'get_option' ) && '1' === (string) get_option( 'bsc_chat_delivery_watch_on', '0' );
	}

	/**
	 * Retraso de entrega y confirmación de recepción (VT15).
	 *
	 * Sin adaptador real de transportadora el estado es siempre «sin dato» (null): solo funciona la alerta por plazo. La alerta es
	 * una nota interna en el hilo del pedido y un aviso al equipo, sin datos de la clienta; nunca escribe a la clienta.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function delivery_watch(): DeliveryWatch {
		$watch = self::once(
			'delivery_watch',
			static fn(): DeliveryWatch => new DeliveryWatch(
				self::delivery(),
				self::work(),
				self::clock(),
				static fn(): bool => self::delivery_watch_on(),
				static fn( string $carrier ): ?int => self::transit_days( $carrier ),
				static fn( array $order ): ?string => null,
				static function ( int $order_id, array $order, int $due ): void {
					$owner  = self::delivery()->owner( $order_id, $order ) ?? throw new RuntimeException( 'late_owner_unavailable' );
					$thread = self::chat()->get( $owner['thread_id'], $owner['team_id'] ) ?? throw new RuntimeException( 'late_thread_unavailable' );
					self::chat()->append(
						$thread->id,
						$thread->team_id,
						new Message( $thread->sequence_no + 1, 'system', 'event', 'Retraso de entrega: el pedido #' . (string) $order['number'] . ' superó el plazo estimado (' . gmdate( 'Y-m-d H:i', $due ) . ' UTC) sin acuse de entrega.', Delivery::Internal ),
						$thread->version
					);
					try {
						$key = AskAboutDelivery::guide_key( $order ) ?? '';
						self::alert_team()->notify( self::ACCOUNT, $thread->team_id, $owner['channel'], 'late:' . $order_id . ':' . substr( hash( 'sha256', $key ), 0, 16 ), 'late_delivery' );
					} catch ( Throwable $error ) {
						self::contain( 'late_notice_unavailable' ); // La nota interna ya basta para que el panel lo muestre.
					}
				},
				static fn( int $order_id ): string => self::ask_delivery()->handle( $order_id, true )
			)
		);
		return $watch instanceof DeliveryWatch ? $watch : throw new RuntimeException( 'delivery_watch_unavailable' );
	}

	/**
	 * Respuesta a la pregunta de entrega (POS02). La transportadora aún no es una fuente: manda la clienta.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function record_delivery(): RecordDeliveryReply {
		$reply = self::once(
			'record_delivery',
			static fn(): RecordDeliveryReply => new RecordDeliveryReply(
				self::delivery(),
				self::open_issue(),
				self::chat(),
				self::work(),
				self::copy(),
				self::clock(),
				self::say(),
				static fn(): bool => self::postsale_on(),
				static fn( array $order ): ?string => null
			)
		);
		return $reply instanceof RecordDeliveryReply ? $reply : throw new RuntimeException( 'delivery_unavailable' );
	}

	/**
	 * Confirmación de contraentrega (NEG04/PAGO02): apagada por defecto. Necesita la posventa encendida y la opción
	 * `bsc_chat_cod_confirm_on` en `1`. Apagada no se cuelga ningún gancho de pedido ni corre el barrido.
	 */
	private static function cod_on(): bool {
		return self::postsale_on() && function_exists( 'get_option' ) && '1' === (string) get_option( 'bsc_chat_cod_confirm_on', '0' );
	}

	/**
	 * Entero de una opción, o null si no está definida o no es un entero decimal.
	 *
	 * @param string $name Opción.
	 */
	private static function cod_int_option( string $name ): ?int {
		$value = function_exists( 'get_option' ) ? get_option( $name, null ) : null;
		return is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,4}$/D', $value ) ) ? (int) $value : null;
	}

	/**
	 * Libro de la confirmación de contraentrega y su reserva.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function cod_store(): CodConfirmations {
		$store = self::once(
			'cod_store',
			static fn(): CodConfirmations => new CodConfirmations(
				self::db(),
				self::work(),
				self::tracking_ledger(),
				new WooPaymentReviews(),
				static fn( array $order ): bool => 'dispatched' === OnTracking::stages( $order )['dispatch']
			)
		);
		return $store instanceof CodConfirmations ? $store : throw new RuntimeException( 'cod_unavailable' );
	}

	/**
	 * Confirmación de contraentrega. El plazo y el anticipo salen de opciones sin valor por omisión: sin plazo no se pregunta ni se
	 * ofrece. Por ahora solo escribe por el chat web; por WhatsApp no sale hasta que haya un adaptador de ventana y consentimiento.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function confirm_cod(): ConfirmCod {
		$service = self::once(
			'confirm_cod',
			static fn(): ConfirmCod => new ConfirmCod(
				self::cod_store()->functions(),
				self::chat(),
				self::work(),
				self::copy(),
				self::clock(),
				static function ( Conversation $thread, $question, string $purpose ): void {
					unset( $question, $purpose );
					self::replies()->enqueue_bot( $thread );
					self::$dirty = true;
				},
				static fn(): bool => self::cod_on(),
				static fn( string $channel, string $thread_id, int $team, string $purpose ): bool => 'web' === $channel,
				static fn(): ?int => self::cod_int_option( 'bsc_chat_cod_confirm_hours' ),
				static fn(): ?int => self::cod_int_option( 'bsc_chat_cod_deposit_percent' )
			)
		);
		return $service instanceof ConfirmCod ? $service : throw new RuntimeException( 'cod_unavailable' );
	}

	/**
	 * Respuesta de la clienta a la pregunta de contraentrega abierta en el hilo: el botón (`rm:cod-N:clave`) o un texto claro. Solo la
	 * clienta, por su hilo, confirma; lo que no se entiende pasa a una asesora y nunca confirma nada.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null Resultado del turno, o nulo si el texto sigue su flujo normal.
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function cod_reply( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		if ( ! self::cod_on() ) {
			return null;
		}
		$order = self::cod_store()->asked_order( $thread->id );
		if ( null === $order ) {
			return null;
		}
		$service = self::confirm_cod();
		$result  = 1 === preg_match( '/^rm:cod-[0-9]{1,12}:[a-z]{1,16}$/D', $text )
			? $service->handle_button( $order, $text, $thread->id )
			: $service->reply_text( $order, $text, $thread->id );
		self::$dirty = true;
		return match ( $result ) {
			ConfirmCod::UNCLEAR => 'handoff',
			ConfirmCod::CONFIRMED, ConfirmCod::REVIEWED, ConfirmCod::LATE, ConfirmCod::DUPLICATE => 'pending',
			default => null,
		};
	}

	/**
	 * Paso del turno de la clienta, antes del bot: si el hilo tiene una pregunta de entrega abierta, «1», «2», «3» o una expresión
	 * clara la contestan (POS02). Lo que no se entiende pasa a una asesora y nunca confirma la entrega.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null Resultado del turno, o nulo si el texto sigue su flujo normal.
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function delivery_reply( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		$order = self::delivery()->asked_order( $thread->id );
		if ( null === $order ) {
			return null;
		}
		$result = self::record_delivery()->reply_text( $order, $text, $thread->id );
		self::$dirty = true;
		return match ( $result ) {
			RecordDeliveryReply::HANDOFF => 'handoff',
			RecordDeliveryReply::OFF, RecordDeliveryReply::IGNORED, RecordDeliveryReply::INVALID, RecordDeliveryReply::INACTIVE,
			RecordDeliveryReply::UNOWNED, RecordDeliveryReply::NOT_ASKED, RecordDeliveryReply::STALE => null,
			default => 'pending',
		};
	}

	/**
	 * Paso de posventa del turno: primero la respuesta a la pregunta de entrega y, solo en simulación, las intenciones de cambiar la
	 * dirección y reenviar el enlace de pago (MVP01).
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null Resultado del turno, o nulo si el texto sigue su flujo normal.
	 */
	private static function postsale_turn( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		// PAGO02: la confirmación de contraentrega abierta en el hilo se atiende antes que la pregunta de entrega.
		$cod = self::cod_reply( $thread, $text );
		if ( null !== $cod ) {
			return $cod;
		}
		$done = self::delivery_reply( $thread, $text );
		if ( null !== $done ) {
			return $done;
		}
		if ( self::shopping_enabled() ) {
			$profile = OrderRequest::guest_profile( $text );
			if ( null !== $profile && 'whatsapp' === self::thread_channel( $thread->id ) ) {
				if ( ! self::wa_guest_profile_enabled() || ! self::wa_guest_profile()->request( $thread->id, $profile, true ) ) {
					return self::review_order( $thread );
				}
				return self::order_reply( $thread, 'Revisa el correo de la compra para confirmar tu perfil. Nunca compartas el enlace. Si no llega, pide una asesora.' );
			}
			$intent = OrderRequest::intent( $text );
			if ( '' === $intent ) {
				return null;
			}
			if ( ! self::shopping_automatic( self::thread_channel( $thread->id ) ) || 'review' === $intent ) {
				return self::review_order( $thread );
			}
			try {
				return self::manage_order( $thread, $intent, $text );
			} catch ( Throwable ) {
				return self::review_order( $thread );
			}
		}
		if ( 'simulation' !== self::$mode ) {
			return null;
		}
		return self::simulated_postsale( $thread, $text );
	}

	/** Solo los carritos sin pagar se editan en el chat. Cambiar o anular un pedido requiere revisión. */
	private static function review_order( Conversation $thread ): string {
		return self::work()->run(
			static function () use ( $thread ): string {
				$current = self::chat()->get( $thread->id, self::TEAM );
				if ( null === $current || ! $current->accepts_bot_reply( $thread->generation, $thread->version ) ) {
					return 'discarded';
				}
				$next = $current->request_human( 'order_review', self::clock()->now() );
				self::chat()->save( $next, $current->version );
				if ( null !== self::$turn_event && self::shopping_automatic( self::thread_channel( $thread->id ) ) ) {
					$reply = 'Voy a pasar tu solicitud a una asesora para revisar el pedido contigo. Por ahora tu pedido sigue igual.';
					$next = self::chat()->append( $thread->id, self::TEAM, new Message( $next->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $next->version );
					( self::say() )( $next );
				}
				self::queue_notice( $next );
				return 'handoff';
			}
		);
	}

	private static function manage_order( Conversation $thread, string $intent, #[SensitiveParameter] string $text ): string {
		$wa = self::whatsapp_checkout_enabled() && 'whatsapp' === self::thread_channel( $thread->id );
		if ( 'tracking' === $intent ) {
			$order = OrderRequest::number( $text );
			if ( ! $order && ! preg_match( '/\d/', $text ) ) {
				$order = self::tracking_ledger()->only_order( $thread->id, $thread->team_id );
			}
			if ( ! $order ) {
				return self::order_reply( $thread, '¿Qué pedido revisamos? Escribe «guía del pedido» y el número. No compartas tu cédula.' );
			}
			$answer = self::on_tracking()->requested( $order, $thread->id, $thread->team_id, self::thread_channel( $thread->id ) );
			return null === $answer ? self::review_order( $thread ) : self::order_reply( $thread, $answer );
		}
		if ( 'coupon' === $intent ) {
			if ( $wa ) {
				return self::order_reply( $thread, 'Puedes aplicar el descuento aquí mismo. Cuando veas el resumen con el envío, escribe «cupón» y tu código. Te mostraré el total actualizado antes de pagar.' );
			}
			return self::order_reply( $thread, 'En el enlace de tu carrito, escribe el código en «Cupón de descuento». Revisa el descuento y el envío antes de pagar.' );
		}
		$customer = self::link_threads()->recognise( $thread->id );
		if ( null === $customer ) {
			if ( $wa ) {
				if ( self::wa_identity_enabled() && self::order_contactable( 'whatsapp', $thread->id, $thread->team_id ) ) {
					return self::order_reply( $thread, WhatsAppLink::ASK, event: WhatsAppLink::marker( $thread, self::clock()->now()->getTimestamp() ) );
				}
				return self::review_order( $thread );
			}
			return self::order_reply( $thread, "Para consultar tu cuenta o un pedido, inicia sesión y abre el chat de la tienda. También puedes pedir una asesora. No compartas contraseñas por aquí.\n" . self::access_url() );
		}
		if ( 'account' === $intent ) {
			return self::order_reply( $thread, 'Tu cuenta de BSC está verificada en este chat. ¿Quieres cotizar productos o consultar un pedido?' );
		}
		$order = OrderRequest::number( $text );
		if ( 0 === $order ) {
			return self::order_reply( $thread, 'Indica un solo pedido en tu solicitud, por ejemplo «Reenvíame el enlace de pago del pedido 123». No envíes datos de tu tarjeta.' );
		}
		$result = 'address' === $intent
			? self::change_address()->handle( $thread->id, self::TEAM, $order, OrderRequest::address( $text ) )
			: self::resend_pay_link()->handle( $thread->id, self::TEAM, $order );
		if ( 'sent' === $result['status'] ) {
			if ( $wa ) {
				if ( 'simulation' === self::$mode ) {
					return self::order_reply( $thread, 'Simulación · Te reenviaría el enlace de Wompi de este pedido sin crear otro cobro.' );
				}
				// Solo la petición explícita del titular verificado puede renovar el enlace.
				if ( 'paylink' !== $intent || ! in_array( $order, self::carts()->order_ids( $thread->id, 0, 10 ), true ) ||
					! WompiCheckout::renew( $order, $thread->id, $thread->generation, $customer, self::clock()->now()->getTimestamp() ) ) {
					return self::review_order( $thread );
				}
			}
			return self::order_reply( $thread, 'pay-' . $order, 'link' );
		}
		if ( '' === $result['message'] ) {
			return self::review_order( $thread );
		}
		// Las solicitudes de dirección y los cobros en revisión pueden haber pasado el hilo a espera.
		$waiting = in_array( $result['status'], array( 'requested', 'updated', 'duplicate' ), true ) || 'review' === $result['reason'];
		return self::order_reply( $thread, $result['message'], 'text', $waiting );
	}

	private static function order_reply( Conversation $thread, string $body, string $kind = 'text', bool $waiting = false, ?string $event = null ): string {
		return self::work()->run(
			static function () use ( $thread, $body, $kind, $waiting, $event ): string {
				$read = self::chat()->get( $thread->id, self::TEAM );
				$courtesy = $waiting && null !== self::$turn_event && ConversationState::Waiting === $read?->state;
				if ( null === $read || ( ! $courtesy && ! $read->accepts_bot_reply( $thread->generation, $thread->version ) ) ) {
					return 'discarded';
				}
				if ( null !== $event ) {
					$read = self::chat()->append( $thread->id, self::TEAM, new Message( $read->sequence_no + 1, 'system', 'event', $event, Delivery::Internal ), $read->version );
				}
				$next = self::chat()->append( $thread->id, self::TEAM, new Message( $read->sequence_no + 1, 'bot', $kind, $body, Delivery::Pending ), $read->version );
				( self::say() )( $next );
				if ( $courtesy ) {
					self::queue_notice( $next );
				}
				return 'pending';
			}
		);
	}

	/**
	 * «Cambiar la dirección» llama a `ChangeAddress` y «me reenvías el link de pago» a `ResendPayLink` (solo simulación). Ambos
	 * exigen una clienta verificada: sin ella responden con el texto aprobado de verificación y el acceso de SALE06. El pedido es el
	 * que ella nombra o, si no nombra uno, el más reciente (el más reciente por cobrar para el enlace). La dirección nunca se repite.
	 *
	 * @param Conversation $thread Hilo del turno, en bot.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null `pending` si respondió, o nulo si el texto no es de esta posventa.
	 */
	private static function simulated_postsale( Conversation $thread, #[SensitiveParameter] string $text ): ?string {
		$intent = SimulatedAssistant::postsale( $text );
		if ( '' === $intent || ConversationState::Bot !== $thread->state ) {
			return null;
		}
		$customer = self::turn_customer();
		$order    = SimulatedAssistant::order_number( $text );
		if ( 0 === $order && null !== $customer && function_exists( 'wc_get_orders' ) ) {
			$ids = array_values( array_map( 'intval', (array) wc_get_orders( self::orders_query( $customer ) ) ) );
			if ( 'paylink' === $intent ) {
				foreach ( $ids as $candidate ) {
					if ( self::order_store()->payable( $candidate ) ) {
						$order = $candidate;
						break;
					}
				}
			}
			$order = 0 === $order && array() !== $ids ? $ids[0] : $order;
		}
		$result = 'address' === $intent
			? self::change_address()->handle( $thread->id, self::TEAM, $order, SimulatedAssistant::new_address( $text ) )
			: self::resend_pay_link()->handle( $thread->id, self::TEAM, $order );
		$reply  = (string) $result['message'];
		if ( '' === $reply ) {
			return null;
		}
		if ( is_string( $result['access'] ?? null ) && '' !== $result['access'] ) {
			$reply .= "\n" . $result['access'];
		}
		self::work()->run(
			static function () use ( $thread, $reply ): void {
				$read = self::chat()->get( $thread->id, self::TEAM );
				if ( null === $read || ConversationState::Human === $read->state ) {
					return;
				}
				$next = self::chat()->append( $thread->id, self::TEAM, new Message( $read->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $read->version );
				( self::say() )( $next );
			}
		);
		return 'pending';
	}

	/**
	 * Solicitudes de cambio de dirección (NEG03).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function address_requests(): AddressRequests {
		$store = self::once( 'address_requests', static fn(): AddressRequests => new AddressRequests( self::db(), self::work(), self::crypto() ) );
		return $store instanceof AddressRequests ? $store : throw new RuntimeException( 'address_unavailable' );
	}

	/** Destino de verificación de la clienta: su cuenta, en HTTPS. */
	private static function access_url(): ?string {
		if ( ! function_exists( 'wc_get_page_permalink' ) ) {
			return null;
		}
		$url = (string) wc_get_page_permalink( 'myaccount' );
		return str_starts_with( $url, 'https://' ) ? $url : ( str_starts_with( $url, 'http://' ) ? 'https://' . substr( $url, 7 ) : null );
	}

	/**
	 * Cambio de dirección de un pedido: solicitud para el equipo, nunca aplicada sola (NEG03).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function change_address(): ChangeAddress {
		$change = self::once(
			'change_address',
			static fn(): ChangeAddress => new ChangeAddress(
				self::chat(),
				self::work(),
				self::clock(),
				self::copy(),
				self::tracking_ledger(),
				self::address_requests()->ops(),
				static fn( string $thread ): ?int => self::link_threads()->recognise( $thread ),
				static fn(): bool => self::postsale_on(),
				static fn(): ?string => self::access_url()
			)
		);
		return $change instanceof ChangeAddress ? $change : throw new RuntimeException( 'address_unavailable' );
	}

	/**
	 * Reenvío del enlace de pago de un pedido pendiente (NEG03).
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function resend_pay_link(): ResendPayLink {
		$resend = self::once(
			'resend_pay_link',
			static fn(): ResendPayLink => new ResendPayLink(
				self::chat(),
				self::work(),
				self::clock(),
				self::copy(),
				self::tracking_ledger(),
				self::paid_ledger(),
				static fn(): bool => self::postsale_on(),
				static fn( string $thread ): ?int => self::link_threads()->recognise( $thread ),
				static fn( int $order_id ): bool => self::order_store()->payable( $order_id ),
				static function ( int $order_id ): ?string {
					$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
					return is_object( $order ) && method_exists( $order, 'get_checkout_payment_url' ) ? (string) $order->get_checkout_payment_url() : null;
				},
				static fn(): ?string => self::access_url()
			)
		);
		return $resend instanceof ResendPayLink ? $resend : throw new RuntimeException( 'resend_unavailable' );
	}

	/**
	 * Contexto de página y carrito de la visitante (WEB03). Lo comparten la ruta pública de contexto y el reconocimiento de la
	 * clienta: `customer_signed_in` solo es verdadero si esa ruta recibió la cookie con un nonce válido.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function page_context(): PageContext {
		$context = self::once(
			'page_context',
			static function (): PageContext {
				$woo = new WooSessionCart();
				return new PageContext(
					static fn( int $id ): ?array => $woo->product_page( $id ),
					static fn( int $id ): ?array => $woo->category_page( $id ),
					static function ( string $sid ): ?array {
						$value = get_transient( 'bsc_chat_web_ctx_' . $sid );
						return is_array( $value ) ? $value : null;
					},
					static function ( string $sid, array $data, int $ttl ): void {
						set_transient( 'bsc_chat_web_ctx_' . $sid, $data, $ttl );
					},
					static fn(): array => $woo->lines(),
					self::clock()
				);
			}
		);
		return $context instanceof PageContext ? $context : throw new RuntimeException( 'page_context_unavailable' );
	}

	/**
	 * Continuidad del chat web en WhatsApp (CAN04): enlace `wa.me` con código de un solo uso y resumen mínimo.
	 *
	 * El número oficial sale del ajuste `bsc_chat_whatsapp_number` (se edita por la API de configuración) y, de respaldo, de `BSC_CHAT_WHATSAPP_NUMBER`; sin él no hay enlace. Los códigos y el resumen viven en
	 * `HandoffVault`; cada sesión puede pedir cinco enlaces por hora.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function continue_on_whatsapp(): ContinueOnWhatsApp {
		$codes = self::once(
			'continue_on_whatsapp',
			static fn(): ContinueOnWhatsApp => new ContinueOnWhatsApp(
				self::clock(),
				self::copy(),
				( new HandoffVault( self::db(), self::crypto() ) )->ops(),
				static fn(): bool => self::web_on(),
				static fn(): ?string => self::whatsapp_number()->current(),
				static fn( string $sid ): bool => self::web_session_alive( $sid ),
				static fn( string $sid ): bool => self::web_sessions()->hit( 'handoff', $sid, 5, 3600 )
			)
		);
		return $codes instanceof ContinueOnWhatsApp ? $codes : throw new RuntimeException( 'continue_on_whatsapp_unavailable' );
	}

	/**
	 * Número público de WhatsApp (CAN04): ajuste del sitio, no un secreto. Se guarda validado en E.164 con constancia sin el número.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function whatsapp_number(): WhatsAppNumber {
		$number = self::once(
			'whatsapp_number',
			static fn(): WhatsAppNumber => new WhatsAppNumber(
				static function (): ?string {
					$value = function_exists( 'get_option' ) ? get_option( 'bsc_chat_whatsapp_number', '' ) : '';
					return is_string( $value ) && '' !== $value ? $value : null;
				},
				static function ( string $value ): void {
					if ( ! function_exists( 'update_option' ) || ! function_exists( 'delete_option' ) ) {
						throw new RuntimeException( 'settings_unavailable' );
					}
					if ( '' === $value ) {
						delete_option( 'bsc_chat_whatsapp_number' );
					} elseif ( false === update_option( 'bsc_chat_whatsapp_number', $value, false ) && get_option( 'bsc_chat_whatsapp_number', '' ) !== $value ) {
						throw new RuntimeException( 'settings_unavailable' );
					}
				},
				static fn(): ?string => Configuration::value( 'BSC_CHAT_WHATSAPP_NUMBER' ),
				static function ( int $actor, string $action ): void {
					self::audit()->append( new Change( self::TEAM, 'whatsapp_number', 1, self::clock()->now(), null, null, $actor > 0 ? $actor : null, $action ) );
				}
			)
		);
		return $number instanceof WhatsAppNumber ? $number : throw new RuntimeException( 'whatsapp_number_unavailable' );
	}

	/**
	 * Contacto voluntario fuera del horario publicado. La espera se avisa después de confirmar la transacción.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function leave_contact(): LeaveContact {
		$leave = self::once(
			'leave_contact',
			static fn(): LeaveContact => new LeaveContact(
				self::chat(),
				self::work(),
				self::clock(),
				self::copy(),
				( new ContactVault( self::db(), self::crypto() ) )->ops(),
				static fn(): bool => self::web_on(),
				static function (): ?BusinessHours {
					$config = self::config()->published( self::ACCOUNT . ':' . self::TEAM . ':' . self::CHANNEL );
					$hours  = $config['personality']['hours'] ?? null;
					return is_array( $hours ) ? BusinessHours::from_array( $hours ) : null;
				},
				static fn( string $sid ): bool => self::web_session_alive( $sid ),
				// La cuota por hora al guardar es independiente de las consultas y retiradas por minuto.
				static fn( string $sid ): bool => self::web_sessions()->hit( 'contactsave', $sid, 5, 3600 ),
				static fn( Conversation $thread ) => self::queue_notice( $thread ),
				static fn(): string => '',
				static function ( string $action, int $actor, int $count ): void {
					self::audit()->append( new Change( self::TEAM, 'web_contact', 1, self::clock()->now(), null, null, $actor > 0 ? $actor : null, substr( $action, 0, 40 ) . ':' . $count ) );
				},
				self::WEB_ACCOUNT
			)
		);
		return $leave instanceof LeaveContact ? $leave : throw new RuntimeException( 'leave_contact_unavailable' );
	}

	/**
	 * Ruta `POST /web/continue` (CAN04). Sin `confirm` solo dice si hay oferta; con `confirm` arma el enlace con el código y el resumen
	 * (bolsa de la tienda y asunto de la página). Nada se envía a WhatsApp: la clienta abre el enlace y escribe ella.
	 *
	 * @param string      $sid Sesión de la visitante, ya verificada por la guardia.
	 * @param bool        $confirm Si pide el enlace.
	 * @param string|null $key Clave del intento (ya validada como UUID).
	 * @return array{status:string,reason?:string,url?:string,expires_in?:int}
	 * @throws Errors Con `rate_limited` si la sesión superó su tope, o `unavailable`.
	 */
	private static function web_continue( string $sid, bool $confirm, ?string $key ): array {
		try {
			$codes = self::continue_on_whatsapp();
			if ( ! $confirm ) {
				return array( 'status' => $codes->available( $sid ) ? 'available' : 'none' );
			}
			$vault = new HandoffVault( self::db(), self::crypto() );
			$now   = self::clock()->now();
			// Misma clave, mismo resultado: repetir el clic no emite otro código ni gasta otro intento.
			$again = null === $key ? null : $vault->recall( $sid, $key, $now );
			$saved = is_string( $again ) ? json_decode( $again, true ) : null;
			if ( is_array( $saved ) && is_string( $saved['url'] ?? null ) && is_int( $saved['expires_at'] ?? null ) && $saved['expires_at'] > $now->getTimestamp() ) {
				return array(
					'status'     => 'go',
					'url'        => $saved['url'],
					'expires_in' => min( ContinueOnWhatsApp::CODE_TTL, $saved['expires_at'] - $now->getTimestamp() ),
				);
			}
			$subject = self::page_context()->current( $sid )['label'] ?? null;
			$result  = $codes->link( $sid, true, ( new WooSessionCart() )->handoff_lines(), is_string( $subject ) ? $subject : null );
			if ( 'ok' === $result['status'] && is_string( $result['url'] ) && is_int( $result['expires_in'] ) && null !== $key ) {
				try {
					$vault->remember( $sid, $key, (string) json_encode( array( 'url' => $result['url'], 'expires_at' => $now->getTimestamp() + $result['expires_in'] ) ) );
				} catch ( Throwable $error ) {
					unset( $error ); // Sin memoria de la clave el clic sigue valiendo; repetirlo emitiría otro código.
				}
			}
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		if ( 'ok' === $result['status'] && is_string( $result['url'] ) && is_int( $result['expires_in'] ) ) {
			return array(
				'status'     => 'go',
				'url'        => $result['url'],
				'expires_in' => $result['expires_in'],
			);
		}
		if ( 'rate_limited' === $result['reason'] ) {
			throw new Errors( 'rate_limited' );
		}
		return array(
			'status' => 'rejected',
			'reason' => $result['reason'],
		);
	}

	/**
	 * CAN04: si el mensaje de WhatsApp trae un código de la web, intenta unir los hilos y, solo si el vínculo queda comprobado, deja el
	 * resumen como aviso interno del hilo de WhatsApp (`RecordHandoffSummary`). No responde nada a la clienta ni envía mensajes: el turno sigue su curso normal. Un fallo aquí
	 * no cambia el turno.
	 *
	 * @param string $thread_id Hilo de WhatsApp.
	 * @param string $text Texto de la ráfaga.
	 */
	private static function continue_from_whatsapp( string $thread_id, #[SensitiveParameter] string $text ): void {
		try {
			$identity = ( new ThreadLinks( self::db(), self::work(), self::crypto(), self::audit(), static fn( string $sid ): ?array => null, self::TEAM ) )->identity_of( $thread_id );
			if ( null === $identity || 'whatsapp' !== $identity->channel ) {
				return;
			}
			$result  = self::link_threads()->from_whatsapp( $thread_id, $identity, $text );
			$handoff = self::continue_on_whatsapp()->claim_summary( $result );
			// Aviso interno en el hilo de WhatsApp: lo ve el equipo en la bandeja y no se envía a la clienta.
			if ( null !== $handoff ) {
				( new RecordHandoffSummary( self::chat() ) )->record( $thread_id, self::TEAM, $handoff['summary'] );
			}
		} catch ( Throwable $error ) {
			self::contain( 'handoff_unavailable' );
		}
	}

	/**
	 * Continuidad entre hilos y reconocimiento de la clienta (CX04). Solo `recognise()` está conectado al turno: dice quién es la
	 * clienta del hilo solo si su identidad está verificada contra una cuenta o su sesión trae un nonce válido. El código de
	 * WhatsApp se conecta por `continue_on_whatsapp()` (CAN04): el código solo une si el teléfono que la visitante dejó coincide.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function link_threads(): LinkThreads {
		$links = self::once(
			'link_threads',
			static function (): LinkThreads {
				$store = new ThreadLinks( self::db(), self::work(), self::crypto(), self::audit(), static fn( string $sid ): ?array => self::page_context()->current( $sid ), self::TEAM );
				$codes = self::continue_on_whatsapp();
				return new LinkThreads(
					self::clock(),
					$codes,
					$store->ops(),
					$store->thread_of_session( ... ),
					$store->identity_of( ... ),
					$store->session_of( ... ),
					$store->threads_of_customer( ... ),
					// CAN04: el teléfono que la visitante dejó (E.164, guardado por el servidor). Sin él el código no une.
					static function ( string $thread ): ?string {
						try {
							$contact = self::leave_contact()->contact_for_thread( $thread, self::TEAM );
						} catch ( Throwable $error ) {
							return null;
						}
						$phone = is_array( $contact ) ? ( $contact['phone'] ?? null ) : null;
						return is_string( $phone ) && 1 === preg_match( '/^\+57[0-9]{10}$/D', $phone ) ? $phone : null;
					},
					$store->audit( ... )
				);
			}
		);
		return $links instanceof LinkThreads ? $links : throw new RuntimeException( 'link_threads_unavailable' );
	}

	/**
	 * Clienta verificada del turno en curso, o nulo. Con la posventa apagada nadie está verificada y el asistente trata a toda
	 * visitante como no verificada, como siempre.
	 */
	private static function turn_customer(): ?int {
		if ( null === self::$turn_thread || ! self::postsale_on() ) {
			return null;
		}
		try {
			return self::link_threads()->recognise( self::$turn_thread );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Reservas de contacto (OUT03). Las bajas, la identidad, las compras y las incidencias se comprueban al reservar.
	 *
	 * @throws RuntimeException Si el servicio no se puede construir.
	 */
	private static function contact_reserve(): ReserveContact {
		$reserve = self::once(
			'contact_reserve',
			static fn(): ReserveContact => new ReserveContact(
				new ContactReservations( self::db() ),
				self::commercial_contacts()
			)
		);
		return $reserve instanceof ReserveContact ? $reserve : throw new RuntimeException( 'reserve_unavailable' );
	}

	private static function commercial_contacts(): CommercialContactFacts {
		return new CommercialContactFacts(
			self::db(), self::crypto(),
			new ConsentStore( self::db(), self::work(), self::crypto() ),
			static fn( string $channel ): ?string => self::channel_account( $channel ),
			( new CommercialCommerce() )->facts( ... ),
			static fn( string $email, int $user ): string => function_exists( 'bsc_marketing_reminder_person_key' ) ? (string) bsc_marketing_reminder_person_key( $email, $user ) : '',
			self::TEAM
		);
	}

	/**
	 * Read a strict flag and record invalid configuration without its value.
	 *
	 * @param string   $name    Approved environment setting.
	 * @param string[] $missing Setting names requiring attention.
	 * @param bool     $fallback Value if the setting is absent.
	 */
	private static function flag( string $name, array &$missing, bool $fallback = false ): bool {
		// OPS12: entorno primero, constante de wp-config después; un valor inválido o en conflicto deja la bandera apagada.
		$flag = Configuration::flag( $name, $fallback );
		if ( in_array( $flag['state'], array( 'invalid', 'conflict' ), true ) ) {
			$missing[] = $name;
		}
		return $flag['value'];
	}
}
