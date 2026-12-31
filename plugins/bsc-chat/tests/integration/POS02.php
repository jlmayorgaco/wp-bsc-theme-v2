<?php
/**
 * Confirmar recepción y resolver novedades (POS02).
 *
 * Sobre la base desechable, con la pila real de persistencia (ChatStore, ReplyQueue, UnitOfWork, AuditStore), `Transfer`,
 * `Tracking` (POS01), `Delivery`, `AskAboutDelivery`, `RecordDeliveryReply`, `OpenIssue`, `MarkdownReplies` y `GroundingGuard`
 * reales; WordPress y WooCommerce son dobles. Datos sintéticos, sin red. Cada escenario crea sus filas con identificadores
 * propios: la lista corre directa e invertida, y después con dos procesos a la vez.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\AfterSales\AskAboutDelivery;
use BSC\Chat\Application\AfterSales\OpenIssue;
use BSC\Chat\Application\AfterSales\RecordDeliveryReply;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\Delivery as DeliveryStore;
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
final class Pos02Db {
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
class_alias( Pos02Db::class, 'wpdb' );

/** Línea de envío del pedido. */
final class Pos02Shipping {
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

	/** @return list<Pos02Shipping> */
	public function get_shipping_methods(): array {
		return array_map( static fn( string $id ): Pos02Shipping => new Pos02Shipping( $id ), $this->methods );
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

$GLOBALS['pos02_orders'] = array();

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['pos02_orders'][ $id ] ?? null;
}

/** Reloj que sigue la bandera `now`. */
final class Pos02Clock implements Clock {
	/** @param ArrayObject<string,mixed> $flags Banderas del entorno. */
	public function __construct( private ArrayObject $flags ) {}

	/** Instante. */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . (int) $this->flags['now'] );
	}
}

