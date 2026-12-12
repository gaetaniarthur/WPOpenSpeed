"""Cloudflare option and purge integration through the local Docker lab. No real API calls.
Run after up.sh in a disposable WordPress lab.
"""
import hashlib
import html
import http.client
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tempfile
import time
import urllib.parse

LAB = Path(__file__).resolve().parent
PROJECT = 'openspeed-lab'
PORT = 8090
SITE = 'http://localhost:' + str(PORT)
HOST = 'localhost:' + str(PORT)
PREFIX = 'openspeed'
OPTION = 'openspeed_options'
ENABLED = 'cloudflare_html_cache'
ZONE_FIELD = 'cloudflare_zone_id'
TTL = 'cloudflare_ttl'
CRITICAL = 'critical_css'
MARKER_PARAM = 'openspeed-nocritical'
DATA = '/var/lib/wp-openspeed/critical'
QUEUE = '/var/www/html/wp-content/uploads/wp-openspeed'
STATE = QUEUE + '/edge-queue.json'
CACHE = 'x-openspeed-cache'
PANEL = '/wp-admin/admin.php?page=wp-openspeed'
ACTION = 'openspeed_cloudflare'
CLASS = 'OpenSpeed_Cloudflare'
ZONE = 'f' * 32
FIX = '/tmp/item115-lab'
MU = '/var/www/html/wp-content/mu-plugins/edge-integration-fixture.php'
THEME = '/var/www/html/wp-content/themes/edge-integration-test'
API_PATH = '/client/v4/zones/' + ZONE + '/purge_cache'
os.environ['MSYS_NO_PATHCONV'] = '1'
RESULTS = []
MOCK = r"""<?php
// Loaded only in the local lab. Intercept the fixed production endpoint before WordPress opens a connection.
define('OPENSPEED_CF_TOKEN', trim(file_get_contents('/tmp/item115-lab/bearer')));
if (!defined('DISABLE_WP_CRON')) {
    define('DISABLE_WP_CRON', true);
}
if (!defined('WP_HTTP_BLOCK_EXTERNAL')) {
    define('WP_HTTP_BLOCK_EXTERNAL', true);
}
if (!defined('WP_ACCESSIBLE_HOSTS')) {
    define('WP_ACCESSIBLE_HOSTS', 'wordpress');
}
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (strpos($url, 'https://api.cloudflare.com/') === 0) {
        return wp_remote_post('http://wordpress:8765' . wp_parse_url($url, PHP_URL_PATH), $args);
    }
    return $pre;
}, PHP_INT_MIN, 3);
add_action('init', static function () {
    if (($_SERVER['REQUEST_URI'] ?? '') === '/edge-early-response/') {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<html><head></head><body>Early response</body></html>';
        exit;
    }
}, 5);
add_action('template_redirect', static function () {
    $slug = get_post_field('post_name');
    if ($slug === 'edge-article') { header('X-Fixture-Render: ' . wp_generate_uuid4()); }
    if ($slug === 'edge-private') { define('DONOTCACHEPAGE', true); }
    if ($slug === 'edge-cookie') { setcookie('fixture_session', 'fixture'); }
    if ($slug === 'edge-vary') { header('Vary: Accept-Language'); }
    if ($slug === 'edge-csp') { header("Content-Security-Policy: script-src 'nonce-fixture'"); }
}, 20);
if (!function_exists('is_cart')) {
    function is_cart() { return is_page('edge-cart'); }
}

"""
ROUTER = r"""<?php
$dir = '/tmp/item115-lab/';
$expected = trim(file_get_contents($dir . 'bearer'));
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$valid = hash_equals('Bearer ' . $expected, $auth);
$mode = (int) @file_get_contents($dir . 'mode');
$call = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'body' => json_decode(file_get_contents('php://input'), true),
    'authorization' => ['scheme' => strtok($auth, ' '), 'matched' => $valid],
    'mode' => $mode,
];
$observe = json_decode((string) @file_get_contents($dir . 'observe'), true);
if ($observe) {
    $context = stream_context_create(['http' => ['timeout' => 2, 'header' => [
        'Host: ' . $observe['host'], 'X-Forwarded-Proto: ' . $observe['scheme'],
    ]]]);
    $body = (string) @file_get_contents('http://nginx/edge-article/', false, $context);
    $call['origin_fresh'] = strpos($body, 'changed-4') !== false;
}
file_put_contents($dir . 'calls', json_encode($call) . "\n", FILE_APPEND | LOCK_EX);
if ($mode === 408) {
    sleep(5);
}
if ($mode === 429) {
    header('Retry-After: 240');
}
$status = !$valid || $mode === 403 ? 403 : ($mode === 408 ? 200 : $mode);
http_response_code($status);
header('Content-Type: application/json');
echo json_encode(['success' => $status === 200, 'errors' => $status === 200 ? [] : [['message' => $expected]]]);
"""
TEMPLATE = r"""<?php
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="<?php echo esc_url(get_stylesheet_uri()); ?>"></head><body>
<main class="edge">fixture <?php echo is_user_logged_in() ? 'logged-in' : 'anonymous'; ?>
<?php if (have_posts()) { while (have_posts()) { the_post(); the_title('<h1>', '</h1>'); the_content(); } } ?>
<?php if (is_page('edge-nonce')) { echo '<input type="hidden" name="_wpnonce" value="fixture">'; } ?>
<?php if (is_page('edge-asset')) { echo '<link rel="stylesheet" href="/openspeed-used/fixture.css">'; } ?>
</main></body></html>
"""


