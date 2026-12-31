<?php
// A site of 0.10.0, the last version whose release keys are Ed25519's, taking the releases this
// version's tools make (docs/design/updates.md §10): run with 0.10.0's own code, as those sites run it.
// The older version is a commit's tree (its packages/ and tools/, taken out with git archive;
// fixtures/update-from.txt names the commit), in the folder WGE_UPDATE_FROM names. The kit, its keys
// (Ed25519's) and its own release 0.10.0 are made by the older tools; the releases after it by this
// version's, and served by PHP's built-in server on this computer.
//   1  0.10.0's Updates.php opens a manifest signed with both keys, in any order, with signatures by
//      keys it does not know and with more in them than it reads, up to the eight it takes, all within
//      the bytes it takes; not one signed with ML-DSA-87 alone, nor one changed after
//   2  a site updated to 0.10.0 (a version folder signed with Ed25519 alone) switches to 0.10.1 by
//      cron, which is kept; 0.10.1 finds nothing in the files, 0.10.0's folder too
//   3  0.10.1 goes back to 0.10.0 when an admin says, whose code finds nothing in the files either
//   4  0.10.1 takes 0.10.2, signed with ML-DSA-87 alone; a site still of 0.10.0 does not
//   5  as 2 and 3 without 0.10.0's list in Updates::RELEASED: its folder is not known, and there is no going back
// Usage: WGE_UPDATE_FROM=<folder> php packages/server/test-update-older.php
// Without WGE_UPDATE_FROM nothing is tested, and it says so.

declare(strict_types=1);

$from = getenv('WGE_UPDATE_FROM');
if (!is_string($from) || $from === '') {
    echo "test-update-older: skipped: WGE_UPDATE_FROM names no older version's folder (docs/design/updates.md §10.1 says how to take one out)\n";
    exit(0);
}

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

function removeTree(string $dir): void
{
    foreach (is_dir($dir) ? scandir($dir) ?: [] : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    @rmdir($dir);
}

/** A command: [exit code, standard output and error]. */
function runPhp(array $args): array
{
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, '/', ['PATH' => (string) getenv('PATH')]);
    $out = (string) stream_get_contents($pipes[1]);
    return [proc_close($proc), trim($out)];
}

/** The same, where it must go well: its output. */
function must(string $what, array $args): string
{
    [$code, $out] = runPhp($args);
    if ($code !== 0) {
        throw new RuntimeException("{$what} ({$code}): {$out}");
    }
    return $out;
}

/** The program index.php names now. */
function programOf(string $public): string
{
    preg_match('/^\$home = __DIR__ \. \'([^\']*)\';$/m', (string) file_get_contents("{$public}/index.php"), $m);
    return (string) realpath($public . ($m[1] ?? '/nowhere'));
}

function stateOf(string $data): array
{
    return json_decode((string) @file_get_contents("{$data}/updates/state.json"), true) ?? [];
}

/** What the program running finds in the files, by its own code and keys (cron's check, made due): "scope:path:kind[:what]". */
function found(string $public, string $data): array
{
    @unlink("{$data}/integrity.json");
    entry($public, '--cron');
    $kept = json_decode((string) @file_get_contents("{$data}/integrity.json"), true);
    return !is_array($kept) ? ['not checked'] : array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'] . (isset($f['what']) ? ':' . $f['what'] : ''), $kept['findings'] ?? []);
}

/** The kit's own entry, as cron and the operator run it. */
function entry(string $public, string $arg): array
{
    return runPhp(["{$public}/index.php", $arg]);
}

/** A trial's start set back, so that the next cron run keeps the version. */
function keep(string $public, string $data): void
{
    entry($public, '--cron');
    $state = stateOf($data);
    $state['trial']['since'] = (int) ($state['trial']['since'] ?? 0) - 11 * 60_000;
    put("{$data}/updates/state.json", (string) json_encode($state));
    $trial = programOf($public) . '/trial.json';
    if (is_file($trial)) {
        put($trial, (string) json_encode(['since' => $state['trial']['since']] + (json_decode((string) file_get_contents($trial), true) ?? [])));
    }
    entry($public, '--cron');
}

$here = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/wge-update-older-' . bin2hex(random_bytes(4));
register_shutdown_function(static fn () => removeTree($tmp));
mkdir("{$tmp}/assets", 0775, true);
$port = 8795;
$source = "http://127.0.0.1:{$port}/releases";

