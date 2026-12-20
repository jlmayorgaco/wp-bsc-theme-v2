<?php
/**
 * Conexión de compra, posventa, talleres y fidelización en `Module` (OPS04).
 *
 * Sin WordPress ni MySQL: `wpdb` es un doble que anota las consultas y los ganchos de `add_action` se anotan. Cubre el mapa
 * de operaciones frente a OpenAPI, las rutas que dejaron de dar 404, las banderas apagadas por defecto, los ganchos de
 * pedido registrados una sola vez, la paridad con el chat apagado y los dos adaptadores nuevos (`AuditStore::search`,
 * `CorpusCases`, `PointsSource`). El turno del campo de pruebas y las rutas reales se prueban contra el sitio local.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\CorpusCases;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Store\PointsSource;
use BSC\Chat\Module;

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** Doble de `wpdb`: sustituye marcadores, anota las consultas y devuelve lo que la prueba le diga. */
class wpdb {
	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $last_error = '';
	/** @var list<string> */
	public array $log = array();
	/** @var array<int,array<string,mixed>> */
	public array $rows = array();
	public int|false $affected = 1;

	public function prepare( string $sql, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			static function ( array $found ) use ( &$i, $args ): string {
				$value = $args[ $i++ ] ?? '';
				return '%d' === $found[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$sql
		);
	}

	public function get_results( string $sql, string $mode = 'OBJECT' ): array {
		$this->log[] = $sql;
		return $this->rows;
	}

	public function query( string $sql ): int|false {
		$this->log[] = $sql;
		return $this->affected;
	}

	public function get_var( string $sql ): ?string {
		$this->log[] = $sql;
		return '3';
	}
}

/** @var list<array{string,mixed,int}> Ganchos que `Module` pide colgar. */
$GLOBALS['ops04_hooks'] = array();
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['ops04_hooks'][] = array( $hook, $callback, $priority );
	return true;
}

function ops04_check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $what );
	}
}

/** Lee o fija una propiedad estática privada de `Module`. */
function ops04_state( string $name, mixed $value = null, bool $write = false ): mixed {
	$property = new ReflectionProperty( Module::class, $name );
	if ( $write ) {
		$property->setValue( null, $value );
		return null;
	}
	return $property->getValue();
}

/** Llama a un método estático privado de `Module`. */
function ops04_call( string $method, mixed ...$args ): mixed {
	return ( new ReflectionMethod( Module::class, $method ) )->invoke( null, ...$args );
}

/** Deja `Module` como recién arrancado en el modo pedido y con las banderas dadas. */
function ops04_setup( string $mode, array $flags = array() ): void {
	foreach ( array( 'BSC_CHAT_WORKSHOPS', 'BSC_CHAT_LOYALTY', 'BSC_CHAT_EXTENSIONS' ) as $name ) {
		putenv( $name );
	}
	foreach ( $flags as $name => $value ) {
		putenv( $name . '=' . $value );
	}
	ops04_state( 'mode', $mode, true );
	ops04_state( 'services', array(), true );
	$GLOBALS['ops04_hooks'] = array();
}

/** Operaciones declaradas en `Routes::OPERATIONS` y en los descriptores `routes/*.php`. */
function ops04_declared(): array {
	$ids = array_keys( ( new ReflectionClassConstant( \BSC\Chat\Http\Routes::class, 'OPERATIONS' ) )->getValue() );
	foreach ( glob( __DIR__ . '/../../routes/*.php' ) as $file ) {
		foreach ( (array) require $file as $route ) {
			if ( is_array( $route ) && isset( $route['operation'] ) ) {
				$ids[] = (string) $route['operation'];
			}
		}
	}
	return $ids;
}

