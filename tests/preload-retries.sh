#!/usr/bin/env bash
# shellcheck disable=SC2016,SC2034  # check() evaluates its first argument later, on purpose
# Deterministic test of the real preload job with a fake clock, fake curl and fake user switch (no network).
# Runs as root in a throwaway container (tests/up.sh starts one: docker compose exec -T tools bash /opt/openspeed/tests/preload-retries.sh).
# Covers: growing waits and the limit of five attempts, a new request after the limit, the scheduled refresh opening a
# new cycle, recovery, sitemap 302, nothing refreshed, answers from the old cache (wrong secret), interrupted attempts
# and "only HTML counts as a refreshed page".
set -euo pipefail
preload=$(cd "$(dirname "$0")/../server/bin" && pwd)/wp-openspeed-preload
dir=$(mktemp -d); trap 'rm -rf "$dir"' EXIT
export T=$dir PATH="$dir:$PATH"
export DATA_DIR="$dir/data" LOCK_FILE="$dir/lock" SECRET_FILE="$dir/secret" QUEUE_DIR="$dir/queue"
export SITE_URL=http://lab.invalid ORIGIN=http://nginx.invalid OPENSPEED_CONF=/nonexistent WEB_USER=33:33
export CRITICAL_BIN="$dir/critical" MINIFY_BIN="$dir/minify" DELAY=0
printf 'test-secret\n' > "$dir/secret"; mkdir -p "$dir/queue"; touch "$dir/generations" "$dir/preloads"
cat > "$dir/date" <<'SH'
#!/bin/sh
if [ "$1" = +%s ]; then cat "$T/now"; else exec /bin/date "$@"; fi
SH
# The web server user switch: the request script sees a request while "$T/click" exists; rm consumes it.
cat > "$dir/setpriv" <<'SH'
#!/bin/sh
while [ "$#" -gt 0 ]; do case "$1" in --*) shift;; *) break;; esac; done
if [ -f "$T/click" ]; then
  case "$1" in sh) echo "request: new click";; rm) rm -f "$T/click";; esac
fi
exit 0
SH
cat > "$dir/curl" <<'SH'
#!/bin/sh
out=/dev/null; hdr=
while [ "$#" -gt 1 ]; do
  case "$1" in -o) out=$2; shift;; -D) hdr=$2; shift;; -H|-A|-m|-w) shift;; esac
  shift
done
case "$1" in */sitemap_index.xml|*/wp-sitemap.xml) code=$(cat "$T/sitemap");; *) code=$(cat "$T/page")
  # Interrupted before the first page request.
  if [ -f "$T/kill" ]; then kill -9 "$TEST_PRELOAD_PID"; exit 137; fi
  echo preload >> "$T/preloads";; esac
if [ -f "$T/index.xml" ]; then
  case "$1" in
    */sitemap_index.xml|*/wp-sitemap.xml) cat "$T/index.xml" > "$out";;
    */child.xml) cat "$T/child.xml" > "$out";;
    *) : > "$out";;
  esac
  if [ -n "$hdr" ]; then echo "$1" >> "$T/seen"; fi
else
  : > "$out"
fi
if [ -n "$hdr" ]; then
  printf 'Content-Type: %s\r\n' "$(cat "$T/type" 2>/dev/null || echo 'text/html; charset=UTF-8')" > "$hdr"
  if [ -f "$T/cache" ]; then printf 'X-OpenSpeed-Cache: %s\r\n' "$(cat "$T/cache")" >> "$hdr"; fi
fi
printf '%s' "$code"
SH
cat > "$dir/minify" <<'SH'
#!/bin/sh
case "$1" in ready) exit 0;; generate) echo gen >> "$T/generations";; esac
SH
printf '#!/bin/sh\nexit 0\n' > "$dir/sleep"; cp "$dir/sleep" "$dir/logger"
chmod 755 "$dir"/{curl,date,setpriv,minify,logger,sleep}
run() {
  local rc=0
  echo "$1" > "$dir/now"
  (export TEST_PRELOAD_PID="$BASHPID"; exec bash "$preload" "$2") || rc=$?
  # A killed job's worker may still hold the inherited lock when the simulated next tick starts.
  if (( rc == 137 )); then flock -w 5 "$LOCK_FILE" true || exit 1; fi
  return "$rc"
}
must_fail() { if run "$@"; then echo "expected a failed refresh at $1" >&2; exit 1; fi; }
# Preload runs: one per attempt that reached the page list (the fake sitemap is empty, so only "/").
counts() { [[ $(wc -l < "$dir/preloads") -eq $1 && $(wc -l < "$dir/generations") -eq $2 ]] || { echo "counts: $(wc -l < "$dir/preloads") preloads, $(wc -l < "$dir/generations") generations (expected $1 $2)" >&2; exit 1; }; }
status=$DATA_DIR/status/status.json
pending=$DATA_DIR/status/renewal-pending
attempts=$DATA_DIR/status/attempts
newreq=$DATA_DIR/status/new-request
running=$DATA_DIR/status/in-progress
check() { if ! eval "$1"; then echo "FAILED: $1" >&2; exit 1; fi; echo "ok   $2"; }

