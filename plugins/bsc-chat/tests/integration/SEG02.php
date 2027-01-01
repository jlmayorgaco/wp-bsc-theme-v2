<?php
/**
 * Reposición y cumpleaños consentidos (SEG02).
 *
 * Casos de uso, agenda, política, reserva y `CommercialContactFacts` reales. Base, catálogo, cupón y proveedor son dobles en
 * memoria con datos sintéticos. Sin red, sin MySQL y sin WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\InterestList;
use BSC\Chat\Application\Outreach\NotifyInterested;
use BSC\Chat\Application\Outreach\NotifyRestock;
use BSC\Chat\Application\Outreach\PlanBirthday;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Outreach\WatchVariant;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CommercialContactFacts;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\RestockStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ARRAY_A', 'ARRAY_A' );
spl_autoload_register(
	static function ( string $class ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
		}
	}
);

const SEG02_EMAIL = 'persona@example.invalid';

function get_userdata( int $id ): ?object {
	return 7 === $id ? (object) array( 'user_email' => SEG02_EMAIL ) : null;
}

/** Identidad verificada única; las consultas devuelven lo configurado. */
class wpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<array<string,mixed>> */
	public array $rows = array();
	public string $proof = '';
	public function prepare( string $sql, mixed ...$args ): string {
		return $sql;
	}
	public function get_results( string $sql, string $mode ): array {
		return $this->rows;
	}
	public function get_var( string $sql ): string {
		return $this->proof;
	}
}

function seg02_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'SEG02: ' . $label );
	}
}

final class Seg02Clock implements Clock {
	public int $at = 1797595200; // 2026-12-18T12:00:00Z.
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . $this->at );
	}
}

final class Seg02Watches implements RestockStore {
	public array $rows = array();
	public function transaction( callable $run ): mixed {
		return $run();
	}
	public function find( array $scope, string $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}
	public function save( array $scope, array $watch ): void {
		$this->rows[ $watch['id'] ] = $watch;
	}
}

final class Seg02Agenda implements FollowupStore {
	public array $rows  = array();
	public array $rules = array( 'version' => 1 );
	public array $facts = array(
		'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true,
		'withdrawn' => false, 'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true,
		'contact_available' => true, 'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true,
		'person_linked' => true, 'promotion_count_7d' => 0,
	);
	public function transaction( callable $run ): mixed {
		return $run();
	}
	public function find( array $scope, string $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}
	public function jobs( array $scope, array $query ): array {
		return array( 'items' => array_values( $this->rows ) );
	}
	public function rules( array $scope ): array {
		return $this->rules;
	}
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void {
		$this->rows[ $job['id'] ] = $job;
	}
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->rows as $job ) {
			if ( $job['command_key'] === $key ) {
				return $job;
			}
		}
		return null;
	}
	public function evidence( array $scope, array $job ): array {
		return $this->facts;
	}
}

final class Seg02Catalog implements Catalog {
	public bool $available = true;
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return new ProductOffer( $product_id, $variation_id, $variant_key, 'bodega', $this->available, new Money( 100, 'COP' ), 'Producto sintético', 'https://example.invalid/producto' );
	}
}

$scope  = array( 'account' => 1, 'team' => 1, 'channel' => 'whatsapp' );
$thread = '22222222-2222-4222-8222-222222222222';

/** @return array<string,mixed> */
$restock = static function ( string $id ) use ( $scope, $thread ): array {
	$e            = array(
		'clock'   => new Seg02Clock(),
		'watches' => new Seg02Watches(),
		'agenda'  => new Seg02Agenda(),
		'catalog' => new Seg02Catalog(),
	);
	$schedule     = new ScheduleFollowup( $e['agenda'], $e['clock'], new ContactPolicy() );
	$e['notify']  = new NotifyRestock( $e['watches'], $e['catalog'], $e['clock'], $schedule, static fn(): bool => true );
	( new WatchVariant( $e['watches'], $e['clock'], static fn(): bool => true ) )->handle(
		$scope,
		array( 'id' => $id, 'identity_id' => $id, 'thread_id' => $thread, 'product_id' => 10, 'variant_key' => '50ml', 'stock_source' => 'bodega', 'expires_at' => $e['clock']->at + 3600 ),
		'constancia'
	);
	return $e;
};

