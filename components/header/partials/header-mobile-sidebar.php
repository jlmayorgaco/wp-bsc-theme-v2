<aside class="bsc bsc__sidebar bsc__sidebar--mobile" id="mobileSidebar" aria-label="Menú móvil" aria-hidden="true" inert>
	<div class="sidebar-mobile__container">



	<!-- Navigation -->
	<nav class="sidebar-mobile__nav" aria-label="Secciones de la tienda">

		<details class="mobile-nav mobile-nav--account">
			<summary class="mobile-nav__title">
				<div class="mobile-nav__title-text">MI CUENTA</div>
			</summary>
			<ul class="mobile-nav__items">
				<?php if (is_user_logged_in()) : ?>
				<li class="mobile-nav__item">
					<a class="mobile-nav__item-link" href="<?php echo esc_url( $orders_url ); ?>">
						<span class="mobile-nav__item-text">Mis pedidos</span>
					</a>
				</li>
				<li class="mobile-nav__item">
					<a class="mobile-nav__item-link" href="<?php echo esc_url( $bubble_points_url ); ?>">
						<span class="mobile-nav__item-text">Mis puntos</span>
					</a>
				</li>
				<li class="mobile-nav__item">
					<a class="mobile-nav__item-link" href="<?php echo esc_url( $logout_url ); ?>">
						<span class="mobile-nav__item-text">Cerrar sesión</span>
					</a>
				</li>
				<?php else : ?>
				<li class="mobile-nav__item">
					<a class="mobile-nav__item-link" href="<?php echo esc_url( $login_url ); ?>">
						<span class="mobile-nav__item-text">Iniciar sesión</span>
					</a>
				</li>
				<li class="mobile-nav__item">
					<a class="mobile-nav__item-link" href="<?php echo esc_url( $register_url ); ?>">
						<span class="mobile-nav__item-text">Crear cuenta</span>
					</a>
				</li>
				<?php endif; ?>
			</ul>
		</details>

		<?php foreach ($headerNav->getMenus() as $menu) : ?>
			<?php $menuSections = $menu->getMenus(); ?>

			<?php if (count( $menuSections ) > 0) { ?>
				<details class="mobile-nav mobile-nav--catalog">
					<summary class="mobile-nav__title">
						<div class="mobile-nav__title-text"><?php echo esc_html( $menu->getName() ); ?></div>
					</summary>

					<div class="mobile-nav__content">
						<?php foreach ($menuSections as $section_index => $section) : ?>
							<section class="mobile-nav__section" id="mobile-<?php echo esc_attr( $section['slug'] ); ?>">
								<h3 class="mobile-nav__section-title"><?php echo esc_html( $section['title'] ); ?></h3>
								<ul class="mobile-nav__items">
									<?php foreach ($section['items'] as $item) : ?>
										<li class="mobile-nav__item <?php echo esc_attr( $item['slug'] ); ?>">
											<a class="mobile-nav__item-link" href="<?php echo esc_url( $item['link'] ); ?>">
												<span class="mobile-nav__item-text"><?php echo esc_html( $item['title'] ); ?></span>
											</a>
										</li>
									<?php endforeach; ?>
								</ul>
							</section>

							<?php if (0 === $section_index && '' !== $menu->getImage()) : ?>
								<a class="mobile-nav__image-link" href="<?php echo esc_url( $menu->getLink() ); ?>">
									<img
										class="mobile-nav__image"
										src="<?php echo esc_url( $menu->getImage() ); ?>"
										alt="<?php echo esc_attr( $menu->getName() ); ?>"
										<?php echo bsc_get_url_size_attrs( $menu->getImage() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										loading="lazy"
										decoding="async"
									>
								</a>
							<?php endif; ?>
						<?php endforeach; ?>
					</div>
				</details>

			<?php } ?>

			<?php if (count( $menuSections ) == 0) { ?>
				<?php $menu->getLink(); ?>
				<a class="mobile-nav__title" href="<?php echo esc_url( $menu->getLink() ); ?>">
					<span class="mobile-nav__title-text"><?php echo esc_html( $menu->getName() ); ?></span>
				</a>
			<?php } ?>

		<?php endforeach; ?>



	</nav>

	<!-- CTA Button -->
	<a class="sidebar-mobile__button " href="<?php echo esc_url( $header_shop_url ); ?>">
		<span>¡Ir a la tienda!</span>
	</a>

	<div class="sidebar-mobile__carita">
		<img src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_profile_logo.png" alt="BSC Profile" width="370" height="232"<?php if ( bsc_uses_landing_assets() ) : ?> loading="lazy" decoding="async" fetchpriority="low"<?php endif; ?>>
	</div>

	<!-- Social Media -->
	<ul class="sidebar-mobile__socials">
	<li class="sidebar-mobile__social">
		<a href="https://www.instagram.com/bubbles.skincare/" target="_blank" rel="noopener" aria-label="Instagram">
		<i class="fab fa-instagram" aria-hidden="true"></i>
		</a>
	</li>
	<li class="sidebar-mobile__social">
		<a href="https://www.tiktok.com/@bubblesskincare" target="_blank" rel="noopener" aria-label="TikTok">
		<i class="fab fa-tiktok" aria-hidden="true"></i>
		</a>
	</li>


	</ul>


	<!-- Footer -->
	<div class="sidebar-mobile__copy">
		<strong>© 2020 - <?php echo esc_html( wp_date( 'Y' ) ); ?> BSC | Bubbles Skin Care</strong>
		<span>Todos los derechos reservados</span>
	</div>


	</div>

</aside>


<!-- Mobile menu script enqueued via mobile-menu.js -->
