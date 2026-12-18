<?php
// A page's draft, its published version and the list of versions, kept in SQLite (D13).
// The same rules as the editor's store.mjs, checked by the shared scenarios in
// fixtures/store.json: saves carry the revision they started from and a stale one is a
// conflict; publishing names the draft revision that was seen; autosaves keep a version
// at most every $checkpointEvery ms, and only the newest $keepAuto of those.
// Spec: docs/design/editor-ux.md §3.3, docs/design/server.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class PageStore
{
    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly string $pageId,
        ?\Closure $now = null,
        private readonly int $checkpointEvery = 600_000,
        private readonly int $keepAuto = 30,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // Opens (and creates when missing) the database. Times are milliseconds, as in JS. The entries
    // open the site's through Db::open, which comes here (or, on MySQL, to makeTables).
    public static function openDatabase(string $dsn): PDO
    {
        return self::makeTables(Db::connect($dsn));
    }

    // The pages' tables, made when missing, with foreign keys on: on SQLite, or on MySQL (MysqlDb).
    public static function makeTables(PDO $db): PDO
    {
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('CREATE TABLE IF NOT EXISTS pages (
            id TEXT PRIMARY KEY,
            draft_source TEXT NOT NULL,
            draft_revision INTEGER NOT NULL,
            draft_saved_at INTEGER,
            published INTEGER,
            next_id INTEGER NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS versions (
            page TEXT NOT NULL REFERENCES pages(id),
            id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            at INTEGER NOT NULL,
            revision INTEGER NOT NULL,
            source TEXT NOT NULL,
            previous INTEGER,
            PRIMARY KEY (page, id)
        )');
        // A page's title and date (a blog post's). Kept apart from the store's own rules (fixtures/store.json).
        $db->exec('CREATE TABLE IF NOT EXISTS page_meta (
            id TEXT PRIMARY KEY REFERENCES pages(id),
            title TEXT NOT NULL,
            date TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT \'\'
        )');
        // Databases made before the description (2026-11-24) get the column.
        $columns = array_column($db->query('PRAGMA table_info(page_meta)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('description', $columns, true)) {
            $db->exec("ALTER TABLE page_meta ADD COLUMN description TEXT NOT NULL DEFAULT ''");
        }
        // Where a site's page is written (site.md §3); NULL is the place pages had before sites.
        if (!in_array('path', $columns, true)) {
            $db->exec('ALTER TABLE page_meta ADD COLUMN path TEXT');
        }
        // A blog post's featured picture (blog.md §15, 2026-12-12): an upload's name in media/, '' for none.
        if (!in_array('featured', $columns, true)) {
            $db->exec("ALTER TABLE page_meta ADD COLUMN featured TEXT NOT NULL DEFAULT ''");
        }
        // A page's own title for search results, '' for none, and whether it is kept out of them
        // (wp-import.md §12.9, 2026-12-12).
        if (!in_array('seo_title', $columns, true)) {
            $db->exec("ALTER TABLE page_meta ADD COLUMN seo_title TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('noindex', $columns, true)) {
            $db->exec('ALTER TABLE page_meta ADD COLUMN noindex INTEGER NOT NULL DEFAULT 0');
        }
        // The files a site's publishing wrote (site.md §4): only these are ever replaced or removed.
        // "page" is the page's id, or "" for the stylesheet the pages share.
        $db->exec('CREATE TABLE IF NOT EXISTS site_files (
            path TEXT PRIMARY KEY,
            page TEXT NOT NULL
        )');
        // Pages taken off the list ("削除", blog.md §2). The page's rows stay, so it can be restored.
        $db->exec('CREATE TABLE IF NOT EXISTS deleted_pages (
            id TEXT PRIMARY KEY REFERENCES pages(id),
            at INTEGER NOT NULL
        )');
        return $db;
    }

    public function load(string $initialSource): array
    {
        $this->db->prepare('INSERT OR IGNORE INTO pages (id, draft_source, draft_revision, draft_saved_at, published, next_id) VALUES (?, ?, 0, NULL, NULL, 1)')
            ->execute([$this->pageId, $initialSource]);
        return $this->state($this->page());
    }

    // What load() answers, read only: a page that is not there is PageNotLoaded and one in the bin
    // PageDeleted, never made (GET …/draft, mcp.md §3: a read-only key must not make pages).
    public function current(): array
    {
        return $this->state($this->page());
    }

    public function saveDraft(string $source, int $baseRevision): array
    {
        return $this->write(function (array $page) use ($source, $baseRevision): array {
            if ($page['draft_revision'] !== $baseRevision) {
                return ['ok' => false, 'reason' => 'conflict', 'draft' => $this->draft($page)];
            }
            $at = ($this->now)();
            $revision = $baseRevision + 1;
            $this->run('UPDATE pages SET draft_source = ?, draft_revision = ?, draft_saved_at = ? WHERE id = ?', [$source, $revision, $at, $this->pageId]);
            $lastAuto = $this->value("SELECT at FROM versions WHERE page = ? AND kind = 'auto' ORDER BY id DESC LIMIT 1");
            $lastSource = $this->value('SELECT source FROM versions WHERE page = ? ORDER BY id DESC LIMIT 1');
            if (($lastAuto === null || $at - (int) $lastAuto >= $this->checkpointEvery) && $source !== $lastSource) {
                $this->addVersion('auto', $at, $revision, $source, null);
                // The LIMIT in a table of its own, and a number in the text: MySQL takes neither a
                // LIMIT in an IN nor a quoted one (docs/design/mysql.md §1.3).
                $this->run("DELETE FROM versions WHERE page = ? AND kind = 'auto' AND id NOT IN
                    (SELECT id FROM (SELECT id FROM versions WHERE page = ? AND kind = 'auto' ORDER BY id DESC LIMIT " . $this->keepAuto . ') AS keep)', [$this->pageId, $this->pageId]);
            }
            return ['ok' => true, 'revision' => $revision, 'savedAt' => $at] + $this->state($this->page());
        });
    }

    public function publish(int $revision): array
    {
        return $this->write(function (array $page) use ($revision): array {
            if ($page['draft_revision'] !== $revision) {
                return ['ok' => false, 'reason' => 'stale', 'draft' => $this->draft($page)];
            }
            $version = $this->addVersion('publish', ($this->now)(), $revision, $page['draft_source'], $page['published']);
            $this->run('UPDATE pages SET published = ? WHERE id = ?', [$version['id'], $this->pageId]);
            return ['ok' => true, 'version' => $version] + $this->state($this->page());
        });
    }

    // A page published at a set time (the server's only, docs/design/operations.md §2): $source is
    // the draft as it was at $revision when it was scheduled, which the draft may have moved on
    // from; the draft is not changed. $claim runs inside the same write lock and says whether the
    // schedule is still there (and takes it away), so a cancel and this never both happen.
    public function publishSource(string $source, int $revision, ?\Closure $claim = null): array
    {
        return $this->write(function (array $page) use ($source, $revision, $claim): array {
            if ($claim !== null && !$claim()) {
                return ['ok' => false, 'reason' => 'gone'];
            }
            $version = $this->addVersion('publish', ($this->now)(), $revision, $source, $page['published']);
            $this->run('UPDATE pages SET published = ? WHERE id = ?', [$version['id'], $this->pageId]);
            return ['ok' => true, 'version' => $version] + $this->state($this->page());
        });
    }

    // "公開を取り消す": only the version that is live can be taken back. With $unpublish
    // ("非公開に戻す"), the page goes back to not published at all, however many times it was
    // published before; the draft and the versions stay.
    public function undoPublish(int $versionId, bool $unpublish = false): array
    {
        return $this->write(function (array $page) use ($versionId, $unpublish): array {
            $row = $this->row('SELECT kind, previous FROM versions WHERE page = ? AND id = ?', [$this->pageId, $versionId]);
            if ($row === null || $row['kind'] !== 'publish' || $page['published'] !== $versionId) {
                return ['ok' => false, 'reason' => 'not-live'];
            }
            $this->run('UPDATE pages SET published = ? WHERE id = ?', [$unpublish ? null : $row['previous'], $this->pageId]);
            return ['ok' => true] + $this->state($this->page());
        });
    }

    // "削除" and its restore are the server's only (the editor's store.mjs keeps one page, so the
    // shared scenarios do not have them). Only a page that is not published can be deleted: the
    // check and the write share the write lock, so a publish cannot slip in between. A deleted page
    // answers every call with PageDeleted until it is restored.
    public function delete(): array
    {
        return $this->write(function (array $page): array {
            if ($page['published'] !== null) {
                return ['ok' => false, 'reason' => 'published'];
            }
            $at = ($this->now)();
            $this->run('INSERT INTO deleted_pages (id, at) VALUES (?, ?)', [$this->pageId, $at]);
            return ['ok' => true, 'deletedAt' => $at];
        });
    }

    public function restore(): array
    {
        $stmt = $this->db->prepare('DELETE FROM deleted_pages WHERE id = ?');
        $stmt->execute([$this->pageId]);
        if ($stmt->rowCount() === 0) {
            $this->page(); // a page never loaded is PageNotLoaded
            return ['ok' => false, 'reason' => 'not-deleted'];
        }
        return ['ok' => true] + $this->state($this->page());
    }

    // Newest first, without the sources.
    public function listVersions(): array
    {
        $page = $this->page();
        $stmt = $this->db->prepare('SELECT id, kind, at, revision FROM versions WHERE page = ? ORDER BY id DESC');
        $stmt->execute([$this->pageId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $id = (int) $v['id'];
            $out[] = ['id' => $id, 'kind' => $v['kind'], 'at' => (int) $v['at'], 'revision' => (int) $v['revision'], 'live' => $id === $page['published']];
        }
        return $out;
    }

    public function getVersion(int $id): ?string
    {
        $source = $this->value('SELECT source FROM versions WHERE page = ? AND id = ?', [$this->pageId, $id]);
        return $source === null ? null : (string) $source;
    }

    // The source of the live version, or null when the page is not published.
    public function publishedSource(): ?string
    {
        $page = $this->page();
        return $page['published'] === null ? null : $this->getVersion($page['published']);
    }

    // The draft as it is now, kept as a version of its own for a request to publish it (Reviews,
    // docs/design/review.md): kind "request", which is never pruned as autosaves are. The newest
    // version is used again when it is that already. $then runs in the same write lock with the
    // version and the page, and its answer is the answer: when it says no, nothing is kept.
    public function snapshot(int $revision, \Closure $then): array
    {
        return $this->write(function (array $page) use ($revision, $then): array {
            if ($page['draft_revision'] !== $revision) {
                return ['ok' => false, 'reason' => 'stale', 'draft' => $this->draft($page)];
            }
            $newest = $this->row('SELECT id, kind, at, revision, source FROM versions WHERE page = ? ORDER BY id DESC LIMIT 1', [$this->pageId]);
            $version = $newest !== null && $newest['kind'] === 'request' && $newest['source'] === $page['draft_source']
                ? ['id' => (int) $newest['id'], 'kind' => 'request', 'at' => (int) $newest['at'], 'revision' => (int) $newest['revision']]
                : $this->addVersion('request', ($this->now)(), $revision, $page['draft_source'], null);
            return $then($version, $page);
        });
    }

    // A draft put in from a file (a theme's header or footer, docs/design/theme-import.md §11), the
    // server's only: the page made with it, as written (so that a starting set does not take it for
    // one nobody wrote in), or its draft replaced, the draft it had kept first as a version of kind
    // "import" (never pruned as autosaves are) unless a version that is never pruned (published,
    // asked for, imported before) has it already. What is published
    // stays as it was. The caller holds the write lock (BEGIN IMMEDIATE) and has checked that the
    // draft is the revision it expected; a deleted page is PageDeleted, as for every write.
    public function importDraft(string $source): array
    {
        $at = ($this->now)();
        if ($this->value('SELECT 1 FROM pages WHERE id = ?') === null) {
            $this->run('INSERT INTO pages (id, draft_source, draft_revision, draft_saved_at, published, next_id) VALUES (?, ?, 0, ?, NULL, 1)', [$this->pageId, $source, $at]);
            return $this->state($this->page());
        }
        $page = $this->page();
        if ($this->value("SELECT 1 FROM versions WHERE page = ? AND source = ? AND kind <> 'auto' LIMIT 1", [$this->pageId, $page['draft_source']]) === null) {
            $this->addVersion('import', $at, $page['draft_revision'], $page['draft_source'], null);
        }
        $this->run('UPDATE pages SET draft_source = ?, draft_revision = ?, draft_saved_at = ? WHERE id = ?', [$source, $page['draft_revision'] + 1, $at, $this->pageId]);
        return $this->state($this->page());
    }

    // A page made published at once with a source published elsewhere (a plugin's part copied to the
    // site before the plugin is turned off, docs/design/nocode-plugins.md §4.5), the server's only:
    // its draft and its published version are that source. The caller holds the write lock (BEGIN
    // IMMEDIATE) and has checked that no page of this id is there, in the bin either.
    public function importPublished(string $source): array
    {
        $this->run('INSERT INTO pages (id, draft_source, draft_revision, draft_saved_at, published, next_id) VALUES (?, ?, 0, NULL, NULL, 1)', [$this->pageId, $source]);
        $version = $this->addVersion('publish', ($this->now)(), 0, $source, null);
        $this->run('UPDATE pages SET published = ? WHERE id = ?', [$version['id'], $this->pageId]);
        return $this->state($this->page());
    }

    // A version put in place of the live one, the server's only (a post's title moved to the posts'
    // layout, docs/design/classic-theme-import.md §3.7.11): $source published as a version of its own,
    // at the revision of the live one it replaces (so that a publish set for a later draft still goes
    // out), and the draft too when it is the live version as it was. Only while the live version is
    // still $from; the version made, or null. The caller holds the write lock (BEGIN IMMEDIATE), as for
    // importDraft, so that many are one write.
    public function replaceLive(string $from, string $source): ?array
    {
        $page = $this->page();
        $live = $page['published'] === null ? null : $this->row('SELECT revision, source FROM versions WHERE page = ? AND id = ?', [$this->pageId, $page['published']]);
        if ($live === null || $live['source'] !== $from) {
            return null;
        }
        $at = ($this->now)();
        if ($page['draft_source'] === $from) {
            $this->run('UPDATE pages SET draft_source = ?, draft_revision = ?, draft_saved_at = ? WHERE id = ?', [$source, $page['draft_revision'] + 1, $at, $this->pageId]);
        }
        $version = $this->addVersion('publish', $at, (int) $live['revision'], $source, $page['published']);
        $this->run('UPDATE pages SET published = ? WHERE id = ?', [$version['id'], $this->pageId]);
        return $version;
    }

    // ------------------------------------------------------------ helpers

    // Runs $fn inside a write transaction on a fresh read of the page. BEGIN IMMEDIATE
    // takes the write lock first, so two saves cannot both pass the revision check.
    private function write(\Closure $fn): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $page = $this->page();
            $result = $fn($page);
            $this->db->exec($result['ok'] ? 'COMMIT' : 'ROLLBACK');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function page(): array
    {
        $row = $this->row('SELECT p.*, d.at AS deleted_at FROM pages p LEFT JOIN deleted_pages d ON d.id = p.id WHERE p.id = ?', [$this->pageId]);
        if ($row === null) {
            throw new PageNotLoaded("page {$this->pageId} is not loaded");
        }
        if ($row['deleted_at'] !== null) {
            throw new PageDeleted("page {$this->pageId} is deleted");
        }
        unset($row['deleted_at']);
        foreach (['draft_revision', 'next_id'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        foreach (['draft_saved_at', 'published'] as $k) {
            $row[$k] = $row[$k] === null ? null : (int) $row[$k];
        }
        return $row;
    }

    private function addVersion(string $kind, int $at, int $revision, string $source, ?int $previous): array
    {
        $id = (int) $this->value('SELECT next_id FROM pages WHERE id = ?', [$this->pageId]);
        $this->run('INSERT INTO versions (page, id, kind, at, revision, source, previous) VALUES (?, ?, ?, ?, ?, ?, ?)', [$this->pageId, $id, $kind, $at, $revision, $source, $previous]);
        $this->run('UPDATE pages SET next_id = ? WHERE id = ?', [$id + 1, $this->pageId]);
        return ['id' => $id, 'kind' => $kind, 'at' => $at, 'revision' => $revision];
    }

    private function draft(array $page): array
    {
        return ['source' => $page['draft_source'], 'revision' => $page['draft_revision'], 'savedAt' => $page['draft_saved_at']];
    }

    private function state(array $page): array
    {
        $live = $page['published'] === null ? null
            : $this->row('SELECT id, kind, at, revision, source FROM versions WHERE page = ? AND id = ?', [$this->pageId, $page['published']]);
        return [
            'draft' => $this->draft($page),
            'published' => $live === null ? null : ['id' => (int) $live['id'], 'kind' => $live['kind'], 'at' => (int) $live['at'], 'revision' => (int) $live['revision']],
            'unpublishedChanges' => $live === null || $live['source'] !== $page['draft_source'],
        ];
    }

    private function run(string $sql, array $params): void
    {
        $this->db->prepare($sql)->execute($params);
    }

    private function row(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    // The first column of the first row; the page id is the only parameter unless given.
    private function value(string $sql, ?array $params = null): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params ?? [$this->pageId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : $v;
    }
}

class PageNotLoaded extends \RuntimeException
{
}

final class PageDeleted extends PageNotLoaded
{
}

/**
 * Requests to publish (docs/design/review.md): one who may not publish asks for a version of a page
 * to be published, with a note; one who may publishes it or sends it back with a reason. A request
 * names a version kept for it (PageStore::snapshot), so what is looked at is what is published: it
 * is published only while the draft is still as it was asked for. Who asks and who answers is the
 * name Api is given (x-svc-actor), "" for no one named. Kept in this file beside the pages it is
 * about, so every entry that reads PageStore has it. Its table is made with the first request only:
 * a site where no one asked keeps its database as it was, and an older version of WGE opens it.
 */
final class Reviews
{
    /** A note's and a reason's characters at most. */
    public const MAX_TEXT = 200;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(private readonly PDO $db, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * A note or a reason as it is kept: one line (any run of spaces and line ends is one space), at
     * most MAX_TEXT characters, no other control characters. Null when it cannot be one, or is empty
     * and $required.
     */
    public static function text(mixed $value, bool $required): ?string
    {
        if (!is_string($value) || strlen($value) > 4 * self::MAX_TEXT + 1000 || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (preg_match('/[\x00-\x1f\x7f]/', $text) === 1 || mb_strlen($text) > self::MAX_TEXT || ($required && $text === '')) {
            return null;
        }
        return $text;
    }

    /**
     * Asks for the draft at $revision to be published: it is kept as a version, and a request still
     * open for the page is replaced by this one (there is one draft, so the newest request has it
     * all). Refused when the draft is the version on the site already ("same"), or when $refuse,
     * given the draft's source, says why it cannot be published (a thing of a data type without a
     * required field, review.md §4.7): its answer is the answer, and nothing is kept.
     *
     * @param (\Closure(string): ?array)|null $refuse
     */
    public function request(PageStore $store, string $page, int $revision, string $note, string $by, ?\Closure $refuse = null): array
    {
        return $store->snapshot($revision, function (array $version, array $draft) use ($page, $note, $by, $refuse): array {
            $live = $draft['published'] === null ? null : $this->value('SELECT source FROM versions WHERE page = ? AND id = ?', [$page, $draft['published']]);
            if ($live === $draft['draft_source']) {
                return ['ok' => false, 'reason' => 'same'];
            }
            if ($refuse !== null && ($refused = $refuse((string) $draft['draft_source'])) !== null) {
                return ['ok' => false] + $refused;
            }
            // Made here, in the write lock: a request refused leaves no table behind.
            $this->db->exec('CREATE TABLE IF NOT EXISTS review_requests (
                id INTEGER PRIMARY KEY,
                page TEXT NOT NULL REFERENCES pages(id),
                version INTEGER NOT NULL,
                note TEXT NOT NULL,
                requested_by TEXT NOT NULL,
                at INTEGER NOT NULL,
                state TEXT NOT NULL,
                decided_by TEXT,
                decided_at INTEGER,
                reason TEXT
            )');
            $this->db->exec('CREATE INDEX IF NOT EXISTS review_requests_page ON review_requests (page, id)');
            $at = ($this->now)();
            foreach ($this->rows("SELECT id, version FROM review_requests WHERE page = ? AND state = 'open'", [$page]) as $old) {
                // One published meanwhile is kept as that; the others are replaced by this one.
                $after = $this->publishedAfter($page, (int) $old['version']);
                $this->run('UPDATE review_requests SET state = ?, decided_by = ?, decided_at = ? WHERE id = ?', $after !== null
                    ? ['published', null, (int) $after['at'], (int) $old['id']]
                    : ['replaced', $by, $at, (int) $old['id']]);
            }
            $this->run("INSERT INTO review_requests (page, version, note, requested_by, at, state) VALUES (?, ?, ?, ?, ?, 'open')", [$page, $version['id'], $note, $by, $at]);
            return ['ok' => true, 'review' => $this->of($page, $by)];
        });
    }

    /** Takes back request $id, which must be the one open for the page and $by's (or no one's). */
    public function withdraw(string $page, int $id, string $by): array
    {
        return $this->decide($page, $id, $by, function (array $row) use ($by): ?string {
            return $row['requested_by'] === '' || $row['requested_by'] === $by ? null : 'not-yours';
        }, 'withdrawn', null);
    }

    /** Sends request $id back with a reason; it must be the one open for the page. */
    public function reject(string $page, int $id, string $reason, string $by): array
    {
        return $this->decide($page, $id, $by, static fn (): ?string => null, 'rejected', $reason);
    }

    /**
     * Why request $id cannot be published at the draft's $revision now, or null when it can: it is
     * the one open for the page, and the draft is still the version asked for ("changed" when it was
     * written again since; "stale" when the draft is not at $revision any more, as publish says).
     */
    public function checkPublish(string $page, int $id, int $revision): ?array
    {
        $open = $this->openRow($page);
        if ($open === null || (int) $open['id'] !== $id) {
            return ['ok' => false, 'reason' => 'closed', 'review' => $this->of($page, '')];
        }
        $draft = $this->row('SELECT draft_source, draft_revision FROM pages WHERE id = ?', [$page]);
        if ($draft === null || (int) $draft['draft_revision'] !== $revision) {
            return ['ok' => false, 'reason' => 'stale'];
        }
        if ($draft['draft_source'] !== $this->value('SELECT source FROM versions WHERE page = ? AND id = ?', [$page, (int) $open['version']])) {
            return ['ok' => false, 'reason' => 'changed', 'review' => $this->of($page, '')];
        }
        return null;
    }

    /** Request $id was published by $by (after checkPublish and the publishing itself). */
    public function published(string $page, int $id, string $by): void
    {
        $this->run("UPDATE review_requests SET state = 'published', decided_by = ?, decided_at = ? WHERE id = ? AND page = ? AND state = 'open'", [$by, ($this->now)(), $id, $page]);
    }

    /**
     * The latest request of each page that is not deleted, oldest first, as of() gives each. None
     * where no one ever asked (and the table is not made for it).
     */
    public function list(string $as): array
    {
        if (!$this->hasTable()) {
            return [];
        }
        $rows = $this->rows('SELECT r.* FROM review_requests r
            WHERE r.id = (SELECT MAX(id) FROM review_requests WHERE page = r.page)
            AND NOT EXISTS (SELECT 1 FROM deleted_pages d WHERE d.id = r.page)
            ORDER BY r.id', []);
        return array_map(fn (array $row): array => $this->shape($row, $as), $rows);
    }

    /** The latest request of a page as the editor shows it, or null. "mine": $as may take it back. */
    public function of(string $page, string $as): ?array
    {
        if (!$this->hasTable()) {
            return null;
        }
        $row = $this->row('SELECT * FROM review_requests WHERE page = ? ORDER BY id DESC LIMIT 1', [$page]);
        return $row === null ? null : $this->shape($row, $as);
    }

    // ------------------------------------------------------------ helpers

    // Withdrawing and sending back: the request named must be the one open, checked and written in
    // one write lock, so a request asked again a moment ago is never sent back from an older screen.
    private function decide(string $page, int $id, string $by, \Closure $refuse, string $state, ?string $reason): array
    {
        if (!$this->hasTable()) {
            return ['ok' => false, 'reason' => 'closed', 'review' => null];
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $open = $this->openRow($page);
            $why = $open === null || (int) $open['id'] !== $id ? 'closed' : $refuse($open);
            if ($why === null) {
                $this->run('UPDATE review_requests SET state = ?, decided_by = ?, decided_at = ?, reason = ? WHERE id = ?', [$state, $by, ($this->now)(), $reason, $id]);
            }
            $result = $why === null ? ['ok' => true, 'review' => $this->of($page, $by)] : ['ok' => false, 'reason' => $why, 'review' => $this->of($page, $by)];
            $this->db->exec($why === null ? 'COMMIT' : 'ROLLBACK');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    // The page's request that is open: the latest, not answered, and with nothing published since.
    private function openRow(string $page): ?array
    {
        $row = $this->hasTable() ? $this->row('SELECT * FROM review_requests WHERE page = ? ORDER BY id DESC LIMIT 1', [$page]) : null;
        return $row !== null && $row['state'] === 'open' && $this->publishedAfter($page, (int) $row['version']) === null ? $row : null;
    }

    // The first version published after $version (kept for a request), however it was published:
    // asked for, published from the editor at once, or later. Its request is then done.
    private function publishedAfter(string $page, int $version): ?array
    {
        return $this->row("SELECT id, at, source FROM versions WHERE page = ? AND kind = 'publish' AND id > ? ORDER BY id LIMIT 1", [$page, $version]);
    }

    private function shape(array $row, string $as): array
    {
        $page = (string) $row['page'];
        $asked = $this->value('SELECT source FROM versions WHERE page = ? AND id = ?', [$page, (int) $row['version']]);
        $draft = $this->row('SELECT draft_source, draft_revision, published FROM pages WHERE id = ?', [$page]);
        $after = $this->publishedAfter($page, (int) $row['version']);
        // Anything published after the version asked for answers the request, even one sent back or
        // taken back before (it was then published from the editor).
        $state = $after !== null && $row['state'] !== 'replaced' ? 'published' : (string) $row['state'];
        $stored = $state === (string) $row['state'];
        return [
            'id' => (int) $row['id'],
            'page' => $page,
            'version' => (int) $row['version'],
            'note' => (string) $row['note'],
            'by' => (string) $row['requested_by'],
            'at' => (int) $row['at'],
            'state' => $state,
            'mine' => $row['requested_by'] === '' || $row['requested_by'] === $as,
            'decidedBy' => $stored && $row['decided_by'] !== null ? (string) $row['decided_by'] : null,
            'decidedAt' => $stored && $row['decided_at'] !== null ? (int) $row['decided_at'] : ($after !== null ? (int) $after['at'] : null),
            'reason' => $state === 'rejected' ? (string) $row['reason'] : null,
            // Published as it was asked for, or another version (written again and published at once).
            'asRequested' => $state === 'published' ? $after !== null && $after['source'] === $asked : null,
            // The draft now: its revision (to publish it at), whether it was written again since, and
            // the version on the site (null: none).
            'revision' => $draft === null ? 0 : (int) $draft['draft_revision'],
            'changed' => $draft === null || $draft['draft_source'] !== $asked,
            'live' => $draft === null || $draft['published'] === null ? null : (int) $draft['published'],
        ];
    }

    private function hasTable(): bool
    {
        return $this->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'review_requests'", []) !== null;
    }

    private function run(string $sql, array $params): void
    {
        $this->db->prepare($sql)->execute($params);
    }

    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function row(string $sql, array $params): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    private function value(string $sql, array $params): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $v = $stmt->fetchColumn();
        return $v === false ? null : $v;
    }
}

/**
 * Where WebGenEngine opens its databases (docs/design/mysql.md §6, PR 2): every PDO it makes is made
 * here. Kept in this file, beside the pages' tables PageStore::openDatabase makes, so that every entry
 * and test that reads PageStore has it (as Reviews). A database named in settings.php ("database":
 * MySQL or MariaDB, requirements D13) is opened through MysqlDb (MysqlDb.php and its catalog of the
 * tables, Schema.php, read by the entry).
 */
final class Db
{
    /**
     * How long a write waits for another's (ms) where the entries open the site's database: the
     * built-in server may run several workers (PHP_CLI_SERVER_WORKERS), and the web server several
     * requests at once.
     */
    public const BUSY_MS = 5000;

    /** A PDO on $dsn, its errors thrown; nothing else set (a backup's copy is opened so, Backups). */
    public static function connect(string $dsn): PDO
    {
        return new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * The site's database: in $dataDir, wge.sqlite, made when missing; or, when settings.php's
     * "database" names one, MySQL or MariaDB (MysqlDb, mysql.md §3). Opened as PageStore::openDatabase
     * opens it (foreign keys on, the pages' tables), waiting $busyMs for another's write (null: as
     * SQLite does by itself, not waiting; the development router and a new edition's database).
     */
    public static function open(string $dataDir, #[\SensitiveParameter] mixed $database = null, ?int $busyMs = self::BUSY_MS): PDO
    {
        // settings.php's database; or, for an update's self-check, the same with a throwaway prefix in
        // place of the site's (MysqlDb::THROWAWAY), which settings.php itself never has (databaseProblem).
        $throwaway = is_array($database) && is_string($database['prefix'] ?? null) && preg_match(MysqlDb::THROWAWAY, $database['prefix']) === 1;
        $problem = $database === null ? null : MysqlDb::problem($database, $throwaway);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        $db = $database === null ? PageStore::openDatabase('sqlite:' . $dataDir . '/wge.sqlite') : PageStore::makeTables(new MysqlDb($database));
        if ($busyMs !== null) {
            $db->exec('PRAGMA busy_timeout = ' . $busyMs);
        }
        return $db;
    }

    /**
     * Why settings.php's "database" cannot be used, or null when it can: null (or none) keeps the data
     * in SQLite; MySQL's settings must be as MysqlDb::problem says. Never says what a value is (the
     * password may be in it).
     */
    public static function databaseProblem(#[\SensitiveParameter] mixed $database): ?string
    {
        return $database === null ? null : MysqlDb::problem($database);
    }

    /**
     * An error as a record may keep it (cron's report, an update's history, an import's or export's
     * reason, an edition not made; the reviews of the MySQL layer): MySQL's or MariaDB's by its
     * number alone, since their words name the user and the host. A number is read only for an
     * error of the database's: a PDOException (MysqlDb::errorNumber), or words of PDO's own form,
     * SQLSTATE[…] (a process's output; MysqlDb::errorNumberIn), read only where MysqlDb is loaded,
     * the only place such an error comes from. Others (SQLite's, anything else) as they are, but for
     * a user and a host in them: 'user'@'host', a name being looked up, where mysqlnd connects
     * (tcp://…, connect via …), a certificate's CN, Host '…'.
     */
    public static function errorShown(\Throwable|string $error): string
    {
        $words = $error instanceof \Throwable ? $error->getMessage() : $error;
        $number = 0;
        if (class_exists(MysqlDb::class, false)) {
            $number = $error instanceof \PDOException ? MysqlDb::errorNumber($error) : MysqlDb::errorNumberIn($words);
        }
        if ($number >= 1000) {
            return 'database server error ' . $number;
        }
        $hosts = [
            "/'[^'\\n]*'@'[^'\\n]*'/" => "'…'@'…'",
            '/getaddrinfo for \S+ failed/' => 'getaddrinfo for … failed',
            '/\b(tcp|udp|unix|ssl|tls):\/\/[^\s)\'"]+/' => '$1://…',
            '/connect via [^\s)]+/' => 'connect via …',
            '/\bCN=\S+/' => 'CN=…',
            "/\\bHost '[^'\\n]*'/i" => "Host '…'",
        ];
        return mb_scrub((string) preg_replace(array_keys($hosts), array_values($hosts), $words), 'UTF-8');
    }
}
