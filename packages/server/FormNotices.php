<?php
// Telling people by e-mail that the site's contact forms took messages (docs/design/mail.md §4).
// Admins turn it on in the list of messages (inquiries.html) with one to five addresses; off until
// then. A message is kept first (Forms::keep) and told of after, outside the database's lock, and
// with the entry's Outbox once the visitor has been answered (mail.md §22): a notice that cannot be
// sent never loses the message, nor changes or holds up what the visitor is answered. What could
// not be sent is recorded, and the list says so.
//
// By default a notice says only which form, when and how many, with the way to the list: what was
// typed is someone's personal data, and stays in the editor unless an admin chooses to put it in
// the mail too (the owner decides, mail.md §7). No value typed on the site goes into a header but a
// plain Reply-To, and only then.
//
// At most perHour notices go out in an hour, so a flood of junk does not flood the recipients: past
// it, messages wait, and the next notice (the next message once the hour has room, or cron) tells
// of them together ("12 件届きました").
//
// A notice goes to addresses, which may be no user's: it is written in the language of the user who
// confirmed the address, else in the site's main language (admin-english.md §35.3), never in the
// visitor's nor in the request's. Only what is answered at once to the screen (REFUSALS) is in the
// request's language.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

require_once __DIR__ . '/MailWords.php';
require_once __DIR__ . '/Words.php';

final class FormNotices
{
    /** Recipients at most. */
    public const MAX_RECIPIENTS = 5;
    /** Notices in an hour at most (and tests by the button): mail.md §4.3. */
    private const LIMITS = ['perHour' => 10, 'windowMs' => 3_600_000, 'tests' => 5];
    /** Rows of form_notices kept: what the list marks needs; older ones are let go. */
    private const KEEP = 1000;
    /** A notice left "sending" this long was cut off before it was settled (the request ended). */
    private const STUCK_MS = 120_000;
    /** The longest a field's value is shown in a notice, in characters (forms take 4,000 at most). */
    private const VALUE_MAX = 4000;

    /** Why a change is refused, or a mail not sent, in the request's language (answered at once). */
    private const REFUSALS = [
        'too-many' => 'notices.form.too-many',
        'invalid-address' => 'notices.form.invalid',
        'address-twice' => 'notices.form.twice',
        'no-recipients' => 'notices.form.no-recipients',
        'notify-changed' => 'notices.form.changed',
        // The plain words first; for the server's administrator, after them, the setting （設定名: …）
        // or what PHP says （詳細: …） (wording.md, after §3.5). The four "no-…" are the editor's
        // NOT_READY (inquiries-core.mjs) as well.
        'mail-failed' => 'notices.form.mail-failed',
        'test-limit' => 'notices.form.test-limit',
        'no-from' => 'notices.form.no-from',
        'no-mail-function' => 'notices.form.no-function',
        'no-sendmail' => 'notices.form.no-sendmail',
        'no-sendmail-program' => 'notices.form.no-program',
        // Through SMTP (mail.md §16.4): this server cannot speak it, or the SMTP server did not take the message.
        'smtp-no-tls' => 'notices.form.smtp-no-tls',
        'smtp-no-socket' => 'notices.form.smtp-no-socket',
        'smtp-connect' => 'notices.form.smtp-connect',
        'smtp-no-starttls' => 'notices.form.smtp-no-starttls',
        'smtp-tls' => 'notices.form.smtp-tls',
        'smtp-auth' => 'notices.form.smtp-auth',
        'smtp-rejected' => 'notices.form.smtp-rejected',
        'smtp-timeout' => 'notices.form.smtp-timeout',
        'smtp-protocol' => 'notices.form.smtp-protocol',
        'smtp-message' => 'notices.form.smtp-message',
    ];

    /** @var array{perHour: int, windowMs: int, tests: int} */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;
    /** @var (\Closure(string): ?string)|null people() */
    private ?\Closure $langAt = null;

    /**
     * @param string $siteName in the subject, so that people who look after several sites tell them apart
     * @param string $listUrl the editor's list of messages (https://cms.example.com/editor/inquiries.html)
     * @param string $timeZone the site's (Schedules), for the times a notice says
     * @param Outbox|null $outbox where a message's notice waits for the visitor's answer to be out (the
     *     entry's); null: sent at once. The test and cron send at once either way.
     * @param string|null $siteLang the site's main language, for the addresses no user has confirmed;
     *     null (a site of one language not said), or one WGE has no words in: Japanese
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Mail $mail,
        private readonly string $siteName,
        private readonly string $listUrl,
        private readonly string $timeZone = 'Asia/Tokyo',
        ?\Closure $now = null,
        array $limits = [],
        private readonly ?Outbox $outbox = null,
        private readonly ?string $siteLang = null,
    ) {
        $this->limits = $limits + self::LIMITS;
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * Who knows the users' addresses (Notices::langAt, by the entry): $langAt answers the language of
     * the user who confirmed an address, or null. Given after this is made, and not looked up here:
     * the people may be in another database than the site's (a site of several editions keeps them in
     * the first one's, standalone-editions.md §2.4).
     *
     * @param \Closure(string): ?string $langAt
     */
    public function people(\Closure $langAt): void
    {
        $this->langAt = $langAt;
    }

