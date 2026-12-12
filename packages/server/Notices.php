<?php
// E-mail to the people who sign in here (docs/design/mail.md §12–§15): the address each may give,
// confirmed by a code sent to it; a notice when they sign in from a browser not seen before;
// notices of requests to publish and their answers; and, to the admins, the security status's turns
// (security-status.md §13). Nothing for whoever gave no address: no table,
// no cookie, no answer changed.
//
// A notice is sent after what it tells of is committed (a sign-in, a request, a publishing), and
// never takes that back: one that cannot be sent is recorded, not sent again. With the entry's
// Outbox it is sent once the answer is out (mail.md §22): only the code to confirm an address is
// sent at once, since whether it went is the answer. One person, one message (no one sees
// another's address). What a notice says is fixed text, the site's name, a page's title made one
// line, names and times: never a page's contents, a note or a reason, a password, a code, a session.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Notices
{
    /** How long a browser's mark is kept (the most a browser keeps a cookie): 400 days. */
    public const DEVICE_SECONDS = 400 * 86_400;
    /**
     * Notices in an hour at most: confirmation codes, "the address changed", sign-ins (each a
     * person's), review notices (each a recipient's), the security status's (each an admin's; a
     * class of their own, so that the others used up never hold back a tampering's: security-status.md
     * §13), and all together; people a request is told to; a code's time and tries; browsers
     * remembered for a person (mail.md §18).
     */
    private const LIMITS = ['confirm' => 5, 'changed' => 5, 'login' => 5, 'review' => 10, 'security' => 10, 'invite' => 20, 'all' => 100, 'people' => 10, 'windowMs' => 3_600_000, 'codeMs' => 1_800_000, 'tries' => 5, 'devices' => 10];
    /**
     * The classes counted for the whole site, not a person: invitations (invites.md §3.4), each sent to
     * someone not yet a user, an admin's to whoever they name. Counted apart from the others' hour.
     */
    private const SITE_WIDE = ['invite'];
    /**
     * The kinds counted against the site's hour ("all"): those someone may set off toward others
     * (codes to any address, review notices). Sign-in notices and the notices of one's own account
     * (the address changed, the sign-in notices turned off, …) are each person's own, and are never
     * held back by others' use of the hour (the safety review, 2026-12-10).
     */
    private const SHARED = ['confirm', 'review'];
    /** What the security status tells admins of (security-status.md §13), in this order, by the security screen's names of its items. */
    private const SECURITY_TOPICS = ['cron' => '定期実行（cron）', 'files' => '本体ファイル', 'updates' => 'WebGenEngine の更新'];
    /**
     * A security notice no admin was handed is tried again at most this often (security-status.md §13):
     * longer than the longest a request may send (STUCK_MS), so another request never sends it twice
     * meanwhile; short enough that a mail server down for a while delays a tampering's notice by a
     * quarter of an hour; at most four tries an hour a topic (the hour's limit counts the failures).
     */
    private const SECURITY_RETRY_MS = 900_000;
    /** Rows of mail_notices kept beyond the hour (the hour's rows are always kept: they are counted). */
    private const KEEP = 1000;
    /** A browser's mark: 32 random bytes in base64url. Its cookie holds several, joined by "." (a shared browser). */
    private const TOKEN = '/^[A-Za-z0-9_-]{43}$/D';
    /** Marks one browser's cookie holds at most: one each for the people who sign in from it. */
    private const MARKS = 5;
    /**
     * Marks looked at in what a browser brings, at most: more than fit in a request's headers (about
     * 8 KB, 44 bytes a mark), so marks planted in front never hide the person's own (the review of
     * #104, 2026-12-10), and the look-up stays one query.
     */
    private const MARKS_SEEN = 200;
    /**
     * A notice still "sending" this long was cut off before it was settled (PHP stopped while it was
     * handed over): shown to admins as not sent, "stopped". Longer than the longest a request may
     * send (BUDGET_S, and one message at SMTP's longest: 3 × 60 + 2 seconds).
     */
    private const STUCK_MS = 300_000;
    /**
     * Seconds of sending one request may spend: past it, or once a notice found the server not
     * answering (smtp-timeout, smtp-connect), the rest of the request is recorded as "not-tried"
     * rather than each waiting in turn (the safety review, 2026-12-10). Sent after the answer, the
     * same (mail.md §22.2).
     */
    public const BUDGET_S = 15.0;
    /** Kinds of a notice about one's own account (toOwner): letters, digits and hyphens. */
    private const KIND = '/^[a-z][a-z0-9-]{0,31}$/D';
    private const PAGE = '[a-z0-9][a-z0-9-]{0,63}';

    /**
     * Why a change is refused, in the editor's words, each ending as the mail part's own sentences do
     * ("。"). "確認コード" alone is the second step's code (wording.md §3.5): the one sent to an address
     * is "メールに届いた確認コード", or "メールアドレスの確認コード".
     */
    private const MESSAGES = [
        'notice-invalid' => '「%s」は通知先にできません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形で入力してください。',
        'reauth' => 'この操作の前に、あなたのパスワード（2 段階認証を設定していれば、確認コードも）をもう一度確認します。',
        'confirm-limit' => 'メールアドレスの確認コードの送信は、1 時間に %d 回までです。しばらくしてから、もう一度送信してください。',
        'mail-not-ready' => 'このサーバーでは、現在メールを送信できません。管理者に連絡してください。',
        'mail-failed' => 'メールアドレスの確認コードを送信できませんでした。しばらくしてからもう一度試し、続くときは管理者に連絡してください。',
        'no-pending' => '確認待ちのメールアドレスがありません（期限が切れたか、入力の間違いが続いたため取り消しました）。もう一度、メールアドレスの確認コードを送信してください。',
        'code-failed' => 'メールに届いた確認コードと違います。あと %d 回入力できます。',
        'code-spent' => 'メールに届いた確認コードの入力の間違いが続いたため、確認を取り消しました。もう一度、メールアドレスの確認コードを送信してください。',
        'no-address' => '先にメールアドレスを登録し、メールに届いた確認コードで確認してください。',
    ];

    /** @var array<string, int> */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;
    /** Seconds spent sending in this request, and whether the server stopped answering (BUDGET_S). */
    private float $spent = 0.0;
    /** Why the last message handed over in send() did not go (Mail's reason), or null when it went. */
    private ?string $lastError = null;
    private bool $stalled = false;
    /** The known browsers' table made, with its session column, in this request. */
    private bool $devicesReady = false;

    /**
     * @param string $siteName in the subjects, so that people who look after several sites tell them apart
     * @param string $editorUrl where the editor is: its origin and folder, such as https://cms.example.com or https://example.com/cms
     * @param string $timeZone the site's (Schedules), for the times a notice says
     * @param Outbox|null $outbox where the notices wait for the answer to be out (the entry's); null:
     *     sent at once (the command line, and whatever has no one to send them after)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Mail $mail,
        private readonly string $siteName,
        private readonly string $editorUrl,
        private readonly string $timeZone = 'Asia/Tokyo',
        ?\Closure $now = null,
        array $limits = [],
        private readonly ?Outbox $outbox = null,
    ) {
        $this->limits = $limits + self::LIMITS;
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the editor's ways (Standalone::ROUTES)

    /**
     * GET /api/notices (one's own), POST /api/notices/address, /confirm, /choices, and
     * GET /api/notices/mail (admins: how this server sends, and each person's). $confirmed: the
     * session confirmed who it is within the last minutes (Accounts::identityConfirmed). $device is
     * the browser's mark, if it brought one. Answers [status, body, a mark for the browser to keep
     * or null].
     *
     * @param array{name: string} $account
     * @return array{0: int, 1: array<string, mixed>, 2: string|null}
     */
    public function manage(string $method, string $target, ?array $input, array $account, bool $confirmed, ?string $device, string $agent): array
    {
        $name = $account['name'];
        return match (true) {
            $method === 'GET' && $target === '/api/notices' => [200, ['ok' => true] + $this->own($name), null],
            $method === 'GET' && $target === '/api/notices/mail' => [200, ['ok' => true] + $this->overview(), null],
            $method === 'POST' && $target === '/api/notices/address' => $this->address($name, $input ?? [], $confirmed),
            $method === 'POST' && $target === '/api/notices/confirm' => $this->confirm($name, $input ?? [], $device, $agent),
            $method === 'POST' && $target === '/api/notices/choices' => $this->choices($name, $input ?? [], $confirmed, $device, $agent),
            default => [405, ['ok' => false, 'reason' => 'method'], null],
        };
    }

    /**
     * One's own: the address confirmed, the one waiting for its code (and until when), which notices,
     * and whether this server can send (without where it sends: that is for admins).
     *
     * @return array{address: string|null, pending: array{address: string, until: int}|null, login: bool, review: bool, mail: array}
     */
    private function own(string $name): array
    {
        $row = $this->row($name);
        $pending = $row !== null && $this->pendingLive($row) ? ['address' => (string) $row['pending'], 'until' => (int) $row['pending_at'] + $this->limits['codeMs']] : null;
        $mail = $this->mail->state();
        unset($mail['smtp']);
        return [
            'address' => $row['address'] ?? null,
            'pending' => $pending,
            'login' => $row === null || (int) $row['login'] === 1,
            'review' => $row === null || (int) $row['review'] === 1,
            'mail' => $mail,
        ];
    }

    // A new address waits for its code; the one confirmed stays until then. "" takes both away.
    private function address(string $name, array $input, bool $confirmed): array
    {
        $address = $input['address'] ?? null;
        if (!is_string($address) || strlen($address) > 1000 || array_diff(array_keys($input), ['address']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request'], null];
        }
        $address = trim($address);
        if ($address !== '' && !Mail::validAddress($address)) {
            $shown = mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', mb_scrub($address, 'UTF-8')), 0, 80, 'UTF-8');
            return [422, ['ok' => false, 'reason' => 'notice-invalid', 'address' => $shown, 'message' => sprintf(self::MESSAGES['notice-invalid'], $shown)], null];
        }
        $row = $this->row($name);
        $kept = $row['address'] ?? null;
        // Only the address waiting goes (cancelled): where notices go does not change, so nothing is asked.
        if (($kept === null && $address === '') || ($kept !== null && strtolower((string) $kept) === strtolower($address))) {
            if ($row !== null && $row['pending'] !== null) {
                $this->clearPending($name);
            }
            return [200, ['ok' => true] + $this->own($name), null];
        }
        // Who may send their own sign-in notices elsewhere is whoever confirms who they are (standalone.md §10.6).
        if (!$confirmed) {
            return [403, ['ok' => false, 'reason' => 'reauth', 'message' => self::MESSAGES['reauth']], null];
        }
        if ($address === '') {
            return $this->remove($name, $row);
        }
        $state = $this->mail->state();
        if (!$state['ready']) {
            return [409, ['ok' => false, 'reason' => 'mail-not-ready', 'why' => $state['reason'], 'message' => self::MESSAGES['mail-not-ready']], null];
        }
        if ($this->sentRecently($name, ['confirm']) >= $this->limits['confirm']) {
            return [429, ['ok' => false, 'reason' => 'confirm-limit', 'message' => sprintf(self::MESSAGES['confirm-limit'], $this->limits['confirm'])], null];
        }
        $code = sprintf('%06d', random_int(0, 999_999));
        $at = ($this->now)();
        $this->makeAddresses();
        $this->db->prepare('INSERT INTO user_mail (user, pending, code_hash, pending_at, tries, changed_at) VALUES (?, ?, ?, ?, 0, ?)
            ON CONFLICT(user) DO UPDATE SET pending = excluded.pending, code_hash = excluded.code_hash, pending_at = excluded.pending_at, tries = 0')
            ->execute([$name, $address, hash('sha256', $code), $at, $at]);
        $sent = $this->trySend('confirm', $name, $address, null, $this->subject('メールアドレスの確認'), $this->confirmBody($name, $code));
        if ($sent !== 'sent') {
            // The code did not go: nothing waits for it.
            $this->db->prepare('UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ? AND pending_at = ?')->execute([$name, $at]);
            return $sent === 'limit'
                ? [429, ['ok' => false, 'reason' => 'confirm-limit', 'message' => sprintf(self::MESSAGES['confirm-limit'], $this->limits['confirm'])], null]
                : [409, ['ok' => false, 'reason' => 'mail-failed', 'message' => self::MESSAGES['mail-failed']], null];
        }
        return [200, ['ok' => true, 'sent' => $address] + $this->own($name), null];
    }

    // No address any more: the one confirmed (told so) and the one waiting go, and the browsers known.
    private function remove(string $name, ?array $row): array
    {
        if ($row === null || ($row['address'] === null && $row['pending'] === null)) {
            return [200, ['ok' => true] + $this->own($name), null];
        }
        $this->db->prepare('UPDATE user_mail SET address = NULL, confirmed_at = NULL, pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0, changed_at = ? WHERE user = ?')->execute([($this->now)(), $name]);
        if ($this->hasTable('login_devices')) {
            $this->db->prepare('DELETE FROM login_devices WHERE user = ?')->execute([$name]);
        }
        if ($row['address'] !== null) {
            $address = (string) $row['address'];
            $subject = $this->subject('通知先のメールアドレスが削除されました');
            $body = $this->changedBody($name, false);
            $this->afterAnswer(fn (): string => $this->trySend('changed', $name, $address, null, $subject, $body));
        }
        return [200, ['ok' => true] + $this->own($name), null];
    }

    // The code from the mail: the address waiting becomes the one notices go to, and this browser one known.
    private function confirm(string $name, array $input, ?string $device, string $agent): array
    {
        $code = $input['code'] ?? null;
        if (!is_string($code) || strlen($code) > 64 || array_diff(array_keys($input), ['code']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request'], null];
        }
        // As people type it: full-width digits, spaces and hyphens aside.
        $plain = (string) preg_replace('/[\s-]+/u', '', mb_convert_kana(mb_scrub($code, 'UTF-8'), 'n', 'UTF-8'));
        if (!$this->hasTable('user_mail')) {
            return [409, ['ok' => false, 'reason' => 'no-pending', 'message' => self::MESSAGES['no-pending']], null];
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->row($name);
            if ($row === null || !$this->pendingLive($row)) {
                $this->db->prepare('UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ?')->execute([$name]);
                $this->db->exec('COMMIT');
                return [409, ['ok' => false, 'reason' => 'no-pending', 'message' => self::MESSAGES['no-pending']], null];
            }
            if (!hash_equals((string) $row['code_hash'], hash('sha256', $plain))) {
                $left = $this->limits['tries'] - (int) $row['tries'] - 1;
                $this->db->prepare($left > 0
                    ? 'UPDATE user_mail SET tries = tries + 1 WHERE user = ?'
                    : 'UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ?')->execute([$name]);
                $this->db->exec('COMMIT');
                return [422, ['ok' => false, 'reason' => 'code-failed', 'left' => max(0, $left), 'message' => $left > 0 ? sprintf(self::MESSAGES['code-failed'], $left) : self::MESSAGES['code-spent']], null];
            }
            $this->db->prepare('UPDATE user_mail SET address = pending, confirmed_at = ?, pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0, changed_at = ? WHERE user = ?')
                ->execute([($this->now)(), ($this->now)(), $name]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        // Else the next sign-in from here would be "new" (mail.md §12.1).
        $token = (int) $row['login'] === 1 ? $this->register($name, $device, $agent) : null;
        if ($row['address'] !== null && strtolower((string) $row['address']) !== strtolower((string) $row['pending'])) {
            $address = (string) $row['address'];
            $subject = $this->subject('通知先のメールアドレスが変更されました');
            $body = $this->changedBody($name, true);
            $this->afterAnswer(fn (): string => $this->trySend('changed', $name, $address, null, $subject, $body));
        }
        return [200, ['ok' => true] + $this->own($name), $token];
    }

    // Which notices: turning the sign-in notices off is hiding them, so it asks who one is (§12.1).
    private function choices(string $name, array $input, bool $confirmed, ?string $device, string $agent): array
    {
        $login = $input['login'] ?? null;
        $review = $input['review'] ?? null;
        if (!is_bool($login) || !is_bool($review) || array_diff(array_keys($input), ['login', 'review']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request'], null];
        }
        $row = $this->row($name);
        if ($row === null || $row['address'] === null) {
            return [409, ['ok' => false, 'reason' => 'no-address', 'message' => self::MESSAGES['no-address']], null];
        }
        $was = (int) $row['login'] === 1;
        if ($was && !$login && !$confirmed) {
            return [403, ['ok' => false, 'reason' => 'reauth', 'message' => self::MESSAGES['reauth']], null];
        }
        $this->db->prepare('UPDATE user_mail SET login = ?, review = ?, changed_at = ? WHERE user = ?')->execute([$login ? 1 : 0, $review ? 1 : 0, ($this->now)(), $name]);
        // Turned on: this browser is one known from now (as when confirming).
        $token = !$was && $login ? $this->register($name, $device, $agent) : null;
        // Turned off: told, since whoever holds the session may have done it to hide what follows.
        if ($was && !$login) {
            $this->toOwner($name, 'login-off', 'ログインの通知が止められました', ['新しい端末からログインしたときのメール通知が、止められました。今後は、新しい端末からログインしても、このアドレスには届きません。']);
        }
        return [200, ['ok' => true] + $this->own($name), $token];
    }

    /**
     * A notice to the person themselves that something of their account changed (the sign-in notices
     * turned off; for a passkey added, say, kind "passkey-added"): to the address they confirmed, with
     * what to do if it was not them and the way to the account page. $subject and $lines are fixed
     * words of the caller's (nothing someone typed). Counted as "changed" is (5 an hour a person, never
     * held back by the site's hour). Call it once the change is committed: it never throws. It is
     * sent once the answer is out (mail.md §22): answers "queued", or "none" (no address confirmed,
     * or no such person). Without an Outbox, sent at once: "sent", "failed", "limit" or "not-tried".
     *
     * @param list<string> $lines
     */
    public function toOwner(string $name, string $kind, string $subject, array $lines): string
    {
        try {
            if (preg_match(self::KIND, $kind) !== 1 || !$this->hasTable('user_mail')) {
                return 'none';
            }
            $row = $this->row($name);
            $disabled = $this->one('SELECT disabled FROM users WHERE name = ?', [$name]);
            if ($row === null || $row['address'] === null || $disabled === false || (int) $disabled === 1) {
                return 'none';
            }
            $address = (string) $row['address'];
            $subject = $this->subject($subject);
            $body = $this->body([
                "{$this->siteName}の編集画面で、ユーザー名 {$name} のアカウントについてのお知らせです。",
                '',
                ...$lines,
                '日時：' . $this->time(($this->now)()),
                '',
                '心当たりがなければ、アカウントが第三者に使われているおそれがあります。すぐに編集画面の「アカウント」でパスワードを変更し、「ログイン中の端末」で心当たりのない端末をログアウトしてください。ログインできないときは、管理者に連絡してください。',
                $this->editorUrl . '/editor/account.html',
            ], true);
            return $this->afterAnswer(fn (): string => $this->trySend($kind, $name, $address, null, $subject, $body));
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
            return 'failed';
        }
    }

    // ------------------------------------------------------------ invitations (invites.md)

    /** How this server sends now (Mail::state()), for the admins' list of invitations. */
    public function mailState(): array
    {
        return $this->mail->state();
    }

    /** The hour's limit on invitations when it is reached (invites.md §3.4), else null. */
    public function inviteLimit(): ?int
    {
        if (!$this->hasTable('mail_notices')) {
            return null;
        }
        $sent = (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE kind = 'invite' AND at > ? AND " . self::COUNTED, [($this->now)() - $this->limits['windowMs']]);
        return $sent >= $this->limits['invite'] ? $this->limits['invite'] : null;
    }

    /**
     * An invitation to $address, sent now (whether it went is the admin's answer): the name and role it
     * is for, who sent it, until when its link works, and the link. Never throws. Answers whether it
     * went, and why not (Mail's reason, "limit", "not-tried").
     *
     * @return array{sent: bool, reason?: string}
     */
    public function invite(string $name, string $address, string $link, string $role, int $until, string $by, bool $secondRequired): array
    {
        $roles = ['admin' => '管理者', 'editor' => '編集者', 'writer' => '書き手'];
        $body = $this->body([
            "{$this->siteName}の編集画面に、管理者（" . self::name($by) . '）から招待されました。',
            '',
            'ユーザー名：' . $name,
            '役割：' . ($roles[$role] ?? $role),
            '',
            '次のリンクを開き、パスワードを設定してください。リンクは ' . $this->time($until) . ' まで、1 回だけ使えます。',
            $link,
            ...($secondRequired ? ['', 'このサイトでは、2 段階認証が必須です。パスワードを設定したあと、スマートフォンの認証アプリで設定します。'] : []),
            '',
            '心当たりがなければ、このメールは無視してください。パスワードを設定しない限り、アカウントは作られません。',
        ], false);
        $this->lastError = 'error';
        $sent = $this->trySend('invite', $name, $address, null, $this->subject('編集画面への招待'), $body);
        return $sent === 'sent' ? ['sent' => true] : ['sent' => false, 'reason' => in_array($sent, ['limit', 'not-tried'], true) ? $sent : ($this->lastError ?? 'error')];
    }

    /**
     * The admin who sent an invitation told it was accepted (the owner's decision, invites.md §2): to
     * the address they confirmed, if they are an enabled user still; after the answer. Counted as one's
     * own account's notices are. Never throws: "queued", "none", or what sending answered.
     */
    public function inviteAccepted(string $inviter, string $name, string $role): string
    {
        try {
            if (!$this->hasTable('user_mail')) {
                return 'none';
            }
            $row = $this->row($inviter);
            $disabled = $this->one('SELECT disabled FROM users WHERE name = ?', [$inviter]);
            if ($row === null || $row['address'] === null || $disabled === false || (int) $disabled === 1) {
                return 'none';
            }
            $roles = ['admin' => '管理者', 'editor' => '編集者', 'writer' => '書き手'];
            $address = (string) $row['address'];
            $subject = $this->subject('招待が受け入れられました');
            $body = $this->body([
                "{$this->siteName}の編集画面で、あなた（" . self::name($inviter) . '）が送った招待が受け入れられました。',
                '',
                'ユーザー名：' . $name,
                '役割：' . ($roles[$role] ?? $role),
                '日時：' . $this->time(($this->now)()),
                '',
                '本人が受け入れていないときは、すぐに編集画面の「アカウント」のユーザー管理で、このユーザーを無効にしてください。',
                $this->editorUrl . '/editor/account.html',
            ], true);
            return $this->afterAnswer(fn (): string => $this->trySend('invite-accepted', $inviter, $address, null, $subject, $body));
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
            return 'failed';
        }
    }

    /**
     * Someone who accepted an invitation: the address it was sent to is the one their notices go to,
     * confirmed (they had the link from it; the owner's decision, invites.md §2), both kinds of notices
     * on, and this browser one known (mail.md §13: else their next sign-in from it is "new"). Answers
     * the browser's mark to keep. Call it once the user is committed.
     */
    public function adopt(string $name, string $address, ?string $device, string $agent, ?string $session = null): ?string
    {
        $this->makeAddresses();
        $at = ($this->now)();
        $this->db->prepare('INSERT INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, ?, 1, 1, ?)
            ON CONFLICT(user) DO UPDATE SET address = excluded.address, confirmed_at = excluded.confirmed_at, pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0, changed_at = excluded.changed_at')
            ->execute([$name, $address, $at, $at]);
        return $this->register($name, $device, $agent, $session);
    }

    // ------------------------------------------------------------ the security status (security-status.md §13)

    /**
     * The security status's notices to the admins (security-status.md §13): for each topic of $alarms
     * (Security::alarms(): "cron", "files", "updates", each with "bad" and its facts), one notice to
     * every enabled admin with an address confirmed when it turned bad (or was first seen bad), and one
     * when it turned good again after they heard it was bad; nothing while it stays as it was. A topic
     * missing from $alarms is not known now, and changes nothing. Nothing where no admin has an address
     * and nothing was written before: no table made. Not to be turned off (a session taken would turn
     * it off first). What a notice says is fixed text, times, versions and a count: never a path, a
     * file's name or an error's words.
     *
     * Each topic's row says the state ("bad") and whether the admins heard it ("told"): a turn is owed
     * until one admin was handed its notice. One no one was handed (the mail failing for all, the
     * hour's limit, no one with an address) is tried again, at most once in SECURITY_RETRY_MS (the
     * review of #243, low 1 and 2); one turned back before anyone heard of it is owed no more (what
     * they last heard is so again). The row is written first, under the condition that it is still as
     * read: only the request whose statement wrote it sends (two requests looking at once send once),
     * and "told" is written by that request only, once one admin was handed it (after the answer,
     * where notices wait for it). Another request meanwhile finds the try under SECURITY_RETRY_MS old,
     * and leaves it. Sending never throws (trySend); the record of the turns read or written may (its
     * table broken, the database gone): then the topics after are not looked at, and the caller says
     * why where it keeps such things (Security::tell: cron's record, or the server's error log; never
     * cron's output).
     *
     * @param array<string, array<string, mixed>> $alarms
     * @return array<string, list<string>> what was answered for each admin told, by topic ("queued", "sent", "failed", "limit", ...)
     */
    public function securityAlarms(array $alarms): array
    {
        $people = $this->hasTable('user_mail')
            ? $this->db->query("SELECT u.name, m.address FROM users u JOIN user_mail m ON m.user = u.name WHERE u.role = 'admin' AND u.disabled = 0 AND m.address IS NOT NULL ORDER BY u.name")->fetchAll(PDO::FETCH_ASSOC)
            : [];
        if ($people === [] && !$this->hasTable('security_notices')) {
            return [];
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS security_notices (
            topic TEXT PRIMARY KEY,
            bad INTEGER NOT NULL,
            told INTEGER NOT NULL,
            tried INTEGER NOT NULL
        )');
        $now = ($this->now)();
        $someone = $people !== [];
        $done = [];
        foreach (self::SECURITY_TOPICS as $topic => $title) {
            $alarm = $alarms[$topic] ?? null;
            if (!is_array($alarm) || !is_bool($alarm['bad'] ?? null)) {
                continue;
            }
            $q = $this->db->prepare('SELECT bad, told, tried FROM security_notices WHERE topic = ?');
            $q->execute([$topic]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $was = $row === false ? null : ['bad' => (int) $row['bad'] === 1, 'told' => (int) $row['told'] === 1, 'tried' => (int) $row['tried']];
            $bad = $alarm['bad'];
            if ($was === null) {
                // Seen first: bad is owed; good, nothing to tell.
                [$told, $tell] = $bad ? [false, $someone] : [true, false];
            } elseif ($was['bad'] === $bad) {
                // As it was: heard already, or owed and tried again once the last try is old enough.
                // A try dated ahead of now (the clock set back since it was written) is no reason to
                // wait: tried again now (#243's re-review, low).
                if ($was['told'] || !$someone || ($was['tried'] <= $now && $now - $was['tried'] < self::SECURITY_RETRY_MS)) {
                    continue;
                }
                [$told, $tell] = [false, true];
            } elseif ($was['told']) {
                // Turned, after they heard the state before: this one is owed.
                [$told, $tell] = [false, $someone];
            } else {
                // Turned back before anyone heard of the turn: what they last heard is so again.
                [$told, $tell] = [true, false];
            }
            // The time of this try (0: none, so that the first who can be told is told at once).
            $tried = $tell ? $now : 0;
            if ($this->securityWritten($topic, $was, $bad, $told, $tried) && $tell) {
                $done[$topic] = $this->securityTell($people, $topic, $bad, $tried, $title, $this->securityLines($topic, $bad, $alarm));
            }
        }
        return $done;
    }

    /**
     * The topic's row, as $was had it (null: none), made $bad, $told and $tried: whether this request's
     * statement wrote it. Another request that wrote it first leaves it as it is now, and this one
     * does not send. Each change written changes a value (the state, or the time of a try again, at
     * least SECURITY_RETRY_MS later), so the rows counted are those changed, on MySQL too.
     */
    private function securityWritten(string $topic, ?array $was, bool $bad, bool $told, int $tried): bool
    {
        if ($was === null) {
            $q = $this->db->prepare('INSERT OR IGNORE INTO security_notices (topic, bad, told, tried) VALUES (?, ?, ?, ?)');
            $q->execute([$topic, (int) $bad, (int) $told, $tried]);
        } else {
            $q = $this->db->prepare('UPDATE security_notices SET bad = ?, told = ?, tried = ? WHERE topic = ? AND bad = ? AND told = ? AND tried = ?');
            $q->execute([(int) $bad, (int) $told, $tried, $topic, (int) $was['bad'], (int) $was['told'], $was['tried']]);
        }
        return $q->rowCount() === 1;
    }

    /**
     * One notice to each admin of $people (one message each: no one sees another's address), sent
     * once the answer is out (mail.md §22); then, if one of them was handed it, the turn is told,
     * while the row is still this try's (a later turn or try is not overwritten). Where the state
     * turned back meanwhile and was written as never heard of, the state now is made owed: what they
     * heard last is this notice (the second review of #243).
     *
     * @param list<array<string, mixed>> $people
     * @param list<string> $what
     * @return list<string> "queued" each, or without an Outbox what each send answered
     */
    private function securityTell(array $people, string $topic, bool $bad, int $tried, string $title, array $what): array
    {
        $subject = $this->subject(($bad ? 'セキュリティの確認が必要です：' : 'セキュリティの問題が解消しました：') . $title);
        $body = $this->body([
            "{$this->siteName}の編集画面の管理者に、セキュリティについてお知らせします。",
            '',
            ...$what,
            '日時：' . $this->time(($this->now)()),
            '',
            '編集画面の「セキュリティ」で確認してください。',
            // Cron's environment may not say where the editor is (WGE_ORIGIN): then no address.
            ...($this->editorUrl === '' ? [] : [$this->editorUrl . '/editor/security.html']),
            '',
            'このお知らせは、メールアドレスを確認した管理者全員に送っています。',
        ], false);
        $send = function () use ($people, $topic, $bad, $tried, $subject, $body): array {
            $answers = [];
            foreach ($people as $person) {
                $answers[] = $this->trySend('security', (string) $person['name'], (string) $person['address'], null, $subject, $body);
            }
            if (in_array('sent', $answers, true)) {
                $told = $this->db->prepare('UPDATE security_notices SET told = 1 WHERE topic = ? AND bad = ? AND told = 0 AND tried = ?');
                $told->execute([$topic, (int) $bad, $tried]);
                // Turned back while this was sent, and written then as never heard of: but they heard
                // this one, so the state now is owed (told at the next look).
                if ($told->rowCount() === 0) {
                    $this->db->prepare('UPDATE security_notices SET told = 0, tried = 0 WHERE topic = ? AND bad = ? AND told = 1')->execute([$topic, (int) !$bad]);
                }
            }
            return $answers;
        };
        if ($this->outbox === null) {
            return $send();
        }
        $this->outbox->add(static function () use ($send): void {
            $send();
        });
        return array_fill(0, count($people), 'queued');
    }

    /**
     * What changed, as the security screen says it (security-core.mjs), in fixed words with the facts
     * Security::alarms() gives: a time, a count, versions (each one line, at most 32 characters).
     *
     * @return list<string>
     */
    private function securityLines(string $topic, bool $bad, array $alarm): array
    {
        $state = (string) ($alarm['state'] ?? '');
        $version = static fn (string $key): string => mb_substr(self::oneLine((string) ($alarm[$key] ?? '')), 0, 32, 'UTF-8');
        $lastRun = is_int($alarm['lastRun'] ?? null) ? '（最後の実行：' . $this->time($alarm['lastRun']) . '）' : '';
        return [match (true) {
            $topic === 'cron' && $bad && $state === 'stopping' => '定期実行（cron）は動いていますが、途中で止まった実行があります（この 1 日で ' . (int) ($alarm['stopped'] ?? 0) . ' 回）。止まった回の作業（バックアップなど）は終わっていない可能性があります。サーバー管理者に、cron の出力やエラーログを確認してもらってください。',
            $topic === 'cron' && $bad => "定期実行（cron）が停止しています{$lastRun}。毎日のバックアップや本体ファイルの照合が行われていません。サーバーの cron の設定を確認してください。",
            $topic === 'cron' => "定期実行（cron）は、また動いています{$lastRun}。",
            $topic === 'files' && $bad => '本体ファイルの照合で、書き換えられたファイルや見覚えのないファイルなど、対応が必要なものが見つかりました（全部で ' . (int) ($alarm['total'] ?? 0) . ' 件）。WebGenEngine のファイルが書き換えられたおそれがあります。',
            $topic === 'files' => '本体ファイルの照合で、対応が必要なものはなくなりました。',
            $bad && $state === 'stuck' => 'WebGenEngine のバージョン ' . $version('version') . ' の動作確認に失敗しましたが、前のバージョンに戻せませんでした。サーバー管理者に確認してもらい、更新の画面で、このバージョンを使い続けるか前のバージョンに戻すかを選んでください。',
            $bad && $state === 'rolled-back' => 'WebGenEngine の新しいバージョンでエラーが発生したため、前のバージョン（' . $version('version') . '）に戻しました。',
            $bad => 'WebGenEngine の新しいバージョン ' . $version('latest') . ' に更新できませんでした（現在 ' . $version('version') . '）。',
            default => 'WebGenEngine の更新の問題は解消しました（現在のバージョン：' . $version('version') . '）。',
        }];
    }

    /**
     * For admins (mail.md §15.4): how this server sends (and where, through SMTP), the last notice
     * that could not be sent (the contact forms' too) and the last that was, and each person's
     * address, whether one waits for its code, and which notices. Never a code, nor an address waiting.
     *
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $failed = [];
        $sent = [];
        if ($this->hasTable('mail_notices')) {
            // Not sent, or left "sending" by a PHP that stopped meanwhile: "stopped" (the review of #104).
            $stuck = $this->db->prepare("SELECT at, kind, CASE WHEN ok IS NULL THEN 'stopped' ELSE error END AS reason FROM mail_notices WHERE ok = 0 OR (ok IS NULL AND at <= ?) ORDER BY id DESC LIMIT 1");
            $stuck->execute([($this->now)() - self::STUCK_MS]);
            $failed[] = $stuck->fetch(PDO::FETCH_ASSOC) ?: null;
            $sent[] = $this->db->query('SELECT MAX(at) FROM mail_notices WHERE ok = 1')->fetchColumn();
        }
        if ($this->hasTable('form_notices')) {
            $failed[] = $this->db->query("SELECT at, 'form' AS kind, error AS reason FROM form_notices WHERE ok = 0 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
            $sent[] = $this->db->query('SELECT MAX(at) FROM form_notices WHERE ok = 1')->fetchColumn();
        }
        $failed = array_values(array_filter($failed));
        usort($failed, static fn (array $a, array $b): int => (int) $b['at'] <=> (int) $a['at']);
        $lastSent = array_filter(array_map(static fn ($v): ?int => $v === null || $v === false ? null : (int) $v, $sent), static fn (?int $v): bool => $v !== null);
        $people = $this->hasTable('user_mail')
            ? $this->db->query('SELECT u.name, u.role, u.disabled, m.address, m.pending, m.pending_at, m.tries, m.login, m.review FROM users u LEFT JOIN user_mail m ON m.user = u.name ORDER BY u.name')->fetchAll(PDO::FETCH_ASSOC)
            : $this->db->query('SELECT name, role, disabled, NULL AS address, NULL AS pending, NULL AS pending_at, 0 AS tries, 1 AS login, 1 AS review FROM users ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        return [
            'mail' => $this->mail->state(),
            'lastFailed' => $failed === [] ? null : ['at' => (int) $failed[0]['at'], 'kind' => (string) $failed[0]['kind'], 'reason' => (string) $failed[0]['reason']],
            'lastSent' => $lastSent === [] ? null : max($lastSent),
            'people' => array_map(fn (array $r): array => [
                'name' => (string) $r['name'],
                'role' => (string) $r['role'],
                'disabled' => (int) $r['disabled'] === 1,
                'address' => $r['address'] === null ? null : (string) $r['address'],
                'pending' => $r['pending'] !== null && $this->pendingLive($r),
                'login' => $r['login'] === null || (int) $r['login'] === 1,
                'review' => $r['review'] === null || (int) $r['review'] === 1,
            ], $people),
        ];
    }

    // ------------------------------------------------------------ signing in (mail.md §13)

    /**
     * After someone signed in (their session committed): for those with an address confirmed and the
     * sign-in notices on, the marks the browser brought ($device, its cookie's value) are looked up
     * among theirs. None of theirs: they are told by e-mail, and the browser is given a mark of their
     * own, made here (a mark the browser brought is never taken as theirs: one planted in it must not
     * make the planter's sign-in unseen; review B). That mark is known only once the notice was sent,
     * after the answer (mail.md §22.4), and only while the address it went to and the sign-in notices
     * are still theirs, and $still says the sign-in stands (its session not ended since: by a password
     * changed, the others signed out, an admin): else a browser forgotten meanwhile would be known
     * again (review C). Callers pass $still (a passkey's sign-in too). Answers the cookie's value for
     * the browser to keep (theirs first, and the others' known marks of a shared browser), or null
     * when nothing changes (for those without an address, the answer as it was). Never throws.
     *
     * The browser's mark is kept with the sign-in's session ($session, the SHA-256 of its token, as
     * Accounts keeps it): ending that session alone forgets the browser too (sessionEnded).
     *
     * @param (\Closure(): bool)|null $still whether the sign-in's session is still there
     * @param string|null $session the SHA-256 of the sign-in's session token
     */
    public function signedIn(string $name, ?string $device, string $agent, ?\Closure $still = null, ?string $session = null): ?string
    {
        try {
            if (!$this->hasTable('user_mail')) {
                return null;
            }
            $row = $this->row($name);
            if ($row === null || $row['address'] === null || (int) $row['login'] !== 1) {
                return null;
            }
            $marks = self::marksIn($device);
            $mine = $this->knownMark($name, $marks);
            if ($mine !== null) {
                $this->remember($name, $mine, $agent, $session);
                return $this->cookieValue($mine, $marks);
            }
            // Known from now only once told: a notice not sent (the server's mail failing, the hour's
            // used up) is tried again at the next sign-in from this browser (mail.md §13.1).
            $mine = self::newMark();
            $address = (string) $row['address'];
            $subject = $this->subject('新しい端末からログインしました');
            $body = $this->loginBody($name, $agent);
            $this->afterAnswer(function () use ($name, $address, $subject, $body, $mine, $agent, $still, $session): string {
                $sent = $this->trySend('login', $name, $address, null, $subject, $body);
                if ($sent === 'sent') {
                    $this->knowIfStill($name, $address, $mine, $agent, $still, $session);
                }
                return $sent;
            });
            return $this->cookieValue($mine, $marks);
        } catch (\Throwable) {
            // A fixed line: nothing of who, nor where.
            error_log('wge: a notice could not be sent');
            return null;
        }
    }

    /**
     * After the notice went: the browser known only as things still are (mail.md §22.4), the address
     * not taken away nor changed, the notices still on (taking the address away forgets the browsers,
     * and ends no session), and the sign-in's session still there. Looked at and written under one
     * write lock: a clean-up that ends the sessions and then forgets (Standalone does them in that
     * order) comes wholly before it (the session gone: not known) or wholly after (forgotten again),
     * never in between (the review of #104).
     */
    private function knowIfStill(string $name, string $address, string $mine, string $agent, ?\Closure $still, ?string $session): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $current = $this->row($name);
            if ($current !== null && strtolower((string) $current['address']) === strtolower($address) && (int) $current['login'] === 1 && ($still === null || $still())) {
                $this->remember($name, $mine, $agent, $session);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * One of $name's sessions ended on its own ($id, the start of its token's hash, as the list of
     * sessions names it): the browser it was signed in from is new again, and its next sign-in is
     * told of (the review of #104, C2: someone who ends an intruder's session alone, without changing
     * the password, would else leave that browser known). Never throws.
     */
    public function sessionEnded(string $name, string $id): void
    {
        try {
            if (preg_match('/^[0-9a-f]{16}$/D', $id) !== 1 || !$this->hasTable('login_devices')) {
                return;
            }
            $this->devicesTable();
            $this->db->prepare('DELETE FROM login_devices WHERE user = ? AND substr(session, 1, 16) = ?')->execute([$name, $id]);
        } catch (\Throwable) {
            error_log('wge: the browsers known could not be forgotten');
        }
    }

    /**
     * The browsers known for $name are forgotten (review C), but the one asking (its marks, $device):
     * after one changes the password or signs the others out, a browser someone else signed in from
     * is new again at its next sign-in, and is told of. An admin setting the password, taking the
     * second step off, or disabling forgets them all ($device null).
     */
    public function forgetDevices(string $name, ?string $device = null): void
    {
        try {
            self::forget($this->db, $name, $device === null ? null : $this->knownMark($name, self::marksIn($device)));
        } catch (\Throwable) {
            error_log('wge: the browsers known could not be forgotten');
        }
    }

    /** As forgetDevices, for the command line (--reset-2fa), without a Notices: all of $name's but $keep. */
    public static function forget(PDO $db, string $name, ?string $keep = null): void
    {
        if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'login_devices'")->fetchColumn() === false) {
            return;
        }
        $db->prepare('DELETE FROM login_devices WHERE user = ? AND token_hash <> ?')->execute([$name, $keep === null ? '' : hash('sha256', $keep)]);
    }

    // This browser, one of $name's known from now (confirming an address, turning the notices on):
    // its mark of theirs if it has one, else a new one made here. The cookie's value.
    private function register(string $name, ?string $device, string $agent, ?string $session = null): string
    {
        $marks = self::marksIn($device);
        $mine = $this->knownMark($name, $marks) ?? self::newMark();
        $this->remember($name, $mine, $agent, $session);
        return $this->cookieValue($mine, $marks);
    }

    /** @return list<string> the marks in a cookie's value (several, joined by "."), each as the server makes them */
    private static function marksIn(?string $cookie): array
    {
        $out = [];
        foreach (explode('.', (string) $cookie) as $mark) {
            if (preg_match(self::TOKEN, $mark) === 1 && !in_array($mark, $out, true)) {
                $out[] = $mark;
            }
        }
        return array_slice($out, 0, self::MARKS_SEEN);
    }

    /** The first of $marks known for $name and used within its 400 days, or null. */
    private function knownMark(string $name, array $marks): ?string
    {
        if ($marks === [] || !$this->hasTable('login_devices')) {
            return null;
        }
        $known = $this->knownOf($marks, $name);
        foreach ($marks as $mark) {
            if (isset($known[hash('sha256', $mark)])) {
                return $mark;
            }
        }
        return null;
    }

    /**
     * Which of $marks are known (to $name, or to anyone) and used within their 400 days, in one query:
     * their hashes, as keys.
     *
     * @param list<string> $marks
     * @return array<string, true>
     */
    private function knownOf(array $marks, ?string $name = null): array
    {
        if ($marks === [] || !$this->hasTable('login_devices')) {
            return [];
        }
        $hashes = array_map(static fn (string $m): string => hash('sha256', $m), $marks);
        $q = $this->db->prepare('SELECT DISTINCT token_hash FROM login_devices WHERE last_at > ?' . ($name === null ? '' : ' AND user = ?') . ' AND token_hash IN (' . implode(', ', array_fill(0, count($hashes), '?')) . ')');
        $q->execute([($this->now)() - self::DEVICE_SECONDS * 1000, ...($name === null ? [] : [$name]), ...$hashes]);
        return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN), true);
    }

    // The cookie's value: $mine first, then the marks it brought that are someone's known (a shared
    // browser's other people), at most MARKS. Marks known to no one (planted, or forgotten) go.
    private function cookieValue(string $mine, array $marks): string
    {
        $kept = [$mine];
        $known = $this->knownOf($marks);
        foreach ($marks as $mark) {
            if (count($kept) < self::MARKS && $mark !== $mine && isset($known[hash('sha256', $mark)])) {
                $kept[] = $mark;
            }
        }
        return implode('.', $kept);
    }

    /**
     * Records $token (a mark made here) as one of $name's known browsers, used now, signed in with the
     * session $session (its token's hash; null: none, or the one it had); the mark.
     */
    private function remember(string $name, string $token, string $agent, ?string $session = null): string
    {
        $now = ($this->now)();
        $this->devicesTable();
        $this->db->prepare('INSERT INTO login_devices (token_hash, user, first_at, last_at, kind, session) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(token_hash, user) DO UPDATE SET last_at = excluded.last_at, kind = excluded.kind, session = COALESCE(excluded.session, session)')
            ->execute([hash('sha256', $token), $name, $now, $now, self::deviceKind($agent), $session]);
        $this->db->prepare('DELETE FROM login_devices WHERE last_at <= ?')->execute([$now - self::DEVICE_SECONDS * 1000]);
        // The LIMIT in a table of its own: MySQL takes no LIMIT in an IN (docs/design/mysql.md §1.3).
        $this->db->prepare('DELETE FROM login_devices WHERE user = ? AND token_hash NOT IN (SELECT token_hash FROM (SELECT token_hash FROM login_devices WHERE user = ? ORDER BY last_at DESC, first_at DESC LIMIT ' . (int) $this->limits['devices'] . ') AS keep)')->execute([$name, $name]);
        return $token;
    }

    /**
     * The known browsers' table, with the session each was last signed in with (added 2026-12-10, the
     * review of #104: a table made before gets the column; its rows have none until signed in again).
     */
    private function devicesTable(): void
    {
        if ($this->devicesReady) {
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS login_devices (
            token_hash TEXT NOT NULL,
            user TEXT NOT NULL,
            first_at INTEGER NOT NULL,
            last_at INTEGER NOT NULL,
            kind TEXT NOT NULL,
            session TEXT,
            PRIMARY KEY (token_hash, user)
        )');
        if (!in_array('session', array_column($this->db->query('PRAGMA table_info(login_devices)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $this->db->exec('ALTER TABLE login_devices ADD COLUMN session TEXT');
        }
        $this->devicesReady = true;
    }

    /** A browser's new mark: 32 random bytes in base64url (as a session's token). */
    private static function newMark(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** What browser on what, as session.mjs's deviceName says it ("Windows の Chrome"); never the string itself. */
    public static function deviceKind(string $agent): string
    {
        $pick = static function (array $ways) use ($agent): ?string {
            foreach ($ways as [$re, $name]) {
                if (preg_match($re, $agent) === 1) {
                    return $name;
                }
            }
            return null;
        };
        $os = $pick([['/iPhone/', 'iPhone'], ['/iPad/', 'iPad'], ['/Android/', 'Android'], ['/CrOS/', 'Chromebook'], ['/Windows/', 'Windows'], ['/Macintosh|Mac OS X/', 'Mac'], ['/Linux/', 'Linux']]);
        $browser = $pick([['#Edg(?:e|A|iOS)?/#', 'Edge'], ['#OPR/#', 'Opera'], ['#Firefox/|FxiOS/#', 'Firefox'], ['#Chrome/|CriOS/#', 'Chrome'], ['#Safari/#', 'Safari']]);
        if ($os !== null && $browser !== null) {
            return "{$os} の {$browser}";
        }
        return $os ?? $browser ?? '不明な端末';
    }

    // ------------------------------------------------------------ requests to publish (mail.md §14)

    /**
     * Before a page is published without naming a request: the page's request still open, to tell
     * after whether that publishing answered it (review.md §4.3). Null when there is none, or when
     * no one gave an address.
     *
     * @return array{page: string, id: int}|null
     */
    public function openRequest(string $target, ?array $input): ?array
    {
        try {
            if (preg_match('#^/api/pages/(' . self::PAGE . ')/publish$#D', $target, $m) !== 1 || array_key_exists('request', $input ?? []) || !$this->hasTable('user_mail')) {
                return null;
            }
            $review = (new Reviews($this->db, $this->now))->of($m[1], '');
            return $review !== null && $review['state'] === 'open' ? ['page' => $m[1], 'id' => (int) $review['id']] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * After Api answered: a request made tells those who publish; one sent back, or published (named,
     * or answered by publishing the page, $open), tells whoever asked. $actor is who did it, never
     * told of their own doing. Who and what are settled now; the messages go once the answer is out,
     * one after the other (mail.md §22): the record failing stops the rest, said in one fixed line.
     * Never throws.
     */
    public function afterApi(string $target, int $status, array $reply, ?array $open, string $actor): void
    {
        try {
            if ($status !== 200 || preg_match('#^/api/pages/(' . self::PAGE . ')/(request|reject|publish)$#D', $target, $m) !== 1 || !$this->hasTable('user_mail')) {
                return;
            }
            [, $page, $what] = $m;
            $review = is_array($reply['review'] ?? null) ? $reply['review'] : null;
            $letters = [];
            if ($what === 'request' && $review !== null && $review['state'] === 'open') {
                $letters = $this->toPublishers($page, $review, $actor);
            } elseif ($what === 'reject' && $review !== null && $review['state'] === 'rejected') {
                $letters = $this->toAsker('review-rejected', $page, $review, $actor);
            } elseif ($what === 'publish' && $review !== null && $review['state'] === 'published') {
                $letters = $this->toAsker('review-published', $page, $review, $actor);
            } elseif ($what === 'publish' && $open !== null && $open['page'] === $page) {
                $now = (new Reviews($this->db, $this->now))->of($page, '');
                if ($now !== null && (int) $now['id'] === $open['id'] && $now['state'] === 'published') {
                    $letters = $this->toAsker('review-published', $page, $now, $actor);
                }
            }
            if ($letters !== []) {
                $this->afterAnswer(function () use ($letters): string {
                    foreach ($letters as $letter) {
                        $this->send(...$letter);
                    }
                    return 'sent';
                });
            }
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
        }
    }

    /**
     * The editors and admins who take review notices, not the one asking: one message each.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> what send() takes, a message each
     */
    private function toPublishers(string $page, array $review, string $actor): array
    {
        $by = (string) ($review['by'] ?? '');
        $q = $this->db->prepare("SELECT u.name, m.address FROM users u JOIN user_mail m ON m.user = u.name
            WHERE u.role IN ('admin', 'editor') AND u.disabled = 0 AND m.address IS NOT NULL AND m.review = 1 AND u.name <> ? AND u.name <> ?
            ORDER BY u.name LIMIT " . (int) $this->limits['people']);
        $q->execute([$by, $actor]);
        $title = $this->titleOf($page);
        $at = $this->time((int) ($review['at'] ?? ($this->now)()));
        $letters = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $letters[] = ['review-request', (string) $p['name'], (string) $p['address'], $page, $this->subject('公開の依頼が届きました'), $this->body([
                "{$this->siteName}の編集画面で、" . self::name($by) . ' さんから公開の依頼が届きました。',
                '',
                // In brackets, said to be the writer's: it comes from the site's own sender (review H).
                'ページ：「' . $title . '」（タイトルは依頼した人が付けたものです）',
                '依頼の日時：' . $at,
                '',
                '内容の確認と、公開・差し戻しは、一覧の「確認待ち」から行います（ログインが必要です）。',
                $this->editorUrl . '/editor/posts.html',
            ], true)];
        }
        return $letters;
    }

    /**
     * Whoever asked, when they gave an address and take review notices (and did not answer it themselves).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private function toAsker(string $kind, string $page, array $review, string $actor): array
    {
        $by = (string) ($review['by'] ?? '');
        if ($by === '' || $by === $actor) {
            return [];
        }
        $q = $this->db->prepare('SELECT m.address FROM users u JOIN user_mail m ON m.user = u.name WHERE u.name = ? AND u.disabled = 0 AND m.address IS NOT NULL AND m.review = 1');
        $q->execute([$by]);
        $address = $q->fetchColumn();
        if ($address === false) {
            return [];
        }
        $who = self::name((string) ($review['decidedBy'] ?? $actor) ?: $actor);
        $at = $this->time((int) ($review['decidedAt'] ?? ($this->now)()));
        $title = '「' . $this->titleOf($page) . '」';
        if ($kind === 'review-rejected') {
            $subject = '公開の依頼が差し戻されました';
            $lines = ["{$this->siteName}の編集画面で、あなたが依頼したページの公開が差し戻されました。", '', 'ページ：' . $title, '差し戻した人：' . $who, '日時：' . $at, '', '理由は、エディタでそのページを開くと確認できます（ログインが必要です）。'];
        } else {
            $subject = '依頼したページが公開されました';
            $lines = [($review['asRequested'] ?? true) === false
                ? "{$this->siteName}の編集画面で、あなたが依頼したページは、依頼のあとでほかの内容が公開され、依頼は完了しました。"
                : "{$this->siteName}の編集画面で、あなたが依頼したページが公開されました。", '', 'ページ：' . $title, '公開した人：' . $who, '日時：' . $at];
        }
        $lines[] = $this->editorUrl . '/editor/index.html#p=' . $page;
        return [[$kind, $by, (string) $address, $page, $this->subject($subject), $this->body($lines, true)]];
    }

    // A page's title as the list shows it, on one line: someone wrote it (as mail.md §4.4 does with labels).
    private function titleOf(string $page): string
    {
        $title = $this->hasTable('page_meta') ? $this->one('SELECT title FROM page_meta WHERE id = ?', [$page]) : false;
        $title = is_string($title) && trim($title) !== '' ? $title : ($page === 'top' ? 'トップページ' : $page);
        $title = self::oneLine($title);
        return mb_strlen($title, 'UTF-8') > 100 ? mb_substr($title, 0, 99, 'UTF-8') . '…' : $title;
    }

    // ------------------------------------------------------------ the messages

    private function confirmBody(string $name, string $code): string
    {
        return $this->body([
            "{$this->siteName}の編集画面で、このメールアドレスを通知先として登録する手続きがありました。",
            '',
            '確認コード：' . $code,
            '編集画面の「アカウント」の「メール通知」に、30 分以内に入力してください。',
            '',
            'ユーザー名：' . $name,
            $this->editorUrl . '/editor/account.html',
            '',
            '心当たりがなければ、このメールは無視してください。コードを入力しない限り、このアドレスに通知は届きません。',
        ], false);
    }

    private function changedBody(string $name, bool $changed): string
    {
        return $this->body([
            "{$this->siteName}の編集画面で、ユーザー名 {$name} の通知先のメールアドレスが" . ($changed ? '変更' : '削除') . 'されました。このアドレスには、今後は通知が届きません。',
            '',
            '日時：' . $this->time(($this->now)()),
            '',
            '心当たりがなければ、アカウントが第三者に使われているおそれがあります。すぐに編集画面の「アカウント」でパスワードを変更し、「ログイン中の端末」で心当たりのない端末をログアウトしてください。ログインできないときは、管理者に連絡してください。',
            $this->editorUrl . '/editor/account.html',
        ], false);
    }

    private function loginBody(string $name, string $agent): string
    {
        return $this->body([
            "{$this->siteName}の編集画面に、新しい端末からログインがありました。",
            '',
            'ユーザー名：' . $name,
            '日時：' . $this->time(($this->now)()),
            '端末：' . self::deviceKind($agent) . '（ブラウザの申告による、大まかな種類です）',
            '',
            '心当たりがあれば、対応は不要です。',
            '心当たりがなければ、すぐに次のことをしてください。',
            '1. 編集画面の「アカウント」で、パスワードを変更する（ほかの画面や端末はログアウトされます）',
            '2. 「ログイン中の端末」で、心当たりのない端末をログアウトする',
            '3. 2 段階認証を設定していなければ、設定する',
            $this->editorUrl . '/editor/account.html',
        ], true);
    }

    // The lines, then WebGenEngine's own: automatic, no replies, and where to change the notices.
    private function body(array $lines, bool $settings): string
    {
        $lines[] = '';
        $lines[] = '――';
        $lines[] = 'このメールは WebGenEngine が自動で送信しています。このメールへの返信は受け付けていません。';
        if ($settings) {
            $lines[] = '通知の設定は、編集画面の「アカウント」の「メール通知」で変更できます。';
        }
        return implode("\n", $lines) . "\n";
    }

    private function subject(string $what): string
    {
        return "【{$this->siteName}】{$what}";
    }

    private function time(int $ms): string
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone($this->timeZone))->format('Y年n月j日 G:i');
    }

    // A person's name in a notice: the names here are plain, but a front's may not be (review.md §4.4).
    private static function name(string $name): string
    {
        return mb_substr(self::oneLine($name), 0, 64, 'UTF-8');
    }

    /**
     * Words someone wrote, on one line of a notice (as FormNotices::oneLine): what a mail program may
     * take for the end of a line becomes a space, and the marks that turn the text round go.
     */
    private static function oneLine(string $s): string
    {
        $s = (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]/u', ' ', mb_scrub($s, 'UTF-8'));
        return (string) preg_replace('/[\x{061c}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $s);
    }

    // ------------------------------------------------------------ sending and the record

    /**
     * $send once the answer is out (mail.md §22): "queued". Without an Outbox (the command line,
     * whatever has no one to send after), at once: what $send answers.
     *
     * @param \Closure(): string $send
     */
    private function afterAnswer(\Closure $send): string
    {
        if ($this->outbox === null) {
            return $send();
        }
        $this->outbox->add($send);
        return 'queued';
    }

    /**
     * As send(), for the notices sent once a change is committed (a code, "the address changed"):
     * a failing record (its table broken) never turns the change's answer into an error, nor stops
     * the others sent after the answer. "failed".
     */
    private function trySend(string $kind, string $user, string $address, ?string $page, string $subject, string $body): string
    {
        try {
            return $this->send($kind, $user, $address, $page, $subject, $body);
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
            return 'failed';
        }
    }

    /**
     * One notice to one address: "sent", "failed", "limit" (the hour's for this kind and person, or the
     * site's, are used up), "skipped" (the same request told to, or held back for, the same person this
     * hour), or "not-tried" (this request stopped sending: BUDGET_S). The record's row is written and
     * committed under the write lock, the mail handed over after it.
     *
     * Rows held back ("limit") and not tried ("not-tried") are never counted, and one of each a person
     * and class is enough to say so in the hour: refusals never pile up, and the clean-up never takes a
     * row of the hour, so the rows that are counted stay counted (the safety review, 2026-12-10).
     */
    private function send(string $kind, string $user, string $address, ?string $page, string $subject, string $body): string
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS mail_notices (
            id INTEGER PRIMARY KEY,
            at INTEGER NOT NULL,
            kind TEXT NOT NULL,
            user TEXT NOT NULL,
            page TEXT,
            ok INTEGER,
            error TEXT
        )');
        $now = ($this->now)();
        $since = $now - $this->limits['windowMs'];
        $class = self::classOf($kind);
        $inClass = self::inClass($class);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // The same request this hour, told or held back or not tried: nothing more (review A).
            if ($kind === 'review-request' && $this->one("SELECT 1 FROM mail_notices WHERE kind = 'review-request' AND user = ? AND page = ? AND at > ?", [$user, $page, $since]) !== false) {
                $this->db->exec('ROLLBACK');
                return 'skipped';
            }
            // Invitations are counted for the whole site (SITE_WIDE): another name does not start them again.
            $mine = in_array($class, self::SITE_WIDE, true)
                ? (int) $this->one('SELECT COUNT(*) FROM mail_notices WHERE ' . $inClass . ' AND at > ? AND ' . self::COUNTED, [$since])
                : (int) $this->one('SELECT COUNT(*) FROM mail_notices WHERE user = ? AND ' . $inClass . ' AND at > ? AND ' . self::COUNTED, [$user, $since]);
            // The site's hour is shared by the kinds others may set off (SHARED); one's own are not held back by it (review F).
            $shared = in_array($class, self::SHARED, true);
            $all = $shared ? (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE (kind = 'confirm' OR kind LIKE 'review-%') AND at > ? AND " . self::COUNTED, [$since]) : 0;
            $limited = $mine >= $this->limits[$class] || ($shared && $all >= $this->limits['all']);
            $why = $limited ? 'limit' : ($this->stalled || $this->spent >= self::BUDGET_S ? 'not-tried' : null);
            if ($why !== null) {
                if ($this->one('SELECT 1 FROM mail_notices WHERE user = ? AND ' . $inClass . ' AND error = ? AND at > ?', [$user, $why, $since]) === false) {
                    $this->db->prepare('INSERT INTO mail_notices (at, kind, user, page, ok, error) VALUES (?, ?, ?, ?, 0, ?)')->execute([$now, $kind, $user, $page, $why]);
                }
                $this->db->exec('COMMIT');
                return $why;
            }
            $this->db->prepare('INSERT INTO mail_notices (at, kind, user, page, ok, error) VALUES (?, ?, ?, ?, NULL, NULL)')->execute([$now, $kind, $user, $page]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        $started = microtime(true);
        try {
            $result = $this->mail->send([$address], $subject, $body);
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->spent += microtime(true) - $started;
        // A server not answering: the rest of this request are not each kept waiting for it.
        if ($result === 'smtp-timeout' || $result === 'smtp-connect') {
            $this->stalled = true;
        }
        $this->lastError = $result === true ? null : (is_string($result) ? $result : 'error');
        $this->db->prepare('UPDATE mail_notices SET ok = ?, error = ? WHERE id = ?')->execute([$result === true ? 1 : 0, $result === true ? null : $result, $id]);
        // Rows past KEEP go, but never those of the hour: they are what the limits count. MAX(id) is
        // read in a table of its own: MySQL deletes from no table its subquery reads (mysql.md §1.3).
        $this->db->prepare('DELETE FROM mail_notices WHERE at <= ? AND id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM mail_notices) AS x)')->execute([$since]);
        return $result === true ? 'sent' : 'failed';
    }

    /** Rows handed to the mail (sent or not); never those held back or not tried. */
    private const COUNTED = "(error IS NULL OR error NOT IN ('limit', 'not-tried'))";

    /** The class a kind is counted in: review notices together, codes, sign-ins, and one's own account's ("changed"). */
    private static function classOf(string $kind): string
    {
        return match (true) {
            str_starts_with($kind, 'review-') => 'review',
            $kind === 'confirm', $kind === 'login', $kind === 'security', $kind === 'invite' => $kind,
            default => 'changed',
        };
    }

    /** The kinds of a class, as SQL (the kinds are the code's own words, never someone's). */
    private static function inClass(string $class): string
    {
        return match ($class) {
            'review' => "kind LIKE 'review-%'",
            'confirm', 'login', 'security', 'invite' => "kind = '{$class}'",
            default => "kind NOT LIKE 'review-%' AND kind NOT IN ('confirm', 'login', 'security', 'invite')",
        };
    }

    /** @param list<string> $kinds */
    private function sentRecently(string $user, array $kinds): int
    {
        if (!$this->hasTable('mail_notices')) {
            return 0;
        }
        $marks = implode(', ', array_fill(0, count($kinds), '?'));
        return (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE user = ? AND kind IN ({$marks}) AND at > ? AND " . self::COUNTED, [$user, ...$kinds, ($this->now)() - $this->limits['windowMs']]);
    }

    // ------------------------------------------------------------ the tables

    // One row a person, made when the first of them gives an address (mail.md §15.1).
    private function makeAddresses(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS user_mail (
            user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE,
            address TEXT,
            confirmed_at INTEGER,
            pending TEXT,
            code_hash TEXT,
            pending_at INTEGER,
            tries INTEGER NOT NULL DEFAULT 0,
            login INTEGER NOT NULL DEFAULT 1,
            review INTEGER NOT NULL DEFAULT 1,
            changed_at INTEGER NOT NULL
        )');
    }

    private function row(string $name): ?array
    {
        if (!$this->hasTable('user_mail')) {
            return null;
        }
        $q = $this->db->prepare('SELECT * FROM user_mail WHERE user = ?');
        $q->execute([$name]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function pendingLive(array $row): bool
    {
        return $row['pending'] !== null && ($this->now)() - (int) $row['pending_at'] <= $this->limits['codeMs'] && (int) $row['tries'] < $this->limits['tries'];
    }

    private function clearPending(string $name): void
    {
        $this->db->prepare('UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ?')->execute([$name]);
    }

    private function hasTable(string $name): bool
    {
        return $this->one("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$name]) !== false;
    }

    private function one(string $sql, array $args = []): mixed
    {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchColumn();
    }
}
