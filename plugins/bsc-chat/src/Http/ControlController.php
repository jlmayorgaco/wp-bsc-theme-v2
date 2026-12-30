<?php
/**
 * Adaptador REST del resumen del Centro de control.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Operations\ControlSummary;
use Closure;

/** Conecta el resumen al ámbito autorizado por el montaje. */
final readonly class ControlController {
	/**
	 * Fija el ámbito del resumen antes de registrar la ruta.
	 *
	 * @param ControlSummary $summary Resumen de canales, atención, gasto y alertas.
	 * @param int            $account Cuenta autorizada.
	 * @param int            $team Equipo autorizado.
	 * @param array          $channels Canales del ámbito; el primero acota la autorización de lectura.
	 * @phpstan-param list<string> $channels
	 * @param Closure        $mode Modo de atención vigente: () => string.
	 * @param Closure        $can_pause Si la persona puede pausar: (int) => bool.
	 */
	public function __construct( private ControlSummary $summary, private int $account, private int $team, private array $channels, private Closure $mode, private Closure $can_pause ) {}

	/**
	 * Registra la ruta de lectura con su ámbito y permiso.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si la operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$routes->bind(
			'Control_summary',
			fn(): array => array(
				'account'  => $this->account,
				'team'     => $this->team,
				'channel'  => $this->channels[0] ?? '',
				'assignee' => null,
			),
			fn( int $actor ): array => $this->summary->summarize( $this->account, $this->team, $this->channels, (string) ( $this->mode )(), true === ( $this->can_pause )( $actor ) ),
			static fn( array $data ): array => $data,
			static fn( array $data ): array => $data
		);
	}
}
