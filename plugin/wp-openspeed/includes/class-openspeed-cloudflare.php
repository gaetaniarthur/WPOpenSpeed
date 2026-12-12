<?php
/**
 * Optional Cloudflare HTML cache and its asynchronous origin-first purge queue.
 */
defined('ABSPATH') || exit;

final class OpenSpeed_Cloudflare {
    const DEFAULT_TTL = 2592000;
    const CRON = 'openspeed_cf_purge';
    const EPOCH = 'edge-epoch';
    const STATE = 'edge-queue.json';
    const API = 'https://api.cloudflare.com/client/v4/zones/';
    private static $previous = [];
    private static $terms = [];
    private static $related = [];

    public static function settings() {
        $saved = (array) get_option(OpenSpeed::OPTION, []);
        return [
            'enabled' => !empty($saved['cloudflare_html_cache']),
            'zone' => self::zone($saved['cloudflare_zone_id'] ?? ''),
            'ttl' => self::ttl($saved['cloudflare_ttl'] ?? self::DEFAULT_TTL),
        ];
    }

    public static function zone($value) {
        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/i', $value) && $value !== self::token() ? strtolower($value) : '';
    }

    public static function ttl($value) {
        return is_numeric($value) ? max(60, min(self::DEFAULT_TTL, (int) $value)) : self::DEFAULT_TTL;
    }

