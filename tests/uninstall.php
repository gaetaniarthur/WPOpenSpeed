<?php
// php tests/uninstall.php. Simulate deactivation, busy workers, deletion and a new install.
PHP_SAPI === 'cli' || exit;
define('ABSPATH', sys_get_temp_dir() . '/openspeed-' . bin2hex(random_bytes(8)) . '/');
define('OPENSPEED_DATA_DIR', ABSPATH . 'data');
$plugin = __DIR__ . '/../plugin/wp-openspeed';
$cleared = $deleted = [];
function check($ok, $label) { if (!$ok) { throw new RuntimeException($label); } }
function register_deactivation_hook($file, $fn) { $GLOBALS['deactivate'] = $fn; }
function add_action() {}
function add_filter() {}
function remove_action() {}
function remove_filter() {}
function get_option($name, $default = null) { return $default; }
function wp_clear_scheduled_hook($key) { $GLOBALS['cleared'][] = $key; }
function delete_option($key) { $GLOBALS['deleted'][] = $key; }
function delete_transient($key) { $GLOBALS['deleted'][] = $key; }
function wp_upload_dir() { return ['basedir' => ABSPATH . 'uploads']; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function wp_mkdir_p($path) { return mkdir($path, 0700, true); }
function wp_delete_file($path) { return unlink($path); }
function esc_html__($message) { return $message; }
function wp_die($message, $title, $args) { throw new LogicException($message, $args['response']); }
function expect_busy() {
    try {
        require $GLOBALS['plugin'] . '/uninstall.php';
        throw new RuntimeException('deletion should have been deferred');
    } catch (LogicException $e) {
        check($e->getCode() === 409 && !$GLOBALS['deleted'], 'deferred deletion');
    }
}
require $plugin . '/wp-openspeed.php';
$dir = OpenSpeed::queue_dir();
$files = ['critical-stale', 'critical-stale.taken', 'renew-all.taken', 'renew-all', 'edge-queue.json', 'status.json'];
$epoch = "$dir/edge-epoch";
$running = OPENSPEED_DATA_DIR . '/status/in-progress';
try {
    foreach ($files as $file) { file_put_contents("$dir/$file", 'pending'); }
    file_put_contents("$dir/local.txt", 'local');
    file_put_contents("$dir/.htaccess", 'custom');
    file_put_contents($epoch, 'edge');
    $before = filemtime($epoch);
    $deactivate();
    check($cleared === ['openspeed_cf_purge'] && is_file("$dir/renew-all"), 'deactivation');
    define('WP_UNINSTALL_PLUGIN', 'wp-openspeed/wp-openspeed.php');
    mkdir(dirname($running), 0700, true);
    file_put_contents($running, 'running');
    expect_busy();
    check(is_file($running), 'server state');
    unlink($running);
    foreach (['edge-worker.lock', 'edge-state.lock'] as $file) {
        $lock = fopen("$dir/$file", 'c');
        check(flock($lock, LOCK_EX | LOCK_NB), 'fixture lock');
        expect_busy();
        fclose($lock);
    }
    check(file_get_contents($epoch) === 'edge' && is_file("$dir/critical-stale.taken"), 'active worker');
    require $plugin . '/uninstall.php';
    clearstatcache();
    check(file_get_contents($epoch) === 'off' && filemtime($epoch) > $before, 'fresh disabled generation');
    check(file_get_contents("$dir/local.txt") === 'local' && file_get_contents("$dir/.htaccess") === 'custom', 'foreign files');
    check(!array_diff(['openspeed_options', 'openspeed_origin_failed', 'openspeed_lock_minify', 'openspeed_lock_critical'], $deleted), 'settings and locks');
    foreach ([...$files, 'edge-worker.lock', 'edge-state.lock', 'ping.txt'] as $file) {
        check(!file_exists("$dir/$file"), $file);
    }
    check(OpenSpeed::queue_dir() === $dir && is_file("$dir/ping.txt"), 'reinstall');
    check(file_get_contents("$dir/.htaccess") === 'custom', 'custom rules survive reinstall');
    foreach ($files as $file) { check(!file_exists("$dir/$file"), 'no stale ' . $file); }
    echo "OK: deactivation, active preload, worker and state locks, disabled generation, file preservation, reinstall\n";
} finally {
    foreach ([...$files, 'edge-worker.lock', 'edge-state.lock', 'ping.txt', 'index.php', '.htaccess', 'local.txt', 'edge-epoch'] as $file) {
        if (is_file("$dir/$file")) { unlink("$dir/$file"); }
    }
    if (is_file($running)) { unlink($running); }
    foreach ([$dir, dirname($dir), dirname($running), OPENSPEED_DATA_DIR, ABSPATH] as $folder) { @rmdir($folder); }
}
