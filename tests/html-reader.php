<?php
// Unit tests of the HTML reader (1.3.0) and of everything that edits the page through it: critical CSS sheets, page
// files, signature, generator marker, script delay, lazy loading / LCP preload, inline backgrounds, font preload, missing image dimensions and measured backgrounds.
// No WordPress needed: a few stubs below. Usage: php tests/html-reader.php   (exit 1 when a case fails)
$emitMenu = ($argv[1] ?? '') === '--menu-fixture';
if ($emitMenu) { ob_start(); }
$root = sys_get_temp_dir() . '/openspeed-reader-' . getmypid();
@mkdir("$root/t/css", 0777, true);
@mkdir("$root/t/f", 0777, true);
file_put_contents("$root/t/css/a.css", '.a{height:4000px}');
file_put_contents("$root/t/css/b.css", '.b{color:red}');
file_put_contents("$root/t/f/t.woff2", 'x');
define('ABSPATH', $root . '/');
define('OPENSPEED_DATA_DIR', $root . '/data');
const HOME = 'https://site.test';
function add_action(...$a) {}
function add_filter(...$a) {}
function remove_action(...$a) {}
function remove_filter(...$a) {}
function wp_login_url() { return home_url('/entrar/'); }
function wp_logout_url() { return home_url('/terminar/'); }
function apply_filters($name, $value) { return $GLOBALS['test_filters'][$name] ?? $value; }
function get_option($k, $d = false) { return $d; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function home_url($p = '') { return ($GLOBALS['test_home'] ?? HOME) . $p; }
function site_url($p = '') { return HOME . $p; }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8', false); } // like WordPress: an existing &amp; is not escaped again
function wp_unslash($v) { return $v; }
function wp_upload_dir() { return ['basedir' => ABSPATH . 'uploads']; }
function trailingslashit($p) { return rtrim($p, '/') . '/'; }
function wp_mkdir_p($p) { return is_dir($p) || mkdir($p, 0777, true); }
function sanitize_text_field($s) { return $s; }
require __DIR__ . '/../plugin/wp-openspeed/includes/class-openspeed.php';

$m = fn($name) => (new ReflectionMethod('OpenSpeed', $name))->getClosure();
$sheets = $m('critical_sheets');
$files = $m('page_files');
$sigf = $m('critical_signature');
$fonts = $m('preload_fonts');
$read = $m('read_html');
$delay = $m('delay_scripts');
$lazy = $m('lazy_and_lcp');
$critical = $m('critical');
$sig = function ($html) use ($sheets, $files, $sigf) { return $sigf($sheets($html) ?? [], $files($html)[0], $html); };
$fails = 0;
$ok = function ($cond, $msg) use (&$fails) { echo ($cond ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$cond) { $fails++; } };
$page = fn($head, $body = '') => "<!doctype html><html><head><meta charset=\"utf-8\">$head</head><body>$body</body></html>";
$A = '<link rel="stylesheet" href="/t/css/a.css">';
$real = fn($html) => array_map(fn($x) => substr($html, $x[0], $x[1]), $sheets($html) ?? []);

// ---- Signature ----
$s = $page($A . "<script>const s='<!--'; const h=10; const t='-->';</script>");
$ok($sig($s) !== $sig(str_replace('h=10', 'h=11', $s)), "'<!--' and '-->' in script strings: changing the code between them changes the signature");
$s = $page($A . '<script><!-- var h="4000px"; //--></script>');
$ok($sig($s) !== $sig(str_replace('4000px', '0010px', $s)), '<script><!-- ... //-->: a same-length edit changes the signature');
$s = $page($A . '<!-- comment 1 -->', '<p>x</p>');
$ok($sig($s) === $sig(str_replace('comment 1', 'comment 2', $s)), 'a real comment stays out of the signature');
$s = $page($A, '<div title="<!--">a</div><p>text</p><!-- -->');
$ok($sig($s) !== $sig(str_replace('text', 'other', $s)), '"<!--" in an attribute no longer hides the following text');

// ---- Large page (a regular expression hit the PCRE limit) ----
$json = '<script type="application/json">' . str_repeat('{"a":"<!-- x"},', 80000) . '</script>';
$g = $page($A . '<link rel="stylesheet" href="https://other.test/x.css">', $json . '<!-- ' . str_repeat('y', 1200000));
[, $bad] = $files($g);
$ok(count($sheets($g) ?? []) === 1 && $bad !== null && strpos($bad, 'other.test') !== false, '2.4 MB page with an unclosed comment: sheet read, the third-party one makes it unverifiable');

// ---- What is not a real element ----
$c = $page('<meta name="description" content="Example with <script> in it">' . $A . '<link rel="stylesheet" href="https://other.test/t.css"><meta content="<link rel=stylesheet href=/t/css/b.css>">');
$ok($real($c) === [$A], '<script> and <link> inside attributes: only the real sheet, at the right offset');
$ok(strpos((string) $files($c)[1], 'other.test/t.css') !== false, '<script> in an earlier attribute: the third-party sheet is still seen');
$c = $page('<script>var a="<!--";</script><style>@import url(/t/css/b.css);</style><script src="https://other.test/x.js"></script><script>var b="-->";</script>' . $A);
$ok($files($c)[1] === '<style> with @import', '"<!--" and "-->" in different scripts: the @import and the script between them are seen');
$c = $page('<script>var x = "</head>";</script>' . $A);
$ok($real($c) === [$A], '"</head>" in a script string: the head runs to the real </head>');
$c = $page('<template><template>in</template><link rel="stylesheet" href="/t/css/b.css"></template>' . $A);
$ok($real($c) === [$A], 'nested <template>: the <link> of the outer one stays out of the page');
$c = $page('<!-->' . $A . '<!-- end -->');
$ok($real($c) === [$A], '"<!-->" closes the comment');
$c = $page('<!-- a --!>' . $A);
$ok($real($c) === [$A], '"--!>" closes the comment');
$c = $page('<script><!-- var a="<script>"; var b=\'</script><link rel="stylesheet" href="/t/css/b.css">\'; //--></script>' . $A);
$ok($real($c) === [$A], 'double escaped script: the </script> in the string does not close it');
$c = $page('<noscript><link rel="stylesheet" href="/t/css/b.css"></noscript>' . $A . '<textarea><link rel="stylesheet" href="/t/css/b.css"></textarea>');
$ok($real($c) === [$A], '<noscript> and <textarea>: content is not an element');
$c = $page('<title>é ç 🚀 <link rel="stylesheet" href="/t/css/b.css"></title>' . $A);
$ok($real($c) === [$A], 'UTF-8 and <title>: byte offsets right');
$c = $page($A, '<svg></p><link rel="stylesheet" href="https://other.test/evil.css"></svg>');
$ok(strpos((string) $files($c)[1], 'other.test/evil.css') !== false, '</p> inside svg: the following <link> is real HTML (unverifiable)');
$c = $page($A, '<svg><style>@import url(/t/css/b.css);</style></svg>');
$ok($files($c)[1] === '<style> with @import', 'svg <style> with @import: unverifiable');

// ---- Generator marker ----
$_GET['openspeed-nocritical'] = '1';
$_SERVER['REQUEST_URI'] = '/';
$c = $page($A . '<link rel="preload" href="/t/f/t.woff2" as="font" crossorigin><script>var s=\'<link rel="preload" href="/t/f/u.woff2" as="font">\';var x="</head>";</script>',
    '<script type="text/openspeed-delayed">a()</script><template><script type="text/openspeed-delayed">b()</script></template>');
$o = $critical($c, ['critical_css' => 1]);
preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)--></head><body>#', $o, $mk);
$j = json_decode(base64_decode($mk[1] ?? ''), true);
$ok(strpos($o, 'href="/t/f/t.woff2"') === false && strpos($o, 'u.woff2" as="font">\';var x="</head>";') !== false && ($j['delayed'] ?? null) === 1 && ($j['version'] ?? 0) === 2,
    'marker: before the real </head>, without the real font preload, strings intact, 1 real delayed script');
