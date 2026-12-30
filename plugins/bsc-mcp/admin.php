<?php
/** Manage a single revocable fingerprint. No bearer secrets in WordPress.
 *
 * @package BSC
 */

namespace BSC\MCP;

defined( 'ABSPATH' ) || exit;

add_action(
	'admin_menu',
	static function (): void {
		add_management_page( 'BSC MCP', 'BSC MCP', 'manage_options', 'bsc-mcp', __NAMESPACE__ . '\\settings_page' );
	}
);

add_action(
	'admin_post_bsc_mcp_pair',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) || ! is_ssl() ) {
			wp_die( 'Se requiere un administrador conectado por HTTPS.', '', 403 );
		}
		check_admin_referer( 'bsc_mcp_pair' );
		if ( isset( $_POST['revoke'] ) ) {
			delete_option( OPTION );
		} else {
			$value = isset( $_POST['fingerprint'] ) && is_string( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '';
			if ( ! preg_match( '/^sha256:([a-f0-9]{64})$/D', $value, $matches ) ) {
				wp_die( 'La huella no es válida. Usa la línea completa que empieza por sha256.', '', 400 );
			}
			update_option( OPTION, $matches[1], false );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=bsc-mcp' ) );
		exit;
	}
);

/** Render the HTTPS-only pairing form in Tools. */
function settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$current = get_option( OPTION, '' );
	?>
	<div class="wrap">
		<h1>BSC MCP</h1>
		<p>Esta conexión permite consultar ventas, pedidos agrupados, productos, inventario y carritos. No permite cambiar la tienda ni leer datos personales de clientes.</p>
		<p>Servidor MCP <code><?php echo esc_html( rest_url( ROUTE . '/mcp' ) ); ?></code></p>
		<?php if ( ! is_ssl() ) : ?>
			<p>Abre el administrador por HTTPS para conectar o revocar el acceso.</p>
			</div>
			<?php return; ?>
		<?php endif; ?>
		<?php if ( $current ) : ?>
			<p><strong>Acceso habilitado.</strong> Huella registrada <code><?php echo esc_html( substr( $current, 0, 12 ) . '…' ); ?></code></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<?php wp_nonce_field( 'bsc_mcp_pair' ); ?>
				<input type="hidden" name="action" value="bsc_mcp_pair">
				<?php submit_button( 'Revocar acceso', 'secondary', 'revoke' ); ?>
			</form>
		<?php else : ?>
			<p><strong>Acceso desactivado.</strong></p>
		<?php endif; ?>
		<h2><?php echo $current ? 'Reemplazar la conexión' : 'Conectar Codex'; ?></h2>
		<p>Pega únicamente la huella pública generada en el equipo de confianza. Al guardar, la clave anterior pierde acceso.</p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<?php wp_nonce_field( 'bsc_mcp_pair' ); ?>
			<input type="hidden" name="action" value="bsc_mcp_pair">
			<label for="bsc-mcp-hash">Huella pública SHA-256</label><br>
			<input id="bsc-mcp-hash" name="fingerprint" class="large-text code" required autocomplete="off" pattern="sha256:[a-f0-9]{64}" maxlength="71" placeholder="sha256:…">
			<?php submit_button( 'Autorizar solo lectura' ); ?>
		</form>
	</div>
	<?php
}
