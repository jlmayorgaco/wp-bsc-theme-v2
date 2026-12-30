<?php
/**
 * Selección pública de regalos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use Closure;

/** Crea enlaces opacos mediante un almacén idempotente y revalida al abrir. */
final readonly class GiftSelection {
	/**
	 * Separa el acceso del titular de la consulta pública por token.
	 *
	 * @param Catalog $catalog Catálogo público vigente.
	 * @param Closure $authorize Verifica titular, equipo y finalidad.
	 * @param Closure $fulfillable Comprueba plazo de entrega para una oferta.
	 * @param Closure $save Guarda atómicamente por equipo, conversación y clave, y devuelve un token aleatorio de 32 bytes en hexadecimal.
	 * @param Closure $read Lee el registro por token opaco.
	 * @param Closure $clock Reloj Unix.
	 * @phpstan-param Closure(Actor,string,string):bool $authorize
	 * @phpstan-param Closure(ProductOffer,int):bool $fulfillable
	 * @phpstan-param Closure(int,string,string,string,array<string,mixed>):string $save
	 * @phpstan-param Closure(string):(array<string,mixed>|null) $read
	 * @phpstan-param Closure():int $clock
	 */
	public function __construct(
		private Catalog $catalog,
		private Closure $authorize,
		private Closure $fulfillable,
		private Closure $save,
		private Closure $read,
		private Closure $clock
	) {}

	/**
	 * Crea una selección de hasta dos opciones independientes.
	 *
	 * @param Actor  $actor Operador autenticado.
	 * @param string $thread Conversación verificada.
	 * @param string $key Clave de comando.
	 * @param int[]  $ids Referencias simples propuestas.
	 * @param int    $budget Presupuesto por opción en centavos COP.
	 * @param int    $date Fecha límite Unix.
	 * @throws OperationRejected Si falla la autorización o la oferta.
	 */
	public function create( Actor $actor, string $thread, string $key, array $ids, int $budget, int $date ): string {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) || ! ( $this->authorize )( $actor, $thread, 'gift' ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$now = ( $this->clock )();
		if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,80}$/D', $key ) || ! array_is_list( $ids ) || count( $ids ) < 1 || count( $ids ) > 2
			|| $budget < 1 || $date <= $now ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$this->offers( $ids, $budget, $date );
		$record      = array(
			'kind'    => 'gift',
			'ids'     => $ids,
			'budget'  => $budget,
			'date'    => $date,
			'expires' => min( $date, $now + 86400 ),
		);
		$fingerprint = hash( 'sha256', 'gift:' . implode( ',', $ids ) . ':' . $budget . ':' . $date );
		$token       = ( $this->save )( $actor->team_id, $thread, 'gift_' . $key, $fingerprint, $record );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $token;
	}

	/**
	 * Devuelve únicamente referencias públicas vigentes.
	 *
	 * @param string $token Token opaco compartido por el comprador.
	 * @return list<array{id:int,label:string,url:string,cents:int,currency:string}>
	 * @throws OperationRejected Si el enlace o las ofertas ya no son válidos.
	 */
	public function open( #[\SensitiveParameter] string $token ): array {
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			throw new OperationRejected( 'not_found' );
		}
		$record = ( $this->read )( $token );
		if ( ! is_array( $record ) || 'gift' !== ( $record['kind'] ?? null ) || ! is_int( $record['expires'] ?? null )
			|| $record['expires'] <= ( $this->clock )() || ! is_int( $record['date'] ?? null )
			|| $record['date'] <= ( $this->clock )() || ! is_int( $record['budget'] ?? null )
			|| $record['budget'] < 1 || ! is_array( $record['ids'] ?? null ) ) {
			throw new OperationRejected( 'not_found' );
		}
		return $this->offers( $record['ids'], $record['budget'], $record['date'] );
	}

	/**
	 * Revalida precio, disponibilidad y plazo de cada opción.
	 *
	 * @param array<array-key,mixed> $ids Referencias recuperadas del registro o del comando.
	 * @param int                    $budget Presupuesto en centavos.
	 * @param int                    $date Fecha límite.
	 * @return list<array{id:int,label:string,url:string,cents:int,currency:string}>
	 * @throws OperationRejected Si alguna referencia no es válida.
	 */
	private function offers( array $ids, int $budget, int $date ): array {
		if ( ! array_is_list( $ids ) || count( $ids ) < 1 || count( $ids ) > 2 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$result = array();
		$seen   = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$offer = $this->catalog->find( $id );
			if ( null === $offer || $offer->product_id !== $id || null !== $offer->variation_id || null !== $offer->variant_key
				|| ! $offer->available || $offer->price->cents > $budget || ! ( $this->fulfillable )( $offer, $date ) ) {
				throw new OperationRejected( 'unavailable' );
			}
			$seen[ $id ] = true;
			$result[]    = array(
				'id'       => $id,
				'label'    => $offer->label,
				'url'      => $offer->url,
				'cents'    => $offer->price->cents,
				'currency' => $offer->price->currency,
			);
		}
		return $result;
	}
}
