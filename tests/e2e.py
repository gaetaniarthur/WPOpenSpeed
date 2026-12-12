"""WP OpenSpeed end-to-end tests (lab: tests/up.sh). Usage: python -I tests/e2e.py"""
import html as H
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

BASE = "http://localhost:8090"
LAB = os.path.dirname(os.path.abspath(__file__))
ENV = dict(l.strip().split("=", 1) for l in open(os.path.join(LAB, ".env")) if "=" in l)
SECRET = open(os.path.join(LAB, ".secret", "refresh-secret")).read().strip()
os.environ["MSYS_NO_PATHCONV"] = "1"
PANEL = "/wp-admin/admin.php?page=wp-openspeed"
failures = []


def ok(cond, name):
    print(("PASS " if cond else "FAIL ") + name)
    if not cond:
        failures.append(name)


def dc(*args, service="cli", user=None):
    cmd = ["docker", "compose", "exec", "-T"] + (["-u", user] if user else []) + [service] + list(args)
    return subprocess.run(cmd, cwd=LAB, capture_output=True, text=True)


def wp(*args, user=None):
    r = dc("wp", *([f"--user={user}"] if user else []), *args)
    if args and args[0] == "config":
        time.sleep(3)   # opcache revalidates wp-config.php every 2 s
    return r.stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class Session:
    def __init__(self, login=False):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())
        if login:
            self.req("/wp-login.php")
            self.req("/wp-login.php", {"log": "admin", "pwd": ENV["LAB_ADMIN"], "wp-submit": "Log In", "testcookie": "1"})
            assert any(c.name.startswith("wordpress_logged_in") for c in self.jar), "login failed"

    def req(self, path, data=None, headers=None, method=None):
        body = urllib.parse.urlencode(data).encode() if isinstance(data, dict) else data
        r = urllib.request.Request(BASE + path, data=body, headers=headers or {}, method=method)
        try:
            with self.op.open(r, timeout=60) as f:
                return f.status, dict(f.headers), f.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            return e.code, dict(e.headers), e.read().decode("utf-8", "replace")


def get(path, headers=None, s=None):
    st, h, b = (s or Session()).req(path, headers=headers)
    return st, h.get("X-OpenSpeed-Cache", h.get("x-openspeed-cache", "")), b


def gen(body):
    m = re.search(r"<!--openspeed-gen:([^>]+)-->", body)
    return m.group(1) if m else None


def link(body, action):
    m = re.search(r'href="([^"]*admin-post\.php\?action=openspeed_' + action + r'[^"]*)"', body)
    return H.unescape(m.group(1)).replace(BASE, "") if m else None


def msg(headers):
    loc = headers.get("Location", "")
    return urllib.parse.parse_qs(urllib.parse.urlparse(loc).query).get("openspeed-msg", [""])[0]


STATUS_DIR = "/var/lib/wp-openspeed/status"
QUEUE = "/var/www/html/wp-content/uploads/wp-openspeed"
DOCKER_MODE = ["-e", "WP_CONTAINER=openspeed-lab-wordpress-1", "-e", "WEB_USER=33:33"]


def tools(*args, env=None):
    cmd = ["docker", "compose", "exec", "-T"] + (env or []) + ["tools"] + list(args)
    return subprocess.run(cmd, cwd=LAB, capture_output=True, text=True)


def preload(mode, env=None):
    r = tools("bash", "/opt/openspeed/bin/wp-openspeed-preload", mode, env=env)
    return r.returncode, (r.stdout + r.stderr).strip()


def status():
    try:
        return json.loads(tools("cat", STATUS_DIR + "/status.json").stdout)
    except ValueError:
        return {}


def as_www(cmd):
    """Runs a shell command as the web server user (uid 33) in the tools container (the "server")."""
    return tools("setpriv", "--reuid=33", "--regid=33", "--clear-groups", "sh", "-c", cmd)


def expire_wait():
    """Fake time: the next automatic attempt is due now (the failure count stays)."""
    tools("sh", "-c", f"f={STATUS_DIR}/attempts; [ -f $f ] && sed -i -E 's/^([0-9]+) [0-9]+ [0-9]+/\\1 0 0/' $f || true")


# ---------------------------------------------------------------- setup
wp("option", "delete", "openspeed_options")
wp("theme", "activate", "twentytwentyfive")   # a run that stopped midway may have left a test theme active
wp("config", "delete", "OPENSPEED_DISABLE")
wp("config", "set", "WP_DEBUG_LOG", "true", "--raw")
tools("sh", "-c", f"rm -f {QUEUE}/renew-all {QUEUE}/renew-all.taken {STATUS_DIR}/*")
preload("all")   # warm up with the current code

# ---------------------------------------------------------------- HTML optimizations
st, c, b = get("/sample/?fresh=" + str(time.time()))
ok(st == 200 and c == "BYPASS", "address with ? is never cached (BYPASS)")
ok(b.count('type="text/openspeed-delayed"') >= 4 and "data-openspeed-src=" in b, "scripts delayed until interaction (inline and external)")
ok("<script data-openspeed-nodelay>(function(){var E=" in b, "loader added once")
ok('<script type="application/ld+json">' in b, "JSON-LD left alone")
ok("<script data-openspeed-nodelay>window.openspeedKeep = 1;</script>" in b, "data-openspeed-nodelay opt-out respected")
ok(re.search(r'<script[^>]*src="[^"]*jquery(\.min)?\.js', b) is not None and not re.search(r'type="text/openspeed-delayed"[^>]*data-openspeed-src="[^"]*jquery(\.min)?\.js', b), "jQuery excluded from delay by default")
imgs = re.findall(r"<img\b[^>]*>", b)
ok(len(imgs) >= 5 and "loading=" not in imgs[0] and "loading=" not in imgs[1], "first two images load normally")
ok(all('loading="lazy"' in i for i in imgs[2:4]), "following images are lazy")
ok(all("loading=" not in i for i in imgs if "skip-lazy" in i), "skip-lazy class respected")
ok(re.search(r'<iframe src="https://www\.googletagmanager\.com/ns\.html[^>]*>', b) is not None, "hidden GTM noscript iframe is NOT lazy")
ok(re.search(r'<iframe loading="lazy" src="https://www\.youtube-nocookie', b) is not None, "video iframe is lazy")
ok(b.count("data-openspeed-bg=") == 1 and "IntersectionObserver" in b, "third inline background is lazy (first two are not)")
ok('media="(max-width: 767px)" fetchpriority="high"' in b and 'media="not all and (max-width: 767px)"' in b, "LCP preload per media query")
ok("wp-emoji" not in b and "s.w.org" not in b, "emoji script removed")

