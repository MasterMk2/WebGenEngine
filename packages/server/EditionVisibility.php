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

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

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
        /**
         * For the tests only (WGE_TEST_ADMIN): given a point (visibility-written, visibility-cleared),
         * throws where the test makes it fail. Null: nothing.
         *
         * @var (\Closure(string): void)|null
         */
        private readonly ?\Closure $testHook = null,
    ) {
    }

    /**
     * POST /api/editions/{id}/visibility and --edition-visibility (editions.md §6): body
     * {visibility: "public"|"noindex"|"private", confirm?: string}. Making the live edition private
     * needs its name tag in confirm (as taking one off needs its id, §8.1).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function change(string $id, mixed $input): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $to = $input['visibility'] ?? null;
        if (!is_string($to) || !in_array($to, Editions::VISIBILITIES, true)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'visibility は public・noindex・private のどれかです']];
        }
        if ($this->editions->find($id) === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        // As a switch: its files move, so nothing else writes meanwhile (editions.md §6).
        $lock = $this->editions->lock();
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => 'サイトの入れ替えなどが動いています。終わってからもう一度']];
        }
        try {
            $row = $this->editions->find($id);
            if ($row === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            return $this->changeLocked($row, $to, $input);
        } finally {
            $this->editions->unlock($lock);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function changeLocked(array $row, string $to, array $input): array
    {
        $before = Editions::visibilityOf($row);
        $keep = Editions::visibilityToKeep($row['state'], $to);
        if ($before === $to) {
            if ($row['visibility_set'] !== $keep) {
                $this->editions->setVisibility($row['id'], $keep);
            }
            return [200, ['ok' => true, 'changed' => false, 'visibility' => $to, 'rewrote' => 0, 'edition' => $this->editions->describedOne($this->editions->find($row['id']))]];
        }
        $live = $row['state'] === 'live';
        // Stopping the live site: its name tag typed, so it is never stopped by a slip (as §8.1).
        if ($live && $to === 'private' && ($input['confirm'] ?? null) !== $row['label']) {
            return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => '公開中のサイトを止めます。確かめのため、confirm に公開中のエディションの名札（' . $row['label'] . '）を入れてください']];
        }
        $new = ['visibility_set' => $keep] + $row;
        $a = ($this->open)($row);
        if (is_string($a)) {
            return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => $a]];
        }
        if ($before !== 'private' && $to !== 'private') {
            return $this->inPlace($row, $new, $to);
        }
        // What is moved is known by the ledger of files: a site of pages only.
        if (!$a['api']->isSite()) {
            return [409, ['ok' => false, 'reason' => 'not-a-site', 'message' => '非公開にできるのは、ページのサイト（サイトの名前があるもの）だけです']];
        }
        $newDir = $this->editions->siteDirOf($new);
        if ($to === 'private') {
            foreach ($this->editions->servedDirs() as $served) {
                if (self::within($newDir, $served)) {
                    return [409, ['ok' => false, 'reason' => 'private-place', 'message' => '非公開の置き場（' . Editions::PRIVATE_DIR . '/）が、配られるフォルダ（WGE_SITE_DIR か WGE_PREVIEW_DIR）の中にあります。運営者が置き場を分けてから']];
                }
            }
        }
        $words = null;
        if ($live && $to === 'private') {
            $get = $this->editions->settingsOf($row, $this->env);
            $checked = is_string($get) ? $get : Editions::checkSettings($get, static fn (string $k): string => $k);
            if (is_string($checked)) {
                return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => $checked]];
            }
            $words = StoppedPages::pageFor($checked);
        }
        return $this->moveTo($row, $new, $to, $a, (string) $newDir, $words);
    }

    /** Between public and noindex: the edition written again where it is. @return array{0: int, 1: array<string, mixed>} */
    private function inPlace(array $row, array $new, string $to): array
    {
        $this->editions->setVisibility($row['id'], $new['visibility_set']);
        try {
            $edition = ($this->open)($new);
            if (is_string($edition)) {
                throw new \RuntimeException($edition);
            }
            $rewrote = count($edition['api']->rebuildSite());
            $this->hook('visibility-written');
        } catch (\Throwable $e) {
            error_log('wge: showing the edition ' . $row['id'] . ' as ' . $to . ' failed: ' . $e->getMessage());
            $errors = [];
            try {
                $this->editions->setVisibility($row['id'], $row['visibility_set']);
                $again = ($this->open)($row);
                if (is_string($again)) {
                    throw new \RuntimeException($again);
                }
                $again['api']->rebuildSite();
            } catch (\Throwable $back) {
                $errors[] = $back->getMessage();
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
        $live = $row['state'] === 'live';
        $past = $row['state'] === 'past';
        $db = $a['db'];
        // As they are, for a failure to put back.
        $ledger = $this->ledger($db);
        $snap = [
            'stopped' => $this->stopped->snapshot($root),
            'moved' => $this->moved->snapshot($root),
            'hidden' => $this->moved->hiddenSnapshot(),
        ];
        $done = ['made' => false, 'media' => [], 'stopped' => [], 'hidden' => [], 'shown' => [], 'dropped' => []];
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
            $this->editions->setVisibility($row['id'], $new['visibility_set']);
            $done['visibility'] = true;
            $b = ($this->open)($new);
            if (is_string($b)) {
                throw new \RuntimeException('cannot open it as ' . $to . ': ' . $b);
            }
            $done['written'] = true;
            $rewrote = count($b['api']->rebuildSite());
            $this->hook('visibility-written');

            // The old place: what it wrote there, and nothing else. A publish begun before the lock
            // may have added a page meanwhile: the ledger is read again, and both are taken off.
            $done['cleared'] = true;
            $paths = array_values(array_unique(array_merge(array_keys($ledger), array_keys($this->ledger($db)))));
            if ($live && $to === 'private') {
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
            if ($live && $before === 'private') {
                // Shown again: the real pages are written over the pages put; those left go.
                $done['unstopped'] = $this->stopped->takeAway($root);
            }
            if ($past && $to === 'private') {
                $done['hidden'] = $this->moved->hide((string) $row['archive_path'], $root);
            }
            if ($past && $before === 'private') {
                [$done['shown'], $done['dropped']] = $this->moved->show((string) $row['archive_path'], $root);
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
        $paths = array_values(array_unique(array_merge(array_keys($ledger), array_keys($this->ledger($db)))));
        if ($done['visibility'] ?? false) {
            $try('the way it is shown', fn () => $this->editions->setVisibility($row['id'], $row['visibility_set']));
        }
        // The pictures where they were first: their only copy may be in the new place by now.
        $try('the pictures', fn () => $this->copyMedia($newDir, $oldDir));
        $try('the ledger', fn () => $this->setLedger($db, $ledger));
        if ($newDir === $root) {
            // Shown again at the root, then not: what was written there goes, the pages put come back.
            $try('the root', function () use ($root, $paths, $snap, $done): void {
                $this->clearPlace($root, $paths, null, true, $done['media']);
                $this->stopped->restore($snap['stopped'], $root);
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
        if ($newDir !== $root) {
            $try('the new place', function () use ($newDir, $paths, $done): void {
                if ($done['made']) {
                    self::removeTree($newDir);
                    return;
                }
                $this->clearPlace($newDir, $paths, null, true, $done['media']);
            });
        }
        return $errors;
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
        $db->beginTransaction();
        try {
            $db->exec('DELETE FROM site_files');
            $q = $db->prepare('INSERT INTO site_files (path, page) VALUES (?, ?)');
            foreach ($ledger as $path => $page) {
                $q->execute([(string) $path, (string) $page]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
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
