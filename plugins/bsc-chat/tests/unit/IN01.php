<?php
/** @package BSC\Chat */
declare(strict_types=1);

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
foreach ( array( 'ConversationState', 'Identity', 'Delivery', 'Message', 'Conversation' ) as $file ) {
	require_once $root . '/src/Domain/Inbox/' . $file . '.php';
}

function check_in01( bool $condition, string $reason ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
}

function rejects_in01( callable $operation ): void {
	try {
		$operation();
	} catch ( DomainException | InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'Se esperaba rechazo' );
}

try {
	$now = new DateTimeImmutable( '2026-01-01T00:00:00Z' );
	$identity = new Identity( 'whatsapp', 'account', 'subject' );
	check_in01( ! $identity->is_verified_at( $now ), 'Identidad sin verificar' );
	$thread = new Conversation( 'thread', $identity->id ?? 'identity', 1 );
	$waiting = $thread->request_human( 'customer_request', $now );
	check_in01( $now === $waiting->waiting_since && $waiting->version === $thread->version + 1, 'Reloj y versión' );
	check_in01( ConversationState::Waiting === $waiting->state, 'Espera' );
	check_in01( $waiting === $waiting->request_human( 'customer_request', $now->modify( '+1 hour' ) ), 'Reloj estable' );
	$human = $waiting->take( 7 );
	check_in01( 7 === $human->owner_id && $human->generation > $thread->generation, 'Propiedad y generación' );
	rejects_in01( static fn() => $human->take( 8 ) );
	rejects_in01( static fn() => $human->assign( 0 ) );
	$assigned = $human->assign( 8 );
	check_in01( $assigned->owned_by( 8 ) && ! $assigned->owned_by( 7 ), 'Propietario exclusivo' );
	rejects_in01( static fn() => $assigned->assert_version( $human->version ) );
	$ordered = $assigned->next_message();
	check_in01( $ordered->sequence_no === $assigned->sequence_no + 1 && $ordered->generation === $assigned->generation && $ordered->version === $assigned->version + 1, 'Secuencia independiente' );
	check_in01( 8 === $assigned->owner_id, 'Reasignación' );
	$resumed = $assigned->resume();
	check_in01( ! $resumed->accepts_bot_reply( $resumed->generation, $resumed->version ), 'Esperar siguiente entrada' );
	$active = $resumed->receive_event();
	check_in01( $active->accepts_bot_reply( $active->generation, $active->version ), 'Entrada habilita bot' );
	check_in01( ! $active->next_message()->accepts_bot_reply( $active->generation, $active->version ), 'Respuesta de versión anterior' );
	check_in01( ! $active->accepts_bot_reply( $thread->generation, $active->version ), 'Generación antigua' );
	$resolved = $assigned->resolve( $now );
	check_in01( ConversationState::Resolved === $resolved->state, 'Resolución' );
	$reopened = $resolved->reopen();
	check_in01( ConversationState::Bot === $reopened->state, 'Reapertura' );
	$delivery = Delivery::apply_receipt( Delivery::Sent, Delivery::Read );
	check_in01( Delivery::Read === Delivery::apply_receipt( $delivery, Delivery::Sent ), 'Entrega monotónica' );
	check_in01( Delivery::Read === Delivery::apply_receipt( $delivery, Delivery::Failed ), 'Fallo tardío ignorado' );
	rejects_in01( static fn() => Delivery::apply_receipt( Delivery::Internal, Delivery::Sent ) );
	$note = new Message( 1, 'agent', 'note', 'privada', Delivery::Internal );
	check_in01( $note->is_internal(), 'Nota interna' );
	$event = new Message( 3, 'system', 'event', 'traspaso', Delivery::Internal );
	check_in01( $event->is_internal() && ! $event->is_note(), 'Evento interno sin nota' );
	rejects_in01( static fn() => new Message( 2, 'agent', 'note', 'privada', Delivery::Sent ) );
	rejects_in01( static fn() => new Message( 1, 'customer', 'event', 'privada', Delivery::Internal ) );
	rejects_in01( static fn() => new Message( 1, 'customer', 'text', 'hola', Delivery::Sent ) );
	rejects_in01( static fn() => new Message( 1, 'agent', 'text', str_repeat( 'a', 2001 ), Delivery::Sent ) );
	check_in01( ! ( new Message( 1, 'customer', 'text', str_repeat( 'á', 2000 ), Delivery::Received ) )->is_internal(), 'Límite en caracteres' );
	check_in01( Delivery::Failed === Delivery::apply_receipt( Delivery::Failed, Delivery::Uncertain ), 'Un resultado ambiguo no reemplaza un fallo' );
	check_in01( ! $reopened->accepts_bot_reply( $reopened->generation, $reopened->version ), 'Sin respuesta automática al reabrir' );
	rejects_in01( static fn() => new Conversation( 'a', 'b', 1, ConversationState::Waiting, waiting_since: $now ) );
	echo "IN01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
