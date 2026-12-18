<?php
/**
 * Estructura de la bandeja BSC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="bsc-chat" data-mode="<?php echo esc_attr( $mode ); ?>" data-user="<?php echo esc_attr( (string) get_current_user_id() ); ?>" data-capabilities="<?php echo esc_attr( wp_json_encode( $capabilities ) ); ?>" data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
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
	<header class="bsc-chat__header">
		<button class="bsc-chat__menu-toggle" type="button" aria-label="Menú BSC" aria-expanded="false" data-menu-toggle><span aria-hidden="true">☰</span></button>
		<a class="bsc-chat__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver a WordPress">
			<svg viewBox="0 0 48 32" aria-hidden="true"><path d="M1 7 Q5 1 10 7 T19 7 T28 7 T37 7 T46 7 M1 16 Q5 10 10 16 T19 16 T28 16 T37 16 T46 16 M1 25 Q5 19 10 25 T19 25 T28 25 T37 25 T46 25"/></svg>
			<span>BSC</span>
		</a>
		<nav class="bsc-chat__nav" aria-label="BSC Conversaciones">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-chat-inbox' ) ); ?>" aria-current="page">Conversaciones</a>
			<?php foreach ( $destinations as $destination ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $destination['slug'] ) ); ?>"><?php echo esc_html( $destination['label'] ); ?></a>
			<?php endforeach; ?>
		</nav>
		<a class="bsc-chat__exit" href="<?php echo esc_url( $back_url ); ?>"><span aria-hidden="true">↖</span> WordPress</a>
	</header>
	<?php if ( 'simulation' === $mode ) : ?>
		<div class="bsc-chat__demo" data-demo-bar>Modo simulado · Sin conexión a canales externos <button type="button" data-demo-start>Abrir demostración</button></div>
	<?php endif; ?>
	<div class="bsc-chat__workspace" data-view="list">
		<section class="bsc-chat__list" aria-label="Lista de conversaciones">
			<div class="bsc-chat__list-head">
				<h1>Conversaciones</h1>
				<div class="bsc-chat__filters">
					<label><span class="bsc-chat__sr">Buscar conversación</span><input type="search" placeholder="Buscar conversación" data-search maxlength="128"></label>
					<label><span class="bsc-chat__sr">Canal</span><select data-channel><option value="">Canal</option><option value="whatsapp">WhatsApp</option><option value="instagram">Instagram</option></select></label>
				</div>
			</div>
			<div class="bsc-chat__rows" data-rows><p class="bsc-chat__empty">Cargando conversaciones…</p></div>
		</section>
		<section class="bsc-chat__thread" aria-label="Conversación" data-thread>
			<div class="bsc-chat__thread-head" data-thread-head><h2 tabindex="-1" data-thread-title>Selecciona una conversación</h2></div>
			<div class="bsc-chat__history" data-history></div>
			<div class="bsc-chat__composer" data-composer></div>
		</section>
		<aside class="bsc-chat__detail" aria-label="Detalle de la conversación" data-detail>
			<h2 tabindex="-1" data-detail-title>Detalle</h2>
			<div data-detail-body><p class="bsc-chat__empty">Selecciona una conversación para ver su contexto.</p></div>
		</aside>
	</div>
	<div class="bsc-chat__sr" role="status" aria-live="polite" data-status></div>
</div>
