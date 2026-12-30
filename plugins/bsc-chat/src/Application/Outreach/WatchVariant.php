<?php
/**
 * Suscripción a la reposición de una variante.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);
namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RestockStore;
use Closure;

/** Registra una solicitud explícita para una presentación y origen concretos. */
final readonly class WatchVariant {
	/**
	 * Comprueba la evidencia del permiso.
	 *
	 * @var Closure
	 */
	private Closure $verify;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param RestockStore $store Repositorio de la operación.
	 * @param Clock        $clock Reloj UTC.
	 * @param callable     $verify Verificación de la solicitud.
	 */
	public function __construct( private RestockStore $store, private Clock $clock, callable $verify ) {
		$this->verify = Closure::fromCallable( $verify );
	}

	/**
	 * Ejecuta la operación dentro del ámbito autorizado.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param array<string,mixed>                        $request Datos construidos por el servidor.
	 * @param string                                     $evidence Constancia de autorización.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function handle( array $scope, array $request, string $evidence ): array {
		$uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
		if ( $scope['account'] < 1 || $scope['team'] < 1 || ! in_array( $scope['channel'], array( 'whatsapp', 'instagram' ), true )
			|| ! is_string( $request['id'] ?? null ) || ! preg_match( $uuid, $request['id'] )
			|| ! is_string( $request['identity_id'] ?? null ) || ! preg_match( $uuid, $request['identity_id'] )
			|| ! is_string( $request['thread_id'] ?? null ) || ! preg_match( $uuid, $request['thread_id'] )
			|| ! is_int( $request['product_id'] ?? null ) || $request['product_id'] < 1
			|| ( ! isset( $request['variation_id'] ) && ! isset( $request['variant_key'] ) )
			|| ( isset( $request['variation_id'] ) && ( ! is_int( $request['variation_id'] ) || $request['variation_id'] < 1 ) )
			|| ( isset( $request['variant_key'] ) && ( ! is_string( $request['variant_key'] ) || '' === trim( $request['variant_key'] ) || strlen( $request['variant_key'] ) > 128 ) )
			|| ( isset( $request['variation_id'], $request['variant_key'] ) )
			|| 'bodega' !== ( $request['stock_source'] ?? null )
			|| ! is_int( $request['expires_at'] ?? null ) || $request['expires_at'] <= $this->clock->now()->getTimestamp()
			|| '' === trim( $evidence ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$watch = array_intersect_key( $request, array_flip( array( 'id', 'identity_id', 'thread_id', 'product_id', 'variation_id', 'variant_key', 'stock_source', 'expires_at' ) ) );
		ksort( $watch );
		return $this->store->transaction(
			function () use ( $scope, $watch, $evidence ): array {
				if ( true !== ( $this->verify )( $scope, $watch, $evidence ) ) {
					throw new OperationRejected( 'permission_missing' );
				}
				$existing = $this->store->find( $scope, $watch['id'] );
				if ( null !== $existing ) {
					if ( ( $existing['request'] ?? null ) !== $watch ) {
						throw new OperationRejected( 'conflict' );
					}
					return $existing;
				}
				$row = array(
					'id'          => $watch['id'],
					'identity_id' => $watch['identity_id'],
					'product_id'  => $watch['product_id'],
					'request'     => $watch,
					'status'      => 'active',
				);
				$this->store->save( $scope, $row );
				return $row;
			}
		);
	}
}
