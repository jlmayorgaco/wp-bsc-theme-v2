<?php
/**
 * VT16: reloj fijo, tres clientas, dos canales (correo del tema y chat) y siete días. Árbitro, reservas, cumpleaños, recompra,
 * programador y agenda reales; los libros son dobles en memoria y el transporte no envía nada.
 */
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/support/Lote12Doubles.php';

use BSC\Chat\Application\Outreach\ArbitrateSend;
use BSC\Chat\Application\Outreach\DispatchContacts;
use BSC\Chat\Application\Outreach\PlanBirthday;
use BSC\Chat\Application\Outreach\PlanReorder;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\FrequencyCap;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ReplyComposer;

const VT16_SECRET = 'secreto-sintetico-vt16';

final class Vt16Facts implements ContactFacts {
	/** @var array<string,array<string,bool>> Por `motivo|persona`. */
	public array $by = array();
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return ( $this->by[ $purpose . '|' . $person ] ?? array() ) + array( 'authorized' => true, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	}
}
final class Vt16Copy implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		$names = 'birthday' === $template ? array( 'greeting' ) : array( 'repeat', 'repeat_partial', 'nothing_left', 'unavailable', 'deferred', 'notice' );
		return implode( "\n", array_map( static fn( string $n ): string => '@@ ' . $n . "\nTexto sintético.", $names ) );
	}
}
final class Vt16Catalog implements Catalog {
	public bool $available = true;
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return new ProductOffer( $product_id, $variation_id, $variant_key, 'woocommerce', $this->available, new Money( 5000000, 'COP' ), 'Producto sintético', 'https://example.invalid/p' );
	}
}

$start  = l12_at( '2027-11-22 10:00' ); // Lunes; el viernes 26 es Black Friday.
$clock  = new L12Clock( $start );
$person = static fn( int $c ): string => hash( 'sha256', 'vt16-persona-' . $c );
$email  = static fn( int $c ): string => 'persona' . $c . '@example.invalid';

// Tres clientas: dos en tratamiento y una en control, según el reparto real de la campaña.
$rule  = new ControlGroup( VT16_SECRET, 5000 );
$sorted = array( 'treated' => array(), 'control' => array() );
for ( $c = 1; $c <= 60; ++$c ) {
	$sorted[ $rule->holds_out( l12_uuid( 3001 ), ControlGroup::customer_key( $c ) ) ? 'control' : 'treated' ][] = $c;
}
l12_check( count( $sorted['treated'] ) >= 2 && count( $sorted['control'] ) >= 1, 'el fixture reparte tres clientas' );
list( $a, $b ) = $sorted['treated'];
$held          = $sorted['control'][0];

$book      = new L12Reservations( $clock );
$facts     = new Vt16Facts();
$followups = new L12Followups();
$campaigns = new L12Campaigns();
foreach ( array( $a, $b, $held ) as $c ) {
	$campaigns->person( $c );
}
$agenda   = new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) );
$friday   = l12_at( '2027-11-26 10:00' );
$campaign = $campaigns->ready( 1, $friday, $clock->time );
$planner  = new ScheduleCampaign(
	$campaigns,
	$followups,
	$agenda,
	$clock,
	static fn(): array => array(),
	$rule,
	null,
	static fn( array $m ): string => array() === $book->history( $person( $m['customer_id'] ) ) ? '' : 'weekly_limit'
);
$planner->schedule( L12_SCOPE, $campaign->id );
l12_check( $planner->held_out( L12_SCOPE, $campaign->id, $held ) && 2 === count( $followups->jobs ), 'la campaña agenda a dos y reserva el control' );

$marked   = 0;
$birthday = static function () use ( &$book, $facts, $clock, $person, $email, &$marked ): PlanBirthday {
	$ledger = array(
		'birthday'      => static fn( int $u ): array => array( 'state' => 'valid', 'month' => 11, 'day' => 22 ),
		'subject'       => static fn( int $u ): array => array( 'email' => $email( $u ), 'person' => $person( $u ), 'aliases' => array() ),
		'benefit'       => static fn( int $u ): array => array(
			'email_year' => '',
			'chat_year'  => '',
			'coupon'     => array( 'code' => 'CUMPLE-SINTETICO', 'year' => '2027', 'source' => 'birthday', 'email' => $email( $u ), 'user' => $u, 'expires_at' => $clock->time + 864000, 'limit' => 1, 'used' => 0 ),
		),
		'save_birthday' => static fn(): bool => false,
		'mark_chat'     => static function () use ( &$marked ): bool {
			++$marked;
			return true;
		},
		'owner'         => static fn( string $thread ): int => (int) substr( $thread, 5 ),
	);
	return new PlanBirthday( $ledger, $book, $facts, new Vt16Copy(), $clock, PlanBirthday::FEB29_ON_FEB28 );
};

