<?php
/**
 * Contexto de campaña para el asistente cuando alguien responde a un mensaje de campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Offer;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Qué se le ofreció a esta persona y cómo continuar desde ahí.
 *
 *  - **Solo la campaña y su oferta.** El contexto trae el identificador de la campaña, el objetivo, el producto ofrecido y el
 *    tipo, valor y vigencia de la oferta. Nada del texto de la campaña, del segmento, de las compras ni de la persona.
 *  - **Caduca con la oferta.** Activo mientras `ahora < fin de la oferta` (el mismo límite exclusivo de {@see Offer::open_at()}).
 *    Una campaña sin oferta vale {@see self::DEFAULT_TTL} segundos desde el envío. Con la oferta vencida, un «sí» recibe
 *    `expired`: el asistente lo dice, la oferta no se aplica y no se arma ninguna cotización por su cuenta. Pasados
 *    {@see self::GRACE} segundos del vencimiento ya no se reconoce la campaña.
 *  - **Solo quien la recibió.** Los envíos los entrega `$deliveries( $team, $thread_id )`, que lee lo realmente enviado a ese
 *    hilo. Quien quedó en el grupo de control, quien no fue contactado o quien escribe de otro hilo no tiene contexto.
 *  - **Aceptación estricta.** Solo un «sí, lo quiero» claro (corto, sin pregunta, sin negación, sin cifras ni condiciones)
 *    arma la cotización. Todo lo demás continúa en la conversación normal con el contexto como dato.
 *  - **El servidor cotiza.** La cotización la arma `$quote` con el precio y el stock vigentes ({@see \BSC\Chat\Application\Sales\QuoteCart}).
 *    Esta clase nunca calcula un precio ni un descuento. Si el producto ya no se puede ofrecer, lo dice (`unavailable`).
 *  - **La oferta la aplica un motor autorizado.** Una campaña con oferta solo produce cotización si el motor `$apply` la
 *    devuelve aplicada. Sin motor conectado (estado actual) o si no puede, es `unavailable` (`offer_not_applicable`): no se
 *    cotiza a precio normal algo que se anunció con oferta. Sin motor ni siquiera se llama a `$quote`, que puede guardar el
 *    carrito. Una campaña sin oferta cotiza a precio vigente.
 *  - **El mensaje correcto.** Con el identificador del mensaje contestado solo cuenta el envío de ese mensaje. La identidad
 *    de quien escribe y la del envío deben coincidir: si una de las dos falta y la otra no, el envío no se reconoce. Un envío
 *    cuya versión ya cambió (`version` distinta de `current_version`) no se cotiza (`offer_changed`).
 *
 * `line()` entrega una sola frase armada con campos del servidor, sin texto libre, apta para la memoria del hilo (IA12).
 */
final class CampaignContext {
	/** Segundos de vigencia de una campaña sin oferta (3 días). */
	public const DEFAULT_TTL = 259200;
	/** Segundos tras el vencimiento durante los que aún se reconoce la campaña para avisar que venció (30 días). */
	public const GRACE = 2592000;

	/** Objetivo → palabras para la frase de contexto. */
	private const GOALS = array(
		'repurchase'    => 'recompra',
		'winback'       => 'reactivación',
		'points_expiry' => 'puntos por vencer',
		'restock'       => 'producto de vuelta',
		'seasonal'      => 'fecha especial',
	);

	/** Tildes que se pierden al comparar. */
	private const ACCENTS = array(
		'á' => 'a',
		'é' => 'e',
		'í' => 'i',
		'ó' => 'o',
		'ú' => 'u',
		'ü' => 'u',
		'ñ' => 'n',
	);

	/** Meses para la frase de contexto. */
	private const MONTHS = array( 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );

	/**
	 * Envíos de campaña a un hilo.
	 *
	 * @var Closure(int,string):mixed
	 */
	private Closure $deliveries;

	/**
	 * Armado de la cotización.
	 *
	 * @var Closure(string,list<array<string,int|string|null>>):mixed
	 */
	private Closure $quote;

