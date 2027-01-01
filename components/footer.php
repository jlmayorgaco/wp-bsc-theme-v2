<?php
$home_url             = esc_url( home_url( '/' ) );
$shop_url             = esc_url( wc_get_page_permalink( 'shop' ) );
$orders_url           = esc_url( wc_get_account_endpoint_url( 'orders' ) );
$bubble_points_url    = esc_url( home_url( '/mi-cuenta/bubble-points/' ) );
$bubble_creators_url  = esc_url( home_url( '/bubble-creators/' ) );
$skin_quiz_url        = esc_url( home_url( '/skin-quiz/' ) );
$shipping_returns_url = esc_url( home_url( '/shipping-returns/' ) );
$faq_url              = esc_url( home_url( '/faq/' ) );
$contact_url          = esc_url( home_url( '/contact-us/' ) );
$privacy_url          = esc_url( get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/privacy/' ) );
$cookies_url          = esc_url( home_url( '/cookies/' ) );
$available_url        = add_query_arg( 'filter_disponibles', 'todos', wc_get_page_permalink( 'shop' ) );
$cart_items_count     = WC()->cart ? WC()->cart->get_cart_contents_count() : 0;
$checkout_aria_label  = sprintf(
	_n( 'Ir a pagar con %d producto', 'Ir a pagar con %d productos', $cart_items_count, 'bsc-2-0' ),
	$cart_items_count
);
?><footer class="bsc footer">
	<div class="footer__container">
	<?php if ( function_exists( 'bsc_fpo_render_inline' ) ) { bsc_fpo_render_inline(); } ?>
	<div class="footer__links-section">
		<div class="footer__column">
		<h2 class="footer__heading"><a href="<?php echo esc_url( $home_url ); ?>">Bubbles Skin Care</a></h2>
		<div class="footer__divider footer__divider--short"></div>
		<ul class="footer__list">
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $shipping_returns_url ); ?>" class="footer__link"
				>Envíos y devoluciones</a
			>
			</li>
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $faq_url ); ?>" class="footer__link">Preguntas frecuentes</a>
			</li>
			<?php $story = get_page_by_path( 'product-category' ); ?>
			<?php if ( $story && 'publish' === $story->post_status && ! $story->post_password ) : ?>
				<li class="footer__list-item"><a class="footer__link" href="<?php echo esc_url( get_permalink( $story ) ); ?>">La historia de Bubbles</a></li>
			<?php endif; ?>
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $contact_url ); ?>" class="footer__link">Contacto y showroom en Bogotá</a>
			<a href="<?php echo esc_url( $contact_url . '#bsc-contact-form' ); ?>" class="footer__link">Peticiones, quejas, reclamos y seguimiento</a>
			<a href="https://www.sic.gov.co/" class="footer__link">Superintendencia de Industria y Comercio (SIC)</a>
			</li>
		</ul>
		</div>
		<div class="footer__column">
		<h2 class="footer__heading"><a href="<?php echo esc_url( $shop_url ); ?>">K-Beauty</a></h2>
		<div class="footer__divider footer__divider--short"></div>
		<ul class="footer__list">
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $available_url ); ?>" class="footer__link">Productos disponibles</a>
			</li>
			<li class="footer__list-item">
			<a
				href="<?php echo esc_url( bsc_get_whatsapp_url( 'encargo' ) ); ?>"
				target="_blank"
				rel="noopener noreferrer"
				class="footer__link"
			>
				Encargos
			</a>
			</li>
		</ul>
		</div>
		<div class="footer__column">
		<h2 class="footer__heading"><a href="<?php echo esc_url( $orders_url ); ?>">Mi cuenta</a></h2>
		<div class="footer__divider footer__divider--short"></div>
		<ul class="footer__list">
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $bubble_points_url ); ?>" class="footer__link"
				>Mis puntos</a
			>
			</li>
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $orders_url ); ?>" class="footer__link">Pedidos</a>
			</li>
		</ul>
		</div>
		<div class="footer__column">
		<h2 class="footer__heading">Programas</h2>
		<div class="footer__divider footer__divider--short"></div>
		<ul class="footer__list">
			<li class="footer__list-item"><a href="<?php echo esc_url( bsc_workshops_public_url() ); ?>" class="footer__link">Talleres coreanos</a></li>
			<?php if ( function_exists( 'wc_get_page_permalink' ) && wc_get_page_permalink( 'shop' ) ) : ?>
				<li class="footer__list-item"><a href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) . '#explorar-catalogo' ); ?>" class="footer__link">Marcas y categorías</a></li>
			<?php endif; ?>
			<?php foreach ( array( 'blog' => 'Blog de skincare', 'asesoria-skincare' => 'Asesoría online' ) as $slug => $label ) : ?>
				<?php if ( bsc_guide_url( $slug ) ) : ?>
					<li class="footer__list-item"><a href="<?php echo esc_url( bsc_guide_url( $slug ) ); ?>" class="footer__link"><?php echo esc_html( $label ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $bubble_creators_url ); ?>" class="footer__link">Bubble Creators</a>
			</li>
			<?php if ( class_exists( 'BSC_Growth_Skin_Quiz' ) && BSC_Growth_Skin_Quiz::can_access() ) : ?>
			<li class="footer__list-item">
			<a href="<?php echo esc_url( $skin_quiz_url ); ?>" class="footer__link">Skin Quiz</a>
			</li>
			<?php endif; ?>
		</ul>
		</div>
	</div>

	<div class="footer__divider footer__divider--full"></div>

	<div class="footer__bottom-section">
		<div class="footer__logo">
		<a href="<?php echo esc_url( $home_url ); ?>">
			<img
			src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_logo_footer.png"
			alt="Logo de Bubbles Skin Care"
			width="501"
			height="209"
			class="footer__logo-image"
			/>
		</a>
		</div>
		<div class="footer__social-icons">
		<a
			href="https://www.instagram.com/bubbles.skincare/"
			target="_blank"
			rel="noopener noreferrer"
			aria-label="Instagram"
			class="footer__social-icon footer__social-icon--instagram"
		>
			<i class="fab fa-instagram" aria-hidden="true"></i>
		</a>
		<a
			href="https://www.tiktok.com/@bubblesskincare"
			target="_blank"
			rel="noopener noreferrer"
			aria-label="TikTok"
			class="footer__social-icon footer__social-icon--tiktok"
		>
			<i class="fab fa-tiktok" aria-hidden="true"></i>
		</a>
		</div>
		<div class="footer__copyright">
		<p class="footer__copyright-text">
			<strong>© 2020 - <?php echo esc_html( wp_date( 'Y' ) ); ?> BSC | Bubbles Skin Care</strong><br />Todos los derechos reservados
		</p>
		<p class="footer__legal-links"><a href="<?php echo esc_url( $privacy_url ); ?>" class="footer__link">Política de privacidad</a> · <a href="<?php echo esc_url( $cookies_url ); ?>" class="footer__link">Política de cookies</a></p>
		<button type="button" class="footer__link bsc-cookie-preferences-link" data-bsc-cookie-open aria-controls="bsc-cookie-preferences" aria-expanded="false" hidden>Preferencias de cookies</button>
		</div>
		</div>

		<a href="<?php echo esc_url( wc_get_checkout_url() ); ?>" class="footer__shopping-cart<?php echo $cart_items_count > 0 ? ' has-items' : ''; ?>" aria-label="<?php echo esc_attr( $checkout_aria_label ); ?>">
		<?php if ( function_exists( 'is_product' ) && is_product() ) : ?>
			<span class="footer__checkout-label" aria-hidden="true">Pagar</span>
		<?php endif; ?>
		<svg class="bsc-icon bsc-icon--bag" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
			<path d="M4.5 8h15l1 12h-17l1-12Z" />
			<path d="M9 8V6a3 3 0 0 1 6 0v2" />
		</svg>
		<span class="footer__cart-count"><?php echo esc_html( $cart_items_count ); ?></span>
		</a>

		<?php get_template_part( 'components/whatsapp' ); ?>

		<div class="footer__developer-section">

	<!--
		<h2 class="footer__developer-heading">
		<a href="http://www.wappy.com.co" target="_blank">Desarrollado con amor por BSC</a>
		</h2>
-->
	</div>

	</div>


</footer>
