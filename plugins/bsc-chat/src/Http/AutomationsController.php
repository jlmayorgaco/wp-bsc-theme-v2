<?php
/**
 * Adaptador REST de las automatizaciones de seguimiento (ADM08, OPS05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\AutomationQueries;

/**
 * Dos rutas declaradas en `routes/automations.php`, conectadas con {@see self::bind()}. El ámbito (cuenta, equipo y canal) lo
 * fija el módulo. Ninguna respuesta lleva datos de una persona. Las ocho automatizaciones que envían mensajes siguen sin
 * ningún disparador conectado: este adaptador solo guarda el interruptor, la espera y la plantilla, y cancela lo agendado.
 */
final readonly class AutomationsController {
	/**
	 * Fija el ámbito.
	 *
	 * @param AutomationQueries $queries Lista y cambios.
	 * @param int               $account Cuenta autorizada.
	 * @param int               $team Equipo autorizado.
	 * @param string            $channel Canal de las automatizaciones.
	 */
	public function __construct( private AutomationQueries $queries, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra las dos operaciones.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn( int $user ): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => $user,
		);
		$identity = static fn( array $data ): array => $data;
		$routes->bind( 'Automations_list', $scope, $this->list( ... ), $identity, $identity );
		$routes->bind( 'Automations_update', $scope, $this->update( ... ), $identity, $identity );
	}

	/**
	 * Las once automatizaciones con su estado y su embudo.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected `unavailable` si el estado guardado falla.
	 */
	public function list( int $actor, array $params, array $body, array $query = array() ): array {
		return $this->queries->list( $this->scope() );
	}

	/**
	 * Cambia el interruptor, la espera o la plantilla de una automatización.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `automation_key`.
	 * @param array<string,mixed> $body Cuerpo: `version` y al menos un cambio.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected `not_found`, `invalid_request`, `conflict` o `unavailable`.
	 */
	public function update( int $actor, array $params, array $body, array $query = array() ): array {
		return $this->queries->update( $this->scope(), (string) $params['automation_key'], $body );
	}

	/**
	 * Ámbito de las automatizaciones.
	 *
	 * @return array{account:int,team:int,channel:string}
	 */
	private function scope(): array {
		return array(
			'account' => $this->account,
			'team'    => $this->team,
			'channel' => $this->channel,
		);
	}
}
