<?php
/**
 * Account verification form.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<section aria-labelledby="bsc-chat-verify-title">
	<h1 id="bsc-chat-verify-title"><?php echo esc_html__( 'Vincular mi perfil', 'bsc-2-0' ); ?></h1>
	<?php if ( ! is_user_logged_in() ) : ?>
		<p><?php echo esc_html__( 'Inicia sesión en la cuenta del correo que recibió el enlace. Después vuelve a abrir el enlace.', 'bsc-2-0' ); ?></p>
		<a href="<?php echo esc_url( wp_login_url( home_url( '/verificar-chat/' ) ) ); ?>"><?php echo esc_html__( 'Iniciar sesión', 'bsc-2-0' ); ?></a>
	<?php else : ?>
		<p><?php echo esc_html__( 'Copia el código situado después de # en el enlace recibido por correo.', 'bsc-2-0' ); ?></p>
		<form method="post" action="<?php echo esc_url( home_url( '/verificar-chat/' ) ); ?>">
			<?php wp_nonce_field( 'bsc_chat_verify', 'nonce' ); ?>
			<label for="bsc-chat-token"><?php echo esc_html__( 'Código privado', 'bsc-2-0' ); ?></label>
			<input id="bsc-chat-token" name="token" type="password" autocomplete="off" pattern="[a-f0-9]{64}" required>
			<label><input type="checkbox" name="consent" value="yes" required> <?php echo esc_html__( 'Acepto vincular este perfil a mi cuenta', 'bsc-2-0' ); ?></label>
			<button type="submit"><?php echo esc_html__( 'Confirmar vínculo', 'bsc-2-0' ); ?></button>
		</form>
	<?php endif; ?>
</section>
