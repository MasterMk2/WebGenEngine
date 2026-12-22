<?php
// The server's words in a language (docs/design/admin-english.md): the tables of
// words/<language>/<group>.json beside this file, as the editor's words.mjs reads its own. A word is
// text (t); in HTML (html) its own text and the text it is given are escaped, and only HTML made by
// the code (Html) goes in as it is (§3.2). A word the language lacks is the Japanese one; one Japanese
// lacks too is its key (§2.4). The language of a request (forRequest) only picks the words: it is
// never a right, and it names a file only once it is one WGE has (§3.3).
// The words of the parser and the writers of HTML (packages/source, whose JS says them too) are in a table
// beside them (packages/source/words, §36), found here like any other; they are said by say() (below).
// The code far from a request (Data, Plugins, the import) says its words with say(), in the language the
// entry set for the request (speak()): only for what is answered at once. What is kept (a report, a
// problem in the database, a mail waiting) is kept as keep() makes it, a key and what fills it, and
// read() says it in the language of whoever reads it (§5, §30); and what goes on the published site is
// never said here (§4.6).

declare(strict_types=1);

namespace WebGenEngine\Server;

use WebGenEngine\Source\Messages;

require_once __DIR__ . '/../source/php/Messages.php';

/** HTML the code made (its text escaped as it was put together): put into a word as it is. */
final class Html
{
    public function __construct(public readonly string $html)
    {
    }
}

final class Words
{
    /** The languages WGE has words in: anything else is "auto". */
    public const LANGS = ['ja', 'en'];
    /** The cookie that keeps a choice of language (made before signing in, or the person's). */
    public const COOKIE = 'wge_lang';
    /** The header the editor tells its language in, with every request (admin-english.md §4.3). */
    public const HEADER = 'x-wge-lang';
    /** The tables of packages/source, for a group the folder of these words has not. */
    private const SOURCE = __DIR__ . '/../source/words';
    /** A group's name, a file's: no path in it. */
    private const GROUP = '/^[a-z0-9-]+$/D';
    private const PLACE = '/\{([A-Za-z][A-Za-z0-9]*)\}/';

    /** @var array<string, array<string, mixed>> the tables read, by "<folder>|<language>|<group>" */
    private static array $read = [];

    /** The words the request (or the command) under way is answered in: speak(). Null: Japanese. */
    private static ?self $now = null;

    /** The language: one WGE has, whatever was given (the review of #284, information 4). */
    private readonly string $lang;

    public function __construct(string $lang = 'ja', private readonly string $dir = __DIR__ . '/words')
    {
        $this->lang = self::langOf($lang) ?? 'ja';
    }

