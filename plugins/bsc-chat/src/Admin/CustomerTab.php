<?php
/**
 * Pestaña de chat en la ficha de Clientes BSC (ADM09).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Loyalty\PointsValue;
use BSC\Chat\Infrastructure\Db\SkinProfileStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Infrastructure\Store\ProductFacts;
use BSC\Chat\Module;
use BSC\Chat\Ports\SkinProfileStore as SkinProfileStorePort;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use ReflectionMethod;
use Throwable;
use wpdb;

/**
 * Panel de solo lectura con lo que el chat sabe de una clienta verificada.
 *
 * Solo se muestra para una cuenta de WordPress con una identidad del chat vinculada por `account`: cuenta puesta y
 * verificación vigente. Un hilo enlazado por código (CX04) o una identidad sin verificar no identifican a nadie y no
 * aparecen. Toda consulta va acotada por esa cuenta y por el equipo, así que los datos de otra clienta no llegan al
 * HTML. El permiso es `bsc_chat_read`: sin él la respuesta es 403 y no se consulta nada. Las notas privadas solo se
 * cuentan con `bsc_chat_notes`, su texto nunca se lee, y un hilo de otra persona exige `bsc_chat_assign`, igual que
 * en la bandeja. No descifra mensajes ni identidades: solo el perfil de piel, que ya exige autorización vigente.
 */
final class CustomerTab {
	/** Equipo del módulo. Coincide con `Module::TEAM`. */
	public const TEAM = 1;

	/** Hilos que se listan como máximo. */
	public const MAX_THREADS = 20;

	/** Identificador del script. */
	public const SCRIPT = 'bsc-chat-customer-tab';

	private const READ    = 'bsc_chat_read';
	private const NOTES   = 'bsc_chat_notes';
	private const ASSIGN  = 'bsc_chat_assign';
	private const PRIVACY = 'bsc_chat_privacy';

	private const CHANNELS = array(
		'whatsapp'  => 'WhatsApp',
		'instagram' => 'Instagram',
		'web'       => 'Web',
	);

	private const STATES = array(
		'bot'      => 'Con el asistente',
		'waiting'  => 'En espera',
		'human'    => 'Con una asesora',
		'resolved' => 'Resuelta',
	);

	private const PURPOSES = array(
		'marketing'     => 'Promociones',
		'order_updates' => 'Avisos de pedido',
	);

	private const DECISIONS = array(
		'granted'   => 'Autorizada',
		'withdrawn' => 'Retirada',
	);

	private const SKINS = array(
		'grasa'    => 'Grasa',
		'seca'     => 'Seca',
		'mixta'    => 'Mixta',
		'normal'   => 'Normal',
		'sensible' => 'Sensible',
	);

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Valor en pesos de los puntos.
	 *
	 * @var PointsValue
	 */
	private readonly PointsValue $value;

	/**
	 * Recibe las dependencias. Cada lectura ajena al módulo llega como función, así la pestaña se prueba sin WordPress.
	 *
	 * @param wpdb                 $db Conexión del sitio.
	 * @param SkinProfileStorePort $skin Perfil de piel cifrado.
	 * @param int                  $actor Persona autenticada.
	 * @param Closure              $can Permiso de la persona: `fn( string $capability ): bool`.
	 * @param Closure              $name Nombre de la clienta: `fn( int $customer ): string`.
	 * @param Closure              $points Saldo de puntos: `fn( int $customer ): ?int`, null si no se puede leer.
	 * @param Closure              $repurchase Recompra: `fn( int $customer ): ?array{date:string,product:string}`.
	 * @param Closure              $inbox Dirección base de la bandeja: `fn(): string`, vacía si no se puede enlazar.
	 * @param bool                 $enabled Módulo encendido.
	 * @param PointsValue|null     $value Regla de valor de los puntos.
	 * @param Closure|null         $member Pertenencia de la persona a la cuenta del canal: `fn( string $channel ): bool`. Sin ella no se muestra ningún hilo ni autorización (falla cerrado).
	 * @param Closure|null         $audit Registro de lectura: `fn( int $actor, int $customer, string $reason ): void`. Lanza si no puede escribir. Sin él no se muestran datos de privacidad.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly SkinProfileStorePort $skin,
		private readonly int $actor,
		private readonly Closure $can,
		private readonly Closure $name,
		private readonly Closure $points,
		private readonly Closure $repurchase,
		private readonly Closure $inbox,
		private readonly bool $enabled = true,
		?PointsValue $value = null,
		private readonly ?Closure $member = null,
		private readonly ?Closure $audit = null
	) {
		$this->prefix = $db->prefix . 'bsc_chat_';
		$this->value  = $value ?? new PointsValue();
	}

	/** El módulo está encendido. Con el módulo apagado la pantalla de Clientes no cambia. */
	public static function available(): bool {
		return class_exists( Module::class ) && 'off' !== Module::mode();
	}

