<?php
// Tests for a site's design (Design.php, Api's /api/design…, the design's rows of Standalone::ROUTES,
// Renderer::withTheme; docs/design/design.md): the draft and publishing, a site without a design
// as before, the fonts on every kind of page, a restore, a font that left the list, and the entries.
// Usage: php packages/server/test-design.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/PageStore.php';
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
require __DIR__ . '/Forms.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Source\Fonts;
use WebGenEngine\Source\RenderError;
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

// Every file under $dir by its path, with its contents.
function treeOf(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $out[str_replace('\\', '/', substr((string) $file, strlen($dir) + 1))] = (string) file_get_contents((string) $file);
    }
    ksort($out);
    return $out;
}

function tablesOf(PDO $db): array
{
    return array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$defaultTheme = json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true, 512, JSON_THROW_ON_ERROR);
$fonts = Fonts::fromFile($packages . '/source');
$clock = 1_764_633_600_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-design-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$zen = 'https://fonts.googleapis.com/css2?family=Zen+Maru+Gothic:wght@400;700&amp;display=swap';
$zenLink = '<link rel="stylesheet" href="' . $zen . '">';
$page = static fn (string $words): string => "<Section>\n  <Heading level=\"1\">{$words}</Heading>\n  <Text>{$words}の文</Text>\n</Section>\n";

/**
 * A database, a design over $theme (the default one if null), a renderer asking it, and an Api made by
 * $api(renderer, design) in $dir; as the entries make them.
 *
 * @return array{0: PDO, 1: Design, 2: Api, 3: Renderer}
 */
$make = static function (string $dir, \Closure $api, ?array $theme = null) use ($packages, $defaultTheme, $fonts, $schema, $now): array {
    $db = PageStore::openDatabase('sqlite::memory:');
    $design = new Design($db, $theme ?? $defaultTheme, $fonts, $schema, $now);
    $renderer = Renderer::fromFiles($packages . '/source', $theme)->withTheme($design->theme(...));
    return [$db, $design, $api($db, $renderer, $design), $renderer];
};
// The answer as the browser reads it (JSON), so an empty object stays one.
$call = static function (Api $api, string $method, string $path, ?array $body = null, array $more = []) use ($json): array {
    [$status, $reply] = $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $method === 'POST' ? $json + $more : $more);
    return [$status, json_decode(json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR), json_encode($reply, JSON_UNESCAPED_UNICODE)];
};

// ------------------------------------------------- part 1: the draft, publishing and taking back (design.md §5)

$dir1 = $tmp . '/pages';
[$db, $design, $api] = $make($dir1, static fn (PDO $db, Renderer $r, Design $d): Api => new Api($db, $dir1, $format, $r, $now, design: $d));
$call($api, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ')]);
$call($api, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$before = treeOf($dir1);
$tables = tablesOf($db);
[$status, $reply, $raw] = $call($api, 'GET', '/api/design');
check($status === 200 && $reply['ok'] === true && $reply['theme'] === $defaultTheme && $reply['live'] === null && $reply['history'] === [], 'GET /api/design: the operator\'s theme, nothing live, no versions');
check($reply['draft']['revision'] === 0 && $reply['draft']['savedAt'] === null && $reply['draft']['actor'] === '' && str_contains($raw, '"draft":{"design":{"fonts":{}},'), 'no draft yet: the live design (none) as revision 0, its fonts an object in JSON: ' . $raw);
check(tablesOf($db) === $tables && !in_array('design_versions', tablesOf($db), true), 'reading makes no table');

[$status] = $api->handle('POST', '/api/design/draft', json_encode(['design' => [], 'baseRevision' => 0]), []);
check($status === 403, 'a POST without the editor\'s header and JSON is refused (CSRF, server.md §2.2)');
[$status] = $call($api, 'GET', '/api/design/draft');
[$status2] = $call($api, 'POST', '/api/design', []);
check($status === 405 && $status2 === 405, 'the draft is not read by GET, nor the design written by POST: 405');
[$status] = $call($api, 'POST', '/api/design/other', []);
check($status === 404, 'a way the design does not have: 404');
[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => []], 'baseRevision' => '0']);
check($status === 400 && $reply['reason'] === 'bad-request', 'a revision that is not a number: 400');
[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'Zen Maru Gothic']], 'baseRevision' => 0]);
check($status === 422 && $reply['reason'] === 'invalid' && $reply['problem']['key'] === 'fonts.heading', 'a font by its family\'s name, not a candidate\'s id: 422 with where');
[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['baseRevision' => 0]);
check($status === 422 && $reply['problem']['key'] === '', 'no design at all: 422');
[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 3]);
check($status === 409 && $reply['reason'] === 'conflict' && $reply['draft']['revision'] === 0, 'over another revision: 409 with the draft there is');
check(tablesOf($db) === $tables, 'refused saves make no table');

