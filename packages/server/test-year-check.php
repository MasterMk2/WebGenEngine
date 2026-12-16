<?php
// Tests for finding last year still written in the pages (YearCheck, Api's GET /api/year-check/<year>,
// Standalone's row; docs/design/editor-ux.md §3.18). Nothing is changed by it.
// Usage: php packages/server/test-year-check.php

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
use WebGenEngine\Server\YearCheck;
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
$tmp = sys_get_temp_dir() . '/wge-test-year-' . bin2hex(random_bytes(4));
$siteDir = $tmp . '/site';
mkdir($siteDir, 0775, true);
$db = TestDb::open('sqlite::memory:');
$api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema));
$call = static fn (string $method, string $path, ?array $body = null): array => $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $body === null ? [] : $json);

// ------------------------------------------------- the finding itself

$f = YearCheck::find("第12回 医薬祭 2026\n日時：2026年11月3日（令和8年）\nR8 年度、'26年の記録。2027年の予定、12026番、２０２６年", 2026);
$whats = array_column($f['hits'], 'what');
check($f['count'] === 7, 'each place is counted: 2026 twice, 令和8, R8, \'26年, ２０２６, 第12回 ' . json_encode($f));
check(count($f['hits']) === YearCheck::MAX, 'at most five named');
check(in_array('count', $whats, true) && in_array('year', $whats, true) && in_array('era', $whats, true), 'the three kinds');
check(YearCheck::find('2027年・12026・20261', 2026)['count'] === 0, 'not in another number');
check(YearCheck::find('令和18年', 2026)['count'] === 0, '令和18 is not 令和8');
$long = str_repeat('あ', 40) . '2026' . str_repeat('い', 40);
$text = YearCheck::find($long, 2026)['hits'][0]['text'];
check($text === '…' . str_repeat('あ', 20) . '2026' . str_repeat('い', 20) . '…', 'twenty characters either side: ' . $text);

// ------------------------------------------------- through Api

$old = "<Section>\n  <Heading level=\"1\">第12回 医薬祭 2026</Heading>\n  <Text>日時：2026年11月3日</Text>\n  <Image src=\"media/2026-poster.jpg\" alt=\"2026年のポスター\"/>\n</Section>\n";
$new = "<Section>\n  <Heading level=\"1\">医薬祭のご案内</Heading>\n  <Text>日時は決まりしだいお知らせします</Text>\n</Section>\n";
$call('POST', '/api/pages/top/load', ['initialSource' => $old]);
$call('POST', '/api/pages/about/load', ['initialSource' => $new, 'meta' => ['title' => '2026年の振り返り', 'path' => 'about.html']]);
$call('POST', '/api/pages/plan/load', ['initialSource' => $new, 'meta' => ['title' => '計画', 'path' => 'plan.html']]);
$call('POST', '/api/pages/news-1/load', ['initialSource' => $old, 'meta' => ['title' => 'お知らせ', 'date' => '2026-10-01']]);
$call('POST', '/api/pages/part-footer/load', ['initialSource' => "<Text>© 2026 医薬祭実行委員会</Text>\n"]);

[$status, $body] = $call('GET', '/api/year-check/2026');
$ids = array_column($body['pages'] ?? [], 'id');
check($status === 200 && $body['year'] === 2026 && $ids === ['part-footer', 'about', 'top', 'news-1'] || $status === 200 && $body['year'] === 2026 && $ids === ['part-footer', 'top', 'about', 'news-1'], 'the footer first, then the pages and posts that say it; not the plan: ' . json_encode($ids));
$top = array_values(array_filter($body['pages'] ?? [], static fn (array $p): bool => $p['id'] === 'top'))[0] ?? [];
check(($top['count'] ?? null) === 4 && ($top['kind'] ?? null) === 'page', 'the heading, the date, the image\'s words and 第12回; not the image\'s address: ' . json_encode($top));
$about = array_values(array_filter($body['pages'] ?? [], static fn (array $p): bool => $p['id'] === 'about'))[0] ?? [];
check(($about['count'] ?? null) === 1 && ($about['hits'][0]['text'] ?? '') === '2026年の振り返り', 'a title says it too');
$post = array_values(array_filter($body['pages'] ?? [], static fn (array $p): bool => $p['id'] === 'news-1'))[0] ?? [];
check(($post['kind'] ?? null) === 'post', 'a post is named as one');
$other = $call('GET', '/api/year-check/2027')[1]['pages'];
check(array_unique(array_merge(...array_map(static fn (array $p): array => array_column($p['hits'], 'what'), $other))) === ['count'], 'another year: only the 第N回 (which one is last year\'s is not known)');
check($call('POST', '/api/year-check/2026', [])[0] === 405, 'only read');
$before = $call('POST', '/api/pages/top/load', ['initialSource' => ''])[1]['draft']['source'] ?? null;
check($before === $old, 'nothing changed');
$call('POST', '/api/pages/news-1/delete', []);
check(!in_array('news-1', array_column($call('GET', '/api/year-check/2026')[1]['pages'], 'id'), true), 'a deleted page is not looked at');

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
[$status, , $body] = $req('GET', '/api/year-check/2026', null, 'writer');
check($status === 200 && $body['ok'] === true && $body['year'] === 2026 && is_array($body['pages']), 'a writer reads it (it only reads the pages they may edit)');
check($req('GET', '/api/year-check/2026')[0] === 401, 'nor anyone not signed in');
$r = $req('GET', '/api/year-check/26', null, 'admin');
check($r[0] >= 400, 'a year is four figures ' . json_encode([$r[0], $r[2]]));

removeTree($tmp);

foreach ($failures as $failure) {
    echo "FAIL: {$failure}\n";
}
echo "{$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
