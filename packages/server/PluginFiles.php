<?php
// A plugin as a zip (docs/design/nocode-plugins.md §4.3, §4.4), for admins on the site on its own:
// the parts the site's people made (published) and the site's data types taken out as a plugin
// another site adds, and a plugin without scripts added from the screen. Adding is two requests, as
// putting the site's source back (site-export.md §4.1): a check that writes nothing and says what
// would be added (its rights in WGE's words), then the adding with the check's fingerprint. A plugin
// added goes in WGE_DATA/plugins-added/<id>/, apart from the operator's plugins/, turned off; an
// admin turns it on as any other (Plugins::enable, its rights shown). Written are only the files its
// plugin.json names, checked by the rules a plugin read from its folder is (Plugins::decode and
// readParts, one check for both), under names made here and never the zip's. One with scripts, or
// with the id of the operator's plugin or of one that comes with WebGenEngine, is refused
// (the owner's decision of 2026-12-11; foundation.md §1 stays for plugins with scripts).

declare(strict_types=1);

namespace WebGenEngine\Server;

// The words of its answers, in the language of the request (admin-english.md §30, §31).
require_once __DIR__ . '/Words.php';

use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

final class PluginFiles
{
    /**
     * What a plugin's zip may hold (Zip::read's limits, lower): its bytes (also within what this PHP
     * takes, limit()), files, one file (a picture at most, Api::MAX_IMAGE) and all opened.
     */
    private const LIMITS = ['bytes' => 8_388_608, 'entries' => 200, 'entryBytes' => Api::MAX_IMAGE, 'totalBytes' => 13_000_000];
    /**
     * What a plugin added from the screen and all of them together may come to (the review of
     * 2026-12-11, medium): a plugin's definitions together (the editor gets those of every plugin
     * that is on with the list of pages) and all its files; how many are added, all their files and
     * all their definitions. Opened at each request, they cost what was checked (Plugins::CHECKED),
     * not what they hold; these keep what is held, the backups' copies and the editor's list small.
     */
    public const ADDED_LIMITS = [
        'definitions' => 1_048_576,
        'plugin' => 12_582_912,
        'addedCount' => 20,
        'addedBytes' => 33_554_432,
        'addedDefinitions' => 4_194_304,
        // The rules of all added from the screen (nocode-plugins.md §5.9): twice the site's own (20).
        // Each message runs those of its form, ten actions at most; this keeps the rest small too.
        'addedRules' => 40,
    ];
    /**
     * The export's record in the plugin's folder of the zip (nocode-plugins.md §4.4, §4.9): what each part
     * and type was when exported, by its hash, for the taking into the site to tell what changed since.
     * Never written into a plugin's folder by an adding.
     */
    public const EXPORTED = 'manifest.json';

    /**
     * The words of a refusal the screen shows as they are (each ends with "。", wording.md §3.6): each its
     * words' key (words/<language>/plugin-files.json), said with Words::say.
     */
    public const MESSAGES = [
        'scripts' => 'plugin-files.refused.scripts',
        // Nor styles (plugins.md §12.1): they change every page's look.
        'styles' => 'plugin-files.refused.styles',
        'reserved-id' => 'plugin-files.refused.reserved-id',
        'manifest' => 'plugin-files.refused.manifest',
        'on' => 'plugin-files.refused.on',
        'storage' => 'plugin-files.refused.storage',
    ];

    public function __construct(
        private readonly Api $api,
        private readonly Plugins $plugins,
        private readonly SourceFormat $format,
        private readonly string $siteDir,
        private readonly string $timeZone = 'Asia/Tokyo',
        /** @var (\Closure(): int)|null seconds, for the times in the zip */
        private readonly ?\Closure $now = null,
        /** The zip's bytes at most, in place of limit()'s (the tests) */
        private readonly ?int $limitBytes = null,
        /** Lower limits of a plugin and of the plugins added, by name (the tests) */
        private readonly array $limits = [],
        /**
         * The forms the site publishes (Forms::publishedForms), that a plugin's rules are checked against
         * before it is added (nocode-plugins.md §5.9); null: the site takes no forms, and rules never run.
         *
         * @var (\Closure(): array<string, array{pages: list<array<string, string>>, fields: list<array<string, mixed>>}>)|null
         */
        private readonly ?\Closure $forms = null,
    ) {
    }

    /**
     * GET /api/plugin-files: what an export may take and the zip's limit; POST …/export, …/check,
     * …/import, and …/<id>/delete for a plugin added from the screen. Standalone lets admins alone in.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $what, ?string $id, string $body, array $headers): array
    {
        if ($what === '' && $id === null) {
            return $method === 'GET' ? [200, $this->info()] : [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($this->plugins->addedDir() === null || !$this->plugins->readsParts()) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        // A body PHP threw away (larger than post_max_size) comes as nothing, though its length was said.
        // So is one that would decode to far more than its bytes (some 60 times them; Api::jsonFits).
        if (($body === '' && (int) ($headers['content-length'] ?? 0) > 0) || !Api::jsonFits($body)) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->limit()]];
        }
        $input = json_decode($body, true);
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        if ($id !== null) {
            return $this->delete($id);
        }
        if ($what === 'export') {
            return $this->export($input);
        }
        $zip = $input['zip'] ?? null;
        if (!is_string($zip) || strlen($zip) > intdiv($this->limit() * 4, 3) + 8) {
            return is_string($zip) ? [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->limit()]] : [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $bytes = base64_decode($zip, true);
        if ($bytes === false) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $expected = $input['plan'] ?? null;
        $zip = $input = null;
        if ($what === 'check') {
            [$refused, $plan] = $this->plan($bytes);
            return $refused ?? [200, ['ok' => true] + self::said($plan)];
        }
        if (!is_string($expected)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        return $this->locked(function () use ($bytes, $expected): array {
            // Judged again with the folders as they are now, holding the lock (locked(); the review of
            // 2026-12-11): another request may have added, updated or deleted one meanwhile.
            [$refused, $plan] = $this->plan($bytes);
            if ($refused !== null) {
                return $refused;
            }
            // Something changed since the check (another version added, the plugin turned on or off,
            // a part made, a page placing one): nothing is written, the new check is said.
            if (!hash_equals($plan['hash'], $expected)) {
                return [409, ['ok' => false, 'reason' => 'plan-changed'] + self::said($plan)];
            }
            return $this->install($plan);
        });
    }

    /**
     * The zip's bytes at most: LIMITS', and what a request may bring in this PHP (as base64 in JSON,
     * post_max_size) and hold (memory_limit), as SiteSource::limit reckons them.
     */
    public function limit(): int
    {
        if ($this->limitBytes !== null) {
            return $this->limitBytes;
        }
        $limit = self::LIMITS['bytes'];
        $post = SiteSource::iniBytes((string) ini_get('post_max_size'));
        if ($post > 0) {
            $limit = min($limit, intdiv(($post - 1024) * 3, 4));
        }
        $memory = SiteSource::iniBytes((string) ini_get('memory_limit'));
        if ($memory > 0) {
            $limit = min($limit, intdiv($memory - 24 * 1024 * 1024, 5));
        }
        return max(0, $limit);
    }