[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0], ['x-svc-actor' => 'chief']);
check($status === 200 && $reply['draft']['revision'] === 1 && $reply['draft']['design']['fonts']['heading'] === 'zen-maru-gothic' && $reply['draft']['actor'] === 'chief' && $reply['draft']['savedAt'] === $clock, 'the draft is saved as revision 1, with who and when');
check(array_values(array_diff(tablesOf($db), $tables)) === ['design_draft', 'design_versions'], 'the first save makes the two tables: ' . json_encode(array_values(array_diff(tablesOf($db), $tables))));
check(treeOf($dir1) === $before, 'a draft changes nothing on the site');
[, $reply] = $call($api, 'GET', '/api/design');
check($reply['live'] === null && $reply['draft']['revision'] === 1, 'GET gives the draft back');

[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 0]);
check($status === 409 && $reply['reason'] === 'stale' && $reply['draft']['revision'] === 1, 'publishing a revision the draft moved on from: 409 stale');
$clock += 60_000;
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 1], ['x-svc-actor' => 'chief']);
check($status === 200 && $reply['live']['n'] === 1 && $reply['live']['actor'] === 'chief' && $reply['live']['at'] === $clock && $reply['written'] === 1, 'publishing: version 1 is live, and the published page was written again: ' . json_encode($reply));
$html = (string) file_get_contents($dir1 . '/index.html');
$css = (string) file_get_contents($dir1 . '/style.css');
check(str_contains($html, $zenLink . "\n<link rel=\"stylesheet\" href=\"style.css\">"), 'the page loads the Google font before style.css, & written as &amp;');
check(str_contains($css, '  --wge-font-heading: "Zen Maru Gothic", "Hiragino Maru Gothic ProN"') && str_contains($css, '  --wge-font-body: system-ui,'), 'style.css has the headings\' font, the body\'s as it was');
check($design->theme()['font']['heading'] === $fonts->fontOf('zen-maru-gothic')['stack'], 'the design\'s theme has it');
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 1]);
check($status === 409 && $reply['reason'] === 'same', 'publishing what is live already: 409 same');

[$status, $reply] = $call($api, 'POST', '/api/design/undo-publish', ['n' => 2]);
[$status2, $reply2] = $call($api, 'POST', '/api/design/undo-publish', ['n' => '1']);
check($status === 409 && $reply['reason'] === 'not-live' && $status2 === 400, 'taking back a version that is not live: 409; a number as a string: 400');
$clock += 60_000;
[$status, $reply] = $call($api, 'POST', '/api/design/undo-publish', ['n' => 1]);
check($status === 200 && $reply['live'] === null && $reply['written'] === 1, 'taking version 1 back: nothing is live');
check(treeOf($dir1) === $before, 'and the site is again byte for byte what it was before the design');
[, $reply] = $call($api, 'GET', '/api/design');
check($reply['draft']['revision'] === 1 && $reply['draft']['design']['fonts']['heading'] === 'zen-maru-gothic' && count($reply['history']) === 1 && $reply['history'][0]['undoneAt'] === $clock, 'the draft stays, to publish again; the version is listed as taken back');
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 1]);
check($status === 200 && $reply['live']['n'] === 2 && str_contains((string) file_get_contents($dir1 . '/index.html'), $zenLink), 'published again: version 2, the font back on the site');
[, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'system-mincho', 'heading' => 'zen-maru-gothic']], 'baseRevision' => 1]);
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 2]);
check($status === 200 && $reply['live']['n'] === 3 && str_contains((string) file_get_contents($dir1 . '/style.css'), '--wge-font-body: "Hiragino Mincho ProN"'), 'a newer version over it: the body in the device\'s Mincho');
[$status, $reply] = $call($api, 'POST', '/api/design/undo-publish', ['n' => 3]);
check($status === 200 && $reply['live']['n'] === 2 && str_contains((string) file_get_contents($dir1 . '/style.css'), '--wge-font-body: system-ui,'), 'taking the newest back makes the one before it live again');
[, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => (object) []], 'baseRevision' => 2]);
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 3]);
check($status === 200 && $reply['live']['n'] === 4 && treeOf($dir1) === $before, 'a design that sets no font, published: the site as with the theme alone');
[, $reply] = $call($api, 'GET', '/api/design');
check(array_column($reply['history'], 'n') === [4, 3, 2, 1] && $reply['live']['n'] === 4, 'the versions, the newest first');

