<?php
/**
 * Regla de origen de compra: UTM, anuncio, sesión y episodio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Normaliza evidencia de origen y asigna como máximo un anuncio por pedido pagado.
 *
 * Regla v1 de ANALITICA.md: último contacto publicitario verificable dentro de los siete días anteriores al pago,
 * ligado al episodio del pedido. Sin datos personales: solo identificadores opacos, códigos y fechas UTC.
 * Nunca vincula por nombre, IP, teléfono ni comentario: el único enlace admitido es el episodio.
 */
final class AttributionPolicy {
	public const MODEL = 'last-ad-7d-v1';

	/** Claves UTM admitidas. Cualquier otra se descarta. */
	private const UTM_KEYS = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_id' );

	/** Campos que identifican a una persona o a un clic: nunca entran a una proyección. */
	private const SENSITIVE = array( 'ctwa_clid', 'fbclid', 'gclid', 'email', 'phone', 'telefono', 'name', 'nombre', 'ip', 'comment', 'comentario', 'body', 'text', 'token', 'source_url', 'url' );

	private const ID    = '/^(?!0+$)[0-9]{1,24}$/D';
	private const TOKEN = '/^[A-Za-z0-9_-]{1,24}$/D';
	private const UUID  = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D';

	/**
	 * Define cuentas permitidas y retención.
	 *
	 * @param string[] $accounts Cuentas de Meta autorizadas. Vacío no admite ninguna.
	 * @param int      $window_days Ventana previa al pago.
	 * @param int      $retention_days Días de retención del crédito.
	 * @throws InvalidArgumentException Si la configuración no es válida.
	 */
	public function __construct( private readonly array $accounts, private readonly int $window_days = 7, private readonly int $retention_days = 90 ) {
		foreach ( $accounts as $account ) {
			if ( ! is_string( $account ) || 1 !== preg_match( self::TOKEN, $account ) ) {
				throw new InvalidArgumentException( 'Invalid account.' );
			}
		}
		if ( $window_days < 1 || $window_days > 30 || $retention_days < 1 || $retention_days > 3650 ) {
			throw new InvalidArgumentException( 'Invalid attribution window.' );
		}
	}

	/**
	 * Reduce un valor externo a un código corto. Una URL, un correo o un texto libre devuelven null.
	 *
	 * @param mixed $value Valor crudo.
	 */
	public static function code( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		return 1 === preg_match( self::TOKEN, $value ) ? $value : null;
	}

	/**
	 * Normaliza parámetros UTM de un enlace de destino o de un QR.
	 *
	 * Solo claves admitidas y valores que sean códigos. Una URL entera, un correo o un campo sensible se descartan.
	 *
	 * @param array<mixed> $params Parámetros crudos.
	 * @return array<string,string> Pares normalizados, posiblemente vacío.
	 */
	public static function utm( array $params ): array {
		$clean = array();
		foreach ( self::UTM_KEYS as $key ) {
			$code = self::code( $params[ $key ] ?? null );
			if ( null !== $code ) {
				$clean[ $key ] = $code;
			}
		}
		return $clean;
	}

	/**
	 * Construye el hecho de un clic de sesión (UTM o QR) ligado a un episodio.
	 *
	 * @param string       $episode_id Episodio del chat que abrió el enlace del carrito.
	 * @param string       $session_key Huella opaca de sesión (64 hex).
	 * @param array<mixed> $params UTM crudos.
	 * @param string|null  $qr Código de QR, si el clic vino de uno.
	 * @param string|null  $ad_id Anuncio declarado en el enlace de destino.
	 * @param string       $occurred_at UTC con microsegundos.
	 * @return array<string,mixed>|null Hecho para `touches` o null si no hay nada admisible.
	 */
	public function click( string $episode_id, string $session_key, array $params, ?string $qr, ?string $ad_id, string $occurred_at ): ?array {
		$utm      = self::utm( $params );
		$campaign = $utm['utm_campaign'] ?? ( null !== $qr && null !== self::code( $qr ) ? 'qr-' . substr( (string) self::code( $qr ), 0, 20 ) : null );
		$ad       = null !== $ad_id && 1 === preg_match( self::ID, $ad_id ) ? $ad_id : null;
		if ( 1 !== preg_match( self::UUID, $episode_id ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $session_key ) || ( null === $campaign && null === $ad ) ) {
			return null;
		}
		self::micros( $occurred_at );
		return array(
			'touch_key'     => hash( 'sha256', 'bsc-bi-touch-session-v1:' . $episode_id . ':' . $session_key . ':' . ( $ad ?? '' ) . ':' . ( $campaign ?? '' ) ),
			'episode_id'    => $episode_id,
			'session_key'   => $session_key,
			'evidence'      => 'session',
			'account_id'    => null,
			'ad_id'         => $ad,
			'campaign_code' => $campaign,
			'occurred_at'   => $occurred_at,
			'expires_at'    => $this->after( $occurred_at, $this->retention_days ),
		);
	}

