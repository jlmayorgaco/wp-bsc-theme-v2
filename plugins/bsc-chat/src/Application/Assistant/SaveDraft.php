<?php
/**
 * Guarda configuración editable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Ports\ConfigStore;
use InvalidArgumentException;

/** Guarda borradores validados. */
final readonly class SaveDraft {
	/**
	 * Recibe el almacén de versiones.
	 *
	 * @param ConfigStore $store Configuración por cuenta, equipo y canal.
	 */
	public function __construct( private ConfigStore $store ) {}

	/**
	 * Valida el texto editable y conserva una revisión privada.
	 *
	 * @param string              $scope Ámbito de cuenta, equipo y canal.
	 * @param int                 $actor Usuario con permiso de configuración.
	 * @param array<string,mixed> $config Campos editoriales del borrador.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si las entradas o la revisión solicitada no son válidas.
	 */
	public function handle( string $scope, int $actor, array $config ): array {
		if ( $actor < 1 || ! CommandInput::valid_body( 'ConfigDraft', $config ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		// El texto editorial no puede introducir destinos ni plantillas ejecutables.
		foreach ( array( 'instructions', 'greeting', 'handoff' ) as $field ) {
			if ( '' === trim( $config[ $field ] ) || preg_match( '~https?://|www\.|[<>]|\{\{|[\x00-\x08\x0B\x0C\x0E-\x1F]~i', $config[ $field ] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
		}
		// El saludo y el mensaje fuera de horario salen al canal como plantillas: llevan además el filtro de texto saliente.
		if ( 1 === preg_match( CommandInput::OUTBOUND_TEXT, $config['greeting'] ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( isset( $config['personality'] ) ) {
			if ( 1 === preg_match( CommandInput::OUTBOUND_TEXT, $config['personality']['after_hours'] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			try {
				BusinessHours::from_array( $config['personality']['hours'] );
			} catch ( InvalidArgumentException $error ) {
				throw new OperationRejected( 'invalid_request' );
			}
		}
		return $this->store->draft( $scope, $actor, $config );
	}
}
