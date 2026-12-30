<?php
/**
 * Guía y avisos de despacho (POS01).
 *
 * Sobre la base desechable, con la pila real de persistencia (ChatStore, ReplyQueue, UnitOfWork, AuditStore) y dobles de
 * WooCommerce. `Tracking` (el adaptador del pedido y de la huella) y `OnTracking` son los reales. Datos sintéticos, sin red.
 * Cada escenario crea sus filas con identificadores propios: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;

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
final class Pos01Db {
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
class_alias( Pos01Db::class, 'wpdb' );

/** Línea de envío del pedido. */
final class Pos01Shipping {
	/** @param string $id Método. */
	public function __construct( private string $id ) {}

	/** Método. */
	public function get_method_id(): string {
		return $this->id;
	}
}

/** Pedido de WooCommerce: solo lo que lee el módulo. */
class WC_Order {
	/** @var array<string,mixed> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	/** @var list<string> */
	public array $methods    = array( 'flat_rate' );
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

	/** @return list<Pos01Shipping> */
	public function get_shipping_methods(): array {
		return array_map( static fn( string $id ): Pos01Shipping => new Pos01Shipping( $id ), $this->methods );
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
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

$GLOBALS['pos01_orders'] = array();

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	$GLOBALS['pos01_reads'] = ( $GLOBALS['pos01_reads'] ?? 0 ) + 1;
	return $GLOBALS['pos01_orders'][ $id ] ?? null;
}

/** Reloj fijo. */
final class Pos01Clock implements Clock {
	/** Instante. */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-19 12:00:00', new DateTimeZone( 'UTC' ) );
	}
}

/** Almacén de hilos que cambia el hilo justo después de una lectura, como una asesora que escribe a la vez. */
final class Pos01Racy implements ConversationStore {
	public int $bumps = 0;

	/** @param ConversationStore $inner Almacén real. @param int $times Veces que compite. */
	public function __construct( private ConversationStore $inner, public int $times = 0 ) {}

