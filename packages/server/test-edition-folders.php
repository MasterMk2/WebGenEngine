<?php
// Tests for the editions kept each in its own folder of the site (docs/design/editions.md §14, the
// first stage): the names a folder may have and when one is free, where such an edition is written
// and seen whatever its state, its links (to the other years' folders, to its own blog), a past one
// written as a live one (and a past one at the root still read only), what the list says (each
// one's folder, the page put at the site's top, the last switch's kind), the page put at the top
// (TopPage) byte for byte, and a server that keeps none of them as it was: first with the rows put
// in the database by hand. Then, on a server of its own, the move to folders itself (§14.4): its look
// and what refuses it, a failure at each step put back byte for byte, the folder and the root after
// it (the pages put, the page at the top, a past one's link to a post reaching it), and taking it
// back (what refuses it, a failure put forward, the site as before byte for byte); then a switch while
// the live one is in its folder (§14.7): its look, a failure at each step put back, the folder of the
// one that was live not changed by a byte, no post moved, and its undo (the folder gone, the top sent
// back, to the words of a stopped site when that one is private since). The entry behind a
// front (trusted-front.php) runs with PHP's built-in server and is called as a front calls it; the
// command line is run as the operator runs it.
// Run: php packages/server/test-edition-folders.php

declare(strict_types=1);

require __DIR__ . '/SvcAuth.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/MovedPages.php';
require __DIR__ . '/StoppedPages.php';
require __DIR__ . '/TopPage.php';
// Editions::checkSettings reads names and languages as a site does (the page at the top from an edition's settings).
require __DIR__ . '/Site.php';
// The writes that wait for another's write lock (operations.md §8.2.2): EditionCopy::apply on a database of pages.
require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/EditionCopy.php';

use WebGenEngine\Server\EditionCopy;
use WebGenEngine\Server\Editions;
use WebGenEngine\Server\MovedPages;
use WebGenEngine\Server\StoppedPages;
use WebGenEngine\Server\SvcAuth;
use WebGenEngine\Server\TopPage;
use WebGenEngine\Source\SourceFormat;

$failures = 0;
$passes = 0;
function check(bool $ok, string $what): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL {$what}\n");
}

$entry = __DIR__ . '/trusted-front.php';
$tmp = sys_get_temp_dir() . '/wge-folders-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
$root = $tmp . '/site';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
$key = random_bytes(32);
file_put_contents($tmp . '/key', bin2hex($key));
$client = 'front-test';
$token = 'abcdefghijABCDEFGHIJ0123456789-_abcdefghijk';
$env = [
    'WGE_SVC_KEY_FILE' => $tmp . '/key',
    'WGE_SVC_CLIENT' => $client,
    'WGE_DATA' => $data,
    'WGE_SITE_DIR' => $root,
    'WGE_SITE_URL' => 'https://fest.example/',
    'WGE_SITE_NAME' => '合成の祭',
    'WGE_SITE_NAME_EN' => 'Synthetic fest',
    'WGE_SITE_LANGS' => 'ja,en',
    'WGE_BLOG_TITLE' => '合成の祭ブログ',
    'WGE_SITE_VERIFICATION' => $token,
    'WGE_PREVIEW_URL' => 'https://preview.fest.example/',
    'WGE_BACKUPS' => '0',
    'PATH' => (string) getenv('PATH'),
];

$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $n) {
        if ($n !== '.' && $n !== '..') {
            is_dir("{$dir}/{$n}") && !is_link("{$dir}/{$n}") ? $rm("{$dir}/{$n}") : @unlink("{$dir}/{$n}");
        }
    }
    @rmdir($dir);
};
// Registered before any section runs, so a fatal error in one still removes $tmp. $server is
// bound by reference: null until the server below starts, and whichever one runs at the end.
$server = null;
register_shutdown_function(static function () use (&$server, $tmp, $rm): void {
    if ($server !== null) {
        proc_terminate($server);
    }
    $rm($tmp);
});

/** Every file under $dir, by path, with its SHA-256. */
$snapshot = static function (string $dir): array {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $out[str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1))] = hash_file('sha256', $file->getPathname());
    }
    ksort($out);
    return $out;
};
$tablesOf = static function (PDO $db): array {
    return $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
};

// ------------------------------------------------- the names a folder may have

foreach (['2026', 'a', 'fest-2026', '0', str_repeat('a', 63)] as $name) {
    check(Editions::validFolder($name), 'a folder may be named ' . $name);
}
foreach (['', '-a', 'a-', 'A', '2026/x', 'a_b', 'xn--fest', 'media', 'blog', '_wge', '_view', "2026\n", str_repeat('a', 64), '.', '..', 'a.b', 7] as $name) {
    check(!Editions::validFolder($name), 'a folder is not named ' . json_encode($name));
}

// ------------------------------------------------- where an edition in a folder is, and when a folder is free

$memory = new PDO('sqlite::memory:');
$memory->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$unitRoot = $tmp . '/unit-site';
mkdir($unitRoot, 0775, true);
$unit = new Editions($memory, $tmp . '/unit-data', $unitRoot, 'https://fest.example/');
check(!$unit->foldersExist() && $unit->folders() === [], 'without the table, no edition is in a folder');
$unit->setFolder('x', null);
check(!$unit->foldersExist(), 'setting none makes no table');
$memory->exec("CREATE TABLE editions (id TEXT PRIMARY KEY, label TEXT NOT NULL, state TEXT NOT NULL, dir TEXT NOT NULL UNIQUE, archive_path TEXT UNIQUE, created_at INTEGER NOT NULL, switched_at INTEGER)");
$memory->exec("INSERT INTO editions VALUES ('2024', '2024', 'past', '.', '2024', 1, NULL), ('2025', '2025', 'past', 'editions/2025', '2025', 2, NULL), ('2026', '2026', 'live', 'editions/2026', NULL, 3, NULL), ('2027', '2027', 'preparing', 'editions/2027', NULL, 4, NULL)");
$unit->setFolder('2025', '2025');
$unit->setFolder('2026', 'fest-2026');
check($unit->foldersExist() && $unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'the table is made by the first folder set, a row for each');
$threw = false;
try {
    $unit->setFolder('2027', 'media');
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'a name a folder may not have is never set');
$threw = false;
try {
    $unit->setFolder('2027', '2025');
} catch (\PDOException) {
    $threw = true;
}
check($threw && $unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'a folder another edition has is refused, never taken from it');
$unit->setFolder('2026', 'fest-2026');
check($unit->folders() === ['2025' => '2025', '2026' => 'fest-2026'], 'an edition set to its own folder again keeps it');
$rows = [];
foreach ($unit->all() as $row) {
    $rows[$row['id']] = $row;
}
check($rows['2024']['folder'] === null && $rows['2025']['folder'] === '2025' && $rows['2026']['folder'] === 'fest-2026' && $rows['2027']['folder'] === null, 'each row says its folder, null where it has none');
check($unit->siteDirOf($rows['2026']) === $unitRoot . '/fest-2026' && $unit->siteUrlOf($rows['2026']) === 'https://fest.example/fest-2026/', 'the live one in its folder: written there and seen there');
check($unit->siteDirOf($rows['2025']) === $unitRoot . '/2025' && $unit->siteUrlOf($rows['2025']) === 'https://fest.example/2025/', 'a past one in its folder: the same');
check($unit->siteDirOf($rows['2024']) === $unitRoot . '/2024' && $unit->siteUrlOf($rows['2024']) === 'https://fest.example/2024/', 'a past one at the root\'s way: in its archive folder, as before');
check($unit->siteDirOf(Editions::placed($rows['2026'], 'past', 'other')) === $unitRoot . '/fest-2026', 'whatever its state, one in a folder is there');
check($unit->siteDirOf(['folder' => '2027'] + $rows['2027']) === $unitRoot . '/2027' && $unit->siteUrlOf(['folder' => '2027'] + $rows['2027']) === 'https://fest.example/2027/', 'a row given with its folder is taken as it says, before the table');
check($unit->siteDirOf(['folder' => null] + $rows['2026']) === $unitRoot, 'and a row given with none is at the root\'s way, whatever the table says');
$bare = $rows['2026'];
unset($bare['folder']);
check($unit->folderOf($bare) === 'fest-2026', 'a row without the key is read from the table');
$private = ['visibility_set' => 'private'] + $rows['2026'];
check($unit->siteDirOf($private) === $tmp . '/unit-data/editions/2026/private-site' && $unit->siteUrlOf($private) === null, 'a private one in a folder is written in its data, as a private one always is');
check(Editions::pastAtRoot($rows['2024']) && !Editions::pastAtRoot($rows['2025']) && !Editions::pastAtRoot($rows['2026']), 'only a past one at the root\'s way is read only');
$firsts = $unit->archiveFirsts();
sort($firsts);
$firstsBut = $unit->archiveFirsts('2026');
sort($firstsBut);
check($firsts === ['2024', '2025', 'fest-2026'] && $firstsBut === ['2024', '2025'], 'the first folders kept: the past ones\' and those of the editions in folders, the live one\'s too');

check($unit->folderTaken('2024') === 'edition' && $unit->folderTaken('2025') === 'edition' && $unit->folderTaken('fest-2026') === 'edition', 'taken: a past one\'s folder, another edition\'s folder');
check($unit->folderTaken('fest-2026', '2026') === null, 'but not by the edition itself');
check($unit->folderTaken('2027') === null, 'a name nothing has is free');
mkdir($unitRoot . '/img', 0775);
file_put_contents($unitRoot . '/robots.txt', "User-agent: *\n");
mkdir($unitRoot . '/empty', 0775);
check($unit->folderTaken('img') === 'root' && $unit->folderTaken('robots.txt') === 'root' && $unit->folderTaken('empty') === 'root', 'taken: anything at the root by that name, a folder empty or not, a file');
if (@symlink($tmp, $unitRoot . '/elsewhere') && @symlink($tmp . '/nothing-here', $unitRoot . '/gone')) {
    check($unit->folderTaken('elsewhere') === 'root' && $unit->folderTaken('gone') === 'root', 'taken: a link, one leading nowhere too');
}
$memory->exec('CREATE TABLE moved_pages (path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL)');
$memory->exec("INSERT INTO moved_pages VALUES ('access/index.html', '2024', 1, 'x')");
$memory->exec('CREATE TABLE moved_pages_hidden (path TEXT PRIMARY KEY, archive_path TEXT NOT NULL, switch_n INTEGER NOT NULL, sha256 TEXT NOT NULL, html TEXT NOT NULL)');
$memory->exec("INSERT INTO moved_pages_hidden VALUES ('kept/a.html', '2024', 1, 'x', '')");
check($unit->folderTaken('access') === 'stub' && $unit->folderTaken('kept') === 'stub', 'taken: the first folder of a page a switch put at the root, shown or kept apart');
$unit->setFolder('2026', null);
check($unit->folders() === ['2025' => '2025'], 'a folder set to none takes its row away');

// ------------------------------------------------- the page put at the top (TopPage)

$expected = "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
    . "<title>祭 &lt;&quot;合成&quot;&gt; &amp; &apos;展&apos;</title>\n"
    . "<meta name=\"robots\" content=\"noindex\">\n"
    . "<meta name=\"google-site-verification\" content=\"{$token}\">\n"
    . "<meta http-equiv=\"refresh\" content=\"0; url=2026/\">\n"
    . "</head>\n<body>\n"
    . "<p>祭 &lt;&quot;合成&quot;&gt; &amp; &apos;展&apos;は <a href=\"2026/\">2026/</a> にあります。</p>\n"
    . "<p lang=\"en\">Fest &lt;b&gt; is at <a href=\"2026/\">2026/</a>.</p>\n"
    . "</body>\n</html>\n";
