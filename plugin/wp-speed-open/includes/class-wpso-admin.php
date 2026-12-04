<?php
/**
 * WP Speed Open admin: the "WP Speed Open" panel, the "Cache" admin bar menu and the "Refresh cache" row action.
 * Loaded only for administrators. Every action goes through admin-post.php with a nonce: no AJAX, no REST route.
 */
defined('ABSPATH') || exit;

final class WPSO_Admin {
    const PAGE = 'wp-speed-open';
    const CAP = 'manage_options';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_bar_menu', [__CLASS__, 'admin_bar'], 100);
        add_filter('page_row_actions', [__CLASS__, 'row_action'], 10, 2);
        add_filter('post_row_actions', [__CLASS__, 'row_action'], 10, 2);
        add_filter('plugin_action_links_' . plugin_basename(WPSO_FILE), [__CLASS__, 'plugin_link']);
        foreach (['all', 'url', 'css', 'object', 'options', 'defaults'] as $a) {
            add_action('admin_post_wpso_' . $a, [__CLASS__, 'action_' . $a]);
        }
    }

    private static function messages() {
        return [
            'all'      => ['success', __('Request recorded: the whole page cache will be purged and preloaded by the preload job (usually within a minute).', 'wp-speed-open')],
            'url'      => ['success', __('The cached copy of that page was refreshed.', 'wp-speed-open')],
            'url-bad'  => ['error', __('Invalid address: use a page of this site (for example /services/).', 'wp-speed-open')],
            'nosecret' => ['error', __('Nothing was refreshed: WPSO_REFRESH_SECRET is not set in wp-config.php (see Server setup).', 'wp-speed-open')],
            'noqueue'  => ['error', __('Could not write the request file in wp-content/uploads/wp-speed-open (check folder permissions).', 'wp-speed-open')],
            'css'      => ['success', __('Elementor CSS marked for regeneration: each page rewrites its CSS on the next full refresh. Current files keep serving until replaced.', 'wp-speed-open')],
            'css-none' => ['error', __('Elementor is not active.', 'wp-speed-open')],
            'object'   => ['success', __('Object cache flushed.', 'wp-speed-open')],
            'options'  => ['success', __('Settings saved. A full cache refresh was requested to apply them.', 'wp-speed-open')],
            'defaults' => ['success', __('Default settings restored. A full cache refresh was requested.', 'wp-speed-open')],
            'regex'    => ['error', __('Settings NOT saved: an exclusion line that starts with # must be a valid regular expression ending with #.', 'wp-speed-open')],
            'wait'     => ['warning', __('Same action repeated in less than 30 seconds: ignored to protect the server.', 'wp-speed-open')],
        ];
    }

    // ------------------------------------------------------------------ helpers

    private static function link($action, array $extra = []) {
        $u = add_query_arg(array_merge(['action' => 'wpso_' . $action], $extra), admin_url('admin-post.php'));
        return wp_nonce_url($u, 'wpso_' . $action);
    }

    private static function check($action) {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'wp-speed-open'), 403);
        }
        check_admin_referer('wpso_' . $action);
    }

    /** Avoids repeating heavy actions within 30 s (double click, reloading the result page). */
    private static function throttled($action) {
        $k = 'wpso_lock_' . $action;
        if (get_transient($k)) {
            return true;
        }
        set_transient($k, 1, 30);
        return false;
    }

    private static function back($msg) {
        $ref = wp_get_referer();
        $to = $ref ? remove_query_arg('wpso-msg', $ref) : admin_url('admin.php?page=' . self::PAGE);
        wp_safe_redirect(add_query_arg('wpso-msg', $msg, $to));
        exit;
    }

    private static function lines($field) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in action_options()
        // Not sanitize_textarea_field(): it strips %XX sequences and would break regular expressions. Each line is
        // stripped of tags below, and patterns are compiled before saving.
        $v = isset($_POST[$field]) ? (string) wp_unslash($_POST[$field]) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
        $out = [];
        foreach (preg_split('/\R/', $v) as $l) {
            $l = trim(wp_strip_all_tags($l));
            if ($l !== '' && strlen($l) <= 200) {
                $out[] = $l;
            }
            if (count($out) >= 100) {
                break;
            }
        }
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------ actions

    public static function action_all() {
        self::check('all');
        if (self::throttled('all')) {
            self::back('wait');
        }
        self::back(WPSO::request_full_refresh('panel: purge all') ? 'all' : 'noqueue');
    }

    public static function action_url() {
        self::check('url');
        $url = '';
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked in check()
        if (!empty($_REQUEST['post_id'])) {
            $id = absint($_REQUEST['post_id']);
            if ($id && get_post_status($id) === 'publish') {
                $url = get_permalink($id);
            }
        } elseif (isset($_REQUEST['url'])) {
            $url = trim(sanitize_text_field(wp_unslash((string) $_REQUEST['url'])));
            if ($url !== '' && $url[0] === '/') {
                $url = home_url($url);
            }
        }
        // phpcs:enable
        $p = $url ? wp_parse_url($url) : false;
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        if (!$p || ($p['host'] ?? '') !== $host || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || strlen($url) > 500) {
            self::back('url-bad');
        }
        if (WPSO::refresh_secret() === '') {
            self::back('nosecret');
        }
        // Without the query string: pages with ? never enter the nginx cache.
        WPSO::refresh_urls([home_url($p['path'] ?? '/')]);
        self::back('url');
    }

    public static function action_css() {
        self::check('css');
        if (self::throttled('css')) {
            self::back('wait');
        }
        if (!class_exists('\Elementor\Plugin')) {
            self::back('css-none');
        }
        // Like Elementor > Tools > "Regenerate CSS & Data", but WITHOUT deleting the files: Elementor's clear_cache
        // removes uploads/elementor/css/*, while the HTML in the page cache still points to them (unstyled pages until
        // the refresh finishes). Here only the same metadata is reset; each page rewrites its CSS when re-rendered.
        foreach (['\Elementor\Core\Files\CSS\Post::META_KEY', '\Elementor\Core\Base\Document::CACHE_META_KEY',
            '\Elementor\Core\Base\Elements_Iteration_Actions\Assets::ASSETS_META_KEY'] as $c) {
            if (defined($c)) {
                delete_post_meta_by_key(constant($c));
            }
        }
        foreach (['\Elementor\Core\Responsive\Files\Frontend::META_KEY', '\Elementor\Core\Page_Assets\Data_Managers\Base::ASSETS_DATA_KEY'] as $c) {
            if (defined($c)) {
                delete_option(constant($c));
            }
        }
        do_action('elementor/core/files/clear_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own hook, fired as Elementor does
        self::back('css');
    }

    public static function action_object() {
        self::check('object');
        if (self::throttled('object')) {
            self::back('wait');
        }
        wp_cache_flush();
        self::back('object');
    }

    public static function action_options() {
        self::check('options');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in check()
        $new = [];
        foreach (['delay_js', 'lazyload', 'preload_lcp', 'remove_emoji', 'limit_heartbeat'] as $k) {
            $new[$k] = empty($_POST[$k]) ? 0 : 1;
        }
        // phpcs:enable
        $new['delay_exclusions'] = self::lines('delay_exclusions');
        $new['lazy_exclusions'] = self::lines('lazy_exclusions');
        foreach (array_merge($new['delay_exclusions'], $new['lazy_exclusions']) as $l) {
            // A line starting with # is a regular expression: it must compile and end with the # delimiter.
            if ($l[0] === '#' && (strlen($l) < 3 || substr($l, -1) !== '#' || @preg_match($l, '') === false)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                self::back('regex');
            }
        }
        update_option(WPSO::OPTION, $new, true);
        WPSO::request_full_refresh('panel: settings');
        self::back('options');
    }

    public static function action_defaults() {
        self::check('defaults');
        delete_option(WPSO::OPTION);
        WPSO::request_full_refresh('panel: defaults');
        self::back('defaults');
    }

    // ------------------------------------------------------------------ admin bar, row action, plugin link

    public static function admin_bar($bar) {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $bar->add_node(['id' => 'wp-speed-open', 'title' => '<span class="ab-icon dashicons dashicons-performance" style="margin-top:2px"></span>' . esc_html__('Cache', 'wp-speed-open'),
            'href' => admin_url('admin.php?page=' . self::PAGE)]);
        $bar->add_node(['parent' => 'wp-speed-open', 'id' => 'wp-speed-open-all', 'title' => esc_html__('Purge and preload the whole cache', 'wp-speed-open'), 'href' => self::link('all')]);
        if (!is_admin()) {
            $path = wp_parse_url(sanitize_text_field(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/'))), PHP_URL_PATH) ?: '/';
            $current = home_url($path);
            $bar->add_node(['parent' => 'wp-speed-open', 'id' => 'wp-speed-open-url', 'title' => esc_html__('Refresh this page in the cache', 'wp-speed-open'),
                'href' => self::link('url', ['url' => rawurlencode($current)])]);
            $bar->add_node(['parent' => 'wp-speed-open', 'id' => 'wpso-preview', 'title' => esc_html__('View this page as a visitor (optimized)', 'wp-speed-open'),
                'href' => add_query_arg('wpso-preview', '1', $current)]);
        }
        if (class_exists('\Elementor\Plugin')) {
            $bar->add_node(['parent' => 'wp-speed-open', 'id' => 'wp-speed-open-css', 'title' => esc_html__('Regenerate Elementor CSS', 'wp-speed-open'), 'href' => self::link('css')]);
        }
        $bar->add_node(['parent' => 'wp-speed-open', 'id' => 'wpso-panel', 'title' => esc_html__('WP Speed Open panel', 'wp-speed-open'), 'href' => admin_url('admin.php?page=' . self::PAGE)]);
    }

    public static function row_action($actions, $post) {
        if (current_user_can(self::CAP) && $post instanceof WP_Post && $post->post_status === 'publish') {
            $actions['wpso'] = '<a href="' . esc_url(self::link('url', ['post_id' => $post->ID])) . '">' . esc_html__('Refresh cache', 'wp-speed-open') . '</a>';
        }
        return $actions;
    }

    public static function plugin_link($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">' . esc_html__('Settings', 'wp-speed-open') . '</a>');
        return $links;
    }

    // ------------------------------------------------------------------ panel

    public static function menu() {
        add_menu_page(__('WP Speed Open', 'wp-speed-open'), __('WP Speed Open', 'wp-speed-open'), self::CAP, self::PAGE, [__CLASS__, 'page'], 'dashicons-performance', 81);
    }

    /** Reads wp-content/uploads/wp-speed-open/status.json (written by the preload job) and whether a request is pending. */
    private static function state() {
        $dir = WPSO::queue_dir();
        $s = ($dir && is_readable("$dir/status.json")) ? json_decode((string) file_get_contents("$dir/status.json"), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $pending = $dir && is_readable("$dir/renew-all") && filesize("$dir/renew-all") > 0;
        $pending_since = $pending ? filemtime("$dir/renew-all") : 0;
        return [is_array($s) ? $s : null, $pending, $pending_since, $dir];
    }

    /** Requests the home page through nginx (server side) and reads the cache status header. */
    private static function probe($path = '/') {
        $home = wp_parse_url(home_url());
        $r = wp_remote_get(WPSO::refresh_base() . $path, ['timeout' => 4, 'redirection' => 0, 'sslverify' => false,
            'headers' => ['Host' => WPSO::host_header(), 'X-Forwarded-Proto' => ($home['scheme'] ?? 'https'), 'User-Agent' => 'wpso-panel']]);
        if (is_wp_error($r)) {
            return [null, $r->get_error_message()];
        }
        return [(string) wp_remote_retrieve_header($r, strtolower(WPSO::cache_header())), (int) wp_remote_retrieve_response_code($r)];
    }

    private static function when($iso) {
        $t = $iso ? strtotime((string) $iso) : false;
        /* translators: %s: human-readable time difference, e.g. "5 mins" */
        return $t ? wp_date('Y-m-d H:i:s', $t) . ' (' . sprintf(__('%s ago', 'wp-speed-open'), human_time_diff($t)) . ')' : '-';
    }

    private static function badge($ok, $text) {
        return '<span class="' . ($ok === true ? 'ls-ok' : ($ok === false ? 'ls-bad' : 'ls-warn')) . '">' . esc_html($text) . '</span>';
    }

    public static function page() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'wp-speed-open'), 403);
        }
        $msg = isset($_GET['wpso-msg']) ? sanitize_key(wp_unslash($_GET['wpso-msg'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $msgs = self::messages();
        $o = WPSO::options();
        [$status, $pending, $pending_since, $dir] = self::state();
        [$cache, $code] = self::probe('/');
        [, $queue_code] = $dir ? self::probe('/wp-content/uploads/' . WPSO::QUEUE_DIR . '/ping.txt') : [null, 0];
        $home = home_url('/');
        $has_secret = WPSO::refresh_secret() !== '';
        ?>
        <div class="wrap wp-speed-open">
            <h1><span class="dashicons dashicons-performance" style="font-size:28px;width:28px;height:28px;margin-right:6px"></span><?php esc_html_e('WP Speed Open', 'wp-speed-open'); ?></h1>
            <?php if (isset($msgs[$msg])) : ?>
                <div class="notice notice-<?php echo esc_attr($msgs[$msg][0]); ?> is-dismissible"><p><?php echo esc_html($msgs[$msg][1]); ?></p></div>
            <?php endif; ?>
            <?php if (defined('WPSO_DISABLE') && WPSO_DISABLE) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e('WPSO_DISABLE is set in wp-config.php: no HTML optimization is applied.', 'wp-speed-open'); ?></p></div>
            <?php endif; ?>
            <style>
                .wp-speed-open .ls-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:16px}
                .wp-speed-open .ls-card{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:16px 18px}
                .wp-speed-open .ls-card h2{margin:0 0 10px;font-size:15px}
                .wp-speed-open .ls-card p{margin:6px 0}
                .wp-speed-open .ls-ok{color:#1a7f37;font-weight:600}.wp-speed-open .ls-bad{color:#b32d2e;font-weight:600}.wp-speed-open .ls-warn{color:#996800;font-weight:600}
                .wp-speed-open .ls-buttons .button{margin:4px 6px 4px 0}
                .wp-speed-open textarea{width:100%;font-family:Consolas,Monaco,monospace;font-size:12px}
                .wp-speed-open .ls-small{color:#646970;font-size:12px}
                .wp-speed-open .ls-check li{margin:6px 0}
            </style>

            <div class="ls-grid">
                <div class="ls-card">
                    <h2><?php esc_html_e('Page cache', 'wp-speed-open'); ?></h2>
                    <p><?php esc_html_e('Status now (home page):', 'wp-speed-open'); ?> <?php
                        $cls = $cache === 'HIT' ? true : (in_array($cache, ['MISS', 'EXPIRED', 'UPDATING', 'STALE', 'BYPASS'], true) ? null : false);
                        echo self::badge($cls, $cache ? $cache : __('no cache header', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge()
                        echo ' <span class="ls-small">(' . esc_html(is_int($code) ? 'HTTP ' . $code : (string) $code) . ')</span>'; ?></p>
                    <p><?php esc_html_e('Last full refresh:', 'wp-speed-open'); ?> <?php
                        if ($status) {
                            echo esc_html(($status['state'] ?? '') === 'running' ? sprintf(/* translators: %s: date and time */ __('running since %s', 'wp-speed-open'), self::when($status['start'] ?? '')) : self::when($status['end'] ?? ''));
                            if (isset($status['refreshed'])) {
                                /* translators: 1: number of pages, 2: number of errors */
                                echo ' · ' . esc_html(sprintf(__('%1$d pages, %2$d errors', 'wp-speed-open'), (int) $status['refreshed'], (int) ($status['errors'] ?? 0)));
                            }
                        } else {
                            echo self::badge(null, __('never (the preload job has not run yet)', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } ?></p>
                    <p><?php esc_html_e('Pending request:', 'wp-speed-open'); ?> <?php
                        if (!$pending) {
                            echo self::badge(true, __('no', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } else {
                            $old = $pending_since && (time() - $pending_since) > 600;
                            echo self::badge($old ? false : null, $old ? __('yes, for more than 10 minutes (is the preload job running?)', 'wp-speed-open') : __('yes (waiting for the preload job)', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } ?></p>
                    <div class="ls-buttons">
                        <a class="button button-primary" href="<?php echo esc_url(self::link('all')); ?>"><?php esc_html_e('Purge and preload the whole cache', 'wp-speed-open'); ?></a>
                        <?php if (class_exists('\Elementor\Plugin')) : ?>
                            <a class="button" href="<?php echo esc_url(self::link('css')); ?>"><?php esc_html_e('Regenerate Elementor CSS', 'wp-speed-open'); ?></a>
                        <?php endif; ?>
                        <a class="button" href="<?php echo esc_url(self::link('object')); ?>"><?php esc_html_e('Flush object cache', 'wp-speed-open'); ?></a>
                    </div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px;display:flex;gap:6px">
                        <input type="hidden" name="action" value="wpso_url">
                        <?php wp_nonce_field('wpso_url'); ?>
                        <label class="screen-reader-text" for="ls-url"><?php esc_html_e('Page address', 'wp-speed-open'); ?></label>
                        <input type="text" id="ls-url" name="url" placeholder="<?php esc_attr_e('/services/ or a full address', 'wp-speed-open'); ?>" style="flex:1" required maxlength="500">
                        <button class="button"><?php esc_html_e('Refresh this page', 'wp-speed-open'); ?></button>
                    </form>
                    <p class="ls-small"><?php esc_html_e('Saving a post or page refreshes that page, the home page and the sitemaps right away. Menus, templates, theme and settings changes request a full refresh.', 'wp-speed-open'); ?></p>
                </div>

                <div class="ls-card">
                    <h2><?php esc_html_e('Server setup', 'wp-speed-open'); ?></h2>
                    <ul class="ls-check">
                        <li><?php esc_html_e('nginx page cache answers:', 'wp-speed-open'); ?> <?php echo self::badge($cache ? true : false, $cache ? __('yes', 'wp-speed-open') : __('not detected', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <br><span class="ls-small"><?php
                            /* translators: 1: URL, 2: header name */
                            echo esc_html(sprintf(__('Checked at %1$s, header %2$s.', 'wp-speed-open'), WPSO::refresh_base() . '/', WPSO::cache_header())); ?></span></li>
                        <li><?php esc_html_e('Refresh secret (WPSO_REFRESH_SECRET):', 'wp-speed-open'); ?> <?php echo self::badge($has_secret, $has_secret ? __('set', 'wp-speed-open') : __('missing: pages are not refreshed on save', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></li>
                        <li><?php esc_html_e('Request folder:', 'wp-speed-open'); ?> <?php echo self::badge($dir && wp_is_writable($dir), $dir && wp_is_writable($dir) ? __('writable', 'wp-speed-open') : __('not writable', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <?php if ($dir) : ?>, <?php echo self::badge(is_int($queue_code) && $queue_code >= 400 ? true : (is_int($queue_code) && $queue_code > 0 ? false : null), is_int($queue_code) && $queue_code >= 400 ? __('blocked to the public', 'wp-speed-open') : (is_int($queue_code) && $queue_code > 0 ? __('PUBLIC: add the deny rule from server/nginx', 'wp-speed-open') : __('could not check', 'wp-speed-open'))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php endif; ?></li>
                        <li><?php esc_html_e('Preload job:', 'wp-speed-open'); ?> <?php echo self::badge($status ? true : null, $status ? __('has run', 'wp-speed-open') : __('not seen yet', 'wp-speed-open')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></li>
                    </ul>
                    <p class="ls-small"><?php esc_html_e('The HTML optimizations below work on any server. The cache, refresh and preload parts need the nginx configuration and the preload job from the server/ folder of the project.', 'wp-speed-open'); ?></p>
                </div>

                <div class="ls-card">
                    <h2><?php esc_html_e('View the site', 'wp-speed-open'); ?></h2>
                    <p><?php esc_html_e('Logged in, you always see the page without cache and without optimization. To check what a visitor gets:', 'wp-speed-open'); ?></p>
                    <div class="ls-buttons">
                        <a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(add_query_arg('wpso-preview', '1', $home)); ?>"><?php esc_html_e('Home page, optimized (preview)', 'wp-speed-open'); ?></a>
                        <a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(add_query_arg('wpso-off', '1', $home)); ?>"><?php esc_html_e('Home page, not optimized', 'wp-speed-open'); ?></a>
                    </div>
                    <p class="ls-small"><?php esc_html_e('On any page of the site, use the Cache menu in the admin bar. In the posts and pages lists, each item has a "Refresh cache" link.', 'wp-speed-open'); ?></p>
                    <p class="ls-small"><?php esc_html_e('Never cached: logged-in users, form posts, addresses with ?, /wp-admin, login, REST API and feeds.', 'wp-speed-open'); ?></p>
                </div>
            </div>

            <div class="ls-card" style="margin-top:16px">
                <h2><?php esc_html_e('Optimizations', 'wp-speed-open'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="wpso_options">
                    <?php wp_nonce_field('wpso_options'); ?>
                    <p><label><input type="checkbox" name="delay_js" value="1" <?php checked(!empty($o['delay_js'])); ?>> <strong><?php esc_html_e('Delay JavaScript', 'wp-speed-open'); ?></strong> <?php esc_html_e('until the first visitor interaction. Largest gain on mobile.', 'wp-speed-open'); ?></label></p>
                    <p><label><input type="checkbox" name="lazyload" value="1" <?php checked(!empty($o['lazyload'])); ?>> <strong><?php esc_html_e('Lazy load', 'wp-speed-open'); ?></strong> <?php esc_html_e('images, iframes and backgrounds (the first 2 images and the exclusions load normally).', 'wp-speed-open'); ?></label></p>
                    <p><label><input type="checkbox" name="preload_lcp" value="1" <?php checked(!empty($o['preload_lcp'])); ?>> <strong><?php esc_html_e('Preload the main image', 'wp-speed-open'); ?></strong> <?php esc_html_e('(banner) with high priority.', 'wp-speed-open'); ?></label></p>
                    <p><label><input type="checkbox" name="remove_emoji" value="1" <?php checked(!empty($o['remove_emoji'])); ?>> <strong><?php esc_html_e('Remove the emoji script', 'wp-speed-open'); ?></strong></label></p>
                    <p><label><input type="checkbox" name="limit_heartbeat" value="1" <?php checked(!empty($o['limit_heartbeat'])); ?>> <strong><?php esc_html_e('Limit Heartbeat', 'wp-speed-open'); ?></strong> <?php esc_html_e('(off for visitors, every 60 s in the dashboard).', 'wp-speed-open'); ?></label></p>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
                        <div><p><label for="ls-delay"><strong><?php esc_html_e('Never delay these scripts', 'wp-speed-open'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: part of the address or of the code; a line that starts and ends with # is a regular expression)', 'wp-speed-open'); ?></span></p>
                            <textarea id="ls-delay" name="delay_exclusions" rows="9"><?php echo esc_textarea(implode("\n", WPSO::list_option('delay_exclusions'))); ?></textarea></div>
                        <div><p><label for="ls-lazy"><strong><?php esc_html_e('Never lazy load', 'wp-speed-open'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: class, file name or part of the tag)', 'wp-speed-open'); ?></span></p>
                            <textarea id="ls-lazy" name="lazy_exclusions" rows="9"><?php echo esc_textarea(implode("\n", WPSO::list_option('lazy_exclusions'))); ?></textarea></div>
                    </div>
                    <p class="ls-small"><?php esc_html_e('A single script can also opt out with the attribute data-wpso-nodelay. Saving requests a full cache refresh.', 'wp-speed-open'); ?></p>
                    <p><button class="button button-primary"><?php esc_html_e('Save settings', 'wp-speed-open'); ?></button>
                        <a class="button" href="<?php echo esc_url(self::link('defaults')); ?>" onclick="return confirm(<?php echo esc_attr(wp_json_encode(__('Restore the default settings?', 'wp-speed-open'))); ?>)"><?php esc_html_e('Restore defaults', 'wp-speed-open'); ?></a></p>
                </form>
            </div>
        </div>
        <?php
    }
}
