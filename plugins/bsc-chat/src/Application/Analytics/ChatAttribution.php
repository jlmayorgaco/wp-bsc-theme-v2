<?php
/**
 * VT17: atribuye una venta iniciada por el chat a una sola campaña y cuadra el informe con las ventas netas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\AttributionPolicy;
use InvalidArgumentException;

/**
 * Regla pura y determinista, sin almacén ni red. Versión `chat-priority-last-touch-7d-v1`:
 *
 * 1. Solo cuentan los toques del mismo episodio del pedido, ocurridos antes del pago y dentro de la ventana.
 * 2. Prioridad por tipo: anuncio de clic a mensaje (`referral`/`verified` con anuncio y cuenta autorizada)
 *    > enlace de campaña (`session` con campaña o anuncio declarado) > orgánico (episodio de compra sin toque válido).
 * 3. Dentro del tipo ganador, el último toque; a igualdad de hora, la clave estable (campaña, anuncio).
 * 4. Desconocido cuando falta el episodio o no es de compra: nunca se adivina el origen.
 * 5. Un crédito por pedido. Reembolso total retira el crédito; parcial lo conserva con el neto reducido.
 *
 * Sin datos personales: solo lee una lista cerrada de campos y el informe no lleva pedidos, episodios ni clics.
 */
final class ChatAttribution {
	public const MODEL = 'chat-priority-last-touch-7d-v1';

	public const CTWA      = 'ctwa';
	public const LINK      = 'campaign_link';
	public const ORGANIC   = 'organic';
	public const UNKNOWN   = 'unknown';
	private const RANK     = array(
		self::CTWA => 3,
		self::LINK => 2,
	);
	private const ID       = '/^(?!0+$)[0-9]{1,24}$/D';
	private const UUID     = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D';
	private const CURRENCY = '/^[A-Z]{3}$/D';

	/**
	 * Define cuentas publicitarias autorizadas y la ventana.
	 *
	 * @param string[] $accounts Cuentas de Meta admitidas para anuncios de clic a mensaje.
	 * @param int      $window_days Días previos al pago en que un toque sigue vigente.
	 * @throws InvalidArgumentException Si la configuración no es válida.
	 */
	public function __construct( private readonly array $accounts, private readonly int $window_days = 7 ) {
		foreach ( $accounts as $account ) {
			if ( ! is_string( $account ) || null === AttributionPolicy::code( $account ) ) {
				throw new InvalidArgumentException( 'Invalid account.' );
			}
		}
		if ( $window_days < 1 || $window_days > 30 ) {
			throw new InvalidArgumentException( 'Invalid attribution window.' );
		}
	}

