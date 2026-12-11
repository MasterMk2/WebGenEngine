<?php
// Tests for PhpSerialized.php (docs/design/wp-plugin-data.md §9.6.1), against PHP's own unserialize()
// with allowed_classes false:
//   1  the serialized values of the D3a examples (fixtures/acf/values.json, "stored") read as
//      unserialize() reads them, and in the shape of their "raw" (a list or an object)
//   2  values made at random (seeds fixed): serialize() of them read the same by both
//   3  what is not read refused with its reason (the first word of each case's name), and every
//      text cut short refused
//   4  each limit: at it read, one past it refused (1,000 elements in one array, 10,000 in all)
//   5  texts broken at random: never a warning or an exception; what the reader takes, unserialize()
//      takes the same without a warning
//   6  WordPress's rule for what is serialized (is_serialized, strict and not), written out by hand
//      from its source; a postmeta value stored as WordPress stores it read back once as it was given
//   7  the largest texts of each shape read or refused in little time and memory, under 128M, keys
//      that fall in one place of PHP's hash table among them
//   8  no unserialize() in WebGenEngine's own PHP
// Every warning and notice is turned into an exception, here and in the reader.
// Usage: php packages/server/test-php-serialized.php

declare(strict_types=1);

ini_set('memory_limit', '128M');

require __DIR__ . '/PhpSerialized.php';

use WebGenEngine\Server\PhpSerialized;

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $no, $file, $line);
});

$failures = [];
$passed = 0;
$info = [];
$started = hrtime(true);

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

/** The reason read() refuses $text for, or "read". */
function refusal(string $text): string
{
    $r = PhpSerialized::read($text);
    return $r['ok'] ? 'read' : $r['reason'];
}

/**
 * Null when read() and unserialize() read $text the same (compared as serialize() writes the two, so
 * that -0.0 and 0.0 differ); else what differs. A warning from unserialize() is a difference.
 */
function differs(string $text): ?string
{
    $ours = PhpSerialized::read($text);
    if (!$ours['ok']) {
        return 'refused (' . $ours['reason'] . ' at ' . $ours['at'] . ')';
    }
    try {
        $php = unserialize($text, ['allowed_classes' => false]);
    } catch (Throwable $e) {
        return 'unserialize() warned or threw: ' . $e->getMessage();
    }
    if ($php === false && $text !== 'b:0;') {
        return 'unserialize() refused';
    }
    return serialize($ours['value']) === serialize($php) ? null : 'not the same value';
}

/** Whether every string in $value, and every string key, is UTF-8. */
function allUtf8(mixed $value): bool
{
    if (is_string($value)) {
        return preg_match('//u', $value) === 1;
    }
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            if ((is_string($key) && preg_match('//u', $key) !== 1) || !allUtf8($item)) {
                return false;
            }
        }
    }
    return true;
}

/** $n arrays, each the only element of the one around it, with null in the last. */
function nested(int $n): string
{
    return str_repeat('a:1:{i:0;', $n) . 'N;' . str_repeat('}', $n);
}

/** An array of $n elements, each "i:<k>;" then $value. */
function listOf(int $n, string $value): string
{
    $out = 'a:' . $n . ':{';
    for ($k = 0; $k < $n; $k++) {
        $out .= 'i:' . $k . ';' . $value;
    }
    return $out . '}';
}

/**
 * $n elements "i:<k>;" then $value in all, in arrays of $per at most (the last may hold fewer), the
 * arrays the elements of one array: ceil($n / $per) + $n elements in all.
 */
function rows(int $n, string $value, int $per = 1000): string
{
    $arrays = intdiv($n + $per - 1, $per);
    $out = 'a:' . $arrays . ':{';
    for ($a = 0; $a < $arrays; $a++) {
        $out .= 'i:' . $a . ';' . listOf(min($per, $n - $a * $per), $value);
    }
    return $out . '}';
}

/** An array of $n nulls whose integer keys are 0, $step, 2 × $step…: one bucket of PHP's hash table for $step a power of 2 at least twice the table. */
function sameBucket(int $n, int $step): string
{
    $out = 'a:' . $n . ':{';
    for ($k = 0; $k < $n; $k++) {
        $out .= 'i:' . ($k * $step) . ';N;';
    }
    return $out . '}';
}

/**
 * An array of $n nulls whose string keys all have one hash in PHP (DJBX33A: "Ez" and "FY" hash the
 * same, so any string of them of one length does): 2 × ceil(log2 $n) bytes each.
 */
function sameHash(int $n): string
{
    $blocks = max(1, (int) ceil(log($n, 2)));
    $out = 'a:' . $n . ':{';
    for ($k = 0; $k < $n; $k++) {
        $key = '';
        for ($b = 0; $b < $blocks; $b++) {
            $key .= ($k >> $b) & 1 ? 'FY' : 'Ez';
        }
        $out .= 's:' . strlen($key) . ':"' . $key . '";N;';
    }
    return $out . '}';
}

// ------------------------------------------------------------ random values

