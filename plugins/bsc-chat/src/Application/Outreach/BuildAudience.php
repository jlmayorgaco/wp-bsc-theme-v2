<?php
/**
 * Arma la audiencia de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Cruza el segmento con quienes HOY tienen autorización de marketing vigente por el canal. Sin autorización la persona no
 * entra, aunque cumpla el segmento: el segmento solo acota, nunca concede.
 *
 * Los hechos de comercio (quién compró, a quién le vencen puntos) los lee el tema, que es quien los conoce, mediante dos
 * funciones que conecta el módulo:
 *  - `buyers( int $since, ?int $product, ?int $category ): list<int>`: cuentas con una compra pagada desde `$since` (UTC;
 *    cero es «alguna vez»), filtradas por producto o categoría si se dan.
 *  - `expiring( int $days ): list<int>`: cuentas con puntos que vencen en los próximos `$days` días.
 * Si una falla o devuelve algo fuera de contrato la audiencia no se arma (`unavailable`): ante la duda no se contacta.
 */
final class BuildAudience {
	/** Personas máximas en una audiencia. */
	public const MAX_AUDIENCE = 2000;
	/** Personas autorizadas que se examinan; si hay más, no se arma (hay que acotar el segmento). */
	public const MAX_ELIGIBLE = 20000;

	/**
	 * Hechos de compra.
	 *
	 * @var Closure(int,?int,?int):mixed
	 */
	private Closure $buyers;

	/**
	 * Hechos de puntos.
	 *
	 * @var Closure(int):mixed
	 */
	private Closure $expiring;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param CampaignStore $store Campañas y personas autorizadas.
	 * @param Clock         $clock Reloj UTC.
	 * @param callable      $buyers `fn( int $since, ?int $product, ?int $category ): list<int>`.
	 * @param callable      $expiring `fn( int $days ): list<int>`.
	 */
	public function __construct( private readonly CampaignStore $store, private readonly Clock $clock, callable $buyers, callable $expiring ) {
		$this->buyers   = Closure::fromCallable( $buyers );
		$this->expiring = Closure::fromCallable( $expiring );
	}

	/**
	 * Arma (o rearma) la audiencia de una campaña en borrador o lista.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @return array{status:string,size:int,truncated:bool,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`, `conflict` (estado que no admite audiencia) o `unavailable` (fuente caída).
	 */
	public function handle( array $scope, string $campaign_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id ): array {
				$campaign = $this->store->find( $scope, $campaign_id, true );
				if ( null === $campaign ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( ! in_array( $campaign->state, array( Campaign::DRAFT, Campaign::READY ), true ) ) {
					throw new OperationRejected( 'conflict' );
				}
				$now = $this->clock->now()->getTimestamp();
				try {
					$people = $this->select( $scope, $campaign->segment, $now );
				} catch ( OperationRejected $rejected ) {
					throw $rejected;
				} catch ( Throwable ) {
					throw new OperationRejected( 'unavailable' );
				}
				$truncated = count( $people ) > self::MAX_AUDIENCE;
				$people    = array_slice( $people, 0, self::MAX_AUDIENCE );
				$size      = $this->store->replace_members( $scope, $campaign->id, $people, $now );
				try {
					$next = $campaign->with_audience( $now, $size );
				} catch ( InvalidArgumentException ) {
					throw new OperationRejected( 'conflict' );
				}
				$this->store->update( $next, $campaign->version );
				return array(
					'status'    => 'ready',
					'size'      => $size,
					'truncated' => $truncated,
					'campaign'  => $next->to_array(),
				);
			}
		);
	}

	/**
	 * Personas del segmento con autorización vigente, en un orden estable.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Segment                                    $segment Segmento.
	 * @param int                                        $now Instante UTC.
	 * @return list<array{identity_id:string,thread_id:string,customer_id:int}>
	 * @throws OperationRejected Si hay demasiadas personas autorizadas para examinar.
	 */
	private function select( array $scope, Segment $segment, int $now ): array {
		$since = $segment->since( $now );
		$asked = Segment::ASKED_NOT_BOUGHT === $segment->kind ? $since : null;
		$all   = $this->store->people( $scope, self::MAX_ELIGIBLE + 1, $asked );
		if ( count( $all ) > self::MAX_ELIGIBLE ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$keep = match ( $segment->kind ) {
			Segment::BOUGHT_PRODUCT, Segment::BOUGHT_CATEGORY => array_flip( $this->ids( ( $this->buyers )( $since, $segment->product_id, $segment->category_id ) ) ),
			Segment::POINTS_EXPIRING => array_flip( $this->ids( ( $this->expiring )( $segment->days ) ) ),
			Segment::LAPSED => array_diff_key( array_flip( $this->ids( ( $this->buyers )( 0, null, null ) ) ), array_flip( $this->ids( ( $this->buyers )( $since, null, null ) ) ) ),
			default => null,
		};
		$drop = Segment::ASKED_NOT_BOUGHT === $segment->kind ? array_flip( $this->ids( ( $this->buyers )( $since, null, null ) ) ) : array();
		$out  = array();
		foreach ( $all as $person ) {
			$customer = $person['customer_id'];
			if ( ( null !== $keep && ! isset( $keep[ $customer ] ) ) || isset( $drop[ $customer ] ) ) {
				continue;
			}
			$out[ $person['identity_id'] ] = $person; // Una identidad, una vez.
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['customer_id'], $a['identity_id'] ) <=> array( $b['customer_id'], $b['identity_id'] ) );
		return $out;
	}

	/**
	 * Valida una lista de cuentas.
	 *
	 * @param mixed $value Lo que devolvió la fuente.
	 * @return list<int>
	 * @throws InvalidArgumentException Si no es una lista de enteros positivos.
	 */
	private function ids( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( 'bad_source' );
		}
		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'bad_source' );
			}
		}
		return array_values( $value );
	}
}