	/**
	 * Decide el origen de un pedido.
	 *
	 * @param array<string,mixed>            $order `order_id` y `paid_at` (UTC `Y-m-d H:i:s.u`) y `episode_id`.
	 * @param array<string,mixed>|null       $episode `id` y `purpose` del episodio, o null si se perdió.
	 * @param array<int,array<string,mixed>> $touches Toques candidatos.
	 * @return array{source:string,campaign:?string,ad_id:?string,reason:string,assists:int}
	 * @throws InvalidArgumentException Si el pedido no es válido.
	 */
	public function decide( array $order, ?array $episode, array $touches ): array {
		$episode_id = $order['episode_id'] ?? null;
		if ( ! is_int( $order['order_id'] ?? null ) || $order['order_id'] < 1 || ! is_string( $episode_id ) || 1 !== preg_match( self::UUID, $episode_id ) ) {
			throw new InvalidArgumentException( 'Invalid order.' );
		}
		$paid   = AttributionPolicy::micros( (string) ( $order['paid_at'] ?? '' ) );
		$result = static fn( string $source, string $reason, ?string $campaign = null, ?string $ad = null, int $assists = 0 ): array => array(
			'source'   => $source,
			'campaign' => $campaign,
			'ad_id'    => $ad,
			'reason'   => $reason,
			'assists'  => $assists,
		);
		if ( null === $episode || ( $episode['id'] ?? null ) !== $episode_id ) {
			return $result( self::UNKNOWN, 'episode_missing' );
		}
		if ( 'purchase' !== ( $episode['purpose'] ?? null ) ) {
			return $result( self::UNKNOWN, 'purpose' );
		}
		$window = $this->window_days * 86400 * 1000000;
		$valid  = array();
		$stale  = false;
		foreach ( $touches as $touch ) {
			if ( ! is_array( $touch ) || ( $touch['episode_id'] ?? null ) !== $episode_id ) {
				continue; // Otro episodio u otra persona: nunca se vincula por coincidencia.
			}
			$kind = $this->kind( $touch );
			if ( null === $kind ) {
				continue;
			}
			try {
				$at = AttributionPolicy::micros( (string) ( $touch['occurred_at'] ?? '' ) );
			} catch ( InvalidArgumentException ) {
				continue;
			}
			if ( $at > $paid || $paid - $at > $window ) {
				$stale = true;
				continue; // Fuera de ventana: no hereda crédito.
			}
			$ad       = is_string( $touch['ad_id'] ?? null ) && 1 === preg_match( self::ID, $touch['ad_id'] ) ? $touch['ad_id'] : null;
			$campaign = AttributionPolicy::code( $touch['campaign_code'] ?? null ) ?? ( null !== $ad ? 'ad-' . $ad : null );
			$valid[]  = array(
				'rank'     => self::RANK[ $kind ],
				'kind'     => $kind,
				'at'       => $at,
				'campaign' => (string) $campaign,
				'ad'       => $ad,
			);
		}
		if ( ! $valid ) {
			return $result( self::ORGANIC, $stale ? 'touch_out_of_window' : 'no_campaign_touch' );
		}
		usort( $valid, static fn( array $a, array $b ): int => array( $b['rank'], $b['at'], $a['campaign'], (string) $a['ad'] ) <=> array( $a['rank'], $a['at'], $b['campaign'], (string) $b['ad'] ) );
		$winner  = $valid[0];
		$assists = array();
		foreach ( $valid as $touch ) {
			if ( $touch['campaign'] !== $winner['campaign'] ) {
				$assists[ $touch['campaign'] ] = true;
			}
		}
		return $result( $winner['kind'], self::CTWA === $winner['kind'] ? 'ctwa_last_touch' : 'campaign_link_last_touch', $winner['campaign'], $winner['ad'], count( $assists ) );
	}

	/**
	 * Informe por origen, campaña y moneda que cuadra con las ventas netas.
	 *
	 * Cada pedido: `order_id`, `paid_at`, `episode_id`, `currency`, `paid_minor`, `refunded_minor`. Un pedido repetido con
	 * los mismos datos cuenta una vez; repetido con datos distintos es un error.
	 *
	 * @param array<int,array<string,mixed>>      $orders Pedidos del chat con cobro verificado.
	 * @param array<string,array<string,mixed>>   $episodes Episodios por id.
	 * @param array<int,array<string,mixed>>      $touches Toques del período.
	 * @return array{model:string,window_days:int,rows:list<array<string,mixed>>,totals:array<string,array<string,int>>,reconciled:bool}
	 * @throws InvalidArgumentException Si un pedido o un importe no son válidos.
	 */
	public function report( array $orders, array $episodes, array $touches ): array {
		$unique = array();
		foreach ( $orders as $order ) {
			$row = $this->money( $order );
			$id  = $row['order_id'];
			if ( isset( $unique[ $id ] ) && $unique[ $id ] !== $row ) {
				throw new InvalidArgumentException( 'Conflicting order.' );
			}
			$unique[ $id ] = $row;
		}
		ksort( $unique );
		$by_episode = array();
		foreach ( $touches as $touch ) {
			if ( is_array( $touch ) && is_string( $touch['episode_id'] ?? null ) ) {
				$by_episode[ $touch['episode_id'] ][] = $touch;
			}
		}
		$rows   = array();
		$totals = array();
		foreach ( $unique as $order ) {
			$currency            = $order['currency'];
			$net                 = $order['paid_minor'] - $order['refunded_minor'];
			$totals[ $currency ] = $totals[ $currency ] ?? array(
				'orders'         => 0,
				'withdrawn'      => 0,
				'paid_minor'     => 0,
				'refunded_minor' => 0,
				'net_minor'      => 0,
			);
			$totals[ $currency ]['paid_minor']   += $order['paid_minor'];
			$totals[ $currency ]['refunded_minor'] += $order['refunded_minor'];
			$totals[ $currency ]['net_minor']    += $net;
			if ( $net <= 0 ) {
				++$totals[ $currency ]['withdrawn']; // Reembolso total: sin venta neta, sin crédito.
				continue;
			}
			++$totals[ $currency ]['orders'];
			$decision = $this->decide(
				array(
					'order_id'   => $order['order_id'],
					'paid_at'    => $order['paid_at'],
					'episode_id' => $order['episode_id'],
				),
				$episodes[ $order['episode_id'] ] ?? null,
				$by_episode[ $order['episode_id'] ] ?? array()
			);
			$key          = $decision['source'] . '|' . (string) $decision['campaign'] . '|' . $currency;
			$rows[ $key ] = $rows[ $key ] ?? array(
				'source'    => $decision['source'],
				'campaign'  => $decision['campaign'],
				'currency'  => $currency,
				'orders'    => 0,
				'net_minor' => 0,
			);
			++$rows[ $key ]['orders'];
			$rows[ $key ]['net_minor'] += $net;
		}
		ksort( $rows );
		ksort( $totals );
		// Cuadre: por moneda, los créditos suman exactamente las ventas netas vigentes.
		$reconciled = true;
		foreach ( $totals as $currency => $total ) {
			$orders_sum = 0;
			$net_sum    = 0;
			foreach ( $rows as $row ) {
				if ( $row['currency'] === $currency ) {
					$orders_sum += $row['orders'];
					$net_sum    += $row['net_minor'];
				}
			}
			$reconciled = $reconciled && $orders_sum === $total['orders'] && $net_sum === $total['net_minor'];
		}
		return array(
			'model'       => self::MODEL,
			'window_days' => $this->window_days,
			'rows'        => array_values( $rows ),
			'totals'      => $totals,
			'reconciled'  => $reconciled,
		);
	}

