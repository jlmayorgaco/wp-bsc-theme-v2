<?php
/**
 * Autonomía por intención y canal (ADM02).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Todo el contenido dinámico lo pinta autonomy.js con
 * textContent; aquí solo hay estructura y rótulos fijos. Comparte marco, barra y diálogo con el inicio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-autonomy';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
?>
<section class="bsc-chat bsc-home bsc-autonomy" data-bsc-autonomy data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Autonomía del asistente de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Autonomía por intención y canal</h2>
		<p class="bsc-home__status" data-status role="status" aria-live="polite">Cargando la autonomía…</p>
		<button type="button" data-retry hidden>Reintentar</button>
		<p data-empty hidden>No hay intenciones configurables todavía.</p>
		<div class="bsc-autonomy__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-discard>Descartar mi cambio</button>
				<button type="button" class="bsc-autonomy__primary" data-notice-retry>Reintentar</button>
			</div>
		</div>
		<div class="bsc-home__grid bsc-autonomy__grid" data-content hidden>
			<section class="bsc-home__card bsc-home__card--wide" aria-labelledby="bsc-autonomy-matrix">
				<h3 id="bsc-autonomy-matrix">Nivel por intención y canal</h3>
				<p class="bsc-autonomy__hint">Elegir un nivel no lo aplica: pulsa «Aplicar». Bajar a sugerencia surte efecto desde el siguiente turno. Subir pide confirmación y muestra tres ejemplos recientes.</p>
				<ul class="bsc-autonomy__rows" data-matrix aria-label="Intenciones que pueden ser automáticas"></ul>
			</section>
			<section class="bsc-home__card" aria-labelledby="bsc-autonomy-rules">
				<h3 id="bsc-autonomy-rules">Cómo sube y baja un nivel</h3>
				<ul class="bsc-autonomy__list" data-rules></ul>
			</section>
			<section class="bsc-home__card" aria-labelledby="bsc-autonomy-never">
				<h3 id="bsc-autonomy-never">Nunca automáticas</h3>
				<p data-never>Nunca son automáticas las respuestas sobre salud, reclamos o dinero ni las que salen sin fuente: siempre responde una asesora. La pantalla no ofrece selector para ellas y el servidor rechaza subirlas.</p>
				<ul class="bsc-autonomy__list" data-locked-list aria-label="Intenciones que siempre atiende una asesora"></ul>
			</section>
			<section class="bsc-home__card bsc-home__card--wide" aria-labelledby="bsc-autonomy-history">
				<h3 id="bsc-autonomy-history">Historial de cambios</h3>
				<p data-history-empty hidden>Todavía no hay cambios de nivel.</p>
				<ol class="bsc-autonomy__history" data-history aria-label="Cambios de nivel, del más reciente al más antiguo"></ol>
			</section>
		</div>
	</main>
	<dialog class="bsc-home__dialog bsc-autonomy__dialog" data-dialog aria-labelledby="bsc-autonomy-dialog-title">
		<form method="dialog" data-form>
			<h2 id="bsc-autonomy-dialog-title" data-dialog-title>Subir nivel</h2>
			<p data-dialog-intro>Desde el siguiente turno el asistente responderá esta intención sin una asesora. Revisa tres respuestas recientes que una asesora aceptó.</p>
			<ol class="bsc-autonomy__examples" data-examples aria-label="Ejemplos recientes"></ol>
			<p class="bsc-autonomy__hint" data-examples-status role="status" aria-live="polite"></p>
			<p class="bsc-autonomy__error" data-examples-error role="alert" hidden>No se pudieron cargar los ejemplos. No se puede confirmar sin verlos.</p>
			<div class="bsc-home__actions">
				<button type="button" data-examples-retry hidden>Reintentar ejemplos</button>
				<button type="button" data-cancel>Cancelar</button>
				<button type="submit" class="bsc-autonomy__primary" data-confirm disabled>Confirmar y subir</button>
			</div>
		</form>
	</dialog>
</section>
