<?php
/**
 * Lista de espera y recordatorio de asistencia del taller (TAL03).
 *
 * Carga el código REAL de `plugins/talleres` (`store.php`: cupos, horarios y disponibilidad; `mail.php`: el correo de 24 horas y
 * la lista de aviso) y el `BSC_DB_Lock` real sobre la base desechable, más el adaptador real `WorkshopCatalog`. Son dobles solo
 * WordPress (publicaciones, metadatos, el envío del correo) y el pedido de tienda. La agenda usa el `ScheduleFollowup` y el
 * `ContactPolicy` reales sobre una tabla. Las esperas, los trabajos y los estados de envío viven en tablas, así que los procesos
 * hijos de las carreras ven lo mismo que el padre. Datos sintéticos, sin red. Cada escenario crea su propio taller y su propia
 * persona: la lista corre directa e invertida y las tablas se borran al final.
 *
 * Con `TAL03_MUTANT_DIR` carga `NotifySeats.php` y `PlanReminder.php` de ese directorio (la prueba de mutantes de la evidencia).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Workshops\NotifySeats;
use BSC\Chat\Application\Workshops\PlanReminder;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Infrastructure\Store\WorkshopCatalog;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\WorkshopBookings;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
$root   = dirname( __DIR__, 2 );
$mutant = getenv( 'TAL03_MUTANT_DIR' );
spl_autoload_register(
	static function ( string $class ) use ( $root, $mutant ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			if ( is_string( $mutant ) && '' !== $mutant && in_array( $class, array( NotifySeats::class, PlanReminder::class ), true ) ) {
				$copy = $mutant . '/' . substr( $class, (int) strrpos( $class, '\\' ) + 1 ) . '.php';
				if ( is_file( $copy ) ) {
					require_once $copy;
					return;
				}
			}
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/src/Ports/Clock.php';
require_once $root . '/tests/Fakes/FixedClock.php';

// ------------------------------------------------------------------ dobles de WordPress

/** Error de WordPress. */
class WP_Error {
	/** @param string $code Código. @param string $message Mensaje. */
	public function __construct( private string $code = '', private string $message = '' ) {}

	/** Código. */
	public function get_error_code(): string {
		return $this->code;
	}
}

/** @param mixed $value Valor. */
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}
/** @param mixed ...$args Argumentos. */
function wp_cache_delete( mixed ...$args ): bool {
	return true;
}
/** @param mixed ...$args Argumentos. */
function add_action( mixed ...$args ): bool {
	return true;
}
/** Entorno. */
function wp_get_environment_type(): string {
	return 'local';
}
/** @param mixed ...$args Argumentos. */
function wp_schedule_single_event( mixed ...$args ): bool {
	return true;
}
/** @param mixed ...$args Argumentos. */
function wp_next_scheduled( mixed ...$args ): bool {
	return true;
}
/**
 * Compone la plantilla de correo de Talleres sin enviarla.
 *
 * @param string              $file Archivo.
 * @param array<string,mixed> $vars Datos.
 */
function bsc_render_email_template( string $file, array $vars ): string {
	return 'correo';
}
/**
 * Doble del envío: deja constancia del correo que Talleres habría mandado.
 *
 * @param string              $to Destinatario.
 * @param string              $subject Asunto.
 * @param string              $file Plantilla.
 * @param array<string,mixed> $vars Datos.
 */
function bsc_send_email_from_template( string $to, string $subject, string $file, array $vars ): bool {
	$GLOBALS['t3_mail'][] = array( $to, (string) $vars['type'], (int) $vars['booking']->id );
	return true;
}

/** Superficie mínima de wpdb sobre una conexión real. */
final class Tal03Db {
	public string $last_error = '';
	public int $insert_id     = 0;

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

	/** @param mixed $value Valor. */
	private function lit( mixed $value ): string {
		return is_int( $value ) ? (string) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
	}

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. */
	public function insert( string $table, array $data ): int|false {
		$cols = implode( ',', array_map( static fn( string $c ): string => '`' . $c . '`', array_keys( $data ) ) );
		$vals = implode( ',', array_map( fn( mixed $v ): string => $this->lit( $v ), $data ) );
		$done = $this->query( "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals})" );
		if ( false === $done ) {
			return false;
		}
		$this->insert_id = (int) $this->connection->insert_id;
		return (int) $done;
	}

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. @param array<string,mixed> $where Condición. */
	public function update( string $table, array $data, array $where ): int|false {
		$set = implode( ',', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $data ), $data ) );
		$on  = implode( ' AND ', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $where ), $where ) );
		$r   = $this->query( "UPDATE `{$table}` SET {$set} WHERE {$on}" );
		return false === $r ? false : (int) $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<object|array<string,mixed>> */
	public function get_results( string $sql, string $format = OBJECT ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( ! $r instanceof mysqli_result ) {
			return array();
		}
		$rows = $r->fetch_all( MYSQLI_ASSOC );
		return OBJECT === $format ? array_map( static fn( array $row ): object => (object) $row, $rows ) : $rows;
	}

	/** @param string $sql Consulta. */
	public function get_row( string $sql ): ?object {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql, ARRAY_A ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql, ARRAY_A );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Tal03Db::class, 'wpdb' );

/** Tabla del doble. @param string $name Nombre lógico. */
function t3_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'tal03_' . $name;
}

/** Publicación de WordPress: solo lo que lee Talleres. */
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'bsc_workshop';
	public string $post_status = 'publish';
	public string $post_title = '';
	public string $post_password = '';
}

/** @param int $id Publicación. */
function get_post( int $id ): ?WP_Post {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, status FROM `' . t3_table( 'posts' ) . '` WHERE id = %d', $id ) );
	if ( null === $row ) {
		return null;
	}
	$post              = new WP_Post();
	$post->ID          = (int) $row->id;
	$post->post_status = (string) $row->status;
	$post->post_title  = (string) $row->title;
	return $post;
}
/** @param array<string,mixed> $args Argumentos. @return list<object> */
function get_posts( array $args ): array {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_col( 'SELECT id FROM `' . t3_table( 'posts' ) . '` ORDER BY id ASC' ) as $id ) {
		$post = get_post( (int) $id );
		if ( null !== $post && in_array( $post->post_status, (array) $args['post_status'], true ) ) {
			$out[] = $post;
		}
	}
	return $out;
}
/** @param int $id Publicación. @param string $key Clave. @param bool $single Uno. */
function get_post_meta( int $id, string $key, bool $single = false ): mixed {
	global $wpdb;
	if ( '_bsc_workshop_demo' === $key ) {
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT demo FROM `' . t3_table( 'posts' ) . '` WHERE id = %d', $id ) ) ? 1 : '';
	}
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM `' . t3_table( 'posts' ) . '` WHERE id = %d', $id ) );
	return null === $json ? '' : json_decode( $json, true );
}

// Talleres real: reglas de cupos y correo. Sus `add_action` son inertes.
require_once dirname( __DIR__, 4 ) . '/includes/class-bsc-db-lock.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/store.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/mail.php';

// ------------------------------------------------------------------ dobles del chat

/** Agenda sobre una tabla: la comparten el padre y los hijos. */
final class Tal03Store implements FollowupStore {
	/** @var array<string,mixed> Evidencia que se sobrescribe. */
	public array $facts = array();

	/** @param Tal03Db $db Base. */
	public function __construct( private Tal03Db $db ) {}

	/** @param callable $run Operación. */
	public function transaction( callable $run ): mixed {
		return $run();
	}

