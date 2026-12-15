<?php
// Tests for the links that show a page's draft to someone not signed in (PreviewLinks.php, Api's
// preview-links and preview(), Standalone's rows; docs/design/editor-ux.md §3.15).
// Usage: php packages/server/test-preview-links.php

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
use WebGenEngine\Server\PreviewLinks;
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
$hour = 3_600_000;

// ------------------------------------------------- part 1: the links themselves

$db = TestDb::open('sqlite::memory:');
$links = new PreviewLinks($db, $now);
check($links->make('about', 5, 'admin') === 'hours' && $links->make('about', 0, 'admin') === 'hours', 'a link lasts a day, three days or a week only');
$made = $links->make('about', 24, 'admin');
check(is_array($made) && preg_match('/^' . PreviewLinks::TOKEN . '$/D', $made['token']) === 1 && $made['until'] === $clock + 24 * $hour, 'a link: 43 characters of base64url, until a day from now');
$kept = $db->query('SELECT token_hash FROM preview_links')->fetchAll(PDO::FETCH_COLUMN);
check(count($kept) === 1 && $kept[0] !== $made['token'] && !str_contains((string) $kept[0], $made['token']) && strlen((string) $kept[0]) === 64, 'only a hash of the token is kept');
check($links->pageOf($made['token']) === ['page' => 'about', 'until' => $made['until']], 'the token opens its page');
check($links->pageOf(strrev($made['token'])) === null && $links->pageOf('short') === null && $links->pageOf($made['token'] . 'x') === null && $links->pageOf('') === null, 'another token opens nothing');
$open = $links->open('about');
check(count($open) === 1 && $open[0]['madeBy'] === 'admin' && !str_contains(json_encode($open), $made['token']) && $links->open('other') === [], 'the list names who made it and until when, never the token');
check(!$links->revoke('other', $made['id']) && $links->pageOf($made['token']) !== null, 'a link is made unusable from its own page only');
check($links->revoke('about', $made['id']) && $links->pageOf($made['token']) === null && $links->open('about') === [] && !$links->revoke('about', $made['id']), 'made unusable, it opens nothing at once, and is not listed');
$later = $links->make('about', 24, 'admin');
$clock += 24 * $hour - 1;
check($links->pageOf($later['token']) !== null, 'it opens until its last moment');
$clock += 1;
check($links->pageOf($later['token']) === null && $links->open('about') === [] && !$links->revoke('about', $later['id']), 'past its time it opens nothing, and is not listed');
for ($i = 0; $i < PreviewLinks::MAX_OPEN; $i++) {
    $links->make('many', 72, 'editor');
}
check($links->make('many', 72, 'editor') === 'too-many' && count($links->open('many')) === PreviewLinks::MAX_OPEN, 'ten open links of a page at most');
check($links->revokeAll('many') === PreviewLinks::MAX_OPEN && is_array($links->make('many', 72, 'editor')), 'all taken back at once (a page deleted), new ones can be made');
$clock += 35 * 86_400_000;
$links->make('fresh', 24, 'admin');
check((int) $db->query("SELECT COUNT(*) FROM preview_links WHERE page IN ('about', 'many')")->fetchColumn() === 0, 'links past their time are forgotten after 30 days');

// ------------------------------------------------- part 2: the save API's ways

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-preview-' . bin2hex(random_bytes(4));
$siteDir = $tmp . '/site';
mkdir($siteDir, 0775, true);
$db = TestDb::open('sqlite::memory:');
$api = new Api($db, $siteDir, $format, $renderer, $now, siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), previewLinks: true);
$call = static fn (string $method, string $path, ?array $body = null, array $headers = []): array => $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), ($body === null ? [] : $json) + $headers);
$published = "<Section>\n  <Heading level=\"1\">合成の案内</Heading>\n  <Text>公開した文</Text>\n</Section>\n";
$drafted = "<Section>\n  <Heading level=\"1\">合成の案内</Heading>\n  <Text>まだ公開していない文</Text>\n  <Image src=\"../media/0123456789abcdef.png\" alt=\"合成の絵\" />\n</Section>\n";
$call('POST', '/api/pages/top/load', ['initialSource' => $published]);
[$status] = $call('POST', '/api/pages/about/load', ['initialSource' => $published, 'meta' => ['title' => '案内', 'path' => 'about/index.html']]);
check($status === 200, 'a site\'s page is made');
$call('POST', '/api/pages/about/publish', ['revision' => 0]);
$call('POST', '/api/pages/about/draft', ['source' => $drafted, 'baseRevision' => 0]);
check(str_contains((string) file_get_contents($siteDir . '/about/index.html'), '公開した文'), 'its published page is on the site');

