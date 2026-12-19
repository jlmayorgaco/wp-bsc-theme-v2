<?php
/**
 * Vínculo entre Pedidos BSC y el chat (ADM10).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\StartFromOrder;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Module;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;
use wpdb;

/**
 * Panel del chat dentro de un pedido de Pedidos BSC y el envío «Escribir a la clienta».
 *
 * El pedido llega a su hilo por la tabla `bsc_chat_orders` que deja SALE04 y el hilo llega a sus pedidos por la misma
 * tabla. Nada se deduce del correo ni del teléfono (CX04: un código no da identidad). Solo se pinta para quien tiene
 * `bsc_chat_read` y pertenece al canal del hilo; un hilo de otra persona exige además `bsc_chat_assign`, igual que la
 * bandeja. Escribir exige `bsc_chat_reply`, que el hilo esté con una asesora y sea suyo, que la ventana del canal
 * siga abierta y que no haya una baja de avisos de pedido. Si algo falta, el botón se deshabilita y dice el motivo, y
 * se ofrece el correo del pedido.
 *
 * El envío es un POST con nonce, comprobación de permiso y clave de idempotencia (`RequestGuard`). El formulario lleva
 * la versión del hilo con la que se pintó; si el hilo cambió, el envío se rechaza. El hilo, el canal y el responsable
 * no viajan en el formulario: se leen otra vez del servidor. Con el módulo apagado nada se imprime ni se procesa.
 *
 * Para la bandeja: `orders_of_thread()` devuelve los pedidos de un hilo (solo si la persona puede verlo) y `url()` la
 * dirección de un pedido. La bandeja todavía no lee `?thread=` (dependencia heredada de ADM09).
 */
final class OrderLink {
	/** Equipo del módulo. Coincide con `Module::TEAM`. */
	public const TEAM = 1;

	/** Duración de la ventana de respuesta libre de Meta. Coincide con la política que arma `Module::deliver()`. */
	public const WINDOW_SECONDS = 86400;

	/** Parámetro de la pantalla Pedidos BSC que abre el panel de un pedido. */
	public const QUERY = 'bsc_chat_order';

	/** Campo marcador del formulario de envío. */
	public const FIELD = 'bsc_chat_order_write';

	/** Máximo de pedidos que se listan desde un hilo. */
	public const MAX_ORDERS = 50;

	private const READ  = 'bsc_chat_read';
	private const REPLY = 'bsc_chat_reply';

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

	/** Motivos por los que no se puede escribir. Textos fijos: ningún dato de la clienta entra aquí. */
	private const REASONS = array(
		'no_permission' => 'Tu cuenta no tiene permiso para escribir a clientas desde el chat.',
		'resolved'      => 'La conversación está resuelta. Reábrela desde la bandeja para escribir.',
		'not_human'     => 'La conversación todavía no está con una asesora. Tómala en la bandeja para escribir.',
		'other_owner'   => 'La conversación la atiende otra asesora. Pídele que escriba o que te la asigne.',
		'opted_out'     => 'La clienta retiró su autorización para recibir avisos de pedido por este canal.',
		'window_closed' => 'La ventana de 24 horas del canal se cerró y no hay una plantilla aprobada para este mensaje.',
		'web_closed'    => 'La clienta cerró el chat web; escríbele al correo.',
		'paused'        => 'El envío por este canal está en pausa desde el Centro de control.',
		'check_failed'  => 'No se pudo comprobar el estado del canal. Inténtalo de nuevo en un momento.',
	);