	/** @param array<string,mixed> $scope Ámbito. @param string $id Trabajo. */
	public function find( array $scope, string $id ): ?array {
		$json = $this->db->get_var( $this->db->prepare( 'SELECT json FROM `' . t3_table( 'jobs' ) . '` WHERE id = %s', $id ) );
		return null === $json ? null : json_decode( $json, true );
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $query Filtros. */
	public function jobs( array $scope, array $query ): array {
		return array( 'items' => array() );
	}

	/** @param array<string,mixed> $scope Ámbito. */
	public function rules( array $scope ): array {
		return array(
			'version'      => 1,
			'cart_enabled' => true,
		);
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $rules Reglas. */
	public function save_rules( array $scope, array $rules ): void {}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $job Trabajo. */
	public function save_job( array $scope, array $job ): void {
		$this->db->query( $this->db->prepare( 'REPLACE INTO `' . t3_table( 'jobs' ) . '` (id, command_key, json) VALUES (%s, %s, %s)', $job['id'], (string) $job['command_key'], (string) json_encode( $job ) ) );
	}

	/** @param array<string,mixed> $scope Ámbito. @param string $key Clave. */
	public function by_key( array $scope, string $key ): ?array {
		$json = $this->db->get_var( $this->db->prepare( 'SELECT json FROM `' . t3_table( 'jobs' ) . '` WHERE command_key = %s', $key ) );
		return null === $json ? null : json_decode( $json, true );
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $job Trabajo. */
	public function evidence( array $scope, array $job ): array {
		return $this->facts + array(
			'evidence_complete'  => true,
			'exclusions_checked' => true,
			'authorized'         => true,
			'consent_current'    => true,
			'withdrawn'          => false,
			'open_issue'         => false,
			'human_clear'        => true,
			'purchased'          => false,
			'stock_available'    => true,
			'contact_available'  => true,
			'channel_allowed'    => true,
			'template_allowed'   => true,
			'within_hours'       => true,
			'person_linked'      => true,
			'promotion_count_7d' => 0,
		);
	}
}

/** Evidencia de contacto configurable. */
final class Tal03Facts implements ContactFacts {
	/** @var array<string,mixed> */
	public array $answer = array(
		'authorized' => true,
		'withdrawn'  => false,
		'purchased'  => false,
		'issue_open' => false,
	);
	public bool $down = false;
	/** @var list<string> */
	public array $purposes = array();

	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		$this->purposes[] = $purpose;
		if ( $this->down ) {
			throw new RuntimeException( 'facts_down' );
		}
		return $this->answer;
	}
}

/** Pedido y reservas de Talleres leídos de tablas sintéticas, con la forma del puerto real. */
final class Tal03Books implements WorkshopBookings {
	/** @param Tal03Db $db Base. */
	public function __construct( private Tal03Db $db ) {}

	/** @param string $thread_id Hilo. @param int $team_id Equipo. @param int $workshop_id Taller. @param string $slot_key Horario. @param int $seats Personas. */
	public function add( string $thread_id, int $team_id, int $workshop_id, string $slot_key, int $seats ): string {
		throw new LogicException( 'unused' );
	}

	/** Términos. */
	public function terms_accepted(): bool {
		throw new LogicException( 'unused' );
	}

	/** Política. */
	public function policy(): string {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. */
	public function order( int $order_id ): ?array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM `' . t3_table( 'orders' ) . '` WHERE id = %d', $order_id ) );
		if ( null === $row ) {
			return null;
		}
		$lines = array();
		foreach ( json_decode( (string) $row->items, true ) as $line ) {
			$book     = $this->db->get_row( $this->db->prepare( 'SELECT status, hold_until FROM `' . bsc_workshops_table() . '` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s', $order_id, $line[0], $line[1] ) );
			$settings = bsc_workshops_settings( (int) $line[0] );
			$slot     = $settings['slots'][ $line[1] ] ?? array(
				'label' => '',
				'start' => 0,
			);
			$lines[]  = array(
				'workshop_id' => (int) $line[0],
				'slot_key'    => (string) $line[1],
				'seats'       => (int) $line[2],
				'title'       => (string) get_post( (int) $line[0] )?->post_title,
				'label'       => (string) $slot['label'],
				'start'       => (int) $slot['start'],
				'state'       => null === $book ? self::MISSING : (string) $book->status,
				'hold_until'  => null === $book ? 0 : (int) $book->hold_until,
			);
		}
		return array(
			'number'    => (string) $row->id,
			'paid'      => 1 === (int) $row->paid,
			'status'    => (string) $row->status,
			'thread_id' => (string) $row->thread,
			'team_id'   => (int) $row->team,
			'physical'  => (int) $row->physical,
			'lines'     => $lines,
		);
	}

	/** @param int $order_id Pedido. @param string $key Huella. */
	public function claim_notice( int $order_id, string $key ): bool {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. @param string $key Huella. */
	public function release_notice( int $order_id, string $key ): void {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. @param string $reason Motivo. */
	public function review( int $order_id, string $reason ): void {
		throw new LogicException( 'unused' );
	}
}

/**
 * Plantilla `workshop.md` con las reglas de `MarkdownReplies::render`. `MarkdownReplies` aún no la conoce (falta la entrada en
 * MARKERS y en el compilador): esta copia aplica el mismo contrato para probar el texto y los marcadores.
 */
final class Tal03Copy implements ReplyComposer {
	public const MARKERS = array( 'workshop', 'slot', 'seats', 'venue', 'url' );

	/** @param string $text Texto de la plantilla. */
	public function __construct( private string $text ) {}

	/** @param string $template Clave. @param array<string,string> $variables Valores. */
	public function render( string $template, array $variables = array() ): string {
		if ( 'workshop' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS, true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) || 1 !== preg_match( '//u', $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		$rest = preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $marker ) use ( $values ): string {
				if ( ! array_key_exists( $marker[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$this->text
		);
		if ( null === $rest || str_contains( $rest, '{{' ) || str_contains( $rest, '}}' ) ) {
			throw new InvalidArgumentException( 'invalid_placeholder' );
		}
		return trim( strtr( $this->text, $values ) );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function t3_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Ámbito verificado del canal. @return array{account:int,team:int,channel:string} */
function t3_scope(): array {
	return array(
		'account' => 1,
		'team'    => 5,
		'channel' => 'whatsapp',
	);
}

/** UUID v4 aleatorio. */
function t3_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Pila de la ficha sobre la conexión.
 *
 * @param string $text Texto de la plantilla.
 * @return array<string,mixed>
 */
function t3_stack( string $text ): array {
	global $wpdb;
	$clock  = new FixedClock( new DateTimeImmutable( '@' . time() ) );
	$store  = new Tal03Store( $wpdb );
	$facts  = new Tal03Facts();
	$agenda = new ScheduleFollowup( $store, $clock, new ContactPolicy() );
	$flags  = new ArrayObject(
		array(
			'enabled'  => true,
			'allows'   => true,
			'calendar' => '',
		)
	);
	$owners = new ArrayObject();
	$books  = new Tal03Books( $wpdb );
	$wish   = static function ( array $scope, string $id ) use ( $wpdb ): ?array {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT state, json FROM `' . t3_table( 'wishes' ) . '` WHERE id = %s', $id ) );
		if ( null === $row ) {
			return null;
		}
		$data           = json_decode( (string) $row->json, true );
		$data['status'] = (string) $row->state;
		return $data;
	};
	$common = array(
		'owner'   => static fn( string $thread ): ?int => $owners[ $thread ] ?? null,
		'subject' => static fn( int $user ): array => array(
			'person'  => hash( 'sha256', 'persona-' . $user ),
			'email'   => 'u' . $user . '@example.test',
			'user_id' => $user,
			'aliases' => array(),
		),
		'allows'  => static fn( string $channel, string $thread, int $team ): bool => true === $flags['allows'],
	);
	$seats  = new NotifySeats(
		$common + array(
			'wish'      => $wish,
			'save_wish' => static function ( array $scope, array $w ) use ( $wpdb ): bool {
				return false !== $wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t3_table( 'wishes' ) . '` (id, workshop, state, json) VALUES (%s, %d, %s, %s)', $w['id'], $w['workshop'], $w['status'], (string) json_encode( $w ) ) );
			},
			'move'      => static fn( array $scope, string $id, string $from, string $to ): bool => 1 === $wpdb->query( $wpdb->prepare( 'UPDATE `' . t3_table( 'wishes' ) . '` SET state = %s WHERE id = %s AND state = %s', $to, $id, $from ) ),
			'waiting'   => static fn( array $scope, int $workshop ): array => $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM `' . t3_table( 'wishes' ) . "` WHERE workshop = %d AND state = 'waiting' ORDER BY id", $workshop ) ),
			'title'     => static fn( int $workshop ): ?string => get_post( $workshop )?->post_title,
		),
		new WorkshopCatalog(),
		$store,
		$agenda,
		$facts,
		new Tal03Copy( $text ),
		$clock,
		static fn(): bool => true === $flags['enabled']
	);
	$remind = new PlanReminder(
		$common + array(
			'place'        => static function ( int $workshop, string $slot ): ?array {
				$post = get_post( $workshop );
				$conf = bsc_workshops_settings( $workshop );
				if ( null === $post || 'publish' !== $post->post_status || empty( $conf['slots'][ $slot ] ) ) {
					return null;
				}
				return array(
					'title' => $post->post_title,
					'label' => (string) $conf['slots'][ $slot ]['label'],
					'start' => (int) $conf['slots'][ $slot ]['start'],
					'venue' => (string) $conf['venue'],
				);
			},
			'mailed'       => static function ( int $order, int $workshop, string $slot, int $start ) use ( $wpdb ): bool {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT reminder_for, reminder_sent FROM `' . bsc_workshops_table() . '` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s', $order, $workshop, $slot ) );
				return null !== $row && (int) $row->reminder_for === $start && (int) $row->reminder_sent > 0;
			},
			'calendar'     => static fn( int $workshop, string $slot, int $start ): string => (string) $flags['calendar'],
			'job_ref'      => static fn( int $order, string $key ): ?string => $wpdb->get_var( $wpdb->prepare( 'SELECT job_id FROM `' . t3_table( 'refs' ) . '` WHERE order_id = %d AND k = %s', $order, $key ) ),
			'save_job_ref' => static fn( int $order, string $key, string $job ): bool => false !== $wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t3_table( 'refs' ) . '` (order_id, k, job_id) VALUES (%d, %s, %s)', $order, $key, $job ) ),
			'state'        => static fn( string $job ): ?string => $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM `' . t3_table( 'moves' ) . '` WHERE job_id = %s', $job ) ),
			'move'         => static function ( string $job, ?string $from, ?string $to ) use ( $wpdb ): bool {
				if ( null === $from ) {
					return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO `' . t3_table( 'moves' ) . '` (job_id, state) VALUES (%s, %s)', $job, (string) $to ) );
				}
				if ( null === $to ) {
					return 1 === $wpdb->query( $wpdb->prepare( 'DELETE FROM `' . t3_table( 'moves' ) . '` WHERE job_id = %s AND state = %s', $job, $from ) );
				}
				return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE `' . t3_table( 'moves' ) . '` SET state = %s WHERE job_id = %s AND state = %s', $to, $job, $from ) );
			},
		),
		$books,
		$store,
		$agenda,
		$facts,
		new Tal03Copy( $text ),
		$clock,
		static fn(): bool => true === $flags['enabled']
	);
	return array(
		'clock'  => $clock,
		'store'  => $store,
		'facts'  => $facts,
		'flags'  => $flags,
		'owners' => $owners,
		'seats'  => $seats,
		'remind' => $remind,
		'text'   => $text,
	);
}

/** @var int $t3_seq Contador de identificadores del padre. */
$t3_seq = 1000;

/**
 * Taller publicado con sus horarios.
 *
 * @param array<string,array{0:string,1:int,2:int}> $slots Horario => etiqueta, inicio, cupos.
 * @param string                                    $venue Sede.
 * @param string                                    $status Estado de la publicación.
 */
function t3_workshop( array $slots, string $venue = 'Sede Chapinero, Calle 53 #13-45', string $status = 'publish' ): int {
	global $wpdb, $t3_seq;
	$id   = ++$t3_seq;
	$conf = array(
		'price' => 69900,
		'venue' => $venue,
		'image' => 0,
		'slots' => array(),
	);
	foreach ( $slots as $key => $slot ) {
		$conf['slots'][ $key ] = array(
			'label'    => $slot[0],
			'start'    => $slot[1],
			'capacity' => $slot[2],
			'open'     => true,
		);
	}
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t3_table( 'posts' ) . '` (id, title, status, settings, demo) VALUES (%d, %s, %s, %s, 0)', $id, 'Taller de skincare ' . $id, $status, json_encode( $conf ) ) );
	return $id;
}

/**
 * Taller sin cupos libres para dos personas: un bloqueo de dos plazas que la prueba libera cuando quiere.
 *
 * @return array{0:int,1:int} Taller y fila del bloqueo.
 */
function t3_full(): array {
	$w = t3_workshop( array( 'sat' => array( T3_SAT, time() + 5 * 86400, 2 ) ) );
	return array( $w, t3_book( $w, 'sat', 2, 'confirmed' ) );
}

/** @param int $id Taller. @param array<string,mixed> $slot Cambios al horario `sat`. @param array<string,mixed> $top Cambios al taller. */
function t3_edit( int $id, array $slot = array(), array $top = array() ): void {
	global $wpdb;
	$conf                = bsc_workshops_settings( $id );
	$conf['slots']['sat'] = $slot + $conf['slots']['sat'];
	$conf                = $top + $conf;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t3_table( 'posts' ) . '` SET settings = %s WHERE id = %d', json_encode( $conf ), $id ) );
}

/** @param int $id Taller. @param string $status Estado de la publicación. */
function t3_publish( int $id, string $status ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t3_table( 'posts' ) . '` SET status = %s WHERE id = %d', $status, $id ) );
}