check(TopPage::redirect('2026', '祭 <"合成"> & \'展\'', 'Fest <b>', $token) === $expected, 'the page that sends the reader on: its bytes, every value escaped');
$plain = TopPage::redirect('2026', '合成の祭', null, null);
check(!str_contains($plain, 'canonical') && !str_contains($plain, '<script') && !str_contains($plain, 'lang="en"') && !str_contains($plain, 'google-site-verification') && str_contains($plain, '<meta http-equiv="refresh" content="0; url=2026/">'), 'no canonical, no script; no English line nor token where there is none');
check(str_contains(TopPage::redirect('2026', null, null, null), '<title>2026/</title>') && str_contains(TopPage::redirect('2026', null, null, null), '<p>このサイトは <a href="2026/">2026/</a> にあります。</p>'), 'without the site\'s name: the folder\'s name alone');
$checked = ['blogTitle' => 'ブログ', 'siteName' => '合成の祭 2026', 'langs' => ['ja', 'en'], 'names' => ['en' => 'Synthetic fest 2026'], 'share' => [], 'google' => ['verification' => $token]];
check(TopPage::pageFor('redirect', '2026', $checked, true) === TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest 2026', $token), 'from the edition\'s settings: its name in each language and its token');
check(TopPage::pageFor('redirect', '2026', $checked, false) === TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest 2026', null), 'the token only while it is shown to everyone');
check(TopPage::pageFor('redirect', '2026', ['siteName' => ''] + $checked, true) === TopPage::redirect('2026', null, null, $token), 'a site without a name: the folder\'s name alone (never the blog\'s, never the name tag)');
check(TopPage::pageFor('stopped', '2026', $checked, true) === StoppedPages::pageFor($checked) && str_contains(StoppedPages::pageFor($checked), 'Synthetic fest 2026 is not available'), 'stopped: the words of a stopped site, the same bytes');
check(StoppedPages::pageFor(['siteName' => '', 'blogTitle' => 'ブログ', 'langs' => null, 'names' => []]) === StoppedPages::page('ブログ', null), 'the stopped site\'s words are as before');

$topDb = new PDO('sqlite::memory:');
$topDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$top = new TopPage($topDb);
$topRoot = $tmp . '/top-site';
mkdir($topRoot, 0775, true);
check(!$top->exists() && $top->row() === null && $top->state($topRoot) === null && $top->said($unit, $topRoot) === null, 'none put: no table, no row, nothing said');
$before = $top->snapshot($topRoot);
$a = TopPage::redirect('2025', '合成の祭', null, null);
$shaA = $top->put($topRoot, $a);
check($shaA === hash('sha256', $a) && file_get_contents($topRoot . '/index.html') === $a && !$top->exists(), 'put: the file, and its SHA-256 to record (no table yet)');
$top->restore($before, $topRoot, [$shaA]);
check(!file_exists($topRoot . '/index.html') && !$top->exists(), 'put back as it was: a page written where nothing was is taken away, and no table is made');
$top->put($topRoot, $a);
$top->record('2025', 'redirect', $shaA);
check($top->row() === ['path' => 'index.html', 'id' => '2025', 'kind' => 'redirect', 'sha256' => $shaA] && $top->isRecorded($topRoot) && $top->state($topRoot) === 'ok', 'recorded: its row, and the file as it was put');
$said = $top->said($unit, $topRoot);
check($said === ['id' => '2025', 'url' => 'https://fest.example/2025/', 'kind' => 'redirect', 'state' => 'ok'], 'what the list says of it: ' . json_encode($said));
$kept = $top->snapshot($topRoot);
$b = TopPage::redirect('2026', '合成の祭', null, null);
$shaB = $top->put($topRoot, $b);
$top->restore($kept, $topRoot, [$shaB]);
check(file_get_contents($topRoot . '/index.html') === $a && $top->row()['sha256'] === $shaA, 'a failure puts the page before back over the one written meanwhile');
$top->put($topRoot, $b);
$top->record('2026', 'redirect', $shaB);
$top->restore($kept, $topRoot);
check(file_get_contents($topRoot . '/index.html') === $a && $top->row()['id'] === '2025', 'and over one recorded meanwhile, the row as it was');
file_put_contents($topRoot . '/index.html', 'the operator\'s');
check(!$top->isRecorded($topRoot) && $top->state($topRoot) === 'changed', 'changed by hand: no longer WGE\'s');
$top->restore($kept, $topRoot, [$shaB]);
check(file_get_contents($topRoot . '/index.html') === 'the operator\'s', 'an operator\'s file is never written over when putting back');
$operators = $top->snapshot($topRoot);
check($operators['bytes'] === null && $operators['there'] === true, 'nor kept as WGE\'s');
check($top->remove($topRoot) === false && file_get_contents($topRoot . '/index.html') === 'the operator\'s' && $top->row() === null, 'taken away: the row only, the operator\'s file stays');
unlink($topRoot . '/index.html');
$top->record('2025', 'redirect', $shaA);
check($top->state($topRoot) === 'missing', 'nothing there: missing');
$top->put($topRoot, $a);
$stopped = TopPage::pageFor('stopped', '2025', $checked, true);
$top->record('2025', 'stopped', $top->put($topRoot, $stopped));
check(($top->said($unit, $topRoot)['stopped'] ?? null) === true && $top->said($unit, $topRoot)['kind'] === 'stopped', 'stopped: said so');
check($top->remove($topRoot) === true && !file_exists($topRoot . '/index.html') && $top->row() === null, 'taken away: the file as it was put, and the row');
$threw = false;
try {
    $top->record('2025', 'other', $shaA);
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'a kind not known is never recorded');

// ------------------------------------------------- writes that wait for another's write lock (operations.md §8.2.2)

// Each takes the write lock first (BEGIN IMMEDIATE): a read first in a plain BEGIN (an existing
// table's CREATE TABLE IF NOT EXISTS, a look in sqlite_master) made SQLite answer SQLITE_BUSY at
// once, without waiting. Another process holds BEGIN IMMEDIATE for 300 ms; each waits and goes
// through. Then each made to fail half way: nothing it wrote stays, and the connection takes a
// write and a transaction of its own after (none was left open: PHP 8.3's PDO does not know of one
// begun by exec).
if (TestDb::sqliteOnly('edition folders: writes that wait for another process\'s write lock')) {
    $busyFile = $tmp . '/busy.sqlite';
    $busyRoot = $tmp . '/busy-site';
    mkdir($busyRoot, 0775, true);
    $busyDb = TestDb::connect('sqlite:' . $busyFile);
    // Shorter than Db::BUSY_MS, longer than the lock held below.
    $busyDb->exec('PRAGMA busy_timeout = 3000');
    // $work run while another process holds the write lock for 300 ms: what it threw (null: nothing), the ms it took, and what the other said.
    $locked = static function (string $file, Closure $work): array {
        $held = TestDb::holdLock($file, 300);
        $t = hrtime(true);
        $error = null;
        try {
            $work();
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        $ms = (int) ((hrtime(true) - $t) / 1e6);
        return [$error, $ms, TestDb::endLock($held)];
    };
    $waited = static fn (array $r): bool => $r[0] === null && $r[1] >= 150 && $r[2] === '';
    $said = static fn (array $r): string => json_encode(['threw' => $r[0], 'ms' => $r[1], 'other' => $r[2]], JSON_UNESCAPED_UNICODE);
    // After a failure: a write and a transaction on the same connection, both seen from another (none left open).
    // One found open is rolled back before the answer, so it does not hold the lock and stall the
    // next holdLock into a fatal error: the sections after still report.
    $free = static function (PDO $db, string $file): string {
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS probe (n INTEGER NOT NULL)');
            $n = (int) $db->query('SELECT COUNT(*) FROM probe')->fetchColumn();
            $db->exec('INSERT INTO probe (n) VALUES (1)');
            $db->exec('BEGIN IMMEDIATE');
            $db->exec('INSERT INTO probe (n) VALUES (2)');
            $db->exec('COMMIT');
            $other = new PDO('sqlite:' . $file);
            $seen = (int) $other->query('SELECT COUNT(*) FROM probe')->fetchColumn();
            if ($seen === $n + 2) {
                return '';
            }
            $wrong = "another connection sees {$seen} rows, not " . ($n + 2);
        } catch (\Throwable $e) {
            $wrong = $e->getMessage();
        }
        try {
            $db->exec('ROLLBACK');
        } catch (\Throwable) {
            // None open.
        }
        return $wrong;
    };
    $stub = static function (string $path, string $bytes) use ($busyRoot): array {
        MovedPages::write($busyRoot . '/' . $path, $bytes);
        return ['path' => $path, 'archive_path' => '2025', 'switch_n' => 1, 'sha256' => hash('sha256', $bytes)];
    };

    // MovedPages: both tables there (a second time), so the first statement in each was a read.
    $moved = new MovedPages($busyDb);
    $moved->record(['a.html' => $stub('a.html', 'page a')]);
    $moved->recordHidden([]);
    $r = $locked($busyFile, static function () use ($moved, $busyRoot, &$hid): void {
        $hid = $moved->hide('2025', $busyRoot);
    });
    check($waited($r) && ($hid ?? null) === ['a.html'] && $moved->all() === [] && array_keys($moved->hidden()) === ['a.html'] && !file_exists($busyRoot . '/a.html'), 'MovedPages::hide waits for the lock and keeps the page apart: ' . $said($r));
    // Kept apart as hide() leaves it, whatever it did.
    $moved->forget(['a.html']);
    $moved->recordHidden([['path' => 'a.html', 'archive_path' => '2025', 'switch_n' => 1, 'sha256' => hash('sha256', 'page a'), 'html' => 'page a']]);
    @unlink($busyRoot . '/a.html');
    $r = $locked($busyFile, static function () use ($moved, $busyRoot, &$shown): void {
        $shown = $moved->show('2025', $busyRoot);
    });
    check($waited($r) && ($shown ?? null) === [['a.html'], []] && array_keys($moved->all()) === ['a.html'] && $moved->hidden() === [] && file_get_contents($busyRoot . '/a.html') === 'page a', 'MovedPages::show waits for the lock and puts the page back: ' . $said($r));
    $kept = $moved->snapshot($busyRoot);
    $moved->record(['b.html' => $stub('b.html', 'page b')]);
    $r = $locked($busyFile, static fn () => $moved->restore($kept, $busyRoot));
    check($waited($r) && $moved->all() === $kept['rows'], 'MovedPages::restore waits for the lock and puts the rows back: ' . $said($r));
    $moved->recordHidden([$stub('c.html', 'page c') + ['html' => 'page c']]);
    $keptHidden = $moved->hiddenSnapshot();
    $moved->recordHidden([$stub('d.html', 'page d') + ['html' => 'page d']]);
    $r = $locked($busyFile, static fn () => $moved->restoreHidden($keptHidden));
    check($waited($r) && $moved->hidden() === $keptHidden['rows'], 'MovedPages::restoreHidden waits for the lock and puts the rows back: ' . $said($r));

    // Each made to fail half way.
    $moved->record(['a.html' => $stub('a.html', 'page a')]);
    $before = $moved->all();
    $bad = $kept;
    $bad['rows']['e.html'] = ['path' => 'e.html', 'archive_path' => '2025', 'switch_n' => null, 'sha256' => 'x'];
    $threw = false;
    try {
        $moved->restore($bad, $busyRoot);
    } catch (\Throwable) {
        $threw = true;
    }
    check($threw && $moved->all() === $before, 'MovedPages::restore failing half way: the rows as they were');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);
    $busyDb->exec("CREATE TRIGGER no_forget BEFORE DELETE ON moved_pages BEGIN SELECT RAISE(ABORT, 'made to fail'); END");
    $hiddenBefore = $moved->hidden();
    $threw = false;
    try {
        $moved->hide('2025', $busyRoot);
    } catch (\Throwable) {
        $threw = true;
    }
    $busyDb->exec('DROP TRIGGER no_forget');
    check($threw && $moved->hidden() === $hiddenBefore && $moved->all() === $before && file_get_contents($busyRoot . '/a.html') === 'page a', 'MovedPages::hide failing half way: no row kept apart, the page where it was');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);
    $moved->recordHidden([$stub('f.html', 'page f') + ['html' => 'page f']]);
    unlink($busyRoot . '/f.html');
    $hiddenBefore = $moved->hidden();
    $busyDb->exec("CREATE TRIGGER no_unhide BEFORE DELETE ON moved_pages_hidden BEGIN SELECT RAISE(ABORT, 'made to fail'); END");
    $threw = false;
    try {
        $moved->show('2025', $busyRoot);
    } catch (\Throwable) {
        $threw = true;
    }
    $busyDb->exec('DROP TRIGGER no_unhide');
    check($threw && $moved->hidden() === $hiddenBefore && $moved->all() === $before, 'MovedPages::show failing half way: the rows as they were');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);
    $badHidden = $moved->hiddenSnapshot();
    $badHidden['rows']['g.html'] = ['path' => 'g.html', 'archive_path' => '2025', 'switch_n' => 1, 'sha256' => 'x', 'html' => null];
    $threw = false;
    try {
        $moved->restoreHidden($badHidden);
    } catch (\Throwable) {
        $threw = true;
    }
    check($threw && $moved->hidden() === $hiddenBefore, 'MovedPages::restoreHidden failing half way: the rows as they were');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);

    // StoppedPages::restore: its table there, so clear() read sqlite_master first.
    $stoppedBusy = new StoppedPages($busyDb);
    $stoppedBusy->record(['s.html' => hash('sha256', 's')]);
    $keptStopped = $stoppedBusy->snapshot($busyRoot);
    $stoppedBusy->record(['t.html' => hash('sha256', 't')]);
    $r = $locked($busyFile, static fn () => $stoppedBusy->restore($keptStopped, $busyRoot));
    check($waited($r) && $stoppedBusy->all() === ['s.html' => hash('sha256', 's')], 'StoppedPages::restore waits for the lock and puts the rows back: ' . $said($r));
    $before = $stoppedBusy->all();
    $threw = false;
    try {
        $stoppedBusy->restore(['rows' => ['u.html' => hash('sha256', 'u'), 'v.html' => null], 'bytes' => []], $busyRoot);
    } catch (\Throwable) {
        $threw = true;
    }
    check($threw && $before !== [] && $stoppedBusy->all() === $before, 'StoppedPages::restore failing half way: the rows as they were');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);

    // TopPage::restore: its table there, so make() read first.
    $topBusy = new TopPage($busyDb);
    $topBusy->record('2025', 'redirect', hash('sha256', 'top 2025'));
    $keptTop = $topBusy->snapshot($busyRoot);
    $topBusy->record('2026', 'redirect', hash('sha256', 'top 2026'));
    $r = $locked($busyFile, static fn () => $topBusy->restore($keptTop, $busyRoot));
    check($waited($r) && ($topBusy->row()['id'] ?? null) === '2025', 'TopPage::restore waits for the lock and puts the row back: ' . $said($r));
    $before = $topBusy->row();
    $threw = false;
    try {
        $topBusy->restore(['made' => true, 'row' => ['path' => 'index.html', 'id' => '2027', 'kind' => 'other', 'sha256' => 'x'], 'bytes' => null, 'there' => false], $busyRoot);
    } catch (\Throwable) {
        $threw = true;
    }
    check($threw && $before !== null && $topBusy->row() === $before, 'TopPage::restore failing half way: the row as it was');
    check(($e = $free($busyDb, $busyFile)) === '', 'and no transaction left open: ' . $e);

    // EditionCopy::apply, into a database with the pages' tables (as Editions::make opens it); read
    // back by a stand-in for the new edition's Api (each page a page).
    $copyFile = $tmp . '/copy.sqlite';
    $copyDb = TestDb::open('sqlite:' . $copyFile);
    $copyDb->exec('PRAGMA busy_timeout = 3000');
    $reader = new class ($copyDb) {
        public function __construct(private readonly PDO $db)
        {
        }

        public function forCopy(): array
        {
            $pages = [];
            foreach ($this->db->query('SELECT id FROM pages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $pages[(string) $id] = ['kind' => 'page'];
            }
            return ['pages' => $pages];
        }
    };
    $copySite = $tmp . '/copy-site';
    $copier = new EditionCopy($unit, static fn (array $row): array => ['api' => $reader, 'db' => $copyDb, 'siteDir' => $copySite], SourceFormat::fromSchemaFile(dirname(__DIR__) . '/source/schema.json'));
    $page = static fn (?string $title): array => ['kind' => 'page', 'source' => "<Text>a</Text>\n", 'meta' => ['title' => $title, 'date' => '', 'description' => '', 'path' => null, 'seoTitle' => '', 'noindex' => 0]];
    $copyPlan = static fn (array $take): array => ['take' => $take, 'design' => null, 'media' => [], 'mediaDir' => $tmp . '/no-media'];
    $copied = [];
    $r = $locked($copyFile, static fn () => $copier->apply($copyPlan(['about' => $page('About')]), ['id' => '2027'], $copied));
    $ids = static fn (string $table): array => $copyDb->query("SELECT id FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check($waited($r) && $ids('pages') === ['about'] && $ids('page_meta') === ['about'], 'EditionCopy::apply waits for the lock and writes the pages: ' . $said($r));
    $before = [$ids('pages'), $ids('page_meta')];
    $threw = false;
    try {
        // b1 written, then b2's title, null, refused.
        $copier->apply($copyPlan(['b1' => $page('B1'), 'b2' => $page(null)]), ['id' => '2027'], $copied);
    } catch (\Throwable) {
        $threw = true;
    }
    check($threw && [$ids('pages'), $ids('page_meta')] === $before, 'EditionCopy::apply failing half way: no page it wrote stays');
    check(($e = $free($copyDb, $copyFile)) === '', 'and no transaction left open: ' . $e);
    unset($busyDb, $copyDb, $moved, $stoppedBusy, $topBusy, $copier, $reader);
}

// ------------------------------------------------- the server and the command line

$port = 0;
$server = null;
for ($try = 0; $try < 20 && $server === null; $try++) {
    $port = random_int(20000, 45000);
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, $entry], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, null, $env);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100_000);
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($sock !== false) {
            fclose($sock);
            $up = true;
        }
    }
    if ($up && proc_get_status($proc)['running']) {
        $server = $proc;
    } else {
        proc_terminate($proc);
    }
}
if ($server === null) {
    fwrite(STDERR, "cannot start PHP's built-in server\n");
    exit(1);
}

/** @return array{0: int, 1: array<string, mixed>|null, 2: string} */
$request = static function (string $method, string $path, ?array $json = null) use ($key, $client, &$port): array {
    $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $actor = 'tester';
    $headers = [
        'x-svc-client' => $client,
        'x-svc-timestamp' => $ts,
        'x-svc-nonce' => $nonce,
        'x-svc-actor' => $actor,
        'x-svc-signature' => SvcAuth::sign($key, $client, $method, $path, $ts, $nonce, $actor, $body),
    ];
    if ($json !== null) {
        $headers += ['content-type' => 'application/json', 'x-wge-request' => '1'];
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 60]]);
    $out = @file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }
    $out = $out === false ? '' : $out;
    $decoded = json_decode($out, true);
    return [$status, is_array($decoded) ? $decoded : null, $out];
};
$post = static fn (string $path, array $json): array => $request('POST', $path, $json);
$get = static fn (string $path): array => $request('GET', $path);

