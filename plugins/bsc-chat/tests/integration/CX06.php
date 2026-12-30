<?php
/**
 * Productividad de la bandeja: respuestas rápidas, adjuntos, etiquetas, posponer y filtros guardados.
 *
 * Reglas de aplicación con almacenes en memoria, descriptor de rutas, contrato y migración 011.
 * Con la base desechable configurada, además instala la migración dos veces en MySQL real.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\QuickReplies;
use BSC\Chat\Application\Inbox\Snooze;
use BSC\Chat\Application\Inbox\Tags;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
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

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function cx06_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Espera un rechazo de negocio con un motivo exacto.
 *
 * @param callable $call Operación.
 * @param string   $reason Motivo esperado.
 */
function cx06_reject( callable $call, string $reason ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		cx06_check( $reason === $error->reason, "Motivo inesperado: {$error->reason}, se esperaba {$reason}" );
		return;
	}
	throw new RuntimeException( "Se esperaba rechazo {$reason}" );
}

/**
 * Textos visibles de una lista de etiquetas.
 *
 * @param list<array{tag:string,label:string}> $pairs Etiquetas.
 * @return list<string>
 */
function cx06_labels( array $pairs ): array {
	return array_column( $pairs, 'label' );
}

const CX06_T1  = '00000000-0000-4000-8000-000000000001';
const CX06_T2  = '00000000-0000-4000-8000-000000000002';
const CX06_OUT = '00000000-0000-4000-8000-0000000000ff';

/** Almacén en memoria con la semántica que exige cada cierre de Application. */
final class Cx06Memory {
	/** @var array<string,array{team:int,owner:?int}> */
	public array $threads = array(
		CX06_T1 => array(
			'team'  => 7,
			'owner' => 5,
		),
		CX06_T2 => array(
			'team'  => 8,
			'owner' => 6,
		),
	);
	/** @var array<string,array{team:int,until:int,woken:?string}> */
	public array $snoozes = array();
	/** @var array<string,list<string>> */
	public array $tags = array();
	/** @var array<string,list<array<string,mixed>>> */
	public array $filters = array();
	/** @var array<int,list<array<string,mixed>>> */
	public array $replies = array();
	/** @var array<string,array{valid:bool,reason:?string}> */
	public array $coupons = array(
		'BSC10' => array(
			'valid'  => true,
			'reason' => null,
		),
		'VENCIDO' => array(
			'valid'  => false,
			'reason' => 'expired',
		),
	);
	public int $seq = 0;
	/** Gancho que corre justo después de leer los vencidos, para simular una carrera. */
	public ?Closure $after_read = null;

	/** Quien tiene permiso sobre el hilo: el dueño con bsc_chat_reply. */
	public function allows( int $user, string $capability, int $account, int $team, string $channel, ?int $owner ): bool {
		return 7 === $team && 5 === $user && 'bsc_chat_reply' === $capability && 5 === $owner;
	}

	public function snooze_service( FixedClock $clock ): Snooze {
		return new Snooze(
			$clock,
			Closure::fromCallable( array( $this, 'allows' ) ),
			fn( string $thread, int $team ): ?array => isset( $this->threads[ $thread ] ) && $this->threads[ $thread ]['team'] === $team ? array( 'owner' => $this->threads[ $thread ]['owner'] ) : null,
			function ( string $thread, int $team, int $until, int $actor, int $now ): void {
				$this->snoozes[ $thread ] = array(
					'team'  => $team,
					'until' => $until,
					'woken' => null,
				);
			},
			function ( string $thread, int $team, string $reason, int $now, ?int $until ): bool {
				if ( ! isset( $this->snoozes[ $thread ] ) || $this->snoozes[ $thread ]['team'] !== $team || null !== $this->snoozes[ $thread ]['woken'] ) {
					return false;
				}
				// Por hora solo cierra la posposición leída, ya vencida: una nueva no se toca.
				if ( 'time' === $reason && ( $until !== $this->snoozes[ $thread ]['until'] || $until > $now ) ) {
					return false;
				}
				$this->snoozes[ $thread ]['woken'] = $reason;
				return true;
			},
			fn( int $team, int $now ): array => array_keys( array_filter( $this->snoozes, static fn( array $s ): bool => $s['team'] === $team && null === $s['woken'] && $s['until'] > $now ) ),
			function ( int $team, int $now, int $limit ): array {
				$due = array();
				foreach ( $this->snoozes as $thread => $row ) {
					if ( $row['team'] === $team && null === $row['woken'] && $row['until'] <= $now ) {
						$due[ $thread ] = $row['until'];
					}
				}
				if ( null !== $this->after_read ) {
					( $this->after_read )();
					$this->after_read = null;
				}
				return array_slice( $due, 0, $limit, true );
			}
		);
	}

	public function tags_service(): Tags {
		return new Tags(
			Closure::fromCallable( array( $this, 'allows' ) ),
			fn( string $thread, int $team ): ?array => isset( $this->threads[ $thread ] ) && $this->threads[ $thread ]['team'] === $team ? array( 'owner' => $this->threads[ $thread ]['owner'] ) : null,
			fn( string $thread, int $team ): array => $this->tags[ $thread ] ?? array(),
			function ( string $thread, int $team, array $tags ): void {
				$this->tags[ $thread ] = $tags;
			},
			function ( int $team ): array {
				$all = array();
				foreach ( $this->tags as $thread => $list ) {
					if ( ( $this->threads[ $thread ]['team'] ?? 0 ) === $team ) {
						foreach ( $list as $pair ) {
							$all[ $pair['tag'] ] = $pair;
						}
					}
				}
				return array_values( $all );
			},
			fn( int $team, int $user ): array => $this->filters[ $team . ':' . $user ] ?? array(),
			function ( int $team, int $user, array $filters ): void {
				$this->filters[ $team . ':' . $user ] = $filters;
			}
		);
	}

