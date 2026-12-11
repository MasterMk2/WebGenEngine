<?php
// The statements written again to run on MySQL and MariaDB too (docs/design/mysql.md §1.3: a LIMIT
// in an IN, a subquery on the table a DELETE takes from, a column outside the GROUP BY, RELEASE
// without SAVEPOINT, a bound LIMIT). On SQLite each must give what its SQLite-only form gave:
//   1  each statement in its old form and in the form the code has now, run on the same tables
//      filled at random (seeds fixed; empty, under, at and past each limit, ties in what is ordered
//      by): the tables after a DELETE, or the rows a SELECT reads, the same (SHA-256 of a dump)
//   2  the new form is what its file has (spaces aside), and the old one is there no more
// Usage: php packages/server/test-sql-portable.php

declare(strict_types=1);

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

function db(string $schema, array $rows): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec($schema);
    $db->beginTransaction();
    foreach ($rows as [$table, $row]) {
        $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
    }
    $db->commit();
    return $db;
}

/** The SHA-256 of what $sql leaves in $tables (a DELETE), or of the rows it reads (a SELECT). */
function after(string $schema, array $rows, string $sql, array $params, array $tables): string
{
    $db = db($schema, $rows);
    $q = $db->prepare($sql);
    $q->execute($params);
    if (str_starts_with(ltrim($sql), 'SELECT')) {
        return hash('sha256', json_encode($q->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
    }
    $dump = [];
    foreach ($tables as $t) {
        $dump[$t] = $db->query("SELECT rowid AS r, * FROM {$t} ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256', json_encode($dump, JSON_THROW_ON_ERROR));
}

/** Rows of a table whose id runs from 1, $gaps of them taken out. */
function ids(int $n, int $gaps): array
{
    $ids = range(1, max(1, $n + $gaps));
    shuffle($ids);
    $ids = array_slice($ids, 0, $n);
    sort($ids);
    return $ids;
}

$cases = [];

// PageStore::saveDraft: the newest keepAuto autosaves of a page are kept.
$cases[] = [
    'file' => 'PageStore.php',
    'schema' => 'CREATE TABLE versions (page TEXT NOT NULL, id INTEGER NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL, revision INTEGER NOT NULL, source TEXT NOT NULL, previous INTEGER, PRIMARY KEY (page, id))',
    'sizes' => [0, 1, 2, 3, 29, 30, 31, 45, 80],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (['top', 'about'] as $page) {
            for ($id = 1; $id <= $n; $id++) {
                $rows[] = ['versions', ['page' => $page, 'id' => $id, 'kind' => ['auto', 'auto', 'auto', 'publish', 'request', 'import'][mt_rand(0, 5)], 'at' => $id * 1000, 'revision' => $id, 'source' => "s{$id}", 'previous' => null]];
            }
        }
        return $rows;
    },
    'runs' => array_map(static fn (int $keep): array => [
        "DELETE FROM versions WHERE page = ? AND kind = 'auto' AND id NOT IN (SELECT id FROM versions WHERE page = ? AND kind = 'auto' ORDER BY id DESC LIMIT ?)", ['top', 'top', $keep],
        "DELETE FROM versions WHERE page = ? AND kind = 'auto' AND id NOT IN (SELECT id FROM (SELECT id FROM versions WHERE page = ? AND kind = 'auto' ORDER BY id DESC LIMIT {$keep}) AS keep)", ['top', 'top'],
    ], [30, 2]),
    'tables' => ['versions'],
    'now' => ["(SELECT id FROM (SELECT id FROM versions WHERE page = ? AND kind = 'auto' ORDER BY id DESC LIMIT \" . \$this->keepAuto . ') AS keep)', [\$this->pageId, \$this->pageId]"],
    'gone' => ['ORDER BY id DESC LIMIT ?)'],
];

// Cron::run: the newest KEEP_RUNS records are kept, by when they started, then by rowid.
$cases[] = [
    'file' => 'Cron.php',
    'schema' => "CREATE TABLE cron_runs (started_at INTEGER NOT NULL, finished_at INTEGER, sapi TEXT NOT NULL, php TEXT NOT NULL, php_version TEXT NOT NULL, report TEXT NOT NULL DEFAULT '{}')",
    'sizes' => [0, 1, 99, 100, 101, 160],
    'rows' => static function (int $n): array {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            // Few distinct times: many ties, which rowid orders.
            $rows[] = ['cron_runs', ['started_at' => mt_rand(1, 40) * 300_000, 'finished_at' => null, 'sapi' => 'cli', 'php' => '/usr/bin/php', 'php_version' => '8.3', 'report' => '{}']];
        }
        return $rows;
    },
    'runs' => [[
        'DELETE FROM cron_runs WHERE rowid NOT IN (SELECT rowid FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT 100)', [],
        'DELETE FROM cron_runs WHERE rowid NOT IN (SELECT k FROM (SELECT rowid AS k FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT 100) AS keep)', [],
    ]],
    'tables' => ['cron_runs'],
    'now' => ["'DELETE FROM cron_runs WHERE rowid NOT IN (SELECT k FROM (SELECT rowid AS k FROM cron_runs ORDER BY started_at DESC, rowid DESC LIMIT ' . self::KEEP_RUNS . ') AS keep)'"],
    'gone' => ['NOT IN (SELECT rowid FROM cron_runs'],
];

// Notices: the newest devices of a person (limits devices: 10) are kept, by when last seen, then first.
$cases[] = [
    'file' => 'Notices.php',
    'schema' => 'CREATE TABLE login_devices (token_hash TEXT NOT NULL, user TEXT NOT NULL, first_at INTEGER NOT NULL, last_at INTEGER NOT NULL, kind TEXT NOT NULL, session TEXT, PRIMARY KEY (token_hash, user))',
    'sizes' => [0, 1, 9, 10, 11, 25],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (['ann', 'bob'] as $user) {
            // Ties in last_at; first_at apart within each, so the order is one.
            $firsts = range(1, $n);
            shuffle($firsts);
            for ($i = 0; $i < $n; $i++) {
                $rows[] = ['login_devices', ['token_hash' => hash('sha256', "{$user}{$i}"), 'user' => $user, 'first_at' => $firsts[$i] * 1000, 'last_at' => mt_rand(1, 6) * 1_000_000, 'kind' => 'pc', 'session' => null]];
            }
        }
        return $rows;
    },
    'runs' => [[
        'DELETE FROM login_devices WHERE user = ? AND token_hash NOT IN (SELECT token_hash FROM login_devices WHERE user = ? ORDER BY last_at DESC, first_at DESC LIMIT 10)', ['ann', 'ann'],
        'DELETE FROM login_devices WHERE user = ? AND token_hash NOT IN (SELECT token_hash FROM (SELECT token_hash FROM login_devices WHERE user = ? ORDER BY last_at DESC, first_at DESC LIMIT 10) AS keep)', ['ann', 'ann'],
    ]],
    'tables' => ['login_devices'],
    'now' => ["NOT IN (SELECT token_hash FROM (SELECT token_hash FROM login_devices WHERE user = ? ORDER BY last_at DESC, first_at DESC LIMIT ' . (int) \$this->limits['devices'] . ') AS keep)')->execute([\$name, \$name])"],
    'gone' => ['NOT IN (SELECT token_hash FROM login_devices'],
];

// Notices: rows past KEEP (1,000) go, but never those of the hour ($since).
$cases[] = [
    'file' => 'Notices.php',
    'schema' => 'CREATE TABLE mail_notices (id INTEGER PRIMARY KEY, at INTEGER NOT NULL, kind TEXT NOT NULL, user TEXT NOT NULL, page TEXT, ok INTEGER, error TEXT)',
    'sizes' => [0, 1, 999, 1000, 1001, 1080],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (ids($n, 40) as $id) {
            $rows[] = ['mail_notices', ['id' => $id, 'at' => $id * 1000 + mt_rand(0, 999), 'kind' => 'login', 'user' => 'ann', 'page' => null, 'ok' => 1, 'error' => null]];
        }
        return $rows;
    },
    'runs' => array_map(static fn (int $since): array => [
        'DELETE FROM mail_notices WHERE at <= ? AND id <= (SELECT MAX(id) FROM mail_notices) - 1000', [$since],
        'DELETE FROM mail_notices WHERE at <= ? AND id <= (SELECT m FROM (SELECT MAX(id) - 1000 AS m FROM mail_notices) AS x)', [$since],
    ], [0, 30_000, 2_000_000]),
    'tables' => ['mail_notices'],
    'now' => ["'DELETE FROM mail_notices WHERE at <= ? AND id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM mail_notices) AS x)'"],
    'gone' => ['(SELECT MAX(id) FROM mail_notices) -'],
];

