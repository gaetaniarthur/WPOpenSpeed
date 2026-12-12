<?php
// php tests/admin-refresh.php. Real admin actions and request files. No external calls.
PHP_SAPI === 'cli' || exit;
define('ABSPATH', sys_get_temp_dir() . '/openspeed-admin-' . bin2hex(random_bytes(8)) . '/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('OPENSPEED_FILE', __FILE__);
define('OPENSPEED_REFRESH_SECRET', str_repeat('x', 32));
define('OPENSPEED_CF_TOKEN', 'fixture');
const ACTION_PREFIX = 'openspeed_';
$uploads = WP_CONTENT_DIR . '/uploads';
$dir = $uploads . '/wp-openspeed';
$request = $dir . '/renew-all';
$state = $dir . '/edge-queue.json';
$zone = str_repeat('a', 32);
$off = ['cloudflare_zone_id' => ''];
$on = ['cloudflare_zone_id' => $zone, 'cloudflare_html_cache' => 1];
$home = 'http://localhost:8080/blog';
$settings = null;
$hooks = $locks = $http = [];
$transport = $persist = $flush = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
class ElementorFixture {}
class_alias(ElementorFixture::class, 'Elementor\Plugin');
class Redirect extends Exception {}
class WP_Error {}
function expect($ok, $label) { if (!$ok) { throw new RuntimeException($label); } }
function add_action($name, $callback) { $GLOBALS['hooks'][$name][] = $callback; }
function do_action($name, ...$args) { foreach ($GLOBALS['hooks'][$name] ?? [] as $fn) { $fn(...$args); } }
function add_filter() {}
function remove_filter() {}
function remove_action() {}
function plugin_basename($path) { return basename($path); }
function get_option($name, $default = null) {
    return match ($name) {
        'home' => home_url(), 'permalink_structure' => '/%postname%/',
        OpenSpeed::OPTION => $GLOBALS['settings'] ?? $default,
        default => $default,
    };
}
function update_option($name, $value) {
    global $settings, $persist;
    if (!$persist || $settings === $value) { return false; }
    $old = $settings;
    $settings = $value;
    if ($old === null) { do_action("add_option_$name", $name, $value); }
    else { do_action("update_option_$name", $old, $value); }
    return true;
}
function delete_option($name) {
    global $settings, $persist;
    if (!$persist || $settings === null) { return false; }
    do_action('delete_option', $name);
    $settings = null;
    do_action('deleted_option', $name);
    return true;
}
function get_transient($name) { return $GLOBALS['locks'][$name] ?? false; }
function set_transient($name, $value) { $GLOBALS['locks'][$name] = $value; }
function delete_transient($name) { unset($GLOBALS['locks'][$name]); }
function wp_upload_dir() { return ['basedir' => $GLOBALS['uploads']]; }
function wp_mkdir_p($dir) { return is_dir($dir) || @mkdir($dir, 0700, true); }
function wp_next_scheduled() { return true; }
function wp_json_encode($value) { return json_encode($value); }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function wp_unslash($value) { return $value; }
function wp_strip_all_tags($value) { return strip_tags($value); }
function sanitize_text_field($value) { return $value; }
function trailingslashit($value) { return rtrim($value, '/') . '/'; }
function untrailingslashit($value) { return rtrim($value, '/'); }
function home_url($path = '') { return $GLOBALS['home'] . $path; }
function absint($value) { return abs((int) $value); }
function get_post_status($id) { return $id === 7 ? 'publish' : 'draft'; }
function get_permalink() { return home_url('/pagina/'); }
function wp_cache_flush() { return $GLOBALS['flush']; }
function current_user_can($cap) { return $cap === 'manage_options'; }
function check_admin_referer($nonce) { $GLOBALS['nonce'] = $nonce; }
function wp_get_referer() { return false; }
function admin_url($path) { return $path; }
function add_query_arg($key, $value, $url) { return $value; }
function wp_safe_redirect($message) { throw new Redirect($message); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_remote_get($url, $args) {
    $headers = $args['headers'];
    $GLOBALS['http'][] = [parse_url($url, PHP_URL_PATH), parse_url($url, PHP_URL_QUERY), $headers['Host'], $headers['X-Forwarded-Proto']];
    return $GLOBALS['transport'] ? [] : new WP_Error();
}
function submit($action, $expected, $data = []) {
    $_POST = $_REQUEST = $data;
    $GLOBALS['nonce'] = null;
    try {
        do_action('admin_post_' . ACTION_PREFIX . $action);
        throw new RuntimeException("missing redirect: $action");
    } catch (Redirect $redirect) {
        expect($GLOBALS['nonce'] === ACTION_PREFIX . $action, "nonce: $action");
        expect($redirect->getMessage() === $expected, "$action expected $expected, got " . $redirect->getMessage());
    }
}
function single_request($path, $host = 'localhost:8080', $scheme = 'http') {
    global $http;
    expect($http === [[$path, null, $host, $scheme]], 'one canonical request for ' . $path);
    $http = [];
}
function consume_request() {
    global $request;
    expect(is_file($request) && count(file($request)) === 1, 'one full refresh request');
    unlink($request);
}
require __DIR__ . '/../plugin/wp-openspeed/includes/class-openspeed.php';
require __DIR__ . '/../plugin/wp-openspeed/includes/class-openspeed-admin.php';
OpenSpeed::init();
OpenSpeed_Admin::init();
try {
    submit('url', 'url', ['post_id' => 7]);
    single_request('/blog/pagina/');
    foreach (['pagina/', '/pagina/', '/blog/pagina/', home_url('/pagina/?q=1#fragment')] as $url) {
        submit('url', 'url', ['url' => $url]);
        single_request('/blog/pagina/');
    }
    submit('url', 'url', ['url' => '/servi%C3%A7os/?test=1']);
    single_request('/blog/servi%C3%A7os/');
    submit('url', 'url', ['url' => '/arquivo%20antigo/']);
    single_request('/blog/arquivo%20antigo/');
    foreach (['https://other.test/blog/', 'http://localhost/blog/', 'https://localhost:8080/blog/',
              'http://localhost:8080/outside/', '//other.test/', '/%2e%2e/other/'] as $url) {
        submit('url', 'url-bad', ['url' => $url]);
    }
    submit('url', 'url-bad', ['post_id' => 8]);
    expect(!$http, 'invalid URL must not reach transport');
    $home = 'https://site.test';
    submit('url', 'url', ['url' => '/']);
    single_request('/', 'site.test', 'https');
    submit('url', 'url', ['post_id' => 7]);
    single_request('/pagina/', 'site.test', 'https');
    $home = 'http://localhost:8080/blog';
    $transport = false;
    submit('url', 'noqueue', ['post_id' => 7]);
    single_request('/blog/pagina/');
    $transport = true;

    mkdir(WP_CONTENT_DIR, 0700, true);
    file_put_contents($uploads, 'blocked');
    submit('options', 'saved-partial', $off);
    expect(is_array($settings), 'settings saved before queue failure');
    submit('defaults', 'defaults-partial');
    expect($settings === null, 'defaults restored before queue failure');
    $actions = ['all', 'minify', 'critical', 'css'];
    foreach ($actions as $action) { submit($action, 'noqueue'); }
    $settings = $on;
    submit('cloudflare', 'cf-unavailable');
    submit('url', 'noqueue', ['post_id' => 7]);
    expect(!$http && !is_file($request) && !is_file($state), 'no fallback after a failed edge enqueue');
    $settings = null;
    unlink($uploads);
    foreach ($actions as $action) {
        submit($action, $action);
        submit($action, 'wait');
        consume_request();
    }
    $flush = false;
    submit('object', 'flush-failed');
    $flush = true;
    submit('object', 'object');
    $persist = false;
    submit('options', 'save-failed', $off);
    $settings = ['stored' => 1];
    submit('defaults', 'save-failed');
    expect(!is_file($request), 'no request on database error');
    $persist = true;
    submit('options', 'options', $off);
    consume_request();
    submit('options', 'options', $off);
    consume_request();
    submit('defaults', 'defaults');
    consume_request();

    $settings = $on;
    expect(!OpenSpeed_Cloudflare::enqueue([]), 'an empty batch cannot be confirmed');
    expect(!OpenSpeed_Cloudflare::enqueue(['https://other.test/blog/']) && !is_file($state), 'all URLs rejected');
    submit('url', 'url', ['url' => 'arquivo%20antigo/']);
    expect(is_file($state), 'encoded space must be queued');
    submit('url', 'url', ['post_id' => 7]);
    submit('url', 'url', ['url' => home_url('/pagina/?query=1')]);
    submit('url', 'url', ['url' => 'servi%C3%A7os/']);
    $pending = json_decode(file_get_contents($state), true)['jobs'][$zone]['pending'];
    expect(!$http && array_keys($pending) === [home_url('/arquivo%20antigo/'), home_url('/pagina/'), home_url('/servi%C3%A7os/')], 'deduplicated edge URLs');
    submit('cloudflare', 'cf-queued');
    expect(json_decode(file_get_contents($state), true)['jobs'][$zone]['pending'] === null, 'zone purge');
    unlink($state);
    submit('options', 'options', $off);
    consume_request();
    expect(is_file($state) && file_get_contents("$dir/edge-epoch") === 'off', 'old zone queued when disabling');
    unlink($state);
    submit('options', 'options', $on);
    consume_request();
    expect(is_file($state) && file_get_contents("$dir/edge-epoch") === 'edge', 'both queues when enabling');
    unlink($state);
    $locks = []; // Simulate expiration of the previous successful request's lock.
    mkdir($request);
    submit('all', 'noqueue');
    expect(is_file($state), 'edge accepted but local queue blocked');
    rmdir($request);
    unlink($state);
    mkdir($state);
    submit('all', 'noqueue');
    consume_request();
    rmdir($state);
    submit('all', 'all');
    consume_request();
    expect(is_file($state), 'both queues after recovery');
    unlink($state);
    mkdir($state);
    submit('defaults', 'defaults-partial');
    consume_request();
    expect($settings === null && !is_file($state), 'old zone failure reported separately');
    echo "OK: URLs, port, encoding, transport, settings, retries, actions, partial and complete queues\n";
} finally {
    if (is_dir($state)) { rmdir($state); }
    if (is_dir($request)) { rmdir($request); }
    if (is_file($uploads)) { unlink($uploads); }
    foreach (['renew-all', 'edge-queue.json', 'edge-epoch', 'edge-state.lock', 'index.php', 'ping.txt', '.htaccess'] as $file) {
        if (is_file("$dir/$file")) { unlink("$dir/$file"); }
    }
    foreach ([$dir, $uploads, WP_CONTENT_DIR, ABSPATH] as $folder) { @rmdir($folder); }
}
