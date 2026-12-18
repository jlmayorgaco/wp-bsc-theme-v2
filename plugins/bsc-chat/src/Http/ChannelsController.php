<?php
/**
 * Adaptador REST de canales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Operations\HealthQueries;

/** Lista el estado del ámbito configurado. */
final readonly class ChannelsController {
	/**
	 * Recibe los datos y dependencias de la operación.
	 *
	 * @param HealthQueries $health Consultas operativas.
	 * @param int           $account Cuenta autorizada.
	 * @param int           $team Equipo autorizado.
	 * @param array         $channels Canales del ámbito.
	 * @phpstan-param list<string> $channels
	 * @param TeamPolicy    $policy Política del equipo.
	 */
	public function __construct( private HealthQueries $health, private int $account, private int $team, private array $channels, private TeamPolicy $policy ) {}

	/**
	 * Registra las rutas con su ámbito y permisos.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si falla la validación o la operación no es segura.
	 */
	public function bind( Routes $routes ): void {
		$channel = $this->channels[0] ?? '';
		$routes->bind(
			'Channels_status',
			function ( int $actor ) use ( $channel ): array {
				foreach ( $this->channels as $item ) {
					if ( ! $this->policy->allows( $actor, 'bsc_chat_configure', $this->account, $this->team, $item, null ) ) {
						throw new Errors( 'forbidden' );
					}
				}
				return array(
					'account'  => $this->account,
					'team'     => $this->team,
					'channel'  => $channel,
					'assignee' => null,
				);
			},
			fn(): array => $this->health->channels( $this->account, $this->team, $this->channels ),
			static fn( array $data ): array => $data,
			static fn( array $data ): array => $data
		);
	}
}
