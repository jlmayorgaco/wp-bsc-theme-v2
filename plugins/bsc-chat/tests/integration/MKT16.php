<?php
/** MKT16: plantilla revisada, origen de la oferta y aplicación solo por un motor autorizado. Sin red ni tienda real. */
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/support/Lote12Doubles.php';

use BSC\Chat\Application\Assistant\CampaignContext;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Offer;
use BSC\Chat\Infrastructure\Meta\TemplateRegistry;

$clock    = new L12Clock( l12_at( '2026-03-02 10:00' ) );

// Plantilla: el duplicado idéntico se concilia; el mismo nombre con otro contenido exige revisión.
$registry = new TemplateRegistry();
$template = array( 'name' => 'oferta_sintetica', 'category' => 'MARKETING', 'language' => 'es', 'draft_id' => 'borrador-9', 'text' => 'Hola {{1}}. Responde BAJA para salir.', 'variables' => array( 'name' ) );
l12_check( 'reserved' === $registry->reserve( $template, $clock->time ), 'primera reserva' );
l12_check( 'exists' === $registry->reserve( $template, $clock->time + 1 ), 'duplicado idéntico' );
foreach ( array( 'text' => 'Otro. BAJA', 'language' => 'es_CO', 'variables' => array(), 'category' => 'UTILITY', 'draft_id' => 'borrador-10' ) as $field => $value ) {
	l12_rejects( static fn() => $registry->reserve( array( $field => $value ) + $template, $clock->time + 2 ), 'conflict', 'otro contenido: ' . $field );
}
l12_check( $registry->get( 'oferta_sintetica' )['text'] === $template['text'], 'el contenido revisado no se pisa' );
$registry->submit_failed( 'oferta_sintetica', $clock->time + 3 );
l12_check( 'retry' === $registry->reserve( $template, $clock->time + 4 ), 'un fallo se reintenta con el mismo contenido' );

// Origen de la oferta.
$row    = array(
	'campaign'        => 'campana-sintetica-1',
	'goal'            => 'repurchase',
	'sent_at'         => $clock->time - 3600,
	'product_id'      => 11,
	'variation_id'    => null,
	'quantity'        => 1,
	'offer'           => array( 'kind' => Offer::PERCENT, 'value' => 10, 'ends_at' => $clock->time + 86400 ),
	'message'         => 'mensaje-1',
	'identity'        => 'identidad-a',
	'version'         => 2,
	'current_version' => 2,
);
$rows   = array( $row );
$quotes = 0;
$stock  = true;
$engine = 'apply';
$quote  = static function ( string $thread, array $lines ) use ( &$quotes, &$stock ): array {
	++$quotes;
	if ( ! $stock ) { throw new OperationRejected( 'offer_unavailable' ); }
	return array( 'total' => 50000, 'discount' => 0, 'lines' => $lines );
};
$apply  = static function ( string $thread, array $cart, array $context ) use ( &$engine ): ?array {
	if ( 'throws' === $engine ) { throw new RuntimeException( 'motor caído' ); }
	return 'apply' === $engine ? array( 'discount' => 5000, 'total' => 45000 ) + $cart : null;
};
$deliveries = static function () use ( &$rows ): array { return $rows; };
$context    = new CampaignContext( $clock, $deliveries, $quote, $apply );
$reply      = static fn( string $identity = 'identidad-a', string $message = 'mensaje-1', string $text = 'Sí, lo quiero' ): array => $context->handle( 2, 'hilo-sintetico', $text, $message, $identity );

$ok = $reply();
l12_check( 'quote' === $ok['action'] && 5000 === $ok['cart']['discount'] && 'mensaje-1' === $ok['context']['message'] && 2 === $ok['context']['version'], 'responder refiere la oferta y el motor la aplica' );
foreach ( array( 'refuses', 'throws' ) as $mode ) {
	$engine = $mode;
	$no     = $reply();
	l12_check( 'unavailable' === $no['action'] && 'offer_not_applicable' === $no['reason'] && null === $no['cart'], 'sin motor disponible no se cobra el precio normal: ' . $mode );
}
$engine = 'apply';
l12_check( 'quote' === $reply()['action'], 'al recuperarse el motor se puede continuar' );

// Sin motor conectado (estado actual): con oferta ni se cotiza, porque cotizar puede guardar el carrito a precio normal.
$bare   = new CampaignContext( $clock, $deliveries, $quote );
$before = $quotes;
$no     = $bare->handle( 2, 'hilo-sintetico', 'Sí, lo quiero', 'mensaje-1', 'identidad-a' );
l12_check( 'unavailable' === $no['action'] && 'offer_not_applicable' === $no['reason'] && null === $no['cart'] && $quotes === $before, 'sin motor no se cotiza una oferta' );
$rows = array( array( 'offer' => null ) + $row );
l12_check( 'quote' === $bare->handle( 2, 'hilo-sintetico', 'Sí, lo quiero', 'mensaje-1', 'identidad-a' )['action'] && $quotes === $before + 1, 'sin oferta no hace falta motor' );

// Un envío que no declara identidad no vale para quien sí la tiene.
$before = $quotes;
$rows   = array( array_diff_key( $row, array( 'identity' => true ) ) );
l12_check( 'none' === $reply()['action'] && $quotes === $before, 'envío sin identidad: no se reconoce' );
$rows = array( $row );
l12_check( 'none' === $context->handle( 2, 'hilo-sintetico', 'Sí, lo quiero', 'mensaje-1' )['action'] && $quotes === $before, 'quien no trae identidad no ve el envío de otra' );

$before = $quotes;
l12_check( 'none' === $reply( 'identidad-b' )['action'] && 'none' === $reply( 'identidad-a', 'mensaje-2' )['action'], 'otra identidad u otro mensaje no ven la oferta' );
l12_check( 'continue' === $reply( 'identidad-a', 'mensaje-1', '¿cuánto queda?' )['action'], 'una pregunta no es aceptación' );
$rows = array( array( 'current_version' => 3 ) + $row );
l12_check( 'offer_changed' === $reply()['reason'], 'la versión cambió' );
l12_check( $quotes === $before, 'nada de lo anterior cotiza' );

$rows  = array( $row );
$stock = false;
$out   = $reply();
l12_check( 'unavailable' === $out['action'] && 'product_unavailable' === $out['reason'] && null === $out['cart'], 'sin stock' );
$stock       = true;
$before      = $quotes;
$clock->time = $row['offer']['ends_at'];
$expired     = $reply();
l12_check( 'expired' === $expired['action'] && null === $expired['cart'] && $quotes === $before, 'vencida: no se aplica ni se cotiza' );

$broken = new CampaignContext( $clock, static function (): array { throw new RuntimeException( 'sin lectura' ); }, $quote, $apply );
l12_check( 'unavailable' === $broken->handle( 2, 'hilo-sintetico', 'sí' )['action'], 'sin poder leer no se adivina' );

echo "MKT16 OK\n";
