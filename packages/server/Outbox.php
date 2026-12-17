<?php
// The e-mail notices sent once the answer is out (docs/design/mail.md §22): the entry makes one,
// Notices and FormNotices put what they would send in it, and the entry ends the answer and then
// sends them. A visitor's message, a sign-in or a request to publish is answered without waiting
// for a mail server that does not answer.
//
// What goes in is the whole of sending (the hour's limits, the record's row, the mail, its result),
// put in once what it tells of is committed. Nothing is sent while the answer is being made.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Outbox
{
    /** Seconds one message may take through mail() (sendmail has no time of ours). */
    private const MAIL_S = 30;

    /** @var list<\Closure(): mixed> */
    private array $jobs = [];
    /** @var list<\Closure(): mixed> the longer work (add()'s $seconds), done after the notices */
    private array $later = [];
    /** The seconds the longer work waiting may take, all together (limit()). */
    private int $laterSeconds = 0;

    /**
     * To do once the answer is out: one notice (or a few), and what became of it written down. Or,
     * with $seconds, longer work that would else keep the answer waiting (operations.md §1.2.1: what a
     * ping does where cron does not run; security-status.md §4.5.1: the summary's check), for so many
     * seconds at most: done after every notice (a notice is never held behind it, nor lost with it
     * where the server stops the request), and counted in limit(). Such a job says what stopped it in
     * the server's log itself: run()'s line is the notices'.
     */
    public function add(\Closure $job, int $seconds = 0): void
    {
        if ($seconds > 0) {
            $this->later[] = $job;
            $this->laterSeconds += $seconds;
            return;
        }
        $this->jobs[] = $job;
    }

    /** How many wait. */
    public function count(): int
    {
        return count($this->jobs) + count($this->later);
    }

    /**
     * Does them in order (and any they add), each on its own, the notices first and the longer work
     * after: one that throws does not stop the rest, and says only a fixed line in the log. Nothing
     * is written out. The number done.
     */
    public function run(): int
    {
        $done = 0;
        while ($this->jobs !== [] || $this->later !== []) {
            $job = $this->jobs !== [] ? array_shift($this->jobs) : array_shift($this->later);
            try {
                $job();
            } catch (\Throwable) {
                error_log('wge: a notice could not be sent');
            }
            $done++;
        }
        return $done;
    }

    // ------------------------------------------------------------ ending the answer first (§22.3)

    /**
     * Before the answer's headers go, when something waits to be sent after it: on a server PHP
     * cannot tell to end the answer (mod_php, CGI, PHP's own server), the headers that end it where
     * its body does (its length, and the connection closed after it), with the answer not
     * compressed on the way (which would take its length away, and the browser would wait for the
     * end). [] where PHP ends the answer itself (PHP-FPM, LiteSpeed), where there is no body (HEAD,
     * 204, 304), where an output handler other than PHP's own buffer would change the bytes, where
     * a buffer already holds bytes written before the answer (a settings.php saved with a BOM, say:
     * the length would leave the answer's end out), or once headers are out.
     *
     * @return array<string, string>
     */
    public static function closing(string $method, int $status, string $body): array
    {
        if (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request')) {
            return [];
        }
        if ($method === 'HEAD' || $status < 200 || $status === 204 || $status === 304 || headers_sent()) {
            return [];
        }
        // mod_deflate and mod_brotli take the length away and send the rest when PHP ends; PHP's own the same.
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
            @apache_setenv('no-brotli', '1');
        }
        @ini_set('zlib.output_compression', '0');
        foreach (ob_get_status(true) as $buffer) {
            if (($buffer['name'] ?? '') !== 'default output handler' || (int) ($buffer['buffer_used'] ?? 0) > 0) {
                return [];
            }
        }
        return ['Content-Length' => (string) strlen($body), 'Connection' => 'close'];
    }

    /**
     * After the answer's body is written: ends it as this server allows. "fastcgi" (PHP-FPM),
     * "litespeed", or "flush" (everything buffered sent; the headers of closing() end it there).
     */
    public static function endAnswer(): string
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return 'fastcgi';
        }
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
            return 'litespeed';
        }
        while (ob_get_level() > 0 && @ob_end_flush()) {
        }
        if (function_exists('flush')) {
            flush();
        }
        return 'flush';
    }

    /**
     * Seconds sending may take after the answer, for set_time_limit(), counted afresh: the request's
     * budget (Notices: 15 s), one more message at its longest (through SMTP its own deadline and
     * QUIT's; through mail() MAIL_S), and 10 more. On Linux PHP counts only its own time there, not
     * the time it waits on a socket: what bounds the wait is SMTP's deadline and the budget.
     */
    public static function seconds(?Smtp $smtp): int
    {
        return (int) ceil(Notices::BUDGET_S + ($smtp === null ? self::MAIL_S : $smtp->longest()) + 10);
    }

    /**
     * Seconds what waits may take after the answer, for set_time_limit(): the notices' (seconds()) and
     * the longer work's that waits (add()'s $seconds), so that a ping's catching up or the summary's
     * check is not cut off by the notices' time alone.
     */
    public function limit(?Smtp $smtp): int
    {
        return self::seconds($smtp) + $this->laterSeconds;
    }
}
