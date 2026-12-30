<?php
/**
 * Resumen de tres líneas y sugerencia del hilo, sin modelo ni red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Inbox\ThreadSummary;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;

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

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function check_cx05( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CX05: ' . $message );
	}
}

/**
 * Hilo en espera con el motivo dado.
 *
 * @param string $reason Motivo.
 */
function waiting_cx05( string $reason ): Conversation {
	return new Conversation( 't', 'i', 1, ConversationState::Waiting, null, 3, 2, 5, $reason, new DateTimeImmutable( '2026-12-17T12:00:00Z' ) );
}

$customer = new Message( 1, 'customer', 'text', "Hola,   quiero un\nsérum para piel grasa", Delivery::Received );
$offer    = new Message( 2, 'bot', 'text', 'Te recomiendo el sérum de niacinamida', Delivery::Sent );
$ask      = new Message( 3, 'customer', 'text', '¿Tiene envío a Cali?', Delivery::Received );
$note     = new Message( 4, 'agent', 'note', 'Nota privada: cédula 123456789', Delivery::Internal, 7 );
$hint     = new Message( 5, 'system', 'event', 'Sugerencia: Sí, enviamos a Cali en 2 días.', Delivery::Internal );

// Normal: tres líneas, sugerencia sin el prefijo, texto compactado.
$out = ( new ThreadSummary() )->build( waiting_cx05( 'assistant_suggestion' ), array( $customer, $offer, $ask, $note, $hint ) );
check_cx05( '¿Tiene envío a Cali?' === $out['requested'], 'pidió: último mensaje de la clienta' );
check_cx05( 'Te recomiendo el sérum de niacinamida' === $out['offered'], 'ofrecido: último mensaje enviado' );
check_cx05( str_contains( $out['waiting'], 'sugerencia' ), 'espera por sugerencia' );
check_cx05( 'Sí, enviamos a Cali en 2 días.' === $out['suggestion'], 'sugerencia sin prefijo' );
check_cx05( ! str_contains( json_encode( $out, JSON_UNESCAPED_UNICODE ), '123456789' ), 'sin notas privadas' );
$compact = ( new ThreadSummary() )->build( waiting_cx05( 'x' ), array( $customer ) );
check_cx05( 'Hola, quiero un sérum para piel grasa' === $compact['requested'], 'espacios compactados' );
check_cx05( 'Aún no se le ha ofrecido nada.' === $compact['offered'], 'sin oferta' );

// Adverso: sin sugerencia -> solo motivo; sugerencia vieja (antes del último mensaje) se ignora.
$none = ( new ThreadSummary() )->build( waiting_cx05( 'action_or_classification_unavailable' ), array( $customer, $ask ) );
check_cx05( null === $none['suggestion'], 'sin sugerencia' );
check_cx05( '' !== $none['waiting'], 'motivo presente' );
$old_hint = new Message( 2, 'system', 'event', 'Sugerencia: vieja', Delivery::Internal );
$stale    = ( new ThreadSummary() )->build( waiting_cx05( 'assistant_suggestion' ), array( $customer, $old_hint, $ask ) );
check_cx05( null === $stale['suggestion'], 'sugerencia anterior a la última pregunta se descarta' );
$mismatch = ( new ThreadSummary() )->build( waiting_cx05( 'otra_razon' ), array( $customer, $hint ) );
check_cx05( null === $mismatch['suggestion'], 'solo con motivo assistant_suggestion' );

// Adverso: caracteres HTML se devuelven como datos (el destino escapa); nunca se interpretan aquí.
$html = new Message( 2, 'system', 'event', 'Sugerencia: <img src=x onerror=alert(1)> & más', Delivery::Internal );
$h    = ( new ThreadSummary() )->build( waiting_cx05( 'assistant_suggestion' ), array( $customer, $html ) );
check_cx05( '<img src=x onerror=alert(1)> & más' === $h['suggestion'], 'HTML como texto literal' );
check_cx05( is_string( json_encode( $h ) ), 'serializable' );

