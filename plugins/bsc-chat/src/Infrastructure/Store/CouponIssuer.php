<?php
/**
 * Emisión de cupones de campaña con la API de WooCommerce.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Outreach\Offer;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Adaptador del libro de {@see \BSC\Chat\Application\Outreach\IssueOffer}.
 *
 * Crea cupones solo con `WC_Coupon` (`set_*` y `save()`): nunca escribe en `posts` ni en `postmeta` por su cuenta. Cada
 * cupón queda con uso único (`usage_limit` y `usage_limit_per_user` en 1), restringido al correo de la cuenta, no
 * combinable con otros (`individual_use`), con vencimiento, y marcado con `_bsc_offer_campaign`, `_bsc_offer_user_id`
 * y `_bsc_offer_commit`. Tras guardar, lo vuelve a leer y compara; si algo no quedó como se pidió lo borra y falla.
 *
 * El código es una función de la campaña, la cuenta y un secreto: la misma persona recibe siempre el mismo código en la
 * misma campaña (repetir es seguro y nunca crea un segundo cupón) y nadie puede deducir el de otra.
 *
 * Presupuesto: un contador por campaña y un registro por persona, en opciones de WordPress. El contador solo se toca
 * dentro de la sección crítica que inyecta `$lock`. Se suma ANTES de crear el cupón y se resta si falla: ante un corte, el
 * error va hacia gastar de más en el papel (nunca emitir de más). Reconstruir el contador desde los cupones es una
 * tarea de conciliación pendiente.
 */
final class CouponIssuer {
	/** Prefijo de las opciones de presupuesto. */
	private const OPTION = 'bsc_chat_offer_';

	/**
	 * Construye el adaptador.
	 *
	 * @param string  $secret Secreto de al menos 32 caracteres para derivar los códigos (ver `Module::configuration`).
	 * @param Closure $lock `fn( string $resource, Closure $work ): mixed`: ejecuta `$work` con exclusión entre procesos
	 *                      (en el tema, `BSC_DB_Lock::run`). Sin exclusión real, dos procesos pueden pasarse del presupuesto.
	 * @throws InvalidArgumentException Si el secreto es corto.
	 */
	public function __construct( private readonly string $secret, private readonly Closure $lock ) {
		if ( strlen( $secret ) < 32 ) {
			throw new InvalidArgumentException( 'secret_too_short' );
		}
	}

	/**
	 * Funciones del libro de `IssueOffer`.
	 *
	 * @return array<string,Closure>
	 */
	public function ledger(): array {
		return array(
			'atomic'   => fn( string $campaign, Closure $work ): mixed => ( $this->lock )( self::OPTION . $campaign, $work ),
			'existing' => fn( string $campaign, int $user ): ?array => $this->existing( $campaign, $user ),
			'paused'   => fn( string $campaign ): bool => $this->paused( $campaign ),
			'pause'    => fn( string $campaign, string $reason ): bool => $this->pause( $campaign, $reason ),
			'spent'    => fn( string $campaign ): int => $this->spent( $campaign ),
			'reserve'  => fn( string $campaign, int $user, int $commit, int $budget ): string => $this->reserve( $campaign, $user, $commit, $budget ),
			'release'  => fn( string $campaign, int $user, int $commit ): bool => $this->release( $campaign, $user, $commit ),
			'email'    => fn( int $user ): ?string => $this->email( $user ),
			'create'   => fn( Offer $offer, int $user, string $email, int $expires ): array => $this->create( $offer, $user, $email, $expires ),
		);
	}

	/**
	 * Código de la persona en la campaña.
	 *
	 * @param string $campaign Campaña.
	 * @param int    $user Cuenta.
	 */
	public function code_for( string $campaign, int $user ): string {
		return 'BSC-' . strtoupper( substr( hash_hmac( 'sha256', $campaign . '|' . $user, $this->secret ), 0, 12 ) );
	}

