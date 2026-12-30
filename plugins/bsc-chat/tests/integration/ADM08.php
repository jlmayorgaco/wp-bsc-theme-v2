<?php
/**
 * Automatizaciones (ADM08): consultas, reglas de encendido y descriptor de rutas.
 *
 * Comprueba con dobles en memoria que todas arrancan apagadas, que encender exige plantilla aprobada en WhatsApp (y no en
 * Instagram), que apagar cancela lo agendado en la misma transacción y que un fallo no deja nada a medias, el control de versión,
 * que un dato ausente del embudo es null y no cero, que no hay datos de personas, y que el descriptor `routes/automations.php`
 * lo acepta el descubrimiento de F09 con sus capacidades. Corre en orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\AutomationQueries;
use BSC\Chat\Http\Routes;
use BSC\Chat\Ports\FollowupStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ) use ( $module ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			$file = $module . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function adm08_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'ADM08: ' . $message );
	}
}

/** Agenda en memoria: transacción con reversión y trabajos por estado. */
final class Adm08Store implements FollowupStore {
	public array $jobs = array();
	/** @var Closure|null Devuelve la función que deshace el resto del estado (la tabla de ajustes). */
	public ?Closure $capture = null;
	public function transaction( callable $run ): mixed {
		$jobs    = $this->jobs;
		$restore = null === $this->capture ? null : ( $this->capture )();
		try {
			return $run();
		} catch ( Throwable $error ) {
			$this->jobs = $jobs;
			if ( null !== $restore ) {
				$restore();
			}
			throw $error;
		}
	}
	public function find( array $scope, string $id ): ?array {
		return $this->jobs[ $id ] ?? null;
	}
	public function jobs( array $scope, array $query ): array {
		$items = array_values( array_filter( $this->jobs, static fn( array $job ): bool => $job['status'] === $query['status'] ) );
		return array( 'items' => $items );
	}
	public function rules( array $scope ): array {
		return array();
	}
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void {
		$this->jobs[ $job['id'] ] = $job;
	}
	public function by_key( array $scope, string $key ): ?array {
		return null;
	}
	public function evidence( array $scope, array $job ): array {
		return array();
	}
}

/** Mundo de prueba: estado guardado, plantillas, embudo y cancelación. */
final class Adm08World {
	public array $state;
	public array $templates = array(
		'bsc_cart_ok'   => 'approved',
		'bsc_cart_wait' => 'pending_meta',
		'bsc_cart_no'   => 'rejected',
	);
	public array $funnel = array();
	public bool $fail_save = false;
	public bool $fail_cancel = false;
	public array $cancelled = array();
	public Adm08Store $store;
	public AutomationQueries $queries;
	public function __construct() {
		$this->store         = new Adm08Store();
		$this->state         = array(
			'version' => 1,
			'items'   => array(),
		);
		$this->store->capture = function (): Closure {
			$saved = $this->state;
			return function () use ( $saved ): void {
				$this->state = $saved;
			};
		};
		$this->queries       = new AutomationQueries(
			$this->store,
			fn( array $scope ): array => $this->state,
			function ( array $scope, array $state ): void {
				if ( $this->fail_save ) {
					throw new RuntimeException( 'sin base' );
				}
				$this->state = $state;
			},
			fn( array $scope, string $name ): ?string => $this->templates[ $name ] ?? null,
			function ( array $scope, string $key ): int {
				if ( $this->fail_cancel ) {
					throw new RuntimeException( 'sin agenda' );
				}
				$this->cancelled[] = $key;
				return AutomationQueries::cancel_pending( $this->store, $scope, AutomationQueries::CATALOG[ $key ]['purpose'] );
			},
			fn( array $scope ): array => $this->funnel
		);
	}
}

const ADM08_SCOPE = array(
	'account' => 1,
	'team'    => 1,
	'channel' => 'whatsapp',
);

function adm08_item( array $list, string $key ): array {
	foreach ( $list['items'] as $item ) {
		if ( $key === $item['key'] ) {
			return $item;
		}
	}
	throw new RuntimeException( 'ADM08: no está ' . $key );
}