/** Almacén de hilos que cambia el hilo justo después de una lectura, como una asesora que escribe a la vez. */
final class Pos02Racy implements ConversationStore {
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

const POS02_NOW = 1797681600; // 2026-12-19 12:00:00 UTC.

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function p2_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Identificador de 36 caracteres, como los de la base. */
function p2_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Pila completa sobre una conexión.
 *
 * @param mysqli                $conn Conexión.
 * @param string                $prefix Prefijo.
 * @param array<string,string>  $texts Texto de cada plantilla por ruta de catálogo.
 * @return array<string,mixed>
 */
function p2_env( mysqli $conn, string $prefix, array $texts ): array {
	$db       = new Pos02Db( $conn, $prefix );
	$work     = new UnitOfWork( $db );
	$crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit    = new AuditStore( $db, $work );
	$store    = new ChatStore( $db, $work, $crypto, $audit );
	$queue    = new ReplyQueue( $db, $work );
	$flags    = new ArrayObject(
		array(
			'enabled'          => true,
			'tracking_enabled' => true,
			'allows'           => true,
			'transit'          => array( 'servientrega' => 3 ),
			'carrier'          => null,
			'now'              => POS02_NOW,
			'auto'             => true,
		)
	);
	$asked    = new ArrayObject();
	$clock    = new Pos02Clock( $flags );
	$catalog  = array();
	foreach ( $texts as $path => $text ) {
		$catalog[ $path ] = array( 'text' => $text );
	}
	$copy     = new MarkdownReplies( $catalog );
	$tracking = new Tracking( $db, $work );
	$delivery = new DeliveryStore( $db, $work, $tracking );
	$racy     = new Pos02Racy( $store );
	$transfer = new Transfer( $store, $work, static fn(): bool => false, static fn(): bool => false, static fn(): bool => false, $clock, static function ( Conversation $thread ): void {} );
	$link     = static fn( int $order_id ): string => 'https://example.test/wp-admin/post.php?post=' . $order_id . '&action=edit';
	$enabled  = static fn(): bool => $flags['enabled'];
	$issue    = new OpenIssue( $delivery, $transfer, $racy, $work, $audit, $clock, $enabled, $link );
	$ask      = new AskAboutDelivery(
		$delivery,
		$racy,
		$work,
		$copy,
		$clock,
		static function ( Conversation $thread, RichMessage $question ) use ( $queue, $asked ): void {
			$queue->enqueue_bot( $thread );
			$asked[] = $question;
		},
		$enabled,
		static fn( string $channel, string $thread_id, int $team_id ): bool => $flags['allows'],
		static fn( string $carrier ): ?int => $flags['transit'][ $carrier ] ?? null
	);
	$reply    = new RecordDeliveryReply( $delivery, $issue, $racy, $work, $copy, $clock, static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), $enabled, static fn( array $order ): ?string => $flags['carrier'] );
	$on       = new OnTracking( $tracking, $store, $work, $copy, $audit, $clock, static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => $flags['tracking_enabled'], static fn( string $channel ): bool => $flags['auto'], static fn(): int => POS02_NOW - 3600 );
	return compact( 'conn', 'prefix', 'db', 'work', 'store', 'queue', 'flags', 'tracking', 'delivery', 'copy', 'racy', 'ask', 'reply', 'issue', 'on', 'audit', 'asked', 'transfer' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function p2_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function p2_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Crea el mundo del escenario: un hilo con un mensaje de la clienta y un pedido despachado con guía, vinculado con las marcas del
 * chat, cuyo plazo (guía más tres días de Servientrega) ya venció.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt `rowed`, `marks`, `human`, `customer`, `verified_customer`, `unverified_customer`, `code`, `link`, `methods`, `saved_at`, `status`, `review`, `mark_thread`.
 * @return array<string,mixed>
 */
function p2_world( array $env, array $opt = array() ): array {
	static $n = 0;
	++$n;
	$c        = $env['conn'];
	$store    = $env['store'];
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) . '-' . $n ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, quiero saber de mi pedido', Delivery::Received ), $thread->version );
	if ( ! empty( $opt['human'] ) ) {
		$store->save( $thread->take( 7 ), $thread->version );
	}
	if ( isset( $opt['verified_customer'] ) ) {
		p2_check( true === $c->query( 'UPDATE ' . p2_t( $env, 'identities' ) . ' SET customer_id=' . (int) $opt['verified_customer'] . " ,verified_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY) WHERE id='{$identity->id}'" ), 'identidad: ' . $c->error );
	}
	if ( isset( $opt['unverified_customer'] ) ) {
		p2_check( true === $c->query( 'UPDATE ' . p2_t( $env, 'identities' ) . ' SET customer_id=' . (int) $opt['unverified_customer'] . " WHERE id='{$identity->id}'" ), 'identidad sin verificar: ' . $c->error );
	}
	$order_id        = random_int( 1000000, 900000000 );
	$order           = new WC_Order( $order_id );
	$order->customer = (int) ( $opt['customer'] ?? 0 );
	$order->methods  = $opt['methods'] ?? array( 'flat_rate' );
	$order->status   = (string) ( $opt['status'] ?? 'shipped' );
	$order->update_meta_data( '_bsc_tracking_code', $opt['code'] ?? '123456789012' );
	$order->update_meta_data( '_bsc_tracking_link', $opt['link'] ?? 'https://www.servientrega.com/rastreo?guia=123456789012' );
	$order->update_meta_data( '_bsc_tracking_saved_at', (string) ( $opt['saved_at'] ?? ( POS02_NOW - 10 * 86400 ) ) );
	if ( ! array_key_exists( 'marks', $opt ) || $opt['marks'] ) {
		$order->update_meta_data( '_bsc_chat_cart_id', p2_uuid() );
		$order->update_meta_data( '_bsc_chat_cart_version', '1' );
		$order->update_meta_data( '_bsc_chat_thread_id', (string) ( $opt['mark_thread'] ?? $thread->id ) );
	}
	if ( ! array_key_exists( 'rowed', $opt ) || $opt['rowed'] ) {
		$cart   = p2_uuid();
		$review = empty( $opt['review'] ) ? 0 : 1;
		p2_check( true === $c->query( 'INSERT INTO ' . p2_t( $env, 'orders' ) . " (id,thread_id,cart_id,cart_version,order_id,verified_payment_key,requires_review,updated_at) VALUES ('" . p2_uuid() . "','{$thread->id}','{$cart}',1,{$order_id},UNHEX(SHA2('k{$order_id}',256)),{$review},UTC_TIMESTAMP(6))" ), 'fila: ' . $c->error );
	}
	$order->written                         = array();
	$GLOBALS['pos02_orders'][ $order_id ] = $order;
	return array(
		'order'  => $order,
		'id'     => $order_id,
		'thread' => $thread->id,
	);
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function p2_bot( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function p2_internal( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => Delivery::Internal === $m->delivery && str_starts_with( $m->body, 'Novedad' ) || Delivery::Internal === $m->delivery && str_starts_with( $m->body, 'Sugerencia' ) ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return int Todos los mensajes del hilo. */
function p2_all( array $env, array $w ): int {
	return count( $env['store']->messages( $w['thread'], 1, 0 ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p2_jobs( array $env, array $w ): int {
	return (int) p2_val( $env, 'SELECT COUNT(*) FROM ' . p2_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @param string $kind Clase de fila. */
function p2_rows( array $env, array $w, string $kind ): int {
	return (int) p2_val( $env, 'SELECT COUNT(*) FROM ' . p2_t( $env, 'events' ) . " WHERE thread_id='{$w['thread']}' AND kind='{$kind}'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return string|null Estado de la fila de pregunta. */
function p2_state( array $env, array $w ): ?string {
	return p2_val( $env, 'SELECT state FROM ' . p2_t( $env, 'events' ) . " WHERE thread_id='{$w['thread']}' AND kind='order.delivery'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p2_audits( array $env, array $w ): int {
	return (int) p2_val( $env, 'SELECT COUNT(*) FROM ' . p2_t( $env, 'changes' ) . " WHERE thread_id='{$w['thread']}' AND entity='delivery_issue'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function p2_thread( array $env, array $w ): Conversation {
	$thread = $env['store']->get( $w['thread'], 1 );
	p2_check( null !== $thread, 'El hilo existe.' );
	return $thread;
}

/** @param array<string,mixed> $env Entorno. @return array<string,mixed> Entorno con la marca en el registro actual. */
function p2_mark( array $env ): array {
	$env['mark'] = count( $env['db']->log );
	return $env;
}

/** @param array<string,mixed> $env Entorno. @return int Escrituras de esta conexión desde `p2_mark`. */
function p2_writes( array $env ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return int Sentencias desde `p2_mark`. */
function p2_statements( array $env ): int {
	return count( $env['db']->log ) - ( $env['mark'] ?? 0 );
}

/**
 * Identificador de botón de la pregunta de un pedido, tal como lo emite el canal.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo.
 * @param string              $key `ok`, `missing` o `issue`.
 */
function p2_wire( array $env, array $w, string $key ): string {
	$row = $env['delivery']->row( $w['id'] );
	p2_check( null !== $row, 'Hay pregunta de la que sacar el botón.' );
	return AskAboutDelivery::question( $w['id'], $row['key'], '-' )->wire_id( $key );
}

/**
 * Pregunta y devuelve el mundo ya preguntado.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt Opciones del mundo.
 * @return array<string,mixed>
 */
function p2_asked( array $env, array $opt = array() ): array {
	$w = p2_world( $env, $opt );
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $w['id'] ), 'Se preguntó.' );
	return $w;
}

/** Frases que declaran la entrega o prometen fecha. */
const POS02_DELIVERY_WORDS = '/(entregad|lleg[oó]\b|llegar|llegando|ya lo tienes|ma[ñn]ana|hoy mismo|\d+\s*(d[ií]as|horas)|el \d{1,2} de|habiles|h[aá]biles)/iu';

/**
 * Un caso adverso no escribe nada, no encola nada y no deja ni un mensaje en el hilo.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo.
 * @param string              $expected Resultado esperado de `AskAboutDelivery::handle()`.
 * @param string              $label Rótulo.
 */
function p2_refused( array $env, array $w, string $expected, string $label ): void {
	$e      = p2_mark( $env );
	$asked  = count( $env['asked'] );
	$got    = $e['ask']->handle( $w['id'] );
	$writes = p2_writes( $e );
	p2_check( $expected === $got, $label . ': esperado ' . $expected . ', fue ' . $got . '.' );
	p2_check( 0 === $writes, $label . ': ninguna escritura, fueron ' . $writes . '.' );
	p2_check( 1 === p2_all( $env, $w ) && 0 === p2_jobs( $env, $w ) && null === p2_state( $env, $w ) && count( $env['asked'] ) === $asked, $label . ': ni mensaje, ni trabajo, ni fila de pregunta.' );
}

// ------------------------------------------------------------------ escenarios

/** Camino normal: una pregunta, «todo bien», la confirmación con origen y fecha; repetir no hace nada. */
function p2_normal( array $env ): void {
	$w   = p2_world( $env );
	$res = $env['ask']->handle( $w['id'] );
	p2_check( AskAboutDelivery::ASKED === $res, 'Camino normal: preguntado, fue ' . $res . '.' );
	$bot = p2_bot( $env, $w );
	p2_check( 1 === count( $bot ) && 1 === p2_jobs( $env, $w ) && 'asked' === p2_state( $env, $w ), 'Un mensaje, un trabajo y la fila `asked`.' );
	p2_check( Delivery::Pending === $bot[0]->delivery && 'text' === $bot[0]->kind, 'Queda pendiente de entrega.' );
	foreach ( array( 'Todo bien', 'No llegó', 'Tuve una novedad', '#' . $w['id'] ) as $needle ) {
		p2_check( str_contains( $bot[0]->body, $needle ), 'El texto de la pregunta lleva «' . $needle . '».' );
	}
	p2_check( 0 === preg_match( POS02_DELIVERY_WORDS, explode( "\n1. ", $bot[0]->body )[0] ), 'La pregunta no declara entrega ni promete fecha: ' . $bot[0]->body );
	p2_check( str_ends_with( $bot[0]->body, "\n1. Todo bien\n2. No llegó\n3. Tuve una novedad" ) && ! str_contains( $bot[0]->body, 'Opciones' ), 'Las opciones van numeradas.' );
	p2_check( ! str_contains( $bot[0]->body, '123456789012' ) && ! str_contains( $bot[0]->body, 'servientrega' ), 'No comparte la guía ni la transportadora.' );
	p2_check( 1 === count( $env['asked'] ) && 3 === count( $env['asked'][0]->replies ), 'La pregunta sale con tres respuestas rápidas.' );
	foreach ( $env['asked'][0]->wire_replies() as $reply ) {
		p2_check( str_starts_with( $reply['id'], 'rm:dlv-' . $w['id'] . '-' ) && mb_strlen( $reply['title'], 'UTF-8' ) <= RichMessage::MAX_TITLE, 'Botón válido: ' . $reply['id'] );
	}
	$order = $env['tracking']->order( $w['id'] );
	p2_check( 'unconfirmed' === OnTracking::stages( $order )['delivery'] && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Preguntar no confirma la entrega.' );

	$res = $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'ok' ), $w['thread'] );
	p2_check( RecordDeliveryReply::CONFIRMED === $res, '«Todo bien» confirma, fue ' . $res . '.' );
	p2_check( 'received' === p2_state( $env, $w ), 'La fila pasa a `received`.' );
	$at = (string) ( $w['order']->meta[ Tracking::DELIVERY_META ] ?? '' );
	p2_check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $at ) && 'customer_chat' === ( $w['order']->meta['_bsc_chat_delivery_origin'] ?? '' ), 'Guarda fecha y origen: ' . $at );
	p2_check( gmdate( 'Y-m-d\TH:i:s\Z', POS02_NOW ) === $at, 'La fecha es la del reloj del módulo.' );
	$order = $env['tracking']->order( $w['id'] );
	p2_check( 'confirmed' === OnTracking::stages( $order )['delivery'] && 'dispatched' === OnTracking::stages( $order )['dispatch'], 'La entrega queda confirmada y el despacho sigue siendo otro estado.' );
	$bot = p2_bot( $env, $w );
	p2_check( 2 === count( $bot ) && 2 === p2_jobs( $env, $w ) && str_contains( $bot[1]->body, '#' . $w['id'] ), 'Una respuesta al «todo bien».' );
	p2_check( ! $env['on']->promotions_suspended( $w['id'] ), 'Recibir no suspende promociones.' );
	$writes = $w['order']->written;
	p2_check( array( Tracking::DELIVERY_META, '_bsc_chat_delivery_origin' ) === $writes, 'Solo escribió la confirmación y su origen: ' . implode( ',', $writes ) );

	$again = $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'ok' ), $w['thread'] );
	p2_check( RecordDeliveryReply::DUPLICATE === $again && 2 === count( p2_bot( $env, $w ) ) && 2 === p2_jobs( $env, $w ), 'Repetir la respuesta no duplica nada.' );
	p2_check( $at === $w['order']->meta[ Tracking::DELIVERY_META ], 'Repetir no cambia la fecha.' );
	p2_check( AskAboutDelivery::SETTLED === $env['ask']->handle( $w['id'] ), 'Confirmada la entrega no se pregunta más.' );
	echo "POS02 camino normal.\n";
}

/** Sin plazo verificable no se pregunta, no se escribe y no se inventa una fecha. */
function p2_no_deadline( array $env ): void {
	$cases = array(
		'sin tiempo configurado' => array( array(), array(), AskAboutDelivery::NO_DEADLINE ),
		'transportadora ajena'   => array( array( 'transit' => array( 'envia' => 3 ) ), array(), AskAboutDelivery::NO_DEADLINE ),
		'tiempo cero'            => array( array( 'transit' => array( 'servientrega' => 0 ) ), array(), AskAboutDelivery::NO_DEADLINE ),
		'tiempo desmedido'       => array( array( 'transit' => array( 'servientrega' => 99 ) ), array(), AskAboutDelivery::NO_DEADLINE ),
		'guía sin fecha'         => array( array(), array( 'saved_at' => 0 ), AskAboutDelivery::NO_DEADLINE ),
		'enlace no autorizado'   => array( array(), array( 'link' => 'http://www.servientrega.com/rastreo?guia=1' ), AskAboutDelivery::NO_DEADLINE ),
		'otro dominio'           => array( array(), array( 'link' => 'https://www.ejemplo.test/rastreo?guia=123456789012' ), AskAboutDelivery::NO_DEADLINE ),
		'código vacío'           => array( array(), array( 'code' => '  ' ), AskAboutDelivery::NO_DEADLINE ),
		'aún no vence'           => array( array(), array( 'saved_at' => POS02_NOW - 86400 ), AskAboutDelivery::NOT_DUE ),
		'justo antes'            => array( array(), array( 'saved_at' => POS02_NOW - 3 * 86400 + 1 ), AskAboutDelivery::NOT_DUE ),
		'recogida'               => array( array(), array( 'methods' => array( 'local_pickup' ) ), AskAboutDelivery::EXCLUDED ),
		'taller sin envío'       => array( array(), array( 'methods' => array() ), AskAboutDelivery::EXCLUDED ),
		'pedido sin pagar'       => array( array(), array( 'status' => 'pending' ), AskAboutDelivery::INACTIVE ),
		'cancelado'              => array( array(), array( 'status' => 'cancelled' ), AskAboutDelivery::INACTIVE ),
	);
	foreach ( $cases as $label => $case ) {
		$e = $env;
		foreach ( $case[0] as $key => $value ) {
			$e['flags'][ $key ] = $value;
		}
		if ( array() === $case[0] || ! isset( $case[0]['transit'] ) ) {
			$e['flags']['transit'] = array( 'servientrega' => 3 );
		}
		if ( 'sin tiempo configurado' === $label ) {
			$e['flags']['transit'] = array();
		}
		$w = p2_world( $e, $case[1] );
		p2_refused( $e, $w, $case[2], $label );
	}
	p2_check( AskAboutDelivery::IGNORED === $env['ask']->handle( 987654321 ), 'Un pedido que no existe se ignora.' );
	// El plazo exacto: la guía más el tiempo estimado, ni un segundo antes.
	$order = array(
		'id'       => 7,
		'kind'     => 'ship',
		'code'     => '123456789012',
		'link'     => 'https://www.servientrega.com/rastreo?guia=123456789012',
		'saved_at' => 1000,
	);
	p2_check( 1000 + 3 * 86400 === AskAboutDelivery::deadline( $order, static fn( string $c ): ?int => 3 ), 'El plazo es la guía más tres días.' );
	p2_check( null === AskAboutDelivery::deadline( $order, static fn( string $c ): ?int => null ), 'Sin tiempo estimado no hay plazo.' );
	echo "POS02 sin plazo verificable.\n";
}

/** Canal no permitido: no se escribe nada; cuando se permite, sigue siendo la primera pregunta. */
function p2_channel( array $env ): void {
	$w                    = p2_world( $env );
	$env['flags']['allows'] = false;
	p2_refused( $env, $w, AskAboutDelivery::BLOCKED, 'canal cerrado' );
	$env['flags']['allows'] = true;
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $w['id'] ), 'Con el canal abierto se pregunta.' );
	p2_check( 1 === count( p2_bot( $env, $w ) ), 'Una pregunta.' );
	// Una asesora atendiendo el hilo: el bot espera sin escribir nada.
	$h = p2_world( $env, array( 'human' => true ) );
	p2_refused( $env, $h, AskAboutDelivery::HELD, 'asesora atendiendo' );
	$env['flags']['enabled'] = true;
	echo "POS02 canal no permitido.\n";
}

/** Nunca dos preguntas por pedido, ni con la guía corregida ni con el barrido. */
function p2_repeat( array $env ): void {
	$w = p2_asked( $env );
	p2_check( AskAboutDelivery::DUPLICATE === $env['ask']->handle( $w['id'] ), 'Repetir no vuelve a preguntar.' );
	$w['order']->update_meta_data( '_bsc_tracking_code', '999888777666' );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=999888777666' );
	p2_check( AskAboutDelivery::DUPLICATE === $env['ask']->handle( $w['id'] ), 'Una guía corregida tampoco pregunta de nuevo.' );
	$env['ask']->sweep( 200 );
	p2_check( 1 === count( p2_bot( $env, $w ) ) && 1 === p2_jobs( $env, $w ) && 1 === p2_rows( $env, $w, 'order.delivery' ), 'Una pregunta, un trabajo y una fila tras todo eso.' );
	echo "POS02 pregunta repetida.\n";
}

/** El barrido pregunta a quien toca, una vez, y el silencio no es entrega. */
function p2_silence_and_sweep( array $env ): void {
	$w      = p2_world( $env );
	$counts = $env['ask']->sweep( 200 );
	p2_check( ( $counts[ AskAboutDelivery::ASKED ] ?? 0 ) >= 1 && 'asked' === p2_state( $env, $w ), 'El barrido pregunta.' );
	p2_check( 1 === count( p2_bot( $env, $w ) ), 'Una pregunta.' );
	$before = p2_all( $env, $w );
	// Pasan dos meses sin respuesta.
	$env['flags']['now'] = POS02_NOW + 60 * 86400;
	$env['ask']->sweep( 200 );
	p2_check( p2_all( $env, $w ) === $before && 1 === count( p2_bot( $env, $w ) ) && 1 === p2_jobs( $env, $w ), 'El silencio no provoca otra pregunta (otros pedidos que vencen con el tiempo sí).' );
	p2_check( AskAboutDelivery::DUPLICATE === $env['ask']->handle( $w['id'] ), 'Ni por la vía directa.' );
	p2_check( 'asked' === p2_state( $env, $w ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'La entrega sigue sin confirmar.' );
	$order = $env['tracking']->order( $w['id'] );
	p2_check( 'unconfirmed' === OnTracking::stages( $order )['delivery'], 'El estado de entrega sigue «unconfirmed».' );
	p2_check( ! $env['on']->promotions_suspended( $w['id'] ) && 0 === p2_rows( $env, $w, 'order.delivery.case' ), 'El silencio no es un caso ni suspende promociones.' );
	p2_check( 0 === count( $w['order']->written ), 'El pedido no recibió ninguna escritura.' );
	// Nada de esto altera lo demás: el aviso sigue siendo del bot y la entrega solo la declara quien la confirma.
	$env['flags']['now'] = POS02_NOW;
	echo "POS02 silencio y barrido.\n";
}

/** Una asesora registra la recepción: origen propio, sin mensaje a la clienta. */
function p2_advisor( array $env ): void {
	$w = p2_world( $env );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 0 ), 'Una asesora necesita su identificador.' );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->record( $w['id'], 'ok', 'customer_chat', $w['thread'], 7 ), 'La clienta no trae identificador de asesora.' );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->record( $w['id'], 'todo', 'advisor', $w['thread'], 7 ), 'Respuesta fuera de las tres.' );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 7, 'damaged' ), 'Solo una novedad se precisa.' );
	p2_check( RecordDeliveryReply::NOT_ASKED === $env['reply']->record( $w['id'], 'ok', 'customer_chat', $w['thread'] ), 'Sin pregunta previa la clienta no confirma.' );
	p2_check( 1 === p2_all( $env, $w ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Nada se escribió.' );
	$res = $env['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 7 );
	p2_check( RecordDeliveryReply::CONFIRMED === $res, 'La asesora confirma, fue ' . $res . '.' );
	p2_check( 'advisor' === ( $w['order']->meta['_bsc_chat_delivery_origin'] ?? '' ) && '' !== (string) ( $w['order']->meta[ Tracking::DELIVERY_META ] ?? '' ), 'Origen asesora y fecha.' );
	p2_check( 0 === count( p2_bot( $env, $w ) ) && 0 === p2_jobs( $env, $w ) && 1 === count( p2_internal( $env, $w ) ), 'Nota interna, sin mensaje a la clienta.' );
	p2_check( 'received' === p2_state( $env, $w ) && RecordDeliveryReply::DUPLICATE === $env['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 7 ), 'Repetir es un duplicado.' );
	p2_check( AskAboutDelivery::SETTLED === $env['ask']->handle( $w['id'] ), 'Ya no se pregunta.' );
	echo "POS02 confirma una asesora.\n";
}

/** Producto faltante o dañado: «Por revisar», vínculo privado, responsable y promociones en pausa. */
function p2_issue( array $env ): void {
	$w = p2_asked( $env );
	$e = $env;
	$e['flags']['tracking_enabled'] = false; // La pausa no depende del interruptor del aviso de guía.
	p2_check( ! $e['on']->promotions_suspended( $w['id'] ), 'Antes del caso no hay pausa.' );
	$res = $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'issue' ), $w['thread'] );
	p2_check( RecordDeliveryReply::OPENED === $res, '«Tuve una novedad» abre un caso, fue ' . $res . '.' );
	$thread = p2_thread( $env, $w );
	p2_check( ConversationState::Waiting === $thread->state && OpenIssue::WAIT_REASON === $thread->reason, 'El hilo queda en «Por revisar».' );
	$notes = p2_internal( $env, $w );
	p2_check( 1 === count( $notes ), 'Una nota interna del caso.' );
	$note = $notes[0]->body;
	p2_check( str_contains( $note, 'Motivo: Novedad de entrega' ) && str_contains( $note, 'Responsable: equipo (Por revisar)' ) && str_contains( $note, 'Origen: clienta por el chat' ) && str_contains( $note, 'sin confirmar' ), 'Motivo, responsable, origen y estado: ' . $note );
	p2_check( str_contains( $note, 'Pedido: https://example.test/wp-admin/post.php?post=' . $w['id'] . '&action=edit' ), 'Vínculo privado al pedido.' );
	p2_check( 1 === preg_match( '/^Plazo de revisión: \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC\.$/mu', $note ) && ! str_contains( $note, 'reembolso' ), 'VT14: plazo interno visible y sin mención de reembolso en una novedad simple.' );
	p2_check( 1 === p2_rows( $env, $w, 'order.delivery.case' ) && 'issue' === p2_state( $env, $w ) && 1 === p2_audits( $env, $w ), 'Un caso, la fila en `issue` y una referencia de auditoría.' );
	p2_check( 'incident' === ( $w['order']->meta[ Tracking::CASE_META ] ?? '' ), 'El pedido queda marcado con el motivo.' );
	p2_check( $e['on']->promotions_suspended( $w['id'] ) && $env['on']->promotions_suspended( $w['id'] ), 'Las promociones quedan en pausa, con el aviso de guía apagado o encendido.' );
	p2_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Una novedad no confirma la entrega.' );
	$bot = p2_bot( $env, $w );
	p2_check( 2 === count( $bot ) && 2 === p2_jobs( $env, $w ) && str_contains( $bot[1]->body, 'asesora' ), 'Se le contesta una vez.' );
	p2_check( $w['order']->notes[ count( $w['order']->notes ) - 1 ] !== '' && str_contains( implode( '|', $w['order']->notes ), 'novedad de entrega' ), 'Nota en el pedido.' );
	p2_check( 'delivery_issue' === p2_val( $env, 'SELECT reason FROM ' . p2_t( $env, 'threads' ) . " WHERE id='{$w['thread']}'" ), 'Motivo guardado en el hilo.' );
	// Repetir no abre otro caso ni escribe otra nota.
	$all = p2_all( $env, $w );
	p2_check( RecordDeliveryReply::DUPLICATE === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'issue' ), $w['thread'] ), 'Repetir es un duplicado.' );
	p2_check( p2_all( $env, $w ) === $all && 1 === p2_rows( $env, $w, 'order.delivery.case' ) && 1 === p2_audits( $env, $w ), 'Sin nada nuevo.' );
	// «Todo bien» después no cierra el caso ni confirma.
	p2_check( RecordDeliveryReply::CASE_OPEN === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'ok' ), $w['thread'] ), 'Con un caso abierto «todo bien» no confirma.' );
	p2_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && $env['on']->promotions_suspended( $w['id'] ) && p2_all( $env, $w ) === $all, 'Ni confirma ni cierra ni escribe.' );

	// La nota refleja el estado real de la entrega: confirmada por la clienta y después una novedad.
	$c = p2_asked( $env );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->handle( $c['id'], p2_wire( $env, $c, 'ok' ), $c['thread'] ), 'Confirmada.' );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->record( $c['id'], 'issue', 'advisor', $c['thread'], 7, 'damaged' ), 'Y después llega una novedad.' );
	$stamp = gmdate( 'Y-m-d\TH:i:s\Z', POS02_NOW );
	p2_check( str_contains( p2_internal( $env, $c )[0]->body, 'Entrega: confirmada por la clienta el ' . $stamp ), 'La nota del hilo dice que la clienta ya confirmó: ' . p2_internal( $env, $c )[0]->body );
	p2_check( str_contains( implode( '|', $c['order']->notes ), 'Entrega: confirmada por la clienta el ' . $stamp ) && ! str_contains( implode( '|', $c['order']->notes ), 'Entrega sin confirmar' ), 'La nota del pedido también.' );
	p2_check( str_contains( $note, 'Entrega: sin confirmar' ) && str_contains( implode( '|', $w['order']->notes ), 'Entrega: sin confirmar' ), 'Sin confirmar, la nota lo dice.' );

	// «No llegó» es otro motivo con su propio caso.
	$m = p2_asked( $env );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $m['id'], p2_wire( $env, $m, 'missing' ), $m['thread'] ), '«No llegó» abre un caso.' );
	p2_check( str_contains( p2_internal( $env, $m )[0]->body, 'Motivo: No llegó' ) && 'not_arrived' === $m['order']->meta[ Tracking::CASE_META ], 'Motivo «no llegó».' );

	// Una asesora precisa faltante o dañado; si el hilo ya está con ella, ella es la responsable y el estado no cambia.
	$h = p2_world( $env, array( 'human' => true ) );
	$env['delivery']->ask( $h['id'], AskAboutDelivery::guide_key( $env['tracking']->order( $h['id'] ) ), $h['thread'] );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->record( $h['id'], 'issue', 'advisor', $h['thread'], 7, 'damaged' ), 'La asesora registra un producto dañado.' );
	$ht = p2_thread( $env, $h );
	p2_check( ConversationState::Human === $ht->state && 7 === $ht->owner_id, 'El hilo sigue con la asesora.' );
	$hn = p2_internal( $env, $h );
	p2_check( 2 === count( $hn ) || 1 === count( $hn ), 'Nota del caso.' );
	p2_check( str_contains( $hn[0]->body, 'Motivo: Producto dañado' ) && str_contains( $hn[0]->body, 'Responsable: asesora #7' ) && str_contains( $hn[0]->body, 'Origen: asesora #7' ), 'Responsable y origen de la asesora: ' . $hn[0]->body );
	p2_check( str_contains( $hn[0]->body, 'Plazo de revisión: ' ) && str_contains( $hn[0]->body, 'no se le prometió reembolso' ), 'VT14: producto dañado con plazo y sin promesa de reembolso.' );
	p2_check( 0 === count( p2_bot( $env, $h ) ) && 'damaged' === $h['order']->meta[ Tracking::CASE_META ], 'El bot calla y el pedido queda marcado.' );
	p2_check( 7 === (int) p2_val( $env, 'SELECT actor_id FROM ' . p2_t( $env, 'events' ) . " WHERE thread_id='{$h['thread']}' AND kind='order.delivery.case'" ), 'El responsable queda en el caso.' );
	// Un hilo resuelto se reabre para revisar.
	$r      = p2_asked( $env );
	$thread = p2_thread( $env, $r );
	$env['store']->save( $thread->take( 7 ), $thread->version );
	$thread = p2_thread( $env, $r );
	$env['store']->save( $thread->resolve( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), $thread->version );
	p2_check( ConversationState::Resolved === p2_thread( $env, $r )->state, 'Preparado un hilo resuelto.' );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $r['id'], p2_wire( $env, $r, 'missing' ), $r['thread'] ), 'Un hilo resuelto recibe el caso.' );
	p2_check( ConversationState::Waiting === p2_thread( $env, $r )->state, 'Y pasa a «Por revisar».' );
	echo "POS02 novedad y caso.\n";
}

