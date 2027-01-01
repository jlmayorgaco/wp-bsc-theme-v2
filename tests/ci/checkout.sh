#!/usr/bin/env bash
# Only for a fresh, hosted Linux runner. Never reuse a local site or copy a database.
set -euo pipefail
[[ "$GITHUB_ACTIONS" == true && "$RUNNER_ENVIRONMENT" == github-hosted ]]
root=$(mktemp -d "$RUNNER_TEMP/bsc.XXXXXX")
site="$root/site"
mkdir "$site"
sudo systemctl start mysql
mysql -uroot -proot -e 'CREATE DATABASE bsc_checkout_ci'
curl -fsSL --retry 3 https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar -o "$root/wp.phar"
wp() { php "$root/wp.phar" --path="$site" --url=https://bsc.local "$@"; }
wp core download --version=7.1.2
wp config create --dbname=bsc_checkout_ci --dbuser=root --dbpass=root --extra-php <<'PHP'
define( 'WP_ENVIRONMENT_TYPE', 'local' );
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
define( 'BSC_CHECKOUT_CI', true );
define( 'WP_HOME', 'https://bsc.local' );
define( 'WP_SITEURL', 'https://bsc.local' );
define( 'WP_CONTENT_URL', 'https://bsc.local/wp-content' );
PHP
wp core install --title=BSC --admin_user=fixture --admin_password="$(openssl rand -hex 20)" --admin_email=qa@example.invalid --skip-email
wp plugin install woocommerce --version=11.1.2 --activate
wp plugin install wc-departamentos-y-ciudades-colombia --version=1.1.20 --activate
wp language core install es_CO
wp language plugin install woocommerce es_CO
mkdir -p "$site/wp-content/mu-plugins"
cp tests/ci/gateway.php "$site/wp-content/mu-plugins/"
mkdir -p "$site/wp-content/themes/wp-bsc-theme-v2"
git archive HEAD | tar -x -C "$site/wp-content/themes/wp-bsc-theme-v2"
wp theme activate wp-bsc-theme-v2
wp eval-file "$GITHUB_WORKSPACE/tests/ci/seed.php"
wp rewrite structure '/%postname%/'
wp rewrite flush
wp eval 'WP_CLI::log( get_stylesheet_directory_uri() );'
echo "BSC_TEST_JQUERY=$site/wp-includes/js/jquery/jquery.min.js" >> "$GITHUB_ENV"
test -s "$site/wp-includes/js/jquery/jquery.min.js"

# Synthetic images outside the web root. On Linux the suite also checks POSIX permissions.
BSC_LOCAL_INTEGRATION=1 BSC_TEST_TMP="$root" HTTP_HOST=bsc.local HTTPS=on php "$site/wp-content/themes/wp-bsc-theme-v2/tests/skin-quiz-image-migration.php" | tee "$root/skin-quiz.log"
grep -Eq '^OK [0-9]+ checks' "$root/skin-quiz.log"

# Run the real order, inventory, consent and email hooks with synthetic inputs.
wp eval 'bsc_bp_maybe_install(); bsc_business_load(); BSC_Business_Ledger::install(); if ( ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) { WP_CLI::error( "HPOS required" ); }'
failed=0
for suite in order-stock-reuse funnel-integration ga4-commerce-integration wompi-woocommerce-integration \
  checkout-journeys-integration bi03-net-purchase-integration business-repurchase-bridge-integration \
  campaign-links-integration influencer-codes-integration first-purchase-offer-integration \
  offer-schedule-integration review-request-integration reviews-integration; do
  echo "WooCommerce / $suite"
  if ! BSC_LOCAL_INTEGRATION=1 HTTP_HOST=bsc.local HTTPS=on php "$site/wp-content/themes/wp-bsc-theme-v2/tests/$suite.php" | tee "$root/$suite.log"; then
    failed=1
  fi
  grep -q '^PASS ' "$root/$suite.log" || failed=1
done
if ((failed)); then exit 1; fi

# Synthetic catalog, consented selections, private purchasing inputs and editorial drafts.
for suite in skin-guide-cases-integration sold-out-alternatives-integration stock-alerts-integration stock-alerts-cases-integration seo-demand-drafts-integration; do
  echo "Catalog / $suite"
  BSC_LOCAL_INTEGRATION=1 HTTP_HOST=bsc.local HTTPS=on php "$site/wp-content/themes/wp-bsc-theme-v2/tests/$suite.php" | tee "$root/$suite.log"
  grep -q '^PASS ' "$root/$suite.log"
done

# Terminate TLS on loopback so browser cookies behave like the local test site.
sudo apt-get install -y nginx
echo '127.0.0.1 bsc.local' | sudo tee -a /etc/hosts >/dev/null
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=bsc.local' -keyout "$root/key" -out "$root/cert" 2>/dev/null
cat > "$root/nginx.conf" <<CONF
pid $root/nginx.pid;
error_log $root/error.log;
events {}
http {
  access_log off;
  server {
    listen 127.0.0.1:443 ssl;
    server_name bsc.local;
    ssl_certificate $root/cert;
    ssl_certificate_key $root/key;
    location / {
      proxy_set_header Host bsc.local;
      proxy_pass http://127.0.0.1:18717;
    }
  }
}
CONF
cat > "$root/router.php" <<'PHP'
<?php
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = '443';
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/wp-admin/admin-ajax.php' === $path ) {
    require $_SERVER['DOCUMENT_ROOT'] . $path;
    return true;
}
if ( is_file( $_SERVER['DOCUMENT_ROOT'] . $path ) ) {
    return false;
}
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
PHP
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:18717 -t "$site" "$root/router.php" > "$root/php.log" 2>&1 &
sudo nginx -c "$root/nginx.conf"
curl --fail --silent --show-error --insecure --retry 3 https://bsc.local/checkout/ -o /dev/null
curl --fail --silent --show-error --insecure https://bsc.local/product/prep-cicaronic-toning-essence/ > "$root/pdp.html"
grep -F 'wp-bsc-theme-v2/js/cart.js' "$root/pdp.html" | cut -c1-165
grep -Fq 'https://bsc.local/wp-content/themes/wp-bsc-theme-v2/js/cart.js' "$root/pdp.html"