	/**
	 * Motor de descuento autorizado, si está conectado.
	 *
	 * @var Closure|null
	 */
	private ?Closure $apply;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param Clock    $clock Reloj UTC.
	 * @param callable $deliveries `fn( int $team, string $thread_id ): list<array{campaign:string,goal:string,sent_at:int,product_id:?int,variation_id:?int,quantity:int,offer:?array{kind:string,value:int,ends_at:int}}>`
	 *                 con lo que de verdad se envió a ese hilo (no incluye al grupo de control ni a quien no se contactó).
	 * @param callable $quote `fn( string $thread_id, list<array{product_id:int,variation_id:?int,quantity:int}> ): Cart`; lanza
	 *                 {@see OperationRejected} (`offer_unavailable`, `conflict`…) si no puede cotizar.
	 * @param callable|null $apply `fn( string $thread_id, mixed $cart, array $context ): mixed` que devuelve la cotización con la
	 *                 oferta aplicada, o null si no puede aplicarla. Sin él, ninguna campaña con oferta se cotiza.
	 */
	public function __construct( private readonly Clock $clock, callable $deliveries, callable $quote, ?callable $apply = null ) {
		$this->deliveries = Closure::fromCallable( $deliveries );
		$this->quote      = Closure::fromCallable( $quote );
		$this->apply      = null === $apply ? null : Closure::fromCallable( $apply );
	}

