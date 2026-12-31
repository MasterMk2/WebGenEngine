<?php
// Makes a release's update (docs/design/updates.md §2): the package, a zip of the program folder a
// kit's WebGenEngine folder has (tools/build-rental.php's, without settings.php and data/), with its
// own list (checksums.json) and the public folder's index.php and .htaccess as made; and the signed
// manifest that names the package by its SHA-256 and the list by its own. Both are a release's
// assets on GitHub (wge-update.json, wge-update-<version>.zip). The release key is a file outside
// the repository, given here; it is never kept nor printed.
//
//   php tools/build-update.php <out folder> --version=<x.y.z> --key=<secret key file> [--key=…]
//       [--min-php=8.3.0] [--security] [--update-keys=<file>] [--update-source=<url>] [--index-history=<folder>]
//       [--older-keys=<file>]
//   php tools/build-update.php --make-key=<secret key file> --name=<key name>
//
// --make-key writes a new ML-DSA-87 key's secret key to the file (which must not be there yet), and
// prints the line for its public key: "<name> <base64>", to put in Updates::KEYS (or a keys file for
// --update-keys). Several --key sign with each (while one key replaces another, updates.md §10): one of
// the new version's own at least, and for as long as there are sites of 0.10.0 or before, the Ed25519
// key those know (OLDER_KEYS below; its secret key file as those versions' --make-key wrote it), or
// they cannot take the release. Signing with it needs PHP's sodium extension. --update-keys and
// --update-source go to build-rental (a test kit's keys and address), as --version does; --older-keys
// is a test's in place of OLDER_KEYS ("<name> <Ed25519 public key in base64>" a line). The package's list names every
// index.php WebGenEngine's kits have had ("indexes": the SHA-256 of each file in tools/index-templates/
// or --index-history, each an index.php kept whole with its $home line made "$home = '';"): a version
// goes back to the kit as made only through one of those (updates.md §7). The kit's own index.php must
// be one of them: else nothing is made (add it there whole, as a new file named after the ones before).

declare(strict_types=1);

require __DIR__ . '/../packages/server/Htaccess.php';
require __DIR__ . '/../packages/server/Integrity.php';
require __DIR__ . '/../packages/server/Zip.php';
require __DIR__ . '/../packages/server/Updates.php';
require __DIR__ . '/mldsa-key.php';

use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\Updates;
use WebGenEngine\Server\Zip;
use WebGenEngine\Tools\MlDsaKey;

/** A secret key file's line: an ML-DSA-87 key's seed (v2), or an Ed25519 key's secret key (v1, before 0.11). */
const SECRET_LINE = '#^wge-update-secret-key v2 ([a-z0-9][a-z0-9-]{0,31}) ml-dsa-87 ([A-Za-z0-9+/]{43}=)$#D';
const OLDER_SECRET_LINE = '#^wge-update-secret-key v1 ([a-z0-9][a-z0-9-]{0,31}) ([A-Za-z0-9+/]{86}==)$#D';
/**
 * The Ed25519 release keys the versions up to 0.10.0 know (their Updates::KEYS), which this version
 * does not trust: a release is signed with one of them too, for the sites those still run on
 * (updates.md §10 says until when).
 */
const OLDER_KEYS = ['release-2026' => 'CSxEufqPO7a7bYEojqAtsI3ZEW+5bJwgTo4LNb4dOHA=', 'backup-2026' => 'Dgoi10gnRwfXZQbFnTTQu0e4Z1VXH8SeKmacPz4cui8='];

$args = array_slice($argv, 1);
$out = null;
$version = null;
$secrets = [];
$minPhp = '8.3.0';
$security = false;
$pass = [];
$makeKey = null;
$name = null;
$history = __DIR__ . '/index-templates';
$olderKeys = OLDER_KEYS;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--version=')) {
        $version = substr($arg, 10);
    } elseif (str_starts_with($arg, '--key=')) {
        $secrets[] = readSecret(substr($arg, 6));
    } elseif (str_starts_with($arg, '--min-php=')) {
        $minPhp = substr($arg, 10);
    } elseif ($arg === '--security') {
        $security = true;
    } elseif (str_starts_with($arg, '--update-keys=') || str_starts_with($arg, '--update-source=')) {
        $pass[] = $arg;
    } elseif (str_starts_with($arg, '--make-key=')) {
        $makeKey = substr($arg, 11);
    } elseif (str_starts_with($arg, '--name=')) {
        $name = substr($arg, 7);
    } elseif (str_starts_with($arg, '--index-history=')) {
        $history = substr($arg, 16);
    } elseif (str_starts_with($arg, '--older-keys=')) {
        $olderKeys = readOlderKeys(substr($arg, 13));
    } elseif ($out === null && !str_starts_with($arg, '--')) {
        $out = $arg;
    } else {
        fail("unknown argument: {$arg}");
    }
}

