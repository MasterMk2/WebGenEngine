<?php
// Plugins (docs/design/plugins.md): folders the site's operator puts in WGE_DATA/plugins/<id>/,
// each with a plugin.json declaring what it adds and the rights it asks for. A plugin does nothing
// until an admin turns it on, approving those rights; when the rights it declares change, it waits
// for a new approval. Nothing in a plugin is ever run by the server. A plugin adds data types
// (data.md), parts pages place (共通パーツ, nocode-plugins.md §4) and scripts that run in the
// browsers of the site's visitors (plugins.md §8), each with the right it needs. On its own
// (standalone-entry.php) the plugins that come with WGE are listed too, without being copied
// (plugins.md §9); a plugin is WGE's own only while its bytes are those WGE ships (BUNDLED).
// Admins may add plugins without scripts from the screen (PluginFiles.php, nocode-plugins.md §4.4):
// those are kept apart in WGE_DATA/plugins-added/<id>/, and one read from there never has scripts,
// whatever its plugin.json says (the owner's decision of 2026-12-11; foundation.md §1).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\Document;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

final class Plugins
{
    /** A plugin's id: its folder's name. */
    public const ID = '[a-z][a-z0-9-]{0,31}';
    private const MAX_PLUGINS = 50;
    public const MAX_MANIFEST = 65_536;
    private const MAX_NAME = 60;
    private const MAX_DESCRIPTION = 300;
    private const VERSION = '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,31}$/D';
    private const KEYS = ['version', 'id', 'name', 'description', 'pluginVersion', 'permissions', 'types', 'scripts', 'parts'];
    /** A script is a file in the plugin's own folder (no folders below it), run on the pages it is for. */
    private const SCRIPT_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.js$/D';
    /** Which pages a script goes in: those with a list of data, those with a menu that folds (plugins.md §8). */
    private const SCRIPT_ON = ['collection', 'nav'];
    private const MAX_SCRIPTS = 5;
    private const MAX_SCRIPT_BYTES = 262_144;

    /** A part's definition: a .wge file in the plugin's own folder (nocode-plugins.md §4.2). */
    public const PART_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.wge$/D';
    public const MAX_PARTS = 20;
    public const MAX_PART_BYTES = 262_144;
    /** A part's name to show and each slot's, as a part the site's people make (Api::MAX_PART_LABEL). */
    private const MAX_PART_LABEL = 40;
    private const MAX_SLOTS = 50;
    /** A picture or PDF a part links to, in the plugin's media/: named as Api names the files it keeps. */
    public const MEDIA_FILE = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    private const MEDIA_REF = '#^\.\./media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))$#D';
    public const MAX_MEDIA = 50;
    /** Where the plugins admins added from the screen are kept, beside the operator's plugins/. */
    public const ADDED = 'plugins-added';

    /**
     * The rights a plugin may ask for, in the words the admin reads before turning it on. The
     * words are WGE's, never the plugin's, so a plugin cannot describe its rights as less than they are.
     */
    public const RIGHTS = [
        'data-types' => '独自のデータの種類を追加し、画面でデータを 1 件ずつ入力して公開できるようにします。データの種類を追加するだけで、ほかのデータは読みません',
        'viewer-script' => 'サイトを見る人のブラウザで、このプラグインのスクリプトを動かします。スクリプトはそのページの内容を読み書きでき、ログインしている人が公開ページを開いたときにも動きます。読み込めるのは、このプラグインのファイルだけです',
        'parts' => 'ページに置ける共通パーツを追加します。共通パーツはこのサイトの部品（見出し・文章・ボタン・画像など）を組み合わせたもので、スクリプトは含みません。共通パーツが使う画像は、サイトの画像に追加されます',
    ];

    /**
     * The plugins that come with WGE (packages/plugins/<id>/, plugins.md §9): the SHA-256 of each of
     * their files as WGE ships them. A plugin with one of these ids whose plugin.json and scripts are
     * exactly these bytes is WGE's own, read from WGE's folder or from a copy the operator put in
     * plugins/; with one byte changed it is not. Only WGE's own may run its scripts on a site that
     * shares the editor's origin when the operator did not allow scripts there (standalone.md §8.3).
     * test-standalone.php checks these against the files, so a change to a file is made here too.
     */
    public const BUNDLED = [
        'collection-filter' => [
            'plugin.json' => '222aa272b02c1257e789d72eaff555da073d43dc49ecb7ec05b70b981a6b65c0',
            'filter.js' => '18b30ada3523f64014a806e4c9f62099b00a375161b57e02caa30e13f4a6923c',
        ],
        'nav-menu' => [
            'plugin.json' => '4d11a81e743233cedc9a1d5d3afaad6a33791840679034405649b727e3392743',
            'menu.js' => 'edfa0c27881ee65cd5363871e1cd0aa6891c1311bea3f6d1d2f7b07fed8c59f2',
        ],
    ];

    /** @var list<array<string, mixed>> the plugins as read, by id (read()) */
    private array $found;

    /**
     * @param list<array<string, mixed>> $base the types of types.json, which come first and always win
     */
    private function __construct(
        private readonly PDO $db,
        private readonly string $dir,
        private readonly array $base,
        private readonly ?string $bundled,
        private readonly bool $onlyBundled,
        private readonly ?string $added,
        private readonly ?SourceFormat $format,
    ) {
        $this->found = $this->readAll();
    }

