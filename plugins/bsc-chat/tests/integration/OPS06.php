<?php
/**
 * Acciones internas extensibles con contrato explícito (OPS06).
 *
 * Sin WordPress ni MySQL: los adaptadores y el libro de repeticiones son dobles en memoria, que cubren las reglas
 * del registro y del controlador. La atomicidad real de `claim()` la dará el almacén que conecte el coordinador.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Extensions\ExtensionActions;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\ExtensionsController;
use BSC\Chat\Ports\ExtensionAction;
use BSC\Chat\Ports\ExtensionLedger;
use BSC\Chat\Tests\Fakes\FixedClock;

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
require_once __DIR__ . '/../Fakes/FixedClock.php';

/** Doble mínimo de WP_Error: Errors::response solo lo construye. */
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
}
function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}

/** Adaptador de ensayo: cuenta lo que ocurre y permite simular cambios de versión y fallos. */
final class Ops06Adapter implements ExtensionAction {
	public int $applied   = 0;
	public int $version   = 1;
	public bool $verified = true;
	public ?Throwable $fail = null;
	/** @var array<string,array{reference:string,summary:string}> Resultado por clave: el adaptador también es idempotente. */
	public array $by_key = array();
	/** Si es verdadero el adaptador incumple el contrato y no incrementa la versión al aplicar. */
	public bool $stale = false;

	public function preview( array $input ): array {
		if ( 'missing' === $input['reference'] ) {
			throw new OperationRejected( 'not_found' );
		}
		return array(
			'version' => $this->version,
			'rows'    => array(
				array(
					'label' => 'Referencia',
					'value' => (string) $input['reference'],
				),
			),
			'effect'  => 'Registra el cambio.',
		);
	}

	public function apply( array $input, int $version, string $key ): array {
		if ( null !== $this->fail ) {
			throw $this->fail;
		}
		if ( ! isset( $this->by_key[ $key ] ) ) {
			++$this->applied;
			if ( ! $this->stale ) {
				++$this->version;
			}
			$this->by_key[ $key ] = array(
				'reference' => 'ref-' . $this->applied,
				'summary'   => 'Hecho.',
			);
		}
		return $this->by_key[ $key ];
	}

	public function verify( string $reference ): bool {
		return $this->verified;
	}
}

/** Libro en memoria con las garantías del puerto: claim único (también por token), release y lectura reciente. */
class Ops06Ledger implements ExtensionLedger {
	/** @var array<string,array{digest:string,token:string,result:array<string,mixed>|null}> */
	public array $rows = array();

	public function claim( string $hash, string $digest, string $token_hash ): bool {
		if ( isset( $this->rows[ $hash ] ) || $this->token_used( $token_hash ) ) {
			return false;
		}
		$this->rows[ $hash ] = array(
			'digest' => $digest,
			'token'  => $token_hash,
			'result' => null,
		);
		return true;
	}

	public function token_used( string $token_hash ): bool {
		return array() !== array_filter( $this->rows, static fn( array $row ): bool => $row['token'] === $token_hash );
	}

	public function recall( string $hash ): ?array {
		return isset( $this->rows[ $hash ] ) ? array(
			'digest' => $this->rows[ $hash ]['digest'],
			'result' => $this->rows[ $hash ]['result'],
		) : null;
	}

	public function settle( string $hash, array $result ): void {
		$this->rows[ $hash ]['result'] = $result;
	}

	public function release( string $hash ): void {
		unset( $this->rows[ $hash ] );
	}

	public function recent( int $limit ): array {
		$out = array();
		foreach ( array_reverse( $this->rows ) as $row ) {
			if ( null !== $row['result'] ) {
				$out[] = array(
					'action'    => (string) $row['result']['action'],
					'reference' => (string) $row['result']['reference'],
					'status'    => (string) $row['result']['status'],
					'at'        => 1,
				);
			}
		}
		return array_slice( $out, 0, $limit );
	}
}

/**
 * Libro mal conectado: comparte la conexión del recibo, así que un ROLLBACK de la transacción externa se lleva sus
 * reservas. Solo existe para demostrar por qué el contrato exige una conexión propia.
 */
final class Ops06SharedLedger extends Ops06Ledger {
	/** @var array<string,array{digest:string,token:string,result:array<string,mixed>|null}>|null */
	private ?array $snapshot = null;