/**
 * Fila de reserva de Talleres.
 *
 * @param int    $workshop Taller.
 * @param string $slot Horario.
 * @param int    $seats Personas.
 * @param string $status `confirmed`, `pending` o `cancelled`.
 * @param int    $order Pedido (0 sin pedido).
 * @return int Identificador de la fila.
 */
function t3_book( int $workshop, string $slot, int $seats, string $status, int $order = 0 ): int {
	global $wpdb, $t3_seq;
	++$t3_seq;
	$wpdb->insert(
		bsc_workshops_table(),
		array(
			'workshop_id'       => $workshop,
			'order_id'          => $order,
			'hold_until'        => 0,
			'slot_key'          => $slot,
			'email_hash'        => hash( 'sha256', 'invitada-' . $t3_seq ),
			'name'              => 'Invitada',
			'email'             => 'invitada' . $t3_seq . '@example.test',
			'seats'             => $seats,
			'amount'            => 0,
			'status'            => $status,
			'created_at'        => time(),
			'receipt_sent'      => 1,
			'confirmation_sent' => 1,
			'reminder_for'      => 0,
			'reminder_sent'     => 0,
			'notice_sent'       => 0,
			'mail_due'          => 0,
			'force_reminder'    => 0,
		)
	);
	return $wpdb->insert_id;
}

/** @param int $row Fila. @param string $status Estado. */
function t3_set( int $row, string $status ): void {
	global $wpdb;
	$wpdb->update( bsc_workshops_table(), array( 'status' => $status ), array( 'id' => $row ) );
}

/**
 * Pedido sintético con sus cupos y, si se pide, productos físicos que no son de taller.
 *
 * @param string                                  $thread Hilo.
 * @param list<array{0:int,1:string,2:int}>       $lines Taller, horario, personas.
 * @param bool                                    $paid Pago acreditado.
 * @param int                                     $physical Productos físicos.
 */
function t3_order( string $thread, array $lines, bool $paid = true, int $physical = 0 ): int {
	global $wpdb, $t3_seq;
	$id = ++$t3_seq;
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t3_table( 'orders' ) . '` (id, thread, team, paid, status, items, physical) VALUES (%d, %s, 5, %d, %s, %s, %d)', $id, $thread, $paid ? 1 : 0, $paid ? 'processing' : 'pending', json_encode( $lines ), $physical ) );
	foreach ( $lines as $line ) {
		t3_book( $line[0], $line[1], $line[2], $paid ? 'confirmed' : 'pending', $id );
	}
	return $id;
}

/** Cuenta e hilo nuevos. @param array<string,mixed> $s Pila. @return array{0:int,1:string} */
function t3_person( array $s ): array {
	global $t3_seq;
	$user   = ++$t3_seq;
	$thread = t3_uuid();
	$s['owners'][ $thread ] = $user;
	return array( $user, $thread );
}

/** @param string $id Trabajo. */
function t3_job_status( string $id ): string {
	global $wpdb;
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT json FROM `' . t3_table( 'jobs' ) . '` WHERE id = %s', $id ) );
	return null === $json ? 'missing' : (string) json_decode( $json, true )['status'];
}

/** @param string $id Espera. */
function t3_wish_state( string $id ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM `' . t3_table( 'wishes' ) . '` WHERE id = %s', $id ) );
}

/** Huella de la tabla de reservas de Talleres: el chat nunca la escribe. */
function t3_bookings_digest(): string {
	global $wpdb;
	return hash( 'sha256', (string) json_encode( $wpdb->get_results( 'SELECT * FROM `' . bsc_workshops_table() . '` ORDER BY id', ARRAY_A ) ) );
}

/** Promesas que un aviso de disponibilidad no puede hacer. @param string $text Texto. */
function t3_promises( string $text ): bool {
	return 1 === preg_match( '/(tu cupo (est[aá]|qued[oó])|cupo (asegurado|reservado|confirmado)|te (lo )?(guardamos|reservamos|apartamos)|garantiz)/iu', $text );
}

