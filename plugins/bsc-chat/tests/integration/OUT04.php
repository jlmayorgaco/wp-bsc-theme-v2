<?php
/**
 * Recuperar cotización, carrito o intento fallido (OUT04).
 *
 * Dominio y aplicación reales (`RecoverCart`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact`); la agenda, las reservas, la
 * evidencia, el pedido, el catálogo y la fuente son dobles en memoria con datos sintéticos. Cada escenario construye su propio
 * entorno, así que la lista corre directa e invertida con el mismo resultado y no deja residuos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\RecoverCart;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\RecoverySource;
use BSC\Chat\Ports\ReplyComposer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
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

/** Reloj controlado. */
final class O4Clock implements Clock {
	public int $at = 1797595200; // 2026-12-18T12:00:00Z.
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . $this->at );
	}
}

/** Agenda en memoria. */
final class O4Store implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	/** @var array<string,mixed> */
	public array $facts = array();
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
		return array( 'version' => 1, 'cart_enabled' => true );
	}
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void {
		$this->rows[ $job['id'] ] = $job;
	}
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->rows as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}
	public function evidence( array $scope, array $job ): array {
		return $this->facts;
	}
}

/** Reservas en memoria con la semántica del almacén real. */
final class O4Reservations implements ContactReservations {
	/** @var array<string,array{token:string,state:string,person:string}> */
	public array $rows = array();
	public bool $recent = false;
	public function claim( string $key, string $channel, string $token, string $person ): string {
		$row = $this->rows[ $key ] ?? null;
		if ( null !== $row && 'released' !== $row['state'] ) {
			return match ( $row['state'] ) {
				'sent'      => self::SENT,
				'reconcile' => self::RECONCILE,
				default     => self::HELD,
			};
		}
		$this->rows[ $key ] = array( 'token' => $token, 'state' => 'held', 'person' => $person );
		return self::WON;
	}
	public function recent( array $persons, string $except_key, int $days ): bool {
		return $this->recent;
	}
	public function settle( string $key, string $token, string $state ): bool {
		if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['token'] !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		return true;
	}
	public function expire_stale( int $seconds ): int {
		return 0;
	}
}

/** Evidencia de la persona, editable. */
final class O4Facts implements ContactFacts {
	/** @var array<string,mixed> */
	public array $now = array( 'authorized' => true, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	public bool $throw = false;
	public int $reads = 0;
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		++$this->reads;
		if ( $this->throw ) {
			throw new RuntimeException( 'down' );
		}
		return $this->now;
	}
}

/** Pedido y cobro, editables. */
final class O4Paid implements PaidLedger {
	public array $order = array( 'status' => 'failed', 'paid' => false, 'payment_review' => false );
	public int $progress = 0;
	/** @var list<string> */
	public array $reviews = array();
	public function order( int $order_id ): ?array {
		return array_merge(
			array( 'gateway' => 'wompi', 'status' => 'pending', 'paid' => false, 'currency' => 'COP', 'total_cents' => 1, 'paid_cents' => null, 'transaction_id' => '', 'approved_id' => '', 'stock_review' => false, 'payment_review' => false, 'number' => '1', 'cart_id' => '', 'cart_version' => 0, 'thread_id' => '' ),
			$this->order
		);
	}
	public function payment_in_progress( int $order_id ): int {
		return $this->progress;
	}
	public function row( int $order_id ): ?array {
		return null;
	}
	public function verify( int $order_id, string $key ): string {
		return self::MISSING;
	}
	public function review( int $order_id, string $reason ): void {
		$this->reviews[] = $order_id . ':' . $reason;
	}
	public function pending( int $limit, int $days ): array {
		return array();
	}
}

/** Catálogo con precio y disponibilidad editables. */
final class O4Catalog implements Catalog {
	public int $price = 8500000;
	public bool $available = true;
	public bool $exists = true;
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return $this->exists ? o4_offer( $this->price, $this->available ) : null;
	}
}

