<?php
/**
 * Operaciones REST de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Sales\PrepareLink;
use BSC\Chat\Application\Sales\ShareLink;
use Closure;
use InvalidArgumentException;

/** Conecta las operaciones con el ámbito resuelto por el servidor. */
final readonly class LinkController {
	/**
	 * Separa el host público de la dirección privada de canje.
	 *
	 * @param PrepareLink $prepare Preparación privada.
	 * @param ShareLink   $share Confirmación de salida.
	 * @param Closure     $scope Resolución de ámbito para Routes.
	 * @param Closure     $actor Resolución de actor y equipo autorizados.
	 * @param string      $display_host Host público de checkout.
	 * @phpstan-param Closure(int,string):Actor $actor
	 * @throws InvalidArgumentException Si el host es inválido.
	 */
	public function __construct(
		private PrepareLink $prepare,
		private ShareLink $share,
		private Closure $scope,
		private Closure $actor,
		private string $display_host
	) {
		if ( ! preg_match( '/^(?=.{1,128}$)[a-zA-Z0-9.-]+$/D', $display_host ) ) {
			throw new InvalidArgumentException( 'invalid_checkout_host' );
		}
	}

	/**
	 * Registra las rutas protegidas por sell y el guard de comandos.
	 *
	 * @param Routes $routes Registro de rutas.
	 */
	public function bind( Routes $routes ): void {
		$query    = static fn ( array $data ): array => $data;
		$identity = static fn ( array $data ): array => $data;
		$routes->bind(
			'Sales_link',
			$this->scope,
			function ( int $actor, array $params, array $body ): array {
				$link = $this->prepare->handle( ( $this->actor )( $actor, $params['thread_id'] ), $params['thread_id'], $body['version'], $body['cart_version'] );
				return array(
					'link_id'      => $link->id,
					'cart_version' => $body['cart_version'],
					'expires_at'   => $link->expires_at->format( DATE_ATOM ),
					'display_host' => $this->display_host,
				);
			},
			$identity,
			$query
		);
		$routes->bind(
			'Sales_share',
			$this->scope,
			fn ( int $actor, array $params, array $body ): array => $this->share->handle(
				( $this->actor )( $actor, $params['thread_id'] ),
				$params['thread_id'],
				$body['version'],
				$body['cart_version'],
				$body['link_id']
			),
			$identity,
			$query
		);
	}
}
