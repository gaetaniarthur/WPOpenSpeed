<div align="center">

# ⚡ WP OpenSpeed

### Fast WordPress. Open code. No subscription. No hostage.

**An open-source, community-driven alternative to expensive premium performance plugins,
built so that speed never costs you your security.**

[![License: GPL v2+](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE)
![WordPress 6.5+](https://img.shields.io/badge/WordPress-6.5%2B-21759b.svg)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4.svg)
![nginx](https://img.shields.io/badge/cache-nginx%20fastcgi-009639.svg)
![Languages](https://img.shields.io/badge/i18n-English%20%7C%20Portugu%C3%AAs-orange.svg)
![PRs welcome](https://img.shields.io/badge/PRs-welcome-brightgreen.svg)

[Why](#-why-this-exists) · [Principles](#-principles) · [Features](#features) · [Install](#install) · [Contributing](#-contributing) · [Português](README.pt-BR.md)

</div>

---

## 💡 Why this exists

Speed is not a luxury. For a small business, a slow site means lost customers. Yet the usual way to make WordPress
fast is a **yearly subscription** to a closed, premium plugin. Here is how that usually ends:

1. **The license expires**, because a card changed, a budget was cut or someone forgot.
2. **Updates stop, quietly.** The dashboard no longer offers new versions, so nobody notices that the site is behind.
3. **A vulnerability is published** for the version still running, and the fix sits behind the paywall.
4. **The site is exposed**, often through the very features that made the plugin "smart": public endpoints, remote
   downloads, files written into the web root.

That is how a performance plugin turns into an entry point. Your speed should not depend on a renewal date, and your
security should never depend on a credit card.

**WP OpenSpeed is the alternative:** free forever, open to audit, small enough to read in an afternoon, and built
in the open by the people who use it.

## 🧭 Principles

| | |
|---|---|
| 🔓 **Open, forever** | GPL-2.0-or-later. No license key, no "pro" tier, no feature held back. |
| 🛡️ **Secure by design** | No public route, no AJAX action, no remote download, no code written to disk. Less surface, fewer surprises. |
| 🪶 **Small and readable** | A few hundred lines of PHP you can actually review. If you cannot audit it, you cannot trust it. |
| 🧱 **The right tool for each job** | The page cache lives in **nginx**, outside PHP, where it is fast and hard to abuse. PHP only optimizes the HTML. |
| 🔁 **Never breaks the page** | Any optimization error falls back to the original HTML. One constant turns everything off. |
| 🧪 **Tested for real** | A Docker lab runs the actual nginx config, and end-to-end tests cover every feature. |
| 🌍 **For everyone** | English and Brazilian Portuguese out of the box, and an easy path for more languages. |
| 🤝 **Built together** | Issues, ideas, translations and pull requests are welcome. This is a community project, not a product. |

## 🏗️ How it works

```mermaid
flowchart LR
    V[Visitor] -->|GET| N[nginx<br/>fastcgi_cache]
    N -->|HIT| V
    N -->|MISS / BYPASS| P[PHP-FPM + WordPress]
    P -->|optimized HTML| N
    WP[WordPress admin<br/>save post / panel] -->|secret header<br/>server to server| N
    WP -->|request file| Q[(uploads/wp-openspeed)]
    T[systemd timer<br/>preload job, root] -->|reads as the web user| Q
    T -->|refreshes sitemap URLs| N
    T -->|state, minified copies| D[(/var/lib/wp-openspeed)]
    T -->|throwaway Chromium container| C[critical CSS]
    C --> D
    D -->|read only| WP
    D -->|/openspeed-min/| N
```

- Visitors get pages straight from the **nginx cache**. Logged-in users, forms, the admin, the REST API and URLs with
  `?` are never cached.
- When you save a post, WordPress asks nginx (server to server, with a **secret header** that never reaches PHP) to
  refresh that page, the home page and the sitemaps.
- A **full refresh** is just a request file. A small server job picks it up and preloads every URL of your sitemap,
  so PHP never runs heavy work inside a web request. The job only reports success when nginx really rebuilt the
  pages; otherwise it keeps the refresh pending, shows why in the panel and retries with growing waits.
- **Minified CSS and JS** are made on the server, outside PHP, by a separate user that the web server cannot
  impersonate. WordPress only reads a manifest and swaps URLs; a changed file is served as the original until its new
  copy exists.
- **Critical CSS** is measured per page in a throwaway Chromium container on the server. WordPress only reads the
  result and inlines it while the page still matches what was measured; any change to the page, its CSS or its early
  scripts sends the page back to its full CSS until it is measured again.

---

## Features

| | |
|---|---|
| **Delay JavaScript** | Eligible scripts wait for the first keyboard, mouse, touch or wheel event. The loader preserves script handlers and replays `DOMContentLoaded`, `load` and jQuery `ready` callbacks. Tag managers (GTM, gtag) run last. Defaults keep jQuery and selected dependencies early. On pages with an executable inline module, the browser schedules all scripts to preserve dependency order. |
| **Elementor Pro mobile menu** | With script delay enabled, compatible stretched horizontal headers accept the first tap and keyboard input while the widget initializes. A native `details` retains the original links when JavaScript is unavailable. This applies to the recognized classic `nav-menu.default` header structure with delayed widget handlers. Test customized markup and other widgets separately. |
| **Lazy load** | Native `loading="lazy"` for images and iframes, plus an IntersectionObserver for inline `background-image`. The first two images, hidden iframes (such as the GTM `<noscript>`), `skip-lazy`/`no-lazy` and your exclusions load normally. |
| **LCP priority** | The first image gets `fetchpriority="high"`. For a `<picture>` with one simple media query, the preload carries the responsive image candidates and sizes. When sources can overlap, the browser selects the image without a preload. |
| **Clean-up** | Removes the emoji script and its DNS hint. Heartbeat is off for visitors and every 60 s in the dashboard. |
| **nginx page cache** | 10 h for pages (10 min for 404/410). Never cached: logged-in users, form posts, URLs with `?`, `/wp-admin`, login, REST API, XML-RPC, cron, feeds and WooCommerce cart, checkout and account pages. |
| **Minified CSS and JS** | esbuild (a real parser) makes copies of theme, plugin and core CSS/JS on the server, outside PHP-FPM, as an unprivileged user (or a throwaway container with no network in Docker). Each copy has its content hash in the name and old versions stay 48 h, so cached pages never point to a missing or different file. A copy is used only while it matches the original byte for byte; `.min` files, SRI, modules and scripts that compute their own address keep the original. |
| **Critical CSS** | For each page, the CSS rules its first screen uses (phone and desktop, before any interaction) go inline, and the full stylesheets load without blocking, in their original place (the cascade does not change; `<noscript>` fallback). Measured in a real browser on the server, in a throwaway container with no internet access, never in PHP. A page gets it only while it is exactly the page that was measured: the content of every stylesheet and early script and the whole HTML are signed, and any change serves the full CSS and asks for a new measurement. Pages whose CSS cannot be checked (served by PHP, third party, `@import`) are left alone. |
| **Font preload** | Optional. The web fonts that draw the first screen, measured on the server with the critical CSS (at most the 2 covering the largest area), preloaded at the start of the `<head>`, so the text does not jump when the font arrives. Only files that exist on disk; an equivalent old preload is replaced, a conditional one stays. |
| **Image dimensions** | Optional. An `<img>` without `width`/`height` gets them from the file on disk (the other one from the ratio when only one is there), so the page does not jump when the image arrives. Only files of this site; external, SVG, JS lazy-loaded and art-directed `<picture>` images are left alone. Needs `height: auto` on images in the theme (most themes have it). |
| **Measured backgrounds** | The optional server generator checks which inline backgrounds appear on the first phone or desktop screen, including pages with only inline CSS. The remaining backgrounds wait for the lazy loader. If a third-party stylesheet prevents verification, the measurement is missing or the page has changed, the first two load normally. |
| **Only the used CSS** | Optional, with critical CSS generation. The sheets the critical CSS defers become copies with only the rules the page uses (any selector that matches an element of the whole page, or whose classes all show up in the page or its scripts); identical copies are shared across pages. Changes to delayed scripts or their local files invalidate the reduced sheets. An unverifiable script keeps the full sheets. Use "Always keep in the used CSS" for dynamically built classes (default `recaptcha`). Needs the `/openspeed-used/` location of the nginx snippet. Off by default: on a site where the critical CSS already defers every sheet it saved 11-23 KB per page and did not change FCP, LCP or TBT; measure on yours. |
| **Link prefetch** | Optional. When the mouse rests on a link of this site (65 ms) or on touch, the linked page is prefetched (`<link rel=prefetch>`, once per address, at most 20 per page), so the next page opens faster. Left out: other sites, links with a query, admin/login/logout, feed, files, cart/checkout/account, another tab, download and `data-openspeed-noprefetch`; nothing with data saver or 2G. |
| **Preconnect** | Optional, using the server generator. It also works with inline or third-party CSS. The generator records the third-party origins the page requests before any interaction (fonts, images...); up to 4 get a `<link rel=preconnect>` right after `<meta charset>` (`crossorigin` for font origins), skipping origins the page already preconnects to. |
| **Reliable full refresh** | A refresh counts as done only when every listed page answered, at least one HTML page came back with 200 and no answer came from the old cache (a wrong secret is detected). Otherwise it stays pending and is retried after 1, 5, 15 and 60 minutes, at most five times per 8-hour cycle; a new request from WordPress gets one more attempt. Interrupted runs are detected. The panel shows the reason. |
| **Refresh on save** | Saving a post refreshes that page, the home page, the blog page, its categories and tags, and the sitemaps, right away. Menus, Elementor templates, theme and Customizer changes request a full refresh. |
| **Panel** | Cache status, last full refresh, server setup checklist, purge and preload, refresh one URL, regenerate Elementor CSS without deleting files, flush the object cache, optimized preview, settings and exclusions. A **Cache** menu in the admin bar and a **Refresh cache** link in the posts list. |
| **Safety nets** | If an optimization fails (PCRE limit, exception), the original HTML is served. `OPENSPEED_DISABLE` turns every optimization off. `?openspeed-off=1` shows a page without optimization. |

Custom login and WooCommerce page paths are excluded, including their subpaths. The `openspeed_prefetch_excluded_paths` filter accepts additional paths (append them to the supplied list). On a site with a strict CSP, supply its script nonce via `openspeed_prefetch_nonce` and serve the matching CSP header with cached HTML. On plain HTTP without Web Crypto, sites with custom exclusions prefetch only paths already checked in the HTML on the server.

## Install

### 1. The plugin (any server)

Copy `plugin/wp-openspeed` to `wp-content/plugins/` and activate it. The HTML optimizations start right away. The
**WP OpenSpeed** menu shows a **Server setup** card that says what is working.

### 2. The page cache (nginx)

Update `wp-openspeed-http.conf` and `wp-openspeed-php.conf` together. HEAD reads the GET entry and never writes to the cache. Cold HEAD requests reach PHP until the first GET fills the cache. Verify that a same-URL edit refreshes both sets of response headers.

1. Copy `server/nginx/wp-openspeed-*.conf` to `/etc/nginx/wp-openspeed/`.
2. Include them:
   - in `http {}`, before your sites: `include /etc/nginx/wp-openspeed/wp-openspeed-http.conf;`
   - in your WordPress `server {}`: `include /etc/nginx/wp-openspeed/wp-openspeed-server.conf;`
   - in the `location ~ \.php$` block, after `include fastcgi_params;`:
     `include /etc/nginx/wp-openspeed/wp-openspeed-php.conf;`

   `server/nginx/example-site.conf` shows a complete server block.
3. Create the refresh secret: `sudo server/bin/wp-openspeed-secret`. It writes these two files, readable by root
   only, and prints the line for `wp-config.php`:
   - `/etc/nginx/wp-openspeed/refresh-secret.map` (read by nginx)
   - `/etc/wp-openspeed/refresh-secret` (read by the preload job)
4. `nginx -t && nginx -s reload`, then add to `wp-config.php`:

   ```php
   define('OPENSPEED_REFRESH_SECRET', '...');               // printed by wp-openspeed-secret
   define('OPENSPEED_REFRESH_BASE', 'http://127.0.0.1');    // where PHP reaches nginx (Docker: http://nginx)
   ```

Note: an `add_header` inside a `location` makes nginx ignore the `add_header` lines of the `server` block. If you set
security headers at server level, repeat them in the PHP location.

Keep all three nginx snippets up to date, even with Cloudflare off. On removal, permalink changes or archive
changes, nginx uses a new cache key based on the ETag of `uploads/wp-openspeed/edge-epoch`. PHP needs write access
to this directory and nginx needs read access. If the dashboard warns about invalidation, check the permissions
and the snippets, then verify the old URL with anonymous GET and HEAD requests before relying on the cache.

### 3. The preload job (systemd)

```sh
sudo install -m 755 server/bin/wp-openspeed-preload /usr/local/bin/
sudo install -d /etc/wp-openspeed
sudo cp server/wp-openspeed-preload.conf.example /etc/wp-openspeed/preload.conf   # edit SITE_URL and QUEUE_DIR
sudo cp server/systemd/wp-openspeed-*.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now wp-openspeed-preload.timer wp-openspeed-queue.timer
```

- `wp-openspeed-preload.timer`: refreshes every URL of the sitemap every 8 hours.
- `wp-openspeed-queue.timer`: every minute, serves the requests made in WordPress (panel buttons, menus, templates)
  and retries a refresh that did not finish.
- The job reads `sitemap_index.xml` (Yoast SEO, Rank Math) or `wp-sitemap.xml` (core).
- `MAX_URLS` limits the number of URLs refreshed per batch (default 5,000). The queue timer resumes the
  remaining URLs until the job finishes.
- It runs as root and needs `bash`, `curl`, `flock` and `setpriv` (util-linux).
- It never writes in the WordPress tree: the request file is read and removed **as the web server user**
  (`WEB_USER`), and the job state goes to `/var/lib/wp-openspeed/status` (root only; WordPress reads it). If PHP has
  `open_basedir`, add `/var/lib/wp-openspeed` to it.

**Docker:** when nginx is only reachable on the Docker network, set `DOCKER_CONTAINER` to the nginx container (it
needs `curl`). Set `WP_CONTAINER` to the WordPress container: the request is then read inside it, with `docker exec
-u WEB_USER`, and `QUEUE_DIR` is the path inside that container. Mount `/var/lib/wp-openspeed` read-only in the
WordPress and nginx containers, at the same path.

The secret never goes on a command line: the job passes it on stdin and curl reads the header from a private
temporary file.

### 4. Minified CSS and JS (optional)

```sh
sudo install -m 755 server/bin/wp-openspeed-minify /usr/local/bin/
sudo install -d /usr/local/lib/wp-openspeed && sudo cp server/lib/wp-openspeed-minify.php /usr/local/lib/wp-openspeed/
# esbuild 0.28.2 for linux-x64 (npm package @esbuild/linux-x64); the sha256 is checked on install
curl -fsSL https://registry.npmjs.org/@esbuild/linux-x64/-/linux-x64-0.28.2.tgz | tar -xzO package/bin/esbuild > /tmp/esbuild
sudo wp-openspeed-minify install /tmp/esbuild /usr/local/lib/wp-openspeed/wp-openspeed-minify.php
sudo wp-openspeed-minify prepare
```

- `prepare` creates `/var/lib/wp-openspeed` (root 755) with `public/` and `manifest/` owned by the minifier user and
  `status/` owned by root. Re-running it is safe.
- **Server mode** (no `WP_CONTAINER`): php-cli runs as the system user `wp-openspeed-min`, created by `prepare`, which
  must be able to read the site files and cannot write them.
- **Docker mode** (`WP_CONTAINER` set): each run uses a throwaway container made from the WordPress image, with
  `MIN_UID` (64990 by default; `prepare` refuses a uid that belongs to an account of the server), no network, no
  capabilities, a read-only root filesystem and the site mounted read-only.
- The preload job runs it before and after each full refresh. If it fails, the site keeps the originals, the panel
  says so and it is retried every 10 minutes.
- In the panel, turn on **Minify CSS** and **Minify JavaScript**. Another esbuild build (arm64): set `ESBUILD_SHA256`
  in `preload.conf`.
- WordPress in a subfolder keeps the originals (only the root of the domain is supported).

### 5. Critical CSS (optional, needs Docker)

```sh
sudo install -m 755 server/bin/wp-openspeed-critical /usr/local/bin/
sudo wp-openspeed-critical build /path/to/WPOpenSpeed/server/critical   # image wp-openspeed-critical:<hash>, about 1 GB
sudo wp-openspeed-critical prepare                                      # DATA_DIR/critical, owned by CRITICAL_UID
```

- The generator is Node, postcss, esbuild and Debian's Chromium, pinned in `server/critical` (base image by digest,
  `package-lock.json`, esbuild by sha256). When Debian drops the pinned Chromium build, run `build` with
  `CHROMIUM_VERSION=<current version>`.
- The generator runs in a temporary container. To retain its image, configure your scheduled Docker image
  cleanup to exclude the `wp-openspeed.keep=1` label with `--filter "label!=wp-openspeed.keep=1"`.
  The label alone does not prevent removal. If your Coolify cleanup policy excludes images with
  `coolify.managed=true`, set `CRITICAL_COOLIFY=1` in `preload.conf` before building. The default is 0.
  Rebuild after changing this setting and keep it for automatic recovery. Each setting produces a distinct tag.
- `wp-openspeed-critical ready` checks the local image and output permissions. Exit code 0 means ready,
  1 means no image has been configured, and 2 means the installation needs repair. To allow recovery after
  Docker removes an image, set `CRITICAL_SOURCE=/path/to/WPOpenSpeed/server/critical` in `preload.conf`.
  Use a trusted directory and the same `CHROMIUM_VERSION` setting as the original build. The generator
  attempts one rebuild per hour only if the source hash matches the installed tag. It logs an alert after
  three consecutive failures and a recovery notice when generation works again.
- The generator saves progress before `CRITICAL_TIMEOUT` (default 2,400 seconds). You can also cap the
  pages per batch with `CRITICAL_BATCH_SIZE`. Exit code 4 tells the preload job to resume on the next
  queue timer tick without an error alert. A changed sitemap or generator starts a fresh pass. Orphan
  cleanup requires a complete, successful pass over a valid sitemap and all its children.
- Each run is a throwaway container: its own uid (`CRITICAL_UID`, 64991 by default, never an account of the server),
  no capabilities, read-only root filesystem, 1 CPU and 1.2 GB of memory, only `DATA_DIR` mounted. It asks nginx for
  each page of the sitemap (one request with a query string every 700 ms, retried on 429/5xx) and serves Chromium only
  from those answers: Chromium has a dead proxy and every other address is aborted.
- Network: with `DOCKER_CONTAINER` (nginx in Docker) it joins nginx's network namespace; with nginx on the host it
  uses the host network to reach `ORIGIN`; `CRITICAL_NETWORK` and `CRITICAL_ORIGIN` pick another Docker network.
- The preload job runs it after the minified copies and before each full refresh, so refreshed pages carry it. Only
  pages whose signature changed are measured again. A failure never blocks the refresh: those pages keep their full
  CSS, the panel says so and it is retried every 30 minutes.
- A page whose critical CSS no longer matches (edited content, a changed stylesheet) is served with its full CSS and
  recorded; the preload job turns those records into a full refresh, at most once every `CRITICAL_INTERVAL` (30 min).
- In the panel, turn on **Critical CSS**. Pages can be excluded by path, and a single stylesheet with
  `data-openspeed-nocritical`. Measured on a production Elementor site: about 16% faster First and Largest Contentful
  Paint on a throttled mobile Lighthouse run, with pixel-identical first screens.
- WordPress in a subfolder keeps the full CSS (only the root of the domain is supported).

### 6. Cloudflare HTML cache (optional)

Optional and off by default. nginx keeps the origin cache and passes through the browser's `max-age=0` and the
edge TTL (`s-maxage` plus `Cloudflare-CDN-Cache-Control`). The default edge TTL is 30 days (60–2,592,000 seconds).
HTML referencing minified copies or used CSS is capped at 24 hours because those files can be retired after 48 hours.

1. Install the updated nginx snippets (requires `http_auth_request`) and reload nginx. PHP and nginx must share the
   uploads filesystem. If you changed the uploads or WordPress document path, update the private queue location
   **and** the `auth_request` URI together. Configure a working WP-Cron. Use the canonical WordPress hostname over
   HTTPS and redirect HTTP and aliases to it.
2. In Cloudflare **Caching → Cache Rules → Create rule → Edit expression**, use the following (replace the hostname).
   Choose **Eligible for cache**. Set **Edge TTL** to **Use cache-control header if present, bypass cache if not** and
   **Browser TTL** to **Respect origin**. Keep the default cache key and leave **Status Code TTL** unset.

```text
(http.host eq "www.example.com" and ssl
  and lower(http.request.uri.path.extension) in {"" "html" "htm"})
```

3. Add the following rule **after** the HTML rule and any **Cache Everything** rule. Choose **Bypass cache**. Add the
   actual paths of a renamed login or store pages, and any routes personalized by session, currency, language, or
   third-party authentication. All cookies bypass HTML caching, including `wordpress_logged_in_*`, `wp-postpass_*`,
   `comment_author_*`, `woocommerce_*` and `wp_woocommerce_session_*`. All query strings bypass it, including
   `?s=`, `preview=`, `rest_route=` and tracking parameters.

```text
(http.host eq "www.example.com" and (
  http.request.uri.path wildcard "*/wp-admin"
  or http.request.uri.path wildcard "*/wp-admin/*"
  or http.request.uri.path wildcard "*/wp-login.php*"
  or http.request.uri.path wildcard "*/wp-json"
  or http.request.uri.path wildcard "*/wp-json/*"
  or http.request.uri.path wildcard "*/xmlrpc.php*"
  or http.request.uri.path wildcard "*/wp-cron.php*"
  or http.request.uri.path wildcard "*/feed"
  or http.request.uri.path wildcard "*/feed/*"
  or http.request.uri.path wildcard "*/cart"
  or http.request.uri.path wildcard "*/cart/*"
  or http.request.uri.path wildcard "*/checkout"
  or http.request.uri.path wildcard "*/checkout/*"
  or http.request.uri.path wildcard "*/my-account"
  or http.request.uri.path wildcard "*/my-account/*"
  or (
    lower(http.request.uri.path.extension) in {"" "html" "htm" "php"}
    and (
      not ssl
      or http.request.uri.query ne ""
      or http.cookie ne ""
      or has_key(http.request.headers, "authorization")
      or has_key(http.request.headers, "origin")
      or has_key(http.request.headers, "range")
      or has_key(http.request.headers, "x-http-method-override")
      or has_key(http.request.headers, "x-http-method")
      or has_key(http.request.headers, "x-method-override")
      or has_key(http.request.headers, "x-forwarded-host")
      or has_key(http.request.headers, "x-host")
      or has_key(http.request.headers, "x-forwarded-scheme")
      or has_key(http.request.headers, "x-original-url")
      or has_key(http.request.headers, "x-rewrite-url")
      or has_key(http.request.headers, "forwarded")
    )
  )
))
```

4. In **My Profile → API Tokens → Create Token → Custom token**, grant **Zone → Cache Purge → Purge** for **Include →
   Specific zone** and select only this zone. Set `OPENSPEED_CF_TOKEN` as a constant in `wp-config.php` or as an environment
   variable of the PHP container (e.g. Docker or Coolify); the constant wins. Enter the zone ID and TTL in the plugin panel, then enable the option. The plugin never
   manages your Cloudflare rules. [Cache Rules settings](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/),
   [token permissions](https://developers.cloudflare.com/cache/guides/invalidate-cache/),
   [purge by URL](https://developers.cloudflare.com/cache/how-to/purge-cache/purge-by-single-file/).

Only complete canonical public HTML with a 200 response can opt in. GET and HEAD with no cookies or authorization
are eligible. Admin, login, REST, search, preview, feeds, embeds, date archives, errors, non-public posts, cart,
checkout, accounts, protected posts, pagination above page five and multipage post continuations are excluded.
Responses declaring `DONOTCACHEPAGE`, starting a session, setting a cookie, using restrictive cache headers or
varying by a header other than Accept-Encoding are excluded, as are recognizable HTML and CSP nonces. For other
anonymous personalization, add the path to the Cloudflare bypass rule and return false from `openspeed_cf_public_html`.

Publishing, editing, scheduling, unpublishing and trashing queue the post, home, posts index, affected archives,
their first five pages and feeds. Comment approval/removal queues the post. The worker also discovers new atomic
critical CSS records, with no network call from the generator. Path-based languages keep their path.
`openspeed_refresh_urls` can add site-specific translated archive URLs. Settings, theme, menu, widget and
Elementor CSS changes queue a zone purge. The panel button also purges the zone, including its assets and other hosts.

WP-Cron switches the nginx cache generation before sending an API request. The origin is then refilled normally.
Calls are rate-limited and retry with backoff. The panel shows the last result and time. An outage can leave copies
at the edge until the TTL. For urgent removal, bypass caching and purge in the Cloudflare dashboard. When disabling,
wait for the purge to succeed and remove the eligibility rule. One HTML response already in flight can race a purge.

Measure before and after with repeated GETs (same connection origin, no cookies or query). Expect a `MISS` after
invalidation, then `cf-cache-status: HIT` and lower median TTFB:

```sh
curl -sS -o /dev/null -D - -w 'TTFB: %{time_starttransfer}\n' https://www.example.com/
```

Also check a signed-in visit reaches the origin and an edit causes a new `MISS` followed by the updated content.

## Removing WP OpenSpeed

1. If Cloudflare HTML caching is enabled, turn it off, wait for a successful purge, then remove the eligibility rule.
2. Let the preload job finish any pending requests. Disable its timers with
   `sudo systemctl disable --now wp-openspeed-preload.timer wp-openspeed-queue.timer`.
   Check that both matching `.service` units have stopped and pause any custom schedulers.
3. Deactivate the plugin, then delete it in WordPress. If a worker holds a queue lock or the preload job still has
   an `in-progress` marker, deletion stops. Check the service logs, let any interrupted job finish and retry.
4. WordPress removes the plugin settings, locks and request files. It leaves a new disabled `edge-epoch` so nginx
   cannot return pages from an older cache key. Server configuration and job state stay on the server. Remove
   the nginx includes and verify the reload before removing this marker. Clear the old page cache before reusing it.

## Configuration

| Constant (`wp-config.php`) | Default | |
|---|---|---|
| `OPENSPEED_REFRESH_SECRET` | none | Refresh secret, 32+ characters. Required for warming individual URLs. Changing the nginx cache generation does not require it. |
| `OPENSPEED_REFRESH_BASE` | `http://127.0.0.1` | Where PHP reaches nginx from the server. |
| `OPENSPEED_CACHE_HEADER` | `X-OpenSpeed-Cache` | Response header with the cache status (`HIT`, `MISS`, `BYPASS`...). |
| `OPENSPEED_DATA_DIR` | `/var/lib/wp-openspeed` | Where WordPress reads the preload job state and the minified copies (read only). |
| `OPENSPEED_CF_TOKEN` | Unset | Zone-scoped token for the optional Cloudflare HTML cache (constant or environment variable). |
| `OPENSPEED_DISABLE` | `false` | Emergency switch: no HTML optimization (the panel keeps working). |

| Filter / attribute | |
|---|---|
| `openspeed_optimize_request` | Return `false` to skip optimization for the current request. |
| `openspeed_refresh_urls` | Change the list of URLs refreshed when a post is saved. |
| `data-openspeed-nodelay` | On a `<script>`, keeps it out of the delay. |
| `data-openspeed-nominify` | On a `<link>` or `<script>`, keeps the original file (no minified copy). |
| `data-openspeed-nocritical` | On a stylesheet `<link>`, keeps it blocking (no critical CSS for it). |
| `?openspeed-nocritical=1` | Shows a page without critical CSS, with the marker the generator reads (state, signature, sheets). |

Exclusions are edited in the panel: one per line, a substring of the address, code or tag, or a regular expression
between `#` delimiters.

## Tests

The `tests/` folder holds a Docker lab that runs the real nginx configuration:

- WordPress with PHP-FPM behind nginx, using the files from `server/nginx`;
- a tools container that plays the server and runs `server/bin` as root (the secret generator, the preload job and the
  minifier, in server mode and in Docker mode, and the critical CSS generator);
- end-to-end tests: optimizations, cache rules, refresh with the right or wrong secret, the header never reaching
  PHP, refresh on save, the panel in English and Portuguese, the preload job and its state permissions, failures shown
  and retried, minified copies (same cached page moving to the new copy, broken minifier, both modes), critical CSS
  (first screen with only the critical CSS pixel-identical to the full page on phone and desktop, a changed stylesheet
  never served stale, requests limited in time, exclusions, unverifiable pages, a broken generator and its recovery,
  file owners), settings, permissions and nonces;
- `tests/preload-retries.sh`: the real preload job with a fake clock and fake transport (waits, limits, new requests,
  interrupted runs, wrong secret, non-HTML answers).

```sh
tests/up.sh            # needs Docker; http://localhost:8090
python3 tests/e2e.py
python3 tests/cloudflare.py
docker compose -f tests/docker-compose.yml exec -T tools bash /opt/repo/tests/preload-retries.sh
docker compose -f tests/docker-compose.yml exec -T tools bash /opt/repo/tests/critical-ready.sh

# Test the PHP-generated menu in Chromium, including taps that do not emit a click.
generator=$(docker compose -f tests/docker-compose.yml exec -T tools cat /usr/local/lib/wp-openspeed/critical-image)
php tests/html-reader.php --menu-fixture | docker run --rm -i --network none --pull never \
  -v "$PWD/tests/menu-touch.mjs:/opt/wp-openspeed-critical/menu-touch.mjs:ro" --entrypoint node "$generator" menu-touch.mjs
docker compose -f tests/docker-compose.yml down -v
```

## Translations

Source strings are English. `python3 tools/i18n.py` extracts them to `languages/wp-openspeed.pot`, updates every
`.po`, and compiles `.mo` plus `.l10n.php` (the fast format of WordPress 6.5+). To add a language, copy the `.pot` to
`wp-openspeed-<locale>.po`, translate it, and run the tool.

## 🤝 Contributing

This project grows with its community. You can help by:

- **Reporting** a bug or a site where something breaks (with the theme and plugins involved);
- **Testing** on your stack (other themes, page builders, hosting setups) and sharing the results;
- **Translating** the plugin into your language (see [Translations](#translations));
- **Improving** the code or the docs with a pull request.

Before a pull request, run the lab and the tests (`tests/up.sh`, then `python3 tests/e2e.py`). Keep the design rule:
no public route, no remote download, nothing written to the web root. Security issues go through private reporting
(see [SECURITY.md](SECURITY.md)), never a public issue.

## 🗺️ Roadmap

- More page builders and themes covered by the default exclusions.
- Packaging helpers (a release zip, a container image for the lab).
- Remove unused CSS (per page, like critical CSS, measured on the server).
- Optional purge of single URLs from a CDN.
- More translations.

Have an idea? Open an issue: the roadmap is decided together.

## Name

"Open" comes first, in the tradition of OpenSSH and OpenBSD: it means the code is open, never the door. "WP" is part of
the project name on GitHub; the WordPress.org directory does not accept "WP" in plugin names, so a listing there would
use another display name.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE). Free to use, study, change and share, today and forever.

<div align="center">

**If WP OpenSpeed helps your site, give it a ⭐ and tell a friend who is still paying for speed.**

</div>