/** Origen editable. */
final class O4Source implements RecoverySource {
	/** @var array<string,mixed>|null */
	public ?array $candidate = null;
	/** @var array<string,true> */
	public array $reminded = array();
	public ?string $link = 'https://bsc.example/chat/' . '0123456789abcdef';
	public int $links = 0;
	public int $reads = 0;
	public bool $throw = false;
	/** Cambia el mundo mientras se crea el enlace: el worker ya tiene la reserva. */
	public ?Closure $during_link = null;
	public function candidate( array $scope, string $thread_id ): ?array {
		++$this->reads;
		if ( $this->throw ) {
			throw new RuntimeException( 'down' );
		}
		return $this->candidate;
	}
	public function reminded( string $cart_id, int $version, string $kind ): bool {
		return isset( $this->reminded[ $cart_id . $version . $kind ] );
	}
	public function mark_reminded( string $cart_id, int $version, string $kind ): void {
		$this->reminded[ $cart_id . $version . $kind ] = true;
	}
	public function link( array $scope, string $thread_id, string $cart_id, int $version ): ?string {
		++$this->links;
		if ( null !== $this->during_link ) {
			( $this->during_link )();
		}
		return $this->link;
	}
}

/** Plantilla real del módulo, con el mismo control de marcadores que `MarkdownReplies`. */
final class O4Copy implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		if ( 'reminder' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/reminder.md' );
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, array( 'total', 'previous', 'url' ), true ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$text = str_replace( '{{' . $name . '}}', $value, $text );
		}
		if ( str_contains( $text, '{{' ) ) {
			throw new InvalidArgumentException( 'missing_placeholder' );
		}
		return trim( $text );
	}
}

/**
 * Oferta sintética.
 *
 * @param int  $price Centavos.
 * @param bool $available Disponible.
 */
function o4_offer( int $price, bool $available ): ProductOffer {
	return new ProductOffer( 10, null, '50ml', 'bodega', $available, new Money( $price, 'COP' ), 'Sérum 50 ml', 'https://bsc.example/producto' );
}

/**
 * Comprueba una condición.
 *
 * @param bool   $condition Resultado.
 * @param string $label Qué se comprobó.
 */
function o4_expect( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'OUT04: ' . $label );
	}
}

/**
 * Entorno nuevo.
 *
 * @return array<string,mixed>
 */
function o4_env(): array {
	$e                 = array();
	$e['clock']        = new O4Clock();
	$e['store']        = new O4Store();
	$e['store']->facts = array(
		'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true, 'withdrawn' => false,
		'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true, 'contact_available' => true,
		'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true, 'person_linked' => true, 'promotion_count_7d' => 0,
	);
	$e['res']          = new O4Reservations();
	$e['facts']        = new O4Facts();
	$e['paid']         = new O4Paid();
	$e['catalog']      = new O4Catalog();
	$e['source']       = new O4Source();
	$e['sw']           = (object) array( 'on' => true );
	$e['scope']        = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
	$e['thread']       = '22222222-2222-2222-2222-222222222222';
	$e['person']       = hash( 'sha256', 'persona-sintetica' );
	$sw                = $e['sw'];
	$agenda            = new ScheduleFollowup( $e['store'], $e['clock'], new ContactPolicy() );
	$e['agenda']       = $agenda;
	$e['recover']      = new RecoverCart(
		$e['source'], $e['catalog'], $e['clock'], $e['store'], $agenda, new ReserveContact( $e['res'], $e['facts'] ),
		$e['facts'], $e['paid'], new O4Copy(), static fn(): bool => $sw->on
	);
	return $e;
}

/**
 * Origen por defecto: cotización de dos líneas de 85.000 con fecha pedida o carrito abandonado.
 *
 * @param array<string,mixed> $e Entorno.
 * @param array<string,mixed> $over Cambios.
 */
