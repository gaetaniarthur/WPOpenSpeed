<?php
/**
 * WP OpenSpeed core: HTML optimizations for anonymous visitors and page-cache refresh requests.
 *
 * Runs on every front-end request, so it stays small: one autoloaded option, no database query of its own, and the
 * output buffer only for anonymous GET page views.
 */
defined('ABSPATH') || exit;

final class OpenSpeed {
    const OPTION = 'openspeed_options';
    const QUEUE_DIR = 'wp-openspeed';   // inside wp-content/uploads; deny it in nginx (see server/nginx)
    /** Public path of the minified copies (server/nginx serves DATA_DIR/public there). */
    const MIN_URL = '/openspeed-min/';

    /**
     * Scripts that must not be delayed (plain substring, or a regular expression delimited by #). These defaults keep
     * jQuery and the Elementor / Elementor Pro boot scripts running early, which most Elementor sites need.
     */
    const DEFAULT_DELAY_EXCLUSIONS = [
        '#/jquery-?[0-9.](.*)(\.min|\.slim|\.slim\.min)?\.js#', '#/jquery-migrate(\.min)?\.js#',
        '/wp-includes/js/underscore.min.js', '/wp-includes/js/jquery/ui/core.min.js', '/wp-includes/js/backbone.min.js',
        '/elementor-pro/assets/lib/smartmenus/jquery.smartmenus.min.js', '/elementor-pro/assets/js/preloaded-elements-handlers.min.js',
        'elementorAdminBarConfig', 'elementorCommonConfig', 'elementorWebCliConfig', 'elementorDevToolsConfig',
    ];
    /** Images, iframes and backgrounds that must not be lazy loaded (substring of the tag, or #regex#). */
    const DEFAULT_LAZY_EXCLUSIONS = ['fetchpriority', 'skip-lazy', 'no-lazy', 'data-no-lazy', 'googletagmanager.com/ns.html'];
    /** <script> types that are not executable JavaScript: never touched. */
    const NON_JS_TYPES = ['application/ld+json', 'application/json', 'speculationrules', 'importmap', 'text/template', 'text/html', 'text/x-template'];

    /** Settings (defaults merged with what the panel saved). */
    public static function options() {
        static $o = null;
        if ($o === null) {
            $saved = get_option(self::OPTION, []);
            $o = array_merge([
                'delay_js' => 1, 'lazyload' => 1, 'preload_lcp' => 1, 'remove_emoji' => 1, 'limit_heartbeat' => 1,
                'minify_css' => 0, 'minify_js' => 0,
                'delay_exclusions' => self::DEFAULT_DELAY_EXCLUSIONS, 'lazy_exclusions' => self::DEFAULT_LAZY_EXCLUSIONS,
                'minify_exclusions' => [],
            ], is_array($saved) ? $saved : []);
        }
        return $o;
    }

    public static function list_option($key) {
        $v = self::options()[$key] ?? [];
        return is_array($v) ? $v : [];
    }