	public function identity( Identity $identity ): Identity {
		return $this->inner->identity( $identity );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->inner->thread( $identity_id, $team_id );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		$read = $this->inner->get( $id, $team_id );
		if ( $this->times > 0 && null !== $read ) {
			--$this->times;
			++$this->bumps;
			$this->inner->append( $id, $team_id, new Message( $read->sequence_no + 1, 'system', 'event', 'Nota interna de la competencia.', Delivery::Internal ), $read->version );
		}
		return $read;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->inner->save( $thread, $expected, $actor_id );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		return $this->inner->append( $id, $team_id, $message, $expected );
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return $this->inner->messages( $id, $team_id, $after );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		$this->inner->mark_read( $id, $team_id, $agent_id, $sequence );
	}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return $this->inner->read_position( $id, $team_id, $agent_id );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function p1_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Identificador de 36 caracteres, como los de la base. */
function p1_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Pila completa sobre una conexión.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @param string $text Texto de la plantilla `tracking.md`.
 * @return array<string,mixed>
 */
function p1_env( mysqli $conn, string $prefix, string $text ): array {
	$db       = new Pos01Db( $conn, $prefix );
	$work     = new UnitOfWork( $db );
	$crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit    = new AuditStore( $db, $work );
	$store    = new ChatStore( $db, $work, $crypto, $audit );
	$queue    = new ReplyQueue( $db, $work );
	$flags    = new ArrayObject(
		array(
			'enabled' => true,
			'auto'    => true,
			'activated' => time() - 3600,
		)
	);
	$tracking = new Tracking( $db, $work );
	$copy     = new MarkdownReplies( array( 'messages/es_CO/tracking.md' => array( 'text' => $text ) ) );
	$racy     = new Pos01Racy( $store );
	$on       = new OnTracking( $tracking, $racy, $work, $copy, $audit, new Pos01Clock(), static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => $flags['enabled'], static fn( string $channel ): bool => $flags['auto'], static fn(): int => (int) $flags['activated'] );
	return compact( 'conn', 'prefix', 'db', 'work', 'store', 'queue', 'flags', 'tracking', 'copy', 'racy', 'on', 'audit' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function p1_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function p1_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Crea el mundo del escenario: un hilo con un mensaje de la clienta y un pedido con guía, vinculado con las marcas del chat.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt `rowed`, `marks`, `human`, `customer`, `verified_customer`, `code`, `link`, `methods`.
 * @return array<string,mixed>
 */
function p1_world( array $env, array $opt = array() ): array {
	static $n = 0;
	++$n;
	$c        = $env['conn'];
	$store    = $env['store'];
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) . '-' . $n ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, quiero saber de mi pedido', Delivery::Received ), $thread->version );
	if ( ! empty( $opt['human'] ) ) {
		$mine = $thread->take( 7 );
		$store->save( $mine, $thread->version );
	}
	if ( isset( $opt['verified_customer'] ) ) {
		p1_check( true === $c->query( 'UPDATE ' . p1_t( $env, 'identities' ) . ' SET customer_id=' . (int) $opt['verified_customer'] . " ,verified_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY) WHERE id='{$identity->id}'" ), 'identidad: ' . $c->error );
	}
	if ( isset( $opt['unverified_customer'] ) ) {
		p1_check( true === $c->query( 'UPDATE ' . p1_t( $env, 'identities' ) . ' SET customer_id=' . (int) $opt['unverified_customer'] . " WHERE id='{$identity->id}'" ), 'identidad sin verificar: ' . $c->error );
	}
	$order_id = random_int( 1000000, 900000000 );
	$order    = new WC_Order( $order_id );
	$order->customer = (int) ( $opt['customer'] ?? 0 );
	$order->methods  = $opt['methods'] ?? array( 'flat_rate' );
	$order->update_meta_data( '_bsc_tracking_code', $opt['code'] ?? '123456789012' );
	$order->update_meta_data( '_bsc_tracking_link', $opt['link'] ?? 'https://www.servientrega.com/rastreo?guia=123456789012' );
	$order->update_meta_data( '_bsc_tracking_saved_at', (string) ( $opt['saved_at'] ?? time() ) );
	if ( ! array_key_exists( 'marks', $opt ) || $opt['marks'] ) {
		$order->update_meta_data( '_bsc_chat_cart_id', p1_uuid() );
		$order->update_meta_data( '_bsc_chat_cart_version', '1' );
		$order->update_meta_data( '_bsc_chat_thread_id', (string) ( $opt['mark_thread'] ?? $thread->id ) );
	}
	if ( ! array_key_exists( 'rowed', $opt ) || $opt['rowed'] ) {
		$cart   = p1_uuid();
		$review = empty( $opt['review'] ) ? 0 : 1;
		p1_check( true === $c->query( 'INSERT INTO ' . p1_t( $env, 'orders' ) . " (id,thread_id,cart_id,cart_version,order_id,verified_payment_key,requires_review,updated_at) VALUES ('" . p1_uuid() . "','{$thread->id}','{$cart}',1,{$order_id},UNHEX(SHA2('k{$order_id}',256)),{$review},UTC_TIMESTAMP(6))" ), 'fila: ' . $c->error );
	}
	$GLOBALS['pos01_orders'][ $order_id ] = $order;
	return array(
		'order'  => $order,
		'id'     => $order_id,
		'thread' => $thread->id,
	);
}

/** Resumen de lo escrito por el escenario. @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function p1_bot( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function p1_internal( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => Delivery::Internal === $m->delivery ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p1_jobs( array $env, array $w ): int {
	return (int) p1_val( $env, 'SELECT COUNT(*) FROM ' . p1_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p1_events( array $env, array $w ): int {
	return (int) p1_val( $env, 'SELECT COUNT(*) FROM ' . p1_t( $env, 'events' ) . " WHERE thread_id='{$w['thread']}' AND kind='order.tracking'" );
}

/** @param array<string,mixed> $env Entorno. @return int Huellas terminales de todos los pedidos. */
function p1_skips( array $env ): int {
	return (int) p1_val( $env, 'SELECT COUNT(*) FROM ' . p1_t( $env, 'events' ) . " WHERE kind='order.tracking.skipped' AND state LIKE 'skipped\\_%'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p1_audits( array $env, array $w ): int {
	return (int) p1_val( $env, 'SELECT COUNT(*) FROM ' . p1_t( $env, 'changes' ) . " WHERE thread_id='{$w['thread']}' AND entity='tracking' AND reason='tracking_corrected'" );
}

/** @param array<string,mixed> $env Entorno. @return array<string,mixed> Entorno con la marca en el registro actual. */
function p1_mark( array $env ): array {
	$env['mark'] = count( $env['db']->log );
	return $env;
}

/** @param array<string,mixed> $env Entorno. @return int Escrituras de esta conexión desde `p1_mark`. */
function p1_writes( array $env ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return int Sentencias desde `p1_mark`. */
function p1_statements( array $env ): int {
	return count( $env['db']->log ) - ( $env['mark'] ?? 0 );
}

/** Frases que declaran la entrega o prometen fecha. */
const POS01_DELIVERY_WORDS = '/(entregad|lleg[oó]\b|llegar|llegando|recibid|ya lo tienes|ma[ñn]ana|hoy mismo|\d+\s*(d[ií]as|horas)|el \d{1,2} de|habiles|h[aá]biles)/iu';

/**
 * Hace un escenario adverso: no escribe nada, no encola nada y no toca el chat salvo lo indicado.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo.
 * @param string              $expected Resultado esperado.
 * @param string              $label Rótulo.
 * @param bool                $terminal Si el rechazo escribe una huella terminal (`skipped`).
 */
function p1_refused( array $env, array $w, string $expected, string $label, bool $terminal = false ): void {
	$before = p1_skips( $env );
	$e      = p1_mark( $env );
	$got    = $e['on']->handle( $w['id'] );
	$writes = p1_writes( $e );
	$chat   = 0;
	foreach ( array_slice( $e['db']->log, $e['mark'] ) as $sql ) {
		$chat += str_contains( $sql, 'bsc_chat_' ) ? 1 : 0;
	}
	p1_check( $expected === $got, $label . ': esperado ' . $expected . ', fue ' . $got . '.' );
	p1_check( ( $terminal ? 1 : 0 ) === $writes, $label . ': ' . ( $terminal ? 'una sola escritura (la huella terminal)' : 'ninguna escritura' ) . ', fueron ' . $writes . '.' );
	p1_check( 0 === count( p1_bot( $env, $w ) ) && 0 === p1_jobs( $env, $w ) && 0 === p1_events( $env, $w ) && 0 === count( p1_internal( $env, $w ) ), $label . ': ni mensaje, ni trabajo, ni huella de aviso.' );
	if ( $terminal ) {
		p1_check( $before + 1 === p1_skips( $env ), $label . ': una huella terminal con motivo.' );
		p1_check( $got === $env['on']->handle( $w['id'] ) && $before + 1 === p1_skips( $env ), $label . ': repetir no duplica la huella terminal.' );
	} else {
		p1_check( 0 === $chat, $label . ': sin consultas al chat.' );
	}
}

// ------------------------------------------------------------------ escenarios

/** Camino normal: un aviso encolado de forma duradera, una huella, sin declarar la entrega. */
function p1_normal( array $env ): void {
	$w   = p1_world( $env );
	p1_check( $w['id'] === $env['tracking']->only_order( $w['thread'], 1 ), 'Un único pedido del hilo.' );
	p1_check( 0 === $env['tracking']->only_order( $w['thread'], 2 ), 'No inferir el pedido de otro equipo.' );
	$answer = $env['on']->requested( $w['id'], $w['thread'], 1, 'whatsapp' );
	p1_check( str_contains( (string) $answer, '123456789012' ) && str_contains( $answer, 'https://www.servientrega.com/' ), 'La titular puede consultar la guía.' );
	foreach ( array( array( p1_uuid(), 1, 'whatsapp' ), array( $w['thread'], 2, 'whatsapp' ), array( $w['thread'], 1, 'instagram' ) ) as $foreign ) {
		p1_check( null === $env['on']->requested( $w['id'], ...$foreign ), 'La guía no se comparte con otro hilo, equipo o canal.' );
	}
	p1_check( 0 === p1_jobs( $env, $w ) && 0 === p1_events( $env, $w ), 'La consulta no consume el aviso del despacho.' );
	$e   = p1_mark( $env );
	$res = $e['on']->handle( $w['id'] );
	p1_check( OnTracking::SENT === $res, 'Camino normal: enviado, fue ' . $res . '.' );
	$bot = p1_bot( $env, $w );
	p1_check( 1 === count( $bot ) && 1 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ), 'Un mensaje, un trabajo y una huella.' );
	$text = $bot[0]->body;
	p1_check( Delivery::Pending === $bot[0]->delivery, 'Queda pendiente de entrega.' );
	p1_check( str_contains( $text, '#' . $w['id'] ) && str_contains( $text, 'Servientrega' ) && str_contains( $text, '123456789012' ) && str_contains( $text, 'https://www.servientrega.com/rastreo?guia=123456789012' ), 'El texto lleva pedido, transportadora, código y enlace.' );
	p1_check( 0 === preg_match( POS01_DELIVERY_WORDS, $text ), 'No declara entrega ni promete fecha: ' . $text );
	p1_check( 'pending' === p1_val( $env, 'SELECT state FROM ' . p1_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" ), 'El trabajo está en la cola duradera.' );
	p1_check( 0 === p1_audits( $env, $w ), 'Un primer aviso no es una corrección.' );
	p1_check( 'processing' === $w['order']->status, 'No cambia el estado del pedido.' );
	p1_check( 1 === count( $w['order']->notes ) && ! str_contains( $w['order']->notes[0], '123456789012' ), 'Una nota interna, sin el código completo: ' . ( $w['order']->notes[0] ?? '' ) );
	echo "POS01 camino normal.\n";
}

/** La misma guía repetida, con otro formato o con otro enlace de la misma transportadora, no repite nada. */
function p1_repeat( array $env ): void {
	$w = p1_world( $env );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Primera.' );
	for ( $i = 0; $i < 3; ++$i ) {
		p1_check( OnTracking::DUPLICATE === $env['on']->handle( $w['id'] ), 'Repetición ' . $i . ': duplicado.' );
	}
	$w['order']->update_meta_data( '_bsc_tracking_code', ' 1234-5678 9012 ' );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/otro/camino?x=1' );
	p1_check( OnTracking::DUPLICATE === $env['on']->handle( $w['id'] ), 'Mismo código normalizado y misma transportadora: duplicado.' );
	p1_check( 1 === count( p1_bot( $env, $w ) ) && 1 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ), 'Un mensaje, un trabajo y una huella.' );
	$a = OnTracking::fingerprint( 5, 'servientrega', '123' );
	p1_check( 1 === preg_match( '/^[0-9a-f]{64}$/D', $a ) && $a !== OnTracking::fingerprint( 6, 'servientrega', '123' ) && $a !== OnTracking::fingerprint( 5, 'envia', '123' ) && $a !== OnTracking::fingerprint( 5, 'servientrega', '124' ), 'La huella depende de pedido, transportadora y código.' );
	echo "POS01 guía repetida.\n";
}

/** Una corrección legítima avisa de nuevo, queda auditada y no se confunde con una repetición. */
function p1_correction( array $env ): void {
	$w = p1_world( $env );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Primera.' );
	$w['order']->update_meta_data( '_bsc_tracking_code', '999888777666' );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=999888777666' );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'La corrección avisa de nuevo.' );
	$bot = p1_bot( $env, $w );
	p1_check( 2 === count( $bot ) && 2 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ), 'Dos avisos, dos trabajos y una marca de última guía.' );
	p1_check( str_contains( $bot[1]->body, '999888777666' ) && ! str_contains( $bot[1]->body, '123456789012' ) && $bot[0]->body !== $bot[1]->body, 'El segundo texto lleva la guía vigente y se distingue del primero.' );
	p1_check( 1 === p1_audits( $env, $w ), 'La corrección queda auditada una vez.' );
	p1_check( 2 === count( $w['order']->notes ) && str_contains( strtolower( $w['order']->notes[1] ), 'correg' ), 'La nota del pedido dice que fue una corrección.' );
	// Cambio de transportadora con el mismo código: otra huella, también corrección.
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.interrapidisimo.com/rastreo?g=999888777666' );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Otra transportadora con el mismo código es otra guía.' );
	p1_check( 2 === p1_audits( $env, $w ) && 1 === p1_events( $env, $w ), 'Dos correcciones auditadas y una sola marca de última guía por pedido.' );
	// A -> B -> A: la última guía avisada manda. Volver a la anterior es otra corrección.
	$w['order']->update_meta_data( '_bsc_tracking_code', '123456789012' );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=123456789012' );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Volver a una guía ya avisada es una corrección.' );
	p1_check( 3 === p1_audits( $env, $w ) && 4 === count( p1_bot( $env, $w ) ), 'Tercera corrección auditada y cuatro avisos.' );
	p1_check( str_contains( p1_bot( $env, $w )[3]->body, 'Actualizamos' ) && ! str_contains( p1_bot( $env, $w )[0]->body, 'Actualizamos' ), 'El regreso usa la sección de corrección; el primero no.' );
	p1_check( OnTracking::DUPLICATE === $env['on']->handle( $w['id'] ) && 4 === count( p1_bot( $env, $w ) ), 'Idéntica a la última avisada: duplicado.' );
	echo "POS01 corrección auditada.\n";
}

/** Enlaces fuera de la lista cerrada y códigos vacíos no se envían ni dejan rastro. */
function p1_invalid( array $env ): void {
	$links = array(
		'http sin cifrado'    => 'http://www.servientrega.com/rastreo?guia=1',
		'otro dominio'        => 'https://www.ejemplo.test/rastreo?guia=123456789012',
		'dominio parecido'    => 'https://www.servientrega.com.ejemplo.test/rastreo',
		'subdominio ajeno'    => 'https://servientrega.com.co/rastreo',
		'credenciales'        => 'https://www.servientrega.com@ejemplo.test/rastreo',
		'puerto'              => 'https://www.servientrega.com:8443/rastreo',
		'ip'                  => 'https://203.0.113.9/rastreo',
		'esquema javascript'  => 'javascript:alert(1)',
		'sin esquema'         => 'www.servientrega.com/rastreo',
		'vacío'               => '',
		'dominio en el query' => 'https://www.ejemplo.test/?u=https://www.servientrega.com/',
		'homógrafo'           => "https://www.s\u{0435}rvientrega.com/rastreo",
		'espacios'            => 'https://www.servientrega.com/ras treo',
		'comillas'            => 'https://www.servientrega.com/"onmouseover=1',
		'control codificado'  => 'https://www.servientrega.com/a%0d%0ab',
		'muy largo'           => 'https://www.servientrega.com/' . str_repeat( 'a', 600 ),
	);
	foreach ( $links as $label => $link ) {
		$w = p1_world( $env, array( 'link' => $link ) );
		p1_refused( $env, $w, OnTracking::INVALID, 'Enlace «' . $label . '»' );
	}
	foreach ( array( '', '   ', '--- ...', "\t", 'ab', str_repeat( '9', 40 ), 'guía ñandú', '12<script>34' ) as $i => $code ) {
		$w = p1_world( $env, array( 'code' => $code ) );
		p1_refused( $env, $w, OnTracking::INVALID, 'Código #' . $i );
	}
	// Estado «enviado» o «completado» sin guía: no hay despacho que avisar.
	foreach ( array( 'shipped', 'completed' ) as $status ) {
		$w                = p1_world( $env, array( 'code' => '' ) );
		$w['order']->status = $status;
		p1_refused( $env, $w, OnTracking::INVALID, 'Estado ' . $status . ' sin guía' );
	}
	$w = p1_world( $env, array( 'link' => 'HTTPS://WWW.Servientrega.COM/Rastreo?guia=1' ) );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'HTTPS y dominio en mayúsculas pasan.' );
	p1_check( str_contains( p1_bot( $env, $w )[0]->body, 'https://www.servientrega.com/Rastreo?guia=1' ), 'Esquema y dominio se envían en minúsculas; la ruta no se toca.' );
	p1_check( null === OnTracking::carrier( 'HTTP://www.servientrega.com/x' ) && null !== OnTracking::carrier( 'HtTpS://Servientrega.com/x' ), 'http sigue rechazado.' );
	echo "POS01 enlace no autorizado y código vacío.\n";
}