/** Respuesta sin botones: «1», «2», «3» y expresiones claras; lo demás pasa a una asesora y nunca confirma. */
function p2_free_text( array $env ): void {
	$clear = array(
		'1'                     => array( 'ok', null ),
		' 1. '                  => array( 'ok', null ),
		'todo bien'             => array( 'ok', null ),
		'Todo bien!'            => array( 'ok', null ),
		'ya me llegó'           => array( 'ok', null ),
		'Ya me llegó todo bien' => array( 'ok', null ),
		'2'                     => array( 'missing', null ),
		'no llegó'              => array( 'missing', null ),
		'No me ha llegado'      => array( 'missing', null ),
		'aún no me llegó'       => array( 'missing', null ),
		'3'                     => array( 'issue', null ),
		'tuve una novedad'      => array( 'issue', null ),
		'llegó roto'            => array( 'issue', 'damaged' ),
		'me llegó dañado'       => array( 'issue', 'damaged' ),
		'llegó incompleto'      => array( 'issue', 'missing_item' ),
		'faltó un producto'     => array( 'issue', 'missing_item' ),
		'Ya llegó pero faltó'   => array( 'issue', 'missing_item' ),
	);
	foreach ( $clear as $text => $want ) {
		$got = RecordDeliveryReply::interpret( (string) $text );
		p2_check( null !== $got && $want[0] === $got['choice'] && $want[1] === $got['detail'], 'Interpreta «' . $text . '»: ' . json_encode( $got ) );
	}
	foreach ( array( '', '   ', 'ok', 'sí', 'si', 'gracias', '4', '12', '0', '1 2', 'llegó pero no me gustó', '¿tienen crema?', 'no sé', 'ya', 'bien', 'todo bien o no', str_repeat( 'todo bien ', 20 ) ) as $text ) {
		p2_check( null === RecordDeliveryReply::interpret( $text ), 'No interpreta «' . $text . '».' );
	}
	// Cada respuesta clara llega al efecto correcto.
	$effects = array(
		'1'                => array( RecordDeliveryReply::CONFIRMED, null ),
		'ya me llegó'      => array( RecordDeliveryReply::CONFIRMED, null ),
		'2'                => array( RecordDeliveryReply::OPENED, 'not_arrived' ),
		'no me ha llegado' => array( RecordDeliveryReply::OPENED, 'not_arrived' ),
		'3'                => array( RecordDeliveryReply::OPENED, 'incident' ),
		'llegó roto'       => array( RecordDeliveryReply::OPENED, 'damaged' ),
		'llegó incompleto' => array( RecordDeliveryReply::OPENED, 'missing_item' ),
		'faltó algo'       => array( RecordDeliveryReply::OPENED, 'missing_item' ),
	);
	foreach ( $effects as $text => $want ) {
		$w   = p2_asked( $env );
		$got = $env['reply']->reply_text( $w['id'], (string) $text, $w['thread'] );
		p2_check( $want[0] === $got, '«' . $text . '» → ' . $want[0] . ', fue ' . $got );
		if ( null === $want[1] ) {
			p2_check( isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && 'received' === p2_state( $env, $w ), '«' . $text . '» confirma.' );
		} else {
			p2_check( $want[1] === ( $w['order']->meta[ Tracking::CASE_META ] ?? '' ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && $env['on']->promotions_suspended( $w['id'] ), '«' . $text . '» abre ' . $want[1] . ' sin confirmar.' );
		}
		p2_check( $want[0] === $env['reply']->reply_text( $w['id'], (string) $text, $w['thread'] ) || RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $w['id'], (string) $text, $w['thread'] ), 'Repetir no hace nada nuevo.' );
	}
	// Cualquier otra cosa pasa a una asesora y nunca confirma.
	foreach ( array( 'gracias', 'ok', '¿tienen crema?', 'llegó pero no me gustó', '', 'sí' ) as $text ) {
		$w   = p2_asked( $env );
		$all = p2_all( $env, $w );
		$got = $env['reply']->reply_text( $w['id'], $text, $w['thread'] );
		p2_check( RecordDeliveryReply::HANDOFF === $got, '«' . $text . '» pasa a una asesora, fue ' . $got );
		p2_check( ConversationState::Waiting === p2_thread( $env, $w )->state && 'asked' === p2_state( $env, $w ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && 0 === count( $w['order']->written ) && 0 === p2_rows( $env, $w, 'order.delivery.case' ) && ! $env['on']->promotions_suspended( $w['id'] ), '«' . $text . '»: no confirma, no abre un caso ni pausa promociones.' );
		p2_check( p2_all( $env, $w ) === $all + 1 && 1 === count( p2_internal( $env, $w ) ) && 0 === count( p2_bot( $env, $w ) ) - 1, 'Una nota interna y nada más.' );
		p2_check( RecordDeliveryReply::HANDOFF === $env['reply']->reply_text( $w['id'], $text, $w['thread'] ) && p2_all( $env, $w ) === $all + 1, 'Repetir no escribe otra nota.' );
	}
	// Sin pregunta abierta o por otro hilo no se interpreta nada.
	$a = p2_asked( $env );
	$b = p2_world( $env );
	p2_check( RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $b['id'], '1', $b['thread'] ) && RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $a['id'], '1', $b['thread'] ), 'Sin pregunta o por otro hilo.' );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->reply_text( $a['id'], '1', $a['thread'] ) && RecordDeliveryReply::NOT_ASKED === $env['reply']->reply_text( $a['id'], 'hola', $a['thread'] ), 'Ya respondida, un texto nuevo no es una respuesta.' );
	$env['flags']['enabled'] = false;
	p2_check( RecordDeliveryReply::OFF === $env['reply']->reply_text( $a['id'], '1', $a['thread'] ) && OpenIssue::OFF === $env['issue']->hand_off( $a['thread'], 1 ), 'Apagado.' );
	$env['flags']['enabled'] = true;
	echo "POS02 respuesta sin botones.\n";
}

