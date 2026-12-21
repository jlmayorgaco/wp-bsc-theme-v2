<?php
/**
 * CAN05: recuperar mensajes, acuses y borradores al reconectar.
 *
 * Camino del servidor con dobles en memoria: `InboxController` (ruta GET /threads/{id}/messages?sync=) → `SyncConversation` →
 * `InboxQueries::history`. Comprueba cursor opaco por equipo, persona e hilo, solape de acuses, instantánea ante cursor ajeno o vencido,
 * hueco declarado, notas privadas fuera, permiso retirado y validación de la consulta. La parte del navegador (borradores, clave de
 * idempotencia, indicador) la cubre tests/e2e/smoke/bsc-chat-can05.spec.js.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\SyncConversation;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Http\InboxController;
use BSC\Chat\Http\Routes;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/**
 * @param bool   $ok Condición.
 * @param string $label Caso.
 * @throws RuntimeException Si falla.
 */
function can05_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
}

/**
 * @param callable $operation Operación.
 * @param string   $type Excepción esperada.
 */
function can05_reject( callable $operation, string $type ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		can05_check( $error instanceof $type, 'exception_type:' . get_class( $error ) );
		return;
	}
	throw new RuntimeException( 'expected_rejection' );
}

$now      = new DateTimeImmutable( '2026-01-01T00:00:00Z' );
$visible  = true;
$store    = array(); // Mensajes del hilo «a»: secuencia => renglón.
$append   = static function ( int $sequence, string $author, string $kind, string $body, Delivery $delivery ) use ( &$store ): void {
	$store[ $sequence ] = array(
		'id'      => 'm' . $sequence,
		'message' => new Message( $sequence, $author, $kind, $body, $delivery, 'agent' === $author ? 7 : null ),
		'at'      => '2026-01-01T00:00:00Z',
	);
};
for ( $n = 1; $n <= 60; ++$n ) {
	$append( $n, 0 === $n % 2 ? 'agent' : 'customer', 'text', 'Mensaje ' . $n, 0 === $n % 2 ? Delivery::Sent : Delivery::Received );
}
$append( 61, 'agent', 'note', 'nota privada', Delivery::Internal );
$append( 62, 'system', 'event', 'aviso interno', Delivery::Internal );

$thread_row = static function ( string $id, int $team ) use ( $now ): array {
	return array(
		'thread'        => new Conversation( $id, 'identity', $team, ConversationState::Human, 7, 1, 1, 62 ),
		'channel'       => 'whatsapp',
		'display_name'  => $id,
		'preview'       => new Message( 1, 'customer', 'text', 'Hola', Delivery::Received ),
		'last_at'       => '2026-01-01T00:00:00Z',
		'verified'      => true,
		'unread'        => 0,
		'read_sequence' => 0,
	);
};
$queries = new InboxQueries(
	static function ( int $team, int $actor, ?string $id = null ) use ( &$visible, $thread_row ): array {
		return $visible ? array( $thread_row( 'a', 1 ), $thread_row( 'b', 1 ), $thread_row( 'foreign', 2 ) ) : array();
	},
	static function ( int $team, string $id, ?int $before, int $limit, bool $notes ) use ( &$store ): array {
		$rows = array_values( array_filter( $store, static fn( array $row ): bool => ( $notes ? $row['message']->is_note() : ! $row['message']->is_internal() ) && ( null === $before || $row['message']->sequence_no < $before ) ) );
		usort( $rows, static fn( array $x, array $y ): int => $y['message']->sequence_no <=> $x['message']->sequence_no );
		return array_slice( $rows, 0, $limit );
	},
	static fn( int $team, int $after, int $limit ): array => array(),
	static fn( int $team ): array => array(),
	str_repeat( 'k', 32 )
);
$key  = str_repeat( 's', 40 );
// Registro de cambios de entrega en memoria: [id, secuencia]. Mismo contrato que MessageDeliveryStore::delivery_changes.
$log        = array();
$log_limit  = 100;
$deliveries = static function ( int $team, string $thread, ?int $after ) use ( &$log, &$log_limit ): array {
	$head = $log ? max( array_column( $log, 0 ) ) : 0;
	if ( null === $after || $after >= $head ) {
		return array( 'head' => max( $head, (int) $after ), 'sequences' => array(), 'truncated' => false );
	}
	$seqs = array_values( array_unique( array_map( static fn( array $e ): int => $e[1], array_filter( $log, static fn( array $e ): bool => $e[0] > $after && $e[0] <= $head ) ) ) );
	rsort( $seqs );
	return array( 'head' => $head, 'sequences' => array_slice( $seqs, 0, $log_limit ), 'truncated' => count( $seqs ) > $log_limit );
};
$sync = new SyncConversation( $queries, $key, $deliveries );
$ana  = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_notes' ) );
$luis = new Actor( 8, 1, array( 'bsc_chat_read', 'bsc_chat_assign' ) );
$ajena = new Actor( 9, 2, array( 'bsc_chat_read' ) );
$sequences = static fn( array $page ): array => array_map( static fn( array $item ): int => $item['sequence'], $page['items'] );

