<?php
/**
 * Dobles en memoria compartidos por las pruebas del lote 12. Sin red, sin MySQL y sin WordPress.
 * Los datos son sintéticos. Lo que decide (programador, agenda, política, árbitro) es el código real.
 */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Ports\CampaignBacklog;
use BSC\Chat\Ports\CampaignEditor;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\FollowupStore;

const L12_SCOPE = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );

function l12_check( bool $ok, string $what ): void {
	if ( ! $ok ) { throw new RuntimeException( 'fallo: ' . $what ); }
}

/** Ejecuta y exige un rechazo con ese código. */
function l12_rejects( callable $run, string $reason, string $what ): void {
	try {
		$run();
	} catch ( OperationRejected $rejected ) {
		l12_check( $rejected->reason === $reason, $what . ' (llegó ' . $rejected->reason . ')' );
		return;
	}
	l12_check( false, $what . ' (no rechazó)' );
}

/** Instante de una fecha y hora de Bogotá. */
function l12_at( string $local ): int {
	return ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
}

function l12_uuid( int $n ): string {
	return sprintf( '%08d-0000-4000-8000-%012d', $n, $n );
}

final class L12Clock implements Clock {
	public function __construct( public int $time ) {}
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '@' . $this->time ); }
}

/** Campañas, audiencia y directorio. Conserva su estado aunque se reconstruyan los casos de uso (reinicio). */
final class L12Campaigns implements CampaignStore, CampaignEditor, CampaignBacklog {
	/** @var array<string,Campaign> */
	public array $campaigns = array();
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $members = array();
	/** @var array<string,array{thread_id:string,customer_id:int,marketing:bool,asked_at:int}> */
	public array $directory = array();

	public function transaction( callable $run ): mixed { return $run(); }

	/** Da de alta una persona sintética autorizada y devuelve su identidad. */
	public function person( int $customer ): string {
		$id                     = l12_uuid( 1000 + $customer );
		$this->directory[ $id ] = array(
			'thread_id'   => l12_uuid( 2000 + $customer ),
			'customer_id' => $customer,
			'marketing'   => true,
			'asked_at'    => 0,
		);
		return $id;
	}

	public function insert( Campaign $campaign ): void {
		if ( isset( $this->campaigns[ $campaign->id ] ) ) { throw new OperationRejected( 'conflict' ); }
		$this->campaigns[ $campaign->id ] = $campaign;
	}

	public function update( Campaign $next, int $expected_version ): void {
		$current = $this->campaigns[ $next->id ] ?? throw new OperationRejected( 'not_found' );
		if ( $current->version !== $expected_version ) { throw new OperationRejected( 'conflict' ); }
		$this->campaigns[ $next->id ] = $next;
	}

	public function revise( Campaign $next, int $expected_version ): void { $this->update( $next, $expected_version ); }

	public function find( array $scope, string $id, bool $lock = false ): ?Campaign {
		$found = $this->campaigns[ $id ] ?? null;
		return null !== $found && $found->team === $scope['team'] && $found->account === $scope['account'] ? $found : null;
	}

	public function list( array $scope, ?string $state, int $limit ): array {
		$out = array_filter( $this->campaigns, static fn( Campaign $c ): bool => $c->team === $scope['team'] && ( null === $state || $c->state === $state ) );
		return array_slice( array_values( $out ), 0, $limit );
	}

	public function unsettled( array $scope ): array {
		$stopped = array_filter( $this->campaigns, static fn( Campaign $c ): bool => $c->team === $scope['team'] && in_array( $c->state, array( Campaign::PAUSED, Campaign::CANCELLED ), true ) );
		return array_values( array_filter( array_keys( $stopped ), fn( string $id ): bool => array() !== $this->members( $scope, $id, 'scheduled' ) ) );
	}

	public function people( array $scope, int $limit, ?int $asked_since = null, ?array $only = null ): array {
		$out = array();
		foreach ( $this->directory as $id => $row ) {
			if ( ! $row['marketing'] || ( null !== $asked_since && $row['asked_at'] < $asked_since ) || ( null !== $only && ! in_array( $id, $only, true ) ) ) { continue; }
			$out[] = array( 'identity_id' => $id, 'thread_id' => $row['thread_id'], 'customer_id' => $row['customer_id'] );
		}
		return array_slice( $out, 0, $limit );
	}

	public function replace_members( array $scope, string $campaign_id, array $people, int $now ): int {
		$this->members[ $campaign_id ] = array();
		foreach ( $people as $person ) {
			$this->members[ $campaign_id ][ $person['identity_id'] ] = $person + array( 'state' => 'pending', 'reason' => null, 'job_id' => null );
		}
		return count( $this->members[ $campaign_id ] );
	}