// Candidatos con la última comprobación propia de cada origen.
$cart = static function ( int $c ) use ( &$book, $facts, $clock, $person, $email ): array {
	return array(
		'ref'    => 'cart-' . $c,
		'source' => 'cart',
		'class'  => FrequencyCap::MARKETING,
		'person' => $person( $c ),
		'due_at' => $clock->time,
		'claim'  => static function () use ( $book, $facts, $clock, $person, $email, $c ): array {
			$reserve = new ReserveContact( $book, $facts );
			$ref     = 'cart:' . $person( $c ) . ':' . PlanReorder::period( $clock->time );
			$answer  = $reserve->reserve( $ref, 'whatsapp', array( 'email' => $email( $c ), 'user_id' => $c, 'origin_at' => $clock->time - 7200 ) );
			if ( ReserveContact::RESERVED !== $answer ) {
				return array( 'status' => ReserveContact::PURCHASED === $answer ? 'cancelled' : 'done', 'reason' => $answer );
			}
			return array( 'status' => 'send', 'finish' => static fn( string $outcome ): string => $reserve->finish( $ref, 'whatsapp', $outcome ) );
		},
	);
};
$greet = static function ( int $c ) use ( $birthday, $clock, $person ): array {
	return array(
		'ref'    => 'birthday-' . $c,
		'source' => 'birthday',
		'class'  => FrequencyCap::MARKETING,
		'person' => $person( $c ),
		'due_at' => $clock->time,
		'claim'  => static function () use ( $birthday, $c ): array {
			$plan   = $birthday();
			$result = $plan->before_send( $c, 'hilo-' . $c );
			return 'send' === $result['status'] ? array( 'status' => 'send', 'finish' => static fn( string $outcome ): string => $plan->finished( $result, $outcome ) ) : $result;
		},
	);
};
$promo = static function ( int $c ) use ( $planner, $campaign, $clock, $person ): array {
	return array(
		'ref'      => 'campaign-' . $c,
		'source'   => 'campaign',
		'class'    => FrequencyCap::MARKETING,
		'person'   => $person( $c ),
		'campaign' => $campaign->id,
		'due_at'   => $clock->time,
		'claim'    => static fn(): array => array( 'status' => 'skip', 'reason' => 'campaign_uses_its_own_job' ),
	) + ( $planner->held_out( L12_SCOPE, $campaign->id, $c ) ? array( 'excluded' => 'control_group' ) : array() );
};

$sent     = array();
$outcomes = array( 'cart-' . $a => 'ambiguous' );
// El control ya quedó decidido al programar: el árbitro no vuelve a sortear (0 puntos).
$dispatch = static function () use ( $clock, &$book, &$sent, $outcomes ): DispatchContacts {
	return new DispatchContacts(
		new ArbitrateSend( new FrequencyCap( 1, 7 ), new ControlGroup( VT16_SECRET, 0 ) ),
		$clock,
		static function ( array $candidate ) use ( &$sent, $outcomes ): string {
			$sent[] = $candidate['ref'];
			return $outcomes[ $candidate['ref'] ] ?? 'sent';
		},
		static fn( string $who, int $now ): array => $book->history( $who )
	);
};

// Día 1: el correo del tema ya recordó el carrito de B; después coinciden los motivos del chat.
$theme = new ReserveContact( $book, $facts );
$mail  = 'cart:' . $person( $b ) . ':' . PlanReorder::period( $clock->time );
l12_check( ReserveContact::RESERVED === $theme->reserve( $mail, 'email', array( 'email' => $email( $b ), 'user_id' => $b, 'origin_at' => $clock->time - 7200 ) ), 'el correo reserva primero' );
$theme->finish( $mail, 'email', 'sent' );

