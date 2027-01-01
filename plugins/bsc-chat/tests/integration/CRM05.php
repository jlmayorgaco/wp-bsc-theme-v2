<?php
/**
 * CRM05 · Regalo: quien lo recibe no ve precio ni datos de quien lo preparó.
 *
 * Los demás criterios de la ficha tienen cobertura propia: saldo solo a titular (CRM02), encargo sin venta (NEG06) y
 * apartado de la última unidad con vencimiento (NEG10, que necesita MySQL desechable).
 *
 * @package BSC\Chat\Tests
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Loyalty\GiftSelection;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

function crm05_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CRM05: ' . $message );
	}
}

function crm05_rejects( Closure $operation, string $message ): void {
	try {
		$operation();
	} catch ( OperationRejected $expected ) {
		return;
	}
	throw new RuntimeException( 'CRM05: ' . $message );
}

$catalog = new class() implements Catalog {
	public bool $available = true;
	public int $cents      = 4567800;
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return in_array( $product_id, array( 11, 12 ), true )
			? new ProductOffer( $product_id, null, null, 'store', $this->available, new Money( $this->cents, 'COP' ), 'Opción ' . $product_id, 'https://example.test/p/' . $product_id )
			: null;
	}
};

$now       = 1000;
$records   = array();
$keys      = array();
$lose_ack  = false;
$save      = static function ( int $team, string $thread, string $key, string $fingerprint, array $record ) use ( &$records, &$keys, &$lose_ack ): string {
	$scope = $team . ':' . $thread . ':' . $key;
	if ( ! isset( $keys[ $scope ] ) ) {
		$token             = bin2hex( random_bytes( 32 ) );
		$records[ $token ] = array( 'fingerprint' => $fingerprint, 'record' => $record );
		$keys[ $scope ]    = $token;
	} elseif ( $records[ $keys[ $scope ] ]['fingerprint'] !== $fingerprint ) {
		throw new OperationRejected( 'conflict' );
	}
	if ( $lose_ack ) {
		$lose_ack = false;
		throw new RuntimeException( 'connection_lost' );
	}
	return $keys[ $scope ];
};
$gift = new GiftSelection(
	$catalog,
	static fn( Actor $actor, string $thread, string $purpose ): bool => 2 === $actor->team_id && 'gift' === $purpose,
	static fn(): bool => true,
	$save,
	static function ( string $token ) use ( &$records ): ?array {
		return $records[ $token ]['record'] ?? null;
	},
	static function () use ( &$now ): int {
		return $now;
	}
);
$actor = new Actor( 7, 2, array( 'bsc_chat_read' ) );

// Interrupción después de guardar: el reintento devuelve el mismo enlace y no deja un segundo registro.
$lose_ack = true;
try {
	$gift->create( $actor, 'thread', 'command', array( 11, 12 ), 7654300, 5000 );
	crm05_check( false, 'la interrupción debía propagarse.' );
} catch ( RuntimeException $expected ) {
	crm05_check( 'connection_lost' === $expected->getMessage(), 'error inesperado.' );
}
$token = $gift->create( $actor, 'thread', 'command', array( 11, 12 ), 7654300, 5000 );
crm05_check( 1 === count( $records ), 'el reintento duplicó la selección.' );

// El registro no guarda quién regala, la conversación ni datos de pedido o puntos.
crm05_check( array( 'kind', 'ids', 'budget', 'date', 'expires' ) === array_keys( $records[ $token ]['record'] ), 'el registro guarda datos de más.' );

// Lo que ve quien recibe: referencia, nombre y enlace. Ni precio, ni moneda, ni presupuesto.
$public = $gift->open( $token );
crm05_check( 2 === count( $public ), 'faltan opciones.' );
foreach ( $public as $option ) {
	crm05_check( array( 'id', 'label', 'url' ) === array_keys( $option ), 'la opción pública expone campos de más.' );
}
$wire = (string) json_encode( $public );
foreach ( array( '4567800', '45678', '7654300', '76543', 'COP' ) as $secret ) {
	crm05_check( ! str_contains( $wire, $secret ), 'la respuesta pública contiene precio o presupuesto.' );
}

// El precio se sigue validando aunque no se muestre, y una opción agotada o vencida no se ofrece.
$catalog->cents = 7654301;
crm05_rejects( static fn() => $gift->open( $token ), 'una subida sobre el presupuesto debe rechazarse.' );
$catalog->cents     = 4567800;
$catalog->available = false;
crm05_rejects( static fn() => $gift->open( $token ), 'una opción agotada no se ofrece.' );
$catalog->available = true;
$now                = 5000;
crm05_rejects( static fn() => $gift->open( $token ), 'un enlace vencido no abre.' );
$now = 1000;
crm05_rejects( static fn() => $gift->create( new Actor( 7, 3, array( 'bsc_chat_read' ) ), 'thread', 'other', array( 11 ), 7654300, 5000 ), 'otro equipo no puede crear.' );

echo "CRM05 OK\n";
