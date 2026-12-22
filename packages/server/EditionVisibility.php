<?php
// How each edition is shown (2026-12-07, editions.md §5.1): to everyone ("public"), to everyone but
// search engines ("noindex": its pages say noindex, nofollow, and no sitemap nor feed is written),
// or only to those the front lets see it ("private": written in its data, where no web server serves
// it, and seen through the way of viewing, PrivateView). Changing it writes the edition again: in
// the same place between public and noindex; between those and private, in the other place, its
// pictures (whose only copy is where it is written) copied first and taken off the old place last,
// and nothing there that WGE did not write touched. A live edition made private leaves a page that
// says the site is stopped at the root and at each path it wrote (StoppedPages, §5.2); a past one
// takes the pages a switch put for it off the root (MovedPages::hide). Each state has its own way
// when none is chosen, as it always was: a server that chooses none is as before, byte for byte.
// An edition kept in its own folder (2026-12-12, §14.14) goes between its folder and its data as a
// past one does, whatever its state; while the page at the site's top sends to it, that page says
// the site is stopped as long as it is private.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

// Its refusals and notes, in the language of the request (admin-english.md §33).
require_once __DIR__ . '/Words.php';

final class EditionVisibility
{
    /** The names Api gives the files it keeps in media/. */
    private const MEDIA_NAME = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    /** A page's or a post's folder in the blog. */
    private const POST_DIR = '/^[a-z0-9][a-z0-9-]{0,63}$/D';

    public function __construct(
        private readonly Editions $editions,
        /**
         * Opens an edition as its row says (its state, its place, how it is shown): its Api, its
         * database and the folder it is written to; a string says why it cannot be opened.
         *
         * @var \Closure(array): (array{api: Api, db: PDO, siteDir: string}|string)
         */
        private readonly \Closure $open,
        /** The environment, by name (the first edition's settings: the stopped pages' words) */
        private readonly \Closure $env,
        /** WGE_SITE_DIR: the site's root, where the live edition is written */
        private readonly string $siteDir,
        private readonly MovedPages $moved,
        private readonly StoppedPages $stopped,
        /** An edition's database, by its data folder (its ledger of files, read without opening it) */
        private readonly \Closure $database,
        /**
         * For the tests only (WGE_TEST_ADMIN): given a point (visibility-written, visibility-cleared),
         * throws where the test makes it fail. Null: nothing.
         *
         * @var (\Closure(string): void)|null
         */
        private readonly ?\Closure $testHook = null,
        /**
         * The page put at the site's top while the editions are each in their own folder (editions.md
         * §14.6): it says the site is stopped while the edition it sends to is private. Null: none.
         */
        private readonly ?TopPage $top = null,
    ) {
    }