const PIECES = ['a', 'Z', '0', '5', ' ', '"', ';', '}', '{', ':', '";}', 's:1:"', '\\', "'", "\0", "\n", "\r\n", "\t", 'é', 'あ', '日本語', "\u{1F389}", "\xff", "\xc3", "\x80", 'a:1:{', 'N;', 'i:5;', 'b:1;', 'O:8:"stdClass"'];
const KEYS = ['5', '-5', '05', '', '-0', ' 5', '5 ', '0', '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '1.5', '0x1A', '1e3', 'key', '__proto__', "\0*\0p"];
const INTS = [PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MIN + 1, PHP_INT_MAX - 1, 0, -1, 1, 1_000_000_000, -1_000_000_000];
const FLOATS = [0.0, -0.0, 0.1, 1.5, -2.5e-10, 1e300, -1.7976931348623157e308, 5e-324, 0.30000000000000004, 1e15, 1e16, 123456789.125, 1.0, -1.0];

function randomString(int $max): string
{
    $s = '';
    for ($i = mt_rand(0, $max); $i > 0; $i--) {
        $s .= mt_rand(0, 4) === 0 ? chr(mt_rand(0, 255)) : PIECES[mt_rand(0, count(PIECES) - 1)];
    }
    return $s;
}

function randomKey(): int|string
{
    return match (mt_rand(0, 4)) {
        0 => mt_rand(-5, 20),
        1 => INTS[mt_rand(0, count(INTS) - 1)],
        2 => KEYS[mt_rand(0, count(KEYS) - 1)],
        default => randomString(6),
    };
}

function randomValue(int $depth): mixed
{
    if ($depth < 4 && mt_rand(0, 3) === 0) {
        $array = [];
        $list = mt_rand(0, 1) === 0;
        for ($i = mt_rand(0, 6); $i > 0; $i--) {
            if ($list) {
                $array[] = randomValue($depth + 1);
            } else {
                $array[randomKey()] = randomValue($depth + 1);
            }
        }
        return $array;
    }
    return match (mt_rand(0, 9)) {
        0 => null,
        1 => mt_rand(0, 1) === 1,
        2 => mt_rand(-1_000_000, 1_000_000),
        3 => INTS[mt_rand(0, count(INTS) - 1)],
        4 => FLOATS[mt_rand(0, count(FLOATS) - 1)],
        5 => (mt_rand(0, 1) === 0 ? -1 : 1) * mt_rand() / mt_getrandmax() * 10 ** mt_rand(-30, 30),
        // A string that is itself a serialized value: it stays a string.
        6 => serialize(randomValue($depth + 2)),
        default => randomString(30),
    };
}

// ------------------------------------------------------------ part 1: the D3a examples

$doc = json_decode((string) file_get_contents(__DIR__ . '/../source/fixtures/acf/values.json'), true, 512, JSON_THROW_ON_ERROR);
$stored = array_values(array_filter($doc['cases'], static fn (array $c): bool => isset($c['stored'])));
check(count($stored) >= 12, 'the examples have 12 serialized values at least: ' . count($stored));
$samples = [];
foreach ($stored as $case) {
    $samples[] = $case['stored'];
    check(differs($case['stored']) === null, "example read as unserialize() reads it ({$case['name']}): " . (differs($case['stored']) ?? ''));
    $read = PhpSerialized::read($case['stored']);
    // An array whose keys run from 0 is a list in JSON, any other an object: as "raw" is written.
    check($read['ok'] && json_encode($read['value']) === json_encode($case['raw']), "example in the shape of its raw ({$case['name']}): " . json_encode($read['value'] ?? null));
    check(PhpSerialized::readMeta($case['stored']) === $read, "example read the same as a postmeta value ({$case['name']})");
}

// ------------------------------------------------------------ part 2: random values

$made = $read = $tooBig = $utf8 = 0;
$wrong = [];
foreach ([1, 2, 3] as $seed) {
    mt_srand($seed);
    for ($i = 0; $i < 2000; $i++) {
        $value = randomValue(0);
        $text = serialize($value);
        $made++;
        if ($i % 200 === 0) {
            $samples[] = $text;
        }
        if (strlen($text) > PhpSerialized::LIMITS['bytes']) {
            $tooBig++;
            if (refusal($text) !== 'too-big') {
                $wrong[] = "seed {$seed} #{$i}: past the size but not too-big";
            }
            continue;
        }
        $why = differs($text);
        $ours = PhpSerialized::read($text);
        if ($why !== null || !$ours['ok'] || serialize($ours['value']) !== $text) {
            $wrong[] = "seed {$seed} #{$i}: " . ($why ?? 'not serialized back the same') . ' ' . substr(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE), 0, 200);
            continue;
        }
        // A text that is UTF-8 as a whole gives strings and keys that are (each between two ASCII quotes).
        if (preg_match('//u', $text) === 1) {
            $utf8++;
            if (!allUtf8($ours['value'])) {
                $wrong[] = "seed {$seed} #{$i}: a UTF-8 text gave a string that is not";
                continue;
            }
        }
        $read++;
    }
}
check($wrong === [] && $read + $tooBig === $made && $read >= 5900, "random values read as unserialize() reads them: {$read} of {$made} read, {$tooBig} too big; " . count($wrong) . ' wrong: ' . implode(' | ', array_slice($wrong, 0, 5)));
check($utf8 > 1000, "random texts that are UTF-8 as a whole, each giving only UTF-8 strings and keys: {$utf8}");
$info[] = "random values (seeds 1, 2, 3): {$made} made, {$read} read the same as unserialize(), {$tooBig} past the size; {$utf8} texts UTF-8 as a whole, all their strings UTF-8";

