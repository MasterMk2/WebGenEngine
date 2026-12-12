<?php
// Tests for Zip.php (docs/design/site-export.md §5): what it writes is read back as it was, by it and
// (fixtures/zips.json) what other tools write is read as they wrote it; every archive wrong in one of
// the ways §5.2 lists is refused as a whole with its reason. The broken ones are built here byte by
// byte (pack()), each a sound archive with one thing changed, so the reason is that thing's.
// Usage: php packages/server/test-zip.php

declare(strict_types=1);

require __DIR__ . '/Zip.php';

use WebGenEngine\Server\Zip;
use WebGenEngine\Server\ZipError;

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

/** The reason read() refuses $zip with, or "read" when it reads it. */
function refusal(string $zip, array $limits = [], ?bool $zlib = null): string
{
    try {
        Zip::read($zip, $limits, $zlib);
        return 'read';
    } catch (ZipError $e) {
        return $e->reason;
    }
}

/**
 * A file for zipOf(): its name and bytes, and what to write otherwise than a sound archive would. The
 * keys are the central record's (made, flags, method, crc, csize, usize, attributes, extra, disk, at),
 * and with "l" before them the local header's (lflags, lmethod, lname, lcrc, lcsize, lusize, lextra);
 * "data" is the data as written, "after" what comes after it (a data descriptor).
 */
function entry(string $name, string $bytes, array $o = []): array
{
    $deflate = ($o['method'] ?? 0) === 8;
    $data = $o['data'] ?? ($deflate ? gzdeflate($bytes) : $bytes);
    return $o + ['name' => $name, 'bytes' => $bytes, 'data' => $data, 'method' => $deflate ? 8 : 0, 'flags' => 0, 'made' => (3 << 8) | 20, 'crc' => crc32($bytes), 'csize' => strlen($data), 'usize' => strlen($bytes), 'attributes' => 0o100644 << 16, 'extra' => '', 'disk' => 0, 'after' => ''];
}

/**
 * An archive of $files as entry() describes them, its end record as $o says otherwise: count, onDisk,
 * disk, directoryDisk, size, at, comment; "before" and "after" are bytes around the whole, "between"
 * between the central directory and the end record; "pad" bytes before the first file that the
 * offsets count (as a self-extracting stub), and a file's "gap" bytes before its header, counted too.
 */
function zipOf(array $files, array $o = []): string
{
    $local = $o['pad'] ?? '';
    $central = '';
    foreach ($files as $f) {
        $local .= $f['gap'] ?? '';
        $at = $f['at'] ?? strlen($local);
        $lname = $f['lname'] ?? $f['name'];
        $lextra = $f['lextra'] ?? $f['extra'];
        $local .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, $f['lflags'] ?? $f['flags'], $f['lmethod'] ?? $f['method'], 0, 0x21, $f['lcrc'] ?? $f['crc'], $f['lcsize'] ?? $f['csize'], $f['lusize'] ?? $f['usize'], strlen($lname), strlen($lextra)) . $lname . $lextra . $f['data'] . $f['after'];
        $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', $f['made'], 20, $f['flags'], $f['method'], 0, 0x21, $f['crc'], $f['csize'], $f['usize'], strlen($f['name']), strlen($f['extra']), 0, $f['disk'], 0, $f['attributes'], $at) . $f['name'] . $f['extra'];
    }
    $comment = $o['comment'] ?? '';
    $end = "PK\x05\x06" . pack('vvvvVVv', $o['disk'] ?? 0, $o['directoryDisk'] ?? 0, $o['onDisk'] ?? count($files), $o['count'] ?? count($files), $o['size'] ?? strlen($central), $o['at'] ?? strlen($local), strlen($comment)) . $comment;
    return ($o['before'] ?? '') . $local . $central . ($o['between'] ?? '') . $end . ($o['after'] ?? '');
}

$page = "<Section>\n  <Heading level=\"1\">合成のトップ</Heading>\n  <Text>合成の文。</Text>\n</Section>\n";
$sound = [entry('manifest.json', "{}\n"), entry('pages/index.wge', str_repeat($page, 20), ['method' => 8])];

// ------------------------------------------------- part 1: written and read back