/** Recogida en tienda, venta de showroom y taller sin envío se excluyen. */
function p1_excluded( array $env ): void {
	$cases = array(
		'recogida'        => static function ( WC_Order $o ): void {
			$o->methods = array( 'local_pickup' );
		},
		'recogida bsc'    => static function ( WC_Order $o ): void {
			$o->methods = array( 'bsc_pickup' );
		},
		'taller sin envío' => static function ( WC_Order $o ): void {
			$o->methods = array();
		},
		'showroom'        => static function ( WC_Order $o ): void {
			$o->update_meta_data( '_bsc_is_showroom_sale', '1' );
		},
		'abono pendiente' => static function ( WC_Order $o ): void {
			$o->status = 'abono-pendiente';
		},
	);
	foreach ( $cases as $label => $change ) {
		$w = p1_world( $env );
		$change( $w['order'] );
		p1_refused( $env, $w, OnTracking::EXCLUDED, 'Excluido «' . $label . '»', true );
	}
	foreach ( array( 'cancelled', 'refunded', 'failed', 'pending', 'trash' ) as $status ) {
		$w                  = p1_world( $env );
		$w['order']->status = $status;
		p1_refused( $env, $w, OnTracking::INACTIVE, 'Pedido ' . $status );
	}
	p1_check( OnTracking::IGNORED === $env['on']->handle( 999999999 ), 'Pedido inexistente.' );
	echo "POS01 recogida, taller y pedidos inactivos excluidos.\n";
}