	/**
	 * Imprime la pestaña de una clienta con las dependencias reales. No imprime nada sin módulo o sin permiso.
	 *
	 * @param int $customer Cuenta de WordPress de la clienta.
	 */
	public static function print_for( int $customer ): void {
		if ( ! self::available() ) {
			return;
		}
		$tab = self::wordpress();
		if ( null !== $tab ) {
			$tab->output( $customer );
		}
	}

	/** Encola el script que convierte el panel en una pestaña. Sin módulo o sin permiso no encola nada. */
	public static function enqueue(): void {
		if ( ! self::available() || ! function_exists( 'current_user_can' ) || ! current_user_can( self::READ ) ) {
			return;
		}
		$file = dirname( __DIR__, 2 ) . '/assets/js/customer-tab.js';
		wp_enqueue_script(
			self::SCRIPT,
			get_stylesheet_directory_uri() . '/plugins/bsc-chat/assets/js/customer-tab.js',
			array(),
			is_file( $file ) ? (string) filemtime( $file ) : '1',
			true
		);
	}

	/**
	 * La pestaña debe mostrarse a esta persona: módulo encendido y permiso de lectura.
	 *
	 * @param int $customer Cuenta de WordPress de la clienta.
	 */
	public function visible( int $customer ): bool {
		return $this->enabled && $customer > 0 && $this->actor > 0 && $this->allowed( self::READ );
	}