def run(command, **kwargs):
    result = subprocess.run(command, cwd=LAB, capture_output=True, text=True, encoding='utf-8', errors='replace', **kwargs)
    if result.returncode:
        raise RuntimeError(f'{command[0]} failed ({result.returncode}): {result.stderr[:150]}')
    return result.stdout.strip()


def docker(*args, **kwargs):
    return run(['docker', 'compose', '-p', PROJECT, *args], **kwargs)


def php(*args, service='wordpress', user='33:33'):
    return docker('exec', '-T', '-u', user, service, *args)


def wp(*args):
    return php('wp', *args, service='cli')


def shell(line, *args, user='33:33'):
    return php('sh', '-c', line, 'sh', *args, user=user)


def copy(src, dst, service='wordpress'):
    docker('cp', str(src), service + ':' + dst)


def check(condition, label):
    RESULTS.append((bool(condition), label))
    print(('PASS ' if condition else 'FAIL ') + label, flush=True)


def req(path, *, headers=None, method='GET', data=None):
    connection = http.client.HTTPConnection('127.0.0.1', PORT, timeout=20)
    send = {'Host': HOST, 'X-Forwarded-Proto': SITE.split(':')[0], 'X-Forwarded-Host': HOST}
    send.update(headers or {})
    if data is not None:
        send['Content-Type'] = 'application/x-www-form-urlencoded'
        data = urllib.parse.urlencode(data)
    try:
        connection.request(method, path, body=data, headers=send)
        response = connection.getresponse()
        return response.status, {k.lower(): v for k, v in response.getheaders()}, response.read()
    finally:
        connection.close()


def edge(response, ttl=2592000):
    code, fields, _ = response
    return code == 200 and fields.get('cache-control') == f'public, max-age=0, s-maxage={ttl}' \
        and fields.get('cloudflare-cdn-cache-control') == f'public, max-age={ttl}'


def calls():
    return [json.loads(x) for x in shell('cat "$1/calls"', FIX).splitlines()]


def queue():
    return json.loads(shell('cat "$1" 2>/dev/null || printf "{}"', STATE))


def due():
    wp('eval', '$f=' + repr(STATE) + '; if (is_file($f)) { $s=json_decode(file_get_contents($f),true);'
       'foreach ($s["jobs"] ?? [] as $k=>$j) { $s["jobs"][$k]["next"]=time()-1; }'
       'file_put_contents($f, wp_json_encode($s)); }')


def tick(now=True):
    if now:
        due()
    wp('eval', 'do_action(' + repr(PREFIX + '_cf_purge') + ');')


def drain():
    for _ in range(12):
        if not queue().get('jobs'):
            return
        tick()
    raise RuntimeError('Queue did not drain in twelve ticks')


def settings(enabled=False, ttl=2592000):
    return {CRITICAL: 1, ENABLED: int(enabled), TTL: ttl, ZONE_FIELD: ZONE,
            'minificar_css': 0, 'minificar_js': 0, 'minify_css': 0, 'minify_js': 0}


def options(enabled=False, ttl=2592000):
    wp('option', 'update', OPTION, json.dumps(settings(enabled, ttl)), '--format=json')