	public function replies_service( FixedClock $clock, Catalog $catalog ): QuickReplies {
		return new QuickReplies(
			$clock,
			fn( int $team ): array => $this->replies[ $team ] ?? array(),
			function ( int $team, array $row ): void {
				$list = $this->replies[ $team ] ?? array();
				foreach ( $list as $i => $existing ) {
					if ( $existing['id'] === $row['id'] ) {
						$list[ $i ] = $row;
						$this->replies[ $team ] = $list;
						return;
					}
				}
				$list[]                 = $row;
				$this->replies[ $team ] = $list;
			},
			function ( int $team, string $id ): bool {
				$before                 = $this->replies[ $team ] ?? array();
				$this->replies[ $team ] = array_values( array_filter( $before, static fn( array $r ): bool => $r['id'] !== $id ) );
				return count( $before ) !== count( $this->replies[ $team ] );
			},
			function (): string {
				return sprintf( '00000000-0000-4000-8000-%012x', ++$this->seq );
			},
			$catalog,
			fn( string $code ): ?array => $this->coupons[ $code ] ?? null
		);
	}
}

/**
 * Catálogo sintético: el producto 11 existe, el 12 está agotado, el resto no existe.
 */
final class Cx06Catalog implements Catalog {
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( ! in_array( $product_id, array( 11, 12 ), true ) ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'woo', 11 === $product_id, new Money( 59900, 'COP' ), 'Sérum ' . $product_id, 'https://example.test/p/' . $product_id );
	}
}

/**
 * Reglas de aplicación: respuestas rápidas, adjuntos, etiquetas, posponer y filtros.
 */