[$status, $ping] = $call('GET', '/api/ping');
check($status === 200 && ($ping['previewLinks'] ?? null) === true, 'ping says the links are here');
[$status, $body] = $call('GET', '/api/pages/about/preview-links');
check($status === 200 && $body['links'] === [] && $body['hours'] === [24, 72, 168] && $body['max'] === 10, 'none at first, with the times they may last');
[$status] = $api->handle('POST', '/api/pages/about/preview-links', json_encode(['hours' => 72]), ['content-type' => 'application/json']);
check($status === 403, 'made only from the editor (its header and JSON)');
[$status, $body] = $call('POST', '/api/pages/about/preview-links', ['hours' => 12]);
check($status === 400, 'a time not offered is refused');
[$status, $body] = $call('POST', '/api/pages/about/preview-links', ['hours' => 72], ['x-svc-actor' => 'editor']);
check($status === 200 && preg_match('#^preview/(' . PreviewLinks::TOKEN . ')/about/$#D', $body['path'] ?? '', $m) === 1 && $body['until'] === $clock + 72 * $hour, 'made: its address from the server\'s base, at the page\'s own path: ' . json_encode($body));
$token = $m[1];
$linkId = $body['id'];
[$status, $body] = $call('GET', '/api/pages/about/preview-links');
check($status === 200 && count($body['links']) === 1 && $body['links'][0]['madeBy'] === 'editor' && !str_contains(json_encode($body), $token), 'listed with who made it, never its token');
foreach (['part-header', 'part-404', 'nothing'] as $id) {
    [$status] = $call('GET', "/api/pages/{$id}/preview-links");
    check($status === 404, "no link for {$id} (no page of its own to show, or none made)");
}

// ------------------------------------------------- part 3: what a link shows