	/** Avisos tras enviar. Solo estos códigos se aceptan de la dirección. */
	private const NOTICES = array(
		'sent'          => array( 'status', 'El mensaje quedó en la cola de envío. Aparecerá en la conversación en cuanto se entregue.' ),
		'stale'         => array( 'alert', 'La conversación cambió mientras escribías. Revisa el hilo y vuelve a intentarlo.' ),
		'conflict'      => array( 'alert', 'Ese envío ya se había hecho con otro contenido. Recarga la página y vuelve a escribirlo.' ),
		'invalid_text'  => array( 'alert', 'El texto no es válido: usa entre 1 y 2000 caracteres y sin etiquetas.' ),
		'invalid'       => array( 'alert', 'La solicitud está incompleta. Recarga la página y vuelve a intentarlo.' ),
		'nonce'         => array( 'alert', 'La página caducó. Recárgala e inténtalo de nuevo.' ),
		'forbidden'     => array( 'alert', 'No tienes permiso para escribir a esta clienta.' ),
		'unavailable'   => array( 'alert', 'No se pudo enviar el mensaje. Inténtalo de nuevo.' ),
		'error'         => array( 'alert', 'No se pudo enviar el mensaje. Inténtalo de nuevo.' ),
		'no_permission' => array( 'alert', self::REASONS['no_permission'] ),
		'resolved'      => array( 'alert', self::REASONS['resolved'] ),
		'not_human'     => array( 'alert', self::REASONS['not_human'] ),
		'other_owner'   => array( 'alert', self::REASONS['other_owner'] ),
		'opted_out'     => array( 'alert', self::REASONS['opted_out'] ),
		'window_closed' => array( 'alert', self::REASONS['window_closed'] ),
		'web_closed'    => array( 'alert', self::REASONS['web_closed'] ),
		'paused'        => array( 'alert', self::REASONS['paused'] ),
		'check_failed'  => array( 'alert', self::REASONS['check_failed'] ),
	);

	/**
	 * Recibe las dependencias. Cada lectura ajena al módulo llega como función, así el panel se prueba sin WordPress.
	 *
	 * @param wpdb           $db Conexión del sitio.
	 * @param int            $actor Persona autenticada.
	 * @param StartFromOrder $start Caso de uso de escritura desde el pedido.
	 * @param Closure        $can Permiso de la persona: `fn( string $capability ): bool`.
	 * @param Closure        $order Datos del pedido: `fn( int $order ): ?array{number:string,email:string}`, null si no existe.
	 * @param Closure        $inbox Dirección base de la bandeja: `fn(): string`, vacía si no se puede enlazar.
	 * @param Closure        $nonce Crea un nonce: `fn( string $action ): string`.
	 * @param Closure        $verify Verifica un nonce: `fn( string $nonce, string $action ): bool`.
	 * @param Closure        $uuid Genera un UUID v4: `fn(): string`.
	 * @param Closure|null   $once Ejecución idempotente: `fn( int $actor, string $route, string $key, array $body, callable $authorize, callable $command ): array`. Sin ella no se envía nada (falla cerrado).
	 * @param bool           $enabled Módulo encendido.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly int $actor,
		private readonly StartFromOrder $start,
		private readonly Closure $can,
		private readonly Closure $order,
		private readonly Closure $inbox,
		private readonly Closure $nonce,
		private readonly Closure $verify,
		private readonly Closure $uuid,
		private readonly ?Closure $once,
		private readonly bool $enabled = true
	) {}

	/** El módulo está encendido. Con el módulo apagado la pantalla de Pedidos BSC no cambia. */
	public static function available(): bool {
		return class_exists( Module::class ) && 'off' !== Module::mode();
	}

	/**
	 * Dirección del panel de un pedido en Pedidos BSC.
	 *
	 * @param int $order Pedido.
	 */
	public static function url( int $order ): string {
		return admin_url( 'admin.php?page=bsc-orders&' . self::QUERY . '=' . $order );
	}

