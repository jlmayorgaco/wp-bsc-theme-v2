<?php
/**
 * Asistencia a una sesión de taller: entrada por QR y confirmación del personal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\WorkshopBookings;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Separa lo que cualquiera puede ver con el QR de lo que solo el personal puede registrar.
 *
 * - El QR (`issue`) es un código opaco: cifra pedido, taller y horario con una clave del servidor. No lleva nombre, correo,
 *   teléfono ni número de pedido legible. Se emite solo para una plaza `confirmed` y pagada del hilo dueño del pedido.
 * - Un escaneo público (`preview`) solo lee y solo dice el taller y el horario. Nunca escribe. Un código inválido, de una plaza
 *   cancelada o de un pedido sin pago devuelve lo mismo (`unavailable`): no hay pistas de por qué.
 * - La asistencia (`confirm`) la registra una persona autorizada del equipo del pedido, una sola vez por pedido, taller y
 *   horario. El pago no la infiere: ni emitir el código ni pagar ni sincronizar crean un registro. Pedir `confirmed` a Talleres
 *   es una condición, no una prueba de presencia.
 * - Confirmar la asistencia no confirma nada más: no toca el pedido ni marca la entrega de productos físicos. Si el pedido
 *   trae productos físicos, el resultado lo avisa (`physical`) para que el personal revise el retiro a mano.
 *
 * La autoridad de cupos sigue en `plugins/talleres`: esta clase solo lee (puerto `WorkshopBookings`). El registro de asistencia
 * llega como funciones atómicas porque `Application` no conoce la base:
 * `claim( pedido, taller, horario, persona, presentes, instante )` devuelve verdadero solo para la primera llamada y
 * `find( pedido, taller, horario )` devuelve el registro o nulo.
 */
final class CheckIn {
	/** Versión del formato del código. */
	private const VERSION = '1';

	/** Segundos antes del inicio desde los que el personal puede registrar. */
	public const EARLY = 4 * 3600;

	/** Segundos después del inicio hasta los que el personal puede registrar. */
	public const LATE = 12 * 3600;

	/** Forma del código antes de descifrarlo. */
	private const SHAPE = '/^[A-Za-z0-9_-]{60,240}$/D';

	/** Contenido del código ya descifrado. */
	private const PAYLOAD = '/^' . self::VERSION . '\|([1-9][0-9]{0,11})\|([1-9][0-9]{0,11})\|([A-Za-z0-9_.-]{1,36})$/D';

	/**
	 * Clave derivada del secreto para cifrar el código.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Recibe los puertos, la clave y las funciones del registro.
	 *
	 * @param WorkshopBookings $books Lectura del pedido y de sus plazas.
	 * @param Clock            $clock Reloj UTC.
	 * @param string           $secret Secreto del servidor, de al menos 16 caracteres.
	 * @param Closure          $enabled Devuelve false cuando el servicio está apagado.
	 * @param Closure          $may Indica si la persona puede registrar asistencia en ese equipo.
	 * @param Closure          $find Lee el registro de una plaza.
	 * @param Closure          $claim Reclama el registro de forma atómica.
	 * @phpstan-param Closure():bool $enabled
	 * @phpstan-param Closure(int,int):bool $may
	 * @phpstan-param Closure(int,int,string):(array{staff:int,present:int,at:int}|null) $find
	 * @phpstan-param Closure(int,int,string,int,int,int):bool $claim
	 * @throws InvalidArgumentException Si el secreto es corto.
	 * @throws RuntimeException Si falta sodium.
	 */
	public function __construct(
		private WorkshopBookings $books,
		private Clock $clock,
		#[SensitiveParameter] string $secret,
		private Closure $enabled,
		private Closure $may,
		private Closure $find,
		private Closure $claim
	) {
		if ( strlen( $secret ) < 16 ) {
			throw new InvalidArgumentException( 'invalid_secret' );
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			throw new RuntimeException( 'sodium_required' );
		}
		$this->key = hash_hmac( 'sha256', 'bsc-chat/tal04/ticket/v1', $secret, true );
	}

	/**
	 * Indica si esa persona puede registrar asistencia en ese equipo. Solo lee.
	 *
	 * @param int $staff Persona.
	 * @param int $team Equipo.
	 */
	public function can_confirm( int $staff, int $team ): bool {
		return ( $this->enabled )() && $staff > 0 && $team > 0 && true === ( $this->may )( $staff, $team );
	}

	/**
	 * Emite el código QR de una plaza confirmada de ese hilo. No escribe.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread_id Hilo dueño del pedido.
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @return string|null Código opaco, o nulo si la plaza no está confirmada y pagada o el hilo no es el dueño.
	 */
	public function issue( int $order_id, string $thread_id, int $workshop_id, string $slot_key ): ?string {
		if ( ! ( $this->enabled )() || $order_id < 1 || $workshop_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9_.-]{1,36}$/D', $slot_key ) ) {
			return null;
		}
		$order = $this->books->order( $order_id );
		if ( null === $order || '' === $thread_id || $order['thread_id'] !== $thread_id ) {
			return null;
		}
		$seat = $this->seat( $order, $workshop_id, $slot_key );
		if ( null === $seat['line'] || '' !== $seat['reason'] ) {
			return null;
		}
		$payload = self::VERSION . '|' . $order_id . '|' . $workshop_id . '|' . $slot_key;
		$nonce   = substr( hash_hmac( 'sha256', $payload, $this->key, true ), 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Codifica un código cifrado para la URL; no ofusca código.
		$encoded = base64_encode( $nonce . sodium_crypto_secretbox( $payload, $nonce, $this->key ) );
		return rtrim( strtr( $encoded, '+/', '-_' ), '=' );
	}

