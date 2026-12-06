#!/usr/bin/env bash
# Starts the lab from scratch: secrets, nginx files (from server/nginx), WordPress, the plugin and sample content.
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
[[ "${1:-}" == --reset ]] && docker compose down -v --remove-orphans >/dev/null 2>&1 || true
if [[ ! -f .env ]]; then
  { echo "LAB_DB=$(openssl rand -hex 16)"; echo "LAB_ROOT=$(openssl rand -hex 16)"; echo "LAB_ADMIN=$(openssl rand -hex 12)"; } > .env
fi
# shellcheck source=/dev/null
. ./.env
mkdir -p .secret .nginx .esbuild
# esbuild for the minifier (npm package @esbuild/linux-x64 0.28.2), checked against the sha256 pinned in
# server/bin/wp-openspeed-minify before use.
ESB_SHA=e1698a3d5c6c0798fee4fd3b5cc816651f460c63d390a7a26ea4beb0b1884100
if [[ ! -f .esbuild/esbuild || $(sha256sum .esbuild/esbuild | cut -d' ' -f1) != "$ESB_SHA" ]]; then
  curl -fsSL https://registry.npmjs.org/@esbuild/linux-x64/-/linux-x64-0.28.2.tgz | tar -xzO package/bin/esbuild > .esbuild/esbuild
  [[ $(sha256sum .esbuild/esbuild | cut -d' ' -f1) == "$ESB_SHA" ]] || { echo "esbuild sha256 mismatch" >&2; exit 1; }
fi
docker compose up -d --wait db >/dev/null
docker compose up -d tools >/dev/null
for _ in $(seq 90); do docker compose exec -T tools sh -c 'command -v bash && command -v curl && command -v flock && command -v php && command -v setpriv && command -v docker' >/dev/null 2>&1 && break; sleep 2; done
# The project's own secret generator writes the nginx map and the secret file.
docker compose exec -T tools bash /opt/openspeed/bin/wp-openspeed-secret --nginx-dir /etc/wp-openspeed --secret-file /etc/wp-openspeed/refresh-secret >/dev/null
cp ../server/nginx/wp-openspeed-*.conf .nginx/
cp .secret/refresh-secret.map .nginx/refresh-secret.map
docker compose up -d --wait wordpress nginx cli >/dev/null
for _ in $(seq 60); do docker compose exec -T cli test -f /var/www/html/wp-config.php && break; sleep 2; done
wp() { docker compose exec -T cli wp "$@"; }
if ! wp core is-installed >/dev/null 2>&1; then
  wp core install --url=http://localhost:8090 --title="WP OpenSpeed lab" --admin_user=admin --admin_password="$LAB_ADMIN" \
    --admin_email=admin@example.test --skip-email >/dev/null
  wp rewrite structure '/%postname%/' >/dev/null
  IMG='<img src="/wp-includes/images/w-logo-blue.png" alt="">'
  BODY="<picture><source media=\"(max-width: 767px)\" srcset=\"/wp-includes/images/wpicons.png\"><img src=\"/wp-includes/images/w-logo-blue.png\" fetchpriority=\"high\" alt=\"banner\"></picture>$IMG$IMG$IMG<img class=\"skip-lazy\" src=\"/wp-includes/images/wpspin.gif\" alt=\"\"><iframe src=\"https://www.youtube-nocookie.com/embed/test\" width=\"560\" height=\"315\"></iframe>"
  for i in 1 2 3; do BODY="$BODY<div style=\"background-image:url(/wp-includes/images/xit.gif);min-height:10px\">bg$i</div>"; done
  wp post create --post_type=page --post_status=publish --post_title="Sample" --post_name=sample --post_content="$BODY" >/dev/null
  wp post create --post_type=post --post_status=publish --post_title="Hello post" --post_name=hello-post --post_content="<p>first version</p>" >/dev/null
fi
wp plugin activate wp-openspeed >/dev/null
wp config set OPENSPEED_REFRESH_SECRET "$(tr -d '\r\n' < .secret/refresh-secret)" >/dev/null
wp config set OPENSPEED_REFRESH_BASE http://nginx >/dev/null
# Minifier, server mode (php as the system user wp-openspeed-min inside tools): installed and prepared.
docker compose exec -T tools bash /opt/repo/server/bin/wp-openspeed-minify install /opt/esbuild/esbuild >/dev/null
docker compose exec -T tools bash /opt/repo/server/bin/wp-openspeed-minify prepare >/dev/null
# Critical CSS generator: the image (Chromium, about 1 GB; a minute the first time) and DATA_DIR/critical.
docker compose exec -T tools bash /opt/repo/server/bin/wp-openspeed-critical build /opt/repo/server/critical >/dev/null
docker compose exec -T tools bash /opt/repo/server/bin/wp-openspeed-critical prepare >/dev/null
echo "lab up: http://localhost:8090 (admin; password in tests/.env)"
