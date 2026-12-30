<?php
/**
 * Nequi payment controls within the existing checkout form.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="bsc-nequi" hidden data-state="idle" data-cents="<?php echo (int) $cents; ?>" data-endpoint="<?php echo esc_url( WC_AJAX::get_endpoint( 'bsc_nequi_terms' ) ); ?>">
	<div id="bsc-nequi-details" hidden>
		<div data-masked>
			<div>Celular de Nequi<strong dir="ltr"></strong></div>
			<button type="button" data-change>Cambiar</button>
		</div>
		<div data-edit hidden>
			<label for="bsc-nequi-mobile">Celular de Nequi</label>
			<div><span>+57</span><input id="bsc-nequi-mobile" type="tel" inputmode="tel" maxlength="20" placeholder="300 123 4567" autocomplete="off" aria-describedby="bsc-nequi-hint bsc-nequi-error"></div>
			<small id="bsc-nequi-hint">Este cambio solo aplica al pago.</small>
		</div>
		<div data-consent>
			<label><input type="checkbox" data-terms autocomplete="off"><span>Acepto los <a target="_blank" rel="noopener noreferrer">términos y condiciones de Wompi</a>.</span></label>
			<label><input type="checkbox" data-privacy autocomplete="off"><span>Autorizo el <a target="_blank" rel="noopener noreferrer">tratamiento de mis datos por Wompi</a>.</span></label>
		</div>
	</div>
	<p id="bsc-nequi-error" role="alert" hidden></p>
	<button type="button" class="bsc-nequi-button" data-nequi-open aria-controls="bsc-nequi-details" aria-expanded="false">
		<svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
			<rect x="5.5" y="2" width="13" height="20" rx="3"/><path d="M10 18.5h4M9 10l2 2 4-4"/>
		</svg>
		<span><span data-label>Pagar con Nequi</span><span data-sub hidden></span></span>
	</button>
	<p data-message role="status" aria-live="polite"></p>
	<button type="button" data-close hidden>Cancelar</button>
	<a data-receipt hidden>Consultar estado del pedido</a>
</div>