# ---------------------------------------------------------------- page cache rules
get("/sample/")
st, c, b1 = get("/sample/")
st, c2, b2 = get("/sample/")
ok(c == "HIT" and c2 == "HIT" and gen(b1) == gen(b2), "anonymous GET is cached (HIT, same render)")
st, c, _ = get("/sample/", {"Cookie": "wordpress_logged_in_x=1"})
ok(c == "BYPASS", "logged-in cookie bypasses the cache")
st, h, _ = Session().req("/sample/", {"a": "1"})
ok(h.get("X-OpenSpeed-Cache") in ("BYPASS", None, "") or h.get("X-OpenSpeed-Cache") != "HIT", "POST is never served from cache")
st, c, _ = get("/wp-login.php")
ok(c in ("BYPASS", ""), "login page not cached")
st, c, b3 = get("/sample/", {"X-OpenSpeed-Refresh": "wrong-secret-value"})
ok(c == "HIT" and gen(b3) == gen(b1), "wrong secret does not refresh")
st, c, b4 = get("/sample/", {"X-OpenSpeed-Refresh": SECRET})
ok(c == "BYPASS" and gen(b4) != gen(b1) and "<!--openspeed-hdr:none-->" in b4, "right secret refreshes, and the header never reaches PHP")
st, c, b5 = get("/sample/")
ok(c == "HIT" and gen(b5) == gen(b4), "refreshed copy is now served from cache")
st, _, _ = get("/wp-content/uploads/wp-openspeed/ping.txt")
ok(st == 403, "request folder denied by nginx (403)")

# ---------------------------------------------------------------- refresh on save (plugin -> nginx)
get("/hello-post/")
st, c, before = get("/hello-post/")
pid = wp("post", "list", "--post_type=post", "--name=hello-post", "--field=ID")
wp("post", "update", pid, "--post_content=<p>second version</p>")
time.sleep(2)
st, c, after = get("/hello-post/")
ok("second version" in after and c == "HIT", "saving a post refreshes its cached page right away")
st, c, home = get("/")
ok(c == "HIT", "home page refreshed and cached after the save")

# ---------------------------------------------------------------- admin panel (English and Portuguese)
adm = Session(login=True)
st, _, p = adm.req(PANEL)
ok(st == 200 and "Server setup" in p and "Page cache" in p, "panel opens (English)")
ok(re.search(r"nginx page cache answers:\s*<span class=\"ls-ok\">yes", p) is not None, "panel detects the nginx cache")
ok(re.search(r"OPENSPEED_REFRESH_SECRET\):\s*<span class=\"ls-ok\">set", p) is not None, "panel sees the refresh secret")
ok("blocked to the public" in p, "panel confirms the request folder is not public")
ok('id="wp-admin-bar-wp-openspeed"' in p or "id='wp-admin-bar-wp-openspeed'" in p, "Cache menu in the admin bar")
uid = wp("user", "get", "admin", "--field=ID")
wp("user", "meta", "update", uid, "locale", "pt_BR")
st, _, pt = adm.req(PANEL)
ok("Configuração do servidor" in pt and "Cache de página" in pt and "Salvar configurações" in pt, "panel in Portuguese (pt_BR)")
wp("user", "meta", "delete", uid, "locale")

# purge all -> request file -> preload job
st, h, _ = adm.req(link(p, "all"))
ok(st == 302 and msg(h) == "all", "Purge all records a request")
ok(dc("test", "-s", "/var/www/html/wp-content/uploads/wp-openspeed/renew-all", service="tools").returncode == 0, "request file written")
st, h, _ = adm.req(link(p, "all"))
ok(msg(h) == "wait", "repeated within 30 s is ignored")
rc, out = preload("if-requested")
ok(rc == 0 and re.search(r"refreshed=(\d+) errors=0", out) is not None and int(re.search(r"refreshed=(\d+)", out).group(1)) >= 3, f"preload job serves the request ({out})")
ok(dc("test", "-s", "/var/www/html/wp-content/uploads/wp-openspeed/renew-all", service="tools").returncode != 0, "request consumed")
rc, out2 = preload("if-requested")
ok(rc == 0 and out2 == "", "nothing to do when there is no request")
st_ = status()
ok(st_.get("state") == "ok" and st_.get("errors") == 0, "status.json written for the panel (DATA_DIR/status)")
st, _, p = adm.req(PANEL)
ok("pages, 0 errors" in p, "panel shows the last full refresh")
ok(SECRET not in dc("sh", "-c", "ls /tmp", service="tools").stdout, "no secret left in temporary files")

# refresh one URL from the panel and from the row action
form = dict(re.findall(r'name="([^"]+)" value="([^"]*)"', re.search(r'(<form[^>]*>(?:(?!</form>).)*name="action" value="openspeed_url".*?</form>)', p, re.S).group(1)))
form["url"] = "/sample/"
st, h, _ = adm.req("/wp-admin/admin-post.php", form)
ok(msg(h) == "url", "refresh one page from the panel")
form["url"] = "https://evil.example/x"
st, h, _ = adm.req("/wp-admin/admin-post.php", form)
ok(msg(h) == "url-bad", "foreign address refused")
st, _, lst = adm.req("/wp-admin/edit.php?post_type=page")
ok("Refresh cache" in lst, "row action in the pages list")

# settings: toggles, regex validation, defaults
def save(**over):
    st, _, pg = adm.req(PANEL)
    blk = re.search(r'(<form[^>]*>(?:(?!</form>).)*name="action" value="openspeed_options".*?</form>)', pg, re.S).group(1)
    f = {k: v for k, v in re.findall(r'<input type="hidden"[^>]*name="([^"]+)" value="([^"]*)"', blk)}
    f.update({"delay_exclusions": "", "lazy_exclusions": "", "lazyload": "1", "preload_lcp": "1", "remove_emoji": "1", "limit_heartbeat": "1", "delay_js": "1"})
    f.update(over)
    f = {k: v for k, v in f.items() if v is not None}
    return adm.req("/wp-admin/admin-post.php", f)

