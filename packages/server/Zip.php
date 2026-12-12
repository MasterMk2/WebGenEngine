<?php
// Zip files read and written by PHP alone (docs/design/site-export.md §5): the zip extension
// (ZipArchive) is missing from the image and from many rental servers, zlib is not. Written: each
// file raw-deflated when that makes it smaller, else stored; no data descriptors, no zip64, no
// encryption, ASCII names. Read: stored and deflated only, and as input from no one to be trusted:
// the whole archive is checked before anything in it is used (its size, the number of files, the
// sizes they say they open to, their names, the central directory against each local header, the
// ranges their data take, and every file's CRC as it is opened in memory), and refused as a whole
// with a reason (ZipError) when any of it is wrong. Nothing here touches a file or the network:
// bytes in, values out, so the tests give it bytes made by hand.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class ZipError extends \RuntimeException
{
    public function __construct(
        /** Why, as site-export.md §5.2 names it: too-large, not-zip, zip64, name, crc, … */
        public readonly string $reason,
        /** The file in the archive it is about, shown safely (null: the archive as a whole) */
        public readonly ?string $entry = null,
    ) {
        parent::__construct($reason . ($entry === null ? '' : ' (' . $entry . ')'));
    }
}

final class Zip
{
    /** What an archive read here may hold at most (site-export.md §5.4); a caller may lower them. */
    public const LIMITS = [
        // The archive's own bytes.
        'bytes' => 16_777_216,
        'entries' => 5_000,
        // One file opened, and all of them together, as their headers say before any is opened.
        'entryBytes' => 2_500_000,
        'totalBytes' => 67_108_864,
    ];

    private const LOCAL = "PK\x03\x04";
    private const CENTRAL = "PK\x01\x02";
    private const END = "PK\x05\x06";
    private const DESCRIPTOR = "PK\x07\x08";
    private const ZIP64_LOCATOR = "PK\x06\x07";
    /** Flags read: 1 and 2 (how hard deflate tried), 3 (sizes after the data), 11 (the name is UTF-8). */
    private const FLAGS_KNOWN = 0x080E;
    /** Encryption, of the old kind (0), the strong kind (6) and with the central directory hidden (13). */
    private const FLAGS_ENCRYPTED = 0x2041;
    private const FLAG_DESCRIPTOR = 0x0008;
    private const FLAG_UTF8 = 0x0800;
    /**
     * A name's bytes at most: a page's address may be 4 folders of 64 characters (site.md §3), 269
     * bytes as pages/….wge, and more under a folder it is zipped in (review 2026-12-10).
     */
    private const MAX_NAME = 512;
    private const MAX_DEPTH = 8;
    /** Deflated data is opened this many bytes at a time, so one step never makes more than about 4 MB. */
    private const CHUNK = 4096;

    /** Whether this PHP has zlib's deflate (gzdeflate) and the inflating that can be stopped part way (inflate_init). */
    public static function zlib(): bool
    {
        return function_exists('gzdeflate') && function_exists('inflate_init');
    }

    // ------------------------------------------------------------ writing

