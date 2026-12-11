<?php
// PHP's serialized values (what serialize() writes) read without unserialize() (docs/design/
// wp-plugin-data.md §9.6, §9.6.1). WordPress keeps an array in postmeta serialized, ACF's values
// among them, and a WXR carries the stored text as it is; the file is someone else's, and
// unserialize() would make objects of it. Here only arrays, strings, integers, floats, booleans and
// null are read; objects in every form (O, C, E), references (r, R), the escaped string (S) and
// anything else are refused. The text is read once from the front and checked as it goes: its size,
// how deep its arrays go and how many elements they hold, each and in all (each array's count checked
// against both before anything in it is read), each string's length in bytes against its closing
// quote, each number's form, the keys (an integer or a string, none twice), nothing after the value.
// A value read here is the one unserialize($text, ['allowed_classes' => false]) gives; a text is
// refused with a reason, never with an exception or a warning. Nothing here touches a file or the
// network: a string in, a value or a reason out.

declare(strict_types=1);

namespace WebGenEngine\Server;

/** Thrown inside PhpSerialized only: read() catches it and gives its reason and offset. */
final class PhpSerializedError extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $offset)
    {
        parent::__construct($reason . ' at ' . $offset);
    }
}

final class PhpSerialized
{
    /** What one value may be at most (wp-plugin-data.md §3.3, §9.6 4). */
    public const LIMITS = [
        // The serialized text's own bytes.
        'bytes' => 100_000,
        // Arrays in arrays: an array at the top is 1 deep.
        'depth' => 16,
        // The elements of all its arrays together.
        'elements' => 10_000,
        // The elements of one array. Putting a key in PHP's hash table walks the keys already there
        // that fall in the same place (integers a multiple of the table's size apart, strings of one
        // hash such as "Ez" and "FY"), so one array of n such keys costs n * n / 2 steps: kept to
        // 1,000, a key costs 1,000 steps at most (wp-plugin-data.md §9.6.1, decisions 9 and 11).
        'array' => 1_000,
    ];

    /**
     * Why read() refuses a text (§9.6.1):
     * too-big, too-deep, too-many: past LIMITS;
     * object: O (an object), C (a class's own form), E (an enum's case);
     * reference: r, R;
     * unknown: another letter where a value starts (S, the escaped string, among them);
     * bad-length: a string's length or an array's count written otherwise than serialize() writes it
     * (a 0 before it), past the end of the text, or not where the closing quote or brace is;
     * bad-int: an integer otherwise than serialize() writes it (+1, -0, 007) or past PHP's integers;
     * bad-float: a float not in unserialize()'s form, longer than MAX_FLOAT, or not finite (INF, NAN);
     * bad-bool: b other than 0 or 1;
     * bad-key: a key other than an integer or a string;
     * duplicate-key: a key twice in one array (5 and "5" are the same key, as in PHP);
     * trailing: anything after the value;
     * truncated: the text ends before the value does;
     * syntax: another byte where a colon, a semicolon, a quote or a brace is due.
     */
    public const REASONS = ['too-big', 'too-deep', 'too-many', 'object', 'reference', 'unknown', 'bad-length', 'bad-int', 'bad-float', 'bad-bool', 'bad-key', 'duplicate-key', 'trailing', 'truncated', 'syntax'];

    /**
     * A float's text at most, in bytes. serialize() writes 24 at most (-1.7976931348623157E+308) with
     * PHP's default serialize_precision (-1), and about as many with the 17 of PHP before 7.1.
     */
    private const MAX_FLOAT = 100;
    /** An integer's digits at most: PHP's own are 19, so a 20th is past them. */
    private const MAX_INT_DIGITS = 20;
    /** A length's or a count's digits at most: LIMITS (100,000 bytes, 10,000 elements) need 6. */
    private const MAX_COUNT_DIGITS = 6;
    private const DIGITS = '0123456789';
    private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private int $at = 0;
    private int $elements = 0;
    private readonly int $end;

    private function __construct(private readonly string $text)
    {
        $this->end = strlen($text);
    }