// ------------------------------------------------- the keys, 0.9.9's kit and 0.10.0 by the older tools

if (!is_file("{$from}/tools/build-update.php") || !is_file("{$from}/packages/server/Updates.php")) {
    fwrite(STDERR, "WGE_UPDATE_FROM ({$from}) has no tools/build-update.php or packages/server/Updates.php\n");
    exit(1);
}
$old = must('the older --make-key', ["{$from}/tools/build-update.php", "--make-key={$tmp}/old.secret", '--name=old-1']);
$new = must('--make-key', ["{$here}/tools/build-update.php", "--make-key={$tmp}/new.secret", '--name=new-1']);
put("{$tmp}/old.txt", $old . "\n");
put("{$tmp}/new.txt", $new . "\n");
check(preg_match('#^old-1 [A-Za-z0-9+/]{43}=$#D', $old) === 1 && preg_match('#^new-1 [A-Za-z0-9+/]{3456}$#D', $new) === 1, 'the older version\'s key is Ed25519\'s, this one\'s ML-DSA-87\'s');
must('the older build-rental', ["{$from}/tools/build-rental.php", "{$tmp}/kit", '--version=0.9.9', "--update-keys={$tmp}/old.txt", "--update-source={$source}"]);
must('the older build-update', ["{$from}/tools/build-update.php", "{$tmp}/r/0.10.0", '--version=0.10.0', "--key={$tmp}/old.secret", "--update-keys={$tmp}/old.txt", "--update-source={$source}"]);

// This version's tools, in a copy whose RELEASED knows the 0.10.0 made here, as the repository's knows
// the one released (and in the repository as it is: that one does not know this 0.10.0).
$list0100 = json_decode(json_decode((string) file_get_contents("{$tmp}/r/0.10.0/wge-update.json"), true)['manifest'], true)['checksums'];
foreach (['packages', 'tools'] as $folder) {
    copyAll("{$here}/{$folder}", "{$tmp}/this/{$folder}");
}
$code = (string) file_get_contents("{$tmp}/this/packages/server/Updates.php");
check(substr_count($code, "    public const RELEASED = [\n") === 1, 'Updates.php has RELEASED as this test changes it');
put("{$tmp}/this/packages/server/Updates.php", str_replace("    public const RELEASED = [\n", "    public const RELEASED = [\n        'here' => '{$list0100}',\n", $code));
$build = static fn (string $tree, string $out, string $version, array $keys): string => must("build-update {$version}", ["{$tree}/tools/build-update.php", "{$tmp}/r/{$out}", "--version={$version}",
    ...array_map(static fn (string $k): string => "--key={$tmp}/{$k}.secret", $keys), "--update-keys={$tmp}/new.txt", "--older-keys={$tmp}/old.txt", "--update-source={$source}"]);
$build("{$tmp}/this", '0.10.1', '0.10.1', ['old', 'new']);
$build("{$tmp}/this", '0.10.2', '0.10.2', ['new']);
$build($here, 'unknown', '0.10.1', ['old', 'new']);

put("{$tmp}/router.php", <<<'PHP'
<?php
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = preg_match('#^/releases/(?:latest/download/(wge-update\.json)|download/v[0-9.]+/(wge-update-[0-9.]+\.zip))$#D', $path, $m) === 1 ? __DIR__ . '/assets/' . ($m[2] ?? $m[1]) : '';
if (!is_file($file)) {
    http_response_code(404);
    return true;
}
header('Content-Type: application/octet-stream');
readfile($file);
return true;
PHP);
$publish = static function (string $release) use ($tmp): void {
    array_map('unlink', glob("{$tmp}/assets/*") ?: []);
    foreach (glob("{$tmp}/r/{$release}/*") ?: [] as $file) {
        copy($file, "{$tmp}/assets/" . basename($file));
    }
};
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$tmp}/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $tmp);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});
for ($i = 0; $i < 50 && ($socket = @fsockopen('127.0.0.1', $port, $no, $why, 0.2)) === false; $i++) {
    usleep(100_000);
}

// ------------------------------------------------- part 1: the older Updates.php opens the manifests