// Reposición repetida: un trabajo y un contacto. Un rechazo reintenta el mismo trabajo.
$id = '66666666-6666-4666-8666-666666666666';
$e  = $restock( $id );
$e['notify']->inventory_changed( $scope, $id );
$e['notify']->inventory_changed( $scope, $id );
seg02_check( 1 === count( $e['agenda']->rows ), 'un trabajo por variante y persona' );
seg02_check( 'not_held' === $e['notify']->finished( $scope, $id, 'sent' ), 'sin entrega al transporte no hay cierre' );
seg02_check( null !== $e['notify']->before_send( $scope, $id ), 'sale' );
seg02_check( null === $e['notify']->before_send( $scope, $id ), 'en curso no se duplica' );
seg02_check( 'released' === $e['notify']->finished( $scope, $id, 'failed' ), 'rechazo del proveedor' );
seg02_check( 'active' === $e['watches']->rows[ $id ]['status'], 'el aviso no se pierde' );
seg02_check( null !== $e['notify']->before_send( $scope, $id ), 'reintento' );
seg02_check( 'sent' === $e['notify']->finished( $scope, $id, 'sent' ), 'acuse conciliado' );
seg02_check( 'sent' === $e['agenda']->rows[ $id ]['status'] && 'sent' === $e['watches']->rows[ $id ]['delivery'], 'marcado tras el acuse' );
seg02_check( 'not_held' === $e['notify']->finished( $scope, $id, 'failed' ), 'un acuse tardío no reabre' );
$e['notify']->inventory_changed( $scope, $id );
seg02_check( null === $e['notify']->before_send( $scope, $id ) && 1 === count( $e['agenda']->rows ), 'reposición repetida no vuelve a contactar' );

// Respuesta dudosa: no se reenvía.
$e = $restock( $id );
$e['notify']->inventory_changed( $scope, $id );
$e['notify']->before_send( $scope, $id );
seg02_check( 'uncertain' === $e['notify']->finished( $scope, $id, 'ambiguous' ), 'incierto' );
seg02_check( null === $e['notify']->before_send( $scope, $id ), 'incierto no se reenvía' );

// Baja mientras el proveedor responde: gana la baja.
$e = $restock( $id );
$e['notify']->inventory_changed( $scope, $id );
$e['notify']->before_send( $scope, $id );
$e['notify']->close( $scope, $id, 'withdrawal' );
seg02_check( 'not_held' === $e['notify']->finished( $scope, $id, 'failed' ), 'no reabre tras la baja' );
seg02_check( 'withdrawal' === $e['watches']->rows[ $id ]['status'] && null === $e['notify']->before_send( $scope, $id ), 'baja conservada' );

// Sin regla publicada queda sin salir y con motivo.
$e                  = $restock( $id );
$e['agenda']->rules = array();
$e['notify']->inventory_changed( $scope, $id );
seg02_check( null === $e['notify']->before_send( $scope, $id ), 'sin política no sale' );
seg02_check( 'rule_disabled' === $e['agenda']->rows[ $id ]['reason'], 'motivo visible' );

/**
 * Interés ya agendado. El permiso simulado sigue concedido en todo momento.
 *
 * @return array<string,mixed>
 */
$interest = static function () use ( $scope, $thread, $id ): array {
	$clock              = new Seg02Clock();
	$watches            = new Seg02Watches();
	$store              = new Seg02Agenda();
	$catalog            = new Seg02Catalog();
	$catalog->available = false;
	$list               = new InterestList( $watches, $catalog, $clock, static fn(): bool => true );
	$request            = array( 'identity_id' => $id, 'thread_id' => $thread, 'product_id' => 10 );
	$row                = $list->register( $scope, $request, 'constancia' );
	$catalog->available = true;
	$notify             = new NotifyInterested( $watches, $catalog, $clock, new ScheduleFollowup( $store, $clock, new ContactPolicy() ), $list, static fn(): bool => true );
	$notify->published( $scope, 10 );
	return compact( 'watches', 'store', 'catalog', 'list', 'request', 'row', 'notify' );
};