// WpImport: the records of the latest RUNS_KEPT (20) imports are kept.
$cases[] = [
    'file' => 'WpImport.php',
    'schema' => 'CREATE TABLE wp_imports (id INTEGER PRIMARY KEY, at INTEGER NOT NULL, actor TEXT NOT NULL, file TEXT NOT NULL, sha256 TEXT NOT NULL, created INTEGER NOT NULL, already INTEGER NOT NULL, report TEXT NOT NULL)',
    'sizes' => [0, 1, 19, 20, 21, 50],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (ids($n, 7) as $id) {
            $rows[] = ['wp_imports', ['id' => $id, 'at' => $id, 'actor' => 'ann', 'file' => 'a.xml', 'sha256' => hash('sha256', (string) $id), 'created' => 1, 'already' => 0, 'report' => '{}']];
        }
        return $rows;
    },
    'runs' => [[
        'DELETE FROM wp_imports WHERE id NOT IN (SELECT id FROM wp_imports ORDER BY id DESC LIMIT 20)', [],
        'DELETE FROM wp_imports WHERE id NOT IN (SELECT id FROM (SELECT id FROM wp_imports ORDER BY id DESC LIMIT 20) AS keep)', [],
    ]],
    'tables' => ['wp_imports'],
    'now' => ["'DELETE FROM ' . self::RUNS . ' WHERE id NOT IN (SELECT id FROM (SELECT id FROM ' . self::RUNS . ' ORDER BY id DESC LIMIT ' . self::RUNS_KEPT . ') AS keep)'"],
    'gone' => ["WHERE id NOT IN (SELECT id FROM ' . self::RUNS . ' ORDER BY"],
];

