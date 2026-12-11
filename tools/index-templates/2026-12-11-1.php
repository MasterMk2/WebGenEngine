<?php
// WebGenEngine: the only PHP file the web server runs here (docs/design/standalone.md §8). The
// rest of WebGenEngine is in the folder named below, which no browser can open.
ini_set('display_errors', '0');
// No answer is kept by a cache in front, not even PHP's own for an error (requirements R6).
header('Cache-Control: no-store, private');
$home = '';
if (!is_file($home . '/packages/server/standalone-entry.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "not configured\n";
    return;
}
define('WGE_HOME', $home);
// A new version on trial (docs/design/updates.md §6): if it stops on an error of its own before cron
// keeps it, this file is put back as it was before the update, and the version before runs again.
// Only for a version folder (versions/<version>-<random>) the data folder's state names as on trial
// (by that name: the whole path may be another), and only back to what its before.json holds when
// that names the folder before in its one line and is, but for the line, that folder's own index.php
// (its list's SHA-256) or, back to the kit as made (whose list is never signed), one of the index.php
// WebGenEngine's kits have had (this version's own list's "indexes"): else nothing is written (the
// security reviews of 2026-12-11, updates.md §6). The server's limits of memory or time are not the version's errors.
if (is_file($home . '/trial.json')) {
    register_shutdown_function(static function () use ($home): void {
        $e = error_get_last();
        if ($e === null || ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) === 0
            || preg_match('/^(?:Allowed memory size|Maximum execution time|Out of memory)/', (string) $e['message']) === 1) {
            return;
        }
        $version = '/^\d{1,4}\.\d{1,4}\.\d{1,4}-[0-9a-f]{8}$/D';
        $self = realpath($home);
        if ($self === false || basename(dirname($self)) !== 'versions' || preg_match($version, basename($self)) !== 1 || !is_file($self . '/trial.json')) {
            return;
        }
        $kit = dirname($self, 2);
        $settings = is_file($kit . '/settings.php') ? (static fn (string $f): mixed => include $f)($kit . '/settings.php') : null;
        $data = is_array($settings) && is_string($settings['data'] ?? null) && trim($settings['data']) !== '' ? trim($settings['data']) : $kit . '/data';
        // A data folder named from WebGenEngine's folder (not from wherever PHP runs).
        $data = preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $data) === 1 ? $data : $kit . '/' . $data;
        $state = json_decode((string) @file_get_contents($data . '/updates/state.json'), true);
        $before = json_decode((string) @file_get_contents($self . '/before.json'), true);
        $index = is_array($before) && is_string($before['index'] ?? null) ? str_replace("\r\n", "\n", $before['index']) : '';
        $line = '/^\$home = (__DIR__ \. )?\'([A-Za-z0-9._\/~-]*)\';$/m';
        $back = preg_match_all($line, $index, $m) === 1 ? realpath(($m[1][0] !== '' ? __DIR__ : '') . $m[2][0]) : false;
        $sha = hash('sha256', (string) preg_replace($line, "\$home = '';", $index));
        $own = json_decode((string) @file_get_contents($self . '/checksums.json'), true);
        $list = $back === false || $back === $kit ? null : json_decode((string) @file_get_contents($back . '/checksums.json'), true);
        $known = $back === $kit ? in_array($sha, is_array($own['indexes'] ?? null) ? $own['indexes'] : [], true) : hash_equals((string) ($list['public']['index.php']['sha256'] ?? '-'), $sha);
        if (!is_array($state) || ($state['trial']['folder'] ?? null) !== 'versions/' . basename($self) || $back === false
            || ($back !== $kit && (dirname($back) !== $kit . '/versions' || preg_match($version, basename($back)) !== 1)) || !$known) {
            error_log('wge: the new version stopped on an error while on trial; the version before was not put back (not on trial as the state says, or what to put back is not as the update wrote it)');
            return;
        }
        $part = __DIR__ . '/.wge-index-' . bin2hex(random_bytes(6));
        if (@file_put_contents($part, $index) === strlen($index) && @rename($part, __FILE__)) {
            @file_put_contents($self . '/failed.json', json_encode(['at' => time(), 'type' => $e['type'], 'message' => substr((string) $e['message'], 0, 500), 'file' => basename((string) $e['file']), 'line' => $e['line']]));
            @unlink($self . '/trial.json');
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(__FILE__, true);
            }
            error_log('wge: the new version stopped on an error while on trial (' . substr((string) $e['message'], 0, 300) . '); the version before is back');
        }
        @unlink($part);
    });
}
require WGE_HOME . '/packages/server/standalone-entry.php';