/** Sin titularidad comprobada no se comparte nada de la orden. */
function p1_ownership( array $env ): void {
	$other = p1_world( $env );
	$cases = array(
		'sin marcas ni fila'           => array( array( 'marks' => false, 'rowed' => false ), OnTracking::UNOWNED ),
		'marcas sin fila'              => array( array( 'rowed' => false ), OnTracking::UNOWNED ),
		'fila sin marcas'              => array( array( 'marks' => false ), OnTracking::UNOWNED ),
		'marca de otro hilo'           => array( array( 'mark_thread' => $other['thread'] ), OnTracking::UNOWNED ),
		'pago en revisión'             => array( array( 'review' => true ), OnTracking::UNOWNED ),
		'cliente distinto del hilo'    => array(
			array(
				'customer'          => 5,
				'verified_customer' => 9,
			),
			OnTracking::UNOWNED,
		),
		'cuenta sin verificar'         => array(
			array(
				'customer'            => 5,
				'unverified_customer' => 5,
				'marks'               => false,
				'rowed'               => false,
			),
			OnTracking::UNOWNED,
		),
	);
	foreach ( $cases as $label => $case ) {
		$w = p1_world( $env, $case[0] );
		p1_refused( $env, $w, $case[1], 'Titularidad «' . $label . '»', true );
	}
	// Otro cliente con el mismo correo o teléfono no es prueba: el módulo no lee esos datos.
	foreach ( ( new ReflectionClass( Tracking::class ) )->getMethods() as $method ) {
		$source = file_get_contents( (string) $method->getFileName() );
		p1_check( ! preg_match( '/get_billing_(email|phone)|get_shipping_(phone|address)|billing_email|billing_phone/', (string) $source ), 'Tracking no lee correo ni teléfono del pedido.' );
		break;
	}
	// Camino por cuenta: sin marcas ni fila, una identidad verificada del mismo cliente recibe el aviso.
	$w = p1_world(
		$env,
		array(
			'customer'          => 41,
			'verified_customer' => 41,
			'marks'             => false,
			'rowed'             => false,
		)
	);
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Una identidad de cuenta verificada del mismo cliente recibe el aviso.' );
	p1_check( 1 === count( p1_bot( $env, $w ) ), 'Un mensaje por la cuenta.' );
	// Por el hilo vinculado, con cliente coincidente.
	$w = p1_world(
		$env,
		array(
			'customer'          => 42,
			'verified_customer' => 42,
		)
	);
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Hilo vinculado con cliente coincidente.' );
	echo "POS01 titularidad antes de compartir datos.\n";
}

