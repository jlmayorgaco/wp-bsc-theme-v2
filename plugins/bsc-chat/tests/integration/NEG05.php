<?php
/**
 * Pruebas de Bubble Points en el chat (NEG05).
 *
 * Datos sintéticos y sin red. No usa la base: el sistema de puntos, el vínculo de identidad y el reloj llegan como
 * dobles, así que cada escenario parte de un mundo nuevo y la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\Tools\PointsTool;
use BSC\Chat\Application\Loyalty\PointsValue;
use BSC\Chat\Application\Sales\FreeShippingGap;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
foreach ( array(
	'Ports/ReplyComposer',
	'Ports/Clock',
	'Application/Sales/FreeShippingGap',
	'Application/Loyalty/PointsValue',
	'Application/Assistant/Tools/PointsTool',
	'Infrastructure/AI/MarkdownReplies',
) as $file ) {
	require_once $root . '/src/' . $file . '.php';
}

/**
 * Verifica el resultado esperado.
 *
 * @param bool   $condition Condición.
 * @param string $message Qué falla.
 * @throws RuntimeException Si falla.
 */
function check_neg05( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'NEG05: ' . $message );
	}
}

/**
 * Réplica de `MarkdownReplies` para cuando `MARKERS` aún no trae `points`.
 * Aplica las mismas reglas: solo marcadores permitidos, texto plano y ningún marcador sin valor.
 */
final class Neg05Mirror implements ReplyComposer {
	/** Entrada que el coordinador añade a `MarkdownReplies::MARKERS` y al compilador. */
	public const PENDING = array( 'points' => array( 'points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing' ) );

	/**
	 * Recibe el compositor real y la raíz del módulo.
	 *
	 * @param ReplyComposer $real Compositor real.
	 * @param string        $root Raíz del módulo.
	 */
	public function __construct( private ReplyComposer $real, private string $root ) {}

	/**
	 * Compone con el real o con la réplica.
	 *
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::PENDING[ $template ] ) ) {
			return $this->real->render( $template, $variables );
		}
		$text   = (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' );
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::PENDING[ $template ], true ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		foreach ( $found[1] as $name ) {
			if ( ! isset( $values[ '{{' . $name . '}}' ] ) ) {
				throw new InvalidArgumentException( 'missing_placeholder' );
			}
		}
		return trim( strtr( $text, $values ) );
	}
}

/** Reloj fijo: 2026-12-19 12:00 en Bogotá (17:00 UTC). */
final class Neg05Clock implements Clock {
	/** Instante fijo. */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-19 17:00:00', new DateTimeZone( 'UTC' ) );
	}
}

$catalog = array();
foreach ( array( 'handoff', 'points' ) as $key ) {
	$catalog[ 'messages/es_CO/' . $key . '.md' ] = array( 'text' => (string) file_get_contents( $root . '/messages/es_CO/' . $key . '.md' ) );
}
$markers  = ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue();
$wired    = isset( $markers['points'] );
$composer = $wired ? new MarkdownReplies( $catalog ) : new Neg05Mirror( new MarkdownReplies( $catalog ), $root );
if ( ! $wired ) {
	echo "NEG05 nota: MarkdownReplies::MARKERS aún no trae 'points'; se usó la réplica Neg05Mirror.\n";
}

/**
 * Tramos de canje reales del plugin (`config/coupons.php`), en pesos. Es un archivo de datos sin dependencias.
 *
 * @return list<array<string,mixed>>
 */
function tiers_neg05(): array {
	$tiers = require $GLOBALS['root'] . '/../bubble-points/config/coupons.php';
	check_neg05( is_array( $tiers ) && count( $tiers ) >= 3, 'tramos del plugin' );
	return $tiers;
}

/**
 * Crea la herramienta con un mundo de puntos y registra cada lectura.
 *
 * @param array<string,mixed> $world Mundo: `customer`, `balance`, `expiries`, `tiers`, `url`, `to_pesos`.
 * @param array<string,int>|null $calls Contador de lecturas, por referencia.
 */
