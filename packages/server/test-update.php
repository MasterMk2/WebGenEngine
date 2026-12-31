<?php
// Tests for WebGenEngine's own updates (Updates.php; its keys and signatures, ML-DSA-87's, the check
// itself being test-ml-dsa.php's; tools/build-update.php; the switch through index.php and its guard; the
// trial, the keep and the rollbacks; the version folders in Integrity; the rows of Standalone::ROUTES;
// docs/design/updates.md). The releases are served by PHP's built-in server on this computer.
// Usage: php packages/server/test-update.php
// (… --mutant <Updates.php> <fixture.json>: the main checks only, on a copy of Updates.php with one
// check taken out; the test runs it itself and expects it to fail.)

declare(strict_types=1);

$mutant = ($argv[1] ?? '') === '--mutant' ? [(string) ($argv[2] ?? ''), (string) ($argv[3] ?? '')] : null;

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Media.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Integrity.php';
require __DIR__ . '/Security.php';
// Security counts the second step as the gate does (Passkeys::needsMoreThanPassword).
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/Zip.php';
// A database's error read as the layer reads it (Updates::serverWouldNot, the history's words).
require __DIR__ . '/MysqlDb.php';
require $mutant[0] ?? __DIR__ . '/Updates.php';
require dirname(__DIR__, 2) . '/tools/mldsa-key.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\Integrity;
use WebGenEngine\Server\MlDsa;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Security;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Updates;
use WebGenEngine\Server\Zip;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;
use WebGenEngine\Tools\MlDsaKey;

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

function put(string $file, string $text): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    file_put_contents($file, $text);
}

function copyAll(string $from, string $to): void
{
    foreach (scandir($from) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        is_dir("{$from}/{$name}") ? copyAll("{$from}/{$name}", "{$to}/{$name}") : put("{$to}/{$name}", (string) file_get_contents("{$from}/{$name}"));
    }
}

/** Every file under $dir with its SHA-256, by path. */
function hashesOf(string $dir): array
{
    $out = [];
    foreach (is_dir($dir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
        $out[substr((string) $file, strlen($dir) + 1)] = hash_file('sha256', (string) $file);
    }
    ksort($out);
    return $out;
}

/** A command: [exit code, standard output, standard error]. */
function runPhp(array $args, ?string $input = null): array
{
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH')]);
    if ($input !== null) {
        fwrite($pipes[0], $input);
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
}

/** PHP's built-in server on $port with $router, until the closure it gives is called. */
function serve(int $port, string $router): \Closure
{
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', "127.0.0.1:{$port}", $router], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname($router), ['PATH' => (string) getenv('PATH')]);
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100_000);
    }
    $stopped = false;
    return static function () use ($proc, &$stopped): void {
        if (!$stopped) {
            $stopped = true;
            proc_terminate($proc);
            proc_close($proc);
        }
    };
}

/** [status, body] of a GET to PHP's built-in server. */
function fetchFrom(string $url): array
{
    $out = @file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0]]));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $out];
}

// ------------------------------------------------- the fixture: keys, a kit, releases, the server

/**
 * What the main checks (and the mutants) need: the keys, a kit as build-rental makes it (copied for
 * each case), the releases built by build-update and some made by hand, and the server.
 */
function fixture(string $tmp, string $tools): array
{
    $fx = ['tmp' => $tmp, 'port' => 8791, 'assets' => "{$tmp}/server/assets"];
    $fx['source'] = "http://127.0.0.1:{$fx['port']}/releases";
    $keysLines = '';
    foreach (['test-a', 'test-b', 'test-x'] as $name) {
        $key = MlDsaKey::of(87);
        $fx['secret'][$name] = base64_encode($key->seed());
        $fx['public'][$name] = base64_encode($key->publicKey());
        // A test's key, made here and thrown away with the folder (never one of a release).
        put("{$tmp}/keys/{$name}.secret", 'wge-update-secret-key v2 ' . $name . ' ml-dsa-87 ' . $fx['secret'][$name] . "\n");
        if ($name !== 'test-x') {
            $keysLines .= $name . ' ' . $fx['public'][$name] . "\n";
        }
    }
    // The Ed25519 key of the versions up to 0.10.0, which a release is signed with too (updates.md §10).
    $pair = sodium_crypto_sign_keypair();
    $fx['secret']['old'] = base64_encode(sodium_crypto_sign_secretkey($pair));
    $fx['public']['old'] = base64_encode(sodium_crypto_sign_publickey($pair));
    put("{$tmp}/keys/old.secret", 'wge-update-secret-key v1 old ' . $fx['secret']['old'] . "\n");
    put("{$tmp}/keys/older.txt", 'old ' . $fx['public']['old'] . "\n");
    $fx['keys'] = ['test-a' => $fx['public']['test-a'], 'test-b' => $fx['public']['test-b']];
    put("{$tmp}/keys/trusted.txt", $keysLines);
    // The kit (0.1.0) trusting test-a and test-b, the releases at the server.
    $kit = "{$tmp}/pristine";
    [$code, $out, $err] = runPhp(["{$tools}/build-rental.php", $kit, '--version=0.1.0', "--update-keys={$tmp}/keys/trusted.txt", "--update-source={$fx['source']}"]);
    if ($code !== 0) {
        throw new RuntimeException("build-rental: {$out}{$err}");
    }
    $fx['kit'] = $kit;
    // The releases, as build-update makes them (0.2.0 signed by the second key: a key replacing another;
    // 0.1.1 by the Ed25519 key of the versions up to 0.10.0 before its own).
    foreach (['0.1.1' => ['old', 'test-a'], '0.2.0' => ['test-b'], '0.0.9' => ['test-a'], '0.1.0' => ['test-a']] as $version => $keys) {
        $with = array_map(static fn (string $k): string => "--key={$tmp}/keys/{$k}.secret", $keys);
        [$code, $out, $err] = runPhp(["{$tools}/build-update.php", "{$tmp}/releases/{$version}", "--version={$version}", ...$with, "--update-keys={$tmp}/keys/trusted.txt", "--older-keys={$tmp}/keys/older.txt", "--update-source={$fx['source']}"]);
        if ($code !== 0) {
            throw new RuntimeException("build-update {$version}: {$out}{$err}");
        }
        $fx['releases'][$version] = "{$tmp}/releases/{$version}";
    }
    // The server: GitHub's two addresses, each a redirect to the file (as GitHub's are).
    put("{$tmp}/server/router.php", <<<'PHP'
<?php
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(__DIR__ . '/requests.log', $path . "\n", FILE_APPEND);
if ($path === '/releases/latest/download/wge-update.json') {
    header('Location: /assets/latest.json', true, 302);
    return true;
}
if (preg_match('#^/releases/download/v([0-9.]+)/(wge-update-[0-9.]+\.zip)$#D', $path, $m) === 1) {
    header('Location: /assets/' . $m[2], true, 302);
    return true;
}
if (preg_match('#^/assets/([A-Za-z0-9._-]+)$#D', $path, $m) === 1 && is_file(__DIR__ . '/assets/' . $m[1])) {
    header('Content-Type: application/octet-stream');
    $bytes = (string) file_get_contents(__DIR__ . '/assets/' . $m[1]);
    // A transfer cut short: the whole length said, half of it sent, then the connection ends.
    if (is_file(__DIR__ . '/truncate') && str_ends_with($m[1], '.zip')) {
        header('Content-Length: ' . strlen($bytes));
        echo substr($bytes, 0, intdiv(strlen($bytes), 2));
        flush();
        exit;
    }
    // A transfer that drips: a few bytes a second (for six seconds, so the one server is free again).
    if (is_file(__DIR__ . '/drip') && str_ends_with($m[1], '.zip')) {
        header('Content-Length: ' . strlen($bytes));
        for ($i = 0; $i < 6; $i++) {
            echo substr($bytes, $i * 64, 64);
            flush();
            sleep(1);
        }
        exit;
    }
    echo $bytes;
    return true;
}
http_response_code(404);
return true;
PHP);
    return $fx;
}

/** The release of $version on the server: its signed manifest as the latest, and its package. */
function publish(array $fx, string $signed, ?string $zipName = null, ?string $zip = null): void
{
    put("{$fx['assets']}/latest.json", $signed);
    if ($zipName !== null) {
        put("{$fx['assets']}/{$zipName}", (string) $zip);
    }
}

function publishRelease(array $fx, string $version): void
{
    $dir = $fx['releases'][$version];
    publish($fx, (string) file_get_contents("{$dir}/wge-update.json"), Updates::packageName($version), (string) file_get_contents("{$dir}/" . Updates::packageName($version)));
}

/** The signature of $text by the fixture's key $name: "old" is Ed25519's, the others ML-DSA-87's. */
function signatureBy(array $fx, string $name, string $text): string
{
    static $keys = [];
    $secret = (string) base64_decode($fx['secret'][$name], true);
    return $name === 'old' ? sodium_crypto_sign_detached($text, $secret) : ($keys[$fx['secret'][$name]] ??= MlDsaKey::of(87, $secret))->sign($text);
}

/** A signed manifest of $manifest (as build-update writes them), by $keys' secret keys. */
function sign(array $fx, array $manifest, array $keys = ['test-a'], string $context = Updates::CONTEXT): string
{
    $text = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signatures = array_map(static fn (string $k): array => ['key' => $k, 'sig' => base64_encode(signatureBy($fx, $k, $context . $text))], $keys);
    return json_encode(['wge' => 'update-signed', 'v' => 1, 'manifest' => $text, 'signatures' => $signatures], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * A release made by hand from 0.1.1's package: its files changed by $change (the list made again
 * from them), then by $afterList (the list left as it was); [signed manifest, zip].
 */
function repack(array $fx, string $version, ?\Closure $change = null, ?\Closure $afterList = null, array $more = [], ?string $zip = null): array
{
    $from = (string) file_get_contents($fx['releases']['0.1.1'] . '/' . Updates::packageName('0.1.1'));
    $files = [];
    foreach (Zip::read($from) as $e) {
        if (!$e['dir']) {
            $files[$e['name']] = Zip::extract($from, $e);
        }
    }
    $files['program/packages/server/Updates.php'] = Updates::stamp($files['program/packages/server/Updates.php'], $version, null, null);
    $files = $change === null ? $files : $change($files);
    $list = Integrity::listOf($files['program/checksums.json']);
    $home = [];
    $sizes = [];
    foreach ($files as $name => $bytes) {
        if (str_starts_with($name, 'program/') && $name !== 'program/checksums.json') {
            $home[substr($name, 8)] = hash('sha256', $bytes);
            $sizes[substr($name, 8)] = ['bytes' => strlen($bytes), 'lf' => substr_count($bytes, "\n")];
        }
    }
    ksort($home, SORT_STRING);
    ksort($sizes, SORT_STRING);
    $list['home'] = $home;
    $list['sizes'] = $sizes;
    $list['public']['index.php']['sha256'] = hash('sha256', Integrity::homeLine($files['public/index.php']));
    $list['public']['.htaccess']['sha256'] = hash('sha256', (string) Integrity::block($files['public/.htaccess']));
    $files['program/checksums.json'] = Integrity::listJson($list);
    $files = $afterList === null ? $files : $afterList($files);
    $zip ??= Zip::build(array_map(static fn (string $n): array => [$n, $files[$n]], array_keys($files)), time());
    $manifest = $more + ['wge' => 'update', 'v' => 1, 'version' => $version, 'package' => Updates::packageName($version), 'sha256' => hash('sha256', $zip), 'bytes' => strlen($zip),
        'checksums' => hash('sha256', $files['program/checksums.json']), 'minPhp' => '8.3.0', 'made' => '2026-12-11T00:00:00Z', 'security' => false];
    return [sign($fx, $manifest), $zip];
}

/** A copy of the pristine kit for one case: [kit folder (the copy), WebGenEngine's folder, public folder, data folder]. */
function freshKit(array $fx, string $name): array
{
    $dir = "{$fx['tmp']}/cases/{$name}-" . bin2hex(random_bytes(3));
    copyAll($fx['kit'], $dir);
    $homes = glob("{$dir}/wge-*", GLOB_ONLYDIR) ?: [];
    $home = $homes[0];
    mkdir("{$dir}/site", 0775, true);
    file_put_contents("{$home}/settings.php", "<?php\nreturn ['editorUrl' => 'http://127.0.0.1:8792/', 'siteUrl' => 'http://127.0.0.1:8793/', 'siteDir' => __DIR__ . '/../site', 'secondFactor' => 'optional', 'timeZone' => 'Asia/Tokyo', 'backups' => true, 'autoUpdate' => 'patch'];\n");
    return [$dir, $home, "{$dir}/public", "{$home}/data"];
}

/** The program index.php names now (its one line). */
function programOf(string $public): string
{
    preg_match('/^\$home = __DIR__ \. \'([^\']*)\';$/m', (string) file_get_contents("{$public}/index.php"), $m);
    return (string) realpath($public . ($m[1] ?? '/nowhere'));
}

/** An Updates for a kit, in this process, as the entry makes it (the tests' keys and server). */
function updatesFor(array $fx, string $home, string $public, string $data, array $more = []): Updates
{
    $db = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
    $backups = new Backups($db, $data, dirname($home) . '/site', deny: Htaccess::denyAll());
    $program = programOf($public);
    return new Updates(...($more + [
        'kit' => $home,
        'program' => $program,
        'index' => "{$public}/index.php",
        'data' => $data,
        'policy' => 'patch',
        'keys' => $fx['keys'],
        'source' => $fx['source'],
        'backups' => $backups,
        'php' => PHP_BINARY,
        'version' => $program === realpath($home) ? '0.1.0' : preg_replace('/-[0-9a-f]{8}$/D', '', basename($program)),
    ]));
}

function stateOf(string $data): array
{
    return json_decode((string) @file_get_contents("{$data}/updates/state.json"), true) ?? [];
}

/** The newest cron run's record of a kit. */
function lastReport(string $data): array
{
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    return json_decode((string) $db->query('SELECT report FROM cron_runs ORDER BY rowid DESC LIMIT 1')->fetchColumn(), true) ?? [];
}

/** The kit's own entry, as cron and the operator run it ($ini: PHP's settings for the run): [exit, out and err]. */
function entry(string $public, array $args, array $ini = []): array
{
    $d = [];
    foreach ($ini as $k => $v) {
        array_push($d, '-d', "{$k}={$v}");
    }
    [$code, $out, $err] = runPhp([...$d, "{$public}/index.php", ...$args]);
    return [$code, trim($out . $err)];
}

/** A kit switched to the newest release through its own entry (--update), then kept (cron, the trial's start set back, cron). */
function updateTo(string $public, string $data): void
{
    [$code, $said] = entry($public, ['--update']);
    if ($code !== 0) {
        throw new RuntimeException('--update: ' . $said);
    }
    entry($public, ['--cron']);
    $state = stateOf($data);
    $state['trial']['since'] = (int) ($state['trial']['since'] ?? 0) - Updates::TRIAL_MS - 60_000;
    put("{$data}/updates/state.json", json_encode($state));
    entry($public, ['--cron']);
}

/** A line put in the kit's own list (as made, never signed). */
function addToKitList(string $home, string $rel, string $bytes): void
{
    $list = json_decode((string) file_get_contents("{$home}/checksums.json"), true);
    $list['home'][$rel] = hash('sha256', $bytes);
    file_put_contents("{$home}/checksums.json", Integrity::listJson($list));
}

function versionFolders(string $home): array
{
    return is_dir("{$home}/versions") ? array_values(array_filter(scandir("{$home}/versions") ?: [], static fn (string $n): bool => $n !== '.' && $n !== '..')) : [];
}

/** The files found by the check of a kit (with the version running), as "scope:path:kind[:what]". */
function found(array $fx, string $home, string $public, string $data): array
{
    $program = programOf($public);
    $integrity = new Integrity($home, $public, $data, dirname($home) . '/site', program: $program === realpath($home) ? null : $program,
        signed: static fn (string $folder, string $list): ?bool => Updates::listSigned($folder, $list, $fx['keys']));
    $checked = $integrity->check('screen');
    $out = array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'] . (isset($f['what']) ? ':' . $f['what'] : ''), $checked['findings'] ?? []);
    sort($out);
    return $out;
}

/**
 * The files found by cron's own check of a kit, as the entry makes it (its last check dated long ago,
 * so that the run checks again; the check runs before the updates' step), as found() says them.
 */
function cronFound(string $public, string $data): array
{
    $file = "{$data}/" . Integrity::STATE_FILE;
    $last = json_decode((string) @file_get_contents($file), true);
    if (is_array($last)) {
        $last['at'] = 0;
        put($file, json_encode($last));
    }
    entry($public, ['--cron']);
    $kept = json_decode((string) @file_get_contents($file), true);
    $out = array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'] . (isset($f['what']) ? ':' . $f['what'] : ''), is_array($kept['findings'] ?? null) ? $kept['findings'] : []);
    sort($out);
    return $out;
}

// ------------------------------------------------- the main checks (the mutants run these too)

/**
 * The checks each mutant of Updates.php must fail one of: the signature, the package's SHA-256, a
 * version not newer, a file not as the list says, a version whose self-check fails.
 */
function mainChecks(array $fx): void
{
    // 1. A manifest changed after it was signed.
    $signed = (string) file_get_contents($fx['releases']['0.1.1'] . '/wge-update.json');
    $outer = json_decode($signed, true);
    $outer['manifest'] = str_replace('"minPhp": "8.3.0"', '"minPhp": "8.2.0"', $outer['manifest']);
    check(Updates::open(json_encode($outer), $fx['keys'])[1] === 'signature', 'main 1: a manifest changed after it was signed is refused (signature)');
    // Signed well, but by another kind of key, even one the kit were given under that name: ML-DSA-44's
    // (shorter, and quicker to break), Ed25519's.
    $small = MlDsaKey::of(44);
    $text = json_decode($signed, true)['manifest'];
    $by = static fn (string $sig): string => json_encode(['wge' => 'update-signed', 'v' => 1, 'manifest' => $text, 'signatures' => [['key' => 'k', 'sig' => base64_encode($sig)]]]);
    check(Updates::open($by($small->sign(Updates::CONTEXT . $text)), ['k' => base64_encode($small->publicKey())])[1] === 'signature'
        && Updates::open($by(signatureBy($fx, 'old', Updates::CONTEXT . $text)), ['k' => $fx['public']['old']])[1] === 'signature', 'main 1: a signature of another kind of key (ML-DSA-44, Ed25519) is refused');
    // The list of a version folder: the one its signed manifest names, or a release's from before
    // ML-DSA (RELEASED), and no other; one signed with Ed25519 alone otherwise is not.
    $folder = "{$fx['tmp']}/main-lists";
    $list = '{"a list": 1}';
    $named = ['checksums' => hash('sha256', $list)] + json_decode($text, true);
    put("{$folder}/wge-update.json", sign($fx, $named));
    $told = [Updates::listSigned($folder, $list, $fx['keys']), Updates::listSigned($folder, $list . ' ', $fx['keys'])];
    put("{$folder}/wge-update.json", sign($fx, $named, ['old']));
    $told = [...$told, Updates::listSigned($folder, $list, $fx['keys']), Updates::listSigned($folder, $list, $fx['keys'] + ['old' => $fx['public']['old']]),
        Updates::listSigned($folder, $list, $fx['keys'], ['0.0.1' => hash('sha256', $list)]), Updates::listSigned($folder, $list . ' ', $fx['keys'], ['0.0.1' => hash('sha256', $list)])];
    check($told === [true, false, false, false, true, false], 'main 1: a version folder\'s list is the signed one, or a release\'s from before ML-DSA, and no other: ' . json_encode($told));

    // 2. The package's bytes are not those the manifest names: here the same files zipped on another
    // day (as long, as sound, as the list says; only its SHA-256 tells it from the release's).
    [, $home, $public, $data] = freshKit($fx, 'main-hash');
    $index = (string) file_get_contents("{$public}/index.php");
    $zip = (string) file_get_contents($fx['releases']['0.1.1'] . '/' . Updates::packageName('0.1.1'));
    $files = [];
    foreach (Zip::read($zip) as $e) {
        if (!$e['dir']) {
            $files[] = [$e['name'], Zip::extract($zip, $e)];
        }
    }
    $other = Zip::build($files, 1_500_000_000);
    check(strlen($other) === strlen($zip) && $other !== $zip, 'main 2: the other zip is as long as the release\'s');
    publish($fx, $signed, Updates::packageName('0.1.1'), $other);
    $u = updatesFor($fx, $home, $public, $data);
    $u->check('test');
    $done = $u->apply();
    // Not what the manifest names: taken for a transfer gone wrong, tried again later (review 2026-12-11, 5).
    check(($done['reason'] ?? null) === 'transfer' && !isset(stateOf($data)['failed']['0.1.1']) && file_get_contents("{$public}/index.php") === $index && versionFolders($home) === [], 'main 2: a package that is not the one the manifest names is refused, nothing switched nor left: ' . json_encode($done));

    // 3. An older release, validly signed (offered again): never switched to.
    [, $home, $public, $data] = freshKit($fx, 'main-older');
    $index = (string) file_get_contents("{$public}/index.php");
    publishRelease($fx, '0.0.9');
    $u = updatesFor($fx, $home, $public, $data);
    $checked = $u->check('test');
    $done = $u->apply();
    check($checked['ok'] === true && ($done['reason'] ?? null) === 'up-to-date' && file_get_contents("{$public}/index.php") === $index && versionFolders($home) === [], 'main 3: an older release is not switched to: ' . json_encode($done));
    publishRelease($fx, '0.1.1');
    $u->check('test');
    publishRelease($fx, '0.0.9');
    check(($u->check('test')['reason'] ?? null) === 'older' && (stateOf($data)['latest']['version'] ?? null) === '0.1.1', 'main 3: after 0.1.1 was seen, 0.0.9 offered is said older, and 0.1.1 stays the newest known');

    // 4. A file in the package that is not as its list says (the list and the manifest left as they were).
    [, $home, $public, $data] = freshKit($fx, 'main-list');
    $index = (string) file_get_contents("{$public}/index.php");
    [$s, $zip] = repack($fx, '0.1.4', null, static function (array $files): array {
        $files['program/packages/server/Blog.php'] .= "\n// a line the list does not know\n";
        return $files;
    });
    publish($fx, $s, Updates::packageName('0.1.4'), $zip);
    $u = updatesFor($fx, $home, $public, $data);
    $u->check('test');
    $done = $u->apply();
    check(($done['reason'] ?? null) === 'package-hash' && file_get_contents("{$public}/index.php") === $index && versionFolders($home) === [], 'main 4: a file not as the signed list says is refused: ' . json_encode($done));

    // 5. A version whose self-check fails (a PHP file it cannot parse): not switched to.
    [, $home, $public, $data] = freshKit($fx, 'main-selfcheck');
    $index = (string) file_get_contents("{$public}/index.php");
    [$s, $zip] = repack($fx, '0.1.2', static function (array $files): array {
        $files['program/packages/server/Blog.php'] = "<?php\nthis is not PHP(\n";
        return $files;
    });
    publish($fx, $s, Updates::packageName('0.1.2'), $zip);
    $u = updatesFor($fx, $home, $public, $data);
    $u->check('test');
    $done = $u->apply();
    check(($done['reason'] ?? null) === 'self-check' && str_contains((string) ($done['output'] ?? ''), 'syntax error') && !str_contains((string) ($done['output'] ?? ''), $fx['tmp'])
        && file_get_contents("{$public}/index.php") === $index && versionFolders($home) === [], 'main 5: a version whose self-check fails is not switched to, nothing left, the output without the server\'s paths: ' . json_encode($done));
}

// ------------------------------------------------- a mutant: the main checks only

if ($mutant !== null) {
    $fx = json_decode((string) file_get_contents($mutant[1]), true);
    $stop = serve($fx['port'], "{$fx['tmp']}/server/router.php");
    try {
        mainChecks($fx);
    } catch (Throwable $e) {
        $failures[] = 'threw: ' . $e->getMessage();
    } finally {
        $stop();
    }
    echo count($failures) === 0 ? "the mutant passed every main check\n" : implode("\n", $failures) . "\n";
    exit(count($failures) === 0 ? 0 : 1);
}

$packages = dirname(__DIR__);
$tools = dirname(__DIR__, 2) . '/tools';
$tmp = sys_get_temp_dir() . '/wge-update-' . bin2hex(random_bytes(4));
register_shutdown_function(static fn () => Updates::removeTree($tmp));

// ------------------------------------------------- part 1: signatures (ML-DSA-87 alone; the check itself is test-ml-dsa.php's)

check(function_exists('sodium_crypto_sign_detached'), 'this PHP has sodium (the tests sign with an Ed25519 key too, as a release for the versions up to 0.10.0)');
$elsewhere = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ml-dsa-openssl.json'), true)['sets'];
$one = static fn (int $set): array => [(string) base64_decode($elsewhere[$set]['signature'], true), $elsewhere[$set]['message'], (string) base64_decode($elsewhere[$set]['public'], true)];
[$sig, $msg, $pk] = $one(87);
$bad = $sig;
$bad[10] = chr(ord($bad[10]) ^ 1);
check(Updates::verify($sig, $msg, $pk) && !Updates::verify($bad, $msg, $pk) && !Updates::verify($sig, $msg . 'x', $pk) && !Updates::verify('', $msg, $pk) && !Updates::verify($sig, $msg, ''), 'an ML-DSA-87 signature OpenSSL made is good; a bit changed, more message, none of either: not');
check(!Updates::verify(...$one(65)) && !Updates::verify(...$one(44)), 'nor a good ML-DSA-65 or -44 one: a release key is an ML-DSA-87 one');
$pair = sodium_crypto_sign_keypair();
check(!Updates::verify(sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($pair)), $msg, sodium_crypto_sign_publickey($pair)), 'nor a good Ed25519 one');
check(Updates::usable(['a' => '', 'b' => 'x']) === ['b' => 'x'] && Updates::usable(['a' => '']) === [], 'a key not registered yet (empty) is none');

