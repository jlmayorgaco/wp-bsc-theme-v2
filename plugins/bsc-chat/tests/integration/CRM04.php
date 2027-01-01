<?php
/**
 * CRM04 · Desvincular WhatsApp retira también los vínculos entre canales de esa identidad.
 *
 * Usa el almacén y la unidad de trabajo reales sobre un `wpdb` falso que anota las sentencias. No comprueba el SQL
 * contra un motor: eso lo hace WA09 con MySQL desechable.
 *
 * @package BSC\Chat\Tests
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ARRAY_A', 'ARRAY_A' );

class wpdb { // phpcs:ignore -- Doble de prueba.
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public array $log         = array();
	public ?array $row        = null;
	public ?string $fail      = null;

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
	public function get_row( string $sql, string $output ): ?array {
		$this->log[] = $sql;
		return $this->row;
	}
	public function query( string $sql ): int|false {
		$this->log[] = $sql;
		return null !== $this->fail && str_contains( $sql, $this->fail ) ? false : 1;
	}
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Db\WhatsAppIdentityStore;
use BSC\Chat\Infrastructure\Security\Encryption;

function crm04_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CRM04: ' . $message );
	}
}

/** Sentencias anotadas que contienen el fragmento. */
function crm04_sent( wpdb $db, string $needle ): array {
	return array_values( array_filter( $db->log, static fn( string $sql ): bool => str_contains( $sql, $needle ) ) );
}

$thread = '11111111-1111-4111-8111-111111111111';
$db     = new wpdb();
$store  = new WhatsAppIdentityStore(
	$db,
	new UnitOfWork( $db ),
	str_repeat( 'k', 32 ),
	3,
	new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) )
);
$linked = array(
	'version'     => '4',
	'identity_id' => 'identity-1',
	'customer_id' => '55',
);

// Éxito: identidad, vínculos entre canales y desafíos se retiran dentro de la misma transacción.
$db->row = $linked;
crm04_check( $store->unlink( $thread, 4 ), 'la desvinculación debía aplicarse.' );
$links = crm04_sent( $db, 'bsc_chat_thread_links' );
crm04_check( 1 === count( $links ), 'no se retiraron los vínculos entre canales.' );
crm04_check( str_contains( $links[0], 'l.revoked_at=IFNULL' ) && str_contains( $links[0], 'l.customer_id=NULL' ), 'el vínculo conserva la cuenta o sigue activo.' );
crm04_check( str_contains( $links[0], "t.identity_id='identity-1'" ) && str_contains( $links[0], 'CONNECTION_ID()=7' ), 'el alcance no es la identidad en la conexión de la transacción.' );
crm04_check( 1 === count( crm04_sent( $db, 'COMMIT' ) ) && array() === crm04_sent( $db, 'ROLLBACK' ), 'la transacción no se confirmó.' );
crm04_check( array() === crm04_sent( $db, 'woocommerce' ) && array() === crm04_sent( $db, 'wp_posts' ), 'desvincular no toca pedidos.' );

// Fallo al retirar los vínculos: se revierte todo.
$db->log  = array();
$db->fail = 'bsc_chat_thread_links';
try {
	$store->unlink( $thread, 4 );
	crm04_check( false, 'el fallo debía propagarse.' );
} catch ( RuntimeException $error ) {
	crm04_check( 'verification_write_failed' === $error->getMessage(), 'motivo inesperado.' );
}
crm04_check( 1 === count( crm04_sent( $db, 'ROLLBACK' ) ) && array() === crm04_sent( $db, 'COMMIT' ), 'quedó una desvinculación a medias.' );

// Reintento tras el fallo.
$db->log  = array();
$db->fail = null;
crm04_check( $store->unlink( $thread, 4 ) && 1 === count( crm04_sent( $db, 'COMMIT' ) ), 'el reintento debía completar.' );

// Versión vieja, o hilo de otro equipo (la consulta no devuelve fila): no se escribe nada.
foreach ( array( array( $linked, 3 ), array( null, 4 ) ) as $case ) {
	$db->log = array();
	$db->row = $case[0];
	crm04_check( ! $store->unlink( $thread, $case[1] ), 'debía rechazarse.' );
	crm04_check( array() === crm04_sent( $db, 'UPDATE `' ), 'un rechazo no debe escribir.' );
}
crm04_check( str_contains( crm04_sent( $db, 'FOR UPDATE' )[0], 't.team_id=3' ), 'la lectura no se limita al equipo.' );

// Sin cuenta (vínculo por código, verificación vencida o desvinculación anterior) los vínculos también se retiran.
$db->log = array();
$db->row = array( 'customer_id' => null ) + $linked;
crm04_check( $store->unlink( $thread, 4 ), 'debía retirar vínculos y desafíos.' );
$links = crm04_sent( $db, 'bsc_chat_thread_links' );
crm04_check( 1 === count( $links ) && str_contains( $links[0], "t.identity_id='identity-1'" ), 'sin cuenta no se retiraron los vínculos.' );
crm04_check( 1 === count( crm04_sent( $db, 'bsc_chat_links` l' ) ) && 1 === count( crm04_sent( $db, 'COMMIT' ) ), 'sin cuenta faltan desafíos o confirmación.' );
crm04_check( array() === crm04_sent( $db, 'bsc_chat_identities` SET' ), 'sin cuenta no hay identidad que reescribir.' );

// Sin cuenta, un fallo al retirar los vínculos también revierte.
$db->log  = array();
$db->fail = 'bsc_chat_thread_links';
try {
	$store->unlink( $thread, 4 );
	crm04_check( false, 'el fallo sin cuenta debía propagarse.' );
} catch ( RuntimeException $error ) {
	crm04_check( 'verification_write_failed' === $error->getMessage(), 'motivo inesperado sin cuenta.' );
}
crm04_check( 1 === count( crm04_sent( $db, 'ROLLBACK' ) ) && array() === crm04_sent( $db, 'COMMIT' ), 'sin cuenta quedó a medias.' );

echo "CRM04 OK\n";
