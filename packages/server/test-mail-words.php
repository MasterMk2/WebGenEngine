<?php
// Tests for the words of the mails WGE sends to its users (docs/design/admin-english.md §35;
// Notices.php, FormNotices.php, MailWords.php): every kind of mail, its whole subject and body, in
// Japanese and in English, against fixtures/mail/ja.txt and en.txt (the Japanese ones were made by
// the code of before the words moved to the tables, so not one character of them may differ); the
// language, which is the recipient's and never that of whoever acts or of the request; several
// recipients of one contact form notice; and the refusals the two classes answer the screens with.
// Every mail goes to a sender made here, which keeps it: nothing is sent.
// Usage: php packages/server/test-mail-words.php [--samples ja|en]   (--samples: prints the samples as
// the fixtures are written, to look at after the words change)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/AccessKeys.php';
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Outbox.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\Words;

const SITE = '合成の祭';
const EDITOR = 'https://cms.example.com/cms';
const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
// Thursday, 3 December 2026, 10:00 in Tokyo.
const AT = 1_796_259_600_000;

$failures = [];
$passed = 0;

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

/** A header's encoded words read back. */
function decoded(string $subject): string
{
    return (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $subject);
}

/** A sender that keeps what it is given in $kept, one a message, and answers $answer (or what it answers). */
function keeper(array &$kept, bool|string|\Closure $answer = true): Mail
{
    return new Mail('noreply@example.com', SITE, static function (string $to, string $subject, string $body, array $headers) use (&$kept, $answer): bool|string {
        $kept[] = ['to' => $to, 'subject' => decoded($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true), 'reply' => $headers['Reply-To'] ?? null];
        return $answer instanceof \Closure ? $answer($to) : $answer;
    });
}

/**
 * People with an address confirmed: [the database, their accounts]. $people: name => [role, the
 * language chosen, the one last used or null].
 *
 * @param array<string, array{0: string, 1: string, 2: string|null}> $people
 */
function people(array $people): array
{
    $db = PageStore::openDatabase('sqlite::memory:');
    $accounts = new Accounts($db, static fn (): int => AT, hashOptions: ['cost' => 4]);
    $made = false;
    $none = [];
    foreach ($people as $name => [$role, $chosen, $last]) {
        $accounts->addUser($name, $role, 'a-test-password-1');
        if (!$made) {
            // The table is made by the first address asked for.
            (new Notices($db, keeper($none), SITE, EDITOR, 'Asia/Tokyo', static fn (): int => AT))->manage('POST', '/api/notices/address', ['address' => "{$name}@example.com"], ['name' => $name], true, null, '');
            $db->exec('DELETE FROM mail_notices');
            $made = true;
        }
        $db->prepare('DELETE FROM user_mail WHERE user = ?')->execute([$name]);
        $db->prepare('INSERT INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, "{$name}@example.com"]);
        if ($chosen !== 'auto') {
            $accounts->setLang($name, $chosen);
        }
        if ($last !== null) {
            $accounts->noteLang($name, $last);
        }
    }
    return [$db, $accounts];
}

/** A site's contact form messages in $db: each [page, form, minutes before AT, fields]; pages' titles. */
function messages(PDO $db, array $messages, array $titles): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS form_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, page TEXT NOT NULL, form TEXT NOT NULL, at INTEGER NOT NULL, fields TEXT NOT NULL, read_at INTEGER)');
    foreach ($titles as $page => $title) {
        (new PageStore($db, $page))->load("<Section>\n</Section>\n");
        $db->prepare("INSERT INTO page_meta (id, title, date) VALUES (?, ?, '2026-12-01')")->execute([$page, $title]);
    }
    foreach ($messages as [$page, $form, $before, $fields]) {
        $db->prepare('INSERT INTO form_messages (page, form, at, fields, read_at) VALUES (?, ?, ?, ?, NULL)')->execute([$page, $form, AT - $before * 60_000, json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }
}

function setNotify(PDO $db, bool $on, array $to, bool $content): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS form_notify (id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL, recipients TEXT NOT NULL, content INTEGER NOT NULL, since INTEGER NOT NULL, changed_at INTEGER NOT NULL)');
    $db->prepare('INSERT OR REPLACE INTO form_notify (id, enabled, recipients, content, since, changed_at) VALUES (1, ?, ?, ?, 0, 1)')->execute([$on ? 1 : 0, json_encode($to), $content ? 1 : 0]);
}

/** What a visitor typed, one field of each kind a notice shows. */
const TYPED = [
    ['name' => 'name', 'label' => 'お名前', 'type' => 'text', 'value' => '合成 {site} 花子'],
    ['name' => 'email', 'label' => 'メールアドレス', 'type' => 'email', 'value' => 'hanako@example.com'],
    ['name' => 'kind', 'label' => '種類', 'type' => 'checkboxes', 'value' => "模擬店\n展示"],
    ['name' => 'tel', 'label' => '電話番号', 'type' => 'tel', 'value' => ''],
    ['name' => 'message', 'label' => '本文', 'type' => 'textarea', 'value' => "1 行目\r\n2 行目"],
    ['name' => 'agree', 'label' => '同意する', 'type' => 'checkbox', 'value' => 'on'],
    ['name' => 'news', 'label' => 'お知らせを受け取る', 'type' => 'checkbox', 'value' => ''],
];

