<?php
/* Template Name: Registro personalizado */

$registration_error = '';

$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

if ( 'POST' === $request_method && isset( $_POST['email'] ) ) {
	if ( ! isset( $_POST['bsc_register_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_register_nonce'] ) ), 'bsc_register_action' ) ) {
		wp_die( esc_html( html_entity_decode( 'Solicitud no v&aacute;lida.', ENT_QUOTES, 'UTF-8' ) ) );
	}

	if ( ! empty( $_POST['bsc_company'] ) ) {
		wp_die( esc_html( html_entity_decode( 'Solicitud no v&aacute;lida.', ENT_QUOTES, 'UTF-8' ) ) );
	}

	if ( function_exists( 'bsc_rate_limit_passed' ) && ! bsc_rate_limit_passed( 'register', 5, 15 * MINUTE_IN_SECONDS ) ) {
		$registration_error = 'Demasiados intentos. Espera unos minutos antes de crear una cuenta.';
	}

	$nombres = sanitize_text_field( wp_unslash( $_POST['nombres'] ?? '' ) );
	$email   = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must preserve symbols; WP hashes it and we validate length below.
	$password = is_string( $_POST['password'] ?? null ) ? (string) wp_unslash( $_POST['password'] ) : '';

	if ( ! empty( $registration_error ) ) {
		// Keep the rate-limit message.
	} elseif ( ! is_email( $email ) ) {
		$registration_error = 'Ingresa un correo electronico valido.';
	} elseif ( email_exists( $email ) ) {
		$registration_error = 'Este correo ya est&aacute; registrado. Intenta iniciar sesi&oacute;n.';
	} elseif ( empty( $nombres ) || empty( $email ) || empty( $password ) ) {
		$registration_error = 'Por favor completa todos los campos.';
	} elseif ( strlen( $password ) < 10 ) {
		$registration_error = 'La contrasena debe tener al menos 10 caracteres.';
	} else {
		$name_parts = explode( ' ', $nombres, 2 );
		$first_name = $name_parts[0];
		$last_name  = $name_parts[1] ?? '';

		$user_id = bsc_register_customer(
			array(
				'email'      => $email,
				'password'   => $password,
				'first_name' => $first_name,
				'last_name'  => $last_name,
			)
		);

		if ( ! is_wp_error( $user_id ) ) {
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true );
			do_action( 'wp_login', $email, get_user_by( 'ID', $user_id ) );

			if ( function_exists( 'bsc_handle_new_customer_welcome_email' ) ) {
				bsc_handle_new_customer_welcome_email( (int) $user_id );
			}
			if ( function_exists( 'bsc_bp_send_guest_recovery_email' ) ) {
				bsc_bp_send_guest_recovery_email( (int) $user_id );
			}

			$from_points = 'bubble-points' === ( $_GET['from'] ?? '' );
			wp_safe_redirect( home_url( $from_points ? '/mi-cuenta/bubble-points/' : '/registro-familia-bubbles/' ) );
			exit;
		}

		$registration_error = is_wp_error( $user_id ) && 'email_exists' === $user_id->get_error_code()
			? 'Este correo ya est&aacute; registrado. Intenta iniciar sesi&oacute;n.'
			: 'Hubo un error al crear la cuenta. Intenta con otro correo.';
	}
}

get_header();
?>

<main class="login login--register">
	<div class="login__container">
	<div class="login__image">
		<?php
		bsc_responsive_theme_image(
			'images/signin_signup/bsc_signup_cover.png',
			'Imagen de fondo de registro',
			array(
				'loading'       => 'eager',
				'fetchpriority' => 'high',
			),
			'(max-width: 768px) 0px, 50vw'
		);
		?>
	</div>

	<div class="login__form">
		<div class="form__image">
		<img src="<?php echo esc_url( get_stylesheet_directory_uri() . '/images/signin_signup/bsc_signin_rainbow.png' ); ?>" alt="Decoraci&oacute;n arco&iacute;ris registro" />
		</div>

		<div class="form__title">
		<h1 class="form__heading bsc__title">&iexcl;Quiero ser parte de BSC!</h1>
		</div>

		<div class="form__fields">
		<?php if ( ! empty( $registration_error ) ) : ?>
			<div class="form__error"><?php echo esc_html( html_entity_decode( $registration_error, ENT_QUOTES, 'UTF-8' ) ); ?></div>
		<?php endif; ?>

		<form name="registerform" id="registerform" method="post" class="form" novalidate>
			<?php wp_nonce_field( 'bsc_register_action', 'bsc_register_nonce' ); ?>
			<input type="text" name="bsc_company" value="" tabindex="-1" autocomplete="off" class="screen-reader-text" aria-hidden="true" />
			<div class="form__field">
			<label for="nombres" class="form__label"><strong>Nombres</strong> y Apellidos</label>
			<input type="text" name="nombres" id="nombres" class="form__input" required />
			<div class="form__error-msg" id="error_nombres"></div>
			</div>

			<div class="form__field">
			<label for="email" class="form__label"><strong>Correo</strong> electr&oacute;nico</label>
			<input type="email" name="email" id="email" class="form__input" required />
			<div class="form__error-msg" id="error_email"></div>
			</div>

			<div class="form__field">
			<label for="password" class="form__label"><strong>Contrase&ntilde;a</strong></label>
			<div class="bsc-password-field">
			<input type="password" name="password" id="password" class="form__input" required />
			<button
				type="button"
				class="bsc-password-toggle"
				data-target="password"
				aria-pressed="false"
				aria-label="Mostrar contrase&ntilde;a">
				<i class="fas fa-eye" aria-hidden="true"></i>
				<span class="bsc-password-toggle__label">Mostrar contrase&ntilde;a</span>
			</button>
			</div>
			<div class="form__error-msg" id="error_password"></div>
			</div>

			<div class="form__field form__field--submit bsc">
			<button type="submit" id="register-submit" class="bsc__button bsc__button--product-card bsc__button-add-to-cart form__submit form__submit--product-card">&iexcl;Unirme a Bubbles!</button>
			</div>

			<hr class="form__divider">

			<div class="form__field form__field--submit bsc">
			<a href="<?php echo esc_url( home_url( '/login/' ) ); ?>" class="bsc__button bsc__button--product-card bsc__button-add-to-cart form__submit form__submit--product-card">
				&iexcl;Ingresar a mi cuenta!
			</a>
			</div>

			<div class="form__links">
			<a href="<?php echo esc_url( home_url( '/login/' ) ); ?>" class="form__link">&iquest;Ya tienes cuenta? Ingresa a BSC</a>
			</div>
		</form>
		</div>
	</div>
	</div>
</main>

<?php get_footer(); ?>