// Lista de interés: mismo cierre.
list( 'store' => $store, 'row' => $row, 'notify' => $interested ) = $interest();
seg02_check( null !== $interested->before_send( $scope, $row['id'] ), 'interés sale' );
seg02_check( 'released' === $interested->finished( $scope, $row['id'], 'failed' ), 'interés rechazado' );
seg02_check( null !== $interested->before_send( $scope, $row['id'] ), 'interés reintenta' );
seg02_check( 'sent' === $interested->finished( $scope, $row['id'], 'sent' ), 'interés conciliado' );
$interested->published( $scope, 10 );
seg02_check( null === $interested->before_send( $scope, $row['id'] ) && 1 === count( $store->rows ), 'una vez por persona y producto' );

// Baja o compra con el envío en curso: un fallo no reabre el interés; un acuse o una duda no lo repiten.
$outcomes = array( 'failed' => 'released', 'aborted' => 'released', 'sent' => 'sent', 'ambiguous' => 'uncertain' );
foreach ( array( 'purchase' => 'commerce_changed', 'withdrawal' => 'permission_missing' ) as $reason => $job_reason ) {
	foreach ( $outcomes as $outcome => $expected ) {
		$e     = $interest();
		$rid   = $e['row']['id'];
		$label = 'interés ' . $reason . ' + ' . $outcome;
		seg02_check( null !== $e['notify']->before_send( $scope, $rid ), $label . ': sale' );
		$e['notify']->close( $scope, $rid, $reason );
		seg02_check( 'notified' === $e['watches']->rows[ $rid ]['status'], $label . ': sin cambio de estado en curso' );
		seg02_check( $expected === $e['notify']->finished( $scope, $rid, $outcome ), $label . ': respuesta' );
		$job = array_values( $e['store']->rows )[0];
		if ( 'released' === $expected ) {
			seg02_check( $reason === $e['watches']->rows[ $rid ]['status'], $label . ': cerrada con su motivo' );
			seg02_check( 'cancelled' === $job['status'] && $job_reason === $job['reason'], $label . ': trabajo cancelado' );
		} else {
			seg02_check( 'notified' === $e['watches']->rows[ $rid ]['status'] && $expected === $job['status'], $label . ': sigue avisada' );
		}
		seg02_check( null === $e['notify']->before_send( $scope, $rid ), $label . ': no vuelve a salir' );
		$e['notify']->published( $scope, 10 );
		seg02_check( 1 === count( $e['store']->rows ), $label . ': no se reagenda' );
	}
}

// Un permiso nuevo reabre sin arrastrar el cierre anterior: el siguiente rechazo vuelve a admitir reintento.
$e   = $interest();
$rid = $e['row']['id'];
$e['notify']->before_send( $scope, $rid );
$e['notify']->close( $scope, $rid, 'withdrawal' );
$e['notify']->finished( $scope, $rid, 'failed' );
$e['catalog']->available = false;
$e['list']->register( $scope, $e['request'], 'constancia-nueva' );
$e['catalog']->available = true;
$e['notify']->published( $scope, 10 );
seg02_check( null !== $e['notify']->before_send( $scope, $rid ), 'interés reabierto sale' );
seg02_check( 'released' === $e['notify']->finished( $scope, $rid, 'failed' ), 'interés reabierto rechazado' );
seg02_check( null !== $e['notify']->before_send( $scope, $rid ), 'interés reabierto reintenta' );

