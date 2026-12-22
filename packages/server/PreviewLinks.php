<?php
// Links that show a page's draft to someone without an account (editor-ux.md §3.15): made by those
// who publish, for one page, for a time chosen of HOURS, taken back at any time. The link's token
// is 32 random bytes (256 bits, base64url): only its SHA-256 is kept, so the link is shown once, when
// it is made, and a copy of the database lets no one open it. A link opens only while it is not past
// its time, not taken back, and its page is there (not deleted). What it shows, and how (sandboxed,
// not for search engines), is Api::preview's and Standalone's.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class PreviewLinks
{
    /** The times a link may be made for, in hours: a day, three days, a week. */
    public const HOURS = [24, 72, 168];
    /** At most this many open links for one page: take one back to make another. */
    public const MAX_OPEN = 10;
    /** A token as the link carries it: 32 bytes in base64url, no padding. */
    public const TOKEN = '[A-Za-z0-9_-]{43}';
    /** Links past their time or taken back are kept this long (the list says nothing of them), then forgotten. */
    public const KEEP_MS = 30 * 86_400_000;

    /** @var \Closure(): int */
    private \Closure $now;
    private bool $made = false;

    public function __construct(private readonly PDO $db, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    private function table(): void
    {
        if ($this->made) {
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS preview_links ( id INTEGER PRIMARY KEY, page TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, made_by TEXT NOT NULL, made_at INTEGER NOT NULL, until INTEGER NOT NULL, revoked_at INTEGER )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS preview_links_page ON preview_links (page)');
        $this->made = true;
    }

    private static function hashOf(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', 'wge-preview/v1' . "\n" . $token);
    }

    /**
     * A new link for $page, open for $hours (one of HOURS): [id, token, until], or a reason: "hours"
     * (not one of HOURS), "too-many" (MAX_OPEN open already).
     *
     * @return array{id: int, token: string, until: int}|string
     */
    public function make(string $page, int $hours, string $by): array|string
    {
        if (!in_array($hours, self::HOURS, true)) {
            return 'hours';
        }
        $this->table();
        $now = ($this->now)();
        // Those past their time or taken back long ago are forgotten as new ones are made.
        $this->db->prepare('DELETE FROM preview_links WHERE until < ? OR (revoked_at IS NOT NULL AND revoked_at < ?)')->execute([$now - self::KEEP_MS, $now - self::KEEP_MS]);
        if (count($this->open($page)) >= self::MAX_OPEN) {
            return 'too-many';
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $until = $now + $hours * 3_600_000;
        $hash = self::hashOf($token);
        $this->db->prepare('INSERT INTO preview_links (page, token_hash, made_by, made_at, until) VALUES (?, ?, ?, ?, ?)')
            ->execute([$page, $hash, $by, $now, $until]);
        // Read back by its hash, not lastInsertId(): on MySQL the write is committed in a statement of
        // its own (MysqlDb::writing), after which the connection's last id is no longer this row's.
        $q = $this->db->prepare('SELECT id FROM preview_links WHERE token_hash = ?');
        $q->execute([$hash]);
        return ['id' => (int) $q->fetchColumn(), 'token' => $token, 'until' => $until];
    }

    /**
     * $page's open links (not past their time, not taken back), the newest first: id, who made it,
     * when, until when. Never the token (only its hash is kept).
     *
     * @return list<array{id: int, madeBy: string, madeAt: int, until: int}>
     */
    public function open(string $page): array
    {
        $this->table();
        $q = $this->db->prepare('SELECT id, made_by, made_at, until FROM preview_links WHERE page = ? AND revoked_at IS NULL AND until > ? ORDER BY made_at DESC, id DESC');
        $q->execute([$page, ($this->now)()]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'madeBy' => (string) $r['made_by'], 'madeAt' => (int) $r['made_at'], 'until' => (int) $r['until']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Takes $page's open link $id back; false where there is no such open link of that page. */
    public function revoke(string $page, int $id): bool
    {
        $this->table();
        $now = ($this->now)();
        $q = $this->db->prepare('UPDATE preview_links SET revoked_at = ? WHERE id = ? AND page = ? AND revoked_at IS NULL AND until > ?');
        $q->execute([$now, $id, $page, $now]);
        return $q->rowCount() === 1;
    }

    /** Takes back every open link of $page (the page deleted): how many. */
    public function revokeAll(string $page): int
    {
        $this->table();
        $now = ($this->now)();
        $q = $this->db->prepare('UPDATE preview_links SET revoked_at = ? WHERE page = ? AND revoked_at IS NULL AND until > ?');
        $q->execute([$now, $page, $now]);
        return $q->rowCount();
    }

    /** The page an open link's $token is for, with the link's end; null for any other token. */
    public function pageOf(#[\SensitiveParameter] string $token): ?array
    {
        if (preg_match('/^' . self::TOKEN . '$/D', $token) !== 1) {
            return null;
        }
        $this->table();
        $q = $this->db->prepare('SELECT page, until FROM preview_links WHERE token_hash = ? AND revoked_at IS NULL AND until > ?');
        $q->execute([self::hashOf($token), ($this->now)()]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['page' => (string) $row['page'], 'until' => (int) $row['until']];
    }
}
