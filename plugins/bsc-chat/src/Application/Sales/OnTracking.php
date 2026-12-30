<?php
/**
 * Aviso de la guía de despacho.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\TrackingLedger;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Consume `bsc_order_tracking_saved` (el tema lo emite tras guardar una guía válida en Pedidos BSC) y avisa de la guía al chat.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - Relee el pedido (CRUD de WooCommerce). El código y el enlace del evento no se usan: solo lo que el pedido tiene ahora.
 * - Solo avisa con un código no vacío y un enlace HTTPS, sin credenciales ni puerto, cuyo dominio esté en la lista cerrada de
 *   transportadoras de `CARRIERS`. Cualquier otra cosa no escribe nada.
 * - Recogida en tienda, venta de showroom y pedidos sin línea de envío (el cupo de un taller) se excluyen.
 * - Cobro, preparación, despacho y entrega son estados distintos (`stages()`). Una guía válida dice que hay despacho; nunca dice
 *   que hubo entrega, y tampoco lo dicen `shipped` ni `completed`. La entrega solo existe con una confirmación explícita.
 * - Titularidad: solo se comparte la guía por el hilo que el chat vinculó a ese pedido (la fila de SALE04 y las marcas privadas
 *   coinciden), o por el hilo de una identidad `account` verificada del mismo cliente. Un código, un correo o un teléfono no son
 *   prueba (CX04); este módulo no los lee.
 * - Cada pedido guarda la huella de su última guía avisada (pedido, transportadora, código normalizado) con una escritura
 *   condicional, en la misma transacción que el mensaje. Una guía idéntica a la última avisada (evento repetido, edición idéntica
 *   o dos procesos) no hace nada.
 * - Una guía distinta de la última avisada es una corrección, aunque ya se hubiera avisado antes (A, B, A): avisa con otro texto y
 *   la deja auditada.
 * - Un rechazo por titularidad o por exclusión deja una huella terminal por pedido y guía, para no repetirse ni ocupar el barrido.
 * - El barrido solo mira guías guardadas después de la activación (`_bsc_tracking_saved_at` posterior a la marca de activación) y
 *   nunca pedidos completados, cancelados o reembolsados: encender el aviso no despierta pedidos antiguos.
 * - Con una asesora activa, un caso abierto o sin autonomía automática el aviso es un borrador interno, no un mensaje.
 * - No toca inventario, estados, pasarela ni el correo de despacho del tema: ese correo ya existe y aquí nunca se envía otro.
 */
final class OnTracking {
	public const OFF       = 'off';
	public const IGNORED   = 'ignored';
	public const EXCLUDED  = 'excluded';
	public const INACTIVE  = 'inactive';
	public const INVALID   = 'invalid';
	public const STALE     = 'stale';
	public const UNOWNED   = 'unowned';
	public const SENT      = 'sent';
	public const SUGGESTED = 'suggested';
	public const DUPLICATE = 'duplicate';

	/**
	 * Lista cerrada de transportadoras: clave, nombre visible y dominios HTTPS exactos. Operaciones debe confirmarla antes de
	 * encender el aviso; añadir una transportadora es añadir una línea aquí.
	 *
	 * Contrato: de un dominio autorizado se acepta cualquier ruta, consulta y fragmento, así que solo deben incluirse dominios sin
	 * redirecciones abiertas conocidas. El esquema y el dominio se comparan en minúsculas (`HTTPS://Servientrega.com` pasa y se envía
	 * como `https://servientrega.com`); `http` se rechaza siempre.
	 */
	public const CARRIERS = array(
		'servientrega'    => array( 'Servientrega', array( 'servientrega.com', 'www.servientrega.com' ) ),
		'interrapidisimo' => array( 'Interrapidísimo', array( 'interrapidisimo.com', 'www.interrapidisimo.com' ) ),
		'envia'           => array( 'Envía', array( 'envia.co', 'www.envia.co' ) ),
		'coordinadora'    => array( 'Coordinadora', array( 'coordinadora.com', 'www.coordinadora.com' ) ),
		'tcc'             => array( 'TCC', array( 'tcc.com.co', 'www.tcc.com.co' ) ),
		'deprisa'         => array( 'Deprisa', array( 'deprisa.com', 'www.deprisa.com' ) ),
		'4-72'            => array( '4-72', array( '4-72.com.co', 'www.4-72.com.co' ) ),
	);