function tool_neg05( array $world, &$calls ): PointsTool {
	global $composer;
	$calls = array(
		'customer' => 0,
		'balance'  => 0,
		'expiries' => 0,
		'tiers'    => 0,
		'url'      => 0,
	);
	$pick = static function ( string $key, mixed $default ) use ( &$world ): mixed {
		return array_key_exists( $key, $world ) ? $world[ $key ] : $default;
	};
	return new PointsTool(
		static function () use ( &$calls, $pick ): mixed {
			++$calls['customer'];
			$customer = $pick( 'customer', 7 );
			if ( $customer instanceof Throwable ) {
				throw $customer;
			}
			return $customer;
		},
		static function ( int $customer ) use ( &$calls, $pick ): mixed {
			++$calls['balance'];
			$balance = $pick( 'balance', 1470 );
			if ( $balance instanceof Throwable ) {
				throw $balance;
			}
			return $balance;
		},
		static function ( int $customer ) use ( &$calls, $pick ): mixed {
			++$calls['expiries'];
			$expiries = $pick( 'expiries', array() );
			if ( $expiries instanceof Throwable ) {
				throw $expiries;
			}
			return $expiries;
		},
		static function () use ( &$calls, $pick ): mixed {
			++$calls['tiers'];
			return $pick( 'tiers', tiers_neg05() );
		},
		static function ( int $customer ) use ( &$calls, $pick ): mixed {
			++$calls['url'];
			return $pick( 'url', 'https://tienda.test/mi-cuenta/bubble-points/' );
		},
		new PointsValue( $pick( 'to_pesos', null ) ),
		new Neg05Clock(),
		$composer
	);
}

/**
 * Busca un ítem por su referencia.
 *
 * @param array<string,mixed> $result Resultado de la herramienta.
 * @param string              $ref Referencia.
 * @return array<string,mixed>|null
 */
function item_neg05( array $result, string $ref ): ?array {
	foreach ( $result['items'] as $item ) {
		if ( $ref === $item['ref'] ) {
			return $item;
		}
	}
	return null;
}

/**
 * Concatena el texto de todos los ítems.
 *
 * @param array<string,mixed> $result Resultado de la herramienta.
 */
function text_neg05( array $result ): string {
	return implode( "\n", array_map( static fn( array $item ): string => (string) $item['text'], $result['items'] ) );
}

$unix = static fn( string $when ): int => ( new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) ) )->getTimestamp();

$scenarios = array();

// ------------------------------------------------------------------ camino normal

$scenarios['verificada con saldo'] = static function (): void {
	$tool   = tool_neg05( array(), $calls );
	$result = $tool->run( array() );
	check_neg05( 'points' === $result['tool'] && PointsTool::NAME === 'points', 'nombre' );
	check_neg05( false === $result['empty'] && 1.0 === $result['confidence'], 'respuesta con contenido' );
	check_neg05( 1 === count( $result['items'] ), 'saldo y canje viajan en el mismo ítem' );
	$balance = item_neg05( $result, 'b1' );
	check_neg05( null !== $balance && 'points' === $balance['kind'], 'ítem de saldo' );
	// 1.470 puntos alcanzan el tramo de 1.470 (cupón de $110.000) sin sobrante. La equivalencia lineal no se muestra.
	check_neg05( 11000000 === $balance['price_cents'], 'el importe del ítem es el del cupón: ' . var_export( $balance['price_cents'], true ) );
	check_neg05( str_starts_with( $balance['text'], 'Tienes 1.470 Bubble Points. Puedes canjearlos por un cupón de $110.000 (usa 1.470 puntos).' ), 'texto del tramo: ' . $balance['text'] );
	check_neg05( ! str_contains( $balance['text'], '$110.250' ) && ! str_contains( $balance['text'], 'restantes' ), 'sin equivalencia ni sobrante' );
	check_neg05( ! str_contains( $balance['text'], '@@' ) && ! str_contains( $balance['text'], '{{' ), 'sin restos de la plantilla' );
	check_neg05( 'https://tienda.test/mi-cuenta/bubble-points/' === $balance['url'], 'enlace de canje' );
	// Solo lectura: una consulta de cada cosa, sin escribir (no existe ningún puerto de escritura).
	check_neg05( array(
		'customer' => 1,
		'balance'  => 1,
		'expiries' => 1,
		'tiers'    => 1,
		'url'      => 1,
	) === $calls, 'una lectura de cada dato: ' . json_encode( $calls ) );
	$keys = array_keys( $balance );
	sort( $keys );
	check_neg05( array( 'available', 'entry_id', 'kind', 'label', 'price_cents', 'ref', 'source', 'text', 'url' ) === $keys, 'forma de ítem de IA14: ' . implode( ',', $keys ) );
};

