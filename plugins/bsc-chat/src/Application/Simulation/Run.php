<?php
/**
 * Ejecución aislada de un mundo de ensayo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\SimulationStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Una ejecución de ensayo: `run_id` opaco ligado a sitio, actor y semilla; una generación; una caducidad; y nueve adaptadores falsos.
 *
 * El ámbito se decide con datos simples, antes de construir nada del sitio. Después la fábrica recibe solo ese ámbito (nunca
 * credenciales) y devuelve los adaptadores. Si falta uno, o uno no se declara simulado, se aborta antes de crear la ejecución.
 *
 * Contrato para SIM08 (semilla): la semilla es un entero 0..2147483647. `Run::draw()` es una función pura de (semilla, flujo, índice):
 * mismo resultado en cualquier proceso, ejecución o generación. Reiniciar conserva la semilla y por tanto reproduce el mismo mundo.
 *
 * Contrato para SIM02 (rutas): cada comando es `submit()` o `advance()` con `event_id` y `expected_version`. Misma clave y mismo cuerpo
 * devuelven el resultado original; otra clave con otro cuerpo o una versión atrasada lanzan `OperationRejected('conflict')`;
 * una ejecución ajena, borrada, caducada o de otra generación lanza `not_found`/`expired`. `events()` sirve el cursor `after`.
 */
final class Run {
	/** Adaptadores obligatorios. Sin cualquiera de ellos la ejecución no arranca. */
	public const SLOTS = array( 'clock', 'identities', 'woo', 'meta', 'ai', 'mail', 'analytics', 'payments', 'network' );
	/** Roles de la vista del ejercicio. Nunca amplían permisos de WordPress. */
	public const ROLES = array( 'customer', 'agent', 'supervisor', 'system' );
	/** Formato de hora persistida. */
	public const FORMAT = 'Y-m-d\TH:i:s\Z';
	/** Semilla máxima. */
	public const MAX_SEED = 2147483647;

	/** @var array<string,mixed> */
	private array $record;
	/** @var array<string,array<string,mixed>> */
	private array $slots;

	/**
	 * @param SimulationStore                   $store Almacén aislado.
	 * @param Closure                           $factory Fábrica de adaptadores: (array $scope) => array.
	 * @param Clock                             $real Reloj real, solo para caducar.
	 * @param array<string,mixed>               $record Registro vigente.
	 * @param array<string,array<string,mixed>> $slots Adaptadores validados.
	 */
	private function __construct( private SimulationStore $store, private Closure $factory, private Clock $real, array $record, array $slots ) {
		$this->record = $record;
		$this->slots  = $slots;
	}