	/** Estados de pedido en que no hay nada que avisar. */
	private const INACTIVE_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );
	/** Estados que el barrido nunca avisa: el pedido ya terminó. */
	private const SWEEP_SKIP_STATUSES = array( 'completed', 'cancelled', 'refunded' );
	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;
	/** Antigüedad máxima de la fila que el barrido reintenta. */
	private const SWEEP_DAYS = 30;
	/** Largo máximo del enlace. */
	private const MAX_URL = 500;

	/**
	 * Reúne el libro del pedido, los puertos y las barreras de configuración.
	 *
	 * @param TrackingLedger    $ledger Pedido, última guía avisada, huellas terminales y barrido (`Infrastructure\Store\Tracking`).
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados (`tracking.md`).
	 * @param AuditStore        $audit Auditoría de referencias.
	 * @param Clock             $clock Reloj.
	 * @param Closure           $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $autonomy Recibe el canal y dice si el aviso puede salir sin asesora. Falso lo deja como borrador.
	 * @param Closure           $activated Marca Unix del momento en que se encendió el aviso, o 0 si no hay. Sin ella el barrido no avisa.
	 */
	public function __construct(
		private readonly TrackingLedger $ledger,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly AuditStore $audit,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $enabled,
		private readonly Closure $autonomy,
		private readonly Closure $activated
	) {}

	/**
	 * Transportadora de un enlace de seguimiento, o null si no está autorizada.
	 *
	 * Solo `https://` y un dominio exacto de la lista cerrada, sin credenciales, puerto, espacios, comillas ni controles
	 * codificados. El dominio de un enlace parecido, un subdominio ajeno o una dirección IP no pasan.
	 *
	 * @param string $link Enlace tal como lo guardó Pedidos BSC.
	 * @return array{key:string,name:string,url:string}|null `url` ya lleva esquema y dominio en minúsculas.
	 */
	public static function carrier( string $link ): ?array {
		$link = trim( $link );
		if ( '' === $link || strlen( $link ) > self::MAX_URL
			|| 1 !== preg_match( '#^(?i:https)://([A-Za-z0-9.-]+)((?:[/?\#][A-Za-z0-9\-._~:/?\#@!$&*+,;=%]*)?)$#D', $link, $parts )
			|| 1 === preg_match( '/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $link ) ) {
			return null;
		}
		$host = strtolower( $parts[1] );
		foreach ( self::CARRIERS as $key => $carrier ) {
			if ( in_array( $host, $carrier[1], true ) ) {
				return array(
					'key'  => (string) $key,
					'name' => $carrier[0],
					'url'  => 'https://' . $host . $parts[2],
				);
			}
		}
		return null;
	}

	/**
	 * Código de guía normalizado (mayúsculas, sin espacios ni separadores), o vacío si no tiene forma de guía.
	 *
	 * @param string $code Código tal como lo guardó Pedidos BSC.
	 */
	public static function code( string $code ): string {
		$norm = strtoupper( (string) preg_replace( '/[\s._-]+/', '', trim( $code ) ) );
		return 1 === preg_match( '/^[A-Z0-9]{6,30}$/D', $norm ) ? $norm : '';
	}

	/**
	 * Huella de una guía: pedido, transportadora y código normalizado. Un cambio de enlace dentro de la misma transportadora no
	 * la cambia.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $carrier Clave de la transportadora.
	 * @param string $code Código normalizado.
	 */
	public static function fingerprint( int $order_id, string $carrier, string $code ): string {
		return hash( 'sha256', 'bsc-chat-tracking|' . $order_id . '|' . $carrier . '|' . $code );
	}

	/**
	 * Resumen del código y el enlace guardados, con la fórmula con la que el tema emite `bsc_order_tracking_saved`.
	 *
	 * @param string $code Código guardado.
	 * @param string $link Enlace guardado.
	 */
	public static function digest( string $code, string $link ): string {
		return hash( 'sha256', $code . "\n" . $link );
	}

	/**
	 * Estados separados de un pedido. Ninguno se deduce de otro.
	 *
	 * - `charge`: `paid` o `unpaid`, por la fecha de pago del pedido.
	 * - `preparation`: `pending`, `in_progress` (estado `preparing`) o `done` (`shipped` o `completed`).
	 * - `dispatch`: `dispatched` solo con una guía válida de una transportadora autorizada; el estado `shipped` solo no basta.
	 * - `delivery`: `confirmed` solo con la confirmación explícita de la clienta; si no, `unconfirmed`. Ni la guía, ni `shipped`,
	 *   ni `completed`, ni lo que diga la transportadora la declaran.
	 *
	 * @param array<string,mixed> $order Lectura del pedido: `status`, `paid`, `code`, `link`, `delivery_confirmed`.
	 * @return array{charge:string,preparation:string,dispatch:string,delivery:string}
	 */
	public static function stages( array $order ): array {
		$status = (string) ( $order['status'] ?? '' );
		$guide  = '' !== self::code( (string) ( $order['code'] ?? '' ) ) && null !== self::carrier( (string) ( $order['link'] ?? '' ) );
		return array(
			'charge'      => true === ( $order['paid'] ?? false ) ? 'paid' : 'unpaid',
			'preparation' => match ( $status ) {
				'preparing'            => 'in_progress',
				'shipped', 'completed' => 'done',
				default                => 'pending',
			},
			'dispatch'    => $guide ? 'dispatched' : 'none',
			'delivery'    => true === ( $order['delivery_confirmed'] ?? false ) ? 'confirmed' : 'unconfirmed',
		);
	}

	/**
	 * Si el pedido tiene un caso de posventa abierto. Las promociones y las solicitudes de reseña deben consultarlo y callar
	 * mientras sea verdadero. No depende del interruptor del aviso: un caso abierto suspende siempre, y ante un error de lectura
	 * se asume abierto.
	 *
	 * @param int $order_id Pedido.
	 */
	public function promotions_suspended( int $order_id ): bool {
		if ( $order_id < 1 ) {
			return false;
		}
		try {
			return true === $this->ledger->case_open( $order_id );
		} catch ( Throwable $error ) {
			return true;
		}
	}

	/**
	 * Reintenta los avisos que `handle()` no pudo completar. El tema no vuelve a emitir `bsc_order_tracking_saved` si el primer
	 * intento falla, así que este barrido es la red: lo cuelga `Module::periodic()`. Cada pedido se aísla: la falla de uno no
	 * detiene a los demás y se cuenta como `failed`.
	 *
	 * @param int $limit Máximo de pedidos por barrido (1 a 200).
	 * @return array<string,int> Cantidad por resultado de `handle()`, más `failed`.
	 * @throws InvalidArgumentException Si el límite no es válido.
	 */
	public function sweep( int $limit = 50 ): array {
		if ( $limit < 1 || $limit > 200 ) {
			throw new InvalidArgumentException( 'invalid_sweep_limit' );
		}
		if ( ! ( $this->enabled )() ) {
			return array();
		}
		$counts    = array();
		$activated = (int) ( $this->activated )();
		if ( $activated < 1 ) {
			return array();
		}
		$ids = $this->ledger->pending(
			$limit,
			self::SWEEP_DAYS,
			function ( array $order ) use ( $activated ): ?string {
				if ( $order['saved_at'] <= $activated || in_array( $order['status'], self::SWEEP_SKIP_STATUSES, true ) ) {
					return null;
				}
				$guide = $this->guide( $order );
				return null === $guide ? null : $guide['key'];
			}
		);
		foreach ( $ids as $order_id ) {
			try {
				$result = $this->handle( (int) $order_id );
			} catch ( Throwable $error ) {
				$result = 'failed';
			}
			$counts[ $result ] = ( $counts[ $result ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * Trata la guía guardada de un pedido. Se puede repetir sin efecto.
	 *
	 * @param int    $order_id Pedido cuya guía se guardó.
	 * @param string $digest Resumen que emitió el tema, o vacío. Si no coincide con la guía actual, el evento quedó obsoleto: llegará el de la guía vigente.
	 * @return string OFF, IGNORED, EXCLUDED, INACTIVE, INVALID, STALE, UNOWNED, SENT, SUGGESTED o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y el siguiente evento o el barrido lo reintenta.
	 */
	public function handle( int $order_id, string $digest = '' ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = $this->ledger->order( $order_id );
		if ( ! is_array( $order ) ) {
			return self::IGNORED;
		}
		if ( 'ship' !== $order['kind'] ) {
			$this->skip( $order_id, $order, 'excluded' );
			return self::EXCLUDED;
		}
		if ( in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		$guide = $this->guide( $order + array( 'id' => $order_id ) );
		if ( null === $guide ) {
			return self::INVALID;
		}
		if ( '' !== $digest && ! hash_equals( self::digest( $order['code'], $order['link'] ), $digest ) ) {
			return self::STALE;
		}
		$key   = self::fingerprint( $order_id, $guide['carrier'], $guide['code'] );
		$owner = $this->owner( $order_id, $order );
		if ( null === $owner ) {
			$this->skip( $order_id, $order, 'unowned' );
			return self::UNOWNED;
		}
		return $this->notify( $order_id, $order, $guide, $key, $owner );
	}

	/**
	 * Huella terminal del rechazo, una por pedido y guía. Secundaria: si falla, el rechazo se repite y nada más.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param string              $reason Motivo corto.
	 */
	private function skip( int $order_id, array $order, string $reason ): void {
		if ( '' === trim( (string) $order['code'] ) ) {
			return;
		}
		try {
			$this->ledger->skip( $order_id, self::digest( (string) $order['code'], (string) $order['link'] ), $reason );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Guía válida de una lectura de pedido, o null si no es avisable (excluido, inactivo, sin código o con enlace no autorizado).
	 *
	 * @param array<string,mixed> $order Lectura del pedido con su `id`.
	 * @return array{key:string,carrier:string,name:string,code:string,url:string}|null `key` es la huella.
	 */
	private function guide( array $order ): ?array {
		if ( 'ship' !== ( $order['kind'] ?? '' ) || in_array( $order['status'] ?? '', self::INACTIVE_STATUSES, true ) ) {
			return null;
		}
		$code    = self::code( (string) ( $order['code'] ?? '' ) );
		$carrier = self::carrier( (string) ( $order['link'] ?? '' ) );
		if ( '' === $code || null === $carrier ) {
			return null;
		}
		return array(
			'key'     => self::fingerprint( (int) ( $order['id'] ?? 0 ), $carrier['key'], $code ),
			'carrier' => $carrier['key'],
			'name'    => $carrier['name'],
			'code'    => $code,
			'url'     => $carrier['url'],
		);
	}

	/** Consulta pedida por la clienta. No consume el aviso automático ni crea otra guía. */
	public function requested( int $id, string $thread, int $team, string $channel ): ?string {
		if ( $id < 1 || ! ( $this->enabled )() || ! ( $this->autonomy )( $channel, $thread, $team ) ) {
			return null;
		}
		$order = $this->ledger->order( $id );
		if ( ! $order || empty( $order['paid'] ) || ! empty( $order['case_open'] ) || 'ship' !== $order['kind']
			|| in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
			return null;
		}
		$owner = $this->owner( $id, $order );
		if ( ! $owner || $thread !== $owner['thread_id'] || $team !== $owner['team_id'] || $channel !== $owner['channel'] ) {
			return null;
		}
		$guide = $this->guide( $order );
		if ( null === $guide ) {
			return 'Aún no tengo una guía confirmada para este pedido. ¿Quieres que una asesora revise el despacho?';
		}
		return '¡Claro! 💖 Tu guía de ' . $guide['name'] . ' es ' . $guide['code'] . ". Puedes seguirla aquí\n" . $guide['url'];
	}

	/**
	 * Hilo con titularidad comprobada sobre el pedido, o null.
	 *
	 * Con fila del chat: la fila y la marca privada del pedido deben apuntar al mismo hilo, sin revisión de pago pendiente, y si
	 * el pedido y la identidad tienen cliente, el mismo. Sin fila: una identidad `account` verificada del cliente del pedido.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	private function owner( int $order_id, array $order ): ?array {
		$link = $this->ledger->link( $order_id );
		if ( is_array( $link ) ) {
			if ( $link['review'] || '' === $order['thread_mark'] || $order['thread_mark'] !== $link['thread_id'] ) {
				return null;
			}
			if ( $order['customer_id'] > 0 && null !== $link['customer_id'] && $link['customer_id'] !== $order['customer_id'] ) {
				return null;
			}
			return array(
				'thread_id' => $link['thread_id'],
				'team_id'   => $link['team_id'],
				'channel'   => $link['channel'],
			);
		}
		if ( $order['customer_id'] < 1 ) {
			return null;
		}
		$account = $this->ledger->account( $order['customer_id'] );
		return is_array( $account ) ? $account : null;
	}

	/**
	 * Escribe la huella y el aviso en una sola transacción. Si el hilo cambió entre la lectura y el mensaje, se relee.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $guide Guía válida.
	 * @param string              $key Huella.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 * @throws Throwable Si falla la persistencia.
	 */
	private function notify( int $order_id, array $order, array $guide, string $key, array $owner ): string {
		$texts   = $this->texts( $order_id, $order, $guide );
		$thread  = (string) $owner['thread_id'];
		$team    = (int) $owner['team_id'];
		$auto    = ! $order['case_open'] && true === ( $this->autonomy )( (string) $owner['channel'], $thread, $team );
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read = $this->threads->get( $thread, $team );
			if ( null === $read ) {
				$this->skip( $order_id, $order, 'unowned' );
				return self::UNOWNED;
			}
			try {
				$done = $this->work->run(
					function () use ( $order_id, $key, $read, $texts, $thread, $team, $auto ): array {
						$claim = $this->ledger->claim( $order_id, $key, $thread );
						if ( TrackingLedger::SAME === $claim ) {
							return array( self::DUPLICATE, false );
						}
						$correction = TrackingLedger::CHANGED === $claim;
						$text       = $correction ? $texts['corrected'] : $texts['shipped'];
						if ( ! $auto || ConversationState::Bot !== $read->state ) {
							// Con una asesora activa, un caso abierto o sin autonomía automática el aviso es un borrador interno.
							$next    = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'system', 'event', $texts['label'] . ' ' . $text, Delivery::Internal ), $read->version );
							$outcome = self::SUGGESTED;
						} else {
							$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $read->version );
							( $this->enqueue )( $next );
							$outcome = self::SENT;
						}
						if ( $correction ) {
							$this->audit->append( new Change( $team, 'tracking', $next->version, $this->clock->now(), $thread, null, null, 'tracking_corrected' ) );
						}
						return array( $outcome, $correction );
					}
				);
				if ( self::DUPLICATE !== $done[0] ) {
					$this->annotate( $order_id, $order, $guide, $done[0], $done[1] );
				}
				return $done[0];
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa, también la huella. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'tracking_notify_failed' );
	}

	/**
	 * Nota interna del pedido con los cuatro estados. Secundaria: si falla, el aviso ya está hecho y no se repite.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $guide Guía válida.
	 * @param string              $outcome SENT o SUGGESTED.
	 * @param bool                $correction Si fue una corrección.
	 */
	private function annotate( int $order_id, array $order, array $guide, string $outcome, bool $correction ): void {
		$stages = self::stages( $order );
		try {
			$this->ledger->note(
				$order_id,
				sprintf(
					'Chat: %1$s %2$s (%3$s) %4$s. Cobro: %5$s. Preparación: %6$s. Despacho: %7$s. Entrega: %8$s. Correo de despacho del tema: %9$s.',
					$correction ? 'guía corregida' : 'guía',
					$guide['name'],
					'****' . substr( $guide['code'], -4 ),
					self::SENT === $outcome ? 'avisada a la clienta' : 'dejada como borrador para la asesora',
					$stages['charge'],
					$stages['preparation'],
					$stages['dispatch'],
					$stages['delivery'],
					$order['mail'] ? 'enviado' : 'no enviado'
				)
			);
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Textos del aviso. Se componen antes de la transacción: una plantilla ausente no deja nada a medias.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $guide Guía válida.
	 * @return array{shipped:string,corrected:string,label:string}
	 * @throws DomainException Si falta una sección de la plantilla.
	 */
	private function texts( int $order_id, array $order, array $guide ): array {
		$text  = $this->copy->render(
			'tracking',
			array(
				'order'    => '#' . ( '' !== $order['number'] ? $order['number'] : (string) $order_id ),
				'tracking' => $guide['name'] . ', guía ' . $guide['code'] . "\n" . $guide['url'],
			)
		);
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( array( 'shipped', 'corrected', 'suggestion' ) as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new DomainException( 'missing_section' );
			}
		}
		return array(
			'shipped'   => $out['shipped'],
			'corrected' => $out['corrected'],
			'label'     => $out['suggestion'],
		);
	}
}
