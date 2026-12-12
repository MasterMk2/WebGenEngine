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

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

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

    /** Why a change is refused, in the editor's words. */
    private const MESSAGES = [
        'too-many' => '宛先は ' . self::MAX_RECIPIENTS . ' 件までです',
        'invalid-address' => '「%s」は宛先にできません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形にしてください',
        'address-twice' => '「%s」が 2 回入力されています',
        'no-recipients' => '宛先を 1 件以上入力してください',
        'notify-changed' => '通知の設定が、ほかの画面で変更されました。再読み込みしてから保存してください',
        // The plain words first; for the server's administrator, after them, the setting （設定名: …）
        // or what PHP says （詳細: …） (wording.md, after §3.5). The four "no-…" are the editor's
        // NOT_READY (inquiries-core.mjs) as well.
        'mail-failed' => 'サーバーのメール送信機能が、メールを受け付けませんでした。サーバー管理者に、メールを送信できる設定になっているか確認を依頼してください（詳細: PHP の mail 関数が失敗）',
        'test-limit' => '「テストメールを送信」は 1 時間に %d 回までです。しばらくしてから、もう一度押してください',
        'no-from' => 'このサーバーでは、現在メールを送信できません。送信者のアドレスが設定されていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレスの設定を依頼してください（設定名: settings.php の mailFrom）',
        'no-mail-function' => 'このサーバーでは、現在メールを送信できません。サーバーのメール送信機能が無効になっています。サーバー管理者に相談してください（詳細: PHP の mail 関数が無効）',
        'no-sendmail' => 'このサーバーでは、現在メールを送信できません。メール送信プログラムが設定されていません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
        'no-sendmail-program' => 'このサーバーでは、現在メールを送信できません。メール送信プログラムが見つかりません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
        // Through SMTP (mail.md §16.4): this server cannot speak it, or the SMTP server did not take the message.
        'smtp-no-tls' => 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への送信に必要なサーバーの機能がありません。サーバー管理者に相談してください（詳細: PHP の openssl 拡張が無い）',
        'smtp-no-socket' => 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への接続が、このサーバーで無効になっています。サーバー管理者に相談してください（詳細: PHP の stream_socket_client が無効）',
        'smtp-connect' => '外部のメールサーバー（SMTP）に接続できませんでした。サーバー管理者に、ホスト名とポートの確認を依頼してください（設定名: settings.php の smtp）',
        'smtp-no-starttls' => '外部のメールサーバー（SMTP）が暗号化に対応していません。サーバー管理者に、暗号化の方式とポートの確認を依頼してください（設定名: settings.php の smtp の security と port）',
        'smtp-tls' => '外部のメールサーバー（SMTP）との暗号化に失敗しました。サーバーの証明書を確認できません。サーバー管理者に、ホスト名が証明書の名前と合っているか確認を依頼してください（設定名: settings.php の smtp の host）',
        'smtp-auth' => '外部のメールサーバー（SMTP）の認証に失敗しました。サーバー管理者に、ユーザー名とパスワードの確認を依頼してください（設定名: settings.php の smtp の user と password）',
        'smtp-rejected' => '外部のメールサーバー（SMTP）が、メールを受け付けませんでした（送信者か宛先のアドレスが断られました）。サーバー管理者に相談してください',
        'smtp-timeout' => '外部のメールサーバー（SMTP）から応答がありませんでした。しばらくしてからもう一度試し、続くときはサーバー管理者に相談してください',
        'smtp-protocol' => '外部のメールサーバー（SMTP）との通信が途中で切れました。続くときはサーバー管理者に相談してください',
        'smtp-message' => 'メールの形式が正しくないため、送信できませんでした',
    ];

    /** @var array{perHour: int, windowMs: int, tests: int} */
    private readonly array $limits;
    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param string $siteName in the subject, so that people who look after several sites tell them apart
     * @param string $listUrl the editor's list of messages (https://cms.example.com/editor/inquiries.html)
     * @param string $timeZone the site's (Schedules), for the times a notice says
     * @param Outbox|null $outbox where a message's notice waits for the visitor's answer to be out (the
     *     entry's); null: sent at once. The test and cron send at once either way.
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
    ) {
        $this->limits = $limits + self::LIMITS;
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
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
                return [409, ['ok' => false, 'reason' => 'notify-changed', 'hash' => self::hashOf($before), 'message' => self::MESSAGES['notify-changed']]];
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
            return ['problem' => 'too-many', 'message' => self::MESSAGES['too-many']];
        }
        $seen = [];
        foreach ($to as $address) {
            if (!is_string($address) || !Mail::validAddress($address)) {
                $shown = is_string($address) ? mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $address), 0, 80, 'UTF-8') : '';
                return ['problem' => 'invalid-address', 'message' => sprintf(self::MESSAGES['invalid-address'], $shown), 'address' => $shown];
            }
            if (isset($seen[strtolower($address)])) {
                return ['problem' => 'address-twice', 'message' => sprintf(self::MESSAGES['address-twice'], $address), 'address' => $address];
            }
            $seen[strtolower($address)] = true;
        }
        if ($on && $to === []) {
            return ['problem' => 'no-recipients', 'message' => self::MESSAGES['no-recipients']];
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
            return [409, ['ok' => false, 'reason' => 'mail-not-ready', 'why' => $state['reason'], 'message' => self::MESSAGES[$state['reason']] ?? self::MESSAGES['no-sendmail']]];
        }
        $this->makeNotices();
        $now = ($this->now)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $this->one('SELECT COUNT(*) FROM form_notices WHERE test = 1 AND at > ?', [$now - $this->limits['windowMs']]) >= $this->limits['tests']) {
                $this->db->exec('ROLLBACK');
                return [429, ['ok' => false, 'reason' => 'test-limit', 'message' => sprintf(self::MESSAGES['test-limit'], $this->limits['tests'])]];
            }
            $this->db->prepare('INSERT INTO form_notices (at, test, first, last, count, ok, error) VALUES (?, 1, 0, 0, 0, NULL, NULL)')->execute([$now]);
            $id = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        try {
            $result = $this->mail->send($to, $this->subject('通知のテスト'), $this->testBody());
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->settle($id, $result);
        if ($result !== true) {
            // Through SMTP, why it did not go (mail.md §16.4); else as it always was.
            $smtp = is_string($result) && str_starts_with($result, 'smtp-') && isset(self::MESSAGES[$result]);
            return [409, ['ok' => false, 'reason' => 'mail-failed', 'message' => self::MESSAGES[$smtp ? $result : 'mail-failed']] + ($smtp ? ['why' => $result] : [])];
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
            [$subject, $body, $extra] = $alone ? $this->composeRule($s, $id, $mail, $last) : $this->compose($s, $from, $id, $count, $last);
            $result = $this->mail->send($s['to'], $subject, $body, $extra);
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
     * notices the hour has had, how many messages wait to be told of, and the subject's beginning.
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
        return ['on' => $s['on'], 'to' => $s['to'], 'content' => $s['content'], 'perHour' => $this->limits['perHour'], 'ready' => $this->mail->state()['ready'], 'used' => $used, 'waiting' => $waiting, 'prefix' => $this->subject('')];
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
            [$subject, $body, $extra] = $this->compose($s, $from, $newest, $count, $sent + 1 >= $this->limits['perHour']);
            $result = $this->mail->send($s['to'], $subject, $body, $extra);
        } catch (\Throwable) {
            $result = 'error';
        }
        $this->settle($id, $result);
        $this->trim();
        return $result === true ? 'sent' : 'failed';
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
     * The subject, the body and the extra header (Reply-To) of a notice of the messages after $from
     * up to $newest. One message: which form and when, and what was typed when the settings say so.
     * More (they waited): how many, for each form, and the first and last times; never what was typed.
     *
     * @return array{0: string, 1: string, 2: array{Reply-To?: string}}
     */
    private function compose(array $s, int $from, int $newest, int $count, bool $lastOfHour): array
    {
        $lines = [];
        $extra = [];
        if ($count === 1) {
            $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id > ? AND m.id <= ? LIMIT 1');
            $q->execute([$from, $newest]);
            $m = $q->fetch(PDO::FETCH_ASSOC);
            $lines[] = "{$this->siteName}のお問い合わせフォームに、新しいお問い合わせが届きました。";
            $lines[] = '';
            $lines[] = '届いた日時：' . $this->time((int) $m['at']);
            $lines[] = 'フォーム：' . self::where((string) $m['page'], $m['title'], (string) $m['form']);
            $link = $this->listUrl . '#i=' . (int) $m['id'];
            if ($s['content']) {
                $fields = json_decode((string) $m['fields'], true);
                $lines[] = '';
                $lines[] = '―― お問い合わせの内容 ――';
                foreach (is_array($fields) ? $fields : [] as $f) {
                    $lines = [...$lines, ...self::field($f)];
                }
                // Where what was typed ends: what follows is WebGenEngine's again.
                $lines[] = '―― ここまで ――';
                $reply = self::replyTo(is_array($fields) ? $fields : []);
                if ($reply !== null) {
                    $extra['Reply-To'] = $reply;
                }
            }
            $lines[] = '';
            $lines[] = $s['content'] ? '一覧でも確認できます（ログインが必要です）。' : '内容は、編集画面の「お問い合わせ」で確認できます（ログインが必要です）。';
            $lines[] = $link;
            $subject = $this->subject('お問い合わせが届きました');
        } else {
            // MAX(t.title): a page has one title at most, and MySQL takes no column outside the
            // GROUP BY (ONLY_FULL_GROUP_BY, docs/design/mysql.md §1.3).
            $q = $this->db->prepare('SELECT m.page, m.form, MAX(t.title) AS title, COUNT(*) AS n, MIN(m.at) AS first, MAX(m.at) AS last FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page
                WHERE m.id > ? AND m.id <= ? GROUP BY m.page, m.form ORDER BY MIN(m.id)');
            $q->execute([$from, $newest]);
            $groups = $q->fetchAll(PDO::FETCH_ASSOC);
            $lines[] = "{$this->siteName}のお問い合わせフォームに、前回の通知のあと、お問い合わせが {$count} 件届きました。";
            $lines[] = '';
            $lines[] = 'いちばん古いもの：' . $this->time((int) min(array_column($groups, 'first')));
            $lines[] = 'いちばん新しいもの：' . $this->time((int) max(array_column($groups, 'last')));
            $lines[] = 'フォームごと：';
            foreach ($groups as $g) {
                $lines[] = '・' . self::where((string) $g['page'], $g['title'], (string) $g['form']) . '：' . (int) $g['n'] . ' 件';
            }
            $lines[] = '';
            $lines[] = '通知は 1 時間に ' . $this->limits['perHour'] . ' 通までのため、まとめてお知らせしています。迷惑な送信が続いている可能性があります。';
            $lines[] = '';
            $lines[] = '内容は、編集画面の「お問い合わせ」で確認できます（ログインが必要です）。';
            $lines[] = $this->listUrl;
            $subject = $this->subject("お問い合わせが {$count} 件届きました");
        }
        if ($lastOfHour) {
            $lines[] = '';
            $lines[] = 'この 1 時間に送信した通知が上限（' . $this->limits['perHour'] . ' 通）に達しました。このあとに届くお問い合わせは、上限が空いてから（およそ 1 時間のうちに）、1 通にまとめてお知らせします。';
        }
        $lines[] = '';
        $lines[] = '――';
        $lines[] = isset($extra['Reply-To'])
            ? 'このメールは WebGenEngine が自動で送信しています。このメールに返信すると、お問い合わせを送信した人（' . $extra['Reply-To'] . '）に届きます。'
            : 'このメールは WebGenEngine が自動で送信しています。このメールへの返信は受け付けていません。';
        $lines[] = '通知の停止や宛先の変更は、お問い合わせ一覧の「通知の設定」から行えます（管理者のみ）。';
        return [$subject, implode("\n", $lines) . "\n", $extra];
    }

    /**
     * The notice of the one message $id in a rule's words: the rule's subject, which rule, which form
     * and when, the drafts its rules made, and, when the settings say so, the fields the rule names
     * (all of them when it names none). Reply-To as compose() makes it, from those fields only.
     *
     * @return array{0: string, 1: string, 2: array{Reply-To?: string}}
     */
    private function composeRule(array $s, int $id, array $mail, bool $lastOfHour): array
    {
        $q = $this->db->prepare('SELECT m.id, m.page, m.form, m.at, m.fields, t.title FROM form_messages m LEFT JOIN page_meta t ON t.id = m.page WHERE m.id = ?');
        $q->execute([$id]);
        $m = $q->fetch(PDO::FETCH_ASSOC);
        $extra = [];
        $lines = [
            "{$this->siteName}のお問い合わせフォームに、新しいお問い合わせが届きました。",
            // A plugin's rule says whose it is (nocode-plugins.md §5.9).
            self::oneLine((isset($mail['plugin']) ? "プラグイン「{$mail['plugin']}」の" : '') . "ルール「{$mail['label']}」の条件に合ったため、このルールの件名で通知しています。"),
            '',
            '届いた日時：' . $this->time((int) $m['at']),
            'フォーム：' . self::where((string) $m['page'], $m['title'], (string) $m['form']),
        ];
        foreach ($mail['made'] as $label) {
            $lines[] = self::oneLine("データ「{$label}」の下書きを作成しました（公開はしていません）。");
        }
        $shown = [];
        if ($s['content']) {
            $fields = json_decode((string) $m['fields'], true);
            $names = $mail['fields'];
            $shown = array_values(array_filter(is_array($fields) ? $fields : [], static fn (mixed $f): bool => is_array($f) && ($names === null || in_array($f['name'] ?? null, $names, true))));
        }
        if ($shown !== []) {
            $lines[] = '';
            $lines[] = '―― お問い合わせの内容 ――';
            foreach ($shown as $f) {
                $lines = [...$lines, ...self::field($f)];
            }
            $lines[] = '―― ここまで ――';
            $reply = self::replyTo($shown);
            if ($reply !== null) {
                $extra['Reply-To'] = $reply;
            }
        }
        $lines[] = '';
        $lines[] = $shown !== [] ? '一覧でも確認できます（ログインが必要です）。' : '内容は、編集画面の「お問い合わせ」で確認できます（ログインが必要です）。';
        $lines[] = $this->listUrl . '#i=' . (int) $m['id'];
        if ($lastOfHour) {
            $lines[] = '';
            $lines[] = 'この 1 時間に送信した通知が上限（' . $this->limits['perHour'] . ' 通）に達しました。' . ($s['on']
                ? 'このあとに届くお問い合わせは、上限が空いてから（およそ 1 時間のうちに）、1 通にまとめてお知らせします。'
                : '上限が空くまで、ルールによるメール通知は送信しません。届いたお問い合わせは一覧で確認してください。');
        }
        $lines[] = '';
        $lines[] = '――';
        $lines[] = isset($extra['Reply-To'])
            ? 'このメールは WebGenEngine が自動で送信しています。このメールに返信すると、お問い合わせを送信した人（' . $extra['Reply-To'] . '）に届きます。'
            : 'このメールは WebGenEngine が自動で送信しています。このメールへの返信は受け付けていません。';
        // A plugin's rule is not changed on the rules' screen: it is turned off there one by one (A9), or stops
        // with its plugin (nocode-plugins.md §5.9).
        $lines[] = isset($mail['plugin'])
            ? '通知の宛先の変更は、お問い合わせ一覧の「通知の設定」から行えます。このルールを使わないときは、「フォームのルール」の画面でこのルールを無効にするか、「プラグイン」の画面でプラグインを無効にしてください（どちらも管理者のみ）。'
            : '通知の宛先の変更は、お問い合わせ一覧の「通知の設定」から、ルールの変更は「フォームのルール」の画面から行えます（管理者のみ）。';
        return [$this->subject(self::oneLine($mail['subject'])), implode("\n", $lines) . "\n", $extra];
    }

    private function testBody(): string
    {
        return implode("\n", [
            'これは、WebGenEngine の「メール通知」の「テストメールを送信」で送信したメールです。',
            '',
            "このメールが届いていれば、{$this->siteName}のお問い合わせフォームに届いたお問い合わせを、このアドレスにお知らせできます（通知をオンにして保存した場合）。",
            '',
            '送信者：' . (string) $this->mail->from(),
            'お問い合わせ一覧：' . $this->listUrl,
            '',
            '迷惑メールのフォルダに入っていたときは、「迷惑メールではない」に移し、送信者のアドレスを連絡先に入れてください。',
            '',
            '――',
            'このメールは WebGenEngine が自動で送信しています。このメールへの返信は受け付けていません。',
        ]) . "\n";
    }

    private function subject(string $what): string
    {
        return "【{$this->siteName}】{$what}";
    }

    private function time(int $ms): string
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone($this->timeZone))->format('Y年n月j日 G:i');
    }

    // Which form: as the list of messages says it (Forms::shown).
    private static function where(string $page, mixed $title, string $form): string
    {
        $name = $title !== null ? (string) $title : ($page === 'top' ? 'トップページ' : $page);
        return self::oneLine("ページ「{$name}」のフォーム {$form}");
    }

    /** @return list<string> a field as lines: "label：value", a multi-line value below its label, indented */
    private static function field(mixed $f): array
    {
        if (!is_array($f)) {
            return [];
        }
        $label = self::oneLine((string) ($f['label'] ?? $f['name'] ?? ''));
        $value = (string) ($f['value'] ?? '');
        if (($f['type'] ?? '') === 'checkbox') {
            return ["{$label}：" . ($value === 'on' ? 'チェックあり' : 'チェックなし')];
        }
        if ($value === '') {
            return ["{$label}：（未入力）"];
        }
        // A group of check boxes keeps the choices checked one to a line: on one line here (forms.md §2.2).
        if (($f['type'] ?? '') === 'checkboxes') {
            $value = implode('、', explode("\n", $value));
        }
        if (mb_strlen($value, 'UTF-8') > self::VALUE_MAX) {
            $value = mb_substr($value, 0, self::VALUE_MAX, 'UTF-8') . '…';
        }
        if (($f['type'] ?? '') !== 'textarea') {
            return ["{$label}：" . self::oneLine($value)];
        }
        // Each line of a long answer below its label, indented: whatever else a mail program may take
        // for the end of a line starts an indented line too.
        $value = (string) preg_replace('/\r\n?|[\x0b\x0c\x{85}\x{2028}\x{2029}]/u', "\n", mb_scrub($value, 'UTF-8'));
        return ["{$label}：", ...array_map(static fn (string $l): string => '  ' . self::oneLine($l), explode("\n", $value))];
    }

    /**
     * Words someone typed or wrote, on one line of a notice (2026-12-09): what a mail program may take
     * for the end of a line (control characters, U+0085, U+2028, U+2029) becomes a space, and what turns
     * the text round (the bidirectional marks) is taken out, so that a label or an answer never starts
     * a line of its own that reads as WebGenEngine's, nor shows a link other than the one written.
     */
    private static function oneLine(string $s): string
    {
        $s = (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]/u', ' ', mb_scrub($s, 'UTF-8'));
        return (string) preg_replace('/[\x{061c}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $s);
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