// La baja real cancela el trabajo retenido en la agenda antes de que responda el proveedor.
foreach ( array( 'failed', 'aborted', 'sent', 'ambiguous' ) as $outcome ) {
	$e      = $interest();
	$rid    = $e['row']['id'];
	$label  = 'baja con trabajo cancelado + ' . $outcome;
	$reject = 'failed' === $outcome || 'aborted' === $outcome;
	seg02_check( null !== $e['notify']->before_send( $scope, $rid ), $label . ': sale' );
	$jid                                 = array_key_first( $e['store']->rows );
	$e['store']->rows[ $jid ]['status'] = 'cancelled';
	$e['store']->rows[ $jid ]['reason'] = 'consent_withdrawn';
	$e['notify']->close( $scope, $rid, 'withdrawal' );
	seg02_check( 'not_held' === $e['notify']->finished( $scope, $rid, $outcome ), $label . ': respuesta' );
	seg02_check( ( $reject ? 'withdrawal' : 'notified' ) === $e['watches']->rows[ $rid ]['status'], $label . ': estado' );
	// Un rechazo tardío, tras un éxito o una duda, no cambia nada.
	$e['notify']->finished( $scope, $rid, 'failed' );
	seg02_check( ( $reject ? 'withdrawal' : 'notified' ) === $e['watches']->rows[ $rid ]['status'], $label . ': estable' );
	seg02_check( null === $e['notify']->before_send( $scope, $rid ), $label . ': no se reenvía' );
	$e['notify']->published( $scope, 10 );
	seg02_check( 1 === count( $e['store']->rows ), $label . ': no se reagenda' );
	// Con un permiso nuevo solo se reabre lo que no llegó a salir.
	$e['catalog']->available = false;
	$e['list']->register( $scope, $e['request'], 'constancia-nueva' );
	$e['catalog']->available = true;
	$e['notify']->published( $scope, 10 );
	seg02_check( ( $reject ? 2 : 1 ) === $e['watches']->rows[ $rid ]['gen'], $label . ': generación' );
	seg02_check( ( $reject ? 2 : 1 ) === count( $e['store']->rows ), $label . ': trabajos' );
	seg02_check( $reject === ( null !== $e['notify']->before_send( $scope, $rid ) ), $label . ': salida tras permiso nuevo' );
}

// ------------------------------------------------------------------ cupo semanal en el almacén real

/** Devuelve siempre el mismo trabajo y anota las sentencias. No ejecuta SQL. */
final class Seg02AgendaDb extends wpdb {
	/** @var array<string,mixed> */
	public array $job = array();
	/** @var list<string> */
	public array $log = array();
	public function prepare( string $sql, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			static function ( array $match ) use ( $args, &$i ): string {
				$value = $args[ $i++ ];
				return '%d' === $match[0] ? (string) (int) $value : "'" . $value . "'";
			},
			$sql
		);
	}
	public function get_var( string $sql ): string {
		return str_contains( $sql, 'CONNECTION_ID' ) ? '7' : '1';
	}
	public function get_results( string $sql, string $mode ): array {
		return array( $this->job );
	}
	public function query( string $sql ): int {
		$this->log[] = $sql;
		return 1;
	}
}

/**
 * Agenda real con un trabajo retenido.
 *
 * @return array{0:Seg02AgendaDb,1:ScheduleFollowup,2:string}
 */
