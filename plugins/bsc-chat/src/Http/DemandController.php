<?php
/**
 * Adaptador REST de demanda perdida y objeciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Application\Analytics\LostDemand;
use BSC\Chat\Application\Analytics\ObjectionReport;
use BSC\Chat\Ports\Clock;
use InvalidArgumentException;
use Throwable;

/**
 * Dos lecturas de solo agregados (NEG09): `GET /demand/lost` y `GET /demand/objections`. Ambas devuelven `{periods:[...]}` con uno a
 * trece períodos consecutivos. El acceso se comprueba para cada canal que cubre la respuesta, igual que en los reportes: sin
 * acceso a alguno, 403 y nunca una cifra parcial. Ninguna respuesta lleva textos de clientes, hilos ni episodios.
 */
final readonly class DemandController implements RouteHandler {
	public const READ         = 'bsc_chat_monitor';
	public const DEFAULT_DAYS = 7;

	/**
	 * Acceso de una persona a un canal.
	 *
	 * @var \Closure(int,string,string):bool
	 */
	private \Closure $allows;

	/**
	 * Inyecta los lectores y las reglas del equipo.
	 *
	 * @param LostDemand      $lost Demanda perdida.
	 * @param ObjectionReport $objections Objeciones.
	 * @param Clock           $clock Reloj UTC.
	 * @param callable        $allows `( int $actor, string $capability, string $channel ): bool`, con equipo y cuenta ya fijados.
	 * @param int             $account Cuenta autorizada.
	 * @param int             $team Equipo autorizado.
	 */
	public function __construct(
		private LostDemand $lost,
		private ObjectionReport $objections,
		private Clock $clock,
		callable $allows,
		private int $account,
		private int $team
	) {
		$this->allows = \Closure::fromCallable( $allows );
	}

	/**
	 * Ámbito para la capacidad de la ruta: el primer canal con acceso de lectura.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array{account:int,team:int,channel:string,assignee:null}
	 * @throws Errors Si no tiene acceso a ningún canal.
	 */
	public function scope( int $actor, array $params, array $body ): array {
		foreach ( BuildReport::CHANNELS as $channel ) {
			if ( ( $this->allows )( $actor, self::READ, $channel ) ) {
				return array(
					'account'  => $this->account,
					'team'     => $this->team,
					'channel'  => $channel,
					'assignee' => null,
				);
			}
		}
		throw new Errors( 'forbidden' );
	}

	/**
	 * Demanda perdida por período.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta: `from`, `until`, `days` y `channel`.
	 * @return array{periods:list<array<string,mixed>>}
	 * @throws Errors Si el rango o el acceso no son válidos.
	 */
	public function lost( int $actor, array $params, array $body, array $query = array() ): array {
		$channel = $query['channel'] ?? null;
		if ( null !== $channel && ( ! is_string( $channel ) || ! in_array( $channel, BuildReport::CHANNELS, true ) ) ) {
			throw new Errors( 'invalid_request' );
		}
		$filters = $this->filters( $actor, $query, null === $channel ? BuildReport::CHANNELS : array( $channel ), array( 'from', 'until', 'days', 'channel' ) );
		try {
			return array( 'periods' => $this->lost->periods( $filters['from'], $filters['until'], $filters['days'], $channel, $this->now() ) );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
	}

	/**
	 * Objeciones por período.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta: `from`, `until` y `days`.
	 * @return array{periods:list<array<string,mixed>>}
	 * @throws Errors Si el rango o el acceso no son válidos.
	 */
	public function objections( int $actor, array $params, array $body, array $query = array() ): array {
		$filters = $this->filters( $actor, $query, BuildReport::CHANNELS, array( 'from', 'until', 'days' ) );
		try {
			return array( 'periods' => $this->objections->periods( $filters['from'], $filters['until'], $filters['days'], $this->now() ) );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
	}

	/**
	 * Valida el rango y comprueba el acceso a cada canal cubierto.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $query Consulta.
	 * @param array               $channels Canales que cubre la respuesta.
	 * @param array               $accepted Claves de consulta admitidas.
	 * @phpstan-param list<string> $channels
	 * @phpstan-param list<string> $accepted
	 * @return array{from:string,until:string,days:int}
	 * @throws Errors Si algo no es válido o el acceso no alcanza.
	 */
	private function filters( int $actor, array $query, array $channels, array $accepted ): array {
		$day  = static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
		$days = $query['days'] ?? self::DEFAULT_DAYS;
		if ( array_diff( array_keys( $query ), $accepted ) || ! $day( $query['from'] ?? null ) || ! $day( $query['until'] ?? null )
			|| ! ( is_int( $days ) || ( is_string( $days ) && ctype_digit( $days ) ) ) || (int) $days < 1 || (int) $days > 92 ) {
			throw new Errors( 'invalid_request' );
		}
		foreach ( $channels as $each ) {
			if ( ! ( $this->allows )( $actor, self::READ, $each ) ) {
				throw new Errors( 'forbidden' );
			}
		}
		return array(
			'from'  => $query['from'],
			'until' => $query['until'],
			'days'  => (int) $days,
		);
	}

	/** Instante actual, UTC, con microsegundos. */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}
}
