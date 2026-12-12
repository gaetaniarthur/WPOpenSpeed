<?php
/**
 * WP OpenSpeed minifier: writes minified copies of the site's CSS and JS files.
 *
 * It runs OUTSIDE PHP-FPM, from the command line, as its own unprivileged user (never root, never the web server user),
 * started by server/bin/wp-openspeed-minify:
 *   php -d disable_functions= wp-openspeed-minify.php <WordPress root> --esbuild=<binary> [--out=/var/lib/wp-openspeed]
 *       [--force] [--no-js] [--no-css]
 *
 * Isolated publication: the output is a folder outside the WordPress tree. Its root belongs to root and nobody else can
 * write to it; inside, "public/" (the copies, served read-only by nginx at /openspeed-min/) and "manifest/" (manifest
 * and lock, never served) belong to the minifier user. The web server user cannot write anywhere in that chain, so it
 * can neither swap a folder for a symlink nor a copy for code of its own. WordPress only READS the manifest and swaps
 * the URL in the HTML.
 *
 * Versions: each copy has the hash of its content in the file name (public/<dir>/<name>.<hash>.css). A version that
 * stops being current (the original changed, was deleted or became ineligible) stays on disk for 48 h, because cached
 * HTML and CDN edges may still ask for it; then it is removed. The URL of a version never serves other content.
 * Changes are detected by content (sha256 of the original on every run), not only size and dates.
 *
 * CSS and JS go through esbuild (a real parser) with a conservative target (Chrome 58, Edge 18, Firefox 57,
 * Safari/iOS 11). Left as the original: .min files, files over 1 MB, symlinks, whatever esbuild rejects or warns about,
 * CSS whose relative paths cannot be resolved with certainty, JS that computes its own address (currentScript,
 * import(), import.meta, webpack) and copies that would not be smaller than the original.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = rtrim($argv[1] ?? '', '/');
if ($root === '' || !is_file("$root/wp-load.php")) {
    fwrite(STDERR, "usage: php wp-openspeed-minify.php <WordPress root> --esbuild=<binary> [--out=] [--force] [--no-js] [--no-css]\n");
    exit(2);
}
$opt = ['esbuild' => null, 'out' => '/var/lib/wp-openspeed', 'base' => ''];
foreach ($argv as $a) {
    if (preg_match('/^--(esbuild|out|base)=(.*)$/s', $a, $m)) { $opt[$m[1]] = $m[2]; }
}
$force = in_array('--force', $argv, true);
$noJs = in_array('--no-js', $argv, true);
$noCss = in_array('--no-css', $argv, true);
// WordPress at the root of the domain only: nginx serves /openspeed-min/ at the root and CSS paths are resolved from
// there. In a subfolder the plugin turns minification off; here, a non-empty --base is refused (not tested).
$base = rtrim($opt['base'], '/');
if ($base !== '') { fail('--base is not supported: minification only works for WordPress at the root of the domain'); }
$esbuild = $opt['esbuild'];
if ($esbuild === null || !is_file($esbuild) || !is_executable($esbuild)) { fail('missing --esbuild=<executable binary>'); }

$me = function_exists('posix_geteuid') ? posix_geteuid() : -1;
// Never root, and never the owner of the site files (usually the web server user).
$siteOwner = @fileowner("$root/wp-content");
if ($me === 0 || ($siteOwner !== false && $me === $siteOwner)) {
    fail('do not run as root nor as the owner of the site files (use the minifier user)');
}

// Publication chain: root of the output owned by root and not writable by group/others; public/ and manifest/ ours.
$out = rtrim($opt['out'], '/');
check_dir($out, 0, $me);
$pub = "$out/public";
$state = "$out/manifest";
check_dir($pub, $me, $me);
check_dir($state, $me, $me);

$lock = fopen("$state/.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fwrite(STDERR, "wp-openspeed-minify: another run is in progress\n"); exit(3); }

const MAX_BYTES = 1048576;
const GRACE = 172800;   // 48 h
const SOURCES = ['wp-content/themes', 'wp-content/plugins', 'wp-includes', 'wp-content/uploads/elementor'];
const JS_OWN_ADDRESS = '/\bcurrentScript\b|\bimport\s*\(|\bimport\.meta\b|__webpack_require__|webpackChunk|__webpack_public_path__/';
$rootReal = realpath($root) ?: $root;

$manFile = "$state/manifest.json";
$prevMan = is_file($manFile) ? (json_decode((string) file_get_contents($manFile), true) ?: []) : [];
$before = ($prevMan['version'] ?? 0) === 1 && ($prevMan['base'] ?? null) === $base ? ($prevMan['files'] ?? []) : [];
$old = ($prevMan['version'] ?? 0) === 1 ? ($prevMan['old'] ?? []) : [];
$new = [];
$st = ['made' => 0, 'kept' => 0, 'skipped' => 0, 'errors' => 0, 'no_gain' => 0, 'rejected' => 0,
    'own_address' => 0, 'uncertain_path' => 0, 'placeholders' => 0];
$now = time();
$retire = function (string $rel) use (&$before, &$old, $now) {
    if (isset($before[$rel]['file'])) { $old[$before[$rel]['file']] = $old[$before[$rel]['file']] ?? $now; }
};

foreach (SOURCES as $source) {
    if (!is_dir("$root/$source")) { continue; }
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator("$root/$source", FilesystemIterator::SKIP_DOTS),
        fn($f) => !$f->isLink() && !($f->isDir() && in_array($f->getFilename(), ['node_modules', '.git'], true))
    ));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) { continue; }
        $name = $f->getFilename();
        if (!preg_match('/\.(css|js)$/i', $name, $m) || preg_match('/[.-]min\.(css|js)$/i', $name)) { continue; }
        $type = strtolower($m[1]);
        if (($type === 'js' && $noJs) || ($type === 'css' && $noCss)) { continue; }
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if (strpos($rel, '..') !== false || !preg_match('#^[A-Za-z0-9._/@+~-]+$#', $rel)) { $st['skipped']++; continue; }
        if ($f->getSize() === 0 || $f->getSize() > MAX_BYTES) { $retire($rel); $st['skipped']++; continue; }
        try {
            // The file may have become a symlink after the listing: only read what is still inside the root.
            $real = realpath($f->getPathname());
            if ($real === false || strpos($real, $rootReal . '/') !== 0) { $retire($rel); $st['skipped']++; continue; }
            clearstatcache(true, $real);
            $s = stat($real);
            $src = (string) file_get_contents($real);
            $fh = substr(hash('sha256', $src), 0, 32);
            $signature = $s['size'] . ':' . $s['mtime'] . ':' . $s['ctime'];
            $prev = $before[$rel] ?? null;
            if (!$force && $prev && ($prev['fh'] ?? '') === $fh && valid_output($pub, $prev)) {
                $new[$rel] = ['source' => $signature] + $prev;   // same content: only size/dates are updated
                $st['kept']++;
                continue;
            }
            $result = $type === 'css' ? process_css($src, $rel, $base, $esbuild, $st) : process_js($src, $esbuild, $st);
            if ($result === null) { $retire($rel); continue; }
            if (strlen($result) >= strlen($src)) { $retire($rel); $st['no_gain']++; continue; }
            $h = substr(hash('sha256', $result), 0, 12);
            $dir = dirname($rel);
            $file = ($dir === '.' ? '' : "$dir/") . substr($name, 0, -strlen($type) - 1) . ".$h.$type";
            write_once("$pub/$file", $result);
            if ($prev && ($prev['file'] ?? '') !== $file) { $retire($rel); }
            unset($old[$file]);
            $new[$rel] = ['source' => $signature, 'fh' => $fh, 'file' => $file, 'before' => strlen($src), 'after' => strlen($result)];
            $st['made']++;
        } catch (\Throwable $e) {
            $retire($rel);
            $st['errors']++;
            fwrite(STDERR, "error in $rel: " . $e->getMessage() . "\n");
        }
    }
}

// Originals that are gone: their version becomes old. Old versions leave after the grace period (unless current).
foreach (array_diff_key($before, $new) as $rel => $_) { $retire($rel); }
$inUse = array_flip(array_column($new, 'file'));
foreach ($old as $file => $since) {
    if (isset($inUse[$file])) { unset($old[$file]); continue; }
    if ($now - (int) $since >= GRACE) { remove_file("$pub/$file"); unset($old[$file]); }
}

$tb = 0; $ta = 0; $css = 0; $js = 0;
foreach ($new as $rel => $v) { $tb += $v['before']; $ta += $v['after']; substr($rel, -4) === '.css' ? $css++ : $js++; }
// Manifest last, after every copy is written.
write_file($manFile, json_encode([
    'version' => 1, 'generated' => gmdate('c'), 'base' => $base, 'no_js' => $noJs, 'no_css' => $noCss,
    'summary' => ['css' => $css, 'js' => $js, 'before' => $tb, 'after' => $ta] + $st,
    'files' => $new, 'old' => $old,
], JSON_UNESCAPED_SLASHES));

printf("wp-openspeed-minify: %d made, %d kept, %d no gain, %d rejected by esbuild, %d JS with own address, %d CSS with uncertain paths, %d skipped, %d errors, %d Elementor placeholders removed; %d CSS + %d JS, %s KB -> %s KB; %d old versions kept\n",
    $st['made'], $st['kept'], $st['no_gain'], $st['rejected'], $st['own_address'], $st['uncertain_path'], $st['skipped'],
    $st['errors'], $st['placeholders'], $css, $js, number_format($tb / 1024), number_format($ta / 1024), count($old));
flock($lock, LOCK_UN);
exit($st['errors'] > 0 ? 1 : 0);

// ---------------------------------------------------------------------------------------------------------------------

function fail(string $msg): void { fwrite(STDERR, "wp-openspeed-minify: $msg\n"); exit(2); }

/** The folder exists, is not a symlink, has the expected owner and nobody but the owner can write to it. */
function check_dir(string $p, int $owner, int $me): void {
    if (is_link($p) || !is_dir($p)) { fail("$p is not a folder (or is a symlink); run: wp-openspeed-minify prepare"); }
    $s = stat($p);
    if ($me >= 0 && $s['uid'] !== $owner) { fail("$p should belong to uid $owner (it belongs to uid {$s['uid']}); run: wp-openspeed-minify prepare"); }
    if ($s['mode'] & 0022) { fail(sprintf('%s is writable by group or others (%o)', $p, $s['mode'] & 0777)); }
}

