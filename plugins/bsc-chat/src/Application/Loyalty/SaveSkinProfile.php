<?php
/**
 * Guardar, consultar, corregir y borrar el perfil de piel voluntario.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Ports\SkinProfileStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Operaciones del perfil de piel de una clienta verificada.
 *
 * Guardar exige autorización explícita de esta finalidad. Borrar equivale a retirarla: el contenido se elimina y
 * el asistente deja de usarlo. El ámbito lo resuelve el servidor; nada de lo que escribe la clienta lo define.
 */
final readonly class SaveSkinProfile {
	/**
	 * Recibe el almacén.
	 *
	 * @param SkinProfileStore $store Perfil cifrado.
	 */
	public function __construct( private SkinProfileStore $store ) {}

	/**
	 * Guarda o corrige el perfil.
	 *
	 * @param array<string,mixed> $scope Ámbito verificado por el servidor.
	 * @param int                 $revision Versión que se quiere modificar, cero para crear.
	 * @param array<string,mixed> $input Perfil en vocabulario cerrado.
	 * @param bool                $consent Autorización explícita de esta finalidad.
	 * @param string              $policy Versión del texto que aceptó.
	 * @return int Nueva versión.
	 * @throws OperationRejected Con `invalid_request`, `unavailable` o `conflict`.
	 */
	public function handle( array $scope, int $revision, array $input, bool $consent, string $policy ): int {
		if ( $revision < 0 || ! $consent || 1 !== preg_match( '/^[a-zA-Z0-9_.-]{1,48}$/D', $policy ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		try {
			$profile = SkinProfile::from_input( $input );
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$result = $this->store->save( $scope, $revision, $profile, $policy );
		if ( null === $result ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $result;
	}

	/**
	 * Retira la autorización y borra el contenido. Repetirlo no cambia nada.
	 *
	 * @param array<string,mixed> $scope Ámbito verificado por el servidor.
	 * @throws OperationRejected Con `unavailable` si no es una clienta verificada.
	 */
	public function erase( array $scope ): void {
		if ( null === $this->store->withdraw( $scope ) ) {
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Ficha de la clienta: versión, autorización y perfil.
	 *
	 * @param array<string,mixed> $scope Ámbito verificado por el servidor.
	 * @return array{revision:int,authorized:bool,profile:?array{skin:?string,concerns:list<string>,avoid:list<string>,budget:?int}}
	 * @throws OperationRejected Con `unavailable` si no es una clienta verificada o el contenido no se puede leer.
	 */
	public function read( array $scope ): array {
		try {
			$state = $this->store->read( $scope );
		} catch ( RuntimeException ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( null === $state ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'revision'   => $state['revision'],
			'authorized' => $state['authorized'],
			'profile'    => $state['profile']?->to_array(),
		);
	}

	/**
	 * Perfil para la siguiente conversación. Falla cerrado: sin verificación, sin autorización, con el perfil
	 * borrado o con una clave que no lo abre, el asistente sigue sin personalizar.
	 *
	 * @param array<string,mixed> $scope Ámbito verificado por el servidor.
	 */
	public function for_context( array $scope ): ?SkinProfile {
		try {
			return $this->store->read( $scope )['profile'] ?? null;
		} catch ( RuntimeException ) {
			return null;
		}
	}
}
