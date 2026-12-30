<?php
/**
 * Emisión de la oferta de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\Offer;
use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Entrega a una persona su cupón de campaña, una sola vez, dentro del presupuesto y de la vigencia.
 *
 * No decide a quién se le escribe ni cuándo: eso es de la agenda y de la política de contacto. Aquí solo se emite y se
 * contabiliza. `$allowed` es la última pregunta antes de comprometer dinero (permiso comercial vigente, sin baja ni
 * incidencia) y la contesta quien conecta esto; si falla o dice que no, no se emite nada.
 *
 * Orden, todo dentro de la sección crítica de la campaña (`atomic`):
 *  1. si la persona ya tiene su cupón, se devuelve el mismo (`exists`), aunque la campaña esté pausada;
 *  2. con la campaña pausada no se emite (`paused`);
 *  3. se reserva el compromiso en el presupuesto; si no cabe, la campaña se pausa (`paused`, `budget_exhausted`);
 *  4. se crea el cupón con WooCommerce; si falla, la reserva se libera y no queda nada (`error`).
 * Al emitir el último cupón que cabe, la campaña también se pausa: `exhausted` es verdadero en esa respuesta.
 *
 * El libro (`$ledger`) lo trae {@see \BSC\Chat\Infrastructure\Store\CouponIssuer::ledger()}.
 */
final class IssueOffer {
	/** Funciones obligatorias del libro. */
	private const REQUIRED = array( 'atomic', 'existing', 'paused', 'pause', 'spent', 'reserve', 'release', 'email', 'create' );

	/**
	 * Libro validado.
	 *
	 * @var array<string,Closure>
	 */
	private array $ledger;

