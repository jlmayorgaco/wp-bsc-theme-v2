<?php
/**
 * Almacén persistente de las ejecuciones de ensayo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Simulation;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\SimulationStore;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Guarda cada ejecución en dos filas propias de la tabla de opciones, con prefijo `bsc_chat_sim_`:
 *
 * - `bsc_chat_sim_r_<run_id>`: JSON con el registro, los eventos y el tope duro de vida.
 * - `bsc_chat_sim_x_<run_id>`: `<caducidad UTC de 20 caracteres>|<sitio>|<actor>`. Renovarla es una sola sentencia atómica y
 *   no pisa los eventos que otra petición esté escribiendo.
 *
 * No toca pedidos, clientas, productos, hilos ni ninguna tabla comercial del chat. Las escrituras que cambian eventos leen la
 * fila con `FOR UPDATE`: dentro de la transacción del comando (RequestGuard) otra petición espera hasta el commit y ve el
 * estado ya confirmado. Caduca por inactividad (`IDLE`, 30 min) y por un tope duro (`HARD`) aunque haya actividad continua.
 *
 * Las lecturas renuevan la caducidad como mucho una vez por minuto; una ejecución ya caducada no se renueva nunca.
 */
final class PersistentStore implements SimulationStore {
	/** Segundos de inactividad tras los cuales una ejecución caduca. */
	public const IDLE = 1800;
	/** Vida máxima, con o sin actividad. */
	public const HARD = 14400;
	/** Eventos por generación. */
	public const MAX_EVENTS = 500;
	/** Entradas que conserva la bitácora. */
	public const AUDIT_MAX = 200;
	/** Formato de hora persistida (igual que `Run::FORMAT`). */
	private const FORMAT = 'Y-m-d\TH:i:s\Z';
	private const RUN    = 'bsc_chat_sim_r_';
	private const EXPIRY = 'bsc_chat_sim_x_';
	private const AUDIT  = 'bsc_chat_sim_audit';

	/** @var string */
	private readonly string $table;

	/**
	 * Vincula la conexión y el reloj real (solo para caducar).
	 *
	 * @param wpdb  $db Conexión compartida con el guardia de comandos: así comparten transacción.
	 * @param Clock $real Reloj real.
	 * @throws InvalidArgumentException Si la tabla de opciones no tiene un nombre válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly Clock $real ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', (string) $db->options ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->table = (string) $db->options;
	}

	/** {@inheritDoc} */
	public function create( array $run ): bool {
		$id = $this->id( (string) ( $run['run_id'] ?? '' ) );
		if ( null === $id || 1 !== preg_match( '/^[a-z0-9._-]{1,64}$/D', (string) $run['site'] ) || (int) $run['actor'] < 1 ) {
			return false;
		}
		$expires = (string) $run['expires_at'];
		unset( $run['expires_at'] );
		$state = array(
			'record'     => $run,
			'events'     => array(),
			'hard_until' => $this->stamp( $this->real->now()->modify( '+' . self::HARD . ' seconds' ) ),
		);
		if ( 1 !== $this->insert( self::RUN . $id, $this->encode( $state ) ) ) {
			return false;
		}
		if ( 1 !== $this->insert( self::EXPIRY . $id, $expires . '|' . $run['site'] . '|' . (int) $run['actor'] ) ) {
			$this->remove( self::RUN . $id );
			return false;
		}
		return true;
	}

	/** {@inheritDoc} */
	public function find( string $run_id ): ?array {
		$id = $this->id( $run_id );
		if ( null === $id ) {
			return null;
		}
		$state  = $this->state( self::RUN . $id, false );
		$expiry = $this->read( self::EXPIRY . $id, false );
		if ( null === $state || null === $expiry || strlen( $expiry ) < 21 ) {
			return null;
		}
		$expires = substr( $expiry, 0, 20 );
		$hard    = (string) $state['hard_until'];
		$now     = $this->stamp( $this->real->now() );
		if ( $now < $expires && $now < $hard ) {
			$next = min( $this->stamp( $this->real->now()->modify( '+' . self::IDLE . ' seconds' ) ), $hard );
			if ( strcmp( $next, $expires ) > 0 && ( $this->seconds( $next ) - $this->seconds( $expires ) ) >= 60 ) {
				// Sentencia única y condicional: dos lecturas a la vez no retroceden la caducidad ni tocan los eventos.
				$this->write(
					$this->db->prepare( "UPDATE `{$this->table}` SET option_value = CONCAT(%s, SUBSTRING(option_value, 21)) WHERE option_name = %s AND LEFT(option_value, 20) < %s", $next, self::EXPIRY . $id, $next )
				);
				$expires = $next;
			}
		}
		$record               = $state['record'];
		$record['expires_at'] = min( $expires, $hard );
		return $this->typed( $record );
	}

	/** {@inheritDoc} */
	public function restart( string $run_id, int $from, string $now ): ?int {
		$id    = $this->id( $run_id );
		$state = null === $id ? null : $this->state( self::RUN . $id, true );
		if ( null === $id || null === $state || (int) $state['record']['generation'] !== $from ) {
			return null;
		}
		$state['record']['generation'] = $from + 1;
		$state['record']['version']    = 0;
		$state['record']['now']        = $now;
		$state['events']               = array();
		$this->save( $id, $state );
		return $from + 1;
	}

