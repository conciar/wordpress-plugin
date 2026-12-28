#!/usr/bin/env bash
# Installs dist/conciar.zip in a real WordPress with WooCommerce and tries it against a pretended
# Conciar (tests/smoke.php). Needs PHP, wp-cli and an empty MySQL database.
# Usage: tests/smoke.sh <WordPress version> <WooCommerce version>   ("latest" for the newest)
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
site="$(mktemp -d)"
wp() { php -d memory_limit=512M "$(type -P wp)" --path="$site" --allow-root "$@"; }

wp core download --version="$1" --quiet
wp config create --dbhost="${DB_HOST:-127.0.0.1}" --dbname="${DB_NAME:-wordpress}" --dbuser="${DB_USER:-root}" --dbpass="${DB_PASSWORD:-root}" --quiet --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
PHP
wp core install --url=http://localhost --title=Test --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email --quiet

if [ "$2" = latest ]; then
    wp plugin install woocommerce --activate --quiet
else
    wp plugin install woocommerce --version="$2" --activate --quiet
fi
# WooCommerce sends the first admin request to its setup wizard, which would end the next command.
wp option delete _transient__wc_activation_redirect _transient_timeout__wc_activation_redirect --skip-plugins --quiet || true
wp plugin install "$root/dist/conciar.zip" --activate --quiet
wp plugin is-active conciar || { echo "The plugin was not activated." >&2; exit 1; }

echo "WordPress $(wp core version), WooCommerce $(wp plugin get woocommerce --field=version), PHP $(php -r 'echo PHP_VERSION;')"
wp eval-file "$root/tests/smoke.php" connect
wp eval-file "$root/tests/smoke.php" check
wp plugin deactivate conciar --quiet
wp plugin uninstall conciar --quiet
wp eval-file "$root/tests/smoke.php" gone

if grep "plugins/conciar/" "$site/wp-content/debug.log" 2>/dev/null; then
    echo "The plugin caused PHP messages (above)." >&2
    exit 1
fi
echo OK
