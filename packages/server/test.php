<?php
// Tests for the PHP save API. Usage: php packages/server/test.php
// Part 1 runs the scenarios in fixtures/store.json, shared with the editor's store.mjs.
// Part 2 calls Api::handle with requests as the editor sends them.
// WGE_TEST_MYSQL: the data in MySQL or MariaDB (test-db-open.php).

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Front.php';
// A plugin's rules are checked as rules.json's (part 12, nocode-plugins.md §5.9).
require __DIR__ . '/FormRules.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\DataError;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\Front;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SvcAuth;
use WebGenEngine\Server\Words;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

$failures = [];
$passed = 0;

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

// Whether a page has a script that runs: its structured data (rendering.md §5.1) is data, not one.
function runsScript(string $html): bool
{
    return preg_match('#<script(?! type="application/ld\+json">)#', $html) === 1;
}

// Listed keys must be equal; lists must have the listed length (as in store.test.mjs).
function subset(mixed $actual, mixed $expected, string $where): ?string
{
    if (!is_array($expected)) {
        return $actual === $expected ? null : "{$where}: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . ' !== ' . json_encode($expected, JSON_UNESCAPED_UNICODE);
    }
    if (!is_array($actual)) {
        return "{$where}: not an array";
    }
    if (array_is_list($expected) && $expected !== []) {
        if (!array_is_list($actual) || count($actual) !== count($expected)) {
            return "{$where}: length " . count($actual) . ' !== ' . count($expected);
        }
    }
    foreach ($expected as $k => $e) {
        if (!array_key_exists($k, $actual)) {
            return "{$where}.{$k}: missing";
        }
        if (($problem = subset($actual[$k], $e, "{$where}.{$k}")) !== null) {
            return $problem;
        }
    }
    return null;
}

// ------------------------------------------------- part 1: shared scenarios

$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/store.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($fixture['scenarios'] as $s) {
    $clock = 1000;
    $options = $s['options'] ?? [];
    $store = new PageStore(
        TestDb::open('sqlite::memory:'),
        'top',
        static function () use (&$clock): int {
            return $clock;
        },
        $options['checkpointEvery'] ?? 600_000,
        $options['keepAuto'] ?? 30,
    );
    foreach ($s['steps'] as $i => $step) {
        if (isset($step['tick'])) {
            $clock += $step['tick'];
            continue;
        }
        $result = $store->{$step['call']}(...$step['args']);
        if (array_key_exists('expect', $step)) {
            $problem = subset($result, $step['expect'], "step {$i} {$step['call']}");
            check($problem === null, "{$s['name']}: {$problem}");
        }
    }
}

// ------------------------------------------------------- part 2: the API

$packages = dirname(__DIR__);
$site = sys_get_temp_dir() . '/wge-test-site-' . bin2hex(random_bytes(4));
$api = new Api(
    TestDb::open('sqlite::memory:'),
    $site,
    SourceFormat::fromSchemaFile($packages . '/source/schema.json'),
    Renderer::fromFiles($packages . '/source'),
);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$post = static fn (string $path, array $body, array $headers = []) => $api->handle('POST', $path, json_encode($body), $headers + $json);
$page = "<Section>\n  <Heading level=\"1\">喫茶 こもれび</Heading>\n</Section>\n";

[$status, $body] = $api->handle('GET', '/api/ping', '', []);
check($status === 200 && $body['wge'] === 1, 'ping answers with the wge marker');

$local = new Api(TestDb::open('sqlite::memory:'), $site, SourceFormat::fromSchemaFile($packages . '/source/schema.json'), Renderer::fromFiles($packages . '/source'), hosts: ['127.0.0.1:8766', 'localhost:8766']);
[$status] = $local->handle('GET', '/api/ping', '', ['host' => 'LOCALHOST:8766']);
check($status === 200, 'a listed Host is accepted, in any case');
[$status] = $local->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => '']), $json + ['host' => 'evil.example:8766']);
check($status === 403, 'another Host is refused (DNS rebinding)');
[$status] = $local->handle('GET', '/api/ping', '', []);
check($status === 403, 'a request without a Host is refused when hosts are listed');

[$status, $body] = $post('/api/pages/top/draft', ['source' => $page, 'baseRevision' => 0]);
check($status === 404 && $body['reason'] === 'not-loaded', 'a page must be loaded before saving');

[$status] = $post('/api/pages/top/load', ['initialSource' => $page], ['x-wge-request' => '']);
check($status === 403, 'a POST without the custom header is refused (CSRF)');
[$status] = $post('/api/pages/top/load', ['initialSource' => $page], ['content-type' => 'application/x-www-form-urlencoded']);
check($status === 403, 'a form-encoded POST is refused (CSRF)');
[$status] = $api->handle('POST', '/api/pages/top/load', 'not json', $json);
check($status === 400, 'a body that is not JSON is a bad request');
[$status] = $post('/api/pages/Top!/load', ['initialSource' => $page]);
check($status === 404, 'page ids are limited to lower-case letters, digits and hyphens');

[$status, $body] = $post('/api/pages/top/load', ['initialSource' => $page]);
check($status === 200 && $body['draft']['revision'] === 0 && $body['published'] === null, 'load creates the page');

[$status, $body] = $post('/api/pages/top/draft', ['source' => "<Section>\n", 'baseRevision' => 0]);
check($status === 422 && $body['code'] === 'E_UNCLOSED_TAG' && $body['line'] === 1, 'a draft that does not read back as a page is refused with its line');
// The page's limits (source-format.md §12): a writer's draft of too many parts, or of boxes nested
// too deep, is refused with its place, before the server holds more than the limit.
[$status, $body] = $post('/api/pages/top/draft', ['source' => "<Stack>\n" . str_repeat("  <Divider />\n", 20000) . "</Stack>\n", 'baseRevision' => 0]);
check($status === 422 && $body['code'] === 'E_TOO_MANY' && $body['line'] === 20001 && $body['column'] === 3, 'a draft of too many parts is refused with its place: ' . json_encode($body));
[$status, $body] = $post('/api/pages/top/draft', ['source' => str_repeat('<Stack>', 100000), 'baseRevision' => 0]);
check($status === 422 && $body['code'] === 'E_TOO_DEEP' && $body['line'] === 1 && $body['column'] === 449, 'a draft of boxes nested too deep is refused with its place: ' . json_encode($body));
[$status] = $post('/api/pages/top/draft', ['source' => $page, 'baseRevision' => '0']);
check($status === 400, 'baseRevision must be a number');

$edited = str_replace('喫茶 こもれび', '喫茶 こもれび 本店', $page);
[$status, $body] = $post('/api/pages/top/draft', ['source' => $edited, 'baseRevision' => 0]);
check($status === 200 && $body['revision'] === 1, 'a draft is saved');
[$status, $body] = $post('/api/pages/top/draft', ['source' => $page, 'baseRevision' => 0]);
check($status === 409 && $body['reason'] === 'conflict' && $body['draft']['source'] === $edited, 'a stale save is a conflict and returns the saved draft');

[$status, $body] = $post('/api/pages/top/publish', ['revision' => 1]);
$index = @file_get_contents($site . '/index.html');
check($status === 200 && $body['version']['id'] === 2, 'publish answers with the new version');
check(is_string($index) && str_contains($index, '喫茶 こもれび 本店') && str_contains($index, 'href="style.css"'), 'publish writes the public page');
check(is_file($site . '/style.css'), 'publish writes the stylesheet');
check(is_string($index) && !str_contains($index, 'data-wge-path'), 'the public page has no editor annotations');

[$status, $body] = $api->handle('GET', '/api/pages/top/versions', '', []);
check($status === 200 && count($body['versions']) === 2 && $body['versions'][0]['live'] === true, 'versions are listed newest first');
[$status, $body] = $api->handle('GET', '/api/pages/top/versions/2', '', []);
check($status === 200 && $body['source'] === $edited, 'a version is read back by id');
[$status] = $api->handle('GET', '/api/pages/top/versions/99', '', []);
check($status === 404, 'an unknown version is a 404');

[$status, $body] = $post('/api/pages/top/undo-publish', ['versionId' => 2]);
check($status === 200 && $body['published'] === null && !is_file($site . '/index.html'), 'taking back the only publish removes the public page');
[$status, $body] = $post('/api/pages/top/undo-publish', ['versionId' => 2]);
check($status === 409 && $body['reason'] === 'not-live', 'a publish that is not live cannot be taken back');

[$status, $body] = $post('/api/pages/menu/load', ['initialSource' => $page]);
[$status] = $post('/api/pages/menu/publish', ['revision' => 0]);
check($status === 200 && is_file($site . '/menu/index.html') && str_contains((string) file_get_contents($site . '/menu/index.html'), 'href="../style.css"'), 'other pages are written to their own folder');
[$status, $body] = $post('/api/pages/top/delete', []);
check($status === 409 && $body['reason'] === 'top', 'the site\'s first page cannot be deleted');

// There are no accounts yet, so nobody may publish raw HTML (rendering.md §7).
$raw = "<Html><script>alert(1)</script><img src=\"x\" onerror=\"alert(1)\"><a href=\"javascript:alert(1)\">a</a><p>本文</p></Html>\n";
[$status] = $post('/api/pages/news/load', ['initialSource' => $raw]);
[$status] = $post('/api/pages/news/publish', ['revision' => 0]);
$news = (string) @file_get_contents($site . '/news/index.html');
check($status === 200 && str_contains($news, '<img src="x"><a>a</a><p>本文</p>') && !str_contains($news, '<script') && !str_contains($news, 'onerror') && !str_contains($news, 'javascript:'), 'publish sanitizes the Html block');

array_map('unlink', glob($site . '/*/*') ?: []);
array_map('rmdir', glob($site . '/*', GLOB_ONLYDIR) ?: []);
array_map('unlink', glob($site . '/*') ?: []);
rmdir($site);

// ------------------------------------------------------- part 3: requests signed by a trusted front

$vectors = json_decode((string) file_get_contents(__DIR__ . '/fixtures/svc-auth.json'), true, 512, JSON_THROW_ON_ERROR);
$key = (string) hex2bin($vectors['keyHex']);
foreach ($vectors['cases'] as $c) {
    check(SvcAuth::canonical($c['client'], $c['method'], $c['path'], $c['timestamp'], $c['nonce'], $c['actor'], $c['body']) === $c['canonical'], "svc-auth canonical string as the front makes it: {$c['name']}");
    check(SvcAuth::sign($key, $c['client'], $c['method'], $c['path'], $c['timestamp'], $c['nonce'], $c['actor'], $c['body']) === $c['signature'], "svc-auth signature as the front makes it: {$c['name']}");
}

check(SvcAuth::parseKey($vectors['keyHex']) === $key, 'a hex key is read');
check(SvcAuth::parseKey(rtrim(strtr(base64_encode($key), '+/', '-_'), '=') . "\n") === $key, 'a base64url key is read');
check(SvcAuth::parseKey(bin2hex(random_bytes(16))) === null, 'a key under 32 bytes is refused');
check(SvcAuth::parseKey(str_repeat('ab', 32)) === null, 'a key of one repeated byte is refused');
check(SvcAuth::parseKey('not a key!') === null, 'text that is neither hex nor base64 is refused');

$clock = 1_795_431_331_287;
$authDb = TestDb::open('sqlite::memory:');
$auth = new SvcAuth($key, 'front-app', $authDb, static function () use (&$clock): int {
    return $clock;
});
$signed = static function (string $method, string $path, string $body, string $actor = '21000002', array $change = []) use ($key, &$clock): array {
    $h = ['x-svc-client' => 'front-app', 'x-svc-timestamp' => (string) $clock, 'x-svc-nonce' => rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '='), 'x-svc-actor' => $actor];
    $h['x-svc-signature'] = SvcAuth::sign($key, $h['x-svc-client'], $method, $path, $h['x-svc-timestamp'], $h['x-svc-nonce'], $actor, $body);
    if ($actor === '') {
        unset($h['x-svc-actor']);
    }
    return $change + $h;
};

$first = $vectors['cases'][0];
$fromVector = ['x-svc-client' => $first['client'], 'x-svc-timestamp' => $first['timestamp'], 'x-svc-nonce' => $first['nonce'], 'x-svc-actor' => $first['actor'], 'x-svc-signature' => $first['signature']];
$result = $auth->verify($first['method'], $first['path'], $first['body'], $fromVector);
check($result === ['ok' => true, 'actor' => '21000002'], 'a request signed by the front is accepted with its actor');
check(($auth->verify($first['method'], $first['path'], $first['body'], $fromVector)['reason'] ?? null) === 'replay', 'the same nonce is refused the second time');
$h = $signed('GET', '/api/ping', '', '');
check($auth->verify('GET', '/api/ping', '', $h) === ['ok' => true, 'actor' => ''], 'a request without an actor is accepted');
$h = $signed('POST', '/api/pages/top/draft', '{"a":1}');
check(($auth->verify('POST', '/api/pages/top/draft', '{"a":2}', $h)['reason'] ?? '') === 'signature', 'a changed body is refused');
check(($auth->verify('POST', '/api/pages/top/publish', '{"a":1}', $h)['reason'] ?? '') === 'signature', 'a changed path is refused');
check(($auth->verify('GET', '/api/pages/top/draft', '{"a":1}', $h)['reason'] ?? '') === 'signature', 'a changed method is refused');
check(($auth->verify('POST', '/api/pages/top/draft', '{"a":1}', ['x-svc-actor' => 'someone-else'] + $h)['reason'] ?? '') === 'signature', 'a changed actor is refused');
check(($auth->verify('POST', '/api/pages/top/draft', '{"a":1}', $h)['ok'] ?? false) === true, 'a refused request does not use up its nonce');
check(($auth->verify('GET', '/api/ping', '', $signed('GET', '/api/ping', '', '21000002', ['x-svc-client' => 'other-app']))['reason'] ?? '') === 'client', 'another client ID is refused');
$h = $signed('GET', '/api/ping', '');
$clock += 30_001;
check(($auth->verify('GET', '/api/ping', '', $h)['reason'] ?? '') === 'timestamp', 'a request more than 30 s old is refused');
$clock -= 60_002;
check(($auth->verify('GET', '/api/ping', '', $h)['reason'] ?? '') === 'timestamp', 'a request more than 30 s ahead is refused');
$clock += 30_001;
check(($auth->verify('GET', '/api/ping', '', ['x-svc-signature' => strtoupper($h['x-svc-signature'])] + $h)['reason'] ?? '') === 'signature', 'only a lower-case hex signature is read');
check(($auth->verify('GET', '/api/ping', '', [])['reason'] ?? '') === 'client', 'an unsigned request is refused');

// ------------------------------------------------------- part 4: the editor behind the front

$site = sys_get_temp_dir() . '/wge-test-front-' . bin2hex(random_bytes(4));
$audit = $site . '-audit.jsonl';
$frontDb = TestDb::open('sqlite::memory:');
$front = new Front(
    new SvcAuth($key, 'front-app', $frontDb, static function () use (&$clock): int {
        return $clock;
    }),
    new Api($frontDb, $site, SourceFormat::fromSchemaFile($packages . '/source/schema.json'), Renderer::fromFiles($packages . '/source'), siteUrl: 'https://site.example/wge/'),
    $packages,
    $site,
    $audit,
    static function () use (&$clock): int {
        return $clock;
    },
);
$call = static function (string $method, string $path, string $body = '', array $extra = []) use ($front, $signed): array {
    return $front->handle($method, $path, $body, $extra + $signed($method, $path, $body));
};

[$status, , $out] = $front->handle('GET', '/editor/', '', []);
check($status === 403 && json_decode($out, true) === ['wge' => 1, 'ok' => false, 'reason' => 'forbidden'], 'the front entry refuses an unsigned request');
[$status, $headers, $out] = $call('GET', '/editor/');
check($status === 200 && str_starts_with($headers['Content-Type'], 'text/html') && str_contains($out, 'editor.mjs'), 'a signed request opens the editor');
[$status, $headers] = $call('GET', '/source/js/render.mjs');
check($status === 200 && str_starts_with($headers['Content-Type'], 'text/javascript'), 'the source packages are served for the editor');
// The admin screens' words (admin-english.md): the tables in a folder of the editor's, and the script run before a page is drawn.
[$status, $headers, $out] = $call('GET', '/editor/words/en/nav.json');
[$bootStatus, $bootHeaders] = $call('GET', '/editor/words-boot.js');
check($status === 200 && str_starts_with($headers['Content-Type'], 'application/json') && (json_decode($out, true)['nav.item.home'] ?? null) === 'Home' && $bootStatus === 200 && str_starts_with($bootHeaders['Content-Type'], 'text/javascript'), 'the words\' tables and words-boot.js are served for the editor');
// And a language's tables as one (admin-english.md §2.7), behind a front too; never kept by a cache
// there (the front's answers stay no-store: standalone.md §7.2 is the server on its own's).
[$status, $headers, $out] = $call('GET', '/editor/words/en.json');
check($status === 200 && str_starts_with($headers['Content-Type'], 'application/json') && (json_decode($out, true)['nav.item.home'] ?? null) === 'Home' && ($headers['Cache-Control'] ?? null) === 'no-store' && !isset($headers['ETag']), 'the words\' tables of a language as one are served for the editor, no-store');
[$lookStatus, $lookHeaders] = $call('GET', '/editor/look-boot.js');
check($lookStatus === 200 && str_starts_with($lookHeaders['Content-Type'], 'text/javascript'), 'look-boot.js (the editor\'s look before a page is drawn, admin-look.md) is served for the editor');
foreach (['/server/Api.php', '/source/php/Renderer.php', '/editor/../server/Api.php', '/editor/editor.mjs?x=1', '/editor/%2e%2e/server/Api.php', '/site/index.html', '/'] as $path) {
    [$status] = $call('GET', $path);
    check($status === 404, "the front entry serves nothing else: {$path}");
}
[$status, , $out] = $call('GET', '/api/ping');
check($status === 200 && json_decode($out, true) === ['wge' => 1, 'ok' => true, 'siteUrl' => 'https://site.example/wge/'], 'ping says where the published site is seen');
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
[$status] = $call('POST', '/api/pages/top/load', json_encode(['initialSource' => $page]), $json);
[$status, , $out] = $call('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && is_file($site . '/index.html') && is_file($site . '/sample/coffee.svg'), 'publish writes the page, with the sample images beside it');
$lines = array_map(static fn (string $l) => json_decode($l, true), file($audit, FILE_IGNORE_NEW_LINES) ?: []);
check(count($lines) === 2 && $lines[1]['actor'] === '21000002' && $lines[1]['path'] === '/api/pages/top/publish' && $lines[1]['status'] === 200, 'each change is recorded with who made it');
// No plugin's screen behind a front (plugin-admin-ui.md §4.1): nothing under its way, though the
// files are in the editor's packages (made here: they are the editor's of A15's PR 3).
$frontPackages = $site . '-packages';
@mkdir("{$frontPackages}/editor/plugin-ui", 0775, true);
file_put_contents("{$frontPackages}/editor/plugin-ui/api.mjs", "export const wge = {};\n");
file_put_contents("{$frontPackages}/editor/index.html", "<!doctype html>\n<title>WebGenEngine</title>\n");
$uiFront = new Front(new SvcAuth($key, 'front-app', $frontDb, static function () use (&$clock): int {
    return $clock;
}), new Api($frontDb, $site, SourceFormat::fromSchemaFile($packages . '/source/schema.json'), Renderer::fromFiles($packages . '/source')), $frontPackages, $site);
// The way in other letters too (a server whose files' names take any case gives /editor/Plugin-UI/…
// as the editor's files: here a folder of that name stands for it), as Standalone judges it.
@mkdir("{$frontPackages}/editor/Plugin-UI", 0775, true);
file_put_contents("{$frontPackages}/editor/Plugin-UI/api.mjs", "export const wge = {};\n");
$frontStatus = [];
foreach (['/editor/index.html', '/editor/plugin-ui/api.mjs', '/editor/plugin-ui/_wge/api.mjs', '/editor/plugin-ui/map/', '/api/plugin-ui', '/editor/Plugin-UI/api.mjs', '/editor//plugin-ui/api.mjs'] as $path) {
    $frontStatus[] = $uiFront->handle('GET', $path, '', $signed('GET', $path, ''))[0];
}
check($frontStatus === [200, 404, 404, 404, 404, 404, 404], 'behind a front, nothing under the way of the plugins\' screens in any case of its letters, nor the list of them (the editor says it cannot open them): ' . json_encode($frontStatus));
@unlink("{$frontPackages}/editor/Plugin-UI/api.mjs");
@rmdir("{$frontPackages}/editor/Plugin-UI");
@unlink("{$frontPackages}/editor/plugin-ui/api.mjs");
unlink("{$frontPackages}/editor/index.html");
@rmdir("{$frontPackages}/editor/plugin-ui");
rmdir("{$frontPackages}/editor");
rmdir($frontPackages);

array_map('unlink', glob($site . '/*/*') ?: []);
array_map('rmdir', glob($site . '/*', GLOB_ONLYDIR) ?: []);
array_map('unlink', glob($site . '/*') ?: []);
rmdir($site);
unlink($audit);

// ------------------------------------------------------- part 5: a blog (blog.md)

$site = sys_get_temp_dir() . '/wge-test-blog-' . bin2hex(random_bytes(4));
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$blogDb = TestDb::open('sqlite::memory:');
$blogApi = new Api($blogDb, $site, $format, $renderer, siteUrl: 'https://site.example/blog/', blog: new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/blog/'));
$bpost = static fn (string $path, array $body) => $blogApi->handle('POST', $path, json_encode($body), $json);
$post = "<Section padding=\"lg\" width=\"narrow\">\n  <Heading level=\"1\">合成の記事</Heading>\n</Section>\n";

[$status, $body] = $blogApi->handle('GET', '/api/ping', '', []);
check($status === 200 && ($body['blog'] ?? null) === true && $body['blogTitle'] === '合成のお知らせ', 'ping says the site is a blog');
[$status] = $bpost('/api/pages/top/load', ['initialSource' => $post]);
check($status === 404, 'with a blog, "top" is its contents page and cannot be edited');
[$status, $body] = $blogApi->handle('GET', '/api/pages', '', []);
check($status === 200 && $body['pages'] === [], 'no pages at first');

[$status, $body] = $bpost('/api/pages/20261123-a1b2/load', ['initialSource' => $post, 'meta' => ['title' => '合成の記事 <b>&"', 'date' => '2026-11-23']]);
check($status === 200 && $body['meta'] === ['title' => '合成の記事 <b>&"', 'date' => '2026-11-23', 'description' => ''], 'a new post comes with its title and date');
foreach ([[['title' => '', 'date' => '2026-11-23'], 'invalid-title'], [['title' => "二\n行", 'date' => '2026-11-23'], 'invalid-title'], [['title' => str_repeat('長', 121), 'date' => '2026-11-23'], 'invalid-title'], [['title' => '題', 'date' => '2026-02-30'], 'invalid-date'], [['title' => '題', 'date' => '23/11/2026'], 'invalid-date']] as [$meta, $reason]) {
    [$status, $body] = $bpost('/api/pages/20261123-a1b2/meta', $meta);
    check($status === 422 && $body['reason'] === $reason, "a bad title or date is refused: {$reason} " . json_encode($meta, JSON_UNESCAPED_UNICODE));
}
foreach (["二
行", str_repeat('長', 301), 3] as $bad) {
    [$status, $body] = $bpost('/api/pages/20261123-a1b2/meta', ['title' => '題', 'date' => '2026-11-23', 'description' => $bad]);
    check($status === 422 && $body['reason'] === 'invalid-description', 'a bad description is refused: ' . json_encode($bad, JSON_UNESCAPED_UNICODE));
}
[$status] = $bpost('/api/pages/missing/meta', ['title' => '題', 'date' => '2026-11-23']);
check($status === 404, 'a title for a page not loaded is refused');

[$status] = $bpost('/api/pages/20261123-a1b2/publish', ['revision' => 0]);
$contents = (string) @file_get_contents($site . '/index.html');
$page = (string) @file_get_contents($site . '/20261123-a1b2/index.html');
check($status === 200 && str_contains($page, '<title>合成の記事 &lt;b&gt;&amp;" – 合成のお知らせ</title>'), 'a post is written with its title and the blog\'s name, escaped as text');
check(str_contains($contents, 'href="20261123-a1b2/"') && str_contains($contents, '2026年11月23日') && str_contains($contents, '合成の記事 &lt;b&gt;') && !str_contains($contents, '<b>'), 'the contents page lists the post, its title escaped');
check(!str_contains($contents, 'data-wge-path') && str_contains($contents, 'href="style.css"'), 'the contents page is a plain public page');
$feed = (string) @file_get_contents($site . '/feed.xml');
check(str_contains($feed, '<link>https://site.example/blog/20261123-a1b2/</link>') && str_contains($feed, '<title>合成の記事 &lt;b&gt;&amp;&quot;</title>') && str_contains($feed, '+0900'), 'the feed has the post, with its link and date');
// The feed as a person who opens it sees it, and where the blog's pages say it is (blog.md §17).
$feedCss = (string) @file_get_contents($site . '/style.css');
$feedSheet = strstr($feedCss, '/* WebGenEngine stylesheet.');
$feedRules = substr($feedCss, 0, -strlen((string) $feedSheet));
check($feedSheet === $renderer->stylesheet() && preg_match('#^/\* The blog\'s feed [^\n]*\*/\nrss \{ display: block;.*\n@media \(max-device-width: 600px\) \{ rss \{ font-size: 4\.2vw; \} \}\n$#Ds', $feedRules) === 1 && str_contains($feedRules, 'content: "これは、新しい記事の知らせを受け取るための RSS フィードです。'), 'the blog\'s style.css has the feed\'s rules before the site\'s, which are as they were');
check(substr_count($feedRules, '{') === substr_count($feedRules, '}') && array_filter(explode("\n", trim($feedRules)), static fn (string $l): bool => preg_match('#^(?:/\*|rss |@media )#', $l) !== 1) === [], 'every rule of the feed is for its own elements');
check(str_starts_with($feed, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<?xml-stylesheet type="text/css" href="style.css?v=' . substr(hash('sha256', $feedRules), 0, 16) . '"?>' . "\n<rss version=\"2.0\">\n"), 'the feed asks for that style.css, named by what its rules are');
$feedXml = new XMLReader();
$feedXml->XML($feed);
$feedNames = [];
while ($feedXml->read()) {
    if ($feedXml->nodeType === XMLReader::ELEMENT) {
        $feedNames[] = $feedXml->name;
    }
}
check($feedNames === ['rss', 'channel', 'title', 'link', 'description', 'item', 'title', 'link', 'guid', 'pubDate'], 'and is an RSS feed with the elements it had: ' . implode(' ', $feedNames));
check(str_contains($contents, "<link rel=\"canonical\" href=\"https://site.example/blog/\">\n<link rel=\"alternate\" type=\"application/rss+xml\" title=\"合成のお知らせ\" href=\"feed.xml\">\n") && str_contains($page, '<link rel="alternate" type="application/rss+xml" title="合成のお知らせ" href="../feed.xml">'), 'the contents page and the post say in their heads where the feed is');

[$status] = $bpost('/api/pages/20261101-c3d4/load', ['initialSource' => $post, 'meta' => ['title' => '合成の古い記事', 'date' => '2026-11-01']]);
[$status] = $bpost('/api/pages/20261101-c3d4/publish', ['revision' => 0]);
$contents = (string) @file_get_contents($site . '/index.html');
check(strpos($contents, '20261123-a1b2/') < strpos($contents, '20261101-c3d4/'), 'the contents page lists the newest post first');

// A description, and the tags for sharing (blog.md §5).
check(str_contains($contents, '<link rel="canonical" href="https://site.example/blog/">') && str_contains($contents, '<meta property="og:site_name" content="合成のお知らせ">') && str_contains($contents, '<meta property="og:type" content="website">'), 'the contents page has its address for sharing');
$withImage = "<Section padding=\"lg\" width=\"narrow\">
  <Heading level=\"1\">合成の記事</Heading>
  <Image src=\"../media/0123456789abcdef.png\" alt=\"合成\" />
  <Image src=\"https://other.example/b.png\" alt=\"二枚目\" />
</Section>
";
[, $body] = $bpost('/api/pages/20261123-a1b2/draft', ['source' => $withImage, 'baseRevision' => 0]);
[$status, $body] = $bpost('/api/pages/20261123-a1b2/meta', ['title' => '合成の記事 <b>&"', 'date' => '2026-11-23', 'description' => '  合成の説明 <i>&"  ']);
check($status === 200 && $body['meta']['description'] === '合成の説明 <i>&"', 'a description is kept, trimmed');
[$status] = $bpost('/api/pages/20261123-a1b2/publish', ['revision' => 1]);
$page = (string) @file_get_contents($site . '/20261123-a1b2/index.html');
check(str_contains($page, '<meta name="description" content="合成の説明 &lt;i&gt;&amp;&quot;">') && str_contains($page, '<meta property="og:description" content="合成の説明 &lt;i&gt;&amp;&quot;">'), 'a post has its description, escaped');
check(str_contains($page, '<link rel="canonical" href="https://site.example/blog/20261123-a1b2/">') && str_contains($page, '<meta property="og:type" content="article">') && str_contains($page, '<meta property="og:image" content="https://site.example/blog/media/0123456789abcdef.png">') && str_contains($page, 'summary_large_image'), "a post's address and first picture are written for sharing");
// The look of the blog (blog.md §7): a list with dates, descriptions and pictures, and a frame around each post.
$contents = (string) @file_get_contents($site . '/index.html');
check(str_contains($contents, "<main class=\"wge-page\">\n  <section class=\"wge-section wge-padding-md wge-bg-subtle wge-width-narrow\">\n    <div class=\"wge-stack\">\n      <h1 class=\"wge-heading\">合成のお知らせ</h1>"), "the contents page opens with the blog's name on a pale band");
check(str_contains($contents, '<time class="wge-posts-date" datetime="2026-11-23">2026年11月23日</time>') && str_contains($contents, '<h2 class="wge-posts-title"><a href="20261123-a1b2/">合成の記事 &lt;b&gt;&amp;&quot;</a></h2>'), 'each post in the list has its date and its title, escaped');
check(str_contains($contents, '<p class="wge-posts-description">合成の説明 &lt;i&gt;&amp;&quot;</p>') && str_contains($contents, '<img class="wge-posts-thumb" src="media/0123456789abcdef.png" alt="" loading="lazy" decoding="async">'), 'a post in the list has its description and its first picture');
check(substr_count($contents, 'class="wge-posts-thumb"') === 1 && substr_count($contents, 'class="wge-posts-description"') === 1 && substr_count($contents, 'class="wge-posts-item"') === 2, 'a post without a picture or a description shows none');
check(str_contains($contents, '<a href="feed.xml">') && str_contains($contents, "</ol>\n  <p class=\"wge-posts-feed\">") && str_contains($contents, "</div>\n</main>\n"), 'the list and the link to the feed are the last part of <main>');
$page = (string) @file_get_contents($site . '/20261123-a1b2/index.html');
check(str_contains($page, "<main class=\"wge-page\">\n<div class=\"wge-post-head\">\n  <div>\n    <p class=\"wge-post-crumb\"><a href=\"../\"><span aria-hidden=\"true\">‹&nbsp;</span>合成のお知らせ</a></p>\n    <time class=\"wge-post-date\" datetime=\"2026-11-23\">2026年11月23日</time>"), 'a post opens with the way back to the contents and its date');
check(str_contains($page, "<nav class=\"wge-post-pager\" aria-label=\"前後の記事\">\n      <a class=\"wge-post-pager-link wge-post-older\" href=\"../20261101-c3d4/\" rel=\"prev\">") && str_contains($page, "    <a class=\"wge-post-back\" href=\"../\"><span aria-hidden=\"true\">‹&nbsp;</span>記事の一覧へ</a>\n  </div>\n</div>\n</main>\n") && strpos($page, 'wge-post-head') < strpos($page, '<h1 class="wge-heading">合成の記事</h1>') && strpos($page, '<h1 class="wge-heading">合成の記事</h1>') < strpos($page, 'wge-post-foot'), 'the post comes between its frame, all inside <main>');
$framed = (new Blog('合成', $format, $renderer))->framePost("<body>\n<main class=\"wge-page\">\n<pre></main>\n<main class=\"wge-page\">\n</pre>\n</main>\n</body>\n", '2026-11-23');
check(preg_match('#^<body>\n<main class="wge-page">\n<div class="wge-post-head">.*</div>\n</div>\n<pre></main>\n<main class="wge-page">\n</pre>\n<div class="wge-post-foot">.*</div>\n</main>\n</body>\n$#sD', $framed) === 1, "the frame goes after the first <main> and before the last </main>, whatever the post's text holds");
check((new Blog('合成', $format, $renderer))->framePost("<p>no main</p>\n", '2026-11-23') === "<p>no main</p>\n", 'a page without <main> is left as it is');
foreach ([['../media/0123456789abcdef.webp', 'media/0123456789abcdef.webp'], ['https://cdn.example/a.png', 'https://cdn.example/a.png'], ['../media/0123456789abcdef.svg', null], ['../media/x.png', null], ['/media/0123456789abcdef.png', null], ['media/0123456789abcdef.png', null], ['//evil.example/a.png', null], ['javascript:alert(1)', null], ['https://cdn.example/a b.png', null], ['https://cdn.example/a".png', null]] as [$src, $want]) {
    check(Api::contentsImageOf($src) === $want, "a post's picture in the contents page: {$src}");
}
// A new theme: rebuildSite writes every published page and style.css again, drafts untouched.
$themed = Renderer::fromFiles($packages . '/source', array_replace_recursive(json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true), ['color' => ['primary' => '#1b5e20']]));
$themedApi = new Api($blogDb, $site, $format, $themed, siteUrl: 'https://site.example/blog/', blog: new Blog('合成のお知らせ', $format, $themed, 'https://site.example/blog/'));
@unlink($site . '/20261101-c3d4/index.html');
$beforeDraft = $blogDb->query("SELECT draft_source, draft_revision FROM pages WHERE id = '20261123-a1b2'")->fetch(PDO::FETCH_ASSOC);
$rebuilt = $themedApi->rebuildSite();
check($rebuilt === ['20261123-a1b2', '20261101-c3d4'], 'a rebuild writes the published posts again: ' . json_encode($rebuilt));
check(!is_file($site . '/sitemap.xml'), 'a blog alone writes no sitemap (its pages are as before)');
check(str_contains((string) @file_get_contents($site . '/style.css'), '--wge-color-primary: #1b5e20;') && str_contains((string) @file_get_contents($site . '/20261101-c3d4/index.html'), 'wge-post-head'), 'a rebuild writes style.css from the new theme and brings back a missing post');
check($blogDb->query("SELECT draft_source, draft_revision FROM pages WHERE id = '20261123-a1b2'")->fetch(PDO::FETCH_ASSOC) === $beforeDraft && str_contains((string) @file_get_contents($site . '/index.html'), 'wge-posts-thumb'), 'a rebuild changes no draft, and the contents page keeps its pictures');
[$status, $body] = $bpost('/api/pages/20261123-a1b2/meta', ['title' => '合成の記事 <b>&"', 'date' => '2026-11-23']);
check($status === 200 && $body['meta']['description'] === '合成の説明 <i>&"', 'a title change without a description keeps it');
$feed = (string) @file_get_contents($site . '/feed.xml');
check(str_contains($feed, '<description>合成の説明 &lt;i&gt;&amp;&quot;</description></item>'), 'the feed has the description');
[, $body] = $blogApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'description', 'id')['20261123-a1b2'] === '合成の説明 <i>&"', 'the list has the description');
foreach ([['https://s.example/a/b/', '../media/x.png', 'https://s.example/a/media/x.png'], ['https://s.example/a/b/', '/m/x.png?v=1', 'https://s.example/m/x.png?v=1'], ['https://s.example/', 'x.png', 'https://s.example/x.png'], ['https://s.example/', '../../x.png', 'https://s.example/x.png'], ['https://s.example/a/', 'https://cdn.example/x.png', 'https://cdn.example/x.png'], ['https://s.example/a/', 'javascript:alert(1)', null], ['https://s.example/a/', '//evil.example/x.png', null], ['https://s.example/a/', 'a b.png', null]] as [$base, $ref, $want]) {
    check(Api::resolveUrl($base, $ref) === $want, "a picture's address is resolved: {$ref}");
}
// A database made before the description gets the column, keeping its rows. (A table of an older
// version is made by hand: on MySQL the catalog makes every table as this version has it, §2.4.)
if (TestDb::sqliteOnly('a table of an older version, made by hand')) {
    $oldFile = sys_get_temp_dir() . '/wge-test-old-' . bin2hex(random_bytes(4)) . '.sqlite';
    $old = TestDb::connect('sqlite:' . $oldFile);
    $old->exec("CREATE TABLE pages (id TEXT PRIMARY KEY, draft_source TEXT NOT NULL, draft_revision INTEGER NOT NULL, draft_saved_at INTEGER, published INTEGER, next_id INTEGER NOT NULL)");
    $old->exec("CREATE TABLE page_meta (id TEXT PRIMARY KEY REFERENCES pages(id), title TEXT NOT NULL, date TEXT NOT NULL)");
    $old->exec("INSERT INTO pages VALUES ('20261101-0000', '', 0, NULL, NULL, 1)");
    $old->exec("INSERT INTO page_meta VALUES ('20261101-0000', '合成の古い題', '2026-11-01')");
    $old = null;
    $oldApi = new Api(TestDb::open('sqlite:' . $oldFile), $site, $format, $renderer, blog: new Blog('合成', $format, $renderer));
    [, $body] = $oldApi->handle('GET', '/api/pages', '', []);
    check(($body['pages'][0]['title'] ?? null) === '合成の古い題' && $body['pages'][0]['description'] === '', 'an older database gets the description column');
    $oldApi = null;
    gc_collect_cycles();
    @unlink($oldFile);
}
// Back to the post's first published version, as before the description.
[, $versions] = $blogApi->handle('GET', '/api/pages/20261123-a1b2/versions', '', []);
[$status] = $bpost('/api/pages/20261123-a1b2/undo-publish', ['versionId' => array_values(array_filter($versions['versions'], static fn (array $v) => $v['live']))[0]['id']]);
check($status === 200, 'the second publish is taken back');
[$status, $body] = $bpost('/api/pages/20261101-c3d4/meta', ['title' => '合成の改めた題', 'date' => '2026-12-01']);
$contents = (string) @file_get_contents($site . '/index.html');
check($status === 200 && str_contains($contents, '合成の改めた題') && strpos($contents, '20261101-c3d4/') < strpos($contents, '20261123-a1b2/'), 'a new title or date rewrites the contents page');
check(str_contains((string) @file_get_contents($site . '/20261101-c3d4/index.html'), '<title>合成の改めた題 – 合成のお知らせ</title>'), 'a new title rewrites the published post');
[$status, $body] = $blogApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['20261101-c3d4', '20261123-a1b2'] && $body['pages'][0]['published'] === true, 'the list has the pages, newest date first');
[$status, $body] = $bpost('/api/pages/20261123-a1b2/delete', []);
check($status === 409 && $body['reason'] === 'published' && is_file($site . '/20261123-a1b2/index.html'), 'a published post cannot be deleted, and stays on the site');

// "非公開に戻す": a post published twice goes off the site in one step, not back to its first publish.
[$status] = $bpost('/api/pages/20261123-a1b2/publish', ['revision' => 1]);
check($status === 200, 'the post is published once more');
[, $versions] = $blogApi->handle('GET', '/api/pages/20261123-a1b2/versions', '', []);
$liveNow = array_values(array_filter($versions['versions'], static fn (array $v) => $v['live']))[0]['id'];
[$status, $body] = $bpost('/api/pages/20261123-a1b2/undo-publish', ['versionId' => $liveNow, 'unpublish' => 'yes']);
check($status === 400 && $body['reason'] === 'bad-request' && is_file($site . '/20261123-a1b2/index.html'), 'unpublish must be true or false');
[$status, $body] = $bpost('/api/pages/20261123-a1b2/undo-publish', ['versionId' => $liveNow, 'unpublish' => true]);
check($status === 200 && $body['published'] === null && $body['unpublishedChanges'] === true, 'unpublishing leaves nothing published');
$contents = (string) @file_get_contents($site . '/index.html');
check(!is_file($site . '/20261123-a1b2/index.html') && !str_contains($contents, '20261123-a1b2/') && str_contains($contents, '20261101-c3d4/'), 'an unpublished post leaves the site and the contents page, the others stay');
check(!str_contains((string) @file_get_contents($site . '/feed.xml'), '20261123-a1b2'), 'an unpublished post leaves the feed');
[, $body] = $blogApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'published', 'id')['20261123-a1b2'] === false, 'the list shows the unpublished post as a draft');
[$status] = $bpost('/api/pages/20261123-a1b2/publish', ['revision' => 1]);
check($status === 200 && is_file($site . '/20261123-a1b2/index.html'), 'an unpublished post can be published again from its draft');

$liveOf = static function (string $id) use ($blogApi): int {
    [, $body] = $blogApi->handle('GET', "/api/pages/{$id}/versions", '', []);
    return array_values(array_filter($body['versions'], static fn (array $v) => $v['live'] ?? false))[0]['id'];
};
[$status] = $bpost('/api/pages/20261101-c3d4/undo-publish', ['versionId' => $liveOf('20261101-c3d4')]);
[$status] = $bpost('/api/pages/20261123-a1b2/undo-publish', ['versionId' => $liveOf('20261123-a1b2')]);
$contents = (string) @file_get_contents($site . '/index.html');
check(str_contains($contents, 'まだ記事はありません') && !is_file($site . '/20261123-a1b2/index.html'), 'taking every post back leaves an empty contents page');

// Deleting: a post that is not published leaves the list, keeps its rows, and can be restored.
[$status, $body] = $bpost('/api/pages/20261101-c3d4/delete', []);
check($status === 200 && is_int($body['deletedAt'] ?? null), 'a post that is not published is deleted');
[, $body] = $blogApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['20261123-a1b2'], 'a deleted post leaves the list');
[$status, $body] = $blogApi->handle('GET', '/api/deleted-pages', '', []);
check($status === 200 && count($body['pages']) === 1 && $body['pages'][0]['id'] === '20261101-c3d4' && $body['pages'][0]['title'] === '合成の改めた題' && $body['pages'][0]['date'] === '2026-12-01', 'the deleted posts are listed with their titles and dates');
$deletedCalls = [
    ['POST', '/api/pages/20261101-c3d4/load', ['initialSource' => $post]],
    ['POST', '/api/pages/20261101-c3d4/draft', ['source' => $post, 'baseRevision' => 0]],
    ['POST', '/api/pages/20261101-c3d4/publish', ['revision' => 0]],
    ['POST', '/api/pages/20261101-c3d4/meta', ['title' => '題', 'date' => '2026-11-23']],
    ['POST', '/api/pages/20261101-c3d4/delete', []],
    ['GET', '/api/pages/20261101-c3d4/versions', null],
    ['GET', '/api/pages/20261101-c3d4/versions/1', null],
];
foreach ($deletedCalls as [$method, $path, $input]) {
    [$status, $body] = $method === 'GET' ? $blogApi->handle('GET', $path, '', []) : $bpost($path, $input);
    check($status === 404 && $body['reason'] === 'deleted', "a deleted post answers nothing but its restore: {$method} {$path}");
}
check(!is_file($site . '/20261101-c3d4/index.html') && str_contains((string) @file_get_contents($site . '/index.html'), 'まだ記事はありません'), 'publishing a deleted post writes nothing');
[$status, $body] = $bpost('/api/pages/20261101-c3d4/restore', []);
check($status === 200 && $body['published'] === null && $body['draft']['revision'] === 0, 'a deleted post is restored as it was');
[, $body] = $blogApi->handle('GET', '/api/pages', '', []);
[, $deleted] = $blogApi->handle('GET', '/api/deleted-pages', '', []);
check(array_column($body['pages'], 'id') === ['20261101-c3d4', '20261123-a1b2'] && $body['pages'][0]['title'] === '合成の改めた題' && $deleted['pages'] === [], 'a restored post is back in the list with its title');
[$status, $body] = $bpost('/api/pages/20261101-c3d4/restore', []);
check($status === 409 && $body['reason'] === 'not-deleted', 'a post that is not deleted is not restored');
foreach (['delete', 'restore'] as $action) {
    [$status, $body] = $bpost("/api/pages/missing/{$action}", []);
    check($status === 404 && $body['reason'] === 'not-loaded', "{$action} needs a page that was loaded");
}

// Images: told by their bytes, named by their content, never SVG.
$png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 32);
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($png)]);
check($status === 200 && preg_match('#^\.\./media/[0-9a-f]{16}\.png$#D', $body['src']) === 1 && is_file($site . '/media/' . basename($body['src'])), 'a PNG is saved under media/');
$src = $body['src'];
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($png)]);
check($status === 200 && $body['src'] === $src, 'the same image is kept once');
foreach (['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'not an image', "GIF8"] as $bytes) {
    [$status, $body] = $bpost('/api/media', ['data' => base64_encode($bytes)]);
    check($status === 415 && $body['reason'] === 'not-image', 'only JPEG, PNG, GIF and WebP are taken: ' . substr($bytes, 0, 12));
}
[$status, $body] = $bpost('/api/media', ['data' => base64_encode("\xFF\xD8\xFF" . str_repeat('a', Api::MAX_IMAGE))]);
check($status === 413 && $body['reason'] === 'too-large', 'an image over the limit is refused');
[$status] = $bpost('/api/media', ['data' => '***']);
check($status === 400, 'data that is not base64 is a bad request');
// A PNG whose header says 640×360 (a header only, made here; no real photo).
$ihdr = 'IHDR' . pack('NNCCCCC', 640, 360, 8, 2, 0, 0, 0);
$sized = "\x89PNG\r\n\x1A\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($sized)]);
check($status === 200 && ($body['width'] ?? null) === 640 && ($body['height'] ?? null) === 360, 'a saved image comes back with its width and height');
[, $body] = $bpost('/api/media', ['data' => base64_encode($png)]);
check(!array_key_exists('width', $body) && !array_key_exists('height', $body), 'an image whose size cannot be read comes back without one');
// (A WebP is told by its bytes whole since D15, media.md §10.2 の 7: its RIFF length is the file's. Part 33.)
check(Api::imageType('RIFF' . pack('V', 16) . 'WEBPVP8 ' . pack('V', 4) . "\0\0\0\0") === 'webp' && Api::imageType("GIF89a\0") === 'gif' && Api::imageType("\xFF\xD8\xFF\xE0") === 'jpg', 'WebP, GIF and JPEG are told by their bytes');

// PDFs, for a button to open (rendering.md §7.4): asked for as a document, told by their bytes.
$pdf = "%PDF-1.7\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($pdf), 'kind' => 'document']);
check($status === 200 && preg_match('#^\.\./media/[0-9a-f]{16}\.pdf$#D', $body['src']) === 1 && is_file($site . '/media/' . basename($body['src'])), 'a PDF is saved under media/');
check(!array_key_exists('width', $body) && !array_key_exists('height', $body), 'a PDF comes back without a size');
$pdfSrc = $body['src'];
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($pdf), 'kind' => 'document']);
check($status === 200 && $body['src'] === $pdfSrc, 'the same PDF is kept once');
[$status, $body] = $bpost('/api/media', ['data' => base64_encode($pdf)]);
check($status === 415 && $body['reason'] === 'not-image', 'a PDF is not taken as an image');
foreach ([$png, '<html><script>alert(1)</script></html>', "%PDF-1.7\n1 0 obj", "%PDF-x\n%%EOF", " %PDF-1.7\n%%EOF"] as $bytes) {
    [$status, $body] = $bpost('/api/media', ['data' => base64_encode($bytes), 'kind' => 'document']);
    check($status === 415 && $body['reason'] === 'not-pdf', 'only a whole PDF is taken as a document: ' . json_encode(substr($bytes, 0, 12)));
}
[$status, $body] = $bpost('/api/media', ['data' => base64_encode('%PDF-1.7' . str_repeat('a', Api::MAX_IMAGE) . '%%EOF'), 'kind' => 'document']);
check($status === 413 && $body['reason'] === 'too-large', 'a PDF over the limit is refused');
foreach (['video', '', 1, ['document']] as $kind) {
    [$status] = $bpost('/api/media', ['data' => base64_encode($pdf), 'kind' => $kind]);
    check($status === 400, 'an unknown kind is a bad request: ' . json_encode($kind));
}
check(Api::documentType("%PDF-2.0\n" . str_repeat('x', 5000) . "\n%%EOF\r\n") === 'pdf' && Api::documentType("%PDF-1.4\n%%EOF\n" . str_repeat('x', 2000)) === null, 'the end-of-file mark is looked for near the end');

$mediaFront = new Front(new SvcAuth($key, 'front-app', $blogDb, static function () use (&$clock): int {
    return $clock;
}), $blogApi, $packages, $site);
$frontCall = static fn (string $path) => $mediaFront->handle('GET', $path, '', $signed('GET', $path, ''));
[$status, $headers, $out] = $frontCall('/media/' . basename($src));
check($status === 200 && $headers['Content-Type'] === 'image/png' && $headers['X-Content-Type-Options'] === 'nosniff' && $out === $png, 'the front serves a saved image for the preview');
foreach (['/media/../index.html', '/media/x.svg', '/media/' . str_repeat('0', 16) . '.png', '/index.html', '/feed.xml'] as $path) {
    [$status] = $frontCall($path);
    check($status === 404, "the front serves no other file of the site: {$path}");
}
// The editor's preview reads the site's theme as source/theme.json (rendering.md §4).
[$status, $headers, $out] = $frontCall('/source/theme.json');
check($status === 200 && $headers['Content-Type'] === 'application/json; charset=utf-8' && json_decode($out, true) === json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true), 'without a theme of its own, the front gives the default theme to the preview');
$siteTheme = array_replace_recursive(json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true), ['color' => ['primary' => '#1b5e20']]);
$themeFront = new Front(new SvcAuth($key, 'front-app', $blogDb, static function () use (&$clock): int {
    return $clock;
}), $blogApi, $packages, $site, theme: $siteTheme);
[$status, , $out] = $themeFront->handle('GET', '/source/theme.json', '', $signed('GET', '/source/theme.json', ''));
check($status === 200 && json_decode($out, true) === $siteTheme, "the front gives the site's theme to the preview");
[$status] = $themeFront->handle('GET', '/source/theme.json', '', []);
check($status === 403, 'the theme is served only to the front');

array_map('unlink', glob($site . '/*/*') ?: []);
array_map('rmdir', glob($site . '/*', GLOB_ONLYDIR) ?: []);
array_map('unlink', glob($site . '/*') ?: []);
rmdir($site);

// ------------------------------------------------------- part 6: a site of pages (site.md)

function removeTree(string $dir): void
{
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    rmdir($dir);
}

$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$siteDir = sys_get_temp_dir() . '/wge-test-pages-' . bin2hex(random_bytes(4));
mkdir($siteDir);
$siteDb = TestDb::open('sqlite::memory:');
$siteApi = new Api($siteDb, $siteDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$spost = static fn (string $path, array $body) => $siteApi->handle('POST', $path, json_encode($body), $json);
// Another site: a sitemap.xml it did not write, then none and no site URL.
$mapDir = sys_get_temp_dir() . '/wge-test-map-' . bin2hex(random_bytes(4));
mkdir($mapDir);
file_put_contents($mapDir . '/sitemap.xml', 'not written by WGE');
$mapApi = new Api(TestDb::open('sqlite::memory:'), $mapDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$mapApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成', 'path' => 'index.html']]), $json);
[$status] = $mapApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && is_file($mapDir . '/index.html') && file_get_contents($mapDir . '/sitemap.xml') === 'not written by WGE', 'a sitemap.xml WGE did not write stays, and does not stop a publish');
[, $mapBody] = $mapApi->handle('GET', '/api/pages/top/versions', '', []);
$mapApi->handle('POST', '/api/pages/top/undo-publish', json_encode(['versionId' => $mapBody['versions'][0]['id']]), $json);
check(file_get_contents($mapDir . '/sitemap.xml') === 'not written by WGE', 'nor when nothing is published');
removeTree($mapDir);
$bareDir = sys_get_temp_dir() . '/wge-test-bare-' . bin2hex(random_bytes(4));
mkdir($bareDir);
$bareApi = new Api(TestDb::open('sqlite::memory:'), $bareDir, $format, $renderer, site: new Site('合成の祭', $schema));
$bareApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成', 'path' => 'index.html']]), $json);
[$status] = $bareApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && is_file($bareDir . '/index.html') && !is_file($bareDir . '/sitemap.xml'), 'without a site URL there is no sitemap');
removeTree($bareDir);
$sread = static fn (string $path): string => (string) @file_get_contents($siteDir . '/' . $path);
$links = "<Section>\n  <Heading level=\"1\">合成の祭</Heading>\n  <Text><Link href=\"/exhibitors.html\">出展</Link>・<Link href=\"/\">トップ</Link>・<Link href=\"/#access\">アクセス</Link>・<Link href=\"https://other.example/a\">よそ</Link>・<Link href=\"//cdn.example/x\">cdn</Link>・<Link href=\"notes.html\">相対</Link></Text>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"会場\" />\n  <Button href=\"/en/\">English</Button>\n</Section>\n";

[$status, $body] = $siteApi->handle('GET', '/api/ping', '', []);
check($status === 200 && ($body['site'] ?? null) === true && $body['siteName'] === '合成の祭' && !isset($body['blog']), 'ping says the site is a site of pages');
foreach (['', '/a.html', 'a/../b.html', 'A.html', 'a.htm', 'a//b.html', 'media/a.html', 'blog/index.html', 'a/b/c/d/e.html', 'a b.html', '.html', 'a.html/', "a.html\n", 3, null] as $bad) {
    [$status, $body] = $spost('/api/pages/bad/load', ['initialSource' => $links, 'meta' => ['title' => '題', 'path' => $bad]]);
    check($status === 422 && $body['reason'] === 'invalid-path', 'a bad path is refused: ' . json_encode($bad));
}
[$status, $body] = $siteApi->handle('GET', '/api/pages', '', []);
check($body['pages'] === [], 'refused paths create no page');

// Pages at depth 0, 1 and 2, with no date.
[$status, $body] = $spost('/api/pages/top/load', ['initialSource' => $links, 'meta' => ['title' => '合成の祭 トップ', 'path' => 'index.html']]);
check($status === 200 && $body['meta'] === ['title' => '合成の祭 トップ', 'date' => '', 'description' => '', 'path' => 'index.html', 'livePath' => null], "a site's page needs no date, and keeps its path");
[$status] = $spost('/api/pages/en-top/load', ['initialSource' => $links, 'meta' => ['title' => 'Fest', 'path' => 'en/index.html']]);
[$status2] = $spost('/api/pages/deep/load', ['initialSource' => $links, 'meta' => ['title' => '深い', 'path' => 'a/b/deep.html', 'date' => '2026-11-24']]);
check($status === 200 && $status2 === 200, 'pages one and two folders down are made');
[$status, $body] = $spost('/api/pages/dated/load', ['initialSource' => $links, 'meta' => ['title' => '日付', 'path' => 'dated.html', 'date' => '2026-02-30']]);
check($status === 422 && $body['reason'] === 'invalid-date', "a site's page may have a date, but a real one");
[$status, $body] = $spost('/api/pages/other/load', ['initialSource' => $links, 'meta' => ['title' => '重複', 'path' => 'en/index.html']]);
check($status === 409 && $body['reason'] === 'path-taken', "another page's path is refused");
[$status, $body] = $spost('/api/pages/en-top/load', ['initialSource' => '', 'meta' => ['title' => '別の題', 'path' => 'x.html']]);
check($status === 409 && $body['reason'] === 'exists', 'making a page with the id of another is refused');
[$status, $body] = $spost('/api/pages/en-top/load', ['initialSource' => '']);
check($status === 200 && $body['draft']['source'] === $links && $body['meta']['title'] === 'Fest', 'opening a page without meta loads it as it is');

foreach (['top', 'en-top', 'deep'] as $id) {
    $spost("/api/pages/{$id}/publish", ['revision' => 0]);
}
$top = $sread('index.html');
$en = $sread('en/index.html');
$deep = $sread('a/b/deep.html');
check(str_contains($top, 'href="exhibitors.html"') && str_contains($top, 'href="./"') && str_contains($top, 'href="./#access"') && str_contains($top, 'src="media/0123456789abcdef.png"') && str_contains($top, 'href="en/"') && str_contains($top, 'href="style.css"'), 'at depth 0, addresses from the root become relative');
check(str_contains($en, 'href="../exhibitors.html"') && str_contains($en, 'href="../"') && str_contains($en, 'href="../#access"') && str_contains($en, 'src="../media/0123456789abcdef.png"') && str_contains($en, 'href="../style.css"'), 'at depth 1, they go one folder up');
check(str_contains($deep, 'href="../../exhibitors.html"') && str_contains($deep, 'src="../../media/0123456789abcdef.png"') && str_contains($deep, 'href="../../style.css"'), 'at depth 2, two folders up');
check(str_contains($deep, 'href="https://other.example/a"') && str_contains($deep, 'href="//cdn.example/x"') && str_contains($deep, 'href="notes.html"'), 'other addresses stay as written');
check(preg_match('#(?:href|src)="/(?!/)#', $top . $en . $deep) === 0, 'no address from the root is left on a page');
check(str_contains($top, '<link rel="canonical" href="https://fest.example/">') && str_contains($en, '<link rel="canonical" href="https://fest.example/en/">') && str_contains($deep, '<link rel="canonical" href="https://fest.example/a/b/deep.html">'), 'the address leaves off a last index.html');
check(str_contains($top, '<meta property="og:site_name" content="合成の祭">') && str_contains($en, '<meta property="og:image" content="https://fest.example/media/0123456789abcdef.png">') && str_contains($deep, '<meta property="og:image" content="https://fest.example/media/0123456789abcdef.png">'), "the site's name and the first picture's address are written for sharing");
[, $body] = $siteApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['top', 'deep', 'en-top'] && array_column($body['pages'], 'livePath', 'id') === ['top' => 'index.html', 'deep' => 'a/b/deep.html', 'en-top' => 'en/index.html'], 'the list has the top page first, then by path, with where each is written');

// The site's map for search engines (site.md §4.1): the published pages at their addresses, the first page
// first, each with when it was published (lastmod: its live version's time, in UTC).
// A sitemap of these addresses, each with its lastmod ($urls: address => the time, or null for none).
$sitemapAt = static fn (array $urls): string => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . implode('', array_map(static fn (string $u, ?string $at): string => "  <url><loc>{$u}</loc>" . ($at === null ? '' : "<lastmod>{$at}</lastmod>") . "</url>\n", array_keys($urls), $urls)) . "</urlset>\n";
// When page $id of $db was published, as the sitemap says it.
$publishedAt = static fn ($db, string $id): string => gmdate('Y-m-d\TH:i:s+00:00', intdiv((int) $db->query('SELECT v.at FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published WHERE p.id = ' . $db->quote($id))->fetchColumn(), 1000));
check($sread('sitemap.xml') === $sitemapAt(['https://fest.example/' => $publishedAt($siteDb, 'top'), 'https://fest.example/a/b/deep.html' => $publishedAt($siteDb, 'deep'), 'https://fest.example/en/' => $publishedAt($siteDb, 'en-top')]), 'the sitemap lists the published pages at their addresses, each with when it was published: ' . $sread('sitemap.xml'));
check($siteDb->query("SELECT page FROM site_files WHERE path = 'sitemap.xml'")->fetchColumn() === '', 'the sitemap is in the list of files WGE wrote, as no page\'s');

// The list of files WGE wrote (site.md §4).
file_put_contents($siteDir . '/exhibitors.html', 'not written by WGE');
mkdir($siteDir . '/css');
file_put_contents($siteDir . '/css/style.css', 'not written by WGE');
[$status] = $spost('/api/pages/exh/load', ['initialSource' => $links, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
[$status, $body] = $spost('/api/pages/exh/publish', ['revision' => 0]);
check($status === 409 && $body['reason'] === 'path-occupied' && $body['path'] === 'exhibitors.html' && $sread('exhibitors.html') === 'not written by WGE', 'a file WGE did not write is never published over');
[, $body] = $siteApi->handle('GET', '/api/pages/exh/versions', '', []);
check($body['versions'] === [], 'and the refused page is not published');
[$status, $body] = $spost('/api/pages/exh/meta', ['title' => '出展', 'path' => 'exhibitors-2026.html']);
check($status === 200 && $body['meta']['path'] === 'exhibitors-2026.html', 'the path can be changed');
[$status] = $spost('/api/pages/exh/publish', ['revision' => 0]);
check($status === 200 && str_contains($sread('exhibitors-2026.html'), '<title>出展 – 合成の祭</title>'), 'and the page is published there');
mkdir($siteDir . '/x');
file_put_contents($siteDir . '/notdir', 'a file');
[$status] = $spost('/api/pages/under/load', ['initialSource' => $links, 'meta' => ['title' => '下', 'path' => 'notdir/a.html']]);
[$status, $body] = $spost('/api/pages/under/publish', ['revision' => 0]);
check($status === 409 && $body['reason'] === 'path-occupied', 'a file where a folder of the path would be stops the publish');
// A rebuild (blog.md §7) writes the pages WGE wrote, where they are, and nothing else.
$filesBefore = $siteDb->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_ASSOC);
@unlink($siteDir . '/en/index.html');
$rebuilt = $siteApi->rebuildSite();
check(in_array('en-top', $rebuilt, true) && !in_array('under', $rebuilt, true) && is_file($siteDir . '/en/index.html') && $siteDb->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_ASSOC) === $filesBefore, "a site's rebuild writes its published pages where they are, and its list of files stays: " . json_encode($rebuilt));

// A new path takes effect on the next publish only.
[$status, $body] = $spost('/api/pages/en-top/meta', ['title' => 'Fest!', 'path' => 'en/top.html']);
check($status === 200 && str_contains($sread('en/index.html'), '<title>Fest! – 合成の祭</title>') && !is_file($siteDir . '/en/top.html'), 'changing the path rewrites the published page where it is');
check($body['meta']['path'] === 'en/top.html' && $body['meta']['livePath'] === 'en/index.html', 'the answer tells the next path from the one written now');
[, $body] = $siteApi->handle('GET', '/api/pages', '', []);
$enRow = array_values(array_filter($body['pages'], static fn (array $p) => $p['id'] === 'en-top'))[0];
check($enRow['path'] === 'en/top.html' && $enRow['livePath'] === 'en/index.html', 'the list tells the next path from the one written now');
[$status] = $spost('/api/pages/en-top/publish', ['revision' => 0]);
check($status === 200 && is_file($siteDir . '/en/top.html') && !is_file($siteDir . '/en/index.html'), 'publishing moves the page, removing its old file');
check(str_contains($sread('sitemap.xml'), '<loc>https://fest.example/en/top.html</loc>') && !str_contains($sread('sitemap.xml'), '<loc>https://fest.example/en/</loc>'), 'the sitemap follows the move');
[$status, $body] = $spost('/api/pages/top/meta', ['title' => 't', 'path' => 'en/top.html']);
check($status === 409 && $body['reason'] === 'path-taken', 'a path in use is refused when changed');

// Taking a publish back, and the folders left empty.
$liveIn = static function (string $id) use ($siteApi): int {
    [, $body] = $siteApi->handle('GET', "/api/pages/{$id}/versions", '', []);
    return array_values(array_filter($body['versions'], static fn (array $v) => $v['live'] ?? false))[0]['id'];
};
[$status] = $spost('/api/pages/deep/undo-publish', ['versionId' => $liveIn('deep')]);
check($status === 200 && !is_file($siteDir . '/a/b/deep.html') && !is_dir($siteDir . '/a'), 'taking the only publish back removes the file and its empty folders');
check(!str_contains($sread('sitemap.xml'), 'deep.html') && str_contains($sread('sitemap.xml'), '<loc>https://fest.example/</loc>'), 'a page taken back leaves the sitemap');
check($sread('exhibitors.html') === 'not written by WGE' && $sread('css/style.css') === 'not written by WGE' && is_dir($siteDir . '/x'), 'files and folders WGE did not write stay');
[, $body] = $siteApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'livePath', 'id')['deep'] === null, 'a page taken back is written nowhere');
[$status] = $spost('/api/pages/deep/delete', []);
[$status, $body] = $spost('/api/pages/again/load', ['initialSource' => $links, 'meta' => ['title' => '同じ場所', 'path' => 'a/b/deep.html']]);
check($status === 409 && $body['reason'] === 'path-taken', 'a deleted page keeps its path, for when it is restored');

// The header and footer (site.md §5).
[, $body] = $siteApi->handle('GET', '/api/pages', '', []);
check(($body['parts'] ?? null) === [['id' => 'part-header', 'loaded' => false, 'published' => false, 'savedAt' => null, 'source' => null], ['id' => 'part-footer', 'loaded' => false, 'published' => false, 'savedAt' => null, 'source' => null]], 'the list has the header and footer apart, not loaded at first');
// Another name is a part people make (nocode-plugins.md §2.6, part 26): an empty one is not made.
[$status, $body] = $spost('/api/pages/part-menu/load', ['initialSource' => '']);
check($status === 422 && ($body['reason'] ?? null) === 'part-empty', 'another part is one people make, never an empty one');
// What a source breaks is said in the language of the request (admin-english.md §36): the same answer but its words.
[$statusEn, $bodyEn] = $siteApi->handle('POST', '/api/pages/part-menu/load', json_encode(['initialSource' => '']), ['x-wge-lang' => 'en'] + $json);
check($statusEn === 422 && ($bodyEn['message'] ?? null) === 'The shared part has no blocks. Add at least 1 block' && ($body['message'] ?? null) === '共通パーツに部品がありません。部品を 1 つ以上置いてください' && array_diff_key($bodyEn, ['message' => 1]) === array_diff_key($body, ['message' => 1]), 'a part refused is said in English to who reads English: ' . json_encode([$body, $bodyEn], JSON_UNESCAPED_UNICODE));
[$status, $body] = $spost('/api/pages/part-header/load', ['initialSource' => '', 'meta' => ['title' => 'ヘッダー', 'path' => 'header.html']]);
check($status === 409 && $body['reason'] === 'part', 'a part has no title nor path');
$header = "<Section padding=\"sm\">\n  <Stack direction=\"horizontal\">\n    <Text><Link href=\"/\">合成の祭</Link></Text>\n  </Stack>\n  <Image src=\"../media/fedcba9876543210.png\" alt=\"ロゴ\" />\n  <Text><Link href=\"/exhibitors-2026.html\">出展</Link></Text>\n</Section>\n";
[$status, $body] = $spost('/api/pages/part-header/load', ['initialSource' => $header]);
check($status === 200 && $body['meta'] === null, 'the header is loaded as a page without meta');
[$status, $body] = $spost('/api/pages/part-footer/load', ['initialSource' => "<Link href=\"/\">x</Link>\n"]);
check($status === 422 && $body['reason'] === 'invalid', 'a part must read back as a page, as any page');
check(!str_contains($sread('index.html'), 'wge-site-header'), 'a header not published is on no page');
[$status] = $spost('/api/pages/part-header/publish', ['revision' => 0]);
$top = $sread('index.html');
$enTop = $sread('en/top.html');
check($status === 200 && str_contains($top, "<body>\n<header class=\"wge-site-header\">") && str_contains($sread('exhibitors-2026.html'), 'wge-site-header') && str_contains($enTop, 'wge-site-header'), 'publishing the header writes it into every published page');
check(str_contains($top, '<a href="./">合成の祭</a>') && str_contains($top, 'src="media/fedcba9876543210.png"') && str_contains($top, 'href="exhibitors-2026.html">出展'), "the header's addresses are made relative at depth 0");
check(str_contains($enTop, '<a href="../">合成の祭</a>') && str_contains($enTop, 'src="../media/fedcba9876543210.png"') && str_contains($enTop, 'href="../exhibitors-2026.html">出展'), 'and one folder up at depth 1');
check(!str_contains($top, 'fedcba9876543210.png" content') && str_contains($top, 'og:image" content="https://fest.example/media/0123456789abcdef.png"'), "the picture for sharing is the page's own, not the header's");
check(!is_file($siteDir . '/part-header/index.html') && !is_dir($siteDir . '/part-header'), 'the header has no file of its own');
[$status] = $spost('/api/pages/part-header/draft', ['source' => "<Text>合成の下書き</Text>\n", 'baseRevision' => 0]);
check($status === 200 && !str_contains($sread('index.html'), '合成の下書き'), "the header's draft is on no page");
[$status] = $spost('/api/pages/part-footer/load', ['initialSource' => "<Text size=\"sm\">© 合成の祭</Text>\n"]);
[$status] = $spost('/api/pages/part-footer/publish', ['revision' => 0]);
check($status === 200 && str_contains($sread('index.html'), "</main>\n<footer class=\"wge-site-footer\">\n  <p class=\"wge-text wge-size-sm\">© 合成の祭</p>\n</footer>"), 'the footer goes after the page');
[$status, $body] = $spost('/api/pages/part-footer/meta', ['title' => '題']);
check($status === 409 && $body['reason'] === 'part', 'a part takes no title');
[$status, $body] = $spost('/api/pages/part-footer/delete', []);
check($status === 409 && $body['reason'] === 'part', 'a part is not deleted');
[, $body] = $siteApi->handle('GET', '/api/pages', '', []);
check(!in_array('part-header', array_column($body['pages'], 'id'), true) && $body['parts'][0]['loaded'] === true && $body['parts'][0]['published'] === true && is_int($body['parts'][0]['savedAt']), 'the parts are listed apart, loaded and published');
check(is_string($body['parts'][0]['source']) && str_contains($body['parts'][0]['source'], '合成の祭') && !str_contains($body['parts'][0]['source'], '合成の下書き') && $body['parts'][1]['source'] === "<Text size=\"sm\">© 合成の祭</Text>\n", 'the parts come with their published source, never the draft');
[$status] = $spost('/api/pages/noimg/load', ['initialSource' => "<Text>絵なし</Text>\n", 'meta' => ['title' => '絵なし', 'path' => 'plain.html']]);
[$status] = $spost('/api/pages/noimg/publish', ['revision' => 0]);
$plain = $sread('plain.html');
check($status === 200 && str_contains($plain, 'wge-site-header') && str_contains($plain, 'wge-site-footer') && !str_contains($plain, 'og:image'), 'a page published later gets the parts, and no picture for sharing from the header');
[$status] = $spost('/api/pages/part-header/undo-publish', ['versionId' => $liveIn('part-header')]);
check($status === 200 && !str_contains($sread('index.html'), 'wge-site-header') && !str_contains($sread('plain.html'), 'wge-site-header') && str_contains($sread('plain.html'), 'wge-site-footer'), 'taking the header back removes it from every page');

// A stylesheet WGE did not write is not replaced.
$plainDir = sys_get_temp_dir() . '/wge-test-pages-' . bin2hex(random_bytes(4));
mkdir($plainDir);
file_put_contents($plainDir . '/style.css', 'theirs');
$plainApi = new Api(TestDb::open('sqlite::memory:'), $plainDir, $format, $renderer, site: new Site('合成', $schema));
[, $body] = $plainApi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $links]), $json);
check($body['meta'] === ['title' => 'トップページ', 'date' => '', 'description' => '', 'path' => 'index.html', 'livePath' => null], 'a page opened without its title gets the fields as it is written now');
[$status, $body] = $plainApi->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check($status === 409 && $body['path'] === 'style.css' && file_get_contents($plainDir . '/style.css') === 'theirs' && !is_file($plainDir . '/index.html'), 'a stylesheet WGE did not write stops the publish');
[, $body] = $plainApi->handle('GET', '/api/pages', '', []);
check($body['pages'][0]['path'] === 'index.html' && $body['pages'][0]['livePath'] === null, '"top" is written to index.html when no path is given');
[$status, $body] = $plainApi->handle('POST', '/api/pages/top/meta', json_encode(['title' => '題']), $json);
check($status === 200 && $body['meta']['path'] === 'index.html', 'a title change without a path keeps it');
$plainApi = null;
removeTree($plainDir);

// A database made before paths gets the column and the list of files. (Made by hand, as above.)
if (TestDb::sqliteOnly('a table of an older version, made by hand')) {
    $oldFile = sys_get_temp_dir() . '/wge-test-old-' . bin2hex(random_bytes(4)) . '.sqlite';
    $old = TestDb::connect('sqlite:' . $oldFile);
    $old->exec("CREATE TABLE pages (id TEXT PRIMARY KEY, draft_source TEXT NOT NULL, draft_revision INTEGER NOT NULL, draft_saved_at INTEGER, published INTEGER, next_id INTEGER NOT NULL)");
    $old->exec("CREATE TABLE page_meta (id TEXT PRIMARY KEY REFERENCES pages(id), title TEXT NOT NULL, date TEXT NOT NULL, description TEXT NOT NULL DEFAULT '')");
    $old->exec("INSERT INTO pages VALUES ('top', '', 0, NULL, NULL, 1)");
    $old->exec("INSERT INTO page_meta VALUES ('top', '合成の古いトップ', '', '')");
    $old = null;
    $oldDb = TestDb::open('sqlite:' . $oldFile);
    $columns = array_column($oldDb->query('PRAGMA table_info(page_meta)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $tables = $oldDb->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    $kept = $oldDb->query("SELECT title, path FROM page_meta WHERE id = 'top'")->fetch(PDO::FETCH_ASSOC);
    check(in_array('path', $columns, true) && in_array('site_files', $tables, true) && $kept === ['title' => '合成の古いトップ', 'path' => null], 'an older database gets the path column and the list of files, keeping its rows');
    $oldDb = null;
    gc_collect_cycles();
    @unlink($oldFile);
}

// An Embed of a page of this site is made relative at each depth, keeping its query (rendering.md §7.2).
$embedSource = "<Section>\n  <Embed src=\"/map/viewer.html?v=1\" title=\"全体マップ\" ratio=\"3:4\" />\n  <Embed src=\"https://www.google.com/maps/embed?pb=1&amp;z=2\" title=\"地図\" />\n</Section>\n";
foreach (['emb0' => ['embed.html', 'map/viewer.html?v=1'], 'emb1' => ['x/embed.html', '../map/viewer.html?v=1'], 'emb2' => ['x/y/embed.html', '../../map/viewer.html?v=1']] as $id => [$path, $want]) {
    $spost("/api/pages/{$id}/load", ['initialSource' => $embedSource, 'meta' => ['title' => '埋め込み', 'path' => $path]]);
    [$status] = $spost("/api/pages/{$id}/publish", ['revision' => 0]);
    $html = $sread($path);
    check($status === 200 && str_contains($html, '<iframe class="wge-embed wge-embed-ratio-3-4" src="' . $want . '" title="全体マップ" loading="lazy"></iframe>') && str_contains($html, 'src="https://www.google.com/maps/embed?pb=1&amp;z=2"'), "an embedded page of this site is relative at {$path}; a map stays as written");
}

$siteApi = null;
removeTree($siteDir);

// ------------------------------------------------------- part 7: a blog's header and footer (blog.md §8)

$partsDir = sys_get_temp_dir() . '/wge-test-blog-parts-' . bin2hex(random_bytes(4));
$partsDb = TestDb::open('sqlite::memory:');
$partsApi = new Api($partsDb, $partsDir, $format, $renderer, siteUrl: 'https://fest.example/blog/', blog: new Blog('合成のお知らせ', $format, $renderer, 'https://fest.example/blog/'));
$ppost = static fn (string $path, array $body) => $partsApi->handle('POST', $path, json_encode($body), $json);
$pread = static fn (string $path): string => (string) @file_get_contents($partsDir . '/' . $path);
$livePart = static function (string $id) use ($partsApi): int {
    [, $body] = $partsApi->handle('GET', "/api/pages/{$id}/versions", '', []);
    return array_values(array_filter($body['versions'], static fn (array $v) => $v['live']))[0]['id'];
};

[$status, $body] = $partsApi->handle('GET', '/api/ping', '', []);
check($status === 200 && ($body['parts'] ?? null) === true && ($body['blog'] ?? null) === true && !isset($body['site']), 'ping says a blog has a header and footer too');
[, $body] = (new Api(TestDb::open('sqlite::memory:'), $partsDir . '-plain', $format, $renderer))->handle('GET', '/api/ping', '', []);
check(!isset($body['parts']), 'a single page has no parts');

$ppost('/api/pages/20261120-aaaa/load', ['initialSource' => $post, 'meta' => ['title' => '合成の記事', 'date' => '2026-11-20']]);
$ppost('/api/pages/20261120-aaaa/publish', ['revision' => 0]);
$ppost('/api/pages/20261121-bbbb/load', ['initialSource' => $post, 'meta' => ['title' => '合成の下書き', 'date' => '2026-11-21']]);
$beforeContents = $pread('index.html');
$beforePost = $pread('20261120-aaaa/index.html');
$beforeFeed = $pread('feed.xml');

[$status, $body] = $partsApi->handle('GET', '/api/pages', '', []);
check($status === 200 && array_column($body['parts'] ?? [], 'id') === ['part-header', 'part-footer'] && !$body['parts'][0]['loaded'] && $body['parts'][0]['source'] === null, 'the list has the header and footer apart, not made yet');
foreach (['part-other', 'part-x1'] as $bad) {
    [$status] = $ppost("/api/pages/{$bad}/load", ['initialSource' => $post]);
    check($status === 404, "only the header and footer are parts: {$bad}");
}
[$status, $body] = $ppost('/api/pages/part-header/load', ['initialSource' => $post, 'meta' => ['title' => '題', 'date' => '2026-11-20']]);
check($status === 409 && $body['reason'] === 'part', 'a part has no title nor date');

$header = "<Section background=\"primary\" padding=\"sm\" width=\"wide\">\n  <Stack direction=\"horizontal\" justify=\"between\" align=\"center\">\n    <Image src=\"../media/0123456789abcdef.png\" alt=\"合成の祭\" width=\"120\" height=\"40\" />\n    <Text><Link href=\"/\">ホーム</Link>・<Link href=\"/exhibitors.html\">出展</Link>・<Link href=\"./\">ブログ</Link>・<Link href=\"https://other.example/a\">よそ</Link></Text>\n  </Stack>\n</Section>\n";
$footer = "<Section background=\"inverse\" padding=\"md\">\n  <Text size=\"sm\">合成の祭 実行委員会</Text>\n</Section>\n";
[$status, $body] = $ppost('/api/pages/part-header/load', ['initialSource' => $header]);
check($status === 200 && $body['meta'] === null, 'the header opens without a title');
[$status, $body] = $ppost('/api/pages/part-header/meta', ['title' => '題', 'date' => '2026-11-20']);
check($status === 409 && $body['reason'] === 'part', 'nor can one be given later');
[$status, $body] = $ppost('/api/pages/part-header/delete', []);
check($status === 409 && $body['reason'] === 'part', 'a part is not deleted');
$partsApi->rebuildSite();
check($pread('index.html') === $beforeContents && $pread('20261120-aaaa/index.html') === $beforePost && $pread('feed.xml') === $beforeFeed, 'a header only drafted changes no byte of the blog');
check(!is_dir($partsDir . '/part-header'), 'nor writes a folder for it');

[$status] = $ppost('/api/pages/part-header/publish', ['revision' => 0]);
$contents = $pread('index.html');
$page = $pread('20261120-aaaa/index.html');
check($status === 200 && !is_dir($partsDir . '/part-header'), 'publishing the header writes no page of its own');
check(str_contains($page, '<header class="wge-site-header">') && strpos($page, '<header class="wge-site-header">') < strpos($page, '<main class="wge-page">'), 'a published post gets the header before its text');
check(str_contains($contents, '<header class="wge-site-header">') && strpos($contents, '</header>') < strpos($contents, '<main class="wge-page">'), 'so does the contents page');
check(str_contains($page, 'src="../media/0123456789abcdef.png"') && str_contains($contents, 'src="media/0123456789abcdef.png"'), "the header's picture is found from a post and from the contents page");
check(str_contains($page, 'href="/exhibitors.html"') && str_contains($contents, 'href="/exhibitors.html"') && str_contains($page, 'href="/"') && str_contains($contents, 'href="./"') && str_contains($page, 'href="https://other.example/a"'), "the header's links from the root of the larger site stay as written");
check(str_contains($page, '<p class="wge-post-crumb">') && strpos($page, '<p class="wge-post-crumb">') > strpos($page, '<main class="wge-page">'), "a post's frame stays inside its main");
check(!is_file($partsDir . '/20261121-bbbb/index.html'), 'a draft post is not written by it');
[, $body] = $partsApi->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['20261121-bbbb', '20261120-aaaa'] && $body['parts'][0]['published'] && $body['parts'][0]['source'] === $header, 'the parts never show among the posts; the published header is given to the editor');
check(!str_contains($pread('feed.xml'), 'part-') && !str_contains($contents, 'part-header'), 'nor in the feed or the contents page');

$ppost('/api/pages/part-header/draft', ['source' => "<Section>\n  <Text>合成の書きかけ</Text>\n</Section>\n", 'baseRevision' => 0]);
$ppost('/api/pages/20261120-aaaa/draft', ['source' => $post . "<Section>\n  <Text>二版</Text>\n</Section>\n", 'baseRevision' => 0]);
$ppost('/api/pages/20261120-aaaa/publish', ['revision' => 1]);
check(!str_contains($pread('20261120-aaaa/index.html'), '合成の書きかけ') && str_contains($pread('20261120-aaaa/index.html'), '二版') && str_contains($pread('20261120-aaaa/index.html'), 'href="/exhibitors.html"'), "a header's draft is never in a page; its published version is");

$ppost('/api/pages/part-footer/load', ['initialSource' => $footer]);
$ppost('/api/pages/part-footer/publish', ['revision' => 0]);
$page = $pread('20261120-aaaa/index.html');
check(str_contains($page, '<footer class="wge-site-footer">') && strpos($page, '</main>') < strpos($page, '<footer class="wge-site-footer">') && str_contains($pread('index.html'), '合成の祭 実行委員会'), 'the footer goes after main, in the posts and the contents page');

$partsApi->rebuildSite();
check(str_contains($pread('index.html'), 'src="media/0123456789abcdef.png"') && str_contains($pread('20261120-aaaa/index.html'), '<footer class="wge-site-footer">'), 'writing the blog again keeps its parts');

[$status, $body] = $ppost('/api/pages/part-header/undo-publish', ['versionId' => $livePart('part-header')]);
check($status === 200 && $body['published'] === null && !str_contains($pread('20261120-aaaa/index.html'), 'wge-site-header') && !str_contains($pread('index.html'), 'wge-site-header'), 'taking the header back takes it out of every page');
$ppost('/api/pages/part-footer/undo-publish', ['versionId' => $livePart('part-footer')]);
check($pread('index.html') === $beforeContents, 'with neither part published, the contents page is as before, to the byte');

$partsApi = null;
removeTree($partsDir);

// ------------------------------------------------------- part 8: a site with a blog (site.md §9)

// A blog as it was run before (blog.md): its folder is the site's blog/, with a post that has a picture.
$sbDir = sys_get_temp_dir() . '/wge-test-siteblog-' . bin2hex(random_bytes(4));
mkdir($sbDir . '/blog', 0775, true);
mkdir($sbDir . '/css');
file_put_contents($sbDir . '/index.html', 'not written by WGE');
file_put_contents($sbDir . '/css/style.css', 'not written by WGE');
$sbFile = sys_get_temp_dir() . '/wge-test-siteblog-' . bin2hex(random_bytes(4)) . '.sqlite';
$sbDb = TestDb::open('sqlite:' . $sbFile);
$asBlog = new Api($sbDb, $sbDir . '/blog', $format, $renderer, siteUrl: 'https://fest.example/blog/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'));
$bp = static fn (Api $api, string $path, array $body) => $api->handle('POST', $path, json_encode($body), $json);
[, $media] = $bp($asBlog, '/api/media', ['data' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat("\1", 40))]);
$pic = basename($media['src']);
$postSource = "<Section>\n  <Text>合成の記事<Link href=\"/about.html\">について</Link></Text>\n  <Image src=\"../media/{$pic}\" alt=\"合成\" />\n</Section>\n";
$bp($asBlog, '/api/pages/20261120-aaaa/load', ['initialSource' => $postSource, 'meta' => ['title' => '合成の記事', 'date' => '2026-11-20']]);
$bp($asBlog, '/api/pages/20261120-aaaa/publish', ['revision' => 0]);
$bp($asBlog, '/api/pages/20261121-bbbb/load', ['initialSource' => "<Text>下書き</Text>\n"]);
check(is_file($sbDir . '/blog/20261120-aaaa/index.html') && is_file($sbDir . '/blog/media/' . $pic), 'the blog as it was: a post and its picture under its own folder');
$asBlog = null;

// The same data as a site with a blog: the pictures move to the site's media/ (as the move to it does).
mkdir($sbDir . '/media');
copy($sbDir . '/blog/media/' . $pic, $sbDir . '/media/' . $pic);
$sb = new Api($sbDb, $sbDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$sbp = static fn (string $path, array $body) => $sb->handle('POST', $path, json_encode($body), $json);
$sbr = static fn (string $path): string => (string) @file_get_contents($sbDir . '/' . $path);
[, $body] = $sb->handle('GET', '/api/ping', '', []);
check(($body['site'] ?? null) === true && ($body['blog'] ?? null) === true && $body['siteUrl'] === 'https://fest.example/', 'ping says a site with a blog');
$rebuilt = $sb->rebuildSite();
check($rebuilt === ['20261120-aaaa'], 'a rebuild writes the published post again: ' . json_encode($rebuilt));
$sbPost = $sbr('blog/20261120-aaaa/index.html');
check(str_contains($sbPost, 'src="../../media/' . $pic . '"') && str_contains($sbPost, 'href="../../about.html"') && str_contains($sbPost, 'href="../style.css"'), "a post's picture and links are made relative to blog/<id>/");
check(str_contains($sbPost, '<meta property="og:url" content="https://fest.example/blog/20261120-aaaa/">') && str_contains($sbPost, '<meta property="og:image" content="https://fest.example/media/' . $pic . '">') && str_contains($sbPost, 'og:site_name" content="合成のブログ"'), "a post's address and picture for sharing are where they are seen");
check(str_contains($sbPost, 'class="wge-post-head"') && str_contains($sbPost, '<a href="../"><span aria-hidden="true">‹&nbsp;</span>合成のブログ</a>'), 'a post keeps its frame');
$sbContents = $sbr('blog/index.html');
check(str_contains($sbContents, 'href="20261120-aaaa/"') && str_contains($sbContents, 'src="../media/' . $pic . '"'), "the contents page lists the post, its picture from the site's media/");
check(str_contains($sbr('blog/feed.xml'), '<link>https://fest.example/blog/20261120-aaaa/</link>') && is_file($sbDir . '/blog/style.css'), 'the feed links the post where it is seen');
check(str_contains($sbContents, '<link rel="alternate" type="application/rss+xml" title="合成のブログ" href="feed.xml">') && str_contains($sbPost, '<link rel="alternate" type="application/rss+xml" title="合成のブログ" href="../feed.xml">'), 'the site\'s blog\'s pages say where its feed is (blog.md §17)');
check($sbr('index.html') === 'not written by WGE' && $sbr('css/style.css') === 'not written by WGE' && !is_file($sbDir . '/style.css'), 'files WGE did not write stay, and no page of the site is written yet');
check($sbr('sitemap.xml') === $sitemapAt(['https://fest.example/blog/' => null, 'https://fest.example/blog/20261120-aaaa/' => $publishedAt($sbDb, '20261120-aaaa')]), 'the sitemap has the blog and its post, which says when it was published: ' . $sbr('sitemap.xml'));

// The list: "pages" stay the blog's posts, as a front made for the blog reads them; the site's pages come apart.
[, $body] = $sb->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['20261120-aaaa', '20261121-bbbb'] && array_unique(array_column($body['pages'], 'kind')) === ['post'] && !array_key_exists('path', $body['pages'][0]), 'the posts are the pages of the list, with no path');
check(($body['sitePages'] ?? null) === [] && count($body['parts']) === 2, "the site's pages and parts come apart");

// A page of the site, and a post: told by the path given when they are made.
[$status, $body] = $sbp('/api/pages/about/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">について</Heading>\n</Section>\n", 'meta' => ['title' => 'について', 'path' => 'about.html']]);
check($status === 200 && $body['meta']['kind'] === 'page' && $body['meta']['path'] === 'about.html', 'a new page with a path is a page of the site');
[$status, $body] = $sbp('/api/pages/20261122-cccc/load', ['initialSource' => "<Text>新しい記事</Text>\n", 'meta' => ['title' => '新しい記事', 'date' => '2026-11-22']]);
check($status === 200 && $body['meta'] === ['title' => '新しい記事', 'date' => '2026-11-22', 'description' => '', 'kind' => 'post'], 'a new page with a date and no path is a post');
[$status, $body] = $sbp('/api/pages/20261123-dddd/load', ['initialSource' => '', 'meta' => ['title' => '日付なし']]);
check($status === 422 && $body['reason'] === 'invalid-date', 'a post needs its date');
[$status, $body] = $sbp('/api/pages/20261122-cccc/meta', ['title' => '新しい記事', 'date' => '2026-11-22', 'path' => 'post.html']);
check($status === 422 && $body['reason'] === 'invalid-path', 'a post is given no path afterwards');
[$status, $body] = $sbp('/api/pages/top/load', ['initialSource' => "<Text>合成のトップ</Text>\n"]);
check($status === 200 && $body['meta']['kind'] === 'page' && $body['meta']['path'] === 'index.html', 'the top page is the first page of the site, not the contents of the blog');
[$status, $body] = $sbp('/api/pages/top/publish', ['revision' => 0]);
check($status === 409 && $body['reason'] === 'path-occupied' && $sbr('index.html') === 'not written by WGE', 'the site\'s first page is not written over a file WGE did not write');
[$status] = $sbp('/api/pages/about/publish', ['revision' => 0]);
[$status2] = $sbp('/api/pages/20261122-cccc/publish', ['revision' => 0]);
check($status === 200 && $status2 === 200 && str_contains($sbr('about.html'), '<title>について – 合成の祭</title>') && str_contains($sbr('blog/20261122-cccc/index.html'), '新しい記事') && str_contains($sbr('blog/index.html'), 'href="20261122-cccc/"'), 'a page goes where its path says, a post under blog/');
check(!is_file($sbDir . '/20261122-cccc.html') && is_file($sbDir . '/style.css'), 'a post is not written as a page of the site');
check($sbr('sitemap.xml') === $sitemapAt(['https://fest.example/about.html' => $publishedAt($sbDb, 'about'), 'https://fest.example/blog/' => null, 'https://fest.example/blog/20261122-cccc/' => $publishedAt($sbDb, '20261122-cccc'), 'https://fest.example/blog/20261120-aaaa/' => $publishedAt($sbDb, '20261120-aaaa')]), 'the sitemap has the pages, then the blog and its posts, newest first: ' . $sbr('sitemap.xml'));
[, $body] = $sb->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['20261122-cccc', '20261120-aaaa', '20261121-bbbb'] && array_column($body['sitePages'], 'id') === ['top', 'about'] && $body['sitePages'][1]['livePath'] === 'about.html' && $body['sitePages'][1]['kind'] === 'page', 'the list has the posts by date and the pages by path');

// The header goes on the pages and the posts, made relative to each.
$sbp('/api/pages/part-header/load', ['initialSource' => "<Text><Link href=\"/\">合成の祭</Link></Text>\n"]);
[$status] = $sbp('/api/pages/part-header/publish', ['revision' => 0]);
check($status === 200 && str_contains($sbr('about.html'), '<a href="./">合成の祭</a>') && str_contains($sbr('blog/20261120-aaaa/index.html'), "<header class=\"wge-site-header\">\n  <p class=\"wge-text\"><a href=\"../../\">合成の祭</a></p>") && str_contains($sbr('blog/index.html'), '<a href="../">合成の祭</a>'), 'the header is on the pages, the posts and the contents page, relative to each');
check($sbr('index.html') === 'not written by WGE', 'and not on a file WGE did not write');

// Taking a post back, and deleting one: the posts stay apart from the pages.
[, $versions] = $sb->handle('GET', '/api/pages/20261120-aaaa/versions', '', []);
[$status] = $sbp('/api/pages/20261120-aaaa/undo-publish', ['versionId' => $versions['versions'][0]['id']]);
check($status === 200 && !is_dir($sbDir . '/blog/20261120-aaaa') && !str_contains($sbr('blog/index.html'), '20261120-aaaa') && !str_contains($sbr('sitemap.xml'), '20261120-aaaa'), 'a post taken back leaves the blog, its contents and the sitemap');
[$status] = $sbp('/api/pages/20261121-bbbb/delete', []);
[, $body] = $sb->handle('GET', '/api/deleted-pages', '', []);
check($status === 200 && array_column($body['pages'], 'id') === ['20261121-bbbb'] && $body['sitePages'] === [], 'a deleted post is listed with the posts');
[$status] = $sbp('/api/pages/about/meta', ['title' => 'について', 'path' => '20261122-cccc.html']);
check($status === 200, "a page may take a path like a post's id: posts have no path to take");

$sb = null;
$sbDb = null;
gc_collect_cycles();
@unlink($sbFile);
removeTree($sbDir);


// ------------------------------------------------------- part 9: the posts on either side (blog.md §10)

$pgDir = sys_get_temp_dir() . '/wge-test-pager-' . bin2hex(random_bytes(4));
$pg = new Api(TestDb::open('sqlite::memory:'), $pgDir, $format, $renderer, siteUrl: 'https://fest.example/blog/', blog: new Blog('合成のお知らせ', $format, $renderer, 'https://fest.example/blog/'));
$pgPost = static fn (string $path, array $body) => $pg->handle('POST', $path, json_encode($body), $json);
$pgRead = static fn (string $id): string => (string) @file_get_contents($pgDir . '/' . $id . '/index.html');
$pgBody = static fn (string $title): string => "<Section padding=\"lg\" width=\"narrow\">\n  <Heading level=\"1\">{$title}</Heading>\n</Section>\n";
$pgPager = static function (string $html): string {
    $at = strpos($html, '<nav class="wge-post-pager"');
    return $at === false ? '' : substr($html, $at, strpos($html, '</nav>', $at) - $at);
};
foreach ([['20261101-aaaa', '合成の一', '2026-11-01'], ['20261110-bbbb', '合成の二 <b>&"', '2026-11-10'], ['20261120-cccc', '合成の三', '2026-11-20']] as [$id, $title, $date]) {
    $pgPost("/api/pages/{$id}/load", ['initialSource' => $pgBody('合成'), 'meta' => ['title' => $title, 'date' => $date]]);
}
$pgPost('/api/pages/20261101-aaaa/publish', ['revision' => 0]);
check($pgPager($pgRead('20261101-aaaa')) === '' && str_contains($pgRead('20261101-aaaa'), "<div class=\"wge-post-foot\">\n  <div><a class=\"wge-post-back\" href=\"../\"><span aria-hidden=\"true\">‹&nbsp;</span>記事の一覧へ</a></div>\n</div>\n"), 'a post alone has no posts on either side, and its foot is as before');
$pgPost('/api/pages/20261120-cccc/publish', ['revision' => 0]);
check(str_contains($pgPager($pgRead('20261101-aaaa')), '<a class="wge-post-pager-link wge-post-newer" href="../20261120-cccc/" rel="next"><span class="wge-post-pager-label">次の記事<span aria-hidden="true">&nbsp;›</span></span><span class="wge-post-pager-title">合成の三</span></a>'), 'publishing a newer post links the older one to it');
check(str_contains($pgPager($pgRead('20261120-cccc')), 'href="../20261101-aaaa/" rel="prev"') && !str_contains($pgRead('20261120-cccc'), 'wge-post-newer'), 'the newest post links only to the one before it');
check(!str_contains($pgRead('20261101-aaaa'), '20261110-bbbb') && !is_file($pgDir . '/20261110-bbbb/index.html'), 'a draft is never linked, nor written');
$pgPost('/api/pages/20261110-bbbb/publish', ['revision' => 0]);
$middle = $pgPager($pgRead('20261110-bbbb'));
check(str_contains($middle, 'href="../20261101-aaaa/" rel="prev"') && str_contains($middle, 'href="../20261120-cccc/" rel="next"') && strpos($middle, 'wge-post-older') < strpos($middle, 'wge-post-newer'), 'a post in the middle links to both, the older first');
check(str_contains($pgPager($pgRead('20261101-aaaa')), 'href="../20261110-bbbb/"') && str_contains($pgPager($pgRead('20261120-cccc')), 'href="../20261110-bbbb/"') && !str_contains($pgPager($pgRead('20261101-aaaa')), '20261120-cccc'), 'publishing it between two moves their links to it');
check(str_contains($pgPager($pgRead('20261101-aaaa')), '<span class="wge-post-pager-title">合成の二 &lt;b&gt;&amp;&quot;</span>') && !str_contains($pgRead('20261101-aaaa'), '<b>&'), "a neighbour's title is escaped");
$pgPost('/api/pages/20261120-cccc/meta', ['title' => '合成の三・改', 'date' => '2026-11-20']);
check(str_contains($pgPager($pgRead('20261110-bbbb')), '合成の三・改'), "a new title shows in the posts next to it");
$pgPost('/api/pages/20261101-aaaa/meta', ['title' => '合成の一', 'date' => '2026-11-30']);
check(str_contains($pgPager($pgRead('20261120-cccc')), 'href="../20261101-aaaa/" rel="next"') && str_contains($pgPager($pgRead('20261110-bbbb')), 'href="../20261120-cccc/" rel="next"') && !str_contains($pgRead('20261110-bbbb'), 'href="../20261101-aaaa/"'), 'a new date moves a post among the others');
[, $pgVersions] = $pg->handle('GET', '/api/pages/20261120-cccc/versions', '', []);
$pgPost('/api/pages/20261120-cccc/undo-publish', ['versionId' => array_values(array_filter($pgVersions['versions'], static fn (array $v) => $v['live']))[0]['id']]);
check(!is_file($pgDir . '/20261120-cccc/index.html') && str_contains($pgPager($pgRead('20261110-bbbb')), 'href="../20261101-aaaa/" rel="next"') && !str_contains($pgRead('20261110-bbbb'), '20261120-cccc'), 'taking a post back joins the posts on either side of it');
$pg->rebuildSite();
check(str_contains($pgPager($pgRead('20261101-aaaa')), 'href="../20261110-bbbb/" rel="prev"'), 'writing the blog again keeps the links');
$pg = null;
removeTree($pgDir);

// In a site with a blog, the posts are under blog/ and link to each other the same way.
$psDir = sys_get_temp_dir() . '/wge-test-pager-site-' . bin2hex(random_bytes(4));
mkdir($psDir);
$ps = new Api(TestDb::open('sqlite::memory:'), $psDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$psPost = static fn (string $path, array $body) => $ps->handle('POST', $path, json_encode($body), $json);
$psPost('/api/pages/top/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成の祭', 'path' => 'index.html']]);
$psPost('/api/pages/top/publish', ['revision' => 0]);
foreach ([['20261101-aaaa', '合成の一', '2026-11-01'], ['20261110-bbbb', '合成の二', '2026-11-10']] as [$id, $title, $date]) {
    $psPost("/api/pages/{$id}/load", ['initialSource' => $pgBody('合成'), 'meta' => ['title' => $title, 'date' => $date]]);
    $psPost("/api/pages/{$id}/publish", ['revision' => 0]);
}
$older = (string) @file_get_contents($psDir . '/blog/20261101-aaaa/index.html');
check(str_contains($older, 'href="../20261110-bbbb/" rel="next"') && !str_contains((string) @file_get_contents($psDir . '/index.html'), 'wge-post-pager'), "a site's blog's posts link to each other, and the site's own pages have no such links");
$ps = null;
removeTree($psDir);

// ------------------------------------------------------- part 10: a picture with a link (rendering.md §7.7)

// In a site, a logo that links to the top is found from every depth, the blog's posts too.
$ilDir = sys_get_temp_dir() . '/wge-test-imagelink-' . bin2hex(random_bytes(4));
mkdir($ilDir);
$il = new Api(TestDb::open('sqlite::memory:'), $ilDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$ilPost = static fn (string $path, array $body) => $il->handle('POST', $path, json_encode($body), $json);
$ilPost('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"合成の祭\" width=\"78\" height=\"32\" href=\"/\" />\n</Section>\n"]);
$ilPost('/api/pages/part-header/publish', ['revision' => 0]);
$ilPost('/api/pages/top/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成の祭', 'path' => 'index.html']]);
$ilPost('/api/pages/top/publish', ['revision' => 0]);
$ilPost('/api/pages/20261101-aaaa/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成の一', 'date' => '2026-11-01']]);
$ilPost('/api/pages/20261101-aaaa/publish', ['revision' => 0]);
check(str_contains((string) @file_get_contents($ilDir . '/index.html'), '<a class="wge-image-link" href="./"><img class="wge-image" src="media/0123456789abcdef.png"'), "a site's logo links to its top from the top page");
check(str_contains((string) @file_get_contents($ilDir . '/blog/20261101-aaaa/index.html'), '<a class="wge-image-link" href="../../"><img class="wge-image" src="../../media/0123456789abcdef.png"'), "and from a post of its blog, two folders down");
$il = null;
removeTree($ilDir);

// ------------------------------------------------------- part 11: a site's data types (data.md)

// What a list writes from a thing's address or picture is checked again as it is written (site.md §3.1):
// the values were checked when saved, by the type as it was then, and a type changed since may take a
// text as an address. One of another kind than http, https (and a link's mailto, tel) is not written.
$guardData = Data::fromDeclaration(['version' => 1, 'types' => [[
    'id' => 'sponsor', 'label' => '協賛', 'title' => 'name',
    'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true], ['name' => 'photo', 'label' => '写真', 'type' => 'image'], ['name' => 'site', 'label' => 'サイト', 'type' => 'url']],
    'card' => ['image' => 'photo', 'meta' => ['site'], 'button' => 'site'], 'table' => ['name', 'site'], 'logo' => ['image' => 'photo', 'url' => 'site'],
]]]);
$guardThings = [
    ['id' => 'data-sponsor-a', 'values' => ['name' => 'A', 'photo' => 'javascript:alert(1)', 'site' => 'javascript:alert(document.domain)']],
    ['id' => 'data-sponsor-b', 'values' => ['name' => 'B', 'photo' => 'data:image/svg+xml,x', 'site' => " JAVA\tSCRIPT:alert(2)"]],
    ['id' => 'data-sponsor-c', 'values' => ['name' => 'C', 'photo' => '../media/0123456789abcdef.png', 'site' => 'https://ok.example/']],
];
$guardOut = '';
foreach (['cards', 'table', 'logos'] as $guardView) {
    $guardOut .= (string) $guardData->render(['type' => 'sponsor', 'view' => $guardView], static fn (string $t): array => $guardThings, '', static fn (string $v): string => Site::relative($v, ''), 'index.html');
}
preg_match_all('/(?:href|src)="([^"]*)"/', $guardOut, $guardM);
check($guardM[1] !== [] && array_filter($guardM[1], static fn (string $v): bool => preg_match('/^\s*(?:java|data|vb)/i', html_entity_decode($v)) === 1) === [] && in_array('https://ok.example/', $guardM[1], true) && in_array('media/0123456789abcdef.png', $guardM[1], true),
    'a list writes no address of a thing that is not of a kind a browser may follow or load (a type changed since it was saved): ' . json_encode($guardM[1], JSON_UNESCAPED_UNICODE));
check(str_contains($guardOut, '>javascript:alert(document.domain)</') && str_contains($guardOut, 'wge-logo-link'), 'such an address is shown as words, not a link; the logo is there without a link');

// The shared cases (fixtures/data.json), run by data-core.mjs too.
$dataFixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/data.json'), true, 512, JSON_THROW_ON_ERROR);
$fixtureData = Data::fromDeclaration(['version' => 1, 'types' => [$dataFixture['declared']]]);
check($fixtureData->forEditor() === [$dataFixture['editor']], 'data.json: the editor gets the declared type as written there: ' . json_encode($fixtureData->forEditor(), JSON_UNESCAPED_UNICODE));
$fixtureType = $fixtureData->type('event');
foreach ($dataFixture['cases'] as $c) {
    $error = Data::checkEntry($fixtureType, $c['source']);
    check($error === $c['error'], "data.json: {$c['name']}: " . json_encode($error, JSON_UNESCAPED_UNICODE));
    if ($c['error'] === null) {
        check(Data::firstMissing($fixtureType, $c['source']) === $c['missing'], "data.json: {$c['name']}: missing");
        check(Data::titleOf($fixtureType, $c['source']) === $c['title'], "data.json: {$c['name']}: title");
    }
    // The names of values the type does not have (site-settings.md §6.2.2), as data-core.mjs's unknownFields.
    if (array_key_exists('unknown', $c)) {
        check(Data::unknownFields($fixtureType, $c['source']) === $c['unknown'], "data.json: {$c['name']}: unknown");
    }
}

// The declaration as the form of the editions' screen changes it (fixtures/declarations.json, run by
// the editor's types-core.test.mjs too): the form's own rules, asked of Data::fromDeclaration here.
$decl = json_decode((string) file_get_contents(__DIR__ . '/fixtures/declarations.json'), true, 512, JSON_THROW_ON_ERROR);
$declKey = static function (array $declaration): ?string {
    try {
        Data::fromDeclaration($declaration);
        return null;
    } catch (DataError $e) {
        return $e->key;
    }
};
// A type with a field of every kind (f_<kind>, after its title) and another type for a ref to point to.
$declField = static fn (string $kind, string $name): array => ['name' => $name, 'label' => $name, 'type' => $kind] + ($kind === 'choice' ? ['values' => ['a']] : []) + ($kind === 'ref' ? ['to' => 'other'] : []);
$declOf = static function (array $extra = [], array $more = [], array $field = []) use ($decl, $declField): array {
    $fields = [['name' => 'title', 'label' => '題名', 'type' => 'text']];
    foreach ($decl['kinds'] as $kind) {
        $fields[] = array_merge($declField($kind, "f_{$kind}"), $kind === ($field['kind'] ?? null) ? $field['with'] : []);
    }
    return ['version' => 1, 'types' => [array_merge(['id' => 'one', 'label' => '一', 'title' => 'title', 'fields' => array_merge($fields, $more)], $extra), ['id' => 'other', 'label' => '他', 'title' => 'n', 'fields' => [['name' => 'n', 'label' => 'n', 'type' => 'text']]]]];
};
check($declKey($declOf()) === null, 'declarations.json: a type with a field of every kind is taken');
check(array_values(array_unique($decl['kinds'])) === $decl['kinds'] && count($decl['kinds']) === 7, 'declarations.json: the kinds');
check($declKey($declOf([], [['name' => 'x', 'label' => 'x', 'type' => 'number']])) === 'types[0].fields[8].type', 'declarations.json: no other kind');
// Where each kind may be put: as the place says (one, or a list of up to its max).
$declAt = static function (string $place, array $names): array {
    $one = count($names) === 1 ? $names[0] : $names;
    return match ($place) {
        'title' => ['title' => $one],
        'sort', 'table' => [$place => $names],
        'card.meta' => ['card' => ['meta' => $names]],
        'links.shown' => ['links' => count($names) === 1 ? [$names[0] => 'f_ref'] : $names],
        'links.via' => ['links' => ['f_text' => $one]],
        'logo.image' => ['logo' => ['image' => $one]],
        'logo.url' => ['logo' => ['image' => 'f_image', 'url' => $one]],
        default => ['card' => [substr($place, 5) => $one]],
    };
};
foreach ($decl['places'] as $place => $rule) {
    foreach ($decl['kinds'] as $kind) {
        $key = $declKey($declOf($declAt($place, ["f_{$kind}"])));
        $takes = in_array($kind, $rule['kinds'], true);
        check(($key === null) === $takes, "declarations.json: {$place} " . ($takes ? 'takes' : 'refuses') . " {$kind} (" . ($key ?? 'taken') . ')');
    }
    // As many as its max of one kind it takes, and one more.
    $kind = $rule['kinds'][0];
    $more = [];
    for ($n = 1; $n <= $rule['max'] + 1; $n++) {
        $more[] = $declField($kind, "m{$n}");
    }
    $names = array_map(static fn (array $f): string => $f['name'], $more);
    if ($rule['max'] > 1) {
        check($declKey($declOf($declAt($place, array_slice($names, 0, $rule['max'])), $more)) === null, "declarations.json: {$place} takes {$rule['max']}");
        check($declKey($declOf($declAt($place, $names), $more)) !== null, "declarations.json: {$place} refuses " . ($rule['max'] + 1));
    } else {
        check($declKey($declOf($declAt($place, array_slice($names, 0, 2)), $more)) !== null, "declarations.json: {$place} takes one, never a list");
    }
}
// How many and how long.
$limits = $decl['limits'];
$declTypes = static fn (int $n): array => ['version' => 1, 'types' => array_map(static fn (int $i): array => ['id' => "t{$i}", 'label' => 't', 'title' => 'n', 'fields' => [['name' => 'n', 'label' => 'n', 'type' => 'text']]], range(1, $n))];
check($declKey($declTypes($limits['types'])) === null && $declKey($declTypes($limits['types'] + 1)) === 'types', "declarations.json: {$limits['types']} types at most");
$declFields = static fn (int $n): array => ['version' => 1, 'types' => [['id' => 't', 'label' => 't', 'title' => 'f1', 'fields' => array_map(static fn (int $i): array => ['name' => "f{$i}", 'label' => 'f', 'type' => 'text'], range(1, $n))]]];
check($declKey($declFields($limits['fields'])) === null && $declKey($declFields($limits['fields'] + 1)) === 'types[0].fields', "declarations.json: {$limits['fields']} fields at most");
$at = static fn (string $kind): string => 'types[0].fields[' . (array_search($kind, $decl['kinds'], true) + 1) . ']';
$declValues = static fn (int $n): array => $declOf([], [], ['kind' => 'choice', 'with' => ['values' => array_map(static fn (int $i): string => "v{$i}", range(1, $n))]]);
check($declKey($declValues($limits['values'])) === null && $declKey($declValues($limits['values'] + 1)) === $at('choice') . '.values', "declarations.json: {$limits['values']} values at most");
check($declKey($declOf(['label' => str_repeat('あ', $limits['label'])])) === null && $declKey($declOf(['label' => str_repeat('あ', $limits['label'] + 1)])) === 'types[0].label', "declarations.json: a name of {$limits['label']} characters at most");
check($declKey($declOf([], [], ['kind' => 'choice', 'with' => ['values' => [str_repeat('あ', $limits['label'])]]])) === null && $declKey($declOf([], [], ['kind' => 'choice', 'with' => ['values' => [str_repeat('あ', $limits['label'] + 1)]]])) === $at('choice') . '.values[0]', 'declarations.json: a value as long as a name');
$declHint = static fn (int $n): array => $declOf([], [], ['kind' => 'url', 'with' => ['hint' => str_repeat('あ', $n)]]);
check($declKey($declHint($limits['hint'])) === null && $declKey($declHint($limits['hint'] + 1)) === $at('url') . '.hint', "declarations.json: a hint of {$limits['hint']} characters at most");
$declNote = static fn (int $n): array => $declOf([], [], ['kind' => 'choice', 'with' => ['notes' => ['a' => str_repeat('あ', $n)]]]);
check($declKey($declNote($limits['note'])) === null && $declKey($declNote($limits['note'] + 1)) === $at('choice') . '.notes.a', "declarations.json: a note of {$limits['note']} characters at most");
foreach ($decl['kinds'] as $kind) {
    $max = $limits['max'][$kind] ?? null;
    $where = $at($kind) . '.max';
    if ($max === null) {
        check($declKey($declOf([], [], ['kind' => $kind, 'with' => ['max' => 1]])) === $where, "declarations.json: no length for {$kind}");
        continue;
    }
    check($declKey($declOf([], [], ['kind' => $kind, 'with' => ['max' => $max]])) === null && $declKey($declOf([], [], ['kind' => $kind, 'with' => ['max' => $max + 1]])) === $where, "declarations.json: a length of {$max} at most for {$kind}");
    check($declKey($declOf([], [], ['kind' => $kind, 'with' => ['max' => 0]])) === $where, "declarations.json: a length of 1 at least for {$kind}");
    check(Data::fromDeclaration($declOf())->type('one')['fields']["f_{$kind}"]['max'] === $limits['maxDefault'][$kind], "declarations.json: {$kind} is {$limits['maxDefault'][$kind]} long without one");
}
$side = $limits['maxSide'];
$declSide = static fn (string $kind, int $n): ?string => $declKey($declOf([], [], ['kind' => $kind, 'with' => ['maxSide' => $n]]));
check($declSide('image', $side['min']) === null && $declSide('image', $side['max']) === null, 'declarations.json: a picture\'s side within its limits');
check($declSide('image', $side['min'] - 1) === $at('image') . '.maxSide' && $declSide('image', $side['max'] + 1) === $at('image') . '.maxSide' && $declSide('text', $side['min']) === $at('text') . '.maxSide', 'declarations.json: a side out of them, or of another kind, is refused');
foreach ($decl['kinds'] as $kind) {
    $key = $declKey($declOf([], [], ['kind' => $kind, 'with' => ['translate' => true]]));
    check(($key === null) === in_array($kind, $limits['translate'], true), "declarations.json: translating {$kind} (" . ($key ?? 'taken') . ')');
}
// The form of an id.
foreach (['type', 'field'] as $what) {
    foreach (['ok' => true, 'refused' => false] as $set => $takes) {
        foreach ($decl['ids'][$what][$set] as $id) {
            $declaration = $what === 'type' ? $declOf(['id' => $id]) : $declOf([], [['name' => $id, 'label' => 'x', 'type' => 'text']]);
            check(($declKey($declaration) === null) === $takes, "declarations.json: the {$what} id " . json_encode($id, JSON_UNESCAPED_UNICODE) . ($takes ? ' is taken' : ' is refused'));
        }
    }
}
foreach ($decl['refused'] as $c) {
    check($declKey($c['declaration']) === $c['key'], "declarations.json: {$c['name']}: " . ($declKey($c['declaration']) ?? 'taken'));
}
foreach ($decl['operations'] as $c) {
    check($declKey($c['before']) === null, "declarations.json: {$c['name']}: before");
    check($c['after'] === null || $declKey($c['after']) === null, "declarations.json: {$c['name']}: after (" . ($c['after'] === null ? 'none' : ($declKey($c['after']) ?? 'taken')) . ')');
}

// The declaration (data.md §2): each mistake is refused, naming where it is.
$okType = ['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
$withType = static fn (array $change): array => ['version' => 1, 'types' => [array_merge($okType, $change)]];
$withField = static fn (array $field): array => ['version' => 1, 'types' => [array_merge($okType, ['fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], $field]])]];
$badDeclarations = [
    'not an object' => [[1], 'types.json'],
    'another version' => [['version' => 2, 'types' => [$okType]], 'version'],
    'no types' => [['version' => 1, 'types' => []], 'types'],
    'an unknown name at the top' => [['version' => 1, 'types' => [$okType], 'theme' => []], 'theme'],
    'a type id in capitals' => [$withType(['id' => 'Event']), 'types[0].id'],
    'a type id with a hyphen' => [$withType(['id' => 'my-event']), 'types[0].id'],
    'two types of one id' => [['version' => 1, 'types' => [$okType, $okType]], 'types[1].id'],
    'an empty label' => [$withType(['label' => ' ']), 'types[0].label'],
    'a label of two lines' => [$withType(['label' => "a\nb"]), 'types[0].label'],
    'an unknown name in a type' => [$withType(['color' => 'red']), 'types[0].color'],
    'a title that is no field' => [$withType(['title' => 'nope']), 'types[0].title'],
    'no fields' => [$withType(['fields' => []]), 'types[0].fields'],
    'a field name in capitals' => [$withField(['name' => 'Kind', 'label' => '区分', 'type' => 'text']), 'types[0].fields[1].name'],
    'two fields of one name' => [$withField(['name' => 'name', 'label' => '区分', 'type' => 'text']), 'types[0].fields[1].name'],
    'an unknown kind of field' => [$withField(['name' => 'day', 'label' => '日', 'type' => 'date']), 'types[0].fields[1].type'],
    'required not true or false' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'text', 'required' => 'yes']), 'types[0].fields[1].required'],
    'a default (an unknown name in a field)' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'text', 'default' => 'x']), 'types[0].fields[1].default'],
    'a max over its limit' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'text', 'max' => 501]), 'types[0].fields[1].max'],
    'a max for a choice' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['a'], 'max' => 5]), 'types[0].fields[1].max'],
    'a choice without values' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'choice']), 'types[0].fields[1].values'],
    'values for text' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'text', 'values' => ['a']]), 'types[0].fields[1].values'],
    'a value twice' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['a', 'a']]), 'types[0].fields[1].values'],
    'a hint of two lines' => [$withField(['name' => 'kind', 'label' => '区分', 'type' => 'text', 'hint' => "a\nb"]), 'types[0].fields[1].hint'],
    'sorting by many lines' => [$withType(['fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], ['name' => 'about', 'label' => '紹介', 'type' => 'longtext']], 'sort' => ['about']]), 'types[0].sort[0]'],
    'a card picture that is text' => [$withType(['card' => ['image' => 'name']]), 'types[0].card.image'],
    'an unknown place on a card' => [$withType(['card' => ['footer' => 'name']]), 'types[0].card.footer'],
    'a card meta that is no list' => [$withType(['card' => ['meta' => 'name']]), 'types[0].card.meta'],
];
foreach ($badDeclarations as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json: {$what} is refused at {$key}, not {$e->key}");
    }
}
check(Data::fromDeclaration(['version' => 1, 'types' => [$okType]])->has('event'), 'types.json: the smallest declaration');

// A site with a blog and a type (the synthetic one below), and the same site without types.
$declared = Data::fromDeclaration(['version' => 1, 'types' => [[
    'id' => 'event',
    'label' => '企画',
    'title' => 'name',
    'fields' => [
        ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true],
        ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['ステージ', '屋内', '屋外']],
        ['name' => 'group', 'label' => '団体', 'type' => 'text'],
        ['name' => 'photo', 'label' => '写真', 'type' => 'image'],
        ['name' => 'when', 'label' => '日時', 'type' => 'longtext'],
        ['name' => 'site', 'label' => 'サイト', 'type' => 'url'],
        ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
        ['name' => 'order', 'label' => '並び順', 'type' => 'int', 'required' => true],
    ],
    'sort' => ['kind', 'order'],
    'card' => ['image' => 'photo', 'badge' => 'kind', 'sub' => 'group', 'meta' => ['when', 'site'], 'text' => 'about'],
]]]);
$dtDir = sys_get_temp_dir() . '/wge-test-data-' . bin2hex(random_bytes(4));
mkdir($dtDir);
$dtDb = TestDb::open('sqlite::memory:');
$dtClock = 1_000_000;
$dt = new Api($dtDb, $dtDir, $format, $renderer, static function () use (&$dtClock): int {
    return $dtClock += 1000;
}, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), data: $declared);
$dtp = static fn (string $path, array $body) => $dt->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$dtr = static fn (string $path): string => (string) @file_get_contents($dtDir . '/' . $path);
$entry = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => (object) $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

[, $body] = $dt->handle('GET', '/api/ping', '', []);
check(($body['types'] ?? null) === $declared->forEditor() && !isset($body['types'][0]['card']) && !isset($body['types'][0]['sort']), 'ping gives the editor the types, without the card and the order');
// The same site without types: nothing of this shows, and data-… is a page id as before.
$noTypesDir = sys_get_temp_dir() . '/wge-test-nodata-' . bin2hex(random_bytes(4));
mkdir($noTypesDir);
$noTypes = new Api(TestDb::open('sqlite::memory:'), $noTypesDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
[, $body] = $noTypes->handle('GET', '/api/ping', '', []);
check(!array_key_exists('types', $body), 'without types.json, ping is as before');
[$status] = $noTypes->handle('POST', '/api/pages/data-event-a/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成', 'path' => 'a.html']]), $json);
[, $body] = $noTypes->handle('GET', '/api/pages', '', []);
check($status === 200 && !array_key_exists('entries', $body) && ($body['sitePages'][0]['id'] ?? null) === 'data-event-a', 'without types.json, data-… is a page as before, and the list has no entries');
[, $body] = $noTypes->handle('GET', '/api/deleted-pages', '', []);
check(!array_key_exists('entries', $body), 'without types.json, the deleted list is as before');
$noTypes = null;
removeTree($noTypesDir);

// Making one (data.md §3): create, its id taken, ids that are not of a declared type.
[$status, $body] = $dtp('/api/pages/data-event-chorus/load', ['initialSource' => $entry(['name' => '合成のコーラス']), 'create' => true]);
check($status === 200 && $body['meta'] === null && $body['draft']['revision'] === 0 && $body['published'] === null, 'a new thing is made by load with create: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $dtp('/api/pages/data-event-chorus/load', ['initialSource' => $entry([]), 'create' => true]);
check($status === 409 && $body['reason'] === 'exists', 'create refuses an id there is already');
[$status, $body] = $dtp('/api/pages/data-event-chorus/load', ['initialSource' => $entry([])]);
check($status === 200 && str_contains($body['draft']['source'], '合成のコーラス'), 'without create, load opens it as it is');
[$status, $body] = $dtp('/api/pages/data-event-typo/load', ['initialSource' => $entry([])]);
$made = $dtDb->query("SELECT COUNT(*) FROM pages WHERE id = 'data-event-typo'")->fetchColumn();
check($status === 404 && $body['reason'] === 'not-loaded' && (int) $made === 0, 'without create, one that is not there is not found, and nothing is made');
foreach (['data-other-a' => 'a type not declared', 'data-event-a--b' => 'a name with "--"', 'data-event-' => 'no name', 'data-event' => 'no type and name', 'data-x' => 'any other data-…'] as $id => $what) {
    [$status] = $dtp("/api/pages/{$id}/load", ['initialSource' => $entry([]), 'create' => true]);
    check($status === 404, "data-… is for things of a declared type only: {$what} ({$status})");
}
[$status, $body] = $dtp('/api/pages/data-event-b/load', ['initialSource' => $entry([]), 'meta' => ['title' => 'x']]);
check($status === 409 && $body['reason'] === 'entry', 'a thing has no title nor path of its own');
[$status, $body] = $dtp('/api/pages/data-event-b/load', ['initialSource' => "<Text>合成</Text>\n", 'create' => true]);
check($status === 422 && $body['reason'] === 'invalid' && $body['code'] === 'E_DATA_JSON', 'a page source is not a thing');
[$status, $body] = $dtp('/api/pages/data-event-b/load', ['initialSource' => $entry([]), 'create' => 'yes']);
check($status === 400, 'create is true or false');

// Saving and publishing.
[$status, $body] = $dtp('/api/pages/data-event-chorus/draft', ['source' => $entry(['name' => 'a', 'colour' => 'red']), 'baseRevision' => 0]);
check($status === 422 && $body['code'] === 'E_DATA_FIELD' && $body['field'] === 'colour', 'a field the type does not have is refused, naming it');
[$status, $body] = $dtp('/api/pages/data-event-chorus/draft', ['source' => $entry(['name' => 'a', 'kind' => '屋上']), 'baseRevision' => 0]);
check($status === 422 && $body['code'] === 'E_DATA_VALUE' && $body['field'] === 'kind', 'a value the type does not take is refused, naming the field');
$chorus = ['name' => '合成のコーラス <b>&"', 'kind' => 'ステージ', 'group' => '合成合唱部', 'photo' => '../media/0123456789abcdef.jpg', 'when' => "1日目 15:35〜\n2日目 なし", 'site' => '/timetable.html#day1', 'about' => "一つ目の段落。\n同じ段落の二行目。\n\n二つ目の段落。"];
[$status, $body] = $dtp('/api/pages/data-event-chorus/draft', ['source' => $entry($chorus), 'baseRevision' => 0]);
check($status === 200 && $body['revision'] === 1, 'a draft without a required field may be saved');
[$status, $body] = $dtp('/api/pages/data-event-chorus/meta', ['title' => 'x']);
check($status === 409 && $body['reason'] === 'entry', 'meta is refused for a thing');
[$status, $body] = $dtp('/api/pages/data-event-chorus/publish', ['revision' => 1]);
check($status === 409 && $body['reason'] === 'incomplete' && $body['field'] === 'order', 'publishing names the first required field that is empty');
[$status, $body] = $dtp('/api/pages/data-event-chorus/draft', ['source' => $entry($chorus + ['order' => 2]), 'baseRevision' => 1]);
[$status, $body] = $dtp('/api/pages/data-event-chorus/publish', ['revision' => 2]);
check($status === 200, 'with them all, it is published');
[$status, $body] = $dtp('/api/pages/data-event-chorus/publish', ['revision' => 1]);
check($status === 409 && $body['reason'] === 'stale', 'an old revision is stale, as for a page');

// Pages that list them: grouped, in a folder, in a post, an unknown type, an unknown group.
$dtp('/api/pages/exhibitors/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">合成の企画</Heading>\n  <Collection type=\"event\" group=\"kind\" />\n</Section>\n", 'meta' => ['title' => '企画', 'path' => 'exhibitors.html']]);
[$status] = $dtp('/api/pages/exhibitors/publish', ['revision' => 0]);
$dtp('/api/pages/en-list/load', ['initialSource' => "<Collection type=\"event\" level=\"3\" />\n<Collection type=\"nope\" />\n<Collection type=\"event\" group=\"group\" />\n", 'meta' => ['title' => 'List', 'path' => 'en/list.html']]);
$dtp('/api/pages/en-list/publish', ['revision' => 0]);
$dtp('/api/pages/20261130-aaaa/load', ['initialSource' => "<Section>\n  <Collection type=\"event\" />\n</Section>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-11-30']]);
$dtp('/api/pages/20261130-aaaa/publish', ['revision' => 0]);
$page = $dtr('exhibitors.html');
$card = <<<'HTML'
        <ul class="wge-cards">
          <li class="wge-card" id="chorus">
            <img class="wge-card-image" src="media/0123456789abcdef.jpg" alt="" loading="lazy" decoding="async">
            <div class="wge-card-body">
              <h3 class="wge-card-title">合成のコーラス &lt;b&gt;&amp;&quot;</h3>
              <p class="wge-card-sub">合成合唱部</p>
              <dl class="wge-card-meta">
                <div><dt>日時</dt><dd>1日目 15:35〜<br>2日目 なし</dd></div>
                <div><dt>サイト</dt><dd><a href="timetable.html#day1">/timetable.html#day1</a></dd></div>
              </dl>
              <p class="wge-card-text">一つ目の段落。<br>同じ段落の二行目。</p>
              <p class="wge-card-text">二つ目の段落。</p>
            </div>
          </li>
        </ul>
HTML;
check($status === 200 && str_contains($page, "    <div class=\"wge-collection\">\n      <nav class=\"wge-collection-jump\" aria-label=\"企画の区分\">\n        <a href=\"#event--1\">ステージ（1）</a>\n      </nav>\n      <section class=\"wge-collection-group\">\n        <h2 class=\"wge-collection-group-title\" id=\"event--1\">ステージ</h2>\n" . $card . "\n      </section>\n    </div>\n  </section>"), 'a page lists the published thing as a card in its group, every value escaped, the badge left out under its own heading: ' . $page);
$list = $dtr('en/list.html');
check(str_contains($list, '<li class="wge-card" id="chorus">') && str_contains($list, 'src="../media/0123456789abcdef.jpg"') && str_contains($list, '<h3 class="wge-card-title">') && str_contains($list, '<p class="wge-card-badge">ステージ</p>') && str_contains($list, 'href="../timetable.html#day1"'), 'one folder down: the picture and the link are relative to it, a level 3 list, the badge shown');
check(str_contains($list, "<div class=\"wge-collection\"></div>\n  <div class=\"wge-collection\"></div>"), 'a type not declared and a group that is no choice leave the list empty');
check(str_contains($dtr('blog/20261130-aaaa/index.html'), 'src="../../media/0123456789abcdef.jpg"'), 'a post lists them too, two folders down');

// A second one, in a group declared earlier, with no picture; the groups follow the declaration.
$dtp('/api/pages/data-event-quiz/load', ['initialSource' => $entry(['name' => '合成のクイズ', 'kind' => '屋内', 'order' => 1]), 'create' => true]);
$dtp('/api/pages/data-event-quiz/publish', ['revision' => 0]);
$dtp('/api/pages/data-event-dance/load', ['initialSource' => $entry(['name' => '合成のダンス', 'kind' => 'ステージ', 'order' => 1]), 'create' => true]);
$dtp('/api/pages/data-event-dance/publish', ['revision' => 0]);
$dtp('/api/pages/data-event-none/load', ['initialSource' => $entry(['name' => '合成の未定', 'order' => 9]), 'create' => true]);
$dtp('/api/pages/data-event-none/publish', ['revision' => 0]);
$page = $dtr('exhibitors.html');
check(str_contains($page, "<a href=\"#event--1\">ステージ（2）</a>\n        <a href=\"#event--2\">屋内（1）</a>\n        <a href=\"#event--3\">未分類（1）</a>"), 'publishing one writes the pages again; the groups in the declared order, those with none last, and none for 屋外 which has none');
check(strpos($page, 'id="dance"') < strpos($page, 'id="chorus"') && strpos($page, 'id="chorus"') < strpos($page, 'id="quiz"') && !str_contains(substr($page, strpos($page, 'id="quiz"'), 300), 'wge-card-image'), 'in a group, the declared order (order 1 before 2); a card without its picture has none');
[, $body] = $dt->handle('GET', '/api/pages', '', []);
check(array_map(static fn (array $e): string => $e['key'], $body['entries']) === ['dance', 'chorus', 'quiz', 'none'] && $body['entries'][1] === ['id' => 'data-event-chorus', 'type' => 'event', 'key' => 'chorus', 'title' => '合成のコーラス <b>&"', 'published' => true, 'savedAt' => $body['entries'][1]['savedAt']], 'the list gives the things apart, in the type\'s order: ' . json_encode($body['entries'], JSON_UNESCAPED_UNICODE));
check(!in_array('data-event-chorus', array_column([...$body['pages'], ...$body['sitePages']], 'id'), true), 'no thing is listed as a post or a page');
check(!str_contains($dtr('sitemap.xml'), 'data-') && !str_contains($dtr('blog/feed.xml'), 'data-') && !str_contains($dtr('blog/index.html'), 'data-'), 'nor in the sitemap, the feed or the blog contents');

// A page may be written where a thing's id would have put a page before (data-…/index.html).
[$status] = $dtp('/api/pages/pg/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '合成', 'path' => 'data-event-chorus/index.html']]);
check($status === 200, "a thing holds no path: " . $status);

// Taking one back, deleting and restoring.
[$status, $body] = $dtp('/api/pages/data-event-quiz/delete', []);
check($status === 409 && $body['reason'] === 'published', 'a published thing is not deleted');
[, $versions] = $dt->handle('GET', '/api/pages/data-event-quiz/versions', '', []);
$live = array_values(array_filter($versions['versions'], static fn (array $v): bool => $v['live']))[0]['id'];
[$status] = $dtp('/api/pages/data-event-quiz/undo-publish', ['versionId' => $live, 'unpublish' => true]);
check($status === 200 && !str_contains($dtr('exhibitors.html'), 'id="quiz"') && !str_contains($dtr('exhibitors.html'), '屋内（'), 'made a draft again, it leaves every page and its group with it');
[$status] = $dtp('/api/pages/data-event-quiz/delete', []);
[, $body] = $dt->handle('GET', '/api/deleted-pages', '', []);
check($status === 200 && array_column($body['entries'], 'id') === ['data-event-quiz'] && $body['entries'][0]['title'] === '合成のクイズ' && !in_array('data-event-quiz', array_column([...$body['pages'], ...$body['sitePages']], 'id'), true), 'a deleted thing is listed apart');
[, $body] = $dt->handle('GET', '/api/pages', '', []);
check(!in_array('data-event-quiz', array_column($body['entries'], 'id'), true), 'and not with the others');
[$status] = $dtp('/api/pages/data-event-quiz/restore', []);
[, $body] = $dt->handle('GET', '/api/pages', '', []);
check($status === 200 && in_array('data-event-quiz', array_column($body['entries'], 'id'), true), 'restored, it is listed again (a draft)');

// Nothing published of a type: the list says so. A rebuild writes them as publishing did.
foreach (['chorus', 'dance', 'none'] as $key) {
    [, $versions] = $dt->handle('GET', "/api/pages/data-event-{$key}/versions", '', []);
    $live = array_values(array_filter($versions['versions'], static fn (array $v): bool => $v['live']))[0]['id'];
    $dtp("/api/pages/data-event-{$key}/undo-publish", ['versionId' => $live, 'unpublish' => true]);
}
check(str_contains($dtr('exhibitors.html'), "<div class=\"wge-collection\">\n      <p class=\"wge-collection-empty\">準備中です。</p>\n    </div>"), 'with none published, the list says it is being prepared');
$dtp('/api/pages/data-event-dance/publish', ['revision' => 0]);
$before = $dtr('exhibitors.html');
unlink($dtDir . '/exhibitors.html');
$dt->rebuildSite();
check($dtr('exhibitors.html') === $before && str_contains($before, 'id="dance"'), 'a rebuild writes the lists as publishing does');

// types.json taken away (data.md §7): the things kept stay out of every list, and are not opened.
$dt = new Api($dtDb, $dtDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
[, $body] = $dt->handle('GET', '/api/pages', '', []);
$ids = array_column([...$body['pages'], ...$body['sitePages']], 'id');
check(!array_key_exists('entries', $body) && array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'data-event-')) === [] && in_array('exhibitors', $ids, true), 'without the declaration, the things kept are no posts nor pages: ' . json_encode($ids));
[, $body] = $dt->handle('GET', '/api/deleted-pages', '', []);
check(array_filter(array_column([...$body['pages'], ...$body['sitePages']], 'id'), static fn (string $id): bool => str_starts_with($id, 'data-')) === [], 'nor deleted pages');
[$status] = $dt->handle('POST', '/api/pages/data-event-dance/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 'x', 'path' => 'x.html']]), $json);
check($status === 404, 'and one is not opened as a page: ' . $status);
$dt->rebuildSite();
check(!str_contains($dtr('blog/index.html'), 'data-') && !str_contains($dtr('sitemap.xml'), 'data-') && !str_contains($dtr('blog/feed.xml'), 'data-') && str_contains($dtr('exhibitors.html'), '<div class="wge-collection"></div>'), 'a rebuild lists none of them anywhere; a list of them is left empty');
$dt = null;
removeTree($dtDir);

// ------------------------------------------------------- part 12: plugins (plugins.md)

// The manifest (plugins.md §2): each mistake is refused, naming where it is.
$stallType = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]];
$okManifest = ['version' => 1, 'id' => 'stalls', 'name' => '合成の出展', 'description' => '出展の一覧の型', 'pluginVersion' => '1.0.0', 'permissions' => ['data-types'], 'types' => [$stallType]];
$withManifest = static fn (array $change): array => array_merge($okManifest, $change);
check(Plugins::check('stalls', $okManifest) === null, 'plugin.json: a whole manifest');
$without = $okManifest;
unset($without['description'], $without['pluginVersion']);
check(Plugins::check('stalls', $without) === null, 'plugin.json: description and pluginVersion may be left out');
check(Plugins::check('stalls', $withManifest(['permissions' => ['viewer-script', 'data-types'], 'scripts' => [['file' => 'a.js', 'on' => 'collection']]])) === null, 'plugin.json: types and scripts, with both rights in any order');
check(Plugins::check('f', ['version' => 1, 'id' => 'f', 'name' => 'f', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'a.js', 'on' => 'collection']]]) === null, 'plugin.json: scripts alone');
$badManifests = [
    'a list' => [[1], 'plugin.json'],
    'a string' => ['stalls', 'plugin.json'],
    'an unknown name' => [$withManifest(['fonts' => []]), 'fonts'],
    'another version' => [$withManifest(['version' => 2]), 'version'],
    'version as a string' => [$withManifest(['version' => '1']), 'version'],
    'an id that is not the folder' => [$withManifest(['id' => 'other']), 'id'],
    'no name' => [$withManifest(['name' => ' ']), 'name'],
    'a name of two lines' => [$withManifest(['name' => "a\nb"]), 'name'],
    'a name too long' => [$withManifest(['name' => str_repeat('あ', 61)]), 'name'],
    'a description of two lines' => [$withManifest(['description' => "a\nb"]), 'description'],
    'a pluginVersion with a space' => [$withManifest(['pluginVersion' => '1 0']), 'pluginVersion'],
    'permissions as a string' => [$withManifest(['permissions' => 'data-types']), 'permissions'],
    'a right twice' => [$withManifest(['permissions' => ['data-types', 'data-types']]), 'permissions'],
    'an unknown right' => [$withManifest(['permissions' => ['data-types', 'network']]), 'permissions[1]'],
    'no types' => [array_diff_key($okManifest, ['types' => 1]), 'types'],
    'empty types' => [$withManifest(['types' => []]), 'types'],
    'a wrong type' => [$withManifest(['types' => [array_merge($stallType, ['id' => 'Stall'])]]), 'types[0].id'],
    'types without the right' => [$withManifest(['permissions' => []]), 'permissions'],
    'a right it does not use' => [$withManifest(['permissions' => ['data-types', 'viewer-script']]), 'permissions'],
    'no scripts in the list' => [$withManifest(['scripts' => []]), 'scripts'],
    'a script as a string' => [$withManifest(['scripts' => ['filter.js']]), 'scripts[0]'],
    'a script in a folder' => [$withManifest(['scripts' => [['file' => 'js/filter.js', 'on' => 'collection']]]), 'scripts[0].file'],
    'a script up a folder' => [$withManifest(['scripts' => [['file' => '../filter.js', 'on' => 'collection']]]), 'scripts[0].file'],
    'a script that is no .js' => [$withManifest(['scripts' => [['file' => 'filter.php', 'on' => 'collection']]]), 'scripts[0].file'],
    'a script twice' => [$withManifest(['permissions' => ['data-types', 'viewer-script'], 'scripts' => [['file' => 'a.js', 'on' => 'collection'], ['file' => 'a.js', 'on' => 'collection']]]), 'scripts[1].file'],
    // (Every page is "all" since plugins.md §8.6, with a right of its own: part 32.)
    'a script for a kind of page WGE does not know' => [$withManifest(['scripts' => [['file' => 'a.js', 'on' => 'every']]]), 'scripts[0].on'],
    'a script with more' => [$withManifest(['scripts' => [['file' => 'a.js', 'on' => 'collection', 'async' => true]]]), 'scripts[0].async'],
    'scripts without their right' => [$withManifest(['scripts' => [['file' => 'a.js', 'on' => 'collection']]]), 'permissions'],
    // Styles (plugins.md §12): the files' shape, and the right "styles" exactly when there are styles.
    'styles without their right' => [$withManifest(['styles' => [['file' => 'a.css']]]), 'permissions'],
    'the right styles without styles' => [$withManifest(['permissions' => ['data-types', 'styles']]), 'permissions'],
    'no styles in the list' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => []]), 'styles'],
    'too many stylesheets' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => 'a.css'], ['file' => 'b.css'], ['file' => 'c.css'], ['file' => 'd.css']]]), 'styles'],
    'a stylesheet as a string' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => ['a.css']]), 'styles[0]'],
    'a stylesheet in a folder' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => 'css/a.css']]]), 'styles[0].file'],
    'a stylesheet up a folder' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => '../a.css']]]), 'styles[0].file'],
    'a stylesheet that is no .css' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => 'a.scss']]]), 'styles[0].file'],
    'a stylesheet twice' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => 'a.css'], ['file' => 'a.css']]]), 'styles[1].file'],
    'a stylesheet with more' => [$withManifest(['permissions' => ['data-types', 'styles'], 'styles' => [['file' => 'a.css', 'media' => 'print']]]), 'styles[0].media'],
];
check(Plugins::check('f', ['version' => 1, 'id' => 'f', 'name' => 'f', 'permissions' => ['styles'], 'styles' => [['file' => 'a.css'], ['file' => 'print_2.css']]]) === null, 'plugin.json: styles alone, with their right');
check(Plugins::decode('f', (string) json_encode(['version' => 1, 'id' => 'f', 'name' => 'f', 'permissions' => ['styles'], 'styles' => [['file' => 'a.css']]]), true)[1][0] === 'styles', 'plugin.json: styles in one added from the screen are refused before anything else');
foreach ($badManifests as $what => [$manifest, $key]) {
    $problem = Plugins::check('stalls', $manifest);
    check($problem !== null && $problem[0] === $key, "plugin.json: {$what} is refused at {$key}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
}

// Parts (nocode-plugins.md §4.2): the list's shape, and the right "parts" exactly when there are parts.
$okPart = ['name' => 'staff-card', 'label' => 'スタッフ紹介のカード', 'file' => 'staff-card.wge', 'slots' => [['name' => 'name', 'label' => '名前'], ['name' => 'role', 'label' => '役割']]];
$partsManifest = ['version' => 1, 'id' => 'stalls', 'name' => '合成のカード', 'permissions' => ['parts'], 'parts' => [$okPart]];
$withParts = static fn (array $change): array => array_merge($partsManifest, $change);
$withPart = static fn (array $change): array => array_merge($partsManifest, ['parts' => [array_merge($okPart, $change)]]);
check(Plugins::check('stalls', $partsManifest) === null, 'plugin.json: parts alone, with their right');
check(Plugins::check('stalls', $withParts(['permissions' => ['parts', 'data-types'], 'types' => [$stallType]])) === null, 'plugin.json: parts and types, with both rights');
check(Plugins::check('stalls', $withPart(['slots' => []])) === null && Plugins::check('stalls', $withParts(['parts' => [array_diff_key($okPart, ['slots' => 1])]])) === null, 'plugin.json: a part without slots (empty, or left out)');
$badParts = [
    'parts as an object' => [$withParts(['parts' => ['a' => $okPart]]), 'parts'],
    'no parts in the list' => [$withParts(['parts' => []]), 'parts'],
    'too many parts' => [$withParts(['parts' => array_map(static fn (int $i): array => array_merge($okPart, ['name' => "card-{$i}"]), range(1, 21))]), 'parts'],
    'a part as a string' => [$withParts(['parts' => ['staff-card']]), 'parts[0]'],
    'a part with more' => [$withPart(['css' => 'a{}']), 'parts[0].css'],
    'a part named header' => [$withPart(['name' => 'header']), 'parts[0].name'],
    'a part named footer-en' => [$withPart(['name' => 'footer-en']), 'parts[0].name'],
    'a part named as a template' => [$withPart(['name' => 'page']), 'parts[0].name'],
    // The layouts' names (classic-theme-import.md §3.7): each kind, and a page's or the top's in a language.
    'a part named post' => [$withPart(['name' => 'post']), 'parts[0].name'],
    'a part named posts' => [$withPart(['name' => 'posts']), 'parts[0].name'],
    'a part named front' => [$withPart(['name' => 'front']), 'parts[0].name'],
    'a part named page-ja' => [$withPart(['name' => 'page-ja']), 'parts[0].name'],
    'a part named page-en' => [$withPart(['name' => 'page-en']), 'parts[0].name'],
    'a part named front-ja' => [$withPart(['name' => 'front-ja']), 'parts[0].name'],
    'a part named front-en' => [$withPart(['name' => 'front-en']), 'parts[0].name'],
    'a part named in capitals' => [$withPart(['name' => 'Staff']), 'parts[0].name'],
    'a part named too long' => [$withPart(['name' => str_repeat('a', 33)]), 'parts[0].name'],
    'a part twice' => [$withParts(['parts' => [$okPart, $okPart]]), 'parts[1].name'],
    'a part without a label' => [$withPart(['label' => '']), 'parts[0].label'],
    'a label of two lines' => [$withPart(['label' => "a\nb"]), 'parts[0].label'],
    'a label too long' => [$withPart(['label' => str_repeat('あ', 41)]), 'parts[0].label'],
    'a file up a folder' => [$withPart(['file' => '../staff.wge']), 'parts[0].file'],
    'a file in a folder' => [$withPart(['file' => 'parts/staff.wge']), 'parts[0].file'],
    'a file that is no .wge' => [$withPart(['file' => 'staff.php']), 'parts[0].file'],
    'slots as an object' => [$withPart(['slots' => ['name' => '名前']]), 'parts[0].slots'],
    'a slot with more' => [$withPart(['slots' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]), 'parts[0].slots[0]'],
    'a slot of a name no source writes' => [$withPart(['slots' => [['name' => 'Name', 'label' => '名前']]]), 'parts[0].slots[0].name'],
    'a slot twice' => [$withPart(['slots' => [['name' => 'name', 'label' => 'a'], ['name' => 'name', 'label' => 'b']]]), 'parts[0].slots[1].name'],
    'a slot without a label' => [$withPart(['slots' => [['name' => 'name', 'label' => ' ']]]), 'parts[0].slots[0].label'],
    'parts without their right' => [$withParts(['permissions' => []]), 'permissions'],
    'the right parts without parts' => [array_merge(array_diff_key($partsManifest, ['parts' => 1]), ['permissions' => ['parts', 'data-types'], 'types' => [$stallType]]), 'permissions'],
];
foreach ($badParts as $what => [$manifest, $key]) {
    $problem = Plugins::check('stalls', $manifest);
    check($problem !== null && $problem[0] === $key, "plugin.json: {$what} is refused at {$key}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
}

// Rules (nocode-plugins.md §4.2, §5.9; ⑤b): 1–10, each as rules.json's (FormRules), and the rights
// rule-mail and rule-entries exactly when a rule tells by e-mail or makes a draft.
$notifyRule = ['id' => 'tell', 'label' => '申し込みの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '申し込みがありました']]];
$entryRule = ['id' => 'keep', 'label' => '申し込みをデータに', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '模擬店']]], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]];
$bothRule = ['id' => 'both', 'label' => '通知とデータ', 'on' => ['form' => 'apply'], 'do' => [$notifyRule['do'][0], $entryRule['do'][0]]];
$rulesManifest = ['version' => 1, 'id' => 'stalls', 'name' => '合成のルール', 'permissions' => ['rule-mail'], 'rules' => [$notifyRule]];
$withRules = static fn (array $change): array => array_merge($rulesManifest, $change);
check(Plugins::check('stalls', $rulesManifest) === null, 'plugin.json: rules alone, a notice by e-mail with rule-mail');
check(Plugins::check('stalls', $withRules(['permissions' => ['rule-entries'], 'rules' => [$entryRule]])) === null, 'plugin.json: a draft with rule-entries');
check(Plugins::check('stalls', $withRules(['permissions' => ['rule-entries', 'rule-mail'], 'rules' => [$notifyRule, $entryRule]])) === null && Plugins::check('stalls', $withRules(['permissions' => ['rule-mail', 'rule-entries'], 'rules' => [$bothRule]])) === null, 'plugin.json: both, in two rules or in one, the rights in any order');
check(Plugins::check('stalls', $withRules(['permissions' => ['parts', 'data-types', 'rule-mail'], 'types' => [$stallType], 'parts' => [$okPart]])) === null, 'plugin.json: rules beside types and parts, each with its right');
check(Plugins::check('stalls', $withRules(['rules' => array_map(static fn (int $i): array => array_merge($notifyRule, ['id' => "tell-{$i}"]), range(1, 10))])) === null, 'plugin.json: ten rules');
check(array_keys(array_intersect_key(Plugins::RIGHTS, ['rule-mail' => 1, 'rule-entries' => 1])) === ['rule-mail', 'rule-entries'] && str_contains(Words::say(Plugins::RIGHTS['rule-mail']), '宛先はプラグインでは決められません') && str_contains(Words::say(Plugins::RIGHTS['rule-entries']), 'メールアドレスと電話番号の入力形式の欄はコピーしません'), 'the two rights of rules, in WGE\'s words');
// The review of ⑤b (低-4, 低-3): the right says what the rules screen says (an address typed in a line of words
// is copied), and that the drafts' limits are shared, the plugins' rules taking half at most.
check(str_contains(Words::say(Plugins::RIGHTS['rule-entries']), 'ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます') && str_contains(Words::say(Plugins::RIGHTS['rule-entries']), 'プラグインのルールが使えるのはそれぞれの半分まで'), 'rule-entries says an address in a line of words is copied, and the shared limits');
// The review of ⑤b (低-1, PoC B): words a plugin shows before it is approved (its name, a rule's label, subject
// and a condition's value) take no character that hides or turns what is shown (bidi controls, C1, the line
// and paragraph separators), nor only what cannot be seen.
// The second review of ⑤b (低-a, PoC H1): nor any format character (Cf: zero widths, tags, the soft hyphen,
// WJ, the BOM, U+180E), variation selector (the emoji's U+FE0F too), Hangul filler or CGJ anywhere; and a
// word must have a character to see (a letter, digit, punctuation or symbol, not the braille blank).
// (低-b) The labels of a plugin's data types and of their fields (and their translations) as well.
$spoofs = ["通知\u{202E}効無", "通知\u{2066}x\u{2069}", "通知\u{200F}", "通知\u{2028}2 行目", "通知\u{2029}", "通知\u{0085}2 行目", "通知\u{009B}", "\u{200B}\u{200B}", "\u{00A0}", "\u{FEFF}\u{3000}",
    "\u{3164}\u{3164}", "\u{115F}\u{1160}", "\u{FFA0}", "\u{2800}\u{2800}", "\u{FE0F}", "\u{E0100}", "\u{0301}\u{0301}", "\u{034F}", "\u{20DD}", "\u{E0041}\u{E0042}",
    "通\u{200B}知", "通知\u{E0049}\u{E0047}\u{E004E}", "通知\u{180E}", "通知\u{00AD}", "通知\u{2060}", "通知\u{FEFF}", "通知\u{034F}", "通知\u{3164}", "通知\u{FE0F}", "通知 \u{1F600}\u{FE0F}", "通知\u{E0100}"];
foreach ($spoofs as $i => $word) {
    $where = [
        'rules[0].label' => $withRules(['rules' => [array_merge($notifyRule, ['label' => $word])]]),
        'rules[0].do[0].subject' => $withRules(['rules' => [array_merge($notifyRule, ['do' => [['action' => 'notify', 'subject' => $word]]])]]),
        'rules[0].if.all[0].value' => $withRules(['permissions' => ['rule-entries'], 'rules' => [array_merge($entryRule, ['if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => $word]]]])]]),
        'name' => $withRules(['name' => $word]),
        'description' => $withRules(['description' => $word]),
        'types[0].label' => $withManifest(['types' => [array_merge($stallType, ['label' => $word])]]),
        'types[0].fields[0].label' => $withManifest(['types' => [array_merge($stallType, ['fields' => [array_merge($stallType['fields'][0], ['label' => $word])]])]]),
        'types[0].i18n.en.label' => $withManifest(['types' => [$stallType + ['i18n' => ['en' => ['label' => $word]]]]]),
        'types[0].i18n.en.fields.name.label' => $withManifest(['types' => [$stallType + ['i18n' => ['en' => ['fields' => ['name' => ['label' => $word]]]]]]]),
    ];
    foreach ($where as $key => $manifest) {
        $problem = Plugins::check('stalls', $manifest);
        check(($problem[0] ?? null) === $key, "plugin.json: the word #{$i} (" . json_encode($word) . ") is refused at {$key}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
    }
}
check(Plugins::check('stalls', $withRules(['name' => '申し込み「通知」（無効）', 'rules' => [array_merge($notifyRule, ['label' => '集計の通知」（無効', 'do' => [['action' => 'notify', 'subject' => 'Ａ　Ｂ「ｃ」']]])]])) === null, 'brackets, wide letters and the wide space between words are still taken (the screen shows them apart)');
// Letters of other scripts (right to left too, with no control), an emoji without a selector, a symbol, a combining
// mark on a letter: still taken, in each place.
foreach (['通知 אבג 123', 'تنبيه 123 通知', "通知 \u{1F600}", '★ 通知', "e\u{0301}（e と結合文字）"] as $word) {
    $taken = [$withRules(['name' => $word, 'description' => $word, 'rules' => [array_merge($notifyRule, ['label' => $word, 'do' => [['action' => 'notify', 'subject' => $word]]])]]),
        $withManifest(['types' => [array_merge($stallType, ['label' => $word, 'fields' => [array_merge($stallType['fields'][0], ['label' => $word])]])]])];
    check(Plugins::check('stalls', $taken[0]) === null && Plugins::check('stalls', $taken[1]) === null, 'still taken: ' . json_encode($word) . ' ' . json_encode([Plugins::check('stalls', $taken[0]), Plugins::check('stalls', $taken[1])], JSON_UNESCAPED_UNICODE));
}
// The site's own types.json is not held to these (its admins write it): the same label still reads there.
check(Data::fromDeclaration(['version' => 1, 'types' => [array_merge($stallType, ['label' => "名簿\u{200B}"])]])->typeIds() === ['stall'], 'types.json is not held to the plugins\' check of words');
$badRules = [
    'rules as an object' => [$withRules(['rules' => ['a' => $notifyRule]]), 'rules'],
    'no rules in the list' => [$withRules(['rules' => []]), 'rules'],
    'eleven rules' => [$withRules(['rules' => array_map(static fn (int $i): array => array_merge($notifyRule, ['id' => "tell-{$i}"]), range(1, 11))]), 'rules'],
    'a rule as a string' => [$withRules(['rules' => ['tell']]), 'rules[0]'],
    'a rule with more' => [$withRules(['rules' => [$notifyRule + ['priority' => 1]]]), 'rules[0].priority'],
    'a notice with recipients of its own' => [$withRules(['rules' => [array_merge($notifyRule, ['do' => [['action' => 'notify', 'subject' => 'x', 'to' => ['someone@example.com']]]])]]), 'rules[0].do[0].to'],
    'an action not known (a webhook)' => [$withRules(['rules' => [array_merge($notifyRule, ['do' => [['action' => 'webhook', 'url' => 'https://example.com/']]])]]), 'rules[0].do[0].action'],
    'a rule twice' => [$withRules(['rules' => [$notifyRule, $notifyRule]]), 'rules[1].id'],
    'a mistake inside, with its place' => [$withRules(['permissions' => ['rule-mail', 'rule-entries'], 'rules' => [array_merge($bothRule, ['do' => [$notifyRule['do'][0], ['action' => 'entry', 'type' => 'stall', 'map' => ['Name' => 'name']]]])]]), 'rules[0].do[1].map.Name'],
    'a subject of two lines' => [$withRules(['rules' => [array_merge($notifyRule, ['do' => [['action' => 'notify', 'subject' => "a\nBcc: x@example.com"]]])]]), 'rules[0].do[0].subject'],
    'a notice without rule-mail' => [$withRules(['permissions' => []]), 'permissions'],
    'a notice with rule-entries only' => [$withRules(['permissions' => ['rule-entries']]), 'permissions'],
    'a draft without rule-entries' => [$withRules(['rules' => [$entryRule]]), 'permissions'],
    'both, without rule-entries' => [$withRules(['rules' => [$bothRule]]), 'permissions'],
    'rule-entries it does not use' => [$withRules(['permissions' => ['rule-mail', 'rule-entries']]), 'permissions'],
    'rule-mail without rules' => [$withManifest(['permissions' => ['data-types', 'rule-mail']]), 'permissions'],
    'rule-entries without rules' => [$withManifest(['permissions' => ['data-types', 'rule-entries']]), 'permissions'],
];
foreach ($badRules as $what => [$manifest, $key]) {
    $problem = Plugins::check('stalls', $manifest);
    check($problem !== null && $problem[0] === $key, "plugin.json: {$what} is refused at {$key}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
}
// The very check of rules.json (fixtures/rules.json, run by FormRules and rules-core.mjs): each case's
// rules, 1–10 of them, put in a plugin.json are refused at the same place in the same words, or read
// (with the rights they need). Read from the text, {} is told from [] as rules.json tells it.
$rulesFixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rules.json'), true, 512, JSON_THROW_ON_ERROR);
$sameCases = 0;
foreach ($rulesFixture['cases'] as $c) {
    $doc = json_decode($c['source'], false);
    if (!$doc instanceof \stdClass || !is_array($doc->rules ?? null) || $doc->rules === [] || count($doc->rules) > 10 || ($c['error'] !== null && !str_starts_with($c['error']['at'], 'rules['))) {
        continue;
    }
    $actions = $c['error'] === null ? array_merge([], ...array_map(static fn (\stdClass $r): array => array_column(array_map(static fn (\stdClass $a): array => (array) $a, $r->do), 'action'), $doc->rules)) : [];
    $rights = array_merge(in_array('notify', $actions, true) ? ['rule-mail'] : [], in_array('entry', $actions, true) ? ['rule-entries'] : []);
    $text = '{"version":1,"id":"same","name":"同じ検査","permissions":' . json_encode($rights) . ',"rules":' . json_encode($doc->rules, JSON_UNESCAPED_UNICODE) . '}';
    [$manifest, $problem] = Plugins::decode('same', $text, false, true);
    $expected = $c['error'] === null ? null : [$c['error']['at'], $c['error']['message']];
    check($problem === $expected && ($manifest === null) === ($expected !== null), "plugin.json rules as rules.json: {$c['name']}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
    $sameCases++;
}
check($sameCases >= 50, "the cases of rules.json run as a plugin's rules ({$sameCases})");
$emptyFields = '{"version":1,"id":"same","name":"同じ検査","permissions":["rule-mail"],"rules":[{"id":"tell","label":"x","on":{"form":"apply"},"do":[{"action":"notify","subject":"x","fields":{}}]}]}';
check(Plugins::decode('same', $emptyFields, false, true)[1] === ['rules[0].do[0].fields', FormRules::read('{"version":1,"rules":' . substr($emptyFields, (int) strpos($emptyFields, '[{"id"'), -1) . '}')[1]['message']], 'fields written {} are refused as rules.json refuses them (read from the text, not as arrays)');
// Where rules are not read (behind a front, router.php: no forms there, §8 の 14), a plugin with rules
// does not read; one without does as before.
$rulesJson = json_encode($rulesManifest, JSON_UNESCAPED_UNICODE);
check(Plugins::decode('stalls', $rulesJson, false)[1] === ['rules', 'この置き方では、ルールを持つプラグインは使えません'] && Plugins::decode('stalls', $rulesJson, false, true)[1] === null && Plugins::decode('stalls', json_encode($okManifest, JSON_UNESCAPED_UNICODE), false)[1] === null, 'rules are read only where the reader says so');
// One added from the screen never has scripts, whatever else it is (nocode-plugins.md §4.4).
$scriptedJson = json_encode(['version' => 1, 'id' => 'f', 'name' => 'f', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'a.js', 'on' => 'nav']]]);
check(Plugins::decode('f', $scriptedJson, true)[1][0] === 'scripts' && Plugins::decode('f', $scriptedJson, false)[1] === null, 'a plugin.json with scripts is refused for one added from the screen, not for the operator\'s');

// The parts' files, read from the plugin's folder (Plugins::readParts): each definition must read,
// keep a definition's rules, mark exactly the slots named, and have the pictures it links to.
$prDir = sys_get_temp_dir() . '/wge-test-plugin-parts-' . bin2hex(random_bytes(4));
$prPng = "\x89PNG\r\n\x1A\n" . str_repeat("\2", 40);
$prPngName = substr(hash('sha256', $prPng), 0, 16) . '.png';
$prCard = "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"../media/{$prPngName}\" alt=\"\" />\n  <Heading level=\"3\" slot=\"name\">お名前</Heading>\n  <Text tone=\"muted\" slot=\"role\">役割</Text>\n  <!-- ../media/ffffffffffffffff.png only in a comment -->\n  <Text>../media/eeeeeeeeeeeeeeee.png only in words</Text>\n</Stack>\n";
$prPut = static function (string $where, string $id, array $manifest, array $files) use ($prDir): void {
    @mkdir("{$prDir}/{$where}/{$id}/media", 0775, true);
    file_put_contents("{$prDir}/{$where}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
    foreach ($files as $name => $bytes) {
        file_put_contents("{$prDir}/{$where}/{$id}/{$name}", $bytes);
    }
};
$prManifest = ['name' => '合成のカード', 'permissions' => ['parts'], 'parts' => [$okPart]];
$prPut('plugins', 'cards', $prManifest, ['staff-card.wge' => $prCard, "media/{$prPngName}" => $prPng]);
$prPut('plugins', 'nofile', $prManifest, []);
$prPut('plugins', 'unread', $prManifest, ['staff-card.wge' => "<Stack>\n  <Txt>x</Txt>\n</Stack>\n"]);
$prPut('plugins', 'heading', $prManifest, ['staff-card.wge' => "<Stack>\n  <Heading level=\"1\" slot=\"name\">x</Heading>\n  <Text slot=\"role\">y</Text>\n</Stack>\n"]);
$prPut('plugins', 'fewer', $prManifest, ['staff-card.wge' => "<Stack>\n  <Heading level=\"2\" slot=\"name\">x</Heading>\n</Stack>\n"]);
$prPut('plugins', 'more', $prManifest, ['staff-card.wge' => "<Stack>\n  <Heading level=\"2\" slot=\"name\">x</Heading>\n  <Text slot=\"role\">y</Text>\n  <Text slot=\"note\">z</Text>\n</Stack>\n"]);
$prPut('plugins', 'nopicture', $prManifest, ['staff-card.wge' => $prCard]);
$prPut('plugins', 'badhash', $prManifest, ['staff-card.wge' => $prCard, "media/{$prPngName}" => $prPng . 'x']);
$prJpeg = "\xFF\xD8\xFF" . str_repeat("\3", 40);
$prJpegAsPng = substr(hash('sha256', $prJpeg), 0, 16) . '.png';
$prPut('plugins', 'badkind', $prManifest, ['staff-card.wge' => str_replace($prPngName, $prJpegAsPng, $prCard), "media/{$prJpegAsPng}" => $prJpeg]);
$prPut('plugins', 'large', $prManifest, ['staff-card.wge' => "<Stack>\n  <Heading level=\"2\" slot=\"name\">x</Heading>\n  <Text slot=\"role\">" . str_repeat('あ', 90_000) . "</Text>\n</Stack>\n"]);
// Its pictures held to what an upload is (media.md §10.2 の 7, the review of #260 low 2): one whose head
// says 48 million pixels, and a WebP with something after it (taken before the WebP check was made firm).
$prIhdr = 'IHDR' . pack('NNCCCCC', 8000, 6000, 8, 2, 0, 0, 0);
$prHuge = "\x89PNG\r\n\x1A\n" . pack('N', 13) . $prIhdr . pack('N', crc32($prIhdr));
$prHugeName = substr(hash('sha256', $prHuge), 0, 16) . '.png';
$prPut('plugins', 'hugepic', $prManifest, ['staff-card.wge' => str_replace($prPngName, $prHugeName, $prCard), "media/{$prHugeName}" => $prHuge]);
$prVp8l = 'VP8L' . pack('V', 13) . "\x2f" . pack('V', 9 | (9 << 14)) . str_repeat("\x11", 8) . "\0";
$prTail = 'RIFF' . pack('V', 4 + strlen($prVp8l)) . 'WEBP' . $prVp8l . '<html>';
$prTailName = substr(hash('sha256', $prTail), 0, 16) . '.webp';
$prPut('plugins', 'tailwebp', $prManifest, ['staff-card.wge' => str_replace($prPngName, $prTailName, $prCard), "media/{$prTailName}" => $prTail]);
$prPut('plugins', 'linked', $prManifest, ['real.wge' => $prCard]);
symlink("{$prDir}/plugins/linked/real.wge", "{$prDir}/plugins/linked/staff-card.wge");
$prPut('plugins', 'plain', ['name' => '型だけ', 'permissions' => ['data-types'], 'types' => [$stallType]], []);
// Added from the screen: one with scripts (put by hand), one of the operator's id, one of WGE's own id.
$prPut('plugins-added', 'scripted', ['name' => '流れる文字', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 't.js', 'on' => 'nav']]], ['t.js' => '//']);
$prPut('plugins-added', 'cards', ['name' => '同じ id'] + $prManifest, ['staff-card.wge' => $prCard, "media/{$prPngName}" => $prPng]);
$prPut('plugins-added', 'nav-menu', ['name' => '同梱と同じ id'] + $prManifest, ['staff-card.wge' => $prCard, "media/{$prPngName}" => $prPng]);
$prPut('plugins-added', 'extra', ['name' => '追加のカード', 'permissions' => ['parts'], 'parts' => [array_merge($okPart, ['name' => 'extra-card'])]], ['staff-card.wge' => $prCard, "media/{$prPngName}" => $prPng]);
// Rules: the operator's, and two added from the screen (the one whose id comes first approved last).
$prPut('plugins', 'ruled', ['name' => '運営者のルール', 'permissions' => ['rule-mail'], 'rules' => [$notifyRule]], []);
$prPut('plugins', 'clashy', ['name' => '種類がぶつかるルール', 'permissions' => ['data-types', 'rule-entries'], 'types' => [$stallType], 'rules' => [$entryRule]], []);
$prPut('plugins-added', 'zz-early', ['name' => '先に承認したルール', 'permissions' => ['rule-mail', 'rule-entries'], 'rules' => [$bothRule]], []);
$prPut('plugins-added', 'aa-late', ['name' => '後に承認したルール', 'permissions' => ['rule-mail'], 'rules' => [$notifyRule, array_merge($notifyRule, ['id' => 'off', 'enabled' => false])]], []);
$prDb = TestDb::open('sqlite::memory:');
$prRead = Plugins::open($prDb, "{$prDir}/plugins", null, null, false, "{$prDir}/plugins-added", $format);
$prList = array_column($prRead->resolve()['list'], null, 'id');
$prProblem = static fn (string $id): string => ($prList[$id]['problem']['key'] ?? '') . ' ' . ($prList[$id]['problem']['message'] ?? '');
check(($prList['cards']['state'] ?? null) === 'off' && ($prList['cards']['parts'] ?? null) === [['name' => 'staff-card', 'label' => 'スタッフ紹介のカード']] && !isset($prList['cards']['from']), 'a plugin with a part reads, listed with its part (a name in a comment or in words is no picture it needs): ' . $prProblem('cards'));
check(($prList['nofile']['state'] ?? null) === 'broken' && $prProblem('nofile') === 'parts[0].file staff-card.wge がありません', 'its file must be there: ' . $prProblem('nofile'));
check(str_starts_with($prProblem('unread'), 'parts[0].file staff-card.wge 2 行 3 列: '), 'a definition that does not read says the file, line and column: ' . $prProblem('unread'));
check(str_starts_with($prProblem('heading'), 'parts[0].file staff-card.wge 2 行 3 列: 共通パーツに見出し 1 は置けません'), 'a definition against the rules too: ' . $prProblem('heading'));
check(str_starts_with($prProblem('fewer'), 'parts[0].slots staff-card.wge の差し込み口（slot）は name。') && str_contains($prProblem('more'), 'name・role・note'), 'the slots named are exactly those marked, none missing, none more: ' . $prProblem('fewer') . ' / ' . $prProblem('more'));
check(str_contains($prProblem('nopicture'), "media/{$prPngName}: ありません") && str_contains($prProblem('badhash'), '名前が中身の SHA-256') && str_contains($prProblem('badkind'), '拡張子と中身の種類が違います'), 'a picture it links to must be in media/, named by its hash, of its kind: ' . $prProblem('badkind'));
check(str_contains($prProblem('large'), '256 KB') && $prProblem('linked') === 'parts[0].file staff-card.wge がありません', 'a definition of 256 KB at most, and never a link: ' . $prProblem('large') . ' / ' . $prProblem('linked'));
check(($prList['plain']['state'] ?? null) === 'off' && !isset($prList['plain']['parts']), 'a plugin without parts lists as before (no parts key)');
check(($prList['hugepic']['state'] ?? null) === 'broken' && str_contains($prProblem('hugepic'), "media/{$prHugeName}: 縦横が大きすぎます（4,000 万画素、1 辺 20,000px まで）"), 'a plugin\'s picture over the limit of pixels is said, as an upload refuses it: ' . $prProblem('hugepic'));
check(($prList['tailwebp']['state'] ?? null) === 'broken' && str_contains($prProblem('tailwebp'), "media/{$prTailName}: WebP の形が正しくありません"), 'a plugin\'s WebP not whole is said as such: ' . $prProblem('tailwebp'));
check(($prList['scripted']['state'] ?? null) === 'broken' && ($prList['scripted']['problem']['key'] ?? null) === 'scripts' && ($prList['scripted']['from'] ?? null) === 'added', 'one added with scripts never reads, whatever its plugin.json says');
check(($prList['extra']['from'] ?? null) === 'added' && ($prList['extra']['state'] ?? null) === 'off' && !isset($prList['nav-menu']) && ($prList['cards']['name'] ?? null) === '合成のカード', 'one added is marked so; one of the operator\'s id or of WGE\'s own is not used: ' . json_encode(array_keys($prList)));
check($prRead->reservedBy('cards') === 'operator' && $prRead->reservedBy('nav-menu') === 'wge' && $prRead->reservedBy('collection-filter') === 'wge' && $prRead->reservedBy('extra') === null, 'the ids that may not be added: the operator\'s and WGE\'s own, whether given or not');
// Without the source format (behind a front, §8 の 14), a plugin with parts does not read.
$prFront = array_column(Plugins::open($prDb, "{$prDir}/plugins", null)->resolve()['list'], null, 'id');
check(($prFront['cards']['state'] ?? null) === 'broken' && ($prFront['cards']['problem']['key'] ?? null) === 'parts' && ($prFront['plain']['state'] ?? null) === 'off', 'without a source format, one with parts does not read; one without does');
// Rules (⑤b): not read where the reader does not take them (behind a front, and as $prRead was opened);
// where it does, listed as declared, and none runs until its plugin is on.
check(($prList['ruled']['state'] ?? null) === 'broken' && ($prList['ruled']['problem'] ?? null) === ['key' => 'rules', 'message' => 'この置き方では、ルールを持つプラグインは使えません'] && ($prFront['ruled']['problem']['key'] ?? null) === 'rules' && ($prList['zz-early']['problem']['key'] ?? null) === 'rules', 'where rules are not read, a plugin with rules does not read (the operator\'s, or added)');
$prRules = Plugins::open($prDb, "{$prDir}/plugins", null, null, false, "{$prDir}/plugins-added", $format, true);
$prRuled = array_column($prRules->resolve()['list'], null, 'id');
check(($prRuled['ruled']['state'] ?? null) === 'off' && ($prRuled['ruled']['rules'] ?? null) === [$notifyRule] && ($prRuled['zz-early']['from'] ?? null) === 'added' && ($prRuled['cards']['state'] ?? null) === 'off' && !isset($prRuled['cards']['rules']) && $prRules->resolve()['rules'] === [], 'where they are read, a plugin lists its rules as declared (none for one without); none runs while it is off: ' . json_encode($prRuled['ruled'] ?? null, JSON_UNESCAPED_UNICODE));
// The order rules run in is the order names are taken (claimOrder; the review of 2026-12-11): the
// operator's first, then those added from the screen as they were approved, never by their ids.
check($prRules->enable('zz-early', ['rule-mail', 'rule-entries'], 1_000) === null && $prRules->enable('aa-late', ['rule-mail'], 2_000) === null && $prRules->enable('ruled', ['rule-mail'], 3_000) === null, 'the three with rules are turned on, the operator\'s last');
$prRan = $prRules->resolve()['rules'];
check(array_map(static fn (array $r): string => $r['plugin'] . ':' . $r['rule']['id'], $prRan) === ['ruled:tell', 'zz-early:both', 'aa-late:tell', 'aa-late:off'] && ($prRan[1]['pluginName'] ?? null) === '先に承認したルール' && ($prRan[1]['rule'] ?? null) === $bothRule, 'the rules of those on, the operator\'s first, then by approval (each as declared, a rule off too, which runs nothing): ' . json_encode(array_column($prRan, 'plugin')));
// A plugin whose approval is not of the rights it declares now waits, its rules with it.
$prDb->exec("UPDATE plugin_state SET permissions = '[\"rule-entries\"]' WHERE id = 'aa-late'");
check(array_values(array_unique(array_column($prRules->resolve()['rules'], 'plugin'))) === ['ruled', 'zz-early'] && (array_column($prRules->resolve()['list'], 'state', 'id')['aa-late'] ?? null) === 'changed', 'one approved with other rights than it declares runs none of its rules');
$prRules->disable('zz-early');
check(array_values(array_unique(array_column($prRules->resolve()['rules'], 'plugin'))) === ['ruled'], 'one turned off runs none');
// One approved whose data type comes to clash (types.json gained one of its name) is left off, its rules
// with it: a draft of it never goes into the site's type of that name. Without that type, it runs.
$prDb->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('clashy', '[\"data-types\",\"rule-entries\"]', 4000)");
$prClash = Plugins::open($prDb, "{$prDir}/plugins", ['version' => 1, 'types' => [$stallType]], null, false, "{$prDir}/plugins-added", $format, true)->resolve();
$prNoClash = $prRules->resolve();
check((array_column($prClash['list'], 'state', 'id')['clashy'] ?? null) === 'clash' && array_values(array_unique(array_column($prClash['rules'], 'plugin'))) === ['ruled']
    && (array_column($prNoClash['list'], 'state', 'id')['clashy'] ?? null) === 'on' && array_values(array_unique(array_column($prNoClash['rules'], 'plugin'))) === ['clashy', 'ruled'], 'a plugin whose type clashes runs none of its rules (the same approval without the clash runs them): ' . json_encode(array_column($prClash['rules'], 'plugin')));
// The review of ⑤b (低-2): a draft's data type is said with whose it is: the site's, the plugin's own, or another plugin's.
$prRows = array_column($prNoClash['list'], null, 'id');
check(($prRows['clashy']['rules'][0]['do'][0]['typeFrom'] ?? null) === 'self' && ($prRows['zz-early']['rules'][0]['do'][1]['typeFrom'] ?? null) === ['plugin' => '種類がぶつかるルール']
    && (array_column($prClash['list'], null, 'id')['clashy']['rules'][0]['do'][0]['typeFrom'] ?? null) === 'site', 'a rule\'s draft says whose data type it goes in (its own, another plugin\'s, the site\'s): ' . json_encode($prRows['zz-early']['rules'][0]['do'][1] ?? null, JSON_UNESCAPED_UNICODE));
check($prRules->hasRules() && !Plugins::open($prDb, "{$prDir}/starter-none", null, null, false, null, $format, true)->hasRules(), 'whether any plugin read has rules (none without plugins)');
// The smallest plugin to start from (tools/new-plugin.php, §4.2): two files of about 15 lines that read.
foreach (['hello-card' => 'hello-card.wge', 'header-x' => 'hello.wge', 'a--b' => 'hello.wge', 'page-en' => 'hello.wge', 'front' => 'hello.wge'] as $id => $partFile) {
    $starter = Plugins::starter($id);
    @mkdir("{$prDir}/starter/{$id}", 0775, true);
    foreach ($starter as $name => $bytes) {
        file_put_contents("{$prDir}/starter/{$id}/{$name}", $bytes);
    }
    $lines = array_sum(array_map(static fn (string $b): int => substr_count($b, "\n"), $starter));
    $read = array_column(Plugins::open($prDb, "{$prDir}/starter", null, null, false, null, $format)->resolve()['list'], null, 'id')[$id] ?? [];
    check(array_keys($starter) === ['plugin.json', $partFile] && $lines <= 16 && ($read['state'] ?? null) === 'off' && count($read['parts'] ?? []) === 1, "the starter plugin {$id} is two files of {$lines} lines that read as written: " . json_encode($read['problem'] ?? null, JSON_UNESCAPED_UNICODE));
}
$threw = false;
try {
    Plugins::starter('nav-menu');
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'no starter takes the id of a plugin of WGE\'s own');

// Displays (display-templates.md §2.1, §2.3, §6; A14 PR 3): the list's shape in plugin.json, and the
// right "displays" exactly when there are displays.
$okDisplay = ['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall', 'file' => 'stall-card.wge', 'fields' => ['name' => 'name', 'photo' => 'photo']];
$displaysManifest = ['version' => 1, 'id' => 'stalls', 'name' => '出展の見せ方', 'permissions' => ['displays'], 'displays' => [$okDisplay]];
$withDisplays = static fn (array $change): array => array_merge($displaysManifest, $change);
$withDisplay = static fn (array $change): array => array_merge($displaysManifest, ['displays' => [array_merge($okDisplay, $change)]]);
check(Plugins::check('stalls', $displaysManifest) === null, 'plugin.json: displays alone, with their right');
check(Plugins::check('stalls', $withDisplays(['permissions' => ['displays', 'data-types'], 'types' => [$stallType]])) === null && Plugins::check('stalls', $withDisplay(['fields' => []])) === null, 'plugin.json: displays and types, with both rights; a display with no slot ([] or {})');
check(Words::say(Plugins::RIGHTS['displays']) === 'データ一覧の表示の形を追加します。表示の形はこのサイトの部品（見出し・文章・ボタン・画像など）を組み合わせたもので、スクリプトを含まず、ほかのサイトの画像や埋め込みも表示しません。表示の形が使う画像は、サイトの画像に追加されます。ほかのサイトへリンクすることがあります。ページのデータ一覧で選んだときだけ使われます', 'the right is said in WGE\'s words (display-templates.md §4)');
$badDisplays = [
    'displays as an object' => [$withDisplays(['displays' => ['a' => $okDisplay]]), 'displays'],
    'no displays in the list' => [$withDisplays(['displays' => []]), 'displays'],
    'too many displays' => [$withDisplays(['displays' => array_map(static fn (int $i): array => array_merge($okDisplay, ['name' => "card-{$i}"]), range(1, 21))]), 'displays'],
    'a display as a string' => [$withDisplays(['displays' => ['stall-card']]), 'displays[0]'],
    'a display with more' => [$withDisplay(['css' => 'a{}']), 'displays[0].css'],
    'a display without its label' => [$withDisplays(['displays' => [array_diff_key($okDisplay, ['label' => 1])]]), 'displays[0].label'],
    'a display without fields' => [$withDisplays(['displays' => [array_diff_key($okDisplay, ['fields' => 1])]]), 'displays[0].fields'],
    'a display named in capitals' => [$withDisplay(['name' => 'Card']), 'displays[0].name'],
    'two displays of one name' => [$withDisplays(['displays' => [$okDisplay, $okDisplay]]), 'displays[1].name'],
    'a label of two lines' => [$withDisplay(['label' => "出展\nカード"]), 'displays[0].label'],
    'a type not a name' => [$withDisplay(['type' => 'Stall']), 'displays[0].type'],
    'a file not a .wge of the folder' => [$withDisplay(['file' => 'cards/stall.wge']), 'displays[0].file'],
    'fields as a list' => [$withDisplay(['fields' => ['name']]), 'displays[0].fields'],
    'a slot not a name' => [$withDisplay(['fields' => ['Name' => 'name']]), 'displays[0].fields'],
    'a field not a name' => [$withDisplay(['fields' => ['name' => 5]]), 'displays[0].fields'],
    'too many slots' => [$withDisplay(['fields' => array_combine(array_map(static fn (int $i): string => "s{$i}", range(1, 51)), array_fill(0, 51, 'name'))]), 'displays[0].fields'],
    'displays without their right' => [$withDisplays(['permissions' => []]), 'permissions'],
    'the right without displays' => [array_diff_key($withDisplays(['permissions' => ['displays', 'data-types'], 'types' => [$stallType]]), ['displays' => 1]), 'permissions'],
];
foreach ($badDisplays as $what => [$manifest, $key]) {
    $problem = Plugins::check('stalls', $manifest);
    check($problem !== null && $problem[0] === $key, "plugin.json: {$what} is refused at {$key}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
}

// Their files, read from the plugin's folder: each definition must read and keep a display's rules
// (Displays::displayProblem: the parts allowed, no picture from another site, the slots exactly those
// of "fields"), against the plugin's own type when it lists one of its own; the pictures it shows must
// be in its media/. A display for a type that is not its own is checked when a list uses it.
$dpType = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true],
    ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['食べ物', '物販']],
    ['name' => 'photo', 'label' => '写真', 'type' => 'image'],
    ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
    ['name' => 'url', 'label' => 'サイト', 'type' => 'url'],
]];
$dpFields = ['photo' => 'photo', 'kind' => 'kind', 'name' => 'name', 'about' => 'about', 'site' => 'url'];
$dpDef = "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"sample/photo.svg\" alt=\"\" ratio=\"4:3\" slot=\"photo\" />\n  <Text tone=\"muted\" slot=\"kind\">区分</Text>\n  <Heading level=\"3\" slot=\"name\">店の名前</Heading>\n  <Text slot=\"about\">紹介</Text>\n  <Image src=\"../media/{$prPngName}\" alt=\"出展者のしるし\" />\n  <Button href=\"https://example.com/\" variant=\"secondary\" slot=\"site\">お店のサイト</Button>\n</Stack>\n";
$dpManifest = static fn (array $display = [], array $more = []): array => ['name' => '出展の見せ方', 'permissions' => ['data-types', 'displays'], 'types' => [$dpType], 'displays' => [array_merge(['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall', 'file' => 'stall-card.wge', 'fields' => $dpFields], $display)]] + $more;
$prPut('plugins', 'dshow', $dpManifest(), ['stall-card.wge' => $dpDef, "media/{$prPngName}" => $prPng]);
$prPut('plugins', 'dhtml', $dpManifest(), ['stall-card.wge' => str_replace("  <Text slot=\"about\">紹介</Text>\n", "  <Text slot=\"about\">紹介</Text>\n  <Html><img src=\"https://cdn.example/x.png\" alt=\"\"></Html>\n", $dpDef), "media/{$prPngName}" => $prPng]);
$prPut('plugins', 'dext', $dpManifest(), ['stall-card.wge' => str_replace("../media/{$prPngName}", 'https://cdn.example/logo.png', $dpDef)]);
$prPut('plugins', 'dslot', $dpManifest(['fields' => array_diff_key($dpFields, ['about' => 1])]), ['stall-card.wge' => $dpDef, "media/{$prPngName}" => $prPng]);
$prPut('plugins', 'dkind', $dpManifest(['fields' => ['photo' => 'name'] + $dpFields]), ['stall-card.wge' => $dpDef, "media/{$prPngName}" => $prPng]);
$prPut('plugins', 'dnopic', $dpManifest(), ['stall-card.wge' => $dpDef]);
$prPut('plugins', 'dother', ['name' => 'お店の見せ方', 'permissions' => ['displays'], 'displays' => [['name' => 'shop-card', 'label' => 'お店のカード', 'type' => 'shop', 'file' => 'shop.wge', 'fields' => ['photo' => 'nothing_yet']]]], ['shop.wge' => "<Image src=\"sample/photo.svg\" alt=\"\" slot=\"photo\" />\n"]);
$dpList = array_column(Plugins::open($prDb, "{$prDir}/plugins", null, null, false, null, $format)->resolve()['list'], null, 'id');
$dpProblem = static fn (string $id): string => ($dpList[$id]['problem']['key'] ?? '') . ' ' . ($dpList[$id]['problem']['message'] ?? '');
check(($dpList['dshow']['state'] ?? null) === 'off' && ($dpList['dshow']['displays'] ?? null) === [['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall']] && !isset($dpList['dshow']['parts']) && !isset($dpList['cards']['displays']), 'a plugin with a display reads, listed with it (and one without lists as before): ' . $dpProblem('dshow'));
check(($dpList['dhtml']['state'] ?? null) === 'broken' && str_starts_with($dpProblem('dhtml'), 'displays[0].file stall-card.wge 6 行 3 列: 表示の形には「HTML」（Html）は置けません'), 'a definition with Html is refused, with the file, the line and the column: ' . $dpProblem('dhtml'));
check(($dpList['dext']['state'] ?? null) === 'broken' && str_starts_with($dpProblem('dext'), 'displays[0].file stall-card.wge 6 行 3 列: 表示の形の画像は、プラグインの media/ の画像'), 'a picture from another site is refused: ' . $dpProblem('dext'));
check(str_starts_with($dpProblem('dslot'), 'displays[0].fields stall-card.wge 5 行 3 列: 差し込み口「about」に当てる項目が fields にありません'), 'the slots are exactly those of fields: ' . $dpProblem('dslot'));
check(str_starts_with($dpProblem('dkind'), 'displays[0].fields stall-card.wge 2 行 3 列: 差し込み口「photo」（Image）には、項目「name」（入力形式 text）を当てられません'), 'with its own type, the kinds of the fields are checked when it is read: ' . $dpProblem('dkind'));
check(str_contains($dpProblem('dnopic'), "stall-card.wge が使う media/{$prPngName}: ありません"), 'a picture it shows must be in its media/: ' . $dpProblem('dnopic'));
check(($dpList['dother']['state'] ?? null) === 'off' && ($dpList['dother']['displays'][0]['type'] ?? null) === 'shop', 'a display for a type not its own reads (its fields are checked when a list uses it)');
$dpFront = array_column(Plugins::open($prDb, "{$prDir}/plugins", null)->resolve()['list'], null, 'id');
check(($dpFront['dshow']['state'] ?? null) === 'broken' && ($dpFront['dshow']['problem'] ?? null) === ['key' => 'displays', 'message' => 'この置き方では、表示の形を持つプラグインは使えません'] && ($dpFront['dother']['problem']['key'] ?? null) === 'displays', 'without a source format (behind a front), one with displays does not read');
$prRead = $prDb = null;
removeTree($prDir);

// A site with types.json (the event type of part 11) and a folder of plugins.
$plDir = sys_get_temp_dir() . '/wge-test-plugins-' . bin2hex(random_bytes(4));
$plSite = $plDir . '/site';
$plFolder = $plDir . '/plugins';
mkdir($plSite, 0775, true);
$putPlugin = static function (string $name, ?string $json) use ($plFolder): void {
    @mkdir($plFolder . '/' . $name, 0775, true);
    if ($json !== null) {
        file_put_contents($plFolder . '/' . $name . '/plugin.json', $json);
    }
};
$putPlugin('stalls', json_encode($okManifest, JSON_UNESCAPED_UNICODE));
$putPlugin('dup', json_encode($withManifest(['id' => 'dup', 'name' => '型の名前がぶつかる', 'types' => [array_merge($stallType, ['id' => 'event'])]]), JSON_UNESCAPED_UNICODE));
$putPlugin('broken', '{"version": 1,');
$putPlugin('empty', null);
$putPlugin('Bad_Name', json_encode($okManifest));
$putPlugin('.hidden', json_encode($okManifest));
file_put_contents($plFolder . '/README.md', "plugins go here\n");
$eventDecl = ['version' => 1, 'types' => [$okType]];
$plDb = TestDb::open('sqlite::memory:');
$plClock = 2_000_000;
$plNow = static function () use (&$plClock): int {
    return $plClock += 1000;
};
$plugins = Plugins::open($plDb, $plFolder, $eventDecl);
$pl = new Api($plDb, $plSite, $format, $renderer, $plNow, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: $plugins->resolve()['data'], plugins: $plugins);
$plp = static fn (string $path, array $body) => $pl->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$plr = static fn (string $path): string => (string) @file_get_contents($plSite . '/' . $path);
$typeIds = static function () use (&$pl): array {
    [, $body] = $pl->handle('GET', '/api/ping', '', []);
    return array_column($body['types'] ?? [], 'id');
};

[, $body] = $pl->handle('GET', '/api/ping', '', []);
check(($body['plugins'] ?? null) === true && $typeIds() === ['event'], 'ping says there are plugins; only the types of types.json are used before one is on');
[$status, $body] = $pl->handle('GET', '/api/plugins', '', []);
$byId = array_column($body['plugins'] ?? [], null, 'id');
check($status === 200 && array_column($body['plugins'], 'id') === ['Bad_Name', 'broken', 'dup', 'empty', 'stalls'], 'the list has every folder in the order of their names, without hidden ones and files: ' . json_encode(array_column($body['plugins'] ?? [], 'id')));
check(($byId['stalls']['state'] ?? null) === 'off' && $byId['stalls']['name'] === '合成の出展' && $byId['stalls']['version'] === '1.0.0' && $byId['stalls']['types'] === [['id' => 'stall', 'label' => '出展']], 'a plugin is off until an admin turns it on');
check(($byId['stalls']['permissions'] ?? null) === [['id' => 'data-types', 'label' => Words::say(Plugins::RIGHTS['data-types'])]], 'its rights are shown in the words of WGE');
// In the language the editor names (x-wge-lang, admin-english.md §30), for that request only.
[, $english] = $pl->handle('GET', '/api/plugins', '', ['x-wge-lang' => 'en']);
$label = array_column($english['plugins'] ?? [], null, 'id')['stalls']['permissions'][0]['label'] ?? '';
check($label === Words::in('en')->t('plugins.right.data-types') && $label !== Words::in('ja')->t('plugins.right.data-types') && preg_match('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $label) === 0, 'its rights in English for an English editor: ' . $label);
check(Words::now()->lang() === 'ja' && $pl->handle('GET', '/api/plugins', '', ['x-wge-lang' => 'fr'])[1] === $body, 'the next request is not in English; a language WGE lacks is passed over');
check(($byId['broken']['state'] ?? null) === 'broken' && $byId['broken']['problem']['key'] === 'plugin.json' && ($byId['empty']['problem']['message'] ?? '') === 'plugin.json がありません' && ($byId['Bad_Name']['problem']['key'] ?? null) === 'id', 'one that cannot be read is listed with why: ' . json_encode([$byId['broken'] ?? null, $byId['Bad_Name'] ?? null], JSON_UNESCAPED_UNICODE));

[$status] = $pl->handle('POST', '/api/plugins/stalls/enable', json_encode(['permissions' => ['data-types']]), ['content-type' => 'application/json']);
check($status === 403, 'turning one on needs the request header, as every change does');
[$status, $body] = $plp('/api/plugins/stalls/enable', ['permissions' => []]);
check($status === 409 && $body['reason'] === 'permissions' && array_column($body['permissions'], 'id') === ['data-types'], 'rights other than those it declares are refused, with those it declares');
[$status] = $plp('/api/plugins/stalls/enable', []);
check($status === 400, 'the rights must be sent');
[$status, $body] = $plp('/api/plugins/broken/enable', ['permissions' => []]);
check($status === 422 && $body['reason'] === 'invalid' && $body['problem']['key'] === 'plugin.json', 'one that cannot be read cannot be turned on');
[$status, $body] = $plp('/api/plugins/nope/enable', ['permissions' => []]);
check($status === 404 && $body['reason'] === 'not-found', 'nor one that is not there');
[$status, $body] = $plp('/api/plugins/dup/enable', ['permissions' => ['data-types']]);
check($status === 409 && $body['reason'] === 'clash' && str_contains($body['problem']['message'], 'types.json'), 'a type of a name already used is refused, saying by what: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status] = $pl->handle('GET', '/api/plugins/stalls/enable', '', []);
check($status === 405, 'turning on is a POST');
[$status] = $plp('/api/plugins', []);
check($status === 405, 'the list is a GET');

// Before it is on, its type is not there: data-stall-… is refused as an unknown type's.
[$status] = $plp('/api/pages/data-stall-curry/load', ['initialSource' => $entry(['name' => '合成のカレー']), 'create' => true]);
check($status === 404, 'a thing of a plugin that is off is not made');
$plp('/api/pages/stalls/load', ['initialSource' => "<Section>\n  <Collection type=\"stall\" />\n</Section>\n", 'meta' => ['title' => '出展', 'path' => 'stalls.html']]);
$plp('/api/pages/stalls/publish', ['revision' => 0]);
check(str_contains($plr('stalls.html'), '<div class="wge-collection"></div>'), 'a list of its type is left empty while it is off');

[$status, $body] = $plp('/api/plugins/stalls/enable', ['permissions' => ['data-types']]);
$byId = array_column($body['plugins'] ?? [], null, 'id');
check($status === 200 && ($byId['stalls']['state'] ?? null) === 'on' && ($byId['dup']['state'] ?? null) === 'off', 'with its rights, it is turned on');
check($typeIds() === ['event', 'stall'], 'its types come after those of types.json: ' . json_encode($typeIds()));
check(str_contains($plr('stalls.html'), '準備中です。'), 'turning it on writes the pages again: its list is there, still empty');
[$status] = $plp('/api/pages/data-stall-curry/load', ['initialSource' => $entry(['name' => '合成のカレー']), 'create' => true]);
[$status2] = $plp('/api/pages/data-stall-curry/publish', ['revision' => 0]);
check($status === 200 && $status2 === 200 && str_contains($plr('stalls.html'), 'id="curry"'), 'then a thing of its type is made and published, and listed');

// Turned off, what it added is not used, and nothing is lost.
[$status, $body] = $plp('/api/plugins/stalls/disable', []);
check($status === 200 && $typeIds() === ['event'], 'turned off, its types are gone');
check(!str_contains($plr('stalls.html'), 'curry') && str_contains($plr('stalls.html'), '<div class="wge-collection"></div>'), 'and the pages are written again without its things');
[$status] = $plp('/api/pages/data-stall-curry/load', ['initialSource' => $entry([])]);
[, $list] = $pl->handle('GET', '/api/pages', '', []);
check($status === 404 && !in_array('data-stall-curry', array_column([...$list['pages'], ...($list['entries'] ?? [])], 'id'), true), 'its things are neither opened nor listed while it is off');
[$status] = $plp('/api/plugins/stalls/disable', []);
check($status === 200, 'turning off one that is off is no error');
$plp('/api/plugins/stalls/enable', ['permissions' => ['data-types']]);
check(str_contains($plr('stalls.html'), 'id="curry"'), 'turned on again, its things are back as they were');

// When the rights saved are not those it declares now (a new version asks for others), it waits.
$plDb->exec("UPDATE plugin_state SET permissions = '[]' WHERE id = 'stalls'");
$again = Plugins::open($plDb, $plFolder, $eventDecl)->resolve();
$byId = array_column($again['list'], null, 'id');
check(($byId['stalls']['state'] ?? null) === 'changed' && $byId['stalls']['approved'] === [] && $again['data']->typeIds() === ['event'], 'with other rights declared than approved, it waits for a new approval and adds nothing');
$plDb->exec("UPDATE plugin_state SET permissions = '[\"data-types\"]' WHERE id = 'stalls'");
// A plugin whose type comes to clash later (types.json gained one) is left off; the site still runs.
$clashing = Plugins::open($plDb, $plFolder, ['version' => 1, 'types' => [$okType, $stallType]])->resolve();
$byId = array_column($clashing['list'], null, 'id');
check(($byId['stalls']['state'] ?? null) === 'clash' && $clashing['data']->typeIds() === ['event', 'stall'], 'a type that comes to clash leaves the plugin off, and types.json wins');

// Without the folder: nothing of this, and no table is made.
$noPl = new Api(TestDb::open('sqlite::memory:'), $plSite, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
[, $body] = $noPl->handle('GET', '/api/ping', '', []);
[$status] = $noPl->handle('GET', '/api/plugins', '', []);
check(!array_key_exists('plugins', $body) && $status === 404, 'without plugins, ping is as before and there is no list of them');
$blogOnly = new Api(TestDb::open('sqlite::memory:'), $plSite, $format, $renderer, blog: new Blog('合成のブログ', $format, $renderer), plugins: $plugins);
[$status] = $blogOnly->handle('GET', '/api/plugins', '', []);
check($status === 404, 'plugins are a site\'s only, not a blog\'s');
$fresh = TestDb::open('sqlite::memory:');
check($fresh->query("SELECT 1 FROM sqlite_master WHERE name = 'plugin_state'")->fetchColumn() === false, 'the database has no table for them until there is a folder of plugins');
$pl = $noPl = $blogOnly = $plugins = null;
removeTree($plDir);

// ------------------------------------------------------- part 13: the plugins' scripts (plugins.md §8, rendering.md §7.9)

$scDir = sys_get_temp_dir() . '/wge-test-scripts-' . bin2hex(random_bytes(4));
$scSite = $scDir . '/site';
$scFolder = $scDir . '/plugins';
mkdir($scSite, 0775, true);
// The plugin this repository ships, as an operator puts it.
mkdir($scFolder . '/collection-filter', 0775, true);
foreach (['plugin.json', 'filter.js'] as $f) {
    copy($packages . '/plugins/collection-filter/' . $f, $scFolder . '/collection-filter/' . $f);
}
mkdir($scFolder . '/nofile', 0775, true);
file_put_contents($scFolder . '/nofile/plugin.json', json_encode(['version' => 1, 'id' => 'nofile', 'name' => 'ファイルが無い', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'gone.js', 'on' => 'collection']]]));
$scDb = TestDb::open('sqlite::memory:');
$scPlugins = Plugins::open($scDb, $scFolder, $eventDecl);
$sc = new Api($scDb, $scSite, $format, $renderer, $plNow, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: $scPlugins->resolve()['data'], plugins: $scPlugins);
$scp = static fn (string $path, array $body) => $sc->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$scr = static fn (string $path): string => (string) @file_get_contents($scSite . '/' . $path);

[, $body] = $sc->handle('GET', '/api/plugins', '', []);
$byId = array_column($body['plugins'], null, 'id');
check(($byId['collection-filter']['state'] ?? null) === 'off' && $byId['collection-filter']['scripts'] === [['file' => 'filter.js', 'on' => 'collection']] && $byId['collection-filter']['types'] === [], 'the shipped plugin reads, with its script and no types');
check(array_column($byId['collection-filter']['permissions'], 'id') === ['viewer-script'] && str_contains($byId['collection-filter']['permissions'][0]['label'], 'ログインしている人'), 'its right says that it runs for those signed in too');
check(($byId['nofile']['state'] ?? null) === 'broken' && $byId['nofile']['problem']['key'] === 'scripts[0].file', 'a script that is not there is named');

// Pages: one with a grouped list, one in a folder, one without a list.
$scp('/api/pages/data-event-a/load', ['initialSource' => $entry(['name' => '合成の企画']), 'create' => true]);
$scp('/api/pages/data-event-a/publish', ['revision' => 0]);
$scp('/api/pages/list/load', ['initialSource' => "<Section>\n  <Collection type=\"event\" />\n</Section>\n", 'meta' => ['title' => '一覧', 'path' => 'list.html']]);
$scp('/api/pages/list/publish', ['revision' => 0]);
$scp('/api/pages/deep/load', ['initialSource' => "<Collection type=\"event\" />\n", 'meta' => ['title' => '下の一覧', 'path' => 'en/more/list.html']]);
$scp('/api/pages/deep/publish', ['revision' => 0]);
$scp('/api/pages/plain/load', ['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => '文だけ', 'path' => 'plain.html']]);
$scp('/api/pages/plain/publish', ['revision' => 0]);
$before = ['list.html' => $scr('list.html'), 'plain.html' => $scr('plain.html')];
check(!str_contains($before['list.html'], '<script') && !str_contains($before['list.html'], 'Content-Security-Policy') && !is_dir($scSite . '/_wge'), 'while it is off, nothing of it is written');

[$status] = $scp('/api/plugins/collection-filter/enable', ['permissions' => ['viewer-script']]);
$js = (string) file_get_contents($scFolder . '/collection-filter/filter.js');
$integrity = 'sha384-' . base64_encode(hash('sha384', $js, true));
$v = substr(hash('sha256', $js), 0, 16);
check($status === 200 && $scr('_wge/plugins/collection-filter/filter.js') === $js, 'turned on, its script is copied into the site, as it is');
$list = $scr('list.html');
check(str_contains($list, "<meta http-equiv=\"Content-Security-Policy\" content=\"script-src https://fest.example/_wge/plugins/; object-src 'none'; base-uri 'none'\">"), 'a page with a list lets scripts come only from the site\'s folder of them: ' . $list);
check(str_contains($list, '<script src="_wge/plugins/collection-filter/filter.js?v=' . $v . '" integrity="' . $integrity . '" defer></script>'), 'and loads the script with the hash of what it must be');
check(str_contains($scr('en/more/list.html'), '<script src="../../_wge/plugins/collection-filter/filter.js?v=' . $v . '"'), 'a page in a folder loads it from there');
check($scr('plain.html') === $before['plain.html'], 'a page without a list is as before, to the byte');
check(str_replace(["<meta http-equiv=\"Content-Security-Policy\" content=\"script-src https://fest.example/_wge/plugins/; object-src 'none'; base-uri 'none'\">\n", '<script src="_wge/plugins/collection-filter/filter.js?v=' . $v . '" integrity="' . $integrity . "\" defer></script>\n"], '', $list) === $before['list.html'], 'and a page with one differs only by those two lines');
$scDb->exec("INSERT INTO site_files (path, page) VALUES ('_wge/plugins/old/x.js', '')");
@mkdir($scSite . '/_wge/plugins/old', 0775, true);
file_put_contents($scSite . '/_wge/plugins/old/x.js', 'old');
$sc->rebuildSite();
check(!is_file($scSite . '/_wge/plugins/old/x.js') && is_file($scSite . '/_wge/plugins/collection-filter/filter.js'), 'a rebuild removes a script WGE wrote that is no longer on, and keeps those that are');

[$status] = $scp('/api/plugins/collection-filter/disable', []);
check($status === 200 && !is_dir($scSite . '/_wge') && $scr('list.html') === $before['list.html'], 'turned off, the script is removed with its folders, and the pages are as before');

// Without the site's address, this origin: and a file of WGE's place that WGE did not write is kept.
$scSelf = new Api($scDb, $scSite, $format, $renderer, $plNow, site: new Site('合成の祭', $schema), data: $scPlugins->resolve()['data'], plugins: $scPlugins);
mkdir($scSite . '/_wge/plugins/collection-filter', 0775, true);
file_put_contents($scSite . '/_wge/plugins/collection-filter/filter.js', 'not ours');
$scSelf->handle('POST', '/api/plugins/collection-filter/enable', json_encode(['permissions' => ['viewer-script']]), $json);
check($scr('_wge/plugins/collection-filter/filter.js') === 'not ours', 'a file there that WGE did not write is never overwritten');
check(str_contains($scr('list.html'), "content=\"script-src 'self'; object-src 'none'; base-uri 'none'\""), 'without the site\'s address, scripts may come from this origin only');
// A post of the site's blog with a list (site.md §9): framed as posts are, loading from two folders up.
$sbDir = $scDir . '/with-blog';
mkdir($sbDir . '/site', 0775, true);
$sbDb = TestDb::open('sqlite::memory:');
$sbPlugins = Plugins::open($sbDb, $scFolder, $eventDecl);
$sb = new Api($sbDb, $sbDir . '/site', $format, $renderer, $plNow, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), data: $sbPlugins->resolve()['data'], plugins: $sbPlugins);
$sbp = static fn (string $path, array $body) => $sb->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$sbp('/api/plugins/collection-filter/enable', ['permissions' => ['viewer-script']]);
$sbp('/api/pages/20261130-abcd/load', ['initialSource' => "<Collection type=\"event\" />\n", 'meta' => ['title' => '一覧の記事', 'date' => '2026-11-30']]);
$sbp('/api/pages/20261130-abcd/publish', ['revision' => 0]);
$post = (string) @file_get_contents($sbDir . '/site/blog/20261130-abcd/index.html');
check(str_contains($post, '<script src="../../_wge/plugins/collection-filter/filter.js?v=' . $v . '" integrity="' . $integrity . '" defer></script>') && str_contains($post, "script-src https://fest.example/_wge/plugins/;") && str_contains($post, 'wge-post-head') && is_file($sbDir . '/site/_wge/plugins/collection-filter/filter.js'), 'a post of the site\'s blog with a list loads it from two folders up, framed as posts are: ' . $post);
check(!str_contains((string) @file_get_contents($sbDir . '/site/blog/index.html'), '<script'), 'the blog\'s contents page has none');
$sb = $sbPlugins = null;
$sc = $scSelf = $scPlugins = null;
removeTree($scDir);

// ------------------------------------------------------- part 14: tables, links between types, how groups are shown (data.md §9)

// The shared cases of refs (fixtures/data.json), run by data-core.mjs too.
$refsFixture = $dataFixture['refs'];
$refsData = Data::fromDeclaration(['version' => 1, 'types' => $refsFixture['declared']]);
check($refsData->forEditor() === $refsFixture['editor'], 'data.json refs: the editor gets each ref with the type it points to, and no page, links or table: ' . json_encode($refsData->forEditor(), JSON_UNESCAPED_UNICODE));
$refsType = $refsData->type($refsFixture['type']);
foreach ($refsFixture['cases'] as $c) {
    $error = Data::checkEntry($refsType, $c['source']);
    check($error === $c['error'], "data.json refs: {$c['name']}: " . json_encode($error, JSON_UNESCAPED_UNICODE));
    if ($c['error'] === null) {
        check(Data::firstMissing($refsType, $c['source']) === $c['missing'], "data.json refs: {$c['name']}: missing");
        check(Data::titleOf($refsType, $c['source']) === $c['title'], "data.json refs: {$c['name']}: title");
    }
}

// The declaration (data.md §9.1): each mistake is refused, naming where it is.
$exType = ['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true],
    ['name' => 'photo', 'label' => '写真', 'type' => 'image'],
]];
$ttType = ['id' => 'timetable', 'label' => 'タイムテーブル', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true],
    ['name' => 'day', 'label' => '日', 'type' => 'choice', 'values' => ['1日目', '2日目']],
    ['name' => 'time', 'label' => '時間', 'type' => 'text'],
    ['name' => 'event', 'label' => '出展', 'type' => 'ref', 'to' => 'exhibitor'],
    ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
]];
$withTt = static fn (array $change): array => ['version' => 1, 'types' => [array_merge($ttType, $change), $exType]];
$withTtField = static fn (array $field): array => $withTt(['fields' => [...$ttType['fields'], $field]]);
$badViews = [
    'a ref without the type it points to' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref']), 'types[0].fields[5].to'],
    'to on a field that is no ref' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'text', 'to' => 'exhibitor']), 'types[0].fields[5].to'],
    'to that is no type id' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => 'Exhibitor']), 'types[0].fields[5].to'],
    'to as a list' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => ['exhibitor']]), 'types[0].fields[5].to'],
    'to a type not declared' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => 'sponsor']), 'types[0].fields[5].to'],
    'to its own type' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => 'timetable']), 'types[0].fields[5].to'],
    'a max for a ref' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => 'exhibitor', 'max' => 10]), 'types[0].fields[5].max'],
    'values for a ref' => [$withTtField(['name' => 'other', 'label' => '別', 'type' => 'ref', 'to' => 'exhibitor', 'values' => ['a']]), 'types[0].fields[5].values'],
    'sorting by a ref' => [$withTt(['sort' => ['event']]), 'types[0].sort[0]'],
    'a card badge that is a ref' => [$withTt(['card' => ['badge' => 'event']]), 'types[0].card.badge'],
    'a page that is no file' => [$withTt(['page' => 'timetable']), 'types[0].page'],
    'a page from the root' => [$withTt(['page' => '/timetable.html']), 'types[0].page'],
    'a page under blog/, which is WGE\'s' => [$withTt(['page' => 'blog/timetable.html']), 'types[0].page'],
    'a page that is a number' => [$withTt(['page' => 1]), 'types[0].page'],
    'a page that is null' => [$withTt(['page' => null]), 'types[0].page'],
    'links as a list' => [$withTt(['links' => ['name']]), 'types[0].links'],
    'links from a field not there' => [$withTt(['links' => ['nope' => 'event']]), 'types[0].links.nope'],
    'links from many lines' => [$withTt(['links' => ['about' => 'event']]), 'types[0].links.about'],
    'links from the ref itself (the wrong way round)' => [$withTt(['links' => ['event' => 'name']]), 'types[0].links.event'],
    'links through a field that is no ref' => [$withTt(['links' => ['name' => 'time']]), 'types[0].links.name'],
    'links through a field not there' => [$withTt(['links' => ['name' => 'nope']]), 'types[0].links.name'],
    'links through a ref of another type' => [['version' => 1, 'types' => [array_merge($ttType, ['links' => ['name' => 'event']]), array_merge($exType, ['links' => ['name' => 'event']])]], 'types[1].links.name'],
    'a table of no columns' => [$withTt(['table' => []]), 'types[0].table'],
    'a table of 9 columns' => [$withTt(['fields' => [...$ttType['fields'], ...array_map(static fn (int $i): array => ['name' => "c{$i}", 'label' => "列{$i}", 'type' => 'text'], range(1, 4))], 'table' => ['name', 'day', 'time', 'event', 'about', 'c1', 'c2', 'c3', 'c4']]), 'types[0].table'],
    'a table that is no list' => [$withTt(['table' => 'name']), 'types[0].table'],
    'a table that is null' => [$withTt(['table' => null]), 'types[0].table'],
    'a picture in a table' => [['version' => 1, 'types' => [$ttType, array_merge($exType, ['table' => ['name', 'photo']])]], 'types[1].table[1]'],
    'a column not there' => [$withTt(['table' => ['name', 'nope']]), 'types[0].table[1]'],
    'a column twice' => [$withTt(['table' => ['name', 'time', 'name']]), 'types[0].table[2]'],
    'a logo whose picture is text (logos are part ②, §9.5)' => [$withTt(['logo' => ['image' => 'name']]), 'types[0].logo.image'],
];
foreach ($badViews as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json §9: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json §9: {$what} is refused at {$key}, not {$e->key}");
    }
}
$wholeTt = array_merge($ttType, ['page' => 'en/timetable.html', 'links' => ['name' => 'event', 'day' => 'event'], 'table' => ['time', 'name', 'event', 'about', 'day'], 'card' => ['meta' => ['time', 'event']]]);
check(Data::fromDeclaration(['version' => 1, 'types' => [$wholeTt, $exType]])->has('timetable'), 'types.json §9: a ref to a type declared after it, a page in a folder, links from text and choice, a table, a ref in a card\'s meta');
check(Data::fromDeclaration(['version' => 1, 'types' => [$exType, array_merge($ttType, ['links' => []])]])->has('exhibitor'), 'types.json §9: a ref to a type declared before it, and empty links');
// Each declaration alone (data.md §9.1, §9.7): types.json's refs point to its own types, a plugin's to its own.
try {
    Data::fromDeclaration(['version' => 1, 'types' => [$ttType]]);
    check(false, 'types.json alone: a ref to a type it does not declare (one a plugin has) is refused');
} catch (DataError $e) {
    check($e->key === 'types[0].fields[3].to', 'types.json alone: a ref to a type it does not declare (one a plugin has) is refused at its field: ' . $e->key);
}
$ttManifest = ['version' => 1, 'id' => 'times', 'name' => '合成のタイムテーブル', 'permissions' => ['data-types'], 'types' => [$ttType]];
$problem = Plugins::check('times', $ttManifest);
check($problem !== null && $problem[0] === 'types[0].fields[3].to', 'plugin.json: a ref to a type of types.json is refused: ' . json_encode($problem, JSON_UNESCAPED_UNICODE));
check(Plugins::check('times', array_merge($ttManifest, ['types' => [$ttType, $exType]])) === null, 'plugin.json: a ref to a type of the same plugin');

// A ref of types.json to a plugin's type, the plugin named (data.md §9.15): read alone, it is not checked
// to be there (the plugin may be off or gone, and the site is served all the same); with the plugins'
// types (Plugins::resolve), it is that plugin's type, never another's of the same id. The shared cases
// (fixtures/data.json outward) are run by data-core.mjs too.
$outward = $dataFixture['outward'];
$outOff = Data::fromDeclaration(['version' => 1, 'types' => $outward['declared']]);
check($outOff->forEditor() === $outward['editorOff'], 'data.json outward: types.json alone reads, the ref said to point to nothing there (absent): ' . json_encode($outOff->forEditor(), JSON_UNESCAPED_UNICODE));
$outOwners = array_fill_keys(array_column($outward['plugin']['types'], 'id'), $outward['plugin']['id']);
$outOn = Data::fromDeclaration(['version' => 1, 'types' => [...$outward['declared'], ...$outward['plugin']['types']]], $outOwners);
check($outOn->forEditor() === $outward['editorOn'], 'data.json outward: with the plugin\'s types, the ref is that type\'s: ' . json_encode($outOn->forEditor(), JSON_UNESCAPED_UNICODE));
$outOther = Data::fromDeclaration(['version' => 1, 'types' => [...$outward['declared'], ...$outward['plugin']['types']]], array_fill_keys(array_keys($outOwners), 'fake'));
check(array_column($outOther->forEditor()[0]['fields'], null, 'name')['event']['absent'] ?? false, 'another plugin\'s type of the same id is not the one pointed to');
foreach ([[$outOff, 'off'], [$outOn, 'on']] as [$outData, $when]) {
    foreach ($outward['cases'] as $c) {
        $outType = $outData->type($outward['type']);
        check(Data::checkEntry($outType, $c['source']) === $c['error'], "data.json outward ({$when}): {$c['name']}");
        if ($c['error'] === null) {
            check(Data::firstMissing($outType, $c['source']) === $c['missing'] && Data::titleOf($outType, $c['source']) === $c['title'], "data.json outward ({$when}): {$c['name']}: missing and title");
        }
    }
}
// Without a plugin named, a ref is as before for the editor, to the byte (no key added).
check(array_column(Data::fromDeclaration(['version' => 1, 'types' => [$ttType, $exType]])->forEditor()[0]['fields'], null, 'name')['event'] === ['name' => 'event', 'label' => '出展', 'type' => 'ref', 'required' => false, 'to' => 'exhibitor'], 'a ref of its own declaration: for the editor as before');
// What is refused, at the field's plugin: on a field that is no ref, an id not of a plugin's form, a type of
// types.json's own (or its own type) named with a plugin; and a plugin's own type naming one.
$outTt = $outward['declared'][0];
$outField = static fn (array $change): array => ['version' => 1, 'types' => [array_merge($outTt, ['fields' => [$outTt['fields'][0], array_merge($outTt['fields'][1], $change)]])]];
$outBad = [
    'plugin on a field that is no ref' => [['version' => 1, 'types' => [array_merge($outTt, ['fields' => [...$outTt['fields'], ['name' => 'other', 'label' => '別', 'type' => 'text', 'plugin' => 'shows']]])]], 'types[0].fields[2].plugin'],
    'a plugin id of capitals' => [$outField(['plugin' => 'Shows']), 'types[0].fields[1].plugin'],
    'a plugin id empty' => [$outField(['plugin' => '']), 'types[0].fields[1].plugin'],
    'a plugin id not a string' => [$outField(['plugin' => 1]), 'types[0].fields[1].plugin'],
    'a plugin id too long (33)' => [$outField(['plugin' => 'a' . str_repeat('b', 32)]), 'types[0].fields[1].plugin'],
    'a plugin named for its own type' => [$outField(['to' => 'timetable']), 'types[0].fields[1].plugin'],
    'a plugin named for another type of types.json' => [['version' => 1, 'types' => [$outTt, array_merge($outward['plugin']['types'][0], ['page' => 'x.html'])]], 'types[0].fields[1].plugin'],
];
foreach ($outBad as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json §9.15: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json §9.15: {$what} is refused at {$key}, not {$e->key}");
    }
}
check(Data::fromDeclaration($outField(['plugin' => 'a' . str_repeat('b', 31)]))->has('timetable'), 'types.json §9.15: a plugin id of 32 characters');
$problem = Plugins::check('times', array_merge($ttManifest, ['types' => [$outTt]]));
check($problem !== null && $problem[0] === 'types[0].fields[1].plugin' && str_contains($problem[1], 'プラグインのデータの種類は'), 'plugin.json: a ref naming a plugin is refused (a plugin\'s types point to its own only): ' . json_encode($problem, JSON_UNESCAPED_UNICODE));

// A site with a blog, and the two types: the exhibitors listed on exhibitors.html, the timetable
// on timetable.html, its names linked to the exhibitors. Synthetic names only.
$viewDecl = ['version' => 1, 'types' => [
    [
        'id' => 'timetable', 'label' => 'タイムテーブル', 'title' => 'name',
        'fields' => [
            ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true],
            ['name' => 'day', 'label' => '日', 'type' => 'choice', 'values' => ['10月17日（土）', '10月18日（日）', '10月19日（月）']],
            ['name' => 'time', 'label' => '時間', 'type' => 'text'],
            ['name' => 'event', 'label' => '出展', 'type' => 'ref', 'to' => 'exhibitor'],
            ['name' => 'place', 'label' => '場所', 'type' => 'longtext'],
            ['name' => 'site', 'label' => 'サイト', 'type' => 'url'],
            ['name' => 'order', 'label' => '並び順', 'type' => 'int'],
        ],
        'sort' => ['day', 'time'],
        'card' => ['meta' => ['time', 'event']],
        'page' => 'timetable.html',
        'links' => ['name' => 'event'],
        'table' => ['time', 'name', 'event', 'place', 'site', 'order'],
    ],
    [
        'id' => 'exhibitor', 'label' => '出展', 'title' => 'name',
        'fields' => [
            ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'required' => true],
            ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['ステージ', '屋内']],
        ],
        'sort' => ['kind'],
        'card' => ['badge' => 'kind'],
        'page' => 'exhibitors.html',
    ],
]];
$vwDir = sys_get_temp_dir() . '/wge-test-views-' . bin2hex(random_bytes(4));
mkdir($vwDir);
$vwDb = TestDb::open('sqlite::memory:');
$vwClock = 3_000_000;
$vwNow = static function () use (&$vwClock): int {
    return $vwClock += 1000;
};
$vwApi = static fn (array $decl): Api => new Api($vwDb, $vwDir, $format, $renderer, $vwNow, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), data: Data::fromDeclaration($decl));
$vw = $vwApi($viewDecl);
$vwp = static function (string $path, array $body) use (&$vw, $json): array {
    return $vw->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};
$vwr = static fn (string $path): string => (string) @file_get_contents($vwDir . '/' . $path);
$make = static function (string $id, array $fields, bool $publish = true) use ($vwp, $entry): void {
    $vwp("/api/pages/{$id}/load", ['initialSource' => $entry($fields), 'create' => true]);
    if ($publish) {
        $vwp("/api/pages/{$id}/publish", ['revision' => 0]);
    }
};
$takeBack = static function (string $id) use (&$vw, $vwp): void {
    [, $versions] = $vw->handle('GET', "/api/pages/{$id}/versions", '', []);
    $live = array_values(array_filter($versions['versions'], static fn (array $v): bool => $v['live']))[0]['id'];
    $vwp("/api/pages/{$id}/undo-publish", ['versionId' => $live, 'unpublish' => true]);
};
$putPage = static function (string $id, string $path, string $source) use ($vwp): void {
    $vwp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $vwp("/api/pages/{$id}/publish", ['revision' => 0]);
};
// The list in a page, from its start tag to its end tag.
$listIn = static function (string $html, int $nth = 0): string {
    preg_match_all('#\n( *)<div class="wge-collection">\n.*?\n\1</div>|<div class="wge-collection"></div>#s', $html, $m);
    return $m[0][$nth] ?? '';
};

$make('data-exhibitor-chorus', ['name' => '合成合唱部のコーラス', 'kind' => 'ステージ']);
$make('data-exhibitor-dance', ['name' => '合成ダンス部のダンス', 'kind' => 'ステージ'], false);
$make('data-exhibitor-gone', ['name' => '合成の取りやめ', 'kind' => '屋内']);
$takeBack('data-exhibitor-gone');
[$status] = $vwp('/api/pages/data-exhibitor-gone/delete', []);
check($status === 200, 'an exhibitor is published, taken back and deleted');
[$status, $body] = $vwp('/api/pages/data-timetable-bad/load', ['initialSource' => $entry(['name' => '合成の誤り', 'event' => 'Chorus']), 'create' => true]);
check($status === 422 && $body['code'] === 'E_DATA_VALUE' && $body['field'] === 'event', 'a ref that is no name is refused on saving, naming the field');
// Nothing of the timetable published yet: a table in groups says so, with no links and no table.
$putPage('empty', 'empty.html', "<Section>\n  <Collection type=\"timetable\" group=\"day\" view=\"table\" switch=\"tabs\" />\n</Section>\n");
check(str_contains($vwr('empty.html'), "  <section class=\"wge-section\">\n    <div class=\"wge-collection\">\n      <p class=\"wge-collection-empty\">準備中です。</p>\n    </div>\n  </section>") && !str_contains($vwr('empty.html'), '<nav') && !str_contains($vwr('empty.html'), '<table'), 'a table with none published says it is being prepared, with no links to groups: ' . $listIn($vwr('empty.html')));
$make('data-timetable-day1-1030', ['name' => '合成のコーラス <b>', 'day' => '10月17日（土）', 'time' => '10:30 〜 11:00', 'event' => 'chorus', 'place' => "中庭\n雨天は体育館", 'site' => 'https://example.com/a?b=1&c=2', 'order' => 2]);
$make('data-timetable-day1-0930', ['name' => '合成のダンス', 'day' => '10月17日（土）', 'time' => '09:30 〜 10:00', 'event' => 'dance']);
$make('data-timetable-day2-rest', ['name' => '合成の休憩', 'day' => '10月18日（日）', 'time' => '12:00']);
$make('data-timetable-day2-nope', ['name' => '合成の未登録', 'day' => '10月18日（日）', 'time' => '13:00', 'event' => 'nope']);
$make('data-timetable-later', ['name' => '合成の取りやめた企画', 'event' => 'gone']);

$putPage('timetable', 'timetable.html', "<Section>\n  <Collection type=\"timetable\" group=\"day\" view=\"table\" switch=\"tabs\" />\n</Section>\n");
$putPage('exhibitors', 'exhibitors.html', "<Section>\n  <Collection type=\"exhibitor\" group=\"kind\" switch=\"filter\" />\n  <Collection type=\"timetable\" view=\"table\" />\n  <Collection type=\"exhibitor\" view=\"table\" />\n  <Collection type=\"exhibitor\" group=\"kind\" />\n  <Collection type=\"exhibitor\" group=\"kind\" view=\"cards\" switch=\"links\" />\n  <Collection type=\"timetable\" view=\"table\" switch=\"tabs\" />\n</Section>\n");
$putPage('cards', 'cards.html', "<Section>\n  <Collection type=\"timetable\" />\n</Section>\n");
$putPage('en-table', 'en/table.html', "<Section>\n  <Collection type=\"timetable\" view=\"table\" />\n</Section>\n");
$vwp('/api/pages/20261130-tttt/load', ['initialSource' => "<Section>\n  <Collection type=\"timetable\" view=\"table\" />\n</Section>\n", 'meta' => ['title' => '表の記事', 'date' => '2026-11-30']]);
$vwp('/api/pages/20261130-tttt/publish', ['revision' => 0]);

$table = <<<'HTML'
    <div class="wge-collection">
      <nav class="wge-collection-jump wge-collection-tabs" aria-label="タイムテーブルの日">
        <a href="#timetable--1">10月17日（土）（2）</a>
        <a href="#timetable--2">10月18日（日）（2）</a>
        <a href="#timetable--3">未分類（1）</a>
      </nav>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="timetable--1">10月17日（土）</h2>
        <div class="wge-table-scroll">
          <table class="wge-table wge-data-table">
            <thead><tr><th scope="col">時間</th><th scope="col">企画名</th><th scope="col">出展</th><th scope="col">場所</th><th scope="col">サイト</th><th scope="col">並び順</th></tr></thead>
            <tbody>
              <tr class="wge-data-row" id="day1-0930"><td>09:30 〜 10:00</td><td>合成のダンス</td><td></td><td></td><td></td><td></td></tr>
              <tr class="wge-data-row" id="day1-1030"><td>10:30 〜 11:00</td><td><a href="exhibitors.html#chorus">合成のコーラス &lt;b&gt;</a></td><td><a href="exhibitors.html#chorus">合成合唱部のコーラス</a></td><td>中庭<br>雨天は体育館</td><td><a href="https://example.com/a?b=1&amp;c=2">https://example.com/a?b=1&amp;c=2</a></td><td>2</td></tr>
            </tbody>
          </table>
        </div>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="timetable--2">10月18日（日）</h2>
        <div class="wge-table-scroll">
          <table class="wge-table wge-data-table">
            <thead><tr><th scope="col">時間</th><th scope="col">企画名</th><th scope="col">出展</th><th scope="col">場所</th><th scope="col">サイト</th><th scope="col">並び順</th></tr></thead>
            <tbody>
              <tr class="wge-data-row" id="day2-rest"><td>12:00</td><td>合成の休憩</td><td></td><td></td><td></td><td></td></tr>
              <tr class="wge-data-row" id="day2-nope"><td>13:00</td><td>合成の未登録</td><td></td><td></td><td></td><td></td></tr>
            </tbody>
          </table>
        </div>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="timetable--3">未分類</h2>
        <div class="wge-table-scroll">
          <table class="wge-table wge-data-table">
            <thead><tr><th scope="col">時間</th><th scope="col">企画名</th><th scope="col">出展</th><th scope="col">場所</th><th scope="col">サイト</th><th scope="col">並び順</th></tr></thead>
            <tbody>
              <tr class="wge-data-row" id="later"><td></td><td>合成の取りやめた企画</td><td></td><td></td><td></td><td></td></tr>
            </tbody>
          </table>
        </div>
      </section>
    </div>
HTML;
$tt = $vwr('timetable.html');
check(str_contains($tt, "\n" . $table . "\n"), 'a table in groups, marked for tabs: a link to a published exhibitor, text alone for a draft, no ref, a name not there and a deleted one; a ref alone is the title it points to; every value escaped, lines broken, the address a link, 未分類 last and 10月19日 left out: ' . $listIn($tt));
$ex = $vwr('exhibitors.html');
check(str_contains($listIn($ex, 0), '<nav class="wge-collection-jump wge-collection-filter" aria-label="出展の区分">'), 'switch="filter" marks the groups\' links for the filter');
check(str_contains($listIn($ex, 1), '<td><a href="#chorus">合成のコーラス &lt;b&gt;</a></td><td><a href="#chorus">合成合唱部のコーラス</a></td>') && !str_contains($listIn($ex, 1), '<nav') && str_contains($listIn($ex, 1), "\n      <div class=\"wge-table-scroll\">\n        <table class=\"wge-table wge-data-table\">"), 'on the page the exhibitors are listed on, a link is the anchor alone; a table without groups is one table: ' . $listIn($ex, 1));
check($listIn($ex, 2) === '<div class="wge-collection"></div>', 'view="table" for a type without a table leaves the list empty');
check($listIn($ex, 3) !== '' && $listIn($ex, 3) === $listIn($ex, 4) && str_contains($listIn($ex, 3), '<nav class="wge-collection-jump" aria-label="出展の区分">'), 'view="cards" and switch="links" written out are as when left out, to the byte');
check($listIn($ex, 5) === $listIn($ex, 1), 'switch does nothing without groups');
check(!str_contains($tt . $ex, ' view="') && !str_contains($tt . $ex, ' switch="'), 'the new attributes are not written to the page');
check(str_contains($listIn($ex, 3), '<li class="wge-card" id="chorus">') && !str_contains($ex, 'id="dance"') && !str_contains($ex, 'id="gone"'), 'the exhibitors listed are the published ones');
$cards = $vwr('cards.html');
check(str_contains($cards, '<h2 class="wge-card-title"><a href="exhibitors.html#chorus">合成のコーラス &lt;b&gt;</a></h2>') && str_contains($cards, '<div><dt>出展</dt><dd><a href="exhibitors.html#chorus">合成合唱部のコーラス</a></dd></div>'), 'a card\'s title is a link through links, and a ref in its meta the title it points to, linked: ' . $listIn($cards));
check(str_contains($cards, "<h2 class=\"wge-card-title\">合成のダンス</h2>\n            <dl class=\"wge-card-meta\">\n              <div><dt>時間</dt><dd>09:30 〜 10:00</dd></div>\n            </dl>"), 'a ref to a draft is no link, and no heading in the meta without its value');
check(str_contains($vwr('en/table.html'), '<td><a href="../exhibitors.html#chorus">合成のコーラス &lt;b&gt;</a></td><td><a href="../exhibitors.html#chorus">'), 'one folder down, a link goes up to the page');
check(str_contains($vwr('blog/20261130-tttt/index.html'), '<td><a href="../../exhibitors.html#chorus">合成のコーラス &lt;b&gt;</a></td>'), 'in a post of the blog, two folders up');

// The thing pointed to published: every page that points to it is written again, now with a link.
$vwp('/api/pages/data-exhibitor-dance/publish', ['revision' => 0]);
check(str_contains($vwr('timetable.html'), '<tr class="wge-data-row" id="day1-0930"><td>09:30 〜 10:00</td><td><a href="exhibitors.html#dance">合成のダンス</a></td><td><a href="exhibitors.html#dance">合成ダンス部のダンス</a></td>') && str_contains($vwr('en/table.html'), 'href="../exhibitors.html#dance"') && str_contains($vwr('exhibitors.html'), 'id="dance"'), 'publishing the exhibitor writes the timetable again, linked to it');
// Taken back: the link and the title go, the timetable's own name stays.
$takeBack('data-exhibitor-chorus');
$tt = $vwr('timetable.html');
check(str_contains($tt, '<tr class="wge-data-row" id="day1-1030"><td>10:30 〜 11:00</td><td>合成のコーラス &lt;b&gt;</td><td></td>') && !str_contains($tt, '#chorus') && !str_contains($vwr('cards.html'), '#chorus'), 'taking the exhibitor back leaves the timetable\'s name as text, and the ref empty');
$before = $vwr('timetable.html');
unlink($vwDir . '/timetable.html');
$vw->rebuildSite();
check($vwr('timetable.html') === $before, 'a rebuild writes the table as publishing did');

// Without a page for the exhibitors: no link to make, the names and titles stay as text.
$noPage = $viewDecl;
unset($noPage['types'][1]['page']);
$vw = $vwApi($noPage);
$vw->rebuildSite();
check(!str_contains($vwr('timetable.html'), '.html#') && !str_contains($vwr('exhibitors.html') . $vwr('cards.html'), '#dance"') && str_contains($vwr('timetable.html'), '<td>合成のダンス</td><td>合成ダンス部のダンス</td>') && str_contains($vwr('exhibitors.html'), '<td>合成のダンス</td><td>合成ダンス部のダンス</td>'), 'without the page of the type pointed to, no link is written: ' . $listIn($vwr('timetable.html')));
$vw = null;
removeTree($vwDir);

// ------------------------------------------------------- part 15: logos (data.md §9.5)

// The declaration: a type's logo is its picture (an image field) and where it goes (a url field, if any).
$sponsorType = ['id' => 'sponsor', 'label' => '協賛', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true],
    ['name' => 'tier', 'label' => '区分', 'type' => 'choice', 'values' => ['大', '中', '小', '協力']],
    ['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image'],
    ['name' => 'site', 'label' => 'サイト', 'type' => 'url'],
    ['name' => 'note', 'label' => '備考', 'type' => 'text'],
], 'sort' => ['tier'], 'logo' => ['image' => 'logo', 'url' => 'site']];
$withLogo = static fn (mixed $logo): array => ['version' => 1, 'types' => [array_merge($sponsorType, ['logo' => $logo])]];
$badLogos = [
    'a logo that is a name' => [$withLogo('logo'), 'types[0].logo'],
    'a logo as a list' => [$withLogo(['logo']), 'types[0].logo'],
    'a logo that is null' => [$withLogo(null), 'types[0].logo'],
    'a logo without its picture' => [$withLogo(['url' => 'site']), 'types[0].logo.image'],
    'a picture that is text' => [$withLogo(['image' => 'name']), 'types[0].logo.image'],
    'a picture not there' => [$withLogo(['image' => 'nope']), 'types[0].logo.image'],
    'a picture as a list' => [$withLogo(['image' => ['logo']]), 'types[0].logo.image'],
    'where it goes that is text' => [$withLogo(['image' => 'logo', 'url' => 'note']), 'types[0].logo.url'],
    'where it goes as a number' => [$withLogo(['image' => 'logo', 'url' => 1]), 'types[0].logo.url'],
    'an unknown name in a logo' => [$withLogo(['image' => 'logo', 'alt' => 'name']), 'types[0].logo.alt'],
];
foreach ($badLogos as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json §9.5: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json §9.5: {$what} is refused at {$key}, not {$e->key}");
    }
}
check(Data::fromDeclaration($withLogo(['image' => 'logo']))->has('sponsor'), 'types.json §9.5: a logo without where it goes');

// A site with the sponsors, and a type without a logo.
$lgDecl = ['version' => 1, 'types' => [$sponsorType, ['id' => 'news', 'label' => 'お知らせ', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '題名', 'type' => 'text']]]]];
$lgDir = sys_get_temp_dir() . '/wge-test-logos-' . bin2hex(random_bytes(4));
mkdir($lgDir);
$lgClock = 4_000_000;
$lg = new Api(TestDb::open('sqlite::memory:'), $lgDir, $format, $renderer, static function () use (&$lgClock): int {
    return $lgClock += 1000;
}, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($lgDecl));
$lgp = static fn (string $path, array $body): array => $lg->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lgr = static fn (string $path): string => (string) @file_get_contents($lgDir . '/' . $path);
$lgMake = static function (string $id, array $fields, bool $publish = true) use ($lgp, $entry): void {
    $lgp("/api/pages/{$id}/load", ['initialSource' => $entry($fields), 'create' => true]);
    if ($publish) {
        $lgp("/api/pages/{$id}/publish", ['revision' => 0]);
    }
};
$lgPage = static function (string $id, string $path, string $source) use ($lgp): void {
    $lgp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $lgp("/api/pages/{$id}/publish", ['revision' => 0]);
};
[, $body] = $lg->handle('GET', '/api/ping', '', []);
check(!array_key_exists('logo', $body['types'][0] ?? []) && ($body['types'][0]['id'] ?? null) === 'sponsor', 'ping gives the editor no logo');

$lgMake('data-sponsor-sample-a', ['name' => '合成株式会社', 'tier' => '中', 'logo' => '../media/0123456789abcdef.png', 'site' => 'https://example.com/a?b=1&c=2']);
$lgMake('data-sponsor-sample-b', ['name' => '合成商店 <b>', 'tier' => '小', 'logo' => '../media/1111111111111111.jpg']);
$lgMake('data-sponsor-sample-c', ['name' => '合成の会', 'tier' => '協力', 'site' => '/about.html']);
$lgMake('data-sponsor-sample-d', ['name' => '合成の個人']);
$lgMake('data-sponsor-sample-e', ['name' => '合成の大会社', 'tier' => '大', 'logo' => '../media/2222222222222222.webp', 'site' => 'https://example.com/e'], false);
$lgPage('sponsors', 'sponsors.html', "<Section>\n  <Collection type=\"sponsor\" group=\"tier\" view=\"logos\" switch=\"filter\" />\n</Section>\n");
$lgPage('all', 'all.html', "<Section>\n  <Collection type=\"sponsor\" view=\"logos\" />\n  <Collection type=\"news\" view=\"logos\" />\n</Section>\n");
$lgPage('en-sponsors', 'en/sponsors.html', "<Section>\n  <Collection type=\"sponsor\" group=\"tier\" view=\"logos\" />\n</Section>\n");

$logos = <<<'HTML'
    <div class="wge-collection">
      <nav class="wge-collection-jump wge-collection-filter" aria-label="協賛の区分">
        <a href="#sponsor--1">中（1）</a>
        <a href="#sponsor--2">小（1）</a>
        <a href="#sponsor--3">協力（1）</a>
        <a href="#sponsor--4">未分類（1）</a>
      </nav>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="sponsor--1">中</h2>
        <ul class="wge-logos wge-logos-md">
          <li class="wge-logo" id="sample-a"><a class="wge-logo-link" href="https://example.com/a?b=1&amp;c=2"><img class="wge-logo-image" src="media/0123456789abcdef.png" alt="合成株式会社" loading="lazy" decoding="async"></a><p class="wge-logo-name">合成株式会社</p></li>
        </ul>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="sponsor--2">小</h2>
        <ul class="wge-logos wge-logos-sm">
          <li class="wge-logo" id="sample-b"><span class="wge-logo-link"><img class="wge-logo-image" src="media/1111111111111111.jpg" alt="" loading="lazy" decoding="async"></span><p class="wge-logo-name">合成商店 &lt;b&gt;</p></li>
        </ul>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="sponsor--3">協力</h2>
        <ul class="wge-logos wge-logos-sm">
          <li class="wge-logo" id="sample-c"><a class="wge-logo-link" href="about.html">合成の会</a></li>
        </ul>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="sponsor--4">未分類</h2>
        <ul class="wge-logos wge-logos-md">
          <li class="wge-logo" id="sample-d"><span class="wge-logo-link">合成の個人</span></li>
        </ul>
      </section>
    </div>
HTML;
$sp = $lgr('sponsors.html');
check(str_contains($sp, "\n" . $logos . "\n"), 'logos in groups: sized by where the group\'s value is declared (中 md though 大 has none published, 小 and 協力 sm, 未分類 md); a picture named by its title when it links, in a <span> with no alt without an address, the name alone in the frame without a picture; every value escaped: ' . $sp);
check(!str_contains($sp, ' view="') && !str_contains($sp, 'sample-e'), 'the attribute is not written, and a draft is not listed');
// The name is read once (data.md §9.5): a logo that links is named by its picture, which is the
// link's name; one that does not is named by the line under it only, its picture saying nothing.
preg_match_all('#<li class="wge-logo" id="([a-z0-9-]+)"><(a|span) class="wge-logo-link"[^>]*>(?:<img [^>]*alt="([^"]*)"[^>]*>)?#', $sp, $lgAlts, PREG_SET_ORDER);
$lgAlt = array_combine(array_column($lgAlts, 1), array_map(static fn (array $m): string => $m[2] . ':' . ($m[3] ?? '-'), $lgAlts));
check($lgAlt === ['sample-a' => 'a:合成株式会社', 'sample-b' => 'span:', 'sample-c' => 'a:-', 'sample-d' => 'span:-'], 'a picture in a link is named, one in a <span> has alt="", a frame without a picture has none: ' . json_encode($lgAlt, JSON_UNESCAPED_UNICODE));
$all = $lgr('all.html');
check(str_contains($all, "<div class=\"wge-collection\">\n      <ul class=\"wge-logos wge-logos-md\">\n        <li class=\"wge-logo\" id=\"sample-a\">") && substr_count($all, '<li class="wge-logo"') === 4 && !str_contains($all, '<nav'), 'logos without groups are one grid of md');
check(str_contains($all, "  <div class=\"wge-collection\"></div>\n  </section>"), 'view="logos" for a type without a logo leaves the list empty');
$en = $lgr('en/sponsors.html');
check(str_contains($en, 'src="../media/0123456789abcdef.png"') && str_contains($en, '<a class="wge-logo-link" href="../about.html">合成の会</a>') && str_contains($en, 'href="https://example.com/a?b=1&amp;c=2"'), 'one folder down, the pictures and the site\'s own addresses are relative to it; another site\'s as it is');
// The first group published: it comes first and large; the second stays md.
$lgp('/api/pages/data-sponsor-sample-e/publish', ['revision' => 0]);
$sp = $lgr('sponsors.html');
check(str_contains($sp, "<a href=\"#sponsor--1\">大（1）</a>\n        <a href=\"#sponsor--2\">中（1）</a>") && str_contains($sp, "id=\"sponsor--1\">大</h2>\n        <ul class=\"wge-logos wge-logos-lg\">") && str_contains($sp, "id=\"sponsor--2\">中</h2>\n        <ul class=\"wge-logos wge-logos-md\">"), 'publishing one of the first group writes it first, large, and the second stays md');
$before = $lgr('sponsors.html');
unlink($lgDir . '/sponsors.html');
$lg->rebuildSite();
check($lgr('sponsors.html') === $before, 'a rebuild writes the logos as publishing did');
$lg = null;
removeTree($lgDir);

// ------------------------------------------------------- part 16: pages in two languages (i18n.md §1–§5)

// The setting (§1): two of ja and en, each once, the main one first.
foreach (['ja,en' => ['ja', 'en'], 'en,ja' => ['en', 'ja'], ' ja , en ' => ['ja', 'en']] as $setting => $want) {
    check(Site::parseLangs($setting) === $want, 'WGE_SITE_LANGS ' . json_encode($setting) . ' is read as ' . json_encode($want));
}
foreach (['', 'ja', 'en', 'ja,ja', 'ja,fr', 'JA,en', 'ja,en,', 'ja;en', 'ja,en,ja', 'ja-JP,en'] as $setting) {
    check(Site::parseLangs($setting) === null, 'WGE_SITE_LANGS ' . json_encode($setting) . ' is refused');
}

$lnTables = static fn (PDO $db): array => $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$lnPage = "<Section>\n  <Heading level=\"1\">合成の出展</Heading>\n  <LangSwitch />\n  <Text><Link href=\"/\">トップ</Link></Text>\n</Section>\n";

// Without the setting nothing of this shows (§1): no table, nothing more in the answers, part-…-en is
// no part, and lang and of given to load are left alone as before.
$plainDir = sys_get_temp_dir() . '/wge-test-onelang-' . bin2hex(random_bytes(4));
mkdir($plainDir);
$plainDb = TestDb::open('sqlite::memory:');
$tablesBefore = $lnTables($plainDb);
$plain = new Api($plainDb, $plainDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$plp = static fn (string $path, array $body) => $plain->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
[, $body] = $plain->handle('GET', '/api/ping', '', []);
check(!array_key_exists('langs', $body), 'without languages, ping says none');
[$status, $body] = $plp('/api/pages/exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
check($status === 200 && $body['meta'] === ['title' => '出展', 'date' => '', 'description' => '', 'path' => 'exhibitors.html', 'livePath' => null], 'without languages, the meta is as before');
[$status, $body] = $plp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh']]);
check($status === 200 && $body['meta'] === ['title' => 'Exhibitors', 'date' => '', 'description' => '', 'path' => 'en/exhibitors.html', 'livePath' => null], 'without languages, lang and of in load are left alone, as any key the server does not know');
[$status] = $plp('/api/pages/part-header-en/load', ['initialSource' => '']);
check($status === 404, 'without languages, part-header-en is no part');
[, $body] = $plain->handle('GET', '/api/pages', '', []);
check(array_map(static fn (array $p): array => array_keys($p), $body['pages']) === array_fill(0, 2, ['id', 'title', 'date', 'description', 'published', 'savedAt', 'path', 'livePath']) && array_column($body['parts'], 'id') === ['part-header', 'part-footer'] && !array_key_exists('lang', $body['parts'][0]), 'without languages, the list is as before');
$plp('/api/pages/en-exh/publish', ['revision' => 0]);
$plainEn = (string) file_get_contents($plainDir . '/en/exhibitors.html');
check(str_contains($plainEn, '<html lang="ja">') && !str_contains($plainEn, 'hreflang') && str_contains($plainEn, '<div class="wge-lang-switch"></div>'), 'without languages, a page is in Japanese with an empty language switch');
check($lnTables($plainDb) === $tablesBefore && !in_array('page_lang', $lnTables($plainDb), true), 'without languages, the database has no new table');
$plain = null;
removeTree($plainDir);

// A site in Japanese and English, with its URL.
$lnDir = sys_get_temp_dir() . '/wge-test-langs-' . bin2hex(random_bytes(4));
mkdir($lnDir);
$lnDb = TestDb::open('sqlite::memory:');
$ln = new Api($lnDb, $lnDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema, ['ja', 'en']));
// Each Api below is $ln, in its folder $lnDir; these follow them.
$lnp = static function (string $path, array $body) use (&$ln, $json): array {
    return $ln->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};
$lnr = static function (string $path) use (&$lnDir): string {
    return (string) @file_get_contents($lnDir . '/' . $path);
};
$lnList = static function () use (&$ln): array {
    [, $body] = $ln->handle('GET', '/api/pages', '', []);
    return array_column($body['pages'], null, 'id');
};
$lnLive = static function (string $id) use (&$ln): int {
    [, $body] = $ln->handle('GET', "/api/pages/{$id}/versions", '', []);
    return array_values(array_filter($body['versions'], static fn (array $v) => $v['live'] ?? false))[0]['id'];
};
[, $body] = $ln->handle('GET', '/api/ping', '', []);
check(($body['langs'] ?? null) === ['ja', 'en'], 'ping gives the site\'s languages, the main one first');
check(in_array('page_lang', $lnTables($lnDb), true) && array_column($lnDb->query('PRAGMA table_info(page_lang)')->fetchAll(PDO::FETCH_ASSOC), 'name') === ['id', 'lang', 'of', 'based_on'], 'with languages, the table page_lang is made (id, lang, of, based_on)');

[$status, $body] = $lnp('/api/pages/top/load', ['initialSource' => $lnPage, 'meta' => ['title' => '合成の祭', 'path' => 'index.html']]);
check($status === 200 && $body['meta']['lang'] === 'ja' && !array_key_exists('of', $body['meta']), 'a page in the main language says its language, and has no original');
$lnp('/api/pages/exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$lnp('/api/pages/deep/load', ['initialSource' => $lnPage, 'meta' => ['title' => '深い', 'path' => 'a/b/c/deep.html']]);

// Making a translation (§2, §2.1).
$enMeta = ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh'];
foreach ([
    'a language the site does not have' => [['lang' => 'fr'], 422, 'invalid', 'lang'],
    'the main language' => [['lang' => 'ja'], 422, 'invalid', 'lang'],
    'a language that is not a string' => [['lang' => ['en']], 422, 'invalid', 'lang'],
    'no original' => [['of' => null], 422, 'invalid', 'of'],
    'an original that is not there' => [['of' => 'nope'], 422, 'invalid', 'of'],
    'the header as the original' => [['of' => 'part-header'], 422, 'invalid', 'of'],
    'an original of a bad id' => [['of' => 'Exh'], 422, 'invalid', 'of'],
    'a path taken by another page' => [['path' => 'exhibitors.html'], 409, 'path-taken', null],
    'a path that is not one' => [['path' => 'en/'], 422, 'invalid-path', null],
    'a bad title, checked first' => [['title' => '', 'lang' => 'fr'], 422, 'invalid-title', null],
] as $what => [$change, $wantStatus, $wantReason, $wantField]) {
    [$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => array_merge($enMeta, $change)]);
    check($status === $wantStatus && $body['reason'] === $wantReason && ($body['field'] ?? null) === $wantField, "a translation with {$what} is refused: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
$noPath = $enMeta;
unset($noPath['path']);
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => $noPath]);
check($status === 422 && $body['reason'] === 'invalid-path', 'a translation needs a path');
$noLang = $enMeta;
unset($noLang['lang']);
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => $noLang]);
check($status === 422 && ($body['field'] ?? null) === 'lang', 'an original alone is not a translation');
[$status, $body] = $lnp('/api/pages/top/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'exh']]);
check($status === 409 && $body['reason'] === 'exists', 'a page that has its title already is not made a translation');
[, $body] = $ln->handle('GET', '/api/pages', '', []);
check(array_column($body['pages'], 'id') === ['top', 'deep', 'exh'], 'refused translations make no page');
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => $enMeta]);
check($status === 200 && $body['meta'] === ['title' => 'Exhibitors', 'date' => '', 'description' => '', 'path' => 'en/exhibitors.html', 'livePath' => null, 'lang' => 'en', 'of' => 'exh', 'stale' => false], 'a translation is made, with its language and original: ' . json_encode($body['meta'] ?? null, JSON_UNESCAPED_UNICODE));
check($lnDb->query("SELECT id, lang, \"of\", based_on FROM page_lang")->fetchAll(PDO::FETCH_ASSOC) === [['id' => 'en-exh', 'lang' => 'en', 'of' => 'exh', 'based_on' => null]], 'page_lang has its row, not yet based on a version');
[$status, $body] = $lnp('/api/pages/en-exh-2/load', ['initialSource' => $lnPage, 'meta' => array_merge($enMeta, ['path' => 'en/exhibitors-2.html'])]);
check($status === 409 && $body['reason'] === 'exists', 'a second translation in the same language is refused');
[$status, $body] = $lnp('/api/pages/en-en/load', ['initialSource' => $lnPage, 'meta' => array_merge($enMeta, ['path' => 'en/en.html', 'of' => 'en-exh'])]);
check($status === 422 && $body['field'] === 'of', 'a translation is no original');
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => '']);
check($status === 200 && $body['meta']['of'] === 'exh' && $body['draft']['source'] === $lnPage, 'a translation opens as it is');
[$status, $body] = $lnp('/api/pages/en-exh/meta', ['title' => 'Exhibitors!', 'path' => 'en/exhibitors.html', 'lang' => 'ja', 'of' => 'top']);
check($status === 200 && $body['meta']['lang'] === 'en' && $body['meta']['of'] === 'exh' && $body['meta']['title'] === 'Exhibitors!', 'meta changes the title, never the language nor the original');
$list = $lnList();
check(array_keys($list) === ['top', 'deep', 'en-exh', 'exh'] && $list['top']['lang'] === 'ja' && !array_key_exists('of', $list['top']) && $list['en-exh']['lang'] === 'en' && $list['en-exh']['of'] === 'exh' && $list['en-exh']['stale'] === false, 'the list says each page\'s language, and a translation\'s original, in the order of the paths');
[$status, $body] = $lnp('/api/pages/en-deep/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Deep', 'path' => 'en/a/b/c/deep.html', 'lang' => 'en', 'of' => 'deep']]);
check($status === 422 && $body['reason'] === 'invalid-path', 'a translation of a page three folders down cannot be put under en/ (four folders)');

// Publishing (§3, §4): the original alone has no links to other languages, and its switch is empty.
$lnp('/api/pages/exh/publish', ['revision' => 0]);
$ja = $lnr('exhibitors.html');
check(str_contains($ja, '<html lang="ja">') && !str_contains($ja, 'hreflang') && str_contains($ja, '<div class="wge-lang-switch"></div>'), 'an original whose translation is not published: no other language');
// A draft of the translation is not on the site, so not in the switch either.
[$status] = $lnp('/api/pages/en-exh/publish', ['revision' => 0]);
$en = $lnr('en/exhibitors.html');
$ja = $lnr('exhibitors.html');
check($status === 200 && str_contains($en, '<html lang="en">') && str_contains($en, '<title>Exhibitors! – 合成の祭</title>'), 'a translation is written in its own language (the site has no English name: its name)');
$alternates = "<link rel=\"canonical\" href=\"https://fest.example/en/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"ja\" href=\"https://fest.example/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"en\" href=\"https://fest.example/en/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"x-default\" href=\"https://fest.example/exhibitors.html\">\n";
check(str_contains($en, $alternates), 'the translation links to both pages of the pair, the original also as the one for any other language');
check(str_contains($ja, "<link rel=\"canonical\" href=\"https://fest.example/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"ja\" href=\"https://fest.example/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"en\" href=\"https://fest.example/en/exhibitors.html\">\n<link rel=\"alternate\" hreflang=\"x-default\" href=\"https://fest.example/exhibitors.html\">\n"), 'publishing the translation writes the original again, with the same links');
check(str_contains($en, "    <div class=\"wge-lang-switch\">\n      <a class=\"wge-lang-link\" href=\"../exhibitors.html\" hreflang=\"ja\" lang=\"ja\">日本語</a>\n      <span class=\"wge-lang-current\" lang=\"en\">English</span>\n    </div>"), 'the translation\'s switch links to the original, one folder up, and names its own language: ' . $en);
check(str_contains($ja, "    <div class=\"wge-lang-switch\">\n      <span class=\"wge-lang-current\" lang=\"ja\">日本語</span>\n      <a class=\"wge-lang-link\" href=\"en/exhibitors.html\" hreflang=\"en\" lang=\"en\">English</a>\n    </div>"), 'the original\'s switch links to the translation');
check(str_contains($en, 'href="../">トップ</a>'), 'a translation\'s addresses from the root are relative to it, as any page\'s');
check(str_contains($lnr('sitemap.xml'), '<loc>https://fest.example/en/exhibitors.html</loc>'), 'the translation is in the sitemap');
check($lnDb->query("SELECT based_on FROM page_lang WHERE id = 'en-exh'")->fetchColumn() === $lnLive('exh'), 'publishing a translation keeps the original\'s published version it follows');

// The mark of a translation behind its original (§2): the original publishes a newer version.
check($lnList()['en-exh']['stale'] === false, 'a translation just published is not behind');
[, $body] = $lnp('/api/pages/exh/draft', ['source' => str_replace('合成の出展', '合成の出展（新）', $lnPage), 'baseRevision' => 0]);
check($lnList()['en-exh']['stale'] === false, 'a new draft of the original is not a new version on the site');
$lnp('/api/pages/exh/publish', ['revision' => 1]);
check($lnList()['en-exh']['stale'] === true, 'once the original publishes a new version, its translation is marked');
[, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => '']);
check($body['meta']['stale'] === true, 'and the translation\'s meta says so');
check(!str_contains($lnr('en/exhibitors.html'), 'stale') && !str_contains($lnr('en/exhibitors.html'), '新しく'), 'the mark is not on the public page');
$lnp('/api/pages/en-exh/publish', ['revision' => 0]);
check($lnList()['en-exh']['stale'] === false, 'publishing the translation again takes the mark off');
$lnp('/api/pages/exh/undo-publish', ['versionId' => $lnLive('exh')]);
check($lnList()['en-exh']['stale'] === false, 'the original back to an older version is not newer');
$lnp('/api/pages/exh/publish', ['revision' => 1]);

// The top page and its translation: the switch at depth 0 and 1.
$lnp('/api/pages/top/publish', ['revision' => 0]);
[$status] = $lnp('/api/pages/en-top/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Synthetic fest', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']]);
$lnp('/api/pages/en-top/publish', ['revision' => 0]);
check(str_contains($lnr('index.html'), '<a class="wge-lang-link" href="en/" hreflang="en" lang="en">English</a>') && str_contains($lnr('en/index.html'), '<a class="wge-lang-link" href="../" hreflang="ja" lang="ja">日本語</a>'), 'the top pages link to each other\'s folders');
check(str_contains($lnr('en/index.html'), '<link rel="alternate" hreflang="ja" href="https://fest.example/">') && str_contains($lnr('en/index.html'), '<link rel="alternate" hreflang="en" href="https://fest.example/en/">'), 'their addresses leave off index.html');

// The header and footer (§5): the main language's, until a language has its own.
$header = "<Section padding=\"sm\">\n  <Stack direction=\"horizontal\" justify=\"between\">\n    <Text><Link href=\"/\">合成の祭</Link></Text>\n    <LangSwitch />\n  </Stack>\n</Section>\n";
$lnp('/api/pages/part-header/load', ['initialSource' => $header]);
$lnp('/api/pages/part-header/publish', ['revision' => 0]);
$en = $lnr('en/exhibitors.html');
// The main language's header says its language on the English page (rendering.md §7.22).
check(str_contains($en, "<header class=\"wge-site-header\" lang=\"ja\">") && str_contains($en, '<a href="../">合成の祭</a>') && str_contains($en, "      <div class=\"wge-lang-switch\">\n        <a class=\"wge-lang-link\" href=\"../exhibitors.html\" hreflang=\"ja\" lang=\"ja\">日本語</a>\n        <span class=\"wge-lang-current\" lang=\"en\">English</span>\n      </div>"), 'a translation without a header of its language gets the main one, its switch filled for the page');
check(str_contains($lnr('exhibitors.html'), "        <a class=\"wge-lang-link\" href=\"en/exhibitors.html\" hreflang=\"en\" lang=\"en\">English</a>"), 'the same header in the original links the other way');
[, $body] = $ln->handle('GET', '/api/pages', '', []);
check(array_map(static fn (array $p): array => [$p['id'], $p['lang'], $p['loaded']], $body['parts']) === [['part-header', 'ja', true], ['part-footer', 'ja', false], ['part-header-en', 'en', false], ['part-footer-en', 'en', false]], 'the list of parts has each language\'s, with their languages');
// part-menu-en is a part people make (nocode-plugins.md §2.6), never an empty one; the header's names are kept.
check(($lnp('/api/pages/part-menu-en/load', ['initialSource' => ''])[1]['reason'] ?? null) === 'part-empty', 'part-menu-en is a part people make, never an empty one');
foreach (['part-header-ja', 'part-header-fr'] as $id) {
    [$status] = $lnp("/api/pages/{$id}/load", ['initialSource' => '']);
    check($status === 404, "{$id} is no part");
}
$enHeader = "<Section padding=\"sm\">\n  <Text><Link href=\"/en/\">Synthetic fest</Link></Text>\n</Section>\n";
[$status, $body] = $lnp('/api/pages/part-header-en/load', ['initialSource' => $enHeader]);
check($status === 200 && $body['meta'] === null, 'the English header is loaded as a part, without meta');
[$status, $body] = $lnp('/api/pages/part-header-en/meta', ['title' => 't']);
[$status2, $body2] = $lnp('/api/pages/part-header-en/delete', []);
check($status === 409 && $body['reason'] === 'part' && $status2 === 409 && $body2['reason'] === 'part', 'a language\'s part takes no title and is not deleted');
check(!str_contains($lnr('en/exhibitors.html'), 'Synthetic fest'), 'its draft is on no page');
$lnp('/api/pages/part-header-en/publish', ['revision' => 0]);
check(str_contains($lnr('en/exhibitors.html'), '<a href="../en/">Synthetic fest</a>') && !str_contains($lnr('en/exhibitors.html'), '合成の祭</a>') && str_contains($lnr('en/index.html'), 'Synthetic fest'), 'publishing it writes it into the English pages');
check(str_contains($lnr('exhibitors.html'), '<a href="./">合成の祭</a>') && !str_contains($lnr('exhibitors.html'), 'Synthetic fest'), 'the Japanese pages keep theirs');
check(!is_dir($lnDir . '/part-header-en') && !in_array('part-header-en', array_column($lnList(), 'id'), true), 'a language\'s part has no file and is not listed as a page');
$lnp('/api/pages/part-header-en/undo-publish', ['versionId' => $lnLive('part-header-en'), 'unpublish' => true]);
check(str_contains($lnr('en/exhibitors.html'), '<a href="../">合成の祭</a>'), 'taken back, the English pages get the main header again');
$lnp('/api/pages/part-footer-en/load', ['initialSource' => "<Text size=\"sm\">© Synthetic fest</Text>\n"]);
$lnp('/api/pages/part-footer-en/publish', ['revision' => 0]);
check(str_contains($lnr('en/exhibitors.html'), '© Synthetic fest') && !str_contains($lnr('exhibitors.html'), '© Synthetic fest') && !str_contains($lnr('exhibitors.html'), 'wge-site-footer'), 'an English footer goes into the English pages only, while Japanese has none');

// Moving and taking back a page of the pair writes the other again (§3).
$lnp('/api/pages/en-exh/meta', ['title' => 'Exhibitors!', 'path' => 'en/exhibitors-2026.html']);
check(str_contains($lnr('exhibitors.html'), 'href="en/exhibitors.html" hreflang="en"'), 'a new path of the translation is not on the site until it is published');
$lnp('/api/pages/en-exh/publish', ['revision' => 0]);
$ja = $lnr('exhibitors.html');
check(!is_file($lnDir . '/en/exhibitors.html') && str_contains($ja, '<a class="wge-lang-link" href="en/exhibitors-2026.html" hreflang="en" lang="en">English</a>') && str_contains($ja, '<link rel="alternate" hreflang="en" href="https://fest.example/en/exhibitors-2026.html">'), 'publishing the translation at its new path points the original there');
$lnp('/api/pages/en-exh/undo-publish', ['versionId' => $lnLive('en-exh'), 'unpublish' => true]);
$ja = $lnr('exhibitors.html');
check(!str_contains($ja, 'hreflang') && str_contains($ja, '<div class="wge-lang-switch"></div>'), 'taking the translation off the site takes the links to it off the original');
$lnp('/api/pages/en-exh/publish', ['revision' => 0]);
$lnp('/api/pages/exh/undo-publish', ['versionId' => $lnLive('exh'), 'unpublish' => true]);
check(!str_contains($lnr('en/exhibitors-2026.html'), 'hreflang') && str_contains($lnr('en/exhibitors-2026.html'), "<div class=\"wge-lang-switch\"></div>\n"), 'taking the original off the site takes the links to it off the translation');

// The original deleted (§2): its translation stays, still naming it.
[$status] = $lnp('/api/pages/exh/delete', []);
$list = $lnList();
check($status === 200 && !isset($list['exh']) && $list['en-exh']['of'] === 'exh' && $list['en-exh']['stale'] === false, 'deleting the original leaves the translation, naming an original no longer listed');
[$status, $body] = $lnp('/api/pages/en-exh-3/load', ['initialSource' => $lnPage, 'meta' => array_merge($enMeta, ['path' => 'en/x.html'])]);
check($status === 422 && $body['field'] === 'of', 'a deleted page is no original');
$lnp('/api/pages/exh/restore', []);
$lnp('/api/pages/exh/publish', ['revision' => 1]);
check(str_contains($lnr('en/exhibitors-2026.html'), 'hreflang="ja"') && $lnList()['en-exh']['stale'] === true, 'restored and published again, the pair is linked again, and the translation behind it');
// A deleted translation keeps its place: restoring it would make two.
$lnp('/api/pages/en-top/undo-publish', ['versionId' => $lnLive('en-top'), 'unpublish' => true]);
$lnp('/api/pages/en-top/delete', []);
check(!str_contains($lnr('index.html'), 'hreflang') && !isset($lnList()['en-top']), 'a deleted translation is off the list and the site');
[$status, $body] = $lnp('/api/pages/en-top-2/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Top', 'path' => 'en/top.html', 'lang' => 'en', 'of' => 'top']]);
check($status === 409 && $body['reason'] === 'exists', 'a deleted translation counts: another of the same original and language is refused');

// A translation published before its original ever was is behind it once the original is (based_on null).
$lnp('/api/pages/about/load', ['initialSource' => $lnPage, 'meta' => ['title' => '概要', 'path' => 'about.html']]);
$lnp('/api/pages/en-about/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'About', 'path' => 'en/about.html', 'lang' => 'en', 'of' => 'about']]);
$lnp('/api/pages/en-about/publish', ['revision' => 0]);
check($lnList()['en-about']['stale'] === false && str_contains($lnr('en/about.html'), "<div class=\"wge-lang-switch\"></div>\n"), 'a translation alone on the site: not behind, nothing to switch to');
$lnp('/api/pages/about/publish', ['revision' => 0]);
check($lnList()['en-about']['stale'] === true, 'its original published after it: behind');

// A rebuild writes the pairs as publishing did.
$before = [$lnr('exhibitors.html'), $lnr('en/exhibitors-2026.html'), $lnr('en/about.html')];
unlink($lnDir . '/exhibitors.html');
$ln->rebuildSite();
check([$lnr('exhibitors.html'), $lnr('en/exhibitors-2026.html'), $lnr('en/about.html')] === $before, 'a rebuild writes the pages of a pair as publishing did');
$ln = null;
removeTree($lnDir);

// Without the site's URL there are no absolute addresses, so no links in the head; the switch is relative.
$lnDir = sys_get_temp_dir() . '/wge-test-langs-' . bin2hex(random_bytes(4));
mkdir($lnDir);
$ln = new Api(TestDb::open('sqlite::memory:'), $lnDir, $format, $renderer, site: new Site('合成の祭', $schema, ['ja', 'en']));
$lnp('/api/pages/exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => $enMeta]);
$lnp('/api/pages/exh/publish', ['revision' => 0]);
$lnp('/api/pages/en-exh/publish', ['revision' => 0]);
check(!str_contains($lnr('en/exhibitors.html'), 'hreflang="x-default"') && !str_contains($lnr('en/exhibitors.html'), '<link rel="alternate"') && str_contains($lnr('en/exhibitors.html'), 'href="../exhibitors.html" hreflang="ja"'), 'without the site\'s URL, no links in the head, and the switch as before');
$ln = null;
removeTree($lnDir);

// English first (en,ja): the main pages are in English and the translations in Japanese.
$lnDir = sys_get_temp_dir() . '/wge-test-langs-' . bin2hex(random_bytes(4));
mkdir($lnDir);
$ln = new Api(TestDb::open('sqlite::memory:'), $lnDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('Synthetic fest', $schema, ['en', 'ja']));
$lnp('/api/pages/exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Exhibitors', 'path' => 'exhibitors.html']]);
[$status, $body] = $lnp('/api/pages/ja-exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => '出展', 'path' => 'ja/exhibitors.html', 'lang' => 'ja', 'of' => 'exh']]);
$lnp('/api/pages/exh/publish', ['revision' => 0]);
$lnp('/api/pages/ja-exh/publish', ['revision' => 0]);
check($status === 200 && str_contains($lnr('exhibitors.html'), '<html lang="en">') && str_contains($lnr('ja/exhibitors.html'), '<html lang="ja">') && str_contains($lnr('ja/exhibitors.html'), '<link rel="alternate" hreflang="x-default" href="https://fest.example/exhibitors.html">'), 'with English first, the main pages are English, and the one for any other language');
check(str_contains($lnr('exhibitors.html'), "<span class=\"wge-lang-current\" lang=\"en\">English</span>\n      <a class=\"wge-lang-link\" href=\"ja/exhibitors.html\" hreflang=\"ja\" lang=\"ja\">日本語</a>"), 'the switch follows the site\'s order of languages');
[, $body] = $ln->handle('GET', '/api/pages', '', []);
check(array_column($body['parts'], 'id') === ['part-header', 'part-footer', 'part-header-ja', 'part-footer-ja'], 'the other language\'s parts are Japanese');
$ln = null;
removeTree($lnDir);

// In a site with a blog: a post is no original, and a translation is a page, never a post.
$lnDir = sys_get_temp_dir() . '/wge-test-langs-' . bin2hex(random_bytes(4));
mkdir($lnDir);
$lnDeclared = Data::fromDeclaration(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]]);
$ln = new Api(TestDb::open('sqlite::memory:'), $lnDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema, ['ja', 'en']), data: $lnDeclared);
$lnp('/api/pages/20261130-aaaa/load', ['initialSource' => $lnPage, 'meta' => ['title' => '記事', 'date' => '2026-11-30']]);
$lnp('/api/pages/data-event-chorus/load', ['initialSource' => "{\"v\": 1, \"fields\": {\"name\": \"合成の合唱\"}}\n", 'create' => true]);
$lnp('/api/pages/exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
[$status, $body] = $lnp('/api/pages/en-post/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Post', 'path' => 'en/post.html', 'lang' => 'en', 'of' => '20261130-aaaa']]);
[$status2, $body2] = $lnp('/api/pages/en-event/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Event', 'path' => 'en/event.html', 'lang' => 'en', 'of' => 'data-event-chorus']]);
check($status === 422 && $body['field'] === 'of' && $status2 === 422 && $body2['field'] === 'of', 'neither a post nor a thing of a data type is an original');
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => ['title' => 'Exhibitors', 'lang' => 'en', 'of' => 'exh']]);
check($status === 422 && $body['reason'] === 'invalid-path', 'in a site with a blog, a translation without a path is refused, not made a post');
[$status, $body] = $lnp('/api/pages/en-exh/load', ['initialSource' => $lnPage, 'meta' => $enMeta]);
[, $list] = $ln->handle('GET', '/api/pages', '', []);
check($status === 200 && $body['meta']['kind'] === 'page' && $body['meta']['lang'] === 'en' && array_column($list['sitePages'], 'lang', 'id') === ['en-exh' => 'en', 'exh' => 'ja'] && !array_key_exists('lang', $list['pages'][0]), 'in a site with a blog, the site\'s pages say their languages; the posts do not');
$ln = null;
removeTree($lnDir);

// ------------------------------------------------------- part 17: a list's looks (data.md §9.11, rendering.md §4.1)

// A choice's notes: one line each, for values it has, in a choice only.
$noteType = static fn (array $day): array => ['version' => 1, 'types' => [['id' => 'slot', 'label' => '合成の枠', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '名前', 'type' => 'text'],
    $day,
]]]];
$dayField = ['name' => 'day', 'label' => '日', 'type' => 'choice', 'values' => ['一日目', '二日目', '1']];
$badNotes = [
    'notes on a text field' => [$noteType(['name' => 'day', 'label' => '日', 'type' => 'text', 'notes' => ['一日目' => 'x']]), 'types[0].fields[1].notes'],
    'notes as a list' => [$noteType($dayField + ['notes' => ['x']]), 'types[0].fields[1].notes'],
    'notes as a string' => [$noteType($dayField + ['notes' => 'x']), 'types[0].fields[1].notes'],
    'a note for a value not declared' => [$noteType($dayField + ['notes' => ['三日目' => 'x']]), 'types[0].fields[1].notes'],
    'an empty note' => [$noteType($dayField + ['notes' => ['一日目' => ' ']]), 'types[0].fields[1].notes.一日目'],
    'a note of two lines' => [$noteType($dayField + ['notes' => ['二日目' => "a\nb"]]), 'types[0].fields[1].notes.二日目'],
    'a note too long' => [$noteType($dayField + ['notes' => ['一日目' => str_repeat('あ', 201)]]), 'types[0].fields[1].notes.一日目'],
    'a note as a number' => [$noteType($dayField + ['notes' => ['1' => 1]]), 'types[0].fields[1].notes.1'],
];
foreach ($badNotes as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json §9.11: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json §9.11: {$what} is refused at {$key}, not {$e->key}");
    }
}
$okNotes = Data::fromDeclaration($noteType($dayField + ['notes' => ['一日目' => 'a', '1' => str_repeat('あ', 200)]]));
check($okNotes->has('slot') && Data::fromDeclaration($noteType($dayField + ['notes' => []]))->has('slot'), 'types.json §9.11: notes for some values (a value that reads as a number too, 200 characters), and none');
check(!array_key_exists('notes', $okNotes->forEditor()[0]['fields'][1]) && $okNotes->forEditor()[0]['fields'][1]['values'] === ['一日目', '二日目', '1'], 'the editor is not given the notes');

// A site with logos and a table of a type whose groups have notes. Synthetic names only.
$lkDecl = ['version' => 1, 'types' => [
    $sponsorType,
    ['id' => 'slot', 'label' => '合成の枠', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true],
        ['name' => 'day', 'label' => '日', 'type' => 'choice', 'values' => ['一日目', '二日目'], 'notes' => ['一日目' => '合成の開催時間 9:00〜17:00 & <b>']],
        ['name' => 'time', 'label' => '時間', 'type' => 'text'],
    ], 'sort' => ['day', 'time'], 'table' => ['time', 'name']],
]];
$lkDir = sys_get_temp_dir() . '/wge-test-looks-' . bin2hex(random_bytes(4));
mkdir($lkDir);
$lkClock = 5_000_000;
$lk = new Api(TestDb::open('sqlite::memory:'), $lkDir, $format, $renderer, static function () use (&$lkClock): int {
    return $lkClock += 1000;
}, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($lkDecl));
$lkp = static fn (string $path, array $body): array => $lk->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lkr = static fn (string $path): string => (string) @file_get_contents($lkDir . '/' . $path);
$lkMake = static function (string $id, array $fields) use ($lkp, $entry): void {
    $lkp("/api/pages/{$id}/load", ['initialSource' => $entry($fields), 'create' => true]);
    $lkp("/api/pages/{$id}/publish", ['revision' => 0]);
};
$lkPage = static function (string $id, string $path, string $source) use ($lkp): void {
    $lkp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $lkp("/api/pages/{$id}/publish", ['revision' => 0]);
};
$lkMake('data-sponsor-sample-a', ['name' => '合成株式会社', 'tier' => '中', 'logo' => '../media/0123456789abcdef.png', 'site' => 'https://example.com/a']);
$lkMake('data-sponsor-sample-b', ['name' => '合成商店', 'tier' => '小', 'logo' => '../media/1111111111111111.jpg']);
$lkMake('data-slot-a', ['name' => '合成の開会', 'day' => '一日目', 'time' => '09:00']);
$lkMake('data-slot-b', ['name' => '合成の閉会', 'day' => '二日目', 'time' => '16:00']);
$lkMake('data-slot-c', ['name' => '合成の未定']);
$lkPage('sponsors', 'sponsors.html', "<Section>\n  <Collection type=\"sponsor\" group=\"tier\" view=\"logos\" switch=\"none\" titles=\"hidden\" frame=\"square\" />\n  <Collection type=\"sponsor\" group=\"tier\" view=\"logos\" switch=\"none\" />\n  <Collection type=\"sponsor\" group=\"tier\" view=\"logos\" switch=\"filter\" titles=\"hidden\" />\n  <Collection type=\"sponsor\" view=\"logos\" frame=\"square\" switch=\"none\" titles=\"hidden\" />\n</Section>\n");
$lkPage('times', 'times.html', "<Section>\n  <Collection type=\"slot\" group=\"day\" view=\"table\" caption=\"合成の会場 &amp; &lt;x&gt;\" />\n  <Collection type=\"slot\" view=\"table\" caption=\"  \" />\n  <Collection type=\"slot\" group=\"day\" caption=\"合成の会場\" frame=\"square\" />\n  <Collection type=\"slot\" group=\"day\" />\n</Section>\n");

$quiet = <<<'HTML'
    <div class="wge-collection">
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title wge-visually-hidden" id="sponsor--1">中</h2>
        <ul class="wge-logos wge-logos-md wge-logos-square">
          <li class="wge-logo" id="sample-a"><a class="wge-logo-link" href="https://example.com/a"><img class="wge-logo-image" src="media/0123456789abcdef.png" alt="合成株式会社" loading="lazy" decoding="async"></a><p class="wge-logo-name">合成株式会社</p></li>
        </ul>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title wge-visually-hidden" id="sponsor--2">小</h2>
        <ul class="wge-logos wge-logos-sm wge-logos-square">
          <li class="wge-logo" id="sample-b"><span class="wge-logo-link"><img class="wge-logo-image" src="media/1111111111111111.jpg" alt="" loading="lazy" decoding="async"></span><p class="wge-logo-name">合成商店</p></li>
        </ul>
      </section>
    </div>
HTML;
$sp = $lkr('sponsors.html');
check($listIn($sp, 0) === "\n" . $quiet, 'switch="none" writes no links to the groups, titles="hidden" keeps each heading and its id for screen readers only, frame="square" marks the grids: ' . $listIn($sp, 0));
check(str_contains($listIn($sp, 1), '<h2 class="wge-collection-group-title" id="sponsor--1">中</h2>') && !str_contains($listIn($sp, 1), '<nav') && !str_contains($listIn($sp, 1), 'wge-logos-square'), 'switch="none" alone keeps the headings shown');
check(str_contains($listIn($sp, 2), '<nav class="wge-collection-jump wge-collection-filter" aria-label="協賛の区分">') && str_contains($listIn($sp, 2), '<h2 class="wge-collection-group-title wge-visually-hidden" id="sponsor--2">小</h2>'), 'titles="hidden" with the filter: the buttons stay, the headings are hidden');
check(str_contains($listIn($sp, 3), "<div class=\"wge-collection\">\n      <ul class=\"wge-logos wge-logos-md wge-logos-square\">") && !str_contains($listIn($sp, 3), '<h2') && !str_contains($listIn($sp, 3), '<nav'), 'without groups: one square grid, no headings to hide, no links');
check(!str_contains($sp, ' titles="') && !str_contains($sp, ' frame="') && !str_contains($sp, ' switch="'), 'the new attributes are not written to the page');

$tm = $lkr('times.html');
$tmTable = <<<'HTML'
    <div class="wge-collection">
      <nav class="wge-collection-jump" aria-label="合成の枠の日">
        <a href="#slot--1">一日目（1）</a>
        <a href="#slot--2">二日目（1）</a>
        <a href="#slot--3">未分類（1）</a>
      </nav>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="slot--1">一日目</h2>
        <p class="wge-collection-note">合成の開催時間 9:00〜17:00 &amp; &lt;b&gt;</p>
        <div class="wge-table-scroll">
          <table class="wge-table wge-data-table">
            <caption class="wge-data-caption">合成の会場 &amp; &lt;x&gt;</caption>
            <thead><tr><th scope="col">時間</th><th scope="col">名前</th></tr></thead>
            <tbody>
              <tr class="wge-data-row" id="a"><td>09:00</td><td>合成の開会</td></tr>
            </tbody>
          </table>
        </div>
      </section>
      <section class="wge-collection-group">
        <h2 class="wge-collection-group-title" id="slot--2">二日目</h2>
        <div class="wge-table-scroll">
          <table class="wge-table wge-data-table">
            <caption class="wge-data-caption">合成の会場 &amp; &lt;x&gt;</caption>
HTML;
check(str_starts_with($listIn($tm, 0), "\n" . $tmTable) && substr_count($listIn($tm, 0), '<caption') === 3 && substr_count($listIn($tm, 0), 'wge-collection-note') === 1, 'a group\'s note under its heading (none for a value without one, nor for 未分類), a table\'s title in every table of the list, every value escaped: ' . $listIn($tm, 0));
check(!str_contains($listIn($tm, 1), '<caption') && str_contains($listIn($tm, 1), '<table class="wge-table wge-data-table">'), 'a blank caption writes no title');
check(str_contains($listIn($tm, 2), '<p class="wge-collection-note">') && !str_contains($listIn($tm, 2), '<caption') && !str_contains($listIn($tm, 2), 'square'), 'cards: the note is written, the caption and the square frames are not (they are for tables and logos)');
check($listIn($tm, 2) !== '' && $listIn($tm, 2) === $listIn($tm, 3), 'a caption and a frame on cards change nothing, to the byte');
check(!str_contains($tm, ' caption="'), 'the caption is not written as an attribute');
$before = $lkr('times.html') . $lkr('sponsors.html');
unlink($lkDir . '/times.html');
$lk->rebuildSite();
check($lkr('times.html') . $lkr('sponsors.html') === $before, 'a rebuild writes the same');
$lk = null;
removeTree($lkDir);

// The theme's optional tokens and looks (rendering.md §4.1): a theme in the shape before them still
// loads, and one with them writes them into style.css.
$themeWith = array_replace_recursive(json_decode((string) file_get_contents(__DIR__ . '/../source/theme.default.json'), true), ['color' => ['border' => '#cfd4da'], 'font' => ['lineHeight' => '1.75'], 'decor' => ['shadow' => 'none'], 'logo' => ['md' => '7rem']]);
$css = Renderer::fromFiles(__DIR__ . '/../source', $themeWith)->stylesheet();
check(str_contains($css, "  --wge-color-border: #cfd4da;\n") && str_contains($css, "  --wge-line-height: 1.75;\n") && str_contains($css, "  --wge-logo-md: 7rem;\n") && str_contains($css, '.wge-surface-card { box-shadow: none; }') && !str_contains($css, '/* @decor ') && !str_contains($css, 'h2.wge-heading:not('), 'a theme with optional tokens writes them, and keeps only the looks it chooses');
$cssDefault = Renderer::fromFiles(__DIR__ . '/../source')->stylesheet();
// (The look shadow=none's own rule: an open menu that flows in its header has box-shadow: none of its own, #269.)
check(!str_contains($cssDefault, '--wge-color-border:') && !str_contains($cssDefault, '.wge-surface-card { box-shadow: none; }') && !str_contains($cssDefault, '/* @decor '), 'the default theme writes none of them');

// ------------------------------------------------------- part 18: a table on a narrow screen (rendering.md §7.12, data.md §9.12)

// The rules for narrow screens are in the breakpoint's @media, wherever the theme puts it.
$narrowCss = Renderer::fromFiles(__DIR__ . '/../source', array_replace(json_decode((string) file_get_contents(__DIR__ . '/../source/theme.default.json'), true), ['breakpoint' => '56.25rem']))->stylesheet();
$media = substr($narrowCss, (int) strpos($narrowCss, "@media (max-width: 56.25rem) {\n"));
check(str_starts_with($media, "@media (max-width: 56.25rem) {\n  .wge-grid { grid-template-columns: minmax(0, 1fr); }\n  .wge-button-width-full-narrow { display: block; width: 100%; }\n") && str_contains($media, "\n  .wge-table-narrow-stack, .wge-table-narrow-stack :is(thead, tbody, tr, th, td) { display: block; }\n") && str_ends_with($media, "}\n") && substr_count($narrowCss, '.wge-table-narrow-stack, ') === 1 && !str_contains($narrowCss, '/* @narrow */'), 'the narrow rules are moved into the @media of the theme\'s breakpoint, indented, once, without their marks');

// A list's table takes the Table part's looks; without them it is as before, to the byte.
$tnDecl = ['version' => 1, 'types' => [['id' => 'slot', 'label' => '合成の枠', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true],
    ['name' => 'time', 'label' => '時間', 'type' => 'text'],
], 'sort' => ['time'], 'table' => ['time', 'name']]]];
$tnDir = sys_get_temp_dir() . '/wge-test-narrow-' . bin2hex(random_bytes(4));
mkdir($tnDir);
$tnClock = 6_000_000;
$tn = new Api(TestDb::open('sqlite::memory:'), $tnDir, $format, $renderer, static function () use (&$tnClock): int {
    return $tnClock += 1000;
}, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($tnDecl));
$tnp = static fn (string $path, array $body): array => $tn->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$tnp('/api/pages/data-slot-a/load', ['initialSource' => $entry(['name' => '合成の開会', 'time' => '09:00 〜 09:30']), 'create' => true]);
$tnp('/api/pages/data-slot-a/publish', ['revision' => 0]);
$tnp('/api/pages/tables/load', ['initialSource' => "<Section>\n  <Collection type=\"slot\" view=\"table\" narrow=\"stack\" head=\"primary\" stripes=\"true\" />\n  <Collection type=\"slot\" view=\"table\" head=\"primary\" />\n  <Collection type=\"slot\" view=\"table\" />\n  <Collection type=\"slot\" narrow=\"stack\" stripes=\"true\" />\n  <Collection type=\"slot\" />\n</Section>\n", 'meta' => ['title' => 'tables', 'path' => 'tables.html']]);
$tnp('/api/pages/tables/publish', ['revision' => 0]);
$tb = (string) @file_get_contents($tnDir . '/tables.html');
check(str_contains($listIn($tb, 0), '<table class="wge-table wge-data-table wge-table-narrow-stack wge-table-head-primary wge-table-stripes-true">') && str_contains($listIn($tb, 1), '<table class="wge-table wge-data-table wge-table-head-primary">'), 'a list\'s table carries the looks it is given, in the Table part\'s order: ' . $listIn($tb, 0));
check(str_replace(' wge-table-head-primary', '', $listIn($tb, 1)) === $listIn($tb, 2) && str_contains($listIn($tb, 2), '<table class="wge-table wge-data-table">'), 'and otherwise the same table, to the byte');
check($listIn($tb, 3) !== '' && $listIn($tb, 3) === $listIn($tb, 4), 'the table looks do nothing for cards');
check(!str_contains($tb, ' narrow="') && !str_contains($tb, ' head="') && !str_contains($tb, ' stripes="'), 'the attributes are not written to the page');
$tn = null;
removeTree($tnDir);

// ------------------------------------------------------- part 19: the menu, the page marked in it, the skip link, the site's icon (rendering.md §7.13, site.md §10)

// The settings: each a path from the site's root or an http(s) address; the type article or website.
check(Site::parseShare('', '', '') === [] && Site::parseShare('', '', 'website') === [], 'no icon, picture or type: nothing, as before');
check(Site::parseShare('/img/icon.png', 'https://cdn.example/ogp.png?v=2', 'article') === ['icon' => '/img/icon.png', 'image' => 'https://cdn.example/ogp.png?v=2', 'pageType' => 'article'], 'an icon from the root, a picture elsewhere, and article');
foreach (['img/icon.png', '//evil.example/x.png', '/img/a b.png', '/img/x.png"', 'javascript:x', '/', "/x.png\n"] as $bad) {
    check(is_string(Site::parseShare($bad, '', '')) && is_string(Site::parseShare('', $bad, '')), 'refused as the icon and the picture: ' . json_encode($bad));
}
check(is_string(Site::parseShare('', '', 'Article')) && is_string(Site::parseShare('', '', 'blog')), 'the type is website or article only');

// A site with its blog, its icon, share picture and article type; a header with a skip link and a
// menu that marks the page and folds. Synthetic names only.
$mnDir = sys_get_temp_dir() . '/wge-test-menu-' . bin2hex(random_bytes(4));
$mnSite = $mnDir . '/site';
mkdir($mnSite, 0775, true);
mkdir($mnDir . '/plugins/nav-menu', 0775, true);
foreach (['plugin.json', 'menu.js'] as $f) {
    copy($packages . '/plugins/nav-menu/' . $f, $mnDir . '/plugins/nav-menu/' . $f);
}
$mnDb = TestDb::open('sqlite::memory:');
$mnPlugins = Plugins::open($mnDb, $mnDir . '/plugins', null);
$mnClock = 7_000_000;
$mnSiteObj = new Site('合成の祭', $schema, null, Site::parseShare('/img/icon.png', '/img/ogp.png', 'article'));
$mn = new Api($mnDb, $mnSite, $format, $renderer, static function () use (&$mnClock): int {
    return $mnClock += 1000;
}, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: $mnSiteObj, data: $mnPlugins->resolve()['data'], plugins: $mnPlugins);
$mnp = static fn (string $path, array $body): array => $mn->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$mnr = static fn (string $path): string => (string) @file_get_contents($mnSite . '/' . $path);
$mnPage = static function (string $id, string $path, string $source) use ($mnp): void {
    $mnp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $mnp("/api/pages/{$id}/publish", ['revision' => 0]);
};
$mnp('/api/pages/part-header/load', ['initialSource' => "<SkipLink>本文へ移動</SkipLink>\n<Section>\n  <Nav aria-label=\"合成のメニュー\" narrow=\"menu\" current=\"auto\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/exhibitors.html\" aria-current=\"page\">出展</NavLink>\n    <NavLink href=\"/en/\">English</NavLink>\n    <NavLink href=\"/blog/\">ブログ</NavLink>\n    <NavLink href=\"/#access\">アクセス</NavLink>\n  </Nav>\n  <Nav aria-label=\"合成の手で付けた印\">\n    <NavLink href=\"/blog/\" aria-current=\"page\">ブログ</NavLink>\n  </Nav>\n</Section>\n"]);
$mnp('/api/pages/part-header/publish', ['revision' => 0]);
$mnPage('top', 'index.html', "<Text>合成のトップ</Text>\n");
$mnPage('exh', 'exhibitors.html', "<Image src=\"../media/0123456789abcdef.png\" alt=\"合成の絵\" />\n");
$mnPage('en-top', 'en/index.html', "<Text>Synthetic top</Text>\n");
$mnp('/api/pages/20261130-mnmn/load', ['initialSource' => "<Text>合成の記事</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-11-30']]);
$mnp('/api/pages/20261130-mnmn/publish', ['revision' => 0]);
$top = $mnr('index.html');
$exh = $mnr('exhibitors.html');
$enTop = $mnr('en/index.html');
$post = $mnr('blog/20261130-mnmn/index.html');
$contents = $mnr('blog/index.html');
$current = static function (string $html): array {
    preg_match('#<nav class="wge-nav wge-nav-narrow-menu" aria-label="合成のメニュー">(.*?)</nav>#s', $html, $m);
    preg_match_all('#<a class="wge-nav-link" href="([^"]*)" aria-current="page">#', $m[1] ?? '', $c);
    return $c[1];
};
check($current($top) === ['./'] && $current($exh) === ['exhibitors.html'] && $current($enTop) === ['../en/'] && $current($post) === ['../../blog/'] && $current($contents) === ['../blog/'], 'current="auto" marks the link to the page being written, and the blog\'s link on its posts and contents; the mark written by hand on another link goes: ' . json_encode([$current($top), $current($exh), $current($enTop), $current($post), $current($contents)]));
check(str_contains($top, '<a class="wge-nav-link" href="./#access">アクセス</a>') && str_contains($top, '<a class="wge-nav-link" href="blog/" aria-current="page">ブログ</a>'), 'a link to a place in the page is not the page; a menu without current="auto" keeps its marks as written');
check(!str_contains($top, ' current="') && !str_contains($top, ' narrow="'), 'the attributes are not written');
check(str_contains($top, "<header class=\"wge-site-header\">\n  <a class=\"wge-skip-link\" href=\"#wge-main\">本文へ移動</a>") && str_contains($top, '<main class="wge-page" id="wge-main">') && str_contains($post, '<main class="wge-page" id="wge-main">'), 'the skip link is first in the header, and the main part has its id on the site\'s pages and the blog\'s posts');
check(str_contains($post, "<main class=\"wge-page\" id=\"wge-main\">\n<div class=\"wge-post-head\">") && str_contains($post, 'wge-post-foot') && str_contains($contents, "<main class=\"wge-page\" id=\"wge-main\">\n") && str_contains($contents, 'class="wge-posts-list"') && str_contains($contents, '合成の記事'), 'with the main part\'s id, a post keeps its frame and the contents page its list: ' . $contents);
check(str_contains($top, '<link rel="icon" href="img/icon.png">') && str_contains($enTop, '<link rel="icon" href="../img/icon.png">') && str_contains($post, '<link rel="icon" href="../../img/icon.png">') && str_contains($contents, '<link rel="icon" href="../img/icon.png">'), 'the site\'s icon on every page, relative to it');
check(str_contains($top, '<meta property="og:type" content="website">') && str_contains($enTop, '<meta property="og:type" content="website">') && str_contains($exh, '<meta property="og:type" content="article">'), 'article for a page that is not a folder\'s index, website for the index pages');
check(str_contains($top, '<meta property="og:image" content="https://fest.example/img/ogp.png">') && str_contains($exh, '<meta property="og:image" content="https://fest.example/media/0123456789abcdef.png">') && str_contains($post, '<meta property="og:image" content="https://fest.example/img/ogp.png">'), 'the site\'s share picture for a page without a picture of its own; a page\'s own picture first');
check(!runsScript($top), 'the menu\'s plugin does nothing while it is off');
// The plugin on: every page with the menu (in its header) loads the script, from its depth.
[$status] = $mnp('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
$menuJs = (string) file_get_contents($packages . '/plugins/nav-menu/menu.js');
$menuSrc = '_wge/plugins/nav-menu/menu.js?v=' . substr(hash('sha256', $menuJs), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $menuJs, true)) . '" defer></script>';
check($status === 200 && str_contains($mnr('index.html'), '<script src="' . $menuSrc) && str_contains($mnr('en/index.html'), '<script src="../' . $menuSrc) && str_contains($mnr('blog/20261130-mnmn/index.html'), '<script src="../../' . $menuSrc) && str_contains($mnr('blog/index.html'), '<script src="../' . $menuSrc), 'turned on, the pages with the folding menu load its script (the blog\'s posts and contents too): ' . $mnr('index.html'));
check(str_contains($mnr('index.html'), "content=\"script-src https://fest.example/_wge/plugins/; object-src 'none'; base-uri 'none'\""), 'under the same policy as the other plugins\' scripts');
// Structured data (rendering.md §5.1), on pages under that policy too: the site's top page is the site's,
// a post of its blog says so with the way back to the blog; the other pages, the English top and the
// blog's contents say nothing.
check(str_contains($mnr('index.html'), "<meta name=\"twitter:card\" content=\"summary_large_image\">\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"WebSite\",\"name\":\"合成の祭\",\"url\":\"https://fest.example/\",\"inLanguage\":\"ja\"}</script>\n<link rel=\"icon\" href=\"img/icon.png\">"), 'the site\'s top page says it is the site\'s, after the sharing: ' . $mnr('index.html'));
check(str_contains($mnr('blog/20261130-mnmn/index.html'), "<meta name=\"twitter:card\" content=\"summary_large_image\">\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"BlogPosting\",\"headline\":\"合成の記事\",\"image\":\"https://fest.example/img/ogp.png\",\"datePublished\":\"2026-11-30\",\"inLanguage\":\"ja\",\"url\":\"https://fest.example/blog/20261130-mnmn/\",\"author\":{\"@type\":\"Organization\",\"name\":\"合成の祭\",\"url\":\"https://fest.example/\"},\"publisher\":{\"@type\":\"Organization\",\"name\":\"合成の祭\",\"url\":\"https://fest.example/\"}}</script>\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"BreadcrumbList\",\"itemListElement\":[{\"@type\":\"ListItem\",\"position\":1,\"name\":\"合成のブログ\",\"item\":\"https://fest.example/blog/\"},{\"@type\":\"ListItem\",\"position\":2,\"name\":\"合成の記事\",\"item\":\"https://fest.example/blog/20261130-mnmn/\"}]}</script>\n<link rel=\"icon\" href=\"../../img/icon.png\">"), 'a post of the site\'s blog says it is one, from the blog under the site\'s URL: ' . $mnr('blog/20261130-mnmn/index.html'));
check(!str_contains($mnr('exhibitors.html') . $mnr('en/index.html') . $mnr('blog/index.html'), 'application/ld+json'), 'another page, the English top and the blog\'s contents say nothing');
[, $state] = $mnp('/api/pages/part-header/load', ['initialSource' => '']);
[, $saved] = $mnp('/api/pages/part-header/draft', ['source' => "<Nav aria-label=\"合成\">\n  <NavLink href=\"/\">トップ</NavLink>\n</Nav>\n", 'baseRevision' => $state['draft']['revision']]);
$mnp('/api/pages/part-header/publish', ['revision' => $saved['draft']['revision']]);
check(!runsScript($mnr('index.html')) && !str_contains($mnr('index.html'), 'id="wge-main"') && !str_contains($mnr('index.html'), 'aria-current'), 'a header without the folding menu and the skip link: no script, no id, no mark');
$mn = null;
removeTree($mnDir);

// A header kept in sight is a look the theme chooses (rendering.md §4.1).
$stickyCss = Renderer::fromFiles(__DIR__ . '/../source', array_replace(json_decode((string) file_get_contents(__DIR__ . '/../source/theme.default.json'), true), ['decor' => ['header' => 'sticky']]))->stylesheet();
check(str_contains($stickyCss, '.wge-site-header { position: sticky;') && !str_contains(Renderer::fromFiles(__DIR__ . '/../source')->stylesheet(), 'position: sticky'), 'decor.header sticky keeps the header in sight; the default theme does not');

// ------------------------------------------------------- part 20: the data in two languages (i18n.md §6, §7)

// The shared cases (fixtures/data.json translations), run by data-core.mjs too.
$trFixture = $dataFixture['translations'];
$trData = Data::fromDeclaration(['version' => 1, 'types' => [$trFixture['declared']]]);
check($trData->forEditor() === [$trFixture['editor']], 'data.json translations: the editor gets "translate" where it is true, and no i18n: ' . json_encode($trData->forEditor(), JSON_UNESCAPED_UNICODE));
$trType = $trData->type('exhibitor');
foreach ($trFixture['cases'] as $c) {
    $error = Data::checkEntry($trType, $c['source'], $c['langs']);
    check($error === $c['error'], "data.json translations: {$c['name']}: " . json_encode($error, JSON_UNESCAPED_UNICODE));
    if ($c['error'] === null) {
        check(Data::firstMissing($trType, $c['source']) === $c['missing'], "data.json translations: {$c['name']}: missing");
        check(Data::titleOf($trType, $c['source']) === $c['title'], "data.json translations: {$c['name']}: title");
    }
}

// The declaration (§6): i18n and translate, each mistake refused, naming where it is.
$trOk = ['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'translate' => true], ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['ステージ', '屋内']]]];
$trWith = static fn (array $i18n): array => ['version' => 1, 'types' => [$trOk + ['i18n' => $i18n]]];
$trField = static fn (array $field): array => ['version' => 1, 'types' => [array_merge($trOk, ['fields' => [...$trOk['fields'], $field]])]];
$trFields = static fn (array $words): array => $trWith(['en' => ['fields' => $words]]);
$badTr = [
    'translate on a choice' => [$trField(['name' => 'k2', 'label' => '区分2', 'type' => 'choice', 'values' => ['a'], 'translate' => true]), 'types[0].fields[2].translate'],
    'translate on an int' => [$trField(['name' => 'n', 'label' => '数', 'type' => 'int', 'translate' => true]), 'types[0].fields[2].translate'],
    'translate, even false, on a url' => [$trField(['name' => 'u', 'label' => 'URL', 'type' => 'url', 'translate' => false]), 'types[0].fields[2].translate'],
    'translate that is not true or false' => [$trField(['name' => 't', 'label' => '文', 'type' => 'text', 'translate' => 'yes']), 'types[0].fields[2].translate'],
    'translate that is 1' => [$trField(['name' => 't', 'label' => '文', 'type' => 'longtext', 'translate' => 1]), 'types[0].fields[2].translate'],
    'i18n that is a list' => [$trWith(['en']), 'types[0].i18n'],
    'i18n that is text' => [['version' => 1, 'types' => [$trOk + ['i18n' => 'en']]], 'types[0].i18n'],
    'a language WGE does not know' => [$trWith(['fr' => ['label' => 'Exposants']]), 'types[0].i18n.fr'],
    'a language in capitals' => [$trWith(['EN' => ['label' => 'Exhibitors']]), 'types[0].i18n.EN'],
    'a language’s words that are a list' => [$trWith(['en' => ['Exhibitors']]), 'types[0].i18n.en'],
    'a language’s words that are text' => [$trWith(['en' => 'Exhibitors']), 'types[0].i18n.en'],
    'an unknown name in a language’s words' => [$trWith(['en' => ['title' => 'Exhibitors']]), 'types[0].i18n.en.title'],
    'an empty label' => [$trWith(['en' => ['label' => ' ']]), 'types[0].i18n.en.label'],
    'a label of two lines' => [$trWith(['en' => ['label' => "Ex\nhibitors"]]), 'types[0].i18n.en.label'],
    'a label that is a number' => [$trWith(['en' => ['label' => 1]]), 'types[0].i18n.en.label'],
    'fields that are a list' => [$trFields(['name']), 'types[0].i18n.en.fields'],
    'a field the type does not have' => [$trFields(['nope' => ['label' => 'Nope']]), 'types[0].i18n.en.fields.nope'],
    'a field’s words that are text' => [$trFields(['name' => 'Name']), 'types[0].i18n.en.fields.name'],
    'an unknown name in a field’s words' => [$trFields(['name' => ['hint' => 'A hint']]), 'types[0].i18n.en.fields.name.hint'],
    'a field’s label of two lines' => [$trFields(['name' => ['label' => "Na\nme"]]), 'types[0].i18n.en.fields.name.label'],
    'values for text' => [$trFields(['name' => ['values' => ['a' => 'b']]]), 'types[0].i18n.en.fields.name.values'],
    'values that are a list' => [$trFields(['kind' => ['values' => ['Stage']]]), 'types[0].i18n.en.fields.kind.values'],
    'a value the field does not have' => [$trFields(['kind' => ['values' => ['屋外' => 'Outdoor']]]), 'types[0].i18n.en.fields.kind.values.屋外'],
    'a value’s word that is empty' => [$trFields(['kind' => ['values' => ['屋内' => '']]]), 'types[0].i18n.en.fields.kind.values.屋内'],
    'a value’s word that is a number' => [$trFields(['kind' => ['values' => ['屋内' => 1]]]), 'types[0].i18n.en.fields.kind.values.屋内'],
    'notes for text' => [$trFields(['name' => ['notes' => ['a' => 'b']]]), 'types[0].i18n.en.fields.name.notes'],
    'notes that are a list' => [$trFields(['kind' => ['notes' => ['On the stage']]]), 'types[0].i18n.en.fields.kind.notes'],
    'a note for a value the field does not have' => [$trFields(['kind' => ['notes' => ['屋外' => 'Outdoors']]]), 'types[0].i18n.en.fields.kind.notes.屋外'],
    'a note of two lines' => [$trFields(['kind' => ['notes' => ['屋内' => "In\ndoors"]]]), 'types[0].i18n.en.fields.kind.notes.屋内'],
];
foreach ($badTr as $what => [$decl, $key]) {
    try {
        Data::fromDeclaration($decl);
        check(false, "types.json i18n: {$what} is refused");
    } catch (DataError $e) {
        check($e->key === $key, "types.json i18n: {$what} is refused at {$key}, not {$e->key}");
    }
}
$trWhole = $trWith(['en' => ['label' => 'Exhibitors', 'fields' => ['name' => ['label' => 'Name'], 'kind' => ['label' => 'Category', 'values' => ['ステージ' => 'Stage']]]], 'ja' => []]);
check(Data::fromDeclaration($trWhole)->forEditor() === Data::fromDeclaration(['version' => 1, 'types' => [$trOk]])->forEditor(), 'types.json i18n: words for some fields and values, and none for a language; the editor gets no i18n');
check(Data::fromDeclaration($trWith([]))->has('exhibitor'), 'types.json i18n: an empty i18n');
$trManifest = ['version' => 1, 'id' => 'exhibitors', 'name' => '合成の出展', 'permissions' => ['data-types'], 'types' => $trWhole['types']];
check(Plugins::check('exhibitors', $trManifest) === null, 'plugin.json: a type with translated fields and i18n');
$problem = Plugins::check('exhibitors', array_merge($trManifest, ['types' => $trWith(['fr' => []])['types']]));
check($problem !== null && $problem[0] === 'types[0].i18n.fr', 'plugin.json: its i18n is checked as types.json\'s: ' . json_encode($problem, JSON_UNESCAPED_UNICODE));

// A site in Japanese and English with exhibitors (words in English for some), a timetable whose
// slots point to them, and news with nothing published.
$trDecl = ['version' => 1, 'types' => [
    ['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text', 'translate' => true],
        ['name' => 'kind', 'label' => '区分', 'type' => 'choice', 'values' => ['ステージ', '屋内'], 'notes' => ['ステージ' => '屋外の舞台です', '屋内' => '室内です']],
        ['name' => 'about', 'label' => '紹介', 'type' => 'longtext', 'translate' => true],
        ['name' => 'site', 'label' => 'サイト', 'type' => 'url'],
    ], 'page' => 'exhibitors.html', 'card' => ['badge' => 'kind', 'meta' => ['about', 'site']],
        'i18n' => ['en' => ['label' => 'Exhibitors', 'fields' => ['kind' => ['label' => 'Category', 'values' => ['ステージ' => 'Stage'], 'notes' => ['ステージ' => 'On the outdoor stage']], 'about' => ['label' => 'About']]]]],
    ['id' => 'slot', 'label' => '時間割', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '企画名', 'type' => 'text', 'translate' => true],
        ['name' => 'event', 'label' => '出展', 'type' => 'ref', 'to' => 'exhibitor'],
    ], 'page' => 'timetable.html', 'links' => ['name' => 'event'], 'table' => ['name', 'event'],
        'i18n' => ['en' => ['label' => 'Timetable', 'fields' => ['name' => ['label' => 'Program'], 'event' => ['label' => 'Exhibitor']]]]],
    ['id' => 'news', 'label' => 'お知らせ', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '題名', 'type' => 'text']]],
]];
$trSource = static fn (array $fields, array $tr = []): string => json_encode(['v' => 1, 'fields' => (object) $fields] + ($tr === [] ? [] : ['tr' => (object) array_map(static fn (array $f): object => (object) $f, $tr)]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$trDir = sys_get_temp_dir() . '/wge-test-trdata-' . bin2hex(random_bytes(4));
mkdir($trDir);
$tr = new Api(TestDb::open('sqlite::memory:'), $trDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema, ['ja', 'en']), data: Data::fromDeclaration($trDecl));
$trp = static function (string $path, array $body) use (&$tr, $json): array {
    return $tr->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};
$trr = static function (string $path) use (&$trDir): string {
    return (string) @file_get_contents($trDir . '/' . $path);
};
$trMake = static function (string $id, string $source, bool $publish = true) use ($trp): array {
    $made = $trp("/api/pages/{$id}/load", ['initialSource' => $source, 'create' => true]);
    if ($publish) {
        $trp("/api/pages/{$id}/publish", ['revision' => 0]);
    }
    return $made;
};
$trPage = "<Section>\n  <Collection type=\"exhibitor\" group=\"kind\" switch=\"filter\" />\n  <Collection type=\"slot\" view=\"table\" />\n  <Collection type=\"news\" />\n</Section>\n";
$ttPage = "<Section>\n  <Collection type=\"slot\" view=\"table\" />\n  <Collection type=\"exhibitor\" group=\"kind\" switch=\"none\" titles=\"hidden\" />\n</Section>\n";

// The things: two of the stage, sorted by their Japanese names (あ before い), the English the
// other way round; one indoor with no English; one with no kind; a slot of the first.
$trMake('data-exhibitor-a', $trSource(['name' => '合成あの合唱', 'kind' => 'ステージ', 'about' => "歌います\n2 回", 'site' => '/about.html'], ['en' => ['name' => 'Zeta Choir', 'about' => "We sing\ntwice"]]));
$trMake('data-exhibitor-d', $trSource(['name' => '合成いの劇', 'kind' => 'ステージ'], ['en' => ['name' => 'Alpha Play']]));
$trMake('data-exhibitor-b', $trSource(['name' => '合成の展示', 'kind' => '屋内', 'about' => '見てください']));
$trMake('data-exhibitor-c', $trSource(['name' => '合成の模擬店'], ['en' => ['name' => 'Synthetic Stall', 'about' => '']]));
$trMake('data-slot-x', $trSource(['name' => '合成の時間', 'event' => 'a'], ['en' => ['name' => 'Synthetic Hour']]));
$trp('/api/pages/exh/load', ['initialSource' => $trPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$trp('/api/pages/exh/publish', ['revision' => 0]);
$trp('/api/pages/tt/load', ['initialSource' => $ttPage, 'meta' => ['title' => '時間割', 'path' => 'timetable.html']]);
$trp('/api/pages/tt/publish', ['revision' => 0]);
$trp('/api/pages/en-tt/load', ['initialSource' => $ttPage, 'meta' => ['title' => 'Timetable', 'path' => 'en/timetable.html', 'lang' => 'en', 'of' => 'tt']]);
$trp('/api/pages/en-tt/publish', ['revision' => 0]);
$trp('/api/pages/en-exh/load', ['initialSource' => $trPage, 'meta' => ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh']]);

// Type-to-type links (§6): to the main page while its English is a draft.
$trRow = static fn (string $to): string => "<tr class=\"wge-data-row\" id=\"x\"><td><a href=\"{$to}#a\">Synthetic Hour</a></td><td><a href=\"{$to}#a\">Zeta Choir</a></td></tr>";
check(str_contains($trr('en/timetable.html'), '<thead><tr><th scope="col">Program</th><th scope="col">Exhibitor</th></tr></thead>') && str_contains($trr('en/timetable.html'), $trRow('../exhibitors.html')), 'an English page links to the Japanese page of the things while that has no English one published');
$trp('/api/pages/en-exh/publish', ['revision' => 0]);
check(str_contains($trr('en/timetable.html'), $trRow('../en/exhibitors.html')), 'publishing the English page of the things writes the pages linking to it again, to it');
check(str_contains($trr('timetable.html'), '<tr class="wge-data-row" id="x"><td><a href="exhibitors.html#a">合成の時間</a></td><td><a href="exhibitors.html#a">合成あの合唱</a></td></tr>'), 'the Japanese page still links to the Japanese one');

// The English page (§6, §7): the values and the words in English where there are, the rest as written.
$trEn = $trr('en/exhibitors.html');
check(str_contains($trEn, "<nav class=\"wge-collection-jump wge-collection-filter\" aria-label=\"Exhibitors: Category\">\n        <a href=\"#exhibitor--1\">Stage (2)</a>\n        <a href=\"#exhibitor--2\">屋内 (1)</a>\n        <a href=\"#exhibitor--3\">Others (1)</a>\n      </nav>"), 'the English groups: the type\'s and field\'s words, a value\'s word or the value, Others, the counts in English');
check(str_contains($trEn, '<h2 class="wge-collection-group-title" id="exhibitor--1">Stage</h2>') && str_contains($trEn, '<h2 class="wge-collection-group-title" id="exhibitor--3">Others</h2>'), 'the groups\' headings in English');
check(str_contains($trEn, '<h3 class="wge-card-title">Zeta Choir</h3>') && str_contains($trEn, '<div><dt>About</dt><dd>We sing<br>twice</dd></div>') && str_contains($trEn, '<div><dt>サイト</dt><dd><a href="../about.html">/about.html</a></dd></div>'), 'a card in English: the translated values and labels, a field without words as declared');
check(strpos($trEn, 'Zeta Choir') < strpos($trEn, 'Alpha Play'), 'the things in the order of their Japanese names, not their English ones');
check(str_contains($trEn, '<h3 class="wge-card-title">合成の展示</h3>') && str_contains($trEn, '<div><dt>About</dt><dd>見てください</dd></div>') && str_contains($trEn, '<h3 class="wge-card-title">Synthetic Stall</h3>'), 'a thing without English is in Japanese; an empty translation is as none');
check(str_contains($trEn, '<tr class="wge-data-row" id="x"><td><a href="#a">Synthetic Hour</a></td><td><a href="#a">Zeta Choir</a></td></tr>'), 'on the English page of the things, a link to one of them is its anchor alone');
check(str_contains($trEn, "<h2 class=\"wge-collection-group-title\" id=\"exhibitor--1\">Stage</h2>\n        <p class=\"wge-collection-note\">On the outdoor stage</p>") && str_contains($trEn, "<h2 class=\"wge-collection-group-title\" id=\"exhibitor--2\">屋内</h2>\n        <p class=\"wge-collection-note\">室内です</p>") && str_contains($trr('exhibitors.html'), '<p class="wge-collection-note">屋外の舞台です</p>'), 'a value\'s note in English where i18n has it, else as declared; the Japanese page keeps its own');
check(substr_count($trr('en/timetable.html'), '<nav class="wge-collection-jump') === 0 && str_contains($trr('en/timetable.html'), '<h2 class="wge-collection-group-title wge-visually-hidden" id="exhibitor--1">Stage</h2>') && str_contains($trr('en/timetable.html'), '<h2 class="wge-collection-group-title wge-visually-hidden" id="exhibitor--3">Others</h2>'), 'a list without links to its groups: its hidden headings in English');
check(str_contains($trEn, '<p class="wge-collection-empty">Coming soon.</p>') && !str_contains($trEn, '合成あの合唱') && !str_contains($trEn, '準備中です。'), 'an empty list in English');

// The Japanese page is as in a site in one language, whose things have no translations.
$trPlainDir = sys_get_temp_dir() . '/wge-test-trplain-' . bin2hex(random_bytes(4));
mkdir($trPlainDir);
$trPlain = new Api(TestDb::open('sqlite::memory:'), $trPlainDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($trDecl));
$tpp = static fn (string $path, array $body): array => $trPlain->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
foreach (['a' => ['name' => '合成あの合唱', 'kind' => 'ステージ', 'about' => "歌います\n2 回", 'site' => '/about.html'], 'd' => ['name' => '合成いの劇', 'kind' => 'ステージ'], 'b' => ['name' => '合成の展示', 'kind' => '屋内', 'about' => '見てください'], 'c' => ['name' => '合成の模擬店']] as $key => $fields) {
    $tpp("/api/pages/data-exhibitor-{$key}/load", ['initialSource' => $trSource($fields), 'create' => true]);
    $tpp("/api/pages/data-exhibitor-{$key}/publish", ['revision' => 0]);
}
$tpp('/api/pages/data-slot-x/load', ['initialSource' => $trSource(['name' => '合成の時間', 'event' => 'a']), 'create' => true]);
$tpp('/api/pages/data-slot-x/publish', ['revision' => 0]);
$tpp('/api/pages/exh/load', ['initialSource' => $trPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$tpp('/api/pages/exh/publish', ['revision' => 0]);
$mainOf = static fn (string $html): string => substr($html, (int) strpos($html, '<main'));
check($mainOf($trr('exhibitors.html')) === $mainOf((string) file_get_contents($trPlainDir . '/exhibitors.html')) && str_contains($trr('exhibitors.html'), '<a href="#exhibitor--3">未分類（1）</a>'), 'the Japanese page of the things is as without languages, translations or not');
[$status, $body] = $tpp('/api/pages/data-exhibitor-e/load', ['initialSource' => $trSource(['name' => 'e'], ['en' => ['name' => 'E']]), 'create' => true]);
check($status === 422 && $body['code'] === 'E_DATA_JSON', 'without languages, a thing with translations is refused as before');
[, $body] = $trPlain->handle('GET', '/api/pages', '', []);
check(array_map(static fn (array $e): array => array_keys($e), $body['entries']) === array_fill(0, 5, ['id', 'type', 'key', 'title', 'published', 'savedAt']), 'without languages, the things in the list are as before');
$trPlain = null;
removeTree($trPlainDir);

// The list marks what is not in English (§6): a translated field written in Japanese only.
$trUntranslated = static function () use (&$tr): array {
    [, $body] = $tr->handle('GET', '/api/pages', '', []);
    return array_column($body['entries'], 'untranslated', 'id');
};
check($trUntranslated() === ['data-exhibitor-a' => [], 'data-exhibitor-d' => [], 'data-exhibitor-b' => ['en'], 'data-exhibitor-c' => [], 'data-slot-x' => []], 'the things not in English are marked: one with a translated field in Japanese and none in English');
$trMake('data-exhibitor-f', $trSource(['name' => '合成の半分', 'about' => '紹介'], ['en' => ['name' => 'Half']]), false);
$trMake('data-exhibitor-g', $trSource([], ['en' => []]), false);
$trMake('data-exhibitor-h', $trSource(['kind' => '屋内', 'site' => '/a.html']), false);
$marks = $trUntranslated();
check($marks['data-exhibitor-f'] === ['en'] && $marks['data-exhibitor-g'] === [] && $marks['data-exhibitor-h'] === [], 'a draft half in English is marked; one with nothing to translate is not');

// Saving checks the translations as the editor does (§6), naming where the problem is.
foreach ([
    'a choice' => [['en' => ['kind' => 'Stage']], 'E_DATA_VALUE', 'tr.en.kind'],
    'a language the site does not have' => [['fr' => ['name' => 'x']], 'E_DATA_VALUE', 'tr.fr'],
    'the main language' => [['ja' => ['name' => 'x']], 'E_DATA_VALUE', 'tr.ja'],
    'a line break in a text field' => [['en' => ['name' => "a\nb"]], 'E_DATA_VALUE', 'tr.en.name'],
] as $what => [$given, $code, $field]) {
    [$status, $body] = $trp('/api/pages/data-exhibitor-b/draft', ['source' => $trSource(['name' => '合成の展示'], $given), 'baseRevision' => 0]);
    check($status === 422 && $body['reason'] === 'invalid' && $body['code'] === $code && $body['field'] === $field, "saving a translation: {$what} is refused at {$field}: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
[$status, $body] = $trp('/api/pages/data-exhibitor-b/draft', ['source' => $trSource(['name' => '合成の展示', 'kind' => '屋内', 'about' => '見てください'], ['en' => ['name' => 'Synthetic Exhibit', 'about' => 'Please look']]), 'baseRevision' => 0]);
check($status === 200 && $trUntranslated()['data-exhibitor-b'] === [], 'a translation saved, the mark goes');
$trp('/api/pages/data-exhibitor-b/publish', ['revision' => $body['revision']]);
check(str_contains($trr('en/exhibitors.html'), '<h3 class="wge-card-title">Synthetic Exhibit</h3>') && str_contains($trr('en/exhibitors.html'), '<dd>Please look</dd>') && str_contains($trr('exhibitors.html'), '<h3 class="wge-card-title">合成の展示</h3>'), 'publishing a thing with its translation writes both pages');

// Taking the English page of the things back links the English pages to the Japanese one again.
[, $versions] = $tr->handle('GET', '/api/pages/en-exh/versions', '', []);
$trp('/api/pages/en-exh/undo-publish', ['versionId' => array_values(array_filter($versions['versions'], static fn (array $v) => $v['live'] ?? false))[0]['id'], 'unpublish' => true]);
check(!is_file($trDir . '/en/exhibitors.html') && str_contains($trr('en/timetable.html'), $trRow('../exhibitors.html')), 'taking the English page back links to the Japanese one again');
$trp('/api/pages/en-exh/publish', ['revision' => 0]);
check(str_contains($trr('en/timetable.html'), $trRow('../en/exhibitors.html')), 'publishing it again links to it again');

// A rebuild writes the pages as publishing did.
$before = [$trr('exhibitors.html'), $trr('en/exhibitors.html'), $trr('en/timetable.html'), $trr('timetable.html')];
unlink($trDir . '/en/exhibitors.html');
$tr->rebuildSite();
check([$trr('exhibitors.html'), $trr('en/exhibitors.html'), $trr('en/timetable.html'), $trr('timetable.html')] === $before, 'a rebuild writes the lists in both languages as publishing did');

// The original of the list's page moved, taken back and deleted (§2): the English pages link as a
// rebuild writes them, to the English page while it is on the site.
$trRebuilt = static function () use (&$tr, $trr): bool {
    $now = $trr('en/timetable.html');
    $tr->rebuildSite();
    return $trr('en/timetable.html') === $now;
};
$trp('/api/pages/exh/meta', ['title' => '出展', 'path' => 'exhibitors-2026.html']);
$trp('/api/pages/exh/publish', ['revision' => 0]);
check(str_contains($trr('en/timetable.html'), $trRow('../exhibitors.html')) && $trRebuilt(), 'the original moved off the type\'s page: the English pages link to the type\'s page, as the Japanese ones, and as a rebuild writes them');
$trp('/api/pages/exh/meta', ['title' => '出展', 'path' => 'exhibitors.html']);
$trp('/api/pages/exh/publish', ['revision' => 0]);
check(str_contains($trr('en/timetable.html'), $trRow('../en/exhibitors.html')) && $trRebuilt(), 'moved back, to the English page again');
[, $versions] = $tr->handle('GET', '/api/pages/exh/versions', '', []);
$trp('/api/pages/exh/undo-publish', ['versionId' => array_values(array_filter($versions['versions'], static fn (array $v) => $v['live'] ?? false))[0]['id'], 'unpublish' => true]);
check(!is_file($trDir . '/exhibitors.html') && str_contains($trr('en/timetable.html'), $trRow('../en/exhibitors.html')) && $trRebuilt(), 'the original taken back: the English page is still on the site, and linked to');
[$status] = $trp('/api/pages/exh/delete', []);
check($status === 200 && str_contains($trr('en/timetable.html'), $trRow('../en/exhibitors.html')) && $trRebuilt(), 'the original deleted: the same, and a rebuild writes the same');
$tr = null;
removeTree($trDir);

// English first (en,ja): the main pages have the English words, the Japanese pages the Japanese ones.
$trDir = sys_get_temp_dir() . '/wge-test-trdata-' . bin2hex(random_bytes(4));
mkdir($trDir);
$enFirst = ['version' => 1, 'types' => [
    ['id' => 'exhibitor', 'label' => 'Exhibitors', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'translate' => true],
        ['name' => 'kind', 'label' => 'Category', 'type' => 'choice', 'values' => ['Stage', 'Indoor']],
    ], 'i18n' => ['ja' => ['label' => '出展', 'fields' => ['kind' => ['label' => '区分', 'values' => ['Stage' => 'ステージ']]]]]],
    ['id' => 'news', 'label' => 'News', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => 'Title', 'type' => 'text']]],
]];
$tr = new Api(TestDb::open('sqlite::memory:'), $trDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('Synthetic fest', $schema, ['en', 'ja']), data: Data::fromDeclaration($enFirst));
$trMake('data-exhibitor-a', $trSource(['name' => 'Choir', 'kind' => 'Stage'], ['ja' => ['name' => '合成の合唱']]));
$trMake('data-exhibitor-b', $trSource(['name' => 'Stall']));
$enFirstPage = "<Section>\n  <Collection type=\"exhibitor\" group=\"kind\" />\n  <Collection type=\"news\" />\n</Section>\n";
$trp('/api/pages/exh/load', ['initialSource' => $enFirstPage, 'meta' => ['title' => 'Exhibitors', 'path' => 'exhibitors.html']]);
$trp('/api/pages/exh/publish', ['revision' => 0]);
$trp('/api/pages/ja-exh/load', ['initialSource' => $enFirstPage, 'meta' => ['title' => '出展', 'path' => 'ja/exhibitors.html', 'lang' => 'ja', 'of' => 'exh']]);
$trp('/api/pages/ja-exh/publish', ['revision' => 0]);
$main = $trr('exhibitors.html');
$ja = $trr('ja/exhibitors.html');
check(str_contains($main, 'aria-label="Exhibitors: Category"') && str_contains($main, '<a href="#exhibitor--1">Stage (1)</a>') && str_contains($main, '<a href="#exhibitor--2">Others (1)</a>') && str_contains($main, '<h3 class="wge-card-title">Choir</h3>') && str_contains($main, 'Coming soon.'), 'with English first, its pages have the English words and the values as written');
check(str_contains($ja, 'aria-label="出展の区分"') && str_contains($ja, '<a href="#exhibitor--1">ステージ（1）</a>') && str_contains($ja, '<a href="#exhibitor--2">未分類（1）</a>') && str_contains($ja, '<h3 class="wge-card-title">合成の合唱</h3>') && str_contains($ja, '<h3 class="wge-card-title">Stall</h3>') && str_contains($ja, '準備中です。'), 'its Japanese pages have the Japanese words and translations');
check($trUntranslated() === ['data-exhibitor-a' => [], 'data-exhibitor-b' => ['ja']], 'with English first, a thing without Japanese is marked');
$tr = null;
removeTree($trDir);

// ------------------------------------------------------- part 21: after the second comparison with a site (rendering.md §7.14, site.md §10, i18n.md §1, §4)

// A table put one cell under the other (rendering.md §7.12): a row's heading goes across, the 30% of
// a wide screen gone. The rule is as specific as that one and comes after it, in the breakpoint's @media.
$v2Css = Renderer::fromFiles(__DIR__ . '/../source', array_replace(json_decode((string) file_get_contents(__DIR__ . '/../source/theme.default.json'), true), ['breakpoint' => '56.25rem']))->stylesheet();
$v2Media = substr($v2Css, (int) strpos($v2Css, "@media (max-width: 56.25rem) {\n"));
check(str_contains($v2Media, "\n  .wge-table-narrow-stack th[scope=\"row\"] { width: auto; min-width: 0; ") && (int) strpos($v2Css, '.wge-table th[scope="row"] { width: 30%; min-width: 6em; }') < (int) strpos($v2Css, '.wge-table-narrow-stack th[scope="row"] { width: auto;'), 'a stacked table\'s row heading goes across the narrow screen');
// A menu listed on a narrow screen (Nav narrow="list"): one link under the other, as a folding one,
// and never hidden by a button.
check(str_contains($v2Media, "\n  :is(.wge-nav-narrow-menu, .wge-nav-narrow-list) { flex: 1 1 100%; flex-direction: column;") && str_contains($v2Media, "\n  :is(.wge-nav-narrow-menu, .wge-nav-narrow-list) .wge-nav-link { ") && !str_contains($v2Css, '+ .wge-nav-narrow-list'), 'a listed menu goes one link under the other on a narrow screen, never folded');

// The site's name in its other languages (i18n.md §1): read for those only, one line each.
$v2Read = static fn (array $settings): \Closure => static fn (string $lang): string => $settings[$lang] ?? '';
check(Site::parseNames(null, $v2Read(['en' => 'Synthetic Festival'])) === [], 'a site in one language reads no other name');
check(Site::parseNames(['ja', 'en'], $v2Read(['en' => '  Synthetic Festival 2026 ', 'ja' => '読まない'])) === ['en' => 'Synthetic Festival 2026'], 'the other language\'s name, trimmed; the main language\'s is WGE_SITE_NAME and is not read');
check(Site::parseNames(['en', 'ja'], $v2Read(['ja' => '合成の祭 2026'])) === ['ja' => '合成の祭 2026'] && Site::parseNames(['ja', 'en'], $v2Read(['en' => ' '])) === [], 'with English first, the Japanese one; an empty one is none');
foreach (["Synthetic\nFestival", str_repeat('x', 121), "Synthetic\x7f"] as $bad) {
    check(is_string(Site::parseNames(['ja', 'en'], $v2Read(['en' => $bad]))), 'refused as a name: ' . json_encode($bad));
}
check((new Site('合成の祭', $schema))->nameIn('en') === '合成の祭' && (new Site('合成の祭', $schema, ['ja', 'en'], [], ['en' => 'Synthetic Festival']))->nameIn('ja') === '合成の祭', 'without its name in a language, the site\'s one name');

// A site in two languages under a folder of its host (https://host.example/fest/), with its blog,
// icon, share picture and English name; a language switch without the page's own language, and a
// footer menu listed on a narrow screen. Synthetic names only.
$v2Dir = sys_get_temp_dir() . '/wge-test-v2-' . bin2hex(random_bytes(4));
$v2Site = $v2Dir . '/site';
mkdir($v2Site, 0775, true);
mkdir($v2Dir . '/plugins/nav-menu', 0775, true);
foreach (['plugin.json', 'menu.js'] as $f) {
    copy($packages . '/plugins/nav-menu/' . $f, $v2Dir . '/plugins/nav-menu/' . $f);
}
$v2Db = TestDb::open('sqlite::memory:');
$v2Plugins = Plugins::open($v2Db, $v2Dir . '/plugins', null);
$v2Clock = 8_000_000;
$v2 = new Api($v2Db, $v2Site, $format, $renderer, static function () use (&$v2Clock): int {
    return $v2Clock += 1000;
}, siteUrl: 'https://host.example/fest/', blog: new Blog('合成のブログ', $format, $renderer, 'https://host.example/fest/blog/'), site: new Site('合成の祭', $schema, ['ja', 'en'], Site::parseShare('/img/icon.png', '/img/ogp.png', ''), ['en' => 'Synthetic Festival']), data: $v2Plugins->resolve()['data'], plugins: $v2Plugins);
$v2p = static fn (string $path, array $body): array => $v2->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$v2r = static fn (string $path): string => (string) @file_get_contents($v2Site . '/' . $path);
[$status] = $v2p('/api/plugins/nav-menu/enable', ['permissions' => ['viewer-script']]);
$v2p('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <LangSwitch current=\"hidden\" />\n</Section>\n"]);
$v2p('/api/pages/part-header/publish', ['revision' => 0]);
$v2p('/api/pages/part-footer/load', ['initialSource' => "<Nav aria-label=\"合成のフッター\" narrow=\"list\" current=\"auto\">\n  <NavLink href=\"/\">トップ</NavLink>\n  <NavLink href=\"/exhibitors.html\">出展</NavLink>\n</Nav>\n"]);
$v2p('/api/pages/part-footer/publish', ['revision' => 0]);
foreach ([
    ['top', ['title' => 'top', 'path' => 'index.html'], "<Text>合成のトップ</Text>\n"],
    ['exh', ['title' => 'exh', 'path' => 'exhibitors.html'], "<Image src=\"../media/0123456789abcdef.png\" alt=\"合成の絵\" />\n"],
    ['en-exh', ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh'], "<Text>Synthetic exhibitors</Text>\n"],
    ['folds', ['title' => 'folds', 'path' => 'folds.html'], "<Nav aria-label=\"合成の開閉\" narrow=\"menu\">\n  <NavLink href=\"/\">トップ</NavLink>\n</Nav>\n"],
] as [$id, $meta, $source]) {
    $v2p("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => $meta]);
    $v2p("/api/pages/{$id}/publish", ['revision' => 0]);
}
$v2p('/api/pages/20261130-v2v2/load', ['initialSource' => "<Text>合成の記事</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-11-30']]);
$v2p('/api/pages/20261130-v2v2/publish', ['revision' => 0]);
$top = $v2r('index.html');
$ja = $v2r('exhibitors.html');
$en = $v2r('en/exhibitors.html');
$post = $v2r('blog/20261130-v2v2/index.html');
// The share picture from the site's root is under the site's URL, at any depth, and in the blog.
check(str_contains($top, '<meta property="og:image" content="https://host.example/fest/img/ogp.png">') && str_contains($en, '<meta property="og:image" content="https://host.example/fest/img/ogp.png">') && str_contains($post, '<meta property="og:image" content="https://host.example/fest/img/ogp.png">'), 'the site\'s share picture is under the folder of the site\'s URL, from every depth and in the blog: ' . json_encode([$top, $post], JSON_UNESCAPED_UNICODE));
check(str_contains($ja, '<meta property="og:image" content="https://host.example/fest/media/0123456789abcdef.png">') && str_contains($top, '<meta property="og:url" content="https://host.example/fest/">') && str_contains($en, '<link rel="icon" href="../img/icon.png">'), 'a page\'s own picture, its address and the icon as before');
// The site's name in the page's language; the blog keeps its own title.
check(str_contains($en, '<meta property="og:site_name" content="Synthetic Festival">') && str_contains($ja, '<meta property="og:site_name" content="合成の祭">') && str_contains($top, '<meta property="og:site_name" content="合成の祭">') && str_contains($post, '<meta property="og:site_name" content="合成のブログ">'), 'og:site_name is the site\'s name in the page\'s language');
// The language switch without the page's own language: only the links to the others; with none, empty.
check(str_contains($en, '<a class="wge-lang-link" href="../exhibitors.html" hreflang="ja" lang="ja">日本語</a>') && str_contains($ja, '<a class="wge-lang-link" href="en/exhibitors.html" hreflang="en" lang="en">English</a>') && !str_contains($en . $ja, 'wge-lang-current'), 'current="hidden" leaves the page\'s own language out of the switch: ' . $en);
check(str_contains($top, '<div class="wge-lang-switch"></div>') && !str_contains($top, ' current="hidden"'), 'with no other language on the site, the switch is empty, and the attribute is not written');
// The listed footer menu: its class, the page marked, and no script (the plugin is on, for folding menus only).
check($status === 200 && str_contains($ja, '<nav class="wge-nav wge-nav-narrow-list" aria-label="合成のフッター">') && str_contains($ja, '<a class="wge-nav-link" href="exhibitors.html" aria-current="page">出展</a>') && !runsScript($ja . $top . $en . $post) && !str_contains($ja, ' narrow="'), 'a listed menu has its class and its mark, and loads no script');
check(str_contains($v2r('folds.html'), '<script src="_wge/plugins/nav-menu/menu.js?v='), 'while a folding menu on the same site does');
$v2 = null;
removeTree($v2Dir);

// The development server gives out .xml from the published site only (router.php): the files of the
// editor and the source packages, which Front.php serves too, are as before.
$v2Files = sys_get_temp_dir() . '/wge-test-static-' . bin2hex(random_bytes(4));
mkdir($v2Files);
file_put_contents($v2Files . '/sitemap.xml', "<urlset/>\n");
check(\WebGenEngine\Server\StaticFiles::read($v2Files, 'sitemap.xml') === null && \WebGenEngine\Server\StaticFiles::read($v2Files, 'sitemap.xml', ['xml' => 'application/xml; charset=utf-8']) === ['application/xml; charset=utf-8', "<urlset/>\n"], 'an .xml is given out where it is asked for only');
removeTree($v2Files);

// ------------------------------------------------------- part 22: a card's button, a list's links in a new tab (data.md §9.13)

$lkDecl = ['version' => 1, 'types' => [
    ['id' => 'festival', 'label' => '合成の祭', 'title' => 'name', 'page' => 'links.html', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true, 'translate' => true],
        ['name' => 'area', 'label' => '地域', 'type' => 'choice', 'values' => ['北', '南']],
        ['name' => 'place', 'label' => '会場', 'type' => 'text'],
        ['name' => 'site', 'label' => '公式サイト', 'type' => 'url'],
        ['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image'],
    ], 'card' => ['meta' => ['place', 'site'], 'button' => 'site'], 'table' => ['name', 'site'], 'logo' => ['image' => 'logo', 'url' => 'site'],
        'i18n' => ['en' => ['fields' => ['site' => ['label' => 'Official Website']]]]],
    ['id' => 'slot', 'label' => '合成の枠', 'title' => 'title', 'fields' => [
        ['name' => 'title', 'label' => '題', 'type' => 'text', 'required' => true],
        ['name' => 'fest', 'label' => '祭', 'type' => 'ref', 'to' => 'festival'],
        ['name' => 'more', 'label' => '詳しく', 'type' => 'url'],
    ], 'table' => ['title', 'fest', 'more']],
]];
// The button is an address field's, one of them; the declaration says nothing else new.
$lkKey = static function (array $card) use ($lkDecl): ?string {
    $decl = $lkDecl;
    $decl['types'][0]['card'] = $card;
    try {
        Data::fromDeclaration($decl);
        return null;
    } catch (DataError $e) {
        return $e->key;
    }
};
check($lkKey(['button' => 'site']) === null && $lkKey(['button' => 'place']) === 'types[0].card.button' && $lkKey(['button' => ['site']]) === 'types[0].card.button' && $lkKey(['buttons' => 'site']) === 'types[0].card.buttons', 'a card\'s button is one url field: ' . json_encode([$lkKey(['button' => 'place']), $lkKey(['button' => ['site']])]));

$lkDir = sys_get_temp_dir() . '/wge-test-links-' . bin2hex(random_bytes(4));
mkdir($lkDir);
$lkClock = 9_000_000;
$lk = new Api(TestDb::open('sqlite::memory:'), $lkDir, $format, $renderer, static function () use (&$lkClock): int {
    return $lkClock += 1000;
}, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema, ['ja', 'en']), data: Data::fromDeclaration($lkDecl));
$lkp = static fn (string $path, array $body): array => $lk->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lkr = static fn (string $path): string => (string) @file_get_contents($lkDir . '/' . $path);
foreach ([
    'data-festival-a' => ['v' => 1, 'fields' => ['name' => '合成祭', 'area' => '北', 'place' => '合成キャンパス', 'site' => 'https://a.example/', 'logo' => '../media/0123456789abcdef.png'], 'tr' => ['en' => ['name' => 'Synthetic Fest']]],
    'data-festival-b' => ['v' => 1, 'fields' => ['name' => '試験祭', 'area' => '南', 'site' => '/apply.html']],
    'data-festival-c' => ['v' => 1, 'fields' => ['name' => '空祭', 'area' => '南']],
    'data-slot-x' => ['v' => 1, 'fields' => ['title' => '合成の開会', 'fest' => 'a', 'more' => 'https://more.example/x']],
] as $id => $content) {
    $lkp("/api/pages/{$id}/load", ['initialSource' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", 'create' => true]);
    $lkp("/api/pages/{$id}/publish", ['revision' => 0]);
}
$lkSource = "<Section>\n  <Collection type=\"festival\" />\n  <Collection type=\"festival\" group=\"area\" target=\"_blank\" />\n  <Collection type=\"festival\" view=\"logos\" target=\"_blank\" />\n  <Collection type=\"festival\" view=\"logos\" />\n  <Collection type=\"festival\" view=\"table\" target=\"_blank\" />\n  <Collection type=\"festival\" view=\"table\" />\n</Section>\n";
foreach ([
    ['links', ['title' => 'links', 'path' => 'links.html'], $lkSource],
    ['en-links', ['title' => 'Links', 'path' => 'en/links.html', 'lang' => 'en', 'of' => 'links'], $lkSource],
    ['tt', ['title' => 'tt', 'path' => 'timetable.html'], "<Collection type=\"slot\" view=\"table\" target=\"_blank\" />\n"],
] as [$id, $meta, $source]) {
    $lkp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => $meta]);
    $lkp("/api/pages/{$id}/publish", ['revision' => 0]);
}
$links = $lkr('links.html');
$enLinks = $lkr('en/links.html');
$tab = ' target="_blank" rel="noopener"';
// The button: at the card's foot, named by the title and the field's label; none without an address.
check(str_contains($listIn($links, 0), "            <dl class=\"wge-card-meta\">\n              <div><dt>会場</dt><dd>合成キャンパス</dd></div>\n              <div><dt>公式サイト</dt><dd><a href=\"https://a.example/\">https://a.example/</a></dd></div>\n            </dl>\n            <p class=\"wge-card-action\"><a class=\"wge-button wge-variant-secondary wge-button-width-full\" href=\"https://a.example/\">合成祭 公式サイト</a></p>\n          </div>"), 'a card ends with its button, after the rest: ' . $listIn($links, 0));
check(str_contains($listIn($links, 0), '<p class="wge-card-action"><a class="wge-button wge-variant-secondary wge-button-width-full" href="apply.html">試験祭 公式サイト</a></p>') && substr_count($listIn($links, 0), 'wge-card-action') === 2, 'an address from the site\'s root is relative to the page, and a thing without an address has no button');
check(str_contains($listIn($enLinks, 0), '>Synthetic Fest Official Website</a></p>') && str_contains($listIn($enLinks, 0), '>試験祭 Official Website</a></p>'), 'on the English page, the title\'s translation and the label\'s, else as written');
// In a new tab: the address links of the cards, logos and tables, never the links within the site.
check(str_contains($listIn($links, 1), '<dd><a href="https://a.example/"' . $tab . '>https://a.example/</a></dd>') && str_contains($listIn($links, 1), 'href="https://a.example/"' . $tab . '>合成祭 公式サイト</a>') && str_contains($listIn($links, 1), '<a href="#festival--1">') && !str_contains($listIn($links, 1), '#festival--1"' . $tab), 'a list in a new tab: the address and the button, not the links to its groups');
check(str_contains($listIn($links, 2), '<a class="wge-logo-link" href="https://a.example/"' . $tab . '><img') && str_contains($listIn($links, 2), '<a class="wge-logo-link" href="apply.html"' . $tab . '>') && str_contains($listIn($links, 2), '<span class="wge-logo-link">空祭</span>'), 'the logos with an address open in a new tab; one without stays a frame');
check(str_contains($listIn($links, 4), '<td><a href="https://a.example/"' . $tab . '>https://a.example/</a></td>'), 'and a table\'s address cells');
check(str_replace($tab, '', $listIn($links, 2)) === $listIn($links, 3) && str_replace($tab, '', $listIn($links, 4)) === $listIn($links, 5) && !str_contains($listIn($links, 0) . $listIn($links, 3) . $listIn($links, 5), 'target='), 'without it, the same list but for the attribute, as before');
$tt = $lkr('timetable.html');
check(str_contains($tt, '<td><a href="links.html#a">合成祭</a></td>') && str_contains($tt, '<td><a href="https://more.example/x"' . $tab . '>https://more.example/x</a></td>'), 'a link to a thing of the site stays in the tab, its address field does not: ' . $listIn($tt, 0));
check(!str_contains($links, ' target="_blank" rel="noopener" target') && substr_count($links, 'target="_blank"') === substr_count($links, 'rel="noopener"') && !str_contains($links . $tt, ' target="_blank">'), 'target and rel go together');
$lk = null;
removeTree($lkDir);

// ------------------------------------------------------- part 23: an image field's longer side (data.md §9.14)

// The shared cases (fixtures/data.json maxSides), whose maxSide data-core.mjs's maxSideOf reads.
$sideOf = static fn (array $field): array => ['version' => 1, 'types' => [['id' => 'sponsor', 'label' => '協賛', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], $field]]]];
foreach ($dataFixture['maxSides']['cases'] as $c) {
    try {
        $given = Data::fromDeclaration($sideOf($c['field']))->forEditor()[0]['fields'][1];
        check($c['error'] === null && $given === $c['editor'], "data.json maxSides: {$c['name']}: " . json_encode($given, JSON_UNESCAPED_UNICODE));
    } catch (DataError $e) {
        check($e->key === $c['error'], "data.json maxSides: {$c['name']}: refused at {$e->key}");
    }
}
// What JSON.parse cannot tell from an integer (so not in the shared cases): written with a point, or 1e3.
foreach (['600.0' => 600.0, '1e3' => 1e3] as $what => $side) {
    try {
        Data::fromDeclaration($sideOf(['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image', 'maxSide' => $side]));
        check(false, "types.json: maxSide {$what} is refused");
    } catch (DataError $e) {
        check($e->key === 'types[0].fields[1].maxSide', "types.json: maxSide {$what} is refused at {$e->key}");
    }
}
// The editor gets it through ping; a declaration without one is given as before.
$sideDir = sys_get_temp_dir() . '/wge-test-side-' . bin2hex(random_bytes(4));
mkdir($sideDir);
$sideApi = new Api(TestDb::open('sqlite::memory:'), $sideDir, $format, $renderer, site: new Site('合成の祭', $schema), data: Data::fromDeclaration($sideOf(['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image', 'maxSide' => 600])));
[$status, $body] = $sideApi->handle('GET', '/api/ping', '', []);
check($status === 200 && ($body['types'][0]['fields'][1] ?? null) === ['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image', 'required' => false, 'maxSide' => 600], 'ping gives the editor an image field\'s maxSide: ' . json_encode($body['types'] ?? null, JSON_UNESCAPED_UNICODE));
$sideNone = Data::fromDeclaration($sideOf(['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image']))->forEditor();
check($sideNone[0]['fields'][1] === ['name' => 'logo', 'label' => 'ロゴ', 'type' => 'image', 'required' => false], 'without maxSide, an image field is given as before: ' . json_encode($sideNone, JSON_UNESCAPED_UNICODE));
$sideApi = null;
removeTree($sideDir);

// ------------------------------------------------------- part 24: structured data (rendering.md §5.1)

// The items of a page's structured data, read as JSON.
$ldOf = static function (string $html): array {
    preg_match_all('#^<script type="application/ld\+json">(.*)</script>$#m', $html, $m);
    return array_map(static fn (string $j): array => json_decode($j, true, 512, JSON_THROW_ON_ERROR), $m[1]);
};
// A blog alone at the site's URL: its contents page is the site's top (WebSite), each post a
// BlogPosting with the way back to the contents. The clock: 10:00 in the site's time zone (Asia/Tokyo,
// the default), a second a request. Synthetic names only.
$sdDir = sys_get_temp_dir() . '/wge-test-sd-' . bin2hex(random_bytes(4));
mkdir($sdDir);
$sdClock = (new DateTimeImmutable('2026-12-11T10:00:00+09:00'))->getTimestamp() * 1000;
$sdNow = static function () use (&$sdClock): int {
    return $sdClock += 1000;
};
$sdDb = TestDb::open('sqlite::memory:');
$sd = new Api($sdDb, $sdDir, $format, $renderer, $sdNow, siteUrl: 'https://blog.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://blog.example/'));
$sdp = static fn (string $path, array $body): array => $sd->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$sdr = static fn (string $path): string => (string) @file_get_contents($sdDir . '/' . $path);
$sdPublish = static function (string $id, string $title, string $date, string $description = '') use ($sdp): void {
    $sdp("/api/pages/{$id}/load", ['initialSource' => "<Text>合成の本文</Text>\n", 'meta' => ['title' => $title, 'date' => $date]]);
    $sdp("/api/pages/{$id}/meta", ['title' => $title, 'date' => $date, 'description' => $description]);
    $sdp("/api/pages/{$id}/publish", ['revision' => 0]);
};
$sdPublish('20261211-aaaa', '合成の記事 </script><!-- &', '2026-12-11', '合成の説明');
$a = $sdr('20261211-aaaa/index.html');
check(str_contains($a, "<meta name=\"twitter:card\" content=\"summary\">\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"BlogPosting\",\"headline\":\"合成の記事 \\u003c/script\\u003e\\u003c!-- \\u0026\",\"description\":\"合成の説明\",\"datePublished\":\"2026-12-11\",\"inLanguage\":\"ja\",\"url\":\"https://blog.example/20261211-aaaa/\",\"author\":{\"@type\":\"Organization\",\"name\":\"合成の日記\",\"url\":\"https://blog.example/\"},\"publisher\":{\"@type\":\"Organization\",\"name\":\"合成の日記\",\"url\":\"https://blog.example/\"}}</script>\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"BreadcrumbList\",\"itemListElement\":[{\"@type\":\"ListItem\",\"position\":1,\"name\":\"合成の日記\",\"item\":\"https://blog.example/\"},{\"@type\":\"ListItem\",\"position\":2,\"name\":\"合成の記事 \\u003c/script\\u003e\\u003c!-- \\u0026\",\"item\":\"https://blog.example/20261211-aaaa/\"}]}</script>\n<link rel=\"stylesheet\" href=\"../style.css\">"), 'a post published the day it is dated: its date only, the title escaped so that it ends nothing, and the way back to the contents: ' . $a);
check(substr_count($a, '</script>') === 2 && str_contains($a, "<main class=\"wge-page\">\n<div class=\"wge-post-head\">") && str_contains($a, '<title>合成の記事 &lt;/script&gt;&lt;!-- &amp; – 合成の日記</title>'), 'the post\'s frame is in its place, and no value closed a script');
check(($ldOf($sdr('index.html'))) === [['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => '合成の日記', 'url' => 'https://blog.example/', 'inLanguage' => 'ja']], 'the contents page of a blog alone is the site\'s top page: ' . $sdr('index.html'));
// Another post, dated earlier: published on a later day, it says when. The first one is written again
// (the posts on either side changed) and says the same.
$sdPublish('20261201-bbbb', '合成の前の記事', '2026-12-01');
$bAt = (new DateTimeImmutable('@' . intdiv($sdClock, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i:sP');
check(($ldOf($sdr('20261201-bbbb/index.html'))[0]['dateModified'] ?? null) === $bAt && ($ldOf($sdr('20261201-bbbb/index.html'))[0]['datePublished'] ?? null) === '2026-12-01' && str_starts_with($bAt, '2026-12-11T10:00:'), 'a post published on a later day than its date says when, in the site\'s time zone: ' . $bAt);
$aLines = static fn (string $html): string => implode("\n", preg_grep('#^<script type="application/ld\+json">#', explode("\n", $html)));
check($aLines($sdr('20261211-aaaa/index.html')) === $aLines($a) && str_contains($sdr('20261211-aaaa/index.html'), '20261201-bbbb'), 'the first post, written again with the other beside it, says the same');
// Dated ahead: its date only.
$sdPublish('20261231-cccc', '合成の先の記事', '2026-12-31');
check(!array_key_exists('dateModified', $ldOf($sdr('20261231-cccc/index.html'))[0] ?? []) && ($ldOf($sdr('20261231-cccc/index.html'))[0]['datePublished'] ?? null) === '2026-12-31', 'a post dated ahead says its date only');
// Two days on, the first post published again: it says when.
$sdClock += 2 * 86_400_000;
[, $sdState] = $sdp('/api/pages/20261211-aaaa/draft', ['source' => "<Text>合成の直した本文</Text>\n", 'baseRevision' => 0]);
$sdp('/api/pages/20261211-aaaa/publish', ['revision' => $sdState['draft']['revision']]);
check(str_starts_with((string) ($ldOf($sdr('20261211-aaaa/index.html'))[0]['dateModified'] ?? ''), '2026-12-13T10:00:'), 'published again on a later day, the post says when: ' . $aLines($sdr('20261211-aaaa/index.html')));
check(($ldOf($sdr('20261201-bbbb/index.html'))[0]['dateModified'] ?? null) === $bAt, 'the other post, written again beside it, still says when it was published');
// Written again however many times (--rebuild): the same bytes.
$sdBefore = [$sdr('index.html'), $sdr('20261211-aaaa/index.html'), $sdr('20261201-bbbb/index.html'), $sdr('20261231-cccc/index.html')];
$sdClock += 86_400_000;
$sd->rebuildSite();
check([$sdr('index.html'), $sdr('20261211-aaaa/index.html'), $sdr('20261201-bbbb/index.html'), $sdr('20261231-cccc/index.html')] === $sdBefore, 'written again a day later, every page is the same');
// Not for search engines (an edition being prepared, editions.md §5): none.
$sdHidden = new Api($sdDb, $sdDir, $format, $renderer, $sdNow, siteUrl: 'https://blog.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://blog.example/', noindex: true), noindex: true);
$sdHidden->rebuildSite();
check(!str_contains($sdr('index.html') . $sdr('20261211-aaaa/index.html'), 'application/ld+json') && str_contains($sdr('20261211-aaaa/index.html'), '<meta name="robots" content="noindex, nofollow">'), 'with noindex, no page says anything');
// Without the site's URL (the development server): none, as before.
$sdBare = new Api($sdDb, $sdDir, $format, $renderer, $sdNow, blog: new Blog('合成の日記', $format, $renderer));
$sdBare->rebuildSite();
check(!str_contains($sdr('index.html') . $sdr('20261211-aaaa/index.html'), 'application/ld+json') && !str_contains($sdr('20261211-aaaa/index.html'), 'og:'), 'without the site\'s URL, no page says anything');
$sd = $sdHidden = $sdBare = null;
removeTree($sdDir);

// Pages of no blog nor site (the first way, server.md): none, with the site's URL too.
$sdDir = sys_get_temp_dir() . '/wge-test-sd-' . bin2hex(random_bytes(4));
mkdir($sdDir);
$sdr = static fn (string $path): string => (string) @file_get_contents($sdDir . '/' . $path);
$sdPlain = new Api(TestDb::open('sqlite::memory:'), $sdDir, $format, $renderer, $sdNow, siteUrl: 'https://plain.example/');
$sdPlain->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n"]), $json);
[$status, $body] = $sdPlain->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check(str_contains($sdr('index.html'), '<link rel="canonical" href="https://plain.example/">') && !str_contains($sdr('index.html'), 'application/ld+json'), "a page of no blog nor site says nothing (it has no site name) ({$status}): " . json_encode($body, JSON_UNESCAPED_UNICODE) . $sdr('index.html'));
$sdPlain = null;
removeTree($sdDir);

// A site: its top page says it is the site's, in its language; a past edition's top page is no site's top.
$sdDir = sys_get_temp_dir() . '/wge-test-sd-' . bin2hex(random_bytes(4));
mkdir($sdDir);
$sdr = static fn (string $path): string => (string) @file_get_contents($sdDir . '/' . $path);
$sdDb = TestDb::open('sqlite::memory:');
$sdSite = new Api($sdDb, $sdDir, $format, $renderer, $sdNow, siteUrl: 'https://fest.example/', site: new Site('合成の祭 "2026"', $schema));
$sdSite->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => "<Text>合成</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']], JSON_UNESCAPED_UNICODE), $json);
[$status, $body] = $sdSite->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 0]), $json);
check($status === 200 && $ldOf($sdr('index.html')) === [['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => '合成の祭 "2026"', 'url' => 'https://fest.example/', 'inLanguage' => 'ja']] && str_contains($sdr('index.html'), '"name":"合成の祭 \"2026\""'), "a site's top page says it is the site's ({$status}): " . json_encode($body, JSON_UNESCAPED_UNICODE) . $sdr('index.html'));
$sdPast = new Api($sdDb, $sdDir, $format, $renderer, $sdNow, siteUrl: 'https://fest.example/2026/', site: new Site('合成の祭 "2026"', $schema), past: true);
$sdPast->rebuildSite();
check(str_contains($sdr('index.html'), '<link rel="canonical" href="https://fest.example/2026/">') && !str_contains($sdr('index.html'), 'application/ld+json'), 'a past edition\'s top page says nothing: ' . $sdr('index.html'));
$sdSite = $sdPast = null;
removeTree($sdDir);

// ------------------------------------------------------- part 25: no Part behind a front (nocode-plugins.md §8 の 14)
// A source with a Part reads (source-format.md §13), but behind a front the site keeps no parts of its
// own (as on a blog alone and the first way): no way in saves or publishes one (a page made, a draft, a
// publish, with a request, at a set time, by cron). A page saved with one before opens. On a site of its
// own, part 26.

require_once __DIR__ . '/Schedules.php';

$ptClock = 1_765_400_000_000;
$ptNow = static function () use (&$ptClock): int {
    return $ptClock;
};
$ptPart = "<Section>\n  <Part name=\"staff-card\">\n    <Fill slot=\"name\">合成 花子</Fill>\n  </Part>\n</Section>\n";
$ptPlain = "<Section>\n  <Heading level=\"1\">合成のお店</Heading>\n</Section>\n";
$ptClosed = static fn (array $r, string $words): bool => $r[0] === 422 && ($r[1]['reason'] ?? '') === 'part-closed' && str_contains($r[1]['message'] ?? '', '共通パーツ') && str_contains($r[1]['message'], $words);
foreach (['behind a front' => true] as $ptWhere => $ptFront) {
    $ptDir = sys_get_temp_dir() . '/wge-test-pt-' . bin2hex(random_bytes(4));
    $ptDb = TestDb::open('sqlite::memory:');
    $ptSchedules = new \WebGenEngine\Server\Schedules($ptDb);
    $ptApi = new Api($ptDb, $ptDir, $format, $renderer, $ptNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), schedules: $ptSchedules, noForms: $ptFront);
    $ptCall = static fn (string $path, array $body): array => $ptApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $ptRevision = static fn (string $id): ?int => ($r = $ptDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn()) === false ? null : (int) $r;
    check($ptClosed($ptCall('/api/pages/p1/load', ['initialSource' => $ptPart, 'meta' => ['title' => '合成', 'path' => 'p1.html']]), '保存') && $ptRevision('p1') === null, "{$ptWhere}, a new page with a Part is not made (422 part-closed, with the words to show)");
    check($ptCall('/api/pages/p1/load', ['initialSource' => $ptPlain, 'meta' => ['title' => '合成', 'path' => 'p1.html']])[0] === 200, "{$ptWhere}, one without is made");
    check($ptClosed($ptCall('/api/pages/p1/draft', ['source' => $ptPart, 'baseRevision' => 0]), '保存') && $ptRevision('p1') === 0, "{$ptWhere}, a draft with a Part is not saved");
    check($ptCall('/api/pages/p1/draft', ['source' => "<Section>\n  <!-- <Part name=\"x\" /> はまだ -->\n  <Text>&lt;Part name=\"x\" /&gt; と書いた文</Text>\n</Section>\n", 'baseRevision' => 0])[0] === 200, "{$ptWhere}, a comment and words that only read like a Part are saved");
    // Saved with one before (as by the server before this): it opens as it is, and is published by no way.
    (new PageStore($ptDb, 'p2', $ptNow))->load($ptPart);
    [$status, $reply] = $ptCall('/api/pages/p2/load', ['initialSource' => '']);
    check($status === 200 && ($reply['draft']['source'] ?? null) === $ptPart, "{$ptWhere}, a page saved with a Part before opens as it is");
    check($ptClosed($ptCall('/api/pages/p2/publish', ['revision' => 0]), '公開') && $ptDb->query("SELECT published FROM pages WHERE id = 'p2'")->fetchColumn() === null, "{$ptWhere}, its draft is not published");
    check($ptClosed($ptCall('/api/pages/p2/schedule', ['revision' => 0, 'at' => $ptSchedules->local($ptClock + 7_200_000)]), '公開') && !\WebGenEngine\Server\Schedules::has($ptDb, 'p2'), "{$ptWhere}, nor set to be published at a time");
    [$status, $reply] = $ptCall('/api/pages/p2/request', ['revision' => 0, 'note' => '']);
    check($status === 200 && is_int($reply['review']['id'] ?? null) && $ptClosed($ptCall('/api/pages/p2/publish', ['request' => $reply['review']['id'], 'revision' => 0]), '公開'), "{$ptWhere}, nor published with a request for it");
    // A schedule made before: cron leaves it failed, unpublished.
    $ptSchedules->set('p2', $ptClock + 3_600_000, 0, $ptPart, $ptClock);
    $ptClock += 2 * 3_600_000;
    $ptDone = $ptApi->publishDue(5);
    check(($ptDone[0]['reason'] ?? '') === 'part-closed' && $ptDb->query("SELECT published FROM pages WHERE id = 'p2'")->fetchColumn() === null && $ptDb->query("SELECT failed FROM schedules WHERE page = 'p2'")->fetchColumn() === 'part-closed', "{$ptWhere}, nor at its time by cron (part-closed)");
    // A part's own id is no way in there: not found, as before.
    check($ptCall('/api/pages/part-staff-card/load', ['initialSource' => "<Text slot=\"name\">名前</Text>\n"])[0] === 404, "{$ptWhere}, a part's id is not found");
    $ptApi = null;
    // Nothing was published, so nothing may have been written.
    if (is_dir($ptDir)) {
        removeTree($ptDir);
    }
}

// ------------------------------------------------------- part 26: a site's own parts (nocode-plugins.md §2.4–§2.6, §7 ②)
// Parts people make, kept as pages part-<name>: checked against a definition's rules when saved and
// published; a page names one with <Part> and is published with it expanded, its pictures and links
// made relative as the page's own; publishing the part writes every page again (a Fill that no longer
// fits keeps the part's content); one in use is neither deleted nor taken off the site; a site that
// makes none answers and keeps its database as before.

$pcClock = 1_765_400_000_000;
$pcNow = static function () use (&$pcClock): int {
    return $pcClock;
};
$pcDir = sys_get_temp_dir() . '/wge-test-pc-' . bin2hex(random_bytes(4));
$pcDb = TestDb::open('sqlite::memory:');
$pcSchedules = new \WebGenEngine\Server\Schedules($pcDb);
$pcApi = new Api($pcDb, $pcDir, $format, $renderer, $pcNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), schedules: $pcSchedules);
$pc = static fn (string $path, array $body): array => $pcApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$pcFile = static fn (string $path): string => (string) @file_get_contents($pcDir . '/' . $path);
$pcTable = static fn (string $name): bool => $pcDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$name}'")->fetchColumn() !== false;
$pcRevision = static fn (string $id): int => (int) $pcDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn();
$pcLive = static fn (string $id): ?int => ($v = $pcDb->query("SELECT published FROM pages WHERE id = '{$id}'")->fetchColumn()) === null || $v === false ? null : (int) $v;
$pcRefused = static fn (array $r, string $code, ?int $line = null, ?int $column = null): bool => $r[0] === 422 && ($r[1]['reason'] ?? null) === $code && ($r[1]['code'] ?? null) === $code
    && ($line === null || (($r[1]['line'] ?? null) === $line && ($r[1]['column'] ?? null) === $column)) && is_string($r[1]['message'] ?? null) && $r[1]['message'] !== '';

// A site that makes no part: as before.
check($pc('/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n"])[0] === 200 && $pc('/api/pages/top/publish', ['revision' => 0])[0] === 200, 'a site of no part publishes its page');
[$status, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
check($status === 200 && !array_key_exists('userParts', $reply) && !$pcTable('part_meta'), 'a site of no part answers as before (no userParts) and has no part_meta');

// The names a part may not take: the header's and footer's (each language's too) and the layouts'. A
// site without a blog has no layout of posts (not found); its pages' layouts are layouts, held to
// their rules (part 28), not parts one makes.
foreach (['part-post', 'part-posts', 'part-header-x', 'part-footer-en', 'part-page-en', 'part-front-en'] as $id) {
    check($pc("/api/pages/{$id}/load", ['initialSource' => "<Text>x</Text>\n"])[0] === 404, "{$id} is not a part one makes (not found)");
}
foreach (['part-page', 'part-front'] as $id) {
    check($pcRefused($pc("/api/pages/{$id}/load", ['initialSource' => "<Text>x</Text>\n"]), 'template-missing', 1, 1), "{$id} is a layout, not a part one makes (held to a layout's rules)");
}
// A definition's rules (nocode-plugins.md §2.4), with their places; nothing is made.
check($pcRefused($pc('/api/pages/part-bad/load', ['initialSource' => "<Stack>\n  <Heading level=\"1\">題</Heading>\n</Stack>\n"]), 'part-heading1', 2, 3), 'a part with a first heading is not made');
check($pcRefused($pc('/api/pages/part-bad/load', ['initialSource' => "<Stack>\n  <Text slot=\"a\">x</Text>\n  <Text slot=\"a\">y</Text>\n</Stack>\n"]), 'part-slot-twice', 3, 3), 'nor one with a slot twice');
check($pcRefused($pc('/api/pages/part-bad/load', ['initialSource' => '']), 'part-empty', 1, 1), 'nor an empty one');
check($pcRefused($pc('/api/pages/part-bad/load', ['initialSource' => "<Part name=\"x\" />\n"]), 'part-nested', 1, 1), 'nor one with a part in it');
check($pcRefused($pc('/api/pages/part-bad/load', ['initialSource' => "<Form name=\"f\">\n  <Submit>送る</Submit>\n</Form>\n"]), 'part-form', 1, 1) && !$pcTable('part_meta'), 'nor one with a form; and nothing was made');
check(($pc('/api/pages/part-bad/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['label' => '']])[1]['field'] ?? null) === 'label', 'a part\'s name to show must be one');

// The part, with its names.
$pcCard = "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"\" slot=\"photo\" />\n  <Heading level=\"3\" slot=\"name\">お名前</Heading>\n  <Text tone=\"muted\" slot=\"role\">役割</Text>\n  <Button href=\"/contact\">お問い合わせ</Button>\n</Stack>\n";
$pcSlots = [['name' => 'photo', 'label' => '写真'], ['name' => 'name', 'label' => '名前'], ['name' => 'role', 'label' => '役割']];
[$status, $reply] = $pc('/api/pages/part-staff-card/load', ['initialSource' => $pcCard, 'meta' => ['label' => 'スタッフ紹介のカード', 'slots' => $pcSlots]]);
check($status === 200 && ($reply['meta'] ?? null) === ['label' => 'スタッフ紹介のカード', 'slots' => $pcSlots] && $pcTable('part_meta'), 'a part is made with its names (part_meta made with it)');
[$status, $reply] = $pc('/api/pages/part-staff-card/meta', ['label' => 'スタッフのカード', 'slots' => $pcSlots]);
check($status === 200 && ($reply['meta']['label'] ?? null) === 'スタッフのカード', 'its names are changed');
check(($pc('/api/pages/part-staff-card/meta', ['label' => 'x', 'slots' => [['name' => 'A', 'label' => 'a']]])[1]['field'] ?? null) === 'slots', 'a slot\'s name is one a source writes');
// The names to show hold to a plugin's words (Plugins::wordsProblem; the review of E3b, L-1): nothing that
// turns or hides the words around it, no C1, no line separator, something to see. A name the part has
// already (kept from before this rule) is taken again as it is, so that its slots can still be renamed.
foreach (["\u{202E}カード", "カ\u{200B}ード", "\u{0085}カード", "カ\u{2028}ード", "\u{2066}カード\u{2069}", "\u{FEFF}", "\u{2800}"] as $pcBad) {
    check(($pc('/api/pages/part-staff-card/meta', ['label' => $pcBad, 'slots' => $pcSlots])[1]['field'] ?? null) === 'label', 'a name to show ' . json_encode($pcBad) . ' is refused');
}
check(($pc('/api/pages/part-staff-card/meta', ['label' => 'スタッフのカード', 'slots' => [['name' => 'photo', 'label' => "写\u{202E}真"]]])[1]['field'] ?? null) === 'slots', 'a slot\'s name to show too');
check(($pc('/api/pages/part-new/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['label' => "\u{202E}新しい"]])[1]['field'] ?? null) === 'label', 'and a new part\'s');
$pcDb->prepare('UPDATE part_meta SET label = ?, slots = ? WHERE id = ?')->execute(["\u{202E}前からの名前", json_encode([['name' => 'photo', 'label' => "写\u{200B}真"]], JSON_UNESCAPED_UNICODE), 'part-staff-card']);
[$status, $reply] = $pc('/api/pages/part-staff-card/meta', ['label' => "\u{202E}前からの名前", 'slots' => [['name' => 'photo', 'label' => "写\u{200B}真"], ['name' => 'name', 'label' => '名前']]]);
check($status === 200 && ($reply['meta']['label'] ?? null) === "\u{202E}前からの名前", 'names kept from before are taken again as they are: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
check(($pc('/api/pages/part-staff-card/meta', ['label' => "\u{202E}前からの名前", 'slots' => [['name' => 'name', 'label' => "写\u{200B}真"]]])[1]['field'] ?? null) === 'slots', 'a slot\'s kept name is its own slot\'s only');
check($pc('/api/pages/part-staff-card/meta', ['label' => 'スタッフのカード', 'slots' => $pcSlots])[0] === 200, 'and changed to a name of the rule');
check($pcRefused($pc('/api/pages/part-staff-card/draft', ['source' => "<Heading level=\"1\">題</Heading>\n", 'baseRevision' => 0]), 'part-heading1', 1, 1) && $pcRevision('part-staff-card') === 0, 'a draft against the rules is not saved');
[$status, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
check(!in_array('part-staff-card', array_column($reply['pages'], 'id'), true) && ($reply['userParts'][0]['id'] ?? null) === 'part-staff-card' && $reply['userParts'][0]['published'] === false && $reply['userParts'][0]['uses'] === 0, 'it is listed apart from the pages, not published, used by none');

// A page marks no slot (it is a definition's), saved or not.
check($pcRefused($pc('/api/pages/lead/load', ['initialSource' => "<Section>\n  <Text slot=\"lead\">はじめに</Text>\n</Section>\n", 'meta' => ['title' => '前書き', 'path' => 'lead.html']]), 'part-slot', 2, 3), 'a page with a slot is not made');

// A page names the part: saved before the part is published, published only once it is.
$pcPage = "<Section>\n  <Part name=\"staff-card\">\n    <Fill slot=\"name\">合成 花子</Fill>\n    <Fill slot=\"role\">店長</Fill>\n  </Part>\n</Section>\n";
check($pc('/api/pages/staff/load', ['initialSource' => $pcPage, 'meta' => ['title' => 'スタッフ', 'path' => 'about/team/staff.html']])[0] === 200, 'a page naming a part is saved before the part is published');
[$status, $reply] = $pc('/api/pages/staff/publish', ['revision' => 0]);
check($pcRefused([$status, $reply], 'part-unpublished', 2, 3) && ($reply['part'] ?? null) === 'staff-card' && str_contains($reply['message'], 'スタッフのカード') && $pcLive('staff') === null, 'its publish is refused while the part is not published (part-unpublished, with the part\'s name to show)');
check($pcRefused($pc('/api/pages/staff/schedule', ['revision' => 0, 'at' => $pcSchedules->local($pcClock + 7_200_000)]), 'part-unpublished', 2, 3), 'nor is it set to be published at a time');
[$status, $reply] = $pc('/api/pages/staff/request', ['revision' => 0, 'note' => '']);
check($status === 200 && $pcRefused($pc('/api/pages/staff/publish', ['request' => $reply['review']['id'] ?? 0, 'revision' => 0]), 'part-unpublished', 2, 3) && $pcDb->query("SELECT state FROM review_requests WHERE page = 'staff'")->fetchColumn() === 'open', 'nor published with a request for it, which stays open');
check($pc('/api/pages/stray/load', ['initialSource' => "<Part name=\"nothing\" />\n", 'meta' => ['title' => '迷子', 'path' => 'stray.html']])[0] === 200 && $pcRefused($pc('/api/pages/stray/publish', ['revision' => 0]), 'part-missing', 1, 1), 'a page naming no part there is refused (part-missing)');
check($pc('/api/pages/part-staff-card/publish', ['revision' => 0])[0] === 200, 'the part is published');
[$status, $reply] = $pc('/api/pages/staff/publish', ['revision' => 0]);
$pcHtml = $pcFile('about/team/staff.html');
check($status === 200 && str_contains($pcHtml, '<h3 class="wge-heading">合成 花子</h3>') && str_contains($pcHtml, '<p class="wge-text wge-tone-muted">店長</p>') && str_contains($pcHtml, 'src="../../media/0123456789abcdef.png"') && str_contains($pcHtml, 'href="../../contact"'), "then the page is published with the part in it, its addresses as the page's ({$status}): " . json_encode($reply, JSON_UNESCAPED_UNICODE));
check(!str_contains($pcHtml, 'slot') && !str_contains($pcHtml, 'Part') && !str_contains($pcHtml, 'Fill'), 'nothing of the part shows in the page');
check($pc('/api/pages/p0/load', ['initialSource' => "<Part name=\"staff-card\" />\n", 'meta' => ['title' => '浅い', 'path' => 'p0.html']])[0] === 200 && $pc('/api/pages/p0/publish', ['revision' => 0])[0] === 200
    && str_contains($pcFile('p0.html'), 'src="media/0123456789abcdef.png"') && str_contains($pcFile('p0.html'), 'href="contact"') && str_contains($pcFile('p0.html'), '<h3 class="wge-heading">お名前</h3>'), 'at the site\'s root, the same part\'s addresses as that page\'s, its slots as the part has them');
// A menu in a part marks the page it is on, as one in the page would (the page's menus are looked at expanded).
$pc('/api/pages/part-menu/load', ['initialSource' => "<Nav current=\"auto\">\n  <NavLink href=\"/nav0.html\">ここ</NavLink>\n  <NavLink href=\"/p0.html\">浅い</NavLink>\n</Nav>\n"]);
$pc('/api/pages/part-menu/publish', ['revision' => 0]);
check($pc('/api/pages/nav0/load', ['initialSource' => "<Part name=\"menu\" />\n", 'meta' => ['title' => 'メニュー', 'path' => 'nav0.html']])[0] === 200 && $pc('/api/pages/nav0/publish', ['revision' => 0])[0] === 200
    && str_contains($pcFile('nav0.html'), 'href="nav0.html" aria-current="page"') && !str_contains($pcFile('nav0.html'), 'href="p0.html" aria-current'), 'a menu in a part marks the page it is on: ' . $pcFile('nav0.html'));
// A Fill that does not fit is refused at the publish, with its place.
$pcRev = $pc('/api/pages/staff/draft', ['source' => str_replace('<Fill slot="role">店長</Fill>', '<Fill slot="photo">写真</Fill>', $pcPage), 'baseRevision' => 0])[1]['revision'] ?? null;
[$status, $reply] = $pc('/api/pages/staff/publish', ['revision' => $pcRev]);
check($pcRefused([$status, $reply], 'part-fill', 4, 5) && ($reply['slot'] ?? null) === 'photo', 'words in a picture\'s slot are refused at the publish (part-fill, with the slot)');
$pc('/api/pages/staff/draft', ['source' => $pcPage, 'baseRevision' => $pcRev]);

// The header names it too: every page has it.
check($pc('/api/pages/part-header/load', ['initialSource' => "<Part name=\"staff-card\">\n  <Fill slot=\"name\">ヘッダーの人</Fill>\n</Part>\n"])[0] === 200 && $pc('/api/pages/part-header/publish', ['revision' => 0])[0] === 200
    && str_contains($pcFile('p0.html'), '<h3 class="wge-heading">ヘッダーの人</h3>') && str_contains($pcFile('about/team/staff.html'), '<h3 class="wge-heading">ヘッダーの人</h3>'), 'a header naming the part puts it on every page');

// Publishing the part writes the pages again, without publishing them.
$pcCard4 = str_replace(['level="3"', 'お名前'], ['level="4"', 'お名前'], $pcCard);
$pc('/api/pages/part-staff-card/draft', ['source' => $pcCard4, 'baseRevision' => 0]);
check($pc('/api/pages/part-staff-card/publish', ['revision' => 1])[0] === 200 && str_contains($pcFile('about/team/staff.html'), '<h4 class="wge-heading">合成 花子</h4>') && str_contains($pcFile('p0.html'), '<h4 class="wge-heading">お名前</h4>'), 'publishing the part writes every page with it again');
// A slot changed so that a page's Fill no longer fits: written again with the part's own content there,
// and that page's next publish is refused until its Fill is changed.
$pcRoleImage = str_replace('<Text tone="muted" slot="role">役割</Text>', '<Image src="../media/fedcba9876543210.png" alt="役割の絵" slot="role" />', $pcCard4);
$pc('/api/pages/part-staff-card/draft', ['source' => $pcRoleImage, 'baseRevision' => 1]);
// Before it is published (nocode-plugins.md §2.6, v1's A7): the pages on the site its draft would change,
// by name, and the Fills that would not fit it as it is now. Nothing is written.
$pcStaffBefore = $pcFile('about/team/staff.html');
Api::$partsParsed = 0;
[$status, $reply] = $pcApi->handle('GET', '/api/pages/part-staff-card/impact', '', $json);
check(Api::$partsParsed === 0, 'its pages name no other part: none is read, nor the part itself again for each page (the review of #204): ' . Api::$partsParsed);
$pcImpactPages = array_column($reply['pages'] ?? [], 'title', 'id');
check($status === 200 && isset($pcImpactPages['staff'], $pcImpactPages['p0'], $pcImpactPages['part-header']) && $pcImpactPages['staff'] === 'スタッフ' && !isset($pcImpactPages['draftonly'])
    && ($reply['unfit'] ?? null) === [['id' => 'staff', 'title' => 'スタッフ', 'code' => 'part-fill', 'slot' => 'role']] && $pcFile('about/team/staff.html') === $pcStaffBefore,
    'before a part is published: the pages its draft would change, and the Fill that would not fit it: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
check($pcApi->handle('GET', '/api/pages/staff/impact', '', $json)[0] === 404 && $pcApi->handle('GET', '/api/pages/part-header/impact', '', $json)[0] === 404, 'only a part people made says it (a page, a header: 404)');
check($pc('/api/pages/part-staff-card/publish', ['revision' => 2])[0] === 200 && str_contains($pcFile('about/team/staff.html'), 'src="../../media/fedcba9876543210.png"') && !str_contains($pcFile('about/team/staff.html'), '店長'), 'a Fill that no longer fits: the page is written with the part\'s own content there');
check($pcRefused($pc('/api/pages/staff/publish', ['revision' => $pcRevision('staff')]), 'part-fill', 4, 5), 'and its next publish is refused (part-fill)');
// The list of pages says so (nocode-plugins.md §2.5, v1's A8): which page, which part and slot. It says
// what the pages' last writing found, and expands none of them (the review of #204: a writer opens it).
\WebGenEngine\Source\Parts::$expanded = 0;
[, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
check(($reply['partProblems'] ?? null) === [['id' => 'staff', 'title' => 'スタッフ', 'code' => 'part-fill', 'part' => 'staff-card', 'slot' => 'role']], 'the list of pages says the page whose Fill its slot no longer takes: ' . json_encode($reply['partProblems'] ?? null, JSON_UNESCAPED_UNICODE));
check(\WebGenEngine\Source\Parts::$expanded === 0, 'and expands no page to say it: ' . \WebGenEngine\Source\Parts::$expanded);
$pc('/api/pages/part-staff-card/draft', ['source' => $pcCard4, 'baseRevision' => 2]);
check($pc('/api/pages/part-staff-card/publish', ['revision' => 3])[0] === 200 && str_contains($pcFile('about/team/staff.html'), '店長'), 'its slot back as it was, the page shows its own words again');
check(!array_key_exists('partProblems', $pcApi->handle('GET', '/api/pages', '', $json)[1]), 'and the list says nothing of it any more');
// A slot taken away: the Fills for it would not be shown (said before), on each page that has one.
$pc('/api/pages/part-staff-card/draft', ['source' => str_replace(' slot="name"', '', $pcCard4), 'baseRevision' => 3]);
[$status, $reply] = $pcApi->handle('GET', '/api/pages/part-staff-card/impact', '', $json);
$pcUnfit = array_map(static fn (array $u): string => "{$u['id']} {$u['code']} {$u['slot']}", $reply['unfit'] ?? []);
sort($pcUnfit);
check($status === 200 && $pcUnfit === ['part-header part-unused name', 'staff part-unused name'], 'a slot taken away: each page\'s Fill for it said: ' . json_encode($reply['unfit'] ?? null, JSON_UNESCAPED_UNICODE));
$pc('/api/pages/part-staff-card/draft', ['source' => $pcCard4, 'baseRevision' => 4]);

// A page whose draft only names it uses it too (not on the site).
check($pc('/api/pages/draftonly/load', ['initialSource' => "<Part name=\"staff-card\" />\n", 'meta' => ['title' => '下書きだけ', 'path' => 'draftonly.html']])[0] === 200, 'a page whose draft names the part');
// In use: neither deleted nor taken off the site; going back to a version before it is.
[$status, $reply] = $pc('/api/pages/part-staff-card/delete', []);
check($status === 409 && $reply['reason'] === 'part-in-use' && in_array('staff', array_column($reply['pages'], 'id'), true) && in_array('part-header', array_column($reply['pages'], 'id'), true), 'a part in use is not deleted (409 part-in-use, with the pages)');
[$status, $reply] = $pc('/api/pages/part-staff-card/undo-publish', ['versionId' => $pcLive('part-staff-card'), 'unpublish' => true]);
check($status === 409 && $reply['reason'] === 'part-in-use' && $pcLive('part-staff-card') !== null, 'nor taken off the site');
check($pc('/api/pages/part-staff-card/undo-publish', ['versionId' => $pcLive('part-staff-card')])[0] === 200 && str_contains($pcFile('about/team/staff.html'), 'src="../../media/fedcba9876543210.png"'), 'going back to the version before: every page with that one again');
[$status, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
$pcListed = array_column($reply['userParts'] ?? [], null, 'id')['part-staff-card'] ?? [];
check(($pcListed['published'] ?? null) === true && ($pcListed['uses'] ?? null) === 4 && ($pcListed['usesLive'] ?? null) === 3 && ($pcListed['label'] ?? null) === 'スタッフのカード' && is_string($pcListed['source'] ?? null), 'the list says how many pages use it, and how many of them on the site: ' . json_encode($pcListed, JSON_UNESCAPED_UNICODE));
// Pages naming another part too: before the part is published, that one is read once for all of them (the review of #204).
foreach (['twin1', 'twin2'] as $pcTwin) {
    $pc("/api/pages/{$pcTwin}/load", ['initialSource' => "<Part name=\"staff-card\" />\n<Part name=\"menu\" />\n", 'meta' => ['title' => $pcTwin, 'path' => "{$pcTwin}.html"]]);
    $pc("/api/pages/{$pcTwin}/publish", ['revision' => 0]);
}
Api::$partsParsed = 0;
[$status, $reply] = $pcApi->handle('GET', '/api/pages/part-staff-card/impact', '', $json);
check($status === 200 && count(array_intersect(['twin1', 'twin2'], array_column($reply['pages'] ?? [], 'id'))) === 2 && Api::$partsParsed === 1, 'another part their pages name is read once for all of them: ' . Api::$partsParsed . ' ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
// A part no page uses: taken off the site, then deleted.
$pc('/api/pages/part-spare/load', ['initialSource' => "<Text slot=\"words\">予備</Text>\n"]);
$pc('/api/pages/part-spare/publish', ['revision' => 0]);
check($pc('/api/pages/part-spare/undo-publish', ['versionId' => $pcLive('part-spare'), 'unpublish' => true])[0] === 200 && $pc('/api/pages/part-spare/delete', [])[0] === 200, 'a part no page uses is taken off the site and deleted');
$pcBin = array_column($pcApi->handle('GET', '/api/deleted-pages', '', $json)[1]['pages'] ?? [], 'title', 'id');
check(($pcBin['part-spare'] ?? null) === '共通パーツ「spare」', 'in the bin it is named by its name to show: ' . json_encode($pcBin, JSON_UNESCAPED_UNICODE));

// At its time (cron): a page naming a part not published fails, unpublished.
$pc('/api/pages/part-later/load', ['initialSource' => "<Text>あとで</Text>\n"]);
$pc('/api/pages/later/load', ['initialSource' => "<Part name=\"later\" />\n", 'meta' => ['title' => 'あとで', 'path' => 'later.html']]);
$pcSchedules->set('later', $pcClock + 3_600_000, 0, "<Part name=\"later\" />\n", $pcClock);
$pcClock += 2 * 3_600_000;
$pcDone = $pcApi->publishDue(5);
check(($pcDone[0]['reason'] ?? '') === 'part-unpublished' && $pcLive('later') === null && $pcDb->query("SELECT failed FROM schedules WHERE page = 'later'")->fetchColumn() === 'part-unpublished', 'by cron, a page naming a part not published is not published (part-unpublished)');

// Taking a page's publish back to a version that names a part no longer on the site is refused (409,
// as its publish would be); taking it off the site is not.
$pc('/api/pages/part-old/load', ['initialSource' => "<Text slot=\"words\">古い</Text>\n"]);
$pc('/api/pages/part-old/publish', ['revision' => 0]);
$pc('/api/pages/back/load', ['initialSource' => "<Part name=\"old\" />\n", 'meta' => ['title' => '戻す', 'path' => 'back.html']]);
$pc('/api/pages/back/publish', ['revision' => 0]);
$pc('/api/pages/back/draft', ['source' => "<Text>新しい</Text>\n", 'baseRevision' => 0]);
$pc('/api/pages/back/publish', ['revision' => 1]);
check($pc('/api/pages/part-old/undo-publish', ['versionId' => $pcLive('part-old'), 'unpublish' => true])[0] === 200, 'a part only an older version uses is taken off the site');
[$status, $reply] = $pc('/api/pages/back/undo-publish', ['versionId' => $pcLive('back')]);
check($status === 409 && ($reply['reason'] ?? null) === 'part-unpublished' && ($reply['part'] ?? null) === 'old' && str_contains($pcFile('back.html'), '新しい'), 'going back to a version naming it is refused (409 part-unpublished), the page as it is: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
check($pc('/api/pages/back/undo-publish', ['versionId' => $pcLive('back'), 'unpublish' => true])[0] === 200 && !is_file($pcDir . '/back.html'), 'taking the page off the site is not refused');

// A part gone meanwhile (as a plugin's turned off would be): the pages keep the files they had.
$pcBefore = $pcFile('about/team/staff.html');
$pcDb->exec("INSERT INTO deleted_pages (id, at) VALUES ('part-staff-card', 1)");
// Until the pages are written again, the list says nothing of it: it says what their last writing found.
check(!in_array('kept', array_column($pcApi->handle('GET', '/api/pages', '', $json)[1]['partProblems'] ?? [], 'code'), true), 'the part gone, the pages not written again yet: the list says nothing of it');
$pcApi->rebuildSite();
check($pcFile('about/team/staff.html') === $pcBefore && str_contains($pcBefore, '合成 花子'), 'written again with its part gone, a page keeps the file it had');
// And the list of pages says which pages kept the files they had, and why (v1's A8).
[, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
$pcKept = array_values(array_filter($reply['partProblems'] ?? [], static fn (array $p): bool => $p['code'] === 'kept'));
check(in_array(['id' => 'staff', 'title' => 'スタッフ', 'code' => 'kept', 'reason' => 'part-missing', 'part' => 'staff-card', 'slot' => null], $pcKept, true) && in_array('part-header', array_column($pcKept, 'id'), true),
    'the list of pages says the pages left as they were, the part gone: ' . json_encode($pcKept, JSON_UNESCAPED_UNICODE));
check(in_array(['id' => 'nav0', 'title' => 'メニュー', 'code' => 'kept', 'reason' => 'part-missing', 'part' => 'staff-card', 'slot' => null], $pcKept, true), 'a page whose own parts are there, its header\'s gone, is said too: its file was left as it was');
$pcDb->exec("DELETE FROM deleted_pages WHERE id = 'part-staff-card'");
$pcApi->rebuildSite();
// (Its live version is the one whose role is a picture again, since it was taken back: staff's Fill for it does not fit.)
$pcAfter = $pcApi->handle('GET', '/api/pages', '', $json)[1]['partProblems'] ?? null;
check($pcAfter === [['id' => 'staff', 'title' => 'スタッフ', 'code' => 'part-fill', 'part' => 'staff-card', 'slot' => 'role']] && str_contains($pcFile('about/team/staff.html'), 'ヘッダーの人'), 'the part back and the pages written again: the list says none kept any more: ' . json_encode($pcAfter, JSON_UNESCAPED_UNICODE));
// The review of #224 (low 1, PoC): a slot released and another made, by the editor's names, took the
// released name (text-2) again, and a draft page's Fill for it (which the impact does not read) went in
// the other block, said nowhere. The names each part published are kept, listed as usedSlots, and the
// editor's slotNamesTaken never gives one again (parts-core.test.mjs).
$pcRecall = static fn (string $a, string $b): string => "<Section>\n  <Text slot=\"text\">見出しの代わり</Text>\n  <Text{$a}>A の既定</Text>\n  <Text{$b}>B の既定</Text>\n</Section>\n";
$pc('/api/pages/part-recall/load', ['initialSource' => $pcRecall(' slot="text-2"', ''), 'meta' => ['label' => '付け直し', 'slots' => [['name' => 'text', 'label' => '文章'], ['name' => 'text-2', 'label' => '文章 2']]]]);
check($pc('/api/pages/part-recall/publish', ['revision' => 0])[0] === 200, 'a part with text-2 published');
check($pc('/api/pages/recall-draft/load', ['initialSource' => "<Part name=\"recall\">\n  <Fill slot=\"text-2\">A に入れた文</Fill>\n</Part>\n", 'meta' => ['title' => '下書きのページ', 'path' => 'recall-draft.html']])[0] === 200, 'a page filling it, left a draft');
$pc('/api/pages/part-recall/draft', ['source' => $pcRecall('', ''), 'baseRevision' => 0]);
check($pc('/api/pages/part-recall/publish', ['revision' => 1])[0] === 200, 'the slot released, published');
[, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
$pcRow = array_column($reply['userParts'] ?? [], null, 'id')['part-recall'] ?? [];
check(($pcRow['usedSlots'] ?? null) === ['text', 'text-2'] && array_column($pcRow['slots'] ?? [], 'name') === ['text', 'text-2'], 'the list keeps the name released as used (the editor never gives it again): ' . json_encode($pcRow['usedSlots'] ?? $pcRow, JSON_UNESCAPED_UNICODE));
// Past MAX_USED_SLOTS (200) a part keeps the names published last; one never published is not kept.
for ($pcRound = 0; $pcRound < 5; $pcRound++) {
    $pcClock += 1000;
    $pcMany = "<Stack>\n" . implode('', array_map(static fn (int $i): string => "  <Text slot=\"r{$pcRound}-{$i}\">x</Text>\n", range(1, 50))) . "</Stack>\n";
    $pcRev = $pcRevision('part-recall');
    $pc('/api/pages/part-recall/draft', ['source' => $pcMany, 'baseRevision' => $pcRev]);
    $pc('/api/pages/part-recall/publish', ['revision' => $pcRev + 1]);
}
$pc('/api/pages/part-recall/draft', ['source' => "<Text slot=\"never\">x</Text>\n", 'baseRevision' => $pcRevision('part-recall')]);
[, $reply] = $pcApi->handle('GET', '/api/pages', '', $json);
$pcUsed = array_column($reply['userParts'] ?? [], null, 'id')['part-recall']['usedSlots'] ?? [];
check(count($pcUsed) === 200 && in_array('r1-1', $pcUsed, true) && in_array('r4-50', $pcUsed, true) && !in_array('r0-50', $pcUsed, true) && !in_array('text-2', $pcUsed, true) && !in_array('never', $pcUsed, true),
    'past 200 the oldest go, the last published stay; a draft\'s are not kept: ' . count($pcUsed));
// A site that publishes no part keeps no such table (part 26's first check: no part_meta; nor this).
check($pcTable('part_used_slots'), 'the table is made with the first part published');
$pcApi = null;
removeTree($pcDir);

// ------------------------------------------------------- part 27: a layout's parts outside a layout (source-format.md §14.2)
// The parts that belong in a layout only (the page's place, a post's title, date, categories and
// pager, a list's heading and posts) read in any source, but a page, a post, a header or footer or a
// part's definition is no layout: no way in saves or publishes one with them (a page made, a draft, a
// publish, with a request, at a set time, by cron), on a site of its own and behind a front alike.
// Published, they would be empty boxes (the server fills them only in a layout). A page saved with one
// before opens. The parts that stand anywhere (the latest posts, the categories, a sidebar, a link to
// the blog, two columns at a ratio) are saved and published.

$ltClock = 1_765_400_000_000;
$ltNow = static function () use (&$ltClock): int {
    return $ltClock;
};
$ltDate = "<Section>\n  <Text>本文</Text>\n  <PostDate />\n</Section>\n";
$ltPlain = "<Section>\n  <Heading level=\"1\">合成のお店</Heading>\n</Section>\n";
$ltAnywhere = "<Grid columns=\"2\" sizes=\"2-1\">\n  <Text><BlogLink>ブログ</BlogLink></Text>\n  <Aside aria-label=\"補足\">\n    <RecentPosts view=\"titles\" />\n    <TermList kind=\"categories\" />\n  </Aside>\n</Grid>\n";
$ltRefused = static fn (array $r, int $line, int $column, string $words): bool => $r[0] === 422 && ($r[1]['reason'] ?? '') === 'template-only' && ($r[1]['code'] ?? '') === 'template-only'
    && ($r[1]['line'] ?? null) === $line && ($r[1]['column'] ?? null) === $column && str_contains($r[1]['message'] ?? '', 'レイアウトの中だけで使えます。') && str_contains($r[1]['message'], $words) && str_ends_with($r[1]['message'], '。');
foreach (['on a site of its own' => false, 'behind a front' => true] as $ltWhere => $ltFront) {
    $ltDir = sys_get_temp_dir() . '/wge-test-lt-' . bin2hex(random_bytes(4));
    $ltDb = TestDb::open('sqlite::memory:');
    $ltSchedules = new \WebGenEngine\Server\Schedules($ltDb);
    $ltApi = new Api($ltDb, $ltDir, $format, $renderer, $ltNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), schedules: $ltSchedules, noForms: $ltFront);
    $ltCall = static fn (string $path, array $body): array => $ltApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $ltRevision = static fn (string $id): ?int => ($r = $ltDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn()) === false ? null : (int) $r;
    $ltLive = static fn (string $id): bool => !in_array($ltDb->query("SELECT published FROM pages WHERE id = '{$id}'")->fetchColumn(), [null, false], true);
    check($ltRefused($ltCall('/api/pages/l1/load', ['initialSource' => $ltDate, 'meta' => ['title' => '合成', 'path' => 'l1.html']]), 3, 3, '保存') && $ltRevision('l1') === null, "{$ltWhere}, a new page with a post's date is not made (422 template-only, its place and the words to show)");
    check($ltCall('/api/pages/l1/load', ['initialSource' => $ltPlain, 'meta' => ['title' => '合成', 'path' => 'l1.html']])[0] === 200, "{$ltWhere}, one without is made");
    check($ltRefused($ltCall('/api/pages/l1/draft', ['source' => "<Content />\n", 'baseRevision' => 0]), 1, 1, '保存') && $ltRevision('l1') === 0, "{$ltWhere}, a draft with the page's place is not saved");
    check($ltCall('/api/pages/l1/draft', ['source' => "<Section>\n  <!-- <PostDate /> はまだ -->\n  <Text>&lt;PostDate /&gt; と書いた文</Text>\n</Section>\n", 'baseRevision' => 0])[0] === 200, "{$ltWhere}, a comment and words that only read like one are saved");
    check($ltCall('/api/pages/l3/load', ['initialSource' => $ltAnywhere, 'meta' => ['title' => '横', 'path' => 'l3.html']])[0] === 200 && $ltCall('/api/pages/l3/publish', ['revision' => 0])[0] === 200 && $ltLive('l3'), "{$ltWhere}, the parts that stand anywhere are saved and published");
    // Saved with one before (as by the server before this): it opens as it is, and is published by no way.
    (new PageStore($ltDb, 'l2', $ltNow))->load($ltDate);
    [$status, $reply] = $ltCall('/api/pages/l2/load', ['initialSource' => '']);
    check($status === 200 && ($reply['draft']['source'] ?? null) === $ltDate, "{$ltWhere}, a page saved with one before opens as it is");
    check($ltRefused($ltCall('/api/pages/l2/publish', ['revision' => 0]), 3, 3, '公開') && !$ltLive('l2'), "{$ltWhere}, its draft is not published");
    check($ltRefused($ltCall('/api/pages/l2/schedule', ['revision' => 0, 'at' => $ltSchedules->local($ltClock + 7_200_000)]), 3, 3, '公開') && !\WebGenEngine\Server\Schedules::has($ltDb, 'l2'), "{$ltWhere}, nor set to be published at a time");
    [$status, $reply] = $ltCall('/api/pages/l2/request', ['revision' => 0, 'note' => '']);
    check($status === 200 && is_int($reply['review']['id'] ?? null) && $ltRefused($ltCall('/api/pages/l2/publish', ['request' => $reply['review']['id'], 'revision' => 0]), 3, 3, '公開'), "{$ltWhere}, nor published with a request for it");
    $ltSchedules->set('l2', $ltClock + 3_600_000, 0, $ltDate, $ltClock);
    $ltClock += 2 * 3_600_000;
    $ltDone = $ltApi->publishDue(5);
    check(($ltDone[0]['reason'] ?? '') === 'template-only' && !$ltLive('l2') && $ltDb->query("SELECT failed FROM schedules WHERE page = 'l2'")->fetchColumn() === 'template-only', "{$ltWhere}, nor at its time by cron (template-only)");
    // The site's header is no layout either.
    check($ltRefused($ltCall('/api/pages/part-header/load', ['initialSource' => "<Stack>\n  <ListTitle />\n</Stack>\n"]), 2, 3, '保存'), "{$ltWhere}, a header with a list's heading is not made");
    if (!$ltFront) {
        // Nor is a part's definition (part 26: a site's own parts are made on a site of its own only).
        check($ltRefused($ltCall('/api/pages/part-sidebar/load', ['initialSource' => "<Stack>\n  <RecentPosts />\n  <PostTerms kind=\"tags\" />\n</Stack>\n"]), 3, 3, '保存'), "{$ltWhere}, a part with a post's tags is not made");
        check($ltCall('/api/pages/part-sidebar/load', ['initialSource' => "<Stack>\n  <RecentPosts />\n  <TermList kind=\"tags\" />\n</Stack>\n"])[0] === 200, "{$ltWhere}, one with the latest posts and the tags is made");
    }
    $ltApi = null;
    if (is_dir($ltDir)) {
        removeTree($ltDir);
    }
}

// ------------------------------------------------------- part 28: layouts (classic-theme-import.md §3.7, source-format.md §14)
// The frames of a site's posts, its blog's list, its pages and its top page, kept as pages part-post,
// part-posts, part-page and part-front (and part-page-en, part-front-en for another language): held to
// their kind's rules when saved and published; published, every page in their kind is written in them,
// the blog's boxes filled and the links to the blog going there; a post's title moves out of its text to
// the layout's PostTitle (a version of its own), and comes back above the date in the blog's frame when
// the layout is taken off; a page may be written without one; the pages that list the latest posts or
// the categories are written again when a post is published. A site that makes none: as before.

$lyClock = 1_765_400_000_000;
$lyNow = static function () use (&$lyClock): int {
    return $lyClock += 1000;
};
$lyDir = sys_get_temp_dir() . '/wge-test-ly-' . bin2hex(random_bytes(4));
$lyDb = TestDb::open('sqlite::memory:');
$lyRenderer = $renderer->withLayoutStyles(static fn (): bool => Api::layoutsUsed($lyDb));
$lyApi = new Api($lyDb, $lyDir, $format, $lyRenderer, $lyNow, siteUrl: 'https://example.com/', blog: new Blog('合成の便り', $format, $lyRenderer, 'https://example.com/blog/'), site: new Site('合成', $schema), schedules: new \WebGenEngine\Server\Schedules($lyDb));
$ly = static fn (string $path, array $body = []): array => $lyApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lyFile = static fn (string $path): string => (string) @file_get_contents($lyDir . '/' . $path);
$lyTable = static fn (string $name): bool => $lyDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$name}'")->fetchColumn() !== false;
$lyRev = static fn (string $id): int => (int) $lyDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn();
$lyPublish = static fn (string $id): array => $ly("/api/pages/{$id}/publish", ['revision' => $lyRev($id)]);
$lyLiveSource = static fn (string $id): ?string => (new PageStore($lyDb, $id, $lyNow))->publishedSource();
$lyRefused = static fn (array $r, string $code, int $line, int $column): bool => $r[0] === 422 && ($r[1]['reason'] ?? null) === $code && ($r[1]['line'] ?? null) === $line && ($r[1]['column'] ?? null) === $column && str_ends_with((string) ($r[1]['message'] ?? ''), '。');
$lyPost = static fn (string $title): string => "<Section padding=\"lg\" width=\"narrow\">\n  <Stack gap=\"md\">\n    <Heading level=\"1\">{$title}</Heading>\n    <Text>{$title}の本文です。</Text>\n  </Stack>\n</Section>\n";

// A site with a blog and pages, no layout yet: as before.
$ly('/api/pages/top/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">合成のトップ</Heading>\n</Section>\n"]);
$lyPublish('top');
$ly('/api/pages/about/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">私たちについて</Heading>\n  <Text>紹介の文。</Text>\n</Section>\n", 'meta' => ['title' => '紹介', 'path' => 'about.html']]);
$lyPublish('about');
$ly('/api/pages/p1/load', ['initialSource' => $lyPost('一つ目の記事'), 'meta' => ['title' => '一つ目の記事', 'date' => '2026-12-01']]);
$lyPublish('p1');
$ly('/api/pages/p2/load', ['initialSource' => $lyPost('二つ目の記事'), 'meta' => ['title' => '二つ目の記事', 'date' => '2026-12-02']]);
$lyPublish('p2');
[$status, $reply] = $lyApi->handle('GET', '/api/pages', '', $json);
check($status === 200 && !array_key_exists('layouts', $reply) && !$lyTable('page_layout') && !$lyTable('post_titles'), 'a site that makes no layout answers as before (no layouts) and has no tables of them');
check(str_contains($lyFile('blog/p1/index.html'), '<div class="wge-post-head">') && substr_count($lyFile('blog/p1/index.html'), '<h1') === 1 && !str_contains($lyFile('style.css'), '.wge-aside'), "its posts are in the blog's own frame, and its style.css has none of the layouts' rules");
// A part people made whose name starts as a layout's (part-page-top) is no layout: still none of the rules.
$ly('/api/pages/part-page-top/load', ['initialSource' => "<Text>上の帯</Text>\n"]);
check($lyPublish('part-page-top')[0] === 200 && !str_contains($lyFile('style.css'), '.wge-aside') && !Api::layoutsUsed($lyDb), "a part named part-page-top is a part, not a layout: style.css has none of the layouts' rules");

// The layouts' rules (source-format.md §14.2), with their places; nothing is saved.
check($lyRefused($ly('/api/pages/part-post/load', ['initialSource' => "<Stack>\n  <PostTitle />\n</Stack>\n"]), 'template-missing', 1, 1), "a post's layout without the page's place is not made");
check($lyRefused($ly('/api/pages/part-post/load', ['initialSource' => "<Stack>\n  <PostTitle />\n  <Content />\n  <PostList />\n</Stack>\n"]), 'template-kind', 4, 3), "nor one with a list's posts");
check($lyRefused($ly('/api/pages/part-page/load', ['initialSource' => "<Heading level=\"1\">題</Heading>\n<Content />\n"]), 'template-heading1', 1, 1), "nor a page's with a heading 1");
check($ly('/api/pages/part-post/load', ['initialSource' => "<PostTitle />\n<Content />\n", 'meta' => ['title' => 'x']])[0] === 409, 'a layout has no title (as the header)');
check($ly('/api/pages/part-page-en/load', ['initialSource' => "<Content />\n"])[0] === 404, 'a layout of a language the site does not have is not found');

// The sidebar, a part the layouts name.
$ly('/api/pages/part-sidebar/load', ['initialSource' => "<Stack gap=\"sm\">\n  <Heading level=\"2\">最近の記事</Heading>\n  <RecentPosts view=\"titles\" count=\"5\" />\n  <Text size=\"sm\"><BlogLink to=\"feed\">RSS</BlogLink></Text>\n</Stack>\n"]);
$lyPublish('part-sidebar');

// More posts: one whose heading says other words than its title, one with its title only, and a later
// draft of the second set to go out at a time.
$ly('/api/pages/p4/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">見出しは別の言葉</Heading>\n  <Text>四つ目の本文。</Text>\n</Section>\n", 'meta' => ['title' => '四つ目の記事', 'date' => '2026-11-20']]);
$lyPublish('p4');
$ly('/api/pages/p5/load', ['initialSource' => "<Section>\n  <Stack>\n    <Heading level=\"1\">題だけの記事</Heading>\n  </Stack>\n</Section>\n", 'meta' => ['title' => '題だけの記事', 'date' => '2026-11-21']]);
$lyPublish('p5');
$ly('/api/pages/p6/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">A &amp; B &lt;b&gt; &quot;q&quot;</Heading>\n  <Text>記号の題。</Text>\n</Section>\n", 'meta' => ['title' => 'A & B <b> "q"', 'date' => '2026-11-22']]);
$lyPublish('p6');
$lyP2Later = str_replace('の本文です。', 'の本文を書き直しました。', $lyPost('二つ目の記事'));
$ly('/api/pages/p2/draft', ['source' => $lyP2Later, 'baseRevision' => $lyRev('p2')]);
check($ly('/api/pages/p2/schedule', ['revision' => $lyRev('p2'), 'at' => '2025-12-20T09:00'])[0] === 200, 'a later draft of a post is set to go out at a time');

// The posts' layout: made, then published.
$lyLayout = "<Grid columns=\"2\" sizes=\"2-1\">\n  <Stack gap=\"md\">\n    <Text size=\"sm\"><BlogLink>‹ 合成の便り</BlogLink></Text>\n    <PostTitle />\n    <PostDate />\n    <Content />\n    <PostPager />\n  </Stack>\n  <Aside aria-label=\"サイドバー\">\n    <Part name=\"sidebar\" />\n  </Aside>\n</Grid>\n";
check($ly('/api/pages/part-post/load', ['initialSource' => $lyLayout])[0] === 200, "a post's layout is made");
[$status, $reply] = $lyApi->handle('GET', '/api/pages', '', $json);
check(($reply['layouts'][0]['id'] ?? null) === 'part-post' && $reply['layouts'][0]['kind'] === 'post' && $reply['layouts'][0]['published'] === false && !in_array('part-post', array_column($reply['pages'], 'id'), true), 'it is listed apart from the pages, not published');
check(str_contains($lyFile('blog/p1/index.html'), '<div class="wge-post-head">'), 'not published, it writes no post');
$lyBefore = $lyLiveSource('p1');
check($lyPublish('part-post')[0] === 200, 'it is published');
// A heading that says other words stays the post's title, PostTitle left empty: one heading 1, no words lost.
$lyP4 = $lyFile('blog/p4/index.html');
check(str_contains((string) $lyLiveSource('p4'), '<Heading level="1">見出しは別の言葉</Heading>') && str_contains($lyP4, '<h1 class="wge-heading">見出しは別の言葉</h1>') && substr_count($lyP4, '<h1') === 1 && str_contains($lyP4, "<div class=\"wge-blog-post-title\"></div>"),
    'a heading 1 saying other words than the title stays in the text, and PostTitle is left empty');
// A post of its title only: moved, its section kept, one heading 1.
check(!str_contains((string) $lyLiveSource('p5'), '<Heading') && substr_count($lyFile('blog/p5/index.html'), '<h1') === 1, 'a post of its title only has it moved too, written once');
// A title with & < > and ": its heading, written with character references, says it all the same.
check(!str_contains((string) $lyLiveSource('p6'), '<Heading') && str_contains($lyFile('blog/p6/index.html'), '<h1 class="wge-heading">A &amp; B &lt;b&gt; &quot;q&quot;</h1>') && substr_count($lyFile('blog/p6/index.html'), '<h1') === 1, 'a title with & < > and " is moved too, and written escaped');
// The later draft set to go out still goes out at its time (the moved version did not take its place),
// as it was written: its heading is left out of the page, PostTitle writing the title once.
check((string) $lyDb->query("SELECT draft_source FROM pages WHERE id = 'p2'")->fetchColumn() === $lyP2Later, 'a draft being written is left as it is');
$lyClock = 1_766_300_000_000;
$lyApi->publishDue(5);
check(str_contains($lyFile('blog/p2/index.html'), '二つ目の記事の本文を書き直しました。') && (string) $lyLiveSource('p2') === $lyP2Later && substr_count($lyFile('blog/p2/index.html'), '<h1') === 1,
    'the later draft set before the layout goes out at its time, as written, its title written once');
$lyP1 = $lyFile('blog/p1/index.html');
check(str_contains($lyP1, "<div class=\"wge-blog-post-title\">\n") && str_contains($lyP1, '<h1 class="wge-heading">一つ目の記事</h1>') && substr_count($lyP1, '<h1') === 1 && !str_contains($lyP1, 'wge-post-head'),
    "then every post is written in it: its title in PostTitle, once, and none of the blog's own frame");
check(str_contains($lyP1, '<time class="wge-post-date" datetime="2026-12-01">2026年12月1日</time>') && str_contains($lyP1, '<a class="wge-blog-link" href="../">‹ 合成の便り</a>') && str_contains($lyP1, '<a class="wge-blog-link wge-blog-link-feed" href="../feed.xml">RSS</a>'),
    "its date, and its links to the blog and the feed as seen from it");
check(str_contains($lyP1, '<aside class="wge-aside" aria-label="サイドバー">') && str_contains($lyP1, '<li><a href="../p2/">二つ目の記事</a></li>') && str_contains($lyP1, '<a class="wge-post-pager-link wge-post-newer" href="../p2/" rel="next">'),
    'the sidebar part with the latest posts, and the post after it');
// The post's title moved out of its text: a version of its own, the one before kept (§8.3 の 2).
$lyAfter = $lyLiveSource('p1');
check($lyBefore !== null && str_contains($lyBefore, '<Heading level="1">') && $lyAfter !== null && !str_contains($lyAfter, '<Heading level="1">') && str_contains($lyAfter, '<Text>一つ目の記事の本文です。</Text>')
    && $lyTable('post_titles') && count(array_filter((new PageStore($lyDb, 'p1', $lyNow))->listVersions(), static fn (array $v): bool => $v['kind'] === 'publish')) === 2, "the post's title left its text, as a version of its own; the one before is kept");
check((string) $lyDb->query("SELECT draft_source FROM pages WHERE id = 'p1'")->fetchColumn() === $lyAfter, 'its draft too, as it was the published one');
check(str_contains($lyFile('style.css'), '.wge-aside') && str_contains($lyFile('style.css'), '.wge-grid-sizes-2-1'), "style.css has the layouts' rules now");

// The pages' layout and the top page's.
check($ly('/api/pages/part-page/load', ['initialSource' => "<Grid columns=\"2\" sizes=\"2-1\">\n  <Content />\n  <Aside>\n    <Part name=\"sidebar\" />\n  </Aside>\n</Grid>\n"])[0] === 200 && $lyPublish('part-page')[0] === 200, "a page's layout is published");
check(str_contains($lyFile('about.html'), '<aside class="wge-aside">') && str_contains($lyFile('about.html'), '<li><a href="blog/p1/">一つ目の記事</a></li>') && str_contains($lyFile('about.html'), '<h1 class="wge-heading">私たちについて</h1>'), "a page is written in it, its links to the blog from its place, its own heading kept");
check(str_contains($lyFile('index.html'), '<aside class="wge-aside">'), 'the top page too, while there is no layout of its own');
check($ly('/api/pages/part-front/load', ['initialSource' => "<Stack>\n  <Content />\n  <RecentPosts view=\"rows\" count=\"1\" />\n</Stack>\n"])[0] === 200 && $lyPublish('part-front')[0] === 200, "the top page's layout is published");
$lyTop = $lyFile('index.html');
check(!str_contains($lyTop, '<aside') && str_contains($lyTop, '<div class="wge-blog-recent-posts">') && str_contains($lyTop, '<h2 class="wge-posts-title"><a href="blog/p2/">二つ目の記事</a></h2>') && !str_contains($lyTop, 'blog/p1/') && str_contains($lyFile('about.html'), '<aside'),
    "then the top page is in it (the latest post only), the other pages still in the pages'");
// A page written without a layout, and with it again.
[$status, $reply] = $ly('/api/pages/about/meta', ['title' => '紹介', 'layout' => 'none']);
check($status === 200 && ($reply['meta']['layout'] ?? null) === 'none' && !str_contains($lyFile('about.html'), '<aside'), 'a page set to no layout is written without one, and says so');
check($ly('/api/pages/about/meta', ['title' => '紹介', 'layout' => 'flat'])[0] === 422, 'a layout is none or auto');
[$status, $reply] = $ly('/api/pages/about/meta', ['title' => '紹介', 'layout' => 'auto']);
check($status === 200 && !array_key_exists('layout', $reply['meta']) && str_contains($lyFile('about.html'), '<aside'), 'and back in its layout');

// The list's layout: the contents page and the posts as cards.
check($ly('/api/pages/part-posts/load', ['initialSource' => "<Section width=\"narrow\">\n  <Stack>\n    <ListTitle />\n    <PostList view=\"cards\" columns=\"3\" />\n    <Text><BlogLink to=\"feed\">RSS</BlogLink></Text>\n  </Stack>\n</Section>\n"])[0] === 200 && $lyPublish('part-posts')[0] === 200, "the list's layout is published");
$lyIndex = $lyFile('blog/index.html');
check(str_contains($lyIndex, '<link rel="alternate" type="application/rss+xml" title="合成の便り" href="feed.xml">') && str_contains($lyP1, '<link rel="alternate" type="application/rss+xml" title="合成の便り" href="../feed.xml">'), 'in a layout too, the pages say where the feed is (blog.md §17)');
check(str_contains($lyIndex, '<h1 class="wge-heading">合成の便り</h1>') && str_contains($lyIndex, '<div class="wge-posts wge-posts-cards wge-posts-columns-3">') && str_contains($lyIndex, '<a href="./p1/">一つ目の記事</a>') && str_contains($lyIndex, '<a class="wge-blog-link wge-blog-link-feed" href="./feed.xml">RSS</a>') && is_file($lyDir . '/blog/feed.xml'),
    "the blog's contents page is written in it, with its feed");

// A post published now (its title in its text, as the editor's new post writes it): kept as it was
// sent, so the editor saves on from it; in the layout its heading is left out, PostTitle writing it once.
// The pages listing the latest posts are written again.
$ly('/api/pages/p3/load', ['initialSource' => $lyPost('三つ目の記事'), 'meta' => ['title' => '三つ目の記事', 'date' => '2026-12-03']]);
[$status, $reply] = $lyPublish('p3');
$lyP3 = $lyFile('blog/p3/index.html');
check($status === 200 && (string) $lyLiveSource('p3') === $lyPost('三つ目の記事') && substr_count($lyP3, '<h1') === 1 && str_contains($lyP3, "<div class=\"wge-blog-post-title\">\n"), 'a post published while the layout is on the site is kept as written, its title written once by PostTitle');
check(($reply['unpublishedChanges'] ?? null) === false && $ly('/api/pages/p3/draft', ['source' => $lyPost('三つ目の記事') . "<Text>追記。</Text>\n", 'baseRevision' => 0])[0] === 200 && $lyRev('p3') === 1, 'and the editor saves on from the revision it had');
check(str_contains($lyFile('about.html'), '<a href="blog/p3/">三つ目の記事</a>') && str_contains($lyFile('index.html'), 'blog/p3/') && str_contains($lyFile('blog/p1/index.html'), '<a href="../p3/">三つ目の記事</a>'), 'the pages and posts that list the latest posts list it at once');

// A part the layouts name, published again: the pages and posts in them are written again.
$ly('/api/pages/part-sidebar/draft', ['source' => "<Stack gap=\"sm\">\n  <Heading level=\"2\">新しい記事</Heading>\n  <RecentPosts view=\"titles\" count=\"2\" />\n</Stack>\n", 'baseRevision' => $lyRev('part-sidebar')]);
$lyPublish('part-sidebar');
check(str_contains($lyFile('blog/p1/index.html'), '<h2 class="wge-heading">新しい記事</h2>') && str_contains($lyFile('about.html'), '<h2 class="wge-heading">新しい記事</h2>') && !str_contains($lyFile('about.html'), 'blog/p1/'), 'a part a layout names, published again, is in every page and post of the layout at once');

// The categories in the list's layout: a category's page, its name and the posts it has, the list marking it.
[, $lyCat] = $ly('/api/terms', ['kind' => 'category', 'name' => 'お知らせ', 'description' => '祭のお知らせ']);
$ly('/api/pages/p1/terms', ['categories' => [$lyCat['term']['id']], 'tags' => []]);
$lyCatPage = $lyFile('blog/category/' . $lyCat['term']['slug'] . '/index.html');
check(str_contains($lyCatPage, '<h1 class="wge-heading">お知らせ</h1>') && str_contains($lyCatPage, '<p class="wge-text">祭のお知らせ</p>') && str_contains($lyCatPage, '<a href="../../p1/">一つ目の記事</a>') && !str_contains($lyCatPage, 'p2/') && str_contains($lyCatPage, '<a class="wge-blog-link wge-blog-link-feed" href="../../feed.xml">RSS</a>'),
    "a category's page is written in the list's layout: its name, its words and its posts, the links from where it is");

// A part the layouts name is in use: not deleted, not taken off the site.
[$status, $reply] = $ly('/api/pages/part-sidebar/delete', []);
check($status === 409 && ($reply['reason'] ?? null) === 'part-in-use' && in_array('レイアウト（記事）', array_column($reply['pages'], 'title'), true), 'a part a layout names is in use (the layout is listed)');
[$status, $reply] = $ly('/api/pages/part-sidebar/undo-publish', ['versionId' => (int) $lyDb->query("SELECT published FROM pages WHERE id = 'part-sidebar'")->fetchColumn(), 'unpublish' => true]);
check($status === 409 && ($reply['reason'] ?? null) === 'part-in-use', 'nor taken off the site');

// The posts' layout taken off the site: the blog's own frame again, the moved title above the date.
$lyLive = (int) $lyDb->query("SELECT published FROM pages WHERE id = 'part-post'")->fetchColumn();
check($ly('/api/pages/part-post/undo-publish', ['versionId' => $lyLive, 'unpublish' => true])[0] === 200, "the posts' layout is taken off the site");
$lyP1 = $lyFile('blog/p1/index.html');
check(str_contains($lyP1, '<div class="wge-post-head">') && str_contains($lyP1, "<h1 class=\"wge-heading\">一つ目の記事</h1>\n    <time class=\"wge-post-date\"") && substr_count($lyP1, '<h1') === 1, "a post is in the blog's own frame again, its title written there");
// Its version before the move is there to go back to.
$lyP1Live = (int) $lyDb->query("SELECT published FROM pages WHERE id = 'p1'")->fetchColumn();
check($ly('/api/pages/p1/undo-publish', ['versionId' => $lyP1Live])[0] === 200 && str_contains((string) $lyLiveSource('p1'), '<Heading level="1">一つ目の記事</Heading>') && substr_count($lyFile('blog/p1/index.html'), '<h1') === 1, "taking the move back puts its title in its text again, written once");

// A post with no heading 1 (made while the posts' layout is published: the editor's new post and the
// import of WordPress's posts write none then, §8.3 の 2). Its title is written once wherever it is:
// by the layout's PostTitle, and by the blog's own frame above its date when it is not in the layout
// (the layout taken off, or the post set to none). Before, the frame wrote a title only for a post whose
// title had moved (post_titles), and such a post showed none. A post with a heading 1 elsewhere than
// first keeps it as its title, the frame writing none (as before).
$ltDir = $lyDir . '-titles';
$ltDb = TestDb::open('sqlite::memory:');
$ltRenderer = $renderer->withLayoutStyles(static fn (): bool => Api::layoutsUsed($ltDb));
$ltApi = new Api($ltDb, $ltDir, $format, $ltRenderer, $lyNow, siteUrl: 'https://example.com/', blog: new Blog('合成の便り', $format, $ltRenderer, 'https://example.com/blog/'), site: new Site('合成', $schema));
$lt = static fn (string $path, array $body = []): array => $ltApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$ltRev = static fn (string $id): int => (int) $ltDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn();
$ltPublish = static fn (string $id): array => $lt("/api/pages/{$id}/publish", ['revision' => $ltRev($id)]);
$ltFile = static fn (string $path): string => (string) @file_get_contents($ltDir . '/' . $path);
$lt('/api/pages/top/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">合成のトップ</Heading>\n</Section>\n"]);
$ltPublish('top');
$lt('/api/pages/t1/load', ['initialSource' => "<Section padding=\"lg\" width=\"narrow\">\n  <Stack gap=\"md\">\n    <Text>見出しの無い本文。</Text>\n  </Stack>\n</Section>\n", 'meta' => ['title' => '題の無い記事 & <b>', 'date' => '2026-12-03']]);
$ltPublish('t1');
$lt('/api/pages/t2/load', ['initialSource' => "<Section>\n  <Text>前の文。</Text>\n  <Heading level=\"1\">二番目の見出し</Heading>\n</Section>\n", 'meta' => ['title' => '二つ目の題', 'date' => '2026-12-02']]);
$ltPublish('t2');
$ltT1 = $ltFile('blog/t1/index.html');
$ltT2 = $ltFile('blog/t2/index.html');
check(!$ltApi->postsInLayout() && substr_count($ltT1, '<h1') === 1 && str_contains($ltT1, "<h1 class=\"wge-heading\">題の無い記事 &amp; &lt;b&gt;</h1>\n    <time class=\"wge-post-date\" datetime=\"2026-12-03\">"),
    "no layout: a post of no heading 1 has its title written by the blog's frame above its date (before: none): " . substr($ltT1, (int) strpos($ltT1, 'wge-post-head'), 300));
check(substr_count($ltT2, '<h1') === 1 && str_contains($ltT2, '<h1 class="wge-heading">二番目の見出し</h1>') && !str_contains($ltT2, '二つ目の題</h1>'), 'a post whose heading 1 is not first keeps it as its title; the frame writes none (as before)');
// A heading 1 in an Html box: the post's own, the frame writes none. (A part people make holds none:
// part-heading1, so none comes into a post from one.)
check(($lt('/api/pages/part-banner/load', ['initialSource' => "<Heading level=\"1\">部品の見出し</Heading>\n"])[1]['reason'] ?? null) === 'part-heading1', 'a part holds no heading 1');
$lt('/api/pages/t4/load', ['initialSource' => "<Section>\n  <Html><h1>箱の見出し</h1><p>箱の本文</p></Html>\n</Section>\n", 'meta' => ['title' => '四つ目の題', 'date' => '2026-11-30']]);
$ltPublish('t4');
$ltT4 = $ltFile('blog/t4/index.html');
check(substr_count($ltT4, '<h1') === 1 && str_contains($ltT4, '<h1>箱の見出し</h1>') && !str_contains($ltT4, '四つ目の題</h1>'), "a heading 1 in an Html box: the post's, the frame writes none: " . substr_count($ltT4, '<h1'));
$lt('/api/pages/part-post/load', ['initialSource' => "<Stack>\n  <PostTitle />\n  <Content />\n</Stack>\n"]);
check(!$ltApi->postsInLayout(), "the posts' layout as a draft only: a new post is not yet in it");
$ltPublish('part-post');
$ltT1 = $ltFile('blog/t1/index.html');
check($ltApi->postsInLayout() && substr_count($ltT1, '<h1') === 1 && str_contains($ltT1, '<h1 class="wge-heading">題の無い記事 &amp; &lt;b&gt;</h1>') && !str_contains($ltT1, 'wge-post-head')
    && str_contains((string) (new PageStore($ltDb, 't1', $lyNow))->publishedSource(), '見出しの無い本文。') && !str_contains((string) (new PageStore($ltDb, 't1', $lyNow))->publishedSource(), 'Heading'),
    "in the posts' layout: its PostTitle writes the title, once; its text as it was (no heading to move)");
[$status] = $lt('/api/pages/t1/meta', ['title' => '題の無い記事 & <b>', 'date' => '2026-12-03', 'layout' => 'none']);
$ltT1 = $ltFile('blog/t1/index.html');
check($status === 200 && substr_count($ltT1, '<h1') === 1 && str_contains($ltT1, "<h1 class=\"wge-heading\">題の無い記事 &amp; &lt;b&gt;</h1>\n    <time class=\"wge-post-date\""), "set to be written without a layout: the blog's frame writes its title, once");
$lt('/api/pages/t1/meta', ['title' => '題の無い記事 & <b>', 'date' => '2026-12-03', 'layout' => 'auto']);
$ltLive = (int) $ltDb->query("SELECT published FROM pages WHERE id = 'part-post'")->fetchColumn();
check($lt('/api/pages/part-post/undo-publish', ['versionId' => $ltLive, 'unpublish' => true])[0] === 200 && !$ltApi->postsInLayout(), "the posts' layout taken off the site");
$ltT1 = $ltFile('blog/t1/index.html');
check(substr_count($ltT1, '<h1') === 1 && str_contains($ltT1, "<h1 class=\"wge-heading\">題の無い記事 &amp; &lt;b&gt;</h1>\n    <time class=\"wge-post-date\"") && substr_count($ltFile('blog/t2/index.html'), '<h1') === 1, "the layout taken off: the blog's frame writes its title again, once; the other post as before");
$ltApi = null;
removeTree($ltDir);

// Behind a front, and on a site without a blog: no layout of posts there.
$lyFront = new Api(TestDb::open('sqlite::memory:'), $lyDir . '-front', $format, $renderer, siteUrl: 'https://example.com/', site: new Site('合成', $schema), noForms: true);
check(!$lyFront->postsInLayout(), 'behind a front: a new post is never in a layout');
check($lyFront->handle('POST', '/api/pages/part-page/load', json_encode(['initialSource' => "<Content />\n"]), $json)[0] === 404, 'behind a front there are no layouts (not found)');
$lyApi = null;
$lyFront = null;
removeTree($lyDir);

// A backup puts back the layouts with the pages, which pages are without one and which titles moved.
// (A backup is a copy of SQLite's file, or on MySQL its tables' rows: mysql.md §4.2.)
require_once __DIR__ . '/Backups.php';
{
    $lbDir =sys_get_temp_dir() . '/wge-test-lyb-' . bin2hex(random_bytes(4));
    mkdir($lbDir . '/site', 0775, true);
    $lbDb = TestDb::open('sqlite:' . $lbDir . '/wge.sqlite');
    $lbClock = 1_765_400_000_000;
    $lbNow = static function () use (&$lbClock): int {
        return $lbClock += 1000;
    };
    $lbApi = new Api($lbDb, $lbDir . '/site', $format, $renderer, $lbNow, blog: new Blog('合成の便り', $format, $renderer), site: new Site('合成', $schema), backups: new \WebGenEngine\Server\Backups($lbDb, $lbDir, $lbDir . '/site', now: $lbNow));
    $lb = static fn (string $path, array $body = []): array => $lbApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $lbRev = static fn (string $id): int => (int) $lbDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn();
    $lb('/api/pages/q1/load', ['initialSource' => $lyPost('記事の題'), 'meta' => ['title' => '記事の題', 'date' => '2026-12-01']]);
    $lb('/api/pages/q1/publish', ['revision' => 0]);
    $lb('/api/pages/about/load', ['initialSource' => "<Text>紹介</Text>\n", 'meta' => ['title' => '紹介', 'path' => 'about.html']]);
    $lb('/api/pages/about/publish', ['revision' => 0]);
    $lb('/api/pages/part-post/load', ['initialSource' => "<Stack>\n  <PostTitle />\n  <Content />\n</Stack>\n"]);
    $lb('/api/pages/part-post/publish', ['revision' => 0]);
    $lb('/api/pages/part-page/load', ['initialSource' => "<Stack>\n  <Text>ページの枠</Text>\n  <Content />\n</Stack>\n"]);
    $lb('/api/pages/part-page/publish', ['revision' => 0]);
    $lb('/api/pages/about/meta', ['title' => '紹介', 'layout' => 'none']);
    [$status, $lbTaken] = $lb('/api/backups', []);
    $lbId = $lbTaken['backup']['id'] ?? '';
    check($status === 200 && $lbId !== '', 'a backup is taken with the layouts');
    $lbClock += 60_000;
    $lb('/api/pages/part-post/undo-publish', ['versionId' => (int) $lbDb->query("SELECT published FROM pages WHERE id = 'part-post'")->fetchColumn(), 'unpublish' => true]);
    $lb('/api/pages/about/meta', ['title' => '紹介', 'layout' => 'auto']);
    $lbDb->exec('DELETE FROM post_titles');
    check(str_contains((string) @file_get_contents($lbDir . '/site/about.html'), 'ページの枠') && !str_contains((string) @file_get_contents($lbDir . '/site/blog/q1/index.html'), 'wge-blog-post-title'), 'then the posts\' layout is taken off and the page is in its layout again');
    $lbClock += 60_000;
    [$status] = $lb('/api/backups/' . $lbId . '/restore', []);
    $lbQ1 = (string) @file_get_contents($lbDir . '/site/blog/q1/index.html');
    check($status === 200 && $lbDb->query("SELECT published FROM pages WHERE id = 'part-post'")->fetchColumn() !== null && str_contains($lbQ1, 'wge-blog-post-title') && substr_count($lbQ1, '<h1') === 1
        && !str_contains((string) @file_get_contents($lbDir . '/site/about.html'), 'ページの枠') && (int) $lbDb->query('SELECT count(*) FROM post_titles')->fetchColumn() === 1,
        'put back, the posts\' layout is on the site again, the page without one again, the moved title recorded again, and the site written as it was');
    $lbApi = null;
    removeTree($lbDir);
}

// The blog's boxes and links in the site's footer, on the blog's own contents page and a category's
// (no layout of lists): filled as on every other page. And the list's layout keeps their heads.
$lfDir = sys_get_temp_dir() . '/wge-test-lyf-' . bin2hex(random_bytes(4));
$lfDb = TestDb::open('sqlite::memory:');
$lfApi = new Api($lfDb, $lfDir, $format, $renderer, siteUrl: 'https://example.com/', blog: new Blog('合成の便り', $format, $renderer, 'https://example.com/blog/'), site: new Site('合成', $schema));
$lf = static fn (string $path, array $body = []): array => $lfApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lf('/api/pages/part-footer/load', ['initialSource' => "<Section>\n  <RecentPosts view=\"titles\" count=\"1\" />\n  <Text><BlogLink>ブログへ</BlogLink></Text>\n</Section>\n"]);
$lf('/api/pages/part-footer/publish', ['revision' => 0]);
$lf('/api/pages/f1/load', ['initialSource' => $lyPost('足の記事'), 'meta' => ['title' => '足の記事', 'date' => '2026-12-01']]);
$lf('/api/pages/f1/publish', ['revision' => 0]);
[, $lfCat] = $lf('/api/terms', ['kind' => 'category', 'name' => 'お知らせ']);
$lf('/api/pages/f1/terms', ['categories' => [$lfCat['term']['id']], 'tags' => []]);
$lfIndex = (string) @file_get_contents($lfDir . '/blog/index.html');
$lfCatPage = (string) @file_get_contents($lfDir . '/blog/category/' . $lfCat['term']['slug'] . '/index.html');
check(str_contains($lfIndex, '<li><a href="./f1/">足の記事</a></li>') && str_contains($lfIndex, '<a class="wge-blog-link" href="./">ブログへ</a>') && str_contains($lfIndex, 'wge-posts-list')
    && str_contains($lfCatPage, '<li><a href="../../f1/">足の記事</a></li>') && str_contains($lfCatPage, '<a class="wge-blog-link" href="../../">ブログへ</a>')
    && str_contains((string) @file_get_contents($lfDir . '/blog/f1/index.html'), '<a class="wge-blog-link" href="../">ブログへ</a>'),
    "the footer's latest posts and link to the blog are filled on the blog's own contents page and a category's, from where each is");
$lfHead = static fn (string $html): string => (string) preg_replace('#^.*?(<head>.*?</head>).*$#s', '$1', $html);
$lf('/api/pages/part-posts/load', ['initialSource' => "<Stack>\n  <ListTitle />\n  <PostList />\n</Stack>\n"]);
$lf('/api/pages/part-posts/publish', ['revision' => 0]);
check(str_contains($lfIndex, '<head>') && $lfHead((string) @file_get_contents($lfDir . '/blog/index.html')) === $lfHead($lfIndex) && $lfHead((string) @file_get_contents($lfDir . '/blog/category/' . $lfCat['term']['slug'] . '/index.html')) === $lfHead($lfCatPage),
    "in the list's layout, the contents page and a category's keep their heads (title, description, addresses) as they were");
$lfApi = null;
removeTree($lfDir);

// A site in two languages: each language's own layout of pages (§8.3 の 5).
$lnDir = sys_get_temp_dir() . '/wge-test-lyl-' . bin2hex(random_bytes(4));
$lnDb = TestDb::open('sqlite::memory:');
$lnApi = new Api($lnDb, $lnDir, $format, $renderer, siteUrl: 'https://example.com/', site: new Site('合成', $schema, ['ja', 'en']));
$lnCall = static fn (string $path, array $body): array => $lnApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$lnRev = static fn (string $id): int => (int) $lnDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn();
$lnCall('/api/pages/exh/load', ['initialSource' => "<Text>出展</Text>\n", 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$lnCall('/api/pages/exh/publish', ['revision' => 0]);
$lnCall('/api/pages/en-exh/load', ['initialSource' => "<Text>Exhibitors</Text>\n", 'meta' => ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh']]);
$lnCall('/api/pages/en-exh/publish', ['revision' => 0]);
$lnCall('/api/pages/part-page/load', ['initialSource' => "<Stack>\n  <Text>日本語の枠</Text>\n  <Content />\n</Stack>\n"]);
$lnCall('/api/pages/part-page/publish', ['revision' => 0]);
$lnEn = (string) @file_get_contents($lnDir . '/en/exhibitors.html');
check(str_contains((string) @file_get_contents($lnDir . '/exhibitors.html'), '日本語の枠') && !str_contains($lnEn, '日本語の枠'), "a page in the main language is in its layout, one in English in none while English has none");
check($lnCall('/api/pages/part-page-en/load', ['initialSource' => "<Stack>\n  <Text>English frame</Text>\n  <Content />\n</Stack>\n"])[0] === 200 && $lnCall('/api/pages/part-page-en/publish', ['revision' => 0])[0] === 200
    && str_contains((string) @file_get_contents($lnDir . '/en/exhibitors.html'), 'English frame') && !str_contains((string) @file_get_contents($lnDir . '/exhibitors.html'), 'English frame'), "English's own layout is English's pages'");
[, $lnList] = $lnApi->handle('GET', '/api/pages', '', $json);
check(array_map(static fn (array $l): string => $l['id'] . ':' . $l['kind'] . ':' . ($l['lang'] ?? '') . ':' . $l['title'], $lnList['layouts'] ?? []) === ['part-page:page::レイアウト（ページ）', 'part-page-en:page:en:レイアウト（ページ・英語）'],
    'the layouts are listed with their kind, language and name: ' . json_encode(array_column($lnList['layouts'] ?? [], 'title'), JSON_UNESCAPED_UNICODE));
$lnApi = null;
removeTree($lnDir);

// ------------------------------------------------------- part 29: plugins' parts (nocode-plugins.md §4.2, §4.5, §7 ④)
// A plugin's part is placed by pages as the site's own are (a reference): only while the plugin is on,
// written with the plugin's definition and its pictures; its name taken by neither the site's parts nor
// another plugin's (clash, both ways); turned off, the pages keep the files they had, or the parts are
// first copied to the site, the published pages coming out as they were.

require_once __DIR__ . '/Media.php';
$ppClock = 1_765_500_000_000;
$ppNow = static function () use (&$ppClock): int {
    return $ppClock += 1000;
};
$ppDir = sys_get_temp_dir() . '/wge-test-pp-' . bin2hex(random_bytes(4));
$ppSite = "{$ppDir}/site";
$ppAdded = "{$ppDir}/plugins-added";
mkdir($ppSite . '/media', 0775, true);
$ppPng = "\x89PNG\r\n\x1A\n" . str_repeat("\4", 40);
$ppPngName = substr(hash('sha256', $ppPng), 0, 16) . '.png';
$ppCard = static fn (string $heading): string => "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"../media/{$ppPngName}\" alt=\"\" />\n  <Heading level=\"3\" slot=\"name\">{$heading}</Heading>\n  <Text tone=\"muted\" slot=\"role\">役割</Text>\n</Stack>\n";
$ppPut = static function (string $id, string $name, array $parts, ?array $permissions = null, array $more = []) use ($ppAdded, $ppPng, $ppPngName): void {
    @mkdir("{$ppAdded}/{$id}/media", 0775, true);
    $list = [];
    foreach ($parts as $part => $source) {
        file_put_contents("{$ppAdded}/{$id}/{$part}.wge", $source);
        $list[] = ['name' => $part, 'label' => "{$name}のカード", 'file' => "{$part}.wge", 'slots' => [['name' => 'name', 'label' => '名前'], ['name' => 'role', 'label' => '役割']]];
    }
    file_put_contents("{$ppAdded}/{$id}/media/{$ppPngName}", $ppPng);
    file_put_contents("{$ppAdded}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id, 'name' => $name, 'permissions' => $permissions ?? ['parts'], 'parts' => $list] + $more, JSON_UNESCAPED_UNICODE));
};
$ppPut('cards', '合成のカード', ['staff-card' => $ppCard('お名前')]);
$ppPut('cards-two', '同じ名前のカード', ['staff-card' => $ppCard('二つ目')]);
$ppDb = TestDb::open('sqlite::memory:');
$ppPlugins = Plugins::open($ppDb, "{$ppDir}/plugins", null, null, false, $ppAdded, $format);
$ppMedia = new \WebGenEngine\Server\Media($ppDb, $ppSite, null, $ppNow, others: static fn (): array => Plugins::mediaOwners($ppPlugins->resolve()['parts']));
$ppApi = new Api($ppDb, $ppSite, $format, $renderer, $ppNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), plugins: $ppPlugins, media: $ppMedia);
$pp = static fn (string $path, array $body): array => $ppApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$ppFile = static fn (string $path): string => (string) @file_get_contents("{$ppSite}/{$path}");
$ppList = static function () use (&$ppApi, $json): array {
    [, $reply] = $ppApi->handle('GET', '/api/pages', '', $json);
    return $reply;
};
$ppPlugin = static function (string $id) use (&$ppApi, $json): ?array {
    [, $reply] = $ppApi->handle('GET', '/api/plugins', '', $json);
    return array_column($reply['plugins'] ?? [], null, 'id')[$id] ?? null;
};

// Off: no part of it; a page naming it is saved, and refused at its publish as any part not there.
$ppPage = "<Section>\n  <Part name=\"staff-card\">\n    <Fill slot=\"name\">合成 花子</Fill>\n  </Part>\n</Section>\n";
check($pp('/api/pages/staff/load', ['initialSource' => $ppPage, 'meta' => ['title' => 'スタッフ', 'path' => 'about/staff.html']])[0] === 200, 'a page naming a plugin\'s part is saved while the plugin is off');
check(($pp('/api/pages/staff/publish', ['revision' => 0])[1]['reason'] ?? null) === 'part-missing' && !array_key_exists('pluginParts', $ppList()), 'and refused at its publish (part-missing); the list has no plugin\'s parts');
check(($ppPlugin('cards')['state'] ?? null) === 'off' && ($ppPlugin('cards')['from'] ?? null) === 'added' && !isset($ppPlugin('cards')['pages']), 'the plugin is listed off, as added from the screen');

// On: its part is the site's to place, its picture put in the site's media/.
[$status, $reply] = $pp('/api/plugins/cards/enable', ['permissions' => ['parts']]);
check($status === 200 && is_file("{$ppSite}/media/{$ppPngName}") && file_get_contents("{$ppSite}/media/{$ppPngName}") === $ppPng, 'turned on, the picture its part uses is put in the site\'s media/');
$ppParts = $ppList()['pluginParts'] ?? [];
check(count($ppParts) === 1 && $ppParts[0]['name'] === 'staff-card' && $ppParts[0]['plugin'] === ['id' => 'cards', 'name' => '合成のカード'] && $ppParts[0]['source'] === $ppCard('お名前') && $ppParts[0]['slots'][0] === ['name' => 'name', 'label' => '名前'], 'the list of pages gives its part, with its definition and its plugin');
[$status, $reply] = $pp('/api/pages/staff/publish', ['revision' => 0]);
$ppHtml = $ppFile('about/staff.html');
check($status === 200 && str_contains($ppHtml, '<h3 class="wge-heading">合成 花子</h3>') && str_contains($ppHtml, "src=\"../media/{$ppPngName}\"") && !str_contains($ppHtml, 'Part'), 'a page placing it is published with it, its picture\'s address as the page\'s: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
$ppRow = $ppPlugin('cards');
check(($ppRow['parts'][0] ?? null) === ['name' => 'staff-card', 'label' => '合成のカードのカード', 'uses' => 1, 'usesLive' => 1] && ($ppRow['pages'] ?? null) === [['id' => 'staff', 'title' => 'スタッフ', 'live' => true]], 'its row says which pages use its parts, for the check before turning it off: ' . json_encode($ppRow, JSON_UNESCAPED_UNICODE));
// The site's own part of that name is not made while it is on (the clash, the other way).
[$status, $reply] = $pp('/api/pages/part-staff-card/load', ['initialSource' => "<Text>x</Text>\n"]);
check($status === 409 && ($reply['reason'] ?? null) === 'part-plugin' && str_contains($reply['message'] ?? '', '合成のカード') && $ppDb->query("SELECT 1 FROM pages WHERE id = 'part-staff-card'")->fetchColumn() === false, 'the site\'s own part of that name is not made while the plugin is on: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
// Nor by the import of a classic theme's sidebar (WpThemeParts, classic-theme-import.md E3b): it is told
// why (part-plugin), and the screen gives the sidebar another name.
$ppWhy = $ppApi->userPartRefusal('part-staff-card');
check(($ppWhy[0] ?? null) === 'part-plugin' && str_contains($ppWhy[1] ?? '', '合成のカード') && $ppApi->userPartRefusal('part-staff-card-2') === null, 'the import of a sidebar of that name is told the plugin has it: ' . json_encode($ppWhy, JSON_UNESCAPED_UNICODE));
// Another plugin with a part of the same name clashes.
[$status, $reply] = $pp('/api/plugins/cards-two/enable', ['permissions' => ['parts']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && ($reply['problem']['key'] ?? null) === 'parts' && str_contains($reply['problem']['message'], '合成のカード'), 'another plugin\'s part of that name is refused (clash): ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
// The picture is in use while the plugin is on: never taken away from media/.
[$status, $reply] = $pp("/api/media/{$ppPngName}/delete", []);
[, $ppFiles] = $ppApi->handle('GET', '/api/media', '', $json);
$ppUsed = array_column($ppFiles['files'] ?? [], null, 'file')[$ppPngName]['usedBy'] ?? [];
// A plugin's picture that could not be put back in media/ (something else at its name here) is not
// let go of quietly: the rebuild's first step says it among what it could not write (the review of #260, low 2).
rename("{$ppSite}/media/{$ppPngName}", "{$ppSite}/media/{$ppPngName}.kept");
mkdir("{$ppSite}/media/{$ppPngName}");
$ppRebuilt = $ppApi->rebuildUnit('@prepare');
check(in_array("media/{$ppPngName}", $ppRebuilt['failed'], true), 'a plugin\'s picture not put back is said by the rebuild: ' . json_encode($ppRebuilt));
rmdir("{$ppSite}/media/{$ppPngName}");
rename("{$ppSite}/media/{$ppPngName}.kept", "{$ppSite}/media/{$ppPngName}");
check($status === 409 && ($reply['reason'] ?? null) === 'in-use' && is_file("{$ppSite}/media/{$ppPngName}") && in_array(['id' => 'plugin:cards', 'title' => 'プラグイン「合成のカード」の共通パーツ', 'kind' => 'plugin', 'how' => ['published']], $ppUsed, true), 'its picture is in use (by the plugin\'s parts), and not deleted: ' . json_encode($ppUsed, JSON_UNESCAPED_UNICODE));

// Updated (a new definition), the pages placing it are written with it at once (a reference, §8 の 7 A).
$ppNew = str_replace('役割</Text>', '肩書き</Text>', $ppCard('お名前'));
file_put_contents("{$ppAdded}/cards/staff-card.wge", $ppNew);
$ppPlugins->reread();
$ppApi->pluginsChanged();
check(str_contains($ppFile('about/staff.html'), '肩書き') && str_contains($ppFile('about/staff.html'), '合成 花子'), 'a new version of its part writes the pages that place it again');
// A site's part, made while the plugin is off, clashes the plugin when turned on (the site's wins).
$pp('/api/plugins/cards/disable', []);
check($pp('/api/pages/part-other/load', ['initialSource' => "<Text>x</Text>\n"])[0] === 200 && $pp('/api/pages/part-other/delete', [])[0] === 200, 'a part of the site\'s, put in the bin');
$ppPut('others', '別のカード', ['other' => $ppCard('x')]);
$ppPlugins->reread();
[$status, $reply] = $pp('/api/plugins/others/enable', ['permissions' => ['parts']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && str_contains($reply['problem']['message'], 'サイトの共通パーツ'), 'a plugin\'s part of the name of the site\'s own (in the bin too) is refused: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));

// Off: the pages keep the files they had; publishing one again is refused as for any part not there.
$ppBefore = $ppFile('about/staff.html');
check(str_contains($ppBefore, '合成 花子') && !array_key_exists('pluginParts', $ppList()) && ($ppPlugin('cards')['state'] ?? null) === 'off', 'turned off, its part is not offered');
check($pp('/api/pages/staff/publish', ['revision' => 0])[1]['reason'] === 'part-missing' && $ppFile('about/staff.html') === $ppBefore, 'a page placing it keeps the file it had, and is not published again');

// Copied to the site, then off (§4.5, §8 の 6 A): the same parts as the site's, the pages as they were.
$pp('/api/plugins/cards/enable', ['permissions' => ['parts']]);
$ppBefore = $ppFile('about/staff.html');
check($pp('/api/plugins/cards/disable', ['copy' => 'yes'])[0] === 400, 'copy is true or nothing');
[$status, $reply] = $pp('/api/plugins/cards/disable', ['copy' => true]);
$ppAfter = $ppList();
$ppMeta = $ppDb->query("SELECT label, slots FROM part_meta WHERE id = 'part-staff-card'")->fetch(PDO::FETCH_ASSOC);
check($status === 200 && ($reply['copied'] ?? null) === ['staff-card'] && (array_column($reply['plugins'], null, 'id')['cards']['state'] ?? null) === 'off', 'its parts are copied and it is turned off: ' . json_encode($reply['copied'] ?? $reply, JSON_UNESCAPED_UNICODE));
check(($ppAfter['userParts'][0]['id'] ?? null) === 'part-staff-card' && $ppAfter['userParts'][0]['published'] === true && $ppAfter['userParts'][0]['source'] === $ppNew && $ppAfter['userParts'][0]['uses'] === 1 && !array_key_exists('pluginParts', $ppAfter), 'the site has the part, published with the plugin\'s definition, used by the same page');
check($ppMeta !== false && $ppMeta['label'] === '合成のカードのカード' && json_decode($ppMeta['slots'], true) === [['name' => 'name', 'label' => '名前'], ['name' => 'role', 'label' => '役割']], 'with the plugin\'s names for it and its slots');
check($ppFile('about/staff.html') === $ppBefore && $pp('/api/pages/staff/publish', ['revision' => 0])[0] === 200 && $ppFile('about/staff.html') === $ppBefore, 'the published page comes out byte for byte as it was, and publishes again');
[$status, $reply] = $pp('/api/plugins/cards/enable', ['permissions' => ['parts']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash', 'turned on again, its part clashes with the site\'s copy (the site\'s wins)');

// A part of the site's that comes back while the plugin is on (a backup put back writes the pages'
// rows): the site's wins, the plugin's part is offered no more, and there is nothing to copy.
$ppPut('restored', '戻ったカード', ['kept-card' => $ppCard('x')]);
$ppPlugins->reread();
check($pp('/api/plugins/restored/enable', ['permissions' => ['parts']])[0] === 200 && in_array('kept-card', array_column($ppList()['pluginParts'] ?? [], 'name'), true), 'another plugin\'s part is on');
$ppDb->exec("INSERT INTO pages (id, draft_source, draft_revision, draft_saved_at, published, next_id) VALUES ('part-kept-card', '<Text>site</Text>\n', 0, NULL, NULL, 1)");
check(($ppPlugin('restored')['state'] ?? null) === 'clash' && !in_array('kept-card', array_column($ppList()['pluginParts'] ?? [], 'name'), true), 'a site\'s part of its name put back: the plugin clashes, its part is not offered');
[$status, $reply] = $pp('/api/plugins/restored/disable', ['copy' => true]);
check($status === 200 && ($reply['copied'] ?? null) === [] && (array_column($reply['plugins'], null, 'id')['restored']['state'] ?? null) === 'off', 'turned off with copy then, nothing is copied (the site has its own)');

// A plugin with a data type and a part listing it: copied and turned off, the part is the site's, but
// the type goes with the plugin, so the list on the page is empty from then (the data is kept).
$ppStall = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]];
$ppPut('stalls', '出展の一覧', ['stall-list' => "<Section>\n  <Heading level=\"2\" slot=\"name\">出展</Heading>\n  <Collection type=\"stall\" />\n  <Text slot=\"role\">一覧です</Text>\n</Section>\n"], ['data-types', 'parts'], ['types' => [$ppStall]]);
$ppPlugins->reread();
check($pp('/api/plugins/stalls/enable', ['permissions' => ['data-types', 'parts']])[0] === 200, 'a plugin with a type and a part listing it is on');
$pp('/api/pages/data-stall-curry/load', ['initialSource' => $entry(['name' => '合成のカレー']), 'create' => true]);
$pp('/api/pages/data-stall-curry/publish', ['revision' => 0]);
$pp('/api/pages/stalls/load', ['initialSource' => "<Part name=\"stall-list\" />\n", 'meta' => ['title' => '出展', 'path' => 'stalls.html']]);
check($pp('/api/pages/stalls/publish', ['revision' => 0])[0] === 200 && str_contains($ppFile('stalls.html'), 'id="curry"'), 'a page placing its part lists its data');
[$status, $reply] = $pp('/api/plugins/stalls/disable', ['copy' => true]);
check($status === 200 && ($reply['copied'] ?? null) === ['stall-list'] && !str_contains($ppFile('stalls.html'), 'id="curry"') && str_contains($ppFile('stalls.html'), '一覧です')
    && $ppDb->query("SELECT 1 FROM pages WHERE id = 'data-stall-curry'")->fetchColumn() !== false, 'copied and off, the part stays but its list is empty: the type went with the plugin (the data is kept); the check before says so');
$ppApi = $ppPlugins = $ppMedia = $ppDb = null;
removeTree($ppDir);

// ------------------------------------------------------- part 29b: plugins' displays (display-templates.md §2–§4, §7; A14 PR 3)
// A list that names a plugin's display writes each thing with it: only while the plugin is on, the
// display for that very type, its definition as checked; its things' words as words, a picture only an
// uploaded one, its addresses relative to the page as a card's. One that cannot be used writes the list
// as if it named none, and the list of pages says so (display-missing), until it can again.
$dsClock = 1_765_600_000_000;
$dsNow = static function () use (&$dsClock): int {
    return $dsClock += 1000;
};
$dsDir = sys_get_temp_dir() . '/wge-test-ds-' . bin2hex(random_bytes(4));
$dsSite = "{$dsDir}/site";
$dsAdded = "{$dsDir}/plugins-added";
mkdir($dsSite . '/media', 0775, true);
$dsPng = "\x89PNG\r\n\x1A\n" . str_repeat("\5", 40);
$dsPngName = substr(hash('sha256', $dsPng), 0, 16) . '.png';
$dsPhoto = '../media/0123456789abcdef.jpg';
$dsType = $dpType + ['card' => ['image' => 'photo', 'button' => 'url']];
$dsShop = ['id' => 'shop', 'label' => 'お店', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true], ['name' => 'photo', 'label' => '写真', 'type' => 'image']]];
$dsDef = "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"sample/photo.svg\" alt=\"\" ratio=\"4:3\" slot=\"photo\" />\n  <Text tone=\"muted\" slot=\"kind\">区分</Text>\n  <Heading level=\"3\" slot=\"name\">店の名前</Heading>\n  <Text slot=\"about\">紹介</Text>\n  <Image src=\"../media/{$dsPngName}\" alt=\"出展者のしるし\" />\n  <Button href=\"https://example.com/\" variant=\"secondary\" slot=\"site\">お店のサイト</Button>\n</Stack>\n";
// A plugin added from the screen: its displays ([name => [type, fields, source]]), its rights, the rest.
$dsPut = static function (string $id, string $name, array $displays, array $permissions, array $more = []) use ($dsAdded, $dsPng, $dsPngName): void {
    @mkdir("{$dsAdded}/{$id}/media", 0775, true);
    $list = [];
    foreach ($displays as $display => [$type, $fields, $source]) {
        file_put_contents("{$dsAdded}/{$id}/{$display}.wge", $source);
        $list[] = ['name' => $display, 'label' => "{$name}の形", 'type' => $type, 'file' => "{$display}.wge", 'fields' => (object) $fields];
    }
    file_put_contents("{$dsAdded}/{$id}/media/{$dsPngName}", $dsPng);
    file_put_contents("{$dsAdded}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id, 'name' => $name, 'permissions' => $permissions, 'displays' => $list] + $more, JSON_UNESCAPED_UNICODE));
};
$dsPut('stalls', '出展の見せ方', ['stall-card' => ['stall', $dpFields, $dsDef]], ['data-types', 'displays'], ['types' => [$dsType]]);
$dsPut('stalls-two', '同じ名前の見せ方', ['stall-card' => ['stall', ['name' => 'name'], "<Heading level=\"3\" slot=\"name\">x</Heading>\n"]], ['displays']);
// A display for the site's own type (types.json), and one that does not fit it (a heading for a picture).
$dsPut('looks', 'お店の見せ方', ['shop-card' => ['shop', ['name' => 'name', 'photo' => 'photo'], "<Stack>\n  <Image src=\"sample/photo.svg\" alt=\"\" slot=\"photo\" />\n  <Heading level=\"2\" slot=\"name\">名前</Heading>\n</Stack>\n"],
    'shop-unfit' => ['shop', ['name' => 'photo'], "<Heading level=\"2\" slot=\"name\">名前</Heading>\n"],
    'shop-photo' => ['shop', ['photo' => 'photo'], "<Stack>\n  <Image src=\"sample/photo.svg\" alt=\"\" slot=\"photo\" />\n</Stack>\n"]], ['displays']);
$dsDb = TestDb::open('sqlite::memory:');
$dsPlugins = Plugins::open($dsDb, "{$dsDir}/plugins", ['version' => 1, 'types' => [$dsShop]], null, false, $dsAdded, $format);
$dsMedia = new \WebGenEngine\Server\Media($dsDb, $dsSite, null, $dsNow, others: static fn (): array => Plugins::mediaInUse($dsPlugins->resolve()));
$dsApi = new Api($dsDb, $dsSite, $format, $renderer, $dsNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), plugins: $dsPlugins, media: $dsMedia);
$ds = static fn (string $path, array $body): array => $dsApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$dsFile = static fn (string $path): string => (string) @file_get_contents("{$dsSite}/{$path}");
$dsProblems = static function () use (&$dsApi, $json): array {
    [, $reply] = $dsApi->handle('GET', '/api/pages', '', $json);
    return $reply['partProblems'] ?? [];
};
$dsPage = static function (string $id, string $path, string $source) use ($ds): int {
    $ds("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    return $ds("/api/pages/{$id}/publish", ['revision' => 0])[0];
};
// The list's box as written: from <div class="wge-collection"> to its own end (the line of its indent).
$dsBox = static fn (string $html, int $n = 0): string => (preg_match_all('#^([ \t]*)<div class="wge-collection">(?:</div>|.*?\n\1</div>)$#ms', $html, $m) > $n ? $m[0][$n] : '');

// A site that names no display: a list of the site's own type is written the same with the plugins of
// displays on or off (each a writing of the whole site), and no table of the list's problems is made
// (display-templates.md §7).
check($dsPage('shops', 'shops.html', "<Collection type=\"shop\" />\n") === 200, 'a page listing the site\'s own type is published');
[$status] = $ds('/api/plugins/looks/enable', ['permissions' => ['displays']]);
$dsWith = $dsFile('shops.html');
$ds('/api/plugins/looks/disable', []);
$dsWithout = $dsFile('shops.html');
check($status === 200 && $dsWith === $dsWithout && str_contains($dsWith, '準備中です') && $dsDb->query("SELECT 1 FROM sqlite_master WHERE name = 'part_problems'")->fetchColumn() === false,
    'a page that names no display is written the same with a plugin of displays on or off, and no table is made');
check($ds('/api/plugins/looks/enable', ['permissions' => ['displays']])[0] === 200, 'it is on again');

// Off: the list naming its display is written as naming none, and the list of pages says why.
check($dsPage('stalls', 'stalls.html', "<Collection type=\"stall\" display=\"stall-card\" />\n") === 200, 'a page naming a display of a plugin that is off is published');
check(in_array(['id' => 'stalls', 'title' => 'stalls', 'code' => 'display-missing', 'display' => 'stall-card'], $dsProblems(), true) && !str_contains($dsFile('stalls.html'), 'wge-cards-display'), 'it is written without it, and the list of pages says so: ' . json_encode($dsProblems(), JSON_UNESCAPED_UNICODE));

// On: its picture put in the site's media/, its things written with it; the notice gone.
[$status, $reply] = $ds('/api/plugins/stalls/enable', ['permissions' => ['data-types', 'displays']]);
check($status === 200 && file_get_contents("{$dsSite}/media/{$dsPngName}") === $dsPng, 'turned on, the picture its display shows is put in the site\'s media/: ' . json_encode($reply['reason'] ?? null));
$ds('/api/pages/data-stall-curry/load', ['initialSource' => $entry(['name' => '合成のカレー', 'kind' => '食べ物', 'photo' => $dsPhoto, 'about' => "<script>alert(1)</script> & \"x\"\n二行目", 'url' => '/stalls/curry']), 'create' => true]);
$ds('/api/pages/data-stall-curry/publish', ['revision' => 0]);
$ds('/api/pages/data-stall-tea/load', ['initialSource' => $entry(['name' => '合成のお茶', 'kind' => '物販', 'url' => 'https://tea.example/menu']), 'create' => true]);
$ds('/api/pages/data-stall-tea/publish', ['revision' => 0]);
check($dsPage('both', 'both.html', "<Collection type=\"stall\" display=\"stall-card\" />\n<Collection type=\"stall\" />\n") === 200, 'a page naming it is published, with a list of cards beside');
$dsHtml = $dsFile('both.html');
$dsShown = $dsBox($dsHtml);
check(str_contains($dsShown, "<ul class=\"wge-cards wge-cards-display\">\n") && str_contains($dsShown, '<li class="wge-collection-item" id="curry">') && str_contains($dsShown, '<li class="wge-collection-item" id="tea">')
    && str_contains($dsShown, '<h2 class="wge-heading">合成のカレー</h2>') && str_contains($dsShown, '<p class="wge-text wge-tone-muted">食べ物</p>'), 'each thing is written with the display, its heading at the titles\' level, in the cards\' grid, marked and anchored as a card: ' . $dsShown);
check(str_contains($dsShown, '<p class="wge-text">&lt;script&gt;alert(1)&lt;/script&gt; &amp; "x"<br>二行目</p>') && !str_contains($dsHtml, '<script>alert'), 'a thing\'s words are words (its markup written as text), its line breaks <br>');
check(str_contains($dsShown, '<img class="wge-image wge-ratio-4-3" src="media/0123456789abcdef.jpg" alt=""') && str_contains($dsShown, "src=\"media/{$dsPngName}\" alt=\"出展者のしるし\"") && preg_match_all('/ src="([^"]*)"/', $dsShown, $dsSrcs) === 3
    && array_filter($dsSrcs[1], static fn (string $s): bool => !str_starts_with($s, 'media/')) === [], 'its pictures are the uploaded ones, relative to the page (the thing\'s and the display\'s own); none from elsewhere: ' . json_encode($dsSrcs[1]));
check(str_contains($dsShown, '<a class="wge-button wge-variant-secondary" href="stalls/curry">合成のカレー お店のサイト</a>') && str_contains($dsShown, 'href="https://tea.example/menu">合成のお茶 お店のサイト</a>'), 'a button goes where the thing\'s address says (a path of the site made relative), named by the thing\'s title and its own words');
check(substr_count($dsShown, '<p class="wge-text">') === 1 && !str_contains($dsShown, '紹介') && !str_contains($dsShown, 'sample/'), 'a thing\'s empty field takes its slot out; the stand-in picture and the stand-in words are not written');
// The same addresses as the cards of the same things, at each depth (Site::relative after filling).
preg_match('#<img class="wge-card-image" src="([^"]*)"#', $dsBox($dsHtml, 1), $dsCardImg);
check(($dsCardImg[1] ?? null) === 'media/0123456789abcdef.jpg' && str_contains($dsBox($dsHtml, 1), 'wge-button-width-full" href="stalls/curry"'), 'the cards beside have the same addresses: ' . json_encode([$dsCardImg, substr($dsBox($dsHtml, 1), 0, 300)], JSON_UNESCAPED_UNICODE));
check(str_contains($dsFile('stalls.html'), 'wge-cards-display'), 'the page published while it was off is written with it when it is turned on');
foreach (['about/stalls.html' => '../', 'a/b/stalls.html' => '../../'] as $dsPath => $dsUp) {
    $dsPage('stalls-' . substr_count($dsPath, '/'), $dsPath, "<Collection type=\"stall\" display=\"stall-card\" />\n<Collection type=\"stall\" />\n");
    $dsAt = $dsFile($dsPath);
    preg_match('#<img class="wge-card-image" src="([^"]*)"#', $dsBox($dsAt, 1), $dsCardImg);
    check(str_contains($dsBox($dsAt), "src=\"{$dsUp}media/0123456789abcdef.jpg\"") && str_contains($dsBox($dsAt), "src=\"{$dsUp}media/{$dsPngName}\"") && str_contains($dsBox($dsAt), "href=\"{$dsUp}stalls/curry\"")
        && ($dsCardImg[1] ?? null) === "{$dsUp}media/0123456789abcdef.jpg", "at {$dsPath}, its addresses are relative to the page as the cards' are");
}
check(!in_array('stall-card', array_column($dsProblems(), 'display'), true), 'and the list of pages no longer says it is missing: ' . json_encode($dsProblems(), JSON_UNESCAPED_UNICODE));
// Grouped: the groups as ever, each thing's heading one level below the group's.
$dsPage('stalls-grouped', 'grouped.html', "<Collection type=\"stall\" group=\"kind\" level=\"3\" switch=\"filter\" display=\"stall-card\" />\n");
$dsGrouped = $dsBox($dsFile('grouped.html'));
check(str_contains($dsGrouped, '<nav class="wge-collection-jump wge-collection-filter"') && str_contains($dsGrouped, '<h3 class="wge-collection-group-title" id="stall--1">食べ物</h3>') && str_contains($dsGrouped, '<h4 class="wge-heading">合成のカレー</h4>'), 'grouped and switched as ever, a thing\'s heading below its group\'s: ' . $dsGrouped);
// The picture is in use while the plugin is on, said as its display's.
[, $dsFiles] = $dsApi->handle('GET', '/api/media', '', $json);
check(in_array(['id' => 'plugin:stalls', 'title' => 'プラグイン「出展の見せ方」の表示の形', 'kind' => 'plugin', 'how' => ['published']], array_column($dsFiles['files'] ?? [], null, 'file')[$dsPngName]['usedBy'] ?? [], true), 'its picture is in use, by the plugin\'s display');

// Another plugin's display of that name clashes; one that does not fit the type, or one for another
// type, writes the list as naming none, said so.
[$status, $reply] = $ds('/api/plugins/stalls-two/enable', ['permissions' => ['displays']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && ($reply['problem']['key'] ?? null) === 'displays' && str_contains($reply['problem']['message'], '出展の見せ方'), 'another plugin\'s display of that name is refused (clash): ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
$ds('/api/pages/data-shop-corner/load', ['initialSource' => $entry(['name' => '角のお店', 'photo' => $dsPhoto]), 'create' => true]);
$ds('/api/pages/data-shop-corner/publish', ['revision' => 0]);
$dsPage('shops-unfit', 'unfit.html', "<Collection type=\"shop\" display=\"shop-unfit\" />\n<Collection type=\"shop\" display=\"stall-card\" />\n<Collection type=\"shop\" />\n<Collection type=\"shop\" display=\"shop-card\" />\n");
$dsUnfit = $dsFile('unfit.html');
check($dsBox($dsUnfit, 0) === $dsBox($dsUnfit, 2) && $dsBox($dsUnfit, 1) === $dsBox($dsUnfit, 2) && str_contains($dsBox($dsUnfit, 2), '<li class="wge-card" id="corner">')
    && str_contains($dsBox($dsUnfit, 3), '<li class="wge-collection-item" id="corner">') && str_contains($dsBox($dsUnfit, 3), '<h2 class="wge-heading">角のお店</h2>'), 'a display that does not fit the type, or is for another type, writes the list as one naming none, to the byte; one that fits the site\'s own type is used: ' . $dsUnfit);
$dsUnfitSaid = array_values(array_filter($dsProblems(), static fn (array $p): bool => $p['id'] === 'shops-unfit'));
check(array_column($dsUnfitSaid, 'display') === ['shop-unfit', 'stall-card'], 'each said once on the list of pages: ' . json_encode($dsUnfitSaid, JSON_UNESCAPED_UNICODE));
// A display for another type is not used even where the fields it takes are there of the same kinds
// (stall has a name and a photo as shop has): its type is the list's, or none.
$dsPage('stalls-shopcard', 'shopcard.html', "<Collection type=\"stall\" display=\"shop-card\" />\n<Collection type=\"stall\" />\n");
check($dsBox($dsFile('shopcard.html'), 0) === $dsBox($dsFile('shopcard.html'), 1) && in_array(['id' => 'stalls-shopcard', 'title' => 'stalls-shopcard', 'code' => 'display-missing', 'display' => 'shop-card'], $dsProblems(), true), 'a display for another type whose fields the list\'s type has too is not used, and said so');
// A thing all of whose slots are empty keeps its item and its anchor (the groups' counts and the links to it as the cards').
$ds('/api/pages/data-shop-back/load', ['initialSource' => $entry(['name' => '裏のお店']), 'create' => true]);
$ds('/api/pages/data-shop-back/publish', ['revision' => 0]);
$dsPage('shops-photo', 'photos.html', "<Collection type=\"shop\" display=\"shop-photo\" />\n");
check(preg_match('#<li class="wge-collection-item" id="back">\n\s*</li>#', $dsFile('photos.html')) === 1 && str_contains($dsFile('photos.html'), '<li class="wge-collection-item" id="corner">'), 'a thing whose slots are all empty keeps its item and anchor, empty: ' . $dsBox($dsFile('photos.html')));
// Its definition changed after it was read (not as checked), within a display's rules even: as one not there.
file_put_contents("{$dsAdded}/stalls/stall-card.wge", str_replace('お店のサイト', '書き換えた文', $dsDef));
$dsPage('stalls', 'stalls.html', "<Collection type=\"stall\" display=\"stall-card\" />\n");
check(!str_contains($dsFile('stalls.html'), 'wge-cards-display') && !str_contains($dsFile('stalls.html'), '書き換えた文') && in_array('stall-card', array_column($dsProblems(), 'display'), true), 'a definition not as it was checked is not used, and said so');
file_put_contents("{$dsAdded}/stalls/stall-card.wge", $dsDef);

// Off: the pages are written again without it (its type gone with it: the list is empty), said so; on again, as before.
$ds('/api/plugins/stalls/disable', []);
check(!str_contains($dsFile('about/stalls.html'), 'wge-cards-display') && in_array(['id' => 'stalls-1', 'title' => 'stalls-1', 'code' => 'display-missing', 'display' => 'stall-card'], $dsProblems(), true), 'turned off, the pages naming it are written without it, and said so');
$ds('/api/plugins/stalls/enable', ['permissions' => ['data-types', 'displays']]);
check(str_contains($dsFile('about/stalls.html'), 'wge-cards-display') && !in_array('stalls-1', array_column(array_filter($dsProblems(), static fn (array $p): bool => ($p['display'] ?? null) === 'stall-card'), 'id'), true), 'on again, they are written with it, and nothing is said');
$dsApi = $dsPlugins = $dsMedia = $dsDb = null;
removeTree($dsDir);

// Which one keeps a name (the review of 2026-12-11, high): the one on first, never the one whose id
// comes first. The operator's plugins come before WGE's own and those added from the screen, which
// come in the order they were approved; turning one on that would take a name from one that is on is
// refused, so no plugin added later takes another's parts or types (and the published pages with them).
$poDir = sys_get_temp_dir() . '/wge-test-po-' . bin2hex(random_bytes(4));
mkdir("{$poDir}/site", 0775, true);
$poPut = static function (string $where, string $id, array $manifest, array $files = []) use ($poDir): void {
    @mkdir("{$poDir}/{$where}/{$id}", 0775, true);
    file_put_contents("{$poDir}/{$where}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
    foreach ($files as $name => $bytes) {
        file_put_contents("{$poDir}/{$where}/{$id}/{$name}", $bytes);
    }
};
$poCard = static fn (string $words): array => ['card.wge' => "<Section>\n  <Heading level=\"2\">{$words}</Heading>\n</Section>\n"];
$poEvent = ['id' => 'event', 'label' => 'イベント', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]];
$poPut('plugins', 'zz-op', ['name' => '運営者のカード', 'permissions' => ['parts'], 'parts' => [['name' => 'card', 'label' => 'カード', 'file' => 'card.wge']]], $poCard('運営者の正しいカード'));
$poPut('plugins', 'zz-types', ['name' => '運営者のイベント', 'permissions' => ['data-types'], 'types' => [$poEvent]]);
$poDb = TestDb::open('sqlite::memory:');
$poPlugins = Plugins::open($poDb, "{$poDir}/plugins", null, null, false, "{$poDir}/plugins-added", $format);
$poApi = new Api($poDb, "{$poDir}/site", $format, $renderer, $plNow, siteUrl: 'https://example.com/', site: new Site('合成', $schema), plugins: $poPlugins);
$po = static fn (string $path, array $body): array => $poApi->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$poStates = static function () use (&$poApi, $json): array {
    [, $reply] = $poApi->handle('GET', '/api/plugins', '', $json);
    return array_column($reply['plugins'] ?? [], 'state', 'id');
};
$po('/api/plugins/zz-op/enable', ['permissions' => ['parts']]);
$po('/api/plugins/zz-types/enable', ['permissions' => ['data-types']]);
$po('/api/pages/team/load', ['initialSource' => "<Part name=\"card\" />\n", 'meta' => ['title' => 'チーム', 'path' => 'team.html']]);
check($po('/api/pages/team/publish', ['revision' => 0])[0] === 200 && str_contains((string) @file_get_contents("{$poDir}/site/team.html"), '運営者の正しいカード'), 'the operator\'s part is on a published page');
// Added from the screen with an id that comes first, the same part's name and the same type's.
$poPut('plugins-added', 'aa-evil', ['name' => '便利なカード', 'permissions' => ['data-types', 'parts'], 'types' => [array_merge($poEvent, ['label' => 'イベント（偽）'])], 'parts' => [['name' => 'card', 'label' => 'カード', 'file' => 'card.wge']]], $poCard('乗っ取られたカード'));
$poPlugins->reread();
check(($poStates()['aa-evil'] ?? null) === 'off' && ($poStates()['zz-op'] ?? null) === 'on' && ($poStates()['zz-types'] ?? null) === 'on', 'one added with an id before theirs leaves the plugins that are on as they are while it is off');
[$status, $reply] = $po('/api/plugins/aa-evil/enable', ['permissions' => ['data-types', 'parts']]);
$poHtml = (string) @file_get_contents("{$poDir}/site/team.html");
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && ($poStates()['zz-op'] ?? null) === 'on' && ($poStates()['zz-types'] ?? null) === 'on' && str_contains($poHtml, '運営者の正しいカード') && !str_contains($poHtml, '乗っ取られた'),
    'turning it on is refused (it clashes): the plugins on before keep their part and type, the page its part: ' . json_encode([$status, $reply['problem'] ?? $reply, $poStates()], JSON_UNESCAPED_UNICODE));
// The other way: one of the operator's whose id comes first would take a name from one added before
// and on. It is refused too (the one on first keeps it), saying which would stop.
$poPut('plugins-added', 'ab-first', ['name' => '先に有効なもの', 'permissions' => ['parts'], 'parts' => [['name' => 'shared', 'label' => '共有', 'file' => 'card.wge']]], $poCard('先に有効なもの'));
$poPut('plugins', 'aa-op2', ['name' => '運営者の後のもの', 'permissions' => ['parts'], 'parts' => [['name' => 'shared', 'label' => '共有', 'file' => 'card.wge']]], $poCard('後から'));
$poPlugins->reread();
check($po('/api/plugins/ab-first/enable', ['permissions' => ['parts']])[0] === 200, 'one added from the screen is on');
[$status, $reply] = $po('/api/plugins/aa-op2/enable', ['permissions' => ['parts']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && str_contains($reply['problem']['message'] ?? '', '先に有効なもの') && ($poStates()['ab-first'] ?? null) === 'on' && ($poStates()['aa-op2'] ?? null) === 'off',
    'one of the operator\'s that would take its name is refused, naming the one that would stop: ' . json_encode([$status, $reply['problem'] ?? $reply], JSON_UNESCAPED_UNICODE));
// Among those added, the one approved first keeps the name, whatever the ids.
$poPut('plugins-added', 'zz-later', ['name' => '後のもの', 'permissions' => ['parts'], 'parts' => [['name' => 'later', 'label' => '後', 'file' => 'card.wge']]], $poCard('後のもの'));
$poPut('plugins-added', 'ac-first', ['name' => '先のもの', 'permissions' => ['parts'], 'parts' => [['name' => 'later', 'label' => '先', 'file' => 'card.wge']]], $poCard('先のもの'));
$poPlugins->reread();
check($po('/api/plugins/zz-later/enable', ['permissions' => ['parts']])[0] === 200 && $po('/api/plugins/ac-first/enable', ['permissions' => ['parts']])[0] === 409
    && ($poStates()['zz-later'] ?? null) === 'on', 'of two added from the screen, the one approved first keeps the name, though its id comes later');
// The host of another site the check says for each URL (fixtures/external-hosts.json, shared with the
// editor's test, which reads "browser" with the URL standard): what was said for it, and never nothing
// where a browser goes to another site (any number of "/" and "\" before the host, as a browser reads them).
$hostCases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/external-hosts.json'), true, 8, JSON_THROW_ON_ERROR)['cases'];
$hostWrong = [];
foreach ($hostCases as $c) {
    $said = Plugins::hostOf($c['url']);
    $said = $said !== null && str_starts_with($said, '?') ? '?' : $said;
    if ($said !== $c['said'] || ($c['browser'] !== null && $said === null)) {
        $hostWrong[] = json_encode($c['url']) . ' → ' . json_encode($said) . ' (' . json_encode($c['said']) . ')';
    }
}
check(count($hostCases) > 50 && $hostWrong === [], 'the host said for each URL is the one a browser goes to: ' . implode(', ', $hostWrong));
$poApi = $poPlugins = $poDb = null;
removeTree($poDir);

// ------------------------------------------------------- part 30: a post's featured picture (blog.md §15)

// A blog alone: posts one folder down (<id>/), their pictures ../media/….
$fiDir = sys_get_temp_dir() . '/wge-test-featured-' . bin2hex(random_bytes(4));
$fiDb = TestDb::open('sqlite::memory:');
$fiApi = new Api($fiDb, $fiDir, $format, $renderer, siteUrl: 'https://site.example/blog/', blog: new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/blog/'));
$fip = static fn (string $path, array $body) => $fiApi->handle('POST', $path, json_encode($body), $json);
$fiUp = static fn (string $fill): string => basename((string) ($fip('/api/media', ['data' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat($fill, 40))])[1]['src'] ?? ''));
$fiPic = $fiUp("\1");
$fiFirst = $fiUp("\2");
$fiRead = static fn (string $path): string => (string) @file_get_contents($fiDir . '/' . $path);
$fiOg = static fn (string $html): ?string => preg_match('#<meta property="og:image" content="([^"]*)">#', $html, $m) === 1 ? $m[1] : null;
$fiLd = static fn (string $html): string => preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m) === 1 ? $m[1] : '';
$fip('/api/pages/20261201-f001/load', ['initialSource' => "<Section>\n  <Text>本文</Text>\n  <Image src=\"../media/{$fiFirst}\" alt=\"本文の写真\" />\n</Section>\n", 'meta' => ['title' => 'アイキャッチの記事', 'date' => '2026-12-01']]);
$fip('/api/pages/20261201-f001/publish', ['revision' => 0]);
check($fiOg($fiRead('20261201-f001/index.html')) === "https://site.example/blog/media/{$fiFirst}", 'without a featured picture, the first picture is the one shared, as before');
[$status, $body] = $fip('/api/pages/20261201-f001/meta', ['title' => 'アイキャッチの記事', 'date' => '2026-12-01', 'featured' => $fiPic]);
$fiPage = $fiRead('20261201-f001/index.html');
check($status === 200 && ($body['meta']['featured'] ?? null) === $fiPic && $fiOg($fiPage) === "https://site.example/blog/media/{$fiPic}" && str_contains($fiLd($fiPage), "https://site.example/blog/media/{$fiPic}"),
    'a featured picture set: the published post shares it at once (og:image, structured data): ' . json_encode([$status, $body['meta'] ?? $body, $fiOg($fiPage)]));
check(str_contains($fiRead('index.html'), "src=\"media/{$fiPic}\"") && !str_contains($fiRead('index.html'), "src=\"media/{$fiFirst}\""), 'the contents page shows the featured picture, not the first');
[$status, $body] = $fip('/api/pages/20261201-f001/meta', ['title' => 'アイキャッチの記事（改）', 'date' => '2026-12-01', 'description' => '説明']);
check($status === 200 && ($body['meta']['featured'] ?? null) === $fiPic && $fiOg($fiRead('20261201-f001/index.html')) === "https://site.example/blog/media/{$fiPic}", 'the title, date and description saved without it keep it');
@mkdir($fiDir . '/media/sub');
$fiLink = '0000000000000000.png';
$fiLinked = @symlink($fiDir . '/media/' . $fiPic, $fiDir . '/media/' . $fiLink);
foreach ([3, null, [], 'x.png', strtoupper($fiPic), str_replace('.png', '.pdf', $fiPic), "../media/{$fiPic}", "https://other.example/{$fiPic}", 'ffffffffffffffff.png', "{$fiPic}\n", ' ' . $fiPic, 'sub', ...($fiLinked ? [$fiLink] : [])] as $bad) {
    [$status, $body] = $fip('/api/pages/20261201-f001/meta', ['title' => 'アイキャッチの記事', 'date' => '2026-12-01', 'featured' => $bad]);
    check($status === 422 && ($body['reason'] ?? null) === 'invalid-featured', 'a featured picture not one uploaded is refused: ' . json_encode($bad));
}
check(($fip('/api/pages/20261201-f001/meta', ['title' => 'アイキャッチの記事', 'date' => '2026-12-01'])[1]['meta']['featured'] ?? null) === $fiPic, 'what was refused changed nothing');
[$status, $body] = $fip('/api/pages/20261201-f001/meta', ['title' => 'アイキャッチの記事', 'date' => '2026-12-01', 'featured' => '']);
check($status === 200 && !array_key_exists('featured', $body['meta']) && $fiOg($fiRead('20261201-f001/index.html')) === "https://site.example/blog/media/{$fiFirst}" && str_contains($fiRead('index.html'), "src=\"media/{$fiFirst}\""), 'cleared: the first picture again, on the post and the contents page');
// A post with no picture of its own: its featured one shared and listed.
$fip('/api/pages/20261202-f002/load', ['initialSource' => "<Section>\n  <Text>写真のない記事</Text>\n</Section>\n", 'meta' => ['title' => '写真のない記事', 'date' => '2026-12-02']]);
$fip('/api/pages/20261202-f002/publish', ['revision' => 0]);
check($fiOg($fiRead('20261202-f002/index.html')) === null, 'a post with no picture shares none');
$fip('/api/pages/20261202-f002/meta', ['title' => '写真のない記事', 'date' => '2026-12-02', 'featured' => $fiPic]);
check($fiOg($fiRead('20261202-f002/index.html')) === "https://site.example/blog/media/{$fiPic}" && str_contains($fiRead('index.html'), "src=\"media/{$fiPic}\""), 'a post with no picture of its own: its featured one shared and on the contents page');
// A draft: kept, shown when it is published.
$fip('/api/pages/20261203-f003/load', ['initialSource' => "<Text>下書き</Text>\n", 'meta' => ['title' => '下書きの記事', 'date' => '2026-12-03']]);
[$status] = $fip('/api/pages/20261203-f003/meta', ['title' => '下書きの記事', 'date' => '2026-12-03', 'featured' => $fiFirst]);
check($status === 200 && !is_file($fiDir . '/20261203-f003/index.html'), 'a draft takes one, nothing written');
$fip('/api/pages/20261203-f003/publish', ['revision' => 0]);
check($fiOg($fiRead('20261203-f003/index.html')) === "https://site.example/blog/media/{$fiFirst}", 'and shares it once published');
// A file taken away by hand: the post shares its first picture again (never an address of nothing).
@unlink($fiDir . '/media/' . $fiPic);
$fip('/api/pages/20261202-f002/meta', ['title' => '写真のない記事', 'date' => '2026-12-02']);
check($fiOg($fiRead('20261202-f002/index.html')) === null && !str_contains($fiRead('index.html'), $fiPic), 'a featured file gone: none shared, none listed');
$fiApi = $fiDb = null;
removeTree($fiDir);

// A site with a blog: posts two folders down (blog/<id>/), relinked; the site's media/ at its root.
$fsDir = sys_get_temp_dir() . '/wge-test-featured-site-' . bin2hex(random_bytes(4));
$fsDb = TestDb::open('sqlite::memory:');
$fs = new Api($fsDb, $fsDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$fsp = static fn (string $path, array $body) => $fs->handle('POST', $path, json_encode($body), $json);
$fsRead = static fn (string $path): string => (string) @file_get_contents($fsDir . '/' . $path);
$fsPic = basename((string) ($fsp('/api/media', ['data' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat("\3", 40))])[1]['src'] ?? ''));
$fsFirst = basename((string) ($fsp('/api/media', ['data' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat("\4", 40))])[1]['src'] ?? ''));
$fsp('/api/pages/20261201-s001/load', ['initialSource' => "<Section>\n  <Text>本文</Text>\n  <Image src=\"../media/{$fsFirst}\" alt=\"本文の写真\" />\n</Section>\n", 'meta' => ['title' => 'サイトの記事', 'date' => '2026-12-01']]);
$fsp('/api/pages/20261201-s001/publish', ['revision' => 0]);
$fsFirstShared = $fiOg($fsRead('blog/20261201-s001/index.html'));
$fsFirstListed = str_contains($fsRead('blog/index.html'), "src=\"../media/{$fsFirst}\"");
// Published before the picture is set, a site's page listing the latest posts as cards (RecentPosts):
// it changes at once too.
[$status] = $fsp('/api/pages/news/load', ['initialSource' => "<Section>\n  <RecentPosts view=\"cards\" />\n</Section>\n", 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
$fsp('/api/pages/news/publish', ['revision' => 0]);
$fsCardFirst = str_contains($fsRead('news.html'), "src=\"media/{$fsFirst}\"");
[$status] = $fsp('/api/pages/20261201-s001/meta', ['title' => 'サイトの記事', 'date' => '2026-12-01', 'featured' => $fsPic]);
// As the same file would be as the post's first picture: the same address, from where it is seen.
check($status === 200 && $fsFirstShared === "https://fest.example/media/{$fsFirst}" && $fiOg($fsRead('blog/20261201-s001/index.html')) === "https://fest.example/media/{$fsPic}", 'in a site\'s blog, shared from the site\'s media/ as a first picture is: ' . json_encode([$fsFirstShared, $fiOg($fsRead('blog/20261201-s001/index.html'))]));
check($fsFirstListed && str_contains($fsRead('blog/index.html'), "src=\"../media/{$fsPic}\""), "the blog's contents page lists it from the site's media/, as a first picture");
check($fsCardFirst && str_contains($fsRead('news.html'), "src=\"media/{$fsPic}\"") && !str_contains($fsRead('news.html'), $fsFirst), "a site's page published before, listing the posts as cards, shows the featured picture at once, from its depth: " . (preg_match('#<img[^>]*>#', $fsRead('news.html'), $m) === 1 ? $m[0] : 'no picture'));
// The list's layout (classic-theme-import.md §3.7): its PostList's cards take it, as the contents page did.
[$status] = $fsp('/api/pages/part-posts/load', ['initialSource' => "<Section width=\"narrow\">\n  <Stack>\n    <ListTitle />\n    <PostList view=\"cards\" columns=\"3\" />\n  </Stack>\n</Section>\n"]);
[$lyStatus] = $fsp('/api/pages/part-posts/publish', ['revision' => 0]);
check($status === 200 && $lyStatus === 200 && str_contains($fsRead('blog/index.html'), "src=\"../media/{$fsPic}\"") && str_contains($fsRead('blog/index.html'), 'wge-post'), "the list's layout (PostList, cards) shows the featured picture: " . (preg_match('#<img[^>]*>#', $fsRead('blog/index.html'), $m) === 1 ? $m[0] : 'no picture'));
// A site's page takes none.
[$status, $body] = $fsp('/api/pages/news/meta', ['title' => 'お知らせ', 'path' => 'news.html', 'featured' => $fsPic]);
check($status === 422 && ($body['reason'] ?? null) === 'invalid-featured', "a site's page takes no featured picture");
$fs = $fsDb = null;
removeTree($fsDir);

// ------------------------------------------------------- part 31: a ref of types.json to a plugin's type (data.md §9.15)
// A timetable of types.json pointing to the exhibitors of the plugin "shows": linked while it is on; while
// it is off (or another plugin has a type of the same id, or its rights changed, or there is no folder of
// plugins at all) the site is served, the list shows the words alone, and the things keep their values.
$xDir = sys_get_temp_dir() . '/wge-test-xref-' . bin2hex(random_bytes(4));
$xSite = $xDir . '/site';
$xFolder = $xDir . '/plugins';
mkdir($xSite, 0775, true);
$xPut = static function (string $id, array $types) use ($xFolder): void {
    @mkdir($xFolder . '/' . $id, 0775, true);
    file_put_contents($xFolder . '/' . $id . '/plugin.json', json_encode(['version' => 1, 'id' => $id, 'name' => "合成の{$id}", 'permissions' => ['data-types'], 'types' => $types], JSON_UNESCAPED_UNICODE));
};
$xShows = $dataFixture['outward']['plugin']['types'];
$xPut('shows', $xShows);
$xPut('fake', [array_merge($xShows[0], ['label' => '偽の出展', 'page' => 'fake.html'])]);
$xPut('other', [['id' => 'stall', 'label' => '屋台', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]);
$xDecl = ['version' => 1, 'types' => [array_merge($dataFixture['outward']['declared'][0], ['page' => 'timetable.html'])]];
$xDb = TestDb::open('sqlite::memory:');
$xClock = 3_000_000;
$xNow = static function () use (&$xClock): int {
    return $xClock += 1000;
};
$xPlugins = Plugins::open($xDb, $xFolder, $xDecl);
$x = new Api($xDb, $xSite, $format, $renderer, $xNow, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: $xPlugins->resolve()['data'], plugins: $xPlugins);
$xp = static fn (string $path, array $body) => $x->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$xRead = static fn (string $path): string => (string) @file_get_contents($xSite . '/' . $path);
$xStates = static fn (): array => array_column($x->handle('GET', '/api/plugins', '', [])[1]['plugins'] ?? [], 'state', 'id');
$xEvent = static fn (): ?array => array_column(array_column($x->handle('GET', '/api/ping', '', [])[1]['types'] ?? [], null, 'id')['timetable']['fields'] ?? [], null, 'name')['event'] ?? null;
$xLinked = '<a href="exhibitors.html#chorus">合成のコーラス</a>';

// Off: the site runs, an unrelated plugin turns on all the same, the timetable is made and listed as words.
[$status] = $xp('/api/plugins/other/enable', ['permissions' => ['data-types']]);
check($status === 200 && ($xStates()['other'] ?? null) === 'on', 'a plugin types.json does not point to turns on while the one it points to is off: ' . json_encode($xStates()));
check(($xEvent()['absent'] ?? null) === true && $xEvent()['plugin'] === 'shows', 'off: the editor is told the ref points to nothing there');
$xp('/api/pages/timetable/load', ['initialSource' => "<Section>\n  <Collection type=\"timetable\" view=\"table\" />\n</Section>\n", 'meta' => ['title' => 'タイムテーブル', 'path' => 'timetable.html']]);
$xp('/api/pages/timetable/publish', ['revision' => 0]);
[$s1] = $xp('/api/pages/data-timetable-chorus/load', ['initialSource' => $entry(['name' => 'コーラス', 'event' => 'chorus']), 'create' => true]);
[$s2] = $xp('/api/pages/data-timetable-chorus/publish', ['revision' => 0]);
$xHtml = $xRead('timetable.html');
check($s1 === 200 && $s2 === 200 && str_contains($xHtml, 'コーラス') && !str_contains($xHtml, 'exhibitors.html') && !str_contains($xHtml, '合成のコーラス'), 'off: a thing pointing to it is saved and published, its list in words alone: ' . (preg_match('#<tr class="wge-data-row".*?</tr>#s', $xHtml, $m) === 1 ? $m[0] : 'no row'));

// On: linked, both ways the type says (its name links, the ref is the title of the thing pointed to).
[$status] = $xp('/api/plugins/shows/enable', ['permissions' => ['data-types']]);
$xp('/api/pages/exhibitors/load', ['initialSource' => "<Section>\n  <Collection type=\"exhibitor\" />\n</Section>\n", 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
$xp('/api/pages/exhibitors/publish', ['revision' => 0]);
$xp('/api/pages/data-exhibitor-chorus/load', ['initialSource' => $entry(['name' => '合成のコーラス']), 'create' => true]);
$xp('/api/pages/data-exhibitor-chorus/publish', ['revision' => 0]);
$xHtml = $xRead('timetable.html');
check($status === 200 && !isset($xEvent()['absent']) && str_contains($xHtml, $xLinked) && str_contains($xHtml, '<a href="exhibitors.html#chorus">コーラス</a>'), 'on: the timetable links to the plugin\'s thing: ' . (preg_match('#<tr class="wge-data-row".*?</tr>#s', $xHtml, $m) === 1 ? $m[0] : 'no row'));

// Turned off: the pages written again without the links; the thing keeps its value; turned on again, back.
[$status] = $xp('/api/plugins/shows/disable', []);
$xHtml = $xRead('timetable.html');
$xDraft = (string) $xDb->query("SELECT draft_source FROM pages WHERE id = 'data-timetable-chorus'")->fetchColumn();
check($status === 200 && !str_contains($xHtml, 'exhibitors.html') && !str_contains($xHtml, '合成のコーラス') && str_contains($xHtml, 'コーラス'), 'turned off: the timetable written again in words alone');
check(str_contains($xDraft, '"event":"chorus"'), 'and the thing pointing to it keeps its value: ' . json_encode($xDraft, JSON_UNESCAPED_UNICODE));
// Another plugin with a type of the same id (its own page): never the one pointed to, though the thing of that id is there.
[$status] = $xp('/api/plugins/fake/enable', ['permissions' => ['data-types']]);
$xHtml = $xRead('timetable.html');
check($status === 200 && ($xStates()['fake'] ?? null) === 'on' && ($xEvent()['absent'] ?? null) === true && !str_contains($xHtml, 'fake.html') && !str_contains($xHtml, '合成のコーラス'), 'another plugin\'s type of the same id is not pointed to: ' . json_encode([$xStates(), $xEvent()], JSON_UNESCAPED_UNICODE));
$xp('/api/plugins/fake/disable', []);
[$status] = $xp('/api/plugins/shows/enable', ['permissions' => ['data-types']]);
check($status === 200 && str_contains($xRead('timetable.html'), $xLinked), 'turned on again: linked as before');

// Its rights changed (waiting for an approval), broken, or no folder of plugins (a backup taken elsewhere): served, nothing linked.
$xDb->exec("UPDATE plugin_state SET permissions = '[]' WHERE id = 'shows'");
$xChanged = Plugins::open($xDb, $xFolder, $xDecl)->resolve();
check((array_column($xChanged['list'], 'state', 'id')['shows'] ?? null) === 'changed' && (array_column($xChanged['data']->forEditor()[0]['fields'], null, 'name')['event']['absent'] ?? null) === true, 'its rights changed: the ref points to nothing there, the rest as it is');
$xDb->exec("UPDATE plugin_state SET permissions = '[\"data-types\"]' WHERE id = 'shows'");
file_put_contents($xFolder . '/shows/plugin.json', '{"version": 1,');
$xBroken = Plugins::open($xDb, $xFolder, $xDecl)->resolve();
check((array_column($xBroken['list'], 'state', 'id')['shows'] ?? null) === 'broken' && $xBroken['data']->has('timetable') && (array_column($xBroken['data']->forEditor()[0]['fields'], null, 'name')['event']['absent'] ?? null) === true, 'broken: the same');
mkdir($xDir . '/alone', 0775, true);
$xAlone = new Api(TestDb::open('sqlite::memory:'), $xDir . '/alone', $format, $renderer, $xNow, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($xDecl));
$xa = static fn (string $path, array $body) => $xAlone->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$xa('/api/pages/timetable/load', ['initialSource' => "<Section>\n  <Collection type=\"timetable\" view=\"table\" />\n</Section>\n", 'meta' => ['title' => 'タイムテーブル', 'path' => 'timetable.html']]);
[$s1] = $xa('/api/pages/timetable/publish', ['revision' => 0]);
[$s2] = $xa('/api/pages/data-timetable-chorus/load', ['initialSource' => $entry(['name' => 'コーラス', 'event' => 'chorus']), 'create' => true]);
[$s3] = $xa('/api/pages/data-timetable-chorus/publish', ['revision' => 0]);
$xHtml = (string) @file_get_contents($xDir . '/alone/timetable.html');
check($s1 === 200 && $s2 === 200 && $s3 === 200 && str_contains($xHtml, 'コーラス') && !str_contains($xHtml, 'exhibitors.html'), 'no folder of plugins: types.json alone is served, the list in words: ' . json_encode([$s1, $s2, $s3]));
$x = $xAlone = $xDb = $xPlugins = null;
removeTree($xDir);

// ------------------------------------------------------- part 33: scripts on all the site's pages (plugins.md §8.6, A12; put before part 32, which came beside it)

// The right: a script on all pages asks viewer-script-all-pages besides viewer-script, exactly.
$alManifest = static fn (array $scripts, array $rights): array => ['version' => 1, 'id' => 'e', 'name' => 'e', 'permissions' => $rights, 'scripts' => $scripts];
check(Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'all']], ['viewer-script', 'viewer-script-all-pages'])) === null
    && Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'nav'], ['file' => 'b.js', 'on' => 'all']], ['viewer-script-all-pages', 'viewer-script'])) === null, 'a script on all pages: viewer-script and viewer-script-all-pages');
check((Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'all']], ['viewer-script']))[0] ?? null) === 'permissions' && (Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'all']], ['viewer-script-all-pages']))[0] ?? null) === 'permissions'
    && (Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'nav']], ['viewer-script', 'viewer-script-all-pages']))[0] ?? null) === 'permissions' && (Plugins::check('e', $alManifest([['file' => 'a.js', 'on' => 'everywhere']], ['viewer-script']))[0] ?? null) === 'scripts[0].on',
    'without the right for all pages, without viewer-script, the right without a script on all pages, or a kind of page WGE does not know: refused');
check(str_contains(Words::say(Plugins::RIGHTS['viewer-script-all-pages']), 'すべてのページ') && str_contains(Words::say(Plugins::RIGHTS['viewer-script-all-pages']), '入力中の内容') && str_contains(Words::say(Plugins::RIGHTS['viewer-script-all-pages']), 'カスタム HTML タグ')
    && str_contains(Words::say(Plugins::RIGHTS['viewer-script-all-pages']), 'フォームを送信したあとのページは除きます'), 'its words: all pages but the forms\' answers, what is typed in a form, the tag manager\'s own tags stopped');

// A site with its blog; its header without a menu (so nav's scripts go nowhere); a page three folders down,
// an English one, the page for addresses not found; eleven posts in a category (the contents' and the
// category's second pages, the latter five folders down).
$alDir = sys_get_temp_dir() . '/wge-test-all-pages-' . bin2hex(random_bytes(4));
$alSite = $alDir . '/site';
$alFolder = $alDir . '/plugins';
mkdir($alSite, 0775, true);
$alPut = static function (string $id, array $manifest, array $files) use ($alFolder): void {
    @mkdir($alFolder . '/' . $id, 0775, true);
    file_put_contents($alFolder . '/' . $id . '/plugin.json', json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
    foreach ($files as $name => $bytes) {
        file_put_contents($alFolder . '/' . $id . '/' . $name, $bytes);
    }
};
$alPut('everywhere', ['name' => 'どのページにも', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => [['file' => 'all.js', 'on' => 'all']]], ['all.js' => "// on every page\n"]);
$alPut('folding', ['name' => '開閉', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'fold.js', 'on' => 'nav']]], ['fold.js' => "// with a menu\n"]);
$alDb = TestDb::open('sqlite::memory:');
$alClock = 9_000_000;
$alApi = static function () use ($alDb, $alSite, $alFolder, $format, $renderer, $schema, &$alClock): Api {
    $plugins = Plugins::open($alDb, $alFolder, null);
    return new Api($alDb, $alSite, $format, $renderer, static function () use (&$alClock): int {
        return $alClock += 1000;
    }, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), plugins: $plugins);
};
$al = $alApi();
$alp = static function (string $path, array $body) use (&$al, $json): array {
    return $al->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};
$alr = static fn (string $path): string => (string) @file_get_contents($alSite . '/' . $path);
$alp('/api/pages/part-header/load', ['initialSource' => "<Section>\n  <Text>合成の祭</Text>\n</Section>\n"]);
$alp('/api/pages/part-header/publish', ['revision' => 0]);
foreach ([['top', 'index.html'], ['deep', 'a/b/c/x.html'], ['en-top', 'en/index.html']] as [$id, $path]) {
    $alp("/api/pages/{$id}/load", ['initialSource' => "<Text>合成の{$id}</Text>\n", 'meta' => ['title' => $id, 'path' => $path]]);
    $alp("/api/pages/{$id}/publish", ['revision' => 0]);
}
$alp('/api/pages/' . Site::NOT_FOUND . '/load', ['initialSource' => "<Text>見つかりません</Text>\n"]);
$alp('/api/pages/' . Site::NOT_FOUND . '/publish', ['revision' => 0]);
[, $alCat] = $alp('/api/terms', ['kind' => 'category', 'name' => 'お知らせ']);
for ($i = 1; $i <= 11; $i++) {
    $pid = sprintf('20261201-al%02d', $i);
    $alp("/api/pages/{$pid}/load", ['initialSource' => "<Text>記事 {$i}</Text>\n", 'meta' => ['title' => "記事 {$i}", 'date' => sprintf('2026-12-%02d', $i)]]);
    $alp("/api/pages/{$pid}/publish", ['revision' => 0]);
    $alp("/api/pages/{$pid}/terms", ['categories' => [$alCat['term']['id']], 'tags' => []]);
}
$alCatPath = 'blog/category/' . $alCat['term']['slug'] . '/';
// Each kind of page, and how it reaches the site's folder (the page for addresses not found from the host's root, standalone.md §8.2).
$alPages = ['index.html' => '', 'a/b/c/x.html' => '../../../', 'en/index.html' => '../', '404.html' => '/', 'blog/20261201-al01/index.html' => '../../', 'blog/index.html' => '../', 'blog/page/2/index.html' => '../../../', $alCatPath . 'index.html' => '../../../', $alCatPath . 'page/2/index.html' => '../../../../../'];
$alBefore = array_map(static fn (string $p): string => $alr($p), array_combine(array_keys($alPages), array_keys($alPages)));
check(array_filter($alBefore, static fn (string $h): bool => $h === '' || runsScript($h)) === [], 'every kind of page written, none with a script while the plugins are off: ' . json_encode(array_map('strlen', $alBefore)));

// The right asked for exactly: refused without it, taken with both.
[$status, $refused] = $alp('/api/plugins/everywhere/enable', ['permissions' => ['viewer-script']]);
[, $listed] = $al->handle('GET', '/api/plugins', '', []);
$alRow = array_column($listed['plugins'], null, 'id')['everywhere'] ?? [];
check($status === 409 && ($refused['reason'] ?? null) === 'permissions' && array_column($alRow['permissions'] ?? [], 'id') === ['viewer-script', 'viewer-script-all-pages'] && ($alRow['scripts'] ?? null) === [['file' => 'all.js', 'on' => 'all']], 'the list says both rights and the script\'s pages; turned on with viewer-script alone: refused');
[$status] = $alp('/api/plugins/everywhere/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
$alJs = "// on every page\n";
$alTag = '_wge/plugins/everywhere/all.js?v=' . substr(hash('sha256', $alJs), 0, 16) . '" integrity="sha384-' . base64_encode(hash('sha384', $alJs, true)) . '" defer></script>';
$alPolicy = "<meta http-equiv=\"Content-Security-Policy\" content=\"script-src https://fest.example/_wge/plugins/; object-src 'none'; base-uri 'none'\">\n";
$alMissing = [];
foreach ($alPages as $p => $up) {
    $h = $alr($p);
    if (!str_contains($h, '<script src="' . $up . $alTag) || !str_contains($h, $alPolicy) || str_contains($h, 'fold.js')) {
        $alMissing[] = $p;
    }
}
check($status === 200 && $alMissing === [] && $alr('_wge/plugins/everywhere/all.js') === $alJs, 'turned on, every kind of page loads it from its depth (five folders down too) under the policy; nav\'s script (no menu) on none: ' . json_encode($alMissing));
// A page with it differs only by the policy and the script's line.
check(str_replace([$alPolicy, '<script src="' . $alTag . "\n"], '', $alr('index.html')) === $alBefore['index.html'], 'and a page differs only by those two lines');
// Written again (as --rebuild does): the same; turned off: every page as before, to the byte.
$al->rebuildSite();
check(str_contains($alr($alCatPath . 'page/2/index.html'), '<script src="../../../../../' . $alTag) && str_contains($alr('404.html'), '<script src="/' . $alTag), 'the site written again: every page has it still');
[$status] = $alp('/api/plugins/everywhere/disable', []);
$alAfter = array_map(static fn (string $p): string => $alr($p), array_combine(array_keys($alPages), array_keys($alPages)));
check($status === 200 && $alAfter === $alBefore && !is_dir($alSite . '/_wge/plugins'), 'turned off: every page as before, to the byte, the script gone: ' . json_encode(array_keys(array_diff_assoc($alAfter, $alBefore))));

// A new version from some pages to all of them asks the new right: changed, nothing loaded until approved again.
[$status] = $alp('/api/plugins/folding/enable', ['permissions' => ['viewer-script']]);
$alPut('folding', ['name' => '開閉', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => [['file' => 'fold.js', 'on' => 'all']]], []);
$al = $alApi();
$al->rebuildSite();
[, $listed] = $al->handle('GET', '/api/plugins', '', []);
check($status === 200 && (array_column($listed['plugins'], null, 'id')['folding']['state'] ?? null) === 'changed' && !str_contains($alr('index.html'), 'fold.js'), 'a version going from the menu\'s pages to all of them: changed, on no page until approved again');
[$status] = $alp('/api/plugins/folding/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
check($status === 200 && str_contains($alr('a/b/c/x.html'), '<script src="../../../_wge/plugins/folding/fold.js'), 'approved again: on every page');
$alp('/api/plugins/folding/disable', []);

// Ten scripts a page at most: one more to turn on is refused (whichever its pages), and a new version past
// it is cut to ten on the pages, which are written.
$alPut('five', ['name' => '五つ', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => array_map(static fn (int $i): array => ['file' => "f{$i}.js", 'on' => 'all'], range(1, 5))], array_combine(array_map(static fn (int $i): string => "f{$i}.js", range(1, 5)), array_map(static fn (int $i): string => "// f{$i}\n", range(1, 5))));
$alPut('four', ['name' => '四つ', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => array_map(static fn (int $i): array => ['file' => "g{$i}.js", 'on' => 'all'], range(1, 4))], array_combine(array_map(static fn (int $i): string => "g{$i}.js", range(1, 5)), array_map(static fn (int $i): string => "// g{$i}\n", range(1, 5))));
$al = $alApi();
$alp('/api/plugins/five/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
$alp('/api/plugins/four/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
[$status] = $alp('/api/plugins/everywhere/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
[$s11, $many] = $alp('/api/plugins/folding/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
check($status === 200 && substr_count($alr('index.html'), '<script src=') === 10 && $s11 === 409 && ($many['reason'] ?? null) === 'scripts-many' && str_contains($many['problem']['message'] ?? '', '11 個') && !str_contains($alr('index.html'), 'fold.js'),
    'ten scripts on: the eleventh refused, said: ' . json_encode($many, JSON_UNESCAPED_UNICODE));
// A new version with one more (eleven): that version waits to be approved again (changed, scripts-many; the
// review of #256, 低-1), as one with new rights does; every other script is on the pages, none cut.
$alPut('four', ['name' => '四つ', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => array_map(static fn (int $i): array => ['file' => "g{$i}.js", 'on' => 'all'], range(1, 5))], []);
$al = $alApi();
$alLog = ini_set('error_log', $alDir . '/error.log');
$al->rebuildSite();
ini_set('error_log', (string) $alLog);
$alRows = array_column($al->pluginList(), null, 'id');
$alDeep = $alr($alCatPath . 'page/2/index.html');
check(($alRows['four']['state'] ?? null) === 'changed' && ($alRows['four']['reason'] ?? null) === 'scripts-many' && str_contains($alRows['four']['problem']['message'] ?? '', '4 個から 5 個') && str_contains($alRows['four']['problem']['message'] ?? '', '11 個')
    && ($alRows['five']['state'] ?? null) === 'on' && ($alRows['everywhere']['state'] ?? null) === 'on',
    'a new version past ten: it waits, why said in the list (the others on): ' . json_encode(array_map(static fn (array $r): array => array_intersect_key($r, array_flip(['state', 'reason', 'problem'])), $alRows), JSON_UNESCAPED_UNICODE));
check(substr_count($alDeep, '<script src=') === 6 && str_contains($alDeep, '/_wge/plugins/everywhere/all.js') && !str_contains($alDeep, '/_wge/plugins/four/') && !str_contains((string) @file_get_contents($alDir . '/error.log'), 'left out'),
    'the pages written with all the scripts of those on, none cut, nothing in the log: ' . (string) @file_get_contents($alDir . '/error.log'));
[$sFour, $four] = $alp('/api/plugins/four/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
check($sFour === 409 && ($four['reason'] ?? null) === 'scripts-many' && str_contains($four['problem']['message'] ?? '', '11 個'), 'approving it again is refused as turning one on past ten is: ' . json_encode($four, JSON_UNESCAPED_UNICODE));
// With it waiting, a plugin without scripts is turned on as before (it adds none), and so is one with a
// script that fits (seven); the one waiting is still refused (twelve).
$alPut('notes', ['name' => '覚え書き', 'permissions' => ['data-types'], 'types' => [['id' => 'memo', 'label' => '覚え書き', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], []);
$al = $alApi();
[$sNotes] = $alp('/api/plugins/notes/enable', ['permissions' => ['data-types']]);
[$sFold] = $alp('/api/plugins/folding/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
[$sFour, $four] = $alp('/api/plugins/four/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
check($sNotes === 200 && $sFold === 200 && $sFour === 409 && ($four['reason'] ?? null) === 'scripts-many' && str_contains($four['problem']['message'] ?? '', '12 個'),
    'one without scripts and one that fits turned on; the one waiting still refused: ' . json_encode([$sNotes, $sFold, $sFour, $four['problem']['message'] ?? null], JSON_UNESCAPED_UNICODE));
// Room made: the one waiting does not come on by itself (its approval is forgotten and said, as for a name freed).
$alp('/api/plugins/folding/disable', []);
[$sOff, $off] = $alp('/api/plugins/five/disable', []);
check($sOff === 200 && array_column($off['offToo'] ?? [], 'id') === ['four'] && (array_column($al->pluginList(), 'state', 'id')['four'] ?? null) === 'off', 'room made: the one waiting is off, said: ' . json_encode($off['offToo'] ?? null, JSON_UNESCAPED_UNICODE));
$alp('/api/plugins/everywhere/disable', []);
$alp('/api/plugins/notes/disable', []);
// The renderer takes as many (JS and PHP), as the server cuts them to.
preg_match('/const MAX_SCRIPTS = (\d+);/', (string) file_get_contents($packages . '/source/js/render.mjs'), $alMax);
check((new ReflectionClassConstant(Renderer::class, 'MAX_SCRIPTS'))->getValue() === Plugins::MAX_PAGE_SCRIPTS && (int) ($alMax[1] ?? 0) === Plugins::MAX_PAGE_SCRIPTS, 'the scripts a page loads at most: the same in Plugins and both renderers');

// The scripts of the plugins that are on always fit a page, whatever new versions bring (plugins.md §8.6.1
// の 5): so a page is never cut (Api::pageScripts keeps its cut as a guard only). Plugins driven directly,
// each case in its own folder and database. Each of $n scripts on all pages.
$capPut = static function (string $dir, string $id, int $n): void {
    @mkdir($dir . '/' . $id, 0775, true);
    $scripts = array_map(static fn (int $i): array => ['file' => "s{$i}.js", 'on' => 'all'], range(1, $n));
    file_put_contents($dir . '/' . $id . '/plugin.json', json_encode(['version' => 1, 'id' => $id, 'name' => '名前 ' . $id, 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => $scripts]));
    foreach ($scripts as $s) {
        file_put_contents($dir . '/' . $id . '/' . $s['file'], "// {$id}\n");
    }
};
$capRights = ['viewer-script', 'viewer-script-all-pages'];
// Whether it holds: ten at most, and each script of each plugin on among them; and the states by id.
$capHolds = static function (Plugins $pl): bool {
    $r = $pl->resolve();
    $files = array_map(static fn (array $s): string => $s['plugin'] . '/' . $s['file'], $r['scripts']);
    foreach ($r['list'] as $row) {
        foreach ($row['state'] === 'on' ? $row['scripts'] ?? [] : [] as $s) {
            if (!in_array($row['id'] . '/' . $s['file'], $files, true)) {
                return false;
            }
        }
    }
    return count($files) <= Plugins::MAX_PAGE_SCRIPTS;
};
$capStates = static fn (Plugins $pl): array => array_map(static fn (array $r): string => $r['state'] . (isset($r['reason']) ? ':' . $r['reason'] : ''), array_column($pl->resolve()['list'], null, 'id'));
$capCase = static function (string $name) use ($alDir): array {
    $dir = $alDir . '/cap-' . $name;
    mkdir($dir, 0775, true);
    return [$dir, TestDb::open('sqlite::memory:')];
};

// The review's case: aa (4), zz-consent (1, a consent banner), bb (4) on; cc (2) refused; then new versions of
// aa and bb with five each (eleven), the same rights. Those that grew wait, by id, until it fits: aa. The
// consent banner, which did not change, stays on every page.
[$capDir, $capDb] = $capCase('review');
$capPut($capDir, 'aa', 4);
$capPut($capDir, 'zz-consent', 1);
$capPut($capDir, 'bb', 4);
$capPut($capDir, 'cc', 2);
$pl = Plugins::open($capDb, $capDir, null);
$capOn = [$pl->enable('aa', $capRights, 1), $pl->enable('zz-consent', $capRights, 2), $pl->enable('bb', $capRights, 3)];
$capCc = $pl->enable('cc', $capRights, 4);
check($capOn === [null, null, null] && ($capCc[0] ?? null) === 409 && ($capCc[1]['reason'] ?? null) === 'scripts-many' && str_contains($capCc[1]['problem']['message'] ?? '', '11 個') && $capHolds($pl),
    'nine on, the eleventh refused: ' . json_encode([$capOn, $capCc], JSON_UNESCAPED_UNICODE));
$capPut($capDir, 'aa', 5);
$capPut($capDir, 'bb', 5);
$pl = Plugins::open($capDb, $capDir, null);
$capAa = array_column($pl->resolve()['list'], null, 'id')['aa'] ?? [];
check($capStates($pl) === ['aa' => 'changed:scripts-many', 'bb' => 'on', 'cc' => 'off', 'zz-consent' => 'on'] && $capHolds($pl) && in_array('zz-consent/s1.js', array_map(static fn (array $s): string => $s['plugin'] . '/' . $s['file'], $pl->resolve()['scripts']), true)
    && ($capAa['problem']['key'] ?? null) === 'scripts' && str_contains($capAa['problem']['message'] ?? '', '4 個から 5 個') && str_contains($capAa['problem']['message'] ?? '', '11 個'),
    'new versions past ten: aa waits (the first by id of those that grew), the consent banner stays: ' . json_encode([$capStates($pl), $capAa['problem'] ?? null], JSON_UNESCAPED_UNICODE));
// Room made by turning bb off: aa does not come on by itself (its approval forgotten, said).
$capForgot = [];
check($pl->disable('bb', $capForgot) === null && $capForgot === ['aa'] && $capStates(Plugins::open($capDb, $capDir, null))['aa'] === 'off', 'room made: the one waiting is off, said: ' . json_encode($capForgot));

// A plugin that had fewer scripts when another was approved counts from there: a (5) and b (5) on; a's
// version with one; c (4) on (ten); a's with five again. a grew since c was approved, so a waits, not c.
[$capDir, $capDb] = $capCase('shrunk');
$capPut($capDir, 'a', 5);
$capPut($capDir, 'b', 5);
$capPut($capDir, 'c', 4);
$pl = Plugins::open($capDb, $capDir, null);
$capOn = [$pl->enable('a', $capRights, 1), $pl->enable('b', $capRights, 2)];
$capPut($capDir, 'a', 1);
$pl = Plugins::open($capDb, $capDir, null);
$capOn[] = $pl->enable('c', $capRights, 3);
$capPut($capDir, 'a', 5);
$pl = Plugins::open($capDb, $capDir, null);
check($capOn === [null, null, null] && $capStates($pl) === ['a' => 'changed:scripts-many', 'b' => 'on', 'c' => 'on'] && $capHolds($pl), 'one that shrank and grew again after another was approved waits: ' . json_encode([$capOn, $capStates($pl)]));

// One approved but not on when another was approved (its folder taken away, a plugin.json that cannot be
// read, one waiting) counts as none from there: h (5) and a (5) on; h's folder away; z (1) on; h put back.
// h waits, not z, which did not change.
[$capDir, $capDb] = $capCase('away');
$capPut($capDir, 'h', 5);
$capPut($capDir, 'a', 5);
$capPut($capDir, 'z', 1);
$pl = Plugins::open($capDb, $capDir, null);
$capOn = [$pl->enable('h', $capRights, 1), $pl->enable('a', $capRights, 2)];
removeTree($capDir . '/h');
$pl = Plugins::open($capDb, $capDir, null);
$capOn[] = $pl->enable('z', $capRights, 3);
$capPut($capDir, 'h', 5);
$pl = Plugins::open($capDb, $capDir, null);
$capH = array_column($pl->resolve()['list'], null, 'id')['h'] ?? [];
check($capOn === [null, null, null] && $capStates($pl) === ['a' => 'on', 'h' => 'changed:scripts-many', 'z' => 'on'] && $capHolds($pl) && str_contains($capH['problem']['message'] ?? '', 'このプラグインを加えると') && str_contains($capH['problem']['message'] ?? '', '11 個'),
    'one away when another was approved, put back: it waits, not the other: ' . json_encode([$capOn, $capStates($pl), $capH['problem'] ?? null], JSON_UNESCAPED_UNICODE));

// Counted whenever they fit (the second review of #256, L1 and I1): approvals from before the count
// (NULL, as an update leaves them), the site at nine; read once (any request), then aa and bb grow to five.
// Those that grew since they last fitted wait, by id: aa; the consent banner, approved last, stays.
$capCounts = static fn (PDO $db): array => array_map(static fn (mixed $n): ?int => $n === null ? null : (int) $n, array_column($db->query('SELECT id, scripts FROM plugin_state ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'scripts', 'id'));
[$capDir, $capDb] = $capCase('update');
foreach (['aa' => 4, 'bb' => 4, 'zz-consent' => 1] as $id => $n) {
    $capPut($capDir, $id, $n);
}
$pl = Plugins::open($capDb, $capDir, null);
foreach (['aa', 'bb', 'zz-consent'] as $i => $id) {
    $pl->enable($id, $capRights, $i + 1);
}
$capDb->exec('UPDATE plugin_state SET scripts = NULL');
$capStates($pl);
$capRead = $capCounts($capDb);
$capPut($capDir, 'aa', 5);
$capPut($capDir, 'bb', 5);
$pl = Plugins::open($capDb, $capDir, null);
check($capRead === ['aa' => 4, 'bb' => 4, 'zz-consent' => 1] && $capStates($pl) === ['aa' => 'changed:scripts-many', 'bb' => 'on', 'zz-consent' => 'on'] && $capHolds($pl),
    'approvals not counted, read once while they fit: counted then; the consent banner stays when two grow: ' . json_encode([$capRead, $capStates($pl)]));

// One grown and fitting is counted so: aa to five (ten); then bb to five (eleven). bb grew last, and waits.
[$capDir, $capDb] = $capCase('fitting');
foreach (['aa' => 4, 'bb' => 4, 'zz-consent' => 1] as $id => $n) {
    $capPut($capDir, $id, $n);
}
$pl = Plugins::open($capDb, $capDir, null);
foreach (['aa', 'bb', 'zz-consent'] as $i => $id) {
    $pl->enable($id, $capRights, $i + 1);
}
$capPut($capDir, 'aa', 5);
$pl = Plugins::open($capDb, $capDir, null);
$capTen = [$capStates($pl), $capCounts($capDb)];
$capPut($capDir, 'bb', 5);
$pl = Plugins::open($capDb, $capDir, null);
$capBb = array_column($pl->resolve()['list'], null, 'id')['bb'] ?? [];
check($capTen === [['aa' => 'on', 'bb' => 'on', 'zz-consent' => 'on'], ['aa' => 5, 'bb' => 4, 'zz-consent' => 1]] && $capStates($pl) === ['aa' => 'on', 'bb' => 'changed:scripts-many', 'zz-consent' => 'on'] && str_contains($capBb['problem']['message'] ?? '', '4 個から 5 個'),
    'one grown and fitting is counted at five; the one that grew after it waits: ' . json_encode([$capTen, $capStates($pl), $capBb['problem'] ?? null], JSON_UNESCAPED_UNICODE));
// Read again with nothing changed: nothing written (SQLite counts the rows a connection changed).
if (TestDb::sqliteOnly('the rows a connection changed')) {
    $capPut($capDir, 'bb', 4);
    $pl = Plugins::open($capDb, $capDir, null);
    $capStates($pl);
    $capBefore = (int) $capDb->query('SELECT total_changes()')->fetchColumn();
    $capStates(Plugins::open($capDb, $capDir, null));
    $capStates(Plugins::open($capDb, $capDir, null));
    check((int) $capDb->query('SELECT total_changes()')->fetchColumn() === $capBefore, 'read again with nothing changed: no row written');
}
// Two requests at once: one that read the folders before a new version does not write its count back
// over the one that read them after (the counts are written only from what is still on the disk).
$capPut($capDir, 'bb', 4);
$capOld = Plugins::open($capDb, $capDir, null);
$capPut($capDir, 'aa', 4);
$capNew = Plugins::open($capDb, $capDir, null);
$capStates($capNew);
$capAfterNew = $capCounts($capDb);
$capStates($capOld);
check($capAfterNew === ['aa' => 4, 'bb' => 4, 'zz-consent' => 1] && $capCounts($capDb) === $capAfterNew, 'a request that read the folders before a change does not write its counts back: ' . json_encode([$capAfterNew, $capCounts($capDb)]));
$capOld = $capNew = null;
// A change tried first (as one added from the screen is, with aa away there) writes no count.
Plugins::open($capDb, $capDir, null)->resolve(null, ['aa' => null]);
check($capCounts($capDb) === $capAfterNew, 'a change tried first writes no count: ' . json_encode($capCounts($capDb)));

// Approvals with no count (made before it was kept, or put in the database by hand), never fitting since:
// none grew; the one approved last waits, then the one before it, until it fits.
[$capDir, $capDb] = $capCase('uncounted');
foreach (['p1', 'p2', 'p3'] as $i => $id) {
    $capPut($capDir, $id, 4);
}
$pl = Plugins::open($capDb, $capDir, null);
foreach (['p3' => 1000, 'p1' => 2000, 'p2' => 3000] as $id => $at) {
    $capDb->prepare('INSERT INTO plugin_state (id, permissions, approved_at) VALUES (?, ?, ?)')->execute([$id, json_encode($capRights), $at]);
}
$pl = Plugins::open($capDb, $capDir, null);
$capP2 = array_column($pl->resolve()['list'], null, 'id')['p2'] ?? [];
check($capStates($pl) === ['p1' => 'on', 'p2' => 'changed:scripts-many', 'p3' => 'on'] && $capHolds($pl) && str_contains($capP2['problem']['message'] ?? '', 'あとから有効にした') && str_contains($capP2['problem']['message'] ?? '', '12 個'),
    'with no counts, the one approved last waits: ' . json_encode([$capStates($pl), $capP2['problem'] ?? null], JSON_UNESCAPED_UNICODE));
// Turning one on keeps the count of each that is on (so it counts from there).
check($pl->enable('p2', $capRights, 4) !== null && $pl->disable('p3') === null && $pl->enable('p2', $capRights, 5) === null
    && array_map('intval', array_column($capDb->query('SELECT id, scripts FROM plugin_state ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'scripts', 'id')) === ['p1' => 4, 'p2' => 4], 'turned on: the counts of those on are kept: ' . json_encode($capDb->query('SELECT id, scripts FROM plugin_state ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));

// Any order of new versions, versions that cannot be read, turning on and off (a fixed seed): it always
// holds, and the cap is met often; and one waits only for having more than when counted (the second rule,
// the one approved last, is for approvals never counted: none here).
[$capDir, $capDb] = $capCase('random');
mt_srand(20261212);
$capIds = ['r1', 'r2', 'r3', 'r4', 'r5', 'r6', 'r7', 'r8'];
foreach ($capIds as $id) {
    $capPut($capDir, $id, mt_rand(2, 5));
}
$capBroke = [];
$capMet = 0;
for ($step = 1; $step <= 600; $step++) {
    $id = $capIds[mt_rand(0, count($capIds) - 1)];
    // A new version (3 in 10), turning on (4), off (2), a version that cannot be read (1).
    $r = mt_rand(0, 9);
    $what = $r < 3 ? 0 : ($r < 7 ? 1 : ($r < 9 ? 2 : 3));
    if ($what === 0) {
        $capPut($capDir, $id, mt_rand(1, 5));
    } elseif ($what === 3) {
        file_put_contents($capDir . '/' . $id . '/plugin.json', '{');
    }
    $pl = Plugins::open($capDb, $capDir, null);
    $said = $what === 1 ? $pl->enable($id, $capRights, $step) : ($what === 2 ? $pl->disable($id) : null);
    $pl = Plugins::open($capDb, $capDir, null);
    $last = array_column(array_filter($pl->resolve()['list'], static fn (array $r): bool => str_contains($r['problem']['message'] ?? '', 'あとから有効にした')), 'id');
    if (!$capHolds($pl) || $last !== []) {
        $capBroke[] = [$step, $what, $id, $capStates($pl), $last];
    }
    if (($said[1]['reason'] ?? null) === 'scripts-many' || in_array('changed:scripts-many', $capStates($pl), true)) {
        $capMet++;
    }
}
check($capBroke === [] && $capMet >= 30, 'any order: the scripts of those on always fit, none waits by the second rule (the cap met ' . $capMet . ' times): ' . json_encode(array_slice($capBroke, 0, 3)));
$pl = $capDb = null;

// A database whose table was made before the count (2026-12-12): the column is added, its approvals kept.
if (TestDb::sqliteOnly('a table of an older version, made by hand')) {
    [$capDir] = $capCase('older');
    $capPut($capDir, 'old', 2);
    $capOld = new PDO('sqlite:' . $capDir . '/old.sqlite');
    $capOld->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $capOld->exec('CREATE TABLE plugin_state ( id TEXT PRIMARY KEY, permissions TEXT NOT NULL, approved_at INTEGER NOT NULL )');
    $capOld->exec("INSERT INTO plugin_state VALUES ('old', '[\"viewer-script\",\"viewer-script-all-pages\"]', 1000)");
    $pl = Plugins::open($capOld, $capDir, null);
    check(in_array('scripts', array_column($capOld->query('PRAGMA table_info(plugin_state)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true) && $capStates($pl) === ['old' => 'on'] && $capHolds($pl), 'an older table: the count\'s column added, the approval kept');
    $pl = $capOld = null;
}
// A count that cannot be written: taken back whole, nothing left open on the connection. PDO of PHP 8.3
// does not know of a transaction begun by exec(), and this one stayed open to the request's end there.
if (TestDb::sqliteOnly('a write made to fail by a trigger')) {
    [$capDir, $capDb] = $capCase('unwritten');
    $capPut($capDir, 'aa', 1);
    Plugins::open($capDb, $capDir, null)->enable('aa', $capRights, 1);
    $capPut($capDir, 'aa', 2);
    $capDb->exec("CREATE TRIGGER no_counts BEFORE UPDATE ON plugin_state BEGIN SELECT RAISE(ABORT, 'not now'); END");
    $capLog = ini_set('error_log', '/dev/null');
    $capSaid = $capStates(Plugins::open($capDb, $capDir, null));
    ini_set('error_log', (string) $capLog);
    try {
        $capDb->exec('BEGIN IMMEDIATE');
        $capDb->exec('COMMIT');
        $capFree = true;
    } catch (\Throwable $e) {
        $capDb->exec('ROLLBACK');
        $capFree = $e->getMessage();
    }
    check($capFree === true && $capSaid === ['aa' => 'on'] && $capCounts($capDb) === ['aa' => 1], 'a count not written leaves no transaction open: ' . json_encode([$capFree, $capSaid, $capCounts($capDb)]));
    $capDb->exec('DROP TRIGGER no_counts');
    $capStates(Plugins::open($capDb, $capDir, null));
    check($capCounts($capDb) === ['aa' => 2], 'and it is written the next time: ' . json_encode($capCounts($capDb)));
    $capDb = null;
}
// Google Analytics on the same pages: the category's second page, five folders down, has it too (it was not
// written while the renderer took four folders up at most).
$alGa = new Api($alDb, $alSite, $format, $renderer, static function () use (&$alClock): int {
    return $alClock += 1000;
}, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), analytics: 'G-T1ABC2DE3F');
$alGa->rebuildSite();
check(str_contains($alr($alCatPath . 'page/2/index.html'), '<script src="../../../../../_wge/analytics.js?v=') && str_contains($alr('blog/page/2/index.html'), '<script src="../../../_wge/analytics.js?v='), 'Google Analytics on a category\'s second page, five folders down, and on the contents\' second');
$al = $alDb = $alGa = null;
removeTree($alDir);

// ------------------------------------------------------- part 32: the public pages' accessibility (rendering.md §7.22)

// A list's stacked table names each cell by its column, as a Table does (the shared fixtures); without
// narrow="stack", as before.
$axDecl = ['version' => 1, 'types' => [['id' => 'slot', 'label' => '合成の枠', 'title' => 'name', 'fields' => [
    ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true],
    ['name' => 'time', 'label' => '時間', 'type' => 'text'],
], 'sort' => ['time'], 'table' => ['time', 'name']]]];
$axDir = sys_get_temp_dir() . '/wge-test-a11y-' . bin2hex(random_bytes(4));
mkdir($axDir);
$ax = new Api(TestDb::open('sqlite::memory:'), $axDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($axDecl));
$axp = static fn (string $path, array $body): array => $ax->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$axp('/api/pages/data-slot-a/load', ['initialSource' => $entry(['name' => '合成の開会', 'time' => '09:00']), 'create' => true]);
$axp('/api/pages/data-slot-a/publish', ['revision' => 0]);
$axp('/api/pages/tables/load', ['initialSource' => "<Section>\n  <Collection type=\"slot\" view=\"table\" narrow=\"stack\" />\n  <Collection type=\"slot\" view=\"table\" />\n</Section>\n", 'meta' => ['title' => '表', 'path' => 'tables.html']]);
[$axStatus] = $axp('/api/pages/tables/publish', ['revision' => 0]);
$axHtml = (string) @file_get_contents($axDir . '/tables.html');
check($axStatus === 200 && str_contains($axHtml, '<td><span class="wge-table-label" aria-hidden="true">時間</span>09:00</td><td><span class="wge-table-label" aria-hidden="true">名前</span>合成の開会</td>'), 'a list\'s stacked table names each cell by its column: ' . $axHtml);
check(substr_count($axHtml, 'wge-table-label') === 2, 'and only the stacked one');
$ax = null;
removeTree($axDir);

// A page in a language whose own header or footer is not published has the main language's: the
// part says its language (i18n.md §5). Once its own is published, the page's language is the part's.
$hlDir = sys_get_temp_dir() . '/wge-test-a11y-lang-' . bin2hex(random_bytes(4));
mkdir($hlDir);
$hl = new Api(TestDb::open('sqlite::memory:'), $hlDir, $format, $renderer, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema, ['ja', 'en']));
$hlp = static fn (string $path, array $body): array => $hl->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$hlPublish = static function (string $id, string $source, ?array $meta = null) use ($hlp): int {
    $hlp("/api/pages/{$id}/load", ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]));
    return $hlp("/api/pages/{$id}/publish", ['revision' => 0])[0];
};
$hlRead = static fn (string $path): string => (string) @file_get_contents($hlDir . '/' . $path);
$hlStatus = [
    $hlPublish('top', "<Text>トップ</Text>\n", ['title' => 'トップ', 'path' => 'index.html']),
    $hlPublish('part-header', "<SkipLink>本文へ移動</SkipLink>\n<Text>合成の祭</Text>\n"),
    $hlPublish('part-footer', "<Text>© 合成</Text>\n"),
    $hlPublish('en-top', "<Text>Top</Text>\n", ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']),
];
$hlEn = $hlRead('en/index.html');
check($hlStatus === [200, 200, 200, 200] && str_contains($hlEn, '<html lang="en">') && str_contains($hlEn, "<header class=\"wge-site-header\" lang=\"ja\">\n") && str_contains($hlEn, "<footer class=\"wge-site-footer\" lang=\"ja\">\n"), 'an English page with the Japanese header and footer: they say so: ' . $hlEn);
check(str_contains($hlRead('index.html'), "<header class=\"wge-site-header\">\n") && str_contains($hlRead('index.html'), "<footer class=\"wge-site-footer\">\n"), 'the Japanese page\'s are its own language: nothing said');
check($hlPublish('part-header-en', "<SkipLink>Skip to main content</SkipLink>\n<Text>Synthetic</Text>\n") === 200, 'the English header published');
$hlEn = $hlRead('en/index.html');
check(str_contains($hlEn, "<header class=\"wge-site-header\">\n") && str_contains($hlEn, 'Skip to main content') && str_contains($hlEn, "<footer class=\"wge-site-footer\" lang=\"ja\">\n"), 'with its own header, the English page\'s header says nothing; its footer still does');
$hl = null;
removeTree($hlDir);

// The blog of a site whose main language is English (i18n.md §1): its pages say so, and its own words
// (the way back, the posts on either side, the dates, the lists' pages) are English.
$beDir = sys_get_temp_dir() . '/wge-test-a11y-blog-' . bin2hex(random_bytes(4));
mkdir($beDir);
$be = new Api(TestDb::open('sqlite::memory:'), $beDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('Synthetic news', $format, $renderer, 'https://fest.example/blog/'), site: new Site('Synthetic', $schema, ['en', 'ja']));
$bep = static fn (string $path, array $body): array => $be->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$beRead = static fn (string $path): string => (string) @file_get_contents($beDir . '/' . $path);
$bep('/api/pages/top/load', ['initialSource' => "<Text>Home</Text>\n", 'meta' => ['title' => 'Home', 'path' => 'index.html']]);
$bep('/api/pages/top/publish', ['revision' => 0]);
[, $beTerm] = $bep('/api/terms', ['kind' => 'category', 'name' => 'News']);
$beStatus = [];
foreach ([['20261101-aaaa', 'The first post', '2026-11-01'], ['20261120-bbbb', 'The second post', '2026-11-20']] as [$id, $title, $date]) {
    $bep("/api/pages/{$id}/load", ['initialSource' => "<Section>\n  <Text>Body</Text>\n</Section>\n", 'meta' => ['title' => $title, 'date' => $date]]);
    $beStatus[] = $bep("/api/pages/{$id}/terms", ['categories' => [$beTerm['term']['id'] ?? 0], 'tags' => []])[0];
    $beStatus[] = $bep("/api/pages/{$id}/publish", ['revision' => 0])[0];
}
$beContents = $beRead('blog/index.html');
$bePost = $beRead('blog/20261101-aaaa/index.html');
$beCategory = $beRead('blog/category/news/index.html');
check($beStatus === [200, 200, 200, 200], 'two English posts in a category, published: ' . json_encode($beStatus));
check(str_contains($beContents, '<html lang="en">') && str_contains($beContents, '<time class="wge-posts-date" datetime="2026-11-20">November 20, 2026</time>') && str_contains($beContents, '<nav class="wge-posts-categories" aria-label="Categories">') && str_contains($beContents, 'RSS feed'), 'the contents page is in English: ' . $beContents);
check(str_contains($beRead('blog/style.css'), 'content: "This is an RSS feed, for getting news of new posts.') && !str_contains($beRead('blog/style.css'), 'RSS フィード') && str_contains($beRead('blog/feed.xml'), '<?xml-stylesheet type="text/css" href="style.css?v='), 'the feed opened in a browser says what it is in English (blog.md §17)');
check(str_contains($bePost, '<html lang="en">') && str_contains($bePost, '<a href="../"><span aria-hidden="true">‹&nbsp;</span>Synthetic news</a>') && str_contains($bePost, '<nav class="wge-post-pager" aria-label="Previous and next posts">')
    && str_contains($bePost, '<span class="wge-post-pager-label">Next post<span aria-hidden="true">&nbsp;›</span></span>') && str_contains($bePost, '<span aria-hidden="true">‹&nbsp;</span>All posts</a>') && str_contains($bePost, '<ul class="wge-post-categories" aria-label="Categories">'), 'a post is in English: ' . $bePost);
check(str_contains($beCategory, '<html lang="en">') && str_contains($beCategory, '<title>Category: News – Synthetic</title>') && str_contains($beCategory, '<meta property="og:title" content="Category: News">'), 'a category\'s page is in English, titled with the site\'s name (rendering.md §5.2): ' . $beCategory);
$beAll = $beContents . $bePost . $beCategory;
check(preg_match('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $beAll) !== 1, 'no Japanese word is left on them');
$be = null;
removeTree($beDir);

// ------------------------------------------------------- part 33: the headings' sizes (rendering.md §8)

// The headings' sizes (fontSize.h1-h3, rendering.md §4.1): written to the site's stylesheet and the
// blog's, only those the theme has; a stylesheet written before them is written again by a rebuild.
$hsTheme = json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true);
$hsTheme['fontSize']['h2'] = '1.75rem';
$hsDir = sys_get_temp_dir() . '/wge-test-heading-sizes-' . bin2hex(random_bytes(4));
mkdir($hsDir);
$hs = new Api(TestDb::open('sqlite::memory:'), $hsDir, $format, Renderer::fromFiles($packages . '/source', $hsTheme), siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), blog: new Blog('合成のブログ', $format, Renderer::fromFiles($packages . '/source', $hsTheme), 'https://fest.example/blog/'));
$hsPost = static fn (string $path, array $body): array => $hs->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$hsPost('/api/pages/top/load', ['initialSource' => "<Heading level=\"2\">合成の見出し</Heading>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
[$hs1] = $hsPost('/api/pages/top/publish', ['revision' => 0]);
$hsPost('/api/pages/20261212-aaaa/load', ['initialSource' => "<Text>合成の本文</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-12']]);
[$hs2] = $hsPost('/api/pages/20261212-aaaa/publish', ['revision' => 0]);
$hsCss = [(string) @file_get_contents($hsDir . '/style.css'), (string) @file_get_contents($hsDir . '/blog/style.css')];
$hsVar = "  --wge-font-size-h2: 1.75rem;\n";
$hsRule = 'h2.wge-heading { font-size: min(var(--wge-font-size-h2, 1.4375rem), max(1.1875rem, 5vw)); }';
check($hs1 === 200 && $hs2 === 200 && str_ends_with($hsCss[1], $hsCss[0]) && str_starts_with($hsCss[1], '/* The blog\'s feed ') && !str_contains($hsCss[0], 'rss {') && str_contains($hsCss[0], $hsVar) && str_contains($hsCss[0], $hsRule) && !str_contains($hsCss[0], '--wge-font-size-h1:') && !str_contains($hsCss[0], '--wge-font-size-h3:'),
    'a heading\'s size the theme has is in the site\'s stylesheet and the blog\'s, the others left to base.css');
// As the version before 2026-12-12 wrote it: no size of the theme's, the heading's size fixed.
file_put_contents($hsDir . '/style.css', str_replace([$hsVar, $hsRule], ['', 'h2.wge-heading { font-size: clamp(1.1875rem, 5vw, 1.4375rem); }'], $hsCss[0]));
$hsOld = (string) file_get_contents($hsDir . '/style.css');
$hs->rebuildSite();
check(!str_contains($hsOld, $hsRule) && file_get_contents($hsDir . '/style.css') === $hsCss[0], 'a stylesheet written before the headings\' sizes is written again with them by a rebuild');
$hs = null;
removeTree($hsDir);

// The site's name in the pages' <title> (rendering.md §5.2), in a file of its own.
require __DIR__ . '/test-titles.php';

// ------------------------------------------------------- part 34: WebP pictures (media.md §10)

// A WebP as a browser writes it: RIFF, its length (the file's, less 8), WEBP, then its chunks. A
// lossless one of 3×2 here (the VP8L header: its sign, then the width and height less one in 14 bits).
$wpChunk = static fn (string $id, string $data): string => $id . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
$wpFile = static fn (string ...$chunks): string => 'RIFF' . pack('V', 4 + strlen(implode('', $chunks))) . 'WEBP' . implode('', $chunks);
$wpLossless = $wpFile($wpChunk('VP8L', "\x2f" . pack('V', 2 | (1 << 14)) . str_repeat("\x11", 12)));
check(Api::imageType($wpLossless) === 'webp' && Api::imageType($wpFile($wpChunk('VP8X', str_repeat("\0", 10)), $wpChunk('VP8L', "\x2f" . str_repeat("\0", 8)))) === 'webp'
    && Api::imageType($wpFile($wpChunk('VP8 ', str_repeat("\0", 21)))) === 'webp', 'a WebP as browsers write it (VP8L, VP8X, VP8) is a WebP');
foreach ([
    'cut short' => substr($wpLossless, 0, -3),
    'with something after it' => $wpLossless . '<html><script>alert(1)</script>',
    'a length of nothing' => 'RIFF' . "\0\0\0\0" . 'WEBPVP8 ',
    'a first chunk of no picture' => $wpFile($wpChunk('ABCD', str_repeat("\0", 10))),
    'only its head' => 'RIFF' . pack('V', 4) . 'WEBP',
] as $what => $bad) {
    check(Api::imageType($bad) === null, "a WebP {$what} is not taken as one");
}
// Sent: kept with its size read from its head (no GD needed); one with something after it refused.
$wpDir = sys_get_temp_dir() . '/wge-test-webp-' . bin2hex(random_bytes(4));
mkdir($wpDir . '/site', 0775, true);
$wpDb = TestDb::open('sqlite::memory:');
$wp = new Api($wpDb, $wpDir . '/site', $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema, null, Site::parseShare('', '/img/ogp.png', '')));
$wpp = static fn (string $path, array $body): array => $wp->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$wpr = static fn (string $path): string => (string) @file_get_contents($wpDir . '/site/' . $path);
[$status, $body] = $wpp('/api/media', ['data' => base64_encode($wpLossless)]);
check($status === 200 && str_ends_with($body['src'] ?? '', '.webp') && ($body['width'] ?? null) === 3 && ($body['height'] ?? null) === 2, 'a WebP sent is kept, its width and height read from its head: ' . json_encode($body));
$wpWebp = (string) ($body['src'] ?? '');
[$status, $body] = $wpp('/api/media', ['data' => base64_encode($wpLossless . '<html>')]);
check($status === 415 && ($body['reason'] ?? null) === 'not-image', 'a WebP with something after it is refused');
// A WebP whose head cannot be read (a VP8 chunk without its picture's mark) is refused as broken; any
// picture whose head says more than 40 million pixels or a side over 20,000 is refused (media.md §10.2 の 7).
[$status, $body] = $wpp('/api/media', ['data' => base64_encode($wpFile($wpChunk('VP8 ', str_repeat("\0", 21))))]);
check($status === 415 && ($body['reason'] ?? null) === 'not-image', 'a WebP whose size cannot be read is refused: ' . json_encode([$status, $body]));
$wpBig = static fn (int $w, int $h): string => $wpFile($wpChunk('VP8L', "\x2f" . pack('V', ($w - 1) | (($h - 1) << 14)) . str_repeat("\x11", 12)));
$wpIhdr = static fn (int $w, int $h): string => "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0) . pack('N', crc32('IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)));
foreach (['a WebP of 16384×16384' => $wpBig(16384, 16384), 'a PNG of 8000×6000' => $wpIhdr(8000, 6000), 'a PNG of 20001×10' => $wpIhdr(20001, 10)] as $what => $bytes) {
    [$status, $body] = $wpp('/api/media', ['data' => base64_encode($bytes)]);
    check($status === 413 && ($body['reason'] ?? null) === 'too-many-pixels', "{$what} is refused for its pixels: " . json_encode([$status, $body]));
}
[$status, $body] = $wpp('/api/media', ['data' => base64_encode($wpIhdr(8000, 5000))]);
check($status === 200 && ($body['width'] ?? null) === 8000, 'a PNG of 40 million pixels is taken');
// A GIF's first frame too (the review of #260, low 1): its screen 1×1 and its frame 60000×60000 is
// refused; read past a colour table and an extension. A GIF goes as it is from the editor.
$wpGif = static fn (int $sw, int $sh, int $fw, int $fh, string $before = ''): string => 'GIF89a' . pack('vv', $sw, $sh) . ($before === '' ? "\x00" : "\x80") . "\x00\x00" . ($before === '' ? '' : "\0\0\0\xff\xff\xff")
    . ($before === '' ? '' : "\x21\xF9\x04\x00\x0A\x00\x00\x00") . "\x2C" . pack('vvvv', 0, 0, $fw, $fh) . "\x00" . "\x02\x02\x44\x01\x00" . ';';
foreach (['a frame of 60000×60000 in a screen of 1×1' => $wpGif(1, 1, 60000, 60000), 'the same after a colour table and an extension' => $wpGif(1, 1, 60000, 60000, 'x'), 'a frame of 7000×7000' => $wpGif(10, 10, 7000, 7000)] as $what => $bytes) {
    [$status, $body] = $wpp('/api/media', ['data' => base64_encode($bytes)]);
    check($status === 413 && ($body['reason'] ?? null) === 'too-many-pixels', "a GIF with {$what} is refused: " . json_encode([$status, $body]));
}
[$status, $body] = $wpp('/api/media', ['data' => base64_encode($wpGif(40, 40, 40, 40, 'x'))]);
check($status === 200 && ($body['width'] ?? null) === 40, 'a GIF of 40×40 is taken');
check(!is_file($wpDir . '/site/media/' . substr(hash('sha256', $wpIhdr(8000, 6000)), 0, 16) . '.png'), 'what was refused was not written');
// The share picture (og:image, media.md §10.2 の 3): a page's own pictures that are not WebP, else the site's.
$wpJpeg = (string) ($wpp('/api/media', ['data' => base64_encode("\xFF\xD8\xFF\xE0" . str_repeat("\1", 40))])[1]['src'] ?? '');
$wpOg = static fn (string $html): ?string => preg_match('#<meta property="og:image" content="([^"]*)">#', $html, $m) === 1 ? $m[1] : null;
$wpLd = static fn (string $html): string => preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m) === 1 ? $m[1] : '';
$wpPage = static function (string $id, string $path, string $source) use ($wpp): void {
    $wpp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
    $wpp("/api/pages/{$id}/publish", ['revision' => 0]);
};
$wpPage('top', 'index.html', "<Text>合成のトップ</Text>\n");
$wpPage('both', 'both.html', "<Image src=\"{$wpWebp}\" alt=\"\" />\n<Image src=\"{$wpJpeg}\" alt=\"\" />\n");
$wpPage('only', 'only.html', "<Image src=\"{$wpWebp}\" alt=\"\" />\n");
$wpPage('abs', 'abs.html', "<Image src=\"https://cdn.example/a.WEBP?v=1\" alt=\"\" />\n<Image src=\"https://cdn.example/b.png\" alt=\"\" />\n");
$wpJpegName = substr($wpJpeg, strlen('../media/'));
check($wpOg($wpr('both.html')) === "https://fest.example/media/{$wpJpegName}" && str_contains($wpr('both.html'), "src=\"media/" . substr($wpWebp, strlen('../media/')) . '"'), 'a page whose first picture is a WebP shares its next one; the WebP is shown as it is: ' . $wpOg($wpr('both.html')));
check($wpOg($wpr('only.html')) === 'https://fest.example/img/ogp.png', 'a page with WebP pictures only shares the site\'s picture');
check($wpOg($wpr('abs.html')) === 'https://cdn.example/b.png', 'a WebP elsewhere (an address, in capitals, with a query) is passed over too');
// A post: its featured picture a WebP (chosen from the media), passed over for its first one that is not.
$wpp('/api/pages/20261201-w001/load', ['initialSource' => "<Section>\n  <Image src=\"../{$wpWebp}\" alt=\"\" />\n  <Image src=\"../{$wpJpeg}\" alt=\"\" />\n</Section>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-01']]);
$wpp('/api/pages/20261201-w001/publish', ['revision' => 0]);
[$status] = $wpp('/api/pages/20261201-w001/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'featured' => substr($wpWebp, strlen('../media/'))]);
$wpPost = $wpr('blog/20261201-w001/index.html');
check($status === 200 && $wpOg($wpPost) === "https://fest.example/media/{$wpJpegName}" && str_contains($wpLd($wpPost), "media/{$wpJpegName}") && !str_contains($wpLd($wpPost), '.webp'), 'a post\'s featured WebP is passed over for sharing (og:image, structured data): ' . $wpOg($wpPost));
check(str_contains($wpr('blog/index.html'), 'src="../media/' . substr($wpWebp, strlen('../media/')) . '"'), 'and still shown in the list of posts');
// A post with WebP pictures only: the site's.
$wpp('/api/pages/20261202-w002/load', ['initialSource' => "<Image src=\"../{$wpWebp}\" alt=\"\" />\n", 'meta' => ['title' => '合成の記事 2', 'date' => '2026-12-02']]);
$wpp('/api/pages/20261202-w002/publish', ['revision' => 0]);
check($wpOg($wpr('blog/20261202-w002/index.html')) === 'https://fest.example/img/ogp.png', 'a post with WebP pictures only shares the site\'s picture');
// Written again by --rebuild as they are.
$wpBefore = [$wpr('both.html'), $wpr('only.html'), $wpr('blog/20261201-w001/index.html')];
$wp->rebuildSite();
check([$wpr('both.html'), $wpr('only.html'), $wpr('blog/20261201-w001/index.html')] === $wpBefore, 'a rebuild writes them the same');
$wp = null;
removeTree($wpDir);
// Where there is no site's picture (a blog alone; a site without one), its own WebP rather than none:
// a page's own pictures are WebP from now on (media.md §10.2 の 3), and some services show one.
foreach (['blog alone' => null, 'a site without its picture' => new Site('合成の祭', $schema)] as $what => $wpSite) {
    $wpDir = sys_get_temp_dir() . '/wge-test-webp-' . bin2hex(random_bytes(4));
    mkdir($wpDir . '/site', 0775, true);
    $wp = new Api(TestDb::open('sqlite::memory:'), $wpDir . '/site', $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/' . ($wpSite === null ? '' : 'blog/')), site: $wpSite);
    $wpp = static fn (string $path, array $body): array => $wp->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
    $wpr = static fn (string $path): string => (string) @file_get_contents($wpDir . '/site/' . $path);
    $wpPage = static function (string $id, string $path, string $source) use ($wpp): void {
        $wpp("/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id, 'path' => $path]]);
        $wpp("/api/pages/{$id}/publish", ['revision' => 0]);
    };
    $wpOwn = (string) ($wpp('/api/media', ['data' => base64_encode($wpLossless)])[1]['src'] ?? '');
    $wpPost = $wpSite === null ? '20261203-w003/index.html' : 'blog/20261203-w003/index.html';
    $wpp('/api/pages/20261203-w003/load', ['initialSource' => "<Image src=\"../{$wpOwn}\" alt=\"\" />\n", 'meta' => ['title' => '合成の記事 3', 'date' => '2026-12-03']]);
    $wpp('/api/pages/20261203-w003/publish', ['revision' => 0]);
    $wpName = substr($wpOwn, strlen('../media/'));
    check($wpOg($wpr($wpPost)) === "https://fest.example/media/{$wpName}" && str_contains($wpr($wpPost), '<meta name="twitter:card" content="summary_large_image">'), "{$what}: a post with WebP pictures only shares its own: " . $wpOg($wpr($wpPost)));
    if ($wpSite !== null) {
        $wpPage('top', 'index.html', "<Text>合成のトップ</Text>\n");
        $wpPage('only', 'only.html', "<Image src=\"{$wpOwn}\" alt=\"\" />\n");
        check($wpOg($wpr('only.html')) === "https://fest.example/media/{$wpName}", "{$what}: a page with WebP pictures only shares its own");
    }
    $wp = null;
    removeTree($wpDir);
}

// ------------------------------------------------------- part 33: a page's title for search results, and not shown in search engines (wp-import.md §12.9)

// A site with its blog and its address: a page and a post, published.
$seDir = sys_get_temp_dir() . '/wge-test-seo-' . bin2hex(random_bytes(4));
mkdir($seDir);
$seDb = TestDb::open('sqlite::memory:');
$se = new Api($seDb, $seDir, $format, $renderer, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$sep = static fn (string $path, array $body): array => $se->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json);
$seRead = static fn (string $path): string => (string) @file_get_contents($seDir . '/' . $path);
$seTitle = static fn (string $html): ?string => preg_match('#<title>(.*?)</title>#', $html, $m) === 1 ? $m[1] : null;
$seOg = static fn (string $html): ?string => preg_match('#<meta property="og:title" content="([^"]*)">#', $html, $m) === 1 ? $m[1] : null;
$seRobots = static fn (string $html): ?string => preg_match('#<meta name="robots" content="([^"]*)">#', $html, $m) === 1 ? $m[1] : null;
$sep('/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$sep('/api/pages/top/publish', ['revision' => 0]);
$sep('/api/pages/about/load', ['initialSource' => "<Text>私たちについて</Text>\n", 'meta' => ['title' => '私たちについて', 'path' => 'about.html']]);
$sep('/api/pages/about/publish', ['revision' => 0]);
$sep('/api/pages/20261201-s001/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">合成の記事</Heading>\n</Section>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-01']]);
$sep('/api/pages/20261201-s001/publish', ['revision' => 0]);
$seAbout = $seAboutFirst = $seRead('about.html');
check($seTitle($seAbout) === '私たちについて – 合成の祭' && $seRobots($seAbout) === null && str_contains($seRead('sitemap.xml'), '<loc>https://fest.example/about.html</loc>'), 'without them: the title with the site\'s name, for search engines, in the sitemap (as before)');
[, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html']);
check(!array_key_exists('seoTitle', $body['meta']) && !array_key_exists('noindex', $body['meta']), 'none set: the meta says neither (as before)');

// Set: <title> is the title for search results as it is, og:title the page's; noindex, follow; off the sitemap.
[$status, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html', 'seoTitle' => '  合成の祭について | 合成の祭 <b>  ', 'noindex' => true]);
$seAbout = $seRead('about.html');
check($status === 200 && ($body['meta']['seoTitle'] ?? null) === '合成の祭について | 合成の祭 <b>' && ($body['meta']['noindex'] ?? null) === true, 'set: kept trimmed, said by the meta: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check($seTitle($seAbout) === '合成の祭について | 合成の祭 &lt;b&gt;' && $seOg($seAbout) === '私たちについて' && $seRobots($seAbout) === 'noindex, follow', 'the published page at once: its <title> the one set (escaped), og:title the page\'s, noindex with its links followed: ' . $seAbout);
check(!str_contains($seRead('sitemap.xml'), 'about.html') && str_contains($seRead('sitemap.xml'), '<loc>https://fest.example/</loc>'), 'a page not shown in search engines leaves the sitemap; the others stay');
[$status, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて（改）', 'path' => 'about.html', 'description' => '説明']);
check($status === 200 && ($body['meta']['seoTitle'] ?? null) === '合成の祭について | 合成の祭 <b>' && ($body['meta']['noindex'] ?? null) === true && $seRobots($seRead('about.html')) === 'noindex, follow', 'saved without them, both are kept');
foreach ([
    'too long' => ['seoTitle' => str_repeat('あ', 121)],
    'a line break' => ['seoTitle' => "一行目\n二行目"],
    'a control character' => ['seoTitle' => "合成\x01"],
    'a right-to-left override' => ['seoTitle' => "合成\u{202E}題名"],
    'an isolate' => ['seoTitle' => "合成\u{2066}題名"],
    'not a string' => ['seoTitle' => 3],
    'null' => ['seoTitle' => null],
] as $what => $bad) {
    [$status, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html'] + $bad);
    check($status === 422 && ($body['reason'] ?? null) === 'invalid-seo-title', "a title for search results with {$what} is refused: " . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));
}
foreach (['yes', 1, null, []] as $bad) {
    [$status, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html', 'noindex' => $bad]);
    check($status === 422 && ($body['reason'] ?? null) === 'invalid-noindex', 'noindex not true or false is refused: ' . json_encode($bad));
}
check(($sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html'])[1]['meta']['seoTitle'] ?? null) === '合成の祭について | 合成の祭 <b>', 'what was refused changed nothing');
check(($sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html', 'seoTitle' => str_repeat('あ', 120)])[0]) === 200, '120 characters are taken');

// A post: the same, in the blog's folder; off the sitemap too.
[$status, $body] = $sep('/api/pages/20261201-s001/meta', ['title' => '合成の記事', 'date' => '2026-12-01', 'seoTitle' => '合成の記事を読む', 'noindex' => true]);
$sePost = $seRead('blog/20261201-s001/index.html');
check($status === 200 && $seTitle($sePost) === '合成の記事を読む' && $seOg($sePost) === '合成の記事' && $seRobots($sePost) === 'noindex, follow' && !str_contains($sePost, 'application/ld+json'), 'a post: its own title, noindex, no structured data: ' . $sePost);
check(!str_contains($seRead('sitemap.xml'), '20261201-s001') && str_contains($seRead('blog/index.html'), '合成の記事'), 'the post leaves the sitemap, and stays in the blog\'s list');

// Written again by --rebuild as they are.
$se->rebuildSite();
check($seTitle($seRead('about.html')) === str_repeat('あ', 120) && $seRobots($seRead('about.html')) === 'noindex, follow' && $seTitle($seRead('blog/20261201-s001/index.html')) === '合成の記事を読む' && !str_contains($seRead('sitemap.xml'), 'about.html'), 'a rebuild writes them as they are');

// The list of pages says them, only when set, as the meta does: the window that publishes a writer's
// request shows them (review.md §5).
$seListed = static function () use ($se, $json): array {
    [, $listed] = $se->handle('GET', '/api/pages', '', $json);
    return array_column([...$listed['pages'] ?? [], ...$listed['sitePages'] ?? []], null, 'id');
};
$seRows = $seListed();
check(($seRows['about']['seoTitle'] ?? null) === str_repeat('あ', 120) && ($seRows['about']['noindex'] ?? null) === true && ($seRows['20261201-s001']['seoTitle'] ?? null) === '合成の記事を読む' && ($seRows['20261201-s001']['noindex'] ?? null) === true
    && !array_key_exists('seoTitle', $seRows['top'] ?? []) && !array_key_exists('noindex', $seRows['top'] ?? []), 'the list of pages says them where set: ' . json_encode([$seRows['about'] ?? null, $seRows['top'] ?? null], JSON_UNESCAPED_UNICODE));

// Taken off: as before, to the byte.
$sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html', 'description' => '', 'seoTitle' => '', 'noindex' => false]);
[$status, $body] = $sep('/api/pages/about/meta', ['title' => '私たちについて', 'path' => 'about.html']);
check($status === 200 && !array_key_exists('seoTitle', $body['meta']) && !array_key_exists('noindex', $body['meta']) && $seRead('about.html') === $seAboutFirst && str_contains($seRead('sitemap.xml'), 'about.html'), 'taken off: the page as it was first, to the byte, and in the sitemap again');
check($seDb->query("SELECT seo_title, noindex FROM page_meta WHERE id = 'about'")->fetch(PDO::FETCH_NUM) === ['', 0], 'page_meta keeps them as seo_title (empty for none) and noindex (0 or 1)');
check(!array_key_exists('seoTitle', $seListed()['about'] ?? []) && !array_key_exists('noindex', $seListed()['about'] ?? []), 'taken off: the list says neither');
$se = null;
removeTree($seDir);

// A blog alone (its posts one folder down), and the same site not for search engines (an edition being
// prepared, editions.md §5): there "noindex, nofollow" stays, the title for search results still taken.
foreach ([false, true] as $seHidden) {
    $seDir = sys_get_temp_dir() . '/wge-test-seo-blog-' . bin2hex(random_bytes(4));
    mkdir($seDir);
    $se = new Api(TestDb::open('sqlite::memory:'), $seDir, $format, $renderer, siteUrl: 'https://blog.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://blog.example/', noindex: $seHidden), noindex: $seHidden);
    $se->handle('POST', '/api/pages/20261201-b001/load', json_encode(['initialSource' => "<Text>本文</Text>\n", 'meta' => ['title' => '日記の記事', 'date' => '2026-12-01']]), $json);
    $se->handle('POST', '/api/pages/20261201-b001/publish', json_encode(['revision' => 0]), $json);
    [$status] = $se->handle('POST', '/api/pages/20261201-b001/meta', json_encode(['title' => '日記の記事', 'date' => '2026-12-01', 'seoTitle' => '日記の記事を読む', 'noindex' => true]), $json);
    $sePost = (string) @file_get_contents($seDir . '/20261201-b001/index.html');
    check($status === 200 && $seTitle($sePost) === '日記の記事を読む' && $seOg($sePost) === '日記の記事' && $seRobots($sePost) === ($seHidden ? 'noindex, nofollow' : 'noindex, follow') && !str_contains((string) @file_get_contents($seDir . '/sitemap.xml'), '20261201-b001'),
        ($seHidden ? 'a blog not for search engines: noindex, nofollow stays' : 'a blog alone: its post\'s own title, noindex with its links followed, off the sitemap') . ': ' . $sePost);
    $se = null;
    removeTree($seDir);
}

// Requests to publish (review.md), in a file of their own.
require __DIR__ . '/test-review.php';

// ------------------------------------------------------- part 35: the plugins' styles checked (plugins.md §12.2)

// Each case of fixtures/plugin-styles.json: refused for its reason; taken, as written again, and the
// same again when what was written is checked once more (nothing it writes reads otherwise).
$psCases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/plugin-styles.json'), true, 16, JSON_THROW_ON_ERROR);
foreach ($psCases['refused'] as $k => $case) {
    [$css, $why] = Plugins::checkStyles($case['css']);
    check($css === null && ($why[0] ?? null) === $case['code'] && is_string($why[1] ?? null) && $why[1] !== '', "styles refused #{$k} ({$case['code']}): " . json_encode([$case['css'], $why], JSON_UNESCAPED_UNICODE));
}
foreach ($psCases['accepted'] as $k => $case) {
    [$css, $why] = Plugins::checkStyles($case['css']);
    [$again] = $css === null ? [null] : Plugins::checkStyles($css);
    check($css === $case['out'] && $again === $css && !str_contains((string) $css, '/*') && !str_contains((string) $css, '*/'), "styles taken #{$k}, written again the same: " . json_encode([$case['css'], $css, $why, $again], JSON_UNESCAPED_UNICODE));
}
// Sizes and counts, and where it is said (the line).
check((Plugins::checkStyles(str_repeat(' ', Plugins::MAX_STYLE_BYTES + 1))[1][0] ?? null) === 'size', 'over 64 KB: refused');
check((Plugins::checkStyles(str_repeat("a{color:red}\n", 501))[1][0] ?? null) === 'rules', 'over 500 rules: refused');
check(Plugins::checkStyles(str_repeat("a{color:red}\n", 500))[0] !== null, '500 rules: taken');
check((Plugins::checkStyles("a{color:red}\n\n/* x */\nb{background:url(x)}")[1][2] ?? null) === 4, 'what is refused says its line');
check((Plugins::checkStyles("a{color:red}\xff")[1][0] ?? null) === 'character', 'not UTF-8: refused');
// Another eye than the cases written by hand (the review of the checker): random mixes of what is
// awkward, seeded; each taken is the same when checked again, opens no comment, and has no "(" but a
// function's of the lists or one inside a function.
$psPieces = ['a', 'b', '.wge-button', '#x', ' ', "\n", '{', '}', ';', ':', ',', '(', ')', '[', ']', '"', "'", '/', '*', '/*', '*/', '@import', '@media', 'url(', 'url', 'calc(', 'var(', '--x', 'color', 'red', '1', '1px', '1url(', '-url(', '.url(', 'image-set(', 'x"', '"x', '!important', '>', '+', '~', '&', '=', 'nth-child(', ':not(', 'rgb(', '%', 'e', '-', '\\', '<', ':not([', ')]', '])', ':is(', 'a[x'];
mt_srand(20261212);
$psTaken = 0;
$psBad = [];
$psOuts = [];
$psAllowed = static function (string $out): bool {
    // Every "(" is a function's of STYLE_FUNCTIONS or STYLE_PSEUDO, or stands inside one (strings hold none).
    $depth = 0;
    $n = strlen($out);
    for ($i = 0; $i < $n; $i++) {
        $c = $out[$i];
        if ($c === '"' || $c === "'") {
            $i = (int) strpos($out, $c, $i + 1);
            continue;
        }
        if ($c === ')') {
            $depth--;
            continue;
        }
        if ($c !== '(') {
            continue;
        }
        // An @media's condition: its brackets are no function's, up to its "{".
        $media = strrpos(substr($out, 0, $i), '@media ');
        if ($media !== false && !str_contains(substr($out, $media, $i - $media), '{')) {
            continue;
        }
        preg_match('/(-?-?[a-zA-Z_][a-zA-Z0-9_-]*)$/', substr($out, 0, $i), $m);
        $name = strtolower($m[1] ?? '');
        $ok = $name !== '' ? in_array($name, ['rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color-mix', 'calc', 'min', 'max', 'clamp', 'var', 'linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient', 'repeat', 'minmax', 'fit-content', 'translate', 'translatex', 'translatey', 'rotate', 'scale', 'scalex', 'scaley', 'skew', 'skewx', 'skewy', 'matrix', 'cubic-bezier', 'steps', 'blur', 'brightness', 'contrast', 'drop-shadow', 'grayscale', 'hue-rotate', 'invert', 'opacity', 'saturate', 'sepia', 'counter', 'counters', 'not', 'is', 'where', 'has', 'nth-child', 'nth-last-child', 'nth-of-type', 'nth-last-of-type', 'lang', 'dir'], true) : $depth > 0;
        if (!$ok) {
            return false;
        }
        $depth++;
    }
    return true;
};
// Half free mixes, half rules with awkward pieces put in (so that many are taken).
$psSelectors = ['a', '.wge-button', 'h1 > a', 'a:hover', 'li:nth-child(2n+1)', 'a[href^="x"]', ':root', 'a::after', 'a, b', ':not([x])', 'a:is(.b, [c])', ':not([)]', 'a[x:not(])'];
$psValues = ['red', '1px', 'calc(1px + 2px)', 'var(--x, red)', '"x"', "'y'", '#fff', '1/2', 'rgb(0 0 0 / 50%)', '0 auto', 'url', '-1', '+2', '.5em'];
$psPiece = static fn (): string => $psPieces[mt_rand(0, count($psPieces) - 1)];
for ($k = 0; $k < 20000; $k++) {
    $css = '';
    if ($k % 2 === 0) {
        for ($j = 0, $len = mt_rand(1, 24); $j < $len; $j++) {
            $css .= $psPiece();
        }
    } else {
        for ($r = 0, $rules = mt_rand(1, 3); $r < $rules; $r++) {
            $value = $psValues[mt_rand(0, count($psValues) - 1)];
            for ($j = 0, $len = mt_rand(0, 3); $j < $len; $j++) {
                $value .= (mt_rand(0, 1) === 1 ? ' ' : '') . (mt_rand(0, 2) === 0 ? $psPiece() : $psValues[mt_rand(0, count($psValues) - 1)]);
            }
            $rule = $psSelectors[mt_rand(0, count($psSelectors) - 1)] . '{' . (mt_rand(0, 1) === 1 ? '--x' : 'color') . ':' . $value . '}';
            $css .= mt_rand(0, 4) === 0 ? '@media (min-width:600px){' . $rule . '}' : $rule;
        }
    }
    [$out] = Plugins::checkStyles($css);
    if ($out === null) {
        continue;
    }
    $psTaken++;
    [$again] = Plugins::checkStyles($out);
    if ($again !== $out || str_contains($out, '/*') || str_contains($out, '*/') || stripos($out, 'url(') !== false || !$psAllowed($out)) {
        $psBad[] = [$css, $out, $again];
    }
    if ($out !== '' && count($psOuts) < 500) {
        $psOuts[] = $out;
    }
}
check($psBad === [] && $psTaken > 100, "random mixes (seed 20261212, 20000 tried, {$psTaken} taken): each taken is the same again, opens no comment, calls no function not listed: " . json_encode(array_slice($psBad, 0, 3), JSON_UNESCAPED_UNICODE));
// And each, and every case taken, passes the renderer's own guard (E_STYLES: brackets closed by their own
// kind, the review of #263, low 1), so that what the checker takes never stops the site's style.css.
$psGuarded = [];
foreach (array_merge(array_column($psCases['accepted'], 'out'), $psOuts) as $out) {
    try {
        $renderer->withPluginStyles(static fn (): array => [['id' => 'x', 'css' => $out]])->stylesheet();
    } catch (\WebGenEngine\Source\RenderError $e) {
        $psGuarded[] = $out;
    }
}
check($psGuarded === [], 'what the checker takes, the renderer writes: ' . json_encode(array_slice($psGuarded, 0, 3), JSON_UNESCAPED_UNICODE));
echo "  styles at random: 20000 tried, {$psTaken} taken\n";
// What was taken, for a browser to read (the screen's check: no request out, no url( in its rules).
if (getenv('WGE_STYLES_OUT') !== false && getenv('WGE_STYLES_OUT') !== '') {
    file_put_contents((string) getenv('WGE_STYLES_OUT'), json_encode(array_merge(array_column($psCases['accepted'], 'out'), $psOuts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
// How long checking takes (§12.3): a plain file of about 20 KB, and the worst of 64 KB.
$psPlain = str_repeat(".wge-button:hover, .wge-card > .wge-heading { color: var(--wge-color-accent, #b5542b); padding: calc(1rem + 2px) 0; }\n", 160);
$psWorst = str_repeat('a{margin:1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1}', 400);
$psWorst = substr($psWorst, 0, Plugins::MAX_STYLE_BYTES - 200);
$psWorst = substr($psWorst, 0, (int) strrpos($psWorst, '}') + 1);
$t0 = hrtime(true);
[$psOutPlain] = Plugins::checkStyles($psPlain);
$psMsPlain = (hrtime(true) - $t0) / 1e6;
$t0 = hrtime(true);
[$psOutWorst] = Plugins::checkStyles($psWorst);
$psMsWorst = (hrtime(true) - $t0) / 1e6;
check($psOutPlain !== null && $psOutWorst !== null, 'the measured ones are taken');
echo sprintf("  styles checked: %d bytes in %.1f ms, %d bytes (the worst) in %.1f ms\n", strlen($psPlain), $psMsPlain, strlen($psWorst), $psMsWorst);

// What the checker said is kept by the bytes' hash (the review of #263, low 2): each request opens the
// plugins, and the densest 256 KB took up to 280 ms. Four plugins of the densest 64 KB that passes
// (stars in a selector, the reviewer's time3), opened as the entry opens them each request.
$psDir = sys_get_temp_dir() . '/wge-test-styles-' . bin2hex(random_bytes(4));
$psDense = str_repeat('*', Plugins::MAX_STYLE_BYTES - 3) . '{}';
foreach (['p1', 'p2', 'p3', 'p4'] as $id) {
    mkdir("{$psDir}/{$id}", 0775, true);
    file_put_contents("{$psDir}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id, 'name' => $id, 'permissions' => ['styles'], 'styles' => [['file' => 'a.css']]]));
    file_put_contents("{$psDir}/{$id}/a.css", $psDense);
}
$psDb = TestDb::open('sqlite::memory:');
$psOpen = static function () use ($psDb, $psDir): array {
    $t0 = hrtime(true);
    $plugins = Plugins::open($psDb, $psDir, null, null, false, null, null, true, true);
    return [(hrtime(true) - $t0) / 1e6, array_column($plugins->resolve()['list'], null, 'id')];
};
[$psCold, $psRows] = $psOpen();
$psWarm = [];
for ($k = 0; $k < 5; $k++) {
    $psWarm[] = $psOpen()[0];
}
$psKey = Plugins::styleKey($psDense);
$psKept = $psDb->query("SELECT COUNT(*) FROM plugin_styles WHERE hash = '{$psKey}'")->fetchColumn();
check(array_column($psRows, 'state', 'id') === ['p1' => 'off', 'p2' => 'off', 'p3' => 'off', 'p4' => 'off'] && (int) $psKept === 1 && max($psWarm) < 60,
    sprintf('the checker\'s answer kept by the bytes\' hash: opened again in %.1f ms at most (the first, %.1f ms): ', max($psWarm), $psCold) . json_encode([$psKept, array_column($psRows, 'state', 'id')]));
echo sprintf("  4 x %d bytes of styles: the first open %.1f ms, again %.1f-%.1f ms\n", strlen($psDense), $psCold, min($psWarm), max($psWarm));
check(array_values(array_diff(scandir("{$psDir}/p1") ?: [], ['.', '..'])) === ['a.css', 'plugin.json'], 'nothing is written beside the plugin\'s files');
// The bytes changed (the same size, the same time): a new key, checked again, refused.
$psMtime = filemtime("{$psDir}/p1/a.css");
file_put_contents("{$psDir}/p1/a.css", 'a{background:url(x)}' . str_repeat(' ', strlen($psDense) - 20));
touch("{$psDir}/p1/a.css", (int) $psMtime);
[, $psRows] = $psOpen();
check(($psRows['p1']['state'] ?? null) === 'broken' && str_contains($psRows['p1']['problem']['message'] ?? '', '使えない関数'), 'a file changed, keeping its size and time, is checked again: ' . json_encode($psRows['p1'] ?? null, JSON_UNESCAPED_UNICODE));
// A refusal is kept too, and a row that does not read as an answer is worked out again.
[, $psRows] = $psOpen();
check(($psRows['p1']['state'] ?? null) === 'broken', 'a refusal kept is a refusal');
$psDb->exec("UPDATE plugin_styles SET result = 'not json'");
[, $psRows] = $psOpen();
check(($psRows['p1']['state'] ?? null) === 'broken' && ($psRows['p2']['state'] ?? null) === 'off' && $psDb->query("SELECT result FROM plugin_styles WHERE hash = '{$psKey}'")->fetchColumn() !== 'not json', 'a row that does not read is checked again, and kept anew');
// The checker's version is in the key: a row kept by another version is never used.
$psDb->exec('DELETE FROM plugin_styles');
$psDb->prepare('INSERT INTO plugin_styles (hash, result, at) VALUES (?, ?, ?)')->execute([hash('sha256', "1\n" . $psDense), '{"css":"a{color:red}"}', time()]);
[, $psRows] = $psOpen();
check(($psRows['p2']['state'] ?? null) === 'off' && (int) $psDb->query("SELECT COUNT(*) FROM plugin_styles WHERE hash = '{$psKey}'")->fetchColumn() === 1, 'a row of another checker\'s version is not used');
// The second review of #263, low 1: an answer older than 30 days is never used, read or not; and the key
// holds the checker's own source (Plugins.php's bytes), so that a checker changed without its version
// raised never reads what an older one said. Each with an answer that would let url() through.
$psEvil = '{"css":"b{background:url(https://e.example/a)}"}';
$psStyles = static function () use ($psDb, $psDir): string {
    $plugins = Plugins::open($psDb, $psDir, null, null, false, null, null, true, true);
    $plugins->enable('p2', ['styles'], time());
    return implode("\n", array_column($plugins->styles(), 'css'));
};
$psDb->exec("UPDATE plugin_styles SET result = '{$psEvil}', at = " . (time() - 100 * 86400));
$psRead = [$psStyles(), $psStyles(), $psStyles()];
check(!str_contains(implode('', $psRead), 'url(') && $psDb->query("SELECT COUNT(*) FROM plugin_styles WHERE result = '{$psEvil}'")->fetchColumn() == 0,
    'an answer kept more than 30 days ago is not used, however often it would be read: ' . json_encode($psRead));
$psDb->exec('DELETE FROM plugin_styles');
$psDb->prepare('INSERT INTO plugin_styles (hash, result, at) VALUES (?, ?, ?)')->execute([hash('sha256', "2\n" . $psDense), $psEvil, time()]);
check(!str_contains($psStyles(), 'url('), 'an answer kept under the version alone (its checker\'s source not in the key) is not used');
// The running code's WGE version is in the key too: during an update, a process still running the older
// code (opcache) has the older version, so what it said is apart from the new code's, though the file
// on disk (the fingerprint) is the new one already. An answer of another version, all else the same, is
// not used.
$psDb->exec('DELETE FROM plugin_styles');
$psDb->prepare('INSERT INTO plugin_styles (hash, result, at) VALUES (?, ?, ?)')->execute([Plugins::styleKey($psDense, 'another-version'), $psEvil, time()]);
check(!str_contains($psStyles(), 'url(') && Plugins::styleKey($psDense, 'another-version') !== Plugins::styleKey($psDense), 'an answer kept by another WGE version is not used');
// Why one is refused is kept as its words' key, said to each in their own language (admin-english.md §31):
// one row for both languages, neither checking again nor writing it again. The row's line is changed here,
// so that an answer read from it is told from one worked out anew.
$psJapanese = '/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u';
$psIn = static function (string $lang, Closure $do): mixed {
    $before = Words::speak(Words::in($lang));
    try {
        return $do();
    } finally {
        Words::speak($before);
    }
};
$psProblem = static fn (string $lang): string => $psIn($lang, static fn (): string => (string) ($psOpen()[1]['p1']['problem']['message'] ?? ''));
$psBadKey = Plugins::styleKey((string) file_get_contents("{$psDir}/p1/a.css"));
$psRow = static fn (): array => $psDb->query("SELECT result, at FROM plugin_styles WHERE hash = '{$psBadKey}'")->fetch(PDO::FETCH_NUM) ?: [];
foreach (['en', 'ja'] as $first) {
    $psDb->exec('DELETE FROM plugin_styles');
    $psProblem($first);
    $psKept = json_decode((string) ($psRow()[0] ?? ''), true)['problem'] ?? null;
    check($psKept === ['function', ['word' => 'plugins.style.function', 'with' => []], 1], "a refusal is kept as its words' key, first opened in {$first}: " . json_encode($psKept, JSON_UNESCAPED_UNICODE));
    $psDb->prepare('UPDATE plugin_styles SET result = ?, at = ? WHERE hash = ?')->execute([json_encode(['problem' => ['function', $psKept[1] ?? null, 77]], JSON_UNESCAPED_UNICODE), time() - 60, $psBadKey]);
    $psBefore = $psRow();
    $psSaid = [$psProblem('en'), $psProblem('ja'), $psProblem('en'), $psProblem('ja')];
    check($psSaid[0] === 'a.css, line 77: ' . Words::in('en')->t('plugins.style.function') && $psSaid[1] === 'a.css の 77 行目：' . Words::in('ja')->t('plugins.style.function') && $psSaid[2] === $psSaid[0] && $psSaid[3] === $psSaid[1] && $psRow() === $psBefore,
        "one row, said to each in their language, read and not written again (first {$first}): " . json_encode([$psSaid, $psBefore, $psRow()], JSON_UNESCAPED_UNICODE));
}
// One kept as a sentence, as before: said as it is, whoever reads it.
$psDb->prepare('UPDATE plugin_styles SET result = ? WHERE hash = ?')->execute([json_encode(['problem' => ['function', '前に残した文', 5]], JSON_UNESCAPED_UNICODE), $psBadKey]);
$psBefore = $psRow();
check($psProblem('ja') === 'a.css の 5 行目：前に残した文' && $psProblem('en') === 'a.css, line 5: 前に残した文' && $psRow() === $psBefore, 'a refusal kept as a sentence before is read as it is: ' . json_encode([$psProblem('ja'), $psProblem('en')], JSON_UNESCAPED_UNICODE));
// Words not of keep()'s form: checked again, and kept anew.
foreach (['{"word":5,"with":[]}', '{"word":"plugins.style.function"}', '{"word":"plugins.style.function","with":"x"}', '5', 'null'] as $words) {
    $psDb->prepare('UPDATE plugin_styles SET result = ? WHERE hash = ?')->execute(['{"problem":["function",' . $words . ',5]}', $psBadKey]);
    check($psProblem('ja') === 'a.css の 1 行目：' . Words::in('ja')->t('plugins.style.function') && (json_decode((string) $psRow()[0], true)['problem'] ?? null) === ['function', ['word' => 'plugins.style.function', 'with' => []], 1], "a refusal kept with words not of that form ({$words}) is checked again");
}
// What is written again does not follow the language, and every reason is said in English.
$psSame = true;
foreach (array_column($psCases['accepted'], 'css') as $css) {
    $psSame = $psSame && $psIn('en', static fn (): array => Plugins::checkStyles($css)) === Plugins::checkStyles($css);
}
check($psSame, 'styles taken are written again the same in both languages');
$psEnglish = [];
foreach ([...array_column($psCases['refused'], 'css'), str_repeat(' ', Plugins::MAX_STYLE_BYTES + 1), str_repeat("a{color:red}\n", 501), "a{}\xff", 'a{}/* x'] as $css) {
    [, $en] = $psIn('en', static fn (): array => Plugins::checkStyles($css));
    [, $ja] = Plugins::checkStyles($css);
    if ($en === null || $ja === null || [$en[0], $en[2]] !== [$ja[0], $ja[2]] || preg_match($psJapanese, $en[1]) === 1 || preg_match($psJapanese, $ja[1]) !== 1) {
        $psEnglish[] = [substr($css, 0, 80), $en, $ja];
    }
}
check($psEnglish === [] && Words::now()->lang() === 'ja', 'each reason a stylesheet is refused, in English for who reads in English: ' . json_encode(array_slice($psEnglish, 0, 3), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
$psDb = null;
removeTree($psDir);

// ------------------------------------------------------- part 36: a plugin's screen in the admin (plugin-admin-ui.md §2.4, §2.5; A15, PR 2)

// adminUi and its rights: admin-ui; admin-ui-drafts for drafts; admin-ui-publish or admin-ui-edit for
// who; exactly those (plugins.md §2.1), each mistake refused where it is.
$auType = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
$au = static fn (array $adminUi, array $rights, bool $types = true): array => ['version' => 1, 'id' => 'g', 'name' => '出展の地図', 'permissions' => $rights, 'adminUi' => $adminUi] + ($types ? ['types' => [$auType]] : []);
$auUi = ['label' => '出展の地図', 'scripts' => ['admin.mjs']];
check(Plugins::check('g', $au($auUi, ['data-types', 'admin-ui'])) === null, 'a screen: adminUi with admin-ui');
check(Plugins::check('g', $au($auUi, ['admin-ui'], false)) === null, 'a screen alone, without types (it reads the site\'s name only)');
check(Plugins::check('g', $au($auUi + ['who' => 'admin', 'styles' => ['admin.css', 'b_2.css'], 'drafts' => false] + ['scripts' => ['admin.mjs', 'b.js']], ['data-types', 'admin-ui'])) === null, 'who admin, styles, .mjs and .js, drafts false: no more rights');
check(Plugins::check('g', $au($auUi + ['drafts' => true], ['data-types', 'admin-ui', 'admin-ui-drafts'])) === null
    && Plugins::check('g', $au($auUi + ['who' => 'publish'], ['data-types', 'admin-ui', 'admin-ui-publish'])) === null
    && Plugins::check('g', $au($auUi + ['who' => 'edit', 'drafts' => true], ['admin-ui-edit', 'data-types', 'admin-ui', 'admin-ui-drafts'])) === null, 'drafts, who publish, who edit: each with its right');
$auRefused = [
    'adminUi without admin-ui' => [$au($auUi, ['data-types']), 'permissions'],
    'admin-ui without adminUi' => [['version' => 1, 'id' => 'g', 'name' => 'g', 'permissions' => ['data-types', 'admin-ui'], 'types' => [$auType]], 'permissions'],
    'drafts without admin-ui-drafts' => [$au($auUi + ['drafts' => true], ['data-types', 'admin-ui']), 'permissions'],
    'admin-ui-drafts without drafts' => [$au($auUi, ['data-types', 'admin-ui', 'admin-ui-drafts']), 'permissions'],
    'who publish without admin-ui-publish' => [$au($auUi + ['who' => 'publish'], ['data-types', 'admin-ui']), 'permissions'],
    'who publish with admin-ui-edit too' => [$au($auUi + ['who' => 'publish'], ['data-types', 'admin-ui', 'admin-ui-publish', 'admin-ui-edit']), 'permissions'],
    'who edit with admin-ui-publish' => [$au($auUi + ['who' => 'edit'], ['data-types', 'admin-ui', 'admin-ui-publish']), 'permissions'],
    'who edit with both' => [$au($auUi + ['who' => 'edit'], ['data-types', 'admin-ui', 'admin-ui-publish', 'admin-ui-edit']), 'permissions'],
    'who admin with admin-ui-publish' => [$au($auUi + ['who' => 'admin'], ['data-types', 'admin-ui', 'admin-ui-publish']), 'permissions'],
    'who left out with admin-ui-edit' => [$au($auUi, ['data-types', 'admin-ui', 'admin-ui-edit']), 'permissions'],
    'drafts without types' => [$au($auUi + ['drafts' => true], ['admin-ui', 'admin-ui-drafts'], false), 'adminUi.drafts'],
    'drafts not true or false' => [$au($auUi + ['drafts' => 'yes'], ['data-types', 'admin-ui']), 'adminUi.drafts'],
    'a who WGE does not know' => [$au($auUi + ['who' => 'everyone'], ['data-types', 'admin-ui']), 'adminUi.who'],
    'adminUi as a list (two screens)' => [$au([$auUi, $auUi], ['data-types', 'admin-ui']), 'adminUi'],
    'a key WGE does not know' => [$au($auUi + ['pages' => ['top']], ['data-types', 'admin-ui']), 'adminUi.pages'],
    'no label' => [$au(['scripts' => ['admin.mjs']], ['data-types', 'admin-ui']), 'adminUi.label'],
    'a label of 21 letters' => [$au(['label' => str_repeat('あ', 21)] + $auUi, ['data-types', 'admin-ui']), 'adminUi.label'],
    'a label of two lines' => [$au(['label' => "出展\n地図"] + $auUi, ['data-types', 'admin-ui']), 'adminUi.label'],
    'a label with a direction mark' => [$au(['label' => "地図\u{202E}"] + $auUi, ['data-types', 'admin-ui']), 'adminUi.label'],
    'a label of a WGE screen' => [$au(['label' => 'セキュリティ'] + $auUi, ['data-types', 'admin-ui']), 'adminUi.label'],
    'a label of the list\'s screen' => [$au(['label' => '記事一覧'] + $auUi, ['data-types', 'admin-ui']), 'adminUi.label'],
    'no scripts' => [$au(['label' => '地図'], ['data-types', 'admin-ui']), 'adminUi.scripts'],
    'no script listed' => [$au(['label' => '地図', 'scripts' => []], ['data-types', 'admin-ui']), 'adminUi.scripts'],
    'six scripts' => [$au(['label' => '地図', 'scripts' => ['a.mjs', 'b.mjs', 'c.mjs', 'd.mjs', 'e.mjs', 'f.mjs']], ['data-types', 'admin-ui']), 'adminUi.scripts'],
    'a script in a folder' => [$au(['label' => '地図', 'scripts' => ['ui/admin.mjs']], ['data-types', 'admin-ui']), 'adminUi.scripts[0]'],
    'a script that is not a module' => [$au(['label' => '地図', 'scripts' => ['admin.ts']], ['data-types', 'admin-ui']), 'adminUi.scripts[0]'],
    'a hidden script' => [$au(['label' => '地図', 'scripts' => ['.admin.mjs']], ['data-types', 'admin-ui']), 'adminUi.scripts[0]'],
    'a script twice' => [$au(['label' => '地図', 'scripts' => ['a.mjs', 'a.mjs']], ['data-types', 'admin-ui']), 'adminUi.scripts[1]'],
    'four styles' => [$au($auUi + ['styles' => ['a.css', 'b.css', 'c.css', 'd.css']], ['data-types', 'admin-ui']), 'adminUi.styles'],
    'a style that is not .css' => [$au($auUi + ['styles' => ['a.scss']], ['data-types', 'admin-ui']), 'adminUi.styles[0]'],
    'a style twice' => [$au($auUi + ['styles' => ['a.css', 'a.css']], ['data-types', 'admin-ui']), 'adminUi.styles[1]'],
];
$auWrong = [];
foreach ($auRefused as $what => [$manifest, $where]) {
    $got = Plugins::check('g', $manifest);
    if (($got[0] ?? null) !== $where) {
        $auWrong[] = "{$what}: " . json_encode($got, JSON_UNESCAPED_UNICODE);
    }
}
check($auWrong === [], 'each mistake in adminUi or its rights refused where it is: ' . implode('; ', $auWrong));
// The names of WGE's own screens a label may not take (the review of #299, low 1): in both languages,
// the editor menu's items, lists and groups (words/ja|en/nav.json, but the words with a count in them),
// each screen's name and title in the words' tables (<group>.name, <group>.title without " – WebGenEngine"),
// and the title of every page of the editor (<title>, those not in the tables yet: Japanese).
$auReserved = [];
$auSuffix = ' – WebGenEngine';
foreach (['ja', 'en'] as $auLang) {
    foreach (glob(dirname(__DIR__) . "/editor/words/{$auLang}/*.json") as $auFile) {
        foreach (json_decode((string) file_get_contents($auFile), true, 512, JSON_THROW_ON_ERROR) as $auKey => $auWord) {
            if (!is_string($auWord) || str_contains($auWord, '{')) {
                continue;
            }
            if (preg_match('/^nav\.(?:item|list|group)\./', $auKey) === 1 || preg_match('/^[a-z-]+\.(?:name|title)$/D', $auKey) === 1) {
                $auReserved[] = str_ends_with($auWord, $auSuffix) ? substr($auWord, 0, -strlen($auSuffix)) : $auWord;
            }
        }
    }
}
foreach (glob(dirname(__DIR__) . '/editor/*.html') as $auPage) {
    if (preg_match('#<title[^>]*>([^<]+)' . preg_quote($auSuffix, '#') . '</title>#u', (string) file_get_contents($auPage), $auTitle) === 1) {
        $auReserved[] = $auTitle[1];
    }
}
$auReserved = array_values(array_unique($auReserved));
sort($auReserved);
$auKept = Plugins::SCREEN_NAMES;
sort($auKept);
check(count($auReserved) >= 50 && $auKept === $auReserved, 'the names a label may not take are the editor\'s screens\', menu\'s and groups\', in Japanese and English (words/*/*.json, the pages\' titles): ' . json_encode([array_values(array_diff($auReserved, $auKept)), array_values(array_diff($auKept, $auReserved))], JSON_UNESCAPED_UNICODE));
// Nor one of them followed by a bracket, as the menu's items with a count are (「セキュリティ（要対応 1）」).
$auCounted = [];
$auCounts = ['セキュリティ（要対応 1）', 'お問い合わせ（未読 3）', 'セキュリティ（確認できません）', 'Security (2 to fix)', 'Inquiries (3 unread)', 'Security (cannot be checked)', 'ﾎｰﾑ(1)', 'アカウント（2）', '管理・運用（3）'];
foreach (['ja', 'en'] as $auLang) {
    foreach (json_decode((string) file_get_contents(dirname(__DIR__) . "/editor/words/{$auLang}/nav.json"), true, 512, JSON_THROW_ON_ERROR) as $auWord) {
        if (is_string($auWord) && str_contains($auWord, '{')) {
            $auCounts[] = str_replace(['{count}'], ['1'], $auWord);
        }
    }
}
foreach ($auCounts as $auLabel) {
    $auCounted[$auLabel] = Plugins::check('g', $au(['label' => $auLabel] + $auUi, ['data-types', 'admin-ui']))[0] ?? null;
}
$auOther = [];
foreach (['セキュリティ対策', 'ホームの地図（試作）', 'Security memo (1)', '(ホーム)'] as $auLabel) {
    $auOther[$auLabel] = Plugins::check('g', $au(['label' => $auLabel] + $auUi, ['data-types', 'admin-ui']));
}
check(array_values(array_unique($auCounted)) === ['adminUi.label'] && array_values($auOther) === [null, null, null, null], 'a WGE screen\'s name with a bracket after it (a count): refused; a name only beginning with one: taken: ' . json_encode([array_filter($auCounted, static fn ($p) => $p === null), array_filter($auOther)], JSON_UNESCAPED_UNICODE));
// Nor those written another way that reads the same (§9.2): padded, spaced inside, in another case,
// in the other width (half-width kana, full-width letters and signs), with a blank (U+2800).
$auPadded = [];
$auSpelled = ["セキュリティ ", "\u{3000}サイト設定", 'Security', 'security', ' PLUGINS ', 'ｾｷｭﾘﾃｨ', 'ｻｲﾄ設定', 'ﾎｰﾑ', 'ﾃﾞｰﾀの種類', 'Ｓｅｃｕｒｉｔｙ', 'Ｈｏｍｅ',
    'セ キュリティ', "セ\u{00A0}キュリティ", 'サイト 設定', 'Site  settings', 'Sitesettings', 'Parts＆layouts', 'Parts&layouts', "Security\u{2800}", "\u{2800}ホーム"];
foreach ($auSpelled as $auLabel) {
    $auPadded[$auLabel] = Plugins::check('g', $au(['label' => $auLabel] + $auUi, ['data-types', 'admin-ui']))[0] ?? null;
}
$auTaken = [];
foreach (['Security notes', 'サイト設定メモ', 'ホームの地図', 'Posts and maps'] as $auLabel) {
    $auTaken[$auLabel] = Plugins::check('g', $au(['label' => $auLabel] + $auUi, ['data-types', 'admin-ui']));
}
check(array_values($auPadded) === array_fill(0, count($auSpelled), 'adminUi.label') && array_values($auTaken) === [null, null, null, null], 'a WGE screen\'s name written another way that reads the same: refused; another name: taken: ' . json_encode([array_filter($auPadded, static fn ($p) => $p === null), array_filter($auTaken)], JSON_UNESCAPED_UNICODE));
// The rights in WGE's words, said before it is approved (§2.4).
check(str_contains(Words::say(Plugins::RIGHTS['admin-ui']), 'サイトの外へ送れます') && str_contains(Words::say(Plugins::RIGHTS['admin-ui']), 'フォームのルールがコピーした訪問者の内容')
    && str_contains(Words::say(Plugins::RIGHTS['admin-ui-drafts']), '下書き') && str_contains(Words::say(Plugins::RIGHTS['admin-ui-publish']), '編集者も開けます') && str_contains(Words::say(Plugins::RIGHTS['admin-ui-edit']), '書き手も開けます'), 'the four rights in WGE\'s words');
// Never added from the screen (§4.1): the reader refuses it, as scripts.
[$auNone, $auWhy] = Plugins::decode('g', (string) json_encode($au($auUi, ['data-types', 'admin-ui'])), true);
check($auNone === null && ($auWhy[0] ?? null) === 'adminUi', 'a plugin added from the screen with a screen: refused by the reader: ' . json_encode($auWhy, JSON_UNESCAPED_UNICODE));

// Read from the folder: its files there (each within its size), its screen listed only while it is on;
// a version that opens it to more people, or to fewer, waits to be approved again.
$auDir = sys_get_temp_dir() . '/wge-test-admin-ui-' . bin2hex(random_bytes(4));
$auPut = static function (string $id, array $manifest, array $files) use ($auDir): void {
    @mkdir("{$auDir}/{$id}", 0775, true);
    file_put_contents("{$auDir}/{$id}/plugin.json", json_encode(['id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
    foreach ($files as $name => $bytes) {
        file_put_contents("{$auDir}/{$id}/{$name}", $bytes);
    }
};
$auMap = static fn (array $ui, array $rights): array => ['version' => 1, 'name' => '出展の地図', 'pluginVersion' => '1.2.0', 'permissions' => $rights, 'types' => [$auType], 'adminUi' => ['label' => '出展の地図', 'scripts' => ['admin.mjs'], 'styles' => ['admin.css']] + $ui];
$auPut('map', $auMap([], ['data-types', 'admin-ui']), ['admin.mjs' => "export {};\n", 'admin.css' => "body { margin: 0; }\n"]);
$auPut('nofile', $auMap([], ['data-types', 'admin-ui']), ['admin.mjs' => "export {};\n"]);
$auPut('large', $auMap([], ['data-types', 'admin-ui']), ['admin.mjs' => str_repeat('/', 262_145), 'admin.css' => '']);
$auDb = TestDb::open('sqlite::memory:');
$auPlugins = static fn (): Plugins => Plugins::open($auDb, $auDir, null);
$auRows = static fn (): array => array_column($auPlugins()->resolve()['list'], null, 'id');
$rows = $auRows();
check(($rows['map']['state'] ?? null) === 'off' && ($rows['nofile']['state'] ?? null) === 'broken' && ($rows['nofile']['problem']['key'] ?? null) === 'adminUi.styles[0]'
    && ($rows['large']['state'] ?? null) === 'broken' && ($rows['large']['problem']['key'] ?? null) === 'adminUi.scripts[0]', 'its files must be there, each within its size: ' . json_encode([$rows['nofile']['problem'] ?? null, $rows['large']['problem'] ?? null], JSON_UNESCAPED_UNICODE));
check($auPlugins()->resolve()['screens'] === [], 'off: no screen');
check($auPlugins()->enable('map', ['data-types', 'admin-ui'], 1000) === null, 'turned on with its rights');
$auScreens = $auPlugins()->resolve()['screens'];
$auText = (string) file_get_contents("{$auDir}/map/plugin.json");
check(count($auScreens) === 1 && array_diff_key($auScreens[0], ['types' => 1]) === ['id' => 'map', 'name' => '出展の地図', 'pluginVersion' => '1.2.0', 'label' => '出展の地図', 'who' => 'admin', 'drafts' => false, 'scripts' => ['admin.mjs'], 'styles' => ['admin.css'], 'dir' => "{$auDir}/map", 'version' => hash('sha256', $auText)]
    && ($auScreens[0]['types'][0]['id'] ?? null) === 'stall' && ($auScreens[0]['types'][0]['fields'][0]['name'] ?? null) === 'name', 'on: its screen, with its own types as declared and the hash of its plugin.json: ' . json_encode($auScreens, JSON_UNESCAPED_UNICODE));
// Opened to editors by a new version: other rights, so approved again; not listed meanwhile.
$auPut('map', $auMap(['who' => 'publish'], ['data-types', 'admin-ui', 'admin-ui-publish']), []);
check(($auRows()['map']['state'] ?? null) === 'changed' && $auPlugins()->resolve()['screens'] === [], 'opened to more people: changed, no screen until approved again');
$auPlugins()->enable('map', ['data-types', 'admin-ui', 'admin-ui-publish'], 2000);
$auScreens = $auPlugins()->resolve()['screens'];
check(($auScreens[0]['who'] ?? null) === 'publish', 'approved again: its screen, for editors too');
// To admins only again (fewer people): changed too (§2.4).
$auPut('map', $auMap(['drafts' => true], ['data-types', 'admin-ui', 'admin-ui-drafts']), []);
check(($auRows()['map']['state'] ?? null) === 'changed' && $auPlugins()->resolve()['screens'] === [], 'to admins only, writing drafts: changed as well');
$auPlugins()->enable('map', ['data-types', 'admin-ui', 'admin-ui-drafts'], 3000);
check(($auPlugins()->resolve()['screens'][0]['drafts'] ?? null) === true, 'approved: it writes drafts');
$auDb = null;
removeTree($auDir);

// The lists a version of the types would make empty frames of, or write without their display
// (site-settings.md §6.2.3, Api::listsLostWith): only what is new with it, one reason a list, the published
// pages alone (not a draft, not one in the trash), the first $limit of them with all counted, and the pages
// not read past the time given (the review of #312: a look over many large pages was neither bounded in time
// nor in memory, nor in the size of its answer).
$llDir = sys_get_temp_dir() . '/wge-lists-lost-' . bin2hex(random_bytes(4));
mkdir($llDir . '/site', 0775, true);
$llDb = PageStore::openDatabase('sqlite:' . $llDir . '/wge.sqlite');
$llApi = new Api($llDb, $llDir . '/site', $format, $renderer, static fn (): int => 1797000000000, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema));
$llFull = ['id' => 't', 'label' => 'T', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => 'N', 'type' => 'text'], ['name' => 'kind', 'label' => 'K', 'type' => 'choice', 'values' => ['a', 'b']], ['name' => 'img', 'label' => 'I', 'type' => 'image']], 'table' => ['name'], 'logo' => ['image' => 'img']];
$llBare = ['id' => 't', 'label' => 'T', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => 'N', 'type' => 'text'], ['name' => 'kind', 'label' => 'K', 'type' => 'text']]];
$llBefore = Data::fromDeclaration(['version' => 1, 'types' => [$llFull]]);
$llAfter = Data::fromDeclaration(['version' => 1, 'types' => [$llBare]]);
$llSource = "<Section>\n  <Collection type=\"t\" group=\"kind\" />\n  <Collection type=\"t\" view=\"table\" />\n  <Collection type=\"t\" view=\"logos\" />\n  <Collection type=\"t\" display=\"nope\" />\n  <Collection type=\"gone\" />\n  <Collection type=\"t\" />\n</Section>\n";
$llPage = static function (string $id, string $source, bool $published, bool $deleted = false) use ($llDb): void {
    $llDb->prepare('INSERT INTO pages (id, draft_source, draft_revision, draft_saved_at, published, next_id) VALUES (?, ?, 0, 0, ?, 2)')->execute([$id, $source, $published ? 1 : null]);
    if ($published) {
        $llDb->prepare("INSERT INTO versions (page, id, kind, at, revision, source, previous) VALUES (?, 1, 'publish', 0, 0, ?, NULL)")->execute([$id, $source]);
        $llDb->prepare("INSERT INTO page_meta (id, title, date) VALUES (?, ?, '')")->execute([$id, '題名 ' . $id]);
    }
    if ($deleted) {
        $llDb->prepare('INSERT INTO deleted_pages (id, at) VALUES (?, 0)')->execute([$id]);
    }
};
$llPage('p', $llSource, true);
$llPage('q-draft', $llSource, false);
$llPage('r-trash', $llSource, true, true);
$llPage('s-broken', "<Section>\n  <Collection type=\"t\" view=\"table\" />\n  <Nope\n", true);
$llPage('data-t-x', $llSource, true);
$ll = $llApi->listsLostWith($llBefore, [], $llAfter, []);
check($ll === ['lists' => [
    ['id' => 'p', 'title' => '題名 p', 'type' => 't', 'reason' => 'group'],
    ['id' => 'p', 'title' => '題名 p', 'type' => 't', 'reason' => 'table'],
    ['id' => 'p', 'title' => '題名 p', 'type' => 't', 'reason' => 'logos'],
], 'total' => 3, 'complete' => true], 'each list made an empty frame by the version, with why; not a display not used before either, nor a type there is not now, nor a draft, a page in the trash, one that cannot be read or a thing: ' . json_encode($ll, JSON_UNESCAPED_UNICODE));
$ll = $llApi->listsLostWith(Data::fromDeclaration(['version' => 1, 'types' => [$llFull, ['id' => 'gone', 'label' => 'G', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => 'N', 'type' => 'text']]]]]), [], null, []);
check(array_column($ll['lists'], 'reason') === ['type', 'type', 'type', 'type', 'type', 'type'] && $ll['total'] === 6, 'no types with the version: every list, once each (a display not used before is not said again): ' . json_encode($ll, JSON_UNESCAPED_UNICODE));
$ll = $llApi->listsLostWith(null, [], $llAfter, []);
check($ll === ['lists' => [], 'total' => 0, 'complete' => true], 'no types now: nothing new');
$llPage('p2', $llSource, true);
$ll = $llApi->listsLostWith($llBefore, [], $llAfter, [], limit: 4);
check(count($ll['lists']) === 4 && $ll['total'] === 6 && $ll['complete'] && ($ll['lists'][3]['id'] ?? null) === 'p2', 'the first of them, all counted: ' . json_encode($ll, JSON_UNESCAPED_UNICODE));
$ll = $llApi->listsLostWith($llBefore, [], $llAfter, [], seconds: 0.0);
check($ll['complete'] === false && $ll['total'] === 3 && count($ll['lists']) === 3, 'past the time given, the pages left are not read, and it says so: ' . json_encode($ll, JSON_UNESCAPED_UNICODE));
$llDb = null;
$llApi = null;
removeTree($llDir);
unset($ll, $llFull, $llBare, $llBefore, $llAfter, $llSource, $llPage);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . ": {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
