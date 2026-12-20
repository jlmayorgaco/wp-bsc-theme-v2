<?php
/**
 * Prioridad de la baja: detector, los dos puntos de revisión, el retiro y la cola.
 *
 * Usa memoria y dobles. Los dos puntos de entrada (ProcessEvent y ProcessTurn) comparten AssistantPolicy y
 * llaman al WithdrawConsent real sobre un historial en memoria con trabajos promocionales ya en cola.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\WithdrawConsent;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function baja01( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'BAJA01: ' . $what );
	}
}

/** Frases que piden la baja. Datos inventados. */
const BAJA01_POSITIVE = array(
	'Porfa no me escriban más',
	'porfa no me escriban mas',
	'PORFA NO ME ESCRIBAN MÁS',
	'Porfa, no me escriban más.',
	'No me manden más promos',
	'no me manden mas promos por fa',
	'Quiten mi número de la lista',
	'quiten mi numero de la lista porfa',
	'Baja por fa',
	'STOP 🙏',
	'Stoooop',
	'🛑',
	'stop',
	'deja de escribirme',
	'dejen de escribirme',
	'Por favor dejen de escribirme',
	'Dejen de molestar',
	'No me vuelvan a escribir, por favor',
	'no me vuelvan a escribir',
	'ya no quiero recibir mensajes',
	'Ya no quiero recibir más mensajes',
	'desuscribirme',
	'Me quiero desuscribir de las promos',
	'unsubscribe',
	'cancelar suscripción',
	'Cancelar suscripcion',
	'Cancela mi suscripción',
	'Quiero darme de baja',
	'¡Quiero darme de baja!',
	'Dame de baja',
	'Denme de baja de la lista',
	'quiero la baja ya',
	'BAJA',
	'BAJA!',
	'Baja, gracias',
	'Hola buenas, baja por fa',
	'BAJA, 3000000000',
	'Nooo me escriban más',
	'No me escribas más',
	'Nunca me escriban',
	'Ya no me escriban',
	'no me sigan escribiendo',
	'Hola, no quiero más publicidad y quiero comprar',
	'no quiero recibir más promociones',
	'Ya no me interesa recibir ofertas',
	'no deseo recibir más mensajes',
	'no quiero que me escriban más',
	'Por favor, no me envíen más publicidad',
	'xfa no me manden mas mensajes',
	'No me llamen más',
	'No me contacten nunca más',
	'Sáquenme de la lista',
	'Bórrenme de su base de datos',
	'Elimina mi número de tu lista',
	'No más promos',
	'Ya basta de mensajes',
	'Estoy harta de tantas promociones',
	'Esto es spam',
	'Quiero dejar de recibir mensajes',
	'Paren los mensajes',
	'Por favor no me manden más mensajes, gracias 🙏',
	'No me escriban más, quiero comprar otra cosa',
	// Verbo suelto con cláusula posterior (revisión).
	'no me escriban, ya compré',
	'no me escriban, gracias por todo',
	'ya no me escriban, hasta luego',
	'no me escriban, chao',
	'dejen de escribirme, ya compré',
	'porfa ya no me escriban hola',
	'no me escriban ya, qué molestia',
	'ya no me escriban, voy a comprar en otro lado',
	'no me manden mensajes, ya compré',
	// Salidas y otras formas (revisión).
	'ya no me interesa',
	'Ya no me interesa, gracias',
	'me quiero salir',
	'me salgo de la lista',
	'quiero salirme de la lista',
	'no quiero estar en su lista',
	'dar de baja mi número',
	'dar de baja mi número de la base',
	'me dan de baja',
	'dejen de mandarme eso',
	'déjenme en paz',
	'dejen de joder',
	'no quiero nada más de ustedes',
	'ya no deseo recibir información',
	'ya no más',
	'me están llenando de spam',
	'ya me tienen cansada con tanto mensaje',
	'bloqueo este número',
	'desactiven las notificaciones',
	'no me agreguen a listas',
	'ya no quiero saber nada de bsc',
	'ＢＡＪＡ',
	'ＳＴＯＰ',
	// Supresión o revocación de datos (Ley 1581).
	'solicito la baja de mis datos',
	'retiro mi consentimiento',
	'revoco mi autorización',
	'no autorizo el uso de mis datos',
	'suprimir mis datos habeas data',
	'no quiero que me sigan mandando cosas',
	'me cansé de tanto mensaje, paren',
	'bórrenme de su sistema',
	'no quiero que guarden mis datos',
	'no me escriban pero sí quiero el pedido',
	'no me escriban más pero necesito la factura',
	'no me sigas escribiendo',
);

