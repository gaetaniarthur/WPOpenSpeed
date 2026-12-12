<?php
/**
 * WP OpenSpeed admin: the "WP OpenSpeed" panel, the "Cache" admin bar menu and the "Refresh cache" row action.
 * Loaded only for administrators. Every action goes through admin-post.php with a nonce: no AJAX, no REST route.
 */
defined('ABSPATH') || exit;

final class OpenSpeed_Admin {
    const PAGE = 'wp-openspeed';
    const CAP = 'manage_options';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_bar_menu', [__CLASS__, 'admin_bar'], 100);
        add_filter('page_row_actions', [__CLASS__, 'row_action'], 10, 2);
        add_filter('post_row_actions', [__CLASS__, 'row_action'], 10, 2);
        add_filter('plugin_action_links_' . plugin_basename(OPENSPEED_FILE), [__CLASS__, 'plugin_link']);
        foreach (['all', 'url', 'css', 'object', 'options', 'defaults', 'minify', 'critical', 'cloudflare'] as $a) {
            add_action('admin_post_openspeed_' . $a, [__CLASS__, 'action_' . $a]);
        }
    }

    private static function messages() {
        return [
            'all'      => ['success', __('Request recorded: the whole page cache will be purged and preloaded by the preload job (usually within a minute).', 'wp-openspeed')],
            'minify'   => ['success', __('Request recorded: the minified copies will be rebuilt with the next full cache refresh (usually within a minute).', 'wp-openspeed')],
            'critical' => ['success', __('Request recorded: the critical CSS of the pages that changed will be rebuilt with the next full cache refresh (usually within a few minutes).', 'wp-openspeed')],
            'url' => ['success', __('Page refresh requested. Completion has not been confirmed.', 'wp-openspeed')],
            'flush-failed' => ['error', __('Could not flush the object cache.', 'wp-openspeed')],
            'save-failed' => ['error', __('Could not save the settings.', 'wp-openspeed')],
            'defaults-partial' => ['error', __('Defaults restored. Could not confirm all refresh requests. Retry the full refresh.', 'wp-openspeed')],
            'saved-partial' => ['error', __('Settings saved. Could not confirm all refresh requests. Retry the full refresh.', 'wp-openspeed')],
            'url-bad'  => ['error', __('Invalid address: use a page of this site (for example /services/).', 'wp-openspeed')],
            'nosecret' => ['error', __('Nothing was refreshed: OPENSPEED_REFRESH_SECRET is not set in wp-config.php (see Server setup).', 'wp-openspeed')],
            'noqueue' => ['error', __('Could not confirm all refresh requests. Check the queue folder and the connection to the origin, then try again.', 'wp-openspeed')],
            'css'      => ['success', __('Elementor CSS marked for regeneration: each page rewrites its CSS on the next full refresh. Current files keep serving until replaced.', 'wp-openspeed')],
            'css-none' => ['error', __('Elementor is not active.', 'wp-openspeed')],
            'object'   => ['success', __('Object cache flushed.', 'wp-openspeed')],
            'options'  => ['success', __('Settings saved. A full cache refresh was requested to apply them.', 'wp-openspeed')],
            'defaults' => ['success', __('Default settings restored. A full cache refresh was requested.', 'wp-openspeed')],
            'regex'    => ['error', __('Settings NOT saved: an exclusion line that starts with # must be a valid regular expression ending with #.', 'wp-openspeed')],
            'cf-queued' => ['success', __('Cloudflare purge queued.', 'wp-openspeed')],
            'cf-unavailable' => ['error', __('Could not queue the Cloudflare purge. Check the token, zone and queue directory.', 'wp-openspeed')],
            'cf-zone' => ['error', __('The Cloudflare zone ID must contain 32 hexadecimal characters.', 'wp-openspeed')],
            'wait'     => ['warning', __('Same action repeated in less than 30 seconds: ignored to protect the server.', 'wp-openspeed')],
        ];
    }

    // ------------------------------------------------------------------ helpers

    private static function link($action, array $extra = []) {
        $u = add_query_arg(array_merge(['action' => 'openspeed_' . $action], $extra), admin_url('admin-post.php'));
        return wp_nonce_url($u, 'openspeed_' . $action);
    }

    private static function check($action) {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'wp-openspeed'), 403);
        }
        check_admin_referer('openspeed_' . $action);
    }

    /** Avoids repeating heavy actions within 30 s (double click, reloading the result page). */
    private static function throttled($action) {
        $k = 'openspeed_lock_' . $action;
        if (get_transient($k)) {
            return true;
        }
        set_transient($k, 1, 30);
        return false;
    }

    private static function back($msg) {
        $ref = wp_get_referer();
        $to = $ref ? remove_query_arg('openspeed-msg', $ref) : admin_url('admin.php?page=' . self::PAGE);
        wp_safe_redirect(add_query_arg('openspeed-msg', $msg, $to));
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

    private static function result($ok, $action, $success, $failure = 'noqueue') {
        if (!$ok) {
            delete_transient('openspeed_lock_' . $action);
        }
        self::back($ok ? $success : $failure);
    }

    private static function page_url($url) {
        if (!is_string($url) || $url === '' || strlen($url) > 500 || strpos($url, '//') === 0
            || preg_match('/[\x00-\x20\x7f<>\\\\]/', $url)) {
            return '';
        }
        $home = wp_parse_url(home_url());
        $p = wp_parse_url($url);
        if (!$p || empty($home['host']) || isset($p['user']) || isset($p['pass'])) {
            return '';
        }
        $scheme = strtolower($home['scheme'] ?? 'https');
        $default = $scheme === 'https' ? 443 : 80;
        $absolute = isset($p['scheme']) || isset($p['host']);
        if ($absolute && (strtolower($p['scheme'] ?? '') !== $scheme
            || strcasecmp($p['host'] ?? '', $home['host']) !== 0
            || ($p['port'] ?? $default) !== ($home['port'] ?? $default))) {
            return '';
        }
        $path = '/' . ltrim($p['path'] ?? '', '/');
        $base = rtrim($home['path'] ?? '', '/');
        if ($base !== '' && $path !== $base && strpos($path, $base . '/') !== 0) {
            if ($absolute) { return ''; }
            $path = $base . $path;
        }
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', rawurldecode($path))) {
            return '';
        }
        return $scheme . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . $path;
    }

    public static function action_all() {
        self::check('all');
        if (self::throttled('all')) {
            self::back('wait');
        }
        self::result(OpenSpeed::request_full_refresh('panel: purge all'), 'all', 'all');
    }

    public static function action_minify() {
        self::check('minify');
        if (self::throttled('minify')) {
            self::back('wait');
        }
        self::result(OpenSpeed::request_full_refresh('panel: rebuild minified copies'), 'minify', 'minify');
    }

    public static function action_critical() {
        self::check('critical');
        if (self::throttled('critical')) {
            self::back('wait');
        }
        self::result(OpenSpeed::request_full_refresh('panel: rebuild critical CSS'), 'critical', 'critical');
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
        } elseif (isset($_REQUEST['url']) && is_string($_REQUEST['url'])) {
            $url = trim(wp_unslash($_REQUEST['url'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- page_url validates the origin and preserves encoded paths.
        }
        // phpcs:enable
        $url = self::page_url($url);
        if ($url === '') {
            self::back('url-bad');
        }
        if (!OpenSpeed_Cloudflare::active() && OpenSpeed::refresh_secret() === '') {
            self::back('nosecret');
        }
        self::back(OpenSpeed::refresh_urls([$url]) === 1 ? 'url' : 'noqueue');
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
        self::result(OpenSpeed::elementor_queued(), 'css', 'css');
    }

    public static function action_object() {
        self::check('object');
        if (self::throttled('object')) {
            self::back('wait');
        }
        self::result(wp_cache_flush(), 'object', 'object', 'flush-failed');
    }

    public static function action_cloudflare() {
        self::check('cloudflare');
        $cf = OpenSpeed_Cloudflare::settings();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$cf['zone'] || !OpenSpeed_Cloudflare::has_token()) {
            self::back('cf-unavailable');
        }
        if (self::throttled('cloudflare')) {
            self::back('wait');
        }
        self::result(OpenSpeed_Cloudflare::enqueue(null, $cf['zone']), 'cloudflare', 'cf-queued', 'cf-unavailable');
    }

    public static function action_options() {
        self::check('options');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in check()
        $zone = is_string($_POST['cloudflare_zone_id'] ?? '') ? trim(wp_unslash($_POST['cloudflare_zone_id'] ?? '')) : '-';
        if ($zone !== '' && OpenSpeed_Cloudflare::zone($zone) === '') {
            self::back('cf-zone');
        }
        $new = [
            'cloudflare_html_cache' => empty($_POST['cloudflare_html_cache']) ? 0 : 1,
            'cloudflare_zone_id' => OpenSpeed_Cloudflare::zone($zone),
            'cloudflare_ttl' => OpenSpeed_Cloudflare::ttl($_POST['cloudflare_ttl'] ?? null),
        ];
        foreach (['delay_js', 'lazyload', 'preload_lcp', 'remove_emoji', 'limit_heartbeat', 'minify_css', 'minify_js', 'critical_css', 'preload_fonts', 'image_dimensions', 'measured_backgrounds', 'used_css', 'preload_links', 'preconnect'] as $k) {
            $new[$k] = empty($_POST[$k]) ? 0 : 1;
        }
        // phpcs:enable
        $new['delay_exclusions'] = self::lines('delay_exclusions');
        $new['lazy_exclusions'] = self::lines('lazy_exclusions');
        $new['minify_exclusions'] = self::lines('minify_exclusions');
        $new['critical_exclusions'] = self::lines('critical_exclusions');
        $new['used_css_keep'] = self::lines('used_css_keep');
        foreach (array_merge($new['delay_exclusions'], $new['lazy_exclusions'], $new['minify_exclusions'], $new['critical_exclusions']) as $l) {
            // A line starting with # is a regular expression: it must compile and end with the # delimiter.
            if ($l[0] === '#' && (strlen($l) < 3 || substr($l, -1) !== '#' || @preg_match($l, '') === false)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                self::back('regex');
            }
        }
        if (!update_option(OpenSpeed::OPTION, $new, true) && get_option(OpenSpeed::OPTION, null) !== $new) {
            self::back('save-failed');
        }
        $ok = OpenSpeed::request_full_refresh('panel: settings') && OpenSpeed_Cloudflare::settings_queued();
        self::back($ok ? 'options' : 'saved-partial');
    }

    public static function action_defaults() {
        self::check('defaults');
        if (!delete_option(OpenSpeed::OPTION) && get_option(OpenSpeed::OPTION, null) !== null) {
            self::back('save-failed');
        }
        $ok = OpenSpeed::request_full_refresh('panel: defaults') && OpenSpeed_Cloudflare::settings_queued();
        self::back($ok ? 'defaults' : 'defaults-partial');
    }

    // ------------------------------------------------------------------ admin bar, row action, plugin link

    public static function admin_bar($bar) {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $bar->add_node(['id' => 'wp-openspeed', 'title' => '<span class="ab-icon dashicons dashicons-performance" style="margin-top:2px"></span>' . esc_html__('Cache', 'wp-openspeed'),
            'href' => admin_url('admin.php?page=' . self::PAGE)]);
        $bar->add_node(['parent' => 'wp-openspeed', 'id' => 'wp-openspeed-all', 'title' => esc_html__('Purge and preload the whole cache', 'wp-openspeed'), 'href' => self::link('all')]);
        if (!is_admin()) {
            $path = wp_parse_url(sanitize_text_field(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/'))), PHP_URL_PATH) ?: '/';
            $current = home_url($path);
            $bar->add_node(['parent' => 'wp-openspeed', 'id' => 'wp-openspeed-url', 'title' => esc_html__('Refresh this page in the cache', 'wp-openspeed'),
                'href' => self::link('url', ['url' => rawurlencode($current)])]);
            $bar->add_node(['parent' => 'wp-openspeed', 'id' => 'openspeed-preview', 'title' => esc_html__('View this page as a visitor (optimized)', 'wp-openspeed'),
                'href' => add_query_arg('openspeed-preview', '1', $current)]);
        }
        if (class_exists('\Elementor\Plugin')) {
            $bar->add_node(['parent' => 'wp-openspeed', 'id' => 'wp-openspeed-css', 'title' => esc_html__('Regenerate Elementor CSS', 'wp-openspeed'), 'href' => self::link('css')]);
        }
        $bar->add_node(['parent' => 'wp-openspeed', 'id' => 'openspeed-panel', 'title' => esc_html__('WP OpenSpeed panel', 'wp-openspeed'), 'href' => admin_url('admin.php?page=' . self::PAGE)]);
    }

    public static function row_action($actions, $post) {
        if (current_user_can(self::CAP) && $post instanceof WP_Post && $post->post_status === 'publish') {
            $actions['openspeed'] = '<a href="' . esc_url(self::link('url', ['post_id' => $post->ID])) . '">' . esc_html__('Refresh cache', 'wp-openspeed') . '</a>';
        }
        return $actions;
    }

    public static function plugin_link($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">' . esc_html__('Settings', 'wp-openspeed') . '</a>');
        return $links;
    }

    // ------------------------------------------------------------------ panel

    public static function menu() {
        add_menu_page(__('WP OpenSpeed', 'wp-openspeed'), __('WP OpenSpeed', 'wp-openspeed'), self::CAP, self::PAGE, [__CLASS__, 'page'], 'dashicons-performance', 81);
    }

    /** File of the preload job state (DATA_DIR/status, written by the server as root; read only here). */
    private static function status_file($name) {
        return OpenSpeed::data_dir() . '/status/' . $name;
    }

    /**
     * State of the preload job and whether a refresh is pending: a request not read yet (renew-all, or renew-all.taken
     * while the server reads it) or a refresh accepted and not finished (status/renewal-pending).
     */
    private static function state() {
        $dir = OpenSpeed::queue_dir();
        $f = self::status_file('status.json');
        if (!@is_readable($f) && $dir) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid it
            $f = "$dir/status.json";   // written there by preload jobs older than 1.1
        }
        $s = @is_readable($f) ? json_decode((string) @file_get_contents($f), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged
        $pending_since = 0;
        foreach ([$dir ? "$dir/renew-all" : '', $dir ? "$dir/renew-all.taken" : '', self::status_file('renewal-pending')] as $p) {
            if ($p !== '' && @is_file($p) && @filesize($p) > 0) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $t = (int) @filemtime($p); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $pending_since = $pending_since ? min($pending_since, $t) : $t;
            }
        }
        return [is_array($s) ? $s : null, $pending_since > 0, $pending_since, $dir];
    }

    /** Requests the home page through nginx (server side) and reads the cache status header. */
    private static function probe($path = '/') {
        $home = wp_parse_url(home_url());
        $r = wp_remote_get(OpenSpeed::refresh_base() . $path, ['timeout' => 4, 'redirection' => 0, 'sslverify' => false,
            'headers' => ['Host' => OpenSpeed::host_header(), 'X-Forwarded-Proto' => ($home['scheme'] ?? 'https'), 'User-Agent' => 'openspeed-panel']]);
        if (is_wp_error($r)) {
            return [null, $r->get_error_message()];
        }
        return [(string) wp_remote_retrieve_header($r, strtolower(OpenSpeed::cache_header())), (int) wp_remote_retrieve_response_code($r)];
    }

    private static function when($iso) {
        $t = $iso ? strtotime((string) $iso) : false;
        /* translators: %s: human-readable time difference, e.g. "5 mins" */
        return $t ? wp_date('Y-m-d H:i:s', $t) . ' (' . sprintf(__('%s ago', 'wp-openspeed'), human_time_diff($t)) . ')' : '-';
    }

    private static function badge($ok, $text) {
        return '<span class="' . ($ok === true ? 'ls-ok' : ($ok === false ? 'ls-bad' : 'ls-warn')) . '">' . esc_html($text) . '</span>';
    }

    public static function page() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'wp-openspeed'), 403);
        }
        $msg = isset($_GET['openspeed-msg']) ? sanitize_key(wp_unslash($_GET['openspeed-msg'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $msgs = self::messages();
        $o = OpenSpeed::options();
        [$status, $pending, $pending_since, $dir] = self::state();
        [$cache, $code] = self::probe('/');
        [, $queue_code] = $dir ? self::probe('/wp-content/uploads/' . OpenSpeed::QUEUE_DIR . '/ping.txt') : [null, 0];
        $home = home_url('/');
        $has_secret = OpenSpeed::refresh_secret() !== '';
        ?>
        <div class="wrap wp-openspeed">
            <h1><span class="dashicons dashicons-performance" style="font-size:28px;width:28px;height:28px;margin-right:6px"></span><?php esc_html_e('WP OpenSpeed', 'wp-openspeed'); ?></h1>
            <?php if (isset($msgs[$msg])) : ?>
                <div class="notice notice-<?php echo esc_attr($msgs[$msg][0]); ?> is-dismissible"><p><?php echo esc_html($msgs[$msg][1]); ?></p></div>
            <?php endif; ?>
            <?php if (defined('OPENSPEED_DISABLE') && OPENSPEED_DISABLE) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e('OPENSPEED_DISABLE is set in wp-config.php: no HTML optimization is applied.', 'wp-openspeed'); ?></p></div>
            <?php endif; ?>
            <style>
                .wp-openspeed .ls-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:16px}
                .wp-openspeed .ls-card{background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:16px 18px}
                .wp-openspeed .ls-card h2{margin:0 0 10px;font-size:15px}
                .wp-openspeed .ls-card p{margin:6px 0}
                .wp-openspeed .ls-ok{color:#1a7f37;font-weight:600}.wp-openspeed .ls-bad{color:#b32d2e;font-weight:600}.wp-openspeed .ls-warn{color:#996800;font-weight:600}
                .wp-openspeed .ls-buttons .button{margin:4px 6px 4px 0}
                .wp-openspeed textarea{width:100%;font-family:Consolas,Monaco,monospace;font-size:12px}
                .wp-openspeed .ls-small{color:#646970;font-size:12px}
                .wp-openspeed .ls-check li{margin:6px 0}
            </style>

            <div class="ls-grid">
                <div class="ls-card">
                    <h2><?php esc_html_e('Page cache', 'wp-openspeed'); ?></h2>
                    <p><?php esc_html_e('Status now (home page):', 'wp-openspeed'); ?> <?php
                        $cls = $cache === 'HIT' ? true : (in_array($cache, ['MISS', 'EXPIRED', 'UPDATING', 'STALE', 'BYPASS'], true) ? null : false);
                        echo self::badge($cls, $cache ? $cache : __('no cache header', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge()
                        echo ' <span class="ls-small">(' . esc_html(is_int($code) ? 'HTTP ' . $code : (string) $code) . ')</span>'; ?></p>
                    <p><?php esc_html_e('Last full refresh:', 'wp-openspeed'); ?> <?php
                        if ($status) {
                            echo esc_html(($status['state'] ?? '') === 'running' ? sprintf(/* translators: %s: date and time */ __('running since %s', 'wp-openspeed'), self::when($status['start'] ?? '')) : self::when($status['end'] ?? ''));
                            if (isset($status['refreshed'])) {
                                /* translators: 1: number of pages, 2: number of errors */
                                echo ' · ' . esc_html(sprintf(__('%1$d pages, %2$d errors', 'wp-openspeed'), (int) $status['refreshed'], (int) ($status['errors'] ?? 0)));
                            }
                            if (!empty($status['omitted'])) {
                                /* translators: %d: number of addresses */
                                echo ' · ' . esc_html(sprintf(__('%d skipped (HTTP 302/403)', 'wp-openspeed'), (int) $status['omitted']));
                            }
                            if (($status['state'] ?? '') === 'partial') {
                                /* translators: %d: addresses remaining in the inventory */
                                echo '<br>' . esc_html(sprintf(__('Refresh in progress. %d addresses remaining.', 'wp-openspeed'), (int) ($status['remaining'] ?? 0)));
                            }
                            if (($status['state'] ?? '') === 'failed') {
                                echo '<br>' . self::badge(false, __('The last refresh did not finish', 'wp-openspeed')) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge()
                                    . ' <span class="ls-small">(' . esc_html((string) ($status['detail'] ?? '')) . '). ' . esc_html__('The server retries on its own.', 'wp-openspeed') . '</span>';
                            }
                        } else {
                            echo self::badge(null, __('never (the preload job has not run yet)', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } ?></p>
                    <p><?php esc_html_e('Pending request:', 'wp-openspeed'); ?> <?php
                        if (!$pending) {
                            echo self::badge(true, __('no', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } else {
                            $old = $pending_since && (time() - $pending_since) > 600;
                            echo self::badge($old ? false : null, $old ? __('yes, for more than 10 minutes (is the preload job running?)', 'wp-openspeed') : __('yes (waiting for the preload job)', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        } ?></p>
                    <div class="ls-buttons">
                        <a class="button button-primary" href="<?php echo esc_url(self::link('all')); ?>"><?php esc_html_e('Purge and preload the whole cache', 'wp-openspeed'); ?></a>
                        <?php if (class_exists('\Elementor\Plugin')) : ?>
                            <a class="button" href="<?php echo esc_url(self::link('css')); ?>"><?php esc_html_e('Regenerate Elementor CSS', 'wp-openspeed'); ?></a>
                        <?php endif; ?>
                        <a class="button" href="<?php echo esc_url(self::link('object')); ?>"><?php esc_html_e('Flush object cache', 'wp-openspeed'); ?></a>
                    </div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px;display:flex;gap:6px">
                        <input type="hidden" name="action" value="openspeed_url">
                        <?php wp_nonce_field('openspeed_url'); ?>
                        <label class="screen-reader-text" for="ls-url"><?php esc_html_e('Page address', 'wp-openspeed'); ?></label>
                        <input type="text" id="ls-url" name="url" placeholder="<?php esc_attr_e('/services/ or a full address', 'wp-openspeed'); ?>" style="flex:1" required maxlength="500">
                        <button class="button"><?php esc_html_e('Refresh this page', 'wp-openspeed'); ?></button>
                    </form>
                    <p class="ls-small"><?php esc_html_e('Saving a post or page refreshes that page, the home page and the sitemaps right away. Menus, templates, theme and settings changes request a full refresh.', 'wp-openspeed'); ?></p>
                </div>

                <div class="ls-card">
                    <h2><?php esc_html_e('Server setup', 'wp-openspeed'); ?></h2>
                    <ul class="ls-check">
                        <li><?php esc_html_e('nginx page cache answers:', 'wp-openspeed'); ?> <?php echo self::badge($cache ? true : false, $cache ? __('yes', 'wp-openspeed') : __('not detected', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <br><span class="ls-small"><?php
                            /* translators: 1: URL, 2: header name */
                            echo esc_html(sprintf(__('Checked at %1$s, header %2$s.', 'wp-openspeed'), OpenSpeed::refresh_base() . '/', OpenSpeed::cache_header())); ?></span></li>
                        <li><?php esc_html_e('Refresh secret (OPENSPEED_REFRESH_SECRET):', 'wp-openspeed'); ?> <?php echo self::badge($has_secret, $has_secret ? __('set', 'wp-openspeed') : __('missing: pages are not refreshed on save', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></li>
                        <li><?php esc_html_e('Request folder:', 'wp-openspeed'); ?> <?php echo self::badge($dir && wp_is_writable($dir), $dir && wp_is_writable($dir) ? __('writable', 'wp-openspeed') : __('not writable', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <?php if ($dir) : ?>, <?php echo self::badge(is_int($queue_code) && $queue_code >= 400 ? true : (is_int($queue_code) && $queue_code > 0 ? false : null), is_int($queue_code) && $queue_code >= 400 ? __('blocked to the public', 'wp-openspeed') : (is_int($queue_code) && $queue_code > 0 ? __('PUBLIC: add the deny rule from server/nginx', 'wp-openspeed') : __('could not check', 'wp-openspeed'))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php endif; ?></li>
                        <li><?php esc_html_e('Preload job:', 'wp-openspeed'); ?> <?php echo self::badge($status ? true : null, $status ? __('has run', 'wp-openspeed') : __('not seen yet', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></li>
                    </ul>
                    <p class="ls-small"><?php esc_html_e('The HTML optimizations below work on any server. The cache, refresh and preload parts need the nginx configuration and the preload job from the server/ folder of the project.', 'wp-openspeed'); ?></p>
                </div>

                <div class="ls-card">
                    <h2><?php esc_html_e('View the site', 'wp-openspeed'); ?></h2>
                    <p><?php esc_html_e('Logged in, you always see the page without cache and without optimization. To check what a visitor gets:', 'wp-openspeed'); ?></p>
                    <div class="ls-buttons">
                        <a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(add_query_arg('openspeed-preview', '1', $home)); ?>"><?php esc_html_e('Home page, optimized (preview)', 'wp-openspeed'); ?></a>
                        <a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(add_query_arg('openspeed-off', '1', $home)); ?>"><?php esc_html_e('Home page, not optimized', 'wp-openspeed'); ?></a>
                    </div>
                    <p class="ls-small"><?php esc_html_e('On any page of the site, use the Cache menu in the admin bar. In the posts and pages lists, each item has a "Refresh cache" link.', 'wp-openspeed'); ?></p>
                    <p class="ls-small"><?php esc_html_e('Never cached: logged-in users, form posts, addresses with ?, /wp-admin, login, REST API and feeds.', 'wp-openspeed'); ?></p>
                </div>

                <?php $min = OpenSpeed::minify_summary(); $min_failed = ($status['minify'] ?? '') === 'failed' || (@is_file(self::status_file('minify-pending')) && @filesize(self::status_file('minify-pending')) > 0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged ?>
                <div class="ls-card">
                    <h2><?php esc_html_e('Minified CSS and JS', 'wp-openspeed'); ?></h2>
                    <?php if ($min_failed) : ?>
                        <div class="notice notice-error inline"><p><strong><?php esc_html_e('The last generation of the copies failed.', 'wp-openspeed'); ?></strong> <?php esc_html_e('The site keeps serving the originals; the server retries every 10 minutes.', 'wp-openspeed'); ?></p></div>
                    <?php endif; ?>
                    <?php if (!$min) : ?>
                        <p><?php echo self::badge(null, __('no copies yet', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
                        <p class="ls-small"><?php esc_html_e('The copies are made on the server, outside WordPress, by wp-openspeed-minify (server/ folder of the project), together with the cache refresh. Without it, the originals are served.', 'wp-openspeed'); ?></p>
                    <?php else : $sum = $min['summary']; ?>
                        <p><?php esc_html_e('Last generation:', 'wp-openspeed'); ?> <?php echo esc_html(self::when($min['generated'])); ?></p>
                        <p><?php
                            /* translators: 1: CSS files, 2: JS files, 3: size before, 4: size after */
                            echo esc_html(sprintf(__('%1$d CSS and %2$d JS files: %3$s KB to %4$s KB', 'wp-openspeed'), (int) ($sum['css'] ?? 0), (int) ($sum['js'] ?? 0),
                                number_format_i18n(((int) ($sum['before'] ?? 0)) / 1024), number_format_i18n(((int) ($sum['after'] ?? 0)) / 1024))); ?></p>
                        <p><?php esc_html_e('Up to date:', 'wp-openspeed'); ?> <?php
                            /* translators: 1: copies up to date, 2: total copies */
                            echo self::badge($min['current'] === $min['total'] ? true : null, sprintf(__('%1$d of %2$d', 'wp-openspeed'), $min['current'], $min['total'])); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                            if ($min['current'] !== $min['total']) {
                                echo ' <span class="ls-small">' . esc_html__('(the others are served as the original until the next generation)', 'wp-openspeed') . '</span>';
                            } ?></p>
                        <p class="ls-small"><?php
                            /* translators: 1: files without gain, 2: files rejected by esbuild, 3: JS files that compute their own address */
                            echo esc_html(sprintf(__('Kept as the original: .min files, %1$d without gain, %2$d rejected by esbuild, %3$d scripts that compute their own address.', 'wp-openspeed'),
                                (int) ($sum['no_gain'] ?? 0), (int) ($sum['rejected'] ?? 0), (int) ($sum['own_address'] ?? 0))); ?></p>
                    <?php endif; ?>
                    <div class="ls-buttons">
                        <a class="button" href="<?php echo esc_url(self::link('minify')); ?>"><?php esc_html_e('Rebuild the copies now', 'wp-openspeed'); ?></a>
                    </div>
                    <p class="ls-small"><?php esc_html_e('A changed file is served as the original until it gets a new copy: nothing stale is ever served.', 'wp-openspeed'); ?></p>
                </div>

                <?php
                $crit = OpenSpeed::critical_summary();
                $crit_batch = @is_file(self::status_file('critical-batch')); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $crit_failed = !$crit_batch && (($status['critical'] ?? '') === 'failed' || (@is_file(self::status_file('critical-pending')) && @filesize(self::status_file('critical-pending')) > 0)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $crit_list = static fn($v) => implode(' · ', array_slice(array_map('strval', (array) $v), 0, 5));
                ?>
                <div class="ls-card">
                    <h2><?php esc_html_e('Critical CSS', 'wp-openspeed'); ?></h2>
                    <p><?php esc_html_e('Status:', 'wp-openspeed'); ?> <?php echo !empty($o['critical_css']) ? self::badge(true, __('on', 'wp-openspeed')) : self::badge(null, __('off in the settings', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge() ?></p>
                    <?php if ($crit_batch) : ?>
                        <p><?php esc_html_e('Critical CSS generation will resume in the next batch.', 'wp-openspeed'); ?></p>
                    <?php endif; ?>
                    <?php if ($crit_failed) : $nf = (int) ($crit['failures'] ?? 0); $np = (int) ($crit['pages'] ?? 0); ?>
                        <div class="notice notice-error inline"><p><strong><?php
                            echo esc_html($nf > 0 && $nf < $np
                                /* translators: 1: pages that failed, 2: total pages */
                                ? sprintf(__('The last critical CSS generation failed on %1$d of %2$d pages.', 'wp-openspeed'), $nf, $np)
                                : __('The last critical CSS generation failed.', 'wp-openspeed')); ?></strong>
                            <?php esc_html_e('A page without up-to-date critical CSS is served as always (full CSS, blocking): nothing breaks. The server retries every 30 minutes and refreshes the cache when it works.', 'wp-openspeed'); ?></p>
                            <?php if (!empty($crit['errors'])) : ?><p class="ls-small"><?php echo esc_html($crit_list($crit['errors'])); ?></p><?php endif; ?></div>
                    <?php endif; ?>
                    <?php if (!$crit) : ?>
                        <p><?php echo self::badge(null, __('no critical CSS yet', 'wp-openspeed')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
                        <p class="ls-small"><?php esc_html_e('It is made on the server, outside WordPress, by wp-openspeed-critical (server/ folder of the project; needs Docker), together with the cache refresh. Without it, pages load their full CSS first, as always.', 'wp-openspeed'); ?></p>
                    <?php else : ?>
                        <p><?php esc_html_e('Last generation:', 'wp-openspeed'); ?> <?php echo esc_html(self::when((string) ($crit['generated'] ?? ''))); ?><?php echo empty($crit['complete']) ? ' <span class="ls-small">' . esc_html__('(some pages only)', 'wp-openspeed') . '</span>' : ''; ?></p>
                        <p><?php
                            /* translators: 1: pages with critical CSS, 2: total pages */
                            echo esc_html(sprintf(__('Pages with critical CSS: %1$d of %2$d', 'wp-openspeed'), (int) $crit['with_file'], (int) ($crit['pages'] ?? 0))); ?>
                            <span class="ls-small"><?php
                            /* translators: 1: rebuilt, 2: unchanged, 3: excluded, 4: unverifiable, 5: failed */
                            echo esc_html(sprintf(__('(this run: %1$d rebuilt, %2$d unchanged, %3$d excluded, %4$d without critical CSS because they use CSS or scripts that cannot be checked, %5$d failed)', 'wp-openspeed'),
                                (int) ($crit['built'] ?? 0), (int) ($crit['kept'] ?? 0), (int) ($crit['excluded'] ?? 0), (int) ($crit['unverifiable'] ?? 0), (int) ($crit['failures'] ?? 0))); ?></span></p>
                        <?php if (!empty($crit['unverifiable_pages'])) : ?>
                            <p class="ls-small"><?php esc_html_e('Without critical CSS (CSS or scripts served by PHP, third party or with @import):', 'wp-openspeed'); ?> <?php echo esc_html($crit_list($crit['unverifiable_pages'])); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($crit['errors']) && !$crit_failed) : ?>
                            <p class="ls-small"><?php esc_html_e('Failures:', 'wp-openspeed'); ?> <?php echo esc_html($crit_list($crit['errors'])); ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div class="ls-buttons">
                        <a class="button" href="<?php echo esc_url(self::link('critical')); ?>"><?php esc_html_e('Rebuild the critical CSS now', 'wp-openspeed'); ?></a>
                    </div>
                    <p class="ls-small"><?php esc_html_e('The part of the CSS the first screen uses goes inside the page, and the full CSS loads without blocking. A page whose CSS, scripts or content changed is served as always until it gets new critical CSS: nothing stale is ever served.', 'wp-openspeed'); ?></p>
                </div>
            </div>

            <div class="ls-card" style="margin-top:16px">
                <h2><?php esc_html_e('Optimizations', 'wp-openspeed'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="openspeed_options">
                    <?php wp_nonce_field('openspeed_options'); ?>
                    <p><label><input type="checkbox" name="cloudflare_html_cache" value="1" <?php checked(!empty($o['cloudflare_html_cache'])); ?>> <strong><?php esc_html_e('Cloudflare HTML cache', 'wp-openspeed'); ?></strong></label></p>
                    <p><label><?php esc_html_e('Cloudflare zone ID', 'wp-openspeed'); ?> <input type="text" name="cloudflare_zone_id" maxlength="32" value="<?php echo esc_attr($o['cloudflare_zone_id']); ?>"></label>
                        <label><?php esc_html_e('Edge TTL (seconds)', 'wp-openspeed'); ?> <input type="number" name="cloudflare_ttl" min="60" max="2592000" value="<?php echo esc_attr($o['cloudflare_ttl']); ?>"></label></p>
                    <p class="ls-small"><?php esc_html_e('Token in wp-config.php', 'wp-openspeed'); ?> · <?php echo OpenSpeed_Cloudflare::has_token() ? esc_html__('Configured', 'wp-openspeed') : esc_html__('Missing', 'wp-openspeed'); ?></p>
                    <p><label><input type="checkbox" name="delay_js" value="1" <?php checked(!empty($o['delay_js'])); ?>> <strong><?php esc_html_e('Delay JavaScript', 'wp-openspeed'); ?></strong> <?php esc_html_e('until the first visitor interaction. Largest gain on mobile.', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="lazyload" value="1" <?php checked(!empty($o['lazyload'])); ?>> <strong><?php esc_html_e('Lazy load', 'wp-openspeed'); ?></strong> <?php esc_html_e('images, iframes and backgrounds (the first 2 images and the exclusions load normally).', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="preload_links" value="1" <?php checked(!empty($o['preload_links'])); ?>> <strong><?php esc_html_e('Prefetch the linked page', 'wp-openspeed'); ?></strong> <?php esc_html_e('(when the mouse rests on a link of this site, or on touch, its page starts downloading: the next page opens faster. Left out: links with ?, admin, login, cart, files and other sites; nothing with data saver)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="preload_lcp" value="1" <?php checked(!empty($o['preload_lcp'])); ?>> <strong><?php esc_html_e('Preload the main image', 'wp-openspeed'); ?></strong> <?php esc_html_e('(banner) with high priority.', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="image_dimensions" value="1" <?php checked(!empty($o['image_dimensions'])); ?>> <strong><?php esc_html_e('Add missing image dimensions', 'wp-openspeed'); ?></strong> <?php esc_html_e('(width and height read from the file when the tag lacks them, so the page does not jump when the image arrives. Check your theme sets height: auto on images.)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="remove_emoji" value="1" <?php checked(!empty($o['remove_emoji'])); ?>> <strong><?php esc_html_e('Remove the emoji script', 'wp-openspeed'); ?></strong></label></p>
                    <p><label><input type="checkbox" name="limit_heartbeat" value="1" <?php checked(!empty($o['limit_heartbeat'])); ?>> <strong><?php esc_html_e('Limit Heartbeat', 'wp-openspeed'); ?></strong> <?php esc_html_e('(off for visitors, every 60 s in the dashboard).', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="minify_css" value="1" <?php checked(!empty($o['minify_css'])); ?>> <strong><?php esc_html_e('Minify CSS', 'wp-openspeed'); ?></strong></label>
                        <label style="margin-left:16px"><input type="checkbox" name="minify_js" value="1" <?php checked(!empty($o['minify_js'])); ?>> <strong><?php esc_html_e('Minify JavaScript', 'wp-openspeed'); ?></strong></label>
                        <span class="ls-small"><?php esc_html_e('(uses the copies made on the server by wp-openspeed-minify; without them, nothing changes)', 'wp-openspeed'); ?></span></p>
                    <p><label><input type="checkbox" name="critical_css" value="1" <?php checked(!empty($o['critical_css'])); ?>> <strong><?php esc_html_e('Critical CSS', 'wp-openspeed'); ?></strong> <?php esc_html_e('(the first screen shows without waiting for the full CSS; uses the critical CSS made on the server by wp-openspeed-critical; independent of minification)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="preload_fonts" value="1" <?php checked(!empty($o['preload_fonts'])); ?>> <strong><?php esc_html_e('Preload the page fonts', 'wp-openspeed'); ?></strong> <?php esc_html_e('(the web fonts that draw the first screen, measured by wp-openspeed-critical, at most 2, right at the start of the <head>: the text does not jump when the font arrives; costs a little of the first paint)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="measured_backgrounds" value="1" <?php checked(!empty($o['measured_backgrounds'])); ?>> <strong><?php esc_html_e('Defer backgrounds by measurement', 'wp-openspeed'); ?></strong> <?php esc_html_e('(the generator sees which inline backgrounds show on the first screen of the phone and the desktop; the others load only when they come near, the first two included, which lazy loading otherwise keeps. Needs lazy loading on.)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="preconnect" value="1" <?php checked(!empty($o['preconnect'])); ?>> <strong><?php esc_html_e('Preconnect to third-party origins', 'wp-openspeed'); ?></strong> <?php esc_html_e('(wp-openspeed-critical sees which other sites the page requests before any interaction, such as fonts or images; up to 4 get a preconnect at the start of the <head>, so the connection starts earlier)', 'wp-openspeed'); ?></label></p>
                    <p><label><input type="checkbox" name="used_css" value="1" <?php checked(!empty($o['used_css'])); ?>> <strong><?php esc_html_e('Only the used CSS', 'wp-openspeed'); ?></strong> <?php esc_html_e('(the sheets the critical CSS defers become versions with only the rules the page uses, measured by wp-openspeed-critical; visitors without JavaScript get the full ones. Needs the critical CSS and the /openspeed-used/ location of the nginx snippet. Helps most when big sheets are not deferred by anything else; measure before and after)', 'wp-openspeed'); ?></label></p>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
                        <div><p><label for="ls-delay"><strong><?php esc_html_e('Never delay these scripts', 'wp-openspeed'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: part of the address or of the code; a line that starts and ends with # is a regular expression)', 'wp-openspeed'); ?></span></p>
                            <textarea id="ls-delay" name="delay_exclusions" rows="9"><?php echo esc_textarea(implode("\n", OpenSpeed::list_option('delay_exclusions'))); ?></textarea></div>
                        <div><p><label for="ls-lazy"><strong><?php esc_html_e('Never lazy load', 'wp-openspeed'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: class, file name or part of the tag)', 'wp-openspeed'); ?></span></p>
                            <textarea id="ls-lazy" name="lazy_exclusions" rows="9"><?php echo esc_textarea(implode("\n", OpenSpeed::list_option('lazy_exclusions'))); ?></textarea></div>
                        <div><p><label for="ls-minify"><strong><?php esc_html_e('Never minify these files', 'wp-openspeed'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: part of the path, such as wp-content/themes/my-theme/style.css; a line that starts and ends with # is a regular expression)', 'wp-openspeed'); ?></span></p>
                            <textarea id="ls-minify" name="minify_exclusions" rows="5"><?php echo esc_textarea(implode("\n", OpenSpeed::list_option('minify_exclusions'))); ?></textarea></div>
                        <div><p><label for="ls-critical"><strong><?php esc_html_e('No critical CSS on these pages', 'wp-openspeed'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: part of the path, such as /contact/; a line that starts and ends with # is a regular expression)', 'wp-openspeed'); ?></span></p>
                            <textarea id="ls-critical" name="critical_exclusions" rows="5"><?php echo esc_textarea(implode("\n", OpenSpeed::list_option('critical_exclusions'))); ?></textarea></div>
                        <div><p><label for="ls-used-keep"><strong><?php esc_html_e('Always keep in the used CSS', 'wp-openspeed'); ?></strong></label> <span class="ls-small"><?php esc_html_e('(one per line: part of a selector, such as recaptcha; a rule with it never goes. For classes a script of another site adds to the page)', 'wp-openspeed'); ?></span></p>
                            <textarea id="ls-used-keep" name="used_css_keep" rows="5"><?php echo esc_textarea(implode("\n", OpenSpeed::list_option('used_css_keep'))); ?></textarea></div>
                    </div>
                    <p class="ls-small"><?php esc_html_e('A single script can also opt out with the attribute data-openspeed-nodelay, a link or script tag can skip minification with data-openspeed-nominify, and a stylesheet link can skip critical CSS with data-openspeed-nocritical. Saving requests a full cache refresh.', 'wp-openspeed'); ?></p>
                    <p><button class="button button-primary"><?php esc_html_e('Save settings', 'wp-openspeed'); ?></button>
                        <a class="button" href="<?php echo esc_url(self::link('defaults')); ?>" onclick="return confirm(<?php echo esc_attr(wp_json_encode(__('Restore the default settings?', 'wp-openspeed'))); ?>)"><?php esc_html_e('Restore defaults', 'wp-openspeed'); ?></a></p>
                </form>
                <?php $cf_status = OpenSpeed_Cloudflare::status(); ?>
                <p id="openspeed-cf-status"><?php esc_html_e('Last Cloudflare purge', 'wp-openspeed'); ?> ·
                    <?php if (!$cf_status) {
                        esc_html_e('No purge yet', 'wp-openspeed');
                    } else {
                        $result = $cf_status['result'];
                        if ($result === 'ok') {
                            esc_html_e('OK', 'wp-openspeed');
                        } else {
                            $errors = [
                                'origin' => __('Origin cache error', 'wp-openspeed'),
                                'credentials' => __('Missing token', 'wp-openspeed'),
                                'transport' => __('Transport error or timeout', 'wp-openspeed'),
                                'response' => __('Invalid API response', 'wp-openspeed'),
                            ];
                            /* translators: %d: HTTP status of a failed purge. */
                            echo esc_html($errors[$result] ?? sprintf(__('Purge error (HTTP %d)', 'wp-openspeed'), (int) $result));
                        }
                        echo ' · ' . esc_html(wp_date('Y-m-d H:i:s T', (int) $cf_status['time']));
                    } ?>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="openspeed_cloudflare">
                    <?php wp_nonce_field('openspeed_cloudflare'); ?>
                    <button class="button" <?php disabled(!OpenSpeed_Cloudflare::has_token() || empty($o['cloudflare_zone_id'])); ?>><?php esc_html_e('Purge everything in Cloudflare', 'wp-openspeed'); ?></button>
                </form>
            </div>
        </div>
        <?php
    }
}