/** Reloj de la pila un momento adelante. @param array<string,mixed> $s Pila. @param int $seconds Segundos sobre la hora real. */
function t3_clock_to( array $s, int $seconds ): void {
	$s['clock']->set( new DateTimeImmutable( '@' . ( time() + $seconds ) ) );
}

const T3_SAT = 'Sábado 14 de marzo, 3:00 p. m.';

// ------------------------------------------------------------------ escenarios: lista de espera

/** Camino normal: un grupo de dos espera, una plaza no avisa, dos plazas sí, un solo aviso. @param array<string,mixed> $s Pila. */
function t3_seats_normal( array $s ): void {
	$w = t3_workshop( array( 'sat' => array( T3_SAT, time() + 5 * 86400, 3 ) ) );
	$a = t3_book( $w, 'sat', 1, 'confirmed' );
	$b = t3_book( $w, 'sat', 1, 'confirmed' );
	[ $user, $thread ] = t3_person( $s );
	$scope             = t3_scope();
	$r                 = $s['seats']->join( $scope, $user, $thread, $w, 2, 'sat' );
	t3_check( 'waiting' === $r['status'], 'normal: espera creada: ' . json_encode( $r ) );
	$id = (string) $r['wish_id'];
	t3_check( 'exists' === $s['seats']->join( $scope, $user, $thread, $w, 2, 'sat' )['status'], 'normal: repetir no duplica.' );
	t3_check( null === $s['seats']->inventory_changed( $scope, $id ) && array() === $s['seats']->seats_changed( $scope, $w ), 'normal: con una plaza libre no se agenda nada.' );
	t3_check( 'not_scheduled' === $s['seats']->before_send( $scope, $id )['reason'], 'normal: sin trabajo no sale nada.' );

	t3_set( $a, 'cancelled' ); // Talleres libera una plaza: ahora hay dos.
	t3_check( array( $id ) === $s['seats']->seats_changed( $scope, $w ), 'normal: con dos plazas se agenda un borrador.' );
	t3_check( array( $id ) === $s['seats']->seats_changed( $scope, $w ) || array() === $s['seats']->seats_changed( $scope, $w ), 'normal: repetir el barrido es inocuo.' );
	$digest = t3_bookings_digest();
	$out    = $s['seats']->before_send( $scope, $id );
	t3_check( 'send' === $out['status'], 'normal: sale: ' . json_encode( $out ) );
	t3_check( str_contains( $out['text'], '2 personas' ) && str_contains( $out['text'], T3_SAT ) && str_contains( $out['text'], 'Taller de skincare' ), 'normal: texto con cupos, horario y taller: ' . $out['text'] );
	t3_check( str_contains( $out['text'], 'no apartamos cupo' ) && ! t3_promises( $out['text'] ), 'normal: el aviso no promete reserva: ' . $out['text'] );
	t3_check( $digest === t3_bookings_digest(), 'normal: el chat no escribe en las reservas de Talleres.' );
	t3_check( 'in_progress' === $s['seats']->before_send( $scope, $id )['reason'], 'normal: con la reserva tomada no sale otra vez.' );
	t3_check( 'sent' === $s['seats']->finished( $out, 'sent' ) && 'sent' === t3_wish_state( $id ), 'normal: el envío cierra la espera.' );
	t3_check( 'already_sent' === $s['seats']->before_send( $scope, $id )['reason'] && array() === $s['seats']->seats_changed( $scope, $w ), 'normal: un solo aviso por espera.' );
	t3_check( in_array( NotifySeats::FACTS, $s['facts']->purposes, true ) && ! in_array( PlanReminder::FACTS, $s['facts']->purposes, true ), 'normal: la evidencia se pide con el motivo de la espera.' );
	t3_check( $b > 0, 'normal: fila de apoyo.' );
}

/** Una sola plaza no avisa a un grupo de dos, pero sí a quien espera una. @param array<string,mixed> $s Pila. */
function t3_seats_single( array $s ): void {
	$w = t3_workshop( array( 'sat' => array( T3_SAT, time() + 5 * 86400, 3 ) ) );
	t3_book( $w, 'sat', 1, 'confirmed' );
	t3_book( $w, 'sat', 1, 'confirmed' );
	$scope         = t3_scope();
	[ $u2, $t2 ]   = t3_person( $s );
	[ $u1, $t1 ]   = t3_person( $s );
	$pair          = $s['seats']->join( $scope, $u2, $t2, $w, 2 );
	t3_check( 'waiting' === $pair['status'], 'una plaza: el grupo de dos entra a la espera: ' . json_encode( $pair ) );
	t3_check( 'available' === $s['seats']->join( $scope, $u1, $t1, $w, 1 )['status'], 'una plaza: para una persona ya hay lugar y no hay espera.' );
	t3_check( array() === $s['seats']->seats_changed( $scope, $w ) && 'waiting' === t3_wish_state( (string) $pair['wish_id'] ), 'una plaza: el grupo de dos no se avisa.' );
	t3_check( 'not_scheduled' === $s['seats']->before_send( $scope, (string) $pair['wish_id'] )['reason'], 'una plaza: no hay nada que enviar.' );
	$offers = $s['seats']->join( $scope, $u1, $t1, $w, 1 )['offers'];
	t3_check( 1 === count( $offers ) && 1 === $offers[0]['available'], 'una plaza: la oferta de una persona trae el cupo real.' );
}

