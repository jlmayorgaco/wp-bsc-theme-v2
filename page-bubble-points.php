<?php
/**
 * Template Name: Bubble Points
 */

// This route contains balances and rewards belonging to the current session.
if ( ! defined( 'DONOTCACHEPAGE' ) ) {
	define( 'DONOTCACHEPAGE', true );
}
nocache_headers();
get_header(); ?>

<main id="primary" class="site-main bsc bsc__bubble-points">

<?php if ( ! is_user_logged_in() ) : ?>
	<?php $points_login = add_query_arg( 'redirect_to', home_url( '/mi-cuenta/bubble-points/' ), home_url( '/login/' ) ); ?>
	<section class="profile-points" aria-labelledby="points-sign-in">
		<div class="profile-points__container">
			<h1 class="profile-points__title" id="points-sign-in"><?php esc_html_e( 'Inicia sesión para consultar tus puntos', 'bsc-2-0' ); ?></h1>
			<div class="profile-points__title">
				<a class="bsc__button bsc__button--product-card" href="<?php echo esc_url( $points_login ); ?>"><?php esc_html_e( 'Iniciar sesión', 'bsc-2-0' ); ?></a>
			</div>
		</div>
	</section>
<?php else : ?>
<nav class="woocommerce-MyAccount-navigation bubble-points-nav" aria-label="<?php esc_html_e( 'Account pages', 'woocommerce' ); ?>">
<?php

	require_once get_template_directory() . '/components/my-account/my-account-header.php';
	$headerMyAccount = new BSC_MY_ACCOUNT_HEADER();
	$headerMyAccount->setCurrentRoute( 'bubble-points' );
	$headerMyAccount->render();

?>
</nav>

	<div class="container">
		<?php require_once get_template_directory() . '/plugins/bubble-points/views/profile-bubble-points.php'; ?>
	</div>
<?php endif; ?>

</main>

<?php get_footer(); ?>
