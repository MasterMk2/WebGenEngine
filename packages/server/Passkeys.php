<?php
// Signing in with a passkey (WebAuthn) when the editor runs on its own (docs/design/passkey.md):
// passkeys registered from one's own page, and signing in with one instead of a password and a
// code. PHP and its openssl extension only: the CBOR browsers send is read here, as much of it as
// WebAuthn needs, and COSE keys become keys openssl reads (ES256 on P-256, RS256).
//
// Passkeys sit on top of the second step (passkey.md §2.1): only someone with an authenticator app
// set up registers one, and when the second step is taken off (by its owner, an admin, the command
// line or the operator's file), the database takes their passkeys with it (a foreign key on
// second_factors). So a password alone never opens more than it did, and the gate stays
// Accounts::hasSecondFactor. The tables are made when first used: a site where no one uses passkeys
// keeps its database as it was.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Passkeys
{
    /** The ways in answered here; Standalone::ROUTES has their rows. */
    public const WAYS = '#^/api/(?:login/passkey(?:/begin)?|account/passkeys(?:/begin|/\d{1,9}/delete)?)$#D';
    /** How long a challenge waits for its answer (ms); the browser is told the same. */
    public const CHALLENGE_MS = 5 * 60_000;
    /** Challenges for signing in that may wait at once: anyone may ask for one before signing in. */
    public const SIGN_IN_WAITING = 200;
    /** Passkeys one person may have. */
    public const PER_PERSON = 10;
    /** A passkey's name, in characters. */
    public const NAME_LENGTH = 40;
    /** Ways the browser may say it reaches a passkey; others are dropped. */
    private const TRANSPORTS = ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card'];
    private const MAX_BODY = 65_536;
    /** authenticatorData's flags (WebAuthn §6.1). */
    private const UP = 0x01;
    private const UV = 0x04;
    private const BE = 0x08;
    private const BS = 0x10;
    private const AT = 0x40;
    private const ED = 0x80;
    /** The start of a P-256 key's SubjectPublicKeyInfo: ecPublicKey, prime256v1, a bit string of 66 bytes. */
    private const P256_SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** What the screen shows for a refusal of this file's own (Standalone has the shared ones). */
    public const MESSAGES = [
        'passkey-failed' => 'パスキーでログインできませんでした。もう一度試すか、ユーザー名とパスワードでログインしてください',
        'passkey-unavailable' => 'このサーバーではパスキーを使えません。サーバー管理者に相談してください',
        'passkey-address' => 'この画面のアドレス（数字だけのアドレス）では、パスキーを使えません。ドメイン名のアドレスで開き直してください',
        'passkey-busy' => 'パスキーでのログインの要求が多すぎるため、しばらく受け付けません。少し待ってから試すか、ユーザー名とパスワードでログインしてください',
        'passkey-needs-second-factor' => 'パスキーを追加するには、先に 2 段階認証を設定してください',
        'passkey-limit' => 'パスキーは 1 人 ' . self::PER_PERSON . ' 個まで登録できます。使っていないものを削除してから追加してください',
        'passkey-name' => 'パスキーの名前は 1〜' . self::NAME_LENGTH . ' 文字で入力してください（改行などは使えません）',
        'passkey-expired' => '登録の途中の情報がありません。時間がたったか、別の画面で始め直したためです。もう一度「パスキーを追加」を押してください',
        'passkey-invalid' => 'パスキーを登録できませんでした。もう一度試してください',
        'passkey-attestation' => 'この種類のパスキーには対応していません。別の端末かブラウザで試してください',
        'passkey-exists' => 'このパスキーはすでに登録されています',
        'no-passkey' => 'そのパスキーはすでに削除されています',
    ];
    private const STATUS = [
        'passkey-failed' => 401, 'passkey-unavailable' => 409, 'passkey-address' => 409, 'passkey-busy' => 429,
        'passkey-needs-second-factor' => 409, 'passkey-limit' => 409, 'passkey-name' => 422, 'passkey-expired' => 409,
        'passkey-invalid' => 422, 'passkey-attestation' => 422, 'passkey-exists' => 409, 'no-passkey' => 404,
        'reauth' => 403, 'throttled' => 429, 'bad-request' => 400,
    ];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly Accounts $accounts,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** Whether this PHP can check passkeys' signatures (its openssl extension). */
    public static function available(): bool
    {
        return extension_loaded('openssl');
    }

    /**
     * A passkey's site (its rpId) for a Host the editor answers: the host without its port. Null for an
     * IP address, which WebAuthn does not take as a site (127.0.0.1, [::1]).
     */
    public static function rpIdOf(string $host): ?string
    {
        $name = strtolower((string) preg_replace('/:\d+$/D', '', $host));
        if ($name === '' || str_starts_with($name, '[') || filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        return $name;
    }

    /**
     * Whether a password alone does not sign this person in to everything: the gate's own test
     * (Standalone's "enroll", Accounts::hasSecondFactor). A passkey is had only on top of the second
     * step, so whoever has one is never counted among those without it (for the screen of the site's
     * security state, passkey.md §6).
     */
    public static function needsMoreThanPassword(Accounts $accounts, string $name): bool
    {
        return $accounts->hasSecondFactor($name);
    }

    /**
     * The names of those who have a passkey (none where no one ever registered one).
     *
     * @return list<string>
     */
    public static function holders(PDO $db): array
    {
        if (!self::madeIn($db)) {
            return [];
        }
        return array_map('strval', $db->query('SELECT DISTINCT user FROM passkeys ORDER BY user')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Answers one of WAYS, behind Standalone's gate (its row says who may). $origin is the editor's
     * origin the request came through (its Host's), $binding the value of the cookie a sign-in's
     * challenge is bound to, $token the session's.
     *
     * The answer: status and body; "session" (a new session's token) or "binding" (the cookie's new
     * value) for Standalone to send as cookies; "actor", when present, whom the change is recorded
     * under (null: not recorded), as signing in records it.
     *
     * @return array{status: int, body: array, session?: string, binding?: string, actor?: ?string}
     */
    public function answer(string $method, string $target, string $body, ?array $account, ?string $token, string $origin, ?string $binding, string $agent): array
    {
        $rpId = self::rpIdOf(Standalone::hostOf($origin));
        // Before signing in, refusals ahead of the checks are not recorded (anyone could fill the record).
        $quiet = str_starts_with($target, '/api/login/') ? ['actor' => null] : [];
        if ($method === 'GET') {
            return ['status' => 200, 'body' => $this->listOf((string) $account['name'], $rpId)];
        }
        $input = strlen($body) <= self::MAX_BODY ? json_decode($body, true, 8) : null;
        if (!is_array($input)) {
            return self::refuse('bad-request') + $quiet;
        }
        if (preg_match('#^/api/account/passkeys/(\d{1,9})/delete$#D', $target, $m) === 1) {
            return $this->delete((string) $account['name'], (int) $m[1], (string) $token);
        }
        // The rest read and check signatures.
        if (!self::available()) {
            return self::refuse('passkey-unavailable') + $quiet;
        }
        if ($rpId === null) {
            return self::refuse('passkey-address') + $quiet;
        }
        return match ($target) {
            '/api/login/passkey/begin' => $this->beginSignIn($rpId, $binding),
            '/api/login/passkey' => $this->signIn($input, $rpId, $origin, $binding, $agent),
            '/api/account/passkeys/begin' => $this->beginRegistration((string) $account['name'], (string) $token, $rpId, $input['name'] ?? null),
            default => $this->register($input, (string) $account['name'], (string) $token, $rpId, $origin),
        };
    }

    // ------------------------------------------------------------ signing in

    // A challenge bound to a cookie of its own (the browser has no session yet). Where no one ever
    // registered a passkey nothing is kept: no table is made, and whatever comes back fails.
    private function beginSignIn(string $rpId, ?string $binding): array
    {
        $challenge = self::b64(random_bytes(32));
        $nonce = self::b64(random_bytes(32));
        if (self::madeIn($this->db)) {
            $kept = $this->write(function () use ($challenge, $nonce, $binding, $rpId): array {
                $now = ($this->now)();
                $this->run('DELETE FROM passkey_challenges WHERE created_at <= ?', [$now - self::CHALLENGE_MS]);
                // The same browser starting again: its earlier challenge goes.
                if ($binding !== null) {
                    $this->run("DELETE FROM passkey_challenges WHERE purpose = 'sign-in' AND binding = ?", [hash('sha256', $binding)]);
                }
                if ((int) $this->value("SELECT COUNT(*) FROM passkey_challenges WHERE purpose = 'sign-in'", []) >= self::SIGN_IN_WAITING) {
                    return ['ok' => false];
                }
                $this->run("INSERT INTO passkey_challenges (challenge_hash, purpose, binding, rp_id, created_at) VALUES (?, 'sign-in', ?, ?, ?)", [hash('sha256', $challenge), hash('sha256', $nonce), $rpId, $now]);
                return ['ok' => true];
            });
            if (!$kept['ok']) {
                return self::refuse('passkey-busy') + ['actor' => null];
            }
        }
        return [
            'status' => 200,
            'body' => ['ok' => true, 'publicKey' => [
                'challenge' => $challenge,
                'rpId' => $rpId,
                'timeout' => self::CHALLENGE_MS,
                'userVerification' => 'required',
                // Empty: the browser offers the passkeys it has for this site, so no name is typed.
                'allowCredentials' => [],
            ]],
            'binding' => $nonce,
            'actor' => null,
        ];
    }

    // Every failure answers the same. Tries are counted as signing in counts them (standalone.md §4.4):
    // under the passkey's owner when it is someone's, else under "?", the key of names no one can have.
    private function signIn(array $input, string $rpId, string $origin, ?string $binding, string $agent): array
    {
        $id = self::bytes($input['id'] ?? null, 16, 1023);
        $clientData = self::bytes($input['clientDataJSON'] ?? null, 1, 4096);
        $authData = self::bytes($input['authenticatorData'] ?? null, 37, 1024);
        $signature = self::bytes($input['signature'] ?? null, 1, 1024);
        $handle = self::bytes($input['userHandle'] ?? null, 1, 64);
        if ($id === null || $clientData === null || $authData === null || $signature === null || $handle === null) {
            return self::refuse('bad-request') + ['actor' => null];
        }
        $row = self::madeIn($this->db) ? $this->row('SELECT id, user, user_handle, rp_id, public_key, alg, synced FROM passkeys WHERE credential = ?', [self::b64($id)]) : null;
        $owner = $row === null ? null : (string) $row['user'];
        if ($this->accounts->attempt($owner ?? '?') === null) {
            return self::refuse('throttled') + ['actor' => null];
        }
        $failed = self::refuse('passkey-failed') + ['actor' => $owner ?? ''];
        // The challenge goes first, whatever follows: each is answered once.
        $challenge = self::clientData($clientData, 'webauthn.get', $origin);
        if ($challenge === null || $this->takeChallenge($challenge, 'sign-in', $binding, $rpId) === null || $row === null) {
            return $failed;
        }
        if (!hash_equals((string) $row['user_handle'], self::b64($handle)) || $row['rp_id'] !== $rpId) {
            return $failed;
        }
        $auth = self::authData($authData, $rpId, false);
        // Whether it may be synced (BE) is the authenticator's for good (WebAuthn §6.1.3): one that
        // says otherwise than at registration is not the same passkey (the review's finding 5).
        if ($auth !== null && (($auth['flags'] & self::BE) !== 0) !== ((int) $row['synced'] === 1)) {
            return $failed;
        }
        // openssl_verify answers -1 on an error, which PHP takes as true: only 1 is a match.
        if ($auth === null || openssl_verify($authData . hash('sha256', $clientData, true), $signature, (string) $row['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
            self::clearOpensslErrors();
            return $failed;
        }
        // The count and the owner's second step, under the write lock: two uses at once are one.
        $counted = $this->write(function () use ($row, $owner, $auth): array {
            $stored = $this->value('SELECT sign_count FROM passkeys WHERE id = ?', [$row['id']]);
            // Both 0: a passkey that does not count (synced ones). Otherwise it only goes up; one that
            // went back or stood still may be a copy of the authenticator (passkey.md §2.6).
            $fine = $stored !== null && (($auth['count'] === 0 && (int) $stored === 0) || $auth['count'] > (int) $stored);
            if (!$fine || !$this->accounts->hasSecondFactor((string) $owner)) {
                return ['ok' => true, 'fine' => false];
            }
            $this->run('UPDATE passkeys SET sign_count = ?, used_at = ? WHERE id = ?', [$auth['count'], ($this->now)(), $row['id']]);
            return ['ok' => true, 'fine' => true];
        });
        $opened = $counted['fine'] ? $this->accounts->openVerified((string) $owner, $agent) : null;
        if ($opened === null) {
            return $failed;
        }
        return ['status' => 200, 'body' => ['ok' => true, 'account' => $opened['account']], 'session' => $opened['token'], 'actor' => $owner];
    }

    // ------------------------------------------------------------ one's own passkeys

    private function listOf(string $name, ?string $rpId): array
    {
        $rows = [];
        if (self::madeIn($this->db)) {
            $stmt = $this->db->prepare('SELECT id, name, rp_id, synced, created_at, used_at FROM passkeys WHERE user = ? ORDER BY created_at, id');
            $stmt->execute([$name]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $problem = !self::available() ? 'passkey-unavailable' : ($rpId === null ? 'passkey-address' : null);
        return [
            'ok' => true,
            'passkeys' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'createdAt' => (int) $r['created_at'],
                'usedAt' => $r['used_at'] === null ? null : (int) $r['used_at'],
                // May be copied to the person's other devices (the BE flag).
                'synced' => (int) $r['synced'] === 1,
                // Registered at another address of the editor: not usable here.
                'here' => $r['rp_id'] === $rpId,
            ], $rows),
            'secondFactor' => $this->accounts->hasSecondFactor($name),
            'limit' => self::PER_PERSON,
            'available' => $problem === null,
        ] + ($problem === null ? [] : ['reason' => $problem, 'message' => self::MESSAGES[$problem]]);
    }

    // Asked by someone with the second step who confirmed who they are within REAUTH_MS (as an admin's
    // weighty changes are, standalone.md §10.6): a screen left open does not add someone else's passkey.
    // A name sent here is checked before the device is asked for anything (and again at the end).
    private function beginRegistration(string $name, string $token, string $rpId, mixed $label = null): array
    {
        if (!$this->accounts->hasSecondFactor($name)) {
            return self::refuse('passkey-needs-second-factor');
        }
        if ($label !== null && (!is_string($label) || self::nameProblem(trim($label)))) {
            return self::refuse('passkey-name');
        }
        if (!$this->accounts->identityConfirmed($token)) {
            return self::refuse('reauth');
        }
        $this->tables();
        $stmt = $this->db->prepare('SELECT credential, user_handle, transports FROM passkeys WHERE user = ? ORDER BY id');
        $stmt->execute([$name]);
        $mine = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($mine) >= self::PER_PERSON) {
            return self::refuse('passkey-limit');
        }
        // One handle for all of a person's passkeys, random (WebAuthn: no name in it).
        $handle = isset($mine[0]) ? (string) $mine[0]['user_handle'] : self::b64(random_bytes(32));
        $challenge = self::b64(random_bytes(32));
        $this->write(function () use ($challenge, $token, $name, $handle, $rpId): array {
            $now = ($this->now)();
            $this->run('DELETE FROM passkey_challenges WHERE created_at <= ?', [$now - self::CHALLENGE_MS]);
            // One registration at a time for a session: starting again drops the one before.
            $this->run("DELETE FROM passkey_challenges WHERE purpose = 'register' AND binding = ?", [hash('sha256', $token)]);
            $this->run("INSERT INTO passkey_challenges (challenge_hash, purpose, binding, user, user_handle, rp_id, created_at) VALUES (?, 'register', ?, ?, ?, ?, ?)", [hash('sha256', $challenge), hash('sha256', $token), $name, $handle, $rpId, $now]);
            return ['ok' => true];
        });
        return ['status' => 200, 'body' => ['ok' => true, 'publicKey' => [
            'challenge' => $challenge,
            'rp' => ['id' => $rpId, 'name' => 'WebGenEngine'],
            'user' => ['id' => $handle, 'name' => $name, 'displayName' => $name],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'timeout' => self::CHALLENGE_MS,
            // The authenticator's make is not asked for (passkey.md §2.3).
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            // The browser refuses to register an authenticator that has one of these already.
            'excludeCredentials' => array_map(static fn (array $r): array => ['type' => 'public-key', 'id' => (string) $r['credential']]
                + ($r['transports'] === '' ? [] : ['transports' => explode(',', (string) $r['transports'])]), $mine),
        ]]];
    }

    // The browser's answer to beginRegistration's challenge, from the same session.
    private function register(array $input, string $name, string $token, string $rpId, string $origin): array
    {
        $label = $input['name'] ?? null;
        $id = self::bytes($input['id'] ?? null, 16, 1023);
        $clientData = self::bytes($input['clientDataJSON'] ?? null, 1, 4096);
        $object = self::bytes($input['attestationObject'] ?? null, 1, 8192);
        $transports = $input['transports'] ?? [];
        if (!is_string($label) || $id === null || $clientData === null || $object === null || !is_array($transports) || count($transports) > 8) {
            return self::refuse('bad-request');
        }
        $label = trim($label);
        if (self::nameProblem($label)) {
            return self::refuse('passkey-name');
        }
        $challenge = self::clientData($clientData, 'webauthn.create', $origin);
        if ($challenge === null) {
            return self::refuse('passkey-invalid');
        }
        $taken = $this->takeChallenge($challenge, 'register', $token, $rpId, $name);
        if ($taken === null) {
            return self::refuse('passkey-expired');
        }
        try {
            $at = 0;
            $attestation = Cbor::item($object, $at);
        } catch (CborError) {
            return self::refuse('passkey-invalid');
        }
        $keys = is_array($attestation) ? array_keys($attestation) : [];
        sort($keys);
        if ($at !== strlen($object) || $keys !== ['attStmt', 'authData', 'fmt'] || !$attestation['authData'] instanceof CborBytes) {
            return self::refuse('passkey-invalid');
        }
        // "none" only: nothing about the make of the authenticator is checked or kept (passkey.md §2.3).
        if ($attestation['fmt'] !== 'none' || $attestation['attStmt'] !== []) {
            return self::refuse('passkey-attestation');
        }
        $auth = self::authData($attestation['authData']->value, $rpId, true);
        $key = $auth === null ? null : self::publicKey($auth['key']);
        if ($auth === null || $key === null || !hash_equals($auth['credential'], $id)) {
            return self::refuse('passkey-invalid');
        }
        $ways = array_values(array_unique(array_filter($transports, static fn (mixed $t): bool => in_array($t, self::TRANSPORTS, true))));
        $credential = self::b64($id);
        $done = $this->write(function () use ($name, $credential, $taken, $rpId, $key, $auth, $label, $ways): array {
            // Not to someone whose second step went meanwhile (passkeys sit on top of it).
            if (!$this->accounts->hasSecondFactor($name)) {
                return ['ok' => false, 'reason' => 'passkey-needs-second-factor'];
            }
            if ((int) $this->value('SELECT COUNT(*) FROM passkeys WHERE user = ?', [$name]) >= self::PER_PERSON) {
                return ['ok' => false, 'reason' => 'passkey-limit'];
            }
            // One passkey is one person's: the credential is never registered twice.
            if ($this->value('SELECT 1 FROM passkeys WHERE credential = ?', [$credential]) !== null) {
                return ['ok' => false, 'reason' => 'passkey-exists'];
            }
            $this->run('INSERT INTO passkeys (user, credential, user_handle, rp_id, public_key, alg, sign_count, name, transports, synced, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $name, $credential, (string) $taken['user_handle'], $rpId, $key['pem'], $key['alg'], $auth['count'], $label, implode(',', $ways), ($auth['flags'] & self::BE) !== 0 ? 1 : 0, ($this->now)(),
            ]);
            return ['ok' => true, 'id' => (int) $this->db->lastInsertId()];
        });
        if (!$done['ok']) {
            return self::refuse($done['reason']);
        }
        $made = array_values(array_filter($this->listOf($name, $rpId)['passkeys'], static fn (array $p): bool => $p['id'] === $done['id']));
        return ['status' => 200, 'body' => ['ok' => true, 'passkey' => $made[0] ?? null]];
    }

    // One's own, after confirming who one is. Every other session of theirs ends, as when the password
    // changes: one opened with this passkey is not left open (passkey.md §2.8).
    private function delete(string $name, int $id, string $token): array
    {
        if (!$this->accounts->identityConfirmed($token)) {
            return self::refuse('reauth');
        }
        if (!self::madeIn($this->db)) {
            return self::refuse('no-passkey');
        }
        $stmt = $this->db->prepare('DELETE FROM passkeys WHERE id = ? AND user = ?');
        $stmt->execute([$id, $name]);
        if ($stmt->rowCount() !== 1) {
            return self::refuse('no-passkey');
        }
        return ['status' => 200, 'body' => ['ok' => true, 'ended' => $this->accounts->endOtherSessions($name, $token)['ended']]];
    }

    // ------------------------------------------------------------ checks

    /**
     * The challenge clientDataJSON names, when it is of this type, from this origin and not from a
     * frame of another site; else null.
     */
    public static function clientData(string $json, string $type, string $origin): ?string
    {
        $data = json_decode($json, true, 4);
        if (!is_array($data) || ($data['type'] ?? null) !== $type || ($data['origin'] ?? null) !== $origin) {
            return null;
        }
        if (($data['crossOrigin'] ?? false) !== false || array_key_exists('topOrigin', $data)) {
            return null;
        }
        $challenge = $data['challenge'] ?? null;
        return is_string($challenge) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) === 1 ? $challenge : null;
    }

    /**
     * authenticatorData, read and checked (WebAuthn §6.1): this site's hash, the person touched (UP)
     * and was verified (UV), and BS only with BE; when $registering, the credential with its public
     * key (AT), else none. Extensions (ED) are read past. Nothing may be left over.
     *
     * @return array{count: int, flags: int, credential?: string, key?: array}|null
     */
    public static function authData(string $data, string $rpId, bool $registering): ?array
    {
        $length = strlen($data);
        if ($length < 37 || !hash_equals(hash('sha256', $rpId, true), substr($data, 0, 32))) {
            return null;
        }
        $flags = ord($data[32]);
        if (($flags & self::UP) === 0 || ($flags & self::UV) === 0 || (($flags & self::BS) !== 0 && ($flags & self::BE) === 0)) {
            return null;
        }
        if ((($flags & self::AT) !== 0) !== $registering) {
            return null;
        }
        $out = ['count' => (int) unpack('N', substr($data, 33, 4))[1], 'flags' => $flags];
        $at = 37;
        try {
            if ($registering) {
                // AAGUID (16 bytes, the make; not kept), the credential's length and the credential.
                if ($length < 55) {
                    return null;
                }
                $size = (int) unpack('n', substr($data, 53, 2))[1];
                if ($size < 16 || $size > 1023 || 55 + $size > $length) {
                    return null;
                }
                $out['credential'] = substr($data, 55, $size);
                $at = 55 + $size;
                $key = Cbor::item($data, $at);
                if (!is_array($key)) {
                    return null;
                }
                $out['key'] = $key;
            }
            if (($flags & self::ED) !== 0 && !is_array(Cbor::item($data, $at))) {
                return null;
            }
        } catch (CborError) {
            return null;
        }
        return $at === $length ? $out : null;
    }

    /**
     * A COSE key (RFC 9053) as openssl reads it: ES256 (EC2 on P-256, x and y of 32 bytes) or RS256
     * (RSA of 2048 to 4096 bits), as a SubjectPublicKeyInfo in PEM; null for anything else. A point
     * off the curve is refused by openssl itself.
     *
     * @return array{pem: string, der: string, alg: int}|null
     */
    public static function publicKey(array $cose): ?array
    {
        $alg = $cose[3] ?? null;
        $kty = $cose[1] ?? null;
        if ($alg === -7 && $kty === 2) {
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (($cose[-1] ?? null) !== 1 || !$x instanceof CborBytes || !$y instanceof CborBytes || strlen($x->value) !== 32 || strlen($y->value) !== 32) {
                return null;
            }
            $der = (string) hex2bin(self::P256_SPKI) . "\x04" . $x->value . $y->value;
            $type = OPENSSL_KEYTYPE_EC;
        } elseif ($alg === -257 && $kty === 3) {
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (!$n instanceof CborBytes || !$e instanceof CborBytes) {
                return null;
            }
            $modulus = ltrim($n->value, "\0");
            $exponent = ltrim($e->value, "\0");
            // The exponent is 65537, as authenticators make it: with e = 1 a "signature" is made
            // with no private key at all (the independent review's PoC). The modulus is odd.
            if (strlen($modulus) < 256 || strlen($modulus) > 512 || (ord($modulus[-1]) & 1) === 0 || $exponent !== "\x01\x00\x01") {
                return null;
            }
            // SEQUENCE { SEQUENCE { rsaEncryption, NULL }, BIT STRING { SEQUENCE { n, e } } }
            $der = self::der(0x30, self::der(0x30, (string) hex2bin('06092a864886f70d0101010500'))
                . self::der(0x03, "\0" . self::der(0x30, self::derInteger($modulus) . self::derInteger($exponent))));
            $type = OPENSSL_KEYTYPE_RSA;
        } else {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        self::clearOpensslErrors();
        if (!is_array($details) || $details['type'] !== $type) {
            return null;
        }
        if ($type === OPENSSL_KEYTYPE_EC ? ($details['ec']['curve_name'] ?? '') !== 'prime256v1' : ($details['bits'] < 2048 || $details['bits'] > 4096)) {
            return null;
        }
        return ['pem' => $pem, 'der' => $der, 'alg' => $alg];
    }

    /** Whether a passkey's name cannot be used: 1 to NAME_LENGTH characters, no control or format characters. */
    public static function nameProblem(string $name): bool
    {
        return !mb_check_encoding($name, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name) === 1
            || mb_strlen($name) < 1 || mb_strlen($name) > self::NAME_LENGTH;
    }

    /** Bytes in base64url without padding, as WebAuthn's JSON has them. */
    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** base64url (no padding) back to bytes, when it is that and its length is within [$min, $max]; else null. */
    public static function bytes(mixed $text, int $min, int $max): ?string
    {
        if (!is_string($text) || strlen($text) > intdiv($max * 4 + 2, 3) || strlen($text) % 4 === 1 || preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false || strlen($bytes) < $min || strlen($bytes) > $max ? null : $bytes;
    }

    // The challenge's row, taken away (each is answered once, whatever follows), when it is the one
    // given for this purpose, to this browser or session ($binding), for this site, in time (and,
    // registering, for this person); else null.
    private function takeChallenge(string $challenge, string $purpose, ?string $binding, string $rpId, ?string $user = null): ?array
    {
        if ($binding === null || !self::madeIn($this->db)) {
            return null;
        }
        $hash = hash('sha256', $challenge);
        return $this->write(function () use ($hash, $purpose, $binding, $rpId, $user): array {
            $row = $this->row('SELECT challenge_hash, purpose, binding, user, user_handle, rp_id, created_at FROM passkey_challenges WHERE challenge_hash = ?', [$hash]);
            if ($row === null) {
                return ['ok' => true, 'row' => null];
            }
            $this->run('DELETE FROM passkey_challenges WHERE challenge_hash = ?', [$hash]);
            $good = hash_equals((string) $row['challenge_hash'], $hash)
                && $row['purpose'] === $purpose
                && hash_equals((string) $row['binding'], hash('sha256', $binding))
                && $row['rp_id'] === $rpId
                && ($this->now)() - (int) $row['created_at'] < self::CHALLENGE_MS
                && ($user === null || $row['user'] === $user);
            return ['ok' => true, 'row' => $good ? $row : null];
        })['row'];
    }

    // ------------------------------------------------------------ helpers

    // Made when first used (passkey.md §4). A passkey's owner is a row of second_factors: when the
    // second step is taken off, its passkeys go with it (SQLite's foreign keys are on, PageStore).
    private function tables(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS passkeys (
            id INTEGER PRIMARY KEY,
            user TEXT NOT NULL REFERENCES second_factors(user) ON DELETE CASCADE,
            credential TEXT NOT NULL UNIQUE,
            user_handle TEXT NOT NULL,
            rp_id TEXT NOT NULL,
            public_key TEXT NOT NULL,
            alg INTEGER NOT NULL CHECK (alg IN (-7, -257)),
            sign_count INTEGER NOT NULL DEFAULT 0,
            name TEXT NOT NULL,
            transports TEXT NOT NULL DEFAULT \'\',
            synced INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            used_at INTEGER
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS passkeys_user ON passkeys (user)');
        // Only each challenge's hash, and the hash of what it is bound to (a session's token, or the
        // cookie of a sign-in).
        $this->db->exec('CREATE TABLE IF NOT EXISTS passkey_challenges (
            challenge_hash TEXT PRIMARY KEY,
            purpose TEXT NOT NULL CHECK (purpose IN (\'register\', \'sign-in\')),
            binding TEXT NOT NULL,
            user TEXT,
            user_handle TEXT,
            rp_id TEXT NOT NULL,
            created_at INTEGER NOT NULL
        )');
    }

    private static function madeIn(PDO $db): bool
    {
        return $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'passkeys'")->fetchColumn() !== false;
    }

    /** @return array{status: int, body: array} */
    private static function refuse(string $reason): array
    {
        return ['status' => self::STATUS[$reason] ?? 400, 'body' => ['ok' => false, 'reason' => $reason] + (isset(self::MESSAGES[$reason]) ? ['message' => self::MESSAGES[$reason]] : [])];
    }

    private static function der(int $tag, string $content): string
    {
        $n = strlen($content);
        $length = $n < 0x80 ? chr($n) : chr(0x80 | strlen(ltrim(pack('N', $n), "\0"))) . ltrim(pack('N', $n), "\0");
        return chr($tag) . $length . $content;
    }

    // An unsigned big-endian number as a DER INTEGER (a 0 in front when its top bit is set).
    private static function derInteger(string $unsigned): string
    {
        return self::der(0x02, (ord($unsigned[0]) & 0x80) !== 0 ? "\0" . $unsigned : $unsigned);
    }

    // openssl keeps its errors in a queue of its own; a refused key or signature leaves some there.
    private static function clearOpensslErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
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

/**
 * The part of CBOR (RFC 8949) WebAuthn uses, read from bytes no one vouches for: unsigned and
 * negative integers, byte strings (CborBytes), text, arrays (CborList), maps (PHP arrays keyed by
 * integer or text), false, true and null. Refused: indefinite lengths, tags, floats and other simple
 * values, a map's key twice, a text key PHP would take for a number, more than MAX_ITEMS in one array
 * or map, nesting deeper than MAX_DEPTH, a length past the end.
 */
final class Cbor
{
    public const MAX_DEPTH = 6;
    public const MAX_ITEMS = 32;

    /** One item read at $at, which is moved past it (what follows is the caller's). */
    public static function item(string $bytes, int &$at, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new CborError('too deep');
        }
        $end = strlen($bytes);
        if ($at >= $end) {
            throw new CborError('ends early');
        }
        $initial = ord($bytes[$at++]);
        $major = $initial >> 5;
        $info = $initial & 0x1f;
        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22 => null,
                default => throw new CborError('a simple value or float not read here'),
            };
        }
        if ($info < 24) {
            $value = $info;
        } elseif ($info <= 27) {
            $size = 1 << ($info - 24);
            if ($at + $size > $end || ($size === 8 && ord($bytes[$at]) >= 0x80)) {
                throw new CborError('a number past the end or too big');
            }
            $value = 0;
            for ($i = 0; $i < $size; $i++) {
                $value = ($value << 8) | ord($bytes[$at++]);
            }
        } else {
            throw new CborError('an indefinite or reserved length');
        }
        switch ($major) {
            case 0:
                return $value;
            case 1:
                return -1 - $value;
            case 2:
            case 3:
                if ($value > $end - $at) {
                    throw new CborError('a string past the end');
                }
                $string = substr($bytes, $at, $value);
                $at += $value;
                if ($major === 2) {
                    return new CborBytes($string);
                }
                if (!mb_check_encoding($string, 'UTF-8')) {
                    throw new CborError('text that is not UTF-8');
                }
                return $string;
            case 4:
                if ($value > self::MAX_ITEMS) {
                    throw new CborError('too many items');
                }
                $list = [];
                for ($i = 0; $i < $value; $i++) {
                    $list[] = self::item($bytes, $at, $depth + 1);
                }
                return new CborList($list);
            case 5:
                if ($value > self::MAX_ITEMS) {
                    throw new CborError('too many entries');
                }
                $map = [];
                for ($i = 0; $i < $value; $i++) {
                    $key = self::item($bytes, $at, $depth + 1);
                    // PHP would turn the text "3" into the key 3: such keys are not WebAuthn's, so they are refused.
                    if (!is_int($key) && !(is_string($key) && (string) (int) $key !== $key)) {
                        throw new CborError('a key that is not an integer or plain text');
                    }
                    if (array_key_exists($key, $map)) {
                        throw new CborError('a key twice');
                    }
                    $map[$key] = self::item($bytes, $at, $depth + 1);
                }
                return $map;
            default:
                throw new CborError('a tag');
        }
    }
}

/** A CBOR byte string (text is a PHP string). */
final class CborBytes
{
    public function __construct(public readonly string $value)
    {
    }
}

/** A CBOR array (a map is a PHP array). */
final class CborList
{
    /** @param list<mixed> $items */
    public function __construct(public readonly array $items)
    {
    }
}

final class CborError extends \RuntimeException
{
}
