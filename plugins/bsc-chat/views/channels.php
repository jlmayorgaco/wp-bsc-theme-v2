<?php
/**
 * Activación guiada de canales (ADM14).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. La pantalla solo lee: no envía mensajes, no llama a Meta y no muestra
 * secretos. Todo el contenido dinámico lo pinta channels.js con textContent; aquí solo hay estructura y rótulos fijos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-channels';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
?>
<section class="bsc-chat bsc-home bsc-channels" data-bsc-channels data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Activación de canales de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Activación de canales</h2>
		<p class="bsc-channels__hint">Sigue los pasos de cada canal hasta que todos estén cumplidos. La pantalla lee lo que el módulo ya guardó: no envía mensajes ni llama a Meta. Los secretos nunca se muestran: solo se dice si están y si tienen la forma correcta. Que Meta los acepte es una prueba externa que no se hace aquí.</p>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-channels__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
			</div>
		</div>
		<div class="bsc-channels__load" data-load role="status" aria-live="polite">
			<span data-load-text>Cargando los canales…</span>
			<button type="button" data-load-retry hidden>Reintentar</button>
		</div>
		<div data-main hidden>
			<div class="bsc-home__actions">
				<button type="button" data-refresh>Actualizar</button>
			</div>
			<p class="bsc-channels__degraded bsc-home__manual" data-degraded hidden>No se pudieron leer todos los registros locales. Los pasos que dependen de ellos aparecen como «Sin comprobar».</p>
			<p class="bsc-channels__empty" data-empty hidden>No hay canales para mostrar.</p>
			<ul class="bsc-channels__list" data-channels aria-label="Canales"></ul>
		</div>
	</main>
</section>