def pages(*slugs):
    ids = []
    for slug in slugs:
        post_type = 'post' if slug in ('edge-article', 'edge-scheduled') else 'page'
        ids.append(int(wp('post', 'create', '--post_title=' + slug, '--post_name=' + slug,
                          '--post_content=fixture', '--post_type=' + post_type,
                          '--post_status=publish', '--porcelain')))
    return ids


def cookies(user_id=None):
    user = 'get_userdata(' + str(int(user_id)) + ')' if user_id is not None else 'get_users(["role"=>"administrator","number"=>1])[0]'
    return json.loads(wp('eval', '$u=' + user + ''';
        $t=time()+600; $s=WP_Session_Tokens::get_instance($u->ID)->create($t); $c=[];
        foreach (["logged_in"=>LOGGED_IN_COOKIE,"auth"=>AUTH_COOKIE,"secure_auth"=>SECURE_AUTH_COOKIE] as $scheme=>$name)
            $c[]=$name."=".wp_generate_auth_cookie($u->ID,$t,$scheme,$s);
        echo wp_json_encode(["Cookie"=>implode("; ",$c)]);'''))


def generate(*paths):
    php('bash', '/opt/repo/server/bin/wp-openspeed-critical', 'generate', '--force',
        *('--page=' + p for p in paths), service='tools', user='root')


def critical_json(path):
    name = hashlib.sha256(path.encode()).hexdigest()[:32] + '.json'
    return json.loads(php('cat', DATA + '/pages/' + name))


def setup(temp):
    shell('test ! -e "$1/edge-queue.json" && test ! -e "$1/edge-epoch" && test ! -e "$2/worker"', QUEUE, FIX)
    fixture = temp / 'fixture.php'
    fixture.write_text(MOCK, encoding='utf-8')
    router = temp / 'router.php'
    router.write_text(ROUTER, encoding='utf-8')
    bearer = temp / 'bearer'
    token = secrets.token_hex(28)
    bearer.write_text(token, encoding='ascii')
    index = temp / 'index.php'
    index.write_text(TEMPLATE, encoding='utf-8')
    style = temp / 'style.css'
    style.write_text('/* Theme Name: Edge Integration */\n.edge { color: green; }\n', encoding='utf-8')
    shell('mkdir -p "$1" "$2"; chown 33:33 "$1" "$2"; chmod 700 "$1"', FIX, THEME, user='root')
    copy(index, THEME + '/index.php')
    copy(style, THEME + '/style.css')
    for service in ('wordpress', 'cli'):
        php('sh', '-c', 'mkdir -p "$1"; chown 33:33 "$1"; chmod 700 "$1"', 'sh', FIX, service=service, user='root')
        copy(bearer, FIX + '/bearer', service)
        php('sh', '-c', 'chown 33:33 "$1/bearer"; chmod 600 "$1/bearer"', 'sh', FIX, service=service, user='root')
    copy(router, FIX + '/router.php')
    shell('umask 077; : > "$1/calls"; printf 200 > "$1/mode"', FIX)
    docker('exec', '-d', '-u', '33:33', 'wordpress', 'sh', '-c',
           'php -S 0.0.0.0:8765 "$1/router.php" >/dev/null 2>&1 & echo "$!" > "$1/worker"; wait', 'sh', FIX)
    copy(fixture, MU)
    assert wp('eval', 'echo defined("OPENSPEED_CF_TOKEN") ? "fixture-ready" : "missing";') == 'fixture-ready'
    return token


def check_head_cache(article):
    cold = [req(article, method='HEAD') for _ in range(2)]
    check(all(r[0] == 200 and r[1].get(CACHE) == 'MISS' and not r[2] for r in cold),
          'two cold HEAD requests leave the GET key empty')
    first, second = req(article), req(article)
    check(edge(first) and edge(second) and first[1].get(CACHE) == 'MISS' and second[1].get(CACHE) == 'HIT'
          and b'anonymous' in first[2] and second[2] == first[2],
          'GET after cold HEAD stores the full HTML and the PHP TTL')
    head = req(article, method='HEAD')
    render = second[1].get('x-fixture-render')
    check(edge(head) and not head[2] and head[1].get(CACHE) == 'HIT'
          and render and head[1].get('x-fixture-render') == render,
          'warm HEAD uses the GET response headers without a body')
    for method in ('GET', 'HEAD'):
        for label, path, headers in [('cookie', article, {'Cookie': 'comment_author_case=fixture'}),
                                     ('query', article + '?sample=1', {})]:
            response = req(path, method=method, headers=headers)
            check(response[0] == 200 and response[1].get(CACHE) == 'BYPASS',
                  f'{method} bypasses the shared key for a {label}')
    return second


