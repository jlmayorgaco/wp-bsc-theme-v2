<?php
/**
 * Lectura del cumpleaños y del cupón anual de la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Adaptador del libro de `PlanBirthday` sobre lo que el tema ya guarda (`emails/bsc-followup-emails.php`):
 *  - `bsc_birthday` (meta de usuario, `AAAA-MM-DD` o `DD/MM/AAAA` heredado);
 *  - `_bsc_birthday_email_year`, `_bsc_birthday_coupon_id`, `_bsc_birthday_coupon_code` y `_bsc_birthday_coupon_year`;
 *  - el cupón de WooCommerce con `_bsc_email_coupon_source = birthday` y `_bsc_email_coupon_user_id`.
 *
 * Solo LEE el cupón: no crea ni modifica ninguno, y no conoce el porcentaje ni la vigencia (salen del cupón). Lo único que
 * escribe es la fecha que la persona dio (día y mes) y la marca propia `_bsc_birthday_chat_year`; nunca toca las del correo.
 *
 * El tema exige `AAAA-MM-DD` con un año. Como el chat no pide ni guarda el año de nacimiento, se guarda un año marcador
 * bisiesto (`PLACEHOLDER_YEAR`) que el recorrido del tema reconoce por `-MM-DD`. Es una decisión de negocio pendiente (ver
 * la evidencia de OUT06): ese año aparece si alguien abre la ficha de la cuenta.
 */
final class BirthdayBenefit {
	/** Año marcador: bisiesto, para poder guardar el 29 de febrero. */
	public const PLACEHOLDER_YEAR = 1904;

	/** Marca anual del chat. */
	public const CHAT_YEAR_KEY = '_bsc_birthday_chat_year';

	/**
	 * Inyecta la resolución de la cuenta verificada de un hilo.
	 *
	 * @param Closure $owner_of `fn( string $thread ): ?int`: la cuenta verificada del hilo (p. ej. `identity_of()->customer_id`
	 *                          solo si `verified_at` no es nulo). Nunca lo que la persona escriba.
	 */
	public function __construct( private readonly Closure $owner_of ) {}

	/**
	 * Funciones del libro de `PlanBirthday`.
	 *
	 * @return array<string,Closure>
	 */
	public function ledger(): array {
		return array(
			'birthday'      => fn( int $user ): array => $this->birthday( $user ),
			'subject'       => fn( int $user ): ?array => $this->subject( $user ),
			'benefit'       => fn( int $user ): array => $this->benefit( $user ),
			'save_birthday' => fn( int $user, int $month, int $day ): bool => $this->save_birthday( $user, $month, $day ),
			'mark_chat'     => fn( int $user, int $year ): bool => $this->mark_chat( $user, $year ),
			'owner'         => fn( string $thread ): ?int => $this->owner( $thread ),
		);
	}

