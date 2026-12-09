<?php
// Sending e-mail from the server (docs/design/mail.md): PHP's mail(), which Japan's rental servers
// let a site use, handing the message to the server's own mail program (sendmail), or an SMTP server
// the operator named (Smtp.php, mail.md §16). One sender for what WebGenEngine tells people: a contact
// form's message has come (FormNotices.php), a sign-in from a new browser and a page asked to be
// published (Notices.php).
//
// Everything is encoded here rather than by mb_send_mail(), whose encoding follows the server's
// mbstring.language (ISO-2022-JP where it is "Japanese", which loses characters outside JIS):
// the subject and the sender's name as RFC 2047 encoded words in UTF-8, on one line; the body in
// UTF-8, as base64. A header's value never holds a line end or another control character, and the
// addresses are narrower than the standard allows, so nothing typed on the site becomes a header.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Mail
{
    /** An address this sends to or from: plain letters, digits and . _ + - before the @ (mail.md §2). */
    private const ADDRESS = '/^(?=.{3,254}$)[A-Za-z0-9_+-]+(?:\.[A-Za-z0-9_+-]+)*@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+(?:[A-Za-z][A-Za-z0-9-]{0,61}[A-Za-z0-9]|xn--[A-Za-z0-9-]{1,59})$/D';
    /** A subject is cut to this many characters: in encoded words it then stays within a line's 998. */
    public const MAX_SUBJECT = 140;
    /** Bytes of text in one encoded word: 60 characters of base64, 72 with the =?UTF-8?B? and ?=. */
    private const WORD_BYTES = 45;

    /** @var \Closure(string, string, string, array<string, string>, string): bool */
    private readonly \Closure $transport;
    private readonly bool $own;

    /**
     * @param string|null $from the sender's address (Mail::fromSetting); null: none could be made
     * @param string $name the sender's name as people see it (the site's name)
     * @param \Closure|null $transport what hands a message over, as mail() takes it (tests catch it here)
     * @param Smtp|null $smtp the SMTP server the operator named, in place of mail() (mail.md §16)
     */
    public function __construct(
        private readonly ?string $from,
        private readonly string $name = '',
        ?\Closure $transport = null,
        private readonly ?Smtp $smtp = null,
    ) {
        if ($from !== null && !self::validAddress($from)) {
            throw new \InvalidArgumentException('the sender\'s address must be a plain address');
        }
        $this->own = $transport === null && $smtp === null;
        $this->transport = $transport ?? $smtp?->transport() ?? static fn (string $to, string $subject, string $body, array $headers, string $params): bool => mail($to, $subject, $body, $headers, $params);
    }

    /** Whether $address is one this sends to or from: ASCII, no quotes, no spaces, a domain with a dot. */
    public static function validAddress(string $address): bool
    {
        return preg_match(self::ADDRESS, $address) === 1 && !preg_match('/\.\.|^\.|\.@|@-|-\./', $address);
    }

    /**
     * The sender's address from the setting (mailFrom, WGE_MAIL_FROM), or else noreply@ the site's
     * domain (its host without "www."): an address of the site's own domain, whose SPF record (the
     * servers that may send its mail) is the one a receiving server checks (mail.md §3). Null when
     * the setting is not an address, or the site's host is not a domain name (an IP, localhost).
     */
    public static function fromSetting(string $setting, ?string $siteUrl): ?string
    {
        if ($setting !== '') {
            return self::validAddress($setting) ? $setting : null;
        }
        if ($siteUrl === null || preg_match('#^https?://([^/:?\#\[\]]+)#i', $siteUrl, $m) !== 1) {
            return null;
        }
        $host = strtolower($m[1]);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        $address = 'noreply@' . $host;
        return self::validAddress($address) ? $address : null;
    }

    public function from(): ?string
    {
        return $this->from;
    }

    /**
     * Whether this server can hand mail over: a sender's address, PHP's mail() not turned off, and a
     * mail program to hand it to (sendmail_path). The program is looked for only where PHP may look
     * (no open_basedir): elsewhere it is taken to be there. Ready says the server takes messages,
     * not that they arrive (mail.md §5).
     *
     * Through SMTP (mail.md §16.3), also "via" and where it sends ("smtp"), and the reasons of
     * Smtp::problem; without it, the answer is as it always was.
     *
     * @return array{ready: bool, reason: string|null, from: string|null, via?: string, smtp?: array}
     */
    public function state(): array
    {
        $reason = $this->from === null ? 'no-from'
            : ($this->own ? self::environment(function_exists('mail'), (string) ini_get('sendmail_path'), PHP_OS_FAMILY, (string) ini_get('open_basedir')) : $this->smtp?->problem());
        return ['ready' => $reason === null, 'reason' => $reason, 'from' => $this->from] + ($this->smtp === null ? [] : ['via' => 'smtp', 'smtp' => $this->smtp->shown()]);
    }

    /**
     * Why PHP here cannot hand mail over, or null: "no-mail-function" (mail() is among the
     * disable_functions), "no-sendmail" (no sendmail_path where there must be one), "no-sendmail-program"
     * (sendmail_path names a program that is not there).
     */
    public static function environment(bool $mailFunction, string $sendmailPath, string $os, string $openBasedir): ?string
    {
        if (!$mailFunction) {
            return 'no-mail-function';
        }
        // On Windows PHP speaks SMTP itself (php.ini's SMTP): nothing to look for here.
        if ($os === 'Windows') {
            return null;
        }
        $program = strtok(trim($sendmailPath), " \t");
        if ($program === false || $program === '') {
            return 'no-sendmail';
        }
        if (str_starts_with($program, '/') && trim($openBasedir) === '' && !@is_file($program)) {
            return 'no-sendmail-program';
        }
        return null;
    }

    /**
     * Hands a message to the server's mail program: true when it took it (which is not that it
     * arrived), else the reason, "not-ready" or "mail-failed" (through SMTP, its own "smtp-…",
     * mail.md §16.4). The subject and the name are one line each, and the extra headers only
     * Reply-To with a plain address; anything else is refused.
     *
     * @param list<string> $to
     * @param array{Reply-To?: string} $extra
     */
    public function send(array $to, string $subject, string $body, array $extra = []): true|string
    {
        if ($this->state()['ready'] === false) {
            return 'not-ready';
        }
        [$toLine, $subjectLine, $encoded, $headers, $params] = $this->message($to, $subject, $body, $extra);
        try {
            $sent = ($this->transport)($toLine, $subjectLine, $encoded, $headers, $params);
            return $sent === true ? true : (is_string($sent) && str_starts_with($sent, 'smtp-') ? $sent : 'mail-failed');
        } catch (\Throwable) {
            return 'mail-failed';
        }
    }

    /**
     * What mail() is given: the recipients, the encoded subject, the body in base64, the headers and
     * the envelope's sender (-f, where bounces go). Refuses (InvalidArgumentException) a recipient or
     * a Reply-To that is not a plain address, and a line end or control character in a header's text.
     *
     * @param list<string> $to
     * @param array{Reply-To?: string} $extra
     * @return array{0: string, 1: string, 2: string, 3: array<string, string>, 4: string}
     */
    public function message(array $to, string $subject, string $body, array $extra = []): array
    {
        if ($this->from === null) {
            throw new \InvalidArgumentException('no sender\'s address');
        }
        if ($to === [] || array_filter($to, static fn ($a): bool => !is_string($a) || !self::validAddress($a)) !== []) {
            throw new \InvalidArgumentException('every recipient must be a plain address');
        }
        if (array_diff(array_keys($extra), ['Reply-To']) !== [] || (isset($extra['Reply-To']) && !self::validAddress($extra['Reply-To']))) {
            throw new \InvalidArgumentException('the only extra header is Reply-To, with a plain address');
        }
        foreach ([$subject, $this->name] as $text) {
            if (preg_match('/[\x00-\x1f\x7f]/', $text) === 1 || !mb_check_encoding($text, 'UTF-8')) {
                throw new \InvalidArgumentException('a header\'s text must be one line of UTF-8');
            }
        }
        if (!mb_check_encoding($body, 'UTF-8')) {
            throw new \InvalidArgumentException('the body must be UTF-8');
        }
        if (mb_strlen($subject, 'UTF-8') > self::MAX_SUBJECT) {
            $subject = mb_substr($subject, 0, self::MAX_SUBJECT - 1, 'UTF-8') . '…';
        }
        $headers = [
            'From' => ($this->name === '' ? '' : self::encodeWords($this->name) . ' ') . '<' . $this->from . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
            // An automatic message: out-of-office replies are not sent back to it (RFC 3834).
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ] + $extra;
        $lines = str_replace(["\r\n", "\r"], "\n", $body);
        return [implode(', ', $to), self::encodeWords($subject), rtrim(chunk_split(base64_encode($lines), 76, "\r\n")), $headers, '-f' . $this->from];
    }

    /**
     * Text for a header (the subject, a name): as it is when it is plain ASCII words (letters, digits,
     * spaces and the signs a name may have without quotes, RFC 5322's atext, but = and ?), else
     * RFC 2047 encoded words in UTF-8 (base64), each at most 75 characters, separated by spaces on
     * one line (no folding: a line end is never written into a header). A character is never split
     * between words. So a name with a comma or an @ never reads as another address.
     */
    public static function encodeWords(string $text): string
    {
        if (preg_match('/^[A-Za-z0-9 !#$%&\'*+\-\/^_`{|}~]*$/D', $text) === 1) {
            return $text;
        }
        $words = [];
        $chunk = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            if (strlen($chunk) + strlen($char) > self::WORD_BYTES) {
                $words[] = $chunk;
                $chunk = '';
            }
            $chunk .= $char;
        }
        if ($chunk !== '') {
            $words[] = $chunk;
        }
        return implode(' ', array_map(static fn (string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }
}