function cx06_rules(): void {
	$clock   = new FixedClock( new DateTimeImmutable( '@1800000000' ) );
	$now     = 1800000000;
	$memory  = new Cx06Memory();
	$owner   = new Actor( 5, 7, array( 'bsc_chat_reply' ) );
	$lead    = new Actor( 9, 7, array( 'bsc_chat_reply', 'bsc_chat_configure' ) );
	$foreign = new Actor( 6, 8, array( 'bsc_chat_reply' ) );

	// ---------------------------------------------------------------- Posponer
	$snooze = $memory->snooze_service( $clock );
	$result = $snooze->snooze( $owner, CX06_T1, $now + 7200, 1, 'whatsapp' );
	cx06_check( $now + 7200 === $result['until'], 'Posponer devuelve la hora.' );
	cx06_check( array( CX06_T1 ) === $snooze->hidden( 7 ), 'Un chat pospuesto queda oculto.' );
	$clock->set( new DateTimeImmutable( '@' . ( $now + 3600 ) ) );
	cx06_check( array( CX06_T1 ) === $snooze->hidden( 7 ) && array() === $snooze->wake_due( 7 ), 'Antes de la hora sigue oculto y no vence.' );
	$clock->set( new DateTimeImmutable( '@' . ( $now + 7200 ) ) );
	cx06_check( array() === $snooze->hidden( 7 ), 'A la hora indicada deja de estar oculto.' );
	cx06_check( array( CX06_T1 ) === $snooze->wake_due( 7 ) && 'time' === $memory->snoozes[ CX06_T1 ]['woken'], 'El vencimiento lo devuelve y anota el motivo hora.' );
	cx06_check( array() === $snooze->wake_due( 7 ), 'El vencimiento es idempotente.' );

	$clock->set( new DateTimeImmutable( '@' . $now ) );
	$snooze->snooze( $owner, CX06_T1, $now + 86400, 1, 'whatsapp' );
	cx06_check( true === $snooze->on_message( CX06_T1, 7 ), 'Un mensaje de la clienta devuelve el chat antes de la hora.' );
	cx06_check( array() === $snooze->hidden( 7 ) && 'message' === $memory->snoozes[ CX06_T1 ]['woken'], 'Tras el mensaje ya no está oculto.' );
	cx06_check( false === $snooze->on_message( CX06_T1, 7 ) && false === $snooze->on_message( CX06_T2, 7 ), 'Un segundo mensaje o un hilo ajeno no cambian nada.' );
	$snooze->snooze( $owner, CX06_T1, $now + 600, 1, 'whatsapp' );
	cx06_check( true === $snooze->resume( $owner, CX06_T1, 1, 'whatsapp' ) && array() === $snooze->hidden( 7 ), 'La asesora puede quitar la posposición.' );

	// Carrera: se re-pospone justo después de leer los vencidos. La nueva posposición no se cierra.
	$snooze->snooze( $owner, CX06_T1, $now + 600, 1, 'whatsapp' );
	$clock->set( new DateTimeImmutable( '@' . ( $now + 700 ) ) );
	$memory->after_read = fn() => $snooze->snooze( $owner, CX06_T1, $now + 86400, 1, 'whatsapp' );
	cx06_check( array() === $snooze->wake_due( 7 ), 'El cierre por hora no toca una posposición nueva.' );
	cx06_check( null === $memory->snoozes[ CX06_T1 ]['woken'] && $now + 86400 === $memory->snoozes[ CX06_T1 ]['until'] && array( CX06_T1 ) === $snooze->hidden( 7 ), 'Sigue pospuesto hasta la hora nueva.' );
	$snooze->resume( $owner, CX06_T1, 1, 'whatsapp' );
	$clock->set( new DateTimeImmutable( '@' . $now ) );
	cx06_reject( fn() => $snooze->snooze( $owner, CX06_T1, $now - 5, 1, 'whatsapp' ), 'invalid_request' );
	cx06_reject( fn() => $snooze->snooze( $owner, CX06_T1, $now + 30, 1, 'whatsapp' ), 'invalid_request' );
	cx06_reject( fn() => $snooze->snooze( $owner, CX06_T1, $now + Snooze::MAX_SECONDS + 1, 1, 'whatsapp' ), 'invalid_request' );
	cx06_reject( fn() => $snooze->snooze( $owner, 'no-es-uuid', $now + 600, 1, 'whatsapp' ), 'invalid_request' );
	cx06_reject( fn() => $snooze->snooze( $foreign, CX06_T1, $now + 600, 1, 'whatsapp' ), 'thread_not_found' );
	cx06_reject( fn() => $snooze->snooze( $lead, CX06_T1, $now + 600, 1, 'whatsapp' ), 'forbidden' );
	cx06_check( array() === $snooze->hidden( 7 ), 'Los rechazos no ocultan nada.' );
	cx06_check( array() === $snooze->hidden( 8 ), 'El otro equipo no ve nada.' );

	// ---------------------------------------------------------------- Etiquetas y filtros
	$tags = $memory->tags_service();
	cx06_check( array( 'VIP' ) === cx06_labels( $tags->add( $owner, CX06_T1, 1, 'whatsapp', '  VIP ' ) ), 'Etiqueta con el texto visible limpio.' );
	cx06_check( array( 'VIP' ) === cx06_labels( $tags->add( $owner, CX06_T1, 1, 'whatsapp', 'vip' ) ), 'Repetir con otra grafía no duplica y conserva el primer texto.' );
	$added = $tags->add( $owner, CX06_T1, 1, 'whatsapp', 'Envío tardío' );
	cx06_check( array( 'VIP', 'Envío tardío' ) === cx06_labels( $added ) && 'envio tardio' === $added[1]['tag'], 'La clave se pliega y el texto visible conserva tildes.' );
	cx06_check( array( 'Envío tardío' ) === cx06_labels( $tags->remove( $owner, CX06_T1, 1, 'whatsapp', 'vip' ) ), 'Quita una etiqueta por su clave.' );
	cx06_check( array( 'Envío tardío' ) === cx06_labels( $tags->for_thread( $owner, CX06_T1 ) ) && array( 'Envío tardío' ) === cx06_labels( $tags->catalog( $owner ) ), 'Lectura por hilo y catálogo del equipo con texto visible.' );
	cx06_check( array( 'Envío tardío' ) === cx06_labels( $tags->add( $owner, CX06_T1, 1, 'whatsapp', 'envio   tardio' ) ), 'Añadir «envio tardio» tras «Envío tardío» deja una sola etiqueta visible «Envío tardío».' );
	cx06_check( 'Café' === Tags::normalize( ' Café ' ) && Tags::tag_key( 'Café' ) === Tags::tag_key( 'CAFE' ) && 'cafe' === Tags::tag_key( 'Café' ), 'café y cafe comparten clave; el texto visible no se altera.' );
	foreach ( array( '', '   ', str_repeat( 'a', 25 ), '<b>x</b>', "sal\x00to", '-inicio' ) as $bad ) {
		cx06_reject( fn() => $tags->add( $owner, CX06_T1, 1, 'whatsapp', $bad ), 'invalid_request' );
	}
	for ( $i = 1; $i <= Tags::MAX_PER_THREAD; $i++ ) {
		$memory->tags[ CX06_T1 ][] = array(
			'tag'   => 'e' . $i,
			'label' => 'E' . $i,
		);
	}
	cx06_reject( fn() => $tags->add( $owner, CX06_T1, 1, 'whatsapp', 'una-mas' ), 'limit_reached' );
	cx06_reject( fn() => $tags->add( $foreign, CX06_T1, 1, 'whatsapp', 'x' ), 'thread_not_found' );
	cx06_reject( fn() => $tags->add( $lead, CX06_T1, 1, 'whatsapp', 'x' ), 'forbidden' );

	$filters = $tags->save_filter(
		$owner,
		'Mis esperas',
		array(
			'state' => 'waiting',
			'mine'  => true,
			'query' => 'serum',
			'tag'   => 'VIP',
		)
	);
	cx06_check( 1 === count( $filters ) && 'vip' === $filters[0]['filter']['tag'], 'Filtro guardado con la clave de la etiqueta.' );
	$tags->save_filter( $owner, 'mis esperas', array( 'state' => 'human' ) );
	cx06_check( 1 === count( $tags->filters( $owner ) ) && 'human' === $tags->filters( $owner )[0]['filter']['state'], 'Guardar con el mismo nombre reemplaza, sin distinguir mayúsculas.' );
	cx06_check( array() === $tags->filters( $lead ), 'Los filtros son de cada persona.' );
	$tags->save_filter( $owner, 'Café', array( 'mine' => true ) );
	$tags->save_filter( $owner, 'cafe', array( 'mine' => false ) );
	cx06_check( 2 === count( $tags->filters( $owner ) ) && 'cafe' === $tags->filters( $owner )[1]['name'], 'Café y cafe son el mismo nombre de filtro: el segundo reemplaza.' );
	$tags->save_filter( $owner, 'Reposición', array( 'tag' => 'Envío tardío' ) );
	$tags->save_filter( $owner, 'Niñas', array( 'state' => 'bot' ) );
	$names = array_column( $tags->filters( $owner ), 'name' );
	cx06_check( in_array( 'Reposición', $names, true ) && in_array( 'Niñas', $names, true ), 'Los nombres con tilde y eñe se guardan y se muestran igual.' );
	$shown = array_values( array_filter( $tags->filters( $owner ), static fn( array $f ): bool => 'Reposición' === $f['name'] ) )[0];
	cx06_check( 'envio tardio' === $shown['filter']['tag'] && 'Envío tardío' === $shown['tag_label'], 'El filtro guarda la clave y se muestra con el texto visible.' );
	cx06_check( true === $tags->delete_filter( $owner, 'REPOSICION' ) && true === $tags->delete_filter( $owner, 'ninas' ), 'Borrar por la clave plegada.' );
	cx06_check( true === $tags->delete_filter( $owner, 'CAFÉ' ), 'Borrar con otra grafía.' );
	$emoji = array(
		'query' => str_repeat( '😀', 80 ),
		'tag'   => str_repeat( 'a', 24 ),
		'state' => 'waiting',
		'mine'  => true,
	);
	$tags->save_filter( $owner, 'Emojis', $emoji );
	cx06_check( strlen( Tags::encode_filter( $emoji ) ) <= Tags::MAX_FILTER_BYTES, 'Un filtro con 80 emojis cabe en la columna.' );
	$tags->delete_filter( $owner, 'Emojis' );
	cx06_reject( fn() => $tags->save_filter( $owner, 'x', array( 'state' => 'borrado' ) ), 'invalid_request' );
	cx06_reject( fn() => $tags->save_filter( $owner, 'x', array( 'sql' => '1' ) ), 'invalid_request' );
	cx06_reject( fn() => $tags->save_filter( $owner, '', array( 'state' => 'bot' ) ), 'invalid_request' );
	cx06_reject( fn() => $tags->save_filter( $owner, 'x', array( 'query' => str_repeat( 'q', 81 ) ) ), 'invalid_request' );
	cx06_check( true === $tags->delete_filter( $owner, 'MIS ESPERAS' ) && false === $tags->delete_filter( $owner, 'MIS ESPERAS' ), 'Borrar un filtro, y una segunda vez no existe.' );

	// ---------------------------------------------------------------- Respuestas rápidas
	$replies = $memory->replies_service( $clock, new Cx06Catalog() );
	$saved   = $replies->save( $lead, '/Gracias', 'Gracias por escribirnos a Bubble Skin Care.', null, null );
	cx06_check( 'gracias' === $saved['shortcut'] && 1 === $saved['version'], 'La respuesta se guarda con su atajo normalizado.' );
	$replies->save( $lead, 'envio', 'Tu pedido sale en 24 horas.', null, null );
	cx06_check( array( 'envio', 'gracias' ) === array_column( $replies->match( $owner, '/' ), 'shortcut' ), 'Con «/» se listan todas, ordenadas.' );
	cx06_check( array( 'gracias' ) === array_column( $replies->match( $owner, '/gra' ), 'shortcut' ), 'El prefijo filtra.' );
	cx06_check( array() === $replies->match( $owner, 'gra' ), 'Sin «/» no hay sugerencias.' );
	cx06_check( array() === $replies->match( $foreign, '/' ), 'Otro equipo no ve las respuestas.' );
	$edited = $replies->save( $lead, 'gracias', 'Gracias, estamos para ayudarte.', $saved['id'], 1 );
	cx06_check( 2 === $edited['version'] && $saved['id'] === $edited['id'], 'Editar sube la versión y conserva el id.' );
	cx06_reject( fn() => $replies->save( $lead, 'gracias', 'viejo', $saved['id'], 1 ), 'version_conflict' );
	cx06_reject( fn() => $replies->save( $owner, 'otra', 'texto', null, null ), 'forbidden' );
	cx06_reject( fn() => $replies->save( $lead, 'envio', 'duplicado', null, null ), 'duplicate_shortcut' );
	cx06_reject( fn() => $replies->save( $lead, 'x', 'texto', null, null ), 'invalid_request' );
	cx06_reject( fn() => $replies->save( $lead, 'con espacio', 'texto', null, null ), 'invalid_request' );
	cx06_reject( fn() => $replies->save( $lead, 'largo', str_repeat( 'a', QuickReplies::MAX_BODY + 1 ), null, null ), 'invalid_request' );
	cx06_reject( fn() => $replies->save( $lead, 'vacio', '   ', null, null ), 'invalid_request' );
	cx06_reject( fn() => $replies->save( $lead, 'fantasma', 'texto', CX06_OUT, 1 ), 'not_found' );
	cx06_reject( fn() => $replies->remove( $owner, $saved['id'] ), 'forbidden' );
	cx06_check( true === $replies->remove( $lead, $saved['id'] ) && false === $replies->remove( $lead, $saved['id'] ), 'Borrar una respuesta, y una segunda vez no existe.' );
	cx06_check( 'envio' === $replies->match( $owner, '/' )[0]['shortcut'] && 1 === count( $replies->match( $owner, '/' ) ), 'Queda solo la que no se borró.' );

	// ---------------------------------------------------------------- Adjuntos y avisos
	$ok = $replies->attach_product( $owner, 11, null );
	cx06_check( 'product' === $ok['kind'] && true === $ok['available'] && null === $ok['warning'] && 59900 === $ok['price_cents'], 'Producto disponible sin aviso.' );
	$sold = $replies->attach_product( $owner, 12, null );
	cx06_check( false === $sold['available'] && 'out_of_stock' === $sold['warning'], 'Un producto agotado avisa antes de enviar.' );
	cx06_reject( fn() => $replies->attach_product( $owner, 99, null ), 'not_found' );
	cx06_reject( fn() => $replies->attach_product( $owner, 0, null ), 'invalid_request' );
	$coupon = $replies->attach_coupon( $owner, 'BSC10' );
	cx06_check( 'coupon' === $coupon['kind'] && null === $coupon['warning'], 'Cupón vigente sin aviso.' );
	cx06_check( 'coupon_unavailable' === $replies->attach_coupon( $owner, 'VENCIDO' )['warning'], 'Cupón vencido avisa.' );
	cx06_reject( fn() => $replies->attach_coupon( $owner, 'NOEXISTE' ), 'not_found' );
	cx06_reject( fn() => $replies->attach_coupon( $owner, 'con espacio' ), 'invalid_request' );
	cx06_reject( fn() => $replies->attach_product( new Actor( 9, 7, array() ), 11, null ), 'forbidden' );
}

