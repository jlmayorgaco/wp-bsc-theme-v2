<?php
/**
 * Elección del canal de una campaña: WhatsApp y, si no se puede, correo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use InvalidArgumentException;
use Throwable;

/**
 * Un solo canal por persona y campaña. WhatsApp va primero; el correo es el respaldo cuando la persona no tiene autorización
 * de WhatsApp o cuando ese canal no admite el envío (ventana, plantilla o número no utilizables), y solo con autorización de
 * correo. Sin ninguna autorización no se envía nada y queda el motivo.
 *
 * Esto no sustituye al árbitro ({@see ArbitrateSend}: topes, prioridad, grupo de control y horario) ni a la política de
 * contacto: se consulta después de ellos, justo antes de enviar. Aquí solo se decide el canal y se impide el segundo.
 *
 * Orden: evidencia → canal candidato → reserva atómica (`claim`) → evidencia otra vez con la reserva en la mano. Una baja o
 * una incidencia que llegó en medio libera la reserva y gana. Ante cualquier lectura fallida o no booleana: `error`, nada sale.
 *
 * El resultado del envío cierra la reserva con {@see self::finish()}: `sent` la consume (nadie más escribe a esa persona en esa
 * campaña, por ningún canal); `failed` la libera y, si el canal fue WhatsApp, lo descarta para esa persona y campaña, de modo
 * que el reintento sale por correo; `ambiguous` la deja en conciliación (pudo haber salido, no se repite por otro canal);
 * `aborted` la libera sin descartar el canal.
 *
 * Evidencia (`$facts( $campaign, $person )`, todas booleanas estrictas): `withdrawn`, `issue_open`, `whatsapp_authorized`,
 * `whatsapp_sendable` (el canal admite este envío ahora), `email_authorized` y `email_present` (hay una dirección válida).
 *
 * Libro (`$ledger`, lo trae el almacén): `claim( key, channel, token )` devuelve `won`, `held`, `sent` o `reconcile` y solo
 * cambia de titular una fila libre; `current( key )` devuelve `array{channel,state}` o nulo; `settle( key, token, state )`;
 * `rejected( key )` devuelve los canales descartados y `reject( key, channel )` añade uno.
 */
final class ChooseChannel {
	public const CHOSEN    = 'chosen';
	public const DONE      = 'done';
	public const BUSY      = 'busy';
	public const RECONCILE = 'reconcile';
	public const NONE      = 'none';
	public const ERROR     = 'error';

	public const WHATSAPP = 'whatsapp';
	public const EMAIL    = 'email';

	/** Funciones obligatorias del libro. */
	private const REQUIRED = array( 'claim', 'current', 'settle', 'rejected', 'reject' );

	/** Claves booleanas obligatorias de la evidencia. */
	private const FACTS = array( 'withdrawn', 'issue_open', 'whatsapp_authorized', 'whatsapp_sendable', 'email_authorized', 'email_present' );

	/**
	 * Reservas ganadas por este proceso: clave → ficha.
	 *
	 * @var array<string,array{token:string,channel:string}>
	 */
	private array $held = array();

	/**
	 * Libro validado.
	 *
	 * @var array<string,\Closure>
	 */
	private array $ledger;