    // ------------------------------------------------------------ taking one out (§4.3)

    /**
     * What an export may take: the parts people made (only published ones go), each with whether its
     * draft is not as published ("changed": the export takes the published one, and taking the zip back
     * in here is a conflict while the draft stays so; the screen asks for it to be published first, the
     * review of #233, information 3), and the data types of types.json.
     */
    private function info(): array
    {
        $parts = [];
        foreach ($this->api->userPartsForExport() as $p) {
            $draft = $p['published'] ? $this->api->partDraft((string) $p['name']) : null;
            $parts[] = ['name' => $p['name'], 'label' => $p['label'], 'published' => $p['published'], 'changed' => $draft !== null && $draft['source'] !== $p['source'],
                'types' => $p['source'] === null ? [] : $this->typesIn((string) $p['source'])];
        }
        return [
            'ok' => true,
            'limit' => $this->limit(),
            'adds' => $this->plugins->addedDir() !== null && $this->plugins->readsParts(),
            'parts' => $parts,
            'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label']], $this->plugins->baseTypes()),
        ];
    }

    /** The data types the lists in a part's source name (a Collection's type), each once. @return list<string> */
    private function typesIn(string $source): array
    {
        try {
            $doc = $this->format->parse($source);
        } catch (SourceError) {
            return [];
        }
        $out = [];
        $walk = static function (array $list) use (&$walk, &$out): void {
            foreach ($list as $n) {
                if ($n->type === 'Collection' && is_string($n->props['type'] ?? null) && !in_array($n->props['type'], $out, true)) {
                    $out[] = $n->props['type'];
                }
                if ($n->children !== null) {
                    $walk($n->children);
                }
            }
        };
        $walk($doc->children);
        return $out;
    }

    /**
     * POST …/export {id, name, description?, pluginVersion?, parts: [names], types: [ids]}: the plugin
     * a developer would write by hand (§4.2): <id>/plugin.json, a <name>.wge for each part (its
     * published version), <id>/media/ with the pictures they link to, and README.txt. Checked as the
     * site it goes to will check it, so what is taken out is always added back.
     */
    private function export(array $input): array
    {
        $id = $input['id'] ?? null;
        if (!is_string($id) || preg_match('/^' . Plugins::ID . '$/D', $id) !== 1 || isset(Plugins::BUNDLED[$id])) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'id', 'message' => Words::say('plugin-files.export.id')]]];
        }
        $wanted = ['parts' => $input['parts'] ?? [], 'types' => $input['types'] ?? []];
        foreach ($wanted as $list) {
            if (!is_array($list) || !array_is_list($list) || array_filter($list, 'is_string') !== $list || count(array_unique($list)) !== count($list)) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
        }
        if ($wanted['parts'] === [] && $wanted['types'] === []) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'parts', 'message' => Words::say('plugin-files.export.nothing')]]];
        }
        $ours = array_column($this->api->userPartsForExport(), null, 'name');
        $parts = [];
        $files = [];
        foreach ($wanted['parts'] as $name) {
            $part = $ours[$name] ?? null;
            if ($part === null || $part['source'] === null) {
                return [422, ['ok' => false, 'reason' => 'part', 'part' => $name, 'message' => $part === null ? Words::say('plugin-files.export.no-part', ['part' => $name]) : Words::say('plugin-files.export.unpublished', ['part' => $part['label']])]];
            }
            try {
                $doc = $this->format->parse((string) $part['source']);
            } catch (SourceError) {
                return [422, ['ok' => false, 'reason' => 'part', 'part' => $name, 'message' => Words::say('plugin-files.export.unread', ['part' => $part['label']])]];
            }
            // The slots are those the published definition marks, in its order, named as the site names them.
            $labels = array_column($part['slots'], 'label', 'name');
            $slots = [];
            foreach (self::slotNames($doc->children) as $slot) {
                $slots[] = ['name' => $slot, 'label' => is_string($labels[$slot] ?? null) ? $labels[$slot] : $slot];
            }
            $file = $name . '.wge';
            $files[$file] = (string) $part['source'];
            $parts[] = ['name' => $name, 'label' => $part['label'], 'file' => $file, 'slots' => $slots];
        }
        $types = [];
        foreach ($this->plugins->baseTypes() as $t) {
            if (in_array($t['id'], $wanted['types'], true)) {
                $types[] = $t;
            }
        }
        if (count($types) !== count($wanted['types'])) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'types', 'message' => Words::say('plugin-files.export.no-type')]]];
        }
        $version = $input['pluginVersion'] ?? '1.0.0';
        $description = $input['description'] ?? '';
        $manifest = ['version' => 1, 'id' => $id, 'name' => is_string($input['name'] ?? null) ? trim($input['name']) : $input['name'] ?? null]
            + (is_string($description) && trim($description) === '' ? [] : ['description' => is_string($description) ? trim($description) : $description])
            + ['pluginVersion' => $version, 'permissions' => array_merge($types === [] ? [] : ['data-types'], $parts === [] ? [] : ['parts'])]
            + ($types === [] ? [] : ['types' => $types])
            + ($parts === [] ? [] : ['parts' => $parts]);
        $problem = Plugins::check($id, $manifest);
        if ($problem !== null) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => $problem[0], 'message' => $problem[1]]]];
        }
        $media = [];
        $read = function (string $name) use ($files, &$media): string|false|null {
            if (isset($files[$name])) {
                return $files[$name];
            }
            $bytes = str_starts_with($name, 'media/') ? $this->siteMedia(substr($name, 6)) : null;
            if (is_string($bytes)) {
                $media[$name] = $bytes;
            }
            return $bytes;
        };
        [$problem] = Plugins::readParts($manifest, $read, $this->format);
        if ($problem !== null) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => $problem[0], 'message' => $problem[1]]]];
        }
        $text = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $entries = [[$id . '/plugin.json', $text]];
        foreach ($files as $file => $source) {
            $entries[] = [$id . '/' . $file, $source];
        }
        ksort($media, SORT_STRING);
        foreach ($media as $name => $bytes) {
            $entries[] = [$id . '/' . $name, $bytes];
        }
        // What each part and type is as exported (taking the zip back into the site tells what changed since).
        $record = ['version' => 1, 'parts' => [], 'types' => []];
        foreach ($parts as $p) {
            $record['parts'][$p['name']] = hash('sha256', $files[$p['file']]);
        }
        foreach ($types as $t) {
            $record['types'][$t['id']] = self::typeHash($t);
        }
        $entries[] = [$id . '/' . self::EXPORTED, json_encode(['version' => 1, 'parts' => (object) $record['parts'], 'types' => (object) $record['types']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"];
        $entries[] = ['README.txt', self::readme($manifest)];
        $zip = Zip::build($entries, $this->now !== null ? ($this->now)() : time(), $this->timeZone);
        if (strlen($zip) > $this->limit()) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'bytes' => strlen($zip), 'limit' => $this->limit()]];
        }
        // What went out, kept on the server: taken back in, a zip's record is believed only of these (§4.9).
        $at = ($this->now !== null ? ($this->now)() : time()) * 1000;
        foreach ($record['parts'] as $name => $hash) {
            $this->plugins->noteExported('part', (string) $name, $hash, $at);
        }
        foreach ($record['types'] as $name => $hash) {
            $this->plugins->noteExported('type', (string) $name, $hash, $at);
        }
        return [200, ['ok' => true, 'zip' => $zip, 'filename' => $id . '-' . preg_replace('/[^0-9A-Za-z.-]/', '-', (string) $version) . '.zip']];
    }

    /** @return list<string> the slots a definition marks, in the order of its source */
    private static function slotNames(array $list): array
    {
        $out = [];
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            if (is_string($n->props['slot'] ?? null) && !in_array($n->props['slot'], $out, true)) {
                $out[] = $n->props['slot'];
            }
            if ($n->children !== null) {
                array_push($out, ...array_values(array_diff(self::slotNames($n->children), $out)));
            }
        }
        return $out;
    }

    /** A picture or PDF of the site's media/ (a plain file, never a link): its bytes, null when it is not there, false when too large. */
    private function siteMedia(string $name): string|false|null
    {
        if (preg_match(Plugins::MEDIA_FILE, $name) !== 1) {
            return null;
        }
        $path = $this->siteDir . '/media/' . $name;
        if (is_link($this->siteDir . '/media') || is_link($path) || !is_file($path)) {
            return null;
        }
        if (filesize($path) > Api::MAX_IMAGE) {
            return false;
        }
        $bytes = @file_get_contents($path);
        return $bytes === false ? null : $bytes;
    }

    /**
     * The zip's README.txt, in the language of whoever takes it out (admin-english.md §31): nothing reads it
     * again, and the plugin's own files are the same bytes in every language.
     */
    private static function readme(array $m): string
    {
        $lines = [
            Words::say('plugin-files.readme.title', ['name' => $m['name'], 'id' => $m['id'], 'version' => $m['pluginVersion']]),
            '',
            Words::say('plugin-files.readme.contents'),
        ];
        foreach ($m['parts'] ?? [] as $p) {
            $lines[] = Words::say('plugin-files.readme.part', ['label' => $p['label'], 'file' => $p['file']]);
        }
        foreach ($m['types'] ?? [] as $t) {
            $lines[] = Words::say('plugin-files.readme.type', ['label' => $t['label']]);
        }
        return implode("\n", [
            ...$lines,
            '',
            Words::say('plugin-files.readme.use'),
            '',
            Words::say('plugin-files.readme.files'),
            '',
        ]);
    }

    // ------------------------------------------------------------ adding one (§4.4)

    /**
     * The check of a zip, as the adding would do it: [refusal, null] or [null, plan]. The plan has
     * what would be written (by name, its hash), what the admin is shown, and a fingerprint of all
     * that and of the server's side it was judged by (the plugin of that id now, its approval, the
     * names it would clash with, the pages that would lose a part).
     *
     * @return array{0: ?array{0: int, 1: array<string, mixed>}, 1: ?array<string, mixed>}
     */
    private function plan(string $bytes): array
    {
        [$refused, $c] = $this->contents($bytes);
        if ($refused !== null) {
            return [$refused, null];
        }
        ['id' => $id, 'text' => $text, 'manifest' => $manifest, 'parts' => $parts, 'displays' => $displays, 'files' => $files, 'write' => $write, 'ignored' => $ignored] = $c;
        $by = $this->plugins->reservedBy($id);
        if ($by !== null) {
            return [[409, ['ok' => false, 'reason' => 'reserved-id', 'by' => $by, 'message' => Words::say(self::MESSAGES['reserved-id'])]], null];
        }
        return $this->planOf($bytes, $id, $text, $manifest, $parts, $files, $write, $ignored, $displays);
    }

    /**
     * A zip read as a plugin, and checked as one is (nocode-plugins.md §4.4): scripts refused, its
     * plugin.json decoded and checked, its parts' definitions and pictures read and checked. [refusal,
     * null] or [null, {id, text (plugin.json), manifest, parts, files (the zip's entries, by name inside
     * the plugin's folder), write (what an adding writes, by name: its hash), ignored, exported (the
     * export's record, manifest.json: what each part and type was when exported, or null)}]. The adding
     * (plan) and the taking into the site (PluginAdopt, nocode-plugins.md §4.9) both read a zip so.
     *
     * @return array{0: ?array{0: int, 1: array<string, mixed>}, 1: ?array<string, mixed>}
     */
    public function contents(string $bytes): array
    {
        try {
            $entries = Zip::read($bytes, ['bytes' => min(self::LIMITS['bytes'], $this->limit())] + self::LIMITS);
        } catch (ZipError $e) {
            return [[422, ['ok' => false, 'reason' => 'zip', 'zip' => $e->reason] + ($e->entry === null ? [] : ['entry' => $e->entry])], null];
        }
        $files = [];
        $unread = [];
        foreach ($entries as $e) {
            if ($e['dir']) {
                continue;
            }
            if ($e['name'] === null) {
                $unread[] = $e['shown'];
                continue;
            }
            $files[$e['name']] = $e;
        }
        // The plugin's folder zipped whole (as an export makes it, README.txt beside it): read inside it.
        if (!isset($files['plugin.json'])) {
            $inside = array_filter(array_keys($files), static fn (string $n): bool => $n !== 'README.txt');
            $tops = array_unique(array_map(static fn (string $n): string => str_contains($n, '/') ? substr($n, 0, (int) strpos($n, '/')) : '', $inside));
            if (count($tops) === 1 && $tops !== [''] && isset($files[reset($tops) . '/plugin.json'])) {
                $top = reset($tops) . '/';
                $within = [];
                foreach ($files as $name => $e) {
                    if (str_starts_with($name, $top)) {
                        $within[substr($name, strlen($top))] = $e;
                    }
                }
                $files = $within;
            }
        }
        $refuse = static fn (int $status, string $reason, array $more = []): array => [[$status, ['ok' => false, 'reason' => $reason] + $more + (isset(self::MESSAGES[$reason]) ? ['message' => Words::say(self::MESSAGES[$reason])] : [])], null];
        if (!isset($files['plugin.json'])) {
            return $refuse(422, 'manifest');
        }
        $invalid = static fn (string $key, string $message): array => [[422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => $key, 'message' => $message]]], null];
        if ($files['plugin.json']['usize'] > Plugins::MAX_MANIFEST) {
            return $invalid('plugin.json', Words::say('plugins.file.size', ['size' => '64 KB']));
        }
        $text = Zip::extract($bytes, $files['plugin.json']);
        $raw = json_decode($text, true);
        $id = is_array($raw) && is_string($raw['id'] ?? null) && preg_match('/^' . Plugins::ID . '$/D', $raw['id']) === 1 ? $raw['id'] : null;
        if ($id === null && is_array($raw) && !array_key_exists('scripts', $raw) && !array_key_exists('styles', $raw) && !array_key_exists('adminUi', $raw)) {
            return $invalid('id', Words::say('plugins.manifest.name'));
        }
        // Scripts and styles never come in this way (the reader refuses them too, Plugins::decode). Rules where they are read.
        [$manifest, $problem] = Plugins::decode((string) $id, $text, true, $this->plugins->readsRules());
        if ($problem !== null) {
            // A screen in the admin runs scripts (plugin-admin-ui.md §4.1): refused in the same words.
            return in_array($problem[0], ['scripts', 'styles', 'adminUi'], true) ? $refuse(422, $problem[0] === 'adminUi' ? 'scripts' : $problem[0]) : $invalid($problem[0], $problem[1]);
        }
        $read = static function (string $name) use ($files, $bytes): string|false|null {
            if (!isset($files[$name])) {
                return null;
            }
            return $files[$name]['usize'] > Api::MAX_IMAGE ? false : Zip::extract($bytes, $files[$name]);
        };
        // Its parts and its displays (display-templates.md §2.1), each definition held to its rules.
        [$problem, $parts, $displays] = Plugins::readParts($manifest, $read, $this->format);
        if ($problem !== null) {
            return $invalid($problem[0], $problem[1]);
        }
        // What is written: plugin.json, the parts' and displays' files and the pictures they link to; nothing else.
        $write = ['plugin.json' => hash('sha256', $text)];
        foreach ([...array_values($parts), ...array_values($displays)] as $part) {
            $write[$part['file']] = hash('sha256', $part['source']);
            foreach (array_keys($part['media']) as $name) {
                $write['media/' . $name] = substr((string) $name, 0, 16);
            }
        }
        // The export's record (manifest.json, written by export(); nocode-plugins.md §4.9): read, never
        // written into the plugin's folder, and not said as a file left out. One not of its form: none.
        $exported = null;
        if (isset($files[self::EXPORTED]) && $files[self::EXPORTED]['usize'] <= Plugins::MAX_MANIFEST) {
            $exported = self::exportedRecord(json_decode(Zip::extract($bytes, $files[self::EXPORTED]), true));
        }
        $ignored = array_merge($unread, array_values(array_map(static fn (array $e): string => $e['shown'], array_diff_key($files, $write, [self::EXPORTED => true]))));
        return [null, ['id' => (string) $id, 'text' => $text, 'manifest' => $manifest, 'parts' => $parts, 'displays' => $displays, 'files' => $files, 'write' => $write, 'ignored' => $ignored, 'exported' => $exported]];
    }

    /**
     * The export's record as written by export(): {version: 1, parts: {name: sha256 of its file},
     * types: {id: sha256 of its declaration}}, or null when it is not of that form (nothing is read
     * from one in part).
     *
     * @return array{parts: array<string, string>, types: array<string, string>}|null
     */
    private static function exportedRecord(mixed $raw): ?array
    {
        if (!is_array($raw) || ($raw['version'] ?? null) !== 1) {
            return null;
        }
        $out = [];
        foreach (['parts', 'types'] as $what) {
            $list = $raw[$what] ?? [];
            if (!is_array($list) || ($list !== [] && array_is_list($list))) {
                return null;
            }
            $out[$what] = [];
            foreach ($list as $name => $hash) {
                if (!is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1 || preg_match('/^' . Plugins::ID . '$/D', (string) $name) !== 1) {
                    return null;
                }
                $out[$what][(string) $name] = $hash;
            }
        }
        return $out;
    }

    /** A type's declaration as the export's record hashes it (and the taking into the site compares it). */
    public static function typeHash(array $type): string
    {
        return hash('sha256', json_encode($type, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * The adding's check (plan) of a zip read (contents).
     *
     * @return array{0: ?array{0: int, 1: array<string, mixed>}, 1: ?array<string, mixed>}
     */
    private function planOf(string $bytes, string $id, string $text, array $manifest, array $parts, array $files, array $write, array $ignored, array $displays = []): array
    {
        $before = $this->plugins->addedOne($id);
        // The limits (the review of 2026-12-11, medium): its definitions and files, how many are added,
        // and all of them, the one of that id now left out (it is replaced).
        $limits = $this->limits + self::ADDED_LIMITS;
        // Its displays' definitions with its parts' (each a .wge, as addedNow() counts them).
        $definitions = array_sum(array_map(static fn (array $p): int => strlen($p['source']), [...array_values($parts), ...array_values($displays)]));
        $size = array_sum(array_map(static fn (string $name): int => (int) $files[$name]['usize'], array_keys($write)));
        [$count, $all, $allDefinitions] = $this->addedNow($id);
        $tooLarge = static fn (string $what, int $limit, string $message): array => [[413, ['ok' => false, 'reason' => 'too-large', 'what' => $what, 'limit' => $limit, 'message' => $message]], null];
        if ($definitions > $limits['definitions']) {
            return $tooLarge('definitions', $limits['definitions'], Words::say($displays === [] ? 'plugin-files.limit.definitions' : 'plugin-files.limit.definitions-displays', ['limit' => self::megabytes($limits['definitions'])]));
        }
        if ($size > $limits['plugin']) {
            return $tooLarge('plugin', $limits['plugin'], Words::say('plugin-files.limit.plugin', ['limit' => self::megabytes($limits['plugin'])]));
        }
        if ($before === null && ($count >= $limits['addedCount'] || $this->plugins->count() >= Plugins::MAX_PLUGINS)) {
            return [[409, ['ok' => false, 'reason' => 'too-many', 'limit' => $limits['addedCount'], 'message' => Words::say('plugin-files.limit.count', ['max' => $limits['addedCount']])]], null];
        }
        if ($all + $size > $limits['addedBytes'] || $allDefinitions + $definitions > $limits['addedDefinitions']) {
            return $tooLarge('added', $all + $size > $limits['addedBytes'] ? $limits['addedBytes'] : $limits['addedDefinitions'], Words::say('plugin-files.limit.added'));
        }
        $ruleCount = count($manifest['rules'] ?? []);
        if ($ruleCount > 0 && $this->plugins->addedRuleCount($id) + $ruleCount > $limits['addedRules']) {
            return [[409, ['ok' => false, 'reason' => 'too-many', 'what' => 'rules', 'limit' => $limits['addedRules'], 'message' => Words::say('plugin-files.limit.rules', ['max' => $limits['addedRules']])]], null];
        }
        // What becomes of it, tried with resolve() as it would be read (the one place the order of the
        // names is decided; the review of 2026-12-11, high). New here: off, any approval of its id
        // forgotten. An update: kept on with the same rights, else waits; refused when it would leave
        // any plugin that is on off (another's names taken, or its own parts stopped by a clash).
        $candidate = Plugins::candidate($id, $manifest, $parts, (string) $this->plugins->addedDir() . '/' . $id, $displays);
        $now = $this->plugins->resolve();
        $approvals = $this->plugins->approved();
        if ($before === null) {
            unset($approvals[$id]);
        }
        $wasOn = in_array($id, array_column(array_filter($now['list'], static fn (array $r): bool => $r['state'] === 'on'), 'id'), true);
        // One not on now never comes on by itself, nor keeps an approval while left off by a name taken
        // (the second review, 2026-12-11): this one, not on and updated to a version that would be in a
        // clash, is off, its approval forgotten; another approved and left off that this update would
        // let come on (a name freed) is off too, its approval forgotten, and the check says which
        // ("offToo"). Settled first: what the update would stop is judged as it would be then.
        $forget = [];
        if (!$wasOn && (array_column($this->plugins->resolve($approvals, [$id => $candidate])['list'], 'state', 'id')[$id] ?? null) === 'clash') {
            unset($approvals[$id]);
            $forget[] = $id;
        }
        [$tried, $others] = $this->plugins->comingOn($now, $approvals, [$id => $candidate], $id);
        $forget = [...$forget, ...$others];
        $after = array_column($tried['list'], 'state', 'id')[$id] ?? 'off';
        $stopped = Plugins::stopped($now, $tried);
        $stopped = array_values(array_filter($stopped, static fn (array $s): bool => $s['id'] !== $id || $after === 'clash'));
        if ($stopped !== []) {
            $s = $stopped[0];
            $message = $s['id'] === $id ? Words::say('plugin-files.clash.self', ['problem' => $s['problem']['message']]) : Words::say('plugin-files.clash.other', ['plugin' => $s['name'], 'problem' => $s['problem']['message']]);
            return [[409, ['ok' => false, 'reason' => 'clash', 'problem' => ['key' => $s['problem']['key'], 'message' => $message], 'message' => Words::say('plugin-files.clash.refused', ['problem' => $message])]], null];
        }
        $names = array_column($now['list'], 'name', 'id');
        $offToo = array_map(static fn (string $one): array => ['id' => $one, 'name' => (string) ($names[$one] ?? $one)], $others);
        // Pages that lose a part: those served before that are not after (it waits, or has them no more).
        $servedBefore = array_keys(array_filter($now['parts'], static fn (array $p): bool => $p['plugin'] === $id));
        $servedAfter = array_keys(array_filter($tried['parts'], static fn (array $p): bool => $p['plugin'] === $id));
        $gone = $wasOn ? array_values(array_diff($servedBefore, $servedAfter)) : [];
        $stopping = fn (): array => $this->api->pagesUsingParts(array_map('strval', $gone));
        $stops = $stopping();
        // Turned on later as the newest approval: what would keep it off (said, as enable() refuses it).
        $clashing = fn (): array => $after === 'on' ? [] : $this->plugins->clashesFor($id, $candidate);
        $clashes = $clashing();
        $approved = $approvals[$id] ?? null;
        // Its rules (nocode-plugins.md §5.9) as the list will say them (the data types by name), and what
        // this site's forms make of them now (a form not published, a field not there, a copy refused).
        $rules = isset($manifest['rules']) ? (array_column($tried['list'], null, 'id')[$id]['rules'] ?? $manifest['rules']) : null;
        $noting = fn (): array => $rules === null ? [] : $this->ruleNotes($manifest, $tried['data']);
        $ruleNotes = $noting();
        // An update of one with rules an admin turned off (A9; the review of #216, 中-1): what becomes of
        // them is said, and its new rules come in off (install()); each line of a rule that will be off says so.
        $ruleOffs = $before === null ? null : $this->ruleOffsOf($id, $before['manifest'], $manifest);
        if ($ruleOffs !== null && $rules !== null) {
            $offIds = array_column([...$ruleOffs['kept'], ...$ruleOffs['new']], 'id');
            $rules = array_map(static fn (array $r): array => in_array((string) $r['id'], $offIds, true) ? $r + ['off' => true] : $r, $rules);
        }
        $plan = [
            'id' => $id,
            'bytes' => $bytes,
            'files' => $files,
            'write' => $write,
            'update' => $before !== null,
            'plugin' => [
                'id' => $id,
                'name' => $manifest['name'],
                'description' => $manifest['description'] ?? '',
                'version' => $manifest['pluginVersion'] ?? '',
                'permissions' => Plugins::rights($manifest['permissions']),
                'parts' => array_map(static fn (array $p): array => ['name' => $p['name'], 'label' => $p['label'], 'slots' => $p['slots']], array_values($parts)),
                'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label']], $manifest['types'] ?? []),
                'media' => count(array_filter(array_keys($write), static fn (string $n): bool => str_starts_with($n, 'media/'))),
                // The other sites its parts and displays show or link to (the review of 2026-12-11; a
                // display links only, display-templates.md §6.2): said before it is added.
            ] + ($displays === [] ? [] : ['displays' => array_map(static fn (array $d): array => ['name' => $d['name'], 'label' => $d['label'], 'type' => $d['type']], array_values($displays))])
              + self::externalOf([...array_values($parts), ...array_values($displays)]) + ($rules === null ? [] : ['rules' => $rules]),
            'previous' => $before === null || $before['manifest'] === null ? null : ['name' => $before['manifest']['name'], 'version' => $before['manifest']['pluginVersion'] ?? ''],
            'after' => $after,
            'clashes' => $clashes,
            'stops' => $stops,
            'offToo' => $offToo,
            'ignored' => $ignored,
        ] + ($rules === null ? [] : ['ruleNotes' => $ruleNotes]) + ($ruleOffs === null ? [] : ['ruleOffs' => $ruleOffs]);
        // What it was judged by: what this site's forms make of its rules too (they change apart from it),
        // and its rules turned off (an admin may turn one meanwhile). Without rules, and without any turned
        // off, the fingerprint is as before. Its sentences in Japanese whatever the language of the request,
        // so that a check asked in one language and its adding in another agree (admin-english.md §31); those
        // turned off with it by their ids, as WGE's own are named in the reader's language (§38).
        [$clashesAsJudged, $notesAsJudged, $stopsAsJudged] = Words::now()->lang() === 'ja' ? [$clashes, $ruleNotes, $stops] : self::inJapanese(static fn (): array => [$clashing(), $noting(), $stopping()]);
        $plan['hash'] = hash('sha256', json_encode([hash('sha256', $bytes), $write, $before === null ? null : [$before['manifest'], array_map(static fn (array $p): string => (string) ($p['sha256'] ?? ''), $before['parts'])], $approved, $wasOn, $after, $clashesAsJudged, $stopsAsJudged, $others]
            + ($rules === null ? [] : [9 => $notesAsJudged]) + ($ruleOffs === null ? [] : [10 => $ruleOffs]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $plan['parts'] = $parts;
        $plan['displays'] = $displays;
        $plan['text'] = $text;
        $plan['forget'] = $forget;
        return [null, $plan];
    }

    /**
     * The hosts of other sites the parts show or link to (Plugins::hostOf), each once, sorted, 30 at
     * most ("external"), and how many more there are ("externalOthers"): past the 30, and those whose
     * names cannot be shown. None is ever left out without being counted.
     *
     * @return array{external: list<string>, externalOthers: int}
     */
    private static function externalOf(array $parts): array
    {
        $all = array_values(array_unique(array_merge([], ...array_map(static fn (array $p): array => $p['external'] ?? [], array_values($parts)))));
        $hosts = array_values(array_filter($all, static fn (string $h): bool => !str_starts_with($h, '?')));
        sort($hosts, SORT_STRING);
        return ['external' => array_slice($hosts, 0, 30), 'externalOthers' => count($all) - min(count($hosts), 30)];
    }

    /** What $say comes to with its words in Japanese, whatever the language of now: for what is compared, never shown. */
    private static function inJapanese(\Closure $say): array
    {
        $before = Words::speak(Words::in('ja'));
        try {
            return $say();
        } finally {
            Words::speak($before);
        }
    }

    private static function megabytes(int $bytes): string
    {
        return $bytes >= 1_048_576 ? rtrim(rtrim(number_format($bytes / 1_048_576, 1), '0'), '.') . ' MB' : Words::say('plugin-files.limit.bytes', ['size' => number_format($bytes)]);
    }

    /**
     * The plugins added from the screen now, but the one of $id (replaced when it is updated): how
     * many, their files' bytes together, and their definitions' (the .wge at the top of each folder).
     * Read from the folders, without following a link.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function addedNow(string $id): array
    {
        $added = (string) $this->plugins->addedDir();
        [$count, $bytes, $definitions] = [0, 0, 0];
        foreach (is_dir($added) && !is_link($added) ? (scandir($added) ?: []) : [] as $name) {
            $folder = $added . '/' . $name;
            if ($name === '' || $name[0] === '.' || $name === $id || is_link($folder) || !is_dir($folder)) {
                continue;
            }
            $count++;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isLink() || !$file->isFile()) {
                    continue;
                }
                $bytes += (int) $file->getSize();
                if ($file->getPath() === $folder && str_ends_with($file->getFilename(), '.wge')) {
                    $definitions += (int) $file->getSize();
                }
            }
        }
        return [$count, $bytes, $definitions];
    }

    /** What the admin is shown of a plan (never its bytes). */
    private static function said(array $plan): array
    {
        return ['plan' => $plan['hash']] + array_intersect_key($plan, array_flip(['plugin', 'update', 'previous', 'after', 'clashes', 'stops', 'offToo', 'ignored', 'ruleNotes', 'ruleOffs']));
    }

    /**
     * What an update does to the rules of $id an admin turned off one by one (A9, nocode-plugins.md §5.10;
     * the review of #216, 中-1), or null when it has none turned off (an update as before) or nothing is
     * to be said. They are kept by the rule's id: "kept", those of this version still off (the same id);
     * "gone", those of the version now that this one has not. Where any of its rules is turned off (one
     * of a version before too: a rule dropped, then brought back under another id, is caught so), "new",
     * the rules that run in this version and did not in the one now, come in off until an admin turns
     * them on (install()): those it adds, and those the plugin had off ("wasOff": no switch on the rules'
     * screen, so no admin could turn them off beforehand; the second review of #216, 低-1). One the
     * plugin has off in this version is left as it is: the update that turns it on is judged then. Each
     * a rule's id and label. Unreadable (a table of that name not as made here): none, as nothing can be
     * turned off then, and no plugin's rule runs (FormRules).
     *
     * @param array<string, mixed>|null $old the manifest of the version now (null: unreadable)
     * @param array<string, mixed> $new
     * @return array{kept: list<array{id: string, label: string}>, gone: list<array{id: string, label: string}>, new: list<array{id: string, label: string, wasOff?: true}>}|null
     */
    private function ruleOffsOf(string $id, ?array $old, array $new): ?array
    {
        try {
            $marks = $this->plugins->ruleOffs()[$id] ?? [];
        } catch (\Throwable $e) {
            error_log('wge: the plugins\' rules turned off could not be read: ' . $e->getMessage());
            return null;
        }
        if ($marks === []) {
            return null;
        }
        $shown = static fn (array $r): array => ['id' => (string) $r['id'], 'label' => (string) $r['label']];
        $was = [];
        foreach ($old['rules'] ?? [] as $r) {
            $was[(string) $r['id']] = $r;
        }
        $out = ['kept' => [], 'gone' => [], 'new' => []];
        $now = [];
        foreach ($new['rules'] ?? [] as $r) {
            $rule = (string) $r['id'];
            $now[$rule] = true;
            if (isset($marks[$rule])) {
                $out['kept'][] = $shown($r);
            } elseif (($r['enabled'] ?? true) !== false && (!isset($was[$rule]) || ($was[$rule]['enabled'] ?? true) === false)) {
                $out['new'][] = $shown($r) + (isset($was[$rule]) ? ['wasOff' => true] : []);
            }
        }
        foreach ($was as $rule => $r) {
            if (isset($marks[$rule]) && !isset($now[(string) $rule])) {
                $out['gone'][] = $shown($r);
            }
        }
        return $out === ['kept' => [], 'gone' => [], 'new' => []] ? null : $out;
    }

    /**
     * What this site makes of a plugin's rules (nocode-plugins.md §5.9), each a sentence naming the rule:
     * where the site takes no forms, that they never run; else what they name that the site's published
     * forms and data types have not (FormRules::pluginRefs), the plugin's own types counted as there.
     *
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    private function ruleNotes(array $manifest, ?Data $data): array
    {
        if ($this->forms === null) {
            return [Words::say('plugin-files.rules.no-forms')];
        }
        $types = $data?->forEditor() ?? [];
        $have = array_column($types, 'id');
        foreach (isset($manifest['types']) ? Data::fromDeclaration(['version' => 1, 'types' => $manifest['types']])->forEditor() : [] as $own) {
            if (!in_array($own['id'], $have, true)) {
                $types[] = $own;
            }
        }
        $fields = array_map(static fn (array $f): array => $f['fields'], ($this->forms)());
        $out = [];
        foreach (FormRules::pluginRefs($manifest['rules'], $fields, $types) as $i => $problems) {
            foreach ($problems as $p) {
                $out[] = Words::say('plugin-files.rules.note', ['label' => $manifest['rules'][$i]['label'], 'problem' => $p['message']]);
            }
        }
        // A condition that reads an e-mail address or a telephone number field: never copied, yet read
        // (which rule runs may tell some of it; the review of ⑤b, 7).
        foreach ($manifest['rules'] as $rule) {
            $said = [];
            foreach ($rule['if']['all'] ?? $rule['if']['any'] ?? [] as $c) {
                foreach ($fields[$rule['on']['form']] ?? [] as $f) {
                    if ($f['name'] === $c['field'] && in_array($f['type'], FormRules::PRIVATE, true) && !isset($said[$f['name']])) {
                        $said[$f['name']] = true;
                        $out[] = Words::say($f['type'] === 'email' ? 'plugin-files.rules.reads-email' : 'plugin-files.rules.reads-phone', ['label' => $rule['label'], 'field' => $f['label']]);
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Writes the plugin of a plan in plugins-added/<id>/: a new folder of a name starting with "."
     * (never read as a plugin) with each file the plan names, as checked, then put in place of the
     * one before at once. A plugin new here forgets any approval of its id (one deleted before, or
     * an operator's of that id taken away): it is off until an admin turns it on. One that was on
     * stays on with the same rights, and the pages are written with its new parts. An update of one with
     * rules an admin turned off has the rules it adds turned off too (plan()'s "ruleOffs").
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function install(array $plan): array
    {
        $added = (string) $this->plugins->addedDir();
        $target = $added . '/' . $plan['id'];
        if (is_link($target) || (file_exists($target) && !is_dir($target))) {
            return [409, ['ok' => false, 'reason' => 'storage', 'message' => Words::say(self::MESSAGES['storage'])]];
        }
        $temp = $added . '/.new-' . bin2hex(random_bytes(8));
        $marked = [];
        try {
            if (!@mkdir($temp, 0775)) {
                throw new \RuntimeException('cannot make ' . $temp);
            }
            foreach ($plan['write'] as $name => $hash) {
                $bytes = Zip::extract($plan['bytes'], $plan['files'][$name]);
                // The bytes checked: the plugin.json and parts by their whole hash, a picture by its name's.
                $sum = hash('sha256', $bytes);
                if (str_starts_with($name, 'media/') ? substr($sum, 0, 16) !== $hash : $sum !== $hash) {
                    throw new \RuntimeException('a file of the zip is not as it was checked: ' . $name);
                }
                if (str_starts_with($name, 'media/') && !is_dir($temp . '/media') && !@mkdir($temp . '/media', 0775)) {
                    throw new \RuntimeException('cannot make ' . $temp . '/media');
                }
                if (@file_put_contents($temp . '/' . $name, $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException('cannot write ' . $name);
                }
            }
            // What was checked, beside the files (Plugins::CHECKED, a name no zip writes): opening the
            // site reads this, not the definitions and pictures (the review of 2026-12-11, medium).
            $record = Plugins::checkedRecord($plan['text'], $plan['parts'], $temp, $plan['displays'] ?? []);
            if (@file_put_contents($temp . '/' . Plugins::CHECKED, $record) !== strlen($record)) {
                throw new \RuntimeException('cannot write ' . Plugins::CHECKED);
            }
            // The new rules of one with rules turned off come in off (plan(); the review of #216, 中-1):
            // marked before the folder is put in place, so that no request reads them on meanwhile.
            $at = ($this->now !== null ? ($this->now)() : time()) * 1000;
            foreach ($plan['ruleOffs']['new'] ?? [] as $r) {
                $this->plugins->setRuleOff($plan['id'], $r['id'], true, $at);
                $marked[] = $r['id'];
            }
            $old = null;
            if (is_dir($target)) {
                $old = $added . '/.old-' . bin2hex(random_bytes(8));
                if (!@rename($target, $old)) {
                    throw new \RuntimeException('cannot move ' . $target . ' aside');
                }
            }
            if (!@rename($temp, $target)) {
                if ($old !== null) {
                    @rename($old, $target);
                }
                throw new \RuntimeException('cannot put ' . $target . ' in place');
            }
        } catch (\Throwable $e) {
            self::removeTree($temp);
            // Not added: the rules marked for it are as they were (none of them was turned off before).
            foreach ($marked as $rule) {
                try {
                    $this->plugins->setRuleOff($plan['id'], $rule, false, 0);
                } catch (\Throwable) {
                    // Left off: a rule of that id, if a version brings one, comes in off (the safe side).
                }
            }
            error_log('wge: a plugin was not added: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say(self::MESSAGES['storage'])]];
        }
        if ($old !== null) {
            self::removeTree($old);
        }
        if (!$plan['update']) {
            $this->plugins->forget($plan['id']);
            // A plugin added anew starts as new: none of its rules turned off (nocode-plugins.md §5.9, A9).
            $this->plugins->forgetRuleOffs($plan['id']);
        }
        // The approvals of those that would come on by themselves, or stay approved in a clash (plan()).
        foreach ($plan['forget'] as $one) {
            $this->plugins->forget($one);
        }
        $this->plugins->reread();
        // One that was on (approved) is written with its new parts and pictures, or without them as it waits.
        if ($plan['update'] && $this->plugins->approvedFor($plan['id']) !== null) {
            $this->api->pluginsChanged();
        }
        return [200, ['ok' => true, 'id' => $plan['id'], 'plugins' => $this->api->pluginList()]];
    }

    /**
     * POST …/<id>/delete: takes a plugin added from the screen away (its folder, and what was approved
     * for it). One that is on is turned off first (the check before it says which pages use its
     * parts); one the operator put, or WebGenEngine's own, is never taken away here.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function delete(string $id): array
    {
        return $this->locked(function () use ($id): array {
            // Judged with the folders as they are now, holding the lock (locked(); the review of 2026-12-11).
            if ($this->plugins->addedOne($id) === null) {
                return [404, ['ok' => false, 'reason' => 'not-found']];
            }
            foreach ($this->plugins->resolve()['list'] as $row) {
                if ($row['id'] === $id && $row['state'] === 'on') {
                    return [409, ['ok' => false, 'reason' => 'on', 'message' => Words::say(self::MESSAGES['on'])]];
                }
            }
            $added = (string) $this->plugins->addedDir();
            $target = $added . '/' . $id;
            $old = $added . '/.old-' . bin2hex(random_bytes(8));
            if (is_link($target) || !is_dir($target) || !@rename($target, $old)) {
                return [500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say(self::MESSAGES['storage'])]];
            }
            self::removeTree($old);
            $this->plugins->forget($id);
            $this->plugins->forgetRuleOffs($id);
            $this->plugins->reread();
            return [200, ['ok' => true, 'deleted' => $id, 'plugins' => $this->api->pluginList()]];
        });
    }

    /**
     * Runs $change holding plugins-added/.lock (Plugins::locked, as turning one on or off does): one
     * change at a time (a second waits, then finds its plan changed), the folders read again first and
     * what this request had of them forgotten. The folder is made here when it is not there yet. What
     * a change stopped halfway left there is taken away first (sweep()).
     *
     * @param \Closure(): array{0: int, 1: array<string, mixed>} $change
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(\Closure $change): array
    {
        $added = (string) $this->plugins->addedDir();
        $cannot = [500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say(self::MESSAGES['storage'])]];
        if (is_link($added) || (file_exists($added) && !is_dir($added)) || (!is_dir($added) && !@mkdir($added, 0775, true))) {
            return $cannot;
        }
        return $this->plugins->locked(function () use ($change, $added): array {
            self::sweep($added);
            $this->api->pluginsRead();
            return $change();
        }, $cannot);
    }

    /**
     * Takes away what a change stopped halfway left in plugins-added/ (nocode-plugins.md §4.7, v1's A10):
     * a new version written beside the folders (".new-<16 hex>") or the one before moved aside
     * (".old-<16 hex>"), when the process was cut short before it took them away itself. Only names of
     * that shape, and only here, holding the lock (no change is half way then); a link of that name is
     * taken away as a link, never followed. Returns the names taken away.
     *
     * @return list<string>
     */
    private static function sweep(string $added): array
    {
        $gone = [];
        foreach (is_dir($added) && !is_link($added) ? (scandir($added) ?: []) : [] as $name) {
            if (preg_match('/^\.(?:new|old)-[0-9a-f]{16}$/D', $name) !== 1) {
                continue;
            }
            self::removeTree($added . '/' . $name);
            if (!file_exists($added . '/' . $name) && !is_link($added . '/' . $name)) {
                $gone[] = $name;
            }
        }
        if ($gone !== []) {
            error_log('wge: took away what an adding of plugins left halfway: ' . implode(', ', $gone));
        }
        return $gone;
    }

    /** Removes a folder this made (and what is in it), never following a link out of it. */
    private static function removeTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            if (is_link($dir) || is_file($dir)) {
                @unlink($dir);
            }
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                self::removeTree($path);
            }
        }
        @rmdir($dir);
    }
}
