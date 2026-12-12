<?php
// Raw HTML of admins (docs/design/rendering.md §7.23) on a site on its own (SiteAdmin::open, as the entry
// opens it): only where the operator allows it; an Html's content goes out as written only once an admin
// trusted it for the page, and only while it is that very content and ends closed; trusting is the
// admins', seeing which are trusted is all who write; taken back, the published page is written again at
// once; a header, a part or another page never takes a page's trust; a request to publish says how many
// go out as written; the command line's --rebuild keeps them where the operator allows it, and drops them
// where not (the setting off, the site on the editor's origin).
// Included by test-standalone.php, whose check(), removeTree(), TestDb, $site, $packages, $format, $host,
// $json, $pw, $cheap and $now it uses.

declare(strict_types=1);

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\Standalone;

// ------------------------------------------------- part 18d: raw HTML of admins (rendering.md §7.23)

$rhDir = $site . '-raw';
mkdir($rhDir . '/site', 0775, true);
$rhDb = TestDb::open('sqlite:' . $rhDir . '/wge.sqlite');
$rhAccounts = new Accounts($rhDb, $now, hashOptions: $cheap);
foreach (['admin', 'editor', 'writer'] as $role) {
    $rhAccounts->addUser($role, $role, $pw[$role]);
}
$rhOperator = static fn (string $key): string => '';
// The site opened as the entry opens it, raw HTML allowed ($raw) or not.
$rhOpen = static function (bool $raw) use ($packages, $rhDir, $rhDb, $format, $rhOperator, $host): array|string {
    $screen = SiteAdmin::readScreen($rhDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $rhDir, $rhDir . '/site', 'https://fest.example/', $rhDb, $format, SiteAdmin::merged($rhOperator, $screen), ['http://127.0.0.1:8770'], '', [$host], new Schedules($rhDb), new Cron($rhDb, $rhDir), new Backups($rhDb, $rhDir, $rhDir . '/site', settingsFile: SiteAdmin::FILE), rawHtml: $raw);
};
$rhJar = [];
$rh = static function (string $method, string $target, mixed $body = null, string $as = 'admin', bool $raw = true) use ($rhOpen, $rhAccounts, $rhDb, $packages, $rhDir, $rhOperator, $now, &$rhJar, $json, $host, $pw): array {
    $opened = $rhOpen($raw);
    if (is_string($opened)) {
        return [503, $opened];
    }
    $siteAdmin = new SiteAdmin($rhDir, $rhOperator, static fn (): array|string => $rhOpen($raw), $rhDb, $packages . '/source');
    $sa = new Standalone($rhAccounts, $opened['api'], $rhDb, $packages, $rhDir . '/site', ['http://127.0.0.1:8770'], null, $now, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], siteAdmin: $siteAdmin, plugins: $opened['plugins'], rules: $opened['rules']);
    if (!isset($rhJar[$as])) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $pw[$as]]), ['host' => $host] + $json);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $rhJar[$as] = $m[1] ?? '';
    }
    $h = ['host' => $host, 'cookie' => 'wge-session=' . $rhJar[$as]] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
    [$status, , $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
    return [$status, json_decode($out, true)];
};
$rhRead = static fn (string $file): string => (string) @file_get_contents($rhDir . '/site/' . $file);
$rhScript = '<script>window.wgeRaw = 1;</script>';
$rhFrame = '<iframe src="https://www.youtube-nocookie.com/embed/x" title="動画"></iframe>';
$rhOpenScript = '<script>/*';
$rhSource = static fn (string $script): string => "<Heading level=\"1\">お知らせ</Heading>\n<Html>{$script}</Html>\n<Html>{$rhFrame}</Html>\n<Html>{$rhOpenScript}</Html>\n";