	/**
	 * Día y mes guardados, con la misma lectura que el tema (`AAAA-MM-DD` y `DD/MM/AAAA`).
	 *
	 * @param int $user Cuenta.
	 * @return array{state:string,month:int,day:int}
	 */
	public function birthday( int $user ): array {
		$raw = trim( (string) get_user_meta( $user, 'bsc_birthday', true ) );
		if ( '' === $raw ) {
			return array(
				'state' => 'none',
				'month' => 0,
				'day'   => 0,
			);
		}
		$parts = array();
		if ( function_exists( 'bsc_parse_birthday_month_day' ) ) {
			$parts = bsc_parse_birthday_month_day( $raw );
		} elseif ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $raw, $m ) ) {
			$parts = array(
				'month' => $m[2],
				'day'   => $m[3],
			);
		} elseif ( 1 === preg_match( '/^(\d{2})\/(\d{2})\/(\d{4})$/D', $raw, $m ) ) {
			$parts = array(
				'month' => $m[2],
				'day'   => $m[1],
			);
		}
		$month = (int) ( $parts['month'] ?? 0 );
		$day   = (int) ( $parts['day'] ?? 0 );
		// El año de la fecha no cuenta: 1904 es bisiesto, así que el 29 de febrero de cualquier año guardado vale.
		if ( array() === $parts || ! checkdate( $month, $day, self::PLACEHOLDER_YEAR ) ) {
			return array(
				'state' => 'invalid',
				'month' => 0,
				'day'   => 0,
			);
		}
		return array(
			'state' => 'valid',
			'month' => $month,
			'day'   => $day,
		);
	}

	/**
	 * Guarda día y mes como `1904-MM-DD` y comprueba que el tema los lee igual; si no, deja la cuenta como estaba.
	 *
	 * @param int $user Cuenta.
	 * @param int $month Mes.
	 * @param int $day Día.
	 * @return bool Verdadero solo si el valor guardado se vuelve a leer idéntico y el tema lo acepta.
	 */
	public function save_birthday( int $user, int $month, int $day ): bool {
		if ( $user < 1 || ! checkdate( $month, $day, self::PLACEHOLDER_YEAR ) || 'none' !== $this->birthday( $user )['state'] ) {
			return false; // Nunca pisa una fecha existente, válida o no: la corrige la persona en su cuenta.
		}
		$value = sprintf( '%04d-%02d-%02d', self::PLACEHOLDER_YEAR, $month, $day );
		if ( ! $this->theme_accepts( $value ) ) {
			return false;
		}
		update_user_meta( $user, 'bsc_birthday', $value );
		$back = $this->birthday( $user );
		if ( 'valid' === $back['state'] && $month === $back['month'] && $day === $back['day'] && get_user_meta( $user, 'bsc_birthday', true ) === $value ) {
			return true;
		}
		delete_user_meta( $user, 'bsc_birthday' );
		return false;
	}

	/**
	 * Cuenta y correo para la evidencia, con la clave seudónima del tema.
	 *
	 * @param int $user Cuenta.
	 * @return array{email:string,person:string,aliases:list<string>}|null
	 */
	public function subject( int $user ): ?array {
		$data  = get_userdata( $user );
		$email = is_object( $data ) ? strtolower( trim( (string) ( $data->user_email ?? '' ) ) ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}
		$person = function_exists( 'bsc_marketing_reminder_person_key' )
			? (string) bsc_marketing_reminder_person_key( $email, $user )
			: hash_hmac( 'sha256', 'u:' . $user, wp_salt( 'auth' ) );
		$guest  = function_exists( 'bsc_marketing_reminder_person_key' )
			? (string) bsc_marketing_reminder_person_key( $email )
			: hash_hmac( 'sha256', 'e:' . $email, wp_salt( 'auth' ) );
		return array(
			'email'   => $email,
			'person'  => $person,
			'aliases' => array( $guest ), // La persona como invitada, antes de registrarse.
		);
	}

	/**
	 * Marcas del correo y del chat, y el cupón real si existe.
	 *
	 * @param int $user Cuenta.
	 * @return array{email_year:string,chat_year:string,coupon:?array<string,mixed>}
	 * @throws RuntimeException Si WooCommerce no está disponible o el cupón no se puede leer: quien llama no debe mostrar nada.
	 */
	public function benefit( int $user ): array {
		$out  = array(
			'email_year' => (string) get_user_meta( $user, '_bsc_birthday_email_year', true ),
			'chat_year'  => (string) get_user_meta( $user, self::CHAT_YEAR_KEY, true ),
			'coupon'     => null,
		);
		$id   = (int) get_user_meta( $user, '_bsc_birthday_coupon_id', true );
		$code = (string) get_user_meta( $user, '_bsc_birthday_coupon_code', true );
		$year = (string) get_user_meta( $user, '_bsc_birthday_coupon_year', true );
		if ( $id < 1 || '' === $code ) {
			return $out;
		}
		if ( ! class_exists( 'WC_Coupon' ) ) {
			throw new RuntimeException( 'coupon_api_unavailable' );
		}
		try {
			$coupon = new \WC_Coupon( $id );
			if ( (int) $coupon->get_id() !== $id || strtoupper( (string) $coupon->get_code() ) !== strtoupper( $code ) ) {
				return $out; // El cupón guardado ya no existe o es otro: no hay beneficio que mostrar.
			}
			$emails  = (array) $coupon->get_email_restrictions();
			$expires = $coupon->get_date_expires();
			$owner   = (int) $coupon->get_meta( '_bsc_email_coupon_user_id' );
			$source  = (string) $coupon->get_meta( '_bsc_email_coupon_source' );
			$limit   = (int) $coupon->get_usage_limit();
			$used    = (int) $coupon->get_usage_count();
		} catch ( Throwable ) {
			throw new RuntimeException( 'coupon_unreadable' );
		}
		$out['coupon'] = array(
			'code'       => strtoupper( $code ),
			'year'       => $year,
			'source'     => $source,
			'email'      => 1 === count( $emails ) ? strtolower( (string) reset( $emails ) ) : '',
			'user'       => $owner,
			'expires_at' => is_object( $expires ) ? (int) $expires->getTimestamp() : null,
			'limit'      => $limit,
			'used'       => $used,
		);
		return $out;
	}

	/**
	 * Marca propia del chat. No toca la del correo.
	 *
	 * @param int $user Cuenta.
	 * @param int $year Año local.
	 */
	public function mark_chat( int $user, int $year ): bool {
		if ( $user < 1 || $year < 2000 || $year > 2100 ) {
			return false;
		}
		update_user_meta( $user, self::CHAT_YEAR_KEY, (string) $year );
		$stored = (string) get_user_meta( $user, self::CHAT_YEAR_KEY, true );
		return (string) $year === $stored;
	}

	/**
	 * Cuenta verificada del hilo.
	 *
	 * @param string $thread Hilo.
	 */
	public function owner( string $thread ): ?int {
		$owner = ( $this->owner_of )( $thread );
		return is_int( $owner ) && $owner > 0 ? $owner : null;
	}

	/**
	 * Si el validador del tema (cuando está cargado) acepta el valor.
	 *
	 * @param string $value `AAAA-MM-DD`.
	 */
	private function theme_accepts( string $value ): bool {
		if ( function_exists( 'bsc_customers_is_valid_birthday' ) && ! bsc_customers_is_valid_birthday( $value ) ) {
			return false;
		}
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
	}
}