$scenarios['texto por tramos'] = static function (): void {
	// Tramos reales del plugin (`config/coupons.php`): 1.000, 1.470, 2.130, … 9.060.
	$expected = array(
		999  => array( 'Tienes 999 Bubble Points. Te faltan 1 para tu primer cupón de $75.000.', null, null ),
		1000 => array( 'Tienes 1.000 Bubble Points. Puedes canjearlos por un cupón de $75.000 (usa 1.000 puntos).', 7500000, true ),
		1469 => array( 'Tienes 1.469 Bubble Points. Puedes canjearlos por un cupón de $75.000 (usa 1.000 puntos); los 469 restantes siguen en tu cuenta.', 7500000, true ),
		1470 => array( 'Tienes 1.470 Bubble Points. Puedes canjearlos por un cupón de $110.000 (usa 1.470 puntos).', 11000000, true ),
		9060 => array( 'Tienes 9.060 Bubble Points. Puedes canjearlos por un cupón de $680.000 (usa 9.060 puntos).', 68000000, true ),
	);
	foreach ( $expected as $points => $case ) {
		$result = tool_neg05( array( 'balance' => $points ), $calls )->run( array() );
		$item   = item_neg05( $result, 'b1' );
		check_neg05( 1 === count( $result['items'] ) && null !== $item, 'un solo ítem para ' . $points );
		check_neg05( str_starts_with( $item['text'], $case[0] ), $points . ': ' . $item['text'] );
		check_neg05( $case[1] === $item['price_cents'], $points . ' importe: ' . var_export( $item['price_cents'], true ) );
		check_neg05( $case[2] === ( null !== $item['url'] ? true : null ), $points . ' enlace solo si hay canje' );
		// Nunca la equivalencia lineal (999 → $74.925, 1.469 → $110.175).
		check_neg05( 0 === preg_match( '/\$(74\.925|110\.175|110\.250|679\.500)/', $item['text'] ), $points . ' sin equivalencia' );
	}
	// El mínimo sale de los tramos que lee, no de una cifra escrita.
	$other = tool_neg05(
		array(
			'balance' => 10,
			'tiers'   => array(
				array(
					'points' => 50,
					'price'  => 4000,
				),
			),
		),
		$calls
	)->run( array() );
	check_neg05( str_starts_with( $other['items'][0]['text'], 'Tienes 10 Bubble Points. Te faltan 40 para tu primer cupón de $4.000.' ), 'mínimo real: ' . $other['items'][0]['text'] );
};

$scenarios['con saldo cero'] = static function (): void {
	$tool   = tool_neg05( array( 'balance' => 0 ), $calls );
	$result = $tool->run( array() );
	check_neg05( false === $result['empty'] && 1 === count( $result['items'] ), 'solo el aviso de saldo cero' );
	$zero = $result['items'][0];
	check_neg05( null === $zero['price_cents'] && 0 === preg_match( '/\d|\$/', $zero['text'] ) && '' !== $zero['text'], 'texto sin cifras' );
	$login = tool_neg05( array( 'customer' => null ), $unused )->run( array() );
	check_neg05( $zero['text'] !== $login['items'][0]['text'], 'distinto del aviso de inicio de sesión' );
	// Una deuda por reembolso deja saldo negativo: se muestra igual que cero, sin revelar la deuda.
	$debt = tool_neg05( array( 'balance' => -350 ), $calls )->run( array() );
	check_neg05( $debt === $result, 'saldo negativo igual que cero' );
};

$scenarios['próximos vencimientos'] = static function () use ( $unix ): void {
	$world  = array(
		'balance'  => 0,
		'expiries' => array(
			array(
				'owner'      => 7,
				'amount'     => 110000,
				'expires_at' => $unix( '2027-01-10 04:59:59' ),
			),
			array(
				'owner'      => 7,
				'amount'     => 75000,
				'expires_at' => $unix( '2026-12-24 12:00:00' ),
			),
			array(
				'owner'      => 7,
				'amount'     => 160000,
				'expires_at' => $unix( '2026-12-18 12:00:00' ),
			),
			array(
				'owner'      => 7,
				'amount'     => 75000,
				'expires_at' => new DateTimeImmutable( '2027-02-01 12:00:00', new DateTimeZone( 'UTC' ) ),
			),
			array(
				'owner'      => 7,
				'amount'     => 75000,
				'expires_at' => $unix( '2027-03-01 12:00:00' ),
			),
		),
	);
	$result = tool_neg05( $world, $calls )->run( array() );
	$first  = item_neg05( $result, 'e1' );
	$second = item_neg05( $result, 'e2' );
	$third  = item_neg05( $result, 'e3' );
	check_neg05( null !== $first && null !== $second && null !== $third && null === item_neg05( $result, 'e4' ), 'tres como máximo, sin el vencido' );
	check_neg05( str_contains( $first['text'], '24/12/2026' ) && str_contains( $first['text'], '$75.000' ) && 7500000 === $first['price_cents'], 'el más próximo primero: ' . $first['text'] );
	// 04:59:59 UTC del 10 de enero es todavía el 9 en Bogotá (UTC-5).
	check_neg05( str_contains( $second['text'], '09/01/2027' ) && str_contains( $second['text'], '$110.000' ), 'fecha en hora de Bogotá: ' . $second['text'] );
	check_neg05( str_contains( $third['text'], '01/02/2027' ), 'acepta fecha como objeto' );
	check_neg05( 0 === preg_match( '/24\/12\/2026.*18\/12|18\/12/s', text_neg05( $result ) ), 'el vencido no sale' );
	check_neg05( null === item_neg05( $result, 'r1' ) && null === item_neg05( $result, 'b1' )['url'], 'sin saldo no hay canje' );
};