	/**
	 * Campaña a la que responde este hilo, si hay una vigente (o recién vencida).
	 *
	 * @param int         $team Equipo verificado.
	 * @param string      $thread_id Hilo verificado.
	 * @param string|null $message Mensaje de campaña contestado, si el canal lo informa.
	 * @param string|null $identity Identidad verificada de quien escribe.
	 * @return array{status:string,context:array<string,mixed>|null} `status`: `none`, `active`, `expired` o `unavailable`.
	 */
	public function for_thread( int $team, string $thread_id, ?string $message = null, ?string $identity = null ): array {
		if ( $team < 1 || '' === $thread_id ) {
			return $this->found( 'none', null );
		}
		try {
			$rows = ( $this->deliveries )( $team, $thread_id );
		} catch ( Throwable ) {
			return $this->found( 'unavailable', null ); // Sin poder leer lo enviado, no se adivina qué se ofreció.
		}
		if ( ! is_array( $rows ) ) {
			return $this->found( 'unavailable', null );
		}
		$now     = $this->clock->now()->getTimestamp();
		$current = null;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ( ( null !== $message && ( $row['message'] ?? null ) !== $message )
				|| ( $row['identity'] ?? null ) !== $identity ) ) {
				continue; // Otro mensaje u otra identidad: ni se reconoce.
			}
			$context = is_array( $row ) ? $this->context( $row ) : null;
			if ( null === $context || $context['sent_at'] > $now ) {
				continue; // Registro mal formado o con fecha futura: no cuenta.
			}
			if ( null === $current || array( $context['sent_at'], $context['campaign'] ) > array( $current['sent_at'], $current['campaign'] ) ) {
				$current = $context;
			}
		}
		if ( null === $current ) {
			return $this->found( 'none', null );
		}
		if ( $now < $current['valid_until'] ) {
			return $this->found( 'active', $current );
		}
		return $now - $current['valid_until'] < self::GRACE ? $this->found( 'expired', $current ) : $this->found( 'none', null );
	}

	/**
	 * Frase de contexto para la memoria del hilo: solo campos del servidor, sin texto libre ni datos de la persona.
	 *
	 * @param array<string,mixed> $context Contexto de {@see self::for_thread()}.
	 */
	public function line( array $context ): string {
		$offer = $context['offer'];
		$what  = null === $offer ? 'sin oferta' : match ( $offer['kind'] ) {
			Offer::PERCENT       => $offer['value'] . ' % de descuento',
			Offer::FIXED         => 'descuento de ' . $offer['value'] . ' pesos',
			Offer::FREE_SHIPPING => 'envío gratis',
			Offer::GIFT          => 'un regalo',
			default              => 'puntos dobles',
		};
		$zone  = new DateTimeZone( 'America/Bogota' );
		$until = ( new DateTimeImmutable( '@' . $context['valid_until'] ) )->setTimezone( $zone )->modify( '-1 second' );
		return 'Campaña de ' . self::GOALS[ $context['goal'] ] . '; ' . $what . ' hasta el ' . $until->format( 'j' ) . ' de ' . self::MONTHS[ (int) $until->format( 'n' ) - 1 ] . '.';
	}

	/**
	 * Decide qué hacer con el mensaje de alguien que pudo responder a una campaña.
	 *
	 * @param int         $team Equipo verificado.
	 * @param string      $thread_id Hilo verificado.
	 * @param string      $text Mensaje de la clienta.
	 * @param string|null $message Mensaje de campaña contestado.
	 * @param string|null $identity Identidad verificada de quien escribe.
	 * @return array{action:string,reason:string,context:array<string,mixed>|null,line:string|null,cart:mixed}
	 *         `action`: `none` (sin campaña: flujo normal), `continue` (con contexto, flujo normal), `quote` (cotización armada),
	 *         `expired` (la oferta venció: decirlo y no aplicarla), `unavailable` (no se pudo cotizar o leer) o `declined`.
	 */
	public function handle( int $team, string $thread_id, string $text, ?string $message = null, ?string $identity = null ): array {
		$found = $this->for_thread( $team, $thread_id, $message, $identity );
		if ( 'none' === $found['status'] ) {
			return $this->decision( 'none', 'no_campaign', null );
		}
		if ( 'unavailable' === $found['status'] ) {
			return $this->decision( 'unavailable', 'lookup_failed', null );
		}
		$context = $found['context'];
		$intent  = self::intent( $text );
		if ( 'expired' === $found['status'] ) {
			// Solo se avisa a quien parece responder a la oferta; un mensaje cualquiera sigue el flujo normal.
			return 'accept' === $intent ? $this->decision( 'expired', 'offer_expired', $context ) : $this->decision( 'none', 'offer_expired_unrelated', null );
		}
		if ( 'decline' === $intent ) {
			return $this->decision( 'declined', 'customer_declined', $context );
		}
		if ( 'accept' !== $intent ) {
			return $this->decision( 'continue', 'not_an_acceptance', $context );
		}
		if ( null === $context['product_id'] ) {
			return $this->decision( 'continue', 'no_product_offered', $context );
		}
		if ( true === ( $context['superseded'] ?? false ) ) {
			return $this->decision( 'unavailable', 'offer_changed', $context );
		}
		if ( null !== $context['offer'] && null === $this->apply ) {
			return $this->decision( 'unavailable', 'offer_not_applicable', $context );
		}
		try {
			$cart = ( $this->quote )(
				$thread_id,
				array(
					array(
						'product_id'   => $context['product_id'],
						'variation_id' => $context['variation_id'],
						'quantity'     => $context['quantity'],
					),
				)
			);
		} catch ( OperationRejected $rejected ) {
			return $this->decision( 'unavailable', 'offer_unavailable' === $rejected->reason ? 'product_unavailable' : 'quote_failed', $context );
		} catch ( Throwable ) {
			return $this->decision( 'unavailable', 'quote_failed', $context );
		}
		if ( null !== $context['offer'] && null !== $this->apply ) {
			try {
				$cart = ( $this->apply )( $thread_id, $cart, $context );
			} catch ( Throwable ) {
				$cart = null;
			}
			if ( null === $cart ) {
				return $this->decision( 'unavailable', 'offer_not_applicable', $context );
			}
		}
		return $this->decision( 'quote', 'accepted', $context, $cart );
	}

	/**
	 * Clasifica el mensaje: `accept`, `decline` u `other`.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function intent( #[\SensitiveParameter] string $text ): string {
		$plain = trim( (string) preg_replace( '/[^a-z0-9% $]+/', ' ', strtr( mb_strtolower( $text, 'UTF-8' ), self::ACCENTS ) ) );
		$plain = (string) preg_replace( '/\s+/', ' ', $plain );
		if ( '' === $plain || mb_strlen( $plain ) > 60 || substr_count( $plain, ' ' ) >= 8 ) {
			return 'other';
		}
		if ( 1 === preg_match( '/\b(no|nunca|jamas|tampoco|ni)\b/', $plain ) ) {
			return 1 === preg_match( '/\b(no gracias|no lo quiero|no la quiero|ya no|no quiero|no me interesa)\b/', $plain ) ? 'decline' : 'other';
		}
		if ( 1 === preg_match( '/[0-9%$]|\?|\b(cuanto|cuando|cual|cuales|como|donde|que|quien|por que|pero|aunque|si es|depende|descuento|rebaja|mas barato|gratis|regalo)\b/', $text . ' ' . $plain ) ) {
			return 'other';
		}
		return 1 === preg_match( '/^(si|claro|dale|listo|ok|okay|vale|perfecto|de una|acepto)( por favor| gracias)?( (lo|la|los|las) (quiero|llevo|compro|pido))?$|^(si |claro |dale )?(lo|la|los|las) (quiero|llevo|compro|pido)( por favor)?$|^(si )?me interesa$/', $plain ) ? 'accept' : 'other';
	}

	/**
	 * Valida un envío y lo reduce a lo permitido.
	 *
	 * @param array<mixed> $row Registro del envío.
	 * @return array{campaign:string,goal:string,sent_at:int,product_id:int|null,variation_id:int|null,quantity:int,offer:array{kind:string,value:int,ends_at:int}|null,valid_until:int}|null
	 */
	private function context( array $row ): ?array {
		$campaign  = $row['campaign'] ?? null;
		$goal      = $row['goal'] ?? null;
		$sent_at   = $row['sent_at'] ?? null;
		$product   = $row['product_id'] ?? null;
		$variation = $row['variation_id'] ?? null;
		$quantity  = $row['quantity'] ?? null;
		$offer     = $row['offer'] ?? null;
		if ( ! is_string( $campaign ) || 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $campaign ) || ! is_string( $goal ) || ! isset( self::GOALS[ $goal ] )
			|| ! is_int( $sent_at ) || $sent_at < 1 || ( null !== $product && ( ! is_int( $product ) || $product < 1 ) )
			|| ( null !== $variation && ( ! is_int( $variation ) || $variation < 1 || null === $product ) )
			|| ! is_int( $quantity ) || $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
			return null;
		}
		$valid_until = $sent_at + self::DEFAULT_TTL;
		$clean       = null;
		if ( null !== $offer ) {
			$kind = is_array( $offer ) ? ( $offer['kind'] ?? null ) : null;
			$ends = is_array( $offer ) ? ( $offer['ends_at'] ?? null ) : null;
			$val  = is_array( $offer ) ? ( $offer['value'] ?? null ) : null;
			if ( ! is_string( $kind ) || ! in_array( $kind, Offer::KINDS, true ) || ! is_int( $ends ) || $ends <= $sent_at || ! is_int( $val ) || $val < 1 ) {
				return null; // Una oferta que no se entiende invalida el registro: no se adivina su vigencia.
			}
			$clean       = array(
				'kind'    => $kind,
				'value'   => $val,
				'ends_at' => $ends,
			);
			$valid_until = $ends;
		}
		$context = array(
			'campaign'     => $campaign,
			'goal'         => $goal,
			'sent_at'      => $sent_at,
			'product_id'   => $product,
			'variation_id' => $variation,
			'quantity'     => $quantity,
			'offer'        => $clean,
			'valid_until'  => $valid_until,
		);
		if ( is_string( $row['message'] ?? null ) ) {
			$context['message'] = $row['message'];
		}
		if ( is_int( $row['version'] ?? null ) ) {
			$context['version'] = $row['version'];
		}
		if ( array_key_exists( 'current_version', $row ) && $row['current_version'] !== ( $row['version'] ?? null ) ) {
			$context['superseded'] = true;
		}
		return $context;
	}

	/**
	 * Resultado de buscar contexto.
	 *
	 * @param string                   $status Estado.
	 * @param array<string,mixed>|null $context Contexto.
	 * @return array{status:string,context:array<string,mixed>|null}
	 */
	private function found( string $status, ?array $context ): array {
		return array(
			'status'  => $status,
			'context' => $context,
		);
	}

	/**
	 * Decisión para el asistente.
	 *
	 * @param string                   $action Acción.
	 * @param string                   $reason Motivo.
	 * @param array<string,mixed>|null $context Contexto, si lo hay.
	 * @param mixed                    $cart Cotización armada, si la hay.
	 * @return array{action:string,reason:string,context:array<string,mixed>|null,line:string|null,cart:mixed}
	 */
	private function decision( string $action, string $reason, ?array $context, mixed $cart = null ): array {
		return array(
			'action'  => $action,
			'reason'  => $reason,
			'context' => $context,
			'line'    => null === $context ? null : $this->line( $context ),
			'cart'    => $cart,
		);
	}
}