    /**
     * Reads every plugin in $dir (its plugin.json, and the parts' files it names). A plugin that
     * cannot be read is listed with why, and never turns on; the others are not affected. $base is
     * the decoded types.json, already read by Data::fromDeclaration, or null.
     *
     * $bundled is WGE's own folder of plugins (packages/plugins), read where WGE runs on its own: each
     * of its plugins is listed too, unless the operator's folder has one of the same id, which is
     * used in its place (plugins.md §9). Null: the operator's folder only, as before.
     *
     * $onlyBundled: the site shares the editor's origin and the operator did not allow scripts there
     * (standalone.md §8.3). A plugin with scripts that is not WGE's own then is not turned on, and one
     * with the id of WGE's own whose bytes are not those any more is "held": it writes nothing. WGE's
     * own scripts are written with the very bytes checked here.
     *
     * $added is the folder of the plugins admins added from the screen (ADDED, nocode-plugins.md
     * §4.4), read where WGE runs on its own: listed after the operator's and WGE's own, never in
     * place of one of the same id. $format reads the parts' definitions; without it (behind a front,
     * where a source with a Part is refused, §8 の 14) a plugin with parts cannot be read.
     */
    public static function open(PDO $db, string $dir, ?array $base, ?string $bundled = null, bool $onlyBundled = false, ?string $added = null, ?SourceFormat $format = null): self
    {
        $db->exec('CREATE TABLE IF NOT EXISTS plugin_state (
            id TEXT PRIMARY KEY,
            permissions TEXT NOT NULL,
            approved_at INTEGER NOT NULL
        )');
        return new self($db, $dir, $base['types'] ?? [], $bundled, $onlyBundled, $added, $format);
    }

    /**
     * Reads the folders again (after a plugin was added, updated or deleted from the screen), so that
     * what is resolved and written next is what is there now.
     */
    public function reread(): void
    {
        $this->found = $this->readAll();
    }

    /** @return list<array<string, mixed>> */
    private function readAll(): array
    {
        $found = [];
        foreach (self::folders($this->dir) as $name) {
            if (count($found) === self::MAX_PLUGINS) {
                error_log('wge: more than ' . self::MAX_PLUGINS . ' plugins; the rest are left out');
                break;
            }
            $found[$name] = $this->read($this->dir, $name, 'operator');
        }
        foreach ($this->bundled === null ? [] : self::folders($this->bundled) as $name) {
            $found[$name] ??= $this->read($this->bundled, $name, 'wge');
        }
        foreach ($this->added === null ? [] : self::folders($this->added) as $name) {
            // The operator's and WGE's own come first (plugins.md §9.2): one added of the same id
            // is not used. The screen refuses to add one (PluginFiles), so only a later one does so.
            if (isset($found[$name]) || isset(self::BUNDLED[$name])) {
                error_log('wge: the plugin ' . $name . ' added from the screen has the id of the operator\'s or WebGenEngine\'s own; it is not used');
                continue;
            }
            if (count($found) >= self::MAX_PLUGINS) {
                error_log('wge: more than ' . self::MAX_PLUGINS . ' plugins; the rest are left out');
                break;
            }
            $found[$name] = $this->read($this->added, $name, 'added');
        }
        ksort($found, SORT_STRING);
        return array_values($found);
    }

    /** @return list<string> the folders in $dir by name, not those whose names start with "." */
    private static function folders(string $dir): array
    {
        $names = is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [];
        sort($names, SORT_STRING);
        return array_values(array_filter($names, static fn (string $n): bool => $n !== '' && $n[0] !== '.' && is_dir($dir . '/' . $n)));
    }

    /** Whether the plugin $id is WGE's own (BUNDLED): its bytes are, wherever it was read from. */
    public function isBundled(string $id): bool
    {
        return ($this->find($id)['bundled'] ?? null) === true;
    }

    /** The folder of the plugins admins add from the screen, where they may be (null: none here). */
    public function addedDir(): ?string
    {
        return $this->added;
    }

    /** Whether parts' definitions are read here (the site on its own). */
    public function readsParts(): bool
    {
        return $this->format !== null;
    }

    /** The types of types.json (an export offers those, never a plugin's). @return list<array<string, mixed>> */
    public function baseTypes(): array
    {
        return $this->base;
    }

    /**
     * Whose the id $id is when a plugin of it may not be added from the screen: "operator" (a folder
     * of that name in the operator's plugins/, read or not) or "wge" (one of WebGenEngine's own, the
     * folder given or not); null when it may be. One added before is not either.
     */
    public function reservedBy(string $id): ?string
    {
        if (is_dir($this->dir . '/' . $id) || is_link($this->dir . '/' . $id)) {
            return 'operator';
        }
        if (isset(self::BUNDLED[$id]) || ($this->bundled !== null && is_dir($this->bundled . '/' . $id))) {
            return 'wge';
        }
        return null;
    }

    /** The plugin added from the screen as read, or null (none of that id, or another's). @return array<string, mixed>|null */
    public function addedOne(string $id): ?array
    {
        $p = $this->find($id);
        return $p !== null && $p['from'] === 'added' ? $p : null;
    }

    /** Forgets what was approved for $id (a plugin added anew, or deleted): it waits for an admin again. */
    public function forget(string $id): void
    {
        $this->db->prepare('DELETE FROM plugin_state WHERE id = ?')->execute([$id]);
    }

    /** The rights approved for $id, or null when none were. @return list<string>|null */
    public function approvedFor(string $id): ?array
    {
        return $this->approved()[$id] ?? null;
    }