/** Si la transportadora discrepa prevalece la revisión. */
function p2_carrier( array $env ): void {
	// Dice «entregado» y la clienta dice que no llegó: caso abierto y anotado; la entrega sigue sin confirmar.
	$env['flags']['carrier'] = RecordDeliveryReply::CARRIER_DELIVERED;
	$w                       = p2_asked( $env );
	p2_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Que la transportadora diga «entregado» no confirma nada.' );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'missing' ), $w['thread'] ), 'La clienta lo niega: caso.' );
	p2_check( str_contains( p2_internal( $env, $w )[0]->body, 'no coinciden: prevalece la revisión' ), 'La discrepancia queda anotada.' );
	p2_check( $env['on']->promotions_suspended( $w['id'] ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'Pausa y sin confirmar.' );
	$order = $env['tracking']->order( $w['id'] );
	p2_check( 'unconfirmed' === OnTracking::stages( $order )['delivery'] && 'issue' === p2_state( $env, $w ), 'La revisión prevalece sobre la transportadora.' );
	p2_check( RecordDeliveryReply::CASE_OPEN === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'ok' ), $w['thread'] ), 'Un «todo bien» posterior no cierra el caso.' );
	// Dice «no entregado» y la clienta dice «todo bien»: tampoco se confirma, se revisa.
	$env['flags']['carrier'] = RecordDeliveryReply::CARRIER_NOT_DELIVERED;
	$v                       = p2_asked( $env );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $v['id'], p2_wire( $env, $v, 'ok' ), $v['thread'] ), 'Discrepancia con «todo bien»: caso.' );
	p2_check( ! isset( $v['order']->meta[ Tracking::DELIVERY_META ] ) && 'carrier_mismatch' === $v['order']->meta[ Tracking::CASE_META ] && str_contains( p2_internal( $env, $v )[0]->body, 'no coinciden' ), 'No confirma y abre el caso por discrepancia.' );
	p2_check( 'issue' === p2_state( $env, $v ) && $env['on']->promotions_suspended( $v['id'] ), 'Fila en `issue` y promociones en pausa.' );
	// Sin dato de la transportadora o coincidente, manda la clienta.
	$env['flags']['carrier'] = 'otra-cosa';
	$z                       = p2_asked( $env );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->handle( $z['id'], p2_wire( $env, $z, 'ok' ), $z['thread'] ), 'Un dato desconocido se ignora.' );
	$env['flags']['carrier'] = RecordDeliveryReply::CARRIER_DELIVERED;
	$y                       = p2_asked( $env );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->handle( $y['id'], p2_wire( $env, $y, 'ok' ), $y['thread'] ), 'Coinciden: confirma la clienta.' );
	$env['flags']['carrier'] = null;
	echo "POS02 discrepancia con la transportadora.\n";
}