// Hand-made forms serialize() does not write, but which both read alike.
foreach ([
    'a string key that is a number is the integer' => 'a:1:{s:1:"5";s:1:"x";}',
    'string keys that are not PHP\'s numbers stay strings' => 'a:3:{s:2:"05";i:1;s:2:"-0";i:2;s:2:" 5";i:3;}',
    'a key one past PHP\'s integers stays a string' => 'a:1:{s:19:"9223372036854775808";N;}',
    'the smallest integer' => 'i:-9223372036854775808;',
    'a float with + and no digit before the point' => 'd:+.5;',
    'a float with no digit after the point' => 'd:5.;',
    'a float with e' => 'd:1e+5;',
    'a float as PHP 7.0 wrote it' => 'd:0.10000000000000001;',
    'minus zero' => 'd:-0;',
    'a float that is 0 for being small' => 'd:1e-999;',
    'NUL and quotes in a string' => "s:7:\"a\0\";}\0b\";",
    'bytes that are not UTF-8' => "s:3:\"\xff\xc3\x80\";",
    'an empty string key' => 'a:1:{s:0:"";s:0:"";}',
] as $what => $text) {
    check(differs($text) === null, "read as unserialize() reads it: {$what}: " . (differs($text) ?? ''));
}
check((PhpSerialized::read('a:2:{i:0;s:1:"x";s:1:"1";s:1:"y";}')['value'] ?? null) === ['x', 'y'], 'string keys made integers make a list, as in PHP');

// ------------------------------------------------------------ part 3: refused, with the reason

