<?php
// A development server for a plugin (docs/design/nocode-plugins.md §4.8): WebGenEngine's editor and a site of
// pages on this machine, the plugin's folder read as the site on its own reads it (Plugins::open with the
// source format and the rules, as tools/check-plugin.php reads it) and turned on with the rights it declares.
// When a file of the folder is saved, the next question of the pages (/dev/status, asked every second by a
// small script put in them as they are sent) reads it again and writes the site's pages again with it
// (Api::pluginsChanged): the site's pages and this server's own page load again by themselves; the editor
// says so and offers to, never losing what is being edited. A plugin that cannot be read is said there in
// the words check-plugin says it with. The first time the plugin has parts and the site no top page, one
// is made placing each of them, and published. A plugin with scripts is not turned on by itself.
//
//   php tools/plugin-dev.php <plugin folder> [--port=8790] [--data=<folder>] [--listen=127.0.0.1 | --listen-unsafe=<address>]
//
// For this machine only, as packages/server/router.php: there are no accounts, so whoever can open it can
// save and publish. It answers only the Host 127.0.0.1:<port> or localhost:<port>, on every path, and
// listens on this machine's own address (--listen takes 127.x only). Any other address only by
// --listen-unsafe, said loudly: there every machine of the network reaches it, with whatever Host it writes
// (in a container whose port is published on 127.0.0.1 alone).
// Its data (a database and the site's files) go in packages/server/data/plugin-dev/<id>/, which Git
// ignores, or in --data (never in the plugin's folder). Run as PHP's built-in server's router, this file
// serves the requests (PHP_SAPI "cli-server"); run from the command line, it starts that server.

declare(strict_types=1);

require __DIR__ . '/../packages/source/php/SourceFormat.php';
require __DIR__ . '/../packages/source/php/Renderer.php';
require __DIR__ . '/../packages/server/PageStore.php';
require __DIR__ . '/../packages/server/Api.php';
require __DIR__ . '/../packages/server/Blog.php';
require __DIR__ . '/../packages/server/Taxonomy.php';
require __DIR__ . '/../packages/server/Site.php';
require __DIR__ . '/../packages/server/Data.php';
require __DIR__ . '/../packages/server/Plugins.php';
require __DIR__ . '/../packages/server/StaticFiles.php';
require __DIR__ . '/../packages/server/Design.php';
require __DIR__ . '/../packages/source/php/Fonts.php';
require __DIR__ . '/../packages/server/Media.php';
// The plugins' rules are read as on the site on its own (Plugins::checkRules needs FormRules); no form runs here.
require __DIR__ . '/../packages/server/FormRules.php';

use WebGenEngine\Server\Api;
use WebGenEngine\Server\Db;
use WebGenEngine\Server\Design;
use WebGenEngine\Server\Media;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\StaticFiles;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

const USAGE = "usage: php tools/plugin-dev.php <plugin folder> [--port=8790] [--data=<folder>] [--listen=127.0.0.1 | --listen-unsafe=<address>]\n";
/**
 * On every answer, as the site on its own sends them (Standalone::HEADERS; the review of #206): never kept,
 * never put in another page's frame.
 */
const HEADERS = [
    'Cache-Control' => 'no-store',
    'X-Content-Type-Options' => 'nosniff',
    'X-Frame-Options' => 'DENY',
    'Content-Security-Policy' => "frame-ancestors 'none'",
    'Referrer-Policy' => 'same-origin',
];
/**
 * Within this long of the end of the last look at the plugin's folder, its answer is given again (seconds),
 * counted by the monotonic clock (DevSite::now): the wall clock is set back now and then (in WSL2, by about
 * 0.6 s every 33 s or so), and a save was then answered with the last answer.
 */
const LOOK_AGAIN = 0.5;
const DEFAULT_PORT = 8790;
/** The site's name here (a site of pages, so that parts are taken; Api::takesParts). */
const SITE_NAME = 'プラグインの開発';
/** How many files and how deep the fingerprint of the plugin's folder looks, and up to what size by content. */
const FINGERPRINT_FILES = 2000;
const FINGERPRINT_DEPTH = 3;
const FINGERPRINT_CONTENT = 1_048_576;

// ------------------------------------------------------------ starting the server (the command line)

function cannot(string $message, bool $usage = false): never
{
    fwrite(STDERR, 'plugin-dev: ' . $message . "\n" . ($usage ? USAGE : ''));
    exit(2);
}

