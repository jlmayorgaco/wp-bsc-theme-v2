<?php
/**
 * Mundo de ensayo: adaptadores falsos construidos por diseño.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Simulation;

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Notify\Mail;
use BSC\Chat\Ports\AnalyticsStore;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Ports\SimulationStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Reloj, identidades, Woo, Meta, IA, correo, analítica, pagos y red, todos en memoria y sin efectos fuera del proceso.
 *
 * Esta clase no recibe credenciales, no lee variables de entorno ni opciones de WordPress y no llama a `wp_mail`, cron, `wpdb`
 * ni a ningún cliente HTTP: aunque existan llaves reales en el sitio, el mundo se construye igual y con valores sintéticos.
 * Cada ejecución y cada generación obtienen instancias propias, así que dos mundos nunca comparten estado.
 */
final class World {
	/**
	 * Fábrica para `Run::start()` y `Run::resume()`: recibe solo el ámbito de la ejecución.
	 */
	public static function factory(): Closure {
		return static fn( array $scope ): array => ( new self( $scope ) )->slots();
	}

	/**
	 * Almacén en memoria con la semántica del puerto. SIM02 aporta el persistente bajo el mismo contrato.
	 */
	public static function memory_store(): SimulationStore {
		return new class() implements SimulationStore {
			/** @var array<string,array<string,mixed>> */
			private array $runs = array();
			/** @var array<string,list<array<string,mixed>>> */
			private array $events = array();

			public function create( array $run ): bool {
				if ( isset( $this->runs[ $run['run_id'] ] ) ) {
					return false;
				}
				$this->runs[ $run['run_id'] ]   = $run;
				$this->events[ $run['run_id'] ] = array();
				return true;
			}

			public function find( string $run_id ): ?array {
				return $this->runs[ $run_id ] ?? null;
			}

			public function restart( string $run_id, int $from, string $now ): ?int {
				if ( ! isset( $this->runs[ $run_id ] ) || $this->runs[ $run_id ]['generation'] !== $from ) {
					return null;
				}
				$this->runs[ $run_id ]['generation'] = $from + 1;
				$this->runs[ $run_id ]['version']    = 0;
				$this->runs[ $run_id ]['now']        = $now;
				$this->events[ $run_id ]             = array();
				return $from + 1;
			}

			public function append( string $run_id, int $generation, int $expected_version, array $event, ?string $now ): array {
				$run = $this->runs[ $run_id ] ?? null;
				if ( null === $run || $run['generation'] !== $generation ) {
					return array( 'status' => 'gone', 'event' => null, 'version' => 0 );
				}
				foreach ( $this->events[ $run_id ] as $known ) {
					if ( $known['event_id'] === $event['event_id'] ) {
						return array( 'status' => hash_equals( $known['hash'], $event['hash'] ) ? 'replayed' : 'conflict', 'event' => $known, 'version' => $run['version'] );
					}
				}
				if ( $expected_version !== $run['version'] ) {
					return array( 'status' => 'stale', 'event' => null, 'version' => $run['version'] );
				}
				$version                        = $run['version'] + 1;
				$this->runs[ $run_id ]['version'] = $version;
				if ( null !== $now ) {
					$this->runs[ $run_id ]['now'] = $now;
				}
				$this->events[ $run_id ][] = $event + array( 'version' => $version, 'result' => null, 'settled' => false );
				return array( 'status' => 'stored', 'event' => null, 'version' => $version );
			}

			public function settle( string $run_id, int $generation, string $event_id, array $result ): bool {
				if ( ! isset( $this->runs[ $run_id ] ) || $this->runs[ $run_id ]['generation'] !== $generation ) {
					return false;
				}
				foreach ( $this->events[ $run_id ] as $index => $known ) {
					if ( $known['event_id'] === $event_id ) {
						$this->events[ $run_id ][ $index ]['result']  = $result;
						$this->events[ $run_id ][ $index ]['settled'] = true;
						return true;
					}
				}
				return false;
			}

			public function events( string $run_id, int $after ): array {
				return array_values( array_filter( $this->events[ $run_id ] ?? array(), static fn( array $event ): bool => $event['version'] > $after ) );
			}

			public function delete( string $run_id ): bool {
				$had = isset( $this->runs[ $run_id ] );
				unset( $this->runs[ $run_id ], $this->events[ $run_id ] );
				return $had;
			}

			public function sweep( string $site, string $now ): int {
				$count = 0;
				foreach ( $this->runs as $id => $run ) {
					if ( $run['site'] === $site && $run['expires_at'] <= $now ) {
						$this->delete( $id );
						++$count;
					}
				}
				return $count;
			}
		};
	}

