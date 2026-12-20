<?php
/**
 * Adaptador REST de las ejecuciones de simulación aislada (SIM02).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Infrastructure\Simulation\PersistentStore;
use BSC\Chat\Infrastructure\Simulation\ScenarioData;
use BSC\Chat\Infrastructure\Simulation\SeedShop;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\SimulationStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Seis operaciones fijas sobre `Run`: escenarios, crear, leer con cursor, evento, adelanto y borrar.
 *
 * Todo ocurre en el mundo de ensayo de la ejecución (adaptadores falsos de `World`): este controlador no recibe el catálogo, los
 * pedidos, las clientas ni los transportes del sitio, y por eso no puede tocarlos. La capacidad `bsc_chat_simulate` y el ámbito
 * los resuelve `Routes` antes de llegar aquí (SEC05); la ejecución es siempre del actor autenticado: otra persona recibe el mismo
 * 404 que ante una ejecución inexistente o caducada. El rol del ejercicio describe la vista y nunca amplía permisos de WordPress.
 */
final class SimulationController implements RouteHandler {
	/** Semilla por omisión (SIMULACION.md). */
	public const DEFAULT_SEED = 42;
	/** Ejecuciones vivas por persona. */
	public const MAX_RUNS = 3;
	/** Mayor adelanto de una sola orden: un año. */
	public const MAX_ADVANCE = 31622400;

	/**
	 * Escenarios disponibles. `size` es el tamaño de la tienda ficticia de SIM08.
	 *
	 * @var array<string,array{title:string,size:string,summary:string}>
	 */
	public const SCENARIOS = array(
		'tienda_minima'   => array(
			'title'   => 'Tienda ficticia mínima',
			'size'    => 'min',
			'summary' => '8 perfiles, un mes de actividad y 12 productos.',
		),
		'tienda_completa' => array(
			'title'   => 'Tienda ficticia completa',
			'size'    => 'full',
			'summary' => '50 perfiles, seis meses de actividad y 24 productos.',
		),
	);

	/**
	 * Eventos permitidos: roles que pueden enviarlos y si llevan un guion de la tienda ficticia.
	 *
	 * @var array<string,array{roles:list<string>,script:bool}>
	 */
	public const KINDS = array(
		'customer_message'  => array(
			'roles'  => array( 'customer' ),
			'script' => true,
		),
		'agent_reply'       => array(
			'roles'  => array( 'agent', 'supervisor' ),
			'script' => true,
		),
		'agent_note'        => array(
			'roles'  => array( 'agent', 'supervisor' ),
			'script' => true,
		),
		'take_thread'       => array(
			'roles'  => array( 'agent', 'supervisor' ),
			'script' => false,
		),
		'release_thread'    => array(
			'roles'  => array( 'agent', 'supervisor' ),
			'script' => false,
		),
		'supervisor_review' => array(
			'roles'  => array( 'supervisor' ),
			'script' => false,
		),
	);

	/** @var array<string,list<string>> Hilos de la tienda ficticia por semilla, hora, zona y tamaño. */
	private array $threads = array();

	/**
	 * Fija el ámbito y las dependencias. Ninguna es del catálogo, de los pedidos ni de los canales reales.
	 *
	 * @param SimulationStore $store Almacén aislado de las ejecuciones.
	 * @param Closure         $factory Fábrica de los nueve adaptadores falsos: (array $scope) => array.
	 * @param Clock           $real Reloj real, solo para caducar y para el día de arranque.
	 * @param Closure         $runs_of Ejecuciones vivas de la persona: (int $actor) => list<array{run_id,expires_at}>.
	 * @param Closure         $audit Bitácora: (int $actor, string $operation, string $run_id, int $version, string $outcome) => void.
	 * @param string          $site Identificador del sitio.
	 * @param string          $timezone Zona horaria de la tienda.
	 * @param int             $account Cuenta autorizada.
	 * @param int             $team Equipo autorizado.
	 * @param string          $channel Canal que acota la autorización.
	 */
	public function __construct(
		private readonly SimulationStore $store,
		private readonly Closure $factory,
		private readonly Clock $real,
		private readonly Closure $runs_of,
		private readonly Closure $audit,
		private readonly string $site,
		private readonly string $timezone,
		private readonly int $account,
		private readonly int $team,
		private readonly string $channel
	) {}