    /**
     * An archive of $files ([name, bytes], in that order), each dated $time (seconds) as the clock
     * reads in $timeZone (zip keeps no zone). Deflated where that is smaller and $deflate allows
     * (null: when this PHP has zlib), else stored. The names must be ones read() accepts, in ASCII.
     *
     * @param list<array{0: string, 1: string}> $files
     */
    public static function build(array $files, int $time, string $timeZone = 'UTC', ?bool $deflate = null): string
    {
        $deflate ??= self::zlib();
        [$dosTime, $dosDate] = self::dosTime($time, $timeZone);
        $seen = [];
        $local = [];
        $central = [];
        $offset = 0;
        foreach ($files as [$name, $bytes]) {
            if (!is_string($name) || !is_string($bytes) || preg_match('/[^\x20-\x7e]/', $name) === 1 || str_ends_with($name, '/') || self::nameProblem($name) !== null) {
                throw new \InvalidArgumentException('not a name to write in a zip: ' . json_encode($name));
            }
            if (isset($seen[strtolower($name)])) {
                throw new \InvalidArgumentException('the same name twice in a zip: ' . $name);
            }
            $seen[strtolower($name)] = true;
            $crc = crc32($bytes);
            $data = $bytes;
            $method = 0;
            if ($deflate && $bytes !== '') {
                $packed = gzdeflate($bytes, 6);
                if ($packed !== false && strlen($packed) < strlen($bytes)) {
                    [$data, $method] = [$packed, 8];
                }
            }
            if (strlen($data) >= 0xFFFFFFFF || strlen($bytes) >= 0xFFFFFFFF || $offset >= 0xFFFFFFFF) {
                throw new \InvalidArgumentException('too large for a zip without zip64');
            }
            $needed = $method === 8 ? 20 : 10;
            // Version needed, flags, method, time, date, CRC, sizes, the name's length: the same in both headers.
            $common = pack('vvvvvVVVv', $needed, 0, $method, $dosTime, $dosDate, $crc, strlen($data), strlen($bytes), strlen($name));
            $local[] = self::LOCAL . $common . pack('v', 0) . $name . $data;
            // Made by Unix (3) to zip 2.0; a plain file that anyone may read and its owner write (0644).
            $central[] = self::CENTRAL . pack('v', (3 << 8) | 20) . $common . pack('vvvvVV', 0, 0, 0, 0, 0o100644 << 16, $offset) . $name;
            $offset += 30 + strlen($name) + strlen($data);
        }
        if (count($files) > 0xFFFE) {
            throw new \InvalidArgumentException('too many files for a zip without zip64');
        }
        $directory = implode('', $central);
        return implode('', $local) . $directory . self::END . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($directory), $offset, 0);
    }

    /**
     * An archive written as it is sent, for what is too large to hold in memory (a backup taken out,
     * operations.md §3.3): each entry [name, the path of a file] or [name, null, bytes of the
     * caller's], stored (not deflated: a file is read once for its CRC and once to send), dated $time.
     * Answers its length (for Content-Length) and the function that sends it, a piece of 1 MB at most
     * to $write each time, which throws if a file's size changed in between. The names as build()
     * takes them; no zip64 (4 GB at most).
     *
     * @param list<array{0: string, 1: ?string, 2?: string}> $entries
     * @return array{length: int, send: \Closure(\Closure(string): void): void}
     */
    public static function stream(array $entries, int $time, string $timeZone = 'UTC'): array
    {
        [$dosTime, $dosDate] = self::dosTime($time, $timeZone);
        $seen = [];
        $plan = [];
        $central = [];
        $offset = 0;
        foreach ($entries as $entry) {
            [$name, $path] = $entry;
            $bytes = $entry[2] ?? '';
            if (!is_string($name) || preg_match('/[^\x20-\x7e]/', $name) === 1 || str_ends_with($name, '/') || self::nameProblem($name) !== null) {
                throw new \InvalidArgumentException('not a name to write in a zip: ' . json_encode($name));
            }
            if (isset($seen[strtolower($name)])) {
                throw new \InvalidArgumentException('the same name twice in a zip: ' . $name);
            }
            $seen[strtolower($name)] = true;
            if ($path !== null) {
                $size = is_file($path) && !is_link($path) ? filesize($path) : false;
                $hex = $size === false ? false : hash_file('crc32b', $path);
                if ($size === false || $hex === false) {
                    throw new \RuntimeException('not a file to put in a zip: ' . $name);
                }
                $crc = (int) hexdec($hex);
            } else {
                [$size, $crc] = [strlen($bytes), crc32($bytes)];
            }
            if ($size >= 0xFFFFFFFF || $offset >= 0xFFFFFFFF) {
                throw new \InvalidArgumentException('too large for a zip without zip64');
            }
            $common = pack('vvvvvVVVv', 10, 0, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name));
            $plan[] = [self::LOCAL . $common . pack('v', 0) . $name, $path, $bytes, $size];
            $central[] = self::CENTRAL . pack('v', (3 << 8) | 20) . $common . pack('vvvvVV', 0, 0, 0, 0, 0o100644 << 16, $offset) . $name;
            $offset += 30 + strlen($name) + $size;
        }
        if (count($plan) > 0xFFFE) {
            throw new \InvalidArgumentException('too many files for a zip without zip64');
        }
        $directory = implode('', $central);
        $end = self::END . pack('vvvvVVv', 0, 0, count($plan), count($plan), strlen($directory), $offset, 0);
        if ($offset + strlen($directory) >= 0xFFFFFFFF) {
            throw new \InvalidArgumentException('too large for a zip without zip64');
        }
        $send = static function (\Closure $write) use ($plan, $directory, $end): void {
            foreach ($plan as [$header, $path, $bytes, $size]) {
                $write($header);
                if ($path === null) {
                    if ($bytes !== '') {
                        $write($bytes);
                    }
                    continue;
                }
                $handle = @fopen($path, 'rb');
                if ($handle === false) {
                    throw new \RuntimeException('a file to send could not be opened');
                }
                $sent = 0;
                try {
                    while ($sent < $size) {
                        $piece = fread($handle, min(1 << 20, $size - $sent));
                        if ($piece === false || $piece === '') {
                            break;
                        }
                        $write($piece);
                        $sent += strlen($piece);
                    }
                    $more = fread($handle, 1);
                } finally {
                    fclose($handle);
                }
                if ($sent !== $size || ($more !== false && $more !== '')) {
                    throw new \RuntimeException('a file changed while it was sent');
                }
            }
            $write($directory);
            $write($end);
        };
        return ['length' => $offset + strlen($directory) + strlen($end), 'send' => $send];
    }

    /** @return array{0: int, 1: int} MS-DOS's time and date: two seconds at a time, from 1980 */
    private static function dosTime(int $time, string $timeZone): array
    {
        $at = (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone($timeZone));
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', explode(' ', $at->format('Y n j G i s')));
        if ($y < 1980) {
            [$y, $mo, $d, $h, $mi, $s] = [1980, 1, 1, 0, 0, 0];
        }
        $y = min($y, 2107);
        return [($h << 11) | ($mi << 5) | intdiv($s, 2), (($y - 1980) << 9) | ($mo << 5) | $d];
    }

    // ------------------------------------------------------------ reading

    /**
     * The files of archive $zip, once all of it is found sound (site-export.md §5.2): each with its
     * name (null where the name cannot be read: neither marked UTF-8 nor ASCII, so its encoding is
     * not known; such a file is never to be used by its name), the name shown (safe to print),
     * whether it is a folder, and where its data is for extract(). A name that cannot be read whose
     * first part alone is not ASCII (Explorer's zip of a folder with a Japanese name, in Shift_JIS
     * without the mark) has that part as "folder" (its bytes in hex) and the rest as "tail", checked
     * as names are; else both are null. Every file is opened in memory, one at a time, and its CRC
     * checked; what is opened is let go. Throws ZipError.
     *
     * @param array{bytes?: int, entries?: int, entryBytes?: int, totalBytes?: int} $limits lower than LIMITS
     * @param bool|null $zlib whether deflated files can be opened (null: whether this PHP can)
     * @return list<array{name: string|null, folder: string|null, tail: string|null, shown: string, dir: bool, method: int, flags: int, crc: int, csize: int, usize: int, start: int}>
     */
    public static function read(string $zip, array $limits = [], ?bool $zlib = null): array
    {
        $limits = array_map('intval', $limits) + self::LIMITS;
        $zlib ??= self::zlib();
        $length = strlen($zip);
        if ($length > $limits['bytes']) {
            throw new ZipError('too-large');
        }
        $end = self::endOf($zip);
        if ($end >= 20 && substr($zip, $end - 20, 4) === self::ZIP64_LOCATOR) {
            throw new ZipError('zip64');
        }
        $disk = self::u16($zip, $end + 4);
        $directoryDisk = self::u16($zip, $end + 6);
        $onDisk = self::u16($zip, $end + 8);
        $count = self::u16($zip, $end + 10);
        $directorySize = self::u32($zip, $end + 12);
        $directoryAt = self::u32($zip, $end + 16);
        if ($count === 0xFFFF || $onDisk === 0xFFFF || $directorySize === 0xFFFFFFFF || $directoryAt === 0xFFFFFFFF) {
            throw new ZipError('zip64');
        }
        if ($disk !== 0 || $directoryDisk !== 0 || $onDisk !== $count) {
            throw new ZipError('multi-disk');
        }
        if ($count > $limits['entries']) {
            throw new ZipError('too-many');
        }
        // The central directory ends right where the end record starts: nothing before it is
        // pointed at from nowhere, nothing hides between.
        if ($directoryAt + $directorySize !== $end) {
            throw new ZipError('layout');
        }

        $entries = [];
        $pos = $directoryAt;
        $total = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($pos + 46 > $end || substr($zip, $pos, 4) !== self::CENTRAL) {
                throw new ZipError('layout');
            }
            $made = self::u16($zip, $pos + 4);
            $flags = self::u16($zip, $pos + 8);
            $method = self::u16($zip, $pos + 10);
            $crc = self::u32($zip, $pos + 16);
            $csize = self::u32($zip, $pos + 20);
            $usize = self::u32($zip, $pos + 24);
            $nameLength = self::u16($zip, $pos + 28);
            $extraLength = self::u16($zip, $pos + 30);
            $commentLength = self::u16($zip, $pos + 32);
            $startDisk = self::u16($zip, $pos + 34);
            $attributes = self::u32($zip, $pos + 38);
            $at = self::u32($zip, $pos + 42);
            $next = $pos + 46 + $nameLength + $extraLength + $commentLength;
            if ($next > $end) {
                throw new ZipError('layout');
            }
            $raw = substr($zip, $pos + 46, $nameLength);
            $shown = self::shown($raw);
            if (($flags & self::FLAGS_ENCRYPTED) !== 0) {
                throw new ZipError('encrypted', $shown);
            }
            if (($flags & ~self::FLAGS_KNOWN) !== 0) {
                throw new ZipError('flags', $shown);
            }
            if ($method !== 0 && $method !== 8) {
                throw new ZipError('method', $shown);
            }
            if ($csize === 0xFFFFFFFF || $usize === 0xFFFFFFFF || $at === 0xFFFFFFFF) {
                throw new ZipError('zip64', $shown);
            }
            if ($startDisk !== 0) {
                throw new ZipError('multi-disk', $shown);
            }
            $name = self::nameOf($raw, ($flags & self::FLAG_UTF8) !== 0, substr($zip, $pos + 46 + $nameLength, $extraLength), $shown);
            [$folder, $tail] = $name === null ? self::tailOf($raw) : [null, null];
            // A name read from a Unicode Path field is shown as it reads.
            $shown = $name === null ? $shown : self::display($name);
            self::refuseSpecial($made >> 8, $attributes, $shown);
            $dir = $name !== null ? str_ends_with($name, '/') : $tail === '' || ($tail !== null && str_ends_with($tail, '/'));
            if ($method === 0 && $csize !== $usize) {
                throw new ZipError('mismatch', $shown);
            }
            if ($dir && $usize !== 0) {
                throw new ZipError('mismatch', $shown);
            }
            if ($usize > $limits['entryBytes']) {
                throw new ZipError('entry-too-large', $shown);
            }
            $total += $usize;
            if ($total > $limits['totalBytes']) {
                throw new ZipError('total-too-large', $shown);
            }
            if ($method === 8 && !$zlib && !($csize === 0 && $usize === 0)) {
                throw new ZipError('no-zlib', $shown);
            }
            $entries[] = ['name' => $name, 'folder' => $folder, 'tail' => $tail, 'shown' => $shown, 'dir' => $dir, 'method' => $method, 'flags' => $flags, 'crc' => $crc, 'csize' => $csize, 'usize' => $usize, 'at' => $at, 'raw' => $raw];
            $pos = $next;
        }
        if ($pos !== $end) {
            throw new ZipError('layout');
        }
        self::refuseClashes($entries);

        // Each local header against its central record, and the bytes each file's data takes.
        $ranges = [];
        foreach ($entries as $k => $e) {
            [$start, $stop] = self::localOf($zip, $e, $directoryAt);
            $entries[$k]['start'] = $start;
            $ranges[] = [$e['at'], $stop, $e['shown']];
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        for ($k = 1; $k < count($ranges); $k++) {
            if ($ranges[$k][0] < $ranges[$k - 1][1]) {
                throw new ZipError('overlap', $ranges[$k][2]);
            }
        }
        // And nothing pointed at from nowhere: the files take every byte from the first to the central
        // directory (no stub before them, no bytes between them; review 2026-12-10).
        $covered = 0;
        foreach ($ranges as [$from, $to]) {
            if ($from !== $covered) {
                throw new ZipError('layout');
            }
            $covered = $to;
        }
        if ($covered !== $directoryAt) {
            throw new ZipError('layout');
        }
        // Every file opened and its CRC checked, one at a time, and let go; folders too, which must
        // open to nothing.
        $out = [];
        foreach ($entries as $e) {
            self::open($zip, $e);
            unset($e['at'], $e['raw']);
            $out[] = $e;
        }
        return $out;
    }

    /**
     * The bytes of file $entry (one of read()'s) of the same $zip, opened in memory and checked again.
     *
     * @param array{shown: string, method: int, crc: int, csize: int, usize: int, start: int} $entry
     */
    public static function extract(string $zip, array $entry): string
    {
        return self::open($zip, $entry);
    }

    /** Where the end record starts: the last one whose comment runs exactly to the archive's end. */
    private static function endOf(string $zip): int
    {
        $length = strlen($zip);
        if ($length < 22) {
            throw new ZipError('not-zip');
        }
        $found = [];
        $lowest = max(0, $length - 22 - 0xFFFF);
        for ($p = strrpos($zip, self::END); $p !== false && $p >= $lowest; $p = $p > 0 ? strrpos($zip, self::END, $p - $length - 1) : false) {
            if ($p + 22 <= $length && $p + 22 + self::u16($zip, $p + 20) === $length) {
                $found[] = $p;
            }
        }
        if ($found === []) {
            throw new ZipError('not-zip');
        }
        // Two that both run to the end (one in the other's comment): tools would differ on which is the archive.
        if (count($found) > 1) {
            throw new ZipError('layout');
        }
        return $found[0];
    }

    /**
     * The name to use: UTF-8 when the archive says so (and it must be), ASCII as it is; null when it
     * is neither (an old tool's code page, such as Shift_JIS: not known, so never used), unless an
     * Info-ZIP Unicode Path field (0x7075) gives it in UTF-8 for these bytes. Its CRC is of the
     * bytes it was written for: it tells a field left from before the name was changed (and then not
     * used), never that the name is right, which whoever made the zip chose as freely as the bytes.
     * 7-Zip and WinRAR write one. A name that is used must pass nameProblem(). For a name that is
     * UTF-8 or ASCII, such a field must say the same name, so that no tool reads another; a zip64
     * field (0x0001) is refused. No field may be there twice: with two Unicode Path fields tools take
     * different ones (WGE and Python the last, 7-Zip and Windows' tar the first; second review
     * 2026-12-10), so that is a name refused; another field twice, a zip no tool makes.
     */
    private static function nameOf(string $raw, bool $utf8, string $extra, string $shown): ?string
    {
        $unicode = null;
        $seen = [];
        for ($p = 0; $p < strlen($extra);) {
            if ($p + 4 > strlen($extra)) {
                throw new ZipError('corrupt', $shown);
            }
            $id = self::u16($extra, $p);
            $size = self::u16($extra, $p + 2);
            if ($p + 4 + $size > strlen($extra)) {
                throw new ZipError('corrupt', $shown);
            }
            if (isset($seen[$id])) {
                throw new ZipError($id === 0x7075 ? 'name' : 'corrupt', $shown);
            }
            $seen[$id] = true;
            if ($id === 0x0001) {
                throw new ZipError('zip64', $shown);
            }
            if ($id === 0x7075) {
                if ($size < 5) {
                    throw new ZipError('name', $shown);
                }
                $unicode = ['version' => ord($extra[$p + 4]), 'crc' => self::u32($extra, $p + 5), 'name' => substr($extra, $p + 9, $size - 5)];
            }
            $p += 4 + $size;
        }
        if ($utf8 && !mb_check_encoding($raw, 'UTF-8')) {
            throw new ZipError('name', $shown);
        }
        $readable = $utf8 || preg_match('/[\x80-\xff]/', $raw) !== 1;
        if ($unicode !== null && $readable && $unicode['name'] !== $raw) {
            throw new ZipError('name', $shown);
        }
        if (!$readable) {
            // A stale field (another name's CRC) or one not UTF-8 is passed over, as the format says.
            if ($unicode === null || $unicode['version'] !== 1 || $unicode['crc'] !== crc32($raw) || !mb_check_encoding($unicode['name'], 'UTF-8')) {
                return null;
            }
            $raw = $unicode['name'];
            $shown = self::display($raw);
        }
        if (self::nameProblem($raw) !== null) {
            // Windows PowerShell 5.1's Compress-Archive writes its folders with "\" (seen 2026-12-09):
            // refused all the same, but said apart, so the screen can say how to make it again.
            throw new ZipError(str_contains($raw, '\\') && self::nameProblem(str_replace('\\', '/', $raw)) === null ? 'backslash' : 'name', $shown);
        }
        return $raw;
    }

    /**
     * A name that cannot be read (nameOf gave null): [its first part's bytes in hex, the rest] when the
     * rest is ASCII and a name read() accepts ("" for the folder itself), else [null, null]. Shift_JIS
     * never has a "/" (0x2F) in a character, so the first "/" ends the first part.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function tailOf(string $raw): array
    {
        $slash = strpos($raw, '/');
        if ($slash === false || $slash === 0 || preg_match('/[\x00-\x1f\x7f]/', substr($raw, 0, $slash)) === 1) {
            return [null, null];
        }
        $tail = substr($raw, $slash + 1);
        if ($tail !== '' && (preg_match('/[^\x20-\x7e]/', $tail) === 1 || self::nameProblem($tail) !== null)) {
            return [null, null];
        }
        return [bin2hex(substr($raw, 0, $slash)), $tail];
    }

    /**
     * What is wrong with a name (as a path in the archive), or null. A folder's name ends in "/". No
     * root, no drive, no "\", no ":", no control character, no "." nor ".." nor empty part, no part
     * ending in "." or a space (Windows drops those, so two names would be one), not too long or deep.
     */
    public static function nameProblem(string $name): ?string
    {
        if ($name === '' || strlen($name) > self::MAX_NAME || preg_match('/[\x00-\x1f\x7f\\\\:]/', $name) === 1 || $name[0] === '/') {
            return 'name';
        }
        $path = str_ends_with($name, '/') ? substr($name, 0, -1) : $name;
        $parts = explode('/', $path);
        if ($path === '' || count($parts) > self::MAX_DEPTH) {
            return 'name';
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('/[. ]$/D', $part) === 1) {
                return 'name';
            }
        }
        return null;
    }

    /**
     * Links and other files that are not plain: by Unix's mode in the upper half of the attributes
     * (Unix and macOS), or Windows' reparse point (a link there).
     */
    private static function refuseSpecial(int $host, int $attributes, string $shown): void
    {
        if (in_array($host, [3, 19], true)) {
            $type = ($attributes >> 16) & 0xF000;
            if (!in_array($type, [0, 0x8000, 0x4000], true)) {
                throw new ZipError('symlink', $shown);
            }
        }
        if (in_array($host, [0, 10, 11, 14], true) && ($attributes & 0x400) !== 0) {
            throw new ZipError('symlink', $shown);
        }
    }

    /**
     * The same name twice (letters' case aside, as Windows and macOS read them), or a file where
     * another entry has a folder of that name (a and a/b).
     */
    private static function refuseClashes(array $entries): void
    {
        $files = [];
        $folders = [];
        foreach ($entries as $e) {
            // A name not read is compared by its first part's bytes and its rest (never with a name read).
            $name = $e['name'] ?? ($e['tail'] === null ? null : "\0" . $e['folder'] . '/' . $e['tail']);
            if ($name === null) {
                continue;
            }
            $key = strtolower(rtrim($name, '/'));
            if (isset($files[$key]) || ($e['dir'] && isset($folders[$key]) && $folders[$key] === 'entry')) {
                throw new ZipError('duplicate', $e['shown']);
            }
            if ($e['dir']) {
                $folders[$key] = 'entry';
            } else {
                $files[$key] = $e['shown'];
            }
            $parts = explode('/', $key);
            for ($n = 1; $n < count($parts); $n++) {
                $folders[implode('/', array_slice($parts, 0, $n))] ??= 'implied';
            }
        }
        foreach ($files as $key => $shown) {
            if (isset($folders[$key])) {
                throw new ZipError('duplicate', $shown);
            }
        }
    }

    /**
     * The local header of $e against its central record: [where the data starts, where the file's
     * bytes end] (after the data descriptor, when it has one), both before the central directory.
     *
     * @return array{0: int, 1: int}
     */
    private static function localOf(string $zip, array $e, int $directoryAt): array
    {
        $at = $e['at'];
        if ($at + 30 > $directoryAt || substr($zip, $at, 4) !== self::LOCAL) {
            throw new ZipError('mismatch', $e['shown']);
        }
        $flags = self::u16($zip, $at + 6);
        $method = self::u16($zip, $at + 8);
        $crc = self::u32($zip, $at + 14);
        $csize = self::u32($zip, $at + 18);
        $usize = self::u32($zip, $at + 22);
        $nameLength = self::u16($zip, $at + 26);
        $extraLength = self::u16($zip, $at + 28);
        if ($flags !== $e['flags'] || $method !== $e['method'] || substr($zip, $at + 30, $nameLength) !== $e['raw']) {
            throw new ZipError('mismatch', $e['shown']);
        }
        $start = $at + 30 + $nameLength + $extraLength;
        if ($start > $directoryAt) {
            throw new ZipError('mismatch', $e['shown']);
        }
        // The local extra field is checked as the central one is (well formed, no zip64), and must
        // give the same name: a Unicode Path field in one header only, or saying another name in each,
        // would have a tool that reads the local headers open the file as another.
        if (self::nameOf($e['raw'], ($flags & self::FLAG_UTF8) !== 0, substr($zip, $at + 30 + $nameLength, $extraLength), $e['shown']) !== $e['name']) {
            throw new ZipError('mismatch', $e['shown']);
        }
        $descriptor = ($flags & self::FLAG_DESCRIPTOR) !== 0;
        foreach ([[$crc, $e['crc']], [$csize, $e['csize']], [$usize, $e['usize']]] as [$here, $there]) {
            // With a data descriptor the local header may leave them 0 (they were not known yet).
            if ($here !== $there && !($descriptor && $here === 0)) {
                throw new ZipError('mismatch', $e['shown']);
            }
        }
        $stop = $start + $e['csize'];
        if ($descriptor) {
            if ($stop + 4 <= $directoryAt && substr($zip, $stop, 4) === self::DESCRIPTOR) {
                $stop += 4;
            }
            if ($stop + 12 > $directoryAt || self::u32($zip, $stop) !== $e['crc'] || self::u32($zip, $stop + 4) !== $e['csize'] || self::u32($zip, $stop + 8) !== $e['usize']) {
                throw new ZipError('mismatch', $e['shown']);
            }
            $stop += 12;
        }
        if ($stop > $directoryAt) {
            throw new ZipError('mismatch', $e['shown']);
        }
        return [$start, $stop];
    }

    /** A file's bytes, opened: never more than it says, all of its data used, its CRC right. */
    private static function open(string $zip, array $e): string
    {
        $data = substr($zip, $e['start'], $e['csize']);
        if ($e['method'] === 0) {
            $bytes = $data;
        } elseif ($e['csize'] === 0 && $e['usize'] === 0) {
            // An empty file some tools mark deflated with no data at all.
            $bytes = '';
        } else {
            $bytes = self::inflate($data, $e['usize'], $e['shown']);
        }
        if (strlen($bytes) !== $e['usize']) {
            throw new ZipError('corrupt', $e['shown']);
        }
        if (crc32($bytes) !== $e['crc']) {
            throw new ZipError('crc', $e['shown']);
        }
        return $bytes;
    }

    // gzinflate()'s second argument is no limit (it gave 100,000 bytes when told 99,999, in PHP 8.3
    // and 8.5), so the data goes in a little at a time and stops once more comes out than was said.
    private static function inflate(string $data, int $size, string $shown): string
    {
        if (!self::zlib()) {
            throw new ZipError('no-zlib', $shown);
        }
        $context = inflate_init(ZLIB_ENCODING_RAW);
        if ($context === false) {
            throw new ZipError('corrupt', $shown);
        }
        $out = '';
        $length = strlen($data);
        for ($p = 0; $p < $length && inflate_get_status($context) !== ZLIB_STREAM_END; $p += self::CHUNK) {
            $part = @inflate_add($context, substr($data, $p, self::CHUNK), ZLIB_SYNC_FLUSH);
            if ($part === false) {
                throw new ZipError('corrupt', $shown);
            }
            $out .= $part;
            if (strlen($out) > $size) {
                throw new ZipError('corrupt', $shown);
            }
        }
        // The stream ended, and exactly where the file's data does (nothing hidden after it).
        if (inflate_get_status($context) !== ZLIB_STREAM_END || inflate_get_read_len($context) !== $length) {
            throw new ZipError('corrupt', $shown);
        }
        return $out;
    }

    /** A name as it may be printed (shown()): for whoever shows a name that came in a zip. */
    public static function display(string $name): string
    {
        return self::shown($name);
    }

    /**
     * A name as it may be printed: UTF-8 as it is but for control characters, line and paragraph
     * separators, and the characters that turn the direction of text or hide (as \u{…}); other bytes
     * outside printable ASCII as \xNN. At most 200 characters.
     */
    private static function shown(string $raw): string
    {
        if (mb_check_encoding($raw, 'UTF-8')) {
            $cut = mb_substr($raw, 0, 200);
            $shown = (string) preg_replace_callback('/[\x00-\x1f\x7f\x{80}-\x{9f}\x{061c}\x{180e}\x{200b}-\x{200f}\x{2028}-\x{202e}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{feff}\x{fff9}-\x{fffb}]/u', static fn (array $m): string => sprintf('\\u{%04X}', mb_ord($m[0])), $cut);
        } else {
            $cut = substr($raw, 0, 200);
            $shown = (string) preg_replace_callback('/[^\x20-\x7e]/', static fn (array $m): string => sprintf('\\x%02X', ord($m[0])), $cut);
        }
        return strlen($cut) < strlen($raw) ? $shown . '…' : $shown;
    }

    private static function u16(string $s, int $p): int
    {
        return unpack('v', $s, $p)[1];
    }

    private static function u32(string $s, int $p): int
    {
        return unpack('V', $s, $p)[1];
    }
}
