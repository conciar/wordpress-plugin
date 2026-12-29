#!/usr/bin/env bash
# Tries the plugin in a real browser, on a real WordPress with WooCommerce, against a Conciar API on
# this computer. Usage: tests/e2e/run.sh [playwright options]   Settings: tests/e2e/.env (or ENV_FILE)
set -euo pipefail
cd "$(dirname "$0")"

env="${ENV_FILE:-./.env}"
[ -f "$env" ] || { echo "Copy tests/e2e/.env.example to tests/e2e/.env and fill it in first." >&2; exit 1; }
set -a; . "$env"; set +a
export CONCIAR_API_HOST SITE_PORT="${SITE_PORT:-8096}" WIDGET_PORT="${WIDGET_PORT:-8097}"
CONCIAR_API_HOST="$(sed -E 's#^https?://([^/:]+).*#\1#' <<< "$CONCIAR_API_URL")"
case "$CONCIAR_API_HOST" in
    localhost | 127.0.0.1 | *.local | *.test) ;;
    *) echo "These tests book and order things. They only run against a Conciar on this computer, not $CONCIAR_API_HOST." >&2; exit 1 ;;
esac

mkdir -p local/cache
chmod 777 local/cache
[ -d node_modules ] || npm ci
npx playwright install chromium

# The widget, talking to the same API.
if [ ! -f local/widget/conciar-widget.iife.js ] || [ -n "${REBUILD_WIDGET:-}" ]; then
    widget="$PWD/local/widget"
    (
        cd "$CONCIAR_WIDGET_DIR"
        export VITE_WIDGET_URL="http://localhost:$WIDGET_PORT" VITE_API_BASE_URL="$CONCIAR_API_URL/widget/v1"
        npx vite build --outDir "$widget" --emptyOutDir
        npx vite build --mode embed --outDir "$widget" --emptyOutDir false
    )
fi

../../scripts/build.sh v0.0.0

compose() { docker compose --progress quiet "$@"; }
wp() { compose exec -T -e WP_CLI_CACHE_DIR=/cache cli wp "$@"; }
[ -n "${KEEP:-}" ] || trap 'compose down -v' EXIT
compose down -v
compose up -d --wait db wordpress cli
for _ in $(seq 30); do compose exec -T cli test -f wp-config.php && break; sleep 1; done

wp core install \
    --url="http://localhost:$SITE_PORT" --title='Test shop' --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
wp plugin install woocommerce \
    ${WOOCOMMERCE_VERSION:+--version="$WOOCOMMERCE_VERSION"} --activate --quiet
# WooCommerce sends the first admin request to its setup wizard, which would end the next command.
wp option delete _transient__wc_activation_redirect _transient_timeout__wc_activation_redirect --skip-plugins --quiet || true
wp plugin install /dist/conciar.zip --activate --quiet
wp plugin is-active conciar || { echo "The plugin was not activated." >&2; exit 1; }
wp rewrite structure '/%postname%/' --quiet
wp eval '
    foreach ( array( "woocommerce_currency" => "EUR", "woocommerce_default_country" => "NL", "woocommerce_coming_soon" => "no", "woocommerce_prices_include_tax" => "yes", "woocommerce_cod_settings" => array( "enabled" => "yes", "title" => "Cash on delivery" ) ) as $name => $value ) {
        update_option( $name, $value );
    }
    WC_Install::create_pages();
    // Conciar knows an order by site and number, and every run is a new site at the same address.
    global $wpdb;
    $wpdb->query( "ALTER TABLE $wpdb->posts AUTO_INCREMENT = " . ( time() - 1700000000 ) );'

npx playwright test "$@"
