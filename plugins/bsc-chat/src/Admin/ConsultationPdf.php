<?php
/** Entrega privada de una rutina. El archivo nunca pasa por la biblioteca pública. */
declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Infrastructure\Db\ErasureRegister;
use RuntimeException;

final class ConsultationPdf {
	public const LIMIT = 2097152;
	private const TTL = 86400;

	public static function register( callable $allowed ): void {
		add_action( 'wp_ajax_bsc_routine_upload', static function () use ( $allowed ): void {
			check_ajax_referer( 'bsc_routine_upload' );
			$id = is_string( $_POST['thread'] ?? null ) ? wp_unslash( $_POST['thread'] ) : '';
			$file = $_FILES['routine'] ?? array();
			try {
				if ( ! is_ssl() || ! $allowed( $id ) ) {
					wp_send_json_error( null, 403 );
				}
				if ( UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || $file['size'] > self::LIMIT || ! is_uploaded_file( $file['tmp_name'] ) ) {
					wp_send_json_error( null, 422 );
				}
				$token = self::save( (string) file_get_contents( $file['tmp_name'] ), $id );
				$link = admin_url( 'admin-post.php?action=bsc_routine', 'https' ) . '#' . $token;
				wp_send_json_success( array( 'link' => $link ) );
			} catch ( \Throwable ) {
				wp_send_json_error( null, 422 );
			}
		} );
		foreach ( array( 'admin_post_bsc_routine', 'admin_post_nopriv_bsc_routine' ) as $hook ) {
			add_action( $hook, self::download( ... ) );
		}
	}

	/** El navegador recibe la clave aleatoria. En la base se conserva solo el archivo cifrado. */
	public static function save( #[\SensitiveParameter] string $pdf, string $thread ): string {
		if ( '' === $thread || ! function_exists( 'sodium_crypto_secretbox' ) || ! str_starts_with( $pdf, '%PDF-' )
			|| strlen( $pdf ) > self::LIMIT || ! str_ends_with( rtrim( $pdf ), '%%EOF' )
			|| preg_match( '~/JS\b|/JavaScript|/Launch|/EmbeddedFile|/OpenAction|/XFA|/RichMedia|/Encrypt\b~i', $pdf ) ) {
			throw new RuntimeException( 'invalid_pdf' );
		}
		$key = random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$packet = $nonce . sodium_crypto_secretbox( hash( 'sha256', $thread, true ) . $pdf, $nonce, $key );
		if ( ! set_transient( 'bsc_routine_' . hash( 'sha256', $key ), base64_encode( $packet ), self::TTL ) ) {
			throw new RuntimeException( 'storage_failed' );
		}
		return bin2hex( $key );
	}

	public static function read( #[\SensitiveParameter] string $token, ?string $thread = null ): ?string {
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		$key = hex2bin( $token );
		$packet = base64_decode( (string) get_transient( 'bsc_routine_' . hash( 'sha256', $key ) ), true );
		if ( ! $packet || strlen( $packet ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		$content = sodium_crypto_secretbox_open( substr( $packet, $n ), substr( $packet, 0, $n ), $key );
		if ( false === $content || ( null !== $thread && ! hash_equals( substr( $content, 0, 32 ), hash( 'sha256', $thread, true ) ) ) ) {
			return null;
		}
		return substr( $content, 32 );
	}

	/** Un enlace preparado para otra clienta o caducado no puede enviarse desde la bandeja. */
	public static function allows( #[\SensitiveParameter] string $body, string $thread, string $channel, ?string $reason ): bool {
		if ( ! str_contains( $body, 'action=bsc_routine' ) ) {
			return true;
		}
		return 'whatsapp' === $channel && 'bsc_consult' === $reason && 1 === substr_count( $body, 'action=bsc_routine' )
			&& preg_match( '/action=bsc_routine#([a-f0-9]{64})(?:\s|$)/D', $body, $matches )
			&& null !== self::read( $matches[1], $thread );
	}

	/**
	 * Estado HTTP y archivo de una descarga. DAT01: con bajas sin aplicar no se entrega ningún adjunto guardado.
	 *
	 * @return array{0:int,1:string|null}
	 */
	public static function deliver( #[\SensitiveParameter] string $token ): array {
		if ( ErasureRegister::reads_blocked() ) {
			return array( 503, null );
		}
		$pdf = self::read( $token );
		return null === $pdf ? array( 410, null ) : array( 200, $pdf );
	}

	/** La clave viaja en el fragmento y en el POST, nunca en la URL que recibe el servidor. */
	public static function download(): never {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( ! is_ssl() ) {
			status_header( 403 );
			exit;
		}
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			list( $status, $pdf ) = self::deliver( is_string( $_POST['token'] ?? null ) ? $_POST['token'] : '' );
			if ( null === $pdf ) {
				status_header( $status );
				exit( 503 === $status ? 'El archivo no está disponible por ahora. Inténtalo más tarde.' : 'Este enlace ya no está disponible. Pídele uno nuevo a tu asesora.' );
			}
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: attachment; filename="Rutina-BSC.pdf"' );
			exit( $pdf );
		}
		$key = bin2hex( random_bytes( 16 ) );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-$key'; style-src 'nonce-$key'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
		header( 'Content-Type: text/html; charset=UTF-8' );
		?>
<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tu rutina · BSC</title><style nonce="<?php echo esc_attr( $key ); ?>">body{font:16px/1.6 system-ui;color:#31252c;margin:12vh auto;padding:1.5rem;max-width:26rem;border-top:5px solid #f6c1cf}button{padding:1rem 2rem;border:0;background:#30242b;border-radius:3rem;color:white;font:inherit}</style>
<h1>Tu rutina de BSC</h1><p>Este enlace es privado y dura 24 horas. Guarda el PDF en un dispositivo de confianza.</p>
<form method="post"><input type="hidden" name="token"><button disabled>Descargar rutina en PDF</button></form>
<script nonce="<?php echo esc_attr( $key ); ?>">const token=location.hash.slice(1);history.replaceState(null,'',location.pathname+location.search);if(/^[a-f0-9]{64}$/.test(token)){document.querySelector('input').value=token;document.querySelector('button').disabled=false}else{document.querySelector('p').textContent='Abre el enlace completo que te envió tu asesora.'}</script></html>
		<?php
		exit;
	}
}
