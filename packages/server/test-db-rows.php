<?php
// Tests for the database's tables as rows (Backups::writeTables, checkTables, export, import, and a
// backup in that form; docs/design/mysql.md §4.2):
//   1  SQLite: the same story put back from a copy of SQLite's file and from the rows gives the same
//      tables, row for row; the rows' backup holds no wge.sqlite
//   2  every table written out and put in an empty database: the same rows; a value that is not
//      UTF-8 goes as {"b64": …} and comes back as it was, and is said as one MySQL would not take
//   3  what is refused: a folder not empty, one in the published site, rows put over rows (unless
//      --replace), rows changed after they were written, a count that is not theirs
//   4  standalone-entry.php's --db-export and --db-import
//   5  with a server (WGE_TEST_MYSQL): SQLite to MySQL and back, the rows written the same bytes on
//      both; a value MySQL would not take refused, naming it; a backup on MySQL (rows) put back
//      there; a copy of SQLite's file put back on MySQL
// Usage: php packages/server/test-db-rows.php (WGE_TEST_MYSQL: part 5, test-db-open.php)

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
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Backups.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $no, $file, $line);
});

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
    foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

/** A database of SQLite's in memory with the pages' tables, on SQLite or MySQL alike (not TestDb's). */
function sqlite(): PDO
{
    return PageStore::makeTables(Db::connect('sqlite::memory:'));
}

/**
 * Every table of a database of SQLite's as its rows, read here (not by the code tested): by table,
 * each row, sorted. A password's hash is left out where $hashes is false (two runs hash apart).
 * @return array<string, list<string>>
 */
function state(PDO $db, bool $hashes = true): array
{
    $out = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $rows = array_map(static fn (array $r): string => bin2hex(serialize($hashes ? $r : array_diff_key($r, ['password_hash' => 1]))), $db->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $out[(string) $table] = $rows;
    }
    return $out;
}