    /**
     * POST /api/editions/{id}/visibility and --edition-visibility (editions.md §6): body
     * {visibility: "public"|"noindex"|"private", confirm?: string, revoke?: bool, sweep?: bool}.
     * Making the live edition private needs its name tag in confirm (as taking one off needs its id,
     * §8.1). To a private one, revoke makes the cookies given before no longer taken, and sweep takes
     * off where it was served the files WGE left there (those with the bytes WGE wrote; §5.1). $key:
     * what the screen was given with the edition it showed (edition-rename.md §3.4): another edition with
     * the id now is refused (409 edition-changed), checked under the lock; null (a front): as before.
     * $beforeFiles: called under that lock once nothing refuses it, just before its files are written
     * (edition-rename.md §9.8: the entry takes WebGenEngine's block out of every folder then); never
     * for one refused, nor where it is shown as asked already. Null (a front): nothing.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function change(string $id, mixed $input, ?string $key = null, ?\Closure $beforeFiles = null): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $to = $input['visibility'] ?? null;
        if (!is_string($to) || !in_array($to, Editions::VISIBILITIES, true)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.visibility')]];
        }
        foreach (['revoke', 'sweep'] as $flag) {
            if (!is_bool($input[$flag] ?? false)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.truth', ['name' => $flag])]];
            }
            if (($input[$flag] ?? false) && $to !== 'private') {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.private-only', ['name' => $flag])]];
            }
        }
        if (($first = $this->editions->find($id)) === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        if (Editions::changed($key, $first)) {
            return Editions::changedRefusal();
        }
        // As a switch: its files move, so nothing else writes meanwhile (editions.md §6).
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::busy()]];
        }
        try {
            $row = $this->editions->find($id);
            if ($row === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            if (Editions::changed($key, $row)) {
                return Editions::changedRefusal();
            }
            return $this->changeLocked($row, $to, $input, $beforeFiles);
        } finally {
            $this->editions->unlock($lock);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function changeLocked(array $row, string $to, array $input, ?\Closure $beforeFiles = null): array
    {
        $before = Editions::visibilityOf($row);
        $keep = Editions::visibilityToKeep($row['state'], $to);
        if ($before === $to) {
            $more = [];
            if ($to === 'private') {
                // Asked of a private one, each on its own (server.md §6.5, editions.md §5.1): the
                // cookies given before no longer taken; WGE's files left where it was served taken off
                // (those with other bytes are said, never touched).
                if ($input['revoke'] ?? false) {
                    $more['revoked'] = $this->editions->renewPrivate($row['id']);
                }
                if ($input['sweep'] ?? false) {
                    [$swept, $foreign] = $this->sweep($row);
                    $more['swept'] = $swept;
                    if ($foreign !== []) {
                        $more['foreign'] = ['count' => count($foreign), 'sample' => array_slice($foreign, 0, 20)];
                    }
                }
            } elseif ($row['visibility_set'] !== $keep) {
                $this->editions->setVisibility($row['id'], $keep);
            }
            return [200, ['ok' => true, 'changed' => false, 'visibility' => $to, 'rewrote' => 0, 'edition' => $this->editions->describedOne($this->editions->find($row['id']))] + $more];
        }
        $live = $row['state'] === 'live';
        $folder = $row['folder'] ?? null;
        $isTop = $this->isTop($row);
        // Stopping the live site: its name tag typed, so it is never stopped by a slip (as §8.1). So
        // too an edition the site's top sends to (the top says the site is stopped), and a live one
        // in its folder (§14.14).
        if (($live || $isTop) && $to === 'private' && ($input['confirm'] ?? null) !== $row['label']) {
            $what = match (true) {
                $folder === null => 'editions.visibility.confirm-stop',
                $isTop && $live => 'editions.visibility.confirm-top-live',
                $isTop => 'editions.visibility.confirm-top',
                default => 'editions.visibility.confirm-folder',
            };
            return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => Words::say($what, ['label' => $row['label']])]];
        }
        $new = ['visibility_set' => $keep] + $row;
        $a = ($this->open)($row);
        if (is_string($a)) {
            return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => $a]];
        }
        if ($before !== 'private' && $to !== 'private') {
            if ($beforeFiles !== null) {
                $beforeFiles();
            }
            return $this->inPlace($row, $new, $to);
        }
        // What is moved is known by the ledger of files: a site of pages only.
        if (!$a['api']->isSite()) {
            return [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => Words::say('editions.visibility.not-a-site')]];
        }
        $newDir = $this->editions->siteDirOf($new);
        // Shown again where it is served: nothing else may be at the paths it writes there (the
        // ledger says they are its own, and the pages would be written over the operator's file).
        if ($before === 'private') {
            $taken = [];
            foreach ($this->toWrite($a, $to) as $path) {
                if ($this->occupied($newDir, $path, $row['visibility_written'] ?? [])) {
                    $taken[] = $path;
                }
            }
            if ($taken !== []) {
                return [409, ['ok' => false, 'reason' => 'path-occupied', 'path' => $taken[0], 'paths' => array_slice($taken, 0, 20), 'message' => count($taken) === 1
                    ? Words::say('editions.visibility.occupied', ['path' => $taken[0]])
                    : Words::say('editions.visibility.occupied-more', ['path' => $taken[0], 'count' => count($taken) - 1])]];
            }
        }
        if ($to === 'private') {
            foreach ($this->editions->servedDirs() as $served) {
                if (self::within($newDir, $served)) {
                    return [409, ['ok' => false, 'reason' => 'private-place', 'message' => Words::say('editions.visibility.private-place', ['folder' => Editions::PRIVATE_DIR])]];
                }
            }
        }
        $words = null;
        // Only the live one at the root stops the root (its pages say so); one in a folder leaves it.
        if ($live && $folder === null && $to === 'private') {
            $get = $this->editions->settingsOf($row, $this->env);
            $checked = is_string($get) ? $get : Editions::checkSettings($get, static fn (string $k): string => $k);
            if (is_string($checked)) {
                return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => $checked]];
            }
            $words = StoppedPages::pageFor($checked);
        }
        if ($beforeFiles !== null) {
            $beforeFiles();
        }
        return $this->moveTo($row, $new, $to, $a, (string) $newDir, $words);
    }

    /** Between public and noindex: the edition written again where it is. @return array{0: int, 1: array<string, mixed>} */
    private function inPlace(array $row, array $new, string $to): array
    {
        // The page at the site's top, as it is, for a failure to put back (§14.14).
        $topSnap = $this->isTop($row) ? $this->top?->snapshot($this->siteDir) : null;
        $topWrote = null;
        $this->editions->setVisibility($row['id'], $new['visibility_set']);
        try {
            $edition = ($this->open)($new);
            if (is_string($edition)) {
                throw new \RuntimeException($edition);
            }
            $rewrote = count($edition['api']->rebuildSite());
            // Sending on to it: its token is said only while it is shown to everyone.
            if ($topSnap !== null) {
                $this->rewriteTop($new, 'redirect', $topWrote);
            }
            $this->hook('visibility-written');
        } catch (\Throwable $e) {
            error_log('wge: showing the edition ' . $row['id'] . ' as ' . $to . ' failed: ' . $e->getMessage());
            $errors = [];
            try {
                $this->editions->putVisibilityBack($row);
                $again = ($this->open)($row);
                if (is_string($again)) {
                    throw new \RuntimeException($again);
                }
                $again['api']->rebuildSite();
            } catch (\Throwable $back) {
                $errors[] = $back->getMessage();
            }
            if ($topSnap !== null) {
                try {
                    $this->top?->restore($topSnap, $this->siteDir, $topWrote === null ? [] : [$topWrote]);
                } catch (\Throwable $back) {
                    $errors[] = 'the page at the top: ' . $back->getMessage();
                }
            }
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage(), 'restored' => $errors === [], 'errors' => $errors]];
        }
        return [200, ['ok' => true, 'changed' => true, 'visibility' => $to, 'rewrote' => $rewrote, 'edition' => $this->editions->describedOne($this->editions->find($row['id']))]];
    }

    /**
     * To or from private: the edition written in its new place, then taken off the old one.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function moveTo(array $row, array $new, string $to, array $a, string $newDir, ?string $words): array
    {
        $root = $this->siteDir;
        $before = Editions::visibilityOf($row);
        $oldDir = $a['siteDir'];
        // Where it is (editions.md §14.14): only the live one at the root stops the root and takes the
        // pages put back; one in its own folder goes between it and its data as a past one does, and
        // the pages a switch put for its folder are kept apart while it is private.
        $atRoot = $row['state'] === 'live' && ($row['folder'] ?? null) === null;
        $stubKey = Editions::stubKeyOf($row);
        $isTop = $this->isTop($row);
        $db = $a['db'];
        // As they are, for a failure to put back.
        $ledger = $this->ledger($db);
        $snap = [
            'stopped' => $this->stopped->snapshot($root),
            'moved' => $this->moved->snapshot($root),
            'hidden' => $this->moved->hiddenSnapshot(),
            'top' => $isTop ? $this->top?->snapshot($root) : null,
        ];
        $done = ['made' => false, 'media' => [], 'stopped' => [], 'hidden' => [], 'shown' => [], 'dropped' => []];
        // What is at the paths it writes in the new place, before: a failure takes off only what this wrote.
        $toWrite = $this->toWrite($a, $to);
        $done['before'] = [];
        foreach ($toWrite as $path) {
            $done['before'][$path] = is_file($newDir . '/' . $path) && !is_link($newDir . '/' . $path) ? (string) hash_file('sha256', $newDir . '/' . $path) : null;
        }
        $rewrote = 0;
        try {
            if (!is_dir($newDir)) {
                if (!@mkdir($newDir, 0775, true)) {
                    throw new \RuntimeException('cannot make the folder it is written to');
                }
                $done['made'] = true;
            }
            // Its pictures first: their only copy is where it is written (taken off the old place last).
            $done['media'] = $this->copyMedia($oldDir, $newDir);
            // Made private: what WGE wrote where it was served, by its bytes, so that what is left
            // there with them later is known to be WGE's, and anything else is not (§5.1).
            $this->editions->setVisibility($row['id'], $new['visibility_set'], $to === 'private' ? $this->writtenIn($oldDir, $a, $ledger) : []);
            $done['visibility'] = true;
            $b = ($this->open)($new);
            if (is_string($b)) {
                throw new \RuntimeException('cannot open it as ' . $to . ': ' . $b);
            }
            $done['written'] = true;
            $rewrote = count($b['api']->rebuildSite());
            // The site's top sends to it: it says the site is stopped while it is private, and sends
            // on to it again once it is shown (§14.6).
            if ($snap['top'] !== null) {
                $done['top'] = null;
                $this->rewriteTop($new, $to === 'private' ? 'stopped' : 'redirect', $done['top']);
            }
            $this->hook('visibility-written');

            // The old place: what it wrote there, and nothing else. A publish begun before the lock
            // may have added a page meanwhile: the ledger is read again, and both are taken off.
            $done['cleared'] = true;
            $paths = array_values(array_unique(array_merge(array_keys($ledger), array_keys($this->ledger($db)))));
            if ($atRoot && $to === 'private') {
                // The live site stopped: the page that says so where it wrote its pages and posts, and
                // at the root's index.html if nothing is there; its other files go.
                $targets = array_values(array_unique(array_merge(
                    array_values(array_filter($paths, static fn (string $p): bool => str_ends_with($p, '.html'))),
                    $this->blogPages($oldDir),
                )));
                $done['stopped'] = $this->stop($targets, (string) $words);
                $this->clearPlace($oldDir, array_values(array_diff($paths, $done['stopped'])), $newDir, true);
            } else {
                $this->clearPlace($oldDir, $paths, $newDir, $oldDir !== $root);
            }
            if ($atRoot && $before === 'private') {
                // Shown again: the real pages are written over the pages put; those left go.
                $done['unstopped'] = $this->stopped->takeAway($root);
            }
            if ($stubKey !== null && $to === 'private') {
                $done['hidden'] = $this->moved->hide($stubKey, $root);
            }
            if ($stubKey !== null && $before === 'private') {
                [$done['shown'], $done['dropped']] = $this->moved->show($stubKey, $root);
            }
            $this->hook('visibility-cleared');
        } catch (\Throwable $e) {
            error_log('wge: showing the edition ' . $row['id'] . ' as ' . $to . ' failed: ' . $e->getMessage());
            $errors = $this->putBack($row, $new, $oldDir, $newDir, $db, $ledger, $snap, $done);
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage(), 'restored' => $errors === [], 'errors' => $errors]];
        }
        $left = $oldDir === $root ? [] : $this->leftIn($oldDir);
        return [200, ['ok' => true, 'changed' => true, 'visibility' => $to, 'rewrote' => $rewrote, 'edition' => $this->editions->describedOne($this->editions->find($row['id']))]
            + ($done['stopped'] !== [] ? ['stopped' => count($done['stopped'])] : [])
            + ($done['hidden'] !== [] ? ['stubsHidden' => count($done['hidden'])] : [])
            + ($done['shown'] !== [] || $done['dropped'] !== [] ? ['stubsShown' => count($done['shown']), 'stubsDropped' => count($done['dropped'])] : [])
            + ($left === [] ? [] : ['leftBehind' => $left])];
    }

    /**
     * After a failure: the way it was shown, its ledger, its pictures, the root's pages put, and the
     * edition written again where it was; what this wrote in the new place taken away. Returns what
     * could not be put back.
     *
     * @return list<string>
     */
    private function putBack(array $row, array $new, string $oldDir, string $newDir, PDO $db, array $ledger, array $snap, array $done): array
    {
        $root = $this->siteDir;
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): void {
            try {
                $do();
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
            }
        };
        if ($done['visibility'] ?? false) {
            $try('the way it is shown', fn () => $this->editions->putVisibilityBack($row));
        }
        // The pictures where they were first: their only copy may be in the new place by now.
        $try('the pictures', fn () => $this->copyMedia($newDir, $oldDir));
        $try('the ledger', fn () => $this->setLedger($db, $ledger));
        if ($newDir === $root) {
            // Shown again at the root, then not: what was written there goes, the pages put come back.
            $try('the root', function () use ($root, $snap, $done): void {
                $this->removeWritten($root, $done['before'], $done['media']);
                $this->stopped->restore($snap['stopped'], $root);
                // A page it wrote over a stub (a page published while stopped) took the stub's row: both back.
                $this->moved->restore($snap['moved'], $root);
            });
        }
        if ($oldDir === $root) {
            // Stopped, then not: the pages put go (the real ones are written again just below).
            $try('the pages put', function () use ($root, $snap, $done): void {
                foreach ($done['stopped'] as $path) {
                    if ($this->stopped->isStopped($path, $root . '/' . $path)) {
                        StoppedPages::removeFile($root, $path);
                    }
                }
                $this->stopped->restore($snap['stopped'], $root);
            });
        }
        $try('the edition where it was', function () use ($row): void {
            $edition = ($this->open)($row);
            if (is_string($edition)) {
                throw new \RuntimeException($edition);
            }
            $edition['api']->rebuildSite();
        });
        if ($done['hidden'] !== [] || $done['shown'] !== [] || $done['dropped'] !== []) {
            $try('the pages a switch put', function () use ($root, $snap, $done): void {
                foreach ($done['shown'] as $path) {
                    if ($this->moved->isStub($path, $root . '/' . $path)) {
                        StoppedPages::removeFile($root, $path);
                    }
                }
                $this->moved->restore($snap['moved'], $root);
                $this->moved->restoreHidden($snap['hidden']);
            });
        }
        if (($done['top'] ?? null) !== null && $snap['top'] !== null && $this->top !== null) {
            $try('the page at the top', fn () => $this->top->restore($snap['top'], $root, [$done['top']]));
        }
        if ($newDir !== $root) {
            $try('the new place', function () use ($newDir, $done): void {
                if ($done['made']) {
                    self::removeTree($newDir);
                    return;
                }
                $this->removeWritten($newDir, $done['before'], $done['media']);
                self::removeEmpty($newDir);
            });
        }
        return $errors;
    }

    /**
     * The paths an edition writes where it goes, by what it wrote where it is ($a, opened there):
     * its ledger, its blog's pages, its blog's style and feed (a feed only when shown to everyone).
     *
     * @return list<string>
     */
    private function toWrite(array $a, string $to): array
    {
        $paths = array_keys($this->ledger($a['db']));
        foreach ($this->blogPages($a['siteDir']) as $page) {
            $paths[] = $page;
        }
        if (is_dir($a['siteDir'] . '/blog')) {
            $paths[] = 'blog/style.css';
            if ($to === 'public') {
                $paths[] = 'blog/feed.xml';
            }
        }
        if ($to === 'public') {
            $paths[] = 'sitemap.xml';
        }
        return array_values(array_unique(array_map('strval', $paths)));
    }

    /**
     * Whether something not WGE's is at $dir/$path, or a file where one of its folders goes. At the
     * site's root, the pages put while the live one was stopped and those a switch put are WGE's.
     */
    private function occupied(string $dir, string $path, array $written = []): bool
    {
        $file = $dir . '/' . $path;
        if (file_exists($file) || is_link($file)) {
            if ($dir === $this->siteDir && ($this->stopped->isStopped($path, $file) || $this->moved->isStub($path, $file))) {
                return false;
            }
            // Left there by WGE with the bytes it wrote before the edition was made private: its own.
            if (isset($written[$path]) && is_file($file) && !is_link($file) && hash_file('sha256', $file) === $written[$path]) {
                return false;
            }
            // A sitemap WGE did not write is left alone when it is written (Api::writeOwned): no clash.
            return $path !== 'sitemap.xml';
        }
        for ($sub = dirname($path); $sub !== '.' && $sub !== ''; $sub = dirname($sub)) {
            if (is_link($dir . '/' . $sub) || (file_exists($dir . '/' . $sub) && !is_dir($dir . '/' . $sub))) {
                return true;
            }
        }
        return false;
    }

    /**
     * After a failure: takes off $dir what this wrote there, and only that: each file at a path of
     * $before that was not there, or whose bytes changed (a WGE page written over: put back from its
     * snapshot after), and the pictures this copied.
     *
     * @param array<string, string|null> $before path => SHA-256 before (null: nothing)
     * @param list<string> $media
     */
    private function removeWritten(string $dir, array $before, array $media): void
    {
        foreach ($before as $path => $sha) {
            $file = $dir . '/' . $path;
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            if ($sha === null || hash_file('sha256', $file) !== $sha) {
                StoppedPages::removeFile($dir, (string) $path);
            }
        }
        foreach ($media as $name) {
            StoppedPages::removeFile($dir, 'media/' . $name);
        }
    }

    /**
     * What is where a private edition was served, at its paths (editions.md §5.1): [left, foreign].
     * Left: WGE's, by their bytes: those it had written there when the edition was made private
     * (visibility_written), and its pictures (the same bytes as in its private place). Foreign:
     * anything else there (the operator's, say), never touched. At the live site's root, the pages
     * that say it is stopped and the pages switches put are neither.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function leftPublic(array $row): array
    {
        if (!Editions::isPrivate($row)) {
            return [[], []];
        }
        $public = $this->editions->siteDirOf(['visibility_set' => null] + $row);
        $private = $this->editions->privateDirOf($row);
        $db = ($this->database)($this->editions->dataOf($row));
        $paths = array_keys($this->ledger($db));
        foreach ($this->blogPages($private) as $page) {
            $paths[] = $page;
        }
        array_push($paths, 'blog/index.html', 'blog/feed.xml', 'blog/style.css');
        $written = $row['visibility_written'] ?? [];
        array_push($paths, ...array_keys($written));
        $left = [];
        $foreign = [];
        foreach (array_unique(array_map('strval', $paths)) as $path) {
            $file = $public . '/' . $path;
            if (!is_file($file) || is_link($file) || ($public === $this->siteDir && ($this->stopped->isStopped($path, $file) || $this->moved->isStub($path, $file)))) {
                continue;
            }
            if (isset($written[$path]) && hash_file('sha256', $file) === $written[$path]) {
                $left[] = $path;
            } else {
                $foreign[] = $path;
            }
        }
        foreach (is_dir($public . '/media') && !is_link($public . '/media') ? (scandir($public . '/media') ?: []) : [] as $name) {
            if (preg_match(self::MEDIA_NAME, $name) === 1 && is_file($private . '/media/' . $name) && hash_file('sha256', $private . '/media/' . $name) === hash_file('sha256', $public . '/media/' . $name)) {
                $left[] = 'media/' . $name;
            }
        }
        sort($left);
        sort($foreign);
        return [$left, $foreign];
    }

    /**
     * Takes a private edition's leftovers off where it was served (leftPublic's left, WGE's by their
     * bytes): at the live site's root, an HTML page becomes the page that says it is stopped, and the
     * rest goes; elsewhere, they go. Returns [how many, the foreign ones, left as they are].
     *
     * @return array{0: int, 1: list<string>}
     */
    private function sweep(array $row): array
    {
        [$left, $foreign] = $this->leftPublic($row);
        if ($left === []) {
            return [0, $foreign];
        }
        $public = $this->editions->siteDirOf(['visibility_set' => null] + $row);
        $html = null;
        if ($public === $this->siteDir) {
            $get = $this->editions->settingsOf($row, $this->env);
            $checked = is_string($get) ? null : Editions::checkSettings($get, static fn (string $k): string => $k);
            $html = is_array($checked) ? StoppedPages::pageFor($checked) : null;
        }
        $put = [];
        foreach ($left as $path) {
            if ($html !== null && str_ends_with($path, '.html') && self::linkFree($public, $path)) {
                MovedPages::write($public . '/' . $path, $html);
                $put[$path] = hash('sha256', $html);
            } else {
                StoppedPages::removeFile($public, $path);
            }
        }
        if ($put !== []) {
            $this->stopped->record($put);
        }
        if ($public !== $this->siteDir) {
            self::removeEmpty($public);
        }
        error_log('wge: the private edition ' . $row['id'] . ' had ' . count($left) . ' files left where it was served; taken off');
        return [count($left), $foreign];
    }

    /**
     * What WGE wrote in $dir for the edition opened as $a there: its ledger's files (its sitemap
     * among them), its blog's pages, style and feed: path => SHA-256, those that are there.
     *
     * @param array<string, string> $ledger
     * @return array<string, string>
     */
    private function writtenIn(string $dir, array $a, array $ledger): array
    {
        $paths = array_keys($ledger);
        foreach ($this->blogPages($dir) as $page) {
            $paths[] = $page;
        }
        // A sitemap is WGE's only where its ledger says so (an operator's own is never counted).
        array_push($paths, 'blog/feed.xml', 'blog/style.css');
        $out = [];
        foreach (array_unique(array_map('strval', $paths)) as $path) {
            $file = $dir . '/' . $path;
            if (is_file($file) && !is_link($file)) {
                $out[$path] = (string) hash_file('sha256', $file);
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Puts the page that says the site is stopped at each of $targets (files WGE wrote there, written
     * over) and at index.html where nothing is; never over a file WGE did not write. Returns the paths.
     *
     * @param list<string> $targets
     * @return list<string>
     */
    private function stop(array $targets, string $html): array
    {
        $root = $this->siteDir;
        $sha = hash('sha256', $html);
        $put = [];
        foreach ($targets as $path) {
            if (self::linkFree($root, $path) && (is_file($root . '/' . $path) || !file_exists($root . '/' . $path))) {
                MovedPages::write($root . '/' . $path, $html);
                $put[$path] = $sha;
            }
        }
        if (!isset($put['index.html']) && !file_exists($root . '/index.html') && !is_link($root . '/index.html')) {
            MovedPages::write($root . '/index.html', $html);
            $put['index.html'] = $sha;
        }
        $this->stopped->record($put);
        return array_map('strval', array_keys($put));
    }

    /**
     * Takes what the edition wrote in $dir off it: the files of its ledger ($paths), its blog (its
     * contents page, feed, style and each post's page) when $blog, and its pictures that are in
     * $kept too (the same bytes), or those named in $only. Folders left empty go; nothing else.
     *
     * @param list<string> $paths
     * @param list<string>|null $only the pictures to take off (those this copied), instead of those in $kept
     */
    private function clearPlace(string $dir, array $paths, ?string $kept, bool $blog, ?array $only = null): void
    {
        foreach ($paths as $path) {
            StoppedPages::removeFile($dir, (string) $path);
        }
        if ($blog) {
            foreach (array_merge($this->blogPages($dir), ['blog/feed.xml', 'blog/style.css']) as $path) {
                if (is_file($dir . '/' . $path) && !$this->stopped->isStopped($path, $dir . '/' . $path)) {
                    StoppedPages::removeFile($dir, $path);
                }
            }
        }
        $media = $dir . '/media';
        if (is_dir($media) && !is_link($media)) {
            foreach (scandir($media) ?: [] as $name) {
                if (preg_match(self::MEDIA_NAME, $name) !== 1 || !is_file($media . '/' . $name)) {
                    continue;
                }
                $go = $only !== null
                    ? in_array($name, $only, true)
                    : $kept !== null && is_file($kept . '/media/' . $name) && hash_file('sha256', $kept . '/media/' . $name) === hash_file('sha256', $media . '/' . $name);
                if ($go) {
                    StoppedPages::removeFile($dir, 'media/' . $name);
                }
            }
        }
        if ($dir !== $this->siteDir) {
            self::removeEmpty($dir);
        }
    }

    /** The blog's pages in $dir: its contents page and each post's (blog/<id>/index.html). @return list<string> */
    private function blogPages(string $dir): array
    {
        $out = [];
        if (is_file($dir . '/blog/index.html')) {
            $out[] = 'blog/index.html';
        }
        foreach (is_dir($dir . '/blog') && !is_link($dir . '/blog') ? (scandir($dir . '/blog') ?: []) : [] as $name) {
            if (preg_match(self::POST_DIR, $name) === 1 && is_dir($dir . '/blog/' . $name) && !is_link($dir . '/blog/' . $name) && is_file($dir . '/blog/' . $name . '/index.html')) {
                $out[] = 'blog/' . $name . '/index.html';
            }
        }
        return $out;
    }

    /** Copies the pictures of $from/media into $to/media that are not there yet. @return list<string> those copied */
    private function copyMedia(string $from, string $to): array
    {
        $copied = [];
        if (!is_dir($from . '/media') || is_link($from . '/media') || realpath($from) === realpath($to)) {
            return [];
        }
        foreach (scandir($from . '/media') ?: [] as $name) {
            if (preg_match(self::MEDIA_NAME, $name) !== 1 || !is_file($from . '/media/' . $name) || is_file($to . '/media/' . $name)) {
                continue;
            }
            if (!is_dir($to . '/media') && !mkdir($to . '/media', 0775, true)) {
                throw new \RuntimeException('cannot make media/');
            }
            $tmp = $to . '/media/.' . $name . '.' . bin2hex(random_bytes(4));
            if (!copy($from . '/media/' . $name, $tmp) || hash_file('sha256', $tmp) !== hash_file('sha256', $from . '/media/' . $name) || !rename($tmp, $to . '/media/' . $name)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot copy the picture ' . $name);
            }
            $copied[] = $name;
        }
        return $copied;
    }

    /** @return array<string, string> the edition's ledger of files, path => page */
    private function ledger(PDO $db): array
    {
        $out = [];
        foreach ($db->query('SELECT path, page FROM site_files')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['path']] = (string) $r['page'];
        }
        return $out;
    }

    private function setLedger(PDO $db, array $ledger): void
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec('DELETE FROM site_files');
            $q = $db->prepare('INSERT INTO site_files (path, page) VALUES (?, ?)');
            foreach ($ledger as $path => $page) {
                $q->execute([(string) $path, (string) $page]);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Files left in $dir but its pictures (what the operator put there), by path. @return list<string> */
    private function leftIn(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            if (!str_starts_with($rel, 'media/')) {
                $out[] = $rel;
            }
        }
        sort($out);
        return $out;
    }

    /** Whether the page at the site's top sends to the edition $row, kept in its own folder (§14.14). */
    private function isTop(array $row): bool
    {
        return ($row['folder'] ?? null) !== null && $this->top !== null && ($this->top->row()['id'] ?? null) === $row['id'];
    }

    /**
     * Writes the page at the site's top again for $row as $kind says, and records it, only while it
     * is as it was put (§14.14: a file changed or taken away by hand is left so). $wrote is given the
     * SHA-256 of what it writes before it is written (a failure after knows the file as this one's),
     * and stays null when it writes nothing.
     */
    private function rewriteTop(array $row, string $kind, ?string &$wrote): void
    {
        if ($this->top === null || !$this->top->mayRewrite($this->siteDir)) {
            return;
        }
        $bytes = TopPage::pageOf($this->editions, $this->env, $row, $kind);
        $wrote = hash('sha256', $bytes);
        $this->top->put($this->siteDir, $bytes);
        $this->top->record($row['id'], $kind, $wrote);
    }

    private function hook(string $point): void
    {
        if ($this->testHook !== null) {
            ($this->testHook)($point);
        }
    }

    /** Whether $path is $dir or in it (by their real paths where they are). */
    private static function within(string $path, string $dir): bool
    {
        $real = static function (string $p): string {
            $r = realpath($p);
            if ($r === false) {
                $parent = realpath(dirname($p));
                $r = $parent === false ? $p : $parent . '/' . basename($p);
            }
            return rtrim($r, '/');
        };
        return $real($path) === $real($dir) || str_starts_with($real($path) . '/', $real($dir) . '/');
    }

    private static function linkFree(string $root, string $path): bool
    {
        $at = $root;
        foreach (explode('/', $path) as $part) {
            $at .= '/' . $part;
            if (is_link($at)) {
                return false;
            }
        }
        return true;
    }

    private static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($dir . '/' . $name);
            }
        }
        @rmdir($dir);
    }

    /** Takes away the empty folders under $dir, and $dir when it is left empty. */
    private static function removeEmpty(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && is_dir($dir . '/' . $name) && !is_link($dir . '/' . $name)) {
                self::removeEmpty($dir . '/' . $name);
            }
        }
        if ((scandir($dir) ?: []) === ['.', '..']) {
            @rmdir($dir);
        }
    }
}