/** Un caso abierto o una asesora activa convierten el aviso en borrador, y el caso suspende las promociones. */
function p1_case_and_human( array $env ): void {
	$w = p1_world( $env );
	p1_check( false === $env['on']->promotions_suspended( $w['id'] ), 'Sin caso las promociones siguen.' );
	p1_check( true === $env['tracking']->open_case( $w['id'], 'not_arrived' ), 'Abrir el caso.' );
	p1_check( true === $env['on']->promotions_suspended( $w['id'] ), 'Caso abierto: promociones suspendidas.' );
	p1_check( OnTracking::SUGGESTED === $env['on']->handle( $w['id'] ), 'Con caso abierto el aviso es un borrador.' );
	p1_check( 0 === count( p1_bot( $env, $w ) ) && 0 === p1_jobs( $env, $w ) && 1 === count( p1_internal( $env, $w ) ) && 1 === p1_events( $env, $w ), 'Borrador interno, sin trabajo de envío, una huella.' );
	p1_check( OnTracking::DUPLICATE === $env['on']->handle( $w['id'] ), 'El borrador no se repite.' );
	p1_check( true === $env['on']->promotions_suspended( $w['id'] ), 'La consulta no depende del interruptor del aviso.' );
	$env['flags']['enabled'] = false;
	p1_check( true === $env['on']->promotions_suspended( $w['id'] ), 'Con el aviso apagado el caso sigue suspendiendo.' );
	$env['flags']['enabled'] = true;
	$env['tracking']->close_case( $w['id'] );
	p1_check( false === $env['on']->promotions_suspended( $w['id'] ), 'Cerrado el caso, las promociones vuelven.' );
	p1_check( false === $env['tracking']->open_case( 0, 'x' ), 'Un pedido inválido no abre nada.' );

	$h = p1_world( $env, array( 'human' => true ) );
	p1_check( OnTracking::SUGGESTED === $env['on']->handle( $h['id'] ), 'Con una asesora activa el aviso es una sugerencia.' );
	$internal = p1_internal( $env, $h );
	p1_check( 0 === count( p1_bot( $env, $h ) ) && 0 === p1_jobs( $env, $h ) && 1 === count( $internal ) && str_contains( $internal[0]->body, '123456789012' ), 'Sugerencia interna con la guía y sin envío.' );

	// Autonomía: sin nivel automático para el canal, el aviso es un borrador.
	$env['flags']['auto'] = false;
	$s                    = p1_world( $env );
	p1_check( OnTracking::SUGGESTED === $env['on']->handle( $s['id'] ) && 0 === p1_jobs( $env, $s ) && 1 === count( p1_internal( $env, $s ) ), 'Sin autonomía automática el aviso es un borrador.' );
	$env['flags']['auto'] = true;
	echo "POS01 caso abierto, asesora activa y autonomía.\n";
}

/** Cobro, preparación, despacho y entrega son estados distintos. La entrega solo la confirma la clienta. */
function p1_stages( array $env ): void {
	$base = array(
		'status'             => 'processing',
		'paid'               => true,
		'code'               => '123456789012',
		'link'               => 'https://www.servientrega.com/rastreo?guia=123456789012',
		'delivery_confirmed' => false,
	);
	foreach ( array( 'processing', 'preparing', 'shipped', 'completed', 'on-hold' ) as $status ) {
		$stages = OnTracking::stages( array_merge( $base, array( 'status' => $status ) ) );
		p1_check( 'dispatched' === $stages['dispatch'], $status . ': con guía válida hay despacho.' );
		p1_check( 'unconfirmed' === $stages['delivery'], $status . ': la guía y el estado no declaran la entrega.' );
		p1_check( 'paid' === $stages['charge'], $status . ': cobro aparte.' );
	}
	p1_check( 'none' === OnTracking::stages( array_merge( $base, array( 'status' => 'shipped', 'code' => '' ) ) )['dispatch'], 'Estado enviado sin guía no es despacho.' );
	p1_check( 'none' === OnTracking::stages( array_merge( $base, array( 'status' => 'completed', 'link' => 'https://www.ejemplo.test/x' ) ) )['dispatch'], 'Guía con enlace ajeno no es despacho.' );
	p1_check( 'unpaid' === OnTracking::stages( array_merge( $base, array( 'paid' => false ) ) )['charge'], 'Cobro pendiente.' );
	$prep = array();
	foreach ( array( 'processing', 'preparing', 'shipped' ) as $status ) {
		$prep[ $status ] = OnTracking::stages( array_merge( $base, array( 'status' => $status ) ) )['preparation'];
	}
	p1_check( 'pending' === $prep['processing'] && 'in_progress' === $prep['preparing'] && 'done' === $prep['shipped'], 'Preparación aparte: ' . json_encode( $prep ) );
	p1_check( 'confirmed' === OnTracking::stages( array_merge( $base, array( 'delivery_confirmed' => true ) ) )['delivery'], 'Solo una confirmación explícita da la entrega.' );

	// Con el pedido completado y con guía, el aviso sigue sin declarar la entrega.
	$w                  = p1_world( $env );
	$w['order']->status = 'completed';
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Completado con guía: se avisa la guía.' );
	p1_check( 0 === preg_match( POS01_DELIVERY_WORDS, p1_bot( $env, $w )[0]->body ), 'Completado: el texto no declara la entrega.' );
	// El tema lee la confirmación de una marca propia, nunca el estado.
	$w                  = p1_world( $env );
	$w['order']->status = 'shipped';
	$read               = $env['tracking']->order( $w['id'] );
	p1_check( false === $read['delivery_confirmed'], 'Enviado no es entregado al leer el pedido.' );
	$w['order']->update_meta_data( '_bsc_chat_delivery_confirmed_at', '2026-12-18 10:00:00' );
	p1_check( true === $env['tracking']->order( $w['id'] )['delivery_confirmed'], 'La marca de confirmación sí.' );
	echo "POS01 estados separados y sin declarar entrega.\n";
}

