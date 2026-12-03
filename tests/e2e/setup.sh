#!/usr/bin/env bash
# Heirloom SEO E2E: a throwaway WordPress + MySQL 8.4 built from Local's binaries.
# Touches none of the Local sites (core files are copied, never linked; the
# plugin is a symlink to this repo).
#
#   bash tests/e2e/setup.sh <scratch-dir> [port]
#
# Keep <scratch-dir> short: MySQL's socket (<scratch-dir>/m.sock) must stay
# under ~104 characters. Serve with tests/e2e/router.php:
#   php -S localhost:<port> -t <scratch-dir>/wp tests/e2e/router.php
# Log in headlessly with the cookies in <scratch-dir>/cookies.json
# (AUTH_COOKIE on path /wp-admin, LOGGED_IN_COOKIE on path /).
# Teardown: mysqladmin --no-defaults -S <scratch-dir>/m.sock -u root shutdown,
# then rm -rf the scratch dir (removes only the plugin symlink, not the repo).
# NEVER `wp plugin uninstall` / `wp plugin delete` here: it deletes through the
# symlink, i.e. this repo.
set -euo pipefail
E="${1:?usage: setup.sh <scratch-dir> [port]}"; PORT="${2:-8841}"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
LSV=/Applications/Local.app/Contents/Resources/extraResources/lightning-services
PHP="$LSV/php-8.2.29+0/bin/darwin-arm64/bin/php"
MYBIN="$LSV/mysql-8.4.0+2/bin/darwin-arm64/bin"
WPCLI=/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar
CORE="$HOME/Local Sites/sleeksearch-test/app/public"
SOCK="$E/m.sock"
[ ${#SOCK} -lt 100 ] || { echo "socket path too long (${#SOCK}): $SOCK"; exit 1; }
[ ! -e "$E/wp" ] || { echo "$E/wp already exists - tear down first"; exit 1; }
wp() { OBJC_DISABLE_INITIALIZE_FORK_SAFETY=YES "$PHP" -d memory_limit=512M "$WPCLI" --path="$E/wp" "$@"; }

echo "== core"
mkdir -p "$E/wp" "$E/db"
rsync -a --exclude wp-content --exclude '*.txt' --exclude '*.sql' --exclude wp-config.php --exclude local-xdebuginfo.php "$CORE/" "$E/wp/"
mkdir -p "$E/wp/wp-content/plugins" "$E/wp/wp-content/themes" "$E/wp/wp-content/uploads"
cp -R "$CORE/wp-content/themes/twentytwentyfive" "$E/wp/wp-content/themes/"
ln -s "$REPO" "$E/wp/wp-content/plugins/heirloom-seo"

echo "== mysql"
"$MYBIN/mysqld" --no-defaults --initialize-insecure --datadir="$E/db" > "$E/mysqld-init.log" 2>&1
nohup "$MYBIN/mysqld" --no-defaults --datadir="$E/db" --socket="$SOCK" --skip-networking --mysqlx=OFF --pid-file="$E/m.pid" --log-error="$E/mysqld.err" > /dev/null 2>&1 &
for _ in $(seq 1 40); do [ -S "$SOCK" ] && break; sleep 0.5; done
[ -S "$SOCK" ] || { echo "mysqld did not start"; tail -20 "$E/mysqld.err"; exit 1; }
"$MYBIN/mysql" --no-defaults -S "$SOCK" -u root -e "CREATE DATABASE wp"

echo "== wp-config"
cat > "$E/wp/wp-config.php" <<CFG
<?php
define('DB_NAME', 'wp');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:$SOCK');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as \$k) define(\$k, 'heirloom-e2e-' . \$k);
\$table_prefix = 'wp_';
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', '$E/debug.log');
define('WP_DEBUG_DISPLAY', false);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('WP_ENVIRONMENT_TYPE', 'local');
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
CFG
[ "$(wp config get DB_HOST 2>/dev/null)" = "localhost:$SOCK" ] || { echo "wp-cli is not pointed at the scratch DB"; exit 1; }

echo "== install"
wp core install --url="http://localhost:$PORT" --title="Heirloom E2E" --admin_user=admin --admin_password="$(openssl rand -hex 12)" --admin_email=admin@example.test --skip-email
wp theme activate twentytwentyfive >/dev/null
wp plugin activate heirloom-seo

echo "== auth cookies"
cat > "$E/cookies.php" <<'PHPCK'
<?php
$exp = time() + 2 * DAY_IN_SECONDS;
$tok = WP_Session_Tokens::get_instance(1)->create($exp);
echo json_encode(['auth' => [AUTH_COOKIE, wp_generate_auth_cookie(1, $exp, 'auth', $tok)],
                  'logged_in' => [LOGGED_IN_COOKIE, wp_generate_auth_cookie(1, $exp, 'logged_in', $tok)]]);
PHPCK
wp eval-file "$E/cookies.php" > "$E/cookies.json"
echo "== ready: http://localhost:$PORT"
