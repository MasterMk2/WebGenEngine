<?php
// E-mail to the people who sign in here (docs/design/mail.md §12–§15): the address each may give,
// confirmed by a code sent to it; a notice when they sign in from a browser not seen before; and
// notices of requests to publish and their answers. Nothing for whoever gave no address: no table,
// no cookie, no answer changed.
//
// A notice is sent after what it tells of is committed (a sign-in, a request, a publishing), and
// never takes that back: one that cannot be sent is recorded, not sent again. One person, one
// message (no one sees another's address). What a notice says is fixed text, the site's name, a
// page's title made one line, names and times: never a page's contents, a note or a reason, a
// password, a code, a session.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Notices
{
    /** How long a browser's mark is kept (the most a browser keeps a cookie): 400 days. */
    public const DEVICE_SECONDS = 400 * 86_400;
    /**
     * Notices in an hour at most: confirmation codes, "the address changed", sign-ins (each a
     * person's), review notices (each a recipient's), and all together; people a request is told
     * to; a code's time and tries; browsers remembered for a person (mail.md §18).
     */
    private const LIMITS = ['confirm' => 5, 'changed' => 5, 'login' => 5, 'review' => 10, 'all' => 100, 'people' => 10, 'windowMs' => 3_600_000, 'codeMs' => 1_800_000, 'tries' => 5, 'devices' => 10];
    /** Rows of mail_notices kept. */
    private const KEEP = 1000;
    /** A browser's mark as kept in its cookie: 32 random bytes in base64url. */
    private const TOKEN = '/^[A-Za-z0-9_-]{43}$/D';
    private const PAGE = '[a-z0-9][a-z0-9-]{0,63}';

    /** Why a change is refused, in the editor's words. */
    private const MESSAGES = [
        'notice-invalid' => '「%s」は通知先にできません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形で入力してください',
        'reauth' => 'この操作の前に、あなたのパスワード（2 段階認証を設定していれば、そのコードも）をもう一度確認します',
        'confirm-limit' => '確認コードの送信は 1 時間に %d 回までです。しばらくしてから、もう一度送信してください',
        'mail-not-ready' => 'このサーバーでは、現在メールを送信できません。管理者に連絡してください',
        'mail-failed' => '確認コードのメールを送信できませんでした。しばらくしてからもう一度試し、続くときは管理者に連絡してください',
        'no-pending' => '確認待ちのメールアドレスがありません（期限が切れたか、入力の間違いが続いたため取り消しました）。もう一度、確認コードを送信してください',
        'code-failed' => '確認コードが違います。あと %d 回入力できます',
        'code-spent' => '確認コードの間違いが続いたため、確認を取り消しました。もう一度、確認コードを送信してください',
        'no-address' => '先にメールアドレスを登録し、確認コードで確認してください',
    ];

    /** @var array<string, int> */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param string $siteName in the subjects, so that people who look after several sites tell them apart
     * @param string $editorUrl where the editor is: its origin and folder, such as https://cms.example.com or https://example.com/cms
     * @param string $timeZone the site's (Schedules), for the times a notice says
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Mail $mail,
        private readonly string $siteName,
        private readonly string $editorUrl,
        private readonly string $timeZone = 'Asia/Tokyo',
        ?\Closure $now = null,
        array $limits = [],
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
        $sent = $this->send('confirm', $name, $address, null, $this->subject('メールアドレスの確認'), $this->confirmBody($name, $code));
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
            $this->send('changed', $name, (string) $row['address'], null, $this->subject('通知先のメールアドレスが削除されました'), $this->changedBody($name, false));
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
        $token = (int) $row['login'] === 1 ? $this->remember($name, $device, $agent) : null;
        if ($row['address'] !== null && strtolower((string) $row['address']) !== strtolower((string) $row['pending'])) {
            $this->send('changed', $name, (string) $row['address'], null, $this->subject('通知先のメールアドレスが変更されました'), $this->changedBody($name, true));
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
        $token = !$was && $login ? $this->remember($name, $device, $agent) : null;
        return [200, ['ok' => true] + $this->own($name), $token];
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
            $failed[] = $this->db->query('SELECT at, kind, error AS reason FROM mail_notices WHERE ok = 0 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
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
     * sign-in notices on, the browser's mark ($device, from its cookie) is looked up among theirs;
     * unknown, they are told by e-mail, and it becomes one known once that was sent. Answers the mark
     * for the browser to keep (its time made new), or null for everyone else, whose answer stays as
     * it was. Never throws.
     */
    public function signedIn(string $name, ?string $device, string $agent): ?string
    {
        try {
            if (!$this->hasTable('user_mail')) {
                return null;
            }
            $row = $this->row($name);
            if ($row === null || $row['address'] === null || (int) $row['login'] !== 1) {
                return null;
            }
            $mark = $device !== null && preg_match(self::TOKEN, $device) === 1 ? $device : self::newMark();
            $known = $mark === $device && $this->hasTable('login_devices')
                && $this->one('SELECT 1 FROM login_devices WHERE token_hash = ? AND user = ? AND last_at > ?', [hash('sha256', $mark), $name, ($this->now)() - self::DEVICE_SECONDS * 1000]) !== false;
            // Known from now only once told: a notice not sent (the server's mail failing, the hour's
            // used up) is tried again at the next sign-in from this browser (mail.md §13.1).
            if ($known || $this->send('login', $name, (string) $row['address'], null, $this->subject('新しい端末からログインしました'), $this->loginBody($name, $agent)) === 'sent') {
                $this->remember($name, $mark, $agent);
            }
            return $mark;
        } catch (\Throwable) {
            // A fixed line: nothing of who, nor where.
            error_log('wge: a notice could not be sent');
            return null;
        }
    }

    /** The browser's mark among $name's known ones (a new mark when it brought none): the mark to keep. */
    private function remember(string $name, ?string $device, string $agent): string
    {
        $token = $device !== null && preg_match(self::TOKEN, $device) === 1 ? $device : self::newMark();
        $now = ($this->now)();
        $this->db->exec('CREATE TABLE IF NOT EXISTS login_devices (
            token_hash TEXT NOT NULL,
            user TEXT NOT NULL,
            first_at INTEGER NOT NULL,
            last_at INTEGER NOT NULL,
            kind TEXT NOT NULL,
            PRIMARY KEY (token_hash, user)
        )');
        $this->db->prepare('INSERT INTO login_devices (token_hash, user, first_at, last_at, kind) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(token_hash, user) DO UPDATE SET last_at = excluded.last_at, kind = excluded.kind')
            ->execute([hash('sha256', $token), $name, $now, $now, self::deviceKind($agent)]);
        $this->db->prepare('DELETE FROM login_devices WHERE last_at <= ?')->execute([$now - self::DEVICE_SECONDS * 1000]);
        $this->db->prepare('DELETE FROM login_devices WHERE user = ? AND token_hash NOT IN (SELECT token_hash FROM login_devices WHERE user = ? ORDER BY last_at DESC, first_at DESC LIMIT ' . (int) $this->limits['devices'] . ')')->execute([$name, $name]);
        return $token;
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
     * told of their own doing. Never throws.
     */
    public function afterApi(string $target, int $status, array $reply, ?array $open, string $actor): void
    {
        try {
            if ($status !== 200 || preg_match('#^/api/pages/(' . self::PAGE . ')/(request|reject|publish)$#D', $target, $m) !== 1 || !$this->hasTable('user_mail')) {
                return;
            }
            [, $page, $what] = $m;
            $review = is_array($reply['review'] ?? null) ? $reply['review'] : null;
            if ($what === 'request' && $review !== null && $review['state'] === 'open') {
                $this->toPublishers($page, $review, $actor);
            } elseif ($what === 'reject' && $review !== null && $review['state'] === 'rejected') {
                $this->toAsker('review-rejected', $page, $review, $actor);
            } elseif ($what === 'publish' && $review !== null && $review['state'] === 'published') {
                $this->toAsker('review-published', $page, $review, $actor);
            } elseif ($what === 'publish' && $open !== null && $open['page'] === $page) {
                $now = (new Reviews($this->db, $this->now))->of($page, '');
                if ($now !== null && (int) $now['id'] === $open['id'] && $now['state'] === 'published') {
                    $this->toAsker('review-published', $page, $now, $actor);
                }
            }
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
        }
    }

    // The editors and admins who take review notices, not the one asking: one message each.
    private function toPublishers(string $page, array $review, string $actor): void
    {
        $by = (string) ($review['by'] ?? '');
        $q = $this->db->prepare("SELECT u.name, m.address FROM users u JOIN user_mail m ON m.user = u.name
            WHERE u.role IN ('admin', 'editor') AND u.disabled = 0 AND m.address IS NOT NULL AND m.review = 1 AND u.name <> ? AND u.name <> ?
            ORDER BY u.name LIMIT " . (int) $this->limits['people']);
        $q->execute([$by, $actor]);
        $title = $this->titleOf($page);
        $at = $this->time((int) ($review['at'] ?? ($this->now)()));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $this->send('review-request', (string) $p['name'], (string) $p['address'], $page, $this->subject('公開の依頼が届きました'), $this->body([
                "{$this->siteName}の編集画面で、" . self::name($by) . ' さんから公開の依頼が届きました。',
                '',
                'ページ：' . $title,
                '依頼の日時：' . $at,
                '',
                '内容の確認と、公開・差し戻しは、一覧の「確認待ち」から行います（ログインが必要です）。',
                $this->editorUrl . '/editor/posts.html',
            ], true));
        }
    }

    // Whoever asked, when they gave an address and take review notices (and did not answer it themselves).
    private function toAsker(string $kind, string $page, array $review, string $actor): void
    {
        $by = (string) ($review['by'] ?? '');
        if ($by === '' || $by === $actor) {
            return;
        }
        $q = $this->db->prepare('SELECT m.address FROM users u JOIN user_mail m ON m.user = u.name WHERE u.name = ? AND u.disabled = 0 AND m.address IS NOT NULL AND m.review = 1');
        $q->execute([$by]);
        $address = $q->fetchColumn();
        if ($address === false) {
            return;
        }
        $who = self::name((string) ($review['decidedBy'] ?? $actor) ?: $actor);
        $at = $this->time((int) ($review['decidedAt'] ?? ($this->now)()));
        $title = $this->titleOf($page);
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
        $this->send($kind, $by, (string) $address, $page, $this->subject($subject), $this->body($lines, true));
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
        $lines[] = 'このメールは WebGenEngine が自動で送っています。このメールへの返信は受け付けていません。';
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
     * One notice to one address: "sent", "failed", or "limit" (the hour's for this kind and person, or
     * the site's, are used up), or "skipped" (the same request told to the same person this hour).
     * The record's row is written and committed under the write lock, the mail handed over after it.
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
        $class = str_starts_with($kind, 'review-') ? 'review' : $kind;
        $counted = "(error IS NULL OR error <> 'limit')";
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($kind === 'review-request' && $this->one("SELECT 1 FROM mail_notices WHERE kind = 'review-request' AND user = ? AND page = ? AND at > ? AND {$counted}", [$user, $page, $since]) !== false) {
                $this->db->exec('ROLLBACK');
                return 'skipped';
            }
            $mine = (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE user = ? AND " . ($class === 'review' ? "kind LIKE 'review-%'" : 'kind = ?') . " AND at > ? AND {$counted}", $class === 'review' ? [$user, $since] : [$user, $kind, $since]);
            $all = (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE at > ? AND {$counted}", [$since]);
            $limited = $mine >= $this->limits[$class] || $all >= $this->limits['all'];
            $this->db->prepare('INSERT INTO mail_notices (at, kind, user, page, ok, error) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$now, $kind, $user, $page, $limited ? 0 : null, $limited ? 'limit' : null]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if ($limited) {
            return 'limit';
        }
        try {
            $result = $this->mail->send([$address], $subject, $body);
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->db->prepare('UPDATE mail_notices SET ok = ?, error = ? WHERE id = ?')->execute([$result === true ? 1 : 0, $result === true ? null : $result, $id]);
        $this->db->exec('DELETE FROM mail_notices WHERE id <= (SELECT MAX(id) FROM mail_notices) - ' . self::KEEP);
        return $result === true ? 'sent' : 'failed';
    }

    /** @param list<string> $kinds */
    private function sentRecently(string $user, array $kinds): int
    {
        if (!$this->hasTable('mail_notices')) {
            return 0;
        }
        $marks = implode(', ', array_fill(0, count($kinds), '?'));
        return (int) $this->one("SELECT COUNT(*) FROM mail_notices WHERE user = ? AND kind IN ({$marks}) AND at > ? AND (error IS NULL OR error <> 'limit')", [$user, ...$kinds, ($this->now)() - $this->limits['windowMs']]);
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