/** @return array{0: int, 1: string, 2: string} exit code, standard output, standard error */
$cli = static function (array $args) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY, $entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
$publish = static function (string $prefix, string $id, string $source, ?array $meta) use ($post): bool {
    [$s1] = $post($prefix . '/api/pages/' . $id . '/load', ['initialSource' => $source] + ($meta === null ? [] : ['meta' => $meta]));
    [$s2] = $post($prefix . '/api/pages/' . $id . '/publish', ['revision' => 0]);
    return $s1 === 200 && $s2 === 200;
};
$database = static function () use ($data): PDO {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
};
$listed = static function () use ($get): array {
    [$status, $body] = $get('/api/editions');
    $by = [];
    foreach ($body['editions'] ?? [] as $said) {
        $by[$said['id']] = $said;
    }
    return [$status, $body ?? [], $by];
};
/** The page at the top for the edition $id (in its folder $id, not the first), from its site.json as it is now. */
$topFor = static function (string $id, string $kind, bool $public) use (&$data): string {
    $read = Editions::readSettings($data . '/editions/' . $id . '/' . Editions::SETTINGS_FILE);
    $checked = is_array($read) ? Editions::checkSettings(static fn (string $k): string => $read[$k] ?? '', static fn (string $k): string => $k) : null;
    return TopPage::pageFor($kind, $id, is_array($checked) ? $checked : null, $public);
};
/** The page at the top as recorded: its row's edition, kind and SHA-256. */
$topRecorded = static function () use (&$data): ?array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    $r = $db->query("SELECT id, kind, sha256 FROM top_page WHERE path = 'index.html'")->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};
/**
 * The addresses in the page at $page (a path from the site's root) that do not reach a file of the
 * site (resolved from the page's folder, a folder meaning its index.html).
 */
$reach = static function (string $page) use ($root): array {
    $html = (string) file_get_contents($root . '/' . $page);
    preg_match_all('#(?:href|src)="([^"]*)"#', $html, $m);
    $missing = [];
    foreach ($m[1] as $ref) {
        $ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($ref === '' || preg_match('#^(?:[a-z]+:|//|\#)#i', $ref) === 1) {
            continue;
        }
        $path = (string) preg_replace('/[?#].*$/s', '', $ref);
        $parts = dirname($page) === '.' ? [] : explode('/', dirname($page));
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    $missing[] = $ref . ' (leaves the site)';
                    continue 2;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $full = $root . '/' . implode('/', $parts);
        if ($path === '' || str_ends_with($path, '/') || is_dir($full)) {
            $full = rtrim($full, '/') . '/index.html';
        }
        if (!is_file($full)) {
            $missing[] = $ref;
        }
    }
    return array_values(array_unique($missing));
};

// ------------------------------------------------- a server that keeps no edition in a folder: as before