/** Lo que invalida la salida anterior: cupos que se llenan, hora que cambia, taller que se retira, permiso, compra. @param array<string,mixed> $s Pila. */
function t3_seats_adverse( array $s ): void {
	$scope = t3_scope();
	// a) Los cupos se vuelven a llenar antes de enviar: se cancela y, si reaparecen, se avisa con un trabajo nuevo.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
	t3_set( $block, 'cancelled' );
	t3_check( array( $id ) === $s['seats']->seats_changed( $scope, $w ), 'adverso a: se agenda con dos cupos.' );
	$first = (string) json_decode( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT json FROM `' . t3_table( 'wishes' ) . '` WHERE id = %s', $id ) ), true )['job_id'];
	$taken = t3_book( $w, 'sat', 1, 'pending' );
	$out   = $s['seats']->before_send( $scope, $id );
	t3_check( 'cancelled' === $out['status'] && 'no_seats' === $out['reason'] && 'cancelled' === t3_job_status( $first ) && 'waiting' === t3_wish_state( $id ), 'adverso a: sin cupo se cancela y sigue esperando: ' . json_encode( $out ) );
	t3_set( $taken, 'cancelled' );
	t3_check( array( $id ) === $s['seats']->seats_changed( $scope, $w ), 'adverso a: reaparece el cupo y se agenda otro trabajo.' );
	$second = $s['seats']->before_send( $scope, $id );
	t3_check( 'send' === $second['status'] && $second['job_id'] !== $first, 'adverso a: sale con un trabajo distinto: ' . json_encode( $second ) );
	t3_check( 'released' === $s['seats']->finished( $second, 'failed' ) && 'planned' === t3_wish_state( $id ), 'adverso a: un fallo de envío deja la espera agendada.' );
	$third = $s['seats']->before_send( $scope, $id );
	t3_check( 'send' === $third['status'], 'adverso a: se reintenta tras el fallo.' );
	t3_check( 'reconcile' === $s['seats']->finished( $third, 'ambiguous' ) && 'in_progress' === $s['seats']->before_send( $scope, $id )['reason'], 'adverso a: un envío incierto no se repite.' );

	// b) Cambia la hora: la salida anterior ya no vale y se agenda otra con la hora vigente.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2, 'sat' )['wish_id'];
	t3_set( $block, 'cancelled' );
	$s['seats']->seats_changed( $scope, $w );
	t3_edit( $w, array(
		'label' => 'Domingo 15 de marzo, 10:00 a. m.',
		'start' => time() + 6 * 86400,
	) );
	$out = $s['seats']->before_send( $scope, $id );
	t3_check( 'cancelled' === $out['status'] && 'rescheduled' === $out['reason'] && isset( $out['next_job_id'] ), 'adverso b: el cambio de hora cancela la salida: ' . json_encode( $out ) );
	t3_check( 'cancelled' === t3_job_status( (string) $out['job_id'] ), 'adverso b: el trabajo viejo quedó cancelado.' );
	$out2 = $s['seats']->before_send( $scope, $id );
	t3_check( 'send' === $out2['status'] && str_contains( $out2['text'], 'Domingo 15 de marzo' ) && ! str_contains( $out2['text'], 'Sábado' ), 'adverso b: el texto trae la hora actual: ' . json_encode( $out2 ) );

	// c) El taller se despublica.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
	t3_set( $block, 'cancelled' );
	$s['seats']->seats_changed( $scope, $w );
	t3_publish( $w, 'draft' );
	$out = $s['seats']->before_send( $scope, $id );
	t3_check( 'cancelled' === $out['status'] && 'cancelled' === t3_job_status( (string) $out['job_id'] ), 'adverso c: un taller retirado no avisa: ' . json_encode( $out ) );

	// d) Permiso retirado: nada sale, ni ahora ni cuando reaparezca el cupo.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
	t3_set( $block, 'cancelled' );
	$s['seats']->seats_changed( $scope, $w );
	$s['facts']->answer['withdrawn'] = true;
	$out                             = $s['seats']->before_send( $scope, $id );
	t3_check( 'cancelled' === $out['status'] && 'withdrawn' === $out['reason'] && 'closed' === t3_wish_state( $id ) && 'cancelled' === t3_job_status( (string) $out['job_id'] ), 'adverso d: la baja cierra la espera: ' . json_encode( $out ) );
	$s['facts']->answer['withdrawn'] = false;
	t3_check( array() === $s['seats']->seats_changed( $scope, $w ) && 'closed' === $s['seats']->before_send( $scope, $id )['reason'], 'adverso d: cerrada no vuelve.' );
	$s['facts']->answer['authorized'] = false;
	t3_check( 'blocked' === $s['seats']->join( $scope, $user, $thread, $w, 2 )['status'], 'adverso d: sin permiso ni siquiera se apunta.' );
	$s['facts']->answer['authorized'] = true;

	// e) El grupo compró por otro camino.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
	t3_set( $block, 'cancelled' );
	$s['seats']->seats_changed( $scope, $w );
	$s['facts']->answer['purchased'] = true;
	$out                             = $s['seats']->before_send( $scope, $id );
	t3_check( 'cancelled' === $out['status'] && 'closed' === t3_wish_state( $id ), 'adverso e: ya reservó, no se avisa: ' . json_encode( $out ) );
	$s['facts']->answer['purchased'] = false;

	// f) Evidencia caída, canal cerrado, tope semanal y bandera apagada: no sale nada y nada se pierde.
	[ $w, $block ] = t3_full();
	[ $user, $thread ] = t3_person( $s );
	$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
	t3_set( $block, 'cancelled' );
	$s['seats']->seats_changed( $scope, $w );
	$s['facts']->down = true;
	t3_check( 'error' === $s['seats']->before_send( $scope, $id )['status'] && 'planned' === t3_wish_state( $id ), 'adverso f: evidencia caída no es una baja.' );
	$s['facts']->down = false;
	$s['flags']['allows'] = false;
	t3_check( 'channel_closed' === $s['seats']->before_send( $scope, $id )['reason'] && 'planned' === t3_wish_state( $id ), 'adverso f: ventana cerrada, la espera sigue agendada.' );
	$s['flags']['allows'] = true;
	$s['flags']['enabled'] = false;
	t3_check( 'off' === $s['seats']->before_send( $scope, $id )['status'] && 'off' === $s['seats']->join( $scope, $user, $thread, $w, 2 )['status'] && array() === $s['seats']->seats_changed( $scope, $w ), 'adverso f: apagado no lee ni escribe.' );
	$s['flags']['enabled'] = true;
	$s['store']->facts     = array( 'promotion_count_7d' => 1 );
	$out                   = $s['seats']->before_send( $scope, $id );
	t3_check( 'send' === $out['status'] && 'reserved' === t3_wish_state( $id ), 'adverso f: CNX03: el aviso es de servicio (la clienta lo pidió) y el tope semanal de promociones no lo cuenta: ' . json_encode( $out ) );
	$s['seats']->finished( $out, 'aborted' );
	t3_check( 'planned' === t3_wish_state( $id ), 'adverso f: soltada la reserva, la espera sigue agendada.' );
	$s['store']->facts = array();

	// g) Preferencia de horario: un cupo en otro horario no sirve. Vencimiento y entradas inválidas.
	$w = t3_workshop( array( 'sat' => array( T3_SAT, time() + 5 * 86400, 2 ) ) );
	[ $user, $thread ] = t3_person( $s );
	t3_book( $w, 'sat', 2, 'confirmed' );
	$id = (string) $s['seats']->join( $scope, $user, $thread, $w, 2, 'sat' )['wish_id'];
	global $wpdb;
	$conf                = bsc_workshops_settings( $w );
	$conf['slots']['sun'] = array(
		'label'    => 'Domingo 15 de marzo, 10:00 a. m.',
		'start'    => time() + 6 * 86400,
		'capacity' => 3,
		'open'     => true,
	);
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t3_table( 'posts' ) . '` SET settings = %s WHERE id = %d', json_encode( $conf ), $w ) );
	t3_check( array() === $s['seats']->seats_changed( $scope, $w ), 'adverso g: el cupo de otro horario no avisa a quien eligió el sábado.' );
	t3_check( 'available' === $s['seats']->join( $scope, $user, $thread, $w, 2 )['status'], 'adverso g: sin preferencia ya cabe el grupo en el domingo.' );
	$s['clock']->set( new DateTimeImmutable( '@' . ( time() + ( NotifySeats::WISH_DAYS + 1 ) * 86400 ) ) );
	t3_check( null === $s['seats']->inventory_changed( $scope, $id ), 'adverso g: una espera vencida no avisa.' );
	t3_clock_to( $s, 0 );
	foreach ( array( array( 0, 'sat' ), array( 11, 'sat' ), array( 2, 'sa t' ) ) as $bad ) {
		t3_check( 'skip' === $s['seats']->join( $scope, $user, $thread, $w, $bad[0], $bad[1] )['status'], 'adverso g: entrada inválida ' . json_encode( $bad ) );
	}
	t3_check( 'skip' === $s['seats']->join( $scope, $user + 1, $thread, $w, 2 )['status'], 'adverso g: un hilo ajeno no apunta a nadie.' );
	t3_check( 'skip' === $s['seats']->join( array( 'channel' => 'sms' ) + $scope, $user, $thread, $w, 2 )['status'], 'adverso g: solo WhatsApp, Instagram y web (CNX03); otro canal no apunta a nadie.' );
}

// ------------------------------------------------------------------ escenarios: recordatorio

/** Camino normal: confirmado, a 24 horas, con fecha y sede de Talleres, un solo mensaje y sin productos físicos. @param array<string,mixed> $s Pila. */
function t3_remind_normal( array $s ): void {
	$scope = t3_scope();
	$w     = t3_workshop( array( 'sat' => array( T3_SAT, time() + 48 * 3600, 4 ) ) );
	[ $user, $thread ] = t3_person( $s );
	$order             = t3_order( $thread, array( array( $w, 'sat', 2 ) ), true, 2 );
	$plan              = $s['remind']->plan( $scope, $user, $thread, $order );
	t3_check( 'scheduled' === $plan['status'] && 1 === count( $plan['jobs'] ), 'recordatorio: se agenda un trabajo por cupo, no por producto: ' . json_encode( $plan ) );
	$key = (string) $plan['jobs'][0]['key'];
	$due = (int) strtotime( (string) $plan['jobs'][0]['due_at'] );
	t3_check( abs( $due - ( time() + 24 * 3600 ) ) <= 5, 'recordatorio: sale 24 horas antes de la hora publicada.' );
	t3_check( 'exists' === $s['remind']->plan( $scope, $user, $thread, $order )['jobs'][0]['status'] || 'scheduled' === $s['remind']->plan( $scope, $user, $thread, $order )['jobs'][0]['status'], 'recordatorio: repetir el plan es inocuo.' );
	t3_check( 'not_due' === $s['remind']->before_send( $scope, $user, $thread, $order, $key )['status'], 'recordatorio: antes de la hora no sale.' );
	t3_clock_to( $s, 25 * 3600 );
	$digest = t3_bookings_digest();
	$out    = $s['remind']->before_send( $scope, $user, $thread, $order, $key );
	t3_check( 'send' === $out['status'], 'recordatorio: sale a su hora: ' . json_encode( $out ) );
	t3_check( str_contains( $out['text'], T3_SAT ) && str_contains( $out['text'], 'Calle 53 #13-45' ) && str_contains( $out['text'], '2 personas' ), 'recordatorio: fecha y sede de Talleres: ' . $out['text'] );
	t3_check( ! str_contains( $out['text'], 'correo' ) && ! str_contains( $out['text'], 'calendario' ), 'recordatorio: sin correo previo ni enlace de calendario no los inventa.' );
	t3_check( 1 === substr_count( $out['text'], "\n" ) + 1 && 1 === preg_match( '/^Te recordamos tu taller/', $out['text'] ), 'recordatorio: un solo párrafo, sin productos.' );
	t3_check( $digest === t3_bookings_digest(), 'recordatorio: el chat no escribe en las reservas de Talleres.' );
	t3_check( 'in_progress' === $s['remind']->before_send( $scope, $user, $thread, $order, $key )['reason'], 'recordatorio: con la reserva tomada no sale otra vez.' );
	t3_check( 'sent' === $s['remind']->finished( $out, 'sent' ), 'recordatorio: el envío queda cerrado.' );
	t3_check( 'already_sent' === $s['remind']->before_send( $scope, $user, $thread, $order, $key )['reason'], 'recordatorio: un solo mensaje.' );
	t3_check( 'not_held' === $s['remind']->finished( $out, 'sent' ), 'recordatorio: cerrar dos veces no vale.' );
	t3_check( in_array( PlanReminder::FACTS, $s['facts']->purposes, true ) && ! in_array( NotifySeats::FACTS, $s['facts']->purposes, true ), 'recordatorio: evidencia con el motivo de servicio.' );
	// Pedido de solo productos y pedido sin pago: no hay nada que recordar.
	$only = t3_order( $thread, array(), true, 3 );
	t3_check( 'none' === $s['remind']->plan( $scope, $user, $thread, $only )['status'] && 'no_workshop' === $s['remind']->plan( $scope, $user, $thread, $only )['reason'], 'recordatorio: un pedido de productos no es un taller.' );
	$unpaid = t3_order( $thread, array( array( $w, 'sat', 1 ) ), false );
	$plan   = $s['remind']->plan( $scope, $user, $thread, $unpaid );
	t3_check( 'none' === $plan['status'] && 'unpaid' === $plan['jobs'][0]['reason'], 'recordatorio: sin pago acreditado no hay recordatorio: ' . json_encode( $plan ) );
}