$day = static fn(): array => array( $cart( $a ), $greet( $a ), $promo( $a ), $cart( $b ), $greet( $b ), $promo( $held ) );
$one = $dispatch()->run( $day() );
l12_check( array( 'cart-' . $a ) === $sent, 'una sola acción: el carrito de A' );
l12_check( 'ambiguous' === $one[ 'cart-' . $a ]['outcome'], 'resultado incierto' );
l12_check( 'one_action_per_person' === $one[ 'birthday-' . $a ]['reason'] && 'one_action_per_person' === $one[ 'campaign-' . $a ]['reason'], 'las coincidencias de A no salen' );
l12_check( 'weekly_limit' === $one[ 'cart-' . $b ]['reason'] && 'skip' === $one[ 'birthday-' . $b ]['outcome'], 'el correo ya contactó a B' );
l12_check( 'excluded:control_group' === $one[ 'campaign-' . $held ]['reason'], 'el control no recibe' );

// Repetir el trabajo o perder el acuse no reenvía.
$dispatch()->run( $day() );
$again = $cart( $a )['claim']();
l12_check( array( 'cart-' . $a ) === $sent && ReserveContact::RECONCILE === $again['reason'], 'lo incierto queda para conciliar' );

// Días 2 a 7: las mismas personas no reciben otra promoción; el viernes la campaña respeta el tope compartido.
for ( $d = 1; $d <= 6; ++$d ) {
	$clock->time = $start + $d * 86400;
	$dispatch()->run( $day() );
	$planner->advance( L12_SCOPE, $campaign->id );
}
l12_check( array( 'cart-' . $a ) === $sent, 'siete días, una acción' );
foreach ( array( $a, $b ) as $c ) {
	l12_check( 'weekly_limit' === $campaigns->member( $campaign->id, l12_uuid( 1000 + $c ) )['reason'], 'la campaña del viernes no repite' );
}
l12_check( 'control_group' === $campaigns->member( $campaign->id, l12_uuid( 1000 + $held ) )['reason'], 'el control termina sin mensajes' );

// Conciliación: cada contacto tiene fila cerrada y cada intento de transporte está en ellas.
$states = array_count_values( array_column( $book->rows, 'state' ) );
l12_check( ! isset( $states['held'] ) && 1 === ( $states['sent'] ?? 0 ) && 1 === ( $states['reconcile'] ?? 0 ) && 2 === count( $book->rows ), 'un correo enviado y un chat por conciliar' );
l12_check( array() === array_filter( $followups->jobs, static fn( array $job ): bool => in_array( $job['status'], array( 'scheduled', 'held' ), true ) ), 'no quedan trabajos vivos' );

// Si el carrito ya se compró, gana el siguiente motivo permitido, una sola vez.
$clock->time = $start;
$book        = new L12Reservations( $clock );
$facts->by[ 'cart|' . $person( $a ) ] = array( 'purchased' => true );
$sent = array();
$two  = $dispatch()->run( array( $cart( $a ), $greet( $a ) ) );
l12_check( array( 'birthday-' . $a ) === $sent && 'cancelled' === $two[ 'cart-' . $a ]['outcome'] && 1 === $marked, 'la compra cancela el carrito y sale el cumpleaños' );
$dispatch()->run( array( $cart( $a ), $greet( $a ) ) );
l12_check( array( 'birthday-' . $a ) === $sent && 1 === $marked, 'repetir no duplica el saludo' );
$facts->by = array();

// Cambios posteriores a programar: pausa, baja y pérdida de la aprobación de plantilla.
$world = static function ( int $n ) use ( $clock, $a, $b, &$approved ): array {
	$jobs  = new L12Followups();
	$store = new L12Campaigns();
	$store->person( $a );
	$store->person( $b );
	$flow  = new ScheduleCampaign( $store, $jobs, new ScheduleFollowup( $jobs, $clock, new ContactPolicy( 1 ) ), $clock, static fn(): array => array(), null, static function () use ( &$approved ): string {
		return $approved ? '' : 'template_not_approved';
	} );
	$ready = $store->ready( $n, $clock->time + 3600, $clock->time );
	$flow->schedule( L12_SCOPE, $ready->id );
	return array( $flow, $store, $jobs, $ready->id );
};
$approved                           = true;
$clock->time                        = $start;
list( $flow, $store, $jobs, $id )   = $world( 2 );
$flow->pause( L12_SCOPE, $id );
$clock->time += 3600;
$flow->advance( L12_SCOPE, $id );
l12_check( array( 'cancelled', 'cancelled' ) === array_values( array_column( $jobs->jobs, 'status' ) ), 'pausa: nada sale' );