st, h, _ = save(delay_js=None)
ok(msg(h) == "options", "save settings (delay off)")
st, c, b = get("/sample/?x=1")
ok('type="text/openspeed-delayed"' not in b, "delay off takes effect")
st, h, _ = save(delay_exclusions="#broken(")
ok(msg(h) == "regex", "invalid regular expression refused")
st, h, _ = adm.req(link(adm.req(PANEL)[2], "defaults"))
ok(msg(h) == "defaults" and wp("option", "get", "openspeed_options") == "", "restore defaults")
st, c, b = get("/sample/?x=2")
ok('type="text/openspeed-delayed"' in b, "defaults delay scripts again")

# missing image dimensions (off by default)
dc("sh", "-c", "mkdir -p /var/www/html/wp-content/uploads/openspeed-dim && php -r '$p=\"\\x89PNG\\r\\n\\x1a\\n\".pack(\"N\",13).\"IHDR\".pack(\"NN\",640,360).\"\\x08\\x06\\0\\0\\0\".pack(\"N\",0).pack(\"N\",0).\"IEND\".pack(\"N\",0); file_put_contents(\"/var/www/html/wp-content/uploads/openspeed-dim/w.png\",$p);'")
DIM_BODY = ('<img class="skip-lazy" src="/wp-content/uploads/openspeed-dim/w.png" alt="w"><img width="320" src="/wp-content/uploads/openspeed-dim/w.png" alt="h">'
            '<img src="https://elsewhere.example/w.png" alt="x"><img width="10" height="10" src="/wp-content/uploads/openspeed-dim/w.png" alt="k">')
wp("post", "create", "--post_type=page", "--post_status=publish", "--post_title=Dimensions", "--post_name=dimensions-test", f"--post_content={DIM_BODY}")
st, c, b = get("/dimensions-test/?x=1")
ok(st == 200 and 'width="640"' not in b and 'height="180"' not in b, "image dimensions off by default")
st, h, _ = save(image_dimensions="1")
st, c, b = get("/dimensions-test/?x=2")
def tag(alt):
    m = re.search(r'<img[^>]*alt="' + alt + r'"[^>]*>', b)
    return m.group(0) if m else ""
ok('width="640"' in tag("w") and 'height="360"' in tag("w") and 'width="320"' in tag("h") and 'height="180"' in tag("h")
   and tag("x") != "" and "width=" not in tag("x") and "height=" not in tag("x") and tag("k").count("width=") == 1 and 'height="10"' in tag("k"), "image dimensions: missing ones read from the file, the other from the ratio, external and complete tags left alone")
st, h, _ = adm.req(link(adm.req(PANEL)[2], "defaults"))
wp("post", "delete", wp("post", "list", "--post_type=page", "--name=dimensions-test", "--field=ID"), "--force")
dc("rm", "-rf", "/var/www/html/wp-content/uploads/openspeed-dim")

# preview and off switches
st, _, b = adm.req("/sample/?openspeed-preview=1")
ok('type="text/openspeed-delayed"' in b, "admin preview shows the optimized page")
st, _, b = adm.req("/sample/")
ok('type="text/openspeed-delayed"' not in b, "logged-in admin sees the page without optimization")
st, c, b = get("/sample/?openspeed-off=1")
ok('type="text/openspeed-delayed"' not in b, "?openspeed-off=1 shows the page without optimization")
st, c, b = get("/sample/?openspeed-preview=1")
ok('type="text/openspeed-delayed"' in b, "preview parameter does nothing special for visitors")
wp("config", "set", "OPENSPEED_DISABLE", "true", "--raw")
st, c, b = get("/sample/?x=3")
ok('type="text/openspeed-delayed"' not in b, "OPENSPEED_DISABLE turns optimization off")
wp("config", "delete", "OPENSPEED_DISABLE")
wp("config", "set", "WP_DEBUG_LOG", "true", "--raw")

# permissions and nonces
st, h, _ = Session().req("/wp-admin/admin-post.php?action=openspeed_all")
ok(st in (302, 400, 403) and not os.path.exists("never"), "anonymous cannot call actions")
wp("user", "create", "ed", "ed@example.test", "--role=editor", "--user_pass=" + ENV["LAB_ADMIN"])
ed = Session.__new__(Session); Session.__init__(ed)
ed.req("/wp-login.php"); ed.req("/wp-login.php", {"log": "ed", "pwd": ENV["LAB_ADMIN"], "wp-submit": "Log In", "testcookie": "1"})
st, _, _ = ed.req(PANEL)
ok(st in (403, 500) or "not allowed" in _, "editor has no access to the panel")
st, h, b = adm.req("/wp-admin/admin-post.php?action=openspeed_all")
ok(st == 403 or "link you followed has expired" in b, "action without nonce refused")
wp("user", "delete", "ed", "--yes")

# ---------------------------------------------------------------- job state: written by root, read by WordPress
perm = tools("sh", "-c", "stat -c '%U %a' /var/lib/wp-openspeed /var/lib/wp-openspeed/status /var/lib/wp-openspeed/status/status.json").stdout.split()
ok(perm == ["root", "755", "root", "755", "root", "644"], f"DATA_DIR, status/ and status.json: root 755/755/644 ({perm})")
ok(as_www("cat /var/lib/wp-openspeed/status/status.json >/dev/null").returncode == 0, "the web server user reads the state")
for c in ("touch /var/lib/wp-openspeed/status/x", "printf x >> /var/lib/wp-openspeed/status/status.json",
          "rm -f /var/lib/wp-openspeed/status/status.json", "mv /var/lib/wp-openspeed/status /var/lib/wp-openspeed/s2",
          "ln -s /etc /var/lib/wp-openspeed/s3", "printf x > /var/lib/wp-openspeed/status/renewal-pending"):
    ok(as_www(c).returncode != 0, "the web server user cannot: " + c)
ok("_data/wp-content" not in open(os.path.join(LAB, "..", "server", "bin", "wp-openspeed-preload")).read()
   and "chown --reference" not in open(os.path.join(LAB, "..", "server", "bin", "wp-openspeed-preload")).read(), "the preload job never chowns or writes in the WordPress tree")
# A request that is a symlink, made by the web server user, is read as that user: the target stays intact and the
# reason shown is generic.
as_www(f"printf 'synthetic-reason' > {QUEUE}/reason-test && ln -sf {QUEUE}/reason-test {QUEUE}/renew-all")
rc, out = preload("if-requested")
st_ = status()
ok(rc == 0 and st_.get("reason") == "request from WordPress" and st_.get("state") == "ok"
   and as_www(f"grep -qx synthetic-reason {QUEUE}/reason-test").returncode == 0, f"symlinked request: generic reason, target intact ({st_.get('reason')})")
as_www(f"rm -f {QUEUE}/reason-test")

