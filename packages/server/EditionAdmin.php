<?php
// The editions' ways a front lets only those who manage the site use (2026-12-05, editions.md §6):
// what the list of editions says more (whether a switch runs, the last one), an edition's settings
// (site.json), its theme (theme.json) and data types (types.json), each checked as it is read before
// anything is written, the file before kept in history/, and the pages published written again; and
// taking an edition being prepared off the ledger, its folders kept aside. The plugins stay the
// operator's (foundation.md §1): no way here puts one. Spec: docs/design/editions.md §4, §6, §8.1.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;

final class EditionAdmin
{
    /** The versions before of a theme or of the types kept in history/, the newest. */
    public const HISTORY = 20;

    public function __construct(
        private readonly Editions $editions,
        /**
         * Opens an edition as its row says: its Api (to write its pages again); a string says why it
         * cannot be opened.
         *
         * @var \Closure(array): (array{api: Api, db: PDO, siteDir: string}|string)
         */
        private readonly \Closure $open,
        /** An edition's database, by its data folder (the first one's is the server's) */
        private readonly \Closure $database,
        /** packages/source: schema.json and theme.default.json */
        private readonly string $source,
        /** The environment, by name (the first edition's settings) */
        private readonly \Closure $env,
        /** WGE_PREVIEW_DIR, where editions being prepared are written (each in its id's folder); null: in their data */
        private readonly ?string $previewDir,
        /**
         * For the tests only (WGE_TEST_ADMIN): given a point (lock, write, rebuild), waits while the
         * test holds it, or throws where the test makes it fail. Null: nothing.
         *
         * @var (\Closure(string): void)|null
         */
        private readonly ?\Closure $testHook = null,
    ) {
    }

    /** GET /api/editions: the editions, whether a switch runs, and the last one (editions.md §6). */
    public function list(): array
    {
        return [200, ['ok' => true, 'editions' => $this->editions->described(), 'switching' => $this->editions->switching(), 'lastSwitch' => $this->editions->lastSwitchSaid()]];
    }

