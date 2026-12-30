<?php
/**
 * Petición «avísame si se libera un cupo» de una clienta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Application\Outreach\PlanReorder;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use Throwable;

/**
 * Entrada de la lista de espera desde el chat. Una regla local y determinista reconoce la petición; el servidor decide y redacta la
 * respuesta con textos aprobados (`messages/es_CO/workshop.md`). La IA no interviene: no anota, no promete, no reserva.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no reconoce nada y el turno sigue su camino.
 * - Solo se anota con la petición explícita de la clienta en este hilo (queda guardada como evidencia de permiso). Con una baja
 *   vigente no se anota ni se vuelve a pedir permiso: la baja se respeta (BAJA01).
 * - Web no tiene agenda de seguimientos ni permiso por identidad: se explica y no se anota.
 * - Un taller con cupo para el grupo no abre espera: se dice que hay lugar, sin reservar.
 * - Un taller que el texto no identifica con certeza se pregunta; nunca se adivina.
 */
final class RequestSeatWait {
	public const IGNORED     = 'ignored';
	public const JOINED      = 'joined';
	public const EXISTS      = 'exists';
	public const NOTIFIED    = 'notified';
	public const AVAILABLE   = 'available';
	public const WHICH       = 'which';
	public const WITHDRAWN   = 'withdrawn';
	public const BLOCKED     = 'blocked';

	/** Personas máximas de un grupo (las mismas que acepta la lista de espera). */
	private const MAX = NotifySeats::MAX_SEATS;

	/**
	 * Reúne la lista de espera y lo que el módulo conecta.
	 *
	 * @param NotifySeats   $seats Lista de espera.
	 * @param ReplyComposer $copy Textos aprobados (`workshop.md`).
	 * @param Closure       $workshops Talleres publicados que nombra el texto: `fn(string): list<array{id:int,title:string}>`.
	 * @param Closure       $who Identidad del hilo, leída del servidor: `fn(string $thread): ?array{channel:string,user:int,withdrawn:bool}`.
	 * @param Closure       $record Guarda la petición explícita: `fn(string $thread, int $workshop, int $seats): bool`.
	 * @param Closure       $enabled Interruptor del módulo, apagado por defecto.
	 */
	public function __construct(
		private readonly NotifySeats $seats,
		private readonly ReplyComposer $copy,
		private readonly Closure $workshops,
		private readonly Closure $who,
		private readonly Closure $record,
		private readonly Closure $enabled
	) {}