# ---------------------------------------------------------------- failures are visible and retried
tools("sh", "-c", "printf wrong-secret-0123456789abcdef0123456789 > /tmp/wrong-secret")
wp("eval", "OpenSpeed::request_full_refresh('test: wrong secret');")
rc, out = preload("if-requested", env=["-e", "SECRET_FILE=/tmp/wrong-secret"])
st_ = status()
ok(rc != 0 and st_.get("state") == "failed" and "came from the old cache" in st_.get("detail", "")
   and tools("test", "-s", STATUS_DIR + "/renewal-pending").returncode == 0, f"wrong refresh secret: failed, refresh still pending ({st_.get('detail')})")
st, _, p = adm.req(PANEL)
ok("The last refresh did not finish" in p, "panel shows the refresh that did not finish")
rc, out = preload("if-requested")
ok(rc == 0 and out == "", "within the wait, the timer does nothing")
expire_wait()
rc, out = preload("if-requested")
ok(rc == 0 and status().get("state") == "ok" and tools("test", "-e", STATUS_DIR + "/renewal-pending").returncode != 0, "secret fixed: the next run finishes on its own")
st, _, p = adm.req(PANEL)
ok("The last refresh did not finish" not in p, "panel clean after recovery")

# ---------------------------------------------------------------- minification (server mode, then Docker mode)
T = "/var/www/html/wp-content/themes/openspeed-min-test"
dc("sh", "-c", f"mkdir -p {T}/css && printf '/*\\nTheme Name: OpenSpeed Min Test\\n*/\\n' > {T}/style.css"
   f" && printf '<!doctype html><html><head><?php wp_head(); ?></head><body>min<?php wp_footer(); ?></body></html>' > {T}/index.php"
   f" && printf '<?php add_action(\"wp_enqueue_scripts\", function () {{ wp_enqueue_style(\"t\", get_stylesheet_directory_uri() . \"/css/site.css\", [], \"1\"); wp_enqueue_script(\"t\", get_stylesheet_directory_uri() . \"/js/site.js\", [], \"1\", true); }});' > {T}/functions.php"
   f" && mkdir -p {T}/js && printf 'function  hello ( name ) {{\\n  return \"hi \" + name ;\\n}}\\nwindow.hello = hello ;\\n' > {T}/js/site.js")
def theme_css(version, color):
    dc("sh", "-c", f"printf '/* version {version} */\\nbody   {{   color : #{color} ;   }}\\n' > {T}/css/site.css")
theme_css("one", "111111")
previous_theme = wp("theme", "list", "--status=active", "--field=name")
wp("theme", "activate", "openspeed-min-test")
def copy_in(body, ext):
    m = re.search(r'/openspeed-min/wp-content/themes/openspeed-min-test/(?:css|js)/site\.[0-9a-f]{12}\.' + ext, body)
    return m.group(0) if m else None
st, h, _ = save(minify_css="1", minify_js="1")
ok(msg(h) == "options", "minification turned on in the panel")
rc, out = preload("if-requested")
ok(rc == 0 and "minify=ok" in out, f"preload job generates the copies ({out})")
st, c, b = get("/")
css1, js1 = copy_in(b, "css"), copy_in(b, "js")
st2, h2, body2 = Session().req(css1 or "/x")
ok(css1 and st2 == 200 and body2.strip() == "body{color:#111}" and "text/css" in h2.get("Content-Type", ""), f"cached page uses the minified CSS ({css1}, {body2!r})")
st3, _, body3 = Session().req(js1 or "/x")
ok(js1 and st3 == 200 and "hello" in body3 and len(body3.strip()) < 70, f"and the minified JS ({js1})")
ok(Session().req("/openspeed-min/../manifest/manifest.json")[0] in (400, 403, 404) and Session().req("/openspeed-min/x.php")[0] == 404, "manifest and non-CSS/JS paths are never served")
st, _, p = adm.req(PANEL)
ok("Minified CSS and JS" in p and re.search(r"Up to date:\s*<span class=\"ls-ok\">\d+ of \d+", p) is not None, "panel shows the copies")
# Simulate interrupted writes and same-size corruption without touching the source.
if css1:
    target = "/var/lib/wp-openspeed/public/" + css1.split("?")[0].split("/openspeed-min/")[1]
    for empty, command in [(True, ': > "$1"'), (False, 'tr "1" "9" < "$1" > "$1.bad" && mv "$1.bad" "$1"')]:
        r = tools("sh", "-c", command, "sh", target)
        ok(r.returncode == 0 and Session().req(css1)[2].strip() != "body{color:#111}", "copy corruption control")
        if empty:
            body = Session().req("/?size=check")[2]
            ok(copy_in(body, "css") is None and "openspeed-min-test/css/site.css?ver=1" in body, "truncated copy falls back to the original")
        r = tools("bash", "/opt/repo/server/bin/wp-openspeed-minify", "generate")
        ok(r.returncode == 0 and Session().req(css1)[2].strip() == "body{color:#111}", "repaired copy matches original minified bytes")
# Change -> panel button -> preload: the SAME cached page moves to the new copy; the old copy keeps its bytes.
theme_css("two", "222222")
st, h, _ = adm.req(link(adm.req(PANEL)[2], "minify"))
ok(msg(h) == "minify", "Rebuild the copies records a request")
rc, out = preload("if-requested")
st, c, b = get("/")
css2 = copy_in(b, "css")
ok(css2 and css2 != css1 and Session().req(css2)[2].strip() == "body{color:#222}", f"the same cached page moves to the new version ({css2})")
ok(Session().req(css1)[2].strip() == "body{color:#111}", "the previous version keeps the same bytes")
# Minifier broken: the preload still runs, the site keeps the originals, the panel says so; fixed: recovers alone.
tools("mv", "/usr/local/lib/wp-openspeed/esbuild", "/usr/local/lib/wp-openspeed/esbuild.off")
theme_css("three", "333333")
wp("eval", "OpenSpeed::request_full_refresh('test: broken minifier');")
rc, out = preload("if-requested")
st, c, b = get("/")
ok(status().get("minify") == "not-installed" or status().get("minify") == "failed", f"minifier missing: preload still done ({status().get('minify')})")
ok(copy_in(b, "css") is None and "openspeed-min-test/css/site.css?ver=1" in b, "changed file served as the original (never stale)")
tools("mv", "/usr/local/lib/wp-openspeed/esbuild.off", "/usr/local/lib/wp-openspeed/esbuild")
# Docker mode: the minifier runs in a throwaway container from the WordPress image; the request is read inside it.
r = tools("bash", "/opt/repo/server/bin/wp-openspeed-minify", "prepare", env=DOCKER_MODE)
ok(r.returncode == 0 and "uid 64990" in r.stderr, f"Docker mode: prepare ({r.stderr.strip()[-90:]})")
wp("eval", "OpenSpeed::request_full_refresh('test: docker mode');")
rc, out = preload("if-requested", env=DOCKER_MODE)
st, c, b = get("/")
css3 = copy_in(b, "css")
ok(rc == 0 and "minify=ok" in out and css3 and Session().req(css3)[2].strip() == "body{color:#333}", f"Docker mode: request read in the container, copies generated, page refreshed ({out})")
ok(tools("sh", "-c", "stat -c %u /var/lib/wp-openspeed/public").stdout.strip() == "64990", "Docker mode: copies owned by MIN_UID")
r = tools("bash", "/opt/repo/server/bin/wp-openspeed-minify", "prepare")
ok(r.returncode == 0, "back to server mode")
save(minify_css=None, minify_js=None)
preload("if-requested")
st, c, b = get("/")
ok(copy_in(b, "css") is None and css3 and Session().req(css3)[0] == 200, "minification off: originals again; old copies still served")
wp("theme", "activate", previous_theme)
dc("sh", "-c", f"rm -rf {T}")

