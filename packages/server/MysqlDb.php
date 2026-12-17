<?php
// WebGenEngine's database on MySQL 8.0.17 or later, or MariaDB 10.5 or later (requirements D13,
// docs/design/mysql.md). The code writes SQLite's SQL; MysqlDb, a PDO, sends MySQL's: a fixed set of
// forms is read again (mysql.md §2.3) and anything else goes as it is written. On SQLite none of this
// is used: Db::open gives a plain PDO.
//   MysqlSql        the reading, pure (tested without a server, test-db.php)
//   MysqlDb         the connection: its settings, one writer at a time (§2.5), every table of the
//                   catalog (Schema.php) made beforehand, outside any transaction, and noted in the
//                   ledger {prefix}_master (in place of sqlite_master) when the code makes it (§2.4)
//   MysqlStatement  a prepared statement that takes the lock for a write outside a transaction

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use PDOStatement;

/**
 * SQLite's SQL as MySQL takes it (mysql.md §2.3, §3.3, §3.4). Every function is pure: what it is
 * given and the prefix of the tables' names decide what it gives.
 */
final class MysqlSql
{
    /** A prefix of the tables' names: a lower-case letter, letters and digits, then "_" (mysql.md §3.6). */
    public const PREFIX = '/^[a-z][a-z0-9]{0,11}_$/D';
    public const DEFAULT_PREFIX = 'wge_';
    /** Collations that compare and order as SQLite's BINARY: by bytes, trailing spaces kept (§3.3, §7.1). */
    public const COLLATION_MYSQL = 'utf8mb4_0900_bin';
    public const COLLATION_MARIADB = 'utf8mb4_nopad_bin';
    /**
     * ANSI_QUOTES: "of" is a name, as in SQLite (§1.2). PIPES_AS_CONCAT: "a || b" joins strings, as
     * in SQLite; MySQL's own meaning is OR, which SQLite never gives it (no error, another answer).
     * NO_BACKSLASH_ESCAPES: a backslash in a string is a character, as in SQLite and in the layer's
     * own reading of strings (tokens(): '' alone escapes a quote), and LIKE has no escape but the one
     * ESCAPE names; PDO::quote then doubles a quote, as SQLite's (the review of the layer, low 2).
     */
    public const SQL_MODE = 'ANSI_QUOTES,PIPES_AS_CONCAT,NO_BACKSLASH_ESCAPES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';
    /** Text keys that need more than VARCHAR(255) (§3.4). */
    private const KEY_LENGTH = ['site_files.path' => 768, 'moved_pages.path' => 768, 'moved_pages_hidden.path' => 768, 'stopped_pages.path' => 768];
    /** Keys too long for an index: kept unique by the SHA-256 of their value, in a generated column (§3.4). */
    private const HASHED = ['redirects.from_path' => 'VARCHAR(1000)', 'wp_import_items.source' => 'LONGTEXT'];
    /** Keys of ASCII only (base64url), longer than 768 characters of utf8mb4 would allow (§3.4). */
    private const ASCII = ['passkeys.credential' => 1400];
    /** Words after which a name is not a table's alias. */
    private const NOT_ALIAS = ['WHERE', 'LEFT', 'RIGHT', 'INNER', 'OUTER', 'CROSS', 'NATURAL', 'JOIN', 'ON', 'USING', 'ORDER', 'GROUP', 'HAVING', 'LIMIT', 'SET', 'VALUES', 'SELECT', 'UNION', 'AND', 'OR', 'NOT', 'AS', 'DEFAULT', 'FOR', 'WINDOW'];

    /**
     * What a statement is and the SQL to send for it: [sql, kind]. Kinds: read, write, ignore (an
     * INSERT OR IGNORE: a duplicate key is nothing inserted), begin, commit, rollback, savepoint (sent
     * as it is), pragma, table, index, column (made by MysqlDb).
     *
     * @return array{0: string, 1: string}
     */
    public static function statement(string $sql, string $prefix): array
    {
        // One statement a string (the review of the layer, low 3): a ";" with anything after it but
        // spaces is refused, before anything is sent; the connection takes one too (MysqlDb::options).
        $all = self::tokens($sql);
        foreach ($all as $i => [$type, $text]) {
            if ($type === 'p' && $text === ';' && self::nextSolid($all, $i) !== null) {
                throw new \InvalidArgumentException('one statement at a time (docs/design/mysql.md §2.3): ' . self::shown($sql));
            }
        }
        $words = self::words($sql, 3);
        $first = $words[0] ?? '';
        return match (true) {
            $first === 'BEGIN' => [$sql, 'begin'],
            $first === 'COMMIT' || $first === 'END' => [$sql, 'commit'],
            $first === 'ROLLBACK' => ($words[1] ?? '') === 'TO' ? [$sql, 'savepoint'] : [$sql, 'rollback'],
            $first === 'SAVEPOINT' => [$sql, 'savepoint'],
            // SQLite takes RELEASE alone; MySQL needs RELEASE SAVEPOINT (§1.3).
            $first === 'RELEASE' => [($words[1] ?? '') === 'SAVEPOINT' ? $sql : (string) preg_replace('/^\s*RELEASE\b/i', 'RELEASE SAVEPOINT', $sql), 'savepoint'],
            $first === 'PRAGMA' => [$sql, 'pragma'],
            $first === 'CREATE' && ($words[1] ?? '') === 'TABLE' => [$sql, 'table'],
            $first === 'CREATE' && (($words[1] ?? '') === 'INDEX' || (($words[1] ?? '') === 'UNIQUE' && ($words[2] ?? '') === 'INDEX')) => [$sql, 'index'],
            $first === 'ALTER' && ($words[1] ?? '') === 'TABLE' => [$sql, 'column'],
            in_array($first, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true) => self::dml($sql, $prefix),
            default => throw new \InvalidArgumentException('not written for MySQL (docs/design/mysql.md §2.3): ' . self::shown($sql)),
        };
    }