	/**
	 * Si el texto pide que la avisen cuando se libere un cupo. Regla local, sin modelo.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function asks( string $text ): bool {
		$plain = self::fold( $text );
		$verb  = 1 === preg_match( '/\b(avisa\w*|avisen\w*|avisar\w*|notific\w+|escribe\w*|escriba\w*|me\s+dices|me\s+dicen|me\s+cuentan|me\s+llaman)\b/', $plain );
		$seat  = 1 === preg_match( '/\b(cupo|cupos|plaza|plazas|lugar|lugares|espacio|espacios|silla|sillas|disponib\w+)\b/', $plain );
		$when  = 1 === preg_match( '/\b(liber\w+|se\s+desocup\w*|se\s+abra\w*|se\s+abre\w*|abran\w*|haya\w*|hubiera|queda\w*|cancel\w+|salga\w*|aparezca\w*)\b/', $plain );
		return $verb && $seat && $when;
	}

	/**
	 * Personas del grupo que nombra el texto; una si no dice.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function seats_in( string $text ): int {
		$plain = self::fold( $text );
		$words = array(
			'una'    => 1,
			'un'     => 1,
			'dos'    => 2,
			'tres'   => 3,
			'cuatro' => 4,
			'cinco'  => 5,
			'seis'   => 6,
			'siete'  => 7,
			'ocho'   => 8,
			'nueve'  => 9,
			'diez'   => 10,
		);
		if ( 1 === preg_match( '/\b(\d{1,2})\s+(personas?|cupos?|plazas?|lugares?|amig\w+)\b/', $plain, $found ) || 1 === preg_match( '/\b(?:para|somos|seremos|por)\s+(\d{1,2})\b/', $plain, $found ) ) {
			return max( 1, (int) $found[1] );
		}
		if ( 1 === preg_match( '/\b(una|un|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)\s+(personas?|cupos?|plazas?|lugares?|amig\w+)\b/', $plain, $found )
			|| 1 === preg_match( '/\b(?:para|somos|seremos)\s+(dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)\b/', $plain, $found ) ) {
			return $words[ $found[1] ] ?? 1;
		}
		return 1;
	}

	/**
	 * Atiende el turno si es una petición de espera. Nunca lanza: ante cualquier fallo devuelve `ignored` y el turno sigue.
	 *
	 * @param array{account:int,team:int} $scope Cuenta y equipo del hilo.
	 * @param string                      $thread Hilo.
	 * @param string                      $text Mensaje de la clienta.
	 * @return array{status:string,text:?string}
	 */
	public function handle( array $scope, string $thread, string $text ): array {
		$none = array(
			'status' => self::IGNORED,
			'text'   => null,
		);
		try {
			if ( true !== ( $this->enabled )() || ! self::asks( $text ) ) {
				return $none;
			}
			$who = ( $this->who )( $thread );
			if ( ! is_array( $who ) ) {
				return $none;
			}
			$found = ( $this->workshops )( $text );
			if ( 1 !== count( $found ) ) {
				return $this->say( self::WHICH, 'wait_which', 'el taller', 1 );
			}
			$title = $found[0]['title'];
			$seats = min( self::MAX, self::seats_in( $text ) );
			if ( true === $who['withdrawn'] ) {
				return $this->say( self::WITHDRAWN, 'wait_withdrawn', $title, $seats );
			}
			if ( true !== ( $this->record )( $thread, $found[0]['id'], $seats ) ) {
				return $this->say( self::BLOCKED, 'wait_blocked', $title, $seats );
			}
			$result = $this->seats->join(
				array(
					'account' => $scope['account'],
					'team'    => $scope['team'],
					'channel' => $who['channel'],
				),
				$who['user'],
				$thread,
				$found[0]['id'],
				$seats
			);
			return match ( $result['status'] ) {
				'waiting'   => $this->say( self::JOINED, 'web' === $who['channel'] ? 'wait_joined_web' : 'wait_joined', $title, $seats ),
				'available' => $this->say( self::AVAILABLE, 'wait_available', $title, $seats ),
				'exists'    => 'already_notified' === $result['reason'] ? $this->say( self::NOTIFIED, 'wait_notified', $title, $seats ) : $this->say( self::EXISTS, 'wait_exists', $title, $seats ),
				default     => $this->say( self::BLOCKED, 'wait_blocked', $title, $seats ),
			};
		} catch ( Throwable ) {
			return $none;
		}
	}

	/**
	 * Redacta la respuesta aprobada.
	 *
	 * @param string $status Resultado.
	 * @param string $section Sección de la plantilla.
	 * @param string $title Nombre del taller.
	 * @param int    $seats Personas.
	 * @return array{status:string,text:?string}
	 */
	private function say( string $status, string $section, string $title, int $seats ): array {
		$text = PlanReorder::sections(
			$this->copy->render(
				'workshop',
				array(
					'workshop' => NotifySeats::plain( $title ),
					'slot'     => 'cualquier horario',
					'seats'    => 1 === $seats ? '1 persona' : $seats . ' personas',
					'venue'    => '',
					'url'      => '',
				)
			),
			array( $section )
		)[ $section ];
		return array(
			'status' => $status,
			'text'   => $text,
		);
	}

	/**
	 * Minúsculas sin tildes, para reconocer la frase.
	 *
	 * @param string $value Texto.
	 */
	private static function fold( string $value ): string {
		$value = strtr( mb_strtolower( $value ), array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n' ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $value ) );
	}
}