	/**
	 * Ámbito fijo: la simulación no pertenece a un hilo.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @return array{account:int,team:int,channel:string,assignee:int|null}
	 */
	public function scope( int $actor, array $params, array $body ): array {
		return array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
	}

	/**
	 * Escenarios, eventos permitidos, límites y ejecuciones vivas de la persona.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function scenarios( int $actor, array $params, array $body, array $query ): array {
		$this->sweep();
		$scenarios = array();
		foreach ( self::SCENARIOS as $id => $scenario ) {
			$scenarios[] = array( 'id' => $id ) + $scenario + array( 'default_seed' => self::DEFAULT_SEED );
		}
		$events = array();
		foreach ( self::KINDS as $kind => $rule ) {
			$events[] = array( 'kind' => $kind ) + $rule;
		}
		return array(
			'scenarios' => $scenarios,
			'events'    => $events,
			'scripts'   => array_keys( ScenarioData::SCRIPTS ),
			'limits'    => array(
				'idle_seconds'     => PersistentStore::IDLE,
				'max_seconds'      => PersistentStore::HARD,
				'max_events'       => PersistentStore::MAX_EVENTS,
				'max_runs'         => self::MAX_RUNS,
				'max_advance'      => self::MAX_ADVANCE,
				'max_seed'         => Run::MAX_SEED,
				'default_seed'     => self::DEFAULT_SEED,
			),
			'runs'      => ( $this->runs_of )( $actor ),
		);
	}

	/**
	 * Crea una ejecución y carga la tienda ficticia del escenario.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws Errors Si la persona ya tiene el máximo de ejecuciones.
	 */
	public function create( int $actor, array $params, array $body, array $query ): array {
		$scenario = self::SCENARIOS[ $body['scenario'] ?? '' ] ?? throw new Errors( 'invalid_request' );
		$seed     = (int) ( $body['seed'] ?? self::DEFAULT_SEED );
		$this->sweep();
		if ( count( ( $this->runs_of )( $actor ) ) >= self::MAX_RUNS ) {
			throw new Errors( 'rate_limited' );
		}
		$zone  = new DateTimeZone( $this->timezone );
		$start = $this->real->now()->setTimezone( $zone )->setTime( 9, 0 );
		$run   = Run::start( $this->store, $this->factory, $this->real, $this->site, $actor, $seed, $this->timezone, $start, PersistentStore::IDLE );
		try {
			$loaded = SeedShop::load( $run, $scenario['size'] );
		} catch ( Throwable $error ) {
			// Una ejecución a medias no se deja viva: se borra solo su mundo.
			$run->end();
			throw $error;
		}
		( $this->audit )( $actor, 'create', $run->id(), (int) $loaded['event']['version'], 'created' );
		return array(
			'run'          => $run->describe(),
			'scenario'     => $body['scenario'],
			'content_hash' => $loaded['content_hash'],
			'world'        => $loaded['world'],
			'events'       => array( $loaded['event'] ),
			'cursor'       => (int) $loaded['event']['version'],
		);
	}

	/**
	 * Lee el estado público y los eventos posteriores al cursor.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores (`run_id`).
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta (`after`).
	 * @return array<string,mixed>
	 */
	public function read( int $actor, array $params, array $body, array $query ): array {
		$run    = $this->open( (string) ( $params['run_id'] ?? '' ), $actor );
		$after  = (int) ( $query['after'] ?? 0 );
		$events = $run->events( $after );
		$cursor = array() === $events ? $after : (int) end( $events )['version'];
		return array(
			'run'    => $run->describe(),
			'events' => $events,
			'cursor' => $cursor,
		);
	}

