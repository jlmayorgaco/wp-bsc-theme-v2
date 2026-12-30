<?php
/**
 * Short list of trust claims. The text comes from bsc_trust_items().
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'bsc_trust_items' ) ) {
	return;
}
$modifier = isset( $args['modifier'] ) ? sanitize_html_class( (string) $args['modifier'] ) : '';
?>
<ul class="bsc-trust-strip<?php echo '' !== $modifier ? ' bsc-trust-strip--' . esc_attr( $modifier ) : ''; ?>" aria-label="Compra con confianza">
	<?php foreach ( bsc_trust_items() as $key => $copy ) : ?>
		<li class="bsc-trust-strip__item bsc-trust-strip__item--<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $copy ); ?></li>
	<?php endforeach; ?>
</ul>