    /**
     * The settings: on or off, the recipients, whether the notice has what was typed, and the newest
     * message when it was turned on (it tells of the ones after only). Off and empty until an admin saves.
     *
     * @return array{on: bool, to: list<string>, content: bool, since: int}
     */
    public function settings(): array
    {
        $row = $this->hasTable('form_notify') ? $this->db->query('SELECT enabled, recipients, content, since FROM form_notify WHERE id = 1')->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            return ['on' => false, 'to' => [], 'content' => false, 'since' => 0];
        }
        $to = json_decode((string) $row['recipients'], true);
        return [
            'on' => (int) $row['enabled'] === 1,
            'to' => is_array($to) ? array_values(array_filter($to, is_string(...))) : [],
            'content' => (int) $row['content'] === 1,
            'since' => (int) $row['since'],
        ];
    }

    // ------------------------------------------------------------ the editor's ways (admins only, Standalone::ROUTES)

    /**
     * GET /api/inquiries/notify (the settings with their hash, whether this server can send, the last
     * notice), POST /api/inquiries/notify ({"on", "to", "content"}, and "expectedHash": the hash read,
     * so that a change made meanwhile is not written over), POST /api/inquiries/notify/add ({"to"}: the
     * addresses added to the recipients as they are when it is written, nothing else changed: the
     * import of Contact Form 7's forms, wp-plugin-data.md §2.13) and POST /api/inquiries/notify/test
     * ({"to"}: the addresses on the screen, saved or not).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function manage(string $method, string $target, ?array $input): array
    {
        if ($method === 'GET' && $target === '/api/inquiries/notify') {
            return [200, ['ok' => true] + $this->shown()];
        }
        if ($method === 'POST' && $target === '/api/inquiries/notify') {
            return $this->save($input ?? []);
        }
        if ($method === 'POST' && $target === '/api/inquiries/notify/add') {
            return $this->add($input ?? []);
        }
        if ($method === 'POST' && $target === '/api/inquiries/notify/test') {
            return $this->test($input ?? []);
        }
        return [405, ['ok' => false, 'reason' => 'method']];
    }

    /** @return array<string, mixed> */
    private function shown(): array
    {
        $s = $this->settings();
        return ['on' => $s['on'], 'to' => $s['to'], 'content' => $s['content'], 'hash' => self::hashOf($s), 'mail' => $this->mail->state(), 'perHour' => $this->limits['perHour'], 'last' => $this->last()];
    }

    /** The settings' hash (what GET gives and a save is checked against): on, the recipients, content. */
    private static function hashOf(array $s): string
    {
        return hash('sha256', json_encode([$s['on'], $s['to'], $s['content']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function save(array $input): array
    {
        $on = $input['on'] ?? null;
        $content = $input['content'] ?? null;
        $to = $input['to'] ?? null;
        if (!is_bool($on) || !is_bool($content) || !is_array($to) || !array_is_list($to) || array_diff(array_keys($input), ['on', 'to', 'content', 'expectedHash']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        // The hash read (the settings' screen): optional; a hash when it is given.
        $expected = $input['expectedHash'] ?? null;
        if (array_key_exists('expectedHash', $input) && !(is_string($expected) && preg_match('/^[0-9a-f]{64}$/D', $expected) === 1)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $problem = self::recipientsProblem($to, $on);
        if ($problem !== null) {
            return [422, ['ok' => false, 'reason' => 'notify-invalid'] + $problem];
        }
        $this->makeSettings();
        // Read, checked and written at once: an addition (or another admin's save) is not lost between.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $before = $this->settings();
            if ($expected !== null && $expected !== self::hashOf($before)) {
                $this->db->exec('ROLLBACK');
                return [409, ['ok' => false, 'reason' => 'notify-changed', 'hash' => self::hashOf($before), 'message' => Words::say(self::REFUSALS['notify-changed'])]];
            }
            // Turned on: from the messages that come after (not every message kept so far, at once).
            $since = $on && !$before['on'] ? $this->newest() : $before['since'];
            $this->write($on, $to, $content, $since);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return [200, ['ok' => true] + $this->shown()];
    }

    /**
     * POST /api/inquiries/notify/add ({"to"}): the addresses added after the recipients as they are when
     * it is written (one there, letter case aside, not again), on and content as they are; the
     * recipients checked as a save checks them. The import of Contact Form 7's forms (wp-plugin-data.md
     * §2.13; the review of D2c, low-1): it never writes the settings it read before over a change made
     * meanwhile. Answers the settings and `added` (those added).
     */
    private function add(array $input): array
    {
        $to = $input['to'] ?? null;
        if (!is_array($to) || !array_is_list($to) || $to === [] || array_diff(array_keys($input), ['to']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        foreach ($to as $address) {
            $problem = self::recipientsProblem([$address], false);
            if ($problem !== null) {
                return [422, ['ok' => false, 'reason' => 'notify-invalid'] + $problem];
            }
        }
        $this->makeSettings();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $before = $this->settings();
            $all = $before['to'];
            $seen = array_fill_keys(array_map(strtolower(...), $all), true);
            $added = [];
            foreach ($to as $address) {
                if (!isset($seen[strtolower($address)])) {
                    $seen[strtolower($address)] = true;
                    $all[] = $address;
                    $added[] = $address;
                }
            }
            $problem = self::recipientsProblem($all, $before['on']);
            if ($problem !== null) {
                $this->db->exec('ROLLBACK');
                return [422, ['ok' => false, 'reason' => 'notify-invalid'] + $problem];
            }
            if ($added !== []) {
                $this->write($before['on'], $all, $before['content'], $before['since']);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return [200, ['ok' => true, 'added' => $added] + $this->shown()];
    }

    private function makeSettings(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS form_notify (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            enabled INTEGER NOT NULL,
            recipients TEXT NOT NULL,
            content INTEGER NOT NULL,
            since INTEGER NOT NULL,
            changed_at INTEGER NOT NULL
        )');
    }

    private function write(bool $on, array $to, bool $content, int $since): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO form_notify (id, enabled, recipients, content, since, changed_at) VALUES (1, ?, ?, ?, ?, ?)')
            ->execute([$on ? 1 : 0, json_encode($to, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $content ? 1 : 0, $since, ($this->now)()]);
    }

    /**
     * Why these recipients are not taken, or null: five at most, each a plain address, none twice
     * (letter case aside), and one at least when the notices are on.
     *
     * @return array{problem: string, message: string, address?: string}|null
     */
    public static function recipientsProblem(array $to, bool $on): ?array
    {
        if (count($to) > self::MAX_RECIPIENTS) {
            return ['problem' => 'too-many', 'message' => Words::say(self::REFUSALS['too-many'], ['limit' => self::MAX_RECIPIENTS])];
        }
        $seen = [];
        foreach ($to as $address) {
            if (!is_string($address) || !Mail::validAddress($address)) {
                $shown = is_string($address) ? mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $address), 0, 80, 'UTF-8') : '';
                return ['problem' => 'invalid-address', 'message' => Words::say(self::REFUSALS['invalid-address'], ['address' => $shown]), 'address' => $shown];
            }
            if (isset($seen[strtolower($address)])) {
                return ['problem' => 'address-twice', 'message' => Words::say(self::REFUSALS['address-twice'], ['address' => $address]), 'address' => $address];
            }
            $seen[strtolower($address)] = true;
        }
        if ($on && $to === []) {
            return ['problem' => 'no-recipients', 'message' => Words::say(self::REFUSALS['no-recipients'])];
        }
        return null;
    }

    // "試しに送る": a short message to the addresses on the screen, so an admin sees one arrive
    // (or not: in the junk folder, or never) before turning the notices on. A few an hour.
    private function test(array $input): array
    {
        $to = $input['to'] ?? $this->settings()['to'];
        if (!is_array($to) || !array_is_list($to) || array_diff(array_keys($input), ['to']) !== []) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $problem = self::recipientsProblem($to, true);
        if ($problem !== null) {
            return [422, ['ok' => false, 'reason' => 'notify-invalid'] + $problem];
        }
        $state = $this->mail->state();
        if (!$state['ready']) {
            return [409, ['ok' => false, 'reason' => 'mail-not-ready', 'why' => $state['reason'], 'message' => Words::say(self::REFUSALS[$state['reason']] ?? self::REFUSALS['no-sendmail'])]];
        }
        $this->makeNotices();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $this->one('SELECT COUNT(*) FROM form_notices WHERE test = 1 AND at > ?', [$now - $this->limits['windowMs']]) >= $this->limits['tests']) {
                $this->db->exec('ROLLBACK');
                return [429, ['ok' => false, 'reason' => 'test-limit', 'message' => Words::say(self::REFUSALS['test-limit'], ['limit' => $this->limits['tests']])]];
            }
            $this->db->prepare('INSERT INTO form_notices (at, test, first, last, count, ok, error) VALUES (?, 1, 0, 0, 0, NULL, NULL)')->execute([$now]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        try {
            $result = $this->sendEach($to, fn (Words $words): array => [$words->t('mail-forms.test.subject', ['site' => $this->siteName]), $this->testBody($words), []]);
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->settle($id, $result);
        if ($result !== true) {
            // Through SMTP, why it did not go (mail.md §16.4); else as it always was.
            $smtp = is_string($result) && str_starts_with($result, 'smtp-') && isset(self::REFUSALS[$result]);
            return [409, ['ok' => false, 'reason' => 'mail-failed', 'message' => Words::say(self::REFUSALS[$smtp ? $result : 'mail-failed'])] + ($smtp ? ['why' => $result] : [])];
        }
        return [200, ['ok' => true, 'to' => $to, 'from' => $state['from']]];
    }

    // ------------------------------------------------------------ telling of messages

    /**
     * After a message is kept (its write committed): a notice of it, and of any that waited, unless
     * the hour's notices are used up (then it waits too). Never throws: the message is kept whatever
     * becomes of its notice, and the visitor's answer is the same. With an Outbox, all of it (which
     * messages, the record, the mail) once the visitor is answered: if PHP is stopped before, no row
     * claims the message, and the next notice or cron tells of it (mail.md §22.2).
     */
    public function afterKept(): void
    {
        if ($this->outbox === null) {
            $this->tell();
        } else {
            $this->outbox->add($this->tell(...));
        }
    }

    /**
     * The notice of the messages not told of yet, at once (what afterKept puts in the Outbox; a
     * form's rules call it from theirs, FormRules.php). Never throws.
     */
    public function tell(): void
    {
        try {
            $this->notify();
        } catch (\Throwable) {
            // A fixed line: nothing of the message, nor of the recipients (forms.md §3.3).
            error_log('wge: a contact form notice could not be sent');
        }
    }

    /**
     * The message $id told of in a rule's words, in place of the built-in notice (FormRules.php,
     * nocode-plugins.md §5.2): to the same recipients, counted in the same hour, with what was typed
     * only when the settings say so (then only the fields the rule names). Sent even while the
     * built-in notices are off, where there are recipients.
     *
     * While they are on, the notices keep telling of the messages in order, as notify(): the messages
     * before $id not told of yet are told of with it, in one notice of several (never what was typed,
     * §4.3), and not in the rule's words; past the hour's limit, it waits as any message does. While
     * off, a notice past the limit is not sent (nothing tells of it later).
     *
     * @param array{label: string, subject: string, fields: list<string>|null, made: list<string>, plugin?: string} $mail plugin: the name of the plugin whose rule it is
     * @return array{0: string, 1: string|null} [ok|failed|skipped, why]
     */
    public function tellRule(int $id, array $mail): array
    {
        $s = $this->settings();
        if ($s['to'] === []) {
            return ['failed', 'no-recipients'];
        }
        if (!$this->hasTable('form_messages')) {
            return ['failed', 'no-message'];
        }
        $this->makeNotices();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $sent = (int) $this->one('SELECT COUNT(*) FROM form_notices WHERE test = 0 AND at > ?', [$now - $this->limits['windowMs']]);
            $from = $id - 1;
            if ($s['on']) {
                $from = max($s['since'], (int) $this->one('SELECT COALESCE(MAX(last), 0) FROM form_notices WHERE test = 0'));
                if ($id <= $from) {
                    // Told of already, with others.
                    $this->db->exec('ROLLBACK');
                    return ['skipped', 'together'];
                }
                if ($sent >= $this->limits['perHour']) {
                    $this->db->exec('ROLLBACK');
                    return ['skipped', 'held'];
                }
                $count = (int) $this->one('SELECT COUNT(*) FROM form_messages WHERE id > ? AND id <= ?', [$from, $id]);
            } elseif ($sent >= $this->limits['perHour']) {
                $this->db->exec('ROLLBACK');
                return ['failed', 'limit'];
            } else {
                $count = (int) $this->one('SELECT COUNT(*) FROM form_messages WHERE id = ?', [$id]);
            }
            if ($count === 0) {
                // Deleted from the list before its notice: nothing to tell of.
                $this->db->exec('ROLLBACK');
                return ['skipped', 'gone'];
            }
            $alone = $count === 1 && (int) $this->one('SELECT COALESCE(MIN(id), 0) FROM form_messages WHERE id > ? AND id <= ?', [$from, $id]) === $id;
            $this->db->prepare('INSERT INTO form_notices (at, test, first, last, count, ok, error) VALUES (?, 0, ?, ?, ?, NULL, NULL)')
                ->execute([$now, $from + 1, $id, $count]);
            $row = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        try {
            $last = $sent + 1 >= $this->limits['perHour'];
            $result = $this->sendEach($s['to'], fn (Words $words): array => $alone ? $this->composeRule($words, $s, $id, $mail, $last) : $this->compose($words, $s, $from, $id, $count, $last));
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->settle($row, $result);
        $this->trim();
        if (!$alone) {
            return ['skipped', 'together'];
        }
        return $result === true ? ['ok', null] : ['failed', $result];
    }

    /**
     * What a rule's notice would be now, for the rules' test (nothing sent): the settings, how many
     * notices the hour has had, how many messages wait to be told of, and the subject's beginning (in
     * the first recipient's language, or the site's with none).
     *
     * @return array{on: bool, to: list<string>, content: bool, perHour: int, ready: bool, used: int, waiting: int, prefix: string}
     */
    public function preview(): array
    {
        $s = $this->settings();
        $tables = $this->hasTable('form_notices');
        $used = $tables ? (int) $this->one('SELECT COUNT(*) FROM form_notices WHERE test = 0 AND at > ?', [($this->now)() - $this->limits['windowMs']]) : 0;
        $from = max($s['since'], $tables ? (int) $this->one('SELECT COALESCE(MAX(last), 0) FROM form_notices WHERE test = 0') : 0);
        $waiting = $s['on'] && $this->hasTable('form_messages') ? (int) $this->one('SELECT COUNT(*) FROM form_messages WHERE id > ?', [$from]) : 0;
        return ['on' => $s['on'], 'to' => $s['to'], 'content' => $s['content'], 'perHour' => $this->limits['perHour'], 'ready' => $this->mail->state()['ready'], 'used' => $used, 'waiting' => $waiting, 'prefix' => $this->subject(Words::in($this->langOf($s['to'][0] ?? '')), '')];
    }

    /**
     * What cron does every five minutes (operations.md §1): the messages that waited for the hour's
     * notices, told of together once there is room. Nothing when none waits.
     *
     * @return array{notices?: string, errors?: list<string>}
     */
    public function cronStep(): array
    {
        try {
            $done = $this->notify();
        } catch (\Throwable) {
            return ['errors' => ['notices: a contact form notice could not be sent']];
        }
        return $done === null ? [] : ['notices' => $done];
    }

    /**
     * Sends one notice of the messages not told of yet: "sent", "failed", or null when there is
     * none to send, or the hour's are used up. The messages a notice is for, and whether it may go,
     * are settled under one write lock, so two messages at once make one notice; the mail is
     * handed over after the lock, and its result written then.
     */
    private function notify(): ?string
    {
        $s = $this->settings();
        if (!$s['on'] || $s['to'] === [] || !$this->hasTable('form_messages')) {
            return null;
        }
        $this->makeNotices();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $from = max($s['since'], (int) $this->one('SELECT COALESCE(MAX(last), 0) FROM form_notices WHERE test = 0'));
            $newest = $this->newest();
            $count = (int) $this->one('SELECT COUNT(*) FROM form_messages WHERE id > ? AND id <= ?', [$from, $newest]);
            $sent = (int) $this->one('SELECT COUNT(*) FROM form_notices WHERE test = 0 AND at > ?', [$now - $this->limits['windowMs']]);
            if ($count === 0 || $sent >= $this->limits['perHour']) {
                $this->db->exec('ROLLBACK');
                return null;
            }
            $this->db->prepare('INSERT INTO form_notices (at, test, first, last, count, ok, error) VALUES (?, 0, ?, ?, ?, NULL, NULL)')
                ->execute([$now, $from + 1, $newest, $count]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        try {
            $last = $sent + 1 >= $this->limits['perHour'];
            $result = $this->sendEach($s['to'], fn (Words $words): array => $this->compose($words, $s, $from, $newest, $count, $last));
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->settle($id, $result);
        $this->trim();
        return $result === true ? 'sent' : 'failed';
    }

    /**
     * One notice handed to the mail for $to, in the language of each: one message to all of them when
     * theirs is the same, as it always was, else one to those of each language (each in the order of
     * $to). They count as one notice (its row, the hour's limit). $write composes the subject, the body
     * and the extra headers in the words it is given: all of them before any is handed over, so that
     * what is told of deleted meanwhile takes no one's from them. True when every message was taken,
     * else why the first that was not; a server that does not answer, or takes no one's sign-in, is not
     * tried again for the next.
     *
     * @param list<string> $to
     * @param \Closure(Words): array{0: string, 1: string, 2: array{Reply-To?: string}} $write
     */
    private function sendEach(array $to, \Closure $write): true|string
    {
        $groups = [];
        foreach ($to as $address) {
            $groups[$this->langOf($address)][] = $address;
        }
        $written = [];
        foreach (array_keys($groups) as $lang) {
            $written[$lang] = $write(Words::in($lang));
        }
        $failed = null;
        foreach ($groups as $lang => $addresses) {
            [$subject, $body, $extra] = $written[$lang];
            $result = $this->mail->send($addresses, $subject, $body, $extra);
            $failed ??= $result === true ? null : $result;
            if (in_array($result, ['smtp-timeout', 'smtp-connect', 'smtp-no-starttls', 'smtp-tls', 'smtp-auth'], true)) {
                break;
            }
        }
        return $failed ?? true;
    }

    /**
     * The language of a notice to $address: the user's who confirmed it, else the site's main one, else
     * Japanese. Who has it not known now (their database not answering): the site's, never no notice.
     */
    private function langOf(string $address): string
    {
        $known = null;
        try {
            $known = $this->langAt === null || $address === '' ? null : ($this->langAt)($address);
        } catch (\Throwable) {
            error_log('wge: the language of a contact form notice could not be read');
        }
        return Words::langOf($known) ?? Words::langOf($this->siteLang) ?? 'ja';
    }

    private function settle(int $id, true|string $result): void
    {
        $this->db->prepare('UPDATE form_notices SET ok = ?, error = ? WHERE id = ?')->execute([$result === true ? 1 : 0, $result === true ? null : $result, $id]);
    }

    // The newest KEEP notices are kept. MAX(id) is read in a table of its own: MySQL deletes from no
    // table its subquery reads (docs/design/mysql.md §1.3).
    private function trim(): void
    {
        $this->db->exec('DELETE FROM form_notices WHERE id <= (SELECT m FROM (SELECT MAX(id) - ' . self::KEEP . ' AS m FROM form_notices) AS x)');
    }

    /**
     * The subject, the body and the extra header (Reply-To), in $words, of a notice of the messages after
     * $from up to $newest. One message: which form and when, and what was typed when the settings say so.
     * More (they waited): how many, for each form, and the first and last times; never what was typed.
     *
     * @return array{0: string, 1: string, 2: array{Reply-To?: string}}
     */
    private function compose(Words $words, array $s, int $from, int $newest, int $count, bool $lastOfHour): array
    {
        $site = ['site' => $this->siteName];
        $lines = [];
        $extra = [];
        if ($count === 1) {
            $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id > ? AND m.id <= ? LIMIT 1');
            $q->execute([$from, $newest]);
            $m = $q->fetch(PDO::FETCH_ASSOC);
            $lines[] = $words->t('mail-forms.new.what', $site);
            $lines[] = '';
            $lines[] = $words->t('mail-forms.new.at', ['time' => $this->time($words, (int) $m['at'])]);
            $lines[] = $words->t('mail-forms.new.form', self::where($words, $m));
            $link = $this->listUrl . '#i=' . (int) $m['id'];
            if ($s['content']) {
                $fields = json_decode((string) $m['fields'], true);
                $lines = [...$lines, ...self::content($words, is_array($fields) ? $fields : [], $extra)];
            }
            $lines[] = '';
            $lines[] = $words->t($s['content'] ? 'mail-forms.list.also' : 'mail-forms.list.open');
            $lines[] = $link;
            $subject = $words->t('mail-forms.new.subject', $site);
        } else {
            // MAX(t.title): a page has one title at most, and MySQL takes no column outside the
            // GROUP BY (ONLY_FULL_GROUP_BY, docs/design/mysql.md §1.3).
            $q = $this->db->prepare('SELECT m.page, m.form, MAX(t.title) AS title, COUNT(*) AS n, MIN(m.at) AS first, MAX(m.at) AS last FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page
                WHERE m.id > ? AND m.id <= ? GROUP BY m.page, m.form ORDER BY MIN(m.id)');
            $q->execute([$from, $newest]);
            $groups = $q->fetchAll(PDO::FETCH_ASSOC);
            $lines[] = $words->t('mail-forms.several.what', $site + ['count' => $count]);
            $lines[] = '';
            $lines[] = $words->t('mail-forms.several.oldest', ['time' => $this->time($words, (int) min(array_column($groups, 'first')))]);
            $lines[] = $words->t('mail-forms.several.newest', ['time' => $this->time($words, (int) max(array_column($groups, 'last')))]);
            $lines[] = $words->t('mail-forms.several.by-form');
            foreach ($groups as $g) {
                $lines[] = $words->t('mail-forms.several.form', self::where($words, $g) + ['count' => (int) $g['n']]);
            }
            $lines[] = '';
            $lines[] = $words->t('mail-forms.several.why', ['limit' => $this->limits['perHour']]);
            $lines[] = '';
            $lines[] = $words->t('mail-forms.list.open');
            $lines[] = $this->listUrl;
            $subject = $words->t('mail-forms.several.subject', $site + ['count' => $count]);
        }
        if ($lastOfHour) {
            $lines[] = '';
            $lines[] = $words->t('mail-forms.limit.on', ['limit' => $this->limits['perHour']]);
        }
        return [$subject, self::body($words, $lines, $extra, 'mail-forms.footer.settings'), $extra];
    }

    /**
     * The notice of the one message $id in a rule's words: the rule's subject, and in $words which rule,
     * which form and when, the drafts its rules made, and, when the settings say so, the fields the rule names
     * (all of them when it names none). Reply-To as compose() makes it, from those fields only.
     *
     * @return array{0: string, 1: string, 2: array{Reply-To?: string}}
     */
    private function composeRule(Words $words, array $s, int $id, array $mail, bool $lastOfHour): array
    {
        $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id = ?');
        $q->execute([$id]);
        $m = $q->fetch(PDO::FETCH_ASSOC);
        $extra = [];
        $rule = ['rule' => self::named($words, $mail['label'])];
        $lines = [
            $words->t('mail-forms.new.what', ['site' => $this->siteName]),
            // A plugin's rule says whose it is (nocode-plugins.md §5.9).
            isset($mail['plugin']) ? $words->t('mail-forms.rule.plugin-why', $rule + ['plugin' => self::named($words, $mail['plugin'])]) : $words->t('mail-forms.rule.why', $rule),
            '',
            $words->t('mail-forms.new.at', ['time' => $this->time($words, (int) $m['at'])]),
            $words->t('mail-forms.new.form', self::where($words, $m)),
        ];
        foreach ($mail['made'] as $label) {
            $lines[] = $words->t('mail-forms.rule.made', ['label' => self::named($words, $label)]);
        }
        $shown = [];
        if ($s['content']) {
            $fields = json_decode((string) $m['fields'], true);
            $names = $mail['fields'];
            $shown = array_values(array_filter(is_array($fields) ? $fields : [], static fn (mixed $f): bool => is_array($f) && ($names === null || in_array($f['name'] ?? null, $names, true))));
        }
        if ($shown !== []) {
            $lines = [...$lines, ...self::content($words, $shown, $extra)];
        }
        $lines[] = '';
        $lines[] = $words->t($shown !== [] ? 'mail-forms.list.also' : 'mail-forms.list.open');
        $lines[] = $this->listUrl . '#i=' . (int) $m['id'];
        if ($lastOfHour) {
            $lines[] = '';
            $lines[] = $words->t($s['on'] ? 'mail-forms.limit.on' : 'mail-forms.limit.off', ['limit' => $this->limits['perHour']]);
        }
        // A plugin's rule is not changed on the rules' screen: it is turned off there one by one (A9), or stops
        // with its plugin (nocode-plugins.md §5.9).
        $settings = isset($mail['plugin']) ? 'mail-forms.footer.plugin' : 'mail-forms.footer.rule';
        return [$this->subject($words, MailWords::oneLine($mail['subject'])), self::body($words, $lines, $extra, $settings), $extra];
    }

    /**
     * What was typed, between two lines that say so (where it ends, what follows is WebGenEngine's
     * again), and the Reply-To it gives, put in $extra.
     *
     * @param array{Reply-To?: string} $extra
     * @return list<string>
     */
    private static function content(Words $words, array $fields, array &$extra): array
    {
        $lines = ['', $words->t('mail-forms.content.start')];
        foreach ($fields as $f) {
            $lines = [...$lines, ...self::field($f, $words)];
        }
        $lines[] = $words->t('mail-forms.content.end');
        $reply = self::replyTo($fields);
        if ($reply !== null) {
            $extra['Reply-To'] = $reply;
        }
        return $lines;
    }

    // The lines, then WebGenEngine's own: automatic, whom a reply goes to if anyone, and where to change
    // the notices ($settings, a key).
    private static function body(Words $words, array $lines, array $extra, string $settings): string
    {
        return implode("\n", [
            ...$lines,
            '',
            $words->t('mail.footer.line'),
            isset($extra['Reply-To']) ? $words->t('mail-forms.footer.reply', ['address' => $extra['Reply-To']]) : $words->t('mail.footer.auto'),
            $words->t($settings),
        ]) . "\n";
    }

    private function testBody(Words $words): string
    {
        return implode("\n", [
            $words->t('mail-forms.test.what'),
            '',
            $words->t('mail-forms.test.arrived', ['site' => $this->siteName]),
            '',
            $words->t('mail-forms.test.from', ['address' => (string) $this->mail->from()]),
            $words->t('mail-forms.test.list', ['url' => $this->listUrl]),
            '',
            $words->t('mail-forms.test.spam'),
            '',
            $words->t('mail.footer.line'),
            $words->t('mail.footer.auto'),
        ]) . "\n";
    }

    private function subject(Words $words, string $what): string
    {
        return $words->t('mail.subject', ['site' => $this->siteName, 'subject' => $what]);
    }

    private function time(Words $words, int $ms): string
    {
        return MailWords::time($words, $ms, $this->timeZone);
    }

    /**
     * Which form, as the list of messages says it (Forms::shown): what fills "{form}" and "{page}".
     *
     * @return array{page: string, form: string}
     */
    private static function where(Words $words, array $m): array
    {
        $page = (string) $m['page'];
        return ['page' => self::named($words, $m['title'] !== null ? (string) $m['title'] : ($page === 'top' ? $words->t('mail.top-page') : $page)), 'form' => MailWords::oneLine((string) $m['form'])];
    }

    /**
     * A name the staff gave (a page's, a rule's), for a sentence that quotes it. In English the marks
     * in it become those within a quotation (wording-en.md §1); in Japanese it goes as it always went
     * here, its own 「」 left.
     */
    private static function named(Words $words, string $name): string
    {
        return $words->lang() === 'ja' ? MailWords::oneLine($name) : MailWords::within($words, $name);
    }

    /**
     * In $words, or in Japanese without them.
     *
     * @return list<string> a field as lines: "label：value", a multi-line value below its label, indented
     */
    private static function field(mixed $f, ?Words $words = null): array
    {
        if (!is_array($f)) {
            return [];
        }
        $words ??= Words::in('ja');
        $label = ['label' => MailWords::oneLine((string) ($f['label'] ?? $f['name'] ?? ''))];
        $value = (string) ($f['value'] ?? '');
        if (($f['type'] ?? '') === 'checkbox') {
            return [$words->t($value === 'on' ? 'mail-forms.field.checked' : 'mail-forms.field.unchecked', $label)];
        }
        if ($value === '') {
            return [$words->t('mail-forms.field.empty', $label)];
        }
        // A group of check boxes keeps the choices checked one to a line: on one line here (forms.md §2.2).
        if (($f['type'] ?? '') === 'checkboxes') {
            $value = implode($words->t('mail-forms.field.separator'), explode("\n", $value));
        }
        if (mb_strlen($value, 'UTF-8') > self::VALUE_MAX) {
            $value = mb_substr($value, 0, self::VALUE_MAX, 'UTF-8') . '…';
        }
        if (($f['type'] ?? '') !== 'textarea') {
            return [$words->t('mail-forms.field.text', $label + ['value' => MailWords::oneLine($value)])];
        }
        // Each line of a long answer below its label, indented: whatever else a mail program may take
        // for the end of a line starts an indented line too.
        $value = (string) preg_replace('/\r\n?|[\x0b\x0c\x{85}\x{2028}\x{2029}]/u', "\n", mb_scrub($value, 'UTF-8'));
        return [$words->t('mail-forms.field.lines', $label), ...array_map(static fn (string $l): string => '  ' . MailWords::oneLine($l), explode("\n", $value))];
    }

    /** The first e-mail field's value, when it is plain enough to be a header (Mail::validAddress). */
    private static function replyTo(array $fields): ?string
    {
        foreach ($fields as $f) {
            if (is_array($f) && ($f['type'] ?? '') === 'email' && is_string($f['value'] ?? null) && $f['value'] !== '') {
                return Mail::validAddress($f['value']) ? $f['value'] : null;
            }
        }
        return null;
    }

    // ------------------------------------------------------------ what the list of messages says

    /**
     * For the list (GET /api/inquiries): whether notices are on and have what was typed, and, while
     * on, the last notice when it could not be sent (time and why). No addresses: editors see the list too.
     *
     * @return array{on: bool, content: bool, failed: array{at: int, reason: string}|null}
     */
    public function summary(): array
    {
        $s = $this->settings();
        $last = $this->last();
        return ['on' => $s['on'], 'content' => $s['content'], 'failed' => $s['on'] && $last !== null && $last['state'] === 'failed' ? ['at' => $last['at'], 'reason' => $last['reason']] : null];
    }

    /**
     * Each message's notice, by its number: "sent", "failed", "sending", or "held" (waiting for the
     * hour's notices); none for a message from before the notices were turned on, or while off.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function marks(array $ids): array
    {
        $s = $this->settings();
        $rows = $this->hasTable('form_notices') ? $this->db->query('SELECT first, last, ok, at, error FROM form_notices WHERE test = 0 ORDER BY first')->fetchAll(PDO::FETCH_ASSOC) : [];
        $covered = $rows === [] ? 0 : (int) max(array_column($rows, 'last'));
        $now = ($this->now)();
        $marks = [];
        foreach ($ids as $id) {
            // The notices cover numbers in order, one after the other: the last that starts at or before it.
            [$lo, $hi, $at] = [0, count($rows) - 1, null];
            while ($lo <= $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ((int) $rows[$mid]['first'] <= $id) {
                    $at = $mid;
                    $lo = $mid + 1;
                } else {
                    $hi = $mid - 1;
                }
            }
            if ($at !== null && $id <= (int) $rows[$at]['last']) {
                $marks[$id] = self::stateOf($rows[$at], $now)['state'];
            } elseif ($s['on'] && $id > max($s['since'], $covered)) {
                $marks[$id] = 'held';
            }
        }
        return $marks;
    }

    /** @return array{state: string, reason: string|null} */
    private static function stateOf(array $row, int $now): array
    {
        if ($row['ok'] === null) {
            return $now - (int) $row['at'] > self::STUCK_MS ? ['state' => 'failed', 'reason' => 'stopped'] : ['state' => 'sending', 'reason' => null];
        }
        return (int) $row['ok'] === 1 ? ['state' => 'sent', 'reason' => null] : ['state' => 'failed', 'reason' => (string) $row['error']];
    }

    /** @return array{at: int, count: int, state: string, reason: string|null}|null the last notice of messages */
    private function last(): ?array
    {
        if (!$this->hasTable('form_notices')) {
            return null;
        }
        $row = $this->db->query('SELECT at, count, ok, error FROM form_notices WHERE test = 0 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['at' => (int) $row['at'], 'count' => (int) $row['count']] + self::stateOf($row, ($this->now)());
    }

    // ------------------------------------------------------------ the tables

    // A row a notice (or a test): when, the messages it is for (by number), whether the server's
    // mail took it. Made with the first notice, so a site that never turns them on keeps the database it had.
    private function makeNotices(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS form_notices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            at INTEGER NOT NULL,
            test INTEGER NOT NULL,
            first INTEGER NOT NULL,
            last INTEGER NOT NULL,
            count INTEGER NOT NULL,
            ok INTEGER,
            error TEXT
        )');
    }

    private function newest(): int
    {
        return $this->hasTable('form_messages') ? (int) $this->one('SELECT COALESCE(MAX(id), 0) FROM form_messages') : 0;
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