check($rh('POST', '/api/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '合成の日記'], 'expectedHash' => null])[0] === 200, 'raw HTML: a site with a blog');
// Not allowed by the operator: nothing of it is there.
[, $ping] = $rh('GET', '/api/ping', null, 'admin', false);
check(!isset($ping['rawHtml']), 'raw HTML: off, the ping says nothing of it');
$rh('POST', '/api/pages/news/load', ['initialSource' => $rhSource($rhScript), 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
check($rh('GET', '/api/pages/news/raw-html', null, 'admin', false)[0] === 404 && $rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true], 'admin', false)[0] === 404, 'raw HTML: off, its ways are not there');
// Allowed: said by the ping, nothing trusted yet, every Html sanitized.
[, $ping] = $rh('GET', '/api/ping');
check(($ping['rawHtml'] ?? null) === true, 'raw HTML: on, the ping says so');
check($rh('POST', '/api/pages/news/publish', ['revision' => 0])[0] === 200 && !str_contains($rhRead('news.html'), 'wgeRaw') && !str_contains($rhRead('news.html'), '<iframe'), 'raw HTML: nothing trusted, every Html sanitized');
// Trusting: the admins' alone; what is in the saved draft, ending closed.
check($rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true], 'editor')[0] === 403 && $rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true], 'writer')[0] === 403, 'raw HTML: an editor and a writer trust nothing');
check($rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => 'yes'])[0] === 400 && $rh('POST', '/api/pages/news/raw-html', ['content' => '', 'trust' => true])[0] === 400, 'raw HTML: a request not of its form is refused');
[$status, $body] = $rh('POST', '/api/pages/news/raw-html', ['content' => '<script>other()</script>', 'trust' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'raw-html-not-in-draft', 'raw HTML: a content not in the saved draft is not trusted: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $rh('POST', '/api/pages/news/raw-html', ['content' => $rhOpenScript, 'trust' => true]);
check($status === 422 && ($body['reason'] ?? null) === 'raw-html-open' && ($body['problem'] ?? null) === 'raw-text' && is_string($body['message'] ?? null), 'raw HTML: one that does not end closed is not trusted, with why: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true]);
check($status === 200 && ($body['trusted'] ?? null) === [$rhScript], 'raw HTML: an admin trusts one: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(($rh('GET', '/api/pages/news/raw-html', null, 'writer')[1]['trusted'] ?? null) === [$rhScript], 'raw HTML: all who write see which are trusted');
check(($body['rewritten'] ?? null) === true && str_contains($rhRead('news.html'), $rhScript), 'raw HTML: the published version has it: the published page written again at once');
// Published by an editor: the trusted one as written, the others sanitized.
check($rh('POST', '/api/pages/news/publish', ['revision' => 0], 'editor')[0] === 200, 'raw HTML: published again by an editor');
$page = $rhRead('news.html');
check(str_contains($page, $rhScript) && !str_contains($page, '<iframe') && !str_contains($page, '<script>/*'), 'raw HTML: the trusted content as written, whoever publishes; the one not trusted and the one not closed sanitized: ' . $page);
// A writer's draft changes it: what is published stays as written (it is still there, trusted).
[$status] = $rh('POST', '/api/pages/news/draft', ['source' => $rhSource('<script>window.wgeRaw = 2;</script>'), 'baseRevision' => 0], 'writer');
check($status === 200 && ($rh('GET', '/api/pages/news/raw-html', null, 'writer')[1]['trusted'] ?? null) === [$rhScript], 'raw HTML: a writer changes the trusted content in the draft; the trust stays while the published version has it');
check($rh('POST', '/api/pages/news/request', ['revision' => 1, 'note' => ''], 'writer')[0] === 200, 'raw HTML: the writer asks for it to be published');
$reviews = array_column($rh('GET', '/api/reviews', null, 'editor')[1]['reviews'] ?? [], null, 'page');
check(!isset($reviews['news']['rawHtml']), 'raw HTML: the request says none go out as written (the content changed): ' . json_encode($reviews['news'] ?? null, JSON_UNESCAPED_UNICODE));
// Published: sanitized; the trust is let go (in neither the draft nor the published version now), so
// putting the old content back does not make it go out as written again (the advisor's review of D13).
$rh('POST', '/api/pages/news/publish', ['revision' => 1], 'editor');
check(!str_contains($rhRead('news.html'), 'wgeRaw') && ($rh('GET', '/api/pages/news/raw-html', null, 'writer')[1]['trusted'] ?? null) === [], 'raw HTML: a content changed and published is sanitized, and its trust let go');
$rh('POST', '/api/pages/news/draft', ['source' => $rhSource($rhScript), 'baseRevision' => 1], 'writer');
$rh('POST', '/api/pages/news/request', ['revision' => 2, 'note' => ''], 'writer');
$reviews = array_column($rh('GET', '/api/reviews', null, 'editor')[1]['reviews'] ?? [], null, 'page');
check(!isset($reviews['news']['rawHtml']), 'raw HTML: the old content put back by a writer: the request says none go out as written');
$rh('POST', '/api/pages/news/publish', ['revision' => 2], 'editor');
check(!str_contains($rhRead('news.html'), 'wgeRaw'), 'raw HTML: the old content put back by a writer is sanitized');
// Trusted again by an admin: the request says so, the published page written again at once.
[, $body] = $rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true]);
check(($body['rewritten'] ?? null) === true && str_contains($rhRead('news.html'), $rhScript), 'raw HTML: trusted again by an admin: as written at once');
$rh('POST', '/api/pages/news/draft', ['source' => $rhSource($rhScript) . "<Text>追記</Text>\n", 'baseRevision' => 2], 'writer');
$rh('POST', '/api/pages/news/request', ['revision' => 3, 'note' => ''], 'writer');
$reviews = array_column($rh('GET', '/api/reviews', null, 'editor')[1]['reviews'] ?? [], null, 'page');
check(($reviews['news']['rawHtml'] ?? null) === 1, 'raw HTML: the request says how many go out as written: ' . json_encode($reviews['news'] ?? null, JSON_UNESCAPED_UNICODE));
$rh('POST', '/api/pages/news/publish', ['revision' => 3], 'editor');
check(str_contains($rhRead('news.html'), $rhScript) && str_contains($rhRead('news.html'), '追記'), 'raw HTML: published with it, as written');
// A part of the site with the same content, put on the page: the part's Html is never as written, nor
// then the page's own of the same content (they cannot be told apart once the part is put in).
$rh('POST', '/api/pages/part-card/load', ['initialSource' => "<Stack>\n  <Html>{$rhScript}</Html>\n</Stack>\n", 'meta' => ['label' => 'カード', 'slots' => []]]);
check($rh('POST', '/api/pages/part-card/publish', ['revision' => 0])[0] === 200, 'raw HTML: a part of the site with the same content');
$rh('POST', '/api/pages/news/draft', ['source' => $rhSource($rhScript) . "<Text>追記</Text>\n<Part name=\"card\" />\n", 'baseRevision' => 3]);
$rh('POST', '/api/pages/news/publish', ['revision' => 4]);
check(!str_contains($rhRead('news.html'), 'wgeRaw') && str_contains($rhRead('news.html'), '追記'), 'raw HTML: with a part of the same content on the page, neither goes out as written: ' . $rhRead('news.html'));
$rh('POST', '/api/pages/news/draft', ['source' => $rhSource($rhScript) . "<Text>追記</Text>\n", 'baseRevision' => 4]);
$rh('POST', '/api/pages/news/publish', ['revision' => 5]);
check(substr_count($rhRead('news.html'), $rhScript) === 1, 'raw HTML: the part taken off, the page\'s own as written again');
// Never another page's, nor a header's, a part's or a layout's.
$rh('POST', '/api/pages/other/load', ['initialSource' => "<Html>{$rhScript}</Html>\n", 'meta' => ['title' => '別', 'path' => 'other.html']]);
$rh('POST', '/api/pages/other/publish', ['revision' => 0]);
check(!str_contains($rhRead('other.html'), 'wgeRaw'), 'raw HTML: the same content on another page is sanitized until trusted there');
$rh('POST', '/api/pages/part-header/load', ['initialSource' => "<Html>{$rhScript}</Html>\n"]);
check($rh('POST', '/api/pages/part-header/raw-html', ['content' => $rhScript, 'trust' => true])[0] === 404 && $rh('GET', '/api/pages/part-header/raw-html')[0] === 404, 'raw HTML: a header is never trusted');
$rh('POST', '/api/pages/part-header/publish', ['revision' => 0]);
$page = $rhRead('news.html');
check(substr_count($page, $rhScript) === 1 && str_contains($page, '<main'), 'raw HTML: the header with the same content is sanitized on the page that trusts it');
// A post of the blog.
$rh('POST', '/api/pages/20261212-aaaa/load', ['initialSource' => "<Html>{$rhScript}</Html>\n", 'meta' => ['title' => '記事', 'date' => '2026-12-12']]);
$rh('POST', '/api/pages/20261212-aaaa/raw-html', ['content' => $rhScript, 'trust' => true]);
$rh('POST', '/api/pages/20261212-aaaa/publish', ['revision' => 0]);
check(str_contains($rhRead('blog/20261212-aaaa/index.html'), $rhScript), 'raw HTML: a post\'s trusted content as written');
// Taken back: the published page written again at once.
[$status, $body] = $rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => false]);
check($status === 200 && ($body['trusted'] ?? null) === [] && ($body['rewritten'] ?? null) === true && !str_contains($rhRead('news.html'), 'wgeRaw'), 'raw HTML: taken back, the published page is written again at once: ' . json_encode($body));
check($rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => false], 'editor')[0] === 403, 'raw HTML: an editor takes nothing back');
// The command line: --rebuild keeps them where the operator allows it and the site is apart; drops them otherwise.
$rh('POST', '/api/pages/news/raw-html', ['content' => $rhScript, 'trust' => true]);
$rhRebuild = static function (array $env) use ($rhDir): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_SECOND_FACTOR' => 1, 'WGE_RAW_HTML' => 1, 'WGE_SAME_ORIGIN_SCRIPTS' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($rhDir), __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $rhDir] + $env + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out . $err];
};
[$code, $out] = $rhRebuild(['WGE_RAW_HTML' => '1', 'WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'https://fest.example/']);
check($code === 0 && str_contains($rhRead('news.html'), $rhScript) && str_contains($rhRead('blog/20261212-aaaa/index.html'), $rhScript), '--rebuild with raw HTML allowed and the site apart: as written: ' . $out);
[$code, $out] = $rhRebuild(['WGE_RAW_HTML' => '1', 'WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'http://127.0.0.1:8770/']);
check($code === 0 && !str_contains($rhRead('news.html'), 'wgeRaw'), '--rebuild with the site on the editor\'s origin: sanitized: ' . $out);
// The review of #277, low 2: sameOriginScripts lets the operator's plugins' files run there, never the
// contents trusted on the screen: on the editor's origin, sanitized still.
$rhRebuild(['WGE_RAW_HTML' => '1', 'WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'https://fest.example/']);
[$code, $out] = $rhRebuild(['WGE_RAW_HTML' => '1', 'WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'http://127.0.0.1:8770/', 'WGE_SAME_ORIGIN_SCRIPTS' => '1']);
check($code === 0 && !str_contains($rhRead('news.html'), 'wgeRaw'), '--rebuild with the site on the editor\'s origin and sameOriginScripts: sanitized still: ' . $out);
$rhRebuild(['WGE_RAW_HTML' => '1', 'WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'https://fest.example/']);
[$code, $out] = $rhRebuild(['WGE_ORIGIN' => 'http://127.0.0.1:8770', 'WGE_SITE_URL' => 'https://fest.example/']);
check($code === 0 && !str_contains($rhRead('news.html'), 'wgeRaw') && !str_contains($rhRead('blog/20261212-aaaa/index.html'), 'wgeRaw'), '--rebuild with the setting off: every Html sanitized: ' . $out);
// The review of #277, low 1: while the operator has it off, the trusts are still let go as the pages
// change. The admin changes the trusted content and publishes; a writer puts the old one back and asks;
// with it on again, an editor publishes: the old content is sanitized.
check($rh('POST', '/api/pages/news/draft', ['source' => $rhSource('<script>window.wgeNew = 1;</script>'), 'baseRevision' => 5], 'admin', false)[0] === 200
    && $rh('POST', '/api/pages/news/publish', ['revision' => 6], 'admin', false)[0] === 200, 'raw HTML off: the admin changes the trusted content and publishes');
$rh('POST', '/api/pages/news/draft', ['source' => $rhSource($rhScript), 'baseRevision' => 6], 'writer', false);
$rh('POST', '/api/pages/news/request', ['revision' => 7, 'note' => ''], 'writer', false);
$reviews = array_column($rh('GET', '/api/reviews', null, 'editor')[1]['reviews'] ?? [], null, 'page');
$rh('POST', '/api/pages/news/publish', ['revision' => 7], 'editor');
check(!isset($reviews['news']['rawHtml']) && !str_contains($rhRead('news.html'), 'wgeRaw') && ($rh('GET', '/api/pages/news/raw-html')[1]['trusted'] ?? null) === [],
    'raw HTML on again: the old content a writer put back while it was off is sanitized, its trust let go: ' . json_encode($reviews['news'] ?? null));
$rhDb = null;
removeTree($rhDir);