	/**
	 * Ámbito de la ejecución.
	 *
	 * @param array<string,mixed> $scope `run_id`, `site`, `actor`, `seed`, `timezone`, `generation`, `start`, `now`.
	 */
	public function __construct( private array $scope ) {}

	/**
	 * Los nueve adaptadores, todos declarados simulados.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function slots(): array {
		$clock    = $this->clock();
		$network  = $this->network();
		$ids      = $this->identities();
		$woo      = $this->woo();
		$meta     = $this->meta( $clock );
		$ai       = $this->ai();
		$mail     = $this->mail();
		$stats    = $this->analytics();
		$payments = $this->payments();
		$slot     = static fn( object $adapter, Closure $effects ): array => array(
			'adapter'   => $adapter,
			'simulated' => true,
			'effects'   => $effects,
		);
		return array(
			'clock'      => $slot( $clock, static fn(): int => 0 ) + array( 'set' => static fn( DateTimeImmutable $at ) => $clock->set( $at ) ),
			'identities' => $slot( $ids, static fn(): int => 0 ),
			'woo'        => $slot( $woo, static fn(): int => $woo->effects() ),
			'meta'       => $slot( $meta, static fn(): int => $meta->effects() ),
			'ai'         => $slot( $ai, static fn(): int => $ai->effects() ),
			'mail'       => $slot( $mail, static fn(): int => $mail->effects() ),
			'analytics'  => $slot( $stats, static fn(): int => $stats->effects() ),
			'payments'   => $slot( $payments, static fn(): int => $payments->effects() ),
			'network'    => $slot( $network, static fn(): int => $network->attempts() ),
		);
	}

	/** Reloj virtual en UTC, movido solo por la ejecución. */
	private function clock(): object {
		$start = new DateTimeImmutable( (string) $this->scope['now'], new DateTimeZone( 'UTC' ) );
		return new class( $start ) implements Clock {
			public function __construct( private DateTimeImmutable $instant ) {}
			public function now(): DateTimeImmutable {
				return $this->instant;
			}
			public function set( DateTimeImmutable $at ): void {
				$this->instant = $at->setTimezone( new DateTimeZone( 'UTC' ) );
			}
		};
	}

	/** Red denegada: cualquier intento se cuenta y falla. */
	private function network(): object {
		return new class() {
			private int $attempts = 0;
			public function request( string $url, array $options = array() ): never {
				++$this->attempts;
				throw new RuntimeException( 'Network access is disabled in simulation.' );
			}
			public function attempts(): int {
				return $this->attempts;
			}
		};
	}

	/** Identidades sintéticas derivadas de la semilla: nombres ficticios, teléfonos de rango de ficción y correos `.invalid`. */
	private function identities(): object {
		$seed = (int) $this->scope['seed'];
		return new class( $seed ) {
			private const NAMES = array( 'Camila', 'Valentina', 'Mariana', 'Daniela', 'Sofía', 'Laura', 'Juliana', 'Paula' );
			private const LAST  = array( 'Rojas', 'Mejía', 'Cardona', 'Ospina', 'Giraldo', 'Pardo', 'Vélez', 'Salazar' );
			public function __construct( private int $seed ) {}
			/**
			 * @return array{id:string,name:string,phone:string,email:string}
			 */
			public function customer( int $n ): array {
				return $this->person( 'customer', $n, 'cliente' );
			}
			/**
			 * @return array{id:string,name:string,phone:string,email:string}
			 */
			public function agent( int $n ): array {
				return $this->person( 'agent', $n, 'asesora' );
			}
			/**
			 * @return array{id:string,name:string,phone:string,email:string}
			 */
			private function person( string $stream, int $n, string $mail ): array {
				$first = self::NAMES[ Run::draw( $this->seed, $stream . '.first', $n, 0, 7 ) ];
				$last  = self::LAST[ Run::draw( $this->seed, $stream . '.last', $n, 0, 7 ) ];
				$tail  = str_pad( (string) Run::draw( $this->seed, $stream . '.phone', $n, 0, 9999 ), 4, '0', STR_PAD_LEFT );
				$code  = substr( hash( 'sha256', $this->seed . '|' . $stream . '|' . $n ), 0, 8 );
				return array(
					'id'    => 'sim-' . $stream . '-' . $code,
					'name'  => $first . ' ' . $last,
					'phone' => '573005550' . substr( $tail, 0, 3 ),
					'email' => $mail . $n . '.' . $code . '@example.invalid',
				);
			}
		};
	}