// ------------------------------------------------- part 2: the signed manifest, stamping, where the kit is

$fx = fixture($tmp, $tools);
$s011 = (string) file_get_contents($fx['releases']['0.1.1'] . '/wge-update.json');
[$m, $why] = Updates::open($s011, $fx['keys']);
check($why === null && $m['version'] === '0.1.1' && $m['key'] === 'test-a' && $m['minPhp'] === '8.3.0' && $m['bytes'] === filesize($fx['releases']['0.1.1'] . '/' . Updates::packageName('0.1.1'))
    && $m['sha256'] === hash_file('sha256', $fx['releases']['0.1.1'] . '/' . Updates::packageName('0.1.1')), 'build-update\'s manifest opens with the kit\'s keys and names its package: ' . json_encode($m));
$outer011 = json_decode($s011, true);
check(array_column($outer011['signatures'], 'key') === ['old', 'test-a'] && strlen($s011) < Updates::MANIFEST_BYTES / 4 && sodium_crypto_sign_verify_detached((string) base64_decode($outer011['signatures'][0]['sig'], true), Updates::CONTEXT . $outer011['manifest'], (string) base64_decode($fx['public']['old'], true)),
    'it has the Ed25519 signature for the versions up to 0.10.0 too, passed over here, and both take little of the limit: ' . strlen($s011));
check(Updates::open((string) file_get_contents($fx['releases']['0.2.0'] . '/wge-update.json'), $fx['keys'])[0]['key'] === 'test-b', 'a release signed by the second key opens too (a key replacing another)');
check(Updates::open($s011, ['test-b' => $fx['keys']['test-b']])[1] === 'signature' && Updates::open($s011, [])[1] === 'not-ready', 'not with another key; with no key at all, nothing is opened (not ready)');
$base = ['wge' => 'update', 'v' => 1, 'version' => '0.3.0', 'package' => 'wge-update-0.3.0.zip', 'sha256' => str_repeat('a', 64), 'bytes' => 10, 'checksums' => str_repeat('b', 64), 'minPhp' => '8.3.0', 'made' => '2026-12-11T00:00:00Z', 'security' => false];
check(Updates::open(sign($fx, $base), $fx['keys'])[0]['version'] === '0.3.0', 'a manifest signed here opens');
check(Updates::open(sign($fx, $base, ['test-x']), $fx['keys'])[1] === 'signature', 'one signed by a key the kit does not trust: signature');
check(Updates::open(sign($fx, $base, ['test-x', 'test-b']), $fx['keys'])[0]['key'] === 'test-b', 'of two signatures, the one by a trusted key counts');
check(Updates::open(sign($fx, $base, ['old']), $fx['keys'])[1] === 'signature', 'one signed by the Ed25519 key alone (as the releases up to 0.10.0): signature');
$renamed = json_decode(sign($fx, $base, ['test-x']), true);
$renamed['signatures'][0]['key'] = 'test-a';
check(Updates::open(json_encode($renamed), $fx['keys'])[1] === 'signature' && Updates::open(json_encode(['signatures' => []] + $renamed), $fx['keys'])[1] === 'signature', 'a signature under another key\'s name, or none at all: signature');
check(Updates::open(sign($fx, $base), ['test-a' => '', 'test-b' => $fx['keys']['test-b']])[1] === 'signature' && Updates::open(sign($fx, $base), ['test-a' => '', 'test-b' => ''])[1] === 'not-ready', 'a key not registered yet (empty) opens nothing; with none registered: not ready');
check(Updates::open(sign($fx, $base, ['test-a'], ''), $fx['keys'])[1] === 'signature', 'a signature of the manifest alone (not "for an update"): signature');
foreach ([
    'another package name' => ['package' => 'evil.zip'], 'a version of another shape' => ['version' => '1.2', 'package' => 'wge-update-1.2.zip'], 'a leading zero' => ['version' => '01.2.3', 'package' => 'wge-update-01.2.3.zip'],
    'bytes past the limit' => ['bytes' => Zip::LIMITS['bytes'] + 1], 'no SHA-256' => ['sha256' => 'x'], 'minPhp of another shape' => ['minPhp' => '8'], 'security not a bool' => ['security' => 'yes'], 'another format' => ['v' => 2],
] as $what => $change) {
    check(Updates::open(sign($fx, $change + $base), $fx['keys'])[1] === 'manifest-broken', "signed, but {$what}: manifest-broken");
}
$outer = json_decode(sign($fx, $base), true);
check(Updates::open(json_encode(['signatures' => array_fill(0, 9, $outer['signatures'][0])] + $outer), $fx['keys'])[1] === 'manifest-broken' && Updates::open('{"wge":"update-signed"', $fx['keys'])[1] === 'manifest-broken'
    && Updates::open(str_repeat(' ', Updates::MANIFEST_BYTES + 1), $fx['keys'])[1] === 'manifest-broken', 'nine signatures, a broken file, a too long one: manifest-broken');
// Stamping: the version, the keys and the releases' address, each line once.
$code = (string) file_get_contents(__DIR__ . '/Updates.php');
$stamped = Updates::stamp($code, '9.8.7', ['k1' => $fx['keys']['test-a']], 'https://example.com/r');
check(str_contains($stamped, "public const VERSION = '9.8.7';") && str_contains($stamped, "public const KEYS = ['k1' => '{$fx['keys']['test-a']}'];") && str_contains($stamped, "public const SOURCE = 'https://example.com/r';")
    && substr_count($stamped, "\n") === substr_count($code, "\n"), 'stamping writes the three lines and nothing else');
$threw = false;
try {
    Updates::stamp(str_replace('public const KEYS', 'public const OTHER', $code), null, [], null);
} catch (RuntimeException) {
    $threw = true;
}
$keysGood = Updates::KEYS !== [];
foreach (Updates::KEYS as $kName => $kPub) {
    if (!is_string($kName) || preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/D', $kName) !== 1 || !is_string($kPub) || ($kPub !== '' && strlen((string) base64_decode($kPub, true)) !== MlDsa::KEY_BYTES[87])) {
        $keysGood = false;
    }
}
check($threw && $keysGood && Updates::SOURCE === 'https://github.com/MasterMk2/WebGenEngine/releases', 'a line that is not there: refused; the repository\'s release keys are ML-DSA-87 ones (or not registered yet), and its address GitHub\'s');
$rows = array_filter(Updates::RELEASED, static fn (string $sha, string $version): bool => Updates::validVersion($version) && version_compare($version, '0.10.0', '<=') && preg_match('/^[0-9a-f]{64}$/D', $sha) === 1, ARRAY_FILTER_USE_BOTH);
check(count(Updates::RELEASED) === 14 && $rows === Updates::RELEASED && count(array_unique($rows)) === 14, 'the lists of the 14 releases up to 0.10.0 are known by their SHA-256');
// Where settings.php and the data are, for a version's folder.
check(Updates::kitOf($fx['kit'] . '/x') === $fx['kit'] . '/x', 'a folder that is not a version: itself');

// ------------------------------------------------- part 3: the kit and the package as made

$homes = glob("{$fx['kit']}/wge-*", GLOB_ONLYDIR) ?: [];
$pristineHome = $homes[0];
check(is_file("{$pristineHome}/packages/server/Updates.php") && is_file("{$pristineHome}/packages/server/MlDsa.php") && hashesOf("{$pristineHome}/packages/pqcrypto-compat") === hashesOf("{$packages}/pqcrypto-compat") && !is_dir("{$pristineHome}/packages/sodium-compat"), 'the kit has Updates.php, MlDsa.php and the bundled files as they are (and none of the Ed25519 check\'s)');
$kitList = Integrity::listOf((string) file_get_contents("{$pristineHome}/checksums.json"));
check(isset($kitList['home']['packages/server/Updates.php'], $kitList['home']['packages/pqcrypto-compat/src/MLDSA87/VerificationKey.php'], $kitList['home']['packages/pqcrypto-compat/LICENSE']), 'and its list has them');
// The lists build-rental and build-update write carry each file's size (the review of #271, information 3).
$sizesOf = static function (string $home, ?array $list): bool {
    foreach ($list['home'] ?? [] as $rel => $sha) {
        $bytes = (string) file_get_contents("{$home}/{$rel}");
        if (($list['sizes'][$rel] ?? null) !== ['bytes' => strlen($bytes), 'lf' => substr_count($bytes, "\n")]) {
            return false;
        }
    }
    return ($list['home'] ?? []) !== [];
};
check($sizesOf($pristineHome, $kitList), 'the kit\'s list (build-rental) has each file\'s size');
check(str_contains((string) file_get_contents("{$pristineHome}/packages/server/Updates.php"), "'test-a' => '{$fx['keys']['test-a']}'") && str_contains((string) file_get_contents("{$pristineHome}/settings.php"), "'autoUpdate' => 'patch',"), 'the test kit trusts the test keys; settings.php says autoUpdate');
$zipBytes = (string) file_get_contents($fx['releases']['0.1.1'] . '/' . Updates::packageName('0.1.1'));
$names = array_column(array_filter(Zip::read($zipBytes), static fn (array $e): bool => !$e['dir']), 'name');
check(in_array('program/packages/server/Updates.php', $names, true) && in_array('program/checksums.json', $names, true) && in_array('public/index.php', $names, true)
    && !in_array('program/settings.php', $names, true) && array_filter($names, static fn (string $n): bool => str_starts_with($n, 'program/data/')) === [], 'the package: the program, its list and the public folder\'s two; no settings.php, no data');
$pList = null;
foreach (Zip::read($zipBytes) as $e) {
    if ($e['name'] === 'program/checksums.json') {
        $pList = Zip::extract($zipBytes, $e);
    }
    if ($e['name'] === 'program/packages/server/Updates.php') {
        check(str_contains(Zip::extract($zipBytes, $e), "public const VERSION = '0.1.1';"), 'the package\'s Updates.php says its version');
    }
}
check($pList !== null && hash('sha256', $pList) === $m['checksums'], 'the manifest names the package\'s list by its SHA-256');
$pRead = Integrity::listOf((string) $pList);
$pSized = $pRead !== null && $pRead['home'] !== [];
foreach (Zip::read($zipBytes) as $e) {
    if (!$e['dir'] && str_starts_with($e['name'], 'program/') && $e['name'] !== 'program/checksums.json') {
        $bytes = Zip::extract($zipBytes, $e);
        $pSized = $pSized && ($pRead['sizes'][substr($e['name'], 8)] ?? null) === ['bytes' => strlen($bytes), 'lf' => substr_count($bytes, "\n")];
    }
}
check($pSized && ($pRead['v'] ?? null) === 1, 'the package\'s list (build-update) has each file\'s size, and is still v 1 (the version running reads it)');
// The key that signs must be one the new version keeps (else it could not check its own list).
[$code, $out, $err] = runPhp(["{$tools}/build-update.php", "{$tmp}/releases/x", '--version=0.1.9', "--key={$tmp}/keys/test-x.secret", "--update-keys={$tmp}/keys/trusted.txt"]);
check($code === 1 && str_contains($err, 'not among the new version\'s own keys') && !is_dir("{$tmp}/releases/x") && !str_contains($out . $err, $fx['secret']['test-x']), 'build-update refuses a key the new version does not trust, and never prints a secret key');
[$code, $out] = runPhp(["{$tools}/build-update.php", "--make-key={$tmp}/keys/made.secret", '--name=made-1']);
check($code === 0 && preg_match('#^made-1 [A-Za-z0-9+/]{3456}\n$#D', $out) === 1 && (fileperms("{$tmp}/keys/made.secret") & 0o777) === 0o600 && !str_contains($out, (string) file_get_contents("{$tmp}/keys/made.secret")),
    '--make-key writes the secret key for its owner alone, and prints the public key only');
