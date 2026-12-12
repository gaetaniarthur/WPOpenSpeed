=== WP OpenSpeed ===
Tags: performance, cache, nginx, lazy load, delay javascript
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.4.0-rc.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Front-end performance with no public endpoints: delay JavaScript, lazy load, LCP priority, critical CSS and an nginx page cache panel.

== Description ==

WP OpenSpeed makes WordPress pages faster without adding attack surface:

* **Delay JavaScript** until the first visitor interaction (keyboard, mouse, touch, scroll). Scripts keep their order, run once, and code that waits for DOMContentLoaded, load or jQuery ready still runs. Tag managers run last.
* **Lazy load** images, iframes and inline backgrounds with native browser features. The first two images, hidden iframes and your exclusions load normally.
* **LCP priority**: the main image gets fetchpriority="high" and a preload per media query, so phones download only the mobile version.
* **Missing image dimensions** (optional): width and height read from the image file when the tag lacks them, so the page does not jump while images load.
* **Measured backgrounds** (optional, with critical CSS): inline backgrounds off the measured first screen wait until they come near, the first two included.
* **Only the used CSS** (optional, with critical CSS): the deferred sheets become copies with only the rules the page uses. Needs the `/openspeed-used/` nginx location.
* **Link prefetch** (optional): the page of a link the visitor rests the mouse on, or touches, starts downloading.
* **Preconnect** (optional): the server generator measures up to four origins for preconnect, including on pages with inline or third-party CSS.
* **Critical CSS** per page, measured on the server in a real browser (optional, needs Docker): the first screen shows without waiting for the full CSS, and a page that changed is never served with stale critical CSS.
* **Removes the emoji script** and **limits Heartbeat**.
* **Cloudflare HTML cache** (optional, off by default): edge caching for public HTML with browser revalidation and automatic origin-first purge. Follow the project README to set the Cloudflare Cache Rules and configure OPENSPEED_CF_TOKEN.
* **nginx page cache panel**: purge and preload everything, refresh one page, regenerate Elementor CSS, flush the object cache, preview the optimized page. Saving a post refreshes that page, the home page and the sitemaps right away.

Design rule: **no public route, no AJAX action, no file download, no code written to disk.** The page cache lives in nginx (fastcgi_cache), outside PHP. A full refresh is a request file that a server job (systemd timer) picks up. The refresh secret never reaches PHP.

The HTML optimizations work on any server. The cache, refresh and preload parts need the nginx configuration and the preload job from the project repository (folder server/).

Translations: English and Brazilian Portuguese included.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/ and activate it. The HTML optimizations start right away.
2. Optional, for the page cache: follow the server guide in the project README (nginx include files, the secret generator and the preload timer), then add OPENSPEED_REFRESH_SECRET to wp-config.php.
3. Open the WP OpenSpeed menu: the "Server setup" card shows what is working.

== Frequently Asked Questions ==

= A script stopped working after activation =

Add part of its address or code to "Never delay these scripts" and purge the cache. A single script can also opt out with the attribute data-openspeed-nodelay.

= Does it work with Apache or without nginx? =

The HTML optimizations do. The page cache panel needs nginx with the provided configuration.

= Where are the settings stored? =

In one autoloaded option, openspeed_options. Stop the server jobs before uninstalling. Uninstall removes the option and pending requests. The request directory can retain custom files and a disabled cache generation marker for nginx.

== Changelog ==

= 1.4.0-rc.2 =
* Open compatible Elementor Pro navigation menus during delayed startup, with native navigation if scripting is unavailable.
* Close the menu on an outside tap even when the browser sends no click event.
* Share the GET cache entry with HEAD while preventing empty writes. Both nginx snippets must be updated together.
* Bypass page caching for WooCommerce sessions with or without edge caching.
* Update Chromium and support image retention during scheduled cleanup. Rebuild the server generator after updating.

= 1.4.0-rc.1 =
* Local release candidate. Optional optimizations remain opt-in.
* Added image dimensions, measured backgrounds, used CSS, preconnect, link prefetch and optional Cloudflare HTML caching.
* Retired URLs invalidate the origin cache even when edge caching is off. Update the matching nginx configuration.
* Preserve script events, responsive images and CSS resource paths. Use the full page when the HTML reader reaches its memory budget.
* Verify generated copies, retry incomplete sitemap inventories and resume long server jobs in batches.
* Report unconfirmed refresh requests in the dashboard. Stop server jobs before uninstalling.
* Upgrade the companion server scripts and rebuild the critical CSS generator before enabling the new options.

= 1.3.0 =
* Security: every change to the page now goes through an HTML reader that follows the browser's tokenizer rules. Text that only looked like a tag (a <link> inside a script string or a comment, a <script> or <!-- inside an attribute, a </head> inside a string) was being rewritten, changing the JavaScript visitors got, or hid real stylesheets from the critical CSS checks.
* Font preload (optional): the web fonts that draw the first screen, measured on the server, preloaded at the start of the <head>; the text no longer jumps when the font arrives.
* Critical CSS files are rebuilt once after the update (format version 2).

= 1.2.0 =
* Critical CSS made on the server, outside PHP-FPM (wp-openspeed-critical, a throwaway Chromium container): the first screen's rules inline, full stylesheets non-blocking, and a signature of the page, its stylesheets and early scripts so it is never stale.
* Panel card, on/off switch and page exclusions for critical CSS; the preload job runs it before each full refresh and retries failures.

= 1.1.0 =
* Minified CSS and JS made on the server, outside PHP-FPM (wp-openspeed-minify), with hashed file names and checks that never serve a stale copy.
* Full refresh confirmed before it counts as done (no answer from the old cache, at least one HTML page), retried with growing waits, interruptions detected; the panel shows why a refresh did not finish.
* The preload job no longer writes in the WordPress tree: the request is read as the web server user and the state lives in /var/lib/wp-openspeed.

= 1.0.0 =
* First public release.