// FormNotices: the newest KEEP (1,000) notices are kept (two callers, one statement in trim()).
$cases[] = [
    'file' => 'FormNotices.php',
    'schema' => 'CREATE TABLE form_notices (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, test INTEGER NOT NULL, first INTEGER NOT NULL, last INTEGER NOT NULL, count INTEGER NOT NULL, ok INTEGER, error TEXT)',
    'sizes' => [0, 1, 999, 1000, 1001, 1080],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (ids($n, 40) as $id) {
            $rows[] = ['form_notices', ['id' => $id, 'at' => $id * 1000, 'test' => 0, 'first' => $id, 'last' => $id, 'count' => 1, 'ok' => 1, 'error' => null]];
        }
        return $rows;
    },
    'runs' => [[
        'DELETE FROM form_notices WHERE id <= (SELECT MAX(id) FROM form_notices) - 1000', [],
        'DELETE FROM form_notices WHERE id <= (SELECT m FROM (SELECT MAX(id) - 1000 AS m FROM form_notices) AS x)', [],
    ]],
    'tables' => ['form_notices'],
    'now' => ["\$this->db->exec('DELETE FROM form_notices WHERE id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM form_notices) AS x)')"],
    'gone' => ['(SELECT MAX(id) FROM form_notices) -'],
];