	/** Libro de pedidos de la ejecución. Los números parten de 1001 en cada mundo, sin tocar WooCommerce. */
	private function woo(): object {
		return new class() {
			/** @var array<int,array<string,mixed>> */
			private array $orders = array();
			/** @var array<string,int> */
			private array $keys = array();
			/**
			 * @param array<int,array{sku:string,qty:int,price_cop:int}> $lines Líneas.
			 * @return array<string,mixed>
			 */
			public function place( string $key, array $lines ): array {
				if ( isset( $this->keys[ $key ] ) ) {
					return $this->orders[ $this->keys[ $key ] ];
				}
				$total = 0;
				foreach ( $lines as $line ) {
					$total += max( 0, (int) $line['qty'] ) * max( 0, (int) $line['price_cop'] );
				}
				$id                   = 1001 + count( $this->orders );
				$this->orders[ $id ]  = array( 'id' => $id, 'status' => 'pending', 'currency' => 'COP', 'lines' => $lines, 'total_cop' => $total );
				$this->keys[ $key ]   = $id;
				return $this->orders[ $id ];
			}
			/** @return array<string,mixed>|null */
			public function find( int $id ): ?array {
				return $this->orders[ $id ] ?? null;
			}
			public function mark( int $id, string $status ): bool {
				if ( ! isset( $this->orders[ $id ] ) ) {
					return false;
				}
				$this->orders[ $id ]['status'] = $status;
				return true;
			}
			public function effects(): int {
				return count( $this->orders );
			}
		};
	}

	/** Meta con el transporte real de pruebas y una solicitud que solo anota: ningún byte sale del proceso. */
	private function meta( object $clock ): object {
		$sent    = array();
		$request = static function ( string $url, string $token, array $payload ) use ( &$sent ): array {
			$sent[] = array( 'to' => (string) ( $payload['to'] ?? $payload['recipient']['id'] ?? '' ), 'body' => (string) ( $payload['text']['body'] ?? $payload['message']['text'] ?? '' ) );
			return array( 'status' => 200, 'body' => array( 'message_id' => 'sim-msg-' . count( $sent ) ) );
		};
		$transport = new Transport( 'whatsapp', 'v22.0', array( 'sim-account' => array( 'destination' => '570000000000', 'token' => 'sim-token' ) ), $clock, $request );
		return new class( $transport, $sent ) implements ChannelAdapter {
			/** @param list<array{to:string,body:string}> $sent */
			public function __construct( private Transport $transport, private array &$sent ) {}
			public function normalize( array $data ): InboundEvent {
				return $this->transport->normalize( $data );
			}
			public function send( string $account, string $sender, string $body ): DeliveryResult {
				return $this->transport->send( $account, $sender, $body );
			}
			/** @return list<array{to:string,body:string}> */
			public function outbox(): array {
				return $this->sent;
			}
			public function effects(): int {
				return count( $this->sent );
			}
		};
	}

