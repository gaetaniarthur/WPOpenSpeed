# WP Speed Open

**Fast WordPress pages without adding attack surface.** WP Speed Open delays JavaScript until the first interaction,
lazy loads images, iframes and backgrounds, prioritizes the main (LCP) image, and drives an **nginx page cache**:
purge, refresh on save and full preload. Open source (GPL-2.0-or-later), English and Brazilian Portuguese.

[Leia em português](README.pt-BR.md)

## Why

Cache and optimization plugins often add public endpoints, download files, or write PHP and HTML into the web root.
Each of those features has been an entry point for real attacks. WP Speed Open follows one design rule:

> **No public route, no AJAX action, no file download, no code written to disk.**

- The page cache lives in **nginx** (`fastcgi_cache`), outside PHP. WordPress never writes HTML files.
- A cached page is refreshed only with a **secret header** that nginx checks. nginx strips that header before PHP,
  so the secret never reaches PHP or plugin logs.
- A full refresh is a **request file** that a server job (systemd timer) picks up. PHP never runs the preload.
- The admin panel uses `admin-post.php` with nonces and `manage_options` only.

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
| **Safety nets** | If an optimization fails (PCRE limit, exception), the original HTML is served. `WPSO_DISABLE` turns every optimization off. `?wpso-off=1` shows a page without optimization. |

## Install

### 1. The plugin (any server)

Copy `plugin/wp-speed-open` to `wp-content/plugins/` and activate it. The HTML optimizations start right away. The
**WP Speed Open** menu shows a **Server setup** card that says what is working.

### 2. The page cache (nginx)

1. Copy `server/nginx/wp-speed-open-*.conf` to `/etc/nginx/wp-speed-open/`.
2. Include them:
   - in `http {}`, before your sites: `include /etc/nginx/wp-speed-open/wp-speed-open-http.conf;`
   - in your WordPress `server {}`: `include /etc/nginx/wp-speed-open/wp-speed-open-server.conf;`
   - in the `location ~ \.php$` block, after `include fastcgi_params;`:
     `include /etc/nginx/wp-speed-open/wp-speed-open-php.conf;`

   `server/nginx/example-site.conf` shows a complete server block.
3. Create the refresh secret: `sudo server/bin/wp-speed-open-secret`. It writes these two files, readable by root
   only, and prints the line for `wp-config.php`:
   - `/etc/nginx/wp-speed-open/refresh-secret.map` (read by nginx)
   - `/etc/wp-speed-open/refresh-secret` (read by the preload job)
4. `nginx -t && nginx -s reload`, then add to `wp-config.php`:

   ```php
   define('WPSO_REFRESH_SECRET', '...');               // printed by wp-speed-open-secret
   define('WPSO_REFRESH_BASE', 'http://127.0.0.1');    // where PHP reaches nginx (Docker: http://nginx)
   ```

Note: an `add_header` inside a `location` makes nginx ignore the `add_header` lines of the `server` block. If you set
security headers at server level, repeat them in the PHP location.

### 3. The preload job (systemd)

```sh
sudo install -m 755 server/bin/wp-speed-open-preload /usr/local/bin/
sudo install -d /etc/wp-speed-open
sudo cp server/wp-speed-open-preload.conf.example /etc/wp-speed-open/preload.conf   # edit SITE_URL and QUEUE_DIR
sudo cp server/systemd/wp-speed-open-*.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now wp-speed-open-preload.timer wp-speed-open-queue.timer
```

- `wp-speed-open-preload.timer`: refreshes every URL of the sitemap every 8 hours.
- `wp-speed-open-queue.timer`: every minute, serves the requests made in WordPress (panel buttons, menus, templates).
- The job reads `sitemap_index.xml` (Yoast SEO, Rank Math) or `wp-sitemap.xml` (core).
- It needs `bash`, `curl` and `flock`.

**Docker:** when nginx is only reachable on the Docker network, set `DOCKER_CONTAINER` to the nginx container. The
requests then run inside it, and the container needs `curl`. Set `QUEUE_DIR` to the host path of the uploads volume.

The secret never goes on a command line: the job passes it on stdin and curl reads the header from a private
temporary file.

## Configuration

| Constant (`wp-config.php`) | Default | |
|---|---|---|
| `WPSO_REFRESH_SECRET` | none | Refresh secret, 32+ characters. Without it, nothing is refreshed on save. |
| `WPSO_REFRESH_BASE` | `http://127.0.0.1` | Where PHP reaches nginx from the server. |
| `WPSO_CACHE_HEADER` | `X-WPSO-Cache` | Response header with the cache status (`HIT`, `MISS`, `BYPASS`...). |
| `WPSO_DISABLE` | `false` | Emergency switch: no HTML optimization (the panel keeps working). |

| Filter / attribute | |
|---|---|
| `wpso_optimize_request` | Return `false` to skip optimization for the current request. |
| `wpso_refresh_urls` | Change the list of URLs refreshed when a post is saved. |
| `data-wpso-nodelay` | On a `<script>`, keeps it out of the delay. |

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

Source strings are English. `python3 tools/i18n.py` extracts them to `languages/wp-speed-open.pot`, updates every
`.po`, and compiles `.mo` plus `.l10n.php` (the fast format of WordPress 6.5+). To add a language, copy the `.pot` to
`wp-speed-open-<locale>.po`, translate it, and run the tool.

## Name

"WP" is part of the project name on GitHub. The WordPress.org directory does not accept "WP" in plugin names: a
listing there would use another display name.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