	public function begin(): void {
		$this->snapshot = $this->rows;
	}

	public function rollback(): void {
		$this->rows     = $this->snapshot ?? $this->rows;
		$this->snapshot = null;
	}
}

function ops06_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Espera un rechazo con un motivo exacto. */
function ops06_rejects( string $reason, callable $run, string $message ): void {
	try {
		$run();
	} catch ( OperationRejected $error ) {
		ops06_check( $reason === $error->reason, $message . ': motivo ' . $error->reason . ' en lugar de ' . $reason );
		return;
	}
	throw new RuntimeException( $message . ': no se rechazó' );
}

const OPS06_KEY  = '11111111-1111-4111-8111-111111111111';
const OPS06_KEY2 = '22222222-2222-4222-8222-222222222222';

/**
 * Arma un escenario con todos los adaptadores salvo los que se omiten.
 *
 * @param list<string> $without Claves sin adaptador.
 * @return array{0:ExtensionActions,1:array<string,Ops06Adapter>,2:Ops06Ledger,3:FixedClock,4:ExtensionsController}
 */
function ops06_world( array $without = array(), bool $enabled = true ): array {
	$adapters = array();
	foreach ( array( 'workshop', 'routine', 'balance', 'alert', 'delivery_case' ) as $key ) {
		if ( ! in_array( $key, $without, true ) ) {
			$adapters[ $key ] = new Ops06Adapter();
		}
	}
	$ledger = new Ops06Ledger();
	$clock  = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00Z' ) );
	$all    = array( 'bsc_chat_read', 'bsc_chat_sell', 'bsc_chat_reply', 'bsc_chat_orders', 'bsc_chat_monitor' );
	$people = array(
		7 => new Actor( 7, 1, $all ),
		8 => new Actor( 8, 1, array( 'bsc_chat_read' ) ),
		9 => new Actor( 9, 1, array( 'bsc_chat_read', 'bsc_chat_sell' ) ),
	);
	$core   = new ExtensionActions( $adapters, $ledger, static fn(): string => str_repeat( 'k', 40 ), $clock, static fn(): bool => $enabled );
	$http   = new ExtensionsController( $core, static fn( int $user ): Actor => $people[ $user ] ?? throw new OperationRejected( 'forbidden' ), 1, 1, 'whatsapp' );
	return array( $core, $adapters, $ledger, $clock, $http );
}

function ops06_input( string $reference = 'caso-1' ): array {
	return array( 'reference' => $reference );
}

/** Confirma directo en el registro, para ver el motivo interno antes de su traducción HTTP. */
function ops06_core_confirm( ExtensionActions $core, string $key, array $body ): array {
	$fields = array_diff_key( $body, array_flip( array( 'version', 'token', 'key' ) ) );
	return $core->confirm( new Actor( 7, 1, array( 'bsc_chat_sell', 'bsc_chat_reply', 'bsc_chat_orders', 'bsc_chat_monitor' ) ), $key, $fields, $body['version'], $body['token'], $body['key'] );
}

/** Cuerpo de una confirmación recién previsualizada. */
function ops06_body( ExtensionsController $http, int $user, string $key, string $request = OPS06_KEY, string $reference = 'caso-1' ): array {
	$preview = $http->preview( $user, array( 'action' => $key ), ops06_input( $reference ), array() );
	return ops06_input( $reference ) + array(
		'version' => $preview['version'],
		'token'   => $preview['token'],
		'key'     => $request,
	);
}

/** Vista previa y confirmación felices de una acción. */
function ops06_confirm( ExtensionsController $http, int $user, string $key, string $request = OPS06_KEY, string $reference = 'caso-1' ): array {
	$preview = $http->preview( $user, array( 'action' => $key ), ops06_input( $reference ), array() );
	return $http->confirm(
		$user,
		array( 'action' => $key ),
		ops06_input( $reference ) + array(
			'version' => $preview['version'],
			'token'   => $preview['token'],
			'key'     => $request,
		),
		array()
	);
}

