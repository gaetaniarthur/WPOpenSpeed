<?php
/**
 * WP OpenSpeed core: HTML optimizations for anonymous visitors and page-cache refresh requests.
 *
 * Runs on every front-end request, so it stays small: one autoloaded option, no database query of its own, and the
 * output buffer only for anonymous GET page views.
 */
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-openspeed-cloudflare.php';

final class OpenSpeed {
    const OPTION = 'openspeed_options';
    const QUEUE_DIR = 'wp-openspeed';   // inside wp-content/uploads; deny it in nginx (see server/nginx)
    /** Public path of the minified copies (server/nginx serves DATA_DIR/public there). */
    const MIN_URL = '/openspeed-min/';
    // Used CSS: selector parts that always stay. Classes added by a script of another site (the generator downloads
    // nothing from outside, so it cannot find them in the code), such as the reCAPTCHA badge (.grecaptcha-badge).
    const USED_KEEP = ['recaptcha'];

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

    /** Settings (defaults merged with what the panel saved). */
    public static function options() {
        static $o = null;
        if ($o === null) {
            $saved = get_option(self::OPTION, []);
            $o = array_merge([
                'delay_js' => 1, 'lazyload' => 1, 'preload_lcp' => 1, 'remove_emoji' => 1, 'limit_heartbeat' => 1,
                'cloudflare_html_cache' => 0, 'cloudflare_zone_id' => '', 'cloudflare_ttl' => OpenSpeed_Cloudflare::DEFAULT_TTL,
                'minify_css' => 0, 'minify_js' => 0, 'critical_css' => 0, 'preload_fonts' => 0, 'image_dimensions' => 0, 'measured_backgrounds' => 0, 'used_css' => 0, 'preload_links' => 0, 'preconnect' => 0,
                'delay_exclusions' => self::DEFAULT_DELAY_EXCLUSIONS, 'lazy_exclusions' => self::DEFAULT_LAZY_EXCLUSIONS,
                'minify_exclusions' => [], 'critical_exclusions' => [], 'used_css_keep' => self::USED_KEEP,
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
        OpenSpeed_Cloudflare::init();
        add_action('wp_after_insert_post', [__CLASS__, 'on_save_post'], 99, 4);
        add_action('deleted_post', [OpenSpeed_Cloudflare::class, 'post_deleted']);
        add_action('wp_update_nav_menu', static fn() => self::request_full_refresh('menu'));
        add_action('customize_save_after', static fn() => self::request_full_refresh('customizer'));
        add_action('switch_theme', static fn() => self::request_full_refresh('theme'));
        add_action('elementor/core/files/clear_cache', static fn() => self::$elementor_queued = self::request_full_refresh('elementor css'));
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
            // Before lazy loading, which rewrites the start of <img> tags.
            if (!empty($o['image_dimensions'])) {
                $html = self::image_dimensions($html);
            }
            if (is_string($html) && (!empty($o['lazyload']) || !empty($o['preload_lcp']))) {
                $html = self::lazy_and_lcp($html);
            }
            // Before the script delay, which renames src to data-openspeed-src.
            if (is_string($html) && (!empty($o['minify_css']) || !empty($o['minify_js']))) {
                $html = self::swap_minified($html, $o);
            }
            if (is_string($html) && !empty($o['delay_js'])) {
                $html = self::delay_scripts($html);
            }
            // Last: the critical CSS applies to the final sheet addresses (copies included) and must know which
            // scripts run before the interaction (the ones not delayed enter the signature). Touches only <link>/<style>.
            if (is_string($html) && (!empty($o['critical_css']) || !empty($o['preload_fonts']) || (!empty($o['measured_backgrounds']) && !empty($o['lazyload'])) || !empty($o['preconnect']) || isset($_GET[self::CRITICAL_PARAM]))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only switch
                $html = self::critical($html, $o);
            }
            // Link preload: after the critical CSS (the script is in neither the signature nor the marker) and outside
            // the script delay.
            if (is_string($html) && !empty($o['preload_links'])) {
                $html = self::preload_links($html);
            }
        } catch (\OverflowException $e) {
            return $original;   // Reader budget exceeded. Discard every partial edit.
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

    // ------------------------------------------------------------------ HTML reader
    // Every change to the page goes through this reader (1.3.0). Regular expressions over the raw HTML matched text that
    // only LOOKS like a tag: a "<link>" inside a script string or a comment, a "<script>" or "<!--" inside an attribute,
    // a "</head>" inside a string. Some of that was rewritten (changing the JavaScript the visitor gets) and some of it
    // hid real elements from the critical CSS checks.

    /**
     * Reads the HTML in one pass, without backtracking (no PCRE limit on large pages), with the browser's tokenizer
     * rules where they matter here:
     *  - comments up to "-->" or "--!>" (and the empty "<!-->" and "<!--->"); unclosed, up to the end; "<!DOCTYPE>",
     *    "<?...>" and "</ x>" are comments up to ">";
     *  - attributes with double, single or no quotes: "<script", "<!--" or "</head>" inside an attribute is just text;
     *  - raw text (nothing inside is a tag): script (with the "<!--" / "<script" escape states, which move its end),
     *    style, textarea, title, xmp, iframe, noembed, noframes, noscript (the browser runs JavaScript) and plaintext;
     *  - <template> (its content, even nested, is not part of the page) and svg/math (style and script are not raw,
     *    CDATA exists; an HTML tag the browser moves out of them, including </p> and </br>, closes them, as in the
     *    browser).
     * Returns ['tags' => [...], 'hidden' => [[start, end], ...]] (comments), or null. Each tag: n (lowercase name),
     * i/f (start and end in the HTML), a (attributes: name => [raw value, offset, quote, decoded value]; the first wins,
     * as in the browser), l (every attribute occurrence, in order: [name, start, end]), x (end tag), p (inside
     * <template>), e (inside svg/math), r (a real element of the HTML document: neither), c ([start, end] of the
     * content of script/style/...). Callers: null = cannot be read = nothing changes, or the page is unverifiable.
     */
    private static function read_html($html) {
        static $last = null;
        if (!is_string($html)) {
            return null;
        }
        if ($last !== null && $last[0] === $html) {
            return $last[1];
        }
        // Drop the old tree before allocating the next one. Keep room for decoded values, edits and output.
        $last = null;
        $limit = strtoupper(trim((string) ini_get('memory_limit')));
        $bytes = (float) $limit * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][substr($limit, -1)] ?? 1);
        $budget = $bytes > 0 ? $bytes - 12582912 - 8 * strlen($html) : PHP_INT_MAX;
        $estimate = substr_count($html, '<') - substr_count($html, '<!');
        if ($estimate > 100000 || memory_get_usage(true) + 3072 * $estimate > $budget) {
            throw new \OverflowException();
        }
        $r = self::read_html_now($html, $budget);
        $last = [$html, $r];
        return $r;
    }

    private static function read_html_now($h, $budget) {
        $n = strlen($h);
        $i = 0;
        $tags = [];
        $hidden = [];
        $tpl = 0;
        $stack = [];   // open svg/math ('f') and, inside them, the points where it becomes HTML again ('h')
        $open = [];    // style/script inside svg/math: index of the start tag, for the content
        $raw = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext'];
        $breakout = ['b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'embed', 'h1', 'h2',
            'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing', 'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby',
            's', 'small', 'span', 'strong', 'strike', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var'];
        $integration = ['foreignobject', 'desc', 'title', 'mi', 'mo', 'mn', 'ms', 'mtext'];
        $until = static function ($needle, $from) use ($h, $n) {
            $p = strpos($h, $needle, min($from, $n));
            return $p === false ? $n : $p + strlen($needle);
        };
        $step = 0;
        while ($i < $n) {
            if ((++$step & 31) === 0 && ($step > 100000 || memory_get_usage(true) > $budget)) {
                throw new \OverflowException();
            }
            $lt = strpos($h, '<', $i);
            if ($lt === false) {
                break;
            }
            $c = $h[$lt + 1] ?? '';
            $foreign = $stack && end($stack)[1] === 'f';
            if ($c === '!' || $c === '?') {
                if ($c === '!' && substr($h, $lt + 2, 2) === '--') {
                    $p = $lt + 4;
                    if (($h[$p] ?? '') === '>') {
                        $f = $p + 1;
                    } elseif (substr($h, $p, 2) === '->') {
                        $f = $p + 2;
                    } else {
                        $f = min($until('-->', $p), $until('--!>', $p));
                    }
                } elseif ($c === '!' && $foreign && substr($h, $lt + 2, 7) === '[CDATA[') {
                    $f = $until(']]>', $lt + 9);
                } else {
                    $f = $until('>', $lt + 2);
                }
                $hidden[] = [$lt, $f];
                $i = $f;
                continue;
            }
            $close = $c === '/';
            $p = $close ? $lt + 2 : $lt + 1;
            $d = $h[$p] ?? '';
            if ($d === '' || !ctype_alpha($d)) {
                if ($close && $d === '>') {
                    $i = $p + 1;
                    continue;
                }
                if ($close && $d !== '') {
                    $f = $until('>', $p);
                    $hidden[] = [$lt, $f];
                    $i = $f;
                    continue;
                }
                $i = $lt + 1;   // a lone "<" is text
                continue;
            }
            $t = self::read_tag($h, $p);
            if ($t === null) {
                break;   // end of file inside the tag: the browser drops the tag
            }
            [$name, $end, $at, $self] = $t;
            // HTML the browser moves out of svg/math (including </p> and </br>): the open svg/math close up to the point
            // where it is HTML again, and the tag goes on as HTML, as in the browser.
            if ($foreign && (($close && ($name === 'p' || $name === 'br')) || (!$close && (in_array($name, $breakout, true)
                || ($name === 'font' && (isset($at['color']) || isset($at['face']) || isset($at['size']))))))) {
                while ($stack && end($stack)[1] === 'f') {
                    array_pop($stack);
                }
                $open = [];
                $foreign = false;
            }
            $tag = ['n' => $name, 'i' => $lt, 'f' => $end, 'a' => $at, 'l' => $t[4], 'x' => $close, 'p' => $tpl > 0, 'e' => $foreign, 'r' => $tpl === 0 && !$foreign];
            $i = $end;
            if ($close) {
                if ($foreign && ($name === 'style' || $name === 'script') && isset($open[$name])) {
                    $tags[$open[$name]]['c'] = [$tags[$open[$name]]['f'], $lt];
                    unset($open[$name]);
                }
                if (!$foreign && $name === 'template' && $tpl > 0) {
                    $tpl--;
                }
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    if ($stack[$k][0] === $name) {
                        array_splice($stack, $k);
                        break;
                    }
                }
                $tags[] = $tag;
                continue;
            }
            if ($foreign) {
                if (!$self) {
                    if ($name === 'svg' || $name === 'math') {
                        $stack[] = [$name, 'f'];
                    } elseif (in_array($name, $integration, true)
                        || ($name === 'annotation-xml' && in_array(strtolower($at['encoding'][3] ?? ''), ['text/html', 'application/xhtml+xml'], true))) {
                        $stack[] = [$name, 'h'];
                    } elseif ($name === 'style' || $name === 'script') {
                        $open[$name] = count($tags);
                    }
                }
                $tags[] = $tag;
                continue;
            }
            if ($name === 'svg' || $name === 'math') {
                if (!$self) {
                    $stack[] = [$name, 'f'];
                }
                $tags[] = $tag;
                continue;
            }
            if ($name === 'template') {
                $tpl++;
            }
            if (!in_array($name, $raw, true)) {
                $tags[] = $tag;
                continue;
            }
            if ($name === 'plaintext') {
                $tag['c'] = [$end, $n];
                $tags[] = $tag;
                break;
            }
            $fe = $name === 'script' ? self::script_end($h, $end) : self::raw_end($h, $end, $name);
            if ($fe === false) {
                return null;
            }
            $tag['c'] = [$end, $fe ?? $n];
            $tags[] = $tag;
            if ($fe === null) {
                break;   // never closed: the rest of the file is content
            }
            $t = self::read_tag($h, $fe + 2);
            if ($t === null) {
                break;
            }
            $tags[] = ['n' => $t[0], 'i' => $fe, 'f' => $t[1], 'a' => $t[2], 'l' => $t[4], 'x' => true, 'p' => $tpl > 0, 'e' => false, 'r' => $tpl === 0];
            $i = $t[1];
        }
        return ['tags' => $tags, 'hidden' => $hidden];
    }

    /** One tag from its name ($p): [name, end, attributes, self-closing, occurrences], or null (end of file inside it). */
    private static function read_tag($h, $p) {
        $n = strlen($h);
        $ws = "\t\n\f\r ";
        $k = strcspn($h, $ws . '/>', $p);
        $name = strtolower(substr($h, $p, $k));
        $j = $p + $k;
        $at = [];
        $list = [];
        while (true) {
            $s = $j < $n ? strspn($h, $ws . '/', $j) : 0;
            $j += $s;
            if ($j >= $n) {
                return null;
            }
            if ($h[$j] === '>') {
                return [$name, $j + 1, $at, $s > 0 && $h[$j - 1] === '/', $list];
            }
            if (count($list) >= 256) {
                throw new \OverflowException();
            }
            $a = $j;
            $j += 1 + ($j + 1 < $n ? strcspn($h, $ws . '/>=', $j + 1) : 0);
            $an = strtolower(substr($h, $a, $j - $a));
            $j += $j < $n ? strspn($h, $ws, $j) : 0;
            $v = ['', -1, '', ''];
            if (($h[$j] ?? '') === '=') {
                $j++;
                $j += $j < $n ? strspn($h, $ws, $j) : 0;
                $q = $h[$j] ?? '';
                if ($q === '') {
                    return null;
                }
                if ($q === '"' || $q === "'") {
                    $f = strpos($h, $q, $j + 1);
                    if ($f === false) {
                        return null;
                    }
                    $v = [substr($h, $j + 1, $f - $j - 1), $j + 1, $q];
                    $j = $f + 1;
                } elseif ($q !== '>') {
                    $l = strcspn($h, $ws . '>', $j);
                    $v = [substr($h, $j, $l), $j, ''];
                    $j += $l;
                }
                $v[3] = html_entity_decode($v[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if (!isset($at[$an])) {
                $at[$an] = $v;
            }
            $list[] = [$an, $a, $j];
        }
    }

    /** Where the "</name" that closes raw text (style, textarea...) starts; null when it never closes. */
    private static function raw_end($h, $from, $name) {
        $l = strlen($name) + 2;
        while (($p = stripos($h, '</' . $name, $from)) !== false) {
            $c = $h[$p + $l] ?? '';
            if ($c === '') {
                return null;
            }
            if (strpos("\t\n\f\r />", $c) !== false) {
                return $p;
            }
            $from = $p + 1;
        }
        return null;
    }

    /**
     * Where the "</script" that closes the script starts, with the browser's states: after "<!--" (escaped), a
     * "<script" makes it double escaped and the next "</script" only goes back to escaped; "-->" goes back to normal.
     * null: never closes; false: regular expression error (page not read).
     */
    private static function script_end($h, $from) {
        $e = 0;   // 0 normal, 1 escaped, 2 double escaped
        while (true) {
            $r = preg_match('#<!--|-->|<(/?)script(?=[\t\n\f\r />])#i', $h, $m, PREG_OFFSET_CAPTURE, $from);
            if ($r === false) {
                return false;
            }
            if ($r === 0) {
                return null;
            }
            [$s, $p] = $m[0];
            if ($s === '<!--') {
                if ($e === 0) {
                    $e = 1;
                }
                $from = $p + 2;   // its "--" also closes ("<!-->")
                continue;
            }
            if ($s === '-->') {
                $e = 0;
                $from = $p + 3;
                continue;
            }
            if (($m[1][0] ?? '') === '/') {
                if ($e !== 2) {
                    return $p;
                }
                $e = 1;
            } elseif ($e === 1) {
                $e = 2;
            }
            $from = $p + 2;
        }
    }

    /** Index of the real <head> start tag and offset of the real "</head>": [index, offset], or null. */
    private static function head_range($d) {
        if (!is_array($d)) {
            return null;
        }
        $start = null;
        foreach ($d['tags'] as $k => $t) {
            if (!$t['r'] || $t['n'] !== 'head') {
                continue;
            }
            if (!$t['x'] && $start === null) {
                $start = $k;
            } elseif ($t['x'] && $start !== null) {
                return [$start, $t['i']];
            }
        }
        return null;
    }

    /** Offset of the first real "</body>", or null. */
    private static function body_end($d) {
        foreach ($d['tags'] as $t) {
            if ($t['n'] === 'body' && $t['x'] && $t['r']) {
                return $t['i'];
            }
        }
        return null;
    }

    /** Real <link> elements between the <head> start and end tags. */
    private static function head_links(array $d, array $c) {
        $out = [];
        for ($k = $c[0] + 1, $q = count($d['tags']); $k < $q && $d['tags'][$k]['i'] < $c[1]; $k++) {
            $t = $d['tags'][$k];
            if ($t['r'] && !$t['x'] && $t['n'] === 'link') {
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function has_token($value, $token) {
        return in_array(strtolower($token), preg_split('#[\t\n\f\r ]+#', strtolower(trim((string) $value))) ?: [], true);
    }

    /** A real font preload (<link rel=preload as=font>). */
    private static function is_font_preload(array $t) {
        return $t['r'] && !$t['x'] && $t['n'] === 'link' && self::has_token($t['a']['rel'][3] ?? '', 'preload')
            && strtolower(trim($t['a']['as'][3] ?? '')) === 'font';
    }

    /**
     * Applies [offset, length, replacement] edits from the end to the start (earlier offsets stay valid); at the same
     * offset, the removal before the insertion.
     */
    private static function apply_edits($html, array $edits) {
        usort($edits, static fn($a, $b) => ($b[0] <=> $a[0]) ?: ($b[1] <=> $a[1]));
        foreach ($edits as [$p, $l, $s]) {
            $html = substr_replace($html, $s, $p, $l);
        }
        return $html;
    }

    /**
     * Delays the real scripts until the first interaction. type, src and data-openspeed-nodelay come from the reader
     * (any quoting; "type=" or "src=" inside another attribute does not count) and the tag is rewritten by their
     * offsets; only the start tag changes. A <script> inside <template> is left alone (the page does not see it; it
     * runs when cloned). HTML that cannot be read: nothing is delayed.
     */
    private static function delay_scripts($html) {
        $d = self::read_html($html);
        if ($d === null) {
            return $html;
        }
        $exclusions = self::list_option('delay_exclusions');
        $menu = false; $header = false; $head = null; $widgets = [];
        $n = 0;
        $edits = [];
        $tags = $d['tags'];
        foreach ($tags as $k => $t) {
            if ($t['n'] === 'head' && $t['r'] && $t['x']) { $head = $t['i']; }
            if ($t['n'] === 'header' && $t['r']) { $header = !$t['x']; }
            if ($header && $head !== null && $t['n'] === 'div' && $t['r'] && !$t['x']
                && ($t['a']['data-widget_type'][3] ?? '') === 'nav-menu.default') { $widgets[] = $k; }
            if ($t['n'] !== 'script' || $t['x'] || !$t['r'] || !isset($t['c'])) {
                continue;
            }
            $closing = $tags[$k + 1] ?? null;
            if (!$closing || !$closing['x'] || $closing['n'] !== 'script' || $closing['i'] !== $t['c'][1]) {
                continue;   // no </script>
            }
            $at = $t['a'];
            $attrs = substr($html, $t['i'] + 7, $t['f'] - 1 - ($t['i'] + 7));
            $body = substr($html, $t['c'][0], $t['c'][1] - $t['c'][0]);
            $type = strtolower(trim($at['type'][3] ?? ''));
            // Dynamically inserted inline modules emit no load event. Keeping only the module native would run
            // it before delayed dependencies, so leave script scheduling to the browser for this page.
            if ($type === 'module' && !isset($at['src']) && trim($body) !== '') {
                return $html;
            }
            if (($type !== '' && !in_array($type, ['text/javascript', 'module', 'application/javascript'], true)) || isset($at['data-openspeed-nodelay'])) {
                continue;
            }
            $src = (string) ($at['src'][0] ?? '');
            if (self::excluded($src !== '' ? $src : $body, $exclusions) || ($src === '' && self::excluded($attrs, $exclusions))) {
                continue;
            }
            if ($src === '' && trim($body) === '') {
                continue;
            }
            // Every type goes; every src becomes data-openspeed-src (a second src would start to count).
            $tag = substr($html, $t['i'], $t['f'] - $t['i']);
            foreach (array_reverse($t['l']) as [$name, $start, $stop]) {
                $start -= $t['i'];
                $stop -= $t['i'];
                if ($name === 'type') {
                    $tag = substr($tag, 0, $start) . substr($tag, $stop);
                } elseif ($name === 'src' && $src !== '') {
                    $tag = substr($tag, 0, $start) . 'data-openspeed-src' . substr($tag, $start + 3);
                }
            }
            $extra = ' type="text/openspeed-delayed"' . ($type === 'module' ? ' data-openspeed-type="module"' : '');
            if (($at['id'][3] ?? '') === 'pro-elements-handlers-js'
                || strpos($src, '/elementor-pro/assets/js/elements-handlers') !== false) { $menu = true; }
            $n++;
            $edits[] = [$t['i'], $t['f'] - $t['i'], '<script' . $extra . substr($tag, 7)];
        }
        if ($menu && $widgets) {
            $edits = array_merge($edits, self::elementor_menu($html, $tags, $widgets, $head));
        }
        if ($n > 0) {   // the loader before the real </body> (without one, at the end)
            $edits[] = [self::body_end($d) ?? strlen($html), 0, self::loader_js()];
        }
        if (!$edits) { return $html; }
        // Build once from disjoint ranges. A conflicting edit leaves the original page intact.
        usort($edits, static fn($a, $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $out = '';
        $pos = 0;
        foreach ($edits as [$start, $length, $replacement]) {
            if ($start < $pos) { return $html; }
            $out .= substr($html, $pos, $start - $pos) . $replacement;
            $pos = $start + $length;
        }
        return $out . substr($html, $pos);
    }

    // Only the horizontal, stretched Elementor Pro header with its delayed widget script.
    // Keep the original links. Native disclosure is also the fallback if scripting is unavailable.
    private static function elementor_menu($html, $tags, $widgets, $head) {
        $edits = [];
        $has = static function ($tag, $class) {
            return strpos(' ' . ($tag['a']['class'][3] ?? '') . ' ', ' ' . $class . ' ') !== false;
        };
        foreach ($widgets as $i) {
            $t = $tags[$i];
            if (!$has($t, 'elementor-widget-nav-menu') || !$has($t, 'elementor-nav-menu--toggle')
                || !$has($t, 'elementor-nav-menu--stretch') || !$has($tags[$i + 1] ?? [], 'elementor-nav-menu--main')
                || !$has($tags[$i + 1] ?? [], 'elementor-nav-menu--layout-horizontal')) { continue; }
            $j = $i + 1;
            if ($tags[$j]['n'] !== 'nav' || $tags[$j]['x']) { continue; }
            while (isset($tags[++$j]) && $tags[$j]['n'] !== 'nav') {
                if (in_array($tags[$j]['n'], ['script', 'template', 'div', 'header'], true)) { continue 2; }
            }
            if (empty($tags[$j]['x'])) { continue; }
            $b = $tags[++$j] ?? null;
            if (!$b || !$b['r'] || $b['x'] || $b['n'] !== 'div' || ($b['a']['class'][3] ?? '') !== 'elementor-menu-toggle'
                || ($b['a']['role'][3] ?? '') !== 'button' || ($b['a']['tabindex'][3] ?? '') !== '0'
                || ($b['a']['aria-expanded'][3] ?? '') !== 'false' || empty($b['a']['aria-label'][3])
                || count($b['l']) !== 5) { continue; }
            while (isset($tags[++$j]) && $tags[$j]['n'] !== 'div') {
                if (!in_array($tags[$j]['n'], ['svg','path','g','i','span'], true)) { continue 2; }
            }
            $end = $tags[$j] ?? null;
            $nav = $tags[++$j] ?? null;
            if (!$end || !$end['x'] || !$end['r'] || !$nav || !$nav['r'] || $nav['x'] || $nav['n'] !== 'nav'
                || !$has($nav, 'elementor-nav-menu--dropdown') || !$has($nav, 'elementor-nav-menu__container')
                || ($nav['a']['aria-hidden'][3] ?? '') !== 'true' || count($nav['l']) !== 2
                || ($tags[$j + 1]['n'] ?? '') !== 'ul' || !$has($tags[$j + 1], 'elementor-nav-menu')) { continue; }
            // Removing tabindex=-1 makes every link reachable without the widget's JS, including nested links.
            $links = [];
            while (isset($tags[++$j]) && $tags[$j]['n'] !== 'nav') {
                $item = $tags[$j];
                if (!in_array($item['n'], ['ul','li','a','span','i','svg','path','g'], true)) { continue 2; }
                if ($item['n'] === 'a' && !$item['x'] && $item['r']) {
                    if (($item['a']['tabindex'][3] ?? '') !== '-1' || !isset($item['a']['href'])) { continue 2; }
                    foreach ($item['l'] as [$name, $start, $stop]) {
                        if ($name === 'tabindex') { $links[] = [$start, $stop]; }
                    }
                }
            }
            $last = $tags[$j] ?? null;
            if (!$links || !$last || !$last['x'] || !$last['r'] || ($tags[$j - 1]['n'] ?? '') !== 'ul'
                || !$tags[$j - 1]['x'] || ($tags[$j + 1]['n'] ?? '') !== 'div' || !$tags[$j + 1]['x']) { continue; }
            $label = htmlspecialchars($b['a']['aria-label'][3], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $menu = '<details data-osp-menu><summary class="elementor-menu-toggle" aria-label="' . $label . '">'
                . substr($html, $b['f'], $end['i'] - $b['f']) . '</summary>'
                . '<nav class="elementor-nav-menu--dropdown elementor-nav-menu__container" data-osp-dropdown>';
            $pos = $nav['f'];
            foreach ($links as [$start, $stop]) {
                $menu .= substr($html, $pos, $start - $pos);
                $pos = $stop;
            }
            $menu .= substr($html, $pos, $last['f'] - $pos) . '</details>';
            if (!$edits) { $edits[] = [$head, 0, self::elementor_menu_css()]; }
            $edits[] = [$b['i'], $last['f'] - $b['i'], $menu . self::elementor_menu_js()];
        }
        return $edits;
    }

    private static function elementor_menu_css() {
        return <<<'CSS'
<style data-osp-nav>
details[data-osp-menu]{margin:0;padding:0;border:0}
details[data-osp-menu]>nav.elementor-nav-menu__container.elementor-nav-menu--dropdown{transition:none}
details[data-osp-menu]>summary{list-style:none}
details[data-osp-menu]>summary.elementor-menu-toggle{color:ButtonText;background:ButtonFace}
details[data-osp-menu]>summary.elementor-menu-toggle svg{fill:currentColor}
details[data-osp-menu]>summary::-webkit-details-marker{display:none}
details[data-osp-menu][open]>summary .elementor-menu-toggle__icon--open{display:none}
details[data-osp-menu][open]>summary .elementor-menu-toggle__icon--close{display:block}
.elementor-nav-menu--toggle details[data-osp-menu][open]>summary.elementor-menu-toggle+nav.elementor-nav-menu--dropdown.elementor-nav-menu__container{position:fixed;left:0;right:0;top:min(20vh,110px);width:100%;max-height:calc(95vh - min(20vh,110px));transform:none;overflow:auto}
details[data-osp-menu][open]>nav .sub-menu,
nav[data-osp-wait] .sub-menu[data-osp-expanded]{display:block!important;position:static;width:100%}
nav[data-osp-wait] .sub-menu:not([data-osp-expanded]){display:none!important}
.elementor-active+nav[data-osp-wait]{transition:none}
nav[data-osp-dropdown] .sub-arrow svg,nav[data-osp-dropdown] .sub-arrow svg *{pointer-events:none}
header .elementor-widget-nav-menu .elementor-nav-menu--main:has(~ [data-osp-menu],~ [data-osp-dropdown])>ul.elementor-nav-menu:not([data-smartmenus-id]) li:is(:hover,:focus-within)>ul.sub-menu{display:block;position:absolute;top:100%;left:0;z-index:10000}
header .elementor-widget-nav-menu .elementor-nav-menu--main:has(~ [data-osp-menu],~ [data-osp-dropdown])>ul.elementor-nav-menu:not([data-smartmenus-id]) ul li:is(:hover,:focus-within)>ul.sub-menu{top:0;left:100%}
</style>
CSS;
    }

    private static function elementor_menu_js() {
        return <<<'JS'
<script data-openspeed-nodelay>
(function(){
    const box = document.currentScript.previousElementSibling;
    if (!box || !box.matches('details[data-osp-menu]')) return;
    const summary = box.firstElementChild, nav = box.lastElementChild, list = nav.firstElementChild;
    const button = document.createElement('div');
    button.className = summary.className;
    button.setAttribute('role','button');
    button.setAttribute('aria-label',summary.getAttribute('aria-label'));
    button.tabIndex = 0;
    const ready = () => list.hasAttribute('data-smartmenus-id');
    const opened = () => button.classList.contains('elementor-active');
    const branches = Array.from(list.querySelectorAll('ul.sub-menu'));
    const parent = ul => ul.previousElementSibling;
    if (branches.some(ul=>!parent(ul) || !parent(ul).matches('a'))) return;
    function fold(ul, show) {
        ul.toggleAttribute('data-osp-expanded', show);
        ul.setAttribute('aria-hidden', String(!show));
        parent(ul).setAttribute('aria-expanded', String(show));
    }
    function fit() {
        if (!opened() || ready()) return;
        const rect = button.getBoundingClientRect();
        const container = nav.offsetParent;
        if (!container) return;
        const bounds = container.getBoundingClientRect();
        const width = document.documentElement.clientWidth;
        if (getComputedStyle(nav).direction==='rtl') nav.style.right = (bounds.right-width)+'px';
        else nav.style.left = -bounds.left+'px';
        nav.style.width = width+'px';
        nav.style.top = (rect.bottom-bounds.top)+'px';
        nav.style.setProperty('--menu-height', Math.max(100,window.innerHeight-rect.bottom-10)+'px');
    }
    function setOpen(show) {
        button.classList.toggle('elementor-active',show);
        button.setAttribute('aria-expanded',String(show));
        nav.setAttribute('aria-hidden',String(!show));
        if (show) fit();
        else if (!ready()) branches.forEach(ul=>fold(ul,false));
    }
    function toggle(event) {
        if (ready()) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        setOpen(!opened());
    }
    function branch(event) {
        if (ready()) return;
        const a = event.target.closest('a');
        if (!a || !nav.contains(a)) return;
        const ul = a.nextElementSibling;
        if (branches.includes(ul)) {
            const show = !ul.hasAttribute('data-osp-expanded');
            if (!show && !event.target.closest('.sub-arrow')) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            branches.forEach(b=>{if (!b.contains(a)) fold(b,false);});
            fold(ul,show);
        } else setOpen(false);
    }
    function close() {
        if (!opened()) return;
        setOpen(false);
    }
    function key(event) {
        if (event.key==='Escape' && opened()) {
            event.preventDefault();
            close();
            button.focus();
        }
    }
    function release() {
        if (!ready()) return;
        observer.disconnect();
        button.removeEventListener('click',toggle,true);
        nav.removeEventListener('click',branch,true);
        const scroll = nav.scrollTop;
        nav.removeAttribute('data-osp-wait');
        const main = button.previousElementSibling && button.previousElementSibling.firstElementChild;
        const jq = window.jQuery;
        if (main && main.hasAttribute('data-smartmenus-id') && jq && jq.fn.smartmenus) {
            const activeItems = main.querySelectorAll('li:focus-within>a.has-submenu,li:hover>a.has-submenu');
            activeItems.forEach(a => {
                jq(main).smartmenus('itemActivate', jq(a));
                jq(a.nextElementSibling).stop(true,true);
            });
            if (activeItems.length) main.addEventListener('mouseleave',()=>{
                if (!main.contains(document.activeElement)) jq(main).smartmenus('menuHideAll');
            },{once:true});
        }
        const active = branches.filter(ul=>ul.hasAttribute('data-osp-expanded'));
        active.forEach(ul=>ul.removeAttribute('data-osp-expanded'));
        if (opened() && jq && jq.fn.smartmenus) {
            active.forEach(ul=>{
                jq(list).smartmenus('itemActivate',jq(parent(ul)));
                jq(ul).stop(true,true);
            });
            nav.scrollTop = scroll;
        }
    }
    function syncFocus() {
        const hidden = nav.getAttribute('aria-hidden')==='true';
        nav.toggleAttribute('inert',hidden);
        if (hidden) nav.style.removeProperty('--menu-height');
    }
    new MutationObserver(syncFocus).observe(nav,{attributes:true,attributeFilter:['aria-hidden']});
    const observer = new MutationObserver(release);
    observer.observe(list,{attributes:true,attributeFilter:['data-smartmenus-id']});
    button.addEventListener('click',toggle,true);
    button.addEventListener('keydown',e=>{if (e.key===' ') e.preventDefault();});
    button.addEventListener('keyup',e=>{
        if (!ready() && (e.key==='Enter' || e.key===' ')) toggle(e);
    },true);
    nav.addEventListener('click',branch,true);
    document.addEventListener('keydown',key);
    const outside = target => !button.contains(target) && !nav.contains(target);
    document.addEventListener('click',e=>{if (outside(e.target)) close();});
    // WebKit may omit click on non-interactive content. Ignore scrolling and multi-touch.
    let tap;
    document.addEventListener('pointerdown',e=>{
        tap = e.isPrimary && e.pointerType==='touch' && opened() && outside(e.target)
            ? {id:e.pointerId,x:e.clientX,y:e.clientY} : null;
    },true);
    document.addEventListener('pointercancel',()=>{tap=null;},true);
    document.addEventListener('pointerup',e=>{
        const start = tap;
        tap = null;
        if (start && start.id===e.pointerId && outside(e.target)
            && Math.hypot(e.clientX-start.x,e.clientY-start.y)<=10) close();
    },true);
    window.addEventListener('resize',()=>{
        if (!opened()) return;
        if (!button.getClientRects().length) close();
        else fit();
    });
    list.querySelectorAll('a[href]').forEach(a=>{a.tabIndex=0;});
    const initial = box.open;
    const focused = document.activeElement===summary;
    while (summary.firstChild) button.appendChild(summary.firstChild);
    nav.setAttribute('data-osp-wait','');
    box.replaceWith(button,nav);
    setOpen(initial);
    syncFocus();
    if (focused) button.focus();
})();
</script>
JS;
    }

    /**
     * Runs the delayed scripts, in document order, on the first interaction. Downloads in parallel (link preload),
     * executes in sequence (chained onload, 8 s timeout per script), replays DOMContentLoaded/load and jQuery ready
     * for code that registered them, and runs tag managers (GTM/gtag) last.
     */
    private static function loader_js() {
        return '<script data-openspeed-nodelay>(function(){var E=["keydown","mousedown","mousemove","touchmove","touchstart","touchend","wheel"],f=!1;function g(){if(f)return;f=!0;E.forEach(function(e){removeEventListener(e,g,{passive:!0})});var q0=[].slice.call(document.querySelectorAll("script[type=\\"text/openspeed-delayed\\"]")),tm=function(s){return /googletagmanager|gtm\\.start|gtag\\(/.test((s.getAttribute("data-openspeed-src")||"")+s.text)},q=q0.filter(function(s){return !tm(s)}).concat(q0.filter(tm)),d=[],l=[],dA=document.addEventListener,wA=window.addEventListener;q.forEach(function(s){var u=s.getAttribute("data-openspeed-src");if(!u||s.getAttribute("data-openspeed-type")==="module")return;var p=document.createElement("link");p.rel="preload";p.as="script";p.href=u;var co=s.getAttribute("crossorigin");if(co!==null)p.setAttribute("crossorigin",co);var ig=s.getAttribute("integrity");if(ig)p.integrity=ig;document.head.appendChild(p)});document.addEventListener=function(t,h,o){if(t==="DOMContentLoaded"||t==="readystatechange"){d.push([this,t,h]);return}return dA.call(this,t,h,o)};window.addEventListener=function(t,h,o){if(t==="load"){l.push([this,t,h]);return}if(t==="DOMContentLoaded"){d.push([this,t,h]);return}return wA.call(this,t,h,o)};var J=window.jQuery,rq=[],oR=J&&J.fn&&J.fn.ready;if(oR){J.fn.ready=function(h){rq.push(h);return this}}function c(x){try{var h=x[2];(typeof h==="function"?h:h.handleEvent.bind(h)).call(x[0],new Event(x[1]))}catch(e){console.error(e)}}(function n(){var s=q.shift();if(s&&s.hasAttribute("nomodule")&&"noModule"in HTMLScriptElement.prototype){s.parentNode.removeChild(s);return n()}if(!s){document.addEventListener=dA;window.addEventListener=wA;if(oR){J.fn.ready=oR;rq.forEach(function(h){try{h.call(document,J)}catch(e){console.error(e)}})}d.forEach(c);l.forEach(c);return}var k=document.createElement("script");for(var i=0;i<s.attributes.length;i++){var a=s.attributes[i];if(a.name==="type"||a.name==="data-openspeed-src"||a.name==="data-openspeed-type")continue;k.setAttribute(a.name,a.value)}var ty=s.getAttribute("data-openspeed-type");if(ty)k.type=ty;var u=s.getAttribute("data-openspeed-src");if(u){var ok=!1,t,end=function(){if(ok)return;ok=!0;clearTimeout(t);n()};k.async=!0;k.addEventListener("load",end);k.addEventListener("error",end);t=setTimeout(function(){console.warn("wp-openspeed: slow script, moving on: "+u);end()},8000);k.src=u;s.parentNode.replaceChild(k,s)}else{k.text=s.text;s.parentNode.replaceChild(k,s);n()}})()}E.forEach(function(e){addEventListener(e,g,{passive:!0})})})();</script>';
    }

    /**
     * Preloads the main image (LCP): the first <picture> whose <img> is eager or fetchpriority="high". One preload per
     * <source> with its media query, and a negated media query for the <img>, so a phone downloads only its version.
     */
    private static function preload_lcp($html) {
        // The real <picture>, <img>, <source> and </head> (1.3.0): a "<picture>" in a comment or a script string is not
        // preloaded, and the preload goes before the real </head>.
        $d = self::read_html($html);
        $hr = self::head_range($d);
        if ($hr === null) {
            return $html;
        }
        $tags = $d['tags'];
        $n = count($tags);
        for ($k = 0; $k < $n && !($tags[$k]['n'] === 'picture' && !$tags[$k]['x'] && $tags[$k]['r']); $k++) {
            continue;
        }
        if ($k >= $n) {
            return $html;
        }
        $inside = [];   // real tags up to </picture> (or the end)
        for ($k++; $k < $n && !($tags[$k]['n'] === 'picture' && $tags[$k]['x']); $k++) {
            if ($tags[$k]['r'] && !$tags[$k]['x']) {
                $inside[] = $tags[$k];
            }
        }
        $img = null;
        foreach ($inside as $t) {
            if ($t['n'] === 'img' && (strtolower($t['a']['fetchpriority'][3] ?? '') === 'high' || strtolower($t['a']['loading'][3] ?? '') === 'eager')) {
                $img = $t;
                break;
            }
        }
        if ($img === null) {
            return $html;
        }
        // Only one simple media condition has a safe complement. Overlapping sources need native selection.
        $source = null;
        foreach ($inside as $s) {
            if ($s['n'] !== 'source') {
                continue;
            }
            if ($source !== null || $s['i'] > $img['i'] || empty($s['a']['srcset'][3])
                || !preg_match('/^\s*\([^(),]+\)\s*$/D', $s['a']['media'][3] ?? '')) {
                return $html;
            }
            $source = $s;
        }
        if (isset($img['a']['crossorigin']) || isset($img['a']['referrerpolicy'])) {
            return $html;
        }
        $links = '';
        $media = trim($source['a']['media'][3] ?? '');
        foreach ($source ? [$source, $img] : [$img] as $t) {
            $set = trim($t['a']['srcset'][3] ?? '');
            $sizes = trim($t['a']['sizes'][3] ?? '');
            $href = trim($t['a']['src'][3] ?? '');
            $type = $t['n'] === 'source' ? trim($t['a']['type'][3] ?? '') : '';
            if ($t['n'] === 'source' && preg_match('/^([^\s,]+)(?:\s+1x)?$/D', $set, $match)) {
                $href = $match[1];
                $set = '';
            }
            if (($href === '' && $set === '') || preg_match('/^auto\b/i', $sizes)) {
                return $html;
            }
            $links .= '<link rel="preload" as="image"'
                . ($href !== '' ? ' href="' . esc_attr($href) . '"' : '')
                . ($set !== '' ? ' imagesrcset="' . esc_attr($set) . '"' : '')
                . ($set !== '' && $sizes !== '' ? ' imagesizes="' . esc_attr($sizes) . '"' : '')
                . ($type !== '' ? ' type="' . esc_attr($type) . '"' : '')
                . ($media !== '' ? ' media="' . esc_attr($media) . '"' : '')
                . ' fetchpriority="high">';
            $media = 'not all and ' . $media;
        }
        return substr_replace($html, $links, $hr[1], 0);
    }

    private static function lazy_and_lcp($html) {
        $o = self::options();
        if (!empty($o['preload_lcp'])) {
            $html = self::preload_lcp($html);
        }
        if (empty($o['lazyload']) || !is_string($html)) {
            return $html;
        }
        // The real <img>, <iframe>, blocks with a background and </body> (1.3.0): an "<img>" in a script string, a comment
        // or an attribute is neither changed nor counted. The decision rules are the same, on the text of the real tag.
        $d = self::read_html($html);
        if ($d === null) {
            return $html;
        }
        $exclusions = self::list_option('lazy_exclusions');
        $has_priority = false;
        foreach ($d['tags'] as $t) {
            if ($t['r'] && !$t['x'] && isset($t['a']['fetchpriority']) && strtolower($t['a']['fetchpriority'][3] ?? '') === 'high') {
                $has_priority = true;
                break;
            }
        }
        $edits = [];
        $i = 0;
        $b = 0;
        foreach ($d['tags'] as $t) {
            if (!$t['r'] || $t['x']) { continue; }
            if ($t['n'] === 'img' || $t['n'] === 'iframe') {
                $tag = substr($html, $t['i'], $t['f'] - $t['i']);
            }
            if ($t['n'] === 'img') {
                // The first image gets fetchpriority="high" (unless the page already marks one); the first two are never lazy.
                $i++;
                if ($i === 1 && !$has_priority && !isset($t['a']['fetchpriority'])) {
                    $new = preg_replace('#\sloading\s*=\s*["\']?lazy["\']?#i', '', '<img fetchpriority="high"' . substr($tag, 4));
                    $edits[] = [$t['i'], $t['f'] - $t['i'], $new];
                    continue;
                }
                if ($i <= 2 || isset($t['a']['loading']) || self::excluded($tag, $exclusions)) {
                    continue;
                }
                $edits[] = [$t['i'] + 4, 0, ' loading="lazy"' . (isset($t['a']['decoding']) ? '' : ' decoding="async"')];
            } elseif ($t['n'] === 'iframe') {
                // Iframes (videos, maps). A hidden iframe (display:none) is left alone: lazy would never load it.
                if (isset($t['a']['loading']) || self::excluded($tag, $exclusions) || preg_match('#display\s*:\s*none#i', $t['a']['style'][3] ?? '')) {
                    continue;
                }
                $edits[] = [$t['i'] + 7, 0, ' loading="lazy"'];
            } elseif (isset($t['a']['style']) && ($m = self::inline_background($t)) !== null) {
                // Inline backgrounds (style="background-image:url(...)"), as page builders print them. The first two stay
                // (with measured backgrounds, the ones off the first screen go later, in the critical CSS step).
                $b++;
                if ($b <= 2 || !self::can_defer_background($html, $t, $m) || ($e = self::background_edit($html, $t, $m)) === null) {
                    continue;
                }
                $edits[] = $e;
            }
        }
        $end = self::body_end($d);
        if ($b > 2 && array_filter($edits, static fn($e) => strpos($e[2], 'data-openspeed-bg=') !== false)) {
            if ($end === null) {
                return $html;
            }
            $edits[] = [$end, 0, self::background_loader()];
        }
        return self::apply_edits($html, $edits);
    }

    /** Inline background of a real tag (div, section, a, span, figure; style in double quotes): the match [, before, url, after] or null. */
    private static function inline_background(array $t) {
        // Read the decoded attribute once. Leave ambiguous CSS, escapes and layered backgrounds untouched.
        $style = $t['a']['style'][3] ?? '';
        if (!in_array($t['n'], ['div', 'section', 'a', 'span', 'figure'], true) || ($t['a']['style'][2] ?? '') !== '"'
            || strpos($style, '\\') !== false || preg_match('/&(?:#\w+|[a-z]\w*);/i', $style)
            || !preg_match('#^((?:.*?;)?\s*)background-image\s*:\s*url\(\s*([\'"]?)([^\'"()\x00-\x1f]+?)\2\s*\)\s*(?:;|$)(.*)$#isD', $style, $m)
            || ($m[2] === '' && preg_match('/\s/', $m[3]))) {
            return null;
        }
        return [$m[0], $m[1], $m[3], $m[4]];
    }

    /** Can the background wait? Lazy load exclusions, already deferred, another url() in the style, !important. */
    private static function can_defer_background($html, array $t, array $m) {
        return !(self::excluded(substr($html, $t['i'], $t['f'] - $t['i']), self::list_option('lazy_exclusions')) || isset($t['a']['data-openspeed-bg'])
            || stripos($m[1] . $m[3], 'url(') !== false || preg_match('#^\s*(?:!\s*important|,)#i', $m[3]));
    }

    /** Replaces the style holding the background with data-openspeed-bg (+ the rest of the style): an edit or null. */
    private static function background_edit($html, array $t, array $m) {
        $rest = trim($m[1] . $m[3]);
        foreach ($t['l'] as [$name, $start, $stop]) {
            if ($name !== 'style') {
                continue;
            }
            if ($start > $t['i'] && strpos("\t\n\f\r ", $html[$start - 1]) !== false) {
                $start--;
            }
            return [$start, $stop - $start, ' data-openspeed-bg="' . esc_attr($m[2]) . '"' . ($rest !== '' ? ' style="' . esc_attr($rest) . '"' : '')];
        }
        return null;
    }

    /** Loader of the deferred backgrounds: sets each one when it comes near the screen. */
    private static function background_loader() {
        return '<script data-openspeed-nodelay>(function(){var e=[].slice.call(document.querySelectorAll("[data-openspeed-bg]"));'
            . 'function s(x){x.style.backgroundImage="url(\""+x.getAttribute("data-openspeed-bg")+"\")";x.removeAttribute("data-openspeed-bg")}'
            . 'if(!("IntersectionObserver" in window)){e.forEach(s);return}'
            . 'var o=new IntersectionObserver(function(v){v.forEach(function(i){if(i.isIntersecting){s(i.target);o.unobserve(i.target)}})},{rootMargin:"300px"});'
            . 'e.forEach(function(x){o.observe(x)})})();</script>';
    }

    /** Address of a background as the generator writes it (decoded path + query), or null (other site, relative, ".."). */
    private static function background_address($u) {
        $p = wp_parse_url(trim((string) $u));
        // "/./" goes away as in the browser; the query stays raw, as the generator records it.
        if (is_array($p) && isset($p['path'])) {
            $p['path'] = preg_replace('#(?<=/)\.(?:/|$)#', '', $p['path']);
        }
        if (!is_array($p) || empty($p['path']) || (isset($p['scheme']) && !in_array(strtolower($p['scheme']), ['http', 'https'], true))) {
            return null;
        }
        $rel = self::site_rel($p);
        return $rel === null ? null : self::site_base() . '/' . $rel . (isset($p['query']) && $p['query'] !== '' ? '?' . $p['query'] : '');
    }

    /**
     * Measured backgrounds: the generator writes down the inline backgrounds that show on the first screen (+400 px) of
     * the phone or the desktop ("backgrounds"); here, once the signature matches, every real inline background NOT on
     * that list becomes data-openspeed-bg (the first two included, which the fixed lazy load rule keeps). Same rules as
     * lazy loading (exclusions, !important, another url()); a background of another site or with a relative address
     * stays. The loader goes before the real </body> when the page does not have it yet; without a real </body>,
     * nothing changes.
     */
    private static function measured_backgrounds($html, array $top) {
        $d = self::read_html($html);
        if ($d === null) {
            return $html;
        }
        $top = array_flip(array_filter($top, 'is_string'));
        $edits = [];
        $has = false;
        foreach ($d['tags'] as $t) {
            if (!$t['r']) {
                continue;
            }
            if ($t['n'] === 'script' && !$t['x'] && isset($t['c']) && strpos(substr($html, $t['c'][0], $t['c'][1] - $t['c'][0]), 'querySelectorAll("[data-openspeed-bg]")') !== false) {
                $has = true;
            }
            if ($t['x'] || ($m = self::inline_background($t)) === null || !self::can_defer_background($html, $t, $m)) {
                continue;
            }
            $a = self::background_address($m[2]);
            if ($a === null || isset($top[$a]) || ($e = self::background_edit($html, $t, $m)) === null) {
                continue;
            }
            $edits[] = $e;
        }
        if (!$edits) {
            return $html;
        }
        if (!$has) {
            $end = self::body_end($d);
            if ($end === null) {
                return $html;
            }
            $edits[] = [$end, 0, self::background_loader()];
        }
        return self::apply_edits($html, $edits);
    }

    // ------------------------------------------------------------------ Minified copies
    // The copies are written OUTSIDE PHP-FPM by server/bin/wp-openspeed-minify, as its own user, in DATA_DIR (default
    // /var/lib/wp-openspeed): "public/" (served by nginx at /openspeed-min/) and "manifest/manifest.json". The web
    // server user cannot write anywhere in that chain. Here the manifest is only READ and the URL swapped in the HTML,
    // and only when the copy matches the original as it is now: size, date and ctime (which touch cannot forge), then
    // the content hash. Otherwise, the original. Each version has its hash in the file name; old ones stay 48 h.

    /** DATA_DIR as WordPress sees it (read only). Override with OPENSPEED_DATA_DIR in wp-config.php. */
    /**
     * Fills in the width/height that real <img> tags lack, read from the file on disk (getimagesize reads only the
     * header), so the browser reserves the box before the image arrives (CLS). Files of this site only (site_rel: same
     * host and port, no ".."), jpg/png/gif/webp/avif. With one of the two in the tag (a whole number), the other comes
     * from the file's ratio. Left alone: both present, a value that is not a whole number ("100%", "auto"), data:,
     * external or SVG sources, JavaScript lazy loading (data-src, data-srcset, data-lazy-src: src is a placeholder), an
     * <img> of a <picture> with <source media> (art direction: the ratio changes with the screen), no size in the tag
     * with a srcset wider than the src file, old lazy loading (data-original) and anything that is not a real element (script string, comment, attribute, <template>, svg).
     */
    private static function image_dimensions($html) {
        $d = self::read_html($html);
        if ($d === null) {
            return $html;
        }
        $edits = [];
        $picture = 0;
        $art = false;
        foreach ($d['tags'] as $t) {
            if (!$t['r']) {
                continue;
            }
            if ($t['n'] === 'picture') {
                $picture = $t['x'] ? max(0, $picture - 1) : $picture + 1;
                if ($picture === 0) {
                    $art = false;
                }
                continue;
            }
            if ($t['x']) {
                continue;
            }
            if ($t['n'] === 'source' && $picture > 0 && trim($t['a']['media'][3] ?? '') !== '') {
                $art = true;
                continue;
            }
            if ($t['n'] !== 'img' || ($picture > 0 && $art)) {
                continue;
            }
            $hasW = isset($t['a']['width']);
            $hasH = isset($t['a']['height']);
            if (($hasW && $hasH) || isset($t['a']['data-src']) || isset($t['a']['data-srcset']) || isset($t['a']['data-lazy-src']) || isset($t['a']['data-original'])) {
                continue;
            }
            $size = self::image_size($t['a']['src'][3] ?? '');
            if ($size === null) {
                continue;
            }
            [$w, $h] = $size;
            if ($hasW || $hasH) {
                $v = trim($t['a'][$hasW ? 'width' : 'height'][3]);
                if (!preg_match('#^[0-9]{1,5}$#', $v) || (int) $v < 1) {
                    continue;
                }
                $add = $hasW ? ' height="' . max(1, (int) round($v * $h / $w)) . '"' : ' width="' . max(1, (int) round($v * $w / $h)) . '"';
            } else {
                // A srcset wider than the src file (a smaller fallback src): its width would shrink the image in a
                // theme with only max-width: 100%. Left alone.
                if (preg_match_all('#(?:^|,)\s*\S+\s+([0-9]{1,6})w\s*(?=,|$)#', $t['a']['srcset'][3] ?? '', $mw) && max(array_map('intval', $mw[1])) > $w) {
                    continue;
                }
                $add = ' width="' . $w . '" height="' . $h . '"';
            }
            $edits[] = [$t['i'] + 4, 0, $add];
        }
        return $edits ? self::apply_edits($html, $edits) : $html;
    }

    /** [width, height] of an image of this site on disk, or null. Cached for the request. */
    private static function image_size($src) {
        static $memo = [];
        $src = trim((string) $src);
        if ($src === '' || strlen($src) > 2048) {
            return null;
        }
        if (array_key_exists($src, $memo)) {
            return $memo[$src];
        }
        $memo[$src] = null;
        $p = wp_parse_url($src);
        if (!is_array($p) || empty($p['path']) || (isset($p['scheme']) && !in_array(strtolower($p['scheme']), ['http', 'https'], true))) {
            return null;
        }
        $rel = self::site_rel($p);
        if ($rel === null || !preg_match('#\.(jpe?g|png|gif|webp|avif)$#i', $rel)) {
            return null;
        }
        $i = @getimagesize(ABSPATH . $rel); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing or broken file just leaves the tag alone
        if (!is_array($i) || (int) $i[0] < 1 || (int) $i[1] < 1) {
            return null;
        }
        // A JPEG rotated by EXIF (Orientation 5 to 8) shows on its side: width and height swapped.
        if ($i[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $e = @exif_read_data(ABSPATH . $rel, 'IFD0'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken EXIF just keeps the file size
            if (is_array($e) && in_array((int) ($e['Orientation'] ?? 1), [5, 6, 7, 8], true)) {
                return $memo[$src] = [(int) $i[1], (int) $i[0]];
            }
        }
        return $memo[$src] = [(int) $i[0], (int) $i[1]];
    }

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
            && ($v['after'] ?? 0) > 0 && @filesize(self::data_dir() . '/public/' . $file) === $v['after']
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

    /**
     * Swaps href/src of the real <link> and <script> of this site for the minified copy (1.3.0: through the reader; a
     * "<link href=...css>" written in a script string, a comment or an attribute is no longer rewritten). The content of
     * <template> (it becomes page when cloned) and of <noscript> (the page of visitors without JavaScript) is read as
     * HTML and swapped too. Left alone: tags with integrity (SRI hashes the original), type="module",
     * rel="modulepreload" and data-openspeed-nominify.
     */
    private static function swap_minified($html, array $o) {
        if (!self::min_files()) {
            return $html;
        }
        $d = self::read_html($html);
        if ($d === null) {
            return $html;
        }
        $css = !empty($o['minify_css']);
        $js = !empty($o['minify_js']);
        $tags = $d['tags'];
        foreach ($d['tags'] as $t) {   // <noscript> content: read on its own, offsets shifted to its start
            if ($t['n'] === 'noscript' && !$t['x'] && $t['r'] && isset($t['c'])) {
                $dn = self::read_html(substr($html, $t['c'][0], $t['c'][1] - $t['c'][0]));
                if ($dn === null) {
                    continue;
                }
                foreach ($dn['tags'] as $u) {
                    $u['i'] += $t['c'][0];
                    $u['f'] += $t['c'][0];
                    foreach ($u['a'] as $k => $v) {
                        if ($v[1] >= 0) {
                            $u['a'][$k][1] += $t['c'][0];
                        }
                    }
                    $tags[] = $u;
                }
            }
        }
        $edits = [];
        foreach ($tags as $t) {
            if ($t['x'] || $t['e'] || ($t['n'] !== 'link' && $t['n'] !== 'script')) {
                continue;
            }
            $at = $t['a'];
            if (isset($at['integrity']) || isset($at['data-openspeed-nominify'])
                || strtolower(trim($at['type'][0] ?? '')) === 'module'
                || preg_match('#(^|\s)modulepreload(\s|$)#i', $at['rel'][0] ?? '')) {
                continue;
            }
            $name = $t['n'] === 'link' ? 'href' : 'src';
            if (!isset($at[$name]) || $at[$name][2] === '' || $at[$name][1] < 0) {
                continue;   // quoted values only
            }
            [$url, $pos] = $at[$name];
            $path = (string) wp_parse_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5), PHP_URL_PATH);
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!(($ext === 'css' && $css) || ($ext === 'js' && $js))) {
                continue;
            }
            $newurl = self::minified_url($url);
            if ($newurl === null) {
                continue;
            }
            $edits[] = [$pos, strlen($url), esc_attr($newurl)];
            // The "never delay" list matches addresses (jquery.js, regexes...), and the copy's address differs
            // (/openspeed-min/.../file.<hash>.js). So it is decided HERE, on the original address, with the same rule
            // the delay would use; the result travels as data-openspeed-nodelay, which the delay respects.
            if ($name === 'src' && !isset($at['data-openspeed-nodelay']) && self::excluded($url, self::list_option('delay_exclusions'))) {
                $edits[] = [$t['i'] + 7, 0, ' data-openspeed-nodelay'];
            }
        }
        return self::apply_edits($html, $edits);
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

    // ------------------------------------------------------------------ Critical CSS
    // The critical CSS of each page is made OUTSIDE PHP-FPM by server/bin/wp-openspeed-critical (a throwaway container
    // with Chromium, its own uid) in DATA_DIR/critical/pages/<sha256(path)>.json. Here it is only READ and applied, and
    // only while the page now has the same signature as the page the generator measured (the same sheets with the
    // same content, the same scripts running before the interaction, the same HTML). Any difference: the page is served
    // as always, with its CSS blocking, and a new generation is requested.
    // The generator asks for the page with ?openspeed-nocritical=1: it comes without critical CSS and with a marker
    // (state, signature and sheets), so the rule of which sheets qualify lives only here.
    // 2 (1.3.0): sheets and signature through the HTML reader; the marker comes without the font preloads and with the
    // count of delayed scripts. Version 1 files no longer apply (the page is served without critical CSS and a new
    // generation is requested).
    const CRITICAL_VERSION = 2;
    const CRITICAL_PARAM = 'openspeed-nocritical';

    /** Path of the current request, without the query; null when it is not a plain path. */
    private static function current_path() {
        // Not sanitize_text_field(): it strips %XX sequences, and the path must match the sitemap byte for byte. The
        // value is only compared and hashed, never printed.
        $c = (string) wp_parse_url(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/')), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        return ($c === '' || $c[0] !== '/' || strpos($c, '..') !== false || strpos($c, "\0") !== false) ? null : $c;
    }

    /**
     * Sheets that may get critical CSS: real <link rel=stylesheet> elements of the <head>, of this site, with a quoted
     * href, without onload (those already load without blocking), not media=print, with a simple media query and
     * without data-openspeed-nocritical. Returns [[offset, length, decoded href, media, media attribute ranges in the
     * tag, id], ...], or null without a real <head>...</head> (or when the page cannot be read).
     */
    private static function critical_sheets($html) {
        $d = self::read_html($html);
        $hr = self::head_range($d);
        if ($hr === null) {
            return null;
        }
        $out = [];
        foreach (self::head_links($d, $hr) as $t) {
            $at = $t['a'];
            if (!self::has_token($at['rel'][3] ?? '', 'stylesheet') || isset($at['onload']) || isset($at['data-openspeed-nocritical'])
                || !isset($at['href']) || $at['href'][2] === '') {
                continue;
            }
            $media = strtolower(trim($at['media'][3] ?? 'all')) ?: 'all';
            if ($media === 'print' || !preg_match('#^[\w\s(),:./-]{1,200}$#', $media)) {
                continue;
            }
            $href = $at['href'][3];
            $p = wp_parse_url($href);
            if (!is_array($p) || empty($p['path']) || self::site_rel($p) === null) {
                continue;
            }
            $medias = array_map(static fn($x) => [$x[1] - $t['i'], $x[2] - $t['i']], array_values(array_filter($t['l'], static fn($x) => $x[0] === 'media')));
            $out[] = [$t['i'], $t['f'] - $t['i'], $href, $media, $medias, (string) ($at['id'][3] ?? '')];
        }
        return $out;
    }

    /**
     * Everything on the page that can change the first screen and lives in a file: every real stylesheet (<link
     * rel=stylesheet> and <link rel=preload as=style>, head or body, including the ones that load without blocking or
     * are marked data-openspeed-nocritical) and every script that runs before the interaction (not delayed: inline by
     * its content, external by the hash of its file). Returns [list, first problem or null].
     * Checkable = of this site, path ending in .css/.js, file on disk (the minified copy or the original), and a sheet
     * without @import (the imported file could change without this hash changing). A sheet or script that cannot be
     * checked (served by PHP, third party, no file) could change what the first screen shows and, with it, which rules
     * of the OTHER sheets are critical: the whole page gets no critical CSS. A <style> with @import, a type="module"
     * script (it imports other files) and a page the reader cannot read cannot be checked either. What not even the
     * HTML shows (CSS or files loaded by a script) is checked by the generator in the browser.
     */
    private static function page_files($html) {
        $d = self::read_html($html);
        if ($d === null) {
            return [[], 'page could not be read'];
        }
        $scripts = [];
        $links = [];
        $bad_import = null;
        $bad_script = null;
        $bad_link = null;
        foreach ($d['tags'] as $t) {
            if ($t['x'] || $t['p']) {
                continue;   // end tags; <template> content is not part of the page
            }
            $at = $t['a'];
            $body = isset($t['c']) ? substr($html, $t['c'][0], $t['c'][1] - $t['c'][0]) : null;
            if ($t['n'] === 'style') {
                if ($bad_import === null && ($body === null || stripos($body, '@import') !== false)) {
                    $bad_import = '<style> with @import';
                }
            } elseif ($t['n'] === 'script') {
                if ($t['e']) {   // svg script: runs; a file (href) cannot be checked
                    if (isset($at['href']) || isset($at['xlink:href']) || $body === null) {
                        $bad_script = $bad_script ?? 'svg script with a file or never closed';
                    } else {
                        $scripts[] = ['script', hash('sha256', $body)];
                    }
                    continue;
                }
                $type = strtolower(trim($at['type'][3] ?? ''));
                if ($type !== '' && !in_array($type, ['text/javascript', 'application/javascript', 'module'], true)) {
                    continue;   // delayed, JSON, templates
                }
                if ($type === 'module') {
                    $bad_script = $bad_script ?? 'script type=module (imports other files)';
                    continue;
                }
                if (isset($at['src'])) {
                    $src = (string) $at['src'][3];
                    $h = self::file_hash($src, 'js');
                    $scripts[] = ['script', $src, $h];
                    if (strlen($h) !== 64) {
                        $bad_script = $bad_script ?? 'script ' . $src . ' (' . $h . ')';
                    }
                } else {
                    $scripts[] = ['script', hash('sha256', (string) $body)];
                }
            } elseif ($t['n'] === 'link' && $t['r']) {
                $rel = $at['rel'][3] ?? '';
                if (!self::has_token($rel, 'stylesheet') && !(self::has_token($rel, 'preload') && strtolower(trim($at['as'][3] ?? '')) === 'style')) {
                    continue;
                }
                $href = (string) ($at['href'][3] ?? '');
                $h = self::file_hash($href);
                $links[] = [$href, $h];
                if (strlen($h) !== 64) {
                    $bad_link = $bad_link ?? $href . ' (' . $h . ')';
                }
            }
        }
        return [array_merge($scripts, $links), $bad_import ?? $bad_script ?? $bad_link];
    }

    /**
     * Signature: the critical CSS applies only to the SAME page the generator measured.
     *  - every sheet and script that runs before the interaction, by the sha256 of its CONTENT on disk (an edit that
     *    keeps the URL and the ?ver= still changes the signature);
     *  - the whole page: every tag with every attribute (style included) and the text, in order. Anything that could
     *    move what appears on the first screen (a taller block, a longer text) changes the signature. Left out: only
     *    the body of the real <script> tags (the delayed ones do not run before the interaction; the others carry
     *    nonces that change by themselves; their files are covered above) and the real comments, both found by the
     *    reader (a "<!--" in a script string or an attribute no longer hides anything). The generator's parameter is
     *    removed.
     */
    private static function critical_signature(array $sheets, array $files, $html) {
        $f = [array_map(static fn($x) => [$x[2], $x[3]], $sheets), $files];
        $d = self::read_html($html);
        if ($d === null) {
            return bin2hex(random_bytes(16));   // never matches
        }
        $cuts = $d['hidden'];
        foreach ($d['tags'] as $t) {
            if ($t['n'] === 'script' && !$t['e'] && isset($t['c'])) {
                $cuts[] = $t['c'];
            }
        }
        usort($cuts, static fn($a, $b) => $a[0] <=> $b[0]);
        $page = '';
        $from = 0;
        foreach ($cuts as [$a, $b]) {
            if ($a < $from) {
                continue;
            }
            $page .= substr($html, $from, $a - $from);
            $from = $b;
        }
        $page .= substr($html, $from);
        $p = self::CRITICAL_PARAM . '=1';
        $page = str_replace(['?' . $p, '&#038;' . $p, '&amp;' . $p, '&' . $p], '', $page);
        return substr(hash('sha256', wp_json_encode($f) . "\n" . $page), 0, 32);
    }

    /**
     * sha256 of the content of a sheet (or, with $ext = 'js', a script) of this site (the minified copy in
     * DATA_DIR/public or the original), or why it cannot be checked: "outside-site", "not-css"/"not-js" (the path does
     * not end in the extension: served by PHP, whose file is not the content), "missing" (no file on disk) or "import"
     * (CSS with @import).
     */
    private static function file_hash($href, $ext = 'css') {
        static $memo = [];
        $k = $ext . '|' . $href;
        if (isset($memo[$k])) {
            return $memo[$k];
        }
        $p = wp_parse_url($href);
        $rel = is_array($p) && !empty($p['path']) ? self::site_rel($p) : null;
        if ($rel === null) {
            return $memo[$k] = 'outside-site';
        }
        if (!preg_match('#\.' . $ext . '$#i', $rel)) {
            return $memo[$k] = 'not-' . $ext;
        }
        $min = ltrim(self::MIN_URL, '/');
        $file = strpos($rel, $min) === 0 ? self::data_dir() . '/public/' . substr($rel, strlen($min)) : ABSPATH . $rel;
        $c = @is_file($file) && @filesize($file) < 8388608 ? @file_get_contents($file) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local file
        if (!is_string($c)) {
            return $memo[$k] = 'missing';
        }
        if ($ext === 'css' && stripos($c, '@import') !== false) {
            return $memo[$k] = 'import';
        }
        return $memo[$k] = hash('sha256', $c);
    }

    private static function critical_file($path) {
        return self::data_dir() . '/critical/pages/' . substr(hash('sha256', $path), 0, 32) . '.json';
    }

    /** Fingerprint the code that runs after interaction. Unverifiable dependencies require the full CSS. */
    private static function used_scripts($html) {
        $hashes = [];
        $external = [];
        $urls = [];
        foreach (self::read_html($html)['tags'] as $t) {
            if ($t['n'] !== 'script' || $t['x'] || !$t['r'] || strtolower(trim($t['a']['type'][3] ?? '')) !== 'text/openspeed-delayed') {
                continue;
            }
            if (!isset($t['c']) || strtolower(trim($t['a']['data-openspeed-type'][3] ?? '')) === 'module') {
                return null;
            }
            $src = (string) ($t['a']['data-openspeed-src'][3] ?? '');
            if ($src === '') {
                $hashes[] = hash('sha256', substr($html, $t['c'][0], $t['c'][1] - $t['c'][0]));
            } else {
                $h = self::file_hash($src, 'js');
                if (strlen($h) !== 64) {
                    return null;
                }
                $hashes[] = $h;
                $external[] = $h;
                $urls[] = $src;
            }
        }
        return [$hashes, $urls, $external];
    }

    private static function critical($html, array $o) {
        // Root of the domain only, like the minified copies: the generator maps pages from the domain root.
        $path = self::site_base() === '' ? self::current_path() : null;
        $sheets = $path === null ? null : self::critical_sheets($html);
        if ($sheets === null) {
            // A page the reader cannot read (or without a real <head>...</head>) still answers the generator, with an
            // "unverifiable" marker at the end (without it the generator counted a failure and retried forever).
            if ($path !== null && isset($_GET[self::CRITICAL_PARAM])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only
                $mk = ['version' => self::CRITICAL_VERSION, 'state' => 'unverifiable', 'path' => $path, 'reason' => 'page could not be read'];
                return $html . '<!--openspeed-critical ' . base64_encode((string) wp_json_encode($mk, JSON_UNESCAPED_SLASHES)) . '-->';
            }
            return $html;
        }
        [$files, $bad] = self::page_files($html);
        $origins_only = empty($o['critical_css']) && empty($o['preload_fonts']) && (empty($o['measured_backgrounds']) || empty($o['lazyload']));
        $state = $origins_only && empty($o['preconnect']) ? 'off' : (self::excluded($path, self::list_option('critical_exclusions')) ? 'excluded'
            : ($bad !== null ? 'unverifiable' : 'on'));
        $sig = self::critical_signature($sheets, $files, $html);
        $measure_backgrounds = $state === 'on' && !empty($o['measured_backgrounds']) && !empty($o['lazyload']);
        $used = $state === 'on' && $sheets && !empty($o['used_css']) && !empty($o['critical_css']) ? self::used_scripts($html) : null;
        $base_signature = $sig;
        if ($used !== null) {
            $keep = array_values(array_slice(array_filter(self::list_option('used_css_keep'), static fn($x) => is_string($x) && $x !== '' && strlen($x) <= 100), 0, 50));
            $sig = substr(hash('sha256', 'used-js-v1|' . $sig . '|' . wp_json_encode([$used[0], $keep])), 0, 32);
        }
        if (isset($_GET[self::CRITICAL_PARAM])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only
            // For the generator (and for a manual check): the page without critical CSS and the marker. It reveals
            // nothing the page does not show (sheet and script addresses and a signature).
            $mk = ['version' => self::CRITICAL_VERSION, 'state' => $state, 'path' => $path, 'signature' => $sig,
                'sheets' => array_map(static fn($x) => ['href' => $x[2], 'media' => $x[3]], $sheets)];
            if ($measure_backgrounds) {
                $mk['measure_backgrounds'] = true;
            }
            if ($used !== null) {
                $mk['base_signature'] = $base_signature;
                $mk['used'] = true;
                $mk['used_scripts'] = $used[1];
                $mk['used_hashes'] = $used[2];
                $mk['keep'] = $keep;
            }
            // Preconnect: the generator records the third-party origins only when the option is on.
            if (!empty($o['preconnect'])) {
                $mk['preconnect'] = true;
                if ($origins_only) { $mk['origins_only'] = true; }
            }
            if ($bad !== null) {
                $mk['reason'] = 'file that cannot be checked: ' . substr($bad, 0, 200);
            }
            // The checked sheets and scripts: the generator refuses the page if the browser uses or loads any other.
            $mk['all'] = array_values(array_map(static fn($x) => $x[0], array_filter($files, static fn($x) => $x[0] !== 'script')));
            $mk['scripts'] = array_values(array_map(static fn($x) => $x[1], array_filter($files, static fn($x) => $x[0] === 'script' && count($x) === 3)));
            // How many real delayed scripts the page has (the generator checks that none ran during the measurement).
            $d = self::read_html($html);
            $mk['delayed'] = count(array_filter($d['tags'], static fn($t) => $t['n'] === 'script' && !$t['x'] && $t['r']
                && strtolower(trim($t['a']['type'][3] ?? '')) === 'text/openspeed-delayed'));
            $m = '<!--openspeed-critical ' . base64_encode((string) wp_json_encode($mk, JSON_UNESCAPED_SLASHES)) . '-->';
            // The marker goes before the real </head>. The copy the generator opens comes without the page's real font
            // preloads: a font counts as used by the page only when the browser downloaded it to draw the text.
            $edits = [[self::head_range($d)[1], 0, $m]];
            foreach ($d['tags'] as $t) {
                if (self::is_font_preload($t)) {
                    $edits[] = [$t['i'], $t['f'] - $t['i'], ''];
                }
            }
            return self::apply_edits($html, $edits);
        }
        if (!$measure_backgrounds && ($state !== 'on' || !$sheets) && (empty($o['preconnect']) || !in_array($state, ['on', 'unverifiable'], true))) {
            return $html;
        }
        $file = self::critical_file($path);
        $j = @is_readable($file) && @filesize($file) < 1048576 ? json_decode((string) @file_get_contents($file), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local file
        if (!is_array($j) || ($j['version'] ?? 0) !== self::CRITICAL_VERSION || ($j['path'] ?? null) !== $path
            || (empty($j['origins_only']) && !is_array($j['sheets'] ?? null))) {
            // A file of another version (after an update): a new generation is requested, as for a changed page.
            if (is_array($j) && ($j['version'] ?? 0) !== self::CRITICAL_VERSION) {
                self::request_critical_refresh($path);
            }
            return $html;
        }
        // Disabling used CSS can reuse the critical rules while serving the full deferred sheet.
        $recorded = empty($o['used_css']) && isset($j['base_signature']) ? $j['base_signature'] : ($j['signature'] ?? '');
        if (!is_string($recorded) || !hash_equals($sig, $recorded)) {
            // The page changed since the generation: served without critical CSS, and a request is ALWAYS recorded
            // (no edit is lost). The preload job turns the requests into a full refresh, which rebuilds only the pages
            // that changed, at most once every CRITICAL_INTERVAL (a page that changes on every load never becomes a loop).
            self::request_critical_refresh($path);
            return $html;
        }
        if (!empty($j['origins_only']) || $state !== 'on' || !$sheets) {
            if ($measure_backgrounds && !$sheets && !empty($j['origins_only'])
                && ($j['assets_version'] ?? null) === 1 && is_array($j['backgrounds'] ?? null)) {
                $html = self::measured_backgrounds($html, $j['backgrounds']);
            }
            return !empty($o['preconnect']) && is_array($j['origins'] ?? null)
                ? self::preconnect($html, $j['origins']) : $html;
        }
        if ($used !== null && (($j['assets_version'] ?? null) !== 1 || ($j['used_version'] ?? null) !== 2 || !is_array($j['used'] ?? null))) {
            self::request_critical_refresh($path);
            return $html;
        }
        if (count($j['sheets']) !== count($sheets)) {
            self::request_critical_refresh($path);
            return $html;
        }
        foreach ($sheets as $i => $f) {
            if (($j['sheets'][$i]['href'] ?? null) !== $f[2] || !is_string($j['sheets'][$i]['css'] ?? null)) {
                return $html;
            }
        }
        // From the end to the start: earlier offsets stay valid.
        for ($i = empty($o['critical_css']) ? -1 : count($sheets) - 1; $i >= 0; $i--) {
            [$pos, $len, , $media, $medias, $id0] = $sheets[$i];
            $tag = substr($html, $pos, $len);
            $css = str_ireplace('</style', '<\/style', $j['sheets'][$i]['css']);
            $id = preg_match('#^[\w-]{1,80}$#', $id0) ? $id0 . '-critical' : 'openspeed-critical-' . $i;
            // The full sheet stays in the SAME place (the cascade does not change), loading without blocking; <noscript>
            // for visitors without JavaScript. Every media attribute goes, by the reader's offsets (with the space
            // before it, if any).
            $async = $tag;
            foreach (array_reverse($medias) as [$a, $b]) {
                if ($a > 0 && strpos("\t\n\f\r ", $async[$a - 1]) !== false && $b < strlen($async) && strpos("\t\n\f\r />", $async[$b]) !== false) {
                    $a--;
                }
                $async = substr($async, 0, $a) . substr($async, $b);
            }
            $async = preg_replace('#\s*/?>$#', ' media="print" onload="this.onload=null;this.media=\'' . esc_attr($media) . '\'" data-openspeed-critical-sheet>', $async, 1);
            // Used CSS: the deferred sheet becomes the version with only the rules the page uses (the <noscript> keeps the
            // full one). Only a file the generator wrote and that exists (name = hash of the content).
            if ($used !== null) {
                $async = self::used_sheet($async, $j['used'][$i] ?? null);
            }
            $new = ($css !== '' ? '<style id="' . esc_attr($id) . '" data-openspeed-critical>' . $css . '</style>' : '') . $async . '<noscript>' . $tag . '</noscript>';
            $html = substr($html, 0, $pos) . $new . substr($html, $pos + $len);
        }
        // Measured backgrounds: after the sheets (an inline background before a sheet, in the <head> of malformed HTML,
        // would shift the offsets the loop above uses); it reads the HTML again.
        if ($measure_backgrounds && is_array($j['backgrounds'] ?? null)) {
            $html = self::measured_backgrounds($html, $j['backgrounds']);
        }
        // Font preload: last (it changes the offsets at the start of the <head>).
        if (!empty($o['preload_fonts']) && is_array($j['fonts'] ?? null) && $j['fonts']) {
            $html = self::preload_fonts($html, $j['fonts']);
        }
        // Preconnect to the third-party origins the generator saw the page request before any interaction.
        if (!empty($o['preconnect']) && is_array($j['origins'] ?? null) && $j['origins']) {
            $html = self::preconnect($html, $j['origins']);
        }
        return $html;
    }

    private static function preconnect_origin($url) {
        if (!is_string($url) || !preg_match('~\\A(https?)://(\\[[0-9a-f:.]+\\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?/?\\z~i', $url, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $host = strtolower($m[2]);
        if ($host[0] === '[') {
            $ip = substr($host, 1, -1);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { return null; }
            $host = '[' . inet_ntop(inet_pton($ip)) . ']';
        } elseif (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }
        $port = isset($m[3]) ? (int) $m[3] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) { return null; }
        $default = $scheme === 'https' ? 443 : 80;
        return $scheme . '://' . $host . ($port !== null && $port !== $default ? ':' . $port : '');
    }

    /**
     * Up to 4 <link rel="preconnect"> right after the real <meta charset>, for the third-party origins the generator saw
     * the page request before any interaction (most requested first; "crossorigin" when the origin serves fonts). Only a
     * valid http(s) origin of another site; an origin the page already preconnects to is skipped.
     */
    private static function preconnect($html, array $origins) {
        $d = self::read_html($html);
        $hr = self::head_range($d);
        if ($hr === null) {
            return $html;
        }
        $have = [];
        $scheme = wp_parse_url(home_url(), PHP_URL_SCHEME);
        $own = self::preconnect_origin(home_url('/'));
        foreach (self::head_links($d, $hr) as $t) {
            if (!self::has_token($t['a']['rel'][3] ?? '', 'preconnect')) { continue; }
            $href = trim($t['a']['href'][3] ?? '');
            $origin = self::preconnect_origin(substr($href, 0, 2) === '//' ? $scheme . ':' . $href : $href);
            $anonymous = isset($t['a']['crossorigin']) && strtolower($t['a']['crossorigin'][3] ?? '') !== 'use-credentials';
            if ($origin !== null) { $have[$origin][(int) $anonymous] = true; }
        }
        $links = '';
        $n = 0;
        foreach ($origins as $entry) {
            if (!is_array($entry) || !is_bool($entry[1] ?? null)) { continue; }
            $origin = self::preconnect_origin($entry[0] ?? null);
            $anonymous = $entry[1];
            if ($origin === null || $origin === $own || isset($have[$origin][(int) $anonymous])) { continue; }
            $links .= '<link rel="preconnect" href="' . esc_attr($origin) . '"' . ($anonymous ? ' crossorigin' : '') . ' data-openspeed-preconnect>';
            $have[$origin][(int) $anonymous] = true;
            if (++$n >= 4) { break; }
        }
        if ($links === '') {
            return $html;
        }
        $at = $d['tags'][$hr[0]]['f'];
        for ($k = $hr[0] + 1, $q = count($d['tags']); $k < $q && $d['tags'][$k]['i'] < $hr[1]; $k++) {
            $t = $d['tags'][$k];
            if ($t['r'] && !$t['x'] && $t['n'] === 'meta' && isset($t['a']['charset'])) {
                $at = $t['f'];
                break;
            }
        }
        return substr($html, 0, $at) . $links . substr($html, $at);
    }

    /**
     * Prefetches the page of a link of this site when the visitor rests the mouse on it (65 ms) or touches it
     * (<link rel=prefetch>, once per address, at most 20 per page). Left out: other sites, a query, an anchor of the same
     * page, download, another tab, admin/login/logout, feed, files, cart/checkout/account and data-openspeed-noprefetch.
     * Nothing with data saver or 2G. Before the real </body>; without one, nothing changes.
     */
    private static function preload_links($html) {
        $end = null;
        $tags = self::read_html($html)['tags'];
        foreach ($tags as $t) {
            if (!$t['r']) { continue; }
            if (!$t['x'] && $t['n'] === 'script' && isset($t['a']['data-openspeed-prefetch'])) { return $html; }
            if ($t['x'] && $t['n'] === 'body') { $end = $t['i']; break; }
        }
        if ($end === null) { return $html; }
        $urls = [wp_login_url(), wp_logout_url()];
        if (function_exists('wc_get_page_permalink')) {
            foreach (['cart', 'checkout', 'myaccount'] as $page) { $urls[] = wc_get_page_permalink($page); }
        }
        $blocked = [];
        foreach ((array) apply_filters('openspeed_prefetch_excluded_paths', $urls) as $url) {
            if (!is_string($url)) { continue; }
            $path = rtrim(rawurldecode((string) wp_parse_url($url, PHP_URL_PATH)), '/');
            // A login plugin may give anonymous pages a private login path. Publish only its digest.
            if ($path !== '' && $path[0] === '/' && !preg_match('~/wp-login\.php$~i', $path)) {
                $blocked[] = strtolower($path);
            }
        }
        $paths = array_map(static fn($path) => hash('sha256', $path), array_unique($blocked));
        $attrs = $paths ? ' data-exclude-hashes="' . esc_attr(wp_json_encode(array_values($paths))) . '"' : '';
        if ($paths && wp_parse_url(home_url(), PHP_URL_SCHEME) === 'http') {
            // On plain HTTP, Web Crypto may be unavailable. Only offer visible, checked paths.
            $allowed = [];
            $directory = preg_replace('~[^/]*$~', '', (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
            foreach ($tags as $t) {
                if (!$t['r'] || $t['x'] || $t['n'] !== 'a') { continue; }
                $href = $t['a']['href'][3] ?? '';
                $path = wp_parse_url($href, PHP_URL_PATH);
                if (!is_string($path) || $path === '') { continue; }
                $path = $path[0] === '/' ? $path : $directory . $path;
                $path = strtolower(rtrim(rawurldecode($path), '/'));
                foreach ($blocked as $prefix) {
                    if ($path === $prefix || strpos($path, $prefix . '/') === 0) { continue 2; }
                }
                $allowed[$path] = true;
            }
            $attrs .= ' data-allowed-paths="' . esc_attr(wp_json_encode(array_keys($allowed), JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG)) . '"';
        }
        $nonce = apply_filters('openspeed_prefetch_nonce', '');
        if (is_string($nonce) && $nonce !== '') { $attrs .= ' nonce="' . esc_attr($nonce) . '"'; }
        $script = substr_replace(self::PREFETCH_SCRIPT, $attrs, strlen('<script'), 0);
        return substr_replace($html, $script, $end, 0);
    }

    const PREFETCH_SCRIPT = <<<'JS'
<script data-openspeed-nodelay data-openspeed-prefetch>(function () {
    const connection = navigator.connection;
    if (connection && (connection.saveData || /2g/.test(connection.effectiveType))) return;

    const script = document.currentScript;
    const excluded = new Set(JSON.parse(script.getAttribute('data-exclude-hashes') || '[]'));
    const allowed = new Set(JSON.parse(script.getAttribute('data-allowed-paths') || '[]'));
    const seen = new Set();
    let timer;
    function destination(link) {
        if (!link || !/^https?:$/.test(link.protocol) || link.origin !== location.origin || link.search ||
            link.hasAttribute('download') || link.hasAttribute('data-openspeed-noprefetch') || link.relList.contains('nofollow')) return;
        const base = document.querySelector('base[target]');
        if ((link.target || (base && base.target) || '_self').toLowerCase() !== '_self') return;
        let path;
        try { path = decodeURIComponent(link.pathname).replace(/\/+$/, ''); } catch { return; }
        if (/(?:^|\/)(?:wp-admin|wp-login\.php|logout|customer-logout|sair|feed|cart|carrinho|panier|checkout|finalizar-compra|conta|minha-conta|my-account)(?:\/|$)/i.test(path) ||
            /\/[^/]*\.[^/]+$/.test(path)) return;
        const url = link.href.split('#')[0];
        if (url !== location.href.split('#')[0]) return url;
    }
    async function excludedPath(pathname) {
        if (!excluded.size) return false;
        const path = decodeURIComponent(pathname).replace(/[A-Z]/g, c => c.toLowerCase()).replace(/\/+$/, '');
        if (!window.crypto || !crypto.subtle) return !allowed.has(path);
        const parts = path.split('/');
        const encoder = new TextEncoder();
        let prefix = '';
        for (const part of parts.slice(1)) {
            prefix += '/' + part;
            const digest = await crypto.subtle.digest('SHA-256', encoder.encode(prefix));
            const hex = Array.from(new Uint8Array(digest), b => b.toString(16).padStart(2, '0')).join('');
            if (excluded.has(hex)) return true;
        }
        return false;
    }
    async function prefetch(link) {
        const url = destination(link);
        if (!url || seen.has(url) || seen.size >= 20) return;
        if (await excludedPath(link.pathname) || destination(link) !== url || seen.has(url) || seen.size >= 20) return;
        seen.add(url);
        const hint = document.createElement('link');
        hint.rel = 'prefetch';
        hint.href = url;
        document.head.appendChild(hint);
    }
    function anchor(event) { return event.target.closest && event.target.closest('a[href]'); }
    function hover(event) {
        clearTimeout(timer);
        const link = anchor(event);
        if (link && seen.size < 20) timer = setTimeout(() => prefetch(link), 65);
    }
    document.addEventListener('mouseover', hover, {passive: true});
    document.addEventListener('mousemove', hover, {passive: true});
    document.addEventListener('mouseout', () => clearTimeout(timer), {passive: true});
    document.addEventListener('touchstart', event => prefetch(anchor(event)), {passive: true});
})();</script>
JS;

    /**
     * Used CSS: swaps the href of the deferred sheet for /openspeed-used/<hash>.css (served by nginx from
     * DATA_DIR/critical/used/) when the file exists. The href goes by the HTML reader's offsets (the first real href,
     * the one the browser uses; "href=" text inside another attribute does not count), and a <link> with integrity (SRI)
     * keeps the full sheet (the original's hash would block the reduced one), as minification does.
     */
    private static function used_sheet($tag, $h) {
        if (!is_string($h) || !preg_match('#^[0-9a-f]{32}$#', $h) || self::site_base() !== '' || !is_file(self::data_dir() . '/critical/used/' . $h . '.css')) {
            return $tag;
        }
        $t = self::read_html($tag)['tags'][0] ?? null;
        if (!$t || $t['n'] !== 'link' || isset($t['a']['integrity'])) {
            return $tag;
        }
        foreach ($t['l'] as [$name, $start, $stop]) {
            if ($name === 'href') {
                return substr($tag, 0, $start) . 'href="/openspeed-used/' . $h . '.css"' . substr($tag, $stop);
            }
        }
        return $tag;
    }

    /**
     * Preloads the fonts the generator saw the page use on its first screen (woff2 of this site, at most 2, the ones
     * covering the largest area), right after the real <meta charset>, so the browser asks for them together with the
     * CSS and not after the whole <head>. Only a file that exists on disk; the address is the one the CSS uses (the
     * browser reuses the download). Of the font preloads the page already had (theme, snippet), only an EQUIVALENT
     * duplicate goes (real <link> of the <head>, same font, no media); a conditional one (with media) stays, and a font
     * that already has a conditional preload gets no unconditional one. A preload of a font the generator did not see
     * used stays (two measured screens are not enough to drop a theme's hint).
     */
    private static function preload_fonts($html, array $fonts) {
        $pathq = static function ($u) {   // path + query of an address of this site, or null
            $p = wp_parse_url(html_entity_decode((string) $u, ENT_QUOTES | ENT_HTML5));
            if (!is_array($p) || empty($p['path']) || self::site_rel($p) === null) {
                return null;
            }
            return $p['path'] . (isset($p['query']) ? '?' . $p['query'] : '');
        };
        $d = self::read_html($html);
        $hr = self::head_range($d);
        if ($hr === null) {
            return $html;
        }
        $old = [];   // real font preloads of the <head>: [offset, length, path, conditional]
        foreach (self::head_links($d, $hr) as $t) {
            if (!self::is_font_preload($t)) {
                continue;
            }
            $c = $pathq($t['a']['href'][0] ?? '');
            $m = strtolower(trim($t['a']['media'][3] ?? ''));
            if ($c !== null) {
                $old[] = [$t['i'], $t['f'] - $t['i'], $c, $m !== '' && $m !== 'all'];
            }
        }
        $conditional = array_column(array_filter($old, static fn($a) => $a[3]), 2);
        $ours = [];
        $links = '';
        foreach (array_slice($fonts, 0, 2) as $f) {
            $f = (string) $f;
            if (strlen($f) > 300 || $f === '' || $f[0] !== '/' || strpos($f, '//') === 0) {
                continue;
            }
            $p = wp_parse_url($f);
            $rel = is_array($p) && !empty($p['path']) ? self::site_rel($p) : null;
            if ($rel === null || !preg_match('#\.woff2$#i', $rel) || !@is_file(ABSPATH . $rel) || in_array($f, $conditional, true)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- local file
                continue;
            }
            $links .= '<link rel="preload" href="' . esc_attr($f) . '" as="font" type="font/woff2" crossorigin data-openspeed-font>';
            $ours[] = $f;
        }
        if ($links === '') {
            return $html;
        }
        $at = $d['tags'][$hr[0]]['f'];
        for ($k = $hr[0] + 1, $q = count($d['tags']); $k < $q && $d['tags'][$k]['i'] < $hr[1]; $k++) {
            $t = $d['tags'][$k];
            if ($t['r'] && !$t['x'] && $t['n'] === 'meta' && isset($t['a']['charset'])) {
                $at = $t['f'];
                break;
            }
        }
        $edits = [[$at, 0, $links]];
        foreach ($old as [$pos, $len, $c, $cond]) {
            if (!$cond && in_array($c, $ours, true)) {
                $edits[] = [$pos, $len, ''];
            }
        }
        return self::apply_edits($html, $edits);
    }

    /** Summary for the panel: the generator's summary.json and how many pages have a file. */
    public static function critical_summary() {
        $f = self::data_dir() . '/critical/summary.json';
        $j = @is_readable($f) && @filesize($f) < 65536 ? json_decode((string) @file_get_contents($f), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local file
        if (!is_array($j)) {
            return null;
        }
        $n = 0;
        foreach ((array) @scandir(self::data_dir() . '/critical/pages') as $x) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if (is_string($x) && substr($x, -5) === '.json') {
                $n++;
            }
        }
        $j['with_file'] = $n;
        return $j;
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

    public static function on_save_post($id, $post, $update, $before = null) {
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
        OpenSpeed_Cloudflare::post_changed($post, $before);
    }

    /**
     * Asks nginx to fetch fresh copies of these URLs (server to server, secret header, non-blocking). The secret
     * never reaches PHP from outside: the nginx config clears the header before fastcgi.
     */
    public static function refresh_urls(array $urls) {
        if (OpenSpeed_Cloudflare::active()) {
            return OpenSpeed_Cloudflare::enqueue($urls) ? count($urls) : 0;
        }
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
            $response = wp_remote_get(self::refresh_base() . $path, [
                'blocking' => false, 'timeout' => 1, 'redirection' => 0, 'sslverify' => false,
                'headers' => ['Host' => $host_header, 'X-Forwarded-Proto' => $proto, 'X-OpenSpeed-Refresh' => $secret, 'User-Agent' => 'openspeed-refresh'],
            ]);
            if (!is_wp_error($response)) { $n++; }
        }
        return $n;
    }

    /** Full refresh: PHP only drops a request file; the preload job on the server (server/bin) renews every URL. */
    private static $elementor_queued = false;

    public static function elementor_queued() {
        return self::$elementor_queued;
    }

    public static function request_full_refresh($reason = '') {
        $edge = !OpenSpeed_Cloudflare::active() || OpenSpeed_Cloudflare::enqueue();
        $dir = self::queue_dir();
        if ($dir === '') {
            return false;
        }
        $line = gmdate('c') . ' ' . substr(sanitize_text_field((string) $reason), 0, 80) . "\n";
        $written = @file_put_contents($dir . '/renew-all', $line, FILE_APPEND | LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
        return $written === strlen($line) && $edge;
    }

    /**
     * A page whose critical CSS is out of date: appended to QUEUE_DIR/critical-stale, read by the preload job (which
     * limits how often it acts on it). Capped at 64 KB: one pending request is enough.
     */
    public static function request_critical_refresh($path) {
        $dir = self::queue_dir();
        if ($dir === '') {
            return false;
        }
        $f = $dir . '/critical-stale';
        if (@is_file($f) && @filesize($f) > 65536) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return true;
        }
        return false !== @file_put_contents($f, gmdate('c') . ' ' . substr(sanitize_text_field((string) $path), 0, 120) . "\n", FILE_APPEND | LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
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
            foreach (['index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\n", 'ping.txt' => "wp-openspeed\n"] as $name => $data) {
                $file = @fopen($dir . '/' . $name, 'xb');
                if ($file) {
                    fwrite($file, $data);
                    fclose($file);
                }
            }
        }
        return $dir;
    }
}
