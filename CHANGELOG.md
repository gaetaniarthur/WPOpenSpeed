# Changelog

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