	/**
	 * Construye el caso de uso.
	 *
	 * @param array<string,Closure> $ledger Libro de cupones y presupuesto.
	 * @param Closure               $allowed `fn( int $user, string $campaign ): bool`.
	 * @param Clock                 $clock Reloj UTC.
	 * @throws InvalidArgumentException Si falta una función del libro.
	 */
	public function __construct( array $ledger, private readonly Closure $allowed, private readonly Clock $clock ) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $ledger[ $name ] ?? null ) instanceof Closure ) {
				throw new InvalidArgumentException( 'ledger_incomplete' );
			}
		}
		$this->ledger = $ledger;
	}

	/**
	 * Emite (o devuelve) el cupón de la persona.
	 *
	 * @param Offer $offer Oferta de la campaña.
	 * @param int   $user Cuenta de la tienda, ya resuelta por el sistema (nunca lo que la persona escriba).
	 * @return array{status:string,reason:string,code:string,expires_at:int,exhausted:bool,remaining:int}
	 *         `status`: `issued`, `exists`, `paused`, `closed`, `skip`, `unsupported`, `invalid` o `error`.
	 */
	public function issue( Offer $offer, int $user ): array {
		if ( $user < 1 ) {
			return $this->result( 'invalid', 'user' );
		}
		if ( ! $offer->is_coupon() ) {
			return $this->result( 'unsupported', 'kind' );
		}
		$now = $this->clock->now()->getTimestamp();
		if ( ! $offer->open_at( $now ) ) {
			// Antes de empezar o después de terminar no se emite; quien ya tiene su cupón lo ve en `exists`.
			return $this->guarded(
				$offer,
				$user,
				fn(): array => $this->existing_or( $offer, $user, $this->result( 'closed', 'window' ) )
			);
		}
		return $this->guarded( $offer, $user, fn(): array => $this->locked( $offer, $user, $now ) );
	}

	/**
	 * Cuánto presupuesto queda y si la campaña está pausada.
	 *
	 * @param Offer $offer Oferta.
	 * @return array{paused:bool,spent:int,remaining:int}|null Nulo si el libro falla.
	 */
	public function state( Offer $offer ): ?array {
		try {
			$spent = ( $this->ledger['spent'] )( $offer->campaign );
			$pause = ( $this->ledger['paused'] )( $offer->campaign );
		} catch ( Throwable ) {
			return null;
		}
		return array(
			'paused'    => (bool) $pause,
			'spent'     => (int) $spent,
			'remaining' => max( 0, $offer->budget - (int) $spent ),
		);
	}

	/**
	 * Ejecuta dentro de la sección crítica; cualquier fallo sale como `error` sin detalles.
	 *
	 * @param Offer   $offer Oferta.
	 * @param int     $user Cuenta.
	 * @param Closure $work Trabajo.
	 * @return array{status:string,reason:string,code:string,expires_at:int,exhausted:bool,remaining:int}
	 */
	private function guarded( Offer $offer, int $user, Closure $work ): array {
		unset( $user );
		try {
			$out = ( $this->ledger['atomic'] )( $offer->campaign, $work );
		} catch ( Throwable ) {
			return $this->result( 'error', 'unavailable' );
		}
		return is_array( $out ) && isset( $out['status'] ) ? $out : $this->result( 'error', 'unavailable' );
	}

	/**
	 * Lo que pasa dentro de la sección crítica.
	 *
	 * @param Offer $offer Oferta.
	 * @param int   $user Cuenta.
	 * @param int   $now Segundos UTC.
	 * @return array{status:string,reason:string,code:string,expires_at:int,exhausted:bool,remaining:int}
	 */
	private function locked( Offer $offer, int $user, int $now ): array {
		$have = $this->existing_or( $offer, $user, null );
		if ( null !== $have ) {
			return $have;
		}
		if ( true === ( $this->ledger['paused'] )( $offer->campaign ) ) {
			return $this->result( 'paused', 'campaign_paused', $this->remaining( $offer ) );
		}
		if ( true !== ( $this->allowed )( $user, $offer->campaign ) ) {
			return $this->result( 'skip', 'not_allowed', $this->remaining( $offer ) );
		}
		$email = ( $this->ledger['email'] )( $user );
		if ( ! is_string( $email ) || '' === $email ) {
			return $this->result( 'skip', 'no_email', $this->remaining( $offer ) );
		}
		$commit   = $offer->commitment();
		$reserved = ( $this->ledger['reserve'] )( $offer->campaign, $user, $commit, $offer->budget );
		if ( 'exhausted' === $reserved ) {
			( $this->ledger['pause'] )( $offer->campaign, 'budget_exhausted' );
			return $this->result( 'paused', 'budget_exhausted', $this->remaining( $offer ) );
		}
		if ( 'ok' !== $reserved ) {
			return $this->result( 'error', 'reserve_failed', $this->remaining( $offer ) );
		}
		try {
			$made = ( $this->ledger['create'] )( $offer, $user, $email, $offer->expires_at( $now ) );
		} catch ( Throwable ) {
			( $this->ledger['release'] )( $offer->campaign, $user, $commit );
			return $this->result( 'error', 'create_failed', $this->remaining( $offer ) );
		}
		$left      = $this->remaining( $offer );
		$exhausted = $left < $commit;
		if ( $exhausted ) {
			( $this->ledger['pause'] )( $offer->campaign, 'budget_exhausted' );
		}
		$result               = $this->result( 'issued', 'ok', $left );
		$result['code']       = (string) $made['code'];
		$result['expires_at'] = (int) $made['expires_at'];
		$result['exhausted']  = $exhausted;
		return $result;
	}

	/**
	 * El cupón que la persona ya tiene, si lo tiene.
	 *
	 * @param Offer                    $offer Oferta.
	 * @param int                      $user Cuenta.
	 * @param array<string,mixed>|null $otherwise Qué devolver si no tiene.
	 * @return array{status:string,reason:string,code:string,expires_at:int,exhausted:bool,remaining:int}|null
	 */
	private function existing_or( Offer $offer, int $user, ?array $otherwise ): ?array {
		$have = ( $this->ledger['existing'] )( $offer->campaign, $user );
		if ( is_array( $have ) && '' !== (string) ( $have['code'] ?? '' ) ) {
			$result               = $this->result( 'exists', 'already_issued', $this->remaining( $offer ) );
			$result['code']       = (string) $have['code'];
			$result['expires_at'] = (int) ( $have['expires_at'] ?? 0 );
			return $result;
		}
		return $otherwise;
	}

	/**
	 * Presupuesto que queda por comprometer.
	 *
	 * @param Offer $offer Oferta.
	 * @return int Pesos que quedan por comprometer.
	 */
	private function remaining( Offer $offer ): int {
		return max( 0, $offer->budget - (int) ( $this->ledger['spent'] )( $offer->campaign ) );
	}

	/**
	 * Respuesta con la forma fija.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param int    $remaining Presupuesto que queda.
	 * @return array{status:string,reason:string,code:string,expires_at:int,exhausted:bool,remaining:int}
	 */
	private function result( string $status, string $reason, int $remaining = 0 ): array {
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'code'       => '',
			'expires_at' => 0,
			'exhausted'  => false,
			'remaining'  => $remaining,
		);
	}
}