	/**
	 * Inyecta el libro, la evidencia y la bitácora.
	 *
	 * @param array<string,\Closure> $ledger Libro de reservas por campaña y persona.
	 * @param \Closure               $facts `fn( string $campaign, string $person ): array` con la evidencia vigente.
	 * @param \Closure|null          $audit `fn( string $campaign, string $person, string $channel, string $reason ): void`. Deja el motivo
	 *                               de cada decisión; un fallo suyo nunca cambia la decisión.
	 * @param \Closure|null          $gate `fn( string $campaign, string $person ): string` motivo que impide CUALQUIER canal (grupo de
	 *                               control, tope compartido) o ''. Se consulta en cada elección, también en el respaldo por correo.
	 * @throws InvalidArgumentException Si falta una función del libro.
	 */
	public function __construct( array $ledger, private readonly \Closure $facts, private readonly ?\Closure $audit = null, private readonly ?\Closure $gate = null ) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $ledger[ $name ] ?? null ) instanceof \Closure ) {
				throw new InvalidArgumentException( 'ledger_incomplete' );
			}
		}
		$this->ledger = $ledger;
	}

	/**
	 * Clave de la reserva: depende de la campaña y la persona, nunca del canal.
	 *
	 * @param string $campaign Campaña (8 a 64 letras, números y guiones).
	 * @param string $person Clave seudónima de la persona (64 hexadecimales).
	 * @return string 64 hexadecimales.
	 * @throws InvalidArgumentException Si algún dato está mal formado.
	 */
	public static function key( string $campaign, string $person ): string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $campaign ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $person ) ) {
			throw new InvalidArgumentException( 'invalid_choice_ref' );
		}
		return hash( 'sha256', 'channel|' . $campaign . '|' . $person );
	}

	/**
	 * Elige el canal y lo reserva.
	 *
	 * @param string $campaign Campaña.
	 * @param string $person Clave seudónima de la persona.
	 * @return array{status:string,channel:string,reason:string} `status` `chosen` (solo este autoriza a enviar), `done`, `busy`,
	 *         `reconcile`, `none` o `error`. `channel` va vacío si no hay canal.
	 */
	public function choose( string $campaign, string $person ): array {
		try {
			$key = self::key( $campaign, $person );
		} catch ( InvalidArgumentException ) {
			return $this->answer( self::ERROR, '', 'invalid' );
		}
		try {
			$current = ( $this->ledger['current'] )( $key );
			if ( is_array( $current ) ) {
				$taken = $this->taken( $current );
				if ( null !== $taken ) {
					return $this->recorded( $campaign, $person, $taken );
				}
			}
			$rejected = ( $this->ledger['rejected'] )( $key );
			$pick     = $this->gated( $campaign, $person, $this->pick( $this->read( $campaign, $person ), is_array( $rejected ) ? $rejected : array() ) );
			if ( '' === $pick['channel'] ) {
				return $this->recorded( $campaign, $person, $this->refusal( $pick['reason'] ) );
			}
			$token = self::token();
			$claim = ( $this->ledger['claim'] )( $key, $pick['channel'], $token );
			if ( 'won' !== $claim ) {
				$row          = ( $this->ledger['current'] )( $key );
				$row          = is_array( $row ) ? $row : array();
				$row['state'] = is_string( $claim ) ? $claim : '';
				$ch           = is_string( $row['channel'] ?? null ) ? $row['channel'] : '';
				return $this->recorded( $campaign, $person, $this->taken( $row ) ?? $this->answer( self::BUSY, $ch, 'held' ) );
			}
			$this->held[ $key ] = array(
				'token'   => $token,
				'channel' => $pick['channel'],
			);
			// Segunda revisión con la reserva en la mano: una baja o una incidencia que llegó en medio gana la carrera.
			$again = $this->gated( $campaign, $person, $this->pick( $this->read( $campaign, $person ), is_array( $rejected ) ? $rejected : array() ) );
			if ( $again['channel'] !== $pick['channel'] ) {
				$this->drop( $key, 'released' );
				return $this->recorded( $campaign, $person, $this->refusal( '' === $again['channel'] ? $again['reason'] : 'changed' ) );
			}
			return $this->recorded( $campaign, $person, $this->answer( self::CHOSEN, $pick['channel'], $pick['reason'] ) );
		} catch ( Throwable ) {
			$this->drop( $key, 'released' );
			return $this->answer( self::ERROR, '', 'unavailable' );
		}
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * @param string $campaign Campaña.
	 * @param string $person Persona.
	 * @param string $outcome `sent`, `failed` (no salió), `aborted` (se abandonó antes de enviar) o `ambiguous` (pudo haber salido).
	 * @return string `sent`, `released`, `reconcile` o `not_held` si este proceso no tiene la reserva.
	 */
	public function finish( string $campaign, string $person, string $outcome ): string {
		try {
			$key = self::key( $campaign, $person );
		} catch ( InvalidArgumentException ) {
			return 'not_held';
		}
		if ( ! isset( $this->held[ $key ] ) ) {
			return 'not_held';
		}
		$held  = $this->held[ $key ];
		$state = match ( $outcome ) {
			'sent'             => 'sent',
			'failed', 'aborted' => 'released',
			default            => 'reconcile', // Todo lo que no sea un éxito o un fallo claro se concilia.
		};
		try {
			if ( 'failed' === $outcome && self::WHATSAPP === $held['channel'] ) {
				( $this->ledger['reject'] )( $key, self::WHATSAPP );
			}
			$ok = ( $this->ledger['settle'] )( $key, $held['token'], $state );
		} catch ( Throwable ) {
			return 'reconcile'; // La base falló al cerrar: queda abierta y el barrido la concilia.
		}
		unset( $this->held[ $key ] );
		return true === $ok ? $state : 'not_held';
	}

	/**
	 * Aplica la compuerta común a todos los canales. Una compuerta que falla no deja pasar nada.
	 *
	 * @param string                               $campaign Campaña.
	 * @param string                               $person Persona.
	 * @param array{channel:string,reason:string} $pick Canal candidato.
	 * @return array{channel:string,reason:string}
	 */
	private function gated( string $campaign, string $person, array $pick ): array {
		if ( '' === $pick['channel'] || null === $this->gate ) {
			return $pick;
		}
		try {
			$why = ( $this->gate )( $campaign, $person );
		} catch ( Throwable ) {
			$why = 'error';
		}
		if ( '' === $why ) {
			return $pick;
		}
		return array(
			'channel' => '',
			'reason'  => is_string( $why ) ? $why : 'error',
		);
	}

	/**
	 * Lee y valida la evidencia.
	 *
	 * @param string $campaign Campaña.
	 * @param string $person Persona.
	 * @return array<string,bool>|null Nulo si falta o no es booleana alguna clave.
	 */
	private function read( string $campaign, string $person ): ?array {
		try {
			$facts = ( $this->facts )( $campaign, $person );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_array( $facts ) ) {
			return null;
		}
		$out = array();
		foreach ( self::FACTS as $name ) {
			if ( ! isset( $facts[ $name ] ) || ! is_bool( $facts[ $name ] ) ) {
				return null;
			}
			$out[ $name ] = $facts[ $name ];
		}
		return $out;
	}

	/**
	 * Canal candidato y motivo.
	 *
	 * @param array<string,bool>|null $facts Evidencia validada.
	 * @param array<int,mixed>        $rejected Canales ya descartados.
	 * @return array{channel:string,reason:string}
	 */
	private function pick( ?array $facts, array $rejected ): array {
		if ( null === $facts ) {
			return array(
				'channel' => '',
				'reason'  => 'error',
			);
		}
		if ( $facts['withdrawn'] ) {
			return array(
				'channel' => '',
				'reason'  => 'withdrawn',
			);
		}
		if ( $facts['issue_open'] ) {
			return array(
				'channel' => '',
				'reason'  => 'issue_open',
			);
		}
		$wa_ok = $facts['whatsapp_authorized'] && $facts['whatsapp_sendable'] && ! in_array( self::WHATSAPP, $rejected, true );
		if ( $wa_ok ) {
			return array(
				'channel' => self::WHATSAPP,
				'reason'  => 'whatsapp',
			);
		}
		$mail_ok = $facts['email_authorized'] && $facts['email_present'] && ! in_array( self::EMAIL, $rejected, true );
		if ( $mail_ok ) {
			return array(
				'channel' => self::EMAIL,
				'reason'  => $facts['whatsapp_authorized'] ? 'whatsapp_unavailable' : 'whatsapp_not_authorized',
			);
		}
		if ( ! $facts['whatsapp_authorized'] && ! $facts['email_authorized'] ) {
			return array(
				'channel' => '',
				'reason'  => 'no_authorization',
			);
		}
		return array(
			'channel' => '',
			'reason'  => 'channel_blocked',
		);
	}

	/**
	 * Respuesta cuando la reserva ya existe.
	 *
	 * @param array{channel?:mixed,state?:mixed} $row Fila del libro.
	 * @return array{status:string,channel:string,reason:string}|null Nulo si la fila está libre.
	 */
	private function taken( array $row ): ?array {
		$channel = is_string( $row['channel'] ?? null ) ? $row['channel'] : '';
		return match ( $row['state'] ?? null ) {
			'sent'      => $this->answer( self::DONE, $channel, 'already_sent' ),
			'reconcile' => $this->answer( self::RECONCILE, $channel, 'reconcile' ),
			'held'      => $this->answer( self::BUSY, $channel, 'held' ),
			default     => null,
		};
	}

	/**
	 * Deja el motivo y devuelve la respuesta.
	 *
	 * @param string                                                 $campaign Campaña.
	 * @param string                                                 $person Persona.
	 * @param array{status:string,channel:string,reason:string}|null $answer Respuesta.
	 * @return array{status:string,channel:string,reason:string}
	 */
	private function recorded( string $campaign, string $person, ?array $answer ): array {
		$answer ??= $this->answer( self::ERROR, '', 'unavailable' );
		if ( null !== $this->audit ) {
			try {
				( $this->audit )( $campaign, $person, $answer['channel'], $answer['status'] . ':' . $answer['reason'] );
			} catch ( Throwable ) {
				return $answer; // Una bitácora caída no cambia la decisión.
			}
		}
		return $answer;
	}

	/**
	 * Respuesta cuando no hay canal: `error` si la evidencia no se pudo leer, `none` en cualquier otro caso.
	 *
	 * @param string $reason Motivo.
	 * @return array{status:string,channel:string,reason:string}
	 */
	private function refusal( string $reason ): array {
		return $this->answer( 'error' === $reason ? self::ERROR : self::NONE, '', $reason );
	}

	/**
	 * Devuelve la reserva propia si la tenía este proceso.
	 *
	 * @param string $key Clave.
	 * @param string $state Estado de cierre.
	 */
	private function drop( string $key, string $state ): void {
		if ( ! isset( $this->held[ $key ] ) ) {
			return;
		}
		try {
			( $this->ledger['settle'] )( $key, $this->held[ $key ]['token'], $state );
		} catch ( Throwable ) {
			unset( $state ); // Queda abierta: el barrido la concilia en lugar de liberarla a ciegas.
		}
		unset( $this->held[ $key ] );
	}

	/**
	 * Respuesta con la forma fija.
	 *
	 * @param string $status Estado.
	 * @param string $channel Canal.
	 * @param string $reason Motivo.
	 * @return array{status:string,channel:string,reason:string}
	 */
	private function answer( string $status, string $channel, string $reason ): array {
		return array(
			'status'  => $status,
			'channel' => $channel,
			'reason'  => $reason,
		);
	}

	/** Identificador de 36 caracteres para el titular. */
	private static function token(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
