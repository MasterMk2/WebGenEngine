<?php
// Signing in with a passkey (WebAuthn) when the editor runs on its own (docs/design/passkey.md):
// passkeys registered from one's own page, and signing in with one instead of a password and a
// code. The CBOR browsers send is read here, as much of it as WebAuthn needs, and COSE keys become
// keys openssl reads (ES256 on P-256, ES384 on P-384, RS256); ML-DSA's (post-quantum) are checked in
// pure PHP (MlDsa.php).
//
// Passkeys sit on top of the second step (passkey.md §2.1): only someone with an authenticator app
// set up registers one, and when the second step is taken off (by its owner, an admin, the command
// line or the operator's file), the database takes their passkeys with it (a foreign key on
// second_factors). So a password alone never opens more than it did, and the gate stays
// Accounts::hasSecondFactor. The tables are made when first used: a site where no one uses passkeys
// keeps its database as it was.

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/MlDsa.php';

use PDO;

final class Passkeys
{
    /** The ways in answered here; Standalone::ROUTES has their rows. */
    public const WAYS = '#^/api/(?:login/passkey(?:/begin)?|account/passkeys(?:/begin|/\d{1,9}/delete)?|users/' . Accounts::NAME . '/passkeys)$#D';
    /** A passkey added this recently is shown as such, and told of at signing in (passkey.md §2.8). */
    public const RECENT_MS = 7 * 86_400_000;
    /** How long a challenge waits for its answer (ms); the browser is told the same. */
    public const CHALLENGE_MS = 5 * 60_000;
    /**
     * Cookies of the sign-in's name tried at most: a sibling subdomain may have planted some in front
     * (§2.5). One HMAC each, so many are cheap; one who plants more still stops the sign-in.
     */
    public const BINDINGS = 16;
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
    /**
     * The ways of signing taken, by their numbers in COSE, in the order registering asks for them (the
     * authenticator takes the first it has, WebAuthn §5.4): ML-DSA-87, -65 and -44 (RFC 9964), ES384,
     * RS256, ES256 (passkey.md §2.3).
     */
    public const ALGS = [-50, -49, -48, -35, -257, -7];
    /** ML-DSA's sets by their numbers in COSE (RFC 9964). */
    private const ML_DSA = [-48 => 44, -49 => 65, -50 => 87];
    /**
     * ECDSA by its number in COSE: the curve's number there (RFC 9053), the bytes of x and y, its name
     * to openssl, the start of a key's SubjectPublicKeyInfo (ecPublicKey, the curve, a bit string of
     * the point), and the hash.
     */
    private const CURVES = [
        -7 => ['crv' => 1, 'bytes' => 32, 'name' => 'prime256v1', 'der' => '3059301306072a8648ce3d020106082a8648ce3d030107034200', 'hash' => 'sha256'],
        -35 => ['crv' => 2, 'bytes' => 48, 'name' => 'secp384r1', 'der' => '3076301006072a8648ce3d020106052b81040022036200', 'hash' => 'sha384'],
    ];

