<?php
/**
 * Lista de interés por un producto que aún no está a la venta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RestockStore;
use Closure;
use InvalidArgumentException;

/**
 * Registra, con permiso verificado, que una persona quiere saber cuándo llega un producto. Una fila por persona y producto
 * (el identificador sale de ambos), de modo que pedirlo dos veces no crea un segundo aviso. Caduca a los días configurados.
 *
 * Estados de la fila: `active` (esperando), `scheduled` (el producto llegó y hay un trabajo en la agenda), `notified` (el aviso
 * salió: definitivo, no se vuelve a registrar), `blocked` (la política de contacto lo bloqueó al vencer: definitivo para esa generación) y los cierres `purchase`,
 * `withdrawal` y `expired`; los dos últimos grupos pueden reabrirse con un permiso nuevo. Un reingreso incrementa `gen`, y con él cambia el identificador del trabajo de agenda.
 *
 * Reutiliza {@see RestockStore}: cada producto lleva además una fila índice (`kind` `interest_index`) con los identificadores de
 * quienes lo pidieron, porque el puerto no sabe listar por producto.
 */
final readonly class InterestList {
	/** Vigencia por omisión, en días. */
	public const DEFAULT_DAYS = 30;
	/** Vigencia máxima, en días. */
	public const MAX_DAYS = 365;
	/** Tope de personas por producto. */
	public const MAX_MEMBERS = 5000;

	/**
	 * Comprueba la evidencia del permiso.
	 *
	 * @var Closure
	 */
	private Closure $verify;

	/**
	 * Recibe las dependencias.
	 *
	 * @param RestockStore $store Repositorio compartido con la agenda.
	 * @param Catalog      $catalog Catálogo de venta.
	 * @param Clock        $clock Reloj UTC.
	 * @param callable     $verify Verificación del permiso: recibe ámbito, solicitud y constancia; debe devolver true.
	 * @param int          $days Días de vigencia del interés.
	 * @throws InvalidArgumentException Si la vigencia es inválida.
	 */
	public function __construct( private RestockStore $store, private Catalog $catalog, private Clock $clock, callable $verify, private int $days = self::DEFAULT_DAYS ) {
		if ( $days < 1 || $days > self::MAX_DAYS ) {
			throw new InvalidArgumentException( 'invalid_days' );
		}
		$this->verify = Closure::fromCallable( $verify );
	}

	/**
	 * Registra el interés de una persona.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param array<string,mixed>                        $request `identity_id`, `thread_id` y `product_id`, construidos por el servidor.
	 * @param string                                     $evidence Constancia del permiso.
	 * @return array<string,mixed> La fila del interés.
	 * @throws OperationRejected `invalid_request`, `available_now`, `permission_missing`, `list_full`.
	 */
	public function register( array $scope, array $request, string $evidence ): array {
		$product = $request['product_id'] ?? null;
		if ( $scope['account'] < 1 || $scope['team'] < 1 || 'whatsapp' !== $scope['channel']
			|| ! is_string( $request['identity_id'] ?? null ) || ! self::uuid( $request['identity_id'] )
			|| ! is_string( $request['thread_id'] ?? null ) || ! self::uuid( $request['thread_id'] )
			|| ! is_int( $product ) || $product < 1 || '' === trim( $evidence ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		try {
			$offer = $this->catalog->find( $product );
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( null !== $offer && $offer->available ) {
			throw new OperationRejected( 'available_now' );
		}
		$watch = array(
			'identity_id' => $request['identity_id'],
			'product_id'  => $product,
			'thread_id'   => $request['thread_id'],
		);
		return $this->store->transaction(
			function () use ( $scope, $watch, $evidence ): array {
				// Sin permiso no se escribe nada, ni siquiera el índice.
				if ( true !== ( $this->verify )( $scope, $watch, $evidence ) ) {
					throw new OperationRejected( 'permission_missing' );
				}
				$now = $this->clock->now()->getTimestamp();
				$id  = self::interest_id( $watch['identity_id'], $watch['product_id'] );
				$row = $this->store->find( $scope, $id );
				if ( null !== $row && ( 'notified' === $row['status'] || 'scheduled' === $row['status'] || ( 'active' === $row['status'] && $row['expires_at'] > $now ) ) ) {
					return $row;
				}
				$index = $this->index( $scope, $watch['product_id'] );
				if ( ! in_array( $id, $index['members'], true ) ) {
					if ( count( $index['members'] ) >= self::MAX_MEMBERS ) {
						throw new OperationRejected( 'list_full' );
					}
					$index['members'][] = $id;
					$this->store->save( $scope, $index );
				}
				$row = array(
					'id'           => $id,
					'kind'         => 'interest',
					'identity_id'  => $watch['identity_id'],
					'product_id'   => $watch['product_id'],
					'thread_id'    => $watch['thread_id'],
					'status'       => 'active',
					'gen'          => null === $row ? 1 : (int) $row['gen'] + 1,
					'created_at'   => $now,
					'expires_at'   => $now + $this->days * 86400,
					'evidence_ref' => hash( 'sha256', $evidence ),
				);
				$this->store->save( $scope, $row );
				return $row;
			}
		);
	}

	/**
	 * Filas de quienes pidieron el producto, de cualquier estado. Debe llamarse dentro de una transacción del almacén.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $product_id Producto.
	 * @return list<array<string,mixed>>
	 */
	public function members( array $scope, int $product_id ): array {
		$rows = array();
		foreach ( $this->index( $scope, $product_id )['members'] as $id ) {
			$row = $this->store->find( $scope, $id );
			if ( null !== $row && 'interest' === ( $row['kind'] ?? null ) && $row['product_id'] === $product_id ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Identificador estable de una persona y un producto.
	 *
	 * @param string $identity_id Identidad.
	 * @param int    $product_id Producto.
	 */
	public static function interest_id( string $identity_id, int $product_id ): string {
		return self::uuid_from( 'interest|' . $identity_id . '|' . $product_id );
	}

	/**
	 * Identificador del trabajo de agenda de una generación del interés.
	 *
	 * @param string $interest_id Interés.
	 * @param int    $gen Generación.
	 */
	public static function job_id( string $interest_id, int $gen ): string {
		return self::uuid_from( 'interest-job|' . $interest_id . '|' . $gen );
	}

	/**
	 * Lee o arma la fila índice del producto.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $product_id Producto.
	 * @return array<string,mixed>
	 */
	private function index( array $scope, int $product_id ): array {
		$id    = self::uuid_from( 'interest-index|' . $product_id );
		$index = $this->store->find( $scope, $id );
		return $index ?? array(
			'id'          => $id,
			'kind'        => 'interest_index',
			'identity_id' => $id,
			'product_id'  => $product_id,
			'status'      => 'index',
			'members'     => array(),
		);
	}

	/**
	 * UUID versión 4 determinista.
	 *
	 * @param string $seed Semilla.
	 */
	private static function uuid_from( string $seed ): string {
		$h = hash( 'sha256', $seed );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Comprueba el formato del identificador.
	 *
	 * @param string $id Identificador.
	 */
	private static function uuid( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id );
	}
}