/** Lo que invalida el recordatorio: hora, sede, cancelación, permiso, taller retirado, margen y sede ausente. @param array<string,mixed> $s Pila. */
function t3_remind_changes( array $s ): void {
	$scope = t3_scope();
	$make  = static function ( int $start = 0, string $venue = 'Sede Chapinero, Calle 53 #13-45' ) use ( $s, $scope ): array {
		$w = t3_workshop( array( 'sat' => array( T3_SAT, 0 === $start ? time() + 23 * 3600 : $start, 4 ) ), $venue );
		[ $user, $thread ] = t3_person( $s );
		$order             = t3_order( $thread, array( array( $w, 'sat', 2 ) ) );
		$plan              = $s['remind']->plan( $scope, $user, $thread, $order );
		return array( $w, $user, $thread, $order, $plan['jobs'][0] ?? array() );
	};
	// a) Cambia la hora: el trabajo viejo se cancela y el nuevo trae la hora vigente.
	[ $w, $user, $thread, $order, $job ] = $make();
	t3_check( 'scheduled' === $job['status'], 'cambios a: agendado.' );
	t3_edit( $w, array(
		'label' => 'Sábado 21 de marzo, 10:00 a. m.',
		'start' => time() + 80 * 3600,
	) );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'cancelled' === $out['status'] && 'rescheduled' === $out['reason'] && 'scheduled' === $out['replanned'] && 'cancelled' === t3_job_status( (string) $job['job_id'] ), 'cambios a: el cambio de hora cancela y replanifica: ' . json_encode( $out ) );
	$new = $s['remind']->plan( $scope, $user, $thread, $order )['jobs'][0];
	t3_check( $new['job_id'] !== $job['job_id'] && abs( (int) strtotime( (string) $new['due_at'] ) - ( time() + 56 * 3600 ) ) <= 5, 'cambios a: el nuevo trabajo sale 24 horas antes de la hora nueva.' );
	t3_clock_to( $s, 57 * 3600 );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $new['key'] );
	t3_check( 'send' === $out['status'] && str_contains( $out['text'], 'Sábado 21 de marzo' ) && ! str_contains( $out['text'], 'Sábado 14' ), 'cambios a: el texto trae la hora actual: ' . json_encode( $out ) );
	t3_clock_to( $s, 0 );

	// b) Cambia la sede entre agendar y enviar: sale la de ahora. Sin sede publicada no sale.
	[ $w, $user, $thread, $order, $job ] = $make();
	t3_edit( $w, array(), array( 'venue' => 'Sede Usaquén, Carrera 7 #120-20' ) );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'send' === $out['status'] && str_contains( $out['text'], 'Carrera 7 #120-20' ) && ! str_contains( $out['text'], 'Calle 53' ), 'cambios b: la sede es la vigente: ' . json_encode( $out ) );
	t3_check( 'released' === $s['remind']->finished( $out, 'failed' ), 'cambios b: un fallo libera la reserva.' );
	t3_edit( $w, array(), array( 'venue' => '' ) );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'blocked' === $out['status'] && 'no_venue' === $out['reason'], 'cambios b: sin sede no sale: ' . json_encode( $out ) );
	t3_edit( $w, array(), array( 'venue' => 'Sede <b>Usaquén</b> {{x}}' ) );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'send' === $out['status'] && ! str_contains( $out['text'], '<' ) && ! str_contains( $out['text'], '{{' ), 'cambios b: la sede se limpia antes de entrar al texto: ' . json_encode( $out ) );

	// c) Cancelación de la reserva y taller retirado.
	[ $w, $user, $thread, $order, $job ] = $make();
	global $wpdb;
	$wpdb->update( bsc_workshops_table(), array( 'status' => 'cancelled' ), array( 'order_id' => $order ) );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'cancelled' === $out['status'] && 'booking_changed' === $out['reason'] && 'cancelled' === t3_job_status( (string) $job['job_id'] ), 'cambios c: una reserva cancelada no recuerda: ' . json_encode( $out ) );
	[ $w, $user, $thread, $order, $job ] = $make();
	t3_publish( $w, 'draft' );
	$out = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'cancelled' === $out['status'] && 'workshop_gone' === $out['reason'], 'cambios c: un taller retirado no recuerda: ' . json_encode( $out ) );

	// d) Permiso retirado cancela; incidencia o falta de permiso bloquean sin cancelar; otra compra no importa.
	[ $w, $user, $thread, $order, $job ] = $make();
	$s['facts']->answer['issue_open'] = true;
	t3_check( 'issue_open' === $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] )['reason'] && 'scheduled' === t3_job_status( (string) $job['job_id'] ), 'cambios d: una incidencia abierta bloquea sin cancelar.' );
	$s['facts']->answer['issue_open'] = false;
	$s['facts']->answer['authorized'] = false;
	t3_check( 'no_authorization' === $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] )['reason'], 'cambios d: sin permiso no sale.' );
	$s['facts']->answer['authorized'] = true;
	$s['facts']->answer['purchased']  = true;
	$out                              = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'send' === $out['status'], 'cambios d: una compra posterior no cancela un cupo pagado: ' . json_encode( $out ) );
	$s['facts']->answer['purchased'] = false;
	t3_check( 'reconcile' === $s['remind']->finished( $out, 'ambiguous' ) && 'in_progress' === $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] )['reason'], 'cambios d: un envío incierto no se repite.' );
	[ $w, $user, $thread, $order, $job ] = $make();
	$s['facts']->answer['withdrawn']     = true;
	$out                                 = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'cancelled' === $out['status'] && 'withdrawn' === $out['reason'] && 'cancelled' === t3_job_status( (string) $job['job_id'] ), 'cambios d: la baja cancela: ' . json_encode( $out ) );
	$s['facts']->answer['withdrawn'] = false;
	$s['facts']->down                = true;
	[ $w, $user, $thread, $order, $job ] = $make();
	t3_check( 'error' === $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] )['status'] && 'scheduled' === t3_job_status( (string) $job['job_id'] ), 'cambios d: evidencia caída no cancela.' );
	$s['facts']->down = false;

	// e) Margen: con menos de dos horas ya no es un recordatorio. Sin hora publicada, tampoco.
	$late = $make( time() + 3600 );
	t3_check( 'cancelled' !== $late[4]['status'] && 'none' === $late[4]['status'] && 'too_late' === $late[4]['reason'], 'cambios e: con una hora de margen no se agenda: ' . json_encode( $late[4] ) );
	$none = $make( 0, 'Sede' );
	t3_edit( $none[0], array( 'start' => 0 ) );
	t3_check( 'no_date' === $s['remind']->plan( $scope, $none[1], $none[2], $none[3] )['jobs'][0]['reason'], 'cambios e: sin hora publicada no hay mañana que recordar.' );

	// f) Titularidad y calendario: un pedido de otra persona no se toca; el enlace solo vale con https.
	[ $w, $user, $thread, $order, $job ] = $make();
	[ $other, $other_thread ]            = t3_person( $s );
	t3_check( 'skip' === $s['remind']->before_send( $scope, $other, $other_thread, $order, (string) $job['key'] )['status'] && 'skip' === $s['remind']->plan( $scope, $other, $other_thread, $order )['status'], 'cambios f: el pedido de otra persona no se lee.' );
	t3_check( 'skip' === $s['remind']->plan( $scope, $user + 999, $thread, $order )['status'], 'cambios f: otra cuenta no pasa.' );
	$s['flags']['calendar'] = 'http://example.test/taller.ics';
	$out                    = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'send' === $out['status'] && ! str_contains( $out['text'], 'calendario' ), 'cambios f: un enlace sin https se descarta: ' . json_encode( $out ) );
	$s['remind']->finished( $out, 'aborted' );
	$s['flags']['calendar'] = 'https://example.test/taller/' . $order . '.ics';
	$out                    = $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] );
	t3_check( 'send' === $out['status'] && str_contains( $out['text'], 'Para añadirlo a tu calendario: https://example.test/taller/' . $order . '.ics' ), 'cambios f: el enlace de calendario se agrega: ' . json_encode( $out ) );
	$s['flags']['calendar'] = '';
	$s['flags']['enabled']  = false;
	t3_check( 'off' === $s['remind']->plan( $scope, $user, $thread, $order )['status'] && 'off' === $s['remind']->before_send( $scope, $user, $thread, $order, (string) $job['key'] )['status'], 'cambios f: apagado no lee ni escribe.' );
	$s['flags']['enabled'] = true;
}

