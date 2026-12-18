<?php
// Writes of Api that wait for another's write lock (Db::BUSY_MS) rather than failing at once
// (operations.md §8.2): each reads a row first, and a statement left open on the same connection
// makes SQLite answer SQLITE_BUSY without waiting. Another process holds BEGIN IMMEDIATE for a
// short while; the request waits and goes through. SQLite's own (TestDb::holdLock).
// Usage: php packages/server/test-busy-writes.php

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
require __DIR__ . '/Schedules.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\PreviewLinks;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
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

if (TestDb::sqliteOnly('writes that wait for another process\'s write lock')) {
    $packages = dirname(__DIR__);
    $format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
    $renderer = Renderer::fromFiles($packages . '/source');
    $schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
    $json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
    $clock = 1_800_000_000_000;
    $now = static function () use (&$clock): int {
        return $clock;
    };
    $tmp = sys_get_temp_dir() . '/wge-test-busy-' . bin2hex(random_bytes(4));
    $siteDir = $tmp . '/site';
    mkdir($siteDir, 0775, true);
    $file = $tmp . '/wge.sqlite';
    $db = TestDb::open('sqlite:' . $file);
    // Shorter than Db::BUSY_MS, longer than the lock held below.
    $db->exec('PRAGMA busy_timeout = 3000');
    $decl = ['version' => 1, 'types' => [['id' => 'exhibitor', 'label' => '出展', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '企画名', 'type' => 'text'],
    ]]]];
    $schedules = new Schedules($db);
    $api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: Data::fromDeclaration($decl), schedules: $schedules, rawHtml: true, previewLinks: true);
    $call = static fn (string $method, string $path, ?array $body = null): array => $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $body === null ? [] : $json);
    // $work run while another process holds the write lock for 300 ms: what it gave, how long it took, and what the other said.
    $locked = static function (Closure $work) use ($file): array {
        $held = TestDb::holdLock($file, 300);
        $t = hrtime(true) / 1e9;
        $out = $work();
        $took = hrtime(true) / 1e9 - $t;
        return [$out, $took, TestDb::endLock($held)];
    };

    $raw = '<script>window.wgeRaw = 1;</script>';
    $withRaw = "<Heading level=\"1\">お知らせ</Heading>\n<Html>{$raw}</Html>\n";
    $without = "<Heading level=\"1\">お知らせ</Heading>\n<Text>なし</Text>\n";
    $call('POST', '/api/pages/top/load', ['initialSource' => $without]);
    foreach (['about', 'gone', 'shown'] as $id) {
        [$status] = $call('POST', "/api/pages/{$id}/load", ['initialSource' => $withRaw, 'meta' => ['title' => $id, 'path' => "{$id}/index.html"]]);
        check($status === 200, "a site's page made: {$id}");
    }
    [$status] = $call('POST', '/api/pages/data-exhibitor-a1/load', ['initialSource' => '{"v":1,"fields":{"name":"合唱"}}', 'create' => true]);
    check($status === 200, 'a thing of a data type made');

    // Opening a thing there is (loadEntry): its row read, then PageStore::load writes.
    [[$status, $body], $took, $err] = $locked(static fn (): array => $call('POST', '/api/pages/data-exhibitor-a1/load', ['initialSource' => '{"v":1,"fields":{"name":"合唱"}}']));
    check($err === '' && $status === 200 && $took >= 0.15, "opening a thing waits for the lock: {$status} " . round($took, 3) . ' ' . json_encode($body) . $err);

    // Publishing a thing (publishEntry): its draft read for the required fields, then published.
    [[$status, $body], $took, $err] = $locked(static fn (): array => $call('POST', '/api/pages/data-exhibitor-a1/publish', ['revision' => 0]));
    check($err === '' && $status === 200 && $took >= 0.15, "publishing a thing waits for the lock: {$status} " . round($took, 3) . ' ' . json_encode($body) . $err);

    // Publishing at a set time (schedulePage): the draft read, then the schedule written.
    $at = $schedules->local($clock + 7_200_000);
    [[$status, $body], $took, $err] = $locked(static fn (): array => $call('POST', '/api/pages/about/schedule', ['revision' => 0, 'at' => $at]));
    check($err === '' && $status === 200 && $took >= 0.15, "a schedule waits for the lock: {$status} " . round($took, 3) . ' ' . json_encode($body) . $err);

    // Two pages whose trusted Html is then taken out of the draft, for rawKept and preview below.
    foreach (['gone', 'shown'] as $id) {
        [$status] = $call('POST', "/api/pages/{$id}/raw-html", ['content' => $raw, 'trust' => true]);
        [$status2] = $call('POST', "/api/pages/{$id}/draft", ['source' => $without, 'baseRevision' => 0]);
        check($status === 200 && $status2 === 200 && (int) $db->query("SELECT COUNT(*) FROM raw_html WHERE page = '{$id}'")->fetchColumn() === 1, "trusted, then taken out of the draft: {$id}");
    }
    // Trusting an Html (rawHtmlChange), its table made already: the draft read, then the trust written.
    [[$status, $body], $took, $err] = $locked(static fn (): array => $call('POST', '/api/pages/about/raw-html', ['content' => $raw, 'trust' => true]));
    check($err === '' && $status === 200 && ($body['trusted'] ?? null) === [$raw] && $took >= 0.15, "trusting an Html waits for the lock: {$status} " . round($took, 3) . ' ' . json_encode($body) . $err);

    // A trust whose Html went from the draft (rawKept): let go as it is read, the draft read before.
    [[$status, $body], $took, $err] = $locked(static fn (): array => $call('GET', '/api/pages/gone/raw-html'));
    check($err === '' && $status === 200 && ($body['trusted'] ?? null) === [] && $took >= 0.15, "letting a trust go waits for the lock: {$status} " . round($took, 3) . ' ' . json_encode($body) . $err);
    check((int) $db->query("SELECT COUNT(*) FROM raw_html WHERE page = 'gone'")->fetchColumn() === 0, 'and it is let go');

    // A link that shows the draft (preview): the draft read, then rendered, which lets the trust go (rawKept).
    $made = (new PreviewLinks($db, $now))->make('shown', 24, 'admin');
    [[$status, , $html], $took, $err] = $locked(static fn (): array => $api->preview($made['token'], 'shown/'));
    check($err === '' && $status === 200 && str_contains($html, 'なし') && $took >= 0.15, "a preview waits for the lock: {$status} " . round($took, 3) . ' ' . substr($html, 0, 40) . $err);
    check((int) $db->query("SELECT COUNT(*) FROM raw_html WHERE page = 'shown'")->fetchColumn() === 0, 'and the trust is let go');

    // A page put at an old address (dropStub), its row taken away: reached from a request only after
    // that request has written (a redirect deleted, a page published), so called here as it is.
    $db->prepare("INSERT INTO site_files (path, page) VALUES (?, '')")->execute(['old/index.html']);
    $dropStub = new ReflectionMethod(Api::class, 'dropStub');
    [$thrown, $took, $err] = $locked(static function () use ($dropStub, $api): ?string {
        try {
            $dropStub->invoke($api, 'old/index.html', null);
            return null;
        } catch (PDOException $e) {
            return $e->getMessage();
        }
    });
    check($err === '' && $thrown === null && $took >= 0.15, 'taking away an old address\'s row waits for the lock: ' . json_encode($thrown) . ' ' . round($took, 3) . $err);
    check((int) $db->query("SELECT COUNT(*) FROM site_files WHERE path = 'old/index.html'")->fetchColumn() === 0, 'and the row is gone');

    $db = null;
    removeTree($tmp);
}

foreach ($failures as $failure) {
    echo "FAIL: {$failure}\n";
}
echo "{$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
