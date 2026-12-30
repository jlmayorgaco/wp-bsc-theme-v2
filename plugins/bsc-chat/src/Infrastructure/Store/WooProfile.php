<?php
/**
 * Perfil opcional en el checkout clásico: casilla, estado en el pedido, desafío tras el pago y vínculo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\ProfileChoice;
use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Http\VerificationPage;
use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Adaptador de WooCommerce de `ProfileChoice`. La tienda sigue siendo la autoridad: el estado y el desafío viven en
 * metadatos del pedido y el vínculo es `customer_id` del pedido. No busca cuentas por correo ni por nombre.
 *
 * - Casilla sin marcar por defecto, solo si la sesión viene de un enlace del chat.
 * - El consentimiento se guarda en el pedido al crearlo; sin él, nada ocurre.
 * - Tras la confirmación de la tienda (`woocommerce_payment_complete` o estado `processing`/`completed`) se llama a
 *   `ProfileChoice::choose()`, idempotente: repetir el hook no emite otro desafío.
 * - El código solo viaja por correo; en el pedido queda su huella y la huella protegida del correo de facturación.
 */
final class WooProfile {
	public const CONSENT = '_bsc_chat_profile_consent';
	public const STATE   = '_bsc_chat_profile_state';
	public const DIGEST  = '_bsc_chat_profile_digest';
	public const EXPIRES = '_bsc_chat_profile_expires';
	public const PRINT   = '_bsc_chat_profile_fp';
	public const CREATED = '_bsc_chat_profile_created';
	public const FIELD   = 'bsc_chat_profile';
	public const SEGMENT = 'verificar-chat';

	private ?object $current         = null;
	private ?VerificationPage $page = null;

	/**
	 * @param string  $key Clave de huellas de correo (32 caracteres o más).
	 * @param Closure $offered ¿Esta sesión viene de un enlace del chat? `fn(): bool`.
	 * @param Closure $posted ¿La casilla llegó marcada? `fn(): bool`.
	 * @param Closure $send Transporte de correo `fn(string $to, string $subject, string $body): bool`.
	 * @param Closure $clock Hora Unix.
	 * @param string  $verify_url Dirección absoluta de la página de verificación.
	 * @param object|null $db Conexión (`prepare`, `get_var`) para el bloqueo por pedido. Sin ella no hay bloqueo.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $key,
		private readonly Closure $offered,
		private readonly Closure $posted,
		private readonly Closure $send,
		private readonly Closure $clock,
		private readonly string $verify_url = '',
		private readonly ?object $db = null
	) {}

	/**
	 * Construye el caso de uso con sus puertos y cuelga los ganchos. Lo usan `Module` y la prueba de integración.
	 *
	 * @param string  $key Clave de huellas.
	 * @param Closure $offered Ver constructor.
	 * @param Closure $posted Ver constructor.
	 * @param Closure $send Ver constructor.
	 * @param Closure $clock Ver constructor.
	 * @param string  $verify_url Ver constructor.
	 * @param object|null $db Ver constructor.
	 */
	public static function connect( #[SensitiveParameter] string $key, Closure $offered, Closure $posted, Closure $send, Closure $clock, string $verify_url, ?object $db = null ): self {
		$profile = new self( $key, $offered, $posted, $send, $clock, $verify_url, $db );
		$verify  = new VerifyCustomer( $key, $clock, $profile->issue( ... ), $profile->consume( ... ) );
		$choice  = new ProfileChoice( $verify, $profile->read( ... ), $profile->write( ... ), $clock );
		$profile->register( $choice, new VerificationPage( $verify ) );
		return $profile;
	}

	/**
	 * Cuelga los ganchos de la tienda.
	 *
	 * @param ProfileChoice    $choice Caso de uso.
	 * @param VerificationPage $page Página de confirmación con la sesión autenticada.
	 */
	public function register( ProfileChoice $choice, VerificationPage $page ): void {
		$this->page = $page;
		add_action( 'woocommerce_review_order_before_submit', array( $this, 'render' ), 20, 0 );
		add_action(
			'woocommerce_checkout_create_order',
			function ( $order ): void {
				$this->capture( $order );
			},
			25,
			1
		);
		$after = function ( $order_id ) use ( $choice ): void {
			$this->after_payment( $choice, (int) $order_id );
		};
		add_action( 'woocommerce_payment_complete', $after, 40, 1 );
		add_action( 'woocommerce_order_status_processing', $after, 40, 1 );
		add_action( 'woocommerce_order_status_completed', $after, 40, 1 );
		add_action(
			'template_redirect',
			function () use ( $page ): void {
				$this->serve( $page );
			},
			1,
			0
		);
	}