	/**
	 * Lo que ve quien escanea el QR. Solo lee: nunca registra asistencia.
	 *
	 * @param string $code Código del QR.
	 * @return array{status:string,title:string,label:string,start:int}
	 */
	public function preview( #[SensitiveParameter] string $code ): array {
		$none = array(
			'status' => 'unavailable',
			'title'  => '',
			'label'  => '',
			'start'  => 0,
		);
		if ( ! ( $this->enabled )() ) {
			return $none;
		}
		$ticket = $this->open( $code );
		$order  = null === $ticket ? null : $this->books->order( $ticket['order'] );
		if ( null === $ticket || null === $order ) {
			return $none;
		}
		$seat = $this->seat( $order, $ticket['workshop'], $ticket['slot'] );
		if ( null === $seat['line'] || '' !== $seat['reason'] ) {
			return $none;
		}
		return array(
			'status' => 'ok',
			'title'  => $seat['line']['title'],
			'label'  => $seat['line']['label'],
			'start'  => $seat['line']['start'],
		);
	}

	/**
	 * Registra la asistencia. Solo personal autorizado, una sola vez por plaza.
	 *
	 * @param string $code Código del QR.
	 * @param int    $staff Persona del personal que registra.
	 * @param int    $team Equipo con el que actúa.
	 * @param int    $present Cuántas personas llegaron; 0 significa todas las de la plaza.
	 * @return array{status:string,reason:string,title:string,label:string,seats:int,present:int,at:int,physical:int}
	 */
	public function confirm( #[SensitiveParameter] string $code, int $staff, int $team, int $present = 0 ): array {
		if ( ! ( $this->enabled )() ) {
			return $this->result( 'off', 'disabled' );
		}
		// El permiso se comprueba antes de leer nada: quien no es personal no aprende nada del código.
		if ( $staff < 1 || $team < 1 || true !== ( $this->may )( $staff, $team ) ) {
			return $this->result( 'denied', 'permission' );
		}
		$ticket = $this->open( $code );
		$order  = null === $ticket ? null : $this->books->order( $ticket['order'] );
		if ( null === $ticket || null === $order || $order['team_id'] !== $team ) {
			return $this->result( 'invalid', 'ticket' );
		}
		$seat = $this->seat( $order, $ticket['workshop'], $ticket['slot'] );
		$line = $seat['line'];
		if ( null === $line ) {
			return $this->result( 'invalid', 'ticket' );
		}
		$base = array(
			'title'    => $line['title'],
			'label'    => $line['label'],
			'seats'    => $line['seats'],
			'physical' => $order['physical'],
		);
		if ( '' !== $seat['reason'] ) {
			return $this->result( 'not_confirmed', $seat['reason'], $base );
		}
		$now = $this->clock->now()->getTimestamp();
		if ( $line['start'] > 0 && $now < $line['start'] - self::EARLY ) {
			return $this->result( 'outside_window', 'too_early', $base );
		}
		if ( $line['start'] > 0 && $now > $line['start'] + self::LATE ) {
			return $this->result( 'outside_window', 'too_late', $base );
		}
		if ( $present < 0 || $present > $line['seats'] ) {
			return $this->result( 'invalid', 'present', $base );
		}
		$present = 0 === $present ? $line['seats'] : $present;
		try {
			$known = ( $this->find )( $ticket['order'], $ticket['workshop'], $ticket['slot'] );
			if ( null === $known && true === ( $this->claim )( $ticket['order'], $ticket['workshop'], $ticket['slot'], $staff, $present, $now ) ) {
				return $this->result(
					'recorded',
					'recorded',
					$base + array(
						'present' => $present,
						'at'      => $now,
					)
				);
			}
			// Otro intento llegó primero (o ya estaba): se informa el registro que quedó, sin escribir otro.
			$known = $known ?? ( $this->find )( $ticket['order'], $ticket['workshop'], $ticket['slot'] );
		} catch ( Throwable $error ) {
			return $this->result( 'failed', 'store', $base );
		}
		if ( null === $known ) {
			return $this->result( 'failed', 'store', $base );
		}
		return $this->result(
			'duplicate',
			'already_recorded',
			$base + array(
				'present' => $known['present'],
				'at'      => $known['at'],
			)
		);
	}

