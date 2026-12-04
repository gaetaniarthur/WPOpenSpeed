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
    T[systemd timer<br/>preload job] -->|reads| Q
    T -->|refreshes sitemap URLs| N
```

- Visitors get pages straight from the **nginx cache**. Logged-in users, forms, the admin, the REST API and URLs with
  `?` are never cached.
- When you save a post, WordPress asks nginx (server to server, with a **secret header** that never reaches PHP) to
  refresh that page, the home page and the sitemaps.
- A **full refresh** is just a request file. A small server job picks it up and preloads every URL of your sitemap,
  so PHP never runs heavy work inside a web request.

---

## Features

| | |
|---|---|
| **Delay JavaScript** | Every script waits for the first keyboard, mouse, touch or wheel event. Scripts keep their order and run once. Code waiting for `DOMContentLoaded`, `load` or jQuery `ready` still runs. Tag managers (GTM, gtag) run last. Defaults keep jQuery and the Elementor boot scripts early. |
| **Lazy load** | Native `loading="lazy"` for images and iframes, plus an IntersectionObserver for inline `background-image`. The first two images, hidden iframes (such as the GTM `<noscript>`), `skip-lazy`/`no-lazy` and your exclusions load normally. |
| **LCP priority** | The first image gets `fetchpriority="high"`. A `<picture>` banner gets one `<link rel="preload">` per `<source>` media query, so phones download only the mobile image. |
| **Clean-up** | Removes the emoji script and its DNS hint. Heartbeat is off for visitors and every 60 s in the dashboard. |
| **nginx page cache** | 10 h for pages (10 min for 404/410). Never cached: logged-in users, form posts, URLs with `?`, `/wp-admin`, login, REST API, XML-RPC, cron, feeds and WooCommerce cart, checkout and account pages. |
| **Refresh on save** | Saving a post refreshes that page, the home page, the blog page, its categories and tags, and the sitemaps, right away. Menus, Elementor templates, theme and Customizer changes request a full refresh. |
| **Panel** | Cache status, last full refresh, server setup checklist, purge and preload, refresh one URL, regenerate Elementor CSS without deleting files, flush the object cache, optimized preview, settings and exclusions. A **Cache** menu in the admin bar and a **Refresh cache** link in the posts list. |
| **Safety nets** | If an optimization fails (PCRE limit, exception), the original HTML is served. `OPENSPEED_DISABLE` turns every optimization off. `?openspeed-off=1` shows a page without optimization. |

## Install

### 1. The plugin (any server)

Copy `plugin/wp-openspeed` to `wp-content/plugins/` and activate it. The HTML optimizations start right away. The
**WP OpenSpeed** menu shows a **Server setup** card that says what is working.

### 2. The page cache (nginx)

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
- `wp-openspeed-queue.timer`: every minute, serves the requests made in WordPress (panel buttons, menus, templates).
- The job reads `sitemap_index.xml` (Yoast SEO, Rank Math) or `wp-sitemap.xml` (core).
- It needs `bash`, `curl` and `flock`.

**Docker:** when nginx is only reachable on the Docker network, set `DOCKER_CONTAINER` to the nginx container. The
requests then run inside it, and the container needs `curl`. Set `QUEUE_DIR` to the host path of the uploads volume.

The secret never goes on a command line: the job passes it on stdin and curl reads the header from a private
temporary file.

## Configuration

| Constant (`wp-config.php`) | Default | |
|---|---|---|
| `OPENSPEED_REFRESH_SECRET` | none | Refresh secret, 32+ characters. Without it, nothing is refreshed on save. |
| `OPENSPEED_REFRESH_BASE` | `http://127.0.0.1` | Where PHP reaches nginx from the server. |
| `OPENSPEED_CACHE_HEADER` | `X-OpenSpeed-Cache` | Response header with the cache status (`HIT`, `MISS`, `BYPASS`...). |
| `OPENSPEED_DISABLE` | `false` | Emergency switch: no HTML optimization (the panel keeps working). |

| Filter / attribute | |
|---|---|
| `openspeed_optimize_request` | Return `false` to skip optimization for the current request. |
| `openspeed_refresh_urls` | Change the list of URLs refreshed when a post is saved. |
| `data-openspeed-nodelay` | On a `<script>`, keeps it out of the delay. |

Exclusions are edited in the panel: one per line, a substring of the address, code or tag, or a regular expression
between `#` delimiters.

## Tests

The `tests/` folder holds a Docker lab that runs the real nginx configuration:

- WordPress with PHP-FPM behind nginx, using the files from `server/nginx`;
- a tools container that runs `server/bin` (the secret generator and the preload job);
- end-to-end tests: optimizations, cache rules, refresh with the right or wrong secret, the header never reaching
  PHP, refresh on save, the panel in English and Portuguese, the preload job, settings, permissions and nonces.

```sh
tests/up.sh            # needs Docker; http://localhost:8090
python3 tests/e2e.py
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
