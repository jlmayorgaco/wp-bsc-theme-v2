<?php
/**
 * Interpretación del objeto de referencia que Meta adjunta a un chat nacido de un anuncio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

/**
 * Extrae solo el tipo de origen y los identificadores de anuncio y campaña.
 *
 * Nunca lanza: una referencia ausente, enorme o con tipos inesperados devuelve null.
 * Descarta titulares, textos, URL, ctwa_clid y cualquier otro campo.
 */
final class ReferralCodec {
	private const MAX_FIELDS = 64;
	private const ID_PATTERN = '/^(?!0+$)[0-9]{1,24}$/D';

	/**
	 * Interpreta la referencia cruda de un mensaje entrante.
	 *
	 * @param mixed $referral Valor decodificado de `referral`.
	 * @return array{source_type:string,ad_id:string,campaign_id:?string}|null Origen atribuible o null.
	 */
	public static function decode( mixed $referral ): ?array {
		if ( ! is_array( $referral ) || array() === $referral || count( $referral ) > self::MAX_FIELDS ) {
			return null;
		}
		$type = $referral['source_type'] ?? null;
		if ( null === $type && isset( $referral['ad_id'] ) ) {
			// Instagram entrega ad_id sin source_type.
			$type = 'ad';
		}
		// Una publicación orgánica o un tipo desconocido no es un anuncio.
		if ( 'ad' !== $type ) {
			return null;
		}
		$ad_id = self::identifier( $referral['ad_id'] ?? $referral['source_id'] ?? null );
		if ( null === $ad_id ) {
			return null;
		}
		return array(
			'source_type' => 'ad',
			'ad_id'       => $ad_id,
			'campaign_id' => self::identifier( $referral['campaign_id'] ?? null ),
		);
	}

	/**
	 * Interpreta los metadatos que los adaptadores ya conservan del mensaje.
	 *
	 * @param array<string,string> $metadata Metadatos del ChannelEvent.
	 * @return array{source_type:string,ad_id:string,campaign_id:?string}|null Origen atribuible o null.
	 */
	public static function from_metadata( array $metadata ): ?array {
		$referral = array();
		foreach ( array( 'source_type', 'source_id', 'ad_id', 'campaign_id' ) as $key ) {
			if ( isset( $metadata[ $key ] ) ) {
				$referral[ $key ] = $metadata[ $key ];
			}
		}
		// Sin tipo explícito, source_id no distingue anuncio de publicación: solo ad_id es seguro.
		if ( ! isset( $referral['source_type'] ) && ! isset( $referral['ad_id'] ) ) {
			return null;
		}
		return self::decode( $referral );
	}

	/**
	 * Acepta solo identificadores numéricos cortos de Meta.
	 *
	 * @param mixed $value Valor crudo.
	 */
	private static function identifier( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( self::ID_PATTERN, $value ) ? $value : null;
	}
}
