<?php
/**
 * Detectar retrasos y confirmar recepción sin duplicar avisos (VT15).
 *
 * Sobre la base desechable, con la pila real de persistencia (ChatStore, ReplyQueue, UnitOfWork, AuditStore), `Transfer`,
 * `Tracking`, `Delivery`, `AskAboutDelivery`, `RecordDeliveryReply`, `OpenIssue`, `DeliveryWatch` y la transportadora de ensayo
 * (`CarrierSandbox`, sin red). WordPress y WooCommerce son dobles; el reloj es fijo y avanza solo cuando la prueba lo mueve.
 * Datos sintéticos. La lista corre directa e invertida, y después con dos procesos a la vez. Al final borra sus tablas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\AfterSales\AskAboutDelivery;
use BSC\Chat\Application\AfterSales\DeliveryWatch;
use BSC\Chat\Application\AfterSales\OpenIssue;
use BSC\Chat\Application\AfterSales\RecordDeliveryReply;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Infrastructure\Store\Delivery as DeliveryStore;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

// ------------------------------------------------------------------ dobles de WordPress y WooCommerce

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Superficie mínima de wpdb sobre una conexión real. Registra cada sentencia. */
final class Vt15Db {
	public string $last_error = '';
	/** @var list<string> */
	public array $log = array();

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla con %s y %d. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Vt15Db::class, 'wpdb' );

/** Línea de envío del pedido. */
final class Vt15Shipping {
	/** @param string $id Método. */
	public function __construct( private string $id ) {}

	/** Método. */
	public function get_method_id(): string {
		return $this->id;
	}
}

/** Pedido de WooCommerce: solo lo que lee el módulo. Guarda qué claves se escribieron y la dirección, que nunca debe cambiar. */
class WC_Order {
	/** @var array<string,mixed> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	/** @var list<string> */
	public array $written = array();
	/** @var list<string> */
	public array $methods = array( 'flat_rate' );
	/** @var array<string,string> */
	public array $address    = array(
		'line' => 'Calle 1 # 2-3',
		'city' => 'Bogotá',
	);
	public string $status    = 'processing';
	public int $customer     = 0;
	public bool $has_paid_at = true;

	/** @param int $id Identificador. */
	public function __construct( public int $id = 0 ) {}

	/** Número visible. */
	public function get_order_number(): string {
		return (string) $this->id;
	}

	/** Estado. */
	public function get_status(): string {
		return $this->status;
	}

	/** Cliente registrado, o cero. */
	public function get_customer_id(): int {
		return $this->customer;
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?object {
		return $this->has_paid_at ? new DateTimeImmutable( 'now' ) : null;
	}

	/** @return list<Vt15Shipping> */
	public function get_shipping_methods(): array {
		return array_map( static fn( string $id ): Vt15Shipping => new Vt15Shipping( $id ), $this->methods );
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		$this->written[]    = $key;
		$this->meta[ $key ] = $value;
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
		$this->written[] = '-' . $key;
		unset( $this->meta[ $key ] );
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** Guarda. */
	public function save(): int {
		return $this->id;
	}
}

$GLOBALS['vt15_orders'] = array();

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['vt15_orders'][ $id ] ?? null;
}

/** Reloj que sigue la bandera `now`. */
final class Vt15Clock implements Clock {
	/** @param ArrayObject<string,mixed> $flags Banderas del entorno. */
	public function __construct( private ArrayObject $flags ) {}