// 1. Sin cursor: instantánea de lo más reciente, ascendente, sin notas ni avisos, con cursor y camino a lo anterior.
$first = $sync->handle( $ana, 'a', null );
can05_check( true === $first['snapshot'] && ! isset( $first['gap'] ), 'snapshot_without_gap' );
can05_check( 50 === count( $first['items'] ) && 11 === $first['items'][0]['sequence'] && 60 === end( $first['items'] )['sequence'], 'snapshot_tail' );
can05_check( '11' === $first['next_cursor'], 'snapshot_older_pager' );
can05_check( array() === array_filter( $first['items'], static fn( array $item ): bool => in_array( $item['kind'], array( 'note', 'event' ), true ) ), 'no_private_notes' );
can05_check( 1 === preg_match( '/^60\.0\.[0-9a-f]{64}$/', $first['cursor'] ), 'cursor_shape' );

// 2. Sin cambios: solo el solape, sin duplicados, sin snapshot.
$same = $sync->handle( $ana, 'a', $first['cursor'] );
can05_check( false === $same['snapshot'] && array() === array_diff( $sequences( $same ), range( 41, 60 ) ) && 20 === count( $same['items'] ) && $same['cursor'] === $first['cursor'], 'steady_overlap' );

// 3. Mensajes nuevos y acuse tardío: llegan una sola vez y el estado de lo ya mostrado se actualiza.
$store[59]['message'] = new Message( 59, 'customer', 'text', 'Mensaje 59', Delivery::Received );
$store[58]['message'] = new Message( 58, 'agent', 'text', 'Mensaje 58', Delivery::Read, 7 );
$append( 63, 'customer', 'text', 'Mensaje nuevo 63', Delivery::Received );
$append( 64, 'agent', 'text', 'Respuesta 64', Delivery::Delivered );
$next = $sync->handle( $ana, 'a', $first['cursor'] );
$seq  = $sequences( $next );
can05_check( $seq === array_merge( range( 41, 60 ), array( 63, 64 ) ), 'incremental_ordered_unique' );
$by = array_column( $next['items'], null, 'sequence' );
can05_check( 'read' === $by[58]['delivery'] && 64 === max( $seq ) && 64 === $next['items'][ count( $next['items'] ) - 1 ]['sequence'], 'ack_refreshed' );
can05_check( str_starts_with( $next['cursor'], '64.' ) && false === $next['snapshot'], 'cursor_advances' );

