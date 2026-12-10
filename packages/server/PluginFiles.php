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

use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

final class PluginFiles
{
    /**
     * What a plugin's zip may hold (Zip::read's limits, lower): its bytes (also within what this PHP
     * takes, limit()), files, one file (a picture at most, Api::MAX_IMAGE) and all opened.
     */
    private const LIMITS = ['bytes' => 8_388_608, 'entries' => 200, 'entryBytes' => Api::MAX_IMAGE, 'totalBytes' => 33_554_432];
    /** The words of a refusal the screen shows as they are (each ends with "。", wording.md §3.6). */
    public const MESSAGES = [
        'scripts' => 'スクリプトを含むプラグインは、画面からインポートできません。サーバー管理者がサーバーに置きます。',
        'reserved-id' => 'サーバー管理者が置いたプラグインか、WebGenEngine に同梱のプラグインと同じ id のため、インポートできません。',
        'manifest' => 'zip に plugin.json がありません。プラグインのフォルダ（plugin.json のあるフォルダ）ごと圧縮した zip を選択してください。',
        'on' => '有効なプラグインは削除できません。先に「無効にする」を押してください。',
        'storage' => 'プラグインのフォルダに書き込めませんでした。サーバー管理者に、データのフォルダの plugins-added を確認するよう依頼してください。',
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
        if ($body === '' && (int) ($headers['content-length'] ?? 0) > 0) {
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

    /** What an export may take: the parts people made (only published ones go), the data types of types.json. */
    private function info(): array
    {
        $parts = [];
        foreach ($this->api->userPartsForExport() as $p) {
            $parts[] = ['name' => $p['name'], 'label' => $p['label'], 'published' => $p['published'], 'types' => $p['source'] === null ? [] : $this->typesIn((string) $p['source'])];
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
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'id', 'message' => '英小文字で始まる英小文字・数字・ハイフン 32 文字までにしてください（WebGenEngine に同梱のプラグインの id は使えません）']]];
        }
        $wanted = ['parts' => $input['parts'] ?? [], 'types' => $input['types'] ?? []];
        foreach ($wanted as $list) {
            if (!is_array($list) || !array_is_list($list) || array_filter($list, 'is_string') !== $list || count(array_unique($list)) !== count($list)) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
        }
        if ($wanted['parts'] === [] && $wanted['types'] === []) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'parts', 'message' => 'エクスポートする共通パーツかデータの種類を 1 つ以上選んでください']]];
        }
        $ours = array_column($this->api->userPartsForExport(), null, 'name');
        $parts = [];
        $files = [];
        foreach ($wanted['parts'] as $name) {
            $part = $ours[$name] ?? null;
            if ($part === null || $part['source'] === null) {
                return [422, ['ok' => false, 'reason' => 'part', 'part' => $name, 'message' => $part === null ? "共通パーツ「{$name}」がありません。" : "共通パーツ「{$part['label']}」はまだ公開していません。公開してからエクスポートしてください。"]];
            }
            try {
                $doc = $this->format->parse((string) $part['source']);
            } catch (SourceError) {
                return [422, ['ok' => false, 'reason' => 'part', 'part' => $name, 'message' => "共通パーツ「{$part['label']}」の公開中の内容を読み込めません。"]];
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
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => 'types', 'message' => 'サイトのデータの種類（types.json）に無いものがあります']]];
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
        $entries[] = ['README.txt', self::readme($manifest)];
        $zip = Zip::build($entries, $this->now !== null ? ($this->now)() : time(), $this->timeZone);
        if (strlen($zip) > $this->limit()) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'bytes' => strlen($zip), 'limit' => $this->limit()]];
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

    /** The zip's README.txt, for whoever opens it (in Japanese; the files are named as written). */
    private static function readme(array $m): string
    {
        $lines = [
            "WebGenEngine のプラグイン「{$m['name']}」（id: {$m['id']}、バージョン {$m['pluginVersion']}）",
            '',
            'このプラグインに入っているもの:',
        ];
        foreach ($m['parts'] ?? [] as $p) {
            $lines[] = "- 共通パーツ「{$p['label']}」（{$p['file']}）";
        }
        foreach ($m['types'] ?? [] as $t) {
            $lines[] = "- データの種類「{$t['label']}」";
        }
        return implode("\n", [
            ...$lines,
            '',
            '別のサイトで使うには: WebGenEngine の「ページ一覧」→「プラグイン」→「プラグインをインポート」で、',
            'この zip をそのまま選択します。必要な権限を確認してから有効にしてください。',
            '',
            'ファイルの構成（開発者向け）: plugin.json がプラグインの宣言、*.wge が共通パーツの定義（ページと同じソース）、',
            'media/ が共通パーツの使う画像です。スクリプトは含みません。',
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
        $refuse = static fn (int $status, string $reason, array $more = []): array => [[$status, ['ok' => false, 'reason' => $reason] + $more + (isset(self::MESSAGES[$reason]) ? ['message' => self::MESSAGES[$reason]] : [])], null];
        if (!isset($files['plugin.json'])) {
            return $refuse(422, 'manifest');
        }
        $invalid = static fn (string $key, string $message): array => [[422, ['ok' => false, 'reason' => 'invalid', 'problem' => ['key' => $key, 'message' => $message]]], null];
        if ($files['plugin.json']['usize'] > Plugins::MAX_MANIFEST) {
            return $invalid('plugin.json', '64 KB までにしてください');
        }
        $text = Zip::extract($bytes, $files['plugin.json']);
        $raw = json_decode($text, true);
        $id = is_array($raw) && is_string($raw['id'] ?? null) && preg_match('/^' . Plugins::ID . '$/D', $raw['id']) === 1 ? $raw['id'] : null;
        if ($id === null && is_array($raw) && !array_key_exists('scripts', $raw)) {
            return $invalid('id', '英小文字で始まる英小文字・数字・ハイフン 32 文字までにしてください');
        }
        // Scripts never come in this way (the reader refuses them too, Plugins::decode).
        [$manifest, $problem] = Plugins::decode((string) $id, $text, true);
        if ($problem !== null) {
            return $problem[0] === 'scripts' ? $refuse(422, 'scripts') : $invalid($problem[0], $problem[1]);
        }
        $by = $this->plugins->reservedBy($id);
        if ($by !== null) {
            return $refuse(409, 'reserved-id', ['by' => $by]);
        }
        $read = static function (string $name) use ($files, $bytes): string|false|null {
            if (!isset($files[$name])) {
                return null;
            }
            return $files[$name]['usize'] > Api::MAX_IMAGE ? false : Zip::extract($bytes, $files[$name]);
        };
        [$problem, $parts] = Plugins::readParts($manifest, $read, $this->format);
        if ($problem !== null) {
            return $invalid($problem[0], $problem[1]);
        }
        // What is written: plugin.json, the parts' files and the pictures they link to; nothing else.
        $write = ['plugin.json' => hash('sha256', $text)];
        foreach ($parts as $part) {
            $write[$part['file']] = hash('sha256', $part['source']);
            foreach (array_keys($part['media']) as $name) {
                $write['media/' . $name] = substr((string) $name, 0, 16);
            }
        }
        $ignored = array_merge($unread, array_values(array_map(static fn (array $e): string => $e['shown'], array_diff_key($files, $write))));
        // What becomes of the one of that id now, added before: kept on with the same rights, else waits.
        $before = $this->plugins->addedOne($id);
        $approved = $before === null ? null : $this->plugins->approvedFor($id);
        $wasOn = false;
        foreach ($this->plugins->resolve()['list'] as $row) {
            $wasOn = $wasOn || ($row['id'] === $id && $row['state'] === 'on');
        }
        $after = $approved === null ? 'off' : (Plugins::sameRights($approved, $manifest['permissions']) ? 'on' : 'changed');
        // Pages that lose a part: those of the one before that this one has not, or all of them when it waits.
        $gone = !$wasOn ? [] : ($after === 'on' ? array_values(array_diff(array_keys($before['parts']), array_keys($parts))) : array_keys($before['parts']));
        $clashes = $this->plugins->clashesFor($id, $manifest, $parts);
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
                'permissions' => array_map(static fn (string $r): array => ['id' => $r, 'label' => Plugins::RIGHTS[$r]], $manifest['permissions']),
                'parts' => array_map(static fn (array $p): array => ['name' => $p['name'], 'label' => $p['label'], 'slots' => $p['slots']], array_values($parts)),
                'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label']], $manifest['types'] ?? []),
                'media' => count(array_filter(array_keys($write), static fn (string $n): bool => str_starts_with($n, 'media/'))),
            ],
            'previous' => $before === null || $before['manifest'] === null ? null : ['name' => $before['manifest']['name'], 'version' => $before['manifest']['pluginVersion'] ?? ''],
            'after' => $after,
            'clashes' => $clashes,
            'stops' => $this->api->pagesUsingParts(array_map('strval', $gone)),
            'ignored' => $ignored,
        ];
        $plan['hash'] = hash('sha256', json_encode([hash('sha256', $bytes), $write, $before === null ? null : [$before['manifest'], array_map(static fn (array $p): string => hash('sha256', $p['source']), $before['parts'])], $approved, $wasOn, $after, $clashes, $plan['stops']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return [null, $plan];
    }

    /** What the admin is shown of a plan (never its bytes). */
    private static function said(array $plan): array
    {
        return ['plan' => $plan['hash']] + array_intersect_key($plan, array_flip(['plugin', 'update', 'previous', 'after', 'clashes', 'stops', 'ignored']));
    }

    /**
     * Writes the plugin of a plan in plugins-added/<id>/: a new folder of a name starting with "."
     * (never read as a plugin) with each file the plan names, as checked, then put in place of the
     * one before at once. A plugin new here forgets any approval of its id (one deleted before, or
     * an operator's of that id taken away): it is off until an admin turns it on. One that was on
     * stays on with the same rights, and the pages are written with its new parts.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function install(array $plan): array
    {
        $added = (string) $this->plugins->addedDir();
        $target = $added . '/' . $plan['id'];
        if (is_link($target) || (file_exists($target) && !is_dir($target))) {
            return [409, ['ok' => false, 'reason' => 'storage', 'message' => self::MESSAGES['storage']]];
        }
        $temp = $added . '/.new-' . bin2hex(random_bytes(8));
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
            error_log('wge: a plugin was not added: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => self::MESSAGES['storage']]];
        }
        if ($old !== null) {
            self::removeTree($old);
        }
        if (!$plan['update']) {
            $this->plugins->forget($plan['id']);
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
        if ($this->plugins->addedOne($id) === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        return $this->locked(function () use ($id): array {
            foreach ($this->plugins->resolve()['list'] as $row) {
                if ($row['id'] === $id && $row['state'] === 'on') {
                    return [409, ['ok' => false, 'reason' => 'on', 'message' => self::MESSAGES['on']]];
                }
            }
            $added = (string) $this->plugins->addedDir();
            $target = $added . '/' . $id;
            $old = $added . '/.old-' . bin2hex(random_bytes(8));
            if (is_link($target) || !is_dir($target) || !@rename($target, $old)) {
                return [500, ['ok' => false, 'reason' => 'storage', 'message' => self::MESSAGES['storage']]];
            }
            self::removeTree($old);
            $this->plugins->forget($id);
            $this->plugins->reread();
            return [200, ['ok' => true, 'deleted' => $id, 'plugins' => $this->api->pluginList()]];
        });
    }

    /**
     * Runs $change holding plugins-added/.lock: one adding or deleting at a time (a second waits,
     * then finds its plan changed). The folder is made here when it is not there yet.
     *
     * @param \Closure(): array{0: int, 1: array<string, mixed>} $change
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(\Closure $change): array
    {
        $added = (string) $this->plugins->addedDir();
        if (is_link($added) || (file_exists($added) && !is_dir($added)) || (!is_dir($added) && !@mkdir($added, 0775, true))) {
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => self::MESSAGES['storage']]];
        }
        $lock = @fopen($added . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => self::MESSAGES['storage']]];
        }
        try {
            return $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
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
