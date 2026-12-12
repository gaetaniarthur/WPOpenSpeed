<?php
// php tests/cache-invalidation.php. Real hooks, files and locks, with local WordPress and HTTP stubs.
PHP_SAPI === 'cli' || exit;
define('ABSPATH', sys_get_temp_dir() . '/openspeed-' . bin2hex(random_bytes(8)) . '/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('OPENSPEED_DATA_DIR', ABSPATH . 'data');
define('OPENSPEED_REFRESH_SECRET', str_repeat('x', 32));
putenv('OPENSPEED_CF_TOKEN');
const DAY_IN_SECONDS = 86400;
$dir = WP_CONTENT_DIR . '/uploads/wp-openspeed';
$epoch = "$dir/edge-epoch";
$state = "$dir/edge-queue.json";
$hooks = $reads = $writes = $errors = [];
$zone = str_repeat('a', 32);
$active = false;
$category = [10 => 'old', 11 => 'new'];
$post = (object) ['ID' => 1, 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => 1, 'category' => 10, 'post_name' => 'first'];
$wp_rewrite = new class {
    public $pagination_base = 'page';
    public function using_permalinks() { return true; }
};
class WP_Term { public function __construct(public $term_id) {} }
function get_option($key, $default = null) {
    global $active, $zone;
    return match ($key) {
        'home' => home_url(), 'permalink_structure' => '/%postname%/',
        'openspeed_options' => ['cloudflare_html_cache' => $active, 'cloudflare_zone_id' => $zone],
        default => $default,
    };
}
function check($ok, $label) { if (!$ok) { throw new RuntimeException($label); } }
function add_action($key, $callback) { $GLOBALS['hooks'][$key][] = $callback; }
function fire($key, ...$args) { foreach ($GLOBALS['hooks'][$key] ?? [] as $callback) { $callback(...$args); } }
function add_filter() {}
function remove_filter() {}
function remove_action() {}
function apply_filters($key, $value) { return $value; }
function set_transient($key, $value) { $GLOBALS['errors'][$key] = $value; }
function wp_upload_dir() { return ['basedir' => WP_CONTENT_DIR . '/uploads']; }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0700, true); }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function wp_json_encode($data) { return json_encode($data); }
function wp_next_scheduled() { return true; }
function wp_is_post_revision() { return false; }
function wp_is_post_autosave() { return false; }
function get_post() { return $GLOBALS['post']; }
function get_post_type_object() { return (object) ['public' => true]; }
function is_post_type_viewable() { return true; }
function is_taxonomy_viewable() { return true; }
function is_object_in_taxonomy() { return true; }
function get_object_taxonomies() { return [(object) ['public' => true, 'name' => 'category']]; }
function get_the_terms() { return [new WP_Term(get_post()->category)]; }
function get_ancestors() { return []; }
function home_url($path = '') { return 'https://site.test' . $path; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function untrailingslashit($path) { return rtrim($path, '/'); }
function get_permalink($post) { return home_url('/' . (is_object($post) ? $post : get_post())->post_name . '/'); }
function get_term_link($id) { return home_url('/category/' . $GLOBALS['category'][$id] . '/'); }
function get_term_feed_link($id) { return get_term_link($id) . 'feed/'; }
function get_feed_link() { return home_url('/feed/'); }
function get_author_posts_url() { return home_url('/author/'); }
function get_author_feed_link() { return home_url('/author/feed/'); }
function get_post_type_archive_link() { return false; }
function get_post_type_archive_feed_link() { return false; }
function is_wp_error($result) { return $result === 'timeout'; }
function wp_remote_get($url) { $GLOBALS['reads'][] = parse_url($url, PHP_URL_PATH); return []; }
function wp_remote_retrieve_response_code($response) { return $response; }
function wp_remote_retrieve_body() { return '{"success":true}'; }
function wp_remote_retrieve_header() { return ''; }
function wp_remote_post($url, $args) {
    global $writes;
    $writes[] = json_decode($args['body'], true)['files'];
    if (count($writes) === 1) {
        check(OpenSpeed_Cloudflare::enqueue(['/new-edit/']), 'concurrent edit');
        return 429;
    }
    return count($writes) === 2 ? 'timeout' : 200;
}
function generation() { clearstatcache(); return (int) @filemtime($GLOBALS['epoch']); }
function change_post($key, $value) {
    global $post;
    $old = clone $post;
    fire('pre_post_update', 1);
    $post->$key = $value;
    fire('wp_after_insert_post', 1, $post, true, $old);
}
require __DIR__ . '/../plugin/wp-openspeed/includes/class-openspeed.php';
OpenSpeed::init();
try {
    change_post('post_title', 'edit');
    check(!generation(), 'ordinary edit must not rotate');
    $reads = [];
    change_post('post_name', 'second');
    check(file_get_contents($epoch) === 'off' && !is_file($state), 'origin only');
    check(!array_diff(['/first/', '/second/'], $reads), 'retired URL');
    $before = generation();
    $reads = [];
    fire('add_term_relationship', 1, 11, 'category');
    fire('delete_term_relationships', 1, [10], 'category');
    $post->category = 11;
    fire('shutdown');
    check(!array_diff(['/category/old/', '/category/new/'], $reads) && count($reads) === count(array_unique($reads)), 'term swap');
    check(generation() > $before, 'paginated archives');
    $reads = [];
    fire('edit_terms', 11, 'category');
    $category[11] = 'renamed';
    fire('edited_term', 11, 11, 'category');
    check(!array_diff(['/category/new/', '/category/renamed/'], $reads), 'term edit');
    $reads = [];
    fire('pre_delete_term', 11, 'category');
    fire('delete_term', 11, 11, 'category');
    check(in_array('/category/renamed/', $reads, true), 'term deletion');
    $reads = [];
    $comment = (object) ['comment_approved' => '1', 'comment_post_ID' => 1];
    fire('transition_comment_status', 'approved', 'unapproved', $comment);
    fire('transition_comment_status', 'unapproved', 'approved', $comment);
    fire('deleted_comment', 2, $comment);
    fire('transition_comment_status', 'delete', 'approved', $comment);
    check($reads === array_fill(0, 3, '/second/'), 'comment moderation');
    foreach (['draft', 'private', 'trash'] as $status) {
        $post->post_status = 'publish';
        $before = generation();
        change_post('post_status', $status);
        check(generation() > $before, $status);
    }
    $post->post_status = 'publish';
    $before = generation();
    fire('before_delete_post', 1);
    fire('deleted_post', 1);
    check(generation() > $before && !$writes && !$errors, 'permanent delete');
    unlink($epoch);
    mkdir($epoch);
    change_post('post_name', 'third');
    check(!empty($errors['openspeed_origin_failed']), 'generation write failure');
    rmdir($epoch);

    $active = true;
    define('OPENSPEED_CF_TOKEN', 'fixture');
    file_put_contents($epoch, 'edge');
    $before = generation();
    $urls = array_map(fn($i) => "/entry-$i/", range(1, 61));
    check(OpenSpeed_Cloudflare::enqueue($urls), 'queue');
    $epochs = [];
    for ($i = 0; $i < 6; $i++) {
        $queue = json_decode(file_get_contents($state), true);
        $queue['jobs'][$zone]['next'] = 0;
        file_put_contents($state, json_encode($queue));
        OpenSpeed_Cloudflare::run();
        $epochs[] = generation();
    }
    check(array_map('count', $writes) === [30, 30, 30, 30, 1, 1], 'chunks plus retries');
    check($writes[0] === $writes[1] && $writes[1] === $writes[2], '429 and timeout must retry the same batch');
    check(array_merge(...array_slice($writes, 2)) === array_map('home_url', [...$urls, '/new-edit/']), 'no lost edits');
    check($epochs[0] > $before && count(array_unique(array_slice($epochs, 0, 5))) === 1 && $epochs[5] > $epochs[4], 'one generation per snapshot');
    check(empty(json_decode(file_get_contents($state), true)['jobs']), 'queue drained');
    change_post('category', 10);
    $pending = json_decode(file_get_contents($state), true)['jobs'][$zone]['pending'];
    check(isset($pending[home_url('/category/renamed/page/5/')], $pending[home_url('/category/old/page/5/')]), 'archive pages');
    echo "OK: permalink, terms, comments, withdrawal, write failure, 61 URLs, 429, timeout, concurrent edit\n";
} finally {
    foreach (['edge-epoch', 'edge-state.lock', 'edge-worker.lock', 'edge-queue.json', 'ping.txt', 'index.php', '.htaccess'] as $file) {
        if (is_file("$dir/$file")) { unlink("$dir/$file"); }
    }
    foreach ([$dir, dirname($dir), WP_CONTENT_DIR, ABSPATH] as $folder) { @rmdir($folder); }
}
