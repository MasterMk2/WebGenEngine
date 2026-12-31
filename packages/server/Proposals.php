<?php
// The changes an AI agent asks an admin to make (docs/design/mcp.md §5.2; the owner's decision of
// 2026-12-31: the last press stays on the screen). A tool only puts one here: nothing of the site is
// changed by it. The admin whose key it was sees each on the home screen, with the values now and
// after, and presses; what then changes the site is the screen's own way (POST /api/settings, …), with
// that person's own session, checked as ever. A change is kept with the key that asked for it, so one
// whose key was deleted (or ended, or its owner no longer an admin) is no longer shown.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Proposals
{
    /** What may be asked for: the site's settings, its theme, a backup now, old addresses taken away. */
    public const KINDS = ['settings', 'theme', 'backup', 'redirects-delete'];
    /**
     * The settings one may ask to change: SiteAdmin::KEYS without those that let another's script run on
     * the site or say who owns it (Google Analytics, Google Tag Manager, Search Console's token). What an
     * agent read (a page, a form's message) could have put such an ID in its mouth, and one looks like
     * another: they are typed by a person, on the settings' screen.
     */
    public const SETTINGS = ['name', 'nameEn', 'nameJa', 'langs', 'icon', 'image', 'pageType', 'blogTitle', 'timeZone'];
    /** The theme's values no one asks for here: where fonts are from is the design screen's (SiteFiles::putTheme). */
    public const NOT_THEME = ['font.body', 'font.heading', 'font.stylesheet'];
    /** One person's waiting at once, at most: past it, some are pressed or taken back first. */
    public const MAX = 20;
    /** Waiting this long unanswered, one is forgotten: the site has likely moved on. */
    public const KEEP_MS = 14 * 86_400_000;
    /** What the agent says of why, in one line. */
    public const MAX_NOTE = 200;
    /** What is asked for, as JSON, in bytes at most. */
    private const MAX_WANTED = 60_000;

    /** @var \Closure(): int */
    private \Closure $now;
    private bool $made = false;

    public function __construct(
        /** The people's database, as the access keys' (AccessKeys) */
        private readonly PDO $db,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    private function table(): void
    {
        if ($this->made) {
            return;
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS agent_proposals ( id INTEGER PRIMARY KEY, user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE, key_id TEXT NOT NULL, kind TEXT NOT NULL, wanted TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', made_at INTEGER NOT NULL )");
        $this->db->exec('CREATE INDEX IF NOT EXISTS agent_proposals_user ON agent_proposals (user)');
        $this->made = true;
    }

    /** A note as it is kept: one line (runs of white space one space), at most MAX_NOTE; null for one that cannot be. */
    public static function noteOf(mixed $note): ?string
    {
        if ($note === null) {
            return '';
        }
        if (!is_string($note) || !mb_check_encoding($note, 'UTF-8')) {
            return null;
        }
        $note = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $note));
        return mb_strlen($note) > self::MAX_NOTE || preg_match('/[\p{Cc}\p{Cf}]/u', $note) === 1 ? null : $note;
    }

    /**
     * One put to $user, by the key $keyId: as the list gives it, or a reason: "too-many" (MAX waiting),
     * "same" (the same asked for already, waiting), "too-large".
     *
     * @param array<string, mixed> $wanted as its kind says (Mcp's tools check it against the site as it is)
     * @return array<string, mixed>|string
     */
    public function add(string $user, string $keyId, string $kind, array $wanted, string $note): array|string
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('not a kind of proposal: ' . $kind);
        }
        $json = json_encode((object) $wanted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_WANTED) {
            return 'too-large';
        }
        $this->table();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Those forgotten go as a new one comes: past their time, or their key no longer there.
            $this->db->prepare('DELETE FROM agent_proposals WHERE made_at < ? OR key_id NOT IN (SELECT id FROM access_keys)')->execute([$now - self::KEEP_MS]);
            $q = $this->db->prepare('SELECT kind, wanted FROM agent_proposals WHERE user = ?');
            $q->execute([$user]);
            $waiting = $q->fetchAll(PDO::FETCH_ASSOC);
            $problem = array_filter($waiting, static fn (array $r): bool => $r['kind'] === $kind && $r['wanted'] === $json) !== [] ? 'same' : (count($waiting) >= self::MAX ? 'too-many' : null);
            if ($problem !== null) {
                $this->db->exec('ROLLBACK');
                return $problem;
            }
            $this->db->prepare('INSERT INTO agent_proposals (user, key_id, kind, wanted, note, made_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$user, $keyId, $kind, $json, $note, $now]);
            // Read back by what it is, never lastInsertId() (MySQL's layer does not keep it, PreviewLinks).
            $q = $this->db->prepare('SELECT MAX(id) FROM agent_proposals WHERE user = ? AND kind = ?');
            $q->execute([$user, $kind]);
            $id = (int) $q->fetchColumn();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return array_values(array_filter($this->list($user), static fn (array $p): bool => $p['id'] === $id))[0];
    }

    /**
     * What waits for $user, the oldest first: those whose key is still there and has not ended, not past
     * KEEP_MS. With the key's name, so that the screen says which agent asked.
     *
     * @return list<array{id: int, kind: string, wanted: array<string, mixed>, note: string, key: string, at: int, until: int}>
     */
    public function list(string $user): array
    {
        $this->table();
        $now = ($this->now)();
        $q = $this->db->prepare('SELECT p.id, p.kind, p.wanted, p.note, p.made_at, k.label FROM agent_proposals p JOIN access_keys k ON k.id = p.key_id AND k.user = p.user WHERE p.user = ? AND p.made_at >= ? AND k.expires_at > ? ORDER BY p.made_at, p.id');
        $q->execute([$user, $now - self::KEEP_MS, $now]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // (A kind of a later version's, after going back to this one, is passed over.)
            if (in_array($r['kind'], self::KINDS, true)) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'kind' => (string) $r['kind'],
                    'wanted' => json_decode((string) $r['wanted'], true, 16, JSON_THROW_ON_ERROR),
                    'note' => (string) $r['note'],
                    'key' => (string) $r['label'],
                    'at' => (int) $r['made_at'],
                    'until' => (int) $r['made_at'] + self::KEEP_MS,
                ];
            }
        }
        return $out;
    }

    /** One of $user's taken away (done, set aside, or taken back by the agent): false where $user has none of that id. */
    public function drop(string $user, int $id): bool
    {
        $this->table();
        $q = $this->db->prepare('DELETE FROM agent_proposals WHERE id = ? AND user = ?');
        $q->execute([$id, $user]);
        return $q->rowCount() === 1;
    }
}