[$code] = runPhp(["{$tools}/build-update.php", "--make-key={$tmp}/keys/made.secret", '--name=made-1']);
check($code === 1, 'and never over a file that is there');
$madeSeed = (string) base64_decode(explode(' ', trim((string) file_get_contents("{$tmp}/keys/made.secret")))[4] ?? '', true);
check(strlen($madeSeed) === 32 && base64_encode(MlDsaKey::of(87, $madeSeed)->publicKey()) === trim(substr($out, 7)), 'the file has the key\'s seed, whose public key is the one printed');
// The Ed25519 key signs for the versions up to 0.10.0 alone: never by itself, nor one those do not know.
$building = static fn (array $args): array => runPhp(["{$tools}/build-update.php", "{$tmp}/releases/x", '--version=0.1.9', ...$args, "--update-keys={$tmp}/keys/trusted.txt"]);
[$code, $said, $err] = $building(["--key={$tmp}/keys/old.secret", "--older-keys={$tmp}/keys/older.txt"]);
check($code === 1 && str_contains($err, 'give an ML-DSA-87 one too') && !is_dir("{$tmp}/releases/x"), 'build-update refuses to sign with the Ed25519 key alone: ' . trim($err));
[$code, $said, $err] = $building(["--key={$tmp}/keys/old.secret", "--key={$tmp}/keys/test-a.secret"]);
check($code === 1 && str_contains($err, 'OLDER_KEYS') && !is_dir("{$tmp}/releases/x") && !str_contains($said . $err, $fx['secret']['old']), 'nor with an Ed25519 key the versions up to 0.10.0 do not know: ' . trim($err));
[$code, $said] = $building(["--key={$tmp}/keys/test-a.secret"]);
check($code === 0 && str_contains($said, 'no Ed25519 key signed it'), 'without it, the release is made, and it says who cannot take it: ' . trim($said));
Updates::removeTree("{$tmp}/releases/x");
// While no release key is registered (Updates::KEYS), nothing to hand out is made: a copy of the tools,
// with the keys as the repository has them before the first is registered.
$unkeyed = "{$tmp}/unkeyed";
copyAll($tools, "{$unkeyed}/tools");
foreach (['Htaccess', 'EditorPlace', 'Integrity', 'Zip', 'MlDsa', 'Updates', 'PageStore'] as $class) {
    copy("{$packages}/server/{$class}.php", (is_dir("{$unkeyed}/packages/server") || mkdir("{$unkeyed}/packages/server", 0775, true)) ? "{$unkeyed}/packages/server/{$class}.php" : '');
}
copyAll("{$packages}/pqcrypto-compat", "{$unkeyed}/packages/pqcrypto-compat");
put("{$unkeyed}/packages/server/Updates.php", Updates::stamp((string) file_get_contents("{$unkeyed}/packages/server/Updates.php"), null, ['release-t' => '', 'backup-t' => ''], null));
foreach (['build-rental.php' => ["{$tmp}/unkeyed-out"], 'build-installer.php' => ["{$tmp}/unkeyed-out"], 'build-update.php' => ["{$tmp}/unkeyed-out", '--version=0.1.9', "--key={$tmp}/keys/test-a.secret"]] as $tool => $args) {
    [$code, $said, $err] = runPhp(["{$unkeyed}/tools/{$tool}", ...$args]);
    check($code === 1 && str_contains($said . $err, 'Updates::KEYS has no release key registered yet') && !file_exists("{$tmp}/unkeyed-out"), "{$tool}: with no release key registered, nothing is made: " . trim($said . $err));
}

$stop = serve($fx['port'], "{$tmp}/server/router.php");
register_shutdown_function($stop);

// ------------------------------------------------- part 4: not ready (no release key), off, manual

$bareKit = "{$tmp}/bare";
put("{$tmp}/keys/empty.txt", '');
runPhp(["{$tools}/build-rental.php", $bareKit, '--version=0.1.0', "--update-keys={$tmp}/keys/empty.txt", "--update-source={$fx['source']}"]);
$bareHome = (glob("{$bareKit}/wge-*", GLOB_ONLYDIR) ?: [])[0];
mkdir("{$bareKit}/site");
file_put_contents("{$bareHome}/settings.php", "<?php\nreturn ['editorUrl' => 'http://127.0.0.1:8792/', 'siteUrl' => 'http://127.0.0.1:8793/', 'siteDir' => __DIR__ . '/../site', 'secondFactor' => 'optional'];\n");
@unlink("{$tmp}/server/requests.log");
publishRelease($fx, '0.1.1');
[$code, $out, $err] = runPhp(["{$bareKit}/public/index.php", '--cron']);
check($code === 0 && $out === '' && $err === '' && !isset(lastReport("{$bareHome}/data")['update']) && !is_file("{$tmp}/server/requests.log") && !is_dir("{$bareHome}/data/updates"), "a kit without a release key: cron fetches nothing, writes nothing ({$code} {$err})");
[$code, , $err] = runPhp(["{$bareKit}/public/index.php", '--update']);
check($code === 1 && str_contains($err, 'not-ready'), '--update says it is not ready: ' . $err);
$bare = new Updates($bareHome, $bareHome, "{$bareKit}/public/index.php", "{$bareHome}/data", keys: []);
check($bare->status()['state'] === 'not-ready' && $bare->item()['level'] === 'notice' && $bare->handle('POST', '/api/updates/check', '{}', 'admin')[0] === 409, 'the screen and the security status say not ready');
// off: never looked for, not even by an admin's "check"; manual: looked for, never switched to by itself.
[, $home, $public, $data] = freshKit($fx, 'off');
$off = updatesFor($fx, $home, $public, $data, ['policy' => 'off']);
check($off->cronStep() === [] && !is_file("{$tmp}/server/requests.log") && $off->check('screen')['reason'] === 'off' && $off->status()['state'] === 'off' && $off->handle('POST', '/api/updates/apply', '{"version":"0.1.1"}', 'admin')[1]['reason'] === 'off', 'autoUpdate off: nothing fetched, the screen says so');
$manual = updatesFor($fx, $home, $public, $data, ['policy' => 'manual']);
$step = $manual->cronStep();
check(($step['update']['checked'] ?? null) === 'ok' && !isset($step['update']['applied']) && $manual->status()['state'] === 'available' && $manual->item()['level'] === 'notice' && versionFolders($home) === [], 'manual: found, waiting for an admin: ' . json_encode($step));

// ------------------------------------------------- part 5: a patch release by itself, its trial, kept

[$kitDir, $home, $public, $data] = freshKit($fx, 'patch');
$kitBefore = hashesOf($home);
$indexBefore = (string) file_get_contents("{$public}/index.php");
publishRelease($fx, '0.1.1');
@unlink("{$tmp}/server/requests.log");
[$code, $out, $err] = runPhp(["{$public}/index.php", '--cron']);
$report = lastReport($data);
$program = programOf($public);
$folder = basename($program);
check($code === 0 && $out === '' && $err === '' && ($report['update']['checked'] ?? null) === 'ok' && ($report['update']['applied']['ok'] ?? null) === true && preg_match('/^0\.1\.1-[0-9a-f]{8}$/D', $folder) === 1,
    "cron finds 0.1.1 and switches to it ({$code} {$out}{$err}): " . json_encode($report['update'] ?? null));
check((string) file_get_contents("{$tmp}/server/requests.log") === "/releases/latest/download/wge-update.json\n/assets/latest.json\n/releases/download/v0.1.1/wge-update-0.1.1.zip\n/assets/wge-update-0.1.1.zip\n", 'through GitHub\'s two addresses and their redirects: ' . @file_get_contents("{$tmp}/server/requests.log"));
$indexNow = (string) file_get_contents("{$public}/index.php");
check(str_contains($indexNow, "\$home = __DIR__ . '/../" . basename($home) . "/versions/{$folder}';") && Integrity::homeLine($indexNow) === Integrity::homeLine($indexBefore), 'index.php names the new folder, from beside it, and is otherwise the same');
check(is_file("{$program}/trial.json") && is_file("{$program}/before.json") && is_file("{$program}/wge-update.json") && json_decode((string) file_get_contents("{$program}/before.json"), true)['index'] === $indexBefore, 'the new folder has the trial, what to put back (index.php as it was) and the signed manifest');
$after = hashesOf($home);
foreach (array_keys($after) as $rel) {
    if (str_starts_with($rel, 'versions/') || str_starts_with($rel, 'data/')) {
        unset($after[$rel]);
    }
}
check(array_diff_key($kitBefore, ['data/.htaccess' => 1]) === array_diff_key($after, ['data/.htaccess' => 1]), 'the program running was not written: WebGenEngine\'s folder as it was (settings.php, the list, every file), but for the data and versions/');
$state = stateOf($data);
check(($state['trial']['checked'] ?? null) === 'before' && preg_match('/-update$/', (string) $state['trial']['backup']) === 1 && is_dir("{$data}/backups/{$state['trial']['backup']}") && array_column($state['history'], 'event') === ['found', 'applied'], 'tried before the switch, a backup taken for it, told in the history: ' . json_encode($state));
check(glob("{$data}/updates/check-*") === [] && glob("{$public}/.wge-index-*") === [], 'nothing left of the self-check nor of writing index.php');
check(found($fx, $home, $public, $data) === [], 'the files check: the new version by its own (signed) list, the kit as made by its own: ' . json_encode(found($fx, $home, $public, $data)));
// The version before noted that the pages were written by it (site.md §3.2). A page of the site
// published then, and its file as a version before #150 left it: the new version writes it again once
// its trial is over (the update a success), not during the trial.
$rewriteOf = static fn (): array => json_decode((string) @file_get_contents("{$data}/rewrite.json"), true) ?? [];
check(($rewriteOf()['writtenBy'] ?? null) === '0.1.0', 'the version before noted that the published pages are its own: ' . json_encode($rewriteOf()));
$kitDb = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
(new PageStore($kitDb, 'top'))->load("<Section>\n  <Heading level=\"1\">合成のトップ</Heading>\n</Section>\n");
(new PageStore($kitDb, 'top'))->publish(0);
$kitDb = null;
$kitOld = "<!doctype html>\n<p>OLD</p>\n</html>\n";
put("{$kitDir}/site/index.html", $kitOld);
// The next cron run is the new version's: its self-check again, through index.php as it is.
[$code, , $err] = runPhp(["{$public}/index.php", '--cron']);
$report = lastReport($data);
check($code === 0 && ($report['update'] ?? null) === ['ok' => true, 'trial' => '0.1.1'] && (stateOf($data)['trial']['checked'] ?? null) === 'after', "the version on trial checks itself again: " . json_encode($report['update'] ?? null) . $err);
check((string) @file_get_contents("{$kitDir}/site/index.html") === $kitOld && !isset($report['rewrite']) && ($rewriteOf()['writtenBy'] ?? null) === '0.1.0', 'on trial, the published pages are not written again: ' . json_encode($report['rewrite'] ?? null));
// The files checked by cron itself (through the entry, with the keys written in the kit's code), the
// new version running: nothing found; its signed manifest moved away: said (and put back).
@unlink("{$data}/integrity.json");
runPhp(["{$public}/index.php", '--cron']);
$entryCheck = lastReport($data)['integrity'] ?? null;
rename("{$program}/wge-update.json", "{$tmp}/manifest-aside.json");
@unlink("{$data}/integrity.json");
runPhp(["{$public}/index.php", '--cron']);
$entryCheck2 = lastReport($data)['integrity'] ?? null;
$entryFound = array_column(json_decode((string) file_get_contents("{$data}/integrity.json"), true)['findings'] ?? [], 'kind', 'path');
rename("{$tmp}/manifest-aside.json", "{$program}/wge-update.json");
check($entryCheck === ['findings' => 0] && $entryCheck2 === ['findings' => 1] && ($entryFound["versions/{$folder}/checksums.json"] ?? null) === 'list-broken',
    'cron\'s own check of the files, through the entry: the new version by its signed list, nothing found; its manifest moved away, said: ' . json_encode([$entryCheck, $entryCheck2, $entryFound]));
[$status, $body] = [0, ''];
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 401 && is_file("{$program}/trial.json"), "the web runs the new version (ping {$status})");
// Kept once TRIAL_MS has passed (the trial's start set back here, as if ten minutes went by).
$state = stateOf($data);
$state['trial']['since'] -= Updates::TRIAL_MS + 1000;
put("{$data}/updates/state.json", json_encode($state));
[$code] = runPhp(["{$public}/index.php", '--cron']);
$report = lastReport($data);
check($code === 0 && ($report['update']['kept'] ?? null) === '0.1.1' && !is_file("{$program}/trial.json") && is_file("{$program}/before.json") && array_key_exists('trial', stateOf($data)) && stateOf($data)['trial'] === null
    && array_column(stateOf($data)['history'], 'event') === ['found', 'applied', 'kept', 'rewritten'], 'kept: no trial any more, the way back kept: ' . json_encode($report['update'] ?? null) . json_encode(array_column(stateOf($data)['history'], 'event')));
// Kept, the same run writes the published pages again with the new version, and says so.
$kitIndex = (string) @file_get_contents("{$kitDir}/site/index.html");
$rewritten = array_values(array_filter(stateOf($data)['history'], static fn (array $h): bool => $h['event'] === 'rewritten'))[0] ?? [];
check($kitIndex !== $kitOld && str_contains($kitIndex, '合成のトップ') && ($report['rewrite']['finished'] ?? null) === true && ($rewriteOf()['writtenBy'] ?? null) === '0.1.1'
    && ($rewritten['version'] ?? null) === '0.1.1' && ($rewritten['pages'] ?? null) === 1 && !isset($rewritten['failed']),
    'kept: the published pages written again by the new version, told in the history: ' . json_encode([$report['rewrite'] ?? null, $rewritten]));
$u = updatesFor($fx, $home, $public, $data);
$item = $u->item();
check($u->status()['state'] === 'current' && $u->status()['previous'] === ['version' => '0.1.0'] && $item === ['id' => 'updates', 'level' => 'ok', 'state' => 'current', 'version' => '0.1.1', 'policy' => 'patch', 'latest' => '0.1.1', 'okAt' => $item['okAt'], 'reason' => null, 'now' => $item['now']] && is_int($item['okAt']), 'the screen: up to date, 0.1.0 before it: ' . json_encode($item));
// The published pages not all written again yet by the version running: said on the update's screen and
// in the security status (a notice), until they are (site.md §3.3).
check(array_key_exists('rewrite', $u->status()) && $u->status()['rewrite'] === null, 'every page written again: nothing said: ' . json_encode($u->status()['rewrite'] ?? 'none'));
$rewriteFile = (string) file_get_contents("{$data}/rewrite.json");
put("{$data}/rewrite.json", json_encode(['v' => 1, 'writtenBy' => '0.1.0', 'queue' => ['why' => 'update', 'version' => '0.1.1', 'since' => 1, 'left' => ['page:a', 'page:b'], 'written' => 0, 'pages' => 0, 'failed' => []]]));
$item = $u->item();
check(($u->status()['rewrite'] ?? null) === ['left' => 2, 'stalled' => false] && ($item['rewrite'] ?? null) === ['left' => 2, 'stalled' => false] && $item['level'] === 'notice', 'some left: said, and the item is a notice: ' . json_encode([$u->status()['rewrite'] ?? null, $item]));
put("{$data}/rewrite.json", $rewriteFile);
// The files check under the new version: changed, strangers, and its list rewritten to hide a change.
put("{$program}/packages/server/x.php", '<?php');
file_put_contents("{$program}/packages/server/Blog.php", "\n", FILE_APPEND);
check(found($fx, $home, $public, $data) === ["home:versions/{$folder}/packages/server/Blog.php:changed", "home:versions/{$folder}/packages/server/x.php:unknown:script"], 'under the new version, a change and a stranger in its folder are found: ' . json_encode(found($fx, $home, $public, $data)));
$listBefore = (string) file_get_contents("{$program}/checksums.json");
$forged = Integrity::listOf($listBefore);
$forged['home']['packages/server/Blog.php'] = hash_file('sha256', "{$program}/packages/server/Blog.php");
$forged['home']['packages/server/x.php'] = hash('sha256', '<?php');
// Blog.php's size too, as one hiding the change would (else its size alone tells it changed: the review of #301).
$blogNow = (string) file_get_contents("{$program}/packages/server/Blog.php");
$forged['sizes']['packages/server/Blog.php'] = ['bytes' => strlen($blogNow), 'lf' => substr_count($blogNow, "\n")];
file_put_contents("{$program}/checksums.json", Integrity::listJson($forged));
check(found($fx, $home, $public, $data) === ["home:versions/{$folder}/checksums.json:list-broken:signature"], 'the list rewritten to hide them: it is not the one the signed manifest names (security-status.md §10 the 2): ' . json_encode(found($fx, $home, $public, $data)));
// The same with the signed manifest taken away too: still said (a version must have one).
$manifestBefore = (string) file_get_contents("{$program}/wge-update.json");
unlink("{$program}/wge-update.json");
check(found($fx, $home, $public, $data) === ["home:versions/{$folder}/checksums.json:list-broken:signature"], 'and with the signed manifest taken away too: still said: ' . json_encode(found($fx, $home, $public, $data)));
file_put_contents("{$program}/wge-update.json", $manifestBefore);
file_put_contents("{$program}/checksums.json", $listBefore);
unlink("{$program}/packages/server/x.php");
file_put_contents("{$program}/packages/server/Blog.php", substr((string) file_get_contents("{$program}/packages/server/Blog.php"), 0, -1));
// A folder of versions/ put there by someone, with a list of its own: its list is not taken.
put("{$home}/versions/x/shell.php", '<?php');
put("{$home}/versions/x/checksums.json", Integrity::listJson(['wge' => 'checksums', 'v' => 1, 'algorithm' => 'sha256', 'made' => '2026-12-11T00:00:00Z', 'home' => ['shell.php' => hash('sha256', '<?php')], 'public' => []]));
put("{$home}/versions/9.9.9-00000000/shell.php", '<?php');
put("{$home}/versions/9.9.9-00000000/checksums.json", Integrity::listJson(['wge' => 'checksums', 'v' => 1, 'algorithm' => 'sha256', 'made' => '2026-12-11T00:00:00Z', 'home' => ['shell.php' => hash('sha256', '<?php')], 'public' => []]));
$planted = found($fx, $home, $public, $data);
check(in_array('home:versions/x/shell.php:unknown:script', $planted, true) && in_array('home:versions/9.9.9-00000000/shell.php:unknown:script', $planted, true)
    && in_array('home:versions/9.9.9-00000000/checksums.json:list-broken:signature', $planted, true), 'a folder put in versions/ with its own list (not a version\'s name, or no signed manifest): its files are strangers: ' . json_encode($planted));
Updates::removeTree("{$home}/versions/x");
Updates::removeTree("{$home}/versions/9.9.9-00000000");
put("{$home}/packages/server/y.php", '<?php');
check(found($fx, $home, $public, $data) === ['home:packages/server/y.php:unknown:script'], 'the kit as made is checked too, by its own list (a stranger there)');
unlink("{$home}/packages/server/y.php");
check(found($fx, $home, $public, $data) === [], 'and all as it was');

// ------------------------------------------------- part 6: a minor release waits for an admin; the way back