$cases = [
    'object: O' => 'O:8:"stdClass":0:{}',
    'object: O in an array' => 'a:1:{i:0;O:8:"stdClass":0:{}}',
    'object: O deep in arrays' => 'a:1:{i:0;a:1:{s:1:"x";O:3:"Foo":1:{s:1:"a";i:1;}}}',
    'object: O with a class of PHP\'s' => 'a:1:{s:1:"x";O:16:"SplObjectStorage":0:{}}',
    'object: C' => 'C:3:"Foo":0:{}',
    'object: C in an array' => 'a:1:{i:0;C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}}',
    'object: E' => 'E:7:"Foo:Bar";',
    'object: E in an array' => 'a:1:{i:0;E:7:"Foo:Bar";}',
    'reference: r' => 'r:1;',
    'reference: R' => 'R:1;',
    'reference: R in an array' => 'a:2:{i:0;i:1;i:1;R:2;}',
    'reference: r in an array' => 'a:2:{i:0;a:0:{}i:1;r:2;}',
    'reference: R to the array it is in' => 'a:1:{i:0;R:1;}',
    'reference: R deep in arrays' => 'a:1:{i:0;a:1:{s:1:"x";R:2;}}',
    'unknown: S (the escaped string)' => 'S:3:"\\61bc";',
    'unknown: o' => 'o:1:{s:1:"a";i:1;}',
    'unknown: x' => 'x:1;',
    'unknown: a letter in an array' => 'a:1:{i:0;U:1:"a";}',
    'syntax: a space before' => ' N;',
    'syntax: a key without its value' => 'a:1:{i:0;}',
    'syntax: no colon' => 'i5;',
    'syntax: no semicolon after N' => 'N:',
    'syntax: no quote' => 's:1:a;',
    'syntax: no semicolon after a string' => 's:1:"a"x',
    'syntax: no brace' => 'a:0:[]',
    'syntax: a point in an integer' => 'i:1.5;',
    'syntax: a float in hex' => 'd:0x1A;',
    'syntax: a NUL where a value starts' => "\0",
    'syntax: a digit where a value starts' => '5;',
    'trailing: a space after' => 'N; ',
    'trailing: a word after an array' => 'a:0:{}junk',
    'trailing: a semicolon after an array' => 'a:0:{};',
    'trailing: a second value' => 'i:1;i:2;',
    'trailing: after a string' => 's:1:"a";x',
    'trailing: a NUL after' => "b:1;\0",
    'bad-length: a string shorter than said' => 's:3:"ab";',
    'bad-length: a string longer than said' => 's:1:"ab";',
    'bad-length: a length past the end' => 's:50:"ab";',
    'bad-length: a 0 before a length' => 's:01:"a";',
    'bad-length: + before a length' => 's:+1:"a";',
    'bad-length: a length below 0' => 's:-1:"";',
    'bad-length: characters counted, not bytes' => 's:1:"é";',
    'bad-length: a length of 7 digits' => 's:1000000:"a";',
    'bad-length: fewer pairs than the count' => 'a:2:{i:0;i:1;}',
    'bad-length: more pairs than the count' => 'a:1:{i:0;i:1;i:1;i:2;}',
    'bad-length: a 0 before a count' => 'a:01:{i:0;i:1;}',
    'bad-length: a count of 0 with a pair' => 'a:0:{i:0;i:1;}',
    'bad-length: a string key shorter than said' => 'a:1:{s:5:"ab";i:1;}',
    'too-many: a count of 7 digits' => 'a:1000000:{}',
    'too-many: a count of 20 digits' => 'a:99999999999999999999:{}',
    'too-many: one past the limit' => 'a:10001:{}',
    'too-many: one array of 1,001' => 'a:1001:{}',
    'too-many: one array of 1,001 deep in arrays' => 'a:1:{i:0;a:1:{s:1:"x";' . listOf(1_001, 'N;') . '}}',
    'too-many: 1,001 keys of one hash bucket' => sameBucket(1_001, 2048),
    'too-many: 1,001 string keys of one hash' => sameHash(1_001),
    'bad-int: +1' => 'i:+1;',
    'bad-int: -0' => 'i:-0;',
    'bad-int: 007' => 'i:007;',
    'bad-int: 00' => 'i:00;',
    'bad-int: one past the largest' => 'i:9223372036854775808;',
    'bad-int: one past the smallest' => 'i:-9223372036854775809;',
    'bad-int: 25 digits' => 'i:9999999999999999999999999;',
    'bad-int: 19 digits past the largest' => 'i:9999999999999999999;',
    'bad-int: 20 digits' => 'i:10000000000000000000;',
    'bad-int: -0 as a key' => 'a:1:{i:-0;N;}',
    'bad-int: no digits' => 'i:;',
    'bad-int: a minus alone' => 'i:-;',
    'bad-int: a space before' => 'i: 1;',
    'bad-int: a key with +' => 'a:1:{i:+1;N;}',
    'bad-int: a key past the largest' => 'a:1:{i:9223372036854775808;N;}',
    'bad-float: INF' => 'd:INF;',
    'bad-float: -INF' => 'd:-INF;',
    'bad-float: NAN' => 'd:NAN;',
    'bad-float: +INF' => 'd:+INF;',
    'bad-float: 1e999 (INF)' => 'd:1e999;',
    'bad-float: -1e999 (-INF)' => 'd:-1e999;',
    'bad-float: INF in an array' => 'a:1:{i:0;d:INF;}',
    'bad-float: a point alone' => 'd:.;',
    'bad-float: no digits' => 'd:;',
    'bad-float: + and - before the digits' => 'd:+-1;',
    'bad-float: E without digits' => 'd:1E;',
    'bad-float: E with a sign and no digits' => 'd:1E+;',
    'bad-float: 101 bytes' => 'd:' . str_repeat('1', 101) . ';',
    'bad-float: 101 bytes after the point' => 'd:0.' . str_repeat('1', 99) . ';',
    'bad-bool: 2' => 'b:2;',
    'bad-bool: 01' => 'b:01;',
    'bad-bool: -1' => 'b:-1;',
    'bad-bool: no digit' => 'b:;',
    'bad-bool: true' => 'b:true;',
    'bad-key: null' => 'a:1:{N;i:1;}',
    'bad-key: a boolean' => 'a:1:{b:1;i:1;}',
    'bad-key: a float' => 'a:1:{d:1.5;i:1;}',
    'bad-key: an array' => 'a:1:{a:0:{}i:1;}',
    'bad-key: an object' => 'a:1:{O:8:"stdClass":0:{}i:1;}',
    'bad-key: a reference' => 'a:1:{R:1;i:1;}',
    'duplicate-key: the same integer twice' => 'a:2:{i:0;i:1;i:0;i:2;}',
    'duplicate-key: an integer and its string' => 'a:2:{i:5;s:1:"a";s:1:"5";s:1:"b";}',
    'duplicate-key: the same string twice' => 'a:2:{s:1:"x";N;s:1:"x";N;}',
    'duplicate-key: deep in arrays' => 'a:1:{i:0;a:3:{i:0;N;i:1;N;i:0;N;}}',
    'truncated: nothing' => '',
    'truncated: N' => 'N',
    'truncated: an integer' => 'i:12',
    'truncated: a string' => 's:2:"ab',
    'truncated: a string before its semicolon' => 's:1:"a"',
    'truncated: an array' => 'a:1:{i:0;i:1;',
    'truncated: a boolean' => 'b:1',
    'truncated: a float' => 'd:1.5E',
    'too-deep: 17 arrays' => nested(17),
    'too-deep: 17 arrays, the last empty' => str_repeat('a:1:{i:0;', 16) . 'a:0:{}' . str_repeat('}', 16),
    'too-big: one byte past' => 's:99990:"' . str_repeat('x', 99_990) . '";',
];
$reasons = [];
foreach ($cases as $what => $text) {
    $want = explode(':', $what)[0];
    $got = PhpSerialized::read($text);
    $reasons[$want] = true;
    check(!$got['ok'] && $got['reason'] === $want && is_int($got['at']) && $got['at'] >= 0 && $got['at'] <= strlen($text), "refused ({$what}): " . ($got['ok'] ? 'read' : $got['reason'] . ' at ' . $got['at']));
}
check(count($cases) >= 100, 'at least 100 texts refused, each for one thing: ' . count($cases));
check(array_diff(PhpSerialized::REASONS, array_keys($reasons)) === [] && array_diff(array_keys($reasons), PhpSerialized::REASONS) === [], 'every reason is given by a case, and no other: ' . json_encode(array_values(array_diff(PhpSerialized::REASONS, array_keys($reasons)))));

// Forms unserialize() reads that the reader does not (it reads only what serialize() writes, and no
// key twice): said here so that a change in either is seen. PHP 8.4 deprecated the "S" form, so from
// 8.4 on unserialize() warns on it (the reader refuses it in every version).
$forms = ['i:+1;', 'i:-0;', 'i:007;', 's:01:"a";', 'a:01:{i:0;i:1;}', 'a:2:{i:5;s:1:"a";s:1:"5";s:1:"b";}', 'S:3:"\\61bc";', 'a:2:{i:0;i:1;i:1;R:2;}', 'd:INF;', 'd:NAN;'];
$phpTakes = [];
foreach ($forms as $text) {
    try {
        $php = unserialize($text, ['allowed_classes' => false]);
        $phpTakes[] = ($php !== false) ? $text : null;
    } catch (ErrorException) {
        $phpTakes[] = null;
    }
}
$phpWants = PHP_VERSION_ID >= 80400 ? array_values(array_filter($forms, static fn (string $t): bool => $t[0] !== 'S')) : $forms;
check(array_values(array_filter($phpTakes)) === $phpWants, 'unserialize() reads, without a warning, the ' . count($phpWants) . ' forms the reader refuses (the "S" one before PHP 8.4 only): ' . json_encode(array_values(array_filter($phpTakes))));
foreach ($forms as $text) {
    $got = PhpSerialized::read($text);
    check(!$got['ok'], "the reader refuses {$text}, whatever PHP does with it");
}

