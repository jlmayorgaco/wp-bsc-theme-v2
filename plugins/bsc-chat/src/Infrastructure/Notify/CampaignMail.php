<?php
/**
 * Correo de una campaña a una clienta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Notify;

use BSC\Chat\Ports\ReplyComposer;
use Closure;
use Throwable;

/**
 * Arma y entrega el correo de respaldo de una campaña: el texto aprobado de la campaña más el pie de la plantilla
 * `campaign-mail` con el enlace de baja. No decide a quién se escribe (eso es de {@see \BSC\Chat\Application\Outreach\ChooseChannel})
 * ni envía por sí mismo: delega en un transporte inyectado (en WordPress, el envoltorio de `wp_mail` del tema).
 *
 * El transporte recibe `( destino, asunto, cuerpo, cabeceras )` y responde `true` o `'sent'` si el correo salió, `'failed'` si
 * no salió con certeza (error informado, nunca se llamó a `wp_mail`) y cualquier otra cosa si es incierto. Una excepción del
 * transporte también es incierta: pudo haber salido, así que nunca se reintenta por otro canal. Los datos mal formados no
 * llegan al transporte y cuentan como `failed`.
 *
 * Resultado: `sent`, `failed` o `ambiguous`, los mismos valores que consume `ChooseChannel::finish()`.
 */
final class CampaignMail {
	public const SENT      = 'sent';
	public const FAILED    = 'failed';
	public const AMBIGUOUS = 'ambiguous';

	/** Largo máximo del texto de la campaña (el mismo de `Campaign::MAX_BODY`). */
	private const MAX_BODY = 1000;
	/** Largo máximo del asunto. */
	private const MAX_SUBJECT = 150;

	/**
	 * Recibe la plantilla y el transporte.
	 *
	 * @param ReplyComposer $copy Compositor de plantillas aprobadas.
	 * @param Closure       $deliver `fn( string $to, string $subject, string $body, array $headers ): mixed`.
	 */
	public function __construct( private readonly ReplyComposer $copy, private readonly Closure $deliver ) {}

	/**
	 * Envía el correo de la campaña; nunca lanza.
	 *
	 * @param string $to Correo de la persona, ya resuelto por el sistema (nunca lo que la persona escriba).
	 * @param string $body Texto aprobado de la campaña.
	 * @param string $unsubscribe_url Enlace HTTPS de baja de esa persona.
	 * @param string $subject Asunto propio de la campaña; vacío usa el de la plantilla.
	 * @return array{outcome:string,reason:string} `outcome`: `sent`, `failed` o `ambiguous`.
	 */
	public function send( string $to, string $body, string $unsubscribe_url, string $subject = '' ): array {
		$bad = self::invalid( $to, $body, $unsubscribe_url, $subject );
		if ( null !== $bad ) {
			return self::result( self::FAILED, $bad );
		}
		try {
			$sections = $this->sections( $unsubscribe_url );
			$subject  = '' === $subject ? $sections['subject'] : $subject;
			$text     = trim( $body ) . "\n\n" . $sections['footer'];
			if ( self::subject_invalid( $subject ) || strlen( $text ) > 5000 ) {
				return self::result( self::FAILED, 'invalid_message' );
			}
		} catch ( Throwable ) {
			return self::result( self::FAILED, 'template_unavailable' );
		}
		$headers = array(
			'Content-Type: text/plain; charset=UTF-8',
			'List-Unsubscribe: <' . $unsubscribe_url . '>',
		);
		try {
			$answer = ( $this->deliver )( $to, $subject, $text, $headers );
		} catch ( Throwable ) {
			return self::result( self::AMBIGUOUS, 'transport_threw' );
		}
		return match ( true ) {
			true === $answer || self::SENT === $answer   => self::result( self::SENT, 'ok' ),
			self::FAILED === $answer                     => self::result( self::FAILED, 'not_sent' ),
			default                                      => self::result( self::AMBIGUOUS, 'transport_unsure' ),
		};
	}

	/**
	 * Secciones de la plantilla, completas.
	 *
	 * @param string $url Enlace de baja.
	 * @return array{subject:string,footer:string}
	 * @throws \RuntimeException Si falta una sección.
	 */
	private function sections( string $url ): array {
		$text  = $this->copy->render( 'campaign-mail', array( 'url' => $url ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( array( 'subject', 'footer' ) as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new \RuntimeException( 'section_missing' );
			}
		}
		return array(
			'subject' => $out['subject'],
			'footer'  => $out['footer'],
		);
	}

	/**
	 * Motivo por el que los datos no son seguros, o nulo.
	 *
	 * @param string $to Destino.
	 * @param string $body Texto.
	 * @param string $url Enlace de baja.
	 * @param string $subject Asunto.
	 */
	private static function invalid( string $to, string $body, string $url, string $subject ): ?string {
		if ( strlen( $to ) > 254 || 1 === preg_match( '/[\x00-\x20\x7F,;<>]/', $to ) || false === filter_var( $to, FILTER_VALIDATE_EMAIL ) ) {
			return 'invalid_address';
		}
		if ( '' === trim( $body ) || strlen( $body ) > self::MAX_BODY || 1 !== preg_match( '//u', $body )
			|| 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body ) || str_contains( $body, '<' ) || str_contains( $body, '>' ) ) {
			return 'invalid_body';
		}
		if ( 1 !== preg_match( '#^https://[^\s<>"\'\x00-\x1F\x7F]{4,480}$#D', $url ) ) {
			return 'invalid_unsubscribe';
		}
		if ( '' !== $subject && self::subject_invalid( $subject ) ) {
			return 'invalid_subject';
		}
		return null;
	}

	/**
	 * Si el asunto no sirve: vacío, largo, con saltos de línea o caracteres de control.
	 *
	 * @param string $subject Asunto.
	 */
	private static function subject_invalid( string $subject ): bool {
		return '' === trim( $subject ) || strlen( $subject ) > self::MAX_SUBJECT || 1 !== preg_match( '//u', $subject )
			|| 1 === preg_match( '/[\x00-\x1F\x7F\x{2028}\x{2029}]/u', $subject );
	}

	/**
	 * Respuesta con la forma fija.
	 *
	 * @param string $outcome Resultado.
	 * @param string $reason Motivo.
	 * @return array{outcome:string,reason:string}
	 */
	private static function result( string $outcome, string $reason ): array {
		return array(
			'outcome' => $outcome,
			'reason'  => $reason,
		);
	}
}