/** Apagado: ni una sentencia, ni lectura del pedido. */
function p1_off( array $env ): void {
	$w                       = p1_world( $env );
	$env['flags']['enabled'] = false;
	$e                       = p1_mark( $env );
	p1_check( OnTracking::OFF === $e['on']->handle( $w['id'] ) && 0 === p1_statements( $e ), 'Apagado: handle no hace ni una sentencia.' );
	p1_check( array() === $e['on']->sweep( 50 ) && 0 === p1_statements( $e ), 'Apagado: el barrido tampoco.' );
	p1_check( OnTracking::OFF === $e['on']->handle( 0 ), 'Pedido inválido.' );
	p1_check( 0 === count( $w['order']->notes ) && 0 === count( p1_bot( $env, $w ) ) && 0 === p1_events( $env, $w ), 'Apagado: sin notas, mensajes ni huellas.' );
	$env['flags']['enabled'] = true;
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Encendido: avisa.' );
	echo "POS01 módulo apagado.\n";
}

/** Un resumen de guía obsoleto (la guía cambió después del evento) no avisa: llegará el evento de la nueva. */
function p1_stale_digest( array $env ): void {
	$w      = p1_world( $env );
	$digest = hash( 'sha256', '123456789012' . "\n" . 'https://www.servientrega.com/rastreo?guia=123456789012' );
	p1_check( OnTracking::STALE === $env['on']->handle( $w['id'], hash( 'sha256', 'otra' ) ), 'Resumen distinto: obsoleto.' );
	p1_check( 0 === count( p1_bot( $env, $w ) ) && 0 === p1_events( $env, $w ), 'Obsoleto: nada escrito.' );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'], $digest ), 'Resumen coincidente (la fórmula del tema): avisa.' );
	p1_check( OnTracking::digest( '123456789012', 'https://www.servientrega.com/rastreo?guia=123456789012' ) === $digest, 'La fórmula es la del tema.' );
	// El tema emite el evento con la misma fórmula: se comprueba sobre el código fuente.
	$theme = (string) file_get_contents( __DIR__ . '/../../../../admin/bsc-orders-page.php' );
	p1_check( 1 === preg_match( "/do_action\(\s*'bsc_order_tracking_saved',\s*\\\$order_id,\s*hash\(\s*'sha256',\s*\\\$tracking_code\s*\.\s*\"\\\\n\"\s*\.\s*\\\$tracking_link\s*\)\s*\)/", $theme ), 'El tema emite bsc_order_tracking_saved con order_id y el resumen de código y enlace.' );
	$save = (int) strpos( $theme, 'function bsc_ajax_save_tracking' );
	$emit = (int) strpos( $theme, "do_action( 'bsc_order_tracking_saved'" );
	$meta = (int) strpos( $theme, "update_post_meta( \$order_id, '_bsc_tracking_link'", $save );
	$ship = (int) strpos( $theme, 'bsc_maybe_send_shipping_email_for_order( $order )', $save );
	$send = (int) strpos( $theme, "wp_send_json_success(\n\t\tarray(\n\t\t\t'message'       => 'Tracking guardado'", $save );
	p1_check( $save > 0 && $meta > $save && $ship > $meta && $emit > $ship && $send > $emit, 'El evento sale después de guardar y del correo, antes de responder.' );
	p1_check( 1 === substr_count( $theme, "do_action( 'bsc_order_tracking_saved'" ), 'Una sola emisión.' );
	echo "POS01 evento del tema y resumen.\n";
}

/** Otra persona cambia el hilo entre la lectura y el mensaje: se relee y sale un solo aviso. */
function p1_race_thread( array $env ): void {
	$w                  = p1_world( $env );
	$env['racy']->times = 2;
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Se reintenta y avisa.' );
	p1_check( 2 <= $env['racy']->bumps, 'La competencia ocurrió.' );
	p1_check( 1 === count( p1_bot( $env, $w ) ) && 1 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ), 'Un mensaje, un trabajo y una huella.' );
	$env['racy']->times = 99;
	$w                  = p1_world( $env );
	$threw              = false;
	try {
		$env['on']->handle( $w['id'] );
	} catch ( Throwable $error ) {
		$threw = true;
	}
	$env['racy']->times = 0;
	p1_check( $threw && 0 === p1_events( $env, $w ) && 0 === count( p1_bot( $env, $w ) ) && 0 === p1_jobs( $env, $w ), 'Si el hilo no cede, falla sin huella ni trabajo: nada queda a medias.' );
	p1_check( OnTracking::SENT === $env['on']->handle( $w['id'] ), 'Y el siguiente intento avisa.' );
	echo "POS01 hilo que cambia a la vez.\n";
}

/** Una plantilla ausente falla sin huella; el barrido reintenta una vez y no repite. */
function p1_sweep( array $env ): void {
	$env['conn']->query( 'UPDATE ' . p1_t( $env, 'orders' ) . ' SET requires_review=1' );
	$w     = p1_world( $env );
	$empty = new MarkdownReplies( array() );
	$audit = $env['audit'];
	$broke = new OnTracking( $env['tracking'], $env['store'], $env['work'], $empty, $audit, new Pos01Clock(), static fn( Conversation $t ) => $env['queue']->enqueue_bot( $t ), static fn(): bool => true, static fn(): bool => true, static fn(): int => time() - 3600 );
	$threw = false;
	try {
		$broke->handle( $w['id'] );
	} catch ( Throwable $error ) {
		$threw = true;
	}
	p1_check( $threw && 0 === p1_events( $env, $w ) && 0 === p1_jobs( $env, $w ), 'Sin plantilla falla sin huella ni trabajo.' );
	$out = $broke->sweep( 50 );
	p1_check( 1 <= ( $out['failed'] ?? 0 ) && 0 === p1_events( $env, $w ), 'El barrido sin plantilla no avisa ni deja huella.' );
	$out = $env['on']->sweep( 50 );
	p1_check( 1 === ( $out[ OnTracking::SENT ] ?? 0 ) && 1 === count( p1_bot( $env, $w ) ) && 1 === p1_jobs( $env, $w ), 'Restaurada la plantilla, el barrido avisa una vez: ' . json_encode( $out ) );
	p1_check( array() === $env['on']->sweep( 50 ) && 1 === count( p1_bot( $env, $w ) ), 'Un segundo barrido no encuentra ni repite nada.' );
	foreach ( array( 0, 201 ) as $bad ) {
		$bad_limit = false;
		try {
			$env['on']->sweep( $bad );
		} catch ( InvalidArgumentException $error ) {
			$bad_limit = true;
		}
		p1_check( $bad_limit, 'Límite inválido ' . $bad . '.' );
	}
	echo "POS01 barrido de avisos pendientes.\n";
}

