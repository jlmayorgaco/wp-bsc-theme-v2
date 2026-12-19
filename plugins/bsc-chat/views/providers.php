<?php
/**
 * Claves de proveedores (ADM20).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. La pantalla nunca recibe ni pinta una clave guardada: providers.js pide el
 * estado (existe, de dónde viene, cómo termina) y envía una clave solo cuando la persona la escribe. Todo el contenido
 * dinámico lo pinta providers.js con textContent; aquí solo hay estructura y rótulos fijos. Sin `manage_options` no se
 * monta nada: ni el nonce ni la dirección de la API salen al navegador.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-providers';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$allowed = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' )
	&& ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ( function_exists( 'is_super_admin' ) && is_super_admin() ) );
// Sin permiso, ni el nonce ni la dirección de la API salen al navegador, y el script no se monta.
$marker     = $allowed ? 'data-bsc-providers' : '';
$rest_attr  = $allowed ? $rest_url : '';
$nonce_attr = $allowed ? $nonce : '';
?>
<section class="bsc-chat bsc-home bsc-providers" <?php echo esc_attr( $marker ); ?> data-rest="<?php echo esc_url( $rest_attr ); ?>" data-nonce="<?php echo esc_attr( $nonce_attr ); ?>" aria-label="Claves de proveedores de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Proveedores</h2>
		<?php if ( ! $allowed ) : ?>
			<p class="bsc-home__status" role="status">Solo quien administra el sitio (en multisitio, la red) puede ver o cambiar las claves de los proveedores.</p>
		<?php else : ?>
			<p class="bsc-providers__hint">Las claves de DeepSeek, OpenAI, Anthropic, Gemini, transcripción de voz y Meta se guardan en un archivo privado del servidor, fuera de la carpeta pública. Cada instalación tiene el suyo: Local con claves desechables y producción con las reales. Esta pantalla nunca muestra una clave guardada: solo si existe y cómo termina. Guardar una clave no enciende nada: cada proveedor sigue apagado hasta su configuración y su prueba real.</p>
			<details class="bsc-providers__backup">
				<summary>Copias de seguridad y clave de cifrado</summary>
				<p>El archivo de claves está fuera de <code>wp-content</code>, así que UpdraftPlus no lo copia por omisión. No agregues la carpeta madre en «Más archivos»: arrastraría todo lo que haya junto a WordPress. Guarda las claves de los proveedores en tu gestor de contraseñas; si faltan, se vuelven a pegar aquí.</p>
				<p><strong>Guarda la clave de cifrado aparte</strong>, en un gestor de contraseñas y no junto a la copia de la base de datos. Sin ella, una restauración en otro servidor deja ilegibles los datos cifrados del chat. Esta pantalla nunca la muestra: al generarla, cópiala del archivo del servidor.</p>
				<p><strong>Si la clave no coincide con la de esta instalación.</strong> Restaura la original en <code>BSC_CHAT_ENCRYPTION_KEY</code>. Si el testigo está dañado y la clave presente es la correcta, borra la opción con <code>wp option delete bsc_chat_key_witness</code>: se vuelve a atar a la clave presente en el siguiente arranque. Si copiaste la base de producción a Local, el testigo llega con ella: usa la clave de producción o borra la opción. Con el testigo borrado, la clave presente pasa a ser la de la instalación, así que bórralo solo si estás seguro de que es la correcta.</p>
			</details>
			<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
			<div class="bsc-providers__notice bsc-home__manual" data-notice role="alert" hidden>
				<p data-notice-text></p>
				<div class="bsc-home__actions">
					<button type="button" data-notice-close>Cerrar aviso</button>
				</div>
			</div>
			<div class="bsc-providers__load" data-load role="status" aria-live="polite">
				<span data-load-text>Cargando los proveedores…</span>
				<button type="button" data-load-retry hidden>Reintentar</button>
			</div>
			<div data-main hidden>
				<div class="bsc-home__actions">
					<button type="button" data-refresh>Actualizar</button>
				</div>
				<section class="bsc-providers__file" data-file aria-labelledby="bsc-providers-file-title">
					<h3 id="bsc-providers-file-title">Archivo de claves del servidor</h3>
					<p data-file-state></p>
					<p class="bsc-providers__manual" data-file-manual hidden></p>
				</section>
				<ul class="bsc-providers__list" data-providers aria-label="Proveedores"></ul>
				<section class="bsc-providers__encryption" data-encryption aria-labelledby="bsc-providers-encryption-title">
					<h3 id="bsc-providers-encryption-title">Clave de cifrado del módulo</h3>
					<div data-encryption-body></div>
				</section>
			</div>
		<?php endif; ?>
	</main>
</section>
