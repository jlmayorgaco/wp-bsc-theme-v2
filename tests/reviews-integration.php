<?php
/** VEN-07. Disposable WooCommerce users, purchase and moderated review. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'disabled' ), PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'wp_die_handler', static fn() => static function ( $message, $title, $args ) {
	throw new RuntimeException( 'Form rejected', (int) ( $args['response'] ?? 0 ) );
} );
$enabled = false;
add_filter( 'pre_option_bsc_reviews_enabled', static function () use ( &$enabled ) { return (int) $enabled; } );
add_filter( 'pre_option_woocommerce_review_rating_verification_label', static fn() => 'yes' );
add_filter( 'pre_option_woocommerce_review_rating_verification_required', static fn() => 'no' );
function review_check( bool $ok, string $msg ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $msg );
	}
	echo "PASS $msg\n";
}
function review_html( $id ): string {
	ob_start();
	get_template_part( 'components/products/reviews', null, array( 'product' => wc_get_product( $id ) ) );
	return ob_get_clean();
}
$fixture = new WC_Product_Simple();
$users = array();
$order = null;
$review = null;
try {
	$fixture->set_name( 'Producto temporal de opiniones' );
	$fixture->set_regular_price( '45000' );
	$fixture->set_status( 'publish' );
	$fixture->set_reviews_allowed( true );
	$id = $fixture->save();
	review_check( '' === trim( review_html( $id ) ) && ! comments_open( $id ), 'Off means no markup or open comments' );
	$enabled = true;
	review_check( comments_open( $id ) && ! isset( bsc_seo_get_product_schema( $fixture )['aggregateRating'] ), 'No rating before the first approval' );
	foreach ( array( 'buyer', 'visitor' ) as $role ) {
		$username = 'qa-' . $role . '-' . wp_rand();
		$user = wp_create_user( $username, wp_generate_password( 24 ), $username . '@example.invalid' );
		review_check( ! is_wp_error( $user ), 'Temporary ' . $role );
		$users[ $role ] = $user;
	}
	$order = wc_create_order( array( 'customer_id' => $users['buyer'], 'created_via' => 'test' ) );
	$order->set_billing_email( get_userdata( $users['buyer'] )->user_email );
	$order->add_product( $fixture, 1 );
	$order->calculate_totals();
	$order->set_status( 'completed' );
	$order->save();
	$_POST = array( 'comment_post_ID' => $id, 'comment' => 'Prueba de moderación local', 'rating' => '4' );
	wp_set_current_user( $users['visitor'] );
	review_check( ! str_contains( review_html( $id ), 'name="rating"' ), 'Non-buyer sees no form' );
	$_POST['bsc_review_nonce'] = wp_create_nonce( 'bsc_review_' . $id );
	$reject = static function ( int $code ): bool {
		try {
			bsc_product_reviews_require_buyer( array( 'comment_post_ID' => $_POST['comment_post_ID'] ) );
		} catch ( RuntimeException $error ) {
			return $code === $error->getCode();
		}
		return false;
	};
	review_check( $reject( 403 ), 'Direct submission from non-buyer denied' );
	wp_set_current_user( 0 );
	review_check( $reject( 403 ) && ! str_contains( review_html( $id ), 'name="rating"' ), 'Guest cannot submit or see the form' );
	wp_set_current_user( $users['buyer'] );
	$form = review_html( $id );
	review_check( str_contains( $form, 'name="rating"' ) && str_contains( $form, 'name="bsc_review_nonce"' ), 'Buyer sees form' );
	review_check( $reject( 403 ), 'Wrong session denied' );
	$_POST['bsc_review_nonce'] = wp_create_nonce( 'bsc_review_' . $id );
	foreach ( array( '-4', '5stars', '6', '0', array( '3' ) ) as $bad ) {
		$_POST['rating'] = $bad;
		review_check( $reject( 400 ), 'Malformed rating denied' );
	}
	$_POST['rating'] = '4';
	$review = wp_handle_comment_submission( $_POST );
	review_check( $review instanceof WP_Comment && '0' === (string) $review->comment_approved, 'WordPress accepted the buyer review for moderation' );
	$cid = $review->comment_ID;
	review_check( ! str_contains( review_html( $id ), $_POST['comment'] ), 'Pending content hidden' );
	review_check( ! isset( bsc_seo_get_product_schema( wc_get_product( $id ) )['aggregateRating'] ), 'Pending review does not reach structured data' );
	review_check( wp_set_comment_status( $cid, 'approve' ), 'Approved by moderator' );
	WC_Comments::clear_transients( $id );
	wp_set_current_user( 0 );
	$public = review_html( $id );
	review_check( str_contains( $public, $_POST['comment'] ) && str_contains( $public, 'Compra verificada' ), 'Approved buyer visible' );
	$schema = bsc_seo_get_product_schema( wc_get_product( $id ) );
	review_check( 1 === (int) ( $schema['aggregateRating']['ratingCount'] ?? 0 ) && 4 === (int) $schema['aggregateRating']['ratingValue'], 'Schema only counts the approved rating' );
	update_comment_meta( $cid, 'verified', 0 );
	review_check( ! str_contains( review_html( $id ), 'Compra verificada' ), 'No verification label without evidence' );
	$enabled = false;
	review_check( '' === trim( review_html( $id ) ) && ! isset( bsc_seo_get_product_schema( wc_get_product( $id ) )['aggregateRating'] ), 'Off also hides existing ratings' );
} finally {
	wp_set_current_user( 0 );
	if ( $review instanceof WP_Comment ) {
		wp_delete_comment( $review->comment_ID, true );
	}
	if ( $order instanceof WC_Order ) {
		$order->delete( true );
	}
	if ( $fixture->get_id() ) {
		$fixture->delete( true );
	}
	foreach ( $users as $uid ) {
		wp_delete_user( $uid );
	}
}
