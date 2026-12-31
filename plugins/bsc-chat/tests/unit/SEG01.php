<?php
/**
 * SEG01 · Recuperar compra y recompra sin duplicar (lado del chat). Sin base, sin red, sin envíos.
 *
 * Comprueba que la reserva del chat respeta la evidencia opcional del registro compartido de recuperaciones del tema:
 * un pedido ya recuperado por otro canal no se repite, uno en curso espera, y una recompra no sale con una recuperación
 * abierta. Sin esa evidencia (tema apagado) el resultado es el mismo de antes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
define( 'ARRAY_A', 'ARRAY_A' );

// Dobles mínimos de WordPress para CommercialContactFacts, iguales a los de OUT99.
function get_userdata( int $id ): ?object {
	return 7 === $id ? (object) array( 'user_email' => 'seg01@example.invalid' ) : null;
}
class wpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public array $rows        = array( array( 'identity_id' => '00000000-0000-0000-0000-000000000001', 'thread_id' => 'thread', 'team_id' => 1, 'state' => 'bot' ) );
	public string $expected_key = '';
	public string $proof        = '';
	private bool $matched       = false;
	public function prepare( string $sql, mixed ...$args ): string {
		if ( str_starts_with( $sql, 'SELECT i.id' ) ) {
			$this->matched = $this->expected_key === $args[2] && 1 === $args[3];
		}
		return $sql;
	}
	public function get_results( string $sql, string $mode ): array {
		return $this->matched ? $this->rows : array();
	}
	public function get_var( string $sql ): string {
		return $this->proof;
	}
}

/** Respuesta configurable del registro del tema; `null` simula el tema sin la función (apagado). */
$GLOBALS['seg01_ledger'] = array();
$GLOBALS['seg01_calls']  = array();
function bsc_recovery_contact_facts( string $purpose, array $aliases, int $origin_order_id = 0 ) {
	$GLOBALS['seg01_calls'][] = array( $purpose, count( $aliases ), $origin_order_id );
	if ( $GLOBALS['seg01_ledger'] instanceof Throwable ) {
		throw $GLOBALS['seg01_ledger'];
	}
	return $GLOBALS['seg01_ledger'];
}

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

use BSC\Chat\Application\Outreach\PlanReorder;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CommercialContactFacts;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;

$passed = 0;
function seg01_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		echo 'FAIL ' . $label . PHP_EOL;
		exit( 1 );
	}
	echo 'PASS ' . $label . PHP_EOL;
	++$GLOBALS['passed'];
}

/** Reservas en memoria: una por clave, con el mismo contrato que la tabla. */
$reservations = new class() implements ContactReservations {
	/** @var array<string,array{state:string,token:string}> */
	public array $rows = array();
	public int $claims = 0;
	public function claim( string $key, string $channel, string $token, string $person ): string {
		++$this->claims;
		$row = $this->rows[ $key ] ?? null;
		if ( null === $row || 'released' === $row['state'] ) {
			$this->rows[ $key ] = array( 'state' => 'held', 'token' => $token );
			return self::WON;
		}
		return match ( $row['state'] ) {
			'sent'      => self::SENT,
			'reconcile' => self::RECONCILE,
			default     => self::HELD,
		};
	}
	public function recent( array $persons, string $except_key, int $days ): bool {
		return false;
	}
	public function settle( string $key, string $token, string $state ): bool {
		if ( ( $this->rows[ $key ]['token'] ?? '' ) !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		return true;
	}
	public function expire_stale( int $seconds ): int {
		return 0;
	}
};

/** Evidencia base autorizada, más lo que diga el registro. */
$facts = new class() implements ContactFacts {
	/** @var array<string,mixed> */
	public array $extra = array();
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return array( 'authorized' => true, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false ) + $this->extra;
	}
};

