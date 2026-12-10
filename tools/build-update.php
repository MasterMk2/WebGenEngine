<?php
// Makes a release's update (docs/design/updates.md §2): the package, a zip of the program folder a
// kit's WebGenEngine folder has (tools/build-rental.php's, without settings.php and data/), with its
// own list (checksums.json) and the public folder's index.php and .htaccess as made; and the signed
// manifest that names the package by its SHA-256 and the list by its own. Both are a release's
// assets on GitHub (wge-update.json, wge-update-<version>.zip). The release key is a file outside
// the repository, given here; it is never kept nor printed.
//
//   php tools/build-update.php <out folder> --version=<x.y.z> --key=<secret key file> [--key=…]
//       [--min-php=8.3.0] [--security] [--update-keys=<file>] [--update-source=<url>] [--index-history=<file>]
//   php tools/build-update.php --make-key=<secret key file> --name=<key name>
//
// --make-key writes a new key pair's secret key to the file (which must not be there yet), and prints
// the line for its public key: "<name> <base64>", to put in Updates::KEYS (or a keys file for
// --update-keys). Signing and making a key need PHP's sodium extension. Several --key sign with each
// (while one key replaces another, updates.md §10). --update-keys and --update-source go to
// build-rental (a test kit's keys and address), as --version does. The package's list names every
// index.php WebGenEngine's kits have had ("indexes", from tools/index-templates.txt or
// --index-history): a version goes back to the kit as made only through one of those (updates.md
// §7). The kit's own index.php must be one of them: else nothing is made (add its line there).

declare(strict_types=1);

require __DIR__ . '/../packages/server/Htaccess.php';
require __DIR__ . '/../packages/server/Integrity.php';
require __DIR__ . '/../packages/server/Zip.php';
require __DIR__ . '/../packages/server/Updates.php';

use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\Updates;
use WebGenEngine\Server\Zip;

const SECRET_LINE = '#^wge-update-secret-key v1 ([a-z0-9][a-z0-9-]{0,31}) ([A-Za-z0-9+/]{86}==)$#D';

if (!function_exists('sodium_crypto_sign_detached')) {
    fail('PHP\'s sodium extension is needed to sign (and to make a key)');
}
$args = array_slice($argv, 1);
$out = null;
$version = null;
$secrets = [];
$minPhp = '8.3.0';
$security = false;
$pass = [];
$makeKey = null;
$name = null;
$history = __DIR__ . '/index-templates.txt';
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
    $pair = sodium_crypto_sign_keypair();
    $line = 'wge-update-secret-key v1 ' . $name . ' ' . base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n";
    // Made for its owner alone from the start, then written.
    $umask = umask(0o077);
    $made = @file_put_contents($makeKey, $line, LOCK_EX);
    umask($umask);
    if ($made !== strlen($line)) {
        fail("cannot write {$makeKey}");
    }
    @chmod($makeKey, 0o600);
    fwrite(STDOUT, $name . ' ' . base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
    exit(0);
}

if ($out === null || $version === null || $secrets === []) {
    fail('usage: php tools/build-update.php <out folder> --version=<x.y.z> --key=<secret key file> [--min-php=8.3.0] [--security] [--update-keys=<file>] [--update-source=<url>]');
}
if (!Updates::validVersion($version)) {
    fail('--version= is a version such as 1.2.3');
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
    foreach ($secrets as [$keyName, $secret]) {
        if (($trusted[$keyName] ?? null) !== base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret))) {
            fail("the key {$keyName} is not among the new version's own keys (Updates::KEYS, or --update-keys=): it could not check its own list");
        }
    }
    // The index.php the kits have had, for going back to the kit as made (updates.md §7): this kit's must be one.
    $known = [];
    foreach (preg_split('/\R/', (string) @file_get_contents($history)) ?: [] as $line) {
        if (preg_match('/^([0-9a-f]{64})(?:\s|$)/', trim($line), $hm) === 1) {
            $known[] = $hm[1];
        }
    }
    $own = hash('sha256', Integrity::homeLine((string) file_get_contents($public . '/index.php')));
    if (!in_array($own, $known, true)) {
        fail("this kit's index.php ({$own}) is not in {$history} (tools/index-templates.txt): add a line for it, never taking one away");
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
    foreach ($secrets as [$keyName, $secret]) {
        $signatures[] = ['key' => $keyName, 'sig' => base64_encode(sodium_crypto_sign_detached(Updates::CONTEXT . $manifest, $secret))];
    }
    $signed = json_encode(['wge' => 'update-signed', 'v' => 1, 'manifest' => $manifest, 'signatures' => $signatures], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    // As the updater opens it.
    if (Updates::open($signed, $trusted)[0] === null) {
        fail('the signed manifest does not open with the new version\'s own keys');
    }

    if (!is_dir($out) && !mkdir($out, 0775, true)) {
        fail("cannot make {$out}");
    }
    foreach ([Updates::MANIFEST => $signed, Updates::packageName($version) => $zip] as $file => $bytes) {
        if (file_put_contents($out . '/' . $file, $bytes) !== strlen($bytes)) {
            fail("cannot write {$out}/{$file}");
        }
    }
    fwrite(STDOUT, sprintf("wge: wrote %s (%d files, %d bytes, sha256 %s) and %s, signed with %s\n", Updates::packageName($version), count($files), strlen($zip), hash('sha256', $zip), Updates::MANIFEST, implode(', ', array_column($secrets, 0))));
}
exit(0);

/** @return array{0: string, 1: string} a secret key file's name and key (never printed) */
function readSecret(string $file): array
{
    $text = @file_get_contents($file);
    if (!is_string($text) || preg_match(SECRET_LINE, trim($text), $m) !== 1 || strlen((string) base64_decode($m[2], true)) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail("{$file} is not a secret key file made by --make-key");
    }
    return [$m[1], (string) base64_decode($m[2], true)];
}

/** The keys Updates.php's KEYS has, as written there. @return array<string, string> */
function keysIn(string $code): array
{
    if (preg_match('/^    public const KEYS = (\[[^\n]*\]);$/m', $code, $m) !== 1) {
        fail('Updates.php has no KEYS line');
    }
    preg_match_all("/'([a-z0-9][a-z0-9-]{0,31})' => '([A-Za-z0-9+\\/]{43}=)'/", $m[1], $pairs, PREG_SET_ORDER);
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