	/** {@inheritDoc} */
	public function append( string $run_id, int $generation, int $expected_version, array $event, ?string $now ): array {
		$id    = $this->id( $run_id );
		$state = null === $id ? null : $this->state( self::RUN . $id, true );
		if ( null === $id || null === $state || (int) $state['record']['generation'] !== $generation ) {
			return array(
				'status'  => 'gone',
				'event'   => null,
				'version' => 0,
			);
		}
		$version = (int) $state['record']['version'];
		foreach ( $state['events'] as $known ) {
			if ( $known['event_id'] === $event['event_id'] ) {
				return array(
					'status'  => hash_equals( (string) $known['hash'], (string) $event['hash'] ) ? 'replayed' : 'conflict',
					'event'   => $known,
					'version' => $version,
				);
			}
		}
		if ( $expected_version !== $version || count( $state['events'] ) >= self::MAX_EVENTS ) {
			return array(
				'status'  => 'stale',
				'event'   => null,
				'version' => $version,
			);
		}
		++$version;
		$state['record']['version'] = $version;
		if ( null !== $now ) {
			$state['record']['now'] = $now;
		}
		$state['events'][] = $event + array(
			'version' => $version,
			'result'  => null,
			'settled' => false,
		);
		$this->save( $id, $state );
		return array(
			'status'  => 'stored',
			'event'   => null,
			'version' => $version,
		);
	}

	/** {@inheritDoc} */
	public function settle( string $run_id, int $generation, string $event_id, array $result ): bool {
		$id    = $this->id( $run_id );
		$state = null === $id ? null : $this->state( self::RUN . $id, true );
		if ( null === $id || null === $state || (int) $state['record']['generation'] !== $generation ) {
			return false;
		}
		foreach ( $state['events'] as $index => $known ) {
			if ( $known['event_id'] === $event_id ) {
				$state['events'][ $index ]['result']  = $result;
				$state['events'][ $index ]['settled'] = true;
				$this->save( $id, $state );
				return true;
			}
		}
		return false;
	}

	/** {@inheritDoc} */
	public function events( string $run_id, int $after ): array {
		$id    = $this->id( $run_id );
		$state = null === $id ? null : $this->state( self::RUN . $id, false );
		if ( null === $state ) {
			return array();
		}
		return array_values( array_filter( $state['events'], static fn( array $event ): bool => (int) $event['version'] > $after ) );
	}

	/** {@inheritDoc} */
	public function delete( string $run_id ): bool {
		$id = $this->id( $run_id );
		if ( null === $id ) {
			return false;
		}
		$had = $this->remove( self::RUN . $id );
		$this->remove( self::EXPIRY . $id );
		return $had;
	}