$person  = str_repeat( 'a', 64 );
$subject = array( 'email' => 'seg01@example.invalid', 'user_id' => 7, 'origin_at' => 100, 'origin_order_id' => 41 );
$engine  = new ReserveContact( $reservations, $facts );

// 1. Sin evidencia del registro: el comportamiento previo, intacto.
seg01_check( ReserveContact::RESERVED === $engine->reserve( 'cart:' . $person . ':2026-W10', 'whatsapp', $subject ), 'Sin registro compartido la reserva sigue igual' );
seg01_check( 'sent' === $engine->finish( 'cart:' . $person . ':2026-W10', 'whatsapp', 'sent' ), 'El envío cierra la reserva como enviada' );

// 2. El mismo pedido ya se recuperó por correo en otra semana: el chat no repite y libera lo que tomó.
$facts->extra = array( 'object_sent' => true );
$claims_before = $reservations->claims;
seg01_check( ReserveContact::ALREADY_SENT === $engine->reserve( 'cart:' . $person . ':2026-W12', 'whatsapp', $subject ), 'Pedido ya recuperado por otro canal: no hay segundo aviso' );
seg01_check( $reservations->claims === $claims_before, 'La negativa ocurre antes de reservar: nada queda tomado' );

// 3. Otro canal está enviando ese mismo pedido: espera, no duplica.
$facts->extra = array( 'object_busy' => true );
seg01_check( ReserveContact::TAKEN === $engine->reserve( 'cart:' . $person . ':2026-W13', 'whatsapp', $subject ), 'Pedido en curso por otro canal: espera' );

// 4. Recompra con una recuperación abierta: queda bloqueada, sin cancelar el trabajo.
$facts->extra = array( 'recovery_open' => true );
seg01_check( ReserveContact::RECOVERY_OPEN === $engine->reserve( 'repurchase:' . $person . ':2026-W13', 'whatsapp', $subject ), 'Recompra bloqueada mientras hay una recuperación abierta' );
$why = PlanReorder::from_reserve( ReserveContact::RECOVERY_OPEN );
seg01_check( 'blocked' === $why['status'] && 'recovery_open' === $why['reason'] && null === $why['cancel'], 'La recompra espera: no se cancela ni se marca como enviada' );

// 5. Una recuperación abierta que aparece entre la primera lectura y la reserva gana la carrera y libera lo tomado.
$switch = new class( $facts ) implements ContactFacts {
	public int $calls = 0;
	public function __construct( private object $inner ) {}
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		++$this->calls;
		$this->inner->extra = 1 === $this->calls ? array() : array( 'recovery_open' => true );
		return $this->inner->facts( $purpose, $person, $channel, $subject );
	}
};
$racing = new ReserveContact( $reservations, $switch );
$ref    = 'repurchase:' . $person . ':2026-W14';
seg01_check( ReserveContact::RECOVERY_OPEN === $racing->reserve( $ref, 'whatsapp', $subject ), 'Recuperación abierta durante la reserva: la recompra cede' );
seg01_check( 'released' === ( $reservations->rows[ ReserveContact::key( $ref ) ]['state'] ?? '' ), 'La reserva de la recompra queda liberada, no enviada' );

// 6. Evidencia dudosa del registro: se bloquea como fallo técnico, nunca como permiso.
$facts->extra = array( 'recovery_open' => 'yes' );
seg01_check( ReserveContact::ERROR === $engine->reserve( 'repurchase:' . $person . ':2026-W15', 'whatsapp', $subject ), 'Evidencia mal formada del registro: error temporal' );