	public function members( array $scope, string $campaign_id, ?string $state = null ): array {
		$rows = array_values( $this->members[ $campaign_id ] ?? array() );
		return null === $state ? $rows : array_values( array_filter( $rows, static fn( array $row ): bool => $row['state'] === $state ) );
	}

	public function mark_member( array $scope, string $campaign_id, string $identity_id, string $state, ?string $reason, ?string $job_id, int $now ): void {
		$this->members[ $campaign_id ][ $identity_id ] = array_merge(
			$this->members[ $campaign_id ][ $identity_id ],
			array( 'state' => $state, 'reason' => $reason, 'job_id' => $job_id )
		);
	}

	/** Campaña con audiencia armada para todas las personas autorizadas del directorio. */
	public function ready( int $n, int $send_at, int $now ): Campaign {
		$campaign = Campaign::create( l12_uuid( 3000 + $n ), 2, 1, 'Campaña sintética ' . $n, new Segment( Segment::LAPSED, 60 ), 'Hola. Responde BAJA para no recibir más.', $send_at, 7, $now );
		$this->insert( $campaign );
		$size  = $this->replace_members( L12_SCOPE, $campaign->id, $this->people( L12_SCOPE, 500 ), $now );
		$ready = $campaign->with_audience( $now, $size );
		$this->update( $ready, $campaign->version );
		return $ready;
	}

	public function member( string $campaign_id, string $identity_id ): array { return $this->members[ $campaign_id ][ $identity_id ]; }
}

/** Agenda en memoria. La evidencia permite todo salvo lo que la prueba cambie por hilo. */
final class L12Followups implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $jobs = array();
	/** @var array<string,array<string,mixed>> */
	public array $facts = array();
	public function transaction( callable $run ): mixed { return $run(); }
	public function find( array $scope, string $id ): ?array { return $this->jobs[ $id ] ?? null; }
	public function jobs( array $scope, array $query ): array { return array( 'items' => array_values( $this->jobs ) ); }
	public function rules( array $scope ): array { return array( 'version' => 1, 'cart_enabled' => true ); }
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void { $this->jobs[ $job['id'] ] = $job; }
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->jobs as $job ) {
			if ( $job['command_key'] === $key ) { return $job; }
		}
		return null;
	}
	public function evidence( array $scope, array $job ): array {
		return array_merge(
			array(
				'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true, 'withdrawn' => false,
				'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true, 'contact_available' => true,
				'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true, 'person_linked' => true, 'promotion_count_7d' => 0,
			),
			$this->facts[ $job['thread_id'] ] ?? array()
		);
	}
	/** Trabajos todavía vivos de un hilo. */
	public function live( string $thread ): array {
		return array_values( array_filter( $this->jobs, static fn( array $job ): bool => $job['thread_id'] === $thread && in_array( $job['status'], array( 'scheduled', 'held' ), true ) ) );
	}
}

/** Libro de reservas compartido entre canales, con la misma semántica que el puerto. */
final class L12Reservations implements ContactReservations {
	/** @var array<string,array{channel:string,token:string,person:string,state:string,at:int}> */
	public array $rows = array();
	public function __construct( private Clock $clock ) {}
	public function claim( string $key, string $channel, string $token, string $person ): string {
		$row = $this->rows[ $key ] ?? null;
		if ( null !== $row && 'released' !== $row['state'] ) {
			return match ( $row['state'] ) { 'sent' => self::SENT, 'reconcile' => self::RECONCILE, default => self::HELD };
		}
		$this->rows[ $key ] = array( 'channel' => $channel, 'token' => $token, 'person' => $person, 'state' => 'held', 'at' => $this->clock->now()->getTimestamp() );
		return self::WON;
	}
	public function recent( array $persons, string $except_key, int $days ): bool {
		$since = $this->clock->now()->getTimestamp() - $days * 86400;
		foreach ( $this->rows as $key => $row ) {
			if ( $key !== $except_key && 'released' !== $row['state'] && $row['at'] > $since && in_array( $row['person'], $persons, true ) ) { return true; }
		}
		return false;
	}
	public function settle( string $key, string $token, string $state ): bool {
		if ( ( $this->rows[ $key ]['token'] ?? null ) !== $token ) { return false; }
		$this->rows[ $key ]['state'] = $state;
		return true;
	}
	public function expire_stale( int $seconds ): int { return 0; }
	/** Instantes de lo enviado, reservado o incierto de una persona. */
	public function history( string $person ): array {
		return array_values( array_map( static fn( array $row ): int => $row['at'], array_filter( $this->rows, static fn( array $row ): bool => $row['person'] === $person && 'released' !== $row['state'] ) ) );
	}
}