	/**
	 * Lectura del hilo de un pedido, con los hechos que decide el servidor.
	 *
	 * El pedido pertenece al equipo si su hilo es del equipo. Un permiso de aviso de pedido retirado y la última
	 * entrada de la clienta son los únicos datos privados que salen, y no llegan al HTML.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @return Closure(int):?array{thread_id:string,channel:string,last_inbound:?DateTimeImmutable,opted_out:bool}
	 */
	public static function locator( wpdb $db ): Closure {
		return static function ( int $order ) use ( $db ): ?array {
			$t   = $db->prefix . 'bsc_chat_';
			$row = $db->get_row(
				$db->prepare(
					"SELECT o.thread_id,i.channel,CAST(t.last_inbound_at AS CHAR) AS inbound,
					(SELECT c.decision FROM `{$t}consents` c WHERE c.identity_id=i.id AND c.purpose='order_updates' ORDER BY c.version DESC LIMIT 1) AS consent
					FROM `{$t}orders` o JOIN `{$t}threads` t ON t.id=o.thread_id JOIN `{$t}identities` i ON i.id=t.identity_id
					WHERE o.order_id=%d AND t.team_id=%d LIMIT 1",
					$order,
					self::TEAM
				),
				ARRAY_A
			);
			if ( '' !== (string) $db->last_error ) {
				throw new \RuntimeException( 'read_failed' );
			}
			if ( ! is_array( $row ) || ! isset( self::CHANNELS[ (string) $row['channel'] ] ) ) {
				return null;
			}
			return array(
				'thread_id'    => (string) $row['thread_id'],
				'channel'      => (string) $row['channel'],
				'last_inbound' => null === $row['inbound'] ? null : new DateTimeImmutable( (string) $row['inbound'], new DateTimeZone( 'UTC' ) ),
				'opted_out'    => 'withdrawn' === ( $row['consent'] ?? null ),
			);
		};
	}

	/**
	 * Imprime el panel de un pedido con las dependencias reales. No imprime nada sin módulo o sin permiso.
	 *
	 * @param int    $order Pedido de WooCommerce.
	 * @param string $result Código del último envío (`sent`, `stale`...), de la dirección. Solo se aceptan los conocidos.
	 */
	public static function print_for( int $order, string $result = '' ): void {
		if ( ! self::available() ) {
			return;
		}
		$link = self::wordpress();
		if ( null !== $link ) {
			$link->output( $order, $result );
		}
	}

	/**
	 * Procesa el POST del formulario con las dependencias reales.
	 *
	 * @param array<string,mixed> $post Campos del POST ya sin barras.
	 * @return array{status:int,code:string}
	 */
	public static function handle_request( array $post ): array {
		$link = self::available() ? self::wordpress() : null;
		return null === $link ? array(
			'status' => 404,
			'code'   => 'off',
		) : $link->handle_post( $post );
	}