$clock->time                      = $start;
list( $flow, $store, $jobs, $id ) = $world( 3 );
$jobs->facts[ $store->directory[ l12_uuid( 1000 + $a ) ]['thread_id'] ] = array( 'withdrawn' => true );
$clock->time += 3600;
$flow->advance( L12_SCOPE, $id );
$flow->advance( L12_SCOPE, $id );
l12_check( 'permission_missing' === $store->member( $id, l12_uuid( 1000 + $a ) )['reason'] && 2 === count( $jobs->jobs ), 'baja: se bloquea sin duplicar' );

$clock->time                      = $start;
list( $flow, $store, $jobs, $id ) = $world( 4 );
$approved     = false;
$clock->time += 3600;
$flow->advance( L12_SCOPE, $id );
foreach ( array( $a, $b ) as $c ) {
	l12_check( 'template_not_approved' === $store->member( $id, l12_uuid( 1000 + $c ) )['reason'], 'plantilla sin aprobación cancela' );
}

// Recompra: la fecha sale de las compras recientes de la misma presentación, con stock; una compra nueva cancela el aviso.
$clock->time = $start;
$book        = new L12Reservations( $clock );
$jobs        = new L12Followups();
$catalog     = new Vt16Catalog();
$line        = static fn( int $variation, string $key ): array => array( array( 'product_id' => 11, 'variation_id' => $variation, 'variant_key' => $key, 'quantity' => 1, 'name' => 'Producto sintético' ) );
$orders      = array();
foreach ( array( array( 4, 30, 101, 'm' ), array( 3, 60, 101, 'm' ), array( 2, 75, 102, 'g' ), array( 1, 90, 101, 'm' ) ) as $row ) {
	$orders[] = array( 'order_id' => $row[0], 'at' => $start - $row[1] * 86400, 'lines' => $line( $row[2], $row[3] ) );
}
$ref     = null;
$reorder = new PlanReorder(
	array(
		'owner'         => static fn(): int => $a,
		'subject'       => static fn(): array => array( 'email' => $email( $a ), 'user_id' => $a, 'person' => $person( $a ), 'aliases' => array() ),
		'history'       => static function () use ( &$orders ): array { return $orders; },
		'prefs'         => static fn(): array => array(),
		'defer'         => static fn(): bool => false,
		'mark_notified' => static fn(): bool => true,
		'email_sent'    => static fn(): bool => false,
		'default_days'  => static fn(): int => 45,
		'job_ref'       => static function () use ( &$ref ): ?string { return $ref; },
		'save_job_ref'  => static function ( int $u, string $slot, string $job ) use ( &$ref ): bool {
			$ref = $job;
			return true;
		},
	),
	$catalog,
	$clock,
	$jobs,
	new ScheduleFollowup( $jobs, $clock, new ContactPolicy( 1 ) ),
	new ReserveContact( $book, $facts ),
	$facts,
	new Vt16Copy(),
	static fn(): bool => true
);
$thread  = l12_uuid( 40 );
$planned = $reorder->plan( L12_SCOPE, $a, $thread );
l12_check( 'scheduled' === $planned['status'] && gmdate( 'Y-m-d\TH:i:s\Z', PlanReorder::slot( $start ) ) === $planned['due_at'], 'ciclo de 30 días desde la última compra' );
$reorder->plan( L12_SCOPE, $a, $thread );
l12_check( 1 === count( $jobs->jobs ), 'planear dos veces deja un trabajo' );
$catalog->available = false;
$gone               = $reorder->before_send( L12_SCOPE, $a, $thread );
l12_check( 'unavailable' === $gone['reason'] && array() === $book->rows, 'sin stock no reserva ni sale' );

$catalog->available = true;
$jobs->jobs         = array();
$ref                = null;
$reorder->plan( L12_SCOPE, $a, $thread );
$old = (string) $ref;
array_unshift( $orders, array( 'order_id' => 5, 'at' => $start - 60, 'lines' => $line( 101, 'm' ) ) );
$reorder->plan( L12_SCOPE, $a, $thread );
l12_check( 'cancelled' === $jobs->jobs[ $old ]['status'], 'la compra nueva cancela la recuperación anterior' );

echo "VT16 OK\n";