$held = static function () use ( $scope, $thread ): array {
	$job_id  = '77777777-7777-4777-8777-777777777777';
	$vault   = new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) );
	$payload = array( 'id' => $job_id, 'thread_id' => $thread, 'purpose' => 'replenish', 'reason' => 'draft', 'rules_version' => 1 );
	$db      = new Seg02AgendaDb();
	$db->job = array(
		'id'             => $job_id,
		'thread_id'      => $thread,
		'state'          => 'held',
		'version'        => '2',
		'last_reason'    => 'allowed',
		'payload_cipher' => $vault->encrypt( json_encode( $payload, JSON_THROW_ON_ERROR ), 'followup:' . hash( 'sha256', 'outreach:1:1:whatsapp' ) . ':' . $job_id ),
		'result_ref'     => '1',
	);
	$store   = new BSC\Chat\Infrastructure\Db\FollowupStore(
		$db,
		new BSC\Chat\Infrastructure\Db\UnitOfWork( $db ),
		$vault,
		static fn(): string => 'cuenta-sintetica',
		static fn(): array => array(),
		0
	);
	return array( $db, new ScheduleFollowup( $store, new Seg02Clock(), new ContactPolicy() ), $job_id );
};
$writes = static fn( Seg02AgendaDb $db, string $table ): array => array_values( array_filter( $db->log, static fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_bsc_chat_' . $table ) ) );

list( $db, $agenda, $job_id ) = $held();
seg02_check( 'sent' === $agenda->settle( $scope, $job_id, 'sent' ), 'almacén: envío conciliado' );
seg02_check( 1 === count( $writes( $db, 'jobs' ) ) && str_contains( $writes( $db, 'jobs' )[0], "state='done'" ), 'almacén: trabajo cerrado' );
seg02_check( 1 === count( $writes( $db, 'events' ) ) && str_contains( $writes( $db, 'events' )[0], 'occurred_at=UTC_TIMESTAMP(6)' ), 'el cupo se cuenta desde el envío' );

list( $db, $agenda, $job_id ) = $held();
$agenda->cancel_restock( $scope, $job_id, 'withdrawal' );
seg02_check( 1 === count( $writes( $db, 'jobs' ) ) && str_contains( $writes( $db, 'jobs' )[0], "state='cancelled'" ), 'almacén: trabajo cancelado' );
seg02_check( 1 === count( $writes( $db, 'events' ) ) && ! str_contains( $writes( $db, 'events' )[0], 'occurred_at' ), 'cancelar no renueva la fecha del cupo' );

// ------------------------------------------------------------------ cumpleaños

$person   = str_repeat( 'a', 64 );
$identity = '00000000-0000-4000-8000-000000000001';
$crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) );
$consents = new class() implements ConsentStore {
	public ?Consent $current = null;
	public function assert_version( array $scope, int $version ): void {}
	public function transaction( callable $operation ): mixed {
		return $operation();
	}
	public function list( array $scope ): array {
		return array();
	}
	public function latest( array $scope, string $purpose ): ?Consent {
		return $this->current;
	}
	public function append( array $scope, Consent $consent, ?string $evidence ): void {
		$this->current = $consent;
	}
};
$db     = new wpdb();
$key    = bin2hex( $crypto->fingerprint( 'cuenta-sintetica', 'account:whatsapp' ) );
$db->rows = array(
	array(
		'identity_id'    => $identity,
		'thread_id'      => $thread,
		'team_id'        => 1,
		'state'          => 'bot',
		'profile_cipher' => $crypto->encrypt( '["cuenta-sintetica","remitente"]', 'identity:' . $identity ),
		'subject_key'    => $crypto->fingerprint( 'remitente', 'subject:whatsapp:' . $key ),
	),
);
$consent = static function ( string $state, int $version ) use ( $consents, $db, $crypto, $identity ): void {
	$consents->current = new Consent( $identity, 'whatsapp', 'marketing', $version, $state, 'test', 'v1', new DateTimeImmutable() );
	$db->proof         = $crypto->encrypt( 'prueba', 'consent:' . $identity . ':marketing:' . $version );
};
$consent( 'granted', 1 );
$facts = new CommercialContactFacts(
	$db,
	$crypto,
	$consents,
	static fn(): string => 'cuenta-sintetica',
	static fn(): array => array( 'purchased' => false, 'issue_open' => false ),
	static fn(): string => $person,
	1
);

$reservations = new class() implements ContactReservations {
	public array $rows = array();
	public function claim( string $key, string $channel, string $token, string $person ): string {
		$row = $this->rows[ $key ] ?? null;
		if ( null !== $row && 'released' !== $row['state'] ) {
			return match ( $row['state'] ) {
				'sent'      => self::SENT,
				'reconcile' => self::RECONCILE,
				default     => self::HELD,
			};
		}
		$this->rows[ $key ] = array( 'token' => $token, 'state' => 'held' );
		return self::WON;
	}
	public function recent( array $persons, string $except_key, int $days ): bool {
		return false;
	}
	public function settle( string $key, string $token, string $state ): bool {
		if ( ( $this->rows[ $key ]['token'] ?? null ) !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		return true;
	}
	public function expire_stale( int $seconds ): int {
		return 0;
	}
};
$copy = new class() implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		$text = (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $template . '.md' );
		foreach ( $variables as $name => $value ) {
			$text = str_replace( '{{' . $name . '}}', $value, $text );
		}
		return trim( $text );
	}
};