    /** GET /api/editions/{id}/(settings|theme|types). @return array{0: int, 1: array<string, mixed>} */
    public function get(string $id, string $what): array
    {
        $row = $this->editions->find($id);
        if ($row === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        return match ($what) {
            'settings' => $this->settings($row),
            'theme' => $this->theme($row),
            'types' => $this->types($row),
        };
    }

    /** POST /api/editions/{id}/(settings|theme|types|remove). @return array{0: int, 1: array<string, mixed>} */
    public function post(string $id, string $what, string $body): array
    {
        $row = $this->editions->find($id);
        if ($row === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        $input = json_decode($body, true);
        // Decoded again keeping {} as objects, for what is written and said back as it was sent ([]
        // alone is taken as {}, as the other ways take it).
        $raw = json_decode($body, false);
        $raw = $raw === [] ? new \stdClass() : $raw;
        if (!is_array($input) || ($input !== [] && array_is_list($input)) || !$raw instanceof \stdClass) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        return match ($what) {
            'settings' => $this->putSettings($row, $input),
            'theme' => $this->putTheme($row, $input, $raw),
            'types' => $this->putTypes($row, $input, $raw),
            'remove' => $this->remove($row, $input),
        };
    }

    // ------------------------------------------------------------ the settings (editions.md §4)

    private function settings(array $row): array
    {
        if (Editions::isFirst($row)) {
            $values = [];
            foreach (Editions::SETTINGS as $key => $name) {
                $values[$key] = trim(($this->env)($name));
            }
            return [200, ['ok' => true, 'settings' => $values, 'fromEnvironment' => true, 'hash' => null]];
        }
        $file = $this->editions->dataOf($row) . '/' . Editions::SETTINGS_FILE;
        $read = Editions::readSettings($file);
        $values = [];
        foreach (array_keys(Editions::SETTINGS) as $key) {
            $values[$key] = is_array($read) ? ($read[$key] ?? '') : '';
        }
        // The file's SHA-256 as read (null without one): sent back as expectedHash, so a change made
        // meanwhile by another is refused, never written over (2026-12-06, the editions' screen).
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        return [200, ['ok' => true, 'settings' => $values, 'fromEnvironment' => false, 'hash' => $hash] + (is_string($read) ? ['problem' => $read] : [])];
    }

    private function putSettings(array $row, array $input): array
    {
        if (Editions::isFirst($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-first-settings', 'message' => '最初のエディションの設定は、サーバーの設定（環境変数）で決まっています']];
        }
        if ($row['state'] === 'past') {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refuse = static fn (?string $key, string $message): array => [422, ['ok' => false, 'reason' => 'site-settings', 'key' => $key, 'message' => $message]];
        // The hash read, when one is given (the editions' screen gives it; a front's older screen may
        // not, and is let through as before).
        $checkHash = array_key_exists('expectedHash', $input);
        if ($checkHash && !self::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'expectedHash は読んだときの hash（無ければ null）です']];
        }
        $given = $input['settings'] ?? null;
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            return $refuse(null, 'settings はオブジェクトです');
        }
        $settings = [];
        foreach ($given as $key => $value) {
            if (!array_key_exists((string) $key, Editions::SETTINGS)) {
                return $refuse((string) $key, "settings.{$key} は知らない項目です");
            }
            if (!is_string($value)) {
                return $refuse((string) $key, "settings.{$key} は文字列です");
            }
            if (trim($value) !== '') {
                $settings[(string) $key] = trim($value);
            }
        }
        $key = null;
        $checked = Editions::checkSettings(static fn (string $k): string => $settings[$k] ?? '', static fn (string $k): string => 'settings.' . $k, $key);
        if (is_string($checked)) {
            return $refuse($key, $checked);
        }
        return $this->locked($row, function (array $row) use ($settings, $refuse, $checkHash, $input): array {
            $file = $this->editions->dataOf($row) . '/' . Editions::SETTINGS_FILE;
            if ($checkHash) {
                $hash = is_file($file) ? hash_file('sha256', $file) : null;
                if ($hash !== $input['expectedHash']) {
                    return [409, ['ok' => false, 'reason' => 'settings-changed', 'hash' => $hash, 'message' => 'サイトの設定がほかの人に変えられました。読み直してから直してください']];
                }
            }
            // The kind of site stays: its pages' paths and which pages are posts follow from it (§4).
            // A site may be given a blog while none of its pages would become a post (a switch needs
            // one to take the live one's posts: blog-needed, §9). A site.json that cannot be read
            // says nothing of it: the kind is taken from what is written instead.
            $now = Editions::readSettings($file);
            if (is_string($now)) {
                $now = $this->kindOnDisk($row);
            }
            if (is_array($now)) {
                foreach (['name' => 'サイトの名前', 'blogTitle' => 'ブログの名前'] as $k => $word) {
                    $was = ($now[$k] ?? '') !== '';
                    if ($was === (($settings[$k] ?? '') !== '')) {
                        continue;
                    }
                    if ($k === 'blogTitle' && !$was && ($now['name'] ?? '') !== '' && ($settings['name'] ?? '') !== '') {
                        if ($this->pathless($row) === 0) {
                            continue;
                        }
                        return $refuse($k, 'ブログの名前を付けられるのは、道の無いページが無いときだけです（付けると、そのページはブログの記事になります）');
                    }
                    return $refuse($k, $word . 'を空にする・空から付けることはできません（サイトの種類が変わるため）');
                }
            }
            $bytes = json_encode((object) $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $this->hook('write');
            [$error, $rewrote, $unserved] = $this->replace($row, $file, $bytes, null);
            if ($error !== null) {
                return $error;
            }
            $out = [];
            foreach (array_keys(Editions::SETTINGS) as $k) {
                $out[$k] = $settings[$k] ?? '';
            }
            return [200, ['ok' => true, 'edition' => Editions::said($row) + ['url' => $this->editions->siteUrlOf($row), 'createdAt' => $row['created_at']], 'settings' => $out, 'hash' => hash('sha256', $bytes), 'rewrote' => $rewrote] + ($unserved === null ? [] : ['unserved' => $unserved])];
        });
    }

    // ------------------------------------------------------------ the theme (editions.md §4, rendering.md §4)

    private function theme(array $row): array
    {
        $file = $this->editions->dataOf($row) . '/theme.json';
        [$theme, $hash, $problem] = self::readJson($file);
        $default = json_decode((string) file_get_contents($this->source . '/theme.default.json'), false, 64, JSON_THROW_ON_ERROR);
        return [200, ['ok' => true, 'theme' => $theme, 'hash' => $hash, 'default' => $default] + ($problem === null ? [] : ['problem' => $problem])];
    }

    private function putTheme(array $row, array $input, \stdClass $raw): array
    {
        if ($row['state'] === 'past') {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        if (!array_key_exists('theme', $input) || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'theme と expectedHash（読んだときの hash。無ければ null）が要ります']];
        }
        $theme = $input['theme'];
        if ($theme !== null) {
            // Checked as the renderer checks the theme it is given: only numbers with units, colours
            // and names it knows, so nothing can be put into the CSS (rendering.md §4).
            $schema = json_decode((string) file_get_contents($this->source . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
            try {
                Renderer::validateTheme($schema, $raw->theme instanceof \stdClass ? $theme : null);
            } catch (RenderError $e) {
                return [422, ['ok' => false, 'reason' => 'theme-invalid', 'key' => $e->key, 'message' => $e->getMessage()]];
            }
        }
        return $this->locked($row, function (array $row) use ($theme, $raw, $input): array {
            $file = $this->editions->dataOf($row) . '/theme.json';
            // Where fonts are loaded from makes readers' browsers reach another server: the
            // operator's file and the design screen decide it, never this way (foundation.md §1).
            if ($theme !== null) {
                [$now] = self::readJson($file, true);
                $before = is_array($now) && is_array($now['font'] ?? null) ? ($now['font']['stylesheet'] ?? null) : null;
                if (($theme['font']['stylesheet'] ?? null) !== $before) {
                    return [422, ['ok' => false, 'reason' => 'theme-stylesheet', 'message' => '書体の読み込み先（font.stylesheet）はここでは変えられません。書体はデザインの画面で選んでください']];
                }
            }
            $hash = is_file($file) ? hash_file('sha256', $file) : null;
            if ($hash !== $input['expectedHash']) {
                return [409, ['ok' => false, 'reason' => 'theme-changed', 'hash' => $hash, 'message' => 'テーマがほかの人に変えられました。読み直してから直してください']];
            }
            $this->hook('write');
            $bytes = $theme === null ? null : self::encode($raw->theme);
            [$error, $rewrote, $unserved] = $this->replace($row, $file, $bytes, 'theme');
            if ($error !== null) {
                return $error;
            }
            return [200, ['ok' => true, 'theme' => $theme === null ? null : $raw->theme, 'hash' => $bytes === null ? null : hash('sha256', $bytes), 'rewrote' => $rewrote] + ($unserved === null ? [] : ['unserved' => $unserved])];
        });
    }

    // ------------------------------------------------------------ the data types (editions.md §4, data.md §2)

    private function types(array $row): array
    {
        $refused = $this->notASite($row);
        if ($refused !== null) {
            return $refused;
        }
        $dataDir = $this->editions->dataOf($row);
        [$types, $hash, $problem] = self::readJson($dataDir . '/types.json');
        [$base] = self::readJson($dataDir . '/types.json', true);
        $resolved = $this->pluginsOf($dataDir, is_array($base) ? $base : null);
        if (is_string($resolved)) {
            // types.json is not of the form (the edition is not served): said, and the plugins as without it.
            $problem ??= 'types.json: ' . $resolved;
            $resolved = $this->pluginsOf($dataDir, null);
        }
        $pluginTypes = [];
        foreach (is_array($resolved) ? ($resolved['list'] ?? []) : [] as $plugin) {
            if ($plugin['state'] === 'on') {
                foreach ($plugin['types'] as $t) {
                    $pluginTypes[] = ['id' => $t['id'], 'label' => $t['label'], 'plugin' => $plugin['id']];
                }
            }
        }
        return [200, ['ok' => true, 'types' => $types, 'hash' => $hash, 'pluginTypes' => $pluginTypes] + ($problem === null ? [] : ['problem' => $problem])];
    }

    private function putTypes(array $row, array $input, \stdClass $raw): array
    {
        if ($row['state'] === 'past') {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refused = $this->notASite($row);
        if ($refused !== null) {
            return $refused;
        }
        $dryRun = $input['dryRun'] ?? false;
        if (!array_key_exists('types', $input) || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash']) || !is_bool($dryRun)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'types と expectedHash（読んだときの hash。無ければ null）が要ります。dryRun は真偽です']];
        }
        $types = $input['types'];
        $invalid = static fn (string $message, ?string $key = null): array => [422, ['ok' => false, 'reason' => 'types-invalid', 'message' => $message] + ($key === null ? [] : ['key' => $key])];
        // Checked as they are read (data.md §2), and with the plugins' types that are on (plugins.md
        // §3): a type of the same name as a plugin's would turn that plugin off.
        if ($types !== null) {
            if (!$raw->types instanceof \stdClass) {
                return $invalid('types はオブジェクトです');
            }
            try {
                Data::fromDeclaration($types);
            } catch (DataError $e) {
                return $invalid($e->getMessage(), $e->key);
            }
        }
        // What is there now (the plugins and the things), looked at under the locks when it is written.
        $look = function (array $row) use ($types, $invalid): array {
            $dataDir = $this->editions->dataOf($row);
            [$now] = self::readJson($dataDir . '/types.json', true);
            $before = $this->pluginsOf($dataDir, is_array($now) ? $now : null);
            $after = $this->pluginsOf($dataDir, $types);
            if (is_string($after)) {
                return [$invalid($after), []];
            }
            $states = array_column($after['list'] ?? [], null, 'id');
            foreach (is_array($before) ? ($before['list'] ?? []) : [] as $plugin) {
                if ($plugin['state'] === 'on' && ($states[$plugin['id']]['state'] ?? null) === 'clash') {
                    return [$invalid('プラグイン「' . $plugin['name'] . '」の型と合いません: ' . $states[$plugin['id']]['problem']['message'], 'types'), []];
                }
            }
            return [null, $this->affected($row, $before, $after)];
        };
        if ($dryRun) {
            [$refused, $affected] = $look($row);
            return $refused ?? [200, ['ok' => true, 'affected' => $affected]];
        }
        return $this->locked($row, function (array $row) use ($look, $types, $raw, $input): array {
            [$refused, $affected] = $look($row);
            if ($refused !== null) {
                return $refused;
            }
            $file = $this->editions->dataOf($row) . '/types.json';
            $hash = is_file($file) ? hash_file('sha256', $file) : null;
            if ($hash !== $input['expectedHash']) {
                return [409, ['ok' => false, 'reason' => 'types-changed', 'hash' => $hash, 'message' => 'データの型がほかの人に変えられました。読み直してから直してください']];
            }
            $this->hook('write');
            $bytes = $types === null ? null : self::encode($raw->types);
            [$error, $rewrote, $unserved] = $this->replace($row, $file, $bytes, 'types');
            if ($error !== null) {
                return $error;
            }
            return [200, ['ok' => true, 'types' => $types === null ? null : $raw->types, 'hash' => $bytes === null ? null : hash('sha256', $bytes), 'rewrote' => $rewrote, 'affected' => $affected] + ($unserved === null ? [] : ['unserved' => $unserved])];
        });
    }

    /**
     * Runs $change under the server's lock, shared (no switch starts meanwhile, editors' saves go
     * on), and the edition's own, exclusive (one change of its files at a time: a second waits, then
     * finds the hash changed). The edition's row is read again inside: a switch or its undo may have
     * moved it since it was first read (editions.md §6).
     *
     * @param \Closure(array): array{0: int, 1: array<string, mixed>} $change given the row as it is now
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(array $row, \Closure $change): array
    {
        $this->hook('lock');
        $lock = $this->editions->lockShared();
        if ($lock === null) {
            return self::busy();
        }
        $own = null;
        try {
            $now = $this->editions->find($row['id']);
            if ($now === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            if ($now['state'] === 'past') {
                return [409, ['ok' => false, 'reason' => 'edition-past']];
            }
            if ($now['state'] !== $row['state'] || $now['dir'] !== $row['dir']) {
                return [409, ['ok' => false, 'reason' => 'busy', 'message' => 'エディションが入れ替えなどで変わりました。読み直してからもう一度']];
            }
            $own = @fopen($this->editions->dataOf($now) . '/.admin.lock', 'c');
            if ($own === false || !flock($own, LOCK_EX)) {
                throw new \RuntimeException('cannot hold the edition\'s lock');
            }
            return $change($now);
        } finally {
            if (is_resource($own)) {
                flock($own, LOCK_UN);
                fclose($own);
            }
            $this->editions->unlock($lock);
        }
    }

    /** The tests' hook at $point (testHook): nothing otherwise. */
    private function hook(string $point): void
    {
        if ($this->testHook !== null) {
            ($this->testHook)($point);
        }
    }

    /**
     * The kind of site an edition was, from what it wrote, where its site.json cannot be read: a
     * site when its ledger has files, with a blog when its blog's folder is there. Null when it
     * wrote nothing (anything goes). Said as site.json would say it ("x" for a name).
     *
     * @return array{name: string, blogTitle: string}|null
     */
    private function kindOnDisk(array $row): ?array
    {
        $db = ($this->database)($this->editions->dataOf($row));
        $files = (int) $db->query('SELECT COUNT(*) FROM site_files')->fetchColumn();
        $blog = is_dir($this->editions->siteDirOf($row) . '/blog');
        if ($files === 0 && !$blog) {
            return null;
        }
        return ['name' => $files > 0 ? 'x' : '', 'blogTitle' => $blog ? 'x' : ''];
    }

    /** 409 not-a-site for an edition that is not a site of pages (types are a site's only, data.md §2). */
    private function notASite(array $row): ?array
    {
        $get = $this->editions->settingsOf($row, $this->env);
        if (is_string($get)) {
            return [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => 'サイトの設定が読めません: ' . $get]];
        }
        return $get('name') === '' ? [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => 'データの型は、ページのサイト（サイトの名前があるもの）だけのものです']] : null;
    }

    /**
     * The site's types with those of types.json given as $base (null: none): the plugins as they
     * would be (Plugins::resolve), or the types alone where there is no plugin. A string says what
     * is wrong.
     *
     * @return array{data: ?Data, list?: list<array<string, mixed>>}|string
     */
    private function pluginsOf(string $dataDir, ?array $base): array|string
    {
        try {
            // Checked first, as the entry checks types.json before the plugins read it.
            $data = $base === null ? null : Data::fromDeclaration($base);
            if (is_dir($dataDir . '/plugins')) {
                return Plugins::open(($this->database)($dataDir), $dataDir . '/plugins', $base)->resolve();
            }
            return ['data' => $data];
        } catch (DataError $e) {
            return $e->getMessage();
        }
    }

    /** The pages of an edition that have no path of their own: in a site given a blog, they would be its posts (site.md §9). */
    private function pathless(array $row): int
    {
        $db = ($this->database)($this->editions->dataOf($row));
        return (int) $db->query("SELECT COUNT(*) FROM pages p LEFT JOIN page_meta m ON m.id = p.id
            WHERE p.id != 'top' AND p.id NOT LIKE 'part-%' AND p.id NOT LIKE 'data-%' AND (m.path IS NULL OR m.path = '')")->fetchColumn();
    }

    /**
     * The things that the new types leave out or no longer fit (editions.md §4): of each type, those
     * not deleted. "removed": the type is gone (they are on no page, and cannot be opened); "invalid":
     * the draft or the version published is not of the new type (it stays on the pages as published,
     * but cannot be saved or published again as it is).
     *
     * @return list<array{type: string, label: string, reason: string, items: int, ids: list<string>}>
     */
    private function affected(array $row, array|string $before, array|string $after): array
    {
        $now = is_array($before) ? $before['data'] : null;
        $next = is_array($after) ? $after['data'] : null;
        if ($now === null) {
            return [];
        }
        $get = $this->editions->settingsOf($row, $this->env);
        $checked = is_string($get) ? null : Editions::checkSettings($get, static fn (string $k): string => $k);
        $langs = is_array($checked) ? array_slice($checked['langs'] ?? [], 1) : [];
        $db = ($this->database)($this->editions->dataOf($row));
        $rows = $db->query("SELECT p.id, p.draft_source, v.source AS live FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id LIKE 'data-%' AND p.id NOT IN (SELECT id FROM deleted_pages) ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
        $found = [];
        foreach ($rows as $r) {
            $of = $now->entryOf((string) $r['id']);
            if ($of === null) {
                continue;
            }
            $type = $next?->type($of[0]);
            if ($type === null) {
                $found[$of[0]]['removed'][] = (string) $r['id'];
                continue;
            }
            $bad = Data::checkEntry($type, (string) $r['draft_source'], $langs) !== null
                || ($r['live'] !== null && Data::checkEntry($type, (string) $r['live'], $langs) !== null);
            if ($bad) {
                $found[$of[0]]['invalid'][] = (string) $r['id'];
            }
        }
        $out = [];
        foreach ($now->typeIds() as $typeId) {
            foreach (['removed', 'invalid'] as $reason) {
                if (isset($found[$typeId][$reason])) {
                    $label = ($reason === 'removed' ? $now->type($typeId) : $next->type($typeId))['label'];
                    $out[] = ['type' => $typeId, 'label' => (string) $label, 'reason' => $reason, 'items' => count($found[$typeId][$reason]), 'ids' => $found[$typeId][$reason]];
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ taking one off (editions.md §8.1)

    private function remove(array $row, array $input): array
    {
        if (Editions::isFirst($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-first', 'message' => '最初のエディションは外せません']];
        }
        if ($row['state'] !== 'preparing') {
            return [409, ['ok' => false, 'reason' => 'edition-not-preparing', 'message' => '外せるのは準備中のエディションだけです']];
        }
        if (($input['confirm'] ?? null) !== $row['id']) {
            return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => '確かめのため、confirm に外すエディションの id を入れてください']];
        }
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return self::busy();
        }
        try {
            $row = $this->editions->find($row['id']);
            if ($row === null || $row['state'] !== 'preparing') {
                return [409, ['ok' => false, 'reason' => 'edition-not-preparing', 'message' => '外せるのは準備中のエディションだけです']];
            }
            $data = $this->editions->dataOf($row);
            // Where it is written when it is not private: a private one's is in its data, and the
            // operator's files may be left in its folder of WGE_PREVIEW_DIR (editions.md §5.1).
            $site = $this->editions->previewDirOf($row);
            $stamp = gmdate('Ymd-His');
            $name = $row['id'] . '-' . $stamp;
            $base = $this->editions->dataDir() . '/editions-removed';
            for ($i = 2; file_exists($base . '/' . $name); $i++) {
                $name = $row['id'] . '-' . $stamp . '-' . $i;
            }
            $target = $base . '/' . $name;
            $moved = [];
            try {
                mkdir($target, 0775, true);
                if (file_exists($data)) {
                    self::move($data, $target . '/data');
                    $moved[] = [$data, $target . '/data'];
                }
                // Written apart from its data (WGE_PREVIEW_DIR): its pictures' only copy is there.
                if ($this->previewDir !== null && file_exists($site)) {
                    self::move($site, $target . '/site');
                    $moved[] = [$site, $target . '/site'];
                }
                if (!$this->editions->forget($row['id'])) {
                    throw new \RuntimeException('the ledger did not change');
                }
            } catch (\Throwable $e) {
                foreach (array_reverse($moved) as [$from, $to]) {
                    try {
                        self::move($to, $from);
                    } catch (\Throwable $back) {
                        error_log('wge: cannot put ' . $from . ' back: ' . $back->getMessage());
                    }
                }
                @rmdir($target);
                error_log('wge: cannot take the edition ' . $row['id'] . ' off: ' . $e->getMessage());
                return [500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage()]];
            }
            return [200, ['ok' => true, 'editions' => $this->editions->described(), 'removedTo' => 'editions-removed/' . $name]];
        } finally {
            $this->editions->unlock($lock);
        }
    }

    // ------------------------------------------------------------ inside

    /**
     * Puts $bytes in $file (null: takes it away), the file before kept in history/ when $kind says
     * so, and writes the edition's published pages again with it (editions.md §4). Returns
     * [refusal or null, the pages written, why it cannot be opened (or null)].
     *
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: int, 2: string|null}
     */
    private function replace(array $row, string $file, ?string $bytes, ?string $kind): array
    {
        $opened = !is_string(($this->open)($row));
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        $kept = $kind !== null && $old !== null ? $this->keep(dirname($file), $kind, $old) : null;
        $put = static function (?string $content) use ($file): void {
            if ($content === null) {
                if (is_file($file) && !unlink($file)) {
                    throw new \RuntimeException('cannot remove ' . basename($file));
                }
                return;
            }
            $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $content) === false || !rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot write ' . basename($file));
            }
        };
        try {
            $put($bytes);
        } catch (\Throwable $e) {
            if ($kept !== null) {
                @unlink($kept);
            }
            return [[500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage()]], 0, null];
        }
        $edition = ($this->open)($row);
        if (is_string($edition)) {
            if (!$opened) {
                // It could not be served before either (another file of it is wrong): this one is checked, and kept.
                return [null, 0, $edition];
            }
            $put($old);
            if ($kept !== null) {
                @unlink($kept);
            }
            error_log('wge: the edition ' . $row['id'] . ' could not be opened with the new ' . basename($file) . ': ' . $edition);
            return [[500, ['ok' => false, 'reason' => 'storage', 'message' => '書いたあと開き直せなかったので、前のファイルに戻しました: ' . $edition]], 0, null];
        }
        try {
            $this->hook('rebuild');
            return [null, count($edition['api']->rebuildSite()), null];
        } catch (\Throwable $e) {
            // Stopped while the pages were written again: the file before, and the pages written
            // with it again, as far as that goes.
            error_log('wge: writing the edition ' . $row['id'] . ' again with the new ' . basename($file) . ' failed: ' . $e->getMessage());
            $restored = false;
            try {
                $put($old);
                if ($kept !== null) {
                    @unlink($kept);
                }
                $again = ($this->open)($row);
                if (!is_string($again)) {
                    $again['api']->rebuildSite();
                    $restored = true;
                }
            } catch (\Throwable $back) {
                error_log('wge: and putting the edition ' . $row['id'] . ' back failed: ' . $back->getMessage());
            }
            return [[500, ['ok' => false, 'reason' => 'storage', 'restored' => $restored, 'message' => 'ページの書き直しの途中で止まりました' . ($restored ? '。前のファイルに戻して書き直しました' : '。前のファイルに戻せませんでした（運営者に --rebuild を頼んでください）') . ': ' . $e->getMessage()]], 0, null];
        }
    }

    /** Keeps a file's bytes before it is replaced: history/<kind>-<UTC>.json, the newest HISTORY of the kind. */
    private function keep(string $dataDir, string $kind, string $bytes): string
    {
        $dir = $dataDir . '/history';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stamp = gmdate('Ymd-His');
        $file = $dir . '/' . $kind . '-' . $stamp . '.json';
        for ($i = 2; file_exists($file); $i++) {
            $file = $dir . '/' . $kind . '-' . $stamp . '-' . $i . '.json';
        }
        if (file_put_contents($file, $bytes) === false) {
            throw new \RuntimeException('cannot keep the ' . $kind . ' before');
        }
        // Newest first: by the time, then by the number after it (none is 1).
        $all = [];
        foreach (glob($dir . '/' . $kind . '-*.json') ?: [] as $path) {
            if (preg_match('/-(\d{8}-\d{6})(?:-(\d+))?\.json$/D', $path, $m) === 1) {
                $all[$path] = [$m[1], (int) ($m[2] ?? 1)];
            }
        }
        uasort($all, static fn (array $a, array $b): int => $b <=> $a);
        foreach (array_slice(array_keys($all), self::HISTORY) as $old) {
            @unlink($old);
        }
        return $file;
    }

    /**
     * A JSON file of the edition: as objects (so {} stays {}), or as arrays ($assoc); its SHA-256;
     * what is wrong with it. [null, null, null] when there is none.
     *
     * @return array{0: mixed, 1: string|null, 2: string|null}
     */
    private static function readJson(string $file, bool $assoc = false): array
    {
        if (!is_file($file)) {
            return [null, null, null];
        }
        $bytes = (string) file_get_contents($file);
        try {
            $value = json_decode($bytes, $assoc, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, hash('sha256', $bytes), basename($file) . ' is not JSON'];
        }
        $object = $assoc ? is_array($value) && ($value === [] || !array_is_list($value)) : $value instanceof \stdClass;
        return $object ? [$value, hash('sha256', $bytes), null] : [null, hash('sha256', $bytes), basename($file) . ' is not a JSON object'];
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    private static function hashOrNull(mixed $hash): bool
    {
        return $hash === null || (is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1);
    }

    private static function busy(): array
    {
        return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
    }

    /** Moves a folder: renamed where it can be, else copied and taken away (another file system: WGE_PREVIEW_DIR). */
    private static function move(string $from, string $to): void
    {
        if (@rename($from, $to)) {
            return;
        }
        try {
            self::copyAll($from, $to);
        } catch (\Throwable $e) {
            self::removeAll($to);
            throw $e;
        }
        self::removeAll($from);
    }

    private static function copyAll(string $from, string $to): void
    {
        if (is_link($from)) {
            return;
        }
        if (is_file($from)) {
            if (!copy($from, $to)) {
                throw new \RuntimeException('cannot copy ' . basename($from));
            }
            return;
        }
        if (!is_dir($to) && !mkdir($to, 0775, true)) {
            throw new \RuntimeException('cannot make ' . basename($to));
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::copyAll($from . '/' . $name, $to . '/' . $name);
            }
        }
    }

    private static function removeAll(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeAll($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
