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
ok(copy_in(b, "css") is None and Session().req(css3)[0] == 200, "minification off: originals again; old copies still served")
wp("theme", "activate", previous_theme)
dc("sh", "-c", f"rm -rf {T}")

# ---------------------------------------------------------------- errors, uninstall
log = dc("sh", "-c", "cat /var/www/html/wp-content/debug.log 2>/dev/null", service="wordpress").stdout
bad = [l for l in log.splitlines() if "wp-openspeed" in l and "PHP " in l]
ok(not bad, "no PHP warnings or errors from the plugin")
for l in bad[:5]:
    print("     ", l[:200])

print(f"\n{len(failures)} failure(s)")
sys.exit(1 if failures else 0)
