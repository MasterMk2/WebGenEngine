<?php
// Plugins (docs/design/plugins.md): folders the site's operator puts in WGE_DATA/plugins/<id>/,
// each with a plugin.json declaring what it adds and the rights it asks for. A plugin does nothing
// until an admin turns it on, approving those rights; when the rights it declares change, it waits
// for a new approval. Nothing in a plugin is ever run by the server, and nothing a person uploads
// becomes a plugin (foundation.md §1). A plugin adds data types (data.md) and scripts that run in
// the browsers of the site's visitors (plugins.md §8), each with the right it needs.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Plugins
{
    /** A plugin's id: its folder's name. */
    public const ID = '[a-z][a-z0-9-]{0,31}';
    private const MAX_PLUGINS = 50;
    private const MAX_MANIFEST = 65_536;
    private const MAX_NAME = 60;
    private const MAX_DESCRIPTION = 300;
    private const VERSION = '/^[0-9A-Za-z][0-9A-Za-z.+-]{0,31}$/D';
    private const KEYS = ['version', 'id', 'name', 'description', 'pluginVersion', 'permissions', 'types', 'scripts'];
    /** A script is a file in the plugin's own folder (no folders below it), run on the pages it is for. */
    private const SCRIPT_FILE = '/^[a-z0-9][a-z0-9_-]{0,63}\.js$/D';
    /** Which pages a script goes in: those with a list of data, those with a menu that folds (plugins.md §8). */
    private const SCRIPT_ON = ['collection', 'nav'];
    private const MAX_SCRIPTS = 5;
    private const MAX_SCRIPT_BYTES = 262_144;

    /**
     * The rights a plugin may ask for, in the words the admin reads before turning it on. The
     * words are WGE's, never the plugin's, so a plugin cannot describe its rights as less than they are.
     */
    public const RIGHTS = [
        'data-types' => '独自の型のデータを足し、画面で 1 件ずつ入力して公開できるようにします。型を足すだけで、ほかのデータは読みません',
        'viewer-script' => 'サイトを見る人のブラウザで、このプラグインのスクリプトを動かします。スクリプトはそのページの中身を読み書きでき、ログインしている人が公開ページを開いたときにも動きます。読み込めるのは、このプラグインのファイルだけです',
    ];

    /**
     * @param list<array{id: string, manifest: ?array<string, mixed>, problem: ?array{key: string, message: string}}> $found by id
     * @param list<array<string, mixed>> $base the types of types.json, which come first and always win
     */
    private function __construct(
        private readonly PDO $db,
        private readonly string $dir,
        private readonly array $found,
        private readonly array $base,
    ) {
    }

    /**
     * Reads every plugin in $dir (its plugin.json only). A plugin that cannot be read is listed with
     * why, and never turns on; the others are not affected. $base is the decoded types.json, already
     * read by Data::fromDeclaration, or null.
     */
    public static function open(PDO $db, string $dir, ?array $base): self
    {
        $db->exec('CREATE TABLE IF NOT EXISTS plugin_state (
            id TEXT PRIMARY KEY,
            permissions TEXT NOT NULL,
            approved_at INTEGER NOT NULL
        )');
        $found = [];
        $names = is_dir($dir) ? (scandir($dir) ?: []) : [];
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.' || !is_dir($dir . '/' . $name)) {
                continue;
            }
            if (count($found) === self::MAX_PLUGINS) {
                error_log('wge: more than ' . self::MAX_PLUGINS . ' plugins; the rest are left out');
                break;
            }
            $found[] = self::read($dir, $name);
        }
        return new self($db, $dir, $found, $base['types'] ?? []);
    }

    /** @return array{id: string, manifest: ?array<string, mixed>, problem: ?array{key: string, message: string}} */
    private static function read(string $dir, string $name): array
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
        if (!mb_check_encoding($text, 'UTF-8')) {
            return $broken('plugin.json', 'UTF-8 で書いてください');
        }
        try {
            $manifest = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $broken('plugin.json', 'JSON として読めません');
        }
        $problem = self::check($name, $manifest);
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
        return ['id' => $name, 'manifest' => $manifest, 'problem' => null];
    }

    /**
     * What is wrong with a manifest, as [where, why], or null (plugins.md §2). Unknown names are
     * refused too, so a mistyped one is never silently left out.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function check(string $folder, mixed $m): ?array
    {
        if (!is_array($m) || array_is_list($m)) {
            return ['plugin.json', 'JSON のオブジェクトにしてください'];
        }
        foreach (array_keys($m) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                return [(string) $k, '知らない項目です'];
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
        if (!array_key_exists('types', $m) && !array_key_exists('scripts', $m)) {
            return ['types', '足すもの（types か scripts）がありません'];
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
                return ['scripts', '1〜' . self::MAX_SCRIPTS . ' 個のスクリプトの並びにしてください'];
            }
            $files = [];
            foreach ($scripts as $i => $script) {
                if (!is_array($script) || array_is_list($script)) {
                    return ["scripts[{$i}]", 'オブジェクトにしてください'];
                }
                foreach (array_keys($script) as $k) {
                    if ($k !== 'file' && $k !== 'on') {
                        return ["scripts[{$i}].{$k}", '知らない項目です'];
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
        // The rights must be exactly what the plugin uses: approving them is approving all it does.
        $needs = array_merge(array_key_exists('types', $m) ? ['data-types'] : [], array_key_exists('scripts', $m) ? ['viewer-script'] : []);
        foreach ($needs as $right) {
            if (!in_array($right, $asked, true)) {
                return ['permissions', "使うものに要る権限 {$right} がありません"];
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
     * Each plugin as the admin's list shows it, and the site's types: those of types.json, then
     * those of each plugin that is on, in the order of their ids. A plugin whose type has the name
     * of one already there is left off ("clash"), and the others still count.
     *
     * @param array<string, list<string>>|null $approved by id, in place of what is saved (to try a change first)
     * @return array{data: ?Data, list: list<array<string, mixed>>, scripts: list<array{plugin: string, file: string, on: string, path: string}>}
     */
    public function resolve(?array $approved = null): array
    {
        $approved ??= $this->approved();
        $types = $this->base;
        $scripts = [];
        $from = [];
        foreach ($this->base as $t) {
            $from[$t['id']] = 'types.json';
        }
        $list = [];
        foreach ($this->found as $p) {
            $m = $p['manifest'];
            if ($m === null) {
                $list[] = ['id' => $p['id'], 'name' => $p['id'], 'state' => 'broken', 'problem' => $p['problem']];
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
            ];
            $was = $approved[$p['id']] ?? null;
            if ($was === null) {
                $list[] = $row + ['state' => 'off'];
                continue;
            }
            if (self::sameRights($was, $m['permissions']) === false) {
                $list[] = $row + ['state' => 'changed', 'approved' => $was];
                continue;
            }
            $clash = null;
            foreach ($m['types'] ?? [] as $t) {
                if (isset($from[$t['id']])) {
                    $clash = ['key' => 'types', 'message' => "型「{$t['id']}」は、{$from[$t['id']]} の型と同じ名前です"];
                    break;
                }
            }
            if ($clash === null && isset($m['types'])) {
                try {
                    Data::fromDeclaration(['version' => 1, 'types' => array_merge($types, $m['types'])]);
                } catch (DataError $e) {
                    $clash = ['key' => 'types', 'message' => 'ほかの型と合わせると、' . $e->getMessage()];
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
                $scripts[] = ['plugin' => $p['id'], 'file' => $s['file'], 'on' => $s['on'], 'path' => $this->dir . '/' . $p['id'] . '/' . $s['file']];
            }
            $list[] = $row + ['state' => 'on'];
        }
        return ['data' => $types === [] ? null : Data::fromDeclaration(['version' => 1, 'types' => $types]), 'list' => $list, 'scripts' => $scripts];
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

    private function find(string $id): ?array
    {
        foreach ($this->found as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    private static function sameRights(array $a, array $b): bool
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