    /**
     * What the screen shows for a refusal of this file's own (Standalone has the shared ones), as the
     * key of its words (words/<language>/auth.json): Standalone writes them in the request's language
     * (admin-english.md §5). The screen shows them as they are, so each one ends a sentence (wording.md §3.6).
     */
    public const MESSAGES = [
        'passkey-failed' => 'auth.passkey-failed',
        'passkey-unavailable' => 'auth.passkey-unavailable',
        'passkey-address' => 'auth.passkey-address',
        'passkey-needs-second-factor' => 'auth.passkey-needs-second-factor',
        'passkey-limit' => 'auth.passkey-limit',
        'passkey-name' => 'auth.passkey-name',
        'passkey-expired' => 'auth.passkey-expired',
        'passkey-invalid' => 'auth.passkey-invalid',
        'passkey-attestation' => 'auth.passkey-attestation',
        'passkey-exists' => 'auth.passkey-exists',
        'no-passkey' => 'auth.no-passkey',
        'passkey-self' => 'auth.passkey-self',
        'passkey-same-origin' => 'auth.passkey-same-origin',
    ];
    /** The values the words of MESSAGES put in. */
    public const MESSAGE_VALUES = ['passkey-limit' => ['limit' => self::PER_PERSON], 'passkey-name' => ['length' => self::NAME_LENGTH]];
    private const STATUS = [
        'passkey-failed' => 401, 'passkey-unavailable' => 409, 'passkey-address' => 409,
        'passkey-needs-second-factor' => 409, 'passkey-limit' => 409, 'passkey-name' => 422, 'passkey-expired' => 409,
        'passkey-invalid' => 422, 'passkey-attestation' => 422, 'passkey-exists' => 409, 'no-passkey' => 404,
        'reauth' => 403, 'throttled' => 429, 'bad-request' => 400, 'passkey-self' => 409, 'no-user' => 404, 'passkey-same-origin' => 409,
        // As Standalone answers them for one's own second step.
        'wrong-password' => 409, 'current-code-failed' => 409, 'code-locked' => 423,
    ];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly Accounts $accounts,
        ?\Closure $now = null,
        /**
         * Told of every passkey added, with the person's name and the passkey as one's list shows it
         * (told()): the one place an e-mail notice is to be hung from (passkey.md §6); null: none
         */
        private readonly ?\Closure $onAdded = null,
        /**
         * Whether passkeys may be added and signed in with: false where the published site shares the
         * editor's origin and the operator has not said so (sameOriginPasskeys; passkey.md §2.4, the
         * review's finding 4). Listing and deleting one's own stay
         */
        private readonly bool $allowed = true,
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
     * The onAdded that tells the person by e-mail that a passkey was added (Notices::passkeyAdded, kind
     * "passkey-added"), as standalone-entry.php hands it: only to an address they confirmed, else
     * nothing is sent ("none"). It never throws (passkeyAdded does not). What it was named is not told:
     * whoever added it named it (mail.md §14.1).
     */
    public static function noticeBy(Notices $notices): \Closure
    {
        return static function (string $name, array $passkey) use ($notices): void {
            $notices->passkeyAdded($name);
        };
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
     * origin the request came through (its Host's), $bindings the values of the cookies (of one name)
     * a sign-in's challenge may be bound to, at most BINDINGS, $token the session's.
     *
     * The answer: status and body; "session" (a new session's token) or "binding" (the cookie's new
     * value) for Standalone to send as cookies; "actor", when present, whom the change is recorded
     * under (null: not recorded), as signing in records it.
     *
     * @return array{status: int, body: array, session?: string, binding?: string, actor?: ?string}
     */
    public function answer(string $method, string $target, #[\SensitiveParameter] string $body, ?array $account, #[\SensitiveParameter] ?string $token, string $origin, array $bindings, string $agent): array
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
        if (preg_match('#^/api/users/(' . Accounts::NAME . ')/passkeys$#D', $target, $m) === 1) {
            return $this->removeFor($m[1], $input, (string) $account['name'], (string) $token);
        }
        // The rest read and check signatures.
        if (!self::available()) {
            return self::refuse('passkey-unavailable') + $quiet;
        }
        // A script on a page of the site, on the editor's origin, could have an admin's device sign
        // a challenge and take the session elsewhere (the review's finding 4): not there by default.
        if (!$this->allowed) {
            return self::refuse('passkey-same-origin') + $quiet;
        }
        if ($rpId === null) {
            return self::refuse('passkey-address') + $quiet;
        }
        return match ($target) {
            '/api/login/passkey/begin' => $this->beginSignIn($rpId),
            '/api/login/passkey' => $this->signIn($input, $rpId, $origin, array_slice($bindings, 0, self::BINDINGS), $agent),
            '/api/account/passkeys/begin' => $this->beginRegistration((string) $account['name'], (string) $token, $rpId, $input),
            default => $this->register($input, (string) $account['name'], (string) $token, $rpId, $origin),
        };
    }

    // ------------------------------------------------------------ signing in

    // A challenge bound to a cookie of its own (the browser has no session yet), and nothing written:
    // it carries when it was given and an HMAC over it, the cookie and the site (signInChallenge), so
    // anyone may ask for as many as they like and keep no one else from signing in (the review's
    // finding 2). Where no one ever registered a passkey there is no key: a challenge of the same
    // length that nothing answers.
    private function beginSignIn(string $rpId): array
    {
        $nonce = self::b64(random_bytes(32));
        $key = $this->secret();
        $challenge = $key === null ? self::b64(random_bytes(40)) : self::signInChallenge($key, random_bytes(16), ($this->now)(), $nonce, $rpId);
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

    // Every failure answers the same, and only failures are counted, as signing in counts them
    // (standalone.md §4.4): under the passkey's owner when it is someone's, else under "?", the key of
    // names no one can have. Past the limits a failure is answered 429 and nothing more is written. A
    // signature that checks out is never refused for the failures of others (it cannot be guessed; the
    // review's finding 2, passkey.md §2.7).
    private function signIn(array $input, string $rpId, string $origin, array $nonces, string $agent): array
    {
        $id = self::bytes($input['id'] ?? null, 16, 1023);
        $clientData = self::bytes($input['clientDataJSON'] ?? null, 1, 4096);
        $authData = self::bytes($input['authenticatorData'] ?? null, 37, 1024);
        // The longest is ML-DSA-87's.
        $signature = self::bytes($input['signature'] ?? null, 1, MlDsa::SIGNATURE_BYTES[87]);
        $handle = self::bytes($input['userHandle'] ?? null, 1, 64);
        if ($id === null || $clientData === null || $authData === null || $signature === null || $handle === null) {
            return self::refuse('bad-request') + ['actor' => null];
        }
        $row = self::madeIn($this->db) ? $this->row('SELECT * FROM passkeys WHERE credential = ?', [self::b64($id)]) : null;
        $owner = $row === null ? null : (string) $row['user'];
        $failed = fn (): array => $this->accounts->attempt($owner ?? '?') === null
            ? self::refuse('throttled') + ['actor' => null]
            : self::refuse('passkey-failed') + ['actor' => $owner ?? ''];
        $challenge = self::clientData($clientData, 'webauthn.get', $origin);
        $issued = $challenge === null ? null : $this->issuedAt($challenge, $nonces, $rpId);
        if ($issued === null || $row === null) {
            return $failed();
        }
        if (!hash_equals((string) $row['user_handle'], self::b64($handle)) || $row['rp_id'] !== $rpId) {
            return $failed();
        }
        $auth = self::authData($authData, $rpId, false);
        // Whether it may be synced (BE) is the authenticator's for good (WebAuthn §6.1.3): one that
        // says otherwise than at registration is not the same passkey (the review's finding 5).
        if ($auth !== null && (($auth['flags'] & self::BE) !== 0) !== ((int) $row['synced'] === 1)) {
            return $failed();
        }
        // Its own way of signing, kept at registration (tables()); nothing the browser sends says which.
        if ($auth === null || !self::verify((int) ($row['cose_alg'] ?? $row['alg']), (string) $row['public_key'], $authData . hash('sha256', $clientData, true), $signature)) {
            return $failed();
        }
        // The challenge marked used, the count and the owner's second step, under one write lock: one
        // answer sent twice at once signs in once. Only a signature that checked out writes the mark,
        // so no one can fill the table before signing in; marks go once their challenge has run out.
        $counted = $this->write(function () use ($row, $owner, $auth, $challenge, $issued, $rpId): array {
            $this->run("DELETE FROM passkey_challenges WHERE purpose = 'used' AND created_at <= ?", [($this->now)() - self::CHALLENGE_MS]);
            $mark = $this->db->prepare("INSERT OR IGNORE INTO passkey_challenges (challenge_hash, purpose, binding, rp_id, created_at) VALUES (?, 'used', '', ?, ?)");
            $mark->execute([hash('sha256', $challenge), $rpId, $issued]);
            if ($mark->rowCount() !== 1) {
                return ['ok' => true, 'fine' => false];
            }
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
            return $failed();
        }
        $recent = $this->recentFor((string) $owner);
        return ['status' => 200, 'body' => ['ok' => true, 'account' => $opened['account']] + ($recent === [] ? [] : ['newPasskeys' => $recent]), 'session' => $opened['token'], 'actor' => $owner];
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
        $problem = !self::available() ? 'passkey-unavailable' : (!$this->allowed ? 'passkey-same-origin' : ($rpId === null ? 'passkey-address' : null));
        $since = ($this->now)() - self::RECENT_MS;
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
                // Added within RECENT_MS: one added by someone else is to be noticed (passkey.md §2.8).
                'recent' => (int) $r['created_at'] > $since,
            ], $rows),
            'secondFactor' => $this->accounts->hasSecondFactor($name),
            'limit' => self::PER_PERSON,
            'available' => $problem === null,
        ] + ($problem === null ? [] : ['reason' => $problem]);
    }

    // Asked by someone with the second step, with their password and a code of it given here and now,
    // counted as signing in is (Accounts::checkOwn). Not the ten minutes that confirming who one is
    // opens for anything (reauth): a session that confirmed it for another change, or a page left open
    // after it, does not add a passkey that outlives the clean-up (the review's finding 1). A name sent
    // here is checked before the device is asked for anything (and again at the end).
    private function beginRegistration(string $name, #[\SensitiveParameter] string $token, string $rpId, array $input): array
    {
        if (!$this->accounts->hasSecondFactor($name)) {
            return self::refuse('passkey-needs-second-factor');
        }
        $label = $input['name'] ?? null;
        if ($label !== null && (!is_string($label) || self::nameProblem(trim($label)))) {
            return self::refuse('passkey-name');
        }
        $password = $input['password'] ?? null;
        $current = $input['current'] ?? null;
        if (!is_string($password) || !is_string($current) || strlen($current) > 64) {
            return self::refuse('bad-request');
        }
        $checked = $this->accounts->checkOwn($name, $password, $current);
        if (!$checked['ok']) {
            return self::refuse((string) $checked['reason']);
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
            'pubKeyCredParams' => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], self::ALGS),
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
    private function register(array $input, string $name, #[\SensitiveParameter] string $token, string $rpId, string $origin): array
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
        if (!self::madeIn($this->db)) {
            return self::refuse('passkey-expired');
        }
        $ways = array_values(array_unique(array_filter($transports, static fn (mixed $t): bool => in_array($t, self::TRANSPORTS, true))));
        $credential = self::b64($id);
        // The challenge taken and the passkey written under one lock (the re-review's I3): a clean-up
        // (removeAll) goes before it, and the challenge is gone, or waits for it, and the passkey goes
        // with the others. A refusal still uses the challenge up (it is taken once), so it is kept too.
        $done = $this->write(function () use ($challenge, $token, $name, $object, $id, $credential, $rpId, $label, $ways): array {
            $taken = $this->takeChallenge($challenge, $token, $rpId, $name);
            if ($taken === null) {
                return ['ok' => true, 'refused' => 'passkey-expired'];
            }
            $checked = self::attested($object, $id, $rpId);
            if (isset($checked['refused'])) {
                return ['ok' => true] + $checked;
            }
            ['auth' => $auth, 'key' => $key] = $checked;
            // Not to someone whose second step went meanwhile (passkeys sit on top of it).
            if (!$this->accounts->hasSecondFactor($name)) {
                return ['ok' => true, 'refused' => 'passkey-needs-second-factor'];
            }
            if ((int) $this->value('SELECT COUNT(*) FROM passkeys WHERE user = ?', [$name]) >= self::PER_PERSON) {
                return ['ok' => true, 'refused' => 'passkey-limit'];
            }
            // One passkey is one person's: the credential is never registered twice.
            if ($this->value('SELECT 1 FROM passkeys WHERE credential = ?', [$credential]) !== null) {
                return ['ok' => true, 'refused' => 'passkey-exists'];
            }
            $this->run('INSERT INTO passkeys (user, credential, user_handle, rp_id, public_key, alg, cose_alg, sign_count, name, transports, synced, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $name, $credential, (string) $taken['user_handle'], $rpId, $key['key'], $key['alg'] === -257 ? -257 : -7, $key['alg'], $auth['count'], $label, implode(',', $ways), ($auth['flags'] & self::BE) !== 0 ? 1 : 0, ($this->now)(),
            ]);
            return ['ok' => true, 'id' => (int) $this->db->lastInsertId()];
        });
        if (isset($done['refused'])) {
            return self::refuse($done['refused']);
        }
        $made = array_values(array_filter($this->listOf($name, $rpId)['passkeys'], static fn (array $p): bool => $p['id'] === $done['id']));
        $this->told($name, $made[0]);
        return ['status' => 200, 'body' => ['ok' => true, 'passkey' => $made[0]]];
    }

    /**
     * A registration's attestationObject, read: its authenticatorData for this site with the credential
     * $id and the key ({auth, key}), or why not ({refused}). Reads only; nothing written.
     *
     * @return array{auth: array, key: array}|array{refused: string}
     */
    private static function attested(string $object, string $id, string $rpId): array
    {
        try {
            $at = 0;
            $attestation = Cbor::item($object, $at);
        } catch (CborError) {
            return ['refused' => 'passkey-invalid'];
        }
        $keys = is_array($attestation) ? array_keys($attestation) : [];
        sort($keys);
        if ($at !== strlen($object) || $keys !== ['attStmt', 'authData', 'fmt'] || !$attestation['authData'] instanceof CborBytes) {
            return ['refused' => 'passkey-invalid'];
        }
        // "none" only: nothing about the make of the authenticator is checked or kept (passkey.md §2.3).
        if ($attestation['fmt'] !== 'none' || $attestation['attStmt'] !== []) {
            return ['refused' => 'passkey-attestation'];
        }
        $auth = self::authData($attestation['authData']->value, $rpId, true);
        $key = $auth === null ? null : self::publicKey($auth['key']);
        if ($auth === null || $key === null || !hash_equals($auth['credential'], $id)) {
            return ['refused' => 'passkey-invalid'];
        }
        return ['auth' => $auth, 'key' => $key];
    }

    // One's own, after confirming who one is. Every other session of theirs ends, as when the password
    // changes: one opened with this passkey is not left open (passkey.md §2.8).
    private function delete(string $name, int $id, #[\SensitiveParameter] string $token): array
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

    // An admin takes someone's passkeys off, the second step staying (the review's finding 1: one added
    // by someone else is gone without moving the person's app to a new phone). As taking off the second
    // step: in so many words ("remove": true), never one's own, after confirming who one is. Every
    // session of theirs ends, those opened with a passkey too.
    private function removeFor(string $name, array $input, string $admin, #[\SensitiveParameter] string $token): array
    {
        if (($input['remove'] ?? null) !== true) {
            return self::refuse('bad-request');
        }
        if ($name === $admin) {
            return self::refuse('passkey-self');
        }
        if (!$this->accounts->identityConfirmed($token)) {
            return self::refuse('reauth');
        }
        if (!in_array($name, array_column($this->accounts->users(), 'name'), true)) {
            return self::refuse('no-user');
        }
        $removed = $this->removeAll($name);
        $this->accounts->endOtherSessions($name, '');
        // And their AI agents' access keys, as every session of theirs ends: one made by whoever added a
        // passkey to the account must not outlive this clean-up (mcp.md §2).
        $this->accounts->endKeys($name);
        return ['status' => 200, 'body' => ['ok' => true, 'removed' => $removed]];
    }

    /**
     * Takes off all of someone's passkeys, and their registrations under way: when an admin sets their
     * password or disables them, when they move the second step to another phone, when they change their
     * password and say so, and when an admin takes them off (passkey.md §2.8). The number taken off.
     */
    public function removeAll(string $name): int
    {
        if (!self::madeIn($this->db)) {
            return 0;
        }
        return $this->write(function () use ($name): array {
            $this->run("DELETE FROM passkey_challenges WHERE purpose = 'register' AND user = ?", [$name]);
            $stmt = $this->db->prepare('DELETE FROM passkeys WHERE user = ?');
            $stmt->execute([$name]);
            return ['ok' => true, 'removed' => $stmt->rowCount()];
        })['removed'];
    }

    /**
     * How many passkeys each person has, for those who have any (the admins' list of users).
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        if (!self::madeIn($this->db)) {
            return [];
        }
        return array_map('intval', $this->db->query('SELECT user, COUNT(*) FROM passkeys GROUP BY user')->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Someone's passkeys added within RECENT_MS, told of at every sign-in for that long: not once and
     * then forgotten, since someone who added one may sign in first and see it (passkey.md §2.8).
     *
     * @return list<array{id: int, name: string, createdAt: int}>
     */
    public function recentFor(string $name): array
    {
        if (!self::madeIn($this->db)) {
            return [];
        }
        $stmt = $this->db->prepare('SELECT id, name, created_at FROM passkeys WHERE user = ? AND created_at > ? ORDER BY created_at, id');
        $stmt->execute([$name, ($this->now)() - self::RECENT_MS]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'createdAt' => (int) $r['created_at']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // A passkey was added: the one place it is told of beyond the person's own screens (an e-mail, once
    // the notices are joined in; passkey.md §6).
    private function told(string $name, array $passkey): void
    {
        if ($this->onAdded !== null) {
            ($this->onAdded)($name, $passkey);
        }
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
        // A registration's is 32 random bytes (43 characters), a sign-in's 40 (54, signInChallenge).
        $challenge = $data['challenge'] ?? null;
        return is_string($challenge) && preg_match('/^(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9_-]{54})$/D', $challenge) === 1 ? $challenge : null;
    }

    /**
     * A challenge for signing in (base64url): 16 random bytes, when it was given (ms), and an HMAC of
     * the server's key over them, the cookie's value and the site, cut to 16 bytes. Nothing of it is
     * kept until a signature over it checks out (passkey.md §2.5).
     */
    public static function signInChallenge(#[\SensitiveParameter] string $key, string $random, int $issued, string $nonce, string $rpId): string
    {
        if (strlen($random) !== 16) {
            throw new \InvalidArgumentException('16 random bytes');
        }
        $head = $random . pack('J', $issued);
        $mac = hash_hmac('sha256', "wge-passkey-sign-in\x00" . $head . hash('sha256', $nonce, true) . hash('sha256', $rpId, true), $key, true);
        return self::b64($head . substr($mac, 0, 16));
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
     * A COSE key (RFC 9053), as verify() takes it (key): ES256 (EC2 on P-256, x and y of 32 bytes),
     * ES384 (on P-384, 48 bytes) or RS256 (RSA of 2048 to 4096 bits) as openssl reads it, a
     * SubjectPublicKeyInfo (der) in PEM; ML-DSA-44, -65 or -87 (AKP, RFC 9964) as its public key's
     * bytes in base64url. Null for anything else. A point off the curve is refused by openssl itself.
     *
     * @return array{key: string, der: ?string, alg: int}|null
     */
    public static function publicKey(array $cose): ?array
    {
        $alg = $cose[3] ?? null;
        $kty = $cose[1] ?? null;
        $curve = is_int($alg) ? self::CURVES[$alg] ?? null : null;
        $set = is_int($alg) ? self::ML_DSA[$alg] ?? null : null;
        if ($set !== null && $kty === 7) {
            $pub = $cose[-1] ?? null;
            return $pub instanceof CborBytes && strlen($pub->value) === MlDsa::KEY_BYTES[$set] ? ['key' => self::b64($pub->value), 'der' => null, 'alg' => $alg] : null;
        }
        if ($curve !== null && $kty === 2) {
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if (($cose[-1] ?? null) !== $curve['crv'] || !$x instanceof CborBytes || !$y instanceof CborBytes || strlen($x->value) !== $curve['bytes'] || strlen($y->value) !== $curve['bytes']) {
                return null;
            }
            $der = (string) hex2bin($curve['der']) . "\x04" . $x->value . $y->value;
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
        if ($type === OPENSSL_KEYTYPE_EC ? ($details['ec']['curve_name'] ?? '') !== $curve['name'] : ($details['bits'] < 2048 || $details['bits'] > 4096)) {
            return null;
        }
        return ['key' => $pem, 'der' => $der, 'alg' => $alg];
    }

    /** Whether $signature over $message checks out with a passkey's key (publicKey()'s) and its way of signing. */
    public static function verify(int $alg, string $key, string $message, string $signature): bool
    {
        $set = self::ML_DSA[$alg] ?? null;
        if ($set !== null) {
            $bytes = self::bytes($key, MlDsa::KEY_BYTES[$set], MlDsa::KEY_BYTES[$set]);
            return $bytes !== null && MlDsa::verify($set, $bytes, $message, $signature);
        }
        if (!in_array($alg, self::ALGS, true)) {
            return false;
        }
        // openssl_verify answers -1 on an error, which PHP takes as true: only 1 is a match.
        $ok = openssl_verify($message, $signature, $key, self::CURVES[$alg]['hash'] ?? 'sha256') === 1;
        self::clearOpensslErrors();
        return $ok;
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

    // When a sign-in's challenge was given (ms), if this server gave it, to a browser holding one of
    // these cookies ($nonces: several of one name are tried, as a sibling subdomain may have planted
    // one, the review's finding 6), for this site, and it has not run out; else null.
    private function issuedAt(string $challenge, array $nonces, string $rpId): ?int
    {
        $bytes = self::bytes($challenge, 40, 40);
        $key = $this->secret();
        if ($bytes === null || $key === null) {
            return null;
        }
        $issued = (int) unpack('J', substr($bytes, 16, 8))[1];
        $age = ($this->now)() - $issued;
        if ($age < 0 || $age >= self::CHALLENGE_MS) {
            return null;
        }
        $found = null;
        foreach ($nonces as $nonce) {
            if (is_string($nonce) && hash_equals(self::signInChallenge($key, substr($bytes, 0, 16), $issued, $nonce, $rpId), $challenge)) {
                $found = $issued;
            }
        }
        return $found;
    }

    // A registration's challenge row, taken away (each is answered once, whatever follows), when it is
    // the one given to this session ($token), for this site and person, in time; else null. Inside the
    // write lock the passkey is written under (register).
    private function takeChallenge(string $challenge, #[\SensitiveParameter] string $token, string $rpId, string $user): ?array
    {
        $hash = hash('sha256', $challenge);
        $row = $this->row("SELECT challenge_hash, binding, user, user_handle, rp_id, created_at FROM passkey_challenges WHERE challenge_hash = ? AND purpose = 'register'", [$hash]);
        if ($row === null) {
            return null;
        }
        $this->run('DELETE FROM passkey_challenges WHERE challenge_hash = ?', [$hash]);
        $good = hash_equals((string) $row['challenge_hash'], $hash)
            && hash_equals((string) $row['binding'], hash('sha256', $token))
            && $row['rp_id'] === $rpId
            && ($this->now)() - (int) $row['created_at'] < self::CHALLENGE_MS
            && $row['user'] === $user;
        return $good ? $row : null;
    }

    // The key sign-ins' challenges are made with (signInChallenge), made with the tables; null before.
    private function secret(): ?string
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'passkey_secrets'")->fetchColumn() === false) {
            return null;
        }
        $hex = $this->value("SELECT value FROM passkey_secrets WHERE name = 'sign-in'", []);
        return is_string($hex) && preg_match('/^[0-9a-f]{64}$/D', $hex) === 1 ? (string) hex2bin($hex) : null;
    }

    // ------------------------------------------------------------ helpers

    // Made when first used (passkey.md §4). A passkey's owner is a row of second_factors: when the
    // second step is taken off, its passkeys go with it (SQLite's foreign keys are on, PageStore). A
    // number is never given twice (AUTOINCREMENT), even after the newest is deleted: the browser's marks
    // of passkeys told of name them by it (the re-review's N1).
    //
    // The way of signing is cose_alg; NULL in a row that 0.10.0 or before wrote, where alg says it. A
    // CHECK of theirs lets alg be -7 or -257 only, and the shape of a table here only grows (updates.md
    // §11), so alg is -7 for the ways added since: those versions, gone back to, find the signature too
    // long or not good with the key, and refuse the passkey (passkey.md §4).
    private function tables(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS passkeys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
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
            used_at INTEGER,
            cose_alg INTEGER
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS passkeys_user ON passkeys (user)');
        if (!in_array('cose_alg', array_column($this->db->query('PRAGMA table_info(passkeys)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $this->db->exec('ALTER TABLE passkeys ADD COLUMN cose_alg INTEGER');
        }
        // Only each challenge's hash: a registration's, with the hash of the session it is bound to,
        // and a sign-in's once a signature over it checked out ("used", until it runs out).
        $this->db->exec('CREATE TABLE IF NOT EXISTS passkey_challenges (
            challenge_hash TEXT PRIMARY KEY,
            purpose TEXT NOT NULL CHECK (purpose IN (\'register\', \'used\')),
            binding TEXT NOT NULL,
            user TEXT,
            user_handle TEXT,
            rp_id TEXT NOT NULL,
            created_at INTEGER NOT NULL
        )');
        // The key of the sign-ins' challenges (signInChallenge). Not secret in the way a password is:
        // with it one makes challenges, which anyone may ask for anyway.
        $this->db->exec('CREATE TABLE IF NOT EXISTS passkey_secrets (
            name TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )');
        $this->db->prepare("INSERT OR IGNORE INTO passkey_secrets (name, value) VALUES ('sign-in', ?)")->execute([bin2hex(random_bytes(32))]);
    }

    private static function madeIn(PDO $db): bool
    {
        return $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'passkeys'")->fetchColumn() !== false;
    }

    /** @return array{status: int, body: array} */
    private static function refuse(string $reason): array
    {
        // The words are Standalone's to write, in the request's language (MESSAGES).
        return ['status' => self::STATUS[$reason] ?? 400, 'body' => ['ok' => false, 'reason' => $reason]];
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