$scenarios['vencimientos con datos manipulados'] = static function () use ( $unix ): void {
	$bad    = array(
		array(
			'owner'      => 7,
				'amount'     => -5,
			'expires_at' => $unix( '2027-01-01 12:00:00' ),
		),
		array(
			'owner'      => 7,
				'amount'     => 'abc',
			'expires_at' => $unix( '2027-01-01 12:00:00' ),
		),
		array(
			'owner'      => 7,
				'amount'     => 0,
			'expires_at' => $unix( '2027-01-01 12:00:00' ),
		),
		array(
			'owner'      => 7,
				'amount'     => 75000,
			'expires_at' => '2027-01-01',
		),
		array(
			'owner'      => 7,
				'amount'     => 75000,
			'expires_at' => PHP_INT_MAX,
		),
		array(
			'owner'      => 7,
				'amount'     => 75000,
			'expires_at' => $unix( '2026-12-19 17:00:00' ),
		),
		array(
			'owner'  => 7,
			'amount' => 75000,
		),
		'texto',
		null,
		array(
			'owner'      => 7,
				'amount'     => 1.0e30,
			'expires_at' => $unix( '2027-01-01 12:00:00' ),
		),
	);
	$result = tool_neg05(
		array(
			'balance'  => 0,
			'expiries' => $bad,
		),
		$calls
	)->run( array() );
	check_neg05( 1 === count( $result['items'] ), 'solo queda el aviso de saldo cero: ' . count( $result['items'] ) );
	$not_list = tool_neg05(
		array(
			'balance'  => 0,
			'expiries' => 'no es una lista',
		),
		$calls
	)->run( array() );
	check_neg05( 1 === count( $not_list['items'] ), 'vencimientos que no son lista se ignoran' );
	// Un fallo al leer vencimientos no tumba el saldo.
	$failing = tool_neg05( array( 'expiries' => new RuntimeException( 'x' ) ), $calls )->run( array() );
	check_neg05( null !== item_neg05( $failing, 'b1' ) && null === item_neg05( $failing, 'e1' ), 'saldo sin vencimientos' );
};

$scenarios['cupones de otra clienta'] = static function () use ( $unix ): void {
	$when  = $unix( '2027-01-10 12:00:00' );
	$mine  = array(
		'owner'      => 7,
		'amount'     => 75000,
		'expires_at' => $when,
	);
	$world = array(
		'balance'  => 0,
		'expiries' => array(
			array(
				'owner'      => 99,
				'amount'     => 999000,
				'expires_at' => $when,
			),
			array(
				'owner'      => '7',
				'amount'     => 888000,
				'expires_at' => $when,
			),
			array(
				'owner'      => null,
				'amount'     => 777000,
				'expires_at' => $when,
			),
			array(
				'amount'     => 666000,
				'expires_at' => $when,
			),
			$mine,
		),
	);
	$result = tool_neg05( $world, $calls )->run( array() );
	check_neg05( null !== item_neg05( $result, 'e1' ) && null === item_neg05( $result, 'e2' ), 'solo el cupón propio' );
	check_neg05( str_contains( $result['items'][1]['text'], '$75.000' ) && 0 === preg_match( '/999|888|777|666/', text_neg05( $result ) ), 'nada de otras clientas' );
	// Otra clienta verificada ve solo los suyos con la misma lista.
	$other = tool_neg05( $world + array( 'customer' => 99 ), $calls )->run( array() );
	check_neg05( str_contains( $other['items'][1]['text'], '$999.000' ) && null === item_neg05( $other, 'e2' ), 'cada clienta, los suyos' );
};