/** El correo real de 24 horas de Talleres y el recordatorio del chat conviven sin repetirse ni pisarse. @param array<string,mixed> $s Pila. */
function t3_mail_coordination( array $s ): void {
	global $wpdb;
	$scope = t3_scope();
	$w     = t3_workshop( array( 'sat' => array( T3_SAT, time() + 23 * 3600, 6 ) ) );
	[ $u1, $t1 ] = t3_person( $s );
	[ $u2, $t2 ] = t3_person( $s );
	$o1          = t3_order( $t1, array( array( $w, 'sat', 2 ) ) );
	$o2          = t3_order( $t2, array( array( $w, 'sat', 1 ) ) );
	$k1          = (string) $s['remind']->plan( $scope, $u1, $t1, $o1 )['jobs'][0]['key'];
	$k2          = (string) $s['remind']->plan( $scope, $u2, $t2, $o2 )['jobs'][0]['key'];
	$wpdb->update( bsc_workshops_table(), array( 'mail_due' => time() ), array( 'order_id' => $o2 ) );
	$GLOBALS['t3_mail'] = array();
	$post               = get_post( $w );
	$row                = $wpdb->get_row( 'SELECT * FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $o2 );
	bsc_workshops_send_due_mail( $post, $row );
	t3_check( 1 === count( $GLOBALS['t3_mail'] ) && 'reminder' === $GLOBALS['t3_mail'][0][1], 'correo: Talleres mandó su recordatorio de 24 horas: ' . json_encode( $GLOBALS['t3_mail'] ) );
	$before = t3_bookings_digest();
	$a      = $s['remind']->before_send( $scope, $u1, $t1, $o1, $k1 );
	$b      = $s['remind']->before_send( $scope, $u2, $t2, $o2, $k2 );
	t3_check( 'send' === $a['status'] && false === $a['mailed'] && ! str_contains( $a['text'], 'correo' ), 'correo: sin correo previo el chat lleva todo: ' . json_encode( $a ) );
	t3_check( 'send' === $b['status'] && true === $b['mailed'] && str_contains( $b['text'], 'también te llegó por correo' ) && str_contains( $b['text'], 'Calle 53 #13-45' ) && str_contains( $b['text'], T3_SAT ), 'correo: con el correo ya enviado el chat no lo repite y trae lugar y hora: ' . json_encode( $b ) );
	t3_check( $before === t3_bookings_digest(), 'correo: el chat no cambia nada de lo que Talleres programó.' );
	$s['remind']->finished( $a, 'sent' );
	$s['remind']->finished( $b, 'sent' );
	// El correo no se vuelve a mandar por el recordatorio del chat ni al revés.
	$row = $wpdb->get_row( 'SELECT * FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $o2 );
	t3_check( (int) $row->reminder_for === (int) bsc_workshops_settings( $w )['slots']['sat']['start'] && (int) $row->reminder_sent > 0, 'correo: la marca de Talleres sigue siendo suya.' );
	// Talleres: la lista de aviso de correo sigue siendo por taller; el chat no la toca.
	t3_check( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . bsc_workshops_table() . "` WHERE workshop_id = {$w} AND status = 'waiting'" ), 'correo: el chat no escribe en la lista de aviso de Talleres.' );
}

/** La plantilla `workshop.md` y sus marcadores. @param array<string,mixed> $s Pila. */
function t3_copy( array $s ): void {
	$text = $s['text'];
	t3_check( 1 === preg_match( '/^@@[ \t]+seats[ \t]*$/m', $text ), 'texto: sección seats.' );
	$copy = new Tal03Copy( $text );
	$all  = array(
		'workshop' => 'Taller X',
		'slot'     => 'Hoy',
		'seats'    => '2 personas',
		'venue'    => 'Sede',
		'url'      => 'https://example.test/x',
	);
	$out  = $copy->render( 'workshop', $all );
	foreach ( array( 'seats', 'reminder', 'reminder_mailed', 'calendar' ) as $section ) {
		t3_check( 1 === preg_match( '/^@@[ \t]+' . $section . '[ \t]*$/m', $out ), 'texto: sección ' . $section );
	}
	preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
	$used = array_values( array_unique( $found[1] ) );
	sort( $used );
	$known = Tal03Copy::MARKERS;
	sort( $known );
	t3_check( $used === $known, 'texto: la plantilla usa exactamente los marcadores declarados: ' . implode( ',', $used ) );
	t3_check( ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ), 'texto: sin etiquetas.' );
	try {
		$copy->render( 'workshop', $all + array( 'ajeno' => 'x' ) );
		t3_check( false, 'texto: debía rechazar un marcador ajeno.' );
	} catch ( InvalidArgumentException $e ) {
		t3_check( 'invalid_variable' === $e->getMessage(), 'texto: ' . $e->getMessage() );
	}
	$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $out, -1, PREG_SPLIT_DELIM_CAPTURE );
	$by    = array();
	for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
		$by[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
	}
	t3_check( ! t3_promises( $by['seats'] ) && str_contains( $by['seats'], 'no apartamos cupo' ), 'texto: el aviso no promete reserva.' );
	t3_check( ! str_contains( $by['reminder'], 'correo' ) && str_contains( $by['reminder_mailed'], 'correo' ), 'texto: solo la variante con correo lo menciona.' );
	// Constructores: un libro incompleto se rechaza.
	foreach ( array( 'seats', 'remind' ) as $name ) {
		try {
			$class = 'seats' === $name ? NotifySeats::class : PlanReminder::class;
			( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			$ctor = ( new ReflectionClass( $class ) )->getConstructor();
			t3_check( null !== $ctor && 8 === $ctor->getNumberOfParameters(), 'texto: forma del constructor de ' . $class );
		} catch ( Throwable $e ) {
			t3_check( false, 'texto: ' . $e->getMessage() );
		}
	}
	$bad = false;
	try {
		new NotifySeats( array(), new WorkshopCatalog(), $s['store'], new ScheduleFollowup( $s['store'], $s['clock'], new ContactPolicy() ), $s['facts'], $copy, $s['clock'], static fn(): bool => true );
	} catch ( InvalidArgumentException $e ) {
		$bad = 'incomplete_ledger' === $e->getMessage();
	}
	t3_check( $bad, 'texto: un libro incompleto no arranca.' );
}

// ------------------------------------------------------------------ carreras con procesos reales

/**
 * Lanza dos hijos, los alinea con una barrera en la base y recoge el resultado de cada uno. Con tiempo límite.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $a Carga del primero.
 * @param array<string,mixed> $b Carga del segundo.
 * @return list<string>
 */