	/**
	 * Imprime el panel si corresponde.
	 *
	 * @param int    $order Pedido de WooCommerce.
	 * @param string $result Código del último envío.
	 */
	public function output( int $order, string $result = '' ): void {
		$view = $this->view( $order, $result );
		if ( 200 === $view['status'] ) {
			// El HTML se compone solo con valores escapados en este archivo.
			echo $view['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Calcula la respuesta: estado HTTP y HTML ya escapado.
	 *
	 * @param int    $order Pedido de WooCommerce.
	 * @param string $result Código del último envío.
	 * @return array{status:int,html:string} 404 con el módulo apagado o un pedido que no existe, 403 sin permiso de lectura, 204 si no hay nada que mostrar.
	 */
	public function view( int $order, string $result = '' ): array {
		if ( ! $this->enabled || $order < 1 ) {
			return $this->reply( 404 );
		}
		if ( $this->actor < 1 || ! $this->allowed( self::READ ) ) {
			return $this->reply( 403 );
		}
		try {
			$facts = ( $this->order )( $order );
			if ( ! is_array( $facts ) ) {
				return $this->reply( 404 );
			}
			$state = $this->start->check( $this->identity(), $order );
		} catch ( Throwable ) {
			return $this->reply( 200, $this->panel( '', '<p role="alert">No se pudo cargar el chat de este pedido. Inténtalo de nuevo.</p>' ) );
		}
		if ( in_array( $state['reason'], array( 'no_link', 'hidden' ), true ) || null === $state['thread_id'] || null === $state['channel'] ) {
			return $this->reply( 204 );
		}
		$body  = $this->notice( $result );
		$body .= $this->summary( $state['thread_id'], $state['channel'], (string) $state['state'] );
		$body .= $state['ok'] ? $this->form( $order, (int) $state['version'] ) : $this->blocked( $state['reason'], (string) ( $facts['email'] ?? '' ) );
		return $this->reply( 200, $this->panel( (string) ( $facts['number'] ?? '' ), $body ) );
	}

	/**
	 * Pedidos de un hilo, para quien puede verlo. Es la mitad que falta en la bandeja: de la conversación a su pedido.
	 *
	 * @param string $thread_id Hilo.
	 * @return list<array{order:int,url:string}>
	 */
	public function orders_of_thread( string $thread_id ): array {
		if ( ! $this->enabled || $this->actor < 1 || ! $this->allowed( self::READ ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $thread_id ) ) {
			return array();
		}
		$t = $this->db->prefix . 'bsc_chat_';
		try {
			$thread = $this->db->get_row(
				$this->db->prepare(
					"SELECT t.owner_id,i.channel FROM `{$t}threads` t JOIN `{$t}identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d",
					$thread_id,
					self::TEAM
				),
				ARRAY_A
			);
			if ( ! is_array( $thread ) || ! $this->start->can_read( $this->identity(), (string) $thread['channel'], null === $thread['owner_id'] ? null : (int) $thread['owner_id'] ) ) {
				return array();
			}
			$rows = $this->db->get_results(
				$this->db->prepare( "SELECT order_id FROM `{$t}orders` WHERE thread_id=%s ORDER BY order_id LIMIT %d", $thread_id, self::MAX_ORDERS ),
				ARRAY_A
			);
		} catch ( Throwable ) {
			return array();
		}
		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'order' => (int) $row['order_id'],
				'url'   => self::url( (int) $row['order_id'] ),
			);
		}
		return $list;
	}

	/**
	 * Procesa el envío. Toda la comprobación es del servidor: nonce, permiso, pertenencia, estado, ventana, baja,
	 * clave y versión. Devuelve un código estable para la redirección y nunca detalles internos.
	 *
	 * @param array<string,mixed> $post Campos del POST ya sin barras.
	 * @return array{status:int,code:string}
	 */
	public function handle_post( array $post ): array {
		$result = static fn( int $status, string $code ): array => array(
			'status' => $status,
			'code'   => $code,
		);
		if ( ! $this->enabled ) {
			return $result( 404, 'off' );
		}
		$order   = $post['order'] ?? null;
		$version = $post['version'] ?? null;
		$key     = $post['key'] ?? null;
		$text    = $post['text'] ?? null;
		if ( ! is_string( $order ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $order ) || ! is_string( $version ) || 1 !== preg_match( '/^[0-9]{1,18}$/D', $version )
			|| ! is_string( $key ) || ! Routes::uuid( $key ) || ! is_string( $text ) ) {
			return $result( 400, 'invalid' );
		}
		$order_id = (int) $order;
		$nonce    = $post['_wpnonce'] ?? '';
		if ( ! is_string( $nonce ) || '' === $nonce || true !== ( $this->verify )( $nonce, self::action( $order_id ) ) ) {
			return $result( 403, 'nonce' );
		}
		if ( $this->actor < 1 || ! $this->allowed( self::READ ) || ! $this->allowed( self::REPLY ) ) {
			return $result( 403, 'forbidden' );
		}
		try {
			SendReply::validate_text( $text );
		} catch ( InvalidArgumentException ) {
			return $result( 400, 'invalid_text' );
		}
		if ( null === $this->once || (int) $version < 1 ) {
			return $result( null === $this->once ? 503 : 400, null === $this->once ? 'unavailable' : 'invalid' );
		}
		$actor  = $this->identity();
		$reason = '';
		try {
			( $this->once )(
				$this->actor,
				'/bsc-chat/v1/orders/' . $order_id . '/write',
				$key,
				array(
					'order'   => $order_id,
					'version' => (int) $version,
					'text'    => $text,
				),
				function () use ( $actor, $order_id, &$reason ): void {
					$state = $this->start->check( $actor, $order_id );
					if ( ! $state['ok'] ) {
						$reason = $state['reason'];
						throw new Errors( 'forbidden' );
					}
				},
				fn(): array => $this->start->handle( $actor, $order_id, (int) $version, $text )
			);
		} catch ( Errors ) {
			return '' === $reason ? $result( 409, 'conflict' ) : $this->denied( $reason );
		} catch ( DomainException $error ) {
			if ( str_starts_with( $error->getMessage(), 'order_' ) ) {
				return $this->denied( substr( $error->getMessage(), 6 ) );
			}
			return match ( $error->getMessage() ) {
				'stale_thread', 'stale_sequence' => $result( 409, 'stale' ),
				'forbidden' => $result( 403, 'forbidden' ),
				'thread_not_found' => $result( 404, 'unavailable' ),
				default => $result( 500, 'error' ),
			};
		} catch ( InvalidArgumentException ) {
			return $result( 400, 'invalid_text' );
		} catch ( Throwable ) {
			return $result( 500, 'error' );
		}
		return $result( 200, 'sent' );
	}

	/**
	 * Código y estado HTTP de un motivo de rechazo.
	 *
	 * @param string $reason Motivo de `StartFromOrder::check()`.
	 * @return array{status:int,code:string}
	 */
	private function denied( string $reason ): array {
		return match ( $reason ) {
			'no_link' => array(
				'status' => 404,
				'code'   => 'unavailable',
			),
			'hidden', 'no_permission' => array(
				'status' => 403,
				'code'   => 'forbidden',
			),
			default => array(
				'status' => 403,
				'code'   => isset( self::REASONS[ $reason ] ) ? $reason : 'forbidden',
			),
		};
	}

	/**
	 * Acción del nonce de un pedido.
	 *
	 * @param int $order Pedido.
	 */
	private static function action( int $order ): string {
		return 'bsc_chat_order_write_' . $order;
	}

	/** Persona autenticada como actor del equipo. */
	private function identity(): Actor {
		return new Actor( $this->actor, self::TEAM, array() );
	}

	/**
	 * Permiso de la persona autenticada.
	 *
	 * @param string $capability Permiso exigido.
	 */
	private function allowed( string $capability ): bool {
		try {
			return true === ( $this->can )( $capability );
		} catch ( Throwable ) {
			return false;
		}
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
	 * Aviso del último envío. Solo los códigos de la lista cerrada.
	 *
	 * @param string $result Código recibido.
	 */
	private function notice( string $result ): string {
		if ( ! isset( self::NOTICES[ $result ] ) ) {
			return '';
		}
		return '<p class="bsc-chat-order__notice" role="' . esc_attr( self::NOTICES[ $result ][0] ) . '">' . esc_html( self::NOTICES[ $result ][1] ) . "</p>\n";
	}

	/**
	 * Canal, estado y enlace a la conversación.
	 *
	 * @param string $thread Hilo.
	 * @param string $channel Canal.
	 * @param string $state Estado del hilo.
	 */
	private function summary( string $thread, string $channel, string $state ): string {
		$base  = (string) ( $this->inbox )();
		$label = ( self::CHANNELS[ $channel ] ?? 'Canal' ) . ' · ' . ( self::STATES[ $state ] ?? 'Estado desconocido' );
		$url   = '' === $base ? '' : $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'thread=' . rawurlencode( $thread );
		$link  = '' === $url ? '' : ' <a href="' . esc_url( $url ) . '">Abrir la conversación</a>';
		return '<p class="bsc-chat-order__thread">' . esc_html( $label ) . '.' . $link . "</p>\n";
	}

	/**
	 * Formulario de envío. No lleva hilo, canal ni responsable: el servidor los lee.
	 *
	 * @param int $order Pedido.
	 * @param int $version Versión del hilo con la que se pinta.
	 */
	private function form( int $order, int $version ): string {
		return '<form method="post" action="' . esc_url( self::url( $order ) ) . '" class="bsc-chat-order__form">' . "\n"
			. '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="1">' . "\n"
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( ( $this->nonce )( self::action( $order ) ) ) . '">' . "\n"
			. '<input type="hidden" name="order" value="' . esc_attr( (string) $order ) . '">' . "\n"
			. '<input type="hidden" name="version" value="' . esc_attr( (string) $version ) . '">' . "\n"
			. '<input type="hidden" name="key" value="' . esc_attr( (string) ( $this->uuid )() ) . '">' . "\n"
			. '<p><label for="bsc-chat-order-text">Mensaje para la clienta</label><br>'
			. '<textarea id="bsc-chat-order-text" name="text" rows="4" cols="60" maxlength="2000" required></textarea></p>' . "\n"
			. '<p><button type="submit" class="button button-primary">Escribir a la clienta</button></p>' . "\n"
			. "</form>\n";
	}

	/**
	 * Botón deshabilitado con su motivo y la salida por correo.
	 *
	 * @param string $reason Motivo de `StartFromOrder::check()`.
	 * @param string $email Correo del pedido.
	 */
	private function blocked( string $reason, string $email ): string {
		$text = self::REASONS[ $reason ] ?? 'Ahora mismo no se puede escribir desde aquí.';
		$mail = false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) && strlen( $email ) <= 254
			? 'Puedes escribir al correo del pedido: <a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>.'
			: 'El pedido no tiene correo válido registrado.';
		return '<p><button type="button" class="button" disabled aria-disabled="true" aria-describedby="bsc-chat-order-reason">Escribir a la clienta</button></p>' . "\n"
			. '<p id="bsc-chat-order-reason">' . esc_html( $text ) . "</p>\n"
			. '<p>' . $mail . "</p>\n";
	}

	/**
	 * Marco del panel.
	 *
	 * @param string $number Número del pedido.
	 * @param string $body Contenido ya escapado.
	 */
	private function panel( string $number, string $body ): string {
		$title = '' === $number ? 'Chat del pedido' : 'Chat del pedido #' . $number;
		return '<section id="bsc-order-chat" class="bsc-admin-panel bsc-chat-order" aria-labelledby="bsc-order-chat-title">' . "\n"
			. '<div class="bsc-admin-panel__header"><div><h2 id="bsc-order-chat-title" class="bsc-admin-panel__title">' . esc_html( $title ) . '</h2>' . "\n"
			. '<p class="bsc-admin-panel__description">La conversación de esta compra. Escribir crea un mensaje en ese hilo, a tu nombre.</p></div></div>' . "\n"
			. $body . "</section>\n";
	}

	/** Construye el vínculo con WordPress, WooCommerce, la base del sitio y la clave del módulo. */
	private static function wordpress(): ?self {
		$db     = $GLOBALS['wpdb'] ?? null;
		$master = Secrets::get( 'encryption' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- La clave maestra va en base64, igual que en Module::crypto().
		$raw = null === $master ? false : base64_decode( $master, true );
		if ( ! $db instanceof wpdb || false === $raw || strlen( $raw ) < 32 || ! function_exists( 'get_current_user_id' ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		try {
			$crypto = self::derive( $raw );
			$work   = new UnitOfWork( $db );
			$chat   = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
			$queue  = new ReplyQueue( $db, $work );
			$member = self::membership();
			$alive  = self::module_rule( 'web_session_alive' );
			$ops    = self::module_rule( 'ops' );
			if ( null === $member || null === $alive || null === $ops ) {
				return null;
			}
			$policy = TeamPolicy::wordpress( $member );
			$clock  = new class() implements Clock {
				/** Instante actual en UTC. */
				public function now(): DateTimeImmutable {
					return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				}
			};
			$window = new WindowStatus(
				new ChannelPolicy(
					$clock,
					array(
						'whatsapp'  => array(
							'window' => array(
								'version'        => 'v1',
								'window_seconds' => self::WINDOW_SECONDS,
								'templates'      => array(),
							),
						),
						'instagram' => array(
							'window' => array(
								'version'        => 'v1',
								'window_seconds' => self::WINDOW_SECONDS,
								'templates'      => array(),
							),
						),
					)
				),
				$clock
			);
			$reply  = new SendReply(
				$chat,
				$work,
				$policy->allows( ... ),
				static function ( Conversation $thread ) use ( $queue ): void {
					$queue->enqueue( $thread );
				}
			);
			$guard  = new RequestGuard( $policy, $db, $work, $crypto );
			$gate   = self::gate(
				$db,
				$crypto,
				static fn( string $sid ): bool => true === $alive( $sid ),
				static fn( string $channel ): bool => true === $ops()->state( StartFromOrder::ACCOUNT, self::TEAM, $channel )['paused']
			);
		} catch ( Throwable ) {
			return null;
		}
		return new self(
			$db,
			get_current_user_id(),
			new StartFromOrder( $chat, $work, $reply, $window, self::locator( $db ), $policy->allows( ... ), $gate ),
			static fn( string $capability ): bool => Capabilities::known( $capability ) && current_user_can( $capability ),
			static function ( int $order ): ?array {
				$found = wc_get_order( $order );
				return is_object( $found ) && method_exists( $found, 'get_order_number' ) ? array(
					'number' => (string) $found->get_order_number(),
					'email'  => (string) $found->get_billing_email(),
				) : null;
			},
			static fn(): string => admin_url( 'admin.php?page=' . Menu::SLUG ),
			static fn( string $action ): string => (string) wp_create_nonce( $action ),
			static fn( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action ),
			static fn(): string => wp_generate_uuid4(),
			static fn( int $actor, string $route, string $key, array $body, callable $authorize, callable $command ): array => $guard->command( $actor, $route, 'POST', $key, $body, $authorize, $command ),
			true
		);
	}

	/**
	 * Claves del módulo a partir de la clave maestra: la derivación de `Module::crypto()`, sin copiar su estado.
	 *
	 * Una prueba de paridad la compara con `Module::crypto()` por reflexión (huella y cifrado cruzado).
	 *
	 * @param string $raw Clave maestra ya decodificada.
	 */
	private static function derive( #[\SensitiveParameter] string $raw ): Encryption {
		return new Encryption(
			'v1',
			array( 'v1' => hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/encrypt/v1' ) ),
			hash_hkdf( 'sha256', $raw, 32, 'bsc-chat/fingerprint/v1' )
		);
	}

	/**
	 * Estado del canal para escribir: sesión web viva y pausa, con las mismas reglas de `Module::deliver()`.
	 *
	 * La web no tiene pausa propia. Una identidad ilegible lanza: quien llama no escribe.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Cifrado del módulo.
	 * @param callable   $alive `fn( string $sid ): bool`: la sesión web sigue viva.
	 * @param callable   $paused `fn( string $channel ): bool`: el canal está en pausa.
	 * @return Closure(string,string):string Cadena vacía, `web_closed` o `paused`.
	 */
	public static function gate( wpdb $db, Encryption $crypto, callable $alive, callable $paused ): Closure {
		return static function ( string $thread_id, string $channel ) use ( $db, $crypto, $alive, $paused ): string {
			if ( 'web' !== $channel ) {
				return true === $paused( $channel ) ? 'paused' : '';
			}
			$t   = $db->prefix . 'bsc_chat_';
			$row = $db->get_row(
				$db->prepare( "SELECT i.id,i.profile_cipher FROM `{$t}threads` t JOIN `{$t}identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d", $thread_id, self::TEAM ),
				ARRAY_A
			);
			if ( '' !== (string) $db->last_error || ! is_array( $row ) ) {
				throw new \RuntimeException( 'read_failed' );
			}
			$profile = json_decode( $crypto->decrypt( (string) $row['profile_cipher'], 'identity:' . $row['id'] ), true, 512, JSON_THROW_ON_ERROR );
			if ( ! is_array( $profile ) || ! isset( $profile[1] ) || ! is_string( $profile[1] ) ) {
				throw new \RuntimeException( 'identity_unreadable' );
			}
			return true === $alive( $profile[1] ) ? '' : 'web_closed';
		};
	}

	/**
	 * Regla privada de `Module` invocada por reflexión, para no copiarla. Sin ella no hay vínculo (falla cerrado).
	 *
	 * @param string $method Método estático de `Module`.
	 */
	private static function module_rule( string $method ): ?Closure {
		try {
			$rule = new ReflectionMethod( Module::class, $method );
		} catch ( Throwable ) {
			return null;
		}
		return static fn( mixed ...$args ): mixed => $rule->invoke( null, ...$args );
	}

	/**
	 * Pertenencia por cuenta de canal: la regla de `Module::member()`, sin copiarla.
	 *
	 * Deuda: `Module::member()` es privado, así que se invoca por reflexión (igual que ADM09). Si no se puede
	 * resolver, no hay vínculo: falla cerrado.
	 *
	 * @return (Closure(int,int,int,string):bool)|null
	 */
	private static function membership(): ?Closure {
		try {
			$rule = new ReflectionMethod( Module::class, 'member' );
		} catch ( Throwable ) {
			return null;
		}
		return static fn( int $user, int $account, int $team, string $channel ): bool => true === $rule->invoke( null, $user, $account, $team, $channel );
	}
}
