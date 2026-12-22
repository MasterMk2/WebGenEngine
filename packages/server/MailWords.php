<?php
// What the mails to WGE's users share (docs/design/admin-english.md §35): the language each person's
// mail is written in, the time and a quoted name in that language, and words someone wrote kept on
// one line. Notices.php (a person's own mails) and FormNotices.php (the contact forms') both write
// with it. A mail's words are those of whoever it goes to (Words::in), never of the request
// (Words::say): who sets off a mail is often not who reads it.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

require_once __DIR__ . '/Words.php';

final class MailWords
{
    /** A time as a language writes it, by its day of the week (PHP's "N": 1 is Monday). */
    private const DAYS = [1 => 'mail.day.mon', 'mail.day.tue', 'mail.day.wed', 'mail.day.thu', 'mail.day.fri', 'mail.day.sat', 'mail.day.sun'];
    private const MONTHS = [1 => 'mail.month.1', 'mail.month.2', 'mail.month.3', 'mail.month.4', 'mail.month.5', 'mail.month.6', 'mail.month.7', 'mail.month.8', 'mail.month.9', 'mail.month.10', 'mail.month.11', 'mail.month.12'];
    /** The quotation marks within a quotation, as each language writes them (the editor's quotedName: wording-en.md §1). */
    private const WITHIN = [
        'ja' => ['「' => '『', '」' => '』', '｢' => '『', '｣' => '』'],
        'en' => ['“' => '‘', '”' => '’', '„' => '‚', '‟' => '‛', '"' => "'", "\u{FF02}" => "\u{FF07}"],
    ];

    /**
     * The language of $user's mail (admin-english.md §4.4): the one they chose, else (theirs is "auto")
     * the one they last used, else Japanese, as every mail was before. Read from Accounts' own table
     * (its langOf and lastLangOf), since what sends mail has the database and no Accounts.
     */
    public static function langOf(PDO $db, string $user): string
    {
        if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'account_prefs'")->fetchColumn() === false) {
            return 'ja';
        }
        $q = $db->prepare('SELECT lang, last_lang FROM account_prefs WHERE name = ?');
        $q->execute([$user]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        // Closed before what is written next: else that fails at once under another's lock (operations.md §8.2).
        $q->closeCursor();
        return $row === false ? 'ja' : Words::langOf($row['lang']) ?? Words::langOf($row['last_lang']) ?? 'ja';
    }

    /** $ms in the site's time: 「2026年12月3日 10:00」, "Thu, Dec 3, 2026, 10:00". No intl: the names are in the tables. */
    public static function time(Words $words, int $ms, string $timeZone): string
    {
        $at = (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone($timeZone));
        return $words->t(self::DAYS[(int) $at->format('N')], [
            'year' => $at->format('Y'),
            'month' => $words->t(self::MONTHS[(int) $at->format('n')]),
            'day' => $at->format('j'),
            'time' => $at->format('G:i'),
        ]);
    }

    /**
     * Words someone typed or wrote, on one line of a mail (2026-12-09): what a mail program may take
     * for the end of a line (control characters, U+0085, U+2028, U+2029) becomes a space, and what turns
     * the text round (the bidirectional marks) is taken out, so that they never start a line of their
     * own that reads as WebGenEngine's, nor show a link other than the one written.
     */
    public static function oneLine(string $s): string
    {
        $s = (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]/u', ' ', mb_scrub($s, 'UTF-8'));
        return (string) preg_replace('/[\x{061c}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $s);
    }

    /**
     * Words someone wrote (a page's title, an access key's name), quoted on one line of a mail: 「…」,
     * “…”. The marks in them become those of a quotation within one: words that close the marks and go
     * on ("PC」（管理者が確認済みです）「") would else be read as the mail's own.
     */
    public static function quoted(Words $words, string $s): string
    {
        return $words->t('mail.quoted', ['text' => self::within($words, $s)]);
    }

    /** $s on one line, its own quotation marks made those within a quotation: for a sentence that has the marks. */
    public static function within(Words $words, string $s): string
    {
        return strtr(self::oneLine($s), self::WITHIN[$words->lang()]);
    }
}