// FormNotices: the messages of a digest, by page and form, with the page's title.
$cases[] = [
    'file' => 'FormNotices.php',
    'schema' => "CREATE TABLE form_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, page TEXT NOT NULL, form TEXT NOT NULL, at INTEGER NOT NULL, fields TEXT NOT NULL, read_at INTEGER);
        CREATE TABLE page_meta (id TEXT PRIMARY KEY, title TEXT NOT NULL, date TEXT NOT NULL, description TEXT NOT NULL DEFAULT '')",
    'sizes' => [0, 1, 7, 60],
    'rows' => static function (int $n): array {
        $rows = [];
        // Some pages have no title (no page_meta): NULL, as before.
        foreach (['top' => 'トップ', 'contact' => 'お問い合わせ', 'en-contact' => 'Contact'] as $id => $title) {
            $rows[] = ['page_meta', ['id' => $id, 'title' => $title, 'date' => '2026-12-12', 'description' => '']];
        }
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = ['form_messages', ['page' => ['top', 'contact', 'en-contact', 'gone', 'data-x'][mt_rand(0, 4)], 'form' => ['', 'a', 'b'][mt_rand(0, 2)], 'at' => mt_rand(1, 50) * 1000, 'fields' => '[]', 'read_at' => null]];
        }
        return $rows;
    },
    'runs' => array_map(static fn (array $range): array => [
        'SELECT m.page, m.form, t.title, COUNT(*) AS n, MIN(m.at) AS first, MAX(m.at) AS last FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id > ? AND m.id <= ? GROUP BY m.page, m.form ORDER BY MIN(m.id)', $range,
        'SELECT m.page, m.form, MAX(t.title) AS title, COUNT(*) AS n, MIN(m.at) AS first, MAX(m.at) AS last FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id > ? AND m.id <= ? GROUP BY m.page, m.form ORDER BY MIN(m.id)', $range,
    ], [[0, 1000], [3, 40], [10, 11]]),
    'tables' => [],
    'now' => ["'SELECT m.page, m.form, MAX(t.title) AS title, COUNT(*) AS n, MIN(m.at) AS first, MAX(m.at) AS last FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id > ? AND m.id <= ? GROUP BY m.page, m.form ORDER BY MIN(m.id)'"],
    'gone' => ['SELECT m.page, m.form, t.title,'],
];

// FormRules::trim: the newest KEEP (1,000) runs are kept, and every run of the hour.
$cases[] = [
    'file' => 'FormRules.php',
    'schema' => 'CREATE TABLE rule_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, message INTEGER NOT NULL, rule TEXT NOT NULL, action TEXT NOT NULL, state TEXT NOT NULL, reason TEXT, entry TEXT)',
    'sizes' => [0, 1, 999, 1000, 1001, 1080],
    'rows' => static function (int $n): array {
        $rows = [];
        foreach (ids($n, 40) as $id) {
            $rows[] = ['rule_runs', ['id' => $id, 'at' => $id * 1000 + mt_rand(0, 999), 'message' => $id, 'rule' => 'r', 'action' => 'a', 'state' => 'done', 'reason' => null, 'entry' => null]];
        }
        return $rows;
    },
    'runs' => array_map(static fn (int $before): array => [
        'DELETE FROM rule_runs WHERE id <= (SELECT MAX(id) FROM rule_runs) - 1000 AND at <= ?', [$before],
        'DELETE FROM rule_runs WHERE id <= (SELECT m FROM (SELECT MAX(id) - 1000 AS m FROM rule_runs) AS x) AND at <= ?', [$before],
    ], [0, 30_000, 2_000_000]),
    'tables' => ['rule_runs'],
    'now' => ["'DELETE FROM rule_runs WHERE id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM rule_runs) AS x) AND at <= ?'"],
    'gone' => ['(SELECT MAX(id) FROM rule_runs) -'],
];

