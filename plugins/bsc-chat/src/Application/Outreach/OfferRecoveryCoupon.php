<?php
/**
 * Cupón de recuperación en el segundo recordatorio del carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\RecoveryCouponRule;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Toma el recordatorio que {@see RecoverCart::before_send()} ya autorizó (`status` `send`, con la reserva de contacto en la
 * mano) y, si la regla lo permite, le agrega al final el cupón de uso único de la persona. No decide a quién se escribe ni
 * cuándo: no sustituye al árbitro ({@see ArbitrateSend}), a la política de contacto ni a la reserva. Si la regla no aplica o
 * algo falla, el recordatorio sale **igual y sin cupón**: el cupón nunca bloquea un mensaje que ya podía salir.
 *
 * Orden:
 *  1. el mensaje es un envío autorizado con texto;
 *  2. la regla está encendida y la persona merece el cupón ({@see RecoveryCouponRule::why_not()}: segundo mensaje, primero ya
 *     enviado hace al menos la espera, carrito sin recuperar). Los datos son del servidor; todo lo demás del contexto se ignora,
 *     en particular cualquier pedido de otro descuento: el asistente no negocia;
 *  3. el texto con el cupón se comprueba con valores de ensayo ANTES de emitir nada, para no dejar un cupón sin entregar;
 *  4. una sola vez por persona en el periodo: se anota la intención (`begin`) antes de emitir. Si la persona ya tiene una nota de
 *     otro periodo dentro del periodo configurado, no hay cupón (`period_limit`). Una nota de este mismo periodo permite repetir
 *     el recordatorio con el mismo cupón (el código es el mismo, no cuesta otra vez);
 *  5. {@see IssueOffer::issue()} emite dentro de su sección crítica, con presupuesto y permiso;
 *  6. con el cupón en la mano se confirma la nota y se agrega el texto. Si la emisión no produjo cupón, la nota nueva se retira.
 *
 * Ante un corte entre anotar y emitir, queda una nota sin cupón: la persona no recibe cupón en ese periodo (errar hacia dar de
 * menos, nunca de más).
 *
 * Diario (`$journal`, lo trae el almacén): `begin( user, at, campaign, cutoff )` → `new` (nota creada), `same` (ya había una de
 * esta campaña) o `recent` (otra de un periodo anterior posterior a `cutoff`), atómica; `commit( user, campaign, code )`;
 * `abort( user, campaign )` retira una nota que este proceso creó sin cupón.
 */
final class OfferRecoveryCoupon {
	/** Funciones obligatorias del diario. */
	private const REQUIRED = array( 'begin', 'commit', 'abort' );

	/** Código de ensayo con la misma forma que los reales. */
	private const SAMPLE_CODE = 'BSC-000000000000';

	/** Largo máximo del mensaje completo. */
	private const MAX_TEXT = 1500;

	/**
	 * Diario validado.
	 *
	 * @var array<string,Closure>
	 */
	private array $journal;

