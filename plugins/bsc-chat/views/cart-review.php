<?php
/**
 * Revisión pública del enlace de compra. Sin scripts externos ni estilos en línea.
 *
 * Variables: $result (Redemption), $token, $challenge, $page_url, $checkout_url.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Domain\Sales\Redemption;

defined( 'ABSPATH' ) || exit;

/**
 * Formatea pesos a partir de la unidad menor.
 *
 * @param int $cents Importe en unidad menor.
 */
$bsc_chat_money  = static fn( int $cents ): string => '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
$bsc_chat_status = $result->status;
$bsc_chat_review = in_array( $bsc_chat_status, array( Redemption::REVIEW, Redemption::CHOOSE, Redemption::BLOCKED ), true );
?>
<main class="bsc-cart-review" aria-labelledby="bsc-cart-review-title">
	<h1 id="bsc-cart-review-title"><?php echo esc_html__( 'Tu selección de BSC', 'bsc-2-0' ); ?></h1>
	<?php if ( Redemption::UNAVAILABLE === $bsc_chat_status ) : ?>
		<p role="alert"><?php echo esc_html__( 'Este enlace ya no está disponible. Pide uno nuevo a tu asesora.', 'bsc-2-0' ); ?></p>
	<?php elseif ( Redemption::KEPT === $bsc_chat_status ) : ?>
		<p role="status"><?php echo esc_html__( 'Dejamos tu carrito como estaba. El enlace sigue disponible mientras no venza.', 'bsc-2-0' ); ?></p>
	<?php elseif ( Redemption::APPLIED === $bsc_chat_status ) : ?>
		<p role="status"><?php echo esc_html__( 'Tu selección ya está en tu carrito.', 'bsc-2-0' ); ?></p>
		<?php if ( ! empty( $coupon_failed ) ) : ?>
			<p class="bsc-cart-review__notice" role="alert"><?php echo esc_html__( 'No pudimos aplicar el cupón. Revisa tus descuentos y el total antes de pagar. Puedes intentar otro código en el pago.', 'bsc-2-0' ); ?></p>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( $checkout_url ); ?>"><?php echo esc_html__( 'Ir al pago', 'bsc-2-0' ); ?></a></p>
	<?php elseif ( Redemption::BUSY === $bsc_chat_status ) : ?>
		<p role="status"><?php echo esc_html__( 'Estamos aplicando tu selección. Recarga en unos segundos.', 'bsc-2-0' ); ?></p>
	<?php elseif ( Redemption::FAILED === $bsc_chat_status ) : ?>
		<p role="alert"><?php echo esc_html__( 'No pudimos agregar tu selección. Tu carrito no cambió. Intenta de nuevo.', 'bsc-2-0' ); ?></p>
	<?php endif; ?>

	<?php if ( $bsc_chat_review || Redemption::KEPT === $bsc_chat_status || Redemption::FAILED === $bsc_chat_status ) : ?>
		<?php if ( $result->changed() ) : ?>
			<p class="bsc-cart-review__notice" role="alert"><?php echo esc_html__( 'Algo cambió desde que tu asesora preparó la oferta. Revisa y acepta para continuar.', 'bsc-2-0' ); ?></p>
		<?php endif; ?>
		<table class="bsc-cart-review__lines">
			<caption><?php echo esc_html__( 'Productos de tu asesora', 'bsc-2-0' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php echo esc_html__( 'Producto', 'bsc-2-0' ); ?></th>
					<th scope="col"><?php echo esc_html__( 'Cantidad', 'bsc-2-0' ); ?></th>
					<th scope="col"><?php echo esc_html__( 'Precio', 'bsc-2-0' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $result->lines as $line ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $line['label'] ); ?></th>
					<td><?php echo esc_html( (string) $line['quantity'] ); ?></td>
					<td>
						<?php if ( ! $line['available'] ) : ?>
							<?php echo esc_html__( 'No disponible', 'bsc-2-0' ); ?>
						<?php elseif ( $line['changed'] ) : ?>
							<del><?php echo esc_html( $bsc_chat_money( $line['quoted_cents'] ) ); ?></del>
							<strong><?php echo esc_html( $bsc_chat_money( $line['current_cents'] ) ); ?></strong>
						<?php else : ?>
							<?php echo esc_html( $bsc_chat_money( $line['current_cents'] ) ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><?php echo esc_html__( 'En el siguiente paso, revisa tu nombre, teléfono, ciudad y dirección de entrega. Verás el envío, los impuestos y los descuentos antes de pagar.', 'bsc-2-0' ); ?></p>
		<?php if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) : ?>
			<p><?php echo esc_html__( 'Estás usando tu cuenta de BSC. Confirma que la dirección de entrega esté actualizada.', 'bsc-2-0' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( Redemption::BLOCKED === $bsc_chat_status ) : ?>
		<p role="alert"><?php echo esc_html__( 'Alguno de los productos ya no está disponible en esa cantidad. Escríbele a tu asesora.', 'bsc-2-0' ); ?></p>
	<?php elseif ( Redemption::REVIEW === $bsc_chat_status || Redemption::CHOOSE === $bsc_chat_status ) : ?>
		<form method="post" action="<?php echo esc_url( $page_url ); ?>" class="bsc-cart-review__form">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
			<input type="hidden" name="csrf" value="<?php echo esc_attr( $challenge ); ?>">
			<input type="hidden" name="seen" value="<?php echo esc_attr( $result->fingerprint ); ?>">
			<?php if ( ! empty( $coupon_enabled ) ) : ?>
				<label for="bsc-review-coupon"><?php echo esc_html__( 'Cupón de descuento (opcional)', 'bsc-2-0' ); ?></label>
				<input id="bsc-review-coupon" name="coupon" type="text" maxlength="64" autocapitalize="off" autocomplete="off">
			<?php endif; ?>
			<?php if ( array() !== $result->existing ) : ?>
				<fieldset>
					<legend><?php echo esc_html__( 'Ya tienes productos en tu carrito', 'bsc-2-0' ); ?></legend>
					<ul>
					<?php foreach ( $result->existing as $item ) : ?>
						<li><?php echo esc_html( $item['label'] . ' x ' . $item['quantity'] ); ?></li>
					<?php endforeach; ?>
					</ul>
					<label><input type="radio" name="mode" value="merge" required> <?php echo esc_html__( 'Combinar con mi carrito', 'bsc-2-0' ); ?></label>
					<label><input type="radio" name="mode" value="keep" required> <?php echo esc_html__( 'Conservar mi carrito y no agregar nada', 'bsc-2-0' ); ?></label>
				</fieldset>
			<?php endif; ?>
			<button type="submit"><?php echo esc_html( $result->changed() ? __( 'Acepto los cambios y agrego', 'bsc-2-0' ) : __( 'Agregar a mi carrito', 'bsc-2-0' ) ); ?></button>
		</form>
	<?php endif; ?>
</main>
