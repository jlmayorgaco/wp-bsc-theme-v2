<?php
/**
 * BSC order label preview and PDF rendering.
 * Bulk action: print_order_labels -> bsc_render_order_labels()
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-bsc-order-label-view-model.php';
require_once __DIR__ . '/class-bsc-order-label-layout.php';

add_action( 'admin_post_bsc_order_labels_pdf', 'bsc_handle_order_labels_pdf_request' );

/**
 * Render the standalone preview for a bulk selection.
 *
 * @param array $order_ids WooCommerce order IDs.
 */
function bsc_render_order_labels( array $order_ids ): void {
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered in includes/class-bsc-roles.php.
	if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_orders' ) ) {
		wp_die( esc_html__( 'Sin permisos.', 'bsc-2-0' ) );
	}

	$labels = array();
	foreach ( $order_ids as $id ) {
		$order = wc_get_order( absint( $id ) );
		if ( $order instanceof WC_Order ) {
			$labels[] = BSC_Order_Label_ViewModel::from_order( $order );
		}
	}

	if ( empty( $labels ) ) {
		wp_die( esc_html__( 'No se encontraron ordenes validas.', 'bsc-2-0' ) );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only print mode toggle.
	$autoprint        = isset( $_GET['autoprint'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['autoprint'] ) );
	$label_order_ids  = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
	$pdf_export_nonce = wp_create_nonce( 'bsc_order_labels_pdf' );
	$template         = get_template_directory() . '/admin/order-label-print.php';

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	header( 'Content-Type: text/html; charset=UTF-8' );

	if ( file_exists( $template ) ) {
		include $template;
	} else {
		echo '<p>Error: template no encontrado (' . esc_html( $template ) . ').</p>';
	}

	exit;
}

/** Verify the export request and rebuild labels from the selected orders. */
function bsc_handle_order_labels_pdf_request(): void {
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered in includes/class-bsc-roles.php.
	if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_orders' ) ) {
		wp_die( esc_html__( 'Sin permisos.', 'bsc-2-0' ) );
	}

	check_admin_referer( 'bsc_order_labels_pdf', 'bsc_order_labels_pdf_nonce' );

	$order_ids = array_values(
		array_filter(
			array_map( 'absint', (array) ( $_POST['order_ids'] ?? array() ) )
		)
	);

	if ( empty( $order_ids ) ) {
		wp_die( esc_html__( 'No se recibieron pedidos para exportar.', 'bsc-2-0' ) );
	}

	$labels = array();
	foreach ( $order_ids as $id ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order ) {
			$labels[] = BSC_Order_Label_ViewModel::from_order( $order );
		}
	}

	if ( empty( $labels ) ) {
		wp_die( esc_html__( 'No se encontraron pedidos validos para generar el PDF.', 'bsc-2-0' ) );
	}

	$width_mm  = max( 10, floatval( wp_unslash( $_POST['width_mm'] ?? BSC_Order_Label_Layout::WIDTH_MM ) ) );
	$height_mm = max( 10, floatval( wp_unslash( $_POST['height_mm'] ?? BSC_Order_Label_Layout::HEIGHT_MM ) ) );

	bsc_render_order_labels_pdf( $labels, $width_mm, $height_mm );
}

/**
 * Send the completed PDF to the browser.
 *
 * @param BSC_Order_Label_ViewModel[] $labels    Printable orders.
 * @param float                       $width_mm  Paper width in millimeters.
 * @param float                       $height_mm Paper height in millimeters.
 */
function bsc_render_order_labels_pdf( array $labels, float $width_mm, float $height_mm ): void {
	$pdf = bsc_build_order_labels_pdf( $labels, $width_mm, $height_mm );

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	header( 'Content-Type: application/pdf' );
	header( 'Content-Disposition: inline; filename="bsc-etiquetas-despacho.pdf"' );
	header( 'Cache-Control: private, max-age=0, must-revalidate' );
	header( 'Pragma: public' );

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw PDF binary stream.
	echo $pdf;
	exit;
}

/**
 * Assemble one page per order, sharing the artwork and embedded fonts.
 *
 * @param BSC_Order_Label_ViewModel[] $labels    Printable orders.
 * @param float                       $width_mm  Paper width in millimeters.
 * @param float                       $height_mm Paper height in millimeters.
 * @return string
 */
