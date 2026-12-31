<?php
// Signing in with an account of another provider (OpenID Connect, the relying party's side;
// docs/design/external-login.md): settings.php's externalLogin, the sign-ins being made (their state,
// nonce and PKCE verifier, in the table external_flows), the provider's discovery document and keys,
// the code exchanged at its token endpoint, and the ID token checked here with PHP's openssl, or for
// ML-DSA-87 in pure PHP (MlDsa.php), as passkeys are (passkey.md §2.3). Who that makes signed in, and with which
// role, is Accounts' (openExternal); the ways are Standalone's.

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/MlDsa.php';

use PDO;

final class ExternalLogin
{
    /** A sign-in begun must come back within this (ms): its state, nonce and verifier are gone after. */
    public const FLOW_MS = 10 * 60_000;
    /**
     * Sign-ins begun within FLOW_MS from one source, past which it begins none (§4): counted by the
     * begins, kept the window whether the sign-in came back or not (the review's medium 1). None for
     * all together: a limit of all would let a few sources stop everyone (medium 2).
     */
    public const BEGINS_PER_SOURCE = 20;
    /**
     * Sign-ins begun by a link (§8.1: the sign-in page pressing the button by itself), within FLOW_MS
     * from one source, counted apart from the button's: another site can have a browser open the link
     * again and again, and must not use up the button's (the link's review, medium 1).
     */
    public const LINK_BEGINS_PER_SOURCE = 20;
    /** After the provider's discovery document could not be read, it is not asked again for this long (ms). */
    private const FAILED_MS = 60_000;
    /**
     * Claims people may change themselves at many providers (OpenID Connect Core §5.1): never a role's
     * (the review's low 3).
     */
    private const OWN_CLAIMS = ['name', 'given_name', 'family_name', 'middle_name', 'nickname', 'preferred_username', 'profile', 'picture', 'website', 'email', 'email_verified', 'gender', 'birthdate', 'zoneinfo', 'locale', 'phone_number', 'phone_number_verified', 'address', 'updated_at'];
    /** Cookies of the binding's name read from a request (a sibling subdomain may have planted some, §4). */
    public const BINDINGS = 4;
    /** The provider's discovery document and keys are kept this long (ms), §5.1 */
    private const CACHE_MS = 3_600_000;
    /** and keys fetched again for a kid not among them no sooner than this (ms) after the last fetch. */
    private const REFETCH_MS = 60_000;
    /** A fetch from the provider: at most this many bytes, in at most this many seconds, §5.1. */
    public const MAX_FETCH = 65_536;
    public const FETCH_SECONDS = 10;
    /** An ID token is at most this many bytes, §5.4. */
    private const MAX_TOKEN = 16_384;
    /** Clocks may differ by this many seconds (exp, iat, nbf, auth_time). */
    private const SKEW = 60;
    /** and by this many, before it was begun, for confirming who one is (§7). */
    private const REAUTH_SKEW = 5;
    /** The max_age sent when confirming who one is (§7): only so that auth_time comes. */
    public const REAUTH_MAX_AGE = 300;
    /** The settings' keys (§2), the methods of signing an ID token may be checked with, and the defaults. */
    public const KEYS = ['issuer', 'clientId', 'clientSecretFile', 'label', 'idTokenAlg', 'scopes', 'requireAmr', 'maxAge', 'roleClaim', 'roles'];
    public const ALGS = ['ES256', 'RS256', 'ES384', 'ML-DSA-87'];
    /**
     * The curve of each way of signing with ECDSA (RFC 7518 §3.4): its name in a JWK and to openssl,
     * the bytes of x, y, r and s, a public key's DER before its point (RFC 5480), and the hash.
     */
    private const CURVES = [
        'ES256' => ['crv' => 'P-256', 'name' => 'prime256v1', 'bytes' => 32, 'der' => '3059301306072a8648ce3d020106082a8648ce3d030107034200', 'hash' => 'sha256'],
        'ES384' => ['crv' => 'P-384', 'name' => 'secp384r1', 'bytes' => 48, 'der' => '3076301006072a8648ce3d020106052b81040022036200', 'hash' => 'sha384'],
    ];
    /** A client's secret is one line of at most this many bytes (in its file, clientSecretFile). */
    public const MAX_SECRET = 1024;
    public const DEFAULT_LABEL = '外部のアカウントでログイン';
    /**
     * The pages of the editor a sign-in comes back to: session.mjs's PAGES, the same expression (the
     * tests hold the two together). Nothing but these is ever put after the editor's folder, §3.1.
     */
    public const PAGES = '/^(?:index|home|posts|pages|data|parts|users|account|operations|inquiries|rules|design|settings|theme|types|terms|media|security|import|source|redirects|plugin-ui|editions)\.html(?:#[A-Za-z0-9=._%-]*)?$/D';
    /** The way the provider sends people back to, under the editor's folder (§3). */
    public const CALLBACK = '/api/login/external/callback';

    /** @var \Closure(): int */
    private \Closure $now;
    /** @var \Closure(string, string, array<string, string>, ?string): (array{status: int, body: string}|null) */
    private \Closure $http;

