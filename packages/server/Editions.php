<?php
// Editions (2026-12-04): several whole sites in one editor's server. One is live at the site's
// root; others are prepared at a preview place, with noindex; a switch (a later stage) makes a
// prepared one live. The first edition is WGE_DATA itself, as it is; the others live in
// WGE_DATA/editions/<id>/. The ledger of editions is a table of the first edition's database,
// made when the first edition is named. Spec: docs/design/editions.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Editions
{
    /** An edition's id: lower-case letters, digits and hyphens (editions.md §1). */
    public const ID = '[a-z0-9][a-z0-9-]{0,31}';
    public const MAX_LABEL = 60;
    public const TABLE = 'editions';
    /** An edition's own settings, beside its database (editions.md §4). */
    public const SETTINGS_FILE = 'site.json';
    /** Its settings, as the environment's for the first edition: key => the environment's name. */
    public const SETTINGS = [
        'name' => 'WGE_SITE_NAME',
        'nameEn' => 'WGE_SITE_NAME_EN',
        'nameJa' => 'WGE_SITE_NAME_JA',
        'langs' => 'WGE_SITE_LANGS',
        'icon' => 'WGE_SITE_ICON',
        'image' => 'WGE_SITE_IMAGE',
        'pageType' => 'WGE_SITE_PAGE_TYPE',
        'blogTitle' => 'WGE_BLOG_TITLE',
    ];
    /** The operator's files an edition may start with, copied from another (editions.md §8). */
    private const FILES = ['theme.json', 'types.json'];
    private const STATES = ['live', 'preparing', 'past'];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        /** The first edition's database, where the ledger is */
        private readonly PDO $db,
        /** WGE_DATA */
        private readonly string $dataDir,
        /** WGE_SITE_DIR and WGE_SITE_URL: where the live edition is written and seen */
        private readonly string $siteDir,
        private readonly ?string $siteUrl,
        /** WGE_PREVIEW_DIR and WGE_PREVIEW_URL: where editions being prepared are written and seen, each in its folder */
        private readonly ?string $previewDir = null,
        private readonly ?string $previewUrl = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** Whether the server keeps editions: the ledger is made when the first one is named. */
    public function exist(): bool
    {
        return $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . self::TABLE . "'")->fetchColumn() !== false;
    }

    /**
     * The editions, the live one first, then by when they were made. None without the ledger.
     *
     * @return list<array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null}>
     */
    public function all(): array
    {
        if (!$this->exist()) {
            return [];
        }
        $rows = $this->db->query("SELECT id, label, state, dir, archive_path, created_at, switched_at FROM editions ORDER BY state != 'live', created_at, id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'label' => (string) $r['label'],
            'state' => (string) $r['state'],
            'dir' => (string) $r['dir'],
            'archive_path' => $r['archive_path'] === null ? null : (string) $r['archive_path'],
            'created_at' => (int) $r['created_at'],
            'switched_at' => $r['switched_at'] === null ? null : (int) $r['switched_at'],
        ], $rows);
    }

    /** @return array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null}|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** @return array{id: string, label: string, state: string, dir: string, archive_path: string|null, created_at: int, switched_at: int|null}|null */
    public function live(): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['state'] === 'live') {
                return $row;
            }
        }
        return null;
    }

    /** Whether the edition is the first one, kept in WGE_DATA itself. */
    public static function isFirst(array $row): bool
    {
        return $row['dir'] === '.';
    }

    /** Where the edition's database, its settings and the operator's files for it are. */
    public function dataOf(array $row): string
    {
        return self::isFirst($row) ? $this->dataDir : $this->dataDir . '/' . $row['dir'];
    }

    /** Where the edition is written (editions.md §5). */
    public function siteDirOf(array $row): string
    {
        return match ($row['state']) {
            'live' => $this->siteDir,
            'past' => $this->siteDir . '/' . $row['archive_path'],
            default => $this->previewDir !== null ? $this->previewDir . '/' . $row['id'] : $this->dataOf($row) . '/site',
        };
    }

    /** Where the edition is seen (editions.md §5); null where it is not known. */
    public function siteUrlOf(array $row): ?string
    {
        return match ($row['state']) {
            'live' => $this->siteUrl,
            'past' => $this->siteUrl === null ? null : rtrim($this->siteUrl, '/') . '/' . $row['archive_path'] . '/',
            default => $this->previewUrl === null ? null : rtrim($this->previewUrl, '/') . '/' . $row['id'] . '/',
        };
    }

    /** What ping says of the edition (editions.md §6). */
    public static function said(array $row): array
    {
        return ['id' => $row['id'], 'label' => $row['label'], 'state' => $row['state']];
    }

    /** What GET /api/editions says of each. */
    public function described(): array
    {
        return array_map(fn (array $row): array => self::said($row) + ['url' => $this->siteUrlOf($row), 'createdAt' => $row['created_at']], $this->all());
    }

    /**
     * The edition's settings as the environment gives them for the first one: a getter of each
     * key of SETTINGS, "" for none. For another edition, from its site.json; a string says what is
     * wrong with that file (the edition alone is then not served, editions.md §4).
     *
     * @param \Closure(string): string $env the environment, by name
     * @return (\Closure(string): string)|string
     */
    public function settingsOf(array $row, \Closure $env): \Closure|string
    {
        if (self::isFirst($row)) {
            return static fn (string $key): string => trim($env(self::SETTINGS[$key]));
        }
        $read = self::readSettings($this->dataOf($row) . '/' . self::SETTINGS_FILE);
        if (is_string($read)) {
            return $read;
        }
        return static fn (string $key): string => $read[$key] ?? '';
    }

    /**
     * An edition's site.json: an object of the keys of SETTINGS, each a string (editions.md §4).
     * A string says what is wrong.
     *
     * @return array<string, string>|string
     */
    public static function readSettings(string $file): array|string
    {
        if (!is_file($file)) {
            return self::SETTINGS_FILE . ' is missing';
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::SETTINGS_FILE . ' is not JSON';
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return self::SETTINGS_FILE . ' is not a JSON object';
        }
        $out = [];
        foreach ($value as $key => $v) {
            if (!array_key_exists($key, self::SETTINGS)) {
                return self::SETTINGS_FILE . ": {$key} is not known";
            }
            if (!is_string($v)) {
                return self::SETTINGS_FILE . ": {$key} must be a string";
            }
            $out[$key] = trim($v);
        }
        return $out;
    }

    /**
     * The site's settings read and checked as WGE_SITE_* always were (site.md, i18n.md §1, blog.md):
     * the same rules for the environment and for an edition's site.json. $get gives each key of
     * SETTINGS ("" for none); $nameOf names a key in what is wrong (the environment's name, or the
     * file's key). A string says what is wrong.
     *
     * @param \Closure(string): string $get
     * @param \Closure(string): string $nameOf
     * @return array{blogTitle: string, siteName: string, langs: list<string>|null, names: array<string, string>, share: array<string, string>}|string
     */
    public static function checkSettings(\Closure $get, \Closure $nameOf): array|string
    {
        $blogTitle = $get('blogTitle');
        if ($blogTitle !== '' && (mb_strlen($blogTitle) > 120 || preg_match('/[\x00-\x1f\x7f]/', $blogTitle) === 1)) {
            return $nameOf('blogTitle') . ' must be one line of 120 characters or fewer';
        }
        $siteName = $get('name');
        if ($siteName !== '' && !Site::validName($siteName)) {
            return $nameOf('name') . ' must be one line of 120 characters or fewer';
        }
        // Pages in two languages (i18n.md §1): a site's only; anything but ja and en is refused.
        $siteLangs = $siteName === '' ? '' : $get('langs');
        $langs = $siteLangs === '' ? null : Site::parseLangs($siteLangs);
        if ($siteLangs !== '' && $langs === null) {
            return $nameOf('langs') . ' must be ja,en or en,ja (the main language first)';
        }
        $names = Site::parseNames($langs, static fn (string $lang): string => $get('name' . ucfirst($lang)));
        if (is_string($names)) {
            return $nameOf('nameEn') . ', ' . $nameOf('nameJa') . ': ' . $names;
        }
        $share = $siteName === '' ? [] : Site::parseShare($get('icon'), $get('image'), $get('pageType'));
        if (is_string($share)) {
            return $nameOf('icon') . ', ' . $nameOf('image') . ', ' . $nameOf('pageType') . ': ' . $share;
        }
        return ['blogTitle' => $blogTitle, 'siteName' => $siteName, 'langs' => $langs, 'names' => $names, 'share' => $share];
    }

    /**
     * Makes an edition from nothing (editions.md §8): its folder, its site.json, its database and
     * the folder it is written to. Without the ledger, $first names the edition that is WGE_DATA
     * itself (live), and the ledger is made. $site sets the new edition's settings over those of the
     * live one; $filesFrom copies theme.json, types.json and plugins/ from that edition. Returns
     * [status, body] as the API answers.
     *
     * @param \Closure(string): string $env the environment, by name
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function create(mixed $input, \Closure $env): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $id = $input['id'] ?? null;
        $label = $input['label'] ?? null;
        if (!self::validId($id)) {
            return [422, ['ok' => false, 'reason' => 'edition-id', 'message' => 'id は英小文字・数字・ハイフンで、32 文字までです（例: 2027）']];
        }
        if (!self::validLabel($label)) {
            return [422, ['ok' => false, 'reason' => 'edition-label', 'message' => '名札は 1 行で、' . self::MAX_LABEL . ' 文字までです']];
        }
        $first = null;
        if (!$this->exist()) {
            $first = $input['first'] ?? null;
            if (!is_array($first) || !self::validId($first['id'] ?? null) || !self::validLabel($first['label'] ?? null)) {
                return [422, ['ok' => false, 'reason' => 'first-needed', 'message' => '今のサイトにも id と名札を付けてください（first: {id, label}）']];
            }
            if ($first['id'] === $id) {
                return [409, ['ok' => false, 'reason' => 'edition-exists']];
            }
        } elseif ($this->find($id) !== null) {
            return [409, ['ok' => false, 'reason' => 'edition-exists']];
        }
        $dir = $this->dataDir . '/editions/' . $id;
        if (is_dir($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            return [409, ['ok' => false, 'reason' => 'edition-folder', 'message' => 'editions/' . $id . '/ に前のファイルがあります。運営者が片付けてから作ってください']];
        }
        // The new edition's settings: the live one's, with those given over them, checked as the environment's are.
        $live = $this->live() ?? ['id' => $first['id'] ?? '', 'label' => '', 'state' => 'live', 'dir' => '.', 'archive_path' => null, 'created_at' => 0, 'switched_at' => null];
        $base = $this->settingsOf($live, $env);
        if (is_string($base)) {
            $base = static fn (string $key): string => '';
        }
        $given = $input['site'] ?? [];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => 'site はオブジェクトです']];
        }
        $settings = [];
        foreach (array_keys(self::SETTINGS) as $key) {
            $value = array_key_exists($key, $given) ? $given[$key] : $base($key);
            if (!is_string($value)) {
                return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => "site.{$key} は文字列です"]];
            }
            if (trim($value) !== '') {
                $settings[$key] = trim($value);
            }
        }
        foreach (array_keys($given) as $key) {
            if (!array_key_exists($key, self::SETTINGS)) {
                return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => "site.{$key} は知らない項目です"]];
            }
        }
        $checked = self::checkSettings(static fn (string $key): string => $settings[$key] ?? '', static fn (string $key): string => 'site.' . $key);
        if (is_string($checked)) {
            return [422, ['ok' => false, 'reason' => 'site-settings', 'message' => $checked]];
        }
        $from = null;
        if (array_key_exists('filesFrom', $input)) {
            $fromId = $input['filesFrom'];
            $from = is_string($fromId) ? ($this->find($fromId) ?? ($first !== null && $first['id'] === $fromId ? $live : null)) : null;
            if ($from === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
        }

        // The folder, the settings, the operator's files, the database; the ledger last, so a
        // failure before leaves no edition (its folder is taken away again).
        $made = !is_dir($dir);
        try {
            if ($made) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($dir . '/' . self::SETTINGS_FILE, json_encode((object) $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            if ($from !== null) {
                $source = $this->dataOf($from);
                foreach (self::FILES as $file) {
                    if (is_file($source . '/' . $file)) {
                        copy($source . '/' . $file, $dir . '/' . $file);
                    }
                }
                if (is_dir($source . '/plugins')) {
                    self::copyTree($source . '/plugins', $dir . '/plugins');
                }
            }
            $db = PageStore::openDatabase('sqlite:' . $dir . '/wge.sqlite');
            unset($db);
            $now = ($this->now)();
            $this->db->beginTransaction();
            $this->makeTable();
            if ($first !== null) {
                $this->db->prepare("INSERT INTO editions (id, label, state, dir, archive_path, created_at, switched_at) VALUES (?, ?, 'live', '.', NULL, ?, NULL)")
                    ->execute([$first['id'], $first['label'], $now]);
            }
            $this->db->prepare("INSERT INTO editions (id, label, state, dir, archive_path, created_at, switched_at) VALUES (?, ?, 'preparing', ?, NULL, ?, NULL)")
                ->execute([$id, $label, 'editions/' . $id, $now]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($made) {
                self::removeTree($dir);
            }
            error_log('wge: cannot make the edition ' . $id . ': ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'storage']];
        }
        $row = $this->find($id);
        $site = $this->siteDirOf($row);
        if (!is_dir($site)) {
            mkdir($site, 0775, true);
        }
        return [200, ['ok' => true, 'edition' => self::said($row) + ['url' => $this->siteUrlOf($row), 'createdAt' => $row['created_at']], 'editions' => $this->described()]];
    }

    private function makeTable(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS editions (
            id TEXT PRIMARY KEY,
            label TEXT NOT NULL,
            state TEXT NOT NULL CHECK (state IN ('live', 'preparing', 'past')),
            dir TEXT NOT NULL UNIQUE,
            archive_path TEXT UNIQUE,
            created_at INTEGER NOT NULL,
            switched_at INTEGER
        )");
        // One live edition at most, kept by the database (editions.md §3).
        $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS editions_one_live ON editions (state) WHERE state = 'live'");
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('#^' . self::ID . '$#D', $id) === 1;
    }

    public static function validLabel(mixed $label): bool
    {
        return is_string($label) && trim($label) !== '' && mb_check_encoding($label, 'UTF-8') && mb_strlen($label) <= self::MAX_LABEL && preg_match('/[\x00-\x1f\x7f]/', $label) !== 1;
    }

    public static function validState(string $state): bool
    {
        return in_array($state, self::STATES, true);
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0775, true);
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || is_link($from . '/' . $name)) {
                continue;
            }
            if (is_dir($from . '/' . $name)) {
                self::copyTree($from . '/' . $name, $to . '/' . $name);
            } elseif (is_file($from . '/' . $name)) {
                copy($from . '/' . $name, $to . '/' . $name);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
