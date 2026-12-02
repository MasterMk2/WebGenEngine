<?php
// Tests for publishing at a set time and cron (Schedules.php, Cron.php, Api's ways for them, the
// entries' --cron; docs/design/operations.md).
// Usage: php packages/server/test-operations.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schedules;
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
    foreach (is_dir($dir) && !is_link($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** Every file under $dir with its content, by path: two folders are the same when these are. */
function treeOf(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $out[substr((string) $file, strlen($dir) + 1)] = (string) file_get_contents((string) $file);
    }
    ksort($out);
    return $out;
}

/** The tables of a database, by name. */
function tablesOf(PDO $db): array
{
    return array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-operations-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$page = static fn (string $words): string => "<Section>\n  <Heading level=\"1\">{$words}</Heading>\n</Section>\n";
// 2026-12-02 12:00 in Tokyo.
$noon = gmmktime(3, 0, 0, 12, 2, 2026) * 1000;

// ------------------------------------------------- part 1: times in the site's zone

$tokyo = new Schedules(PageStore::openDatabase('sqlite::memory:'));
check($tokyo->timeZone() === 'Asia/Tokyo', 'the default zone is Asia/Tokyo');
check(Schedules::validTimeZone('Asia/Tokyo') && Schedules::validTimeZone('UTC') && !Schedules::validTimeZone('Mars/Base') && !Schedules::validTimeZone(''), 'zones are those PHP knows');
check($tokyo->parseLocal('2026-12-03T10:00') === gmmktime(1, 0, 0, 12, 3, 2026) * 1000, 'a local time in Tokyo is nine hours ahead of UTC');
check($tokyo->parseLocal('2026-12-03T10:00:30') === gmmktime(1, 0, 30, 12, 3, 2026) * 1000, 'seconds may follow');
foreach (['2026-02-30T10:00', '2026-12-03 10:00', '2026-12-03T24:00', '2026-12-03T10:60', '2026-12-03', '', '2026-12-03T10:00Z', "2026-12-03T10:00\n"] as $bad) {
    check($tokyo->parseLocal($bad) === null, 'not a local time: ' . json_encode($bad));
}
$york = new Schedules(PageStore::openDatabase('sqlite::memory:'), 'America/New_York');
check($york->parseLocal('2026-03-08T02:30') === null && $york->parseLocal('2026-03-08T03:30') !== null, 'an hour skipped when clocks go forward is not a time there');
check($tokyo->local(gmmktime(1, 0, 0, 12, 3, 2026) * 1000) === '2026-12-03T10:00' && $tokyo->localDate(gmmktime(15, 30, 0, 12, 3, 2026) * 1000) === '2026-12-04', 'times are shown in the site\'s zone, and its date');
check(Schedules::problemWith($noon, $noon) === 'past' && Schedules::problemWith($noon - 1, $noon) === 'past' && Schedules::problemWith($noon + 60_000, $noon) === null, 'now and before are the past');
check(Schedules::problemWith($noon + 6 * 366 * 86_400_000, $noon) === 'too-far', 'more than five years ahead is refused');
$threw = false;
try {
    new Schedules(PageStore::openDatabase('sqlite::memory:'), 'Tokyo');
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'a zone PHP does not know is refused');

// ------------------------------------------------- part 2: the command cron runs

$only = static fn (string ...$there): \Closure => static fn (string $p): bool => in_array($p, $there, true);
$c = Cron::command('', '/usr/local/bin', '8.3.36', '/var/www/cms/index.php', false, $only('/usr/local/bin/php'));
check($c['command'] === '/usr/local/bin/php /var/www/cms/index.php --cron' && $c['checked'] && !$c['versioned'], 'under Apache\'s module PHP_BINARY is empty: the command line\'s php in PHP_BINDIR, said to have no version in its name');
$c = Cron::command('', '/usr/bin', '8.3.36', '/srv/site/public_html/index.php', false, $only('/usr/bin/php', '/usr/bin/php8.3'));
check($c['php'] === '/usr/bin/php8.3' && $c['versioned'], 'the name with the version comes before the plain one (which may be an older PHP)');
$c = Cron::command('/usr/sbin/php-fpm8.3', '/usr/bin', '8.3.36', '/x/index.php', false, $only('/usr/bin/php8.3'));
check($c['php'] === '/usr/bin/php8.3', 'FPM\'s sbin/php-fpm8.3: bin/php8.3');
$c = Cron::command('/opt/alt/php83/usr/bin/lsphp', '/opt/alt/php83/usr/bin', '8.3.36', '/x/index.php', false, $only('/opt/alt/php83/usr/bin/php'));
check($c['php'] === '/opt/alt/php83/usr/bin/php' && $c['versioned'], 'LiteSpeed\'s lsphp: php beside it, in a folder named for the version');
$c = Cron::command('/usr/local/php/8.3/bin/php-cgi', '/usr/local/php/8.3/bin', '8.3.36', '/x/index.php', false, $only('/usr/local/php/8.3/bin/php'));
check($c['php'] === '/usr/local/php/8.3/bin/php' && $c['versioned'], 'FastCGI\'s php-cgi: php beside it');
$c = Cron::command('/usr/bin/php8.3', '/usr/bin', '8.3.36', '/x/index.php', false, $only('/usr/bin/php8.3'));
check($c['php'] === '/usr/bin/php8.3', 'the command line\'s own program as it is');
$c = Cron::command('', '/opt/php/bin', '8.4.1', '/srv/my site/index.php', true, $only());
check(!$c['checked'] && $c['php'] === '/opt/php/bin/php8.4' && $c['command'] === "/opt/php/bin/php8.4 '/srv/my site/index.php' --cron" && $c['env'], 'nothing found: a guess with the version, said not to be checked; a path with a space is quoted');

// ------------------------------------------------- part 3: scheduling through the API

$clock = $noon;
$now = static function () use (&$clock): int {
    return $clock;
};
$dataDir = $tmp . '/data';
mkdir($dataDir, 0775, true);
$siteDir = $tmp . '/site';
$db = PageStore::openDatabase('sqlite:' . $dataDir . '/wge.sqlite');
$cron = new Cron($db, $dataDir, $now);
$api = new Api($db, $siteDir, $format, $renderer, $now, schedules: new Schedules($db), cron: $cron);
$call = static function (Api $api, string $method, string $path, ?array $body = null) use ($json): array {
    return $api->handle($method, $path, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE), $json);
};

// Without the feature in use: the answers, the tables and the files are as before.
$before = tablesOf($db);
$call($api, 'GET', '/api/ping');
$call($api, 'POST', '/api/pages/top/load', ['initialSource' => $page('合成の喫茶')]);
$call($api, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$call($api, 'GET', '/api/pages');
check(tablesOf($db) === $before && !in_array('schedules', $before, true) && !in_array('cron_runs', $before, true), 'pinging, opening, publishing and listing make no new table');
$plain = new Api(PageStore::openDatabase('sqlite::memory:'), $tmp . '/plain', $format, $renderer, $now);
foreach ([['GET', '/api/schedules', null], ['GET', '/api/cron', null], ['POST', '/api/pages/top/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']], ['POST', '/api/pages/top/unschedule', []]] as [$method, $path, $body]) {
    [$status, $reply] = $call($plain, $method, $path, $body);
    check($status === 404 && $reply['reason'] === 'not-found', "without schedules given, {$method} {$path} is not here, as before ({$status})");
}
[$status, $reply] = $call($api, 'GET', '/api/schedules');
check($status === 200 && $reply['schedules'] === [] && $reply['timeZone'] === 'Asia/Tokyo' && $reply['now'] === '2026-12-02T12:00' && $reply['cron'] === 'never', 'no schedules: the zone, the time now there, and cron never ran');
check(tablesOf($db) === $before, 'listing the schedules makes no table either');

$call($api, 'POST', '/api/pages/news/load', ['initialSource' => $page('予告の版')]);
$call($api, 'POST', '/api/pages/news/draft', ['source' => $page('予約した版'), 'baseRevision' => 0]);
[$status, $reply] = $call($api, 'POST', '/api/pages/news/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
check($status === 409 && $reply['reason'] === 'stale' && $reply['draft']['revision'] === 1 && str_contains($reply['draft']['source'], '予約した版'), 'a revision not the draft\'s is stale, with the draft (as publish)');
[$status, $reply] = $call($api, 'POST', '/api/pages/news/schedule', ['revision' => 1, 'at' => '2026-12-02T12:00']);
check($status === 422 && $reply['reason'] === 'past' && $reply['now'] === '2026-12-02T12:00', 'now is the past, and the answer says the time now');
[$status, $reply] = $call($api, 'POST', '/api/pages/news/schedule', ['revision' => 1, 'at' => '2026-02-30T10:00']);
check($status === 422 && $reply['reason'] === 'invalid-time', 'a time that does not exist');
foreach ([['revision' => '1', 'at' => '2026-12-03T10:00'], ['revision' => 1], ['revision' => 1, 'at' => 20261203]] as $body) {
    [$status] = $call($api, 'POST', '/api/pages/news/schedule', $body);
    check($status === 400, 'a schedule without an integer revision and a local time: 400 ' . json_encode($body));
}
[$status, $reply] = $call($api, 'POST', '/api/pages/nopage/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
check($status === 404 && $reply['reason'] === 'not-loaded', 'a page never opened');
check(!in_array('schedules', tablesOf($db), true), 'refusals make no table');
[$status, $reply] = $call($api, 'POST', '/api/pages/news/schedule', ['revision' => 1, 'at' => '2026-12-03T10:00']);
$tenAm = gmmktime(1, 0, 0, 12, 3, 2026) * 1000;
check($status === 200 && $reply['scheduled'] === ['id' => 'news', 'at' => $tenAm, 'local' => '2026-12-03T10:00', 'revision' => 1, 'newer' => false, 'superseded' => false], 'scheduled: when, as local time too, and the revision: ' . json_encode($reply));
check(in_array('schedules', tablesOf($db), true), 'the first schedule makes its table');
$call($api, 'POST', '/api/pages/news/draft', ['source' => $page('予約のあとの下書き'), 'baseRevision' => 1]);
[, $reply] = $call($api, 'GET', '/api/schedules');
check(count($reply['schedules']) === 1 && $reply['schedules'][0]['newer'] === true, 'a draft saved after it is newer than the version scheduled');
check($api->publishDue(20) === [] && !is_file($siteDir . '/news/index.html'), 'before its time, nothing goes out');
// A ping does not publish it either while it is not due.
$call($api, 'GET', '/api/ping');
check(!is_file($siteDir . '/news/index.html'), 'nor does a ping');

// Its time: cron publishes the version scheduled, not the newer draft.
$clock = $tenAm + 60_000;
$report = $cron->run($api);
check(count($report['published'] ?? []) === 1 && $report['published'][0]['id'] === 'news' && $report['published'][0]['ok'] === true && is_int($report['published'][0]['version']), 'cron publishes it: ' . json_encode($report));
$html = (string) @file_get_contents($siteDir . '/news/index.html');
check(str_contains($html, '予約した版') && !str_contains($html, '予約のあとの下書き'), 'the version scheduled is what went out');
[, $state] = $call($api, 'POST', '/api/pages/news/load', ['initialSource' => '']);
check($state['draft']['revision'] === 2 && str_contains($state['draft']['source'], '予約のあとの下書き') && $state['published']['revision'] === 1 && $state['unpublishedChanges'] === true, 'the draft stays as it is, newer than what is published');
[, $versions] = $call($api, 'GET', '/api/pages/news/versions');
check($versions['versions'][0]['kind'] === 'publish' && $versions['versions'][0]['live'] && $versions['versions'][0]['at'] === $clock, 'it is a publish in the history, at the time it went out');
[, $reply] = $call($api, 'GET', '/api/schedules');
check($reply['schedules'] === [] && $reply['cron'] === 'ok', 'the schedule is gone, and cron is said to run');
check($cron->run($api)['published'] === [], 'the next run has nothing to publish');

// Cancelled before its time.
$call($api, 'POST', '/api/pages/news/schedule', ['revision' => 2, 'at' => '2026-12-04T09:00']);
[$status] = $call($api, 'POST', '/api/pages/news/unschedule', []);
[$again, $reply] = $call($api, 'POST', '/api/pages/news/unschedule', []);
check($status === 200 && $again === 409 && $reply['reason'] === 'not-scheduled', 'cancelled; a second cancel says there is none');
$clock = gmmktime(1, 0, 0, 12, 4, 2026) * 1000;
check($cron->run($api)['published'] === [] && !str_contains((string) file_get_contents($siteDir . '/news/index.html'), '予約のあとの下書き'), 'a cancelled schedule never goes out');

// Scheduled again: the same page has one schedule, the last one given.
$call($api, 'POST', '/api/pages/news/schedule', ['revision' => 2, 'at' => '2026-12-05T09:00']);
[, $reply] = $call($api, 'POST', '/api/pages/news/schedule', ['revision' => 2, 'at' => '2026-12-06T09:00']);
[, $listed] = $call($api, 'GET', '/api/schedules');
check(count($listed['schedules']) === 1 && $listed['schedules'][0]['local'] === '2026-12-06T09:00', 'scheduling again moves it');

// Published by hand after it was scheduled: its time puts nothing back.
$clock += 60_000;
$call($api, 'POST', '/api/pages/news/publish', ['revision' => 2]);
[, $listed] = $call($api, 'GET', '/api/schedules');
check($listed['schedules'][0]['superseded'] === true, 'a publish of its version after it was made leaves it nothing to do');
[, $before] = $call($api, 'GET', '/api/pages/news/versions');
$clock = gmmktime(0, 1, 0, 12, 6, 2026) * 1000;
$report = $cron->run($api);
[, $after] = $call($api, 'GET', '/api/pages/news/versions');
check(($report['published'][0]['reason'] ?? null) === 'superseded' && count($after['versions']) === count($before['versions']), 'at its time it is dropped, and no version is added');

// The same draft as the one live, scheduled again (a site's page moved, for one): it does go out.
$call($api, 'POST', '/api/pages/news/schedule', ['revision' => 2, 'at' => '2026-12-06T10:00']);
$clock = gmmktime(1, 1, 0, 12, 6, 2026) * 1000;
check(($cron->run($api)['published'][0]['ok'] ?? null) === true, 'a schedule made after the last publish is not superseded by it');

// A page deleted while it waited does not go out, and is not listed.
$call($api, 'POST', '/api/pages/old/load', ['initialSource' => $page('消すページ')]);
$call($api, 'POST', '/api/pages/old/schedule', ['revision' => 0, 'at' => '2026-12-07T09:00']);
$call($api, 'POST', '/api/pages/old/delete', []);
[, $listed] = $call($api, 'GET', '/api/schedules');
check($listed['schedules'] === [], 'a deleted page\'s schedule is not listed');
$clock = gmmktime(0, 1, 0, 12, 7, 2026) * 1000;
$report = $cron->run($api);
check(($report['published'][0] ?? null) === ['id' => 'old', 'ok' => false, 'reason' => 'deleted'] && !is_file($siteDir . '/old/index.html') && !Schedules::has($db, 'old'), 'at its time it is dropped, and nothing is written');

// Cancel and publish never both happen: the claim is inside the publish's write lock.
$call($api, 'POST', '/api/pages/race/load', ['initialSource' => $page('競争')]);
$call($api, 'POST', '/api/pages/race/schedule', ['revision' => 0, 'at' => '2026-12-07T10:00']);
$raced = (new PageStore($db, 'race', $now))->publishSource($page('競争'), 0, static fn (): bool => false);
check($raced === ['ok' => false, 'reason' => 'gone'] && $db->query("SELECT published FROM pages WHERE id = 'race'")->fetchColumn() === null, 'a schedule taken away first is not published');
$call($api, 'POST', '/api/pages/race/unschedule', []);

// While cron runs, a ping publishes nothing; once it has stopped (or never ran), a ping does.
$call($api, 'POST', '/api/pages/late/load', ['initialSource' => $page('遅れた予約')]);
$call($api, 'POST', '/api/pages/late/schedule', ['revision' => 0, 'at' => '2026-12-07T09:05']);
$clock = gmmktime(0, 6, 0, 12, 7, 2026) * 1000;
$call($api, 'GET', '/api/ping');
check(!is_file($siteDir . '/late/index.html'), 'cron ran five minutes ago: the ping leaves it to cron');
$clock += Cron::STALE_MS + 60_000;
[$status] = $call($api, 'GET', '/api/ping');
check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/late/index.html'), '遅れた予約'), 'cron stopped over fifteen minutes ago: the editor\'s ping publishes it');

// The lock: a run while another holds it does nothing.
$held = fopen($dataDir . '/cron.lock', 'c');
flock($held, LOCK_EX);
$rows = (int) $db->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn();
check($cron->run($api) === null && (int) $db->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn() === $rows, 'while the lock is held, a run does nothing and records nothing');
flock($held, LOCK_UN);
fclose($held);

// Cron's state, for the admins' screen.
$status = (new Cron($db, $dataDir, $now, ['command' => 'php x --cron']))->status();
check($status['state'] === 'stale' && $status['lastRun']['sapi'] === PHP_SAPI && $status['lastRun']['phpVersion'] === PHP_VERSION && is_int($status['firstRun']) && $status['command'] === ['command' => 'php x --cron'], 'the state, the PHP that ran it and the command: ' . json_encode($status['lastRun']));
check(Cron::stateOf(PageStore::openDatabase('sqlite::memory:'), $clock) === 'never', 'a database where cron never ran: never');
$clock += 60_000;
$cron->run($api);
check($cron->status()['state'] === 'ok', 'a run just now: ok');

// A site with nothing scheduled: cron leaves the site's folder as it is.
$quietData = $tmp . '/quiet-data';
mkdir($quietData);
$quietSite = $tmp . '/quiet-site';
$quietDb = PageStore::openDatabase('sqlite:' . $quietData . '/wge.sqlite');
$quiet = new Api($quietDb, $quietSite, $format, $renderer, $now, blog: new Blog('合成のお知らせ', $format, $renderer, 'https://blog.example/'), schedules: new Schedules($quietDb), cron: new Cron($quietDb, $quietData, $now));
$call($quiet, 'POST', '/api/pages/20261201-aaaa/load', ['initialSource' => $page('記事'), 'meta' => ['title' => '記事', 'date' => '2026-12-01']]);
$call($quiet, 'POST', '/api/pages/20261201-aaaa/publish', ['revision' => 0]);
$folder = treeOf($quietSite);
$mtimes = array_map(static fn (string $f): int => (int) filemtime($quietSite . '/' . $f), array_combine(array_keys($folder), array_keys($folder)));
$tables = tablesOf($quietDb);
(new Cron($quietDb, $quietData, $now))->run($quiet);
clearstatcache();
check(treeOf($quietSite) === $folder && array_map(static fn (string $f): int => (int) filemtime($quietSite . '/' . $f), array_combine(array_keys($folder), array_keys($folder))) === $mtimes, 'nothing scheduled: the site\'s folder is not touched by cron');
check(array_values(array_diff(tablesOf($quietDb), $tables)) === ['cron_runs'], 'cron adds only its record\'s table');

// ------------------------------------------------- part 4: what a schedule writes is what publishing writes

// The same pages in four forms, the last one published by hand or at its time: the folders are equal.
$forms = [
    'plain' => static fn (): array => [],
    'blog' => static fn (): array => ['blog' => new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/')],
    'site' => static fn (): array => ['site' => new Site('合成の祭', $schema)],
    'site and blog' => static fn (): array => ['site' => new Site('合成の祭', $schema), 'blog' => new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/blog/')],
];
foreach ($forms as $form => $parts) {
    $trees = [];
    foreach (['by hand', 'at its time'] as $way) {
        $clock = $noon;
        $dir = $tmp . '/same-' . md5($form . $way);
        $fdb = PageStore::openDatabase('sqlite::memory:');
        $fapi = new Api(...['db' => $fdb, 'siteDir' => $dir, 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/', 'schedules' => new Schedules($fdb)] + $parts());
        $isSite = $form === 'site' || $form === 'site and blog';
        $postMeta = static fn (string $title, string $date): ?array => $form === 'plain' ? null : ($form === 'site' ? ['title' => $title, 'path' => 'news/' . substr($date, 8) . '.html'] : ['title' => $title, 'date' => $date]);
        if ($isSite) {
            $call($fapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
            $call($fapi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
        }
        foreach ([['20261130-aaaa', '前の記事', '2026-11-30'], ['20261201-bbbb', '次の記事', '2026-12-01']] as [$id, $title, $date]) {
            $call($fapi, 'POST', "/api/pages/{$id}/load", ['initialSource' => $page($title)] + ($postMeta($title, $date) === null ? [] : ['meta' => $postMeta($title, $date)]));
            $clock += 60_000;
            if ($id === '20261130-aaaa') {
                $call($fapi, 'POST', "/api/pages/{$id}/publish", ['revision' => 0]);
            }
        }
        $call($fapi, 'POST', '/api/pages/20261201-bbbb/draft', ['source' => $page('次の記事・直した'), 'baseRevision' => 0]);
        $publishAt = $noon + 86_400_000;
        if ($way === 'by hand') {
            $clock = $publishAt;
            [$status] = $call($fapi, 'POST', '/api/pages/20261201-bbbb/publish', ['revision' => 1]);
        } else {
            [$status] = $call($fapi, 'POST', '/api/pages/20261201-bbbb/schedule', ['revision' => 1, 'at' => '2026-12-03T12:00']);
            $clock = $publishAt;
            $done = $fapi->publishDue(20);
            $status = ($done[0]['ok'] ?? false) ? 200 : 0;
        }
        check($status === 200, "{$form}, {$way}: published");
        $trees[$way] = treeOf($dir);
        removeTree($dir);
    }
    check($trees['by hand'] !== [] && $trees['by hand'] === $trees['at its time'], "{$form}: the folder after publishing at its time is the one publishing by hand writes (" . implode(', ', array_keys(array_diff_assoc($trees['by hand'], $trees['at its time']) + array_diff_assoc($trees['at its time'], $trees['by hand']))) . ')');
}

// A site's page over a file WGE did not write: refused when scheduled, and failed at its time if one
// appears meanwhile (kept, with why).
$clock = $noon;
$occupied = $tmp . '/occupied';
$odb = PageStore::openDatabase('sqlite::memory:');
$oapi = new Api($odb, $occupied, $format, $renderer, $now, site: new Site('合成の祭', $schema), schedules: new Schedules($odb));
mkdir($occupied . '/form', 0775, true);
file_put_contents($occupied . '/form/index.html', 'the operator\'s own');
$call($oapi, 'POST', '/api/pages/form/load', ['initialSource' => $page('フォーム'), 'meta' => ['title' => 'フォーム', 'path' => 'form/index.html']]);
[$status, $reply] = $call($oapi, 'POST', '/api/pages/form/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
check($status === 409 && $reply['reason'] === 'path-occupied' && $reply['path'] === 'form/index.html', 'a site\'s page over a file WGE did not write is refused when scheduled');
$call($oapi, 'POST', '/api/pages/info/load', ['initialSource' => $page('案内'), 'meta' => ['title' => '案内', 'path' => 'info.html']]);
$call($oapi, 'POST', '/api/pages/info/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
file_put_contents($occupied . '/info.html', 'put there meanwhile');
$clock = $tenAm + 60_000;
$done = $oapi->publishDue(20);
[, $listed] = $call($oapi, 'GET', '/api/schedules');
check(($done[0]['reason'] ?? null) === 'path-occupied' && file_get_contents($occupied . '/info.html') === 'put there meanwhile' && ($listed['schedules'][0]['failed'] ?? null) === 'path-occupied', 'a file put there meanwhile: not written over, the schedule kept with why');
check($oapi->publishDue(20) === [], 'a failed schedule is not tried again');
removeTree($occupied);

// ------------------------------------------------- part 5: the gate (Standalone::ROUTES)

$clock = $noon;
$sdb = PageStore::openDatabase('sqlite::memory:');
$accounts = new Accounts($sdb, $now, hashOptions: ['cost' => 4]);
foreach (['admin', 'editor', 'writer'] as $role) {
    $accounts->addUser($role, $role, "{$role}-password-1");
}
$sapi = new Api($sdb, $tmp . '/gate-site', $format, $renderer, $now, hosts: ['127.0.0.1:8770'], blog: new Blog('合成', $format, $renderer), schedules: new Schedules($sdb), cron: new Cron($sdb, $tmp . '/gate-data', $now, ['command' => 'php x --cron']));
$gate = new Standalone($accounts, $sapi, $sdb, $packages, $tmp . '/gate-site', ['http://127.0.0.1:8770'], null, $now);
$cookies = [];
foreach (['admin', 'editor', 'writer'] as $role) {
    [, $h] = $gate->handle('POST', '/api/login', json_encode(['name' => $role, 'password' => "{$role}-password-1"]), $json + ['host' => '127.0.0.1:8770']);
    preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'], $m);
    $cookies[$role] = $m[1];
}
$as = static function (string $role, string $method, string $target, ?array $body = null) use ($gate, $json, &$cookies): array {
    [$status, , $out] = $gate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $cookies[$role]]);
    return [$status, json_decode($out, true)];
};
$as('editor', 'POST', '/api/pages/20261201-cccc/load', ['initialSource' => $page('予約の記事'), 'meta' => ['title' => '予約の記事', 'date' => '2026-12-01']]);
$ways = [
    ['GET', '/api/schedules', null, ['writer' => true, 'editor' => true, 'admin' => true]],
    ['POST', '/api/pages/20261201-cccc/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00'], ['writer' => false, 'editor' => true, 'admin' => true]],
    ['POST', '/api/pages/20261201-cccc/unschedule', [], ['writer' => false, 'editor' => true, 'admin' => true]],
    ['GET', '/api/cron', null, ['writer' => false, 'editor' => false, 'admin' => true]],
];
foreach ($ways as [$method, $target, $body, $allowed]) {
    [$status, $reply] = $gate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ['host' => '127.0.0.1:8770']);
    check($status === 401, "{$method} {$target} before signing in: 401 ({$status})");
    foreach ($allowed as $role => $yes) {
        [$status, $reply] = $as($role, $method, $target, $body);
        $need = $target === '/api/cron' ? 'admin' : 'publish';
        check($yes ? $status !== 401 && $status !== 403 : $status === 403 && $reply['need'] === $need, "{$method} {$target} as {$role}: " . ($yes ? 'passes' : "403 needing {$need}") . " ({$status})");
    }
}
[$status, $reply] = $as('admin', 'GET', '/api/cron');
check($status === 200 && $reply['state'] === 'never' && $reply['command'] === ['command' => 'php x --cron'], 'an admin sees cron\'s state and the command');
// A page waiting for its time has its title and date as a published page's: changing them is publishing.
$as('editor', 'POST', '/api/pages/20261201-cccc/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
[$status, $reply] = $as('writer', 'POST', '/api/pages/20261201-cccc/meta', ['title' => '書き手の題名', 'date' => '2026-12-01']);
check($status === 403 && $reply['need'] === 'publish', 'a writer cannot change the title of a page waiting for its time');
[$status] = $as('editor', 'POST', '/api/pages/20261201-cccc/meta', ['title' => '編集者の題名', 'date' => '2026-12-01']);
check($status === 200, 'an editor can');
$as('editor', 'POST', '/api/pages/20261201-cccc/unschedule', []);
[$status] = $as('writer', 'POST', '/api/pages/20261201-cccc/meta', ['title' => '書き手の題名', 'date' => '2026-12-01']);
check($status === 200, 'once cancelled, a draft\'s title is the writer\'s again');

// ------------------------------------------------- part 6: the entries' --cron

$entryData = $tmp . '/entry-data';
$run = static function (string $entry, array $args, array $env = []) use ($entryData): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/' . $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $entryData] + $env + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $run('standalone-entry.php', ['--cron']);
$edb = PageStore::openDatabase('sqlite:' . $entryData . '/wge.sqlite');
check($code === 0 && $out === '' && $err === '' && (int) $edb->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn() === 1, "standalone-entry.php --cron runs quietly and records the run ({$code} {$out} {$err})");
$row = $edb->query('SELECT sapi, php_version FROM cron_runs')->fetch(PDO::FETCH_ASSOC);
check($row['sapi'] === 'cli' && $row['php_version'] === PHP_VERSION, 'the record says the command line\'s PHP ran it');
$held = fopen($entryData . '/cron.lock', 'c');
flock($held, LOCK_EX);
[$code, $out] = $run('standalone-entry.php', ['--cron']);
check($code === 0 && (int) $edb->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn() === 1, 'a second run while one holds the lock does nothing');
flock($held, LOCK_UN);
fclose($held);
[$code, , $err] = $run('standalone-entry.php', ['--cron'], ['WGE_TIME_ZONE' => 'Tokyo']);
check($code === 1 && str_contains($err, 'time zone'), 'a time zone PHP does not know is refused');
$keyFile = $tmp . '/svc-key';
file_put_contents($keyFile, bin2hex(random_bytes(32)));
[$code, , $err] = $run('trusted-front.php', ['--cron'], ['WGE_SVC_KEY_FILE' => $keyFile, 'WGE_SVC_CLIENT' => 'front']);
check($code === 0 && (int) $edb->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn() === 2, "trusted-front.php --cron runs with the same settings ({$code} {$err})");
[$code, , $err] = $run('trusted-front.php', ['--cron']);
check($code === 1 && str_contains($err, 'WGE_SVC_KEY_FILE'), 'and, as --rebuild, refuses without the key');
$edb = null;

$db = null;
$api = null;
$cron = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (operations): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
