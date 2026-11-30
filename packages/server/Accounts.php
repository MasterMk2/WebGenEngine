<?php
// The people who sign in when the editor runs on its own, without a front (Standalone.php,
// docs/design/standalone.md): names, password hashes and roles, the sessions they hold, and the
// failed sign-ins that slow down guessing. Kept in the pages' SQLite database, in tables of its
// own (the pages' tables are not touched). A role is read from the users' table on every request,
// so a change of role or a disabled account takes effect at once.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Accounts
{
    /** What each role may do (foundation.md §2). Standalone.php's table names these permissions. */
    public const ROLES = [
        'admin' => ['edit', 'publish', 'admin'],
        'editor' => ['edit', 'publish'],
        'writer' => ['edit'],
    ];
    /** Names are what people type to sign in: lower case, so "Hanako" and "hanako" are one. */
    public const NAME = '[a-z0-9][a-z0-9_-]{0,31}';
    public const MIN_PASSWORD = 12;
    /** bcrypt (PASSWORD_DEFAULT) reads no further: a longer password would be cut without a word. */
    public const MAX_PASSWORD_BYTES = 72;
    /** A session's token, as kept in the cookie: 32 random bytes in base64url. */
    private const TOKEN = '/^[A-Za-z0-9_-]{43}$/D';
    /** A session's time of use is written at most this often, so autosaves do not each write it. */
    private const TOUCH_EVERY = 60_000;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        ?\Closure $now = null,
        /** A session left unused this long (ms) is over */
        private readonly int $idleMs = 2 * 3_600_000,
        /** and any session is over this long (ms) after signing in */
        private readonly int $lifetimeMs = 12 * 3_600_000,
        /** Failed sign-ins for one name within the window, after which that name is refused */
        private readonly int $nameLimit = 5,
        /** Failed sign-ins for all names together within the window, after which all are refused */
        private readonly int $allLimit = 100,
        private readonly int $windowMs = 15 * 60_000,
        /** Options of password_hash; the tests make hashing cheap */
        private readonly array $hashOptions = [],
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $db->exec("CREATE TABLE IF NOT EXISTS users (
            name TEXT PRIMARY KEY,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN ('admin', 'editor', 'writer')),
            disabled INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            password_at INTEGER NOT NULL
        )");
        // Only the token's hash is kept: a copy of the database does not hand out sessions.
        $db->exec('CREATE TABLE IF NOT EXISTS sessions (
            token_hash TEXT PRIMARY KEY,
            user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE,
            created_at INTEGER NOT NULL,
            seen_at INTEGER NOT NULL
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS sessions_user ON sessions (user)');
        // Sign-ins being checked or failed, by the name typed (whether or not it is someone's).
        $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            at INTEGER NOT NULL
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS login_attempts_name ON login_attempts (name, at)');
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^' . self::NAME . '$/D', $name) === 1;
    }

    // Why a password cannot be used, or null. Characters are counted, bytes are what bcrypt reads.
    public static function passwordProblem(string $password): ?string
    {
        if (!mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $password) === 1) {
            return 'password-chars';
        }
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            return 'password-short';
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            return 'password-long';
        }
        return null;
    }

    /** @return array{name: string, role: string, can: list<string>} */
    public static function account(string $name, string $role): array
    {
        return ['name' => $name, 'role' => $role, 'can' => self::ROLES[$role]];
    }

    public function hasUsers(): bool
    {
        return $this->db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn() !== false;
    }

    // ------------------------------------------------------------ the users

    public function addUser(string $name, string $role, string $password): array
    {
        if (!self::validName($name)) {
            return ['ok' => false, 'reason' => 'invalid-name'];
        }
        if (!isset(self::ROLES[$role])) {
            return ['ok' => false, 'reason' => 'invalid-role'];
        }
        if (($problem = self::passwordProblem($password)) !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        $at = ($this->now)();
        $insert = $this->db->prepare('INSERT OR IGNORE INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES (?, ?, ?, 0, ?, ?)');
        $insert->execute([$name, $this->hash($password), $role, $at, $at]);
        return $insert->rowCount() === 1 ? ['ok' => true, 'user' => $this->user($name)] : ['ok' => false, 'reason' => 'exists'];
    }

    /**
     * The first admin, made from the screen (Standalone's setup): only while there is no one. The
     * check and the write share the write lock, so two people at once cannot both make one; once
     * anyone is there, this answers "done" for good.
     */
    public function addFirstAdmin(string $name, string $password): array
    {
        if (!self::validName($name)) {
            return ['ok' => false, 'reason' => 'invalid-name'];
        }
        if (($problem = self::passwordProblem($password)) !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        $hash = $this->hash($password);
        return $this->write(function () use ($name, $hash): array {
            if ($this->hasUsers()) {
                return ['ok' => false, 'reason' => 'done'];
            }
            $at = ($this->now)();
            $this->run("INSERT INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES (?, ?, 'admin', 0, ?, ?)", [$name, $hash, $at, $at]);
            return ['ok' => true, 'token' => $this->newSession($name), 'account' => self::account($name, 'admin')];
        });
    }

    /**
     * Counts a try of something guessed (a passphrase, under a key no name can be) as signing in is
     * counted: the attempt's id while under the limits, else null. forgetAttempt() takes it back
     * when it was right.
     */
    public function attempt(string $key): ?int
    {
        return $this->beginAttempt($key);
    }

    public function forgetAttempt(int $id): void
    {
        $this->run('DELETE FROM login_attempts WHERE id = ?', [$id]);
    }

    /** @return list<array{name: string, role: string, disabled: bool, createdAt: int}> */
    public function users(): array
    {
        $rows = $this->db->query('SELECT name, role, disabled, created_at FROM users ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => ['name' => $r['name'], 'role' => $r['role'], 'disabled' => (int) $r['disabled'] === 1, 'createdAt' => (int) $r['created_at']], $rows);
    }

    // The check that someone stays an admin and the change are made under one write lock, so two
    // admins taking each other's role at once cannot leave none.
    public function setRole(string $name, string $role): array
    {
        if (!isset(self::ROLES[$role])) {
            return ['ok' => false, 'reason' => 'invalid-role'];
        }
        return $this->write(function () use ($name, $role): array {
            $user = $this->row('SELECT role, disabled FROM users WHERE name = ?', [$name]);
            if ($user === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            if ($user['role'] === 'admin' && $role !== 'admin' && (int) $user['disabled'] === 0 && $this->enabledAdmins() <= 1) {
                return ['ok' => false, 'reason' => 'last-admin'];
            }
            $this->run('UPDATE users SET role = ? WHERE name = ?', [$role, $name]);
            return ['ok' => true, 'user' => $this->user($name)];
        });
    }

    // Disabling ends the person's sessions at once.
    public function setDisabled(string $name, bool $disabled): array
    {
        return $this->write(function () use ($name, $disabled): array {
            $user = $this->row('SELECT role, disabled FROM users WHERE name = ?', [$name]);
            if ($user === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            if ($disabled && $user['role'] === 'admin' && (int) $user['disabled'] === 0 && $this->enabledAdmins() <= 1) {
                return ['ok' => false, 'reason' => 'last-admin'];
            }
            $this->run('UPDATE users SET disabled = ? WHERE name = ?', [$disabled ? 1 : 0, $name]);
            if ($disabled) {
                $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
            }
            return ['ok' => true, 'user' => $this->user($name)];
        });
    }

    // A new password set for someone (by an admin) ends all their sessions.
    public function setPassword(string $name, string $password): array
    {
        if (($problem = self::passwordProblem($password)) !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        $hash = $this->hash($password);
        return $this->write(function () use ($name, $hash): array {
            if ($this->row('SELECT 1 FROM users WHERE name = ?', [$name]) === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            $this->run('UPDATE users SET password_hash = ?, password_at = ? WHERE name = ?', [$hash, ($this->now)(), $name]);
            $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
            return ['ok' => true];
        });
    }

    // ------------------------------------------------------------ signing in

    /**
     * The same answer, after the same work, whether the name is someone's, someone disabled, or no one's.
     *
     * @return array{ok: true, token: string, account: array}|array{ok: false, reason: 'login-failed'|'throttled'}
     */
    public function signIn(string $name, string $password): array
    {
        $key = self::validName($name) ? $name : '?';
        $attempt = $this->beginAttempt($key);
        if ($attempt === null) {
            return ['ok' => false, 'reason' => 'throttled'];
        }
        $user = $key === '?' ? null : $this->row('SELECT name, password_hash, role, disabled FROM users WHERE name = ?', [$key]);
        if (!$this->passwordMatches($password, $user)) {
            // The attempt stays recorded as a failure.
            return ['ok' => false, 'reason' => 'login-failed'];
        }
        $this->run('DELETE FROM login_attempts WHERE name = ?', [$key]);
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT, $this->hashOptions)) {
            $this->run('UPDATE users SET password_hash = ? WHERE name = ?', [$this->hash($password), $key]);
        }
        return ['ok' => true, 'token' => $this->newSession($key), 'account' => self::account($key, (string) $user['role'])];
    }

    // One's own new password needs the one in use, and ends every session of theirs; the one
    // asking gets a new session (signing in again, in effect).
    public function changePassword(string $name, string $current, string $password): array
    {
        if (($problem = self::passwordProblem($password)) !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        // Counted as signing in is: a session left open must not be a way to guess the password.
        $attempt = $this->beginAttempt($name);
        if ($attempt === null) {
            return ['ok' => false, 'reason' => 'throttled'];
        }
        $user = $this->row('SELECT name, password_hash, role, disabled FROM users WHERE name = ?', [$name]);
        if (!$this->passwordMatches($current, $user)) {
            return ['ok' => false, 'reason' => 'wrong-password'];
        }
        $this->run('DELETE FROM login_attempts WHERE id = ?', [$attempt]);
        $done = $this->setPassword($name, $password);
        if (!$done['ok']) {
            return $done;
        }
        return ['ok' => true, 'token' => $this->newSession($name), 'account' => self::account($name, (string) $user['role'])];
    }

    /** The account of the session with this token, or null when there is none or it is over. */
    public function session(string $token): ?array
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = $this->row('SELECT s.token_hash, s.user, s.created_at, s.seen_at, u.role, u.disabled FROM sessions s JOIN users u ON u.name = s.user WHERE s.token_hash = ?', [$hash]);
        if ($row === null || !hash_equals((string) $row['token_hash'], $hash)) {
            return null;
        }
        $now = ($this->now)();
        if ((int) $row['disabled'] === 1 || $now - (int) $row['seen_at'] >= $this->idleMs || $now - (int) $row['created_at'] >= $this->lifetimeMs) {
            $this->run('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
            return null;
        }
        if ($now - (int) $row['seen_at'] >= self::TOUCH_EVERY) {
            $this->run('UPDATE sessions SET seen_at = ? WHERE token_hash = ?', [$now, $hash]);
        }
        return self::account((string) $row['user'], (string) $row['role']);
    }

    public function signOut(string $token): void
    {
        if (preg_match(self::TOKEN, $token) === 1) {
            $this->run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
    }

    // ------------------------------------------------------------ helpers

    // Counts the failures within the window and, when under both limits, records this attempt as
    // one (removed if it succeeds), under the write lock: attempts sent together are all counted.
    // Returns the attempt's id, or null when refused. Old attempts are cleared here.
    private function beginAttempt(string $key): ?int
    {
        return $this->write(function () use ($key): array {
            $now = ($this->now)();
            $this->run('DELETE FROM login_attempts WHERE at <= ?', [$now - $this->windowMs]);
            $forName = (int) $this->value('SELECT COUNT(*) FROM login_attempts WHERE name = ?', [$key]);
            $forAll = (int) $this->value('SELECT COUNT(*) FROM login_attempts', []);
            if ($forName >= $this->nameLimit || $forAll >= $this->allLimit) {
                return ['ok' => true, 'id' => null];
            }
            $this->run('INSERT INTO login_attempts (name, at) VALUES (?, ?)', [$key, $now]);
            return ['ok' => true, 'id' => (int) $this->db->lastInsertId()];
        })['id'];
    }

    // Always one password_verify: with no such user (or a disabled one) against someone's hash,
    // so the time taken does not tell whether the name is in use.
    private function passwordMatches(string $password, ?array $user): bool
    {
        // Too long to be anyone's (and bcrypt would cut it): checked anyway, then refused.
        $hash = $user !== null ? (string) $user['password_hash'] : $this->stranger();
        $verified = strlen($password) <= 4096 && password_verify($password, $hash);
        return $user !== null && (int) $user['disabled'] === 0 && strlen($password) <= self::MAX_PASSWORD_BYTES && $verified;
    }

    // A hash made as the users' are: the first user's (no one types their password under another
    // name and gets in, since the name has no user), or a new one while there are none.
    private function stranger(): string
    {
        $hash = $this->value('SELECT password_hash FROM users ORDER BY created_at LIMIT 1', []);
        return $hash !== null ? (string) $hash : $this->hash(bin2hex(random_bytes(16)));
    }

    private function newSession(string $name): string
    {
        $now = ($this->now)();
        $this->run('DELETE FROM sessions WHERE seen_at <= ? OR created_at <= ?', [$now - $this->idleMs, $now - $this->lifetimeMs]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->run('INSERT INTO sessions (token_hash, user, created_at, seen_at) VALUES (?, ?, ?, ?)', [hash('sha256', $token), $name, $now, $now]);
        return $token;
    }

    private function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT, $this->hashOptions);
    }

    private function enabledAdmins(): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND disabled = 0", []);
    }

    private function user(string $name): ?array
    {
        foreach ($this->users() as $user) {
            if ($user['name'] === $name) {
                return $user;
            }
        }
        return null;
    }

    // Runs $fn under the write lock (BEGIN IMMEDIATE), committing when it answers ok.
    private function write(\Closure $fn): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->db->exec($result['ok'] ? 'COMMIT' : 'ROLLBACK');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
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

    private function value(string $sql, array $params): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $v = $stmt->fetchColumn();
        return $v === false ? null : $v;
    }
}
