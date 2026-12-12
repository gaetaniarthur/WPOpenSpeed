#!/usr/bin/env bash
# Exercise image loss, source pinning and recovery on a temporary tree without a Docker daemon.
set -euo pipefail
bin=$(cd "$(dirname "$0")/../server/bin" && pwd)/wp-openspeed-critical
source_tree=$(dirname "$bin")/../critical
t=$(mktemp -d)
trap 'rm -rf -- "$t"' EXIT
export T="$t" LIB_DIR="$t/lib" DATA_DIR="$t/data" SITE_URL="https://example.invalid"
export OPENSPEED_CONF="$t/no-conf" CRITICAL_UID=64991 MIN_UID=64990
export CRITICAL_SOURCE="$t/source" CRITICAL_BATCH_SIZE=17 CRITICAL_TIMEOUT=120
unset CHROMIUM_VERSION CRITICAL_COOLIFY WP_CONTAINER DOCKER_CONTAINER CRITICAL_DATA_MOUNT
mkdir -p "$LIB_DIR" "$DATA_DIR/critical" "$CRITICAL_SOURCE" "$t/bin"
for name in Dockerfile package.json package-lock.json wp-openspeed-critical.mjs; do cp "$source_tree/$name" "$CRITICAL_SOURCE/"; done
REAL_STAT=$(command -v stat)
export REAL_STAT
export PATH="$t/bin:$PATH"
cat > "$t/bin/docker" <<'DOCKER'
#!/usr/bin/env bash
set -eu
case "$1" in
  image) [[ -e $T/image ]] || exit 1; echo 123 ;;
  build) echo "$*" >> "$T/builds"; [[ ! -f $T/build-error ]] || exit 1; touch "$T/image" ;;
  run) echo "$*" >> "$T/runs"; exit "${RUN_STATUS:-0}" ;;
  *) exit 99 ;;
esac
DOCKER
cat > "$t/bin/stat" <<'STAT'
#!/usr/bin/env bash
if [[ "$2" == '%u:%a' ]]; then
  if [[ "$3" == "$DATA_DIR" ]]; then echo "${ROOT_MODE:-0:755}"; else echo "${MODE:-64991:755}"; fi
else exec "$REAL_STAT" "$@"; fi
STAT
cat > "$t/bin/logger" <<'LOGGER'
#!/usr/bin/env bash
echo "$*" >> "$T/log"
LOGGER
printf '#!/usr/bin/env bash\necho 0\n' > "$t/bin/id"
printf '#!/usr/bin/env bash\nexit 0\n' > "$t/bin/install"
chmod +x "$t"/bin/*
check() {
  local want=$1 rc=0
  shift
  bash "$bin" "$@" > "$t/out" 2>&1 || rc=$?
  if [[ $want != "$rc" ]]; then cat "$t/out" >&2; echo "expected $want got $rc for $*" >&2; exit 1; fi
}
check 1 ready
check 0 build "$CRITICAL_SOURCE"
default_tag=$(cat "$LIB_DIR/critical-image")
grep -qx 'LABEL wp-openspeed.keep="1"' "$CRITICAL_SOURCE/Dockerfile"
if grep -q 'coolify.managed' "$t/builds" "$CRITICAL_SOURCE/Dockerfile"; then exit 1; fi
check 0 ready
MODE=33:755 check 2 ready
MODE=64991:555 check 2 ready
ROOT_MODE=0:700 check 2 ready
rm "$t/image"
check 2 ready
touch "$t/build-error"
check 1 generate
check 1 generate
check 1 generate
check 1 generate
[[ $(wc -l < "$t/builds") == 2 && $(grep -c 'ALERT' "$t/log") == 1 ]]
rm "$t/build-error"
touch -t 200001010000 "$LIB_DIR/critical-last-rebuild"
printf '\n' >> "$CRITICAL_SOURCE/package.json"
check 1 generate
[[ $(wc -l < "$t/builds") == 2 ]]
cp "$source_tree/package.json" "$CRITICAL_SOURCE/"
RUN_STATUS=4 check 4 generate
[[ -s $LIB_DIR/critical-failures ]]
if grep -q 'recovered' "$t/log"; then exit 1; fi
check 0 ready
check 0 generate
[[ $(wc -l < "$t/builds") == 3 && $(grep -c 'recovered' "$t/log") == 1 ]]
# Success must not reset the hourly limit if the image disappears again.
rm "$t/image"
check 1 generate
[[ $(wc -l < "$t/builds") == 3 ]]
touch "$t/image"
check 0 generate
grep -q -- '--pull never' "$t/runs"
grep -q 'CRITICAL_TIMEOUT=120 .*CRITICAL_BATCH_SIZE=17' "$t/runs"
RUN_STATUS=4 check 4 generate
[[ ! -e $LIB_DIR/critical-failures ]]
CRITICAL_COOLIFY=invalid check 1 build "$CRITICAL_SOURCE"
CRITICAL_COOLIFY=1 check 0 build "$CRITICAL_SOURCE"
coolify_tag=$(cat "$LIB_DIR/critical-image")
[[ "$coolify_tag" != "$default_tag" && $(wc -l < "$t/builds") == 4 ]]
[[ $(tail -1 "$t/builds") == *'--label coolify.managed=true'* ]]
rm "$t/image"
touch -t 200001010000 "$LIB_DIR/critical-last-rebuild"
check 1 generate
[[ $(wc -l < "$t/builds") == 4 ]]
CRITICAL_COOLIFY=1 check 0 generate
[[ $(cat "$LIB_DIR/critical-image") == "$coolify_tag" && $(wc -l < "$t/builds") == 5 ]]
[[ $(tail -1 "$t/builds") == *'--label coolify.managed=true'* ]]
echo "PASS: readiness, permissions, pinned rebuild, cooldown, alert, recovery, resume, retention"