def test(ids):
    post, nonce_id, asset_id, private_id, cart_id, cookie_id, vary_id, csp_id, g1, g2, g3 = ids
    article = '/edge-article/'
    options()
    generation = ['/edge-one/', '/edge-two/', '/edge-three/']
    off = req(article)
    check(off[0] == 200 and 'cloudflare-cdn-cache-control' not in off[1] and not calls(),
          'off: no new header and no API traffic')
    for method in ('GET', 'HEAD'):
        session = req(article, method=method, headers={'Cookie': 'wp_woocommerce_session_case=fixture'})
        check(session[0] == 200 and session[1].get(CACHE) == 'BYPASS',
              f'off: {method} with a WooCommerce session bypasses the page cache')

    options(True)
    second = check_head_cache(article)
    auth = cookies()
    logged = req(article, headers=auth)
    check(logged[0] == 200 and not edge(logged) and b'logged-in' in logged[2]
          and logged[1].get(CACHE) != 'HIT' and b'anonymous' in second[2],
          'nginx never gives a cookie-authenticated visitor the cached anonymous variant')
    for label, path, headers, method in [
        ('comment cookie', article, {'Cookie': 'comment_author_case=fixture'}, 'GET'),
        ('WooCommerce cookie', article, {'Cookie': 'wp_woocommerce_session_case=fixture'}, 'GET'),
        ('unknown session cookie', article, {'Cookie': 'session=fixture'}, 'GET'),
        ('Authorization', article, {'Authorization': 'Basic Zml4dHVyZQ=='}, 'GET'),
        ('Origin request header', article, {'Origin': 'https://fixture.invalid'}, 'GET'),
        ('byte-range request', article, {'Range': 'bytes=0-16'}, 'GET'),
        ('forwarded host mismatch', article, {'X-Forwarded-Host': 'fixture.invalid'}, 'GET'),
        ('query string', article + '?utm_source=fixture', {}, 'GET'),
        ('search', '/?s=edge', {}, 'GET'),
        ('preview', f'/?p={post}&preview=true', auth, 'GET'),
        ('feed', '/feed/', {}, 'GET'),
        ('REST', '/wp-json/', {}, 'GET'),
        ('404', '/edge-not-found/', {}, 'GET'),
        ('wp-admin', '/wp-admin/', auth, 'GET'),
        ('wp-login', '/wp-login.php', {}, 'GET'),
        ('POST', article, {}, 'POST'),
        ('cart page', '/edge-cart/', {}, 'GET'),
        ('DONOTCACHEPAGE', '/edge-private/', {}, 'GET'),
        ('Set-Cookie', '/edge-cookie/', {}, 'GET'),
        ('Vary on language', '/edge-vary/', {}, 'GET'),
        ('CSP nonce', '/edge-csp/', {}, 'GET'),
    ]:
        response = req(path, headers=headers, method=method)
        check('s-maxage=' not in response[1].get('cache-control', '') and response[1].get(CACHE) != 'HIT',
              'excluded: ' + label)
    req('/edge-nonce/')
    nonce_page = req('/edge-nonce/')
    check(nonce_page[0] == 200 and not edge(nonce_page) and 's-maxage=' not in nonce_page[1].get('cache-control', '')
          and nonce_page[1].get(CACHE) == 'HIT', 'HTML nonce stays off the edge but keeps the nginx page cache')
    req('/edge-early-response/')
    early = req('/edge-early-response/')
    check(early[0] == 200 and not edge(early) and early[1].get(CACHE) != 'HIT',
          'an early 200 response cannot populate nginx or the edge')
    check(edge(req('/edge-asset/'), 86400), 'HTML with retired-on-disk copies caps the edge TTL at 24h')
    check(req('/wp-content/uploads/wp-openspeed/edge-epoch')[0] == 404, 'the nginx epoch is internal')
    check(not calls(), 'the option save and real visitor requests did not call the API')
    check(wp('eval', 'echo (int) (bool) wp_next_scheduled(' + repr(PREFIX + '_cf_purge') + ');') == '1',
          'a WordPress cron event is scheduled for the queue')
    drain()
    check(len(calls()) == 1 and calls()[0]['body'] == {'purge_everything': True}, 'option change queues one whole-zone purge')

    # Category changes and publication status must retain the old public URL as well as the new one.
    category = int(wp('term', 'create', 'category', 'Edge integration', '--slug=edge-integration', '--porcelain'))
    try:
        wp('post', 'term', 'set', str(post), 'category', str(category), '--by=id')
        wp('post', 'update', str(post), '--post_content=before5')
        drain()
        before = len(calls())
        req(article)
        check(b'before5' in req(article)[2], 'origin starts with the previous article after the preceding purge')
        for i in range(5):
            wp('post', 'update', str(post), '--post_content=changed-' + str(i))
        check(len(calls()) == before and 'batch' not in queue()['jobs'][ZONE],
              'five edits are queued without blocking on the API')
        epoch_before = shell('stat -c %Y "$1/edge-epoch"', QUEUE)
        shell('printf "%s" "$2" > "$1/observe"', FIX, json.dumps({'host': HOST, 'scheme': SITE.split(':')[0]}))
        drain()
        shell('rm -f "$1/observe"', FIX)
        epoch_after = shell('stat -c %Y "$1/edge-epoch"', QUEUE)
        new_calls = calls()[before:]
        expected = {SITE + p for p in (article, '/', '/category/edge-integration/', '/category/edge-integration/page/5/', '/feed/')}
        check(len(new_calls) == 1 and expected <= set(new_calls[0]['body']['files']),
              'five edits coalesce with the post, home, category, pagination and feed')
        refreshed = req(article)
        check(int(epoch_after) > int(epoch_before) and edge(refreshed) and b'changed-4' in refreshed[2]
              and new_calls[0].get('origin_fresh'), 'the fake API observed fresh HTML from nginx before accepting the purge')
        updated_head = req(article, method='HEAD')
        render = refreshed[1].get('x-fixture-render')
        check(edge(updated_head) and updated_head[1].get(CACHE) == 'HIT' and render
              and updated_head[1].get('x-fixture-render') == render != second[1].get('x-fixture-render'),
              'HEAD follows the refreshed GET after an edit and epoch rotation')
        before = len(calls())
        wp('post', 'update', str(post), '--post_status=draft')
        drain()
        check(any(SITE + article in c['body'].get('files', []) for c in calls()[before:]), 'unpublish purges the old public permalink')
        check(all(req(article, method=method)[0] == 404 for method in ('GET', 'HEAD')),
              'the retired permalink returns 404 for GET and HEAD')
        wp('post', 'update', str(post), '--post_status=publish', '--post_name=edge-article')
        drain()
        before = len(calls())
        wp('post', 'delete', str(post))
        drain()
        check(any(SITE + article in c['body'].get('files', []) for c in calls()[before:]), 'trash purges the old public permalink')
        wp('post', 'update', str(post), '--post_status=publish', '--post_name=edge-article')
        drain()
        comment = wp('comment', 'create', '--comment_post_ID=' + str(post), '--comment_content=fixture',
                     '--comment_approved=0', '--porcelain')
        before = len(calls())
        wp('comment', 'approve', comment)
        drain()
        check([c['body'] for c in calls()[before:]] == [{'files': [SITE + article]}], 'approving a comment purges its post')
        before = len(calls())
        wp('comment', 'delete', comment, '--force')
        drain()
        check([c['body'] for c in calls()[before:]] == [{'files': [SITE + article]}], 'removing an approved comment purges its post')
    finally:
        wp('term', 'delete', 'category', str(category))

    before = len(calls())
    wp('eval', '''$p=wp_insert_post(['post_title'=>'edge-scheduled','post_name'=>'edge-scheduled','post_status'=>'future',
        'post_date'=>gmdate('Y-m-d H:i:s',time()+3600)]); wp_publish_post($p);''')
    drain()
    check(any(SITE + '/edge-scheduled/' in c['body'].get('files', []) for c in calls()[before:]), 'scheduled publication purges its public permalink')
    tick()
    drain()
    before = len(calls())
    generate(*generation)
    time.sleep(3)
    tick()
    drain()
    generated_calls = [c['body'].get('files', []) for c in calls()[before:]]
    check(len(generated_calls) == 1 and set(generated_calls[0]) == {SITE + p for p in generation},
          'three real critical CSS generations reach one purge without an API call from the generator')
    check(all(critical_json(p) for p in generation), 'the real generator published three valid critical JSON files')

    before = len(calls())
    wp('eval', 'do_action("switch_theme", "fixture"); do_action("elementor/core/files/clear_cache"); '
       'update_option("widget_edge_integration", ["changed"]); do_action("wp_update_nav_menu", 99);')
    drain()
    check([c['body'] for c in calls()[before:]] == [{'purge_everything': True}], 'theme, Elementor, widget and menu changes coalesce into a full purge')

    before = len(calls())
    old_scheme = 'http' if SITE.startswith('https') else 'https'
    wp('eval', CLASS + '::enqueue(array_merge(array_map(fn($i)=>home_url("/edge-batch-$i/"), range(1,35)),'
       '[' + repr(SITE + '/edge-batch-1') + ',' + repr(old_scheme + '://' + HOST + '/edge-batch-1/') + ','
       + repr(SITE + '/edge-batch-1/?variant=1') + ', "https://outside.invalid/edge-batch-1/"]));')
    tick()
    tick(False)
    check(len(calls()[before:]) == 1, 'the runner rate-limits the next API batch')
    drain()
    batches = [c['body'].get('files', []) for c in calls()[before:]]
    check(list(map(len, batches)) == [30, 5] and len({url for batch in batches for url in batch}) == 35,
          '35 URLs split at 30, with scheme and slash aliases coalesced and queries excluded')
    check(all(c['method'] == 'POST' and c['path'] == API_PATH and c['authorization'] == {'scheme': 'Bearer', 'matched': True}
              for c in calls()), 'mock verified the API method, zone route and Authorization without logging the bearer')
    auth = cookies()
    for status, result in [(429, '429'), (500, '500'), (408, 'transport'), (403, '403')]:
        before = len(calls())
        wp('eval', CLASS + '::enqueue([home_url("/edge-one/")]);')
        shell('printf "%s" "$2" > "$1/mode"', FIX, str(status))
        # While the API connection is deliberately stalled, a real visitor completes through nginx.
        due()
        started = int(time.time())
        worker = subprocess.Popen(['docker', 'compose', '-p', PROJECT, 'exec', '-T', '-u', '33:33',
                                   'cli', 'wp', 'eval', 'do_action(' + repr(PREFIX + '_cf_purge') + ');'],
                                  cwd=LAB, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            if len(calls()) > before:
                break
            time.sleep(.06)
        response = req(article)
        if status == 408:
            check(worker.poll() is None and response[0] == 200, 'visitor response finishes while the purge times out')
        assert worker.wait(timeout=25) == 0
        failed = queue()
        check(failed.get('status', {}).get('result') == result
              and failed['jobs'][ZONE]['next'] >= started + (230 if status == 429 else 45),
              f'{status}: error persisted and retry backed off')
        panel = req(PANEL, headers=auth)
        check(panel[0] == 200 and f'{PREFIX}-cf-status'.encode() in panel[2]
              and ('timeout' if status == 408 else f'HTTP {status}').encode() in panel[2],
              f'{status}: the admin panel displays the error')
        tick(False)
        check(len(calls()) == before + 1, f'{status}: retry cannot run before its due time')
        shell('printf 200 > "$1/mode"', FIX)
        drain()
        check(len(calls()) == before + 2 and queue()['status']['result'] == 'ok', f'{status}: a retry resubmits the purge')

    before = len(calls())
    auth = cookies()  # Renew the 10-minute test session on slow Docker hosts.
    body = req(PANEL, headers=auth)[2].decode()
    button = re.search(r'name="action" value="' + ACTION + r'".*?name="_wpnonce" value="([^"]+)"', body, re.S)
    denied = req('/wp-admin/admin-post.php', headers=auth, method='POST', data={'action': ACTION})
    check(denied[0] == 403 and len(calls()) == before, 'manual purge rejects a missing nonce')
    user = wp('user', 'create', 'edge-capability-fixture', 'edge-capability@example.test', '--role=subscriber', '--porcelain')
    try:
        refused = req('/wp-admin/admin-post.php', headers=cookies(user), method='POST',
                      data={'action': ACTION, '_wpnonce': html.unescape(button.group(1)) if button else ''})
        check(refused[0] in (400, 403) and len(calls()) == before, 'manual purge rejects a user without manage_options')
    finally:
        wp('user', 'delete', user, '--yes')
    allowed = req('/wp-admin/admin-post.php', headers=auth, method='POST',
                  data={'action': ACTION, '_wpnonce': html.unescape(button.group(1)) if button else ''})
    drain()
    check(allowed[0] == 302 and [c['body'] for c in calls()[before:]] == [{'purge_everything': True}],
          'authorized manual purge schedules a full invalidation')

    options(True, 600)
    drain()
    check(edge(req(article), 600), 'the configured edge TTL replaces the default after settings change')
    before = len(calls())
    options()
    check('s-maxage' not in req(article)[1].get('cache-control', ''), 'switching off removes the edge header from the nginx response')
    check(req(article, headers={'Cookie': 'ordinary=fixture'})[1].get(CACHE) == 'HIT',
          'switching off restores the original nginx cache rules for non-session cookies')
    drain()
    check([c['body'] for c in calls()[before:]] == [{'purge_everything': True}], 'switching off purges previously cached edge copies')


def main():
    with tempfile.TemporaryDirectory(prefix='edge-cache-lab-') as working:
        temp = Path(working)
        old_theme = wp('option', 'get', 'stylesheet')
        old_home = wp('option', 'get', 'home')
        old_site = wp('option', 'get', 'siteurl')
        old_options = wp('eval', 'echo wp_json_encode(get_option(' + repr(OPTION) + ',null));')
        test_ids = []
        token = setup(temp)
        try:
            wp('option', 'update', 'home', SITE)
            wp('option', 'update', 'siteurl', SITE)
            wp('theme', 'activate', 'edge-integration-test')
            test_ids = pages('edge-article', 'edge-nonce', 'edge-asset', 'edge-private', 'edge-cart',
                             'edge-cookie', 'edge-vary', 'edge-csp', 'edge-one', 'edge-two', 'edge-three')
            test(test_ids)
            # Scan response, WordPress options/logs, mock audit, private queue and generated critical files.
            matches = php('sh', '-c', 'grep -rIlF -f "$1/bearer" "$2" "$3" "$1/calls" /var/www/html/wp-content/debug.log 2>/dev/null || true',
                          'sh', FIX, QUEUE, DATA)
            rendered = req(PANEL, headers=cookies())[2] + req('/edge-one/?' + MARKER_PARAM + '=1')[2]
            options_dump = wp('option', 'get', OPTION, '--format=json')
            logs = docker('logs', '--no-color', 'wordpress', 'nginx')
            check(not matches and all(token not in s for s in (rendered.decode('utf-8', 'replace'), options_dump, logs)),
                  'the dummy bearer is absent from HTML, markers, options, queue, artifacts and lab logs')
        finally:
            if test_ids:
                wp('post', 'delete', *map(str, test_ids), '--force')
            wp('eval', '$p=get_page_by_path("edge-scheduled", OBJECT, "post"); if ($p) wp_delete_post($p->ID, true);'
               'delete_option("widget_edge_integration"); wp_clear_scheduled_hook(' + repr(PREFIX + '_cf_purge') + ');')
            if old_options == 'null':
                wp('eval', 'delete_option(' + repr(OPTION) + ');')
            else:
                wp('option', 'update', OPTION, old_options, '--format=json')
            wp('theme', 'activate', old_theme)
            wp('option', 'update', 'home', old_home)
            wp('option', 'update', 'siteurl', old_site)
            wp('eval', 'wp_clear_scheduled_hook(' + repr(PREFIX + '_cf_purge') + ');')
            shell('rm -f "$1"/edge-queue.json "$1"/edge-epoch "$1"/edge-state.lock "$1"/edge-worker.lock', QUEUE)
            shell('if [ -s "$1/worker" ]; then kill "$(cat "$1/worker")" 2>/dev/null || true; fi; '
                  'rm -f "$1"/bearer "$1"/mode "$1"/calls "$1"/worker "$1"/router.php "$1"/observe "$2" "$3"/index.php "$3"/style.css',
                  FIX, MU, THEME, user='root')
            php('rm', '-f', FIX + '/bearer', service='cli', user='root')
    passed = sum(ok for ok, _ in RESULTS)
    print(f'{passed}/{len(RESULTS)} passing', flush=True)
    return int(passed != len(RESULTS))


if __name__ == '__main__':
    sys.exit(main())