// 3b. CAN05 (revisión): un acuse de un mensaje MUY antiguo (más de 20 secuencias bajo el cursor, con notas y avisos entre medias)
// llega aunque el solape no lo alcance, porque viaja por el registro de cambios.
$before_ack = $sync->handle( $ana, 'a', null );
$store[5]['message'] = new Message( 5, 'customer', 'text', 'Mensaje 5', Delivery::Received );
$store[4]['message'] = new Message( 4, 'agent', 'text', 'Mensaje 4', Delivery::Sent, 7 );
$page_old = $sync->handle( $ana, 'a', $before_ack['cursor'] );
can05_check( ! in_array( 4, $sequences( $page_old ), true ), 'no_change_no_old_message' );
$store[4]['message'] = new Message( 4, 'agent', 'text', 'Mensaje 4', Delivery::Read, 7 );
$log[]    = array( 1, 4 );
$page_old = $sync->handle( $ana, 'a', $before_ack['cursor'] );
$by_old   = array_column( $page_old['items'], null, 'sequence' );
can05_check( isset( $by_old[4] ) && 'read' === $by_old[4]['delivery'] && false === $page_old['snapshot'], 'old_ack_recovered' );
can05_check( $sequences( $page_old ) === array_merge( array( 4 ), range( 45, 60 ), array( 63, 64 ) ), 'old_ack_ordered_unique' );
$again = $sync->handle( $ana, 'a', $page_old['cursor'] );
can05_check( ! in_array( 4, $sequences( $again ), true ), 'old_ack_only_once' );
// Un cambio sobre una nota o un aviso interno (secuencia oculta) no abre nada.
$log[]   = array( 2, 61 );
$hidden  = $sync->handle( $ana, 'a', $again['cursor'] );
can05_check( ! in_array( 61, $sequences( $hidden ), true ) && ! in_array( 62, $sequences( $hidden ), true ), 'hidden_change_ignored' );
// Demasiados cambios para enviarlos: no se promete lo que no cabe; instantánea con hueco.
$log_limit = 1;
$log[]     = array( 3, 3 );
$log[]     = array( 4, 2 );
$many      = $sync->handle( $ana, 'a', $hidden['cursor'] );
can05_check( true === $many['snapshot'] && true === $many['gap'], 'too_many_changes_is_gap' );
$log_limit = 100;
$log       = array();

// 4. Cursor ajeno (otra persona, otro hilo, otro equipo) o alterado: instantánea, nunca error ni datos de otro ámbito.
foreach ( array( 'otra persona' => array( $luis, 'a' ), 'otro hilo' => array( $ana, 'b' ) ) as $label => $case ) {
	$page = $sync->handle( $case[0], $case[1], $first['cursor'] );
	can05_check( true === $page['snapshot'] && 50 === count( $page['items'] ) && true === $page['gap'], 'foreign_cursor_' . $label );
}
$tampered = '999.' . substr( $first['cursor'], 3 );
can05_check( true === $sync->handle( $ana, 'a', $tampered )['snapshot'], 'tampered_cursor' );
can05_check( true === $sync->handle( $ana, 'a', 'basura' )['snapshot'], 'garbage_cursor' );
can05_reject( static fn() => $sync->handle( $ajena, 'a', $first['cursor'] ), DomainException::class );

// 5. Cursor vencido (más de 200 secuencias detrás): instantánea con hueco declarado y camino a lo anterior.
for ( $n = 65; $n <= 400; ++$n ) {
	$append( $n, 'customer', 'text', 'Mensaje ' . $n, Delivery::Received );
}
$old = $sync->handle( $ana, 'a', $first['cursor'] );
can05_check( true === $old['snapshot'] && true === $old['gap'], 'expired_gap' );
can05_check( 200 === count( $old['items'] ) && 201 === $old['items'][0]['sequence'] && 400 === end( $old['items'] )['sequence'] && '201' === $old['next_cursor'], 'expired_tail_and_pager' );
// Con distancia moderada (dentro del presupuesto) se une sin hueco.
$mid = $sync->handle( $ana, 'a', $next['cursor'] );
can05_check( true === $mid['snapshot'] && true === $mid['gap'], 'beyond_budget_is_gap' );
$recent = $sync->handle( $ana, 'a', $old['cursor'] );
can05_check( false === $recent['snapshot'] && ! isset( $recent['gap'] ), 'resumes_after_snapshot' );

// 6. Permiso retirado durante la recuperación: la lectura falla con el error de siempre y no devuelve nada.
$visible = false;
can05_reject( static fn() => $sync->handle( $ana, 'a', $first['cursor'] ), DomainException::class );
$visible = true;

