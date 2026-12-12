# Changelog

## 1.4.0-rc.2 — local release candidate

- Bypass the origin page cache for WooCommerce sessions even with Cloudflare HTML caching disabled.
- Update the pinned Chromium build. Label generator images for scheduled cleanup exclusions, support optional Coolify retention and keep the hourly rebuild limit after recovery.
- Let the classic stretched Elementor Pro header open on first input while the widget loads. Keep a native disclosure when scripts are unavailable. Retain focus, scroll position and expanded submenus during initialization.
- Close an open menu when a tap outside ends without a click event. Ignore drags, canceled gestures and multi-touch.
- Make HEAD read the GET cache entry without writing a bodyless response. Update both the HTTP and the PHP nginx snippets together. A cold HEAD will reach PHP until a GET fills the cache.

## 1.4.0-rc.1 — local release candidate

- Invalidate retired URLs even when Cloudflare is disabled. Install the matching nginx snippets before switching the PHP code. A cache veto or a failed nonce check prevents storage.
- Preserve original script callbacks, native inline module ordering, responsive image selection and escaped background URLs. Skip optimization if the reader reaches its memory budget.
- Verify the size of minified files before use and their content hashes during generation. Repair damaged copies atomically.
- Resolve CSS URLs against their source sheets, sign the delayed JavaScript used for CSS reduction and retain critical rules when switching back to full stylesheets.
- Resume large inventories, retry incomplete sitemaps and report incomplete jobs. Missing generator images can be rebuilt from a matching local source.
- Preserve the site path on refresh. Report failed queue writes, allow retries and remove outstanding requests during uninstall after all workers stop.

- **Cloudflare HTML cache** (optional, off by default): public canonical HTML can be cached at the edge while
  browsers revalidate. WordPress batches invalidations after advancing the nginx cache generation. Purge results and
  retries are shown in the panel. Uses the updated nginx snippets and a zone-scoped Cache Purge token.
  A page kept off the edge only because its HTML carries a nonce keeps nginx's normal page cache.

- **Link prefetch** (optional, off by default): a small script (not delayed, before the real `</body>`) prefetches
  the page of a link of this site when the mouse rests on it for 65 ms or on touch, once per address and at most 20
  per page. Left out: other sites, a query, an anchor of the same page, download, another tab, admin/login/logout,
  feed, files, cart/checkout/account and `data-openspeed-noprefetch`; nothing with data saver or 2G.
- **Preconnect** (optional, off by default, needs critical CSS generation): the generator records the third-party
  origins the page requests before any interaction, and whether they serve fonts; once the page signature matches, up
  to 4 get a `<link rel="preconnect">` right after `<meta charset>` (`crossorigin` for font origins). Origins the page
  already preconnects to, this site and invalid addresses are skipped.
- **Only the used CSS** (optional, off by default, needs critical CSS generation and the new `/openspeed-used/`
  location of `wp-openspeed-server.conf`): when the option is on, the generator also writes, for each deferred sheet,
  a copy with only the rules the page uses: a selector that matches some element of the whole page (states such as
  `:hover`, `:checked` and pseudo-elements left out of the test), or whose classes and ids all show up in the HTML or in
  the site's scripts (classes added by JavaScript, delayed scripts included). Attribute selectors, `::part()` and
  `::slotted()` stay. Font and animation references are collected across sheets, inline styles and local scripts.
  Classes that a script of another site adds (the generator downloads nothing from outside) go in the new list
  "Always keep in the used CSS" (selector parts; default `recaptcha`, for the reCAPTCHA badge); changing it rebuilds.
  Files are named by the hash of their content (pages with the same reduced sheet share it), kept 48 h after no page
  cites them, starting with the first complete scan that finds them unused. Once the page signature matches, the deferred `<link>` points to the copy; the `<noscript>` keeps the
  full sheet. Links with integrity metadata, older manifests and missing copies use the full sheet. On a real Elementor site whose sheets were already deferred by the
  critical CSS: 35-47% less CSS (11-23 KB brotli on the first page), every element's computed style identical in 5
  widths and 4 states, and no change in FCP, LCP or TBT, so it stays off there.
- **Measured backgrounds** (optional, off by default, needs critical CSS generation and lazy loading): the generator
  writes down which inline backgrounds (`style="background-image:url(...)"`) show on the first screen (+400 px) of the
  phone or the desktop; once the page signature matches, every other one waits for the lazy loader, the first two
  included (the fixed rule keeps them). A fixed/sticky element counts as first screen; backgrounds of another site or
  with a relative address stay. A changed page or a file without the list keeps the fixed rule. On a real Elementor
  home page, two call-to-action backgrounds far below the fold (127 KB) stopped loading up front, with the same pixels.
- Lazy loading: an inline layer list that starts with an image (`background-image:url(...), linear-gradient(...)`) is
  no longer deferred (the style was left as `style=", linear-gradient(...)"`).
