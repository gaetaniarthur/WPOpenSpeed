<?php
/**
 * Removes WP Speed Open settings and the request folder (wp-content/uploads/wp-speed-open). The nginx cache itself is
 * outside WordPress: remove the server configuration separately (see server/ in the project).
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('wpso_options');
foreach (['all', 'css', 'object'] as $wpso_action) {
    delete_transient('wpso_lock_' . $wpso_action);
}
$wpso_up = wp_upload_dir(null, false);
if (empty($wpso_up['error'])) {
    $wpso_dir = trailingslashit($wpso_up['basedir']) . 'wp-speed-open';
    foreach (['renew-all', 'status.json', 'ping.txt', 'index.php', '.htaccess'] as $wpso_file) {
        if (is_file($wpso_dir . '/' . $wpso_file)) {
            wp_delete_file($wpso_dir . '/' . $wpso_file);
        }
    }
    if (is_dir($wpso_dir)) {
        @rmdir($wpso_dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- only if empty
    }
}