if ($makeKey !== null) {
    if ($name === null || preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/D', $name) !== 1 || $out !== null || $version !== null || $secrets !== []) {
        fail('usage: php tools/build-update.php --make-key=<secret key file> --name=<key name: a-z, 0-9 and "-">');
    }
    if (file_exists($makeKey)) {
        fail("{$makeKey} is there already; nothing was written");
    }
    $key = MlDsaKey::of(87);
    $line = 'wge-update-secret-key v2 ' . $name . ' ml-dsa-87 ' . base64_encode($key->seed()) . "\n";
    // Made for its owner alone from the start, then written.
    $umask = umask(0o077);
    $made = @file_put_contents($makeKey, $line, LOCK_EX);
    umask($umask);
    if ($made !== strlen($line)) {
        fail("cannot write {$makeKey}");
    }
    @chmod($makeKey, 0o600);
    fwrite(STDOUT, $name . ' ' . base64_encode($key->publicKey()) . "\n");
    exit(0);
}

if ($out === null || $version === null || $secrets === []) {
    fail('usage: php tools/build-update.php <out folder> --version=<x.y.z> --key=<secret key file> [--min-php=8.3.0] [--security] [--update-keys=<file>] [--update-source=<url>]');
}
if (!Updates::validVersion($version)) {
    fail('--version= is a version such as 1.2.3');
}
// Which each key signs for: this version's own check, or the versions before it.
$own = array_values(array_filter($secrets, static fn (array $s): bool => !$s['older']));
$older = array_values(array_filter($secrets, static fn (array $s): bool => $s['older']));
if ($own === []) {
    fail('an Ed25519 key signs for the versions up to 0.10.0 alone: give an ML-DSA-87 one too (--key=, made by --make-key), which the new version checks');
}
foreach ($older as $s) {
    if (($olderKeys[$s['name']] ?? null) !== base64_encode($s['public'])) {
        fail("the Ed25519 key {$s['name']} is not one the versions up to 0.10.0 know (OLDER_KEYS)");
    }
}
if (preg_match('/^[0-9]{1,2}\.[0-9]{1,2}(?:\.[0-9]{1,3})?$/D', $minPhp) !== 1) {
    fail('--min-php= is a PHP version such as 8.3.0');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    fail("{$out} is there already and not empty; nothing was written");
}