function o4_candidate( array &$e, array $over = array() ): void {
	$now                   = $e['clock']->at;
	$e['source']->candidate = array_merge(
		array(
			'cart'            => new Cart( 'cart-1', $e['thread'], 1, array( new CartLine( o4_offer( 8500000, true ), 2 ) ) ),
			'wanted_at'       => 0,
			'abandoned_at'    => $now - 600,
			'expires_at'      => $now + 30 * 86400,
			'order_id'        => 0,
			'person'          => $e['person'],
			'aliases'         => array( $e['person'] ),
			'email'           => 'ana@example.com',
			'user_id'         => 0,
			'origin_at'       => $now - 3600,
			'origin_order_id' => 0,
		),
		$over
	);
}

/** @param array<string,mixed> $e Entorno. */
function o4_open_jobs( array $e ): int {
	$n = 0;
	foreach ( $e['store']->rows as $job ) {
		if ( in_array( $job['status'], array( 'scheduled', 'held' ), true ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $e Entorno. */
function o4_held( array $e ): int {
	return count( array_filter( $e['res']->rows, static fn( array $r ): bool => 'held' === $r['state'] ) );
}

$tests = array();

$tests['quote_normal'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e, array( 'wanted_at' => $e['clock']->at + 2 * 86400 ) );
	$plan = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'scheduled' === $plan['status'] && 'quote' === $plan['kind'] && 1 === count( $e['store']->rows ), 'quote draft' );
	o4_expect( 'draft' === array_values( $e['store']->rows )[0]['reason'], 'borrador' );
	o4_expect( $plan === $e['recover']->schedule( $e['scope'], $e['thread'] ), 'schedule idempotente' );
	$lines = array( new CartLine( o4_offer( 8500000, true ), 2 ) );
	o4_expect( RecoverCart::matches_cart( new Cart( 'cart-1', $e['thread'], 1, $lines ), $plan['job_id'] ), 'trabajo ligado al carrito original' );
	o4_expect( ! RecoverCart::matches_cart( new Cart( 'cart-1', $e['thread'], 2, $lines ), $plan['job_id'] ), 'no heredar el trabajo de otra versión' );
	o4_expect( ! RecoverCart::matches_cart( new Cart( 'cart-1', 'otro', 1, $lines ), $plan['job_id'] ), 'no heredar el trabajo de otro hilo' );
	o4_expect( 1 === count( $e['store']->rows ), 'un solo trabajo' );
	o4_expect( 'not_due' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'antes de la fecha no sale' );
	o4_expect( 0 === $e['source']->links && 0 === o4_held( $e ), 'sin enlace ni reserva antes de tiempo' );
	$e['clock']->at += 2 * 86400 + 5;
	$send = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'send' === $send['status'] && ! $send['changed'], 'sale' );
	o4_expect( str_contains( $send['text'], '$170.000' ) && str_contains( $send['text'], 'https://bsc.example/chat/' ), 'importe vigente y enlace' );
	o4_expect( ! str_contains( $send['text'], '{{' ) && ! str_contains( $send['text'], 'Antes' ), 'sin marcadores ni aviso de cambio' );
	o4_expect( 1 === o4_held( $e ), 'reserva tomada' );
	o4_expect( 'sent' === $e['recover']->finished( $send, 'sent' ), 'cierre enviado' );
	o4_expect( 'cancelled' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'una sola vez' );
	o4_expect( 1 === $e['source']->links, 'un solo enlace' );
};

$tests['quote_changed'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e, array( 'wanted_at' => $e['clock']->at + 3600 ) );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 3700;
	$e['catalog']->price = 9000000;
	$send = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'send' === $send['status'] && $send['changed'] && 'total_changed' === $send['reason'], 'cambio detectado' );
	o4_expect( 18000000 === $send['total_cents'], 'total vigente' );
	o4_expect( 17000000 === $send['previous_cents'], 'total guardado' );
	o4_expect( str_contains( $send['text'], '$170.000' ) && str_contains( $send['text'], '$180.000' ) && str_contains( $send['text'], 'cambió' ), 'informa los dos importes' );
	$e['recover']->finished( $send, 'failed' );
	o4_expect( 0 === o4_held( $e ), 'liberada' );
};