	/**
	 * Decide el crédito de un pedido pagado.
	 *
	 * @param array<string,mixed>            $order `order_id`, `paid_at` (UTC) y `episode_id`. Cualquier otra clave es un error.
	 * @param array<string,mixed>|null       $episode Fila de `episodes` del episodio del pedido, o null si se perdió.
	 * @param array<int,array<string,mixed>> $touches Toques leídos por episodio. Los de otro episodio no cuentan.
	 * @return array{credit:array<string,mixed>,outcome:string,reason:string,assists:list<string>,first_ad:?string,ad:?string}
	 * @throws InvalidArgumentException Si el pedido no es válido o trae campos personales.
	 */
	public function assign( array $order, ?array $episode, array $touches ): array {
		if ( array_diff( array_keys( $order ), array( 'order_id', 'paid_at', 'episode_id' ) ) || array_diff( array( 'order_id', 'paid_at', 'episode_id' ), array_keys( $order ) )
			|| ! is_int( $order['order_id'] ) || $order['order_id'] < 1
			|| ! is_string( $order['episode_id'] ) || 1 !== preg_match( self::UUID, $order['episode_id'] ) || ! is_string( $order['paid_at'] ) ) {
			throw new InvalidArgumentException( 'Invalid order.' );
		}
		$paid    = self::micros( $order['paid_at'] );
		$base    = array(
			'order_id'      => $order['order_id'],
			'model_version' => self::MODEL,
			'episode_id'    => $order['episode_id'],
			'touch_id'      => null,
			'evidence'      => 'unknown',
			'assigned_at'   => $order['paid_at'],
			'expires_at'    => $this->after( $order['paid_at'], $this->retention_days ),
		);
		$outcome = static fn( string $kind, string $reason ): array => array(
			'credit'   => $base,
			'outcome'  => $kind,
			'reason'   => $reason,
			'assists'  => array(),
			'first_ad' => null,
			'ad'       => null,
		);
		// Propósito y vínculo: solo un episodio comercial del mismo hilo y el mismo identificador.
		if ( null === $episode || ( $episode['id'] ?? null ) !== $order['episode_id'] ) {
			return $outcome( 'lost', 'episode_missing' );
		}
		if ( 'purchase' !== ( $episode['purpose'] ?? null ) ) {
			return $outcome( 'unattributed', 'purpose' );
		}
		$window = $this->window_days * 86400 * 1000000;
		$valid  = array();
		$seen   = 0;
		foreach ( $touches as $touch ) {
			if ( ( $touch['episode_id'] ?? null ) !== $order['episode_id'] ) {
				continue;
			}
			++$seen;
			$ad      = $touch['ad_id'] ?? null;
			$account = $touch['account_id'] ?? null;
			if ( ! in_array( $touch['evidence'] ?? null, array( 'referral', 'verified', 'session' ), true )
				|| ! is_string( $ad ) || 1 !== preg_match( self::ID, $ad ) ) {
				continue; // Etiqueta ambigua o sin anuncio: no se atribuye.
			}
			// Una referencia de mensajería exige cuenta autorizada. Un clic de sesión no trae cuenta y solo se acepta con el anuncio declarado.
			if ( 'session' !== $touch['evidence'] && ( ! is_string( $account ) || ! in_array( $account, $this->accounts, true ) ) ) {
				continue;
			}
			if ( 'session' === $touch['evidence'] && null !== $account && ! in_array( $account, $this->accounts, true ) ) {
				continue;
			}
			try {
				$at = self::micros( (string) ( $touch['occurred_at'] ?? '' ) );
				$ex = self::micros( (string) ( $touch['expires_at'] ?? '' ) );
			} catch ( InvalidArgumentException ) {
				continue;
			}
			// Vigencia: dentro de la ventana previa al pago y sin vencer al momento del pago.
			if ( $at > $paid || $paid - $at > $window || $ex <= $paid ) {
				continue;
			}
			$valid[] = array(
				'at'      => $at,
				'ad'      => $ad,
				'account' => is_string( $account ) ? $account : '',
				'id'      => isset( $touch['id'] ) && is_int( $touch['id'] ) && $touch['id'] > 0 ? $touch['id'] : null,
				'kind'    => (string) $touch['evidence'],
			);
		}
		if ( 0 === $seen ) {
			return $outcome( 'lost', 'no_touch' );
		}
		if ( ! $valid ) {
			return $outcome( 'unattributed', 'ambiguous_or_out_of_window' );
		}
		// Último contacto, y a igualdad de hora clave estable (anuncio, cuenta, id).
		usort( $valid, static fn( array $a, array $b ): int => array( $b['at'], $a['ad'], $a['account'], $a['id'] ?? 0 ) <=> array( $a['at'], $b['ad'], $b['account'], $b['id'] ?? 0 ) );
		$winner = $valid[0];
		$first  = $valid;
		usort( $first, static fn( array $a, array $b ): int => array( $a['at'], $a['ad'], $a['account'] ) <=> array( $b['at'], $b['ad'], $b['account'] ) );
		$assists = array();
		foreach ( $valid as $touch ) {
			if ( $touch['ad'] !== $winner['ad'] && ! in_array( $touch['ad'], $assists, true ) ) {
				$assists[] = $touch['ad'];
			}
		}
		sort( $assists, SORT_STRING );
		$credit             = $base;
		$credit['touch_id'] = $winner['id'];
		$credit['evidence'] = 'referral' === $winner['kind'] || 'verified' === $winner['kind'] ? $winner['kind'] : 'session';
		return array(
			'credit'   => $credit,
			'outcome'  => 'credited',
			'reason'   => 'last_verifiable_ad',
			'assists'  => $assists,
			'first_ad' => $first[0]['ad'],
			'ad'       => $winner['ad'],
		);
	}

