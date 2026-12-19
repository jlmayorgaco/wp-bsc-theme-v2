<?php
/**
 * Atribuye un episodio al anuncio que originó el chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Ports\AnalyticsStore;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Guarda un toque publicitario de evidencia `referral`, sin datos personales.
 *
 * Recibe el origen ya decodificado por el adaptador (Infrastructure) y lo revalida con reglas propias.
 */
final class RecordReferral {
	private const CHANNELS   = array( 'whatsapp', 'instagram' );
	private const ID_PATTERN = '/^(?!0+$)[0-9]{1,24}$/D';

	/**
	 * Recibe el almacén analítico.
	 *
	 * @param AnalyticsStore $store Almacén seudónimo de analítica.
	 * @param int            $retention_days Días de retención, igual que los episodios.
	 */
	public function __construct(
		private readonly AnalyticsStore $store,
		private readonly int $retention_days = 90
	) {}

	/**
	 * Registra el origen de un episodio si es un anuncio válido.
	 *
	 * Datos inválidos devuelven false sin escribir ni lanzar. La reentrega del mismo anuncio en el mismo
	 * episodio es un no-op (gana el primer registro, con su hora y cuenta). Un fallo real del almacén se propaga.
	 *
	 * @param string            $episode_id UUID del episodio.
	 * @param string            $channel Canal del mensaje.
	 * @param string            $account_id Identificador de la cuenta de Meta.
	 * @param string            $source_type Tipo de origen decodificado.
	 * @param string            $ad_id Identificador del anuncio.
	 * @param string|null       $campaign_id Identificador de campaña, si existe.
	 * @param DateTimeImmutable $occurred_at Instante del mensaje.
	 * @return bool Si quedó registrado o ya lo estaba.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function record( string $episode_id, string $channel, string $account_id, string $source_type, string $ad_id, ?string $campaign_id, DateTimeImmutable $occurred_at ): bool {
		if ( 'ad' !== $source_type || ! in_array( $channel, self::CHANNELS, true )
			|| 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $episode_id )
			|| 1 !== preg_match( self::ID_PATTERN, $ad_id ) ) {
			return false;
		}
		$utc = $occurred_at->setTimezone( new DateTimeZone( 'UTC' ) );
		// Una referencia de campaña inválida se descarta; el anuncio válido se conserva.
		$campaign = null !== $campaign_id && 1 === preg_match( self::ID_PATTERN, $campaign_id ) ? $campaign_id : null;
		$fact     = array(
			// Una clave por episodio y anuncio.
			'touch_key'     => hash( 'sha256', 'bsc-bi-touch-referral-v1:' . $episode_id . ':' . $ad_id ),
			'episode_id'    => $episode_id,
			'evidence'      => 'referral',
			'account_id'    => 1 === preg_match( '/^[A-Za-z0-9_-]{1,24}$/D', $account_id ) ? $account_id : null,
			'ad_id'         => $ad_id,
			'campaign_code' => $campaign,
			'occurred_at'   => $utc->format( 'Y-m-d H:i:s.u' ),
			'expires_at'    => $utc->modify( '+' . $this->retention_days . ' days' )->format( 'Y-m-d H:i:s.u' ),
		);
		// La lectura omite la clave binaria: se identifica por episodio y anuncio.
		foreach ( $this->store->read( 'touches', '1000-01-01 00:00:00.000000', '9999-12-31 23:59:59.999999', $episode_id ) as $existing ) {
			if ( ( $existing['ad_id'] ?? null ) === $ad_id && 'referral' === ( $existing['evidence'] ?? null ) ) {
				return true;
			}
		}
		try {
			$this->store->put( 'touches', $fact );
		} catch ( RuntimeException $error ) {
			// Carrera entre dos entregas del mismo evento: la otra ya lo registró.
			if ( 'Conflicting analytics fact.' === $error->getMessage() ) {
				return true;
			}
			throw $error;
		}
		return true;
	}
}