    /**
     * Whether WordPress takes $data for a serialized value, by the rules of its is_serialized()
     * (wp-includes/functions.php, read 2026-12-11), written again here. Strict: as get_post_meta()
     * asks before it reads a value (maybe_unserialize). Not strict: as update_metadata() asks before it
     * stores a string (maybe_serialize), serializing again a string that looks serialized. Both trim
     * $data first, as trim() does by default. Only the start and the end are looked at: true does not
     * mean that read() reads it, and O and E (which read() refuses) are taken for serialized, C and r
     * are not.
     */
    public static function isSerialized(string $data, bool $strict = true): bool
    {
        $data = trim($data);
        if ($data === 'N;') {
            return true;
        }
        $n = strlen($data);
        if ($n < 4 || $data[1] !== ':') {
            return false;
        }
        if ($strict) {
            // It ends as a value does.
            if ($data[$n - 1] !== ';' && $data[$n - 1] !== '}') {
                return false;
            }
        } else {
            // A semicolon or a brace somewhere, neither of them too near the start. (The two places are
            // WordPress's rule as it is written: what passes the checks below has neither there anyway,
            // so only "somewhere" decides.)
            $semicolon = strpos($data, ';');
            $brace = strpos($data, '}');
            if (($semicolon === false && $brace === false) || ($semicolon !== false && $semicolon < 3) || ($brace !== false && $brace < 4)) {
                return false;
            }
        }
        $type = $data[0];
        if ($type === 's') {
            // A quote: strict, just before the end; else anywhere. Then as an array's start.
            if ($strict ? $data[$n - 2] !== '"' : !str_contains($data, '"')) {
                return false;
            }
        }
        if ($type === 's' || $type === 'a' || $type === 'O' || $type === 'E') {
            // The type, a colon, digits and a colon.
            $digits = strspn($data, self::DIGITS, 2);
            return $digits > 0 && ($data[2 + $digits] ?? '') === ':';
        }
        if ($type === 'b' || $type === 'i' || $type === 'd') {
            // The type, a colon, one or more of 0-9 . E + -, a semicolon (strict: the last byte).
            $run = strspn($data, self::DIGITS . '.E+-', 2);
            return $run > 0 && ($data[2 + $run] ?? '') === ';' && (!$strict || 3 + $run === $n);
        }
        return false;
    }

    /**
     * The value $text serializes, as unserialize($text, ['allowed_classes' => false]) gives it, when
     * it is of the kinds read here and within LIMITS; else why not (REASONS) and the byte offset where
     * that was found. Arrays come back as PHP's arrays, their keys as PHP makes them (a string key
     * "5" is the integer 5, "05" and "-0" stay strings). Strings are bytes as written: whether they are
     * UTF-8 is for the caller to check (§9.6.1).
     *
     * @return array{ok: true, value: mixed}|array{ok: false, reason: string, at: int}
     */
    public static function read(string $text): array
    {
        if (strlen($text) > self::LIMITS['bytes']) {
            return ['ok' => false, 'reason' => 'too-big', 'at' => self::LIMITS['bytes']];
        }
        $reader = new self($text);
        try {
            $value = $reader->value(0);
            if ($reader->at < $reader->end) {
                $reader->refuse('trailing');
            }
        } catch (PhpSerializedError $e) {
            return ['ok' => false, 'reason' => $e->reason, 'at' => $e->offset];
        }
        return ['ok' => true, 'value' => $value];
    }

    /**
     * A postmeta value as WordPress gives it back (get_post_meta, maybe_unserialize): read once when
     * isSerialized() (strict) takes it for a serialized value, after trim(); else the string as it
     * is. Once only: a string read out of it stays a string, however serialized it looks. WordPress
     * stores a string that looks serialized serialized again (maybe_serialize), so that it comes back
     * as it was typed, and reads a value once. An offset in a refusal is in the trimmed text.
     *
     * @return array{ok: true, value: mixed}|array{ok: false, reason: string, at: int}
     */
    public static function readMeta(string $stored): array
    {
        if (!self::isSerialized($stored)) {
            return ['ok' => true, 'value' => $stored];
        }
        return self::read(trim($stored));
    }