check(Zip::zlib(), 'this PHP has zlib (the images and CI do: site-export.md §5.3)');
$files = [['manifest.json', "{\n  \"a\": 1\n}\n"], ['pages/index.wge', str_repeat($page, 30)], ['pages/en/about.wge', "<Text>synthetic</Text>\n"], ['parts/header.wge', ''], ['media/0123456789abcdef.png', random_bytes(2000)], ['data/exhibitor/event-chorus.json', "{\n  \"v\": 1,\n  \"fields\": {\n    \"name\": \"合成\"\n  }\n}\n"]];
foreach ([true, false] as $deflate) {
    $zip = Zip::build($files, 1_765_262_400, 'Asia/Tokyo', $deflate);
    $entries = Zip::read($zip);
    check(array_column($entries, 'name') === array_column($files, 0), 'the names come back in their order (' . ($deflate ? 'deflated' : 'stored') . ')');
    $same = true;
    foreach ($entries as $k => $e) {
        $same = $same && Zip::extract($zip, $e) === $files[$k][1] && $e['dir'] === false && $e['flags'] === 0;
    }
    check($same, 'and each file\'s bytes (' . ($deflate ? 'deflated' : 'stored') . ')');
    check($deflate ? array_column($entries, 'method') === [0, 8, 8, 0, 0, 8] : array_column($entries, 'method') === [0, 0, 0, 0, 0, 0], 'deflated only where that is smaller (13 bytes of JSON, an empty file and random bytes are stored): ' . json_encode(array_column($entries, 'method')));
}
// The time is the site's clock: 2025-12-09 15:40 in Tokyo, as MS-DOS writes it.
$zip = Zip::build([['a.txt', 'x']], 1_765_262_400, 'Asia/Tokyo');
check(unpack('v2', $zip, 10) === [1 => (15 << 11) | (40 << 5), 2 => ((2025 - 1980) << 9) | (12 << 5) | 9], 'the time is written in the site\'s time zone');
check(Zip::read(Zip::build([], 0)) === [], 'an archive of nothing is read as nothing');
// The longest address a page may have (4 folders of 64 characters), under a folder too (review 2026-12-10).
$longest = 'webgenengine-draft-20261210-1200/pages/' . implode('/', [str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64)]) . '.wge';
check((static function () use ($longest): bool {
    try {
        return array_column(Zip::read(Zip::build([[$longest, 'x']], 0)), 'name') === [$longest];
    } catch (\Throwable) {
        return false;
    }
})(), 'a page at the longest address, under a folder (' . strlen($longest) . ' bytes), is written and read');
foreach (['../x', '/x', 'a\\b', 'a:b', 'x.', 'a//b', '', 'a/', "a\nb", 'ü.txt'] as $bad) {
    try {
        Zip::build([[$bad, 'x']], 0);
        check(false, 'a name it would not read is not written: ' . json_encode($bad));
    } catch (\InvalidArgumentException) {
        check(true, 'refused to write ' . json_encode($bad));
    }
}
try {
    Zip::build([['A.txt', 'x'], ['a.txt', 'y']], 0);
    check(false, 'two names that differ in case only are not written');
} catch (\InvalidArgumentException) {
    check(true, 'two names that differ in case only are not written');
}
// Without zlib: written stored, read where stored, and a deflated one refused with its reason.
$stored = Zip::build($files, 0, 'UTC', false);
check(count(Zip::read($stored, [], false)) === count($files), 'without zlib a stored archive is read');
check(refusal(Zip::build($files, 0, 'UTC', true), [], false) === 'no-zlib', 'without zlib a deflated one is refused, saying so');

// ------------------------------------------------- part 2: what other tools wrote (fixtures/zips.json)

