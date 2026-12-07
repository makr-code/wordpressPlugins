#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
compose="$root/tests/e2e/compose.yml"
case "$(uname -s)" in
    MINGW*|MSYS*) compose="$(cygpath -w "$compose")"; export MSYS_NO_PATHCONV=1 ;;
esac
project="${THEMISDB_E2E_PROJECT:-}"
port="${THEMISDB_E2E_PORT:-18888}"
if [[ ! "$project" =~ ^themisdb-e2e-[a-z0-9-]+$ || ! "$port" =~ ^[0-9]{2,5}$ ]]; then
    echo "Set a unique THEMISDB_E2E_PROJECT beginning with themisdb-e2e- and a valid port." >&2
    exit 1
fi

label="com.docker.compose.project=$project"
if [[ -n "$(docker ps -aq --filter "label=$label")" ||
      -n "$(docker volume ls -q --filter "label=$label")" ||
      -n "$(docker network ls -q --filter "label=$label")" ]]; then
    echo "Refusing to reuse existing Compose resources for $project." >&2
    exit 1
fi

dc=(docker compose -p "$project" -f "$compose")
cleanup() {
    "${dc[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT

"${dc[@]}" up -d --quiet-pull ingress
[[ "$(docker network inspect "${project}_isolated" --format '{{.Internal}}')" == true ]]
"${dc[@]}" exec -T wordpress sh -c 'if curl -fsS --max-time 5 https://example.com >/dev/null 2>&1; then exit 1; fi'

ready=false
for _ in {1..60}; do
    if curl -fsS "http://127.0.0.1:$port/" >/dev/null &&
        "${dc[@]}" exec -T wordpress test -f /var/www/html/wp-config.php &&
        "${dc[@]}" exec -T wordpress test -f /var/www/html/wp-includes/version.php; then
        ready=true
        break
    fi
    sleep 1
done
if [[ "$ready" != true ]]; then
    echo "Isolated WordPress did not become ready." >&2
    exit 1
fi

wp() { "${dc[@]}" run --rm --no-deps -T cli wp "$@"; }
wp core install --url="http://127.0.0.1:$port" --title=ThemisDB-E2E \
    --admin_user=e2e-admin --admin_password=e2e-only-admin-password \
    --admin_email=e2e@example.invalid --skip-email
if [[ "${THEMISDB_E2E_ALL_PLUGINS:-0}" == 1 ]]; then
    "${dc[@]}" run --rm --no-deps -T --entrypoint sh cli -c '
        for main in $(find /source -mindepth 2 -maxdepth 2 -type f -name "*.php" \
            -exec grep -l "Plugin Name:" {} +); do
            source_dir="$(dirname "$main")"
            plugin_name="$(basename "$source_dir")"
            case "$plugin_name" in
                themisdb-order-request|themisdb-support-portal|themisdb-pulse) continue ;;
                themisdb-*|wordpress-integration-example) ;;
                *) continue ;;
            esac
            target="/var/www/html/wp-content/plugins/$plugin_name"
            if [ ! -e "$target" ]; then
                mkdir -p "$target"
                find "$source_dir" -mindepth 1 -maxdepth 1 \
                    ! -name node_modules ! -name tests ! -name .git \
                    -exec cp -R {} "$target/" \;
            fi
        done
    '
    wp plugin activate --all
else
    wp plugin activate themisdb-order-request themisdb-support-portal
fi
wp theme activate themisdb-pulse
wp rewrite structure '/%postname%/' --hard
wp eval-file /fixtures/setup.php
"${dc[@]}" exec -T wordpress php /var/www/html/wp-content/plugins/themisdb-support-portal/tests/integration-test.php /var/www/html/wp-load.php
"${dc[@]}" exec -T wordpress php /var/www/html/wp-content/plugins/themisdb-order-request/tests/payment-providers-wp.test.php /var/www/html/wp-load.php

cd "$root"
export THEMISDB_E2E_PROJECT="$project" THEMISDB_E2E_PORT="$port"
node --test tests/e2e/customer.test.cjs
