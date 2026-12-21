<?php
/**
 * Política de contacto al vencimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

/** Decide sobre evidencia reciente obtenida por el servidor. */
final class ContactPolicy {
	/**
	 * Configura el máximo de promociones por cliente.
	 *
	 * @param int $weekly_limit Máximo piloto por persona vinculada en siete días.
	 * @throws \InvalidArgumentException Si el límite es menor a uno.
	 */
	public function __construct( private readonly int $weekly_limit = 1 ) {
		if ( $weekly_limit < 1 ) {
			throw new \InvalidArgumentException( 'invalid_weekly_limit' );
		}
	}

	/**
	 * La evidencia se obtiene bajo bloqueo de las fuentes vigentes. Los indicadores
	 * incluyen exclusiones, atención, permiso, canal, plantilla y horario.
	 *
	 * @param array<string,mixed> $job Trabajo interno.
	 * @param array<string,mixed> $facts Evidencia actual.
	 * @param array<string,mixed> $rules Reglas vigentes.
	 * @param int                 $now Instante UTC.
	 */
	public function decide( array $job, array $facts, array $rules, int $now ): string {
		if ( isset( $facts['expires_at'] ) && ( ! is_int( $facts['expires_at'] ) || $facts['expires_at'] <= $now ) ) {
			return 'evidence_missing';
		}
		$purpose   = $job['purpose'] ?? null;
		$marketing = in_array( $purpose, array( 'cart', 'replenish', 'review' ), true );
		if ( ( ! $marketing && ! in_array( $purpose, array( 'payment', 'shipping', 'seat_notice' ), true ) )
			|| ( $marketing ? 'marketing' : 'service' ) !== ( $job['purpose_class'] ?? null )
			|| ! in_array( $job['channel'] ?? null, array( 'whatsapp', 'instagram' ), true ) ) {
			return 'unknown_purpose';
		}
		if ( $marketing && 'instagram' === ( $job['channel'] ?? null ) ) {
			return 'instagram_commercial_disabled';
		}
		if ( true !== ( $facts['evidence_complete'] ?? null ) || true !== ( $facts['exclusions_checked'] ?? null ) ) {
			return 'evidence_missing';
		}
		if ( true !== ( $facts['authorized'] ?? null ) || true !== ( $facts['consent_current'] ?? null ) || false !== ( $facts['withdrawn'] ?? null ) ) {
			return 'permission_missing';
		}
		if ( false !== ( $facts['open_issue'] ?? null ) || true !== ( $facts['human_clear'] ?? null ) ) {
			return 'attention_pending';
		}
		if ( in_array( $purpose, array( 'cart', 'replenish' ), true )
			&& ( false !== ( $facts['purchased'] ?? null ) || true !== ( $facts['stock_available'] ?? null ) ) ) {
			return 'commerce_changed';
		}
		if ( true !== ( $facts['contact_available'] ?? null ) || true !== ( $facts['channel_allowed'] ?? null )
			|| true !== ( $facts['template_allowed'] ?? null ) || true !== ( $facts['within_hours'] ?? null ) ) {
			return 'channel_blocked';
		}
		if ( $marketing && ( true !== ( $facts['person_linked'] ?? null )
			|| ! is_int( $facts['promotion_count_7d'] ?? null ) || $facts['promotion_count_7d'] < 0
			|| $facts['promotion_count_7d'] >= $this->weekly_limit ) ) {
			return 'weekly_limit';
		}
		if ( ! is_int( $rules['version'] ?? null ) || $rules['version'] < 1
			|| ( 'cart' === ( $job['purpose'] ?? null ) && true !== ( $rules['cart_enabled'] ?? null ) ) ) {
			return 'rule_disabled';
		}
		return 'allowed';
	}
}
