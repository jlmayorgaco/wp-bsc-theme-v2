<?php
/**
 * Adaptador REST del registro de auditoría (ADM13, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Operations\AuditQueries;
use BSC\Chat\Application\OperationRejected;
use Closure;

/**
 * Conecta únicamente la lectura del registro (`Audit_list`).
 *
 * Las cuatro operaciones de privacidad (`Audit_review`, `Audit_export`, `Audit_download`, `Audit_erase`) siguen sin
 * conectar a propósito: exigen una bóveda cifrada de exportaciones con `take` atómico, que `Routes` no las envuelva en
 * una transacción y los códigos 410/422 que `Errors` no tiene. Sin `bind()` esas rutas no se registran (404).
 */
final readonly class AuditController {
	/**
	 * Fija el ámbito antes de registrar la ruta.
	 *
	 * @param AuditQueries $queries Casos de uso del registro.
	 * @param Closure      $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param int          $account Cuenta autorizada.
	 * @param int          $team Equipo autorizado.
	 * @param string       $channel Canal que acota la autorización.
	 */
	public function __construct( private AuditQueries $queries, private Closure $actor, private int $account, private int $team, private string $channel ) {}

	/**
	 * Registra la lectura.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si la operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$routes->bind(
			'Audit_list',
			fn(): array => array(
				'account'  => $this->account,
				'team'     => $this->team,
				'channel'  => $this->channel,
				'assignee' => null,
			),
			fn( int $user, array $params, array $body, array $query ): array => $this->queries->list( $this->person( $user ), $query ),
			static fn( array $data ): array => $data,
			static fn( array $input ): array => $input
		);
	}

	/**
	 * Persona autenticada con las capacidades que tiene hoy.
	 *
	 * @param int $user Usuario.
	 * @throws OperationRejected Si no se puede resolver.
	 */
	private function person( int $user ): Actor {
		$actor = ( $this->actor )( $user );
		return $actor instanceof Actor ? $actor : throw new OperationRejected( 'forbidden' );
	}
}