/** The files of an export or a backup's rows, by name. @return array<string, string> */
function rowsFiles(string $dir): array
{
    $out = [];
    foreach (glob($dir . '/*.jsonl') ?: [] as $file) {
        $out[basename($file)] = (string) file_get_contents($file);
    }
    ksort($out);
    return $out;
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-db-rows-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$body = static fn (string $title): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n  <Text>合成の本文</Text>\n</Section>\n";

/**
 * A blog with posts, categories, a schedule and an account, in $db, its site in $dir; a clock of its
 * own, the same each time. Returns [api, post(), clock].
 */
$story = static function (PDO $db, string $dir, ?Backups $backups = null) use ($format, $renderer, $json, $body): array {
    $clock = 1_765_400_000_000;
    $now = static function () use (&$clock): int {
        return $clock += 1000;
    };
    $api = new Api($db, $dir, $format, $renderer, $now, siteUrl: 'https://blog.example/', blog: new Blog('合成のブログ', $format, $renderer, 'https://blog.example/'), schedules: new Schedules($db), backups: $backups);
    $post = static fn (string $path, array $b = []): array => $api->handle('POST', $path, json_encode($b, JSON_UNESCAPED_UNICODE), $json);
    foreach (['20261201-a001' => '一つ目', '20261202-a002' => '二つ目', '20261203-a003' => '三つ目'] as $id => $title) {
        $post("/api/pages/{$id}/load", ['initialSource' => $body($title), 'meta' => ['title' => $title, 'date' => substr($id, 0, 4) . '-12-0' . substr($id, 7, 1)]]);
        $post("/api/pages/{$id}/publish", ['revision' => 0]);
    }
    [, $cat] = $post('/api/terms', ['kind' => 'category', 'name' => 'お知らせ']);
    $post('/api/pages/20261201-a001/terms', ['categories' => [$cat['term']['id'] ?? 0], 'tags' => []]);
    $post('/api/pages/20261204-a004/load', ['initialSource' => $body('予約'), 'meta' => ['title' => '予約', 'date' => '2026-12-04']]);
    $post('/api/pages/20261204-a004/schedule', ['revision' => 0, 'at' => '2027-12-04T10:00']);
    (new Accounts($db, $now, hashOptions: ['cost' => 4]))->addUser('chief', 'admin', 'chief-password-1');
    return [$api, $post];
};
/** What changes after a backup: a post deleted, another's draft, a category more, someone more. */
$change = static function (PDO $db, \Closure $post) use ($body): void {
    $post('/api/pages/20261202-a002/delete', []);
    $post('/api/pages/20261203-a003/draft', ['source' => $body('三つ目、あとで'), 'baseRevision' => 0]);
    $post('/api/terms', ['kind' => 'category', 'name' => 'あとから']);
    (new Accounts($db, static fn (): int => 1_765_450_000_000, hashOptions: ['cost' => 4]))->addUser('later', 'editor', 'later-password-1');
};

// ------------------------------------------------- part 1: a copy of SQLite's file and the rows, put back alike

$after = [];
foreach (['sqlite', 'jsonl'] as $form) {
    $db = sqlite();
    $data = "{$tmp}/back-{$form}";
    mkdir($data . '/site', 0775, true);
    $backups = new Backups($db, $data, $data . '/site', now: static fn (): int => 1_765_500_000_000, deny: Htaccess::denyAll(), format: $form);
    [, $post] = $story($db, $data . '/site', $backups);
    $lock = $backups->lock();
    $taken = $backups->take('manual');
    $backups->unlock($lock);
    $manifest = $backups->manifest($taken['id']) ?? [];
    $held = "{$data}/backups/{$taken['id']}";
    if ($form === 'jsonl') {
        check(($manifest['format'] ?? null) === 'jsonl' && !is_file($held . '/wge.sqlite') && is_file($held . '/tables/pages.jsonl') && !is_file($held . '/tables/sessions.jsonl') && ($manifest['tables']['pages'] ?? null) === 4, 'a backup as rows: tables/<table>.jsonl, no wge.sqlite, the tables not copied left out: ' . json_encode($manifest['tables'] ?? null));
        check(Backups::checkTables($held . '/tables', $manifest, false) === [], 'its rows read back whole');
    } else {
        check(!isset($manifest['format']) && is_file($held . '/wge.sqlite'), 'a backup as SQLite\'s file, as before');
    }
    $change($db, $post);
    $dropped = $backups->restoreDatabase($taken['id']);
    $after[$form] = [state($db, false), $dropped];
}
check($after['sqlite'] === $after['jsonl'], 'put back from the rows, every table is as put back from SQLite\'s file (the pages and theirs back, the people kept): ' . json_encode(array_map(static fn (array $s): array => array_map('count', $s[0]), $after)));
check(count($after['jsonl'][0]['pages'] ?? []) === 4 && count($after['jsonl'][0]['users'] ?? []) === 2, 'the deleted post back; the one signed up after kept');

// ------------------------------------------------- part 2: every table out, and into an empty database

$src = sqlite();
mkdir($tmp . '/src-site');
[, $srcPost] = $story($src, $tmp . '/src-site');
$src->prepare('UPDATE page_meta SET title = ? WHERE id = ?')->execute(["読めない\xff題", '20261203-a003']);
$out = Backups::export($src, $tmp . '/out', $tmp . '/src-site', Htaccess::denyAll());
$exported = Backups::checkTables($tmp . '/out/tables', json_decode((string) file_get_contents($tmp . '/out/manifest.json'), true), false);
check(($out['ok'] ?? false) && $exported === [] && isset($out['tables']['sessions'], $out['tables']['users']) && is_file($tmp . '/out/.htaccess'), 'every table written out, the sessions too (a move takes all): ' . json_encode($out));
check((fileperms($tmp . '/out/tables/users.jsonl') & 0777) === 0600 && (fileperms($tmp . '/out') & 0777) === 0700, 'for its owner alone (0700, 0600)');
$line = array_values(array_filter(explode("\n", (string) file_get_contents($tmp . '/out/tables/page_meta.jsonl')), static fn (string $l): bool => str_contains($l, '20261203-a003')))[0] ?? '';
check(str_contains($line, '"title":{"b64":"' . base64_encode("読めない\xff題") . '"}'), 'a value that is not UTF-8 written as {"b64": …}: ' . $line);
$forMysql = Backups::checkTables($tmp . '/out/tables', json_decode((string) file_get_contents($tmp . '/out/manifest.json'), true), true);
check(count($forMysql) === 1 && str_contains($forMysql[0], 'page_meta') && str_contains($forMysql[0], 'title') && str_contains($forMysql[0], 'not UTF-8'), 'said, by table, line and column, as one MySQL would not take: ' . json_encode($forMysql));
$to = sqlite();
$in = Backups::import($to, $tmp . '/out', false);
check(($in['ok'] ?? false) && state($to) === state($src), 'put in an empty database: every table the same, the value not UTF-8 too: ' . json_encode($in['reason'] ?? null));

// ------------------------------------------------- part 3: what is refused

check(!(Backups::export($src, $tmp . '/out', $tmp . '/src-site')['ok'] ?? true), 'not into a folder that is not empty');
check(str_contains((string) (Backups::export($src, $tmp . '/src-site/out', $tmp . '/src-site')['reason'] ?? ''), 'published site'), 'not into the published site');
$over = Backups::import($to, $tmp . '/out', false);
check(!$over['ok'] && str_contains($over['reason'] ?? '', 'rows already') && str_contains($over['reason'] ?? '', '--replace'), 'not over rows, unless --replace: ' . ($over['reason'] ?? ''));
check(Backups::import($to, $tmp . '/out', true)['ok'] && state($to) === state($src), 'with --replace, replaced: the same rows');
file_put_contents($tmp . '/out/tables/terms.jsonl', str_replace('お知らせ', 'おしらせ', (string) file_get_contents($tmp . '/out/tables/terms.jsonl')));
$changed = Backups::import(sqlite(), $tmp . '/out', false);
check(!$changed['ok'] && str_contains($changed['reason'] ?? '', 'terms') && str_contains($changed['reason'] ?? '', 'SHA-256'), 'rows changed after they were written: refused, nothing put in: ' . ($changed['reason'] ?? ''));
$short = json_decode((string) file_get_contents($tmp . '/out/manifest.json'), true);
$short['tables']['pages'] = 9;
check(in_array('pages: 4 rows, not 9', Backups::checkTables($tmp . '/out/tables', $short, false), true), 'a count that is not theirs: said');
check(!(Backups::import(sqlite(), $tmp . '/no-such', false)['ok'] ?? true), 'a folder with no export: refused');

// ------------------------------------------------- part 4: the entry's --db-export and --db-import

$entryRun = static function (string $data, array $args): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1, 'WGE_TEST_MYSQL' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $data] + $inherited);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
$fromData = $tmp . '/entry-from';
mkdir($fromData . '/site', 0775, true);
$fromDb = PageStore::openDatabase('sqlite:' . $fromData . '/wge.sqlite');
$story($fromDb, $fromData . '/site');
$fromState = state($fromDb);
$fromDb = null;
[$code, $out, $err] = $entryRun($fromData, ['--db-export', $tmp . '/entry-out']);
check($code === 0 && str_contains($out, 'wrote') && is_file($tmp . '/entry-out/manifest.json'), "--db-export writes every table ({$code} {$out} {$err})");
[$code, , $err] = $entryRun($fromData, ['--db-export']);
check($code === 1 && str_contains($err, 'usage'), 'without a folder: how to use it');
$toData = $tmp . '/entry-to';
[$code, $out, $err] = $entryRun($toData, ['--db-import', $tmp . '/entry-out']);
$toDb = PageStore::openDatabase('sqlite:' . $toData . '/wge.sqlite');
check($code === 0 && str_contains($out, 'put in') && state($toDb) === $fromState, "--db-import puts every table in, the same rows ({$code} {$out} {$err})");
$toDb = null;
[$code, , $err] = $entryRun($toData, ['--db-import', $tmp . '/entry-out']);
check($code === 1 && str_contains($err, '--replace'), 'again, over its rows: refused, saying --replace: ' . trim($err));
[$code, $out] = $entryRun($toData, ['--db-import', $tmp . '/entry-out', '--replace']);
check($code === 0 && str_contains($out, 'put in'), 'with --replace: replaced');
check(str_contains((string) file_get_contents($toData . '/audit.jsonl'), '"path":"/command-line/db-import"'), 'and said in the audit log');