/** Frases de baja que además piden supresión o revocación de datos: revisión de privacidad. */
const BAJA01_PRIVACY = array(
	'solicito la baja de mis datos',
	'retiro mi consentimiento',
	'revoco mi autorización',
	'no autorizo el uso de mis datos',
	'suprimir mis datos habeas data',
	'Eliminen mis datos personales',
	'no quiero que guarden mis datos',
	'bórrenme de su sistema',
);

/** Baja parcial: solo se retira marketing y se conservan los avisos del pedido. */
const BAJA01_PARTIAL = array(
	'no quiero recibir promociones pero sí el pedido',
	'no me manden promos, solo lo del pedido',
	'Porfa no me manden más publicidad, solo la guía del pedido',
);

/** Preguntas sobre cómo darse de baja: no retiran el permiso y se derivan a una persona. */
const BAJA01_HOW = array(
	'qué es darse de baja?',
	'cómo me doy de baja?',
	'¿Cómo puedo darme de baja?',
	'puedo darme de baja?',
	'¿Dónde me doy de baja?',
);

/** Frases que NO son una baja: otras negaciones, quejas del pedido, cambios de tema y control positivo. */
const BAJA01_NEGATIVE = array(
	'No me llegó el mensaje',
	'No me llegó el pedido',
	'No me llegan los mensajes del pedido',
	'No quiero el aceite',
	'No quiero ese serum',
	'No quiero más serum',
	'No quiero más, gracias',
	'No me interesa ese tono de base',
	'¿Baja de precio?',
	'¿Cuándo baja el precio del serum?',
	'¿Pueden dar de baja el precio?',
	'Quiero comprar el aceite',
	'Sí, mándenme promociones',
	'Mándenme el catálogo por favor',
	'Me interesa recibir ofertas',
	'Me gusta recibir promociones',
	'Quiero recibir más información',
	'Quiero ofertas',
	'No dejen de escribirme',
	'No se detengan, sigan enviándome promos',
	'No me manden el pedido a la oficina',
	'No me manden más fotos del producto',
	'No me manden la factura repetida',
	'No me envíen el paquete a la dirección anterior',
	'¿Me pueden mandar más fotos?',
	'Quiero que me escriban cuando llegue',
	'Escríbanme cuando haya stock',
	'No me escriban hasta el lunes',
	'No me llames mañana',
	'No quiero que me llamen hoy, escríbanme mejor',
	'No me escribe nadie',
	'No quiero cancelar mi pedido',
	'Quiero cancelar mi pedido',
	'Cancelar el envío',
	'No quiero darme de baja',
	'No me quiten de la lista',
	'No quiero recibir el producto dañado',
	'No quiero recibir más tarde',
	'Estoy harta de esperar mi pedido',
	'Mi pedido no me ha llegado y me tienen cansada',
	'No me han mandado la guía',
	'No me contestan los mensajes',
	'No recibí el mensaje de confirmación',
	'No me gustó el serum',
	'Hola, ¿tienen espuma limpiadora?',
	'¿Cuánto cuesta el aceite?',
	'¿Hacen envíos a Medellín?',
	'¿Puedo recibir mi pedido mañana?',
	'Gracias por la información',
	'Ya no quiero la crema, prefiero el serum',
	'No, gracias',
	'Lo voy a pensar',
	'Ya no hay promos',
	'No más de dos unidades por favor',
	'Quiero stock de espuma',
	// stop con otra cosa detrás no es baja (revisión).
	'stop, espera, mejor el grande',
	'stop espera',
	'STOP espera',
	'stop el pedido',
	'stop, no lo envíen todavía',
	'stop por favor espera un momento',
	'no me llamen, escríbanme',
	'no me llamen al trabajo, sino al celular',
	'no me contacten por llamada, mejor por whatsapp',
	'no me escriban a la noche, mejor en la mañana',
	'no me interesa, gracias',
	'ya no me interesa el rojo, prefiero el azul',
	'ya no me interesa, gracias, ya compré',
	'no más gracias, con eso está bien',
	'ya no hay más?',
	'dejen de mandarme cosas equivocadas, el pedido llegó mal',
	'no me manden más pedidos incompletos',
	'no quiero recibir un producto vencido',
	'pare el envío, cambié la dirección',
	'borra el último producto del carrito',
	'quita el serum del pedido',
	'deje de llamarme Sra, mi nombre es Lucía',
);

