<?php
// The people who sign in when the editor runs on its own, without a front (Standalone.php,
// docs/design/standalone.md): names, password hashes and roles, the sessions they hold, and the
// failed sign-ins that slow down guessing. Kept in the pages' SQLite database, in tables of its
// own (the pages' tables are not touched). A role is read from the users' table on every request,
// so a change of role or a disabled account takes effect at once. Since 2026-12-02 also the second
// step of signing in: a code from an authenticator app (TOTP, RFC 6238) or a recovery code
// (standalone.md §10).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

// The words of the admin screens, and the languages there are (each person's choice).
require_once __DIR__ . '/Words.php';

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
    /**
     * How long a write that may wait for a later request waits for the lock (writeUnlessBusy,
     * standalone.md §4.2.1): enough for another request's read to end, as SQLite's DELETE journal
     * makes a commit wait for every read going on (milliseconds; with none, the touch was given up
     * on 107 times in 300 under four readers alone, 2026-12-18), well short of a long write's
     * seconds. On MySQL it is a second, the least innodb_lock_wait_timeout takes.
     */
    public const TOUCH_WAIT_MS = 100;
    /** TOTP as authenticator apps take it by default: SHA-1, 6 digits, 30 seconds (RFC 6238). */
    public const TOTP_PERIOD = 30;
    /** A code of the step before or after is taken too: phones and servers keep slightly different time. */
    private const TOTP_DRIFT = 1;
    /** Recovery codes given at once; each works once. */
    public const RECOVERY_CODES = 10;
    /** The alphabet of secrets as people type them (RFC 4648 base32). */
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    /** A session as the person's own list names it: the start of its token's hash. */
    public const SESSION_ID = '[0-9a-f]{16}';
    /**
     * Wrong codes in a row after which codes from the app are no longer taken, only recovery codes
     * (§10.2): the limit on sign-ins only slows guessing, this stops it. A right code clears it.
     */
    public const CODE_FAILURES = 10;
    /** How long a secret being set up waits for its first code. */
    private const PENDING_MS = 15 * 60_000;
    /** The operator's file is read once it has not changed for this long (it may be being written). */
    private const SETTLED_SECONDS = 5;
    /** After confirming who one is again (reauth), the weighty changes to others' accounts are open this long. */
    public const REAUTH_MS = 10 * 60_000;
    /**
     * The password hash of an account of another provider (external-login.md §6): no password matches
     * it (password_verify takes only hashes that start with "$"), so its name and a password never sign in.
     */
    public const NO_PASSWORD = '!external';
    /** The names made for accounts of another provider start so (externalName()). */
    public const EXTERNAL_PREFIX = 'ext-';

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
        /**
         * Failed sign-ins for all names together within the window, after which the sources that
         * failed in it are refused (one that has not failed is not: standalone.md §4.4.1)
         */
        private readonly int $allLimit = 1000,
        private readonly int $windowMs = 15 * 60_000,
        /** Options of password_hash; the tests make hashing cheap */
        private readonly array $hashOptions = [],
        /**
         * Failed sign-ins from one source within the window, after which it is refused: the old
         * limit of all names together, so that where everyone comes through one front no one is
         * refused sooner than before (§4.4.1)
         */
        private readonly int $sourceLimit = 100,
        /** Where this request comes from (sourceOf()): '' where it is not known (the command line) */
        private readonly string $source = '',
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
        // Sign-ins being checked or failed, by the name typed (whether or not it is someone's) and
        // where they came from (sourceOf(); '' not known), those past the window cleared at the next
        // attempt. The source has no index: on MySQL one would make it VARCHAR without its default
        // (MysqlSql::indexStatements), and an older version, put back, writes rows without it; the
        // rows are those of one window only.
        $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            at INTEGER NOT NULL,
            source TEXT NOT NULL DEFAULT ''
        )");
        if (!in_array('source', array_column($db->query('PRAGMA table_info(login_attempts)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $db->exec("ALTER TABLE login_attempts ADD COLUMN source TEXT NOT NULL DEFAULT ''");
        }
        $db->exec('CREATE INDEX IF NOT EXISTS login_attempts_name ON login_attempts (name, at)');
        // The second step (§10). One row per person who set it up or is setting it up: "secret" is
        // the one in use (null until a code from the app confirms one), "pending" the one being set
        // up. "last_step" is the time step of the last code taken: that code and older ones are not
        // taken again. The secret is kept as it is (the app needs it as it is to make codes).
        $db->exec('CREATE TABLE IF NOT EXISTS second_factors (
            user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE,
            secret TEXT,
            confirmed_at INTEGER,
            last_step INTEGER NOT NULL DEFAULT 0,
            failures INTEGER NOT NULL DEFAULT 0,
            missed INTEGER NOT NULL DEFAULT 0,
            pending TEXT,
            pending_at INTEGER
        )');
        // Only each code's hash; a used one keeps its row, with the time, until new ones are made.
        $db->exec('CREATE TABLE IF NOT EXISTS recovery_codes (
            id INTEGER PRIMARY KEY,
            user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE,
            code_hash TEXT NOT NULL,
            used_at INTEGER
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS recovery_codes_user ON recovery_codes (user)');
        // Beside each session (the sessions' table is not changed): what it was opened from, for the
        // person's own list, and whether the second step was passed when it was opened. A session of
        // someone with the second step that did not pass it is no session (§10.2).
        $db->exec('CREATE TABLE IF NOT EXISTS session_info (
            token_hash TEXT PRIMARY KEY,
            agent TEXT NOT NULL DEFAULT \'\',
            second INTEGER NOT NULL DEFAULT 0,
            confirmed_at INTEGER
        )');
        // Each person's language for the admin screens (admin-english.md §4.1): auto (the browser's),
        // ja or en; and the one last used, for the mail sent them while it is auto.
        $db->exec('CREATE TABLE IF NOT EXISTS account_prefs (
            name TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE,
            lang TEXT NOT NULL DEFAULT \'auto\',
            last_lang TEXT
        )');
        // Accounts of another provider (external-login.md §6): bound by the provider and its sub only,
        // never by a name or an address. One row per account; its user has no password (NO_PASSWORD).
        $db->exec('CREATE TABLE IF NOT EXISTS external_accounts (
            issuer TEXT NOT NULL,
            subject TEXT NOT NULL,
            user TEXT NOT NULL UNIQUE REFERENCES users(name) ON DELETE CASCADE,
            display TEXT NOT NULL DEFAULT \'\',
            created_at INTEGER NOT NULL,
            seen_at INTEGER NOT NULL,
            PRIMARY KEY (issuer, subject)
        )');
        // Files the operator put in the data folder that were acted on, so one that cannot be removed is not acted on again.
        $db->exec('CREATE TABLE IF NOT EXISTS operator_files (
            name TEXT PRIMARY KEY,
            stamp TEXT NOT NULL,
            at INTEGER NOT NULL
        )');
        // The access keys people give their AI agents (AccessKeys.php, docs/design/mcp.md §7): only
        // each key's SHA-256 is kept, as a session's token's. Made here, beside the sessions and never
        // by AccessKeys alone, so that whatever ends someone's sessions here (a new password, disabled,
        // the second step set up anew or taken off) ends their keys too, under the same write lock,
        // whether or not anything else of the keys was ever loaded (the command line's --reset-2fa).
        $db->exec("CREATE TABLE IF NOT EXISTS access_keys (
            id TEXT PRIMARY KEY,
            user TEXT NOT NULL REFERENCES users(name) ON DELETE CASCADE,
            label TEXT NOT NULL,
            scope TEXT NOT NULL CHECK (scope IN ('read', 'edit', 'publish')),
            key_hash TEXT NOT NULL UNIQUE,
            hint TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            expires_at INTEGER NOT NULL,
            last_used_at INTEGER,
            manage INTEGER NOT NULL DEFAULT 0
        )");
        // Whether the key also reads the admins' screens (mcp.md §2.2, 2026-12-31): a key made before is not
        // one, nor one an older version, put back, makes (its INSERT does not name the column).
        if (!in_array('manage', array_column($db->query('PRAGMA table_info(access_keys)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $db->exec('ALTER TABLE access_keys ADD COLUMN manage INTEGER NOT NULL DEFAULT 0');
        }
        $db->exec('CREATE INDEX IF NOT EXISTS access_keys_user ON access_keys (user)');
    }

    /** Where this request comes from (sourceOf()), for limits of other kinds (external-login.md §4). */
    public function source(): string
    {
        return $this->source;
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^' . self::NAME . '$/D', $name) === 1;
    }

    // Why a password cannot be used, or null. Characters are counted, bytes are what bcrypt reads.
    public static function passwordProblem(#[\SensitiveParameter] string $password): ?string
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

    public function addUser(string $name, string $role, #[\SensitiveParameter] string $password): array
    {
        // The names made for another provider's accounts are never this site's own (external-login.md §6).
        if (!self::validName($name) || str_starts_with($name, self::EXTERNAL_PREFIX)) {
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

    /** A person's language for the admin screens (admin-english.md §4.1): "auto" (the browser's), "ja" or "en". */
    public function langOf(string $name): string
    {
        $lang = $this->value('SELECT lang FROM account_prefs WHERE name = ?', [$name]);
        return Words::langOf($lang) ?? 'auto';
    }

    /** The language last used by a person (for the mail sent them while theirs is "auto"), or null. */
    public function lastLangOf(string $name): ?string
    {
        return Words::langOf($this->value('SELECT last_lang FROM account_prefs WHERE name = ?', [$name]));
    }

    /** Sets a person's language ("auto", or one WGE has). False for anything else, or no one of that name. */
    public function setLang(string $name, string $lang): bool
    {
        if (($lang !== 'auto' && Words::langOf($lang) === null) || $this->user($name) === null) {
            return false;
        }
        $this->run('INSERT OR IGNORE INTO account_prefs (name, lang) VALUES (?, \'auto\')', [$name]);
        $this->run('UPDATE account_prefs SET lang = ? WHERE name = ?', [$lang, $name]);
        return true;
    }

    /**
     * Notes the language a person last used (one WGE has; anything else is passed over). Never why a
     * sign-in fails: it comes after the session is made, whose cookie is still to be given (a database
     * locked at that moment is logged, and the language before stays).
     */
    public function noteLang(string $name, string $used): void
    {
        if (Words::langOf($used) === null) {
            return;
        }
        try {
            if ($this->user($name) === null) {
                return;
            }
            $this->run('INSERT OR IGNORE INTO account_prefs (name, lang) VALUES (?, \'auto\')', [$name]);
            $this->run('UPDATE account_prefs SET last_lang = ? WHERE name = ?', [$used, $name]);
        } catch (\PDOException $e) {
            error_log('wge: the language last used could not be noted: ' . Db::errorShown($e));
        }
    }

    /**
     * The first admin, made from the screen (Standalone's setup): only while there is no one. The
     * check and the write share the write lock, so two people at once cannot both make one; once
     * anyone is there, this answers "done" for good.
     */
    public function addFirstAdmin(string $name, #[\SensitiveParameter] string $password): array
    {
        if (!self::validName($name) || str_starts_with($name, self::EXTERNAL_PREFIX)) {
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

    /**
     * Everyone, with whether their account is another provider's (external, and its display name).
     *
     * @return list<array{name: string, role: string, disabled: bool, createdAt: int, secondFactor: bool, external?: true, display?: string}>
     */
    public function users(): array
    {
        $rows = $this->db->query('SELECT u.name, u.role, u.disabled, u.created_at, f.secret IS NOT NULL AS second, x.user AS external, x.display FROM users u LEFT JOIN second_factors f ON f.user = u.name LEFT JOIN external_accounts x ON x.user = u.name ORDER BY u.name')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => ['name' => $r['name'], 'role' => $r['role'], 'disabled' => (int) $r['disabled'] === 1, 'createdAt' => (int) $r['created_at'], 'secondFactor' => (int) $r['second'] === 1] + ($r['external'] !== null ? ['external' => true, 'display' => (string) $r['display']] : []), $rows);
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
            // Another provider's account takes its role from there at every sign-in (external-login.md §6).
            if ($this->isExternal($name)) {
                return ['ok' => false, 'reason' => 'external-account'];
            }
            if ($user['role'] === 'admin' && $role !== 'admin' && (int) $user['disabled'] === 0 && $this->enabledAdmins() <= 1) {
                return ['ok' => false, 'reason' => 'last-admin'];
            }
            $this->run('UPDATE users SET role = ? WHERE name = ?', [$role, $name]);
            return ['ok' => true, 'user' => $this->user($name)];
        });
    }

    // Disabling ends the person's sessions at once, and their access keys (mcp.md §2): enabled again,
    // they make new ones.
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
                $this->endKeys($name);
            }
            return ['ok' => true, 'user' => $this->user($name)];
        });
    }

    // A new password set for someone (by an admin, or their own through changePassword) ends all their
    // sessions, and their access keys: one made by whoever had the account must not outlive it (mcp.md §2).
    public function setPassword(string $name, #[\SensitiveParameter] string $password): array
    {
        if (($problem = self::passwordProblem($password)) !== null) {
            return ['ok' => false, 'reason' => $problem];
        }
        $hash = $this->hash($password);
        return $this->write(function () use ($name, $hash): array {
            if ($this->row('SELECT 1 FROM users WHERE name = ?', [$name]) === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            // No password for another provider's account (external-login.md §6).
            if ($this->isExternal($name)) {
                return ['ok' => false, 'reason' => 'external-account'];
            }
            $this->run('UPDATE users SET password_hash = ?, password_at = ? WHERE name = ?', [$hash, ($this->now)(), $name]);
            $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
            $this->endKeys($name);
            return ['ok' => true];
        });
    }

    // ------------------------------------------------------------ signing in

    /**
     * The same answer, after the same work, whether the name is someone's, someone disabled, or no one's.
     *
     * Someone with the second step set up (§10) needs a code too: without one, the answer is
     * "code-needed" (only once the password is right); with a wrong one, "code-failed". The
     * name's failures are cleared only when everything is right, so guessing codes counts against
     * the same limit as guessing passwords, and a right password does not start the count again.
     *
     * @return array{ok: true, token: string, account: array}|array{ok: false, reason: 'login-failed'|'throttled'|'code-needed'|'code-failed'|'code-locked'}
     */
    public function signIn(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code = null, string $agent = ''): array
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
        $second = $this->hasSecondFactor($key);
        if ($second) {
            if ($code === null || trim($code) === '') {
                // Nothing guessed here but the password, which was right: only this attempt is taken back.
                $this->forgetAttempt($attempt);
                return ['ok' => false, 'reason' => 'code-needed'];
            }
            $taken = $this->takeCode($key, $code);
            if ($taken !== 'ok') {
                // The attempt stays recorded as a failure, as a wrong password's does.
                return ['ok' => false, 'reason' => $taken === 'locked' ? 'code-locked' : 'code-failed'];
            }
        }
        $this->run('DELETE FROM login_attempts WHERE name = ?', [$key]);
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT, $this->hashOptions)) {
            $this->run('UPDATE users SET password_hash = ? WHERE name = ?', [$this->hash($password), $key]);
        }
        // Marked only when a code was taken: should the second step be set up while this was being
        // answered, an unmarked session is no session (session()).
        return ['ok' => true, 'token' => $this->newSession($key, $agent, $second), 'account' => self::account($key, (string) $user['role'])];
    }

    /**
     * A session for someone whose passkey was just verified (Passkeys.php, passkey.md §2.2): it
     * counts as both steps, as a password with a code does, and the name's failures are cleared as
     * that clears them. Null when there is no such person or they are disabled.
     *
     * @return array{token: string, account: array}|null
     */
    public function openVerified(string $name, string $agent = ''): ?array
    {
        $user = $this->row('SELECT role, disabled FROM users WHERE name = ?', [$name]);
        if ($user === null || (int) $user['disabled'] === 1) {
            return null;
        }
        $this->run('DELETE FROM login_attempts WHERE name = ?', [$name]);
        return ['token' => $this->newSession($name, $agent, true), 'account' => self::account($name, (string) $user['role'])];
    }

    // ------------------------------------------------------------ accounts of another provider (external-login.md §6)

    /** The name made for the account of $sub at $issuer: never from a claim (a name or an address). */
    public static function externalName(string $issuer, string $sub): string
    {
        $bits = '';
        foreach (str_split(substr(hash('sha256', $issuer . "\n" . $sub, true), 0, 8)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split(substr($bits, 0, 60), 5) as $five) {
            $out .= strtolower(self::BASE32[bindec($five)]);
        }
        return self::EXTERNAL_PREFIX . $out;
    }

    public function isExternal(string $name): bool
    {
        return $this->value('SELECT 1 FROM external_accounts WHERE user = ?', [$name]) !== null;
    }

    /** The provider and display name of another provider's account, or null for one of this site's own. */
    public function externalOf(string $name): ?array
    {
        $row = $this->row('SELECT issuer, display FROM external_accounts WHERE user = ?', [$name]);
        return $row === null ? null : ['issuer' => (string) $row['issuer'], 'display' => (string) $row['display']];
    }

    /**
     * A session for whom another provider said it is (ExternalLogin::finish, external-login.md §6): the
     * account bound to $issuer and $identity's sub, made at the first sign-in (with no password), its
     * role written again from $identity's every time. Refused: "disabled" (made unusable here, and
     * not made again), "name-taken" (an account of this site's own has the name made for it: never
     * joined), "last-admin" (the role taken would leave no admin). The session counts as having passed
     * the second step (the provider's, required by the settings: §6.1).
     *
     * @param array{sub: string, name: string, role: string} $identity
     * @return array{ok: true, token: string, account: array, made: bool}|array{ok: false, reason: string}
     */
    public function openExternal(string $issuer, array $identity, string $agent = ''): array
    {
        $role = $identity['role'];
        if (!isset(self::ROLES[$role])) {
            return ['ok' => false, 'reason' => 'no-role'];
        }
        return $this->write(function () use ($issuer, $identity, $role, $agent): array {
            $now = ($this->now)();
            $name = $this->value('SELECT user FROM external_accounts WHERE issuer = ? AND subject = ?', [$issuer, $identity['sub']]);
            $made = false;
            if ($name === null) {
                $name = self::externalName($issuer, $identity['sub']);
                if ($this->row('SELECT 1 FROM users WHERE name = ?', [$name]) !== null) {
                    return ['ok' => false, 'reason' => 'name-taken'];
                }
                $this->run('INSERT INTO users (name, password_hash, role, disabled, created_at, password_at) VALUES (?, ?, ?, 0, ?, ?)', [$name, self::NO_PASSWORD, $role, $now, $now]);
                $this->run('INSERT INTO external_accounts (issuer, subject, user, display, created_at, seen_at) VALUES (?, ?, ?, ?, ?, ?)', [$issuer, $identity['sub'], $name, $identity['name'], $now, $now]);
                $made = true;
            } else {
                $name = (string) $name;
                $user = $this->row('SELECT role, disabled FROM users WHERE name = ?', [$name]);
                if ($user === null || (int) $user['disabled'] === 1) {
                    return ['ok' => false, 'reason' => 'disabled'];
                }
                if ($user['role'] === 'admin' && $role !== 'admin' && $this->enabledAdmins() <= 1) {
                    return ['ok' => false, 'reason' => 'last-admin'];
                }
                $this->run('UPDATE users SET role = ? WHERE name = ?', [$role, $name]);
                $this->run('UPDATE external_accounts SET display = ?, seen_at = ? WHERE issuer = ? AND subject = ?', [$identity['name'], $now, $issuer, $identity['sub']]);
            }
            return ['ok' => true, 'token' => $this->newSession($name, $agent, true), 'account' => self::account($name, $role), 'made' => $made];
        });
    }

    /**
     * Every session of the account bound to $issuer and $sub ended (its role was taken away at the
     * provider: external-login.md §10, 2), and its access keys: its role here is left as it was, which
     * a key would go on using (mcp.md §2, the safe side). The name, or null when there is no such account.
     */
    public function endExternal(string $issuer, string $sub): ?string
    {
        $name = $this->value('SELECT user FROM external_accounts WHERE issuer = ? AND subject = ?', [$issuer, $sub]);
        if ($name === null) {
            return null;
        }
        $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
        $this->endKeys((string) $name);
        return (string) $name;
    }

    /**
     * Who one is confirmed again at the provider (external-login.md §7): the session whose token hashes
     * to $sessionHash, still open, is the account bound to $issuer and $sub; then its weighty changes
     * are open for REAUTH_MS, as after confirmIdentity. Refused: "session" (over), "other-person".
     */
    public function confirmExternal(string $sessionHash, string $issuer, string $sub): array
    {
        $now = ($this->now)();
        $row = $this->row('SELECT s.token_hash, s.user, s.created_at, s.seen_at, u.disabled FROM sessions s JOIN users u ON u.name = s.user WHERE s.token_hash = ?', [$sessionHash]);
        if ($row === null || !hash_equals((string) $row['token_hash'], $sessionHash) || (int) $row['disabled'] === 1 || $now - (int) $row['seen_at'] >= $this->idleMs || $now - (int) $row['created_at'] >= $this->lifetimeMs) {
            return ['ok' => false, 'reason' => 'session'];
        }
        $bound = $this->value('SELECT user FROM external_accounts WHERE issuer = ? AND subject = ?', [$issuer, $sub]);
        if ($bound === null || $bound !== $row['user']) {
            return ['ok' => false, 'reason' => 'other-person'];
        }
        $this->run('INSERT OR IGNORE INTO session_info (token_hash, agent, second) VALUES (?, \'\', 0)', [$sessionHash]);
        $this->run('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?', [$now, $sessionHash]);
        return ['ok' => true, 'name' => (string) $row['user']];
    }

    // One's own new password needs the one in use, and ends every session of theirs; the one
    // asking gets a new session (signing in again, in effect), marked as theirs was ($token's):
    // never more than it was, so a session that did not pass the second step does not become one.
    public function changePassword(string $name, #[\SensitiveParameter] string $current, #[\SensitiveParameter] string $password, string $agent = '', #[\SensitiveParameter] string $token = '', #[\SensitiveParameter] ?string $code = null): array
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
        // With the second step, a code of it too: an open screen and the password alone do not
        // shut the person out (§10.4).
        if ($this->hasSecondFactor($name)) {
            $taken = $code === null || trim($code) === '' ? 'failed' : $this->takeCode($name, $code);
            if ($taken !== 'ok') {
                return ['ok' => false, 'reason' => $taken === 'locked' ? 'code-locked' : 'current-code-failed'];
            }
        }
        $this->run('DELETE FROM login_attempts WHERE id = ?', [$attempt]);
        $second = $this->passedSecond($token);
        $done = $this->setPassword($name, $password);
        if (!$done['ok']) {
            return $done;
        }
        return ['ok' => true, 'token' => $this->newSession($name, $agent, $second), 'account' => self::account($name, (string) $user['role'])];
    }

    /**
     * The account of the session with this token, or null when there is none or it is over. $touch
     * false reads it without counting it as used (the editor's beat that tells who else has a page
     * open, editor-ux.md §6.1: a tab left open never keeps a session from its two hours left alone).
     */
    public function session(#[\SensitiveParameter] string $token, bool $touch = true): ?array
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = $this->row('SELECT s.token_hash, s.user, s.created_at, s.seen_at, u.role, u.disabled, i.second, f.secret IS NOT NULL AS has_second FROM sessions s JOIN users u ON u.name = s.user LEFT JOIN session_info i ON i.token_hash = s.token_hash LEFT JOIN second_factors f ON f.user = s.user WHERE s.token_hash = ?', [$hash]);
        if ($row === null || !hash_equals((string) $row['token_hash'], $hash)) {
            return null;
        }
        $now = ($this->now)();
        // Someone with the second step has only sessions that passed it (one opened in a race with
        // setting it up did not, §10.2).
        $unpassed = (int) $row['has_second'] === 1 && (int) ($row['second'] ?? 0) !== 1;
        if ($unpassed || (int) $row['disabled'] === 1) {
            $this->run('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
            return null;
        }
        // Over by time: refused whether or not the row goes now. Its time only grows, so a row left
        // because another write held the lock is refused again and taken by a later request
        // (standalone.md §4.2.1).
        if ($now - (int) $row['seen_at'] >= $this->idleMs || $now - (int) $row['created_at'] >= $this->lifetimeMs) {
            $this->writeUnlessBusy('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
            return null;
        }
        // The time of use is not worth waiting long for (#383): with another write holding the lock
        // past TOUCH_WAIT_MS, it is left to the next request, which tries again (standalone.md §4.2.1).
        if ($touch && $now - (int) $row['seen_at'] >= self::TOUCH_EVERY) {
            $this->writeUnlessBusy('UPDATE sessions SET seen_at = ? WHERE token_hash = ?', [$now, $hash]);
        }
        return self::account((string) $row['user'], (string) $row['role']);
    }

    /**
     * One confirms who one is again (the password, and a code of the second step if one has it),
     * counted as signing in is; the weighty changes to others' accounts are then open to this
     * session for REAUTH_MS (§10.6). A screen left open is not enough to make an admin.
     */
    public function confirmIdentity(string $name, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $current = null): array
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        $checked = $this->checkOwnPassword($name, $password, $current);
        if (!$checked['ok']) {
            return $checked;
        }
        $hash = hash('sha256', $token);
        $this->run('INSERT OR IGNORE INTO session_info (token_hash, agent, second) VALUES (?, \'\', 0)', [$hash]);
        $this->run('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?', [($this->now)(), $hash]);
        return ['ok' => true, 'until' => ($this->now)() + self::REAUTH_MS];
    }

    /**
     * One's password, and a code of one's second step if one has it, checked and counted as signing
     * in is, without opening the window confirmIdentity opens: for one weighty change at a time
     * (adding a passkey, passkey.md §2.8). Answers ok, or why not.
     */
    public function checkOwn(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $current = null): array
    {
        return $this->checkOwnPassword($name, $password, $current);
    }

    /**
     * Why the session of $token may not make a long held right for $name now, or null: it is no
     * session of $name's, over, or its person disabled ("unauthenticated", as session() refuses it), or
     * who it is was not confirmed within REAUTH_MS ("reauth", as identityConfirmed()). Read only, for a
     * caller inside its write lock (AccessKeys::issue, mcp.md §3.1): what ends the sessions (a new
     * password, disabled, the second step) takes that lock too, so nothing ends them between this read
     * and the caller's write. The checks of the request before it (the gate, reauth) were outside it.
     */
    public function standing(string $name, #[\SensitiveParameter] string $token): ?string
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return 'unauthenticated';
        }
        $hash = hash('sha256', $token);
        $row = $this->row('SELECT s.token_hash, s.user, s.created_at, s.seen_at, u.disabled, i.second, i.confirmed_at, f.secret IS NOT NULL AS has_second FROM sessions s JOIN users u ON u.name = s.user LEFT JOIN session_info i ON i.token_hash = s.token_hash LEFT JOIN second_factors f ON f.user = s.user WHERE s.token_hash = ?', [$hash]);
        $now = ($this->now)();
        if ($row === null || !hash_equals((string) $row['token_hash'], $hash) || $row['user'] !== $name || (int) $row['disabled'] === 1
            || ((int) $row['has_second'] === 1 && (int) ($row['second'] ?? 0) !== 1)
            || $now - (int) $row['seen_at'] >= $this->idleMs || $now - (int) $row['created_at'] >= $this->lifetimeMs) {
            return 'unauthenticated';
        }
        return $row['confirmed_at'] !== null && $now - (int) $row['confirmed_at'] < self::REAUTH_MS ? null : 'reauth';
    }

    /** Whether the session with this token confirmed who it is within REAUTH_MS. */
    public function identityConfirmed(#[\SensitiveParameter] string $token): bool
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return false;
        }
        $at = $this->value('SELECT confirmed_at FROM session_info WHERE token_hash = ?', [hash('sha256', $token)]);
        return $at !== null && ($this->now)() - (int) $at < self::REAUTH_MS;
    }

    /** Whether the session with this token passed the second step when it was opened. */
    public function passedSecond(#[\SensitiveParameter] string $token): bool
    {
        return preg_match(self::TOKEN, $token) === 1
            && (int) $this->value('SELECT second FROM session_info WHERE token_hash = ?', [hash('sha256', $token)]) === 1;
    }

    public function signOut(#[\SensitiveParameter] string $token): void
    {
        if (preg_match(self::TOKEN, $token) === 1) {
            $this->run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
    }

    // ------------------------------------------------------------ one's own sessions (§10.5)

    /**
     * One's own sessions that are not over, newest first. Each is named by the start of its token's
     * hash (never the token), with what it was opened from; the one asking is marked.
     *
     * @return list<array{id: string, createdAt: int, seenAt: int, agent: string, current: bool}>
     */
    public function sessionsOf(string $name, #[\SensitiveParameter] string $token): array
    {
        $this->clearSessions();
        $here = preg_match(self::TOKEN, $token) === 1 ? hash('sha256', $token) : '';
        $stmt = $this->db->prepare('SELECT s.token_hash, s.created_at, s.seen_at, a.agent FROM sessions s LEFT JOIN session_info a ON a.token_hash = s.token_hash WHERE s.user = ? ORDER BY s.created_at DESC, s.token_hash');
        $stmt->execute([$name]);
        return array_map(static fn (array $r): array => [
            'id' => substr((string) $r['token_hash'], 0, 16),
            'createdAt' => (int) $r['created_at'],
            'seenAt' => (int) $r['seen_at'],
            'agent' => (string) ($r['agent'] ?? ''),
            'current' => hash_equals((string) $r['token_hash'], $here),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Ends one of one's own sessions; the one asking ends by signing out instead. */
    public function endSession(string $name, string $id, #[\SensitiveParameter] string $token): array
    {
        if (preg_match('/^' . self::SESSION_ID . '$/D', $id) !== 1) {
            return ['ok' => false, 'reason' => 'no-session'];
        }
        $here = preg_match(self::TOKEN, $token) === 1 ? hash('sha256', $token) : '';
        if ($here !== '' && str_starts_with($here, $id)) {
            return ['ok' => false, 'reason' => 'current-session'];
        }
        $stmt = $this->db->prepare('DELETE FROM sessions WHERE user = ? AND substr(token_hash, 1, 16) = ? AND token_hash <> ?');
        $stmt->execute([$name, $id, $here]);
        return $stmt->rowCount() > 0 ? ['ok' => true] : ['ok' => false, 'reason' => 'no-session'];
    }

    /** Ends all of one's own sessions but the one asking ("ほかの端末をすべてログアウト"). */
    public function endOtherSessions(string $name, #[\SensitiveParameter] string $token): array
    {
        $here = preg_match(self::TOKEN, $token) === 1 ? hash('sha256', $token) : '';
        $stmt = $this->db->prepare('DELETE FROM sessions WHERE user = ? AND token_hash <> ?');
        $stmt->execute([$name, $here]);
        return ['ok' => true, 'ended' => $stmt->rowCount()];
    }

    // ------------------------------------------------------------ the second step (§10)

    /** Whether this person signs in with a code too (a secret confirmed by the app). */
    public function hasSecondFactor(string $name): bool
    {
        return $this->value('SELECT 1 FROM second_factors WHERE user = ? AND secret IS NOT NULL', [$name]) !== null;
    }

    /**
     * For the person's own page: whether it is set up, since when, how many recovery codes are left
     * unused, and whether a new secret is waiting for its first code.
     *
     * "missed" is how many wrong codes came before the last right one (someone may know the password).
     *
     * @return array{on: bool, since: int|null, codesLeft: int, pending: bool, missed: int}
     */
    public function secondFactorState(string $name): array
    {
        $row = $this->row('SELECT secret, confirmed_at, pending, missed FROM second_factors WHERE user = ?', [$name]);
        $on = $row !== null && $row['secret'] !== null;
        return [
            'on' => $on,
            'since' => $on ? (int) $row['confirmed_at'] : null,
            'codesLeft' => $on ? (int) $this->value('SELECT COUNT(*) FROM recovery_codes WHERE user = ? AND used_at IS NULL', [$name]) : 0,
            'pending' => $row !== null && $row['pending'] !== null,
            'missed' => $on ? (int) $row['missed'] : 0,
        ];
    }

    /**
     * A new secret, kept as "pending" until a code made from it confirms it (confirmSecondFactor).
     * One in use keeps working until then, so starting again and stopping half-way locks no one out.
     *
     * @return array{ok: true, secret: string}|array{ok: false, reason: string}
     */
    public function beginSecondFactor(string $name): array
    {
        // Another provider's account passes its second step there (external-login.md §6.1).
        if ($this->isExternal($name)) {
            return ['ok' => false, 'reason' => 'external-account'];
        }
        $secret = self::base32Encode(random_bytes(20));
        return $this->write(function () use ($name, $secret): array {
            if ($this->row('SELECT 1 FROM users WHERE name = ?', [$name]) === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            $this->run('INSERT OR IGNORE INTO second_factors (user, last_step) VALUES (?, 0)', [$name]);
            $this->run('UPDATE second_factors SET pending = ?, pending_at = ? WHERE user = ?', [$secret, ($this->now)(), $name]);
            return ['ok' => true, 'secret' => $secret];
        });
    }

    /**
     * The pending secret confirmed with one's password and a code from the app: it becomes the one in
     * use, new recovery codes are made (shown once), and every session of theirs ends, since they were
     * opened without it; the one asking gets a new session. Someone who has one in use already gives a
     * code of it too ($current; a recovery code does), so a password alone does not move it to another
     * phone. The password and that code are counted as signing in is.
     *
     * @return array{ok: true, token: string, account: array, codes: list<string>}|array{ok: false, reason: string}
     */
    public function confirmSecondFactor(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code, string $agent = '', #[\SensitiveParameter] ?string $current = null): array
    {
        $attempt = $this->beginAttempt($name);
        if ($attempt === null) {
            return ['ok' => false, 'reason' => 'throttled'];
        }
        $user = $this->row('SELECT name, password_hash, role, disabled FROM users WHERE name = ?', [$name]);
        if (!$this->passwordMatches($password, $user)) {
            return ['ok' => false, 'reason' => 'wrong-password'];
        }
        $plain = self::plainCode($code);
        // The new code and the deadline are checked before the code in use is taken, all under one
        // lock: a mistyped new code does not use up a recovery code. A wrong new code guesses nothing
        // (the secret is the one this person was just given).
        $done = $this->write(function () use ($name, $plain, $current): array {
            $row = $this->row('SELECT pending, pending_at, secret FROM second_factors WHERE user = ?', [$name]);
            if ($row === null || $row['pending'] === null || ($this->now)() - (int) $row['pending_at'] > self::PENDING_MS) {
                return ['ok' => false, 'reason' => 'no-pending'];
            }
            $step = preg_match('/^\d{6}$/D', $plain) === 1 ? $this->matchStep((string) $row['pending'], $plain, 0) : null;
            if ($step === null) {
                return ['ok' => false, 'reason' => 'code-failed'];
            }
            if ($row['secret'] !== null) {
                $taken = $current === null || trim($current) === '' ? 'failed' : $this->takeCodeLocked($name, $current);
                if ($taken !== 'ok') {
                    // Committed, so a wrong code in use is counted (failures) as at signing in.
                    return ['ok' => true, 'refused' => $taken === 'locked' ? 'code-locked' : 'current-code-failed'];
                }
            }
            $this->run('UPDATE second_factors SET secret = pending, confirmed_at = ?, last_step = ?, failures = 0, missed = 0, pending = NULL, pending_at = NULL WHERE user = ?', [($this->now)(), $step, $name]);
            $codes = $this->makeRecoveryCodes($name);
            $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
            // And the access keys, made without it (or with the phone it moves from): one who had the
            // password alone and made a key would otherwise keep it past the second step (mcp.md §2).
            $this->endKeys($name);
            return ['ok' => true, 'codes' => $codes];
        });
        if (isset($done['refused'])) {
            // The attempt stays recorded as a failure.
            return ['ok' => false, 'reason' => $done['refused']];
        }
        $this->forgetAttempt($attempt);
        if (!$done['ok']) {
            return $done;
        }
        return ['ok' => true, 'token' => $this->newSession($name, $agent, true), 'account' => self::account($name, (string) $user['role']), 'codes' => $done['codes']];
    }

    /** New recovery codes in place of all the old ones, with one's password and a code (counted as signing in is). */
    public function newRecoveryCodes(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $current = null): array
    {
        if (!$this->hasSecondFactor($name)) {
            return ['ok' => false, 'reason' => 'no-second-factor'];
        }
        $checked = $this->checkOwnPassword($name, $password, $current);
        if (!$checked['ok']) {
            return $checked;
        }
        return $this->write(function () use ($name): array {
            if (!$this->hasSecondFactor($name)) {
                return ['ok' => false, 'reason' => 'no-second-factor'];
            }
            return ['ok' => true, 'codes' => $this->makeRecoveryCodes($name)];
        });
    }

    /** Taken off by its owner, with the password and a code. Standalone allows it only where it is not required. */
    public function removeSecondFactor(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $current = null): array
    {
        if (!$this->hasSecondFactor($name)) {
            return ['ok' => false, 'reason' => 'no-second-factor'];
        }
        $checked = $this->checkOwnPassword($name, $password, $current);
        if (!$checked['ok']) {
            return $checked;
        }
        return $this->write(function () use ($name): array {
            $this->clearSecondFactor($name);
            return ['ok' => true];
        });
    }

    /**
     * Taken off for someone who lost their phone and their recovery codes: by an admin, from the
     * command line, or by the operator's file (§10.6). Their sessions end; where it is required,
     * they set it up again right after signing in with their password.
     */
    public function resetSecondFactor(string $name): array
    {
        return $this->write(function () use ($name): array {
            if ($this->row('SELECT 1 FROM users WHERE name = ?', [$name]) === null) {
                return ['ok' => false, 'reason' => 'no-user'];
            }
            $this->clearSecondFactor($name);
            $this->run('DELETE FROM sessions WHERE user = ?', [$name]);
            // Taken off for one who lost their phone (or by an admin who found the account taken): the
            // keys go with the sessions, whoever made them (mcp.md §2).
            $this->endKeys($name);
            return ['ok' => true];
        });
    }

    /**
     * The operator's file of names whose second step is taken off (§10.6), for a server with no
     * command line: acted on once for each content of the file, then removed when it can be (one
     * left in place is not acted on again). Returns the names taken off now.
     *
     * @return list<string>
     */
    public function resetFromFile(string $file): array
    {
        // What PHP remembers of the file is from before (one replaced since keeps its old size on
        // PHP 8.3.6, whose touch() leaves that standing): look again before any check.
        clearstatcache(true, $file);
        if (!is_file($file) || !is_readable($file) || filesize($file) > 4096) {
            return [];
        }
        // One being written (over FTP, say) could be read half-way: "chief2" read as "chief".
        if (time() - (int) filemtime($file) < self::SETTLED_SECONDS) {
            return [];
        }
        $text = (string) file_get_contents($file);
        $stamp = hash('sha256', $text) . ':' . (string) filemtime($file);
        $key = basename($file);
        if ($this->value('SELECT stamp FROM operator_files WHERE name = ?', [$key]) === $stamp) {
            @unlink($file);
            return [];
        }
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $done = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $name = strtolower(trim($line));
            if ($name !== '' && self::validName($name) && $this->resetSecondFactor($name)['ok']) {
                $done[] = $name;
            }
        }
        $this->run('INSERT OR REPLACE INTO operator_files (name, stamp, at) VALUES (?, ?, ?)', [$key, $stamp, ($this->now)()]);
        @unlink($file);
        return array_values(array_unique($done));
    }

    /**
     * A TOTP code (RFC 6238 with HMAC-SHA-1, as authenticator apps make by default) for a time step.
     * $key is the secret's bytes.
     */
    public static function totp(#[\SensitiveParameter] string $key, int $step, int $digits = 6): string
    {
        $mac = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($mac[19]) & 0x0f;
        $number = ((ord($mac[$offset]) & 0x7f) << 24) | (ord($mac[$offset + 1]) << 16) | (ord($mac[$offset + 2]) << 8) | ord($mac[$offset + 3]);
        return str_pad((string) ($number % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** Bytes as base32 (RFC 4648) without padding: how authenticator apps take a secret. */
    public static function base32Encode(#[\SensitiveParameter] string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $bytes === '' ? '' : $out;
    }

    /** Base32 back to bytes, spaces and case aside; null when it is not base32. */
    public static function base32Decode(#[\SensitiveParameter] string $text): ?string
    {
        $text = strtoupper(str_replace([' ', '-', '='], '', $text));
        if (preg_match('/^[A-Z2-7]*$/D', $text) !== 1) {
            return null;
        }
        $bits = '';
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(strpos(self::BASE32, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $text === '' ? '' : $out;
    }

    // A code: six digits from the app (a step after the last one taken, so a code seen over someone's
    // shoulder does not work again), or an unused recovery code, used up here. Under the write lock,
    // so one code sent twice at once is taken once. Wrong codes in a row are counted, and after
    // CODE_FAILURES the app's codes are not taken any more, only recovery codes; a right code clears
    // the count. Answers "ok", "failed" or "locked" (the app's codes are not taken now).
    private function takeCode(string $name, #[\SensitiveParameter] string $code): string
    {
        return $this->write(fn (): array => ['ok' => true, 'taken' => $this->takeCodeLocked($name, $code)])['taken'];
    }

    // takeCode's work, for a caller that holds the write lock already.
    private function takeCodeLocked(string $name, #[\SensitiveParameter] string $code): string
    {
        $plain = self::plainCode($code);
        return (function () use ($name, $plain): array {
            $row = $this->row('SELECT secret, last_step, failures FROM second_factors WHERE user = ? AND secret IS NOT NULL', [$name]);
            if ($row === null) {
                return ['ok' => true, 'taken' => 'failed'];
            }
            $locked = (int) $row['failures'] >= self::CODE_FAILURES;
            $taken = false;
            if (preg_match('/^\d{6}$/D', $plain) === 1 && !$locked) {
                $step = $this->matchStep((string) $row['secret'], $plain, (int) $row['last_step']);
                if ($step !== null) {
                    $this->run('UPDATE second_factors SET last_step = ? WHERE user = ?', [$step, $name]);
                    $taken = true;
                }
            } elseif (preg_match('/^[a-z2-7]{10}$/D', $plain) === 1) {
                $stmt = $this->db->prepare('UPDATE recovery_codes SET used_at = ? WHERE user = ? AND code_hash = ? AND used_at IS NULL');
                $stmt->execute([($this->now)(), $name, hash('sha256', $plain)]);
                $taken = $stmt->rowCount() === 1;
            }
            if ($taken) {
                // How many wrong ones came before this right one is kept, for the person's page.
                $this->run('UPDATE second_factors SET missed = failures, failures = 0 WHERE user = ?', [$name]);
                return ['ok' => true, 'taken' => 'ok'];
            }
            $this->run('UPDATE second_factors SET failures = failures + 1 WHERE user = ?', [$name]);
            return ['ok' => true, 'taken' => (int) $row['failures'] + 1 >= self::CODE_FAILURES ? 'locked' : 'failed'];
        })()['taken'];
    }

    // The time step whose code this is (now, or one step either side), when it is after $after; else null.
    private function matchStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $after): ?int
    {
        $key = self::base32Decode($secret);
        if ($key === null || $key === '') {
            return null;
        }
        $now = intdiv(($this->now)(), 1000 * self::TOTP_PERIOD);
        $found = null;
        // All three are made, whichever matches, so the time taken does not tell which.
        for ($d = -self::TOTP_DRIFT; $d <= self::TOTP_DRIFT; $d++) {
            $step = $now + $d;
            if (hash_equals(self::totp($key, $step), $code) && $step > $after && $found === null) {
                $found = $step;
            }
        }
        return $found;
    }

    // Codes as people type them: spaces and hyphens aside, in lower case.
    private static function plainCode(#[\SensitiveParameter] string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/u', '', $code));
    }

    // Ten new codes in place of all the old ones, kept as hashes; shown once, as "abcde-fghij".
    private function makeRecoveryCodes(string $name): array
    {
        $this->run('DELETE FROM recovery_codes WHERE user = ?', [$name]);
        $alphabet = strtolower(self::BASE32);
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $plain = '';
            for ($j = 0; $j < 10; $j++) {
                $plain .= $alphabet[random_int(0, 31)];
            }
            $this->run('INSERT INTO recovery_codes (user, code_hash) VALUES (?, ?)', [$name, hash('sha256', $plain)]);
            $codes[] = substr($plain, 0, 5) . '-' . substr($plain, 5);
        }
        return $codes;
    }

    private function clearSecondFactor(string $name): void
    {
        $this->run('DELETE FROM second_factors WHERE user = ?', [$name]);
        $this->run('DELETE FROM recovery_codes WHERE user = ?', [$name]);
    }

    /**
     * Every access key of $name gone (mcp.md §2), where all their sessions end: here in the caller's
     * write lock, beside the sessions; and by Passkeys where an admin takes someone's passkeys off
     * (every session of theirs ended, passkey.md §2.8). Signing out and ending one's other sessions keep
     * them (a key is no browser). AccessKeys::removeAll is the same, for the keys' own ways.
     */
    public function endKeys(string $name): void
    {
        $this->run('DELETE FROM access_keys WHERE user = ?', [$name]);
    }

    /**
     * An access key's time of use (AccessKeys::verify, mcp.md §2): written as a session's is, given up
     * when another holds the lock past TOUCH_WAIT_MS (writeUnlessBusy, standalone.md §4.2.1), so that an
     * agent's saves do not each wait for the lock. Whether it was written.
     */
    public function keyUsed(string $id, int $at): bool
    {
        return $this->writeUnlessBusy('UPDATE access_keys SET last_used_at = ? WHERE id = ?', [$at, $id]);
    }

    // One's own password for changes to one's own second step, and a code of the one in use when
    // there is one ($current): both counted as signing in is. Answers the person's role when right.
    private function checkOwnPassword(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $current = null): array
    {
        $attempt = $this->beginAttempt($name);
        if ($attempt === null) {
            return ['ok' => false, 'reason' => 'throttled'];
        }
        $user = $this->row('SELECT name, password_hash, role, disabled FROM users WHERE name = ?', [$name]);
        if (!$this->passwordMatches($password, $user)) {
            return ['ok' => false, 'reason' => 'wrong-password'];
        }
        if ($this->hasSecondFactor($name)) {
            $taken = $current === null || trim($current) === '' ? 'failed' : $this->takeCode($name, $current);
            if ($taken !== 'ok') {
                return ['ok' => false, 'reason' => $taken === 'locked' ? 'code-locked' : 'current-code-failed'];
            }
        }
        $this->forgetAttempt($attempt);
        return ['ok' => true, 'role' => (string) $user['role']];
    }

    // ------------------------------------------------------------ helpers

    // Counts the failures within the window and, when under the limits, records this attempt as
    // one (removed if it succeeds), under the write lock: attempts sent together are all counted.
    // The limits (standalone.md §4.4.1): the name's, the source's, and the whole's, which refuses
    // only a source that has failed in the window, so that no one can shut out everyone.
    // Returns the attempt's id, or null when refused. Old attempts are cleared here.
    private function beginAttempt(string $key): ?int
    {
        return $this->write(function () use ($key): array {
            $now = ($this->now)();
            $this->run('DELETE FROM login_attempts WHERE at <= ?', [$now - $this->windowMs]);
            $forName = (int) $this->value('SELECT COUNT(*) FROM login_attempts WHERE name = ?', [$key]);
            $forSource = (int) $this->value('SELECT COUNT(*) FROM login_attempts WHERE source = ?', [$this->source]);
            $forAll = (int) $this->value('SELECT COUNT(*) FROM login_attempts', []);
            if ($forName >= $this->nameLimit || $forSource >= $this->sourceLimit || ($forAll >= $this->allLimit && $forSource > 0)) {
                return ['ok' => true, 'id' => null];
            }
            $this->run('INSERT INTO login_attempts (name, at, source) VALUES (?, ?, ?)', [$key, $now, $this->source]);
            return ['ok' => true, 'id' => (int) $this->db->lastInsertId()];
        })['id'];
    }

    // ------------------------------------------------------------ where a request comes from (§4.4.1)

    /**
     * The source a request is counted under: REMOTE_ADDR, or, when it is one of the fronts the
     * operator named ($trusted, from proxies()), the right-most address of X-Forwarded-For that is
     * not one of them (each front adds the address it was sent from on the right; what is left of
     * the first one not named, anyone could have written). IPv4 as it is (also written in IPv6),
     * IPv6 by its /64 ("2001:db8:1:2::/64"). '' where there is none or it is not an address.
     *
     * @param array<string, mixed> $server $_SERVER
     * @param list<array{0: string, 1: int}> $trusted
     */
    public static function sourceOf(array $server, array $trusted): string
    {
        $remote = self::address((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === null) {
            return '';
        }
        $from = $remote;
        if ($trusted !== [] && self::within($remote, $trusted)) {
            $hops = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
            foreach (array_reverse($hops) as $hop) {
                $one = self::address($hop);
                if ($one === null) {
                    // Not an address: nothing further left is read (REMOTE_ADDR, or the last front named).
                    break;
                }
                $from = $one;
                if (!self::within($one, $trusted)) {
                    break;
                }
            }
            if (self::within($from, $trusted)) {
                $from = $remote;
            }
        }
        if (strlen($from) === 4) {
            return (string) inet_ntop($from);
        }
        return inet_ntop(substr($from, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * The fronts trusted to say where a request comes from (settings' trustedProxies: addresses and
     * CIDRs, as a list or separated by commas): [address's bytes, prefix length] each. Null where one
     * is neither.
     *
     * @param string|list<mixed> $setting
     * @return list<array{0: string, 1: int}>|null
     */
    public static function proxies(string|array $setting): ?array
    {
        $items = is_array($setting) ? $setting : explode(',', $setting);
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                return null;
            }
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            [$host, $bits] = str_contains($item, '/') ? explode('/', $item, 2) : [$item, null];
            $bytes = self::address($host);
            if ($bytes === null) {
                return null;
            }
            $most = strlen($bytes) * 8;
            if ($bits !== null && preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $bits) !== 1) {
                return null;
            }
            $length = $bits === null ? $most : (int) $bits;
            if ($length > $most) {
                return null;
            }
            $out[] = [$bytes, $length];
        }
        return $out;
    }

    // An address's bytes (4 for IPv4, IPv4 written in IPv6 as ::ffff:a.b.c.d included; 16 for IPv6), or null.
    private static function address(string $text): ?string
    {
        $text = trim($text, " \t[]");
        if ($text === '' || preg_match('/^[0-9A-Fa-f:.]+$/D', $text) !== 1) {
            return null;
        }
        $bytes = @inet_pton($text);
        if (!is_string($bytes)) {
            return null;
        }
        if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($bytes, 12);
        }
        return $bytes;
    }

    // Whether an address (its bytes) is within one of the ranges.
    private static function within(string $bytes, array $ranges): bool
    {
        foreach ($ranges as [$net, $length]) {
            if (strlen($net) !== strlen($bytes)) {
                continue;
            }
            $whole = intdiv($length, 8);
            $rest = $length % 8;
            if (substr($bytes, 0, $whole) !== substr($net, 0, $whole)) {
                continue;
            }
            if ($rest === 0 || ((ord($bytes[$whole]) ^ ord($net[$whole])) & (0xff << (8 - $rest)) & 0xff) === 0) {
                return true;
            }
        }
        return false;
    }

    // Always one password_verify: with no such user (or a disabled one) against someone's hash,
    // so the time taken does not tell whether the name is in use.
    private function passwordMatches(#[\SensitiveParameter] string $password, ?array $user): bool
    {
        // Too long to be anyone's (and bcrypt would cut it): checked anyway, then refused.
        // Another provider's account has no hash (NO_PASSWORD): one is checked all the same, then refused.
        $own = $user !== null && str_starts_with((string) $user['password_hash'], '$');
        $hash = $own ? (string) $user['password_hash'] : $this->stranger();
        $verified = strlen($password) <= 4096 && password_verify($password, $hash);
        return $own && (int) $user['disabled'] === 0 && strlen($password) <= self::MAX_PASSWORD_BYTES && $verified;
    }

    // A hash made as the users' are: the first user's (no one types their password under another
    // name and gets in, since the name has no user), or a new one while there are none.
    private function stranger(): string
    {
        $hash = $this->value("SELECT password_hash FROM users WHERE password_hash LIKE '$%' ORDER BY created_at LIMIT 1", []);
        return $hash !== null ? (string) $hash : $this->hash(bin2hex(random_bytes(16)));
    }

    // $agent is what the browser says it is (User-Agent), for the person's own list of sessions;
    // $second, whether the second step was passed to open it.
    private function newSession(string $name, string $agent = '', bool $second = false): string
    {
        $now = ($this->now)();
        $this->clearSessions();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $token);
        // Printable ASCII only, and not long: it is shown back to the person as plain text.
        $agent = substr((string) preg_replace('/[^\x20-\x7e]/', '', $agent), 0, 300);
        // No lock needed (and newSession runs inside one at times): no one has the token until it is
        // returned. The session's row first: another request clearing rows beside no session
        // (clearSessions) would otherwise take the mark away in between.
        $this->run('INSERT INTO sessions (token_hash, user, created_at, seen_at) VALUES (?, ?, ?, ?)', [$hash, $name, $now, $now]);
        if ($agent !== '' || $second) {
            $this->run('INSERT OR REPLACE INTO session_info (token_hash, agent, second) VALUES (?, ?, ?)', [$hash, $agent, $second ? 1 : 0]);
        }
        return $token;
    }

    // Sessions that are over go, and what was kept beside sessions that went.
    private function clearSessions(): void
    {
        $now = ($this->now)();
        $this->run('DELETE FROM sessions WHERE seen_at <= ? OR created_at <= ?', [$now - $this->idleMs, $now - $this->lifetimeMs]);
        $this->db->exec('DELETE FROM session_info WHERE token_hash NOT IN (SELECT token_hash FROM sessions)');
    }

    private function hash(#[\SensitiveParameter] string $password): string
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

    /**
     * A write that may wait for a later request (standalone.md §4.2.1, #383): done, or, when another
     * connection holds the lock longer than TOUCH_WAIT_MS, given up on. Whether it was written. The
     * wait is set to TOUCH_WAIT_MS for this statement alone and put back as it was, whatever
     * happens; only the lock's error is let by (SQLite's BUSY and LOCKED; MySQL's lock wait timeout
     * and deadlock), anything else is thrown. Inside a transaction PDO knows of (beginTransaction();
     * MysqlDb's BEGIN too) it runs as any write does, the lock's error thrown to the caller: MySQL's
     * deadlock takes back the whole transaction, which the caller must not go on without knowing.
     * PDO does not know of SQLite's own BEGIN IMMEDIATE on PHP 8.3 (8.5's does), but its caller
     * holds the lock already (Notices::knowIfStill), so the write is not refused there. On MySQL the
     * wait is one second, the least (innodb_lock_wait_timeout; MysqlSql::pragma).
     */
    private function writeUnlessBusy(string $sql, array $params): bool
    {
        if ($this->db->inTransaction()) {
            $this->run($sql, $params);
            return true;
        }
        $before = (int) $this->db->query('PRAGMA busy_timeout')->fetchColumn();
        $this->db->exec('PRAGMA busy_timeout = ' . self::TOUCH_WAIT_MS);
        try {
            $this->run($sql, $params);
            return true;
        } catch (\PDOException $e) {
            if (!self::lockedOut($e, (string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME))) {
                throw $e;
            }
            return false;
        } finally {
            $this->db->exec('PRAGMA busy_timeout = ' . $before);
        }
    }

    /** Whether $e says only that another connection held the lock: SQLite's BUSY (5) or LOCKED (6), MySQL's 1205 or 1213. */
    private static function lockedOut(\PDOException $e, string $driver): bool
    {
        $code = is_int($e->errorInfo[1] ?? null) ? $e->errorInfo[1] : 0;
        return $driver === 'mysql' ? in_array($code, [1205, 1213], true) : in_array($code & 0xFF, [5, 6], true);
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