$tests['quote_dates'] = static function (): void {
	foreach ( array( 'far' => 9 * 86400, 'past' => -86400 ) as $label => $delta ) {
		$e = o4_env();
		o4_candidate( $e, array( 'wanted_at' => $e['clock']->at + $delta ) );
		$plan = $e['recover']->schedule( $e['scope'], $e['thread'] );
		o4_expect( 'cancelled' === $plan['status'] && 'date_invalid' === $plan['reason'] && array() === $e['store']->rows, 'fecha ' . $label );
	}
	$e = o4_env();
	o4_candidate( $e, array( 'wanted_at' => $e['clock']->at + 86400, 'expires_at' => $e['clock']->at + 3600 ) );
	o4_expect( 'date_invalid' === $e['recover']->schedule( $e['scope'], $e['thread'] )['reason'], 'después de la vigencia' );
	$e = o4_env();
	o4_candidate( $e, array( 'wanted_at' => $e['clock']->at + 86400, 'expires_at' => $e['clock']->at - 1 ) );
	o4_expect( 'expired' === $e['recover']->schedule( $e['scope'], $e['thread'] )['reason'], 'vencida' );
};

$tests['cart_abandoned'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e, array( 'abandoned_at' => $e['clock']->at ) );
	$plan = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'scheduled' === $plan['status'] && 'cart' === $plan['kind'], 'carrito' );
	o4_expect( gmdate( 'Y-m-d\TH:i:s\Z', $e['clock']->at + 3600 ) === $plan['due_at'], 'espera de una hora' );
	o4_expect( 'not_due' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'aún no' );
	$e['clock']->at += 3601;
	$send = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'send' === $send['status'] && str_contains( $send['text'], 'carrito' ), 'sale con texto de carrito' );
	$e['recover']->finished( $send, 'sent' );
	o4_expect( 'cancelled' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'una vez' );
	// Intento fallido: pedido fallido sin cobro en curso se trata como carrito.
	$e = o4_env();
	o4_candidate( $e, array( 'order_id' => 77 ) );
	o4_expect( 'scheduled' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'intento fallido recordable' );
};

$tests['paid_cancels'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 1 === o4_open_jobs( $e ), 'borrador' );
	o4_candidate( $e, array( 'order_id' => 77 ) );
	$e['paid']->order = array( 'status' => 'processing', 'paid' => true );
	$r = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'paid' === $r['reason'] && 0 === o4_open_jobs( $e ), 'pago confirmado cancela' );
	$e['clock']->at += 4000;
	$s = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $s['status'] && 0 === $e['source']->links && 0 === o4_held( $e ) && array() === $e['paid']->reviews, 'no sale ni verifica' );
	$e['paid']->order = array( 'status' => 'cancelled', 'paid' => false );
	o4_expect( 'closed' === $e['recover']->schedule( $e['scope'], $e['thread'] )['reason'], 'pedido cerrado' );
};

$tests['uncertain_payment'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_candidate( $e, array( 'order_id' => 77 ) );
	$e['paid']->progress = $e['clock']->at - 60;
	$r = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'verify' === $r['status'] && 'payment' === $r['kind'], 'pasa a verificación' );
	o4_expect( array( '77:payment_uncertain' ) === $e['paid']->reviews, 'una asesora lo revisa' );
	o4_expect( 0 === o4_open_jobs( $e ), 'se cancela el recordatorio' );
	$e['clock']->at += 4000;
	$s = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'verify' === $s['status'] && 0 === $e['source']->links && 0 === o4_held( $e ), 'sin segundo cobro: ni enlace ni reserva ni mensaje' );
	foreach ( array( array( 'status' => 'pending', 'payment_review' => true ), array( 'status' => 'on-hold' ), array( 'status' => 'raro' ) ) as $order ) {
		$e['paid']->progress = 0;
		$e['paid']->order    = $order;
		o4_expect( 'verify' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'incierto: ' . $order['status'] );
	}
	$e['paid']->order    = array( 'status' => 'failed' );
	$e['paid']->progress = 0;
	$e['paid']->reviews  = array();
	o4_expect( 'cancelled' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'] && 0 === $e['source']->links, 'sin cobro en curso el trabajo cancelado no revive' );
};

