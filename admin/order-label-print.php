<?php
/**
 * BSC Order Label print template.
 * Receives: $labels, $autoprint, $label_order_ids, $pdf_export_nonce
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

$default_width_mm  = BSC_Order_Label_Layout::WIDTH_MM;
$default_height_mm = BSC_Order_Label_Layout::HEIGHT_MM;
$artwork_url       = add_query_arg(
	'ver',
	(string) filemtime( __DIR__ . '/../images/bsc-order-label.svg' ),
	get_template_directory_uri() . '/images/bsc-order-label.svg'
);

$label_print_css_path = get_template_directory() . '/admin-order-label-print.css';
$label_print_js_path  = get_template_directory() . '/js/admin/bsc-order-label-print.js';
$label_print_css_url  = trailingslashit( get_template_directory_uri() ) . 'admin-order-label-print.css';
$label_print_js_url   = trailingslashit( get_template_directory_uri() ) . 'js/admin/bsc-order-label-print.js';
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Etiquetas de despacho - BSC</title>
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone print document without wp_head(). ?>
	<link rel="stylesheet" href="<?php echo esc_url( add_query_arg( 'ver', file_exists( $label_print_css_path ) ? (string) filemtime( $label_print_css_path ) : '1', $label_print_css_url ) ); ?>">
	<style id="bsc-label-dynamic-size"></style>
</head>
<body
	class="bsc-order-label-print"
	data-default-width-mm="<?php echo esc_attr( $default_width_mm ); ?>"
	data-default-height-mm="<?php echo esc_attr( $default_height_mm ); ?>"
	data-autoprint="<?php echo esc_attr( $autoprint ? '1' : '0' ); ?>">

	<div class="bsc-labels-toolbar">
		<button class="bsc-labels-toolbar__btn bsc-labels-toolbar__btn--primary" type="button"
				data-bsc-label-action="download-pdf">Descargar PDF exacto</button>
		<button class="bsc-labels-toolbar__btn" type="button"
				data-bsc-label-action="print">Imprimir navegador</button>
		<button class="bsc-labels-toolbar__btn" type="button"
				data-bsc-label-action="close-window">Volver</button>

		<div class="bsc-labels-toolbar__size-controls">
			<label for="bsc-label-width-mm">
				Ancho (mm)
				<input id="bsc-label-width-mm" type="number" min="10" step="0.5" value="<?php echo esc_attr( $default_width_mm ); ?>">
			</label>
			<label for="bsc-label-height-mm">
				Alto (mm)
				<input id="bsc-label-height-mm" type="number" min="10" step="0.5" value="<?php echo esc_attr( $default_height_mm ); ?>">
			</label>
			<button class="bsc-labels-toolbar__btn" type="button"
					data-bsc-label-action="reset-size">Restablecer medida</button>
		</div>
		<p>Para conservar las medidas, imprime el PDF a tamaño real (100 %). Si imprimes desde el navegador, desactiva los márgenes, encabezados y pies de página.</p>
	</div>

	<form id="bsc-label-pdf-export-form"
		method="post"
		action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
		target="_blank"
		class="bsc-labels-toolbar__pdf-form">
		<input type="hidden" name="action" value="bsc_order_labels_pdf">
		<input type="hidden" name="bsc_order_labels_pdf_nonce" value="<?php echo esc_attr( $pdf_export_nonce ); ?>">
		<input type="hidden" id="bsc-label-pdf-width" name="width_mm" value="<?php echo esc_attr( $default_width_mm ); ?>">
		<input type="hidden" id="bsc-label-pdf-height" name="height_mm" value="<?php echo esc_attr( $default_height_mm ); ?>">
		<?php foreach ( $label_order_ids as $label_order_id ) : ?>
			<input type="hidden" name="order_ids[]" value="<?php echo esc_attr( $label_order_id ); ?>">
		<?php endforeach; ?>
	</form>

	<?php foreach ( $labels as $vm ) : ?>
		<article class="bsc-print-label" aria-label="Etiqueta pedido #<?php echo esc_attr( $vm->order_number ); ?>">
			<svg xmlns="http://www.w3.org/2000/svg"
				viewBox="0 0 <?php echo esc_attr( BSC_Order_Label_Layout::WIDTH_PT ); ?> <?php echo esc_attr( BSC_Order_Label_Layout::HEIGHT_PT ); ?>">
				<title>Delicado. NO poner peso encima :) · 100% Original · K-beauty lover · Glow gang · BSC Skin Care First</title>
				<image href="<?php echo esc_url( $artwork_url ); ?>" width="100%" height="100%"/>
				<?php foreach ( BSC_Order_Label_Layout::lines( $vm ) as $line ) : ?>
					<text x="<?php echo esc_attr( $line['x'] ); ?>" y="<?php echo esc_attr( $line['y'] ); ?>"
						font-size="<?php echo esc_attr( $line['size'] ); ?>"
						font-weight="<?php echo $line['bold'] ? '700' : '400'; ?>"
						letter-spacing="<?php echo esc_attr( $line['tracking'] ); ?>em"
						fill="<?php echo $line['notes'] ? '#231f20' : '#28292b'; ?>"><?php echo esc_html( $line['text'] ); ?></text>
				<?php endforeach; ?>
			</svg>
		</article>
	<?php endforeach; ?>

	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Standalone print document without wp_footer(). ?>
	<script src="<?php echo esc_url( add_query_arg( 'ver', file_exists( $label_print_js_path ) ? (string) filemtime( $label_print_js_path ) : '1', $label_print_js_url ) ); ?>" defer></script>

</body>
</html>
