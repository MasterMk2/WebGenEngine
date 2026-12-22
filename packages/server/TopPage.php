<?php
// The page put at the site's top while the editions are each in their own folder (2026-12-12,
// editions.md §14.6): the root's index.html is no edition's page then, but one that sends the
// reader on to the folder chosen (its edition's), or says the site is stopped while that edition is
// private. As the pages a switch puts (MovedPages) and those put while the live edition is private
// (StoppedPages): kept in a table of the server (the first edition's database), never in an
// edition's ledger of files, so --rebuild never touches it; only the one as it was put (its SHA-256
// the same) is WGE's, written over or taken away. Spec: docs/design/editions.md §14.6, §14.14.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class TopPage
{
    public const TABLE = 'top_page';
    /** Where it is put: the site's root's index.html, always. */
    public const PATH = 'index.html';
    /** What it is: one that sends the reader on, or the words of a stopped site (§14.14). */
    public const KINDS = ['redirect', 'stopped'];

    public function __construct(
        /** The first edition's database, where the server's tables are */
        private readonly PDO $db,
    ) {
    }

    public function exists(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /**
     * The page put, as recorded: the edition it sends to, what it is and the SHA-256 of the bytes put.
     * Null when none is.
     *
     * @return array{path: string, id: string, kind: string, sha256: string}|null
     */
    public function row(): ?array
    {
        if (!$this->exists()) {
            return null;
        }
        $q = $this->db->prepare('SELECT path, id, kind, sha256 FROM ' . self::TABLE . ' WHERE path = ?');
        $q->execute([self::PATH]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : ['path' => (string) $r['path'], 'id' => (string) $r['id'], 'kind' => (string) $r['kind'], 'sha256' => (string) $r['sha256']];
    }

    /** Whether the root's index.html is the page put, as it was put: then it is WGE's. */
    public function isRecorded(string $root): bool
    {
        $row = $this->row();
        $file = $root . '/' . self::PATH;
        return $row !== null && is_file($file) && !is_link($file) && hash_equals($row['sha256'], (string) hash_file('sha256', $file));
    }

    /**
     * How the page put is now (the list says it, §14.14): "ok" as it was put, "changed" when another
     * file is there (the operator's: never written over), "missing" when nothing is. Null without one.
     */
    public function state(string $root): ?string
    {
        if ($this->row() === null) {
            return null;
        }
        if ($this->isRecorded($root)) {
            return 'ok';
        }
        $file = $root . '/' . self::PATH;
        return file_exists($file) || is_link($file) ? 'changed' : 'missing';
    }

    /**
     * The row of the page put (or put again): the table is made by the first. In the caller's
     * transaction, if any (the operations write it with the ledger, §14.4).
     */
    public function record(string $id, string $kind, string $sha256): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('not a kind of the top page: ' . $kind);
        }
        $this->make();
        $this->db->prepare('INSERT OR REPLACE INTO ' . self::TABLE . ' (path, id, kind, sha256) VALUES (?, ?, ?, ?)')->execute([self::PATH, $id, $kind, $sha256]);
    }

    /** No page is put any more (the row goes; the file is the caller's, or remove()'s). */
    public function forget(): void
    {
        if ($this->exists()) {
            $this->db->prepare('DELETE FROM ' . self::TABLE . ' WHERE path = ?')->execute([self::PATH]);
        }
    }

    /**
     * Writes $bytes at the root's index.html (its folders first, then the file in one rename) and
     * returns their SHA-256, to be recorded. Whether it may be written there is the caller's to know
     * first (nothing there, or a file of WGE's: this page as recorded, a page a switch put).
     */
    public function put(string $root, string $bytes): string
    {
        MovedPages::write($root . '/' . self::PATH, $bytes);
        return hash('sha256', $bytes);
    }

    /**
     * Takes the page put away: the file only when it is as it was put (another is no longer WGE's,
     * and stays), and the row. Returns whether the file was taken away.
     */
    public function remove(string $root): bool
    {
        $taken = false;
        if ($this->isRecorded($root)) {
            StoppedPages::removeFile($root, self::PATH);
            $taken = true;
        }
        $this->forget();
        return $taken;
    }

    /**
     * The row as it is and the bytes of the page when it is as it was put, before an operation
     * changes them: a failure puts them back with restore(). Whether anything was at the root's
     * index.html then, too (a page written where nothing was is taken away again).
     *
     * @return array{made: bool, row: array{path: string, id: string, kind: string, sha256: string}|null, bytes: string|null, there: bool}
     */
    public function snapshot(string $root): array
    {
        $file = $root . '/' . self::PATH;
        return [
            'made' => $this->exists(),
            'row' => $this->row(),
            'bytes' => $this->isRecorded($root) ? (string) file_get_contents($file) : null,
            'there' => file_exists($file) || is_link($file),
        ];
    }

    /**
     * Puts back what snapshot() kept. The file at the root's index.html is WGE's to change when it is
     * the page as recorded now, as recorded then, or bytes the operation wrote ($wrote: their
     * SHA-256s); another file (the operator's) is never written over nor taken away. The page kept is
     * written back there or where nothing is; a page written where nothing was is taken away. Then
     * the row as it was (no table is made where there was none).
     *
     * @param list<string> $wrote
     */
    public function restore(array $snapshot, string $root, array $wrote = []): void
    {
        $file = $root . '/' . self::PATH;
        $there = file_exists($file) || is_link($file);
        $ours = false;
        if ($there && is_file($file) && !is_link($file)) {
            $sha = (string) hash_file('sha256', $file);
            $now = $this->row();
            $ours = ($now !== null && hash_equals($now['sha256'], $sha))
                || ($snapshot['row'] !== null && hash_equals($snapshot['row']['sha256'], $sha))
                || in_array($sha, $wrote, true);
        }
        if ($snapshot['bytes'] !== null) {
            if (!$there || $ours) {
                MovedPages::write($file, $snapshot['bytes']);
            }
        } elseif (!$snapshot['there'] && $ours) {
            StoppedPages::removeFile($root, self::PATH);
        }
        if (!$snapshot['made'] && !$this->exists()) {
            return;
        }
        // The write lock first: make() reads when the table is there (operations.md §8.2.2).
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->make();
            $this->db->exec('DELETE FROM ' . self::TABLE);
            if ($snapshot['row'] !== null) {
                $this->record($snapshot['row']['id'], $snapshot['row']['kind'], $snapshot['row']['sha256']);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * What the list of editions says of the page put (§14.14): the edition it sends to, where that
     * one is seen (null while it is private), what it is and how it is now. Null without one, so the
     * list is as before.
     *
     * @return array{id: string, url: string|null, kind: string, state: string, stopped?: true, rootUrl?: string}|null
     */
    public function said(Editions $editions, string $root): ?array
    {
        $row = $this->row();
        if ($row === null) {
            return null;
        }
        $target = $editions->find($row['id']);
        $url = $target === null || Editions::isPrivate($target) ? null : $editions->siteUrlOf($target);
        return ['id' => $row['id'], 'url' => $url, 'kind' => $row['kind'], 'state' => (string) $this->state($root)] + ($row['kind'] === 'stopped' ? ['stopped' => true] : [])
            // The site's top's own address, where the editions are at addresses of their own (§14.11.4):
            // the screen cannot tell it from where the top sends then.
            + ($editions->editionUrl() !== null && $editions->rootUrl() !== null ? ['rootUrl' => $editions->rootUrl()] : []);
    }

    /**
     * Whether the root's index.html is the page as it was put (§14.14): then an operation may write
     * it again by itself (a change of how its edition is shown, or of its settings). Nothing there
     * (taken away by hand) or another file is left as it is.
     */
    public function mayRewrite(string $root): bool
    {
        return $this->row() !== null && $this->isRecorded($root);
    }

    /**
     * The page for the edition $row, kept in its own folder, as $kind says (§14.6): from its settings
     * as they are now (its folder's name alone where they cannot be read), its token only while $row
     * is shown to everyone. $env is the environment, by name (the first edition's settings).
     */
    public static function pageOf(Editions $editions, \Closure $env, array $row, string $kind): string
    {
        $folder = $editions->folderOf($row);
        if ($folder === null) {
            throw new \InvalidArgumentException('the edition ' . (string) ($row['id'] ?? '') . ' is not kept in its own folder');
        }
        $get = $editions->settingsOf($row, $env);
        $checked = $get instanceof \Closure ? Editions::checkSettings($get, static fn (string $k): string => $k) : null;
        return self::pageFor($kind, $folder, is_array($checked) ? $checked : null, Editions::visibilityOf($row) === 'public', $editions->hostUrlOf($folder));
    }

    /**
     * The page for the edition kept in $folder (§14.6), as $kind says: one that sends the reader on
     * to it, or the words of a stopped site (StoppedPages', byte for byte). $checked is that edition's
     * settings (Editions::checkSettings; null when they cannot be read: the folder's name alone);
     * its Search Console token is said only while it is shown to everyone ($public). $url: the
     * edition's address of its own (Editions::hostUrlOf, §14.11.4), where it sends instead of the folder.
     */
    public static function pageFor(string $kind, string $folder, ?array $checked, bool $public, ?string $url = null): string
    {
        if ($kind === 'stopped') {
            return $checked === null ? StoppedPages::page($folder . '/', null) : StoppedPages::pageFor($checked);
        }
        if ($kind !== 'redirect') {
            throw new \InvalidArgumentException('not a kind of the top page: ' . $kind);
        }
        [$name, $nameEn] = $checked !== null && ($checked['siteName'] ?? '') !== '' ? StoppedPages::namesFor($checked) : [null, null];
        $verification = $public && $checked !== null ? ($checked['google']['verification'] ?? null) : null;
        return self::redirect($folder, $name, $nameEn, $verification, $url);
    }

    /**
     * The page that sends the reader on to $folder/ (§14.6): no script; noindex; no canonical (where
     * it sends changes from year to year, and it is never a lasting move); sent on at once by
     * refresh, and a link. It says the site's name ($name; the folder's own name where it has none),
     * never the editions' name tags (the screens' own words), and in English too where the site has
     * English ($nameEn). With Search Console's token ($verification, checked by
     * Editions::checkSettings), its tag, so a property of the site's URL can be confirmed at the root.
     * With $url (the edition's address of its own, made by Editions::hostUrlOf of the server's
     * setting and the folder's name alone, §14.11.2), it sends there instead of to $folder/.
     */
    public static function redirect(string $folder, ?string $name, ?string $nameEn, ?string $verification, ?string $url = null): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $to = self::destination($folder, $url);
        $link = '<a href="' . $h($to) . '">' . $h($to) . '</a>';
        $english = $nameEn === null ? '' : '<p lang="en">' . $h($nameEn) . ' is at ' . $link . '.</p>' . "\n";
        return "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . $h($name ?? $to) . "</title>\n"
            . "<meta name=\"robots\" content=\"noindex\">\n"
            . ($verification === null ? '' : '<meta name="google-site-verification" content="' . $h($verification) . '">' . "\n")
            . '<meta http-equiv="refresh" content="0; url=' . $h($to) . '">' . "\n"
            . "</head>\n<body>\n"
            . '<p>' . ($name === null ? 'このサイト' : $h($name)) . 'は ' . $link . " にあります。</p>\n"
            . $english
            . "</body>\n</html>\n";
    }

    /**
     * Where the page for $folder sends (§14.11.4): its address of its own ($url, Editions::hostUrlOf)
     * when it is of the form, else the folder.
     */
    public static function destination(string $folder, ?string $url): string
    {
        return $url !== null && preg_match('#^https?://[a-z0-9.-]+(?::[0-9]{1,5})?/$#D', $url) === 1 ? $url : $folder . '/';
    }

    /** Where a page put at the top sends (its refresh's address), or null when it sends nowhere. */
    public static function sendsTo(string $bytes): ?string
    {
        return preg_match('#<meta http-equiv="refresh" content="0; url=([^"]*)">#', $bytes, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    }

    private function make(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS top_page (
            path TEXT PRIMARY KEY,
            id TEXT NOT NULL,
            kind TEXT NOT NULL CHECK (kind IN ('redirect', 'stopped')),
            sha256 TEXT NOT NULL
        )");
    }
}
