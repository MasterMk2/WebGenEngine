<?php
// Invitations to the editor on its own (docs/design/invites.md): an admin names someone, their role
// and e-mail address; WebGenEngine sends them a link that works once, for a while, and they choose
// their own password with it. No one but them knows it, and it never travels in a chat or an e-mail.
//
// Someone invited is not among the users (Accounts' table) until they accept: they cannot sign in,
// and nothing that reads the users (the last admin's guard, the notices' recipients) sees them. The
// link's token is in the address after "#", which browsers never send: opening the link (as a mail
// scanner does) uses nothing; only the page's own POST, with the password, does. Only the token's
// SHA-256 is kept.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Invitations
{
    /** A link's token, as the page sends it: 32 random bytes in base64url. */
    public const TOKEN = '/^[A-Za-z0-9_-]{43}$/D';
    /** How long a link works after it was sent: seven days (the owner's decision, invites.md §2). */
    public const TTL_MS = 7 * 86_400_000;
    /** An accepted invitation is listed this long, then its row goes. */
    private const SHOWN_ACCEPTED_MS = 30 * 86_400_000;
    /** Guesses of a token are counted as failed sign-ins are, under a key no name can be (§3.4). */
    private const ATTEMPT_KEY = '#invite';

    /** Why a change is refused, in the editor's words, each ending with "。" (wording.md §3.6). */
    private const MESSAGES = [
        'invite-invalid' => 'この招待のリンクは使えません。すでに受け入れたか、取り消されたか、新しいリンクが送られています。招待メールが新しく届いていないか確認し、分からないときは管理者に連絡してください。',
        'invite-expired' => 'この招待のリンクは有効期限が切れています。管理者に、招待メールの再送信を依頼してください。',
        'exists' => 'そのユーザー名はすでに使われています。',
        'invited' => 'そのユーザー名には、すでに招待を送っています。招待の一覧から再送信するか、取り消してください。',
        'no-invite' => 'その招待はありません（受け入れ済みか、取り消されています）。',
        'notice-invalid' => '「%s」には招待を送れません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形で入力してください。',
        'invite-limit' => '招待メールの送信は、1 時間に %d 通までです。しばらくしてから、もう一度送信してください。',
        'invalid-name' => 'ユーザー名は、英小文字・数字・ハイフン・アンダースコアで 32 文字までにしてください（先頭は英小文字か数字）。',
        'invalid-role' => '役割は、管理者・編集者・書き手から選んでください。',
        'throttled' => '確認の失敗が続いたため、しばらく受け付けません。15 分ほど待ってから、もう一度試してください。',
        'password-short' => 'パスワードは 12 文字以上にしてください。',
        'password-long' => 'パスワードが長すぎます。72 バイト（半角で 72 文字、全角ならおよそ 24 文字）までにしてください。',
        'password-chars' => 'パスワードに使えない文字（改行など）が入っています。',
        'bad-request' => '要求の形が正しくありません。',
    ];
    private const STATUS = ['invite-invalid' => 404, 'invite-expired' => 410, 'exists' => 409, 'invited' => 409, 'no-invite' => 404, 'notice-invalid' => 422, 'invite-limit' => 429, 'throttled' => 429, 'bad-request' => 400];

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param string $editorUrl where the editor is (its origin and folder, as Notices has it): the links are made from it, never from a request's Host
     * @param Notices|null $notices what sends the invitations; null: none can be sent (every link is shown to the admin instead)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Accounts $accounts,
        private readonly ?Notices $notices,
        private readonly string $editorUrl,
        private readonly bool $secondFactorRequired,
        ?\Closure $now = null,
        private readonly int $ttlMs = self::TTL_MS,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the admins' ways

    /**
     * GET /api/invites: those waiting (expired ones too) and those accepted in the last 30 days,
     * newest first; how long a link works; whether mail can be sent now.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function list(): array
    {
        $rows = [];
        if ($this->hasTable()) {
            $this->clearOld();
            $rows = $this->db->query('SELECT * FROM invitations ORDER BY created_at DESC, name')->fetchAll(PDO::FETCH_ASSOC);
        }
        $mail = $this->notices?->mailState() ?? ['ready' => false, 'reason' => 'no-from'];
        return [200, ['ok' => true, 'invites' => array_map($this->shown(...), $rows), 'hours' => intdiv($this->ttlMs, 3_600_000), 'mail' => $mail]];
    }

    /**
     * POST /api/invites: someone invited, and the link sent to them at once (the answer says whether
     * it went; where it did not, the link itself, once: invites.md §3.5). The caller asked the admin
     * to confirm who they are first.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>} [status, body, what the audit's line adds]
     */
    public function invite(string $by, mixed $name, mixed $role, mixed $address): array
    {
        if (!is_string($name) || !is_string($role) || !is_string($address) || strlen($address) > 1000) {
            return $this->no('bad-request');
        }
        $name = strtolower(trim($name));
        $address = trim($address);
        // What the audit's line adds: the name and the role, only once each is as they are (never words someone typed: the review of #262, info 1).
        $more = Accounts::validName($name) ? ['invite' => $name] + (isset(Accounts::ROLES[$role]) ? ['role' => $role] : []) : [];
        if (!Accounts::validName($name)) {
            return $this->no('invalid-name', $more);
        }
        if (!isset(Accounts::ROLES[$role])) {
            return $this->no('invalid-role', $more);
        }
        if (!Mail::validAddress($address)) {
            return $this->noAddress($address, $more);
        }
        $limit = $this->notices?->inviteLimit();
        if ($limit !== null) {
            return $this->limited($limit, $more);
        }
        $token = self::newToken();
        $now = ($this->now)();
        $this->makeTable();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->clearOld();
            $why = $this->one('SELECT 1 FROM users WHERE name = ?', [$name]) !== false ? 'exists'
                : ($this->one('SELECT 1 FROM invitations WHERE name = ?', [$name]) !== false ? 'invited' : null);
            if ($why !== null) {
                $this->db->exec('ROLLBACK');
                return $this->no($why, $more);
            }
            $this->db->prepare("INSERT INTO invitations (name, role, address, token_hash, expires_at, invited_by, created_at, sent_at, sends, state, mail, accepted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'pending', NULL, NULL)")
                ->execute([$name, $role, $address, hash('sha256', $token), $now + $this->ttlMs, $by, $now, $now]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return $this->send($name, $token, $more);
    }

    /**
     * POST /api/invites/{name}/resend: a new link (the old one stops working) and seven days from now,
     * sent again; an expired invitation too. The admin who sends it is the one told of its acceptance.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    public function resend(string $by, string $name): array
    {
        $more = ['invite' => $name];
        if (!$this->hasTable()) {
            return $this->no('no-invite', $more);
        }
        $limit = $this->notices?->inviteLimit();
        if ($limit !== null) {
            return $this->limited($limit, $more);
        }
        $token = self::newToken();
        $now = ($this->now)();
        $q = $this->db->prepare("UPDATE invitations SET token_hash = ?, expires_at = ?, invited_by = ?, sent_at = ?, sends = sends + 1, mail = NULL WHERE name = ? AND state = 'pending'");
        $q->execute([hash('sha256', $token), $now + $this->ttlMs, $by, $now, $name]);
        if ($q->rowCount() !== 1) {
            return $this->no('no-invite', $more);
        }
        return $this->send($name, $token, $more);
    }

    /**
     * POST /api/invites/{name}/revoke: an invitation not accepted (waiting or expired) taken away;
     * its link stops working at once.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    public function revoke(string $name): array
    {
        $more = ['invite' => $name];
        if (!$this->hasTable()) {
            return $this->no('no-invite', $more);
        }
        $q = $this->db->prepare("DELETE FROM invitations WHERE name = ? AND state = 'pending'");
        $q->execute([$name]);
        return $q->rowCount() === 1 ? [200, ['ok' => true], $more] : $this->no('no-invite', $more);
    }

    /**
     * The invitations waiting that $inviter sent, taken away: when their account is cleaned up (disabled,
     * no admin any more, given a password by another admin), what they left must not make someone later
     * (the review of #262, middle 2; as their passkeys and browsers go, passkey.md §2.8). Answers how many.
     */
    public function dropBy(string $inviter): int
    {
        if (!$this->hasTable()) {
            return 0;
        }
        $q = $this->db->prepare("DELETE FROM invitations WHERE invited_by = ? AND state = 'pending'");
        $q->execute([$inviter]);
        return $q->rowCount();
    }

    /** Whether someone of this name is invited and has not accepted (the users' own way of adding refuses the name). */
    public function waiting(string $name): bool
    {
        return $this->hasTable() && $this->one("SELECT 1 FROM invitations WHERE name = ? AND state = 'pending'", [$name]) !== false;
    }

    // ------------------------------------------------------------ the invited person's ways

    /**
     * POST /api/invites/check: what the link is for (name, role, until when, whether the second step
     * is required). Uses nothing. A token that is no one's is counted as a failed sign-in is.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function check(mixed $token): array
    {
        $found = $this->find($token);
        if (!isset($found['row'])) {
            return [$found[0], $found[1]];
        }
        $row = $found['row'];
        return [200, ['ok' => true, 'name' => (string) $row['name'], 'role' => (string) $row['role'], 'until' => (int) $row['expires_at'], 'secondFactor' => $this->secondFactorRequired ? 'required' : 'optional']];
    }

    /**
     * POST /api/invites/accept: the user made with the password they chose, and a session opened for
     * them with the password only (the second step not passed: where it is required, they set it up
     * before anything else, standalone.md §10.3). The invitation is taken under the same write lock
     * as the user is made: two at once, one goes through.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>|null} [status, body, the accepted invitation (name, role, address, invitedBy, token) or null]
     */
    public function accept(mixed $token, mixed $password, string $agent): array
    {
        if (!is_string($password) || strlen($password) > 4096) {
            [$status, $body] = $this->no('bad-request');
            return [$status, $body, null];
        }
        $found = $this->find($token);
        if (!isset($found['row'])) {
            return [$found[0], $found[1], null];
        }
        $row = $found['row'];
        $name = (string) $row['name'];
        $hash = hash('sha256', (string) $token);
        // Taken only while its sender is an enabled admin still (the review of #262, middle 2).
        $made = $this->accounts->addInvited($name, (string) $row['role'], $password, function () use ($name, $hash): bool {
            $q = $this->db->prepare("UPDATE invitations SET state = 'accepted', token_hash = NULL, accepted_at = ? WHERE name = ? AND token_hash = ? AND state = 'pending' AND expires_at > ? AND EXISTS (SELECT 1 FROM users WHERE users.name = invitations.invited_by AND users.role = 'admin' AND users.disabled = 0)");
            $now = ($this->now)();
            $q->execute([$now, $name, $hash, $now]);
            return $q->rowCount() === 1;
        }, $agent);
        if (!$made['ok']) {
            [$status, $body] = $this->no($made['reason']);
            return [$status, $body, null];
        }
        // "mail": whether the invitation's mail went (only then does the link prove the address: the review of #262, middle 1).
        return [200, ['ok' => true, 'account' => $made['account']], ['name' => $name, 'role' => (string) $row['role'], 'address' => (string) $row['address'], 'invitedBy' => (string) $row['invited_by'], 'mail' => $row['mail'] === null ? null : (string) $row['mail'], 'token' => $made['token']]];
    }

    // ------------------------------------------------------------ helpers

    /**
     * The waiting invitation a token is for, counted as a sign-in is (§3.4): ['row' => …], or
     * [status, body] why not. Only a right token is taken back from the count.
     *
     * @return array{row: array<string, mixed>}|array{0: int, 1: array<string, mixed>}
     */
    private function find(mixed $token): array
    {
        $attempt = $this->accounts->attempt(self::ATTEMPT_KEY, byName: false);
        if ($attempt === null) {
            return $this->no('throttled');
        }
        if (!is_string($token) || preg_match(self::TOKEN, $token) !== 1 || !$this->hasTable()) {
            return $this->no('invite-invalid');
        }
        // Its sender an enabled admin still (the review of #262, middle 2): else it is no one's.
        $q = $this->db->prepare("SELECT i.* FROM invitations i JOIN users u ON u.name = i.invited_by WHERE i.token_hash = ? AND i.state = 'pending' AND u.role = 'admin' AND u.disabled = 0");
        $q->execute([hash('sha256', $token)]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !hash_equals((string) $row['token_hash'], hash('sha256', $token))) {
            return $this->no('invite-invalid');
        }
        if ((int) $row['expires_at'] <= ($this->now)()) {
            return $this->no('invite-expired');
        }
        $this->accounts->forgetAttempt($attempt);
        return ['row' => $row];
    }

    /**
     * The invitation's mail, sent now (the answer says whether it went), its result kept on its row.
     * Where it did not go, the link is in the answer, once (the owner's decision, invites.md §2).
     *
     * @param array<string, mixed> $more
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function send(string $name, string $token, array $more): array
    {
        $row = $this->row($name);
        // Taken back by another admin in between (the review of #262, info 4).
        if ($row === null) {
            return $this->no('no-invite', $more);
        }
        $link = rtrim($this->editorUrl, '/') . '/editor/invite.html#t=' . $token;
        $result = $this->notices === null
            ? ['sent' => false, 'reason' => 'not-ready']
            : $this->notices->invite($name, (string) $row['address'], $link, (string) $row['role'], (int) $row['expires_at'], (string) $row['invited_by'], $this->secondFactorRequired);
        $this->db->prepare('UPDATE invitations SET mail = ? WHERE name = ? AND token_hash = ?')->execute([$result['sent'] ? 'sent' : $result['reason'], $name, hash('sha256', $token)]);
        $shown = $this->shown($this->row($name) ?? $row);
        return [200, ['ok' => true, 'invite' => $shown, 'sent' => $result['sent']] + ($result['sent'] ? [] : ['reason' => $result['reason'], 'link' => $link]), $more + ['sent' => $result['sent']]];
    }

    /** A row as the admins' list shows it: never the token's hash. */
    private function shown(array $row): array
    {
        $accepted = $row['state'] === 'accepted';
        return [
            'name' => (string) $row['name'],
            'role' => (string) $row['role'],
            'address' => (string) $row['address'],
            'invitedBy' => (string) $row['invited_by'],
            'createdAt' => (int) $row['created_at'],
            'sentAt' => (int) $row['sent_at'],
            'sends' => (int) $row['sends'],
            'until' => (int) $row['expires_at'],
            'state' => $accepted ? 'accepted' : ((int) $row['expires_at'] <= ($this->now)() ? 'expired' : 'pending'),
            'mail' => $row['mail'] === null ? null : (string) $row['mail'],
            'acceptedAt' => $accepted ? (int) $row['accepted_at'] : null,
        ];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function no(string $reason, array $more = []): array
    {
        return [self::STATUS[$reason] ?? 422, ['ok' => false, 'reason' => $reason] + (isset(self::MESSAGES[$reason]) ? ['message' => self::MESSAGES[$reason]] : []), $more];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function noAddress(string $address, array $more): array
    {
        $shown = mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', mb_scrub($address, 'UTF-8')), 0, 80, 'UTF-8');
        return [422, ['ok' => false, 'reason' => 'notice-invalid', 'address' => $shown, 'message' => sprintf(self::MESSAGES['notice-invalid'], $shown)], $more];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function limited(int $limit, array $more): array
    {
        return [429, ['ok' => false, 'reason' => 'invite-limit', 'message' => sprintf(self::MESSAGES['invite-limit'], $limit)], $more];
    }

    private static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    // Accepted invitations past their time in the list go.
    private function clearOld(): void
    {
        $this->db->prepare("DELETE FROM invitations WHERE state = 'accepted' AND accepted_at <= ?")->execute([($this->now)() - self::SHOWN_ACCEPTED_MS]);
    }

    private function makeTable(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS invitations (
            name TEXT PRIMARY KEY,
            role TEXT NOT NULL,
            address TEXT NOT NULL,
            token_hash TEXT,
            expires_at INTEGER NOT NULL,
            invited_by TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            sent_at INTEGER NOT NULL,
            sends INTEGER NOT NULL,
            state TEXT NOT NULL,
            mail TEXT,
            accepted_at INTEGER
        )');
    }

    private function hasTable(): bool
    {
        return $this->one("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'invitations'") !== false;
    }

    private function row(string $name): ?array
    {
        $q = $this->db->prepare('SELECT * FROM invitations WHERE name = ?');
        $q->execute([$name]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function one(string $sql, array $args = []): mixed
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchColumn();
    }
}