    /**
     * A SELECT, INSERT, UPDATE, DELETE or REPLACE with the tables' names prefixed where they stand
     * as tables (after FROM, JOIN, INTO, UPDATE, and as the qualifier of a column), never as columns
     * ("terms" is both) nor in strings; sqlite_master as the ledger (its column sql quoted, a word
     * MySQL keeps for itself); INSERT OR IGNORE as INSERT (kind
     * ignore), INSERT OR REPLACE as REPLACE, ON CONFLICT … DO UPDATE as ON DUPLICATE KEY UPDATE.
     *
     * @return array{0: string, 1: string}
     */
    public static function dml(string $sql, string $prefix): array
    {
        $t = self::tokens($sql);
        $at = array_keys(array_filter($t, static fn (array $x): bool => $x[0] !== ' '));
        $up = static fn (int $k): string => isset($at[$k]) && $t[$at[$k]][0] === 'w' ? strtoupper($t[$at[$k]][1]) : '';
        $nameAt = static fn (int $k): ?string => !isset($at[$k]) ? null : match ($t[$at[$k]][0]) {
            'w' => in_array(strtoupper($t[$at[$k]][1]), self::NOT_ALIAS, true) ? null : $t[$at[$k]][1],
            'q' => str_replace('""', '"', substr($t[$at[$k]][1], 1, -1)),
            default => null,
        };
        // Pass 1: the tables where they stand as tables, and their aliases. After FROM (and UPDATE) a
        // list of them, by commas ("FROM pages, page_meta": the review of the layer, low 1): each one.
        $tables = [];
        $aliases = [];
        $places = [];
        // The table at $j (and its alias): the place after them, or null where none stands there.
        $take = function (int $j) use ($at, $t, $up, $nameAt, &$tables, &$aliases, &$places): ?int {
            $name = $nameAt($j);
            if ($name === null || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
                return null;
            }
            // A name with its schema (information_schema.TABLES): not one of WebGenEngine's tables,
            // neither part prefixed.
            if (isset($at[$j + 1]) && $t[$at[$j + 1]][1] === '.') {
                return null;
            }
            $places[$at[$j]] = $name;
            $tables[$name] = true;
            $as = $up($j + 1) === 'AS';
            $alias = $as ? $nameAt($j + 2) : $nameAt($j + 1);
            if ($alias !== null) {
                $aliases[$alias] = true;
            }
            return $j + ($as ? 3 : ($alias !== null ? 2 : 1));
        };
        for ($k = 0; $k < count($at); $k++) {
            $word = $up($k);
            if (!in_array($word, ['FROM', 'JOIN', 'INTO', 'UPDATE'], true)) {
                continue;
            }
            $after = $take($k + 1);
            while ($after !== null && in_array($word, ['FROM', 'UPDATE'], true) && isset($at[$after]) && $t[$at[$after]][1] === ',') {
                $after = $take($after + 1);
            }
        }
        // A comma of a FROM's (or UPDATE's) list, in its own brackets, before the next part (WHERE,
        // GROUP, …, SET, an upsert's ON CONFLICT), whose next is not a table read above (after a
        // subquery, a schema's name, a join's ON or USING): refused, never sent with the table after
        // it unprefixed (the review of the layer, low 1). The code joins no tables by commas.
        $ends = ['WHERE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'UNION', 'EXCEPT', 'INTERSECT', 'SET', 'WINDOW', 'FOR'];
        for ($k = 0; $k < count($at); $k++) {
            if (!in_array($up($k), ['FROM', 'UPDATE'], true)) {
                continue;
            }
            $depth = 0;
            for ($j = $k + 1; $j < count($at); $j++) {
                $text = $t[$at[$j]][1];
                if ($text === '(' || $text === ')') {
                    $depth += $text === '(' ? 1 : -1;
                    if ($depth < 0) {
                        break;
                    }
                    continue;
                }
                if ($depth > 0) {
                    continue;
                }
                if (in_array($up($j), $ends, true) || ($up($j) === 'ON' && in_array($up($j + 1), ['CONFLICT', 'DUPLICATE'], true))) {
                    break;
                }
                if ($text === ',' && !isset($places[$at[$j + 1] ?? -1])) {
                    throw new \InvalidArgumentException('a list of tables by commas is read for MySQL only as table names (docs/design/mysql.md §2.3): ' . self::shown($sql));
                }
            }
        }
        // A LIKE has its ESCAPE unless its pattern is one fixed string of no "\": MariaDB reads "\" as
        // LIKE's escape where none is written, NO_BACKSLASH_ESCAPES or not (MySQL then has none, SQLite
        // never), so a value's pattern would match otherwise there. The code's write ESCAPE '!' (§2.3).
        $boundary = ['AND', 'OR', 'THEN', 'WHEN', 'ELSE', 'END', 'WHERE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'UNION', 'EXCEPT', 'INTERSECT', 'ON', 'SET', 'FROM', 'JOIN'];
        for ($k = 0; $k < count($at); $k++) {
            if ($up($k) !== 'LIKE') {
                continue;
            }
            $pattern = [];
            $escaped = false;
            $depth = 0;
            for ($j = $k + 1; $j < count($at); $j++) {
                $text = $t[$at[$j]][1];
                if ($depth === 0 && $up($j) === 'ESCAPE') {
                    $escaped = true;
                    break;
                }
                if ($depth === 0 && ($text === ')' || $text === ',' || $text === ';' || in_array($up($j), $boundary, true))) {
                    break;
                }
                $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
                $pattern[] = $t[$at[$j]];
            }
            if (!$escaped && (count($pattern) !== 1 || $pattern[0][0] !== 's' || str_contains($pattern[0][1], '\\'))) {
                throw new \InvalidArgumentException('a LIKE of a pattern given as a value, or with "\\", needs ESCAPE for MySQL and MariaDB alike (docs/design/mysql.md §2.3): ' . self::shown($sql));
            }
        }
        $table = static fn (string $name): string => $name === 'sqlite_master' ? $prefix . '_master' : $prefix . $name;
        $kind = match ($up(0)) {
            'SELECT' => 'read',
            'INSERT' => $up(1) === 'OR' && $up(2) === 'IGNORE' ? 'ignore' : 'write',
            default => 'write',
        };
        // Pass 2: the SQL again.
        $out = '';
        $n = count($t);
        for ($i = 0; $i < $n; $i++) {
            [$type, $text] = $t[$i];
            if (isset($places[$i])) {
                $out .= $table($places[$i]);
                continue;
            }
            if ($type !== 'w') {
                $out .= $text;
                continue;
            }
            $word = strtoupper($text);
            $next = self::nextSolid($t, $i);
            // The ledger's column sql (sqlite_master's), a reserved word of MySQL's: quoted.
            if ($word === 'SQL' && isset($tables['sqlite_master'])) {
                $out .= '"sql"';
                continue;
            }
            // INSERT OR IGNORE: a plain INSERT, whose duplicate key MysqlDb takes as nothing inserted
            // (MySQL's INSERT IGNORE would also cut a value too long, or make a NULL ''). INSERT OR
            // REPLACE: REPLACE, which deletes and inserts as SQLite's does.
            if ($word === 'INSERT' && $next !== null && strtoupper($t[$next][1]) === 'OR') {
                $how = self::nextSolid($t, $next);
                $what = $how === null ? '' : strtoupper($t[$how][1]);
                if ($what === 'IGNORE' || $what === 'REPLACE') {
                    $out .= $what === 'IGNORE' ? 'INSERT' : 'REPLACE';
                    $i = $how;
                    continue;
                }
            }
            // ON CONFLICT (…) DO UPDATE SET → ON DUPLICATE KEY UPDATE (the tables here have one unique key, §2.3)
            if ($word === 'ON' && $next !== null && strtoupper($t[$next][1]) === 'CONFLICT') {
                $j = $next;
                $depth = 0;
                while (++$j < $n) {
                    if ($t[$j][1] === '(') {
                        $depth++;
                    } elseif ($t[$j][1] === ')' && --$depth === 0) {
                        break;
                    }
                }
                $do = self::nextSolid($t, $j);
                $what = $do === null ? null : self::nextSolid($t, $do);
                $set = $what === null ? null : self::nextSolid($t, $what);
                if ($do === null || strtoupper($t[$do][1]) !== 'DO' || $what === null || strtoupper($t[$what][1]) !== 'UPDATE' || $set === null || strtoupper($t[$set][1]) !== 'SET') {
                    throw new \InvalidArgumentException('only ON CONFLICT (…) DO UPDATE SET is read for MySQL: ' . self::shown($sql));
                }
                $out .= 'ON DUPLICATE KEY UPDATE';
                $i = $set;
                continue;
            }
            // excluded.x → VALUES(x)
            if ($word === 'EXCLUDED' && $next !== null && $t[$next][1] === '.') {
                $column = self::nextSolid($t, $next);
                if ($column !== null) {
                    $out .= 'VALUES(' . $t[$column][1] . ')';
                    $i = $column;
                    continue;
                }
            }
            // A table's name as the qualifier of a column (page_meta.description), not an alias.
            if ($next === $i + 1 && $t[$next][1] === '.' && isset($tables[$text]) && !isset($aliases[$text])) {
                $out .= $table($text);
                continue;
            }
            $out .= $text;
        }
        return [$out, $kind];
    }

    /**
     * A PRAGMA as MySQL does it: [form, sql]; form "exec" (nothing read) or "query" (rows read).
     *
     * @return array{0: string, 1: string}
     */
    public static function pragma(string $sql, string $prefix): array
    {
        if (preg_match('/^\s*PRAGMA\s+foreign_keys\s*=\s*(ON|OFF|1|0|TRUE|FALSE)\s*;?\s*$/iD', $sql, $m) === 1) {
            return ['exec', 'SET FOREIGN_KEY_CHECKS = ' . (in_array(strtoupper($m[1]), ['ON', '1', 'TRUE'], true) ? '1' : '0')];
        }
        if (preg_match('/^\s*PRAGMA\s+foreign_keys\s*;?\s*$/iD', $sql) === 1) {
            return ['query', 'SELECT @@FOREIGN_KEY_CHECKS AS foreign_keys'];
        }
        if (preg_match('/^\s*PRAGMA\s+busy_timeout\s*=\s*(\d{1,9})\s*;?\s*$/iD', $sql, $m) === 1) {
            return ['exec', 'SET SESSION innodb_lock_wait_timeout = ' . max(1, (int) ceil((int) $m[1] / 1000))];
        }
        // Read back in SQLite's unit, so that a wait set for a while is put back as it was
        // (Accounts::writeUnlessBusy, standalone.md §4.2.1).
        if (preg_match('/^\s*PRAGMA\s+busy_timeout\s*;?\s*$/iD', $sql) === 1) {
            return ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout * 1000 AS timeout'];
        }
        if (preg_match('/^\s*PRAGMA\s+table_info\s*\(\s*"?([a-z_][a-z0-9_]*)"?\s*\)\s*;?\s*$/iD', $sql, $m) === 1) {
            return ['query', "SELECT \"COLUMN_NAME\" AS \"name\", \"COLUMN_TYPE\" AS \"type\", \"IS_NULLABLE\" = 'NO' AS \"notnull\", \"COLUMN_DEFAULT\" AS \"dflt_value\" FROM information_schema.\"COLUMNS\" WHERE \"TABLE_SCHEMA\" = DATABASE() AND \"TABLE_NAME\" = '" . $prefix . $m[1] . "' ORDER BY \"ORDINAL_POSITION\""];
        }
        throw new \InvalidArgumentException('a PRAGMA not read for MySQL: ' . self::shown($sql));
    }

    /**
     * The statements that make on a server what it has not of a catalog (Schema::TABLES' form: by
     * table, its CREATE TABLE, then its CREATE INDEXes and ADD COLUMNs): a table missing, a column
     * missing (page_meta.path, added after), an index missing. Nothing is changed or taken away
     * (updates.md §11). $server is what the server has, by the tables' names as they are there
     * (prefixed): tables, their columns (MySQL's types, as createTable gives them) and indexes; an
     * empty one gives every statement, those of a new database.
     *
     * @param array<string, list<string>> $catalog
     * @param array{tables?: array<string, true>, columns?: array<string, array<string, array{type: string, null: bool}>>, indexes?: array<string, array<string, true>>} $server
     * @return list<string>
     */
    public static function catalog(array $catalog, string $prefix, string $collation, array $server): array
    {
        $out = [];
        foreach ($catalog as $table => $statements) {
            [$name, $create, $types] = self::createTable($statements[0], $prefix, $collation);
            if ($name !== $table) {
                throw new \InvalidArgumentException("the catalog's {$table} begins with the CREATE TABLE of {$name}");
            }
            $there = $prefix . $table;
            if (isset($server['tables'][$there])) {
                $types = $server['columns'][$there] ?? [];
            } else {
                $out[] = $create;
            }
            // The columns first: an index may be on one added.
            $indexes = [];
            foreach (array_slice($statements, 1) as $sql) {
                if (preg_match('/^\s*ALTER\s/i', $sql) === 1) {
                    [$on, $column, $alter] = self::addColumn($sql, $prefix, $collation);
                    if ($on !== $table) {
                        throw new \InvalidArgumentException("the catalog's {$table} adds a column to {$on}");
                    }
                    if (!isset($types[$column])) {
                        $out[] = $alter;
                        $types[$column] = self::addedType($sql);
                    }
                } else {
                    $indexes[] = self::createIndex($sql);
                }
            }
            foreach ($indexes as $index) {
                if ($index['table'] !== $table) {
                    throw new \InvalidArgumentException("the catalog's {$table} has an index on {$index['table']}");
                }
                if (!isset($server['indexes'][$there][$index['name']])) {
                    array_push($out, ...self::indexStatements($index, $prefix, $types));
                }
            }
        }
        return $out;
    }

    /**
     * The columns of a table of the catalog as SQLite's PRAGMA table_info gives them (cid, name, type,
     * notnull, dflt_value, pk): its CREATE TABLE's, then those its ADD COLUMNs add. MySQL's own columns
     * (a rowid, a hash's, one live edition's) are not among them, as on SQLite.
     *
     * @param list<string> $statements the catalog's for the table
     * @return list<array{cid: int, name: string, type: string, notnull: int, dflt_value: string|null, pk: int}>
     */
    public static function sqliteColumns(array $statements): array
    {
        if (preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"?[a-z_][a-z0-9_]*"?\s*\((.*)\)\s*;?\s*$/isD', $statements[0] ?? '', $m) !== 1) {
            throw new \InvalidArgumentException('a CREATE TABLE not read: ' . self::shown($statements[0] ?? ''));
        }
        $parts = self::parts($m[1]);
        foreach ($statements as $sql) {
            if (preg_match('/^\s*ALTER\s+TABLE\s+"?[a-z_][a-z0-9_]*"?\s+ADD\s+(?:COLUMN\s+)?(.+?)\s*;?\s*$/isD', $sql, $a) === 1) {
                $parts[] = $a[1];
            }
        }
        $keys = [];
        foreach ($parts as $part) {
            if (preg_match('/^PRIMARY\s+KEY\s*\(([^)]*)\)$/i', $part, $c) === 1) {
                foreach (explode(',', $c[1]) as $i => $column) {
                    $keys[trim($column, " \"\t\n")] = $i + 1;
                }
            }
        }
        $out = [];
        $seen = [];
        foreach ($parts as $part) {
            // A column in the CREATE TABLE and added too (page_meta.description) is one column.
            if (preg_match('/^"?([a-z_][a-z0-9_]*)"?\s+(TEXT|INTEGER)\b(.*)$/isD', trim($part), $c) !== 1 || isset($seen[$c[1]])) {
                continue;
            }
            $seen[$c[1]] = true;
            $default = preg_match("/\\bDEFAULT\\s+('(?:[^']|'')*'|-?\\d+)/i", $c[3], $d) === 1 ? $d[1] : null;
            $out[] = [
                'cid' => count($out),
                'name' => $c[1],
                'type' => strtoupper($c[2]),
                'notnull' => preg_match('/\bNOT\s+NULL\b/i', $c[3]) === 1 ? 1 : 0,
                'dflt_value' => $default,
                'pk' => preg_match('/\bPRIMARY\s+KEY\b/i', $c[3]) === 1 ? 1 : ($keys[$c[1]] ?? 0),
            ];
        }
        return $out;
    }

    /** @return array{type: string, null: bool} the MySQL type of the column an ADD COLUMN adds */
    private static function addedType(string $sql): array
    {
        preg_match('/^\s*ALTER\s+TABLE\s+"?([a-z_][a-z0-9_]*)"?\s+ADD\s+(?:COLUMN\s+)?(.+?)\s*;?\s*$/isD', $sql, $m);
        $more = self::column($m[1], $m[2], [], self::COLLATION_MYSQL)[3];
        return ['type' => $more['type'], 'null' => $more['null']];
    }

    /**
     * A CREATE TABLE of SQLite as MySQL's: [table, sql, types], types each column's MySQL type (lower
     * case, without its length) and whether it takes NULL, by name. The rules of mysql.md §3.3 and §3.4: INTEGER as BIGINT (AUTO_INCREMENT for an INTEGER
     * PRIMARY KEY with no CHECK), TEXT as VARCHAR where it is a key and LONGTEXT elsewhere, REFERENCES
     * as the table's FOREIGN KEY, a rowid for a table with no primary key (as SQLite's).
     *
     * @return array{0: string, 1: string, 2: array<string, array{type: string, null: bool}>}
     */
    public static function createTable(string $sql, string $prefix, string $collation): array
    {
        if (preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([a-z_][a-z0-9_]*)"?\s*\((.*)\)\s*;?\s*$/isD', $sql, $m) !== 1) {
            throw new \InvalidArgumentException('a CREATE TABLE not read for MySQL: ' . self::shown($sql));
        }
        $name = $m[1];
        $parts = self::parts($m[2]);
        $keys = [];
        $hasKey = false;
        foreach ($parts as $part) {
            if (preg_match('/^(PRIMARY\s+KEY|UNIQUE)\s*\(([^)]*)\)$/i', $part, $c) === 1) {
                foreach (explode(',', $c[2]) as $column) {
                    $keys[trim($column, " \"\t\n")] = true;
                }
                $hasKey = $hasKey || stripos($c[1], 'PRIMARY') === 0;
            }
        }
        $columns = [];
        $tail = [];
        $foreign = [];
        $types = [];
        foreach ($parts as $part) {
            if (preg_match('/^(PRIMARY\s+KEY|UNIQUE)\s*\(([^)]*)\)$/i', $part, $c) === 1) {
                $tail[] = (stripos($c[1], 'PRIMARY') === 0 ? 'PRIMARY KEY' : 'UNIQUE') . ' (' . implode(', ', array_map(static fn (string $x): string => '"' . trim($x, " \"\t\n") . '"', explode(',', $c[2]))) . ')';
                continue;
            }
            [$column, $type, $extra, $more] = self::column($name, $part, $keys, $collation);
            $hasKey = $hasKey || preg_match('/\bPRIMARY\s+KEY\b/i', $part) === 1 || isset(self::HASHED["{$name}.{$column}"]);
            $columns[] = $type;
            $types[$column] = ['type' => $more['type'], 'null' => $more['null']];
            foreach ($extra as $line) {
                $columns[] = $line;
            }
            foreach ($more['tail'] as $line) {
                $tail[] = $line;
            }
            if ($more['references'] !== null) {
                $foreign[] = 'FOREIGN KEY ("' . $column . '") REFERENCES "' . $prefix . $more['references'][0] . '" ("' . $more['references'][1] . '")' . ($more['references'][2] ? ' ON DELETE CASCADE' : '');
            }
        }
        if (!$hasKey) {
            // SQLite gives every table a rowid; the code reads cron_runs' (§1.2).
            $columns[] = '"rowid" BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $types['rowid'] = ['type' => 'bigint', 'null' => false];
        }
        $mysql = 'CREATE TABLE IF NOT EXISTS "' . $prefix . $name . "\" (\n  " . implode(",\n  ", [...$columns, ...$tail, ...$foreign]) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$collation}";
        return [$name, $mysql, $types];
    }

    /**
     * A CREATE INDEX of SQLite: [name, table, unique, columns, where]; where is [column, value] for a
     * partial unique index (one live edition), made in MySQL as a generated column with a unique key.
     *
     * @return array{name: string, table: string, unique: bool, columns: list<string>, where: array{0: string, 1: string}|null}
     */
    public static function createIndex(string $sql): array
    {
        if (preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([a-z_][a-z0-9_]*)"?\s+ON\s+"?([a-z_][a-z0-9_]*)"?\s*\(([^)]*)\)\s*(?:WHERE\s+"?([a-z_][a-z0-9_]*)"?\s*=\s*\'([a-z0-9_-]*)\')?\s*;?\s*$/isD', $sql, $m) !== 1) {
            throw new \InvalidArgumentException('a CREATE INDEX not read for MySQL: ' . self::shown($sql));
        }
        return [
            'name' => $m[2],
            'table' => $m[3],
            'unique' => trim($m[1]) !== '',
            'columns' => array_map(static fn (string $x): string => trim($x, " \"\t\n"), explode(',', $m[4])),
            'where' => ($m[5] ?? '') !== '' ? [$m[5], $m[6]] : null,
        ];
    }

    /**
     * The statements that make an index of createIndex() on a table whose columns have $types (MySQL's,
     * by name): a LONGTEXT column in it becomes VARCHAR(255) first (an index takes no LONGTEXT).
     *
     * @param array<string, array{type: string, null: bool}> $types
     * @return list<string>
     */
    public static function indexStatements(array $index, string $prefix, array $types): array
    {
        $table = '"' . $prefix . $index['table'] . '"';
        if ($index['where'] !== null) {
            [$column, $value] = $index['where'];
            return ["ALTER TABLE {$table} ADD COLUMN \"{$index['name']}\" TINYINT AS (CASE WHEN \"{$column}\" = '{$value}' THEN 1 END) STORED, ADD UNIQUE KEY \"{$index['name']}\" (\"{$index['name']}\")"];
        }
        $out = [];
        foreach ($index['columns'] as $column) {
            if (isset($types[$column]) && in_array(strtolower($types[$column]['type']), ['longtext', 'mediumtext', 'text'], true)) {
                $out[] = "ALTER TABLE {$table} MODIFY COLUMN \"{$column}\" VARCHAR(255)" . ($types[$column]['null'] ? '' : ' NOT NULL');
            }
        }
        $out[] = 'CREATE ' . ($index['unique'] ? 'UNIQUE ' : '') . "INDEX \"{$index['name']}\" ON {$table} (" . implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $index['columns'])) . ')';
        return $out;
    }

    /**
     * An ALTER TABLE … ADD COLUMN of SQLite: [table, column, the MySQL statement].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function addColumn(string $sql, string $prefix, string $collation): array
    {
        if (preg_match('/^\s*ALTER\s+TABLE\s+"?([a-z_][a-z0-9_]*)"?\s+ADD\s+(?:COLUMN\s+)?(.+?)\s*;?\s*$/isD', $sql, $m) !== 1) {
            throw new \InvalidArgumentException('an ALTER TABLE not read for MySQL (columns are only added, updates.md §11): ' . self::shown($sql));
        }
        [$column, $type] = self::column($m[1], $m[2], [], $collation);
        return [$m[1], $column, 'ALTER TABLE "' . $prefix . $m[1] . '" ADD COLUMN ' . $type];
    }

    /**
     * One column of a CREATE TABLE: [name, its MySQL definition, lines added after it, more].
     *
     * @param array<string, true> $keys the columns of the table's keys
     * @return array{0: string, 1: string, 2: list<string>, 3: array{type: string, null: bool, tail: list<string>, references: array{0: string, 1: string, 2: bool}|null}}
     */
    private static function column(string $table, string $part, array $keys, string $collation): array
    {
        if (preg_match('/^"?([a-z_][a-z0-9_]*)"?\s+(TEXT|INTEGER)\b(.*)$/isD', trim($part), $c) !== 1) {
            throw new \InvalidArgumentException('a column not read for MySQL in ' . $table . ': ' . self::shown($part));
        }
        [, $name, $type, $rest] = $c;
        $references = null;
        if (preg_match('/\s*REFERENCES\s+"?([a-z_][a-z0-9_]*)"?\s*\(\s*"?([a-z_][a-z0-9_]*)"?\s*\)(\s+ON\s+DELETE\s+CASCADE)?/i', $rest, $r) === 1) {
            $references = [$r[1], $r[2], ($r[3] ?? '') !== ''];
            $rest = str_replace($r[0], '', $rest);
        }
        $rest = (string) preg_replace('/\s*\bAUTOINCREMENT\b/i', '', $rest);
        $primary = preg_match('/\bPRIMARY\s+KEY\b/i', $rest) === 1;
        $isKey = $primary || preg_match('/\bUNIQUE\b/i', $rest) === 1 || $references !== null || isset($keys[$name]);
        $extra = [];
        $tail = [];
        $at = "{$table}.{$name}";
        if (strtoupper($type) === 'INTEGER') {
            $sqlType = $primary ? (preg_match('/\bCHECK\b/i', $rest) === 1 ? 'BIGINT NOT NULL' : 'BIGINT NOT NULL AUTO_INCREMENT') : 'BIGINT';
            $plain = 'BIGINT';
        } elseif (isset(self::HASHED[$at])) {
            $sqlType = self::HASHED[$at];
            $plain = strtolower(explode('(', $sqlType)[0]);
            $rest = (string) preg_replace('/\s*\bPRIMARY\s+KEY\b/i', ' NOT NULL', $rest);
            $extra[] = '"' . $name . '_key" BINARY(32) AS (UNHEX(SHA2("' . $name . '", 256))) STORED';
            $tail[] = 'UNIQUE KEY "' . $name . '_key" ("' . $name . '_key")';
        } elseif (isset(self::ASCII[$at])) {
            $sqlType = 'VARCHAR(' . self::ASCII[$at] . ') CHARACTER SET ascii COLLATE ascii_bin';
            $plain = 'varchar';
        } elseif ($isKey) {
            $sqlType = 'VARCHAR(' . (self::KEY_LENGTH[$at] ?? 255) . ')';
            $plain = 'varchar';
        } else {
            $sqlType = 'LONGTEXT';
            $plain = 'longtext';
            // MySQL takes a default for LONGTEXT only as an expression (8.0.13 and later; MariaDB too).
            $rest = (string) preg_replace("/\\bDEFAULT\\s+('(?:[^']|'')*')/i", 'DEFAULT ($1)', $rest);
        }
        $definition = trim('"' . $name . '" ' . $sqlType . ' ' . trim((string) preg_replace('/\s+/', ' ', $rest)));
        $null = preg_match('/\bNOT\s+NULL\b|\bPRIMARY\s+KEY\b/i', $sqlType . ' ' . $rest) !== 1;
        return [$name, $definition, $extra, ['type' => $plain, 'null' => $null, 'tail' => $tail, 'references' => $references]];
    }

    /** The top-level parts of a CREATE TABLE's body, split at its commas. @return list<string> */
    private static function parts(string $body): array
    {
        $out = [];
        $depth = 0;
        $current = '';
        foreach (self::tokens($body) as [$type, $text]) {
            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
            }
            if ($text === ',' && $depth === 0) {
                $out[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $text;
        }
        if (trim($current) !== '') {
            $out[] = trim($current);
        }
        return $out;
    }

    /**
     * The SQL in tokens: [type, text]; type w a word, q a "quoted" name, s a 'string', n a number,
     * " " spaces, p anything else (one character, or a two-character operator).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function tokens(string $sql): array
    {
        preg_match_all('/(\s+)|(\'(?:[^\']|\'\')*\')|("(?:[^"]|"")*")|([A-Za-z_][A-Za-z0-9_]*)|(\d+(?:\.\d+)?)|(<>|!=|<=|>=|\|\||.)/s', $sql, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $type = match (true) {
                ($x[1] ?? '') !== '' => ' ',
                ($x[2] ?? '') !== '' => 's',
                ($x[3] ?? '') !== '' => 'q',
                ($x[4] ?? '') !== '' => 'w',
                ($x[5] ?? '') !== '' => 'n',
                default => 'p',
            };
            $out[] = [$type, $x[0]];
        }
        return $out;
    }

    /** The first $count words of the SQL, upper-cased. @return list<string> */
    private static function words(string $sql, int $count): array
    {
        $out = [];
        foreach (self::tokens($sql) as [$type, $text]) {
            if ($type === ' ') {
                continue;
            }
            if ($type !== 'w' || count($out) === $count) {
                break;
            }
            $out[] = strtoupper($text);
        }
        return $out;
    }

    private static function nextSolid(array $t, int $i): ?int
    {
        for ($j = $i + 1; $j < count($t); $j++) {
            if ($t[$j][0] !== ' ') {
                return $j;
            }
        }
        return null;
    }

    /** The start of a statement, for an error: never its values (they are bound, or are the code's own). */
    public static function shown(string $sql): string
    {
        $one = trim((string) preg_replace('/\s+/', ' ', $sql));
        return mb_strlen($one) > 120 ? mb_substr($one, 0, 120) . '…' : $one;
    }
}

