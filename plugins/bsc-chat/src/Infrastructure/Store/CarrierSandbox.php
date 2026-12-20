<?php
/**
 * Transportadora falsa, determinista y sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Ports\CarrierGateway;
use InvalidArgumentException;

/**
 * Cumple `CarrierGateway` en memoria para ensayar emisión, consulta, cancelación y conciliación sin crear guías reales.
 *
 * Las guías llevan el prefijo `SBX` y un enlace `https://sandbox.invalid/...`: dominio reservado que `OnTracking::carrier()` no autoriza,
 * así que una guía de ensayo nunca puede pasar por una guía real ni producir un aviso a la clienta. Nada se escribe fuera del objeto.
 * Mismo orden de llamadas, mismos resultados: no hay reloj, azar ni red.
 *
 * Los fallos se programan con `inject()`; el avance de la guía con `advance()`. Ninguno de los dos forma parte del contrato.
 */
final class CarrierSandbox implements CarrierGateway {
	/** Operaciones donde se puede programar un fallo. */
	private const OPERATIONS = array( 'issue', 'cancel', 'query', 'reconcile' );
	/** Fallos: `down` (cierto, no procesó), `timeout_lost` (incierto, no procesó) y `timeout_applied` (incierto, sí procesó). */
	private const FAULTS = array( 'down', 'timeout_lost', 'timeout_applied' );
	/** Orden de los estados de una guía. */
	private const FLOW = array( self::STATE_ISSUED, self::STATE_PICKED_UP, self::STATE_IN_TRANSIT, self::STATE_DELIVERED );
	/** Campos del envío. */
	private const FIELDS = array( 'order_id', 'city_code', 'recipient_name', 'phone', 'address', 'declared_value', 'weight_grams', 'pieces', 'cod_amount' );

	/**
	 * Intentos por clave.
	 *
	 * @var array<string,array{kind:string,hash:string,order:int,guide:string,state:string,applied:bool}>
	 */
	private array $attempts = array();
	/**
	 * Guías por código.
	 *
	 * @var array<string,array{order:int,state:string,key:string}>
	 */
	private array $guides = array();
	/**
	 * Guía vigente por pedido.
	 *
	 * @var array<int,string>
	 */
	private array $active = array();
	/**
	 * Bloqueos por intento incierto (`order:N` o `guide:CÓDIGO` → clave).
	 *
	 * @var array<string,string>
	 */
	private array $locks = array();
	/**
	 * Fallos programados por operación.
	 *
	 * @var array<string,list<string>>
	 */
	private array $faults = array();

	/**
	 * Define la cobertura del ensayo.
	 *
	 * @param array<int,string> $covered Códigos DANE de municipio con cobertura.
	 */
	public function __construct( private readonly array $covered = array( '11001', '05001', '76001', '08001' ) ) {}

	/** Clave de la transportadora de ensayo. */
	public function key(): string {
		return 'sandbox';
	}

	/** El ensayo nunca es una integración activa. */
	public function live(): bool {
		return false;
	}

	/**
	 * Programa un fallo para la siguiente llamada de una operación (se consumen en orden).
	 *
	 * @param string $operation `issue`, `cancel`, `query` o `reconcile`.
	 * @param string $fault `down`, `timeout_lost` o `timeout_applied` (los dos últimos solo en `issue` y `cancel`).
	 * @throws InvalidArgumentException Si la operación o el fallo no existen.
	 */
	public function inject( string $operation, string $fault ): void {
		$timeout = 0 === strpos( $fault, 'timeout_' );
		if ( ! in_array( $operation, self::OPERATIONS, true ) || ! in_array( $fault, self::FAULTS, true )
			|| ( $timeout && ! in_array( $operation, array( 'issue', 'cancel' ), true ) ) ) {
			throw new InvalidArgumentException( 'Fallo no programable.' );
		}
		$this->faults[ $operation ][] = $fault;
	}

