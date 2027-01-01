<?php
/**
 * BSC2 functions and definitions.
 *
 * @link https://developer.wordpress.org/themes/basics/theme-functions/
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'BSC_THEME_VERSION' ) ) {
	define( 'BSC_THEME_VERSION', '2.1.3' );
}

require_once get_template_directory() . '/inc/asset-version.php';
require_once get_template_directory() . '/includes/class-bsc-db-lock.php';
require_once get_template_directory() . '/inc/shipping-rates.php';

if ( ! defined( '_S_VERSION' ) ) {
	define( '_S_VERSION', bsc_get_asset_version( 'style.css' ) );
}

if ( ! defined( 'BSC_CONTACT_EMAIL' ) ) {
	define( 'BSC_CONTACT_EMAIL', 'contacto@bubblesskincare.com' );
}

// Setup.
require_once get_template_directory() . '/inc/setup/theme-setup.php';
require_once get_template_directory() . '/inc/setup/widgets-setup.php';

// Assets.
require_once get_template_directory() . '/inc/scripts/enqueue-scripts.php';

// Core theme helpers.
require get_template_directory() . '/inc/custom-header.php';
require get_template_directory() . '/inc/template-tags.php';
require get_template_directory() . '/inc/template-functions.php';
require get_template_directory() . '/inc/customizer.php';
require get_template_directory() . '/inc/functions_bsc.php';
require_once get_template_directory() . '/inc/bsc-contact-options.php';
require_once get_template_directory() . '/inc/legal-entity.php';
require_once get_template_directory() . '/inc/privacy-policy.php';
require_once get_template_directory() . '/inc/privacy-data.php';
require_once get_template_directory() . '/inc/contact-permission.php';
require_once get_template_directory() . '/inc/privacy-skin-quiz.php';
require_once get_template_directory() . '/inc/skin-guide.php';

// The storefront's authored content is Spanish; retain an explicitly configured locale.
add_filter( 'language_attributes', static function ( $attributes ) {
	return ! is_admin() && 'en_US' === get_locale() ? preg_replace( '/lang="en-US"/', 'lang="es-CO"', $attributes ) : $attributes;
} );
require_once get_template_directory() . '/inc/contact-store.php';
require_once get_template_directory() . '/inc/newsletter-store.php';
require_once get_template_directory() . '/inc/first-purchase-offer.php';
require_once get_template_directory() . '/inc/register-customer.php';
require_once get_template_directory() . '/inc/bsc-static-pages.php';
require_once get_template_directory() . '/inc/bsc-url-helpers.php';
require_once get_template_directory() . '/inc/local-url-scheme.php';
require_once get_template_directory() . '/inc/header-menu-covers.php';
require_once get_template_directory() . '/inc/home-brands.php';
require_once get_template_directory() . '/inc/responsive-images.php';
require_once get_template_directory() . '/inc/product/product-location-code.php';
require_once get_template_directory() . '/inc/product-category-labels.php';
require_once get_template_directory() . '/inc/seo/trust-copy.php';
require_once get_template_directory() . '/inc/seo/meta.php';
require_once get_template_directory() . '/inc/seo/shipping-returns-schema.php';
require_once get_template_directory() . '/inc/seo/shopping.php';
require_once get_template_directory() . '/inc/seo/structured-data.php';
require_once get_template_directory() . '/inc/seo/guides.php';
require_once get_template_directory() . '/inc/seo/catalog-paths.php';
require_once get_template_directory() . '/inc/seo/category-redirects.php';
require_once get_template_directory() . '/inc/seo/social-cards.php';
require_once get_template_directory() . '/inc/analytics/orders.php';
require_once get_template_directory() . '/inc/analytics/ga4.php';
require_once get_template_directory() . '/inc/analytics/consent.php';
require_once get_template_directory() . '/inc/analytics/ga4-delivery.php';
require_once get_template_directory() . '/inc/analytics/metrics.php';
require_once get_template_directory() . '/inc/analytics/funnel.php';
require_once get_template_directory() . '/inc/analytics/product-lists.php';
require_once get_template_directory() . '/inc/analytics/measurement-gap.php';
require_once get_template_directory() . '/inc/analytics/campaign-links.php';
require_once get_template_directory() . '/inc/analytics/acquisition.php';
require_once get_template_directory() . '/inc/merchant-center-feed.php';
require_once get_template_directory() . '/inc/meta-catalog-feed.php';
require_once get_template_directory() . '/inc/seo/shopping-report.php';

if ( defined( 'JETPACK__VERSION' ) ) {
	require get_template_directory() . '/inc/jetpack.php';
}

if ( class_exists( 'WooCommerce' ) ) {
	require_once get_template_directory() . '/inc/order-status.php';
	require_once get_template_directory() . '/inc/shipment-tracking.php';
	require_once get_template_directory() . '/inc/carrier-labels.php';
	require get_template_directory() . '/inc/woocommerce.php';
	require_once get_template_directory() . '/inc/woocommerce-spanish-copy.php';
	require_once get_template_directory() . '/inc/checkout-account.php';
	require_once get_template_directory() . '/inc/checkout-fields.php';
	require_once get_template_directory() . '/inc/checkout-translations.php';
	require_once get_template_directory() . '/inc/catalog-stock-visibility.php';
	require_once get_template_directory() . '/inc/stock-alerts.php';
	require_once get_template_directory() . '/inc/product/product-reviews.php';
	require_once get_template_directory() . '/inc/review-request.php';
	require_once get_template_directory() . '/inc/product/product-availability.php';
	require_once get_template_directory() . '/inc/shipping-quote.php';
	require_once get_template_directory() . '/inc/product/alternatives.php';
	require_once get_template_directory() . '/inc/product-price.php';
	require_once get_template_directory() . '/inc/payments/wompi-compat.php';
	require_once get_template_directory() . '/inc/payments/wompi-security.php';
	require_once get_template_directory() . '/inc/payments/wompi-merchant-cache.php';
	require_once get_template_directory() . '/inc/payments/nequi-push.php';
	require_once get_template_directory() . '/inc/payments/wompi-checks.php';
	require_once get_template_directory() . '/inc/payments/wompi-reminders.php';
	if ( is_admin() ) {
		require_once get_template_directory() . '/admin/bsc-wompi-page.php';
	}
	require_once get_template_directory() . '/inc/analytics/meta-purchase.php';
}

if ( is_admin() ) {
	require_once get_template_directory() . '/inc/admin/product-covers.php';
}

require_once get_template_directory() . '/includes/class-bsc-roles.php';
require_once get_template_directory() . '/includes/class-bsc-stock.php';
require_once get_template_directory() . '/inc/ops/store-health.php';
if ( class_exists( 'WooCommerce' ) ) {
	require_once get_template_directory() . '/includes/class-bsc-order-stock.php';
	require_once get_template_directory() . '/includes/class-bsc-showroom-deposits.php';
	require_once get_template_directory() . '/includes/class-bsc-returns-reconciliation.php';
	require_once get_template_directory() . '/includes/class-bsc-return-case.php';
}

foreach ( glob( get_template_directory() . '/plugins/*/index.php' ) as $bsc_module_bootstrap ) {
	require_once $bsc_module_bootstrap;
}