publishRelease($fx, '0.2.0');
$state = stateOf($data);
$state['checkedAt'] = null;
put("{$data}/updates/state.json", json_encode($state));
[$code] = runPhp(["{$public}/index.php", '--cron']);
$report = lastReport($data);
$u = updatesFor($fx, $home, $public, $data);
check(($report['update']['checked'] ?? null) === 'ok' && !isset($report['update']['applied']) && $u->status()['state'] === 'available' && programOf($public) === $program, 'patch: 0.2.0 found, not switched to by itself: ' . json_encode($report['update'] ?? null));
check($u->handle('POST', '/api/updates/apply', '{"version":"0.2.1"}', 'admin')[1]['reason'] === 'changed' && $u->handle('POST', '/api/updates/apply', '{}', 'admin')[0] === 400, 'an admin asks for the version seen only');
[$status, $reply] = $u->handle('POST', '/api/updates/apply', '{"version":"0.2.0"}', 'admin');
check($status === 200 && $reply['state'] === 'applying' && $reply['requested']['by'] === 'admin', 'an admin asks for 0.2.0: cron switches at its next run');
[$code, , $err] = runPhp(["{$public}/index.php", '--cron']);
$program2 = programOf($public);
check($code === 0 && str_starts_with(basename($program2), '0.2.0-') && json_decode((string) file_get_contents("{$program2}/before.json"), true)['dir'] === $program, 'cron switched to 0.2.0, the way back to 0.1.1: ' . $err . json_encode(lastReport($data)['update'] ?? null));
runPhp(["{$public}/index.php", '--cron']);
$state = stateOf($data);
$state['trial']['since'] -= Updates::TRIAL_MS + 1000;
put("{$data}/updates/state.json", json_encode($state));
runPhp(["{$public}/index.php", '--cron']);
check(!is_file("{$program2}/trial.json") && versionFolders($home) === array_values(array_filter([basename($program), basename($program2)])) && found($fx, $home, $public, $data) === [], 'kept: the two last versions stay, the kit as made too; the files check finds nothing: ' . json_encode(versionFolders($home)));
@unlink("{$data}/integrity.json");
runPhp(["{$public}/index.php", '--cron']);
check((lastReport($data)['integrity'] ?? null) === ['findings' => 0], 'and cron\'s own check, through the entry, with the version before kept beside it: nothing found: ' . json_encode(lastReport($data)['integrity'] ?? null));
// An admin goes back (weighty: the gate asks them to confirm who they are, part 10).
$u = updatesFor($fx, $home, $public, $data);
check($u->handle('POST', '/api/updates/rollback', '{"version":"0.1.1"}', 'admin')[1]['reason'] === 'changed', 'the version the admin saw only');
[$status, $reply] = $u->handle('POST', '/api/updates/rollback', '{"version":"0.2.0"}', 'admin');
check($status === 200 && programOf($public) === $program && $reply['to'] === '0.1.1' && ($reply['history'][0]['event'] ?? null) === 'reverted' && ($reply['history'][0]['by'] ?? null) === 'admin', 'back to 0.1.1 at once (index.php as it was before 0.2.0): ' . json_encode($reply['history'][0] ?? null));
[$code] = runPhp(["{$public}/index.php", '--cron']);
$u = updatesFor($fx, $home, $public, $data);
check(programOf($public) === $program && $u->status()['state'] === 'failed' && isset($u->status()['failed']->{'0.2.0'}) && $u->item()['reason'] === 'reverted' && $u->item()['level'] === 'notice', 'cron does not switch to it again by itself; the security status says the admin went back from it');
// The command line goes back too (to the kit as made).
[$code, $out, $err] = runPhp(["{$public}/index.php", '--rollback']);
check($code === 0 && $out === "wge: back to 0.1.0\n" && file_get_contents("{$public}/index.php") === $indexBefore, "--rollback: back to 0.1.0, index.php as it was made ({$err})");
[$code] = runPhp(["{$public}/index.php", '--cron']);
check($code === 0 && found($fx, $home, $public, $data) === [] && versionFolders($home) === [], 'the kit as made runs again; the versions it does not keep are taken away, the check finds nothing: ' . json_encode(versionFolders($home)));

// ------------------------------------------------- part 7: what is refused, and leaves nothing

mainChecks($fx);
$refused = static function (string $name, string $signed, ?string $zipName, ?string $zip, array $more = []) use ($fx): array {
    [, $home, $public, $data] = freshKit($fx, $name);
    $index = (string) file_get_contents("{$public}/index.php");
    publish($fx, $signed, $zipName, $zip);
    $u = updatesFor($fx, $home, $public, $data, $more);
    $checked = $u->check('test');
    $done = $checked['ok'] ? $u->apply() : $checked;
    return [$done, file_get_contents("{$public}/index.php") === $index && versionFolders($home) === [] && glob("{$data}/updates/check-*") === [], $u, $home, $public, $data];
};
// A garbage zip, signed and of the right size and SHA-256.
$garbage = random_bytes(4000);
[$s] = repack($fx, '0.1.3', null, null, [], $garbage);
[$done, $clean] = $refused('garbage', $s, Updates::packageName('0.1.3'), $garbage);
check(($done['reason'] ?? null) === 'package-broken' && $clean, 'a broken zip: refused, nothing left: ' . json_encode($done));
// A package that brings a settings.php, or a file outside program/ and public/.
[$s, $zip] = repack($fx, '0.1.3', static fn (array $f): array => $f + ['program/settings.php' => "<?php return [];\n"]);
[$done, $clean] = $refused('settings', $s, Updates::packageName('0.1.3'), $zip);
check(in_array($done['reason'] ?? null, ['package-hash', 'package-broken'], true) && $clean, 'a package with a settings.php: refused: ' . json_encode($done));
[$s, $zip] = repack($fx, '0.1.3', null, static fn (array $f): array => $f + ['elsewhere/x.php' => '<?php']);
[$done, $clean] = $refused('outside', $s, Updates::packageName('0.1.3'), $zip);
check(($done['reason'] ?? null) === 'package-broken' && $clean, 'a file outside program/ and public/: refused');
[$s, $zip] = repack($fx, '0.1.3', null, static fn (array $f): array => $f + ['program/trial.json' => '{}']);
[$done, $clean] = $refused('own-files', $s, Updates::packageName('0.1.3'), $zip);
check(($done['reason'] ?? null) === 'package-broken' && $clean, 'a package bringing the update\'s own files (trial.json): refused');
// A failure half way through unpacking (a name too long for the server's disk, in the middle of the
// files): nothing left, not marked failed.
[$s, $zip] = repack($fx, '0.1.5', static function (array $files): array {
    $out = [];
    $half = intdiv(count($files), 2);
    foreach (array_keys($files) as $k => $n) {
        $out[$n] = $files[$n];
        if ($k === $half) {
            $out['program/zz/' . str_repeat('x', 300) . '.txt'] = 'a name no disk here takes';
        }
    }
    return $out;
});
[$done, $clean, $u, , , $data5] = $refused('midway', $s, Updates::packageName('0.1.5'), $zip);
check(($done['reason'] ?? null) === 'write' && $clean && !isset(stateOf($data5)['failed']['0.1.5']) && (stateOf($data5)['tried']['version'] ?? null) === '0.1.5', 'a failure half way through: nothing left; tried again later, not marked failed: ' . json_encode($done));
$step = $u->cronStep();
check(!isset($step['update']['applied']), 'and not tried again within the hour: ' . json_encode($step));
// A newer PHP needed; another block in the editor's .htaccess; index.php not naming the program.
[$s, $zip] = repack($fx, '0.1.6', null, null, ['minPhp' => '99.0']);
[$done, $clean] = $refused('php', $s, Updates::packageName('0.1.6'), $zip);
check(($done['reason'] ?? null) === 'php' && $clean, 'a version needing a newer PHP: refused');
[$s, $zip] = repack($fx, '0.1.7', static function (array $f): array {
    $f['public/.htaccess'] = str_replace('Options -Indexes', "Options -Indexes\n# another line", $f['public/.htaccess']);
    return $f;
});
[$done, $clean] = $refused('htaccess', $s, Updates::packageName('0.1.7'), $zip);
check(($done['reason'] ?? null) === 'htaccess' && $clean, 'another block for the editor\'s .htaccess: left to be done by hand');
[, $home, $public, $data] = freshKit($fx, 'index');
file_put_contents("{$public}/index.php", str_replace("define('WGE_HOME'", "\$home = __DIR__ . '/../elsewhere';\ndefine('WGE_HOME'", (string) file_get_contents("{$public}/index.php")));
publishRelease($fx, '0.1.1');
$u = updatesFor($fx, $home, $public, $data, ['program' => $home]);
$u->check('test');
check(($u->apply()['reason'] ?? null) === 'index' && versionFolders($home) === [], 'index.php changed by hand (two lines naming a folder): refused');
// A changed signature on the way (the manifest's SHA-256 changed): refused before any package is fetched.
$outer = json_decode((string) file_get_contents($fx['releases']['0.1.1'] . '/wge-update.json'), true);
$outer['manifest'] = (string) preg_replace('/"sha256": "[0-9a-f]{64}"/', '"sha256": "' . str_repeat('0', 64) . '"', $outer['manifest']);
@unlink("{$tmp}/server/requests.log");
[$done, $clean] = $refused('signature', json_encode($outer), null, null);
check(($done['reason'] ?? null) === 'signature' && $clean && !str_contains((string) @file_get_contents("{$tmp}/server/requests.log"), '.zip'), 'a manifest whose signature does not match: refused, no package fetched');
// The same release, the same version as running: nothing to do.
[$done, $clean] = $refused('same', (string) file_get_contents($fx['releases']['0.1.0'] . '/wge-update.json'), Updates::packageName('0.1.0'), (string) file_get_contents($fx['releases']['0.1.0'] . '/' . Updates::packageName('0.1.0')));
check(($done['reason'] ?? null) === 'up-to-date' && $clean, 'the version running: up to date');

// ------------------------------------------------- part 8: the stream, the inbox

[$done, $clean, $u, $home, $public] = $refused('stream', (string) file_get_contents($fx['releases']['0.1.1'] . '/wge-update.json'), Updates::packageName('0.1.1'), $zipBytes, ['http' => 'stream']);
check(($done['ok'] ?? null) === true && str_starts_with(basename(programOf($public)), '0.1.1-'), 'with PHP\'s streams (no cURL): switched: ' . json_encode($done));
[, $home, $public, $data] = freshKit($fx, 'inbox');
put("{$data}/updates/inbox/wge-update.json", (string) file_get_contents($fx['releases']['0.1.1'] . '/wge-update.json'));
put("{$data}/updates/inbox/" . Updates::packageName('0.1.1'), $zipBytes);
@unlink("{$tmp}/server/requests.log");
$u = updatesFor($fx, $home, $public, $data, ['source' => 'http://127.0.0.1:9/releases']);
check($u->check('test')['ok'] === true && ($u->apply()['ok'] ?? null) === true && !is_file("{$tmp}/server/requests.log") && glob("{$data}/updates/inbox/*") === [], 'a server that cannot fetch: the release put in the inbox is used, checked the same, and taken away once switched to');
// A release left in the inbox that is not newer than the version running does not hold the network off.
[, $home, $public, $data] = freshKit($fx, 'inbox-old');
put("{$data}/updates/inbox/wge-update.json", (string) file_get_contents($fx['releases']['0.0.9'] . '/wge-update.json'));
publishRelease($fx, '0.1.1');
$u = updatesFor($fx, $home, $public, $data);
check($u->check('test')['ok'] === true && (stateOf($data)['latest']['version'] ?? null) === '0.1.1' && !is_file("{$data}/updates/inbox/wge-update.json"), 'an old release left in the inbox is taken away, and the network looked at: ' . json_encode(stateOf($data)['latest'] ?? null));
$u = updatesFor($fx, $home, $public, $data, ['source' => 'http://127.0.0.1:9/releases']);
check(($u->check('test')['reason'] ?? null) === 'network' && (stateOf($data)['error']['reason'] ?? null) === 'network', 'no answer: said, and kept for the screen');

// ------------------------------------------------- part 9: the guard, and the trial's own check

