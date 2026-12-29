<?php
/**
 * Admisión de un turno antes de gastar en el modelo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Decide si un turno puede llamar al modelo, solo responder con reglas locales, pasar a una asesora o ignorarse.
 *
 * Los límites se aplican por visitante web (o contacto de WhatsApp e Instagram), por cuenta identificada, por bolsa
 * (Web anónima separada de clientes identificados) y global. Cada ámbito tiene una ventana de turnos, un
 * enfriamiento corto con recuperación y un tope de gasto diario y mensual en las unidades del proveedor
 * (microdólares). El gasto se reserva de forma atómica en el libro antes de la llamada y se liquida por ID de
 * operación. La IA nunca decide permisos: la baja, la petición de una persona y el riesgo se resuelven antes de aquí.
 */
final class Admission {
	/** Puede llamar al modelo: la reserva quedó hecha. */
	public const MODEL = 'model';
	/** No se llama al modelo: solo reglas y plantillas locales, o una asesora si ninguna resuelve. */
	public const LOCAL = 'local';
	/** Sin modelo y sin respuesta automática: pasa a una asesora. */
	public const HUMAN = 'human';
	/** Repetición, ráfaga, enfriamiento o evento ya admitido (reintento): no se responde ni se ocupa a una asesora. */
	public const DROP = 'drop';

	/** Causas que se descartan en silencio. */
	private const DROPPED = array( 'repeat', 'burst', 'cooldown', 'duplicate' );
	/** Causas que ocupan a una asesora porque la persona puede tener una necesidad real. */
	private const HANDED = array( 'injection', 'too_long', 'attachments', 'unavailable', 'off' );

	/**
	 * Límites efectivos.
	 *
	 * @var array<string,mixed>
	 */
	private array $limits;

	/**
	 * Conecta el libro y el reloj.
	 *
	 * @param Clock                                       $clock Reloj inyectado.
	 * @param GuardBudget                                 $budget Reserva por llamada, zona y fechas del negocio.
	 * @param callable(array<string,mixed>):array<string,mixed> $reserve Reserva atómica en el libro. Devuelve `ok`, `reason`, `scope` y `signal`.
	 * @param callable(string,string):void                $settle Liquida la reserva (hilo, operación) con el costo conciliado.
	 * @param array<string,mixed>                         $limits Límites que sustituyen a los de fábrica (`Admission::defaults()`).
	 * @param (callable(string,string,string):void)|null  $alert Aviso a supervisión (ámbito, causa, canal), una vez por ámbito y día.
	 * @param (callable(string):?string)|null             $account Cuenta identificada del hilo, o nulo si es anónimo.
	 * @throws InvalidArgumentException Si algún límite es inválido.
	 */
	public function __construct(
		private readonly Clock $clock,
		private readonly GuardBudget $budget,
		callable $reserve,
		callable $settle,
		array $limits = array(),
		?callable $alert = null,
		?callable $account = null
	) {
		$this->limits  = self::merge( $limits );
		$this->reserve = Closure::fromCallable( $reserve );
		$this->settle  = Closure::fromCallable( $settle );
		$this->alert   = null === $alert ? null : Closure::fromCallable( $alert );
		$this->account = null === $account ? null : Closure::fromCallable( $account );
	}

	/**
	 * Reserva del libro.
	 *
	 * @var Closure
	 */
	private Closure $reserve;
	/**
	 * Liquidación del libro.
	 *
	 * @var Closure
	 */
	private Closure $settle;
	/**
	 * Aviso a supervisión.
	 *
	 * @var Closure|null
	 */
	private ?Closure $alert;
	/**
	 * Cuenta identificada.
	 *
	 * @var Closure|null
	 */
	private ?Closure $account;

