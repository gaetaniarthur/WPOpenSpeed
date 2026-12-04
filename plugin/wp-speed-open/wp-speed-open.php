<?php
/**
 * Plugin Name:       WP Speed Open
 * Description:       Front-end performance with no public endpoints: delays JavaScript until the first visitor interaction, native lazy loading, LCP image priority, and a control panel for an nginx fastcgi page cache (purge, refresh on save, full preload).
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            WP Speed Open contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-speed-open
 * Domain Path:       /languages
 *
 * Design rule: no public route, no AJAX action, no file download and no code written to disk. The page cache lives in
 * nginx (see server/ in the repository); PHP only optimizes the HTML it sends and asks nginx to refresh pages.
 *
 * Optional constants (wp-config.php):
 *   WPSO_REFRESH_SECRET  secret header value that makes nginx refresh a cached page (32+ characters; the same
 *                              value goes into the nginx map). Without it, nothing is refreshed on save.
 *   WPSO_REFRESH_BASE    where PHP reaches nginx from the server side. Default: http://127.0.0.1
 *                              (Docker: the nginx service name, e.g. http://nginx).
 *   WPSO_CACHE_HEADER    response header that carries the cache status. Default: X-WPSO-Cache.
 *   WPSO_DISABLE         true: no HTML optimization at all (emergency switch; the panel keeps working).
 */
defined('ABSPATH') || exit;

define('WPSO_VERSION', '1.0.0');
define('WPSO_FILE', __FILE__);

require_once __DIR__ . '/includes/class-wpso.php';
WPSO::init();

add_action('init', static function () {
    // Needed for installs outside WordPress.org (GitHub, zip): the bundled translations live in /languages.
    load_plugin_textdomain('wp-speed-open', false, dirname(plugin_basename(WPSO_FILE)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
    // The panel and the admin bar menu are loaded only for administrators: visitors never load admin code.
    if (is_user_logged_in() && current_user_can('manage_options')) {
        require_once __DIR__ . '/includes/class-wpso-admin.php';
        WPSO_Admin::init();
    }
});