$birthday  = (object) array( 'month' => 12, 'day' => 18, 'chat_year' => '', 'marks' => 0 );
$bday_time = new Seg02Clock();
$ledger    = array(
	'birthday'      => static fn(): array => array( 'state' => 'valid', 'month' => $birthday->month, 'day' => $birthday->day ),
	'subject'       => static fn(): array => array( 'email' => SEG02_EMAIL, 'person' => $person, 'aliases' => array() ),
	'benefit'       => static fn(): array => array(
		'email_year' => '',
		'chat_year'  => $birthday->chat_year,
		'coupon'     => array(
			'code' => 'CUMPLE-PRUEBA1', 'year' => $bday_time->now()->format( 'Y' ), 'source' => 'birthday', 'email' => SEG02_EMAIL,
			'user' => 7, 'expires_at' => $bday_time->at + 7 * 86400, 'limit' => 1, 'used' => 0,
		),
	),
	'save_birthday' => static fn(): bool => false,
	'mark_chat'     => static function ( int $user, int $year ) use ( $birthday ): bool {
		$birthday->chat_year = (string) $year;
		++$birthday->marks;
		return true;
	},
	'owner'         => static fn(): int => 7,
);
$plan = static fn( string $rule = PlanBirthday::FEB29_ON_FEB28 ): PlanBirthday => new PlanBirthday( $ledger, $reservations, $facts, $copy, $bday_time, $rule );

// Doble cron: el segundo proceso cede; un rechazo libera y reintenta; un solo contacto y una sola marca.
$first  = $plan();
$second = $plan();
$a      = $first->before_send( 7, $thread );
seg02_check( 'send' === $a['status'], 'los hechos comerciales admiten el motivo birthday' );
seg02_check( 'contact_busy' === $second->before_send( 7, $thread )['reason'], 'doble cron en curso' );
seg02_check( 'released' === $first->finished( $a, 'failed' ) && 0 === $birthday->marks, 'rechazo: sin marca' );
$b = $second->before_send( 7, $thread );
seg02_check( 'send' === $b['status'] && 'sent' === $second->finished( $b, 'sent' ) && 1 === $birthday->marks, 'reintento y acuse' );
seg02_check( 'already_sent' === $plan()->before_send( 7, $thread )['reason'], 'un premio anual' );

// Retiro de permiso: no sale aunque haya cupón.
$birthday->chat_year = '';
$reservations->rows  = array();
$consent( 'withdrawn', 2 );
seg02_check( 'withdrawn' === $plan()->before_send( 7, $thread )['reason'] && array() === $reservations->rows, 'retiro de permiso' );
$consent( 'granted', 3 );

// 29 de febrero en año común y bisiesto, con cada regla.
$birthday->month = 2;
$birthday->day   = 29;
foreach (
	array(
		array( '2027-02-28T17:00:00Z', PlanBirthday::FEB29_ON_FEB28, 'send' ),
		array( '2027-02-28T17:00:00Z', PlanBirthday::FEB29_ON_MAR1, 'skip' ),
		array( '2027-03-01T17:00:00Z', PlanBirthday::FEB29_ON_MAR1, 'send' ),
		array( '2027-03-01T17:00:00Z', PlanBirthday::FEB29_ON_FEB28, 'skip' ),
		array( '2028-02-29T17:00:00Z', PlanBirthday::FEB29_ON_FEB28, 'send' ),
		array( '2028-02-29T17:00:00Z', PlanBirthday::FEB29_ON_MAR1, 'send' ),
		array( '2028-02-28T17:00:00Z', PlanBirthday::FEB29_ON_FEB28, 'skip' ),
	) as $case
) {
	$reservations->rows  = array();
	$birthday->chat_year = '';
	$bday_time->at       = ( new DateTimeImmutable( $case[0] ) )->getTimestamp();
	seg02_check( $case[2] === $plan( $case[1] )->before_send( 7, $thread )['status'], '29 de febrero ' . $case[0] . ' ' . $case[1] );
}

// Sin política aprobada para el 29 de febrero el módulo no se construye.
try {
	$plan( '' );
	seg02_check( false, 'debía rechazar la regla vacía' );
} catch ( InvalidArgumentException $error ) {
	seg02_check( 'invalid_feb29_rule' === $error->getMessage(), 'motivo de regla ausente' );
}
echo "SEG02 OK\n";