$tmp = sys_get_temp_dir() . '/wge-build-update-' . bin2hex(random_bytes(6));
// Taken away however this ends (fail() exits, which skips a finally).
register_shutdown_function(static fn () => Updates::removeTree($tmp));
{
    // The kit as build-rental makes it, with this version (and a test kit's keys and address).
    $kit = $tmp . '/kit';
    $process = proc_open([PHP_BINARY, __DIR__ . '/build-rental.php', $kit, '--version=' . $version, ...$pass], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $said = is_resource($process) ? stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]) : '';
    if (!is_resource($process) || proc_close($process) !== 0) {
        fail("build-rental failed:\n" . $said);
    }
    $homes = glob($kit . '/wge-*', GLOB_ONLYDIR) ?: [];
    if (count($homes) !== 1) {
        fail('build-rental made no one WebGenEngine folder');
    }
    [$program, $public] = [$homes[0], $kit . '/public'];
    // The program folder: what is the operator's (settings.php) and the data's stays on each server.
    Updates::removeTree($program . '/data');
    Updates::removeTree($program . '/settings.php');
    Updates::removeTree($program . '/' . Integrity::LIST_FILE);
    // The release's keys must be the new version's too: the version checks its own list with them (§7).
    $code = (string) file_get_contents($program . '/packages/server/Updates.php');
    $trusted = keysIn($code);
    foreach ($own as $s) {
        if (($trusted[$s['name']] ?? null) !== base64_encode($s['public'])) {
            fail("the key {$s['name']} is not among the new version's own keys (Updates::KEYS, or --update-keys=): it could not check its own list");
        }
    }
    // The index.php the kits have had, for going back to the kit as made (updates.md §7): this kit's must be one.
    $known = array_values(Integrity::templatesIn($history));
    $made = hash('sha256', Integrity::homeLine((string) file_get_contents($public . '/index.php')));
    if (!in_array($made, $known, true)) {
        fail("this kit's index.php ({$made}) is not among the templates in {$history} (tools/index-templates/): add it there whole as a new file, never taking one away");
    }
    $known = array_values(array_unique($known));
    sort($known, SORT_STRING);
    $list = Integrity::listJson(Integrity::listFor($program, $public) + ['indexes' => $known]);
    file_put_contents($program . '/' . Integrity::LIST_FILE, $list);

    $files = [];
    foreach (filesIn($program) as $rel) {
        $files[] = ['program/' . $rel, (string) file_get_contents($program . '/' . $rel)];
    }
    $files[] = ['public/index.php', (string) file_get_contents($public . '/index.php')];
    $files[] = ['public/.htaccess', (string) file_get_contents($public . '/.htaccess')];
    $zip = Zip::build($files, time());
    // The package must be one the updater reads whole (its limits, names and depth).
    Zip::read($zip);

    $manifest = json_encode([
        'wge' => 'update',
        'v' => 1,
        'version' => $version,
        'package' => Updates::packageName($version),
        'sha256' => hash('sha256', $zip),
        'bytes' => strlen($zip),
        'checksums' => hash('sha256', $list),
        'minPhp' => $minPhp,
        'made' => gmdate('Y-m-d\TH:i:s\Z'),
        'security' => $security,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signatures = [];
    foreach ($secrets as $s) {
        $signatures[] = ['key' => $s['name'], 'sig' => base64_encode($s['sign'](Updates::CONTEXT . $manifest))];
    }
    $signed = json_encode(['wge' => 'update-signed', 'v' => 1, 'manifest' => $manifest, 'signatures' => $signatures], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    // As the updater opens it.
    if (Updates::open($signed, $trusted)[0] === null) {
        fail('the signed manifest does not open with the new version\'s own keys');
    }
    // As the versions up to 0.10.0 check theirs (their own Updates.php: test-update-older.php).
    foreach ($older as $s) {
        $sig = array_column($signatures, 'sig', 'key')[$s['name']];
        if (!sodium_crypto_sign_verify_detached((string) base64_decode($sig, true), Updates::CONTEXT . $manifest, $s['public'])) {
            fail("the signature by {$s['name']} is not good");
        }
    }

    if (!is_dir($out) && !mkdir($out, 0775, true)) {
        fail("cannot make {$out}");
    }
    foreach ([Updates::MANIFEST => $signed, Updates::packageName($version) => $zip] as $file => $bytes) {
        if (file_put_contents($out . '/' . $file, $bytes) !== strlen($bytes)) {
            fail("cannot write {$out}/{$file}");
        }
    }
    fwrite(STDOUT, sprintf("wge: wrote %s (%d files, %d bytes, sha256 %s) and %s, signed with %s\n", Updates::packageName($version), count($files), strlen($zip), hash('sha256', $zip), Updates::MANIFEST, implode(', ', array_column($secrets, 'name'))));
    if ($older === []) {
        fwrite(STDOUT, "wge: no Ed25519 key signed it: the sites of 0.10.0 or before cannot take this release (updates.md §10)\n");
    }
}
exit(0);

/**
 * A secret key file's key, itself never printed: its name, its public key, how it signs, and whether
 * it is one for the versions up to 0.10.0 (Ed25519).
 *
 * @return array{name: string, public: string, sign: \Closure(string): string, older: bool}
 */
function readSecret(string $file): array
{
    $text = @file_get_contents($file);
    $text = is_string($text) ? trim($text) : '';
    if (preg_match(SECRET_LINE, $text, $m) === 1 && strlen((string) base64_decode($m[2], true)) === 32) {
        $key = MlDsaKey::of(87, (string) base64_decode($m[2], true));
        return ['name' => $m[1], 'public' => $key->publicKey(), 'sign' => static fn (string $message): string => $key->sign($message), 'older' => false];
    }
    if (preg_match(OLDER_SECRET_LINE, $text, $m) === 1) {
        if (!function_exists('sodium_crypto_sign_detached')) {
            fail('PHP\'s sodium extension is needed to sign with an Ed25519 key');
        }
        $secret = (string) base64_decode($m[2], true);
        if (strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return ['name' => $m[1], 'public' => sodium_crypto_sign_publickey_from_secretkey($secret), 'sign' => static fn (string $message): string => sodium_crypto_sign_detached($message, $secret), 'older' => true];
        }
    }
    fail("{$file} is not a secret key file made by --make-key");
}

/** A keys file of Ed25519 keys, for the tests: one key a line. @return array<string, string> */
function readOlderKeys(string $file): array
{
    $keys = [];
    foreach (preg_split('/\R/', trim((string) @file_get_contents($file))) ?: [] as $line) {
        if (preg_match('#^([a-z0-9][a-z0-9-]{0,31}) ([A-Za-z0-9+/]{43}=)$#D', trim($line), $m) !== 1) {
            fail("{$file}: each line is a key's name and its Ed25519 public key in base64 (\"<name> <44 characters>\")");
        }
        $keys[$m[1]] = $m[2];
    }
    return $keys;
}

/** The keys Updates.php's KEYS has, as written there. @return array<string, string> */
function keysIn(string $code): array
{
    if (preg_match('/^    public const KEYS = (\[[^\n]*\]);$/m', $code, $m) !== 1) {
        fail('Updates.php has no KEYS line');
    }
    preg_match_all("/'([a-z0-9][a-z0-9-]{0,31})' => '([A-Za-z0-9+\\/]{3456})'/", $m[1], $pairs, PREG_SET_ORDER);
    $keys = [];
    foreach ($pairs as [, $k, $v]) {
        $keys[$k] = $v;
    }
    return $keys;
}

/** Every file of a folder by its path from it, sorted. @return list<string> */
function filesIn(string $root): array
{
    $out = [];
    $stack = [''];
    while ($stack !== []) {
        $folder = array_pop($stack);
        foreach (scandir($root . ($folder === '' ? '' : '/' . $folder)) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $rel = $folder === '' ? $name : $folder . '/' . $name;
            if (is_dir($root . '/' . $rel)) {
                $stack[] = $rel;
            } else {
                $out[] = $rel;
            }
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

function fail(string $why): never
{
    fwrite(STDERR, 'wge: ' . $why . "\n");
    exit(1);
}