/**
 * $path as it is on the disk, absolute, whether there yet or not: what is there by realpath, the rest of it
 * as written, "." and ".." taken as they read (as tools/check-plugin.php's plainPath).
 */
function plainPath(string $path): string
{
    $rest = [];
    $at = $path === '' ? '.' : $path;
    while (($real = realpath($at)) === false) {
        array_unshift($rest, basename($at));
        $up = dirname($at);
        if ($up === $at) {
            break;
        }
        $at = $up;
    }
    $parts = explode('/', rtrim(str_replace('\\', '/', $real === false ? $at : $real), '/'));
    foreach ($rest as $part) {
        if ($part === '..') {
            if (count($parts) > 1) {
                array_pop($parts);
            }
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }
    return implode('/', $parts);
}

/** @param list<string> $args */
function launch(array $args): int
{
    $folder = null;
    $port = DEFAULT_PORT;
    $data = null;
    $listen = '127.0.0.1';
    foreach ($args as $arg) {
        if (preg_match('/^--port=(\d{4,5})$/D', $arg, $m) === 1 && (int) $m[1] >= 1024 && (int) $m[1] <= 65535) {
            $port = (int) $m[1];
        } elseif (str_starts_with($arg, '--data=') && strlen($arg) > 7) {
            $data = rtrim(substr($arg, 7), '/\\');
        } elseif (preg_match('/^--listen=((?:\d{1,3}\.){3}\d{1,3})$/D', $arg, $m) === 1) {
            // This machine's own addresses only (the review of #206, low 2): any other is reached by every
            // machine of its network, which writes whatever Host it likes, so the Host's check keeps no one out.
            if (!str_starts_with($m[1], '127.')) {
                cannot("--listen takes this machine's own addresses (127.x.x.x) only; to listen on {$m[1]}, which the other machines of its network reach too, give --listen-unsafe={$m[1]} (in a container whose port is published on 127.0.0.1 alone)");
            }
            $listen = $m[1];
        } elseif (preg_match('/^--listen-unsafe=((?:\d{1,3}\.){3}\d{1,3})$/D', $arg, $m) === 1) {
            $listen = $m[1];
            fwrite(STDERR, "plugin-dev: 警告: {$m[1]} で待ち受けます。アカウントが無いので、この機械に届く人は誰でも、Host を書き換えて、保存・公開・プラグインの有効化ができます。ポートを 127.0.0.1 だけに公開したコンテナの中でだけ使ってください。\n");
        } elseif ($folder === null && $arg !== '' && !str_starts_with($arg, '--')) {
            $folder = $arg;
        } else {
            cannot('unknown argument: ' . $arg, true);
        }
    }
    if ($folder === null) {
        cannot('give the folder of the plugin (the one with plugin.json)', true);
    }
    $plugin = realpath($folder);
    if ($plugin === false || !is_dir($plugin)) {
        cannot("{$folder} is not a folder");
    }
    $plugin = str_replace('\\', '/', $plugin);
    $id = basename($plugin);
    if (preg_match('/^' . Plugins::ID . '$/D', $id) !== 1) {
        cannot("the folder's name is the plugin's id: lower-case letters, digits and \"-\", starting with a letter, 32 at most ({$id})");
    }
    $data = plainPath($data ?? dirname(__DIR__) . '/packages/server/data/plugin-dev/' . $id);
    // Never in the plugin's folder: the server's files there would change the folder it watches, and the plugin.
    if (str_starts_with($data . '/', $plugin . '/')) {
        cannot("put the data outside the plugin's folder: {$data}");
    }
    if (!is_dir($data . '/root') && !mkdir($data . '/root', 0775, true)) {
        cannot("cannot make {$data}");
    }
    $url = "http://127.0.0.1:{$port}";
    fwrite(STDOUT, "plugin-dev: {$id} を、サーバーと同じ読み方で読みます（{$plugin}）\n"
        . "plugin-dev: 開発用のページ {$url}/   エディタ {$url}/editor/   サイト {$url}/site/\n"
        . "plugin-dev: プラグインのファイルを保存すると、サイトと開発用のページは自動で読み直します。データは {$data} に置きます。止めるには Ctrl+C\n");
    // PHP's built-in server with this file as its router (its folder of files an empty one: the router answers
    // every request itself); its environment this one's, and where to read.
    $env = getenv() + [];
    $env['WGE_PLUGIN_DEV'] = $plugin;
    $env['WGE_PLUGIN_DEV_DATA'] = $data;
    $env['WGE_PLUGIN_DEV_PORT'] = (string) $port;
    $server = proc_open([PHP_BINARY, '-S', "{$listen}:{$port}", '-t', $data . '/root', __FILE__], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
    if (!is_resource($server)) {
        cannot('cannot start PHP\'s built-in server');
    }
    return proc_close($server);
}

// ------------------------------------------------------------ the requests (PHP's built-in server)

/** Answers the request: true always, so that the built-in server never sends a file of its own. */
function serveRequest(): bool
{
    // Warnings go to the server's terminal, never in an answer (they would break the editor's JSON).
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    foreach (HEADERS as $name => $value) {
        header("{$name}: {$value}");
    }
    $plugin = (string) getenv('WGE_PLUGIN_DEV');
    $data = (string) getenv('WGE_PLUGIN_DEV_DATA');
    $port = (string) getenv('WGE_PLUGIN_DEV_PORT');
    if ($plugin === '' || $data === '' || preg_match('/^\d{4,5}$/D', $port) !== 1) {
        return plain(500, "start it with: php tools/plugin-dev.php <plugin folder>\n");
    }
    // Before anything, on every path: only this machine's names at this port (DNS rebinding; router.php
    // checks it for the API alone).
    $hosts = ["127.0.0.1:{$port}", "localhost:{$port}"];
    if (!in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), $hosts, true)) {
        return plain(403, "forbidden\n");
    }
    if (!is_dir($data) && !mkdir($data, 0775, true)) {
        return plain(500, "cannot make the data folder\n");
    }
    $dev = new DevSite($plugin, $data, $hosts, dirname(__DIR__) . '/packages');
    $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($path === '/') {
        header('Location: /dev/', true, 302);
        return true;
    }
    if ($path === '/dev/status') {
        return json(200, $dev->status());
    }
    if ($path === '/dev/live.js') {
        return send('text/javascript; charset=utf-8', LIVE_JS);
    }
    if ($path === '/dev/') {
        return send('text/html; charset=utf-8', withLive($dev->page($dev->status())));
    }
    if (str_starts_with($path, '/api/')) {
        $dev->status();
        [$status, $body] = $dev->api()->handle($method, $path, (string) file_get_contents('php://input'), array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER));
        return json($status, $body);
    }
    if ($path === '/source/theme.json') {
        return json(200, $dev->design()->theme());
    }
    if (preg_match('#^/(?:site/)?media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))$#D', $path, $m) === 1) {
        return sendFile($data . '/site/media', $m[1]);
    }
    if (preg_match('#^/site/(.*)$#D', $path, $m) === 1) {
        // A page of the site as it is written now (the plugin read again first), as router.php sends it.
        if ($m[1] === '' || str_ends_with($m[1], '/') || str_ends_with($m[1], '.html')) {
            $dev->status();
        }
        return str_starts_with($m[1], 'sample/') ? sendFile(dirname(__DIR__) . '/packages/editor', $m[1]) : sendFile($data . '/site', $m[1], ['xml' => 'application/xml; charset=utf-8']);
    }
    if (preg_match('#^/(editor|source)/(.*)$#D', $path, $m) === 1) {
        return sendFile(dirname(__DIR__) . '/packages/' . $m[1], $m[2]);
    }
    return plain(404, "not found\n");
}