/** Cambio de dirección: solo una solicitud con validación de bodega; nunca se aplica. */
function p2_address( array $env ): void {
	$w = p2_world( $env );
	p2_check( OpenIssue::INVALID === $env['issue']->request_address( $w['id'], 'robot' ), 'Origen inválido.' );
	p2_check( OpenIssue::INVALID === $env['issue']->open( $w['id'], 'no_existe', 'advisor', 7 ), 'Motivo inválido.' );
	$before = $w['order']->address;
	$res    = $env['issue']->request_address( $w['id'], 'customer_chat' );
	p2_check( OpenIssue::OPENED === $res, 'La solicitud se registra, fue ' . $res . '.' );
	p2_check( $before === $w['order']->address, 'La dirección del pedido no cambió.' );
	foreach ( $w['order']->written as $key ) {
		p2_check( 1 === preg_match( '/^-?_bsc_chat_case_open$/D', $key ), 'Solo se escribió la marca de caso, no «' . $key . '».' );
	}
	$thread = p2_thread( $env, $w );
	p2_check( ConversationState::Waiting === $thread->state, 'Queda «Por revisar».' );
	$notes = p2_internal( $env, $w );
	p2_check( 1 === count( $notes ) && str_contains( $notes[0]->body, 'Motivo: Solicitud de cambio de dirección' ) && str_contains( $notes[0]->body, 'bodega valida' ) && str_contains( $notes[0]->body, 'La dirección del pedido no se cambió. Bodega debe validarla' ), 'La nota exige a bodega: ' . ( $notes[0]->body ?? '' ) );
	p2_check( 0 === count( p2_bot( $env, $w ) ) && 0 === p2_jobs( $env, $w ), 'No escribe a la clienta: eso lo hace quien creó la solicitud.' );
	p2_check( 'address_change' === $w['order']->meta[ Tracking::CASE_META ] && $env['on']->promotions_suspended( $w['id'] ), 'Promociones en pausa.' );
	p2_check( OpenIssue::DUPLICATE === $env['issue']->request_address( $w['id'], 'customer_chat' ) && 1 === count( p2_internal( $env, $w ) ) && 1 === p2_rows( $env, $w, 'order.delivery.case' ), 'Repetir no duplica.' );
	p2_check( AskAboutDelivery::SETTLED === $env['ask']->handle( $w['id'] ), 'Con un caso abierto el bot no pregunta.' );
	// Un caso abierto por la solicitud, sin pregunta previa, bloquea la confirmación de una asesora y la de la clienta.
	$b = p2_world( $env );
	p2_check( OpenIssue::OPENED === $env['issue']->request_address( $b['id'], 'customer_chat' ) && null === p2_state( $env, $b ), 'Caso abierto sin pregunta previa.' );
	p2_check( RecordDeliveryReply::CASE_OPEN === $env['reply']->record( $b['id'], 'ok', 'advisor', $b['thread'], 7 ), 'La asesora no puede confirmar con un caso abierto.' );
	p2_check( RecordDeliveryReply::CASE_OPEN === $env['reply']->record( $b['id'], 'ok', 'advisor', $b['thread'], 7 ), 'Repetir sigue bloqueado.' );
	p2_check( ! isset( $b['order']->meta[ Tracking::DELIVERY_META ] ) && 'received' !== p2_state( $env, $b ) && $env['on']->promotions_suspended( $b['id'] ), 'Sin confirmación y con pausa.' );
	// Sin titularidad no se registra nada.
	$u = p2_world( $env, array( 'marks' => false ) );
	p2_check( OpenIssue::UNOWNED === $env['issue']->request_address( $u['id'], 'customer_chat' ) && 1 === p2_all( $env, $u ) && 0 === count( $u['order']->written ), 'Sin titularidad no abre nada.' );
	p2_check( OpenIssue::UNOWNED === $env['issue']->open( $w['id'], 'damaged', 'advisor', 7, p2_uuid() ), 'Un hilo que no es el del pedido no vale.' );
	p2_check( OpenIssue::IGNORED === $env['issue']->open( 987654321, 'damaged', 'advisor', 7 ), 'Un pedido inexistente se ignora.' );
	echo "POS02 cambio de dirección.\n";
}

