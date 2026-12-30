<?php
/** Alta voluntaria limitada a un pedido pagado de WhatsApp. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\Sales\GuestProfile;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use Closure;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use wpdb;

/** Woo CRUD para un único pedido. Los enlaces nunca conceden permisos comerciales. */
final readonly class WooGuestProfile {
	public const PATH = '/crear-perfil-compra/';
	private const CONSENT = '_bsc_chat_guest_consent';
	private const STATE = '_bsc_chat_guest_state';
	private const DIGEST = '_bsc_chat_guest_digest';
	private const EMAIL = '_bsc_chat_guest_email_fp';
	private const EXPIRES = '_bsc_chat_guest_expires';
	private const WINDOW = '_bsc_chat_guest_window';
	private const ATTEMPTS = '_bsc_chat_guest_attempts';
	private UnitOfWork $work;

	/**
	 * @param wpdb $db Conexión compartida de la tienda.
	 * @param string $key Clave secreta de huellas.
	 * @param Closure $enabled Flag operativo sin argumentos.
	 * @param Closure $authorised Comprueba hilo, identidad y pago conciliado de (hilo, pedido).
	 * @param Closure $send Transporte transaccional (correo, asunto, cuerpo): bool.
	 * @param string $verify_url URL HTTPS absoluta de PATH.
	 */
	public function __construct( private wpdb $db, #[SensitiveParameter] private string $key, private Closure $enabled, private Closure $authorised, private Closure $send, private string $verify_url ) {
		if ( strlen( $key ) < 32 ) {
			throw new RuntimeException( 'invalid_guest_configuration' );
		}
		$this->work = new UnitOfWork( $db );
	}

	private function eligible( object $order, string $thread, bool $consent ): bool {
		return CommandInput::uuid( $thread ) && 'bsc-whatsapp' === $order->get_created_via() &&
			$thread === (string) $order->get_meta( OrderLink::MARK_THREAD ) &&
			GuestProfile::eligible( true === ( $this->enabled )(), true === ( $this->authorised )( $thread, (int) $order->get_id() ), $order->is_paid(), (int) $order->get_customer_id(), $consent );
	}

	private function email( object $order ): string {
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		return strlen( $email ) <= 254 && filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
	}

	/** Invocar fuera de una transacción y solo ante una elección explícita. */
	public function request( string $thread, int $order_id, bool $consent ): bool {
		$url = parse_url( $this->verify_url );
		if ( $order_id < 1 || ! $consent || ! is_array( $url ) || 'https' !== ( $url['scheme'] ?? '' ) || empty( $url['host'] ) || isset( $url['fragment'] ) || isset( $url['user'] ) ) {
			return false;
		}
		try {
			$delivery = $this->work->run( function () use ( $thread, $order_id ): ?array {
				$this->work->lock( 'guest-profile-order:' . $order_id );
				$order = wc_get_order( $order_id );
				if ( ! is_object( $order ) || ! $this->eligible( $order, $thread, true ) ) {
					return null;
				}
				$email = $this->email( $order );
				$now = time();
				$state = (string) $order->get_meta( self::STATE );
				if ( '' === $email || 'linked' === $state || ( in_array( $state, array( 'pending', 'sent' ), true ) && (int) $order->get_meta( self::EXPIRES ) > $now ) ) {
					return null;
				}
				$window = (int) $order->get_meta( self::WINDOW );
				$attempts = (int) $order->get_meta( self::ATTEMPTS );
				if ( $window <= $now - 3600 || $window > $now ) {
					$window = $now;
					$attempts = 0;
				}
				if ( $attempts >= 3 ) {
					return null;
				}
				$token = bin2hex( random_bytes( 32 ) );
				$digest = hash( 'sha256', $token );
				$order->update_meta_data( self::CONSENT, 'yes' );
				$order->update_meta_data( self::STATE, 'pending' );
				$order->update_meta_data( self::DIGEST, $digest );
				$order->update_meta_data( self::EMAIL, hash_hmac( 'sha256', $email, $this->key ) );
				$order->update_meta_data( self::EXPIRES, $now + GuestProfile::TTL );
				$order->update_meta_data( self::WINDOW, $window );
				$order->update_meta_data( self::ATTEMPTS, $attempts + 1 );
				if ( ! $order->save() ) {
					throw new RuntimeException( 'order_save_failed' );
				}
				return array( $email, $token, $digest );
			} );
			if ( null === $delivery ) {
				return false;
			}
			[ $email, $token, $digest ] = $delivery;
			$link = $this->verify_url . '#' . $order_id . '.' . $token;
			try {
				$sent = true === ( $this->send )( $email, 'Crear tu perfil de Bubble', "Para crear tu perfil y asociar únicamente esta compra, abre el enlace y confirma:\n\n{$link}\n\nCaduca en 15 minutos. Si no lo pediste, ignora este correo." );
			} catch ( Throwable $error ) {
				$sent = false;
			}
			$this->work->run( function () use ( $order_id, $digest, $sent ): void {
				$this->work->lock( 'guest-profile-order:' . $order_id );
				$order = wc_get_order( $order_id );
				if ( ! is_object( $order ) || 'pending' !== (string) $order->get_meta( self::STATE ) || ! hash_equals( $digest, (string) $order->get_meta( self::DIGEST ) ) ) {
					return;
				}
				$order->update_meta_data( self::STATE, $sent ? 'sent' : 'failed' );
				if ( ! $sent ) {
					$order->delete_meta_data( self::DIGEST );
					$order->delete_meta_data( self::EMAIL );
					$order->delete_meta_data( self::EXPIRES );
				}
				$order->save();
			} );
			return $sent;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Confirma un único pedido tras POST con nonce validado por la ruta. */
	public function confirm( #[SensitiveParameter] string $value, bool $consent ): bool {
		$parts = GuestProfile::parse( $value );
		if ( ! $consent || null === $parts ) {
			return false;
		}
		$created = 0;
		try {
			// Obtiene la huella antes de abrir la transacción. Ambos bloqueos deben preceder
			// la primera lectura consistente en REPEATABLE READ.
			$initial = wc_get_order( $parts['order'] );
			if ( ! is_object( $initial ) || 'yes' !== (string) $initial->get_meta( self::CONSENT ) ||
				! in_array( (string) $initial->get_meta( self::STATE ), array( 'pending', 'sent' ), true ) ||
				(int) $initial->get_meta( self::EXPIRES ) <= time() ||
				! hash_equals( (string) $initial->get_meta( self::DIGEST ), hash( 'sha256', $parts['token'] ) ) ) {
				return false;
			}
			$initial_email = $this->email( $initial );
			if ( '' === $initial_email ) {
				return false;
			}
			$initial_fp = hash_hmac( 'sha256', $initial_email, $this->key );
			return $this->work->run( function () use ( $parts, $initial_fp, &$created ): bool {
				$id = $parts['order'];
				$this->work->lock( 'guest-profile-order:' . $id );
				$this->work->lock( 'guest-profile-email:' . $initial_fp );
				$order = wc_get_order( $id );
				if ( ! is_object( $order ) || 'yes' !== (string) $order->get_meta( self::CONSENT ) ||
					! in_array( (string) $order->get_meta( self::STATE ), array( 'pending', 'sent' ), true ) ||
					(int) $order->get_meta( self::EXPIRES ) <= time() ||
					! hash_equals( (string) $order->get_meta( self::DIGEST ), hash( 'sha256', $parts['token'] ) ) ||
					! $this->eligible( $order, (string) $order->get_meta( OrderLink::MARK_THREAD ), true ) ) {
					return false;
				}
				$email = $this->email( $order );
				$fp = hash_hmac( 'sha256', $email, $this->key );
				if ( '' === $email || ! hash_equals( $initial_fp, $fp ) || ! hash_equals( (string) $order->get_meta( self::EMAIL ), $fp ) ) {
					return false;
				}
				$user = get_user_by( 'email', $email );
				if ( ! $user ) {
					// El tema excluye las altas de checkout de su bienvenida en user_register.
					// Evitar también woocommerce_created_customer y la asociación de compras históricas.
					$result = wp_insert_user(
						array(
							'user_login' => 'bsc_' . bin2hex( random_bytes( 12 ) ),
							'user_pass'  => bin2hex( random_bytes( 32 ) ),
							'user_email' => $email,
							'role'       => 'customer',
							'meta_input' => array( '_bsc_checkout_account' => 'yes' ),
						)
					);
					if ( is_wp_error( $result ) || (int) $result < 1 ) {
						return false;
					}
					$created = (int) $result;
					$user = get_user_by( 'id', $created );
				}
				if ( ! $user || array( 'customer' ) !== array_values( (array) $user->roles ) ||
					user_can( $user, 'manage_options' ) || user_can( $user, 'edit_users' ) || user_can( $user, 'manage_woocommerce' ) || user_can( $user, 'edit_posts' ) ||
					strtolower( (string) $user->user_email ) !== $email ) {
					throw new RuntimeException( 'invalid_customer' );
				}
				$order->set_customer_id( (int) $user->ID );
				$order->update_meta_data( self::STATE, 'linked' );
				foreach ( array( self::DIGEST, self::EMAIL, self::EXPIRES ) as $meta ) {
					$order->delete_meta_data( $meta );
				}
				if ( ! $order->save() ) {
					throw new RuntimeException( 'order_save_failed' );
				}
				return true;
			} );
		} catch ( Throwable $error ) {
			if ( $created > 0 && function_exists( 'clean_user_cache' ) ) {
				clean_user_cache( $created );
			}
			return false;
		}
	}
}