// Every text cut short is refused (a value ends with ; or }, so no part of one is one). Texts of 3,000
// bytes at most: each cut is read from the start.
$cut = $cutWrong = 0;
foreach (array_filter([...$samples, nested(16), listOf(30, 'd:1.5E+25;')], static fn (string $t): bool => strlen($t) <= 3000) as $text) {
    for ($n = 0; $n < strlen($text); $n++) {
        $cut++;
        $why = refusal(substr($text, 0, $n));
        if ($why !== 'truncated' && $why !== 'bad-length') {
            $cutWrong++;
        }
    }
}
check($cutWrong === 0 && $cut > 3000, "every text cut short refused as truncated or bad-length: {$cut} cut, {$cutWrong} otherwise");
$info[] = "texts cut short: {$cut}, all refused";

// ------------------------------------------------------------ part 4: the limits, at them and one past

$atBytes = 's:99989:"' . str_repeat('x', 99_989) . '";';
check(strlen($atBytes) === 100_000 && differs($atBytes) === null, 'a text of 100,000 bytes is read');
check(strlen($cases['too-big: one byte past']) === 100_001, 'the text refused as too big is 100,001 bytes');
check(differs(nested(16)) === null && refusal(nested(17)) === 'too-deep', '16 arrays deep read, 17 refused');
check(differs(str_repeat('a:1:{i:0;', 15) . 'a:0:{}' . str_repeat('}', 15)) === null, '16 arrays deep, the last empty, read');
// One array: 1,000 elements read, 1,001 refused, whatever its keys.
$oneArray = listOf(1_000, 'N;');
check(differs($oneArray) === null && count(PhpSerialized::read($oneArray)['value']) === 1_000 && refusal(listOf(1_001, 'N;')) === 'too-many', 'an array of 1,000 elements read, of 1,001 refused');
check(differs(sameBucket(1_000, 2048)) === null && differs(sameHash(1_000)) === null, 'an array of 1,000 keys of one hash read (integers in one bucket, strings of one hash)');
// All the arrays together: 10,000 elements read, 10,001 refused.
$tenThousand = rows(9_990, 'N;', 999);
check(strlen($tenThousand) < 100_000 && differs($tenThousand) === null, '10,000 elements in all (10 arrays of 999 in one) read: ' . strlen($tenThousand) . ' bytes');
check(refusal(rows(9_991, 'N;')) === 'too-many', '10,001 elements in all (10 arrays holding 9,991 in one) refused');
$deepMany = 'a:2:{i:0;' . nested(15) . 'i:1;' . rows(9_973, 'N;') . '}';
check(differs($deepMany) === null && refusal('a:2:{i:0;' . nested(15) . 'i:1;' . rows(9_974, 'N;') . '}') === 'too-many', 'the elements of nested arrays counted with the others (2 + 15 + 10 + 9,973 read, 9,974 refused)');
check(differs('d:' . str_repeat('1', 100) . ';') === null, 'a float of 100 bytes read');
check(differs('i:' . PHP_INT_MAX . ';') === null && differs('i:' . PHP_INT_MIN . ';') === null, 'PHP\'s largest and smallest integers read');

// ------------------------------------------------------------ part 5: texts broken at random

const BYTES = [':', ';', '"', '{', '}', '0', '1', '9', '-', '+', '.', 'E', 'e', 'a', 's', 'i', 'd', 'b', 'N', 'O', 'C', 'E', 'r', 'R', 'S', "\0", ' ', "\xff"];
const INSERTS = ['a:1:{', 'i:0;', 's:1:"', '";', '}', 'O:8:"stdClass":0:{}', 'R:1;', 'r:1;', 'N;', 'd:INF;', 'a:99999:{', 's:99999:"', 'E:7:"Foo:Bar";', 'C:3:"Foo":0:{}', '0', '-', '9223372036854775808'];

function broken(string $text): string
{
    $n = strlen($text);
    $at = $n === 0 ? 0 : mt_rand(0, $n - 1);
    return match (mt_rand(0, 6)) {
        0 => substr_replace($text, BYTES[mt_rand(0, count(BYTES) - 1)], $at, 1),
        1 => substr_replace($text, chr(mt_rand(0, 255)), $at, 1),
        2 => substr_replace($text, '', $at, mt_rand(1, 8)),
        3 => substr_replace($text, INSERTS[mt_rand(0, count(INSERTS) - 1)], $at, 0),
        4 => substr_replace($text, substr($text, mt_rand(0, $n), mt_rand(1, 20)), $at, 0),
        // A number in it made another (one of 18 digits at most: a longer one is never cast here).
        5 => (string) preg_replace_callback('/[0-9]+/', static fn (array $m): string => strlen($m[0]) <= 18 && mt_rand(0, 5) === 0 ? (string) ((int) $m[0] + mt_rand(-2, 2)) : $m[0], $text),
        default => substr($text, 0, $at),
    };
}