- **Missing image dimensions** (optional, off by default): a real `<img>` without `width`/`height` gets them from the
  file on disk (`getimagesize`, header only), so the browser reserves the box before the image arrives (CLS). With one
  of the two in the tag, the other comes from the file's ratio. Only files of this site (same host and port, no `..`),
  jpg/png/gif/webp/avif. Left alone: a value that is not a whole number (`100%`, `auto`), data:, external and SVG
  sources, JavaScript lazy loading (`data-src`, `data-srcset`, `data-lazy-src`, `data-original`), an `<img>` in a
  `<picture>` with `<source media>` (art direction), a tag without sizes whose `srcset` is wider than the `src` file
  and anything that is not a real element. A JPEG rotated by EXIF gets its width and height swapped, as displayed.
  Check that the theme sets `height: auto` on images (most do), or a resized image would keep the file's height.

## 1.3.0

- **Security: an HTML reader instead of regular expressions.** Every change the plugin makes to a page (critical CSS
  sheets and signature, generator marker, script delay, minified copies, lazy loading, LCP preload, inline
  backgrounds) now goes through one reader that follows the browser's tokenizer rules: attributes with any quoting,
  comments (including `<!-->` and `--!>`), raw text (`script` with its escape states, `style`, `textarea`, `title`,
  `noscript`...), nested `<template>`, and svg/math (with HTML breaking out of them as in the browser), in one pass
  without backtracking. Before, regular expressions over the raw HTML matched text that only looked like a tag:
  - a `<link rel=stylesheet>` inside a script string or a comment was taken as a sheet and rewritten (the visitor got
    different JavaScript) or marked the page unverifiable;
  - a `<script>` or `<!--` inside an attribute hid the following real sheets and scripts from the checks, and a
    `"<!--"` / `"-->"` pair across two scripts dropped the code between them from the signature (an edit there kept
    stale critical CSS);
  - a `"</head>"` inside a string received the marker and the preloads;
  - on very large pages the expressions hit the PCRE limit.
  A page the reader cannot read is served unchanged and reported as unverifiable, never as checked.
- **Script delay:** `type`, `src` and `data-openspeed-nodelay` come from the parsed attributes (unquoted `src` is
  delayed; `type=` or `src=` inside another attribute no longer counts; a repeated `src` is renamed too); a script
  inside `<template>` is left alone.
- **Font preload (optional, `preload_fonts`):** the generator records the web fonts that draw the visible first
  screen (both axes, after clipping, visible, the first family of the list with an `@font-face`, only the
  `unicode-range` subsets of the characters drawn, icon fonts in `::before`/`::after`), at most the 2 that cover the
  largest area, and the plugin preloads them right after `<meta charset>`. Only files that exist; an equivalent old
  preload (same font, no `media`) is removed, a conditional one stays. Measured live on a real Elementor site
  (phone, throttled): layout shift 0.003-0.127 to 0 on all 5 pages; compared to a late hand-written preload, first
  paint and LCP about 0.05 s faster; compared to no preload at all, about 0.3 s slower (the fonts compete with the
  CSS), which is the trade.
- **Generator marker version 2:** the copy the generator opens comes without the page's real font preloads, and with
  the count of real delayed scripts (it no longer counts text in the HTML). Critical CSS files of version 1 are rebuilt
  once (the page asks for it).
- Tests: `tests/html-reader.php` (no WordPress needed) with the cases above.

## 1.2.0

- **Critical CSS** (`server/bin/wp-openspeed-critical`, `server/critical`): for each page, the CSS rules its first
  screen uses (phone 412x915 and desktop 1366x900, before any interaction, plus 400 px) go inline and the full
  stylesheets load without blocking in their original place, with a `<noscript>` fallback. Measured on the server by
  Chromium in a throwaway container (own uid, no capabilities, read-only, only `DATA_DIR` mounted, no internet: every
  request is served by the generator from nginx). Fonts kept only when downloaded, unused keyframes dropped, relative
  `url()` made root-relative, output minified.
- **Never stale:** a page gets its critical CSS only while it is the page that was measured. The signature covers the
  content of every stylesheet and every script that runs before the interaction, and the whole HTML (minus script
  bodies and comments). A mismatch serves the full CSS and records a request (`critical-stale`), which the preload job
  turns into a full refresh at most once every `CRITICAL_INTERVAL`. Pages using CSS or scripts that cannot be checked
  (served by PHP, third party, `@import`, `type=module`, or anything the browser loads that the plugin did not list)
  get none.
- The preload job runs the generator after the minified copies and before each full refresh; only changed pages are
  measured again; failures (including partial ones) are shown in the panel and retried every `CRITICAL_RETRY`, and a
  transient failure (429, 5xx) keeps the existing files. Requests with a query string are paced (700 ms) to fit nginx
  rate limits.
- Panel: Critical CSS card (status, pages covered, unverifiable pages, failures, rebuild button), on/off switch and
  page exclusions; `data-openspeed-nocritical` on a stylesheet; `?openspeed-nocritical=1` shows the generator marker.
- Tests: the e2e lab builds the generator and checks that the first screen with ONLY the critical CSS is
  pixel-identical to the full page on phone and desktop, plus staleness, limits, exclusions, failures and owners.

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