$o = $critical('<!doctype html><html><head><script>var x="</head>";</script>' . $A . '<body>x</body></html>', ['critical_css' => 1]);
$ok(preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->$#', $o, $mk) && json_decode(base64_decode($mk[1]), true)['state'] === 'unverifiable', 'no real </head>: "unverifiable" marker at the end');
unset($_GET['openspeed-nocritical']);

// ---- Font preload ----
$F = ['/t/f/t.woff2'];
$c = $page('<script>const t=\'<link rel="preload" href="/t/f/t.woff2" as="font" crossorigin>\';</script><!-- <link rel="preload" href="/t/f/t.woff2" as="font" crossorigin> --><link rel="preload" href="/t/f/t.woff2" as="font" crossorigin>');
$o = $fonts($c, $F);
$ok(substr_count($o, 'href="/t/f/t.woff2" as="font" crossorigin>') === 2 && strpos($o, '<meta charset="utf-8"><link rel="preload" href="/t/f/t.woff2" as="font" type="font/woff2" crossorigin data-openspeed-font>') !== false,
    'fonts: script string and comment intact, only the real duplicate goes, the new one right after <meta charset>');
$c = $page('<meta name="x" content="<script>"><link rel="preload" href="/t/f/t.woff2" as="font" media="(min-width:1600px)">');
$ok($fonts($c, $F) === $c, 'fonts: a conditional preload stays and gets no unconditional one');
$c = $page('<meta charset="utf-8"><link rel="preload" href="/t/f/t.woff2" as="font" crossorigin>');
$o = $fonts(str_replace('<meta charset="utf-8"><meta charset="utf-8">', '<meta charset="utf-8">', $c), $F);
$ok(substr_count($o, 'data-openspeed-font') === 1 && substr_count($o, 't.woff2') === 1, 'fonts: duplicate right after <meta charset> replaced, not doubled');

// ---- Script delay ----
$c = $page('<meta name="x" content="Example with <script> and <!-- in it"><script data-openspeed-nodelay>var a="</body>";</script>',
    '<template><script src="/t/app.js"></script></template><script src=/a.js></script><script data-info="foo type=text/javascript" type="application/ld+json">{"a":1}</script>'
    . '<script data-x="foo src=/b.js">var c=1;</script><script type=" text/javascript ">var d=1;</script><script src="/c.js" src="/d.js"></script><p>x</p>');
$o = $delay($c);
$ok(strpos($o, '<meta name="x" content="Example with <script> and <!-- in it"><script data-openspeed-nodelay>var a="</body>";</script>') !== false, 'delay: <script> in an attribute and "</body>" in a string intact');
$ok(strpos($o, '<template><script src="/t/app.js"></script></template>') !== false, 'delay: a script inside <template> stays');
$ok(strpos($o, '<script type="text/openspeed-delayed" data-openspeed-src=/a.js></script>') !== false, 'delay: unquoted src delayed too');
$ok(strpos($o, '<script data-info="foo type=text/javascript" type="application/ld+json">{"a":1}</script>') !== false, 'delay: "type=" inside another attribute does not count (JSON-LD stays)');
$ok(strpos($o, '<script type="text/openspeed-delayed" data-x="foo src=/b.js">var c=1;</script>') !== false, 'delay: "src=" inside another attribute intact');
$ok(strpos($o, '<script type="text/openspeed-delayed" >var d=1;</script>') !== false, 'delay: type with spaces: one type only');
$ok(strpos($o, '<script type="text/openspeed-delayed" data-openspeed-src="/c.js" data-openspeed-src="/d.js"></script>') !== false, 'delay: both src renamed (the second would start to count)');
$ok((bool) preg_match('#<p>x</p><script data-openspeed-nodelay>\(function\(\)\{var E=.*</script></body></html>$#s', $o), 'delay: loader before the real </body>');

// ---- Lazy loading, LCP preload, backgrounds ----
$c = $page('<script>var x="</head>";</script>', '<script>var s=\'<img src="/s.jpg"><iframe src="/f"></iframe><div style="background-image:url(/b.jpg)"></div>\';var t="</body>";</script>'
    . '<!-- <picture><img fetchpriority="high" src="/c.jpg"></picture> --><div title="<img src=/t.jpg>">x</div>'
    . '<picture><source media="(max-width:767px)" srcset="/m.jpg 1x, /m2.jpg 2x"><img loading="eager" src="/p.jpg"></picture>'
    . '<img src="/2.jpg"><img src="/3.jpg"><iframe src="/v"></iframe>'
    . '<div style="background-image:url(/b1.jpg)">1</div><div style="background-image:url(/b2.jpg)">2</div><section class="s" style="color:red;background-image:url(/b3.jpg);">3</section>');
$o = $lazy($c);
$ok(strpos($o, 'var s=\'<img src="/s.jpg"><iframe src="/f"></iframe><div style="background-image:url(/b.jpg)"></div>\';var t="</body>";') !== false
    && strpos($o, '<!-- <picture><img fetchpriority="high" src="/c.jpg"></picture> -->') !== false && strpos($o, '<div title="<img src=/t.jpg>">') !== false,
    'lazy/LCP: <img>, <iframe>, background and <picture> in a string, comment or attribute intact');
$ok(strpos($o, 'var x="</head>";</script><link rel="preload" as="image" imagesrcset="/m.jpg 1x, /m2.jpg 2x" media="(max-width:767px)" fetchpriority="high"><link rel="preload" as="image" href="/p.jpg" media="not all and (max-width:767px)" fetchpriority="high"></head>') !== false,
    'LCP: preload of the real <picture>, before the real </head>');
$ok(strpos($o, '<img loading="lazy" decoding="async" src="/3.jpg">') !== false && strpos($o, '<img src="/2.jpg">') !== false && strpos($o, '<iframe loading="lazy" src="/v">') !== false,
    'lazy: only real <img> counted (the 3rd gets lazy), real iframe lazy');
$ok(strpos($o, '<section class="s" data-openspeed-bg="/b3.jpg" style="color:red;">3</section>') !== false && (bool) preg_match('#</section><script data-openspeed-nodelay>\(function\(\)\{var e=.*</script></body></html>$#s', $o),
    'backgrounds: the 3rd real block deferred; loader before the real </body>');
$o = $lazy($page('', '<picture><source media="(max-width:767px)" srcset="/m.jpg?w=400&amp;q=80 1x"><img loading="eager" src="/p.jpg?w=800&amp;q=80"></picture>'
    . '<div style="background-image:url(/1.jpg)">1</div><div style="background-image:url(/2.jpg)">2</div><div style="background-image:url(/3.jpg?w=800&amp;q=80)">3</div>'));
$ok(strpos($o, 'href="/m.jpg?w=400&amp;q=80"') !== false && strpos($o, 'href="/p.jpg?w=800&amp;q=80"') !== false && strpos($o, 'data-openspeed-bg="/3.jpg?w=800&amp;q=80"') !== false
    && strpos($o, '&amp;amp;') === false, 'URL with &amp; (CDN, resizing): preload and deferred background not escaped twice (esc_attr as in WordPress)');

$widget = '<header><div class="elementor-widget-nav-menu elementor-nav-menu--toggle elementor-nav-menu--stretch" data-widget_type="nav-menu.default">'
    . '<nav class="elementor-nav-menu--main elementor-nav-menu--layout-horizontal"><ul><li><a href="/main/">Desktop</a></li></ul></nav>'
    . '<div class="elementor-menu-toggle" role="button" tabindex="0" aria-expanded="false" aria-label="Menu &amp; &quot;Links&quot;"><svg><path></path></svg></div>'
    . '<nav class="elementor-nav-menu--dropdown elementor-nav-menu__container" aria-hidden="true"><ul class="elementor-nav-menu">'
    . '<li><a href="/a/" tabindex="-1">A</a><ul class="sub-menu"><li><a href="/b/?a=1&amp;b=2" tabindex="-1">B</a></li></ul></li></ul></nav></div></header>';
$handlers = '<script id="pro-elements-handlers-js" src="/elementor-pro/assets/js/elements-handlers.min.js"></script>';
$menuTest = fn($s) => $delay($page('', $s));
$o = $menuTest($widget . $handlers);
if ($emitMenu) { $menuFixture = $o; }
$ok(strpos($o, '<details data-osp-menu><summary class="elementor-menu-toggle" aria-label="Menu &amp; &quot;Links&quot;">') !== false
    && strpos($o, '</nav></details><script data-openspeed-nodelay>') !== false && strpos($o, '<style data-osp-nav>') !== false, 'Native disclosure and early control only for a delayed Elementor Pro header');
$ok(substr_count($o, 'href="/b/?a=1&amp;b=2"') === 1 && substr_count($o, 'href="/main/"') === 1
    && strpos($o, 'tabindex="-1"') === false && strpos($o, 'data-openspeed-src="/elementor-pro/') !== false, 'Desktop and nested links preserved once, reachable without JavaScript');
$ok(strpos($menuTest($widget . '<script src="/other.js"></script>'), $widget) !== false
    && strpos($menuTest($widget . str_replace('<script ', '<script data-openspeed-nodelay ', $handlers)), $widget) !== false, 'Unrelated or excluded scripts leave markup alone');
$ok(strpos($menuTest('<template>' . $widget . '</template>' . $handlers), $widget) !== false
    && strpos($menuTest('<!--' . $widget . '-->' . $handlers), $widget) !== false, 'Inert fragments and comments are untouched');
foreach (['<header>' => '<section>', 'tabindex="0"' => 'data-custom="keep" tabindex="0"', 'aria-hidden="true"' => 'aria-hidden="false"', 'tabindex="-1"' => 'tabindex="1"'] as $search => $replace) {
    $custom = str_replace($search, $replace, $widget);
    if ($custom !== $widget) { $ok(strpos($menuTest($custom . $handlers), $custom) !== false, 'Custom widget preserved for ' . $search); }
}
$two = $menuTest($widget . $widget . $handlers);
$ok(substr_count($two, '<details data-osp-menu>') === 2 && substr_count($two, '<style data-osp-nav>') === 1, 'Two independent headers share one stylesheet');

$vendor = '<script src="/vendor.js" onload="done()" onerror="fail()"></script>';
$module = $page('', $vendor . '<script type="module">init()</script>');
$ok($delay($module) === $module, 'inline module and dependencies stay in native order');
$o = $delay($page('', $vendor . '<script type="module" src="/app.js"></script>'));
$ok(strpos($o, 'data-openspeed-src="/vendor.js" onload="done()" onerror="fail()"') !== false && strpos($o, 'data-openspeed-type="module"') !== false
    && strpos($o, 'k.onload=k.onerror') === false, 'external scripts keep handlers and delay');
$src = '<source media="(max-width:600px)" type="image/png" srcset="/1.png 480w, /2.png 960w" sizes="100vw">';
$img = '<img src="/fallback.png" fetchpriority="high">';
$o = $lazy($page('', '<picture>' . $src . $img . '</picture>'));
$ok(strpos($o, 'imagesrcset="/1.png 480w, /2.png 960w" imagesizes="100vw" type="image/png"') !== false && strpos($o, 'href="/1.png"') === false,
    'responsive preload carries sizes and type, without a first-candidate href');
$ok(strpos($lazy($page('', '<picture>' . $src . $src . $img . '</picture>')), 'as="image"') === false, 'multiple sources use native selection');
$o = $lazy($page('', '<div style="background-image:url(/1.png)"></div><div style="background-image:url(/2.png)"></div>'
    . '<section style="color:red;background-image:url(&quot;/3.png?a=1&amp;b=2&quot;)"></section>'
    . '<div style="background-image:url(&quot;/4.png)"></div>'));
$ok(strpos($o, 'data-openspeed-bg="/3.png?a=1&amp;b=2" style="color:red;"') !== false && strpos($o, 'url(&quot;/4.png)') !== false,
    'backgrounds decode quotes once and preserve ambiguous CSS');
$dense = $page('', '<img src="/banner.jpg"><div' . str_repeat(' a', 257) . '></div>');
$ok(OpenSpeed::optimize_html($dense) === $dense, 'too many attributes returns the entire original page');

// ---- Missing image dimensions ----
@mkdir("$root/t/i", 0777, true);
$png = fn($w, $h) => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $w, $h) . "\x08\x06\x00\x00\x00" . pack('N', 0) . pack('N', 0) . 'IEND' . pack('N', 0);
file_put_contents("$root/t/i/a.png", $png(800, 600));
file_put_contents("$root/t/i/b c.png", $png(30, 10));
file_put_contents("$root/t/i/g.gif", 'GIF89a' . pack('vv', 64, 32) . str_repeat("\0", 20));
file_put_contents("$root/t/i/x.svg", '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
file_put_contents("$root/t/i/bad.png", 'not an image');
$dim = $m('image_dimensions');
$o = $dim($page('', '<img src="/t/i/a.png" alt="a"><img width="400" src="https://site.test/t/i/a.png"><img height="150" src="/t/i/a.png"><IMG SRC="/t/i/g.gif">'
    . '<img src="/t/i/a.png?v=1&amp;x=2"><img src="/t/i/b%20c.png"><img src=/t/i/a.png>'));
$ok(strpos($o, '<img width="800" height="600" src="/t/i/a.png" alt="a">') !== false && strpos($o, '<img height="300" width="400" src="https://site.test/t/i/a.png">') !== false
    && strpos($o, '<img width="200" height="150" src="/t/i/a.png">') !== false && strpos($o, '<IMG width="64" height="32" SRC="/t/i/g.gif">') !== false
    && strpos($o, '<img width="800" height="600" src="/t/i/a.png?v=1&amp;x=2">') !== false && strpos($o, '<img width="30" height="10" src="/t/i/b%20c.png">') !== false
    && strpos($o, '<img width="800" height="600" src=/t/i/a.png>') !== false,
    'dimensions: none in the tag gets the file ones; with one, the other from the ratio (png, gif, query, %20, unquoted, uppercase)');
$c = $page('', '<img width="10" height="5" src="/t/i/a.png"><img width="100%" src="/t/i/a.png"><img height="auto" src="/t/i/a.png"><img src="https://other.test/t/i/a.png">'
    . '<img src="//other.test/t/i/a.png"><img src="https://site.test:8443/t/i/a.png"><img src="data:image/png;base64,iVBORw0KGgo="><img src="/t/i/x.svg"><img src="/t/i/bad.png">'
    . '<img src="/t/i/missing.png"><img src="/t/../t/i/a.png"><img src="/t/i/%2e%2e/i/a.png"><img src="t/i/a.png"><img src="/t/i/a.png%00.png"><img src="javascript:/t/i/a.png">'
    . '<img src="/t/i/lazy.png" data-src="/t/i/a.png"><img src="/t/i/a.png" data-lazy-src="/t/i/a.png"><img srcset="/t/i/a.png 1x"><img>'
    . '<picture><source media="(max-width:767px)" srcset="/t/i/b%20c.png"><img src="/t/i/a.png"></picture>'
    . '<script>var s=\'<img src="/t/i/a.png">\';</script><!-- <img src="/t/i/a.png"> --><div title="<img src=/t/i/a.png>"></div>'
    . '<template><img src="/t/i/a.png"></template><svg><image href="/t/i/a.png"/></svg><noscript><img src="/t/i/a.png"></noscript>');
$ok($dim($c) === $c, 'dimensions: left alone: both present, not a whole number, external or other port, data:, svg, not an image, missing, "..", relative, NUL, JS lazy loading, art direction and what is not a real element');
$o = $dim($page('', '<picture><source type="image/webp" srcset="/t/i/a.webp"><img src="/t/i/a.png"></picture><picture><source media="(min-width:1px)" srcset="/t/i/a.png"><img src="/t/i/a.png"></picture><img src="/t/i/g.gif">'));
$ok(strpos($o, '<source type="image/webp" srcset="/t/i/a.webp"><img width="800" height="600" src="/t/i/a.png"></picture><picture><source media="(min-width:1px)" srcset="/t/i/a.png"><img src="/t/i/a.png"></picture><img width="64" height="32" src="/t/i/g.gif">') !== false,
    'dimensions: a <picture> with type only gets them; with <source media> not; after </picture> they apply again');
// A real 8x6 JPEG (gd) with an Exif APP1 (IFD0 Orientation) right after SOI.
$jpg = function ($ori) { $j = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgABgAIAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8/ooooA//9k='); $tiff = 'MM' . "\x00\x2a" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('n', $ori) . "\x00\x00" . pack('N', 0);
    $app1 = 'Exif' . "\x00\x00" . $tiff; return substr($j, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($j, 2); };
file_put_contents("$root/t/i/p.png", $png(300, 200));
file_put_contents("$root/t/i/r6.jpg", $jpg(6));
file_put_contents("$root/t/i/r1.jpg", $jpg(1));
$o = $dim($page('', '<img src="/t/i/p.png" srcset="/t/i/a.png 800w, /t/i/p.png 300w" sizes="100vw"><img src="/t/i/a.png" srcset="/t/i/p.png 300w,/t/i/a.png 800w"><img width="150" src="/t/i/p.png" srcset="/t/i/a.png 800w">'
    . '<img src="/t/i/blank.gif" data-original="/t/i/a.png"><img src="/t/i/r1.jpg"><img src="/t/i/r6.jpg">'));
$ok(strpos($o, '<img src="/t/i/p.png" srcset=') !== false && strpos($o, '<img width="800" height="600" src="/t/i/a.png" srcset=') !== false
    && strpos($o, '<img height="100" width="150" src="/t/i/p.png"') !== false && strpos($o, '<img src="/t/i/blank.gif" data-original=') !== false
    && strpos($o, '<img width="8" height="6" src="/t/i/r1.jpg">') !== false, 'dimensions: a srcset wider than the src gets none (with one size in the tag, the other is added); data-original left alone; unrotated JPEG');
$ok(!function_exists('exif_read_data') ? (print("     (no exif extension: the rotated JPEG case does not run here)\n")) || true : strpos($o, '<img width="6" height="8" src="/t/i/r6.jpg">') !== false,
    'dimensions: a JPEG with EXIF Orientation 6 gets width and height swapped (as displayed)');
$o = $lazy($dim($page('', '<img src="/t/i/a.png" loading="lazy"><img src="/t/i/g.gif"><img src="/t/i/a.png">')));
$ok(strpos($o, '<img fetchpriority="high" width="800" height="600" src="/t/i/a.png">') !== false && strpos($o, '<img width="64" height="32" src="/t/i/g.gif">') !== false
    && strpos($o, '<img loading="lazy" decoding="async" width="800" height="600" src="/t/i/a.png">') !== false, 'dimensions: together with lazy loading and the first image priority');

// ---- Measured backgrounds ----
$addr = $m('background_address');
$mb = $m('measured_backgrounds');
$ok($addr('/a%20b.jpg?x=1&y=2') === '/a b.jpg?x=1&y=2' && $addr('https://site.test/i/a.jpg') === '/i/a.jpg' && $addr(' /i/a.jpg ') === '/i/a.jpg' && $addr('/i/a.jpg?') === '/i/a.jpg'
    && $addr('//other.test/a.jpg') === null && $addr('https://other.test/a.jpg') === null && $addr('i/a.jpg') === null && $addr('/i/../a.jpg') === null && $addr('javascript:/a.jpg') === null,
    'backgrounds: address as the generator writes it (decoded path + query); other site, relative and ".." not');
$c = $page('', '<div class="a" style="height:1px;background-image:url(/i/a.jpg)">a</div><section style="background-image: url(\'/i/b.jpg\');color:red">b</section>'
    . '<div style="background-image:url(/i/top.jpg)">t</div><div style="background-image:url(https://other.test/x.jpg)">x</div><div style="background-image:url(i/rel.jpg)">r</div>'
    . '<div style="background-image:url(/i/c.jpg) !important">i</div><div style="background-image:url(/i/d.jpg), url(/i/e.jpg)">2</div><p style="background-image:url(/i/p.jpg)">p</p>'
    . '<script>var s=\'<div style="background-image:url(/i/s.jpg)">\';</script><!-- <div style="background-image:url(/i/k.jpg)"> -->');
$o = $mb($c, ['/i/top.jpg']);
$ok(strpos($o, '<div class="a" data-openspeed-bg="/i/a.jpg" style="height:1px;">') !== false && strpos($o, '<section data-openspeed-bg="/i/b.jpg" style="color:red">') !== false
    && strpos($o, '<div style="background-image:url(/i/top.jpg)">') !== false && strpos($o, 'url(https://other.test/x.jpg)') !== false && strpos($o, 'url(i/rel.jpg)') !== false
    && strpos($o, 'url(/i/c.jpg) !important') !== false && strpos($o, 'url(/i/d.jpg), url(/i/e.jpg)') !== false && strpos($o, '<p style="background-image:url(/i/p.jpg)">') !== false
    && strpos($o, '<div style="background-image:url(/i/s.jpg)">\';</script>') !== false && strpos($o, '<!-- <div style="background-image:url(/i/k.jpg)"> -->') !== false
    && substr_count($o, 'querySelectorAll("[data-openspeed-bg]")') === 1 && preg_match('#</script></body></html>$#', $o),
    'backgrounds: off the list becomes data-openspeed-bg (first two included); listed, other site, relative, !important, two url(), <p> and what is not a real element stay; loader before the real </body>');
$o2 = $lazy($c);
$ok(substr_count($mb($o2, ['/i/top.jpg']), 'querySelectorAll("[data-openspeed-bg]")') === 1 && strpos($mb($o2, ['/i/top.jpg']), '<div class="a" data-openspeed-bg="/i/a.jpg"') !== false,
    'backgrounds: after lazy loading (which already added the loader): the first two wait and the loader is not repeated');
$ok($mb($c, ['/i/a.jpg', '/i/b.jpg', '/i/top.jpg']) === $c && $mb('<html><body><div style="background-image:url(/i/a.jpg)">a</div>', []) === '<html><body><div style="background-image:url(/i/a.jpg)">a</div>',
    'backgrounds: everything listed: no change; without a real </body> (no loader): no change');
$ok($addr('/i/./a.jpg') === '/i/a.jpg' && $addr('/i/././a.jpg') === '/i/a.jpg' && $addr('/i/.hidden/a.jpg') === '/i/.hidden/a.jpg' && $addr('/i/a.jpg?q=olá mundo') === '/i/a.jpg?q=olá mundo',
    'backgrounds: "/./" goes away as in the browser; raw query, as the generator writes it');
$g3 = $page('', '<div style="background-image:url(/i/g.jpg), linear-gradient(red,blue)">g</div>');
$ok(strpos($mb($g3, []), 'url(/i/g.jpg), linear-gradient(red,blue)') !== false && strpos($lazy($g3 . $g3 . $g3), 'data-openspeed-bg') === false,
    'backgrounds: a layer list (url(), gradient) stays, in measured backgrounds and in lazy loading');
$_SERVER['REQUEST_URI'] = '/bg-in-head/';
$bad = '<!doctype html><html><head><meta charset="utf-8"><div style="background-image:url(/i/a.jpg)">x</div><link id="s1" rel="stylesheet" href="/t/css/a.css"></head><body><p>hi</p></body></html>';
$cf = $m('critical_file')('/bg-in-head/');
@mkdir(dirname($cf), 0777, true);
file_put_contents($cf, json_encode(['version' => 2, 'path' => '/bg-in-head/', 'signature' => $sig($bad),
    'sheets' => [['href' => '/t/css/a.css', 'css' => '.x{color:red}']], 'fonts' => [], 'backgrounds' => []]));
$o = $critical($bad, ['critical_css' => 1, 'lazyload' => 1, 'measured_backgrounds' => 1]);
$ok(strpos($o, '<style id="s1-critical" data-openspeed-critical>.x{color:red}</style><link id="s1" rel="stylesheet" href="/t/css/a.css" media="print"') !== false
    && strpos($o, '<noscript><link id="s1" rel="stylesheet" href="/t/css/a.css"></noscript></head><body>') !== false && strpos($o, 'data-openspeed-bg="/i/a.jpg"') !== false,
    'backgrounds: inline background before the sheet (in the <head> of malformed HTML): whole critical CSS, background deferred');
$_GET['openspeed-nocritical'] = '1';
$o = $critical($bad, ['measured_backgrounds' => 1, 'lazyload' => 0]);
$ok(preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->#', $o, $mk) && json_decode(base64_decode($mk[1]), true)['state'] === 'off',
    'backgrounds: measured backgrounds with lazy loading off: marker "off" (the generator does not measure for nothing)');
unset($_GET['openspeed-nocritical']);
@unlink($cf);

$marker = function ($html, $options) use ($m) {
    $_GET['openspeed-nocritical'] = '1';
    $out = $m('critical')($html, $options);
    unset($_GET['openspeed-nocritical']);
    return preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->#', $out, $x) ? json_decode(base64_decode($x[1]), true) : [];
};
$_SERVER['REQUEST_URI'] = '/inline/';
$inline = $page('<style>body{margin:0}</style>', '<div style="background-image:url(/a.png)"></div><div style="background-image:url(/b.png?a=1&amp;b=2)"></div>');
$options = ['measured_backgrounds' => 1, 'lazyload' => 1];
$mk = $marker($inline, $options);
$cf = $m('critical_file')('/inline/');
file_put_contents($cf, json_encode(['version' => 2, 'path' => '/inline/', 'assets_version' => 1, 'origins_only' => true, 'signature' => $mk['signature'], 'backgrounds' => ['/b.png?a=1&b=2']]));
$o = $critical($inline, $options);
$other = str_replace('margin:0', 'margin:1px', $inline);
$ok(!empty($mk['measure_backgrounds']) && strpos($o, 'data-openspeed-bg="/a.png"') !== false && strpos($o, 'url(/b.png?a=1&amp;b=2)') !== false
    && $critical($other, $options) === $other, 'no eligible sheet, only a signed measurement may defer the first backgrounds');
@unlink($cf);

// ---- Used CSS ----
$_SERVER['REQUEST_URI'] = '/used/';
$pu = $page('<link id="s1" rel="stylesheet" href="/t/css/a.css" data-href="/x.css"><link id="s2" rel="stylesheet" href="/t/css/b.css">', '<p class="a">x</p>');
$cf = $m('critical_file')('/used/');
@mkdir(dirname($cf), 0777, true);
@mkdir(OPENSPEED_DATA_DIR . '/critical/used', 0777, true);
$h1 = str_repeat('a', 32);
file_put_contents(OPENSPEED_DATA_DIR . "/critical/used/$h1.css", '.a{height:1px}');
$usedOptions = ['critical_css' => 1, 'used_css' => 1];
$usedSignature = fn($html) => $marker($html, $usedOptions)['signature'];
$delayed = $delay($page($A, '<script>init("state-a")</script>'));
file_put_contents("$root/t/f/code.js", 'init("state-b")');
$local = $marker($delay($page($A, '<script src=/t/f/code.js></script>')), $usedOptions);
$external = $marker($delay($page($A, '<script src="https://elsewhere.test/code.js"></script>')), $usedOptions);
$ok($usedSignature($delayed) !== $usedSignature(str_replace('state-a', 'state-b', $delayed))
    && $usedSignature($delayed) !== $sig($delayed) && $local['used_scripts'] === ['/t/f/code.js']
    && $local['used_hashes'] === [hash_file('sha256', ABSPATH . 't/f/code.js')] && !isset($external['used']),
    'used CSS signs delayed inline code and local files, rejects external dependencies');
$put = function ($used) use (&$pu, $cf, $usedSignature) { return file_put_contents($cf, json_encode(['version' => 2, 'path' => '/used/', 'signature' => $usedSignature($pu), 'fonts' => [], 'backgrounds' => [],
    'sheets' => [['href' => '/t/css/a.css', 'css' => '.a{color:red}'], ['href' => '/t/css/b.css', 'css' => '']], 'assets_version' => 1, 'used_version' => 2, 'used' => $used])); };
$put([$h1, str_repeat('b', 32)]);
$o = $critical($pu, ['critical_css' => 1, 'used_css' => 1]);
$ok(strpos($o, '<link id="s1" rel="stylesheet" href="/openspeed-used/' . $h1 . '.css" data-href="/x.css" media="print"') !== false
    && strpos($o, '<noscript><link id="s1" rel="stylesheet" href="/t/css/a.css" data-href="/x.css"></noscript>') !== false
    && strpos($o, '<link id="s2" rel="stylesheet" href="/t/css/b.css" media="print"') !== false && substr_count($o, '/openspeed-used/') === 1,
    'used CSS: the deferred sheet points to the used CSS (only the real href; data-href stays); <noscript> keeps the full one; a missing file: the full one');
$ok(strpos($critical($pu, ['critical_css' => 1]), '/openspeed-used/') === false, 'used CSS: option off: no change');
$put(['../../pages/x', 5]);
$ok(strpos($critical($pu, ['critical_css' => 1, 'used_css' => 1]), '/openspeed-used/') === false, 'used CSS: a name that is not a hash: the full one');
$put([$h1]);
$o = $critical($pu, ['critical_css' => 1, 'used_css' => 1]);
$ok(strpos($o, 'href="/openspeed-used/' . $h1 . '.css"') !== false && strpos($o, 'href="/t/css/b.css" media="print"') !== false, 'used CSS: a list shorter than the sheets: those without an item stay full');
$_GET['openspeed-nocritical'] = '1';
$mkr = fn($o) => preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->#', $o, $x) ? json_decode(base64_decode($x[1]), true) : [];
$ok(($mkr($critical($pu, ['critical_css' => 1, 'used_css' => 1]))['used'] ?? null) === true && ($mkr($critical($pu, ['critical_css' => 1, 'used_css' => 1]))['keep'] ?? null) === ['recaptcha'] && !isset($mkr($critical($pu, ['critical_css' => 1]))['used'])
    && !isset($mkr($critical($pu, ['used_css' => 1, 'preload_fonts' => 1]))['used']), 'used CSS: the marker asks for it only with the option and the critical CSS on');
unset($_GET['openspeed-nocritical']);
// href by the reader's offsets; "href=" in another attribute does not count; glued attribute; SRI stays full.
$pu = $page('<link id="s1" rel="stylesheet" title="Theme href=abc" href="/t/css/a.css"><link id="s2" rel="stylesheet"href="/t/css/b.css" integrity="sha384-x">', '<p class="a">x</p>');
$put([$h1, $h1]);
$o = $critical($pu, ['critical_css' => 1, 'used_css' => 1]);
$ok(strpos($o, '<link id="s1" rel="stylesheet" title="Theme href=abc" href="/openspeed-used/' . $h1 . '.css" media="print"') !== false
    && strpos($o, '<link id="s2" rel="stylesheet"href="/t/css/b.css" integrity="sha384-x" media="print"') !== false && substr_count($o, '/openspeed-used/') === 1,
    'used CSS: the real href changes (not the title text); a <link> with integrity (SRI) keeps the full sheet');
$pu = $page('<link id="s1" rel="stylesheet"href="/t/css/a.css"><link id="s2" rel="stylesheet" href="/t/css/b.css">', '<p class="a">x</p>');
$put([$h1, null]);
$legacy = json_decode(file_get_contents($cf), true);
unset($legacy['used_version']);
file_put_contents($cf, json_encode($legacy));
$ok(strpos($critical($pu, ['critical_css' => 1, 'used_css' => 1]), '/openspeed-used/') === false, 'legacy used CSS stays full until regenerated');
$put([$h1, null]);
$ok(strpos($critical($pu, ['critical_css' => 1, 'used_css' => 1]), '<link id="s1" rel="stylesheet"href="/openspeed-used/' . $h1 . '.css" media="print"') !== false,
    'used CSS: an href glued to the previous attribute changes too');
@unlink($cf);
@unlink(OPENSPEED_DATA_DIR . "/critical/used/$h1.css");

// ---- Link prefetch and preconnect ----
$pl = $m('preload_links');
$c = $page('', '<script>var s="</body>";</script><a href="/x/">x</a>');
$o = $pl($c);
$ok(substr_count($o, 'data-openspeed-prefetch') === 1 && preg_match('#data-openspeed-nodelay data-openspeed-prefetch>.*</script></body></html>$#s', $o) && strpos($o, 'var s="</body>";</script><a') !== false
    && $pl($o) === $o && $pl('<html><body><a href="/x/">x</a>') === '<html><body><a href="/x/">x</a>',
    'prefetch: script before the real </body> (not the one in a string), once; without a real </body>, no change');
$pc = $m('preconnect');
$c = $page('<link rel="preconnect" href="https://have.test">', 'x');
$o = $pc($c, [['https://fonts.gstatic.com', true], ['https://site.test', false], ['javascript:alert(1)', false], ['https://have.test', false], ['https://a.test', false],
    ['https://b.test:8443', false], 'x', [5], ['https://c.test', false], ['https://d.test', false]]);
$ok(strpos($o, '<meta charset="utf-8"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin data-openspeed-preconnect><link rel="preconnect" href="https://a.test" data-openspeed-preconnect>'
    . '<link rel="preconnect" href="https://b.test:8443" data-openspeed-preconnect><link rel="preconnect" href="https://c.test" data-openspeed-preconnect><link rel="preconnect" href="https://have.test">') !== false
    && substr_count($o, 'data-openspeed-preconnect') === 4 && strpos($o, 'site.test"') === false && strpos($o, 'javascript') === false,
    'preconnect: after <meta charset>, at most 4, crossorigin for fonts; not this site, not one already there, not an invalid address');
$ok($pc($c, []) === $c && $pc('<html><body>x</body></html>', [['https://a.test', false]]) === '<html><body>x</body></html>', 'preconnect: empty list or no real <head>: no change');
$_SERVER['REQUEST_URI'] = '/pc/';
$pp = $page($A, '<p>x</p>');
$cf = $m('critical_file')('/pc/');
@mkdir(dirname($cf), 0777, true);
file_put_contents($cf, json_encode(['version' => 2, 'path' => '/pc/', 'signature' => $sig($pp), 'fonts' => [], 'backgrounds' => [],
    'sheets' => [['href' => '/t/css/a.css', 'css' => '.a{color:red}']], 'origins' => [['https://a.test', false]]]));
$ok(strpos($critical($pp, ['preconnect' => 1]), 'href="https://a.test" data-openspeed-preconnect') !== false && strpos($critical($pp, ['preconnect' => 1]), 'data-openspeed-critical>') === false
    && strpos($critical($pp, ['critical_css' => 1]), 'preconnect') === false, 'preconnect only (critical CSS off) uses the file; off, nothing');
$_GET['openspeed-nocritical'] = '1';
$mkp = $critical($pp, ['preconnect' => 1]);
$ok(preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->#', $mkp, $x) && ($j = json_decode(base64_decode($x[1]), true))['state'] === 'on' && ($j['preconnect'] ?? null) === true
    && preg_match('#<!--openspeed-critical ([A-Za-z0-9+/=]+)-->#', $critical($pp, ['critical_css' => 1]), $y) && !isset(json_decode(base64_decode($y[1]), true)['preconnect']),
    'preconnect: the marker asks for the third-party origins only with the option on');
unset($_GET['openspeed-nocritical']);

$with_comment = $pl($page('', '<!-- data-openspeed-prefetch -->'));
$ok(strpos($with_comment, '</script></body>') !== false && $pl($with_comment) === $with_comment, 'a comment containing the attribute still allows exactly one script');
$GLOBALS['test_filters']['openspeed_prefetch_nonce'] = 'nonce-for-test';
$nonce_html = $pl($page('', ''));
$ok(strpos($nonce_html, 'nonce="nonce-for-test"') !== false && strpos($nonce_html, '/terminar/') === false
    && strpos($nonce_html, hash('sha256', '/terminar')) !== false, 'CSP nonce and login exclusion without exposing the address');
unset($GLOBALS['test_filters']);
$GLOBALS['test_home'] = 'http://site.test';
$http = $pl($page('', '<a href="/public/">p</a><a href="/terminar/sub/">q</a>'));
preg_match('/ data-allowed-paths="([^"]*)"/', $http, $allow);
$ok(json_decode(html_entity_decode($allow[1] ?? '', ENT_QUOTES), true) === ['/public'],
    'plain HTTP fallback only includes the checked public path');
unset($GLOBALS['test_home']);
$hints = $pc($page('<link rel="preconnect" href="//font.test:443">', ''), [
    ['https://site.test:443', false], ['https://font.test', true], ['https://font.test', false],
    ['https://invalid.test:99999', true], ['https://[::1]:8443', false], ['https://xn--bcher-kva.test', false],
]);
$ok(substr_count($hints, 'data-openspeed-preconnect') === 3 && strpos($hints, 'href="https://font.test" crossorigin') !== false
    && strpos($hints, 'https://[::1]:8443') !== false && strpos($hints, 'https://xn--bcher-kva.test') !== false
    && strpos($hints, 'invalid.test') === false && strpos($hints, 'site.test') === false, 'canonical origin, valid port, IPv6 and anonymous mode for fonts');
$external = $page($A . '<link rel="stylesheet" href="https://cdn.test/theme.css">', '<p>x</p>');
file_put_contents($cf, json_encode(['version' => 2, 'path' => '/pc/', 'signature' => $sig($external),
    'origins_only' => true, 'origins' => [['https://cdn.test', false]]]));
$out = $m('critical')($external, ['preconnect' => 1, 'critical_css' => 1]);
$ok(strpos($out, 'data-openspeed-preconnect') !== false && strpos($out, 'href="/t/css/a.css">') !== false
    && strpos($out, 'data-openspeed-critical>') === false && $m('critical')($external, ['critical_css' => 1]) === $external, 'external sheet: an origins-only record can only produce preconnect hints');
@unlink($cf);

$t = microtime(true);
$read($g . ' ');
$ok((microtime(true) - $t) < 1.5, sprintf('%.1f MB page read in %d ms', strlen($g) / 1048576, (microtime(true) - $t) * 1000));

array_map('unlink', glob("$root/t/*/*"));
@rmdir("$root/t/css");
@rmdir("$root/t/f");
@rmdir("$root/t/i");
@rmdir("$root/t");
@rmdir($root);
if ($emitMenu) {
    $report = ob_get_clean();
    if ($fails) { fwrite(STDERR, $report); exit(1); }
    echo $menuFixture;
    exit(0);
}
echo "failures: $fails\n";
exit($fails ? 1 : 0);
