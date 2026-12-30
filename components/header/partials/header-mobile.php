<header class="bsc bsc__header bsc__header--mobile" id="mobileHeader">
	<div class="header-mobile__nav">

		<div class="header-mobile__nav-left">
			<button
				id="mobileMenuToggle"
				type="button"
				aria-label="Abrir menú"
				aria-controls="mobileSidebar"
				aria-expanded="false"
				class="header-mobile__icon-btn header-mobile__menu-btn"
			>
				<span class="mobile-toggle__icon mobile-toggle__icon--open">
					<svg class="bsc-icon bsc-icon--menu" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
						<path d="M4 6h16M4 12h16M4 18h16" />
					</svg>
				</span>

				<span class="mobile-toggle__icon mobile-toggle__icon--close" aria-hidden="true">
					&times;
				</span>
			</button>
		</div>

		<div class="header-mobile__nav-center">
			<a href="<?php echo esc_url( $header_home_url ); ?>" class="item--logo">
				<img
					class="header-mobile__logo"
					src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_logo_header_mobile.png"
					alt="Bubbles Skin Care"
					width="283"
					height="116"
				>
			</a>
		</div>

		<div class="header-mobile__nav-right">
			<button
				id="mobile-search-btn"
				aria-label="Buscar productos"
				aria-expanded="false"
				class="header-mobile__icon-btn header-mobile__search-btn"
				type="button"
			>
				<div class="image__icon-hoverable">
					<img
						class="image__icon icon--normal"
						alt=""
						width="182"
						height="179"
						src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_header__search-icon--hover.png"
						aria-hidden="true"
					>
					<img
						class="image__icon icon--hover"
						alt=""
						width="182"
						height="179"
						src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_header__search-icon--hover.png"
						aria-hidden="true"
					>
				</div>
			</button>
			<a
				id="profile-button-mobile"
				href="<?php echo esc_url( $mobile_profile_url ); ?>"
				aria-label="<?php echo esc_attr( $mobile_profile_label ); ?>"
				class="header-mobile__icon-btn header-mobile__profile-btn"
			>
				<div class="image__icon-hoverable">
					<img
						class="image__icon icon--normal"
						alt=""
						width="182"
						height="179"
						src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_header__profile-icon--hover.png"
						aria-hidden="true"
					>
					<img
						class="image__icon icon--hover"
						alt=""
						width="182"
						height="179"
						src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_header__profile-icon--hover.png"
						aria-hidden="true"
					>
				</div>
			</a>
		</div>

	</div>
</header>

<div class="bsc-mobile-search-panel" role="search" aria-label="Buscar productos">
	<input type="search" class="header-search-input" placeholder="Buscar productos..." autocomplete="off" aria-label="Buscar productos">
	<ul class="search-results" aria-live="polite"></ul>
</div>
