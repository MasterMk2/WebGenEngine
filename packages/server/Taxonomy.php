<?php
// A blog's categories and tags (docs/design/taxonomy.md): two tables, made when the first one is
// made, so a site that uses none keeps the database it had. Names are checked here, and the slugs
// (each one's folder on the site) made here from the names: never typed on the screen (R2), never
// changed by a new name, so a published address stays. import() makes many at once for a
// WordPress import, found again by their slugs when it runs again (§7). Api decides what may be
// changed when, and writes the site; this keeps the rows.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Taxonomy
{
    public const KINDS = ['category', 'tag'];
    /** Each kind's folder in the blog (category/<slug>/): no post may have it as its id (§2.6). */
    public const FOLDERS = ['category' => 'category', 'tag' => 'tag'];
    public const MAX_NAME = 80;
    public const MAX_DESCRIPTION = 300;
    public const MAX_SLUG = 64;
    /** Of each kind at most: every page of one is written again each time a post is published (§2.3). */
    public const MAX_TERMS = 2000;
    /** On one post at most, of each kind. */
    public const MAX_ON_POST = ['category' => 20, 'tag' => 50];
    private const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    public function __construct(private readonly PDO $db)
    {
    }

    /** Whether the tables are there: none before the first category or tag is made. */
    public function exists(): bool
    {
        $q = $this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('terms', 'post_terms')");
        return (int) $q->fetchColumn() === 2;
    }

    // No foreign keys: a switch of editions deletes a post's rows table by table, and would stop on
    // one here (taxonomy.md §2.2).
    private function ensure(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS terms (
            id INTEGER PRIMARY KEY,
            kind TEXT NOT NULL,
            name TEXT NOT NULL,
            slug TEXT NOT NULL,
            parent INTEGER,
            description TEXT NOT NULL DEFAULT \'\',
            UNIQUE (kind, slug)
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS post_terms (
            page TEXT NOT NULL,
            term INTEGER NOT NULL,
            PRIMARY KEY (page, term)
        )');
    }

    // ------------------------------------------------------------ names and slugs

    /** A name of one line, 1–80 characters, its spaces at either end taken off; null when it is not one. */
    public static function cleanName(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            return null;
        }
        $name = self::trim($name);
        return $name === '' || mb_strlen($name) > self::MAX_NAME ? null : $name;
    }

    /** A description of one line, up to 300 characters ("" is none); null when it is not one. */
    public static function cleanDescription(mixed $text): ?string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) {
            return null;
        }
        $text = self::trim($text);
        return mb_strlen($text) > self::MAX_DESCRIPTION ? null : $text;
    }

    private static function trim(string $s): string
    {
        return (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/uD', '', $s);
    }

    /**
     * The slug for a name, or for the slug a WordPress import gives ($wanted; "%e3%81…" read back
     * first): in ASCII alone, its letters and digits in lower case joined by hyphens (full-width
     * ones made half-width); with any other character, the first 8 hex digits of its SHA-256, so the
     * same name always gives the same slug (taxonomy.md §2.4). Not yet made free of others' (unique()).
     */
    public static function slugFor(string $wanted, string $name): string
    {
        $source = trim($wanted) !== '' ? rawurldecode(trim($wanted)) : self::trim($name);
        $hash = substr(hash('sha256', $source), 0, 8);
        if (!mb_check_encoding($source, 'UTF-8')) {
            return $hash;
        }
        $half = mb_convert_kana($source, 'as', 'UTF-8');
        if (preg_match('/[^\x20-\x7e]/', $half) === 1) {
            return $hash;
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($half)), '-');
        $slug = rtrim(substr($slug, 0, self::MAX_SLUG), '-');
        return $slug !== '' ? $slug : $hash;
    }

    public static function validSlug(mixed $slug): bool
    {
        return is_string($slug) && strlen($slug) <= self::MAX_SLUG && preg_match(self::SLUG, $slug) === 1;
    }

    // $slug, or $slug-2, -3, … when another of the kind has it.
    private function unique(string $kind, string $slug): string
    {
        $q = $this->db->prepare('SELECT 1 FROM terms WHERE kind = ? AND slug = ?');
        for ($n = 1; ; $n++) {
            $suffix = $n === 1 ? '' : '-' . $n;
            $try = rtrim(substr($slug, 0, self::MAX_SLUG - strlen($suffix)), '-') . $suffix;
            $q->execute([$kind, $try]);
            if ($q->fetchColumn() === false) {
                return $try;
            }
        }
    }

    // ------------------------------------------------------------ reading

    /**
     * One kind's, in the order the screens and the site list them: categories as a tree (a parent,
     * then its children; by name among the same parent's, one whose parent is gone at the top), tags
     * by name. Each with its depth in the tree (0 for tags).
     *
     * @return list<array{id: int, kind: string, name: string, slug: string, parent: int|null, description: string, depth: int}>
     */
    public function all(string $kind): array
    {
        if (!$this->exists()) {
            return [];
        }
        $q = $this->db->prepare('SELECT id, kind, name, slug, parent, description FROM terms WHERE kind = ?');
        $q->execute([$kind]);
        $rows = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'name' => (string) $r['name'],
            'slug' => (string) $r['slug'],
            'parent' => $r['parent'] === null ? null : (int) $r['parent'],
            'description' => (string) $r['description'],
        ], $q->fetchAll(PDO::FETCH_ASSOC));
        $byName = static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']];
        usort($rows, $byName);
        if ($kind === 'tag') {
            return array_map(static fn (array $r): array => $r + ['depth' => 0], $rows);
        }
        $ids = array_flip(array_column($rows, 'id'));
        $children = [];
        foreach ($rows as $r) {
            $children[$r['parent'] !== null && isset($ids[$r['parent']]) && $r['parent'] !== $r['id'] ? $r['parent'] : 0][] = $r;
        }
        $out = [];
        $seen = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$out, &$seen, $children): void {
            foreach ($children[$parent] ?? [] as $r) {
                if (isset($seen[$r['id']])) {
                    continue;
                }
                $seen[$r['id']] = true;
                $out[] = $r + ['depth' => $depth];
                $walk($r['id'], $depth + 1);
            }
        };
        $walk(0, 0);
        // A loop of parents (never made here, but a database may be edited by hand): at the top.
        foreach ($rows as $r) {
            if (!isset($seen[$r['id']])) {
                $seen[$r['id']] = true;
                $out[] = $r + ['depth' => 0];
                $walk($r['id'], 1);
            }
        }
        return $out;
    }

    /** @return array{id: int, kind: string, name: string, slug: string, parent: int|null, description: string}|null */
    public function get(int $id): ?array
    {
        if (!$this->exists()) {
            return null;
        }
        $q = $this->db->prepare('SELECT id, kind, name, slug, parent, description FROM terms WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug'], 'parent' => $r['parent'] === null ? null : (int) $r['parent'], 'description' => (string) $r['description']];
    }

    /**
     * The category $id and every category under it.
     *
     * @return list<int>
     */
    public function withDescendants(int $id): array
    {
        $out = [$id];
        $parents = [];
        foreach ($this->all('category') as $c) {
            $parents[$c['id']] = $c['parent'];
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($parents as $child => $parent) {
                if ($parent !== null && in_array($parent, $out, true) && !in_array($child, $out, true)) {
                    $out[] = $child;
                    $changed = true;
                }
            }
        }
        return $out;
    }

    /**
     * Which categories and tags each post has, by the post's id: the ids in the order all() lists
     * them. Posts with none are not in it.
     *
     * @return array<string, array{categories: list<int>, tags: list<int>}>
     */
    public function assignments(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $order = [];
        foreach (self::KINDS as $kind) {
            foreach ($this->all($kind) as $i => $t) {
                $order[$t['id']] = [$kind, $i];
            }
        }
        $out = [];
        foreach ($this->db->query('SELECT page, term FROM post_terms')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $term = (int) $r['term'];
            if (isset($order[$term])) {
                $out[(string) $r['page']][$order[$term][0]][$order[$term][1]] = $term;
            }
        }
        foreach ($out as $page => $kinds) {
            $sorted = ['categories' => [], 'tags' => []];
            foreach (['category' => 'categories', 'tag' => 'tags'] as $kind => $key) {
                $ids = $kinds[$kind] ?? [];
                ksort($ids);
                $sorted[$key] = array_values($ids);
            }
            $out[$page] = $sorted;
        }
        return $out;
    }

    /** @return array{categories: list<int>, tags: list<int>} */
    public function termsOf(string $pageId): array
    {
        return $this->assignments()[$pageId] ?? ['categories' => [], 'tags' => []];
    }

    // ------------------------------------------------------------ changing

    /**
     * Makes a category or tag. "ok" with the term, or "reason": bad-request (not the shape),
     * invalid-name, invalid-description, invalid-parent, name-taken (with the "id" of the one that
     * has it), too-many. $slug is a WordPress import's (§7); the screen gives none.
     *
     * @return array{ok: bool, reason?: string, term?: array<string, mixed>, id?: int}
     */
    public function create(mixed $kind, mixed $name, mixed $parent = null, mixed $description = '', string $slug = ''): array
    {
        if (!in_array($kind, self::KINDS, true) || !is_string($name) || ($description !== null && !is_string($description)) || ($parent !== null && !is_int($parent))) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        $name = self::cleanName($name);
        if ($name === null) {
            return ['ok' => false, 'reason' => 'invalid-name'];
        }
        $description = self::cleanDescription($description ?? '');
        if ($description === null) {
            return ['ok' => false, 'reason' => 'invalid-description'];
        }
        return $this->locked(function () use ($kind, $name, $parent, $description, $slug): array {
            $this->ensure();
            if ($parent !== null && ($kind !== 'category' || ($this->get($parent)['kind'] ?? null) !== 'category')) {
                return ['ok' => false, 'reason' => 'invalid-parent'];
            }
            $q = $this->db->prepare('SELECT COUNT(*) FROM terms WHERE kind = ?');
            $q->execute([$kind]);
            if ((int) $q->fetchColumn() >= self::MAX_TERMS) {
                return ['ok' => false, 'reason' => 'too-many'];
            }
            if (($other = $this->named($kind, $name, $parent)) !== null) {
                return ['ok' => false, 'reason' => 'name-taken', 'id' => $other];
            }
            $made = $this->unique($kind, self::slugFor($slug, $name));
            $this->db->prepare('INSERT INTO terms (kind, name, slug, parent, description) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $name, $made, $parent, $description]);
            return ['ok' => true, 'term' => $this->get((int) $this->db->lastInsertId())];
        });
    }

    /**
     * Gives a category or tag a new name, and a category a new parent (null: the top), and either a
     * new description. A key left out ($has…) keeps what it had. The slug never changes.
     *
     * @return array{ok: bool, reason?: string, term?: array<string, mixed>, id?: int}
     */
    public function update(int $id, mixed $name, bool $hasParent, mixed $parent, bool $hasDescription, mixed $description): array
    {
        if (!is_string($name) || ($hasParent && $parent !== null && !is_int($parent)) || ($hasDescription && !is_string($description))) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        $name = self::cleanName($name);
        if ($name === null) {
            return ['ok' => false, 'reason' => 'invalid-name'];
        }
        if ($hasDescription && ($description = self::cleanDescription($description)) === null) {
            return ['ok' => false, 'reason' => 'invalid-description'];
        }
        return $this->locked(function () use ($id, $name, $hasParent, $parent, $hasDescription, $description): array {
            $term = $this->get($id);
            if ($term === null) {
                return ['ok' => false, 'reason' => 'not-found'];
            }
            $parent = $hasParent ? $parent : $term['parent'];
            if ($parent !== null && ($term['kind'] !== 'category' || ($this->get($parent)['kind'] ?? null) !== 'category' || in_array($parent, $this->withDescendants($id), true))) {
                return ['ok' => false, 'reason' => 'invalid-parent'];
            }
            $other = $this->named($term['kind'], $name, $parent);
            if ($other !== null && $other !== $id) {
                return ['ok' => false, 'reason' => 'name-taken', 'id' => $other];
            }
            $this->db->prepare('UPDATE terms SET name = ?, parent = ?, description = ? WHERE id = ?')->execute([$name, $parent, $hasDescription ? $description : $term['description'], $id]);
            return ['ok' => true, 'term' => $this->get($id)];
        });
    }

    /**
     * Deletes a category or tag: the posts that had it no longer do, and a category's children go to
     * its parent (as WordPress does). "posts": how many posts had it (not those in the trash).
     *
     * @return array{ok: bool, reason?: string, posts?: int}
     */
    public function delete(int $id): array
    {
        return $this->locked(function () use ($id): array {
            $term = $this->get($id);
            if ($term === null) {
                return ['ok' => false, 'reason' => 'not-found'];
            }
            $q = $this->db->prepare('SELECT COUNT(*) FROM post_terms WHERE term = ? AND page NOT IN (SELECT id FROM deleted_pages)');
            $q->execute([$id]);
            $posts = (int) $q->fetchColumn();
            $this->db->prepare('UPDATE terms SET parent = ? WHERE parent = ?')->execute([$term['parent'], $id]);
            $this->db->prepare('DELETE FROM post_terms WHERE term = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM terms WHERE id = ?')->execute([$id]);
            return ['ok' => true, 'posts' => $posts];
        });
    }

    /**
     * What the post $pageId has, all at once: these categories and tags, and no others. "reason":
     * bad-request (not lists of ids), invalid-terms (one that is not there or of the other kind, or
     * too many). Without the tables, only nothing may be given, and nothing is made.
     *
     * @return array{ok: bool, reason?: string, terms?: array{categories: list<int>, tags: list<int>}}
     */
    public function assign(string $pageId, mixed $categories, mixed $tags): array
    {
        $lists = ['category' => $categories, 'tag' => $tags];
        foreach ($lists as $kind => $ids) {
            if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_int') !== $ids) {
                return ['ok' => false, 'reason' => 'bad-request'];
            }
            $lists[$kind] = array_values(array_unique($ids));
            if (count($lists[$kind]) > self::MAX_ON_POST[$kind]) {
                return ['ok' => false, 'reason' => 'invalid-terms'];
            }
        }
        if (!$this->exists()) {
            return $lists['category'] === [] && $lists['tag'] === [] ? ['ok' => true, 'terms' => ['categories' => [], 'tags' => []]] : ['ok' => false, 'reason' => 'invalid-terms'];
        }
        return $this->locked(function () use ($pageId, $lists): array {
            foreach ($lists as $kind => $ids) {
                foreach ($ids as $id) {
                    if (($this->get($id)['kind'] ?? null) !== $kind) {
                        return ['ok' => false, 'reason' => 'invalid-terms'];
                    }
                }
            }
            $this->db->prepare('DELETE FROM post_terms WHERE page = ?')->execute([$pageId]);
            $add = $this->db->prepare('INSERT INTO post_terms (page, term) VALUES (?, ?)');
            foreach ([...$lists['category'], ...$lists['tag']] as $id) {
                $add->execute([$pageId, $id]);
            }
            return ['ok' => true, 'terms' => $this->termsOf($pageId)];
        });
    }

    /**
     * Many at once, for a WordPress import (taxonomy.md §7): categories (name, slug, the parent's
     * slug, description) and tags (name, slug, description), all in one write. One whose slug is made
     * already, or whose name its parent has already, is found and not made again (nor changed), so
     * the same import may run twice. Parents are made first, whatever the order given; a parent that
     * is not given (or a loop) puts the category at the top. One that cannot be made (its name, too
     * many) is left out and said in "skipped". Each is keyed by the slug given, else by its name.
     *
     * @param list<array{name: string, slug?: string, parent?: string, description?: string}> $categories
     * @param list<array{name: string, slug?: string, description?: string}> $tags
     * @return array{categories: array<string, array{id: int, slug: string, created: bool}>, tags: array<string, array{id: int, slug: string, created: bool}>, skipped: list<array{kind: string, key: string, reason: string}>}
     */
    public function import(array $categories, array $tags): array
    {
        return $this->locked(function () use ($categories, $tags): array {
            $this->ensure();
            $out = ['categories' => [], 'tags' => [], 'skipped' => []];
            // By the key each is given by, those not made yet; a category waits for its parent.
            $waiting = [];
            foreach ($categories as $c) {
                $key = self::keyOf($c);
                if ($key !== '' && !isset($waiting[$key])) {
                    $waiting[$key] = $c;
                }
            }
            while ($waiting !== []) {
                $progress = false;
                foreach ($waiting as $key => $c) {
                    $parentKey = is_string($c['parent'] ?? null) ? trim($c['parent']) : '';
                    // Its parent is one of these, not made yet: later.
                    if ($parentKey !== '' && $parentKey !== (string) $key && isset($waiting[$parentKey]) && !isset($out['categories'][$parentKey])) {
                        continue;
                    }
                    $parent = $parentKey !== '' ? ($out['categories'][$parentKey]['id'] ?? $this->idOfSlug('category', self::slugFor($parentKey, ''))) : null;
                    $this->importOne('category', (string) $key, $c, $parent, $out);
                    unset($waiting[$key]);
                    $progress = true;
                }
                if (!$progress) {
                    // A loop of parents: the first of it at the top, the rest under it as given.
                    $key = (string) array_key_first($waiting);
                    $this->importOne('category', $key, $waiting[$key], null, $out);
                    unset($waiting[$key]);
                }
            }
            foreach ($tags as $t) {
                $key = self::keyOf($t);
                if ($key !== '' && !isset($out['tags'][$key])) {
                    $this->importOne('tag', $key, $t, null, $out);
                }
            }
            return $out;
        });
    }

    // The key a WordPress item is given back by: its slug, else its name.
    private static function keyOf(mixed $item): string
    {
        if (!is_array($item)) {
            return '';
        }
        $slug = is_string($item['slug'] ?? null) ? trim($item['slug']) : '';
        return $slug !== '' ? $slug : (is_string($item['name'] ?? null) ? self::trim($item['name']) : '');
    }

    private function importOne(string $kind, string $key, array $item, ?int $parent, array &$out): void
    {
        $list = $kind === 'category' ? 'categories' : 'tags';
        $slug = is_string($item['slug'] ?? null) ? $item['slug'] : '';
        $name = self::cleanName($item['name'] ?? null);
        if ($name === null) {
            $out['skipped'][] = ['kind' => $kind, 'key' => $key, 'reason' => 'invalid-name'];
            return;
        }
        $found = $this->idOfSlug($kind, self::slugFor($slug, $name)) ?? $this->named($kind, $name, $parent);
        if ($found !== null) {
            $out[$list][$key] = ['id' => $found, 'slug' => (string) $this->get($found)['slug'], 'created' => false];
            return;
        }
        // WordPress's descriptions may run over lines and past 300 characters: made one line and cut.
        $description = is_string($item['description'] ?? null) && mb_check_encoding($item['description'], 'UTF-8')
            ? mb_substr(self::trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', $item['description'])), 0, self::MAX_DESCRIPTION)
            : '';
        $q = $this->db->prepare('SELECT COUNT(*) FROM terms WHERE kind = ?');
        $q->execute([$kind]);
        if ((int) $q->fetchColumn() >= self::MAX_TERMS) {
            $out['skipped'][] = ['kind' => $kind, 'key' => $key, 'reason' => 'too-many'];
            return;
        }
        $made = $this->unique($kind, self::slugFor($slug, $name));
        $this->db->prepare('INSERT INTO terms (kind, name, slug, parent, description) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $name, $made, $parent, $description]);
        $out[$list][$key] = ['id' => (int) $this->db->lastInsertId(), 'slug' => $made, 'created' => true];
    }

    private function idOfSlug(string $kind, string $slug): ?int
    {
        $q = $this->db->prepare('SELECT id FROM terms WHERE kind = ? AND slug = ?');
        $q->execute([$kind, $slug]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // The one of $kind named $name (in any case), under $parent for a category; null when none.
    private function named(string $kind, string $name, ?int $parent): ?int
    {
        $q = $this->db->prepare('SELECT id, name, parent FROM terms WHERE kind = ?');
        $q->execute([$kind]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sameParent = $kind === 'tag' || ($r['parent'] === null ? $parent === null : (int) $r['parent'] === $parent);
            if ($sameParent && mb_strtolower((string) $r['name']) === mb_strtolower($name)) {
                return (int) $r['id'];
            }
        }
        return null;
    }

    // Runs $work inside one write: BEGIN IMMEDIATE takes the lock first, so two makes of the same
    // name cannot both pass the check. Called inside a transaction of the caller's (an import that
    // makes everything in one), it is a part of that one, under a savepoint: a refusal or a failure
    // undoes its own changes only. (PDO's inTransaction() does not see a BEGIN sent by exec() on
    // PHP 8.3, so the refusal of SQLite is what tells.)
    private function locked(\Closure $work): array
    {
        try {
            $this->db->exec('BEGIN IMMEDIATE');
        } catch (\PDOException $e) {
            if (!str_contains($e->getMessage(), 'within a transaction')) {
                throw $e;
            }
            return $this->nested($work);
        }
        try {
            $result = $work();
            $this->db->exec($result['ok'] ?? true ? 'COMMIT' : 'ROLLBACK');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function nested(\Closure $work): array
    {
        $this->db->exec('SAVEPOINT taxonomy');
        try {
            $result = $work();
            if (!($result['ok'] ?? true)) {
                $this->db->exec('ROLLBACK TO taxonomy');
            }
            // "RELEASE SAVEPOINT": SQLite takes RELEASE alone too, MySQL does not (docs/design/mysql.md §1.3).
            $this->db->exec('RELEASE SAVEPOINT taxonomy');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK TO taxonomy');
            $this->db->exec('RELEASE SAVEPOINT taxonomy');
            throw $e;
        }
    }
}