/** Atomic write (temporary file in the same folder + rename), 0644, creating folders (0755), refusing symlinks. */
function write_file(string $dest, string $content): void {
    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) { throw new RuntimeException("could not create $dir"); }
    if (is_link($dir) || is_link($dest)) { throw new RuntimeException("symlink at $dest"); }
    $tmp = $dest . '.tmp' . getmypid();
    if (file_put_contents($tmp, $content) !== strlen($content)) { @unlink($tmp); throw new RuntimeException("could not write $tmp"); }
    chmod($tmp, 0644);
    if (!rename($tmp, $dest)) { @unlink($tmp); throw new RuntimeException("could not move $tmp"); }
}

function valid_output(string $pub, array $entry): bool {
    $file = $entry['file'] ?? '';
    if (!is_string($file) || strpos($file, '..') !== false || !preg_match('/\.([a-f0-9]{12})\.(?:css|js)$/D', $file, $match)) { return false; }
    $path = "$pub/$file";
    return !is_link($path) && is_file($path) && ($entry['after'] ?? 0) > 0
        && @filesize($path) === $entry['after'] && substr((string) @hash_file('sha256', $path), 0, 12) === $match[1];
}

function write_once(string $dest, string $content): void {
    if (is_file($dest) && !is_link($dest) && @filesize($dest) === strlen($content)
        && @hash_file('sha256', $dest) === hash('sha256', $content)) { return; }
    write_file($dest, $content);
}