	/**
	 * Avanza una guía un paso en su recorrido. Solo del ensayo.
	 *
	 * @param string $guide Código de guía.
	 * @param string $state Estado siguiente (`picked_up`, `in_transit` o `delivered`).
	 * @throws InvalidArgumentException Si la guía no existe o el salto no es hacia adelante.
	 */
	public function advance( string $guide, string $state ): void {
		$from = isset( $this->guides[ $guide ] ) ? array_search( $this->guides[ $guide ]['state'], self::FLOW, true ) : false;
		$to   = array_search( $state, self::FLOW, true );
		if ( false === $from || false === $to || $to <= $from ) {
			throw new InvalidArgumentException( 'Avance no permitido.' );
		}
		$this->guides[ $guide ]['state'] = $state;
	}

	/**
	 * Consulta una guía del ensayo.
	 *
	 * @param string $guide Código de guía.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function query( string $guide ): array {
		if ( 'down' === $this->fault( 'query' ) ) {
			return $this->result( self::UNAVAILABLE, 'carrier_down' );
		}
		return isset( $this->guides[ $guide ] )
			? $this->result( self::FOUND, '', $guide, $this->guides[ $guide ]['state'] )
			: $this->result( self::NOT_FOUND, 'unknown_guide' );
	}

	/**
	 * Emite una guía ficticia.
	 *
	 * @param string              $idempotency_key Clave del intento.
	 * @param array<string,mixed> $shipment Datos del envío.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function issue( string $idempotency_key, array $shipment ): array {
		if ( ! $this->valid_key( $idempotency_key ) ) {
			return $this->result( self::REJECTED, 'invalid_key' );
		}
		$bad = $this->invalid_fields( $shipment );
		if ( array() !== $bad ) {
			return $this->result( self::REJECTED, 'invalid_shipment:' . implode( ',', $bad ) );
		}
		$order = (int) $shipment['order_id'];
		$hash  = $this->digest( 'issue', $shipment );
		$seen  = $this->known( $idempotency_key, $hash );
		if ( null !== $seen ) {
			return $seen;
		}
		$lock = $this->locks[ 'order:' . $order ] ?? null;
		if ( null !== $lock && $lock !== $idempotency_key ) {
			return $this->result( self::BLOCKED, 'uncertain_pending' );
		}
		if ( ! in_array( (string) $shipment['city_code'], $this->covered, true ) ) {
			return $this->result( self::REJECTED, 'out_of_coverage' );
		}
		if ( isset( $this->active[ $order ] ) ) {
			return $this->result( self::REJECTED, 'duplicate_order', $this->active[ $order ], $this->guides[ $this->active[ $order ] ]['state'] );
		}
		$fault = $this->fault( 'issue' );
		if ( 'down' === $fault ) {
			return $this->result( self::UNAVAILABLE, 'carrier_down' );
		}
		$attempt = array(
			'kind'    => 'issue',
			'hash'    => $hash,
			'order'   => $order,
			'guide'   => '',
			'state'   => 'done',
			'applied' => false,
		);
		if ( 'timeout_lost' === $fault ) {
			$attempt['state']                   = 'uncertain';
			$this->attempts[ $idempotency_key ] = $attempt;
			$this->locks[ 'order:' . $order ]   = $idempotency_key;
			return $this->result( self::UNCERTAIN, 'timeout' );
		}
		$guide                  = 'SBX' . strtoupper( substr( hash( 'sha256', 'sbx|' . $idempotency_key ), 0, 10 ) );
		$attempt['guide']       = $guide;
		$attempt['applied']     = true;
		$this->guides[ $guide ] = array(
			'order' => $order,
			'state' => self::STATE_ISSUED,
			'key'   => $idempotency_key,
		);
		$this->active[ $order ] = $guide;
		if ( 'timeout_applied' === $fault ) {
			$attempt['state']                   = 'uncertain';
			$this->attempts[ $idempotency_key ] = $attempt;
			$this->locks[ 'order:' . $order ]   = $idempotency_key;
			return $this->result( self::UNCERTAIN, 'timeout' );
		}
		$this->attempts[ $idempotency_key ] = $attempt;
		return $this->result( self::ISSUED, '', $guide, self::STATE_ISSUED );
	}

	/**
	 * Cancela una guía ficticia que aún no fue recogida.
	 *
	 * @param string $idempotency_key Clave del intento.
	 * @param string $guide Código de guía.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function cancel( string $idempotency_key, string $guide ): array {
		if ( ! $this->valid_key( $idempotency_key ) ) {
			return $this->result( self::REJECTED, 'invalid_key' );
		}
		$hash = $this->digest( 'cancel', $guide );
		$seen = $this->known( $idempotency_key, $hash );
		if ( null !== $seen ) {
			return $seen;
		}
		if ( ! isset( $this->guides[ $guide ] ) ) {
			return $this->result( self::NOT_FOUND, 'unknown_guide' );
		}
		if ( isset( $this->locks[ 'guide:' . $guide ] ) ) {
			return $this->result( self::BLOCKED, 'uncertain_pending' );
		}
		$state = $this->guides[ $guide ]['state'];
		if ( self::STATE_CANCELLED === $state ) {
			return $this->result( self::ALREADY_CANCELLED, '', $guide, $state );
		}
		if ( self::STATE_ISSUED !== $state ) {
			return $this->result( self::NOT_CANCELLABLE, 'already_dispatched', $guide, $state );
		}
		$fault = $this->fault( 'cancel' );
		if ( 'down' === $fault ) {
			return $this->result( self::UNAVAILABLE, 'carrier_down' );
		}
		$order   = $this->guides[ $guide ]['order'];
		$attempt = array(
			'kind'    => 'cancel',
			'hash'    => $hash,
			'order'   => $order,
			'guide'   => $guide,
			'state'   => 'done',
			'applied' => 'timeout_lost' !== $fault,
		);
		if ( $attempt['applied'] ) {
			$this->guides[ $guide ]['state'] = self::STATE_CANCELLED;
			unset( $this->active[ $order ] );
		}
		if ( null !== $fault ) {
			$attempt['state']                   = 'uncertain';
			$this->attempts[ $idempotency_key ] = $attempt;
			$this->locks[ 'guide:' . $guide ]   = $idempotency_key;
			$this->locks[ 'order:' . $order ]   = $idempotency_key;
			return $this->result( self::UNCERTAIN, 'timeout' );
		}
		$this->attempts[ $idempotency_key ] = $attempt;
		return $this->result( self::CANCELLED, '', $guide, self::STATE_CANCELLED );
	}

	/**
	 * Resuelve un intento incierto con su clave.
	 *
	 * @param string $idempotency_key Clave del intento.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function reconcile( string $idempotency_key ): array {
		if ( ! isset( $this->attempts[ $idempotency_key ] ) ) {
			return $this->result( self::NOT_FOUND, 'unknown_key' );
		}
		if ( 'down' === $this->fault( 'reconcile' ) ) {
			return $this->result( self::UNAVAILABLE, 'carrier_down' );
		}
		$attempt = $this->attempts[ $idempotency_key ];
		if ( 'uncertain' !== $attempt['state'] ) {
			return $this->replay( $attempt );
		}
		unset( $this->locks[ 'order:' . $attempt['order'] ] );
		if ( 'cancel' === $attempt['kind'] ) {
			unset( $this->locks[ 'guide:' . $attempt['guide'] ] );
		}
		if ( ! $attempt['applied'] ) {
			unset( $this->attempts[ $idempotency_key ] );
			return $this->result( self::NOT_FOUND, 'not_processed' );
		}
		$this->attempts[ $idempotency_key ]['state'] = 'done';
		return 'issue' === $attempt['kind']
			? $this->result( self::ISSUED, 'reconciled', $attempt['guide'], $this->guides[ $attempt['guide'] ]['state'] )
			: $this->result( self::CANCELLED, 'reconciled', $attempt['guide'], self::STATE_CANCELLED );
	}

	/**
	 * Resultado de una clave ya usada, o null si es nueva.
	 *
	 * @param string $key Clave.
	 * @param string $hash Huella de lo que se pide ahora.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}|null
	 */
	private function known( string $key, string $hash ): ?array {
		if ( ! isset( $this->attempts[ $key ] ) ) {
			return null;
		}
		$attempt = $this->attempts[ $key ];
		if ( $attempt['hash'] !== $hash ) {
			return $this->result( self::CONFLICT, 'key_reused' );
		}
		return 'uncertain' === $attempt['state'] ? $this->result( self::BLOCKED, 'uncertain_pending' ) : $this->replay( $attempt );
	}