$fixtures = json_decode((string) file_get_contents(__DIR__ . '/fixtures/zips.json'), true, 32, JSON_THROW_ON_ERROR);
foreach ($fixtures['zips'] as $sample) {
    $zip = (string) base64_decode($sample['base64'], true);
    if (isset($sample['refused'])) {
        check(refusal($zip) === $sample['refused'], "{$sample['name']} ({$sample['made']}) is refused: " . refusal($zip));
        continue;
    }
    $got = [];
    $folders = [];
    foreach (Zip::read($zip) as $e) {
        if (isset($sample['sjisFolder'])) {
            // A folder whose name cannot be read: each file by the rest of its name, the folder's bytes kept.
            $folders[] = $e['folder'];
            if ($e['name'] === null && !$e['dir']) {
                $got[$e['tail']] = Zip::extract($zip, $e);
            }
        } elseif (!$e['dir']) {
            $got[$e['name']] = Zip::extract($zip, $e);
        }
    }
    if (isset($sample['sjisFolder'])) {
        check(array_unique($folders) === [$sample['sjisFolder']], "{$sample['name']}: every name's first part is the folder's bytes");
    }
    $want = [];
    foreach ($fixtures['files'] as $name => $bytes) {
        $want[($sample['folder'] ?? '') . $name] = $bytes;
    }
    ksort($got);
    ksort($want);
    check($got === $want, "{$sample['name']} ({$sample['made']}) is read as its files: " . json_encode(array_keys($got)));
}

// ------------------------------------------------- part 3: sound ones of the forms tools use