// 7. Sin permiso de lectura no hay recuperación.
can05_reject( static fn() => $sync->handle( new Actor( 10, 1, array( 'bsc_chat_notes' ) ), 'a', null ), DomainException::class );

// 8. Ruta: `sync` es un parámetro válido solo de la lectura de mensajes y solo con caracteres de un cursor.
can05_check( Routes::valid_query( 'Inbox_history', array( 'limit' => '50', 'sync' => $first['cursor'] ) ), 'query_sync_ok' );
can05_check( Routes::valid_query( 'Inbox_history', array( 'sync' => 'start' ) ), 'query_sync_start' );
can05_check( ! Routes::valid_query( 'Inbox_history', array( 'sync' => "x'; DROP" ) ), 'query_sync_chars' );
can05_check( ! Routes::valid_query( 'Inbox_history', array( 'sync' => str_repeat( 'a', 201 ) ) ), 'query_sync_long' );
can05_check( ! Routes::valid_query( 'Inbox_history', array( 'sync' => array( 'a' ) ) ), 'query_sync_array' );
can05_check( ! Routes::valid_query( 'Notes_list', array( 'sync' => 'start' ) ), 'query_sync_notes_rejected' );

// 9. La proyección pública conserva el cursor y las marcas, y nada más.
$public = InboxController::project( $old + array( 'secreto' => 'x' ) );
can05_check( isset( $public['cursor'], $public['snapshot'], $public['gap'], $public['next_cursor'] ) && ! isset( $public['secreto'] ), 'projection' );
can05_check( array_keys( $public['items'][0] ) === array_values( array_intersect( array_keys( $public['items'][0] ), array( 'id', 'thread_id', 'sequence', 'author', 'kind', 'body', 'delivery', 'at' ) ) ), 'item_fields' );