function plain(int $status, string $text): bool
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $text;
    return true;
}

function send(string $type, string $body): bool
{
    header('Content-Type: ' . $type);
    header('Cache-Control: no-store');
    echo $body;
    return true;
}

/** @param array<string, mixed> $body */
function json(int $status, array $body): bool
{
    http_response_code($status);
    return send('application/json; charset=utf-8', json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
}

/** A file of $root as StaticFiles reads it (no name starting with "."), a page with the script that asks for changes. */
function sendFile(string $root, string $relative, array $more = []): bool
{
    $file = StaticFiles::read($root, $relative, $more);
    if ($file === null) {
        return plain(404, "not found\n");
    }
    return send($file[0], str_starts_with($file[0], 'text/html') ? withLive($file[1]) : $file[1]);
}

/** The page with the script that asks this server for changes (LIVE_JS), before its </head>, else at its end. */
function withLive(string $html): string
{
    $tag = '<script src="/dev/live.js" defer></script>';
    $at = stripos($html, '</head>');
    return $at === false ? $html . "\n" . $tag . "\n" : substr($html, 0, $at) . $tag . "\n" . substr($html, $at);
}

/**
 * The plugin, the site and their state (packages/server/data/plugin-dev/<id>/plugin-dev.json): the
 * fingerprint of the plugin's folder when it was read last, a version that goes up each time it is read
 * again, and whether it could be read (and why not, as the server says it).
 */
final class DevSite
{
    private ?Api $api = null;
    private ?Plugins $plugins = null;
    private ?Design $design = null;
    private ?PDO $db = null;

    /** @param list<string> $hosts */
    public function __construct(
        private readonly string $plugin,
        private readonly string $data,
        private readonly array $hosts,
        private readonly string $packages,
    ) {
    }

    public function id(): string
    {
        return basename($this->plugin);
    }

    public function design(): Design
    {
        return $this->design ??= Design::open($this->db(), $this->packages . '/source', null);
    }

    private function db(): PDO
    {
        return $this->db ??= Db::open($this->data, null, null);
    }

    /** The Api as packages/server/router.php makes it for a site of pages, the plugins of the plugin's folder's folder read with the source format and the rules. */
    public function api(): Api
    {
        if ($this->api !== null) {
            return $this->api;
        }
        $db = $this->db();
        $format = SourceFormat::fromSchemaFile($this->packages . '/source/schema.json');
        $design = $this->design();
        $renderer = Renderer::fromFiles($this->packages . '/source', null)->withTheme($design->theme(...))->withLayoutStyles(static fn (): bool => Api::layoutsUsed($db))
            // The styles of the plugins that are on at the end of style.css, as on the site (plugins.md §12).
            ->withPluginStyles(fn (): array => $this->plugins?->styles() ?? []);
        // As the site on its own reads them (SiteAdmin): parts, rules and styles; the plugins of the same folder
        // too, as the server reads a folder of plugins (only this one is turned on by this server).
        $this->plugins = Plugins::open($db, dirname($this->plugin), null, null, false, null, $format, true, true);
        $schema = json_decode((string) file_get_contents($this->packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
        $names = Site::parseNames(null, static fn (string $lang): string => '');
        $site = $this->data . '/site';
        return $this->api = new Api(
            $db,
            $site,
            $format,
            $renderer,
            hosts: $this->hosts,
            site: new Site(SITE_NAME, $schema, null, [], is_array($names) ? $names : []),
            data: $this->plugins->resolve()['data'],
            plugins: $this->plugins,
            design: $design,
            media: new Media($db, $site, static fn (): array => ['icon' => '', 'image' => '']),
        );
    }

    /**
     * Seconds on the monotonic clock (hrtime), which every process of this machine shares and which never
     * goes back: LOOK_AGAIN is counted by it. A test sets its own (WGE_PLUGIN_DEV_CLOCK: a file holding the
     * seconds; for tests only), so that the half second does not hang on how long the questions take.
     */
    private static function now(): float
    {
        $clock = (string) getenv('WGE_PLUGIN_DEV_CLOCK');
        return $clock !== '' ? (float) trim((string) @file_get_contents($clock)) : hrtime(true) / 1e9;
    }

    /**
     * The state, the plugin read again first when a file of its folder changed (its fingerprint): turned on
     * with the rights it declares when it is not (never one with scripts: an admin does that on the
     * plugins' screen), the site's pages written again with it, the top page made with its parts the first
     * time; or why it cannot be read. One request at a time (a lock in the data folder). The new version is
     * said only once the pages are written. Within LOOK_AGAIN of the last look, the folder is not looked at
     * again (the review of #206, low 1: every page asks each second, and a page of another site may too);
     * "hashed" says how many of its files' contents were read this time.
     *
     * @return array{ok: bool, version: int, id: string, name: ?string, problem: ?array{key: string, message: string}, notes: list<string>, hashed: int}
     */
    public function status(): array
    {
        $lock = fopen($this->data . '/plugin-dev.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('cannot lock ' . $this->data . '/plugin-dev.lock');
        }
        try {
            $file = $this->data . '/plugin-dev.json';
            $kept = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $state = is_array($kept) ? $kept : ['version' => 0, 'fingerprint' => null, 'seeded' => false];
            // Counted from the end of the last look (a slow one does not let the next question read the folder
            // at once), on the clock of now(); a last look later than now (the machine started again) is looked again.
            $at = self::now();
            $last = (float) ($state['lookedAtMonotonic'] ?? 0);
            $hashed = 0;
            if ($at < $last || $at - $last >= LOOK_AGAIN) {
                [$now, $hashed] = $this->fingerprint();
                $state['lookedAtMonotonic'] = self::now();
                if ($now === ($state['fingerprint'] ?? null)) {
                    file_put_contents($file . '.new', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                    rename($file . '.new', $file);
                }
            } else {
                $now = $state['fingerprint'] ?? null;
            }
            if ($now !== ($state['fingerprint'] ?? null)) {
                $seeded = (bool) ($state['seeded'] ?? false);
                try {
                    $read = $this->readAgain($seeded);
                } catch (\Throwable $e) {
                    // Said as the plugin's problem (and in the terminal), kept with this fingerprint: every request
                    // after it is not stopped by it again; the next save tries again.
                    error_log('plugin-dev: reading the plugin again stopped: ' . $e->getMessage());
                    $read = ['ok' => false, 'name' => null, 'problem' => ['key' => '', 'message' => '読み直す途中で止まりました（' . str_replace(["\r", "\n"], ' ', $e->getMessage()) . '）。ファイルを保存し直すと、もう一度読みます'], 'notes' => [], 'seeded' => $seeded];
                }
                $state = ['version' => (int) ($state['version'] ?? 0) + 1, 'fingerprint' => $now, 'lookedAtMonotonic' => self::now()] + $read;
                file_put_contents($file . '.new', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                rename($file . '.new', $file);
            }
            return ['ok' => (bool) ($state['ok'] ?? false), 'version' => (int) $state['version'], 'id' => $this->id(), 'name' => $state['name'] ?? null,
                'problem' => $state['problem'] ?? null, 'notes' => array_values(array_filter($state['notes'] ?? [], 'is_string')), 'hashed' => $hashed];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{ok: bool, name: ?string, problem: ?array{key: string, message: string}, notes: list<string>, seeded: bool} */
    private function readAgain(bool $seeded): array
    {
        $api = $this->api();
        $id = $this->id();
        $row = array_column($this->plugins->resolve()['list'], null, 'id')[$id] ?? null;
        if ($row === null) {
            // As tools/check-plugin.php says it.
            return ['ok' => false, 'name' => null, 'problem' => ['key' => '', 'message' => "the server does not read {$id}: a folder whose name starts with \".\" is never read, nor one past the " . Plugins::MAX_PLUGINS . ' first of its folder (move it to a folder of its own)'], 'notes' => [], 'seeded' => $seeded];
        }
        if ($row['state'] === 'broken') {
            return ['ok' => false, 'name' => null, 'problem' => $row['problem'], 'notes' => [], 'seeded' => $seeded];
        }
        $notes = [];
        $rights = array_column($row['permissions'], 'id');
        if ($row['state'] !== 'on') {
            if (in_array('viewer-script', $rights, true)) {
                $notes[] = 'スクリプトを持つプラグインは、自動では有効にしません。エディタの「プラグイン」で権限を確かめて有効にしてください（スクリプトは、アカウントの無いこのエディタと同じ場所で動きます）。';
            } else {
                $refused = $this->plugins->enable($id, $rights, (int) floor(microtime(true) * 1000));
                if ($refused !== null) {
                    $problem = $refused[1]['problem'] ?? ['key' => '', 'message' => (string) ($refused[1]['reason'] ?? 'refused')];
                    return ['ok' => false, 'name' => $row['name'], 'problem' => $problem, 'notes' => [], 'seeded' => $seeded];
                }
            }
        }
        // The site's pages written again with it (as turning it on from the screen does).
        $api->pluginsChanged();
        if (!$seeded) {
            $seeded = $this->seed($api, $id);
        }
        return ['ok' => true, 'name' => $row['name'], 'problem' => null, 'notes' => $notes, 'seeded' => $seeded];
    }

    /**
     * The top page, made and published placing each part of the plugin, when the site has none yet (never
     * over a page someone made). Whether it is there now (or the plugin has no parts yet: false, tried again).
     */
    private function seed(Api $api, string $id): bool
    {
        $headers = ['host' => $this->hosts[0], 'x-wge-request' => '1', 'content-type' => 'application/json'];
        [, $pages] = $api->handle('GET', '/api/pages', '', $headers);
        if (in_array('top', array_column($pages['pages'] ?? [], 'id'), true)) {
            return true;
        }
        $names = array_keys(array_filter($this->plugins->resolve()['parts'], static fn (array $p): bool => $p['plugin'] === $id));
        if ($names === []) {
            return false;
        }
        $source = "<Section padding=\"lg\">\n  <Heading level=\"1\">" . str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], SITE_NAME) . "</Heading>\n"
            . "  <Text>プラグインのファイルを保存すると、このページは新しい共通パーツで書き直されます。</Text>\n</Section>\n";
        foreach ($names as $name) {
            $source .= "<Part name=\"{$name}\"></Part>\n";
        }
        [$status, $loaded] = $api->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $source], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $headers);
        if ($status !== 200 || !is_int($loaded['draft']['revision'] ?? null)) {
            error_log('plugin-dev: the top page could not be made: ' . json_encode($loaded, JSON_UNESCAPED_UNICODE));
            return false;
        }
        [$status, $published] = $api->handle('POST', '/api/pages/top/publish', json_encode(['revision' => $loaded['draft']['revision']], JSON_THROW_ON_ERROR), $headers);
        if ($status !== 200) {
            error_log('plugin-dev: the top page could not be published: ' . json_encode($published, JSON_UNESCAPED_UNICODE));
        }
        return true;
    }

    /**
     * What the plugin's folder holds now, and how many files' contents were read for it: each file's name,
     * size and content (its SHA-256; past FINGERPRINT_CONTENT, its size and time), FINGERPRINT_FILES at most,
     * FINGERPRINT_DEPTH folders down. Never what starts with "." nor what a link points to (a link counts by
     * its name). A content is read again only when its file's size or time is not what it was when it was
     * read last (kept in plugin-dev-files.json; the review of #206, low 1), or its time is within a second of
     * that reading: a file saved again in the same second keeps its time, so it is read until it is older.
     *
     * @return array{0: string, 1: int}
     */
    private function fingerprint(): array
    {
        clearstatcache();
        $kept = $this->data . '/plugin-dev-files.json';
        $before = is_file($kept) ? json_decode((string) file_get_contents($kept), true) : null;
        $before = is_array($before) ? $before : [];
        $after = [];
        $read = 0;
        $hash = hash_init('sha256');
        $count = 0;
        $sumOf = static function (string $path, string $name, int $size) use ($before, &$after, &$read): string {
            $time = (int) @filemtime($path);
            if ($size > FINGERPRINT_CONTENT) {
                return $size . ' ' . $time;
            }
            $was = $before[$name] ?? null;
            if (is_array($was) && count($was) === 4 && $was[0] === $size && $was[1] === $time && $time < $was[2] - 1 && is_string($was[3])) {
                $after[$name] = $was;
                return $was[3];
            }
            $read++;
            $sum = (string) @hash_file('sha256', $path);
            $after[$name] = [$size, $time, time(), $sum];
            return $sum;
        };
        $walk = static function (string $dir, string $prefix, int $depth) use (&$walk, $hash, &$count, $sumOf): void {
            $names = scandir($dir) ?: [];
            // A folder's own files (and links) first, then the folders in it: what the server reads (plugin.json,
            // the scripts, the parts, at the top) is always counted, whatever folders come before them by name.
            usort($names, static fn (string $a, string $b): int => (is_dir("{$dir}/{$a}") && !is_link("{$dir}/{$a}")) <=> (is_dir("{$dir}/{$b}") && !is_link("{$dir}/{$b}")) ?: strcmp($a, $b));
            foreach ($names as $name) {
                if ($name === '' || $name[0] === '.' || ++$count > FINGERPRINT_FILES) {
                    continue;
                }
                $path = "{$dir}/{$name}";
                if (is_link($path)) {
                    hash_update($hash, "link {$prefix}{$name}\n");
                } elseif (is_dir($path)) {
                    hash_update($hash, "folder {$prefix}{$name}\n");
                    if ($depth < FINGERPRINT_DEPTH) {
                        $walk($path, "{$prefix}{$name}/", $depth + 1);
                    }
                } else {
                    $size = (int) @filesize($path);
                    $sum = $sumOf($path, "{$prefix}{$name}", $size);
                    hash_update($hash, "file {$prefix}{$name} {$size} {$sum}\n");
                }
            }
        };
        $walk($this->plugin, '', 0);
        if ($after !== $before) {
            file_put_contents($kept . '.new', json_encode($after, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            rename($kept . '.new', $kept);
        }
        return [hash_final($hash), $read];
    }

    /**
     * This server's own page: whether the plugin is read (or why not, in check-plugin's words), and where
     * to look. Every word written escaped.
     *
     * @param array<string, mixed> $status as status() gives it
     */
    public function page(array $status): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $problem = $status['problem'];
        $said = $status['ok']
            ? '<p class="ok">' . $e($this->id() . '「' . (string) $status['name'] . '」は読めます。') . '</p>'
            : '<p class="no">' . $e($this->id() . ' は読めません — ' . (($problem['key'] ?? '') === 'plugin.json' || ($problem['key'] ?? '') === '' ? '' : 'plugin.json の ' . $problem['key'] . ': ') . ($problem['message'] ?? '')) . '</p>';
        $notes = implode('', array_map(static fn (string $n): string => '<p>' . $e($n) . '</p>', $status['notes']));
        return "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . $e($this->id()) . " — プラグインの開発用のサーバー</title>\n"
            . "<style>body{font-family:system-ui,sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem;line-height:1.7}.ok{color:#1a7f37}.no{color:#b42318}</style>\n</head>\n<body>\n"
            . '<h1>プラグインの開発用のサーバー</h1>' . "\n" . $said . "\n" . $notes . "\n"
            . '<ul><li><a href="/site/index.html">サイトを見る</a>（保存すると自動で読み直します）</li><li><a href="/editor/">エディタで開く</a>（保存すると、読み直すかを聞きます）</li><li><a href="/editor/plugins.html">プラグインの一覧</a></li></ul>' . "\n"
            . '<p>プラグインのフォルダ：' . $e($this->plugin) . '（版 ' . (int) $status['version'] . '）</p>' . "\n</body>\n</html>\n";
    }
}

/**
 * The script put in the pages this server sends: asks /dev/status every second; when the plugin was read
 * again, loads the page again (the site's, this server's), or in the editor says so with a button (what is
 * being edited is never lost); while it cannot be read, says why. Words put as text, never as HTML.
 */
const LIVE_JS = <<<'JS'
// The plugin's development server (tools/plugin-dev.php): asks whether the plugin was read again.
(() => {
  const inEditor = location.pathname.startsWith('/editor/');
  let seen = null;
  const bar = document.createElement('div');
  bar.id = 'wge-plugin-dev';
  bar.setAttribute('role', 'status');
  bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2147483647;padding:.5rem 1rem;font:14px/1.6 system-ui,sans-serif;background:#fff4e5;color:#4a2a00;border-top:1px solid #e0a040;display:none';
  const text = document.createElement('span');
  const button = document.createElement('button');
  button.type = 'button';
  button.textContent = '再読み込み';
  button.style.marginLeft = '1rem';
  button.addEventListener('click', () => location.reload());
  bar.append(text, button);
  const show = (words, offer) => {
    text.textContent = words;
    button.hidden = !offer;
    bar.style.display = 'block';
    if (!bar.isConnected) document.body.append(bar);
  };
  const where = (p) => (!p || p.key === '' || p.key === 'plugin.json' ? '' : `plugin.json の ${p.key}: `);
  async function ask() {
    try {
      const res = await fetch('/dev/status', { cache: 'no-store' });
      const s = await res.json();
      if (seen === null) seen = s.version;
      const changed = s.version !== seen;
      if (changed && !inEditor) {
        location.reload();
        return;
      }
      if (!s.ok) show(`プラグイン ${s.id} は読めません — ${where(s.problem)}${s.problem?.message ?? ''}`, changed);
      else if (changed) show('プラグインのファイルが変わりました。再読み込みすると、エディタに反映されます（保存していない編集は失われます）。', true);
      else bar.style.display = 'none';
    } catch {
      show('プラグインの開発用のサーバーに接続できません。', false);
    }
    setTimeout(ask, 1000);
  }
  ask();
})();
JS;

// Here, all said above: as the built-in server's router, the request; from the command line, the server.
if (PHP_SAPI === 'cli-server') {
    return serveRequest();
}
if (PHP_SAPI === 'cli') {
    exit(launch(array_slice($argv, 1)));
}
exit(2);
