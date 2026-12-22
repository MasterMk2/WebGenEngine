<?php
// The plugins' styles on a site on its own (docs/design/plugins.md §12): read and checked as the entry
// reads them (SiteAdmin::open), said with their right, written at the end of the site's and the blog's
// style.css when turned on and taken off to the byte when turned off, in the editor's preview (GET
// /api/pages), left out when the file goes wrong after (the pages still written), within the limit of
// all the plugins' styles, never read behind a front, and written by --rebuild after the file changed.
// Included by test-standalone.php, whose check(), removeTree(), TestDb, $site, $packages, $format, $host,
// $json, $pw, $cheap and $now it uses.

declare(strict_types=1);

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;

// ------------------------------------------------- part 18c: the plugins' styles (plugins.md §12)

$psDir = $site . '-styles';
mkdir($psDir . '/site', 0775, true);
mkdir($psDir . '/plugins/cafe', 0775, true);
$psDb = TestDb::open('sqlite:' . $psDir . '/wge.sqlite');
$psAccounts = new Accounts($psDb, $now, hashOptions: $cheap);
$psAccounts->addUser('admin', 'admin', $pw['admin']);
$psAccounts->addUser('editor', 'editor', $pw['editor']);
$psOperator = static fn (string $key): string => '';
$psOpen = static function () use ($packages, $psDir, $psDb, $format, $psOperator, $host): array|string {
    $screen = SiteAdmin::readScreen($psDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $psDir, $psDir . '/site', 'http://127.0.0.1:8771/', $psDb, $format, SiteAdmin::merged($psOperator, $screen), ['http://127.0.0.1:8770'], '', [$host], new Schedules($psDb), new Cron($psDb, $psDir), new Backups($psDb, $psDir, $psDir . '/site', settingsFile: SiteAdmin::FILE));
};
$psJar = [];
// One request, as the entry makes each: the site opened anew (its plugins read again).
$ps = static function (string $method, string $target, mixed $body = null, string $as = 'admin') use ($psOpen, $psAccounts, $psDb, $packages, $psDir, $psOperator, $now, &$psJar, $json, $host, $pw): array {
    $opened = $psOpen();
    if (is_string($opened)) {
        return [503, $opened];
    }
    $siteAdmin = new SiteAdmin($psDir, $psOperator, $psOpen, $psDb, $packages . '/source');
    $sa = new Standalone($psAccounts, $opened['api'], $psDb, $packages, $psDir . '/site', ['http://127.0.0.1:8770'], null, $now, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], siteAdmin: $siteAdmin, plugins: $opened['plugins'], rules: $opened['rules']);
    if (!isset($psJar[$as])) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $pw[$as]]), ['host' => $host] + $json);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $psJar[$as] = $m[1] ?? '';
    }
    $h = ['host' => $host, 'cookie' => 'wge-session=' . $psJar[$as]] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
    [$status, , $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
    return [$status, json_decode($out, true)];
};
$psRead = static fn (string $file): string => (string) @file_get_contents($psDir . '/site/' . $file);
$psRow = static fn (): array => array_column($ps('GET', '/api/plugins')[1]['plugins'] ?? [], null, 'id');