/** Encender el aviso con pedidos antiguos ya despachados no avisa a nadie: el barrido solo mira guías guardadas tras la activación. */
function p1_sweep_gate( array $env ): void {
	$env['conn']->query( 'UPDATE ' . p1_t( $env, 'orders' ) . ' SET requires_review=1' );
	$now                     = time();
	$env['flags']['activated'] = $now - 100;
	$old                     = p1_world( $env, array( 'saved_at' => $now - 864000 ) );
	$old['order']->status    = 'shipped';
	$undated                 = p1_world( $env );
	$undated['order']->delete_meta_data( '_bsc_tracking_saved_at' );
	$worlds = array( $old, $undated );
	foreach ( array( 'completed', 'cancelled', 'refunded' ) as $status ) {
		$x                  = p1_world( $env );
		$x['order']->status = $status;
		$worlds[]           = $x;
	}
	p1_check( array() === $env['on']->sweep( 50 ), 'Pedidos antiguos, sin fecha, completados, cancelados y reembolsados: el barrido no avisa.' );
	foreach ( $worlds as $x ) {
		p1_check( 0 === count( p1_bot( $env, $x ) ) && 0 === p1_jobs( $env, $x ) && 0 === p1_events( $env, $x ), 'Nada escrito para un pedido fuera de la ventana.' );
	}
	$fresh                     = p1_world( $env );
	$env['flags']['activated'] = 0;
	p1_check( array() === $env['on']->sweep( 50 ) && 0 === count( p1_bot( $env, $fresh ) ), 'Sin marca de activación el barrido no avisa.' );
	$env['flags']['activated'] = $now - 100;
	$out                       = $env['on']->sweep( 50 );
	p1_check( array( OnTracking::SENT => 1 ) === $out && 1 === count( p1_bot( $env, $fresh ) ), 'Solo la guía guardada tras la activación se avisa: ' . json_encode( $out ) );
	foreach ( $worlds as $x ) {
		p1_check( 0 === count( p1_bot( $env, $x ) ), 'Los antiguos siguen sin aviso.' );
	}
	echo "POS01 barrido solo de guías posteriores a la activación.\n";
}

/** Los rechazos terminales no se repiten, no llenan el límite del barrido y las lecturas de pedidos tienen tope. */
function p1_terminal( array $env ): void {
	$env['conn']->query( 'UPDATE ' . p1_t( $env, 'orders' ) . ' SET requires_review=1' );
	$old = p1_world( $env );
	$env['conn']->query( 'UPDATE ' . p1_t( $env, 'orders' ) . " SET updated_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 HOUR) WHERE order_id={$old['id']}" );
	$own = p1_world( $env );
	p1_check( OnTracking::SENT === $env['on']->handle( $own['id'] ), 'El pedido propio ya avisado.' );
	$bad = array();
	for ( $i = 0; $i < 5; ++$i ) {
		$bad[] = p1_world( $env, array( 'mark_thread' => $own['thread'] ) );
	}
	$before = p1_skips( $env );
	foreach ( $bad as $x ) {
		p1_check( OnTracking::UNOWNED === $env['on']->handle( $x['id'] ), 'Sin titularidad.' );
	}
	p1_check( $before + 5 === p1_skips( $env ), 'Una huella terminal por pedido.' );
	$state = (string) p1_val( $env, 'SELECT state FROM ' . p1_t( $env, 'events' ) . " WHERE kind='order.tracking.skipped' ORDER BY received_at DESC LIMIT 1" );
	p1_check( 'skipped_unowned' === $state, 'La huella terminal lleva el motivo: ' . $state );
	foreach ( $bad as $x ) {
		$env['on']->handle( $x['id'] );
	}
	p1_check( $before + 5 === p1_skips( $env ), 'Repetir no duplica.' );
	$out = $env['on']->sweep( 1 );
	p1_check( array( OnTracking::SENT => 1 ) === $out && 1 === count( p1_bot( $env, $old ) ), 'Cinco terminales más nuevos no llenan el límite: el barrido llega al pedido pendiente: ' . json_encode( $out ) );
	p1_check( array() === $env['on']->sweep( 50 ), 'Ni los terminales ni los avisados vuelven a entrar.' );
	// Si la guía cambia, el rechazo terminal anterior ya no cuenta: se evalúa de nuevo.
	$bad[0]['order']->update_meta_data( '_bsc_tracking_code', '555444333222' );
	p1_check( OnTracking::UNOWNED === $env['on']->handle( $bad[0]['id'] ) && $before + 6 === p1_skips( $env ), 'Otra guía, otra evaluación y otra huella terminal.' );
	// Tope de lecturas de pedidos por pasada.
	$capped                  = new Tracking( $env['db'], $env['work'], 3 );
	$GLOBALS['pos01_reads'] = 0;
	$capped->pending( 50, 30, static fn( array $order ): ?string => null );
	p1_check( 3 >= $GLOBALS['pos01_reads'] && 0 < $GLOBALS['pos01_reads'], 'Tope de lecturas: ' . $GLOBALS['pos01_reads'] );
	echo "POS01 huellas terminales, paginación y tope de lecturas.\n";
}