function t3_race( string $prefix, array $a, array $b ): array {
	global $wpdb;
	$token = bin2hex( random_bytes( 6 ) );
	$procs = array();
	foreach ( array( $a, $b ) as $n => $payload ) {
		$payload['token'] = $token;
		$payload['n']     = $n;
		$pipes            = array();
		$process          = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		t3_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	$stop = static function ( string $why ) use ( &$procs ): void {
		foreach ( $procs as $p ) {
			proc_terminate( $p[0] );
		}
		t3_check( false, $why );
	};
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t3_table( 'barrier' ) . "` WHERE k LIKE %s", 'ready:' . $token . ':%' ) ) ) {
		if ( microtime( true ) > $deadline ) {
			$stop( 'Los hijos no quedaron listos a tiempo.' );
		}
		foreach ( $procs as $p ) {
			if ( ! proc_get_status( $p[0] )['running'] ) {
				$stop( 'Un hijo terminó antes de la señal: ' . stream_get_contents( $p[1][2] ) );
			}
		}
		usleep( 20000 );
	}
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t3_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'go:' . $token, '1' ) );
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t3_table( 'barrier' ) . "` WHERE k LIKE %s", 'result:' . $token . ':%' ) ) ) {
		if ( microtime( true ) > $deadline ) {
			$stop( 'Los hijos no terminaron a tiempo.' );
		}
		usleep( 20000 );
	}
	$out = $wpdb->get_col( $wpdb->prepare( 'SELECT v FROM `' . t3_table( 'barrier' ) . "` WHERE k LIKE %s ORDER BY k", 'result:' . $token . ':%' ) );
	foreach ( $procs as $p ) {
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/** Dos procesos intentan enviar a la vez la misma espera y el mismo recordatorio. @param string $prefix Prefijo. @param array<string,mixed> $s Pila. */
function t3_concurrent( string $prefix, array $s ): void {
	$scope = t3_scope();
	for ( $round = 0; $round < 4; ++$round ) {
		[ $w, $block ] = t3_full();
		[ $user, $thread ] = t3_person( $s );
		$id                = (string) $s['seats']->join( $scope, $user, $thread, $w, 2 )['wish_id'];
		t3_set( $block, 'cancelled' );
		t3_check( array( $id ) === $s['seats']->seats_changed( $scope, $w ), 'carrera de espera: agendada.' );
		$payload = array(
			'do'     => 'seats',
			'user'   => $user,
			'thread' => $thread,
			'wish'   => $id,
		);
		$out     = t3_race( $prefix, $payload, $payload );
		sort( $out );
		t3_check( array( 'send', 'skip:in_progress' ) === $out, 'carrera de espera ' . $round . ': un envío y una negativa: ' . implode( ' | ', $out ) );
		t3_check( 'reserved' === t3_wish_state( $id ), 'carrera de espera ' . $round . ': una sola reserva.' );

		$w2 = t3_workshop( array( 'sat' => array( T3_SAT, time() + 23 * 3600, 4 ) ) );
		[ $u2, $t2 ] = t3_person( $s );
		$order       = t3_order( $t2, array( array( $w2, 'sat', 2 ) ) );
		$key         = (string) $s['remind']->plan( $scope, $u2, $t2, $order )['jobs'][0]['key'];
		$payload     = array(
			'do'     => 'remind',
			'user'   => $u2,
			'thread' => $t2,
			'order'  => $order,
			'key'    => $key,
		);
		$out         = t3_race( $prefix, $payload, $payload );
		sort( $out );
		t3_check( array( 'send', 'skip:in_progress' ) === $out, 'carrera de recordatorio ' . $round . ': un envío y una negativa: ' . implode( ' | ', $out ) );
	}
	echo "TAL03 dos procesos a la vez (espera y recordatorio, 4 rondas cada una).\n";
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
	fwrite( STDERR, "TAL03 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "TAL03 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$template = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/workshop.md' );
try {
	t3_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Tal03Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		$s   = t3_stack( $template );
		$s['owners'][ (string) $job['thread'] ] = (int) $job['user'];
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t3_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'ready:' . $job['token'] . ':' . $job['n'], '1' ) );
		$deadline = microtime( true ) + 45;
		while ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . t3_table( 'barrier' ) . '` WHERE k = %s', 'go:' . $job['token'] ) ) ) {
			t3_check( microtime( true ) < $deadline, 'Sin señal de salida.' );
			usleep( 1000 );
		}
		if ( 'seats' === $job['do'] ) {
			$r = $s['seats']->before_send( t3_scope(), (string) $job['wish'] );
		} else {
			$r = $s['remind']->before_send( t3_scope(), (int) $job['user'], (string) $job['thread'], (int) $job['order'], (string) $job['key'] );
		}
		$line = 'send' === $r['status'] ? 'send' : $r['status'] . ':' . $r['reason'];
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t3_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'result:' . $job['token'] . ':' . $job['n'], $line ) );
	} else {
		t3_check( 0 === (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl = array(
			"CREATE TABLE `{$prefix}tal03_posts` (id INT NOT NULL PRIMARY KEY, title VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL, settings TEXT NOT NULL, demo TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_orders` (id INT NOT NULL PRIMARY KEY, thread VARCHAR(40) NOT NULL, team INT NOT NULL, paid TINYINT NOT NULL, status VARCHAR(20) NOT NULL, items TEXT NOT NULL, physical INT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_wishes` (id CHAR(36) NOT NULL PRIMARY KEY, workshop INT NOT NULL, state VARCHAR(12) NOT NULL, json TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_jobs` (id CHAR(36) NOT NULL PRIMARY KEY, command_key VARCHAR(128) NOT NULL, json TEXT NOT NULL, KEY ck (command_key)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_refs` (order_id INT NOT NULL, k VARCHAR(60) NOT NULL, job_id CHAR(36) NOT NULL, PRIMARY KEY (order_id, k)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_moves` (job_id CHAR(36) NOT NULL PRIMARY KEY, state VARCHAR(12) NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal03_barrier` (k VARCHAR(80) NOT NULL PRIMARY KEY, v VARCHAR(80) NOT NULL) ENGINE=InnoDB",
			// Mismo esquema que `bsc_workshops_install()` de plugins/talleres/store.php.
			"CREATE TABLE `{$prefix}bsc_workshop_bookings` (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				workshop_id bigint unsigned NOT NULL,
				order_id bigint unsigned NOT NULL DEFAULT 0,
				hold_until bigint unsigned NOT NULL DEFAULT 0,
				slot_key varchar(36) NOT NULL DEFAULT '',
				email_hash char(64) NOT NULL,
				name varchar(120) NOT NULL,
				email varchar(254) NOT NULL,
				seats smallint unsigned NOT NULL DEFAULT 0,
				amount int unsigned NOT NULL DEFAULT 0,
				status varchar(12) NOT NULL,
				created_at bigint unsigned NOT NULL,
				receipt_sent bigint unsigned NOT NULL DEFAULT 0,
				confirmation_sent bigint unsigned NOT NULL DEFAULT 0,
				reminder_for bigint unsigned NOT NULL DEFAULT 0,
				reminder_sent bigint unsigned NOT NULL DEFAULT 0,
				notice_sent bigint unsigned NOT NULL DEFAULT 0,
				mail_due bigint unsigned NOT NULL DEFAULT 0,
				force_reminder tinyint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY workshop_guest (workshop_id,slot_key,email_hash),
				KEY workshop_slots (workshop_id,slot_key,status),
				KEY order_id (order_id)
			) ENGINE=InnoDB",
		);
		foreach ( $ddl as $sql ) {
			$owned = true;
			t3_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		$list = array(
			'seats_normal'      => 't3_seats_normal',
			'seats_single'      => 't3_seats_single',
			'seats_adverse'     => 't3_seats_adverse',
			'remind_normal'     => 't3_remind_normal',
			'remind_changes'    => 't3_remind_changes',
			'mail_coordination' => 't3_mail_coordination',
			'copy'              => 't3_copy',
		);
		foreach ( array( $list, array_reverse( $list, true ) ) as $pass => $scenarios ) {
			foreach ( $scenarios as $label => $function ) {
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$function( t3_stack( $template ) );
				echo 'TAL03 ' . $label . ( 0 === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		t3_concurrent( $prefix, t3_stack( $template ) );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'TAL03 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$tables = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables ? $tables->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
		}
		$left = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		if ( 0 !== $left ) {
			fwrite( STDERR, "TAL03 dejó {$left} tablas.\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "TAL03 OK\n";
}
exit( $exit );