baja01( count( BAJA01_POSITIVE ) >= 40 && count( BAJA01_NEGATIVE ) >= 40, 'corpus insuficiente' );

// 1. Detector: corpus positivo y negativo, en cadena y como contexto seguro.
$policy = new AssistantPolicy();
foreach ( BAJA01_POSITIVE as $phrase ) {
	baja01( $policy->is_opt_out( $phrase ), 'baja no reconocida: ' . $phrase );
}
foreach ( BAJA01_NEGATIVE as $phrase ) {
	baja01( ! $policy->is_opt_out( $phrase ), 'falsa baja: ' . $phrase );
}
foreach ( array( 'Porfa no me escriban más', 'STOP 🙏', 'No me manden más promos' ) as $phrase ) {
	baja01( $policy->is_opt_out( new SafeContext( $phrase ) ), 'contexto seguro: ' . $phrase );
}
baja01( ! $policy->is_opt_out( '' ) && ! $policy->is_opt_out( "  \u{200B} 🙏 " ), 'vacío y emoji solos' );
// Evasión por caracteres invisibles, anchos completos y texto largo.
baja01( $policy->is_opt_out( "no me escr\u{200B}iban m\u{00E1}s" ), 'invisibles' );
baja01( $policy->is_opt_out( str_repeat( 'Hola, cuánto cuesta? ', 400 ) . 'No me escriban más' ), 'baja al final de un texto largo' );
baja01( ! $policy->is_opt_out( str_repeat( 'Quiero el aceite y la espuma. ', 800 ) ), 'texto largo sin baja' );
// Lo que ya funcionaba sigue igual (IA02).
foreach ( array( 'BAJA', '¡Quiero darme de baja!', 'BAJA!', 'Hola, no quiero más publicidad y quiero comprar', 'Cancelar suscripción' ) as $phrase ) {
	baja01( $policy->is_opt_out( new SafeContext( $phrase ) ), 'regresión IA02: ' . $phrase );
}
// La baja no pasa por el clasificador ni por las reglas de intención.
$rules = new LocalRules();
$fired = 0;
baja01( $rules->intercept( 'Porfa no me escriban más', true, static function () use ( &$fired ): void { ++$fired; } ) && 1 === $fired, 'intercept con toma humana' );
baja01( ! $rules->intercept( 'No quiero ese serum', false, static function () use ( &$fired ): void { ++$fired; } ) && 1 === $fired, 'intercept sin baja' );
baja01( null === $rules->classify( new SafeContext( 'STOP 🙏' ) ), 'classify no resuelve la baja' );
echo "BAJA01 detector OK (" . count( BAJA01_POSITIVE ) . ' positivas, ' . count( BAJA01_NEGATIVE ) . " negativas)\n";

