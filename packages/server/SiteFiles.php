<?php
// One site's files that the screen may change (2026-12-09): its theme (theme.json) and its data
// types (types.json), each checked as it is read before anything is written, the file before kept
// in history/, and the pages published written again with the new one; and its settings' versions
// kept there (site.json, 2026-12-13), read for the caller's save. Shared by an edition's ways
// for a front (EditionAdmin, editions.md §4) and by the site on its own (SiteAdmin,
// docs/design/site-settings.md). Where it is held (the locks) and which site it is are the caller's:
// this is given the site's data folder and how to open it. Spec: editions.md §4, site-settings.md §4.

declare(strict_types=1);

namespace WebGenEngine\Server;

require_once __DIR__ . '/Words.php';

use PDO;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;

final class SiteFiles
{
    /** The versions before of a theme, of the types or of the settings kept in history/, the newest. */
    public const HISTORY = 20;

    /** The source package's schema once read (schema()). */
    private ?array $schema = null;

    public function __construct(
        /** The site's data folder: theme.json, types.json, plugins/ and history/ */
        private readonly string $dataDir,
        /**
         * Opens the site as its files are now: its Api (to write its pages again); a string says why
         * it cannot be opened.
         *
         * @var \Closure(): (array{api: Api}|string)
         */
        private readonly \Closure $open,
        /** @var \Closure(): PDO the site's database */
        private readonly \Closure $database,
        /** packages/source: schema.json and theme.default.json */
        private readonly string $source,
        /**
         * The site's settings: a getter by key of Editions::SETTINGS ("" for none), or a string that
         * says why they cannot be read.
         *
         * @var \Closure(): ((\Closure(string): string)|string)
         */
        private readonly \Closure $settings,
        /**
         * For the tests only: given a point (write, rebuild), waits while the test holds it, or throws
         * where the test makes it fail. Null: nothing.
         *
         * @var (\Closure(string): void)|null
         */
        private readonly ?\Closure $testHook = null,
        /**
         * What else is written again with the pages, given the site as opened (the pages a contact
         * form answers with, on its own: forms.md §5). Null: nothing.
         *
         * @var (\Closure(array): void)|null
         */
        private readonly ?\Closure $rebuilt = null,
        /** How the log names the site ("the edition 2027"; "the site" on its own) */
        private readonly string $name = 'the site',
        /**
         * Whether the site ever published anything: while not, the pages are not written again (a blog's
         * would write its contents page at once, over whatever is in the site's folder; site-settings.md
         * §4). Null: they always are (an edition's, as before).
         *
         * @var (\Closure(): bool)|null
         */
        private readonly ?\Closure $published = null,
        /**
         * Opens the site's plugins with types.json as given (decoded, or null), as the site opens them:
         * on its own with WGE's own and those added from the screen (SiteAdmin::plugins; the review of
         * 2026-12-11), so a type of types.json never takes a name of a plugin that is on. Null: the
         * operator's plugins/ alone, as an edition's are.
         *
         * @var (\Closure(?array): ?Plugins)|null
         */
        private readonly ?\Closure $plugins = null,
        /**
         * Whether the site has the forms' rules (rules.json, rules.md): the standalone site's (SiteAdmin), and
         * then FormRules is loaded; an edition's has none. Said by the caller, not guessed from what is loaded
         * (the review of #312).
         */
        private readonly bool $rules = false,
    ) {
        if ($rules && !class_exists(FormRules::class, false)) {
            throw new \LogicException('a site with the forms\' rules needs FormRules loaded');
        }
    }

    // ------------------------------------------------------------ the theme (rendering.md §4)

    /**
     * GET …/theme: the theme.json (null without one), its hash, and the default theme. What the file has
     * that this version does not use (a later version's) is not given: the screen edits the rest, and a
     * save keeps it in the file (putTheme); "unused" names it (updates.md §11). @return array{0: int, 1: array<string, mixed>}
     */
    public function theme(): array
    {
        [$theme, $hash, $problem] = self::readJson($this->dataDir . '/theme.json');
        $unused = [];
        if ($theme instanceof \stdClass) {
            [$assoc] = self::readJson($this->dataDir . '/theme.json', true);
            [$known, $unused] = Renderer::knownTheme($this->schema(), $assoc);
            if ($unused !== []) {
                $theme = self::themeObject($known);
            }
        }
        $default = json_decode((string) file_get_contents($this->source . '/theme.default.json'), false, 64, JSON_THROW_ON_ERROR);
        return [200, ['ok' => true, 'theme' => $theme, 'hash' => $hash, 'default' => $default] + ($unused === [] ? [] : ['unused' => $unused]) + ($problem === null ? [] : ['problem' => $problem])];
    }