	/**
	 * Separa clic, conversación y compra sin mezclar personas con pedidos.
	 *
	 * @param array<int,array<string,mixed>> $touches Toques de un período.
	 * @param array<int,array<string,mixed>> $credited Pedidos acreditados: `order_id`, `account_id`, `ad_id`.
	 * @return array<string,array{clicks:int,conversations:int,orders:int}> Por clave `cuenta:anuncio`.
	 */
	public function funnel( array $touches, array $credited ): array {
		$out      = array();
		$episodes = array();
		$orders   = array();
		$zero     = array(
			'clicks'        => 0,
			'conversations' => 0,
			'orders'        => 0,
		);
		foreach ( $touches as $touch ) {
			$ad = $touch['ad_id'] ?? null;
			if ( ! is_string( $ad ) || 1 !== preg_match( self::ID, $ad ) ) {
				continue;
			}
			$key         = (string) ( $touch['account_id'] ?? '' ) . ':' . $ad;
			$out[ $key ] = $out[ $key ] ?? $zero;
			if ( 'session' === ( $touch['evidence'] ?? null ) ) {
				++$out[ $key ]['clicks'];
			}
			$episode = $touch['episode_id'] ?? null;
			if ( is_string( $episode ) && ! isset( $episodes[ $key ][ $episode ] ) ) {
				$episodes[ $key ][ $episode ] = true;
				++$out[ $key ]['conversations'];
			}
		}
		foreach ( $credited as $row ) {
			$ad = $row['ad_id'] ?? null;
			$id = $row['order_id'] ?? null;
			if ( ! is_string( $ad ) || 1 !== preg_match( self::ID, $ad ) || ! is_int( $id ) ) {
				continue;
			}
			$key = (string) ( $row['account_id'] ?? '' ) . ':' . $ad;
			if ( isset( $orders[ $key ][ $id ] ) ) {
				continue; // Un pedido cuenta una vez, aunque se repita la fila.
			}
			$orders[ $key ][ $id ] = true;
			$out[ $key ]           = $out[ $key ] ?? $zero;
			++$out[ $key ]['orders'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Proyección exportable de un toque: lista cerrada y sin URL, correo ni identificadores de clic.
	 *
	 * @param array<string,mixed> $touch Fila de toque.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si un campo sensible o una URL viajan en la fila.
	 */
	public function project( array $touch ): array {
		foreach ( $touch as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), self::SENSITIVE, true ) ) {
				throw new InvalidArgumentException( 'Sensitive field.' );
			}
			if ( is_string( $value ) && 1 === preg_match( str_ends_with( (string) $key, '_at' ) ? '#://|@#' : '#://|@|\s#', $value ) ) {
				throw new InvalidArgumentException( 'Sensitive value.' );
			}
		}
		$out = array();
		foreach ( array( 'account_id', 'ad_id', 'campaign_code', 'evidence', 'occurred_at' ) as $field ) {
			$out[ $field ] = $touch[ $field ] ?? null;
		}
		return $out;
	}

	/**
	 * Convierte una fecha UTC con microsegundos en microsegundos.
	 *
	 * @param string $time Fecha `Y-m-d H:i:s.u`.
	 * @throws InvalidArgumentException Si no es válida.
	 */
	public static function micros( string $time ): int {
		return EpisodePolicy::micros( $time );
	}

	/**
	 * Suma días a una fecha UTC.
	 *
	 * @param string $time Fecha `Y-m-d H:i:s.u`.
	 * @param int    $days Días.
	 */
	private function after( string $time, int $days ): string {
		self::micros( $time );
		return ( new DateTimeImmutable( $time, new DateTimeZone( 'UTC' ) ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d H:i:s.u' );
	}
}