function adm08_reason( callable $run ): string {
	try {
		$run();
	} catch ( OperationRejected $error ) {
		return $error->reason;
	}
	return 'sin error';
}

function adm08_scenarios(): array {
	return array(
		'once automatizaciones, todas apagadas, en orden fijo y con espera inicial' => static function (): void {
			$list = ( new Adm08World() )->queries->list( ADM08_SCOPE );
			adm08_check( 11 === count( $list['items'] ) && 1 === $list['version'], 'Once y versión 1.' );
			adm08_check( array_keys( AutomationQueries::CATALOG ) === array_column( $list['items'], 'key' ), 'Orden del catálogo.' );
			foreach ( $list['items'] as $item ) {
				adm08_check( false === $item['enabled'] && false === $item['can_enable'] && array( 'template_missing' ) === $item['missing'], 'Apagada y sin plantilla: ' . $item['key'] );
				adm08_check( $item['delay_minutes'] >= 15 && 'whatsapp' === $item['channel'] && true === $item['requires'], 'Espera y canal: ' . $item['key'] );
			}
		},
		'sin plantilla aprobada no se enciende y dice qué falta' => static function (): void {
			$w = new Adm08World();
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true ) ) ), 'Sin plantilla.' );
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_cart_wait' ) ) ), 'Pendiente de Meta.' );
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_cart_no' ) ) ), 'Rechazada.' );
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_inventada' ) ) ), 'Inexistente.' );
			adm08_check( 1 === $w->state['version'] && array() === $w->state['items'], 'Nada se guardó.' );
			$w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'template_name' => 'bsc_cart_wait' ) );
			$item = adm08_item( $w->queries->list( ADM08_SCOPE ), 'cart' );
			adm08_check( array( 'template_pending' ) === $item['missing'] && 'pending_meta' === $item['template_status'] && false === $item['enabled'], 'Dice que espera a Meta.' );
			$w->templates['bsc_cart_wait'] = 'rejected';
			adm08_check( array( 'template_rejected' ) === adm08_item( $w->queries->list( ADM08_SCOPE ), 'cart' )['missing'], 'Dice que la rechazaron.' );
		},
		'con plantilla aprobada se enciende; una plantilla nueva no aprobada no puede dejarla encendida' => static function (): void {
			$w   = new Adm08World();
			$out = $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_cart_ok', 'delay_minutes' => 90 ) );
			adm08_check( 2 === $out['version'] && true === $out['item']['enabled'] && 90 === $out['item']['delay_minutes'] && 0 === $out['cancelled'], 'Encendida.' );
			$item = adm08_item( $w->queries->list( ADM08_SCOPE ), 'cart' );
			adm08_check( true === $item['enabled'] && true === $item['can_enable'] && 'approved' === $item['template_status'], 'Lista la entrada.' );
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 2, 'template_name' => 'bsc_cart_wait' ) ) ), 'Cambiar a una plantilla sin aprobar estando encendida.' );
			adm08_check( 'bsc_cart_ok' === $w->state['items']['cart']['template_name'], 'Conserva la plantilla.' );
			adm08_check( false === adm08_item( $w->queries->list( ADM08_SCOPE ), 'review' )['enabled'], 'Las demás siguen apagadas.' );
		},
		'Instagram no tiene plantillas: se enciende sin ellas' => static function (): void {
			$w     = new Adm08World();
			$scope = array_merge( ADM08_SCOPE, array( 'channel' => 'instagram' ) );
			adm08_check( false === adm08_item( $w->queries->list( $scope ), 'cart' )['requires'] && true === adm08_item( $w->queries->list( $scope ), 'cart' )['can_enable'], 'No lo pide.' );
			adm08_check( true === $w->queries->update( $scope, 'cart', array( 'version' => 1, 'enabled' => true ) )['item']['enabled'], 'Enciende.' );
		},
		'apagar cancela lo agendado en la misma transacción y no toca lo que ya salió ni otros propósitos' => static function (): void {
			$w = new Adm08World();
			$w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_cart_ok' ) );
			$w->store->jobs = array(
				'a' => array( 'id' => 'a', 'purpose' => 'cart', 'status' => 'scheduled', 'version' => 1, 'reason' => 'allowed' ),
				'b' => array( 'id' => 'b', 'purpose' => 'cart', 'status' => 'held', 'version' => 1, 'reason' => 'allowed' ),
				'c' => array( 'id' => 'c', 'purpose' => 'cart', 'status' => 'sent', 'version' => 2, 'reason' => 'allowed' ),
				'd' => array( 'id' => 'd', 'purpose' => 'review', 'status' => 'scheduled', 'version' => 1, 'reason' => 'allowed' ),
			);
			$out = $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 2, 'enabled' => false ) );
			adm08_check( 2 === $out['cancelled'] && false === $out['item']['enabled'] && 3 === $out['version'], 'Canceló dos.' );
			adm08_check( 'cancelled' === $w->store->jobs['a']['status'] && 'cancelled_by_operator' === $w->store->jobs['a']['reason'] && 2 === $w->store->jobs['a']['version'], 'Cancelado por operador.' );
			adm08_check( 'sent' === $w->store->jobs['c']['status'] && 'scheduled' === $w->store->jobs['d']['status'], 'No toca lo enviado ni otro propósito.' );
			$again = $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 3, 'delay_minutes' => 120 ) );
			adm08_check( 0 === $again['cancelled'] && 4 === $again['version'], 'Ajustar la espera no cancela nada.' );
		},
		'si cancelar o guardar falla no queda nada a medias' => static function (): void {
			$w = new Adm08World();
			$w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 1, 'enabled' => true, 'template_name' => 'bsc_cart_ok' ) );
			$w->store->jobs = array( 'a' => array( 'id' => 'a', 'purpose' => 'cart', 'status' => 'scheduled', 'version' => 1, 'reason' => 'allowed' ) );
			$before         = $w->state;
			$w->fail_cancel = true;
			adm08_check( 'unavailable' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 2, 'enabled' => false ) ) ), 'Cancelar falló.' );
			adm08_check( 'scheduled' === $w->store->jobs['a']['status'], 'La agenda quedó igual.' );
			adm08_check( $before === $w->state, 'Cancelar falló: el interruptor tampoco cambió.' );
			$w->fail_cancel = false;
			$w->fail_save   = true;
			adm08_check( 'unavailable' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 2, 'enabled' => false ) ) ), 'Guardar falló.' );
			adm08_check( 'scheduled' === $w->store->jobs['a']['status'], 'La agenda quedó igual tras fallar el guardado.' );
			adm08_check( $before === $w->state, 'El estado sigue como estaba.' );
		},
		'versión vieja, claves y valores inválidos' => static function (): void {
			$w = new Adm08World();
			adm08_check( 'conflict' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', array( 'version' => 7, 'delay_minutes' => 60 ) ) ), 'Versión vieja.' );
			adm08_check( 'not_found' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'inventada', array( 'version' => 1, 'delay_minutes' => 60 ) ) ), 'Clave desconocida.' );
			foreach ( array(
				array( 'version' => 1 ),
				array( 'version' => 0, 'enabled' => false ),
				array( 'version' => 1, 'enabled' => 'si' ),
				array( 'version' => 1, 'delay_minutes' => 14 ),
				array( 'version' => 1, 'delay_minutes' => 129601 ),
				array( 'version' => 1, 'delay_minutes' => '60' ),
				array( 'version' => 1, 'template_name' => 'Con Espacios' ),
				array( 'version' => 1, 'template_name' => 5 ),
				array( 'version' => 1, 'enabled' => false, 'extra' => 1 ),
			) as $bad ) {
				adm08_check( 'invalid_request' === adm08_reason( fn() => $w->queries->update( ADM08_SCOPE, 'cart', $bad ) ), 'Inválida: ' . json_encode( $bad ) );
			}
			adm08_check( 1 === $w->state['version'], 'Nada se guardó.' );
		},
		'el embudo: lo que falta es null y nunca cero; valores inválidos se descartan' => static function (): void {
			$w         = new Adm08World();
			$w->funnel = array(
				'cart'   => array( 'sent' => 120, 'delivered' => 0, 'replies' => null, 'sales' => -3 ),
				'review' => array( 'sent' => '9', 'delivered' => 4.5 ),
			);
			$list      = $w->queries->list( ADM08_SCOPE );
			adm08_check( array( 'sent' => 120, 'delivered' => 0, 'replies' => null, 'sales' => null ) === adm08_item( $list, 'cart' )['funnel'], 'Un cero real se queda; lo demás es null.' );
			adm08_check( array( 'sent' => null, 'delivered' => null, 'replies' => null, 'sales' => null ) === adm08_item( $list, 'review' )['funnel'], 'Texto y decimales son null.' );
			adm08_check( array( 'sent' => null, 'delivered' => null, 'replies' => null, 'sales' => null ) === adm08_item( $list, 'cod' )['funnel'], 'Sin fuente, todo null.' );
		},
		'una fuente del embudo caída no rompe la lista; el estado ilegible sí es un 503' => static function (): void {
			$w          = new Adm08World();
			$boom       = new AutomationQueries( $w->store, fn() => $w->state, fn() => null, fn() => null, fn() => 0, static function (): array {
				throw new RuntimeException( 'sin embudo' );
			} );
			adm08_check( 11 === count( $boom->list( ADM08_SCOPE )['items'] ), 'Lista completa.' );
			foreach ( array( array(), array( 'version' => 0, 'items' => array() ), array( 'version' => 1, 'items' => 'x' ) ) as $broken ) {
				$q = new AutomationQueries( $w->store, fn() => $broken, fn() => null, fn() => null, fn() => 0 );
				adm08_check( 'unavailable' === adm08_reason( fn() => $q->list( ADM08_SCOPE ) ), 'Estado ilegible.' );
			}
		},
		'los datos guardados ajenos al contrato se ignoran y no se filtran' => static function (): void {
			$w        = new Adm08World();
			$w->state = array(
				'version' => 3,
				'items'   => array(
					'cart'     => array( 'enabled' => 'yes', 'delay_minutes' => 3, 'template_name' => 'Mala Plantilla', 'phone' => '+573001112233' ),
					'inventada' => array( 'enabled' => true ),
				),
			);
			$list = $w->queries->list( ADM08_SCOPE );
			$cart = adm08_item( $list, 'cart' );
			adm08_check( false === $cart['enabled'] && 60 === $cart['delay_minutes'] && null === $cart['template_name'], 'Vuelve a los valores iniciales.' );
			adm08_check( 11 === count( $list['items'] ) && 1 !== preg_match( '/573001112233|phone|inventada/', (string) json_encode( $list ) ), 'Nada ajeno sale.' );
		},
		'el descriptor routes/automations.php lo acepta el descubrimiento y declara las capacidades correctas' => static function (): void {
			$found = Routes::discover( dirname( __DIR__, 2 ) );
			adm08_check( ! isset( $found['rejected']['automations.php'] ), 'Rechazado: ' . ( $found['rejected']['automations.php'] ?? '' ) );
			adm08_check( isset( $found['accepted']['Automations_list'], $found['accepted']['Automations_update'] ), 'Ambas operaciones aceptadas.' );
			$list   = $found['accepted']['Automations_list'];
			$update = $found['accepted']['Automations_update'];
			adm08_check( 'GET' === $list['method'] && '/automations' === $list['path'] && 'bsc_chat_followup' === $list['capability'], 'Lista.' );
			adm08_check( 'PUT' === $update['method'] && '/automations/{automation_key}' === $update['path'] && 'bsc_chat_configure' === $update['capability'], 'Cambio exige configurar.' );
			adm08_check( null === $list['handler'] && null === $update['handler'], 'Inertes: sin manejador hasta conectar.' );
		},
		'el contrato y el catálogo hablan de las mismas automatizaciones' => static function (): void {
			$yaml = (string) file_get_contents( dirname( __DIR__, 4 ) . '/docs/chat-bsc/contratos/ADM08.yaml' );
			adm08_check( 1 === preg_match( '/AutomationKey:\s+type: string\s+enum: \[([^\]]+)\]/', $yaml, $m ), 'El contrato lista las claves.' );
			adm08_check( array_keys( AutomationQueries::CATALOG ) === array_map( 'trim', explode( ',', $m[1] ) ), 'Mismas claves y orden.' );
		},
	);
}

try {
	$scenarios = adm08_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "ADM08 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