# ---------------------------------------------------------------- critical CSS (generator in a throwaway container)
CRIT = "/var/lib/wp-openspeed/critical"
CT = "/var/www/html/wp-content/themes/openspeed-critical-test"
CRIT_BIN = ["bash", "/opt/repo/server/bin/wp-openspeed-critical"]
dc("sh", "-c", f"mkdir -p {CT}/css && printf '/*\\nTheme Name: OpenSpeed Critical Test\\n*/\\n' > {CT}/style.css"
   f" && printf '<!doctype html><html><head><?php wp_head(); ?></head><body><header class=\"top\">top</header><div class=\"tall\"></div><footer class=\"far\">far</footer><?php wp_footer(); ?></body></html>' > {CT}/index.php"
   f" && printf '<?php add_action(\"wp_enqueue_scripts\", function () {{ wp_enqueue_style(\"t\", get_stylesheet_directory_uri() . \"/css/site.css\", [], \"1\"); }});"
   f" add_action(\"wp_head\", function () {{ if (is_page(\"unverifiable\")) {{ echo \"<style>@import url(/wp-includes/css/dashicons.min.css);</style>\"; }} }});' > {CT}/functions.php")
def crit_css(color):
    dc("sh", "-c", f"printf 'body{{margin:0;font:16px sans-serif}}\\n.top{{color:#{color};background:#eeeeee;height:120px}}\\n.top:hover{{color:#000000}}\\n.tall{{height:3000px}}\\n.far{{color:#0000ff;border:3px solid red}}\\n@keyframes unused{{from{{opacity:0}}to{{opacity:1}}}}\\n' > {CT}/css/site.css")
crit_css("123456")
wp("theme", "activate", "openspeed-critical-test")
wp("post", "create", "--post_type=page", "--post_status=publish", "--post_title=Unverifiable", "--post_name=unverifiable", "--post_content=x")
tools("sh", "-c", f"rm -f {QUEUE}/critical-stale* {STATUS_DIR}/critical-* {CRIT}/pages/*.json {CRIT}/summary.json")
def styles(body):
    return re.findall(r"<style id=\"([^\"]+)\" data-openspeed-critical>(.*?)</style>", body, re.S)
def marker(body):
    m = re.search(r"<!--openspeed-critical ([A-Za-z0-9+/=]+)-->", body)
    import base64
    return json.loads(base64.b64decode(m.group(1))) if m else None
def summary():
    try:
        return json.loads(tools("cat", CRIT + "/summary.json").stdout)
    except ValueError:
        return {}

ok(tools(*CRIT_BIN, "ready").returncode == 0, "critical CSS generator built and prepared (tests/up.sh)")
st, c, b = get("/?openspeed-nocritical=1")
mk = marker(b)
ok(mk is not None and mk.get("state") == "off" and not styles(b), f"marker answers while the option is off ({mk and mk.get('state')})")
st, h, _ = save(critical_css="1")
ok(msg(h) == "options", "critical CSS turned on in the panel")
st, c, b = get("/?openspeed-nocritical=1")
mk = marker(b)
ok(mk and mk["state"] == "on" and mk["path"] == "/" and re.fullmatch(r"[0-9a-f]{32}", mk["signature"])
   and [x["href"].split("?")[0].rsplit("/", 2)[-2:] for x in mk["sheets"]] == [["css", "site.css"]], f"marker: state on, signature and the theme sheet ({mk})")
rc, out = preload("if-requested")
sm = summary()
ok(rc == 0 and "critical=ok" in out and sm.get("built", 0) >= 1 and sm.get("failures") == 0, f"preload job generates the critical CSS ({out}; {sm.get('built')} built)")
ok(any("/unverifiable/" in x and "@import" in x for x in sm.get("unverifiable_pages", [])), "page with <style>@import: no critical CSS, listed as unverifiable")
st, c, b = get("/")
css = dict(styles(b)).get("t-css-critical", "")
ok(c == "HIT" and ".top{" in css and "#123456" in css and ".top:hover" in css, f"cached page carries the critical rules of the first screen ({css[:120]})")
ok(".tall{" in css and ".far" not in css and "@keyframes" not in css, "rules below the fold and unused keyframes are left out")
ok(re.search(r"<link[^>]*id=['\"]t-css['\"][^>]*media=\"print\" onload=\"this.onload=null;this.media='all'\" data-openspeed-critical-sheet>", b) is not None
   and re.search(r"<noscript><link[^>]*id=['\"]t-css['\"][^>]*></noscript>", b) is not None, "full sheet loads without blocking, in the same place, with a <noscript> fallback")
perm = tools("sh", "-c", f"stat -c '%u %a' {CRIT} && stat -c '%u %a' {CRIT}/pages/*.json | sort -u").stdout.split()
ok(perm[:2] == ["64991", "755"] and perm[2:] == ["64991", "644"], f"critical files owned by CRITICAL_UID, read-only for others ({perm})")
ok(as_www(f"touch {CRIT}/pages/x.json").returncode != 0 and as_www(f"cat {CRIT}/summary.json >/dev/null").returncode == 0, "the web server user reads the critical CSS and cannot write it")
img = tools("cat", "/usr/local/lib/wp-openspeed/critical-image").stdout.strip()
r = subprocess.run(["docker", "run", "--rm", "--network", "openspeed-lab_default", "-v", os.path.join(LAB, "critical-first-screen.mjs") + ":/opt/wp-openspeed-critical/t.mjs:ro",
                    "-w", "/opt/wp-openspeed-critical", "--entrypoint", "node", img, "t.mjs", "http://nginx", "localhost:8090", "/"], capture_output=True, text=True)