$scenarios['horizonte de vencimientos'] = static function (): void {
	$now    = ( new DateTimeImmutable( '2026-12-19 17:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	$edges  = array(
		'60 días'  => array( $now + 60 * 86400, true ),
		'62 días'  => array( $now + 62 * 86400, true ),
		'62 días y un segundo' => array( $now + 62 * 86400 + 1, false ),
		'un segundo' => array( $now + 1, true ),
		'ahora'    => array( $now, false ),
		'cinco años' => array( $now + 5 * 365 * 86400, false ),
	);
	foreach ( $edges as $name => $edge ) {
		$result = tool_neg05(
			array(
				'balance'  => 0,
				'expiries' => array(
					array(
						'owner'      => 7,
						'amount'     => 1000,
						'expires_at' => $edge[0],
					),
				),
			),
			$calls
		)->run( array() );
		check_neg05( $edge[1] === ( null !== item_neg05( $result, 'e1' ) ), 'horizonte: ' . $name );
	}
};

// ------------------------------------------------------------------ identidad

$scenarios['sin verificar: igual con y sin puntos'] = static function (): void {
	$rich   = tool_neg05(
		array(
			'customer' => null,
			'balance'  => 99999,
			'expiries' => array(
				array(
					'amount'     => 75000,
					'expires_at' => 1893456000,
				),
			),
		),
		$rich_calls
	)->run( array() );
	$poor   = tool_neg05(
		array(
			'customer' => null,
			'balance'  => 0,
		),
		$poor_calls
	)->run( array() );
	check_neg05( $rich === $poor, 'respuesta idéntica con y sin puntos' );
	check_neg05( false === $rich['empty'] && 1 === count( $rich['items'] ) && 'l1' === $rich['items'][0]['ref'], 'ofrece iniciar sesión' );
	check_neg05( 0 === $rich_calls['balance'] + $rich_calls['expiries'] + $rich_calls['tiers'] + $rich_calls['url'], 'no consulta nada antes de verificar' );
	$text = $rich['items'][0]['text'];
	check_neg05( 0 === preg_match( '/\d|\$/', $text ) && null === $rich['items'][0]['price_cents'] && null === $rich['items'][0]['url'], 'solo explica el programa, sin cifras ni enlaces' );
	check_neg05( 1 === preg_match( '/sesi[oó]n/u', $text ), 'menciona iniciar sesión' );
};

$scenarios['identidad inválida equivale a no verificada'] = static function (): void {
	$reference = tool_neg05( array( 'customer' => null ), $calls )->run( array() );
	foreach ( array( 0, -3, '7', 7.0, true, 'abc', array( 7 ), new RuntimeException( 'x' ), new Error( 'x' ) ) as $customer ) {
		$result = tool_neg05( array( 'customer' => $customer ), $calls )->run( array() );
		check_neg05( $reference === $result, 'identidad no válida: ' . gettype( $customer ) );
		check_neg05( 0 === $calls['balance'], 'sin lectura de saldo para ' . gettype( $customer ) );
	}
};

$scenarios['vínculo solo por código'] = static function (): void {
	// `LinkThreads::recognise()` devuelve null para un hilo sin clienta propia comprobada, aunque su vínculo `code`
	// lo una con una clienta con cuenta. La herramienta recibe ese resultado: no hay otro camino a la clienta.
	$recognise = static fn( string $thread ): ?int => 'cuenta' === $thread ? 7 : null;
	$linked    = tool_neg05( array( 'customer' => $recognise( 'whatsapp-por-codigo' ) ), $calls )->run( array() );
	$anonymous = tool_neg05( array( 'customer' => null ), $unused )->run( array() );
	check_neg05( $linked === $anonymous && 0 === $calls['balance'], 'el código no identifica' );
	$account = tool_neg05( array( 'customer' => $recognise( 'cuenta' ) ), $calls )->run( array() );
	check_neg05( null !== item_neg05( $account, 'b1' ) && 1 === $calls['balance'], 'la cuenta sí' );
	// La identidad no puede venir de los argumentos que escribe el modelo ni la clienta.
	foreach ( array( array( 'customer_id' => '7' ), array( 'query' => 'saldo' ), array( 0 => 'x' ) ) as $args ) {
		try {
			tool_neg05( array(), $calls )->run( $args );
			check_neg05( false, 'argumentos ajenos aceptados' );
		} catch ( InvalidArgumentException $error ) {
			check_neg05( 'tool_args' === $error->getMessage() && 0 === $calls['customer'], 'argumentos ajenos rechazados antes de leer' );
		}
	}
};

// ------------------------------------------------------------------ fallos y límites

$scenarios['fallo del sistema de puntos'] = static function (): void {
	foreach ( array(
		'lanza' => new RuntimeException( 'secreto: saldo de otra clienta' ),
		'error' => new Error( 'x' ),
		'texto' => 'mil',
		'float' => 1470.0,
		'bool'  => true,
		'nulo'  => null,
		'lista' => array( 1470 ),
		'num'   => '1470',
	) as $name => $balance ) {
		$result = tool_neg05( array( 'balance' => $balance ), $calls )->run( array() );
		check_neg05( true === $result['empty'] && 0.0 === $result['confidence'] && array() === $result['items'], 'vacío si falla (' . $name . ')' );
		check_neg05( ! str_contains( json_encode( $result ), 'secreto' ), 'no filtra el mensaje del error' );
	}
	// Un fallo de la plantilla tampoco inventa texto.
	$broken = new PointsTool(
		static fn(): int => 7,
		static fn( int $customer ): int => 100,
		static fn( int $customer ): array => array(),
		static fn(): array => array(),
		static fn( int $customer ): string => '',
		new PointsValue(),
		new Neg05Clock(),
		new class() implements ReplyComposer {
			/**
			 * Siempre falla.
			 *
			 * @param string                $template Plantilla.
			 * @param array<string, string> $variables Valores.
			 * @throws InvalidArgumentException Siempre.
			 */
			public function render( string $template, array $variables = array() ): string {
				throw new InvalidArgumentException( 'invalid_template' );
			}
		}
	);
	$result = $broken->run( array() );
	check_neg05( true === $result['empty'] && array() === $result['items'], 'plantilla rota da vacío' );
	// Sin identidad la plantilla rota también cierra en vacío: nunca texto inventado.
	$login = new PointsTool(
		static fn(): ?int => null,
		static fn( int $customer ): int => 100,
		static fn( int $customer ): array => array(),
		static fn(): array => array(),
		static fn( int $customer ): string => '',
		new PointsValue(),
		new Neg05Clock(),
		new class() implements ReplyComposer {
			/**
			 * Siempre falla.
			 *
			 * @param string                $template Plantilla.
			 * @param array<string, string> $variables Valores.
			 * @throws InvalidArgumentException Siempre.
			 */
			public function render( string $template, array $variables = array() ): string {
				throw new InvalidArgumentException( 'invalid_template' );
			}
		}
	);
	check_neg05( true === $login->run( array() )['empty'], 'sin identidad y sin plantilla, vacío' );
};

$scenarios['redondeo y regla del plugin'] = static function (): void {
	// Regla del plugin: `points_to_currency()` = (int) round( puntos * 75000 / 1000 ).
	$plugin = static fn( int $points ): int => (int) round( ( $points * 75000 ) / 1000 );
	$value  = new PointsValue();
	foreach ( array( 0, 1, 7, 999, 1000, 1470, 2130, 9060, 123456, 1000000, 999999999, 1000000000 ) as $points ) {
		check_neg05( $plugin( $points ) * 100 === $value->cents( $points ), 'igual que el plugin: ' . $points );
	}
	check_neg05( 7500 === $value->cents( 1 ), 'un punto son 75 pesos' );
	check_neg05( null === $value->cents( -1 ) && null === $value->cents( 1000000001 ) && null === $value->cents( PHP_INT_MAX ), 'negativo y enorme' );
	// Delegar en la función del plugin: medio centavo hacia arriba, nunca con coma flotante en el resultado.
	$cases = array(
		array( 1234.5, 123450 ),
		array( 0.005, 1 ),
		array( 0.004, 0 ),
		array( 249999.995, 25000000 ),
		array( '1470.50', 147050 ),
		array( 110250, 11025000 ),
	);
	foreach ( $cases as $case ) {
		$delegated = new PointsValue( static fn( int $points ): mixed => $case[0] );
		check_neg05( $case[1] === $delegated->cents( 10 ), 'delegado ' . var_export( $case[0], true ) . ' → ' . var_export( $delegated->cents( 10 ), true ) );
	}
	foreach ( array( -1, -0.5, NAN, INF, 'abc', '1e5', null, true, array(), '1,5', 1.0e30 ) as $bad ) {
		$delegated = new PointsValue( static fn( int $points ): mixed => $bad );
		check_neg05( null === $delegated->cents( 10 ), 'delegado inválido: ' . var_export( $bad, true ) );
	}
	// La función del plugin como cadena (como la conecta el montaje), tomada del archivo real si existe.
	$plugin_file = $GLOBALS['root'] . '/../bubble-points/ajax/redeem.php';
	if ( ! function_exists( 'points_to_currency' ) && is_file( $plugin_file ) && 1 === preg_match( '/function points_to_currency\(.*?\n}\n/s', (string) file_get_contents( $plugin_file ), $source ) ) {
		eval( $source[0] ); // phpcs:ignore -- Solo la prueba, con el código del propio plugin.
	}
	check_neg05( function_exists( 'points_to_currency' ), 'se encontró points_to_currency del plugin' );
	$named = new PointsValue( 'points_to_currency' );
	foreach ( array( 0, 1, 999, 1470, 9060, 1000000000 ) as $points ) {
		check_neg05( points_to_currency( $points ) * 100 === $named->cents( $points ) && $named->cents( $points ) === $value->cents( $points ), 'cadena igual a la regla local: ' . $points );
	}
	check_neg05( 7500 === ( new PointsValue( 'points_to_currency' ) )->cents( 1 ), 'cadena del plugin' );
	foreach ( array( 'no_existe_neg05', '', 'Clase::noExiste' ) as $name ) {
		try {
			new PointsValue( $name );
			check_neg05( false, 'cadena no invocable aceptada: ' . $name );
		} catch ( InvalidArgumentException $error ) {
			check_neg05( 'invalid_rule' === $error->getMessage(), 'cadena no invocable rechazada' );
		}
	}
	$throwing = new PointsValue( static fn( int $points ): int => throw new RuntimeException( 'x' ) );
	check_neg05( null === $throwing->cents( 10 ), 'delegado que lanza' );
	check_neg05( '1.470' === PointsValue::format_points( 1470 ) && '0' === PointsValue::format_points( 0 ) && '1.000.000.000' === PointsValue::format_points( 1000000000 ), 'formato de puntos' );
	// Una regla delegada válida no cambia lo que se muestra: el texto sale de los tramos, no de la equivalencia.
	$tool   = tool_neg05(
		array(
			'balance'  => 1000,
			'to_pesos' => static fn( int $points ): int => $points * 50,
		),
		$calls
	)->run( array() );
	check_neg05( 7500000 === $tool['items'][0]['price_cents'] && ! str_contains( $tool['items'][0]['text'], '$50.000' ), 'la equivalencia no se muestra' );
	// Delegado roto: sin equivalencia confiable no hay respuesta con pesos, hay traspaso.
	$broken = tool_neg05( array( 'to_pesos' => static fn( int $points ): mixed => 'abc' ), $calls )->run( array() );
	check_neg05( true === $broken['empty'], 'delegado roto da vacío' );
};

$scenarios['saldo enorme'] = static function (): void {
	foreach ( array( PHP_INT_MAX, 1000000001, 10 ** 15 ) as $balance ) {
		$result = tool_neg05( array( 'balance' => $balance ), $calls )->run( array() );
		check_neg05( true === $result['empty'] && array() === $result['items'], 'fuera de rango: ' . $balance );
	}
	$top = tool_neg05( array( 'balance' => 1000000000 ), $calls )->run( array() );
	check_neg05( false === $top['empty'] && 68000000 === $top['items'][0]['price_cents'], 'el tope exacto usa el mayor tramo' );
	check_neg05( str_starts_with( $top['items'][0]['text'], 'Tienes 1.000.000.000 Bubble Points. Puedes canjearlos por un cupón de $680.000 (usa 9.060 puntos); los 999.990.940 restantes' ), 'texto del tope: ' . $top['items'][0]['text'] );
};

$scenarios['tramos y enlace manipulados'] = static function (): void {
	$reference = tool_neg05( array( 'tiers' => array() ), $calls )->run( array() );
	check_neg05( 1 === count( $reference['items'] ) && null === $reference['items'][0]['url'] && 'Tienes 1.470 Bubble Points.' === $reference['items'][0]['text'], 'sin tramos solo el saldo: ' . $reference['items'][0]['text'] );
	foreach ( array(
		'texto'    => 'no es lista',
		'negativo' => array(
			array(
				'points' => -5,
				'price'  => 1000,
			),
		),
		'cero'     => array(
			array(
				'points' => 0,
				'price'  => 1000,
			),
		),
		'precio'   => array(
			array(
				'points' => 100,
				'price'  => 'x',
			),
		),
		'sin clave' => array( array( 'points' => 100 ) ),
		'enorme'   => array(
			array(
				'points' => 100,
				'price'  => PHP_INT_MAX,
			),
		),
		'basura'   => array( 'x', null, 4 ),
	) as $name => $tiers ) {
		$result = tool_neg05( array( 'tiers' => $tiers ), $calls )->run( array() );
		check_neg05( 1 === count( $result['items'] ) && 'Tienes 1.470 Bubble Points.' === $result['items'][0]['text'], 'tramos inválidos ignorados: ' . $name );
	}
	// Tramos desordenados y repetidos: se elige el mayor que alcanza.
	$mixed  = array(
		array(
			'points' => 2130,
			'price'  => 160000,
		),
		array(
			'points' => 1000,
			'price'  => 75000,
		),
		array(
			'points' => 1470,
			'price'  => 110000,
		),
		array(
			'points' => 1470,
			'price'  => 110000,
		),
	);
	$result = tool_neg05(
		array(
			'balance' => 2000,
			'tiers'   => $mixed,
		),
		$calls
	)->run( array() );
	check_neg05( str_contains( $result['items'][0]['text'], '(usa 1.470 puntos); los 530 restantes' ), 'elige el mayor tramo alcanzable: ' . $result['items'][0]['text'] );
	// Enlaces que no son https, con control, demasiado largos o no textuales no salen.
	foreach ( array( 'javascript:alert(1)', 'http://tienda.test/x', "https://tienda.test/\n/x", 'https://tienda.test/<script>', str_repeat( 'a', 400 ), 12, null, '', 'https://' . str_repeat( 'a', 300 ) . '.test/' ) as $url ) {
		$result = tool_neg05( array( 'url' => $url ), $calls )->run( array() );
		$redeem = item_neg05( $result, 'b1' );
		check_neg05( null !== $redeem && str_contains( $redeem['text'], 'canjearlos' ) && null === $redeem['url'], 'enlace descartado: ' . var_export( $url, true ) );
	}
};

// ------------------------------------------------------------------ fuentes y capas

$scenarios['textos fuente y capas'] = static function () use ( $root ): void {
	$source = (string) file_get_contents( $root . '/messages/es_CO/points.md' );
	check_neg05( '' !== trim( $source ) && 0 === preg_match( '/<|>|\r|\$|\d/', $source ), 'texto plano con LF y sin cifras escritas' );
	preg_match_all( '/^@@ ([a-z]+)$/m', $source, $sections );
	$allowed = array(
		'login'  => array(),
		'zero'   => array(),
		'short'  => array( 'missing', 'points', 'redeem_value' ),
		'redeem' => array( 'points', 'redeem_points', 'redeem_value', 'rest' ),
		'exact'  => array( 'points', 'redeem_points', 'redeem_value' ),
		'plain'  => array( 'points' ),
		'expiry' => array( 'date', 'value' ),
	);
	check_neg05( array_keys( $allowed ) === $sections[1], 'secciones: ' . implode( ',', $sections[1] ) );
	// Cada sección usa exactamente sus marcadores: ni uno de otra sección ni uno que falte.
	$parts = (array) preg_split( '/^@@ [a-z]+\R/m', $source );
	array_shift( $parts );
	check_neg05( count( $parts ) === count( $allowed ), 'una parte por sección' );
	foreach ( array_keys( $allowed ) as $index => $name ) {
		preg_match_all( '/\{\{([a-z_]+)\}\}/', $parts[ $index ], $found );
		$names = array_values( array_unique( $found[1] ) );
		sort( $names );
		check_neg05( $allowed[ $name ] === $names, 'marcadores de ' . $name . ': ' . implode( ',', $names ) );
		check_neg05( 1 === preg_match( '/\S/', $parts[ $index ] ), 'sección con texto: ' . $name );
	}
	$names = array_values( array_unique( array_merge( ...array_values( $allowed ) ) ) );
	sort( $names );
	check_neg05( array( 'date', 'missing', 'points', 'redeem_points', 'redeem_value', 'rest', 'value' ) === $names, 'unión de marcadores para el compilador' );
	check_neg05( 0 === preg_match( '/gratis|descuento del|urgente|última oportunidad|solo hoy|no te lo pierdas/iu', $source ), 'sin presión ni promesas' );
	foreach ( array( 'Application/Assistant/Tools/PointsTool', 'Application/Loyalty/PointsValue' ) as $file ) {
		$raw  = (string) file_get_contents( $root . '/src/' . $file . '.php' );
		$code = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $raw );
		check_neg05( 0 === preg_match( '/use\s+BSC.Chat.Infrastructure|\bwp_|\$wpdb|\bWC\(|get_option|get_user_meta|\bWP_|bsc_bp_|BSC_Bubble_Points|points_to_currency/', $code ), $file . ' no depende de Infrastructure, WordPress ni del plugin' );
		check_neg05( ! str_contains( $raw, "\r" ) && str_starts_with( $raw, "<?php\n" ), $file . ' con LF' );
		check_neg05( 1 === preg_match( '/declare\(strict_types=1\);/', $raw ), $file . ' con tipos estrictos' );
	}
};

// Dos pasadas: la segunda en orden inverso, para descartar dependencia entre escenarios.
foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $pass ) {
	foreach ( $pass as $name => $run ) {
		$run();
	}
}

echo 'NEG05 OK Bubble Points en el chat: ' . count( $scenarios ) . " escenarios en dos pasadas.\n";
