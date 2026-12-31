<?php
/**
 * Adaptador REST del informe de ventas, demoras y retención del chat (CNX05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Analytics\ChatOutcomesReport;
use BSC\Chat\Ports\Clock;
use InvalidArgumentException;
use Throwable;

/**
 * Consulta y exportación de solo lectura. El informe cruza los dos canales (la retención compara atendidas frente a no
 * atendidas), así que exige la capacidad en WhatsApp y en Instagram: sin uno de los dos es 403, nunca un informe parcial.
 * La consulta solo admite `from` y `until`: no hay texto libre que pueda llegar a una consulta. La exportación exige un
 * permiso propio y deja constancia de auditoría antes de entregar el archivo; si la constancia falla, no hay archivo.
 *
 * Conexión pendiente: registrar `GET /reports/chat-outcomes` y `GET /reports/chat-outcomes/export` en `RouteDescriptors`
 * y construir este controlador en `Module.php` (en revisión en otro PR) con las fuentes de `ChatSalesSource`.
 */
final readonly class ChatOutcomesController implements RouteHandler {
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
	 * Inyecta el informe y las reglas del equipo.
	 *
	 * @param ChatOutcomesReport $report Informe.
	 * @param Clock              $clock Reloj UTC.
	 * @param callable           $allows `( int $actor, string $capability, string $channel ): bool`.
	 * @param callable           $audit `( int $actor, string $kind, array $filters, int $rows ): void`. Debe lanzar si no puede registrar.
	 * @param int                $account Cuenta autorizada.
	 * @param int                $team Equipo autorizado.
	 */
	public function __construct(
		private ChatOutcomesReport $report,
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
	 * Ámbito de la ruta: exige lectura en todos los canales.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array{account:int,team:int,channel:string,assignee:null}
	 * @throws Errors Si falta acceso a algún canal.
	 */
	public function scope( int $actor, array $params, array $body ): array {
		$this->demand( $actor, self::READ );
		return array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => ChatOutcomesReport::CHANNELS[0],
			'assignee' => null,
		);
	}

	/**
	 * El informe.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query `from` y `until`.
	 * @return array<string,mixed>
	 * @throws Errors Si el período o el acceso no son válidos.
	 */
	public function get( int $actor, array $params, array $body, array $query = array() ): array {
		$period = $this->period( $actor, $query, self::READ );
		try {
			return $this->report->build( $period['from'], $period['until'], $this->now() );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
	}

	/**
	 * Exporta el CSV agregado, con auditoría previa a la entrega.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query `from` y `until`.
	 * @return array{filename:string,content_type:string,rows:int,csv:string}
	 * @throws Errors Si no hay permiso, el período no es válido o no se pudo auditar.
	 */
	public function export( int $actor, array $params, array $body, array $query = array() ): array {
		$period = $this->period( $actor, $query, self::EXPORT );
		try {
			$file = $this->report->export( $period['from'], $period['until'], $this->now() );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		} catch ( Throwable ) {
			throw new Errors( 'unavailable' );
		}
		try {
			( $this->audit )( $actor, ChatOutcomesReport::KIND, $period, $file['rows'] );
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
	 * Valida el período y el acceso.
	 *
	 * @param int                 $actor Persona.
	 * @param array<string,mixed> $query Consulta.
	 * @param string              $capability Capacidad exigida.
	 * @return array{from:string,until:string}
	 * @throws Errors Si algo no es válido o falta acceso.
	 */
	private function period( int $actor, array $query, string $capability ): array {
		$this->demand( $actor, $capability );
		$day = static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
		if ( array_diff( array_keys( $query ), array( 'from', 'until' ) ) || ! $day( $query['from'] ?? null ) || ! $day( $query['until'] ?? null ) ) {
			throw new Errors( 'invalid_request' );
		}
		return array(
			'from'  => $query['from'],
			'until' => $query['until'],
		);
	}

	/**
	 * Exige la capacidad en cada canal.
	 *
	 * @param int    $actor Persona.
	 * @param string $capability Capacidad.
	 * @throws Errors Si falta en alguno.
	 */
	private function demand( int $actor, string $capability ): void {
		foreach ( ChatOutcomesReport::CHANNELS as $channel ) {
			if ( ! ( $this->allows )( $actor, $capability, $channel ) ) {
				throw new Errors( 'forbidden' );
			}
		}
	}

	/** Instante actual, UTC, con microsegundos. */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}
}