// ------------------------------------------------- part 5: with a server: SQLite to MySQL and back

if (!TestDb::onMysql()) {
    echo "  part 5 not run: no server (WGE_TEST_MYSQL)\n";
} else {
    // From SQLite's (no value that is not UTF-8) to MySQL, then out of MySQL: the same bytes.
    $lite = sqlite();
    mkdir($tmp . '/lite-site');
    $story($lite, $tmp . '/lite-site');
    check(Backups::export($lite, $tmp . '/lite-out', $tmp . '/lite-site')['ok'], 'written out of SQLite');
    $my = TestDb::open();
    $put = Backups::import($my, $tmp . '/lite-out', false);
    check($put['ok'] ?? false, 'put in MySQL: ' . json_encode($put));
    check(Backups::export($my, $tmp . '/my-out', $tmp . '/lite-site')['ok'], 'written out of MySQL');
    $liteFiles = rowsFiles($tmp . '/lite-out/tables');
    $myFiles = rowsFiles($tmp . '/my-out/tables');
    $differ = array_keys(array_filter($liteFiles, static fn (string $bytes, string $name): bool => ($myFiles[$name] ?? null) !== $bytes, ARRAY_FILTER_USE_BOTH));
    check($liteFiles !== [] && array_keys($liteFiles) === array_keys($myFiles) && $differ === [], 'the rows written out of MySQL are, byte for byte, those of SQLite: ' . json_encode(['differ' => $differ, 'only' => array_values(array_diff(array_keys($liteFiles), array_keys($myFiles))), 'more' => array_values(array_diff(array_keys($myFiles), array_keys($liteFiles)))]));
    $back = sqlite();
    check((Backups::import($back, $tmp . '/my-out', false)['ok'] ?? false) && state($back) === state($lite), 'and back into SQLite: every table as it was');
    // A value MySQL would not take: refused before anything is put in, naming it.
    $refused = Backups::import(TestDb::open(), $tmp . '/out', false);
    check(!$refused['ok'] && str_contains($refused['reason'] ?? '', 'page_meta') && str_contains($refused['reason'] ?? '', 'not UTF-8'), 'a value that is not UTF-8, into MySQL: refused, naming its table, line and column: ' . ($refused['reason'] ?? ''));
    // A backup on MySQL: as rows; put back there as on SQLite.
    $myData = $tmp . '/my-backup';
    mkdir($myData . '/site', 0775, true);
    $myDb = TestDb::open();
    $myBackups = new Backups($myDb, $myData, $myData . '/site', now: static fn (): int => 1_765_500_000_000);
    [, $myPost] = $story($myDb, $myData . '/site', $myBackups);
    $lock = $myBackups->lock();
    $myTaken = $myBackups->take('manual');
    $myBackups->unlock($lock);
    check(($myBackups->manifest($myTaken['id'])['format'] ?? null) === 'jsonl', 'a backup on MySQL: its rows');
    $change($myDb, $myPost);
    $myDropped = $myBackups->restoreDatabase($myTaken['id']);
    check(Backups::export($myDb, $tmp . '/my-after', $myData . '/site')['ok'], 'written out after the restore');
    $mine = rowsFiles($tmp . '/my-after/tables');
    check(count($after['jsonl'][0]['pages'] ?? []) === 4 && substr_count($mine['pages.jsonl'] ?? '', "\n") === 4 && substr_count($mine['users.jsonl'] ?? '', "\n") === 2 && $myDropped === $after['jsonl'][1], 'put back on MySQL as on SQLite: the deleted post back, the one signed up after kept');
    // A copy of SQLite's file put back on MySQL, read through a connection of its own.
    $fileData = $tmp . '/file-backup';
    mkdir($fileData . '/site', 0775, true);
    $fileDb = sqlite();
    $fileBackups = new Backups($fileDb, $fileData, $fileData . '/site', now: static fn (): int => 1_765_500_000_000);
    $story($fileDb, $fileData . '/site', $fileBackups);
    $lock = $fileBackups->lock();
    $fileTaken = $fileBackups->take('manual');
    $fileBackups->unlock($lock);
    $onMy = TestDb::open();
    (new Backups($onMy, $fileData, $fileData . '/site', now: static fn (): int => 1_765_500_000_000))->restoreDatabase($fileTaken['id']);
    $fromFile = Backups::export($onMy, $tmp . '/file-on-my', $fileData . '/site');
    $fromLite = Backups::export($fileDb, $tmp . '/file-lite', $fileData . '/site');
    $restoredFiles = array_intersect_key(rowsFiles($tmp . '/file-on-my/tables'), array_flip(array_map(static fn (string $t): string => $t . '.jsonl', Backups::RESTORED)));
    $liteRestored = array_intersect_key(rowsFiles($tmp . '/file-lite/tables'), $restoredFiles);
    check($fromFile['ok'] && $fromLite['ok'] && $restoredFiles !== [] && $restoredFiles === $liteRestored, 'a copy of SQLite\'s file put back on MySQL: the pages\' tables as SQLite\'s: ' . json_encode(array_keys($restoredFiles)));
}

removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (db rows): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