	/** Página de confirmación conectada por register(), o null antes. */
	public function page(): ?VerificationPage {
		return $this->page;
	}

	/** Casilla opcional, sin marcar. Solo con un enlace del chat en la sesión. */
	public function render(): void {
		if ( true !== ( $this->offered )() ) {
			return;
		}
		echo '<p class="form-row bsc-chat-profile"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="' . esc_attr( self::FIELD ) . '" value="yes"> <span>' . esc_html__( 'Quiero guardar mi perfil (opcional). Te enviaremos un código a tu correo para vincularlo a mi cuenta. Sin marcar, compro como invitada.', 'bsc-2-0' ) . '</span></label></p>';
	}

	/**
	 * Guarda el consentimiento en el pedido, solo si el pedido salió de un enlace del chat.
	 *
	 * @param object $order Pedido sin guardar.
	 */
	public function capture( object $order ): void {
		if ( true !== ( $this->posted )() || '' === (string) $order->get_meta( OrderLink::MARK_THREAD ) ) {
			return;
		}
		$order->update_meta_data( self::CONSENT, 'yes' );
	}

	/**
	 * Tras la confirmación de la tienda. No hace nada sin consentimiento.
	 *
	 * @param ProfileChoice $choice Caso de uso.
	 * @param int           $order_id Pedido.
	 */
	public function after_payment( ProfileChoice $choice, int $order_id ): void {
		// Un solo proceso a la vez por pedido: dos ganchos simultáneos no pueden emitir dos desafíos.
		$lock = $this->lock( $order_id );
		if ( null === $lock ) {
			return;
		}
		try {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
			if ( ! is_object( $order ) || 'yes' !== (string) $order->get_meta( self::CONSENT ) ) {
				return;
			}
			$thread = (string) $order->get_meta( OrderLink::MARK_THREAD );
			if ( '' === $thread ) {
				return;
			}
			$this->current = $order;
			// La revisión del hilo no interviene: el pedido es la fuente y el desafío se guarda en él.
			$choice->choose( $thread, $order_id, 1, true );
		} catch ( Throwable $error ) {
			// Un perfil no completado nunca frena ni deshace un pago. El estado `requesting` permite reanudar.
			unset( $error );
		} finally {
			$this->current = null;
			$this->unlock( $lock );
		}
	}

