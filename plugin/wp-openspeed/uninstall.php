<?php
/**
 * Remove WordPress settings and requests after stopping the server timers (see README).
 * Leave a fresh disabled generation in place while nginx may still be serving the site.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/class-openspeed.php';

$openspeed_cleanup = static function () {
    $up = wp_upload_dir(null, false);
    if (!empty($up['error']) || empty($up['basedir']) || is_file(OpenSpeed::data_dir() . '/status/in-progress')) {
        return false;
    }
    $dir = trailingslashit($up['basedir']) . OpenSpeed::QUEUE_DIR;
    if (is_link($dir)) {
        return false;
    }
    if (!is_dir($dir)) {
        return !file_exists($dir);
    }
    $remove = static function ($name) use ($dir) {
        $path = $dir . '/' . $name;
        if (is_link($path)) {
            return false;
        }
        if (is_file($path)) {
            wp_delete_file($path);
            clearstatcache(true, $path);
        }
        return !file_exists($path);
    };
    $cleared = OpenSpeed_Cloudflare::retire_origin($dir, static function () use ($remove, $dir) {
        foreach (['renew-all', 'renew-all.taken', 'critical-stale', 'critical-stale.taken', 'status.json', 'edge-queue.json'] as $file) {
            if (!$remove($file)) {
                return false;
            }
        }
        // Preserve customized files under generic names.
        foreach (['ping.txt' => "wp-openspeed\n", 'index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\n"] as $file => $expected) {
            $path = $dir . '/' . $file;
            if (!is_link($path) && is_file($path) && @file_get_contents($path, false, null, 0, 128) === $expected && !$remove($file)) {
                return false;
            }
        }
        return true;
    });
    return $cleared && $remove('edge-worker.lock') && $remove('edge-state.lock');
};
if (!$openspeed_cleanup()) {
    wp_die(esc_html__('WP OpenSpeed could not retire the page cache. Wait for running jobs to finish, check the request directory permissions and retry deletion.', 'wp-openspeed'), '', ['response' => 409]);
}
unset($openspeed_cleanup);

wp_clear_scheduled_hook(OpenSpeed_Cloudflare::CRON);
delete_option(OpenSpeed::OPTION);
delete_transient('openspeed_origin_failed');
foreach (['all', 'css', 'object', 'cloudflare', 'minify', 'critical'] as $openspeed_action) {
    delete_transient('openspeed_lock_' . $openspeed_action);
}