put("{$tmp}/open.php", <<<'PHP'
<?php
// The older version's Updates.php opens each file given: its version, key and length of file, or why not.
[, $from, $keysFile] = $argv;
foreach (['EditorPlace', 'Integrity', 'Zip', 'Updates'] as $class) {
    require_once "{$from}/packages/server/{$class}.php";
}
[$name, $public] = explode(' ', trim((string) file_get_contents($keysFile)));
$out = ['version' => WebGenEngine\Server\Updates::VERSION, 'limit' => WebGenEngine\Server\Updates::MANIFEST_BYTES];
foreach (array_slice($argv, 3) as $file) {
    foreach ([true, false] as $native) {
        [$m, $why] = WebGenEngine\Server\Updates::open((string) file_get_contents($file), [$name => $public], $native);
        $out['opened'][basename($file)][] = $m === null ? $why : $m['version'] . ' ' . $m['key'];
    }
}
echo json_encode($out);
PHP);
$signed = (string) file_get_contents("{$tmp}/r/0.10.1/wge-update.json");
$outer = json_decode($signed, true);
[$byOld, $byNew] = $outer['signatures'];
$with = static function (string $name, array $change) use ($tmp, $outer): string {
    put("{$tmp}/m/{$name}", json_encode($change + $outer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    return "{$tmp}/m/{$name}";
};
$files = [
    'as made' => $with('as-made', []),
    'the other order' => $with('other-order', ['signatures' => [$byNew, $byOld]]),
    'more in a signature and outside' => $with('more', ['signatures' => [$byNew + ['alg' => 'ML-DSA-87'], $byOld + ['alg' => 'Ed25519']], 'note' => 'x']),
    'seven it does not know, then its own' => $with('eight', ['signatures' => [...array_map(static fn (int $i): array => ['key' => "new-{$i}"] + $byNew, range(1, 7)), $byOld]]),
];
$opened = json_decode(must('open.php', ["{$tmp}/open.php", $from, "{$tmp}/old.txt", ...array_values($files), $with('new-alone', ['signatures' => [$byNew]]), $with('changed', ['manifest' => str_replace('0.10.1', '0.10.3', $outer['manifest'])]), "{$tmp}/r/0.10.2/wge-update.json"]), true);
check(($opened['version'] ?? null) === '0.10.0', 'the older version is 0.10.0: ' . json_encode($opened['version'] ?? null));
foreach ($files as $what => $file) {
    check(($opened['opened'][basename($file)] ?? null) === ['0.10.1 old-1', '0.10.1 old-1'] && filesize($file) < $opened['limit'], "0.10.0 opens a manifest signed with both keys ({$what}, " . filesize($file) . ' bytes), with sodium and with its own check: ' . json_encode($opened['opened'][basename($file)] ?? null));
}
check($opened['opened']['new-alone'] === ['signature', 'signature'] && $opened['opened']['changed'] === ['signature', 'signature'] && $opened['opened']['wge-update.json'] === ['signature', 'signature'], 'not one signed with ML-DSA-87 alone, nor one changed after: ' . json_encode($opened['opened']));
echo '  the manifest signed with both keys: ' . strlen($signed) . ' bytes (the limit is ' . $opened['limit'] . "); 0.10.0 opens it\n";

// ------------------------------------------------- the site: 0.9.9 as made, updated to 0.10.0 by itself

/** A site as 0.10.0's own code updated it: [public folder, data folder]. */
$siteOf = static function (string $name) use ($tmp, $publish): array {
    copyAll("{$tmp}/kit", "{$tmp}/{$name}");
    $home = (glob("{$tmp}/{$name}/wge-*", GLOB_ONLYDIR) ?: [''])[0];
    mkdir("{$tmp}/{$name}/site");
    put("{$home}/settings.php", "<?php\nreturn ['editorUrl' => 'http://127.0.0.1:8796/', 'siteUrl' => 'http://127.0.0.1:8797/', 'siteDir' => __DIR__ . '/../site', 'secondFactor' => 'optional', 'timeZone' => 'Asia/Tokyo', 'autoUpdate' => 'all'];\n");
    [$public, $data] = ["{$tmp}/{$name}/public", "{$home}/data"];
    $publish('0.10.0');
    [$code, $said] = entry($public, '--update');
    keep($public, $data);
    check($code === 0 && str_starts_with(basename(programOf($public)), '0.10.0-') && (stateOf($data)['trial'] ?? null) === null, "{$name}: the site made as 0.9.9 is of 0.10.0 now, a version folder signed with Ed25519 alone ({$code} {$said})");
    return [$public, $data];
};
/** Going back, by the program running (its own Updates.php, keys and lists), as the admin's screen asks. */
put("{$tmp}/back.php", <<<'PHP'
<?php
[, $kit, $program, $public] = $argv;
foreach (['EditorPlace', 'Integrity', 'Zip', 'Updates'] as $class) {
    require_once "{$program}/packages/server/{$class}.php";
}
$updates = new WebGenEngine\Server\Updates($kit, $program, "{$public}/index.php", "{$kit}/data");
echo json_encode($updates->rollback(WebGenEngine\Server\Updates::VERSION, 'admin') + ['from' => WebGenEngine\Server\Updates::VERSION]);
PHP);
$back = static fn (string $public, string $data): array => json_decode(must('back.php', ["{$tmp}/back.php", dirname($data), programOf($public), $public]), true) ?? [];

// ------------------------------------------------- parts 2 and 3: to 0.10.1 by cron, kept, and back

[$public, $data] = $siteOf('known');
$before = programOf($public);
check(found($public, $data) === [], '0.10.0 finds nothing in its files');
$publish('0.10.1');
$state = stateOf($data);
$state['checkedAt'] = null;
put("{$data}/updates/state.json", (string) json_encode($state));
entry($public, '--cron');
$program = programOf($public);
check(str_starts_with(basename($program), '0.10.1-') && is_file("{$program}/packages/server/MlDsa.php"), 'cron of 0.10.0 switches to 0.10.1, signed with both keys: ' . basename($program) . ' ' . json_encode(stateOf($data)['error'] ?? null));
$seen = found($public, $data);
check($seen === [], '0.10.1, on trial, finds nothing in the files: its own folder by its ML-DSA-87 signature, 0.10.0\'s by its list: ' . json_encode($seen));
keep($public, $data);
check((stateOf($data)['trial'] ?? null) === null && programOf($public) === $program && found($public, $data) === [], '0.10.1 is kept, and finds nothing in the files');
$done = $back($public, $data);
check(($done['ok'] ?? null) === true && ($done['from'] ?? null) === '0.10.1' && ($done['to'] ?? null) === '0.10.0' && programOf($public) === $before, '0.10.1 goes back to 0.10.0: ' . json_encode($done));
$seen = found($public, $data);
check($seen === [], '0.10.0, gone back to, finds nothing in the files (0.10.1\'s folder by its Ed25519 signature): ' . json_encode($seen));

// ------------------------------------------------- part 4: 0.10.2, signed with ML-DSA-87 alone

[$public, $data] = $siteOf('onward');
$publish('0.10.2');
[$code, $said] = entry($public, '--update');
check($code === 1 && str_contains($said, 'signature') && str_starts_with(basename(programOf($public)), '0.10.0-'), "0.10.0 does not take 0.10.2, signed with ML-DSA-87 alone ({$code} {$said})");
$publish('0.10.1');
entry($public, '--update');
keep($public, $data);
$publish('0.10.2');
[$code, $said] = entry($public, '--update');
keep($public, $data);
check($code === 0 && str_starts_with(basename(programOf($public)), '0.10.2-') && (stateOf($data)['trial'] ?? null) === null && found($public, $data) === [], "0.10.1 does, and nothing is found in its files ({$code} {$said})");

// ------------------------------------------------- part 5: 0.10.0's list not in RELEASED

[$public, $data] = $siteOf('unknown');
$publish('unknown');
[$code, $said] = entry($public, '--update');
$seen = found($public, $data);
check($code === 0 && str_starts_with(basename(programOf($public)), '0.10.1-') && array_filter($seen, static fn (string $f): bool => str_contains($f, ':list-broken:signature')) !== [], "0.10.1 whose RELEASED has not this 0.10.0: its folder's list is not known ({$said}): " . json_encode($seen));
$done = $back($public, $data);
check(($done['reason'] ?? null) === 'previous-changed' && str_starts_with(basename(programOf($public)), '0.10.1-'), 'and it does not go back to it: ' . json_encode($done));

echo 'php ' . PHP_VERSION . " (update-older): {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo '  FAIL: ' . $f . "\n";
}
exit($failures === [] ? 0 : 1);