	/**
	 * Cupón que la persona ya tiene en esta campaña.
	 *
	 * @param string $campaign Campaña.
	 * @param int    $user Cuenta.
	 * @return array{code:string,expires_at:int}|null
	 * @throws RuntimeException Si el código lo usa un cupón que no es de esta persona y campaña.
	 */
	public function existing( string $campaign, int $user ): ?array {
		$this->require_woocommerce();
		$code = wc_format_coupon_code( $this->code_for( $campaign, $user ) );
		$id   = (int) wc_get_coupon_id_by_code( $code );
		if ( $id < 1 ) {
			return null;
		}
		$coupon = new \WC_Coupon( $id );
		if ( $campaign !== (string) $coupon->get_meta( '_bsc_offer_campaign' ) || (string) $user !== (string) $coupon->get_meta( '_bsc_offer_user_id' ) ) {
			throw new RuntimeException( 'code_collision' );
		}
		$expires = $coupon->get_date_expires();
		return array(
			'code'       => (string) $coupon->get_code(),
			'expires_at' => null === $expires ? 0 : (int) $expires->getTimestamp(),
		);
	}

	/**
	 * Si la campaña está pausada.
	 *
	 * @param string $campaign Campaña.
	 */
	public function paused( string $campaign ): bool {
		return '' !== (string) get_option( self::OPTION . 'pause_' . $campaign, '' );
	}

	/**
	 * Pausa la campaña. No se reanuda sola: reanudar es una decisión de una persona (pendiente de diseñar).
	 *
	 * @param string $campaign Campaña.
	 * @param string $reason Motivo corto.
	 * @return bool Verdadero si quedó pausada.
	 */
	public function pause( string $campaign, string $reason ): bool {
		$value = '' === $reason ? 'paused' : substr( $reason, 0, 40 );
		update_option( self::OPTION . 'pause_' . $campaign, $value, false );
		return $this->paused( $campaign );
	}

	/**
	 * Pesos comprometidos de la campaña.
	 *
	 * @param string $campaign Campaña.
	 */
	public function spent( string $campaign ): int {
		return max( 0, (int) get_option( self::OPTION . 'spent_' . $campaign, 0 ) );
	}

	/**
	 * Reserva el compromiso de una persona. Idempotente por persona.
	 *
	 * @param string $campaign Campaña.
	 * @param int    $user Cuenta.
	 * @param int    $commit Pesos que compromete.
	 * @param int    $budget Presupuesto total.
	 * @return string `ok`, `exhausted` o `failed`.
	 */
	public function reserve( string $campaign, int $user, int $commit, int $budget ): string {
		if ( $commit < 1 || $user < 1 ) {
			return 'failed';
		}
		if ( false !== get_option( $this->person_key( $campaign, $user ), false ) ) {
			return 'ok'; // Un intento anterior ya la contó; no se cuenta dos veces.
		}
		$spent = $this->spent( $campaign );
		if ( $spent + $commit > $budget ) {
			return 'exhausted';
		}
		$key = self::OPTION . 'spent_' . $campaign;
		update_option( $key, $spent + $commit, false );
		if ( $this->spent( $campaign ) !== $spent + $commit ) {
			return 'failed';
		}
		if ( ! add_option( $this->person_key( $campaign, $user ), $commit, '', false ) ) {
			update_option( $key, $spent, false );
			return 'failed';
		}
		return 'ok';
	}

	/**
	 * Devuelve una reserva cuando el cupón no se pudo crear.
	 *
	 * @param string $campaign Campaña.
	 * @param int    $user Cuenta.
	 * @param int    $commit Pesos reservados.
	 * @return bool Verdadero si el contador quedó como antes de reservar.
	 */
	public function release( string $campaign, int $user, int $commit ): bool {
		$before = $this->spent( $campaign );
		delete_option( $this->person_key( $campaign, $user ) );
		update_option( self::OPTION . 'spent_' . $campaign, max( 0, $before - $commit ), false );
		return $this->spent( $campaign ) === max( 0, $before - $commit );
	}

	/**
	 * Correo de la cuenta, el que ya tiene la tienda.
	 *
	 * @param int $user Cuenta.
	 */
	public function email( int $user ): ?string {
		$data  = get_userdata( $user );
		$email = is_object( $data ) ? strtolower( trim( (string) ( $data->user_email ?? '' ) ) ) : '';
		return '' !== $email && is_email( $email ) ? $email : null;
	}