$tests['purchase_other_channel'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['facts']->now['purchased'] = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'purchased' === $r['reason'], 'compra posterior cancela' );
	o4_expect( 0 === o4_open_jobs( $e ) && 0 === $e['source']->links, 'trabajo cancelado, sin enlace' );
	// La compra llega entre la agenda y la reserva: gana la segunda lectura de ReserveContact.
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['facts']->now['purchased'] = true;
	$e['store']->facts['purchased'] = false; // La agenda aún no la ve.
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'purchased' === $r['reason'] && 0 === o4_held( $e ), 'compra vista por la reserva' );
	// La agenda sí la ve.
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['store']->facts['purchased'] = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 0 === o4_held( $e ) && 0 === $e['source']->links, 'compra vista por la agenda' );
};

$tests['withdrawal'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['facts']->now['withdrawn'] = true;
	$r = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'withdrawn' === $r['reason'] && array() === $e['store']->rows, 'sin borrador tras la baja' );
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['facts']->now['withdrawn'] = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'withdrawn' === $r['reason'] && 0 === o4_open_jobs( $e ) && 0 === o4_held( $e ), 'baja antes de salir' );
};

$tests['no_authorization'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['facts']->now['authorized'] = false;
	$r = $e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'] && array() === $e['store']->rows, 'sin permiso no hay borrador' );
	$e['facts']->now['authorized'] = true;
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['facts']->now['authorized'] = false;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'] && 0 === $e['source']->links && 0 === o4_held( $e ), 'permiso retirado antes de salir' );
	$e['store']->facts['authorized'] = false;
	$e['facts']->now['authorized']   = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'], 'permiso que la agenda no ve' );
	// Cerrado ante duda: lecturas rotas o evidencia incompleta.
	$e = o4_env();
	o4_candidate( $e );
	$e['facts']->now = array( 'authorized' => true );
	o4_expect( 'error' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'] && array() === $e['store']->rows, 'evidencia incompleta' );
	$e['facts']->now   = array( 'authorized' => 'yes', 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	o4_expect( 'error' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'valores no booleanos' );
	$e['facts']->now   = array( 'authorized' => true, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	$e['facts']->throw = true;
	o4_expect( 'error' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'lectura que falla' );
};

$tests['open_issue'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['facts']->now['issue_open'] = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'attention_pending' === $r['reason'] && 0 === o4_held( $e ) && 1 === o4_open_jobs( $e ), 'incidencia bloquea sin cancelar' );
	$e['facts']->now['issue_open'] = false;
	o4_expect( 'send' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'al cerrarse sale' );
};

$tests['cross_channel'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$ref  = 'cart:' . $e['person'] . ':2026-W51';
	$mail = new ReserveContact( $e['res'], $e['facts'] );
	o4_expect( ReserveContact::RESERVED === $mail->reserve( $ref, 'email', array( 'origin_at' => $e['clock']->at - 1, 'aliases' => array( $e['person'] ) ) ), 'el correo reserva' );
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'contact_busy' === $r['reason'] && 0 === $e['source']->links, 'el correo va en curso: el chat cede' );
	$mail->finish( $ref, 'email', 'sent' );
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'cancelled' === $r['status'] && 'contact_reserved' === $r['reason'] && 0 === o4_open_jobs( $e ), 'el correo ya salió: se omite' );
	// Otra promoción de la persona en siete días.
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$e['res']->recent = true;
	$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'blocked' === $r['status'] && 'weekly_limit' === $r['reason'] && 0 === o4_held( $e ) && 0 === $e['source']->links, 'tope de siete días' );
	// Un envío anterior incierto sigue en conciliación.
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$first = $e['recover']->before_send( $e['scope'], $e['thread'] );
	$e['recover']->finished( $first, 'ambiguous' );
	o4_expect( 'cancelled' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'ambiguo: no se repite' );
	o4_expect( 'reconcile' === array_values( $e['res']->rows )[0]['state'], 'queda en conciliación' );
};