echo 503 > "$dir/sitemap"; echo 503 > "$dir/page"
must_fail 10000 all
check '[[ $(cat "$attempts") == "1 10060 10000" ]]' "transport/sitemap failure: next attempt in 1 min"
run 10059 if-requested; counts 0 1
echo 404 > "$dir/sitemap"
must_fail 10060 if-requested
check '[[ $(cat "$attempts") == "2 10360 10060" ]]' "page error: 5 min"
for t in 10120 10180 10240 10300; do run "$t" if-requested; done
counts 1 2
must_fail 10360 if-requested
check '[[ $(cat "$attempts") == "3 11260 10360" ]]' "third failure: 15 min"
run 11259 if-requested; counts 2 3
must_fail 11260 if-requested
check '[[ $(cat "$attempts") == "4 14860 11260" ]]' "fourth failure: 60 min"
run 14859 if-requested; counts 3 4
must_fail 14860 if-requested
check '[[ -s $pending && $(cat "$attempts") == "5 14860 14860" ]] && grep -q "scheduled full refresh" "$status"' "after five failures: only the scheduled refresh or a new request"
touch "$dir/click"
run 14920 if-requested; counts 4 5
check '[[ ! -e $dir/click && $(cat "$pending") == "new click" && -s $newreq ]]' "a new request is taken and waits 5 min after the last failure"
run 15159 if-requested; counts 4 5
must_fail 15160 if-requested; counts 5 6
check '[[ $(cat "$attempts") == "6 15160 15160" && ! -e $newreq ]]' "the new request gets exactly one attempt"
for t in 15460 18000 38799; do run "$t" if-requested; done
counts 5 6
must_fail 38800 all; counts 6 7
check '[[ $(cat "$attempts") == "1 39100 38800" ]]' "the scheduled refresh opens a new cycle"
run 39099 if-requested; counts 6 7
echo 200 > "$dir/page"
run 39100 if-requested; counts 7 9
check '[[ ! -e $attempts && ! -e $pending ]] && grep -q "\"state\":\"ok\"" "$status"' "recovery: done, pending cleared"
echo 302 > "$dir/sitemap"
must_fail 68000 all
check '[[ -s $pending && $(cat "$attempts") == "1 68060 68000" ]]' "sitemap 302 is a failure, not 'no sitemap'"
echo 404 > "$dir/sitemap"; echo 403 > "$dir/page"
must_fail 68060 if-requested
check 'grep -q "\"state\":\"failed\".*\"refreshed\":0,\"errors\":0,\"omitted\":1" "$status" && grep -q "no HTML page answered 200" "$status"' "nothing refreshed (403 home, no sitemap) is a failure"
echo 200 > "$dir/page"
run 68360 if-requested
check '[[ ! -e $attempts && ! -e $pending ]]' "HTML back: done"
echo HIT > "$dir/cache"
must_fail 90000 all
check 'grep -q "came from the old cache" "$status" && [[ -s $pending && $(cat "$attempts") == "1 90300 90000" ]]' "answers from the old cache (wrong secret) fail and keep the refresh pending"
rm -f "$dir/cache"
run 90300 if-requested
check 'grep -q "\"state\":\"ok\"" "$status" && [[ ! -e $pending ]]' "secret fixed: the timer finishes on its own"
echo 'application/vnd.google-earth.kml+xml' > "$dir/type"
must_fail 91000 all
check 'grep -q "no HTML page answered 200" "$status"' "a 200 that is not HTML does not count"
echo 'text/html-example' > "$dir/type"
must_fail "$(cut -d' ' -f2 "$attempts")" if-requested
check 'grep -q "no HTML page answered 200" "$status"' "a subtype like text/html-example does not count"
echo 'text/html' > "$dir/type"
run "$(cut -d' ' -f2 "$attempts")" if-requested
check 'grep -q "\"state\":\"ok\"" "$status"' "text/html without parameters counts"
rm -f "$dir/type"
# Interrupted manual attempt (after five failures): recorded as a failure, then the same request finishes.
exhaust() {
  local t=$1; echo 503 > "$dir/page"; must_fail "$t" all
  for _ in 1 2 3 4; do t=$(cut -d' ' -f2 "$attempts"); must_fail "$t" if-requested; done
  [[ $(cut -d' ' -f1 "$attempts") == 5 ]]
}
exhaust 100000; u=$(cut -d' ' -f3 "$attempts")
echo 200 > "$dir/page"; touch "$dir/click" "$dir/kill"
run $((u + 300)) if-requested || true
check '[[ -e $running && $(cut -d" " -f2 "$newreq") == 1 && -s $pending ]]' "manual attempt killed before the first request"
rm -f "$dir/kill"
run $((u + 360)) if-requested
check 'grep -q "\"state\":\"failed\"" "$status" && grep -q "interrupted" "$status" && [[ ! -e $running && -s $newreq ]]' "the interruption is recorded; the panel leaves 'running'"
p=$(wc -l < "$dir/preloads")
run $((u + 659)) if-requested
check '[[ $(wc -l < "$dir/preloads") -eq $p ]]' "and the 5-minute wait is kept"
run $((u + 660)) if-requested
check '[[ ! -e $pending && ! -e $newreq && ! -e $attempts ]] && grep -q "\"state\":\"ok\"" "$status"' "the same request gets a second chance and finishes"
exhaust 200000; u=$(cut -d' ' -f3 "$attempts")
touch "$dir/click" "$dir/kill"
run $((u + 300)) if-requested || true
run $((u + 360)) if-requested; u=$(cut -d' ' -f3 "$attempts")
run $((u + 300)) if-requested || true
run $((u + 360)) if-requested
check '[[ ! -e $newreq && -s $pending && ! -e $running ]]' "interrupted twice: the request is dropped"
p=$(wc -l < "$dir/preloads")
for t in 600 3600 7200; do run $((u + t)) if-requested; done
check '[[ $(wc -l < "$dir/preloads") -eq $p ]]' "no loop: nothing until a new request or the scheduled refresh"
rm -f "$dir/kill"

