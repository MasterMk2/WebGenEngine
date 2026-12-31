<?php
// The access keys people give their AI agents (docs/design/mcp.md §2, §3.1, §7). A key stands for its
// owner at POST /api/mcp (Mcp.php), within the scope chosen when it was made and the owner's role as
// it is at each request (read from users every time, as a session's is). Each is a long held right
// that passes no password and no second step, so it is made only by its owner, having confirmed who
// they are within ten minutes (Standalone), shown once, kept only as its SHA-256 (a copy of the
// database hands out no key, as with sessions, standalone.md §4.2), and ends by a date: there is no
// key without one. Its table is made by Accounts, beside the sessions: whatever ends all of someone's
// sessions there (a new password, disabled, the second step set up anew or taken off) ends their
// keys too, in the same write lock.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class AccessKeys
{
    /** A key's id, in the list and in the way that deletes it (Standalone::ROUTES writes it out). */
    public const ID = '[0-9a-f]{16}';
    /**
     * What a key may do (mcp.md §2): read only; drafts too; publishing too. Beside it, a key an admin made
     * may be let read the admins' screens too ("manage", mcp.md §2.2): GET only, never a change there.
     */
    public const SCOPES = ['read', 'edit', 'publish'];
    /** How long a key is good for, in days: none without an end, so that a forgotten one does not stay. */
    public const DAYS = [30, 90, 365];
    /** Keys one person may have at most: the table does not grow without end. */
    public const MAX = 20;
    /** A key's name, to tell in the list which agent it was given to: 1–40 characters, one line. */
    public const MAX_LABEL = 40;
    /**
     * Before every key: secret scanners (GitHub's among them) find one that leaked into a repository
     * by it, and people tell it from a password.
     */
    public const PREFIX = 'wge_';
    /** A key as given: the prefix and 32 random bytes in base64url (256 bits: not guessed, not counted). */
    public const KEY = '/^wge_[A-Za-z0-9_-]{43}$/D';
    /** A key's time of use is written at most this often, as a session's (standalone.md §4.2). */
    private const TOUCH_EVERY = 60_000;
    private const DAY_MS = 86_400_000;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        /** The people's database: the one Accounts was made with, which makes the table */
        private readonly PDO $db,
        private readonly Accounts $accounts,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * The scopes one whose role gives $can (Accounts::ROLES) may choose: publishing only by those who
     * may publish. An admin's own ways are in none (mcp.md §2); reading them is chosen beside (mayManage()).
     *
     * @param list<string> $can
     * @return list<string>
     */
    public static function scopesFor(array $can): array
    {
        return in_array('publish', $can, true) ? self::SCOPES : ['read', 'edit'];
    }

    /**
     * Whether one whose role gives $can may make a key that reads the admins' screens (mcp.md §2.2): admins only.
     *
     * @param list<string> $can
     */
    public static function mayManage(array $can): bool
    {
        return in_array('admin', $can, true);
    }

    /**
     * Whether a key of $scope lets a request through to a way whose row needs $need (Standalone's gate,
     * mcp.md §4.3, 3), the owner's role aside (the gate asks it too: what passes is both). Closed by
     * default: "read" is a GET of a way for those who edit; "edit" those ways, GET or POST; "publish"
     * those who publish's too. A way open to anyone (ping) is taken as a read. One's own account
     * ("signed-in": keys, passkeys, passwords, the second step) is never a key's, whoever owns it; nor
     * anything else a row may come to need. The admins' ways, and what those who publish read, are read
     * (GET alone) by a key made to ($manage, mcp.md §2.2); no key ever changes anything there. Which of
     * them a tool asks at all is Standalone::MCP_MANAGE_WAYS.
     */
    public static function lets(string $scope, string $method, string $need, bool $manage = false): bool
    {
        return match ($need) {
            'open' => $method === 'GET',
            'edit' => $method === 'GET' ? in_array($scope, self::SCOPES, true) : in_array($scope, ['edit', 'publish'], true),
            'publish' => $scope === 'publish' || ($manage && $method === 'GET' && in_array($scope, self::SCOPES, true)),
            'admin' => $manage && $method === 'GET' && in_array($scope, self::SCOPES, true),
            default => false,
        };
    }

    /**
     * Why a key cannot be made of these (as POST /api/account/access-keys sends them), or null:
     * "invalid-label" (the name), "bad-request" (a scope the person may not choose, days not one of DAYS,
     * or reading the admins' screens asked for by one who is not an admin).
     *
     * @param list<string> $can the person's (Accounts::ROLES)
     */
    public static function problemWith(array $can, mixed $label, mixed $scope, mixed $days, mixed $manage = false): ?string
    {
        if (!self::labelOk($label)) {
            return 'invalid-label';
        }
        if (!is_string($scope) || !in_array($scope, self::scopesFor($can), true) || !is_int($days) || !in_array($days, self::DAYS, true) || !is_bool($manage) || ($manage && !self::mayManage($can))) {
            return 'bad-request';
        }
        return null;
    }

    /**
     * A name of one line that shows as something (the list shows it as text): UTF-8, 1–40 characters once
     * the spaces of any kind around it are trimmed (labelOf()), no control character (C0, C1), no
     * invisible one (format, Cf: zero-width spaces and joiners, the soft hyphen, the marks that turn the
     * writing's direction), no line or paragraph separator. A space inside is a space. The screen's
     * labelProblem (access-keys-core.mjs) holds to the same rule.
     */
    public static function labelOk(mixed $label): bool
    {
        if (!is_string($label) || !mb_check_encoding($label, 'UTF-8')) {
            return false;
        }
        $label = self::labelOf($label);
        return $label !== '' && mb_strlen($label) <= self::MAX_LABEL && preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $label) !== 1;
    }

    /** A name as it is kept: without the spaces of any kind around it (an ideographic space, a no-break space…). */
    private static function labelOf(string $label): string
    {
        return (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/uD', '', $label);
    }

    /**
     * $user's keys that have not ended, the newest first. Only read: those past their end are left out,
     * their rows taken away by the next key made, in its write lock (a list never waits for another's
     * write: the review's low 2). Never a key nor its hash: only its first four characters after the
     * prefix, to tell it by.
     *
     * @return list<array{id: string, label: string, scope: string, manage: bool, hint: string, createdAt: int, expiresAt: int, lastUsedAt: int|null}>
     */
    public function list(string $user): array
    {
        $q = $this->db->prepare('SELECT id, label, scope, manage, hint, created_at, expires_at, last_used_at FROM access_keys WHERE user = ? AND expires_at > ? ORDER BY created_at DESC, id');
        $q->execute([$user, ($this->now)()]);
        return array_map(self::shown(...), $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * $user's keys as an admin sees them (mcp.md §3.2): list() without a key's first characters. They tell
     * a key only to who holds it; anyone else is told nothing of the key itself.
     *
     * @return list<array{id: string, label: string, scope: string, manage: bool, createdAt: int, expiresAt: int, lastUsedAt: int|null}>
     */
    public function listForAdmin(string $user): array
    {
        return array_map(static fn (array $key): array => array_diff_key($key, ['hint' => true]), $this->list($user));
    }

    /**
     * How many keys each person has that have not ended, for those who have any (the admins' list of users).
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $q = $this->db->prepare('SELECT user, COUNT(*) FROM access_keys WHERE expires_at > ? GROUP BY user');
        $q->execute([($this->now)()]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * A new key of $user's, asked for with the session of $token: [ok, key (as the list shows it), secret
     * (the key itself, shown this once)], or [ok: false, reason]: those of problemWith(), "too-many-keys"
     * (MAX already), or the session's (Accounts::standing): "unauthenticated" (no longer $user's, over,
     * its person disabled), "reauth" (who one is not confirmed within ten minutes). The session is read
     * again in the write lock, with the count and the write: whatever ends someone's sessions and keys
     * (a new password, disabled, the second step: Accounts, in the same lock) comes either before it, and
     * no key is made, or after it, and takes this one away too. Read only before the lock (the caller's
     * checks), a key asked for meanwhile outlived them (the review's medium 1).
     *
     * @param list<string> $can the person's (Accounts::ROLES), for the scopes they may choose
     * @return array{ok: true, key: array, secret: string}|array{ok: false, reason: string}
     */
    public function issue(string $user, array $can, mixed $label, mixed $scope, mixed $days, #[\SensitiveParameter] string $token, mixed $manage = false): array
    {
        $problem = self::problemWith($can, $label, $scope, $days, $manage);
        if ($problem !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        $secret = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = bin2hex(random_bytes(8));
        $label = self::labelOf($label);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $standing = $this->accounts->standing($user, $token);
            if ($standing !== null) {
                $this->db->exec('ROLLBACK');
                return ['ok' => false, 'reason' => $standing];
            }
            $now = ($this->now)();
            // Those past their end go here, in the lock (the list only reads).
            $this->db->prepare('DELETE FROM access_keys WHERE expires_at <= ?')->execute([$now]);
            $q = $this->db->prepare('SELECT COUNT(*) FROM access_keys WHERE user = ?');
            $q->execute([$user]);
            if ((int) $q->fetchColumn() >= self::MAX) {
                $this->db->exec('ROLLBACK');
                return ['ok' => false, 'reason' => 'too-many-keys'];
            }
            $this->db->prepare('INSERT INTO access_keys (id, user, label, scope, key_hash, hint, created_at, expires_at, last_used_at, manage) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)')
                ->execute([$id, $user, $label, $scope, self::hashOf($secret), substr($secret, strlen(self::PREFIX), 4), $now, $now + $days * self::DAY_MS, $manage ? 1 : 0]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        // Read back by its id (never lastInsertId(), which MySQL's layer does not keep, PreviewLinks).
        $q = $this->db->prepare('SELECT id, label, scope, manage, hint, created_at, expires_at, last_used_at FROM access_keys WHERE id = ?');
        $q->execute([$id]);
        return ['ok' => true, 'key' => self::shown($q->fetch(PDO::FETCH_ASSOC)), 'secret' => $secret];
    }

    /** One of $user's keys taken away, by them or by an admin: false where $user has none of that id (another's is never said to be there). */
    public function delete(string $user, string $id): bool
    {
        if (preg_match('/^' . self::ID . '$/D', $id) !== 1) {
            return false;
        }
        $q = $this->db->prepare('DELETE FROM access_keys WHERE id = ? AND user = ?');
        $q->execute([$id, $user]);
        return $q->rowCount() === 1;
    }

    /** Every key of $user's taken away: how many (Accounts does the same where it ends their sessions). */
    public function removeAll(string $user): int
    {
        $q = $this->db->prepare('DELETE FROM access_keys WHERE user = ?');
        $q->execute([$user]);
        return $q->rowCount();
    }

    /**
     * The key $secret is, and its owner as they are now: [key (as the list shows it), account
     * (Accounts::account: the role read now)], or null for anything else: not a key's form, no such key
     * (deleted, never made), past its end, its owner disabled or of no role. All alike, so that the
     * answer never tells which (mcp.md §4.1, 4). Failures are not counted: a key is not guessed (256
     * bits), and finding one is a look-up by its hash. Its time of use is written at most once a minute,
     * given up while another holds the lock (Accounts::keyUsed).
     *
     * @return array{key: array, account: array{name: string, role: string, can: list<string>}}|null
     */
    public function verify(#[\SensitiveParameter] string $secret): ?array
    {
        if (preg_match(self::KEY, $secret) !== 1) {
            return null;
        }
        $hash = self::hashOf($secret);
        $q = $this->db->prepare('SELECT k.id, k.user, k.label, k.scope, k.manage, k.key_hash, k.hint, k.created_at, k.expires_at, k.last_used_at, u.role, u.disabled FROM access_keys k JOIN users u ON u.name = k.user WHERE k.key_hash = ?');
        $q->execute([$hash]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if ($row === false || !hash_equals((string) $row['key_hash'], $hash)) {
            return null;
        }
        $now = ($this->now)();
        if ((int) $row['expires_at'] <= $now || (int) $row['disabled'] === 1 || !isset(Accounts::ROLES[(string) $row['role']]) || !in_array($row['scope'], self::SCOPES, true)) {
            return null;
        }
        if ($row['last_used_at'] === null || $now - (int) $row['last_used_at'] >= self::TOUCH_EVERY) {
            if ($this->accounts->keyUsed((string) $row['id'], $now)) {
                $row['last_used_at'] = $now;
            }
        }
        return ['key' => self::shown($row), 'account' => Accounts::account((string) $row['user'], (string) $row['role'])];
    }

    /** What is kept of a key: its SHA-256 (hex). */
    private static function hashOf(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array{id: string, label: string, scope: string, manage: bool, hint: string, createdAt: int, expiresAt: int, lastUsedAt: int|null} */
    private static function shown(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'label' => (string) $row['label'],
            'scope' => (string) $row['scope'],
            'manage' => (int) $row['manage'] === 1,
            'hint' => (string) $row['hint'],
            'createdAt' => (int) $row['created_at'],
            'expiresAt' => (int) $row['expires_at'],
            'lastUsedAt' => $row['last_used_at'] === null ? null : (int) $row['last_used_at'],
        ];
    }
}