shots = [json.loads(l) for l in r.stdout.splitlines() if l.startswith("{")]
ok(len(shots) == 2 and all(x["sheets"] == 1 and x["critical_styles"] == 1 and x["same_pixels"] and x["same_styles"] for x in shots),
   f"first screen with ONLY the critical CSS equals the full page, phone and desktop ({shots or r.stderr[-300:]})")

# The CSS file changes (same address and version): the page is served without critical CSS and asks for a new one.
crit_css("abcdef")
st, c, b = get("/?changed=1")
ok(not styles(b) and 'data-openspeed-critical-sheet' not in b, "changed CSS content: the page is served without critical CSS (never stale)")
ok(tools("test", "-s", QUEUE + "/critical-stale").returncode == 0, "and records a critical CSS request")
rc, out = preload("if-requested")
st, c, b = get("/")
css = dict(styles(b)).get("t-css-critical", "")
ok(rc == 0 and "critical=ok" in out and "#abcdef" in css and status().get("critical") == "ok", f"the preload job turns it into a refresh: new critical CSS in the cached page ({out})")
ok(tools("test", "-e", QUEUE + "/critical-stale").returncode != 0 and tools("test", "-s", STATUS_DIR + "/critical-last").returncode == 0, "request consumed, time recorded")
r = tools(*CRIT_BIN, "generate")
sm = summary()
ok(r.returncode == 0 and sm.get("built") == 0 and sm.get("kept", 0) >= 3, f"nothing changed: no page is rebuilt ({sm.get('built')} built, {sm.get('kept')} kept)")
# A second change within CRITICAL_INTERVAL: the request waits (nothing lost), then is served.
crit_css("fedcba")
get("/?changed=2")
rc, out = preload("if-requested")
ok(rc == 0 and out == "" and tools("test", "-s", QUEUE + "/critical-stale").returncode == 0, "within CRITICAL_INTERVAL the request waits in its file")
tools("sh", "-c", f"echo 0 > {STATUS_DIR}/critical-last")
rc, out = preload("if-requested")
st, c, b = get("/")
ok("#fedcba" in dict(styles(b)).get("t-css-critical", ""), f"after the interval it is served ({out})")
# Exclusions and the per-link opt-out.
st, h, _ = save(critical_css="1", critical_exclusions="#^/$#")
preload("if-requested")
st, c, b = get("/?openspeed-nocritical=1")
ok(marker(b)["state"] == "excluded" and not styles(get("/")[2]), "excluded page: no critical CSS")
st, h, _ = save(critical_css="1", critical_exclusions="#broken(")
ok(msg(h) == "regex", "invalid regular expression in the critical CSS exclusions refused")
save(critical_css="1")
preload("if-requested")
# Generator broken: preload still done, pages keep their full CSS, panel says so; fixed: recovers alone.
tools("sh", "-c", "cp /usr/local/lib/wp-openspeed/critical-image /tmp/ci && echo wp-openspeed-critical:000000000000 > /usr/local/lib/wp-openspeed/critical-image")
crit_css("1a2b3c")
wp("eval", "OpenSpeed::request_full_refresh('test: broken generator');")
rc, out = preload("if-requested")
st, c, b = get("/")
ok(rc == 0 and "critical=failed" in out and status().get("critical") == "failed" and tools("test", "-s", STATUS_DIR + "/critical-pending").returncode == 0, f"generator failure: preload done, failure recorded ({out})")
ok(not styles(b) and "openspeed-critical-test/css/site.css" in b, "changed page without new critical CSS keeps its full CSS")
st, _, p = adm.req(PANEL)
ok("Critical CSS" in p and "critical CSS generation failed" in p, "panel shows the critical CSS failure")
tools("sh", "-c", "cp /tmp/ci /usr/local/lib/wp-openspeed/critical-image")
rc, out = preload("if-requested", env=["-e", "CRITICAL_RETRY=0"])
ok(rc == 0 and tools("test", "-e", STATUS_DIR + "/critical-pending").returncode != 0 and tools("test", "-s", STATUS_DIR + "/renewal-pending").returncode == 0,
   "fixed: the retry rebuilds it and asks for a full refresh")
rc, out = preload("if-requested")
st, c, b = get("/")
ok("#1a2b3c" in dict(styles(b)).get("t-css-critical", ""), f"and the cached page gets the new critical CSS ({out}; {c}; {summary()})")
st, _, p = adm.req(PANEL)
ok(re.search(r"Pages with critical CSS: \d+ of \d+", p) is not None and "critical CSS generation failed" not in p, "panel shows the pages with critical CSS")
# Font preload (1.3.0): the font of the first screen's text is preloaded; the font of the footer (downloaded, below the
# fold), of text off screen to the left and of an empty ::before overlay are not.
dc("sh", "-c", f"mkdir -p {CT}/fonts && for f in f g h i; do printf 'wOF2-test' > {CT}/fonts/$f.woff2; done"
   f" && printf '@font-face{{font-family:F;src:url(../fonts/f.woff2) format(\"woff2\")}}@font-face{{font-family:G;src:url(../fonts/g.woff2) format(\"woff2\")}}"
   f"@font-face{{font-family:H;src:url(../fonts/h.woff2) format(\"woff2\")}}@font-face{{font-family:I;src:url(../fonts/i.woff2) format(\"woff2\")}}"
   f".top{{font-family:F,serif}}.top::before{{content:\"\";font-family:I}}.far{{font-family:G}}body:after{{content:\"off\";position:absolute;left:-3000px;top:0;font-family:H}}' >> {CT}/css/site.css")
wp("eval", "OpenSpeed::request_full_refresh('test: fonts');")
st, h, _ = save(critical_css="1", preload_fonts="1")
ok(msg(h) == "options", "font preload turned on in the panel")
rc, out = preload("if-requested")
st, c, b = get("/")
F = "/wp-content/themes/openspeed-critical-test/fonts/"
ok(f'<link rel="preload" href="{F}f.woff2" as="font" type="font/woff2" crossorigin data-openspeed-font>' in b
   and all(f"{F}{x}.woff2\" as=\"font\"" not in b for x in "ghi"), f"only the first screen's font is preloaded ({out}; {re.findall(r'<link[^>]*as=.font.[^>]*>', b)})")
