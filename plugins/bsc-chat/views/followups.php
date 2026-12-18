<?php
/**
 * Panel de seguimiento BSC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<section class="bsc-chat bsc-followups" data-bsc-followups data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-configure="<?php echo $can_configure ? '1' : '0'; ?>" aria-label="Seguimiento BSC">
	<header class="bsc-followups__bar">
		<a class="bsc-followups__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">
			<svg viewBox="0 0 48 32" aria-hidden="true"><path d="M1 7 Q5 1 10 7 T19 7 T28 7 T37 7 T46 7 M1 16 Q5 10 10 16 T19 16 T28 16 T37 16 T46 16 M1 25 Q5 19 10 25 T19 25 T28 25 T37 25 T46 25"/></svg>BSC
		</a>
		<nav aria-label="Administración BSC">
			<?php if ( ! empty( $inbox_url ) ) : ?>
				<a href="<?php echo esc_url( $inbox_url ); ?>">Conversaciones</a>
			<?php endif; ?>
			<?php if ( ! empty( $assistant_url ) ) : ?>
				<a href="<?php echo esc_url( $assistant_url ); ?>">Asistente</a>
			<?php endif; ?>
			<span aria-current="page">Seguimiento</span>
		</nav>
		<a href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php if ( 'simulation' === $mode ) : ?>
		<p class="bsc-followups__demo">Simulación · Los cambios se descartan al salir</p>
	<?php endif; ?>
	<main class="bsc-followups__inner">
		<header class="bsc-followups__heading">
			<h1>Seguimiento</h1>
			<?php if ( $can_configure ) : ?>
				<button type="button" class="bsc-followups__primary" data-rules>⚙ &nbsp; Reglas de envío</button>
			<?php endif; ?>
		</header>
		<nav class="bsc-followups__tabs" aria-label="Secciones de seguimiento">
			<button type="button" data-tab="all" aria-current="true">Actividad</button>
			<button type="button" data-tab="orders">Pedidos</button>
			<button type="button" data-tab="cart">Carritos</button>
			<button type="button" data-tab="permissions">Autorizaciones</button>
		</nav>
		<div class="bsc-followups__filters" data-filters>
			<h2>Mensajes de seguimiento</h2>
			<label>Canal <select data-channel aria-label="Canal"><option value="">Todos los canales</option><option value="whatsapp">WhatsApp</option><option value="instagram">Instagram</option></select></label>
			<label>Estado <select data-state aria-label="Estado"><option value="">Todos los estados</option><option value="scheduled">Programado</option><option value="held">Pausado</option><option value="blocked">Bloqueado</option><option value="sent">Enviado</option><option value="cancelled">Cancelado</option><option value="failed">Fallido</option><option value="uncertain">En conciliación</option></select></label>
		</div>
		<p data-status role="status" aria-live="polite">Cargando seguimiento…</p>
		<button type="button" data-retry hidden>Reintentar</button>
		<p data-permissions hidden>La consulta de autorizaciones requiere el registro de permisos. Aquí se muestran los bloqueos por falta de autorización.</p>
		<div class="bsc-followups__list" data-list></div>
		<button type="button" data-more hidden>Ver más</button>
	</main>
	<dialog class="bsc-followups__dialog" data-dialog aria-labelledby="bsc-followups-rules-title">
		<form data-form>
			<h2 id="bsc-followups-rules-title">Reglas de envío</h2>
			<p>Las promociones requieren autorización vigente y una nueva revisión antes del envío.</p>
			<label><input type="checkbox" data-enabled> Seguimiento de carrito habilitado</label>
			<label>Demora en minutos <input type="number" data-delay min="15" max="10080" required></label>
			<label>Plantilla aprobada <input type="text" data-template maxlength="128"></label>
			<p>Máximo de un seguimiento por carrito.</p>
			<p role="status" data-rule-status></p>
			<div class="bsc-followups__actions">
				<button type="button" data-close>Cerrar</button>
				<button type="submit" class="bsc-followups__primary" data-save>Guardar reglas</button>
			</div>
		</form>
	</dialog>
	<template data-channel-icon="whatsapp">
		<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7">
			<path d="M4.7 17.1a8.9 8.9 0 1 1 3 2.9L3 21.2Z"/>
			<path fill="currentColor" stroke="none" d="M9 7c.4 0 .6.2 1.3 2 .2.5-.5 1.2-1 1.7.8 1.6 2 2.6 3.9 3.4.6-.8 1-1.5 1.5-1.3l2 1c.6.3.3 1.7-.2 2.2-1 1.2-2.9.9-4.8-.2C9.5 14.7 7 12 7 9.5 7 8 8 7 9 7Z"/>
		</svg>
	</template>
	<template data-channel-icon="instagram">
		<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
			<rect x="4" y="4" width="16" height="16" rx="5"/><circle cx="12" cy="12" r="3.7"/><circle cx="17" cy="7.5" r="1" fill="currentColor" stroke="none"/>
		</svg>
	</template>
</section>