/** La plantilla cumple la forma, usa solo sus marcadores y pasa el GroundingGuard real. */
function p1_template( string $template ): void {
	p1_check( '' !== trim( $template ), 'tracking.md no está vacío.' );
	p1_check( 3 === preg_match_all( '/^@@ (shipped|corrected|suggestion)$/m', $template ), 'tracking.md: tres secciones.' );
	p1_check( 0 === preg_match( '/\{\{(?!(?:tracking|order)\}\})/', $template ), 'tracking.md: solo los marcadores tracking y order.' );
	p1_check( 0 === preg_match( '/<|>/', $template ), 'tracking.md: sin etiquetas.' );
	$guard = new GroundingGuard();
	preg_match_all( '/^@@ (\w+)\n(.*?)(?=^@@|\z)/ms', $template, $sections, PREG_SET_ORDER );
	$seen = array();
	foreach ( $sections as $section ) {
		if ( 'suggestion' === $section[1] ) {
			continue;
		}
		$body = trim( $section[2] );
		p1_check( 0 === preg_match( '/`|\[\[/', $body ), $section[1] . ': sin comillas invertidas ni marcadores del guardia.' );
		p1_check( 1 === substr_count( $body, '{{order}}' ) && 1 === substr_count( $body, '{{tracking}}' ), $section[1] . ': un pedido y una guía.' );
		$check = $guard->check( str_replace( array( '{{order}}', '{{tracking}}' ), array( '#1234', "transportadora, guía abc\nenlace" ), $body ), array() );
		p1_check( $check['ok'], 'GroundingGuard ' . $section[1] . ': ' . implode( ',', $check['violations'] ) );
		p1_check( 0 === preg_match( POS01_DELIVERY_WORDS, $body ), $section[1] . ': no declara entrega ni promete fecha.' );
		$seen[] = $section[1];
	}
	sort( $seen );
	p1_check( array( 'corrected', 'shipped' ) === $seen, 'GroundingGuard: las dos secciones de la clienta.' );
	echo "POS01 plantilla tracking.md.\n";
}

// ------------------------------------------------------------------ carreras entre conexiones

/**
 * Parte hija: reconstruye su pila, espera la señal y trata la guía del pedido.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo serializado por el padre.
 */
function p1_child( array $env, array $w ): void {
	$order           = new WC_Order( (int) $w['id'] );
	$order->customer = (int) $w['customer'];
	$order->status   = (string) $w['status'];
	foreach ( (array) $w['meta'] as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['pos01_orders'][ $order->id ] = $order;
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		fwrite( STDOUT, 'RESULT ' . $env['on']->handle( $order->id ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Lanza dos hijos sobre el mismo pedido, los sincroniza y recoge sus resultados.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $w Mundo.
 * @return list<string> Línea de resultado de cada uno.
 */
function p1_race( string $prefix, array $w ): array {
	$payload = json_encode(
		array(
			'id'       => $w['id'],
			'customer' => $w['order']->customer,
			'status'   => $w['order']->status,
			'meta'     => $w['order']->meta,
		),
		JSON_THROW_ON_ERROR
	);
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		p1_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		p1_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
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
 * Dos procesos tratan la misma guía a la vez: un aviso y un duplicado. También con la guía corregida.
 *
 * @param array<string,mixed> $env Entorno del padre.
 * @param string              $prefix Prefijo.
 */
function p1_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 6; ++$round ) {
		$w   = p1_world( $env );
		$out = p1_race( $prefix, $w );
		$ok  = array_values( array_filter( $out, static fn( string $l ): bool => 'RESULT ' . OnTracking::SENT === $l ) );
		$dup = array_values( array_filter( $out, static fn( string $l ): bool => 'RESULT ' . OnTracking::DUPLICATE === $l ) );
		$lbl = 'ronda ' . $round;
		p1_check( 1 === count( $ok ) && 1 === count( $dup ), $lbl . ': un envío y un duplicado: ' . implode( ' | ', $out ) );
		p1_check( 1 === count( p1_bot( $env, $w ) ) && 1 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ), $lbl . ': un mensaje, un trabajo y una huella.' );
	}
	// A -> B -> A con dos procesos en cada paso: un aviso y un duplicado por paso, dos correcciones.
	$w     = p1_world( $env );
	$steps = array(
		array( '123456789012', 'https://www.servientrega.com/rastreo?guia=123456789012' ),
		array( '999888777666', 'https://www.servientrega.com/rastreo?guia=999888777666' ),
		array( '123456789012', 'https://www.servientrega.com/rastreo?guia=123456789012' ),
	);
	foreach ( $steps as $i => $step ) {
		$w['order']->update_meta_data( '_bsc_tracking_code', $step[0] );
		$w['order']->update_meta_data( '_bsc_tracking_link', $step[1] );
		$out = p1_race( $prefix, $w );
		p1_check( 1 === count( array_keys( $out, 'RESULT ' . OnTracking::SENT, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . OnTracking::DUPLICATE, true ) ), 'A-B-A paso ' . $i . ': un envío y un duplicado: ' . implode( ' | ', $out ) );
	}
	$bot = p1_bot( $env, $w );
	p1_check( 3 === count( $bot ) && 3 === p1_jobs( $env, $w ) && 1 === p1_events( $env, $w ) && 2 === p1_audits( $env, $w ), 'A-B-A: tres avisos, tres trabajos, una marca y dos correcciones auditadas.' );
	p1_check( ! str_contains( $bot[0]->body, 'Actualizamos' ) && str_contains( $bot[1]->body, 'Actualizamos' ) && str_contains( $bot[2]->body, 'Actualizamos' ), 'Los dos últimos usan la sección de corrección.' );
	echo "POS01 dos procesos a la vez (6 rondas y A-B-A).\n";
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
	fwrite( STDERR, "POS01 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "POS01 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'orders' );
$template = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/tracking.md' );
try {
	p1_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		p1_child( p1_env( $conn, $prefix, $template ), $payload );
	} else {
		p1_template( $template );
		p1_check( '0' === p1_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			p1_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		$list = array(
			'normal'     => 'p1_normal',
			'repeat'     => 'p1_repeat',
			'correction' => 'p1_correction',
			'invalid'    => 'p1_invalid',
			'excluded'   => 'p1_excluded',
			'ownership'  => 'p1_ownership',
			'case'       => 'p1_case_and_human',
			'stages'     => 'p1_stages',
			'off'        => 'p1_off',
			'stale'      => 'p1_stale_digest',
			'racethr'    => 'p1_race_thread',
			'sweep'      => 'p1_sweep',
			'gate'       => 'p1_sweep_gate',
			'terminal'   => 'p1_terminal',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$list[ $label ]( p1_env( $conn, $prefix, $template ) );
			}
		}
		p1_concurrent( p1_env( $conn, $prefix, $template ), $prefix );
		// Sin residuos: al borrar las tablas del prefijo no queda ninguna, y el pedido de ensayo no dejó nada fuera de ellas.
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$owned = false;
		p1_check( '0' === p1_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "POS01 OK: camino normal y adverso, guía repetida y corregida, enlaces y códigos inválidos, exclusiones, titularidad, caso abierto, estados, apagado, procesos a la vez y repetición sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'POS01 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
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