	/**
	 * Resultado guardado de un intento resuelto, marcado como repetido.
	 *
	 * @param array{kind:string,hash:string,order:int,guide:string,state:string,applied:bool} $attempt Intento.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	private function replay( array $attempt ): array {
		return $this->result( self::REPLAYED, $attempt['kind'], $attempt['guide'], $this->guides[ $attempt['guide'] ]['state'] ?? '' );
	}

	/**
	 * Siguiente fallo programado de la operación, si lo hay.
	 *
	 * @param string $operation Operación.
	 */
	private function fault( string $operation ): ?string {
		return isset( $this->faults[ $operation ] ) ? array_shift( $this->faults[ $operation ] ) : null;
	}

	/**
	 * Forma única de respuesta. Sin datos personales.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param string $guide Código de guía.
	 * @param string $state Estado de la guía.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	private function result( string $status, string $reason = '', string $guide = '', string $state = '' ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'carrier' => $this->key(),
			'guide'   => $guide,
			'link'    => '' === $guide ? '' : 'https://sandbox.invalid/guias/' . $guide,
			'state'   => $state,
		);
	}

	/**
	 * Huella estable de lo que pide una operación.
	 *
	 * @param string $kind `issue` o `cancel`.
	 * @param mixed  $payload Envío o código de guía.
	 */
	private function digest( string $kind, mixed $payload ): string {
		if ( is_array( $payload ) ) {
			ksort( $payload );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return hash( 'sha256', $kind . '|' . json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Clave idempotente válida.
	 *
	 * @param string $key Clave.
	 */
	private function valid_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9:_-]{8,64}$/D', $key );
	}

	/**
	 * Campos del envío que faltan, sobran o tienen valor inválido. Solo nombres, nunca valores.
	 *
	 * @param array<string,mixed> $s Envío.
	 * @return list<string>
	 */
	private function invalid_fields( array $s ): array {
		$bad = array();
		foreach ( array_keys( $s ) as $name ) {
			if ( ! in_array( $name, self::FIELDS, true ) ) {
				$bad[] = (string) $name;
			}
		}
		$int = static fn( mixed $v, int $min, int $max ): bool => is_int( $v ) && $v >= $min && $v <= $max;
		$str = static fn( mixed $v, string $pattern ): bool => is_string( $v ) && 1 === preg_match( $pattern, $v );
		$ok  = array(
			'order_id'       => $int( $s['order_id'] ?? null, 1, PHP_INT_MAX ),
			'city_code'      => $str( $s['city_code'] ?? null, '/^[0-9]{5}$/D' ),
			'recipient_name' => $str( $s['recipient_name'] ?? null, '/^\S.{0,79}$/Du' ),
			'phone'          => $str( $s['phone'] ?? null, '/^[0-9]{10}$/D' ),
			'address'        => $str( $s['address'] ?? null, '/^\S.{0,119}$/Du' ),
			'declared_value' => $int( $s['declared_value'] ?? null, 1, 50000000 ),
			'weight_grams'   => $int( $s['weight_grams'] ?? null, 1, 70000 ),
			'pieces'         => $int( $s['pieces'] ?? null, 1, 10 ),
			'cod_amount'     => $int( $s['cod_amount'] ?? null, 0, 50000000 ),
		);
		foreach ( $ok as $name => $good ) {
			if ( ! $good ) {
				$bad[] = $name;
			}
		}
		return $bad;
	}
}
