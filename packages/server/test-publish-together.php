<?php
// Tests for the list of drafts not yet on the site, to publish together (Api's GET /api/unpublished,
// Standalone's row; docs/design/editor-ux.md §3.17). Publishing them is each page's own way.
// Usage: php packages/server/test-publish-together.php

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
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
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

function removeTree(string $dir): void
{
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

$clock = 1_800_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-together-' . bin2hex(random_bytes(4));
$siteDir = $tmp . '/site';
mkdir($siteDir, 0775, true);
$db = TestDb::open('sqlite::memory:');
$api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$call = static fn (string $method, string $path, ?array $body = null): array => $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $body === null ? [] : $json);
$one = "<Section>\n  <Heading level=\"1\">合成の案内</Heading>\n  <Text>一つ目</Text>\n</Section>\n";
$two = "<Section>\n  <Heading level=\"1\">合成の案内</Heading>\n  <Text>二つ目</Text>\n</Section>\n";
$bar = "<Heading level=\"2\" font=\"body\">合成の祭</Heading>\n";
$bar2 = "<Heading level=\"2\" font=\"body\">合成の祭 当日</Heading>\n";

[$status, $body] = $call('GET', '/api/unpublished');
check($status === 200 && ($body['ok'] ?? null) === true && $body['pages'] === [], "nothing made: nothing to publish " . json_encode([$status, $body]));
check($call('POST', '/api/unpublished', [])[0] === 405, 'only read');

// top published as drafted; about published, then changed; plan never published; a post drafted.
$call('POST', '/api/pages/top/load', ['initialSource' => $one]);
$call('POST', '/api/pages/top/publish', ['revision' => 0]);
$call('POST', '/api/pages/about/load', ['initialSource' => $one, 'meta' => ['title' => '案内', 'path' => 'about.html']]);
$call('POST', '/api/pages/about/publish', ['revision' => 0]);
$call('POST', '/api/pages/about/draft', ['source' => $two, 'baseRevision' => 0]);
$call('POST', '/api/pages/plan/load', ['initialSource' => $one, 'meta' => ['title' => '計画', 'path' => 'plan.html']]);
$call('POST', '/api/pages/news-1/load', ['initialSource' => $one, 'meta' => ['title' => '合成のお知らせ', 'date' => '2026-12-15']]);
// The header published, then changed.
[$hs, $hb] = $call('POST', '/api/pages/part-header/load', ['initialSource' => $bar]);
check($hs === 200, 'the header is made: ' . json_encode($hb));
$call('POST', '/api/pages/part-header/publish', ['revision' => 0]);
$call('POST', '/api/pages/part-header/draft', ['source' => $bar2, 'baseRevision' => 0]);
// A page changed and then changed back is as it is on the site.
$call('POST', '/api/pages/top/draft', ['source' => $two, 'baseRevision' => 0]);
$call('POST', '/api/pages/top/draft', ['source' => $one, 'baseRevision' => 1]);

[$status, $body] = $call('GET', '/api/unpublished');
$ids = array_column($body['pages'] ?? [], 'id');
check($status === 200 && $hs === 200 && $ids === ['part-header', 'about', 'plan', 'news-1'], 'the header first, then the pages and posts whose draft is not on the site: ' . json_encode($ids));
$by = array_column($body['pages'], null, 'id');
check($by['about'] === ['id' => 'about', 'kind' => 'page', 'title' => '案内', 'published' => true, 'path' => 'about.html', 'revision' => 1, 'savedAt' => $clock], 'a page changed since: its title, path and the draft\'s revision: ' . json_encode($by['about']));
check($by['plan']['published'] === false && $by['plan']['revision'] === 0 && $by['news-1']['kind'] === 'post' && !isset($by['news-1']['path']) && $by['part-header']['kind'] === 'part' && $by['part-header']['revision'] === 1 && !isset($by['part-header']['title']), 'never published, a post, and the header (named by the screen)');

