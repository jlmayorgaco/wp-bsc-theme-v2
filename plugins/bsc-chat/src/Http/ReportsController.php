<?php
/**
 * Adaptador REST de los reportes agregados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Ports\Clock;
use InvalidArgumentException;
use Throwable;

/**
 * Dos operaciones de solo lectura sobre `/reports/{kind}`: consulta y exportación CSV. El ámbito (cuenta y equipo) lo fija el
 * módulo. El equipo y el canal se comprueban aquí para cada canal pedido, porque `RouteHandler::scope()` no ve la consulta:
 * pedir un canal sin acceso, o los dos cuando falta uno, es 403 y nunca un informe parcial. La exportación exige además un
 * permiso propio y deja una constancia de auditoría antes de entregar el archivo; si la constancia falla, no hay archivo.
 *
 * Las respuestas llevan solo cifras agregadas. Ni episodios, ni pedidos, ni personas, ni texto, ni tokens.
 */
final readonly class ReportsController implements RouteHandler {
	public const READ   = 'bsc_chat_monitor';
	public const EXPORT = 'bsc_chat_configure';

	/**
	 * Acceso de una persona a un canal.
	 *
	 * @var \Closure(int,string,string):bool
	 */
	private \Closure $allows;
	/**
	 * Constancia de auditoría de una exportación.
	 *
	 * @var \Closure(int,string,array<string,mixed>,int):void
	 */
	private \Closure $audit;

	/**
	 * Inyecta el caso de uso y las reglas del equipo.
	 *
	 * @param BuildReport $reports Consultas de reportes.
	 * @param Clock       $clock Reloj UTC.
	 * @param callable    $allows `( int $actor, string $capability, string $channel ): bool`, con el equipo y la cuenta ya fijados.
	 * @param callable    $audit `( int $actor, string $kind, array $filters, int $rows ): void`. Debe lanzar si no puede registrar.
	 * @param int         $account Cuenta autorizada.
	 * @param int         $team Equipo autorizado.
	 */
	public function __construct(
		private BuildReport $reports,
		private Clock $clock,
		callable $allows,
		callable $audit,
		private int $account,
		private int $team
	) {
		$this->allows = \Closure::fromCallable( $allows );
		$this->audit  = \Closure::fromCallable( $audit );
	}

	/**
	 * Ámbito para la capacidad de la ruta: el primer canal de reportes al que el actor tiene acceso de lectura.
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
	 * Un reporte.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `kind`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta: `from`, `until` y `channel`.
	 * @return array<string,mixed>
	 * @throws Errors Si el tipo, el período o el acceso no son válidos.
	 */
	public function get( int $actor, array $params, array $body, array $query = array() ): array {
		$filters = $this->filters( $actor, $params, $query, self::READ );
		try {
			return $this->reports->build( $filters['kind'], $filters['from'], $filters['until'], $filters['channels'], $this->now() );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
	}

	/**
	 * Exporta el reporte como CSV agregado, con auditoría.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `kind`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array{filename:string,content_type:string,rows:int,csv:string}
	 * @throws Errors Si no hay permiso, el período no es válido o no se pudo auditar.
	 */
	public function export( int $actor, array $params, array $body, array $query = array() ): array {
		$filters = $this->filters( $actor, $params, $query, self::EXPORT );
		try {
			$file = $this->reports->export( $filters['kind'], $filters['from'], $filters['until'], $filters['channels'], $this->now() );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
		try {
			( $this->audit )( $actor, $filters['kind'], array_diff_key( $filters, array( 'kind' => true ) ), $file['rows'] );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
		return array(
			'filename'     => $file['filename'],
			'content_type' => 'text/csv; charset=utf-8',
			'rows'         => $file['rows'],
			'csv'          => $file['csv'],
		);
	}

	/**
	 * Valida el tipo, el período y el canal, y comprueba el acceso a cada canal pedido.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $query Consulta.
	 * @param string              $capability Capacidad que exige la operación.
	 * @return array{kind:string,from:string,until:string,channels:list<string>}
	 * @throws Errors Si algo no es válido o el acceso no alcanza.
	 */
	private function filters( int $actor, array $params, array $query, string $capability ): array {
		$kind = $params['kind'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, BuildReport::KINDS, true ) ) {
			throw new Errors( 'not_found' );
		}
		$day = static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
		if ( array_diff( array_keys( $query ), array( 'from', 'until', 'channel' ) ) || ! $day( $query['from'] ?? null ) || ! $day( $query['until'] ?? null ) ) {
			throw new Errors( 'invalid_request' );
		}
		$channel = $query['channel'] ?? null;
		if ( null !== $channel && ( ! is_string( $channel ) || ! in_array( $channel, BuildReport::CHANNELS, true ) || 'campaigns' === $kind ) ) {
			throw new Errors( 'invalid_request' );
		}
		$channels = null === $channel ? BuildReport::CHANNELS : array( $channel );
		foreach ( $channels as $each ) {
			if ( ! ( $this->allows )( $actor, $capability, $each ) ) {
				throw new Errors( 'forbidden' );
			}
		}
		return array(
			'kind'     => $kind,
			'from'     => $query['from'],
			'until'    => $query['until'],
			'channels' => $channels,
		);
	}

	/** Instante actual, UTC, con microsegundos. */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}
}