    // ------------------------------------------------------------ reading

    /** One value; $depth is how many arrays it is in. */
    private function value(int $depth): mixed
    {
        $type = $this->peek();
        switch ($type) {
            case 'N':
                $this->at++;
                $this->expect(';');
                return null;
            case 'b':
                return $this->bool();
            case 'i':
                $this->at++;
                $this->expect(':');
                $value = $this->int();
                $this->expect(';');
                return $value;
            case 'd':
                $this->at++;
                $this->expect(':');
                $value = $this->float();
                $this->expect(';');
                return $value;
            case 's':
                return $this->string();
            case 'a':
                return $this->array($depth + 1);
            case 'O':
            case 'C':
            case 'E':
                $this->refuse('object');
            case 'r':
            case 'R':
                $this->refuse('reference');
        }
        $this->refuse(str_contains(self::LETTERS, $type) ? 'unknown' : 'syntax');
    }

    /** b:0; or b:1; and nothing else. */
    private function bool(): bool
    {
        $this->at++;
        $this->expect(':');
        $digit = $this->peek();
        if ($digit !== '0' && $digit !== '1') {
            $this->refuse('bad-bool');
        }
        $this->at++;
        if ($this->peek() !== ';') {
            $this->refuse('bad-bool');
        }
        $this->at++;
        return $digit === '1';
    }

    /**
     * An integer as serialize() writes it: a minus or not, then digits with no 0 before them (0 alone
     * is one, -0 is not), within PHP's integers. unserialize() also takes +1 and 007, and one past
     * PHP_INT_MAX with a warning, as PHP_INT_MAX. The range is told by comparing the digits with
     * PHP_INT_MAX's (or PHP_INT_MIN's) as text, so that only an integer's own text is ever cast:
     * casting one out of range is not left to what a PHP version does with it.
     */
    private function int(): int
    {
        $start = $this->at;
        $negative = $this->at < $this->end && $this->text[$this->at] === '-';
        if ($negative) {
            $this->at++;
        }
        $digits = strspn($this->text, self::DIGITS, $this->at, self::MAX_INT_DIGITS);
        if ($digits === 0) {
            $this->peek();
            $this->refuse('bad-int', $start);
        }
        $number = substr($this->text, $this->at, $digits);
        $this->at += $digits;
        if (($digits > 1 && $number[0] === '0') || ($negative && $number === '0')) {
            $this->refuse('bad-int', $start);
        }
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
        if ($digits > strlen($limit) || ($digits === strlen($limit) && strcmp($number, $limit) > 0)) {
            $this->refuse('bad-int', $start);
        }
        return (int) substr($this->text, $start, $this->at - $start);
    }

    /**
     * A float in the form unserialize() reads: a sign or not, digits with a point or not (a digit
     * on one side of it at least), then an E or e with a sign or not and digits, or not. Its value is
     * PHP's own reading of that text ((float), which unserialize() also uses). NAN, INF and -INF,
     * which unserialize() reads, are refused, as is a text that reads as one of them (1e999).
     */
    private function float(): float
    {
        $start = $this->at;
        $this->at += strspn($this->text, '+-', $this->at, 1);
        $whole = strspn($this->text, self::DIGITS, $this->at, self::MAX_FLOAT + 1);
        $this->at += $whole;
        $fraction = 0;
        if ($this->at < $this->end && $this->text[$this->at] === '.') {
            $this->at++;
            $fraction = strspn($this->text, self::DIGITS, $this->at, self::MAX_FLOAT + 1);
            $this->at += $fraction;
        }
        if ($whole + $fraction === 0) {
            $this->peek();
            $this->refuse('bad-float', $start);
        }
        if ($this->at < $this->end && ($this->text[$this->at] === 'E' || $this->text[$this->at] === 'e')) {
            $this->at++;
            $this->at += strspn($this->text, '+-', $this->at, 1);
            $exponent = strspn($this->text, self::DIGITS, $this->at, self::MAX_FLOAT + 1);
            if ($exponent === 0) {
                $this->peek();
                $this->refuse('bad-float', $start);
            }
            $this->at += $exponent;
        }
        if ($this->at - $start > self::MAX_FLOAT) {
            $this->refuse('bad-float', $start);
        }
        $value = (float) substr($this->text, $start, $this->at - $start);
        if (!is_finite($value)) {
            $this->refuse('bad-float', $start);
        }
        return $value;
    }