/**
 * A connection to MySQL or MariaDB that takes WebGenEngine's SQLite SQL (mysql.md §2). One writer at
 * a time, as SQLite: a write transaction takes the row of {prefix}_lock first, before it reads
 * anything (§2.5), and so does a write outside a transaction.
 *
 * The tables (§2.4): every one of the catalog (Schema.php), with its indexes and columns, is made
 * when the database is first opened and when the catalog has changed (a new version), outside any
 * transaction: MySQL commits a transaction at a CREATE TABLE, and a table made inside one cannot be
 * read in it (1412) nor, on MySQL 8, made while another writes the table it refers to (1205). The
 * code's CREATE TABLE of a table of the catalog then only notes it in {prefix}_master, which the code
 * reads as sqlite_master, in the code's transaction if one is open: a rollback takes the table back
 * from the code's view, as on SQLite. A table not in the catalog (the tests') is made when the code
 * makes it, outside a transaction; inside one it is refused.
 */
final class MysqlDb extends PDO
{
    /** The settings' keys: settings.php's database (mysql.md §3.1); ssl: TLS (§3.1). */
    public const KEYS = ['driver', 'host', 'port', 'name', 'user', 'password', 'prefix', 'ssl'];
    /** The keys of settings.php's database.ssl: ca, the CA's file the server's certificate is checked against; verify (true by default). */
    public const SSL_KEYS = ['ca', 'verify'];
    /** Seconds the catalog's making waits: for another request making it, and for a table in use. */
    public const CATALOG_WAIT = 30;
    /** Seconds a connection waits to be made (the review of the layer, low 4). */
    public const CONNECT_SECONDS = 5;
    /**
     * Seconds each read of the site's connection waits at most (mysqlnd waits 86400 by itself): a
     * statement's answer, a row of a backup's rows read as they come. Longer than any statement of a
     * request's or cron's (the catalog's tables are made in seconds).
     */
    public const READ_SECONDS = 120;