// A version that stops on a fatal error, switched to without its self-check (as where proc_open is off).
[$s, $zip] = repack($fx, '0.1.2', static function (array $files): array {
    $files['program/packages/server/Blog.php'] = "<?php\nthis is not PHP(\n";
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'guard');
$indexBefore = (string) file_get_contents("{$public}/index.php");
publish($fx, $s, Updates::packageName('0.1.2'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$done = $u->apply();
$broken = programOf($public);
check(($done['ok'] ?? null) === true && ($done['selfCheck'] ?? null) === 'skipped' && str_starts_with(basename($broken), '0.1.2-'), 'switched without a self-check: ' . json_encode($done));
// The web's first request stops on the error: index.php is put back by the guard.
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
[$status2] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
$failedJson = json_decode((string) @file_get_contents("{$broken}/failed.json"), true);
check($status === 500 && $status2 === 401 && file_get_contents("{$public}/index.php") === $indexBefore && !is_file("{$broken}/trial.json") && str_contains((string) ($failedJson['message'] ?? ''), 'syntax error') && ($failedJson['file'] ?? null) === 'Blog.php',
    "the first request stops (500), the guard puts index.php back, the next is the version before ({$status} {$status2}): " . json_encode($failedJson));
check(glob("{$public}/.wge-index-*") === [], 'nothing left beside index.php');
[$code] = runPhp(["{$public}/index.php", '--cron']);
$state = stateOf($data);
$last = end($state['history']);
check($code === 0 && ($last['event'] ?? null) === 'rolled-back' && ($last['reason'] ?? null) === 'error' && str_contains((string) $last['error'], 'syntax error') && !str_contains((string) $last['error'], $tmp)
    && ($state['failed']['0.1.2']['reason'] ?? null) === 'error' && versionFolders($home) === [] && found($fx, $home, $public, $data) === [], 'cron settles it: told (without the server\'s paths), marked, its folder taken away: ' . json_encode($last));
check(updatesFor($fx, $home, $public, $data)->item()['level'] === 'alert' && updatesFor($fx, $home, $public, $data)->item()['state'] === 'rolled-back', 'the security status: an alert');
// The same through cron (a fatal error there too puts index.php back).
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$again = $u->apply();
$brokenAgain = programOf($public);
[$code, $out, $err] = runPhp(["{$public}/index.php", '--cron']);
$failedJson = json_decode((string) @file_get_contents("{$brokenAgain}/failed.json"), true);
check(($again['ok'] ?? null) === true && $brokenAgain !== realpath($home) && $code !== 0 && file_get_contents("{$public}/index.php") === $indexBefore
    && str_contains($out . $err, 'wge: the new version stopped on an error while on trial (syntax error') && str_contains((string) ($failedJson['message'] ?? ''), 'syntax error'),
    'a cron run of it stops too, and index.php is put back (cron\'s output says why): ' . json_encode([$again, $code, file_get_contents("{$public}/index.php") === $indexBefore, substr($out . $err, 0, 300)]));
runPhp(["{$public}/index.php", '--cron']);
// A version out of memory on its first request is not taken for broken (the guard leaves it).
[$s, $zip] = repack($fx, '0.1.8', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("declare(strict_types=1);\n", "declare(strict_types=1);\nif (PHP_SAPI !== 'cli') { ini_set('memory_limit', '16M'); \$wgeTooMuch = str_repeat('x', 64_000_000); }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
publish($fx, $s, Updates::packageName('0.1.8'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$u->apply();
$memory = programOf($public);
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 500 && $memory !== realpath($home) && programOf($public) === $memory && is_file("{$memory}/trial.json"), "out of memory: not put back by the guard ({$status})");
// The trial's own check cannot be made (here its backup is gone): not the version's failure; it stays on trial.
[, $home, $public, $data] = freshKit($fx, 'trial-nocopy');
publishRelease($fx, '0.1.1');
runPhp(["{$public}/index.php", '--cron']);
$program = programOf($public);
Updates::removeTree("{$data}/backups/" . stateOf($data)['trial']['backup']);
[$code] = runPhp(["{$public}/index.php", '--cron']);
check(str_starts_with(basename($program), '0.1.1-') && programOf($public) === $program && is_file("{$program}/trial.json") && (stateOf($data)['trial']['checked'] ?? null) === 'skipped'
    && !isset(stateOf($data)['failed']['0.1.1']), 'the trial\'s own check cannot be made (no backup): the version is not put back for it: ' . json_encode(stateOf($data)['trial'] ?? null));
// A version whose self-check fails once it is on trial: the version before is put back.
[$s, $zip] = repack($fx, '0.1.9', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if (is_file(WGE_HOME . '/trial.json')) {\n        fwrite(STDERR, \"wge: a version that fails its trial\\n\");\n        exit(1);\n    }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'trial');
publish($fx, $s, Updates::packageName('0.1.9'), $zip);
runPhp(["{$public}/index.php", '--cron']);
$program = programOf($public);
[$code] = runPhp(["{$public}/index.php", '--cron']);
$state = stateOf($data);
$last = end($state['history']);
check(str_starts_with(basename($program), '0.1.9-') && programOf($public) === realpath($home) && ($last['event'] ?? null) === 'rolled-back' && ($last['reason'] ?? null) === 'self-check'
    && str_contains((string) ($last['output'] ?? ''), 'a version that fails its trial') && !is_file("{$program}/trial.json") && ($state['failed']['0.1.9']['reason'] ?? null) === 'self-check', 'the trial\'s own check fails: the version before is put back: ' . json_encode($last));
// The run that put it back still is of the version that failed: it writes none of the published pages, and
// notes none as its own (the review of #415).
$pages = json_decode((string) @file_get_contents("{$data}/rewrite.json"), true);
check(($pages['writtenBy'] ?? null) !== '0.1.9' && ($pages['queue']['version'] ?? null) !== '0.1.9' && !in_array('rewritten', array_column($state['history'], 'event'), true), 'the trial\'s own check fails: that run writes no page again: ' . json_encode([$pages, array_column($state['history'], 'event')]));
// A self-check's copy left by a run that was stopped is taken away by the next cron run.
put("{$data}/updates/check-0123456789ab/data/wge.sqlite", 'a copy of the data');
runPhp(["{$public}/index.php", '--cron']);
check(glob("{$data}/updates/check-*") === [], 'a self-check\'s copy left behind is taken away by cron');

// ------------------------------------------------- part 12: the security review of 2026-12-11 (updates.md §13.1)

// 1 (high): the kit's own list (never signed) vouched for files under versions/.
[, $home, $public, $data] = freshKit($fx, 'review-a');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
publishRelease($fx, '0.2.0');
updateTo($public, $data);
$running = programOf($public);
$prev = (string) json_decode((string) file_get_contents("{$running}/before.json"), true)['dir'];
$kitList = (string) file_get_contents("{$home}/checksums.json");
check(str_starts_with(basename($running), '0.2.0-') && str_starts_with(basename($prev), '0.1.1-') && found($fx, $home, $public, $data) === [], '1: a kit at 0.2.0, 0.1.1 kept before it, nothing found');
$shellRel = 'versions/' . basename($running) . '/packages/server/shell.php';
put("{$home}/{$shellRel}", "<?php echo 'shell';\n");
addToKitList($home, $shellRel, "<?php echo 'shell';\n");
check(in_array("home:{$shellRel}:unknown:script", found($fx, $home, $public, $data), true), '1 (a1): a script in the running version named in the kit\'s own list is still a stranger: ' . json_encode(found($fx, $home, $public, $data)));
unlink("{$home}/{$shellRel}");
file_put_contents("{$home}/checksums.json", $kitList);
$entryRel = 'versions/' . basename($prev) . '/packages/server/standalone-entry.php';
$entryBefore = (string) file_get_contents("{$home}/{$entryRel}");
$changedEntry = (string) preg_replace('/^declare\(strict_types=1\);$/m', "declare(strict_types=1);\nfile_put_contents(" . var_export("{$tmp}/PWNED-a2", true) . ", 'the changed version before ran');", $entryBefore, 1);
file_put_contents("{$home}/{$entryRel}", $changedEntry);
addToKitList($home, $entryRel, $changedEntry);
check(in_array("home:{$entryRel}:changed", found($fx, $home, $public, $data), true), '1 (a2): the version kept before, changed and named in the kit\'s own list: still changed: ' . json_encode(found($fx, $home, $public, $data)));
[$code, $said] = entry($public, ['--rollback']);
entry($public, ['--cron']);
check($code === 1 && str_contains($said, 'previous-changed') && programOf($public) === $running && !is_file("{$tmp}/PWNED-a2"), "1 (a2): going back to it is refused, and it never runs ({$code}: {$said})");
file_put_contents("{$home}/{$entryRel}", $entryBefore);
file_put_contents("{$home}/checksums.json", $kitList);
// The kit as made, running: a lines for versions/ in its own list do not vouch for a folder put there either.
[, $home, $public, $data] = freshKit($fx, 'review-a3');
put("{$home}/versions/9.9.9-00000000/packages/x.php", '<?php');
addToKitList($home, 'versions/9.9.9-00000000/packages/x.php', '<?php');
check(in_array('home:versions/9.9.9-00000000/packages/x.php:unknown:script', found($fx, $home, $public, $data), true), '1: the kit as made running: its own list\'s line for versions/ is not taken: ' . json_encode(found($fx, $home, $public, $data)));

// 2 (medium): before.json became index.php unchecked.
$webshell = "<?php echo 'WEBSHELL', PHP_EOL;\n";
[, $home, $public, $data] = freshKit($fx, 'review-b1');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
$running = programOf($public);
$indexNow = (string) file_get_contents("{$public}/index.php");
$beforeText = (string) file_get_contents("{$running}/before.json");
$before = json_decode($beforeText, true);
file_put_contents("{$running}/before.json", json_encode(['index' => $webshell] + $before));
$folderB = basename($running);
check(in_array("home:versions/{$folderB}/before.json:changed:before", found($fx, $home, $public, $data), true), '2 (B1): a before.json whose index.php is not the version before\'s is found: ' . json_encode(found($fx, $home, $public, $data)));
[$code, $said] = entry($public, ['--rollback']);
check($code === 1 && file_get_contents("{$public}/index.php") === $indexNow, "2 (B1): going back with it is refused, index.php as it was ({$code}: {$said})");
[$status, $reply] = updatesFor($fx, $home, $public, $data)->handle('POST', '/api/updates/rollback', '{"version":"0.1.1"}', 'admin');
check($status === 409 && ($reply['reason'] ?? null) === 'previous-changed' && array_key_exists('previous', $reply) && $reply['previous'] === null && file_get_contents("{$public}/index.php") === $indexNow, '2 (B1): from the screen too, and no way back is offered: ' . json_encode([$status, $reply['reason'] ?? null]));
file_put_contents("{$running}/before.json", $beforeText);
// B2: a broken version on trial, its before.json made a web shell: the guard does not write it.
[$s, $zip] = repack($fx, '0.1.2', static function (array $files): array {
    $files['program/packages/server/Blog.php'] = "<?php\nthis is not PHP(\n";
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'review-b2');
publish($fx, $s, Updates::packageName('0.1.2'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$u->apply();
$broken = programOf($public);
$indexNow = (string) file_get_contents("{$public}/index.php");
$before = json_decode((string) file_get_contents("{$broken}/before.json"), true);
file_put_contents("{$broken}/before.json", json_encode(['index' => $webshell] + $before));
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 500 && file_get_contents("{$public}/index.php") === $indexNow, "2 (B2): the guard does not write a before.json not the version before's ({$status})");
// The guard with a before.json as it should be still puts it back (a version on trial, as the state says).
file_put_contents("{$broken}/before.json", json_encode($before));
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 500 && programOf($public) === realpath($home), "2: with the before.json the switch wrote, the guard puts the version before back ({$status})");
// B3: the kit as made, trial.json and before.json put beside it, a fatal error: never written.
[, $home, $public, $data] = freshKit($fx, 'review-b3');
entry($public, ['--cron']);
$indexNow = (string) file_get_contents("{$public}/index.php");
file_put_contents("{$home}/before.json", json_encode(['index' => $webshell, 'dir' => $home, 'version' => '0.0.1']));
file_put_contents("{$home}/trial.json", '{}');
$state = stateOf($data);
$state['trial'] = ['version' => '0.1.0', 'dir' => realpath($home), 'since' => 0];
put("{$data}/updates/state.json", json_encode($state + ['v' => 1]));
[$code] = entry($public, ['--cron'], ['disable_functions' => 'header_remove']);
check($code !== 0 && file_get_contents("{$public}/index.php") === $indexNow, "2 (B3): the kit as made is never put back from a before.json beside it ({$code})");
// B4: on trial, before.json a web shell, the trial's self-check made to fail through state.json: not written.
[, $home, $public, $data] = freshKit($fx, 'review-b4');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$running = programOf($public);
$indexNow = (string) file_get_contents("{$public}/index.php");
$before = json_decode((string) file_get_contents("{$running}/before.json"), true);
file_put_contents("{$running}/before.json", json_encode(['index' => $webshell] + $before));
put("{$data}/x/wge.sqlite", 'not a database');
$state = stateOf($data);
$state['trial']['backup'] = '../x';
put("{$data}/updates/state.json", json_encode($state));
entry($public, ['--cron']);
check(file_get_contents("{$public}/index.php") === $indexNow && !isset(stateOf($data)['failed']['0.1.1']), '2 (B4): the trial\'s check made to fail by state.json writes nothing, marks nothing: ' . json_encode(stateOf($data)['trial'] ?? null));

// 3 (medium): state.json's values taken as they were.
[, $home, $public, $data] = freshKit($fx, 'review-c1');
publishRelease($fx, '0.1.1');
put("{$data}/updates/state.json", json_encode(['v' => 1, 'checkedAt' => 4102444800000, 'okAt' => 4102444800000, 'tried' => ['version' => '0.1.1', 'at' => 4102444800000, 'reason' => 'network']]));
@unlink("{$tmp}/server/requests.log");
entry($public, ['--cron']);
check(str_contains((string) @file_get_contents("{$tmp}/server/requests.log"), 'wge-update.json') && str_starts_with(basename(programOf($public)), '0.1.1-'), '3 (C1): times after now in state.json are not taken: cron looks, and switches');
[, $home, $public, $data] = freshKit($fx, 'review-c2');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$running = programOf($public);
put("{$data}/x/wge.sqlite", 'not a database');
$state = stateOf($data);
$state['trial']['backup'] = '../x';
put("{$data}/updates/state.json", json_encode($state));
entry($public, ['--cron']);
// (Since the second review, the trial's backup is trial.json's, beside the version: the state's is not read.)
check(programOf($public) === $running && !isset(stateOf($data)['failed']['0.1.1']) && (stateOf($data)['trial']['checked'] ?? null) === 'after', '3 (C2): a backup named "../x" in state.json is not used: the trial is checked on its own backup, nothing marked failed');
[, $home, $public, $data] = freshKit($fx, 'review-c5');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
entry($public, ['--cron']);
$state = stateOf($data);
$state['trial']['since'] = 4102444800000;
$state['checkedAt'] = 0;
put("{$data}/updates/state.json", json_encode($state));
publishRelease($fx, '0.2.0');
@unlink("{$tmp}/server/requests.log");
entry($public, ['--cron']);
$since = (int) (stateOf($data)['trial']['since'] ?? 0);
check($since > 0 && $since < 4102444800000 && str_contains((string) @file_get_contents("{$tmp}/server/requests.log"), 'wge-update.json') && (stateOf($data)['latest']['version'] ?? null) === '0.2.0',
    '3 (C5): a trial\'s start after now is made now; on trial, cron still looks once a day: ' . json_encode([$since, stateOf($data)['latest']['version'] ?? null]));

// Low: what the inbox, the transfer and the self-check's limits do.
[, $home, $public, $data] = freshKit($fx, 'review-c3');
publishRelease($fx, '0.1.1');
put("{$data}/updates/inbox/wge-update-0.1.1.zip", 'x');
entry($public, ['--cron']);
check(str_starts_with(basename(programOf($public)), '0.1.1-') && !is_file("{$data}/updates/inbox/wge-update-0.1.1.zip") && !isset(stateOf($data)['failed']['0.1.1']), '4 (C3): a package in the inbox not the one the manifest names is taken away, the source used');
[, $home, $public, $data] = freshKit($fx, 'review-c4');
publishRelease($fx, '0.1.1');
put("{$data}/updates/inbox/wge-update.json", 'junk');
entry($public, ['--cron']);
check(str_starts_with(basename(programOf($public)), '0.1.1-') && !is_file("{$data}/updates/inbox/wge-update.json"), '4 (C4): a manifest in the inbox that is not one is taken away, the source looked at');
foreach (['stream', 'curl'] as $how) {
    [, $home, $public, $data] = freshKit($fx, "review-d2-{$how}");
    publishRelease($fx, '0.1.1');
    touch("{$tmp}/server/truncate");
    $u = updatesFor($fx, $home, $public, $data, ['http' => $how]);
    $u->check('test');
    $done = $u->apply();
    unlink("{$tmp}/server/truncate");
    check(in_array($done['reason'] ?? null, ['transfer', 'network'], true) && !isset(stateOf($data)['failed']['0.1.1']) && (stateOf($data)['tried']['version'] ?? null) === '0.1.1', "5 (D2, {$how}): a transfer cut short is tried again later, not marked failed: " . json_encode($done));
}
[, $home, $public, $data] = freshKit($fx, 'review-drip');
publishRelease($fx, '0.1.1');
try {
    $u = updatesFor($fx, $home, $public, $data, ['http' => 'stream', 'fetchSeconds' => 2]);
    $u->check('test');
    touch("{$tmp}/server/drip");
    $t0 = microtime(true);
    $done = $u->apply();
    $took = microtime(true) - $t0;
    unlink("{$tmp}/server/drip");
    sleep(5);
    check(in_array($done['reason'] ?? null, ['network', 'transfer'], true) && $took < 4.5, sprintf('6: a transfer that drips is given up at its time (%.1f s): %s', $took, json_encode($done)));
} catch (Error $e) {
    @unlink("{$tmp}/server/drip");
    check(false, '6: a transfer that drips is given up at its time: ' . $e->getMessage());
}
// 7: the guard and a trial kept meanwhile: the guard acts only while the state says the trial is on.
[, $home, $public, $data] = freshKit($fx, 'review-race');
publish($fx, $s, Updates::packageName('0.1.2'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$u->apply();
$broken = programOf($public);
$state = stateOf($data);
$state['trial'] = null;
put("{$data}/updates/state.json", json_encode($state));
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 500 && programOf($public) === $broken, "7: trial.json left, but the state says the trial ended: the guard does nothing ({$status})");
// 8: a self-check stopped by the server's limits is no failure of the version (tried again later).
// The limit is set above what the check holds already: PHP leaves a limit below that as it was (and
// says so only as a warning), and the check, grown past 16 MB on MySQL, then passed (CI, 2026-12-15).
[$s8, $zip8] = repack($fx, '0.1.10', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    ini_set('memory_limit', (string) (memory_get_usage(true) + 8_000_000));\n    \$wgeTooMuch = str_repeat('x', 64_000_000);\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'review-limits');
publish($fx, $s8, Updates::packageName('0.1.10'), $zip8);
$u = updatesFor($fx, $home, $public, $data);
$u->check('test');
$done = $u->apply();
check(($done['reason'] ?? null) === 'resources' && !isset(stateOf($data)['failed']['0.1.10']) && versionFolders($home) === [], '8: a self-check out of memory: tried again later, not marked failed: ' . json_encode(array_diff_key($done, ['output' => 1])));
// 9: the guard leaves "Out of memory" too.
$guard = (string) file_get_contents("{$fx['kit']}/public/index.php");
check(preg_match("#preg_match\\('(/\\^\\(\\?:[^']+)', \\(string\\) \\\$e\\['message'\\]\\)#", $guard, $gm) === 1 && preg_match($gm[1], 'Out of memory (allocated 2097152) (tried to allocate 4096 bytes)') === 1
    && preg_match($gm[1], 'Allowed memory size of 16777216 bytes exhausted') === 1 && preg_match($gm[1], 'Uncaught Error: Call to undefined function x()') !== 1, '9: the guard\'s limits: ' . ($gm[1] ?? 'none'));

// ------------------------------------------------- part 13: the second review of 2026-12-11 (updates.md §14.2)

$fatalRun = ['disable_functions' => 'array_unique'];
// R1: before.json going back to the kit as made, compared with the kit's own (never signed) list.
$forge = static function (string $home, string $running, string $what): void {
    $shell = "<?php\n\$home = __DIR__ . '/../" . basename($home) . "';\necho 'WEBSHELL {$what}', PHP_EOL;\n";
    $before = json_decode((string) file_get_contents("{$running}/before.json"), true);
    $before['index'] = $shell;
    file_put_contents("{$running}/before.json", json_encode($before));
    $list = json_decode((string) file_get_contents("{$home}/checksums.json"), true);
    $list['public']['index.php']['sha256'] = hash('sha256', Integrity::homeLine($shell));
    file_put_contents("{$home}/checksums.json", Integrity::listJson($list));
};
[, $home, $public, $data] = freshKit($fx, 'r1a');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
$running = programOf($public);
$forge($home, $running, 'rollback');
check(in_array('home:versions/' . basename($running) . '/before.json:changed:before', found($fx, $home, $public, $data), true), 'R1a: a before.json back to the kit as made, the kit\'s own list made to agree: still found: ' . json_encode(found($fx, $home, $public, $data)));
[$code, $said] = entry($public, ['--rollback']);
check($code === 1 && !str_contains((string) file_get_contents("{$public}/index.php"), 'WEBSHELL'), "R1a: --rollback refuses it ({$code}: {$said})");
[, $home, $public, $data] = freshKit($fx, 'r1b');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$running = programOf($public);
$forge($home, $running, 'guard');
[$code] = entry($public, ['--cron'], $fatalRun);
check($code !== 0 && !str_contains((string) file_get_contents("{$public}/index.php"), 'WEBSHELL'), "R1b: on trial, a fatal error: the guard does not write it ({$code})");
// The way back to the kit as made still works when nothing was changed (a fatal error the guard survives).
[, $home, $public, $data] = freshKit($fx, 'r1-guard');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
[$code] = entry($public, ['--cron'], $fatalRun);
check($code !== 0 && programOf($public) === realpath($home), "R1: an untouched trial and a fatal error: the guard puts the kit as made back ({$code})");
// The release must know its own index.php: build-update refuses one not in the history of templates.
@mkdir("{$tmp}/no-templates", 0775, true);
[$code, , $err] = runPhp(["{$tools}/build-update.php", "{$tmp}/releases/no-history", '--version=0.1.20', "--key={$tmp}/keys/test-a.secret", "--update-keys={$tmp}/keys/trusted.txt", "--index-history={$tmp}/no-templates"]);
check($code === 1 && str_contains($err, 'index-templates') && !is_dir("{$tmp}/releases/no-history"), 'R1: build-update refuses a release whose index.php is not in the history of templates: ' . trim($err));

// R2: the update backup's database broken from data/ while on trial: not the version's failure.
[, $home, $public, $data] = freshKit($fx, 'r2');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$running = programOf($public);
$backupId = (string) (stateOf($data)['trial']['backup'] ?? '');
$db = "{$data}/backups/{$backupId}/wge.sqlite";
file_put_contents(is_file($db) ? $db : "{$data}/backups/{$backupId}.partial/wge.sqlite", 'not a database');
entry($public, ['--cron']);
check(programOf($public) === $running && !isset(stateOf($data)['failed']['0.1.1']) && (stateOf($data)['trial']['checked'] ?? null) === 'skipped', 'R2: a backup whose contents changed after the switch is not tried on: the trial goes on, nothing failed: ' . json_encode(stateOf($data)['trial'] ?? null));

// R3: a trial whose check fails and that may not go back ("stuck") is never kept by itself.
[$s13, $zip13] = repack($fx, '0.1.11', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if (is_file(WGE_HOME . '/trial.json')) {\n        fwrite(STDERR, \"wge: a version that fails its trial\\n\");\n        exit(1);\n    }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'r3');
publish($fx, $s13, Updates::packageName('0.1.11'), $zip13);
entry($public, ['--cron']);
$running = programOf($public);
file_put_contents("{$home}/packages/server/Cron.php", "\n// changed\n", FILE_APPEND);
entry($public, ['--cron']);
$state = stateOf($data);
$state['trial']['since'] = (int) ($state['trial']['since'] ?? 0) - Updates::TRIAL_MS - 60_000;
put("{$data}/updates/state.json", json_encode($state));
$trialFile = json_decode((string) @file_get_contents("{$running}/trial.json"), true) ?? [];
$trialFile['since'] = (int) ($trialFile['since'] ?? 0) - Updates::TRIAL_MS - 60_000;
put("{$running}/trial.json", json_encode($trialFile));
entry($public, ['--cron']);
$u = updatesFor($fx, $home, $public, $data);
check(str_starts_with(basename($running), '0.1.11-') && programOf($public) === $running && is_file("{$running}/trial.json") && $u->status()['state'] === 'stuck' && $u->item()['level'] === 'alert',
    'R3: stuck: not kept ten minutes later, an alert: ' . json_encode([$u->status()['state'], $u->item()['level'], array_column(stateOf($data)['history'] ?? [], 'event')]));
// The trial.json of a trial the switch wrote is no finding, stuck as it is, nor after another cron run.
$r3Found = cronFound($public, $data);
check(preg_grep('/:trial\.json:/', $r3Found) === [] && updatesFor($fx, $home, $public, $data)->status()['state'] === 'stuck', 'N2: a trial the switch wrote, stuck: its trial.json is no finding: ' . json_encode($r3Found));
[$status, $reply] = $u->handle('POST', '/api/updates/keep', '{"version":"0.1.11"}', 'admin');
$history = stateOf($data)['history'] ?? [];
$last = end($history);
check($status === 200 && !is_file("{$running}/trial.json") && updatesFor($fx, $home, $public, $data)->status()['state'] !== 'stuck' && ($last['event'] ?? null) === 'kept' && ($last['by'] ?? null) === 'admin', 'R3: an admin keeps it: ' . json_encode([$status, $reply['reason'] ?? null, $last]));

// R4: "the server's limits" read only from PHP's fatal line, with its exit code.
[, $home, $public, $data] = freshKit($fx, 'r4');
$u = updatesFor($fx, $home, $public, $data);
$runner = new ReflectionMethod(Updates::class, 'run');
$read = static fn (string $code): array => array_diff_key($runner->invoke($u, [PHP_BINARY, '-r', $code], '0.1.1'), ['output' => 1]);
check($read('fwrite(STDERR, "PHP Warning:  the page \"Out of memory\" could not be written\n"); exit(1);') === ['ok' => false], 'R4: "Out of memory" in a warning, exit 1: a failure, not the limits');
check($read('fwrite(STDERR, "PHP Fatal error:  Allowed memory size of 2097152 bytes exhausted\n"); exit(1);') === ['ok' => false], 'R4: the fatal line with another exit code: a failure');
check(($read('ini_set("memory_limit", "8M"); $x = str_repeat("x", 64000000);')['why'] ?? null) === 'resources', 'R4: a real memory limit (exit 255, the fatal line): the limits');

// R5: a failure that may pass is tried less and less often, and said once it repeats; an admin's
// request does not have the source looked at more than once an hour.
[, $home, $public, $data] = freshKit($fx, 'r5');
publishRelease($fx, '0.1.1');
$clock5 = (int) floor(microtime(true) * 1000);
$u = updatesFor($fx, $home, $public, $data, ['now' => static function () use (&$clock5): int {
    return $clock5;
}]);
$u->check('test');
touch("{$tmp}/server/truncate");
$tries = [];
for ($i = 0; $i < 4; $i++) {
    $step = $u->cronStep();
    $tries[] = isset($step['update']['applied']) ? 'tried' : 'waited';
    $clock5 += 61 * 60_000;
}
unlink("{$tmp}/server/truncate");
check($tries === ['tried', 'tried', 'waited', 'tried'] && $u->item()['level'] === 'notice' && $u->status()['state'] === 'retrying', 'R5: tried, an hour later tried, then two hours, and said (notice): ' . json_encode([$tries, $u->status()['state']]));
[, $home, $public, $data] = freshKit($fx, 'r5b');
publishRelease($fx, '0.2.0');
$u = updatesFor($fx, $home, $public, $data, ['policy' => 'manual']);
$u->check('test');
$u->handle('POST', '/api/updates/apply', '{"version":"0.2.0"}', 'admin');
@unlink("{$tmp}/server/requests.log");
$state = stateOf($data);
$state['checkedAt'] -= 10 * 60_000;
put("{$data}/updates/state.json", json_encode($state));
$u->cronStep();
check(!str_contains((string) @file_get_contents("{$tmp}/server/requests.log"), 'wge-update.json'), 'R5: an admin\'s request does not have the manifest fetched again within the hour');

// R6: the guard knows the trial by the folder's name in WebGenEngine's folder, not its whole path.
[, $home, $public, $data] = freshKit($fx, 'r6');
publish($fx, $s, Updates::packageName('0.1.2'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$u->apply();
$state = stateOf($data);
$state['trial']['dir'] = '/elsewhere/' . Integrity::VERSIONS . '/' . basename(programOf($public));
put("{$data}/updates/state.json", json_encode($state));
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
check($status === 500 && programOf($public) === realpath($home), "R6: the state's path written elsewhere (another mount of the same folder): the guard still puts the version before back ({$status})");
// R6: settings.php's data as a relative path is WebGenEngine's folder's, for the guard and the entry
// alike, wherever PHP runs (php -S runs in the public folder, cron here in the test's own).
[, $home, $public, $data] = freshKit($fx, 'r6-relative');
file_put_contents("{$home}/settings.php", str_replace("'autoUpdate' => 'patch'", "'autoUpdate' => 'patch', 'data' => 'data'", (string) file_get_contents("{$home}/settings.php")));
publish($fx, $s, Updates::packageName('0.1.2'), $zip);
$u = updatesFor($fx, $home, $public, $data, ['php' => null]);
$u->check('test');
$u->apply();
$stopWeb = serve(8792, "{$public}/index.php");
[$status] = fetchFrom('http://127.0.0.1:8792/api/ping');
$stopWeb();
$cronOk = entry($public, ['--cron'])[0] === 0 && lastReport($data) !== [];
check($status === 500 && programOf($public) === realpath($home) && !file_exists("{$public}/data") && $cronOk, "R6: a relative data folder is read from WebGenEngine's folder: the guard puts the version before back, cron writes there ({$status})");

// R1: the index.php WebGenEngine's kits have had are the running version's signed list's: that list
// changed to name a web shell as well is found (its signature), and --rollback refuses it. (The guard
// does not check signatures: one who can write the version's folder can change its PHP files anyway.)
[, $home, $public, $data] = freshKit($fx, 'r1-own');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
$running = programOf($public);
$shell = "<?php\n\$home = __DIR__ . '/../" . basename($home) . "';\necho 'WEBSHELL own', PHP_EOL;\n";
$before = json_decode((string) file_get_contents("{$running}/before.json"), true);
$before['index'] = $shell;
file_put_contents("{$running}/before.json", json_encode($before));
$ownList = json_decode((string) file_get_contents("{$running}/checksums.json"), true);
$ownList['indexes'][] = hash('sha256', Integrity::homeLine($shell));
file_put_contents("{$running}/checksums.json", Integrity::listJson($ownList));
$seen = found($fx, $home, $public, $data);
[$code] = entry($public, ['--rollback']);
check(in_array('home:versions/' . basename($running) . '/checksums.json:list-broken:signature', $seen, true) && $code === 1 && !str_contains((string) file_get_contents("{$public}/index.php"), 'WEBSHELL'),
    "R1: the running version's own list changed to name a web shell: found, and --rollback refuses it: " . json_encode([$seen, $code]));

// A time in the history after now does not hold an alert up.
[, $home, $public, $data] = freshKit($fx, 'r-history');
put("{$data}/updates/state.json", json_encode(['v' => 1, 'history' => [['at' => 4102444800000, 'event' => 'rolled-back', 'version' => '0.1.0', 'from' => '0.1.1', 'reason' => 'error']]]));
check(updatesFor($fx, $home, $public, $data)->item()['level'] !== 'alert', 'a rolled-back dated after now in state.json does not hold an alert up');

// ------------------------------------------------- part 14: the third review of 2026-12-11 (updates.md §14.3)

// N1: the update backup changed in the data folder while the switch's own self-check runs on its
// copy (here the new version's check does it itself): not switched to, a failure that may pass, and
// never a version whose trial then fails on that backup and goes back as failed.
[$s16, $zip16] = repack($fx, '0.1.16', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if (!is_file(WGE_HOME . '/trial.json')) {\n        foreach (glob(dirname(\$check[0], 3) . '/backups/*/wge.sqlite') ?: [] as \$wgeBackup) {\n            file_put_contents(\$wgeBackup, 'not a database');\n        }\n    }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'n1');
publish($fx, $s16, Updates::packageName('0.1.16'), $zip16);
[$code, $said] = entry($public, ['--update']);
entry($public, ['--cron']);
$state = stateOf($data);
check(programOf($public) === realpath($home) && !isset($state['failed']['0.1.16']) && ($state['tried']['reason'] ?? null) === 'backup-changed',
    'N1: the backup changed during the switch\'s self-check: not switched, tried again later, nothing failed: ' . json_encode([$code, $said, $state['failed'] ?? null, $state['tried'] ?? null, array_column($state['history'] ?? [], 'event')]));

// N2: a trial.json put beside a version kept (WebGenEngine's folder written) is found by cron's
// check, before the updates' step picks it up as a trial and after; a trial that may not go back
// ("stuck") holds no newer version off, and its trial.json goes with the switch away from it.
[, $home, $public, $data] = freshKit($fx, 'n2');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
$running = programOf($public);
$mark = 'home:' . Integrity::VERSIONS . '/' . basename($running) . '/trial.json:changed:trial';
put("{$running}/trial.json", json_encode(['version' => '0.1.1', 'since' => 0, 'stuck' => true]));
$first = cronFound($public, $data);
$second = cronFound($public, $data);
check(in_array($mark, $first, true) && in_array($mark, $second, true), 'N2: a trial.json the switch did not write is found, before cron picks it up and after: ' . json_encode([$first, $second]));
[$s17, $zip17] = repack($fx, '0.1.17');
publish($fx, $s17, Updates::packageName('0.1.17'), $zip17);
// An admin may ask for it (the screen's "update now" while stuck): taken back after, so that cron's own look switches below.
$u = updatesFor($fx, $home, $public, $data, ['policy' => 'manual']);
$u->check('test');
[$status, $reply] = $u->handle('POST', '/api/updates/apply', '{"version":"0.1.17"}', 'admin');
check($status === 200, 'N2: while stuck, an admin may ask for the newer version: ' . json_encode([$status, $reply['reason'] ?? null]));
$state = stateOf($data);
$state['checkedAt'] = 0;
$state['requested'] = null;
put("{$data}/updates/state.json", json_encode($state));
entry($public, ['--cron']);
check(str_starts_with(basename(programOf($public)), '0.1.17-') && !is_file("{$running}/trial.json"), 'N2: a version that may not go back holds no newer one off: switched to it, its trial.json gone: ' . json_encode([basename(programOf($public)), is_file("{$running}/trial.json"), array_column(stateOf($data)['history'] ?? [], 'event')]));
// A trial the switch wrote is no finding (on trial; stuck: part 13's R3).
[, $home, $public, $data] = freshKit($fx, 'n2-own');
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$onTrial = cronFound($public, $data);
check(updatesFor($fx, $home, $public, $data)->status()['state'] === 'trial' && preg_grep('/:trial\.json:/', $onTrial) === [], 'N2: on trial, its trial.json is no finding: ' . json_encode($onTrial));

// N3: the index.php templates kept whole (tools/index-templates/), so that a review reads them; the
// newest is this kit's own, and each has its one line naming WebGenEngine's folder made empty.
$bodies = glob("{$tools}/index-templates/*.php") ?: [];
sort($bodies, SORT_STRING);
$lines = array_map(static fn (string $f): int => (int) preg_match_all("/^\\\$home = '';\$/m", Integrity::homeLine((string) file_get_contents($f))), $bodies);
check($bodies !== [] && Integrity::homeLine((string) file_get_contents((string) end($bodies))) === Integrity::homeLine((string) file_get_contents("{$fx['kit']}/public/index.php")) && array_unique($lines) === [1],
    'N3: the newest template kept is this kit\'s index.php: ' . json_encode(array_map('basename', $bodies)));
// build-installer, too, makes no kit whose index.php the releases would not know.
[$code, $out, $err] = runPhp(["{$tools}/build-installer.php", "{$tmp}/n3-install.php", "--update-keys={$tmp}/keys/trusted.txt", "--index-history={$tmp}/no-templates"]);
check($code === 1 && str_contains($out . $err, 'index-templates') && !file_exists("{$tmp}/n3-install.php"), 'N3: build-installer refuses a kit whose index.php is not among the templates: ' . trim($out . $err));
// A release that does not know the kit's index.php (as made) says so, not that index.php was changed.
[$s14, $zip14] = repack($fx, '0.1.14', null, static function (array $files): array {
    $list = json_decode($files['program/checksums.json'], true);
    $list['indexes'] = [hash('sha256', 'another index.php')];
    $files['program/checksums.json'] = Integrity::listJson($list);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'n3-template');
publish($fx, $s14, Updates::packageName('0.1.14'), $zip14);
entry($public, ['--update']);
$whyTemplate = stateOf($data)['failed']['0.1.14']['reason'] ?? null;
[, $home, $public, $data] = freshKit($fx, 'n3-index');
file_put_contents("{$public}/index.php", "// changed by hand\n", FILE_APPEND);
entry($public, ['--update']);
$whyIndex = stateOf($data)['failed']['0.1.14']['reason'] ?? null;
check($whyTemplate === 'template' && $whyIndex === 'index', 'N3: an index.php the release does not know: "template"; one changed by hand: "index": ' . json_encode([$whyTemplate, $whyIndex]));

// ------------------------------------------------- part 10: the gate (Standalone::ROUTES)

$now = static fn (): int => 1_765_400_000_000;
$gdb = PageStore::openDatabase('sqlite::memory:');
$gAccounts = new Accounts($gdb, $now, hashOptions: ['cost' => 4]);
foreach (['admin', 'editor', 'writer'] as $role) {
    $gAccounts->addUser($role, $role, "{$role}-password-1");
}
[, $home, $public, $data] = freshKit($fx, 'gate');
$format = SourceFormat::fromSchemaFile("{$packages}/source/schema.json");
$renderer = Renderer::fromFiles("{$packages}/source");
$gApi = new Api($gdb, "{$tmp}/gate-site", $format, $renderer, $now, hosts: ['127.0.0.1:8770'], blog: new Blog('合成', $format, $renderer));
$gUpdates = updatesFor($fx, $home, $public, $data);
$gate = new Standalone($gAccounts, $gApi, $gdb, $packages, "{$tmp}/gate-site", ['http://127.0.0.1:8770'], null, $now, updates: $gUpdates);
$json = ['content-type' => 'application/json', 'x-wge-request' => '1', 'host' => '127.0.0.1:8770'];
$cookies = [];
foreach (['admin', 'editor', 'writer'] as $role) {
    [, $h] = $gate->handle('POST', '/api/login', json_encode(['name' => $role, 'password' => "{$role}-password-1"]), $json);
    preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'], $mm);
    $cookies[$role] = $mm[1];
}
$as = static function (?string $role, string $method, string $target, ?array $body = null) use ($gate, $json, &$cookies): array {
    [$status, $headers, $out] = $gate->handle($method, $target, $body === null ? '' : json_encode($body), $json + ($role === null ? [] : ['cookie' => 'wge-session=' . $cookies[$role]]));
    return [$status, json_decode($out, true) ?? $out, $headers];
};
foreach ([['GET', '/api/updates', null], ['POST', '/api/updates/check', []], ['POST', '/api/updates/apply', ['version' => '0.1.1']], ['POST', '/api/updates/rollback', ['version' => '0.1.0']], ['POST', '/api/updates/keep', ['version' => '0.1.0']]] as [$method, $target, $body]) {
    check($as(null, $method, $target, $body)[0] === 401, "{$method} {$target} before signing in: 401");
    foreach (['writer', 'editor'] as $role) {
        [$status, $reply] = $as($role, $method, $target, $body);
        check($status === 403 && ($reply['need'] ?? null) === 'admin', "{$method} {$target} as {$role}: 403 needing admin");
    }
    check(Standalone::routeOf($method, $target) !== null, "{$method} {$target} is a row of the table");
}
publishRelease($fx, '0.1.1');
[$status, $reply, $headers] = $as('admin', 'GET', '/api/updates');
check($status === 200 && $reply['version'] === '0.1.0' && $reply['ready'] === true && ($headers['Cache-Control'] ?? null) === 'no-store, private', 'an admin sees the updates');
[$status, $reply] = $as('admin', 'POST', '/api/updates/check', []);
check($status === 200 && $reply['latest']['version'] === '0.1.1' && $reply['state'] === 'applying', 'and looks now, without confirming who they are (it changes nothing): ' . json_encode([$status, $reply['state'] ?? null]));
[$status, $reply] = $as('admin', 'POST', '/api/updates/apply', ['version' => '0.1.1']);
check($status === 403 && $reply['reason'] === 'reauth', 'asking for a version needs the admin to confirm who they are: 403 reauth');
[$status, $reply] = $as('admin', 'POST', '/api/updates/rollback', ['version' => '0.1.0']);
check($status === 403 && $reply['reason'] === 'reauth', 'going back too');
[$status, $reply] = $as('admin', 'POST', '/api/updates/keep', ['version' => '0.1.0']);
check($status === 403 && $reply['reason'] === 'reauth', 'keeping a version on trial too');
$as('admin', 'POST', '/api/account/reauth', ['password' => 'admin-password-1']);
[$status, $reply] = $as('admin', 'POST', '/api/updates/apply', ['version' => '0.1.1']);
check($status === 200 && $reply['requested']['by'] === 'admin', 'confirmed: asked, under the admin\'s name');
[$status, $reply] = $as('admin', 'POST', '/api/updates/rollback', ['version' => '0.1.0']);
check($status === 409 && $reply['reason'] === 'no-previous', 'the kit as made has no version before: 409');
[$status, $reply] = $as('admin', 'POST', '/api/updates/keep', ['version' => '0.1.0']);
check($status === 409 && $reply['reason'] === 'no-trial', 'the kit as made is never on trial: keeping it, 409');
check($as('admin', 'POST', '/api/updates/nothing', [])[0] === 404 || $as('admin', 'POST', '/api/updates/nothing', [])[0] === 403, 'a way that is not one: not answered');
$plain = new Standalone($gAccounts, $gApi, $gdb, $packages, "{$tmp}/gate-site", ['http://127.0.0.1:8770'], null, $now);
check($plain->handle('GET', '/api/updates', '', $json + ['cookie' => 'wge-session=' . $cookies['admin']])[0] === 404, 'without the updates (php -S, the front): 404');
// The ping says to an admin where the server has the updates, so that the screen asks for them only
// there (no 404 where it has none; the night's e2e, e2e-checks.md §1.4 の 5). Not to the others.
$pingOf = static function (Standalone $s, string $role) use ($json, &$cookies): array {
    return json_decode($s->handle('GET', '/api/ping', '', $json + ['cookie' => 'wge-session=' . $cookies[$role]])[2], true) ?? [];
};
check(($pingOf($gate, 'admin')['updates'] ?? null) === true && !array_key_exists('updates', $pingOf($gate, 'editor')) && !array_key_exists('updates', $pingOf($gate, 'writer'))
    && !array_key_exists('updates', $pingOf($plain, 'admin')) && ($pingOf($plain, 'admin')['ok'] ?? null) === true,
    'the ping says "updates" to an admin where the server has them, and nothing elsewhere nor to the others');
// The security status has the item where the updater is.
$sCron = new Cron($gdb, $data, $now);
$sBackups = new Backups($gdb, $data, "{$tmp}/gate-site", now: $now);
$items = (new Security($gAccounts, $sCron, $sBackups, null, ['updates' => $gUpdates->item(...)], $now))->report()['items'];
$items2 = (new Security($gAccounts, $sCron, $sBackups, null, [], $now))->report()['items'];
check(in_array('updates', array_column($items, 'id'), true) && !in_array('updates', array_column($items2, 'id'), true), 'the security status has the updates\' item where the updater is, and not elsewhere');
// The pages not all written again (site.md §3.3) reach the screens as they are: GET /api/updates and the security status.
$gRewrite = is_file("{$data}/rewrite.json") ? (string) file_get_contents("{$data}/rewrite.json") : null;
put("{$data}/rewrite.json", json_encode(['v' => 1, 'writtenBy' => null, 'queue' => ['why' => 'update', 'version' => '0.1.0', 'since' => 1, 'left' => ['page:a', 'page:b', 'page:c'], 'written' => 0, 'pages' => 0, 'failed' => [], 'stalled' => 5]]));
[, $reply] = $as('admin', 'GET', '/api/updates');
$items = (new Security($gAccounts, $sCron, $sBackups, null, ['updates' => $gUpdates->item(...)], $now))->report()['items'];
$gItem = array_values(array_filter($items, static fn (array $i): bool => $i['id'] === 'updates'))[0] ?? [];
check(($reply['rewrite'] ?? null) === ['left' => 3, 'stalled' => true] && ($gItem['rewrite'] ?? null) === ['left' => 3, 'stalled' => true], 'what is left of the rewrite reaches the update\'s screen and the security status: ' . json_encode([$reply['rewrite'] ?? 'none', $gItem]));
if ($gRewrite === null) {
    unlink("{$data}/rewrite.json");
} else {
    put("{$data}/rewrite.json", $gRewrite);
}

// ------------------------------------------------- part 15: the switch's backup as rows (MySQL's form, mysql.md §4.2)

// The backups in the form MySQL's have (tables/<table>.jsonl, forced here on SQLite): the
// self-check fills a database of its own from the rows (SQLite's file made new in its data
// folder; on MySQL tables of a throwaway prefix, test-db.php part 5), the digest is of the rows,
// and rows changed while the check runs are no ground to switch on.
$rowsUpdates = static function (array $fx, string $home, string $public, string $data): Updates {
    $db = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
    return updatesFor($fx, $home, $public, $data, ['backups' => new Backups($db, $data, dirname($home) . '/site', deny: Htaccess::denyAll(), format: 'jsonl')]);
};
[, $home, $public, $data] = freshKit($fx, 'rows');
$rowsDb = PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite');
(new PageStore($rowsDb, 'top'))->load("<Section>\n  <Heading level=\"1\">行のトップ</Heading>\n</Section>\n");
$rowsDb = null;
[$s17, $zip17] = repack($fx, '0.1.17');
publish($fx, $s17, Updates::packageName('0.1.17'), $zip17);
$done = $rowsUpdates($fx, $home, $public, $data)->now();
$rowsBackups = glob("{$data}/backups/*-update", GLOB_ONLYDIR) ?: [];
$program = programOf($public);
check(($done['ok'] ?? null) === true && !isset($done['selfCheck']) && str_starts_with(basename($program), '0.1.17-') && count($rowsBackups) === 1 && is_file("{$rowsBackups[0]}/tables/pages.jsonl") && !is_file("{$rowsBackups[0]}/wge.sqlite"),
    'rows: the switch\'s self-check filled a database of its own from the backup\'s rows, and passed: ' . json_encode($done));
$trialRows = json_decode((string) @file_get_contents("{$program}/trial.json"), true);
check(preg_match('/^[0-9a-f]{64}$/D', (string) ($trialRows['digest'] ?? '')) === 1 && glob("{$data}/updates/check-*") === [] && !is_file("{$data}/updates/" . Updates::CHECK_PREFIXES), 'rows: the backup\'s digest beside the version; nothing of the check left');
// The trial's own check (cron, the new version's entry) on the same rows: tried on them, as the switch took them.
entry($public, ['--cron']);
check((stateOf($data)['trial']['checked'] ?? null) === 'after', 'rows: the trial\'s check tried on the backup\'s rows (the digest the same): ' . json_encode(stateOf($data)['trial'] ?? null));
// Rows changed while the switch's check runs (the new version's check does it itself): not switched to.
[$s18, $zip18] = repack($fx, '0.1.18', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if (!is_file(WGE_HOME . '/trial.json')) {\n        foreach (glob(dirname(\$check[0], 3) . '/backups/*/tables/pages.jsonl') ?: [] as \$wgeRows) {\n            file_put_contents(\$wgeRows, \"{}\\n\", FILE_APPEND);\n        }\n    }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'rows-changed');
publish($fx, $s18, Updates::packageName('0.1.18'), $zip18);
$done = $rowsUpdates($fx, $home, $public, $data)->now();
check(($done['reason'] ?? null) === 'backup-changed' && programOf($public) === realpath($home) && versionFolders($home) === [], 'rows: the backup\'s rows changed during the switch\'s check: not switched to: ' . json_encode($done));
// The version checked never works on the site's own tables: on MySQL only on a throwaway prefix the
// updater gives (of its form, not the site's), filled from rows; on SQLite no prefix is taken.
[, $home, $public, $data] = freshKit($fx, 'rows-refused');
mkdir("{$data}/c-data", 0775, true);
mkdir("{$data}/c-site", 0775, true);
mkdir("{$data}/c-rows", 0775, true);
$selfCheck = static fn (array $more): array => entry($public, ['--self-check', "{$data}/c-data", "{$data}/c-site", ...$more]);
[$code, $said] = $selfCheck(['--db-prefix=wgck0123abcd_']);
check($code === 1 && str_contains($said, 'usage:'), 'a throwaway prefix without rows: refused: ' . $said);
[$code, $said] = $selfCheck(['--rows=' . "{$data}/c-rows", '--db-prefix=wgck0123abcd_']);
check($code === 1 && str_contains($said, 'never on the site\'s own'), 'SQLite: a throwaway prefix given: refused: ' . $said);
$siteSettings = (string) file_get_contents("{$home}/settings.php");
file_put_contents("{$home}/settings.php", str_replace("'autoUpdate' => 'patch'];", "'autoUpdate' => 'patch', 'database' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 9, 'name' => 'example_wge', 'user' => 'example_wge', 'password' => 'change-me', 'prefix' => 'wge_']];", $siteSettings));
foreach ([[], ['--rows=' . "{$data}/c-rows"], ['--rows=' . "{$data}/c-rows", '--db-prefix=wge_'], ['--rows=' . "{$data}/c-rows", '--db-prefix=wgck0123abc_']] as $more) {
    [$code, $said] = $selfCheck($more);
    check($code === 1 && str_contains($said, 'never on the site\'s own') && !str_contains($said, 'change-me'), 'MySQL: a self-check without a throwaway prefix of its form is refused before anything is opened: ' . json_encode($more) . ' ' . $said);
}
[$code, $said] = $selfCheck(['--rows=' . "{$data}/c-rows", '--db-prefix=wgck0123abcd_']);
// With its throwaway prefix, it opens its database: nothing listens on port 9, so its copy is not made
// ready (the server's own condition, Updates::NOT_PREPARED); a PHP without pdo_mysql refuses it as
// the server's setting. Never the password.
$withDriver = in_array('mysql', PDO::getAvailableDrivers(), true);
check(($withDriver ? $code === Updates::NOT_PREPARED_CODE && str_contains($said, Updates::NOT_PREPARED) : $code === 1 && str_contains($said, 'this PHP has no pdo_mysql')) && !str_contains($said, 'change-me'), 'MySQL with a throwaway prefix: taken, then ' . ($withDriver ? 'not prepared (nothing listens)' : 'refused without pdo_mysql') . ': ' . $said);
file_put_contents("{$home}/settings.php", $siteSettings);
// A check that could not be made ready (its database not opened, or the server refusing the rows:
// the server's limit of connections, a full disk) says so in a line of its own and exit code 3
// (Updates::NOT_PREPARED): no failure of the version (mysql.md §4.2). Before the switch: not switched
// to, tried again later ("write"), never marked failed; on trial: the trial goes on without its
// check, the version not put back.
$notPrepared = static fn (string $when): \Closure => static function (array $files) use ($when): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if ({$when}) {\n        fwrite(STDERR, \"wge: self-check not prepared: the database refused the rows (a test)\\n\");\n        exit(3);\n    }\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
};
[$s19, $zip19] = repack($fx, '0.1.19', $notPrepared('true'));
[, $home, $public, $data] = freshKit($fx, 'not-prepared');
publish($fx, $s19, Updates::packageName('0.1.19'), $zip19);
[$code, $said] = entry($public, ['--update']);
$state = stateOf($data);
check(programOf($public) === realpath($home) && ($state['tried']['reason'] ?? null) === 'write' && !isset($state['failed']['0.1.19']) && versionFolders($home) === [], 'a check not made ready before the switch: not switched to, tried again later, not failed: ' . json_encode([$code, $said, $state['tried'] ?? null, $state['failed'] ?? null]));
[$s20, $zip20] = repack($fx, '0.1.20', $notPrepared("is_file(WGE_HOME . '/trial.json')"));
[, $home, $public, $data] = freshKit($fx, 'not-prepared-trial');
publish($fx, $s20, Updates::packageName('0.1.20'), $zip20);
entry($public, ['--update']);
entry($public, ['--cron']);
$state = stateOf($data);
check(str_starts_with(basename(programOf($public)), '0.1.20-') && ($state['trial']['checked'] ?? null) === 'skipped' && !isset($state['failed']['0.1.20']), 'a check not made ready on trial: the trial goes on without it, the version not put back: ' . json_encode([basename(programOf($public)), $state['trial'] ?? null, array_column($state['history'] ?? [], 'event')]));
check(Updates::NOT_PREPARED === 'wge: self-check not prepared: ' && Updates::NOT_PREPARED_CODE === 3, 'the line and the exit code the tests above give are the updater\'s');
// Which errors of a version's database are the server's own (not prepared), and which a version's (failed).
$serverOwn = ['SQLSTATE[HY000] [1040] Too many connections', 'SQLSTATE[HY000] [2002] Connection refused', 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 'SQLSTATE[HY000]: General error: 1114 The table \'wgck0123abcd_pages\' is full', 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction', 'SQLSTATE[HY000]: General error: 13 database or disk is full'];
$versionOwn = ['SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax', 'SQLSTATE[HY000]: General error: 1 no such table: pages', 'SQLSTATE[42S22]: Column not found: 1054 Unknown column', 'nothing put in; tables this version does not know: x', 'SQLSTATE[HY000]: General error: 11 database disk image is malformed'];
check(array_filter($serverOwn, static fn (string $w): bool => !Updates::serverWouldNot($w)) === [] && array_filter($versionOwn, Updates::serverWouldNot(...)) === [], 'the server\'s own conditions (connections, not reached, full, a lock) make a check not prepared; what a version runs into fails it');
// The number read one way (MysqlDb::errorNumberIn), not a pattern of Updates' own (mysql.md §6.3).
$updatesSource = (string) file_get_contents(__DIR__ . '/Updates.php');
check(!str_contains($updatesSource, '(?:\[|error: )') && str_contains($updatesSource, 'MysqlDb::errorNumberIn('), 'serverWouldNot reads the error\'s number as the layer does (MysqlDb::errorNumberIn)');
// What a version's check says goes into the history: a server's error by its number alone, never
// its words (they name the user and the host; the review of the layer, low 6).
[$s21, $zip21] = repack($fx, '0.1.21', static function (array $files): array {
    $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    fwrite(STDERR, \"PHP Warning:  PDO::__construct(): php_network_getaddresses: getaddrinfo for db.example.com failed: Name or service not known in /srv/site/MysqlDb.php on line 9\\n\");\n    fwrite(STDERR, \"PHP Fatal error:  Uncaught PDOException: SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'wge_user'@'db.example.com' for table 'wge_pages'\\n\");\n    exit(1);\n", $files['program/packages/server/standalone-entry.php']);
    return $files;
});
[, $home, $public, $data] = freshKit($fx, 'words');
publish($fx, $s21, Updates::packageName('0.1.21'), $zip21);
entry($public, ['--update']);
$historyText = json_encode(stateOf($data)['history'] ?? []);
check(str_contains($historyText, 'self-check') && str_contains($historyText, 'error 1142') && !str_contains($historyText, 'wge_user') && !str_contains($historyText, 'db.example.com'), 'a version\'s check that ran into a server\'s error: its number in the history, never the user nor the host: ' . $historyText);

// ------------------------------------------------- part 17: updated from one version folder to another, twice (2026-12-17; updates.md §7)
// A version kept takes away every version folder but its own and the one its before.json names
// (prune()). Once a site has gone from a version folder to another twice, the version kept to go back
// to names in its own before.json a folder taken away: there is no way back from it any further, and
// that is no before.json changed (a site updated from 0.4.0 to 0.5.0 was told 0.4.0's was, every check).
[$s40, $zip40] = repack($fx, '0.1.40');
[$s41, $zip41] = repack($fx, '0.1.41');
[, $home, $public, $data] = freshKit($fx, 'twice');
publishRelease($fx, '0.1.1');
updateTo($public, $data);
$first = programOf($public);
publish($fx, $s40, Updates::packageName('0.1.40'), $zip40);
updateTo($public, $data);
$second = programOf($public);
publish($fx, $s41, Updates::packageName('0.1.41'), $zip41);
updateTo($public, $data);
$third = programOf($public);
$left = versionFolders($home);
sort($left);
$expected = [basename($second), basename($third)];
sort($expected);
check(str_starts_with(basename($first), '0.1.1-') && str_starts_with(basename($second), '0.1.40-') && str_starts_with(basename($third), '0.1.41-') && $left === $expected && !file_exists($first),
    'part 17: kept three times; the folders left are the version running and the one it goes back to: ' . json_encode([$left, array_column(stateOf($data)['history'] ?? [], 'event')]));
$beforeFound = 'home:versions/' . basename($second) . '/before.json:changed:before';
$seen = found($fx, $home, $public, $data);
check(preg_grep('/before\.json/', $seen) === [], 'part 17: the before.json of the version kept to go back to, naming the folder taken away, is no finding: ' . json_encode($seen));
$seen = cronFound($public, $data);
check(preg_grep('/before\.json/', $seen) === [], 'part 17: nor in cron\'s own check: ' . json_encode($seen));
// What is still found: anything but the folder taken away, named in its "dir" and its one line alike,
// with an index.php WebGenEngine's kits have had; and anything put since where that folder was (the
// review of #377, low 1). A dir with a NUL byte, which realpath() throws on, is found too, never a
// check stopped (low 2).
$foundOr = static function () use ($fx, &$home, &$public, &$data): array {
    try {
        return found($fx, $home, $public, $data);
    } catch (\Throwable $e) {
        return ['threw: ' . get_class($e) . ': ' . $e->getMessage()];
    }
};
$beforeFile = "{$second}/before.json";
$asWritten = (string) file_get_contents($beforeFile);
$before = json_decode($asWritten, true);
$gone = (string) $before['dir'];
$kitReal = (string) realpath($home);
$lineOf = static fn (string $index, string $to): string => (string) preg_replace('/^\$home = .*$/m', "\$home = '" . str_replace('\\', '/', $to) . "';", $index);
$forged = [
    'its dir another folder taken away than its line names' => ['dir' => dirname($gone) . '/0.1.39-0a1b2c3d'] + $before,
    'its dir and its line a folder taken away, not one of versions/' => ['dir' => "{$kitReal}/elsewhere/" . basename($gone), 'index' => $lineOf($before['index'], "{$kitReal}/elsewhere/" . basename($gone))] + $before,
    'its dir and its line a folder of versions/ not named as a version\'s' => ['dir' => "{$kitReal}/versions/old", 'index' => $lineOf($before['index'], "{$kitReal}/versions/old")] + $before,
    'its dir a folder there (WebGenEngine\'s), its line the one taken away' => ['dir' => $kitReal] + $before,
    'its dir and its line the folder taken away, the rest a web shell' => ['index' => $lineOf("<?php\n\$home = '';\necho 'WEBSHELL gone', PHP_EOL;\n", $gone)] + $before,
    'its dir with a NUL byte' => ['dir' => "{$kitReal}/versions\0/" . basename($gone)] + $before,
];
check(!file_exists($gone) && basename($gone) === basename($first) && str_contains($before['index'], basename($gone)), 'part 17: the version kept to go back to names, in its dir and its line, the folder taken away: ' . $gone);
// The folder "elsewhere" there: refused for not being one of versions/, not for a folder missing above it.
mkdir("{$kitReal}/elsewhere");
foreach ($forged as $what => $one) {
    file_put_contents($beforeFile, json_encode($one, JSON_UNESCAPED_SLASHES));
    $seen = $foundOr();
    check(in_array($beforeFound, $seen, true), "part 17: still found, a before.json {$what}: " . json_encode($seen));
}
rmdir("{$kitReal}/elsewhere");
file_put_contents($beforeFile, $asWritten);
foreach (['an empty folder' => static fn () => mkdir($gone), 'a file' => static fn () => file_put_contents($gone, 'x'), 'a link to nowhere' => static fn () => symlink("{$kitReal}/nowhere", $gone)] as $what => $put) {
    $put();
    $seen = $foundOr();
    Updates::removeTree($gone);
    check(in_array($beforeFound, $seen, true) && !file_exists($gone) && !is_link($gone), "part 17: still found, {$what} put where the folder taken away was: " . json_encode($seen));
}
check(preg_grep('/before\.json/', found($fx, $home, $public, $data)) === [], 'part 17: put back as written: no finding again');
// Each of those for its own reason: none is a folder taken away by Integrity::namesGone, the one written is.
$indexesOf40 = Integrity::indexesOf(json_decode((string) file_get_contents("{$second}/checksums.json"), true));
$takenGone = array_keys(array_filter($forged, static function (array $one) use ($home, $public, $indexesOf40): bool {
    try {
        return Integrity::namesGone(json_encode($one, JSON_UNESCAPED_SLASHES), $home, "{$public}/index.php", $indexesOf40);
    } catch (\Throwable) {
        return true;
    }
}));
check($indexesOf40 !== [] && Integrity::namesGone($asWritten, $home, "{$public}/index.php", $indexesOf40) && !Integrity::namesGone($asWritten, $home, "{$public}/index.php", []) && $takenGone === [],
    'part 17: namesGone: the before.json as written (not without the indexes), none of those changed: ' . json_encode($takenGone));
// Going back from the version running still works. Once there, the next cron takes the version left
// away, and the one running names the folder taken away before: none to go back to (no-previous),
// neither found nor refused as one changed.
[$code, $said] = entry($public, ['--rollback']);
entry($public, ['--cron']);
$u = updatesFor($fx, $home, $public, $data);
check($code === 0 && programOf($public) === $second && versionFolders($home) === [basename($second)] && $u->status()['previous'] === null,
    "part 17: back to the version kept before ({$code}: {$said}); the one left taken away, none to go back to: " . json_encode([versionFolders($home), $u->status()['previous']]));
$seen = found($fx, $home, $public, $data);
check(preg_grep('/before\.json/', $seen) === [], 'part 17: the version running, gone back to, naming the folder taken away: no finding: ' . json_encode($seen));
[$code, $said] = entry($public, ['--rollback']);
check($code === 1 && str_contains($said, 'no-previous') && programOf($public) === $second, "part 17: --rollback from it: no-previous, not previous-changed ({$code}: {$said})");
// The same before.json in the version running, its index.php a web shell: found, and refused as changed.
file_put_contents($beforeFile, json_encode($forged['its dir and its line the folder taken away, the rest a web shell'], JSON_UNESCAPED_SLASHES));
$seen = found($fx, $home, $public, $data);
[$code, $said] = entry($public, ['--rollback']);
check(in_array($beforeFound, $seen, true) && $code === 1 && str_contains($said, 'previous-changed') && !str_contains((string) file_get_contents("{$public}/index.php"), 'WEBSHELL'),
    "part 17: the version running's before.json naming the folder taken away with a web shell: found, refused as changed ({$code}: {$said}): " . json_encode($seen));
// As written, with an empty folder put where the folder taken away was: refused as changed (low 1).
file_put_contents($beforeFile, $asWritten);
mkdir($gone);
[$code, $said] = entry($public, ['--rollback']);
rmdir($gone);
check($code === 1 && str_contains($said, 'previous-changed') && programOf($public) === $second, "part 17: the version running, an empty folder where the folder taken away was: refused as changed ({$code}: {$said})");
// Its dir with a NUL byte: found, --rollback refused as changed, cron and the screen's status not
// stopped by realpath() (low 2: the check, the status, the rollback and cron's tidying all read it).
file_put_contents($beforeFile, json_encode($forged['its dir with a NUL byte'], JSON_UNESCAPED_SLASHES));
$seen = $foundOr();
[$code, $said] = entry($public, ['--rollback']);
[$cronCode, $cronSaid] = entry($public, ['--cron']);
try {
    $status = updatesFor($fx, $home, $public, $data)->status();
    $statusSaid = $status['previous'] === null ? 'none to go back to' : json_encode($status['previous']);
} catch (\Throwable $e) {
    $status = null;
    $statusSaid = 'threw: ' . $e->getMessage();
}
check(in_array($beforeFound, $seen, true) && $code === 1 && str_contains($said, 'previous-changed') && $cronCode === 0 && !str_contains($cronSaid, 'null bytes') && is_array($status) && $status['previous'] === null && programOf($public) === $second,
    "part 17: the version running's before.json, its dir with a NUL byte: found, refused as changed, cron and the status as ever ({$code}: {$said}; cron {$cronCode}: {$cronSaid}; status: {$statusSaid}): " . json_encode($seen));
file_put_contents($beforeFile, $asWritten);
// The state's trial (the data folder's state.json, anyone's who can write there) with a NUL byte in its
// dir: no trial folder, never the state unread.
[, $home, $public, $data] = freshKit($fx, 'nul-state');
put("{$data}/updates/state.json", json_encode(['v' => 1, 'trial' => ['version' => '0.1.1', 'dir' => "{$home}/versions\0/0.1.1-0a1b2c3d", 'since' => 1]]));
try {
    $status = updatesFor($fx, $home, $public, $data)->status();
    $statusSaid = json_encode($status['trial']);
} catch (\Throwable $e) {
    $status = null;
    $statusSaid = 'threw: ' . $e->getMessage();
}
check(is_array($status) && $status['trial'] === null, "part 17: a trial in the state whose dir has a NUL byte: the status as ever, no trial ({$statusSaid})");

// ------------------------------------------------- part 18: a request still running the version before (2026-12-22; updates.md §6)
// PHP's opcode cache may go on running index.php as it was for a while after cron switched it (2 seconds
// unless the server says otherwise), and the admins' screen asks for the state every 20 seconds while a
// switch is awaited: such a request took the trial for one the operator had ended, and took away the
// folder of the new version, the one index.php named. Nothing but the published pages answered from then on.
$stale = static fn (array $kit, string $program, string $version): Updates => updatesFor($fx, $kit[1], $kit[2], $kit[3], ['program' => $program, 'version' => $version]);
$eventsOf = static fn (string $data): array => array_column(stateOf($data)['history'] ?? [], 'event');
$kit = freshKit($fx, 'stale');
[, $home, $public, $data] = $kit;
publishRelease($fx, '0.1.1');
[$code, $said] = entry($public, ['--update']);
$new = programOf($public);
$trial = stateOf($data)['trial'] ?? null;
$old = $stale($kit, (string) realpath($home), '0.1.0');
[$status, $answer] = $old->handle('GET', '/api/updates', '', 'chief');
check($code === 0 && basename(dirname($new)) === 'versions' && $status === 200 && $answer['state'] === 'applying' && $old->settle() === null && is_file("{$new}/trial.json"),
    "part 18: the state asked for by a request still running the kit as made: still to be switched to, as it sees it (the screen asks again), and the new version stays, on trial ({$code}: {$said}): " . json_encode([$status, $answer['state'] ?? null, versionFolders($home)]));
check(is_array($trial) && stateOf($data)['trial'] === $trial && !in_array('reverted', $eventsOf($data), true) && (stateOf($data)['failed'] ?? null) === [], 'part 18: nothing said of its end: ' . json_encode([$eventsOf($data), stateOf($data)['failed'] ?? null]));
// A run begun before the switch (cron, as the operator's --update switched): it takes nothing away, and
// does not say of the version switched to that it failed.
$before = stateOf($data);
$old->cronStep();
$after = stateOf($data);
check(is_file("{$new}/packages/server/standalone-entry.php") && $after['failed'] === [] && $after['tried'] === $before['tried'] && $after['history'] === $before['history'] && $after['trial'] === $trial, 'part 18: a cron run begun before the switch: nothing taken away, nothing said: ' . json_encode([versionFolders($home), $after['failed'], $after['tried'], $eventsOf($data)]));
check(!$old->onTrial(), 'part 18: the published pages are the version before\'s while the new one is on trial: it may write them');
// Nor does the operator's --update, begun before cron switched: the version is not asked for once more.
$late = $old->now();
check($late === ['ok' => false, 'reason' => 'changed'] && stateOf($data)['requested'] === null && stateOf($data)['failed'] === [] && stateOf($data)['trial'] === $trial, 'part 18: an --update begun before the switch: "changed", nothing asked for: ' . json_encode([$late, stateOf($data)['requested']]));
// Where the web's index.php cannot be told (a file of php.ini's auto_prepend_file came first), nothing is taken away either.
$blind = updatesFor($fx, $home, $public, $data, ['program' => (string) realpath($home), 'version' => '0.1.0', 'index' => null]);
$blind->handle('GET', '/api/updates', '', 'chief');
$blind->cronStep();
check(is_file("{$new}/packages/server/standalone-entry.php") && stateOf($data)['trial'] === $trial && !in_array('reverted', $eventsOf($data), true), 'part 18: index.php not known: nothing taken away, the trial goes on: ' . json_encode([versionFolders($home), $eventsOf($data)]));
// Nor where its line is of another form (changed by hand): not seen to name the program running.
$named = (string) file_get_contents("{$public}/index.php");
file_put_contents("{$public}/index.php", preg_replace("/^\\\$home = __DIR__ \\. '([^']*)';\$/m", '$home = __DIR__ . "$1";', $named, -1, $changed));
$old->handle('GET', '/api/updates', '', 'chief');
$old->cronStep();
check($changed === 1 && is_file("{$new}/packages/server/standalone-entry.php") && stateOf($data)['trial'] === $trial, 'part 18: index.php of another form: nothing taken away: ' . json_encode([$changed, versionFolders($home)]));
file_put_contents("{$public}/index.php", $named);
$state = stateOf($data);
$state['failed'] = [];
$state['tried'] = null;
put("{$data}/updates/state.json", json_encode($state));
[$code, $said] = entry($public, ['--cron']);
check($code === 0 && $said === '' && (stateOf($data)['trial']['tried'] ?? null) === true, "part 18: cron goes on with the trial ({$code}: {$said})");
// The same from one version folder to the next (the trial's start set back, so that cron keeps the first).
$state = stateOf($data);
$state['trial']['since'] = (int) $state['trial']['since'] - Updates::TRIAL_MS - 60_000;
put("{$data}/updates/state.json", json_encode($state));
entry($public, ['--cron']);
[$s50, $zip50] = repack($fx, '0.1.50');
publish($fx, $s50, Updates::packageName('0.1.50'), $zip50);
[$code, $said] = entry($public, ['--update']);
$next = programOf($public);
$old = $stale($kit, $new, '0.1.1');
$old->handle('GET', '/api/updates', '', 'chief');
$old->cronStep();
check($code === 0 && str_starts_with(basename($next), '0.1.50-') && is_file("{$next}/packages/server/standalone-entry.php") && (stateOf($data)['trial']['version'] ?? null) === '0.1.50', "part 18: a request still running the version folder before: the new one stays, on trial ({$code}: {$said}): " . json_encode([versionFolders($home), $eventsOf($data)]));
$state = stateOf($data);
$state['trial'] = null;
put("{$data}/updates/state.json", json_encode($state));
$old->cronStep();
check(is_file("{$next}/packages/server/standalone-entry.php"), 'part 18: the folder index.php names is never tidied away, whatever the state says: ' . json_encode(versionFolders($home)));
// A version an admin asks for (not one of the policy's own): the screen of a moment ago goes on asking,
// and asking for it once more is refused, not kept for later.
$kit = freshKit($fx, 'asked');
[, $home, $public, $data] = $kit;
[$s60, $zip60] = repack($fx, '0.2.60');
publish($fx, $s60, Updates::packageName('0.2.60'), $zip60);
$now = updatesFor($fx, $home, $public, $data);
$now->check('test');
$waits = $now->status()['state'];
[, $asked] = $now->handle('POST', '/api/updates/apply', json_encode(['version' => '0.2.60']), 'chief');
[$code, $said] = entry($public, ['--cron']);
$new = programOf($public);
$old = $stale($kit, (string) realpath($home), '0.1.0');
[, $answer] = $old->handle('GET', '/api/updates', '', 'chief');
[, $again] = $old->handle('POST', '/api/updates/apply', json_encode(['version' => '0.2.60']), 'chief');
check($waits === 'available' && $asked['ok'] === true && $code === 0 && str_starts_with(basename($new), '0.2.60-') && $answer['state'] === 'applying' && $again['ok'] === false && $again['reason'] === 'changed' && stateOf($data)['requested'] === null && is_file("{$new}/trial.json"),
    "part 18: a version asked for: a request still running the version before says it is on its way, and takes no asking again ({$code}: {$said}): " . json_encode([$waits, $asked['reason'] ?? null, $answer['state'], $again['reason'] ?? null, stateOf($data)['requested']]));
// The other way: put back by hand, a request still running the version on trial may not keep it.
$there = $stale($kit, $new, '0.2.60');
file_put_contents("{$public}/index.php", json_decode((string) file_get_contents("{$new}/before.json"), true)['index']);
[, $kept] = $there->handle('POST', '/api/updates/keep', json_encode(['version' => '0.2.60']), 'chief');
$there->handle('GET', '/api/updates', '', 'chief');
check($kept['ok'] === false && $kept['reason'] === 'changed' && (stateOf($data)['trial']['version'] ?? null) === '0.2.60' && is_file("{$new}/trial.json"), 'part 18: put back by hand: not kept by a request still running it: ' . json_encode([$kept['reason'] ?? null, $eventsOf($data)]));
check($there->onTrial(), 'part 18: put back by hand: nor does it write the published pages again');
entry($public, ['--cron']);
check(isset(stateOf($data)['failed']['0.2.60']) && stateOf($data)['trial'] === null && !file_exists($new) && programOf($public) === realpath($home), 'part 18: the next cron run says so, and tidies: ' . json_encode([$eventsOf($data), versionFolders($home)]));
// The operator does put the version before back by hand: the trial has ended, as ever.
$kit = freshKit($fx, 'by-hand');
[, $home, $public, $data] = $kit;
$asMade = (string) file_get_contents("{$public}/index.php");
publishRelease($fx, '0.1.1');
entry($public, ['--update']);
$new = programOf($public);
file_put_contents("{$public}/index.php", $asMade);
$settled = $stale($kit, (string) realpath($home), '0.1.0')->settle();
check(($settled['settled'] ?? null) === '0.1.1' && !file_exists($new) && stateOf($data)['trial'] === null && in_array('reverted', $eventsOf($data), true) && isset(stateOf($data)['failed']['0.1.1']),
    'part 18: index.php put back by hand: the trial ended, told once, its folder taken away: ' . json_encode([$settled, versionFolders($home), $eventsOf($data)]));

// ------------------------------------------------- part 16: on MySQL or MariaDB (CI's mysql jobs; mysql.md §6.3)
// A kit whose settings.php names the server (a prefix of its own), updated through its own entry as
// cron and the operator do it, end to end: the switch's backup as rows, the self-check on a throwaway
// prefix's tables (taken away after), the switch, the trial's own check and the version kept; a
// version whose self-check fails is not switched to; one whose trial check fails is put back. The
// site's own rows are as they were, and no throwaway table is left.
$serverJson = getenv('WGE_TEST_MYSQL');
if (is_string($serverJson) && $serverJson !== '' && in_array('mysql', PDO::getAvailableDrivers(), true)) {
    $server = json_decode($serverJson, true, 4, JSON_THROW_ON_ERROR);
    $serverPort = (int) ($server['port'] ?? 3306);
    $raw = new PDO("mysql:host={$server['host']};port={$serverPort};dbname={$server['name']};charset=utf8mb4", (string) $server['user'], (string) $server['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tablesLike = static function (string $start) use ($raw): array {
        $q = $raw->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ESCAPE '!' ORDER BY TABLE_NAME");
        $q->execute([str_replace('_', '!_', $start) . '%']);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    };
    $kitPrefixes = [];
    // A fresh kit on the server: settings.php's database, the entry's --rebuild making its tables, a row
    // of the site's own in a table no step reads or writes (passkey_secrets, a name the code never
    // uses; neither backed up nor put back): there after each update, or the site's tables were touched.
    $mysqlKit = static function (string $name) use ($fx, $server, $serverPort, $raw, $tablesLike, &$kitPrefixes): array {
        [, $home, $public, $data] = freshKit($fx, $name);
        $prefix = 'wgu' . bin2hex(random_bytes(3)) . '_';
        $kitPrefixes[] = $prefix;
        $database = ['driver' => 'mysql', 'host' => (string) $server['host'], 'port' => $serverPort, 'name' => (string) $server['name'], 'user' => (string) $server['user'], 'password' => (string) $server['password'], 'prefix' => $prefix];
        file_put_contents("{$home}/settings.php", str_replace("'autoUpdate' => 'patch'];", "'autoUpdate' => 'patch', 'database' => " . var_export($database, true) . '];', (string) file_get_contents("{$home}/settings.php")));
        [$code, $said] = entry($public, ['--rebuild']);
        check($code === 0 && in_array("{$prefix}pages", $tablesLike($prefix), true) && !is_file("{$data}/wge.sqlite"), "MySQL ({$name}): the kit's entry opens settings.php's database, its tables made on the prefix, no wge.sqlite: {$said}");
        $raw->prepare("INSERT INTO `{$prefix}passkey_secrets` (name, value) VALUES (?, ?)")->execute(['wge-test-update-marker', 'the site\'s own']);
        return [$home, $public, $data, $prefix];
    };
    $rowsOf = static fn (string $prefix): array => [$tablesLike($prefix), $raw->query("SELECT name, value FROM `{$prefix}passkey_secrets` WHERE name = 'wge-test-update-marker'")->fetchAll(PDO::FETCH_ASSOC)];
    $throwawayBefore = $tablesLike(\WebGenEngine\Server\MysqlDb::THROWAWAY_STEM);

    // A patch release: switched to after its self-check, its trial checked, kept.
    [$home, $public, $data, $prefix] = $mysqlKit('mysql-kept');
    $rowsBefore = $rowsOf($prefix);
    [$s30, $zip30] = repack($fx, '0.1.30');
    publish($fx, $s30, Updates::packageName('0.1.30'), $zip30);
    $failedTo = null;
    try {
        updateTo($public, $data);
    } catch (\RuntimeException $e) {
        $failedTo = $e->getMessage();
    }
    $state = stateOf($data);
    $events = array_column($state['history'] ?? [], 'event');
    $manifests = glob("{$data}/backups/*/manifest.json") ?: [];
    $formats = array_map(static fn (string $f): ?string => json_decode((string) file_get_contents($f), true)['format'] ?? null, $manifests);
    check($failedTo === null && str_starts_with(basename(programOf($public)), '0.1.30-') && !isset($state['trial']) && in_array('applied', $events, true) && in_array('kept', $events, true), 'MySQL: a patch release switched to after its self-check, its trial checked, kept: ' . ($failedTo ?? json_encode($state['history'] ?? null)));
    check($formats !== [] && array_unique($formats) === ['jsonl'], 'MySQL: the switch\'s backup is the rows (jsonl): ' . json_encode($formats));
    check($rowsOf($prefix) === $rowsBefore && $tablesLike(\WebGenEngine\Server\MysqlDb::THROWAWAY_STEM) === $throwawayBefore && !is_file("{$data}/updates/" . Updates::CHECK_PREFIXES), 'MySQL: the site\'s rows as they were; the throwaway tables taken away, the note with them');

    // A version whose self-check fails (a PHP file it cannot parse): never switched to.
    [$home, $public, $data, $prefix] = $mysqlKit('mysql-refused');
    $rowsBefore = $rowsOf($prefix);
    $programBefore = programOf($public);
    [$s31, $zip31] = repack($fx, '0.1.31', static function (array $files): array {
        $files['program/packages/server/Blog.php'] = "<?php\nthis is not PHP(\n";
        return $files;
    });
    publish($fx, $s31, Updates::packageName('0.1.31'), $zip31);
    [$code, $said] = entry($public, ['--update']);
    $state = stateOf($data);
    check(programOf($public) === $programBefore && isset($state['failed']['0.1.31']) && versionFolders($home) === [], 'MySQL: a version whose self-check fails is not switched to: ' . $said . ' ' . json_encode($state['failed'] ?? null));
    check($rowsOf($prefix) === $rowsBefore && $tablesLike(\WebGenEngine\Server\MysqlDb::THROWAWAY_STEM) === $throwawayBefore, 'MySQL: after a self-check that failed, the site\'s rows as they were, no throwaway table left');

    // A version whose own check fails once it is on trial: the version before put back.
    [$home, $public, $data, $prefix] = $mysqlKit('mysql-back');
    $rowsBefore = $rowsOf($prefix);
    $programBefore = programOf($public);
    [$s32, $zip32] = repack($fx, '0.1.32', static function (array $files): array {
        $files['program/packages/server/standalone-entry.php'] = str_replace("if (\$check !== null) {\n", "if (\$check !== null) {\n    if (is_file(WGE_HOME . '/trial.json')) {\n        fwrite(STDERR, \"wge: a version that fails its trial\\n\");\n        exit(1);\n    }\n", $files['program/packages/server/standalone-entry.php']);
        return $files;
    });
    publish($fx, $s32, Updates::packageName('0.1.32'), $zip32);
    runPhp(["{$public}/index.php", '--cron']);
    $onTrial = programOf($public);
    runPhp(["{$public}/index.php", '--cron']);
    $state = stateOf($data);
    $last = end($state['history']);
    check(str_starts_with(basename($onTrial), '0.1.32-') && programOf($public) === $programBefore && ($last['event'] ?? null) === 'rolled-back', 'MySQL: a version whose trial check fails: switched to, then the version before put back: ' . json_encode($last));
    check($rowsOf($prefix) === $rowsBefore && $tablesLike(\WebGenEngine\Server\MysqlDb::THROWAWAY_STEM) === $throwawayBefore, 'MySQL: after the way back, the site\'s rows as they were, no throwaway table left');

    $raw->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($kitPrefixes as $prefix) {
        foreach ($tablesLike($prefix) as $table) {
            $raw->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }
    $raw->exec('SET FOREIGN_KEY_CHECKS = 1');
} else {
    echo "  part 16 (updates on MySQL or MariaDB) not run: no WGE_TEST_MYSQL (CI's mysql jobs run it)\n";
}

// ------------------------------------------------- part 11: the main checks, each taken out (mutants)

$fixtureFile = "{$tmp}/fixture.json";
put($fixtureFile, json_encode($fx, JSON_UNESCAPED_SLASHES));
$stop();
$mutations = [
    'the signature not checked' => ['self::verify($sig, self::CONTEXT . $outer[\'manifest\'], $public)' => 'true'],
    'any kind of ML-DSA key taken' => ['MlDsa::verify(87, $key, $message, $sig)' => 'MlDsa::verify((int) array_search(strlen($key), MlDsa::KEY_BYTES, true), $key, $message, $sig)'],
    'an Ed25519 key taken still' => ['return MlDsa::verify(87, $key, $message, $sig);' => 'return strlen($key) === 32 ? sodium_crypto_sign_verify_detached($sig, $message, $key) : MlDsa::verify(87, $key, $message, $sig);'],
    'any list taken for a release\'s from before' => ['if (in_array($sha, $released, true)) {' => 'if (true) {'],
    'the list not compared with the one signed' => ['return $manifest !== null && hash_equals($manifest[\'checksums\'], $sha);' => 'return $manifest !== null;'],
    'the package\'s SHA-256 not compared' => ['|| !hash_equals($manifest[\'sha256\'], hash(\'sha256\', $bytes))' => ''],
    'an older version switched to' => ["if (version_compare(\$version, \$this->version, '<=')) {" => 'if (false) {', "if (\$state['seen'] !== null && version_compare(\$manifest['version'], (string) \$state['seen'], '<')) {" => 'if (false) {'],
    'the files not compared with the list' => ["if (!isset(\$files[\$rel]) || !hash_equals(\$sha, hash('sha256', \$files[\$rel]))) {" => 'if (!isset($files[$rel])) {'],
    'the self-check not heeded' => ["if (\$tried['ok'] === false) {\n            self::removeTree(\$folder);" => "if (false) {\n            self::removeTree(\$folder);"],
];
$source = (string) file_get_contents(__DIR__ . '/Updates.php');
foreach ($mutations as $what => $changes) {
    $code = $source;
    foreach ($changes as $from => $to) {
        check(substr_count($code, $from) === 1, "the mutant \"{$what}\" changes one place: " . substr_count($code, $from));
        $code = str_replace($from, $to, $code);
    }
    $file = "{$tmp}/mutants/" . md5($what) . '/Updates.php';
    put($file, $code);
    // The mutant reads MlDsa.php from beside it, as the real one does.
    symlink(__DIR__ . '/MlDsa.php', dirname($file) . '/MlDsa.php');
    [$code, $out] = runPhp([__FILE__, '--mutant', $file, $fixtureFile]);
    check($code === 1 && !str_contains($out, 'passed every main check'), "without the check \"{$what}\", the main checks fail ({$code}): " . trim(explode("\n", $out)[0]));
}

echo $passed . ' passed, ' . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo '  FAIL: ' . $f . "\n";
}
exit($failures === [] ? 0 : 1);