// A site with a blog, a page and a post published, and the plugin's folder: off, said with its right.
check($ps('POST', '/api/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '合成の日記'], 'expectedHash' => null])[0] === 200, 'styles: a site with a blog');
$ps('POST', '/api/pages/about/load', ['initialSource' => "<Heading level=\"1\">私たち</Heading>\n<Button href=\"/\">トップへ</Button>\n", 'meta' => ['title' => '私たち', 'path' => 'about.html']]);
check($ps('POST', '/api/pages/about/publish', ['revision' => 0])[0] === 200, 'styles: a page published');
$ps('POST', '/api/pages/20261212-aaaa/load', ['initialSource' => "<Text>合成の記事</Text>\n", 'meta' => ['title' => '合成の記事', 'date' => '2026-12-12']]);
check($ps('POST', '/api/pages/20261212-aaaa/publish', ['revision' => 0])[0] === 200, 'styles: a post published');
$psSiteCss = $psRead('style.css');
$psBlogCss = $psRead('blog/style.css');
$psAbout = $psRead('about.html');
check($psSiteCss !== '' && $psBlogCss !== '' && !str_contains($psSiteCss, '/* plugin '), 'styles: the site\'s and the blog\'s style.css, no plugin\'s in them');
$psCard = "/* the plugin's buttons */\n.wge-button {\n  border-radius: 999px;\n  background: #b5542b;\n}\n@media (max-width: 600px) { .wge-button { width: 100% } }\n";
file_put_contents($psDir . '/plugins/cafe/card.css', $psCard);
file_put_contents($psDir . '/plugins/cafe/plugin.json', json_encode(['version' => 1, 'id' => 'cafe', 'name' => '合成の喫茶の色', 'permissions' => ['styles'], 'styles' => [['file' => 'card.css']]], JSON_UNESCAPED_UNICODE));
[$psWritten] = Plugins::checkStyles($psCard);
$row = $psRow()['cafe'] ?? [];
check(($row['state'] ?? null) === 'off' && ($row['styles'] ?? null) === ['card.css'] && ($row['permissions'] ?? null) === [['id' => 'styles', 'label' => Words::say(Plugins::RIGHTS['styles'])]], 'styles: listed off, its stylesheet named, with the right in WGE\'s words: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
check(!isset($ps('GET', '/api/pages')[1]['pluginStyles']), 'styles: none in the preview while it is off');
check($ps('POST', '/api/plugins/cafe/enable', ['permissions' => ['styles']], 'editor')[0] === 403, 'styles: an editor turns none on');
check($ps('POST', '/api/plugins/cafe/enable', ['permissions' => []])[0] === 409, 'styles: not without its right');

// On: the end of both style.css, the checked CSS after a line naming it; the pages themselves as they were.
check($ps('POST', '/api/plugins/cafe/enable', ['permissions' => ['styles']])[0] === 200, 'styles: turned on');
$psEnd = "/* plugin cafe */\n{$psWritten}\n";
check($psRead('style.css') === substr($psSiteCss, 0, -1) . "\n" . $psEnd && $psRead('blog/style.css') === substr($psBlogCss, 0, -1) . "\n" . $psEnd, 'styles: on, the site\'s and the blog\'s style.css end with it as WGE wrote it again: ' . json_encode(substr($psRead('style.css'), -200)));
check($psRead('about.html') === $psAbout, 'styles: the pages themselves are as they were (no class, no link of its own)');
check(($ps('GET', '/api/pages')[1]['pluginStyles'] ?? null) === [['id' => 'cafe', 'css' => $psWritten]], 'styles: the preview has it as style.css does');
// The same by an admin reading in English (the site opened in English too, as the entry opens it): turned
// off and on, and a page published, what is written is the same to the byte (admin-english.md §30.2, §31).
// But when it was published, which the sitemap says to the second: the two are published one after the other.
$psWrittenAll = static function () use ($psDir): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($psDir . '/site', FilesystemIterator::SKIP_DOTS)) as $f) {
        $bytes = (string) file_get_contents($f->getPathname());
        $out[substr($f->getPathname(), strlen($psDir))] = hash('sha256', $f->getFilename() === 'sitemap.xml' ? (string) preg_replace('#<lastmod>[^<]*</lastmod>#', '<lastmod/>', $bytes) : $bytes);
    }
    ksort($out);
    return $out;
};
$ps('POST', '/api/pages/about/publish', ['revision' => 0]);
$psJapanese = $psWrittenAll();
$psWas = Words::speak(Words::in('en'));
try {
    $psSaid = [$ps('POST', '/api/plugins/cafe/disable', [])[0], $ps('POST', '/api/plugins/cafe/enable', ['permissions' => ['styles']])[0], $ps('POST', '/api/pages/about/publish', ['revision' => 0])[0]];
} finally {
    Words::speak($psWas);
}
check($psSaid === [200, 200, 200] && $psWrittenAll() === $psJapanese && count($psJapanese) > 3, 'styles: turned on and published in English, the site is the same to the byte: ' . json_encode([$psSaid, array_diff_assoc($psWrittenAll(), $psJapanese)]));
// Off: both style.css as they were, to the byte.
check($ps('POST', '/api/plugins/cafe/disable', [])[0] === 200, 'styles: turned off');
check($psRead('style.css') === $psSiteCss && $psRead('blog/style.css') === $psBlogCss, 'styles: off, both style.css as before, to the byte');
check(!isset($ps('GET', '/api/pages')[1]['pluginStyles']), 'styles: and none in the preview');