	/**
	 * Crea una ejecución nueva. No persiste nada hasta que todos los adaptadores falsos están presentes.
	 *
	 * @param SimulationStore  $store Almacén aislado.
	 * @param Closure          $factory Fábrica: recibe `run_id`, `site`, `actor`, `seed`, `timezone`, `generation`, `start`, `now`.
	 * @param Clock            $real Reloj real.
	 * @param string           $site Sitio.
	 * @param int              $actor Persona que ensaya.
	 * @param int              $seed Semilla.
	 * @param string           $timezone Zona horaria de la tienda.
	 * @param DateTimeImmutable $virtual_start Hora virtual inicial.
	 * @param int              $ttl Vida en segundos (60..86400).
	 * @param Closure|null     $entropy Fuente de 16 bytes; solo para pruebas.
	 * @throws OperationRejected Si el ámbito es inválido o falta un adaptador falso.
	 */
	public static function start( SimulationStore $store, Closure $factory, Clock $real, string $site, int $actor, int $seed, string $timezone, DateTimeImmutable $virtual_start, int $ttl = 7200, ?Closure $entropy = null ): self {
		if ( 1 !== preg_match( '/^[a-z0-9._-]{1,64}$/D', $site ) || $actor < 1 || $seed < 0 || $seed > self::MAX_SEED
			|| ! in_array( $timezone, DateTimeZone::listIdentifiers(), true ) || $ttl < 60 || $ttl > 86400 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$bytes = null === $entropy ? random_bytes( 16 ) : $entropy( 16 );
		if ( ! is_string( $bytes ) || 16 !== strlen( $bytes ) ) {
			throw new OperationRejected( 'simulation_unavailable' );
		}
		$start  = self::stamp( $virtual_start );
		$record = array(
			'run_id'     => 'sim_' . bin2hex( $bytes ),
			'site'       => $site,
			'actor'      => $actor,
			'seed'       => $seed,
			'timezone'   => $timezone,
			'generation' => 1,
			'version'    => 0,
			'started_at' => $start,
			'now'        => $start,
			'expires_at' => self::stamp( $real->now()->modify( '+' . $ttl . ' seconds' ) ),
			'secret'     => bin2hex( random_bytes( 16 ) ),
		);
		$slots  = self::build( $factory, $record, $start );
		if ( ! $store->create( $record ) ) {
			throw new OperationRejected( 'conflict' );
		}
		return new self( $store, $factory, $real, $record, $slots );
	}

	/**
	 * Retoma una ejecución tras una interrupción, con un mundo nuevo y la hora virtual guardada.
	 *
	 * @param SimulationStore $store Almacén aislado.
	 * @param Closure         $factory Fábrica de adaptadores.
	 * @param Clock           $real Reloj real.
	 * @param string          $run_id Identificador opaco.
	 * @param string          $site Sitio del llamador.
	 * @param int             $actor Actor del llamador.
	 * @throws OperationRejected `not_found` si no existe o no es de este sitio y actor; `expired` si caducó.
	 */
	public static function resume( SimulationStore $store, Closure $factory, Clock $real, string $run_id, string $site, int $actor ): self {
		$record = 1 === preg_match( '/^sim_[0-9a-f]{32}$/D', $run_id ) ? $store->find( $run_id ) : null;
		if ( null === $record || $record['site'] !== $site || $record['actor'] !== $actor ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( self::stamp( $real->now() ) >= $record['expires_at'] ) {
			$store->delete( $run_id );
			throw new OperationRejected( 'expired' );
		}
		$slots = self::build( $factory, $record, $record['now'] );
		return new self( $store, $factory, $real, $record, $slots );
	}

	/**
	 * Borra las ejecuciones caducadas de un sitio.
	 *
	 * @param SimulationStore $store Almacén aislado.
	 * @param Clock           $real Reloj real.
	 * @param string          $site Sitio.
	 */
	public static function sweep( SimulationStore $store, Clock $real, string $site ): int {
		return $store->sweep( $site, self::stamp( $real->now() ) );
	}

	/**
	 * Número determinista para el flujo y el índice dados. No depende de la generación ni del proceso.
	 *
	 * @param int    $seed Semilla de la ejecución.
	 * @param string $stream Flujo (`^[a-z0-9._-]{1,40}$`).
	 * @param int    $index Posición en el flujo.
	 * @param int    $min Mínimo inclusivo.
	 * @param int    $max Máximo inclusivo.
	 * @throws OperationRejected Si los argumentos son inválidos.
	 */
	public static function draw( int $seed, string $stream, int $index, int $min, int $max ): int {
		if ( $seed < 0 || $seed > self::MAX_SEED || $index < 0 || $min > $max || 1 !== preg_match( '/^[a-z0-9._-]{1,40}$/D', $stream ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$number = (int) hexdec( substr( hash( 'sha256', $seed . '|' . $stream . '|' . $index ), 0, 13 ) );
		return $min + $number % ( $max - $min + 1 );
	}

	/** Identificador opaco. */
	public function id(): string {
		return $this->record['run_id'];
	}

	/**
	 * Adaptador falso de un hueco, para los escenarios.
	 *
	 * @param string $name Uno de `SLOTS`.
	 * @throws OperationRejected Si el hueco no existe.
	 */
	public function slot( string $name ): object {
		if ( ! isset( $this->slots[ $name ] ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->slots[ $name ]['adapter'];
	}

	/**
	 * Efectos interceptados por adaptador. Cualquier intento de red es un fallo de aislamiento.
	 *
	 * @return array<string,int>
	 */
	public function effects(): array {
		$out = array();
		foreach ( $this->slots as $name => $slot ) {
			$out[ $name ] = (int) ( $slot['effects'] )();
		}
		return $out;
	}

	/**
	 * Estado público saneado: sin secreto, sin textos del ensayo y sin datos personales.
	 *
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la ejecución ya no existe.
	 */
	public function describe(): array {
		$this->refresh();
		return array(
			'run_id'     => $this->record['run_id'],
			'generation' => $this->record['generation'],
			'version'    => $this->record['version'],
			'seed'       => $this->record['seed'],
			'timezone'   => $this->record['timezone'],
			'started_at' => $this->record['started_at'],
			'now'        => $this->record['now'],
			'expires_at' => $this->record['expires_at'],
			'effects'    => $this->effects(),
		);
	}

	/**
	 * Registra un comando del ejercicio.
	 *
	 * @param string              $event_id Clave de deduplicación (`^[A-Za-z0-9_.:-]{1,80}$`).
	 * @param int                 $expected_version Versión que la persona vio.
	 * @param string              $role Uno de `ROLES`.
	 * @param string              $kind Tipo (`^[a-z0-9_]{1,40}$`), validado por el escenario.
	 * @param array<string,mixed> $data Datos sin URLs, rutas ni archivos libres.
	 * @param Closure|null        $effect Efecto del comando: (array $slots, array $event) => array. Solo corre si el evento es nuevo.
	 * @return array<string,mixed>
	 * @throws OperationRejected Por entrada inválida, conflicto, ejecución ajena o fallo de aislamiento.
	 */
	public function submit( string $event_id, int $expected_version, string $role, string $kind, array $data, ?Closure $effect = null ): array {
		if ( ! in_array( $role, self::ROLES, true ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $kind ) || 'advance' === $kind ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->commit( $event_id, $expected_version, $role, $kind, $data, $effect, null );
	}

	/**
	 * Adelanta el reloj virtual. Es un evento más: se deduplica y no se repite al reintentar.
	 *
	 * @param string $event_id Clave de deduplicación.
	 * @param int    $expected_version Versión que la persona vio.
	 * @param int    $seconds Entre 1 segundo y 366 días.
	 * @return array<string,mixed>
	 * @throws OperationRejected Por entrada inválida o conflicto.
	 */
	public function advance( string $event_id, int $expected_version, int $seconds ): array {
		if ( $seconds < 1 || $seconds > 31622400 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->commit( $event_id, $expected_version, 'system', 'advance', array( 'seconds' => $seconds ), null, $seconds );
	}

	/**
	 * Eventos de la generación vigente después del cursor.
	 *
	 * @param int $after Última versión vista.
	 * @return list<array<string,mixed>>
	 * @throws OperationRejected Si la ejecución ya no existe.
	 */
	public function events( int $after = 0 ): array {
		$this->refresh();
		return array_map( fn( array $event ): array => $this->view( $event, false ), $this->store->events( $this->id(), max( 0, $after ) ) );
	}

	/**
	 * Reinicia: sube la generación, descarta eventos y devuelve un mundo limpio con la misma semilla.
	 *
	 * @throws OperationRejected Si la ejecución ya no existe o alguien la reinició antes.
	 */
	public function restart(): void {
		$this->refresh();
		$generation = $this->store->restart( $this->id(), $this->record['generation'], $this->record['started_at'] );
		if ( null === $generation ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->record = $this->store->find( $this->id() ) ?? throw new OperationRejected( 'not_found' );
		$this->slots  = self::build( $this->factory, $this->record, $this->record['started_at'] );
	}

	/** Termina: borra solo el mundo de esta ejecución. Sus callbacks pendientes dejan de aceptarse. */
	public function end(): void {
		$this->store->delete( $this->id() );
	}

	/**
	 * Crea el sello que un trabajo o proveedor falso devolverá más tarde.
	 *
	 * @param string $purpose Propósito (`^[a-z0-9_.:-]{1,64}$`).
	 * @param string $nonce Identificador del trabajo (mismo patrón).
	 * @throws OperationRejected Si los argumentos son inválidos.
	 */
	public function callback( string $purpose, string $nonce ): string {
		$this->refresh();
		return 'cb.' . $this->id() . '.' . $this->record['generation'] . '.' . $this->mac( $this->record['generation'], $purpose, $nonce );
	}

	/**
	 * Decide si un callback sigue vigente: misma ejecución, misma generación, no terminada ni caducada.
	 *
	 * @param string $token Sello devuelto por `callback()`.
	 * @param string $purpose Propósito con el que se creó.
	 * @param string $nonce Identificador con el que se creó.
	 */
	public function accept( string $token, string $purpose, string $nonce ): bool {
		try {
			$this->refresh();
			$parts = explode( '.', $token );
			return 4 === count( $parts ) && 'cb' === $parts[0] && $parts[1] === $this->id() && ctype_digit( $parts[2] )
				&& (int) $parts[2] === $this->record['generation'] && hash_equals( $this->mac( (int) $parts[2], $purpose, $nonce ), $parts[3] );
		} catch ( OperationRejected ) {
			return false;
		}
	}

	/**
	 * Aplica un comando de forma idempotente.
	 *
	 * @param array<string,mixed> $data Datos del comando.
	 * @return array<string,mixed>
	 * @throws OperationRejected Según el contrato de `submit()`.
	 */
	private function commit( string $event_id, int $expected_version, string $role, string $kind, array $data, ?Closure $effect, ?int $seconds ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,80}$/D', $event_id ) || $expected_version < 0 || ! self::clean( $data, 0 ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$json = json_encode( self::canonical( $data ), JSON_UNESCAPED_UNICODE );
		if ( false === $json || strlen( $json ) > 4096 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$this->refresh();
		$this->guard();
		$clock = $this->clock();
		$now   = $clock->now();
		$next  = null === $seconds ? null : self::stamp( $now->modify( '+' . $seconds . ' seconds' ) );
		$event = array(
			'event_id' => $event_id,
			'hash'     => hash( 'sha256', $role . '|' . $kind . '|' . $json ),
			'role'     => $role,
			'kind'     => $kind,
			'at'       => self::stamp( $now ),
			'data'     => $data,
		);
		$put   = $this->store->append( $this->id(), $this->record['generation'], $expected_version, $event, $next );
		switch ( $put['status'] ) {
			case 'replayed':
				return $this->view( $put['event'] ?? $event, true );
			case 'stored':
				break;
			case 'gone':
				throw new OperationRejected( 'not_found' );
			default:
				throw new OperationRejected( 'conflict' );
		}
		if ( null !== $next ) {
			( $this->slots['clock']['set'] )( new DateTimeImmutable( $next ) );
		}
		$event['version'] = $put['version'];
		$result           = null === $seconds ? array() : array( 'seconds' => $seconds );
		$failure          = null;
		if ( null !== $effect ) {
			try {
				$result = $effect( array_map( static fn( array $slot ): object => $slot['adapter'], $this->slots ), $event );
			} catch ( Throwable ) {
				$failure = array( 'error' => 'effect_failed' );
			}
		}
		$this->guard();
		$event['result'] = $failure ?? $result;
		$this->store->settle( $this->id(), $this->record['generation'], $event_id, $event['result'] );
		$event['settled'] = true;
		$this->record['version'] = $put['version'];
		$this->record['now']     = $next ?? $this->record['now'];
		if ( null !== $failure ) {
			throw new OperationRejected( 'effect_failed' );
		}
		return $this->view( $event, false );
	}

	/**
	 * Un intento de red o un adaptador no simulado detiene la ejecución y borra su mundo.
	 *
	 * @throws OperationRejected `isolation_failure`.
	 */
	private function guard(): void {
		if ( (int) ( $this->slots['network']['effects'] )() > 0 ) {
			$this->end();
			throw new OperationRejected( 'isolation_failure' );
		}
	}

	/**
	 * Relee el registro. Detecta ejecución borrada, caducada o de otra generación.
	 *
	 * @throws OperationRejected `not_found`, `expired` o `conflict` si otro proceso reinició.
	 */
	private function refresh(): void {
		$record = $this->store->find( $this->id() );
		if ( null === $record ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( self::stamp( $this->real->now() ) >= $record['expires_at'] ) {
			$this->store->delete( $this->id() );
			throw new OperationRejected( 'expired' );
		}
		if ( $record['generation'] !== $this->record['generation'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->record = $record;
	}

	/** Reloj virtual del mundo. */
	private function clock(): Clock {
		$clock = $this->slots['clock']['adapter'];
		return $clock instanceof Clock ? $clock : throw new OperationRejected( 'simulation_unavailable' );
	}

	/**
	 * Vista pública de un evento.
	 *
	 * @param array<string,mixed> $event Evento guardado.
	 * @return array<string,mixed>
	 */
	private function view( array $event, bool $replayed ): array {
		return array(
			'event_id' => $event['event_id'],
			'version'  => $event['version'] ?? $this->record['version'],
			'now'      => $this->record['now'],
			'role'     => $event['role'],
			'kind'     => $event['kind'],
			'at'       => $event['at'],
			'replayed' => $replayed,
			'pending'  => ! ( $event['settled'] ?? true ),
			'result'   => $event['result'] ?? null,
		);
	}

	/** Sello del callback ligado a ejecución, generación, propósito e identificador. */
	private function mac( int $generation, string $purpose, string $nonce ): string {
		if ( 1 !== preg_match( '/^[a-z0-9_.:-]{1,64}$/D', $purpose ) || 1 !== preg_match( '/^[a-z0-9_.:-]{1,64}$/D', $nonce ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return substr( hash_hmac( 'sha256', $this->id() . '|' . $generation . '|' . $purpose . '|' . $nonce, $this->record['secret'] ), 0, 32 );
	}

	/**
	 * Construye y valida los adaptadores. Aborta antes de arrancar si falta uno o alguno no es simulado.
	 *
	 * @param array<string,mixed> $record Registro de la ejecución.
	 * @return array<string,array<string,mixed>>
	 * @throws OperationRejected `simulation_unavailable`.
	 */
	private static function build( Closure $factory, array $record, string $now ): array {
		try {
			$slots = $factory(
				array(
					'run_id'     => $record['run_id'],
					'site'       => $record['site'],
					'actor'      => $record['actor'],
					'seed'       => $record['seed'],
					'timezone'   => $record['timezone'],
					'generation' => $record['generation'],
					'start'      => $record['started_at'],
					'now'        => $now,
				)
			);
		} catch ( Throwable ) {
			throw new OperationRejected( 'simulation_unavailable' );
		}
		if ( ! is_array( $slots ) || array_diff( self::SLOTS, array_keys( $slots ) ) || array_diff( array_keys( $slots ), self::SLOTS ) ) {
			throw new OperationRejected( 'simulation_unavailable' );
		}
		foreach ( $slots as $name => $slot ) {
			if ( ! is_array( $slot ) || true !== ( $slot['simulated'] ?? null ) || ! is_object( $slot['adapter'] ?? null ) || ! ( $slot['effects'] ?? null ) instanceof Closure ) {
				throw new OperationRejected( 'simulation_unavailable' );
			}
		}
		if ( ! $slots['clock']['adapter'] instanceof Clock || ! ( $slots['clock']['set'] ?? null ) instanceof Closure ) {
			throw new OperationRejected( 'simulation_unavailable' );
		}
		return $slots;
	}

	/**
	 * Rechaza destinos reales, URLs, rutas y archivos libres, y limita la profundidad.
	 *
	 * @param mixed $value Valor del comando.
	 */
	private static function clean( mixed $value, int $depth ): bool {
		if ( $depth > 4 ) {
			return false;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( ( is_string( $key ) && ! self::clean( $key, $depth + 1 ) ) || ! self::clean( $item, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		if ( is_string( $value ) ) {
			return 1 !== preg_match( '#(?:^|[^a-z])[a-z][a-z0-9+.-]*://|^\s*(?:/|\\\\|~|[a-z]:[\\\\/])|\.\./|\.\.\\\\|\\x00|(?:^|[\s,;])www\.|(?:^|\s)(?:file|data|javascript|php|phar):#iu', $value );
		}
		return null === $value || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * Ordena las claves para que el mismo cuerpo dé siempre la misma huella.
	 *
	 * @param mixed $value Valor.
	 */
	private static function canonical( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( self::class, 'canonical' ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/** Hora en el formato persistido. */
	private static function stamp( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::FORMAT );
	}
}