$tried = $took = $threw = $wrongShape = $notSame = $phpToo = 0;
$problems = [];
$base = [...$samples, ...array_values($cases), nested(16), listOf(20, 's:2:"ab";')];
mt_srand(7);
for ($i = 0; $i < 100_000; $i++) {
    $text = $base[mt_rand(0, count($base) - 1)];
    for ($k = mt_rand(1, 3); $k > 0; $k--) {
        $text = broken($text);
    }
    $tried++;
    try {
        $r = PhpSerialized::read($text);
    } catch (Throwable $e) {
        $threw++;
        $problems[] = get_class($e) . ': ' . $e->getMessage() . ' for ' . json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE);
        continue;
    }
    if (!is_bool($r['ok'] ?? null) || (!$r['ok'] && (!in_array($r['reason'] ?? null, PhpSerialized::REASONS, true) || !is_int($r['at'] ?? null)))) {
        $wrongShape++;
        continue;
    }
    if ($r['ok']) {
        $took++;
        $why = differs($text) ?? (preg_match('//u', $text) === 1 && !allUtf8($r['value']) ? 'a UTF-8 text gave a string that is not' : null);
        if ($why !== null) {
            $notSame++;
            $problems[] = $why . ' for ' . json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE);
        }
    } else {
        // How often unserialize() takes, without a warning, a text the reader refuses: told, not checked.
        try {
            $php = unserialize($text, ['allowed_classes' => false]);
            if ($php !== false || $text === 'b:0;') {
                $phpToo++;
            }
        } catch (Throwable) {
        }
    }
}
check($threw === 0 && $wrongShape === 0 && $notSame === 0 && $took > 2000, "broken texts: {$tried} tried, {$took} read, {$threw} threw or warned, {$wrongShape} answered in another shape, {$notSame} read otherwise than unserialize(): " . implode(' | ', array_slice($problems, 0, 5)));
$info[] = "broken texts (seed 7): {$tried} tried, {$took} read (each the same as unserialize(), without a warning), " . ($tried - $took) . " refused, of which unserialize() read {$phpToo} without a warning";

// ------------------------------------------------------------ part 6: is_serialized, and postmeta values

// [text, strict, not strict], as WordPress's is_serialized() answers by its source (read 2026-12-11).
$rules = [
    ['N;', true, true], [" N;\n", true, true], ["\0\x0BN;\t", true, true], ['N', false, false], ['N;x', false, false],
    ['i:5;', true, true], ['i:-5;', true, true], ['i:+1;', true, true], ['i:1.5E+3;', true, true], ['i:5', false, false],
    ['i:5;x', false, true], ['i:5;}', false, true], ['i:x;', false, false], ['i:;5;', false, false], ["i:5;\n", true, true],
    ['b:1;', true, true], ['b:2;', true, true], ['d:0.1;', true, true], ['d:1.0E+25;', true, true],
    ['d:1e5;', false, false], ['d:INF;', false, false], ['d:-INF;', false, false], ['d:NAN;', false, false],
    ['s:1:"a";', true, true], ['s:1:"a"', false, false], ['s:1:"a";x', false, true], ['s:1:a;', false, false], ['s:x:"a";', false, false],
    ["s:3:\"a\nb\";", true, true], ['s:99:"a";', true, true],
    ['a:0:{}', true, true], ['a:1:{i:0;s:1:"a";}', true, true], ['a:0:{}junk', false, true], ['a:0:{};', true, true],
    ['a:b:{}', false, false], ['a::{}', false, false], ['a:1', false, false], ['a;1:{}', false, false], ['a:}1:{', false, false],
    ['O:8:"stdClass":0:{}', true, true], ['E:7:"Foo:Bar";', true, true],
    ['C:3:"Foo":0:{}', false, false], ['r:1;', false, false], ['R:1;', false, false], ['S:1:"a";', false, false], ['x:1;', false, false],
    ['hello', false, false], ['', false, false], ['    ', false, false], ['a:1:{i:0;s:1:"a";} ', true, true],
    // A semicolon or a brace is wanted when not strict; only the start and the end are looked at.
    ['a:1:xx', false, false], ['a:1:{', false, false], ['a:1:{;', true, true], ['a:1:}', true, true], ['a:1}x', false, false],
    ['a:2:{s:1:"x";}', true, true], ['s:0:"";', true, true], ['s:1:"', false, false], ['s:1:x;"', false, true],
    ["\x0Bs:1:\"a\";\0", true, true], ['s:1:"a";  ', true, true], ['E:1:"x";', true, true], ['O:1:', false, false],
    ['b:;1;', false, false], ['i:5;;', false, true], ['i:1;i:2;', false, true], ['d:.;', true, true], ['d:-;', true, true],
    ['N; ', true, true], ['N;;', false, false], ['a:}', false, false],
];
foreach ($rules as [$text, $strict, $loose]) {
    check(PhpSerialized::isSerialized($text) === $strict && PhpSerialized::isSerialized($text, false) === $loose, 'is_serialized(' . json_encode($text) . ') strict ' . json_encode($strict) . ', not strict ' . json_encode($loose));
}
check(count($rules) >= 70, 'the table has 70 texts at least: ' . count($rules));
// Each text stored as the table says WordPress stores it (serialized again when not strict takes it
// for serialized), apart from the reader's own rule, and read back once: the text.
foreach ($rules as [$text, , $loose]) {
    $back = PhpSerialized::readMeta($loose ? serialize($text) : $text);
    check($back === ['ok' => true, 'value' => $text], 'stored as WordPress stores it and read back: ' . json_encode($text));
}