check(refusal(zipOf($sound)) === 'read', 'the sound archive built by hand is read');
// A data descriptor, with and without its signature, the local header's CRC and sizes 0.
foreach (["PK\x07\x08", ''] as $sig) {
    $f = entry('pages/index.wge', $page, ['method' => 8, 'flags' => 0x08]);
    $f += ['lcrc' => 0, 'lcsize' => 0, 'lusize' => 0];
    $f['after'] = $sig . pack('VVV', $f['crc'], $f['csize'], $f['usize']);
    $zip = zipOf([$f]);
    $e = Zip::read($zip)[0];
    check(Zip::extract($zip, $e) === $page, 'a data descriptor ' . ($sig === '' ? 'without' : 'with') . ' its signature is read');
}
$zip = zipOf([entry('site/', '', ['attributes' => 0o40755 << 16]), entry('site/manifest.json', '{}')], ['comment' => 'a comment']);
check(array_column(Zip::read($zip), 'dir') === [true, false], 'an entry for a folder, and a comment, are read');
$zip = zipOf([entry('empty.txt', '', ['method' => 8, 'data' => gzdeflate('')]), entry('none.txt', '', ['method' => 8, 'data' => ''])]);
check(array_map(static fn (array $e): string => Zip::extract($zip, $e), Zip::read($zip)) === ['', ''], 'an empty file deflated, and one marked deflated with no data, are empty');
$zip = zipOf([entry('none.txt', '', ['method' => 8, 'data' => ''])]);
check(array_map(static fn (array $e): string => Zip::extract($zip, $e), Zip::read($zip, [], false)) === [''], 'the one with no data is read without zlib too');
$zip = zipOf([entry('pages/日本語.wge', 'x', ['flags' => 0x0800])]);
check(Zip::read($zip)[0]['name'] === 'pages/日本語.wge', 'a name marked UTF-8 is read as it is');
// Shift_JIS without the mark ("表" is 95 5C: its second byte is "\" in ASCII): not read by name, not refused.
$zip = zipOf([entry("pages/\x95\x5C.wge", 'x', ['made' => 20, 'attributes' => 0x20])]);
$e = Zip::read($zip)[0];
check($e['name'] === null && $e['shown'] === 'pages/\\x95\\.wge' && Zip::extract($zip, $e) === 'x' && $e['tail'] === null && $e['folder'] === null, 'a name neither UTF-8 nor ASCII is not used, nor taken for a "\\", and is shown safely: ' . $e['shown']);
// A folder named in Shift_JIS ("ソース": 83 5C 81 5B 83 58) without the mark, as Explorer zips one: the rest of each name.
$sjis = "\x83\x5C\x81\x5B\x83\x58";
$zip = zipOf([entry("{$sjis}/", '', ['made' => 20, 'attributes' => 0x10]), entry("{$sjis}/manifest.json", '{}', ['made' => 20, 'attributes' => 0x20]), entry("{$sjis}/pages/index.wge", 'x', ['made' => 20, 'attributes' => 0x20])]);
$read = Zip::read($zip);
check(array_column($read, 'tail') === ['', 'manifest.json', 'pages/index.wge'] && array_column($read, 'folder') === array_fill(0, 3, bin2hex($sjis)) && array_column($read, 'dir') === [true, false, false] && array_column($read, 'name') === [null, null, null], 'a folder whose name cannot be read: its bytes, and the rest of each name, read as names are: ' . json_encode(array_column($read, 'tail')));
$tails = static fn (string $zip): array => array_column(Zip::read($zip), 'tail');
check($tails(zipOf([entry("{$sjis}/../x.wge", 'x', ['made' => 20])])) === [null] && $tails(zipOf([entry("{$sjis}/pages/\x95.wge", 'x', ['made' => 20])])) === [null] && $tails(zipOf([entry("{$sjis}/a\\b", 'x', ['made' => 20])])) === [null] && $tails(zipOf([entry("/{$sjis}", 'x', ['made' => 20])])) === [null], 'the rest is no name unless a name read() accepts, in ASCII (no "..", no other bytes, no "\\", not from the root)');
// A Shift_JIS name with an Info-ZIP Unicode Path field (0x7075) for it, as 7-Zip and WinRAR write:
// the field's UTF-8 name is the name when its CRC is the Shift_JIS name's; a stale one is passed over.
$sj = mb_convert_encoding('サイト/manifest.json', 'SJIS-win', 'UTF-8');
$path7075 = static fn (int $crc): string => pack('vvCV', 0x7075, 5 + strlen('サイト/manifest.json'), 1, $crc) . 'サイト/manifest.json';
check(array_column(Zip::read(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => $path7075(crc32($sj))])])), 'name') === ['サイト/manifest.json'], 'a Shift_JIS name with its Unicode Path field is read by the field\'s UTF-8 name');
check(array_column(Zip::read(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => $path7075(crc32($sj) ^ 1)])])), 'name') === [null], 'with a field whose CRC is not the name\'s (stale), the name is not read');
check(refusal(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => pack('vvCV', 0x7075, 5 + 7, 1, crc32($sj)) . '../x.js'])])) === 'name', 'and the field\'s name is checked as any name is');
// The local header must give the same name: another in its field, or a field in one header only.
$otherPath = pack('vvCV', 0x7075, 5 + strlen('サイト/other.json'), 1, crc32($sj)) . 'サイト/other.json';
check(refusal(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => $path7075(crc32($sj)), 'lextra' => $otherPath])])) === 'mismatch', 'a Unicode Path field saying another name in the local header: refused (mismatch)');
check(refusal(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => $path7075(crc32($sj)), 'lextra' => ''])])) === 'mismatch', 'the field in the central directory only: refused (mismatch)');
check(refusal(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => '', 'lextra' => $path7075(crc32($sj))])])) === 'mismatch', 'the field in the local header only: refused (mismatch)');
// Two Unicode Path fields in one header (the same two in both): tools differ on which is the name
// (WGE and Python the last, 7-Zip and Windows' tar the first; review 2026-12-10), so it is refused.
$pathOf = static fn (string $name): string => pack('vvCV', 0x7075, 5 + strlen($name), 1, crc32($sj)) . $name;
$twoPaths = $pathOf('manifest.json') . $pathOf('pages/index.wge');
check(refusal(zipOf([entry($sj, '{}', ['made' => 20, 'extra' => $twoPaths])])) === 'name', 'two Unicode Path fields in one header: refused (name)');
check(refusal(zipOf([entry('manifest.json', '{}', ['extra' => $pathOf('manifest.json') . $pathOf('manifest.json')])])) === 'name', 'the same Unicode Path field twice, on a name that reads: refused (name)');
// Any other field twice in one header: refused too, as a zip no tool makes (corrupt).
$stamp = pack('vvCV', 0x5455, 5, 1, 1_765_262_400);
check(refusal(zipOf([entry('manifest.json', '{}', ['extra' => $stamp . $stamp])])) === 'corrupt', 'a time field twice in one header: refused (corrupt)');
check(refusal(zipOf([entry('manifest.json', '{}', ['extra' => $stamp])])) === 'read', 'a time field once: read');
// Names are said safely: control characters, and those that turn or hide text, as codes (review 2026-12-10).
check(method_exists(Zip::class, 'display') && Zip::display("pages/a\u{061C}b\u{2028}c\u{202E}d\u{200B}e\u{2066}f.wge") === 'pages/a\\u{061C}b\\u{2028}c\\u{202E}d\\u{200B}e\\u{2066}f.wge' && Zip::display("x\x01y") === 'x\\u{0001}y' && Zip::display("\x95\x5C") === '\\x95\\', 'a name to show: U+061C, U+2028, U+202E, U+200B, U+2066 and control characters as codes; bytes not UTF-8 as \\xNN');
// Windows and Python on Windows (made by MS-DOS): a file's attributes are not a link.
check(refusal(zipOf([entry('a.txt', 'x', ['made' => 20, 'attributes' => 0x20]), entry('b.txt', 'y', ['made' => 20, 'attributes' => 0x81b60000])])) === 'read', 'MS-DOS\'s attributes of plain files are read');