// On again, then the file goes wrong: the plugin is broken and its styles left out; publishing goes on.
$ps('POST', '/api/plugins/cafe/enable', ['permissions' => ['styles']]);
file_put_contents($psDir . '/plugins/cafe/card.css', $psCard . "\n.x { background: url(https://e.example/x.png) }\n");
$row = $psRow()['cafe'] ?? [];
check(($row['state'] ?? null) === 'broken' && ($row['problem']['key'] ?? null) === 'styles[0].file' && str_contains($row['problem']['message'] ?? '', 'card.css の 8 行目'), 'styles: a file gone wrong after it was turned on: broken, the file and line said: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
$ps('POST', '/api/pages/news/load', ['initialSource' => "<Heading level=\"1\">お知らせ</Heading>\n", 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
[$status, $body] = $ps('POST', '/api/pages/news/publish', ['revision' => 0]);
check($status === 200 && str_contains($psRead('news.html'), 'お知らせ') && $psRead('style.css') === $psSiteCss, 'styles: and the site is still published, its style.css without it: ' . json_encode([$status, $body, substr($psRead('style.css'), -200)], JSON_UNESCAPED_UNICODE));

// --rebuild (the command line, as after a new file is put there): style.css as the plugin is now.
$psCard2 = ".wge-heading { letter-spacing: .05em }\n";
file_put_contents($psDir . '/plugins/cafe/card.css', $psCard2);
$psRebuild = static function () use ($psDir): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_SECOND_FACTOR' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($psDir), __DIR__ . '/standalone-entry.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $psDir] + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $psRebuild();
[$psWritten2] = Plugins::checkStyles($psCard2);
check($code === 0 && str_ends_with($psRead('style.css'), "/* plugin cafe */\n{$psWritten2}\n") && str_ends_with($psRead('blog/style.css'), "/* plugin cafe */\n{$psWritten2}\n"), '--rebuild writes style.css with the plugin\'s styles as they are now: ' . json_encode([$code, $out, $err, substr($psRead('style.css'), -120)]));

// The limit of all the plugins' styles (§12.3): read in the order of their ids, the one past it is broken.
$psBig = substr(str_repeat('.wge-card > .wge-heading{color:#b5542b;margin:0 0 1rem 0;padding:.5rem 1rem;border-bottom:1px solid #ddd;letter-spacing:.02em}' . "\n", 480), 0);
foreach (['big-a', 'big-b', 'big-c', 'big-d', 'big-e'] as $id) {
    mkdir($psDir . '/plugins/' . $id, 0775, true);
    file_put_contents($psDir . '/plugins/' . $id . '/a.css', $psBig);
    file_put_contents($psDir . '/plugins/' . $id . '/plugin.json', json_encode(['version' => 1, 'id' => $id, 'name' => $id, 'permissions' => ['styles'], 'styles' => [['file' => 'a.css']]]));
}
$rows = $psRow();
check(strlen($psBig) < Plugins::MAX_STYLE_BYTES && ($rows['big-a']['state'] ?? null) === 'off' && ($rows['big-d']['state'] ?? null) === 'off' && ($rows['big-e']['state'] ?? null) === 'broken' && ($rows['big-e']['problem']['key'] ?? null) === 'styles', 'all the plugins\' styles past 256 KB: the one past it is broken, the others read: ' . json_encode(array_map(static fn (array $r): array => [$r['state'], $r['problem'] ?? null], $rows), JSON_UNESCAPED_UNICODE));
foreach (['big-a', 'big-b', 'big-c', 'big-d', 'big-e'] as $id) {
    removeTree($psDir . '/plugins/' . $id);
}

// Behind a front and under router.php (no style.css of plugins written there): one with styles is not read.
$psFront = Plugins::open(TestDb::open('sqlite::memory:'), $psDir . '/plugins', null);
$row = array_column($psFront->resolve()['list'], null, 'id')['cafe'] ?? [];
check(($row['state'] ?? null) === 'broken' && ($row['problem']['key'] ?? null) === 'styles' && $psFront->styles() === [], 'behind a front, a plugin with styles is not read: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
$psFront = null;
$psDb = null;
removeTree($psDir);