    /** The schema of the source package, read once. */
    private function schema(): array
    {
        return $this->schema ??= json_decode((string) file_get_contents($this->source . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** A theme read as arrays, as JSON writes one: its groups objects ({} stays {}). */
    private static function themeObject(array $theme): \stdClass
    {
        $out = new \stdClass();
        foreach ($theme as $k => $v) {
            $out->{(string) $k} = is_array($v) && ($v === [] || !array_is_list($v)) ? (object) $v : $v;
        }
        return $out;
    }

    /**
     * $theme (as a save sends it) with what the file has now that this version does not use, as the
     * file has it: a save here does not take a later version's keys away (updates.md §11), as a save of
     * the settings keeps site.json's (SiteAdmin). A key of no name is not kept (no property has one).
     */
    private function withUnused(\stdClass $theme, string $file): \stdClass
    {
        [$now] = self::readJson($file, true);
        [$nowRaw] = self::readJson($file);
        if (!is_array($now) || !$nowRaw instanceof \stdClass) {
            return $theme;
        }
        [$known, $unused] = Renderer::knownTheme($this->schema(), $now);
        if ($unused === []) {
            return $theme;
        }
        $out = json_decode(json_encode($theme, JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
        foreach ($now as $k => $values) {
            $k = (string) $k;
            if ($k === '' || !property_exists($nowRaw, $k)) {
                continue;
            }
            if (!array_key_exists($k, $known)) {
                if (!property_exists($out, $k)) {
                    $out->{$k} = $nowRaw->{$k};
                }
                continue;
            }
            if (!is_array($values) || !is_array($known[$k]) || !$nowRaw->{$k} instanceof \stdClass) {
                continue;
            }
            foreach (array_keys($values) as $key) {
                $key = (string) $key;
                if ($key === '' || array_key_exists($key, $known[$k]) || !property_exists($nowRaw->{$k}, $key)) {
                    continue;
                }
                if (!property_exists($out, $k)) {
                    $out->{$k} = new \stdClass();
                }
                if ($out->{$k} instanceof \stdClass && !property_exists($out->{$k}, $key)) {
                    $out->{$k}->{$key} = $nowRaw->{$k}->{$key};
                }
            }
        }
        return $out;
    }

    /** What is wrong with a POST …/theme before anything is held: its form, and the theme as the renderer checks it. Null: nothing. */
    public function checkTheme(array $input, \stdClass $raw): ?array
    {
        if (!array_key_exists('theme', $input) || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('site.theme.bad-request')]];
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
        return null;
    }

    /**
     * POST …/theme, checked (checkTheme), under the caller's locks: what it may not change, the hash
     * read, then the file and the pages. @return array{0: int, 1: array<string, mixed>}
     */
    public function putTheme(array $input, \stdClass $raw): array
    {
        $theme = $input['theme'];
        $file = $this->dataDir . '/theme.json';
        // Where fonts are loaded from makes readers' browsers reach another server: the
        // operator's file and the design screen decide it, never this way (foundation.md §1).
        if ($theme !== null) {
            [$now] = self::readJson($file, true);
            $before = is_array($now) && is_array($now['font'] ?? null) ? ($now['font']['stylesheet'] ?? null) : null;
            if (($theme['font']['stylesheet'] ?? null) !== $before) {
                return [422, ['ok' => false, 'reason' => 'theme-stylesheet', 'message' => Words::say('site.theme.stylesheet')]];
            }
        }
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        if ($hash !== $input['expectedHash']) {
            return [409, ['ok' => false, 'reason' => 'theme-changed', 'hash' => $hash, 'message' => Words::say('site.theme.changed-edit')]];
        }
        $this->hook('write');
        $bytes = $theme === null ? null : self::encode($this->withUnused($raw->theme, $file));
        [$error, $rewrote, $unserved, $more] = $this->replace($file, $bytes, 'theme');
        if ($error !== null) {
            return $error;
        }
        return [200, ['ok' => true, 'theme' => $theme === null ? null : $raw->theme, 'hash' => $bytes === null ? null : hash('sha256', $bytes), 'rewrote' => $rewrote] + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
    }

    // ------------------------------------------------------------ the theme's versions before (site-settings.md §6)

    /** A version kept in history/ (keep()): its name as GET …/theme/history gives it and POST …/theme/restore takes it. */
    public const THEME_VERSION = '/^theme-(\d{8})-(\d{6})(?:-(\d{1,4}))?\.json$/D';
    /** A version's bytes at most: a theme is a few kilobytes; one larger is not read (the review of #196). */
    public const VERSION_BYTES = 65536;
    /** The versions listed (and put back) at most, the newest: keep() leaves HISTORY; more are put there by hand. */
    public const VERSIONS_LISTED = 50;

    /**
     * GET …/theme/history: the theme's versions kept before it was replaced (keep(), the newest
     * HISTORY), the newest first: each one's name, when it was replaced (ms, from its name: UTC), its
     * SHA-256, the theme (null when it cannot be read: "problem" says why) and whether it is the theme
     * now. @return array{0: int, 1: array<string, mixed>}
     */
    public function themeHistory(): array
    {
        $now = is_file($this->dataDir . '/theme.json') ? hash_file('sha256', $this->dataDir . '/theme.json') : null;
        $versions = [];
        foreach ($this->versions(self::THEME_VERSION) as $name => $at) {
            // One larger than a theme is (put there by hand) is not read: said so (the review of #196).
            [$theme, $hash, $problem] = (int) @filesize($this->dataDir . '/history/' . $name) > self::VERSION_BYTES
                ? [null, null, 'larger than ' . intdiv(self::VERSION_BYTES, 1024) . ' KB']
                : self::readJson($this->dataDir . '/history/' . $name);
            $versions[] = ['name' => $name, 'at' => $at, 'hash' => $hash, 'theme' => $theme, 'current' => $hash !== null && $hash === $now] + ($problem === null ? [] : ['problem' => $problem]);
        }
        return [200, ['ok' => true, 'versions' => $versions, 'hash' => $now, 'kept' => self::HISTORY]];
    }

    /** What is wrong with a POST …/theme/restore before anything is held: its form. Null: nothing. */
    public function checkRestore(array $input): ?array
    {
        if (!is_string($input['name'] ?? null) || preg_match(self::THEME_VERSION, $input['name']) !== 1 || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('site.version.bad-request')]];
        }
        return null;
    }

    /**
     * POST …/theme/restore, checked (checkRestore), under the caller's locks: the version named put
     * back as the theme, as a save puts one (putTheme): the theme now kept in history/ first (so going
     * back is a version too, and can be gone back from), then every published page written again. The
     * version is checked as a theme sent is (the renderer's check; where fonts load from as it is now).
     * Only a name of history/ as keep() makes them is taken, read in that folder alone. @return array{0: int, 1: array<string, mixed>}
     */
    public function restoreTheme(array $input): array
    {
        $file = $this->dataDir . '/theme.json';
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        if ($hash !== $input['expectedHash']) {
            return [409, ['ok' => false, 'reason' => 'theme-changed', 'hash' => $hash, 'message' => Words::say('site.theme.changed')]];
        }
        $name = (string) $input['name'];
        if (!array_key_exists($name, $this->versions(self::THEME_VERSION))) {
            return [404, ['ok' => false, 'reason' => 'version-unknown', 'message' => Words::say('site.version.unknown', ['max' => self::HISTORY])]];
        }
        // Not read past the size a theme has (the review of #196): one larger is not one.
        if ((int) @filesize($this->dataDir . '/history/' . $name) > self::VERSION_BYTES) {
            return [422, ['ok' => false, 'reason' => 'theme-invalid', 'message' => Words::say('site.version.too-large')]];
        }
        // Read once, as arrays (to check) and as objects (to write as it was: {} stays {}).
        $read = @file_get_contents($this->dataDir . '/history/' . $name, false, null, 0, self::VERSION_BYTES + 1);
        try {
            $theme = is_string($read) ? json_decode($read, true, 64, JSON_THROW_ON_ERROR) : null;
            $raw = is_string($read) ? json_decode($read, false, 64, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $theme = $raw = null;
        }
        if (!is_array($theme) || ($theme !== [] && array_is_list($theme)) || !$raw instanceof \stdClass) {
            return [422, ['ok' => false, 'reason' => 'theme-invalid', 'message' => Words::say('site.version.unreadable')]];
        }
        // Checked as the entries read a theme.json (updates.md §11): what this version does not use (a
        // later version's, kept by a save here) left out; the version written as it was.
        try {
            Renderer::validateTheme($this->schema(), Renderer::knownTheme($this->schema(), $theme)[0]);
        } catch (RenderError $e) {
            return [422, ['ok' => false, 'reason' => 'theme-invalid', 'key' => $e->key, 'message' => Words::say('site.version.no-match', ['problem' => $e->getMessage()])]];
        }
        // Where fonts are loaded from is never changed here (putTheme): a version that loads them from elsewhere is not put back.
        [$now] = self::readJson($file, true);
        $before = is_array($now) && is_array($now['font'] ?? null) ? ($now['font']['stylesheet'] ?? null) : null;
        if ((is_array($theme['font'] ?? null) ? ($theme['font']['stylesheet'] ?? null) : null) !== $before) {
            return [422, ['ok' => false, 'reason' => 'theme-stylesheet', 'message' => Words::say('site.version.stylesheet')]];
        }
        $this->hook('write');
        $bytes = self::encode($raw);
        [$error, $rewrote, $unserved, $more] = $this->replace($file, $bytes, 'theme');
        if ($error !== null) {
            return $error;
        }
        return [200, ['ok' => true, 'theme' => $raw, 'hash' => hash('sha256', $bytes), 'rewrote' => $rewrote, 'restored' => $name] + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
    }

    /**
     * The versions of a kind in history/ ($pattern: THEME_VERSION, TYPES_VERSION, SITE_VERSION), the newest first:
     * name => when it was replaced (ms, UTC). Only regular files named as keep() names them (no link,
     * nothing else of the folder).
     *
     * @return array<string, int>
     */
    private function versions(string $pattern): array
    {
        $dir = $this->dataDir . '/history';
        $found = [];
        foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (preg_match($pattern, $name, $m) !== 1 || !is_file($dir . '/' . $name) || is_link($dir . '/' . $name)) {
                continue;
            }
            $at = \DateTimeImmutable::createFromFormat('!Ymd His', $m[1] . ' ' . $m[2], new \DateTimeZone('UTC'));
            if ($at === false) {
                continue;
            }
            $found[$name] = [$m[1] . $m[2], (int) ($m[3] ?? 1), $at->getTimestamp() * 1000];
        }
        uasort($found, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        return array_map(static fn (array $v): int => $v[2], array_slice($found, 0, self::VERSIONS_LISTED, true));
    }

    // ------------------------------------------------------------ the data types (data.md §2)

    /** GET …/types for a site of pages: types.json, its hash, and the plugins' types that are on. @return array{0: int, 1: array<string, mixed>} */
    public function types(): array
    {
        [$types, $hash, $problem] = self::readJson($this->dataDir . '/types.json');
        [$base] = self::readJson($this->dataDir . '/types.json', true);
        $resolved = $this->pluginsOf(is_array($base) ? $base : null);
        if (is_string($resolved)) {
            // types.json is not of the form (the site is not served): said, and the plugins as without it.
            $problem ??= 'types.json: ' . $resolved;
            $resolved = $this->pluginsOf(null);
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

    /**
     * What is wrong with a POST …/types before anything is held: its form, and the types as they are
     * read (data.md §2). Null: nothing.
     */
    public function checkTypes(array $input, \stdClass $raw): ?array
    {
        // dryRun, when sent, is true or false: null is not taken as without it (the review of #304).
        if (!array_key_exists('types', $input) || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])
            || (array_key_exists('dryRun', $input) && !is_bool($input['dryRun']))) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('site.types.bad-request')]];
        }
        $types = $input['types'];
        if ($types !== null) {
            if (!$raw->types instanceof \stdClass) {
                return self::typesInvalid(Words::say('site.types.object'));
            }
            // No larger than a version may be (TYPES_VERSION_BYTES), so that none is kept that could
            // not be put back (site-settings.md §6.2.1).
            if (strlen(self::encode($raw->types)) > self::TYPES_VERSION_BYTES) {
                return self::typesInvalid(Words::say('site.types.too-large', ['max' => intdiv(self::TYPES_VERSION_BYTES, 1048576)]), 'types');
            }
            try {
                Data::fromDeclaration($types);
            } catch (DataError $e) {
                return self::typesInvalid($e->getMessage(), $e->key);
            }
        }
        return null;
    }

    /**
     * The new types with the plugins and the things there now: a refusal (a plugin that is on would
     * clash), else the things they leave out or no longer fit, and what more the answer says with them
     * ("unchecked": ["schedules"] when the things set to be published could not be counted). Looked at
     * again under the locks when they are written.
     *
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: list<array<string, mixed>>, 2: array{unchecked?: list<string>}}
     */
    public function lookTypes(?array $types): array
    {
        // Checked with the plugins' types that are on (plugins.md §3): a type of the same name as a
        // plugin's would turn that plugin off.
        [$now] = self::readJson($this->dataDir . '/types.json', true);
        $before = $this->pluginsOf(is_array($now) ? $now : null);
        $after = $this->pluginsOf($types);
        if (is_string($after)) {
            return [self::typesInvalid($after), [], []];
        }
        $states = array_column($after['list'] ?? [], null, 'id');
        foreach (is_array($before) ? ($before['list'] ?? []) : [] as $plugin) {
            if ($plugin['state'] === 'on' && ($states[$plugin['id']]['state'] ?? null) === 'clash') {
                return [self::typesInvalid(Words::say('site.types.clash', ['plugin' => $plugin['name'], 'problem' => $states[$plugin['id']]['problem']['message']]), 'types'), [], []];
            }
        }
        [$affected, $counted] = $this->affected($before, $after);
        return [null, $affected, $counted ? [] : ['unchecked' => ['schedules']]];
    }

    /**
     * POST …/types, checked (checkTypes), under the caller's locks: the plugins and the things, the
     * hash read, then the file and the pages. @return array{0: int, 1: array<string, mixed>}
     */
    public function putTypes(array $input, \stdClass $raw): array
    {
        $types = $input['types'];
        [$refused, $affected, $unchecked] = $this->lookTypes($types);
        if ($refused !== null) {
            return $refused;
        }
        $file = $this->dataDir . '/types.json';
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        if ($hash !== $input['expectedHash']) {
            return [409, ['ok' => false, 'reason' => 'types-changed', 'hash' => $hash, 'message' => Words::say('site.types.changed-edit')]];
        }
        $this->hook('write');
        $bytes = $types === null ? null : self::encode($raw->types);
        [$error, $rewrote, $unserved, $more] = $this->replace($file, $bytes, 'types');
        if ($error !== null) {
            return $error;
        }
        return [200, ['ok' => true, 'types' => $types === null ? null : $raw->types, 'hash' => $bytes === null ? null : hash('sha256', $bytes), 'rewrote' => $rewrote, 'affected' => $affected] + $unchecked + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
    }

    private static function typesInvalid(string $message, ?string $key = null): array
    {
        return [422, ['ok' => false, 'reason' => 'types-invalid', 'message' => $message] + ($key === null ? [] : ['key' => $key])];
    }

    // ------------------------------------------------------------ the types' versions before (site-settings.md §6.2)

    /** A version of the types kept in history/ (keep()): its name as GET …/types/history gives it and POST …/types/restore takes it. */
    public const TYPES_VERSION = '/^types-(\d{8})-(\d{6})(?:-(\d{1,4}))?\.json$/D';
    /**
     * A version's bytes at most, and those of the types a save writes (checkTypes): a declaration within
     * Data's limits is some tens of kilobytes; notes and English may make it more. One larger is not read.
     */
    public const TYPES_VERSION_BYTES = 1048576;

    /**
     * GET …/types/history: the types' versions kept before they were replaced (keep(), the newest
     * HISTORY), the newest first: each one's name, when it was replaced (ms, from its name: UTC), its
     * SHA-256, a summary (each type's id, label and number of fields; null when it cannot be read:
     * "problem" says why) and whether it is types.json now. Not the whole of each: they are read one by
     * one and only the summary kept; a version's declaration is given by the look of putting it back.
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function typesHistory(): array
    {
        $now = is_file($this->dataDir . '/types.json') ? hash_file('sha256', $this->dataDir . '/types.json') : null;
        $versions = [];
        foreach ($this->versions(self::TYPES_VERSION) as $name => $at) {
            $file = $this->dataDir . '/history/' . $name;
            [$types, $hash, $problem] = (int) @filesize($file) > self::TYPES_VERSION_BYTES
                ? [null, null, 'larger than ' . intdiv(self::TYPES_VERSION_BYTES, 1024) . ' KB']
                : self::readJson($file, true);
            // One of more types than a declaration may have (put there by hand: a megabyte holds some 95,000)
            // is not summed up, so that the summaries kept stay small (the review of #304).
            if (is_array($types) && is_array($types['types'] ?? null) && count($types['types']) > Data::MAX_TYPES) {
                [$summary, $problem] = [null, 'more than ' . Data::MAX_TYPES . ' types'];
            } else {
                $summary = is_array($types) ? self::summary($types) : null;
                if (is_array($types) && $summary === null) {
                    $problem = 'not a declaration of types';
                }
            }
            $versions[] = ['name' => $name, 'at' => $at, 'hash' => $hash, 'summary' => $summary, 'current' => $hash !== null && $hash === $now] + ($problem === null ? [] : ['problem' => $problem]);
            unset($types);
        }
        return [200, ['ok' => true, 'versions' => $versions, 'hash' => $now, 'kept' => self::HISTORY]];
    }

    /**
     * Each type of a declaration as read (not checked): {id, label, fields} (fields: how many). Null
     * when it has no list of types.
     *
     * @return list<array{id: string, label: string, fields: int}>|null
     */
    private static function summary(array $types): ?array
    {
        if (!is_array($types['types'] ?? null) || !array_is_list($types['types'])) {
            return null;
        }
        $out = [];
        foreach ($types['types'] as $type) {
            if (is_array($type)) {
                $out[] = [
                    'id' => is_string($type['id'] ?? null) ? mb_substr($type['id'], 0, 100) : '',
                    'label' => is_string($type['label'] ?? null) ? mb_substr($type['label'], 0, 100) : '',
                    'fields' => is_array($type['fields'] ?? null) ? count($type['fields']) : 0,
                ];
            }
        }
        return $out;
    }

    /** What is wrong with a POST …/types/restore before anything is held: its form. Null: nothing. */
    public function checkTypesRestore(array $input): ?array
    {
        // dryRun, when sent, is true or false: null is not taken as without it (it put the version back; the review of #304).
        if (!is_string($input['name'] ?? null) || preg_match(self::TYPES_VERSION, $input['name']) !== 1 || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])
            || (array_key_exists('dryRun', $input) && !is_bool($input['dryRun']))) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('site.version.bad-request-dry')]];
        }
        return null;
    }

    /**
     * POST …/types/restore, checked (checkTypesRestore): the version named put back as types.json, as a
     * save puts types (putTypes): the types now kept in history/ first (so going back is a version too),
     * then every published page written again; the things themselves are never changed (§6.2.2). The
     * version is checked as types sent are (Data's check, the plugins that are on). With dryRun nothing
     * is written: its declaration, and what the things would be with it (affected). The hash read is
     * looked at either way. Under the caller's locks, but for dryRun. Only a name of history/ as keep()
     * makes them is taken, read in that folder alone. @return array{0: int, 1: array<string, mixed>}
     */
    public function restoreTypes(array $input): array
    {
        $file = $this->dataDir . '/types.json';
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        if ($hash !== $input['expectedHash']) {
            return [409, ['ok' => false, 'reason' => 'types-changed', 'hash' => $hash, 'message' => Words::say('site.types.changed')]];
        }
        $name = (string) $input['name'];
        if (!array_key_exists($name, $this->versions(self::TYPES_VERSION))) {
            return [404, ['ok' => false, 'reason' => 'version-unknown', 'message' => Words::say('site.version.unknown', ['max' => self::HISTORY])]];
        }
        $version = $this->dataDir . '/history/' . $name;
        if ((int) @filesize($version) > self::TYPES_VERSION_BYTES) {
            return self::typesInvalid(Words::say('site.version.too-large'));
        }
        // Read once, as arrays (to check) and as objects (to write as it was: {} stays {}).
        $read = @file_get_contents($version, false, null, 0, self::TYPES_VERSION_BYTES + 1);
        try {
            $types = is_string($read) ? json_decode($read, true, 64, JSON_THROW_ON_ERROR) : null;
            $raw = is_string($read) ? json_decode($read, false, 64, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $types = $raw = null;
        }
        unset($read);
        if (!is_array($types) || ($types !== [] && array_is_list($types)) || !$raw instanceof \stdClass) {
            return self::typesInvalid(Words::say('site.version.unreadable'));
        }
        // Checked as the entries read types.json and as a save checks the types sent (checkTypes): one
        // put there by hand, or kept before the rules changed, is not put back.
        try {
            Data::fromDeclaration($types);
        } catch (DataError $e) {
            return self::typesInvalid(Words::say('site.version.no-match', ['problem' => $e->getMessage()]), $e->key);
        }
        // Measured as it would be written (encode(), as a save measures the types sent: checkTypes), the look
        // too: one kept with no spaces (by hand) may be twice as large once written (the review of #304).
        // After Data's check, which bounds what is written: one of many small values (by hand) would take
        // more memory written so than read.
        $bytes = self::encode($raw);
        if (strlen($bytes) > self::TYPES_VERSION_BYTES) {
            return self::typesInvalid(Words::say('site.version.too-large'));
        }
        // With the plugins that are on, as a save: one turned on after this version was kept may have a type of its id.
        [$refused, $affected, $unchecked] = $this->lookTypes($types);
        if ($refused !== null) {
            return $refused;
        }
        if ($input['dryRun'] ?? false) {
            $look = $this->restoreLook($types);
            $unchecked = array_merge($unchecked['unchecked'] ?? [], $look['unchecked'] ?? []);
            unset($look['unchecked']);
            return [200, ['ok' => true, 'types' => $raw, 'affected' => $affected] + $look + ($unchecked === [] ? [] : ['unchecked' => $unchecked])];
        }
        $this->hook('write');
        [$error, $rewrote, $unserved, $more] = $this->replace($file, $bytes, 'types');
        if ($error !== null) {
            return $error;
        }
        return [200, ['ok' => true, 'types' => $raw, 'hash' => hash('sha256', $bytes), 'rewrote' => $rewrote, 'affected' => $affected, 'restored' => $name] + $unchecked + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
    }

    /**
     * The site's types with those of types.json given as $base (null: none): the plugins as they
     * would be (Plugins::resolve), or the types alone where there is no plugin. A string says what
     * is wrong.
     *
     * @return array{data: ?Data, list?: list<array<string, mixed>>}|string
     */
    private function pluginsOf(?array $base): array|string
    {
        try {
            // Checked first, as the entry checks types.json before the plugins read it.
            $data = $base === null ? null : Data::fromDeclaration($base);
            if ($this->plugins !== null) {
                $plugins = ($this->plugins)($base);
                return $plugins === null ? ['data' => $data] : $plugins->resolve();
            }
            if (is_dir($this->dataDir . '/plugins')) {
                return Plugins::open(($this->database)(), $this->dataDir . '/plugins', $base)->resolve();
            }
            return ['data' => $data];
        } catch (DataError $e) {
            return $e->getMessage();
        }
    }

    /**
     * The pages a first declaration would close (data.md §7: the ids of data- are the things' once
     * types are declared, and such a page is no longer opened): their number and up to 20 of them,
     * when the site has no types.json and $types declares one; null otherwise (or none). Said by a dry
     * run of POST …/types, so that the import of WordPress's data types asks first (wp-plugin-data.md
     * §9.12; the review of D3c, low-1).
     *
     * @return array{count: int, pages: list<array{id: string, title: string}>}|null
     */
    public function closedPages(mixed $types): ?array
    {
        if (!is_array($types) || !is_array($types['types'] ?? null) || $types['types'] === [] || is_file($this->dataDir . '/types.json')) {
            return null;
        }
        $rows = ($this->database)()->query("SELECT p.id, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id
            WHERE p.id LIKE 'data-%' AND p.id NOT IN (SELECT id FROM deleted_pages) ORDER BY p.id")->fetchAll(PDO::FETCH_NUM);
        if ($rows === []) {
            return null;
        }
        return ['count' => count($rows), 'pages' => array_map(static fn (array $r): array => ['id' => (string) $r[0], 'title' => mb_substr((string) $r[1], 0, 200)], array_slice($rows, 0, 20))];
    }

    /** The pages that have no path of their own: in a site given a blog, they would be its posts (site.md §9). */
    public function pathless(): int
    {
        return (int) ($this->database)()->query("SELECT COUNT(*) FROM pages p LEFT JOIN page_meta m ON m.id = p.id
            WHERE p.id != 'top' AND p.id NOT LIKE 'part-%' AND p.id NOT LIKE 'data-%' AND (m.path IS NULL OR m.path = '')")->fetchColumn();
    }

    /**
     * The things that the new types leave out or no longer fit (editions.md §4): of each type, those
     * not deleted. "removed": the type is gone (they are on no page, and cannot be opened); "invalid":
     * the draft or the version published is not of the new type (it stays on the pages as published,
     * but cannot be saved or published again as it is); "incomplete": of the new type, but a value
     * publishing needs that the types now do not is empty in the draft, the version published or what
     * is set to be published at a time (site-settings.md §6.2.2: it stays published, but cannot be
     * published again until it is filled in). Each thing is said once, for the first of these. With
     * each, how many of them are set to be published at a time and would fail then ("scheduled", when
     * any: Api::publishDue fails a thing of a type gone, and one lacking what publishing needs; the
     * review of #312). Second: whether the things set to be published could be read (when not, none is
     * counted, and the answer says so).
     *
     * @return array{0: list<array{type: string, label: string, reason: string, items: int, ids: list<string>, scheduled?: int}>, 1: bool}
     */
    private function affected(array|string $before, array|string $after): array
    {
        $now = is_array($before) ? $before['data'] : null;
        $next = is_array($after) ? $after['data'] : null;
        if ($now === null) {
            return [[], true];
        }
        $get = ($this->settings)();
        $checked = is_string($get) ? null : Editions::checkSettings($get, static fn (string $k): string => $k);
        $langs = is_array($checked) ? array_slice($checked['langs'] ?? [], 1) : [];
        $db = ($this->database)();
        $rows = $db->query("SELECT p.id, p.draft_source, v.source AS live FROM pages p LEFT JOIN versions v ON v.page = p.id AND v.id = p.published
            WHERE p.id LIKE 'data-%' AND p.id NOT IN (SELECT id FROM deleted_pages) ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
        $schedules = self::scheduledSources($db);
        $found = [];
        $scheduled = [];
        foreach ($rows as $r) {
            $id = (string) $r['id'];
            $of = $now->entryOf($id);
            if ($of === null) {
                continue;
            }
            $at = $schedules[$id] ?? null;
            $type = $next?->type($of[0]);
            if ($type === null) {
                $found[$of[0]]['removed'][] = $id;
                // A thing of a type gone that is set to be published fails at its time (not-found).
                if ($at !== null) {
                    $scheduled[$of[0]]['removed'] = ($scheduled[$of[0]]['removed'] ?? 0) + 1;
                }
                continue;
            }
            // Of the type, but a field publishing needs (required, or the title) left empty by it, in the
            // draft, the version published or what is set to be published (§6.2.2). Not one empty already:
            // a draft not filled in yet (one a form's rule made, say) is as it was, and would be said at
            // every look. What is set to be published so fails at its time (incomplete).
            $was = $now->type($of[0]);
            $emptied = static fn (string $source): bool => Data::firstMissing($type, $source) !== null && Data::firstMissing($was, $source) === null;
            $fails = $at !== null && $emptied($at);
            $bad = Data::checkEntry($type, (string) $r['draft_source'], $langs) !== null
                || ($r['live'] !== null && Data::checkEntry($type, (string) $r['live'], $langs) !== null);
            $reason = $bad ? 'invalid' : ($fails || $emptied((string) $r['draft_source']) || ($r['live'] !== null && $emptied((string) $r['live'])) ? 'incomplete' : null);
            if ($reason === null) {
                continue;
            }
            $found[$of[0]][$reason][] = $id;
            if ($fails) {
                $scheduled[$of[0]][$reason] = ($scheduled[$of[0]][$reason] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($now->typeIds() as $typeId) {
            foreach (['removed', 'invalid', 'incomplete'] as $reason) {
                if (isset($found[$typeId][$reason])) {
                    $label = ($reason === 'removed' ? $now->type($typeId) : $next->type($typeId))['label'];
                    $ids = $found[$typeId][$reason];
                    $n = $scheduled[$typeId][$reason] ?? 0;
                    $out[] = ['type' => $typeId, 'label' => (string) $label, 'reason' => $reason, 'items' => count($ids), 'ids' => $ids] + ($n > 0 ? ['scheduled' => $n] : []);
                }
            }
        }
        return [$out, $schedules !== null];
    }

    /**
     * What each thing (data-) set to be published at a time and not failed will publish (Schedules), by
     * page: [] without the table (it is made with the first schedule); null when it cannot be read (a
     * table not as Schedules makes it, say: not taken as none; the review of #312).
     *
     * @return array<string, string>|null
     */
    private static function scheduledSources(PDO $db): ?array
    {
        try {
            if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schedules'")->fetchColumn() === false) {
                return [];
            }
            $out = [];
            foreach ($db->query("SELECT page, source FROM schedules WHERE failed IS NULL AND page LIKE 'data-%'")->fetchAll(PDO::FETCH_NUM) as [$page, $source]) {
                $out[(string) $page] = (string) $source;
            }
            return $out;
        } catch (\PDOException) {
            return null;
        }
    }

    /** The lists a look says at most ("collections"; "collectionsTotal" counts them all), and its time for them. */
    public const LOOK_LISTS = 20;
    public const LOOK_SECONDS = 5.0;

    /**
     * What else putting a version of the types back would change (site-settings.md §6.2.3), for its
     * look: "collections", the first LOOK_LISTS lists of the published pages that are written as empty
     * frames, or lose their display, with the version and not now (Api::listsLostWith: each list once,
     * with why), and "collectionsTotal", how many; "rules", the forms' rules (rules.json) the version
     * leaves naming a type or an item there is not, or one data cannot be copied into (FormRules::refs:
     * no-type, no-item, item-kind), not so now. Only what is new: what is so already is said where it is
     * (the list of pages, the rules' screen). What could not be looked at whole is named in "unchecked"
     * (the review of #312): "collections" (the pages not all read in LOOK_SECONDS, the site or the types
     * now that cannot be opened), "rules" (rules.json or the types now that cannot be read).
     *
     * @return array{collections: list<array<string, mixed>>, collectionsTotal: int, rules: list<array<string, mixed>>, unchecked?: list<string>}
     */
    private function restoreLook(?array $types): array
    {
        [$base] = self::readJson($this->dataDir . '/types.json', true);
        $before = $this->pluginsOf(is_array($base) ? $base : null);
        $after = $this->pluginsOf($types);
        if (!is_array($before) || !is_array($after)) {
            return ['collections' => [], 'collectionsTotal' => 0, 'rules' => [], 'unchecked' => $this->rules ? ['collections', 'rules'] : ['collections']];
        }
        [$lists, $total, $complete] = $this->listsLost($before, $after);
        [$rules, $read] = $this->rulesLost($before, $after);
        $unchecked = array_merge($complete ? [] : ['collections'], $read ? [] : ['rules']);
        return ['collections' => $lists, 'collectionsTotal' => $total, 'rules' => $rules] + ($unchecked === [] ? [] : ['unchecked' => $unchecked]);
    }

    /**
     * Api::listsLostWith's, of the site as opened: the lists, how many, and whether every page was read
     * (not when the site cannot be opened).
     *
     * @return array{0: list<array{id: string, title: string, type: string, reason: string, display?: string}>, 1: int, 2: bool}
     */
    private function listsLost(array $before, array $after): array
    {
        $site = ($this->open)();
        if (is_string($site)) {
            return [[], 0, false];
        }
        $found = $site['api']->listsLostWith($before['data'], $before['displays'] ?? [], $after['data'], $after['displays'] ?? [], self::LOOK_LISTS, self::LOOK_SECONDS);
        return [$found['lists'], $found['total'], $found['complete']];
    }

    /**
     * The rules left naming what the version has not, and whether rules.json could be read (it is so
     * when there is none, or the site has no rules).
     *
     * @return array{0: list<array{rule: int, id: string, label: string, problems: list<array{code: string, message: string}>}>, 1: bool}
     */
    private function rulesLost(array $before, array $after): array
    {
        // The forms' rules are the standalone site's (SiteAdmin says so; the front's editions have none).
        if (!$this->rules) {
            return [[], true];
        }
        $file = $this->dataDir . '/' . FormRules::FILE;
        if (!is_file($file)) {
            return [[], true];
        }
        $read = @file_get_contents($file);
        [$doc] = is_string($read) ? FormRules::read($read) : [null];
        if ($doc === null) {
            return [[], false];
        }
        $rules = json_decode(json_encode($doc, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['rules'] ?? [];
        // Only what the types decide: the forms are not asked (no form is given, so none of theirs is said).
        $typed = static fn (array $p): bool => in_array($p['code'], ['no-type', 'no-item', 'item-kind'], true);
        $refs = static fn (array $of): array => array_values(array_filter(FormRules::refs($rules, [], $of['data']?->forEditor() ?? []), $typed));
        $was = [];
        foreach ($refs($before) as $p) {
            $was[$p['rule'] . "\0" . $p['at'] . "\0" . $p['code']] = true;
        }
        $by = [];
        foreach ($refs($after) as $p) {
            if (!isset($was[$p['rule'] . "\0" . $p['at'] . "\0" . $p['code']])) {
                $by[$p['rule']][] = ['code' => $p['code'], 'message' => $p['message']];
            }
        }
        $out = [];
        foreach ($by as $i => $problems) {
            $out[] = ['rule' => (int) $i, 'id' => (string) ($rules[$i]['id'] ?? ''), 'label' => (string) ($rules[$i]['label'] ?? ''), 'problems' => $problems];
        }
        return [$out, true];
    }

    // ------------------------------------------------------------ the settings' versions before (site-settings.md §6.2.6)

    /** A version of site.json kept in history/ (keep()): its name as GET …/settings/history gives it and POST …/settings/restore takes it. */
    public const SITE_VERSION = '/^site-(\d{8})-(\d{6})(?:-(\d{1,4}))?\.json$/D';

    /**
     * GET …/settings/history: the settings' versions kept before they were replaced (keep(), the newest
     * HISTORY), the newest first: each one's name, when it was replaced (ms, from its name: UTC), its
     * SHA-256, its settings (each of $keys it gives, in their order, trimmed, the empty ones left out;
     * null when it cannot be read: "problem" says why) and whether it is site.json now. $keys are the
     * settings the site has (SiteAdmin::KEYS' on its own, Editions::SETTINGS' for an edition). $strict:
     * a key not of them makes a version unread, as an edition reads its site.json (Editions::readSettings);
     * else it is passed over, as the site on its own reads it (SiteAdmin::readScreen).
     *
     * @param list<string> $keys
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function settingsHistory(array $keys, bool $strict): array
    {
        $file = $this->dataDir . '/' . Editions::SETTINGS_FILE;
        $now = is_file($file) ? hash_file('sha256', $file) : null;
        $versions = [];
        foreach ($this->versions(self::SITE_VERSION) as $name => $at) {
            [$values, $hash, $problem] = $this->settingsVersion($name, $keys, $strict);
            $settings = null;
            if ($values !== null) {
                $settings = [];
                foreach ($keys as $key) {
                    if (($values[$key] ?? '') !== '') {
                        $settings[$key] = $values[$key];
                    }
                }
                $settings = (object) $settings;
            }
            $versions[] = ['name' => $name, 'at' => $at, 'hash' => $hash, 'settings' => $settings, 'current' => $hash !== null && $hash === $now] + ($problem === null ? [] : ['problem' => $problem]);
        }
        return [200, ['ok' => true, 'versions' => $versions, 'hash' => $now, 'kept' => self::HISTORY]];
    }

    /** What is wrong with a POST …/settings/restore before anything is held: its form. Null: nothing. */
    public function checkSettingsRestore(array $input): ?array
    {
        // dryRun, when sent, is true or false: null is not taken as without it (as the types', the review of #304).
        if (!is_string($input['name'] ?? null) || preg_match(self::SITE_VERSION, $input['name']) !== 1 || !array_key_exists('expectedHash', $input) || !self::hashOrNull($input['expectedHash'])
            || (array_key_exists('dryRun', $input) && !is_bool($input['dryRun']))) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('site.version.bad-request-dry')]];
        }
        return null;
    }

    /**
     * The settings of the version a POST …/settings/restore names (checked: checkSettingsRestore), for
     * the caller to save as the screen saves them (its save's checks: the kind of site once published,
     * the operator's values, Editions::checkSettings): [a refusal or null, the version's values by key of
     * $keys in the order of its file, trimmed]. The hash read is looked at first (and again by the save,
     * under the locks). Only a name of history/ as keep() makes them is taken, read in that folder alone;
     * one larger than a theme may be (VERSION_BYTES) is not read. $keys, $strict: as settingsHistory().
     *
     * @param list<string> $keys
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: array<string, string>|null}
     */
    public function settingsToRestore(array $input, array $keys, bool $strict): array
    {
        $file = $this->dataDir . '/' . Editions::SETTINGS_FILE;
        $hash = is_file($file) ? hash_file('sha256', $file) : null;
        if ($hash !== $input['expectedHash']) {
            return [[409, ['ok' => false, 'reason' => 'settings-changed', 'hash' => $hash, 'message' => Words::say('site.settings.changed')]], null];
        }
        $name = (string) $input['name'];
        if (!array_key_exists($name, $this->versions(self::SITE_VERSION))) {
            return [[404, ['ok' => false, 'reason' => 'version-unknown', 'message' => Words::say('site.version.unknown', ['max' => self::HISTORY])]], null];
        }
        if ((int) @filesize($this->dataDir . '/history/' . $name) > self::VERSION_BYTES) {
            return [[422, ['ok' => false, 'reason' => 'site-settings', 'key' => null, 'message' => Words::say('site.version.too-large')]], null];
        }
        [$values, $versionHash, $problem, $key] = $this->settingsVersion($name, $keys, $strict);
        // The same as site.json now: nothing to put back (the screen's button cannot be pressed either;
        // the review of #311, 低-2).
        if ($versionHash !== null && $versionHash === $hash) {
            return [[409, ['ok' => false, 'reason' => 'version-current', 'message' => Words::say('site.version.current')]], null];
        }
        if ($values === null) {
            return [[422, ['ok' => false, 'reason' => 'site-settings', 'key' => $key, 'message' => Words::say('site.version.unreadable-why', ['problem' => $problem])]], null];
        }
        return [null, $values];
    }

    /**
     * A version of site.json in history/, read as the site reads its site.json (settingsHistory()'s $keys
     * and $strict): [its values by key in the order of the file, trimmed (null when it cannot be read),
     * its SHA-256, what is wrong with it, the key that is]. One larger than VERSION_BYTES is not read.
     *
     * @param list<string> $keys
     * @return array{0: array<string, string>|null, 1: string|null, 2: string|null, 3: string|null}
     */
    private function settingsVersion(string $name, array $keys, bool $strict): array
    {
        $file = $this->dataDir . '/history/' . $name;
        $large = 'larger than ' . intdiv(self::VERSION_BYTES, 1024) . ' KB';
        if ((int) @filesize($file) > self::VERSION_BYTES) {
            return [null, null, $large, null];
        }
        $bytes = @file_get_contents($file, false, null, 0, self::VERSION_BYTES + 1);
        if (!is_string($bytes)) {
            return [null, null, $name . ' cannot be read', null];
        }
        // (Grown past it since it was measured: not read either.)
        if (strlen($bytes) > self::VERSION_BYTES) {
            return [null, null, $large, null];
        }
        $hash = hash('sha256', $bytes);
        try {
            // As deep as the site reads its site.json (SiteAdmin::readScreen, Editions::readSettings).
            $value = json_decode($bytes, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, $hash, $name . ' is not JSON', null];
        }
        // An object only: [] is not one (decoded as arrays, it would be taken as {}).
        if (!$value instanceof \stdClass) {
            return [null, $hash, $name . ' is not a JSON object', null];
        }
        $values = [];
        foreach (get_object_vars($value) as $key => $v) {
            $key = (string) $key;
            if (!in_array($key, $keys, true)) {
                if (!$strict) {
                    continue;
                }
                // Cut, as what is said of a version is not checked (the review of #304).
                $key = mb_substr($key, 0, 100);
                return [null, $hash, $name . ': ' . $key . ' is not known', $key];
            }
            if (!is_string($v)) {
                return [null, $hash, $name . ': ' . $key . ' must be a string', $key];
            }
            $values[$key] = trim($v);
        }
        return [$values, $hash, null, null];
    }

    // ------------------------------------------------------------ writing a file and the pages again

    /**
     * Puts $bytes in $file (null: takes it away), the file before kept in history/ when $kind says
     * so, and writes the site's published pages again with it (editions.md §4). Returns [refusal or
     * null, the pages written, why it cannot be opened (or null), what more the answer says]. While
     * nothing was ever published ($published), the site is only opened again with it.
     *
     * The file before that cannot be kept (the data folder full, say) refuses it as storage, nothing
     * changed nor left half kept (keep()). A file of the site the pages could not write whole (the site's
     * folder full: Api::writeAtomically leaves each as it was) is said in the answer ("unsaved"), and every
     * published page is left to write again once it can be ("later": Rewrites, by cron or the editors'
     * requests), so that the site and the file do not stay apart (the review of #196).
     *
     * The versions past the newest HISTORY are pruned only once it went through (prune()): one that fails
     * takes back the version it kept alone, the others as they were, the oldest too (it may be the one put
     * back; the review of #304).
     *
     * @return array{0: array{0: int, 1: array<string, mixed>}|null, 1: int, 2: string|null, 3: array{unsaved?: list<string>, later?: bool}}
     */
    public function replace(string $file, ?string $bytes, ?string $kind): array
    {
        $opened = !is_string(($this->open)());
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        try {
            // The same bytes written again keep nothing: saves of the same content would push the older
            // versions out of the newest HISTORY (the review of #311, 低-2).
            $kept = $kind !== null && $old !== null && $old !== $bytes ? self::keep(dirname($file), $kind, $old, prune: false) : null;
        } catch (\RuntimeException $e) {
            error_log('wge: ' . $this->name . ': ' . $e->getMessage() . '; ' . basename($file) . ' is left as it was');
            return [[500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say('site.replace.no-history')]], 0, null, []];
        }
        // Once it went through: the versions of the kind past the newest HISTORY.
        $prune = static function () use ($kept, $file, $kind): void {
            if ($kept !== null && $kind !== null) {
                self::prune(dirname($file), $kind);
            }
        };
        $put = static function (?string $content) use ($file): void {
            if ($content === null) {
                if (is_file($file) && !unlink($file)) {
                    throw new \RuntimeException('cannot remove ' . basename($file));
                }
                return;
            }
            // Written whole, or not at all (the folder full: the file there stays as it was).
            $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $file)) {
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
            return [[500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage()]], 0, null, []];
        }
        $site = ($this->open)();
        if (is_string($site)) {
            if (!$opened) {
                // It could not be served before either (another file of it is wrong): this one is checked, and kept.
                $prune();
                return [null, 0, $site, []];
            }
            $put($old);
            if ($kept !== null) {
                @unlink($kept);
            }
            error_log('wge: ' . $this->name . ' could not be opened with the new ' . basename($file) . ': ' . $site);
            return [[500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say('site.replace.put-back', ['problem' => $site])]], 0, null, []];
        }
        if ($this->published !== null && !($this->published)()) {
            $prune();
            return [null, 0, null, []];
        }
        try {
            $this->hook('rebuild');
            $written = count($site['api']->rebuildSite());
            if ($this->rebuilt !== null) {
                ($this->rebuilt)($site);
            }
            // A file of the site not written whole: said, and the pages left to write again once they can be.
            $unsaved = $site['api']->unsaved();
            $more = $unsaved === [] ? [] : ['unsaved' => $unsaved, 'later' => $site['api']->rewriteLater()];
        } catch (\Throwable $e) {
            // Stopped while the pages were written again: the file before, and the pages written
            // with it again, as far as that goes.
            error_log('wge: writing ' . $this->name . ' again with the new ' . basename($file) . ' failed: ' . $e->getMessage());
            $restored = false;
            try {
                $put($old);
                if ($kept !== null) {
                    @unlink($kept);
                }
                $again = ($this->open)();
                if (!is_string($again)) {
                    $again['api']->rebuildSite();
                    if ($this->rebuilt !== null) {
                        ($this->rebuilt)($again);
                    }
                    $restored = true;
                }
            } catch (\Throwable $back) {
                error_log('wge: and putting ' . $this->name . ' back failed: ' . $back->getMessage());
            }
            return [[500, ['ok' => false, 'reason' => 'storage', 'restored' => $restored, 'message' => Words::say($restored ? 'site.replace.stopped-restored' : 'site.replace.stopped', ['problem' => $e->getMessage()])]], 0, null, []];
        }
        $prune();
        return [null, $written, null, $more];
    }

    /**
     * Keeps a file's bytes before it is replaced: history/<kind>-<UTC>.json, the newest HISTORY of the
     * kind. The forms' rules keep theirs here too (FormRules.php, "rules"). $stamp: the tests' second
     * (as gmdate('Ymd-His') gives it). Throws a RuntimeException when it cannot be kept whole (history/
     * not made, the folder full): nothing is left of it, and the caller changes nothing. $prune false:
     * the older ones are left for the caller to prune (prune()) once the file is replaced (replace()).
     *
     * The wall clock can be set back (by its time service; in WSL2 by about 0.6 s every 33 s or so): one
     * kept after it would sort as older than the one kept before it, be listed after it and pruned
     * before it. So it takes the second of the newest kept when that is later (by an hour at most; past
     * that, its own second: a file put there by hand, a clock put right after being far off).
     */
    public static function keep(string $dataDir, string $kind, string $bytes, ?string $stamp = null, bool $prune = true): string
    {
        $dir = $dataDir . '/history';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot keep the ' . $kind . ' before: history/ cannot be made');
        }
        if ($stamp !== null && preg_match('/^\d{8}-\d{6}$/D', $stamp) !== 1) {
            throw new \InvalidArgumentException('a stamp is Ymd-His');
        }
        $stamp ??= gmdate('Ymd-His');
        $newest = null;
        foreach (glob($dir . '/' . $kind . '-*.json') ?: [] as $path) {
            if (preg_match('/-(\d{8}-\d{6})(?:-\d+)?\.json$/D', $path, $m) === 1 && ($newest === null || strcmp($m[1], $newest) > 0)) {
                $newest = $m[1];
            }
        }
        if ($newest !== null && strcmp($newest, $stamp) > 0 && self::secondsOf($newest) - self::secondsOf($stamp) <= 3600) {
            $stamp = $newest;
        }
        // The number after the second: one past the highest kept in it. A name the pruning (prune()) freed
        // is never taken again: the newest would sort as the oldest of its second, and be the one pruned.
        $taken = 0;
        foreach (glob($dir . '/' . $kind . '-' . $stamp . '*.json') ?: [] as $path) {
            if (preg_match('/-' . $stamp . '(?:-(\d+))?\.json$/D', $path, $m) === 1) {
                $taken = max($taken, (int) ($m[1] ?? 1));
            }
        }
        $file = $dir . '/' . $kind . '-' . $stamp . ($taken === 0 ? '' : '-' . ($taken + 1)) . '.json';
        for ($i = $taken + 2; file_exists($file); $i++) {
            $file = $dir . '/' . $kind . '-' . $stamp . '-' . $i . '.json';
        }
        // Kept whole, or not at all: one written in part (the folder full) is taken away, never left
        // to be listed as a version (the review of #196).
        if (@file_put_contents($file, $bytes) !== strlen($bytes)) {
            @unlink($file);
            throw new \RuntimeException('cannot keep the ' . $kind . ' before');
        }
        if ($prune) {
            self::prune($dataDir, $kind);
        }
        return $file;
    }

    /** Takes away the versions of a kind kept in history/ (keep()) past the newest HISTORY. */
    public static function prune(string $dataDir, string $kind): void
    {
        $dir = $dataDir . '/history';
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
    }

    /** The seconds since 1970 of a stamp as keep() writes it (Ymd-His, UTC). */
    private static function secondsOf(string $stamp): int
    {
        $at = \DateTimeImmutable::createFromFormat('!Ymd-His', $stamp, new \DateTimeZone('UTC'));
        return $at === false ? 0 : $at->getTimestamp();
    }

    /** The tests' hook at $point (testHook): nothing otherwise. */
    private function hook(string $point): void
    {
        if ($this->testHook !== null) {
            ($this->testHook)($point);
        }
    }

    // ------------------------------------------------------------ small helpers

    /**
     * A JSON file of the site: as objects (so {} stays {}), or as arrays ($assoc); its SHA-256;
     * what is wrong with it. [null, null, null] when there is none.
     *
     * @return array{0: mixed, 1: string|null, 2: string|null}
     */
    public static function readJson(string $file, bool $assoc = false): array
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

    /** A file's bytes as they are written: pretty, Unicode and slashes as they are, a line end after. */
    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Whether a hash sent back is one (a SHA-256 in hex) or null (there was no file). */
    public static function hashOrNull(mixed $hash): bool
    {
        return $hash === null || (is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1);
    }
}