function remove_file(string $f): void {
    if (is_file($f) && !is_link($f)) { @unlink($f); }
}

function process_js(string $src, string $esbuild, array &$st): ?string {
    if (preg_match(JS_OWN_ADDRESS, $src)) { $st['own_address']++; return null; }
    $r = esbuild($esbuild, $src, 'js');
    if ($r === null) { $st['rejected']++; }
    return $r;
}

function process_css(string $src, string $rel, string $base, string $esbuild, array &$st): ?string {
    // Elementor placeholders ("text-align:{{VALUE}}") and empty rules without a selector ("}{}") are invalid and the
    // browser drops them; esbuild, facing them, glues the next rule into a bogus selector. They are removed first,
    // outside strings and comments.
    [$masked, $guard] = mask_css($src);
    $clean = preg_replace('/(?<=[{;])\s*-?[A-Za-z][\w-]*\s*:[^;{}\x01]*\{\{[A-Z_]+\}\}(?:[^;{}\x01]|\{\{[A-Z_]+\}\})*(?:;|(?=\}))/', '', $masked, -1, $n1);
    $clean = is_string($clean) ? preg_replace('/(?<=\})\s*\{\s*\}|^\s*\{\s*\}/', '', $clean, -1, $n2) : null;
    if (!is_string($clean)) { $st['errors']++; return null; }
    $st['placeholders'] += $n1 + $n2;
    $min = esbuild($esbuild, unmask($clean, $guard), 'css');
    if ($min === null) { $st['rejected']++; return null; }
    $r = css_paths_from_root($min, $base . '/' . dirname($rel));
    if ($r === null) { $st['uncertain_path']++; }
    return $r;
}

/** Replaces CSS strings and comments with \x01N\x01 marks (so that no regex touches text). */
function mask_css(string $css): array {
    $guard = [];
    $m = preg_replace_callback('#"(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|/\*.*?\*/#s', function ($x) use (&$guard) {
        $guard[] = $x[0];
        return "\x01" . (count($guard) - 1) . "\x01";
    }, str_replace("\x01", '', $css));
    return [is_string($m) ? $m : $css, $guard];
}