// 2. Los dos puntos de revisión y el clasificador medido usan el mismo detector.
foreach ( array( 'Application/Inbox/ProcessEvent.php', 'Application/Assistant/ProcessTurn.php', 'Infrastructure/AI/LocalRules.php', 'Infrastructure/AI/MeteredClassifier.php' ) as $file ) {
	$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/' . $file );
	baja01( 1 === preg_match( '/\( new AssistantPolicy\(\) \)->(?:is_opt_out|opt_out_scope)\(/', $code ), 'detector común en ' . $file );
	baja01( 1 !== preg_match( '/preg_match\([^;]*(?:darme de baja|dejen de)/iu', $code ), 'sin copia del detector en ' . $file );
}

// 3. Mundo en memoria: hilo, historial de permisos y cola de promociones.
$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-20T12:00:00Z' );
	}
};

/** Historial de permisos con trabajos en cola; la transacción restaura todo si falla. */
final class Baja01Consents implements ConsentStore {
	/** @var list<Consent> */
	public array $history = array();
	/** @var array<string,string> Trabajo => estado. */
	public array $jobs = array();
	public bool $fail_after_append = false;
	public int $appends = 0;
	/** @var callable():int */
	public $version;

	public function transaction( callable $operation ): mixed {
		$snapshot = array( $this->history, $this->jobs, $this->appends );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			[ $this->history, $this->jobs, $this->appends ] = $snapshot;
			throw $error;
		}
	}

	public function assert_version( array $scope, int $version ): void {
		if ( ( $this->version )() !== $version || 'whatsapp' !== $scope['channel'] ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	public function list( array $scope ): array {
		return array();
	}

	public function latest( array $scope, string $purpose ): ?Consent {
		foreach ( array_reverse( $this->history ) as $item ) {
			if ( $item->purpose === $purpose ) {
				return $item;
			}
		}
		return null;
	}

	public function append( array $scope, Consent $consent, ?string $evidence ): void {
		++$this->appends;
		$this->history[] = $consent;
		if ( 'withdrawn' === $consent->state ) {
			foreach ( $this->jobs as $name => $state ) {
				if ( str_starts_with( $name, $consent->purpose . ':' ) && in_array( $state, array( 'pending', 'leased', 'held' ), true ) ) {
					$this->jobs[ $name ] = 'cancelled';
				}
			}
		}
		if ( $this->fail_after_append ) {
			throw new RuntimeException( 'interrupted' );
		}
	}

	/** Despachador: solo envía lo pendiente que sigue autorizado. */
	public function dispatch_due(): int {
		$sent = 0;
		foreach ( $this->jobs as $name => $state ) {
			$purpose = explode( ':', $name )[0];
			$last    = $this->latest( array(), $purpose );
			if ( 'pending' === $state && ( null === $last || 'withdrawn' !== $last->state ) ) {
				$this->jobs[ $name ] = 'sent';
				++$sent;
			}
		}
		return $sent;
	}
}

/** Hilos e historial en memoria con transacción por instantánea. */
final class Baja01Threads implements ConversationStore, UnitOfWork {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,bool> */
	public array $seen = array();
	public int $messages = 0;

	public function run( callable $operation ): mixed {
		$before = array( $this->threads, $this->seen, $this->messages );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			[ $this->threads, $this->seen, $this->messages ] = $before;
			throw $error;
		}
	}

	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}

	public function identity( Identity $identity ): Identity {
		return new Identity( $identity->channel, $identity->account, $identity->subject, null, null, '11111111-1111-1111-1111-111111111111' );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->threads['thread-a'] ??= new Conversation( 'thread-a', $identity_id, $team_id );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		$thread = $this->threads[ $id ] ?? null;
		return null !== $thread && $thread->team_id === $team_id ? $thread : null;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->threads[ $thread->id ]->assert_version( $expected );
		$this->threads[ $thread->id ] = $thread;
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$current = $this->get( $id, $team_id ) ?? throw new RuntimeException( 'missing_thread' );
		$current->assert_version( $expected );
		++$this->messages;
		return $this->threads[ $id ] = $current->next_message();
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return array();
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/**
 * Arma el mundo completo: promociones ya en cola, el retiro real y los dos puntos de revisión.
 *
 * @return array<string,mixed>
 */
function baja01_world( Clock $clock ): array {
	$w                   = array();
	$w['threads']        = new Baja01Threads();
	$w['consents']       = new Baja01Consents();
	$w['consents']->jobs = array(
		'marketing:promo-1'     => 'pending',
		'marketing:promo-2'     => 'leased',
		'marketing:followup-3'  => 'held',
		'order_updates:ship-1'  => 'pending',
	);
	$w['threads']->threads['thread-a'] = new Conversation( 'thread-a', '11111111-1111-1111-1111-111111111111', 1 );
	$w['consents']->version            = static fn(): int => $w['threads']->threads['thread-a']->version;
	$w['c']                            = new stdClass();
	$w['c']->turns                      = 0;
	$w['c']->classified                 = 0;
	$w['c']->withdrawals                = 0;
	$w['c']->reviews                    = 0;
	$w['c']->notices                    = 0;
	$withdraw                          = new WithdrawConsent( $w['consents'], $clock );
	$retire                            = static function ( Conversation $thread, string $scope_name = 'all' ) use ( &$w, $withdraw ): void {
		++$w['c']->withdrawals;
		$scope = array(
			'thread_id'   => $thread->id,
			'identity_id' => $thread->identity_id,
			'account'     => 'account-a',
			'channel'     => 'whatsapp',
			'team'        => 1,
		);
		// El mismo método que usa Module::withdraw: una regresión en el alcance rompe esta prueba.
		$withdraw->handle_scope( $scope, $scope_name, $thread->version );
	};
	$w['event']                        = new ProcessEvent(
		$w['threads'],
		$w['threads'],
		static fn(): int => 1,
		static function ( array $batch ) use ( &$w ): array {
			$new = array();
			foreach ( $batch as $item ) {
				if ( ! isset( $w['threads']->seen[ $item->event->event_id ] ) ) {
					$w['threads']->seen[ $item->event->event_id ] = true;
					$new[]                                         = $item;
				}
			}
			return $new;
		},
		static fn(): bool => true,
		static function ( Conversation $thread, Identity $identity, string $scope = 'all' ) use ( $retire ): void {
			$retire( $thread, $scope );
		},
		static function (): void {},
		static function ( Conversation $thread, ChannelEvent $item ) use ( &$w ): void {
			++$w['c']->reviews;
		},
		static function () use ( &$w ): void {
			++$w['c']->turns;
		},
		static fn(): bool => true
	);
	$context                           = new class implements ContextBuilder {
		public function build( string $text ): SafeContext {
			return new SafeContext( $text );
		}
	};
	$provider                          = new class( $w['c'] ) implements IntentClassifier {
		public function __construct( private stdClass $c ) {}
		public function classify( SafeContext $context ): Intent {
			++$this->c->classified;
			return Intent::Explore;
		}
	};
	$w['turn']                         = new ProcessTurn(
		$w['threads'],
		$w['threads'],
		$clock,
		$context,
		new ActionRegistry( array( 'explore' => static fn( SafeContext $c, Conversation $t ): string => '¿Qué buscas?' ) ),
		static fn( SafeContext $c ): ?Intent => null,
		static fn( string $id, string $request ): IntentClassifier => $provider,
		static fn( Conversation $t ): bool => true,
		static function (): void {},
		static function () use ( &$w ): void {
			++$w['c']->notices;
		},
		static function ( Conversation $thread, string $reason, string $scope = 'all' ) use ( $retire ): void {
			$retire( $thread, $scope );
		}
	);
	return $w;
}

/** Evento de texto del cliente. */
function baja01_event( string $id, string $text ): ChannelEvent {
	return new ChannelEvent( new InboundEvent( 'whatsapp', 'account-a', 'sender-a', $id, $id, new DateTimeImmutable( '2026-12-20T11:59:00Z' ) ), 'message.text', $text, true );
}

// 3a. ProcessEvent: toda frase positiva retira ambos permisos, cancela la cola y no abre turno, aun con asesora asignada.
foreach ( BAJA01_POSITIVE as $index => $phrase ) {
	if ( 'BAJA, 3000000000' === $phrase || str_contains( $phrase, "\u{200B}" ) ) {
		continue;
	}
	$w = baja01_world( $clock );
	if ( 0 === $index % 2 ) {
		$thread                           = $w['threads']->threads['thread-a'];
		$w['threads']->threads['thread-a'] = $thread->take( 42 );
	}
	$w['event']->handle( array( baja01_event( 'e-' . $index, $phrase ) ) );
	baja01( 0 === $w['c']->turns, 'sigue la venta tras la baja: ' . $phrase );
	baja01( 1 === $w['c']->withdrawals && 2 === count( $w['consents']->history ), 'sin retiro: ' . $phrase . ' w=' . $w['c']->withdrawals . ' h=' . count( $w['consents']->history ) );
	baja01( 'cancelled' === $w['consents']->jobs['marketing:promo-1'] && 'cancelled' === $w['consents']->jobs['marketing:promo-2'] && 'cancelled' === $w['consents']->jobs['marketing:followup-3'] && 'cancelled' === $w['consents']->jobs['order_updates:ship-1'], 'cola sin cancelar: ' . $phrase );
}
// Una promoción ya en cola no sale tras la baja.
$w = baja01_world( $clock );
$w['event']->handle( array( baja01_event( 'queue-1', 'Porfa no me escriban más' ) ) );
baja01( 0 === $w['consents']->dispatch_due(), 'se envió una promoción en cola tras la baja' );
// Sin baja, el despachador sí envía lo pendiente (control).
$control = baja01_world( $clock );
baja01( 2 === $control['consents']->dispatch_due(), 'control del despachador' );

// 3b. ProcessEvent: frases negativas siguen su turno y no tocan permisos ni cola.
foreach ( BAJA01_NEGATIVE as $index => $phrase ) {
	$w = baja01_world( $clock );
	$w['event']->handle( array( baja01_event( 'n-' . $index, $phrase ) ) );
	baja01( 0 === $w['c']->withdrawals && array() === $w['consents']->history, 'baja inventada: ' . $phrase );
	baja01( 'pending' === $w['consents']->jobs['marketing:promo-1'] && 'leased' === $w['consents']->jobs['marketing:promo-2'], 'cola alterada: ' . $phrase );
}
// «No quiero ese serum» no es una baja general: el turno sigue y el permiso queda intacto.
$w = baja01_world( $clock );
$w['event']->handle( array( baja01_event( 'serum-1', 'No quiero ese serum' ) ) );
baja01( 1 === $w['c']->turns && 0 === $w['c']->withdrawals && array() === $w['consents']->history, 'serum: el artículo se descarta sin baja general' );

// 3c. Duplicado: repetir el mismo evento o escribir otra baja no reactiva ni duplica efectos.
$w = baja01_world( $clock );
$w['event']->handle( array( baja01_event( 'dup-1', 'STOP 🙏' ) ) );
$after_first = $w['consents']->appends;
$w['event']->handle( array( baja01_event( 'dup-1', 'STOP 🙏' ) ) );
$w['event']->handle( array( baja01_event( 'dup-2', 'No me manden más promos' ) ) );
baja01( 2 === $after_first && 2 === $w['consents']->appends && 2 === count( $w['consents']->history ), 'la repetición duplicó efectos' );
foreach ( $w['consents']->history as $item ) {
	baja01( 'withdrawn' === $item->state && ! $item->allows( 'whatsapp', $item->purpose ), 'una repetición reactivó el permiso' );
}
baja01( 0 === $w['c']->turns, 'la repetición abrió turno' );

// 3d. Interrupción a mitad del retiro: nada queda a medias y el reintento termina igual, una sola vez.
$w                                 = baja01_world( $clock );
$w['consents']->fail_after_append  = true;
try {
	$w['event']->handle( array( baja01_event( 'int-1', 'Porfa no me escriban más' ) ) );
	throw new LogicException( 'BAJA01: se esperaba la interrupción' );
} catch ( RuntimeException $error ) {
	baja01( 'interrupted' === $error->getMessage(), 'interrupción' );
}
baja01( array() === $w['consents']->history && 'pending' === $w['consents']->jobs['marketing:promo-1'] && array() === $w['threads']->seen, 'el fallo dejó estado a medias' );
$w['consents']->fail_after_append = false;
$w['event']->handle( array( baja01_event( 'int-1', 'Porfa no me escriban más' ) ) );
$w['event']->handle( array( baja01_event( 'int-1', 'Porfa no me escriban más' ) ) );
baja01( 2 === count( $w['consents']->history ) && 'cancelled' === $w['consents']->jobs['marketing:promo-1'] && 0 === $w['consents']->dispatch_due() && 0 === $w['c']->turns, 'reintento tras interrupción' );

// 3e. ProcessTurn (segundo punto de revisión): mismo detector, prioridad sobre el asistente, la asesora y la nota de voz.
foreach ( BAJA01_POSITIVE as $index => $phrase ) {
	if ( 'BAJA, 3000000000' === $phrase || str_contains( $phrase, "\u{200B}" ) ) {
		continue;
	}
	$w = baja01_world( $clock );
	if ( 0 === $index % 2 ) {
		$w['threads']->threads['thread-a'] = $w['threads']->threads['thread-a']->take( 42 );
	}
	$origin = 0 === $index % 3 ? 'voice' : 'text';
	baja01( 'withdrawn' === $w['turn']->handle( 'thread-a', 1, 1, 1, $phrase, $origin ), 'turno sin retirar: ' . $phrase );
	baja01( 0 === $w['c']->classified && 2 === count( $w['consents']->history ) && 'cancelled' === $w['consents']->jobs['marketing:promo-1'], 'efecto del turno: ' . $phrase );
}
foreach ( BAJA01_NEGATIVE as $phrase ) {
	$w      = baja01_world( $clock );
	$result = $w['turn']->handle( 'thread-a', 1, 1, 1, $phrase );
	baja01( 'withdrawn' !== $result && 0 === $w['c']->withdrawals && array() === $w['consents']->history, 'turno inventó baja: ' . $phrase );
}
// Nota de voz: la transcripción pasa por el mismo punto y suprime lo pendiente.
$w = baja01_world( $clock );
baja01( 'withdrawn' === $w['turn']->handle( 'thread-a', 1, 1, 1, 'eh hola mira porfaaa ya no me manden mas promos gracias', 'voice' ), 'nota de voz transcrita' );
baja01( 0 === $w['consents']->dispatch_due(), 'la nota de voz no canceló la cola' );

// 3g. Baja parcial: solo marketing; los avisos del pedido siguen vivos y se envían.
foreach ( BAJA01_PARTIAL as $index => $phrase ) {
	baja01( array( 'scope' => 'marketing', 'privacy' => false ) === $policy->opt_out_scope( $phrase ), 'alcance parcial: ' . $phrase );
	foreach ( array( 'event', 'turn' ) as $path ) {
		$w = baja01_world( $clock );
		if ( 'event' === $path ) {
			$w['event']->handle( array( baja01_event( 'p-' . $index, $phrase ) ) );
		} else {
			baja01( 'withdrawn' === $w['turn']->handle( 'thread-a', 1, 1, 1, $phrase ), 'parcial en turno' );
		}
		baja01( 1 === count( $w['consents']->history ) && 'marketing' === $w['consents']->history[0]->purpose, 'solo marketing: ' . $phrase . ' ' . $path );
		baja01( 'cancelled' === $w['consents']->jobs['marketing:promo-1'] && 'pending' === $w['consents']->jobs['order_updates:ship-1'], 'el pedido debe seguir: ' . $phrase . ' ' . $path );
		baja01( 1 === $w['consents']->dispatch_due() && 'sent' === $w['consents']->jobs['order_updates:ship-1'], 'aviso del pedido sin enviar: ' . $phrase );
	}
}
baja01( 'all' === $policy->opt_out_scope( 'no me manden promos' )['scope'] && 'all' === $policy->opt_out_scope( 'Porfa no me escriban más' )['scope'], 'alcance por defecto' );

// 3h. Supresión de datos: retira todo y pide revisión de una persona.
foreach ( BAJA01_PRIVACY as $index => $phrase ) {
	baja01( array( 'scope' => 'all', 'privacy' => true ) === $policy->opt_out_scope( $phrase ), 'privacidad: ' . $phrase );
	$w = baja01_world( $clock );
	$w['event']->handle( array( baja01_event( 'v-' . $index, $phrase ) ) );
	baja01( 2 === count( $w['consents']->history ) && 1 === $w['c']->reviews && 0 === $w['c']->turns, 'revisión de privacidad en evento: ' . $phrase );
	$w = baja01_world( $clock );
	baja01( 'withdrawn' === $w['turn']->handle( 'thread-a', 1, 1, 1, $phrase, 'voice' ) && 1 === $w['c']->notices && 2 === count( $w['consents']->history ), 'aviso de privacidad en turno: ' . $phrase );
}
$w = baja01_world( $clock );
$w['event']->handle( array( baja01_event( 'v-plain', 'Porfa no me escriban más' ) ) );
baja01( 0 === $w['c']->reviews, 'una baja común no debe pedir revisión' );

// 3i. Preguntas sobre cómo darse de baja: no retiran, se derivan.
foreach ( BAJA01_HOW as $index => $phrase ) {
	baja01( ! $policy->is_opt_out( $phrase ) && null === $policy->opt_out_scope( $phrase ), 'pregunta tomada como baja: ' . $phrase );
	baja01( Intent::Human === $policy->local( new SafeContext( $phrase ) ), 'la pregunta no se deriva: ' . $phrase );
	$w = baja01_world( $clock );
	$w['event']->handle( array( baja01_event( 'q-' . $index, $phrase ) ) );
	baja01( 0 === $w['c']->withdrawals && array() === $w['consents']->history && 1 === $w['c']->reviews, 'la pregunta alteró permisos o no pidió revisión: ' . $phrase );
}
baja01( ! $policy->asks_how_to_opt_out( 'No me escriban más' ) && ! $policy->asks_how_to_opt_out( 'Quiero darme de baja' ), 'asks_how falso positivo' );

// 3j. Ancho completo sin intl y robustez.
baja01( $policy->is_opt_out( 'ＢＡＪＡ' ) && $policy->is_opt_out( 'ｎｏ ｍｅ ｅｓｃｒｉｂａｎ ｍáｓ' ), 'ancho completo' );
foreach ( array( '', "\xff\xfe", "\0", str_repeat( '🛑', 5000 ), str_repeat( 'no ', 4000 ) . 'escriban', str_repeat( 'no me ', 3000 ) ) as $odd ) {
	$policy->is_opt_out( $odd );
}

// 3f. Repetir desde un estado limpio da el mismo resultado.
$first  = baja01_world( $clock );
$second = baja01_world( $clock );
$first['event']->handle( array( baja01_event( 'r-1', 'Porfa no me escriban más' ) ) );
$second['event']->handle( array( baja01_event( 'r-1', 'Porfa no me escriban más' ) ) );
baja01( $first['consents']->jobs === $second['consents']->jobs && count( $first['consents']->history ) === count( $second['consents']->history ), 'resultado no repetible' );

echo "BAJA01 OK\n";