	/** {@inheritDoc} */
	public function sweep( string $site, string $now ): int {
		$count = 0;
		foreach ( $this->expiries() as $id => $row ) {
			if ( $row['site'] === $site && $row['expires_at'] <= $now && $this->delete( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Ejecuciones vigentes de una persona en un sitio.
	 *
	 * @param string $site Sitio.
	 * @param int    $actor Persona.
	 * @return list<array{run_id:string,expires_at:string}>
	 */
	public function runs_of( string $site, int $actor ): array {
		$now = $this->stamp( $this->real->now() );
		$out = array();
		foreach ( $this->expiries() as $id => $row ) {
			if ( $row['site'] === $site && $row['actor'] === $actor && $row['expires_at'] > $now ) {
				$out[] = array(
					'run_id'     => $id,
					'expires_at' => $row['expires_at'],
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( $a['run_id'], $b['run_id'] ) );
		return $out;
	}

	/**
	 * Añade una entrada a la bitácora de la simulación. Sin textos, sin datos de clientas y sin secretos.
	 *
	 * @param int    $actor Persona.
	 * @param string $operation Operación (`^[a-z_]{1,24}$`).
	 * @param string $run_id Ejecución, o cadena vacía.
	 * @param int    $version Versión resultante.
	 * @param string $outcome Resultado (`^[a-z_]{1,24}$`).
	 * @throws InvalidArgumentException Si algún campo no cumple el formato.
	 */
	public function audit( int $actor, string $operation, string $run_id, int $version, string $outcome ): void {
		if ( $actor < 1 || $version < 0 || 1 !== preg_match( '/^[a-z_]{1,24}$/D', $operation ) || 1 !== preg_match( '/^[a-z_]{1,24}$/D', $outcome )
			|| ( '' !== $run_id && null === $this->id( $run_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_audit_entry' );
		}
		$this->insert( self::AUDIT, '[]' );
		$raw  = $this->read( self::AUDIT, true );
		$list = null === $raw ? array() : json_decode( $raw, true );
		$list = is_array( $list ) ? $list : array();
		$list[] = array(
			'at'      => $this->stamp( $this->real->now() ),
			'actor'   => $actor,
			'op'      => $operation,
			'run'     => $run_id,
			'version' => $version,
			'outcome' => $outcome,
		);
		$list = array_slice( $list, -self::AUDIT_MAX );
		$this->write( $this->db->prepare( "UPDATE `{$this->table}` SET option_value = %s WHERE option_name = %s", $this->encode( $list ), self::AUDIT ) );
	}

	/**
	 * Bitácora vigente, de la más antigua a la más reciente.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function audit_log(): array {
		$raw  = $this->read( self::AUDIT, false );
		$list = null === $raw ? array() : json_decode( $raw, true );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/**
	 * Caducidades de todas las ejecuciones: `run_id => {site, actor, expires_at}`.
	 *
	 * @return array<string,array{site:string,actor:int,expires_at:string}>
	 */
	private function expiries(): array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT option_name, option_value FROM `{$this->table}` WHERE option_name LIKE %s", 'bsc\\_chat\\_sim\\_x\\_%' ),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id    = substr( (string) $row['option_name'], strlen( self::EXPIRY ) );
			$parts = explode( '|', (string) $row['option_value'] );
			if ( null === $this->id( $id ) || 3 !== count( $parts ) || strlen( $parts[0] ) !== 20 ) {
				continue;
			}
			$out[ $id ] = array(
				'site'       => $parts[1],
				'actor'      => (int) $parts[2],
				'expires_at' => $parts[0],
			);
		}
		return $out;
	}

	/**
	 * Identificador válido de ejecución.
	 *
	 * @param string $run_id Valor recibido.
	 */
	private function id( string $run_id ): ?string {
		return 1 === preg_match( '/^sim_[0-9a-f]{32}$/D', $run_id ) ? $run_id : null;
	}

	/**
	 * Registro con los tipos que espera `Run`.
	 *
	 * @param array<string,mixed> $record Registro leído.
	 * @return array<string,mixed>
	 */
	private function typed( array $record ): array {
		foreach ( array( 'actor', 'seed', 'generation', 'version' ) as $field ) {
			$record[ $field ] = (int) $record[ $field ];
		}
		return $record;
	}

	/**
	 * Estado de una ejecución.
	 *
	 * @param string $name Nombre de la fila.
	 * @param bool   $lock Si se bloquea la fila hasta el commit de la transacción actual.
	 * @return array{record:array<string,mixed>,events:list<array<string,mixed>>,hard_until:string}|null
	 */
	private function state( string $name, bool $lock ): ?array {
		$raw   = $this->read( $name, $lock );
		$state = null === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $state ) || ! isset( $state['record'], $state['events'], $state['hard_until'] ) || ! is_array( $state['record'] ) || ! is_array( $state['events'] ) ) {
			return null;
		}
		$state['record'] = $this->typed( $state['record'] );
		return $state;
	}

	/**
	 * Guarda el estado completo de una ejecución.
	 *
	 * @param string              $id Identificador.
	 * @param array<string,mixed> $state Estado.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function save( string $id, array $state ): void {
		$this->write( $this->db->prepare( "UPDATE `{$this->table}` SET option_value = %s WHERE option_name = %s", $this->encode( $state ), self::RUN . $id ) );
	}

	/**
	 * Lee una fila, con bloqueo opcional.
	 *
	 * @param string $name Nombre de la opción.
	 * @param bool   $lock Si se añade FOR UPDATE.
	 */
	private function read( string $name, bool $lock ): ?string {
		$value = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM `{$this->table}` WHERE option_name = %s" . ( $lock ? ' FOR UPDATE' : '' ), $name ) );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Inserta una fila sin pisar una existente. Sin carga automática.
	 *
	 * @param string $name Nombre de la opción.
	 * @param string $value Valor.
	 * @return int Filas insertadas.
	 */
	private function insert( string $name, string $value ): int {
		$done = $this->db->query( $this->db->prepare( "INSERT IGNORE INTO `{$this->table}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		return is_int( $done ) ? $done : 0;
	}

	/**
	 * Borra una fila.
	 *
	 * @param string $name Nombre de la opción.
	 */
	private function remove( string $name ): bool {
		$done = $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table}` WHERE option_name = %s", $name ) );
		return is_int( $done ) && $done > 0;
	}

	/**
	 * Ejecuta una escritura obligatoria.
	 *
	 * @param string $sql Sentencia preparada.
	 * @throws RuntimeException Si falla.
	 */
	private function write( string $sql ): void {
		if ( false === $this->db->query( $sql ) ) {
			throw new RuntimeException( 'simulation_store_write_failed' );
		}
	}

	/**
	 * JSON canónico.
	 *
	 * @param mixed $value Valor.
	 * @throws RuntimeException Si no se puede codificar.
	 */
	private function encode( mixed $value ): string {
		$json = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new RuntimeException( 'simulation_store_encode_failed' );
		}
		return $json;
	}

	/**
	 * Hora en el formato persistido.
	 *
	 * @param \DateTimeImmutable $time Instante.
	 */
	private function stamp( \DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::FORMAT );
	}

	/**
	 * Segundos desde la época de una hora persistida.
	 *
	 * @param string $stamp Hora.
	 */
	private function seconds( string $stamp ): int {
		return ( new \DateTimeImmutable( $stamp, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}
}