	/**
	 * Registra un evento del ejercicio. Misma clave y cuerpo devuelven el resultado original.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores (`run_id`).
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el evento no corresponde al rol o a los datos de la tienda ficticia.
	 */
	public function event( int $actor, array $params, array $body, array $query ): array {
		$run  = $this->open( (string) ( $params['run_id'] ?? '' ), $actor );
		$kind = (string) $body['kind'];
		$rule = self::KINDS[ $kind ] ?? throw new OperationRejected( 'invalid_request' );
		$data = array();
		foreach ( array( 'thread', 'script' ) as $field ) {
			if ( isset( $body[ $field ] ) ) {
				$data[ $field ] = (string) $body[ $field ];
			}
		}
		if ( ! in_array( $body['role'], $rule['roles'], true ) || ! isset( $data['thread'] ) || $rule['script'] !== isset( $data['script'] )
			|| ( isset( $data['script'] ) && ! isset( ScenarioData::SCRIPTS[ $data['script'] ] ) )
			|| ! in_array( $data['thread'], $this->thread_ids( $run ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$lines = isset( $data['script'] ) ? count( ScenarioData::SCRIPTS[ $data['script'] ] ) : 0;
		$view  = $run->submit(
			(string) $body['event_id'],
			(int) $body['expected_version'],
			(string) $body['role'],
			$kind,
			$data,
			static fn( array $slots, array $event ): array => $data + array( 'lines' => $lines )
		);
		( $this->audit )( $actor, 'event', $run->id(), (int) $view['version'], true === $view['replayed'] ? 'replayed' : 'accepted' );
		return array(
			'event' => $view,
			'run'   => $run->describe(),
		);
	}

	/**
	 * Adelanta el reloj virtual. Es un evento más: se deduplica y nunca retrocede.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores (`run_id`).
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 */
	public function advance( int $actor, array $params, array $body, array $query ): array {
		$run  = $this->open( (string) ( $params['run_id'] ?? '' ), $actor );
		$view = $run->advance( (string) $body['event_id'], (int) $body['expected_version'], (int) $body['seconds'] );
		( $this->audit )( $actor, 'advance', $run->id(), (int) $view['version'], true === $view['replayed'] ? 'replayed' : 'accepted' );
		return array(
			'event' => $view,
			'run'   => $run->describe(),
		);
	}

	/**
	 * Borra solo el mundo de esta ejecución. Repetir da el mismo estado final: `deleted` falso si ya no existía o no es de la persona.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $params Marcadores (`run_id`).
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si falta la confirmación.
	 */
	public function delete( int $actor, array $params, array $body, array $query ): array {
		if ( true !== ( $body['confirm'] ?? null ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$id = (string) ( $params['run_id'] ?? '' );
		try {
			$run = $this->open( $id, $actor );
		} catch ( Errors ) {
			return array(
				'run_id'  => $id,
				'deleted' => false,
			);
		}
		$version = (int) $run->describe()['version'];
		$run->end();
		( $this->audit )( $actor, 'delete', $id, $version, 'deleted' );
		return array(
			'run_id'  => $id,
			'deleted' => true,
		);
	}

	/**
	 * Retoma la ejecución de la persona. Ajena, inexistente, borrada o caducada dan el mismo 404.
	 *
	 * @param string $run_id Identificador opaco.
	 * @param int    $actor Persona.
	 * @throws Errors `not_found`.
	 */
	private function open( string $run_id, int $actor ): Run {
		try {
			return Run::resume( $this->store, $this->factory, $this->real, $run_id, $this->site, $actor );
		} catch ( OperationRejected $error ) {
			throw 'not_found' === $error->reason || 'expired' === $error->reason ? new Errors( 'not_found' ) : $error;
		}
	}

	/** Borra las ejecuciones caducadas del sitio. */
	private function sweep(): void {
		Run::sweep( $this->store, $this->real, $this->site );
	}

	/**
	 * Identificadores de hilo de la tienda ficticia de esta ejecución.
	 *
	 * El tamaño sale del evento `seed.<tamaño>.g<generación>` con el que se creó el mundo; la semilla, la hora y la zona, del
	 * registro. Nada procede del cuerpo ni de la tienda real.
	 *
	 * @param Run $run Ejecución viva.
	 * @return list<string>
	 * @throws OperationRejected Si el mundo no se cargó.
	 */
	private function thread_ids( Run $run ): array {
		$events = $run->events( 0 );
		$size   = 1 === preg_match( '/^seed\.(min|full)\.g[0-9]+$/D', (string) ( $events[0]['event_id'] ?? '' ), $found ) ? $found[1] : null;
		if ( null === $size ) {
			throw new OperationRejected( 'conflict' );
		}
		$info = $run->describe();
		$key  = $info['seed'] . '|' . $info['started_at'] . '|' . $info['timezone'] . '|' . $size;
		if ( ! isset( $this->threads[ $key ] ) ) {
			$data                  = SeedShop::generate( $info['seed'], new DateTimeImmutable( $info['started_at'] ), $info['timezone'], $size );
			$this->threads[ $key ] = array_values( array_map( 'strval', array_column( $data['threads'], 'id' ) ) );
		}
		return $this->threads[ $key ];
	}
}