ok(0 <= b.find("data-openspeed-font") < b.find("data-openspeed-critical>"), "the font preload comes before the critical CSS")
st, c, b = get("/?openspeed-nocritical=1")
ok("data-openspeed-font" not in b and marker(b)["version"] == 2 and isinstance(marker(b).get("delayed"), int), "the generator's copy comes without font preloads; marker version 2 with the delayed count")
# Measured backgrounds: the first two inline backgrounds are below the fold (the fixed rule keeps them), the third is
# at the top (absolute position, deferred by the fixed rule).
BGP = "/var/www/html/wp-content/mu-plugins/openspeed-test-bg.php"
dc("sh", "-c", f"mkdir -p {CT}/img && for f in b1 b2 b3; do printf PNG > {CT}/img/$f.png; done")
subprocess.run(["docker", "compose", "exec", "-T", "-u", "0", "cli", "sh", "-c", f"cat > {BGP} && chmod 644 {BGP}"], cwd=LAB, text=True,
               input="<?php add_action('wp_footer', function () { if (!get_option('openspeed_test_bg')) { return; } $d = get_stylesheet_directory_uri();"
                     " echo '<div class=\"b1\" style=\"height:100px;background-image:url(' . $d . '/img/b1.png)\">b1</div><section class=\"b2\" style=\"height:100px;background-image:url(' . $d . '/img/b2.png);color:#123\">b2</section>"
                     "<div class=\"b3\" style=\"position:absolute;top:0;left:0;width:40px;height:40px;background-image:url(' . $d . '/img/b3.png)\">b3</div>'; }, 1);\n")
wp("option", "update", "openspeed_test_bg", "1")
wp("eval", "OpenSpeed::request_full_refresh('test: backgrounds');")
st, h, _ = save(critical_css="1", measured_backgrounds="1")
ok(msg(h) == "options", "measured backgrounds turned on in the panel")
rc, out = preload("if-requested")
IMG = "/wp-content/themes/openspeed-critical-test/img/"
home = next((json.loads(x) for x in tools("sh", "-c", f"for f in {CRIT}/pages/*.json; do cat $f; echo; done").stdout.splitlines() if x.strip() and '"path":"/"' in x), {})
ok(home.get("backgrounds") == [IMG + "b3.png"], f"generator: only the inline background on the first screen ({home.get('backgrounds')}; {out})")
st, c, b = get("/")
ok(f'class="b1" data-openspeed-bg="http://localhost:8090{IMG}b1.png" style="height:100px;"' in b and f'class="b2" data-openspeed-bg="http://localhost:8090{IMG}b2.png" style="height:100px;color:#123"' in b
   and b.count('querySelectorAll("[data-openspeed-bg]")') == 1 and "data-openspeed-critical>" in b, f"the first two (below the fold) wait too; one loader; critical CSS applied ({re.findall(r'<[a-z]+ class=.b[123].[^>]*>', b)})")
save(critical_css="1")
st, c, b = get("/?bg=off")
ok(f'class="b1" style="height:100px;background-image:url(http://localhost:8090{IMG}b1.png)"' in b, "measured backgrounds off: the fixed rule again (first two stay)")
wp("option", "delete", "openspeed_test_bg")
dc("rm", "-f", BGP, user="0")
# Used CSS: the deferred sheet becomes the reduced copy the generator writes to critical/used/ (served by nginx).
# A rule for a class a third-party script adds (kept by the default "Always keep": recaptcha) and one nothing uses.
dc("sh", "-c", f"printf '.grecaptcha-badge{{z-index:1}}\\n.never-used{{color:red}}\\n' >> {CT}/css/site.css")
dc("sh", "-c", f"""cat >> {CT}/css/site.css <<'EOF'
button[aria-expanded="true"]{{color:red}}
x-card::part(label){{color:blue}}
@keyframes menuOpen{{to{{opacity:1}}}}
EOF
cat >> {CT}/functions.php <<'EOF'
add_action('wp_head', function () {{ echo '<style>body{{--motion:menuOpen;animation:var(--motion) 1s}}</style>'; }});
EOF""")
wp("eval", "OpenSpeed::request_full_refresh('test: used css');")
st, h, _ = save(critical_css="1", used_css="1", used_css_keep="recaptcha")   # save() posts no textarea: the list goes explicitly
ok(msg(h) == "options", "used CSS turned on in the panel")
st, c, b = get("/?openspeed-nocritical=1")
ok(marker(b).get("used") is True, "the marker asks the generator for the used CSS")
rc, out = preload("if-requested")
home = next((json.loads(x) for x in tools("sh", "-c", f"for f in {CRIT}/pages/*.json; do cat $f; echo; done").stdout.splitlines() if x.strip() and '"path":"/"' in x), {})
used = home.get("used") or []
ok(bool(home.get("base_signature")) and len(used) == 1 and re.fullmatch(r"[0-9a-f]{32}", used[0] or "") is not None, f"generator: a used CSS file per sheet ({used}; {out[-160:]})")
st, c, b = get("/?used=1")
m = re.search(r"<link[^>]*href=\"(/openspeed-used/[0-9a-f]{32}\.css)\"[^>]*data-openspeed-critical-sheet>", b)
ok(m is not None and "<noscript><link rel='stylesheet' id='t-css' href='http://localhost:8090/wp-content/themes/openspeed-critical-test/css/site.css" in b,
   f"the deferred sheet points to the used CSS; <noscript> keeps the full one ({re.findall(r'<link[^>]*site[^>]*>', b)[:2]})")
st, ch, cb = Session().req(m.group(1)) if m else (0, {}, "")
ok(st == 200 and "text/css" in (ch.get("Content-Type") or ch.get("content-type") or "") and ".far{" in cb and ".top:hover{" in cb and ".tall{" in cb and "unused" not in cb and ".never-used" not in cb and ".grecaptcha-badge{" in cb,
   f"nginx serves the used CSS: used rules (with :hover) and the always-kept recaptcha rule stay; the unused rule and @keyframes go ({st} {cb.replace(chr(10), ' ')[:600]})")
ok('button[aria-expanded="true"]' in cb and 'x-card::part(label)' in cb and '@keyframes menuOpen' in cb,
   "used CSS retains interactive attributes, shadow parts and an animation referenced from inline CSS")