// 10. SQL real de MessageDeliveryStore::delivery_changes sobre MySQL desechable (esquema real; sin descifrar nada).
if ( '1' === getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) && extension_loaded( 'mysqli' ) ) {
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	final class Can05Db {
		public string $last_error = '';
		public string $options;
		public string $charset    = 'utf8mb4';
		public string $collate    = 'utf8mb4_unicode_ci';
		public function __construct( public mysqli $connection, public string $prefix ) {
			$this->options = $prefix . 'options';
		}
		public function suppress_errors( bool $value = true ): bool {
			return false;
		}
		public function prepare( string $sql, string|int ...$args ): string {
			$i = 0;
			return preg_replace_callback( '/%[sd]/', function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			}, $sql ) ?? '';
		}
		public function query( string $sql ): int|bool {
			$r                = $this->connection->query( $sql );
			$this->last_error = $this->connection->error;
			return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
		}
		public function get_results( string $sql, string $format = ARRAY_A ): array {
			$r                = $this->connection->query( $sql );
			$this->last_error = $this->connection->error;
			return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
		}
		public function get_row( string $sql, string $format = ARRAY_A ): ?array {
			return $this->get_results( $sql )[0] ?? null;
		}
		public function get_var( string $sql ): ?string {
			$row = $this->get_row( $sql );
			return null === $row ? null : (string) reset( $row );
		}
	}
	class_alias( Can05Db::class, 'wpdb' );
	mysqli_report( MYSQLI_REPORT_OFF );
	preg_match( '/:(\d+)$/', (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ), $port );
	$link = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (int) ( $port[1] ?? 0 ) );
	can05_check( $link instanceof mysqli, 'db_connect' );
	$link->set_charset( 'utf8mb4' );
	$p  = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db = new Can05Db( $link, $p );
	$sq = static function ( string $sql ) use ( $link ): void {
		can05_check( true === $link->query( $sql ), 'db_sql:' . substr( $link->error, 0, 100 ) );
	};
	$sq( "CREATE TABLE {$p}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	( new \BSC\Chat\Infrastructure\Db\Schema( $db ) )->migrate();
	$t1 = '00000001-0000-4000-8000-000000000001';
	$t2 = '00000002-0000-4000-8000-000000000002';
	$ts = '2026-01-01 00:00:00.000000';
	foreach ( array( $t1, $t2 ) as $n => $t ) {
		$id = '0000000' . ( $n + 5 ) . '-1111-4000-8000-000000000009';
		$sq( "INSERT INTO {$p}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$id}','whatsapp',UNHEX('00'),UNHEX('0" . ( $n + 1 ) . "'),'x',NULL,NULL,'{$ts}')" );
		$sq( "INSERT INTO {$p}bsc_chat_threads (id,identity_id,team_id,state,owner_id,version,generation,sequence_no,reason,waiting_since,last_inbound_at,last_activity_at,resolved_at) VALUES ('{$t}','{$id}',1,'human',7,1,1,80,NULL,NULL,NULL,'{$ts}',NULL)" );
		foreach ( array( 3, 70 ) as $seq ) {
			$sq( "INSERT INTO {$p}bsc_chat_messages (id,thread_id,sequence_no,author,actor_id,kind,body_cipher,delivery,created_at) VALUES ('0000000" . ( $n + 1 ) . '-2222-4000-8000-0000000000' . sprintf( '%02d', $seq ) . "','{$t}',{$seq},'agent',7,'text','x','accepted','{$ts}')" );
		}
	}
	$m3 = '00000001-2222-4000-8000-000000000003';
	$m70 = '00000001-2222-4000-8000-000000000070';
	$other = '00000002-2222-4000-8000-000000000003';
	$change = static function ( int $team, string $thread, string $entity, string $ref ) use ( $sq, $p, $ts ): void {
		$sq( "INSERT INTO {$p}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,actor_id,reason,recorded_at) VALUES ({$team},'{$thread}','{$entity}','{$ref}',1,NULL,NULL,'{$ts}')" );
	};
	$change( 1, $t1, 'delivery', $m3 ); // 1
	$change( 1, $t1, 'message', $m70 ); // 2: no es de entrega.
	$change( 1, $t2, 'delivery', $other ); // 3: otro hilo.
	$change( 1, $t1, 'delivery', $m70 ); // 4
	$change( 1, $t1, 'delivery', $m3 ); // 5: repetido, cuenta una vez.
	$store_ref = new ReflectionClass( \BSC\Chat\Infrastructure\Db\MessageDeliveryStore::class );
	$real      = $store_ref->newInstanceWithoutConstructor();
	$store_ref->getProperty( 'db' )->setValue( $real, $db );
	$store_ref->getProperty( 'prefix' )->setValue( $real, $p . 'bsc_chat_' );
	$all = $real->delivery_changes( 1, $t1, 0 );
	can05_check( 5 === $all['head'] && array( 70, 3 ) === $all['sequences'] && false === $all['truncated'], 'sql_changes_since_zero' );
	$part = $real->delivery_changes( 1, $t1, 1 );
	can05_check( array( 70, 3 ) === $part['sequences'], 'sql_changes_after_one' );
	$late = $real->delivery_changes( 1, $t1, 4 );
	can05_check( array( 3 ) === $late['sequences'] && 5 === $late['head'], 'sql_changes_after_four' );
	$none = $real->delivery_changes( 1, $t1, 5 );
	can05_check( array() === $none['sequences'] && 5 === $none['head'], 'sql_no_changes' );
	can05_check( 5 === $real->delivery_changes( 1, $t1, null )['head'] && array() === $real->delivery_changes( 1, $t1, null )['sequences'], 'sql_head_only' );
	can05_check( true === $real->delivery_changes( 1, $t1, 0, 1 )['truncated'], 'sql_truncated' );
	can05_check( array() === $real->delivery_changes( 2, $t1, 0 )['sequences'], 'sql_other_team_sees_nothing' );
	can05_reject( static fn() => $real->delivery_changes( 1, "x' OR 1=1", 0 ), InvalidArgumentException::class );
}

echo "CAN05 OK\n";
