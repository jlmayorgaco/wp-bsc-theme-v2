<?php
/**
 * Adaptador REST de la lista guiada de activación de canales (ADM14, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Operations\ChannelChecklist;
use BSC\Chat\Application\Web\WhatsAppNumber;
use Closure;
use InvalidArgumentException;

/** Solo lee: no envía mensajes, no llama a Meta y no devuelve el valor de ningún secreto. */
final readonly class ChannelSetupController {
	/**
	 * Fija el ámbito antes de registrar la ruta.
	 *
	 * @param ChannelChecklist $checklist Lista de pasos por canal.
	 * @param int              $account Cuenta autorizada.
	 * @param int              $team Equipo autorizado.
	 * @param array            $channels Canales de mensajería del ámbito; el primero acota la autorización.
	 * @phpstan-param list<string> $channels
	 * @param Closure          $web Si el canal web está encendido: () => bool. Solo entonces se lista.
	 * @param WhatsAppNumber|null $number Número público de WhatsApp para la continuidad desde la web (CAN04); sin él sus dos rutas quedan inertes.
	 */
	public function __construct( private ChannelChecklist $checklist, private int $account, private int $team, private array $channels, private Closure $web, private ?WhatsAppNumber $number = null ) {}

	/**
	 * Registra la lectura.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si la operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$routes->bind(
			'ChannelSetup_checklist',
			fn(): array => array(
				'account'  => $this->account,
				'team'     => $this->team,
				'channel'  => $this->channels[0] ?? '',
				'assignee' => null,
			),
			fn(): array => $this->checklist->summarize( $this->account, $this->team, $this->listed() ),
			static fn( array $data ): array => $data,
			static fn( array $input ): array => $input
		);
		if ( null === $this->number ) {
			return;
		}
		$number = $this->number;
		$scope  = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channels[0] ?? '',
			'assignee' => null,
		);
		$same   = static fn( array $data ): array => $data;
		$routes->bind( 'ChannelSetup_whatsappNumber', $scope, static fn(): array => $number->status(), $same, $same );
		$routes->bind(
			'ChannelSetup_saveWhatsappNumber',
			$scope,
			static function ( int $actor, array $params, array $body ) use ( $number ): array {
				try {
					return $number->save( $actor, (string) ( $body['number'] ?? '' ) );
				} catch ( InvalidArgumentException $error ) {
					throw new Errors( 'invalid_request' );
				}
			},
			$same,
			$same
		);
	}
	/**
	 * Canales que se listan: los de mensajería y, con el canal web encendido, también el web.
	 *
	 * @return list<string>
	 */
	private function listed(): array {
		$web = ( $this->web )();
		return true === $web ? array_merge( $this->channels, array( 'web' ) ) : $this->channels;
	}
}
