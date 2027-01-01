<?php
/** #316: estilos de foco y error solo en las páginas con formularios públicos. */
defined( 'ABSPATH' ) || exit;

function bsc_enqueue_forms_a11y_styles(): void {
	if ( ! is_front_page() && ! is_page_template( array( 'page-contact-us.php', 'page-bubble-creators.php' ) ) ) {
		return;
	}
	wp_enqueue_style(
		'bsc-forms-a11y',
		get_template_directory_uri() . '/css/forms-a11y.css',
		array( 'bsc-2-0-style' ),
		bsc_get_asset_version( 'css/forms-a11y.css' )
	);
}
add_action( 'wp_enqueue_scripts', 'bsc_enqueue_forms_a11y_styles', 20 );
