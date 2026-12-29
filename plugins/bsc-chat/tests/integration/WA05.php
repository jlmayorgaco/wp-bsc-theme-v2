<?php
/** Diálogo privado desde una selección aprobada. Sin tienda ni correo. */
declare(strict_types=1);

use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Application\Sales\WhatsAppLink as Link;
use BSC\Chat\Application\Sales\OrderRequest;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
function check_link( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}
$thread = new Conversation( 'thread', 'identity', 1 );
$mail = 'demo@example.org';
check_link( 73 === OrderRequest::guest_profile( 'Crear mi perfil para el pedido 73' ), 'intención de alta explícita por pedido' );
foreach ( array( 'no quiero crear mi perfil para el pedido 73', 'crear perfil para el pedido 73 o 74', '¿crear perfil pedido 73?', 'crear perfil', 'sí' ) as $other ) {
	check_link( null === OrderRequest::guest_profile( $other ), 'no iniciar el alta ambigua' );
}
check_link( Link::requested( 'Quiero vincular mi cuenta' ) && ! Link::requested( 'No quiero vincular mi cuenta' ), 'intención explícita' );
$rows = array(
	new Message( 1, 'system', 'event', Link::marker( $thread, 100 ), Delivery::Internal ),
	new Message( 2, 'bot', 'text', Link::ASK, Delivery::Sent ),
	new Message( 3, 'customer', 'text', $mail, Delivery::Received ),
);
check_link( $mail === Link::answer( $thread, $rows, 101 )['email'], 'correo válido' );
check_link( ! ThreadMemory::without_checkout( $rows ), 'filtración de identidad al modelo' );
check_link( Link::answer( $thread, $rows, 1000 )['review'], 'solicitud caducada' );
$rows[] = new Message( 4, 'customer', 'text', 'otro@example.org', Delivery::Received );
check_link( Link::answer( $thread, $rows, 101 )['review'], 'dos destinatarios' );
array_pop( $rows );
$rows[1] = new Message( 2, 'bot', 'text', Link::ASK, Delivery::Pending );
check_link( Link::answer( $thread, $rows, 101 )['review'], 'sin entrega' );
$rows[0] = new Message( 1, 'system', 'event', Link::marker( $thread, 100, null, 'check' ), Delivery::Internal );
$rows[1] = new Message( 2, 'bot', 'text', Link::CHECK, Delivery::Read );
check_link( Link::answer( $thread, $rows, 101 )['review'], 'segundo correo no confirma' );
$rows[2] = new Message( 3, 'customer', 'text', 'Continuar', Delivery::Received );
check_link( 'check' === Link::answer( $thread, $rows, 101 )['step'], 'consultar confirmación del servidor' );
check_link( null === Link::answer( $thread, array_slice( $rows, 1 ), 101 ), 'sin marcador no se ejecuta' );
echo "WA05 OK\n";