[$status, $headers, $html] = $api->preview($token, 'about/');
check($status === 200 && str_starts_with($headers['Content-Type'], 'text/html') && str_contains($html, 'まだ公開していない文') && !str_contains($html, '公開した文</'), 'the draft is shown, not the published page');
check(!str_contains((string) file_get_contents($siteDir . '/about/index.html'), 'まだ公開していない文'), 'and nothing of the site changed');
check(str_contains($headers['Content-Security-Policy'], 'sandbox') && !str_contains($headers['Content-Security-Policy'], 'allow-scripts') && !str_contains($headers['Content-Security-Policy'], 'allow-same-origin') && !str_contains($headers['Content-Security-Policy'], 'allow-forms') && str_contains($headers['Content-Security-Policy'], "script-src 'none'") && str_contains($headers['Content-Security-Policy'], "frame-ancestors 'none'"), 'sandboxed: no script, no form, not the editor\'s origin, never framed');
check($headers['X-Robots-Tag'] === 'noindex, nofollow, noarchive' && $headers['Referrer-Policy'] === 'no-referrer' && $headers['Cache-Control'] === 'no-store, private' && $headers['X-Frame-Options'] === 'DENY', 'not for search engines, no Referer with the token, kept by no cache');
check(str_contains($html, '<meta name="robots" content="noindex, nofollow, noarchive">') && str_contains($html, '<meta name="referrer" content="no-referrer">') && str_contains($html, 'これは公開前の下書きのプレビューです。') && str_contains($html, ' まで使えます。'), 'its head says so too, and a line says it is a draft and until when');
check(str_contains($html, '../media/0123456789abcdef.png') && str_contains($html, '../style.css'), 'its addresses as on the site, from its own folder');
[$status, $headers] = $api->preview($token, 'about');
check($status === 302 && $headers['Location'] === 'about/', 'its folder without "/" is sent to the folder');
[$status, , $same] = $api->preview($token, 'about/index.html');
check($status === 200 && $same === $html, 'and its index.html is the page');
[$status, $headers, $css] = $api->preview($token, 'style.css');
check($status === 200 && str_starts_with($headers['Content-Type'], 'text/css') && $css === $renderer->stylesheet(), 'style.css as the pages read it');
mkdir($siteDir . '/media');
file_put_contents($siteDir . '/media/0123456789abcdef.png', "\x89PNG\r\n\x1a\nfake");
file_put_contents($siteDir . '/media/page.html', '<p>x</p>');
file_put_contents($siteDir . '/.secret.css', 'x');
[$status, $headers, $png] = $api->preview($token, 'media/0123456789abcdef.png');
check($status === 200 && $headers['Content-Type'] === 'image/png' && $png === "\x89PNG\r\n\x1a\nfake" && str_contains($headers['Content-Security-Policy'], 'sandbox'), 'the site\'s pictures its page reads, with the same headers');
[$notFound, $nfHeaders, $nfBody] = $api->preview($token, 'nothing.png');
check($notFound === 404 && $nfBody === "not found\n" && str_contains($nfHeaders['Content-Security-Policy'], 'sandbox'), 'a file not there: not found');
foreach (['media/page.html', '', 'index.html', 'blog/', '.secret.css', 'media/../about/', '../site/media/0123456789abcdef.png', 'media//0123456789abcdef.png', 'about/index.php'] as $rest) {
    check($api->preview($token, $rest) === [$notFound, $nfHeaders, $nfBody], 'not shown, the same answer: ' . json_encode($rest));
}
foreach ([strrev($token), substr($token, 1) . 'A', 'x'] as $wrong) {
    check($api->preview($wrong, 'about/') === [$notFound, $nfHeaders, $nfBody], 'another token: the same answer as a wrong address');
}

// A post of the site's blog, at its own address.
$call('POST', '/api/pages/news-1/load', ['initialSource' => $drafted, 'meta' => ['title' => '合成のお知らせ', 'date' => '2026-12-15']]);
[$status, $body] = $call('POST', '/api/pages/news-1/preview-links', ['hours' => 24]);
check($status === 200 && preg_match('#^preview/(' . PreviewLinks::TOKEN . ')/blog/news-1/$#D', $body['path'] ?? '', $p) === 1, 'a post\'s link, at blog/<id>/');
[$status, , $post] = $api->preview($p[1], 'blog/news-1/');
check($status === 200 && str_contains($post, 'まだ公開していない文') && str_contains($post, '合成のお知らせ'), 'a post never published is shown as it would be');
check($api->preview($p[1], 'about/')[0] === 404 && $api->preview($p[1], 'blog/style.css')[0] === 200, 'a link shows its own page only, with the stylesheet');

// Taken back, past its time, or its page deleted: nothing.
[$status] = $call('POST', "/api/pages/about/preview-links/{$linkId}/revoke", []);
check($status === 200 && $api->preview($token, 'about/')[0] === 404, 'made unusable, it shows nothing at once');
[$status, $body] = $call('POST', "/api/pages/about/preview-links/{$linkId}/revoke", []);
check($status === 404 && $body['reason'] === 'no-link', 'twice: no such link');
[, $body] = $call('POST', '/api/pages/about/preview-links', ['hours' => 24]);
preg_match('#^preview/(' . PreviewLinks::TOKEN . ')/#', $body['path'], $q);
$clock += 24 * $hour;
check($api->preview($q[1], 'about/')[0] === 404, 'past its time, nothing');
$call('POST', '/api/pages/plan/load', ['initialSource' => $drafted, 'meta' => ['title' => '計画', 'path' => 'plan/index.html']]);
[, $body] = $call('POST', '/api/pages/plan/preview-links', ['hours' => 24]);
preg_match('#^preview/(' . PreviewLinks::TOKEN . ')/#', $body['path'], $q);
check($api->preview($q[1], 'plan/')[0] === 200, 'a page never published has its link too');
[$status] = $call('POST', '/api/pages/plan/delete', []);
check($status === 200 && $api->preview($q[1], 'plan/')[0] === 404, 'its page deleted, nothing');
$call('POST', '/api/pages/plan/restore', []);
check($api->preview($q[1], 'plan/')[0] === 404, 'nor once the page is restored: its links went with it');