// ------------------------------------------------- part 4: refused, each for its reason

$cases = [];
$cases['too-large'] = [zipOf($sound), ['bytes' => 100]];
$cases['not-zip: nothing'] = [''];
$cases['not-zip: not a zip'] = [str_repeat('not a zip at all ', 10)];
$cases['not-zip: bytes after the end'] = [zipOf($sound, ['after' => 'tail'])];
$cases['not-zip: the end record cut short'] = [substr(zipOf($sound), 0, -3)];
$cases['layout: bytes before (the offsets no longer meet)'] = [zipOf($sound, ['before' => 'MZ......'])];
$cases['layout: bytes between the directory and the end'] = [zipOf($sound, ['between' => 'xx'])];
$cases['layout: the count says more than there are'] = [zipOf($sound, ['count' => 3, 'onDisk' => 3])];
$cases['layout: the directory\'s size is wrong'] = [zipOf($sound, ['size' => 10])];
$inner = "PK\x05\x06" . pack('vvvvVVv', 0, 0, 0, 0, 0, 0, 0);
$cases['layout: a second end record in the comment'] = [zipOf($sound, ['comment' => 'x' . $inner])];
// Bytes pointed at from nowhere, the offsets counting them (a self-extracting stub, a polyglot; review 2026-12-10).
$cases['layout: bytes before the first file, the offsets past them'] = [zipOf($sound, ['pad' => "%PDF-1.4\n" . str_repeat('X', 100) . "\n%%EOF\n"])];
$hidden = "PK\x03\x04" . pack('vvvvvVVVvv', 10, 0, 0, 0, 0x21, crc32('hidden'), 6, 6, 16, 0) . 'pages/hidden.wge' . 'hidden';
$cases['layout: bytes between two files (another header in them)'] = [zipOf([entry('manifest.json', '{}'), entry('README.txt', 'hi', ['gap' => $hidden])])];
$cases['corrupt: a folder\'s entry with data that is no deflate'] = [zipOf([entry('manifest.json', '{}'), entry('x/', '', ['method' => 8, 'data' => str_repeat("\xff", 64), 'crc' => 0x12345678])])];
$cases['zip64: the count'] = [zipOf($sound, ['count' => 0xFFFF, 'onDisk' => 0xFFFF])];
$cases['zip64: a size'] = [zipOf([entry('a.txt', 'x', ['usize' => 0xFFFFFFFF])])];
$cases['zip64: its field'] = [zipOf([entry('a.txt', 'x', ['extra' => pack('vv', 1, 8) . pack('P', 1)])])];
$cases['zip64: its locator'] = [zipOf($sound, ['between' => "PK\x06\x07" . pack('VPV', 0, 0, 1)])];
$cases['multi-disk: the disk'] = [zipOf($sound, ['disk' => 1])];
$cases['multi-disk: on this disk'] = [zipOf($sound, ['onDisk' => 1])];
$cases['multi-disk: a file\'s disk'] = [zipOf([entry('a.txt', 'x', ['disk' => 1])])];
$cases['too-many'] = [zipOf($sound), ['entries' => 1]];
$cases['encrypted: bit 0'] = [zipOf([entry('a.txt', 'x', ['flags' => 0x01])])];
$cases['encrypted: strong (bit 6)'] = [zipOf([entry('a.txt', 'x', ['flags' => 0x41])])];
$cases['encrypted: the directory hidden (bit 13)'] = [zipOf([entry('a.txt', 'x', ['flags' => 0x2000])])];
$cases['flags: one not known (bit 4)'] = [zipOf([entry('a.txt', 'x', ['flags' => 0x10])])];
foreach ([12 => 'bzip2', 14 => 'LZMA', 93 => 'Zstandard', 99 => 'AES'] as $method => $what) {
    $cases["method: {$what}"] = [zipOf([entry('a.txt', 'x', ['method' => $method, 'data' => 'x'])])];
}
$names = [
    'climbs out' => '../x.wge', 'climbs out inside' => 'pages/../../x.wge', 'from the root' => '/etc/x', 'a drive' => 'C:/x.wge', 'a colon' => 'pages/a:b.wge',
    'a dot part' => 'pages/./x.wge', 'an empty part' => 'pages//x.wge', 'a part ending in a dot' => 'pages/x.', 'a part ending in a space' => 'pages /x.wge',
    'a control character' => "pages/x\x01.wge", 'NUL' => "pages/x\x00.wge", 'a line end' => "pages/x\n.wge", 'too long' => 'pages/' . str_repeat('a', 510) . '.wge',
    'too deep' => implode('/', array_fill(0, 9, 'a')) . '.wge', 'empty' => '',
];
foreach ($names as $what => $name) {
    $cases["name: {$what}"] = [zipOf([entry($name, 'x')])];
}
$cases['backslash: as Windows PowerShell 5.1 writes folders'] = [zipOf([entry('pages\\index.wge', 'x')])];
$cases['name: "\" that is no folder'] = [zipOf([entry('a\\..\\b', 'x')])];
$cases['name: marked UTF-8 but not'] = [zipOf([entry("pages/\xff.wge", 'x', ['flags' => 0x0800])])];
$cases['name: the Unicode Path field says another'] = [zipOf([entry('pages/a.wge', 'x', ['extra' => pack('vvCV', 0x7075, 5 + 11, 1, 0) . 'pages/b.wge'])])];
$cases['name: the local header\'s Unicode Path field says another'] = [zipOf([entry('pages/a.wge', 'x', ['lextra' => pack('vvCV', 0x7075, 5 + 11, 1, 0) . 'pages/b.wge'])])];
$cases['symlink: Unix'] = [zipOf([entry('pages/x.wge', '/etc/passwd', ['attributes' => 0o120777 << 16])])];
$cases['symlink: a device'] = [zipOf([entry('pages/x.wge', '', ['attributes' => 0o20644 << 16])])];
$cases['symlink: a FIFO'] = [zipOf([entry('pages/x.wge', '', ['attributes' => 0o10644 << 16])])];
$cases['symlink: macOS'] = [zipOf([entry('pages/x.wge', '../x', ['made' => (19 << 8) | 20, 'attributes' => 0o120755 << 16])])];
$cases['symlink: Windows\' reparse point'] = [zipOf([entry('pages/x.wge', 'x', ['made' => 20, 'attributes' => 0x420])])];
$cases['symlink: NTFS\' reparse point'] = [zipOf([entry('pages/x.wge', 'x', ['made' => (10 << 8) | 20, 'attributes' => 0x400])])];
$cases['duplicate: the same name'] = [zipOf([entry('pages/x.wge', 'a'), entry('pages/x.wge', 'b')])];
$cases['duplicate: the case only'] = [zipOf([entry('pages/X.wge', 'a'), entry('pages/x.wge', 'b')])];
$cases['duplicate: a file and a folder'] = [zipOf([entry('pages', 'a'), entry('pages/x.wge', 'b')])];
$cases['duplicate: a file and a folder\'s entry'] = [zipOf([entry('pages/', ''), entry('Pages', 'b')])];
$cases['duplicate: a folder\'s entry twice'] = [zipOf([entry('pages/', ''), entry('pages/', '')])];
$cases['duplicate: under a folder whose name cannot be read'] = [zipOf([entry("\x83\x58/pages/A.wge", 'a', ['made' => 20]), entry("\x83\x58/pages/a.wge", 'b', ['made' => 20])])];
$cases['entry-too-large: as said'] = [zipOf([entry('a.txt', str_repeat('a', 2000), ['method' => 8])]), ['entryBytes' => 1000]];
$cases['total-too-large'] = [zipOf([entry('a.txt', str_repeat('a', 600), ['method' => 8]), entry('b.txt', str_repeat('b', 600), ['method' => 8])]), ['entryBytes' => 1000, 'totalBytes' => 1000]];
// A zip bomb that says what it opens to: refused before anything is opened.
$bomb = str_repeat("\0", 10_000_000);
$cases['entry-too-large: a bomb (10 MB of zeros in ' . strlen(gzdeflate($bomb, 9)) . ' bytes)'] = [zipOf([entry('bomb.txt', $bomb, ['method' => 8, 'data' => gzdeflate($bomb, 9)])])];
// One that lies (says 100 bytes): stopped once more comes out than it said.
$cases['corrupt: a bomb that says it is small'] = [zipOf([entry('bomb.txt', $bomb, ['method' => 8, 'data' => gzdeflate($bomb, 9), 'usize' => 100])])];
$cases['mismatch: the local name'] = [zipOf([entry('pages/a.wge', 'x', ['lname' => 'pages/b.wge'])])];
$cases['mismatch: the local method'] = [zipOf([entry('pages/a.wge', 'x', ['lmethod' => 8])])];
$cases['mismatch: the local flags'] = [zipOf([entry('pages/a.wge', 'x', ['lflags' => 0x08])])];
$cases['mismatch: the local CRC'] = [zipOf([entry('pages/a.wge', 'x', ['lcrc' => 1])])];
$cases['mismatch: the local sizes'] = [zipOf([entry('pages/a.wge', 'xyz', ['lusize' => 2, 'lcsize' => 2])])];
$cases['mismatch: stored with two sizes'] = [zipOf([entry('pages/a.wge', 'xyz', ['usize' => 4])])];
$cases['mismatch: a folder with bytes'] = [zipOf([entry('pages/', 'xyz')])];
$cases['mismatch: no local header there'] = [zipOf([entry('a.txt', 'x'), entry('b.txt', 'y', ['at' => 3])])];
// a.txt's local header and data take 30 + 5 + 1 bytes: the central directory starts at 36.
$cases['mismatch: pointing into the directory'] = [zipOf([entry('a.txt', 'x', ['at' => 36])])];
$descriptor = static function (array $o) use ($page): array {
    $f = entry('pages/index.wge', $page, ['method' => 8, 'flags' => 0x08, 'lcrc' => 0, 'lcsize' => 0, 'lusize' => 0]);
    $f['after'] = "PK\x07\x08" . pack('VVV', $o['crc'] ?? $f['crc'], $o['csize'] ?? $f['csize'], $o['usize'] ?? $f['usize']);
    return $f;
};
$cases['mismatch: the data descriptor\'s CRC'] = [zipOf([$descriptor(['crc' => 7])])];
$cases['mismatch: the data descriptor\'s size'] = [zipOf([$descriptor(['usize' => 1])])];
$cases['mismatch: no data descriptor'] = [zipOf([entry('pages/index.wge', $page, ['method' => 8, 'flags' => 0x08])])];
$cases['mismatch: the local header says other sizes, with a descriptor'] = [zipOf([array_merge($descriptor([]), ['lusize' => 5])])];
// Overlapping files (the way of the zip bombs that reuse one file's data): b's header is inside a's data.
$b = "PK\x03\x04" . pack('vvvvvVVVvv', 10, 0, 0, 0, 0x21, crc32('yy'), 2, 2, 5, 0) . 'b.txt' . 'yy';
$cases['overlap: one file\'s data inside another\'s'] = [zipOf([entry('a.txt', 'aa' . $b . 'aa'), entry('b.txt', 'yy', ['at' => 30 + 5 + 2])])];
$cases['corrupt: not deflate'] = [zipOf([entry('a.txt', 'hello', ['method' => 8, 'data' => "\xff\xff\xff\xff\xff"])])];
$cases['corrupt: deflate cut short'] = [zipOf([entry('a.txt', str_repeat($page, 5), ['method' => 8, 'data' => substr(gzdeflate(str_repeat($page, 5)), 0, -4)])])];
$cases['corrupt: bytes after the deflate stream'] = [zipOf([entry('a.txt', $page, ['method' => 8, 'data' => gzdeflate($page) . 'hidden'])])];
$cases['corrupt: deflate that opens to less'] = [zipOf([entry('a.txt', $page, ['method' => 8, 'usize' => strlen($page) + 1])])];
$cases['corrupt: an extra field that runs over'] = [zipOf([entry('a.txt', 'x', ['extra' => pack('vv', 0x5455, 40) . 'abc'])])];
$cases['crc: stored'] = [zipOf([entry('a.txt', 'hello', ['crc' => crc32('hellp')])])];
$cases['crc: deflated'] = [zipOf([entry('a.txt', $page, ['method' => 8, 'crc' => crc32($page) ^ 1])])];
$cases['no-zlib'] = [zipOf($sound), [], false];

