<?php
// Tests for publishing at a set time, cron and the backups (Schedules.php, Cron.php, Backups.php,
// Api's ways for them, the entries' --cron; docs/design/operations.md).
// Usage: php packages/server/test-operations.php (WGE_TEST_MYSQL: its data in MySQL, the entry's too; test-db-open.php)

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
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Outbox.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Limits;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Rewrites;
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

$tokyo = new Schedules(TestDb::open('sqlite::memory:'));
check($tokyo->timeZone() === 'Asia/Tokyo', 'the default zone is Asia/Tokyo');
check(Schedules::validTimeZone('Asia/Tokyo') && Schedules::validTimeZone('UTC') && !Schedules::validTimeZone('Mars/Base') && !Schedules::validTimeZone(''), 'zones are those PHP knows');
check($tokyo->parseLocal('2026-12-03T10:00') === gmmktime(1, 0, 0, 12, 3, 2026) * 1000, 'a local time in Tokyo is nine hours ahead of UTC');
check($tokyo->parseLocal('2026-12-03T10:00:30') === gmmktime(1, 0, 30, 12, 3, 2026) * 1000, 'seconds may follow');
foreach (['2026-02-30T10:00', '2026-12-03 10:00', '2026-12-03T24:00', '2026-12-03T10:60', '2026-12-03', '', '2026-12-03T10:00Z', "2026-12-03T10:00\n"] as $bad) {
    check($tokyo->parseLocal($bad) === null, 'not a local time: ' . json_encode($bad));
}
$york = new Schedules(TestDb::open('sqlite::memory:'), 'America/New_York');
check($york->parseLocal('2026-03-08T02:30') === null && $york->parseLocal('2026-03-08T03:30') !== null, 'an hour skipped when clocks go forward is not a time there');
check($tokyo->local(gmmktime(1, 0, 0, 12, 3, 2026) * 1000) === '2026-12-03T10:00' && $tokyo->localDate(gmmktime(15, 30, 0, 12, 3, 2026) * 1000) === '2026-12-04', 'times are shown in the site\'s zone, and its date');
check(Schedules::problemWith($noon, $noon) === 'past' && Schedules::problemWith($noon - 1, $noon) === 'past' && Schedules::problemWith($noon + 60_000, $noon) === null, 'now and before are the past');
check(Schedules::problemWith($noon + 6 * 366 * 86_400_000, $noon) === 'too-far', 'more than five years ahead is refused');
$threw = false;
try {
    new Schedules(TestDb::open('sqlite::memory:'), 'Tokyo');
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
$db = TestDb::open('sqlite:' . $dataDir . '/wge.sqlite');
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
$plain = new Api(TestDb::open('sqlite::memory:'), $tmp . '/plain', $format, $renderer, $now);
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
check(Cron::stateOf(TestDb::open('sqlite::memory:'), $clock) === 'never', 'a database where cron never ran: never');
$clock += 60_000;
$cron->run($api);
check($cron->status()['state'] === 'ok', 'a run just now: ok');

// A site with nothing scheduled: cron leaves the site's folder as it is.
$quietData = $tmp . '/quiet-data';
mkdir($quietData);
$quietSite = $tmp . '/quiet-site';
$quietDb = TestDb::open('sqlite:' . $quietData . '/wge.sqlite');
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
        $fdb = TestDb::open('sqlite::memory:');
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

// Two more: a translation (its version's mark and its pair's pages, i18n.md §2) and a thing of a
// data type (every page with a list again, data.md §3), published by hand or at its time.
$twice = static function (string $name, array $parts, \Closure $setup, string $id, int $revision) use ($call, $format, $renderer, $now, &$clock, $noon, $tmp): array {
    $out = [];
    foreach (['by hand', 'at its time'] as $way) {
        $clock = $noon;
        $dir = $tmp . '/twice-' . md5($name . $way);
        $tdb = TestDb::open('sqlite::memory:');
        $tapi = new Api(...['db' => $tdb, 'siteDir' => $dir, 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/', 'schedules' => new Schedules($tdb)] + $parts);
        $setup($tapi);
        if ($way === 'by hand') {
            $clock = $noon + 86_400_000;
            [$status] = $call($tapi, 'POST', "/api/pages/{$id}/publish", ['revision' => $revision]);
        } else {
            [$status] = $call($tapi, 'POST', "/api/pages/{$id}/schedule", ['revision' => $revision, 'at' => '2026-12-03T12:00']);
            $clock = $noon + 86_400_000;
            $status = ($tapi->publishDue(20)[0]['ok'] ?? false) ? 200 : $status;
        }
        $out[$way] = [$status, treeOf($dir), $tdb->query("SELECT name FROM sqlite_master WHERE name = 'page_lang'")->fetchColumn() !== false ? $tdb->query('SELECT id, based_on FROM page_lang ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) : []];
        removeTree($dir);
    }
    return $out;
};
$langPage = "<Section>\n  <Heading level=\"1\">合成の出展</Heading>\n  <LangSwitch />\n</Section>\n";
$pair = $twice('langs', ['site' => new Site('合成の祭', $schema, ['ja', 'en'])], static function (Api $a) use ($call, $langPage, &$clock): void {
    $call($a, 'POST', '/api/pages/top/load', ['initialSource' => $langPage, 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $call($a, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    $call($a, 'POST', '/api/pages/exh/load', ['initialSource' => $langPage, 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']]);
    $call($a, 'POST', '/api/pages/exh/publish', ['revision' => 0]);
    $clock += 60_000;
    $call($a, 'POST', '/api/pages/en-exh/load', ['initialSource' => $langPage, 'meta' => ['title' => 'Exhibitors', 'path' => 'en/exhibitors.html', 'lang' => 'en', 'of' => 'exh']]);
}, 'en-exh', 0);
check($pair['by hand'][0] === 200 && $pair['at its time'][0] === 200 && $pair['by hand'][1] !== [] && $pair['by hand'][1] === $pair['at its time'][1] && $pair['by hand'][2] === $pair['at its time'][2] && $pair['by hand'][2] !== [], 'a translation published at its time: the same files, and the same version of its original marked as followed: ' . json_encode($pair['at its time'][2]));
$events = Data::fromDeclaration(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]]]]);
$thing = $twice('data', ['site' => new Site('合成の祭', $schema), 'data' => $events], static function (Api $a) use ($call): void {
    $call($a, 'POST', '/api/pages/list/load', ['initialSource' => "<Section>\n  <Collection type=\"event\" />\n</Section>\n", 'meta' => ['title' => '企画', 'path' => 'list.html']]);
    $call($a, 'POST', '/api/pages/list/publish', ['revision' => 0]);
    $call($a, 'POST', '/api/pages/data-event-a/load', ['initialSource' => '{"v": 1, "fields": {"name": "合成の企画"}}', 'create' => true]);
    // Without its required field, a thing is refused when scheduled (as when published).
    $call($a, 'POST', '/api/pages/data-event-b/load', ['initialSource' => '{"v": 1, "fields": {}}', 'create' => true]);
    [$status, $reply] = $call($a, 'POST', '/api/pages/data-event-b/schedule', ['revision' => 0, 'at' => '2026-12-03T12:00']);
    check($status === 409 && $reply['reason'] === 'incomplete' && $reply['field'] === 'name', 'a thing without its required field is refused when scheduled');
}, 'data-event-a', 0);
check($thing['by hand'][0] === 200 && $thing['at its time'][0] === 200 && str_contains($thing['at its time'][1]['list.html'] ?? '', '合成の企画') && $thing['by hand'][1] === $thing['at its time'][1], 'a thing of a data type published at its time: the pages listing it are the ones publishing writes');

// A thing scheduled from its own form (operations.md §2.3), the ways a page goes: cron publishes the
// version scheduled and writes the page with its type's list again; while cron has stopped, the
// editor's ping does.
$clock = $noon;
$thingData = $tmp . '/thing-data';
mkdir($thingData, 0775, true);
$thingSite = $tmp . '/thing-site';
$thdb = TestDb::open('sqlite:' . $thingData . '/wge.sqlite');
$thcron = new Cron($thdb, $thingData, $now);
$thapi = new Api($thdb, $thingSite, $format, $renderer, $now, siteUrl: 'https://site.example/', site: new Site('合成の祭', $schema), data: $events, schedules: new Schedules($thdb), cron: $thcron);
$listOf = static fn (): string => (string) @file_get_contents($thingSite . '/list.html');
$call($thapi, 'POST', '/api/pages/list/load', ['initialSource' => "<Section>\n  <Collection type=\"event\" />\n</Section>\n", 'meta' => ['title' => '企画', 'path' => 'list.html']]);
$call($thapi, 'POST', '/api/pages/list/publish', ['revision' => 0]);
$call($thapi, 'POST', '/api/pages/data-event-a/load', ['initialSource' => '{"v": 1, "fields": {"name": "予約した企画"}}', 'create' => true]);
[$status] = $call($thapi, 'POST', '/api/pages/data-event-a/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
$call($thapi, 'POST', '/api/pages/data-event-a/draft', ['source' => '{"v": 1, "fields": {"name": "予約のあとの企画"}}', 'baseRevision' => 0]);
[, $listed] = $call($thapi, 'GET', '/api/schedules');
check($status === 200 && ($listed['schedules'][0]['id'] ?? null) === 'data-event-a' && ($listed['schedules'][0]['local'] ?? null) === '2026-12-03T10:00' && ($listed['schedules'][0]['newer'] ?? null) === true, 'a thing is scheduled as a page is, in the site\'s time; a draft saved after it is newer: ' . json_encode($listed['schedules'] ?? null));
check(($thcron->run($thapi)['published'] ?? null) === [] && !str_contains($listOf(), '予約した企画'), 'before its time, cron leaves the list without it');
$clock = $tenAm + 60_000;
$report = $thcron->run($thapi);
check(($report['published'][0]['id'] ?? null) === 'data-event-a' && ($report['published'][0]['ok'] ?? null) === true && str_contains($listOf(), '予約した企画') && !str_contains($listOf(), '予約のあとの企画'), 'at its time cron publishes the version scheduled, and the page with its type\'s list is written again: ' . json_encode($report['published'] ?? null));
[, $state] = $call($thapi, 'POST', '/api/pages/data-event-a/load', ['initialSource' => '{"v": 1, "fields": {}}']);
check(($state['draft']['revision'] ?? null) === 1 && str_contains($state['draft']['source'] ?? '', '予約のあとの企画') && ($state['published']['revision'] ?? null) === 0 && ($state['unpublishedChanges'] ?? null) === true, 'the thing\'s newer draft stays a draft: ' . json_encode([$state['reason'] ?? null, $state['draft']['revision'] ?? null, $state['published'] ?? null], JSON_UNESCAPED_UNICODE));
$call($thapi, 'POST', '/api/pages/data-event-c/load', ['initialSource' => '{"v": 1, "fields": {"name": "遅れた企画"}}', 'create' => true]);
$call($thapi, 'POST', '/api/pages/data-event-c/schedule', ['revision' => 0, 'at' => '2026-12-03T10:05']);
$clock = $tenAm + 6 * 60_000;
$call($thapi, 'GET', '/api/ping');
check(!str_contains($listOf(), '遅れた企画'), 'cron ran five minutes ago: the ping leaves the thing to cron');
$clock += Cron::STALE_MS + 60_000;
[$status] = $call($thapi, 'GET', '/api/ping');
[, $listed] = $call($thapi, 'GET', '/api/schedules');
check($status === 200 && str_contains($listOf(), '遅れた企画') && str_contains($listOf(), '予約した企画') && ($listed['schedules'] ?? null) === [], 'cron stopped over fifteen minutes ago: the editor\'s ping publishes the thing, and its list is written again');

// A site's page over a file WGE did not write: refused when scheduled, and failed at its time if one
// appears meanwhile (kept, with why).
$clock = $noon;
$occupied = $tmp . '/occupied';
$odb = TestDb::open('sqlite::memory:');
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
$sdb = TestDb::open('sqlite::memory:');
$accounts = new Accounts($sdb, $now, hashOptions: ['cost' => 4]);
foreach (['admin', 'editor', 'writer'] as $role) {
    $accounts->addUser($role, $role, "{$role}-password-1");
}
$sapi = new Api($sdb, $tmp . '/gate-site', $format, $renderer, $now, hosts: ['127.0.0.1:8770'], blog: new Blog('合成', $format, $renderer), schedules: new Schedules($sdb), cron: new Cron($sdb, $tmp . '/gate-data', $now, ['command' => 'php x --cron']), backups: new Backups($sdb, $tmp . '/gate-data', $tmp . '/gate-site', now: $now));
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
    ['GET', '/api/backups', null, ['writer' => false, 'editor' => false, 'admin' => true]],
    ['POST', '/api/backups', [], ['writer' => false, 'editor' => false, 'admin' => true]],
    ['POST', '/api/backups/20261201-000000-auto/restore', [], ['writer' => false, 'editor' => false, 'admin' => true]],
];
foreach ($ways as [$method, $target, $body, $allowed]) {
    [$status, $reply] = $gate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ['host' => '127.0.0.1:8770']);
    check($status === 401, "{$method} {$target} before signing in: 401 ({$status})");
    foreach ($allowed as $role => $yes) {
        [$status, $reply] = $as($role, $method, $target, $body);
        $need = str_starts_with($target, '/api/cron') || str_starts_with($target, '/api/backups') ? 'admin' : 'publish';
        check($yes ? $status !== 401 && $status !== 403 : $status === 403 && $reply['need'] === $need, "{$method} {$target} as {$role}: " . ($yes ? 'passes' : "403 needing {$need}") . " ({$status})");
    }
}
// The table writes out a backup's id (Backups.php is not loaded where it is read): the two agree.
foreach (['20261202-030000-auto', '20261202-030000-manual-2', '20261202-030000-restore-9', '20261211-030000-update'] as $id) {
    check(preg_match('/^' . Backups::ID . '$/D', $id) === 1 && Standalone::routeOf('POST', "/api/backups/{$id}/restore") !== null, "a backup's id {$id} is one, in Backups and in the table");
}
foreach (['20261202-030000-other', '20261202-030000-auto-1', '2026120-030000-auto'] as $id) {
    check(preg_match('/^' . Backups::ID . '$/D', $id) !== 1 && Standalone::routeOf('POST', "/api/backups/{$id}/restore") === null, "{$id} is no backup's id, in Backups nor in the table");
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

// A thing of a data type at the gate (its form's 「日時を指定して公開」, operations.md §2.3): scheduling
// and cancelling are the editors' (publish), as a page's; a writer sees its time and goes on writing
// its draft, which does not change what was scheduled.
$tgdb = TestDb::open('sqlite::memory:');
$tgaccounts = new Accounts($tgdb, $now, hashOptions: ['cost' => 4]);
foreach (['editor', 'writer'] as $role) {
    $tgaccounts->addUser($role, $role, "{$role}-password-1");
}
$tgapi = new Api($tgdb, $tmp . '/gate-things', $format, $renderer, $now, hosts: ['127.0.0.1:8770'], site: new Site('合成の祭', $schema), data: $events, schedules: new Schedules($tgdb));
$tggate = new Standalone($tgaccounts, $tgapi, $tgdb, $packages, $tmp . '/gate-things', ['http://127.0.0.1:8770'], null, $now);
$tgcookies = [];
foreach (['editor', 'writer'] as $role) {
    [, $h] = $tggate->handle('POST', '/api/login', json_encode(['name' => $role, 'password' => "{$role}-password-1"]), $json + ['host' => '127.0.0.1:8770']);
    preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'], $m);
    $tgcookies[$role] = $m[1];
}
$tgas = static function (string $role, string $method, string $target, ?array $body = null) use ($tggate, $json, &$tgcookies): array {
    [$status, , $out] = $tggate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $tgcookies[$role]]);
    return [$status, json_decode($out, true)];
};
$tgas('editor', 'POST', '/api/pages/data-event-w/load', ['initialSource' => '{"v": 1, "fields": {"name": "書き手の企画"}}', 'create' => true]);
[$wStatus, $wReply] = $tgas('writer', 'POST', '/api/pages/data-event-w/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
[$eStatus] = $tgas('editor', 'POST', '/api/pages/data-event-w/schedule', ['revision' => 0, 'at' => '2026-12-03T10:00']);
check($wStatus === 403 && ($wReply['need'] ?? null) === 'publish' && $eStatus === 200, 'a thing is scheduled by an editor, not by a writer (403 needing publish)');
[$status, $listed] = $tgas('writer', 'GET', '/api/schedules');
[$saved] = $tgas('writer', 'POST', '/api/pages/data-event-w/draft', ['source' => '{"v": 1, "fields": {"name": "書き手の企画・続き"}}', 'baseRevision' => 0]);
[, $after] = $tgas('writer', 'GET', '/api/schedules');
check($status === 200 && ($listed['schedules'][0]['id'] ?? null) === 'data-event-w' && $saved === 200 && ($after['schedules'][0]['revision'] ?? null) === 0 && ($after['schedules'][0]['newer'] ?? null) === true, 'a writer sees its time, and may go on with its draft: the version scheduled stays');
[$wStatus, $wReply] = $tgas('writer', 'POST', '/api/pages/data-event-w/unschedule', []);
[$eStatus] = $tgas('editor', 'POST', '/api/pages/data-event-w/unschedule', []);
check($wStatus === 403 && ($wReply['need'] ?? null) === 'publish' && $eStatus === 200, 'and cancelled by an editor, not by a writer');

// ------------------------------------------------- part 6: the entries' --cron

$entryData = $tmp . '/entry-data';
$run = static function (string $entry, array $args, array $env = []) use ($entryData): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($env['WGE_DATA'] ?? $entryData), __DIR__ . '/' . $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['WGE_DATA' => $entryData] + $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $run('standalone-entry.php', ['--cron']);
$edb = TestDb::open('sqlite:' . $entryData . '/wge.sqlite');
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
// (The front keeps its data in SQLite: editions are out of MySQL's scope, mysql.md §3.5.)
if (TestDb::sqliteOnly('trusted-front.php, whose data is SQLite\'s (mysql.md §3.5)')) {
    $keyFile = $tmp . '/svc-key';
    file_put_contents($keyFile, bin2hex(random_bytes(32)));
    [$code, , $err] = $run('trusted-front.php', ['--cron'], ['WGE_SVC_KEY_FILE' => $keyFile, 'WGE_SVC_CLIENT' => 'front']);
    check($code === 0 && (int) $edb->query('SELECT COUNT(*) FROM cron_runs')->fetchColumn() === 2, "trusted-front.php --cron runs with the same settings ({$code} {$err})");
    [$code, , $err] = $run('trusted-front.php', ['--cron']);
    check($code === 1 && str_contains($err, 'WGE_SVC_KEY_FILE'), 'and, as --rebuild, refuses without the key');
}
// On MySQL too: the day's backup there is the tables' rows (mysql.md §4.2).
$taken = array_values(array_filter(scandir($entryData . '/backups') ?: [], static fn (string $n): bool => preg_match('/^' . Backups::ID . '$/D', $n) === 1));
check(count($taken) === 1 && str_ends_with($taken[0], '-auto'), 'the first run took the day\'s backup, the next ones the same day did not: ' . json_encode($taken));
check(TestDb::onMysql() === is_file($entryData . '/backups/' . ($taken[0] ?? '-') . '/tables/pages.jsonl'), 'as SQLite\'s file on SQLite, as the rows on MySQL');
[$code] = $run('standalone-entry.php', ['--cron'], ['WGE_BACKUPS' => '0', 'WGE_DATA' => $entryData . '-off']);
check($code === 0 && !is_dir($entryData . '-off/backups'), 'WGE_BACKUPS=0: cron takes none');
$edb = null;

// A thing of a data type scheduled from its own form (operations.md §2.3), published by the entry
// cron runs: its site has the data types of types.json, and the page with the type's list is written
// again with it. Scheduled an hour ahead of a clock two hours back, so that it is due an hour ago
// by the entry's own clock.
$thingEntry = $tmp . '/thing-entry';
mkdir($thingEntry, 0775, true);
file_put_contents($thingEntry . '/types.json', json_encode(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]]]], JSON_UNESCAPED_UNICODE));
$tedb = TestDb::open('sqlite:' . $thingEntry . '/wge.sqlite');
$early = static fn (): int => (int) floor(microtime(true) * 1000) - 2 * 3_600_000;
$teapi = new Api($tedb, $thingEntry . '/site', $format, $renderer, $early, site: new Site('合成の祭', $schema), data: $events, schedules: new Schedules($tedb));
$call($teapi, 'POST', '/api/pages/list/load', ['initialSource' => "<Section>\n  <Collection type=\"event\" />\n</Section>\n", 'meta' => ['title' => '企画', 'path' => 'list.html']]);
$call($teapi, 'POST', '/api/pages/list/publish', ['revision' => 0]);
$call($teapi, 'POST', '/api/pages/data-event-a/load', ['initialSource' => '{"v": 1, "fields": {"name": "入口で出る企画"}}', 'create' => true]);
$due = (new DateTimeImmutable('-1 hour'))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i');
[$status] = $call($teapi, 'POST', '/api/pages/data-event-a/schedule', ['revision' => 0, 'at' => $due]);
$entryList = static fn (): string => (string) @file_get_contents($thingEntry . '/site/list.html');
check($status === 200 && !str_contains($entryList(), '入口で出る企画'), "a thing is scheduled at {$due}, not listed yet ({$status})");
[$code, $out, $err] = $run('standalone-entry.php', ['--cron'], ['WGE_DATA' => $thingEntry, 'WGE_SITE_NAME' => '合成の祭']);
[, $state] = $call($teapi, 'POST', '/api/pages/data-event-a/load', ['initialSource' => '{"v": 1, "fields": {}}']);
check($code === 0 && $err === '' && str_contains($entryList(), '入口で出る企画') && ($state['published']['revision'] ?? null) === 0 && (int) $tedb->query('SELECT COUNT(*) FROM schedules')->fetchColumn() === 0, "standalone-entry.php --cron publishes the thing due, and writes the page with its type's list again ({$code} {$out} {$err})");
$tedb = null;

// ------------------------------------------------- part 7: which tables a backup holds and a restore puts back

$made = [];
foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
    if (!str_starts_with(basename($file), 'test')) {
        preg_match_all('/CREATE TABLE IF NOT EXISTS ([a-z_]+)/', (string) file_get_contents($file), $m);
        $made = array_merge($made, $m[1]);
    }
}
$made = array_values(array_unique($made));
$unsorted = array_diff($made, Backups::RESTORED, Backups::KEPT);
check(count($made) >= 12 && $unsorted === [], 'every table WebGenEngine makes is put back or kept by a restore: not said ' . json_encode(array_values($unsorted)));
check(array_intersect(Backups::RESTORED, Backups::KEPT) === [] && array_diff(Backups::NOT_COPIED, Backups::KEPT) === [], 'no table is both; those not copied are kept');
check(array_diff(['users', 'sessions', 'login_attempts', 'second_factors', 'recovery_codes', 'operator_files', 'session_info'], Backups::KEPT) === [], 'the people and how they sign in are kept, the 2-step sign-in\'s tables (merged later) too');
check(in_array('session_info', Backups::NOT_COPIED, true), 'the sessions\' own information is not copied, as the sessions are not');
check(in_array('form_messages', Backups::NOT_COPIED, true), 'the messages from the site\'s forms are not copied: personal data deleted on purpose stays deleted (forms.md §6)');
check(in_array('schedules', Backups::RESTORED, true) && in_array('site_files', Backups::KEPT, true), 'schedules go back with their pages; the ledger follows the files on the disk');