require_once get_template_directory() . '/emails/bsc-email-helpers.php';
require_once get_template_directory() . '/emails/bsc-email-previews.php';
require_once get_template_directory() . '/emails/bsc-followup-emails.php';
require_once get_template_directory() . '/inc/abandoned-cart.php';
require_once get_template_directory() . '/inc/recovery-coordination.php';
// Lote 7 (#92, #94, #93): módulos apagados de fábrica.
require_once get_template_directory() . '/inc/recovery-resume.php';
require_once get_template_directory() . '/inc/checkout-measurement.php';
require_once get_template_directory() . '/inc/product/product-page-baseline.php';
require_once get_template_directory() . '/inc/repurchase-simulation.php';

if ( class_exists( 'WooCommerce' ) ) {
	require_once get_template_directory() . '/emails/bsc-emails.php';
	require_once get_template_directory() . '/includes/class-bsc-sale-backup.php';
	require_once get_template_directory() . '/includes/class-bsc-sale-recovery.php';
}

if ( is_admin() ) {
	require_once get_template_directory() . '/includes/class-bsc-permissions.php';
	require_once get_template_directory() . '/admin/bsc-admin-menu.php';
	require_once get_template_directory() . '/admin/bsc-store-health-page.php';
}

require_once get_template_directory() . '/scripts/script_init.php';
require_once get_template_directory() . '/scripts/script_custom_types.php';

// Runtime behavior modules.
require_once get_template_directory() . '/inc/performance/frontend-cleanup.php';
require_once get_template_directory() . '/inc/offer-schedule.php';
require_once get_template_directory() . '/inc/campaign-landing.php';
require_once get_template_directory() . '/inc/security/security-hooks.php';
require_once get_template_directory() . '/inc/security/rest-batch-compat.php';
require_once get_template_directory() . '/inc/security/admin-action-permissions.php';
require_once get_template_directory() . '/inc/product/product-extra-images.php';
require_once get_template_directory() . '/inc/product/complement-preview.php';
require_once get_template_directory() . '/inc/product/complementary.php';
require_once get_template_directory() . '/inc/routing/frontend-routing.php';

// AJAX actions.
require_once get_template_directory() . '/inc/ajax/cart-actions.php';
require_once get_template_directory() . '/inc/ajax/checkout-actions.php';
require_once get_template_directory() . '/inc/ajax/coupons-actions.php';
require_once get_template_directory() . '/inc/ajax/review-summary-actions.php';
require_once get_template_directory() . '/inc/ajax/newsletter-actions.php';
require_once get_template_directory() . '/inc/ajax/contact-actions.php';
require_once get_template_directory() . '/inc/ajax/creator-actions.php';
require_once get_template_directory() . '/inc/ajax/search-actions.php';