// The checks run inside SQLite's write lock (two admins cannot both pass them).
$db2 = new PDO('sqlite:' . $tmp . '/locked.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
$lockedDesign = new Design($db2, $defaultTheme, $fonts, $schema, $now);
$lockedDesign->saveDraft(['fonts' => ['body' => 'noto-sans-jp']], 0, '');
$other = new PDO('sqlite:' . $tmp . '/locked.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
$other->exec('BEGIN IMMEDIATE');
$threw = false;
try {
    $lockedDesign->publish(1, '');
} catch (PDOException) {
    $threw = true;
}
$other->exec('ROLLBACK');
check($threw && $lockedDesign->live() === null, 'while another holds the write lock, publishing waits (here it gives up) and changes nothing');
check($lockedDesign->publish(1, '')['ok'] === true, 'and goes through once the lock is free');
$db2 = $other = null;

// ------------------------------------------------- part 2: no design, as before (design.md §8)

// The same site twice, one Api with a design that was never saved and one without: the same answers,
// tables and files.
$twin = static function (string $dir, bool $withDesign) use ($make, $format, $now, $schema, $call, $page): array {
    $parts = static fn (Renderer $r): array => ['site' => new Site('合成の祭', $schema, ['ja', 'en']), 'blog' => new Blog('合成の日記', $format, $r, 'https://fest.example/blog/'), 'siteUrl' => 'https://fest.example/'];
    [$db, , $api] = $make($dir, static fn (PDO $db, Renderer $r, Design $d): Api => new Api(...['db' => $db, 'siteDir' => $dir, 'format' => $format, 'renderer' => $r, 'now' => $now] + $parts($r) + ($withDesign ? ['design' => $d] : [])));
    $answers = [];
    $answers[] = $call($api, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $answers[] = $call($api, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    $answers[] = $call($api, 'POST', '/api/pages/en-top/load', ['initialSource' => $page('Top'), 'meta' => ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']]);
    $answers[] = $call($api, 'POST', '/api/pages/en-top/publish', ['revision' => 0]);
    $answers[] = $call($api, 'POST', '/api/pages/p-1/load', ['initialSource' => $page('記事'), 'meta' => ['title' => '記事', 'date' => '2026-12-03']]);
    $answers[] = $call($api, 'POST', '/api/pages/p-1/publish', ['revision' => 0]);
    $answers[] = $call($api, 'GET', '/api/ping');
    $answers[] = $call($api, 'GET', '/api/pages');
    $api->rebuildSite();
    return [$answers, tablesOf($db), treeOf($dir)];
};
[$answersWith, $tablesWith, $treeWith] = $twin($tmp . '/twin-with', true);
[$answersWithout, $tablesWithout, $treeWithout] = $twin($tmp . '/twin-without', false);
check($answersWith === $answersWithout, 'with a design never saved, the answers are those without one (ping, the list, loading and publishing)');
check($tablesWith === $tablesWithout && !in_array('design_draft', $tablesWith, true), 'the same tables, none of the design\'s');
check($treeWith === $treeWithout && count($treeWith) > 4, 'the same files, byte for byte, written again too (' . count($treeWith) . ' files)');
$plain = Renderer::fromFiles($packages . '/source');
$asked = Renderer::fromFiles($packages . '/source')->withTheme(static fn (): array => $defaultTheme);
$doc = $format->parse($page('同じ'));
check($asked->stylesheet() === $plain->stylesheet() && $asked->renderPage($doc, 't') === $plain->renderPage($doc, 't'), 'a renderer that asks for the theme it was given writes what it wrote before');

// ------------------------------------------------- part 3: the fonts on every kind of page (design.md §6)

$dir3 = $tmp . '/everywhere';
$declared = ['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]];
[$db, $design, $api, $renderer3] = $make($dir3, static fn (PDO $db, Renderer $r, Design $d): Api => new Api(
    $db, $dir3, $format, $r, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成の日記', $format, $r, 'https://fest.example/blog/'),
    site: new Site('合成の祭', $schema, ['ja', 'en']), data: Data::fromDeclaration($declared), design: $d,
));
$entry = json_encode(['v' => 1, 'fields' => ['name' => '合成のコーラス']], JSON_UNESCAPED_UNICODE) . "\n";
$call($api, 'POST', '/api/pages/data-event-chorus/load', ['initialSource' => $entry, 'create' => true]);
$call($api, 'POST', '/api/pages/data-event-chorus/publish', ['revision' => 0]);
foreach ([
    ['top', $page('トップ'), ['title' => 'トップ', 'path' => 'index.html']],
    ['events', "<Section>\n  <Heading level=\"1\">企画</Heading>\n  <Collection type=\"event\" />\n</Section>\n", ['title' => '企画', 'path' => 'events.html']],
    ['en-top', $page('Top'), ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']],
    ['p-1', $page('記事'), ['title' => '記事', 'date' => '2026-12-03']],
] as [$id, $source, $meta]) {
    $call($api, 'POST', "/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => $meta]);
    $call($api, 'POST', "/api/pages/{$id}/publish", ['revision' => 0]);
}
$call($api, 'POST', '/api/pages/part-header/load', ['initialSource' => "<Heading level=\"2\" font=\"body\">合成の祭</Heading>\n"]);
$call($api, 'POST', '/api/pages/part-header/publish', ['revision' => 0]);
$files = ['index.html', 'events.html', 'en/index.html', 'blog/index.html', 'blog/p-1/index.html'];
foreach ($files as $f) {
    check(is_file($dir3 . '/' . $f) && !str_contains((string) file_get_contents($dir3 . '/' . $f), 'fonts.googleapis.com'), "{$f}: written, with no Google font before a design");
}
$call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'biz-udpgothic', 'heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 1]);
check($status === 200 && $reply['written'] >= 4, 'publishing the design on a site with a blog, two languages and a list of data: ' . json_encode($reply));
// The families in the list's order (fonts.json), not the slots'.
$both ='https://fonts.googleapis.com/css2?family=BIZ+UDPGothic:wght@400;700&amp;family=Zen+Maru+Gothic:wght@400;700&amp;display=swap';
foreach ($files as $f) {
    $html = (string) file_get_contents($dir3 . '/' . $f);
    check(substr_count($html, '<link rel="stylesheet" href="' . $both . '">') === 1, "{$f}: the one Google stylesheet of both fonts");
}
check(str_contains((string) file_get_contents($dir3 . '/events.html'), 'class="wge-card-title"') && str_contains((string) file_get_contents($dir3 . '/blog/index.html'), '<h2 class="wge-posts-title">'), 'the list\'s cards and the blog\'s contents have their titles in heading elements (the headings\' font, base.css)');
check(str_contains((string) file_get_contents($dir3 . '/index.html'), '<h2 class="wge-heading wge-font-body">合成の祭</h2>'), 'the header\'s heading set to the body\'s font keeps its class');
foreach (array_keys(array_filter(treeOf($dir3), static fn (string $c, string $p): bool => str_ends_with($p, 'style.css'), ARRAY_FILTER_USE_BOTH)) as $f) {
    $css = (string) file_get_contents($dir3 . '/' . $f);
    check(str_contains($css, '--wge-font-body: "BIZ UDPGothic"') && str_contains($css, '--wge-font-heading: "Zen Maru Gothic"'), "{$f}: both fonts");
}
check($renderer3->stylesheet() === (string) file_get_contents($dir3 . '/style.css'), 'the renderer the Api was given writes with the design too (it asks each time)');

// ------------------------------------------------- part 4: who may (Standalone::ROUTES, foundation.md §2)

foreach ([['GET', '/api/design'], ['POST', '/api/design/draft'], ['POST', '/api/design/publish'], ['POST', '/api/design/undo-publish']] as [$method, $path]) {
    check((Standalone::routeOf($method, $path)[2] ?? null) === 'admin', "{$method} {$path}: admins only");
}
foreach ([['POST', '/api/design'], ['GET', '/api/design/draft'], ['POST', '/api/design/delete'], ['GET', '/api/designs']] as [$method, $path]) {
    check(Standalone::routeOf($method, $path) === null, "{$method} {$path}: not in the table (403)");
}

// Through the entry's gate, with the pages a form answers with written again.
$dir4 = $tmp . '/standalone';
$host = 'cms.example.com';
$editor = 'https://cms.example.com';
$db4 = PageStore::openDatabase('sqlite::memory:');
$design4 = new Design($db4, $defaultTheme, $fonts, $schema, $now);
$styled = Renderer::fromFiles($packages . '/source')->withTheme($design4->theme(...))->withFormStyles(static fn (): bool => Forms::anyPublished($db4));
$forms4 = new Forms($db4, $format, $styled, $dir4, 'https://example.com/', $editor, [$editor], null, $now);
$api4 = new Api($db4, $dir4, $format, $styled, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), formAction: $forms4->actionFor(...), design: $design4);
$accounts = new Accounts($db4, $now, hashOptions: ['cost' => 4]);
$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1'];
foreach ($pw as $role => $password) {
    $accounts->addUser($role, $role, $password);
}
$sa = new Standalone($accounts, $api4, $db4, $packages, $dir4, [$editor], null, $now, copySamples: false, forms: $forms4);
$jar = [];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null) use ($sa, &$jar, $host, $editor): array {
    $h = ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => $editor, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($jar[$as])) {
        $h += ['cookie' => '__Host-wge-session=' . $jar[$as]];
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if ($as !== null && preg_match('/^__Host-wge-session=([^;]*)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $jar[$as] = $m[1];
    }
    return [$status, json_decode($out, true)];
};
foreach ($pw as $role => $password) {
    $req('POST', '/api/login', ['name' => $role, 'password' => $password], $role);
}
foreach (['writer', 'editor'] as $role) {
    [$status, $reply] = $req('GET', '/api/design', null, $role);
    [$status2, $reply2] = $req('POST', '/api/design/draft', ['design' => ['fonts' => []], 'baseRevision' => 0], $role);
    check($status === 403 && ($reply['need'] ?? null) === 'admin' && $status2 === 403 && ($reply2['need'] ?? null) === 'admin', "a {$role} may neither see nor change the design");
}
$contact = "<Section>\n  <Form name=\"inquiry\">\n    <Field type=\"text\" name=\"name\" label=\"お名前\" />\n    <Submit>送信する</Submit>\n  </Form>\n</Section>\n";
$req('POST', '/api/pages/contact/load', ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']], 'admin');
$req('POST', '/api/pages/contact/publish', ['revision' => 0], 'admin');
$sent = $dir4 . '/_wge/forms/sent.html';
check(is_file($sent) && !str_contains((string) file_get_contents($sent), 'fonts.googleapis.com'), 'a page with a form published: the page a form answers with, without a design');
[$status, $reply] = $req('GET', '/api/design', null, 'admin');
check($status === 200 && $reply['live'] === null, 'an admin sees the design');
$req('POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0], 'admin');
[$status, $reply] = $req('POST', '/api/design/publish', ['revision' => 1], 'admin');
check($status === 200 && $reply['live']['actor'] === 'admin', 'an admin publishes it, named as who did');
check(str_contains((string) file_get_contents($sent), $zenLink) && str_contains((string) file_get_contents($dir4 . '/contact.html'), $zenLink), 'the page a form answers with is written again with the font, as the pages are');
[$status] = $req('POST', '/api/design/undo-publish', ['n' => 1], 'admin');
check($status === 200 && !str_contains((string) file_get_contents($sent), 'fonts.googleapis.com'), 'and again without it when the design is taken back');

// ------------------------------------------------- part 5: a restore puts the design back with the pages (design.md §6)

$data5 = $tmp . '/restore-data';
$dir5 = $tmp . '/restore-site';
mkdir($data5, 0775, true);
$db5 = PageStore::openDatabase('sqlite:' . $data5 . '/wge.sqlite');
$design5 = new Design($db5, $defaultTheme, $fonts, $schema, $now);
$renderer5 = Renderer::fromFiles($packages . '/source')->withTheme($design5->theme(...));
$backups = new Backups($db5, $data5, $dir5, now: $now, deny: Htaccess::denyAll());
$api5 = new Api($db5, $dir5, $format, $renderer5, $now, siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), backups: $backups, design: $design5);
$call($api5, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$call($api5, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$noDesign = treeOf($dir5);
$clock += 1000;
[, $reply] = $call($api5, 'POST', '/api/backups', []);
$beforeDesign = $reply['backup']['id'];
$manifest = json_decode((string) file_get_contents($data5 . '/backups/' . $beforeDesign . '/manifest.json'), true);
check(isset($manifest['tables']['pages']) && !array_key_exists('design_versions', $manifest['tables']), 'a backup taken before any design has none of its tables');
$call($api5, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
$call($api5, 'POST', '/api/design/publish', ['revision' => 1]);
$clock += 1000;
[, $reply] = $call($api5, 'POST', '/api/backups', []);
$withZen = $reply['backup']['id'];
$zenTree = treeOf($dir5);
$call($api5, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'shippori-mincho']], 'baseRevision' => 1]);
$call($api5, 'POST', '/api/design/publish', ['revision' => 2]);
check(str_contains((string) file_get_contents($dir5 . '/index.html'), 'Shippori+Mincho'), 'a newer design is on the site');
$clock += 1000;
[$status, $reply] = $call($api5, 'POST', "/api/backups/{$withZen}/restore", []);
check($status === 200 && treeOf($dir5) === $zenTree && $design5->live()['design']['fonts'] === ['heading' => 'zen-maru-gothic'], 'restoring a backup with another design: that design is live again and the site is what it was then');
[, $reply] = $call($api5, 'GET', '/api/design');
check($reply['draft']['revision'] === 1 && $reply['draft']['design']['fonts']['heading'] === 'zen-maru-gothic', 'its draft too');
$clock += 1000;
[$status] = $call($api5, 'POST', "/api/backups/{$beforeDesign}/restore", []);
check($status === 200 && treeOf($dir5) === $noDesign && $design5->live() === null, 'restoring one from before any design: the theme as it is, the site as it was then');
check(in_array('design_versions', Backups::RESTORED, true) && in_array('design_draft', Backups::RESTORED, true), 'the design\'s tables are among those a restore puts back');
$db5 = null;

// ------------------------------------------------- part 6: a font that left the list (design.md §4)

$dir6 = $tmp . '/gone';
[$db, $design, $api] = $make($dir6, static fn (PDO $db, Renderer $r, Design $d): Api => new Api($db, $dir6, $format, $r, $now, design: $d));
$call($api, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ')]);
$call($api, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'noto-sans-jp', 'heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
$call($api, 'POST', '/api/design/publish', ['revision' => 1]);
// A newer WGE without one of them: the database still names it.
$db->exec("UPDATE design_versions SET design = '{\"fonts\":{\"body\":\"gone-font\",\"heading\":\"zen-maru-gothic\"}}'");
$db->exec("UPDATE design_draft SET design = '{\"fonts\":{\"body\":\"gone-font\",\"heading\":\"zen-maru-gothic\"}}'");
[$status, $reply] = $call($api, 'GET', '/api/design');
check($status === 200 && $reply['live']['design']['fonts']['body'] === 'gone-font', 'the screen is told the font kept, to say it left the list');
check($design->theme()['font']['body'] === $defaultTheme['font']['body'] && $design->theme()['font']['heading'] === $fonts->fontOf('zen-maru-gothic')['stack'], 'its slot is the theme\'s; the other keeps its font');
$written = $api->rebuildSite();
check($written === ['top'] && str_contains((string) file_get_contents($dir6 . '/index.html'), $zenLink), 'the site is still written, with the font that is there');
[$status, $reply] = $call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'gone-font']], 'baseRevision' => 1]);
check($status === 422 && $reply['problem']['key'] === 'fonts.body', 'it can no longer be saved');
$db->exec("UPDATE design_versions SET design = 'not json'");
check($design->theme() === $defaultTheme, 'a design that cannot be read is no design (never an error)');

// The operator's theme loads four stylesheets: with one slot left to it, Google's would be a fifth.
$four = $defaultTheme;
$four['font']['stylesheet'] = ['https://fonts.example/1.css', 'https://fonts.example/2.css', 'https://fonts.example/3.css', 'https://fonts.example/4.css'];
$dir8 = $tmp . '/four';
[$db, $design, $api] = $make($dir8, static fn (PDO $db, Renderer $r, Design $d): Api => new Api($db, $dir8, $format, $r, $now, design: $d), $four);
$call($api, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ')]);
$call($api, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$fourBefore = treeOf($dir8);
$call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 1]);
check($status === 422 && $reply['reason'] === 'theme' && $reply['problem']['key'] === 'font.stylesheet', 'a design that makes no theme with the operator\'s (a fifth stylesheet) is refused: ' . json_encode($reply));
check($design->live() === null && treeOf($dir8) === $fourBefore, 'and nothing is published nor written');
$call($api, 'POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'noto-sans-jp', 'heading' => 'zen-maru-gothic']], 'baseRevision' => 1]);
[$status, $reply] = $call($api, 'POST', '/api/design/publish', ['revision' => 2]);
check($status === 200 && substr_count((string) file_get_contents($dir8 . '/index.html'), 'rel="stylesheet"') === 2, 'both slots set: the operator\'s four go, Google\'s one and style.css stay');
// A theme.json changed after the design was published (four stylesheets, the body left to it): the
// design is passed over, and the site is written with the theme as it is.
$db->exec("UPDATE design_versions SET design = '{\"fonts\":{\"heading\":\"zen-maru-gothic\"}}'");
check($design->theme() === $four, 'a published design that no longer goes with theme.json is passed over');
check($api->rebuildSite() === ['top'] && treeOf($dir8) === $fourBefore, 'and the site is written with the theme alone, not stopped');

// A theme the closure gives is checked as the constructor checks its own.
$broken = Renderer::fromFiles($packages . '/source')->withTheme(static fn (): array => ['font' => []] + $defaultTheme);
try {
    $broken->stylesheet();
    check(false, 'a wrong theme from the design is refused');
} catch (RenderError $e) {
    check($e->key === 'font.body', 'a wrong theme from the design is refused (E_THEME)');
}

// ------------------------------------------------- part 7: the entries (--rebuild writes with the design)

$data7 = $tmp . '/entry-data';
mkdir($data7, 0775, true);
$db7 = PageStore::openDatabase('sqlite:' . $data7 . '/wge.sqlite');
$design7 = new Design($db7, $defaultTheme, $fonts, $schema, $now);
$api7 = new Api($db7, $data7 . '/site', $format, Renderer::fromFiles($packages . '/source')->withTheme($design7->theme(...)), $now, design: $design7);
$call($api7, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ')]);
$call($api7, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$call($api7, 'POST', '/api/design/draft', ['design' => ['fonts' => ['heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
$call($api7, 'POST', '/api/design/publish', ['revision' => 1]);
$db7 = null;
$keyFile = $tmp . '/svc.key';
file_put_contents($keyFile, bin2hex(random_bytes(32)));
$run = static function (string $entry, array $env) use ($data7): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/' . $entry, '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['WGE_DATA' => $data7] + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
foreach ([['standalone-entry.php', []], ['trusted-front.php', ['WGE_SVC_KEY_FILE' => $keyFile, 'WGE_SVC_CLIENT' => 'test-front']]] as [$entryFile, $env]) {
    unlink($data7 . '/site/index.html');
    unlink($data7 . '/site/style.css');
    [$code, $out, $err] = $run($entryFile, $env);
    check($code === 0 && str_contains((string) @file_get_contents($data7 . '/site/index.html'), $zenLink) && str_contains((string) @file_get_contents($data7 . '/site/style.css'), '--wge-font-heading: "Zen Maru Gothic"'), "{$entryFile} --rebuild writes the pages with the design ({$code} {$out} {$err})");
}

// ------------------------------------------------- part 8: a theme.json with keys this version does not know

// A later version's theme (updates.md §11): the keys this version does not know are left out where the
// entries read it, so cron, a rebuild and the editor's requests run, with the pages as without them; the
// file stays as it is. A value of a key it knows that is wrong still stops them, as before.
$data8 = $tmp . '/later-theme';
mkdir($data8, 0775, true);
$db8 = PageStore::openDatabase('sqlite:' . $data8 . '/wge.sqlite');
$api8 = new Api($db8, $data8 . '/site', $format, Renderer::fromFiles($packages . '/source'), $now);
$call($api8, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ')]);
$call($api8, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$db8 = $api8 = null;
$plainCss = (string) file_get_contents($data8 . '/site/style.css');
$later = $defaultTheme;
$later['fontSize']['h9'] = '2rem';
$later['shadow'] = ['card' => '0 1px 2px #0003'];
$laterBytes = json_encode($later, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
file_put_contents($data8 . '/theme.json', $laterBytes);
$run8 = static function (string $entry, array $args, array $env = []) use ($data8, $keyFile): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1]);
    $front = $entry === 'trusted-front.php' ? ['WGE_SVC_KEY_FILE' => $keyFile, 'WGE_SVC_CLIENT' => 'test-front'] : [];
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/' . $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + $front + ['WGE_DATA' => $data8] + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $run8('standalone-entry.php', ['--cron']);
check($code === 0 && $err === '', "standalone-entry.php --cron runs with a later version's theme.json ({$code} {$out} {$err})");
foreach (['standalone-entry.php', 'trusted-front.php'] as $entryFile) {
    @unlink($data8 . '/site/style.css');
    [$code, $out, $err] = $run8($entryFile, ['--rebuild']);
    $css = (string) @file_get_contents($data8 . '/site/style.css');
    check($code === 0 && $css === $plainCss && !str_contains($css, 'font-size-h9') && !str_contains($css, '#0003'), "{$entryFile} --rebuild writes the pages as without the keys it does not know ({$code} {$err})");
}
// The editor's requests through PHP's built-in server: answered, not 503.
$port8 = 0;
$server8 = null;
for ($try = 0; $try < 20 && $server8 === null; $try++) {
    $port8 = random_int(20000, 45000);
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port8, __DIR__ . '/standalone-entry.php'], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server8.log', 'a'], 2 => ['file', $tmp . '/server8.log', 'a']], $pipes8, null, ['WGE_DATA' => $data8, 'WGE_ORIGIN' => 'http://127.0.0.1:' . $port8, 'WGE_SECOND_FACTOR' => 'optional'] + $inherited);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100_000);
        $sock = @fsockopen('127.0.0.1', $port8, $errno, $errstr, 0.2);
        if ($sock !== false) {
            fclose($sock);
            $up = true;
        }
    }
    if ($up && proc_get_status($proc)['running']) {
        $server8 = $proc;
    } else {
        proc_terminate($proc);
    }
}
// [status, the answer as JSON, the cookies it sets] of a request to it.
$http8 = static function (string $method, string $path, ?array $body = null, string $cookie = '') use (&$port8): array {
    $headers = "x-wge-request: 1\r\nOrigin: http://127.0.0.1:{$port8}\r\ncontent-type: application/json\r\n" . ($cookie !== '' ? "Cookie: {$cookie}\r\n" : '');
    $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 10, 'header' => $headers, 'content' => $body === null ? '' : json_encode($body)]]);
    $got = @file_get_contents('http://127.0.0.1:' . $port8 . $path, false, $context);
    $cookies = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;\s]+=[^;]*)/i', $line, $c) === 1) {
            $cookies[] = $c[1];
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $got, true), implode('; ', $cookies)];
};
if ($server8 !== null) {
    [$ping] = $http8('GET', '/api/ping');
    [$login] = $http8('GET', '/editor/login.html');
    check(!in_array($ping, [0, 503], true) && $login === 200, "the editor's requests are answered ({$ping} {$login})");
    // An admin is told on the security screen which keys are not used.
    $add = proc_open([PHP_BINARY, __DIR__ . '/standalone-entry.php', '--add-admin', 'admin'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $addPipes, null, ['WGE_DATA' => $data8] + $inherited);
    fwrite($addPipes[0], "admin-password-1\n");
    fclose($addPipes[0]);
    stream_get_contents($addPipes[1]);
    stream_get_contents($addPipes[2]);
    proc_close($add);
    [$signed, , $cookie] = $http8('POST', '/api/login', ['name' => 'admin', 'password' => 'admin-password-1']);
    [$status, $report] = $http8('GET', '/api/security', null, $cookie);
    $told = array_values(array_filter($report['items'] ?? [], static fn (mixed $i): bool => is_array($i) && ($i['id'] ?? null) === 'unused-settings'));
    check($signed === 200 && $status === 200 && count($told) === 1 && $told[0]['level'] === 'notice' && ($told[0]['files'] ?? null) === [['file' => 'theme.json', 'names' => ['fontSize.h9', 'shadow'], 'count' => 2]],
        'the security screen says which keys are not used: ' . json_encode([$signed, $status, $told], JSON_UNESCAPED_UNICODE));
    proc_terminate($server8);
    proc_close($server8);
} else {
    check(false, 'PHP\'s built-in server started');
}
check((string) file_get_contents($data8 . '/theme.json') === $laterBytes, 'theme.json is left as it is');
// A value of a key this version knows that is wrong: refused as before, whatever else the file has.
$broken = $later;
$broken['fontSize']['md'] = '1rem;}body{display:none';
file_put_contents($data8 . '/theme.json', json_encode($broken, JSON_UNESCAPED_SLASHES));
[$code, , $err] = $run8('standalone-entry.php', ['--cron']);
check($code === 1 && str_contains($err, 'E_THEME fontSize.md'), "a wrong value of a key it knows still stops cron ({$code} {$err})");

removeTree($tmp);
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . ' design: ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
