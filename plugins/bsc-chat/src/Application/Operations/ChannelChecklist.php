<?php
/**
 * Lista guiada de activación por canal: pasos con estado comprobado y siguiente paso.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;
use Throwable;

/**
 * Arma la lista con lo que ya guardan los módulos existentes. No envía nada, no llama a Meta y no escribe.
 *
 * Los secretos entran por un lector y salen solo como estado (`valid`, `malformed`, `missing`, `off`) junto al nombre
 * del ajuste: ningún valor, ni parcial, forma parte del resultado. «Válido» significa forma correcta; que Meta acepte la
 * credencial es una prueba externa que esta clase no hace.
 *
 * Cada paso termina en uno de cuatro estados. `done` exige evidencia local. `pending` es que la fuente respondió y aún
 * no hay registro. `unchecked` es que la fuente no puede decirlo (no existe el dato, falló la lectura o el valor no es
 * confiable). `not_applicable` es que el canal no usa ese paso.
 */
final readonly class ChannelChecklist {
	/** Canales que admite la lista. */
	public const CHANNELS = array( 'whatsapp', 'instagram', 'web' );

	/** Pasos en el orden en que se recorren. */
	public const STEPS = array( 'config', 'webhook', 'templates', 'inbound', 'outbound', 'pause' );

	/** Ajustes que exige cada canal, en el orden en que se muestran. */
	private const SETTINGS = array(
		'whatsapp'  => array( 'whatsapp_account', 'meta_token', 'meta_app', 'meta_verify', 'encryption' ),
		'instagram' => array( 'instagram_account', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify', 'encryption' ),
		'web'       => array( 'web_enabled', 'encryption' ),
	);

	/** Pasos que un canal no usa: el webhook y las plantillas son de Meta, y las plantillas son solo de WhatsApp. */
	private const NOT_APPLICABLE = array(
		'whatsapp'  => array(),
		'instagram' => array( 'templates' ),
		'web'       => array( 'webhook', 'templates' ),
	);

	/** Acción que se pide en cada paso pendiente. */
	private const ACTIONS = array(
		'config'    => 'set_settings',
		'webhook'   => 'verify_webhook',
		'templates' => 'approve_templates',
		'inbound'   => 'send_test_inbound',
		'outbound'  => 'send_test_outbound',
		'pause'     => 'cover_web_pause',
	);

	/** Margen, en segundos, que se tolera a un registro respecto del reloj del servidor. */
	private const SKEW = 300;

	/**
	 * Recibe los lectores locales.
	 *
	 * `$read` devuelve el valor de un ajuste del servidor por identificador interno (`meta_token`, `meta_app`,
	 * `meta_verify`, `meta_ig_token`, `meta_ig_app`, `meta_ig_verify`, `encryption`, `whatsapp_account`, `instagram_account`, `web_enabled`) o nulo si falta. `$name`
	 * devuelve el nombre público del ajuste. `$facts` recibe el canal y devuelve lo que los módulos guardaron:
	 * `webhook_verified_at`, `last_inbound_at` y `last_outbound_at` (UTC `AAAA-MM-DDTHH:MM:SSZ` o nulo si aún no hay
	 * registro), `templates` (`approved` y `expected`, nulo si no hay registro) y, solo en web, `pause_covers`. Una clave
	 * ausente significa que la fuente no guarda ese dato; si la lectura lanza, todo el canal queda sin comprobar.
	 *
	 * @param Closure $read Lector de ajustes: Closure(string):?string.
	 * @param Closure $name Nombre público de un ajuste: Closure(string):?string.
	 * @param Closure $facts Hechos locales de un canal: Closure(string):array<string,mixed>.
	 * @param Closure $now Reloj opcional: Closure():DateTimeImmutable. Por defecto, la hora del servidor.
	 */
	public function __construct( private Closure $read, private Closure $name, private Closure $facts, private ?Closure $now = null ) {}

	/**
	 * Lista de pasos de los canales pedidos.
	 *
	 * @param int   $account Cuenta autorizada.
	 * @param int   $team Equipo autorizado.
	 * @param array $channels Canales a listar.
	 * @phpstan-param list<string> $channels
	 * @return array{channels:list<array<string,mixed>>,degraded:bool}
	 * @throws OperationRejected Si el ámbito o un canal no son válidos.
	 */
	public function summarize( int $account, int $team, array $channels ): array {
		self::scope( $account, $team );
		$items    = array();
		$degraded = false;
		foreach ( array_values( array_unique( $channels ) ) as $channel ) {
			if ( ! is_string( $channel ) || ! in_array( $channel, self::CHANNELS, true ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$item = $this->channel( $channel );
			if ( $item['unavailable'] ) {
				$degraded = true;
			}
			unset( $item['unavailable'] );
			$items[] = $item;
		}
		return array(
			'channels' => $items,
			'degraded' => $degraded,
		);
	}

	/**
	 * Impide activar un canal con pasos pendientes o sin comprobar.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal que se quiere activar.
	 * @throws OperationRejected `conflict` si falta algún paso; `invalid_request` si el ámbito no es válido.
	 */
	public function assert_ready( int $account, int $team, string $channel ): void {
		self::scope( $account, $team );
		if ( ! in_array( $channel, self::CHANNELS, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( ! $this->channel( $channel )['can_activate'] ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	/**
	 * Valida cuenta y equipo.
	 *
	 * @param int $account Cuenta autorizada.
	 * @param int $team Equipo autorizado.
	 * @throws OperationRejected Si alguno no es positivo.
	 */
	private static function scope( int $account, int $team ): void {
		if ( $account < 1 || $team < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
	}

	/**
	 * Calcula un canal.
	 *
	 * @param string $channel Canal válido.
	 * @return array<string,mixed>
	 */
	private function channel( string $channel ): array {
		$settings = $this->settings( $channel );
		$config   = $this->config_step( $settings );
		$ready    = 'done' === $config['state'];
		$facts    = null;
		try {
			$read  = ( $this->facts )( $channel );
			$facts = is_array( $read ) ? $read : null;
		} catch ( Throwable ) {
			$facts = null;
		}
		$steps = array();
		foreach ( self::STEPS as $id ) {
			if ( 'pause' === $id && 'web' !== $channel ) {
				// Que la pausa del Centro de control cubra el canal es un prerrequisito solo del canal web.
				continue;
			}
			if ( 'config' === $id ) {
				$steps[] = $config;
			} elseif ( in_array( $id, self::NOT_APPLICABLE[ $channel ], true ) ) {
				$steps[] = self::step( $id, 'not_applicable' );
			} elseif ( null === $facts ) {
				$steps[] = self::step( $id, 'unchecked', 'source_unavailable' );
			} elseif ( ! $ready && 'pause' !== $id ) {
				$steps[] = self::step( $id, 'pending', 'blocked_by_config' );
			} else {
				$steps[] = $this->evidence( $id, $facts, $channel );
			}
		}
		$open    = array_values( array_filter( $steps, static fn( array $s ): bool => ! in_array( $s['state'], array( 'done', 'not_applicable' ), true ) ) );
		$started = array() !== array_filter( $settings, static fn( array $s ): bool => 'missing' !== $s['state'] );
		$done    = array() !== array_filter( $steps, static fn( array $s ): bool => 'done' === $s['state'] );
		return array(
			'channel'      => $channel,
			'state'        => array() === $open ? 'complete' : ( $started || $done ? 'partial' : 'not_configured' ),
			'can_activate' => array() === $open,
			'next'         => array() === $open ? null : array(
				'step'   => $open[0]['id'],
				'action' => self::ACTIONS[ $open[0]['id'] ],
			),
			'steps'        => $steps,
			'unavailable'  => null === $facts,
		);
	}

	/**
	 * Estado de cada ajuste del canal, sin su valor.
	 *
	 * @param string $channel Canal válido.
	 * @return list<array{id:string,name:string,state:string}>
	 */
	private function settings( string $channel ): array {
		$list = array();
		foreach ( self::SETTINGS[ $channel ] as $id ) {
			try {
				$state = self::shape( $id, ( $this->read )( $id ) );
			} catch ( Throwable ) {
				// Un lector que falla no tumba la lista: el ajuste queda sin comprobar y el paso sin cumplir.
				$state = 'unchecked';
			}
			$list[] = array(
				'id'    => $id,
				'name'  => $this->label( $id ),
				'state' => $state,
			);
		}
		return $list;
	}

	/**
	 * Nombre público del ajuste; si el resolvedor falla, el identificador interno.
	 *
	 * @param string $id Identificador interno.
	 */
	private function label( string $id ): string {
		try {
			return ( $this->name )( $id ) ?? $id;
		} catch ( Throwable ) {
			return $id;
		}
	}

	/**
	 * Clasifica un valor sin devolverlo: forma correcta, forma incorrecta, ausente o apagado.
	 *
	 * @param string      $id Identificador interno.
	 * @param string|null $value Valor leído del servidor.
	 */
	private static function shape( string $id, #[SensitiveParameter] ?string $value ): string {
		if ( null === $value || '' === trim( $value ) ) {
			return 'missing';
		}
		if ( 'web_enabled' === $id ) {
			return match ( $value ) {
				'1', 'true' => 'valid',
				'0', 'false' => 'off',
				default => 'malformed',
			};
		}
		$valid = match ( $id ) {
			'meta_token', 'meta_ig_token' => 1 === preg_match( '/^[A-Za-z0-9_|.\-]{20,512}$/D', $value ),
			'meta_app', 'meta_ig_app' => 1 === preg_match( '/^[0-9a-fA-F]{32}$/D', $value ),
			'meta_verify', 'meta_ig_verify' => 1 === preg_match( '/^[\x21-\x7e]{8,128}$/D', $value ),
			'encryption' => self::raw_key( $value ),
			'whatsapp_account', 'instagram_account' => 1 === preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $value ),
			default => false,
		};
		return $valid ? 'valid' : 'malformed';
	}

	/**
	 * La clave maestra es base64 estricto con al menos 32 bytes.
	 *
	 * @param string $value Valor leído.
	 */
	private static function raw_key( #[SensitiveParameter] string $value ): bool {
		// Se mide con aritmética, sin decodificar: 4 caracteres base64 son 3 bytes, menos el relleno.
		$length = strlen( $value );
		if ( 0 !== $length % 4 || 1 !== preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/D', $value ) ) {
			return false;
		}
		return intdiv( $length, 4 ) * 3 - substr_count( $value, '=' ) >= 32;
	}

	/**
	 * Paso de configuración a partir del estado de los ajustes.
	 *
	 * @param list<array{id:string,name:string,state:string}> $settings Ajustes del canal.
	 * @return array<string,mixed>
	 */
	private function config_step( array $settings ): array {
		$missing          = array_filter( $settings, static fn( array $s ): bool => in_array( $s['state'], array( 'missing', 'off' ), true ) );
		$malformed        = array_filter( $settings, static fn( array $s ): bool => 'malformed' === $s['state'] );
		$unknown          = array_filter( $settings, static fn( array $s ): bool => 'unchecked' === $s['state'] );
		$clean            = array() === $missing && array() === $malformed && array() === $unknown;
		$step             = self::step( 'config', $clean ? 'done' : 'pending', array() !== $missing ? 'missing_settings' : ( array() !== $malformed ? 'malformed_settings' : ( array() !== $unknown ? 'unchecked_settings' : null ) ) );
		$step['settings'] = $settings;
		return $step;
	}

	/**
	 * Paso respaldado por un hecho local.
	 *
	 * @param string              $id Paso.
	 * @param array<string,mixed> $facts Hechos del canal.
	 * @return array<string,mixed>
	 */
	private function evidence( string $id, array $facts, string $channel ): array {
		if ( 'templates' === $id ) {
			return self::templates( $facts );
		}
		// Para Meta, un timestamp de cola o un intento no acreditan aceptación del proveedor.
		if ( 'outbound' === $id && 'web' !== $channel && true !== ( $facts['outbound_accepted'] ?? false ) ) {
			return self::step( $id, 'pending', 'provider_acceptance_missing' );
		}
		$key = array(
			'webhook'  => 'webhook_verified_at',
			'inbound'  => 'last_inbound_at',
			'outbound' => 'last_outbound_at',
			'pause'    => 'pause_covers',
		)[ $id ];
		if ( ! array_key_exists( $key, $facts ) ) {
			return self::step( $id, 'unchecked', 'source_unavailable' );
		}
		$value = $facts[ $key ];
		if ( 'pause' === $id ) {
			return is_bool( $value ) ? self::step( $id, $value ? 'done' : 'pending', $value ? null : 'not_covered' ) : self::step( $id, 'unchecked', 'invalid_data' );
		}
		if ( null === $value ) {
			return self::step( $id, 'pending', 'no_record' );
		}
		if ( ! $this->real_past( $value ) ) {
			return self::step( $id, 'unchecked', 'invalid_data' );
		}
		return self::step( $id, 'done', null, $value );
	}

	/**
	 * Fecha UTC `AAAA-MM-DDTHH:MM:SSZ` real y que no esté en el futuro (con 5 minutos de margen).
	 *
	 * @param mixed $value Valor guardado.
	 */
	private function real_past( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $value ) {
			return false;
		}
		try {
			$now = null === $this->now ? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) : ( $this->now )();
		} catch ( Throwable ) {
			return false;
		}
		return $now instanceof DateTimeImmutable && $date->getTimestamp() <= $now->getTimestamp() + self::SKEW;
	}

	/**
	 * Plantillas aprobadas frente a las esperadas.
	 *
	 * @param array<string,mixed> $facts Hechos del canal.
	 * @return array<string,mixed>
	 */
	private static function templates( array $facts ): array {
		if ( ! array_key_exists( 'templates', $facts ) ) {
			return self::step( 'templates', 'unchecked', 'source_unavailable' );
		}
		$value = $facts['templates'];
		if ( null === $value ) {
			return self::step( 'templates', 'pending', 'no_record' );
		}
		$approved = is_array( $value ) ? ( $value['approved'] ?? null ) : null;
		$expected = is_array( $value ) ? ( $value['expected'] ?? null ) : null;
		if ( ! is_int( $approved ) || ! is_int( $expected ) || $approved < 0 || $expected < 0 || $approved > $expected ) {
			return self::step( 'templates', 'unchecked', 'invalid_data' );
		}
		$step             = self::step( 'templates', 0 === $expected ? 'pending' : ( $approved === $expected ? 'done' : 'pending' ), 0 === $expected ? 'no_templates' : ( $approved === $expected ? null : 'templates_incomplete' ) );
		$step['progress'] = array(
			'approved' => $approved,
			'expected' => $expected,
		);
		return $step;
	}

	/**
	 * Forma común de un paso.
	 *
	 * @param string      $id Paso.
	 * @param string      $state Estado.
	 * @param string|null $detail Código del motivo.
	 * @param string|null $at Momento del último registro, UTC.
	 * @return array<string,mixed>
	 */
	private static function step( string $id, string $state, ?string $detail = null, ?string $at = null ): array {
		return array(
			'id'     => $id,
			'state'  => $state,
			'detail' => $detail,
			'at'     => $at,
		);
	}
}