// The lists of the admin screens mark a published page whose draft is not on the site (editor-ux.md §3.20).
[$ls, $lb] = $call('GET', '/api/pages');
$marked = [];
foreach ([...($lb['pages'] ?? []), ...($lb['sitePages'] ?? [])] as $p) {
    if (($p['unpublishedChanges'] ?? false) === true) {
        $marked[] = $p['id'];
    }
}
sort($marked);
check($ls === 200 && $marked === ['about'], 'the list marks the published page changed since, not one never published or changed back: ' . json_encode($marked));

// Published with the revision listed, it is no longer listed.
foreach (['part-header', 'about', 'plan', 'news-1'] as $id) {
    [$status] = $call('POST', "/api/pages/{$id}/publish", ['revision' => $by[$id]['revision']]);
    check($status === 200, "{$id} published with the revision listed");
}
[$status, $body] = $call('GET', '/api/unpublished');
check($status === 200 && $body['pages'] === [], 'all on the site: none left');
$noneMarked = true;
foreach ([...($call('GET', '/api/pages')[1]['pages'] ?? []), ...($call('GET', '/api/pages')[1]['sitePages'] ?? [])] as $p) {
    $noneMarked = $noneMarked && !isset($p['unpublishedChanges']);
}
check($noneMarked, 'published: no mark left in the list');
check(str_contains((string) file_get_contents($siteDir . '/about.html'), '二つ目') && str_contains((string) file_get_contents($siteDir . '/about.html'), '合成の祭 当日'), 'the page carries the header published with it');

// A deleted page is not listed.
$call('POST', '/api/pages/gone/load', ['initialSource' => $one, 'meta' => ['title' => '消す', 'path' => 'gone.html']]);
check(array_column($call('GET', '/api/unpublished')[1]['pages'], 'id') === ['gone'], 'a new draft is listed');
$call('POST', '/api/pages/gone/delete', []);
check($call('GET', '/api/unpublished')[1]['pages'] === [], 'deleted, it is not');

// ------------------------------------------------- through the server on its own

$cheap = ['cost' => 4];
$accounts = new Accounts($db, $now, hashOptions: $cheap);
$accounts->addUser('admin', 'admin', 'admin-password-1');
$accounts->addUser('writer', 'writer', 'writer-password-1');
$host = '127.0.0.1:8770';
$saApi = new Api($db, $siteDir, $format, $renderer, $now, hosts: [$host], siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$sa = new Standalone($accounts, $saApi, $db, $packages, $siteDir, ['http://127.0.0.1:8770'], null, $now);
$jar = [];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null) use ($sa, &$jar, $json, $host): array {
    $h = ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($jar[$as])) {
        $h += ['cookie' => 'wge-session=' . $jar[$as]];
    }
    [$status, $headers, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if ($as !== null && preg_match('/^wge-session=([^;]+)/', $headers['Set-Cookie'] ?? '', $m) === 1) {
        $jar[$as] = $m[1];
    }
    return [$status, $headers, str_starts_with($headers['Content-Type'] ?? '', 'application/json') ? json_decode((string) $out, true) : $out];
};
$req('POST', '/api/login', ['name' => 'admin', 'password' => 'admin-password-1'], 'admin');
$req('POST', '/api/login', ['name' => 'writer', 'password' => 'writer-password-1'], 'writer');
[$status, , $body] = $req('GET', '/api/unpublished', null, 'writer');
check($status === 403 && ($body['need'] ?? null) === 'publish', 'a writer is not shown it (publishing is not theirs)');
check($req('GET', '/api/unpublished')[0] === 401, 'nor anyone not signed in');
[$status, , $body] = $req('GET', '/api/unpublished', null, 'admin');
check($status === 200 && $body['ok'] === true && is_array($body['pages']), 'those who publish read it');

removeTree($tmp);

foreach ($failures as $failure) {
    echo "FAIL: {$failure}\n";
}
echo "{$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