	/**
	 * Imprime el panel si corresponde.
	 *
	 * @param int $customer Cuenta de WordPress de la clienta.
	 */
	public function output( int $customer ): void {
		$view = $this->view( $customer );
		if ( 200 === $view['status'] ) {
			// El HTML se compone solo con valores escapados en este archivo.
			echo $view['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Calcula la respuesta: estado HTTP y HTML ya escapado.
	 *
	 * @param int $customer Cuenta de WordPress de la clienta.
	 * @return array{status:int,html:string} 404 con el módulo apagado o una cuenta inválida, 403 sin permiso.
	 */
	public function view( int $customer ): array {
		if ( ! $this->enabled || $customer < 1 ) {
			return $this->reply( 404 );
		}
		if ( $this->actor < 1 || ! $this->allowed( self::READ ) ) {
			return $this->reply( 403 );
		}
		$name = $this->safe_name( $customer );
		try {
			$identities = $this->identities( $customer );
			if ( array() === $identities ) {
				return $this->reply( 200, $this->panel( $name, $this->section( 'bsc-chat-unverified', 'Chat', '<p>Esta cuenta no tiene un chat verificado. Cuando la clienta inicie sesión desde su conversación, aquí verás sus datos.</p>' ) ) );
			}
			$threads = $this->threads( $customer );
		} catch ( Throwable ) {
			return $this->reply( 200, $this->panel( $name, '<p role="alert">No se pudo cargar el chat de esta clienta. Inténtalo de nuevo.</p>' ) );
		}
		$body  = $this->threads_section( $threads['rows'], $threads['more'] );
		$body .= $this->privacy_sections( $customer, $identities );
		$body .= $this->points_section( $customer );
		$body .= $this->repurchase_section( $customer );
		return $this->reply( 200, $this->panel( $name, $body ) );
	}

	/** Construye la pestaña con WordPress, la base del sitio y la clave del módulo. */
	private static function wordpress(): ?self {
		$db     = $GLOBALS['wpdb'] ?? null;
		$master = Secrets::get( 'encryption' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- La clave maestra va en base64, igual que en Module::crypto().
		$raw = null === $master ? false : base64_decode( $master, true );
		if ( ! $db instanceof wpdb || false === $raw || strlen( $raw ) < 32 || ! function_exists( 'get_current_user_id' ) ) {
			return null;
		}
		try {
			// Misma derivación que `Module::crypto()`: la clave del módulo no se guarda ni se expone en otro lugar.
			$crypto = new Encryption(
				'v1',
				array( 'v1' => hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/encrypt/v1' ) ),
				hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/fingerprint/v1' )
			);
			$work   = new UnitOfWork( $db );
			$skin   = new SkinProfileStore( $db, $work, $crypto );
		} catch ( Throwable ) {
			return null;
		}
		$user_id = get_current_user_id();
		return new self(
			$db,
			$skin,
			$user_id,
			static fn( string $capability ): bool => Capabilities::known( $capability ) && current_user_can( $capability ),
			static function ( int $customer ): string {
				$user = function_exists( 'get_userdata' ) ? get_userdata( $customer ) : false;
				return is_object( $user ) && isset( $user->display_name ) ? (string) $user->display_name : '';
			},
			static fn( int $customer ): ?int => function_exists( 'bsc_bp_get_balance' ) ? max( 0, (int) bsc_bp_get_balance( $customer ) ) : null,
			static fn( int $customer ): ?array => self::next_purchase( $customer ),
			static fn(): string => admin_url( 'admin.php?page=' . Menu::SLUG ),
			true,
			new PointsValue( function_exists( 'points_to_currency' ) ? 'points_to_currency' : null ),
			self::membership( $user_id ),
			static function ( int $actor, int $customer, string $reason ) use ( $work, $db ): void {
				$audit = new AuditStore( $db, $work );
				$work->run_or_join(
					static fn() => $audit->append( new Change( self::TEAM, 'customer_chat', 1, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), null, null, $actor, $reason ) )
				);
			}
		);
	}

	/**
	 * Pertenencia por cuenta de canal: la regla de `Module::member()`, sin copiarla.
	 *
	 * Deuda: `Module::member()` es privado, así que se invoca por reflexión. Cuando el módulo exponga una función
	 * pública (o la política de equipo), se reemplaza esta llamada. Si no se puede resolver, no hay función y la
	 * pestaña falla cerrado: sin hilos ni autorizaciones.
	 *
	 * @param int $user Persona autenticada.
	 */
	private static function membership( int $user ): ?Closure {
		try {
			$rule = new ReflectionMethod( Module::class, 'member' );
		} catch ( Throwable ) {
			return null;
		}
		// Cuenta 1 del módulo, igual que `Module::ACCOUNT`.
		return static fn( string $channel ): bool => true === $rule->invoke( null, $user, 1, self::TEAM, $channel );
	}

	/**
	 * Fecha estimada en que se acaba el producto de la compra más reciente que declara su duración.
	 *
	 * No inventa nada: sin pedidos, sin duración declarada o sin WooCommerce devuelve null. La duración es la del
	 * producto por unidad y no se multiplica por la cantidad, así que la fecha puede ser más temprana que la real.
	 *
	 * @param int $customer Cuenta de la clienta.
	 * @return array{date:string,product:string}|null
	 */
	private static function next_purchase( int $customer ): ?array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		$orders = wc_get_orders(
			array(
				'customer_id' => $customer,
				'status'      => array( 'completed', 'processing' ),
				'limit'       => 10,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
				continue;
			}
			$base = $order->get_date_completed() ?? $order->get_date_created();
			if ( ! is_object( $base ) ) {
				continue;
			}
			$best = null;
			foreach ( $order->get_items() as $item ) {
				if ( ! method_exists( $item, 'get_product_id' ) ) {
					continue;
				}
				$days = ProductFacts::replenishment_days( (int) $item->get_product_id() );
				if ( null === $days ) {
					continue;
				}
				$due = $base->getTimestamp() + $days * DAY_IN_SECONDS;
				if ( null === $best || $due < $best['due'] ) {
					$best = array(
						'due'     => $due,
						'product' => (string) $item->get_name(),
					);
				}
			}
			if ( null !== $best ) {
				return array(
					'date'    => ( new DateTimeImmutable( '@' . $best['due'] ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d' ),
					'product' => $best['product'],
				);
			}
		}
		return null;
	}

	/**
	 * Permiso de la persona autenticada.
	 *
	 * @param string $capability Permiso exigido.
	 */
	private function allowed( string $capability ): bool {
		return true === ( $this->can )( $capability );
	}

	/**
	 * Respuesta con estado y HTML.
	 *
	 * @param int    $status Estado HTTP.
	 * @param string $html HTML ya escapado, vacío salvo con 200.
	 * @return array{status:int,html:string}
	 */
	private function reply( int $status, string $html = '' ): array {
		return array(
			'status' => $status,
			'html'   => 200 === $status ? $html : '',
		);
	}

	/**
	 * Nombre de la clienta, o texto vacío si la fuente falla.
	 *
	 * @param int $customer Cuenta de la clienta.
	 */
	private function safe_name( int $customer ): string {
		try {
			return trim( (string) ( $this->name )( $customer ) );
		} catch ( Throwable ) {
			return '';
		}
	}

	/**
	 * Identidades verificadas por cuenta: cuenta puesta y verificación vigente.
	 *
	 * @param int $customer Cuenta de la clienta.
	 * @return list<array{id:string,channel:string}>
	 */
	private function identities( int $customer ): array {
		$rows   = $this->rows(
			$this->db->prepare(
				"SELECT id,channel FROM `{$this->prefix}identities` WHERE customer_id=%d AND verified_at IS NOT NULL AND verified_at<=UTC_TIMESTAMP(6) ORDER BY channel,id",
				$customer
			)
		);
		$result = array();
		foreach ( $rows as $row ) {
			if ( isset( self::CHANNELS[ (string) $row['channel'] ] ) ) {
				$result[] = array(
					'id'      => (string) $row['id'],
					'channel' => (string) $row['channel'],
				);
			}
		}
		return $result;
	}

	/**
	 * Hilos del equipo de la clienta, del más reciente al más antiguo, con lo que la persona puede ver.
	 *
	 * @param int $customer Cuenta de la clienta.
	 * @return array{rows:list<array{id:string,channel:string,state:string,at:string,messages:int,notes:int}>,more:bool}
	 */
	private function threads( int $customer ): array {
		$notes = $this->allowed( self::NOTES );
		$count = $notes ? "(SELECT COUNT(*) FROM `{$this->prefix}messages` n WHERE n.thread_id=t.id AND n.kind='note' AND n.delivery='internal')" : '0';
		$open  = array_values( array_filter( array_keys( self::CHANNELS ), $this->is_member( ... ) ) );
		if ( array() === $open ) {
			return array(
				'rows' => array(),
				'more' => false,
			);
		}
		$in = implode( ',', array_map( fn( string $channel ): string => $this->db->prepare( '%s', $channel ), $open ) );
		// Mismo criterio que la bandeja: los hilos de otra persona exigen permiso de reparto.
		$owned  = $this->allowed( self::ASSIGN ) ? '' : $this->db->prepare( ' AND (t.owner_id IS NULL OR t.owner_id=%d)', $this->actor );
		$rows   = $this->rows(
			$this->db->prepare(
				"SELECT t.id,t.state,t.owner_id,t.last_activity_at,i.channel,
				(SELECT COUNT(*) FROM `{$this->prefix}messages` m WHERE m.thread_id=t.id AND m.delivery<>'internal' AND m.kind NOT IN ('note','event')) AS messages,
				{$count} AS notes
				FROM `{$this->prefix}threads` t JOIN `{$this->prefix}identities` i ON i.id=t.identity_id
				WHERE t.team_id=%d AND i.customer_id=%d AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6)
				AND i.channel IN ({$in}){$owned}
				ORDER BY t.last_activity_at DESC,t.id DESC LIMIT %d",
				self::TEAM,
				$customer,
				self::MAX_THREADS + 1
			)
		);
		$result = array();
		$more   = false;
		foreach ( $rows as $row ) {
			if ( count( $result ) >= self::MAX_THREADS ) {
				$more = true;
				break;
			}
			$result[] = array(
				'id'       => (string) $row['id'],
				'channel'  => (string) $row['channel'],
				'state'    => (string) $row['state'],
				'at'       => (string) $row['last_activity_at'],
				'messages' => (int) $row['messages'],
				'notes'    => (int) $row['notes'],
			);
		}
		return array(
			'rows' => $result,
			'more' => $more,
		);
	}

	/**
	 * Ejecuta una lectura y falla si MySQL devolvió un error.
	 *
	 * @param string $sql Consulta ya preparada.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException Si la consulta falló.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== (string) $this->db->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'read_failed' );
		}
		return array_values( $rows );
	}

	/**
	 * Lista de conversaciones con enlace a la bandeja.
	 *
	 * @param list<array{id:string,channel:string,state:string,at:string,messages:int,notes:int}> $rows Hilos visibles.
	 * @param bool                                                                                $more Hay más de los que se listan.
	 */
	private function threads_section( array $rows, bool $more ): string {
		if ( array() === $rows ) {
			return $this->section( 'bsc-chat-threads', 'Conversaciones', '<p>Sin conversaciones visibles para ti.</p>' );
		}
		$base = (string) ( $this->inbox )();
		$list = "<ul class=\"bsc-chat-customer__threads\">\n";
		foreach ( $rows as $row ) {
			$label  = self::CHANNELS[ $row['channel'] ] . ' · ' . ( self::STATES[ $row['state'] ] ?? 'Estado desconocido' );
			$meta   = array( 'Última actividad ' . $this->date( $row['at'], true ) );
			$meta[] = $row['messages'] . ( 1 === $row['messages'] ? ' mensaje' : ' mensajes' );
			if ( $row['notes'] > 0 ) {
				$meta[] = $row['notes'] . ( 1 === $row['notes'] ? ' nota privada' : ' notas privadas' );
			}
			$url   = '' === $base ? '' : $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'thread=' . rawurlencode( $row['id'] );
			$link  = '' === $url ? esc_html( $label ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			$list .= "\t<li>" . $link . ' <span>' . esc_html( implode( ' · ', $meta ) ) . "</span></li>\n";
		}
		$list .= '</ul>';
		if ( $more ) {
			$list .= "\n<p>Se muestran las últimas " . self::MAX_THREADS . ' conversaciones. Busca el resto en la bandeja.</p>';
		}
		return $this->section( 'bsc-chat-threads', 'Conversaciones', $list );
	}

	/**
	 * Perfil de piel y autorizaciones: exigen `bsc_chat_privacy`, igual que las rutas de consentimientos, y dejan una
	 * referencia de auditoría (actor, cliente y secciones, nunca el contenido) antes de leer nada. Si no se puede
	 * auditar, no se lee ni se muestra.
	 *
	 * @param int                                   $customer Cuenta de la clienta.
	 * @param list<array{id:string,channel:string}> $identities Identidades verificadas.
	 */
	private function privacy_sections( int $customer, array $identities ): string {
		$title = 'Perfil de piel y autorizaciones';
		if ( ! $this->allowed( self::PRIVACY ) ) {
			return $this->section( 'bsc-chat-privacy', $title, '<p>Datos de privacidad: se requiere permiso de privacidad.</p>' );
		}
		$channels = array();
		foreach ( array_unique( array_column( $identities, 'channel' ) ) as $channel ) {
			if ( $this->is_member( $channel ) ) {
				$channels[] = $channel;
			}
		}
		$failed = '<p role="alert">No se pudo registrar el acceso a los datos de privacidad, así que no se muestran. Inténtalo de nuevo.</p>';
		if ( null === $this->audit ) {
			return $this->section( 'bsc-chat-privacy', $title, $failed );
		}
		try {
			( $this->audit )( $this->actor, $customer, 'c' . $customer . ( array() === $channels ? '.skin' : '.skin.consents' ) );
		} catch ( Throwable ) {
			return $this->section( 'bsc-chat-privacy', $title, $failed );
		}
		return $this->skin_section( $customer ) . ( array() === $channels ? '' : $this->consents_section( $customer, $channels ) );
	}

	/**
	 * La persona pertenece a la cuenta del canal. Sin función de pertenencia, no.
	 *
	 * @param string $channel Canal.
	 */
	private function is_member( string $channel ): bool {
		if ( null === $this->member ) {
			return false;
		}
		try {
			return true === ( $this->member )( $channel );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Perfil de piel declarado, solo si hay autorización vigente.
	 *
	 * @param int $customer Cuenta de la clienta.
	 */
	private function skin_section( int $customer ): string {
		try {
			$stored = $this->skin->export_customer( $customer );
		} catch ( Throwable ) {
			return $this->section( 'bsc-chat-skin', 'Perfil de piel', '<p role="alert">No se pudo leer el perfil de piel.</p>' );
		}
		if ( null === $stored ) {
			return $this->section( 'bsc-chat-skin', 'Perfil de piel', '<p>Sin perfil de piel autorizado.</p>' );
		}
		$profile = $stored['profile'];
		$list    = array();
		if ( null !== $profile['skin'] ) {
			$list['Tipo de piel'] = self::SKINS[ $profile['skin'] ] ?? $profile['skin'];
		}
		if ( array() !== $profile['concerns'] ) {
			$list['Preocupaciones'] = implode( ', ', array_map( self::capital( ... ), $profile['concerns'] ) );
		}
		if ( array() !== $profile['avoid'] ) {
			$list['Evita'] = implode( ', ', array_map( self::capital( ... ), $profile['avoid'] ) );
		}
		if ( null !== $profile['budget'] ) {
			$list['Presupuesto habitual'] = '$' . PointsValue::format_points( $profile['budget'] );
		}
		$html = "<dl>\n";
		foreach ( $list as $term => $text ) {
			$html .= "\t<dt>" . esc_html( $term ) . '</dt> <dd>' . esc_html( $text ) . "</dd>\n";
		}
		return $this->section( 'bsc-chat-skin', 'Perfil de piel', $html . '</dl>' );
	}

	/**
	 * Autorizaciones por finalidad y canal, con la última decisión de cada una.
	 *
	 * Si una clienta tiene dos identidades en el mismo canal gana la baja: nunca se afirma una autorización que otra
	 * identidad ya retiró.
	 *
	 * @param int      $customer Cuenta de la clienta.
	 * @param string[] $channels Canales verificados a los que la persona pertenece.
	 */
	private function consents_section( int $customer, array $channels ): string {
		try {
			$rows = $this->rows(
				$this->db->prepare(
					"SELECT c.identity_id,i.channel,c.purpose,c.decision,c.created_at FROM `{$this->prefix}consents` c
					JOIN `{$this->prefix}identities` i ON i.id=c.identity_id
					WHERE i.customer_id=%d AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6)
					AND c.version=(SELECT MAX(x.version) FROM `{$this->prefix}consents` x WHERE x.identity_id=c.identity_id AND x.purpose=c.purpose)
					ORDER BY c.identity_id,c.purpose",
					$customer
				)
			);
		} catch ( Throwable ) {
			return $this->section( 'bsc-chat-consents', 'Autorizaciones', '<p role="alert">No se pudieron leer las autorizaciones.</p>' );
		}
		$latest = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row['channel'], $channels, true ) ) {
				continue;
			}
			$key = $row['identity_id'] . '|' . $row['purpose'];
			if ( ! isset( $latest[ $key ] ) && isset( self::PURPOSES[ (string) $row['purpose'] ] ) ) {
				$latest[ $key ] = $row;
			}
		}
		$cells = array();
		foreach ( $latest as $row ) {
			$cell = $row['channel'] . '|' . $row['purpose'];
			if ( ! isset( self::DECISIONS[ (string) $row['decision'] ] ) ) {
				continue;
			}
			if ( ! isset( $cells[ $cell ] ) || 'withdrawn' === $row['decision'] ) {
				$cells[ $cell ] = $row;
			}
		}
		$html = "<table class=\"widefat striped\">\n<thead><tr><th scope=\"col\">Canal</th><th scope=\"col\">Finalidad</th><th scope=\"col\">Estado</th><th scope=\"col\">Registrada</th></tr></thead>\n<tbody>\n";
		foreach ( $channels as $channel ) {
			foreach ( self::PURPOSES as $purpose => $label ) {
				$row   = $cells[ $channel . '|' . $purpose ] ?? null;
				$html .= "\t<tr><th scope=\"row\">" . esc_html( self::CHANNELS[ $channel ] ) . '</th> <td>' . esc_html( $label ) . '</td> <td>'
					. esc_html( null === $row ? 'Sin registro' : self::DECISIONS[ (string) $row['decision'] ] ) . '</td> <td>'
					. esc_html( null === $row ? '—' : $this->date( (string) $row['created_at'], false ) ) . "</td></tr>\n";
			}
		}
		return $this->section( 'bsc-chat-consents', 'Autorizaciones', $html . "</tbody>\n</table>" );
	}

	/**
	 * Puntos y su valor, sin mostrar un cero si el saldo no se pudo leer.
	 *
	 * @param int $customer Cuenta de la clienta.
	 */
	private function points_section( int $customer ): string {
		try {
			$balance = ( $this->points )( $customer );
		} catch ( Throwable ) {
			$balance = null;
		}
		if ( ! is_int( $balance ) || $balance < 0 ) {
			return $this->section( 'bsc-chat-points', 'Puntos', '<p>Puntos no disponibles.</p>' );
		}
		$cents = $this->value->cents( $balance );
		$text  = PointsValue::format_points( $balance ) . ( 1 === $balance ? ' punto' : ' puntos' );
		if ( null !== $cents ) {
			$text .= ' · equivalen a $' . PointsValue::format_points( intdiv( $cents, 100 ) );
		}
		return $this->section( 'bsc-chat-points', 'Puntos', '<p>' . esc_html( $text ) . '</p>' );
	}

	/**
	 * Próxima recompra estimada. Sin datos válidos lo dice y no calcula nada.
	 *
	 * @param int $customer Cuenta de la clienta.
	 */
	private function repurchase_section( int $customer ): string {
		try {
			$next = ( $this->repurchase )( $customer );
		} catch ( Throwable ) {
			$next = null;
		}
		$date = is_array( $next ) && isset( $next['date'], $next['product'] ) && is_string( $next['date'] ) && is_string( $next['product'] )
			? DateTimeImmutable::createFromFormat( '!Y-m-d', $next['date'], new DateTimeZone( 'America/Bogota' ) )
			: false;
		if ( ! $date instanceof DateTimeImmutable || $date->format( 'Y-m-d' ) !== $next['date'] ) {
			return $this->section( 'bsc-chat-repurchase', 'Próxima recompra estimada', '<p>Sin datos suficientes para estimar la próxima recompra.</p>' );
		}
		return $this->section(
			'bsc-chat-repurchase',
			'Próxima recompra estimada',
			'<p>' . esc_html( 'Hacia el ' . $date->format( 'd/m/Y' ) . ', según la duración declarada de ' . $next['product'] . ' y su última compra.' ) . '</p>'
		);
	}

	/**
	 * Subsección con título.
	 *
	 * @param string $id Identificador base.
	 * @param string $title Título fijo.
	 * @param string $html Contenido ya escapado.
	 */
	private function section( string $id, string $title, string $html ): string {
		return '<section class="bsc-chat-customer__section" aria-labelledby="' . esc_attr( $id ) . "\">\n<h3 id=\"" . esc_attr( $id ) . '">' . esc_html( $title ) . "</h3>\n" . $html . "\n</section>\n";
	}

	/**
	 * Marco del panel de la ficha.
	 *
	 * @param string $name Nombre de la clienta.
	 * @param string $body Contenido ya escapado.
	 */
	private function panel( string $name, string $body ): string {
		$title = '' === $name ? 'Chat' : 'Chat de ' . $name;
		return '<section id="bsc-customer-chat" class="bsc-admin-panel bsc-chat-customer" data-bsc-customer-chat aria-labelledby="bsc-customer-chat-title">' . "\n"
			. '<div class="bsc-admin-panel__header"><div><h2 id="bsc-customer-chat-title" class="bsc-admin-panel__title">' . esc_html( $title ) . '</h2>' . "\n"
			. '<p class="bsc-admin-panel__description">Solo lectura. Lo que el chat guarda de esta clienta verificada.</p></div></div>' . "\n"
			. $body . "</section>\n";
	}

	/**
	 * Fecha de la base (UTC) a hora de Bogotá.
	 *
	 * @param string $utc Fecha `Y-m-d H:i:s`, con o sin fracción.
	 * @param bool   $time Incluir la hora.
	 */
	private function date( string $utc, bool $time ): string {
		try {
			$date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
		} catch ( Throwable ) {
			return 'fecha no disponible';
		}
		return $date->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( $time ? 'd/m/Y H:i' : 'd/m/Y' );
	}

	/**
	 * Primera letra en mayúscula.
	 *
	 * @param string $text Texto del vocabulario cerrado.
	 */
	private static function capital( string $text ): string {
		return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
	}
}