    /** s:<length>:"<length bytes>"; */
    private function string(): string
    {
        $this->at++;
        $this->expect(':');
        $length = $this->count('bad-length');
        $this->expect(':');
        $this->expect('"');
        if ($length > $this->end - $this->at) {
            $this->refuse('bad-length');
        }
        $value = substr($this->text, $this->at, $length);
        $this->at += $length;
        $this->expect('"', 'bad-length');
        $this->expect(';');
        return $value;
    }

    /**
     * a:<count>:{<key><value>…} with as many pairs as the count says; $depth is how many arrays it
     * makes with those it is in. The count is taken from what LIMITS leave before any pair is read,
     * so a count that lies is refused before it costs anything.
     *
     * @return array<int|string, mixed>
     */
    private function array(int $depth): array
    {
        $start = $this->at;
        if ($depth > self::LIMITS['depth']) {
            $this->refuse('too-deep');
        }
        $this->at++;
        $this->expect(':');
        $count = $this->count('too-many');
        if ($count > self::LIMITS['array'] || $count > self::LIMITS['elements'] - $this->elements) {
            $this->refuse('too-many', $start);
        }
        $this->elements += $count;
        $this->expect(':');
        $this->expect('{');
        $array = [];
        for ($i = 0; $i < $count; $i++) {
            $keyAt = $this->at;
            $key = $this->key();
            $array[$key] = $this->value($depth);
            // A key already there is written over, and the array does not grow: one look in the hash
            // table for each element, not two.
            if (count($array) !== $i + 1) {
                $this->refuse('duplicate-key', $keyAt);
            }
        }
        $this->expect('}', 'bad-length');
        return $array;
    }

    /** An array's key: i:<integer>; or s:<length>:"…"; (a brace instead: fewer pairs than the count). */
    private function key(): int|string
    {
        $type = $this->peek();
        if ($type === 'i') {
            $this->at++;
            $this->expect(':');
            $key = $this->int();
            $this->expect(';');
            return $key;
        }
        if ($type === 's') {
            return $this->string();
        }
        $this->refuse($type === '}' ? 'bad-length' : 'bad-key');
    }

    /**
     * A string's length or an array's count: digits with no 0 before them (0 alone is one), at most
     * MAX_COUNT_DIGITS of them; more is $tooLarge.
     */
    private function count(string $tooLarge): int
    {
        $digits = strspn($this->text, self::DIGITS, $this->at, self::MAX_COUNT_DIGITS + 1);
        if ($digits === 0) {
            $this->peek();
            $this->refuse('bad-length');
        }
        if ($digits > 1 && $this->text[$this->at] === '0') {
            $this->refuse('bad-length');
        }
        if ($digits > self::MAX_COUNT_DIGITS) {
            $this->refuse($tooLarge);
        }
        $count = (int) substr($this->text, $this->at, $digits);
        $this->at += $digits;
        return $count;
    }

    /** The next byte, not taken; the text ending here is "truncated". */
    private function peek(): string
    {
        if ($this->at >= $this->end) {
            $this->refuse('truncated');
        }
        return $this->text[$this->at];
    }

    /** Takes $byte, which must come next; another byte there is $reason. */
    private function expect(string $byte, string $reason = 'syntax'): void
    {
        if ($this->peek() !== $byte) {
            $this->refuse($reason);
        }
        $this->at++;
    }

    private function refuse(string $reason, ?int $at = null): never
    {
        throw new PhpSerializedError($reason, $at ?? $this->at);
    }
}