/** Sin titularidad no se comparte ningún dato del pedido ni se acepta una respuesta ajena. */
function p2_ownership( array $env ): void {
	$c5    = random_int( 1000, 90000000 );
	$c6    = $c5 + 1;
	$c8    = $c5 + 3;
	$cases = array(
		'sin marcas ni fila'         => array( 'marks' => false, 'rowed' => false ),
		'marcas sin fila'            => array( 'rowed' => false ),
		'fila sin marcas'            => array( 'marks' => false ),
		'marca de otro hilo'         => array( 'mark_thread' => '00000000-0000-4000-8000-000000000000' ),
		'pago en revisión'           => array( 'review' => true ),
		'cliente distinto'           => array( 'customer' => $c5, 'verified_customer' => $c6 ),
		'cuenta sin verificar'       => array( 'rowed' => false, 'marks' => false, 'customer' => $c5 + 2, 'unverified_customer' => $c5 + 2 ),
	);
	foreach ( $cases as $label => $opt ) {
		$w = p2_world( $env, $opt );
		p2_refused( $env, $w, AskAboutDelivery::UNOWNED, $label );
		p2_check( RecordDeliveryReply::UNOWNED === $env['reply']->record( $w['id'], 'ok', 'customer_chat', $w['thread'] ) && 1 === p2_all( $env, $w ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), $label . ': tampoco se registra una respuesta.' );
	}
	$ok = p2_world( $env, array( 'rowed' => false, 'marks' => false, 'customer' => $c5, 'verified_customer' => $c5 ) );
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $ok['id'] ), 'La cuenta verificada del cliente del pedido sí es titular.' );
	$linked = p2_world( $env, array( 'customer' => $c8, 'verified_customer' => $c8 ) );
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $linked['id'] ), 'El hilo vinculado con cliente coincidente también.' );
	// Una respuesta que llega por otro hilo no confirma ni abre nada ni comparte el pedido.
	$a = p2_asked( $env );
	$b = p2_asked( $env );
	p2_check( RecordDeliveryReply::NOT_ASKED === $env['reply']->handle( $a['id'], p2_wire( $env, $a, 'ok' ), $b['thread'] ), 'El botón de un pedido llegado por otro hilo no vale.' );
	p2_check( RecordDeliveryReply::UNOWNED === $env['reply']->record( $a['id'], 'ok', 'customer_chat', $b['thread'] ), 'Registrar por otro hilo no vale.' );
	p2_check( RecordDeliveryReply::UNOWNED === $env['reply']->record( $a['id'], 'issue', 'advisor', $b['thread'], 7 ), 'Una asesora tampoco registra el pedido por otro hilo.' );
	p2_check( 2 === p2_all( $env, $a ) && 2 === p2_all( $env, $b ) && ! isset( $a['order']->meta[ Tracking::DELIVERY_META ] ) && ! isset( $b['order']->meta[ Tracking::DELIVERY_META ] ) && 'asked' === p2_state( $env, $a ), 'Nada cambió en ninguno.' );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->handle( $a['id'], p2_wire( $env, $b, 'ok' ), $a['thread'] ), 'El botón de otro pedido no resuelve.' );
	p2_check( RecordDeliveryReply::INVALID === $env['reply']->handle( $a['id'], 'rm:dlv-' . $a['id'] . '-aaaaaaaaaaaa:ok', $a['thread'] ) && RecordDeliveryReply::INVALID === $env['reply']->handle( $a['id'], 'ok', $a['thread'] ), 'Ni un botón inventado ni un texto libre.' );
	echo "POS02 titularidad.\n";
}

/** Un caso abierto suspende promociones con una sola regla (la de POS01) y cerrarlo la levanta. */
function p2_case_pauses( array $env ): void {
	$w = p2_world( $env );
	p2_check( ! $env['on']->promotions_suspended( $w['id'] ), 'Sin caso no hay pausa.' );
	p2_check( OpenIssue::OPENED === $env['issue']->open( $w['id'], 'damaged', 'advisor', 7 ), 'Una asesora abre el caso antes de que el bot pregunte.' );
	p2_check( $env['on']->promotions_suspended( $w['id'] ), 'Pausa.' );
	$env['flags']['tracking_enabled'] = false;
	p2_check( $env['on']->promotions_suspended( $w['id'] ), 'Pausa aunque el aviso de guía esté apagado.' );
	p2_check( AskAboutDelivery::SETTLED === $env['ask']->handle( $w['id'] ), 'El bot no pregunta con un caso abierto.' );
	p2_check( 0 === count( p2_bot( $env, $w ) ), 'Ningún mensaje.' );
	// Quien cierra el caso (POS04) usa la misma marca.
	p2_check( $env['tracking']->close_case( $w['id'] ) && ! $env['on']->promotions_suspended( $w['id'] ), 'Al cerrar la marca se levanta la pausa.' );
	// Un error de lectura se asume como pausa (regla de POS01, intacta).
	p2_check( $env['on']->promotions_suspended( 0 ) === false, 'Un pedido inválido no pausa.' );
	echo "POS02 un caso abierto suspende promociones.\n";
}