	/**
	 * Identifica la plaza de un código para el personal autorizado (TAL05). Solo lee: no registra nada.
	 *
	 * Mismo orden de comprobaciones que `confirm`: permiso antes de leer el código, equipo del pedido, plaza confirmada y pagada.
	 * Con `present` en cero la asistencia aún no se registró.
	 *
	 * @param string $code Código del QR.
	 * @param int    $staff Persona del personal.
	 * @param int    $team Equipo con el que actúa.
	 * @return array{status:string,reason:string,order:int,workshop:int,slot:string,title:string,label:string,seats:int,present:int,at:int}
	 */
	public function resolve( #[SensitiveParameter] string $code, int $staff, int $team ): array {
		$none = array(
			'status'   => 'invalid',
			'reason'   => 'ticket',
			'order'    => 0,
			'workshop' => 0,
			'slot'     => '',
			'title'    => '',
			'label'    => '',
			'seats'    => 0,
			'present'  => 0,
			'at'       => 0,
		);
		if ( ! ( $this->enabled )() ) {
			return array(
				'status' => 'off',
				'reason' => 'disabled',
			) + $none;
		}
		if ( $staff < 1 || $team < 1 || true !== ( $this->may )( $staff, $team ) ) {
			return array(
				'status' => 'denied',
				'reason' => 'permission',
			) + $none;
		}
		$ticket = $this->open( $code );
		$order  = null === $ticket ? null : $this->books->order( $ticket['order'] );
		if ( null === $ticket || null === $order || $order['team_id'] !== $team ) {
			return $none;
		}
		$seat = $this->seat( $order, $ticket['workshop'], $ticket['slot'] );
		if ( null === $seat['line'] ) {
			return $none;
		}
		$found = array(
			'order'    => $ticket['order'],
			'workshop' => $ticket['workshop'],
			'slot'     => $ticket['slot'],
			'title'    => $seat['line']['title'],
			'label'    => $seat['line']['label'],
			'seats'    => $seat['line']['seats'],
		);
		if ( '' !== $seat['reason'] ) {
			return array(
				'status' => 'not_confirmed',
				'reason' => $seat['reason'],
			) + $found + $none;
		}
		try {
			$known = ( $this->find )( $ticket['order'], $ticket['workshop'], $ticket['slot'] );
		} catch ( Throwable $error ) {
			return array(
				'status' => 'failed',
				'reason' => 'store',
			) + $found + $none;
		}
		return array(
			'status'  => 'ok',
			'reason'  => '',
			'present' => null === $known ? 0 : $known['present'],
			'at'      => null === $known ? 0 : $known['at'],
		) + $found + $none;
	}

	/**
	 * Descifra un código y valida su forma.
	 *
	 * @param string $code Código recibido.
	 * @return array{order:int,workshop:int,slot:string}|null
	 */
	private function open( #[SensitiveParameter] string $code ): ?array {
		if ( 1 !== preg_match( self::SHAPE, $code ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $code, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodifica un código cifrado de la URL; no ejecuta nada.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );
		if ( false === $plain || 1 !== preg_match( self::PAYLOAD, $plain, $found ) ) {
			return null;
		}
		return array(
			'order'    => (int) $found[1],
			'workshop' => (int) $found[2],
			'slot'     => $found[3],
		);
	}

	/**
	 * Busca la línea del pedido y dice por qué no vale, si no vale. Solo plazas de taller confirmadas y con pago acreditado.
	 *
	 * @param array<string,mixed> $order Pedido leído de Talleres.
	 * @param int                 $workshop_id Taller.
	 * @param string              $slot_key Horario.
	 * @return array{line:array{workshop_id:int,slot_key:string,seats:int,title:string,label:string,start:int,state:string,hold_until:int}|null,reason:string}
	 */
	private function seat( array $order, int $workshop_id, string $slot_key ): array {
		foreach ( $order['lines'] as $line ) {
			if ( $line['workshop_id'] !== $workshop_id || $line['slot_key'] !== $slot_key ) {
				continue;
			}
			if ( true !== $order['paid'] ) {
				return array(
					'line'   => $line,
					'reason' => 'unpaid',
				);
			}
			return array(
				'line'   => $line,
				'reason' => WorkshopBookings::CONFIRMED === $line['state'] ? '' : $line['state'],
			);
		}
		return array(
			'line'   => null,
			'reason' => 'missing',
		);
	}

	/**
	 * Arma el resultado con la forma fija.
	 *
	 * @param string              $status Estado.
	 * @param string              $reason Motivo.
	 * @param array<string,mixed> $extra Datos de la plaza.
	 * @return array{status:string,reason:string,title:string,label:string,seats:int,present:int,at:int,physical:int}
	 */
	private function result( string $status, string $reason, array $extra = array() ): array {
		return array(
			'status'   => $status,
			'reason'   => $reason,
			'title'    => (string) ( $extra['title'] ?? '' ),
			'label'    => (string) ( $extra['label'] ?? '' ),
			'seats'    => (int) ( $extra['seats'] ?? 0 ),
			'present'  => (int) ( $extra['present'] ?? 0 ),
			'at'       => (int) ( $extra['at'] ?? 0 ),
			'physical' => (int) ( $extra['physical'] ?? 0 ),
		);
	}
}
