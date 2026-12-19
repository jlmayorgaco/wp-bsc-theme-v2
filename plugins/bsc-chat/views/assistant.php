<?php
/**
 * Editor de instrucciones del asistente BSC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// El servidor ya guarda y devuelve la personalidad (IA25): la pantalla la envía y la conserva con el borrador.
$personality_store = true;
?>
<section class="bsc-chat bsc-assistant" data-bsc-assistant data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" aria-label="Asistente BSC" data-personality-store="<?php echo ! empty( $personality_store ) ? '1' : '0'; ?>">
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
				<button type="button" data-tab="personality">Personalidad</button>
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
					<section data-panel="personality" hidden>
						<h2>Personalidad y horario</h2>
						<p class="bsc-assistant__note" data-personality-note hidden>Tono, emojis y horario todavía no se guardan en el servidor. La vista previa funciona, pero el borrador solo conserva el resto de los campos.</p>
						<label class="bsc-assistant__field">Tono<select data-personality="tone" aria-label="Tono"><option value="formal">Formal</option><option value="close">Cercano</option><option value="fun">Divertido</option></select></label>
						<label class="bsc-assistant__field">Saludo<textarea data-field="greeting" maxlength="400" rows="3" required></textarea></label>
						<label class="bsc-assistant__field">Emojis<select data-personality="emoji" aria-label="Emojis"><option value="none">Ninguno</option><option value="moderate">Moderado</option><option value="frequent">Frecuente</option></select></label>
						<fieldset class="bsc-assistant__hours">
							<legend>Horario de atención (America/Bogotá)</legend>
							<div class="bsc-assistant__day" data-day="mon">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="mon">Lunes</label>
								<label>Abre<input type="time" data-day-from="mon" aria-label="Lunes abre"></label>
								<label>Cierra<input type="time" data-day-to="mon" aria-label="Lunes cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="tue">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="tue">Martes</label>
								<label>Abre<input type="time" data-day-from="tue" aria-label="Martes abre"></label>
								<label>Cierra<input type="time" data-day-to="tue" aria-label="Martes cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="wed">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="wed">Miércoles</label>
								<label>Abre<input type="time" data-day-from="wed" aria-label="Miércoles abre"></label>
								<label>Cierra<input type="time" data-day-to="wed" aria-label="Miércoles cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="thu">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="thu">Jueves</label>
								<label>Abre<input type="time" data-day-from="thu" aria-label="Jueves abre"></label>
								<label>Cierra<input type="time" data-day-to="thu" aria-label="Jueves cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="fri">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="fri">Viernes</label>
								<label>Abre<input type="time" data-day-from="fri" aria-label="Viernes abre"></label>
								<label>Cierra<input type="time" data-day-to="fri" aria-label="Viernes cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="sat">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="sat">Sábado</label>
								<label>Abre<input type="time" data-day-from="sat" aria-label="Sábado abre"></label>
								<label>Cierra<input type="time" data-day-to="sat" aria-label="Sábado cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<div class="bsc-assistant__day" data-day="sun">
								<label class="bsc-assistant__day-name"><input type="checkbox" data-day-open="sun">Domingo</label>
								<label>Abre<input type="time" data-day-from="sun" aria-label="Domingo abre"></label>
								<label>Cierra<input type="time" data-day-to="sun" aria-label="Domingo cierra"></label>
								<small data-day-note hidden>termina al día siguiente</small>
							</div>
							<p role="alert" data-hours-error hidden></p>
						</fieldset>
						<label class="bsc-assistant__field">Mensaje fuera de horario<textarea data-personality="after_hours" maxlength="400" rows="3" required></textarea></label>
						<div class="bsc-assistant__check">
							<h3>Comprobar el horario</h3>
							<p aria-live="polite" data-testid="hours-now" data-hours-now></p>
							<label>Comprobar día<select data-check-day aria-label="Comprobar día"><option value="mon">Lunes</option><option value="tue">Martes</option><option value="wed">Miércoles</option><option value="thu">Jueves</option><option value="fri">Viernes</option><option value="sat">Sábado</option><option value="sun">Domingo</option></select></label>
							<label>Comprobar hora<input type="time" data-check-time value="12:00"></label>
							<p aria-live="polite" data-testid="hours-result" data-hours-result></p>
						</div>
						<section class="bsc-assistant__channels-preview" aria-label="Vista previa por canal" data-channel-preview>
							<h3>Vista previa por canal</h3>
							<p data-preview-meta></p>
							<label class="bsc-assistant__field">Mensaje a mostrar<select data-preview-kind aria-label="Mensaje a mostrar"><option value="greeting">Saludo</option><option value="after_hours">Fuera de horario</option></select></label>
							<div class="bsc-assistant__previews">
								<article class="bsc-assistant__chan bsc-assistant__chan--whatsapp" aria-label="Vista previa en WhatsApp"><h4>WhatsApp</h4><p data-bubble></p></article>
								<article class="bsc-assistant__chan bsc-assistant__chan--instagram" aria-label="Vista previa en Instagram"><h4>Instagram</h4><p data-bubble></p></article>
								<article class="bsc-assistant__chan bsc-assistant__chan--web" aria-label="Vista previa en Chat web"><h4>Chat web</h4><p data-bubble></p></article>
							</div>
							<p class="bsc-assistant__note">Vista previa del borrador. La versión activa no cambia hasta publicar.</p>
						</section>
					</section>
					<section data-panel="sources" hidden>
						<h2>Fuentes y privacidad</h2>
						<p>El servidor verifica los productos, precios y disponibilidad en WooCommerce. Las instrucciones no cambian precios ni autorizan pagos.</p>
						<p>La simulación utiliza ejemplos sintéticos. No incluyas datos personales, claves ni conversaciones reales.</p>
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