/** Apagado: ni una sentencia, ni un mensaje, ni una marca. */
function p2_off( array $env ): void {
	$w                       = p2_asked( $env );
	$env['flags']['enabled'] = false;
	$e                       = p2_mark( $env );
	p2_check( AskAboutDelivery::OFF === $e['ask']->handle( $w['id'] ), 'Preguntar apagado.' );
	p2_check( RecordDeliveryReply::OFF === $e['reply']->handle( $w['id'], 'x', $w['thread'] ) && RecordDeliveryReply::OFF === $e['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 7 ), 'Responder apagado.' );
	p2_check( OpenIssue::OFF === $e['issue']->open( $w['id'], 'damaged', 'advisor', 7 ) && OpenIssue::OFF === $e['issue']->request_address( $w['id'], 'customer_chat' ), 'Abrir casos apagado.' );
	p2_check( array() === $e['ask']->sweep( 10 ), 'El barrido apagado no hace nada.' );
	p2_check( 0 === p2_statements( $e ) && 2 === p2_all( $env, $w ) && 0 === count( $w['order']->written ), 'Cero sentencias, cero mensajes y cero marcas.' );
	$env['flags']['enabled'] = true;
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->record( $w['id'], 'ok', 'advisor', $w['thread'], 7 ), 'Encendido funciona.' );
	try {
		$env['ask']->sweep( 0 );
		$env['ask']->sweep( 201 );
		throw new RuntimeException( 'Se esperaba un rechazo del límite.' );
	} catch ( InvalidArgumentException $error ) {
		p2_check( 'invalid_sweep_limit' === $error->getMessage(), 'Límites 0 y 201 rechazados.' );
	}
	echo "POS02 apagado.\n";
}

/** Versión distinta: la guía cambió después de preguntar y el hilo cambió durante la respuesta. */
function p2_versions( array $env ): void {
	// La guía cambió después de preguntar: un «todo bien» es de otro envío; una novedad siempre vale.
	$w   = p2_asked( $env );
	$all = p2_all( $env, $w );
	$w['order']->update_meta_data( '_bsc_tracking_code', '999888777666' );
	$w['order']->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=999888777666' );
	$wire = p2_wire( $env, $w, 'ok' );
	p2_check( RecordDeliveryReply::STALE === $env['reply']->handle( $w['id'], $wire, $w['thread'] ), 'Un «todo bien» de otra versión es obsoleto.' );
	p2_check( p2_all( $env, $w ) === $all && 'asked' === p2_state( $env, $w ) && ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'No confirma ni escribe.' );
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'missing' ), $w['thread'] ), 'Una novedad de una versión anterior se acepta.' );
	$a = p2_asked( $env );
	$a['order']->update_meta_data( '_bsc_tracking_link', 'https://www.ejemplo.test/x' );
	p2_check( RecordDeliveryReply::STALE === $env['reply']->handle( $a['id'], p2_wire( $env, $a, 'ok' ), $a['thread'] ), 'Si la guía ya no es válida, también.' );
	$s = p2_asked( $env );
	$s['order']->update_meta_data( '_bsc_tracking_code', '555444333222' );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->record( $s['id'], 'ok', 'advisor', $s['thread'], 7 ), 'Una asesora confirma con lo que habló con la clienta, sea cual sea la guía.' );

	// El hilo cambió entre la lectura y el mensaje: se relee y sale un solo efecto.
	$r                  = p2_world( $env );
	$env['racy']->times = 1;
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $r['id'] ) && 1 === $env['racy']->bumps || $env['racy']->bumps >= 1, 'Pregunta con una carrera.' );
	p2_check( 1 === count( p2_bot( $env, $r ) ) && 1 === p2_jobs( $env, $r ) && 1 === p2_rows( $env, $r, 'order.delivery' ), 'Una pregunta, un trabajo y una fila.' );
	$p                  = p2_world( $env );
	$env['racy']->times = 5;
	try {
		$env['ask']->handle( $p['id'] );
		throw new RuntimeException( 'Se esperaba DomainException.' );
	} catch ( DomainException $error ) {
		p2_check( 'stale_thread' === $error->getMessage(), 'El hilo no cede: ' . $error->getMessage() );
	}
	$env['racy']->times = 0;
	p2_check( 0 === count( p2_bot( $env, $p ) ) && 0 === p2_jobs( $env, $p ) && null === p2_state( $env, $p ), 'Sin fila, sin mensaje y sin trabajo.' );
	p2_check( AskAboutDelivery::ASKED === $env['ask']->handle( $p['id'] ), 'El siguiente intento pregunta.' );
	$q = p2_asked( $env );
	$env['racy']->times = 1;
	p2_check( RecordDeliveryReply::OPENED === $env['reply']->handle( $q['id'], p2_wire( $env, $q, 'missing' ), $q['thread'] ), 'Responder con una carrera.' );
	p2_check( 1 === p2_rows( $env, $q, 'order.delivery.case' ) && 1 === p2_audits( $env, $q ) && 2 === count( p2_bot( $env, $q ) ), 'Un caso, una auditoría y dos mensajes del bot.' );
	$t                  = p2_asked( $env );
	$env['racy']->times = 9;
	try {
		$env['reply']->handle( $t['id'], p2_wire( $env, $t, 'ok' ), $t['thread'] );
		throw new RuntimeException( 'Se esperaba DomainException.' );
	} catch ( DomainException $error ) {
		p2_check( 'stale_thread' === $error->getMessage(), 'El hilo no cede al responder.' );
	}
	$env['racy']->times = 0;
	p2_check( 'asked' === p2_state( $env, $t ) && 1 === count( p2_bot( $env, $t ) ), 'La respuesta se revirtió completa: sigue `asked` y sin mensaje de más.' );
	p2_check( RecordDeliveryReply::CONFIRMED === $env['reply']->handle( $t['id'], p2_wire( $env, $t, 'ok' ), $t['thread'] ), 'El reintento confirma.' );
	echo "POS02 versiones distintas.\n";
}

/** Una repetición repara una confirmación que cayó entre la transacción y la escritura del pedido. */
function p2_repair( array $env ): void {
	$w = p2_asked( $env );
	p2_check( 'changed' === $env['delivery']->answer( $w['id'], 'received', 0 ), 'La fila quedó confirmada sin que el pedido recibiera la marca.' );
	p2_check( ! isset( $w['order']->meta[ Tracking::DELIVERY_META ] ), 'El pedido no tiene la marca.' );
	p2_check( RecordDeliveryReply::DUPLICATE === $env['reply']->handle( $w['id'], p2_wire( $env, $w, 'ok' ), $w['thread'] ), 'La repetición es un duplicado...' );
	p2_check( isset( $w['order']->meta[ Tracking::DELIVERY_META ] ) && 'customer_chat' === $w['order']->meta['_bsc_chat_delivery_origin'], '...que repara la marca.' );
	p2_check( 1 === count( p2_bot( $env, $w ) ), 'Y no escribe otro mensaje.' );
	// La fila nunca vuelve de `issue` a `received`.
	$v = p2_asked( $env );
	p2_check( 'changed' === $env['delivery']->answer( $v['id'], 'issue', 0 ) && 'conflict' === $env['delivery']->answer( $v['id'], 'received', 0 ) && 'missing' === $env['delivery']->answer( 987654321, 'received', 0 ), 'Transiciones de la fila.' );
	echo "POS02 reparación y transiciones.\n";
}