function bsc_build_order_labels_pdf( array $labels, float $width_mm, float $height_mm ): string {
	$page_width_pt  = round( $width_mm * 72 / 25.4, 3 );
	$page_height_pt = round( $height_mm * 72 / 25.4, 3 );

	// Embed the text-free Illustrator paths once, even for a bulk export.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local text-only vector resource.
	$artwork = file_get_contents( __DIR__ . '/order-label-artwork.txt' );
	$fonts   = BSC_Order_Label_Layout::fonts();
	if ( ! $artwork ) {
		wp_die( esc_html__( 'No se pudo cargar el diseño de las etiquetas.', 'bsc-2-0' ) );
	}

	$objects = array(
		1 => '<< /Type /Catalog /Pages 2 0 R >>',
		3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
		5 => sprintf(
			"<< /Type /XObject /Subtype /Form /BBox [0 0 %.3F %.3F] /Resources << >> /Length %d >>\nstream\n%s\nendstream",
			BSC_Order_Label_Layout::WIDTH_PT,
			BSC_Order_Label_Layout::HEIGHT_PT,
			strlen( $artwork ),
			$artwork
		),
	) + $fonts['F1']['objects'] + $fonts['F2']['objects'];

	$page_refs = array();
	$next_id   = max( array_keys( $objects ) ) + 1;

	foreach ( $labels as $vm ) {
		if ( ! $vm instanceof BSC_Order_Label_ViewModel ) {
			continue;
		}

		$page_id     = $next_id++;
		$content_id  = $next_id++;
		$page_refs[] = $page_id . ' 0 R';
		$stream      = bsc_build_order_label_pdf_stream( $vm, $page_width_pt, $page_height_pt );

		$objects[ $page_id ] = sprintf(
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.3F %.3F] /Resources << /Font << /F1 6 0 R /F2 9 0 R /BaseF1 3 0 R /BaseF2 4 0 R >> /XObject << /Artwork 5 0 R >> >> /Contents %d 0 R >>',
			$page_width_pt,
			$page_height_pt,
			$content_id
		);

		$objects[ $content_id ] = sprintf(
			"<< /Length %d >>\nstream\n%s\nendstream",
			strlen( $stream ),
			$stream
		);
	}

	$objects[2] = sprintf(
		'<< /Type /Pages /Count %d /Kids [ %s ] >>',
		count( $page_refs ),
		implode( ' ', $page_refs )
	);

	ksort( $objects );

	$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
	$offsets = array( 0 );

	foreach ( $objects as $id => $content ) {
		$offsets[ $id ] = strlen( $pdf );
		$pdf           .= $id . " 0 obj\n" . $content . "\nendobj\n";
	}

	$xref_offset = strlen( $pdf );
	$max_object  = max( array_keys( $objects ) );

	$pdf .= "xref\n0 " . ( $max_object + 1 ) . "\n";
	$pdf .= "0000000000 65535 f \n";

	for ( $i = 1; $i <= $max_object; $i++ ) {
		$offset = $offsets[ $i ] ?? 0;
		$pdf   .= sprintf( "%010d 00000 n \n", $offset );
	}

	$pdf .= "trailer\n";
	$pdf .= sprintf( "<< /Size %d /Root 1 0 R >>\n", $max_object + 1 );
	$pdf .= "startxref\n" . $xref_offset . "\n%%EOF";

	return $pdf;
}

/**
 * Scale and populate one PDF page.
 *
 * @param BSC_Order_Label_ViewModel $vm        Order details.
 * @param float                     $width_pt  Paper width in points.
 * @param float                     $height_pt Paper height in points.
 * @return string
 */
function bsc_build_order_label_pdf_stream( BSC_Order_Label_ViewModel $vm, float $width_pt, float $height_pt ): string {
	$fonts = BSC_Order_Label_Layout::fonts();

	// Match SVG's xMidYMid meet so a different paper size never stretches the artwork.
	$scale    = min( $width_pt / BSC_Order_Label_Layout::WIDTH_PT, $height_pt / BSC_Order_Label_Layout::HEIGHT_PT );
	$x        = ( $width_pt - BSC_Order_Label_Layout::WIDTH_PT * $scale ) / 2;
	$y        = ( $height_pt - BSC_Order_Label_Layout::HEIGHT_PT * $scale ) / 2;
	$commands = array(
		sprintf( 'q %.7F 0 0 %.7F %.4F %.4F cm /Artwork Do', $scale, $scale, $x, $y ),
		'BT 0.688 0.594 0.559 0.652 k',
	);

	foreach ( BSC_Order_Label_Layout::lines( $vm ) as $line ) {
		// Illustrator embeds only the letters used in the reference. Fall back per line.
		$font = $line['bold'] ? 'F2' : 'F1';
		if ( preg_match( '/[^' . preg_quote( $fonts[ $font ]['characters'], '/' ) . ']/u', $line['text'] ) ) {
			$font = 'Base' . $font;
		}
		if ( $line['notes'] ) {
			$commands[] = '0 0 0 1 k';
		}
		$text = bsc_label_pdf_escape_text( $line['text'] );
		if ( 'F2' === $font ) {
			// Illustrator's Helvetica Bold pair adjustments, in thousandths of an em.
			$text = strtr(
				$text,
				array(
					'A ' => 'A) 36.4 ( ',
					'AT' => 'A) 73.5 (T',
					'Av' => 'A) 18 (v',
					'TA' => 'T) 73.9 (A',
					'To' => 'T) 73.9 (o',
					'VA' => 'V) 73.8 (A',
					'Va' => 'V) 55 (a',
					'Vi' => 'V) 17.6 (i',
					'Ya' => 'Y) 92 (a',
					'r,' => 'r) 54.5 (,',
					'rd' => 'r) 18 (d',
					're' => 'r) 18 (e',
					'ro' => 'r) 18 (o',
				)
			);
		}
		$commands[] = sprintf(
			'/%s %.4F Tf %.5F Tc 1 0 0 1 %.4F %.4F Tm [(%s)] TJ',
			$font,
			$line['size'],
			$line['tracking'] * $line['size'],
			$line['x'],
			BSC_Order_Label_Layout::HEIGHT_PT - $line['y'],
			$text
		);
	}

	$commands[] = 'ET Q';
	return implode( "\n", $commands );
}

/**
 * Encode a PDF literal string using the WinAnsi font encoding.
 *
 * @param string $text Label text.
 * @return string
 */
function bsc_label_pdf_escape_text( string $text ): string {
	$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );

	if ( function_exists( 'iconv' ) ) {
		$converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text );
		if ( false !== $converted ) {
			$text = $converted;
		}
	} elseif ( function_exists( 'mb_convert_encoding' ) ) {
		$text = mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' );
	}

	return strtr(
		$text,
		array(
			'\\' => '\\\\',
			'('  => '\\(',
			')'  => '\\)',
		)
	);
}