// From here on, backups taken and put back: copies of SQLite's file, or on MySQL each table's rows
// (mysql.md §4.2); where a check reads the backup itself, it reads the form there is.

// ------------------------------------------------- part 8: what a backup holds

$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$gif = (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
$mk = static function (string $name, array $parts, int $budgetMs = 20_000) use ($tmp, $format, $renderer, $now): array {
    $data = "{$tmp}/{$name}-data";
    $site = "{$tmp}/{$name}-site";
    mkdir($data, 0775, true);
    $db = TestDb::open('sqlite:' . $data . '/wge.sqlite');
    $db->exec('PRAGMA busy_timeout = 10000');
    $backups = new Backups($db, $data, $site, now: $now, budgetMs: $budgetMs, deny: Htaccess::denyAll());
    $api = new Api(...['db' => $db, 'siteDir' => $site, 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/', 'schedules' => new Schedules($db), 'backups' => $backups] + $parts);
    return [$db, $api, $backups, $data, $site];
};
$takeNow = static function (Backups $b, string $kind = 'manual'): array {
    $lock = $b->lock();
    try {
        return $b->take($kind);
    } finally {
        $b->unlock($lock);
    }
};
$clock = $noon;
[$hdb, $hapi, $hb, $hdata, $hsite] = $mk('hold', ['site' => new Site('合成の祭', $schema)]);
$haccounts = new Accounts($hdb, $now, hashOptions: ['cost' => 4]);
$haccounts->addUser('chief', 'admin', 'chief-password-1');
$haccounts->signIn('chief', 'chief-password-1');
$haccounts->signIn('chief', 'wrong-password-1');
file_put_contents($hdata . '/theme.json', '{"color": {}}');
mkdir($hdata . '/plugins/demo', 0775, true);
file_put_contents($hdata . '/plugins/demo/plugin.json', '{}');
file_put_contents($hdata . '/plugins/demo/.secret', 'hidden');
// A plugin added from the screen (nocode-plugins.md §2.6): copied as the operator's, its picture of
// up to 2.5 MB too; the folder of the adding's lock and its half-written folders are not.
mkdir($hdata . '/plugins-added/cards/media', 0775, true);
file_put_contents($hdata . '/plugins-added/cards/plugin.json', '{}');
file_put_contents($hdata . '/plugins-added/cards/media/0123456789abcdef.png', str_repeat('x', 2_400_000));
// A picture named by its bytes' hash, as the adding writes them (the review of 2026-12-11, low): kept once
// for all backups in backups/media/ with the site's pictures, never put in the site by a restore. The one
// above, whose name is not its hash, is copied where it is (no other file may be taken for it).
$pluginPng = "\x89PNG\r\n\x1A\n" . str_repeat("\7", 300);
$pluginPngName = substr(hash('sha256', $pluginPng), 0, 16) . '.png';
file_put_contents($hdata . '/plugins-added/cards/media/' . $pluginPngName, $pluginPng);
mkdir($hdata . '/plugins-added/.new-0123', 0775, true);
file_put_contents($hdata . '/plugins-added/.new-0123/plugin.json', '{}');
file_put_contents($hdata . '/plugins-added/.lock', '');
file_put_contents($hdata . '/first-admin.txt', 'a passphrase of more than twenty characters');
file_put_contents($hdata . '/audit.jsonl', "{}\n");
[, $media] = $call($hapi, 'POST', '/api/media', ['data' => base64_encode($png)]);
$pngName = basename($media['src']);
$call($hapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$call($hapi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
[$status, $reply] = $call($hapi, 'POST', '/api/backups', []);
check($status === 200 && $reply['backup']['complete'] === true && str_ends_with($reply['backup']['id'], '-manual'), 'POST /api/backups takes one now: ' . json_encode($reply));
$hid = $reply['backup']['id'];
$folder = $hdata . '/backups/' . $hid;
// SQLite's: a copy of its file. MySQL's: each table's rows (tables/<table>.jsonl), as its manifest lists them.
$rowsManifest = json_decode((string) @file_get_contents($folder . '/manifest.json'), true) ?? [];
$copy = TestDb::onMysql() ? null : new PDO('sqlite:' . $folder . '/wge.sqlite');
$copied = $copy === null ? array_map('strval', array_keys($rowsManifest['tables'] ?? [])) : tablesOf($copy);
check(in_array('users', $copied, true) && in_array('pages', $copied, true) && in_array('site_files', $copied, true) && !in_array('sessions', $copied, true) && !in_array('login_attempts', $copied, true), 'the copy has the tables but sessions and the failed sign-ins: ' . json_encode($copied));
if ($copy === null) {
    $published = array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), file($folder . '/tables/pages.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []), static fn (mixed $row): bool => is_array($row) && $row['published'] !== null);
    check(($rowsManifest['format'] ?? null) === 'jsonl' && Backups::checkTables($folder . '/tables', $rowsManifest, true) === [] && ($rowsManifest['tables']['users'] ?? null) === 1 && count($published) === 1, 'and reads back whole, with the rows (on MySQL, the tables\' rows)');
} else {
    check($copy->query('PRAGMA quick_check')->fetchColumn() === 'ok' && (int) $copy->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1 && (int) $copy->query("SELECT COUNT(*) FROM pages WHERE published IS NOT NULL")->fetchColumn() === 1, 'and reads back whole, with the rows');
}
$copy = null;
check(is_file($folder . '/data/theme.json') && is_file($folder . '/data/plugins/demo/plugin.json') && !file_exists($folder . '/data/plugins/demo/.secret') && !file_exists($folder . '/data/first-admin.txt') && !file_exists($folder . '/data/audit.jsonl'), 'the operator\'s files are copied; the passphrase, the audit log and hidden files are not');
$manifest = json_decode((string) file_get_contents($folder . '/manifest.json'), true);
check($manifest['media'] === [$pngName] && $manifest['files'] === ['plugins-added/cards/media/0123456789abcdef.png', 'plugins-added/cards/plugin.json', 'plugins/demo/plugin.json', 'theme.json'] && !file_exists($folder . '/data/plugins-added/.lock') && !file_exists($folder . '/data/plugins-added/.new-0123') && $manifest['kind'] === 'manual' && $manifest['at'] === $noon && $manifest['published'] === 1 && $manifest['bytes'] > 0, 'the manifest says what is in it: ' . json_encode(array_diff_key($manifest, ['tables' => 1])));
check(file_get_contents($hdata . '/backups/media/' . $pngName) === $png && file_get_contents($hdata . '/backups/.htaccess') === Htaccess::denyAll(), 'the picture is in the shared folder, and the backups\' folder refuses every request');
check(($manifest['pluginMedia'] ?? null) === ['plugins-added/cards/media/' . $pluginPngName] && !file_exists($folder . '/data/plugins-added/cards/media/' . $pluginPngName) && @file_get_contents($hdata . '/backups/media/' . $pluginPngName) === $pluginPng && !in_array($pluginPngName, $manifest['media'], true),
    'a plugin\'s picture named by its hash is kept once, in the shared folder, listed apart from the site\'s pictures: ' . json_encode($manifest['pluginMedia'] ?? null));
[$status, $reply] = $call($hapi, 'GET', '/api/backups');
check($status === 200 && $reply['backups'][0]['id'] === $hid && $reply['backups'][0]['complete'] && $reply['backups'][0]['local'] === '2026-12-02T12:00' && $reply['usage']['files'] > 3 && $reply['keep'] === Backups::KEEP && $reply['daily'] === true, 'GET /api/backups lists it, in the site\'s time');
$held = $hb->lock();
[$status, $reply] = $call($hapi, 'POST', '/api/backups', []);
[$status2, $reply2] = $call($hapi, 'POST', '/api/backups/' . $hid . '/restore', []);
$hb->unlock($held);
check($status === 409 && $reply['reason'] === 'busy' && $status2 === 409 && $reply2['reason'] === 'busy', 'while one is being taken or put back, another waits (busy)');
[$status, $reply] = $call($hapi, 'POST', '/api/backups/20200101-000000-auto/restore', []);
check($status === 409 && $reply['reason'] === 'not-complete', 'one that is not there is not put back');
[$status] = $hapi->handle('POST', '/api/backups', '{}', ['content-type' => 'application/json']);
check($status === 403, 'taking one needs the editor\'s header, as every POST');

// The pictures are kept once for all backups.
$clock += 60_000;
$takeNow($hb);
$store = static fn (string $data): array => array_values(array_filter(scandir($data . '/backups/media') ?: [], static fn (string $n): bool => !str_starts_with($n, '.')));
$sorted = static function (array $names): array {
    sort($names);
    return $names;
};
check($store($hdata) === $sorted([$pngName, $pluginPngName]), 'a second backup adds no copy of a picture already kept (the site\'s, nor a plugin\'s)');
[, $media] = $call($hapi, 'POST', '/api/media', ['data' => base64_encode($gif)]);
$gifName = basename($media['src']);
$clock += 60_000;
$takeNow($hb);
check(count($store($hdata)) === 3, 'a new picture is one more file');

// A backup whose pictures are not all copied in the time given is finished by the next cron run.
$slow = new Backups($hdb, $hdata, $hsite, now: $now, budgetMs: 0, deny: Htaccess::denyAll());
unlink($hdata . '/backups/media/' . $gifName);
$clock += 60_000;
$partial = $takeNow($slow);
[, $listed] = $call($hapi, 'GET', '/api/backups');
check($partial['complete'] === false && $listed['backups'][0]['id'] === $partial['id'] && $listed['backups'][0]['complete'] === false && is_dir($hdata . '/backups/' . $partial['id'] . '.partial'), 'out of time: listed as not finished');
[$status, $reply] = $call($hapi, 'POST', '/api/backups/' . $partial['id'] . '/restore', []);
check($status === 409 && $reply['reason'] === 'not-complete', 'and not put back');
$step = $hb->cronStep();
check(($step['backup'] ?? null) === ['id' => $partial['id'], 'complete' => true] && is_file($hdata . '/backups/' . $partial['id'] . '/manifest.json') && is_file($hdata . '/backups/media/' . $gifName), 'cron goes on with it (the pictures only) and finishes it: ' . json_encode($step));

// ------------------------------------------------- part 9: one moment, while another process writes

$writer = $tmp . '/writer.php';
file_put_contents($writer, <<<'PHP'
<?php
require $argv[1] . '/PageStore.php';
// On MySQL, the same database as the test's (TestDb::entryArgs's constant names its prefix).
if (defined('WGE_TEST_DATABASE')) {
    require $argv[1] . '/MysqlDb.php';
    require $argv[1] . '/Schema.php';
    $db = WebGenEngine\Server\PageStore::makeTables(new WebGenEngine\Server\MysqlDb(WGE_TEST_DATABASE));
} else {
    $db = WebGenEngine\Server\PageStore::openDatabase('sqlite:' . $argv[2]);
}
$db->exec('PRAGMA busy_timeout = 10000');
$end = microtime(true) + (float) $argv[3];
$n = 0;
// Until told to stop (a file there), once it has written three times; at most the seconds given.
while (microtime(true) < $end && !($n >= 3 && is_file($argv[4]))) {
    $store = new WebGenEngine\Server\PageStore($db, 'busy-' . ($n % 5));
    $state = $store->load("<Section>\n</Section>\n");
    $saved = $store->saveDraft("<Section>\n  <Heading level=\"1\">{$n}</Heading>\n</Section>\n", $state['draft']['revision']);
    if ($saved['ok']) {
        $store->publish($saved['revision']);
    }
    $n++;
    // As people save: often, not without a pause (a writer that never pauses starves readers).
    usleep(20_000);
}
echo $n;
PHP);
// The writer goes on until the last copy is taken, so that every copy is taken while it writes, and
// is then told to stop (7 s at most); slow disks make few writes in that time, so the copies stop at
// five or after five seconds.
$stop = $tmp . '/writer.stop';
$proc = proc_open([PHP_BINARY, ...TestDb::entryArgs($hdata), $writer, __DIR__, $hdata . '/wge.sqlite', '7', $stop], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
usleep(300_000);
// What in a backup's pages and versions disagrees: SQLite's copy asked, or on MySQL its tables' rows read.
$tornRows = static function (string $folder): int {
    $read = static fn (string $table): array => array_map(static fn (string $line): array => (array) json_decode($line, true), @file($folder . '/tables/' . $table . '.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    $pages = $read('pages');
    $versions = $read('versions');
    $have = [];
    foreach ($versions as $v) {
        $have[$v['page'] . "\0" . $v['id']] = true;
    }
    $next = array_column($pages, 'next_id', 'id');
    $n = 0;
    foreach ($pages as $p) {
        $n += $p['published'] !== null && !isset($have[$p['id'] . "\0" . $p['published']]) ? 1 : 0;
    }
    foreach ($versions as $v) {
        $n += isset($next[$v['page']]) && $v['id'] >= $next[$v['page']] ? 1 : 0;
    }
    return $n;
};
$copies = 0;
$torn = 0;
$end = microtime(true) + 5;
while (microtime(true) < $end && $copies < 5) {
    $clock += 1000;
    $t = $takeNow($hb);
    if (TestDb::onMysql()) {
        $torn += $tornRows($hdata . '/backups/' . $t['id']);
    } else {
        $c = new PDO('sqlite:' . $hdata . '/backups/' . $t['id'] . '/wge.sqlite');
        $torn += (int) $c->query('SELECT COUNT(*) FROM pages p WHERE p.published IS NOT NULL AND NOT EXISTS (SELECT 1 FROM versions v WHERE v.page = p.id AND v.id = p.published)')->fetchColumn();
        $torn += (int) $c->query('SELECT COUNT(*) FROM versions v JOIN pages p ON p.id = v.page WHERE v.id >= p.next_id')->fetchColumn();
        $c = null;
    }
    $copies++;
}
touch($stop);
$written = (int) stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($proc);
check($copies >= 3 && $written >= 3 && $torn === 0, "copies taken while another process published ({$copies} copies, {$written} writes): in each copy, pages and versions agree ({$torn} not)");
check(count(array_filter($hb->list(), static fn (array $b): bool => $b['kind'] === 'manual')) > 3 && $hb->prune() !== [] && count(array_filter($hb->list(), static fn (array $b): bool => $b['kind'] === 'manual')) === 3, 'then the old ones taken by hand go, the newest three stay');
check(is_file($hdata . '/backups/media/' . $pluginPngName) && !is_file($hsite . '/media/' . $pluginPngName), 'a plugin\'s picture the backups kept stays when old ones go, and no restore put it in the site\'s media/');

// ------------------------------------------------- part 10: how many are kept

$clock = $noon;
[$kdb, $kapi, $kb, $kdata, $ksite] = $mk('keep', []);
$call($kapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('毎日')]);
for ($day = 0; $day < 60; $day++) {
    $clock = $noon + $day * 86_400_000;
    $kb->cronStep();
    $clock += 3_600_000;
    $kb->cronStep();
}
$autos = array_values(array_filter($kb->list(), static fn (array $b): bool => $b['kind'] === 'auto'));
$weeks = array_map(static fn (array $b): string => (new DateTimeImmutable('@' . intdiv($b['at'], 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('o-W'), array_slice($autos, 7));
$days = array_map(static fn (array $b): string => substr($b['local'], 0, 10), array_slice($autos, 0, 7));
check(count($autos) === 11 && $days === ['2027-01-30', '2027-01-29', '2027-01-28', '2027-01-27', '2027-01-26', '2027-01-25', '2027-01-24'] && count(array_unique($weeks)) === 4, 'sixty days of cron: one a day (not two), the last seven days and one a week for four weeks: ' . json_encode([$days, $weeks]));
check(count($store($kdata)) === 0 && is_file($kdata . '/backups/.htaccess'), 'no picture, nothing in the shared folder');

// The wall clock set back (a time service correcting it; WSL2 by 0.6 s every half minute): a backup
// taken after is still the newest (operations.md §3.2), never listed as older than the one before,
// never the one let go as the oldest, and its id never sorts before theirs.
$clock = $noon;
[$cdb, $capi, $cb, $cdata] = $mk('clock-back', []);
$call($capi, 'POST', '/api/pages/top/load', ['initialSource' => $page('時計')]);
$order = [];
foreach ([0, 1_000, 2_000] as $step) {
    $clock = $noon + 60_000 + $step;
    $order[] = $takeNow($cb)['id'];
}
// Set back a minute: the fourth, taken now, is the newest; the three kept by hand are it and the two before it.
$clock = $noon;
$order[] = $takeNow($cb)['id'];
$cb->prune();
$manuals = array_column(array_values(array_filter($cb->list(), static fn (array $b): bool => $b['kind'] === 'manual')), 'id');
check($manuals === [$order[3], $order[2], $order[1]], 'the clock set back a minute: the backup taken after is the newest, kept, and the oldest let go: ' . json_encode([$order, $manuals]));
check(strcmp($order[3], $order[2]) > 0, 'and its id sorts after the one before it: ' . $order[3] . ' after ' . $order[2]);
// Set back 0.6 s (WSL2), within the same second as the last: newest all the same.
$clock -= 600;
$order[] = $takeNow($cb)['id'];
check(($cb->list()[0]['id'] ?? null) === $order[4] && strcmp($order[4], $order[3]) > 0, 'set back 0.6 s: the one taken after is listed first: ' . json_encode(array_column($cb->list(), 'id')));
// More than nine in one second (the clock standing, or set back into a second already used): the
// tenth and after are no error, each after the one before.
$clock = $noon - 120_000;
$burst = [];
try {
    for ($i = 0; $i < 12; $i++) {
        $burst[] = $takeNow($cb)['id'];
    }
} catch (\Throwable $e) {
    $burst[] = 'refused: ' . $e->getMessage();
}
$sorted = $burst;
sort($sorted, SORT_STRING);
check(count($burst) === 12 && !str_starts_with((string) end($burst), 'refused') && $sorted === $burst && ($cb->list()[0]['id'] ?? null) === end($burst), 'twelve in one standing second: none refused, each after the one before: ' . json_encode($burst));
// Set ahead by more than an hour before (a clock that was wrong): not followed, now is now again.
$clock = $noon + 10 * 3_600_000;
$ahead = $takeNow($cb)['id'];
$clock = $noon + 3 * 3_600_000;
$back = $takeNow($cb)['id'];
check(str_starts_with($back, gmdate('Ymd-His', intdiv($clock, 1000))), 'a backup more than an hour ahead of now is not followed (that clock was wrong): ' . $back . ' after ' . $ahead);
$cdb = $capi = $cb = null;
// A clock more than an hour ahead before (three taken by hand then): one taken now is listed as the
// oldest. The pruning in the request that took it never lets it go ("今すぐバックアップ" answered
// 200, the backup is there: one over the three kept, for that once); a later pruning may (the limit
// left, operations.md §3.2.1, kept here so that it is seen, not hidden).
$clock = $noon + 10 * 3_600_000;
[$fdb, $fapi, $fb] = $mk('clock-far', []);
$call($fapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('先の時計')]);
foreach ([0, 1_000, 2_000] as $step) {
    $clock = $noon + 10 * 3_600_000 + $step;
    $takeNow($fb);
}
$clock = $noon;
[$status, $taken] = $call($fapi, 'POST', '/api/backups', []);
$takenId = (string) ($taken['backup']['id'] ?? '');
$manualsNow = array_column(array_values(array_filter($fb->list(), static fn (array $b): bool => $b['kind'] === 'manual')), 'id');
check($status === 200 && $takenId !== '' && in_array($takenId, $manualsNow, true) && count($manualsNow) === 4, 'after a clock more than an hour ahead, one taken now by hand is kept by the pruning after it, one over the three kept (' . $status . ' ' . $takenId . ' ' . json_encode($manualsNow) . ')');
$fb->prune();
check(!in_array($takenId, array_column($fb->list(), 'id'), true), 'the limit left: a later pruning lets it go, the newest, before those of the clock ahead');
// The same for cron's step and the opening's: the one they took is spared by the pruning after it.
$spare = method_exists($fb, 'prune') && (new \ReflectionMethod($fb, 'prune'))->getNumberOfParameters() === 1;
check($spare, 'prune() is told which one the request took, to spare it');
$fdb = $fapi = $fb = null;
// The review of #252 (low 1): one taken by hand while the clock was 40 minutes ahead, past midnight
// (12-13 00:20 in Tokyo), and the clock set back to 12-12 23:40: the day's one taken then follows it
// to 12-13 00:20 (within the hour). It is the day's all the same (an auto at or after today's 0:00,
// not more than the hour ahead): cron every five minutes takes no other that night, and lets none of
// the days before go for it.
$dayStart = gmmktime(15, 0, 0, 12, 11, 2026) * 1000; // 2026-12-12 00:00 in Tokyo
[$ndb, $napi, $nb] = $mk('clock-midnight', []);
$call($napi, 'POST', '/api/pages/top/load', ['initialSource' => $page('日付')]);
for ($d = 8; $d >= 1; $d--) {
    $clock = $dayStart + 12 * 3_600_000 - $d * 86_400_000;
    $nb->cronStep();
}
$clock = $dayStart + 24 * 3_600_000 + 20 * 60_000;
$takeNow($nb);
$tonight = [];
foreach ([40, 45, 50, 55] as $minute) {
    $clock = $dayStart + 23 * 3_600_000 + $minute * 60_000;
    $tonight[] = $nb->cronStep();
}
$takenTonight = array_values(array_filter(array_map(static fn (array $r): ?string => $r['backup']['id'] ?? null, $tonight)));
$autosLeft = array_column(array_values(array_filter($nb->list(), static fn (array $b): bool => $b['kind'] === 'auto')), 'id');
// (12-04 goes by the weekly rule, as it would with the day's one taken once: 7 days and one of its week.)
check(count($takenTonight) === 1 && count($autosLeft) === 8 && array_diff(['20261205-030000-auto', '20261206-030000-auto', '20261207-030000-auto', '20261211-030000-auto'], $autosLeft) === [], 'the day\'s one taken after a clock ahead past midnight is the day\'s: cron takes no other that night, and lets none of the days before go for it: ' . json_encode([$takenTonight, $autosLeft]));
// More than the hour ahead (put back by hand, say): not the day's; the day's is taken.
[$xdb, $xapi, $xb, $xdata] = $mk('clock-far-auto', []);
$call($xapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('遠い先')]);
$clock = $dayStart + 72 * 3_600_000;
$takeNow($xb, 'auto');
$clock = $dayStart + 12 * 3_600_000;
$farStep = $xb->cronStep();
check(isset($farStep['backup']['id']), 'an auto more than an hour ahead is not the day\'s: the day\'s is taken');
$ndb = $napi = $nb = $xdb = $xapi = $xb = null;

// ------------------------------------------------- part 11: putting one back

// The same changes in four forms: after the restore, the folder is the one publishing that state wrote.
foreach ($forms as $form => $parts) {
    $clock = $noon;
    [$rdb, $rapi, $rb, $rdata, $rsite] = $mk('restore-' . md5($form), $parts());
    $isSite = $form === 'site' || $form === 'site and blog';
    $meta = static fn (string $id, string $title): ?array => match ($form) {
        'plain' => null,
        'site' => ['title' => $title, 'path' => $id . '.html'],
        default => ['title' => $title, 'date' => '2026-12-0' . (ord($id) - 96)],
    };
    $live = static function (string $id) use ($call, $rapi): ?int {
        [, $v] = $call($rapi, 'GET', "/api/pages/{$id}/versions");
        foreach ($v['versions'] ?? [] as $row) {
            if ($row['live']) {
                return $row['id'];
            }
        }
        return null;
    };
    $publish = static function (string $id) use ($call, $rapi): void {
        [, $s] = $call($rapi, 'POST', "/api/pages/{$id}/load", ['initialSource' => '']);
        $call($rapi, 'POST', "/api/pages/{$id}/publish", ['revision' => $s['draft']['revision']]);
    };
    if ($isSite) {
        $call($rapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('トップ'), 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
        $publish('top');
    }
    if ($form === 'site and blog') {
        $call($rapi, 'POST', '/api/pages/about/load', ['initialSource' => $page('案内'), 'meta' => ['title' => '案内', 'path' => 'about.html']]);
        $publish('about');
    }
    foreach (['a' => 'いち', 'b' => 'に', 'c' => 'さん'] as $id => $title) {
        $clock += 60_000;
        $call($rapi, 'POST', "/api/pages/{$id}/load", ['initialSource' => $page($title)] + ($meta($id, $title) === null ? [] : ['meta' => $meta($id, $title)]));
        if ($id !== 'c') {
            $publish($id);
        }
    }
    [, $m] = $call($rapi, 'POST', '/api/media', ['data' => base64_encode($png)]);
    // A schedule that will have passed at the restore, and one that will not.
    $call($rapi, 'POST', '/api/pages/c/schedule', ['revision' => 0, 'at' => '2026-12-02T13:00']);
    $call($rapi, 'POST', '/api/pages/b/schedule', ['revision' => 0, 'at' => '2027-01-10T10:00']);
    $rapi->rebuildSite();
    $withoutMedia = static fn (array $tree): array => array_filter($tree, static fn (string $k): bool => !str_starts_with($k, 'media/'), ARRAY_FILTER_USE_KEY);
    $first = $withoutMedia(treeOf($rsite));
    $clock += 60_000;
    $backupId = $takeNow($rb)['id'];
    // Then: c published, a taken off, b changed, d new, a picture gone from media/, someone added.
    $clock += 60_000;
    $publish('c');
    $call($rapi, 'POST', '/api/pages/a/undo-publish', ['versionId' => $live('a'), 'unpublish' => true]);
    [, $s] = $call($rapi, 'POST', '/api/pages/b/load', ['initialSource' => '']);
    $call($rapi, 'POST', '/api/pages/b/draft', ['source' => $page('に・直した'), 'baseRevision' => $s['draft']['revision']]);
    if ($form === 'site') {
        $call($rapi, 'POST', '/api/pages/b/meta', ['title' => 'に', 'path' => 'moved/b.html']);
    }
    if ($form === 'site and blog') {
        $call($rapi, 'POST', '/api/pages/about/meta', ['title' => '案内', 'path' => 'info/about.html']);
        $publish('about');
    }
    $publish('b');
    $call($rapi, 'POST', '/api/pages/d/load', ['initialSource' => $page('よん')] + ($meta('d', 'よん') === null ? [] : ['meta' => $meta('d', 'よん')]));
    $publish('d');
    unlink($rsite . '/media/' . basename($m['src']));
    (new Accounts($rdb, $now, hashOptions: ['cost' => 4]))->addUser('later', 'editor', 'later-password-1');
    $rapi->rebuildSite();
    $second = $withoutMedia(treeOf($rsite));
    check($first !== $second, "{$form}: the changes changed the folder");
    $clock = $noon + 2 * 3_600_000;
    [$status, $reply] = $call($rapi, 'POST', "/api/backups/{$backupId}/restore", []);
    check($status === 200 && $reply['restored'] === $backupId && str_ends_with($reply['before'], '-restore') && $reply['droppedSchedules'] === ['c'] && $reply['media'] === 1 && !isset($reply['unwritten']), "{$form}: restored, the state before kept, the schedule past its time dropped, the picture put back: " . json_encode($reply));
    $after = $withoutMedia(treeOf($rsite));
    check($after === $first, "{$form}: the folder is the one that state wrote (" . implode(', ', array_keys(array_diff_assoc($first, $after) + array_diff_assoc($after, $first))) . ')');
    check(is_file($rsite . '/media/' . basename($m['src'])), "{$form}: the picture is back");
    [, $listed] = $call($rapi, 'GET', '/api/schedules');
    check(array_column($listed['schedules'], 'id') === ['b'], "{$form}: the schedule still ahead is back");
    check(array_column((new Accounts($rdb, $now))->users(), 'name') === ['later'], "{$form}: the people are as they are now (one added after the backup stays)");
    // The restore undone with the backup taken before it.
    [$status] = $call($rapi, 'POST', "/api/backups/{$reply['before']}/restore", []);
    check($status === 200 && $withoutMedia(treeOf($rsite)) === $second, "{$form}: putting back the one taken before the restore brings the changes back");
}

// A site's page whose path has a file WGE did not write by now: not written over, and said.
$clock = $noon;
[$odb, $oapi, $ob, $odata, $osite] = $mk('operator', ['site' => new Site('合成の祭', $schema)]);
$call($oapi, 'POST', '/api/pages/x/load', ['initialSource' => $page('エックス'), 'meta' => ['title' => 'エックス', 'path' => 'x.html']]);
$call($oapi, 'POST', '/api/pages/x/publish', ['revision' => 0]);
$xid = $takeNow($ob)['id'];
[, $v] = $call($oapi, 'GET', '/api/pages/x/versions');
$call($oapi, 'POST', '/api/pages/x/undo-publish', ['versionId' => $v['versions'][0]['id'], 'unpublish' => true]);
file_put_contents($osite . '/x.html', 'the operator\'s own page');
$clock += 60_000;
[$status, $reply] = $call($oapi, 'POST', "/api/backups/{$xid}/restore", []);
check($status === 200 && ($reply['unwritten'] ?? null) === [['id' => 'x', 'path' => 'x.html']] && file_get_contents($osite . '/x.html') === 'the operator\'s own page' && $odb->query("SELECT COUNT(*) FROM site_files WHERE path = 'x.html'")->fetchColumn() === 0, 'a file put there since is not written over, and the page is named: ' . json_encode($reply));

// A backup that does not read back: nothing changes.
$tree = treeOf($osite);
$pagesBefore = $odb->query('SELECT id, published, draft_revision FROM pages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
// (SQLite's copy, or on MySQL a table's rows: not what its manifest says.)
file_put_contents($odata . '/backups/' . $xid . (TestDb::onMysql() ? '/tables/pages.jsonl' : '/wge.sqlite'), str_repeat('not a database ', 100));
[$status, $reply] = $call($oapi, 'POST', "/api/backups/{$xid}/restore", []);
check($status === 500 && $reply['reason'] === 'restore-failed' && treeOf($osite) === $tree && $odb->query('SELECT id, published, draft_revision FROM pages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $pagesBefore, 'a backup that does not read back changes nothing: ' . json_encode($reply));

// A backup from before page_meta had its path (as an older version's): the columns both have go back.
[$adb, $aapi, $ab, $adata, $asite] = $mk('older', []);
$call($aapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('古い版')]);
$call($aapi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$aid = $takeNow($ab)['id'];
if (TestDb::onMysql()) {
    // MySQL's: page_meta's rows without the newer columns (only id, title, date), the manifest's hash with them.
    $oldFolder = $adata . '/backups/' . $aid;
    $oldRows = array_map(static fn (string $line): string => json_encode(array_intersect_key((array) json_decode($line, true), ['id' => 1, 'title' => 1, 'date' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), file($oldFolder . '/tables/page_meta.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    file_put_contents($oldFolder . '/tables/page_meta.jsonl', $oldRows === [] ? '' : implode("\n", $oldRows) . "\n");
    $oldManifest = json_decode((string) file_get_contents($oldFolder . '/manifest.json'), true);
    $oldManifest['sha256']['page_meta'] = hash_file('sha256', $oldFolder . '/tables/page_meta.jsonl');
    file_put_contents($oldFolder . '/manifest.json', json_encode($oldManifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
} else {
    $old = new PDO('sqlite:' . $adata . '/backups/' . $aid . '/wge.sqlite');
    $old->exec('CREATE TABLE page_meta_old (id TEXT PRIMARY KEY, title TEXT NOT NULL, date TEXT NOT NULL)');
    $old->exec('DROP TABLE page_meta');
    $old->exec('ALTER TABLE page_meta_old RENAME TO page_meta');
    $old = null;
}
$call($aapi, 'POST', '/api/pages/top/load', ['initialSource' => '']);
$call($aapi, 'POST', '/api/pages/top/draft', ['source' => $page('新しい版'), 'baseRevision' => 0]);
$call($aapi, 'POST', '/api/pages/top/publish', ['revision' => 1]);
[$status] = $call($aapi, 'POST', "/api/backups/{$aid}/restore", []);
check($status === 200 && str_contains((string) file_get_contents($asite . '/index.html'), '古い版'), 'a backup without a newer column is put back');
check($ab->rememberedWritten() === null, 'a restore that went through leaves nothing noted to settle');

// A restore the server stopped after the tables were put back (a long request cut off): the post
// published since stays on the site until the next cron run settles what the restore noted.
$clock = $noon;
[$idb, $iapi, $ib, $idata, $isite] = $mk('interrupted', ['blog' => new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/')]);
$call($iapi, 'POST', '/api/pages/20261201-aaaa/load', ['initialSource' => $page('前からの記事'), 'meta' => ['title' => '前からの記事', 'date' => '2026-12-01']]);
$call($iapi, 'POST', '/api/pages/20261201-aaaa/publish', ['revision' => 0]);
$iid = $takeNow($ib)['id'];
$call($iapi, 'POST', '/api/pages/20261202-bbbb/load', ['initialSource' => $page('あとからの記事'), 'meta' => ['title' => 'あとからの記事', 'date' => '2026-12-02']]);
$call($iapi, 'POST', '/api/pages/20261202-bbbb/publish', ['revision' => 0]);
// As restoreBackup does, up to where the server stops it.
$ib->rememberWritten(['20261201-aaaa/index.html', '20261202-bbbb/index.html']);
$ib->restoreDatabase($iid);
check(is_file($isite . '/20261202-bbbb/index.html'), 'stopped there, the post published since is still on the site');
$report = (new Cron($idb, $idata, $now))->run($iapi, static fn (): array => $iapi->finishRestore() + $ib->cronStep());
check(($report['restoreSettled'] ?? null) === true && !is_file($isite . '/20261202-bbbb/index.html') && !str_contains((string) file_get_contents($isite . '/index.html'), 'あとからの記事') && str_contains((string) file_get_contents($isite . '/index.html'), '前からの記事') && $ib->rememberedWritten() === null, 'cron\'s next run takes it off the site and out of the contents page: ' . json_encode($report));
check($iapi->finishRestore() === [], 'with nothing noted, nothing to settle');

// ------------------------------------------------- the site's own parts put back (nocode-plugins.md §2.6)
// A part is a page's row and a row of part_meta: put back together, and taken away together when the
// backup had none (its table emptied, as the pages it named).
[$pdb, $papi, $pb] = $mk('parts', ['site' => new Site('合成の店', $schema)]);
$ptakeAt = static function () use ($pb, $takeNow, &$clock): string {
    $clock += 60_000;
    return $takeNow($pb)['id'];
};
$none = $ptakeAt();
$call($papi, 'POST', '/api/pages/part-card/load', ['initialSource' => "<Heading level=\"2\" slot=\"name\">お名前</Heading>\n", 'meta' => ['label' => 'カード']]);
$call($papi, 'POST', '/api/pages/part-card/publish', ['revision' => 0]);
$call($papi, 'POST', '/api/pages/top/load', ['initialSource' => "<Part name=\"card\">\n  <Fill slot=\"name\">合成 花子</Fill>\n</Part>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
$call($papi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
$with = $ptakeAt();
$call($papi, 'POST', '/api/pages/part-card/meta', ['label' => '変えた名前']);
$call($papi, 'POST', '/api/pages/part-card/draft', ['source' => "<Heading level=\"3\" slot=\"name\">変えた</Heading>\n", 'baseRevision' => 0]);
$plabel = static fn (): ?string => array_column($call($papi, 'GET', '/api/pages')[1]['userParts'] ?? [], null, 'id')['part-card']['label'] ?? null;
check($plabel() === '変えた名前', 'a part\'s name changed after the backup');
[$status] = $call($papi, 'POST', '/api/backups/' . $with . '/restore', []);
$pdraft = (string) $pdb->query("SELECT draft_source FROM pages WHERE id = 'part-card'")->fetchColumn();
check($status === 200 && $plabel() === 'カード' && str_contains($pdraft, 'お名前'), 'put back, the part\'s row and its name come back together');
[$status] = $call($papi, 'POST', '/api/backups/' . $none . '/restore', []);
check($status === 200 && (int) $pdb->query("SELECT COUNT(*) FROM pages WHERE id = 'part-card'")->fetchColumn() === 0 && (int) $pdb->query('SELECT COUNT(*) FROM part_meta')->fetchColumn() === 0 && !array_key_exists('userParts', $call($papi, 'GET', '/api/pages')[1]), 'put back to before any part: no part, and no name of one left');
$pdb = $papi = $pb = null;

// ------------------------------------------------- part 12: the published pages written again a step at a time
// (site.md §3.2, classic-theme-import.md §8.3 の 6). After a new version, its trial over: every page, by
// cron, in steps that fit a run, a step stopped taken up again where it stood; a page is the old file or
// the new one meanwhile, never half. After a post changed where pages list the posts: what a request
// does not write, by cron. A page that cannot be written again stays as it was, and is said.
$rwHas = class_exists(Rewrites::class);
check($rwHas, 'the published pages are written again a step at a time (Rewrites)');
if ($rwHas) {
    $rwDir = $tmp . '/rewrite';
    @mkdir("{$rwDir}/data", 0775, true);
    $rwFile = "{$rwDir}/data/" . Rewrites::FILE;
    $rwDb = PageStore::openDatabase('sqlite::memory:');
    $rwMake = static fn (Rewrites $rw, array $more = []): Api => new Api(...['db' => $rwDb, 'siteDir' => "{$rwDir}/site", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/',
        'site' => new Site('合成の祭', $schema), 'blog' => new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/blog/'), 'rewrites' => $rw] + $more);
    $rw = new Rewrites($rwFile, $now);
    $rwApi = $rwMake($rw);
    $call($rwApi, 'POST', '/api/pages/top/load', ['initialSource' => "<Section>\n  <Button href=\"/javascript:alert(document.domain)\">押す</Button>\n</Section>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $call($rwApi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    // As a version before #150 wrote the top page.
    $rwOld = "<!doctype html>\n<main><a class=\"wge-button\" href=\"javascript:alert(document.domain)\">押す</a></main>\n</html>\n";
    file_put_contents("{$rwDir}/site/index.html", $rwOld);
    $rw->markWritten('0.0.9');
    $report = $rw->cronStep($rwApi, '0.1.0', true);
    check($report === [] && file_get_contents("{$rwDir}/site/index.html") === $rwOld && $rw->writtenBy() === '0.0.9' && $rw->pending() === null, 'while the new version is on trial, nothing is written again: ' . json_encode($report));
    $report = $rw->cronStep($rwApi, '0.1.0', false);
    $rwIndex = (string) file_get_contents("{$rwDir}/site/index.html");
    check(($report['rewrite']['why'] ?? null) === 'update' && ($report['rewrite']['finished'] ?? null) === true && ($report['rewrite']['pages'] ?? 0) >= 1 && ($report['rewrite']['failed'] ?? null) === []
        && !str_contains($rwIndex, '"javascript:') && str_contains($rwIndex, 'href="./javascript:alert(document.domain)"') && $rw->writtenBy() === '0.1.0' && $rw->pending() === null,
        'its trial over, the first cron run writes every page again: the top page of before is a path of this site: ' . json_encode($report));
    check($rw->cronStep($rwApi, '0.1.0', false) === [], 'the next run writes nothing again');
    // A full rewrite left halfway by a version (0.1.5): while a newer one is on trial, it is not written on
    // (after the update is a success, only); a version running that is not the one it was for (gone
    // back to 0.1.0) starts it again as its own.
    $rw->startAll('0.1.5', $rwApi->rebuildUnits());
    file_put_contents("{$rwDir}/site/index.html", $rwOld);
    $report = $rw->cronStep($rwApi, '0.1.6', true);
    check($report === [] && file_get_contents("{$rwDir}/site/index.html") === $rwOld && ($rw->pending()['version'] ?? null) === '0.1.5', 'on trial, a full rewrite left by the version before is not written on: ' . json_encode($report));
    $rw->markWritten('0.1.0');
    $rw->startAll('0.1.5', $rwApi->rebuildUnits());
    file_put_contents("{$rwDir}/site/index.html", $rwOld);
    $report = $rw->cronStep($rwApi, '0.1.0', false);
    check(($report['rewrite']['version'] ?? null) === '0.1.0' && ($report['rewrite']['finished'] ?? null) === true && $rw->writtenBy() === '0.1.0' && str_contains((string) file_get_contents("{$rwDir}/site/index.html"), 'href="./javascript:'),
        'the version running (which wrote the pages before) starts a full rewrite left for another again, as its own: ' . json_encode($report));

    // Many pages, a few at a time: each step leaves every page whole (the old file or the new), and one
    // stopped halfway (an error in it, as a run cut short) is taken up again where it stood by the next.
    $rwOldPage = static fn (string $id): string => "<!doctype html>\n<p>OLD {$id}</p>\n</html>\n";
    $rwIds = [];
    foreach (range(1, 10) as $n) {
        $id = sprintf('p%02d', $n);
        $rwIds[] = $id;
        $call($rwApi, 'POST', "/api/pages/{$id}/load", ['initialSource' => "<Text>新しい {$id}</Text>\n", 'meta' => ['title' => $id, 'path' => "{$id}.html"]]);
        $call($rwApi, 'POST', "/api/pages/{$id}/publish", ['revision' => 0]);
    }
    foreach ($rwIds as $id) {
        file_put_contents("{$rwDir}/site/{$id}.html", $rwOldPage($id));
    }
    $rwWhole = static function () use ($rwIds, $rwDir, $rwOldPage): array {
        $state = ['old' => 0, 'new' => 0, 'broken' => []];
        foreach ($rwIds as $id) {
            $text = (string) @file_get_contents("{$rwDir}/site/{$id}.html");
            if ($text === $rwOldPage($id)) {
                $state['old']++;
            } elseif (str_contains($text, "新しい {$id}") && str_ends_with($text, "</html>\n")) {
                $state['new']++;
            } else {
                $state['broken'][] = $id;
            }
        }
        return $state;
    };
    $rwSmall = new Rewrites($rwFile, $now, batch: 2);
    $rwSmall->startAll('0.2.0', $rwApi->rebuildUnits());
    $rwLeft = count($rwSmall->pending()['left'] ?? []);
    $first = $rwSmall->step(static fn (string $unit): array => $rwApi->rebuildUnit($unit), 60.0, 3);
    $mid = $rwWhole();
    check($rwLeft > 10 && ($first['written'] ?? null) === 3 && count((new Rewrites($rwFile, $now))->pending()['left'] ?? []) === $rwLeft - 3 && $mid['broken'] === [], 'a step of three: three fewer left, every page whole: ' . json_encode([$rwLeft, $first, $mid]));
    $calls = 0;
    try {
        $rwSmall->step(static function (string $unit) use ($rwApi, &$calls): array {
            if (++$calls === 4) {
                throw new RuntimeException('the run is cut short');
            }
            return $rwApi->rebuildUnit($unit);
        }, 60.0);
        check(false, 'the step cut short throws');
    } catch (RuntimeException) {
        $mid = $rwWhole();
        check(count((new Rewrites($rwFile, $now))->pending()['left'] ?? []) === $rwLeft - 5 && $mid['broken'] === [], 'cut short in its second batch: what the first wrote is noted, every page whole: ' . json_encode($mid));
    }
    $rwAgain = new Rewrites($rwFile, $now);
    $rwSteps = 0;
    do {
        $done = $rwAgain->step(static fn (string $unit): array => $rwApi->rebuildUnit($unit), 60.0, 4);
        $rwSteps++;
    } while (($done['finished'] ?? false) !== true && $rwSteps < 20);
    check(($done['finished'] ?? null) === true && $rwWhole() === ['old' => 0, 'new' => 10, 'broken' => []] && $rwAgain->writtenBy() === '0.2.0' && $rwAgain->pending() === null, 'taken up again where it stood, it ends: every page new: ' . json_encode([$rwSteps, $done, $rwWhole()]));

    // A page whose source cannot be read any more is left as it was, and said.
    $call($rwApi, 'POST', '/api/pages/bad/load', ['initialSource' => "<Text>読める</Text>\n", 'meta' => ['title' => 'bad', 'path' => 'bad.html']]);
    $call($rwApi, 'POST', '/api/pages/bad/publish', ['revision' => 0]);
    $rwBad = (string) file_get_contents("{$rwDir}/site/bad.html");
    $rwDb->exec("UPDATE versions SET source = '<Nope />' WHERE page = 'bad'");
    $report = $rw->cronStep($rwApi, '0.3.0', false);
    check(($report['rewrite']['finished'] ?? null) === true && ($report['rewrite']['failed'] ?? null) === ['bad'] && file_get_contents("{$rwDir}/site/bad.html") === $rwBad, 'a page that cannot be written again stays as it was, and is said: ' . json_encode($report));
    $rwDb->exec("UPDATE versions SET source = '<Text>読める</Text>' WHERE page = 'bad'");

    // A post published where a page lists the posts. Where cron has never run, nothing is left to it: the
    // request writes all, as before, whatever its time. Where it runs, the request writes what its time
    // allows (none here) and cron the rest; the version's mark is not touched. Where what is left cannot
    // be noted, the request writes all, and answers as ever.
    $rwQuick = new Rewrites($rwFile, $now, requestSeconds: 0.0);
    $rwCron = new Cron($rwDb, "{$rwDir}/data", $now);
    $rwApi2 = $rwMake($rwQuick, ['cron' => $rwCron]);
    $rwNews = static fn (): string => (string) file_get_contents("{$rwDir}/site/news.html");
    $rwPost = static function (Api $api, string $id, string $title) use ($call): int {
        $call($api, 'POST', "/api/pages/{$id}/load", ['initialSource' => "<Text>本文</Text>\n", 'meta' => ['title' => $title, 'date' => '2026-12-' . substr($id, 6, 2)]]);
        return $call($api, 'POST', "/api/pages/{$id}/publish", ['revision' => 0])[0];
    };
    $call($rwApi2, 'POST', '/api/pages/news/load', ['initialSource' => "<Section>\n  <RecentPosts />\n</Section>\n", 'meta' => ['title' => 'お知らせ', 'path' => 'news.html']]);
    $call($rwApi2, 'POST', '/api/pages/news/publish', ['revision' => 0]);
    $status = $rwPost($rwApi2, '20261210-aaaa', '合成の最初の記事');
    check($status === 200 && str_contains($rwNews(), '合成の最初の記事') && $rwQuick->pending() === null, 'a post published where cron never ran: the page listing the posts is written in the request, nothing left');
    $rwCron->run($rwApi2);
    $status = $rwPost($rwApi2, '20261211-bbbb', '合成の新しい記事');
    check($status === 200 && !str_contains($rwNews(), '合成の新しい記事') && ($rwQuick->pending()['why'] ?? null) === 'blog-lists', 'where cron runs: the page listing the posts waits for it (the request\'s time used up)');
    $report = $rwQuick->cronStep($rwApi2, '0.3.0', false);
    check(($report['rewrite']['why'] ?? null) === 'blog-lists' && ($report['rewrite']['finished'] ?? null) === true && str_contains($rwNews(), '合成の新しい記事') && $rwQuick->writtenBy() === '0.3.0' && $rwQuick->pending() === null,
        'cron writes it: the page lists the new post: ' . json_encode($report));
    @mkdir("{$rwDir}/data2/" . Rewrites::FILE . '.lock', 0775, true);
    $rwApi3 = $rwMake(new Rewrites("{$rwDir}/data2/" . Rewrites::FILE, $now, requestSeconds: 0.0), ['cron' => $rwCron]);
    $status = $rwPost($rwApi3, '20261212-cccc', '合成の三つ目の記事');
    check($status === 200 && str_contains($rwNews(), '合成の三つ目の記事'), 'what is left cannot be noted (its lock is a folder): the request writes all, and answers as ever');

    // Where cron has stopped (or never ran), the editor's requests (GET /api/ping, as its catching up with
    // the pages due) write the pages again a few at a time after a new version, and end; where it runs,
    // they leave it to cron; on trial, nothing. What is left is said (progress) for the update's screen.
    $rwTrial = false;
    $rwP = new Rewrites($rwFile, $now, requestUnits: 3, version: '0.4.0', onTrial: static function () use (&$rwTrial): bool {
        return $rwTrial;
    });
    $rwPApi = $rwMake($rwP, ['cron' => $rwCron]);
    $rwP->markWritten('0.3.0');
    file_put_contents("{$rwDir}/site/index.html", $rwOld);
    $call($rwPApi, 'GET', '/api/ping');
    check($rwP->writtenBy() === '0.3.0' && $rwP->pending() === null && file_get_contents("{$rwDir}/site/index.html") === $rwOld, 'where cron runs, the editor\'s requests leave the pages to it');
    $clock += 20 * 60_000;
    $rwTrial = true;
    $call($rwPApi, 'GET', '/api/ping');
    check($rwP->pending() === null && file_get_contents("{$rwDir}/site/index.html") === $rwOld && $rwP->progress() === null, 'on trial, not even where cron has stopped');
    $rwTrial = false;
    check($rwP->progress() === ['left' => null, 'stalled' => false], 'the trial over, the pages are said to wait to be written again: ' . json_encode($rwP->progress()));
    $call($rwPApi, 'GET', '/api/ping');
    $rwFirst = $rwP->progress();
    $rwPings = 1;
    while ($rwP->writtenBy() !== '0.4.0' && $rwPings < 40) {
        $call($rwPApi, 'GET', '/api/ping');
        $rwPings++;
    }
    check(is_int($rwFirst['left'] ?? null) && $rwFirst['left'] > 0 && $rwPings > 2 && $rwP->writtenBy() === '0.4.0' && $rwP->pending() === null && $rwP->progress() === null
        && str_contains((string) file_get_contents("{$rwDir}/site/index.html"), 'href="./javascript:'),
        'where cron has stopped, the editor\'s requests write them a few at a time, and end: ' . json_encode([$rwFirst, $rwPings]));

    // What is left holds only what a site of its shape writes: no post's file where none is a post of a blog,
    // no page of a site but those in the ledger (a part writes every page: not one of them), nothing else.
    // (The site's header published: before, its unit wrote every page again.)
    $call($rwApi2, 'POST', '/api/pages/about/load', ['initialSource' => "<Text>about</Text>\n", 'meta' => ['title' => 'about', 'path' => 'about.html']]);
    $call($rwApi2, 'POST', '/api/pages/about/publish', ['revision' => 0]);
    $call($rwApi2, 'POST', '/api/pages/' . Site::HEADER . '/load', ['initialSource' => "<Text>合成の見出し</Text>\n"]);
    $call($rwApi2, 'POST', '/api/pages/' . Site::HEADER . '/publish', ['revision' => 0]);
    file_put_contents("{$rwDir}/site/p02.html", $rwOldPage('p02'));
    file_put_contents("{$rwDir}/site/p01.html", $rwOldPage('p01'));
    file_put_contents($rwFile, json_encode(['v' => 1, 'writtenBy' => '0.4.0', 'queue' => ['why' => 'blog-lists', 'version' => null, 'since' => 1, 'written' => 0, 'pages' => 0,
        'left' => ['post:about', 'site:about', 'page:' . Site::HEADER, 'page:nosuch', '@nosuch', 'post:nosuch', 'page:p01'], 'failed' => [str_repeat('長', 100000), "a\x01b", 7, ...array_map(static fn (int $n): string => "f{$n}", range(1, 60))]]]));
    $report = (new Rewrites($rwFile, $now))->cronStep($rwApi2, '0.4.0', false);
    $rwFailed = $report['rewrite']['failed'] ?? [];
    check(!is_file("{$rwDir}/site/blog/about/index.html") && !is_file("{$rwDir}/site/about/index.html") && file_get_contents("{$rwDir}/site/p02.html") === $rwOldPage('p02') && !is_dir("{$rwDir}/site/blog/nosuch")
        && !str_contains((string) file_get_contents("{$rwDir}/site/p01.html"), 'OLD') && ($report['rewrite']['finished'] ?? null) === true && ($report['rewrite']['pages'] ?? null) === 1,
        'what is left holds only what this site writes: no post\'s file for a page, a part not taken for a page, an unknown one passed over (nor counted): ' . json_encode(array_diff_key($report['rewrite'] ?? [], ['failed' => 1])));
    check(count($rwFailed) === 50 && max(array_map('strlen', $rwFailed)) <= 200 && ($rwFailed[0] ?? null) === str_repeat('長', 66) && ($rwFailed[1] ?? null) === 'ab', 'the pages said not written are 50 at most, each cut to whole characters, without control characters: ' . json_encode([count($rwFailed), max(array_map('strlen', $rwFailed === [] ? [''] : $rwFailed)), $rwFailed[1] ?? null]));
    // Every unit rebuildUnits makes is one its shape writes: a site with its blog, a site alone, a blog
    // alone, pages without either (none passed over).
    $shapes = [
        'site and blog' => $rwApi2,
        'site' => new Api(...['db' => PageStore::openDatabase('sqlite::memory:'), 'siteDir' => "{$rwDir}/shape-site", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'site' => new Site('合成の祭', $schema)]),
        'blog' => new Api(...['db' => PageStore::openDatabase('sqlite::memory:'), 'siteDir' => "{$rwDir}/shape-blog", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'blog' => new Blog('合成のお知らせ', $format, $renderer, 'https://site.example/')]),
        'pages' => new Api(...['db' => PageStore::openDatabase('sqlite::memory:'), 'siteDir' => "{$rwDir}/shape-pages", 'format' => $format, 'renderer' => $renderer, 'now' => $now]),
    ];
    $call($shapes['site'], 'POST', '/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $call($shapes['site'], 'POST', '/api/pages/top/publish', ['revision' => 0]);
    foreach (['20261201-abcd' => '2026-12-01', Site::HEADER => null] as $id => $date) {
        $call($shapes['blog'], 'POST', "/api/pages/{$id}/load", ['initialSource' => "<Text>{$id}</Text>\n"] + ($date === null ? [] : ['meta' => ['title' => $id, 'date' => $date]]));
        $call($shapes['blog'], 'POST', "/api/pages/{$id}/publish", ['revision' => 0]);
    }
    $call($shapes['pages'], 'POST', '/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n"]);
    $call($shapes['pages'], 'POST', '/api/pages/top/publish', ['revision' => 0]);
    $passedOver = [];
    $kinds = [];
    foreach ($shapes as $shape => $shapeApi) {
        $units = $shapeApi->rebuildUnits();
        foreach ($units as $unit) {
            if ($shapeApi->rebuildUnit($unit)['skipped'] ?? false) {
                $passedOver[] = "{$shape}: {$unit}";
            }
        }
        $kinds[$shape] = implode(' ', $units);
    }
    check($passedOver === [] && str_contains($kinds['site and blog'], 'post:') && str_contains($kinds['blog'], 'site:20261201-abcd'), 'every unit each shape makes is written (none passed over): ' . json_encode([$passedOver, $kinds]));
    $shapes = null;

    // A file that cannot be written whole (here a folder where a page's file goes; the folder full is
    // tried below): the page is left as it was, set apart ("stuck"), and the others are written on in the
    // same step; the rewrite is not said finished, nor the version noted, until that one is written (each
    // step tries it again first).
    $rwFull = new Rewrites($rwFile, $now, version: '0.5.0');
    file_put_contents("{$rwDir}/site/p05.html", $rwOldPage('p05'));
    unlink("{$rwDir}/site/p03.html");
    mkdir("{$rwDir}/site/p03.html/in", 0775, true);
    $report = $rwFull->cronStep($rwApi2, '0.5.0', false);
    $first = $report['rewrite'] ?? [];
    $p05 = (string) file_get_contents("{$rwDir}/site/p05.html");
    $report = $rwFull->cronStep($rwApi2, '0.5.0', false);
    $second = $report['rewrite'] ?? [];
    check(($first['finished'] ?? null) === false && ($first['stalled'] ?? null) === true && ($first['unsaved'] ?? null) === ['p03.html'] && $rwFull->writtenBy() === '0.4.0'
        && !str_contains($p05, 'OLD') && ($rwFull->pending()['left'] ?? null) === [] && ($rwFull->pending()['stuck'] ?? null) === ['page:p03']
        && ($second['finished'] ?? null) === false && ($second['written'] ?? null) === 0 && $rwFull->stalled() && $rwFull->progress() === ['left' => 1, 'stalled' => true] && is_dir("{$rwDir}/site/p03.html/in")
        && array_values(array_filter(scandir("{$rwDir}/site") ?: [], static fn (string $n): bool => str_starts_with($n, '.p0'))) === [],
        'a file not written whole: left as it was and set apart, the others written on in the same step; not finished, the version not noted: ' . json_encode([$first, $second, $rwFull->pending()]));
    // While it is stuck, a post's publishing writes what its time allows (here none) and leaves the rest, as
    // ever: the next step writes those, the stuck one aside (before, the request wrote every page, and the
    // step stopped at the stuck one first).
    $rwCron->run($rwApi2);
    $status = $rwPost($rwApi2, '20261212-dddd', '合成の四つ目の記事');
    $deferred = !str_contains($rwNews(), '合成の四つ目の記事') && in_array('page:news', $rwFull->pending()['left'] ?? [], true);
    $report = $rwFull->cronStep($rwApi2, '0.5.0', false);
    check($status === 200 && $deferred && str_contains($rwNews(), '合成の四つ目の記事') && ($rwFull->pending()['left'] ?? null) === [] && ($rwFull->pending()['stuck'] ?? null) === ['page:p03']
        && ($report['rewrite']['finished'] ?? null) === false, 'while one is stuck, a post\'s pages are left to the next step as ever, which writes them: ' . json_encode([$status, $deferred, $report, $rwFull->pending()]));
    removeTree("{$rwDir}/site/p03.html");
    $report = $rwFull->cronStep($rwApi2, '0.5.0', false);
    check(($report['rewrite']['finished'] ?? null) === true && ($report['rewrite']['stalled'] ?? null) === false && $rwFull->writtenBy() === '0.5.0' && $rwFull->progress() === null
        && str_contains((string) file_get_contents("{$rwDir}/site/p03.html"), '新しい p03'), 'written once it can be, it ends: ' . json_encode($report));

    // "@prepare" not written whole (the plugins' scripts and pictures, Google's files: what the pages
    // load): no page is written before it. It stays first, and the steps stop there until it is written.
    $rwPrep = new Rewrites($rwFile, $now);
    $rwPrep->startAll('0.6.0', $rwApi2->rebuildUnits());
    file_put_contents("{$rwDir}/site/p01.html", $rwOldPage('p01'));
    $prepFails = static fn (string $unit): array => $unit === '@prepare' ? ['failed' => [], 'unsaved' => ['_wge/plugins/synthetic.js']] : $rwApi2->rebuildUnit($unit);
    $a = $rwPrep->step($prepFails, 60.0);
    $b = $rwPrep->step($prepFails, 60.0);
    check(file_get_contents("{$rwDir}/site/p01.html") === $rwOldPage('p01') && ($rwPrep->pending()['left'][0] ?? null) === '@prepare' && ($a['finished'] ?? null) === false && ($b['finished'] ?? null) === false
        && ($b['stalled'] ?? null) === true && $rwPrep->writtenBy() === '0.5.0', '"@prepare" not written: no page written before it, it stays first: ' . json_encode([$a, $b, array_slice($rwPrep->pending()['left'] ?? [], 0, 3)]));
    $c = $rwPrep->step(static fn (string $unit): array => $rwApi2->rebuildUnit($unit), 60.0);
    check(($c['finished'] ?? null) === true && !str_contains((string) file_get_contents("{$rwDir}/site/p01.html"), 'OLD') && $rwPrep->writtenBy() === '0.6.0', 'written, the pages follow: ' . json_encode($c));

    // Where cron does not run but the editors' requests write what is left (the version running given), a
    // post's publishing too writes what its time allows (here two units) and leaves the rest: the requests
    // (GET /api/ping) write it, a few at a time (before, the request wrote every page, whatever their number).
    $rwV = new Rewrites($rwFile, $now, requestUnits: 2, version: '0.6.0');
    $rwApiV = $rwMake($rwV, ['cron' => $rwCron]);
    $clock += 20 * 60_000;
    $status = $rwPost($rwApiV, '20261213-eeee', '合成の五つ目の記事');
    $deferred = !str_contains($rwNews(), '合成の五つ目の記事') && in_array('page:news', $rwV->pending()['left'] ?? [], true);
    $pings = 0;
    while ($rwV->pending() !== null && $pings < 40) {
        $call($rwApiV, 'GET', '/api/ping');
        $pings++;
    }
    check($status === 200 && $deferred && $pings > 1 && str_contains($rwNews(), '合成の五つ目の記事') && $rwV->pending() === null, 'where cron does not run, a post\'s pages beyond its time are left to the editors\' requests, which write them: ' . json_encode([$status, $deferred, $pings]));
    $rwApiV = null;
    // A publish that cannot write its page's file whole answers so (the version is published; publishing again writes it).
    unlink("{$rwDir}/site/p04.html");
    mkdir("{$rwDir}/site/p04.html/in", 0775, true);
    $call($rwApi2, 'POST', '/api/pages/p04/draft', ['source' => "<Text>新しい p04 の二つ目</Text>\n", 'baseRevision' => 0]);
    [$status, $reply] = $call($rwApi2, 'POST', '/api/pages/p04/publish', ['revision' => 1]);
    check($status === 200 && ($reply['ok'] ?? null) === true && ($reply['unsaved'] ?? null) === ['p04.html'], 'a publish whose file is not written whole: done, and the answer says which: ' . json_encode($reply));
    removeTree("{$rwDir}/site/p04.html");
    $call($rwApi2, 'POST', '/api/pages/p04/draft', ['source' => "<Text>新しい p04 の三つ目</Text>\n", 'baseRevision' => 1]);
    [$status, $reply] = $call($rwApi2, 'POST', '/api/pages/p04/publish', ['revision' => 2]);
    check($status === 200 && !isset($reply['unsaved']) && str_contains((string) file_get_contents("{$rwDir}/site/p04.html"), '三つ目'), 'published again, written, and nothing said: ' . json_encode($reply));

    // A folder that is full (the site's folder on a small tmpfs, /small, where the run has one): a page is
    // never left empty or half written, the old file stays, and the rewrite is not said finished (nor the
    // version noted); it goes on once there is room again. Elsewhere (CI), not tried.
    if (is_dir('/small') && is_writable('/small')) {
        $fullDir = '/small/rewrite-' . bin2hex(random_bytes(3));
        $fullDb = PageStore::openDatabase('sqlite::memory:');
        $fullRw = new Rewrites("{$rwDir}/data3/" . Rewrites::FILE, $now);
        $fullApi = new Api(...['db' => $fullDb, 'siteDir' => $fullDir, 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/', 'site' => new Site('合成の祭', $schema), 'rewrites' => $fullRw]);
        $big = "<Section>\n" . str_repeat("  <Text>公開中の本文。この行は書き直しで消えてはいけません。</Text>\n", 300) . "</Section>\n";
        foreach (['top' => 'index.html', 'about' => 'about.html'] as $id => $path) {
            $call($fullApi, 'POST', "/api/pages/{$id}/load", ['initialSource' => $big, 'meta' => ['title' => $id, 'path' => $path]]);
            $call($fullApi, 'POST', "/api/pages/{$id}/publish", ['revision' => 0]);
        }
        clearstatcache();
        $fullSizes = static function () use ($fullDir): array {
            clearstatcache();
            return [(int) @filesize("{$fullDir}/index.html"), (int) @filesize("{$fullDir}/about.html")];
        };
        $before = $fullSizes();
        $fill = fopen('/small/filler-' . basename($fullDir), 'w');
        $chunk = str_repeat('x', 4096);
        while (@fwrite($fill, $chunk) === 4096) {
        }
        fclose($fill);
        $fullRw->markWritten('1.0.0');
        $report = $fullRw->cronStep($fullApi, '1.0.1', false);
        $hidden = array_values(array_filter(scandir($fullDir) ?: [], static fn (string $n): bool => $n[0] === '.' && $n !== '.' && $n !== '..'));
        check($before[0] > 10_000 && $fullSizes() === $before && ($report['rewrite']['finished'] ?? null) === false && ($report['rewrite']['stalled'] ?? null) === true && $fullRw->writtenBy() === '1.0.0' && $hidden === [],
            'the folder full: no page emptied, the old files stay, not finished, the version not noted, nothing left beside them: ' . json_encode([$before, $fullSizes(), $report, $hidden]));
        unlink('/small/filler-' . basename($fullDir));
        $report = $fullRw->cronStep($fullApi, '1.0.1', false);
        check(($report['rewrite']['finished'] ?? null) === true && $fullRw->writtenBy() === '1.0.1' && $fullSizes()[0] > 10_000, 'room again, the next run takes it up and ends: ' . json_encode($report));
        removeTree($fullDir);
        $fullApi = $fullDb = null;
    }

    // A site just set up, nothing published yet (here its kind not chosen: pages without a site), cron
    // never run: an editor's request writes nothing in the site's folder, only notes that this version
    // has nothing to write again; the kind then chosen (a site), the first publish is not refused by a
    // file there WGE did not note (before: style.css, written by the rewrite, made it 409 path-occupied).
    $newDir = $tmp . '/rewrite-new';
    @mkdir("{$newDir}/data", 0775, true);
    @mkdir("{$newDir}/site", 0775, true);
    $newDb = PageStore::openDatabase('sqlite::memory:');
    $newRw = new Rewrites("{$newDir}/data/" . Rewrites::FILE, $now, version: '0.7.0');
    $newOpen = static fn (array $more = []): Api => new Api(...['db' => $newDb, 'siteDir' => "{$newDir}/site", 'format' => $format, 'renderer' => $renderer, 'now' => $now,
        'siteUrl' => 'https://site.example/', 'cron' => new Cron($newDb, "{$newDir}/data", $now), 'rewrites' => $newRw] + $more);
    [$status] = $call($newOpen(), 'GET', '/api/ping');
    $written = array_values(array_diff(scandir("{$newDir}/site") ?: [], ['.', '..']));
    check($status === 200 && $written === [] && $newRw->writtenBy() === '0.7.0' && $newRw->pending() === null, 'nothing published yet: an editor\'s request writes nothing in the site\'s folder, and notes the version: ' . json_encode([$written, $newRw->writtenBy(), $newRw->pending()]));
    $newSite = $newOpen(['site' => new Site('合成の祭', $schema)]);
    $call($newSite, 'POST', '/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    [$status, $reply] = $call($newSite, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    check($status === 200 && is_file("{$newDir}/site/index.html"), 'the kind chosen after, the first publish goes through: ' . json_encode([$status, $reply['reason'] ?? null, $reply['path'] ?? null]));
    // A site of before (pages published, no rewrite.json: from a version before these notes) is written again, as ever.
    $oldDir = $tmp . '/rewrite-before';
    @mkdir("{$oldDir}/data", 0775, true);
    $oldDb = PageStore::openDatabase('sqlite::memory:');
    $oldRw = new Rewrites("{$oldDir}/data/" . Rewrites::FILE, $now, version: '0.7.0');
    $oldApi = new Api(...['db' => $oldDb, 'siteDir' => "{$oldDir}/site", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/',
        'site' => new Site('合成の祭', $schema), 'cron' => new Cron($oldDb, "{$oldDir}/data", $now), 'rewrites' => $oldRw]);
    $call($oldApi, 'POST', '/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $call($oldApi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    @unlink("{$oldDir}/data/" . Rewrites::FILE);
    file_put_contents("{$oldDir}/site/index.html", $rwOld);
    $call($oldApi, 'GET', '/api/ping');
    check(!is_file("{$oldDir}/data/" . Rewrites::FILE) ? false : ($oldRw->writtenBy() === '0.7.0' && str_contains((string) file_get_contents("{$oldDir}/site/index.html"), 'トップ')),
        'pages published and no rewrite.json (a site of before): written again, as ever');
    // With the entry's outbox (operations.md §1.2.1, #386): the same, once the ping's answer is out. A site of
    // before (no rewrite.json): nothing written while the ping answers, the work left for after it, and the
    // pings' work ends with the version noted. An update's queue with nothing left in it (no unit this version
    // reads: put there by hand, or of a shape this version does not make) is ended there too, as before
    // (Rewrites::requestDue says yes; the review of #385/#386, low 1).
    $obDir = $tmp . '/rewrite-outbox';
    @mkdir("{$obDir}/data", 0775, true);
    $obDb = PageStore::openDatabase('sqlite::memory:');
    $obFile = "{$obDir}/data/" . Rewrites::FILE;
    $obRw = new Rewrites($obFile, $now, requestUnits: 3, version: '0.7.0');
    $obOut = new Outbox();
    $obApi = new Api(...['db' => $obDb, 'siteDir' => "{$obDir}/site", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/',
        'site' => new Site('合成の祭', $schema), 'cron' => new Cron($obDb, "{$obDir}/data", $now), 'rewrites' => $obRw, 'outbox' => $obOut]);
    $call($obApi, 'POST', '/api/pages/top/load', ['initialSource' => "<Text>トップ</Text>\n", 'meta' => ['title' => 'トップ', 'path' => 'index.html']]);
    $call($obApi, 'POST', '/api/pages/top/publish', ['revision' => 0]);
    $obOut->run();
    @unlink($obFile);
    file_put_contents("{$obDir}/site/index.html", $rwOld);
    [$status] = $call($obApi, 'GET', '/api/ping');
    $obQueued = $obOut->count();
    $obUntouched = file_get_contents("{$obDir}/site/index.html") === $rwOld && $obRw->writtenBy() !== '0.7.0';
    $obOut->run();
    $obPings = 1;
    while ($obRw->writtenBy() !== '0.7.0' && $obPings < 20) {
        $call($obApi, 'GET', '/api/ping');
        $obOut->run();
        $obPings++;
    }
    check($status === 200 && $obQueued === 1 && $obUntouched && $obRw->writtenBy() === '0.7.0' && $obRw->pending() === null && str_contains((string) file_get_contents("{$obDir}/site/index.html"), 'トップ'),
        'with an outbox, a site of before: nothing written while the ping answers, written after it, the version noted: ' . json_encode([$obQueued, $obUntouched, $obPings, $obRw->writtenBy()]));
    file_put_contents($obFile, json_encode(['v' => 1, 'writtenBy' => '0.6.0', 'queue' => ['why' => 'update', 'version' => '0.7.0', 'since' => 1, 'written' => 0, 'pages' => 0, 'left' => ['nosuch unit'], 'stuck' => [], 'failed' => []]]));
    $call($obApi, 'GET', '/api/ping');
    $obQueued = $obOut->count();
    $obOut->run();
    check($obQueued === 1 && $obRw->writtenBy() === '0.7.0' && $obRw->pending() === null,
        'with an outbox, an update\'s queue with nothing readable left: the ping\'s work ends it, the version noted: ' . json_encode([$obQueued, $obRw->writtenBy(), $obRw->pending()]));
    // A step's time where the installer found the server's max_execution_time short (installer.md §16,
    // site.md §3.2): two thirds of it at most; without a record it can read, the fixed seconds.
    $rwLimits = "{$rwDir}/limits";
    @mkdir($rwLimits, 0700, true);
    $rwSeconds = static function (?string $record, float $request = Rewrites::REQUEST_SECONDS) use ($rwLimits, $now): ?array {
        if (!method_exists(Rewrites::class, 'cronSeconds')) {
            return null;
        }
        $file = "{$rwLimits}/" . bin2hex(random_bytes(4)) . '.json';
        if ($record !== null) {
            file_put_contents($file, $record);
        }
        $rw = new Rewrites("{$rwLimits}/" . Rewrites::FILE, $now, requestSeconds: $request, limits: $file);
        return [$rw->cronSeconds(), $rw->requestSeconds()];
    };
    // (A record of this PHP's sapi: one of another, the web's read by the command line's cron, is not gone by.)
    $rwRecord = static fn (mixed $limit, int $v = 1, string $sapi = PHP_SAPI, mixed $extend = true): string => json_encode(['v' => $v, 'at' => 1, 'php' => '8.3.0', 'sapi' => $sapi, 'time' => ['limit' => $limit, 'extend' => $extend], 'memory' => ['limit' => 1, 'raise' => false]]) . "\n";
    check(defined(Rewrites::class . '::LIMITS_FILE') && $rwSeconds(null) === [20.0, 3.0] && $rwSeconds($rwRecord(30)) === [20.0, 3.0] && $rwSeconds($rwRecord(0)) === [20.0, 3.0],
        'the limits file: none, 30 s (the usual) or 0 (none): the fixed 20 s and 3 s: ' . json_encode([$rwSeconds(null), $rwSeconds($rwRecord(30))]));
    check($rwSeconds($rwRecord(9)) === [6.0, 3.0] && $rwSeconds($rwRecord(3)) === [2.0, 2.0] && $rwSeconds($rwRecord(9), 0.0) === [6.0, 0.0],
        'a short max_execution_time: two thirds of it at most (9 s: 6 and 3; 3 s: 2 and 2; a request of none stays none): ' . json_encode([$rwSeconds($rwRecord(9)), $rwSeconds($rwRecord(3))]));
    $rwOdd = ['version 2' => $rwRecord(9, 2), 'broken' => '{"v":1,"time":', 'a string' => $rwRecord('9'), 'below 0' => $rwRecord(-5), 'a float' => $rwRecord(9.5), 'not JSON' => 'nine'];
    $rwOddSeen = array_filter(array_map($rwSeconds, $rwOdd), static fn (?array $s): bool => $s !== [20.0, 3.0]);
    check($rwOddSeen === [], 'a limits file this version cannot read: the fixed seconds: ' . json_encode($rwOddSeen));
    // The record of another PHP (the installer measured the web's; cron runs on the command line, whose
    // max_execution_time is usually none): not gone by for the time (installer.md §16.1, 2026-12-13).
    check($rwSeconds($rwRecord(9, 1, PHP_SAPI === 'cli' ? 'apache2handler' : 'cli')) === [20.0, 3.0] && $rwSeconds($rwRecord(9, 1, '')) === [20.0, 3.0],
        'a record of another sapi (the web\'s read by the command line): the fixed seconds');
    // One reading of the record (Limits), for the steps and for the long ways that cannot extend their
    // time (set_time_limit(0) refused): cutShort() is the seconds they are cut at, when short.
    $limitsOf = static function (?string $record, ?string $sapi = null) use ($rwLimits): ?Limits {
        if (!class_exists(Limits::class)) {
            return null;
        }
        $file = "{$rwLimits}/" . bin2hex(random_bytes(4)) . '.json';
        if ($record !== null) {
            file_put_contents($file, $record);
        }
        return $sapi === null ? new Limits($file) : new Limits($file, $sapi);
    };
    $limitsSeen = static fn (?Limits $l): ?array => $l === null ? null : [$l->seconds(), $l->cutShort()];
    check(class_exists(Limits::class) && Limits::FILE === Rewrites::LIMITS_FILE
        && $limitsSeen($limitsOf($rwRecord(30, 1, PHP_SAPI, false))) === [30, 30]
        && $limitsSeen($limitsOf($rwRecord(30))) === [30, null]
        && $limitsSeen($limitsOf($rwRecord(Limits::SHORT, 1, PHP_SAPI, false))) === [Limits::SHORT, null]
        && $limitsSeen($limitsOf($rwRecord(Limits::SHORT - 1, 1, PHP_SAPI, false))) === [Limits::SHORT - 1, Limits::SHORT - 1]
        && $limitsSeen($limitsOf($rwRecord(30, 1, PHP_SAPI, 'no'))) === [30, null]
        && $limitsSeen($limitsOf($rwRecord(30, 1, 'apache2handler', false), 'cli')) === [null, null]
        && $limitsSeen($limitsOf($rwRecord(30, 1, 'apache2handler', false), 'apache2handler')) === [30, 30]
        && $limitsSeen($limitsOf(null)) === [null, null] && $limitsSeen(new Limits(null)) === [null, null],
        'Limits: the seconds of this PHP\'s record; cut short where it could not extend them and they are under ' . (class_exists(Limits::class) ? Limits::SHORT : '?') . ' s');
    $limitsOddSeen = class_exists(Limits::class) ? array_filter(array_map(static fn (string $r): ?array => $limitsSeen($limitsOf($r)), $rwOdd + ['a float, not extended' => $rwRecord(9.5, 1, PHP_SAPI, false)]), static fn (?array $s): bool => $s !== [null, null]) : null;
    check($limitsOddSeen === [], 'Limits: a record this version cannot read is none: ' . json_encode($limitsOddSeen));
    if (class_exists(Limits::class)) {
        file_put_contents("{$rwLimits}/given.json", $rwRecord(9));
        $rwGiven = new Rewrites("{$rwLimits}/" . Rewrites::FILE, $now, limits: new Limits("{$rwLimits}/given.json"));
        check([$rwGiven->cronSeconds(), $rwGiven->requestSeconds()] === [6.0, 3.0], 'Rewrites given a Limits: the same seconds');
    }
    // The record's memory is not gone by (the share is of the PHP running: cron's may differ): a record
    // of 1 byte writes all the same.
    if (method_exists(Rewrites::class, 'cronSeconds')) {
        file_put_contents("{$rwLimits}/tiny.json", $rwRecord(30));
        $rwTiny = new Rewrites("{$rwLimits}/" . Rewrites::FILE, $now, limits: "{$rwLimits}/tiny.json");
        $rwTiny->startAll('0.9.0', ['page:a', 'page:b']);
        $rwTinyReport = $rwTiny->step(static fn (string $unit): array => [], 60.0, 1);
        check(($rwTinyReport['written'] ?? null) === 1, 'a record of a small memory_limit does not stop a step (the running PHP\'s is gone by): ' . json_encode($rwTinyReport));
    }
    $newSite = $newDb = $oldApi = $oldDb = null;
    $rwApi = $rwApi2 = $rwApi3 = $rwPApi = $rwDb = null;
}

// ------------------------------------------------- part 12b: the limits measured again after setting up
// (installer.md §16.1, 2026-12-13): the same measure as tools/diagnose.php's wge_measure_limits (the
// installer's), written for the PHP that measured: the web's in php-limits.json, the command line's
// (cron's) in php-limits-cli.json; read back at once. And the record's memory.raise, for the import.
$lmDir = $tmp . '/limits-again';
@mkdir($lmDir, 0700, true);
$lmHas = class_exists(Limits::class) && method_exists(Limits::class, 'measure') && method_exists(Limits::class, 'measureAgain') && defined(Limits::class . '::CLI_FILE');
check($lmHas, 'Limits measures again (measure, measureAgain, CLI_FILE)');
// A PHP of its own for each measure (measuring moves the time limit), with the settings given.
$lmRun = static function (string $code, array $ini): ?array {
    $args = [PHP_BINARY];
    foreach ($ini as $k => $v) {
        array_push($args, '-d', "{$k}={$v}");
    }
    array_push($args, '-r', $code);
    $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    proc_close($proc);
    $reply = json_decode($out, true);
    return is_array($reply) ? $reply : ['out' => $out, 'err' => $err];
};
$lmLoad = implode(' ', array_map(static fn (string $f): string => 'require ' . var_export($f, true) . ';', [__DIR__ . '/../source/php/SourceFormat.php', __DIR__ . '/../source/php/Renderer.php', __DIR__ . '/PageStore.php', __DIR__ . '/Api.php']));
if ($lmHas) {
    check(Limits::CLI_FILE === 'php-limits-cli.json' && Limits::fileFor('cli') === Limits::CLI_FILE && Limits::fileFor('apache2handler') === Limits::FILE && Limits::fileFor('fpm-fcgi') === Limits::FILE
        && Limits::in($lmDir, 'cli') == new Limits("{$lmDir}/" . Limits::CLI_FILE, 'cli') && Limits::in($lmDir, 'fpm-fcgi') == new Limits("{$lmDir}/" . Limits::FILE, 'fpm-fcgi'),
        'the command line\'s record in a file of its own beside the web\'s (cron is the command line\'s PHP)');
    $theirs = 'define("WGE_DIAGNOSE", true); require ' . var_export(dirname(__DIR__, 2) . '/tools/diagnose.php', true) . '; echo json_encode(wge_measure_limits());';
    $ours = $lmLoad . ' echo json_encode(\WebGenEngine\Server\Limits::measure());';
    $lmSeen = [];
    foreach (['small' => ['memory_limit' => '64M', 'max_execution_time' => '30'], 'none' => ['memory_limit' => '-1', 'max_execution_time' => '0'], 'large' => ['memory_limit' => '512M', 'max_execution_time' => '9'],
        'turned off' => ['memory_limit' => '64M', 'max_execution_time' => '30', 'disable_functions' => 'ini_set,set_time_limit']] as $what => $ini) {
        $lmSeen[$what] = [$lmRun($ours, $ini), $lmRun($theirs, $ini)];
        check(isset($lmSeen[$what][0]['time']) && $lmSeen[$what][0] === $lmSeen[$what][1], "the same measure as tools/diagnose.php's ({$what}): " . json_encode($lmSeen[$what]));
    }
    check(($lmSeen['small'][0] ?? null) === ['time' => ['limit' => 30, 'extend' => true, 'after' => 60], 'memory' => ['limit' => 64 * 1024 * 1024, 'raise' => true]]
        && ($lmSeen['turned off'][0] ?? null) === ['time' => ['limit' => 30, 'extend' => false, 'after' => 30], 'memory' => ['limit' => 64 * 1024 * 1024, 'raise' => false]]
        && ($lmSeen['none'][0]['memory'] ?? null) === ['limit' => -1, 'raise' => null],
        'what it says: the time before and whether it could be made 60 s; the memory and whether 256M could be had (none tried at -1): ' . json_encode(array_map(static fn (array $two): mixed => $two[0], $lmSeen)));
    // Written whole as the installer writes it, for the PHP named, and read again at once (the record
    // read before is forgotten). The limits as they were afterwards (the time's too, unlike diagnose's).
    $lmFile = "{$lmDir}/" . Limits::FILE;
    file_put_contents($lmFile, json_encode(['v' => 1, 'at' => 1, 'php' => '8.3.0', 'sapi' => 'apache2handler', 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]));
    $lm = new Limits($lmFile, 'apache2handler');
    $lmBefore = [$lm->cutShort(), ini_get('max_execution_time'), ini_get('memory_limit')];
    $lmSaved = $lm->measureAgain(1_765_000_000_000);
    $lmRecord = json_decode((string) @file_get_contents($lmFile), true);
    clearstatcache();
    check($lmBefore[0] === 30 && is_array($lmSaved) && is_array($lmRecord) && array_keys($lmRecord) === ['v', 'at', 'php', 'sapi', 'time', 'memory'] && $lmRecord['v'] === 1 && $lmRecord['at'] === 1_765_000_000_000 && $lmRecord['sapi'] === 'apache2handler' && $lmRecord['php'] === PHP_VERSION
        && array_keys($lmRecord['time']) === ['limit', 'extend'] && is_int($lmRecord['time']['limit']) && is_bool($lmRecord['time']['extend']) && array_keys($lmRecord['memory']) === ['limit', 'raise'] && is_int($lmRecord['memory']['limit'])
        && (fileperms($lmFile) & 0777) === 0600 && glob("{$lmDir}/*") === [$lmFile],
        'measured again: written whole as the installer writes it, its owner\'s alone, nothing left beside it: ' . json_encode($lmRecord));
    check($lm->cutShort() === null && $lm->seconds() === ($lmRecord['time']['limit'] >= 1 ? $lmRecord['time']['limit'] : null) && $lmSaved === $lm->record(),
        'read again at once: the short limit of before is gone; the answer is the record as read: ' . json_encode($lmSaved));
    check([ini_get('max_execution_time'), ini_get('memory_limit')] === array_slice($lmBefore, 1), 'the time limit and the memory limit as they were before measuring');
    // Written as an import in steps writes its files (ImportSteps::write; the review of #319): the file
    // beside made its owner's alone (umask 0077), never another's to read before its chmod (umask 022).
    @mkdir("{$lmDir}/aside", 0700);
    $lmAside = $lmRun('namespace WebGenEngine\Server { function chmod(string $f, int $m): bool { $GLOBALS["made"][] = fileperms($f) & 0777; return \chmod($f, $m); } } namespace { ' . $lmLoad
        . ' umask(022); $saved = (new \WebGenEngine\Server\Limits(' . var_export("{$lmDir}/aside/" . Limits::FILE, true) . ', "cli"))->measureAgain(1); echo json_encode([is_array($saved), $GLOBALS["made"] ?? null, umask()]); }', []);
    check($lmAside === [true, [0600], 022], 'the file beside, as made: its owner\'s alone, umask as it was after: ' . json_encode($lmAside));
    check((new Limits(null))->measureAgain(1) === null && (new Limits("{$lmDir}/none/" . Limits::FILE))->measureAgain(1) === null && !is_dir("{$lmDir}/none"), 'nowhere to write it: none, nothing made');
    check((new Limits(null))->record() === null && (new Limits($lmFile, 'cli'))->record() === null, 'no record, or another PHP\'s: none');
    // memory.raise (installer.md §16.1, 2026-12-13): where 256M could be had, the import asks for it;
    // where it could not and the limit is small, it is said (memoryLow).
    $lmCli = "{$lmDir}/" . Limits::CLI_FILE;
    $lmMemory = static function (?bool $raise, string $memory) use ($lmRun, $lmLoad, $lmCli): ?array {
        file_put_contents($lmCli, json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => 'cli', 'time' => ['limit' => 0, 'extend' => true], 'memory' => ['limit' => 1, 'raise' => $raise]]));
        return $lmRun($lmLoad . ' $l = new \WebGenEngine\Server\Limits(' . var_export($lmCli, true) . ', "cli"); $low = $l->memoryLow(); $raised = $l->raiseMemory(); echo json_encode([$raised, ini_get("memory_limit"), $low, $l->memoryLow()]);', ['memory_limit' => $memory]);
    };
    check($lmMemory(true, '64M') === [true, '256M', null, null], 'it could be raised: raised to 256M before the work, nothing said: ' . json_encode($lmMemory(true, '64M')));
    check($lmMemory(false, '64M') === [false, '64M', 64 * 1024 * 1024, 64 * 1024 * 1024], 'it could not: left as it is, and said while under ' . (defined(Limits::class . '::MEMORY_LOW') ? Limits::MEMORY_LOW : '?') . ' bytes: ' . json_encode($lmMemory(false, '64M')));
    check($lmMemory(false, '128M') === [false, '128M', null, null] && $lmMemory(null, '64M') === [false, '64M', null, null] && $lmMemory(true, '-1') === [false, '-1', null, null] && $lmMemory(true, '512M') === [false, '512M', null, null],
        'not small, not known, no limit, or above 256M already: nothing done or said');
    @unlink($lmCli);
}

// ------------------------------------------------- part 13: the day's backup when the editor opens, cron stopped
// (operations.md §3.2, requirements §3.3 "管理画面を開いたときにまとめて処理する"). Where cron has stopped or
// never ran, opening the editor (GET /api/ping) takes the day's backup as a cron run would: once a day,
// never two at once (the backups' lock), looked for at most once an hour, never again that day after a
// try that was cut off (a request the server stopped), and never in the editor's way (a failure logged).
$clock = $noon;
$opened = static function (string $name, bool $daily = true, ?Outbox $outbox = null) use ($tmp, $format, $renderer, $now): array {
    $data = "{$tmp}/{$name}-data";
    mkdir($data, 0775, true);
    $db = TestDb::open('sqlite:' . $data . '/wge.sqlite');
    $cron = new Cron($db, $data, $now);
    $backups = new Backups($db, $data, "{$tmp}/{$name}-site", now: $now, deny: Htaccess::denyAll(), daily: $daily);
    $api = new Api(...['db' => $db, 'siteDir' => "{$tmp}/{$name}-site", 'format' => $format, 'renderer' => $renderer, 'now' => $now, 'siteUrl' => 'https://site.example/', 'schedules' => new Schedules($db), 'backups' => $backups, 'cron' => $cron] + ($outbox !== null ? ['outbox' => $outbox] : []));
    return [$db, $api, $backups, $cron, $data];
};
$autosOf = static fn (Backups $b): array => array_values(array_filter($b->list(), static fn (array $x): bool => $x['kind'] === 'auto'));
[$odb, $oapi, $ob, $ocron, $odata] = $opened('opened');
$call($oapi, 'POST', '/api/pages/top/load', ['initialSource' => $page('開いたとき')]);
$ocron->run($oapi);
[$status] = $call($oapi, 'GET', '/api/ping');
check($status === 200 && $autosOf($ob) === [], 'cron runs: opening the editor takes no backup (cron takes it)');
$clock += Cron::STALE_MS + 60_000;
[$status] = $call($oapi, 'GET', '/api/ping');
$autos = $autosOf($ob);
check($status === 200 && count($autos) === 1 && $autos[0]['complete'] === true, 'cron stopped: opening the editor takes the day\'s backup: ' . json_encode($autos));
$clock += 2 * 3_600_000;
$call($oapi, 'GET', '/api/ping');
check(count($autosOf($ob)) === 1, 'the same day, no second one');
// The next day, another holding the lock (taking or restoring one): none taken, the ping as ever; the next ping takes it.
$clock += 86_400_000;
$held = $ob->lock();
[$status] = $call($oapi, 'GET', '/api/ping');
$ob->unlock($held);
$busy = count($autosOf($ob));
$call($oapi, 'GET', '/api/ping');
check($status === 200 && $busy === 1 && count($autosOf($ob)) === 2, 'while another holds the lock, none taken and the ping answers as ever; once it is let go, the next opening takes it');
// A try that was cut off (the server stopped the request while it copied): none tried again that day, the next day one.
$clock += 86_400_000;
$local = (new DateTimeImmutable('@' . intdiv($clock, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
file_put_contents($odata . '/backups/.opened.json', json_encode(['at' => $clock - 2 * 3_600_000, 'day' => $local, 'state' => 'taking']));
$call($oapi, 'GET', '/api/ping');
$cutOff = count($autosOf($ob));
$clock += 86_400_000;
$call($oapi, 'GET', '/api/ping');
check($cutOff === 2 && count($autosOf($ob)) === 3, 'after a try cut off that day, none tried again until the next day');
// Looked for at most once an hour: a look ten minutes ago (the day before), none tried now; an hour on, taken.
$clock += 86_400_000;
file_put_contents($odata . '/backups/.opened.json', json_encode(['at' => $clock - 10 * 60_000, 'day' => '2000-01-01', 'state' => 'done']));
$call($oapi, 'GET', '/api/ping');
$withinHour = count($autosOf($ob));
$clock += 60 * 60_000;
$call($oapi, 'GET', '/api/ping');
check($withinHour === 3 && count($autosOf($ob)) === 4, 'looked for at most once an hour');
// Daily backups off (settings: backups false): none on opening either.
[$ndb, $napi, $nb] = $opened('opened-off', false);
$clock += Cron::STALE_MS + 60_000;
$call($napi, 'GET', '/api/ping');
check($nb->list() === [], 'daily backups off: none taken on opening');
// One that cannot be taken (the lock's file cannot be opened): logged, the ping answers as ever.
[$fdb, $fapi, $fb, , $fdata] = $opened('opened-fails');
mkdir($fdata . '/backups/.lock', 0775, true);
[$status, $reply] = $call($fapi, 'GET', '/api/ping');
check($status === 200 && ($reply['ok'] ?? null) === true, 'a backup that cannot be taken on opening never stops the editor');
check(defined(Backups::class . '::OPEN_BUDGET_MS') && constant(Backups::class . '::OPEN_BUDGET_MS') <= 5_000,'on opening, the pictures are copied for 5 s at most (the request\'s own time is bounded; the rest for the next time)');
// The review of #223 (2026-12-12). A try the server cut off (killed while it copied the database: a
// .partial without progress.json, the note still "taking" and naming it): the next opening takes that
// copy away before it tries again (prune lets an unfinished one go only a day on, and is never reached
// when the try is cut off again: one more such copy a day, kept for ever).
$dayOf = static fn (int $ms): string => (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
$cutNote = static fn (string $data, array $note) => (is_dir("{$data}/backups") || mkdir("{$data}/backups", 0775, true)) && file_put_contents("{$data}/backups/.opened.json", json_encode($note)) !== false;
$cutCopy = static function (string $data, int $at): string {
    $id = gmdate('Ymd-His', intdiv($at, 1000)) . '-auto';
    mkdir("{$data}/backups/{$id}.partial/data", 0775, true);
    file_put_contents("{$data}/backups/{$id}.partial/wge.sqlite", str_repeat('x', 4096));
    return $id;
};
[$cdb, $capi, $cb, , $cdata] = $opened('opened-cut');
$cutId = $cutCopy($cdata, $clock - 86_400_000);
$cutNote($cdata, ['at' => $clock - 86_400_000, 'day' => $dayOf($clock - 86_400_000), 'state' => 'taking', 'cut' => 0, 'id' => $cutId]);
$call($capi, 'GET', '/api/ping');
$autos = $autosOf($cb);
check(!file_exists("{$cdata}/backups/{$cutId}.partial") && count($autos) === 1 && $autos[0]['complete'] === true, 'the copy of a try cut off (named in the note) goes at the next opening, and the day\'s is taken: ' . json_encode($autos));
// The same day, cron back: the broken copy is not the day's backup (hasToday counts the finished ones and those going on).
[$hdb, $hapi, $hb, , $hdata] = $opened('opened-cron-back');
mkdir("{$hdata}/backups", 0775, true);
$cutCopy($hdata, $clock - 60_000);
$hb->cronStep();
$done = array_values(array_filter($autosOf($hb), static fn (array $b): bool => $b['complete']));
check(count($done) === 1 && $dayOf($done[0]['at']) === $dayOf($clock), 'cron back the same day as a try cut off: the day\'s backup is taken (the broken copy is not it)');
// Cut off day after day: two in a row, tried again; three in a row, none tried on opening (the security
// screen says so) until a backup is made another way (cron back, or one taken by hand).
[$tdb, $tapi, $tb] = $opened('opened-cut-twice');
$cutNote("{$tmp}/opened-cut-twice-data", ['at' => $clock - 86_400_000, 'day' => $dayOf($clock - 86_400_000), 'state' => 'taking', 'cut' => 1]);
$call($tapi, 'GET', '/api/ping');
check(count($autosOf($tb)) === 1, 'two tries cut off in a row: tried again');
[$gdb, $gapi, $gb, , $gdata] = $opened('opened-giveup');
$cutNote($gdata, ['at' => $clock - 86_400_000, 'day' => $dayOf($clock - 86_400_000), 'state' => 'taking', 'cut' => 2]);
$call($gapi, 'GET', '/api/ping');
$clock += 86_400_000;
$call($gapi, 'GET', '/api/ping');
$stopped = method_exists($gb, 'openedCutOff') ? $gb->openedCutOff() : null;
check($autosOf($gb) === [] && $stopped === 3, 'three tries cut off in a row: none tried on opening, a day on either (' . json_encode($stopped) . ')');
$held = $gb->lock();
$gb->take('manual');
$gb->unlock($held);
$clock += 86_400_000;
$call($gapi, 'GET', '/api/ping');
check(count($autosOf($gb)) === 1 && (method_exists($gb, 'openedCutOff') ? $gb->openedCutOff() : 'none') === null, 'once one is taken by hand, tried again on opening');
// The note not writable (a folder there, as a full disk or another owner would): none tried, since
// without it the hour's guard is lost (the review: 50 tries in 50 minutes).
[$udb, $uapi, $ub, , $udata] = $opened('opened-unwritable');
mkdir("{$udata}/backups/.opened.json", 0775, true);
$call($uapi, 'GET', '/api/ping');
check($autosOf($ub) === [], 'the note cannot be written: none tried');
// A note whose time is ahead (the clock set back since): taken as none.
[$adb, $aapi, $ab, , $adata] = $opened('opened-ahead');
$cutNote($adata, ['at' => $clock + 2 * 86_400_000, 'day' => $dayOf($clock + 2 * 86_400_000), 'state' => 'done', 'cut' => 0]);
$call($aapi, 'GET', '/api/ping');
check(count($autosOf($ab)) === 1, 'a note whose time is ahead is not waited for');
// The note a link (to the operator's theme.json, say): neither written nor read through; none tried.
[$ldb, $lapi, $lb, , $ldata] = $opened('opened-link');
mkdir("{$ldata}/backups", 0775, true);
file_put_contents("{$ldata}/theme.json", '{"poc":"the operator theme"}');
if (@symlink('../theme.json', "{$ldata}/backups/.opened.json")) {
    $call($lapi, 'GET', '/api/ping');
    check(file_get_contents("{$ldata}/theme.json") === '{"poc":"the operator theme"}' && is_link("{$ldata}/backups/.opened.json"), 'a note that is a link is never written through');
}
// With the entry's outbox (what waits for the answer to be out, mail.md §22.3), the backup is taken once
// the answer is out, so that a long copy never turns the ping into the server's error (502, 504): the
// editor would take that for no API and keep the pages in the browser. Queued only when there is
// something to do (else the answer as it always was).
$afterOut = new Outbox();
try {
    [$qdb, $qapi, $qb] = $opened('opened-after', true, $afterOut);
} catch (\Error $e) {
    $qapi = null;
}
check($qapi !== null, 'Api takes the entry\'s outbox');
if ($qapi !== null) {
    [$status] = $call($qapi, 'GET', '/api/ping');
    $before = count($autosOf($qb));
    $queued = $afterOut->count();
    $afterOut->run();
    $after = count($autosOf($qb));
    $call($qapi, 'GET', '/api/ping');
    check($status === 200 && $before === 0 && $queued === 1 && $after === 1 && $afterOut->count() === 0, 'with an outbox, the ping answers first and the backup is taken after; nothing queued when nothing is to do');
}

// With the entry's outbox, all of the catching up once the answer is out (operations.md §1.2.1, #386): the
// page whose time has come is published after the ping answered, once; the guard (the editions' lock and
// the site's place, edition-rename.md §9.7) is asked then, not while the ping is answered, and let go after
// the work; cron's state is looked at again then. Nothing due: nothing left for after (the answer as ever).
$cuOut = new Outbox();
[$cudb, $cuapi, , $cucron] = $opened('catch-up-after', false, $cuOut);
$cuGuard = ['asked' => 0, 'released' => 0, 'held' => false];
$cuapi->guardCatchUp(static function () use (&$cuGuard): ?\Closure {
    $cuGuard['asked']++;
    $cuGuard['held'] = true;
    return static function () use (&$cuGuard): void {
        $cuGuard['held'] = false;
        $cuGuard['released']++;
    };
});
$cuSite = "{$tmp}/catch-up-after-site";
$cuLocal = static fn (int $ms): string => (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i');
$call($cuapi, 'POST', '/api/pages/later/load', ['initialSource' => $page('あとで公開')]);
[$status] = $call($cuapi, 'POST', '/api/pages/later/schedule', ['revision' => 0, 'at' => $cuLocal($clock + 3_600_000)]);
[$status2] = $call($cuapi, 'GET', '/api/ping');
check($status === 200 && $status2 === 200 && $cuOut->count() === 0 && $cuGuard['asked'] === 0, 'not due yet: the ping leaves nothing for after its answer, and asks no guard');
$clock += 2 * 3_600_000;
[$status, $reply] = $call($cuapi, 'GET', '/api/ping');
$cuQueued = $cuOut->count();
$cuBefore = is_file("{$cuSite}/later/index.html");
$cuAskedBefore = $cuGuard['asked'];
$cuOut->run();
check($status === 200 && ($reply['ok'] ?? null) === true && $cuQueued === 1 && !$cuBefore && $cuAskedBefore === 0,
    'its time come, cron never ran: the ping answers before it is published, the work left for after (one job), the guard not asked yet: ' . json_encode([$status, $cuQueued, $cuBefore, $cuAskedBefore]));
check(str_contains((string) @file_get_contents("{$cuSite}/later/index.html"), 'あとで公開') && $cuGuard['asked'] === 1 && $cuGuard['released'] === 1 && !$cuGuard['held'],
    'once the answer is out: published, the guard asked once then and let go after: ' . json_encode($cuGuard));
$call($cuapi, 'GET', '/api/ping');
check($cuOut->count() === 0 && $cuGuard['asked'] === 1, 'published: the next ping leaves nothing for after');
// Due when the ping answered, cron run since (before the work): the work does nothing, not even the guard.
$call($cuapi, 'POST', '/api/pages/later2/load', ['initialSource' => $page('あとで公開 2')]);
$call($cuapi, 'POST', '/api/pages/later2/schedule', ['revision' => 0, 'at' => $cuLocal($clock + 3_600_000)]);
$clock += 2 * 3_600_000;
$call($cuapi, 'GET', '/api/ping');
$cuQueued = $cuOut->count();
$cudb->exec("CREATE TABLE IF NOT EXISTS cron_runs (started_at INTEGER NOT NULL, finished_at INTEGER, sapi TEXT NOT NULL, php TEXT NOT NULL, php_version TEXT NOT NULL, report TEXT NOT NULL DEFAULT '{}')");
$cudb->exec("INSERT INTO cron_runs (started_at, finished_at, sapi, php, php_version) VALUES ({$clock}, {$clock}, 'cli', 'php', '8.3')");
$cuOut->run();
check($cuQueued === 1 && !is_file("{$cuSite}/later2/index.html") && $cuGuard['asked'] === 1, 'cron ran between the answer and the work: the work leaves it to cron (cron\'s state looked at again), no guard asked');
// The guard refusing then (the lock held, the site moved since the request opened it): nothing published; the next ping's work does it.
$cudb->exec('DELETE FROM cron_runs');
$cuRefuse = true;
$cuapi->guardCatchUp(static function () use (&$cuRefuse, &$cuGuard): ?\Closure {
    $cuGuard['asked']++;
    return $cuRefuse ? null : static function () use (&$cuGuard): void {
        $cuGuard['released']++;
    };
});
$call($cuapi, 'GET', '/api/ping');
$cuOut->run();
$cuRefused = is_file("{$cuSite}/later2/index.html");
$cuRefuse = false;
$call($cuapi, 'GET', '/api/ping');
$cuOut->run();
check(!$cuRefused && str_contains((string) @file_get_contents("{$cuSite}/later2/index.html"), 'あとで公開 2') && $cuGuard['asked'] === 3 && $cuGuard['released'] === 2,
    'the guard refusing when the work runs: nothing published; the next ping\'s work publishes it: ' . json_encode($cuGuard));
// The time after the answer counts the work's (Outbox::limit): the notices' alone would cut the rewrite and the backup off.
require_once __DIR__ . '/Mail.php';
require_once __DIR__ . '/Notices.php';
$cuLimit = new Outbox();
$cuLimit->add(static function (): void {
}, 20);
check($cuLimit->limit(null) === Outbox::seconds(null) + 20 && (new Outbox())->limit(null) === Outbox::seconds(null), 'the time after the answer: the notices\' and the longer work\'s: ' . $cuLimit->limit(null));
// The notices are sent before the longer work, whatever order they were put in (a notice never held behind it).
$cuOrder = [];
$cuSeq = new Outbox();
$cuSeq->add(static function () use (&$cuOrder): void {
    $cuOrder[] = 'work';
}, 20);
$cuSeq->add(static function () use (&$cuOrder): void {
    $cuOrder[] = 'notice';
});
$cuSeq->run();
check($cuOrder === ['notice', 'work'], 'the notices first, the longer work after: ' . json_encode($cuOrder));
$cudb = $cuapi = $cucron = null;
$odb = $oapi = $ob = $ocron = $ndb = $napi = $nb = $fdb = $fapi = $fb = null;
$cdb = $capi = $cb = $hdb = $hapi = $hb = $tdb = $tapi = $tb = $gdb = $gapi = $gb = $udb = $uapi = $ub = $adb = $aapi = $ab = $ldb = $lapi = $lb = $qdb = $qapi = $qb = null;

// ------------------------------------------------- part 14: a backup taken out from the screen (C19, operations.md §3.3)
// Admins only, having confirmed who they are again; a ticket of one use, for a minute, for the session
// that asked; the zip written as it is sent (Zip::stream): the backup's folder as it is, the pictures
// it names and a README; said in the record of changes, and told by e-mail to every admin.
require_once __DIR__ . '/Zip.php';
require_once __DIR__ . '/Mail.php';
require_once __DIR__ . '/Notices.php';
$clock = $noon;
$ddata = "{$tmp}/download-data";
$dsite = "{$tmp}/download-site";
mkdir($ddata, 0775, true);
mkdir($dsite . '/media', 0775, true);
$ddb = TestDb::open('sqlite:' . $ddata . '/wge.sqlite');
$daccounts = new Accounts($ddb, $now, hashOptions: ['cost' => 4]);
foreach (['chief' => 'admin', 'second' => 'admin', 'ed' => 'editor'] as $name => $role) {
    $daccounts->addUser($name, $role, "{$name}-password-1");
}
$ddb->exec('CREATE TABLE IF NOT EXISTS user_mail ( user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE, address TEXT, confirmed_at INTEGER, pending TEXT, code_hash TEXT, pending_at INTEGER, tries INTEGER NOT NULL DEFAULT 0, login INTEGER NOT NULL DEFAULT 1, review INTEGER NOT NULL DEFAULT 1, changed_at INTEGER NOT NULL )');
foreach (['chief', 'second', 'ed'] as $name) {
    $ddb->prepare('INSERT INTO user_mail (user, address, confirmed_at, changed_at) VALUES (?, ?, 1, 1)')->execute([$name, "{$name}@example.com"]);
}
$mailed = [];
$dmail = new \WebGenEngine\Server\Mail('wge@example.com', 'WGE', static function (string $to, string $subject, string $body = '') use (&$mailed): bool {
    $mailed[] = [$to, mb_decode_mimeheader($subject), (string) base64_decode(str_replace(["\r", "\n"], '', $body), true)];
    return true;
});
$dbackups = new Backups($ddb, $ddata, $dsite, now: $now, deny: Htaccess::denyAll());
$dapi = new Api($ddb, $dsite, $format, $renderer, $now, hosts: ['127.0.0.1:8770'], schedules: new Schedules($ddb), backups: $dbackups, cron: new Cron($ddb, $ddata, $now));
$dgate = new Standalone($daccounts, $dapi, $ddb, $packages, $dsite, ['http://127.0.0.1:8770'], $ddata . '/audit.jsonl', $now, notices: new \WebGenEngine\Server\Notices($ddb, $dmail, '合成の祭', 'http://127.0.0.1:8770/editor/', 'Asia/Tokyo', $now));
$dcookies = [];
foreach (['chief', 'second', 'ed'] as $name) {
    [, $h] = $dgate->handle('POST', '/api/login', json_encode(['name' => $name, 'password' => "{$name}-password-1"]), $json + ['host' => '127.0.0.1:8770']);
    preg_match('/^wge-session=([^;]*)/', is_array($h['Set-Cookie']) ? $h['Set-Cookie'][0] : $h['Set-Cookie'], $m);
    $dcookies[$name] = $m[1];
}
$dask = static function (string $name, string $method, string $target, ?array $body = null) use ($dgate, $json, &$dcookies): array {
    return $dgate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $dcookies[$name]]);
};
file_put_contents($ddata . '/theme.json', '{"color": {}}');
file_put_contents($dsite . '/media/0123456789abcdef.png', $png);
$dapi->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $page('取り出すページ')], JSON_UNESCAPED_UNICODE), $json + ['host' => '127.0.0.1:8770']);
// The secrets a backup holds and a zip taken out never does (the review of #229, medium): a second
// step's secret, a recovery code's hash, the password's hash, the addresses. (Put after signing in:
// the second step set, signing in would ask for it: one who does not sign in here.)
$daccounts->addUser('quiet', 'writer', 'quiet-password-1');
$ddb->exec("INSERT INTO second_factors (user, secret, confirmed_at) VALUES ('quiet', 'JBSWY3DPEHPK3PXPWGESECRET', 1)");
$ddb->exec("INSERT INTO recovery_codes (user, code_hash) VALUES ('quiet', 'recovery-hash-0123456789abcdef')");
$chiefHash = (string) $ddb->query("SELECT password_hash FROM users WHERE name = 'chief'")->fetchColumn();
$secrets = [$chiefHash, 'JBSWY3DPEHPK3PXPWGESECRET', 'recovery-hash-0123456789abcdef', 'chief@example.com'];
$did = $takeNow($dbackups)['id'];
$mailed = [];
[$status] = $dask('ed', 'POST', "/api/backups/{$did}/download", []);
check($status === 403, 'an editor may not take a backup out');
[$status, , $out] = $dask('chief', 'POST', "/api/backups/{$did}/download", []);
check($status === 403 && (json_decode($out, true)['reason'] ?? null) === 'reauth', 'an admin is asked to confirm who they are again first');
$dask('chief', 'POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, , $out] = $dask('chief', 'POST', "/api/backups/{$did}/download", []);
$ticket = (string) (json_decode($out, true)['ticket'] ?? '');
check($status === 200 && preg_match('/^[0-9a-f]{64}$/D', $ticket) === 1, 'then a ticket for it: ' . $out);
[$status] = $dask('second', 'GET', "/api/backups/download/{$ticket}");
check($status === 404, 'the ticket is the session\'s that asked for it: another admin\'s session gets nothing');
[$status, $headers, $out] = $dask('chief', 'GET', "/api/backups/download/{$ticket}");
$zipBytes = '';
if ($out instanceof \Closure) {
    ob_start();
    $out();
    $zipBytes = (string) ob_get_clean();
}
$names = [];
try {
    foreach (\WebGenEngine\Server\Zip::read($zipBytes) as $e) {
        $names[$e['name']] = \WebGenEngine\Server\Zip::extract($zipBytes, $e);
    }
} catch (\Throwable $e) {
    $names = ['refused' => $e->getMessage()];
}
$db1 = TestDb::onMysql() ? "{$did}/tables/pages.jsonl" : "{$did}/wge.sqlite";
check($status === 200 && ($headers['Content-Type'] ?? '') === 'application/zip' && ($headers['Content-Disposition'] ?? '') === "attachment; filename=\"wge-backup-{$did}.zip\"" && ($headers['Cache-Control'] ?? '') === 'no-store, private' && (int) ($headers['Content-Length'] ?? -1) === strlen($zipBytes), 'the zip sent as a file, never kept by a cache, its length said: ' . json_encode($headers));
check(isset($names["{$did}/manifest.json"], $names[$db1], $names["{$did}/data/theme.json"], $names['media/0123456789abcdef.png'], $names['README.txt']) && $names['media/0123456789abcdef.png'] === $png && !isset($names['settings.php']), 'it holds the backup\'s folder, the pictures it names, and a README: ' . json_encode(array_keys($names)));
// The secrets left out (the review of #229, medium): the people and how they sign in are kept as they are
// by every way of putting a backup back (KEPT), so a zip taken out never needs them. Not a byte of them
// in any file of the zip (SQLite's freed pages included), while the backup on the server still has them.
$withheldTables = defined(Backups::class . '::WITHHELD') ? constant(Backups::class . '::WITHHELD') : [];
$onServer = TestDb::onMysql() ? implode('', array_map('file_get_contents', glob("{$ddata}/backups/{$did}/tables/*.jsonl") ?: [])) : (string) file_get_contents("{$ddata}/backups/{$did}/wge.sqlite");
$inZip = implode("\n", $names);
check(str_contains($onServer, 'JBSWY3DPEHPK3PXPWGESECRET') && array_filter($secrets, static fn (string $s): bool => str_contains($inZip, $s)) === [], 'no password hash, second step\'s secret, recovery code or address in the zip: ' . json_encode(array_values(array_filter($secrets, static fn (string $s): bool => str_contains($inZip, $s)))));
check($withheldTables !== [] && array_diff($withheldTables, Backups::KEPT) === [] && array_diff(['users', 'second_factors', 'recovery_codes', 'passkeys', 'user_mail', 'form_notify'], $withheldTables) === [], 'what is left out is kept as it is by a restore (KEPT): ' . json_encode($withheldTables));
$zipManifest = json_decode($names["{$did}/manifest.json"] ?? '', true);
$serverManifest = json_decode((string) file_get_contents("{$ddata}/backups/{$did}/manifest.json"), true);
check(is_array($zipManifest) && ($zipManifest['withheld'] ?? null) === $withheldTables && ($zipManifest['pages'] ?? null) === $serverManifest['pages'] && preg_grep('#/(?:wge\.sqlite-(?:wal|shm|journal))$#', array_keys($names)) === [], 'its manifest says what was left out, the rest as it was; no journal of SQLite\'s');
check(TestDb::onMysql()
    ? array_intersect(array_map(static fn (string $t): string => "{$did}/tables/{$t}.jsonl", $withheldTables), array_keys($names)) === [] && array_intersect($withheldTables, array_keys($zipManifest['tables'] ?? [])) === [] && array_intersect($withheldTables, array_keys($zipManifest['sha256'] ?? [])) === []
    : array_filter(array_intersect_key($zipManifest['tables'] ?? [], array_flip($withheldTables)), static fn (int $n): bool => $n !== 0) === [] && ($zipManifest['tables']['pages'] ?? null) === $serverManifest['tables']['pages'], 'the manifest\'s counts agree with what the zip holds');
// Where the installer found the time limit short and not to be extended (php-limits.json, installer.md
// §16.1, 2026-12-13): the ticket's answer says a large one may be cut off (the screen shows it); where
// it could extend it, or without a record, nothing is said.
$dlimits = "{$ddata}/" . Rewrites::LIMITS_FILE;
$dlimitsRecord = static fn (bool $extend): string => json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => $extend], 'memory' => ['limit' => -1, 'raise' => null]]);
$dticketSays = static function (?string $record) use ($daccounts, $dapi, $ddb, $packages, $dsite, $ddata, $now, $json, $dcookies, $did, $dlimits): array {
    @unlink($dlimits);
    if ($record !== null) {
        file_put_contents($dlimits, $record);
    }
    $gate = class_exists(Limits::class)
        ? new Standalone($daccounts, $dapi, $ddb, $packages, $dsite, ['http://127.0.0.1:8770'], $ddata . '/audit.jsonl', $now, limits: new Limits($dlimits))
        : new Standalone($daccounts, $dapi, $ddb, $packages, $dsite, ['http://127.0.0.1:8770'], $ddata . '/audit.jsonl', $now);
    [$status, , $out] = $gate->handle('POST', "/api/backups/{$did}/download", '[]', $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $dcookies['chief']]);
    $reply = json_decode($out, true);
    return [$status, is_string($reply['ticket'] ?? null), $reply['timeLimit'] ?? null];
};
$dshort = $dticketSays($dlimitsRecord(false));
check($dshort[0] === 200 && $dshort[1] && ($dshort[2]['seconds'] ?? null) === 30 && str_contains((string) ($dshort[2]['note'] ?? ''), '30 秒') && str_contains((string) ($dshort[2]['note'] ?? ''), '途中で止まる'),
    'a short time limit that cannot be extended: the ticket\'s answer says a large backup may stop halfway: ' . json_encode($dshort, JSON_UNESCAPED_UNICODE));
check($dticketSays($dlimitsRecord(true)) === [200, true, null] && $dticketSays(null) === [200, true, null], 'one that can be extended, or no record: nothing said');
@unlink($dlimits);
// The record measured again from the screen (installer.md §16.1, 2026-12-13): GET /api/limits says this
// PHP's record, POST /api/limits/measure measures it again and writes it (the web's file: this PHP's).
// Admins only, guarded as any POST (the custom header, the JSON type, the origin); said in the record of changes.
if (class_exists(Limits::class) && method_exists(Limits::class, 'measureAgain')) {
    $lgate = new Standalone($daccounts, $dapi, $ddb, $packages, $dsite, ['http://127.0.0.1:8770'], $ddata . '/audit.jsonl', $now, limits: new Limits($dlimits));
    $lask = static fn (string $name, string $method, string $target, array $headers = []): array => (static function (array $r): array {
        return [$r[0], json_decode($r[2], true)];
    })($lgate->handle($method, $target, $method === 'POST' ? '{}' : '', array_filter($headers + $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $dcookies[$name]], static fn (?string $v): bool => $v !== null)));
    @unlink($dlimits);
    [$status, $reply] = $lask('chief', 'GET', '/api/limits');
    check($status === 200 && $reply['ok'] === true && array_key_exists('record', $reply) && $reply['record'] === null && ($reply['sapi'] ?? null) === PHP_SAPI, 'GET /api/limits without a record: none, and which PHP answers: ' . json_encode($reply));
    foreach (['without the custom header' => ['x-wge-request' => null], 'not JSON' => ['content-type' => 'text/plain'], 'from another origin' => ['origin' => 'https://evil.example'], 'from another site' => ['sec-fetch-site' => 'cross-site']] as $what => $h) {
        [$status, $reply] = $lask('chief', 'POST', '/api/limits/measure', $h);
        check($status === 403 && !is_file($dlimits), "measuring again {$what}: refused, nothing written ({$status})");
    }
    [$status, $reply] = $lask('ed', 'POST', '/api/limits/measure');
    [$edGet, $edReply] = $lask('ed', 'GET', '/api/limits');
    check($status === 403 && $edGet === 403 && ($edReply['need'] ?? null) === 'admin' && !is_file($dlimits), 'an editor neither sees nor measures them');
    $auditBefore = (string) @file_get_contents($ddata . '/audit.jsonl');
    [$status, $reply] = $lask('chief', 'POST', '/api/limits/measure');
    $written = json_decode((string) @file_get_contents($dlimits), true);
    check($status === 200 && $reply['ok'] === true && ($reply['record']['sapi'] ?? null) === PHP_SAPI && ($written['sapi'] ?? null) === PHP_SAPI && ($written['at'] ?? null) === $now() && $reply['record'] === (new Limits($dlimits))->record(),
        'an admin measures again: this PHP\'s record written and said: ' . json_encode($reply));
    check(str_contains(substr((string) file_get_contents($ddata . '/audit.jsonl'), strlen($auditBefore)), '"path":"/api/limits/measure"'), 'said in the record of changes');
    [$status, $reply] = $lask('chief', 'GET', '/api/limits');
    check($status === 200 && $reply['record'] === (new Limits($dlimits))->record() && $reply['record'] !== null, 'GET says it then');
    [$status] = $lask('chief', 'GET', '/api/limits/measure');
    [$status2] = $lask('chief', 'POST', '/api/limits');
    check($status === 403 && $status2 === 403, 'no GET of the measure, no POST of the record (not in the table)');
    // Without a record to write (the gate given none): not here.
    $none = new Standalone($daccounts, $dapi, $ddb, $packages, $dsite, ['http://127.0.0.1:8770'], $ddata . '/audit.jsonl', $now);
    [$status] = $none->handle('POST', '/api/limits/measure', '{}', $json + ['host' => '127.0.0.1:8770', 'cookie' => 'wge-session=' . $dcookies['chief']]);
    check($status === 404, 'a gate without the record: 404');
    @unlink($dlimits);
} else {
    check(false, 'the ways to measure the limits again (GET /api/limits, POST /api/limits/measure)');
}
// The README's promise: put back as it says, it works, and the people stay as they are now. Into another
// site's backups/ (its own people), put back: the pages come, the people and their second step stay.
$rdata = "{$tmp}/download-back-data";
mkdir("{$rdata}/backups/media", 0775, true);
foreach ($names as $entry => $bytes) {
    if (str_starts_with($entry, "{$did}/") || str_starts_with($entry, 'media/')) {
        $to = "{$rdata}/backups/{$entry}";
        is_dir(dirname($to)) || mkdir(dirname($to), 0775, true);
        file_put_contents($to, $bytes);
    }
}
$rdb = TestDb::open('sqlite:' . $rdata . '/wge.sqlite');
$raccounts = new Accounts($rdb, $now, hashOptions: ['cost' => 4]);
$raccounts->addUser('keeper', 'admin', 'keeper-password-1');
$rdb->exec("INSERT INTO second_factors (user, secret, confirmed_at) VALUES ('keeper', 'KEEPERSECRET', 1)");
$rbackups = new Backups($rdb, $rdata, "{$tmp}/download-back-site", now: $now, deny: Htaccess::denyAll());
// As the screen's "この時点に復元" and --restore-backup put it back (a backup of now first, the
// pictures, the site's pages settled), not the database's step alone.
[$putBack, $putReply] = (new Api($rdb, "{$tmp}/download-back-site", $format, $renderer, $now, backups: $rbackups))->restoreFromBackup($did);
$pagesThere = (int) $ddb->query('SELECT COUNT(*) FROM pages')->fetchColumn();
check($putBack === 200 && (int) $rdb->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pagesThere && $pagesThere > 0 && is_file("{$tmp}/download-back-site/media/0123456789abcdef.png") && $rdb->query('SELECT name FROM users')->fetchAll(PDO::FETCH_COLUMN) === ['keeper'] && $rdb->query('SELECT secret FROM second_factors')->fetchAll(PDO::FETCH_COLUMN) === ['KEEPERSECRET'], 'the zip put back as its README says: the pages and pictures come back, the people and their second step stay as they are: ' . json_encode($putReply));
$readme = (string) ($names['README.txt'] ?? '');
check(str_contains($readme, '入れていないもの') && str_contains($readme, 'wge.sqlite') && str_contains($readme, '使えません') && !str_contains($readme, '2 段階認証の秘密、予備コードのハッシュ、メールアドレスも入っています'), 'the README says what is left out, and that it is not for putting wge.sqlite back by hand');
$rdb = $raccounts = $rbackups = null;
// The rows' form (MySQL's backups, mysql.md §4.2), here too: the tables left out are not in the zip nor
// in its manifest, and the rest read back whole (checkTables) and are put back.
$jdata = "{$tmp}/download-jsonl-data";
mkdir($jdata, 0775, true);
$jbackups = new Backups($ddb, $jdata, $dsite, now: $now, deny: Htaccess::denyAll(), format: 'jsonl');
$jid = $takeNow($jbackups)['id'];
$jentries = $jbackups->downloadEntries($jid) ?? [];
$jzip = \WebGenEngine\Server\Zip::stream($jentries, intdiv($clock, 1000));
ob_start();
($jzip['send'])(static function (string $piece): void {
    echo $piece;
});
$jbytes = (string) ob_get_clean();
if (method_exists($jbackups, 'downloadDone')) {
    $jbackups->downloadDone();
}
$jnames = [];
foreach (\WebGenEngine\Server\Zip::read($jbytes) as $e) {
    $jnames[$e['name']] = \WebGenEngine\Server\Zip::extract($jbytes, $e);
}
$jmanifest = json_decode($jnames["{$jid}/manifest.json"] ?? '', true);
check(!isset($jnames["{$jid}/tables/users.jsonl"]) && isset($jnames["{$jid}/tables/pages.jsonl"]) && !isset($jmanifest['tables']['users']) && !isset($jmanifest['sha256']['users']) && array_filter($secrets, static fn (string $s): bool => str_contains(implode("\n", $jnames), $s)) === [], 'the rows\' form: the tables left out are not in the zip nor in its manifest');
$jback = "{$tmp}/download-jsonl-back";
mkdir("{$jback}/backups/media", 0775, true);
foreach ($jnames as $entry => $bytes) {
    if (str_starts_with($entry, "{$jid}/") || str_starts_with($entry, 'media/')) {
        is_dir(dirname("{$jback}/backups/{$entry}")) || mkdir(dirname("{$jback}/backups/{$entry}"), 0775, true);
        file_put_contents("{$jback}/backups/{$entry}", $bytes);
    }
}
$jbdb = TestDb::open('sqlite:' . $jback . '/wge.sqlite');
(new Accounts($jbdb, $now, hashOptions: ['cost' => 4]))->addUser('keeper', 'admin', 'keeper-password-1');
$jbBackups = new Backups($jbdb, $jback, "{$tmp}/download-jsonl-back-site", now: $now, deny: Htaccess::denyAll(), format: 'jsonl');
[$jputBack, $jputReply] = (new Api($jbdb, "{$tmp}/download-jsonl-back-site", $format, $renderer, $now, backups: $jbBackups))->restoreFromBackup($jid);
check($jputBack === 200 && (int) $jbdb->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pagesThere && is_file("{$tmp}/download-jsonl-back-site/media/0123456789abcdef.png") && $jbdb->query('SELECT name FROM users')->fetchAll(PDO::FETCH_COLUMN) === ['keeper'], 'the rows\' form put back as the README says: ' . json_encode($jputReply));
$jbdb = $jbBackups = $jbackups = null;
[$status] = $dask('chief', 'GET', "/api/backups/download/{$ticket}");
check($status === 404, 'the ticket is used once');
check(str_contains((string) file_get_contents($ddata . '/audit.jsonl'), '"actor":"chief","path":"/api/backups/' . $did . '/downloaded","status":200'), 'said in the record of changes: who took which out (the zip sent, beside the ticket\'s POST)');
$told = array_column($mailed, 0);
sort($told);
check($told === ['chief@example.com', 'second@example.com'] && str_contains((string) ($mailed[0][1] ?? ''), 'バックアップ'), 'every admin told by e-mail, not the editor: ' . json_encode(array_column($mailed, 1), JSON_UNESCAPED_UNICODE));
// What the notice says matches what the zip holds now (the review of #229, low 1): the secrets are not
// in it, and what to do is more than changing one's password.
$noticeBody = (string) ($mailed[0][2] ?? '');
check(str_contains($noticeBody, 'ユーザーとフォームの通知先のメールアドレスは入れていません') && str_contains($noticeBody, 'ほかの管理者に確認してください') && !str_contains($noticeBody, '2 段階認証の秘密、メールアドレスが入っています'), 'the notice says which secrets and addresses are not in it (the pages may hold others), and to ask the other admins');
// A minute at most; none while another takes or puts one back; none for a backup not finished.
[, , $out] = $dask('chief', 'POST', "/api/backups/{$did}/download", []);
$late = (string) (json_decode($out, true)['ticket'] ?? '');
$clock += 61_000;
[$status] = $dask('chief', 'GET', "/api/backups/download/{$late}");
check($late !== '' && $status === 404, 'a ticket a minute old is no more');
$dask('chief', 'POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[, , $out] = $dask('chief', 'POST', "/api/backups/{$did}/download", []);
$busyTicket = (string) (json_decode($out, true)['ticket'] ?? '');
$held = $dbackups->lock();
[$status] = $dask('chief', 'GET', "/api/backups/download/{$busyTicket}");
$dbackups->unlock($held);
[$status2, , $out2] = $dask('chief', 'GET', "/api/backups/download/{$busyTicket}");
if ($out2 instanceof \Closure) {
    ob_start();
    $out2();
    ob_end_clean();
}
check($status === 409 && $status2 === 200, 'while another holds the backups\' lock: busy, the ticket kept; then sent');
$free = $dbackups->lock();
check($free !== null, 'the lock let go once the zip is sent');
if ($free !== null) {
    $dbackups->unlock($free);
}
[$status] = $dask('chief', 'POST', '/api/backups/20200101-000000-manual/download', []);
check($status === 409, 'a backup not there (or not finished) is not taken out');
// No copy left behind: the one made to leave the secrets out goes once sent, and one a request cut off
// left (a SIGKILL while it was sent) goes at the next (the lock held: none is another's).
$leftCopies = glob("{$ddata}/backups/.download-*") ?: [];
file_put_contents("{$ddata}/backups/.download-0123456789abcdef.sqlite", 'left by a request cut off');
// (and its journal beside it, cut off in the middle of emptying the tables or of VACUUM: as large as the database)
file_put_contents("{$ddata}/backups/.download-0123456789abcdef.sqlite-journal", 'its journal');
// Two names that differ only in case (a zip, and the computers it is opened on, take them as one):
// the second left out and counted in the README, never a 500 every time (the review of #229).
@mkdir("{$ddata}/backups/{$did}/data/plugins/p", 0775, true);
file_put_contents("{$ddata}/backups/{$did}/data/plugins/p/Note.txt", 'one');
file_put_contents("{$ddata}/backups/{$did}/data/plugins/p/note.txt", 'two');
$dask('chief', 'POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[, , $out] = $dask('chief', 'POST', "/api/backups/{$did}/download", []);
[$status, , $out] = $dask('chief', 'GET', '/api/backups/download/' . (string) (json_decode($out, true)['ticket'] ?? ''));
$caseBytes = '';
if ($out instanceof \Closure) {
    ob_start();
    $out();
    $caseBytes = (string) ob_get_clean();
}
$caseNames = [];
try {
    foreach (\WebGenEngine\Server\Zip::read($caseBytes) as $e) {
        $caseNames[$e['name']] = \WebGenEngine\Server\Zip::extract($caseBytes, $e);
    }
} catch (\Throwable $e) {
}
check($status === 200 && count(preg_grep('#/plugins/p/note\.txt$#i', array_keys($caseNames))) === 1 && str_contains((string) ($caseNames['README.txt'] ?? ''), '1 個'), 'two names that differ only in case: one left out, said in the README (' . $status . ')');
check($leftCopies === [] && (glob("{$ddata}/backups/.download-*") ?: []) === [], 'no copy left once sent, and one left by a request cut off goes at the next: ' . json_encode(glob("{$ddata}/backups/.download-*")));
// The ticket's file is the backups folder's own: never written through a link (the review of #229).
if (@symlink('../theme.json', "{$ddata}/backups/.download.json")) {
    $themeBefore = (string) file_get_contents("{$ddata}/theme.json");
    $dask('chief', 'POST', "/api/backups/{$did}/download", []);
    check(file_get_contents("{$ddata}/theme.json") === $themeBefore, 'the ticket is never written through a link');
    @unlink("{$ddata}/backups/.download.json");
}
$ddb = $daccounts = $dbackups = $dapi = $dgate = null;

$db = null;
$api = null;
$cron = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (operations): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
