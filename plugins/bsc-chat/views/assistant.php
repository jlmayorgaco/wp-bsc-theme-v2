<?php
/**
 * Editor de instrucciones del asistente BSC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<section class="bsc-chat bsc-assistant" data-bsc-assistant data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" aria-label="Asistente BSC">
	<header class="bsc-assistant__bar">
		<a href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador" class="bsc-assistant__brand">
			<svg viewBox="0 0 48 32" aria-hidden="true"><path d="M1 7 Q5 1 10 7 T19 7 T28 7 T37 7 T46 7 M1 16 Q5 10 10 16 T19 16 T28 16 T37 16 T46 16 M1 25 Q5 19 10 25 T19 25 T28 25 T37 25 T46 25"/></svg>BSC
		</a>
		<nav aria-label="Administración BSC">
			<?php if ( ! empty( $inbox_url ) ) : ?>
				<a href="<?php echo esc_url( $inbox_url ); ?>">Conversaciones</a>
			<?php endif; ?>
			<span aria-current="page">Asistente</span>
			<?php if ( ! empty( $followups_url ) ) : ?>
				<a href="<?php echo esc_url( $followups_url ); ?>">Seguimiento</a>
			<?php endif; ?>
		</nav>
		<a href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php if ( 'simulation' === $mode ) : ?>
		<div class="bsc-assistant__demo">Simulación · Los cambios se descartan al salir</div>
	<?php endif; ?>
	<div class="bsc-assistant__inner">
		<header class="bsc-assistant__heading">
			<h1>Asistente BSC</h1>
			<button type="button" class="bsc-assistant__primary" data-save disabled>Guardar borrador</button>
		</header>
		<p role="status" aria-live="polite" data-status>Cargando configuración…</p>
		<div data-editor hidden>
			<nav class="bsc-assistant__tabs" aria-label="Secciones del asistente">
				<button type="button" data-tab="instructions" aria-current="true">Instrucciones</button>
				<button type="button" data-tab="sources">Fuentes</button>
				<button type="button" data-tab="handoff">Atención humana</button>
				<button type="button" data-tab="channels">Canales</button>
				<button type="button" data-tab="versions">Versiones</button>
			</nav>
			<button type="button" class="bsc-assistant__mobile" data-show-preview>Ver prueba y publicación</button>
			<div class="bsc-assistant__layout" data-pane="editor">
				<div class="bsc-assistant__fields">
					<section data-panel="instructions">
						<h2>Cómo responder</h2>
						<label class="bsc-assistant__field">Instrucciones de venta<textarea data-field="instructions" maxlength="4000" rows="5" required></textarea></label>
						<h3>Consultas que puede resolver</h3>
						<div data-topics></div>
						<p class="bsc-assistant__note"><svg viewBox="0 0 20 20" aria-hidden="true" width="16" height="16"><rect x="4" y="8" width="12" height="9" rx="2"/><path d="M7 8V6a3 3 0 0 1 6 0v2M10 11v3"/></svg> El acceso a pedidos y pagos está protegido por el sistema.</p>
					</section>
					<section data-panel="sources" hidden>
						<h2>Fuentes y privacidad</h2>
						<p>El servidor verifica los productos, precios y disponibilidad en WooCommerce. Las instrucciones no cambian precios ni autorizan pagos.</p>
						<p>La simulación utiliza ejemplos sintéticos. No incluyas datos personales, claves ni conversaciones reales.</p>
						<label class="bsc-assistant__field">Saludo<textarea data-field="greeting" maxlength="400" rows="3" required></textarea></label>
					</section>
					<section data-panel="handoff" hidden>
						<h2>Atención humana</h2>
						<label class="bsc-assistant__field">Mensaje de traspaso<textarea data-field="handoff" maxlength="400" rows="4" required></textarea></label>
						<label class="bsc-assistant__field">Modo<select data-field="mode"><option value="manual">Manual</option><option value="suggest">Sugerencias</option><option value="auto">Automático</option></select></label>
					</section>
					<section data-panel="channels" hidden>
						<h2>Canales</h2>
						<p>Selecciona los canales habilitados para este ámbito.</p>
						<label><input type="checkbox" data-channel value="whatsapp"> WhatsApp</label>
						<label><input type="checkbox" data-channel value="instagram"> Instagram</label>
						<p data-limit></p>
					</section>
					<section data-panel="versions" hidden>
						<h2>Versiones</h2>
						<p>Compara una versión o recupera su texto como borrador nuevo.</p>
						<div data-versions></div>
						<button type="button" data-more hidden>Ver versiones anteriores</button>
						<div data-comparison hidden><h3>Comparación con la versión activa</h3><pre data-diff></pre></div>
					</section>
				</div>
				<aside class="bsc-assistant__preview" aria-label="Probar respuesta">
					<button type="button" class="bsc-assistant__mobile" data-show-editor>Volver al editor</button>
					<h2 tabindex="-1" data-preview-title>Probar respuesta</h2>
					<p>Simulación sin envío a clientes</p>
					<div class="bsc-assistant__sample" data-sample aria-live="polite"><p>¿Cuánto da 2 + 2?</p><p>Puedo ayudarte con productos, rutinas y pedidos de BSC. ¿Qué te gustaría consultar?</p></div>
					<form data-test>
						<label class="bsc-assistant__field">Mensaje de prueba<input data-text maxlength="2000" required placeholder="Escribe como cliente"></label>
						<label class="bsc-assistant__field">Canal de prueba<select data-test-channel><option value="whatsapp">WhatsApp</option><option value="instagram">Instagram</option></select></label>
						<button type="submit">Probar</button>
					</form>
					<div class="bsc-assistant__examples" aria-label="Ejemplos de prueba">
						<button type="button" data-example="¿Cuánto da 2 + 2?">Fuera de tema</button>
						<button type="button" data-example="Me parece muy caro">Objeción</button>
						<button type="button" data-example="Quiero hablar con una persona">Pedir ayuda humana</button>
					</div>
					<p data-reason>Ejemplo de respuesta a una pregunta fuera de tema.</p>
					<p data-hint hidden>Guarda los cambios antes de probarlos.</p>
					<button type="button" data-publish disabled>Publicar borrador</button>
				</aside>
			</div>
		</div>
		<button type="button" data-retry hidden>Reintentar</button>
		<div data-conflict hidden>
			<p>La versión activa cambió. Tu texto sigue aquí. Compara antes de guardar un nuevo borrador.</p>
			<button type="button" data-reconcile>Actualizar y comparar</button>
		</div>
	</div>
</section>