$scenarios = array(
	'el mapa de las 39 operaciones de OpenAPI coincide con las declaradas' => static function (): void {
		preg_match_all( '/operationId:\s*([A-Za-z]+_[A-Za-z_]+)/', (string) file_get_contents( __DIR__ . '/../../../../docs/chat-bsc/openapi.yaml' ), $found );
		$api = array_unique( $found[1] );
		sort( $api );
		ops04_check( 39 === count( $api ), 'OpenAPI declara 39 operaciones, no ' . count( $api ) );
		$declared = ops04_declared();
		ops04_check( count( $declared ) === count( array_unique( $declared ) ), 'ninguna operación repetida entre Routes y los descriptores' );
		// Las cuatro operaciones Meta_* son los webhooks: viven fuera de Routes (el descriptor prohíbe /webhooks) y los atiende WebhookController.
		$missing = array_values( array_diff( $api, $declared ) );
		ops04_check( array( 'Meta_ingest_instagram', 'Meta_ingest_whatsapp', 'Meta_verify_instagram', 'Meta_verify_whatsapp' ) === $missing, 'solo faltan los cuatro webhooks de Meta: ' . implode( ',', $missing ) );
		$routed = array_keys( ( new ReflectionClassConstant( \BSC\Chat\Http\Routes::class, 'OPERATIONS' ) )->getValue() );
		ops04_check( 35 === count( $routed ) && array() === array_diff( $routed, $api ), 'las 35 de Routes::OPERATIONS están en OpenAPI' );
	},
	'cada operación sin manejador de las fichas conectadas tiene un controlador que la enlaza, y las pendientes constan' => static function (): void {
		$source = '';
		foreach ( glob( __DIR__ . '/../../src/Http/*Controller.php' ) as $file ) {
			$source .= (string) file_get_contents( $file );
		}
		foreach ( array( 'Playground_state', 'Playground_turn', 'Playground_save', 'ChannelSetup_checklist', 'Audit_list', 'Extensions_list', 'Extensions_preview', 'Extensions_confirm', 'Followups_list', 'Followups_cancel', 'Followups_rules', 'Followups_update' ) as $operation ) {
			ops04_check( 1 === substr_count( $source, "'" . $operation . "'" ), 'un solo controlador enlaza ' . $operation );
		}
		// Las cuatro operaciones de privacidad siguen sin conectar a propósito (bóveda de exportación): ningún controlador las nombra.
		foreach ( array( 'Audit_review', 'Audit_export', 'Audit_download', 'Audit_erase' ) as $operation ) {
			ops04_check( ! str_contains( $source, "'" . $operation . "'" ), $operation . ' queda sin enlazar' );
		}
		$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
		foreach ( array( 'ExtensionsController', 'FollowupsController', 'ChannelSetupController', 'AuditController', 'playground_controller' ) as $name ) {
			ops04_check( str_contains( $module, $name ), 'Module conecta ' . $name );
		}
		foreach ( array( 'extension_unavailable', 'followups_unavailable', 'setup_unavailable', 'audit_unavailable', 'testbed_unavailable' ) as $code ) {
			ops04_check( 1 === preg_match( "/'" . $code . "'\\s*=>\\s*static/", $module ), 'grupo contenido ' . $code );
		}
	},
	'las banderas nuevas están apagadas por defecto y solo cuentan con el módulo encendido' => static function (): void {
		ops04_setup( 'simulation' );
		foreach ( array( 'workshops_on', 'loyalty_on' ) as $method ) {
			ops04_check( false === ops04_call( $method ), $method . ' apagada sin variable' );
		}
		ops04_setup( 'simulation', array( 'BSC_CHAT_WORKSHOPS' => '1', 'BSC_CHAT_LOYALTY' => 'true' ) );
		ops04_check( true === ops04_call( 'workshops_on' ) && true === ops04_call( 'loyalty_on' ), 'encendidas con 1 y true' );
		ops04_setup( 'simulation', array( 'BSC_CHAT_WORKSHOPS' => 'sí', 'BSC_CHAT_LOYALTY' => '0' ) );
		ops04_check( false === ops04_call( 'workshops_on' ) && false === ops04_call( 'loyalty_on' ), 'un valor inválido o 0 no enciende' );
		ops04_setup( 'off', array( 'BSC_CHAT_WORKSHOPS' => '1', 'BSC_CHAT_LOYALTY' => '1' ) );
		ops04_check( false === ops04_call( 'workshops_on' ) && false === ops04_call( 'loyalty_on' ), 'con el chat apagado nada se enciende' );
		ops04_setup( 'off' );
	},
	'los ganchos de pedido de Talleres se registran una sola vez, a prioridad 20, y nada con la bandera apagada' => static function (): void {
		ops04_setup( 'simulation' );
		ops04_call( 'connect_workshops' );
		ops04_check( array() === $GLOBALS['ops04_hooks'], 'apagada: ni un gancho' );
		ops04_setup( 'simulation', array( 'BSC_CHAT_WORKSHOPS' => '1' ) );
		ops04_call( 'connect_workshops' );
		ops04_call( 'connect_workshops' );
		$hooks = array_column( $GLOBALS['ops04_hooks'], 0 );
		sort( $hooks );
		$expected = array( 'bsc_wompi_payment_verified', 'bsc_workshops_expire_order', 'bsc_workshops_retry_order', 'woocommerce_order_refunded', 'woocommerce_order_status_changed', 'woocommerce_payment_complete' );
		ops04_check( $expected === $hooks, 'los seis ganchos, una vez cada uno: ' . implode( ',', $hooks ) );
		foreach ( $GLOBALS['ops04_hooks'] as $hook ) {
			ops04_check( array( Module::class, 'on_workshop_order' ) === $hook[1] && 20 === $hook[2], 'prioridad 20 (Talleres sincroniza a 10) y gancho público: ' . $hook[0] );
		}
		ops04_setup( 'off', array( 'BSC_CHAT_WORKSHOPS' => '1' ) );
		ops04_call( 'connect_workshops' );
		ops04_check( array() === $GLOBALS['ops04_hooks'], 'con el chat apagado no se cuelga nada (paridad)' );
		ops04_setup( 'off' );
	},
	'el gancho de pedido no hace nada con la bandera apagada, con un pedido inválido ni cuando el esquema falla' => static function (): void {
		ops04_setup( 'simulation' );
		Module::on_workshop_order( 12 );
		Module::on_workshop_order( 'x' );
		Module::on_workshop_order( null );
		ops04_setup( 'simulation', array( 'BSC_CHAT_WORKSHOPS' => '1' ) );
		// Sin base de datos el servicio no se puede construir: el gancho lo contiene y no lanza al pedido.
		Module::on_workshop_order( 12 );
		ops04_check( null !== Module::failure(), 'la falla queda contenida con un código fijo' );
		ops04_setup( 'off' );
	},
	'AuditStore::search lee con filtros preparados y falla cerrado' => static function (): void {
		$db           = new wpdb();
		$work         = new UnitOfWork( $db );
		$store        = new AuditStore( $db, $work );
		$db->rows     = array( array( 'change_id' => '9', 'entity' => 'thread', 'ref_id' => null, 'version' => '1', 'actor_id' => null, 'reason' => null, 'recorded_at' => '2026-12-01 10:00:00.000000' ) );
		$rows         = $store->search( 1, array( 'actor' => 7, 'entity' => "co'm_%", 'action' => 'a', 'from' => '2026-12-01 00:00:00', 'to' => '2026-12-02 00:00:00' ), 50, 21 );
		$sql          = $db->log[0];
		ops04_check( 1 === count( $rows ) && 'thread' === $rows[0]['entity'], 'devuelve las filas' );
		ops04_check( str_contains( $sql, 'team_id=1' ) && str_contains( $sql, 'actor_id=7' ) && str_contains( $sql, 'change_id<50' ) && str_contains( $sql, 'ORDER BY change_id DESC LIMIT 21' ), 'equipo, actor, cursor y orden' );
		ops04_check( str_contains( $sql, 'co\\\'m\\\\_\\\\%.%' ), 'el comodín del prefijo se escapa: ' . $sql );
		ops04_check( str_contains( $sql, 'recorded_at>=' ) && str_contains( $sql, 'recorded_at<' ), 'rango con fin excluido' );
		$db->last_error = 'caído';
		try {
			$store->search( 1, array(), null, 10 );
			throw new LogicException( 'no falló' );
		} catch ( RuntimeException $error ) {
			ops04_check( 'change_search_failed' === $error->getMessage(), 'un fallo de la base no parece un registro vacío' );
		}
		$db->last_error = '';
		foreach ( array( array( 0, 10 ), array( 1, 0 ), array( 1, 502 ) ) as $bad ) {
			try {
				$store->search( $bad[0], array(), null, $bad[1] );
				throw new LogicException( 'aceptó una entrada inválida' );
			} catch ( InvalidArgumentException $error ) {
				ops04_check( 'invalid_change_search' === $error->getMessage(), 'entrada inválida rechazada' );
			}
		}
	},
	'CorpusCases agrega una vez y el texto viaja en hexadecimal' => static function (): void {
		$db    = new wpdb();
		$cases = new CorpusCases( $db );
		$case  = array( 'id' => 'pg-0123456789abcdef', 'category' => 'saludo', 'text' => 'hola ñandú', 'channel' => 'web', 'expect_route' => 'reply', 'critical' => true );
		ops04_check( true === $cases->add( 1, $case, 7, 100 ), 'primera vez: creado' );
		ops04_check( str_contains( $db->log[0], 'INSERT IGNORE' ) && str_contains( $db->log[0], bin2hex( 'hola ñandú' ) ) && ! str_contains( $db->log[0], 'ñandú' ), 'texto en hexadecimal, nunca en claro' );
		$db->affected = 0;
		ops04_check( false === $cases->add( 1, $case, 7, 101 ), 'repetido: no creado' );
		$db->affected = false;
		try {
			$cases->add( 1, $case, 7, 102 );
			throw new LogicException( 'no falló' );
		} catch ( RuntimeException $error ) {
			ops04_check( 'corpus_write_failed' === $error->getMessage(), 'un fallo de escritura no se toma por repetido' );
		}
		ops04_check( 3 === $cases->total( 1 ), 'cuenta del equipo' );
	},
	'PointsSource lee los tramos reales y solo cupones propios, vigentes y sin usar' => static function (): void {
		$db     = new wpdb();
		$source = new PointsSource( $db, __DIR__ . '/../../../bubble-points/config/coupons.php' );
		$tiers  = $source->tiers();
		ops04_check( count( $tiers ) >= 3 && 1000 === $tiers[0]['points'] && 75000 === $tiers[0]['price'], 'tramos del plugin, de menor a mayor' );
		ops04_check( $tiers === array_values( $tiers ) && $tiers[0]['points'] < $tiers[1]['points'], 'orden ascendente' );
		ops04_check( array() === ( new PointsSource( $db, __DIR__ . '/no-existe.php' ) )->tiers(), 'sin archivo: vacío, no error' );
		$now      = time();
		$db->rows = array(
			array( 'ID' => 1, 'amount' => '75000', 'expires' => (string) ( $now + 86400 ), 'used' => '0' ),
			array( 'ID' => 2, 'amount' => '75000', 'expires' => (string) ( $now - 10 ), 'used' => '0' ),
			array( 'ID' => 3, 'amount' => '75000', 'expires' => (string) ( $now + 86400 ), 'used' => '1' ),
			array( 'ID' => 4, 'amount' => 'abc', 'expires' => (string) ( $now + 86400 ), 'used' => '0' ),
		);
		$found = $source->expiries( 55 );
		ops04_check( 1 === count( $found ) && 55 === $found[0]['owner'] && '75000' === $found[0]['amount'] && $found[0]['expires_at'] > $now, 'solo el vigente y sin usar' );
		ops04_check( str_contains( $db->log[0], "meta_key='_bsc_bp_user_id' AND meta_value='55'" ) && ! str_contains( $db->log[0], 'post_title' ), 'filtra por la clienta y no pide el código' );
		$db->log = array();
		ops04_check( array() === $source->expiries( 0 ) && array() === $db->log, 'sin clienta no consulta' );
	},
	'la migración 020 tiene el formato que Schema acepta' => static function (): void {
		$known = ( require __DIR__ . '/../../migrations/001_tables.php' ) + ( require __DIR__ . '/../../migrations/004_preferences.php' ) + ( require __DIR__ . '/../../migrations/005_restock.php' );
		$found = \BSC\Chat\Infrastructure\Db\Schema::discover_migrations( dirname( __DIR__, 2 ), $known );
		ops04_check( ! isset( $found['rejected']['020_corpus_cases.php'] ), '020 aceptada: ' . ( $found['rejected']['020_corpus_cases.php'] ?? '' ) );
		ops04_check( isset( $found['templates']['corpus_cases'] ), '020 aporta la tabla corpus_cases' );
		ops04_check( array() === $found['rejected'], 'ninguna migración rechazada: ' . json_encode( $found['rejected'] ) );
	},
);

$failed = 0;
$order  = array_keys( $scenarios );
foreach ( array( $order, array_reverse( $order ) ) as $pass => $names ) {
	foreach ( $names as $name ) {
		try {
			$scenarios[ $name ]();
		} catch ( Throwable $error ) {
			++$failed;
			fwrite( STDERR, 'FALLA [' . ( 0 === $pass ? 'orden' : 'inverso' ) . '] ' . $name . ': ' . $error->getMessage() . "\n" );
		}
	}
}
if ( $failed > 0 ) {
	exit( 1 );
}
echo 'OPS04: ' . count( $scenarios ) . " escenarios ok en los dos órdenes\n";