/**
 * What update_metadata() stores for a string or an array (maybe_serialize), by the reader's own rule
 * (isSerialized, not strict): what this checks is that readMeta() undoes it. The rule itself is checked
 * by the table above (and was compared once with WordPress's own code, §9.6.1).
 */
function stored(string|array $value): string
{
    return is_array($value) || PhpSerialized::isSerialized($value, false) ? serialize($value) : $value;
}

check(PhpSerialized::readMeta('hello') === ['ok' => true, 'value' => 'hello'] && PhpSerialized::readMeta('') === ['ok' => true, 'value' => ''], 'a plain string as it is');
check(PhpSerialized::readMeta(' a:1:{i:0;s:1:"x";} ')['value'] === ['x'], 'a serialized value with spaces around it read, as WordPress trims it');
check(PhpSerialized::readMeta('b:0;') === ['ok' => true, 'value' => false] && PhpSerialized::readMeta('N;') === ['ok' => true, 'value' => null], 'false and null read');
$typed = 'a:1:{i:0;s:1:"x";}';
check(stored($typed) === 's:18:"a:1:{i:0;s:1:"x";}";' && PhpSerialized::readMeta(stored($typed))['value'] === $typed, 'a string typed as a serialized array is stored serialized again, and read back once: the string');
check(PhpSerialized::readMeta(serialize(serialize(['x'])))['value'] === serialize(['x']), 'a value serialized twice read once: a string');
foreach (['O:8:"stdClass":0:{}', 'E:7:"Foo:Bar";', 'a:1:{i:0;O:8:"stdClass":0:{}}'] as $text) {
    check((PhpSerialized::readMeta($text)['reason'] ?? null) === 'object', 'an object WordPress would read is refused, not given as a string: ' . $text);
}
foreach (['C:3:"Foo":0:{}', 'r:1;', 'd:INF;', 'i:5;x', 'S:1:"a";'] as $text) {
    check(PhpSerialized::readMeta($text) === ['ok' => true, 'value' => $text], 'a text WordPress does not take for serialized is a string as it is: ' . $text);
}
check((PhpSerialized::readMeta('a:0:{};')['reason'] ?? null) === 'trailing', 'a text WordPress takes for serialized with something after its value is refused');
check((PhpSerialized::readMeta(" s:1:\"ab\"; ")['at'] ?? null) === 6, 'an offset is in the trimmed text');

// Strings and arrays made at random, stored as WordPress stores them, read back as they were.
$metaTried = $metaWrong = $looksSerialized = 0;
mt_srand(11);
for ($i = 0; $i < 4000; $i++) {
    $value = match (mt_rand(0, 3)) {
        0 => randomString(12),
        1 => serialize(randomValue(2)),
        2 => [' ', "\t", "\n", ''][mt_rand(0, 3)] . serialize(randomValue(2)) . [' ', "\n", '', 'x', ';', '}'][mt_rand(0, 5)],
        default => is_array($v = randomValue(0)) ? $v : [$v],
    };
    $metaTried++;
    if (is_string($value) && PhpSerialized::isSerialized($value, false)) {
        $looksSerialized++;
    }
    $back = PhpSerialized::readMeta(stored($value));
    if (!$back['ok'] || serialize($back['value']) !== serialize($value)) {
        $metaWrong++;
    }
}
check($metaWrong === 0 && $looksSerialized > 1000, "values stored as WordPress stores them read back as they were: {$metaTried} tried ({$looksSerialized} strings that look serialized), {$metaWrong} not");
$info[] = "postmeta values (seed 11): {$metaTried} stored as WordPress does and read back the same, {$looksSerialized} of them strings that look serialized";

// ------------------------------------------------------------ part 7: time and memory at the limits

/** $arrays arrays made by $one (given the array's place) in one array. */
function arraysOf(int $arrays, callable $one): string
{
    $out = 'a:' . $arrays . ':{';
    for ($a = 0; $a < $arrays; $a++) {
        $out .= 'i:' . $a . ';' . $one($a);
    }
    return $out . '}';
}