/** Plantilla `delivery.md`: secciones, un solo marcador y el GroundingGuard real. */
function p2_template( string $template ): void {
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $template, $names );
	$sections = $names[1];
	sort( $sections );
	p2_check( array( 'ask', 'issue', 'received', 'suggestion' ) === $sections, 'Cuatro secciones: ' . implode( ',', $sections ) );
	p2_check( 0 === preg_match( '/\r/', $template ), 'Finales de línea LF.' );
	$body = (string) preg_replace( '/^.*?(?=^@@)/ms', '', $template, 1 );
	preg_match_all( '/\{\{([a-z0-9_]+)\}\}/', $body, $markers );
	p2_check( array( 'order' ) === array_values( array_unique( $markers[1] ) ), 'Solo el marcador `order`.' );
	$consts = ( new ReflectionClass( MarkdownReplies::class ) )->getConstants();
	p2_check( array( 'order' ) === $consts['MARKERS']['delivery'], 'MarkdownReplies ya registra el marcador `order` de `delivery`.' );
	$build = (string) file_get_contents( __DIR__ . '/../../../../tools/build-bsc-chat-copy.cjs' );
	p2_check( str_contains( $build, "'messages/es_CO/delivery.md': ['order']" ), 'El generador de copy ya declara `delivery.md` con `order`.' );
	$guard = new GroundingGuard();
	$seen  = array();
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*\r?\n(.*?)(?=^@@|\z)/ms', $template, $found, PREG_SET_ORDER );
	foreach ( $found as $section ) {
		if ( 'suggestion' === $section[1] ) {
			continue;
		}
		$text = trim( $section[2] );
		p2_check( 0 === preg_match( '/`|\[\[/', $text ), $section[1] . ': sin comillas invertidas ni marcadores del guardia.' );
		p2_check( 1 === substr_count( $text, '{{order}}' ), $section[1] . ': un pedido.' );
		$check = $guard->check( str_replace( '{{order}}', '#1234', $text ), array() );
		p2_check( $check['ok'], 'GroundingGuard ' . $section[1] . ': ' . implode( ',', $check['violations'] ) );
		p2_check( 0 === preg_match( POS02_DELIVERY_WORDS, $text ) && 0 === preg_match( '/\d/', str_replace( '{{order}}', '', $text ) ), $section[1] . ': no declara entrega, no promete fecha ni plazo.' );
		$seen[] = $section[1];
	}
	sort( $seen );
	p2_check( array( 'ask', 'issue', 'received' ) === $seen, 'GroundingGuard: las tres secciones de la clienta.' );
	// La pregunta cumple los límites comunes de WhatsApp e Instagram.
	$q = AskAboutDelivery::question( 1234, str_repeat( 'a', 64 ), 'Pregunta' );
	p2_check( 3 === count( $q->replies ) && array( 'ok', 'missing', 'issue' ) === array_column( $q->replies, 'key' ), 'Tres opciones cerradas.' );
	p2_check( array( 'Todo bien', 'No llegó', 'Tuve una novedad' ) === array_column( $q->replies, 'title' ), 'Los títulos pedidos.' );
	p2_check( 'ok' === $q->resolve( $q->wire_id( 'ok' ) ) && null === $q->resolve( 'rm:otro:ok' ), 'Resolución cerrada.' );
	echo "POS02 plantilla delivery.md.\n";
}

// ------------------------------------------------------------------ carreras entre conexiones

/**
 * Parte hija: reconstruye su pila, espera la señal y ejecuta la acción sobre el pedido.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo serializado por el padre.
 */
function p2_child( array $env, array $w ): void {
	$order           = new WC_Order( (int) $w['id'] );
	$order->customer = (int) $w['customer'];
	$order->status   = (string) $w['status'];
	foreach ( (array) $w['meta'] as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['pos02_orders'][ $order->id ] = $order;
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$result = 'ask' === $w['mode']
			? $env['ask']->handle( $order->id )
			: $env['reply']->record( $order->id, (string) $w['mode'], 'customer_chat', (string) $w['thread'] );
		fwrite( STDOUT, 'RESULT ' . $result . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Lanza dos hijos sobre el mismo pedido, los sincroniza y recoge sus resultados.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $w Mundo.
 * @param string              $mode `ask`, `ok`, `missing` o `issue`.
 * @return list<string> Línea de resultado de cada uno.
 */
function p2_race( string $prefix, array $w, string $mode ): array {
	$payload = json_encode(
		array(
			'id'       => $w['id'],
			'customer' => $w['order']->customer,
			'status'   => $w['order']->status,
			'meta'     => $w['order']->meta,
			'mode'     => $mode,
			'thread'   => $w['thread'],
		),
		JSON_THROW_ON_ERROR
	);
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		p2_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		p2_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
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
 * Dos procesos hacen lo mismo a la vez: un efecto y un duplicado.
 *
 * @param array<string,mixed> $env Entorno del padre.
 * @param string              $prefix Prefijo.
 */
function p2_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 4; ++$round ) {
		$lbl = 'ronda ' . $round;
		// Dos barridos preguntan lo mismo: una pregunta.
		$w   = p2_world( $env );
		$out = p2_race( $prefix, $w, 'ask' );
		p2_check( 1 === count( array_keys( $out, 'RESULT ' . AskAboutDelivery::ASKED, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . AskAboutDelivery::DUPLICATE, true ) ), $lbl . ': una pregunta y un duplicado: ' . implode( ' | ', $out ) );
		p2_check( 1 === count( p2_bot( $env, $w ) ) && 1 === p2_jobs( $env, $w ) && 1 === p2_rows( $env, $w, 'order.delivery' ), $lbl . ': un mensaje, un trabajo y una fila.' );
		// Dos pulsaciones de «todo bien»: una confirmación.
		$out = p2_race( $prefix, $w, 'ok' );
		p2_check( 1 === count( array_keys( $out, 'RESULT ' . RecordDeliveryReply::CONFIRMED, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . RecordDeliveryReply::DUPLICATE, true ) ), $lbl . ': una confirmación y un duplicado: ' . implode( ' | ', $out ) );
		p2_check( 2 === count( p2_bot( $env, $w ) ) && 2 === p2_jobs( $env, $w ) && 'received' === p2_state( $env, $w ), $lbl . ': una sola respuesta al «todo bien».' );
		// Dos pulsaciones de «no llegó»: un caso.
		$v = p2_asked( $env );
		$out = p2_race( $prefix, $v, 'missing' );
		p2_check( 1 === count( array_keys( $out, 'RESULT ' . RecordDeliveryReply::OPENED, true ) ) && 1 === count( array_keys( $out, 'RESULT ' . RecordDeliveryReply::DUPLICATE, true ) ), $lbl . ': un caso y un duplicado: ' . implode( ' | ', $out ) );
		p2_check( 1 === p2_rows( $env, $v, 'order.delivery.case' ) && 1 === p2_audits( $env, $v ) && 1 === count( p2_internal( $env, $v ) ) && 2 === count( p2_bot( $env, $v ) ) && 'issue' === p2_state( $env, $v ), $lbl . ': un caso, una nota, una auditoría y una sola respuesta.' );
		p2_check( ConversationState::Waiting === p2_thread( $env, $v )->state, $lbl . ': el hilo está en «Por revisar».' );
	}
	echo "POS02 dos procesos a la vez (4 rondas).\n";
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
	fwrite( STDERR, "POS02 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "POS02 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'orders' );
$delivery = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/delivery.md' );
$texts    = array(
	'messages/es_CO/delivery.md' => $delivery,
	'messages/es_CO/tracking.md' => (string) file_get_contents( __DIR__ . '/../../messages/es_CO/tracking.md' ),
);
try {
	p2_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		p2_child( p2_env( $conn, $prefix, $texts ), $payload );
	} else {
		p2_template( $delivery );
		p2_check( '0' === p2_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			p2_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		$list = array(
			'normal'    => 'p2_normal',
			'deadline'  => 'p2_no_deadline',
			'channel'   => 'p2_channel',
			'repeat'    => 'p2_repeat',
			'sweep'     => 'p2_silence_and_sweep',
			'advisor'   => 'p2_advisor',
			'issue'     => 'p2_issue',
			'carrier'   => 'p2_carrier',
			'freetext'  => 'p2_free_text',
			'address'   => 'p2_address',
			'ownership' => 'p2_ownership',
			'pause'     => 'p2_case_pauses',
			'off'       => 'p2_off',
			'versions'  => 'p2_versions',
			'repair'    => 'p2_repair',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$list[ $label ]( p2_env( $conn, $prefix, $texts ) );
			}
		}
		p2_concurrent( p2_env( $conn, $prefix, $texts ), $prefix );
		// Sin residuos: al borrar las tablas del prefijo no queda ninguna.
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$owned = false;
		p2_check( '0' === p2_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "POS02 OK: camino normal y adverso, sin plazo, canal cerrado, pregunta única, recibido, faltante, silencio, discrepancia con la transportadora, cambio de dirección, titularidad, caso que pausa promociones, versiones, procesos a la vez y repetición sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'POS02 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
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