$tests['unavailable'] = static function (): void {
	foreach ( array( 'sold_out', 'gone' ) as $mode ) {
		$e = o4_env();
		o4_candidate( $e );
		$e['recover']->schedule( $e['scope'], $e['thread'] );
		$e['clock']->at += 4000;
		'gone' === $mode ? $e['catalog']->exists = false : $e['catalog']->available = false;
		$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
		o4_expect( 'cancelled' === $r['status'] && 'unavailable' === $r['reason'] && 0 === o4_held( $e ) && 0 === $e['source']->links && 0 === o4_open_jobs( $e ), 'sin disponibilidad ' . $mode );
	}
};

$tests['concurrent'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$second = new RecoverCart( $e['source'], $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['paid'], new O4Copy(), static fn(): bool => true );
	$a      = $e['recover']->before_send( $e['scope'], $e['thread'] );
	$b      = $second->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'send' === $a['status'] && 'blocked' === $b['status'] && 'contact_busy' === $b['reason'], 'un solo ganador' );
	o4_expect( 'not_held' === $second->finished( $a, 'sent' ), 'otro proceso no cierra la reserva ajena' );
	o4_expect( 'sent' === $e['recover']->finished( $a, 'sent' ), 'el titular sí' );
	o4_expect( 'not_held' === $e['recover']->finished( $a, 'sent' ), 'cierre repetido' );
};

$tests['send_outcomes'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['clock']->at += 4000;
	$a = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'released' === $e['recover']->finished( $a, 'failed' ) && array() === $e['source']->reminded, 'fallo: se libera y no se marca' );
	$b = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'send' === $b['status'], 'se reintenta' );
	o4_expect( 'released' === $e['recover']->finished( $b, 'aborted' ), 'abandonado se libera' );
	$c = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'reconcile' === $e['recover']->finished( $c, 'ambiguous' ) && 1 === count( $e['source']->reminded ), 'ambiguo concilia y marca' );
	o4_expect( 'not_held' === $e['recover']->finished( array( 'status' => 'blocked' ), 'sent' ), 'sin envío no hay cierre' );
	// Enlace ausente o inseguro: la reserva se devuelve.
	foreach ( array( null, 'http://bsc.example/x', 'https://bsc.example/<x>', 'https://bsc.example/a b' ) as $bad ) {
		$e = o4_env();
		o4_candidate( $e );
		$e['recover']->schedule( $e['scope'], $e['thread'] );
		$e['clock']->at += 4000;
		$e['source']->link = $bad;
		$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
		o4_expect( 'blocked' === $r['status'] && 'link_unavailable' === $r['reason'] && 0 === o4_held( $e ), 'enlace malo liberado' );
		$e['source']->link = 'https://bsc.example/ok';
		o4_expect( 'send' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'luego sale' );
	}
};