/**
 * Every kind of mail to the users, by the classes that send them, to people whose language is $lang:
 * its name here => [subject, body]. $acting: the language of the request under way, which is to change
 * nothing.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function samples(string $lang, string $acting): array
{
    $out = [];
    $before = Words::speak(Words::in($acting));
    try {
        $other = $lang === 'ja' ? 'en' : 'ja';
        // The person of the mails, whose language is $lang; whoever acts has the other one.
        [$db] = people(['hanako' => ['admin', $lang, $other], 'taro' => ['writer', $lang, $other], 'jiro' => ['editor', $other, $other]]);
        $kept = [];
        $clock = AT;
        $now = static function () use (&$clock): int {
            return $clock;
        };
        $limits = ['confirm' => 1000, 'changed' => 1000, 'login' => 1000, 'review' => 1000, 'security' => 1000, 'all' => 1000];
        $notices = new Notices($db, keeper($kept), SITE, EDITOR, 'Asia/Tokyo', $now, $limits);
        // The one mail made since the last call (to $to), under $name.
        $take = static function (string $name, string $to) use (&$kept, &$out): void {
            $mine = array_values(array_filter($kept, static fn (array $m): bool => $m['to'] === $to));
            check(count($mine) === 1, "{$name}: one mail to {$to}: " . json_encode($kept, JSON_UNESCAPED_UNICODE));
            $out[$name] = [$mine[0]['subject'] ?? '', $mine[0]['body'] ?? ''];
            $kept = [];
        };
        $as = static fn (string $name): array => ['name' => $name];

        // The address: its code, changed, taken away.
        $notices->manage('POST', '/api/notices/address', ['address' => 'new@example.com'], $as('hanako'), true, null, '');
        $code = preg_match('/\b(\d{6})\b/', $kept[0]['body'] ?? '', $m) === 1 ? $m[1] : '';
        $kept[0]['body'] = str_replace($code, '012345', $kept[0]['body'] ?? '');
        $take('confirm', 'new@example.com');
        $notices->manage('POST', '/api/notices/confirm', ['code' => $code], $as('hanako'), true, null, CHROME);
        $take('address-changed', 'hanako@example.com');
        $notices->manage('POST', '/api/notices/address', ['address' => ''], $as('hanako'), true, null, '');
        $take('address-removed', 'new@example.com');
        $db->exec("UPDATE user_mail SET address = 'hanako@example.com', confirmed_at = 1 WHERE user = 'hanako'");

        // Signing in, and one's own account.
        $notices->signedIn('hanako', null, CHROME);
        $take('login', 'hanako@example.com');
        $notices->signedIn('hanako', null, 'curl/8.0');
        $take('login-unknown-device', 'hanako@example.com');
        $notices->manage('POST', '/api/notices/choices', ['login' => false, 'review' => true], $as('hanako'), true, null, '');
        $take('login-off', 'hanako@example.com');
        foreach (['read', 'edit', 'publish'] as $scope) {
            $notices->accessKeyIssued('hanako', ['label' => '「PC」の "agent" {time}', 'scope' => $scope, 'expiresAt' => AT + 90 * 86_400_000]);
            $take("access-key-{$scope}", 'hanako@example.com');
        }
        $notices->accessKeyIssued('hanako', ['label' => 'ノート PC', 'scope' => 'read', 'manage' => true, 'expiresAt' => AT + 90 * 86_400_000]);
        $take('access-key-manage', 'hanako@example.com');
        $notices->accessKeyIssued('hanako', ['label' => 'ノート PC', 'scope' => 'edit', 'expiresAt' => AT + 90 * 86_400_000], true);
        $take('access-key-external', 'hanako@example.com');
        Passkeys::noticeBy($notices)('hanako', []);
        $take('passkey-added', 'hanako@example.com');
        $notices->backupDownloaded('hanako', 'taro', '20261203-095500-manual');
        $take('backup-downloaded', 'hanako@example.com');

        // Requests to publish, of a page and of data.
        (new PageStore($db, 'about'))->load("<Section>\n</Section>\n");
        $db->exec("INSERT INTO page_meta (id, title, date) VALUES ('about', '会場の“案内”「2026」', '2026-12-01')");
        $ask = ['state' => 'open', 'by' => 'taro', 'at' => AT - 3_600_000];
        $done = ['by' => 'taro', 'at' => AT - 3_600_000, 'decidedBy' => 'jiro', 'decidedAt' => AT - 60_000];
        $thing = static fn (string $page): string => '出展：焼きそば「あおい」';
        $db->exec("UPDATE user_mail SET review = 0 WHERE user = 'jiro'");
        $notices->afterApi('/api/pages/about/request', 200, ['review' => $ask], null, 'taro');
        $take('review-request-page', 'hanako@example.com');
        $notices->afterApi('/api/pages/top/request', 200, ['review' => $ask], null, 'taro');
        $take('review-request-top', 'hanako@example.com');
        $notices->afterApi('/api/pages/data-stall-1/request', 200, ['review' => $ask], null, 'taro', $thing);
        $take('review-request-data', 'hanako@example.com');
        foreach (['page' => ['about', null], 'data' => ['data-stall-1', $thing]] as $of => [$page, $named]) {
            $notices->afterApi("/api/pages/{$page}/reject", 200, ['review' => ['state' => 'rejected'] + $done], null, 'jiro', $named);
            $take("review-rejected-{$of}", 'taro@example.com');
            $notices->afterApi("/api/pages/{$page}/publish", 200, ['review' => ['state' => 'published'] + $done], null, 'jiro', $named);
            $take("review-published-{$of}", 'taro@example.com');
            $notices->afterApi("/api/pages/{$page}/publish", 200, ['review' => ['state' => 'published', 'asRequested' => false] + $done], null, 'jiro', $named);
            $take("review-published-other-{$of}", 'taro@example.com');
        }

        // The security status, each turn of each topic.
        $turns = [
            'cron-stopped-first' => ['cron', ['bad' => true, 'state' => 'never', 'lastRun' => null]],
            'cron-ok-first' => ['cron', ['bad' => false, 'state' => 'ok', 'lastRun' => null]],
            'cron-stopped' => ['cron', ['bad' => true, 'state' => 'stale', 'lastRun' => AT - 7_200_000]],
            'cron-ok' => ['cron', ['bad' => false, 'state' => 'ok', 'lastRun' => AT]],
            'cron-stopping' => ['cron', ['bad' => true, 'state' => 'stopping', 'lastRun' => AT, 'stopped' => 3]],
            'files-bad' => ['files', ['bad' => true, 'total' => 2]],
            'files-ok' => ['files', ['bad' => false, 'total' => 0]],
            'checks-bad' => ['checks', ['bad' => true, 'lastChecked' => AT - 3 * 86_400_000]],
            'checks-ok' => ['checks', ['bad' => false, 'lastChecked' => AT]],
            'checks-bad-never' => ['checks', ['bad' => true, 'lastChecked' => null]],
            'updates-stuck' => ['updates', ['bad' => true, 'state' => 'stuck', 'version' => '0.9.0', 'latest' => '0.9.0']],
            'updates-ok' => ['updates', ['bad' => false, 'state' => 'ok', 'version' => '0.9.1', 'latest' => '0.9.1']],
            'updates-rolled-back' => ['updates', ['bad' => true, 'state' => 'rolled-back', 'version' => '0.9.1', 'latest' => '0.9.2']],
        ];
        foreach ($turns as $name => [$topic, $facts]) {
            $notices->securityAlarms([$topic => $facts]);
            $take("security-{$name}", 'hanako@example.com');
        }
        // Where cron does not know where the editor is: no address of it.
        $db->exec("DELETE FROM security_notices WHERE topic = 'updates'");
        (new Notices($db, keeper($kept), SITE, '', 'Asia/Tokyo', $now, $limits))->securityAlarms(['updates' => ['bad' => true, 'state' => 'failed', 'version' => '0.9.1', 'latest' => '0.9.2']]);
        $take('security-updates-failed', 'hanako@example.com');

        // The contact forms' notices, to an address no user has: the site's language.
        $form = static function (string $name, array $messages, bool $on, bool $content, ?array $rule = null, int $perHour = 10) use ($lang, &$kept, $take, $now): void {
            $db = PageStore::openDatabase('sqlite::memory:');
            messages($db, $messages, ['contact' => 'お問い合わせ']);
            setNotify($db, $on, ['staff@example.com'], $content);
            $notices = new FormNotices($db, keeper($kept), SITE, EDITOR . '/editor/inquiries.html', 'Asia/Tokyo', $now, ['perHour' => $perHour], siteLang: $lang);
            $rule === null ? $notices->tell() : $notices->tellRule(count($messages), $rule);
            $take($name, 'staff@example.com');
        };
        $one = [['contact', 'contact', 5, TYPED]];
        $form('form-one', $one, true, false);
        $form('form-one-content', $one, true, true);
        $form('form-one-content-no-reply', [['top', 'contact', 5, [TYPED[0]]]], true, true);
        $form('form-one-last-of-hour', $one, true, false, null, 1);
        $form('form-several', [['contact', 'contact', 50, TYPED], ['top', 'apply', 20, TYPED], ['contact', 'contact', 5, TYPED]], true, true);
        $rule = ['label' => '出展の申し込み', 'subject' => '出展の申し込みが届きました', 'fields' => ['name', 'email'], 'made' => ['出展', '連絡先']];
        $form('form-rule', $one, true, false, ['made' => []] + $rule);
        $form('form-rule-content', $one, true, true, $rule);
        $form('form-rule-last-of-hour', $one, true, false, ['made' => []] + $rule, 1);
        $form('form-rule-off-last-of-hour', $one, false, false, ['made' => []] + $rule, 1);
        $form('form-rule-plugin', $one, true, false, ['made' => [], 'plugin' => '出展の管理'] + $rule);
        $db = PageStore::openDatabase('sqlite::memory:');
        (new FormNotices($db, keeper($kept), SITE, EDITOR . '/editor/inquiries.html', 'Asia/Tokyo', $now, siteLang: $lang))->manage('POST', '/api/inquiries/notify/test', ['to' => ['staff@example.com']]);
        $take('form-test', 'staff@example.com');
    } finally {
        Words::speak($before);
    }
    return $out;
}

/** The samples as the fixtures have them: "=== name", the subject, an empty line, the body. */
function written(array $samples): string
{
    $out = '';
    foreach ($samples as $name => [$subject, $body]) {
        $out .= "=== {$name}\n{$subject}\n\n{$body}\n";
    }
    return $out;
}