	/**
	 * Crea el cupón con la API de WooCommerce y lo comprueba leyéndolo de nuevo.
	 *
	 * @param Offer  $offer Oferta (un tipo que sea cupón).
	 * @param int    $user Cuenta.
	 * @param string $email Correo de la cuenta.
	 * @param int    $expires Vencimiento, segundos UTC.
	 * @return array{code:string,expires_at:int}
	 * @throws RuntimeException Si WooCommerce no está, no guarda o lo guardado no coincide (el cupón se borra).
	 */
	public function create( Offer $offer, int $user, string $email, int $expires ): array {
		$this->require_woocommerce();
		if ( ! $offer->is_coupon() || $user < 1 || $expires < 1 ) {
			throw new RuntimeException( 'invalid_coupon' );
		}
		$code = wc_format_coupon_code( $this->code_for( $offer->campaign, $user ) );
		if ( '' === $code || (int) wc_get_coupon_id_by_code( $code ) > 0 ) {
			throw new RuntimeException( 'code_unavailable' );
		}
		$coupon = null;
		try {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
			$coupon->set_description( 'Oferta de campaña ' . $offer->campaign );
			$coupon->set_discount_type( $offer->discount_type() );
			$coupon->set_amount( $offer->amount() );
			$coupon->set_individual_use( true );
			$coupon->set_free_shipping( Offer::FREE_SHIPPING === $offer->kind );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->set_email_restrictions( array( $email ) );
			$coupon->set_date_expires( $expires );
			if ( Offer::PERCENT === $offer->kind ) {
				$coupon->set_maximum_amount( (string) $offer->max_spend );
			}
			if ( Offer::GIFT === $offer->kind ) {
				$coupon->set_product_ids( array( $offer->product_id ) );
				$coupon->set_limit_usage_to_x_items( 1 );
			}
			$coupon->update_meta_data( '_bsc_offer_campaign', $offer->campaign );
			$coupon->update_meta_data( '_bsc_offer_user_id', (string) $user );
			$coupon->update_meta_data( '_bsc_offer_commit', (string) $offer->commitment() );
			$coupon->save();
			$id = (int) $coupon->get_id();
			if ( $id < 1 ) {
				throw new RuntimeException( 'not_saved' );
			}
			$saved = new \WC_Coupon( $id );
			if ( ! $this->matches( $saved, $offer, $user, $email, $expires, $code ) ) {
				throw new RuntimeException( 'mismatch' );
			}
		} catch ( Throwable ) {
			if ( $coupon instanceof \WC_Coupon && (int) $coupon->get_id() > 0 ) {
				try {
					$coupon->delete( true );
				} catch ( Throwable ) {
					throw new RuntimeException( 'save_failed_and_not_deleted' );
				}
			}
			throw new RuntimeException( 'save_failed' );
		}
		return array(
			'code'       => $code,
			'expires_at' => $expires,
		);
	}

	/**
	 * Compara lo guardado con lo pedido.
	 *
	 * @param \WC_Coupon $saved Cupón releído.
	 * @param Offer      $offer Oferta.
	 * @param int        $user Cuenta.
	 * @param string     $email Correo.
	 * @param int        $expires Vencimiento.
	 * @param string     $code Código.
	 */
	private function matches( \WC_Coupon $saved, Offer $offer, int $user, string $email, int $expires, string $code ): bool {
		$date = $saved->get_date_expires();
		return $code === (string) $saved->get_code()
			&& $offer->discount_type() === (string) $saved->get_discount_type()
			&& (float) $offer->amount() === (float) $saved->get_amount()
			&& 1 === (int) $saved->get_usage_limit()
			&& 1 === (int) $saved->get_usage_limit_per_user()
			&& array( $email ) === array_map( 'strtolower', (array) $saved->get_email_restrictions() )
			&& null !== $date && $expires === (int) $date->getTimestamp()
			&& ( Offer::FREE_SHIPPING === $offer->kind ) === (bool) $saved->get_free_shipping()
			&& true === (bool) $saved->get_individual_use()
			&& $offer->campaign === (string) $saved->get_meta( '_bsc_offer_campaign' )
			&& (string) $user === (string) $saved->get_meta( '_bsc_offer_user_id' );
	}

	/**
	 * Clave del registro de una persona en una campaña.
	 *
	 * @param string $campaign Campaña.
	 * @param int    $user Cuenta.
	 */
	private function person_key( string $campaign, int $user ): string {
		return self::OPTION . 'p_' . substr( hash( 'sha256', $campaign . '|' . $user ), 0, 32 );
	}

	/**
	 * Exige que WooCommerce esté cargado.
	 *
	 * @throws RuntimeException Si WooCommerce no está cargado.
	 */
	private function require_woocommerce(): void {
		if ( ! class_exists( '\WC_Coupon' ) || ! function_exists( 'wc_format_coupon_code' ) || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			throw new RuntimeException( 'woocommerce_unavailable' );
		}
	}
}