// 7. Reintento tras una interrupción: la reserva ganada y no cerrada no se vuelve a ganar desde otro proceso.
$facts->extra = array();
$ref          = 'cart:' . $person . ':2026-W16';
$first        = new ReserveContact( $reservations, $facts );
$second       = new ReserveContact( $reservations, $facts );
seg01_check( ReserveContact::RESERVED === $first->reserve( $ref, 'whatsapp', $subject ), 'Primera ejecución reserva' );
seg01_check( ReserveContact::TAKEN === $second->reserve( $ref, 'email', $subject ), 'Ejecución concurrente por otro canal: cede' );
seg01_check( 'sent' === $first->finish( $ref, 'whatsapp', 'sent' ) && ReserveContact::ALREADY_SENT === $second->reserve( $ref, 'whatsapp', $subject ), 'Reintento después del envío: ya enviado, sin duplicar' );

// 8. CommercialContactFacts suma la evidencia del tema solo si existe, y la valida.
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
$db      = new wpdb();
$account = 'account1';
$crypto  = new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) );
$id      = '00000000-0000-0000-0000-000000000001';
$consents->current = new Consent( $id, 'whatsapp', 'marketing', 1, 'granted', 'test', 'v1', new DateTimeImmutable() );
$db->proof         = $crypto->encrypt( 'prueba', 'consent:' . $id . ':marketing:1' );
$db->expected_key  = bin2hex( $crypto->fingerprint( $account, 'account:whatsapp' ) );
$db->rows[0]['profile_cipher'] = $crypto->encrypt( '["account1","sender1"]', 'identity:' . $id );
$db->rows[0]['subject_key']    = $crypto->fingerprint( 'sender1', 'subject:whatsapp:' . $db->expected_key );
$commercial = new CommercialContactFacts(
	$db,
	$crypto,
	$consents,
	static fn() => $account,
	static fn() => array( 'purchased' => false, 'issue_open' => false ),
	static fn() => $person,
	1
);
$alias = str_repeat( 'b', 64 );
$base  = array( 'email' => 'seg01@example.invalid', 'user_id' => 7, 'origin_at' => 100, 'origin_order_id' => 41, 'aliases' => array( $alias ) );

$GLOBALS['seg01_ledger'] = array();
$read = $commercial->facts( 'cart', $person, 'whatsapp', $base );
seg01_check( true === $read['authorized'] && ! array_key_exists( 'object_sent', $read ), 'Registro apagado: la evidencia del chat no cambia' );
seg01_check( array( 'cart', 2, 41 ) === end( $GLOBALS['seg01_calls'] ), 'Al registro solo viajan el motivo, claves seudónimas y el pedido de origen' );

$GLOBALS['seg01_ledger'] = array( 'object_sent' => true, 'object_busy' => false, 'recovery_open' => false, 'email' => 'x' );
$read = $commercial->facts( 'cart', $person, 'whatsapp', $base );
seg01_check( true === $read['object_sent'] && ! isset( $read['email'] ), 'Registro encendido: se suma solo la evidencia conocida' );
$real = new ReserveContact( $reservations, $commercial );
seg01_check( ReserveContact::ALREADY_SENT === $real->reserve( 'cart:' . $person . ':2026-W20', 'whatsapp', $base ), 'De punta a punta: el pedido recuperado por correo no se repite por WhatsApp' );

$GLOBALS['seg01_ledger'] = array( 'recovery_open' => true );
seg01_check( ReserveContact::RECOVERY_OPEN === $real->reserve( 'repurchase:' . $person . ':2026-W20', 'whatsapp', $base ), 'De punta a punta: recompra por WhatsApp espera a la recuperación abierta' );

$GLOBALS['seg01_ledger'] = array( 'object_sent' => 1 );
seg01_check( ReserveContact::ERROR === $real->reserve( 'cart:' . $person . ':2026-W21', 'whatsapp', $base ), 'Respuesta inválida del registro: error temporal, no contacto' );

$GLOBALS['seg01_ledger'] = new RuntimeException( 'ledger_down' );
seg01_check( ReserveContact::ERROR === $real->reserve( 'cart:' . $person . ':2026-W22', 'whatsapp', $base ), 'Registro caído: no se contacta' );

echo "SEG01 OK ({$passed} comprobaciones)\n";
