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

/**
 * The calls of methods named $names in $code (a call after ->, ?-> or ::, never a declaration or a
 * comment), each as [the named function it is in, the method as listed, its line, its first argument
 * when that is a string literal and nothing else (its contents), or null].
 * Not counted: a method named by a variable ($db->$m()), call_user_func() and callables as arrays.
 *
 * @param list<string> $names
 * @return list<array{0: string, 1: string, 2: int, 3: ?string}>
 */
function methodCalls(string $code, array $names): array
{
    $byLower = array_combine(array_map('strtolower', $names), $names);
    $tokens = array_values(array_filter(token_get_all($code), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    // A name as written: T_STRING, or a reserved word used as one (list, print), told by the '(' after it.
    $isName = static fn ($t): bool => is_array($t) && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $t[1]) === 1;
    $calls = [];
    // One entry per open brace: the name of the function it opens, or null.
    $open = [];
    $pending = null;
    foreach ($tokens as $i => $t) {
        if (!is_array($t)) {
            if ($t === '{') {
                $open[] = $pending;
                $pending = null;
            } elseif ($t === '}') {
                array_pop($open);
            } elseif ($t === ';') {
                $pending = null;
            }
            continue;
        }
        if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $open[] = null;
        } elseif ($t[0] === T_FUNCTION) {
            // function &name(: the & is '&' before PHP 8.1, an array token (T_AMPERSAND_*) since.
            $at = $i + 1;
            $at += ($tokens[$at] ?? null) === '&' || (is_array($tokens[$at] ?? null) && $tokens[$at][1] === '&') ? 1 : 0;
            $pending = $isName($tokens[$at] ?? null) && ($tokens[$at + 1] ?? null) === '(' ? $tokens[$at][1] : null;
        } elseif ($isName($t) && isset($byLower[strtolower($t[1])]) && ($tokens[$i + 1] ?? null) === '('
            && is_array($tokens[$i - 1] ?? null) && in_array($tokens[$i - 1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            $in = array_values(array_filter($open, static fn ($name): bool => $name !== null));
            $arg = $tokens[$i + 2] ?? null;
            $literal = is_array($arg) && $arg[0] === T_CONSTANT_ENCAPSED_STRING && in_array($tokens[$i + 3] ?? null, [')', ','], true)
                ? substr($arg[1], 1, -1) : null;
            $calls[] = [$in === [] ? '(none)' : $in[count($in) - 1], $byLower[strtolower($t[1])], $t[2], $literal];
        }
    }
    return $calls;
}

// A write transaction takes the write lock first, exec('BEGIN IMMEDIATE') (operations.md §8.2.2): one
// begun by beginTransaction() that reads before it writes gets SQLITE_BUSY at once while another
// holds the lock. So the product's beginTransaction() calls are those named here, by file and the
// function they are in, and as many. Read from the code, on every database.
$root = dirname(__DIR__, 2);
$beginAllowed = [
    // Reads only, in one snapshot: nothing written, nothing to wait for.
    'packages/server/EditionCopy.php plan' => 1,
    'packages/server/SiteSource.php collect' => 1,
    'packages/server/SiteSource.php server' => 1,
    // MySQL's own: exec('BEGIN IMMEDIATE') read as beginTransaction(), which takes the lock first (mysql.md §2.5).
    'packages/server/MysqlDb.php exec' => 1,
    // MysqlDb::beginTransaction itself, on PDO's (parent::).
    'packages/server/MysqlDb.php beginTransaction' => 1,
    // A write's own transaction, which takes the lock before it runs (parent::).
    'packages/server/MysqlDb.php writing' => 1,
];
$product = array_merge(
    array_filter(glob($root . '/packages/server/*.php') ?: [], static fn (string $f): bool => !str_starts_with(basename($f), 'test-')),
    glob($root . '/tools/*.php') ?: [],
);
$begins = [];
foreach ($product as $f) {
    $rel = substr($f, strlen($root) + 1);
    foreach (methodCalls((string) file_get_contents($f), ['beginTransaction']) as [$fn, , $line]) {
        $begins["{$rel} {$fn}"][] = $line;
    }
}
foreach (array_keys($begins + $beginAllowed) as $key) {
    $found = count($begins[$key] ?? []);
    [$rel, $fn] = explode(' ', $key);
    check($found === ($beginAllowed[$key] ?? 0), $found > ($beginAllowed[$key] ?? 0)
        ? "beginTransaction() in {$rel}, {$fn}() (line " . implode(', ', $begins[$key]) . "): a write transaction begins with exec('BEGIN IMMEDIATE') (operations.md §8.2.2); one that only reads is named here, with why"
        : "beginTransaction() in {$rel}, {$fn}(): {$found} found, " . ($beginAllowed[$key] ?? 0) . ' named here; the list follows the code');
}

// In the files whose write transactions went to exec('BEGIN IMMEDIATE'), PDO's commit(), rollBack()
// and inTransaction() know nothing of them on PHP 8.3 (it throws "There is no active transaction",
// or says false and the rollback is skipped): exec('COMMIT') and exec('ROLLBACK'), and whether it is
// open known by the code. Those left are named here.
$endsIn = ['Editions.php', 'EditionSwitch.php', 'EditionVisibility.php', 'MovedPages.php', 'StoppedPages.php', 'TopPage.php', 'EditionCopy.php'];
$endsAllowed = [
    // Those of EditionCopy::plan's beginTransaction() (reads only, above).
    'packages/server/EditionCopy.php plan commit' => 1,
    'packages/server/EditionCopy.php plan inTransaction' => 1,
    'packages/server/EditionCopy.php plan rollBack' => 1,
    // Editions::inTransaction(Closure), not PDO's: it begins with exec('BEGIN IMMEDIATE') itself.
    'packages/server/EditionSwitch.php dropFolderRedirect inTransaction' => 1,
];
$ends = [];
foreach ($endsIn as $name) {
    $rel = 'packages/server/' . $name;
    check(is_file($root . '/' . $rel), "{$rel} is there to be read");
    foreach (methodCalls((string) @file_get_contents($root . '/' . $rel), ['commit', 'rollBack', 'inTransaction']) as [$fn, $method, $line]) {
        $ends["{$rel} {$fn} {$method}"][] = $line;
    }
}
foreach (array_keys($ends + $endsAllowed) as $key) {
    $found = count($ends[$key] ?? []);
    [$rel, $fn, $method] = explode(' ', $key);
    check($found === ($endsAllowed[$key] ?? 0), $found > ($endsAllowed[$key] ?? 0)
        ? "->{$method}() in {$rel}, {$fn}() (line " . implode(', ', $ends[$key]) . "): a transaction begun with exec('BEGIN IMMEDIATE') ends with exec('COMMIT') or exec('ROLLBACK'), and PDO does not know it is open on PHP 8.3 (operations.md §8.2.2)"
        : "->{$method}() in {$rel}, {$fn}(): {$found} found, " . ($endsAllowed[$key] ?? 0) . ' named here; the list follows the code');
}

// A function that runs exec('BEGIN IMMEDIATE') also runs exec('COMMIT') and exec('ROLLBACK'), so a
// throw between them does not leave the lock held (operations.md §8.2.2). Counted: exec() whose first
// argument is that string literal. Not counted: exec('BEGIN') (deferred), SQL built at run time.
// Those that do not are named here, with what they lack, exactly.
$pairedAllowed = [
    // exec($ok ? 'COMMIT' : 'ROLLBACK'): its COMMIT is not a literal of its own; ROLLBACK in its catch.
    'packages/server/Accounts.php write' => ['COMMIT'],
    'packages/server/PageStore.php write' => ['COMMIT'],
    'packages/server/PageStore.php decide' => ['COMMIT'],
    'packages/server/Passkeys.php write' => ['COMMIT'],
    'packages/server/Taxonomy.php locked' => ['COMMIT'],
];
$txn = [];
foreach ($product as $f) {
    $rel = substr($f, strlen($root) + 1);
    foreach (methodCalls((string) file_get_contents($f), ['exec']) as [$fn, , $line, $sql]) {
        $sql = $sql === null ? null : strtoupper((string) preg_replace('/\s+/', ' ', trim($sql)));
        if (in_array($sql, ['BEGIN IMMEDIATE', 'COMMIT', 'ROLLBACK'], true)) {
            $txn["{$rel} {$fn}"][$sql][] = $line;
        }
    }
}
$txnBegins = array_filter($txn, static fn (array $seen): bool => isset($seen['BEGIN IMMEDIATE']));
check($txnBegins !== [], "exec('BEGIN IMMEDIATE') is found in the product's code (operations.md §8.2.2)");
foreach (array_keys($txnBegins + $pairedAllowed) as $key) {
    [$rel, $fn] = explode(' ', $key);
    $missing = array_values(array_diff(['COMMIT', 'ROLLBACK'], array_keys($txn[$key] ?? [])));
    if (isset($pairedAllowed[$key])) {
        check(isset($txnBegins[$key]) && $missing === $pairedAllowed[$key], "{$rel}, {$fn}(): named here as lacking exec('" . implode("'), exec('", $pairedAllowed[$key]) . "') after exec('BEGIN IMMEDIATE'), and lacks " . ($missing === [] ? 'nothing' : "exec('" . implode("'), exec('", $missing) . "')") . ' (operations.md §8.2.2); the list follows the code');
        continue;
    }
    check($missing === [], "{$rel}, {$fn}() (line " . implode(', ', $txn[$key]['BEGIN IMMEDIATE']) . "): exec('BEGIN IMMEDIATE') without exec('" . implode("') or exec('", $missing) . "') in the same function (operations.md §8.2.2)");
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
