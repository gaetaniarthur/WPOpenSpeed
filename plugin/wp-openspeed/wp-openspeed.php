<?php
/**
 * Plugin Name:       WP OpenSpeed
 * Description:       Front-end performance with no public endpoints: delays JavaScript until the first visitor interaction, native lazy loading, LCP image priority, CSS and JS minified on the server, critical CSS measured on the server, and a control panel for an nginx fastcgi page cache (purge, refresh on save, full preload).
 * Version:           1.4.0-rc.2
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            WP OpenSpeed contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-openspeed
 * Domain Path:       /languages
 *
 * Design rule: no public route, no AJAX action, no file download and no code written to disk. The page cache lives in
 * nginx (see server/ in the repository); PHP only optimizes the HTML it sends and asks nginx to refresh pages.
 *
 * Optional constants (wp-config.php):
 *   OPENSPEED_REFRESH_SECRET  secret header value that makes nginx refresh a cached page (32+ characters; the same
 *                              value goes into the nginx map). Required to warm individual URLs on save.
 *   OPENSPEED_REFRESH_BASE    where PHP reaches nginx from the server side. Default: http://127.0.0.1
 *                              (Docker: the nginx service name, e.g. http://nginx).
 *   OPENSPEED_CACHE_HEADER    response header that carries the cache status. Default: X-OpenSpeed-Cache.
 *   OPENSPEED_DATA_DIR        where WordPress reads the preload job state, the minified copies and the critical CSS
 *                              (read only).
 *                              Default: /var/lib/wp-openspeed (in Docker, mount it read-only at the same path).
 *   OPENSPEED_CF_TOKEN        zone-scoped Cache Purge token for the optional Cloudflare HTML cache.
 *   OPENSPEED_DISABLE         true: no HTML optimization at all (emergency switch; the panel keeps working).
 */
defined('ABSPATH') || exit;

define('OPENSPEED_VERSION', '1.4.0-rc.2');
define('OPENSPEED_FILE', __FILE__);

require_once __DIR__ . '/includes/class-openspeed.php';
OpenSpeed::init();
register_deactivation_hook(__FILE__, static fn() => wp_clear_scheduled_hook(OpenSpeed_Cloudflare::CRON));

add_action('init', static function () {
    // Needed for installs outside WordPress.org (GitHub, zip): the bundled translations live in /languages.
    load_plugin_textdomain('wp-openspeed', false, dirname(plugin_basename(OPENSPEED_FILE)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
    // The panel and the admin bar menu are loaded only for administrators: visitors never load admin code.
    if (is_user_logged_in() && current_user_can('manage_options')) {
        require_once __DIR__ . '/includes/class-openspeed-admin.php';
        OpenSpeed_Admin::init();
    }
});
