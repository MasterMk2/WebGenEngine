<?php
// The pictures and PDFs the editor uploaded (Api::saveMedia), listed to be chosen again with where
// each is used, and taken away when nothing uses it. Spec: docs/design/media.md.
//
// The published site's media/ folder is what there is: every file there is listed, whatever put it
// (an upload, a backup put back, an edition's copy, the operator's hand). The table "media" adds
// only what the folder cannot tell: the file's own name and when it was uploaded. It is made with
// the first upload that names its file, with the files already there; a site where no one did so
// keeps its database as it was, and the list is then read from the folder alone (§2.1, §2.2).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Media
{
    /** A file's name in media/, as Api gives it: the first 16 of its SHA-256, and its type. */
    public const FILE = '[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)';
    /** An uploaded file's own name, in characters at most. */
    public const MAX_NAME = 120;
    /** Where a file is used, in the order the list says them (§2.3). */
    private const HOW = ['published', 'scheduled', 'draft', 'history'];
    /** The settings that may name a file, in the order the list says them (§2.3). */
    private const SETTINGS = ['icon', 'image', 'site'];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly string $siteDir,
        /**
         * The site's settings that may name a file, by key (icon, image; site: the whole of
         * site.json, where values the operator's hide are kept too). Null: none.
         *
         * @var (\Closure(): array<string, string>)|null
         */
        private readonly ?\Closure $settings = null,
        ?\Closure $now = null,
        /**
         * What uses files apart from the pages: the parts of the plugins that are on (docs/design/
         * nocode-plugins.md §4.2), file => the names they are listed under ("plugin:<id>"), each
         * described as a page is and counted as published. Null: none, as before.
         *
         * @var (\Closure(): array<string, list<string>>)|null
         */
        private readonly ?\Closure $others = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ uploads

    /**
     * The name sent with an upload, as it is kept: what follows the last / or \, one line with no
     * control characters, at most MAX_NAME characters; null for none (empty); false when it is not
     * a string, or not UTF-8.
     */
    public static function cleanName(mixed $value): string|null|false
    {
        if (!is_string($value) || strlen($value) > 4 * self::MAX_NAME + 4000 || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $name = (string) preg_replace('#^.*[/\\\\]#su', '', $value);
        $name = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return null;
        }
        return mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * Notes a file just written to media/ by an upload. $named: the upload sent a name (this
     * version's editor always does), so the table is made first when missing, with the files
     * already there (§2.2). Without one, a row is added only where the table is. The upload
     * never fails for it: a ledger that cannot be written is said in the log, and the file is
     * listed from the folder alone.
     */
    public function noteUpload(string $file, ?string $name, bool $named, int $bytes, ?int $width, ?int $height): void
    {
        try {
            if (!$named && !$this->hasTable()) {
                return;
            }
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                if (!$this->hasTable()) {
                    $this->make($file);
                }
                $q = $this->db->prepare('SELECT name FROM media WHERE file = ?');
                $q->execute([$file]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    $this->db->prepare('INSERT INTO media (file, name, bytes, width, height, at) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$file, $name, $bytes, $width, $height, ($this->now)()]);
                } elseif ($row['name'] === null && $name !== null) {
                    // The same bytes uploaded again: the first name stays, and is filled in when there was none.
                    $this->db->prepare('UPDATE media SET name = ? WHERE file = ?')->execute([$name, $file]);
                }
                $this->db->exec('COMMIT');
            } catch (\Throwable $e) {
                $this->db->exec('ROLLBACK');
                throw $e;
            }
        } catch (\Throwable $e) {
            error_log('wge: the list of uploaded files was not written (' . $e->getMessage() . ')');
        }
    }

    // ------------------------------------------------------------ the list

    /**
     * The files in media/, newest first, each with where it is used (§3).
     *
     * @param \Closure(string): array{title: string, kind: string} $describe a page's title and kind
     * @return list<array<string, mixed>>
     */
    public function list(\Closure $describe): array
    {
        $files = $this->files();
        if ($files === []) {
            return [];
        }
        $rows = [];
        if ($this->hasTable()) {
            foreach ($this->db->query('SELECT file, name, bytes, width, height, at FROM media')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[(string) $r['file']] = $r;
            }
        }
        $uses = $this->uses(array_keys($files));
        $settings = $this->settingsUses(array_keys($files));
        $deleted = $this->deletedPages();
        $described = [];
        $list = [];
        foreach ($files as $file => $info) {
            $row = $rows[$file] ?? null;
            $document = str_ends_with($file, '.pdf');
            $size = $row !== null && $row['width'] !== null ? [(int) $row['width'], (int) $row['height']] : ($document ? null : self::sizeOf($this->dir() . '/' . $file));
            $usedBy = $this->usedBy($uses[$file] ?? [], $deleted, $describe, $described);
            $list[] = [
                'file' => $file,
                'src' => '../media/' . $file,
                'kind' => $document ? 'document' : 'image',
                'name' => $row !== null && $row['name'] !== null ? (string) $row['name'] : null,
                // The bytes on the disk: the ledger's are what was uploaded, the same file.
                'bytes' => $info['bytes'],
            ] + ($size !== null ? ['width' => $size[0], 'height' => $size[1]] : []) + [
                'at' => $row !== null ? (int) $row['at'] : $info['mtime'],
                'pages' => count($usedBy),
                'usedBy' => $usedBy,
                'settings' => $settings[$file] ?? [],
            ];
        }
        usort($list, static fn (array $a, array $b): int => [$b['at'], $a['file']] <=> [$a['at'], $b['file']]);
        return $list;
    }

    // ------------------------------------------------------------ deleting

    /**
     * Takes $file away from media/ (and its row), when nothing uses it (§2.4): counted and taken
     * away inside the database's write lock, so no save or publish starts to use it meanwhile.
     * Only a plain file inside media/ is ever removed: never a link, nor what one points to.
     *
     * @param \Closure(string): array{title: string, kind: string} $describe
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function delete(string $file, \Closure $describe): array
    {
        if (preg_match('/^' . self::FILE . '$/D', $file) !== 1) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $dir = $this->dir();
        $path = $dir . '/' . $file;
        if (is_link($dir)) {
            return [409, ['ok' => false, 'reason' => 'not-a-file']];
        }
        if (!is_link($path) && !file_exists($path)) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $real = realpath($path);
        $realDir = realpath($dir);
        if (is_link($path) || !is_file($path) || $real === false || $realDir === false || dirname($real) !== $realDir) {
            return [409, ['ok' => false, 'reason' => 'not-a-file']];
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $uses = $this->uses([$file])[$file] ?? [];
            $settings = $this->settingsUses([$file])[$file] ?? [];
            if ($uses !== [] || $settings !== []) {
                $this->db->exec('ROLLBACK');
                $usedBy = $this->usedBy($uses, $this->deletedPages(), $describe);
                return [409, ['ok' => false, 'reason' => 'in-use', 'pages' => count($usedBy), 'usedBy' => $usedBy, 'settings' => $settings]];
            }
            if (!@unlink($real)) {
                $this->db->exec('ROLLBACK');
                return [500, ['ok' => false, 'reason' => 'storage']];
            }
            if ($this->hasTable()) {
                $this->db->prepare('DELETE FROM media WHERE file = ?')->execute([$file]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return [200, ['ok' => true, 'deleted' => $file]];
    }

    // ------------------------------------------------------------ where files are used

    /**
     * Where each of $known is named (§2.3): every page's draft (those in the trash too), every
     * version kept (the one published, and the rest: autosaves, those published before, those
     * asked to be published) and each schedule's. Each table is read once, from the top; only the
     * files' own names are looked for, as a page, a thing's JSON and a setting each write the way
     * to them differently.
     *
     * @param list<string> $known
     * @return array<string, array<string, array<string, true>>> file => page => how => true
     */
    private function uses(array $known): array
    {
        $known = array_flip($known);
        $uses = [];
        $add = static function (string $text, string $page, string $how) use (&$uses, $known): void {
            if (preg_match_all('/' . self::FILE . '/', $text, $m) > 0) {
                foreach ($m[0] as $file) {
                    if (isset($known[$file])) {
                        $uses[$file][$page][$how] = true;
                    }
                }
            }
        };
        $published = [];
        $q = $this->db->query('SELECT id, draft_source, published FROM pages');
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $add((string) $r[1], (string) $r[0], 'draft');
            if ($r[2] !== null) {
                $published[(string) $r[0]] = (int) $r[2];
            }
        }
        $q = $this->db->query('SELECT page, id, source FROM versions');
        while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
            $add((string) $r[2], (string) $r[0], ($published[(string) $r[0]] ?? null) === (int) $r[1] ? 'published' : 'history');
        }
        if ($this->tableExists('schedules')) {
            $q = $this->db->query('SELECT page, source FROM schedules');
            while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                $add((string) $r[1], (string) $r[0], 'scheduled');
            }
        }
        // A blog post's featured picture (blog.md §14): its post's, as the post is now (published or a
        // draft; it is kept apart from the versions), so never taken away while it is set.
        if ($this->tableExists('page_meta')) {
            try {
                $q = $this->db->query("SELECT m.id, m.featured, p.published FROM page_meta m JOIN pages p ON p.id = m.id WHERE m.featured <> ''");
                while (($r = $q->fetch(PDO::FETCH_NUM)) !== false) {
                    $add((string) $r[1], (string) $r[0], $r[2] !== null ? 'published' : 'draft');
                }
            } catch (\PDOException) {
                // A database from before the column (opened elsewhere than PageStore::openDatabase): none set.
            }
        }
        // A plugin's part that is on uses its pictures wherever pages place it, and from the plugin's
        // folder: never taken away while it is on (the pages written with it would lose them).
        foreach ($this->others === null ? [] : ($this->others)() as $file => $owners) {
            if (isset($known[$file])) {
                foreach ($owners as $owner) {
                    $uses[$file][$owner]['published'] = true;
                }
            }
        }
        return $uses;
    }

    /**
     * The settings naming each of $known: the icon, the share picture, else site.json alone (a value
     * the operator's settings hide). @param list<string> $known
     * @return array<string, list<string>>
     */
    private function settingsUses(array $known): array
    {
        if ($this->settings === null) {
            return [];
        }
        $known = array_flip($known);
        $found = [];
        foreach (($this->settings)() as $key => $text) {
            if (!in_array($key, self::SETTINGS, true) || !is_string($text) || preg_match_all('/' . self::FILE . '/', $text, $m) === 0) {
                continue;
            }
            foreach ($m[0] as $file) {
                if (isset($known[$file])) {
                    $found[$file][$key] = true;
                }
            }
        }
        $said = [];
        foreach ($found as $file => $keys) {
            if (isset($keys['icon']) || isset($keys['image'])) {
                unset($keys['site']);
            }
            $said[$file] = array_values(array_filter(self::SETTINGS, static fn (string $k): bool => isset($keys[$k])));
        }
        return $said;
    }

    /**
     * The pages using a file, as the list says them: title, kind, how, and whether in the trash.
     *
     * @param array<string, array<string, true>> $pages page => how => true
     * @param array<string, true> $deleted
     * @param array<string, array{title: string, kind: string}> $described pages described before, kept for the next files
     * @return list<array<string, mixed>>
     */
    private function usedBy(array $pages, array $deleted, \Closure $describe, array &$described = []): array
    {
        $list = [];
        foreach ($pages as $page => $hows) {
            $described[$page] ??= $describe((string) $page);
            $list[] = ['id' => (string) $page] + $described[$page]
                + ['how' => array_values(array_filter(self::HOW, static fn (string $h): bool => isset($hows[$h])))]
                + (isset($deleted[$page]) ? ['deleted' => true] : []);
        }
        // In the trash last, then by title (the page's own name), then by id.
        usort($list, static fn (array $a, array $b): int => [isset($a['deleted']), $a['title'], $a['id']] <=> [isset($b['deleted']), $b['title'], $b['id']]);
        return $list;
    }

    /** @return array<string, true> */
    private function deletedPages(): array
    {
        return array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM deleted_pages')->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    // ------------------------------------------------------------ the folder and the table

    private function dir(): string
    {
        return $this->siteDir . '/media';
    }

    /**
     * The plain files in media/ named as Api names them: never a link, nor media/ itself when it is one.
     *
     * @return array<string, array{bytes: int, mtime: int}>
     */
    private function files(): array
    {
        $dir = $this->dir();
        if (is_link($dir) || !is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir . '/' . $name;
            if (preg_match('/^' . self::FILE . '$/D', $name) !== 1 || is_link($path) || !is_file($path)) {
                continue;
            }
            $files[$name] = ['bytes' => (int) filesize($path), 'mtime' => (int) filemtime($path) * 1000];
        }
        return $files;
    }

    /** A picture's width and height, read from its first bytes as Api reads them (no gd); null when they cannot be. */
    private static function sizeOf(string $path): ?array
    {
        $size = @getimagesize($path);
        return is_array($size) && $size[0] >= 1 && $size[1] >= 1 && $size[0] <= 20000 && $size[1] <= 20000 ? [(int) $size[0], (int) $size[1]] : null;
    }

    private function hasTable(): bool
    {
        return $this->tableExists('media');
    }

    private function tableExists(string $name): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$name]);
        return $q->fetchColumn() !== false;
    }

    /**
     * The table, made inside the caller's write lock, with a row for each file already in media/ but
     * $uploaded (the upload that makes it, whose row the caller adds): no name, the file's time (§2.2).
     * "file": its name in media/; "name": the name it was uploaded with, null when not known; "at":
     * when it was uploaded, in ms.
     */
    private function make(string $uploaded): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS media (
            file TEXT PRIMARY KEY,
            name TEXT,
            bytes INTEGER NOT NULL,
            width INTEGER,
            height INTEGER,
            at INTEGER NOT NULL
        )');
        $insert = $this->db->prepare('INSERT OR IGNORE INTO media (file, name, bytes, width, height, at) VALUES (?, NULL, ?, ?, ?, ?)');
        foreach ($this->files() as $file => $info) {
            if ($file === $uploaded) {
                continue;
            }
            $size = str_ends_with($file, '.pdf') ? null : self::sizeOf($this->dir() . '/' . $file);
            $insert->execute([$file, $info['bytes'], $size[0] ?? null, $size[1] ?? null, $info['mtime']]);
        }
    }
}
