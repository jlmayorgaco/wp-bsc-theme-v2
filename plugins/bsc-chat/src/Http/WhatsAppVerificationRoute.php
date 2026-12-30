<?php
/** Confirmación privada de cuenta para WhatsApp. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Infrastructure\Db\WhatsAppIdentityStore;

/** Página sin recursos de terceros. El GET nunca consume el enlace. */
final readonly class WhatsAppVerificationRoute {
	public const PATH = '/verificar-whatsapp/';

	public function __construct( private VerifyCustomer $verify, private WhatsAppIdentityStore $store ) {}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/** La misma comprobación al entregar el correo y al validar la confirmación. */
	public static function customer( #[\SensitiveParameter] string $email ): ?object {
		$user = get_user_by( 'email', $email );
		return $user && array( 'customer' ) === array_values( (array) $user->roles )
			&& ! user_can( $user, 'manage_options' ) && ! user_can( $user, 'edit_users' )
			&& ! user_can( $user, 'manage_woocommerce' ) ? $user : null;
	}

	public function serve(): void {
		$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security
		$target = wp_parse_url( home_url( self::PATH ), PHP_URL_PATH );
		if ( ! is_string( $path ) || ! is_string( $target ) || rtrim( $path, '/' ) !== rtrim( $target, '/' ) ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		$key = bin2hex( random_bytes( 16 ) );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-$key'; style-src 'nonce-$key'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
		$token = '';
		$nonce = '';
		$done = false;
		$preview = null;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security
			$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : ''; // phpcs:ignore WordPress.Security
			$preview = $this->store->preview( $token );
			$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : ''; // phpcs:ignore WordPress.Security
			if ( null !== $preview && 'yes' === ( $_POST['consent'] ?? '' ) && wp_verify_nonce( $nonce, 'bsc_chat_wa_verify_' . hash( 'sha256', $token ) ) ) { // phpcs:ignore WordPress.Security
				$user = self::customer( $preview['email'] );
				if ( $user ) {
					$done = $this->verify->confirm( $token, (int) $user->ID, (string) $user->user_email, true );
				}
			}
		}
		status_header( 200 );
		?>
		<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Verificar cuenta | BSC</title>
		<style nonce="<?php echo esc_attr( $key ); ?>">
		body{margin:0;color:#312d2f;font:1rem/1.55 system-ui,sans-serif;border-top:10px solid #f6bfcd}
		main{margin:10vh auto;padding:0 1.5rem;max-width:28rem}h1{font-size:1.65rem;line-height:1.25}
		b{letter-spacing:.17em}label{display:flex;gap:.75rem;align-items:flex-start;margin:1.5rem 0}
		input{min-width:1.2rem;height:1.2rem;accent-color:#382d32}button{font:inherit;font-weight:650;cursor:pointer;color:white;background:#322d30;padding:.72rem 1.5rem;border:0;border-radius:2rem}
		</style><body><main>
		<b>BSC</b>
		<h1>Vincular mi cuenta con WhatsApp</h1>
		<?php if ( $done ) : ?>
			<p>Tu cuenta quedó vinculada. Regresa a WhatsApp y escribe «continuar» para retomar tu selección.</p>
		<?php elseif ( null !== $preview && '' === $nonce ) : ?>
			<p>Vas a vincular tu cuenta a WhatsApp terminado en <?php echo esc_html( $preview['last'] ); ?>. Esto dará a esa conversación acceso a información de tu cuenta. Confirma solo si reconoces ese número y solicitaste el vínculo.</p>
			<form method="post" action="<?php echo esc_url( home_url( self::PATH ) ); ?>">
				<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'bsc_chat_wa_verify_' . hash( 'sha256', $token ) ) ); ?>">
				<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
				<label><input type="checkbox" name="consent" value="yes" required> Acepto vincular mi cuenta a ese WhatsApp</label>
				<button type="submit">Confirmar vínculo</button>
			</form>
		<?php else : ?>
			<p><?php echo '' !== $token ? 'No pudimos verificar el vínculo. Solicita ayuda por el chat.' : 'Abre el enlace recibido por correo para revisar el vínculo.'; ?></p>
			<form id="wa-preview" method="post" action="<?php echo esc_url( home_url( self::PATH ) ); ?>">
				<input name="token" id="wa-token" type="hidden">
			</form>
			<noscript>Activa JavaScript y abre de nuevo el enlace o pide ayuda a una asesora.</noscript>
			<script nonce="<?php echo esc_attr( $key ); ?>">
			const token = location.hash.slice(1);
			history.replaceState(null, '', location.pathname);
			if (/^[a-f0-9]{64}$/.test(token)) {
				document.getElementById('wa-token').value = token;
				document.getElementById('wa-preview').submit();
			}
			</script>
		<?php endif; ?>
		</main></body></html>
		<?php
		exit;
	}
}
