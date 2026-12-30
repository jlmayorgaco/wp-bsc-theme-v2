<?php
/**
 * Pruebas de políticas comerciales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Actions\ExplainReturns;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Ports\ReplyComposer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Ports/ReplyComposer.php';
require_once $root . '/src/Application/Actions/ExplainShipping.php';
require_once $root . '/src/Application/Actions/ExplainReturns.php';

/** Comprueba una respuesta sintética.
 *
 * @param bool $condition Resultado esperado.
 * @throws RuntimeException Si falla la comprobación.
 */
function check_cat04( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CAT04: respuesta incorrecta' );
	}
}

$copy = new class implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		return $template;
	}
};
$today = new DateTimeImmutable( '2026-06-10' );
$policy = array(
	'source' => 'https://example.invalid/shipping/',
	'reviewed_by' => 'business-test',
	'reviewed_at' => '2026-06-01',
	'starts_on' => '2026-06-01',
	'ends_on' => '2026-06-30',
	'text' => 'Enviamos a Colombia.',
	'destinations' => array( 'Bogotá' => 'Tarifa de prueba para Bogotá.' ),
);
$shipping = new ExplainShipping( $copy, $policy, $today );
$returns = new ExplainReturns( $copy, $policy, $today );
check_cat04( 'Enviamos a Colombia.' === $shipping->handle() );
check_cat04( 'Tarifa de prueba para Bogotá.' === $shipping->handle( 'Bogotá' ) );
check_cat04( 'handoff' === $shipping->handle( 'Ciudad desconocida' ) );
check_cat04( 'shipping' === $shipping->handle( null, false, true ) );
check_cat04( 'handoff' === $shipping->handle( null, true ) );
check_cat04( 'Enviamos a Colombia.' === $returns->handle() );
check_cat04( 'handoff' === $returns->handle( true ) );
foreach ( array( 'source', 'reviewed_by', 'reviewed_at', 'starts_on', 'ends_on', 'text' ) as $field ) {
	$invalid = $policy;
	unset( $invalid[ $field ] );
	check_cat04( 'handoff' === ( new ExplainShipping( $copy, $invalid, $today ) )->handle() );
	check_cat04( 'handoff' === ( new ExplainReturns( $copy, $invalid, $today ) )->handle() );
}
foreach ( array( '2026-05-31', '2026-07-01' ) as $date ) {
	check_cat04( 'handoff' === ( new ExplainShipping( $copy, $policy, new DateTimeImmutable( $date ) ) )->handle() );
}
foreach ( array( array( 'reviewed_at' => '2026-06-11' ), array( 'ends_on' => '2026-02-30' ), array( 'source' => 'http://example.invalid/' ), array( 'text' => '<script>x</script>' ), array( 'reviewed_by' => ' ' ) ) as $change ) {
	$invalid = array_replace( $policy, $change );
	check_cat04( 'handoff' === ( new ExplainShipping( $copy, $invalid, $today ) )->handle() );
	check_cat04( 'handoff' === ( new ExplainReturns( $copy, $invalid, $today ) )->handle() );
}
$invalid = array_replace( $policy, array( 'destinations' => array( 'Bogotá' => '<b>tarifa</b>' ) ) );
check_cat04( 'handoff' === ( new ExplainShipping( $copy, $invalid, $today ) )->handle( 'Bogotá' ) );
echo "CAT04 OK\n";