$scenarios = array(
	'caso normal: vista previa, permiso, confirmación y resultado verificable' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'workshop' ), ops06_input(), array() );
		ops06_check( 'enabled' === $preview['mode'] && 'workshop' === $preview['action'], 'modo habilitado' );
		ops06_check( 'bsc_chat_sell' === $preview['permission']['capability'], 'la vista previa nombra el permiso' );
		ops06_check( 'Referencia' === $preview['preview']['rows'][0]['label'] && '' !== $preview['preview']['effect'], 'filas y efecto' );
		ops06_check( true === $preview['confirm_required'] && is_string( $preview['token'] ) && 1 === $preview['version'], 'exige confirmar con token y versión' );
		ops06_check( 0 === $adapters['workshop']->applied, 'previsualizar no escribe' );
		$done = ops06_confirm( $http, 7, 'workshop' );
		ops06_check( 'done' === $done['status'] && true === $done['verified'] && false === $done['replayed'] && 'ref-1' === $done['reference'], 'resultado verificado' );
		ops06_check( 1 === $adapters['workshop']->applied, 'un efecto' );
	},
	'las cinco acciones se registran y se listan para quien tiene la capacidad' => static function (): void {
		list( , , , , $http ) = ops06_world();
		$all = $http->list( 7, array(), array(), array() );
		ops06_check( true === $all['enabled'], 'habilitada' );
		ops06_check( array( 'alert', 'balance', 'delivery_case', 'routine', 'workshop' ) === array_column( $all['actions'], 'key' ) || 5 === count( $all['actions'] ), 'cinco acciones' );
		ops06_check( 5 === count( $all['actions'] ), 'cinco acciones exactas' );
		$few = $http->list( 9, array(), array(), array() );
		ops06_check( array( 'workshop' ) === array_column( $few['actions'], 'key' ), 'solo la acción permitida: ' . json_encode( array_column( $few['actions'], 'key' ) ) );
		ops06_check( array() === $http->list( 8, array(), array(), array() )['actions'], 'sin capacidades, lista vacía' );
	},
	'clave desconocida o con forma de clase: no existe y no instancia nada' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		foreach ( array( 'nope', 'BSC\\Chat\\Module', '..\\..\\x', '', 'Workshop', 'workshop ', 'ExtensionAction' ) as $key ) {
			ops06_rejects( 'not_found', fn() => $http->preview( 7, array( 'action' => $key ), ops06_input(), array() ), 'preview ' . json_encode( $key ) );
			ops06_rejects(
				'not_found',
				fn() => $http->confirm(
					7,
					array( 'action' => $key ),
					ops06_input() + array(
						'version' => 1,
						'token'   => 'x',
						'key'     => OPS06_KEY,
					),
					array()
				),
				'confirm ' . json_encode( $key )
			);
		}
		ops06_check( 0 === array_sum( array_map( static fn( $a ) => $a->applied, $adapters ) ), 'ningún efecto' );
	},
	'el registro rechaza un adaptador fuera de la lista cerrada' => static function (): void {
		$clock = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00Z' ) );
		try {
			new ExtensionActions( array( 'cualquier_cosa' => new Ops06Adapter() ), new Ops06Ledger(), static fn(): string => str_repeat( 'k', 40 ), $clock, static fn(): bool => true );
		} catch ( InvalidArgumentException $error ) {
			return;
		}
		throw new RuntimeException( 'aceptó una clave fuera de la lista' );
	},
	'actor sin capacidad: la ruta directa no entra, ni vista previa ni confirmación' => static function (): void {
		list( , $adapters, $ledger, , $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'alert' ), ops06_input(), array() );
		ops06_rejects( 'forbidden', fn() => $http->preview( 8, array( 'action' => 'alert' ), ops06_input(), array() ), 'preview sin capacidad' );
		ops06_rejects(
			'forbidden',
			fn() => $http->confirm(
				9,
				array( 'action' => 'alert' ),
				ops06_input() + array(
					'version' => $preview['version'],
					'token'   => $preview['token'],
					'key'     => OPS06_KEY,
				),
				array()
			),
			'confirm con la capacidad de otra acción'
		);
		ops06_check( 0 === $adapters['alert']->applied && array() === $ledger->rows, 'nada se aplicó ni se reservó' );
		ops06_rejects( 'forbidden', fn() => $http->preview( 99, array( 'action' => 'alert' ), ops06_input(), array() ), 'actor desconocido' );
	},
	'repetición idempotente: la misma clave devuelve el mismo resultado sin otro efecto' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$body   = ops06_body( $http, 7, 'routine' );
		$first  = $http->confirm( 7, array( 'action' => 'routine' ), $body, array() );
		$second = $http->confirm( 7, array( 'action' => 'routine' ), $body, array() );
		ops06_check( 1 === $adapters['routine']->applied, 'un solo efecto' );
		ops06_check( true === $second['replayed'] && $first['reference'] === $second['reference'] && 'done' === $second['status'], 'devuelve lo mismo y avisa que repite' );
		$other = ops06_confirm( $http, 7, 'routine', OPS06_KEY2 );
		ops06_check( 2 === $adapters['routine']->applied && false === $other['replayed'], 'otra clave y otra vista previa, otra acción' );
	},
	'la misma clave con otro contenido es un conflicto' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		ops06_confirm( $http, 7, 'routine', OPS06_KEY, 'caso-1' );
		ops06_rejects( 'conflict', fn() => ops06_confirm( $http, 7, 'routine', OPS06_KEY, 'caso-2' ), 'clave reutilizada' );
		ops06_check( 1 === $adapters['routine']->applied, 'sin segundo efecto' );
	},
	'versión distinta: lo que cambió desde la vista previa no se confirma' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'balance' ), ops06_input(), array() );
		$adapters['balance']->version = 2;
		ops06_rejects(
			'conflict',
			fn() => $http->confirm(
				7,
				array( 'action' => 'balance' ),
				ops06_input() + array(
					'version' => $preview['version'],
					'token'   => $preview['token'],
					'key'     => OPS06_KEY,
				),
				array()
			),
			'el recurso cambió'
		);
		ops06_rejects(
			'conflict',
			fn() => $http->confirm(
				7,
				array( 'action' => 'balance' ),
				ops06_input() + array(
					'version' => 2,
					'token'   => $preview['token'],
					'key'     => OPS06_KEY,
				),
				array()
			),
			'versión que no corresponde al token'
		);
		ops06_check( 0 === $adapters['balance']->applied, 'sin efecto' );
		// Con la vista previa nueva sí se confirma, y la clave no quedó quemada por el rechazo.
		$done = ops06_confirm( $http, 7, 'balance' );
		ops06_check( 'done' === $done['status'] && 1 === $adapters['balance']->applied, 'confirmación tras recargar' );
	},
	'la confirmación queda ligada a la vista previa: otra persona, otra acción, otros datos o caducada' => static function (): void {
		list( , $adapters, , $clock, $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'workshop' ), ops06_input(), array() );
		$body    = static fn( array $over = array() ): array => $over + ops06_input() + array(
			'version' => $preview['version'],
			'token'   => $preview['token'],
			'key'     => OPS06_KEY,
		);
		ops06_rejects( 'conflict', fn() => $http->confirm( 9, array( 'action' => 'workshop' ), $body(), array() ), 'otra persona' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'routine' ), $body(), array() ), 'otra acción' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), $body( array( 'reference' => 'otro' ) ), array() ), 'otros datos' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), $body( array( 'token' => 'x.' . str_repeat( 'a', 64 ) ) ), array() ), 'token alterado' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), $body( array( 'token' => '' ) ), array() ), 'sin token' );
		$clock->set( new DateTimeImmutable( '2026-12-19T12:11:00Z' ) );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), $body(), array() ), 'vista previa caducada' );
		ops06_check( 0 === $adapters['workshop']->applied, 'sin efecto' );
	},
	'la clave de la solicitud debe ser un UUID' => static function (): void {
		list( , , , , $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'workshop' ), ops06_input(), array() );
		ops06_rejects(
			'invalid_request',
			fn() => $http->confirm(
				7,
				array( 'action' => 'workshop' ),
				ops06_input() + array(
					'version' => 1,
					'token'   => $preview['token'],
					'key'     => 'no-es-uuid',
				),
				array()
			),
			'clave inválida'
		);
	},
	'sin adaptador: atención manual, sin token y sin efecto' => static function (): void {
		list( , , $ledger, , $http ) = ops06_world( array( 'delivery_case', 'alert' ) );
		$preview = $http->preview( 7, array( 'action' => 'delivery_case' ), ops06_input(), array() );
		ops06_check( 'manual' === $preview['mode'] && null === $preview['token'] && null === $preview['preview'] && false === $preview['confirm_required'], 'atención manual' );
		ops06_check( 'bsc_chat_orders' === $preview['permission']['capability'], 'el permiso se dice igual' );
		ops06_rejects(
			'conflict',
			fn() => $http->confirm(
				7,
				array( 'action' => 'delivery_case' ),
				ops06_input() + array(
					'version' => 1,
					'token'   => 'x',
					'key'     => OPS06_KEY,
				),
				array()
			),
			'confirmar sin adaptador'
		);
		ops06_check( array() === $ledger->rows, 'no se reservó nada' );
		$modes = array_column( $http->list( 7, array(), array(), array() )['actions'], 'mode', 'key' );
		ops06_check( 'manual' === $modes['delivery_case'] && 'manual' === $modes['alert'] && 'enabled' === $modes['workshop'], 'la lista marca manual: ' . json_encode( $modes ) );
	},
	'sin libro de repeticiones: todo queda en atención manual' => static function (): void {
		$clock = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00Z' ) );
		$core  = new ExtensionActions( array( 'workshop' => new Ops06Adapter() ), null, static fn(): string => str_repeat( 'k', 40 ), $clock, static fn(): bool => true );
		$actor = new Actor( 7, 1, array( 'bsc_chat_sell' ) );
		ops06_check( 'manual' === $core->preview( $actor, 'workshop', ops06_input() )['mode'], 'sin libro no se habilita' );
	},
	'función apagada: no hay acciones, no se previsualiza ni se confirma y lo hecho sigue legible' => static function (): void {
		$on = ops06_world();
		ops06_confirm( $on[4], 7, 'workshop' );
		$off = $on[0];
		unset( $off );
		$adapters = $on[1];
		$ledger   = $on[2];
		$clock    = $on[3];
		$people   = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_sell' ) );
		$core     = new ExtensionActions( $adapters, $ledger, static fn(): string => str_repeat( 'k', 40 ), $clock, static fn(): bool => false );
		$http     = new ExtensionsController( $core, static fn( int $user ): Actor => $people, 1, 1, 'whatsapp' );
		$list     = $http->list( 7, array(), array(), array() );
		ops06_check( false === $list['enabled'] && array() === $list['actions'], 'apagada: sin acciones' );
		ops06_check( 1 === count( $list['recent'] ) && 'ref-1' === $list['recent'][0]['reference'], 'lo hecho sigue legible para conciliar' );
		ops06_rejects( 'unavailable', fn() => $http->preview( 7, array( 'action' => 'workshop' ), ops06_input(), array() ), 'preview apagada' );
		ops06_rejects(
			'unavailable',
			fn() => $http->confirm(
				7,
				array( 'action' => 'workshop' ),
				ops06_input() + array(
					'version' => 1,
					'token'   => 'x',
					'key'     => OPS06_KEY2,
				),
				array()
			),
			'confirm apagada'
		);
		ops06_check( 1 === $adapters['workshop']->applied && 1 === count( $ledger->rows ), 'no se borró ni se aplicó nada' );
	},
	'un adaptador que rechaza libera la clave; uno incierto la conserva para conciliar' => static function (): void {
		list( , $adapters, $ledger, , $http ) = ops06_world();
		$adapters['alert']->fail = new OperationRejected( 'conflict' );
		ops06_rejects( 'conflict', fn() => ops06_confirm( $http, 7, 'alert' ), 'rechazo conocido' );
		ops06_check( array() === $ledger->rows, 'clave liberada' );
		$adapters['alert']->fail = null;
		ops06_check( 'done' === ops06_confirm( $http, 7, 'alert' )['status'], 'reintento posible' );
		$adapters['workshop']->fail = new RuntimeException( 'tiempo agotado' );
		ops06_rejects( 'unavailable', fn() => ops06_confirm( $http, 7, 'workshop', OPS06_KEY2 ), 'fallo incierto' );
		ops06_check( 2 === count( $ledger->rows ), 'la reserva incierta queda para conciliar' );
		$adapters['workshop']->fail = null;
		ops06_rejects( 'conflict', fn() => ops06_confirm( $http, 7, 'workshop', OPS06_KEY2 ), 'no se repite a ciegas' );
		ops06_check( 0 === $adapters['workshop']->applied, 'sin efecto duplicado' );
	},
	'un resultado que no se puede releer se informa como sin verificar' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$adapters['routine']->verified = false;
		$done                          = ops06_confirm( $http, 7, 'routine' );
		ops06_check( 'unverified' === $done['status'] && false === $done['verified'], 'sin verificar: ' . json_encode( $done ) );
		ops06_check( 'unverified' === $http->list( 7, array(), array(), array() )['recent'][0]['status'], 'la lista lo muestra' );
	},
	'secreto corto: la función no se habilita' => static function (): void {
		$clock = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00Z' ) );
		$core  = new ExtensionActions( array( 'workshop' => new Ops06Adapter() ), new Ops06Ledger(), static fn(): string => 'corto', $clock, static fn(): bool => true );
		$actor = new Actor( 7, 1, array( 'bsc_chat_sell' ) );
		ops06_rejects( 'unavailable', fn() => $core->preview( $actor, 'workshop', ops06_input() ), 'secreto débil' );
	},
	'la referencia vacía o demasiado larga se rechaza y el adaptador decide si existe' => static function (): void {
		list( , , , , $http ) = ops06_world();
		ops06_rejects( 'invalid_request', fn() => $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => '' ), array() ), 'vacía' );
		ops06_rejects( 'invalid_request', fn() => $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => str_repeat( 'a', 65 ) ), array() ), 'larga' );
		ops06_rejects( 'invalid_request', fn() => $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => 'a', 'extra' => 'x' ), array() ), 'campo ajeno' );
		ops06_rejects( 'not_found', fn() => $http->preview( 7, array( 'action' => 'workshop' ), ops06_input( 'missing' ), array() ), 'no existe' );
	},
	'los errores salen con códigos públicos y sin datos de la solicitud' => static function (): void {
		$expect = array(
			'not_found'       => 404,
			'forbidden'       => 403,
			'conflict'        => 409,
			'invalid_request' => 400,
			'unavailable'     => 503,
		);
		foreach ( $expect as $reason => $status ) {
			$error = Errors::response( new OperationRejected( $reason ) );
			ops06_check( $status === $error->data['status'], $reason . ' → ' . $status );
		}
	},
	'ronda 2 · token de un solo uso: dos claves con la misma vista previa dan un solo efecto' => static function (): void {
		foreach ( array( false, true ) as $stale ) {
			list( $core, $adapters, , , $http ) = ops06_world();
			$adapters['workshop']->stale = $stale; // Aun con un adaptador que no sube la versión, el libro lo impide.
			$body = ops06_body( $http, 7, 'workshop' );
			$http->confirm( 7, array( 'action' => 'workshop' ), $body, array() );
			ops06_rejects( 'preview_used', fn() => ops06_core_confirm( $core, 'workshop', array( 'key' => OPS06_KEY2 ) + $body ), 'segundo confirm con otra clave' );
			try {
				$http->confirm( 7, array( 'action' => 'workshop' ), array( 'key' => OPS06_KEY2 ) + $body, array() );
				throw new RuntimeException( 'el controlador no rechazó' );
			} catch ( Errors $error ) {
				ops06_check( 409 === Errors::response( $error )->data['status'], 'el controlador lo entrega como 409' );
			}
			ops06_check( 1 === $adapters['workshop']->applied, 'un solo efecto (stale=' . json_encode( $stale ) . ')' );
		}
	},
	'ronda 2 · el apply incrementa la versión del recurso: una vista previa vieja ya no vale' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$old = ops06_body( $http, 7, 'balance' );
		ops06_confirm( $http, 7, 'balance', OPS06_KEY2 );
		ops06_check( 2 === $adapters['balance']->version, 'la versión subió al aplicar' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'balance' ), $old, array() ), 'vista previa anterior al cambio' );
		ops06_check( 1 === $adapters['balance']->applied, 'sin segundo efecto' );
	},
	'ronda 2 · el token usado sobrevive aunque el resultado haya sido incierto' => static function (): void {
		list( $core, $adapters, , , $http ) = ops06_world();
		$adapters['workshop']->fail = new RuntimeException( 'caído' );
		$body                       = ops06_body( $http, 7, 'workshop' );
		ops06_rejects( 'unavailable', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), $body, array() ), 'incierto' );
		$adapters['workshop']->fail = null;
		ops06_rejects( 'preview_used', fn() => ops06_core_confirm( $core, 'workshop', array( 'key' => OPS06_KEY2 ) + $body ), 'otra clave con el mismo token' );
		ops06_check( 0 === $adapters['workshop']->applied, 'sin efecto a ciegas' );
	},
	'ronda 2 · un rechazo conocido libera también el token' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$adapters['alert']->fail = new OperationRejected( 'conflict' );
		$body                    = ops06_body( $http, 7, 'alert' );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'alert' ), $body, array() ), 'rechazo' );
		$adapters['alert']->fail = null;
		ops06_check( 'done' === $http->confirm( 7, array( 'action' => 'alert' ), array( 'key' => OPS06_KEY2 ) + $body, array() )['status'], 'mismo token reutilizable tras un rechazo sin efecto' );
	},
	'ronda 2 · la versión entra en el digest: la misma clave con otra versión es un conflicto' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$body = ops06_body( $http, 7, 'routine' );
		$http->confirm( 7, array( 'action' => 'routine' ), $body, array() );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'routine' ), array( 'version' => $body['version'] + 1, 'token' => 'zz' ) + $body, array() ), 'otra versión, misma clave' );
		ops06_check( 1 === $adapters['routine']->applied, 'sin segundo efecto' );
	},
	'ronda 2 · forma canónica: option ausente y "-" no se confunden' => static function (): void {
		list( , $adapters, , , $http ) = ops06_world();
		$preview = $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => 'X' ), array() );
		ops06_rejects(
			'conflict',
			fn() => $http->confirm(
				7,
				array( 'action' => 'workshop' ),
				array(
					'reference' => 'X',
					'option'    => '-',
					'version'   => $preview['version'],
					'token'     => $preview['token'],
					'key'       => OPS06_KEY,
				),
				array()
			),
			'option "-" con el token de una vista previa sin option'
		);
		$other = $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => 'X', 'option' => '-' ), array() );
		ops06_check( $other['token'] !== $preview['token'], 'tokens distintos' );
		ops06_check( 0 === $adapters['workshop']->applied, 'sin efecto' );
		// La cantidad 0 tampoco se confunde con su ausencia.
		$zero = $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => 'X', 'quantity' => 0 ), array() );
		ops06_check( $zero['token'] !== $preview['token'], 'cantidad 0 distinta de ausente' );
	},
	'ronda 2 · el libro vive fuera de la transacción del recibo: el ROLLBACK no pierde la reserva' => static function (): void {
		// Simula RequestGuard::command: todo corre en una transacción que se revierte si el caso de uso lanza.
		$run = static function ( Ops06Ledger $ledger, Ops06Adapter $adapter, array $body, string $request ): ?Throwable {
			$clock = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00Z' ) );
			$core  = new ExtensionsController( new ExtensionActions( array( 'workshop' => $adapter ), $ledger, static fn(): string => str_repeat( 'k', 40 ), $clock, static fn(): bool => true ), static fn(): Actor => new Actor( 7, 1, array( 'bsc_chat_sell' ) ), 1, 1, 'whatsapp' );
			if ( $ledger instanceof Ops06SharedLedger ) {
				$ledger->begin();
			}
			try {
				$core->confirm( 7, array( 'action' => 'workshop' ), array( 'key' => $request ) + $body, array() );
				return null;
			} catch ( Throwable $error ) {
				if ( $ledger instanceof Ops06SharedLedger ) {
					$ledger->rollback();
				}
				return $error;
			}
		};
		$body = static function () {
			list( , , , , $http ) = ops06_world();
			return ops06_body( $http, 7, 'workshop' );
		};
		foreach ( array(
			'propio'      => new Ops06Ledger(),
			'compartido'  => new Ops06SharedLedger(),
		) as $kind => $ledger ) {
			$adapter       = new Ops06Adapter();
			$adapter->fail = new RuntimeException( 'incierto' );
			// El token se firma con el mismo reloj y secreto: se reutiliza el cuerpo de un mundo gemelo.
			$first         = $body();
			$error = $run( $ledger, $adapter, $first, OPS06_KEY );
			ops06_check( $error instanceof OperationRejected, 'resultado incierto en ' . $kind );
			$adapter->fail = null;
			$retry         = $run( $ledger, $adapter, $first, OPS06_KEY );
			if ( 'propio' === $kind ) {
				ops06_check( 1 === count( $ledger->rows ), 'la reserva sobrevive al ROLLBACK' );
				ops06_check( $retry instanceof OperationRejected && 'conflict' === $retry->reason && 0 === $adapter->applied, 'el reintento no repite a ciegas' );
			} else {
				ops06_check( 0 === count( $ledger->rows ) || null === $retry, 'con la conexión compartida la reserva se pierde: por eso el contrato la prohíbe' );
			}
		}
	},
	'ronda 2 · ataques del revisor: claves raras, tipos, versión, mayúsculas y borde de caducidad' => static function (): void {
		list( , $adapters, , $clock, $http ) = ops06_world();
		foreach ( array( '__proto__', '0', 'WORKSHOP', "workshop\0", 'constructor', 'KEYS', "w\u{43E}rkshop" ) as $k ) {
			ops06_rejects( 'not_found', fn() => $http->preview( 7, array( 'action' => $k ), ops06_input(), array() ), 'clave ' . json_encode( $k ) );
		}
		foreach ( array( 1.0, '1', true, -1, 1001 ) as $q ) {
			ops06_rejects( 'invalid_request', fn() => $http->preview( 7, array( 'action' => 'workshop' ), array( 'reference' => 'Q', 'quantity' => $q ), array() ), 'cantidad ' . json_encode( $q ) );
		}
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), array( 'reference' => 'Q', 'version' => -1, 'token' => '1.' . str_repeat( 'a', 64 ), 'key' => OPS06_KEY ), array() ), 'versión negativa' );
		ops06_rejects( 'invalid_request', fn() => $http->confirm( 7, array( 'action' => 'workshop' ), array( 'reference' => 'Q', 'version' => 1, 'token' => 'x', 'key' => strtoupper( 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' ) ), array() ), 'UUID en mayúsculas' );
		// Un token de balance no sirve en delivery_case aunque pidan la misma capacidad.
		$p = $http->preview( 7, array( 'action' => 'balance' ), ops06_input( 'Z' ), array() );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'delivery_case' ), ops06_input( 'Z' ) + array( 'version' => $p['version'], 'token' => $p['token'], 'key' => OPS06_KEY ), array() ), 'token de otra acción' );
		// Caducidad: válido justo en t+600, caducado en t+601.
		$body = ops06_body( $http, 7, 'routine', OPS06_KEY2, 'T' );
		$clock->set( new DateTimeImmutable( '2026-12-19T12:10:00Z' ) );
		$late = ops06_body( $http, 7, 'alert', '33333333-3333-4333-8333-333333333333', 'T2' );
		ops06_check( 'done' === $http->confirm( 7, array( 'action' => 'routine' ), $body, array() )['status'], 'en t+600 sigue vigente' );
		$clock->set( new DateTimeImmutable( '2026-12-19T12:20:01Z' ) );
		ops06_rejects( 'conflict', fn() => $http->confirm( 7, array( 'action' => 'alert' ), $late, array() ), 'pasado el vencimiento' );
	},
	'el descriptor de rutas es cerrado: tres operaciones, sin manejador genérico ni marcador libre' => static function (): void {
		$routes = require __DIR__ . '/../../routes/extensions.php';
		ops06_check( array( 'Extensions_list', 'Extensions_preview', 'Extensions_confirm' ) === array_column( $routes, 'operation' ), 'tres operaciones' );
		foreach ( $routes as $route ) {
			ops06_check( ! isset( $route['handler'] ) && ! isset( $route['guard'] ) && 'bsc_chat_read' === $route['capability'], 'sin manejador y con capacidad base: ' . $route['operation'] );
			ops06_check( ! str_contains( $route['path'], '{class' ) && ! str_contains( $route['path'], '{handler' ), 'sin marcador de clase' );
		}
		ops06_check( '/extensions/{action}/preview' === $routes[1]['path'] && '[a-z_]{1,24}' === $routes[1]['markers']['action'], 'marcador acotado' );
		$confirm = $routes[2]['body'];
		ops06_check( array( 'reference', 'quantity', 'option', 'version', 'token', 'key' ) === array_keys( $confirm ), 'cuerpo cerrado: ' . json_encode( array_keys( $confirm ) ) );
		ops06_check( 'string' === $confirm['key']['type'] && 36 === $confirm['key']['max'], 'clave UUID' );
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
echo 'OPS06: ' . count( $scenarios ) . " escenarios ok en los dos órdenes\n";