	/** Instante. */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . (int) $this->flags['now'] );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

const VT15_NOW = 1797681600; // 2026-12-19 12:00:00 UTC = 07:00 en Bogotá (UTC-5, sin horario de verano).
const VT15_DAY = 86400;

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function v_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Identificador de 36 caracteres, como los de la base. */
function v_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Pila completa sobre una conexión.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @param string $delivery Plantilla `delivery.md`.
 * @return array<string,mixed>
 */
function v_env( mysqli $conn, string $prefix, string $delivery ): array {
	$db       = new Vt15Db( $conn, $prefix );
	$work     = new UnitOfWork( $db );
	$crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit    = new AuditStore( $db, $work );
	$store    = new ChatStore( $db, $work, $crypto, $audit );
	$queue    = new ReplyQueue( $db, $work );
	$flags    = new ArrayObject(
		array(
			'enabled' => true,
			'watch'   => true,
			'allows'  => true,
			'transit' => array( 'servientrega' => 3 ),
			'carrier' => null,
			'now'     => VT15_NOW,
		)
	);
	$clock    = new Vt15Clock( $flags );
	$copy     = new MarkdownReplies( array( 'messages/es_CO/delivery.md' => array( 'text' => $delivery ) ) );
	$tracking = new Tracking( $db, $work );
	$ledger   = new DeliveryStore( $db, $work, $tracking );
	$transfer = new Transfer( $store, $work, static fn(): bool => false, static fn(): bool => false, static fn(): bool => false, $clock, static function ( Conversation $thread ): void {} );
	$enabled  = static fn(): bool => $flags['enabled'];
	$issue    = new OpenIssue( $ledger, $transfer, $store, $work, $audit, $clock, $enabled, static fn( int $id ): string => 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit' );
	$ask      = new AskAboutDelivery(
		$ledger,
		$store,
		$work,
		$copy,
		$clock,
		static fn( Conversation $thread, $question ) => $queue->enqueue_bot( $thread ),
		$enabled,
		static fn( string $channel, string $thread_id, int $team_id ): bool => $flags['allows'],
		static fn( string $carrier ): ?int => $flags['transit'][ $carrier ] ?? null
	);
	$reply    = new RecordDeliveryReply( $ledger, $issue, $store, $work, $copy, $clock, static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), $enabled, static fn( array $order ): ?string => null );
	$on       = new OnTracking( $tracking, $store, $work, $copy, $audit, $clock, static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => true, static fn( string $channel ): bool => true, static fn(): int => VT15_NOW - 3600 );
	$sandbox  = new CarrierSandbox();
	$guides   = new ArrayObject();
	$queries  = new ArrayObject( array( 'n' => 0 ) );
	$carrier  = static function ( array $order ) use ( $flags, $sandbox, $guides, $queries ): ?string {
		++$queries['n'];
		if ( 'throw' === $flags['carrier'] ) {
			throw new RuntimeException( 'carrier_down' );
		}
		if ( 'sandbox' !== $flags['carrier'] ) {
			return $flags['carrier'];
		}
		$guide = $guides[ (string) $order['code'] ] ?? null;
		if ( null === $guide ) {
			return null;
		}
		$found = $sandbox->query( (string) $guide );
		return CarrierGateway::FOUND === $found['status'] ? $found['state'] : null;
	};
	// Aviso interno al equipo: una nota interna en el hilo del pedido, dentro de la transacción de la alerta. Sin datos de la clienta.
	$alert = static function ( int $order_id, array $order, int $due ) use ( $store ): void {
		$thread = $store->get( (string) $order['thread_mark'], 1 );
		if ( null === $thread ) {
			throw new DomainException( 'stale_thread' );
		}
		$store->append( $thread->id, 1, new Message( $thread->sequence_no + 1, 'system', 'event', 'Retraso de entrega: el pedido #' . $order['number'] . ' superó el plazo estimado (' . gmdate( 'Y-m-d H:i', $due ) . ' UTC) sin acuse de entrega.', Delivery::Internal ), $thread->version );
	};
	$watch = new DeliveryWatch(
		$ledger,
		$work,
		$clock,
		static fn(): bool => $flags['enabled'] && $flags['watch'],
		static fn( string $c ): ?int => $flags['transit'][ $c ] ?? null,
		$carrier,
		$alert,
		static fn( int $order_id ): string => $ask->handle( $order_id, true )
	);
	return compact( 'conn', 'prefix', 'db', 'work', 'store', 'queue', 'flags', 'tracking', 'ledger', 'ask', 'reply', 'issue', 'on', 'watch', 'sandbox', 'guides', 'queries' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function v_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function v_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Un hilo con un mensaje de la clienta y un pedido despachado con guía de Servientrega, vinculado con las marcas del chat.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt `saved_at`, `code`, `status`, `human`, `sandbox`.
 * @return array<string,mixed>
 */
function v_world( array $env, array $opt = array() ): array {
	static $n = 0;
	++$n;
	$c        = $env['conn'];
	$store    = $env['store'];
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'vt15-' . bin2hex( random_bytes( 6 ) ) . '-' . $n ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, quiero saber de mi pedido', Delivery::Received ), $thread->version );
	if ( ! empty( $opt['human'] ) ) {
		$store->save( $thread->take( 7 ), $thread->version );
	}
	$order_id      = random_int( 1000000, 900000000 );
	$order         = new WC_Order( $order_id );
	$order->status = (string) ( $opt['status'] ?? 'shipped' );
	$code          = (string) ( $opt['code'] ?? (string) random_int( 100000000000, 999999999999 ) );
	$order->update_meta_data( '_bsc_tracking_code', $code );
	$order->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=' . trim( $code ) );
	$order->update_meta_data( '_bsc_tracking_saved_at', (string) ( $opt['saved_at'] ?? ( VT15_NOW - 10 * VT15_DAY ) ) );
	$order->update_meta_data( '_bsc_chat_cart_id', v_uuid() );
	$order->update_meta_data( '_bsc_chat_cart_version', '1' );
	$order->update_meta_data( '_bsc_chat_thread_id', $thread->id );
	v_check( true === $c->query( 'INSERT INTO ' . v_t( $env, 'orders' ) . " (id,thread_id,cart_id,cart_version,order_id,verified_payment_key,requires_review,updated_at) VALUES ('" . v_uuid() . "','{$thread->id}','" . v_uuid() . "',1,{$order_id},UNHEX(SHA2('k{$order_id}',256)),0,UTC_TIMESTAMP(6))" ), 'fila: ' . $c->error );
	if ( ! empty( $opt['sandbox'] ) ) {
		$issued = $env['sandbox']->issue(
			'vt15-' . $order_id,
			array(
				'order_id'       => $order_id,
				'city_code'      => '11001',
				'recipient_name' => 'Clienta Sintética',
				'phone'          => '3000000000',
				'address'        => 'Calle Falsa 123',
				'declared_value' => 50000,
				'weight_grams'   => 500,
				'pieces'         => 1,
				'cod_amount'     => 0,
			)
		);
		v_check( CarrierGateway::ISSUED === $issued['status'], 'La transportadora de ensayo emite la guía.' );
		$env['guides'][ $code ] = $issued['guide'];
	}
	$order->written                      = array();
	$GLOBALS['vt15_orders'][ $order_id ] = $order;
	return array(
		'order'  => $order,
		'id'     => $order_id,
		'thread' => $thread->id,
		'code'   => $code,
	);
}

/**
 * Cambia la guía del pedido por otra de la misma transportadora (corrección o reexpedición).
 *
 * @param array<string,mixed> $w Mundo.
 * @param string              $code Guía nueva.
 * @param int                 $saved_at Cuándo se guardó.
 */
function v_replace_guide( array $w, string $code, int $saved_at ): void {
	$w['order']->update_meta_data( '_bsc_tracking_code', $code );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=' . $code );
	$w['order']->update_meta_data( '_bsc_tracking_saved_at', (string) $saved_at );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function v_bot( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return int Alertas internas de retraso en el hilo. */
function v_alerts( array $env, array $w ): int {
	return count( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => Delivery::Internal === $m->delivery && str_starts_with( $m->body, 'Retraso de entrega' ) ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function v_jobs( array $env, array $w ): int {
	return (int) v_val( $env, 'SELECT COUNT(*) FROM ' . v_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return int Filas de alerta de retraso del pedido. */
function v_late_rows( array $env, array $w ): int {
	return (int) v_val( $env, 'SELECT COUNT(*) FROM ' . v_t( $env, 'events' ) . " WHERE kind='order.delivery.late' AND body_digest=UNHEX(SHA2('bsc-chat-delivery-order|{$w['id']}',256))" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @param string $kind Clase. */
function v_rows( array $env, array $w, string $kind ): int {
	return (int) v_val( $env, 'SELECT COUNT(*) FROM ' . v_t( $env, 'events' ) . " WHERE thread_id='{$w['thread']}' AND kind='{$kind}'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function v_state( array $env, array $w ): ?string {
	return v_val( $env, 'SELECT state FROM ' . v_t( $env, 'events' ) . " WHERE thread_id='{$w['thread']}' AND kind='order.delivery'" );
}

/** @param array<string,mixed> $env Entorno. @param int $mark Marca del registro. @return int Sentencias de escritura desde la marca. */
function v_writes( array $env, int $mark ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $mark ) as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @param int $times Veces. El barrido del cron, como si corriera cada pocos minutos. */
function v_cron( array $env, int $times = 3 ): void {
	for ( $i = 0; $i < $times; ++$i ) {
		$env['watch']->sweep( 200 );
	}
}

// ------------------------------------------------------------------ escenarios

/** Sin plazo acordado no hay retraso, ni alerta, ni fecha inventada; cada caso adverso no escribe nada. */
function v_no_deadline( array $env ): void {
	$cases = array(
		'sin tiempo configurado' => array( array(), array(), DeliveryWatch::NO_DEADLINE ),
		'otra transportadora'    => array( array( 'envia' => 3 ), array(), DeliveryWatch::NO_DEADLINE ),
		'tiempo cero'            => array( array( 'servientrega' => 0 ), array(), DeliveryWatch::NO_DEADLINE ),
		'tiempo desmedido'       => array( array( 'servientrega' => 99 ), array(), DeliveryWatch::NO_DEADLINE ),
		'guía sin fecha'         => array( array( 'servientrega' => 3 ), array( 'saved_at' => 0 ), DeliveryWatch::NO_DEADLINE ),
		'sin guía'               => array( array( 'servientrega' => 3 ), array( 'code' => '  ' ), DeliveryWatch::NO_DEADLINE ),
		'aún no vence'           => array( array( 'servientrega' => 3 ), array( 'saved_at' => VT15_NOW - VT15_DAY ), DeliveryWatch::NOT_DUE ),
		'un segundo antes'       => array( array( 'servientrega' => 3 ), array( 'saved_at' => VT15_NOW - 3 * VT15_DAY + 1 ), DeliveryWatch::NOT_DUE ),
		'cancelado'              => array( array( 'servientrega' => 3 ), array( 'status' => 'cancelled' ), DeliveryWatch::INACTIVE ),
	);
	foreach ( $cases as $label => $case ) {
		$env['flags']['transit'] = $case[0];
		$w                       = v_world( $env, $case[1] );
		$mark                    = count( $env['db']->log );
		$got                     = $env['watch']->handle( $w['id'] );
		v_check( $case[2] === $got, $label . ': esperado ' . $case[2] . ', fue ' . $got . '.' );
		v_check( 0 === v_writes( $env, $mark ), $label . ': ninguna escritura.' );
		v_cron( $env );
		v_check( 0 === v_alerts( $env, $w ) && 0 === v_late_rows( $env, $w ) && 0 === count( v_bot( $env, $w ) ), $label . ': ni alerta ni mensaje tras el cron.' );
	}
	v_check( DeliveryWatch::IGNORED === $env['watch']->handle( 987654321 ), 'Un pedido que no existe se ignora.' );
	echo "VT15 sin plazo: no inventa retraso (9 casos, sin escrituras).\n";
}

/** Plazo vencido sin acuse: una alerta por guía, aunque el evento y el cron se repitan y pase el tiempo. */
function v_late_once( array $env ): void {
	// Guía guardada hace dos días con tres de plazo: vence mañana a la misma hora de Bogotá.
	$w = v_world( $env, array( 'saved_at' => VT15_NOW - 2 * VT15_DAY ) );
	v_check( DeliveryWatch::NOT_DUE === $env['watch']->handle( $w['id'] ), 'Antes del plazo no hay alerta.' );
	$env['flags']['now'] = VT15_NOW + VT15_DAY - 1;
	v_check( DeliveryWatch::NOT_DUE === $env['watch']->handle( $w['id'] ), 'Un segundo antes del plazo tampoco.' );
	// Se avanza el reloj justo a la fecha límite.
	$env['flags']['now'] = VT15_NOW + VT15_DAY;
	v_check( DeliveryWatch::ALERTED === $env['watch']->handle( $w['id'] ), 'En la fecha límite sale la alerta.' );
	v_check( 1 === v_alerts( $env, $w ) && 1 === v_late_rows( $env, $w ), 'Una alerta y una fila.' );
	v_check( 0 === count( v_bot( $env, $w ) ) && 0 === v_jobs( $env, $w ), 'La alerta es interna: no escribe a la clienta.' );
	v_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && ! isset( $w['order']->meta[ Tracking::CASE_META ] ), 'La alerta no confirma ni abre caso.' );
	$mark = count( $env['db']->log );
	for ( $i = 0; $i < 5; ++$i ) {
		v_check( DeliveryWatch::DUPLICATE === $env['watch']->handle( $w['id'] ), 'Repetir el evento no avisa otra vez.' );
	}
	v_check( 0 === v_writes( $env, $mark ), 'Repetir el evento no escribe nada.' );
	v_cron( $env );
	$env['flags']['now'] = VT15_NOW + 30 * VT15_DAY;
	v_cron( $env );
	v_check( 1 === v_alerts( $env, $w ) && 1 === v_late_rows( $env, $w ), 'Tras el cron y un mes, sigue habiendo una sola alerta.' );
	echo "VT15 retraso: una alerta en la fecha límite, repetir evento y cron no duplica.\n";
}

/** El cron encuentra solo y avisa del retraso; una transportadora caída o «en tránsito» no es un acuse. */
function v_cron_and_carrier( array $env ): void {
	$w      = v_world( $env );
	$counts = $env['watch']->sweep( 200 );
	v_check( ( $counts[ DeliveryWatch::ALERTED ] ?? 0 ) >= 1 && 1 === v_alerts( $env, $w ), 'El cron avisa: ' . json_encode( $counts ) );
	v_cron( $env );
	v_check( 1 === v_alerts( $env, $w ), 'El cron repetido no duplica.' );
	foreach ( array( 'throw', CarrierGateway::STATE_IN_TRANSIT, 'algo raro' ) as $state ) {
		$env['flags']['carrier'] = $state;
		$v                       = v_world( $env );
		v_check( DeliveryWatch::ALERTED === $env['watch']->handle( $v['id'] ) && 1 === v_alerts( $env, $v ) && 0 === count( v_bot( $env, $v ) ), 'Con la transportadora «' . $state . '» vencido el plazo hay alerta y no pregunta.' );
	}
	$env['flags']['carrier'] = null;
	echo "VT15 cron y transportadora sin acuse.\n";
}

/** Ya resuelto (confirmado o con caso) no hay alerta. */
function v_settled( array $env ): void {
	$w = v_world( $env );
	$w['order']->update_meta_data( Tracking::DELIVERY_META, gmdate( 'Y-m-d\TH:i:s\Z', VT15_NOW - VT15_DAY ) );
	v_check( DeliveryWatch::SETTLED === $env['watch']->handle( $w['id'] ) && 0 === v_alerts( $env, $w ), 'Con la entrega confirmada no hay alerta.' );
	$v = v_world( $env );
	$v['order']->update_meta_data( Tracking::CASE_META, 'not_arrived' );
	v_check( DeliveryWatch::SETTLED === $env['watch']->handle( $v['id'] ) && 0 === v_alerts( $env, $v ), 'Con un caso abierto no hay alerta.' );
	v_cron( $env );
	v_check( 0 === v_alerts( $env, $w ) + v_alerts( $env, $v ), 'Ni con el cron.' );
	echo "VT15 resueltos sin alerta.\n";
}

/** Una guía nueva es otro incidente: su propia alerta; y un «todo bien» a la pregunta de la guía vieja no confirma nada. */
function v_new_guide( array $env ): void {
	$w = v_world( $env );
	v_check( AskAboutDelivery::ASKED === $env['ask']->handle( $w['id'] ), 'Se preguntó con la guía vieja.' );
	v_check( DeliveryWatch::ALERTED === $env['watch']->handle( $w['id'] ), 'Alerta de la guía vieja.' );
	v_replace_guide( $w, (string) random_int( 100000000000, 999999999999 ), VT15_NOW - VT15_DAY );
	v_check( DeliveryWatch::NOT_DUE === $env['watch']->handle( $w['id'] ), 'La guía nueva tiene su propio plazo.' );
	v_check( RecordDeliveryReply::STALE === $env['reply']->reply_text( $w['id'], '1', $w['thread'] ), 'La pregunta vieja queda cancelada para confirmar.' );
	v_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && 'asked' === v_state( $env, $w ), 'Nada confirmado.' );
	$env['flags']['now'] = VT15_NOW + 2 * VT15_DAY;
	v_check( DeliveryWatch::ALERTED === $env['watch']->handle( $w['id'] ), 'Vencida la guía nueva, su alerta.' );
	v_cron( $env );
	v_check( 2 === v_alerts( $env, $w ) && 2 === v_late_rows( $env, $w ) && 1 === count( v_bot( $env, $w ) ), 'Dos guías, dos alertas, una sola pregunta a la clienta.' );
	echo "VT15 guía reemplazada.\n";
}

/** Entrega reportada por la transportadora de ensayo: una sola pregunta de recepción, aunque el evento y el cron se repitan. */
function v_receipt_once( array $env ): void {
	$env['flags']['carrier'] = 'sandbox';
	// Aún dentro del plazo: la transportadora entrega antes.
	$w = v_world( $env, array( 'sandbox' => true, 'saved_at' => VT15_NOW - VT15_DAY ) );
	v_check( DeliveryWatch::NOT_DUE === $env['watch']->handle( $w['id'] ), 'Emitida y sin entregar: nada.' );
	$guide = (string) $env['guides'][ $w['code'] ];
	$env['sandbox']->advance( $guide, CarrierGateway::STATE_IN_TRANSIT );
	v_check( DeliveryWatch::NOT_DUE === $env['watch']->handle( $w['id'] ), 'En tránsito y en plazo: nada.' );
	$env['sandbox']->advance( $guide, CarrierGateway::STATE_DELIVERED );
	v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::ASKED === $env['watch']->handle( $w['id'] ), 'Entregada: pide confirmar la recepción.' );
	v_check( 1 === count( v_bot( $env, $w ) ) && 1 === v_jobs( $env, $w ) && 'asked' === v_state( $env, $w ), 'Un mensaje, un trabajo y la fila `asked`.' );
	v_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'El reporte de la transportadora no confirma la entrega.' );
	for ( $i = 0; $i < 5; ++$i ) {
		v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::DUPLICATE === $env['watch']->handle( $w['id'] ), 'Evento de entrega repetido: sin otra pregunta.' );
	}
	v_cron( $env );
	$env['flags']['now'] = VT15_NOW + 20 * VT15_DAY;
	v_cron( $env );
	v_check( 1 === count( v_bot( $env, $w ) ) && 1 === v_jobs( $env, $w ) && 0 === v_alerts( $env, $w ), 'Una sola pregunta y ninguna alerta: hubo acuse de entrega.' );
	$env['flags']['now'] = VT15_NOW;
	// Canal cerrado (fuera de ventana o sin permiso): no se escribe nada; abierto, sigue siendo la primera.
	$b = v_world( $env, array( 'sandbox' => true ) );
	$env['sandbox']->advance( (string) $env['guides'][ $b['code'] ], CarrierGateway::STATE_DELIVERED );
	$env['flags']['allows'] = false;
	v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::BLOCKED === $env['watch']->handle( $b['id'] ) && 0 === count( v_bot( $env, $b ) ) && null === v_state( $env, $b ), 'Fuera de ventana no envía texto.' );
	$env['flags']['allows'] = true;
	v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::ASKED === $env['watch']->handle( $b['id'] ) && 1 === count( v_bot( $env, $b ) ), 'Con ventana, una pregunta.' );
	// Con una asesora atendiendo el bot espera.
	$h = v_world( $env, array( 'sandbox' => true, 'human' => true ) );
	$env['sandbox']->advance( (string) $env['guides'][ $h['code'] ], CarrierGateway::STATE_DELIVERED );
	v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::HELD === $env['watch']->handle( $h['id'] ) && 0 === count( v_bot( $env, $h ) ), 'Con asesora, el bot no pregunta.' );
	// Ya preguntada por el plazo vencido: la entrega no repite la pregunta.
	$env['flags']['carrier'] = null;
	$p                       = v_world( $env, array( 'sandbox' => true ) );
	v_check( AskAboutDelivery::ASKED === $env['ask']->handle( $p['id'] ), 'Pregunta por plazo.' );
	$env['flags']['carrier'] = 'sandbox';
	$env['sandbox']->advance( (string) $env['guides'][ $p['code'] ], CarrierGateway::STATE_DELIVERED );
	v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::DUPLICATE === $env['watch']->handle( $p['id'] ) && 1 === count( v_bot( $env, $p ) ), 'La entrega no repite la pregunta.' );
	$env['flags']['carrier'] = null;
	echo "VT15 recepción: una pregunta por pedido entregado, ventana y asesora respetadas.\n";
}

/** «No lo recibí» y «llegó dañado» abren caso y pasan a una persona; solo un recibido del pedido correcto confirma. */
function v_replies( array $env ): void {
	foreach ( array( 'no lo recibí', 'No lo he recibido', 'no he recibido mi pedido', 'aún no lo recibo', 'todavía no lo recibí' ) as $text ) {
		$got = RecordDeliveryReply::interpret( $text );
		v_check( null !== $got && AskAboutDelivery::REPLY_MISSING === $got['choice'], 'Interpreta «' . $text . '» como no llegó: ' . json_encode( $got ) );
	}
	$got = RecordDeliveryReply::interpret( 'llegó dañado' );
	v_check( null !== $got && OpenIssue::DAMAGED === $got['detail'], 'Interpreta «llegó dañado».' );
	foreach ( array( 'lo recibí', 'sí, lo recibí' ) as $text ) {
		$got = RecordDeliveryReply::interpret( $text );
		v_check( null !== $got && AskAboutDelivery::REPLY_OK === $got['choice'], 'Interpreta «' . $text . '» como recibido.' );
	}
	$env['flags']['carrier'] = 'sandbox';
	$cases                   = array(
		'no lo recibí' => array( RecordDeliveryReply::OPENED, OpenIssue::NOT_ARRIVED ),
		'llegó dañado' => array( RecordDeliveryReply::OPENED, OpenIssue::DAMAGED ),
		'lo recibí'    => array( RecordDeliveryReply::CONFIRMED, null ),
	);
	foreach ( $cases as $text => $want ) {
		$w = v_world( $env, array( 'sandbox' => true, 'saved_at' => VT15_NOW - VT15_DAY ) );
		$env['sandbox']->advance( (string) $env['guides'][ $w['code'] ], CarrierGateway::STATE_DELIVERED );
		v_check( DeliveryWatch::RECEIPT . AskAboutDelivery::ASKED === $env['watch']->handle( $w['id'] ), 'Pregunta de recepción.' );
		// Una respuesta por otro hilo o de otro pedido no escribe nada.
		$other = v_world( $env );
		v_check( RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $w['id'], $text, $other['thread'] ) && RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $other['id'], $text, $w['thread'] ), '«' . $text . '» por otro hilo o pedido no vale.' );
		$got = $env['reply']->reply_text( $w['id'], $text, $w['thread'] );
		v_check( $want[0] === $got, '«' . $text . '» → ' . $want[0] . ', fue ' . $got );
		if ( null === $want[1] ) {
			v_check( isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && 'received' === v_state( $env, $w ) && ! $env['on']->promotions_suspended( $w['id'] ), 'Recibido: confirma y no pausa nada.' );
		} else {
			v_check( $want[1] === ( $w['order']->meta[ Tracking::CASE_META ] ?? '' ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), '«' . $text . '» abre ' . $want[1] . ' sin confirmar.' );
			$thread = $env['store']->get( $w['thread'], 1 );
			v_check( null !== $thread && ConversationState::Waiting === $thread->state, '«' . $text . '» pasa el hilo a una persona («Por revisar»).' );
			v_check( $env['on']->promotions_suspended( $w['id'] ) && 1 === v_rows( $env, $w, 'order.delivery.case' ), 'Caso abierto que pausa promociones.' );
			// El caso sigue abierto: un «lo recibí» posterior no lo cierra ni confirma.
			v_check( RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $w['id'], 'lo recibí', $w['thread'] ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Con el caso abierto, «lo recibí» no confirma.' );
			v_check( RecordDeliveryReply::CASE_OPEN === $env['reply']->record( $w['id'], AskAboutDelivery::REPLY_OK, RecordDeliveryReply::ORIGIN_CUSTOMER, $w['thread'] ), 'Ni por la vía directa.' );
		}
		v_check( 2 === count( v_bot( $env, $w ) ), 'Una sola respuesta del bot.' );
		v_check( DeliveryWatch::SETTLED === $env['watch']->handle( $w['id'] ), 'Después no hay más avisos.' );
		$env['flags']['now'] = VT15_NOW + 10 * VT15_DAY;
		v_cron( $env );
		$env['flags']['now'] = VT15_NOW;
		v_check( 2 === count( v_bot( $env, $w ) ) && 0 === v_alerts( $env, $w ) && 1 >= v_rows( $env, $w, 'order.delivery.case' ), 'Ni con el cron.' );
	}
	$env['flags']['carrier'] = null;
	echo "VT15 respuestas: no llegó y dañado abren caso con traspaso; recibido confirma.\n";
}

/** Apagado por defecto: ninguna lectura ni escritura. */
function v_off( array $env ): void {
	$w                     = v_world( $env );
	$env['flags']['watch'] = false;
	$mark                  = count( $env['db']->log );
	$q                     = $env['queries']['n'];
	v_check( DeliveryWatch::OFF === $env['watch']->handle( $w['id'] ) && array() === $env['watch']->sweep( 200 ), 'Apagado.' );
	v_check( count( $env['db']->log ) === $mark && $q === $env['queries']['n'], 'Apagado no lee la base ni la transportadora.' );
	v_check( 0 === v_alerts( $env, $w ), 'Sin alerta.' );
	$env['flags']['watch'] = true;
	echo "VT15 apagado.\n";
}

// ------------------------------------------------------------------ carreras entre conexiones

/**
 * Parte hija: reconstruye su pila, espera la señal y revisa el pedido.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo serializado por el padre.
 */
function v_child( array $env, array $w ): void {
	$order         = new WC_Order( (int) $w['id'] );
	$order->status = (string) $w['status'];
	foreach ( (array) $w['meta'] as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['vt15_orders'][ $order->id ] = $order;
	$env['flags']['carrier']              = $w['carrier'];
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		fwrite( STDOUT, 'RESULT ' . $env['watch']->handle( $order->id ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Dos procesos revisan el mismo pedido a la vez.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $w Mundo.
 * @param string|null         $carrier Estado que reporta la transportadora a los hijos.
 * @return list<string>
 */
function v_race( string $prefix, array $w, ?string $carrier ): array {
	$payload = json_encode(
		array(
			'id'      => $w['id'],
			'status'  => $w['order']->status,
			'meta'    => $w['order']->meta,
			'carrier' => $carrier,
		),
		JSON_THROW_ON_ERROR
	);
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		v_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		v_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
	}
	foreach ( $procs as $p ) {
		fwrite( $p[1][0], "GO\n" );
		fflush( $p[1][0] );
	}
	$out = array();
	foreach ( $procs as $p ) {
		$out[] = trim( (string) fgets( $p[1][1] ) );
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/**
 * Dos ejecuciones a la vez: una alerta y un duplicado; una pregunta y un duplicado.
 *
 * @param array<string,mixed> $env Entorno del padre.
 * @param string              $prefix Prefijo.
 */
function v_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 4; ++$round ) {
		$w   = v_world( $env );
		$out = v_race( $prefix, $w, null );
		v_check( 1 === count( array_keys( $out, 'RESULT ' . DeliveryWatch::ALERTED, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . DeliveryWatch::DUPLICATE, true ) ), 'ronda ' . $round . ': una alerta y un duplicado: ' . implode( ' | ', $out ) );
		v_check( 1 === v_alerts( $env, $w ) && 1 === v_late_rows( $env, $w ), 'ronda ' . $round . ': una nota y una fila.' );
		$v   = v_world( $env, array( 'saved_at' => VT15_NOW - VT15_DAY ) );
		$out = v_race( $prefix, $v, CarrierGateway::STATE_DELIVERED );
		v_check( 1 === count( array_keys( $out, 'RESULT ' . DeliveryWatch::RECEIPT . AskAboutDelivery::ASKED, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . DeliveryWatch::RECEIPT . AskAboutDelivery::DUPLICATE, true ) ), 'ronda ' . $round . ': una pregunta y un duplicado: ' . implode( ' | ', $out ) );
		v_check( 1 === count( v_bot( $env, $v ) ) && 1 === v_jobs( $env, $v ) && 0 === v_alerts( $env, $v ), 'ronda ' . $round . ': un mensaje, un trabajo, ninguna alerta.' );
	}
	echo "VT15 dos procesos a la vez (4 rondas).\n";
}

// ------------------------------------------------------------------ arranque

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "VT15 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "VT15 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'orders' );
$delivery = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/delivery.md' );
try {
	v_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		v_child( v_env( $conn, $prefix, $delivery ), $payload );
	} else {
		v_check( '0' === v_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			$owned = true;
			v_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
		}
		$list = array(
			'deadline' => 'v_no_deadline',
			'late'     => 'v_late_once',
			'cron'     => 'v_cron_and_carrier',
			'settled'  => 'v_settled',
			'guide'    => 'v_new_guide',
			'receipt'  => 'v_receipt_once',
			'replies'  => 'v_replies',
			'off'      => 'v_off',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$list[ $label ]( v_env( $conn, $prefix, $delivery ) );
			}
		}
		v_concurrent( v_env( $conn, $prefix, $delivery ), $prefix );
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$owned = false;
		v_check( '0' === v_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "VT15 OK: sin plazo no hay retraso, una alerta por guía en la fecha límite, evento y cron repetidos sin duplicar, guía reemplazada, una pregunta por pedido entregado con ventana y asesora respetadas, no llegó y dañado con caso y traspaso, apagado, procesos a la vez y sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VT15 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