function unmask(string $css, array $guard): string {
    return preg_replace_callback('/\x01(\d+)\x01/', fn($x) => $guard[(int) $x[1]], $css);
}

/**
 * Relative paths in the CSS become paths from the site root: url(...), @import "..." and the image of each candidate of
 * image-set()/-webkit-image-set(). Nothing else changes. Returns null when a path cannot be resolved with certainty
 * (image-set nested too deep, url with an unexpected mark).
 */
function css_paths_from_root(string $css, string $publicDir): ?string {
    [$m, $guard] = mask_css($css);
    $abs = function (string $u) use ($publicDir): string {
        if ($u === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|/|\#)#i', $u)) { return $u; }
        $parts = explode('/', rtrim($publicDir, '/'));
        foreach (explode('/', $u) as $p) {
            if ($p === '..') { if (count($parts) > 1) { array_pop($parts); } }
            elseif ($p !== '.') { $parts[] = $p; }
        }
        return implode('/', $parts);
    };
    $str = function (string $mark) use (&$guard, $abs): string {   // \x01N\x01 mark of a string: resolve its content
        $i = (int) trim($mark, "\x01");
        $s = $guard[$i];
        if ($s[0] === '/') { return $mark; }                       // comment
        $q = $s[0];
        $guard[$i] = $q . $abs(substr($s, 1, -1)) . $q;
        return $mark;
    };
    // url( "..." ) / url(...)
    $m = preg_replace_callback('/url\(\s*(\x01\d+\x01|[^)\s\x01]*)\s*\)/i', function ($x) use ($str, $abs) {
        return $x[1] !== '' && $x[1][0] === "\x01" ? 'url(' . $str($x[1]) . ')' : 'url(' . $abs($x[1]) . ')';
    }, $m);
    if (!is_string($m) || preg_match('/url\(/i', preg_replace('/url\(\s*(\x01\d+\x01|[^)\s\x01]*)\s*\)/i', '', $m))) { return null; }
    // @import "..." (esbuild writes it without a space: @import"x.css"); the rest of the rule (media, layer) stays.
    $m = preg_replace_callback('/@import\s*(\x01\d+\x01)/i', fn($x) => '@import ' . $str($x[1]), $m);
    // image-set("a.avif" type("image/avif") 1x, url(b.png) 2x): in each candidate only the image (the leading text) is a
    // path; type("..."), 1x/2x and the rest stay. url() was resolved above. Nesting beyond one level: original.
    $total = preg_match_all('/image-set\(/i', $m);
    $done = 0;
    $m = preg_replace_callback('/image-set\(((?:[^()]|\([^()]*\))*)\)/i', function ($x) use ($str, &$done) {
        $done++;
        $cands = [];
        $level = 0;
        $cur = '';
        foreach (str_split($x[1]) as $c) {   // split on top-level commas (strings are masked)
            if ($c === '(') { $level++; } elseif ($c === ')') { $level--; }
            if ($c === ',' && $level === 0) { $cands[] = $cur; $cur = ''; continue; }
            $cur .= $c;
        }
        $cands[] = $cur;
        foreach ($cands as $k => $cand) {
            $cands[$k] = preg_replace_callback('/^(\s*)(\x01\d+\x01)/', fn($y) => $y[1] . $str($y[2]), $cand);
        }
        return 'image-set(' . implode(',', $cands) . ')';
    }, $m);
    if (!is_string($m) || $done !== $total) { return null; }
    return unmask($m, $guard);
}

/**
 * Minifies with esbuild (input and output through pipes). Returns null when esbuild rejects the input (JSX, invalid
 * syntax) or warns about the CSS: the original then stays without a copy. License comments (starting with
 * slash-star-bang) are kept. Without bundling, esbuild does not rename the global scope of a script.
 */
function esbuild(string $bin, string $src, string $loader): ?string {
    $p = proc_open([$bin, '--minify', '--loader=' . $loader, '--log-level=warning', '--charset=utf8',
        '--target=chrome58,edge18,firefox57,safari11,ios11'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return null; }
    // esbuild reads the whole input before writing: writing everything first and then reading does not block.
    fwrite($pipes[0], $src);
    fclose($pipes[0]);
    $outText = stream_get_contents($pipes[1]);
    $warn = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($p);
    if ($rc !== 0 || $outText === false || trim($outText) === '' || ($loader === 'css' && trim((string) $warn) !== '')) { return null; }
    return $outText;
}
