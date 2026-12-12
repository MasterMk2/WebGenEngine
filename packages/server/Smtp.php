<?php
// Sending e-mail through an SMTP server the operator names in settings.php (docs/design/mail.md §16),
// in place of PHP's mail(), for servers whose own mail is not taken well, or not there. A short
// sender of its own over stream_socket_client: no library, and only what the notices need.
//
// Always encrypted: STARTTLS on a plain connection, or TLS from the start; never a password before
// it. The server's certificate is always checked, against the authorities PHP trusts (openssl.cafile,
// openssl.capath, else OpenSSL's own), with its name the host's: there is no setting to turn that
// off. The password lives in settings.php, or in a file of its own that settings.php names
// (passwordFile, mail.md §16.5: kept out of what is copied with WebGenEngine's folder); it is never in
// an answer, the log, an exception's arguments, nor the database.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Smtp
{
    /** The ways of encrypting, and the port each has unless one is given. */
    public const SECURITY = ['starttls' => 587, 'tls' => 465];
    private const KEYS = ['host', 'port', 'security', 'user', 'password', 'passwordFile', 'timeout'];
    /** A password file larger than this is not read: a password is 512 bytes at most, with a BOM and a line end. */
    private const PASSWORD_FILE_BYTES = 4096;
    /**
     * A host name (letters, digits and hyphens, with dots): never a scheme, a port or a space. An IPv4
     * address passes too; its certificate must then name that address (few do).
     */
    private const HOST = '/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D';
    /** A line of a message at most, without its CRLF (RFC 5321 §4.5.3.1.6). */
    private const LINE = 998;
    /** How the client side of TLS may be: 1.2 or 1.3. */
    private const TLS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    private readonly ?string $password;
    /** The last reply's code, for the log line (never its text, which may name a recipient). */
    private string $code = '';

    /**
     * @param string $security "starttls" or "tls" (SECURITY)
     * @param int $timeout seconds to wait for each reply; the whole conversation, three times that
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $security,
        private readonly ?string $user,
        #[\SensitiveParameter] ?string $password,
        private readonly int $timeout = 10,
    ) {
        if (preg_match(self::HOST, $host) !== 1 || $port < 1 || $port > 65535 || !isset(self::SECURITY[$security]) || $timeout < 1 || $timeout > 60 || ($user === null) !== ($password === null)) {
            throw new \InvalidArgumentException('the SMTP settings are not as Smtp::fromSettings checks them');
        }
        $this->password = $password;
    }

    /**
     * The settings as settings.php writes them ("smtp"): null when there are none (mail() sends),
     * a Smtp, or why they cannot be used (for the log; never the password's value).
     *
     * The password is "password", or read from the file "passwordFile" names (mail.md §16.5): an
     * absolute path, read as plain text on every start (never required as PHP), outside $served.
     *
     * @param list<string> $served folders the web server hands out as they are (the site's): a password file in one is refused
     */
    public static function fromSettings(#[\SensitiveParameter] mixed $s, array $served = []): self|string|null
    {
        if ($s === null || $s === false || $s === '' || $s === []) {
            return null;
        }
        if (!is_array($s) || array_is_list($s)) {
            return 'smtp must be an array of host, port, security, user, password (or passwordFile) and timeout';
        }
        $unknown = array_diff(array_keys($s), self::KEYS);
        if ($unknown !== []) {
            return 'smtp has keys it does not know (' . substr((string) preg_replace('/[^A-Za-z0-9_-]/', '?', implode(', ', $unknown)), 0, 80) . '); it takes host, port, security, user, password (or passwordFile) and timeout';
        }
        $host = $s['host'] ?? null;
        if (!is_string($host) || preg_match(self::HOST, $host) !== 1) {
            return 'smtp: host must be a host name, such as smtp.example.jp';
        }
        $security = $s['security'] ?? 'starttls';
        if (!is_string($security) || !isset(self::SECURITY[$security])) {
            return 'smtp: security must be "starttls" or "tls" (there is no way without encryption)';
        }
        $port = $s['port'] ?? self::SECURITY[$security];
        if (!is_int($port) || $port < 1 || $port > 65535) {
            return 'smtp: port must be a number from 1 to 65535';
        }
        $timeout = $s['timeout'] ?? 10;
        if (!is_int($timeout) || $timeout < 1 || $timeout > 60) {
            return 'smtp: timeout must be a number of seconds from 1 to 60';
        }
        $user = $s['user'] ?? null;
        $password = $s['password'] ?? null;
        $file = $s['passwordFile'] ?? null;
        $user = $user === '' ? null : $user;
        $password = $password === '' ? null : $password;
        $file = $file === '' ? null : $file;
        if ($password !== null && $file !== null) {
            return 'smtp: password and passwordFile go one or the other, never both';
        }
        $fromFile = $file !== null;
        if ($fromFile) {
            $password = self::readPasswordFile($file, $served);
            if (is_array($password)) {
                return $password[0];
            }
        }
        if (($user === null) !== ($password === null)) {
            return $fromFile ? 'smtp: user and passwordFile go together (both, or neither)' : 'smtp: user and password go together (both, or neither)';
        }
        if ($user !== null && (!is_string($user) || strlen($user) > 254 || preg_match('/[\x00-\x1f\x7f]/', $user) === 1 || !mb_check_encoding($user, 'UTF-8'))) {
            return 'smtp: user must be one line of at most 254 bytes';
        }
        if ($password !== null && (!is_string($password) || strlen($password) > 512 || preg_match('/[\x00-\x1f\x7f]/', $password) === 1 || !mb_check_encoding($password, 'UTF-8'))) {
            return $fromFile
                ? 'smtp: passwordFile must hold one line of at most 512 bytes in UTF-8 (one line end at its end is taken off)'
                : 'smtp: password must be one line of at most 512 bytes';
        }
        return new self($host, $port, $security, $user, $password, $timeout);
    }

    /**
     * The password in the file passwordFile names (mail.md §16.5), or [why not] (for the log: never
     * the value, nor a part of it). A UTF-8 BOM at its start and one line end at its end (LF or CRLF,
     * as editors leave them) are taken off; whatever else it holds is the password, and is checked as
     * one written in settings.php is. Read on every start, so a file changed is used at once.
     *
     * @param list<string> $served
     * @return string|array{0: string}
     */
    private static function readPasswordFile(mixed $file, array $served): string|array
    {
        // Absolute: cron and the web run from different folders, and a relative path would be read from
        // each. A drive's letter on Windows only: elsewhere "C:/…" is a folder named "C:" wherever PHP
        // runs (the review of #257, info 5).
        $absolute = PHP_OS_FAMILY === 'Windows' ? '#^(?:/|[A-Za-z]:[\\\\/])#' : '#^/#';
        if (!is_string($file) || strlen($file) > 4096 || str_contains($file, "\0") || preg_match($absolute, $file) !== 1) {
            return ['smtp: passwordFile must be the absolute path of a file that holds the password, such as /run/secrets/smtp-password'];
        }
        clearstatcache(true, $file);
        // A folder (Docker makes one where the file it is to mount is missing), a link to nothing, a
        // file PHP may not read (its rights, open_basedir): all the same reason, said without a value.
        if (!@is_file($file) || !@is_readable($file)) {
            return ['smtp: passwordFile cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)'];
        }
        $size = @filesize($file);
        if ($size === false || $size > self::PASSWORD_FILE_BYTES) {
            return ['smtp: passwordFile is larger than a password can be (at most 512 bytes)'];
        }
        // A file anyone may fetch from the site is no place for it: the site's folder is served as it is.
        if (self::inside($file, $served)) {
            return ['smtp: passwordFile is inside the site\'s folder (siteDir), which the web server hands out as it is; put it outside'];
        }
        // No further than a password can be: a file may say it is empty and hold more (those of /proc),
        // or grow after its size was read (the review of #257, low 1).
        $text = @file_get_contents($file, false, null, 0, self::PASSWORD_FILE_BYTES + 1);
        if (!is_string($text)) {
            return ['smtp: passwordFile cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)'];
        }
        if (strlen($text) > self::PASSWORD_FILE_BYTES) {
            return ['smtp: passwordFile is larger than a password can be (at most 512 bytes)'];
        }
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $text = str_ends_with($text, "\r\n") ? substr($text, 0, -2) : (str_ends_with($text, "\n") ? substr($text, 0, -1) : $text);
        if ($text === '') {
            return ['smtp: passwordFile is empty'];
        }
        return $text;
    }

    /**
     * Whether $file is in one of $folders, by where it leads (its real path) and where it is itself
     * (its folder's real path and its own name: a link in the site's folder is served there whatever
     * it leads to; the review of #257, low 2). Each place's folders are walked up to the root and
     * compared by their device and inode, so that a folder written in other letters where case is not
     * told apart, or seen at another path through a mount, is the same folder (low 3); where a system
     * gives no inodes (0), by their real paths, letters' case aside on Windows. A folder that is not
     * there refuses nothing.
     *
     * @param list<string> $folders
     */
    private static function inside(string $file, array $folders): bool
    {
        $marks = [];
        $paths = [];
        foreach ($folders as $folder) {
            $top = @realpath($folder);
            $stat = $top === false ? false : @stat($top);
            if ($stat === false) {
                continue;
            }
            if ((int) $stat['ino'] > 0) {
                $marks[$stat['dev'] . ':' . $stat['ino']] = true;
            }
            $paths[] = rtrim($top, '/\\') . DIRECTORY_SEPARATOR;
        }
        $dir = @realpath(dirname($file));
        $places = array_unique(array_filter([@realpath($file), $dir === false ? false : rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . basename($file)], 'is_string'));
        $fold = static fn (string $p): string => PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
        foreach ($places as $place) {
            foreach ($paths as $path) {
                if (str_starts_with($fold($place), $fold($path))) {
                    return true;
                }
            }
            for ($up = dirname($place); $marks !== []; $up = dirname($up)) {
                $stat = @stat($up);
                if ($stat !== false && (int) $stat['ino'] > 0 && isset($marks[$stat['dev'] . ':' . $stat['ino']])) {
                    return true;
                }
                if (dirname($up) === $up) {
                    break;
                }
            }
        }
        return false;
    }

    /** The name it signs in with, or null (an address, often: the sender then, mail.md §16.1). */
    public function user(): ?string
    {
        return $this->user;
    }

    /** What the screen shows: where, and how; never the name nor the password. @return array{host: string, port: int, security: string, auth: bool} */
    public function shown(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'security' => $this->security, 'auth' => $this->user !== null];
    }

    /** Seconds one message may take at most: the conversation's deadline, and QUIT's 2 (mail.md §22.3). */
    public function longest(): float
    {
        return 3 * $this->timeout + min(2.0, (float) $this->timeout);
    }

    /** As shown(): what var_dump and print_r see, never the password. */
    public function __debugInfo(): array
    {
        return $this->shown();
    }

    /**
     * Why PHP here cannot speak SMTP over TLS, or null: "smtp-no-tls" (no openssl extension),
     * "smtp-no-socket" (stream_socket_client or stream_socket_enable_crypto turned off). Whether the
     * server answers is known only by sending.
     */
    public function problem(): ?string
    {
        if (!extension_loaded('openssl')) {
            return 'smtp-no-tls';
        }
        if (!function_exists('stream_socket_client') || !function_exists('stream_socket_enable_crypto')) {
            return 'smtp-no-socket';
        }
        return null;
    }

    /**
     * What Mail hands a message to, in place of mail() (Mail's transport): the same arguments, the
     * headers mail() and sendmail add made here (Date, Message-ID, To, Subject), then delivered.
     * Answers true, or why not ("smtp-…").
     *
     * @return \Closure(string, string, string, array<string, string>, string): (true|string)
     */
    public function transport(): \Closure
    {
        return function (string $to, string $subject, string $body, array $headers, string $params): true|string {
            $from = str_starts_with($params, '-f') ? substr($params, 2) : '';
            $recipients = array_values(array_filter(array_map('trim', explode(',', $to)), static fn (string $a): bool => $a !== ''));
            return $this->deliver($from, $recipients, self::compose($to, $subject, $body, $headers, $from));
        };
    }

    /**
     * A message as it goes after DATA: Date, From, To, Subject and Message-ID first, then Mail's
     * other headers, a blank line and the body. Lines end in CRLF.
     *
     * @param array<string, string> $headers as Mail::message() gives them (From among them)
     */
    public static function compose(string $to, string $subject, string $body, array $headers, string $from, ?int $time = null): string
    {
        $domain = (string) substr((string) strrchr($from, '@'), 1);
        $lines = [
            'Date: ' . gmdate('D, d M Y H:i:s', $time ?? time()) . ' +0000',
            'From: ' . ($headers['From'] ?? '<' . $from . '>'),
            'To: ' . $to,
            'Subject: ' . $subject,
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . ($domain === '' ? 'localhost' : $domain) . '>',
        ];
        foreach ($headers as $name => $value) {
            if ($name !== 'From') {
                $lines[] = $name . ': ' . $value;
            }
        }
        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /**
     * The message as DATA sends it, or null when it cannot go as it is: every line end CRLF (a lone
     * CR or LF too), a line that starts with "." given another (RFC 5321 §4.5.2), ending in CRLF.
     * ASCII only, and no line longer than 998 bytes: nothing is folded or changed in meaning here.
     */
    public static function data(string $message): ?string
    {
        if (preg_match('/[\x00\x80-\xff]/', $message) === 1) {
            return null;
        }
        $lines = explode("\r\n", (string) preg_replace('/\r\n|\r|\n/', "\r\n", $message));
        if (end($lines) === '') {
            array_pop($lines);
        }
        foreach ($lines as $i => $line) {
            if (strlen($line) > self::LINE) {
                return null;
            }
            if (str_starts_with($line, '.')) {
                $lines[$i] = '.' . $line;
            }
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Sends $message (headers and body) from $from to each of $to: true once the server took it
     * (which is not that it arrived), else why not. One recipient refused, and nothing is sent.
     * The log has one fixed line on failure: the reason and the last reply's code only.
     *
     * @param list<string> $to
     */
    public function deliver(string $from, array $to, string $message): true|string
    {
        $this->code = '';
        $reason = $this->problem() ?? $this->talk($from, $to, $message);
        if ($reason !== null) {
            error_log('wge: e-mail could not be sent by SMTP: ' . $reason . ($this->code !== '' ? ' (' . $this->code . ')' : ''));
            return $reason;
        }
        return true;
    }

    // The conversation (mail.md §16.2): null when the message was taken, else the reason.
    private function talk(string $from, array $to, string $message): ?string
    {
        $data = self::data($message);
        $plain = static fn (string $a): bool => preg_match('/^[\x21-\x7e]+@[\x21-\x7e]+$/D', $a) === 1 && strpbrk($a, '<>') === false;
        if ($data === null || !$plain($from) || $to === [] || array_filter($to, static fn ($a): bool => !is_string($a) || !$plain($a)) !== []) {
            return 'smtp-message';
        }
        $deadline = microtime(true) + 3 * $this->timeout;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->host,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => self::TLS,
        ]]);
        // TLS from the start is begun here too, after connecting: so a connection refused and a
        // certificate not trusted are told apart. Connecting is within the whole's time too.
        $fp = @stream_socket_client('tcp://' . $this->host . ':' . $this->port, $errno, $errstr, max(0.001, min((float) $this->timeout, $deadline - microtime(true))), STREAM_CLIENT_CONNECT, $context);
        if ($fp === false) {
            return 'smtp-connect';
        }
        try {
            if ($this->security === 'tls' && !$this->encrypt($fp, $deadline)) {
                return 'smtp-tls';
            }
            $greeting = $this->reply($fp, $deadline);
            if (is_string($greeting)) {
                return $greeting;
            }
            if ($greeting[0] !== 220) {
                return 'smtp-rejected';
            }
            $helo = 'EHLO ' . ($this->heloName($from));
            $caps = $this->command($fp, $helo, [250], $deadline, 'smtp-rejected');
            if (is_string($caps)) {
                return $caps;
            }
            if ($this->security === 'starttls') {
                if (!isset(self::capabilities($caps)['STARTTLS'])) {
                    $this->quit($fp);
                    return 'smtp-no-starttls';
                }
                $started = $this->command($fp, 'STARTTLS', [220], $deadline, 'smtp-no-starttls');
                if (is_string($started)) {
                    return $started;
                }
                // Bytes already come after the 220 came in the clear: whoever is in between may have put
                // the replies to come there, to be read as if encrypted (RFC 3207 §4.2, CVE-2011-0411).
                if ((stream_get_meta_data($fp)['unread_bytes'] ?? 0) !== 0) {
                    return 'smtp-protocol';
                }
                if (!$this->encrypt($fp, $deadline)) {
                    return 'smtp-tls';
                }
                // What the server said before encrypting is forgotten (RFC 3207 §4.2).
                $caps = $this->command($fp, $helo, [250], $deadline, 'smtp-rejected');
                if (is_string($caps)) {
                    return $caps;
                }
            }
            if ($this->user !== null && ($why = $this->authenticate($fp, self::capabilities($caps), $deadline)) !== null) {
                return $why;
            }
            foreach (['MAIL FROM:<' . $from . '>', ...array_map(static fn (string $a): string => 'RCPT TO:<' . $a . '>', $to)] as $line) {
                $done = $this->command($fp, $line, [250, 251], $deadline, 'smtp-rejected');
                if (is_string($done)) {
                    $this->quit($fp);
                    return $done;
                }
            }
            $ready = $this->command($fp, 'DATA', [354], $deadline, 'smtp-rejected');
            if (is_string($ready)) {
                $this->quit($fp);
                return $ready;
            }
            $taken = $this->command($fp, $data . '.', [250], $deadline, 'smtp-rejected');
            if (is_string($taken)) {
                return $taken;
            }
            $this->quit($fp);
            return null;
        } finally {
            @fclose($fp);
        }
    }

    // AUTH PLAIN where the server offers it, else LOGIN (RFC 4954); only ever after TLS.
    private function authenticate($fp, array $caps, float $deadline): ?string
    {
        $ways = $caps['AUTH'] ?? [];
        if (in_array('PLAIN', $ways, true)) {
            $done = $this->command($fp, 'AUTH PLAIN ' . base64_encode("\0" . $this->user . "\0" . $this->password), [235], $deadline, 'smtp-auth');
            return is_string($done) ? $done : null;
        }
        if (in_array('LOGIN', $ways, true)) {
            foreach ([['AUTH LOGIN', 334], [base64_encode((string) $this->user), 334], [base64_encode((string) $this->password), 235]] as [$line, $code]) {
                $done = $this->command($fp, $line, [$code], $deadline, 'smtp-auth');
                if (is_string($done)) {
                    return $done;
                }
            }
            return null;
        }
        $this->quit($fp);
        return 'smtp-auth';
    }

    /**
     * The server's extensions from an EHLO reply: STARTTLS, and AUTH with its mechanisms.
     *
     * @param list<string> $lines
     * @return array<string, list<string>>
     */
    private static function capabilities(array $lines): array
    {
        $caps = [];
        foreach (array_slice($lines, 1) as $line) {
            $words = preg_split('/[\s=]+/', strtoupper(trim($line))) ?: [];
            $name = array_shift($words);
            if ($name !== null && $name !== '') {
                $caps[$name] = array_merge($caps[$name] ?? [], $words);
            }
        }
        return $caps;
    }

    // The name said in EHLO: the sender's domain (a name the server may look up), else "localhost".
    private function heloName(string $from): string
    {
        $domain = (string) substr((string) strrchr($from, '@'), 1);
        return preg_match(self::HOST, $domain) === 1 ? $domain : 'localhost';
    }

    // Begins TLS on the connection, the certificate checked (the context's ssl options). Without
    // blocking, so a server sending its part a byte at a time cannot keep it past the whole's time.
    private function encrypt($fp, float $deadline): bool
    {
        stream_set_blocking($fp, false);
        try {
            while (true) {
                $done = @stream_socket_enable_crypto($fp, true, self::TLS);
                if ($done !== 0) {
                    return $done === true;
                }
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    return false;
                }
                // Until there is something to read, or briefly (the handshake may want to write).
                $read = [$fp];
                $none = null;
                $wait = min($left, 0.2);
                @stream_select($read, $none, $none, (int) floor($wait), (int) (($wait - floor($wait)) * 1_000_000));
            }
        } finally {
            stream_set_blocking($fp, true);
        }
    }

    /**
     * Writes a line and reads the reply: its lines when the code is one of $codes, else $refused
     * (or the reason the reply did not come). $line may be the AUTH lines: never in a trace.
     *
     * @param list<int> $codes
     * @return list<string>|string
     */
    private function command($fp, #[\SensitiveParameter] string $line, array $codes, float $deadline, string $refused): array|string
    {
        $out = $line . "\r\n";
        while ($out !== '') {
            $this->waitFor($fp, $deadline);
            $written = @fwrite($fp, $out);
            if ($written === false || $written === 0) {
                return stream_get_meta_data($fp)['timed_out'] ? 'smtp-timeout' : 'smtp-protocol';
            }
            $out = substr($out, $written);
        }
        $reply = $this->reply($fp, $deadline);
        if (is_string($reply)) {
            return $reply;
        }
        return in_array($reply[0], $codes, true) ? $reply[1] : $refused;
    }

    /**
     * One reply: "NNN-…" lines, then "NNN …" (RFC 5321 §4.2.1). [code, lines' texts], or why not:
     * "smtp-timeout" (nothing in time), "smtp-protocol" (not a reply, or the connection ended).
     *
     * @return array{0: int, 1: list<string>}|string
     */
    private function reply($fp, float $deadline): array|string
    {
        $lines = [];
        $code = null;
        while (count($lines) < 100) {
            $line = $this->line($fp, $deadline);
            if (!is_string($line)) {
                return $line === null ? 'smtp-timeout' : 'smtp-protocol';
            }
            // The code alone ("250") is a last line too.
            if (preg_match('/^([2-5][0-9]{2})(?:([ -])(.*?))?\r?\n$/D', $line, $m) !== 1 || ($code !== null && $m[1] !== $code)) {
                return 'smtp-protocol';
            }
            $code = $m[1];
            $this->code = $code;
            $lines[] = $m[3] ?? '';
            if (($m[2] ?? '') !== '-') {
                return [(int) $code, $lines];
            }
        }
        return 'smtp-protocol';
    }

    /**
     * One line, read a byte at a time so that each wait is the time left (fgets waits anew for each
     * piece that comes, and a server sending a byte at a time would keep it past the whole's time:
     * the safety review, 2026-12-10). The line with its end; null when the time ran out; false when
     * the connection ended, or the line is too long to be a reply's.
     */
    private function line($fp, float $deadline): string|false|null
    {
        $line = '';
        while (strlen($line) < 2048) {
            if (microtime(true) >= $deadline) {
                return null;
            }
            $this->waitFor($fp, $deadline);
            $byte = @fread($fp, 1);
            if ($byte === false || $byte === '') {
                return stream_get_meta_data($fp)['timed_out'] ? null : false;
            }
            $line .= $byte;
            if ($byte === "\n") {
                return $line;
            }
        }
        return false;
    }

    // Waits at most a reply's time, and never past the whole conversation's.
    private function waitFor($fp, float $deadline): void
    {
        $left = max(0.001, min((float) $this->timeout, $deadline - microtime(true)));
        stream_set_timeout($fp, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
    }

    // QUIT, briefly (2 seconds at most, however its reply comes): the message's fate is settled already.
    private function quit($fp): void
    {
        $until = microtime(true) + min(2.0, (float) $this->timeout);
        $this->waitFor($fp, $until);
        if (@fwrite($fp, "QUIT\r\n") !== false) {
            $this->line($fp, $until);
        }
    }
}