// Schedules::due: those whose time has come, the earliest first, at most $limit.
$cases[] = [
    'file' => 'Schedules.php',
    'schema' => 'CREATE TABLE schedules (page TEXT PRIMARY KEY, at INTEGER NOT NULL, revision INTEGER NOT NULL, source TEXT NOT NULL, made_at INTEGER NOT NULL, failed TEXT)',
    'sizes' => [0, 1, 5, 40],
    'rows' => static function (int $n): array {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            // Ties in at, which page orders.
            $rows[] = ['schedules', ['page' => 'p' . mt_rand(100, 999) . "-{$i}", 'at' => mt_rand(1, 8) * 60_000, 'revision' => $i, 'source' => "s{$i}", 'made_at' => 1, 'failed' => mt_rand(0, 4) === 0 ? 'gone' : null]];
        }
        return $rows;
    },
    'runs' => array_merge(...array_map(static fn (int $limit): array => array_map(static fn (int $now): array => [
        'SELECT page, at, revision, source, made_at FROM schedules WHERE failed IS NULL AND at <= ? ORDER BY at, page LIMIT ?', [$now, $limit],
        'SELECT page, at, revision, source, made_at FROM schedules WHERE failed IS NULL AND at <= ? ORDER BY at, page LIMIT ' . $limit, [$now],
    ], [0, 240_000, 600_000]), [1, 5, 50])),
    'tables' => [],
    'now' => ["'SELECT page, at, revision, source, made_at FROM schedules WHERE failed IS NULL AND at <= ? ORDER BY at, page LIMIT ' . \$limit);", "\$q->execute([\$now]);"],
    'gone' => ['ORDER BY at, page LIMIT ?'],
];

// 1  the old form and the new one, on the same tables
foreach ($cases as $c => $case) {
    foreach ($case['sizes'] as $n) {
        foreach ($case['runs'] as $r => [$old, $oldParams, $new, $newParams]) {
            mt_srand(1000 * $c + $n);
            $rows = ($case['rows'])($n);
            $was = after($case['schema'], $rows, $old, $oldParams, $case['tables']);
            $is = after($case['schema'], $rows, $new, $newParams, $case['tables']);
            check($was === $is, "{$case['file']} case {$c} run {$r}, {$n} rows: the new form gives " . substr($is, 0, 12) . ', the old ' . substr($was, 0, 12));
        }
    }
}

// The savepoints (Taxonomy::nested, WpImport's terms): RELEASE SAVEPOINT where RELEASE was, kept
// and rolled back to, inside a transaction, the same.
foreach ([true, false] as $back) {
    $dumps = [];
    foreach (['RELEASE x', 'RELEASE SAVEPOINT x'] as $release) {
        $db = db('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)', [['t', ['id' => 1, 'v' => 'a']]]);
        $db->exec('BEGIN IMMEDIATE');
        $db->exec('INSERT INTO t (v) VALUES (\'before\')');
        $db->exec('SAVEPOINT x');
        $db->exec('INSERT INTO t (v) VALUES (\'inside\')');
        if ($back) {
            $db->exec('ROLLBACK TO x');
        }
        $db->exec($release);
        $db->exec('INSERT INTO t (v) VALUES (\'after\')');
        $db->exec('COMMIT');
        $dumps[] = hash('sha256', json_encode($db->query('SELECT * FROM t ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
    }
    check($dumps[0] === $dumps[1], 'RELEASE SAVEPOINT gives what RELEASE gave, ' . ($back ? 'rolled back to' : 'kept'));
}
$cases[] = ['file' => 'Taxonomy.php', 'now' => ["\$this->db->exec('RELEASE SAVEPOINT taxonomy');"], 'gone' => ["'RELEASE taxonomy'"], 'count' => 2];
$cases[] = ['file' => 'WpImport.php', 'now' => ["\$this->db->exec('RELEASE SAVEPOINT wp_terms');"], 'gone' => ["'RELEASE wp_terms'"], 'count' => 2];

// 2  the code has the new forms and not the old ones
$squash = static fn (string $s): string => (string) preg_replace('/\s+/', ' ', $s);
foreach ($cases as $case) {
    $text = $squash((string) file_get_contents(__DIR__ . '/' . $case['file']));
    foreach ($case['now'] as $now) {
        $found = substr_count($text, $squash($now));
        check($found === ($case['count'] ?? 1), "{$case['file']} has the new form {$found} times: {$now}");
    }
    foreach ($case['gone'] as $gone) {
        check(!str_contains($text, $squash($gone)), "{$case['file']} has no more the old form: {$gone}");
    }
}

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . ' sqlite ' . (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn() . " (sql-portable): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