/**
 * Descriptor de rutas, contrato y migración 011.
 */
function cx06_wiring(): void {
	$module = dirname( __DIR__, 2 );
	require_once $module . '/src/Http/RouteDescriptors.php';
	require_once $module . '/src/Infrastructure/DescriptorFiles.php';
	require_once $module . '/src/Http/Routes.php';
	$found = BSC\Chat\Http\Routes::discover( $module );
	cx06_check( ! isset( $found['rejected']['inbox-tools.php'] ), 'El descriptor de rutas se acepta: ' . ( $found['rejected']['inbox-tools.php'] ?? '' ) );
	$ids      = array(
		'QuickReplies_list',
		'QuickReplies_save',
		'QuickReplies_delete',
		'Inbox_snooze',
		'Inbox_unsnooze',
		'Inbox_tag',
		'Attachments_product',
		'Attachments_coupon',
		'Filters_list',
		'Filters_save',
		'Filters_delete',
	);
	$accepted = array_keys( $found['accepted'] );
	cx06_check( array() === array_diff( $ids, $accepted ), 'Las 11 operaciones quedan descubiertas.' );
	cx06_check( 'bsc_chat_configure' === $found['accepted']['QuickReplies_save']['capability'], 'Editar respuestas exige configurar.' );
	cx06_check( 'bsc_chat_reply' === $found['accepted']['Inbox_snooze']['capability'], 'Posponer exige responder.' );

	$contract = (string) file_get_contents( dirname( $module, 2 ) . '/docs/chat-bsc/contratos/CX06.yaml' );
	foreach ( $ids as $id ) {
		cx06_check( str_contains( $contract, 'operationId: ' . $id ), "El contrato declara {$id}." );
	}
	cx06_check( 1 === preg_match( '/^openapi: 3\.1\.0\r?$/m', $contract ), 'El contrato es OpenAPI 3.1.' );
	foreach ( array( 'wpdb', 'sk-', 'secret', 'token' ) as $leak ) {
		cx06_check( ! str_contains( strtolower( $contract ), $leak ), "El contrato no menciona {$leak}." );
	}

	$core = array();
	foreach ( array( '001_tables', '004_preferences', '005_restock' ) as $file ) {
		$core += require $module . '/migrations/' . $file . '.php';
	}
	$migration = Schema::discover_migrations( $module, $core );
	cx06_check( ! isset( $migration['rejected']['011_inbox_tools.php'] ), 'La migración 011 se acepta: ' . ( $migration['rejected']['011_inbox_tools.php'] ?? '' ) );
	$tables = array( 'quick_replies', 'thread_tags', 'snoozes', 'saved_filters' );
	cx06_check( array() === array_diff( $tables, array_keys( $migration['templates'] ) ), 'La migración define sus cuatro tablas.' );
}

