<?php
// Editions (2026-12-04): several whole sites in one editor's server. One is live at the site's
// root; others are prepared at a preview place, with noindex; a switch (a later stage) makes a
// prepared one live. The first edition is WGE_DATA itself, as it is; the others live in
// WGE_DATA/editions/<id>/. The ledger of editions is a table of the first edition's database,
// made when the first edition is named. Spec: docs/design/editions.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

// Its refusals and notes, in the language of the request (admin-english.md §33).
require_once __DIR__ . '/Words.php';

final class Editions
{
    /** An edition's id: lower-case letters, digits and hyphens (editions.md §1). */
    public const ID = '[a-z0-9][a-z0-9-]{0,31}';
    public const MAX_LABEL = 60;
    public const TABLE = 'editions';
    /** An edition's own settings, beside its database (editions.md §4). */
    public const SETTINGS_FILE = 'site.json';
    /** Its settings, as the environment's for the first edition: key => the environment's name. */
    public const SETTINGS = [
        'name' => 'WGE_SITE_NAME',
        'nameEn' => 'WGE_SITE_NAME_EN',
        'nameJa' => 'WGE_SITE_NAME_JA',
        'langs' => 'WGE_SITE_LANGS',
        'icon' => 'WGE_SITE_ICON',
        'image' => 'WGE_SITE_IMAGE',
        'pageType' => 'WGE_SITE_PAGE_TYPE',
        'blogTitle' => 'WGE_BLOG_TITLE',
        // Search Console's token and Google Analytics' measurement ID (2026-12-09, analytics.md).
        'verification' => 'WGE_SITE_VERIFICATION',
        'analytics' => 'WGE_SITE_ANALYTICS',
        // Google Tag Manager's container ID (2026-12-11, tag-manager.md).
        'tagManager' => 'WGE_SITE_TAG_MANAGER',
    ];
    /** The operator's files an edition may start with, copied from another (editions.md §8). */
    private const FILES = ['theme.json', 'types.json'];
    private const STATES = ['live', 'preparing', 'past'];
    /**
     * How an edition is shown (2026-12-07, editions.md §5.1): to everyone, to everyone but search
     * engines, or only to those the front lets see it, through the way of viewing (PrivateView).
     */
    public const VISIBILITIES = ['public', 'noindex', 'private'];
    /** Each state's own way, when none is chosen: as it always was (editions.md §5). */
    public const DEFAULT_VISIBILITY = ['live' => 'public', 'preparing' => 'noindex', 'past' => 'public'];
    /** The table of the ways chosen other than a state's own (a server's table, made by the first). */
    public const VISIBILITY_TABLE = 'edition_visibility';
    /** Where a private edition is written, in its data: no web server serves it (editions.md §5.1). */
    public const PRIVATE_DIR = 'private-site';
    /** The path of the way of viewing private editions, before an edition's id (server.md §6.5). */
    public const VIEW_PATH = '/_view/';
    /**
     * The table of the editions kept each in its own folder of the site (2026-12-12, editions.md §14.2):
     * a server's table, made by the first move to folders; a row only for each such edition.
     */
    public const FOLDERS = 'edition_folders';
    /** An edition's folder in the site: one lower-case name, no hyphen at either end (editions.md §14.2). */
    private const FOLDER = '#^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$#D';

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        /** The first edition's database, where the ledger is */
        private readonly PDO $db,
        /** WGE_DATA */
        private readonly string $dataDir,
        /** WGE_SITE_DIR and WGE_SITE_URL: where the live edition is written and seen */
        private readonly string $siteDir,
        private readonly ?string $siteUrl,
        /** WGE_PREVIEW_DIR and WGE_PREVIEW_URL: where editions being prepared are written and seen, each in its folder */
        private readonly ?string $previewDir = null,
        private readonly ?string $previewUrl = null,
        ?\Closure $now = null,
        /** For the tests only (WGE_TEST_ADMIN): a hook at a point (create) that waits while the test holds it */
        private readonly ?\Closure $testHook = null,
        /** WGE_VIEW_ORIGIN: the origin private editions are viewed on, with a ticket of the front's (server.md §6.5); null: none */
        private readonly ?string $viewOrigin = null,
        /**
         * WGE_EDITION_URL: where an edition kept in its own folder is seen at an address of its own
         * (https://{folder}.fest.example/, editions.md §14.11), checked by validEditionUrl; null: in
         * its folder of the site, as before
         */
        private readonly ?string $editionUrl = null,
        /**
         * The hosts no folder may make with WGE_EDITION_URL, by the setting they are of (WGE_SITE_URL and
         * its name with or without "www.", WGE_PREVIEW_URL, WGE_VIEW_ORIGIN as set, WGE_VIEW_LINK: the
         * front's): hosts as hostOf says them
         *
         * @var array<string, string>
         */
        private readonly array $otherHosts = [],
        /**
         * A server on its own's way of viewing a private edition (standalone-editions.md §3): the
         * editor's address and folder with view/ (https://cms.example/view/), to which the edition's id
         * and "/" are added; whoever is signed in sees it there. Null: WGE_VIEW_ORIGIN's, as before.
         */
        private readonly ?string $viewBase = null,
        /**
         * Whether each edition is said with its key (keyOf) where it is described (describedOne, the
         * answer of making one): a server on its own's, whose screens send it back with their writes
         * (edition-rename.md §8.2). Said from the row the rest is said from, never read apart (the
         * second review of #367). False: as before (a front's).
         */
        private readonly bool $keysSaid = false,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** Whether the server keeps editions: the ledger is made when the first one is named. */
    public function exist(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /**
     * The editions, the live one first, then by when they were made. None without the ledger.
     *
     * visibility_set is the way it is shown when one other than its state's own was chosen (null:
     * its state's own; editions.md §5.1). It goes with the edition when its state changes.
     * visibility_since is when it was last made private (the cookies to view it are of that time,
     * server.md §6.5); null when it is not. visibility_written is what WGE had written where it was
     * served when it was made private (path => SHA-256): the files left there with those bytes are
     * WGE's to take away (editions.md §5.1). folder is its own folder in the site where it is kept in
     * one (edition_folders, §14.2); null where it is not.
     *
     * @return list<array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null, visibility_set: string|null, visibility_since: int|null, visibility_written: array<string, string>, folder: string|null}>
     */
    public function all(): array
    {
        if (!$this->exist()) {
            return [];
        }
        $rows = $this->db->query("SELECT id, label, state, dir, archive_path, created_at, switched_at FROM editions ORDER BY state != 'live', created_at, id")->fetchAll(PDO::FETCH_ASSOC);
        $set = $this->visibilitiesSet();
        $folders = $this->folders();
        return array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'label' => (string) $r['label'],
            'state' => (string) $r['state'],
            'dir' => (string) $r['dir'],
            'archive_path' => $r['archive_path'] === null ? null : (string) $r['archive_path'],
            'created_at' => (int) $r['created_at'],
            'switched_at' => $r['switched_at'] === null ? null : (int) $r['switched_at'],
            'visibility_set' => $set[(string) $r['id']][0] ?? null,
            'visibility_since' => $set[(string) $r['id']][1] ?? null,
            'visibility_written' => $set[(string) $r['id']][2] ?? [],
            'folder' => $folders[(string) $r['id']] ?? null,
        ], $rows);
    }

    // ------------------------------------------------------------ each in its own folder (editions.md §14)

    /** Whether the table of the editions' folders is there: made by the first move to folders (§14.2). */
    public function foldersExist(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::FOLDERS . "'")->fetchColumn() !== false;
    }

    /**
     * The editions kept each in its own folder of the site, by id: their folders. None without the
     * table (a server that never moved to folders reads nothing more than before).
     *
     * @return array<string, string>
     */
    public function folders(): array
    {
        if (!$this->foldersExist()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT id, folder FROM ' . self::FOLDERS . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['id']] = (string) $r['folder'];
        }
        return $out;
    }

    /**
     * The edition's folder in the site, or null where it is not kept in one (the root's way, as
     * before). A row given with the key folder (a string or null) is taken as it says, before the
     * table: an operation decides how it opens an edition before it writes the table (§14.2).
     */
    public function folderOf(array $row): ?string
    {
        if (array_key_exists('folder', $row)) {
            return is_string($row['folder']) ? $row['folder'] : null;
        }
        return $this->folders()[(string) ($row['id'] ?? '')] ?? null;
    }

    /**
     * Sets the edition $id's folder (null: none), in the caller's transaction if any. The table is
     * made by the first folder set, so a server that sets none keeps its database as it was.
     */
    public function setFolder(string $id, ?string $folder): void
    {
        if ($folder === null) {
            if ($this->foldersExist()) {
                $this->db->prepare('DELETE FROM ' . self::FOLDERS . ' WHERE id = ?')->execute([$id]);
            }
            return;
        }
        if (!self::validFolder($folder)) {
            throw new \InvalidArgumentException('not a folder of the site: ' . $folder);
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS edition_folders (
            id TEXT PRIMARY KEY,
            folder TEXT NOT NULL UNIQUE,
            since INTEGER NOT NULL
        )');
        // Its row before goes, then a plain insert: a folder another edition has is refused by the
        // table (UNIQUE), never taken from it (as INSERT OR REPLACE would, its row taken away).
        $this->db->prepare('DELETE FROM ' . self::FOLDERS . ' WHERE id = ?')->execute([$id]);
        $this->db->prepare('INSERT INTO ' . self::FOLDERS . ' (id, folder, since) VALUES (?, ?, ?)')->execute([$id, $folder, ($this->now)()]);
    }

    /**
     * Whether $folder may be an edition's folder (§14.2): one name of lower-case letters, digits and
     * hyphens, no hyphen at either end; not an internationalized name's (xn--), nor one WGE keeps
     * (media, blog; _wge and _view never pass the form).
     */
    public static function validFolder(mixed $folder): bool
    {
        return is_string($folder) && preg_match(self::FOLDER, $folder) === 1 && !str_starts_with($folder, 'xn--') && !in_array($folder, self::ARCHIVE_RESERVED, true);
    }

    /**
     * What $folder would be taken by, or null when it is free for the edition $except (§14.2):
     * "edition" (another edition's folder, or a past one's first folder), "root" (anything at the
     * site's root by that name, a file, a folder or a link, whatever is in it), "stub" (the first
     * folder of a page a switch put at the root, shown or kept apart).
     */
    public function folderTaken(string $folder, ?string $except = null): ?string
    {
        if (in_array($folder, $this->editionFirsts($except), true)) {
            return 'edition';
        }
        $at = $this->siteDir . '/' . $folder;
        if (file_exists($at) || is_link($at)) {
            return 'root';
        }
        $moved = new MovedPages($this->db);
        foreach (array_merge(array_keys($moved->all()), array_keys($moved->hidden())) as $path) {
            if (explode('/', (string) $path)[0] === $folder) {
                return 'stub';
            }
        }
        // An old folder of an edition renamed, still sending on (edition-rename.md §4.3): its pages' place.
        if (in_array($folder, $this->renamedFirsts(), true)) {
            return 'stub';
        }
        return null;
    }

    /** The edition read only: a past one at the root's way (a folder's past one is written as a live one, §14.1 3). */
    public static function pastAtRoot(array $row): bool
    {
        return $row['state'] === 'past' && ($row['folder'] ?? null) === null;
    }

    /**
     * The folder the pages a switch put at the root lead to for the edition (§14.14): its own folder,
     * else a past one's archive path; null for the others (they have none). The pages are kept apart
     * by it while the edition is private (MovedPages::hide, show).
     */
    public static function stubKeyOf(array $row): ?string
    {
        $folder = $row['folder'] ?? null;
        if (is_string($folder)) {
            return $folder;
        }
        return $row['state'] === 'past' && is_string($row['archive_path'] ?? null) ? $row['archive_path'] : null;
    }

    /** WGE_SITE_DIR: the site's root. */
    public function siteRoot(): string
    {
        return $this->siteDir;
    }

    /**
     * The ways chosen, by edition, when each was made private and what WGE had written where it was
     * served: none until the first is chosen (the table is made then).
     *
     * @return array<string, array{0: string, 1: int|null, 2: array<string, string>}>
     */
    private function visibilitiesSet(): array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::VISIBILITY_TABLE . "'")->fetchColumn() === false) {
            return [];
        }
        $this->columnsOfVisibility();
        $out = [];
        foreach ($this->db->query('SELECT id, visibility, since, written FROM ' . self::VISIBILITY_TABLE)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array($r['visibility'], self::VISIBILITIES, true)) {
                $written = is_string($r['written']) ? json_decode($r['written'], true) : null;
                $out[(string) $r['id']] = [(string) $r['visibility'], $r['since'] === null ? null : (int) $r['since'], is_array($written) ? array_map('strval', $written) : []];
            }
        }
        return $out;
    }

    /**
     * The table as this version writes it: one made by an earlier one (before 2026-12-07's last
     * changes) has no since nor written; they are added (null: as an edition never made private).
     */
    private function columnsOfVisibility(): void
    {
        $columns = array_column($this->db->query('PRAGMA table_info(' . self::VISIBILITY_TABLE . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['since' => 'INTEGER', 'written' => 'TEXT'] as $column => $type) {
            if (!in_array($column, $columns, true)) {
                $this->db->exec('ALTER TABLE ' . self::VISIBILITY_TABLE . ' ADD COLUMN ' . $column . ' ' . $type);
            }
        }
    }

    /** How the edition is shown in its state (editions.md §5.1): the way chosen, else its state's own. */
    public static function visibilityOf(array $row): string
    {
        return $row['visibility_set'] ?? self::DEFAULT_VISIBILITY[$row['state']] ?? 'public';
    }

    /** Whether its pages say noindex and no sitemap nor feed is written: all but those shown to everyone. */
    public static function noindexOf(array $row): bool
    {
        return self::visibilityOf($row) !== 'public';
    }

    /** Whether it is written where no web server serves it, seen only through the way of viewing. */
    public static function isPrivate(array $row): bool
    {
        return self::visibilityOf($row) === 'private';
    }

    /**
     * Sets the way the edition $id is shown (null: its state's own), in the caller's transaction if
     * any. The table is made by the first way chosen, so a server that chooses none keeps its
     * database as it was. Made private, it is of a new time: the cookies given before to view it
     * are no longer taken (server.md §6.5); $written is what WGE had written where it was served
     * (path => SHA-256).
     *
     * @param array<string, string> $written
     */
    public function setVisibility(string $id, ?string $visibility, array $written = []): void
    {
        $made = $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::VISIBILITY_TABLE . "'")->fetchColumn() !== false;
        if ($visibility === null) {
            if ($made) {
                $this->db->prepare('DELETE FROM ' . self::VISIBILITY_TABLE . ' WHERE id = ?')->execute([$id]);
            }
            return;
        }
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            throw new \InvalidArgumentException('not a way of showing an edition: ' . $visibility);
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS edition_visibility (
            id TEXT PRIMARY KEY,
            visibility TEXT NOT NULL CHECK (visibility IN ('public', 'noindex', 'private')),
            since INTEGER,
            written TEXT
        )");
        $this->columnsOfVisibility();
        $since = $visibility === 'private' ? $this->nextSince($id) : null;
        $this->db->prepare('INSERT OR REPLACE INTO ' . self::VISIBILITY_TABLE . ' (id, visibility, since, written) VALUES (?, ?, ?, ?)')
            ->execute([$id, $visibility, $since, $visibility === 'private' && $written !== [] ? json_encode($written, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null]);
    }

    /** Puts the edition's way back exactly as $row had it (its time and what WGE had written too): after a failure. */
    public function putVisibilityBack(array $row): void
    {
        if ($row['visibility_set'] === null) {
            $this->setVisibility($row['id'], null);
            return;
        }
        $this->setVisibility($row['id'], $row['visibility_set'], $row['visibility_written'] ?? []);
        $this->db->prepare('UPDATE ' . self::VISIBILITY_TABLE . ' SET since = ? WHERE id = ?')->execute([$row['visibility_since'] ?? null, $row['id']]);
    }

    /**
     * A private edition of a new time (server.md §6.5): the cookies given before to view it are no
     * longer taken. False when it is not private.
     */
    public function renewPrivate(string $id): bool
    {
        $row = $this->find($id);
        if ($row === null || !self::isPrivate($row) || $row['visibility_set'] !== 'private') {
            return false;
        }
        $this->db->prepare('UPDATE ' . self::VISIBILITY_TABLE . ' SET since = ? WHERE id = ?')->execute([$this->nextSince($id), $id]);
        return true;
    }

    /** A time strictly later than the one before, even within one millisecond. */
    private function nextSince(string $id): int
    {
        $q = $this->db->prepare('SELECT since FROM ' . self::VISIBILITY_TABLE . ' WHERE id = ?');
        $q->execute([$id]);
        return max(($this->now)(), (int) $q->fetchColumn() + 1);
    }

    /** The way to keep for a state: null where it is that state's own. */
    public static function visibilityToKeep(string $state, string $visibility): ?string
    {
        return (self::DEFAULT_VISIBILITY[$state] ?? null) === $visibility ? null : $visibility;
    }

    /** @return array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null}|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** @return array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null}|null */
    public function live(): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['state'] === 'live') {
                return $row;
            }
        }
        return null;
    }

    /** Whether the edition is the first one, kept in WGE_DATA itself. */
    public static function isFirst(array $row): bool
    {
        return $row['dir'] === '.';
    }

    /** Where the edition's database, its settings and the operator's files for it are. */
    public function dataOf(array $row): string
    {
        return self::isFirst($row) ? $this->dataDir : $this->dataDir . '/' . $row['dir'];
    }

    /** Where the edition is written (editions.md §5): a private one in its data, never served (§5.1). */
    public function siteDirOf(array $row): string
    {
        if (self::isPrivate($row)) {
            return $this->privateDirOf($row);
        }
        // Kept in its own folder (§14.3): there whatever its state.
        $folder = $this->folderOf($row);
        if ($folder !== null) {
            return $this->siteDir . '/' . $folder;
        }
        return match ($row['state']) {
            'live' => $this->siteDir,
            'past' => $this->siteDir . '/' . $row['archive_path'],
            default => $this->previewDir !== null ? $this->previewDir . '/' . $row['id'] : $this->dataOf($row) . '/site',
        };
    }

    /** Where a private edition is written: its data's private-site/ (editions.md §5.1). */
    public function privateDirOf(array $row): string
    {
        return $this->dataOf($row) . '/' . self::PRIVATE_DIR;
    }

    /** Where an edition being prepared is written when it is not private (WGE_PREVIEW_DIR/<id>/, or its data's site/). */
    public function previewDirOf(array $row): string
    {
        return $this->previewDir !== null ? $this->previewDir . '/' . $row['id'] : $this->dataOf($row) . '/site';
    }

    /** Where a private edition is seen: with a ticket (server.md §6.5), or on a server on its own signed in; null without either. */
    public function viewUrlOf(array $row): ?string
    {
        if ($this->viewBase !== null) {
            return $this->viewBase . $row['id'] . '/';
        }
        return $this->viewOrigin === null ? null : rtrim($this->viewOrigin, '/') . self::VIEW_PATH . $row['id'] . '/';
    }

    /** WGE_VIEW_ORIGIN, or null. */
    public function viewOrigin(): ?string
    {
        return $this->viewOrigin;
    }

    /** WGE_SITE_DIR and WGE_PREVIEW_DIR: the folders web servers serve. @return list<string> */
    public function servedDirs(): array
    {
        return array_values(array_filter([$this->siteDir, $this->previewDir], static fn (?string $d): bool => $d !== null));
    }

    /** Where the edition is seen (editions.md §5); null where it is not known. A private one: the way of viewing (§5.1). */
    public function siteUrlOf(array $row): ?string
    {
        if (self::isPrivate($row)) {
            return $this->viewUrlOf($row);
        }
        $folder = $this->folderOf($row);
        if ($folder !== null) {
            // At its own address where the server says one (§14.11), else in its folder of the site.
            return $this->hostUrlOf($folder) ?? ($this->siteUrl === null ? null : rtrim($this->siteUrl, '/') . '/' . $folder . '/');
        }
        return match ($row['state']) {
            'live' => $this->siteUrl,
            'past' => $this->siteUrl === null ? null : rtrim($this->siteUrl, '/') . '/' . $row['archive_path'] . '/',
            default => $this->previewUrl === null ? null : rtrim($this->previewUrl, '/') . '/' . $row['id'] . '/',
        };
    }

    // ------------------------------------------------------------ each at an address of its own (editions.md §14.11)

    /**
     * WGE_EDITION_URL's form (§14.11.1): http(s), "{folder}" as the whole first name of the host, the
     * rest of the host lower-case names of letters, digits and hyphens, a port at most, and the path
     * "/" alone (no one's name before "@", no query, no "#"). A folder's name (FOLDER) is a name a
     * host may have, so the address made is one.
     */
    private const EDITION_URL = '#^https?://\{folder\}((?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)(?::([0-9]{1,5}))?/$#D';

    /** Whether $url may be WGE_EDITION_URL (§14.11.1): its last name not digits alone (never an IP address). */
    public static function validEditionUrl(mixed $url): bool
    {
        if (!is_string($url) || preg_match(self::EDITION_URL, $url, $m) !== 1) {
            return false;
        }
        $labels = explode('.', $m[1]);
        // Nor 0x… (a browser reads a host ending so as an IP address too).
        if (preg_match('/^(?:[0-9]+|0x[0-9a-f]*)$/D', (string) end($labels)) === 1) {
            return false;
        }
        return !isset($m[2]) || $m[2] === '' || ((int) $m[2] >= 1 && (int) $m[2] <= 65535);
    }

    /**
     * The host of an http(s) address, lower case, its last "." left off, without its port (a cookie is
     * the host's whatever the port); null when none.
     */
    public static function hostOf(?string $url): ?string
    {
        $parts = $url === null ? false : parse_url($url);
        $host = is_array($parts) && isset($parts['host']) ? rtrim(strtolower($parts['host']), '.') : '';
        return $host === '' ? null : $host;
    }

    /** WGE_EDITION_URL, or null: the editions in folders are then seen in their folders of the site (as before §14.11). */
    public function editionUrl(): ?string
    {
        return $this->editionUrl;
    }

    /** WGE_SITE_URL: the site's top, or null. */
    public function rootUrl(): ?string
    {
        return $this->siteUrl;
    }

    /**
     * What the host WGE_EDITION_URL makes of $folder would be the same as (§14.11.1 5): the setting
     * whose host it is (WGE_SITE_URL, WGE_PREVIEW_URL, WGE_VIEW_ORIGIN, WGE_VIEW_LINK), or "length"
     * when it is longer than a host may be. Null when it is free, and always without WGE_EDITION_URL.
     */
    public function folderHostTaken(string $folder): ?string
    {
        if ($this->editionUrl === null) {
            return null;
        }
        $host = self::hostOf(str_replace('{folder}', $folder, $this->editionUrl));
        if ($host === null || strlen($host) > 253) {
            return 'length';
        }
        foreach ($this->otherHosts as $name => $other) {
            if ($other === $host) {
                return (string) $name;
            }
        }
        return null;
    }

    /** The host WGE_EDITION_URL makes of $folder (said with the refusal folder-host); null without one. */
    public function hostFor(string $folder): ?string
    {
        return $this->editionUrl === null ? null : self::hostOf(str_replace('{folder}', $folder, $this->editionUrl));
    }

    /**
     * Where the edition kept in $folder is seen at an address of its own (§14.11.2): WGE_EDITION_URL
     * with $folder for {folder}. Made of the setting checked when the server started and a folder's
     * name (validFolder) alone, never of what a request says. Null without WGE_EDITION_URL, and for a
     * folder whose host is another's (folderHostTaken): it is then seen in its folder of the site.
     */
    public function hostUrlOf(string $folder): ?string
    {
        if ($this->editionUrl === null || !self::validFolder($folder) || $this->folderHostTaken($folder) !== null) {
            return null;
        }
        return str_replace('{folder}', $folder, $this->editionUrl);
    }

    /**
     * The addresses the edition $row's pages give the other years at (Site::withOuter's $absolute,
     * §14.11.3): by the first folder of an address from the root, the absolute address that takes
     * the place of "/<first>". An edition in a folder at an address of its own: every other year's
     * (their own addresses, else under WGE_SITE_URL); any other: the other editions' own addresses
     * alone (the rest are reached in the site as before). None without WGE_EDITION_URL.
     *
     * @return array<string, string>
     */
    public function outerUrls(array $row): array
    {
        if ($this->editionUrl === null) {
            return [];
        }
        $folder = $this->folderOf($row);
        $root = $this->siteUrl === null ? null : rtrim($this->siteUrl, '/');
        $away = $folder !== null && $this->hostUrlOf($folder) !== null && $root !== null;
        $out = [];
        foreach ($this->all() as $other) {
            if ($other['id'] === ($row['id'] ?? null)) {
                continue;
            }
            $first = $other['folder'] ?? ($other['state'] === 'past' && $other['archive_path'] !== null ? explode('/', $other['archive_path'])[0] : null);
            if ($first === null || isset($out[$first])) {
                continue;
            }
            $own = $other['folder'] !== null ? $this->hostUrlOf($other['folder']) : null;
            if ($own !== null) {
                $out[$first] = rtrim($own, '/');
            } elseif ($away) {
                $out[$first] = $root . '/' . $first;
            }
        }
        // The old folders of the editions renamed that still send on (edition-rename.md §4.3): seen under
        // the site's top, as a past one at the root's way is; their pages send on to the new places.
        if ($away) {
            foreach ($this->renamedFirsts() as $first) {
                $out[$first] ??= $root . '/' . $first;
            }
        }
        return $out;
    }

    /** What ping says of the edition (editions.md §6). */
    public static function said(array $row): array
    {
        return ['id' => $row['id'], 'label' => $row['label'], 'state' => $row['state']];
    }

    /**
     * The editions in brief, as all who are signed in on a server on its own are told them, to choose the
     * one to edit (GET /api/editions/brief, edition-switcher.md §4): what ping says of each, how it is
     * shown, and its folder where it is kept in one (whether a past one may be edited, §14.3). Nothing
     * else of the admins' list: no key, address, ticket's way, old ids or folders, nor switch.
     *
     * @param list<array<string, mixed>> $rows all()'s
     * @return list<array{id: string, label: string, state: string, visibility: string, folder?: string}>
     */
    public static function brief(array $rows): array
    {
        return array_map(static fn (array $row): array => self::said($row) + ['visibility' => self::visibilityOf($row)]
            + (is_string($row['folder'] ?? null) ? ['folder' => $row['folder']] : []), $rows);
    }

    /**
     * What GET /api/editions says of each: when it was made, when a switch or its undo last changed its
     * state (editions.md §6), and how it is shown (§5.1). A private one has no url: it is seen only
     * with a ticket, at viewUrl.
     */
    public function described(): array
    {
        return array_map(fn (array $row): array => $this->describedOne($row), $this->all());
    }

    /** As described() says the edition. */
    public function describedOne(array $row): array
    {
        $private = self::isPrivate($row);
        $renamedFrom = $this->renamedFrom($row['id']);
        return self::said($row) + ['url' => $private ? null : $this->siteUrlOf($row), 'createdAt' => $row['created_at'], 'switchedAt' => $row['switched_at']] + ($row['state'] === 'past' ? ['archivePath' => $row['archive_path']] : [])
            + ['visibility' => self::visibilityOf($row)] + ($private ? ['viewUrl' => $this->viewUrlOf($row)] : [])
            // Its folder, only where it is kept in one (§14.14): the list is as before without.
            + (($row['folder'] ?? null) !== null ? ['folder' => $row['folder']] : [])
            // Its old ids still sent on to it (edition-rename.md §3.3), only where there are any: a
            // server that never renamed one (a front's, always) lists them as before.
            + ($renamedFrom !== [] ? ['renamedFrom' => $renamedFrom] : [])
            // And the old folders of the site still sending on to its folder (§4.3), likewise.
            + (($folders = $this->folderRenamedFrom(self::stubKeyOf($row))) !== [] ? ['folderRenamedFrom' => $folders] : [])
            + ($this->keysSaid ? ['key' => self::keyOf($row)] : []);
    }

    /**
     * The last switch as GET /api/editions says it (editions.md §6): what a front reads again when the
     * answer of a switch did not reach it. Null when there was none.
     *
     * The moves to folders and the switches between folders say their kind and folder too (§14.14).
     *
     * @return array{n: int, from: string, to: string, archivePath: string, at: int, undone: bool, undoneAt: int|null, kind?: string, folder?: string|null}|null
     */
    public function lastSwitchSaid(): ?array
    {
        $last = $this->lastSwitch();
        if ($last === null) {
            return null;
        }
        $kind = $last['record']['kind'] ?? null;
        return ['n' => $last['n'], 'from' => $last['from'], 'to' => $last['to'], 'archivePath' => $last['archive_path'], 'at' => $last['at'], 'undone' => $last['undone_at'] !== null, 'undoneAt' => $last['undone_at']]
            + (is_string($kind) ? ['kind' => $kind, 'folder' => is_string($last['record']['folder'] ?? null) ? $last['record']['folder'] : null] : []);
    }

    /** WGE_DATA, where the editions' folders and the server's own are. */
    public function dataDir(): string
    {
        return $this->dataDir;
    }

    /**
     * Takes an edition being prepared off the ledger (editions.md §8.1): its folders were moved away
     * by the caller. False when it is no longer there as one being prepared.
     */
    public function forget(string $id): bool
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $q = $this->db->prepare("DELETE FROM editions WHERE id = ? AND state = 'preparing' AND dir != '.'");
            $q->execute([$id]);
            if ($q->rowCount() !== 1) {
                $this->db->exec('ROLLBACK');
                return false;
            }
            $this->setVisibility($id, null);
            // Its old ids no longer send on (edition-rename.md §3.3): an edition made later with its id
            // is never reached by them.
            if ($this->renamesExist()) {
                $this->db->prepare('DELETE FROM ' . self::RENAMES . ' WHERE new_id = ?')->execute([$id]);
            }
            $this->db->exec('COMMIT');
            return true;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The edition's settings as the environment gives them for the first one: a getter of each
     * key of SETTINGS, "" for none. For another edition, from its site.json; a string says what is
     * wrong with that file (the edition alone is then not served, editions.md §4).
     *
     * @param \Closure(string): string $env the environment, by name
     * @return (\Closure(string): string)|string
     */
    public function settingsOf(array $row, \Closure $env): \Closure|string
    {
        if (self::isFirst($row)) {
            return static fn (string $key): string => trim($env(self::SETTINGS[$key]));
        }
        $read = self::readSettings($this->dataOf($row) . '/' . self::SETTINGS_FILE);
        if (is_string($read)) {
            return $read;
        }
        return static fn (string $key): string => $read[$key] ?? '';
    }

    /**
     * An edition's site.json: an object of the keys of SETTINGS, each a string (editions.md §4).
     * A string says what is wrong.
     *
     * @return array<string, string>|string
     */
    public static function readSettings(string $file): array|string
    {
        if (!is_file($file)) {
            return self::SETTINGS_FILE . ' is missing';
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::SETTINGS_FILE . ' is not JSON';
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return self::SETTINGS_FILE . ' is not a JSON object';
        }
        $out = [];
        foreach ($value as $key => $v) {
            if (!array_key_exists($key, self::SETTINGS)) {
                return self::SETTINGS_FILE . ": {$key} is not known";
            }
            if (!is_string($v)) {
                return self::SETTINGS_FILE . ": {$key} must be a string";
            }
            $out[$key] = trim($v);
        }
        return $out;
    }

    /**
     * The site's settings read and checked as WGE_SITE_* always were (site.md, i18n.md §1, blog.md):
     * the same rules for the environment and for an edition's site.json. $get gives each key of
     * SETTINGS ("" for none); $nameOf names a key in what is wrong (the environment's name, or the
     * file's key). A string says what is wrong.
     *
     * @param \Closure(string): string $get
     * @param \Closure(string): string $nameOf
     * @param string|null $key set to the key of SETTINGS that is wrong (the first one named), when one is
     * @param bool $unused whether the values the kind of site does not use now are checked too (where
     *  the screen writes them, site-settings.md §3): the languages, the names in each and the share
     *  without a name. They are used as soon as the operator gives a name or languages, and a site
     *  whose settings are wrong is not served then.
     * @return array{blogTitle: string, siteName: string, langs: list<string>|null, names: array<string, string>, share: array<string, string>, google: array{verification?: string, analytics?: string, tagManager?: string}}|string
     */
    public static function checkSettings(\Closure $get, \Closure $nameOf, ?string &$key = null, bool $unused = false): array|string
    {
        $blogTitle = $get('blogTitle');
        if ($blogTitle !== '' && (mb_strlen($blogTitle) > 120 || preg_match('/[\x00-\x1f\x7f]/', $blogTitle) === 1)) {
            $key = 'blogTitle';
            return $nameOf('blogTitle') . ' must be one line of 120 characters or fewer';
        }
        $siteName = $get('name');
        if ($siteName !== '' && !Site::validName($siteName)) {
            $key = 'name';
            return $nameOf('name') . ' must be one line of 120 characters or fewer';
        }
        if ($unused) {
            $refused = self::unusedRefusal($get, $nameOf, $key);
            if ($refused !== null) {
                return $refused;
            }
        }
        // Pages in two languages (i18n.md §1): a site's only; anything but ja and en is refused.
        $siteLangs = $siteName === '' ? '' : $get('langs');
        $langs = $siteLangs === '' ? null : Site::parseLangs($siteLangs);
        if ($siteLangs !== '' && $langs === null) {
            $key = 'langs';
            return $nameOf('langs') . ' must be ja,en or en,ja (the main language first)';
        }
        $names = Site::parseNames($langs, static fn (string $lang): string => $get('name' . ucfirst($lang)));
        if (is_string($names)) {
            $key = $langs !== null && $langs[0] === 'en' ? 'nameJa' : 'nameEn';
            return $nameOf('nameEn') . ', ' . $nameOf('nameJa') . ': ' . $names;
        }
        $share = $siteName === '' ? [] : Site::parseShare($get('icon'), $get('image'), $get('pageType'));
        if (is_string($share)) {
            $key = self::shareKey($get);
            return $nameOf('icon') . ', ' . $nameOf('image') . ', ' . $nameOf('pageType') . ': ' . $share;
        }
        // Search Console's token and Google Analytics' measurement ID (analytics.md): any kind of
        // site's, written only where the pages are for everyone (Api).
        $google = [];
        $verification = $get('verification');
        if ($verification !== '') {
            if (!Site::validVerification($verification)) {
                $key = 'verification';
                return $nameOf('verification') . ' must be the content of Search Console\'s google-site-verification tag: 43 letters, digits, "-" and "_"';
            }
            $google['verification'] = $verification;
        }
        $analytics = $get('analytics');
        if ($analytics !== '') {
            if (!Site::validMeasurementId($analytics)) {
                $key = 'analytics';
                return $nameOf('analytics') . ' must be a Google Analytics measurement ID: G- and 4 to 20 capital letters and digits';
            }
            $google['analytics'] = $analytics;
        }
        // Google Tag Manager's container ID (tag-manager.md): as Google Analytics', and never with it.
        $tagManager = $get('tagManager');
        if ($tagManager !== '') {
            if (!Site::validContainerId($tagManager)) {
                $key = 'tagManager';
                return $nameOf('tagManager') . ' must be a Google Tag Manager container ID: GTM- and 4 to 20 capital letters and digits';
            }
            // Both would start Google's queue twice, and count each view twice where the container has
            // Google Analytics too: one or the other (tag-manager.md §4).
            if ($analytics !== '') {
                $key = 'tagManager';
                return $nameOf('tagManager') . ' and ' . $nameOf('analytics') . ' cannot both be set: leave the measurement ID empty, and set Google Analytics up in the container';
            }
            $google['tagManager'] = $tagManager;
        }
        return ['blogTitle' => $blogTitle, 'siteName' => $siteName, 'langs' => $langs, 'names' => $names, 'share' => $share, 'google' => $google];
    }

    /**
     * What is wrong with a value the kind of site may not use now (checkSettings' $unused): the
     * languages, a name in either language (the main one's too: the languages may change), and the
     * share. Null when nothing is.
     */
    private static function unusedRefusal(\Closure $get, \Closure $nameOf, ?string &$key): ?string
    {
        $siteLangs = $get('langs');
        if ($siteLangs !== '' && Site::parseLangs($siteLangs) === null) {
            $key = 'langs';
            return $nameOf('langs') . ' must be ja,en or en,ja (the main language first)';
        }
        foreach (['nameEn', 'nameJa'] as $k) {
            if ($get($k) !== '' && !Site::validName($get($k))) {
                $key = $k;
                return $nameOf($k) . ' must be one line of 120 characters or fewer';
            }
        }
        $share = Site::parseShare($get('icon'), $get('image'), $get('pageType'));
        if (is_string($share)) {
            $key = self::shareKey($get);
            return $nameOf('icon') . ', ' . $nameOf('image') . ', ' . $nameOf('pageType') . ': ' . $share;
        }
        return null;
    }

    /** Which of the icon, the share picture and the page type is wrong: the first that fails alone. */
    private static function shareKey(\Closure $get): string
    {
        foreach (['icon', 'image', 'pageType'] as $key) {
            if (is_string(Site::parseShare($key === 'icon' ? $get('icon') : '', $key === 'image' ? $get('image') : '', $key === 'pageType' ? $get('pageType') : ''))) {
                return $key;
            }
        }
        return 'icon';
    }

    /**
     * Makes an edition (editions.md §8): its folder, its site.json, its database and the folder it is
     * written to. Without the ledger, $first names the edition that is WGE_DATA itself (live), and the
     * ledger is made. $site sets the new edition's settings over those of the live one; $filesFrom
     * copies theme.json, types.json and plugins/ from that edition. With $copy (and the $copier), it
     * is made as a copy of the edition $copy.from names: its settings start from that one's, and its
     * pages, parts, things, design and pictures are copied as $copy says (EditionCopy); with $dryRun,
     * nothing is made, and the answer says what would be copied. Returns [status, body] as the API
     * answers. $fromKey: what the screen was given with the edition it copies from ($copy.from or
     * $filesFrom; keyOf, edition-rename.md §8.2): another edition with that id now is refused (409
     * edition-changed), checked where its row is read again under the server's lock. Null (a front, the
     * command line): as before.
     *
     * @param \Closure(string): string $env the environment, by name
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function create(mixed $input, \Closure $env, ?EditionCopy $copier = null, ?string $fromKey = null): array
    {
        // One at a time (the command line's and the front's): two made with one id never both pass
        // the checks, and one that fails never takes away the folder another made.
        $handle = @fopen($this->dataDir . '/.editions-create.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return [500, ['ok' => false, 'reason' => 'storage']];
        }
        try {
            return $this->createLocked($input, $env, $copier, $fromKey);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function createLocked(mixed $input, \Closure $env, ?EditionCopy $copier, ?string $fromKey): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $dryRun = $input['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.boolean', ['name' => 'dryRun'])]];
        }
        // Made as a copy of another (editions.md §8): what to copy, read first.
        $spec = null;
        if (array_key_exists('copy', $input)) {
            if ($copier === null) {
                return [422, ['ok' => false, 'reason' => 'edition-copy', 'key' => 'copy', 'message' => Words::say('editions.create.copy-off')]];
            }
            [$spec, $refused] = EditionCopy::spec($input['copy']);
            if ($refused !== null) {
                return $refused;
            }
            if (array_key_exists('filesFrom', $input)) {
                return [422, ['ok' => false, 'reason' => 'edition-copy', 'key' => 'filesFrom', 'message' => Words::say('editions.create.files-from')]];
            }
        }
        if ($dryRun && $spec === null) {
            return [422, ['ok' => false, 'reason' => 'edition-copy', 'key' => 'dryRun', 'message' => Words::say('editions.create.dry-run')]];
        }
        // A look at what would be copied needs no id nor name tag yet.
        $id = $input['id'] ?? null;
        $label = $input['label'] ?? null;
        if (!$dryRun && !self::validId($id)) {
            return [422, ['ok' => false, 'reason' => 'edition-id', 'message' => Words::say('editions.create.id-form')]];
        }
        if (!$dryRun && !self::validLabel($label)) {
            return [422, ['ok' => false, 'reason' => 'edition-label', 'message' => Words::say('editions.label-form', ['max' => self::MAX_LABEL])]];
        }
        $first = null;
        if (!$this->exist()) {
            $first = $input['first'] ?? null;
            if (!is_array($first) || !self::validId($first['id'] ?? null) || !self::validLabel($first['label'] ?? null)) {
                return [422, ['ok' => false, 'reason' => 'first-needed', 'message' => Words::say('editions.create.first-needed')]];
            }
            if (!$dryRun && $first['id'] === $id) {
                return [409, ['ok' => false, 'reason' => 'edition-exists']];
            }
        } elseif (!$dryRun && $this->find($id) !== null) {
            return [409, ['ok' => false, 'reason' => 'edition-exists']];
        } elseif (!$dryRun && ($by = $this->renamedTo($id)) !== null) {
            // An old id still sent on to the edition renamed (edition-rename.md §3.3): free once that ends.
            return [409, ['ok' => false, 'reason' => 'edition-id-renamed', 'id' => $by, 'message' => self::renamedRefusal($id, $this->find($by)['label'] ?? $by)]];
        }
        $dir = $this->dataDir . '/editions/' . $id;
        if (!$dryRun && is_dir($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            // The data folder of an edition renamed since (its folder never moves, edition-rename.md §3.2).
            foreach ($this->all() as $row) {
                if ($row['dir'] === 'editions/' . $id) {
                    return [409, ['ok' => false, 'reason' => 'edition-folder', 'by' => ['id' => $row['id'], 'label' => $row['label']], 'message' => Words::say('editions.create.folder-by', ['id' => $id, 'label' => $row['label'], 'by' => $row['id']])]];
                }
            }
            return [409, ['ok' => false, 'reason' => 'edition-folder', 'message' => Words::say('editions.create.folder-left', ['id' => $id])]];
        }
        $live = $this->live() ?? ['id' => $first['id'] ?? '', 'label' => $first['label'] ?? '', 'state' => 'live', 'dir' => '.', 'archive_path' => null, 'created_at' => 0, 'switched_at' => null];
        // The edition copied: one of the ledger, or the site as it is when the ledger is made now.
        $source = null;
        if ($spec !== null) {
            $source = $this->find($spec['from']) ?? ($first !== null && $first['id'] === $spec['from'] ? $live : null);
            if ($source === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown', 'key' => 'copy.from']];
            }
        }
        // The new edition's settings: the live one's (a copy's: the edition copied's), with those
        // given over them, checked as the environment's are.
        $base = $this->settingsOf($source ?? $live, $env);
        if (is_string($base)) {
            if ($source !== null) {
                return [409, ['ok' => false, 'reason' => 'copy-source', 'message' => Words::say('editions.create.source-settings', ['detail' => $base])]];
            }
            $base = static fn (string $key): string => '';
        }
        $given = $input['site'] ?? [];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => Words::say('editions.input.object', ['name' => 'site'])]];
        }
        $settings = [];
        foreach (array_keys(self::SETTINGS) as $key) {
            $value = array_key_exists($key, $given) ? $given[$key] : $base($key);
            if (!is_string($value)) {
                return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => Words::say('editions.input.string', ['name' => 'site.' . $key])]];
            }
            if (trim($value) !== '') {
                $settings[$key] = trim($value);
            }
        }
        foreach (array_keys($given) as $key) {
            if (!array_key_exists($key, self::SETTINGS)) {
                return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => Words::say('editions.input.unknown', ['name' => 'site.' . $key])]];
            }
        }
        $checked = self::checkSettings(static fn (string $key): string => $settings[$key] ?? '', static fn (string $key): string => 'site.' . $key);
        if (is_string($checked)) {
            return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => $checked]];
        }
        $from = null;
        if (array_key_exists('filesFrom', $input)) {
            $fromId = $input['filesFrom'];
            $from = is_string($fromId) ? ($this->find($fromId) ?? ($first !== null && $first['id'] === $fromId ? $live : null)) : null;
            if ($from === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
        }
        if ($spec === null) {
            if ($from === null || $fromKey === null || !$this->exist()) {
                return $this->make($id, $label, $first, $settings, $from, null, null);
            }
            // Its files taken from the edition the screen named by its key (edition-rename.md §8.2): its
            // row read again under the server's lock, shared, held while they are copied, so that no
            // rename gives its id to another meanwhile (one holds the lock alone).
            $lock = $this->lockShared();
            if ($lock === null) {
                return [409, ['ok' => false, 'reason' => 'busy', 'message' => self::busy()]];
            }
            try {
                $from = $this->find($from['id']);
                if ($from === null) {
                    return [404, ['ok' => false, 'reason' => 'edition-unknown']];
                }
                return self::changed($fromKey, $from) ? self::changedRefusal() : $this->make($id, $label, $first, $settings, $from, null, null);
            } finally {
                $this->unlock($lock);
            }
        }
        // A copy: under the server's lock, shared, so that no switch nor taking one off moves the
        // edition copied meanwhile (editions.md §6); its row read again under it. A look takes none.
        $lock = null;
        try {
            if (!$dryRun) {
                $lock = $this->lockShared();
                if ($lock === null) {
                    return [409, ['ok' => false, 'reason' => 'busy', 'message' => self::busy()]];
                }
                if ($this->exist()) {
                    $source = $this->find($source['id']);
                    if ($source === null) {
                        return [404, ['ok' => false, 'reason' => 'edition-unknown', 'key' => 'copy.from']];
                    }
                }
            }
            // The one the screen chose, by its key (edition-rename.md §8.2): read again under the lock
            // above (a look, as it reads).
            if ($this->exist() && self::changed($fromKey, $source)) {
                return self::changedRefusal();
            }
            [$refused, $plan] = $copier->plan($source, $checked, $spec);
            if ($refused !== null) {
                return $refused;
            }
            if ($dryRun) {
                return [200, ['ok' => true, 'dryRun' => true, 'plan' => $plan['said']]];
            }
            // A copy of a private edition starts private: its pictures are never copied where they are served (§5.1).
            return $this->make($id, $label, $first, $settings, $spec['look'] ? $source : null, $plan, $copier, self::isPrivate($source));
        } finally {
            if ($lock !== null) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * Makes the edition: the folder, the settings, the operator's files (from $from), the database,
     * and with $plan what is copied into it (EditionCopy::apply); the ledger last, so a failure before
     * leaves no edition (its folder is taken away again, only when this made it, and so is the folder
     * it is written to, or else the pictures copied into it).
     *
     * @param array<string, string> $settings
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function make(string $id, string $label, ?array $first, array $settings, ?array $from, ?array $plan, ?EditionCopy $copier, bool $private = false): array
    {
        $dir = $this->dataDir . '/editions/' . $id;
        if ($this->testHook !== null) {
            ($this->testHook)('create');
        }
        $made = false;
        if (!is_dir($dir)) {
            if (!is_dir(dirname($dir))) {
                @mkdir(dirname($dir), 0775, true);
            }
            if (!@mkdir($dir, 0775)) {
                return [409, ['ok' => false, 'reason' => 'edition-exists']];
            }
            $made = true;
        }
        $now = ($this->now)();
        $row = ['id' => $id, 'label' => $label, 'state' => 'preparing', 'dir' => 'editions/' . $id, 'archive_path' => null, 'created_at' => $now, 'switched_at' => null, 'visibility_set' => $private ? 'private' : null, 'visibility_since' => null, 'visibility_written' => []];
        $site = $this->siteDirOf($row);
        $siteMade = false;
        $copied = [];
        // Whether this holds a transaction open, to take back: PDO does not know of one begun by exec() on PHP 8.3.
        $open = false;
        try {
            file_put_contents($dir . '/' . self::SETTINGS_FILE, json_encode((object) $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            if ($from !== null) {
                $source = $this->dataOf($from);
                foreach (self::FILES as $file) {
                    if (is_file($source . '/' . $file)) {
                        copy($source . '/' . $file, $dir . '/' . $file);
                    }
                }
                if (is_dir($source . '/plugins')) {
                    self::copyTree($source . '/plugins', $dir . '/plugins');
                }
            }
            $db = Db::open($dir, null, null);
            unset($db);
            if ($plan !== null) {
                // Its pictures are where it is written: that folder is made first (WGE_PREVIEW_DIR may be apart).
                if (!is_dir($site)) {
                    if (!@mkdir($site, 0775, true)) {
                        throw new \RuntimeException('cannot make the folder it is written to');
                    }
                    $siteMade = true;
                }
                $copier->apply($plan, $row, $copied);
            }
            // The write lock first (operations.md §8.2.2): makeTable reads when the table is there, and a
            // transaction that read first would not wait for another's write.
            $this->db->exec('BEGIN IMMEDIATE');
            $open = true;
            $this->makeTable();
            if ($first !== null) {
                $this->db->prepare("INSERT INTO editions (id, label, state, dir, archive_path, created_at, switched_at) VALUES (?, ?, 'live', '.', NULL, ?, NULL)")
                    ->execute([$first['id'], $first['label'], $now]);
            }
            $this->db->prepare("INSERT INTO editions (id, label, state, dir, archive_path, created_at, switched_at) VALUES (?, ?, 'preparing', ?, NULL, ?, NULL)")
                ->execute([$id, $label, 'editions/' . $id, $now]);
            // Its id checked again, now that this holds the database's write lock: a rename (under the
            // server's lock, which a creation does not hold) may have made it an old id sent on since it was
            // first checked (edition-rename.md §8.2, the review of #367). Made then, the table's rule breaks.
            if ($this->renamedTo($id) !== null) {
                throw new EditionIdTaken('edition-id-renamed');
            }
            if ($private) {
                $this->setVisibility($id, 'private');
            }
            $this->db->exec('COMMIT');
            $open = false;
        } catch (\Throwable $e) {
            if ($open) {
                // Where the engine has taken it back already (a full disk, an error of the disk), there is
                // nothing to take back; what was made is still cleared away below.
                try {
                    $this->db->exec('ROLLBACK');
                } catch (\PDOException) {
                }
            }
            if ($siteMade) {
                self::removeTree($site);
            } else {
                foreach (array_reverse($copied) as [$kind, $path]) {
                    $kind === 'dir' ? @rmdir($path) : @unlink($path);
                }
            }
            if ($made) {
                self::removeTree($dir);
            }
            // Taken meanwhile by a rename: an old id sent on, or another edition's id now (its row there).
            $taken = $e instanceof EditionIdTaken ? $e->getMessage() : ($e instanceof \PDOException && str_starts_with((string) $e->getCode(), '23') && $this->find($id) !== null ? 'edition-exists' : null);
            if ($taken === 'edition-id-renamed') {
                $by = (string) $this->renamedTo($id);
                return [409, ['ok' => false, 'reason' => 'edition-id-renamed', 'id' => $by, 'message' => self::renamedRefusal($id, $this->find($by)['label'] ?? $by)]];
            }
            if ($taken === 'edition-exists') {
                return [409, ['ok' => false, 'reason' => 'edition-exists']];
            }
            error_log('wge: cannot make the edition ' . $id . ': ' . $e->getMessage());
            // The answer says a database server's error by its number alone (Db::errorShown); the log has it whole.
            return [500, ['ok' => false, 'reason' => 'storage'] + ($plan !== null ? ['message' => Words::say('editions.create.failed', ['detail' => Db::errorShown($e)])] : [])];
        }
        $row = $this->find($id);
        if (!is_dir($site)) {
            mkdir($site, 0775, true);
        }
        return [200, ['ok' => true, 'edition' => self::said($row) + ['url' => self::isPrivate($row) ? null : $this->siteUrlOf($row), 'createdAt' => $row['created_at']] + ($private ? ['visibility' => 'private', 'viewUrl' => $this->viewUrlOf($row)] : []) + ($this->keysSaid ? ['key' => self::keyOf($row)] : []), 'editions' => $this->described()] + ($plan !== null ? ['copied' => $plan['said']] : [])];
    }

    private function makeTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS editions (
            id TEXT PRIMARY KEY,
            label TEXT NOT NULL,
            state TEXT NOT NULL CHECK (state IN ('live', 'preparing', 'past')),
            dir TEXT NOT NULL UNIQUE,
            archive_path TEXT UNIQUE,
            created_at INTEGER NOT NULL,
            switched_at INTEGER
        )");
        // One live edition at most, kept by the database (editions.md §3).
        $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS editions_one_live ON editions (state) WHERE state = 'live'");
    }

    // ------------------------------------------------------------ renaming (edition-rename.md §3)

    /**
     * The old ids still sent on to the editions renamed (edition-rename.md §3.3): a server's table,
     * made by the first rename that keeps its old id sending on, so a server that never renames one
     * keeps its database as it was. Old id => the edition's id now.
     */
    public const RENAMES = 'edition_renames';

    /** Whether the table of the old ids sent on is there. */
    public function renamesExist(): bool
    {
        return $this->tableThere(self::RENAMES);
    }

    /**
     * The old ids sent on, each to its edition's id now. (An id of digits alone is a key PHP keeps as a
     * number: read the keys back as strings.)
     *
     * @return array<string, string>
     */
    public function renames(): array
    {
        if (!$this->renamesExist()) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT old_id, new_id FROM ' . self::RENAMES . ' ORDER BY old_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['old_id']] = (string) $r['new_id'];
        }
        return $out;
    }

    /** The id now of the edition the old id $old is sent on to, or null where it is sent on to none. */
    public function renamedTo(string $old): ?string
    {
        if (!$this->renamesExist()) {
            return null;
        }
        $q = $this->db->prepare('SELECT new_id FROM ' . self::RENAMES . ' WHERE old_id = ?');
        $q->execute([$old]);
        $to = $q->fetchColumn();
        return is_string($to) && self::validId($to) ? $to : null;
    }

    /** @return list<string> the old ids sent on to the edition $id, by name */
    public function renamedFrom(string $id): array
    {
        return array_map('strval', array_keys(array_filter($this->renames(), static fn (string $to): bool => $to === $id)));
    }

    /**
     * What tells an edition from any other, now and before (edition-rename.md §3.4): the time its row
     * was made with the folder of its data, neither of which a rename changes. The time alone is not
     * enough: the site at the root and the edition made with the ledger have the same one. The folder
     * is said by a part of its hash, never by its name. An editor's page keeps it from when it was
     * opened and sends it with each write under /e/<id>/: another edition with that id now refuses it.
     */
    public static function keyOf(array $row): string
    {
        return $row['created_at'] . '-' . substr(hash('sha256', (string) $row['dir']), 0, 12);
    }

    /**
     * Whether a write that names the edition by its id came from a screen opened for another one
     * (edition-rename.md §3.4, §8.2: the review of #367): $key is what that screen was given with the
     * edition (the list's row, ping), $row the edition with the id now, read under the server's lock
     * where the write holds it. Null: none given (the command line, a front, a screen before it): as before.
     */
    public static function changed(?string $key, array $row): bool
    {
        return $key !== null && self::keyOf($row) !== $key;
    }

    /** What a refusal says while the server's lock is held (a switch, a change of how one is shown, taking one off, or a save, cron or --rebuild writing), in the language of the request. */
    public static function busy(): string
    {
        return Words::say('editions.busy');
    }

    /** A write refused for changed(): nothing was done. @return array{0: int, 1: array<string, mixed>} */
    public static function changedRefusal(): array
    {
        return [409, ['ok' => false, 'reason' => 'edition-changed', 'message' => Words::say('editions.changed')]];
    }

    /**
     * The ledger after the edition $from is renamed $to with the name tag $label (edition-rename.md
     * §3.2), in one transaction: its row, and its id in the tables that name it (how it is shown, its
     * folder, the page at the site's top, the record of switches: so the last switch is still taken
     * back). Its data folder stays where it is. The old ids sent on to it go on to $to (never through
     * $from: a → b → c sends a to c); one that is $to again is no longer sent on (c → a). With
     * $redirect, $from is sent on to $to from now on. The record of each switch and the audit keep what
     * they said then. $also runs in the same transaction, after the rows name it $to (a rename of its
     * public folder, edition-rename.md §4.2 8: its folder, the pages put, the page at the site's top).
     */
    public function recordRename(string $from, string $to, string $label, bool $redirect, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $q = $this->db->prepare('UPDATE editions SET id = ?, label = ? WHERE id = ?');
            $q->execute([$to, $label, $from]);
            if ($q->rowCount() !== 1) {
                throw new \RuntimeException('no edition ' . $from . ' to rename');
            }
            if ($to !== $from) {
                foreach ([[self::VISIBILITY_TABLE, 'id'], [self::FOLDERS, 'id'], ['top_page', 'id'], [self::SWITCHES, 'from_id'], [self::SWITCHES, 'to_id']] as [$table, $column]) {
                    if ($this->tableThere($table)) {
                        $this->db->prepare("UPDATE {$table} SET {$column} = ? WHERE {$column} = ?")->execute([$to, $from]);
                    }
                }
                if ($this->renamesExist()) {
                    $this->db->prepare('DELETE FROM ' . self::RENAMES . ' WHERE old_id = ?')->execute([$to]);
                    $this->db->prepare('UPDATE ' . self::RENAMES . ' SET new_id = ? WHERE new_id = ?')->execute([$to, $from]);
                }
                if ($redirect) {
                    $this->db->exec('CREATE TABLE IF NOT EXISTS edition_renames (
                        old_id TEXT PRIMARY KEY,
                        new_id TEXT NOT NULL,
                        at INTEGER NOT NULL
                    )');
                    $this->db->prepare('DELETE FROM ' . self::RENAMES . ' WHERE old_id = ?')->execute([$from]);
                    $this->db->prepare('INSERT INTO ' . self::RENAMES . ' (old_id, new_id, at) VALUES (?, ?, ?)')->execute([$from, $to, $now]);
                }
            }
            if ($also !== null) {
                $also();
            }
            $this->checkRenames($to, $to === $from ? null : $from);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Stops sending the old id $old on to the edition $id (edition-rename.md §3.3, 転送をやめる): it
     * may then be any edition's id. False when $old is not sent on to $id.
     */
    public function dropRename(string $old, string $id): bool
    {
        if (!$this->renamesExist()) {
            return false;
        }
        $q = $this->db->prepare('DELETE FROM ' . self::RENAMES . ' WHERE old_id = ? AND new_id = ?');
        $q->execute([$old, $id]);
        return $q->rowCount() === 1;
    }

    /** What the refusal of an id sent on to another edition says. */
    public static function renamedRefusal(string $id, string $label): string
    {
        return Words::say('editions.id-redirects', ['id' => $id, 'label' => $label]);
    }

    /**
     * The ledger as a rename leaves it, or a throw (in the caller's transaction): $to is there, $from
     * (when it changed) no longer; every old id sent on goes to an edition there, and none is an
     * edition's id.
     */
    private function checkRenames(string $to, ?string $from): void
    {
        $ids = array_map('strval', $this->db->query('SELECT id FROM editions')->fetchAll(PDO::FETCH_COLUMN));
        if (!in_array($to, $ids, true) || ($from !== null && in_array($from, $ids, true))) {
            throw new \RuntimeException('the ledger did not change as asked');
        }
        foreach ($this->renames() as $old => $new) {
            $old = (string) $old;
            if (!in_array($new, $ids, true) || in_array($old, $ids, true) || $old === $new) {
                throw new \RuntimeException('an old id sent on (' . $old . ' to ' . $new . ') is not as it must be');
            }
        }
    }

    // ------------------------------------------------------------ renaming a public folder (edition-rename.md §4)

    /**
     * The old public folders still sending on (edition-rename.md §4.3): a server's table, made by the
     * first rename of a public folder that keeps the old one sending on (the pages put there, rows of
     * moved_pages put by a rename, switch_n 0, lead to the new folder), so a server that never renames
     * one keeps its database as it was. Old folder => the folder now: an edition's own folder, or a past
     * one's archive path at the root's way (Editions::stubKeyOf).
     */
    public const FOLDER_RENAMES = 'folder_renames';

    /** @return array<string, string> the old folders still sending on, each to the folder it sends to now */
    public function folderRenames(): array
    {
        if (!$this->tableThere(self::FOLDER_RENAMES)) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT old_path, new_path FROM ' . self::FOLDER_RENAMES . ' ORDER BY old_path')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['old_path']] = (string) $r['new_path'];
        }
        return $out;
    }

    /** @return list<string> the old folders still sending on to $folder (none for null), by name */
    public function folderRenamedFrom(?string $folder): array
    {
        return $folder === null ? [] : array_map('strval', array_keys(array_filter($this->folderRenames(), static fn (string $to): bool => $to === $folder)));
    }

    /**
     * The first folders of the old folders still sending on: kept as the editions' folders are (no page
     * of another takes them; a page's address there goes to the site's root, where the pages put send
     * on), until their sending on is taken away (§4.3). None without the table.
     *
     * @return list<string>
     */
    public function renamedFirsts(): array
    {
        return array_values(array_unique(array_map(static fn (string|int $old): string => explode('/', (string) $old)[0], array_keys($this->folderRenames()))));
    }

    /**
     * In the caller's transaction (recordRename's $also): the edition $id's public folder $old is $new
     * now (§4.2 8). $own: its own folder (edition_folders; a past one's archive path is its folder too,
     * §14.7), else a past one's archive path at the root's way. The old folders sent on to $old go on to
     * $new (never through it: a → b → c sends a to c); one that is $new is no longer sent on (back to an
     * old folder of its own); with $redirect, $old is sent on to $new from now on. Throws when the ledger
     * did not change as asked.
     */
    public function moveFolder(string $id, string $old, string $new, bool $own, bool $redirect): void
    {
        if ($own) {
            $q = $this->db->prepare('UPDATE ' . self::FOLDERS . ' SET folder = ? WHERE id = ? AND folder = ?');
            $q->execute([$new, $id, $old]);
            if ($q->rowCount() !== 1) {
                throw new \RuntimeException('the folder of ' . $id . ' is not ' . $old);
            }
            $this->db->prepare("UPDATE editions SET archive_path = ? WHERE id = ? AND state = 'past' AND archive_path = ?")->execute([$new, $id, $old]);
        } else {
            $q = $this->db->prepare("UPDATE editions SET archive_path = ? WHERE id = ? AND state = 'past' AND archive_path = ?");
            $q->execute([$new, $id, $old]);
            if ($q->rowCount() !== 1) {
                throw new \RuntimeException('the past folder of ' . $id . ' is not ' . $old);
            }
        }
        if ($this->tableThere(self::FOLDER_RENAMES)) {
            $this->db->prepare('DELETE FROM ' . self::FOLDER_RENAMES . ' WHERE old_path = ?')->execute([$new]);
            $this->db->prepare('UPDATE ' . self::FOLDER_RENAMES . ' SET new_path = ? WHERE new_path = ?')->execute([$new, $old]);
        }
        if ($redirect) {
            $this->db->exec('CREATE TABLE IF NOT EXISTS folder_renames (
                old_path TEXT PRIMARY KEY,
                new_path TEXT NOT NULL,
                at INTEGER NOT NULL
            )');
            $this->db->prepare('DELETE FROM ' . self::FOLDER_RENAMES . ' WHERE old_path = ?')->execute([$old]);
            $this->db->prepare('INSERT INTO ' . self::FOLDER_RENAMES . ' (old_path, new_path, at) VALUES (?, ?, ?)')->execute([$old, $new, ($this->now)()]);
        }
        $keys = array_values(array_filter(array_map(static fn (array $row): ?string => self::stubKeyOf($row), $this->all())));
        if (!in_array($new, $keys, true) || in_array($old, $keys, true)) {
            throw new \RuntimeException('the ledger did not change as asked');
        }
        foreach ($this->folderRenames() as $from => $to) {
            $from = (string) $from;
            if (!in_array($to, $keys, true) || in_array($from, $keys, true) || $from === $to) {
                throw new \RuntimeException('an old folder sent on (' . $from . ' to ' . $to . ') is not as it must be');
            }
        }
    }

    /**
     * The old folder $old no longer sent on to $folder (§4.3, 転送を削除): its name may be any
     * edition's then. In the caller's transaction, if any. False when it is not sent on there.
     */
    public function dropFolderRename(string $old, string $folder): bool
    {
        if (!$this->tableThere(self::FOLDER_RENAMES)) {
            return false;
        }
        $q = $this->db->prepare('DELETE FROM ' . self::FOLDER_RENAMES . ' WHERE old_path = ? AND new_path = ?');
        $q->execute([$old, $folder]);
        return $q->rowCount() === 1;
    }

    /** Runs $do in one transaction of the first database (the server's tables), or not at all. */
    public function inTransaction(\Closure $do): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $do();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The records of the switches and moves to folders not taken back that named the edition $id
     * (from or to): what they copied into its folders is read from them (§4.2 2).
     *
     * @return list<array<string, mixed>>
     */
    public function switchRecordsOf(string $id): array
    {
        if (!$this->tableThere(self::SWITCHES)) {
            return [];
        }
        $q = $this->db->prepare('SELECT record FROM ' . self::SWITCHES . ' WHERE (from_id = ? OR to_id = ?) AND undone_at IS NULL ORDER BY n');
        $q->execute([$id, $id]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $record = json_decode((string) $json, true);
            if (is_array($record)) {
                $out[] = $record;
            }
        }
        return $out;
    }

    /** Whether the server's table $table is in the first database. */
    private function tableThere(string $table): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $this->db->quote($table))->fetchColumn() !== false;
    }

    // ------------------------------------------------------------ switching (editions.md §9)

    /** The record of switches, made by the first one (Backups keeps it as it is). */
    public const SWITCHES = 'edition_switches';
    /** The server's lock while a switch runs: held exclusively by it, tried shared by every write. */
    private const LOCK = '.editions.lock';
    /** A past edition's folder: one or two lower-case names, and not one the site's pages use itself. */
    private const ARCHIVE = '#^[a-z0-9][a-z0-9-]{0,63}(?:/[a-z0-9][a-z0-9-]{0,63})?$#D';
    public const ARCHIVE_RESERVED = ['media', 'blog', '_wge'];

    /**
     * The switch's lock, or null when another switch holds it. Let go by unlock(), or when the
     * process ends however it ends.
     *
     * @return resource|null
     */
    public function lock(int $waitMs = 0)
    {
        $handle = @fopen($this->dataDir . '/' . self::LOCK, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open the editions\' lock file');
        }
        // Tried again for a moment when asked: a list read (switching(), which holds it shared for an
        // instant) or a short save may hold it just then.
        for ($waited = 0; !flock($handle, LOCK_EX | LOCK_NB); $waited += 50) {
            if ($waited >= $waitMs) {
                fclose($handle);
                return null;
            }
            usleep(50_000);
        }
        return $handle;
    }

    /** How long a change asked by a person waits for the lock before it says busy (lock()). */
    public const LOCK_WAIT_MS = 2000;

    /**
     * The same lock, shared (editions.md §6): held while a theme, types or settings are written and the
     * pages written again, so that no switch starts meanwhile, while the editors' saves go on (they
     * only look whether it is held exclusively). Null when a switch (or a removal) holds it.
     *
     * @return resource|null
     */
    public function lockShared()
    {
        $handle = @fopen($this->dataDir . '/' . self::LOCK, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open the editions\' lock file');
        }
        if (!flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @param resource $handle */
    public function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** The number the next switch is recorded with: known before it is recorded (its files are kept by it, §9). */
    public function nextSwitch(): int
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::SWITCHES . "'")->fetchColumn() === false) {
            return 1;
        }
        return (int) $this->db->query('SELECT COALESCE(MAX(n), 0) + 1 FROM ' . self::SWITCHES)->fetchColumn();
    }

    /** Whether a switch is running now (its lock is held): writes wait for it to end. */
    public function switching(): bool
    {
        if (!is_file($this->dataDir . '/' . self::LOCK)) {
            return false;
        }
        $handle = @fopen($this->dataDir . '/' . self::LOCK, 'r');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return !$free;
    }

    public static function validArchivePath(mixed $path): bool
    {
        return is_string($path) && preg_match(self::ARCHIVE, $path) === 1 && !in_array(explode('/', $path)[0], self::ARCHIVE_RESERVED, true);
    }

    /**
     * The first folders of the past editions' places in the site and the folders of the editions
     * kept each in its own (the live one's too, §14.14), but $except's; and the first folders of the
     * old folders of editions renamed that still send on (edition-rename.md §4.3), whoever's they are
     * (none on a server that never renamed one). @return list<string>
     */
    public function archiveFirsts(?string $except = null): array
    {
        return array_values(array_unique(array_merge($this->editionFirsts($except), $this->renamedFirsts())));
    }

    /** The first folders of the editions' places (archiveFirsts without the old folders sending on). @return list<string> */
    public function editionFirsts(?string $except = null): array
    {
        $out = [];
        foreach ($this->all() as $row) {
            if ($row['id'] === $except) {
                continue;
            }
            if ($row['folder'] !== null) {
                $out[] = $row['folder'];
            } elseif ($row['state'] === 'past' && $row['archive_path'] !== null) {
                $out[] = explode('/', $row['archive_path'])[0];
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The newest switch recorded, or null: what it moved, so it can be taken back (editions.md §9).
     *
     * @return array{n: int, at: int, from: string, to: string, archive_path: string, record: array<string, mixed>, undone_at: int|null}|null
     */
    public function lastSwitch(): ?array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::SWITCHES . "'")->fetchColumn() === false) {
            return null;
        }
        $row = $this->db->query('SELECT n, at, from_id, to_id, archive_path, record, undone_at FROM ' . self::SWITCHES . ' ORDER BY n DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'n' => (int) $row['n'],
            'at' => (int) $row['at'],
            'from' => (string) $row['from_id'],
            'to' => (string) $row['to_id'],
            'archive_path' => (string) $row['archive_path'],
            'record' => json_decode((string) $row['record'], true, 32, JSON_THROW_ON_ERROR),
            'undone_at' => $row['undone_at'] === null ? null : (int) $row['undone_at'],
        ];
    }

    /**
     * The ledger after a switch, in one transaction (editions.md §9 step 7): $to is live, $from is
     * past in $archivePath, and the switch is recorded as number $n (nextSwitch(), taken under the
     * lock before). $also runs in the same transaction (the pages put at the root, §9.2).
     *
     * @param array<string, mixed> $record
     */
    public function recordSwitch(string $from, string $to, string $archivePath, array $record, ?int $n = null, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->makeSwitches();
            // Two live ones for a moment would break the index: the one going first.
            $this->db->prepare("UPDATE editions SET state = 'past', archive_path = ?, switched_at = ? WHERE id = ? AND state = 'live'")->execute([$archivePath, $now, $from]);
            $this->db->prepare("UPDATE editions SET state = 'live', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'preparing'")->execute([$now, $to]);
            $this->db->prepare('INSERT INTO ' . self::SWITCHES . ' (n, at, from_id, to_id, archive_path, record, undone_at) VALUES (?, ?, ?, ?, ?, ?, NULL)')
                ->execute([$n, $now, $from, $to, $archivePath, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            if ($n !== null && (int) $this->db->lastInsertId() !== $n) {
                throw new \RuntimeException('the switch was not recorded as number ' . $n);
            }
            if ($also !== null) {
                $also();
            }
            if ((int) $this->db->query("SELECT COUNT(*) FROM editions WHERE state = 'live'")->fetchColumn() !== 1
                || $this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($to))->fetchColumn() !== 'live') {
                throw new \RuntimeException('the ledger did not change as asked');
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The ledger after the live edition $id was moved to its own folder (editions.md §14.4), in one
     * transaction: its folder set, and the move recorded as number $n (from and to the same edition,
     * the folder as its archive path; record.kind = "folders"). Its state does not change. $also runs
     * in the same transaction (the page put at the top, the pages put at the root).
     *
     * @param array<string, mixed> $record
     */
    public function recordFolders(string $id, string $folder, array $record, int $n, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->makeSwitches();
            if ($this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($id))->fetchColumn() !== 'live') {
                throw new \RuntimeException('the edition moved is not the live one');
            }
            $this->setFolder($id, $folder);
            $this->db->prepare('INSERT INTO ' . self::SWITCHES . ' (n, at, from_id, to_id, archive_path, record, undone_at) VALUES (?, ?, ?, ?, ?, ?, NULL)')
                ->execute([$n, $now, $id, $id, $folder, json_encode(['kind' => 'folders', 'folder' => $folder] + $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            if ((int) $this->db->lastInsertId() !== $n) {
                throw new \RuntimeException('the move was not recorded as number ' . $n);
            }
            if ($also !== null) {
                $also();
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The ledger after taking the move to folders $n back (editions.md §14.4), in one transaction: the
     * live edition $id is at the root again (its folder's row goes) and the move is marked as taken
     * back. $also runs in the same transaction (the page at the top and the pages put go).
     */
    public function recordFoldersUndo(int $n, string $id, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->setFolder($id, null);
            $this->db->prepare('UPDATE ' . self::SWITCHES . ' SET undone_at = ? WHERE n = ? AND undone_at IS NULL')->execute([$now, $n]);
            if ($also !== null) {
                $also();
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The ledger after a switch between editions each in its own folder (editions.md §14.7), in one
     * transaction: $from (live in $fromFolder) is past there, its folder as its archive path; $to is
     * live in its new folder $folder; the switch is recorded as number $n (record.kind =
     * "folder-switch", the archive path the folder of the one that was live). $also runs in the same
     * transaction (the page at the top, how the one made live is shown).
     *
     * @param array<string, mixed> $record
     */
    public function recordFolderSwitch(string $from, string $to, string $fromFolder, string $folder, array $record, int $n, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->makeSwitches();
            // Two live ones for a moment would break the index: the one going first.
            $this->db->prepare("UPDATE editions SET state = 'past', archive_path = ?, switched_at = ? WHERE id = ? AND state = 'live'")->execute([$fromFolder, $now, $from]);
            $this->db->prepare("UPDATE editions SET state = 'live', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'preparing'")->execute([$now, $to]);
            $this->setFolder($to, $folder);
            $this->db->prepare('INSERT INTO ' . self::SWITCHES . ' (n, at, from_id, to_id, archive_path, record, undone_at) VALUES (?, ?, ?, ?, ?, ?, NULL)')
                ->execute([$n, $now, $from, $to, $fromFolder, json_encode(['kind' => 'folder-switch', 'folder' => $folder] + $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            if ((int) $this->db->lastInsertId() !== $n) {
                throw new \RuntimeException('the switch was not recorded as number ' . $n);
            }
            if ($also !== null) {
                $also();
            }
            if ((int) $this->db->query("SELECT COUNT(*) FROM editions WHERE state = 'live'")->fetchColumn() !== 1
                || $this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($to))->fetchColumn() !== 'live'
                || ($this->folders()[$from] ?? null) !== $fromFolder) {
                throw new \RuntimeException('the ledger did not change as asked');
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The ledger after taking the switch between folders $n back (editions.md §14.7), in one
     * transaction: $from is live again (in its folder, shown as it is now: its folder was not written
     * again), $to is being prepared again, shown as before the switch ($toVisibility), its folder's row
     * gone; the switch is marked as taken back. $also runs in the same transaction (the page at the top).
     */
    public function recordFolderSwitchUndo(int $n, string $from, string $to, ?string $toVisibility, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare("UPDATE editions SET state = 'preparing', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'live'")->execute([$now, $to]);
            $this->setFolder($to, null);
            $this->setVisibility($to, $toVisibility);
            $this->db->prepare("UPDATE editions SET state = 'live', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'past'")->execute([$now, $from]);
            $this->db->prepare('UPDATE ' . self::SWITCHES . ' SET undone_at = ? WHERE n = ? AND undone_at IS NULL')->execute([$now, $n]);
            if ($also !== null) {
                $also();
            }
            if ($this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($from))->fetchColumn() !== 'live'
                || $this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($to))->fetchColumn() !== 'preparing') {
                throw new \RuntimeException('the ledger did not change as asked');
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The ledger after taking switch $n back, in one transaction: $from is live again, $to is being
     * prepared again, and the switch is marked as taken back. $also runs in the same transaction (the
     * tables of the folders and of the page at the top, editions.md §14.14).
     */
    public function recordUndo(int $n, string $from, string $to, ?string $toVisibility = null, ?string $fromVisibility = null, ?\Closure $also = null): void
    {
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare("UPDATE editions SET state = 'preparing', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'live'")->execute([$now, $to]);
            // The ways they were shown before the switch (editions.md §5.1): none chosen is none kept,
            // and without the table nothing is made.
            $this->setVisibility($to, $toVisibility);
            $this->setVisibility($from, $fromVisibility);
            $this->db->prepare("UPDATE editions SET state = 'live', archive_path = NULL, switched_at = ? WHERE id = ? AND state = 'past'")->execute([$now, $from]);
            $this->db->prepare('UPDATE ' . self::SWITCHES . ' SET undone_at = ? WHERE n = ?')->execute([$now, $n]);
            if ($also !== null) {
                $also();
            }
            if ($this->db->query("SELECT state FROM editions WHERE id = " . $this->db->quote($from))->fetchColumn() !== 'live') {
                throw new \RuntimeException('the ledger did not change as asked');
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function makeSwitches(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS edition_switches (
            n INTEGER PRIMARY KEY,
            at INTEGER NOT NULL,
            from_id TEXT NOT NULL,
            to_id TEXT NOT NULL,
            archive_path TEXT NOT NULL,
            record TEXT NOT NULL,
            undone_at INTEGER
        )');
    }

    /** The edition's row as it would be in another state (and place): where it is written then. */
    public static function placed(array $row, string $state, ?string $archivePath = null): array
    {
        return ['state' => $state, 'archive_path' => $state === 'past' ? $archivePath : null] + $row;
    }

    /**
     * The year at $nowMs (milliseconds) in $timeZone, the site's (standalone-editions.md §0.8): the id the
     * site at the root takes by default when a server on its own makes the ledger. A zone PHP does not
     * know (never one the entry lets start) is read as UTC.
     */
    public static function yearIn(string $timeZone, int $nowMs): string
    {
        try {
            $zone = new \DateTimeZone($timeZone);
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }
        return (new \DateTimeImmutable('@' . intdiv($nowMs, 1000)))->setTimezone($zone)->format('Y');
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('#^' . self::ID . '$#D', $id) === 1;
    }

    public static function validLabel(mixed $label): bool
    {
        return is_string($label) && trim($label) !== '' && mb_check_encoding($label, 'UTF-8') && mb_strlen($label) <= self::MAX_LABEL && preg_match('/[\x00-\x1f\x7f]/', $label) !== 1;
    }

    public static function validState(string $state): bool
    {
        return in_array($state, self::STATES, true);
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0775, true);
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || is_link($from . '/' . $name)) {
                continue;
            }
            if (is_dir($from . '/' . $name)) {
                self::copyTree($from . '/' . $name, $to . '/' . $name);
            } elseif (is_file($from . '/' . $name)) {
                copy($from . '/' . $name, $to . '/' . $name);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

/** An edition's id taken while it was being made (Editions::make): its refusal's reason. */
final class EditionIdTaken extends \RuntimeException
{
}