    private static function token() {
        // wp-config constant first, then the environment variable (e.g. set in Docker/Coolify).
        $value = defined('OPENSPEED_CF_TOKEN') ? OPENSPEED_CF_TOKEN : getenv('OPENSPEED_CF_TOKEN');
        $value = is_string($value) ? trim($value) : '';
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]+\z/', $value) ? $value : '';
    }

    public static function has_token() {
        return self::token() !== '';
    }

    public static function active($settings = null) {
        $settings = $settings ?? self::settings();
        return $settings['enabled'] && $settings['zone'] !== '' && self::has_token() && !(defined('OPENSPEED_DISABLE') && OPENSPEED_DISABLE);
    }

    private static function dir() {
        return OpenSpeed::queue_dir();
    }

    public static function init() {
        add_filter('cron_schedules', static function ($schedules) {
            $schedules[self::CRON] = ['interval' => 60, 'display' => self::CRON];
            return $schedules;
        });
        add_action(self::CRON, [__CLASS__, 'run']);
        add_action('update_option_' . OpenSpeed::OPTION, [__CLASS__, 'settings_changed'], 10, 2);
        add_action('add_option_' . OpenSpeed::OPTION, static fn($name, $value) => self::settings_changed([], $value), 10, 2);
        add_action('delete_option', static function ($name) {
            if ($name === OpenSpeed::OPTION && !defined('WP_UNINSTALL_PLUGIN')) {
                $old = self::settings();
                if ($old['enabled'] && $old['zone'] !== '') {
                    add_action('deleted_option', static function ($deleted) use ($old) {
                        if ($deleted === OpenSpeed::OPTION) {
                            self::$settings_queued = self::enqueue(null, $old['zone'], true) && self::$settings_queued;
                        }
                    });
                }
            }
        });
        add_action('pre_post_update', static fn($id) => self::remember($id));
        add_action('wp_trash_post', static fn($id) => self::remember($id));
        add_action('before_delete_post', static fn($id) => self::remember($id));
        // Includes approved -> delete, after WordPress has cleared the deleted comment from its cache.
        add_action('transition_comment_status', static function ($new, $old, $comment) {
            if ($new !== $old && ($new === 'approved' || $old === 'approved')) {
                OpenSpeed::refresh_urls([get_permalink($comment->comment_post_ID)]);
            }
        }, 10, 3);
        add_action('edit_terms', [__CLASS__, 'remember_term'], 10, 2);
        add_action('pre_delete_term', [__CLASS__, 'remember_term'], 10, 2);
        add_action('edited_term', [__CLASS__, 'term_changed'], 10, 3);
        add_action('delete_term', static fn($id, $tt, $tax) => self::term_changed($id, $tt, $tax, true), 10, 3);
        add_action('add_term_relationship', [__CLASS__, 'remember_relationship'], 10, 3);
        add_action('delete_term_relationships', [__CLASS__, 'remember_relationship'], 10, 3);
        add_action('admin_notices', [__CLASS__, 'origin_notice']);
        if (!self::active()) {
            return;
        }
        // Deny first: PHP redirects, partial/streamed pages and non-template responses cannot opt in.
        add_action('init', static function () {
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                header('Cloudflare-CDN-Cache-Control: no-store');
                header('X-Accel-Expires: 0');
            }
        }, PHP_INT_MIN);
        add_action('template_redirect', [__CLASS__, 'buffer'], PHP_INT_MAX - 1);
        add_filter('exit_on_http_head', static fn($exit) => self::request_is_public() ? false : $exit);
        add_action('init', [__CLASS__, 'schedule']);
        $widget = static function ($name) {
            if ($name === 'sidebars_widgets' || strpos($name, 'widget_') === 0) {
                OpenSpeed::request_full_refresh('widget');
            }
        };
        add_action('updated_option', $widget);
        add_action('added_option', $widget);
        add_action('deleted_option', $widget);
        add_action('wp_delete_nav_menu', static fn() => OpenSpeed::request_full_refresh('menu deleted'));
    }

    private static $settings_queued = true;

    public static function settings_queued() {
        return self::$settings_queued;
    }

    public static function settings_changed($old, $new) {
        $old = (array) $old;
        $new = (array) $new;
        $old_zone = !empty($old['cloudflare_html_cache']) ? self::zone($old['cloudflare_zone_id'] ?? '') : '';
        $current = self::settings();
        if ($old_zone !== '' && (!$current['enabled'] || $old_zone !== $current['zone'])) {
            self::$settings_queued = self::enqueue(null, $old_zone, true) && self::$settings_queued;
        }
        if (self::active($current)) {
            $rotate = $old_zone !== $current['zone'] || ($old['cloudflare_ttl'] ?? null) !== ($new['cloudflare_ttl'] ?? null);
            self::$settings_queued = self::enqueue(null, $current['zone'], $rotate) && self::$settings_queued;
        }
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 15, self::CRON, self::CRON);
        }
    }

    private static function rotate($dir, $enabled) {
        $path = $dir . '/' . self::EPOCH;
        clearstatcache(true, $path);
        // nginx's static ETag is based on mtime and size. Always advance it, even inside the same second.
        return self::write($path, $enabled ? 'edge' : 'off', max(time(), (int) @filemtime($path) + 1));
    }

    // Uninstall must never restore the pre-generation cache key or remove work in progress.
    public static function retire_origin($dir, $cleanup) {
        $locks = [];
        try {
            foreach (['edge-worker.lock', 'edge-state.lock'] as $file) {
                $path = $dir . '/' . $file;
                if (is_link($path) || !($lock = self::lock($path, LOCK_EX | LOCK_NB))) {
                    return false;
                }
                $locks[] = $lock;
            }
            return !is_link($dir . '/' . self::EPOCH) && self::rotate($dir, false) && $cleanup();
        } finally {
            foreach ($locks as $lock) {
                fclose($lock);
            }
        }
    }

    private static function write($path, $data, $mtime = null) {
        $tmp = @tempnam(dirname($path), '.edge-');
        if ($tmp === false) {
            return false;
        }
        $ok = @file_put_contents($tmp, $data) === strlen($data)
            && ($mtime === null || (@chmod($tmp, 0644) && @touch($tmp, $mtime)))
            && @rename($tmp, $path);
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok;
    }

    private static function state($dir) {
        return (array) json_decode((string) @file_get_contents($dir . '/' . self::STATE), true);
    }

    private static function lock($path, $mode) {
        $file = @fopen($path, 'c');
        if ($file !== false && !flock($file, $mode)) {
            fclose($file);
            return false;
        }
        return $file;
    }

    // A distinct runner lock covers network I/O. The short state lock only covers reads and atomic writes.
    private static function with_state($dir, $update) {
        $lock = self::lock($dir . '/edge-state.lock', LOCK_EX);
        if (!$lock) {
            return false;
        }
        try {
            $state = self::state($dir);
            $before = $state;
            $result = $update($state);
            if ($state !== $before) {
                $json = wp_json_encode($state);
                if ($json === false || !self::write($dir . '/' . self::STATE, $json)) {
                    return false;
                }
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private static function request_is_public() {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $path = wp_unslash($_SERVER['REQUEST_URI'] ?? '');
        if (($_SERVER['OPENSPEED_CF_BLOCK'] ?? '11') !== '00') {
            return false;
        }
        $canonical = self::url(wp_unslash($_SERVER['HTTP_HOST'] ?? ''), $path, $_SERVER['OPENSPEED_CF_PROTO'] ?? (is_ssl() ? 'https' : 'http'));
        return in_array($method, ['GET', 'HEAD'], true) && $canonical
            && ($_SERVER['HTTP_COOKIE'] ?? '') === '' && ($_SERVER['HTTP_AUTHORIZATION'] ?? '') === ''
            && ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '') === '' && !isset($_SERVER['PHP_AUTH_USER'])
            && !$_COOKIE && !is_user_logged_in() && !is_admin() && !wp_doing_ajax() && !wp_doing_cron()
            && !is_feed() && !is_search() && !is_date() && !is_preview() && !is_customize_preview() && !is_embed() && !is_404()
            && !(defined('REST_REQUEST') && REST_REQUEST) && !(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)
            && (int) get_query_var('paged') <= 5 && (int) get_query_var('page') <= 1
            && !post_password_required() && !(is_singular() && (!is_post_publicly_viewable(get_post()) || get_post_field('post_password') !== ''))
            && !(function_exists('is_cart') && is_cart()) && !(function_exists('is_checkout') && is_checkout())
            && !(function_exists('is_account_page') && is_account_page());
    }

    public static function buffer() {
        if (headers_sent()) {
            return;
        }
        // Keep nginx's normal TTL for successfully inspected HTML only; excluded responses cannot populate the new key.
        $settings = self::settings();
        $dir = dirname(rtrim(wp_upload_dir(null, false)['basedir'], '/') . '/' . OpenSpeed::QUEUE_DIR . '/' . self::EPOCH);
        $mtime = @filemtime($dir . '/' . self::EPOCH);
        if (!self::active($settings) || $mtime === false
            || wp_unslash($_SERVER['OPENSPEED_CF_EPOCH'] ?? '') !== sprintf('"%x-4"', $mtime) || !self::request_is_public()) {
            return;
        }
        ob_start(static function ($html, $phase) use ($settings) {
            $complete = ($phase & (PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL))
                === (PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL)
                && !($phase & PHP_OUTPUT_HANDLER_CLEAN) && !headers_sent() && http_response_code() === 200
                && !(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) && session_status() !== PHP_SESSION_ACTIVE
                && stripos($html, '</html>') !== false && self::public_headers();
            if (!$complete || !apply_filters('openspeed_cf_public_html', true)) {
                return $html;
            }
            $nonce = preg_match('~(?:nonce|csrf|xsrf|authenticity_token)[\w.-]*["\x27]?\s*(?:[=:]|["\x27]?\s|>)~i', $html);
            if ($nonce === 0) {
                // Disk copies can be retired after 48h. Allow for nginx's own 10h cache and delayed purge.
                $ttl = preg_match('~/(?:openspeed-min|openspeed-used)/~i', $html) ? min(86400, $settings['ttl']) : $settings['ttl'];
                header('Cache-Control: public, max-age=0, s-maxage=' . $ttl);
                header('Cloudflare-CDN-Cache-Control: public, max-age=' . $ttl);
                header('X-Accel-Expires: 36000');
            } elseif ($nonce === 1) {
                // A nonce keeps the page off the edge, but a complete public page keeps nginx's 10h cache, as with the option off.
                header('X-Accel-Expires: 36000');
            }
            return $html;
        });
    }

    private static function public_headers() {
        $html = false;
        foreach (headers_list() as $header) {
            [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
            switch (strtolower($name)) {
                case 'set-cookie':
                case 'location':
                    return false;
                case 'content-type':
                    $html = (bool) preg_match('/^\s*text\/html(?:\s*;|$)/i', $value);
                    break;
                case 'vary':
                    if (strcasecmp(trim($value), 'Accept-Encoding') !== 0) {
                        return false;
                    }
                    break;
                case 'cache-control':
                case 'cdn-cache-control':
                    if (preg_match('/(?:^|[,\s])(?:no-cache|no-store|private)(?:[,\s=]|$)/i', $value)) {
                        return false;
                    }
                    break;
                case 'content-security-policy':
                    if (stripos($value, "'nonce-") !== false) {
                        return false;
                    }
                    break;
            }
        }
        return $html;
    }

    // Emit only the canonical scheme, authority and slash form; plain permalinks (queries) cannot be cached.
    private static function normalized($value) {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            return '';
        }
        $home = wp_parse_url((string) get_option('home'));
        $p = wp_parse_url($value);
        if (!$p || !isset($home['scheme'], $home['host']) || isset($p['query']) || isset($p['user'])
            || isset($p['pass']) || (isset($p['scheme']) && !in_array(strtolower($p['scheme']), ['http', 'https'], true))
            || (isset($p['host']) && strcasecmp($p['host'], $home['host']) !== 0)
            || (isset($p['port']) && $p['port'] !== ($home['port'] ?? (strtolower($p['scheme'] ?? $home['scheme']) === 'https' ? 443 : 80)))) {
            return '';
        }
        $path = $p['path'] ?? '/';
        $base = rtrim($home['path'] ?? '/', '/');
        if ($path[0] !== '/' || strpos($path, '//') !== false || ($base !== '' && $path !== $base && strpos($path, $base . '/') !== 0)) {
            return '';
        }
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as &$segment) {
            $segment = rawurldecode($segment);
            if ($segment === '.' || $segment === '..' || preg_match('/[\x00-\x1f\x7f\/\\\\?#]/', $segment)) {
                return '';
            }
            $segment = rawurlencode($segment);
        }
        unset($segment);
        $path = '/' . implode('/', $segments);
        if ($path !== '/' && ($path === $base || substr((string) get_option('permalink_structure'), -1) === '/')
            && !preg_match('~\.[a-z0-9]+$~i', $path)) {
            $path .= '/';
        }
        return strtolower($home['scheme'] . '://' . $home['host']) . (isset($home['port']) ? ':' . $home['port'] : '') . $path;
    }

    private static function url($host, $path, $scheme) {
        if (!in_array($scheme, ['http', 'https'], true) || !preg_match('/\A[A-Za-z0-9.:\[\]-]+\z/', $host)
            || $path === '' || $path[0] !== '/' || strpos($path, '?') !== false) {
            return false;
        }
        $relative = wp_parse_url((string) get_option('home'), PHP_URL_PATH) ?: '/';
        $local = (string) substr($path, strlen(rtrim($relative, '/')));
        if (preg_match('~(?:^|/)(?:wp-admin|wp-json|feed|cart|checkout|my-account)(?:/|$)|^/[^/]+\.php(?:/|$)~i', rawurldecode($local))) {
            return false;
        }
        $full = strtolower($scheme . '://' . $host) . $path;
        return $full === self::normalized($full);
    }

    private static function archives($base, $feed = '') {
        if (!$base || is_wp_error($base)) {
            return [];
        }
        global $wp_rewrite;
        $urls = [$base, $feed];
        if ($wp_rewrite->using_permalinks()) {
            for ($i = 2; $i <= 5; $i++) {
                $urls[] = trailingslashit($base) . $wp_rewrite->pagination_base . '/' . $i;
            }
        }
        return $urls;
    }

    public static function origin_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_transient('openspeed_origin_failed')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not invalidate the origin cache. Check queue permissions and verify removed URLs before relying on the cache.', 'wp-openspeed') . '</p></div>';
        } elseif ((OpenSpeed::refresh_secret() !== '' || self::active()) && !isset($_SERVER['OPENSPEED_CF_BLOCK'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('The nginx page-cache configuration is missing the origin generation. Update the nginx snippets and verify removed URLs.', 'wp-openspeed') . '</p></div>';
        }
    }

    // A retired permalink can disappear from the sitemap. Invalidate the namespace before warming URLs.
    private static function invalidate($urls, $rotate = false) {
        $urls = array_values(array_unique(array_filter($urls, 'is_string')));
        if (self::active()) {
            if (!self::enqueue($urls, '', $rotate)) {
                set_transient('openspeed_origin_failed', 1, DAY_IN_SECONDS);
            }
            return;
        }
        if ($rotate) {
            $dir = self::dir();
            if ($dir === '' || !self::with_state($dir, static fn(&$state) => self::rotate($dir, false))) {
                set_transient('openspeed_origin_failed', 1, DAY_IN_SECONDS);
            }
        }
        OpenSpeed::refresh_urls($urls);
    }

    private static function term_urls($id, $taxonomy) {
        $base = get_term_link((int) $id, $taxonomy);
        if (!$base || is_wp_error($base)) {
            return [];
        }
        return self::active() ? self::archives($base, get_term_feed_link($id, $taxonomy)) : [$base];
    }

    public static function remember_term($id, $taxonomy) {
        if (is_taxonomy_viewable($taxonomy)) {
            self::$terms[$taxonomy][$id] = self::term_urls($id, $taxonomy);
        }
    }

    public static function term_changed($id, $tt, $taxonomy, $deleted = false) {
        if (!is_taxonomy_viewable($taxonomy)) {
            return;
        }
        $old = self::$terms[$taxonomy][$id] ?? [];
        unset(self::$terms[$taxonomy][$id]);
        $new = $deleted ? [] : self::term_urls($id, $taxonomy);
        self::invalidate(array_merge($old, $new, [home_url('/')]), true);
    }

    // Direct term changes can skip wp_after_insert_post. Wait for WordPress to clear its term caches.
    public static function remember_relationship($id, $tt, $taxonomy) {
        if (isset(self::$previous[$id]) || !empty(self::$terms[$taxonomy]) || !is_taxonomy_viewable($taxonomy)) {
            return;
        }
        $post = get_post($id);
        if (!$post || $post->post_status !== 'publish' || !is_object_in_taxonomy($post->post_type, $taxonomy)) {
            return;
        }
        self::remember($id);
        if (isset(self::$previous[$id])) {
            if (!self::$related) {
                add_action('shutdown', [__CLASS__, 'flush_relationships']);
            }
            self::$related[$id] = true;
        }
    }

    public static function flush_relationships() {
        foreach (array_keys(self::$related) as $id) {
            $post = get_post($id);
            if ($post) {
                self::post_changed($post, null, true);
            } else {
                self::post_deleted($id);
            }
        }
    }

    private static function post_urls($post) {
        $id = $post->ID;
        $edge = self::active();
        $urls = [get_permalink($post)];
        if ($edge) {
            $urls = array_merge($urls, self::archives(home_url('/'), get_feed_link()),
                self::archives(get_author_posts_url($post->post_author), get_author_feed_link($post->post_author)),
                self::archives(get_post_type_archive_link($post->post_type), get_post_type_archive_feed_link($post->post_type)));
        } else {
            $urls[] = home_url('/');
            $urls[] = home_url('/wp-sitemap.xml');
            $urls[] = home_url('/sitemap_index.xml');
            $urls[] = home_url('/' . $post->post_type . '-sitemap.xml');
        }
        $posts_page = (int) get_option('page_for_posts');
        if ($posts_page) {
            $urls = array_merge($urls, $edge ? self::archives(get_permalink($posts_page)) : [get_permalink($posts_page)]);
        }
        foreach (get_object_taxonomies($post->post_type, 'objects') as $tax) {
            if (!$tax->public) {
                continue;
            }
            foreach ((array) get_the_terms($id, $tax->name) as $term) {
                if ($term instanceof WP_Term) {
                    $terms = array_merge([$term->term_id], get_ancestors($term->term_id, $tax->name, 'taxonomy'));
                    foreach ($terms as $term_id) {
                        $urls = array_merge($urls, self::term_urls($term_id, $tax->name));
                    }
                }
            }
        }
        return $urls;
    }

    public static function remember($id) {
        if (isset(self::$previous[$id])) {
            return;
        }
        $post = get_post($id);
        if ($post && $post->post_status === 'publish' && is_post_type_viewable($post->post_type)) {
            self::$previous[$id] = self::post_urls($post);
        }
    }

    public static function post_changed($post, $before = null, $direct = false) {
        $previous = self::$previous[$post->ID] ?? [];
        if (!$direct && isset(self::$related[$post->ID]) && (!$before || $before->post_status !== 'publish')) {
            $previous = [];
        }
        unset(self::$previous[$post->ID], self::$related[$post->ID]);
        if (!$previous && $before && $before->post_status === 'publish') {
            $previous = self::post_urls($before);
        }
        $current = $post->post_status === 'publish' ? self::post_urls($post) : [];
        if (!$previous && !$current) {
            return;
        }
        $retired = $previous && (!$current || $previous[0] !== $current[0]
            || ($before && ($before->post_password ?? '') !== ($post->post_password ?? ''))
            || (!self::active() && (array_diff($previous, $current) || array_diff($current, $previous))));
        $urls = array_merge($previous, $current);
        $urls = (array) apply_filters('openspeed_refresh_urls', $urls, $post);
        self::invalidate($urls, $retired);
    }

    public static function post_deleted($id) {
        if (isset(self::$previous[$id])) {
            $urls = self::$previous[$id];
            unset(self::$previous[$id], self::$related[$id]);
            self::invalidate($urls, true);
        }
    }

    private static function merge(&$state, $zone, $urls) {
        if ($urls === []) {
            return;
        }
        $job = $state['jobs'][$zone] ?? ['pending' => [], 'next' => time() + 10];
        unset($job['origin_ready']);
        if ($urls === null) {
            unset($job['remaining']);
        }
        $job['pending'] = $urls === null || $job['pending'] === null ? null : $job['pending'] + $urls;
        $state['jobs'][$zone] = $job;
    }

    /** Null requests the entire zone. Every other request becomes a set of canonical URLs. */
    public static function enqueue($urls = null, $zone = '', $rotate = false) {
        if ($zone === '') {
            $settings = self::settings();
            if (!self::active($settings)) {
                return false;
            }
            $zone = $settings['zone'];
        }
        if (self::zone($zone) === '' || ($dir = self::dir()) === '') {
            return false;
        }
        if ($urls !== null) {
            $urls = array_fill_keys(array_filter(array_map([__CLASS__, 'normalized'], $urls)), true);
            if (!$urls && !$rotate) { return false; }
        }
        $ok = self::with_state($dir, static function (&$state) use ($zone, $urls, $rotate, $dir) {
            self::merge($state, $zone, $urls);
            if ($rotate) {
                if (!self::rotate($dir, self::active())) {
                    return false;
                }
                if (isset($state['jobs'][$zone])) {
                    $state['jobs'][$zone]['origin_ready'] = true;
                }
            }
            return true;
        });
        self::schedule();
        return $ok;
    }

    private static function collect_critical(&$state, $zone) {
        // The generator already writes each finished page atomically. Read only files changed since the previous scan.
        // Use a closed time window so a rename racing the scan will be seen on the following run.
        $cutoff = time() - 2;
        $last = $state['critical_until'] ?? 0;
        $dir = OpenSpeed::data_dir() . '/critical/pages';
        if (!is_dir($dir) || $last >= $cutoff) {
            return;
        }
        $files = @scandir($dir);
        if ($files === false) {
            return;
        }
        $urls = [];
        foreach ($files as $name) {
            if (!preg_match('/\A[a-f0-9]{32}\.json\z/', $name)) {
                continue;
            }
            $file = $dir . '/' . $name;
            clearstatcache(true, $file);
            $mtime = @filemtime($file);
            if (!is_link($file) && $mtime !== false && $mtime > $last && $mtime <= $cutoff) {
                $entry = json_decode((string) @file_get_contents($file, false, null, 0, 8388608), true);
                $path = $entry['path'] ?? '';
                if (is_string($path) && $name === substr(hash('sha256', $path), 0, 32) . '.json' && ($url = self::normalized($path))) {
                    $urls[$url] = true;
                }
            }
        }
        self::merge($state, $zone, $urls);
        $state['critical_until'] = $cutoff;
    }

    private static function send($zone, $payload) {
        $token = self::token();
        if ($token === '') {
            return ['result' => 'credentials', 'wait' => 0];
        }
        $response = wp_remote_post(self::API . $zone . '/purge_cache', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($payload),
            'timeout' => 3,
            'redirection' => 0,
            'limit_response_size' => 16384,
        ]);
        if (is_wp_error($response)) {
            return ['result' => 'transport', 'wait' => 0];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);
        $retry = (string) wp_remote_retrieve_header($response, 'retry-after');
        return [
            'result' => $status === 200 && ($json['success'] ?? null) === true ? 'ok' : ($status >= 100 && $status <= 599 ? (string) $status : 'response'),
            'wait' => ctype_digit($retry) ? min(86400, (int) $retry) : 0,
        ];
    }

    public static function run() {
        $settings = self::settings();
        $dir = self::dir();
        if ($dir === '' || !($runner = self::lock($dir . '/edge-worker.lock', LOCK_EX | LOCK_NB))) {
            return;
        }
        try {
            $batch = self::with_state($dir, static function (&$state) use ($settings, $dir) {
                if (self::active($settings)) {
                    clearstatcache(true, $dir . '/' . self::EPOCH);
                    if (@filesize($dir . '/' . self::EPOCH) !== 4) {
                        self::merge($state, $settings['zone'], null);
                    }
                    self::collect_critical($state, $settings['zone']);
                }
                foreach ($state['jobs'] ?? [] as $zone => $job) {
                    if ($job['next'] > time()) {
                        continue;
                    }
                    if (!isset($job['batch'])) {
                        // Freeze a generation once. Edits during retries or later chunks land in pending, never in this snapshot.
                        if (empty($job['remaining'])) {
                            if (empty($job['origin_ready']) && !self::rotate($dir, self::active($settings))) {
                                $state['status'] = ['result' => 'origin', 'time' => time()];
                                return false;
                            }
                            unset($job['origin_ready']);
                            if ($job['pending'] === null) {
                                $job['batch'] = ['purge_everything' => true];
                            } else {
                                $job['remaining'] = $job['pending'];
                            }
                            $job['pending'] = [];
                        }
                        if (!empty($job['remaining'])) {
                            $files = array_slice($job['remaining'], 0, 30, true);
                            $job['batch'] = ['files' => array_keys($files)];
                            $job['remaining'] = array_diff_key($job['remaining'], $files);
                        }
                        $state['jobs'][$zone] = $job;
                    }
                    return [$zone, $job['batch']];
                }
                if (!$settings['enabled'] && empty($state['jobs'])) {
                    wp_clear_scheduled_hook(self::CRON);
                }
                return null;
            });
            if (!$batch) {
                return;
            }
            [$zone, $payload] = $batch;
            $reply = self::send($zone, $payload);
            self::with_state($dir, static function (&$state) use ($zone, $reply) {
                $job = $state['jobs'][$zone];
                $now = time();
                $state['status'] = ['time' => $now, 'result' => $reply['result']];
                if ($reply['result'] === 'ok') {
                    unset($job['batch'], $job['failures']);
                    if ($job['pending'] === [] && empty($job['remaining'])) {
                        unset($state['jobs'][$zone]);
                        return;
                    }
                    $job['next'] = $now + 15;
                } else {
                    $job['failures'] = min(8, ($job['failures'] ?? 0) + 1);
                    $job['next'] = $now + max($reply['wait'], 30 * (2 ** $job['failures']));
                }
                $state['jobs'][$zone] = $job;
            });
        } finally {
            fclose($runner);
        }
    }

    public static function status() {
        $dir = self::dir();
        return $dir === '' ? [] : (self::state($dir)['status'] ?? []);
    }
}
