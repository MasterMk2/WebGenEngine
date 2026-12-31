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
// line, names and times: never a page's contents, a note or a reason, a password, a code, a session,
// an access key.
//
// Each mail is written in the language of whoever it goes to (MailWords::langOf; admin-english.md
// §4.4, §35), never of whoever set it off: the words are composed, a person at a time, with
// Words::in(). Only what is answered at once to the screen (REFUSALS) is in the request's language.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

require_once __DIR__ . '/MailWords.php';
require_once __DIR__ . '/Words.php';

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
    private const LIMITS = ['confirm' => 5, 'changed' => 5, 'login' => 5, 'review' => 10, 'security' => 10, 'all' => 100, 'people' => 10, 'windowMs' => 3_600_000, 'codeMs' => 1_800_000, 'tries' => 5, 'devices' => 10];
    /**
     * The kinds counted against the site's hour ("all"): those someone may set off toward others
     * (codes to any address, review notices). Sign-in notices and the notices of one's own account
     * (the address changed, the sign-in notices turned off, …) are each person's own, and are never
     * held back by others' use of the hour (the safety review, 2026-12-10).
     */
    private const SHARED = ['confirm', 'review'];
    /** What the security status tells admins of (security-status.md §13), in this order, by the security screen's names of its items. */
    private const SECURITY_TOPICS = ['cron' => 'mail.security.topic-cron', 'files' => 'mail.security.topic-files', 'checks' => 'mail.security.topic-checks', 'updates' => 'mail.security.topic-updates'];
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
    /** What an access key may do (AccessKeys::SCOPES), in the account's screen's words (access-keys.scope.* of the editor's table). */
    private const KEY_SCOPES = ['read' => 'mail.access-key.scope-read', 'edit' => 'mail.access-key.scope-edit', 'publish' => 'mail.access-key.scope-publish'];

    /**
     * Why a change is refused, in the request's language (answered at once), each ending as the mail
     * part's own sentences do ("。"). "確認コード" alone is the second step's code (wording.md §3.5): the
     * one sent to an address is "メールに届いた確認コード", or "メールアドレスの確認コード".
     */
    private const REFUSALS = [
        'notice-invalid' => 'notices.person.invalid',
        'reauth' => 'notices.person.reauth',
        'confirm-limit' => 'notices.person.confirm-limit',
        'mail-not-ready' => 'notices.person.not-ready',
        'mail-failed' => 'notices.person.mail-failed',
        'no-pending' => 'notices.person.no-pending',
        'code-failed' => 'notices.person.code-failed',
        'code-spent' => 'notices.person.code-spent',
        'no-address' => 'notices.person.no-address',
    ];

    /** @var array<string, int> */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;
    /** Seconds spent sending in this request, and whether the server stopped answering (BUDGET_S). */
    private float $spent = 0.0;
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
    public function manage(string $method, string $target, ?array $input, array $account, bool $confirmed, #[\SensitiveParameter] ?string $device, string $agent): array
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
            return [422, ['ok' => false, 'reason' => 'notice-invalid', 'address' => $shown, 'message' => Words::say(self::REFUSALS['notice-invalid'], ['address' => $shown])], null];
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
            return [403, ['ok' => false, 'reason' => 'reauth', 'message' => Words::say(self::REFUSALS['reauth'])], null];
        }
        if ($address === '') {
            return $this->remove($name, $row);
        }
        $state = $this->mail->state();
        if (!$state['ready']) {
            return [409, ['ok' => false, 'reason' => 'mail-not-ready', 'why' => $state['reason'], 'message' => Words::say(self::REFUSALS['mail-not-ready'])], null];
        }
        if ($this->sentRecently($name, ['confirm']) >= $this->limits['confirm']) {
            return [429, ['ok' => false, 'reason' => 'confirm-limit', 'message' => Words::say(self::REFUSALS['confirm-limit'], ['limit' => $this->limits['confirm']])], null];
        }
        $code = sprintf('%06d', random_int(0, 999_999));
        $at = ($this->now)();
        $this->makeAddresses();
        $this->db->prepare('INSERT INTO user_mail (user, pending, code_hash, pending_at, tries, changed_at) VALUES (?, ?, ?, ?, 0, ?)
            ON CONFLICT(user) DO UPDATE SET pending = excluded.pending, code_hash = excluded.code_hash, pending_at = excluded.pending_at, tries = 0')
            ->execute([$name, $address, hash('sha256', $code), $at, $at]);
        $words = $this->wordsOf($name);
        $sent = $this->trySend('confirm', $name, $address, null, $words->t('mail.confirm.subject', ['site' => $this->siteName]), $this->confirmBody($words, $name, $code));
        if ($sent !== 'sent') {
            // The code did not go: nothing waits for it.
            $this->db->prepare('UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ? AND pending_at = ?')->execute([$name, $at]);
            return $sent === 'limit'
                ? [429, ['ok' => false, 'reason' => 'confirm-limit', 'message' => Words::say(self::REFUSALS['confirm-limit'], ['limit' => $this->limits['confirm']])], null]
                : [409, ['ok' => false, 'reason' => 'mail-failed', 'message' => Words::say(self::REFUSALS['mail-failed'])], null];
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
            $words = $this->wordsOf($name);
            $subject = $words->t('mail.removed.subject', ['site' => $this->siteName]);
            $body = $this->changedBody($words, 'mail.removed.what', $name);
            $this->afterAnswer(fn (): string => $this->trySend('changed', $name, $address, null, $subject, $body));
        }
        return [200, ['ok' => true] + $this->own($name), null];
    }

    // The code from the mail: the address waiting becomes the one notices go to, and this browser one known.
    private function confirm(string $name, array $input, #[\SensitiveParameter] ?string $device, string $agent): array
    {
        $code = $input['code'] ?? null;
        if (!is_string($code) || strlen($code) > 64 || array_diff(array_keys($input), ['code']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request'], null];
        }
        // As people type it: full-width digits, spaces and hyphens aside.
        $plain = (string) preg_replace('/[\s-]+/u', '', mb_convert_kana(mb_scrub($code, 'UTF-8'), 'n', 'UTF-8'));
        if (!$this->hasTable('user_mail')) {
            return [409, ['ok' => false, 'reason' => 'no-pending', 'message' => Words::say(self::REFUSALS['no-pending'])], null];
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->row($name);
            if ($row === null || !$this->pendingLive($row)) {
                $this->db->prepare('UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ?')->execute([$name]);
                $this->db->exec('COMMIT');
                return [409, ['ok' => false, 'reason' => 'no-pending', 'message' => Words::say(self::REFUSALS['no-pending'])], null];
            }
            if (!hash_equals((string) $row['code_hash'], hash('sha256', $plain))) {
                $left = $this->limits['tries'] - (int) $row['tries'] - 1;
                $this->db->prepare($left > 0
                    ? 'UPDATE user_mail SET tries = tries + 1 WHERE user = ?'
                    : 'UPDATE user_mail SET pending = NULL, code_hash = NULL, pending_at = NULL, tries = 0 WHERE user = ?')->execute([$name]);
                $this->db->exec('COMMIT');
                return [422, ['ok' => false, 'reason' => 'code-failed', 'left' => max(0, $left), 'message' => $left > 0 ? Words::say(self::REFUSALS['code-failed'], ['count' => $left]) : Words::say(self::REFUSALS['code-spent'])], null];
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
            $words = $this->wordsOf($name);
            $subject = $words->t('mail.changed.subject', ['site' => $this->siteName]);
            $body = $this->changedBody($words, 'mail.changed.what', $name);
            $this->afterAnswer(fn (): string => $this->trySend('changed', $name, $address, null, $subject, $body));
        }
        return [200, ['ok' => true] + $this->own($name), $token];
    }

    // Which notices: turning the sign-in notices off is hiding them, so it asks who one is (§12.1).
    private function choices(string $name, array $input, bool $confirmed, #[\SensitiveParameter] ?string $device, string $agent): array
    {
        $login = $input['login'] ?? null;
        $review = $input['review'] ?? null;
        if (!is_bool($login) || !is_bool($review) || array_diff(array_keys($input), ['login', 'review']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request'], null];
        }
        $row = $this->row($name);
        if ($row === null || $row['address'] === null) {
            return [409, ['ok' => false, 'reason' => 'no-address', 'message' => Words::say(self::REFUSALS['no-address'])], null];
        }
        $was = (int) $row['login'] === 1;
        if ($was && !$login && !$confirmed) {
            return [403, ['ok' => false, 'reason' => 'reauth', 'message' => Words::say(self::REFUSALS['reauth'])], null];
        }
        $this->db->prepare('UPDATE user_mail SET login = ?, review = ?, changed_at = ? WHERE user = ?')->execute([$login ? 1 : 0, $review ? 1 : 0, ($this->now)(), $name]);
        // Turned on: this browser is one known from now (as when confirming).
        $token = !$was && $login ? $this->register($name, $device, $agent) : null;
        // Turned off: told, since whoever holds the session may have done it to hide what follows.
        if ($was && !$login) {
            $this->tellOwner($name, 'login-off', fn (Words $words): array => [$words->t('mail.login-off.subject', ['site' => $this->siteName]), [$words->t('mail.login-off.what')]]);
        }
        return [200, ['ok' => true] + $this->own($name), $token];
    }

    /**
     * A notice to the person themselves that something of their account changed, in words the caller
     * gives as they are: the subject after the site's name, and the lines (nothing someone typed). What
     * WebGenEngine tells of itself has a way of its own below, in the person's language (a caller
     * names what happened, never its words: admin-english.md §35.2). Answers as tellOwner().
     *
     * @param list<string> $lines
     */
    public function toOwner(string $name, string $kind, string $subject, array $lines): string
    {
        return $this->tellOwner($name, $kind, fn (Words $words): array => [$words->t('mail.subject', ['site' => $this->siteName, 'subject' => $subject]), $lines]);
    }

    /**
     * A notice to the person themselves that something of their account changed (the sign-in notices
     * turned off, a passkey added, an access key made, ...): to the address they confirmed, with what
     * to do if it was not them and the way to the account page. $write gives the subject and the lines
     * in the words it is handed, the person's (nothing someone typed; but an access key's name:
     * accessKeyIssued()). Counted as "changed" is (5 an hour a person, never held back by the site's
     * hour). Call it once the change is committed: it never throws. It is sent once the answer is out
     * (mail.md §22): answers "queued", or "none" (no address confirmed, or no such person). Without an
     * Outbox, sent at once: "sent", "failed", "limit" or "not-tried".
     *
     * @param \Closure(Words): array{0: string, 1: list<string>} $write
     */
    private function tellOwner(string $name, string $kind, \Closure $write): string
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
            $words = $this->wordsOf($name);
            [$subject, $lines] = $write($words);
            $body = $this->body($words, [
                $words->t('mail.own.lead', ['site' => $this->siteName, 'name' => $name]),
                '',
                ...$lines,
                $this->timeLine($words),
                '',
                $words->t('mail.not-you'),
                $this->editorUrl . '/editor/account.html',
            ], true);
            return $this->afterAnswer(fn (): string => $this->trySend($kind, $name, $address, null, $subject, $body));
        } catch (\Throwable) {
            error_log('wge: a notice could not be sent');
            return 'failed';
        }
    }

    /**
     * A notice to the person themselves that an access key was made for an AI agent with their account
     * (mcp.md §3.1; kind "access-key-issued", by tellOwner()): a key passes no password and no second
     * step, so one made by whoever held the session must not go unseen. Its name (what the person tells
     * it by, in brackets and with who named it, as a page's title: mail.md §14.1), what it may do
     * and its end; never the key, its first characters, its id nor its hash. $external: another
     * provider's account, which has no password here to change. The key is made already: whatever fails
     * here, its words too, is one line in PHP's log and "failed", never thrown.
     *
     * @param array{label: string, scope: string, expiresAt: int, manage?: bool} $key as AccessKeys::issue() gives it (more is not read)
     */
    public function accessKeyIssued(string $name, array $key, bool $external = false): string
    {
        $can = static function (Words $words) use ($key): string {
            $scope = isset(self::KEY_SCOPES[$key['scope']]) ? $words->t(self::KEY_SCOPES[$key['scope']]) : $key['scope'];
            // (Reading the admins' screens too: mcp.md §2.2.)
            return ($key['manage'] ?? false) === true ? $words->t('mail.access-key.scope-with-manage', ['scope' => $scope]) : $scope;
        };
        return $this->tellOwner($name, 'access-key-issued', fn (Words $words): array => [
            $words->t('mail.access-key.subject', ['site' => $this->siteName]),
            [
                $words->t('mail.access-key.what'),
                $words->t($external ? 'mail.access-key.delete-external' : 'mail.access-key.delete'),
                '',
                $words->t('mail.access-key.name', ['name' => MailWords::quoted($words, $key['label'])]),
                $words->t('mail.access-key.can', ['scope' => $can($words)]),
                $words->t('mail.access-key.until', ['time' => $this->time($words, $key['expiresAt'])]),
            ],
        ]);
    }

    /**
     * A notice to the person themselves that a passkey was added to their account (passkey.md §2.8;
     * kind "passkey-added", by tellOwner()): fixed words, never the name it was given (whoever added it
     * named it).
     */
    public function passkeyAdded(string $name): string
    {
        return $this->tellOwner($name, 'passkey-added', fn (Words $words): array => [
            $words->t('mail.passkey.subject', ['site' => $this->siteName]),
            [$words->t('mail.passkey.what'), $words->t('mail.passkey.manage')],
        ]);
    }

    /**
     * A notice to an admin ($name) that $by began to download the backup $backup (operations.md §3.3;
     * kind "backup-downloaded", by tellOwner()): the caller tells each admin.
     */
    public function backupDownloaded(string $name, string $by, string $backup): string
    {
        return $this->tellOwner($name, 'backup-downloaded', fn (Words $words): array => [
            $words->t('mail.backup.subject', ['site' => $this->siteName]),
            [$words->t('mail.backup.who', ['name' => $by, 'backup' => $backup]), $words->t('mail.backup.what'), $words->t('mail.backup.ask')],
        ]);
    }

    /**
     * The language of whoever confirmed $address, for a mail sent to it as an address only (the contact
     * forms' notices: FormNotices::people); null when no one here did, or when several did whose
     * languages differ. An account disabled is no one's.
     */
    public function langAt(string $address): ?string
    {
        if (!$this->hasTable('user_mail')) {
            return null;
        }
        $q = $this->db->prepare('SELECT u.name FROM users u JOIN user_mail m ON m.user = u.name WHERE u.disabled = 0 AND LOWER(m.address) = ?');
        $q->execute([strtolower($address)]);
        $langs = array_unique(array_map(fn (mixed $name): string => MailWords::langOf($this->db, (string) $name), $q->fetchAll(PDO::FETCH_COLUMN)));
        return count($langs) === 1 ? reset($langs) : null;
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
            // Closed before the writes below: else they fail at once under another's lock (operations.md §8.2).
            $q->closeCursor();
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
                $done[$topic] = $this->securityTell($people, $topic, $bad, $tried, $title, $alarm);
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
     * One notice to each admin of $people (one message each, in their language: no one sees another's
     * address), sent once the answer is out (mail.md §22); then, if one of them was handed it, the
     * turn is told, while the row is still this try's (a later turn or try is not overwritten). Where
     * the state turned back meanwhile and was written as never heard of, the state now is made owed:
     * what they heard last is this notice (the second review of #243).
     *
     * @param list<array<string, mixed>> $people
     * @param string $title the key of the topic's name
     * @param array<string, mixed> $alarm the topic's facts, as Security::alarms() gives them
     * @return list<string> "queued" each, or without an Outbox what each send answered
     */
    private function securityTell(array $people, string $topic, bool $bad, int $tried, string $title, array $alarm): array
    {
        $letters = [];
        foreach ($people as $person) {
            $words = $this->wordsOf((string) $person['name']);
            $letters[] = [(string) $person['name'], (string) $person['address'], $words->t($bad ? 'mail.security.bad-subject' : 'mail.security.good-subject', ['site' => $this->siteName, 'topic' => $words->t($title)]), $this->body($words, [
                $words->t('mail.security.lead', ['site' => $this->siteName]),
                '',
                $this->securityLine($words, $topic, $bad, $alarm),
                $this->timeLine($words),
                '',
                $words->t('mail.security.look'),
                // Cron's environment may not say where the editor is (WGE_ORIGIN): then no address.
                ...($this->editorUrl === '' ? [] : [$this->editorUrl . '/editor/security.html']),
                '',
                $words->t('mail.security.everyone'),
            ], false)];
        }
        $send = function () use ($letters, $topic, $bad, $tried): array {
            $answers = [];
            foreach ($letters as [$name, $address, $subject, $body]) {
                $answers[] = $this->trySend('security', $name, $address, null, $subject, $body);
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
     */
    private function securityLine(Words $words, string $topic, bool $bad, array $alarm): string
    {
        $state = (string) ($alarm['state'] ?? '');
        $version = static fn (string $key): string => mb_substr(MailWords::oneLine((string) ($alarm[$key] ?? '')), 0, 32, 'UTF-8');
        // Each with the time when there is one ("the last run: …"), or without it.
        $timed = fn (string $key, string $with, string $without): string => is_int($alarm[$key] ?? null) ? $words->t($with, ['time' => $this->time($words, $alarm[$key])]) : $words->t($without);
        return match (true) {
            $topic === 'cron' && $bad && $state === 'stopping' => $words->t('mail.security.cron-stopping', ['count' => (int) ($alarm['stopped'] ?? 0)]),
            $topic === 'cron' && $bad => $timed('lastRun', 'mail.security.cron-stopped-at', 'mail.security.cron-stopped'),
            $topic === 'cron' => $timed('lastRun', 'mail.security.cron-ok-at', 'mail.security.cron-ok'),
            $topic === 'files' && $bad => $words->t('mail.security.files-bad', ['count' => (int) ($alarm['total'] ?? 0)]),
            $topic === 'files' => $words->t('mail.security.files-ok'),
            // security-status.md §13.1: the two days are Integrity::FAILING_MS (not loaded with this file everywhere).
            $topic === 'checks' && $bad => $timed('lastChecked', 'mail.security.checks-bad-at', 'mail.security.checks-bad'),
            $topic === 'checks' => $words->t('mail.security.checks-ok'),
            $bad && $state === 'stuck' => $words->t('mail.security.updates-stuck', ['version' => $version('version')]),
            $bad && $state === 'rolled-back' => $words->t('mail.security.updates-rolled-back', ['version' => $version('version')]),
            $bad => $words->t('mail.security.updates-failed', ['latest' => $version('latest'), 'version' => $version('version')]),
            default => $words->t('mail.security.updates-ok', ['version' => $version('version')]),
        };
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
    public function signedIn(string $name, #[\SensitiveParameter] ?string $device, string $agent, ?\Closure $still = null, ?string $session = null): ?string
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
            $words = $this->wordsOf($name);
            $subject = $words->t('mail.login.subject', ['site' => $this->siteName]);
            $body = $this->loginBody($words, $name, $agent);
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
    private function knowIfStill(string $name, string $address, #[\SensitiveParameter] string $mine, string $agent, ?\Closure $still, ?string $session): void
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
    public function forgetDevices(string $name, #[\SensitiveParameter] ?string $device = null): void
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
    private function register(string $name, #[\SensitiveParameter] ?string $device, string $agent): string
    {
        $marks = self::marksIn($device);
        $mine = $this->knownMark($name, $marks) ?? self::newMark();
        $this->remember($name, $mine, $agent);
        return $this->cookieValue($mine, $marks);
    }

    /** @return list<string> the marks in a cookie's value (several, joined by "."), each as the server makes them */
    private static function marksIn(#[\SensitiveParameter] ?string $cookie): array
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
    private function cookieValue(#[\SensitiveParameter] string $mine, array $marks): string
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
     * session $session (its token's hash; null: none, or the one it had); the mark. Its kind is kept in
     * Japanese whatever the language, as it was before there were two (nothing reads it).
     */
    private function remember(string $name, #[\SensitiveParameter] string $token, string $agent, ?string $session = null): string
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

    /**
     * What browser on what, as session.mjs's deviceName says it ("Windows の Chrome", "Chrome on
     * Windows"), in $words (null: Japanese); never the string itself.
     */
    public static function deviceKind(string $agent, ?Words $words = null): string
    {
        $words ??= Words::in('ja');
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
            return $words->t('mail.device.both', ['os' => $os, 'browser' => $browser]);
        }
        return $os ?? $browser ?? $words->t('mail.device.unknown');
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
     * $thingTitle names a thing of a data type by the version asked for, in the words of whoever is told
     * (Api::entryTitle: its type's name and title, null for anything else): such a request is said to be
     * of data, and its way back is its form. Never throws.
     *
     * @param (\Closure(string, ?int, Words): ?string)|null $thingTitle
     */
    public function afterApi(string $target, int $status, array $reply, ?array $open, string $actor, ?\Closure $thingTitle = null): void
    {
        try {
            if ($status !== 200 || preg_match('#^/api/pages/(' . self::PAGE . ')/(request|reject|publish)$#D', $target, $m) !== 1 || !$this->hasTable('user_mail')) {
                return;
            }
            [, $page, $what] = $m;
            $review = is_array($reply['review'] ?? null) ? $reply['review'] : null;
            // Named as asked for: the draft may have been retitled since, by anyone who edits it.
            $thingOf = static fn (array $r): \Closure => static fn (Words $words): ?string => $thingTitle === null ? null : $thingTitle($page, isset($r['version']) ? (int) $r['version'] : null, $words);
            $letters = [];
            if ($what === 'request' && $review !== null && $review['state'] === 'open') {
                $letters = $this->toPublishers($page, $review, $actor, $thingOf($review));
            } elseif ($what === 'reject' && $review !== null && $review['state'] === 'rejected') {
                $letters = $this->toAsker('review-rejected', $page, $review, $actor, $thingOf($review));
            } elseif ($what === 'publish' && $review !== null && $review['state'] === 'published') {
                $letters = $this->toAsker('review-published', $page, $review, $actor, $thingOf($review));
            } elseif ($what === 'publish' && $open !== null && $open['page'] === $page) {
                $now = (new Reviews($this->db, $this->now))->of($page, '');
                if ($now !== null && (int) $now['id'] === $open['id'] && $now['state'] === 'published') {
                    $letters = $this->toAsker('review-published', $page, $now, $actor, $thingOf($now));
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
     * The editors and admins who take review notices, not the one asking: one message each, in their language.
     *
     * @param \Closure(Words): ?string $thingIn a thing of a data type as each language names it, null for a page
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> what send() takes, a message each
     */
    private function toPublishers(string $page, array $review, string $actor, \Closure $thingIn): array
    {
        $by = (string) ($review['by'] ?? '');
        $q = $this->db->prepare("SELECT u.name, m.address FROM users u JOIN user_mail m ON m.user = u.name
            WHERE u.role IN ('admin', 'editor') AND u.disabled = 0 AND m.address IS NOT NULL AND m.review = 1 AND u.name <> ? AND u.name <> ?
            ORDER BY u.name LIMIT " . (int) $this->limits['people']);
        $q->execute([$by, $actor]);
        $at = (int) ($review['at'] ?? ($this->now)());
        $letters = [];
        $things = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $words = $this->wordsOf((string) $p['name']);
            $things += array_key_exists($words->lang(), $things) ? [] : [$words->lang() => $thingIn($words)];
            $thing = $things[$words->lang()];
            $letters[] = ['review-request', (string) $p['name'], (string) $p['address'], $page, $words->t('mail.request.subject', ['site' => $this->siteName]), $this->body($words, [
                $words->t('mail.request.what', ['site' => $this->siteName, 'name' => self::name($by)]),
                '',
                // In brackets, said to be the writer's: it comes from the site's own sender (review H).
                $words->t($thing === null ? 'mail.request.page' : 'mail.request.entry', ['title' => $this->titleOf($words, $page, $thing)]),
                $words->t('mail.request.at', ['time' => $this->time($words, $at)]),
                '',
                $words->t('mail.request.do'),
                $this->editorUrl . '/editor/posts.html',
            ], true)];
        }
        return $letters;
    }

    /**
     * Whoever asked, in their language, when they gave an address and take review notices (and did not
     * answer it themselves).
     *
     * @param \Closure(Words): ?string $thingIn a thing of a data type as their language names it, null for a page
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private function toAsker(string $kind, string $page, array $review, string $actor, \Closure $thingIn): array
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
        $words = $this->wordsOf($by);
        $thing = $thingIn($words);
        $site = ['site' => $this->siteName];
        $who = ['name' => self::name((string) ($review['decidedBy'] ?? $actor) ?: $actor)];
        // A page, or a thing of a data type (opened from its form, posts.html#e=…, review.md §4.7).
        $isPage = $thing === null;
        // A thing's title is a field anyone who edits may write: in brackets, said to be of what was asked
        // for, as the editors' notice says it is the writer's (review H). A page's is said as before.
        $title = $words->t($isPage ? 'mail.asked.page' : 'mail.asked.entry', ['title' => $this->titleOf($words, $page, $thing)]);
        $at = $words->t('mail.time', ['time' => $this->time($words, (int) ($review['decidedAt'] ?? ($this->now)()))]);
        if ($kind === 'review-rejected') {
            $subject = $words->t('mail.rejected.subject', $site);
            $lines = [$words->t($isPage ? 'mail.rejected.page' : 'mail.rejected.entry', $site), '', $title, $words->t('mail.rejected.by', $who), $at, '', $words->t($isPage ? 'mail.rejected.page-why' : 'mail.rejected.entry-why')];
        } else {
            $subject = $words->t($isPage ? 'mail.published.page-subject' : 'mail.published.entry-subject', $site);
            $what = ($review['asRequested'] ?? true) === false
                ? ($isPage ? 'mail.published.page-other' : 'mail.published.entry-other')
                : ($isPage ? 'mail.published.page' : 'mail.published.entry');
            $lines = [$words->t($what, $site), '', $title, $words->t('mail.published.by', $who), $at];
        }
        $lines[] = $this->editorUrl . ($isPage ? '/editor/index.html#p=' : '/editor/posts.html#e=') . $page;
        return [[$kind, $by, (string) $address, $page, $subject, $this->body($words, $lines, true)]];
    }

    // A page's title as the list shows it, in brackets, on one line: someone wrote it (as mail.md §4.4 does
    // with labels). A thing of a data type is named by $thing (its type's name and title), the same way.
    private function titleOf(Words $words, string $page, ?string $thing = null): string
    {
        $title = $thing ?? ($this->hasTable('page_meta') ? $this->one('SELECT title FROM page_meta WHERE id = ?', [$page]) : false);
        $title = is_string($title) && trim($title) !== '' ? $title : ($page === 'top' ? $words->t('mail.top-page') : $page);
        $title = MailWords::oneLine($title);
        return MailWords::quoted($words, mb_strlen($title, 'UTF-8') > 100 ? mb_substr($title, 0, 99, 'UTF-8') . '…' : $title);
    }

    // ------------------------------------------------------------ the messages

    /** The words of $name's mail: in their language, whoever sets it off (admin-english.md §4.4). */
    private function wordsOf(string $name): Words
    {
        return Words::in(MailWords::langOf($this->db, $name));
    }

    private function confirmBody(Words $words, string $name, #[\SensitiveParameter] string $code): string
    {
        return $this->body($words, [
            $words->t('mail.confirm.what', ['site' => $this->siteName]),
            '',
            $words->t('mail.confirm.code', ['code' => $code]),
            $words->t('mail.confirm.enter'),
            '',
            $words->t('mail.user', ['name' => $name]),
            $this->editorUrl . '/editor/account.html',
            '',
            $words->t('mail.confirm.ignore'),
        ], false);
    }

    /** To the address of before: $what is the key of what happened to it (changed, or removed). */
    private function changedBody(Words $words, string $what, string $name): string
    {
        return $this->body($words, [
            $words->t($what, ['site' => $this->siteName, 'name' => $name]),
            '',
            $this->timeLine($words),
            '',
            $words->t('mail.not-you'),
            $this->editorUrl . '/editor/account.html',
        ], false);
    }

    private function loginBody(Words $words, string $name, string $agent): string
    {
        return $this->body($words, [
            $words->t('mail.login.what', ['site' => $this->siteName]),
            '',
            $words->t('mail.user', ['name' => $name]),
            $this->timeLine($words),
            $words->t('mail.login.device', ['device' => self::deviceKind($agent, $words)]),
            '',
            $words->t('mail.login.you'),
            $words->t('mail.login.not-you'),
            $words->t('mail.login.step-password'),
            $words->t('mail.login.step-devices'),
            $words->t('mail.login.step-second'),
            $this->editorUrl . '/editor/account.html',
        ], true);
    }

    // The lines, then WebGenEngine's own: automatic, no replies, and where to change the notices.
    private function body(Words $words, array $lines, bool $settings): string
    {
        $lines[] = '';
        $lines[] = $words->t('mail.footer.line');
        $lines[] = $words->t('mail.footer.auto');
        if ($settings) {
            $lines[] = $words->t('mail.footer.settings');
        }
        return implode("\n", $lines) . "\n";
    }

    private function timeLine(Words $words): string
    {
        return $words->t('mail.time', ['time' => $this->time($words, ($this->now)())]);
    }

    private function time(Words $words, int $ms): string
    {
        return MailWords::time($words, $ms, $this->timeZone);
    }

    // A person's name in a notice: the names here are plain, but a front's may not be (review.md §4.4).
    private static function name(string $name): string
    {
        return mb_substr(MailWords::oneLine($name), 0, 64, 'UTF-8');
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
            $mine = (int) $this->one('SELECT COUNT(*) FROM mail_notices WHERE user = ? AND ' . $inClass . ' AND at > ? AND ' . self::COUNTED, [$user, $since]);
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
            $kind === 'confirm', $kind === 'login', $kind === 'security' => $kind,
            default => 'changed',
        };
    }

    /** The kinds of a class, as SQL (the kinds are the code's own words, never someone's). */
    private static function inClass(string $class): string
    {
        return match ($class) {
            'review' => "kind LIKE 'review-%'",
            'confirm', 'login', 'security' => "kind = '{$class}'",
            default => "kind NOT LIKE 'review-%' AND kind NOT IN ('confirm', 'login', 'security')",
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
