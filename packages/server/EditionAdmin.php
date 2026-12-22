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

// Its refusals and notes, in the language of the request (admin-english.md §33).
require_once __DIR__ . '/Words.php';

final class EditionAdmin
{
    /** The versions before of a theme or of the types kept in history/, the newest. */
    public const HISTORY = SiteFiles::HISTORY;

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
        /** The page put at the site's top while the editions are each in their own folder (editions.md §14.6); null: none */
        private readonly ?TopPage $top = null,
    ) {
    }

    /**
     * GET /api/editions: the editions, whether a switch runs, and the last one (editions.md §6); and
     * the page put at the site's top, where one is (§14.14).
     */
    public function list(): array
    {
        $top = $this->top?->said($this->editions, $this->editions->siteRoot());
        return [200, ['ok' => true, 'editions' => $this->editions->described(), 'switching' => $this->editions->switching(), 'lastSwitch' => $this->editions->lastSwitchSaid()] + ($top === null ? [] : ['top' => $top])];
    }

    /** GET /api/editions/{id}/(settings|theme|types|settings/history|theme/history|types/history). @return array{0: int, 1: array<string, mixed>} */
    public function get(string $id, string $what): array
    {
        $row = $this->editions->find($id);
        if ($row === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        return match ($what) {
            'settings' => $this->settings($row),
            // The settings' versions before (site-settings.md §6.2.6), read as the edition reads its site.json
            // (a key it does not have: not read); listed for a past edition too. The first edition's are the
            // environment's: none is kept.
            'settings/history' => Editions::isFirst($row) ? [200, ['ok' => true, 'versions' => [], 'hash' => null, 'kept' => self::HISTORY]]
                : $this->files($row)->settingsHistory(array_keys(Editions::SETTINGS), true),
            'theme' => $this->theme($row),
            // The theme's versions before (site-settings.md §6).
            'theme/history' => $this->files($row)->themeHistory(),
            'types' => $this->types($row),
            // The types' versions before (site-settings.md §6.2.4): listed for a past edition too.
            'types/history' => $this->notASite($row) ?? $this->files($row)->typesHistory(),
        };
    }

    /**
     * What the screen that writes was given with the edition (Editions::keyOf), while post() runs: the row
     * read again under the server's lock must be that one (edition-rename.md §8.2). Null: none given.
     */
    private ?string $expectedKey = null;

    /**
     * POST /api/editions/{id}/(settings|theme|types|remove|settings/restore|theme/restore|types/restore).
     * $key: what the screen was given with the edition it showed (a server on its own's X-WGE-Edition-Key,
     * edition-rename.md §3.4): another edition with the id now refuses the write (409 edition-changed),
     * checked first and again under the lock. Null (a front, the command line): as before.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function post(string $id, string $what, string $body, ?string $key = null): array
    {
        $row = $this->editions->find($id);
        if ($row === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        if (Editions::changed($key, $row)) {
            return Editions::changedRefusal();
        }
        $this->expectedKey = $key;
        try {
            return $this->postAs($row, $what, $body);
        } finally {
            $this->expectedKey = null;
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function postAs(array $row, string $what, string $body): array
    {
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
            'settings/restore' => $this->restoreSettings($row, $input),
            'theme' => $this->putTheme($row, $input, $raw),
            'theme/restore' => $this->restoreTheme($row, $input),
            'types' => $this->putTypes($row, $input, $raw),
            'types/restore' => $this->restoreTypes($row, $input),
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

    /**
     * A version before of the edition's settings put back (site-settings.md §6.2.6): saved as the screen
     * saves them (putSettings: the kind stays, Editions::checkSettings), site.json before kept in
     * history/. Its look first (dryRun, not held). The first edition's (the environment's) and a past
     * one's at the root, never.
     */
    private function restoreSettings(array $row, array $input): array
    {
        if (Editions::isFirst($row)) {
            return self::firstSettings();
        }
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $files = $this->files($row);
        $refused = $files->checkSettingsRestore($input);
        if ($refused !== null) {
            return $refused;
        }
        [$refused, $values] = $files->settingsToRestore($input, array_keys(Editions::SETTINGS), true);
        if ($refused !== null) {
            return $refused;
        }
        return $this->putSettings($row, ['settings' => $values, 'expectedHash' => $input['expectedHash']], (string) $input['name'], $input['dryRun'] ?? false);
    }

    /** 409: the first edition's settings are the environment's (editions.md §4). */
    private static function firstSettings(): array
    {
        return [409, ['ok' => false, 'reason' => 'edition-first-settings', 'message' => Words::say('editions.settings.first')]];
    }

    /**
     * POST /api/editions/{id}/settings (editions.md §4), and a version before put back ($restored: its
     * name, said in the answer). $dry: checked as it would be written, but not held nor written: the
     * settings as they would be, and the hash now.
     */
    private function putSettings(array $row, array $input, ?string $restored = null, bool $dry = false): array
    {
        if (Editions::isFirst($row)) {
            return self::firstSettings();
        }
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refuse = static fn (?string $key, string $message): array => [422, ['ok' => false, 'reason' => 'site-settings', 'key' => $key, 'message' => $message]];
        // The hash read, when one is given (the editions' screen gives it; a front's older screen may
        // not, and is let through as before).
        $checkHash = array_key_exists('expectedHash', $input);
        if ($checkHash && !SiteFiles::hashOrNull($input['expectedHash'])) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.hash')]];
        }
        $given = $input['settings'] ?? null;
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            return $refuse(null, Words::say('editions.input.object', ['name' => 'settings']));
        }
        $settings = [];
        foreach ($given as $key => $value) {
            if (!array_key_exists((string) $key, Editions::SETTINGS)) {
                return $refuse((string) $key, Words::say('editions.input.unknown', ['name' => 'settings.' . $key]));
            }
            if (!is_string($value)) {
                return $refuse((string) $key, Words::say('editions.input.string', ['name' => 'settings.' . $key]));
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
        $change = function (array $row) use ($settings, $refuse, $checkHash, $input, $restored, $dry): array {
            $file = $this->editions->dataOf($row) . '/' . Editions::SETTINGS_FILE;
            $hash = is_file($file) ? hash_file('sha256', $file) : null;
            if ($checkHash) {
                if ($hash !== $input['expectedHash']) {
                    return [409, ['ok' => false, 'reason' => 'settings-changed', 'hash' => $hash, 'message' => Words::say('editions.settings.changed')]];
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
                foreach (['name' => 'editions.settings.name-kind', 'blogTitle' => 'editions.settings.blog-kind'] as $k => $word) {
                    $was = ($now[$k] ?? '') !== '';
                    if ($was === (($settings[$k] ?? '') !== '')) {
                        continue;
                    }
                    if ($k === 'blogTitle' && !$was && ($now['name'] ?? '') !== '' && ($settings['name'] ?? '') !== '') {
                        if ($this->files($row)->pathless() === 0) {
                            continue;
                        }
                        return $refuse($k, Words::say('editions.settings.blog-pages'));
                    }
                    return $refuse($k, Words::say($word));
                }
            }
            $out = [];
            foreach (array_keys(Editions::SETTINGS) as $k) {
                $out[$k] = $settings[$k] ?? '';
            }
            $bytes = json_encode((object) $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            // What is written is measured (the review of #311, 低-3): a value the site does not use is
            // not checked, and a line separator is written escaped; past VERSION_BYTES, site.json kept
            // before the next save would be a version that cannot be read nor put back. The look too.
            if (strlen($bytes) > SiteFiles::VERSION_BYTES) {
                return $refuse(null, Words::say('editions.settings.too-large', ['max' => intdiv(SiteFiles::VERSION_BYTES, 1024)]));
            }
            if ($dry) {
                return [200, ['ok' => true, 'settings' => $out, 'hash' => $hash]];
            }
            $this->hook('write');
            // site.json before kept in history/ (site-settings.md §6.2.6).
            [$error, $rewrote, $unserved, $more] = $this->files($row)->replace($file, $bytes, 'site');
            if ($error !== null) {
                return $error;
            }
            $this->topAgain($row);
            return [200, ['ok' => true, 'edition' => Editions::said($row) + ['url' => $this->editions->siteUrlOf($row), 'createdAt' => $row['created_at']], 'settings' => $out, 'hash' => hash('sha256', $bytes), 'rewrote' => $rewrote]
                + ($restored === null ? [] : ['restored' => $restored]) + ($unserved === null ? [] : ['unserved' => $unserved]) + $more];
        };
        return $dry ? $change($row) : $this->locked($row, $change);
    }

    /**
     * The page at the site's top written again from the settings just put, when it sends to $row
     * (editions.md §14.14): its name and token are said there. As it is now (sending on, or saying
     * the site is stopped), and only while it is as it was put. The settings stand whatever this does.
     */
    private function topAgain(array $row): void
    {
        $top = $this->top;
        if ($top === null || ($row['folder'] ?? null) === null) {
            return;
        }
        $root = $this->editions->siteRoot();
        $put = $top->row();
        if ($put === null || $put['id'] !== $row['id'] || !$top->mayRewrite($root)) {
            return;
        }
        $before = $top->snapshot($root);
        $wrote = null;
        try {
            $bytes = TopPage::pageOf($this->editions, $this->env, $row, $put['kind']);
            $wrote = hash('sha256', $bytes);
            $top->put($root, $bytes);
            $top->record($row['id'], $put['kind'], $wrote);
        } catch (\Throwable $e) {
            error_log('wge: the page at the site\'s top could not be written again for ' . $row['id'] . ': ' . $e->getMessage());
            try {
                $top->restore($before, $root, $wrote === null ? [] : [$wrote]);
            } catch (\Throwable $back) {
                error_log('wge: nor put back: ' . $back->getMessage());
            }
        }
    }

    // ------------------------------------------------------------ the theme (editions.md §4, rendering.md §4)

    private function theme(array $row): array
    {
        return $this->files($row)->theme();
    }

    private function putTheme(array $row, array $input, \stdClass $raw): array
    {
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refused = $this->files($row)->checkTheme($input, $raw);
        if ($refused !== null) {
            return $refused;
        }
        return $this->locked($row, fn (array $row): array => $this->files($row)->putTheme($input, $raw));
    }

    // A version before of the edition's theme put back (site-settings.md §6), as a save is (a past edition's at the root, never).
    private function restoreTheme(array $row, array $input): array
    {
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refused = $this->files($row)->checkRestore($input);
        if ($refused !== null) {
            return $refused;
        }
        return $this->locked($row, fn (array $row): array => $this->files($row)->restoreTheme($input));
    }

    // ------------------------------------------------------------ the data types (editions.md §4, data.md §2)

    private function types(array $row): array
    {
        $refused = $this->notASite($row);
        if ($refused !== null) {
            return $refused;
        }
        return $this->files($row)->types();
    }

    private function putTypes(array $row, array $input, \stdClass $raw): array
    {
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refused = $this->notASite($row);
        if ($refused !== null) {
            return $refused;
        }
        $files = $this->files($row);
        $refused = $files->checkTypes($input, $raw);
        if ($refused !== null) {
            return $refused;
        }
        // What is there now (the plugins and the things), looked at under the locks when it is written.
        if ($input['dryRun'] ?? false) {
            [$refused, $affected, $unchecked] = $files->lookTypes($input['types']);
            return $refused ?? [200, ['ok' => true, 'affected' => $affected] + $unchecked];
        }
        return $this->locked($row, fn (array $row): array => $this->files($row)->putTypes($input, $raw));
    }

    // A version before of the edition's types put back (site-settings.md §6.2.4), as a save is: its look
    // first (dryRun, not held); a past edition's at the root, never.
    private function restoreTypes(array $row, array $input): array
    {
        if (Editions::pastAtRoot($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-past']];
        }
        $refused = $this->notASite($row) ?? $this->files($row)->checkTypesRestore($input);
        if ($refused !== null) {
            return $refused;
        }
        if ($input['dryRun'] ?? false) {
            return $this->files($row)->restoreTypes($input);
        }
        return $this->locked($row, fn (array $row): array => $this->files($row)->restoreTypes($input));
    }

    /**
     * The edition's files as SiteFiles changes them (its theme and types, editions.md §4): its data
     * folder, opened as its row says, its database and its settings.
     */
    private function files(array $row): SiteFiles
    {
        $dir = $this->editions->dataOf($row);
        return new SiteFiles(
            $dir,
            fn (): array|string => ($this->open)($row),
            fn (): PDO => ($this->database)($dir),
            $this->source,
            fn (): \Closure|string => $this->editions->settingsOf($row, $this->env),
            $this->testHook,
            name: 'the edition ' . $row['id'],
            // An edition has no forms' rules (the front's; the review of #312: said, not guessed).
            rules: false,
        );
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
            // Renamed meanwhile, another edition with the id now (edition-rename.md §8.2).
            if (Editions::changed($this->expectedKey, $now)) {
                return Editions::changedRefusal();
            }
            if (Editions::pastAtRoot($now)) {
                return [409, ['ok' => false, 'reason' => 'edition-past']];
            }
            if ($now['state'] !== $row['state'] || $now['dir'] !== $row['dir']) {
                return [409, ['ok' => false, 'reason' => 'busy', 'message' => Words::say('editions.state-changed')]];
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
            return [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => Words::say('editions.settings.unreadable', ['detail' => $get])]];
        }
        return $get('name') === '' ? [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => Words::say('editions.types.not-a-site')]] : null;
    }

    // ------------------------------------------------------------ taking one off (editions.md §8.1)

    private function remove(array $row, array $input): array
    {
        if (Editions::isFirst($row)) {
            return [409, ['ok' => false, 'reason' => 'edition-first', 'message' => Words::say('editions.remove.first')]];
        }
        if ($row['state'] !== 'preparing') {
            return [409, ['ok' => false, 'reason' => 'edition-not-preparing', 'message' => Words::say('editions.remove.not-preparing')]];
        }
        if (($input['confirm'] ?? null) !== $row['id']) {
            return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => Words::say('editions.remove.confirm')]];
        }
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return self::busy();
        }
        try {
            $row = $this->editions->find($row['id']);
            if ($row !== null && Editions::changed($this->expectedKey, $row)) {
                return Editions::changedRefusal();
            }
            if ($row === null || $row['state'] !== 'preparing') {
                return [409, ['ok' => false, 'reason' => 'edition-not-preparing', 'message' => Words::say('editions.remove.not-preparing')]];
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

    private static function busy(): array
    {
        return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::busy()]];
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