	/**
	 * Recibe las piezas.
	 *
	 * @param RecoveryCouponRule    $rule Regla vigente.
	 * @param IssueOffer            $issuer Emisión de cupones con presupuesto.
	 * @param ReplyComposer         $copy Compositor de plantillas aprobadas.
	 * @param Clock                 $clock Reloj UTC.
	 * @param array<string,Closure> $journal Diario de personas con cupón.
	 * @throws InvalidArgumentException Si falta una función del diario.
	 */
	public function __construct(
		private readonly RecoveryCouponRule $rule,
		private readonly IssueOffer $issuer,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		array $journal
	) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $journal[ $name ] ?? null ) instanceof Closure ) {
				throw new InvalidArgumentException( 'journal_incomplete' );
			}
		}
		$this->journal = $journal;
	}

	/**
	 * Agrega el cupón al recordatorio si corresponde. Nunca lanza.
	 *
	 * @param array<string,mixed> $sent Resultado de `before_send` (`status` y `text`, más lo que traiga: se conserva).
	 * @param array<string,mixed> $context `user` (cuenta de la tienda, ya resuelta), `step`, `first_sent_at` y `recovered`.
	 * @return array<string,mixed> El mismo `$sent`, con `text` ampliado si hubo cupón, y `coupon`: `status` (`added` o `none`),
	 *         `reason` y `code`.
	 */
	public function decorate( array $sent, array $context ): array {
		if ( 'send' !== ( $sent['status'] ?? null ) || ! is_string( $sent['text'] ?? null ) || '' === trim( $sent['text'] ) ) {
			return $this->without( $sent, 'not_sendable' );
		}
		$user = $context['user'] ?? null;
		if ( ! is_int( $user ) || $user < 1 ) {
			return $this->without( $sent, 'invalid_user' );
		}
		$now = $this->clock->now()->getTimestamp();
		$why = $this->rule->why_not( $context, $now );
		if ( null !== $why ) {
			return $this->without( $sent, $why );
		}
		$offer = $this->rule->offer_at( $now );
		if ( null === $offer ) {
			return $this->without( $sent, 'rule_off' );
		}
		try {
			$sample = $this->coupon_text( self::SAMPLE_CODE, $now + 86400 );
			if ( strlen( $sent['text'] ) + 2 + strlen( $sample ) > self::MAX_TEXT ) {
				return $this->without( $sent, 'too_long' );
			}
		} catch ( Throwable ) {
			return $this->without( $sent, 'template_unavailable' );
		}
		$began  = null;
		$issued = null;
		try {
			$began = ( $this->journal['begin'] )( $user, $now, $offer->campaign, $this->rule->cutoff( $now ) );
			if ( 'recent' === $began ) {
				return $this->without( $sent, 'period_limit' );
			}
			if ( 'new' !== $began && 'same' !== $began ) {
				return $this->without( $sent, 'error' );
			}
			$issued = $this->issuer->issue( $offer, $user );
			if ( ! in_array( $issued['status'], array( 'issued', 'exists' ), true ) || '' === $issued['code'] ) {
				$this->retire( $user, $offer->campaign, $began );
				return $this->without( $sent, $this->reason( $issued ) );
			}
			$text = trim( $sent['text'] ) . "\n\n" . $this->coupon_text( $issued['code'], $issued['expires_at'] );
			$this->confirm( $user, $offer->campaign, $issued['code'] );
		} catch ( Throwable ) {
			if ( null !== $began && null === $issued ) { // Con el cupón ya emitido la nota se queda: sigue contando.
				$this->retire( $user, $offer->campaign, (string) $began );
			}
			return $this->without( $sent, 'error' );
		}
		$sent['text']   = $text;
		$sent['coupon'] = array(
			'status' => 'added',
			'reason' => 'ok',
			'code'   => $issued['code'],
		);
		return $sent;
	}

	/**
	 * Texto del cupón.
	 *
	 * @param string $code Código.
	 * @param int    $expires Vencimiento, segundos UTC.
	 * @throws \RuntimeException Si falta la sección de la plantilla.
	 */
	private function coupon_text( string $code, int $expires ): string {
		$date  = ( new DateTimeImmutable( '@' . $expires ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'd/m/Y' );
		$text  = $this->copy->render(
			'recovery-coupon',
			array(
				'code'    => $code,
				'benefit' => $this->rule->benefit(),
				'expires' => $date,
			)
		);
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$found = null;
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			if ( 'coupon' === $parts[ $i ] ) {
				$found = trim( $parts[ $i + 1 ] );
			}
		}
		if ( null === $found || '' === $found ) {
			throw new \RuntimeException( 'section_missing' );
		}
		return $found;
	}

	/**
	 * Asocia el código a la nota. Un fallo no se propaga ni retira la nota: el cupón ya existe y la nota sigue contando.
	 *
	 * @param int    $user Cuenta.
	 * @param string $campaign Campaña.
	 * @param string $code Código emitido.
	 */
	private function confirm( int $user, string $campaign, string $code ): void {
		try {
			( $this->journal['commit'] )( $user, $campaign, $code );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Retira la nota que este proceso creó, si la creó. Un fallo no se propaga: queda una nota sin cupón (se da de menos).
	 *
	 * @param int    $user Cuenta.
	 * @param string $campaign Campaña.
	 * @param string $began Resultado de `begin`.
	 */
	private function retire( int $user, string $campaign, string $began ): void {
		if ( 'new' !== $began ) {
			return;
		}
		try {
			( $this->journal['abort'] )( $user, $campaign );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Motivo legible de una emisión sin cupón.
	 *
	 * @param array<string,mixed> $issued Respuesta de `IssueOffer`.
	 */
	private function reason( array $issued ): string {
		return match ( $issued['reason'] ?? '' ) {
			'budget_exhausted', 'campaign_paused' => 'budget',
			'not_allowed'                         => 'not_allowed',
			'no_email'                            => 'no_email',
			'window'                              => 'rule_off',
			default                               => 'error',
		};
	}

	/**
	 * Devuelve el recordatorio sin tocar y dice por qué no hay cupón.
	 *
	 * @param array<string,mixed> $sent Recordatorio.
	 * @param string              $reason Motivo.
	 * @return array<string,mixed>
	 */
	private function without( array $sent, string $reason ): array {
		$sent['coupon'] = array(
			'status' => 'none',
			'reason' => $reason,
			'code'   => '',
		);
		return $sent;
	}
}
