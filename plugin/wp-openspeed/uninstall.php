<?php
/**
 * Removes WP OpenSpeed settings and the request folder (wp-content/uploads/wp-openspeed). The nginx cache itself is
 * outside WordPress: remove the server configuration separately (see server/ in the project).
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('openspeed_options');
wp_clear_scheduled_hook('openspeed_cf_purge');
foreach (['all', 'css', 'object', 'cloudflare'] as $openspeed_action) {
    delete_transient('openspeed_lock_' . $openspeed_action);
}
$openspeed_up = wp_upload_dir(null, false);
if (empty($openspeed_up['error'])) {
    $openspeed_dir = trailingslashit($openspeed_up['basedir']) . 'wp-openspeed';
    foreach (['renew-all', 'status.json', 'ping.txt', 'index.php', '.htaccess',
        'edge-epoch', 'edge-queue.json', 'edge-worker.lock', 'edge-state.lock'] as $openspeed_file) {
        if (is_file($openspeed_dir . '/' . $openspeed_file)) {
            wp_delete_file($openspeed_dir . '/' . $openspeed_file);
        }
    }
    if (is_dir($openspeed_dir)) {
        @rmdir($openspeed_dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- only if empty
    }
}