    /**
     * A plugin as read: its manifest or why it cannot be read, where it is and from whom (the
     * operator's plugins/, WGE's own folder, or added from the screen), its parts; for an id of
     * BUNDLED, whether its files are those bytes, with its scripts' bytes kept when they are.
     *
     * @return array<string, mixed>
     */
    private function read(string $dir, string $name, string $from): array
    {
        $read = $this->readManifest($dir, $name, $from);
        $text = $read['text'] ?? null;
        unset($read['text']);
        $plugin = $read + ['dir' => $dir . '/' . $name, 'from' => $from, 'wge' => $from === 'wge', 'bundled' => null, 'bytes' => [], 'parts' => $read['parts'] ?? []];
        if (!isset(self::BUNDLED[$name]) || $from === 'added') {
            return $plugin;
        }
        $plugin['bundled'] = false;
        $want = self::BUNDLED[$name];
        $scripts = array_column($plugin['manifest']['scripts'] ?? [], 'file');
        // The plugin.json that was read (its text, not the file again), then each script it names.
        if ($text === null || count($scripts) + 1 !== count($want) || !hash_equals($want['plugin.json'], hash('sha256', $text))) {
            return $plugin;
        }
        $bytes = [];
        foreach ($scripts as $file) {
            $got = isset($want[$file]) && $file !== 'plugin.json' ? @file_get_contents($dir . '/' . $name . '/' . $file) : false;
            if ($got === false || !hash_equals($want[$file], hash('sha256', $got))) {
                return $plugin;
            }
            $bytes[$file] = $got;
        }
        return ['bundled' => true, 'bytes' => $bytes] + $plugin;
    }

    /** @return array<string, mixed> the plugin.json as read, with its text and its parts */
    private function readManifest(string $dir, string $name, string $from): array
    {
        $broken = static fn (string $key, string $message): array => ['id' => $name, 'manifest' => null, 'problem' => ['key' => $key, 'message' => $message]];
        if (preg_match('/^' . self::ID . '$/D', $name) !== 1) {
            return $broken('id', 'フォルダの名前は、英小文字で始まる英小文字・数字・ハイフン 32 文字までにしてください');
        }
        if (is_link($dir . '/' . $name)) {
            return $broken('id', 'リンクではなく、フォルダそのものを置いてください');
        }
        $file = $dir . '/' . $name . '/plugin.json';
        if (!is_file($file) || is_link($file)) {
            return $broken('plugin.json', 'plugin.json がありません');
        }
        if (filesize($file) > self::MAX_MANIFEST) {
            return $broken('plugin.json', '64 KB までにしてください');
        }
        $text = (string) file_get_contents($file);
        [$manifest, $problem] = self::decode($name, $text, $from === 'added');
        if ($problem !== null) {
            return $broken($problem[0], $problem[1]);
        }
        // The scripts must be there, as files of the folder itself.
        foreach ($manifest['scripts'] ?? [] as $i => $script) {
            $path = $dir . '/' . $name . '/' . $script['file'];
            if (!is_file($path) || is_link($path)) {
                return $broken("scripts[{$i}].file", "{$script['file']} がありません");
            }
            if (filesize($path) > self::MAX_SCRIPT_BYTES) {
                return $broken("scripts[{$i}].file", '256 KB までにしてください');
            }
        }
        $parts = [];
        if (isset($manifest['parts'])) {
            if ($this->format === null) {
                return $broken('parts', 'この置き方では、共通パーツを持つプラグインは使えません');
            }
            [$problem, $parts] = self::readParts($manifest, self::folderReader($dir . '/' . $name), $this->format);
            if ($problem !== null) {
                return $broken($problem[0], $problem[1]);
            }
        }
        return ['id' => $name, 'manifest' => $manifest, 'problem' => null, 'text' => $text, 'parts' => $parts];
    }

