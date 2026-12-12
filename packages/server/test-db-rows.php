<?php
// Tests for the database's tables as rows (Backups::writeTables, checkTables, export, import, and a
// backup in that form; docs/design/mysql.md §4.2):
//   1  SQLite: the same story put back from a copy of SQLite's file and from the rows gives the same
//      tables, row for row; the rows' backup holds no wge.sqlite
//   2  the site's tables written out (not those of the moment: sessions, …) in a folder of a name no
//      one guesses, and put in an empty database: the same rows; a value that is not UTF-8 goes as
//      {"b64": …} and comes back as it was, and is said as one MySQL would not take
//   3  what is refused: a folder that is there already, one in or beside the published site (its
//      parent's), rows put over rows (unless --replace), rows changed after they were written, a
//      count that is not theirs, a line too long; the problems said, a hundred at most
//   4  standalone-entry.php's --db-export and --db-import: their refusals and failures in one line,
//      in the audit log too
//   5  with a server (WGE_TEST_MYSQL): SQLite to MySQL and back, the rows written the same bytes on
//      both; a value MySQL would not take refused, naming it; a backup on MySQL (rows) put back
//      there; a copy of SQLite's file put back on MySQL
//   6  what an export or a backup holds is rows, never statements: a table this version does not
//      know, or a column, refused; a table missing made as this version makes it, never by the SQL
//      written in the manifest's ledger (an export's, a backup of rows'); nor by a copy of SQLite's
//      file's own (a trigger planted in it is not made)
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