// Keys that fall in one place of PHP's hash table make each new key walk all those before it: the
// shapes marked "one hash" are what the limit of 1,000 to an array is for (review of 2026-12-11: one
// array of 7,627 such keys took 0.11 s to read, 32 times its keys 0..n-1).
$oneHash = [
    'integer keys of one bucket, as many as fit' => [sameBucket(7_000, 16_384), false],
    '8 arrays of 1,000 integer keys of one bucket' => [arraysOf(8, static fn (): string => sameBucket(1_000, 2048)), true],
    '3 arrays of 1,000 string keys of one hash' => [arraysOf(3, static fn (): string => sameHash(1_000)), true],
    'a key twice, the last of 1,000 of one bucket' => ['a:1000:{' . substr(sameBucket(999, 2048), strlen('a:999:{'), -1) . 'i:0;N;}', false],
];
$largest = [
    '10,000 nulls in 10 arrays' => [$tenThousand, true],
    'a string of 99,989 bytes' => [$atBytes, true],
    '7,000 floats' => [rows(7_000, 'd:0.1;'), true],
    '900 floats of 100 bytes' => [listOf(900, 'd:' . str_repeat('7', 98) . '.1;'), true],
    '4,900 arrays of one' => [rows(4_900, 'a:1:{i:0;N;}'), true],
    '7,000 empty arrays' => [rows(7_000, 'a:0:{}'), true],
    '5,000 string keys' => [arraysOf(5, static function (int $a): string {
        $out = 'a:1000:{';
        for ($k = 0; $k < 1000; $k++) {
            $key = 'key-' . ($a * 1000 + $k);
            $out .= 's:' . strlen($key) . ':"' . $key . '";b:1;';
        }
        return $out . '}';
    }), true],
    '5,000 strings of 3 bytes' => [rows(5_000, 's:3:"あ";'), true],
    'arrays opened 11,111 times' => [str_repeat('a:1:{i:0;', 11_111), false],
    'an integer of 99,996 digits' => ['i:' . str_repeat('9', 99_996) . ';', false],
    'a float of 99,996 digits' => ['d:' . str_repeat('9', 99_996) . ';', false],
    'a count that lies' => ['a:1000:{' . str_repeat(' ', 99_990), false],
    'a length that lies' => ['s:99990:"' . str_repeat('x', 99_980), false],
    'a key twice, the last of 1,000' => ['a:1000:{' . substr(listOf(999, 'N;'), strlen('a:999:{'), -1) . 'i:0;N;}', false],
    ...$oneHash,
];
$slowest = 0.0;
$heaviest = 0;
foreach ($largest as $what => [$text, $reads]) {
    check(strlen($text) <= 100_000, "{$what}: within the size (" . strlen($text) . ' bytes)');
    $best = INF;
    for ($k = 0; $k < 3; $k++) {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $t = hrtime(true);
        $r = PhpSerialized::read($text);
        $best = min($best, (hrtime(true) - $t) / 1e9);
        $heaviest = max($heaviest, memory_get_peak_usage() - $before);
    }
    check($r['ok'] === $reads, "{$what}: " . ($reads ? 'read' : 'refused') . ' (' . ($r['ok'] ? 'read' : $r['reason']) . ')');
    if ($reads) {
        check(differs($text) === null, "{$what}: read as unserialize() reads it");
    }
    $slowest = max($slowest, $best);
    $r = null;
    check($best < 0.25, sprintf('%s: in less than 0.25 s (%.4f s)', $what, $best));
    if (isset($oneHash[$what])) {
        check($best < 0.05, sprintf('%s (one hash): in less than 0.05 s (%.4f s)', $what, $best));
        $info[] = sprintf('one hash: %s, %s in %.4f s', $what, $reads ? 'read' : 'refused', $best);
    }
}
check($heaviest < 16_000_000, 'no text at the limits takes 16 MB to read: ' . $heaviest);
$info[] = sprintf('texts at the limits: %d, the slowest %.4f s, the most memory %.1f MB (memory_limit %s)', count($largest), $slowest, $heaviest / 1_048_576, ini_get('memory_limit'));
// ------------------------------------------------------------ part 8: no unserialize() in WebGenEngine

// WebGenEngine's own PHP under packages/ (tests, their fixtures and the local data/ left out) never
// calls unserialize(), with allowed_classes or without: read by PHP's tokenizer, so that the word in a
// comment is not a call, and a name written \unserialize, Unserialize or as a string ('unserialize',
// for a callable) is.
/** The lines of $code naming unserialize as code: a name (any case, any namespace) or a string. */
function unserializeAt(string $code): array
{
    $lines = [];
    foreach (token_get_all($code) as $token) {
        if (!is_array($token)) {
            continue;
        }
        [$id, $text, $line] = $token;
        $name = match (true) {
            in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE], true) => substr($text, (int) strrpos('\\' . $text, '\\')),
            $id === T_CONSTANT_ENCAPSED_STRING => ltrim(substr($text, 1, -1), '\\'),
            default => '',
        };
        if (strtolower($name) === 'unserialize') {
            $lines[] = $line;
        }
    }
    return $lines;
}

$root = dirname(__DIR__);
$scanned = 0;
$calls = [];
if (!function_exists('token_get_all')) {
    check(false, 'PHP\'s tokenizer is there to look for unserialize()');
} else {
    $probe = "<?php\n// unserialize(\$a) in a comment\n\$b = \\UnSerialize(\$c);\n\$d = call_user_func('unserialize', \$e);\n/** unserialize() */\n\$f = \"unserialize\";\n";
    check(unserializeAt($probe) === [3, 4, 6], 'the look for unserialize() finds a call, a callable and a string, not a comment: ' . json_encode(unserializeAt($probe)));
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (!str_ends_with($path, '.php') || str_starts_with(basename($path), 'test') || preg_match('#(^|/)(tests|fixtures|node_modules)/#', $path) === 1 || str_starts_with($path, 'server/data/')) {
            continue;
        }
        $scanned++;
        foreach (unserializeAt((string) file_get_contents($file->getPathname())) as $line) {
            $calls[] = "{$path}:{$line}";
        }
    }
}
check($scanned >= 70 && $calls === [], "no unserialize() in WebGenEngine's own PHP ({$scanned} files read): " . implode(', ', $calls));
$info[] = "WebGenEngine's own PHP read for unserialize(): {$scanned} files, none";

$info[] = sprintf('all of it: %.1f s, %.1f MB at most', (hrtime(true) - $started) / 1e9, memory_get_peak_usage() / 1_048_576);

foreach ($info as $line) {
    echo "  {$line}\n";
}
foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (php-serialized): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
