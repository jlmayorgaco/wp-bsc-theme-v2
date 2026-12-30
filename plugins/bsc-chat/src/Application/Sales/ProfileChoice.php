<?php
/**
 * Perfil opcional después de comprar: invitada por defecto, cuenta solo con consentimiento y correo verificado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use Closure;
use SensitiveParameter;

/**
 * Decide, sin ver ningún dato personal, qué pasa con el perfil de una compra ya hecha.
 *
 * - Invitada: la compra termina sin perfil. Rechazar o no responder es el estado normal y no deja otra huella que la decisión.
 * - Aceptar solo pide un desafío al correo que el servidor resuelve del hilo (VerifyCustomer). Nunca asocia por coincidencia
 *   de correo ni de nombre: la cuenta se vincula únicamente cuando la propia dueña confirma el desafío con su sesión.
 * - Repetir la misma elección es idempotente: no emite otro desafío ni repite efectos. Una petición interrumpida se reanuda.
 * - Solo recibe identificadores (hilo, pedido, versión). Ni direcciones, ni teléfonos, ni correos entran ni se registran aquí.
 *
 * Estados guardados por (hilo, pedido): `declined`, `requesting:<unix>`, `requested`, `linked`.
 */
final readonly class ProfileChoice {
	public const GUEST     = 'guest';
	public const DECLINED  = 'declined';
	public const REQUESTED = 'requested';
	public const LINKED    = 'linked';
	public const WORKING   = 'requesting';

	/** Aviso fijo del canal: dirige a la tienda protegida y no pide nada sensible. */
	public const CHANNEL_NOTICE = 'Completa el envío y el pago en la tienda segura. Este chat nunca te pide datos privados.';

	/** Segundos que una petición en curso se considera viva antes de poder reanudarla. */
	private const LEASE = 60;

	/**
	 * @param VerifyCustomer $verify Desafío por correo y vínculo explícito.
	 * @param Closure        $read Lee el estado de (hilo, pedido), o null.
	 * @param Closure        $write Compara y cambia: (hilo, pedido, esperado|null, nuevo): bool. Atómico.
	 * @param Closure        $clock Hora Unix.
	 * @phpstan-param Closure(string,int):?string $read
	 * @phpstan-param Closure(string,int,?string,string):bool $write
	 * @phpstan-param Closure():int $clock
	 */
	public function __construct( private VerifyCustomer $verify, private Closure $read, private Closure $write, private Closure $clock ) {}

	/**
	 * Registra la elección de la clienta tras el pago.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $order_id Pedido ya vinculado.
	 * @param int    $version Revisión esperada del hilo.
	 * @param bool   $consent Verdadero solo si aceptó de forma explícita.
	 * @return string `guest`, `declined`, `requesting`, `requested` o `linked`.
	 * @throws OperationRejected `invalid_request` ante identificadores inválidos; el motivo de VerifyCustomer si no puede emitir.
	 */
	public function choose( string $thread_id, int $order_id, int $version, bool $consent ): string {
		if ( $order_id < 1 || $version < 1 || ! CommandInput::uuid( $thread_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = ( $this->read )( $thread_id, $order_id );
		if ( self::LINKED === $state || self::REQUESTED === $state ) {
			return $state;
		}
		if ( ! $consent ) {
			if ( null === $state ) {
				( $this->write )( $thread_id, $order_id, null, self::DECLINED );
			}
			return null === $state || self::DECLINED === $state ? self::DECLINED : $this->plain( $state );
		}
		$now = ( $this->clock )();
		if ( null !== $state && str_starts_with( $state, self::WORKING . ':' ) && $now - (int) substr( $state, strlen( self::WORKING ) + 1 ) < self::LEASE ) {
			return self::WORKING;
		}
		// Un solo ganador por transición: quien pierde la carrera devuelve el estado que ganó, sin emitir otro desafío.
		if ( ! ( $this->write )( $thread_id, $order_id, $state, self::WORKING . ':' . $now ) ) {
			return $this->plain( ( $this->read )( $thread_id, $order_id ) );
		}
		$this->verify->request( $thread_id, $version );
		// Si esto no se alcanza, el estado `requesting` vence y la repetición reanuda sin duplicar al ganador.
		( $this->write )( $thread_id, $order_id, self::WORKING . ':' . $now, self::REQUESTED );
		return self::REQUESTED;
	}

	/**
	 * Cierra el vínculo con la cuenta autenticada. Solo existe si la clienta aceptó y se emitió el desafío.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $order_id Pedido.
	 * @param string $token Desafío del correo.
	 * @param int    $account_id Cuenta autenticada en el servidor.
	 * @param string $email Correo de esa cuenta.
	 * @return bool Verdadero si quedó vinculada (también si ya lo estaba).
	 */
	public function complete( string $thread_id, int $order_id, #[SensitiveParameter] string $token, int $account_id, #[SensitiveParameter] string $email ): bool {
		if ( $order_id < 1 || ! CommandInput::uuid( $thread_id ) ) {
			return false;
		}
		$state = ( $this->read )( $thread_id, $order_id );
		if ( self::LINKED === $state ) {
			return true;
		}
		if ( self::REQUESTED !== $state || ! $this->verify->confirm( $token, $account_id, $email, true ) ) {
			return false;
		}
		( $this->write )( $thread_id, $order_id, self::REQUESTED, self::LINKED );
		return true;
	}

	/**
	 * Campos que la tienda aún no tiene, solo con sesión verificada; nunca los valores.
	 *
	 * @param array<string,bool> $required Campo obligatorio de la tienda => ya presente.
	 * @param bool               $verified Identidad verificada del servidor.
	 * @return list<string> Nombres de campo pendientes. Vacío si no hay sesión verificada.
	 */
	public static function pending_fields( array $required, bool $verified ): array {
		if ( ! $verified ) {
			return array();
		}
		$out = array();
		foreach ( $required as $name => $present ) {
			if ( ! $present && 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', (string) $name ) ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * Detecta un texto de canal que pediría datos que solo se recogen en la tienda protegida.
	 *
	 * @param string $text Texto que se enviaría por un canal.
	 */
	public static function asks_sensitive( string $text ): bool {
		$plain = strtolower( strtr( $text, array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'ñ' => 'n', 'Ñ' => 'n' ) ) );
		return 1 === preg_match( '/(cedula|documento de identidad|pasaporte|contrasena|clave|password|cvv|cvc|numero de (la )?tarjeta|tarjeta de (credito|debito)|cuenta bancaria|pin\b)/', $plain );
	}

	/**
	 * Estado guardado sin marca de tiempo. `guest` si no hay nada.
	 *
	 * @param string|null $state Estado guardado.
	 */
	private function plain( ?string $state ): string {
		if ( null === $state ) {
			return self::GUEST;
		}
		return str_starts_with( $state, self::WORKING . ':' ) ? self::WORKING : $state;
	}
}
