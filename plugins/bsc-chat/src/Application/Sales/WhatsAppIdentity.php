<?php
/** Solicitud voluntaria de verificación de cuenta. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use Closure;
use SensitiveParameter;
use Throwable;

/** Solicita un enlace privado. La confirmación usa VerifyCustomer y VerificationPage. */
final readonly class WhatsAppIdentity {
	/**
	 * @param Closure $issue WhatsAppIdentityStore::issue.
	 * @param Closure $send Transporte de correo autorizado, sin registro del contenido.
	 * @param string  $verify_url URL HTTPS local de la página de verificación.
	 * @phpstan-param Closure(string,int,string):?array $issue
	 * @phpstan-param Closure(string,string,string):bool $send
	 */
	public function __construct( private Closure $issue, private Closure $send, private string $verify_url ) {}

	/** La respuesta pública siempre es la misma, incluso si no hay cuenta o falla el envío. */
	public function request( string $thread, int $version, #[SensitiveParameter] string $email ): void {
		$parts = parse_url( $this->verify_url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			return;
		}
		try {
			$challenge = ( $this->issue )( $thread, $version, $email );
			if ( null === $challenge ) {
				return;
			}
			$link = $this->verify_url . '#' . $challenge['token'];
			$body = "Si pediste vincular tu cuenta BSC a WhatsApp, abre el enlace y comprueba los últimos dígitos de tu número antes de confirmar. El chat tendrá acceso a tus pedidos.\n\n{$link}\n\nVence en 15 minutos y solo se puede usar una vez. Si no lo solicitaste, ignora este correo. Nunca reenvíes este enlace.";
			( $this->send )( $challenge['email'], 'Verifica tu cuenta de Bubble', $body );
		} catch ( Throwable $error ) {
			// No exponer detalles del correo, transporte o almacén al chat.
			unset( $error );
		}
	}
}