    /**
     * A plugin.json's text as the manifest, or what is wrong with it as [where, why] (check()). One
     * added from the screen ($added) may have no scripts, whatever else it is: the same rule the
     * screen refuses one with (PluginFiles), kept here too so that no file put in plugins-added/
     * by any way runs a script on the site.
     *
     * @return array{0: ?array<string, mixed>, 1: ?array{0: string, 1: string}}
     */
    public static function decode(string $folder, string $text, bool $added): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [null, ['plugin.json', 'UTF-8 で書いてください']];
        }
        try {
            $manifest = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, ['plugin.json', 'JSON として読めません']];
        }
        if ($added && is_array($manifest) && array_key_exists('scripts', $manifest)) {
            return [null, ['scripts', 'スクリプトを含むプラグインは、画面から追加できません。サーバー管理者がサーバーに置きます']];
        }
        $problem = self::check($folder, $manifest);
        return $problem === null ? [$manifest, null] : [null, $problem];
    }

    /**
     * What is wrong with a manifest, as [where, why], or null (plugins.md §2, nocode-plugins.md
     * §4.2). Unknown names are refused too, so a mistyped one is never silently left out. The parts'
     * files are read by readParts().
     *
     * @return array{0: string, 1: string}|null
     */
    public static function check(string $folder, mixed $m): ?array
    {
        if (!is_array($m) || array_is_list($m)) {
            return ['plugin.json', '全体を { } で囲んだ形にしてください'];
        }
        foreach (array_keys($m) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                return [(string) $k, '使えない項目です'];
            }
        }
        if (($m['version'] ?? null) !== 1) {
            return ['version', '1 にしてください'];
        }
        if (($m['id'] ?? null) !== $folder) {
            return ['id', "フォルダの名前（{$folder}）と同じにしてください"];
        }
        if (!self::oneLine($m['name'] ?? null, self::MAX_NAME)) {
            return ['name', '1 行で ' . self::MAX_NAME . ' 文字までにしてください'];
        }
        if (array_key_exists('description', $m) && !self::oneLine($m['description'], self::MAX_DESCRIPTION)) {
            return ['description', '1 行で ' . self::MAX_DESCRIPTION . ' 文字までにしてください'];
        }
        if (array_key_exists('pluginVersion', $m) && (!is_string($m['pluginVersion']) || preg_match(self::VERSION, $m['pluginVersion']) !== 1)) {
            return ['pluginVersion', '英数字と . + - で 32 文字までにしてください（例: 1.0.0）'];
        }
        $asked = $m['permissions'] ?? null;
        if (!is_array($asked) || !array_is_list($asked) || count(array_unique($asked, SORT_REGULAR)) !== count($asked)) {
            return ['permissions', '権限の名前を重ねずに並べてください'];
        }
        foreach ($asked as $i => $right) {
            if (!is_string($right) || !array_key_exists($right, self::RIGHTS)) {
                return ["permissions[{$i}]", implode('・', array_keys(self::RIGHTS)) . ' のどれかにしてください'];
            }
        }
        if (!array_key_exists('types', $m) && !array_key_exists('scripts', $m) && !array_key_exists('parts', $m)) {
            return ['types', '追加するもの（types・scripts・parts のどれか）がありません'];
        }
        if (array_key_exists('types', $m)) {
            try {
                Data::fromDeclaration(['version' => 1, 'types' => $m['types']]);
            } catch (DataError $e) {
                return [$e->key, $e->getMessage()];
            }
        }
        if (array_key_exists('scripts', $m)) {
            $scripts = $m['scripts'];
            if (!is_array($scripts) || !array_is_list($scripts) || $scripts === [] || count($scripts) > self::MAX_SCRIPTS) {
                return ['scripts', 'スクリプトを 1〜' . self::MAX_SCRIPTS . ' 個、[ ] で囲んで並べてください'];
            }
            $files = [];
            foreach ($scripts as $i => $script) {
                if (!is_array($script) || array_is_list($script)) {
                    return ["scripts[{$i}]", '{ } で囲んだ形にしてください'];
                }
                foreach (array_keys($script) as $k) {
                    if ($k !== 'file' && $k !== 'on') {
                        return ["scripts[{$i}].{$k}", '使えない項目です'];
                    }
                }
                $file = $script['file'] ?? null;
                if (!is_string($file) || preg_match(self::SCRIPT_FILE, $file) !== 1) {
                    return ["scripts[{$i}].file", 'プラグインのフォルダの中の .js の名前（英小文字・数字・_・- で 64 文字まで）にしてください'];
                }
                if (in_array($file, $files, true)) {
                    return ["scripts[{$i}].file", "{$file} が 2 つあります"];
                }
                $files[] = $file;
                if (!in_array($script['on'] ?? null, self::SCRIPT_ON, true)) {
                    return ["scripts[{$i}].on", implode('・', self::SCRIPT_ON) . ' にしてください'];
                }
            }
        }
        if (array_key_exists('parts', $m) && ($problem = self::checkParts($m['parts'])) !== null) {
            return $problem;
        }
        // The rights must be exactly what the plugin uses: approving them is approving all it does.
        $needs = array_merge(array_key_exists('types', $m) ? ['data-types'] : [], array_key_exists('scripts', $m) ? ['viewer-script'] : [], array_key_exists('parts', $m) ? ['parts'] : []);
        foreach ($needs as $right) {
            if (!in_array($right, $asked, true)) {
                return ['permissions', "使う機能に必要な権限 {$right} がありません"];
            }
        }
        foreach ($asked as $right) {
            if (!in_array($right, $needs, true)) {
                return ['permissions', "使わない権限 {$right} があります"];
            }
        }
        return null;
    }

    /**
     * The parts' list in plugin.json (nocode-plugins.md §4.2): 1–20, each {name, label, file, slots?}:
     * a name a source may name in <Part name> that a part the site's people make could take too (no
     * header, footer nor the templates' kept names), once; a label of one line; a .wge of the folder
     * itself; the slots' names and labels, each name once.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function checkParts(mixed $parts): ?array
    {
        if (!is_array($parts) || !array_is_list($parts) || $parts === [] || count($parts) > self::MAX_PARTS) {
            return ['parts', '共通パーツを 1〜' . self::MAX_PARTS . ' 個、[ ] で囲んで並べてください'];
        }
        $names = [];
        foreach ($parts as $i => $part) {
            if (!is_array($part) || array_is_list($part)) {
                return ["parts[{$i}]", '{ } で囲んだ形にしてください'];
            }
            foreach (array_keys($part) as $k) {
                if (!in_array($k, ['name', 'label', 'file', 'slots'], true)) {
                    return ["parts[{$i}].{$k}", '使えない項目です'];
                }
            }
            $name = $part['name'] ?? null;
            if (!is_string($name) || !Site::isUserPart(Site::PART_PREFIX . $name)) {
                return ["parts[{$i}].name", '英小文字で始まる英小文字・数字・ハイフン 32 文字までにしてください（header・footer・post・posts・page・front と、header-・footer- で始まる名前は使えません）'];
            }
            if (isset($names[$name])) {
                return ["parts[{$i}].name", "{$name} が 2 つあります"];
            }
            $names[$name] = true;
            if (!self::oneLine($part['label'] ?? null, self::MAX_PART_LABEL)) {
                return ["parts[{$i}].label", '1 行で ' . self::MAX_PART_LABEL . ' 文字までにしてください'];
            }
            if (!is_string($part['file'] ?? null) || preg_match(self::PART_FILE, $part['file']) !== 1) {
                return ["parts[{$i}].file", 'プラグインのフォルダの中の .wge の名前（英小文字・数字・_・- で 64 文字まで）にしてください'];
            }
            $slots = $part['slots'] ?? [];
            if (!is_array($slots) || !array_is_list($slots) || count($slots) > self::MAX_SLOTS) {
                return ["parts[{$i}].slots", '差し込み口を ' . self::MAX_SLOTS . ' 個まで、[ ] で囲んで並べてください'];
            }
            $seen = [];
            foreach ($slots as $j => $slot) {
                if (!is_array($slot) || array_is_list($slot) || array_diff(array_keys($slot), ['name', 'label']) !== []) {
                    return ["parts[{$i}].slots[{$j}]", '{ "name": …, "label": … } の形にしてください'];
                }
                $slotName = $slot['name'] ?? null;
                if (!is_string($slotName) || strlen($slotName) > SourceFormat::MAX_IDENT || preg_match(SourceFormat::IDENT, $slotName) !== 1) {
                    return ["parts[{$i}].slots[{$j}].name", '英小文字で始まる英小文字・数字・ハイフン 32 文字までにしてください'];
                }
                if (isset($seen[$slotName])) {
                    return ["parts[{$i}].slots[{$j}].name", "{$slotName} が 2 つあります"];
                }
                $seen[$slotName] = true;
                if (!self::oneLine($slot['label'] ?? null, self::MAX_PART_LABEL)) {
                    return ["parts[{$i}].slots[{$j}].label", '1 行で ' . self::MAX_PART_LABEL . ' 文字までにしてください'];
                }
            }
        }
        return null;
    }

    /**
     * Reads the parts a checked manifest names, through $read (a file of the plugin's folder by its
     * name, "card.wge" or "media/<name>": its bytes, null when it is not there, false when it is
     * larger than a picture may be): the one check for a plugin read from its folder and for one
     * checked before it is added from a zip (PluginFiles), so the two never differ. Each definition
     * must read (the parser), keep a definition's rules (Parts::definitionProblem, nocode-plugins.md
     * §2.4), and mark exactly the slots plugin.json names; each picture or PDF it links to (by an
     * attribute of type url or embed, as a page shows it, never a name in a text or a comment) must
     * be in its media/, named by its own SHA-256 and of the kind its name says, as Api keeps those
     * sent from the editor. Mistakes say the file, the line and the column.
     *
     * @param array<string, mixed> $manifest as check() passed it
     * @param \Closure(string): (string|false|null) $read
     * @return array{0: ?array{0: string, 1: string}, 1: array<string, array{name: string, label: string, slots: list<array{name: string, label: string}>, file: string, source: string, media: array<string, string>}>}
     */
    public static function readParts(array $manifest, \Closure $read, SourceFormat $format): array
    {
        $out = [];
        $parts = new Parts($format);
        $links = self::linkAttributes($format);
        $media = [];
        foreach ($manifest['parts'] ?? [] as $i => $part) {
            $file = $part['file'];
            $where = "parts[{$i}].file";
            $bytes = $read($file);
            if ($bytes === null) {
                return [[$where, "{$file} がありません"], []];
            }
            if ($bytes === false || strlen($bytes) > self::MAX_PART_BYTES) {
                return [[$where, "{$file}: 256 KB までにしてください"], []];
            }
            if (!mb_check_encoding($bytes, 'UTF-8')) {
                return [[$where, "{$file}: UTF-8 で書いてください"], []];
            }
            try {
                $doc = $format->parse($bytes);
            } catch (SourceError $e) {
                return [[$where, "{$file} {$e->sourceLine} 行 {$e->sourceColumn} 列: " . preg_replace('/^\S+ \(\d+:\d+\) /', '', $e->getMessage())], []];
            }
            $problem = $parts->definitionProblem($doc);
            if ($problem !== null) {
                $at = $problem['line'] === null ? '' : " {$problem['line']} 行 {$problem['column']} 列";
                return [[$where, "{$file}{$at}: {$problem['message']}"], []];
            }
            // The slots plugin.json names are exactly those the definition marks: none missing, none more.
            $marked = [];
            self::slotsIn($doc->children, $marked);
            $named = array_column($part['slots'] ?? [], 'name');
            $sortedMarked = $marked;
            $sortedNamed = $named;
            sort($sortedMarked, SORT_STRING);
            sort($sortedNamed, SORT_STRING);
            if ($sortedMarked !== $sortedNamed) {
                return [["parts[{$i}].slots", "{$file} の差し込み口（slot）は " . ($marked === [] ? 'ありません' : implode('・', $marked)) . '。slots にはそれと同じ名前を並べてください'], []];
            }
            $used = [];
            self::linksIn($doc, $links, $used);
            foreach (array_keys($used) as $name) {
                $name = (string) $name;
                if (!isset($media[$name])) {
                    if (count($media) >= self::MAX_MEDIA) {
                        return [[$where, '共通パーツが使う画像・PDF は、プラグイン全体で ' . self::MAX_MEDIA . ' 個までにしてください'], []];
                    }
                    $problem = self::mediaProblem($name, $read('media/' . $name));
                    if ($problem !== null) {
                        return [[$where, "{$file} が使う media/{$name}: {$problem}"], []];
                    }
                    $media[$name] = true;
                }
            }
            $out[$part['name']] = [
                'name' => $part['name'],
                'label' => $part['label'],
                'slots' => array_map(static fn (array $s): array => ['name' => $s['name'], 'label' => $s['label']], $part['slots'] ?? []),
                'file' => $file,
                'source' => $bytes,
                'media' => array_fill_keys(array_map('strval', array_keys($used)), true),
            ];
        }
        return [null, $out];
    }

    /** What is wrong with a picture or PDF of a plugin's media/ named $name, or null (as Api::saveMedia keeps them). */
    public static function mediaProblem(string $name, string|false|null $bytes): ?string
    {
        if ($bytes === null) {
            return 'ありません';
        }
        if ($bytes === false || strlen($bytes) > Api::MAX_IMAGE || $bytes === '') {
            return '空か、2.5 MB を超えています';
        }
        $ext = substr($name, 17);
        $kind = $ext === 'pdf' ? Api::documentType($bytes) : Api::imageType($bytes);
        if ($kind !== $ext) {
            return '名前の拡張子と中身の種類が違います（使えるのは JPEG・PNG・GIF・WebP の画像と PDF です）';
        }
        if (substr(hash('sha256', $bytes), 0, 16) !== substr($name, 0, 16)) {
            return '名前が中身の SHA-256 の先頭 16 桁と違います';
        }
        return null;
    }

    /**
     * The reader of a plugin's folder for readParts(): only its own plain files (a part's .wge at its
     * top, a picture in its media/), never a link nor what one points to, at most a picture's bytes.
     *
     * @return \Closure(string): (string|false|null)
     */
    private static function folderReader(string $folder): \Closure
    {
        return static function (string $name) use ($folder): string|false|null {
            if (preg_match(self::PART_FILE, $name) !== 1 && (!str_starts_with($name, 'media/') || preg_match(self::MEDIA_FILE, substr($name, 6)) !== 1)) {
                return null;
            }
            if (str_starts_with($name, 'media/') && (is_link($folder . '/media') || !is_dir($folder . '/media'))) {
                return null;
            }
            $path = $folder . '/' . $name;
            if (is_link($path) || !is_file($path)) {
                return null;
            }
            if (filesize($path) > Api::MAX_IMAGE) {
                return false;
            }
            $bytes = @file_get_contents($path);
            return $bytes === false ? null : $bytes;
        };
    }

    /**
     * The attributes that link to a file as a page shows them (site-export.md §4.3, as SiteSource
     * reads them): those of type url or embed, a caption's link only when the caption has words.
     *
     * @return array<string, array<string, ?string>> component => attribute => the attribute whose words make it a link (null: none)
     */
    private static function linkAttributes(SourceFormat $format): array
    {
        $out = [];
        foreach ($format->schema()['components'] ?? [] as $component) {
            $caption = $component['render']['caption'] ?? null;
            foreach ($component['attributes'] ?? [] as $attribute) {
                if (in_array($attribute['type'] ?? null, ['url', 'embed'], true)) {
                    $out[$component['name']][$attribute['name']] = is_array($caption) && ($caption['href'] ?? null) === $attribute['name'] ? (string) $caption['attr'] : null;
                }
            }
        }
        return $out;
    }

    /**
     * The pictures and PDFs $node and those in it link to (../media/<name>, the whole value).
     *
     * @param array<string, array<string, ?string>> $links
     * @param array<string, true> $names added to
     */
    private static function linksIn(Node|Document $node, array $links, array &$names): void
    {
        if ($node instanceof Node) {
            foreach ($links[$node->type] ?? [] as $attribute => $wordsIn) {
                if ($wordsIn !== null && (!is_string($node->props[$wordsIn] ?? null) || $node->props[$wordsIn] === '')) {
                    continue;
                }
                if (is_string($node->props[$attribute] ?? null) && preg_match(self::MEDIA_REF, $node->props[$attribute], $m) === 1) {
                    $names[$m[1]] = true;
                }
            }
        }
        foreach ($node->children ?? [] as $child) {
            self::linksIn($child, $links, $names);
        }
    }

    /**
     * The pictures and PDFs the parts of the plugins that are on use (resolve()'s "parts"), each with
     * the names Media lists them under ("plugin:<id>"): those are in use while the plugin is on.
     *
     * @param array<string, array<string, mixed>> $parts
     * @return array<string, list<string>>
     */
    public static function mediaOwners(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            foreach (array_keys($part['media']) as $file) {
                $owner = 'plugin:' . $part['plugin'];
                if (!in_array($owner, $out[(string) $file] ?? [], true)) {
                    $out[(string) $file][] = $owner;
                }
            }
        }
        return $out;
    }

    /** @param list<string> $names the slots marked in $list and below, in the order of the source, added to */
    private static function slotsIn(array $list, array &$names): void
    {
        foreach ($list as $n) {
            if ($n->type === 'text' || $n->type === 'comment') {
                continue;
            }
            if (is_string($n->props['slot'] ?? null) && !in_array($n->props['slot'], $names, true)) {
                $names[] = $n->props['slot'];
            }
            if ($n->children !== null) {
                self::slotsIn($n->children, $names);
            }
        }
    }

    /**
     * The names of the parts the site's people made (part-<name> rows), those in the bin too: a
     * plugin's part of one of them clashes, so a part restored from the bin never meets one.
     *
     * @return list<string>
     */
    private function siteParts(): array
    {
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'pages'")->fetchColumn() === false) {
            return [];
        }
        $out = [];
        foreach ($this->db->query("SELECT id FROM pages WHERE substr(id, 1, 5) = 'part-'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (Site::isUserPart((string) $id)) {
                $out[] = Site::partName((string) $id);
            }
        }
        return $out;
    }

    /**
     * Each plugin as the admin's list shows it, and the site's types: those of types.json, then
     * those of each plugin that is on, in the order of their ids. A plugin whose type has the name
     * of one already there is left off ("clash"), and the others still count; so is one whose part
     * has the name of the site's own part (the bin's too) or of a part of a plugin before it. And the
     * parts of the plugins that are on, by name, which pages place as the site's own (§4.5).
     *
     * @param array<string, list<string>>|null $approved by id, in place of what is saved (to try a change first)
     * @return array{data: ?Data, list: list<array<string, mixed>>, scripts: list<array{plugin: string, file: string, on: string, path: string, bytes?: string}>, parts: array<string, array{plugin: string, pluginName: string, name: string, label: string, slots: list<array{name: string, label: string}>, source: string, dir: string, media: array<string, true>}>}
     */
    public function resolve(?array $approved = null): array
    {
        $approved ??= $this->approved();
        $types = $this->base;
        $scripts = [];
        $parts = [];
        $from = [];
        foreach ($this->base as $t) {
            $from[$t['id']] = 'types.json';
        }
        $partFrom = [];
        $anyParts = array_filter($this->found, static fn (array $p): bool => ($p['parts'] ?? []) !== []) !== [];
        foreach ($anyParts ? $this->siteParts() : [] as $name) {
            $partFrom[$name] = 'サイトの共通パーツ';
        }
        $list = [];
        foreach ($this->found as $p) {
            $m = $p['manifest'];
            // Where it was read from and whether it is WGE's own (plugins.md §9), or added from the
            // screen (nocode-plugins.md §4.4); nothing for the operator's other plugins, as before.
            $marks = ($p['wge'] ? ['from' => 'wge'] : ($p['from'] === 'added' ? ['from' => 'added'] : [])) + ($p['bundled'] === null ? [] : ['bundled' => $p['bundled']]);
            if ($m === null) {
                $list[] = ['id' => $p['id'], 'name' => $p['id'], 'state' => 'broken', 'problem' => $p['problem']] + $marks;
                continue;
            }
            $row = [
                'id' => $p['id'],
                'name' => $m['name'],
                'description' => $m['description'] ?? '',
                'version' => $m['pluginVersion'] ?? '',
                'permissions' => array_map(static fn (string $r): array => ['id' => $r, 'label' => self::RIGHTS[$r]], $m['permissions']),
                'types' => array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => $t['label']], $m['types'] ?? []),
                'scripts' => array_map(static fn (array $s): array => ['file' => $s['file'], 'on' => $s['on']], $m['scripts'] ?? []),
            ] + (isset($m['parts']) ? ['parts' => array_map(static fn (array $q): array => ['name' => $q['name'], 'label' => $q['label']], array_values($p['parts']))] : []) + $marks;
            // On a site that shares the editor's origin, only WGE's own scripts run (standalone.md §8.3).
            $sameOrigin = $this->onlyBundled && isset($m['scripts']) && $p['bundled'] !== true;
            if ($sameOrigin) {
                $row['sameOrigin'] = true;
            }
            $was = $approved[$p['id']] ?? null;
            if ($was === null) {
                $list[] = $row + ['state' => 'off'];
                continue;
            }
            if (self::sameRights($was, $m['permissions']) === false) {
                $list[] = $row + ['state' => 'changed', 'approved' => $was];
                continue;
            }
            // Turned on as WGE's own, its bytes are not those now (a copy changed, an old copy after
            // WGE was updated): nothing of it is written until it is WGE's again (plugins.md §9.3).
            // Another plugin turned on before stays on, as standalone.md §8.3 decided.
            if ($sameOrigin && $p['bundled'] === false) {
                $list[] = $row + ['state' => 'held'];
                continue;
            }
            $clash = null;
            foreach ($m['types'] ?? [] as $t) {
                if (isset($from[$t['id']])) {
                    $clash = ['key' => 'types', 'message' => "データの種類「{$t['id']}」は、{$from[$t['id']]} のデータの種類と同じ名前です"];
                    break;
                }
            }
            if ($clash === null && isset($m['types'])) {
                try {
                    Data::fromDeclaration(['version' => 1, 'types' => array_merge($types, $m['types'])]);
                } catch (DataError $e) {
                    $clash = ['key' => 'types', 'message' => 'ほかのデータの種類と合わせると、' . $e->getMessage()];
                }
            }
            foreach ($clash === null ? $p['parts'] : [] as $name => $part) {
                if (isset($partFrom[$name])) {
                    $clash = ['key' => 'parts', 'message' => "共通パーツ「{$name}」は、{$partFrom[$name]}と同じ名前です"];
                    break;
                }
            }
            if ($clash !== null) {
                $list[] = $row + ['state' => 'clash', 'problem' => $clash];
                continue;
            }
            foreach ($m['types'] ?? [] as $t) {
                $from[$t['id']] = "プラグイン「{$m['name']}」";
            }
            $types = array_merge($types, $m['types'] ?? []);
            foreach ($m['scripts'] ?? [] as $s) {
                // WGE's own with the bytes checked when it was read, so those are what is written.
                $scripts[] = ['plugin' => $p['id'], 'file' => $s['file'], 'on' => $s['on'], 'path' => $p['dir'] . '/' . $s['file']] + (isset($p['bytes'][$s['file']]) ? ['bytes' => $p['bytes'][$s['file']]] : []);
            }
            foreach ($p['parts'] as $name => $part) {
                $partFrom[$name] = "プラグイン「{$m['name']}」の共通パーツ";
                $parts[$name] = ['plugin' => $p['id'], 'pluginName' => $m['name']] + array_diff_key($part, ['file' => true]) + ['dir' => $p['dir']];
            }
            $list[] = $row + ['state' => 'on'];
        }
        return ['data' => $types === [] ? null : Data::fromDeclaration(['version' => 1, 'types' => $types]), 'list' => $list, 'scripts' => $scripts, 'parts' => $parts];
    }

    /**
     * The smallest plugin a developer starts from (nocode-plugins.md §4.2; tools/new-plugin.php writes
     * it): plugin.json and one part's definition with one slot, two files of about 15 lines that this
     * reads as written. The part takes the plugin's id as its name where a part may (else "hello").
     *
     * @return array<string, string> file name => bytes
     */
    public static function starter(string $id): array
    {
        if (preg_match('/^' . self::ID . '$/D', $id) !== 1 || isset(self::BUNDLED[$id])) {
            throw new \InvalidArgumentException('not an id for a new plugin: ' . $id);
        }
        // A name a part of the site's people could take (Site::isUserPart): never the header's, the
        // footer's nor a layout's (post, posts, page, front, page-en…), which a plugin's part never takes.
        $part = Site::isUserPart(Site::PART_PREFIX . $id) ? $id : 'hello';
        $manifest = "{\n  \"version\": 1,\n  \"id\": \"{$id}\",\n  \"name\": \"あいさつ\",\n  \"permissions\": [\"parts\"],\n  \"parts\": [\n"
            . "    { \"name\": \"{$part}\", \"label\": \"あいさつ\", \"file\": \"{$part}.wge\",\n      \"slots\": [{ \"name\": \"message\", \"label\": \"あいさつの文\" }] }\n  ]\n}\n";
        $source = "<Section padding=\"lg\">\n  <Heading level=\"2\">こんにちは</Heading>\n  <Text slot=\"message\">ようこそ、私たちのサイトへ。</Text>\n</Section>\n";
        return ['plugin.json' => $manifest, "{$part}.wge" => $source];
    }

    /**
     * What would keep the plugin $id with $manifest and $parts (as readParts() gave them) off if it
     * were turned on now (resolve()'s "clash"), said before it is added from the screen: its types
     * and parts whose names types.json, the site's parts (the bin's too) or another plugin that is on
     * has. Each as one sentence.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $parts
     * @return list<string>
     */
    public function clashesFor(string $id, array $manifest, array $parts): array
    {
        $resolved = $this->resolve();
        $types = [];
        foreach ($this->base as $t) {
            $types[$t['id']] = 'types.json';
        }
        foreach ($resolved['list'] as $row) {
            if ($row['state'] === 'on' && $row['id'] !== $id) {
                foreach ($row['types'] as $t) {
                    $types[$t['id']] ??= "プラグイン「{$row['name']}」";
                }
            }
        }
        $taken = [];
        foreach ($this->siteParts() as $name) {
            $taken[$name] = 'サイトの共通パーツ';
        }
        foreach ($resolved['parts'] as $name => $part) {
            if ($part['plugin'] !== $id) {
                $taken[$name] ??= "プラグイン「{$part['pluginName']}」の共通パーツ";
            }
        }
        $out = [];
        foreach ($manifest['types'] ?? [] as $t) {
            if (isset($types[$t['id']])) {
                $out[] = "データの種類「{$t['id']}」は、{$types[$t['id']]} のデータの種類と同じ名前です。";
            }
        }
        foreach (array_keys($parts) as $name) {
            if (isset($taken[$name])) {
                $out[] = "共通パーツ「{$name}」は、{$taken[$name]}と同じ名前です。";
            }
        }
        return $out;
    }

    /**
     * Turns a plugin on with the rights the admin was shown: null when done, else the refusal as
     * [status, body]. $rights must be exactly those it declares now (they may have changed since
     * the admin's list was made).
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    public function enable(string $id, mixed $rights, int $now): ?array
    {
        $p = $this->find($id);
        if ($p === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        if ($p['manifest'] === null) {
            return [422, ['ok' => false, 'reason' => 'invalid', 'problem' => $p['problem']]];
        }
        if (!is_array($rights) || !array_is_list($rights) || array_filter($rights, 'is_string') !== $rights) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $declared = $p['manifest']['permissions'];
        // Where only WGE's own scripts run (standalone.md §8.3): the entry says why before this.
        if ($this->onlyBundled && isset($p['manifest']['scripts']) && $p['bundled'] !== true) {
            return [409, ['ok' => false, 'reason' => 'same-origin']];
        }
        if (!self::sameRights($rights, $declared)) {
            return [409, ['ok' => false, 'reason' => 'permissions', 'permissions' => array_map(static fn (string $r): array => ['id' => $r, 'label' => self::RIGHTS[$r]], $declared)]];
        }
        $tried = $this->resolve([$id => $declared] + $this->approved());
        foreach ($tried['list'] as $row) {
            if ($row['id'] === $id && $row['state'] === 'clash') {
                return [409, ['ok' => false, 'reason' => 'clash', 'problem' => $row['problem']]];
            }
        }
        $sorted = $declared;
        sort($sorted, SORT_STRING);
        $q = $this->db->prepare('INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES (?, ?, ?)');
        $q->execute([$id, json_encode($sorted, JSON_THROW_ON_ERROR), $now]);
        return null;
    }

    /** Turns a plugin off: what it added is no longer used, and nothing kept is removed. */
    public function disable(string $id): ?array
    {
        if ($this->find($id) === null) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $this->db->prepare('DELETE FROM plugin_state WHERE id = ?')->execute([$id]);
        return null;
    }

    /** @return array<string, list<string>> the rights approved, by plugin id */
    private function approved(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, permissions FROM plugin_state')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rights = json_decode((string) $r['permissions'], true);
            $out[(string) $r['id']] = is_array($rights) ? array_values(array_filter($rights, 'is_string')) : [];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function find(string $id): ?array
    {
        foreach ($this->found as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    public static function sameRights(array $a, array $b): bool
    {
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);
        return $a === $b;
    }

    private static function oneLine(mixed $s, int $max): bool
    {
        return is_string($s) && trim($s) !== '' && mb_check_encoding($s, 'UTF-8') && mb_strlen($s) <= $max && preg_match('/[\x00-\x1f\x7f]/', $s) !== 1;
    }
}