/** SQL esperado del almacén al cerrar una posposición. Con motivo `time` exige el `until` leído y vencido. */
const CX06_RELEASE_TIME = "UPDATE `%s` SET woken_at=%d, wake_reason='time' WHERE thread_id='%s' AND team_id=7 AND woken_at IS NULL AND until_at=%d AND until_at<=%d";

/** SQL esperado del almacén al posponer: reemplaza también una posposición ya despertada (la clave es el hilo). */
const CX06_UPSERT = "INSERT INTO `%s` (thread_id,team_id,until_at,actor_id,created_at,woken_at,wake_reason) VALUES ('%s',7,%d,5,%d,NULL,NULL) ON DUPLICATE KEY UPDATE team_id=VALUES(team_id), until_at=VALUES(until_at), actor_id=VALUES(actor_id), created_at=VALUES(created_at), woken_at=NULL, wake_reason=NULL";

/**
 * Conexión a la base desechable, o null con el motivo si no está configurada.
 *
 * @return mysqli|null
 */
function cx06_connect(): ?mysqli {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
		return null;
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$db = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	cx06_check( $db instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	$db->set_charset( 'utf8mb4' );
	return $db;
}

/**
 * Ejecuta una consulta que debe salir bien.
 *
 * @param mysqli $db Conexión.
 * @param string $sql Consulta.
 * @param string $what Qué se hacía.
 */
function cx06_run( mysqli $db, string $sql, string $what ): void {
	cx06_check( true === $db->query( $sql ), $what . ': ' . $db->error );
}

/**
 * Servicio de etiquetas y filtros sobre las tablas reales.
 *
 * @param mysqli $db Conexión.
 * @param string $tags Tabla de etiquetas.
 * @param string $filters Tabla de filtros.
 */
function cx06_db_tags( mysqli $db, string $tags, string $filters ): Tags {
	$e = static fn( string $v ): string => $db->real_escape_string( $v );
	return new Tags(
		static fn(): bool => true,
		static fn( string $thread, int $team ): array => array( 'owner' => 5 ),
		static function ( string $thread ) use ( $db, $tags, $e ): array {
			$list = array();
			$res  = $db->query( "SELECT tag,label FROM `{$tags}` WHERE thread_id='{$e( $thread )}' ORDER BY tag" );
			while ( $res instanceof mysqli_result && ( $row = $res->fetch_row() ) ) {
				$list[] = array(
					'tag'   => (string) $row[0],
					'label' => (string) $row[1],
				);
			}
			return $list;
		},
		static function ( string $thread, int $team, array $names ) use ( $db, $tags, $e ): void {
			cx06_run( $db, "DELETE FROM `{$tags}` WHERE thread_id='{$e( $thread )}'", 'Limpiar etiquetas' );
			foreach ( $names as $pair ) {
				cx06_run( $db, "INSERT INTO `{$tags}` (thread_id,tag,label,team_id,created_at) VALUES ('{$e( $thread )}','{$e( $pair['tag'] )}','{$e( $pair['label'] )}',{$team},1800000000)", 'Guardar etiqueta «' . $pair['label'] . '»' );
			}
		},
		static function ( int $team ) use ( $db, $tags ): array {
			$list = array();
			$res  = $db->query( "SELECT tag,MIN(label) FROM `{$tags}` WHERE team_id={$team} GROUP BY tag" );
			while ( $res instanceof mysqli_result && ( $row = $res->fetch_row() ) ) {
				$list[] = array(
					'tag'   => (string) $row[0],
					'label' => (string) $row[1],
				);
			}
			return $list;
		},
		static function ( int $team, int $user ) use ( $db, $filters ): array {
			$list = array();
			$res  = $db->query( "SELECT name,filter_json FROM `{$filters}` WHERE team_id={$team} AND user_id={$user} ORDER BY created_at,name" );
			while ( $res instanceof mysqli_result && ( $row = $res->fetch_assoc() ) ) {
				$list[] = array(
					'name'   => (string) $row['name'],
					'filter' => json_decode( (string) $row['filter_json'], true ),
				);
			}
			return $list;
		},
		static function ( int $team, int $user, array $items ) use ( $db, $filters, $e ): void {
			cx06_run( $db, "DELETE FROM `{$filters}` WHERE team_id={$team} AND user_id={$user}", 'Limpiar filtros' );
			foreach ( $items as $i => $item ) {
				$id   = sprintf( '00000000-0000-4000-8000-%012x', $user * 1000 + $i );
				$key  = $e( Tags::key( $item['name'] ) );
				$json = $e( Tags::encode_filter( $item['filter'] ) );
				cx06_run( $db, "INSERT INTO `{$filters}` (id,team_id,user_id,name_key,name,filter_json,created_at) VALUES ('{$id}',{$team},{$user},'{$key}','{$e( $item['name'] )}','{$json}',1800000000 + {$i})", 'Guardar filtro «' . $item['name'] . '»' );
			}
		}
	);
}

/**
 * Instala la migración dos veces y prueba cada colación, el reemplazo de posposiciones y la carrera.
 */
function cx06_database(): void {
	$db = cx06_connect();
	if ( null === $db ) {
		echo "CX06 SALTADO MySQL: sin la configuración de base desechable.\n";
		return;
	}
	$templates = require dirname( __DIR__, 2 ) . '/migrations/011_inbox_tools.php';
	$created   = array();
	$id1       = '00000000-0000-4000-8000-000000000001';
	$id2       = '00000000-0000-4000-8000-000000000002';
	try {
		foreach ( array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', 'utf8mb4_0900_ai_ci' ) as $collate ) {
			$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
			for ( $pass_no = 1; $pass_no <= 2; $pass_no++ ) {
				foreach ( $templates as $table => $ddl ) {
					$sql = str_replace( array( '{prefix}', '{charset}', '{collate}' ), array( $prefix, 'utf8mb4', $collate ), $ddl );
					$sql = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql, 1 );
					cx06_run( $db, (string) $sql, "Instalar {$table} con {$collate} (pasada {$pass_no})" );
					$created[ $prefix . 'bsc_chat_' . $table ] = true;
				}
			}
			$q    = $prefix . 'bsc_chat_quick_replies';
			$tags = $prefix . 'bsc_chat_thread_tags';
			$sn   = $prefix . 'bsc_chat_snoozes';
			$sf   = $prefix . 'bsc_chat_saved_filters';
			cx06_run( $db, "INSERT INTO `{$q}` (id,team_id,shortcut,body,version,updated_by,updated_at) VALUES ('{$id1}',7,'gracias','Hola',1,9,1800000000)", 'Insertar respuesta' );
			cx06_check( false === $db->query( "INSERT INTO `{$q}` (id,team_id,shortcut,body,version,updated_by,updated_at) VALUES ('{$id2}',7,'gracias','Otra',1,9,1800000000)" ), 'El atajo es único por equipo.' );
			cx06_run( $db, "INSERT INTO `{$q}` (id,team_id,shortcut,body,version,updated_by,updated_at) VALUES ('{$id2}',8,'gracias','Otra',1,9,1800000000)", 'Otro equipo repite el atajo' );

			// El índice trata cafe y café como iguales: la regla los pliega antes de llegar a la base, sin error.
			cx06_check( false === $db->query( "INSERT INTO `{$tags}` (thread_id,tag,label,team_id,created_at) VALUES ('{$id1}','cafe','cafe',7,1),('{$id1}','café','café',7,1)" ), "{$collate}: el índice no distingue cafe de café (por eso la regla debe plegar)." );
			$store = cx06_db_tags( $db, $tags, $sf );
			$actor = new Actor( 5, 7, array( 'bsc_chat_reply' ) );
			$store->add( $actor, $id1, 1, 'whatsapp', 'café' );
			$store->add( $actor, $id1, 1, 'whatsapp', 'Cafe' );
			$store->add( $actor, $id1, 1, 'whatsapp', 'Envío tardío' );
			$store->add( $actor, $id1, 1, 'whatsapp', 'envio tardio' );
			cx06_check( array( 'café', 'Envío tardío' ) === cx06_labels( $store->for_thread( $actor, $id1 ) ), "{$collate}: cafe/café y «Envío tardío»/«envio tardio» son una sola etiqueta cada una, con el primer texto visible." );
			$store->save_filter( $actor, 'Café', array( 'mine' => true ) );
			$store->save_filter( $actor, 'cafe', array( 'mine' => false ) );
			cx06_check( 1 === count( $store->filters( $actor ) ) && 'cafe' === $store->filters( $actor )[0]['name'], "{$collate}: Café y cafe son un solo filtro en la base." );
			$store->save_filter( $actor, 'Reposición', array( 'tag' => 'Envío tardío' ) );
			$store->save_filter( $actor, 'Niñas', array( 'state' => 'bot' ) );
			$shown = array_column( $store->filters( $actor ), null, 'name' );
			cx06_check( isset( $shown['Reposición'], $shown['Niñas'] ) && 'Envío tardío' === $shown['Reposición']['tag_label'], "{$collate}: «Reposición» y «Niñas» se guardan y se muestran igual; la etiqueta del filtro se resuelve con su texto visible." );
			$emoji = array(
				'query' => str_repeat( '😀', 80 ),
				'tag'   => str_repeat( 'é', 24 ),
				'state' => 'waiting',
				'mine'  => true,
			);
			$store->save_filter( $actor, 'Emojis', $emoji );
			$kept = $store->filters( $actor );
			cx06_check( str_repeat( '😀', 80 ) === array_column( $kept, null, 'name' )['Emojis']['filter']['query'], "{$collate}: 80 emojis caben en filter_json." );
			cx06_check( false === $db->query( "INSERT INTO `{$sf}` (id,team_id,user_id,name_key,name,filter_json,created_at) VALUES ('{$id2}',7,5,'cafe','otro','{}',1)" ), "{$collate}: el nombre del filtro es único por persona." );

			// Posponer, despertar y volver a posponer el mismo hilo.
			cx06_run( $db, sprintf( CX06_UPSERT, $sn, $id1, 1800007200, 1800000000 ), 'Primera posposición' );
			cx06_run( $db, "UPDATE `{$sn}` SET woken_at=1800000100, wake_reason='message' WHERE thread_id='{$id1}' AND woken_at IS NULL", 'Despertar por mensaje' );
			cx06_check( 1 === $db->affected_rows, 'La primera reanudación afecta una fila.' );
			$db->query( "UPDATE `{$sn}` SET woken_at=1800000200, wake_reason='time' WHERE thread_id='{$id1}' AND woken_at IS NULL" );
			cx06_check( 0 === $db->affected_rows, 'La segunda reanudación no cambia nada: gana una sola causa.' );
			cx06_check( false === $db->query( "INSERT INTO `{$sn}` (thread_id,team_id,until_at,actor_id,created_at) VALUES ('{$id1}',7,900,5,60)" ), 'Un INSERT simple tras despertar choca con la clave: hace falta el reemplazo.' );
			cx06_run( $db, sprintf( CX06_UPSERT, $sn, $id1, 1800090000, 1800000300 ), 'Re-posponer con reemplazo' );
			$row = $db->query( "SELECT until_at,woken_at,wake_reason,created_at FROM `{$sn}` WHERE thread_id='{$id1}'" )->fetch_assoc();
			cx06_check( '1800090000' === $row['until_at'] && null === $row['woken_at'] && null === $row['wake_reason'] && '1800000300' === $row['created_at'], 'El reemplazo deja la posposición activa y limpia el cierre.' );
			cx06_check( 1 === (int) $db->query( "SELECT COUNT(*) FROM `{$sn}`" )->fetch_row()[0], 'Sigue habiendo una sola fila por hilo.' );

			// Orden determinista de la carrera: re-posponer después de leer y antes de cerrar.
			cx06_run( $db, sprintf( CX06_UPSERT, $sn, $id2, 1800000100, 1800000000 ), 'Posponer para la lectura' );
			cx06_run( $db, sprintf( CX06_UPSERT, $sn, $id2, 1800086400, 1800000200 ), 'Re-posponer tras leer' );
			cx06_run( $db, sprintf( CX06_RELEASE_TIME, $sn, 1800000200, $id2, 1800000100, 1800000200 ), 'Cierre por hora con el until leído' );
			cx06_check( 0 === $db->affected_rows, 'El cierre por hora no toca la posposición nueva.' );
			$db->query( "UPDATE `{$sn}` SET woken_at=1800000200, wake_reason='time' WHERE thread_id='{$id2}' AND woken_at IS NULL AND until_at<=1800000200" );
			cx06_check( 0 === $db->affected_rows, 'Control: aun sin until, la hora futura la protege; el until cierra el caso de igual hora.' );
			$db->query( "UPDATE `{$sn}` SET woken_at=1800000200, wake_reason='time' WHERE thread_id='{$id2}' AND woken_at IS NULL" );
			cx06_check( 1 === $db->affected_rows, 'Control: el cierre sin condiciones sí la cerraría, por eso la prueba tiene sentido.' );
		}
		cx06_race( $db, array_key_last( $created ) ? array_keys( $created )[0] : '', $templates );
	} finally {
		foreach ( array_keys( $created ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
	// Solo las tablas de esta ejecución: otra suite puede correr a la vez en la misma base.
	$names = "'" . implode( "','", array_map( array( $db, 'real_escape_string' ), array_keys( $created ) ) ) . "'";
	$left  = $db->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$names})" );
	cx06_check( $left instanceof mysqli_result && '0' === (string) $left->fetch_row()[0], 'Sin residuos en la base.' );
}

/**
 * Carrera real con dos conexiones: cerrar por hora frente a re-posponer. Gane quien gane, queda la posposición nueva.
 *
 * @param mysqli               $db Conexión del padre.
 * @param string               $unused Reservado.
 * @param array<string,string> $templates Plantillas de la migración.
 */
function cx06_race( mysqli $db, string $unused, array $templates ): void {
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$table  = $prefix . 'bsc_chat_snoozes';
	$ddl    = str_replace( array( '{prefix}', '{charset}', '{collate}' ), array( $prefix, 'utf8mb4', 'utf8mb4_unicode_520_ci' ), $templates['snoozes'] );
	cx06_run( $db, $ddl, 'Instalar snoozes para la carrera' );
	try {
		for ( $round = 1; $round <= 12; $round++ ) {
			$thread = sprintf( '00000000-0000-4000-8000-%012x', 0x100 + $round );
			cx06_run( $db, sprintf( CX06_UPSERT, $table, $thread, 1800000100, 1800000000 ), 'Posponer la ronda' );
			$out = cx06_children( array( 'wake', 'snooze' ), $table, $thread );
			$row = $db->query( "SELECT until_at,woken_at FROM `{$table}` WHERE thread_id='{$thread}'" )->fetch_assoc();
			cx06_check( '1800086400' === $row['until_at'] && null === $row['woken_at'], 'Ronda ' . $round . ': quedó la posposición nueva y activa (' . implode( ',', $out ) . ').' );
		}
	} finally {
		$db->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
}

/**
 * Lanza hijos con conexión propia, los sincroniza y recoge su resultado.
 *
 * @param list<string> $roles `wake` o `snooze`.
 * @param string       $table Tabla de posposiciones.
 * @param string       $thread Hilo.
 * @return list<string>
 */
function cx06_children( array $roles, string $table, string $thread ): array {
	$procs = array();
	foreach ( $roles as $role ) {
		$log = (string) tempnam( sys_get_temp_dir(), 'cx06c' );
		$p   = proc_open( array( PHP_BINARY, __FILE__, '--child', $role, $table, $thread ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $log, 'w' ) ), $pipes );
		$ready = is_resource( $p ) ? fgets( $pipes[1] ) : false;
		if ( "READY\n" !== $ready ) {
			$detail = trim( (string) file_get_contents( $log ) );
			unlink( $log );
			throw new RuntimeException( 'Hijo no preparado: ' . ( '' === $detail ? 'sin salida de error' : $detail ) );
		}
		$procs[] = array( $p, $pipes, $log );
	}
	foreach ( $procs as [ , $pipes ] ) {
		fwrite( $pipes[0], "GO\n" );
		fflush( $pipes[0] );
	}
	$out = array();
	foreach ( $procs as [ $p, $pipes, $log ] ) {
		$out[] = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		$code   = proc_close( $p );
		$errors = trim( (string) file_get_contents( $log ) );
		unlink( $log );
		cx06_check( 0 === $code, 'Hijo con error: ' . $errors );
	}
	return $out;
}

if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	$child = cx06_connect();
	if ( null === $child ) {
		exit( 2 );
	}
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	fgets( STDIN );
	if ( 'wake' === ( $argv[2] ?? '' ) ) {
		$child->query( sprintf( CX06_RELEASE_TIME, $argv[3], 1800000200, $argv[4], 1800000100, 1800000200 ) );
	} else {
		$child->query( sprintf( CX06_UPSERT, $argv[3], $argv[4], 1800086400, 1800000150 ) );
	}
	fwrite( STDOUT, $argv[2] . '=' . $child->affected_rows . "\n" );
	exit( 0 );
}

cx06_rules();
cx06_wiring();
cx06_database();
echo "CX06 OK respuestas rápidas, adjuntos, etiquetas, posponer, filtros, rutas, contrato y migración superados.\n";