    /**
     * @param array{issuer: string, clientId: string, label: string, idTokenAlg: string, scopes: list<string>, requireAmr: list<string>, maxAge: int|null, roleClaim: string, roles: array<string, string>} $config as settings() makes it
     * @param ?\Closure $http how to ask the provider: (method, url, headers, body) => [status, body], or null when it could not be reached; null fetches (fetch())
     */
    public function __construct(
        private readonly PDO $db,
        private readonly array $config,
        #[\SensitiveParameter] private readonly string $secret,
        /** The provider's discovery document and keys, kept (WGE_DATA/external-login.json) */
        private readonly string $cacheFile,
        ?\Closure $http = null,
        ?\Closure $now = null,
        private readonly int $beginsPerSource = self::BEGINS_PER_SOURCE,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->http = $http ?? self::fetch(...);
        $db->exec('CREATE TABLE IF NOT EXISTS external_flows (
            state_hash TEXT PRIMARY KEY,
            binding_hash TEXT NOT NULL,
            nonce TEXT NOT NULL,
            verifier TEXT NOT NULL,
            purpose TEXT NOT NULL CHECK (purpose IN (\'login\', \'reauth\')),
            session_hash TEXT,
            origin TEXT NOT NULL,
            base TEXT NOT NULL,
            next TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT \'\',
            device TEXT,
            created_at INTEGER NOT NULL
        )');
        // What begin() takes away each time, found by its time however many sources wrote rows (the re-review's low 1).
        $db->exec('CREATE INDEX IF NOT EXISTS external_flows_created ON external_flows (created_at)');
        // The sign-ins begun, by where they came from, for the limit (§4): kept FLOW_MS.
        $db->exec('CREATE TABLE IF NOT EXISTS external_begins (
            id INTEGER PRIMARY KEY,
            source TEXT NOT NULL,
            at INTEGER NOT NULL
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS external_begins_source ON external_begins (source, at)');
        $db->exec('CREATE INDEX IF NOT EXISTS external_begins_at ON external_begins (at)');
    }

    /** The secret is never shown (var_dump, print_r, an exception's trace of arguments). */
    public function __debugInfo(): array
    {
        return ['issuer' => $this->config['issuer'], 'clientId' => $this->config['clientId'], 'secret' => '(hidden)'];
    }

    /**
     * settings.php's externalLogin checked and made whole (§2), or why it cannot be used (words for the
     * error log; never the secret). Null: not set. The secret is read from its file here, as smtp's
     * passwordFile is (SecretFile), never from inside $served (the site's folder).
     *
     * @param list<string> $served folders the web server hands out as they are (the site's)
     * @return array{config: array, secret: string}|string|null
     */
    public static function settings(mixed $setting, bool $secondFactorRequired, array $served = []): array|string|null
    {
        if ($setting === null) {
            return null;
        }
        if (!is_array($setting) || array_is_list($setting)) {
            return 'externalLogin must be null, or the settings of signing in with another provider\'s accounts as an array';
        }
        $unknown = array_diff(array_keys($setting), self::KEYS);
        if ($unknown !== []) {
            return 'externalLogin has keys it does not know: ' . implode(', ', array_map('strval', $unknown)) . ' (it knows ' . implode(', ', self::KEYS) . ')';
        }
        $issuer = $setting['issuer'] ?? null;
        if (!is_string($issuer) || strlen($issuer) > 255 || self::endpointProblem($issuer, $issuer) !== null || str_contains($issuer, '?') || str_contains($issuer, '#')) {
            return 'externalLogin.issuer must be the provider\'s address as its discovery document names it: https:// (http:// for 127.0.0.1, localhost and [::1] only), no query, 255 bytes at most';
        }
        $client = $setting['clientId'] ?? null;
        if (!is_string($client) || $client === '' || strlen($client) > 255 || preg_match('/[\x00-\x20\x7f]/', $client) === 1) {
            return 'externalLogin.clientId must be the client\'s name the provider gave (no spaces, 255 bytes at most)';
        }
        $secret = SecretFile::read($setting['clientSecretFile'] ?? null, 'externalLogin: clientSecretFile', 'the client\'s secret', '/run/secrets/wge-oidc', $served, 'a client\'s secret', self::MAX_SECRET);
        if (is_array($secret)) {
            return $secret[0];
        }
        if (!SecretFile::oneLine($secret, self::MAX_SECRET)) {
            return 'externalLogin: clientSecretFile must hold one line of at most ' . self::MAX_SECRET . ' bytes in UTF-8 (one line end at its end is taken off)';
        }
        $label = $setting['label'] ?? self::DEFAULT_LABEL;
        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 40 || !mb_check_encoding($label, 'UTF-8') || preg_match('/\p{C}/u', $label) === 1) {
            return 'externalLogin.label must be the words of the sign-in button (1 to 40 characters)';
        }
        $alg = $setting['idTokenAlg'] ?? 'ES256';
        if (!in_array($alg, self::ALGS, true)) {
            return 'externalLogin.idTokenAlg must be "ES256", "RS256", "ES384" or "ML-DSA-87" (the one way the provider signs its ID tokens)';
        }
        $scopes = $setting['scopes'] ?? ['openid', 'profile'];
        if (!is_array($scopes) || !array_is_list($scopes) || !in_array('openid', $scopes, true) || count($scopes) > 20) {
            return 'externalLogin.scopes must be a list of scopes with "openid" among them';
        }
        foreach ($scopes as $scope) {
            if (!is_string($scope) || preg_match('/^[\x21\x23-\x5b\x5d-\x7e]{1,64}$/D', $scope) !== 1) {
                return 'externalLogin.scopes must be scopes as OAuth writes them (no spaces or quotes)';
            }
        }
        $amr = $setting['requireAmr'] ?? ['mfa'];
        if (!is_array($amr) || !array_is_list($amr) || count($amr) > 10) {
            return 'externalLogin.requireAmr must be a list of the amr values an ID token must have, such as ["mfa"] (or [])';
        }
        foreach ($amr as $value) {
            if (!is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $value) !== 1) {
                return 'externalLogin.requireAmr must be amr values such as "mfa", "pwd" or "hwk"';
            }
        }
        // Where everyone signs in with a second step (secondFactor "required"), the provider's own
        // second step stands for it (§6.1): only when the settings ask for it.
        if ($secondFactorRequired && !in_array('mfa', $amr, true)) {
            return 'externalLogin.requireAmr must have "mfa" where secondFactor is "required": people of another provider sign in here with that provider\'s second step in place of this site\'s (or make secondFactor "optional")';
        }
        $maxAge = array_key_exists('maxAge', $setting) ? $setting['maxAge'] : 600;
        if ($maxAge !== null && (!is_int($maxAge) || $maxAge < 0 || $maxAge > 86_400)) {
            return 'externalLogin.maxAge must be seconds from 0 to 86400 (how lately one must have signed in at the provider), or null';
        }
        $claim = $setting['roleClaim'] ?? 'roles';
        if (!is_string($claim) || preg_match('/^[A-Za-z0-9_.:\/-]{1,128}$/D', $claim) !== 1 || in_array($claim, ['iss', 'aud', 'sub', 'exp', 'iat', 'nbf', 'nonce', 'azp', 'auth_time', 'amr', 'acr', 'jti'], true)) {
            return 'externalLogin.roleClaim must be the name of the ID token\'s claim the role is read from, such as "roles"';
        }
        if (in_array($claim, self::OWN_CLAIMS, true)) {
            return 'externalLogin.roleClaim must not be "' . $claim . '": people can change that claim themselves at many providers, and would choose their own role';
        }
        $roles = $setting['roles'] ?? ['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer'];
        if (!is_array($roles) || $roles === [] || array_is_list($roles) || count($roles) > 50) {
            return 'externalLogin.roles must map the claim\'s values to roles, such as ["site-admin" => "admin", "site-editor" => "editor"]';
        }
        foreach ($roles as $value => $role) {
            if (!is_string($value) || $value === '' || strlen($value) > 128 || !is_string($role) || !isset(Accounts::ROLES[$role])) {
                return 'externalLogin.roles must map the claim\'s values to "admin", "editor" or "writer"';
            }
        }
        return ['config' => [
            'issuer' => $issuer,
            'clientId' => $client,
            'label' => trim($label),
            'idTokenAlg' => $alg,
            'scopes' => array_values(array_unique($scopes)),
            'requireAmr' => array_values(array_unique($amr)),
            'maxAge' => $maxAge,
            'roleClaim' => $claim,
            'roles' => $roles,
        ], 'secret' => $secret];
    }

    public function label(): string
    {
        return $this->config['label'];
    }

    public function issuer(): string
    {
        return $this->config['issuer'];
    }

    /** The address the provider sends people back to, for an editor at $origin in $base (§3). */
    public static function redirectUri(string $origin, string $base): string
    {
        return $origin . $base . self::CALLBACK;
    }

    /** A page of the editor to come back to: $next when it is one of PAGES, else the home (§3.1). */
    public static function page(mixed $next): string
    {
        return is_string($next) && strlen($next) <= 200 && preg_match(self::PAGES, $next) === 1 && $next !== 'index.html' ? $next : 'home.html';
    }

    // ------------------------------------------------------------ beginning

    /**
     * A sign-in begun (§4): the provider's address to go to, and the binding's value for the cookie.
     * $purpose "login", or "reauth" for confirming who one is again (§7), with the session's token's
     * hash. $device is the browser's marks of the sign-in notices (mail.md §13), sent with this request
     * (the editor's own) but not with the provider's way back (their cookie is Strict): kept for it.
     * Refused: "throttled" (too many begun), "provider" (its discovery document cannot be read).
     *
     * @return array{ok: true, url: string, binding: string}|array{ok: false, reason: string}
     */
    public function begin(string $purpose, string $origin, string $base, string $next, string $source, ?string $sessionHash = null, ?string $device = null, bool $link = false): array
    {
        $now = ($this->now)();
        // Begun by a link: counted under a source of its own, to a limit of its own (§8.1).
        $limit = $link ? self::LINK_BEGINS_PER_SOURCE : $this->beginsPerSource;
        $counted = $link ? 'link ' . $source : $source;
        $this->run('DELETE FROM external_flows WHERE created_at <= ?', [$now - self::FLOW_MS]);
        // Counted before anything is asked of the provider, and whatever comes of it.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->run('DELETE FROM external_begins WHERE at <= ?', [$now - self::FLOW_MS]);
            $mine = (int) $this->value('SELECT COUNT(*) FROM external_begins WHERE source = ? AND at > ?', [$counted, $now - self::FLOW_MS]);
            if ($mine < $limit) {
                $this->run('INSERT INTO external_begins (source, at) VALUES (?, ?)', [$counted, $now]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if ($mine >= $limit) {
            return ['ok' => false, 'reason' => $link ? 'link-limit' : 'throttled'];
        }
        $provider = $this->discovery();
        if (is_string($provider)) {
            self::log('the provider\'s discovery document: ' . $provider);
            return ['ok' => false, 'reason' => 'provider'];
        }
        $state = self::b64(random_bytes(32));
        $nonce = self::b64(random_bytes(32));
        $verifier = self::b64(random_bytes(32));
        $binding = self::b64(random_bytes(32));
        $this->run('INSERT INTO external_flows (state_hash, binding_hash, nonce, verifier, purpose, session_hash, origin, base, next, source, device, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            hash('sha256', $state), hash('sha256', $binding), $nonce, $verifier, $purpose, $sessionHash, $origin, $base, self::page($next), $source, $device !== null && strlen($device) <= 1024 ? $device : null, $now,
        ]);
        $query = [
            'response_type' => 'code',
            'client_id' => $this->config['clientId'],
            'redirect_uri' => self::redirectUri($origin, $base),
            'scope' => implode(' ', $this->config['scopes']),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::b64(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        // Confirming who one is: signing in at the provider again, now (§7). prompt=login has it asked
        // again; max_age is sent so that auth_time comes (OpenID Connect Core §3.1.2.1), never 0: a
        // provider that takes the older of the password's and the second step's times would then refuse
        // whoever took more than a moment between the two. That it was signed in again after this began
        // is checked here (idToken: auth_time not before the sign-in was begun).
        if ($purpose === 'reauth') {
            $query += ['max_age' => (string) self::REAUTH_MAX_AGE, 'prompt' => 'login'];
        } elseif ($this->config['maxAge'] !== null) {
            $query['max_age'] = (string) $this->config['maxAge'];
        }
        $endpoint = $provider['authorization_endpoint'];
        return ['ok' => true, 'url' => $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'binding' => $binding];
    }

    // ------------------------------------------------------------ coming back

    /**
     * The provider's answer at CALLBACK (§3, §4, §5): the sign-in it ends taken (once), its binding
     * matched, the code exchanged and the ID token checked. Ok: who it is (sub, name, role, the amr,
     * auth_time) and the sign-in (purpose, session's hash, origin, next). Else why not, with the sign-in
     * when it was found (to send back to its page): flow, denied, provider, token, mfa, stale, no-role,
     * role-ambiguous.
     *
     * @param string $query the target's query, as received (after "?")
     * @param list<string> $bindings the values of the binding's cookies the browser sent
     * @return array{ok: bool, reason?: string, flow?: array, identity?: array}
     */
    public function finish(string $query, array $bindings): array
    {
        $params = self::query($query);
        $state = $params['state'] ?? null;
        if ($params === null || !is_string($state) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) !== 1) {
            return ['ok' => false, 'reason' => 'flow'];
        }
        $flow = $this->take($state, $bindings);
        if ($flow === null) {
            return ['ok' => false, 'reason' => 'flow'];
        }
        $out = ['flow' => $flow];
        // RFC 9207: an iss with the answer is this provider's.
        if (isset($params['iss']) && $params['iss'] !== $this->config['issuer']) {
            self::log('the answer\'s iss is not the provider\'s');
            return $out + ['ok' => false, 'reason' => 'provider'];
        }
        if (isset($params['error'])) {
            // The provider's description is not shown (it would read as this site's words).
            return $out + ['ok' => false, 'reason' => 'denied'];
        }
        $code = $params['code'] ?? null;
        if (!is_string($code) || $code === '' || strlen($code) > 2048) {
            return $out + ['ok' => false, 'reason' => 'flow'];
        }
        $provider = $this->discovery();
        if (is_string($provider)) {
            self::log('the provider\'s discovery document: ' . $provider);
            return $out + ['ok' => false, 'reason' => 'provider'];
        }
        $token = $this->exchange($provider['token_endpoint'], $code, (string) $flow['verifier'], self::redirectUri((string) $flow['origin'], (string) $flow['base']));
        if (is_string($token)) {
            self::log('the token endpoint: ' . $token);
            return $out + ['ok' => false, 'reason' => 'provider'];
        }
        $checked = $this->idToken($token, $flow);
        if (isset($checked['reason'])) {
            return $out + ['ok' => false, 'reason' => $checked['reason']] + (isset($checked['sub']) ? ['subject' => $checked['sub']] : []);
        }
        return $out + ['ok' => true, 'identity' => $checked];
    }

    /**
     * The sign-in whose state this is, taken (deleted) whether it is good or not: only while within
     * FLOW_MS and when one of the browser's binding cookies is its own (§4). Its origin and folder make
     * the redirect_uri again, as begin() sent it.
     */
    private function take(string $state, array $bindings): ?array
    {
        $hash = hash('sha256', $state);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->row('SELECT * FROM external_flows WHERE state_hash = ?', [$hash]);
            if ($row !== null) {
                $this->run('DELETE FROM external_flows WHERE state_hash = ?', [$hash]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if ($row === null || !hash_equals((string) $row['state_hash'], $hash) || ($this->now)() - (int) $row['created_at'] >= self::FLOW_MS) {
            return null;
        }
        $bound = false;
        foreach (array_slice($bindings, 0, self::BINDINGS) as $value) {
            $bound = hash_equals((string) $row['binding_hash'], hash('sha256', (string) $value)) || $bound;
        }
        if (!$bound) {
            return null;
        }
        return ['purpose' => (string) $row['purpose'], 'sessionHash' => $row['session_hash'], 'origin' => (string) $row['origin'], 'base' => (string) $row['base'], 'next' => (string) $row['next'], 'device' => $row['device'] === null ? null : (string) $row['device'], 'nonce' => (string) $row['nonce'], 'verifier' => (string) $row['verifier'], 'createdAt' => (int) $row['created_at']];
    }

    /** The code exchanged at the token endpoint (§5.3): the ID token, or why not (for the log). */
    private function exchange(string $endpoint, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirect): string|array
    {
        // client_secret_basic: each form-encoded, then joined (RFC 6749 §2.3.1).
        $basic = base64_encode(urlencode($this->config['clientId']) . ':' . urlencode($this->secret));
        $body = http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier], '', '&', PHP_QUERY_RFC1738);
        $answer = ($this->http)('POST', $endpoint, ['Authorization' => 'Basic ' . $basic, 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], $body);
        if ($answer === null) {
            return 'could not be reached';
        }
        if ($answer['status'] !== 200) {
            $error = json_decode($answer['body'], true);
            return 'answered ' . $answer['status'] . (is_array($error) && is_string($error['error'] ?? null) ? ' ' . substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $error['error']), 0, 64) : '');
        }
        $json = json_decode($answer['body'], true, 16);
        if (!is_array($json) || !is_string($json['id_token'] ?? null)) {
            return 'answered without an ID token';
        }
        return ['id_token' => $json['id_token']];
    }

    /**
     * The ID token checked (§5.4) for the sign-in $flow: who it is, or ['reason' => …].
     *
     * @return array{sub: string, name: string, role: string, amr: list<string>, authTime: int|null}|array{reason: string, sub?: string}
     */
    private function idToken(array $token, array $flow): array
    {
        $jwt = $token['id_token'];
        $parts = explode('.', $jwt);
        if (strlen($jwt) > self::MAX_TOKEN || count($parts) !== 3) {
            return $this->bad('the ID token is not a signed JWT');
        }
        $header = self::json(self::unb64($parts[0]));
        $claims = self::json(self::unb64($parts[1]));
        $signature = self::unb64($parts[2]);
        if ($header === null || $claims === null || $signature === null) {
            return $this->bad('the ID token cannot be read');
        }
        // The one way of signing the settings name: never "none", never one keyed with the client's secret.
        if (($header['alg'] ?? null) !== $this->config['idTokenAlg']) {
            return $this->bad('the ID token is signed with ' . (is_string($header['alg'] ?? null) ? preg_replace('/[^A-Za-z0-9-]/', '', (string) $header['alg']) : 'nothing') . ', not ' . $this->config['idTokenAlg']);
        }
        if (array_key_exists('crit', $header)) {
            return $this->bad('the ID token has critical header parameters');
        }
        $kid = $header['kid'] ?? null;
        if ($kid !== null && (!is_string($kid) || strlen($kid) > 256)) {
            return $this->bad('the ID token\'s kid is not a string');
        }
        $key = $this->key($kid);
        if ($key === null) {
            return $this->bad('no key of the provider\'s fits the ID token');
        }
        if (!self::verify($this->config['idTokenAlg'], $parts[0] . '.' . $parts[1], $signature, $key)) {
            return $this->bad('the ID token\'s signature does not check out');
        }
        $now = intdiv(($this->now)(), 1000);
        $client = $this->config['clientId'];
        if (($claims['iss'] ?? null) !== $this->config['issuer']) {
            return $this->bad('the ID token\'s iss is not the provider\'s');
        }
        $aud = $claims['aud'] ?? null;
        $audiences = is_string($aud) ? [$aud] : (is_array($aud) && array_is_list($aud) ? $aud : null);
        if ($audiences === null || !in_array($client, $audiences, true)) {
            return $this->bad('the ID token\'s aud does not name this client');
        }
        if ((count($audiences) > 1 || array_key_exists('azp', $claims)) && ($claims['azp'] ?? null) !== $client) {
            return $this->bad('the ID token\'s azp is not this client');
        }
        $exp = $claims['exp'] ?? null;
        $iat = $claims['iat'] ?? null;
        if (!self::isTime($exp) || !self::isTime($iat)) {
            return $this->bad('the ID token has no exp or iat');
        }
        if ($exp + self::SKEW <= $now) {
            return $this->bad('the ID token has run out (exp)');
        }
        if ($iat - self::SKEW > $now || $iat + self::SKEW < intdiv($flow['createdAt'], 1000)) {
            return $this->bad('the ID token was not made for this sign-in (iat)');
        }
        if (array_key_exists('nbf', $claims) && (!self::isTime($claims['nbf']) || $claims['nbf'] - self::SKEW > $now)) {
            return $this->bad('the ID token is not good yet (nbf)');
        }
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($flow['nonce'], $claims['nonce'])) {
            return $this->bad('the ID token\'s nonce is not this sign-in\'s');
        }
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || $sub === '' || strlen($sub) > 255 || preg_match('/[\x00-\x1f\x7f]/', $sub) === 1 || !mb_check_encoding($sub, 'UTF-8')) {
            return $this->bad('the ID token has no sub');
        }
        // How lately one signed in at the provider (§5.4): asked for with max_age, so needed.
        $authTime = $claims['auth_time'] ?? null;
        $reauth = $flow['purpose'] === 'reauth';
        if ($reauth || $this->config['maxAge'] !== null) {
            if (!self::isTime($authTime)) {
                return $this->bad('the ID token has no auth_time');
            }
            // Confirming who one is: signed in at the provider after it was begun, clocks a few seconds
            // apart at most (a sign-in of the minute before is not one made for it; the review's low 5).
            $fresh = $reauth ? $authTime + self::REAUTH_SKEW >= intdiv($flow['createdAt'], 1000) : $now - $authTime <= $this->config['maxAge'] + self::SKEW;
            if (!$fresh || $authTime - self::SKEW > $now) {
                self::log('the ID token\'s auth_time is too old');
                return ['reason' => 'stale'];
            }
        }
        $amr = $claims['amr'] ?? [];
        if (!is_array($amr) || !array_is_list($amr) || array_filter($amr, static fn (mixed $v): bool => !is_string($v)) !== []) {
            return $this->bad('the ID token\'s amr is not a list of strings');
        }
        if (array_diff($this->config['requireAmr'], $amr) !== []) {
            self::log('the ID token\'s amr lacks ' . implode(', ', array_diff($this->config['requireAmr'], $amr)));
            return ['reason' => 'mfa'];
        }
        $role = $this->roleOf($claims[$this->config['roleClaim']] ?? null);
        if (!isset(Accounts::ROLES[$role])) {
            // Who it is, all the same: an account of theirs here has its sessions ended (§10, 2).
            return ['reason' => $role, 'sub' => $sub];
        }
        $name = is_string($claims['name'] ?? null) ? self::displayName($claims['name']) : '';
        return ['sub' => $sub, 'name' => $name, 'role' => $role, 'amr' => array_values($amr), 'authTime' => is_int($authTime) || is_float($authTime) ? (int) $authTime : null];
    }

    /** The role the claim's values map to (§5.4): one kind only, else "no-role" or "role-ambiguous". */
    private function roleOf(mixed $value): string
    {
        $values = is_string($value) ? [$value] : (is_array($value) && array_is_list($value) ? $value : []);
        $roles = [];
        foreach ($values as $one) {
            if (is_string($one) && isset($this->config['roles'][$one])) {
                $roles[$this->config['roles'][$one]] = true;
            }
        }
        return match (count($roles)) { 0 => 'no-role', 1 => (string) array_key_first($roles), default => 'role-ambiguous' };
    }

    /** A display name as it may be shown: no control or format characters, 64 characters at most. */
    public static function displayName(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            return '';
        }
        return mb_substr(trim((string) preg_replace('/[\p{C}]+/u', ' ', $name)), 0, 64);
    }

    /** @return array{reason: 'token'} */
    private function bad(string $why): array
    {
        self::log($why);
        return ['reason' => 'token'];
    }

    // ------------------------------------------------------------ the provider's documents

    /**
     * The provider's discovery document (§5.2), checked: the endpoints, or why not.
     *
     * @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string}|string
     */
    private function discovery(): array|string
    {
        $cache = $this->cache();
        $now = ($this->now)();
        if (is_array($cache['discovery'] ?? null) && $now - (int) ($cache['discoveryAt'] ?? 0) < self::CACHE_MS && $now >= (int) ($cache['discoveryAt'] ?? 0)) {
            return $cache['discovery'];
        }
        // Failed a moment ago: not asked again yet (the review's low 1: a provider down would be asked at every begin).
        $failed = (int) ($cache['failedAt'] ?? 0);
        if ($now - $failed < self::FAILED_MS && $now >= $failed) {
            return 'could not be read a moment ago (asked again a minute after)';
        }
        $problem = $this->fetchDiscovery($now, $cache);
        if (is_string($problem)) {
            $this->saveCache(['failedAt' => $now] + $this->cache());
        }
        return $problem;
    }

    /** @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string}|string */
    private function fetchDiscovery(int $now, array $cache): array|string
    {
        $issuer = $this->config['issuer'];
        $answer = ($this->http)('GET', rtrim($issuer, '/') . '/.well-known/openid-configuration', ['Accept' => 'application/json'], null);
        if ($answer === null || $answer['status'] !== 200) {
            return $answer === null ? 'could not be reached' : 'answered ' . $answer['status'];
        }
        $doc = json_decode($answer['body'], true, 16);
        if (!is_array($doc)) {
            return 'is not JSON';
        }
        if (($doc['issuer'] ?? null) !== $issuer) {
            return 'names another issuer (the setting must be the same, to the last "/")';
        }
        $out = [];
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $url = $doc[$key] ?? null;
            if (!is_string($url) || ($problem = self::endpointProblem($url, $issuer)) !== null) {
                return "{$key} {$problem}";
            }
            $out[$key] = $url;
        }
        if (isset($doc['code_challenge_methods_supported']) && (!is_array($doc['code_challenge_methods_supported']) || !in_array('S256', $doc['code_challenge_methods_supported'], true))) {
            return 'does not take PKCE with S256';
        }
        if (isset($doc['id_token_signing_alg_values_supported']) && (!is_array($doc['id_token_signing_alg_values_supported']) || !in_array($this->config['idTokenAlg'], $doc['id_token_signing_alg_values_supported'], true))) {
            return 'does not sign ID tokens with ' . $this->config['idTokenAlg'];
        }
        $this->saveCache(['issuer' => $issuer, 'discovery' => $out, 'discoveryAt' => $now] + array_intersect_key($cache, ['jwks' => 1, 'jwksAt' => 1]));
        return $out;
    }

    /**
     * The provider's key for an ID token (§5.4): the JWKS' key of $kid (or the one key that fits, with
     * none), as publicKey() reads it; fetched again for a kid not known, no sooner than REFETCH_MS.
     */
    private function key(?string $kid): \OpenSSLAsymmetricKey|string|null
    {
        $cache = $this->cache();
        $now = ($this->now)();
        $at = (int) ($cache['jwksAt'] ?? 0);
        $keys = is_array($cache['jwks'] ?? null) && $now - $at < self::CACHE_MS && $now >= $at ? $cache['jwks'] : null;
        $found = $keys === null ? null : $this->pick($keys, $kid);
        if ($found === null && ($keys === null || $now - $at >= self::REFETCH_MS)) {
            $provider = $this->discovery();
            if (is_string($provider)) {
                self::log('the provider\'s discovery document: ' . $provider);
                return null;
            }
            $answer = ($this->http)('GET', $provider['jwks_uri'], ['Accept' => 'application/json'], null);
            $doc = $answer === null || $answer['status'] !== 200 ? null : json_decode($answer['body'], true, 16);
            if (!is_array($doc) || !is_array($doc['keys'] ?? null) || !array_is_list($doc['keys'])) {
                self::log('the provider\'s keys (jwks_uri) could not be read');
                return null;
            }
            $keys = array_values(array_filter($doc['keys'], 'is_array'));
            $this->saveCache(['jwks' => $keys, 'jwksAt' => $now] + $this->cache());
            $found = $this->pick($keys, $kid);
        }
        return $found;
    }

    /**
     * The key of $kid among $keys that fits the way of signing (§5.4), as publicKey() reads it. A key
     * of a kind not known here among them (RFC 7517 §5) fits none, and is passed over.
     */
    private function pick(array $keys, ?string $kid): \OpenSSLAsymmetricKey|string|null
    {
        $alg = $this->config['idTokenAlg'];
        $fit = [];
        foreach ($keys as $jwk) {
            if (!is_array($jwk) || ($kid !== null && ($jwk['kid'] ?? null) !== $kid)) {
                continue;
            }
            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }
            if (isset($jwk['alg']) && $jwk['alg'] !== $alg) {
                continue;
            }
            $key = self::publicKey($jwk, $alg);
            if ($key !== null) {
                $fit[] = $key;
            }
        }
        // With a kid, the one of it; without, only when exactly one key fits.
        return count($fit) === 1 ? $fit[0] : null;
    }

    /**
     * A JWK (RFC 7517) as openssl reads it, for $alg: ES256, an EC key on P-256; ES384, one on P-384;
     * RS256, an RSA key of 2048 to 4096 bits whose exponent is 65537. For ML-DSA-87, an AKP key of that
     * alg (RFC 9964 §3): its public key's bytes. Null for anything else (passkey.md's publicKey, as JWK).
     */
    public static function publicKey(array $jwk, string $alg): \OpenSSLAsymmetricKey|string|null
    {
        if ($alg === 'ML-DSA-87') {
            $pub = is_string($jwk['pub'] ?? null) ? self::unb64($jwk['pub']) : null;
            // An AKP key says its alg itself (required, RFC 9964 §3): -44's and -65's are not this one's.
            return ($jwk['kty'] ?? null) === 'AKP' && ($jwk['alg'] ?? null) === $alg && $pub !== null && strlen($pub) === MlDsa::KEY_BYTES[87] ? $pub : null;
        }
        $curve = self::CURVES[$alg] ?? null;
        if ($curve !== null) {
            $x = is_string($jwk['x'] ?? null) ? self::unb64($jwk['x']) : null;
            $y = is_string($jwk['y'] ?? null) ? self::unb64($jwk['y']) : null;
            if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== $curve['crv'] || $x === null || $y === null || strlen($x) !== $curve['bytes'] || strlen($y) !== $curve['bytes']) {
                return null;
            }
            $der = (string) hex2bin($curve['der']) . "\x04" . $x . $y;
            $type = OPENSSL_KEYTYPE_EC;
        } elseif ($alg === 'RS256') {
            $n = is_string($jwk['n'] ?? null) ? self::unb64($jwk['n']) : null;
            $e = is_string($jwk['e'] ?? null) ? self::unb64($jwk['e']) : null;
            if (($jwk['kty'] ?? null) !== 'RSA' || $n === null || $e === null) {
                return null;
            }
            $modulus = ltrim($n, "\0");
            // e = 1 would make a "signature" with no private key (passkey.md's review): 65537 only.
            if (strlen($modulus) < 256 || strlen($modulus) > 512 || (ord($modulus[-1]) & 1) === 0 || ltrim($e, "\0") !== "\x01\x00\x01") {
                return null;
            }
            $der = self::der(0x30, self::der(0x30, (string) hex2bin('06092a864886f70d0101010500'))
                . self::der(0x03, "\0" . self::der(0x30, self::derInteger($modulus) . self::derInteger("\x01\x00\x01"))));
            $type = OPENSSL_KEYTYPE_RSA;
        } else {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        self::clearOpensslErrors();
        if ($key === false || !is_array($details) || $details['type'] !== $type) {
            return null;
        }
        if ($type === OPENSSL_KEYTYPE_EC ? ($details['ec']['curve_name'] ?? '') !== $curve['name'] : ($details['bits'] < 2048 || $details['bits'] > 4096)) {
            return null;
        }
        return $key;
    }

    /**
     * Whether $signature over $input checks out with $key (publicKey()'s) for $alg (ES256: 64 bytes, r
     * then s; ES384: 96, so too).
     */
    public static function verify(string $alg, string $input, string $signature, \OpenSSLAsymmetricKey|string $key): bool
    {
        if ($alg === 'ML-DSA-87' || is_string($key)) {
            return $alg === 'ML-DSA-87' && is_string($key) && MlDsa::verify(87, $key, $input, $signature);
        }
        $curve = self::CURVES[$alg] ?? null;
        if ($curve !== null) {
            if (strlen($signature) !== 2 * $curve['bytes']) {
                return false;
            }
            $r = ltrim(substr($signature, 0, $curve['bytes']), "\0");
            $s = ltrim(substr($signature, $curve['bytes']), "\0");
            if ($r === '' || $s === '') {
                return false;
            }
            $signature = self::der(0x30, self::derInteger($r) . self::derInteger($s));
        } elseif ($alg !== 'RS256') {
            return false;
        }
        $ok = openssl_verify($input, $signature, $key, $curve['hash'] ?? 'sha256');
        self::clearOpensslErrors();
        return $ok === 1;
    }

    // ------------------------------------------------------------ helpers

    /**
     * Why an endpoint cannot be used (§5.2), or null: https, or http on this machine where the issuer
     * is on this machine too (the tests); no userinfo, no fragment.
     */
    public static function endpointProblem(string $url, string $issuer): ?string
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f-\xff]/', $url) === 1 || str_contains($url, '#')) {
            return 'is not an address';
        }
        $loopback = '#^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?(?:/|$)#';
        if (preg_match('#^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/|$)#', $url) === 1) {
            return null;
        }
        if (preg_match($loopback, $url) === 1 && preg_match($loopback, $issuer) === 1) {
            return null;
        }
        return 'must be https://';
    }

    /**
     * A query (application/x-www-form-urlencoded) as names and values, or null when it cannot be
     * trusted: longer than 4096 bytes, a name twice (which one would count), or a value that is not
     * a plain string.
     *
     * @return array<string, string>|null
     */
    public static function query(string $query): ?array
    {
        if (strlen($query) > 4096) {
            return null;
        }
        $out = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (isset($out[$name])) {
                return null;
            }
            $out[$name] = urldecode($value);
        }
        return $out;
    }

    /**
     * Asks the provider (§5.1): no redirects followed, FETCH_SECONDS in all, MAX_FETCH bytes at most;
     * https only (http on this machine, for the tests). cURL where it is there, else PHP's streams.
     * Null when it could not be reached or answered more than it may.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string}|null
     */
    public static function fetch(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body): ?array
    {
        $local = preg_match('#^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?/#', $url) === 1;
        if (!$local && !str_starts_with($url, 'https://')) {
            return null;
        }
        $lines = [];
        foreach ($headers + ['User-Agent' => 'WebGenEngine'] as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $out = '';
            $over = false;
            $h = curl_init($url);
            $protocols = $local ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
            curl_setopt_array($h, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => $protocols,
                CURLOPT_CONNECTTIMEOUT => self::FETCH_SECONDS,
                CURLOPT_TIMEOUT => self::FETCH_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$out, &$over): int {
                    if (strlen($out) + strlen($chunk) > self::MAX_FETCH) {
                        $over = true;
                        return 0;
                    }
                    $out .= $chunk;
                    return strlen($chunk);
                },
            ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
            $done = curl_exec($h);
            $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            if (PHP_VERSION_ID < 80500) {
                curl_close($h);
            }
            return $done === false || $over ? null : ['status' => $status, 'body' => $out];
        }
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }
        $until = microtime(true) + self::FETCH_SECONDS;
        $context = stream_context_create([
            'http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body ?? '', 'follow_location' => 0, 'max_redirects' => 1, 'timeout' => self::FETCH_SECONDS, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            return null;
        }
        $out = '';
        while (!feof($stream)) {
            $left = $until - microtime(true);
            if ($left <= 0 || strlen($out) > self::MAX_FETCH) {
                fclose($stream);
                return null;
            }
            stream_set_timeout($stream, max(1, (int) ceil($left)));
            $piece = fread($stream, 16_384);
            if ($piece === false || ($piece === '' && (stream_get_meta_data($stream)['timed_out'] ?? false))) {
                fclose($stream);
                return null;
            }
            $out .= $piece;
        }
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return strlen($out) > self::MAX_FETCH ? null : ['status' => $status, 'body' => $out];
    }

    /** The kept documents, for this issuer only (another's are not read). */
    private function cache(): array
    {
        $text = is_file($this->cacheFile) ? @file_get_contents($this->cacheFile, false, null, 0, 4 * self::MAX_FETCH) : false;
        $cache = is_string($text) ? json_decode($text, true, 32) : null;
        return is_array($cache) && ($cache['issuer'] ?? null) === $this->config['issuer'] ? $cache : ['issuer' => $this->config['issuer']];
    }

    private function saveCache(array $cache): void
    {
        $cache['issuer'] = $this->config['issuer'];
        $tmp = $this->cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $this->cacheFile) || @unlink($tmp);
        }
    }

    private static function isTime(mixed $value): bool
    {
        return (is_int($value) || (is_float($value) && is_finite($value))) && $value >= 0 && $value < 1e11;
    }

    /** A JSON object, or null. */
    private static function json(?string $text): ?array
    {
        if ($text === null) {
            return null;
        }
        $value = json_decode($text, true, 16);
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** base64url without padding, strictly; null when it is not that. */
    public static function unb64(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1 || strlen($text) % 4 === 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        return $bytes === false ? null : $bytes;
    }

    private static function der(int $tag, string $content): string
    {
        $n = strlen($content);
        $length = $n < 0x80 ? chr($n) : chr(0x80 | strlen(ltrim(pack('N', $n), "\0"))) . ltrim(pack('N', $n), "\0");
        return chr($tag) . $length . $content;
    }

    private static function derInteger(string $unsigned): string
    {
        return self::der(0x02, (ord($unsigned[0]) & 0x80) !== 0 ? "\0" . $unsigned : $unsigned);
    }

    private static function clearOpensslErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }

    /** Why a sign-in was refused, for the operator (never a token, a code or the secret). */
    private static function log(string $why): void
    {
        error_log('wge: external login: ' . $why);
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
