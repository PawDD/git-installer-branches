#!/usr/bin/env bash
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/.." && pwd)"
run_id="shgi-test-$(date +%s)-${RANDOM}"
image="${SHGI_WP_IMAGE:-wordpress:php8.2-apache}"
cleanup() {
  docker rm -f "${run_id}-wp" "${run_id}-db" >/dev/null 2>&1 || true
  docker network rm "$run_id" >/dev/null 2>&1 || true
}
trap cleanup EXIT
export SHGI_DB_PASSWORD="$(openssl rand -hex 20)"
docker network create "$run_id" >/dev/null
docker run -d --name "${run_id}-db" --network "$run_id" --network-alias database \
  -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=wordpress \
  -e MARIADB_USER=wordpress -e MARIADB_PASSWORD="$SHGI_DB_PASSWORD" mariadb:11.4 >/dev/null
docker run --name "${run_id}-wp" --network "$run_id" \
  -v "$repo_dir:/plugin-src:ro" -e SHGI_DB_PASSWORD -e SHGI_WP_VERSION="${SHGI_WP_VERSION:-}" \
  --entrypoint bash "$image" -c '
    set -e
    if [[ -n "${SHGI_WP_VERSION:-}" ]]; then
      [[ "$SHGI_WP_VERSION" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]
      curl -fsSL "https://wordpress.org/wordpress-${SHGI_WP_VERSION}.tar.gz" | tar -xz -C /tmp
    else
      cp -a /usr/src/wordpress /tmp/wordpress
    fi
    mkdir -p /tmp/wordpress/wp-content/plugins/git-installer
    cp -a /plugin-src/src /plugin-src/assets /plugin-src/public /plugin-src/git-installer.php /tmp/wordpress/wp-content/plugins/git-installer/
    php /plugin-src/tests/integration/install.php
    php /plugin-src/tests/integration/wordpress.php
  '