if (($argv[1] ?? '') === '--samples') {
    $lang = $argv[2] ?? '';
    if (!in_array($lang, ['ja', 'en'], true)) {
        fwrite(STDERR, "usage: php packages/server/test-mail-words.php --samples ja|en\n");
        exit(2);
    }
    echo written(samples($lang, $lang));
    foreach ($failures as $f) {
        fwrite(STDERR, "FAIL {$f}\n");
    }
    exit($failures === [] ? 0 : 1);
}

// ------------------------------------------------- part 1: every mail, in both languages, whole

/** The first line two texts differ at, to read a failure by. */
function firstDifference(string $got, string $want): string
{
    [$g, $w] = [explode("\n", $got), explode("\n", $want)];
    $name = '';
    foreach ($w as $i => $line) {
        $name = str_starts_with($line, '=== ') ? $line : $name;
        if (($g[$i] ?? null) !== $line) {
            return "{$name}\n  got:  " . ($g[$i] ?? '(nothing)') . "\n  want: {$line}";
        }
    }
    return count($g) > count($w) ? 'more than it should have' : '';
}
const JAPANESE = '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ff01}-\x{ff60}【】「」『』、。]/u';
$wrote = [];
foreach (['ja', 'en'] as $lang) {
    $want = (string) file_get_contents(__DIR__ . "/fixtures/mail/{$lang}.txt");
    foreach (['ja', 'en'] as $acting) {
        $wrote[$lang] = samples($lang, $acting);
        $got = written($wrote[$lang]);
        check($got === $want, "every mail in {$lang}, set off by a request in {$acting}: as fixtures/mail/{$lang}.txt has it: " . firstDifference($got, $want));
    }
}
check(count($wrote['ja']) >= 45 && array_keys($wrote['ja']) === array_keys($wrote['en']), 'every kind of mail is in the samples, the same in both (' . count($wrote['ja']) . ')');
// Nothing of Japanese in the English ones, but what people wrote (the site's name, titles, names, what was typed).
$theirs = [SITE, '出展：焼きそば「あおい」', '会場の‘案内’「2026」', '「PC」の', 'ノート', '出展の申し込みが届きました', '出展の申し込み', '出展の管理', '出展', '連絡先', 'お問い合わせ', '合成 {site} 花子', '模擬店', '展示', '1 行目', '2 行目', ...array_column(TYPED, 'label')];
usort($theirs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
$left = array_filter(array_map(static fn (array $m): string => str_replace($theirs, '', $m[0] . "\n" . $m[1]), $wrote['en']), static fn (string $text): bool => preg_match(JAPANESE, $text) === 1);
check($left === [], 'no Japanese left in the English mails: ' . json_encode($left, JSON_UNESCAPED_UNICODE));
// What the mails name on the screens is called so there (the editor's tables).
foreach (['ja', 'en'] as $lang) {
    $screen = static fn (string $group, string $key): string => (string) json_decode((string) file_get_contents(__DIR__ . "/../editor/words/{$lang}/{$group}.json"), true, 8, JSON_THROW_ON_ERROR)["{$group}.{$key}"];
    [$open, $close] = $lang === 'ja' ? ['「', '」'] : ['“', '”'];
    foreach ([
        ['login', 'account-mail', 'heading'], ['login', 'account', 'sessions.title'], ['confirm', 'account-mail', 'heading'],
        ['access-key-edit', 'access-keys', 'title'], ['access-key-edit', 'access-keys', 'form.scope'], ['passkey-added', 'account', 'pk.title'],
        ['form-one', 'inquiry', 'heading'], ['form-one', 'inquiry', 'notify.open'], ['form-test', 'inquiry', 'notify.heading'], ['form-test', 'inquiry', 'notify.test'],
        ['form-rule-plugin', 'inquiry', 'notify.open'], ['form-rule-plugin', 'rules', 'plugin.link'],
    ] as [$mail, $group, $key]) {
        $name = $screen($group, $key);
        check(str_contains($wrote[$lang][$mail][1], $open . $name . $close), "{$lang}, {$mail}: names the screen's {$open}{$name}{$close}");
    }
    foreach (['read', 'edit', 'publish'] as $scope) {
        check(str_contains($wrote[$lang]["access-key-{$scope}"][1], $screen('access-keys', "scope.{$scope}") . "\n"), "{$lang}: what a key of scope {$scope} may do, as the screen says it");
    }
    check(str_contains($wrote[$lang]['access-key-manage'][1], strtr($screen('access-keys', 'scope.with-manage'), ['{scope}' => $screen('access-keys', 'scope.read')]) . "\n"), "{$lang}: that a key reads the admins' screens too, as the screen says it");
    foreach (['cron-stopped' => 'cron', 'files-bad' => 'files', 'updates-stuck' => 'updates'] as $mail => $topic) {
        check(str_ends_with($wrote[$lang]["security-{$mail}"][0], $screen('security', "title.{$topic}")), "{$lang}: the security status's {$topic}, as the screen calls it");
    }
}
// Every subject passes Mail's own limit whole (140 characters), beside a site's name of 50.
foreach ($wrote as $lang => $all) {
    $long = array_filter($all, static fn (array $m): bool => mb_strlen($m[0], 'UTF-8') - mb_strlen(SITE, 'UTF-8') > 90 || preg_match('/[\p{Cc}]/u', $m[0]) === 1);
    check($long === [], "{$lang}: no subject takes more than 90 characters beside the site's name: " . json_encode(array_keys($long)));
}

// ------------------------------------------------- part 2: whose language it is

$whose = ['chosen-en' => ['admin', 'en', 'ja', 'en'], 'chosen-ja' => ['admin', 'ja', 'en', 'ja'], 'auto-en' => ['admin', 'auto', 'en', 'en'], 'auto-ja' => ['admin', 'auto', 'ja', 'ja'], 'new' => ['admin', 'auto', null, 'ja']];
[$db, $accounts] = people(array_map(static fn (array $p): array => array_slice($p, 0, 3), $whose));
$expected = [];
foreach ($whose as $name => [, , , $lang]) {
    $expected["{$name}@example.com"] = $lang;
}
ksort($expected);
$kept = [];
$clock = AT;
$now = static function () use (&$clock): int {
    return $clock;
};
/** Each mail's language, by whom it went to: "?" when the subject and the body are not of the same. */
$langsOf = static function (array $kept): array {
    $out = [];
    foreach ($kept as $m) {
        $out[$m['to']] = match (true) {
            str_starts_with($m['subject'], '[') && str_contains($m['body'], 'This email was sent automatically by WebGenEngine.') => 'en',
            str_starts_with($m['subject'], '【') && str_contains($m['body'], 'このメールは WebGenEngine が自動で送信しています。') => 'ja',
            default => '?',
        };
    }
    ksort($out);
    return $out;
};
$notices = new Notices($db, keeper($kept), SITE, EDITOR, 'Asia/Tokyo', $now);
foreach (['ja', 'en'] as $acting) {
    $before = Words::speak(Words::in($acting));
    // One thing told to several: a message to each, in their own language.
    $kept = [];
    $notices->securityAlarms(['files' => ['bad' => $acting === 'ja', 'total' => 1]]);
    check(count($kept) === 5 && $langsOf($kept) === $expected, "the security status told to five admins while the request is in {$acting}: each in their own language: " . json_encode($langsOf($kept)));
    $kept = [];
    $notices->afterApi('/api/pages/about/request', 200, ['review' => ['state' => 'open', 'by' => 'someone', 'at' => AT]], null, 'someone');
    check(count($kept) === 5 && $langsOf($kept) === $expected, "a request to publish told to five, the request in {$acting}: each in their own language: " . json_encode($langsOf($kept)));
    // A thing of a data type named in the words of whoever is told (Api::entryTitle: one with no title), and asked for its name once a language.
    $kept = [];
    $asked = [];
    $untitled = static function (string $page, ?int $version, Words $words) use (&$asked): string {
        $asked[] = $words->lang();
        return $words->t('api.entry.no-title', ['type' => 'Stall']);
    };
    $notices->afterApi('/api/pages/data-stall-2/request', 200, ['review' => ['state' => 'open', 'by' => 'someone', 'at' => AT]], null, 'someone', $untitled);
    $named = array_filter($kept, static fn (array $m): bool => str_contains($m['body'], $expected[$m['to']] === 'en' ? 'Stall: (No title)' : 'Stall：（タイトルなし）'));
    sort($asked);
    check(count($kept) === 5 && count($named) === 5 && $asked === ['en', 'ja'], "a thing without a title told to five, the request in {$acting}: named in each one's language: " . json_encode([count($named), $asked]));
    $kept = [];
    $notices->afterApi('/api/pages/data-stall-2/reject', 200, ['review' => ['state' => 'rejected', 'by' => 'chosen-en', 'at' => AT, 'decidedBy' => 'chosen-ja', 'decidedAt' => AT]], null, 'chosen-ja', $untitled);
    check(count($kept) === 1 && str_contains($kept[0]['body'], 'Stall: (No title)'), "and whoever asked for it, the request in {$acting}: " . json_encode(array_column($kept, 'to')));
    foreach ($whose as $name => [, , , $lang]) {
        $kept = [];
        $notices->backupDownloaded($name, 'chosen-en', 'x');
        check($langsOf($kept) === ["{$name}@example.com" => $lang], "one's own mail to {$name}, the request in {$acting}: {$lang}");
    }
    $clock += 3_600_001;
    Words::speak($before);
}
check($accounts->langOf('chosen-en') === 'en' && $accounts->langOf('auto-en') === 'auto' && $accounts->lastLangOf('auto-en') === 'en' && $accounts->lastLangOf('new') === null, 'as Accounts says of the same people');
// One: the English form of a number.
$db->exec('DELETE FROM security_notices');
$db->exec("UPDATE users SET disabled = 1 WHERE name <> 'chosen-en'");
foreach ([['files', ['bad' => true, 'total' => 1], 'found 1 item that needs attention'], ['cron', ['bad' => true, 'state' => 'stopping', 'stopped' => 1], '1 run stopped partway']] as [$topic, $facts, $words]) {
    $kept = [];
    $notices->securityAlarms([$topic => $facts]);
    check(str_contains($kept[0]['body'] ?? '', $words), "one, in English: {$words}: " . json_encode($kept[0]['body'] ?? ''));
}
$db->exec('UPDATE users SET disabled = 0');
// Written as it is told of, in the language of then; sent after.
$later = new Outbox();
$waiting = new Notices($db, keeper($kept), SITE, EDITOR, 'Asia/Tokyo', $now, outbox: $later);
$clock += 3_600_001;
$kept = [];
$waiting->passkeyAdded('chosen-en');
$accounts->setLang('chosen-en', 'ja');
$waiting->passkeyAdded('chosen-en');
check($kept === [] && $later->count() === 2, 'the mails wait for the answer');
$later->run();
check(array_column($kept, 'subject') === ['[合成の祭] A passkey was added', '【合成の祭】パスキーが追加されました'], 'a mail waiting is in the language the person had when it was written; the one after, in the one they chose since');
$accounts->setLang('chosen-en', 'en');
// The browser's kind is kept as it was (nothing reads it), and said in the mail's language.
$clock += 3_600_001;
$kept = [];
$before = Words::speak(Words::in('en'));
$notices->signedIn('chosen-en', null, CHROME);
Words::speak($before);
check(str_contains($kept[0]['body'] ?? '', 'Device: Chrome on Windows (') && $db->query('SELECT DISTINCT kind FROM login_devices')->fetchAll(PDO::FETCH_COLUMN) === ['Windows の Chrome'], 'a new browser: named in the mail\'s language, and kept in the table as before');
check(Notices::deviceKind(CHROME) === 'Windows の Chrome' && Notices::deviceKind('x') === '不明な端末' && Notices::deviceKind('x', Words::in('en')) === 'Unknown device' && Notices::deviceKind('Mozilla/5.0 (iPhone)', Words::in('en')) === 'iPhone', 'a browser\'s kind: Japanese unless words are given');
// A database from before there were languages: Japanese, and the mail goes.
$db->exec('DROP TABLE account_prefs');
$clock += 3_600_001;
$kept = [];
$notices->passkeyAdded('chosen-en');
check($langsOf($kept) === ['chosen-en@example.com' => 'ja'], 'no table of languages: in Japanese, as before');

// ------------------------------------------------- part 3: the contact forms' notices, to addresses

$unseen = [];
[$peopleDb, $accounts] = people(['eng' => ['editor', 'en', null], 'eng2' => ['admin', 'auto', 'en'], 'jpn' => ['admin', 'ja', 'en'], 'gone' => ['editor', 'en', null], 'both1' => ['editor', 'en', null], 'both2' => ['editor', 'ja', null], 'fresh' => ['editor', 'auto', null]]);
$accounts->setDisabled('gone', true);
$peopleDb->exec("UPDATE user_mail SET address = 'Shared@example.com' WHERE user IN ('both1', 'both2')");
$peopleDb->exec("UPDATE user_mail SET address = 'Eng@Example.com' WHERE user = 'eng'");
$peopleDb->exec("UPDATE user_mail SET address = NULL, pending = 'waiting@example.com', pending_at = " . AT . " WHERE user = 'fresh'");
$people = new Notices($peopleDb, keeper($unseen), SITE, EDITOR, 'Asia/Tokyo', $now);
check(array_map($people->langAt(...), ['eng@example.com', 'ENG@EXAMPLE.COM', 'eng2@example.com', 'jpn@example.com', 'gone@example.com', 'shared@example.com', 'waiting@example.com', 'staff@example.com', '']) === ['en', 'en', 'en', 'ja', null, null, null, null, null], 'whose an address is: the user\'s who confirmed it, letter case aside; no one\'s when their account is disabled, when two people\'s languages differ, or before it is confirmed');
$peopleDb->exec("UPDATE account_prefs SET lang = 'en' WHERE name = 'both2'");
check($people->langAt('shared@example.com') === 'en', 'an address of two people of one language: theirs');
check((new Notices(PageStore::openDatabase('sqlite::memory:'), keeper($unseen), SITE, EDITOR))->langAt('eng@example.com') === null, 'no one gave an address yet: no one\'s');

/** A site with one message kept, its notices to $to; its people are in another database ($people's). */
$formSite = static function (array $to, ?string $siteLang, Mail $mail, bool $on = true, ?Outbox $outbox = null, array $limits = [], ?\Closure $langAt = null) use ($now, $people): array {
    $db = PageStore::openDatabase('sqlite::memory:');
    messages($db, [['contact', 'contact', 5, TYPED]], ['contact' => 'Contact']);
    setNotify($db, $on, $to, true);
    $notices = new FormNotices($db, $mail, SITE, EDITOR . '/editor/inquiries.html', 'Asia/Tokyo', $now, $limits, $outbox, $siteLang);
    $notices->people($langAt ?? $people->langAt(...));
    return [$db, $notices];
};
$rows = static fn (PDO $db): array => array_map(static fn (array $r): array => [(int) $r['count'], $r['ok'] === null ? null : (int) $r['ok'], $r['error']], $db->query('SELECT count, ok, error FROM form_notices ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
foreach ([
    'one user, in English' => [['eng@example.com'], null, ['eng@example.com' => 'en']],
    'a user in Japanese, the site\'s main language English' => [['jpn@example.com'], 'en', ['jpn@example.com' => 'ja']],
    'no user\'s, the site\'s not said' => [['staff@example.com'], null, ['staff@example.com' => 'ja']],
    'no user\'s, the site\'s English' => [['staff@example.com'], 'en', ['staff@example.com' => 'en']],
    'no user\'s, the site\'s one WGE has no words in' => [['staff@example.com'], 'fr', ['staff@example.com' => 'ja']],
    'several of one language: one message to all, as before' => [['eng@example.com', 'eng2@example.com', 'staff@example.com'], 'en', ['eng@example.com, eng2@example.com, staff@example.com' => 'en']],
    'several of one language, Japanese' => [['jpn@example.com', 'staff@example.com', 'gone@example.com'], null, ['jpn@example.com, staff@example.com, gone@example.com' => 'ja']],
    'of two languages: one message to those of each' => [['jpn@example.com', 'eng@example.com', 'staff@example.com', 'eng2@example.com'], null, ['jpn@example.com, staff@example.com' => 'ja', 'eng@example.com, eng2@example.com' => 'en']],
] as $what => [$to, $siteLang, $expected]) {
    $first = reset($expected);
    ksort($expected);
    foreach (['ja', 'en'] as $acting) {
        $before = Words::speak(Words::in($acting));
        // Every way a notice goes: at once, after the visitor's answer, a rule's, a plugin's rule, cron, the test's button.
        foreach (['tell', 'afterKept', 'rule', 'plugin rule', 'rule while off', 'cron', 'test'] as $way) {
            $kept = [];
            $later = new Outbox();
            [$db, $form] = $formSite($to, $siteLang, keeper($kept), $way !== 'rule while off', $later);
            $rule = ['label' => 'r', 'subject' => 'Subject', 'fields' => null, 'made' => []];
            match ($way) {
                'tell' => $form->tell(),
                'afterKept' => $form->afterKept(),
                'rule', 'rule while off' => $form->tellRule(1, $rule),
                'plugin rule' => $form->tellRule(1, $rule + ['plugin' => 'p']),
                'cron' => $form->cronStep(),
                'test' => $form->manage('POST', '/api/inquiries/notify/test', ['to' => $to]),
            };
            $later->run();
            check($langsOf($kept) === $expected && count($kept) === count($expected) && count($rows($db)) === 1 && $rows($db)[0][1] === 1, "{$what}: {$way}, the request in {$acting}: " . json_encode([$langsOf($kept), $rows($db)]));
        }
        check($form->preview()['prefix'] === ($first === 'en' ? '[合成の祭] ' : '【合成の祭】'), "{$what}: the rules' test shows the subject as the first recipient gets it");
        Words::speak($before);
    }
}
// Two messages are one notice: one row, one of the hour's; the Reply-To on both.
$two = ['jpn@example.com', 'eng@example.com'];
$kept = [];
[$db, $form] = $formSite($two, null, keeper($kept), limits: ['perHour' => 2]);
$form->tell();
check(count($kept) === 2 && array_column($kept, 'reply') === ['hanako@example.com', 'hanako@example.com'] && $rows($db) === [[1, 1, null]] && $form->preview()['used'] === 1 && !str_contains($kept[0]['body'], '上限（') && $form->marks([1]) === [1 => 'sent'], 'two languages, one notice: one row, one of the hour\'s, a reply to the sender from either');
// One of them not taken: the notice is not sent, whichever it was, with why; the other was still tried.
foreach ($two as $refused) {
    $kept = [];
    [$db, $form] = $formSite($two, null, keeper($kept, static fn (string $to): bool|string => $to === $refused ? 'smtp-rejected' : true));
    $form->tell();
    check(count($kept) === 2 && $rows($db) === [[1, 0, 'smtp-rejected']] && $form->marks([1]) === [1 => 'failed'], "the message to {$refused} refused: both tried, the notice said not sent: " . json_encode($rows($db)));
}
$kept = [];
[$db, $form] = $formSite($two, null, keeper($kept, 'smtp-timeout'));
$form->tell();
check(count($kept) === 1 && $rows($db) === [[1, 0, 'smtp-timeout']], 'a server not answering is not waited for twice');
$kept = [];
[$db, $form] = $formSite($two, null, keeper($kept, 'smtp-auth'));
$form->tell();
check(count($kept) === 1 && $rows($db) === [[1, 0, 'smtp-auth']], 'nor is a wrong password given twice');
// The message deleted while the first is handed over: the second was written before, and goes too.
$kept = [];
[$db, $form] = $formSite($two, null, keeper($kept, static function () use (&$db): bool {
    $db->exec('DELETE FROM form_messages');
    return true;
}));
$form->tell();
check(count($kept) === 2 && str_contains($kept[1]['body'] ?? '', 'hanako@example.com') && $rows($db) === [[1, 1, null]], 'a message deleted while the first language\'s mail is sent: told of in the second as well: ' . json_encode([count($kept), $rows($db)]));
$kept = [];
[$db, $form] = $formSite($two, null, keeper($kept, static fn (string $to): bool|string => $to === 'eng@example.com' ? 'smtp-auth' : true));
[$status, $body] = $form->manage('POST', '/api/inquiries/notify/test', ['to' => $two]);
check($status === 409 && $body['why'] === 'smtp-auth' && count($kept) === 2, 'the test\'s button: one of the two not taken is said, with why');
// Whose an address is cannot be read: in the site's language, never no notice.
$log = (string) tempnam(sys_get_temp_dir(), 'wge');
$logBefore = ini_set('error_log', $log);
$kept = [];
$broken = static fn (string $address): ?string => throw new RuntimeException("no database for {$address}");
[$db, $form] = $formSite(['eng@example.com'], 'en', keeper($kept), langAt: $broken);
$form->tell();
[$db, $form] = $formSite(['eng@example.com'], null, keeper($kept), langAt: $broken);
$form->tell();
ini_set('error_log', (string) $logBefore);
$logged = (string) file_get_contents($log);
unlink($log);
check(array_column($kept, 'subject') === ['[合成の祭] New inquiry', '【合成の祭】お問い合わせが届きました'] && substr_count($logged, "\n") === 2 && !str_contains($logged, 'example.com'), 'the people\'s database not answering: sent in the site\'s language, one line each in the log, naming no one: ' . $logged);
// No one to ask (people() not called), and no language of the site.
$kept = [];
$db = PageStore::openDatabase('sqlite::memory:');
messages($db, [['contact', 'contact', 5, TYPED]], []);
setNotify($db, true, ['eng@example.com'], false);
(new FormNotices($db, keeper($kept), SITE, EDITOR, 'Asia/Tokyo', $now))->tell();
check(($kept[0]['subject'] ?? '') === '【合成の祭】お問い合わせが届きました', 'no one to ask whose an address is, no language of the site: Japanese, as before');
// A rule's subject on one line, whatever it holds, in either frame: no header of its own.
foreach (['ja' => '【合成の祭】a  Bcc: x@example.com {site}', 'en' => '[合成の祭] a  Bcc: x@example.com {site}'] as $lang => $expected) {
    $kept = [];
    [$db, $form] = $formSite(['staff@example.com'], $lang, keeper($kept));
    $form->tellRule(1, ['label' => "x”\n(“y”", 'subject' => "a\r\nBcc: x@example.com {site}", 'fields' => null, 'made' => []]);
    check(count($kept) === 1 && $kept[0]['subject'] === $expected, "{$lang}: a rule's subject of two lines: " . json_encode($kept[0]['subject'] ?? null, JSON_UNESCAPED_UNICODE));
    check(str_contains($kept[0]['body'] ?? '', $lang === 'en' ? 'the rule “x’ (‘y’”, so' : 'ルール「x” (“y”」の'), "{$lang}: a rule's name keeps to its line, and in English to its marks: " . json_encode($kept[0]['body'] ?? null, JSON_UNESCAPED_UNICODE));
}

// ------------------------------------------------- part 4: the entry (standalone-entry.php): cron, with mail() for real

$tmp = sys_get_temp_dir() . '/wge-test-mail-words-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site', 0775, true);
$db = PageStore::openDatabase('sqlite:' . $tmp . '/wge.sqlite');
$accounts = new Accounts($db, hashOptions: ['cost' => 4]);
$accounts->addUser('eng', 'editor', 'a-test-password-1');
$accounts->setLang('eng', 'en');
(new Notices($db, keeper($unseen), SITE, EDITOR))->manage('POST', '/api/notices/address', ['address' => 'eng@example.com'], ['name' => 'eng'], true, null, '');
$db->exec("UPDATE user_mail SET address = 'eng@example.com', confirmed_at = 1, pending = NULL");
$db->exec('DELETE FROM mail_notices');
messages($db, [['contact', 'contact', 0, TYPED]], ['contact' => 'Contact']);
setNotify($db, true, ['eng@example.com', 'staff@example.com'], false);
/** Cron run with $env's settings: [its code, what it said, the subject by whom each mail went to]. */
$run = static function (array $env) use ($tmp, $db): array {
    foreach (glob($tmp . '/caught/*') ?: [] as $file) {
        unlink($file);
    }
    // The message is one not told of yet (the notice of the run before is taken back).
    if ($db->query("SELECT 1 FROM sqlite_master WHERE name = 'form_notices'")->fetchColumn() !== false) {
        $db->exec('DELETE FROM form_notices');
    }
    $inherited = array_filter(getenv(), static fn (string $name): bool => !str_starts_with($name, 'WGE_'), ARRAY_FILTER_USE_KEY);
    $env += ['WGE_DATA' => $tmp, 'WGE_SITE_DIR' => $tmp . '/site', 'WGE_ORIGIN' => 'https://cms.example.com', 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_SITE_NAME' => SITE, 'WGE_BACKUPS' => '0'] + $inherited;
    $sendmail = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/catch-mail.php') . ' ' . escapeshellarg($tmp . '/caught');
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'sendmail_path=' . $sendmail, __DIR__ . '/standalone-entry.php', '--cron'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    $got = [];
    foreach (glob($tmp . '/caught/*.eml') ?: [] as $file) {
        $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', preg_split('/\r?\n\r?\n/', (string) file_get_contents($file), 2)[0]);
        $of = static fn (string $name): string => preg_match("/^{$name}: (.*?)\r?$/m", $head, $m) === 1 ? $m[1] : '?';
        $got[$of('To')] = decoded($of('Subject'));
    }
    ksort($got);
    return [$code, $said, $got];
};
[$english, $japanese] = ['[合成の祭] New inquiry', '【合成の祭】お問い合わせが届きました'];
[$code, $said, $got] = $run([]);
check($code === 0 && $said === '' && $got === ['eng@example.com' => $english, 'staff@example.com' => $japanese], 'the entry, by cron: the user in theirs, the address of no user in Japanese (the site says no language): ' . json_encode([$code, $said, $got], JSON_UNESCAPED_UNICODE));
[$code, $said, $got] = $run(['WGE_SITE_LANGS' => 'en,ja', 'WGE_SITE_NAME_JA' => SITE]);
check($code === 0 && $said === '' && $got === ['eng@example.com, staff@example.com' => $english], 'the entry, the site\'s main language English: one message, in English, to both: ' . json_encode([$code, $said, $got], JSON_UNESCAPED_UNICODE));
[$code, $said, $got] = $run(['WGE_SITE_LANGS' => 'ja,en', 'WGE_SITE_NAME_EN' => 'Festival']);
check($code === 0 && $said === '' && $got === ['eng@example.com' => $english, 'staff@example.com' => $japanese], 'the entry, the site\'s main language Japanese: each in theirs: ' . json_encode([$code, $said, $got], JSON_UNESCAPED_UNICODE));
$db = $accounts = $run = null;
$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? $removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    rmdir($dir);
};
$removeTree($tmp);

// ------------------------------------------------- part 5: what the two classes answer the screens with, in the request's language

/** Each refusal of the screens' ways, by its name here, as the language of now has it. */
$refusals = static function () use ($now): array {
    $out = [];
    [$db] = people(['hanako' => ['admin', 'ja', 'ja'], 'none' => ['admin', 'ja', 'ja']]);
    $db->exec("DELETE FROM user_mail WHERE user = 'none'");
    $kept = [];
    $notices = new Notices($db, keeper($kept), SITE, EDITOR, 'Asia/Tokyo', $now, ['confirm' => 1, 'tries' => 3]);
    $say = static function (string $name, array $answer) use (&$out): void {
        $out[$name] = (string) ($answer[1]['message'] ?? '');
    };
    $post = static fn (Notices $n, string $what, array $input, bool $confirmed = true, string $as = 'hanako'): array => $n->manage('POST', "/api/notices/{$what}", $input, ['name' => $as], $confirmed, null, '');
    $say('person.invalid', $post($notices, 'address', ['address' => 'a{limit}@b']));
    $say('person.reauth', $post($notices, 'address', ['address' => 'new@example.com'], false));
    $say('person.reauth-choices', $post($notices, 'choices', ['login' => false, 'review' => true], false));
    $say('person.not-ready', $post(new Notices($db, new Mail(null, ''), SITE, EDITOR), 'address', ['address' => 'new@example.com']));
    $say('person.mail-failed', $post(new Notices($db, keeper($kept, false), SITE, EDITOR, 'Asia/Tokyo', $now), 'address', ['address' => 'new@example.com'], true, 'none'));
    $say('person.no-pending', $post($notices, 'confirm', ['code' => '1']));
    $post($notices, 'address', ['address' => 'new@example.com']);
    foreach (['person.code-failed-2', 'person.code-failed-1', 'person.code-spent'] as $name) {
        $say($name, $post($notices, 'confirm', ['code' => 'x']));
    }
    $say('person.confirm-limit', $post($notices, 'address', ['address' => 'new2@example.com']));
    $db->exec("DELETE FROM user_mail WHERE user = 'none'");
    $say('person.no-address', $post($notices, 'choices', ['login' => true, 'review' => true], true, 'none'));
    $form = static fn (Mail $mail, array $limits = []): FormNotices => new FormNotices(PageStore::openDatabase('sqlite::memory:'), $mail, SITE, EDITOR, 'Asia/Tokyo', $now, $limits);
    $save = static fn (array $to, array $more = []): array => $form(keeper($kept))->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => $to, 'content' => false] + $more);
    $say('form.too-many', $save(['a@example.com', 'b@example.com', 'c@example.com', 'd@example.com', 'e@example.com', 'f@example.com']));
    $say('form.invalid', $save(['a{limit}@b']));
    $say('form.twice', $save(['a@example.com', 'A@example.com']));
    $say('form.no-recipients', $save([]));
    $say('form.changed', $save(['a@example.com'], ['expectedHash' => str_repeat('0', 64)]));
    $test = static fn (FormNotices $n): array => $n->manage('POST', '/api/inquiries/notify/test', ['to' => ['a@example.com']]);
    $say('form.mail-failed', $test($form(keeper($kept, false))));
    $limited = $form(keeper($kept), ['tests' => 1]);
    $test($limited);
    $say('form.test-limit', $test($limited));
    $say('form.no-from', $test($form(new Mail(null, ''))));
    foreach (['smtp-connect', 'smtp-no-starttls', 'smtp-tls', 'smtp-auth', 'smtp-rejected', 'smtp-timeout', 'smtp-protocol', 'smtp-message'] as $why) {
        $say("form.{$why}", $test($form(keeper($kept, $why))));
    }
    return $out;
};
$said = [];
foreach (['ja', 'en'] as $lang) {
    $before = Words::speak(Words::in($lang));
    $said[$lang] = $refusals();
    Words::speak($before);
}
if (($argv[1] ?? '') === '--refusals') {
    echo json_encode($said['ja'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
}
check(count($said['ja']) === 27 && !in_array('', $said['ja'], true) && !in_array('', $said['en'], true), 'each refusal has its words (' . count($said['ja']) . '): ' . json_encode($said, JSON_UNESCAPED_UNICODE));
check(array_filter($said['en'], static fn (string $s): bool => preg_match(JAPANESE, $s) === 1) === [], 'no Japanese in the English ones: ' . json_encode($said['en'], JSON_UNESCAPED_UNICODE));
check(array_filter($said['ja'], static fn (string $s): bool => preg_match('/[ぁ-ん]/u', $s) !== 1) === [], 'the Japanese ones are Japanese');
check(str_starts_with($said['en']['person.invalid'], 'Could not use “a{limit}@b” as a notification address.') && str_starts_with($said['ja']['form.invalid'], '「a{limit}@b」は宛先にできません。'), 'an address typed goes in as it is, its braces not read');
check([$said['en']['person.code-failed-2'], $said['en']['person.code-failed-1']] === ['That does not match the email verification code. You can try 2 more times.', 'That does not match the email verification code. You can try 1 more time.'] && str_ends_with($said['ja']['person.code-failed-1'], 'あと 1 回入力できます。'), 'how many tries are left, with the English form for one');
check($said['ja']['form.too-many'] === '宛先は 5 件までです' && $said['en']['form.too-many'] === 'You can add up to 5 recipients' && $said['ja']['form.test-limit'] === '「テストメールを送信」は 1 時間に 1 回までです。しばらくしてから、もう一度押してください', 'the limits said');

echo "{$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
exit($failures === [] ? 0 : 1);
