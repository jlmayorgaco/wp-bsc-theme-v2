<?php
/** Confirmación de alta voluntaria para una compra. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Infrastructure\Store\WooGuestProfile;

/** El enlace no modifica cuentas al abrirse. */
final readonly class GuestProfileRoute {
	public function __construct( private WooGuestProfile $profile ) {}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	public function serve(): void {
		$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security
		$target = wp_parse_url( home_url( WooGuestProfile::PATH ), PHP_URL_PATH );
		if ( ! is_string( $path ) || ! is_string( $target ) || rtrim( $path, '/' ) !== rtrim( $target, '/' ) ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		$key = bin2hex( random_bytes( 16 ) );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-$key'; style-src 'nonce-$key'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
		$posted = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ); // phpcs:ignore WordPress.Security
		$done = false;
		if ( $posted ) {
			$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : ''; // phpcs:ignore WordPress.Security
			$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : ''; // phpcs:ignore WordPress.Security
			if ( wp_verify_nonce( $nonce, 'bsc_chat_guest_profile' ) && 'yes' === ( $_POST['consent'] ?? '' ) ) { // phpcs:ignore WordPress.Security
				$done = $this->profile->confirm( $token, true );
			}
		}
		status_header( 200 );
		?>
		<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Perfil de compra | BSC</title>
		<style nonce="<?php echo esc_attr( $key ); ?>">
		body{margin:0;color:#312d2f;font:1rem/1.55 system-ui,sans-serif;border-top:10px solid #f6bfcd}
		main{margin:10vh auto;padding:0 1.5rem;max-width:28rem}h1{font-size:1.65rem;line-height:1.25}
		b{letter-spacing:.17em}label{display:flex;gap:.75rem;align-items:flex-start;margin:1.5rem 0}
		input{min-width:1.2rem;height:1.2rem;accent-color:#382d32}button{font:inherit;font-weight:650;cursor:pointer;color:white;background:#322d30;padding:.72rem 1.5rem;border:0;border-radius:2rem}
		</style><body><main>
		<b>BSC</b>
		<h1>Perfil de compra</h1>
		<?php if ( $done ) : ?>
			<p>Tu compra quedó asociada a tu perfil. Puedes acceder a tu cuenta desde la tienda y restablecer tu contraseña si lo necesitas.</p>
		<?php elseif ( $posted ) : ?>
			<p>No pudimos confirmar el vínculo. Solicita ayuda por el chat.</p>
		<?php else : ?>
			<p id="guest-info">Abre el enlace que recibiste por correo. Si ya venció, solicita ayuda por el chat.</p>
			<noscript>Activa JavaScript y abre de nuevo el enlace o pide ayuda a una asesora.</noscript>
			<form id="guest-form" method="post" hidden action="<?php echo esc_url( home_url( WooGuestProfile::PATH ) ); ?>">
				<p>Al confirmar, crearemos tu perfil si hace falta y asociaremos únicamente esta compra al correo que recibió el enlace. Tus preferencias comerciales se mantienen.</p>
				<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'bsc_chat_guest_profile' ) ); ?>">
				<input id="guest-token" type="hidden" name="token">
				<label><input type="checkbox" name="consent" value="yes" required> Acepto crear o usar mi perfil para esta compra</label>
				<button type="submit">Confirmar</button>
			</form>
			<script nonce="<?php echo esc_attr( $key ); ?>">
			const token = location.hash.slice(1);
			history.replaceState(null, '', location.pathname);
			if (/^[1-9][0-9]{0,14}\.[a-f0-9]{64}$/.test(token)) {
				document.getElementById('guest-token').value = token;
				document.getElementById('guest-info').hidden = true;
				document.getElementById('guest-form').hidden = false;
			}
			</script>
		<?php endif; ?>
		</main></body></html>
		<?php
		exit;
	}
}
