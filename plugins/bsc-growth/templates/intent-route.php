<?php
/**
 * High-intent route template. Data comes from BSC_Growth_Intent_Routes::context().
 */
defined( 'ABSPATH' ) || exit;

$ctx = BSC_Growth_Intent_Routes::context( BSC_Growth_Intent_Routes::current_key() );

get_header();
?>
<main id="primary" class="site-main bsc-intent-route" data-bsc-route="<?php echo esc_attr( $ctx['key'] ); ?>">
	<header class="bsc-intent-route__hero">
		<h1><?php echo esc_html( $ctx['title'] ); ?></h1>
		<p><?php echo esc_html( $ctx['lead'] ); ?></p>
		<a class="bsc__button bsc-intent-route__advice" href="<?php echo esc_url( $ctx['whatsapp_url'] ); ?>" target="_blank" rel="noopener" data-bsc-route-link="advice">Pedir asesoría por WhatsApp</a>
	</header>

	<?php if ( ! empty( $ctx['kits'] ) ) : ?>
		<section class="bsc-intent-route__section" aria-labelledby="bsc-route-kits">
			<h2 id="bsc-route-kits"><?php echo esc_html( $ctx['kit_title'] ); ?></h2>
			<?php if ( $ctx['kit_max'] > 0 ) : ?>
				<p>Kits por menos de <?php echo wp_kses_post( BSC_Growth_Plugin::price_html( (float) $ctx['kit_max'] ) ); ?>, solo con productos disponibles.</p>
			<?php endif; ?>
			<div class="bsc-intent-route__kits">
				<?php foreach ( $ctx['kits'] as $kit ) : ?>
					<article class="bsc-intent-route__kit">
						<h3><?php echo esc_html( $kit['title'] ); ?></h3>
						<ul>
							<?php foreach ( $kit['items'] as $item ) : ?>
								<li><a href="<?php echo esc_url( $item['permalink'] ); ?>"><?php echo esc_html( $item['name'] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
						<p class="bsc-intent-route__price"><?php echo wp_kses_post( BSC_Growth_Plugin::price_html( (float) $kit['total'] ) ); ?></p>
						<button type="button" class="bsc__button" data-bsc-kit-add="<?php echo esc_attr( implode( ',', $kit['ids'] ) ); ?>">Agregar kit a la bolsa</button>
					</article>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endif; ?>

	<section class="bsc-intent-route__section" aria-labelledby="bsc-route-products">
		<h2 id="bsc-route-products">Disponibles hoy</h2>
		<?php if ( empty( $ctx['products'] ) ) : ?>
			<p>Por ahora no tenemos referencias disponibles aquí. Escríbenos y te ayudamos a encontrar otra opción.</p>
			<a class="bsc__button" href="<?php echo esc_url( $ctx['shop_url'] ); ?>">Ver la tienda</a>
		<?php else : ?>
			<ul class="bsc-intent-route__grid">
				<?php foreach ( $ctx['products'] as $item ) : ?>
					<li class="bsc-intent-route__card" data-bsc-list-item="<?php echo esc_attr( '' !== $item['sku'] ? $item['sku'] : (string) $item['id'] ); ?>">
						<a href="<?php echo esc_url( $item['permalink'] ); ?>">
							<?php if ( '' !== $item['image'] ) : ?>
								<img src="<?php echo esc_url( $item['image'] ); ?>" alt="<?php echo esc_attr( $item['name'] ); ?>" width="300" height="300" loading="lazy">
							<?php endif; ?>
							<h3><?php echo esc_html( $item['name'] ); ?></h3>
						</a>
						<?php if ( '' !== $item['brand'] ) : ?>
							<p class="bsc-intent-route__brand"><?php echo esc_html( $item['brand'] ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $item['format'] ) : ?>
							<p class="bsc-intent-route__format"><?php echo esc_html( $item['format'] ); ?></p>
						<?php endif; ?>
						<p class="bsc-intent-route__price"><?php echo wp_kses_post( $item['price_html'] ); ?></p>
						<?php if ( $item['simple'] ) : ?>
							<button
								type="button"
								class="bsc__button bsc__button--product-card bsc__button-add-to-cart"
								data-quantity="1"
								data-product_id="<?php echo esc_attr( (string) $item['id'] ); ?>"
								data-product_sku="<?php echo esc_attr( $item['sku'] ); ?>"
								data-product_name="<?php echo esc_attr( $item['name'] ); ?>"
								data-product_price="<?php echo esc_attr( wc_format_decimal( $item['price'], wc_get_price_decimals() ) ); ?>"
								data-product_brand="<?php echo esc_attr( $item['brand'] ); ?>"
								aria-label="<?php echo esc_attr( 'Agregar a la bolsa · ' . $item['name'] ); ?>"
							><span>Agregar a la bolsa</span></button>
						<?php else : ?>
							<?php if ( $item['partial'] ) : ?>
								<p class="bsc-intent-route__partial">Algunas presentaciones están agotadas. En la ficha eliges otra disponible.</p>
							<?php endif; ?>
							<a class="bsc__button bsc__button--product-card" href="<?php echo esc_url( $item['permalink'] ); ?>">Ver opciones</a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php
			if ( ! empty( $ctx['list'] ) ) {
				// Same list shape as the catalog: view_item_list, select_item and add_to_cart carry item_list_id = ruta_*.
				echo bsc_ga4_json_tag( 'bsc-ga4-page', array( 'event' => 'view_item_list', 'ecommerce' => $ctx['list'], 'key' => '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON escaped by bsc_ga4_json_tag.
			}
			?>
		<?php endif; ?>
	</section>

	<?php if ( ! empty( $ctx['sold_out'] ) ) : ?>
		<section class="bsc-intent-route__section" aria-labelledby="bsc-route-soldout">
			<h2 id="bsc-route-soldout">Agotados por ahora</h2>
			<?php if ( $ctx['notify'] ) : ?>
				<p>Puedes elegir otra opción de arriba o pedirnos aviso cuando vuelvan.</p>
			<?php else : ?>
				<p>Por ahora no tenemos aviso automático de reposición. Elige otra opción de arriba o pregúntanos por WhatsApp si va a volver.</p>
			<?php endif; ?>
			<ul class="bsc-intent-route__soldout">
				<?php foreach ( $ctx['sold_out'] as $item ) : ?>
					<li>
						<span><?php echo esc_html( $item['name'] ); ?></span>
						<?php if ( $ctx['notify'] ) : ?>
							<a href="<?php echo esc_url( BSC_Growth_Intent_Routes::notify_url( $item ) ); ?>" target="_blank" rel="noopener" data-bsc-route-link="notify">Avísame cuando vuelva</a>
						<?php else : ?>
							<a href="<?php echo esc_url( BSC_Growth_Intent_Routes::notify_url( $item ) ); ?>" target="_blank" rel="noopener" data-bsc-route-link="ask">Preguntar por WhatsApp</a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>

	<section class="bsc-intent-route__section" aria-labelledby="bsc-route-faq">
		<h2 id="bsc-route-faq">Preguntas frecuentes</h2>
		<?php foreach ( $ctx['faq'] as $row ) : ?>
			<details>
				<summary><?php echo esc_html( $row[0] ); ?></summary>
				<p><?php echo esc_html( $row[1] ); ?></p>
			</details>
		<?php endforeach; ?>
	</section>
</main>
<?php
get_footer();