$tests['off_and_errors'] = static function (): void {
	$e = o4_env();
	o4_candidate( $e );
	$e['sw']->on = false;
	$s = $e['recover']->schedule( $e['scope'], $e['thread'] );
	$b = $e['recover']->before_send( $e['scope'], $e['thread'] );
	o4_expect( 'off' === $s['status'] && 'off' === $b['status'] && 0 === $e['source']->reads && array() === $e['store']->rows, 'apagado: inerte' );
	$e['sw']->on = true;
	$e['source']->throw = true;
	o4_expect( 'error' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'] && 'error' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'lectura rota es error' );
	$e['source']->throw     = false;
	$e['source']->candidate = null;
	o4_expect( 'none' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'nada que recuperar' );
	o4_expect( 'none' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'], 'nada que enviar' );
	o4_candidate( $e );
	o4_expect( 'none' === $e['recover']->before_send( $e['scope'], $e['thread'] )['status'] && 'not_scheduled' === $e['recover']->before_send( $e['scope'], $e['thread'] )['reason'], 'sin borrador no sale' );
	foreach ( array( 'person' => 'x', 'origin_at' => 'hoy', 'order_id' => '1' ) as $field => $value ) {
		o4_candidate( $e, array( $field => $value ) );
		o4_expect( 'none' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'origen mal formado ' . $field );
	}
	o4_candidate( $e, array( 'abandoned_at' => 0 ) );
	o4_expect( 'none' === $e['recover']->schedule( $e['scope'], $e['thread'] )['status'], 'sin motivo' );
};

$tests['template'] = static function (): void {
	$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/reminder.md' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $text, $m );
	o4_expect( array() === array_diff( array_unique( $m[1] ), array( 'total', 'previous', 'url' ) ), 'solo los tres marcadores' );
	foreach ( array( 'quote', 'quote_changed', 'cart', 'cart_changed' ) as $section ) {
		o4_expect( 1 === preg_match( '/^@@ ' . $section . '\s*$/m', $text ), 'sección ' . $section );
	}
	o4_expect( ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ) && 1 === preg_match( '//u', $text ), 'texto plano' );
	// El script de copy (tools/build-bsc-chat-copy.cjs) debe registrar la fuente; mientras no lo haga, el catálogo real la rechaza.
	foreach ( array( 'quote_changed', 'cart_changed' ) as $section ) {
		preg_match( '/@@ ' . $section . '\R(.*?)(?=\R@@|\z)/s', $text, $part );
		o4_expect( str_contains( $part[1], '{{previous}}' ) && str_contains( $part[1], '{{total}}' ), $section . ' trae los dos importes' );
	}
};

$tests['isolation'] = static function (): void {
	// Dos hilos del mismo equipo no se mezclan: el trabajo es estable por hilo, versión y motivo.
	$e = o4_env();
	o4_candidate( $e );
	$other = '33333333-3333-3333-3333-333333333333';
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	$e['recover']->schedule( $e['scope'], $other );
	o4_expect( 2 === count( $e['store']->rows ), 'un trabajo por hilo' );
	o4_candidate( $e, array( 'cart' => new Cart( 'cart-1', $e['thread'], 2, array( new CartLine( o4_offer( 8500000, true ), 1 ) ) ) ) );
	$e['recover']->schedule( $e['scope'], $e['thread'] );
	o4_expect( 3 === count( $e['store']->rows ), 'nueva versión, nuevo trabajo' );
};

$tests['change_while_composing'] = static function (): void {
	// CNX01: el cambio llega después de reservar y antes de entregar al transporte.
	$cases = array(
		'baja'               => array( static function ( array $e ): void { $e['facts']->now['withdrawn'] = true; }, 'cancelled', 'withdrawn' ),
		'compra'             => array( static function ( array $e ): void { $e['facts']->now['purchased'] = true; }, 'cancelled', 'purchased' ),
		'incidencia'         => array( static function ( array $e ): void { $e['facts']->now['issue_open'] = true; }, 'blocked', 'attention_pending' ),
		'atencion en agenda' => array( static function ( array $e ): void { $e['store']->facts['human_clear'] = false; }, 'blocked', 'attention_pending' ),
		'interruptor'        => array( static function ( array $e ): void { $e['sw']->on = false; }, 'off', 'off' ),
	);
	foreach ( $cases as $label => $case ) {
		$e = o4_env();
		o4_candidate( $e );
		$e['recover']->schedule( $e['scope'], $e['thread'] );
		$e['clock']->at += 4000;
		$e['source']->during_link = static function () use ( $e, $case ): void {
			$case[0]( $e );
		};
		$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
		o4_expect( $case[1] === $r['status'] && $case[2] === $r['reason'] && ! isset( $r['text'] ), 'no sale: ' . $label );
		o4_expect( 1 === $e['source']->links && 0 === o4_held( $e ) && array() === $e['source']->reminded, 'reserva devuelta: ' . $label );
	}
};

$tests['order_changes_while_composing'] = static function (): void {
	// CNX01: la evidencia sigue sin ver compra; el pedido ligado o el carrito cambian mientras se compone.
	// Cada caso: pedido de origen, cambio, estado, motivo, estado final del trabajo.
	$cases = array(
		'origen pagado'   => array(
			77,
			static function ( array $e ): void { $e['paid']->order = array( 'status' => 'processing', 'paid' => true ); },
			'cancelled', 'paid', 'cancelled',
		),
		'cobro en curso'  => array(
			77,
			static function ( array $e ): void { $e['paid']->progress = $e['clock']->at; },
			'verify', 'payment_uncertain', 'cancelled',
		),
		'pedido nuevo'    => array(
			0,
			static function ( array $e ): void { $e['source']->candidate['order_id'] = 88; },
			'blocked', 'order_changed', 'held',
		),
		'carrito version' => array(
			0,
			static function ( array $e ): void {
				$e['source']->candidate['cart'] = new Cart( 'cart-1', $e['thread'], 2, array( new CartLine( o4_offer( 8500000, true ), 1 ) ) );
			},
			'cancelled', 'commerce_changed', 'cancelled',
		),
		// `state()` responde `stop` sin conocer el trabajo retenido: debe cerrarse igual.
		'carrito desaparece' => array(
			0,
			static function ( array $e ): void { $e['source']->candidate = null; },
			'none', 'nothing_to_recover', 'cancelled',
		),
		'version nueva pagada' => array(
			0,
			static function ( array $e ): void {
				$e['source']->candidate['cart']     = new Cart( 'cart-1', $e['thread'], 2, array( new CartLine( o4_offer( 8500000, true ), 1 ) ) );
				$e['source']->candidate['order_id'] = 88;
				$e['paid']->order                   = array( 'status' => 'processing', 'paid' => true );
			},
			'cancelled', 'paid', 'cancelled',
		),
	);
	foreach ( $cases as $label => $case ) {
		$e = o4_env();
		o4_candidate( $e, array( 'order_id' => $case[0] ) );
		$plan = $e['recover']->schedule( $e['scope'], $e['thread'] );
		$e['clock']->at += 4000;
		$e['source']->during_link = static function () use ( $e, $case ): void {
			$case[1]( $e );
		};
		$r = $e['recover']->before_send( $e['scope'], $e['thread'] );
		o4_expect( $case[2] === $r['status'] && $case[3] === $r['reason'] && ! isset( $r['text'] ), 'no sale: ' . $label );
		o4_expect( false === $e['facts']->now['purchased'] && 1 === $e['source']->links, 'cambio tardío sin compra en la evidencia: ' . $label );
		o4_expect( 0 === o4_held( $e ) && array() === $e['source']->reminded, 'reserva devuelta y sin marca: ' . $label );
		o4_expect( $case[4] === $e['store']->rows[ $plan['job_id'] ]['status'], 'trabajo: ' . $label );
	}
};

$tests['agenda_closes'] = static function (): void {
	// CNX01: la respuesta del transporte llega a la agenda; un enviado no queda retenido para siempre.
	foreach ( array( 'sent' => 'sent', 'ambiguous' => 'uncertain', 'failed' => 'held' ) as $outcome => $status ) {
		$e = o4_env();
		o4_candidate( $e );
		$plan = $e['recover']->schedule( $e['scope'], $e['thread'] );
		$e['clock']->at += 4000;
		$send = $e['recover']->before_send( $e['scope'], $e['thread'] );
		$e['recover']->finished( $send, $outcome );
		o4_expect( $status === $e['store']->rows[ $plan['job_id'] ]['status'], 'agenda tras ' . $outcome );
		o4_expect( 'not_held' === $e['recover']->finished( $send, 'sent' ) && $status === $e['store']->rows[ $plan['job_id'] ]['status'], 'cierre repetido ' . $outcome );
	}
};

$order = array_keys( $tests );
foreach ( array( $order, array_reverse( $order ) ) as $run ) {
	foreach ( $run as $name ) {
		$tests[ $name ]();
	}
}
echo "OUT04 OK\n";