    private readonly string $prefix;
    private readonly string $collation;
    private readonly bool $mariaDb;
    private readonly string $server;
    /** @var array<string, true>|null the ledger's tables and indexes, "type:name" */
    private ?array $made = null;
    /** @var list<string> those noted in the transaction open, forgotten if it is rolled back */
    private array $madeNow = [];

    /**
     * @param array<string, mixed> $settings settings.php's database, checked (problem()); or with a
     *   throwaway prefix in place of the site's (an update's self-check, THROWAWAY)
     * @param int $readSeconds each read waits this long at most (READ_SECONDS; the tests give less)
     */
    public function __construct(#[\SensitiveParameter] private readonly array $settings, int $readSeconds = self::READ_SECONDS)
    {
        $problem = self::problem($settings, preg_match(self::THROWAWAY, (string) ($settings['prefix'] ?? '')) === 1);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        $this->prefix = (string) ($settings['prefix'] ?? MysqlSql::DEFAULT_PREFIX);
        // Each read bounded (the review of the layer, low 4): mysqlnd takes it as the connection is
        // made, from this setting, which is put back after.
        $read = ini_get('mysqlnd.net_read_timeout');
        if ($read !== false) {
            ini_set('mysqlnd.net_read_timeout', (string) $readSeconds);
        }
        // PHP's warnings as it connects dropped: mysqlnd's name the host (a name not looked up), and
        // they would go where errors are logged, a self-check's into an update's history (low 6).
        // What is thrown says the error's number (Db::errorShown shows no more).
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            parent::__construct(self::dsn($settings), (string) $settings['user'], (string) $settings['password'], self::options($settings));
        } finally {
            restore_error_handler();
            if ($read !== false) {
                ini_set('mysqlnd.net_read_timeout', $read);
            }
        }
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MysqlStatement::class, [$this]]);
        $this->server = (string) parent::query('SELECT VERSION()')->fetchColumn();
        [$this->mariaDb, $this->collation] = self::serverOf($this->server);
        foreach (self::session($this->collation) as $sql) {
            parent::exec($sql);
        }
        if ($this->catalogMade() !== Schema::digest()) {
            $this->makeCatalog();
        }
    }

    /**
     * settings.php's database with its password read from the file "passwordFile" names, in place of
     * "password" (mysql.md §3.1; read as smtp's is, SecretFile, mail.md §16.5): [the settings as
     * problem() and the constructor take them (passwordFile gone, password the file's), null] or
     * [null, why not] (for the log: never the value). Settings without a passwordFile (null, an empty
     * one, or none at all) come back as they are, for problem() to say what is wrong with them. Both
     * password and passwordFile: refused. A file inside $served (the site's folder): refused. Read on
     * every start, so a file changed is used at once.
     *
     * @param list<string> $served
     * @return array{0: mixed, 1: ?string}
     */
    public static function passwordFromFile(#[\SensitiveParameter] mixed $settings, array $served = []): array
    {
        if (!is_array($settings) || !array_key_exists('passwordFile', $settings)) {
            return [$settings, null];
        }
        $file = $settings['passwordFile'];
        unset($settings['passwordFile']);
        if ($file === null || $file === '') {
            return [$settings, null];
        }
        if (array_key_exists('password', $settings)) {
            return [null, 'settings.php: database.password and database.passwordFile go one or the other, never both'];
        }
        $password = SecretFile::read($file, 'settings.php: database.passwordFile', 'the password', '/run/secrets/db-password', $served, 'a password', 512);
        if (is_array($password)) {
            return [null, $password[0]];
        }
        if (!SecretFile::oneLine($password, 512)) {
            return [null, 'settings.php: database.passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'];
        }
        return [['password' => $password] + $settings, null];
    }

    /**
     * Why settings.php's database cannot be used, or null: driver "mysql", host, name, user and
     * password strings, a port, a prefix (§3.6), never one starting as an update's throwaway ones
     * (THROWAWAY_STEM; the review of the layer, low 7), TLS (ssl: ca, verify). Never says what a
     * value is (the password). $throwaway: the prefix is an update's self-check's own (MysqlDb's
     * constructor), of THROWAWAY's form.
     */
    public static function problem(#[\SensitiveParameter] mixed $settings, bool $throwaway = false): ?string
    {
        if (!is_array($settings)) {
            return 'settings.php: database must be null, or the MySQL settings as an array';
        }
        $unknown = array_diff(array_keys($settings), self::KEYS);
        if ($unknown !== []) {
            return 'settings.php: database has keys it does not know: ' . implode(', ', array_map('strval', $unknown)) . ' (it knows ' . implode(', ', self::KEYS) . ', and passwordFile in place of password)';
        }
        if (($settings['driver'] ?? null) !== 'mysql') {
            return 'settings.php: database.driver must be "mysql" (for MySQL and MariaDB)';
        }
        foreach (['host', 'name', 'user'] as $key) {
            if (!is_string($settings[$key] ?? null) || trim($settings[$key]) === '' || preg_match('/[;\x00-\x1f]/', $settings[$key]) === 1) {
                return "settings.php: database.{$key} is needed (a name, with no \";\")";
            }
        }
        if (!is_string($settings['password'] ?? null)) {
            return 'settings.php: database.password must be a string';
        }
        if (array_key_exists('port', $settings) && (!is_int($settings['port']) || $settings['port'] < 1 || $settings['port'] > 65535)) {
            return 'settings.php: database.port must be a number from 1 to 65535';
        }
        if (array_key_exists('prefix', $settings) && (!is_string($settings['prefix']) || preg_match(MysqlSql::PREFIX, $settings['prefix']) !== 1)) {
            return 'settings.php: database.prefix must be a lower-case letter, letters and digits (12 at most), then "_" (such as wge_)';
        }
        $prefix = (string) ($settings['prefix'] ?? MysqlSql::DEFAULT_PREFIX);
        if ($throwaway ? preg_match(self::THROWAWAY, $prefix) !== 1 : str_starts_with($prefix, self::THROWAWAY_STEM)) {
            return 'settings.php: database.prefix must not start with "' . self::THROWAWAY_STEM . '" (the prefixes an update\'s self-check makes its tables with, and takes away)';
        }
        if (array_key_exists('ssl', $settings)) {
            $ssl = $settings['ssl'];
            if (!is_array($ssl) || array_diff(array_keys($ssl), self::SSL_KEYS) !== [] || !is_string($ssl['ca'] ?? null) || trim($ssl['ca']) === '' || preg_match('/[\x00-\x1f]/', $ssl['ca']) === 1
                || (array_key_exists('verify', $ssl) && !is_bool($ssl['verify']))) {
                return 'settings.php: database.ssl must be ["ca" => the CA\'s file the server\'s certificate is checked against, "verify" => true or false (true by default)]';
            }
        }
        return null;
    }

    /**
     * What every connection to the server is made with, by name (options() gives them as PDO's
     * attributes; the review of the layer, low 4 and 5): connecting bounded (timeout, seconds), one
     * statement a string (multiStatements false), and TLS where settings.php's database asks for it
     * (sslCa, the CA's file; sslVerify, the server's certificate checked against it).
     *
     * @return array{timeout: int, multiStatements: false, sslCa: ?string, sslVerify: bool}
     */
    public static function connectOptions(#[\SensitiveParameter] array $settings): array
    {
        $ssl = is_array($settings['ssl'] ?? null) ? $settings['ssl'] : [];
        $ca = is_string($ssl['ca'] ?? null) ? $ssl['ca'] : null;
        return ['timeout' => self::CONNECT_SECONDS, 'multiStatements' => false, 'sslCa' => $ca, 'sslVerify' => $ca !== null && ($ssl['verify'] ?? true) === true];
    }

    /**
     * The installer's check of a database (mysql.md §4.1), as a reason and what goes with it, never a
     * message of the server's (those name the user and the host) nor the password:
     *   ok           all is well
     *   no-driver    this PHP has no pdo_mysql
     *   settings     the settings are not of the form problem() takes
     *   auth, no-database, unreachable, connect (code: the server's error number)
     *   mysql5, old  a server older than §7.1 takes (version)
     *   collation    the collation for it is not there (collation); innodb: InnoDB is not there
     *   in-use       the prefix's tables hold people or pages (§3.6: empty ones are a setting up's left over)
     *   privileges   a right the layer needs is not given (step: create, references, alter, index,
     *                write, update, delete, drop)
     *   query        a question about the server refused after connecting (code)
     * Nothing is left: the rights are seen on two tables of its own, {prefix}_probe and
     * {prefix}_probe2, made and taken away; no table of WebGenEngine's is made (the entry makes them,
     * §2.4). Connecting waits $seconds at most, and each read after it twice that. No exception
     * leaves it: a PDOException's message names the user and the host.
     *
     * @return array{ok: bool, reason: string, code?: int, version?: string, collation?: string, step?: string}
     */
    public static function installCheck(#[\SensitiveParameter] mixed $settings, int $seconds = 5): array
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            return ['ok' => false, 'reason' => 'no-driver'];
        }
        if (self::problem($settings) !== null) {
            return ['ok' => false, 'reason' => 'settings'];
        }
        $prefix = (string) ($settings['prefix'] ?? MysqlSql::DEFAULT_PREFIX);
        // ATTR_TIMEOUT bounds the connecting alone: a server that takes the connection and says
        // nothing would be waited for as long as mysqlnd reads (86400 s). While it checks, each read
        // waits twice $seconds at most; as it was after.
        $read = ini_get('mysqlnd.net_read_timeout');
        if ($read !== false) {
            ini_set('mysqlnd.net_read_timeout', (string) (2 * $seconds));
        }
        try {
            // PHP's warnings as it connects dropped, as the site's connection drops them (they name the host).
            set_error_handler(static fn (): bool => true, E_WARNING);
            try {
                $db = new PDO(self::dsn($settings), (string) $settings['user'], (string) $settings['password'], [PDO::ATTR_TIMEOUT => $seconds] + self::options($settings));
            } catch (\PDOException $e) {
                $code = self::errorNumber($e);
                $reason = match (true) {
                    in_array($code, [1044, 1045, 1698], true) => 'auth',
                    $code === 1049 => 'no-database',
                    in_array($code, [2002, 2003, 2005, 2006, 2013], true) => 'unreachable',
                    default => 'connect',
                };
                return ['ok' => false, 'reason' => $reason, 'code' => $code];
            } finally {
                restore_error_handler();
            }
            try {
                return self::installCheckOn($db, $prefix);
            } catch (\PDOException $e) {
                return ['ok' => false, 'reason' => 'query', 'code' => self::errorNumber($e)];
            }
        } finally {
            if ($read !== false) {
                ini_set('mysqlnd.net_read_timeout', $read);
            }
        }
    }

    /**
     * The server's error number of what was thrown: the driver's (a PDOException's errorInfo), else
     * the one in its words (errorNumberIn), else 0. The one way WebGenEngine takes it (the installer's
     * check, the outages noted, an update's self-check); never the words themselves, which name the
     * user and the host.
     */
    public static function errorNumber(\Throwable $e): int
    {
        if ($e instanceof \PDOException && is_array($e->errorInfo) && is_int($e->errorInfo[1] ?? null) && $e->errorInfo[1] > 0) {
            return $e->errorInfo[1];
        }
        return is_int($e->getCode()) && $e->getCode() > 0 ? $e->getCode() : self::errorNumberIn($e->getMessage());
    }

    /**
     * The server's error number in a database's words as PDO gives them: "SQLSTATE[HY000] [2002] …"
     * as a connection says it, "SQLSTATE[42000]: Syntax error or access violation: 1142 …" as a
     * statement does (the number after SQLSTATE's class, whatever its words; never SQLSTATE's five
     * characters), and "database server error 1045" as WebGenEngine's records say it (Db::errorShown);
     * 0 for none, and for a "[1024]" of any other words (the second review's low).
     */
    public static function errorNumberIn(string $words): int
    {
        if (preg_match('/SQLSTATE\[[0-9A-Z]{5}\](?: \[(\d{4,5})\]|: [^:\n]*: (\d{4,5})\b)|database server error (\d{4,5})\b/', $words, $m) !== 1) {
            return 0;
        }
        foreach ([1, 2, 3] as $group) {
            if (($m[$group] ?? '') !== '') {
                return (int) $m[$group];
            }
        }
        return 0;
    }

    /**
     * installCheck past the connection: the version, the collation, InnoDB, the prefix's tables, the rights.
     *
     * @return array{ok: bool, reason: string, version?: string, collation?: string, step?: string}
     */
    private static function installCheckOn(PDO $db, string $prefix): array
    {
        $version = (string) $db->query('SELECT VERSION()')->fetchColumn();
        try {
            $collation = self::serverOf($version)[1];
        } catch (\RuntimeException) {
            $mysql5 = stripos($version, 'mariadb') === false && preg_match('/^5\./', $version) === 1;
            return ['ok' => false, 'reason' => $mysql5 ? 'mysql5' : 'old', 'version' => $version];
        }
        $there = $db->prepare('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?');
        $there->execute([$collation]);
        if ((int) $there->fetchColumn() === 0) {
            return ['ok' => false, 'reason' => 'collation', 'version' => $version, 'collation' => $collation];
        }
        $innodb = strtoupper((string) $db->query("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'")->fetchColumn());
        if (!in_array($innodb, ['YES', 'DEFAULT'], true)) {
            return ['ok' => false, 'reason' => 'innodb', 'version' => $version];
        }
        // The prefix's tables: in use where they hold people or pages (§3.6). "_" in a LIKE is any character.
        $ours = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'");
        $ours->execute([str_replace('_', '!_', $prefix) . '%']);
        $tables = array_map('strval', $ours->fetchAll(PDO::FETCH_COLUMN));
        foreach (['users', 'pages'] as $table) {
            if (in_array($prefix . $table, $tables, true) && (int) $db->query('SELECT COUNT(*) FROM `' . $prefix . $table . '`')->fetchColumn() > 0) {
                return ['ok' => false, 'reason' => 'in-use', 'version' => $version];
            }
        }
        // The rights the layer uses, on two tables of its own (one left by a check stopped is taken first).
        $one = '`' . $prefix . '_probe`';
        $two = '`' . $prefix . '_probe2`';
        $table = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$collation}";
        $steps = [
            ['drop', "DROP TABLE IF EXISTS {$two}, {$one}"],
            ['create', "CREATE TABLE {$one} (id BIGINT NOT NULL PRIMARY KEY, note VARCHAR(255)) {$table}"],
            ['references', "CREATE TABLE {$two} (id BIGINT NOT NULL PRIMARY KEY, up BIGINT, FOREIGN KEY (up) REFERENCES {$one} (id) ON DELETE CASCADE) {$table}"],
            ['alter', "ALTER TABLE {$one} ADD COLUMN more LONGTEXT"],
            ['index', "CREATE INDEX probe_note ON {$one} (note)"],
            ['write', "INSERT INTO {$one} (id, note) VALUES (1, 'x')"],
            ['update', "UPDATE {$one} SET note = 'y' WHERE id = 1"],
            ['delete', "DELETE FROM {$one}"],
            ['drop', "DROP TABLE {$two}, {$one}"],
        ];
        foreach ($steps as [$step, $sql]) {
            try {
                $db->exec($sql);
            } catch (\PDOException) {
                try {
                    $db->exec("DROP TABLE IF EXISTS {$two}, {$one}");
                } catch (\PDOException) {
                    // Not even that right: said below.
                }
                return ['ok' => false, 'reason' => 'privileges', 'step' => $step, 'version' => $version];
            }
        }
        return ['ok' => true, 'reason' => 'ok', 'version' => $version, 'collation' => $collation];
    }

    /**
     * Whether the server is MariaDB, and the collation for it: MySQL 8.0.17 or later
     * (utf8mb4_0900_bin is from 8.0.17), MariaDB 10.5 or later (mysql.md §7.1).
     *
     * @return array{0: bool, 1: string}
     */
    public static function serverOf(string $version): array
    {
        $mariaDb = stripos($version, 'mariadb') !== false;
        preg_match('/(\d+)\.(\d+)\.(\d+)/', $version, $m);
        $number = isset($m[3]) ? sprintf('%d.%d.%d', $m[1], $m[2], $m[3]) : '0.0.0';
        if ($mariaDb ? version_compare($number, '10.5.0', '<') : version_compare($number, '8.0.17', '<')) {
            throw new \RuntimeException('WebGenEngine needs MySQL 8.0.17 or later, or MariaDB 10.5 or later; this server is ' . ($mariaDb ? 'MariaDB ' : 'MySQL ') . $number);
        }
        return [$mariaDb, $mariaDb ? MysqlSql::COLLATION_MARIADB : MysqlSql::COLLATION_MYSQL];
    }

    /** What each connection is set to (§3.2). @return list<string> */
    public static function session(string $collation): array
    {
        return [
            "SET NAMES utf8mb4 COLLATE {$collation}",
            "SET SESSION sql_mode = '" . MysqlSql::SQL_MODE . "'",
            "SET time_zone = '+00:00'",
            'SET SESSION innodb_lock_wait_timeout = 5',
            'SET SESSION lock_wait_timeout = 10',
        ];
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function collation(): string
    {
        return $this->collation;
    }

    /** The server's version, as it says it (SELECT VERSION()). */
    public function server(): string
    {
        return $this->server;
    }

    /**
     * The prefix of an updater's self-check (Updates, updates.md §5; mysql.md §4.2): "wgck", eight hex
     * digits, "_". The self-check fills tables of one from a backup's rows, on the site's server, and
     * the updater takes them away after. Of the form PREFIX takes, and never the site's own (both
     * the updater and the version checked refuse that one).
     */
    public const THROWAWAY = '/^' . self::THROWAWAY_STEM . '[0-9a-f]{8}_$/D';
    /** How every throwaway prefix starts; a site's prefix never does (problem()). */
    public const THROWAWAY_STEM = 'wgck';

    /** A new throwaway prefix; random, so that nothing need know it but the updater that notes it. */
    public static function throwawayPrefix(): string
    {
        return 'wgck' . bin2hex(random_bytes(4)) . '_';
    }

    /**
     * Every table of a throwaway prefix taken away, on the server of $settings (settings.php's
     * database), through a connection of its own: the layer neither drops nor names another prefix's
     * tables. Only a prefix of THROWAWAY's form and not the site's own (false, nothing done); only
     * the tables whose names start with it. True when none is left; false when the server could not
     * be asked, or a table was held too long (never an exception, never its words; the caller keeps
     * the prefix noted, to try again). It runs inside the updates' lock, in cron: every wait is
     * bounded (connecting 5 s, each read 10 s, a table's lock 10 s).
     */
    public static function dropThrowaway(#[\SensitiveParameter] array $settings, string $prefix): bool
    {
        if (preg_match(self::THROWAWAY, $prefix) !== 1 || $prefix === (string) ($settings['prefix'] ?? MysqlSql::DEFAULT_PREFIX) || self::problem($settings) !== null) {
            return false;
        }
        $read = ini_get('mysqlnd.net_read_timeout');
        if ($read !== false) {
            ini_set('mysqlnd.net_read_timeout', '10');
        }
        try {
            // PHP's warnings as it connects dropped, as the site's connection drops them (they name the host).
            set_error_handler(static fn (): bool => true, E_WARNING);
            try {
                $db = new PDO(self::dsn($settings), (string) $settings['user'], (string) $settings['password'], self::options($settings));
            } finally {
                restore_error_handler();
            }
            // A table still held by the check's own connection (a run stopped on its way): not waited for a year.
            $db->exec('SET SESSION lock_wait_timeout = 10');
            $db->exec('SET SESSION innodb_lock_wait_timeout = 10');
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
            $ours = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!'");
            $ours->execute([str_replace('_', '!_', $prefix) . '%']);
            foreach (array_map('strval', $ours->fetchAll(PDO::FETCH_COLUMN)) as $table) {
                if (str_starts_with($table, $prefix)) {
                    $db->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
                }
            }
            $ours->execute([str_replace('_', '!_', $prefix) . '%']);
            return $ours->fetchAll(PDO::FETCH_COLUMN) === [];
        } catch (\Throwable) {
            return false;
        } finally {
            if ($read !== false) {
                ini_set('mysqlnd.net_read_timeout', $read);
            }
        }
    }

    public function exec(string $statement): int|false
    {
        [$sql, $kind] = MysqlSql::statement($statement, $this->prefix);
        switch ($kind) {
            case 'begin':
                $this->beginTransaction();
                return 0;
            case 'commit':
                $this->commit();
                return 0;
            case 'rollback':
                $this->rollBack();
                return 0;
            case 'pragma':
                [, $set] = MysqlSql::pragma($statement, $this->prefix);
                return parent::exec($set);
            case 'table':
            case 'index':
            case 'column':
                $this->make($kind, $statement);
                return 0;
            case 'write':
            case 'ignore':
                return $this->writing(fn () => parent::exec($sql), $kind === 'ignore') ?? 0;
            default:
                return parent::exec($sql);
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        [$sql, $kind] = MysqlSql::statement($query, $this->prefix);
        if ($kind === 'pragma') {
            [$form, $sql] = MysqlSql::pragma($query, $this->prefix);
            if ($form === 'exec') {
                parent::exec($sql);
                $sql = 'SELECT 1 FROM DUAL WHERE FALSE';
            }
            $sql = $this->tableInfo($query) ?? $sql;
        } elseif (!in_array($kind, ['read', 'write', 'ignore'], true)) {
            throw new \InvalidArgumentException('PDO::query is for reading and writing rows; ' . $kind . ' goes through exec()');
        }
        $run = fn () => $fetchMode === null ? parent::query($sql) : parent::query($sql, $fetchMode, ...$fetchModeArgs);
        if (!in_array($kind, ['write', 'ignore'], true)) {
            return $run();
        }
        // A duplicate key of an INSERT OR IGNORE: a statement of no rows, as SQLite's.
        return $this->writing($run, $kind === 'ignore') ?? parent::query('SELECT 1 FROM DUAL WHERE FALSE');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        [$sql, $kind] = MysqlSql::statement($query, $this->prefix);
        if ($kind === 'pragma') {
            [$form, $sql] = MysqlSql::pragma($query, $this->prefix);
            if ($form !== 'query') {
                throw new \InvalidArgumentException('a PRAGMA that sets something goes through exec()');
            }
            $sql = $this->tableInfo($query) ?? $sql;
            $kind = 'read';
        } elseif (!in_array($kind, ['read', 'write', 'ignore'], true)) {
            throw new \InvalidArgumentException('PDO::prepare is for reading and writing rows; ' . $kind . ' goes through exec()');
        }
        $statement = parent::prepare($sql, $options);
        if ($statement instanceof MysqlStatement) {
            $statement->kind = $kind;
        }
        return $statement;
    }

    /**
     * A write transaction: the lock first, before anything is read (§2.5). A second one is refused,
     * in SQLite's words: the code takes them to mean that it runs inside its caller's transaction
     * (Api::inOneWrite, Taxonomy::locked), and the open one goes on.
     */
    public function beginTransaction(): bool
    {
        if (parent::inTransaction()) {
            throw new \PDOException('cannot start a transaction within a transaction (as SQLite says; MySQL would commit the one open, docs/design/mysql.md §2.5)');
        }
        parent::beginTransaction();
        try {
            $this->lock();
        } catch (\Throwable $e) {
            parent::rollBack();
            throw $e;
        }
        $this->madeNow = [];
        return true;
    }

    public function commit(): bool
    {
        $done = parent::commit();
        $this->madeNow = [];
        return $done;
    }

    public function rollBack(): bool
    {
        $done = parent::rollBack();
        foreach ($this->madeNow as $key) {
            unset($this->made[$key]);
        }
        $this->madeNow = [];
        return $done;
    }

    /**
     * Runs a write: in the caller's transaction as it is (the lock is held), else in a transaction of
     * its own that takes the lock first, as SQLite makes a write wait for another's. For an INSERT OR
     * IGNORE ($ignore), a duplicate key is nothing inserted: null, as no row; InnoDB takes back that
     * statement alone, and the transaction goes on. Any other error is an error (a value too long, a
     * NULL, a reference that fails: MySQL's INSERT IGNORE would let them by, §2.3).
     */
    public function writing(\Closure $run, bool $ignore): mixed
    {
        $own = !parent::inTransaction();
        if ($own) {
            parent::beginTransaction();
        }
        try {
            if ($own) {
                $this->lock();
            }
            try {
                $result = $run();
            } catch (\PDOException $e) {
                if (!$ignore || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                $result = null;
            }
            if ($own) {
                parent::commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && parent::inTransaction()) {
                parent::rollBack();
            }
            throw $e;
        }
    }

    private function lock(): void
    {
        parent::query('SELECT "id" FROM "' . $this->prefix . '_lock" WHERE "id" = 1 FOR UPDATE')->fetchAll();
    }

    /** The version of the catalog made on this database (Schema::digest()), or null before any. */
    private function catalogMade(): ?string
    {
        try {
            $made = parent::query('SELECT "catalog" FROM "' . $this->prefix . '_lock" WHERE "id" = 1')->fetchColumn();
        } catch (\PDOException) {
            return null; // The ledger and the lock are not there yet.
        }
        return is_string($made) ? $made : null;
    }

    /**
     * The catalog made (§2.4): the ledger and the lock, then what of the catalog the server has not,
     * then its version noted, last. One request at a time (GET_LOCK; its names are the server's, not
     * the database's, so the database's name and the prefix are in it); another waits, then finds it
     * made. Every step makes only what is not there, by information_schema: one stopped halfway (a
     * table in use past CATALOG_WAIT, as one another request is writing) goes on at the next opening.
     */
    private function makeCatalog(): void
    {
        $name = 'wge_catalog_' . substr(hash('sha256', $this->settings['name'] . "\0" . $this->prefix), 0, 32);
        $lock = parent::prepare('SELECT GET_LOCK(?, ' . self::CATALOG_WAIT . ')');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new \RuntimeException('the tables are being made by another request (waited ' . self::CATALOG_WAIT . ' s): open the page again in a moment');
        }
        $wait = (int) parent::query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
        try {
            parent::exec('SET SESSION lock_wait_timeout = ' . self::CATALOG_WAIT);
            parent::exec('CREATE TABLE IF NOT EXISTS "' . $this->prefix . '_master" ("type" VARCHAR(16) NOT NULL, "name" VARCHAR(255) NOT NULL, "tbl_name" VARCHAR(255) NOT NULL, "sql" LONGTEXT NOT NULL, PRIMARY KEY ("type", "name")) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=' . $this->collation);
            parent::exec('CREATE TABLE IF NOT EXISTS "' . $this->prefix . '_lock" ("id" TINYINT NOT NULL PRIMARY KEY, "catalog" VARCHAR(64) NOT NULL DEFAULT \'\') ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
            parent::exec('INSERT IGNORE INTO "' . $this->prefix . '_lock" ("id") VALUES (1)');
            if ($this->catalogMade() === Schema::digest()) {
                return; // Made by another request while this one waited.
            }
            $this->ddl(MysqlSql::catalog(Schema::TABLES, $this->prefix, $this->collation, $this->serverHas()), 'the catalog (Schema.php)');
            parent::prepare('UPDATE "' . $this->prefix . '_lock" SET "catalog" = ? WHERE "id" = 1')->execute([Schema::digest()]);
        } finally {
            parent::exec('SET SESSION lock_wait_timeout = ' . $wait);
            $release = parent::prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
            $release->fetchAll();
        }
    }

    /**
     * What the server has of this prefix's tables, as MysqlSql::catalog takes it. Only this prefix's
     * are read (a database may be shared with other sites and programs, §3.6).
     *
     * @return array{tables: array<string, true>, columns: array<string, array<string, array{type: string, null: bool}>>, indexes: array<string, array<string, true>>}
     */
    private function serverHas(): array
    {
        $has = ['tables' => [], 'columns' => [], 'indexes' => []];
        $ours = fn (mixed $table): bool => str_starts_with((string) $table, $this->prefix);
        $read = function (string $sql): array {
            $q = parent::prepare($sql . ' WHERE "TABLE_SCHEMA" = DATABASE() AND "TABLE_NAME" LIKE ? ESCAPE \'!\'');
            $q->execute([str_replace('_', '!_', $this->prefix) . '%']);
            return $q->fetchAll(PDO::FETCH_NUM);
        };
        foreach ($read('SELECT "TABLE_NAME" FROM information_schema."TABLES"') as [$table]) {
            if ($ours($table)) {
                $has['tables'][(string) $table] = true;
            }
        }
        foreach ($read('SELECT "TABLE_NAME", "COLUMN_NAME", "DATA_TYPE", "IS_NULLABLE" FROM information_schema."COLUMNS"') as [$table, $column, $type, $null]) {
            if ($ours($table)) {
                $has['columns'][(string) $table][(string) $column] = ['type' => strtolower((string) $type), 'null' => $null === 'YES'];
            }
        }
        foreach ($read('SELECT "TABLE_NAME", "INDEX_NAME" FROM information_schema."STATISTICS"') as [$table, $index]) {
            if ($ours($table)) {
                $has['indexes'][(string) $table][(string) $index] = true;
            }
        }
        return $has;
    }

    /**
     * A table, an index or a column the code makes. One of the catalog (Schema::has) is on the server
     * already: a table or an index is only noted in the ledger, in the code's transaction or in one of
     * its own, and a column is there. Another (the tests') is made where it is not there, outside a
     * transaction only (ddl()), and noted the same way.
     */
    private function make(string $kind, string $sql): void
    {
        $known = Schema::has($sql);
        if ($kind === 'column') {
            if (!$known) {
                [$table, $column, $alter] = MysqlSql::addColumn($sql, $this->prefix, $this->collation);
                if (!isset($this->columnsOf($table)[$column])) {
                    $this->ddl([$alter], $sql);
                }
            }
            return;
        }
        if ($kind === 'table') {
            [$name, $create] = MysqlSql::createTable($sql, $this->prefix, $this->collation);
            [$type, $table] = ['table', $name];
        } else {
            $index = MysqlSql::createIndex($sql);
            [$type, $name, $table] = ['index', $index['name'], $index['table']];
        }
        // Noted already: nothing is written (the code makes its tables on every request).
        if (isset($this->made()["{$type}:{$name}"])) {
            return;
        }
        if (!$known) {
            if ($kind === 'table') {
                $this->ddl($this->columnsOf($table) === [] ? [$create] : [], $sql);
            } elseif (!$this->indexThere($table, $name)) {
                $this->ddl(MysqlSql::indexStatements($index, $this->prefix, $this->columnsOf($table)), $sql);
            }
        }
        $this->writing(function () use ($type, $name, $table, $sql): void {
            parent::prepare('INSERT IGNORE INTO "' . $this->prefix . '_master" ("type", "name", "tbl_name", "sql") VALUES (?, ?, ?, ?)')->execute([$type, $name, $table, trim($sql)]);
        }, false);
        $this->made["{$type}:{$name}"] = true;
        if (parent::inTransaction()) {
            $this->madeNow[] = "{$type}:{$name}";
        }
    }

    /**
     * DDL, outside a transaction only (MySQL would commit it; a table made inside one cannot be read
     * in it, 1412), with foreign keys not checked (SQLite's REFERENCES name tables yet to be made).
     *
     * @param list<string> $statements
     */
    private function ddl(array $statements, string $what): void
    {
        if ($statements === []) {
            return;
        }
        if (parent::inTransaction()) {
            throw new \LogicException('MySQL makes no table, index or column inside a transaction (it would commit it, docs/design/mysql.md §2.4): ' . MysqlSql::shown($what) . ' — a table of WebGenEngine is made beforehand from packages/server/Schema.php: put its statements in Schema::TABLES, as its class writes them');
        }
        $checks = (int) parent::query('SELECT @@FOREIGN_KEY_CHECKS')->fetchColumn();
        parent::exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($statements as $sql) {
                parent::exec($sql);
            }
        } finally {
            parent::exec('SET FOREIGN_KEY_CHECKS = ' . $checks);
        }
    }

    /** @return array<string, true> */
    private function made(): array
    {
        if ($this->made === null) {
            $this->made = [];
            foreach (parent::query('SELECT "type", "name" FROM "' . $this->prefix . '_master"')->fetchAll(PDO::FETCH_NUM) as [$type, $name]) {
                $this->made["{$type}:{$name}"] = true;
            }
        }
        return $this->made;
    }

    /**
     * PRAGMA table_info of a table of the catalog, answered from it (§2.4): its columns as SQLite
     * gives them once the code has made the table (noted in the ledger), none before, as on SQLite;
     * MySQL's own columns (a rowid, a hash's) are not among them. Null for another table:
     * information_schema answers (MysqlSql::pragma).
     */
    private function tableInfo(string $query): ?string
    {
        if (preg_match('/^\s*PRAGMA\s+table_info\s*\(\s*"?([a-z_][a-z0-9_]*)"?\s*\)\s*;?\s*$/iD', $query, $m) !== 1 || !isset(Schema::TABLES[$m[1]])) {
            return null;
        }
        $table = $m[1];
        if (!isset($this->made()["table:{$table}"])) {
            // Noted by another connection since this one read the ledger?
            $noted = parent::prepare('SELECT 1 FROM "' . $this->prefix . '_master" WHERE "type" = \'table\' AND "name" = ?');
            $noted->execute([$table]);
            if ($noted->fetchColumn() === false) {
                return 'SELECT 0 AS "cid", \'\' AS "name", \'\' AS "type", 0 AS "notnull", NULL AS "dflt_value", 0 AS "pk" FROM DUAL WHERE FALSE';
            }
            $this->made["table:{$table}"] = true;
        }
        return implode(' UNION ALL ', array_map(fn (array $c): string => 'SELECT ' . $c['cid'] . ' AS "cid", ' . $this->quote($c['name']) . ' AS "name", '
            . $this->quote($c['type']) . ' AS "type", ' . $c['notnull'] . ' AS "notnull", ' . ($c['dflt_value'] === null ? 'NULL' : $this->quote($c['dflt_value'])) . ' AS "dflt_value", ' . $c['pk'] . ' AS "pk"', MysqlSql::sqliteColumns(Schema::TABLES[$table])));
    }

    /** @return array<string, array{type: string, null: bool}> the table's columns on the server, by name */
    private function columnsOf(string $table): array
    {
        $q = parent::prepare('SELECT "COLUMN_NAME", "DATA_TYPE", "IS_NULLABLE" FROM information_schema."COLUMNS" WHERE "TABLE_SCHEMA" = DATABASE() AND "TABLE_NAME" = ?');
        $q->execute([$this->prefix . $table]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$name, $type, $null]) {
            $out[(string) $name] = ['type' => strtolower((string) $type), 'null' => $null === 'YES'];
        }
        return $out;
    }

    private function indexThere(string $table, string $name): bool
    {
        $q = parent::prepare('SELECT 1 FROM information_schema."STATISTICS" WHERE "TABLE_SCHEMA" = DATABASE() AND "TABLE_NAME" = ? AND "INDEX_NAME" = ? LIMIT 1');
        $q->execute([$this->prefix . $table, $name]);
        return $q->fetchColumn() !== false;
    }

    private static function dsn(#[\SensitiveParameter] array $settings): string
    {
        return 'mysql:host=' . $settings['host'] . ';port=' . (int) ($settings['port'] ?? 3306) . ';dbname=' . $settings['name'] . ';charset=utf8mb4';
    }

    /**
     * Every connection's attributes: connectOptions() as PDO's (Pdo\Mysql's constants from PHP 8.4,
     * PDO's before them), errors thrown, statements prepared by the server, and the rows an UPDATE
     * matched, as SQLite counts them, not those it changed (§3.2).
     *
     * @return array<int, mixed>
     */
    private static function options(#[\SensitiveParameter] array $settings): array
    {
        $mysql = static fn (string $name): ?int => defined('Pdo\Mysql::' . $name) ? constant('Pdo\Mysql::' . $name) : (defined('PDO::MYSQL_' . $name) ? constant('PDO::MYSQL_' . $name) : null);
        $foundRows = $mysql('ATTR_FOUND_ROWS');
        $multi = $mysql('ATTR_MULTI_STATEMENTS');
        if ($foundRows === null || $multi === null) {
            throw new \RuntimeException('PHP has no pdo_mysql: MySQL cannot be used');
        }
        $named = self::connectOptions($settings);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, $foundRows => true, PDO::ATTR_TIMEOUT => $named['timeout'], $multi => $named['multiStatements']];
        if ($named['sslCa'] !== null) {
            $ca = $mysql('ATTR_SSL_CA');
            $verify = $mysql('ATTR_SSL_VERIFY_SERVER_CERT');
            if ($ca === null || $verify === null) {
                throw new \RuntimeException('PHP\'s pdo_mysql has no TLS: settings.php\'s database.ssl cannot be used');
            }
            $options[$ca] = $named['sslCa'];
            $options[$verify] = $named['sslVerify'];
        }
        return $options;
    }
}

/** A statement of MysqlDb: a write outside a transaction takes the lock first (MysqlDb::writing). */
final class MysqlStatement extends PDOStatement
{
    /** read, write or ignore (MysqlSql::statement); null for MysqlDb's own statements */
    public ?string $kind = null;
    /** Whether the last execution was an INSERT OR IGNORE of a key there already: no row. */
    private bool $ignored = false;

    protected function __construct(private readonly MysqlDb $db)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->ignored = false;
        if ($this->kind === 'write' || $this->kind === 'ignore') {
            $done = $this->db->writing(fn () => parent::execute($params), $this->kind === 'ignore');
            $this->ignored = $done === null;
            return $done ?? true;
        }
        return parent::execute($params);
    }

    public function rowCount(): int
    {
        return $this->ignored ? 0 : parent::rowCount();
    }
}

/**
 * The times MySQL or MariaDB could not be reached (mysql.md §3.7), noted in the data folder: the
 * database cannot keep it, being what was not reached. The entry notes one as it answers 503 (or
 * cron, as it ends with an error); the security status screen tells of them the next time it opens
 * (Security, the item "database"). Only when, how many times and the server's error number: never
 * its message, which names the user and the host.
 */
final class MysqlOutage
{
    public const FILE = 'database-unreachable.json';
    /** How long after the last one the screen still tells of them. */
    public const SHOWN_MS = 7 * 86_400_000;
    /** How far after now the last may be and still be taken (the web's and cron's clocks a little apart). */
    public const AHEAD_MS = 300_000;

    /**
     * Notes one (never throws: the answer that says so comes first); its error number. The note is
     * the data folder's own file: one that is a link, or becomes one while it is opened, is neither
     * written nor read through (it could be another's file, or one the note would overwrite).
     */
    public static function note(string $dataDir, \Throwable $e, int $nowMs): int
    {
        $code = self::code($e);
        try {
            $file = $dataDir . '/' . self::FILE;
            if (is_link($file)) {
                return $code;
            }
            $handle = @fopen($file, 'c+');
            if ($handle === false) {
                return $code;
            }
            // What was opened is what is there, and not through a link put in place meanwhile.
            $opened = fstat($handle);
            $there = @lstat($file);
            if ($opened === false || $there === false || is_link($file) || $opened['ino'] !== $there['ino'] || $opened['dev'] !== $there['dev']) {
                fclose($handle);
                return $code;
            }
            if (flock($handle, LOCK_EX)) {
                $was = json_decode((string) stream_get_contents($handle), true);
                // Counted again from one once the last is no longer told of (a week).
                // (and from one where what is there cannot be, as read() would not take it).
                $was = is_array($was) && is_int($was['count'] ?? null) && is_int($was['first'] ?? null) && is_int($was['last'] ?? null) && $nowMs - $was['last'] < self::SHOWN_MS
                    && $was['count'] >= 1 && $was['first'] <= $was['last'] && $was['last'] <= $nowMs + self::AHEAD_MS ? $was : null;
                $now = ['first' => $was['first'] ?? $nowMs, 'last' => $nowMs, 'count' => ($was['count'] ?? 0) + 1, 'code' => $code];
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($now, JSON_THROW_ON_ERROR) . "\n");
                fflush($handle);
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        } catch (\Throwable) {
            // Nothing more to do: the answer says it.
        }
        return $code;
    }

    /**
     * What is noted, null for none, or for a note that cannot be: a link (never read through), or
     * values that cannot be (a count below one, the first after the last, the last more than
     * AHEAD_MS after $nowMs, a number below none). $nowMs: now by the caller's clock (the screen's).
     *
     * @return array{first: int, last: int, count: int, code: int}|null
     */
    public static function read(string $dataDir, ?int $nowMs = null): ?array
    {
        $file = $dataDir . '/' . self::FILE;
        $was = !is_link($file) && is_file($file) && is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($was) || !is_int($was['first'] ?? null) || !is_int($was['last'] ?? null) || !is_int($was['count'] ?? null) || !is_int($was['code'] ?? null)) {
            return null;
        }
        $nowMs ??= (int) floor(microtime(true) * 1000);
        if ($was['count'] < 1 || $was['first'] > $was['last'] || $was['last'] > $nowMs + self::AHEAD_MS || $was['code'] < 0) {
            return null;
        }
        return ['first' => $was['first'], 'last' => $was['last'], 'count' => $was['count'], 'code' => $was['code']];
    }

    /** The server's error number of what was thrown (MysqlDb::errorNumber, the one way it is taken). */
    public static function code(\Throwable $e): int
    {
        return MysqlDb::errorNumber($e);
    }
}
