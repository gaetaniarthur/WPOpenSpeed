# Changelog

## 1.1.0

- **Minified CSS and JS** (`server/bin/wp-openspeed-minify`, `server/lib/wp-openspeed-minify.php`): esbuild copies of
  theme, plugin and core files, made on the server outside PHP-FPM as an unprivileged user (server mode) or in a
  throwaway container with no network and the site read-only (Docker mode). Content-hashed names, old versions kept
  48 h, a copy used only while it matches the original (size, dates and content hash). Panel card, on/off switches,
  exclusions, `data-openspeed-nominify`, `OPENSPEED_DATA_DIR`. nginx serves the copies at `/openspeed-min/`.
- **Preload job hardened:**
  - it never opens, writes or chowns anything in the WordPress tree as root: the request file is read and removed as
    the web server user (`WEB_USER`, `setpriv` or `docker exec -u`); the state moved to `DATA_DIR/status` (root only,
    read by the plugin);
  - a refresh counts as done only when every page answered, at least one HTML page (`text/html`) came back with 200
    and no answer came from the old cache (`X-OpenSpeed-Cache: HIT` means nginx did not accept the secret); 302/403 on
    a sitemap is a failure;
  - failures keep the refresh pending, are shown in the panel and are retried after 1, 5, 15 and 60 minutes, at most
    five times per 8-hour cycle; a new request from WordPress gets one more attempt 5 minutes after the last failure;
    interrupted runs are recorded as failures; a secret file without a final newline works.
- Tests: `tests/preload-retries.sh` (fake clock and transport); the e2e lab covers the job state permissions, failures
  and recovery, and minification in server and Docker mode.

## 1.0.0

First public release.

- Delay JavaScript until the first interaction (ordered, run once, DOMContentLoaded/load/jQuery ready replayed, tag
  managers last).
- Native lazy loading for images and iframes, plus inline backgrounds; hidden iframes are never lazy.
- LCP: fetchpriority on the first image and preload per media query for `<picture>` banners.
- Emoji script removed, Heartbeat limited.
- nginx page cache: include files, secret generator, preload job (host or Docker) and systemd timers.
- Panel: cache status, server setup checklist, purge and preload, refresh one URL, Elementor CSS, object cache,
  preview, settings and exclusions. Admin bar menu and row action.
- English and Brazilian Portuguese.
- Docker test lab with end-to-end tests.