// Not given (a front, an edition): not here at all.
$off = new Api(TestDb::open('sqlite::memory:'), $siteDir, $format, $renderer, $now, site: new Site('合成の祭', $schema));
[, $ping] = $off->handle('GET', '/api/ping', '', []);
[$status] = $off->handle('GET', '/api/pages/about/preview-links', '', []);
check(!isset($ping['previewLinks']) && $status === 404 && $off->preview($token, 'about/')[0] === 404, 'where they are not given: not in ping, not found');

// ------------------------------------------------- part 4: through the server on its own

$cheap = ['cost' => 4];
$accounts = new Accounts($db, $now, hashOptions: $cheap);
$accounts->addUser('admin', 'admin', 'admin-password-1');
$accounts->addUser('writer', 'writer', 'writer-password-1');
$host = '127.0.0.1:8770';
$saApi = new Api($db, $siteDir, $format, $renderer, $now, hosts: [$host], siteUrl: 'https://fest.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema), previewLinks: true);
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
[$status, , $body] = $req('POST', '/api/pages/about/preview-links', ['hours' => 72], 'writer');
check($status === 403 && ($body['need'] ?? null) === 'publish', 'a writer makes none: it shows the draft as publishing would');
[$status] = $req('GET', '/api/pages/about/preview-links', null, 'writer');
check($status === 403, 'nor lists them');
[$status] = $req('POST', '/api/pages/about/preview-links', ['hours' => 72]);
check($status === 401, 'nor anyone not signed in');
[$status, , $body] = $req('POST', '/api/pages/about/preview-links', ['hours' => 72], 'admin');
check($status === 200 && preg_match('#^preview/(' . PreviewLinks::TOKEN . ')/about/$#D', $body['path'] ?? '', $m) === 1, 'those who publish make one');
$saToken = $m[1];
[$status, $headers, $html] = $req('GET', '/preview/' . $saToken . '/about/');
check($status === 200 && str_contains((string) $html, 'まだ公開していない文') && $headers['Content-Security-Policy'] === Api::PREVIEW_HEADERS['Content-Security-Policy'] && !isset($headers['Set-Cookie']), 'opened by anyone not signed in, with its own sandbox, never the editor\'s policy');
[$status, $headers] = $req('GET', '/preview/' . $saToken);
check($status === 302 && $headers['Location'] === $saToken . '/', 'the token alone is sent to its folder');
[$status, $headers] = $req('GET', '/preview/' . $saToken . '/nothing/');
check($status === 404 && $headers['Content-Security-Policy'] === Api::PREVIEW_HEADERS['Content-Security-Policy'], 'not found under it, with its headers too');
[$status] = $req('GET', '/preview/short/about/');
check($status === 403, 'not a token: not a way in');
[$status] = $req('GET', '/preview/' . $saToken . '/about/?x=1');
check($status !== 200, 'with a query: not answered as the page');
[$status] = $req('POST', '/preview/' . $saToken . '/about/', []);
check($status === 403, 'nothing is sent to it');
[$status, , $body] = $req('GET', '/api/ping', null, 'admin');
check(($body['previewLinks'] ?? null) === true, 'ping says so to the editor');

removeTree($tmp);

foreach ($failures as $failure) {
    echo "FAIL: {$failure}\n";
}
echo "{$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