check($publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2024</Heading>\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), 'the site as it is: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2024</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), 'the site as it is: a page in a folder');
check($publish('', 'hello', "<Text>2024 年のこんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2024-10-01']), 'the site as it is: a post');
[$code, , $err] = $cli(['--edition-create', '2026', '--label', '2026 年のサイト', '--first', '2024', '--first-label', '2024 年のサイト', '--site-name', '合成の祭 2026']);
check($code === 0, 'the first edition named, and 2026 made: ' . $err);
[$code, , $err] = $cli(['--edition-create', '2025', '--label', '2025 年のサイト', '--site-name', '合成の祭 2025']);
check($code === 0, '2025 made: ' . $err);
$root0 = $snapshot($root);
check(isset($root0['index.html'], $root0['info/a.html'], $root0['blog/hello/index.html'], $root0['sitemap.xml']), 'the live site is written at the root');
$db = $database();
$tables0 = $tablesOf($db);
unset($db);
check(!in_array(Editions::FOLDERS, $tables0, true) && !in_array(TopPage::TABLE, $tables0, true), 'no table of folders nor of the page at the top is made');
[$status, $list0, $by0] = $listed();
check($status === 200 && !array_key_exists('top', $list0) && array_key_exists('lastSwitch', $list0) && $list0['lastSwitch'] === null, 'the list says no page at the top, no switch');
check(array_filter($by0, static fn (array $said): bool => array_key_exists('folder', $said)) === [] && ($by0['2024']['url'] ?? null) === 'https://fest.example/' && ($by0['2026']['url'] ?? null) === 'https://preview.fest.example/2026/', 'no edition says a folder; their addresses as before');
[$code, $out] = $cli(['--edition-visibility-check']);
$report = json_decode($out, true);
check($code === 0 && ($report['ok'] ?? null) === true && ($report['folders'] ?? null) === [] && ($report['topPage'] ?? null) === false, 'the check before going back: nothing in folders, no page at the top (0)');
// Where the top sends is not for a server whose live one is at the root: refused, nothing made.
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
check($status === 409 && ($body['reason'] ?? null) === 'not-folders', 'the top\'s target is not chosen without folders: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$code, $out] = $cli(['--edition-top', '2025']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'not-folders', 'nor on the command line');
[$status] = $post('/api/editions/top', ['id' => 'Not an id']);
[$status2] = $get('/api/editions/top');
check($status === 400 && $status2 === 405, 'an id that is none: 400; only POST');
[$code] = $cli(['--rebuild']);
[$code2] = $cli(['--cron']);
$db = $database();
// Cron's own record is made by its first run, as always.
$tables1 = array_values(array_diff($tablesOf($db), ['cron_runs']));
check($code === 0 && $code2 === 0 && $snapshot($root) === $root0 && $tables1 === array_values(array_diff($tables0, ['cron_runs'])), 'writing every edition again and cron: not a byte of the site changes, and no table is made: ' . json_encode([array_keys(array_diff_assoc($snapshot($root), $root0)), array_diff($tables1, $tables0)]));
unset($db);

// ------------------------------------------------- each in its folder (the rows put as the move to folders will put them)

// 2024 (the first) past at the root's way, in 2024/; 2025 past in its folder 2025/; 2026 live in its
// folder 2026/. The live one leaves first (one live edition at most).
$db = $database();
$db->exec("UPDATE editions SET state = 'past', archive_path = '2024' WHERE id = '2024'");
$db->exec("UPDATE editions SET state = 'past', archive_path = '2025' WHERE id = '2025'");
$db->exec("UPDATE editions SET state = 'live' WHERE id = '2026'");
$db->exec('CREATE TABLE edition_folders (id TEXT PRIMARY KEY, folder TEXT NOT NULL UNIQUE, since INTEGER NOT NULL)');
$db->exec("INSERT INTO edition_folders VALUES ('2025', '2025', 1), ('2026', '2026', 1)");
unset($db);
// What 2024 wrote at the root is no edition's now: taken away, and 2024 written again in its folder.
foreach (scandir($root) ?: [] as $name) {
    if ($name !== '.' && $name !== '..') {
        is_dir($root . '/' . $name) ? $rm($root . '/' . $name) : unlink($root . '/' . $name);
    }
}
[$code, $out, $err] = $cli(['--rebuild', '--edition', '2024']);
check($code === 0 && is_file($root . '/2024/index.html') && is_file($root . '/2024/info/a.html') && !is_dir($root . '/2024/blog'), 'a past one at the root\'s way: written in its folder, without its blog, as before: ' . $err);

$top26 = "<Section>\n  <Heading level=\"1\">合成の祭 2026</Heading>\n  <Text><Link href=\"/2025/\">2025 年</Link>・<Link href=\"/2024/\">2024 年</Link>・<Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/\">トップ</Link></Text>\n</Section>\n";
check($publish('', 'top', $top26, ['title' => 'トップ', 'path' => 'index.html']), '2026, live in its folder: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2026</Heading>\n  <Text><Link href=\"/\">トップ</Link>・<Link href=\"/2025/\">2025 年</Link>・<Link href=\"/blog/news26/\">記事</Link></Text>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), '2026: a page in a folder');
check($publish('', 'news26', "<Text>2026 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2026-10-01']), '2026: a post');
check($publish('/e/2025', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2025</Heading>\n  <Text><Link href=\"/2026/\">2026 年</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2025, past in its folder, is written: its first page');
check($publish('/e/2025', 'report25', "<Text>2025 年の報告</Text>\n", ['title' => '報告', 'date' => '2025-12-01']), '2025: a post, after it became past');
[$status, $body] = $post('/e/2024/api/pages/top/load', ['initialSource' => '', 'meta' => ['title' => 't', 'path' => 'index.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-past', 'a past one at the root\'s way is still read only');

$site = $snapshot($root);
foreach (['2026/index.html', '2026/info/a.html', '2026/blog/index.html', '2026/blog/news26/index.html', '2026/blog/feed.xml', '2026/sitemap.xml', '2026/style.css', '2025/index.html', '2025/blog/report25/index.html', '2025/blog/feed.xml', '2025/sitemap.xml'] as $path) {
    check(isset($site[$path]), 'written in its folder: ' . $path);
}
check(array_filter(array_keys($site), static fn (string $p): bool => !str_contains($p, '/')) === [], 'nothing is written at the root itself: ' . implode(' ', array_filter(array_keys($site), static fn (string $p): bool => !str_contains($p, '/'))));
$html26 = (string) file_get_contents($root . '/2026/index.html');
check(str_contains($html26, 'href="../2025/"') && str_contains($html26, 'href="../2024/"'), 'its links to the other years\' folders go up to the root');
check(str_contains($html26, 'href="info/a.html"') && str_contains($html26, 'href="blog/"') && !str_contains($html26, 'href="../blog/"'), 'its own pages and its own blog stay in its folder');
check($reach('2026/index.html') === [] && $reach('2026/info/a.html') === [] && $reach('2025/index.html') === [] && $reach('2026/blog/news26/index.html') === [], 'every link reaches a file: ' . json_encode([$reach('2026/index.html'), $reach('2026/info/a.html'), $reach('2025/index.html'), $reach('2026/blog/news26/index.html')]));
check(str_contains($html26, '<link rel="canonical" href="https://fest.example/2026/">') && str_contains((string) file_get_contents($root . '/2026/sitemap.xml'), '<loc>https://fest.example/2026/info/a.html</loc>'), 'its addresses are its folder\'s');
check(str_contains($html26, '<meta name="google-site-verification" content="' . $token . '">') && str_contains((string) file_get_contents($root . '/2025/index.html'), 'google-site-verification'), 'its top page has its token, a past one in its folder\'s too');
check(!str_contains((string) file_get_contents($root . '/2024/index.html'), 'google-site-verification'), 'a past one at the root\'s way has none, as before');
check(str_contains((string) file_get_contents($root . '/2026/blog/feed.xml'), 'https://fest.example/2026/blog/news26/'), 'its feed says its blog\'s addresses');
[$status, $body] = $post('/api/pages/odd/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => '2025/x.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'path-reserved', 'a page of the live one never takes another year\'s folder\'s name');
[$status, $body] = $post('/e/2025/api/pages/odd/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => '2024/x.html']]);
check($status === 409 && ($body['reason'] ?? null) === 'path-reserved', 'nor a page of a past one in its folder');
[$status, $body] = $post('/e/2025/api/pages/odd2/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['title' => 'x', 'path' => 'blog-notes/x.html']]);
check($status === 200, 'a name of its own is its own');
[$status, $ping] = $get('/e/2025/api/ping');
check($status === 200 && ($ping['siteUrl'] ?? null) === 'https://fest.example/2025/' && ($ping['edition']['state'] ?? null) === 'past', 'a past one in its folder is seen there');
check(($ping['edition']['folder'] ?? null) === '2025', 'ping names its folder (the editor says it may be edited): ' . json_encode($ping['edition'] ?? null, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- a past one in its folder: its settings, theme and types

[$status, $settings] = $get('/api/editions/2025/settings');
check($status === 200 && ($settings['settings']['name'] ?? null) === '合成の祭 2025', 'its settings are read');
[$status, $body] = $post('/api/editions/2025/settings', ['settings' => ['name' => '合成の祭 2025（報告）'] + $settings['settings'], 'expectedHash' => $settings['hash']]);
check($status === 200 && ($body['ok'] ?? null) === true && ($body['edition']['url'] ?? null) === 'https://fest.example/2025/', 'and changed: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(str_contains((string) file_get_contents($root . '/2025/index.html'), '合成の祭 2025（報告）'), 'its pages are written again with them');
[$status, $theme] = $get('/api/editions/2025/theme');
[$status2, $body] = $post('/api/editions/2025/theme', ['theme' => $theme['theme'] ?? null, 'expectedHash' => $theme['hash'] ?? null]);
check($status === 200 && $status2 === 200 && ($body['ok'] ?? null) === true, 'its theme is written, never refused for being past: ' . $status2 . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, $types] = $get('/api/editions/2025/types');
[$status, $body] = $post('/api/editions/2025/types', ['types' => ['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], 'expectedHash' => $types['hash'] ?? null, 'dryRun' => true]);
check($status === 200 && ($body['ok'] ?? null) === true, 'nor its types: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
foreach (['theme', 'types', 'theme/restore'] as $what) {
    [$status, $body] = $post('/api/editions/2024/' . $what, []);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-past', 'a past one at the root\'s way: its ' . $what . ' refused, as before');
}

// ------------------------------------------------- cron and --rebuild

$db = $database();
$db->exec('DELETE FROM cron_runs');
unset($db);
[$code, , $err] = $cli(['--cron']);
$db = $database();
$cronReport = json_decode((string) $db->query('SELECT report FROM cron_runs ORDER BY started_at DESC LIMIT 1')->fetchColumn(), true);
unset($db);
check($code === 0 && isset($cronReport['editions']['2025']) && !isset($cronReport['editions']['2024']) && !isset($cronReport['editions']['2026']), 'cron runs the past one in its folder too (the live one as the site), not the one at the root\'s way: ' . $err . json_encode($cronReport['editions'] ?? null));
$site1 = $snapshot($root);
[$code, $out, $err] = $cli(['--rebuild']);
check($code === 0 && substr_count($out, 'wrote') === 3 && $snapshot($root) === $site1, 'writing every edition again gives the same bytes, each in its folder: ' . $err);

// ------------------------------------------------- what the list says

[$status, $list, $by] = $listed();
check($status === 200 && ($by['2026']['folder'] ?? null) === '2026' && ($by['2026']['url'] ?? null) === 'https://fest.example/2026/' && ($by['2026']['state'] ?? null) === 'live', 'the live one: its folder and its address');
check(($by['2025']['folder'] ?? null) === '2025' && ($by['2025']['url'] ?? null) === 'https://fest.example/2025/' && ($by['2025']['archivePath'] ?? null) === '2025', 'the past one in its folder: the same, its archive path its folder');
check(!array_key_exists('folder', $by['2024'] ?? []) && ($by['2024']['url'] ?? null) === 'https://fest.example/2024/', 'the past one at the root\'s way says none');
check(!array_key_exists('top', $list), 'no page at the top yet: none said');
$pageTop = TopPage::redirect('2026', '合成の祭 2026', 'Synthetic fest', $token);
file_put_contents($root . '/index.html', $pageTop);
$db = $database();
$db->exec("CREATE TABLE top_page (path TEXT PRIMARY KEY, id TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('redirect', 'stopped')), sha256 TEXT NOT NULL)");
$db->prepare("INSERT INTO top_page VALUES ('index.html', '2026', 'redirect', ?)")->execute([hash('sha256', $pageTop)]);
$db->exec('CREATE TABLE edition_switches (n INTEGER PRIMARY KEY, at INTEGER NOT NULL, from_id TEXT NOT NULL, to_id TEXT NOT NULL, archive_path TEXT NOT NULL, record TEXT NOT NULL, undone_at INTEGER)');
$db->exec("INSERT INTO edition_switches VALUES (1, 5, '2024', '2025', '2024', '{}', NULL)");
unset($db);
[, $list] = $listed();
check(($list['top'] ?? null) === ['id' => '2026', 'url' => 'https://fest.example/2026/', 'kind' => 'redirect', 'state' => 'ok'], 'the page at the top: where it sends, what it is, as it was put: ' . json_encode($list['top'] ?? null));
check(is_array($list['lastSwitch'] ?? null) && !array_key_exists('kind', $list['lastSwitch']) && !array_key_exists('folder', $list['lastSwitch']), 'a switch of the root\'s way says no kind, as before');
$db = $database();
$db->exec("INSERT INTO edition_switches VALUES (2, 6, '2026', '2026', '2026', '{\"kind\":\"folders\",\"folder\":\"2026\"}', NULL)");
unset($db);
[, $list] = $listed();
check(($list['lastSwitch']['kind'] ?? null) === 'folders' && ($list['lastSwitch']['folder'] ?? null) === '2026' && ($list['lastSwitch']['n'] ?? null) === 2, 'the move to folders says its kind and folder');
[$code] = $cli(['--rebuild']);
[, $list] = $listed();
check($code === 0 && (string) file_get_contents($root . '/index.html') === $pageTop && ($list['top']['state'] ?? null) === 'ok', '--rebuild never touches the page at the top');
file_put_contents($root . '/index.html', $pageTop . '<!-- by hand -->');
[, $list] = $listed();
check(($list['top']['state'] ?? null) === 'changed', 'changed by hand: said so');
unlink($root . '/index.html');
[, $list] = $listed();
check(($list['top']['state'] ?? null) === 'missing', 'taken away: said so');

// ------------------------------------------------- where the top sends: chosen (§14.6)

$index = $root . '/index.html';
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
$page25 = $topFor('2025', 'redirect', true);
check($status === 200 && ($body['changed'] ?? null) === true && ($body['top'] ?? null) === ['id' => '2025', 'url' => 'https://fest.example/2025/', 'kind' => 'redirect', 'state' => 'ok'], 'a past one in its folder chosen: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check((string) @file_get_contents($index) === $page25 && str_contains($page25, 'url=2025/') && str_contains($page25, '合成の祭 2025（報告）') && str_contains($page25, 'google-site-verification'), 'the page sends on to it, with its name and token, put again where nothing was');
check($topRecorded() === ['id' => '2025', 'kind' => 'redirect', 'sha256' => hash('sha256', $page25)], 'and is recorded');
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
check($status === 200 && ($body['changed'] ?? null) === false && (string) file_get_contents($index) === $page25, 'the same again: nothing changes');
[$status, $body] = $post('/api/editions/top', ['id' => '2024']);
check($status === 409 && ($body['reason'] ?? null) === 'top-target', 'a past one at the root\'s way is never the target');
[$status, $body] = $post('/api/editions/top', ['id' => 'nothing']);
check($status === 404 && ($body['reason'] ?? null) === 'edition-unknown', 'nor one that is not there');
// The live one in its folder, which the top does not send to: made private, the top stays.
[$status, $body] = $post('/api/editions/2026/visibility', ['visibility' => 'private']);
check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed' && str_contains((string) ($body['message'] ?? ''), 'このフォルダの公開をやめます'), 'the live one in its folder: its name tag asked, the folder said: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $post('/api/editions/2026/visibility', ['visibility' => 'private', 'confirm' => '2026 年のサイト']);
check($status === 200 && !file_exists($root . '/2026') && (string) file_get_contents($index) === $page25 && $topRecorded()['id'] === '2025', 'made private: its folder is served no more; the top is as it was: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $post('/api/editions/top', ['id' => '2026']);
check($status === 409 && ($body['reason'] ?? null) === 'top-target', 'a private one is never the target');
[$status] = $post('/api/editions/2026/visibility', ['visibility' => 'public']);
check($status === 200 && is_file($root . '/2026/index.html') && (string) file_get_contents($index) === $page25, 'shown again: its folder back; the top as it was');
// Chosen on the command line too: back to the live one.
[$code, $out, $err] = $cli(['--edition-top', '2026']);
$page26 = $topFor('2026', 'redirect', true);
check($code === 0 && (json_decode($out, true)['changed'] ?? null) === true && (string) file_get_contents($index) === $page26 && $topRecorded()['id'] === '2026', 'the command line sends it to the live one: ' . $err . $out);
// Changed by hand: never written over.
file_put_contents($index, 'by hand');
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
check($status === 409 && ($body['reason'] ?? null) === 'top-changed' && file_get_contents($index) === 'by hand' && $topRecorded()['id'] === '2026', 'the page at the top changed by hand: refused, never written over');
file_put_contents($index, $page26);

[$code, $out] = $cli(['--edition-visibility-check']);
$report = json_decode($out, true);
check($code === 1 && ($report['ok'] ?? null) === false && ($report['folders'] ?? null) === [['id' => '2025', 'folder' => '2025'], ['id' => '2026', 'folder' => '2026']] && ($report['topPage'] ?? null) === true && str_contains((string) ($report['message'] ?? ''), '2026-12-12'), 'the check before going back: the editions in folders and the page at the top (1)');

// ------------------------------------------------- the move to folders, for real (a server of its own)

// A server of its own: the rows put by hand above are no move's.
proc_terminate($server);
$server = null;
$data = $tmp . '/data2';
$root = $tmp . '/site2';
mkdir($data, 0775, true);
mkdir($root, 0775, true);
$env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $root] + $env;
for ($try = 0; $try < 20 && $server === null; $try++) {
    $port = random_int(20000, 45000);
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, $entry], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server2.log', 'a'], 2 => ['file', $tmp . '/server2.log', 'a']], $pipes, null, $env);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100_000);
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($sock !== false) {
            fclose($sock);
            $up = true;
        }
    }
    if ($up && proc_get_status($proc)['running']) {
        $server = $proc;
    } else {
        proc_terminate($proc);
    }
}
if ($server === null) {
    fwrite(STDERR, "cannot start PHP's built-in server again\n");
    exit(1);
}
/** @return array{0: int, 1: array<string, mixed>|null, 2: string} exit code, the report, standard error ($php: PHP's own options, -d …) */
$run = static function (array $args, array $more = [], array $php = []) use ($entry, $env): array {
    $proc = proc_open(array_merge([PHP_BINARY], $php, [$entry], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $report = json_decode((string) $out, true);
    return [$code, is_array($report) ? $report : null, (string) $err . (is_array($report) ? '' : (string) $out)];
};
$database = static function () use ($data): PDO {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
};
$db25 = static function () use ($data): PDO {
    $db = new PDO('sqlite:' . $data . '/editions/2025/wge.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
};
/** The server's tables of the editions as they are: the folders, the page at the top, the pages put, the switches. */
$state = static function () use ($database, $tablesOf): array {
    $db = $database();
    $tables = $tablesOf($db);
    $rows = static fn (string $table, string $order): array => in_array($table, $tables, true) ? $db->query('SELECT * FROM ' . $table . ' ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC) : [];
    return ['folders' => $rows('edition_folders', 'id'), 'top' => $rows('top_page', 'path'), 'moved' => $rows('moved_pages', 'path'), 'switches' => $rows('edition_switches', 'n')];
};
// A move and its undo each take a backup by hand, at most nine a second in a folder (Backups::newId).
$roomForBackups = static function () use ($data): void {
    $thisSecond = gmdate('Ymd-His') . '-manual';
    foreach ([$data . '/backups', ...(glob($data . '/editions/*/backups', GLOB_ONLYDIR) ?: [])] as $dir) {
        if (count(glob($dir . '/' . $thisSecond . '*') ?: []) >= 6) {
            usleep(1_000_000 - (int) (microtime(true) * 1_000_000) % 1_000_000 + 2_000);
            return;
        }
    }
};
$reasonsOf = static fn (?array $r): array => array_column($r['problems'] ?? [], 'reason');
// The same look at the links, in this site.
$reach = static function (string $page) use ($root): array {
    $html = (string) file_get_contents($root . '/' . $page);
    preg_match_all('#(?:href|src)="([^"]*)"#', $html, $m);
    $missing = [];
    foreach ($m[1] as $ref) {
        $ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($ref === '' || preg_match('#^(?:[a-z]+:|//|\#)#i', $ref) === 1) {
            continue;
        }
        $path = (string) preg_replace('/[?#].*$/s', '', $ref);
        $parts = dirname($page) === '.' ? [] : explode('/', dirname($page));
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    $missing[] = $ref . ' (leaves the site)';
                    continue 2;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $full = $root . '/' . implode('/', $parts);
        if ($path === '' || str_ends_with($path, '/') || is_dir($full)) {
            $full = rtrim($full, '/') . '/index.html';
        }
        if (!is_file($full)) {
            $missing[] = $ref;
        }
    }
    return array_values(array_unique($missing));
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

// 2024, the site as it is, then 2025 made live by a switch: 2024 is past at the root's way, in 2024/.
[, $m] = $post('/api/media', ['data' => base64_encode($png . '2024')]);
$pic24 = $m['src'] ?? '';
check($pic24 !== '' && $publish('', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2024</Heading>\n  <Image src=\"{$pic24}\" alt=\"会場\" />\n  <Text><Link href=\"/info/a.html\">案内</Link>・<Link href=\"/blog/hello/\">記事</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2024: its first page');
check($publish('', 'info', "<Section>\n  <Heading level=\"1\">案内 2024</Heading>\n</Section>\n", ['title' => '案内', 'path' => 'info/a.html']), '2024: a page in a folder');
check($publish('', 'hello', "<Text>2024 年のこんにちは</Text>\n", ['title' => 'はじめまして', 'date' => '2024-10-01']), '2024: a post');
[$code, , $err] = $run(['--edition-create', '2025', '--label', '2025 年のサイト', '--first', '2024', '--first-label', '2024 年のサイト', '--site-name', '合成の祭 2025']);
check($code === 0, '2025 made: ' . $err);
[, $m] = $post('/e/2025/api/media', ['data' => base64_encode($png . '2025')]);
$pic25 = $m['src'] ?? '';
check($pic25 !== '' && $publish('/e/2025', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2025</Heading>\n  <Image src=\"{$pic25}\" alt=\"会場\" />\n  <Text><Link href=\"/2024/\">2024 年</Link>・<Link href=\"/info/b.html\">案内</Link>・<Link href=\"/blog/\">ブログ</Link>・<Link href=\"/notes.txt\">メモ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2025: its first page');
check($publish('/e/2025', 'info-b', "<Section>\n  <Heading level=\"1\">案内 2025</Heading>\n  <Text><Link href=\"/\">トップ</Link>・<Link href=\"/blog/news25/\">記事</Link></Text>\n</Section>\n", ['title' => '案内', 'path' => 'info/b.html']), '2025: a page in a folder');
check($publish('/e/2025', 'news25', "<Text>2025 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2025-10-01']), '2025: a post');
[$code, $r, $err] = $run(['--edition-switch', '2025', '--archive-path', '2024', '--keep-posts', 'news25']);
check($code === 0, '2025 made live, 2024 kept in 2024/: ' . $err . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
file_put_contents($root . '/notes.txt', "the operator's notes\n");
file_put_contents($root . '/robots.txt', "User-agent: *\n");
$rootBefore = $snapshot($root);
$stateBefore = $state();
check(isset($rootBefore['index.html'], $rootBefore['info/b.html'], $rootBefore['info/a.html'], $rootBefore['blog/hello/index.html'], $rootBefore['blog/news25/index.html'], $rootBefore['sitemap.xml'], $rootBefore['2024/index.html'], $rootBefore['media/' . basename($pic25)]) && !isset($rootBefore['2024/blog/index.html']), 'the site before: 2025 at the root, its blog with both posts, 2024 in its folder, a page put at info/a.html');
check(str_contains((string) file_get_contents($root . '/2024/index.html'), 'href="../blog/hello/"'), 'the past one at the root\'s way links the blog at the root');

// ------------------------------------------------- the look first

$look = static fn (array $more): array => $post('/api/editions/folders', ['dryRun' => true] + $more);
[$status, $r] = $look(['folder' => '2025']);
check($status === 200 && ($r['ready'] ?? null) === true && ($r['problems'] ?? null) === [] && ($r['edition']['id'] ?? null) === '2025', 'the look: ready: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
check(($r['folder'] ?? null) === ['name' => '2025', 'url' => 'https://fest.example/2025/'] && ($r['top'] ?? null) === ['url' => 'https://fest.example/', 'target' => '2025'], 'it says the folder and the top');
$stubSample = array_column($r['stubs']['sample'] ?? [], 'to', 'path');
check(($stubSample['info/b.html'] ?? null) === '2025/info/b.html' && ($stubSample['blog/index.html'] ?? null) === '2025/blog/' && ($stubSample['blog/hello/index.html'] ?? null) === '2025/blog/hello/' && !isset($stubSample['index.html']) && !isset($stubSample['info/a.html']), 'the pages to put, with where each sends: ' . json_encode($stubSample));
check(in_array('notes.txt', array_column($r['outside'] ?? [], 'path'), true) && !in_array('blog/index.html', array_column($r['outside'] ?? [], 'path'), true), 'what its pages point to at the root is said (not its blog, which goes with it)');
check(in_array('robots.txt', array_column($r['rootOther'] ?? [], 'path'), true) && ($r['notes'] ?? []) !== [] && str_contains(implode(' ', $r['notes']), '2025/sitemap.xml'), 'the root\'s other files, and the sitemap to send again');
check(($r['broken'] ?? null) === ['count' => 1, 'items' => [['path' => 'notes.txt', 'pages' => ['index.html'], 'copyable' => true]]] && ($r['unread'] ?? null) === 0, 'the links that break as chosen, which stop nothing: ' . json_encode($r['broken'] ?? null, JSON_UNESCAPED_UNICODE));
foreach (['copy', 'retire'] as $way) {
    [, $r] = $look(['folder' => '2025', $way => ['notes.txt']]);
    check(($r['ready'] ?? null) === true && ($r['broken'] ?? null) === ['count' => 0, 'items' => []], 'none once it goes to the folder too: ' . $way);
}
check($snapshot($root) === $rootBefore && $state() === $stateBefore, 'the look changes nothing');
foreach (['Bad', 'media', 'blog', 'xn--a', '2025/x', '-a'] as $name) {
    [$status, $r] = $look(['folder' => $name]);
    check($status === 200 && ($r['ready'] ?? null) === false && in_array('folder-name', $reasonsOf($r), true), 'not a folder\'s name: ' . $name);
}
[, $r] = $look(['folder' => '2024']);
$taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
check(($taken[0]['by'] ?? null) === 'edition', 'taken by another edition: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
mkdir($root . '/spare', 0775);
foreach (['info', 'spare'] as $name) {
    [, $r] = $look(['folder' => $name]);
    $taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
    check(($taken[0]['by'] ?? null) === 'root', 'taken by what is at the root: ' . $name);
}
rmdir($root . '/spare');
if (@symlink($tmp, $root . '/elsewhere')) {
    [, $r] = $look(['folder' => 'elsewhere']);
    check(in_array('folder-taken', $reasonsOf($r), true), 'taken by a link at the root');
    unlink($root . '/elsewhere');
}
// The ledger without the top page: the root's index.html is then the operator's.
$db = $db25();
$topRow = $db->query("SELECT path, page FROM site_files WHERE path = 'index.html'")->fetch(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM site_files WHERE path = 'index.html'");
// And a page for addresses not found, in the ledger: never one that sends on.
$db->exec("INSERT INTO site_files (path, page) VALUES ('404.html', 'part-404')");
unset($db);
[, $r] = $look(['folder' => '2025']);
check(in_array('top-occupied', $reasonsOf($r), true), 'the operator\'s index.html at the root is never written over: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
check(!in_array('404.html', array_column($r['stubs']['sample'] ?? [], 'path'), true), 'no page is put at 404.html');
$db = $db25();
$db->exec("DELETE FROM site_files WHERE path = '404.html'");
$db->prepare('INSERT INTO site_files (path, page) VALUES (?, ?)')->execute([$topRow['path'], $topRow['page']]);
unset($db);
// A page of its ledger whose file is gone from the root (taken away by hand): its first folder is
// still the live one's (§14.2), never the folder's name.
$db = $db25();
$db->exec("INSERT INTO site_files (path, page) VALUES ('events/a.html', 'gone-by-hand')");
unset($db);
[, $r] = $look(['folder' => 'events']);
$taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
check(($taken[0]['by'] ?? null) === 'page' && ($taken[0]['id'] ?? null) === '2025' && ($taken[0]['path'] ?? null) === 'events/a.html', 'taken by a page of its own ledger, its file gone from the root: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
$db = $db25();
$db->exec("DELETE FROM site_files WHERE path = 'events/a.html'");
unset($db);
// Private (stopped): refused.
$db = $database();
$db->exec("CREATE TABLE IF NOT EXISTS edition_visibility (id TEXT PRIMARY KEY, visibility TEXT NOT NULL CHECK (visibility IN ('public', 'noindex', 'private')), since INTEGER, written TEXT)");
$db->exec("INSERT INTO edition_visibility (id, visibility, since, written) VALUES ('2025', 'private', 1, NULL)");
unset($db);
[, $r] = $look(['folder' => '2025']);
check($reasonsOf($r) === ['folder-private'], 'a private live one is refused');
$db = $database();
$db->exec("DELETE FROM edition_visibility WHERE id = '2025'");
unset($db);
// Not a site: its name taken away for a moment.
$settingsFile = $data . '/editions/2025/site.json';
$settingsBytes = (string) file_get_contents($settingsFile);
file_put_contents($settingsFile, json_encode(['name' => ''] + json_decode($settingsBytes, true), JSON_UNESCAPED_UNICODE));
[, $r] = $look(['folder' => '2025']);
check(in_array('not-a-site', $reasonsOf($r), true), 'a site without a name is refused: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
file_put_contents($settingsFile, $settingsBytes);
[$status, $r] = $post('/api/editions/folders', ['folder' => '2025', 'copy' => 'notes.txt']);
check($status === 400, 'copy is a list');
[$status, $r] = $post('/api/editions/folders', ['folder' => '2025', 'retire' => ['blog']]);
check($status === 422 && ($r['reason'] ?? null) === 'retire-path', 'its blog is never retired');
[$status, $r] = $post('/api/editions/folders', ['folder' => '2025']);
check($status === 422 && ($r['reason'] ?? null) === 'confirm-needed', 'without the name tag, nothing is done');
[$status, $r] = $post('/api/editions/folders', ['folder' => '2025', 'confirm' => '2024 年のサイト']);
check($status === 422 && ($r['reason'] ?? null) === 'confirm-needed', 'nor with another one\'s');
[$status, $r] = $get('/api/editions/folders');
check($status === 405, 'only POST');
check($snapshot($root) === $rootBefore && $state() === $stateBefore, 'nothing changed');

// ------------------------------------------------- a failure at each step: put back as it was

foreach (['archive', 'root', 'live', 'media', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $run(['--edition-folders', '--folder', '2025', '--copy', 'notes.txt', '--retire', 'robots.txt'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === true, 'made to fail at ' . $step . ': it says so, all put back: ' . $err . json_encode($r['errors'] ?? null));
    check($snapshot($root) === $rootBefore, 'made to fail at ' . $step . ': the site as it was, byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $rootBefore) + array_diff_assoc($rootBefore, $snapshot($root)))));
    check($state() === $stateBefore, 'made to fail at ' . $step . ': no folder, no page at the top, no switch recorded');
    check(glob($data . '/switch-removed/*') === [], 'made to fail at ' . $step . ': nothing kept aside is left');
}

/** Sets the source of the published version of the page $id in an edition's database; returns the one it had. */
$publishedSource = static function (PDO $db, string $id, string $source): string {
    $q = $db->prepare('SELECT v.id, v.source FROM versions v JOIN pages p ON p.id = v.page AND p.published = v.id WHERE p.id = ?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $db->prepare('UPDATE versions SET source = ? WHERE page = ? AND id = ?')->execute([$source, $id, $row['id']]);
    return (string) $row['source'];
};
// A page that cannot be made any more (its source unreadable since it was written): nothing at the
// root is taken off for it; the move stops, all put back.
$infoB = $publishedSource($db25(), 'info-b', "<Section>\n");
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025', '--copy', 'notes.txt', '--retire', 'robots.txt']);
check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === true && str_contains((string) ($r['message'] ?? ''), 'info-b'), 'a page that cannot be written in its folder: the move stops, all put back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $rootBefore && $state() === $stateBefore, 'and the site as it was, that page at the root byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $rootBefore) + array_diff_assoc($rootBefore, $snapshot($root)))));
$publishedSource($db25(), 'info-b', $infoB);
// The bytes taken off the root are kept on disk, never all in memory: a large file of its ledger, a
// PHP that may hold less than it, made to fail after the root changed: all put back. The root's
// sitemap.xml made large: one the folder has written again, so taken off the root (what is not
// written there is left at the root, never kept aside).
$sitemapBytes = (string) file_get_contents($root . '/sitemap.xml');
$bigFile = fopen($root . '/sitemap.xml', 'wb');
$chunk = str_repeat('0123456789abcdef', 65536);
for ($i = 0; $i < 80; $i++) {
    fwrite($bigFile, $chunk);
}
fclose($bigFile);
unset($chunk);
$withBig = $snapshot($root);
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025'], ['WGE_TEST_SWITCH_FAIL' => 'live'], ['-d', 'memory_limit=64M']);
check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === true, 'a file of 80 MiB taken off the root with 64 MiB of memory, made to fail: all put back: ' . $err . json_encode($r['errors'] ?? null));
check($snapshot($root) === $withBig && $state() === $stateBefore && glob($data . '/switch-removed/*') === [], 'the site as it was, byte for byte; nothing kept aside is left');
file_put_contents($root . '/sitemap.xml', $sitemapBytes);
check($snapshot($root) === $rootBefore, 'the site as it was');
// WGE_DATA on another file system than the site (no hard link from one to the other): the bytes
// taken off the root are copied aside and back, all put back.
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025'], ['WGE_TEST_SWITCH_FAIL' => 'live', 'WGE_TEST_SWITCH_IO' => 'link']);
check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === true, 'kept aside on another file system, made to fail: all put back: ' . $err . json_encode($r['errors'] ?? null));
check($snapshot($root) === $rootBefore && $state() === $stateBefore && glob($data . '/switch-removed/*') === [] && !file_exists($root . '/2025'), 'the site as it was, byte for byte; nothing kept aside is left; no folder');
// The disk full while the root's files are kept aside on another file system (the third copy half
// written): the half copy is never left; putting back, the first copy fails too, the others go on;
// the folder taken away makes room, and the one that failed is put back then.
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025'], ['WGE_TEST_SWITCH_IO' => 'link,copy:3,copy:4']);
check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === true, 'the disk full while kept aside and while put back: all put back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $rootBefore, 'and the site as it was, byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $rootBefore) + array_diff_assoc($rootBefore, $snapshot($root)))));
check($state() === $stateBefore && glob($data . '/switch-removed/*') === [] && !file_exists($root . '/2025'), 'no switch recorded, nothing kept aside left, no folder');
// The one that failed cannot be put back even then: the others are back, nothing half written at the
// root, its bytes whole where they were kept (nothing else there), the folder gone; it says so.
$roomForBackups();
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025'], ['WGE_TEST_SWITCH_IO' => 'link,copy:3,copy:4,copy:6']);
check($code === 1 && ($r['reason'] ?? null) === 'folders-failed' && ($r['recovered'] ?? null) === false && count($r['errors'] ?? []) === 1 && str_contains((string) ($r['errors'][0] ?? ''), 'switch-removed/'), 'one that cannot be put back: it says so, one error: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
$now = $snapshot($root);
$missing = array_diff_key($rootBefore, $now);
$kept = glob($data . '/switch-removed/*') ?: [];
$keptFiles = count($kept) === 1 ? $snapshot($kept[0]) : [];
check(count($missing) === 1 && array_diff_key($now, $rootBefore) === [] && array_diff_assoc(array_intersect_key($now, $rootBefore), $rootBefore) === [], 'the root: that one missing, nothing half written, the others as they were: ' . json_encode([array_keys($missing), array_keys(array_diff_assoc($now, $rootBefore))]));
check($keptFiles !== [] && $keptFiles === $missing, 'its bytes whole where they were kept, no half copy there: ' . json_encode([array_keys($keptFiles), array_keys($missing)]));
check($state() === $stateBefore && !file_exists($root . '/2025'), 'no switch recorded, the folder gone (the pictures were never taken off the root)');
foreach (array_keys($missing) as $path) {
    is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0775, true);
    foreach ($kept as $dir) {
        is_file($dir . '/' . $path) && !is_file($root . '/' . $path) && copy($dir . '/' . $path, $root . '/' . $path);
    }
}
foreach ($kept as $dir) {
    $rm($dir);
}
check($snapshot($root) === $rootBefore && glob($data . '/switch-removed/*') === [], 'the site as it was, once put back by hand');

// ------------------------------------------------- the move (by the front: the guard of the lock lets it through)

$roomForBackups();
[$status, $r] = $post('/api/editions/folders', ['folder' => '2025', 'confirm' => '2025 年のサイト', 'copy' => ['notes.txt'], 'retire' => ['robots.txt']]);
check($status === 200 && ($r['ok'] ?? null) === true && ($r['n'] ?? null) === 2 && ($r['folder']['url'] ?? null) === 'https://fest.example/2025/', 'moved to 2025/, never busy: ' . $status . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$moved = $snapshot($root);
foreach (['2025/index.html', '2025/info/b.html', '2025/blog/index.html', '2025/blog/hello/index.html', '2025/blog/news25/index.html', '2025/blog/feed.xml', '2025/sitemap.xml', '2025/style.css', '2025/notes.txt', '2025/robots.txt', '2025/media/' . basename($pic25), '2025/media/' . basename($pic24)] as $path) {
    check(isset($moved[$path]), 'in its folder: ' . $path);
}
check($reach('2025/index.html') === [] && $reach('2025/info/b.html') === [] && $reach('2025/blog/hello/index.html') === [], 'every link of the folder reaches a file (the other year\'s folder too): ' . json_encode([$reach('2025/index.html'), $reach('2025/info/b.html')]));
$html25 = (string) file_get_contents($root . '/2025/index.html');
check(str_contains($html25, 'href="../2024/"') && str_contains($html25, 'href="blog/"') && str_contains($html25, '<link rel="canonical" href="https://fest.example/2025/">'), 'its links: the other year up, its blog its own, its address its folder\'s');
check(str_contains((string) file_get_contents($root . '/2025/sitemap.xml'), '<loc>https://fest.example/2025/blog/news25/</loc>') && str_contains((string) file_get_contents($root . '/2025/blog/feed.xml'), 'https://fest.example/2025/blog/news25/'), 'its sitemap and feed say the folder\'s addresses');
$pageTop = TopPage::redirect('2025', '合成の祭 2025', 'Synthetic fest', $token);
check((string) file_get_contents($root . '/index.html') === $pageTop, 'the site\'s top is the page that sends on to 2025/, byte for byte');
foreach (['sitemap.xml', 'style.css', 'blog/feed.xml', 'blog/style.css', 'media', '_wge', '404.html'] as $gone) {
    check(!file_exists($root . '/' . $gone), 'off the root: ' . $gone);
}
check(file_get_contents($root . '/notes.txt') === "the operator's notes\n" && !file_exists($root . '/robots.txt') && file_get_contents($data . '/switch-retired/2/robots.txt') === "User-agent: *\n", 'the operator\'s file copied stays; the one retired is kept aside');
$stubTo = static function (string $path) use ($root): ?string {
    $html = (string) @file_get_contents($root . '/' . $path);
    return preg_match('#<meta http-equiv="refresh" content="0; url=([^"]*)">#', $html, $m) === 1 && str_contains($html, 'noindex') && !str_contains($html, '<script') ? $m[1] : null;
};
check($stubTo('info/b.html') === '../2025/info/b.html' && $stubTo('blog/index.html') === '../2025/blog/' && $stubTo('blog/hello/index.html') === '../../2025/blog/hello/', 'pages put where its pages were: ' . json_encode([$stubTo('info/b.html'), $stubTo('blog/index.html'), $stubTo('blog/hello/index.html')]));
check(str_contains((string) file_get_contents($root . '/info/b.html'), 'このページは「合成の祭 2025」（2025/）へ移転しました') && str_contains((string) file_get_contents($root . '/info/b.html'), '<link rel="canonical" href="https://fest.example/2025/info/b.html">'), 'they say the site\'s name, and the folder\'s address as canonical');
check($stubTo('info/a.html') === '../2024/info/a.html' && $moved['info/a.html'] === $rootBefore['info/a.html'], 'the page a switch put before stays as it was');
// The past one at the root's way: its link to a post reaches it through the page put there.
check($reach('2024/index.html') === [] && is_file($root . '/' . '2025/blog/hello/index.html'), 'the past one at the root\'s way: its links reach a file');
check(is_file($root . '/blog/hello/' . $stubTo('blog/hello/index.html') . 'index.html'), 'and its post through the page put at the root');
$after = $state();
$record = json_decode((string) ($after['switches'][1]['record'] ?? ''), true);
check($after['folders'] === [['id' => '2025', 'folder' => '2025', 'since' => $after['folders'][0]['since'] ?? null]] && ($after['top'][0] ?? null) === ['path' => 'index.html', 'id' => '2025', 'kind' => 'redirect', 'sha256' => hash('sha256', $pageTop)], 'its folder and the page at the top recorded: ' . json_encode([$after['folders'], $after['top']]));
$newRows = array_values(array_filter($after['moved'], static fn (array $row): bool => (int) $row['switch_n'] === 2));
check(count($newRows) === count(array_filter($newRows, static fn (array $row): bool => $row['archive_path'] === '2025')) && in_array('blog/hello/index.html', array_column($newRows, 'path'), true) && in_array('info/b.html', array_column($newRows, 'path'), true), 'the pages put recorded, for the folder');
check(($after['switches'][1]['from_id'] ?? null) === '2025' && ($after['switches'][1]['to_id'] ?? null) === '2025' && ($after['switches'][1]['archive_path'] ?? null) === '2025' && ($record['kind'] ?? null) === 'folders' && ($record['folder'] ?? null) === '2025' && count($record['rootMedia'] ?? []) === 2 && isset($record['retired']['robots.txt']), 'the move recorded: from and to the same, its folder, the pictures taken off the root');
[, $list, $by] = $listed();
check(($by['2025']['folder'] ?? null) === '2025' && ($by['2025']['url'] ?? null) === 'https://fest.example/2025/' && ($list['top'] ?? null) === ['id' => '2025', 'url' => 'https://fest.example/2025/', 'kind' => 'redirect', 'state' => 'ok'] && ($list['lastSwitch']['kind'] ?? null) === 'folders', 'the list says the folder, the top and the move');
[$code] = $run(['--rebuild']);
check($code === 0 && $snapshot($root) === $moved, '--rebuild changes nothing of it');
[, $r] = $look(['folder' => 'x2025']);
check($reasonsOf($r) === ['already-folders'], 'moved once: already in folders');
[$code, $r] = $run(['--edition-visibility-check']);
check($code === 1 && ($r['folders'] ?? null) === [['id' => '2025', 'folder' => '2025']] && ($r['topPage'] ?? null) === true, 'the check before going back ends 1');
// A switch of the root's way is not for a live one in its folder.
[$code, , $err] = $run(['--edition-create', '2026', '--label', '2026 年のサイト']);
[$code2, $r] = $run(['--edition-switch', '2026', '--dry-run']);
check($code === 0 && $code2 === 1 && in_array('folder-needed', $reasonsOf($r), true), 'a switch then needs the new one\'s folder: ' . $err . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
[$code2, $r] = $run(['--edition-switch', '2026', '--dry-run', '--archive-path', 'old']);
check($code2 === 1 && ($r['reason'] ?? null) === 'folder-switch', 'and never a past folder of the root\'s way (422): ' . json_encode($r, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- how the top's edition is shown: the page at the top follows (§14.14)

$index = $root . '/index.html';
$movedNow = $snapshot($root);
$stateNow = $state();
$visibilityOf = static function (string $id) use ($listed): ?string {
    [, , $by] = $listed();
    return $by[$id]['visibility'] ?? null;
};
// Between public and noindex: written again where it is; its token said at the top only while public.
[$status, $body] = $post('/api/editions/2025/visibility', ['visibility' => 'noindex']);
$noindexTop = $topFor('2025', 'redirect', false);
check($status === 200 && (string) file_get_contents($index) === $noindexTop && !str_contains($noindexTop, 'google-site-verification') && $topRecorded() === ['id' => '2025', 'kind' => 'redirect', 'sha256' => hash('sha256', $noindexTop)], 'noindex: the top written again without its token: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status] = $post('/api/editions/2025/visibility', ['visibility' => 'public']);
check($status === 200 && (string) file_get_contents($index) === $pageTop && $snapshot($root) === $movedNow && $state() === $stateNow, 'public again: the top with its token, the site as it was');
// Made to fail midway: the page at the top as it was, byte for byte and recorded.
$fails = [['private', 'visibility-written'], ['private', 'visibility-cleared'], ['noindex', 'visibility-written']];
foreach ($fails as [$way, $point]) {
    file_put_contents($data . '/.test-fail-' . $point, '');
    [$code, $r, $err] = $run(['--edition-visibility', '2025', '--visibility', $way, '--confirm', '2025 年のサイト'], ['WGE_TEST_ADMIN' => '1']);
    unlink($data . '/.test-fail-' . $point);
    check($code === 1 && ($r['restored'] ?? null) === true, "made {$way}, failing at {$point}: put back: " . $err . json_encode($r['errors'] ?? null));
    check($snapshot($root) === $movedNow && $state() === $stateNow && $visibilityOf('2025') === 'public', "failing at {$point}: the top, the folder and the pages put as they were: " . json_encode(array_keys(array_diff_assoc($snapshot($root), $movedNow) + array_diff_assoc($movedNow, $snapshot($root)))));
}
// Private: the top says the site is stopped, the folder is served no more, the pages put for it are kept apart.
[$status, $body] = $post('/api/editions/2025/visibility', ['visibility' => 'private']);
check($status === 422 && ($body['reason'] ?? null) === 'confirm-needed' && str_contains((string) ($body['message'] ?? ''), 'サイトのトップが停止中の表示に替わります'), 'the top\'s edition: its name tag asked, the top said: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $post('/api/editions/2025/visibility', ['visibility' => 'private', 'confirm' => '2025 年のサイト']);
$stoppedTop = $topFor('2025', 'stopped', false);
check($status === 200 && (string) file_get_contents($index) === $stoppedTop && str_contains($stoppedTop, '公開を停止しています') && $topRecorded() === ['id' => '2025', 'kind' => 'stopped', 'sha256' => hash('sha256', $stoppedTop)], 'private: the top says the site is stopped: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(($body['leftBehind'] ?? null) === ['notes.txt', 'robots.txt'] && ($body['stubsHidden'] ?? 0) > 0 && !isset($body['stopped']), 'the operator\'s files copied into the folder stay (said); the pages put kept apart; no page put for the stop but the top');
$stubsOf25 = array_column(array_filter($stateNow['moved'], static fn (array $row): bool => $row['archive_path'] === '2025'), 'path');
$expected = array_filter($movedNow, static fn (string $p): bool => !str_starts_with($p, '2025/') && !in_array($p, $stubsOf25, true), ARRAY_FILTER_USE_KEY);
$expected['index.html'] = hash('sha256', $stoppedTop);
$now = array_filter($snapshot($root), static fn (string $p): bool => !str_starts_with($p, '2025/'), ARRAY_FILTER_USE_KEY);
check($now === $expected && !is_file($root . '/2025/index.html') && !is_dir($root . '/2025/blog') && !is_dir($root . '/2025/media'), 'the root: the pages put for the folder gone, the others and the operator\'s as they were; the folder holds the operator\'s files only: ' . json_encode(array_keys(array_diff_assoc($now, $expected) + array_diff_assoc($expected, $now))));
check(array_filter($state()['moved'], static fn (array $row): bool => $row['archive_path'] === '2025') === [], 'the pages put for the folder are kept apart (their rows too)');
[, $list] = $listed();
check(($list['top'] ?? null) === ['id' => '2025', 'url' => null, 'kind' => 'stopped', 'state' => 'ok', 'stopped' => true], 'the list says the top is stopped: ' . json_encode($list['top'] ?? null));
[$status, $body] = $post('/api/editions/top', ['id' => '2025']);
check($status === 409 && ($body['reason'] ?? null) === 'top-target', 'nor is it chosen while private');
// Its settings changed while stopped: the top says the stop with its new name.
[, $settings] = $get('/api/editions/2025/settings');
[$status, $body] = $post('/api/editions/2025/settings', ['settings' => ['name' => '合成の祭 2025（休止）'] + $settings['settings'], 'expectedHash' => $settings['hash']]);
$renamed = $topFor('2025', 'stopped', false);
check($status === 200 && str_contains($renamed, '合成の祭 2025（休止）') && (string) file_get_contents($index) === $renamed && $topRecorded()['kind'] === 'stopped', 'its settings changed while stopped: the top says so with its new name: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, $settings2] = $get('/api/editions/2025/settings');
[$status] = $post('/api/editions/2025/settings', ['settings' => $settings['settings'], 'expectedHash' => $settings2['hash']]);
check($status === 200 && (string) file_get_contents($index) === $stoppedTop, 'and its name back');
// Shown again: everything as it was.
[$status, $body] = $post('/api/editions/2025/visibility', ['visibility' => 'public']);
check($status === 200 && (string) file_get_contents($index) === $pageTop && ($body['stubsShown'] ?? null) === count($stubsOf25), 'public again: the top sends on to it again: ' . $status . ' ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $movedNow && $state() === $stateNow, 'the folder, the pages put and the top as before, byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $movedNow) + array_diff_assoc($movedNow, $snapshot($root)))));
// Its settings changed while it is sent to: the top says its new name; taken back, the bytes before.
[, $settings] = $get('/api/editions/2025/settings');
[$status] = $post('/api/editions/2025/settings', ['settings' => ['name' => '合成の祭 2025（報告）'] + $settings['settings'], 'expectedHash' => $settings['hash']]);
$renamed = $topFor('2025', 'redirect', true);
check($status === 200 && str_contains($renamed, '合成の祭 2025（報告）') && (string) file_get_contents($index) === $renamed && $topRecorded()['sha256'] === hash('sha256', $renamed), 'its settings changed: the top written again with its new name');
[, $settings2] = $get('/api/editions/2025/settings');
[$status] = $post('/api/editions/2025/settings', ['settings' => $settings['settings'], 'expectedHash' => $settings2['hash']]);
check($status === 200 && $snapshot($root) === $movedNow && $state() === $stateNow, 'its name back: the site as it was, byte for byte');
// Changed by hand: the top is never written over by them.
file_put_contents($index, 'by hand');
[$status] = $post('/api/editions/2025/visibility', ['visibility' => 'noindex']);
check($status === 200 && file_get_contents($index) === 'by hand' && $topRecorded()['sha256'] === hash('sha256', $pageTop), 'a top changed by hand is left as it is (noindex)');
[$status] = $post('/api/editions/2025/visibility', ['visibility' => 'public']);
file_put_contents($index, $pageTop);
check($status === 200 && $snapshot($root) === $movedNow && $state() === $stateNow, 'and the site as it was once it is put back');
$moved = $snapshot($root);
$stateMoved = $state();

// ------------------------------------------------- taking the move back: what refuses it

[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && ($r['ready'] ?? null) === true && ($r['switch']['kind'] ?? null) === 'folders' && ($r['switch']['folder'] ?? null) === '2025' && ($r['retired'] ?? null) === ['robots.txt'], 'the look at the undo: ready: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
file_put_contents($root . '/index.html', $pageTop . '<!-- by hand -->');
[, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check(in_array('top-changed', $reasonsOf($r), true), 'the page at the top changed by hand: refused');
[$status, $r] = $post('/api/editions/undo-switch', []);
check($status === 409 && in_array('top-changed', $reasonsOf($r), true) && (string) file_get_contents($root . '/index.html') === $pageTop . '<!-- by hand -->', 'and never written over');
file_put_contents($root . '/index.html', $pageTop);
file_put_contents($root . '/sitemap.xml', 'the operator\'s map');
[$status, $r] = $post('/api/editions/undo-switch', []);
$occupied = array_column(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'path-occupied'), 'path');
check($status === 409 && $occupied === ['sitemap.xml'] && file_get_contents($root . '/sitemap.xml') === 'the operator\'s map', 'the operator\'s file where the live one would be written back: refused, never written over: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
unlink($root . '/sitemap.xml');
$db = $database();
$db->exec("INSERT INTO edition_visibility (id, visibility, since, written) VALUES ('2025', 'noindex', NULL, NULL)");
$db->exec("UPDATE edition_visibility SET visibility = 'private', since = 1 WHERE id = '2025'");
unset($db);
[, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check(in_array('edition-private', $reasonsOf($r), true), 'a private one: refused');
$db = $database();
$db->exec("DELETE FROM edition_visibility WHERE id = '2025'");
unset($db);
$db = $database();
$db->exec("UPDATE edition_folders SET folder = 'other' WHERE id = '2025'");
unset($db);
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($r['reason'] ?? null) === 'switch-changed', 'its folder changed since: refused');
$db = $database();
$db->exec("UPDATE edition_folders SET folder = '2025' WHERE id = '2025'");
unset($db);
rename($data . '/switch-retired/2/robots.txt', $data . '/switch-retired/2/robots.away');
[, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check(in_array('retired-missing', $reasonsOf($r), true), 'the bytes of a file retired gone: refused');
rename($data . '/switch-retired/2/robots.away', $data . '/switch-retired/2/robots.txt');
check($snapshot($root) === $moved && $state() === $stateMoved, 'nothing changed');

// ------------------------------------------------- the undo made to fail: everything as the move left it

foreach (['media', 'live', 'archive', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $run(['--edition-switch-undo'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true, 'the undo made to fail at ' . $step . ': all put back: ' . $err . json_encode($r['errors'] ?? null));
    check($snapshot($root) === $moved, 'the undo made to fail at ' . $step . ': the site as the move left it, byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $moved) + array_diff_assoc($moved, $snapshot($root)))));
    check($state() === $stateMoved, 'the undo made to fail at ' . $step . ': the tables as the move left them');
}
// A page that cannot be made at the root any more: the undo stops before the folder changes.
$infoB = $publishedSource($db25(), 'info-b', "<Section>\n");
$roomForBackups();
[$code, $r, $err] = $run(['--edition-switch-undo']);
check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true && str_contains((string) ($r['message'] ?? ''), 'info-b'), 'a page that cannot be written at the root: the undo stops, all put back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $moved && $state() === $stateMoved, 'and the site as the move left it, that page in the folder byte for byte: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $moved) + array_diff_assoc($moved, $snapshot($root)))));
$publishedSource($db25(), 'info-b', $infoB);

// ------------------------------------------------- the undo (by the front)

// What the operator put in the root's blog/ since (WGE's blog is in the folder now) stays.
mkdir($root . '/blog/old-archive', 0775, true);
file_put_contents($root . '/blog/old-archive/index.html', 'the operator\'s archive');
$roomForBackups();
[$status, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && ($r['ok'] ?? null) === true && ($r['live'] ?? null) === '2025' && ($r['retiredBack'] ?? null) === ['robots.txt'] && !isset($r['leftInFolder']), 'taken back, never busy: ' . $status . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
check(@file_get_contents($root . '/blog/old-archive/index.html') === 'the operator\'s archive', 'the operator\'s folder in the root\'s blog/ is left as it is');
@unlink($root . '/blog/old-archive/index.html');
@rmdir($root . '/blog/old-archive');
$undone = $snapshot($root);
check($undone === $rootBefore, 'the site is as before the move, byte for byte: ' . json_encode(array_keys(array_diff_assoc($undone, $rootBefore) + array_diff_assoc($rootBefore, $undone))));
check(!file_exists($root . '/2025'), 'the folder is gone');
$back = $state();
check($back['folders'] === [] && $back['top'] === [] && $back['moved'] === $stateBefore['moved'] && ($back['switches'][1]['undone_at'] ?? null) !== null, 'no folder nor page at the top recorded; the pages put as before; the move taken back');
[, $list, $by] = $listed();
check(!array_key_exists('top', $list) && !array_key_exists('folder', $by['2025'] ?? []) && ($by['2025']['url'] ?? null) === 'https://fest.example/' && ($list['lastSwitch']['undone'] ?? null) === true, 'the list says the site at the root again');
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($r['reason'] ?? null) === 'nothing-to-undo', 'nothing more to take back');
[$code, $r] = $run(['--edition-visibility-check']);
check($code === 0 && ($r['folders'] ?? null) === [] && ($r['topPage'] ?? null) === false, 'the check before going back ends 0 again');
[$code, $r, $err] = $run(['--edition-folders', '--folder', '2025', '--dry-run']);
check($code === 0 && ($r['ready'] ?? null) === true, 'and it may be moved again: ' . $err);
// Never into the first folder of a page of another edition that is written again (one prepared).
$db = new PDO('sqlite:' . $data . '/editions/2026/wge.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("INSERT INTO site_files (path, page) VALUES ('later/a.html', 'later')");
[$code, $r] = $run(['--edition-folders', '--folder', 'later', '--dry-run']);
$taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
check($code === 1 && ($taken[0]['by'] ?? null) === 'page' && ($taken[0]['id'] ?? null) === '2026' && ($taken[0]['path'] ?? null) === 'later/a.html', 'taken by a page of the one prepared: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
$db->exec("DELETE FROM site_files WHERE path = 'later/a.html'");
unset($db);

// A kind this version does not know is never taken back as a switch.
$db = $database();
$db->exec("INSERT INTO edition_switches (n, at, from_id, to_id, archive_path, record, undone_at) VALUES (3, 9, '2025', '2025', 'x', '{\"kind\":\"later\"}', NULL)");
unset($db);
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($r['reason'] ?? null) === 'switch-unknown', 'a kind not known: refused');
$db = $database();
$db->exec('DELETE FROM edition_switches WHERE n = 3');
unset($db);

// The root's media/ a link to a folder elsewhere (shared, say): the pictures there are never taken
// away by the move; its undo leaves them as they are too.
$shared = $tmp . '/shared-media';
rename($root . '/media', $shared);
if (@symlink($shared, $root . '/media')) {
    $sharedBefore = $snapshot($shared);
    $roomForBackups();
    [$code, , $err] = $run(['--edition-folders', '--folder', '2025']);
    check($code === 0 && is_link($root . '/media') && $snapshot($shared) === $sharedBefore && is_file($root . '/2025/media/' . basename($pic25)), 'media/ a link: moved, the pictures it leads to left as they are: ' . $err . json_encode(array_keys(array_diff_assoc($sharedBefore, $snapshot($shared)))));
    $roomForBackups();
    [$code, , $err] = $run(['--edition-switch-undo']);
    check($code === 0 && is_link($root . '/media') && $snapshot($shared) === $sharedBefore && !file_exists($root . '/2025'), 'and taken back: ' . $err);
    unlink($root . '/media');
}
rename($shared, $root . '/media');
check($snapshot($root) === $rootBefore && $state()['folders'] === [], 'the site as before: ' . json_encode(array_keys(array_diff_assoc($snapshot($root), $rootBefore) + array_diff_assoc($rootBefore, $snapshot($root)))));

// ------------------------------------------------- the switch while the live one is in its folder (§14.7)

$db26 = static function () use ($data): PDO {
    $db = new PDO('sqlite:' . $data . '/editions/2026/wge.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
};
$preview26 = $data . '/editions/2026/site';
$private26 = $data . '/editions/2026/' . Editions::PRIVATE_DIR;
/** The editions' states and places, their posts, and the prepared one's posts deleted. */
$ledgerOf = static function () use ($database, $db25, $db26): array {
    $ids = static fn (PDO $db, string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    return [
        'editions' => $database()->query('SELECT id, state, archive_path FROM editions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        'pages25' => $ids($db25(), 'SELECT id FROM pages ORDER BY id'),
        'pages26' => $ids($db26(), 'SELECT id FROM pages ORDER BY id'),
        'deleted26' => $ids($db26(), 'SELECT id FROM deleted_pages ORDER BY id'),
    ];
};
$changed = static fn (array $a, array $b): array => array_keys(array_diff_assoc($a, $b) + array_diff_assoc($b, $a));
$in = static fn (array $files, string $folder): array => array_filter($files, static fn (string $p): bool => str_starts_with($p, $folder . '/'), ARRAY_FILTER_USE_KEY);

// One at the root never names a folder: it is moved to folders first.
[$code, $r] = $run(['--edition-switch', '2026', '--folder', '2026', '--dry-run']);
check($code === 1 && ($r['reason'] ?? null) === 'folder-switch', 'the live one at the root: a folder named is refused (422): ' . json_encode($r, JSON_UNESCAPED_UNICODE));
[$status, $r] = $post('/api/editions/2026/switch/preview', ['folder' => '2026']);
check($status === 422 && ($r['reason'] ?? null) === 'folder-switch', 'and by the front');
$roomForBackups();
[$code, , $err] = $run(['--edition-folders', '--folder', '2025']);
$pageTop25 = (string) @file_get_contents($root . '/index.html');
check($code === 0 && $pageTop25 === $topFor('2025', 'redirect', true), '2025 moved to its folder again, the top sending on to it: ' . $err);

$look = static fn (array $more): array => $post('/api/editions/2026/switch/preview', $more);
// Not a site: its name taken away for a moment.
$settingsFile = $data . '/editions/2026/site.json';
$settingsBytes = (string) file_get_contents($settingsFile);
file_put_contents($settingsFile, json_encode(['name' => ''] + json_decode($settingsBytes, true), JSON_UNESCAPED_UNICODE));
[$status, $r] = $look(['folder' => '2026']);
check($status === 200 && ($r['kind'] ?? null) === 'folder-switch' && in_array('not-a-site', $reasonsOf($r), true), 'the prepared one without a name: not a site: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
file_put_contents($settingsFile, $settingsBytes);
[, $settings] = $get('/api/editions/2026/settings');
[$status] = $post('/api/editions/2026/settings', ['settings' => ['name' => '合成の祭 2026'] + $settings['settings'], 'expectedHash' => $settings['hash']]);
check($status === 200, '2026 named');
[, $m] = $post('/e/2026/api/media', ['data' => base64_encode($png . '2026')]);
$pic26 = $m['src'] ?? '';
check($pic26 !== '' && $publish('/e/2026', 'top', "<Section>\n  <Heading level=\"1\">合成の祭 2026</Heading>\n  <Image src=\"{$pic26}\" alt=\"会場\" />\n  <Text><Link href=\"/2025/\">2025 年</Link>・<Link href=\"/blog/\">ブログ</Link></Text>\n</Section>\n", ['title' => 'トップ', 'path' => 'index.html']), '2026: its first page');
check($publish('/e/2026', 'news26', "<Text>2026 年のお知らせ</Text>\n", ['title' => 'お知らせ', 'date' => '2026-10-01']), '2026: a post to keep');
check($publish('/e/2026', 'drop26', "<Text>2026 年の下書きの記事</Text>\n", ['title' => '仮の記事', 'date' => '2026-10-02']), '2026: a post to drop');
check(is_file($preview26 . '/index.html') && is_file($preview26 . '/blog/drop26/index.html'), 'written where it is prepared');

// The look: what refuses it.
[$status, $r] = $look([]);
check($status === 200 && ($r['ready'] ?? null) === false && in_array('folder-needed', $reasonsOf($r), true) && in_array('post-decision', $reasonsOf($r), true), 'without a folder nor its posts chosen: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
[, $r] = $look(['folder' => 'Bad']);
check(in_array('folder-name', $reasonsOf($r), true), 'not a folder\'s name');
foreach (['2025' => 'edition', '2024' => 'edition', 'info' => 'root'] as $name => $by) {
    [, $r] = $look(['folder' => (string) $name]);
    $taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
    check(($taken[0]['by'] ?? null) === $by, 'taken: ' . $name . ' by ' . $by);
}
foreach ([['archivePath' => 'old'], ['copy' => ['notes.txt']], ['retire' => ['robots.txt']], ['stubs' => false]] as $more) {
    [$status, $r] = $look(['folder' => '2026'] + $more);
    check($status === 422 && ($r['reason'] ?? null) === 'folder-switch', 'the root\'s way\'s ' . array_key_first($more) . ' is not for it (422)');
}
[$status] = $look(['folder' => 2026]);
check($status === 400, 'a folder is a string');
$ready = ['folder' => '2026', 'keepPosts' => ['news26'], 'dropPosts' => ['drop26']];
[$status, $r] = $look($ready);
check($status === 200 && ($r['ready'] ?? null) === true && ($r['folder'] ?? null) === ['name' => '2026', 'url' => 'https://fest.example/2026/'], 'ready: its folder said: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
check(($r['top'] ?? null) === ['now' => ['id' => '2025', 'url' => 'https://fest.example/2025/'], 'after' => ['id' => '2026', 'url' => 'https://fest.example/2026/']] && ($r['notes'] ?? null) === [], 'where the top sends now and after: ' . json_encode($r['top'] ?? null));
check(($r['posts']['move'] ?? null) === [] && array_column($r['posts']['prepared'] ?? [], 'decision', 'id') === ['drop26' => 'drop', 'news26' => 'keep'] && isset($r['pending']['from']['schedules'], $r['pending']['to']['schedules']) && !isset($r['visibility']) && !isset($r['archive']), 'no post moves; its own chosen; what waits; nothing of the root\'s way');
file_put_contents($root . '/index.html', $pageTop25 . '<!-- by hand -->');
[, $r] = $look($ready);
check(($r['ready'] ?? null) === true && str_contains(implode(' ', $r['notes'] ?? []), 'トップの転送は書き換えられています'), 'the top changed by hand: said, not refused');
unlink($root . '/index.html');
[, $r] = $look($ready);
$notes = implode(' ', $r['notes'] ?? []);
check(($r['ready'] ?? null) === true && str_contains($notes, 'index.html がありません') && str_contains($notes, '転送先を変更') && !str_contains($notes, '書き換えられています'), 'the top taken away by hand: said as missing, not as changed: ' . $notes);
file_put_contents($root . '/index.html', $pageTop25);
// Never into the first folder of a page of another edition written again: the one live now (past
// after, in its folder, and still edited).
$db = $db25();
$db->exec("INSERT INTO site_files (path, page) VALUES ('next/a.html', 'next')");
[, $r] = $look(['folder' => 'next'] + $ready);
$taken = array_values(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'folder-taken'));
check(($taken[0]['by'] ?? null) === 'page' && ($taken[0]['id'] ?? null) === '2025' && ($taken[0]['path'] ?? null) === 'next/a.html', 'taken by a page of the one live now: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
$db->exec("DELETE FROM site_files WHERE path = 'next/a.html'");
unset($db);
$siteBefore = $snapshot($root);
$prepBefore = $snapshot($preview26);
$stateBefore = $state();
$ledgerBefore = $ledgerOf();
[, $r] = $look($ready);
check($snapshot($root) === $siteBefore && $snapshot($preview26) === $prepBefore && $state() === $stateBefore && $ledgerOf() === $ledgerBefore, 'the look changes nothing');

// A failure at each step: put back as it was.
$switchArgs = ['--edition-switch', '2026', '--folder', '2026', '--keep-posts', 'news26', '--drop-posts', 'drop26'];
foreach (['posts', 'live', 'preview', 'root', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $run($switchArgs, ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'switch-failed' && ($r['recovered'] ?? null) === true, 'the switch made to fail at ' . $step . ': all put back: ' . $err . json_encode($r['errors'] ?? null));
    check($snapshot($root) === $siteBefore && $snapshot($preview26) === $prepBefore, 'made to fail at ' . $step . ': the site and the prepared place byte for byte: ' . json_encode([$changed($snapshot($root), $siteBefore), $changed($snapshot($preview26), $prepBefore)]));
    check($state() === $stateBefore && $ledgerOf() === $ledgerBefore, 'made to fail at ' . $step . ': the tables, the states and the posts deleted as they were');
}
// A page of the prepared one that cannot be made any more: the switch stops before its place changes.
$top26 = $publishedSource($db26(), 'top', "<Section>\n");
$roomForBackups();
[$code, $r, $err] = $run($switchArgs);
check($code === 1 && ($r['reason'] ?? null) === 'switch-failed' && ($r['recovered'] ?? null) === true && str_contains((string) ($r['message'] ?? ''), 'top'), 'a page that cannot be written in the new folder: the switch stops, all put back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $siteBefore && $snapshot($preview26) === $prepBefore && $state() === $stateBefore && $ledgerOf() === $ledgerBefore, 'and the site and the prepared place as they were: ' . json_encode([$changed($snapshot($root), $siteBefore), $changed($snapshot($preview26), $prepBefore)]));
$publishedSource($db26(), 'top', $top26);

// The switch, by the front.
$roomForBackups();
[$status, $r] = $post('/api/editions/2026/switch', $ready);
check($status === 200 && ($r['ok'] ?? null) === true && ($r['kind'] ?? null) === 'folder-switch' && ($r['folder'] ?? null) === ['name' => '2026', 'url' => 'https://fest.example/2026/'] && ($r['dropped'] ?? null) === ['drop26'] && ($r['moved'] ?? null) === [] && ($r['top']['id'] ?? null) === '2026', 'switched, never busy: ' . $status . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$switched = $snapshot($root);
check($in($switched, '2025') === $in($siteBefore, '2025'), 'the folder of the one that was live: not a byte changed: ' . json_encode($changed($in($switched, '2025'), $in($siteBefore, '2025'))));
foreach (['2026/index.html', '2026/blog/index.html', '2026/blog/news26/index.html', '2026/blog/feed.xml', '2026/sitemap.xml', '2026/style.css', '2026/media/' . basename($pic26)] as $path) {
    check(isset($switched[$path]), 'in its folder: ' . $path);
}
check(!isset($switched['2026/blog/drop26/index.html']), 'the post dropped is not published');
$html26 = (string) file_get_contents($root . '/2026/index.html');
check($reach('2026/index.html') === [] && str_contains($html26, 'href="../2025/"') && str_contains($html26, 'href="blog/"') && str_contains($html26, '<link rel="canonical" href="https://fest.example/2026/">'), 'its links reach the other year\'s folder and its own blog: ' . json_encode($reach('2026/index.html')));
$pageTop26 = $topFor('2026', 'redirect', true);
check((string) file_get_contents($root . '/index.html') === $pageTop26 && $topRecorded() === ['id' => '2026', 'kind' => 'redirect', 'sha256' => hash('sha256', $pageTop26)], 'the top sends on to the new live one');
$rest = static fn (array $files): array => array_filter($files, static fn (string $p): bool => !str_starts_with($p, '2026/') && $p !== 'index.html', ARRAY_FILTER_USE_KEY);
check($rest($switched) === $rest($siteBefore), 'nothing else at the root changes: ' . json_encode($changed($rest($switched), $rest($siteBefore))));
check(!is_file($preview26 . '/index.html') && !is_dir($preview26 . '/blog') && is_file($preview26 . '/media/' . basename($pic26)), 'taken off where it was prepared (its pictures stay)');
$after = $ledgerOf();
check($after['pages25'] === $ledgerBefore['pages25'] && $after['pages26'] === $ledgerBefore['pages26'] && in_array('drop26', $after['deleted26'], true), 'no post moves; the one dropped is deleted');
check($after['editions'] === [['id' => '2024', 'state' => 'past', 'archive_path' => '2024'], ['id' => '2025', 'state' => 'past', 'archive_path' => '2025'], ['id' => '2026', 'state' => 'live', 'archive_path' => null]], 'the states: ' . json_encode($after['editions']));
$stateSwitched = $state();
$last = end($stateSwitched['switches']);
$record = json_decode((string) $last['record'], true);
check(array_column($stateSwitched['folders'], 'folder', 'id') === ['2025' => '2025', '2026' => '2026'] && $last['from_id'] === '2025' && $last['to_id'] === '2026' && $last['archive_path'] === '2025' && ($record['kind'] ?? null) === 'folder-switch' && ($record['folder'] ?? null) === '2026' && ($record['top']['row']['id'] ?? null) === '2025' && ($record['top']['html'] ?? null) === $pageTop25 && ($record['dropped'] ?? null) === ['drop26'], 'recorded: the folders, the switch with its kind, its folder and the top before');
[, $list, $by] = $listed();
check(($by['2026']['folder'] ?? null) === '2026' && ($by['2026']['state'] ?? null) === 'live' && ($by['2025']['state'] ?? null) === 'past' && ($by['2025']['url'] ?? null) === 'https://fest.example/2025/' && ($list['lastSwitch']['kind'] ?? null) === 'folder-switch' && ($list['lastSwitch']['folder'] ?? null) === '2026' && ($list['top']['id'] ?? null) === '2026', 'the list says the switch');
[$code] = $run(['--rebuild']);
check($code === 0 && $snapshot($root) === $switched, '--rebuild changes nothing of it: ' . json_encode($changed($snapshot($root), $switched)));

// A picture put in after the switch: its folder has the only copy of it.
[, $m] = $post('/api/media', ['data' => base64_encode($png . '2026 after')]);
$picAfter = basename((string) ($m['src'] ?? ''));
check($picAfter !== '' && is_file($root . '/2026/media/' . $picAfter) && !is_file($preview26 . '/media/' . $picAfter), 'a picture put in after it, in its folder only');
$switched = $snapshot($root);

// Taking it back: what refuses it.
$prepSwitched = $snapshot($preview26);
$ledgerSwitched = $ledgerOf();
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && ($r['ready'] ?? null) === true && ($r['switch']['kind'] ?? null) === 'folder-switch' && ($r['switch']['folder'] ?? null) === '2026' && ($r['postsBack'] ?? null) === [] && ($r['postsStay'] ?? null) === ['news26'], 'the look at the undo: ready, no post back: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$db = $database();
$db->exec("INSERT INTO edition_visibility (id, visibility, since, written) VALUES ('2026', 'private', 1, NULL)");
unset($db);
[, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check(in_array('edition-private', $reasonsOf($r), true), 'the one made live private: refused');
$db = $database();
$db->exec("DELETE FROM edition_visibility WHERE id = '2026'");
unset($db);
file_put_contents($preview26 . '/index.html', 'the operator\'s');
[$status, $r] = $post('/api/editions/undo-switch', []);
check($status === 409 && array_column(array_filter($r['problems'] ?? [], static fn (array $p): bool => $p['reason'] === 'path-occupied'), 'path') === ['index.html'] && file_get_contents($preview26 . '/index.html') === 'the operator\'s', 'a file where it is prepared again: refused, never written over: ' . json_encode($r['problems'] ?? null, JSON_UNESCAPED_UNICODE));
unlink($preview26 . '/index.html');
file_put_contents($root . '/index.html', $pageTop26 . '<!-- by hand -->');
[, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check(in_array('top-changed', $reasonsOf($r), true), 'the top sending to it changed by hand: refused');
file_put_contents($root . '/index.html', $pageTop26);
$db = $database();
$db->exec("UPDATE edition_folders SET folder = 'other' WHERE id = '2026'");
unset($db);
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($r['reason'] ?? null) === 'switch-changed', 'its folder changed since: refused');
$db = $database();
$db->exec("UPDATE edition_folders SET folder = '2026' WHERE id = '2026'");
unset($db);
check($snapshot($root) === $switched && $snapshot($preview26) === $prepSwitched && $state() === $stateSwitched && $ledgerOf() === $ledgerSwitched, 'nothing changed');

// The undo made to fail: everything as the switch left it.
foreach (['media', 'preview', 'root', 'archive', 'ledger'] as $step) {
    $roomForBackups();
    [$code, $r, $err] = $run(['--edition-switch-undo'], ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true, 'the undo made to fail at ' . $step . ': all put back: ' . $err . json_encode($r['errors'] ?? null));
    check($snapshot($root) === $switched && $snapshot($preview26) === $prepSwitched, 'the undo made to fail at ' . $step . ': the site and the prepared place as the switch left them: ' . json_encode([$changed($snapshot($root), $switched), $changed($snapshot($preview26), $prepSwitched)]));
    check($state() === $stateSwitched && $ledgerOf() === $ledgerSwitched, 'the undo made to fail at ' . $step . ': the tables and the states as the switch left them');
}
// A page that cannot be made where it was prepared any more: the undo stops before its folder changes.
$top26 = $publishedSource($db26(), 'top', "<Section>\n");
$roomForBackups();
[$code, $r, $err] = $run(['--edition-switch-undo']);
check($code === 1 && ($r['reason'] ?? null) === 'undo-failed' && ($r['recovered'] ?? null) === true && str_contains((string) ($r['message'] ?? ''), 'top'), 'a page that cannot be written where it is prepared: the undo stops, all put back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $switched && $snapshot($preview26) === $prepSwitched && $state() === $stateSwitched && $ledgerOf() === $ledgerSwitched, 'and the site and the prepared place as the switch left them: ' . json_encode([$changed($snapshot($root), $switched), $changed($snapshot($preview26), $prepSwitched)]));
$publishedSource($db26(), 'top', $top26);

// Taken back: no post moves, its folder goes, the top sends back, the one that was live untouched.
$roomForBackups();
[$status, $r] = $post('/api/editions/undo-switch', []);
check($status === 200 && ($r['ok'] ?? null) === true && ($r['live'] ?? null) === '2025' && ($r['prepared'] ?? null) === '2026' && ($r['postsBack'] ?? null) === [] && !isset($r['leftInFolder']), 'taken back: ' . $status . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
check($snapshot($root) === $siteBefore, 'the site as before the switch, byte for byte (the top sending to 2025 again): ' . json_encode($changed($snapshot($root), $siteBefore)));
check(!file_exists($root . '/2026'), 'its folder is gone');
$notBlog = static fn (array $files): array => array_filter($files, static fn (string $p): bool => !str_starts_with($p, 'blog/'), ARRAY_FILTER_USE_KEY);
$prepBack = $snapshot($preview26);
check(($prepBack['media/' . $picAfter] ?? null) === hash('sha256', $png . '2026 after'), 'the picture put in after the switch is kept where it is prepared');
unset($prepBack['media/' . $picAfter]);
check($notBlog($prepBack) === $notBlog($prepBefore) && is_file($preview26 . '/blog/news26/index.html') && !is_file($preview26 . '/blog/drop26/index.html'), 'prepared again where it was, the post dropped still deleted: ' . json_encode($changed($notBlog($prepBack), $notBlog($prepBefore))));
$back = $ledgerOf();
check($back['editions'] === $ledgerBefore['editions'] && $back['pages25'] === $ledgerBefore['pages25'] && $back['pages26'] === $ledgerBefore['pages26'] && in_array('drop26', $back['deleted26'], true), 'the states as before; no post moved; the one dropped stays deleted');
$stateBack = $state();
check($stateBack['folders'] === $stateBefore['folders'] && $stateBack['top'] === $stateBefore['top'] && $stateBack['moved'] === $stateBefore['moved'] && end($stateBack['switches'])['undone_at'] !== null, 'the folders, the top and the pages put as before; the switch taken back');
[$status, $r] = $post('/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($r['reason'] ?? null) === 'nothing-to-undo', 'nothing more to take back');

// Prepared privately: its pictures from its data; taken back with the top's edition private since,
// the top says the site is stopped.
[$status] = $post('/api/editions/2026/visibility', ['visibility' => 'private']);
check($status === 200 && is_file($private26 . '/index.html') && !is_file($preview26 . '/index.html'), '2026 made private while prepared');
[, $r] = $look(['folder' => '2026', 'keepPosts' => ['news26']]);
check(($r['ready'] ?? null) === true && ($r['visibility']['to'] ?? null) === ['now' => 'private', 'after' => 'public'], 'the look says it is made public: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$roomForBackups();
[$code, $r, $err] = $run(['--edition-switch', '2026', '--folder', '2026', '--keep-posts', 'news26']);
[, , $by] = $listed();
check($code === 0 && is_file($root . '/2026/index.html') && is_file($root . '/2026/media/' . basename($pic26)) && !is_file($private26 . '/index.html') && ($by['2026']['visibility'] ?? null) === 'public', 'switched from private: written in its folder with its pictures, public: ' . $err);
$switches = $state()['switches'];
$record = json_decode((string) end($switches)['record'], true);
check(($record['visibilityTo'] ?? null) === 'private', 'how it was shown is recorded');
[$status] = $post('/api/editions/2025/visibility', ['visibility' => 'private']);
check($status === 200 && (string) file_get_contents($root . '/index.html') === $pageTop26 && !is_file($root . '/2025/index.html'), 'the one that was live made private: the top, sending to 2026, stays');
$roomForBackups();
[$status, $r] = $post('/api/editions/undo-switch', []);
$stopped25 = $topFor('2025', 'stopped', false);
check($status === 200 && (string) file_get_contents($root . '/index.html') === $stopped25 && $topRecorded() === ['id' => '2025', 'kind' => 'stopped', 'sha256' => hash('sha256', $stopped25)], 'taken back: the top says the site is stopped (2025 is private): ' . $status . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
[, , $by] = $listed();
check(!file_exists($root . '/2026') && is_file($private26 . '/index.html') && ($by['2026']['visibility'] ?? null) === 'private' && ($by['2026']['state'] ?? null) === 'preparing' && ($by['2025']['state'] ?? null) === 'live' && ($by['2025']['visibility'] ?? null) === 'private', '2026 private again where it was prepared; 2025 live, private as it was made');
[$status] = $post('/api/editions/2025/visibility', ['visibility' => 'public']);
[$status2] = $post('/api/editions/2026/visibility', ['visibility' => 'noindex']);
check($status === 200 && $status2 === 200 && (string) file_get_contents($root . '/index.html') === $pageTop25 && $snapshot($root) === $siteBefore, 'shown again: the site as before, byte for byte: ' . json_encode($changed($snapshot($root), $siteBefore)));

// ------------------------------------------------- what an edition writes no more: left at the root as it is

// A site whose blog had categories and more posts than a page lists before it was an edition: their
// pages are in its ledger (taxonomy.md §1), never written again once it is one (taxonomy.md §2.2,
// blog.md §14). The move leaves them at the root as they are: never taken away for nothing written
// in the folder, no page put that sends to nothing, none in the folder's sitemap; undone, the root as
// before, byte for byte. On a site of its own, by the command line.
$data3 = $tmp . '/data3';
$root3 = $tmp . '/site3';
mkdir($data3, 0775, true);
mkdir($root3, 0775, true);
$at3 = ['WGE_DATA' => $data3, 'WGE_SITE_DIR' => $root3];
[$code, , $err] = $run(['--rebuild'], $at3);
check($code === 0, 'a site of its own, before editions: ' . $err);
$db = new PDO('sqlite:' . $data3 . '/wge.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$oldPages = ['blog/category/news/index.html' => "<html>the category news, written before editions</html>\n", 'blog/page/2/index.html' => "<html>the second page of the list, written before editions</html>\n"];
foreach ($oldPages as $path => $html) {
    $db->prepare("INSERT INTO site_files (path, page) VALUES (?, '')")->execute([$path]);
    mkdir(dirname($root3 . '/' . $path), 0775, true);
    file_put_contents($root3 . '/' . $path, $html);
}
unset($db);
[$code, , $err] = $run(['--edition-create', '2025', '--label', '2025', '--first', '2024', '--first-label', '2024', '--site-name', '合成の祭 2025'], $at3);
check($code === 0, '2025 made, 2024 the first: ' . $err);
[$code, , $err] = $run(['--rebuild'], $at3);
check($code === 0, 'written again as an edition: ' . $err);
$ledger3 = static function () use ($data3): array {
    $db = new PDO('sqlite:' . $data3 . '/wge.sqlite');
    return $db->query('SELECT path, page FROM site_files ORDER BY path')->fetchAll(PDO::FETCH_KEY_PAIR);
};
$before3 = $snapshot($root3);
$ledgerBefore3 = $ledger3();
check(isset($before3['blog/category/news/index.html'], $before3['blog/page/2/index.html'], $ledgerBefore3['blog/category/news/index.html']), 'its old pages at the root, in its ledger');
[$code, $r, $err] = $run(['--edition-folders', '--folder', 'y2024', '--dry-run'], $at3);
$sample3 = array_column($r['stubs']['sample'] ?? [], 'path');
check($code === 0 && ($r['ready'] ?? null) === true && !in_array('blog/category/news/index.html', $sample3, true) && !in_array('blog/page/2/index.html', $sample3, true), 'the look puts no page where nothing is written in the folder: ' . $err . json_encode($r['stubs'] ?? null));
check(str_contains(implode(' ', $r['notes'] ?? []), 'blog/category/news/index.html'), 'and says those left at the root: ' . json_encode($r['notes'] ?? null, JSON_UNESCAPED_UNICODE));
foreach (['archive', 'root'] as $step) {
    [$code, $r, $err] = $run(['--edition-folders', '--folder', 'y2024'], $at3 + ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['recovered'] ?? null) === true && $snapshot($root3) === $before3 && $ledger3() === $ledgerBefore3, 'made to fail at ' . $step . ': the root and its ledger as they were: ' . $err . json_encode($r['errors'] ?? null));
}
[$code, $r, $err] = $run(['--edition-folders', '--folder', 'y2024'], $at3);
check($code === 0 && ($r['ok'] ?? null) === true, 'moved to y2024/: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
$moved3 = $snapshot($root3);
foreach ($oldPages as $path => $html) {
    check(($moved3[$path] ?? null) === hash('sha256', $html) && !isset($moved3['y2024/' . $path]), 'left at the root as it was, not in the folder: ' . $path);
}
$db = new PDO('sqlite:' . $data3 . '/wge.sqlite');
$put3 = $db->query('SELECT path FROM moved_pages')->fetchAll(PDO::FETCH_COLUMN);
unset($db);
$nowhere = array_values(array_filter($put3, static fn (string $p): bool => !is_file($root3 . '/y2024/' . $p)));
check($put3 !== [] && $nowhere === [], 'every page put sends to a page in the folder: ' . json_encode($nowhere));
preg_match_all('#<loc>https://fest\.example/y2024/([^<]*)</loc>#', (string) @file_get_contents($root3 . '/y2024/sitemap.xml'), $m);
$missing3 = array_values(array_filter($m[1], static fn (string $a): bool => !is_file($root3 . '/y2024/' . ($a === '' || str_ends_with($a, '/') ? $a . 'index.html' : $a))));
check($m[1] !== [] && $missing3 === [], 'the folder\'s sitemap says no page that is not there: ' . json_encode($missing3));
check(glob($data3 . '/switch-removed/*') === [], 'nothing kept aside is left');
$ledgerMoved3 = $ledger3();
check(!isset($ledgerMoved3['blog/category/news/index.html']), 'its ledger says no page the folder does not have');
foreach (['live', 'archive'] as $step) {
    [$code, $r, $err] = $run(['--edition-switch-undo'], $at3 + ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && ($r['recovered'] ?? null) === true && $snapshot($root3) === $moved3 && $ledger3() === $ledgerMoved3, 'the undo made to fail at ' . $step . ': what was left at the root stays, the ledger as the move left it: ' . $err . json_encode([$r['errors'] ?? null, array_keys(array_diff_assoc($moved3, $snapshot($root3)))]));
}
[$code, $r, $err] = $run(['--edition-switch-undo'], $at3);
check($code === 0 && ($r['ok'] ?? null) === true, 'taken back: ' . $err . json_encode($r, JSON_UNESCAPED_UNICODE));
$undone3 = $snapshot($root3);
check($undone3 === $before3, 'the root as before the move, byte for byte: ' . json_encode(array_keys(array_diff_assoc($undone3, $before3) + array_diff_assoc($before3, $undone3))));
check($ledger3() === $ledgerBefore3, 'its ledger as before the move');

$version = PHP_VERSION;
fwrite($failures === 0 ? STDOUT : STDERR, "php {$version} (edition folders): {$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