	/** Asistente simulado existente, sin proveedor ni llave. */
	private function ai(): object {
		return new class() implements IntentClassifier, ReplyWriter {
			private int $calls = 0;
			private SimulatedAssistant $assistant;
			public function __construct() {
				$this->assistant = new SimulatedAssistant();
			}
			public function classify( SafeContext $context ): Intent {
				++$this->calls;
				return $this->assistant->classify( $context );
			}
			public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
				++$this->calls;
				return $this->assistant->write( $context, $observations, $guidance );
			}
			public function usage(): ?array {
				return $this->assistant->usage();
			}
			public function effects(): int {
				return $this->calls;
			}
		};
	}

	/** Correo del equipo: valida con la clase real y entrega a una bandeja en memoria, nunca a `wp_mail`. */
	private function mail(): object {
		$box  = array();
		$mail = new Mail(
			static fn( int $user ): string => 'equipo' . $user . '@example.invalid',
			static function ( string $to, string $subject, string $body ) use ( &$box ): bool {
				$box[] = array( 'to' => $to, 'subject' => $subject, 'body' => $body );
				return true;
			}
		);
		return new class( $mail, $box ) {
			/** @param list<array{to:string,subject:string,body:string}> $box */
			public function __construct( private Mail $mail, private array &$box ) {}
			public function send( int $user, string $subject, string $body ): bool {
				return $this->mail->send( $user, $subject, $body );
			}
			/** @return list<array{to:string,subject:string,body:string}> */
			public function outbox(): array {
				return $this->box;
			}
			public function effects(): int {
				return count( $this->box );
			}
		};
	}

	/** Analítica en memoria. Nada llega a tablas, Pixel, CAPI ni GA4. */
	private function analytics(): object {
		return new class() implements AnalyticsStore {
			/** @var array<string,list<array<string,mixed>>> */
			private array $facts = array();
			private int $puts    = 0;
			public function put( string $table, array $fact ): void {
				if ( 1 !== preg_match( '/^[a-z_]{1,40}$/D', $table ) ) {
					throw new \InvalidArgumentException( 'invalid_table' );
				}
				$this->facts[ $table ][] = $fact;
				++$this->puts;
			}
			public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
				return array_values(
					array_filter(
						$this->facts[ $table ] ?? array(),
						static fn( array $fact ): bool => ! isset( $fact['occurred_at'] ) || ( $fact['occurred_at'] >= $from && $fact['occurred_at'] < $until )
					)
				);
			}
			public function purge( string $now ): void {}
			public function effects(): int {
				return $this->puts;
			}
		};
	}

	/** Pasarela ficticia, idempotente por clave. Nunca contacta a un proveedor de cobro. */
	private function payments(): object {
		return new class() {
			/** @var array<string,array<string,mixed>> */
			private array $charges = array();
			/** @var array<string,array<string,mixed>> */
			private array $refunds = array();
			/** @return array<string,mixed> */
			public function charge( string $key, int $order_id, int $amount_cop ): array {
				if ( $amount_cop < 1 ) {
					throw new \InvalidArgumentException( 'invalid_amount' );
				}
				return $this->charges[ $key ] ??= array( 'id' => 'sim-pay-' . ( count( $this->charges ) + 1 ), 'order_id' => $order_id, 'amount_cop' => $amount_cop, 'status' => 'approved' );
			}
			/** @return array<string,mixed> */
			public function refund( string $key, string $payment_id, int $amount_cop ): array {
				if ( isset( $this->refunds[ $key ] ) ) {
					return $this->refunds[ $key ];
				}
				$paid = 0;
				foreach ( $this->charges as $charge ) {
					if ( $charge['id'] === $payment_id ) {
						$paid = $charge['amount_cop'];
					}
				}
				$back = array_sum( array_column( array_filter( $this->refunds, static fn( array $r ): bool => $r['payment_id'] === $payment_id ), 'amount_cop' ) );
				if ( $amount_cop < 1 || $amount_cop + $back > $paid ) {
					throw new \InvalidArgumentException( 'invalid_amount' );
				}
				return $this->refunds[ $key ] = array( 'id' => 'sim-ref-' . ( count( $this->refunds ) + 1 ), 'payment_id' => $payment_id, 'amount_cop' => $amount_cop );
			}
			public function net( string $payment_id ): int {
				$paid = 0;
				foreach ( $this->charges as $charge ) {
					$paid += $charge['id'] === $payment_id ? $charge['amount_cop'] : 0;
				}
				foreach ( $this->refunds as $refund ) {
					$paid -= $refund['payment_id'] === $payment_id ? $refund['amount_cop'] : 0;
				}
				return $paid;
			}
			public function effects(): int {
				return count( $this->charges ) + count( $this->refunds );
			}
		};
	}
}