	/**
	 * Límites de fábrica. Ventanas en segundos, gasto en microdólares y tamaño en bytes.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'max_bytes'       => 2000,
			'max_tokens'      => 700,
			'max_attachments' => 3,
			'repeat_seconds'  => 120,
			'cooldown'        => 60,
			'visitor'         => array( 'window' => 60, 'max' => 8, 'daily' => 150000, 'monthly' => 1500000 ),
			'contact'         => array( 'window' => 60, 'max' => 12, 'daily' => 300000, 'monthly' => 3000000 ),
			'account'         => array( 'window' => 60, 'max' => 20, 'daily' => 500000, 'monthly' => 5000000 ),
			'web_anon'        => array( 'window' => 60, 'max' => 120, 'daily' => 1500000, 'monthly' => 15000000 ),
			'identified'      => array( 'window' => 60, 'max' => 300, 'daily' => 4000000, 'monthly' => 60000000 ),
			'global'          => array( 'window' => 60, 'max' => 400, 'daily' => 5000000, 'monthly' => 100000000 ),
		);
	}

	/**
	 * Admite un turno.
	 *
	 * @param string $channel Canal del hilo (`web`, `whatsapp` o `instagram`).
	 * @param string $thread Hilo interno: identifica a la visitante o al contacto.
	 * @param string $operation ID estable de la operación: repetirla no vuelve a gastar.
	 * @param string $text Texto del turno.
	 * @param int    $attachments Adjuntos del turno (una nota de voz cuenta como uno).
	 * @param bool   $needs_model Si el turno necesita el modelo y por tanto una reserva de gasto.
	 * @param bool   $injected Si el texto intenta cambiar las reglas del asistente.
	 * @return array{action:string,reason:string,scope:string,bag:string}
	 */
	public function admit( string $channel, string $thread, string $operation, #[\SensitiveParameter] string $text, int $attachments = 0, bool $needs_model = true, bool $injected = false ): array {
		$web     = 'web' === $channel;
		$account = null;
		if ( null !== $this->account ) {
			try {
				$account = ( $this->account )( $thread );
			} catch ( Throwable $error ) {
				$account = null;
			}
		}
		$bag    = $web && ( null === $account || '' === $account ) ? 'web_anon' : 'identified';
		$pre    = $this->screen( $text, $attachments, $injected );
		$amount = $needs_model && null === $pre ? $this->budget->reservation : 0;
		if ( $amount > 0 && ! $this->budget->enabled() ) {
			return array(
				'action' => self::HUMAN,
				'reason' => 'off',
				'scope'  => 'global',
				'bag'    => $bag,
			);
		}
		$now    = $this->clock->now();
		$scopes = array( $this->scope( $web ? 'visitor' : 'contact', $channel . ':' . $thread ) );
		if ( null !== $account && '' !== $account ) {
			$scopes[] = $this->scope( 'account', $account );
		}
		$scopes[] = $this->scope( $bag, $bag );
		$scopes[] = $this->scope( 'global', 'all' );
		try {
			$result = ( $this->reserve )(
				array(
					'op'       => $operation,
					'channel'  => $channel,
					'bag'      => $bag,
					'pre'      => $pre,
					'text'     => $this->fingerprint( $text ),
					'now'      => $now->getTimestamp(),
					'day'      => $this->budget->period( $now ),
					'month'    => $this->budget->month( $now ),
					'amount'   => $amount,
					'cooldown' => $this->limits['cooldown'],
					'repeat'   => $this->limits['repeat_seconds'],
					'scopes'   => $scopes,
				)
			);
		} catch ( Throwable $error ) {
			// Un libro caído niega el gasto, nunca la atención: pasa a una asesora.
			return array(
				'action' => self::HUMAN,
				'reason' => 'unavailable',
				'scope'  => 'global',
				'bag'    => $bag,
			);
		}
		$reason = is_string( $result['reason'] ?? null ) ? $result['reason'] : 'unavailable';
		$scope  = is_string( $result['scope'] ?? null ) ? $result['scope'] : '';
		if ( true === ( $result['signal'] ?? false ) && null !== $this->alert ) {
			try {
				( $this->alert )( $scope, $reason, $channel );
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		if ( true === ( $result['ok'] ?? false ) ) {
			return array(
				'action' => $amount > 0 ? self::MODEL : self::LOCAL,
				'reason' => $amount > 0 ? 'model' : 'local',
				'scope'  => '',
				'bag'    => $bag,
			);
		}
		if ( in_array( $reason, self::DROPPED, true ) ) {
			$action = self::DROP;
		} elseif ( in_array( $reason, self::HANDED, true ) ) {
			$action = self::HUMAN;
		} else {
			// Tope de gasto o spam: el turno sigue sin modelo, con reglas locales, y pasa a una asesora si ninguna lo resuelve.
			$action = self::LOCAL;
		}
		return array(
			'action' => $action,
			'reason' => $reason,
			'scope'  => $scope,
			'bag'    => $bag,
		);
	}

	/**
	 * Liquida la reserva al terminar el turno. Sin uso real se libera; con costo incierto se conserva completa.
	 *
	 * @param string $thread Hilo interno.
	 * @param string $operation ID usado al admitir.
	 */
	public function settle( string $thread, string $operation ): void {
		try {
			( $this->settle )( $thread, $operation );
		} catch ( Throwable $error ) {
			// Una reserva sin liquidar permanece consumida: es el lado seguro.
			unset( $error );
		}
	}

	/** Reserva gasto multimedia en los mismos topes globales, sin contar otro turno. */
	public function reserve_media( string $thread, string $operation, int $amount, int $thread_limit ): bool {
		if ( '' === $thread || '' === $operation || ! $this->budget->enabled() || $amount < 1 || $thread_limit < $amount ) {
			return false;
		}
		try {
			$now = $this->clock->now();
			$result = ( $this->reserve )( array(
				'op' => $operation, 'channel' => 'media', 'bag' => 'media', 'pre' => null, 'text' => '',
				'now' => $now->getTimestamp(), 'day' => $this->budget->period( $now ), 'month' => $this->budget->month( $now ),
				'amount' => $amount, 'cooldown' => $this->limits['cooldown'], 'repeat' => $this->limits['repeat_seconds'],
				'budget_only' => true,
				'scopes' => array(
					$this->scope( 'global', 'all' ),
					array( 'scope' => 'media_thread', 'key' => $thread, 'window' => 60, 'max' => 1, 'daily' => $thread_limit, 'monthly' => $this->limits['global']['monthly'] ),
				),
			) );
			return true === ( $result['ok'] ?? false );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Revisión local sin estado: tamaño, adjuntos, relleno y texto repetitivo.
	 *
	 * @param string $text Texto del turno.
	 * @param int    $attachments Adjuntos.
	 * @param bool   $injected Inyección detectada por quien llama.
	 * @return string|null Causa o nulo si el texto es admisible.
	 */
	public function screen( #[\SensitiveParameter] string $text, int $attachments, bool $injected ): ?string {
		if ( $injected ) {
			return 'injection';
		}
		if ( strlen( $text ) > $this->limits['max_bytes'] || (int) ceil( strlen( $text ) / 3 ) > $this->limits['max_tokens'] ) {
			return 'too_long';
		}
		if ( $attachments > $this->limits['max_attachments'] ) {
			return 'attachments';
		}
		return self::spam( $text ) ? 'spam' : null;
	}

	/**
	 * Detecta relleno evidente. Los umbrales son conservadores: «jajajaja» o varios signos no son spam.
	 *
	 * @param string $text Texto del turno.
	 */
	private static function spam( #[\SensitiveParameter] string $text ): bool {
		$compact = (string) preg_replace( '/\s+/u', '', $text );
		if ( '' === $compact ) {
			return false;
		}
		if ( 1 === preg_match( '/(.)\1{19,}/su', $compact ) || 1 === preg_match( '/^(.{1,6})\1{9,}$/su', $compact ) ) {
			return true;
		}
		if ( preg_match_all( '~https?://|www\.~i', $text ) >= 5 ) {
			return true;
		}
		$length = (int) preg_match_all( '/./us', $compact );
		return $length >= 60 && (int) preg_match_all( '/[\p{L}\p{N}]/u', $compact ) * 5 < $length;
	}

	/**
	 * Huella del texto normalizado para detectar repeticiones sin guardar el texto.
	 *
	 * @param string $text Texto del turno.
	 */
	private function fingerprint( #[\SensitiveParameter] string $text ): string {
		$plain = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( $text, 'UTF-8' ) ) );
		// Los textos cortos («sí», «hola») se repiten con razón: no se rastrean.
		return mb_strlen( $plain, 'UTF-8' ) < 8 ? '' : hash( 'sha256', $plain );
	}

	/**
	 * Descripción de un ámbito con sus topes.
	 *
	 * @param string $name Nombre del ámbito o de la bolsa.
	 * @param string $key Identificador dentro del ámbito.
	 * @return array{scope:string,key:string,window:int,max:int,daily:int,monthly:int}
	 */
	private function scope( string $name, string $key ): array {
		$limit = $this->limits[ $name ];
		return array(
			'scope'   => $name,
			'key'     => $key,
			'window'  => $limit['window'],
			'max'     => $limit['max'],
			'daily'   => $limit['daily'],
			'monthly' => $limit['monthly'],
		);
	}

	/**
	 * Combina y valida los límites.
	 *
	 * @param array<string,mixed> $custom Límites propios.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si hay una clave desconocida o un valor fuera de rango.
	 */
	private static function merge( array $custom ): array {
		$limits = self::defaults();
		foreach ( $custom as $name => $value ) {
			if ( ! array_key_exists( $name, $limits ) ) {
				throw new InvalidArgumentException( 'invalid_admission_limit' );
			}
			if ( is_array( $limits[ $name ] ) ) {
				if ( ! is_array( $value ) ) {
					throw new InvalidArgumentException( 'invalid_admission_limit' );
				}
				$value = array_replace( $limits[ $name ], $value );
			}
			$limits[ $name ] = $value;
		}
		foreach ( $limits as $name => $value ) {
			$flat = is_array( $value ) ? $value : array( $name => $value );
			if ( is_array( $value ) && array_keys( $value ) !== array( 'window', 'max', 'daily', 'monthly' ) ) {
				throw new InvalidArgumentException( 'invalid_admission_limit' );
			}
			foreach ( $flat as $number ) {
				if ( ! is_int( $number ) || $number < 0 || $number > 1000000000000 ) {
					throw new InvalidArgumentException( 'invalid_admission_limit' );
				}
			}
			if ( is_array( $value ) && ( $value['window'] < 1 || $value['max'] < 1 ) ) {
				throw new InvalidArgumentException( 'invalid_admission_limit' );
			}
		}
		if ( $limits['max_bytes'] < 1 || $limits['cooldown'] < 1 || $limits['cooldown'] > 3600 ) {
			throw new InvalidArgumentException( 'invalid_admission_limit' );
		}
		return $limits;
	}
}