foreach ($cases as $what => $case) {
    $want = explode(':', $what)[0];
    $got = refusal($case[0], $case[1] ?? [], $case[2] ?? null);
    check($got === $want, "refused ({$what}): {$got}");
}
check(count($cases) >= 80, 'at least 80 archives wrong in one way: ' . count($cases));
// The reason names the file it is about, shown safely.
try {
    Zip::read(zipOf([entry("pages/\u{202E}gpj.wge", '/etc', ['flags' => 0x0800, 'attributes' => 0o120777 << 16])]));
    check(false, 'a link is refused');
} catch (ZipError $e) {
    check($e->reason === 'symlink' && $e->entry === 'pages/\\u{202E}gpj.wge', 'the file named, its direction mark shown as a code: ' . $e->entry);
}
// The bomb that lies is stopped early: no more than a step's output is ever held.
$lying = $cases['corrupt: a bomb that says it is small'][0];
$cases = $bomb = null;
memory_reset_peak_usage();
$before = memory_get_usage();
refusal($lying);
check(memory_get_peak_usage() - $before < 8_000_000, 'the lying bomb never grows past a few MB: ' . (memory_get_peak_usage() - $before));

// ------------------------------------------------- part 5: written as it is sent (Zip::stream; a backup taken out, operations.md §3.4)
// Files read from the disk a piece at a time and words of the caller's, stored: the length said
// before, every piece at most 1 MB, read back whole; a file that changed between the two readings
// is refused rather than sent wrong; the names as build() takes them.
check(method_exists(Zip::class, 'stream'), 'Zip::stream is there');
if (method_exists(Zip::class, 'stream')) {
    $dir = sys_get_temp_dir() . '/wge-zip-stream-' . bin2hex(random_bytes(4));
    mkdir($dir . '/sub', 0700, true);
    $big = random_bytes(2_500_000);
    file_put_contents($dir . '/big.bin', $big);
    file_put_contents($dir . '/sub/empty.txt', '');
    $plan = Zip::stream([['b/big.bin', $dir . '/big.bin'], ['b/sub/empty.txt', $dir . '/sub/empty.txt'], ['README.txt', null, "words\n"]], 1_765_500_000);
    $pieces = [];
    ($plan['send'])(static function (string $piece) use (&$pieces): void {
        $pieces[] = $piece;
    });
    $streamed = implode('', $pieces);
    $entries = [];
    try {
        foreach (Zip::read($streamed) as $e) {
            $entries[$e['name']] = Zip::extract($streamed, $e);
        }
    } catch (ZipError $e) {
        $entries = ['refused' => $e->getMessage()];
    }
    check(strlen($streamed) === $plan['length'] && max(array_map('strlen', $pieces)) <= 1 << 20 && $entries === ['b/big.bin' => $big, 'b/sub/empty.txt' => '', 'README.txt' => "words\n"], 'streamed: the length said before, pieces of 1 MB at most, read back whole: ' . json_encode(array_map('strlen', $entries)));
    $changing = Zip::stream([['b/big.bin', $dir . '/big.bin']], 1_765_500_000);
    file_put_contents($dir . '/big.bin', 'shorter now');
    $threw = null;
    try {
        ($changing['send'])(static function (string $piece): void {
        });
    } catch (\RuntimeException $e) {
        $threw = $e->getMessage();
    }
    check($threw !== null, 'a file that changed between its CRC and its sending: refused, not sent wrong');
    $badName = null;
    try {
        Zip::stream([['../up.txt', null, 'x']], 1_765_500_000);
    } catch (\InvalidArgumentException $e) {
        $badName = $e->getMessage();
    }
    check($badName !== null, 'a name build() would not write: refused');
    unlink($dir . '/big.bin');
    unlink($dir . '/sub/empty.txt');
    rmdir($dir . '/sub');
    rmdir($dir);
}

echo 'php ' . PHP_VERSION . ' (zip): ' . $passed . ' passed, ' . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "  FAIL: {$f}\n";
}
exit($failures === [] ? 0 : 1);