	/**
	 * Bloqueo de nivel de base por pedido. Devuelve el nombre, '' si no hay conexión configurada o null si otro proceso lo tiene.
	 *
	 * @param int $order_id Pedido.
	 */
	private function lock( int $order_id ): ?string {
		if ( null === $this->db || $order_id < 1 ) {
			return '';
		}
		$name = 'bsc_chat_profile_' . $order_id;
		try {
			return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) ) ? $name : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Libera el bloqueo de lock().
	 *
	 * @param string $name Nombre devuelto por lock().
	 */
	private function unlock( string $name ): void {
		if ( '' === $name || null === $this->db ) {
			return;
		}
		try {
			$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Borrado de privacidad: quita las marcas del perfil de los pedidos de ese correo y desvincula la cuenta si la creó el chat.
	 *
	 * @param string $email Correo de la solicitud confirmada.
	 * @return int Pedidos modificados.
	 */
	public static function erase( string $email ): int {
		$email = strtolower( trim( $email ) );
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$count = 0;
		foreach ( wc_get_orders( array( 'limit' => -1, 'return' => 'objects', 'billing_email' => $email ) ) as $order ) {
			$keys = array( self::DIGEST, self::EXPIRES, self::PRINT, self::CONSENT, self::STATE, self::CREATED, WooCheckout::HOLD, WooCheckout::RELEASE );
			$had  = false;
			foreach ( $keys as $key ) {
				$had = $had || '' !== (string) $order->get_meta( $key );
			}
			if ( ! $had ) {
				continue;
			}
			if ( '1' === (string) $order->get_meta( self::CREATED ) ) {
				$order->set_customer_id( 0 );
			}
			foreach ( $keys as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->save();
			++$count;
		}
		return $count;
	}

	/**
	 * Estado del perfil de un pedido.
	 *
	 * @param string $thread Hilo del pedido.
	 * @param int    $order_id Pedido.
	 */
	public function read( string $thread, int $order_id ): ?string {
		$order = $this->owned( $thread, $order_id );
		$state = null === $order ? '' : (string) $order->get_meta( self::STATE );
		return '' === $state ? null : $state;
	}

	/**
	 * Cambia el estado solo si sigue siendo el esperado.
	 *
	 * @param string      $thread Hilo del pedido.
	 * @param int         $order_id Pedido.
	 * @param string|null $expected Estado esperado.
	 * @param string      $next Estado nuevo.
	 */
	public function write( string $thread, int $order_id, ?string $expected, string $next ): bool {
		$order = $this->owned( $thread, $order_id );
		if ( null === $order || ( $this->read( $thread, $order_id ) ?? null ) !== $expected ) {
			return false;
		}
		$order->update_meta_data( self::STATE, $next );
		$order->save();
		return true;
	}

	/**
	 * Emite el desafío al correo de facturación del pedido en curso y lo envía.
	 *
	 * @param string $thread Hilo.
	 * @param int    $version Revisión (sin uso aquí).
	 * @param string $digest Huella del código.
	 * @param int    $expires Vencimiento.
	 * @param string $token Código privado.
	 * @return string Identificador del comando.
	 * @throws OperationRejected `unavailable` si el correo no sale: el estado queda reanudable.
	 */
	public function issue( string $thread, int $version, string $digest, int $expires, #[SensitiveParameter] string $token ): string {
		unset( $version );
		$order = $this->current;
		$id    = substr( $digest, 0, 32 );
		if ( null === $order || (string) $order->get_meta( OrderLink::MARK_THREAD ) !== $thread ) {
			return $id;
		}
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $id;
		}
		$order->update_meta_data( self::DIGEST, $digest );
		$order->update_meta_data( self::EXPIRES, (string) $expires );
		$order->update_meta_data( self::PRINT, hash_hmac( 'sha256', $email, $this->key ) );
		$order->save();
		$body = "Para vincular tu perfil abre {$this->verify_url} con la sesión de tu cuenta, pega este código y confirma:\n\n{$token}\n\nCaduca en 15 minutos. Si no lo pediste, ignora este correo.";
		if ( true !== ( $this->send )( $email, 'Vincula tu perfil de Bubble', $body ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $id;
	}

	/**
	 * Consume el desafío: vigente, correo igual al de facturación, cuenta sin conflicto. Una sola vez.
	 *
	 * @param string $digest Huella del código.
	 * @param string $fingerprint Huella del correo de la cuenta autenticada.
	 * @param int    $account Cuenta autenticada.
	 * @param int    $now Hora Unix.
	 */
	public function consume( string $digest, string $fingerprint, int $account, int $now ): bool {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'objects',
				'meta_key'   => self::DIGEST, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $digest, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$order  = $orders[0] ?? null;
		if ( ! is_object( $order ) || ProfileChoice::REQUESTED !== (string) $order->get_meta( self::STATE ) || (int) $order->get_meta( self::EXPIRES ) <= $now
			|| ! hash_equals( (string) $order->get_meta( self::PRINT ), $fingerprint ) ) {
			return false;
		}
		$owner = (int) $order->get_customer_id();
		if ( $account < 1 || ( $owner > 0 && $owner !== $account ) ) {
			return false;
		}
		if ( 0 === $owner ) {
			$order->update_meta_data( self::CREATED, '1' );
		}
		$order->set_customer_id( $account );
		$order->delete_meta_data( self::DIGEST );
		$order->delete_meta_data( self::EXPIRES );
		$order->delete_meta_data( self::PRINT );
		$order->update_meta_data( self::STATE, ProfileChoice::LINKED );
		$order->save();
		return true;
	}

	/** Hora para las dependencias que la piden. */
	public function now(): int {
		return ( $this->clock )();
	}

	/** Atiende `<tienda>/verificar-chat/`: GET muestra, POST confirma con nonce y sesión. Fuera de esa ruta no hace nada. */
	private function serve( VerificationPage $page ): void {
		$path = rawurldecode( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security
		if ( ! str_ends_with( rtrim( $path, '/' ), '/' . self::SEGMENT ) ) {
			return;
		}
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security
		nocache_headers();
		if ( 'POST' === $method ) {
			$post = array();
			foreach ( array( 'nonce', 'token', 'consent' ) as $field ) {
				if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security
					$post[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security
				}
			}
			$done = $page->submit( 'POST', $post );
			wp_die( esc_html( $done ? 'Tu perfil quedó vinculado a tu cuenta.' : 'No pudimos vincular el perfil. Revisa el código o pide uno nuevo por el chat.' ), esc_html__( 'Vincular mi perfil', 'bsc-2-0' ), array( 'response' => $done ? 200 : 400 ) );
		}
		get_header();
		$page->render();
		get_footer();
		exit;
	}

	/**
	 * Pedido cuyo hilo coincide con el indicado.
	 *
	 * @param string $thread Hilo.
	 * @param int    $order_id Pedido.
	 */
	private function owned( string $thread, int $order_id ): ?object {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		return is_object( $order ) && (string) $order->get_meta( OrderLink::MARK_THREAD ) === $thread ? $order : null;
	}
}