ok(Session().req("/openspeed-used/../pages/x.json")[0] in (400, 403, 404) and Session().req("/openspeed-used/x.css")[0] == 404
   and Session().req("/openspeed-used/" + (used[0] if used else "0" * 32) + ".json")[0] == 404, "nginx: only <32 hex>.css under /openspeed-used/")
save(critical_css="1")
st, c, b = get("/?used=off")
ok("/openspeed-used/" not in b and "data-openspeed-critical>" in b, "used CSS off: the deferred sheet is the full one again")
# Preconnect and link prefetch: a third-party image and font requested before any interaction.
PCP = "/var/www/html/wp-content/mu-plugins/openspeed-test-pc.php"
subprocess.run(["docker", "compose", "exec", "-T", "-u", "0", "cli", "sh", "-c", f"cat > {PCP} && chmod 644 {PCP}"], cwd=LAB, text=True,
               input="<?php add_action('wp_footer', function () { if (!get_option('openspeed_test_pc')) { return; }"
                     " echo '<style>@font-face{font-family:Ext;src:url(https://fonts.example.org/f.woff2) format(\"woff2\")}</style><p style=\"font-family:Ext\">ext</p>"
                     "<img src=\"https://images.example.com/x.png\" width=\"1\" height=\"1\" alt=\"\">'; }, 1);\n")
wp("option", "update", "openspeed_test_pc", "1")
wp("eval", "OpenSpeed::request_full_refresh('test: preconnect');")
st, c, b = get("/?openspeed-nocritical=1")
ok("preconnect" not in (marker(b) or {}), "preconnect off: the marker does not ask for the origins")
st, h, _ = save(critical_css="1", preconnect="1", preload_links="1")
ok(msg(h) == "options", "preconnect and link prefetch turned on in the panel")
rc, out = preload("if-requested")
home = next((json.loads(x) for x in tools("sh", "-c", f"for f in {CRIT}/pages/*.json; do cat $f; echo; done").stdout.splitlines() if x.strip() and '"path":"/"' in x), {})
orig = home.get("origins") or []
ok(["https://fonts.example.org", True] in orig and ["https://images.example.com", False] in orig, f"generator: third-party origins requested before any interaction, font flag ({orig}; {out[-120:]})")
st, c, b = get("/?pc=1")
ok('<link rel="preconnect" href="https://fonts.example.org" crossorigin data-openspeed-preconnect>' in b and '<link rel="preconnect" href="https://images.example.com" data-openspeed-preconnect>' in b
   and b.find("data-openspeed-preconnect") < b.find("data-openspeed-critical>"), f"page: preconnect at the start of the <head>, crossorigin for the font origin ({re.findall(r'<link rel=.preconnect[^>]*>', b)})")
ok(b.count("data-openspeed-prefetch") == 1 and re.search(r"data-openspeed-prefetch>.*?</script>\s*</body>", b, re.S) is not None, "page: link prefetch script before </body>, not delayed")
save(critical_css="1")
st, c, b = get("/?pc=off")
ok("data-openspeed-preconnect" not in b and "data-openspeed-prefetch" not in b, "both off: no preconnect, no prefetch script")
# Inline-only and external CSS must still allow hints, without a usable critical CSS record.
pc_template = f"{CT}/pc-template.php"
fixture = '''<!doctype html><html><head><style>p{color:green}</style>
<?php if (get_option('openspeed_test_pc') === 'cdn') : ?><link rel="stylesheet" href="https://css.example.invalid/theme.css"><?php endif; ?>
</head><body><p>x</p><iframe src="https://embed.example.invalid/frame"></iframe></body></html>'''
subprocess.run(["docker", "compose", "exec", "-T", "cli", "sh", "-c", f"cat > {pc_template}"],
               cwd=LAB, text=True, input=fixture, check=True)
dc("cp", f"{CT}/index.php", f"{CT}/pc-original.php")
dc("cp", pc_template, f"{CT}/index.php")
time.sleep(3)  # wp-config's opcache revalidation interval also applies to theme templates
save(critical_css="1", preconnect="1")
for mode in ("inline", "cdn"):
    wp("option", "update", "openspeed_test_pc", mode)
    result = tools(*CRIT_BIN, "generate", "--page=/")
    st, c, body = get("/?pc=" + mode)
    ok(result.returncode == 0 and 'href="https://embed.example.invalid" data-openspeed-preconnect' in body
       and 'data-openspeed-critical>' not in body, f"preconnect with {mode} CSS: measure the iframe, keep the full styles")
dc("mv", f"{CT}/pc-original.php", f"{CT}/index.php")
time.sleep(3)
wp("option", "delete", "openspeed_test_pc")
dc("rm", "-f", PCP, user="0")
save(critical_css="1")
uid = wp("user", "get", "admin", "--field=ID")
wp("user", "meta", "update", uid, "locale", "pt_BR")
ok("CSS crítico" in adm.req(PANEL)[2], "critical CSS card in Portuguese")
wp("user", "meta", "delete", uid, "locale")
# Data mounted from the WordPress container (Docker mode).
r = tools(*CRIT_BIN, "generate", env=["-e", "CRITICAL_DATA_MOUNT=", "-e", "WP_CONTAINER=openspeed-lab-wordpress-1"])
ok(r.returncode == 0 and "0 failed" in r.stdout, f"Docker mode: DATA_DIR taken from the WordPress container's mount ({r.stdout.strip()[-120:]})")
# Off: pages go back to their full CSS and the generator removes the files.
save(critical_css=None)
rc, out = preload("if-requested")
st, c, b = get("/")
ok(not styles(b) and "data-openspeed-critical-sheet" not in b and summary().get("off", 0) >= 1
   and tools("sh", "-c", f"ls {CRIT}/pages/*.json 2>/dev/null | wc -l").stdout.strip() == "0", f"critical CSS off: full CSS again, files removed ({out})")
wp("post", "delete", wp("post", "list", "--post_type=page", "--name=unverifiable", "--field=ID"), "--force")
wp("theme", "activate", previous_theme)
dc("sh", "-c", f"rm -rf {CT}")

# ---------------------------------------------------------------- errors, uninstall
log = dc("sh", "-c", "cat /var/www/html/wp-content/debug.log 2>/dev/null", service="wordpress").stdout
bad = [l for l in log.splitlines() if "wp-openspeed" in l and "PHP " in l]
ok(not bad, "no PHP warnings or errors from the plugin")
for l in bad[:5]:
    print("     ", l[:200])

print(f"\n{len(failures)} failure(s)")
sys.exit(1 if failures else 0)