    public static function init() {
        $o = self::options();
        if (!empty($o['remove_emoji'])) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_action('wp_print_styles', 'print_emoji_styles');
            remove_action('admin_print_styles', 'print_emoji_styles');
            remove_filter('the_content_feed', 'wp_staticize_emoji');
            remove_filter('comment_text_rss', 'wp_staticize_emoji');
            remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
            add_filter('emoji_svg_url', '__return_false');
            add_filter('wp_resource_hints', static function ($urls, $type) {
                return $type === 'dns-prefetch'
                    // Removes the emoji CDN hint (nothing is loaded from it).
                    ? array_filter($urls, static fn($u) => strpos(is_array($u) ? ($u['href'] ?? '') : (string) $u, 's.w.org') === false) // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
                    : $urls;
            }, 10, 2);
        }
        if (!empty($o['limit_heartbeat'])) {
            add_action('wp_enqueue_scripts', static function () {
                if (!is_user_logged_in()) {
                    wp_deregister_script('heartbeat');
                }
            }, 100);
            add_filter('heartbeat_settings', static function ($s) {
                $s['interval'] = 60;
                return $s;
            });
        }
        add_action('template_redirect', [__CLASS__, 'maybe_buffer'], PHP_INT_MAX);
        // Page cache: refresh what changed.
        add_action('save_post', [__CLASS__, 'on_save_post'], 99, 3);
        add_action('deleted_post', static fn() => self::request_full_refresh('post deleted'));
        add_action('wp_update_nav_menu', static fn() => self::request_full_refresh('menu'));
        add_action('customize_save_after', static fn() => self::request_full_refresh('customizer'));
        add_action('switch_theme', static fn() => self::request_full_refresh('theme'));
        add_action('elementor/core/files/clear_cache', static fn() => self::request_full_refresh('elementor css'));
        add_action('comment_post', static function ($id, $approved) {
            if ($approved === 1 && ($c = get_comment($id))) {
                self::refresh_urls([get_permalink($c->comment_post_ID)]);
            }
        }, 10, 2);
    }

    // ------------------------------------------------------------------ HTML

    public static function maybe_buffer() {
        // Preview: an administrator sees the optimized page as a visitor does (never cached: it has a query string).
        $preview = isset($_GET['openspeed-preview']) && current_user_can('manage_options'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ((defined('OPENSPEED_DISABLE') && OPENSPEED_DISABLE) || is_admin() || (is_user_logged_in() && !$preview)
            || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_preview() || is_customize_preview() || is_embed()
            || (defined('REST_REQUEST') && REST_REQUEST) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)
            || sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET'
            || isset($_GET['elementor-preview']) || isset($_GET['openspeed-off'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }
        if (!apply_filters('openspeed_optimize_request', true)) {
            return;
        }
        ob_start([__CLASS__, 'optimize_html']);
    }

    /** Output buffer callback. Any failure returns the original HTML: never serve (or let nginx cache) a broken page. */
    public static function optimize_html($html) {
        if (!is_string($html) || stripos($html, '</html>') === false || stripos($html, '<head') === false) {
            return $html;
        }
        $original = $html;
        try {
            $o = self::options();
            if (!empty($o['lazyload']) || !empty($o['preload_lcp'])) {
                $html = self::lazy_and_lcp($html);
            }
            // Before the script delay, which renames src to data-openspeed-src.
            if (is_string($html) && (!empty($o['minify_css']) || !empty($o['minify_js']))) {
                $html = self::swap_minified($html, $o);
            }
            if (is_string($html) && !empty($o['delay_js'])) {
                $html = self::delay_scripts($html);
            }
        } catch (\Throwable $e) {
            error_log('wp-openspeed: optimization aborted: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return $original;
        }
        // A PCRE failure (backtrack or JIT limit) returns null: fall back to the original page.
        if (!is_string($html) || strlen($html) < strlen($original) * 0.5 || stripos($html, '</html>') === false) {
            error_log('wp-openspeed: invalid output (' . preg_last_error_msg() . '), serving the original HTML'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return $original;
        }
        return $html;
    }

    private static function excluded($text, array $list) {
        foreach ($list as $p) {
            $p = (string) $p;
            if ($p !== '' && $p[0] === '#') {
                if (@preg_match($p, $text)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- patterns are validated when saved
                    return true;
                }
            } elseif ($p !== '' && strpos($text, $p) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function delay_scripts($html) {
        $n = 0;
        $exclusions = self::list_option('delay_exclusions');
        $html = preg_replace_callback('#<script\b([^>]*)>(.*?)</script>#is', static function ($m) use (&$n, $exclusions) {
            $attrs = $m[1];
            $body = $m[2];
            // (?<![\w-]) keeps data-type= / data-src= from matching.
            $type = preg_match('#(?<![\w-])type\s*=\s*["\']?([^"\'\s>]+)#i', $attrs, $t) ? strtolower($t[1]) : '';
            if ($type !== '' && !in_array($type, ['text/javascript', 'module', 'application/javascript'], true)) {
                return $m[0];
            }
            if (in_array($type, self::NON_JS_TYPES, true) || stripos($attrs, 'data-openspeed-nodelay') !== false) {
                return $m[0];
            }
            $src = preg_match('#(?<![\w-])src\s*=\s*["\']([^"\']+)#i', $attrs, $s) ? $s[1] : '';
            if (self::excluded($src !== '' ? $src : $body, $exclusions) || ($src === '' && self::excluded($attrs, $exclusions))) {
                return $m[0];
            }
            if ($src === '' && trim($body) === '') {
                return $m[0];
            }
            $new = preg_replace('#(?<![\w-])type\s*=\s*["\']?[^"\'\s>]+["\']?#i', '', $attrs);
            if ($src !== '') {
                $new = preg_replace('#(?<![\w-])src\s*=#i', 'data-openspeed-src=', $new);
            }
            $extra = ' type="text/openspeed-delayed"' . ($type === 'module' ? ' data-openspeed-type="module"' : '');
            $n++;
            return '<script' . $extra . $new . '>' . $body . '</script>';
        }, $html);
        if ($n > 0 && is_string($html)) {
            $html = preg_replace('#</body>#i', self::loader_js() . '</body>', $html, 1);
        }
        return $html;
    }

    /**
     * Runs the delayed scripts, in document order, on the first interaction. Downloads in parallel (link preload),
     * executes in sequence (chained onload, 8 s timeout per script), replays DOMContentLoaded/load and jQuery ready
     * for code that registered them, and runs tag managers (GTM/gtag) last.
     */
    private static function loader_js() {
        return '<script data-openspeed-nodelay>(function(){var E=["keydown","mousedown","mousemove","touchmove","touchstart","touchend","wheel"],f=!1;function g(){if(f)return;f=!0;E.forEach(function(e){removeEventListener(e,g,{passive:!0})});var q0=[].slice.call(document.querySelectorAll("script[type=\\"text/openspeed-delayed\\"]")),tm=function(s){return /googletagmanager|gtm\\.start|gtag\\(/.test((s.getAttribute("data-openspeed-src")||"")+s.text)},q=q0.filter(function(s){return !tm(s)}).concat(q0.filter(tm)),d=[],l=[],dA=document.addEventListener,wA=window.addEventListener;q.forEach(function(s){var u=s.getAttribute("data-openspeed-src");if(!u||s.getAttribute("data-openspeed-type")==="module")return;var p=document.createElement("link");p.rel="preload";p.as="script";p.href=u;var co=s.getAttribute("crossorigin");if(co!==null)p.setAttribute("crossorigin",co);var ig=s.getAttribute("integrity");if(ig)p.integrity=ig;document.head.appendChild(p)});document.addEventListener=function(t,h,o){if(t==="DOMContentLoaded"||t==="readystatechange"){d.push([this,t,h]);return}return dA.call(this,t,h,o)};window.addEventListener=function(t,h,o){if(t==="load"){l.push([this,t,h]);return}if(t==="DOMContentLoaded"){d.push([this,t,h]);return}return wA.call(this,t,h,o)};var J=window.jQuery,rq=[],oR=J&&J.fn&&J.fn.ready;if(oR){J.fn.ready=function(h){rq.push(h);return this}}function c(x){try{var h=x[2];(typeof h==="function"?h:h.handleEvent.bind(h)).call(x[0],new Event(x[1]))}catch(e){console.error(e)}}(function n(){var s=q.shift();if(s&&s.hasAttribute("nomodule")&&"noModule"in HTMLScriptElement.prototype){s.parentNode.removeChild(s);return n()}if(!s){document.addEventListener=dA;window.addEventListener=wA;if(oR){J.fn.ready=oR;rq.forEach(function(h){try{h.call(document,J)}catch(e){console.error(e)}})}d.forEach(c);l.forEach(c);return}var k=document.createElement("script");for(var i=0;i<s.attributes.length;i++){var a=s.attributes[i];if(a.name==="type"||a.name==="data-openspeed-src"||a.name==="data-openspeed-type")continue;k.setAttribute(a.name,a.value)}var ty=s.getAttribute("data-openspeed-type");if(ty)k.type=ty;var u=s.getAttribute("data-openspeed-src");if(u){var ok=!1,t,end=function(){if(ok)return;ok=!0;clearTimeout(t);n()};k.async=!0;k.onload=k.onerror=end;t=setTimeout(function(){console.warn("wp-openspeed: slow script, moving on: "+u);end()},8000);k.src=u;s.parentNode.replaceChild(k,s)}else{k.text=s.text;s.parentNode.replaceChild(k,s);n()}})()}E.forEach(function(e){addEventListener(e,g,{passive:!0})})})();</script>';
    }

    /**
     * Preloads the main image (LCP): the first <picture> whose <img> is eager or fetchpriority="high". One preload per
     * <source> with its media query, and a negated media query for the <img>, so a phone downloads only its version.
     */
    private static function preload_lcp($html) {
        if (!preg_match('#<picture\b[^>]*>(.*?)</picture>#is', $html, $p)) {
            return $html;
        }
        if (!preg_match('#<img\b[^>]*(fetchpriority=["\']high|loading=["\']eager)[^>]*>#i', $p[1], $img)) {
            return $html;
        }
        $links = [];
        $medias = [];
        if (preg_match_all('#<source\b[^>]*>#i', $p[1], $ss)) {
            foreach ($ss[0] as $s) {
                if (!preg_match('#\bmedia=["\']([^"\']+)#i', $s, $md) || !preg_match('#\bsrcset=["\']([^"\'\s,]+)#i', $s, $sr)) {
                    continue;
                }
                $medias[] = $md[1];
                $links[] = '<link rel="preload" as="image" href="' . esc_attr($sr[1]) . '" media="' . esc_attr($md[1]) . '" fetchpriority="high">';
            }
        }
        if (preg_match('#(?<![\w-])src=["\']([^"\']+)#i', $img[0], $src)) {
            $neg = count($medias) === 1 ? ' media="' . esc_attr('not all and ' . $medias[0]) . '"' : '';
            $links[] = '<link rel="preload" as="image" href="' . esc_attr($src[1]) . '"' . $neg . ' fetchpriority="high">';
        }
        return $links ? preg_replace('#</head>#i', implode('', $links) . '</head>', $html, 1) : $html;
    }

    private static function lazy_and_lcp($html) {
        $o = self::options();
        if (!empty($o['preload_lcp'])) {
            $html = self::preload_lcp($html);
        }
        if (empty($o['lazyload']) || !is_string($html)) {
            return $html;
        }
        $exclusions = self::list_option('lazy_exclusions');
        $has_priority = stripos($html, 'fetchpriority="high"') !== false || stripos($html, "fetchpriority='high'") !== false;
        $i = 0;
        // The first image gets fetchpriority="high" (unless the page already marks one); the first two are never lazy.
        $html = preg_replace_callback('#<img\b[^>]*>#i', static function ($m) use (&$i, $has_priority, $exclusions) {
            $tag = $m[0];
            $i++;
            if ($i === 1 && !$has_priority && stripos($tag, 'fetchpriority') === false) {
                $tag = preg_replace('#\sloading\s*=\s*["\']?lazy["\']?#i', '', $tag);
                return preg_replace('#^<img\b#i', '<img fetchpriority="high"', $tag);
            }
            if ($i <= 2 || stripos($tag, 'loading=') !== false || self::excluded($tag, $exclusions)) {
                return $tag;
            }
            return preg_replace('#^<img\b#i', '<img loading="lazy"' . (stripos($tag, 'decoding=') === false ? ' decoding="async"' : ''), $tag);
        }, $html);
        // Iframes (videos, maps). A hidden iframe (inside <noscript>, display:none) is left alone: lazy would never load it.
        $html = preg_replace_callback('#<iframe\b[^>]*>#i', static function ($m) use ($exclusions) {
            $tag = $m[0];
            if (stripos($tag, 'loading=') !== false || self::excluded($tag, $exclusions) || preg_match('#display\s*:\s*none#i', $tag)) {
                return $tag;
            }
            return preg_replace('#^<iframe\b#i', '<iframe loading="lazy"', $tag);
        }, (string) $html);
        // Inline backgrounds (style="background-image:url(...)"), as page builders print them. The first two stay.
        $b = 0;
        $html = preg_replace_callback('#(<(?:div|section|a|span|figure)\b[^>]*?)\sstyle="([^"]*?)background-image:\s*url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)\s*;?([^"]*)"#i', static function ($m) use (&$b, $exclusions) {
            $b++;
            if ($b <= 2 || self::excluded($m[0], $exclusions) || stripos($m[1], 'data-openspeed-bg') !== false
                || stripos($m[2] . $m[4], 'url(') !== false || preg_match('#^\s*!\s*important#i', $m[4])) {
                return $m[0];
            }
            $rest = trim($m[2] . $m[4]);
            return $m[1] . ' data-openspeed-bg="' . esc_attr($m[3]) . '"' . ($rest !== '' ? ' style="' . $rest . '"' : '');
        }, (string) $html);
        if (is_string($html) && $b > 2 && strpos($html, 'data-openspeed-bg=') !== false) {
            $js = '<script data-openspeed-nodelay>(function(){var e=[].slice.call(document.querySelectorAll("[data-openspeed-bg]"));'
                . 'function s(x){x.style.backgroundImage="url(\""+x.getAttribute("data-openspeed-bg")+"\")";x.removeAttribute("data-openspeed-bg")}'
                . 'if(!("IntersectionObserver" in window)){e.forEach(s);return}'
                . 'var o=new IntersectionObserver(function(v){v.forEach(function(i){if(i.isIntersecting){s(i.target);o.unobserve(i.target)}})},{rootMargin:"300px"});'
                . 'e.forEach(function(x){o.observe(x)})})();</script>';
            $html = preg_replace('#</body>#i', $js . '</body>', $html, 1);
        }
        return $html;
    }

    // ------------------------------------------------------------------ Minified copies
    // The copies are written OUTSIDE PHP-FPM by server/bin/wp-openspeed-minify, as its own user, in DATA_DIR (default
    // /var/lib/wp-openspeed): "public/" (served by nginx at /openspeed-min/) and "manifest/manifest.json". The web
    // server user cannot write anywhere in that chain. Here the manifest is only READ and the URL swapped in the HTML,
    // and only when the copy matches the original as it is now: size, date and ctime (which touch cannot forge), then
    // the content hash. Otherwise, the original. Each version has its hash in the file name; old ones stay 48 h.

    /** DATA_DIR as WordPress sees it (read only). Override with OPENSPEED_DATA_DIR in wp-config.php. */
    public static function data_dir() {
        return defined('OPENSPEED_DATA_DIR') ? rtrim((string) OPENSPEED_DATA_DIR, '/') : '/var/lib/wp-openspeed';
    }

    /** Path of the install on the domain ("" at the root, "/blog" in a subfolder). */
    private static function site_base() {
        return rtrim((string) (wp_parse_url(site_url(), PHP_URL_PATH) ?? ''), '/');
    }

    /** The whole manifest, or [] when missing, broken or made for another base. Read once per request. */
    public static function min_manifest() {
        static $j = null;
        if ($j === null) {
            $f = self::data_dir() . '/manifest/manifest.json';
            $j = @is_readable($f) && @filesize($f) < 8388608 ? json_decode((string) @file_get_contents($f), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local file, open_basedir may forbid it
            // Root of the domain only: nginx serves /openspeed-min/ at the root and the minifier resolves CSS paths
            // from there. WordPress in a subfolder keeps the originals instead of an untested path.
            if (!is_array($j) || ($j['version'] ?? 0) !== 1 || !is_array($j['files'] ?? null) || self::site_base() !== '' || ($j['base'] ?? null) !== '') {
                $j = [];
            }
        }
        return $j;
    }

    private static function min_files() {
        return self::min_manifest()['files'] ?? [];
    }

    private static function port($scheme, $port) {
        return $port ? (int) $port : (strtolower((string) $scheme) === 'http' ? 80 : 443);
    }

    /**
     * Path relative to the WordPress root of an address of this site, or null. An address with a host needs the same
     * host and port as the site (the scheme's default port when omitted). A relative path without a leading "/"
     * depends on the page it is in: left alone.
     */
    private static function site_rel(array $p) {
        $home = wp_parse_url(home_url());
        if (isset($p['host'])) {
            if (!is_array($home) || strcasecmp($p['host'], $home['host'] ?? '') !== 0) {
                return null;   // CDN, third parties
            }
            $scheme = $p['scheme'] ?? ($home['scheme'] ?? 'https');
            if (self::port($scheme, $p['port'] ?? null) !== self::port($home['scheme'] ?? 'https', $home['port'] ?? null)) {
                return null;
            }
        } elseif (($p['path'][0] ?? '') !== '/') {
            return null;
        }
        $base = self::site_base();
        $path = rawurldecode($p['path']);
        if ($base !== '') {
            if (strpos($path, $base . '/') !== 0) {
                return null;
            }
            $path = substr($path, strlen($base));
        }
        $rel = ltrim($path, '/');
        return ($rel === '' || strpos($rel, '..') !== false || strpos($rel, "\0") !== false) ? null : $rel;
    }

    /**
     * Is the manifest copy valid for the original as it is now, and on disk? Same rule on the site and in the panel.
     * Different size, date or ctime invalidate without reading the file; when equal, the content is still checked
     * (sha256 of the original, first 32 hex chars, as the minifier writes in "fh"), because two writes in the same second
     * leave size, date and ctime equal. Cached for the request only.
     */
    private static function copy_valid($rel, array $v) {
        static $memo = [];
        $key = $rel . '|' . ($v['fh'] ?? '') . '|' . ($v['file'] ?? '');
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        $ok = false;
        $orig = ABSPATH . $rel;
        $file = (string) ($v['file'] ?? '');
        $st = @stat($orig); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ($st && ($st['size'] . ':' . $st['mtime'] . ':' . $st['ctime']) === ($v['source'] ?? '')
            && $file !== '' && strpos($file, '..') === false && @is_file(self::data_dir() . '/public/' . $file) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            && strlen((string) ($v['fh'] ?? '')) === 32) {
            $h = @hash_file('sha256', $orig); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            $ok = is_string($h) && hash_equals((string) $v['fh'], substr($h, 0, 32));
        }
        return $memo[$key] = $ok;
    }

    /** Address of the original -> address of the copy (decoded), or null. Keeps scheme, host, port and query. */
    public static function minified_url($url) {
        $man = self::min_files();
        if (!$man) {
            return null;
        }
        $u = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
        $p = wp_parse_url($u);
        if (!is_array($p) || empty($p['path']) || isset($p['fragment'])) {
            return null;
        }
        $rel = self::site_rel($p);
        if ($rel === null || !isset($man[$rel]) || self::excluded($rel, self::list_option('minify_exclusions'))) {
            return null;
        }
        if (!self::copy_valid($rel, $man[$rel])) {
            return null;
        }
        $pos = strpos($u, $p['path']);
        if ($pos === false) {
            return null;
        }
        $new = self::MIN_URL . str_replace('%2F', '/', rawurlencode($man[$rel]['file']));
        return substr($u, 0, $pos) . $new . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** Attributes of a tag, quotes respected: [lowercase name => [value, offset of the value, quote]]. */
    private static function attributes($tag) {
        $out = [];
        if (preg_match_all('#\s([^\s=>"\'/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+)))?#', $tag, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $a) {
                $name = strtolower($a[1][0]);
                if (isset($out[$name])) {
                    continue;   // like the browser: the first one wins
                }
                foreach ([2 => '"', 3 => "'", 4 => ''] as $i => $q) {
                    if (isset($a[$i]) && $a[$i][1] >= 0) {
                        $out[$name] = [$a[$i][0], $a[$i][1], $q];
                        continue 2;
                    }
                }
                $out[$name] = ['', -1, ''];
            }
        }
        return $out;
    }

    /**
     * Swaps href/src of <link> and <script> of this site for the minified copy. The tag is read whole, quotes respected
     * (a ">" inside title="A > B" does not end the tag). Left alone: tags with integrity (SRI hashes the original),
     * type="module", rel="modulepreload" and data-openspeed-nominify.
     */
    private static function swap_minified($html, array $o) {
        if (!self::min_files()) {
            return $html;
        }
        $css = !empty($o['minify_css']);
        $js = !empty($o['minify_js']);
        return preg_replace_callback('#<(link|script)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>#i', static function ($m) use ($css, $js) {
            $tag = $m[0];
            $at = self::attributes(substr($tag, 1 + strlen($m[1]), -1));
            $shift = 1 + strlen($m[1]);
            if (isset($at['integrity']) || isset($at['data-openspeed-nominify'])
                || strtolower(trim($at['type'][0] ?? '')) === 'module'
                || preg_match('#(^|\s)modulepreload(\s|$)#i', $at['rel'][0] ?? '')) {
                return $tag;
            }
            $name = strtolower($m[1]) === 'link' ? 'href' : 'src';
            if (!isset($at[$name]) || $at[$name][2] === '' || $at[$name][1] < 0) {
                return $tag;   // quoted values only
            }
            [$url, $pos] = $at[$name];
            $path = (string) wp_parse_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5), PHP_URL_PATH);
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!(($ext === 'css' && $css) || ($ext === 'js' && $js))) {
                return $tag;
            }
            $newurl = self::minified_url($url);
            if ($newurl === null) {
                return $tag;
            }
            $pos += $shift;
            $swapped = substr($tag, 0, $pos) . esc_attr($newurl) . substr($tag, $pos + strlen($url));
            // The "never delay" list matches addresses (jquery.js, regexes...), and the copy's address differs
            // (/openspeed-min/.../file.<hash>.js). So it is decided HERE, on the original address, with the same rule
            // the delay would use; the result travels as data-openspeed-nodelay, which the delay respects.
            if ($name === 'src' && !isset($at['data-openspeed-nodelay']) && self::excluded($url, self::list_option('delay_exclusions'))) {
                $swapped = '<script data-openspeed-nodelay' . substr($swapped, strlen('<script'));
            }
            return $swapped;
        }, $html);
    }

    /** Summary for the panel, with the same validity rule as the site. */
    public static function minify_summary() {
        $j = self::min_manifest();
        if (!$j) {
            return null;
        }
        $current = 0;
        $stale = [];
        foreach ($j['files'] as $rel => $v) {
            if (self::copy_valid($rel, $v)) {
                $current++;
            } elseif (count($stale) < 10) {
                $stale[] = $rel;
            }
        }
        return ['generated' => $j['generated'] ?? '', 'summary' => $j['summary'] ?? [], 'total' => count($j['files']),
            'current' => $current, 'stale' => $stale, 'old' => count($j['old'] ?? []),
            'no_js' => !empty($j['no_js']), 'no_css' => !empty($j['no_css'])];
    }

    // ------------------------------------------------------------------ Page cache (nginx)

    public static function refresh_secret() {
        return defined('OPENSPEED_REFRESH_SECRET') && is_string(OPENSPEED_REFRESH_SECRET) && strlen(OPENSPEED_REFRESH_SECRET) >= 32
            ? OPENSPEED_REFRESH_SECRET : '';
    }

    public static function refresh_base() {
        $b = defined('OPENSPEED_REFRESH_BASE') ? (string) OPENSPEED_REFRESH_BASE : 'http://127.0.0.1';
        return untrailingslashit(preg_match('#^https?://[^/\s]+#i', $b) ? $b : 'http://127.0.0.1');
    }

    /**
     * Host header for server-side requests: the host of the home URL WITH its port. Without the port, WordPress would
     * answer a canonical 301 to the URL with the port, and nginx would cache that redirect under the visitors' key.
     */
    public static function host_header() {
        $home = wp_parse_url(home_url());
        return ($home['host'] ?? '') . (isset($home['port']) ? ':' . (int) $home['port'] : '');
    }

    public static function cache_header() {
        return defined('OPENSPEED_CACHE_HEADER') ? (string) OPENSPEED_CACHE_HEADER : 'X-OpenSpeed-Cache';
    }

    public static function on_save_post($id, $post, $update) {
        if (wp_is_post_revision($id) || wp_is_post_autosave($id) || !$post || $post->post_status === 'auto-draft') {
            return;
        }
        if ($post->post_type === 'elementor_library') {   // templates (header, footer...) appear on many pages
            self::request_full_refresh('template ' . $id);
            return;
        }
        $type = get_post_type_object($post->post_type);
        if (!$type || !$type->public) {
            return;
        }
        $urls = [get_permalink($id), home_url('/')];
        if ($post->post_type === 'post') {
            $posts_page = (int) get_option('page_for_posts');
            if ($posts_page) {
                $urls[] = get_permalink($posts_page);
            }
            foreach ((array) wp_get_post_terms($id, ['category', 'post_tag'], ['fields' => 'ids']) as $t) {
                $l = get_term_link((int) $t);
                if (!is_wp_error($l)) {
                    $urls[] = $l;
                }
            }
        }
        // Sitemaps change on publish: core, and the index used by Yoast SEO and Rank Math.
        $urls[] = home_url('/wp-sitemap.xml');
        $urls[] = home_url('/sitemap_index.xml');
        $urls[] = home_url('/' . $post->post_type . '-sitemap.xml');
        self::refresh_urls((array) apply_filters('openspeed_refresh_urls', $urls, $post));
    }

    /**
     * Asks nginx to fetch fresh copies of these URLs (server to server, secret header, non-blocking). The secret
     * never reaches PHP from outside: the nginx config clears the header before fastcgi.
     */
    public static function refresh_urls(array $urls) {
        $secret = self::refresh_secret();
        if ($secret === '') {
            return 0;
        }
        $home = wp_parse_url(home_url());
        $host = $home['host'] ?? '';
        $proto = ($home['scheme'] ?? 'https') === 'https' ? 'https' : 'http';
        $host_header = self::host_header();
        $n = 0;
        foreach (array_unique(array_filter(array_map('strval', $urls))) as $u) {
            $p = wp_parse_url($u);
            if (!$p || ($p['host'] ?? $host) !== $host) {
                continue;
            }
            $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            wp_remote_get(self::refresh_base() . $path, [
                'blocking' => false, 'timeout' => 1, 'redirection' => 0, 'sslverify' => false,
                'headers' => ['Host' => $host_header, 'X-Forwarded-Proto' => $proto, 'X-OpenSpeed-Refresh' => $secret, 'User-Agent' => 'openspeed-refresh'],
            ]);
            $n++;
        }
        return $n;
    }

    /** Full refresh: PHP only drops a request file; the preload job on the server (server/bin) renews every URL. */
    public static function request_full_refresh($reason = '') {
        $dir = self::queue_dir();
        if ($dir === '') {
            return false;
        }
        return false !== @file_put_contents($dir . '/renew-all', gmdate('c') . ' ' . substr(sanitize_text_field((string) $reason), 0, 80) . "\n", FILE_APPEND | LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
    }

    /** wp-content/uploads/wp-openspeed, created with an index.php and a deny-all .htaccess (Apache). Empty on failure. */
    public static function queue_dir() {
        $up = wp_upload_dir(null, false);
        if (!empty($up['error'])) {
            return '';
        }
        $dir = trailingslashit($up['basedir']) . self::QUEUE_DIR;
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return '';
        }
        if (!file_exists($dir . '/ping.txt')) {
            // index.php and .htaccess keep the folder closed on Apache; ping.txt lets the panel check that nginx denies it.
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
            @file_put_contents($dir . '/.htaccess', "Require all denied\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
            @file_put_contents($dir . '/ping.txt', "wp-openspeed\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
        }
        return $dir;
    }
}