/** The message of what $run throws, or null when it throws nothing. */
function thrown(\Closure $run): ?string
{
    try {
        $run();
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
    return null;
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
 * each row, sorted. A password's hash is left out where $hashes is false (two runs hash apart);
 * $only: those tables alone.
 * @param list<string>|null $only
 * @return array<string, list<string>>
 */
function state(PDO $db, bool $hashes = true, ?array $only = null): array
{
    $out = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if ($only !== null && !in_array($table, $only, true)) {
            continue;
        }
        $rows = array_map(static fn (array $r): string => bin2hex(serialize($hashes ? $r : array_diff_key($r, ['password_hash' => 1]))), $db->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $out[(string) $table] = $rows;
    }
    return $out;
}

/** The names of a database's tables, as its ledger has them. @return list<string> */
function tablesOf(PDO $db): array
{
    return array_map('strval', $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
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

/** A manifest of an export or a backup, read. */
function manifestOf(string $dir): array
{
    return (array) json_decode((string) file_get_contents($dir . '/manifest.json'), true);
}

/** A manifest written back as it was changed (by hand, as anyone who hands over an export could). */
function rewriteManifest(string $dir, array $manifest): void
{
    file_put_contents($dir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$tmp = sys_get_temp_dir() . '/wge-test-db-rows-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
// The published sites a level down (in www/, as a rental server's public_html): the exports beside www.
mkdir($tmp . '/www', 0775, true);
$body = static fn (string $title): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n  <Text>合成の本文</Text>\n</Section>\n";

/**
 * A blog with posts, categories, a schedule and an account, in $db, its site in $dir; a clock of its
 * own, the same each time. Returns [api, post()].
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
        // Backups::import reads a backup's folder of rows as it reads an export (an update's self-check
        // fills its own tables so, Updates::fillCheck); over rows already there only with --replace. The
        // command line's --db-import refuses a backup, naming --restore-backup (part 5).
        $byHand = sqlite();
        $first = Backups::import($byHand, $held, false);
        $again = Backups::import($byHand, $held, false);
        $replaced = Backups::import($byHand, $held, true);
        check(($first['ok'] ?? false) === true && ($again['ok'] ?? true) === false && str_contains((string) ($again['reason'] ?? ''), '--replace') && ($replaced['ok'] ?? false) === true && $replaced['tables'] === $first['tables'], 'a backup of rows is read as an export (the self-check\'s fill): put in, refused over its rows, then put in again with --replace: ' . json_encode([$again['reason'] ?? null, $replaced['tables'] ?? null]));
    } else {
        check(!isset($manifest['format']) && is_file($held . '/wge.sqlite'), 'a backup as SQLite\'s file, as before');
    }
    $change($db, $post);
    $dropped = $backups->restoreDatabase($taken['id']);
    $after[$form] = [state($db, false), $dropped];
}
check($after['sqlite'] === $after['jsonl'], 'put back from the rows, every table is as put back from SQLite\'s file (the pages and theirs back, the people kept): ' . json_encode(array_map(static fn (array $s): array => array_map('count', $s[0]), $after)));
check(count($after['jsonl'][0]['pages'] ?? []) === 4 && count($after['jsonl'][0]['users'] ?? []) === 2, 'the deleted post back; the one signed up after kept');

// ------------------------------------------------- part 2: the site's tables out, and into an empty database

$src = sqlite();
mkdir($tmp . '/www/src-site');
[, $srcPost] = $story($src, $tmp . '/www/src-site');
$src->prepare('INSERT INTO sessions (token_hash, user, created_at, seen_at) VALUES (?, ?, ?, ?)')->execute(['h', 'chief', 1, 1]);
$src->prepare('UPDATE page_meta SET title = ? WHERE id = ?')->execute(["読めない\xff題", '20261203-a003']);
$out = Backups::export($src, $tmp . '/out', $tmp . '/www/src-site', Htaccess::denyAll());
$dir = (string) ($out['folder'] ?? '');
check(($out['ok'] ?? false) && dirname($dir) === $tmp . '/out' && preg_match('/^wge-export-[0-9a-f]{20}$/D', basename($dir)) === 1, 'written in a folder made new, inside it one of a name no one guesses: ' . json_encode($out));
$exported = array_keys($out['tables'] ?? []);
check(Backups::checkTables($dir . '/tables', manifestOf($dir), false) === [] && in_array('users', $exported, true) && in_array('second_factors', $exported, true) && !in_array('sessions', $exported, true) && !in_array('login_attempts', $exported, true), 'the site\'s tables, the people and their second step (to sign in after a move) too, not those of the moment (sessions, …): ' . json_encode($exported));
check(is_file($tmp . '/out/.htaccess') && (fileperms($dir . '/tables/users.jsonl') & 0777) === 0600 && (fileperms($dir . '/manifest.json') & 0777) === 0600 && (fileperms($tmp . '/out') & 0777) === 0700 && (fileperms($dir) & 0777) === 0700, 'for its owner alone (0700, 0600), a .htaccess that refuses every request');
$line = array_values(array_filter(explode("\n", (string) file_get_contents($dir . '/tables/page_meta.jsonl')), static fn (string $l): bool => str_contains($l, '20261203-a003')))[0] ?? '';
check(str_contains($line, '"title":{"b64":"' . base64_encode("読めない\xff題") . '"}'), 'a value that is not UTF-8 written as {"b64": …}: ' . $line);
$forMysql = Backups::checkTables($dir . '/tables', manifestOf($dir), true);
check(count($forMysql) === 1 && str_contains($forMysql[0], 'page_meta') && str_contains($forMysql[0], 'title') && str_contains($forMysql[0], 'not UTF-8'), 'said, by table, line and column, as one MySQL would not take: ' . json_encode($forMysql));
$to = sqlite();
$in = Backups::import($to, $dir, false);
check(($in['ok'] ?? false) && state($to, true, $exported) === state($src, true, $exported), 'put in an empty database: every table written the same, the value not UTF-8 too: ' . json_encode($in['reason'] ?? null));

// ------------------------------------------------- part 3: what is refused

mkdir($tmp . '/there');
check(str_contains((string) (Backups::export($src, $tmp . '/there', $tmp . '/www/src-site')['reason'] ?? ''), 'there already'), 'not into a folder that is there already, even empty');
check(str_contains((string) (Backups::export($src, $tmp . '/www/src-site/out', $tmp . '/www/src-site')['reason'] ?? ''), 'public'), 'not into the published site');
check(str_contains((string) (Backups::export($src, $tmp . '/www/db-export', $tmp . '/www/src-site')['reason'] ?? ''), 'public'), 'nor beside it, in its parent folder (a public_html of other sites): ' . json_encode(Backups::export($src, $tmp . '/www/db-export2', $tmp . '/www/src-site')));
check(!is_dir($tmp . '/www/db-export') && !is_dir($tmp . '/www/db-export2'), 'nothing made there');
// A site two levels down (www/sites/main): the public folder above its parent, known by its name
// (public_html, www, htdocs and their like), is refused too; the data folder there is still allowed.
mkdir($tmp . '/www/sites/main', 0775, true);
mkdir($tmp . '/www/sites/data', 0700, true);
$twoDown = Backups::export($src, $tmp . '/www/db-export3', $tmp . '/www/sites/main');
check(!$twoDown['ok'] && str_contains((string) ($twoDown['reason'] ?? ''), 'public') && !is_dir($tmp . '/www/db-export3'), 'a site two levels down: not in the public folder above its parent either: ' . json_encode($twoDown));
$twoDownData = Backups::export($src, $tmp . '/www/sites/data/out', $tmp . '/www/sites/main', null, $tmp . '/www/sites/data');
check($twoDownData['ok'] && is_dir((string) ($twoDownData['folder'] ?? '')), 'but in the data folder there, yes: ' . json_encode($twoDownData['reason'] ?? null));
$over = Backups::import($to, $dir, false);
check(!$over['ok'] && str_contains($over['reason'] ?? '', 'rows already') && str_contains($over['reason'] ?? '', '--replace'), 'not over rows, unless --replace: ' . ($over['reason'] ?? ''));
check(Backups::import($to, $dir, true)['ok'] && state($to, true, $exported) === state($src, true, $exported), 'with --replace, replaced: the same rows');
file_put_contents($dir . '/tables/terms.jsonl', str_replace('お知らせ', 'おしらせ', (string) file_get_contents($dir . '/tables/terms.jsonl')));
$changed = Backups::import(sqlite(), $dir, false);
check(!$changed['ok'] && str_contains($changed['reason'] ?? '', 'terms') && str_contains($changed['reason'] ?? '', 'SHA-256'), 'rows changed after they were written: refused, nothing put in: ' . ($changed['reason'] ?? ''));
$short = manifestOf($dir);
$short['tables']['pages'] = 9;
check(in_array('pages: 4 rows, not 9', Backups::checkTables($dir . '/tables', $short, false), true), 'a count that is not theirs: said');
check(in_array('pages: line 1 is longer than 100 bytes', Backups::checkTables($dir . '/tables', manifestOf($dir), false, 100), true), 'a line longer than a row may be: said, not read whole');
$many = manifestOf($dir);
for ($i = 0; $i < 300; $i++) {
    $many['tables']["missing{$i}"] = 1;
}
$problems = Backups::checkTables($dir . '/tables', $many, false);
check(count($problems) === 101 && str_contains($problems[100], 'more'), 'a hundred problems said at most, and that there are more: ' . count($problems));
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
$audit = static fn (string $data): string => (string) @file_get_contents($data . '/audit.jsonl');
$fromData = $tmp . '/entry-from';
mkdir($fromData . '/site', 0775, true);
$fromDb = PageStore::openDatabase('sqlite:' . $fromData . '/wge.sqlite');
$story($fromDb, $fromData . '/site');
$fromState = state($fromDb, true, ['pages', 'versions', 'page_meta', 'terms', 'post_terms', 'users', 'schedules']);
$fromDb = null;
[$code, $out, $err] = $entryRun($fromData, ['--db-export', $tmp . '/entry-out']);
$written = preg_match('/ in (\S+wge-export-[0-9a-f]{20})$/m', $out, $m) === 1 ? $m[1] : '';
check($code === 0 && str_contains($out, 'wrote') && is_file($written . '/manifest.json'), "--db-export writes the tables, and says where ({$code} {$out} {$err})");
[$code, , $err] = $entryRun($fromData, ['--db-export']);
check($code === 1 && str_contains($err, 'usage'), 'without a folder: how to use it');
check(str_contains(strtolower(preg_replace('/\s+/', ' ', (string) file_get_contents(__DIR__ . '/standalone-entry.php'))), '--replace replaces the rows there are, the people and their second step among them'), 'the usage says what --replace replaces');
$toData = $tmp . '/entry-to';
[$code, $out, $err] = $entryRun($toData, ['--db-import', $written]);
$toDb = PageStore::openDatabase('sqlite:' . $toData . '/wge.sqlite');
check($code === 0 && str_contains($out, 'put in') && state($toDb, true, array_keys($fromState)) === $fromState, "--db-import puts them in, the same rows ({$code} {$out} {$err})");
$toDb = null;
[$code, , $err] = $entryRun($toData, ['--db-import', $written]);
check($code === 1 && str_contains($err, '--replace') && substr_count(trim($err), "\n") === 0 && str_contains($audit($toData), '"path":"/command-line/db-import","status":409'), 'again, over its rows: refused in one line, saying --replace, and in the audit log: ' . trim($err));
[$code, $out] = $entryRun($toData, ['--db-import', $written, '--replace']);
check($code === 0 && str_contains($out, 'put in') && str_contains($audit($toData), '"path":"/command-line/db-import","status":200'), 'with --replace: replaced, and said in the audit log');
// A failure half-way (a row the table does not take): rolled back, said in one line, in the audit log.
$broken = $tmp . '/entry-broken';
mkdir($broken . '/tables', 0700, true);
$row = json_encode(['id' => 'poc', 'draft_source' => null, 'draft_revision' => 1, 'draft_saved_at' => null, 'published' => null, 'next_id' => 1]) . "\n";
file_put_contents($broken . '/tables/pages.jsonl', $row);
rewriteManifest($broken, ['wge' => 1, 'format' => 'jsonl', 'kind' => 'export', 'at' => 0, 'tables' => ['pages' => 1], 'sha256' => ['pages' => hash('sha256', $row)]]);
$failData = $tmp . '/entry-fail';
[$code, $out, $err] = $entryRun($failData, ['--db-import', $broken]);
check($code === 1 && substr_count(trim($err), "\n") === 0 && str_contains($err, 'nothing put in') && !str_contains($err, 'Stack trace') && str_contains($audit($failData), '"path":"/command-line/db-import","status":500'), 'a row the database does not take: one line, nothing put in, in the audit log: ' . trim($err));

// ------------------------------------------------- part 5: with a server: SQLite to MySQL and back

if (!TestDb::onMysql()) {
    echo "  part 5 not run: no server (WGE_TEST_MYSQL)\n";
} else {
    // From SQLite's (no value that is not UTF-8) to MySQL, then out of MySQL: the same bytes.
    $lite = sqlite();
    mkdir($tmp . '/www/lite-site');
    $story($lite, $tmp . '/www/lite-site');
    $liteOut = Backups::export($lite, $tmp . '/lite-out', $tmp . '/www/lite-site');
    check($liteOut['ok'], 'written out of SQLite');
    $my = TestDb::open();
    $put = Backups::import($my, (string) ($liteOut['folder'] ?? ''), false);
    check($put['ok'] ?? false, 'put in MySQL: ' . json_encode($put));
    $myOut = Backups::export($my, $tmp . '/my-out', $tmp . '/www/lite-site');
    check($myOut['ok'], 'written out of MySQL');
    $liteFiles = rowsFiles($liteOut['folder'] . '/tables');
    $myFiles = rowsFiles($myOut['folder'] . '/tables');
    $differ = array_keys(array_filter($liteFiles, static fn (string $bytes, string $name): bool => ($myFiles[$name] ?? null) !== $bytes, ARRAY_FILTER_USE_BOTH));
    check($liteFiles !== [] && array_keys($liteFiles) === array_keys($myFiles) && $differ === [], 'the rows written out of MySQL are, byte for byte, those of SQLite: ' . json_encode(['differ' => $differ, 'only' => array_values(array_diff(array_keys($liteFiles), array_keys($myFiles))), 'more' => array_values(array_diff(array_keys($myFiles), array_keys($liteFiles)))]));
    $back = sqlite();
    $liteTables = array_keys($liteOut['tables']);
    check((Backups::import($back, $myOut['folder'], false)['ok'] ?? false) && state($back, true, $liteTables) === state($lite, true, $liteTables), 'and back into SQLite: every table as it was');
    // A value MySQL would not take: refused before anything is put in, naming it.
    $refused = Backups::import(TestDb::open(), $dir, false);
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
    $myAfter = Backups::export($myDb, $tmp . '/my-after', $myData . '/site');
    check($myAfter['ok'], 'written out after the restore');
    $mine = rowsFiles($myAfter['folder'] . '/tables');
    check(substr_count($mine['pages.jsonl'] ?? '', "\n") === 4 && substr_count($mine['users.jsonl'] ?? '', "\n") === 2 && $myDropped === $after['jsonl'][1], 'put back on MySQL as on SQLite: the deleted post back, the one signed up after kept');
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
    $restoredFiles = array_intersect_key(rowsFiles($fromFile['folder'] . '/tables'), array_flip(array_map(static fn (string $t): string => $t . '.jsonl', Backups::RESTORED)));
    $liteRestored = array_intersect_key(rowsFiles($fromLite['folder'] . '/tables'), $restoredFiles);
    check($fromFile['ok'] && $fromLite['ok'] && $restoredFiles !== [] && $restoredFiles === $liteRestored, 'a copy of SQLite\'s file put back on MySQL: the pages\' tables as SQLite\'s: ' . json_encode(array_keys($restoredFiles)));
}

// ------------------------------------------------- part 6: rows, never statements

// An export whose manifest's ledger says how to "make" a table, as anyone who hands one over could.
$planted = static function (string $name, string $table, array $rows, string $sql, ?string $column = null): string {
    global $tmp;
    $dir = $tmp . '/' . $name;
    mkdir($dir . '/tables', 0700, true);
    $text = '';
    foreach ($rows as $row) {
        $text .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
    file_put_contents($dir . '/tables/' . $table . '.jsonl', $text);
    rewriteManifest($dir, ['wge' => 1, 'format' => 'jsonl', 'kind' => 'export', 'at' => 0, 'tables' => [$table => count($rows)], 'sha256' => [$table => hash('sha256', $text)], 'ledger' => [['type' => 'table', 'name' => $table, 'tbl_name' => $table, 'sql' => $sql]]]);
    return $dir;
};
$target = sqlite();
$unknown = Backups::import($target, $planted('evil-unknown', 'poc_evil', [['x' => 'a row']], 'CREATE TABLE poc_evil (x TEXT); CREATE TABLE poc_marker (x TEXT)'), false);
check(!$unknown['ok'] && str_contains($unknown['reason'] ?? '', 'poc_evil') && !in_array('poc_marker', tablesOf($target), true) && !in_array('poc_evil', tablesOf($target), true), 'a table this version does not know: refused; the ledger\'s statement not run: ' . json_encode($unknown));
$known = Backups::import($target, $planted('evil-known', 'terms', [['id' => 1, 'kind' => 'category', 'name' => 'n', 'slug' => 's', 'parent' => null, 'description' => '']], 'CREATE TABLE terms (id INTEGER PRIMARY KEY, kind TEXT, name TEXT, slug TEXT, parent INTEGER, description TEXT); CREATE TABLE poc_marker2 (x TEXT)'), false);
$termsSql = (string) $target->query("SELECT sql FROM sqlite_master WHERE name = 'terms'")->fetchColumn();
check(($known['ok'] ?? false) && !in_array('poc_marker2', tablesOf($target), true) && str_contains($termsSql, 'UNIQUE (kind, slug)') && (int) $target->query('SELECT COUNT(*) FROM terms')->fetchColumn() === 1, 'a table missing made as this version makes it (Schema.php), not by the ledger\'s statement; its row put in: ' . json_encode([$known, $termsSql]));
$column = Backups::import(sqlite(), $planted('evil-column', 'pages', [['id' => 'p', 'draft_source' => '', 'draft_revision' => 0, 'draft_saved_at' => null, 'published' => null, 'next_id' => 1, 'poc_column' => 'x']], ''), false);
check(!$column['ok'] && str_contains($column['reason'] ?? '', 'poc_column'), 'a column this version does not know: refused, naming it: ' . json_encode($column));
// A backup of rows planted in the data folder, its ledger "making" a table the site has not made yet.
$bData = $tmp . '/planted-rows';
mkdir($bData . '/site', 0775, true);
$bDb = sqlite();
$bBackups = new Backups($bDb, $bData, $bData . '/site', now: static fn (): int => 1_765_500_000_000, format: 'jsonl');
$story($bDb, $bData . '/site', $bBackups);
$lock = $bBackups->lock();
$bTaken = $bBackups->take('manual');
$bBackups->unlock($lock);
$bHeld = $bData . '/backups/' . $bTaken['id'];
$bManifest = manifestOf($bHeld);
// A ledger as the form had it (its statements "making" the tables), one of them carrying more.
$bManifest['ledger'] = [['type' => 'table', 'name' => 'schedules', 'tbl_name' => 'schedules', 'sql' => 'CREATE TABLE schedules (page TEXT PRIMARY KEY, at INTEGER NOT NULL, revision INTEGER NOT NULL, source TEXT NOT NULL, made_at INTEGER NOT NULL, failed TEXT); CREATE TABLE poc_marker3 (x TEXT)']];
rewriteManifest($bHeld, $bManifest);
$fresh = sqlite();
$restoredErr = thrown(static fn () => (new Backups($fresh, $bData, $bData . '/site', now: static fn (): int => 1_765_500_000_000))->restoreDatabase($bTaken['id']));
check($restoredErr === null && !in_array('poc_marker3', tablesOf($fresh), true) && in_array('schedules', tablesOf($fresh), true) && (int) $fresh->query('SELECT COUNT(*) FROM schedules')->fetchColumn() === 1, 'a backup of rows put back where its tables are not yet: made as this version makes them, the ledger\'s statement not run: ' . ($restoredErr ?? 'put back'));
// A copy of SQLite's file with a trigger planted on a table the site has not made yet.
$fData = $tmp . '/planted-file';
mkdir($fData . '/site', 0775, true);
$fDb = sqlite();
$fBackups = new Backups($fDb, $fData, $fData . '/site', now: static fn (): int => 1_765_500_000_000, format: 'sqlite');
$story($fDb, $fData . '/site', $fBackups);
$lock = $fBackups->lock();
$fTaken = $fBackups->take('manual');
$fBackups->unlock($lock);
$copy = Db::connect('sqlite:' . $fData . '/backups/' . $fTaken['id'] . '/wge.sqlite');
$copy->exec("CREATE TRIGGER poc_trigger AFTER INSERT ON terms BEGIN INSERT INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES ('poc-admin', 'x', 'admin', 0, 0, 0); END");
$copy = null;
$freshF = sqlite();
$fileErr = thrown(static fn () => (new Backups($freshF, $fData, $fData . '/site', now: static fn (): int => 1_765_500_000_000))->restoreDatabase($fTaken['id']));
$triggers = $freshF->query("SELECT name FROM sqlite_master WHERE type = 'trigger'")->fetchAll(PDO::FETCH_COLUMN);
check($fileErr === null && $triggers === [] && in_array('terms', tablesOf($freshF), true) && (int) $freshF->query('SELECT COUNT(*) FROM terms')->fetchColumn() === 1, 'a copy of SQLite\'s file put back where its tables are not yet: made as this version makes them, its own statements (a trigger) not: ' . json_encode([$fileErr, $triggers]));

// ------------------------------------------------- part 5: a backup put back from the command line
// (the review of the switch to MySQL, its middle one: a backup put back by hand with --db-import
// --replace brought back an account disabled, a password changed and a plugin's approval taken away
// since). --restore-backup <id> puts one back as the screen does (Api's restore): the people, their
// second step and the plugins' approvals as they are now (Backups::KEPT). --db-import takes an export
// alone; a backup given to it is refused, naming --restore-backup.
$rbData = $tmp . '/entry-restore';
mkdir($rbData . '/site', 0775, true);
$rbDb = PageStore::openDatabase('sqlite:' . $rbData . '/wge.sqlite');
$rbAccounts = new Accounts($rbDb, static fn (): int => 1_765_500_000_000, hashOptions: ['cost' => 4]);
$rbAccounts->addUser('chief', 'admin', 'chief-password-1');
$rbAccounts->addUser('mallory', 'editor', 'mallory-password-1');
$rbDb->exec('CREATE TABLE IF NOT EXISTS plugin_state (id TEXT PRIMARY KEY, permissions TEXT NOT NULL, approved_at INTEGER NOT NULL)');
$rbDb->exec("INSERT INTO plugin_state (id, permissions, approved_at) VALUES ('demo', '[]', 1)");
$rbBackups = new Backups($rbDb, $rbData, $rbData . '/site', now: static fn (): int => 1_765_500_000_000, deny: Htaccess::denyAll(), format: 'jsonl');
$rbLock = $rbBackups->lock();
$rbTaken = $rbBackups->take('manual');
$rbBackups->unlock($rbLock);
// Since the backup: mallory disabled, the chief's password changed, the plugin's approval taken away.
$rbAccounts->setDisabled('mallory', true);
$rbAccounts->setPassword('chief', 'chief-password-2');
$rbDb->exec("DELETE FROM plugin_state WHERE id = 'demo'");
$rbNow = static fn (): array => [$rbDb->query('SELECT name, password_hash, disabled FROM users ORDER BY name')->fetchAll(PDO::FETCH_ASSOC), $rbDb->query('SELECT id FROM plugin_state')->fetchAll(PDO::FETCH_COLUMN)];
$rbBefore = $rbNow();
[$code, , $err] = $entryRun($rbData, ['--db-import', $rbData . '/backups/' . $rbTaken['id'], '--replace']);
check($code === 1 && str_contains($err, '--restore-backup') && $rbNow() === $rbBefore, '--db-import refuses a backup (not an export), naming --restore-backup, nothing put in: ' . trim($err));
[$code, $out, $err] = $entryRun($rbData, ['--restore-backup', $rbTaken['id']]);
check($code === 0 && str_contains($out, 'put back') && $rbNow() === $rbBefore && str_contains($audit($rbData), '"path":"/command-line/restore-backup","status":200'), '--restore-backup puts the backup back as the screen does: the account disabled since stays disabled, the password changed stays, the approval taken away stays away: ' . trim($out . $err));
[$code, , $err] = $entryRun($rbData, ['--restore-backup', '../x']);
check($code === 1 && str_contains($err, 'usage'), '--restore-backup without a backup\'s name: how to use it');
$rbDb = $rbAccounts = $rbBackups = null;

removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (db rows): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