	/**
	 * Clasifica un toque admisible. Solo lee `evidence`, `account_id`, `ad_id` y `campaign_code`.
	 *
	 * @param array<string,mixed> $touch Toque crudo.
	 */
	private function kind( array $touch ): ?string {
		$evidence = $touch['evidence'] ?? null;
		$ad       = $touch['ad_id'] ?? null;
		$has_ad   = is_string( $ad ) && 1 === preg_match( self::ID, $ad );
		if ( 'referral' === $evidence || 'verified' === $evidence ) {
			$account = $touch['account_id'] ?? null;
			return $has_ad && is_string( $account ) && in_array( $account, $this->accounts, true ) ? self::CTWA : null;
		}
		if ( 'session' === $evidence ) {
			return $has_ad || null !== AttributionPolicy::code( $touch['campaign_code'] ?? null ) ? self::LINK : null;
		}
		return null;
	}

	/**
	 * Valida importes y deja solo los campos del cálculo.
	 *
	 * @param mixed $order Pedido crudo.
	 * @return array{order_id:int,paid_at:string,episode_id:string,currency:string,paid_minor:int,refunded_minor:int}
	 * @throws InvalidArgumentException Si no es válido.
	 */
	private function money( mixed $order ): array {
		if ( ! is_array( $order ) || ! is_int( $order['order_id'] ?? null ) || $order['order_id'] < 1
			|| ! is_string( $order['currency'] ?? null ) || 1 !== preg_match( self::CURRENCY, $order['currency'] )
			|| ! is_int( $order['paid_minor'] ?? null ) || $order['paid_minor'] < 1
			|| ! is_int( $order['refunded_minor'] ?? null ) || $order['refunded_minor'] < 0 || $order['refunded_minor'] > $order['paid_minor']
			|| ! is_string( $order['episode_id'] ?? null ) || ! is_string( $order['paid_at'] ?? null ) ) {
			throw new InvalidArgumentException( 'Invalid order.' );
		}
		AttributionPolicy::micros( $order['paid_at'] );
		return array(
			'order_id'       => $order['order_id'],
			'paid_at'        => $order['paid_at'],
			'episode_id'     => $order['episode_id'],
			'currency'       => $order['currency'],
			'paid_minor'     => $order['paid_minor'],
			'refunded_minor' => $order['refunded_minor'],
		);
	}
}
