<?php
/**
 * Decisión de las credenciales de Instagram: todas juntas o ninguna.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

/**
 * Función pura. Instagram Login tiene token, secreto de app y token de verificación propios. Se usan las tres juntas o ninguna:
 * jamás se completan una a una con las de WhatsApp (otra app de Meta) ni se arranca con una parte, porque un token de una app con el
 * secreto de otra firmaría o rechazaría tráfico ajeno.
 */
final class InstagramCredentials {
	/** Las tres están: se puede conectar. */
	public const COMPLETE = 'complete';

	/** Ninguna está: Instagram no está configurado. */
	public const NONE = 'none';

	/** Falta alguna: configuración a medias, Instagram no se conecta. */
	public const PARTIAL = 'partial';

	/**
	 * Estado del conjunto y, solo si está completo, los valores.
	 *
	 * @param string|null $token Token de acceso de Instagram (`meta_ig_token`).
	 * @param string|null $app_secret Secreto de la app de Instagram (`meta_ig_app`).
	 * @param string|null $verify Token de verificación del webhook (`meta_ig_verify`).
	 * @return array{state:string,token:?string,app_secret:?string,verify_token:?string}
	 */
	public static function decide( #[\SensitiveParameter] ?string $token, #[\SensitiveParameter] ?string $app_secret, #[\SensitiveParameter] ?string $verify ): array {
		$present = array_filter( array( $token, $app_secret, $verify ), static fn( ?string $value ): bool => null !== $value && '' !== trim( $value ) );
		if ( 3 === count( $present ) ) {
			return array(
				'state'        => self::COMPLETE,
				'token'        => $token,
				'app_secret'   => $app_secret,
				'verify_token' => $verify,
			);
		}
		return array(
			'state'        => array() === $present ? self::NONE : self::PARTIAL,
			'token'        => null,
			'app_secret'   => null,
			'verify_token' => null,
		);
	}
}