    /** $value when it is a language WGE has, else null. */
    public static function langOf(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::LANGS, true) ? $value : null;
    }

    /**
     * The first of the languages an Accept-Language header prefers that WGE has, else English. No
     * header at all (a tool, a test, cron), or one that names no language ("*": what Node's fetch sends
     * when it is told nothing, as an app in front may), is Japanese, as every answer was before
     * (admin-english.md §4.3).
     */
    public static function fromBrowser(string $accept): string
    {
        $ranked = [];
        $named = false;
        foreach (explode(',', $accept) as $i => $part) {
            $bits = explode(';', trim($part));
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^\s*q=([0-9.]+)\s*$/D', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            $base = strtolower(explode('-', trim($bits[0]))[0]);
            $named = $named || !in_array($base, ['', '*'], true);
            if ($q > 0 && self::langOf($base) !== null) {
                $ranked[] = [$q, -$i, $base];
            }
        }
        rsort($ranked);
        return $ranked[0][2] ?? ($named ? 'en' : 'ja');
    }

    /** The cookie's language in a Cookie header, or null. */
    public static function cookieLang(string $cookies): ?string
    {
        foreach (explode(';', $cookies) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($name === self::COOKIE) {
                return self::langOf($value);
            }
        }
        return null;
    }

    /**
     * A request's words: the language its header names (the editor's), else its cookie's, else the
     * browser's (§4.3). Each is taken only when it is one WGE has.
     *
     * @param array<string, string> $headers by lower-case name
     */
    public static function forRequest(array $headers, string $dir = __DIR__ . '/words'): self
    {
        $lang = self::langOf($headers[self::HEADER] ?? null)
            ?? self::cookieLang((string) ($headers['cookie'] ?? ''))
            ?? self::fromBrowser((string) ($headers['accept-language'] ?? ''));
        return new self($lang, $dir);
    }

    /** forRequest() from PHP's $_SERVER, which every way of running PHP fills (getallheaders() is not always there). */
    public static function forServer(array $server): self
    {
        $headers = [self::HEADER => 'HTTP_X_WGE_LANG', 'cookie' => 'HTTP_COOKIE', 'accept-language' => 'HTTP_ACCEPT_LANGUAGE'];
        return self::forRequest(array_filter(array_map(static fn (string $name): mixed => $server[$name] ?? null, $headers), is_string(...)));
    }

    /** The words in $lang (one WGE has, else Japanese): for a mail to someone, or cron's. */
    public static function in(?string $lang, string $dir = __DIR__ . '/words'): self
    {
        return new self(self::langOf($lang) ?? 'ja', $dir);
    }

    /** Answers in $words from here on; those of before come back, to be put back in a finally. */
    public static function speak(?self $words): ?self
    {
        $before = self::$now;
        self::$now = $words;
        return $before;
    }

    /** The words of now: the request's, Japanese where no entry set any. */
    public static function now(): self
    {
        return self::$now ??= new self('ja');
    }

    /** One word in the language of now, for what is answered at once; never for what is kept (keep()). */
    public static function say(string $key, array $values = []): string
    {
        return self::now()->t($key, $values);
    }

    /**
     * One word as it is kept (in the database, a file), for read() to say later: its key and what fills
     * it. A value may be a word kept itself.
     *
     * @param array<string, string|int|array{word: string, with: array<string, mixed>}> $values
     * @return array{word: string, with: array<string, mixed>}
     */
    public static function keep(string $key, array $values = []): array
    {
        return ['word' => $key, 'with' => $values];
    }

    /** What keep() kept, in this language; a string kept before there was keep(), as it is (Japanese). */
    public function read(mixed $kept): string
    {
        if (is_string($kept) || is_int($kept)) {
            return (string) $kept;
        }
        if (!is_array($kept) || !is_string($kept['word'] ?? null) || !is_array($kept['with'] ?? null)) {
            return '';
        }
        return $this->t($kept['word'], array_map(fn (mixed $v): string|int => is_int($v) ? $v : $this->read($v), $kept['with']));
    }

    public function lang(): string
    {
        return $this->lang;
    }

    /** One word, its {name}s filled with $values as text, once (a value's own braces are not read). */
    public function t(string $key, array $values = []): string
    {
        return preg_replace_callback(self::PLACE, static fn (array $m): string => array_key_exists($m[1], $values) && !$values[$m[1]] instanceof Html ? (string) $values[$m[1]] : $m[0], $this->lookup($key, $values['count'] ?? null));
    }

    /**
     * One word in HTML: its text escaped, each {name} filled with its value escaped, or, an Html, as it
     * is (the code made it). The table never holds HTML.
     */
    public function html(string $key, array $values = []): string
    {
        $text = $this->lookup($key, $values['count'] ?? null);
        $out = '';
        $at = 0;
        preg_match_all(self::PLACE, $text, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($found as $m) {
            [$whole, $start] = $m[0];
            $out .= self::escape(substr($text, $at, $start - $at));
            $name = $m[1][0];
            $value = array_key_exists($name, $values) ? $values[$name] : $whole;
            $out .= $value instanceof Html ? $value->html : self::escape((string) $value);
            $at = $start + strlen($whole);
        }
        return $out . self::escape(substr($text, $at));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function lookup(string $key, mixed $count): string
    {
        $group = explode('.', $key, 2)[0];
        if (preg_match(self::GROUP, $group) !== 1) {
            return $key;
        }
        foreach (array_unique([$this->lang, 'ja']) as $lang) {
            $value = $this->table($lang, $group)[$key] ?? null;
            if (is_string($value)) {
                return $value;
            }
            // A word whose form goes with a number (English): {one, other}.
            if (is_array($value)) {
                $form = $count === 1 ? ($value['one'] ?? null) : null;
                return is_string($form) ? $form : (is_string($value['other'] ?? null) ? $value['other'] : '');
            }
        }
        return $key;
    }

    /** @return array<string, mixed> */
    private function table(string $lang, string $group): array
    {
        $at = $this->dir . '|' . $lang . '|' . $group;
        if (!array_key_exists($at, self::$read)) {
            $file = $this->dir . '/' . $lang . '/' . $group . '.json';
            if (!is_file($file)) {
                $file = self::SOURCE . '/' . $lang . '/' . $group . '.json';
            }
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$read[$at] = is_array($data) ? $data : [];
        }
        return self::$read[$at];
    }
}

// What a source breaks is said in the language of the request too, whoever tells it (§36).
Messages::readWith(static fn (string $key, array $values): string => Words::say($key, $values));
