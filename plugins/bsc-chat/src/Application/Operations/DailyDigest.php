<?php
/**
 * Resumen diario de la operación para la dueña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use Closure;
use DateInterval;
use DateTimeZone;
use Throwable;

/**
 * Envía por correo las cifras del día anterior: chats, esperas, ventas originadas
 * en chat y preguntas sin respuesta. Solo viajan números; ningún nombre, teléfono
 * ni texto de clientas. Sale una sola vez por persona y día.
 */
final readonly class DailyDigest {
	private const KEYS = array( 'chats', 'waiting_episodes', 'orders', 'sales_minor', 'currency', 'unanswered' );

	/**
	 * Recibe el reloj y las fuentes; Module las conecta.
	 *
	 * @param Clock   $clock Reloj UTC.
	 * @param Closure $owners Destinatarias: (cuenta, equipo) => list<int>.
	 * @param Closure $preferences Preferencias: (usuario) => array{enabled:bool,push:bool,mail:bool}.
	 * @param Closure $stats Cifras del rango [desde, hasta) en UTC: (cuenta, equipo, desde, hasta) con fechas Y-m-d H:i:s => array{chats:int,waiting_episodes:int,orders:int,sales_minor:int,currency:string,unanswered:int}.
	 * @param Closure $claim Reclamo atómico: (clave) => bool; falso si ya existía.
	 * @param Closure $release Libera el reclamo si no salió el correo: (clave) => void.
	 * @param Closure $mail Envío de correo: (usuario, asunto, cuerpo) => bool.
	 * @param string  $timezone Zona donde opera la tienda; define qué es «ayer».
	 */
	public function __construct(
		private Clock $clock,
		private Closure $owners,
		private Closure $preferences,
		private Closure $stats,
		private Closure $claim,
		private Closure $release,
		private Closure $mail,
		private string $timezone = 'America/Bogota'
	) {}

	/**
	 * Envía el resumen del día anterior en la zona de la tienda a quien lo tiene activo.
	 *
	 * @param int $account Cuenta autorizada.
	 * @param int $team Equipo autorizado.
	 * @return array{sent:int,muted:int,duplicate:int,failed:int}
	 * @throws OperationRejected Si el ámbito o las cifras no son válidos.
	 */
	public function send( int $account, int $team ): array {
		if ( $account < 1 || $team < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$result = array(
			'sent'      => 0,
			'muted'     => 0,
			'duplicate' => 0,
			'failed'    => 0,
		);
		try {
			$zone  = new DateTimeZone( $this->timezone );
			$start = $this->clock->now()->setTimezone( $zone )->setTime( 0, 0 )->sub( new DateInterval( 'P1D' ) );
			$end   = $start->add( new DateInterval( 'P1D' ) )->setTime( 0, 0 );
			$day   = $start->format( 'Y-m-d' );
			$utc   = new DateTimeZone( 'UTC' );
			$from  = $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$to    = $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$figures = ( $this->stats )( $account, $team, $from, $to );
			$users   = ( $this->owners )( $account, $team );
		} catch ( Throwable ) {
			$result['failed'] = 1;
			return $result;
		}
		$figures = self::validate( $figures );
		$subject = 'Resumen de chats · ' . $day;
		$body    = self::body( $day, $figures );
		list( $ids, $invalid ) = self::ids( is_array( $users ) ? $users : array() );
		$result['failed']     += $invalid;
		foreach ( $ids as $user ) {
			$this->to_user( $user, hash( 'sha256', implode( '|', array( $account, $team, $day ) ) ), $subject, $body, $result );
		}
		return $result;
	}

	/**
	 * Entrega a una persona sin propagar fallos.
	 *
	 * @param int               $user Destinataria.
	 * @param string            $scope Huella de cuenta, equipo y día.
	 * @param string            $subject Asunto.
	 * @param string            $body Cuerpo.
	 * @param array<string,int> $result Contadores acumulados.
	 */
	private function to_user( int $user, string $scope, string $subject, string $body, array &$result ): void {
		try {
			$prefs = ( $this->preferences )( $user );
			if ( ! is_array( $prefs ) || true !== ( $prefs['enabled'] ?? false ) || true !== ( $prefs['mail'] ?? false ) ) {
				++$result['muted'];
				return;
			}
			$key = 'adm12d:' . substr( hash( 'sha256', $scope . '|' . $user ), 0, 40 );
			if ( true !== ( $this->claim )( $key ) ) {
				++$result['duplicate'];
				return;
			}
		} catch ( Throwable ) {
			++$result['failed'];
			return;
		}
		try {
			$delivered = true === ( $this->mail )( $user, $subject, $body );
		} catch ( Throwable ) {
			$delivered = false;
		}
		if ( $delivered ) {
			++$result['sent'];
			return;
		}
		++$result['failed'];
		try {
			( $this->release )( $key );
		} catch ( Throwable ) {
			// El reclamo caduca por sí solo; el siguiente ciclo lo reintenta.
			return;
		}
	}

	/**
	 * Normaliza ids a enteros positivos sin repetir; lo demás se cuenta aparte.
	 *
	 * @param array<mixed> $values Ids tal como los entrega la fuente.
	 * @return array{list<int>,int} Ids válidos y cantidad de inválidos.
	 */
	private static function ids( array $values ): array {
		$ids = array();
		$bad = 0;
		foreach ( $values as $value ) {
			if ( is_int( $value ) && $value > 0 ) {
				$ids[ $value ] = $value;
			} elseif ( is_string( $value ) && strlen( $value ) <= 18 && ctype_digit( $value ) && (int) $value > 0 ) {
				$ids[ (int) $value ] = (int) $value;
			} else {
				++$bad;
			}
		}
		return array( array_values( $ids ), $bad );
	}

	/**
	 * Comprueba que las cifras sean exactamente las previstas.
	 *
	 * @param mixed $data Respuesta de la fuente.
	 * @return array{chats:int,waiting_episodes:int,orders:int,sales_minor:int,currency:string,unanswered:int}
	 * @throws OperationRejected Si falta una cifra, sobra un campo o un valor es inválido.
	 */
	private static function validate( mixed $data ): array {
		if ( ! is_array( $data ) || count( $data ) !== count( self::KEYS ) || array_diff( self::KEYS, array_keys( $data ) ) ) {
			throw new OperationRejected( 'invalid_digest' );
		}
		foreach ( array( 'chats', 'waiting_episodes', 'orders', 'sales_minor', 'unanswered' ) as $key ) {
			if ( ! is_int( $data[ $key ] ) || $data[ $key ] < 0 ) {
				throw new OperationRejected( 'invalid_digest' );
			}
		}
		if ( ! is_string( $data['currency'] ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $data['currency'] ) ) {
			throw new OperationRejected( 'invalid_digest' );
		}
		return array(
			'chats'            => $data['chats'],
			'waiting_episodes' => $data['waiting_episodes'],
			'orders'           => $data['orders'],
			'sales_minor'      => $data['sales_minor'],
			'currency'         => $data['currency'],
			'unanswered'       => $data['unanswered'],
		);
	}

	/**
	 * Redacta el cuerpo con las cifras.
	 *
	 * @param string                                                                                                                  $day Día resumido.
	 * @param array{chats:int,waiting_episodes:int,orders:int,sales_minor:int,currency:string,unanswered:int} $figures Cifras validadas.
	 */
	private static function body( string $day, array $figures ): string {
		$sales = sprintf( '%s %d.%02d', $figures['currency'], intdiv( $figures['sales_minor'], 100 ), $figures['sales_minor'] % 100 );
		return implode(
			"\n",
			array(
				'Resumen del ' . $day,
				'Chats atendidos: ' . $figures['chats'],
				'Esperas: ' . $figures['waiting_episodes'],
				'Pedidos originados en chat: ' . $figures['orders'],
				'Ventas originadas en chat: ' . $sales,
				'Preguntas sin respuesta: ' . $figures['unanswered'],
			)
		);
	}
}