echo 200 > "$dir/page"
echo 200 > "$dir/sitemap"
echo '<html><body>Not a sitemap</body></html>' > "$dir/index.xml"
must_fail 300000 all
[[ -s $pending ]]
echo '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="/map.xsl"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>http://lab.invalid/child.xml</loc></sitemap></sitemapindex>' > "$dir/index.xml"
for body in '<urlset><url><loc>/a/</loc></url>' '<urlset><url></url></urlset>' '<urlset><url><loc>/a/</loc></url></urlset' '<html/>' '<urlset><url><loc>https://other.invalid/a/</loc></url></urlset>'; do
  echo "$body" > "$dir/child.xml"
  must_fail 301000 all
  [[ -s $pending ]]
done
echo '<urlset />' > "$dir/child.xml"
run 302000 all
[[ ! -e $pending ]]
echo '<urlset><url><loc><![CDATA[http://lab.invalid/a/]]></loc><image:image><image:loc>https://cdn.invalid/image.png</image:loc></image:image></url><url><loc>/b/</loc></url><url><loc>/c/</loc></url></urlset>' > "$dir/child.xml"
: > "$dir/seen"
export MAX_URLS=3
run 303000 all
check '[[ -s $pending && -s $DATA_DIR/status/preload-cursor ]] && grep -q "\"state\":\"partial\".*\"sitemaps\":2,\"remaining\":2" "$status"' "partial inventory is resumable"
touch "$dir/click"
run 303060 if-requested
check '[[ ! -e $pending && -e $dir/click ]] && grep -q "\"refreshed\":5" "$status" && [[ $(wc -l < "$dir/seen") -eq 5 ]]' "second batch finishes, preserving a new request"
for p in a b c; do grep -q "/$p/$" "$dir/seen"; done
run 303120 if-requested
: > "$dir/seen"
echo '<urlset><url><loc>/new/</loc></url></urlset>' > "$dir/child.xml"
run 303180 if-requested
check '[[ ! -e $pending ]] && grep -q "/new/$" "$dir/seen" && ! grep -q "/b/$" "$dir/seen"' "inventory change restarts without obsolete pages"
echo 404 > "$dir/sitemap"
rm -f "$dir/index.xml"
cat > "$dir/critical" <<'SH'
#!/bin/sh
case "$1" in ready) exit 2;; generate) exit "$(cat "$T/result")";; esac
SH
chmod 755 "$dir/critical"
export CRITICAL_BIN="$dir/critical"
echo 4 > "$dir/result"
run 304000 all
check 'grep -q "\"critical\":\"partial\"" "$status" && [[ -s $DATA_DIR/status/critical-batch ]]' "managed but not ready, resumed as a batch"
echo 0 > "$dir/result"
run 304060 if-requested
check '[[ ! -e $DATA_DIR/status/critical-pending && -s $pending ]]' "last batch requests a refresh on the next tick"
echo 4 > "$dir/result"
run 304120 if-requested
check '[[ ! -e $pending && ! -e $DATA_DIR/status/critical-pending ]]' "recovery warms the cache without starting another generation"
echo "preload-retries: all checks passed"