// Adverso: hilo solo con notas privadas y eventos ajenos.
$only = ( new ThreadSummary() )->build( waiting_cx05( 'asesora' ), array( $note, new Message( 2, 'system', 'event', 'Hilo transferido', Delivery::Internal ) ) );
check_cx05( 'Aún no hay mensaje de la clienta.' === $only['requested'], 'sin pedido' );
check_cx05( 'Aún no se le ha ofrecido nada.' === $only['offered'], 'sin oferta' );
check_cx05( null === $only['suggestion'], 'sin sugerencia' );
check_cx05( ! str_contains( json_encode( $only, JSON_UNESCAPED_UNICODE ), 'cédula' ), 'nota privada no sale' );

// Adverso: textos largos se acortan; hilo vacío no falla.
$long = new Message( 1, 'customer', 'text', str_repeat( 'a', 600 ), Delivery::Received );
check_cx05( mb_strlen( ( new ThreadSummary() )->build( waiting_cx05( 'x' ), array( $long ) )['requested'] ) <= 160, 'pedido acotado' );
check_cx05( null === ( new ThreadSummary() )->build( waiting_cx05( 'x' ), array() )['suggestion'], 'hilo vacío' );

// Hilo tomado (Human, motivo nulo tras take()): la sugerencia sigue disponible.
$taken = waiting_cx05( 'assistant_suggestion' )->take( 7 );
check_cx05( null === $taken->reason && ConversationState::Human === $taken->state, 'take() borra el motivo' );
$t = ( new ThreadSummary() )->build( $taken, array( $customer, $offer, $ask, $note, $hint ) );
check_cx05( 'Sí, enviamos a Cali en 2 días.' === $t['suggestion'], 'sugerencia visible tras tomar' );
check_cx05( str_contains( $t['waiting'], 'sugerencia' ), 'motivo original deducido' );
$t2 = ( new ThreadSummary() )->build( $taken, array( $customer, $ask ) );
check_cx05( null === $t2['suggestion'] && 'Una asesora atiende este chat.' === $t2['waiting'], 'tomado sin sugerencia: texto neutro' );

// Una nota privada posterior no la invalida.
$late_note = new Message( 6, 'agent', 'note', 'Revisar stock', Delivery::Internal, 7 );
check_cx05( null !== ( new ThreadSummary() )->build( $taken, array( $customer, $ask, $hint, $late_note ) )['suggestion'], 'nota posterior no invalida' );

// Una respuesta pública posterior (asesora o bot) la invalida.
$reply = new Message( 6, 'agent', 'text', 'Hola, sí enviamos.', Delivery::Sent, 7 );
$r     = ( new ThreadSummary() )->build( $taken, array( $customer, $ask, $hint, $reply ) );
check_cx05( null === $r['suggestion'], 'respuesta de la asesora invalida' );
check_cx05( 'Hola, sí enviamos.' === $r['offered'], 'la respuesta cuenta como ofrecido' );
$bot = new Message( 6, 'bot', 'text', 'Respuesta automática', Delivery::Sent );
check_cx05( null === ( new ThreadSummary() )->build( waiting_cx05( 'assistant_suggestion' ), array( $customer, $ask, $hint, $bot ) )['suggestion'], 'respuesta del bot invalida' );

// Una respuesta anterior a la sugerencia no la invalida.
$before = new Message( 2, 'agent', 'text', 'Un momento', Delivery::Sent, 7 );
check_cx05( null !== ( new ThreadSummary() )->build( $taken, array( $customer, $before, $ask, $hint ) )['suggestion'], 'respuesta previa no invalida' );

// Dos sugerencias seguidas: gana la última.
$first  = new Message( 4, 'system', 'event', 'Sugerencia: primera', Delivery::Internal );
$second = new Message( 5, 'system', 'event', 'Sugerencia: segunda', Delivery::Internal );
check_cx05( 'segunda' === ( new ThreadSummary() )->build( $taken, array( $customer, $ask, $first, $second ) )['suggestion'], 'gana la última sugerencia' );

// La sugerencia no se acorta hasta el límite del mensaje; el resumen sí.
$body = str_repeat( 'á', 1988 - mb_strlen( 'Sugerencia: ' ) );
$big  = new Message( 4, 'system', 'event', 'Sugerencia: ' . $body, Delivery::Internal );
$b    = ( new ThreadSummary() )->build( $taken, array( $customer, $ask, $big ) );
check_cx05( $body === $b['suggestion'] && mb_strlen( $body ) > 1900, 'sugerencia larga completa' );

echo "CX05 OK\n";
