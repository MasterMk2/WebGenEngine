<?php
// Switching editions (2026-12-05, editions.md §9): an edition being prepared is made live at the
// site's root, and the live one is kept as a past one in a folder of the site (2026/); the blog's
// posts go with the live site (§9.1). First a look (preview: nothing changes), then the switch under
// the server's lock, with a backup of both editions before; a failure puts the files back and leaves
// the ledger as it was. The last switch can be taken back (undo). Files of the operator's at the root
// may be taken off it with the live one (retire), and where a page leaves the root a small page sends
// the reader on to the past folder (stubs, §9.2). How each is shown goes with it (2026-12-07, §5.1):
// one being prepared is made public by the switch; the live one keeps its way as a past one, and a
// private (stopped) live one stays private, written in its data, its stubs kept apart. A switch with
// a private one on either side is not taken back (it says so). Spec: docs/design/editions.md §9.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class EditionSwitch
{
    /** The tables holding a post's rows, in the order they are written (pages first, for the keys). */
    private const POST_TABLES = ['pages', 'versions', 'page_meta', 'deleted_pages', 'schedules', 'review_requests'];
    /** How each finds a page's rows. */
    private const POST_KEY = ['pages' => 'id', 'versions' => 'page', 'page_meta' => 'id', 'deleted_pages' => 'id', 'schedules' => 'page', 'review_requests' => 'page'];
    /** The names Api gives the files it keeps in media/. */
    private const MEDIA_NAME = '/^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/D';
    /** A path the operator names to copy into the past edition's folder. */
    private const COPY_PATH = '#^[A-Za-z0-9_][A-Za-z0-9._-]*(?:/[A-Za-z0-9_][A-Za-z0-9._-]*)*$#D';
    /** The files and folders of the root not WGE's that the look lists (rootOther), at most. */
    public const ROOT_OTHER_MAX = 200;
    /** Where a step may be made to fail (WGE_TEST_SWITCH_FAIL), for the tests only. */
    public const STEPS = ['posts', 'archive', 'root', 'live', 'preview', 'ledger'];

    public function __construct(
        private readonly Editions $editions,
        /**
         * Opens an edition as its row says (its state and place): the Api over it, its backups, its
         * database and the folder it is written to; a string says why it cannot be opened.
         *
         * @var \Closure(array): (array{api: Api, backups: Backups, db: PDO, siteDir: string}|string)
         */
        private readonly \Closure $open,
        /** WGE_SITE_DIR: the site's root, where the live edition is written */
        private readonly string $siteDir,
        /** For the tests only: the step at which the switch or its undo throws (WGE_TEST_SWITCH_FAIL) */
        private readonly ?string $failAt = null,
        /** The pages put at the root for those moved (editions.md §9.2); null puts none */
        private readonly ?MovedPages $moved = null,
        /** The pages put at the root while the live edition is private (editions.md §5.2) */
        private readonly ?StoppedPages $stopped = null,
    ) {
    }

    // ------------------------------------------------------------ the look first

    /**
     * What a switch to $id would do, changing nothing (editions.md §9): 200 with the report
     * ("ready" when it can be done as asked), 404 for an edition that is not there.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function preview(string $id, mixed $input): array
    {
        [$status, $plan] = $this->plan($id, $input);
        return [$status, $plan['report']];
    }

    /**
     * The switch (editions.md §9): 200 when done, 409 when it is not ready (with the report) or
     * another switch runs, 404 for an edition that is not there, 500 when it failed (the files were
     * put back and the ledger left as it was; the backups are named).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function run(string $id, mixed $input): array
    {
        $lock = $this->editions->lock();
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => 'ほかの入れ替えが動いています']];
        }
        try {
            [$status, $plan] = $this->plan($id, $input);
            if ($status !== 200) {
                return [$status, $plan['report']];
            }
            if (!$plan['report']['ready']) {
                return [409, ['ok' => false, 'reason' => 'not-ready'] + $plan['report']];
            }
            return $this->switchNow($plan);
        } finally {
            $this->editions->unlock($lock);
        }
    }

    /**
     * @return array{0: int, 1: array{report: array<string, mixed>}&array<string, mixed>}
     */
    private function plan(string $id, mixed $input): array
    {
        $fail = static fn (int $status, string $reason, string $message = ''): array => [$status, ['report' => ['ok' => false, 'ready' => false, 'reason' => $reason] + ($message === '' ? [] : ['message' => $message])]];
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return $fail(400, 'bad-request');
        }
        $to = $this->editions->find($id);
        $from = $this->editions->live();
        if ($to === null || $from === null) {
            return $fail(404, 'edition-unknown');
        }
        $problems = [];
        if ($to['state'] !== 'preparing') {
            $problems[] = ['reason' => 'not-preparing', 'message' => '入れ替えられるのは準備中のエディションだけです'];
        }
        $archive = $input['archivePath'] ?? null;
        $archiveOk = Editions::validArchivePath($archive);
        if (!$archiveOk) {
            $problems[] = ['reason' => 'archive-path', 'message' => '今のサイトを残すフォルダ（archivePath）は、英小文字・数字・ハイフンの名前 1 つか 2 つです（例: 2026）。media・blog・_wge は使えません'];
        }
        $lists = [];
        foreach (['copy', 'retire', 'keepPosts', 'dropPosts'] as $key) {
            $value = $input[$key] ?? [];
            if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn (mixed $v): bool => !is_string($v)) !== []) {
                return $fail(400, 'bad-request', $key . ' は文字列の並びです');
            }
            $lists[$key] = array_values(array_unique($value));
        }
        // The pages put where pages leave the root (§9.2): on unless asked not to.
        $stubs = $input['stubs'] ?? true;
        if (!is_bool($stubs)) {
            return $fail(400, 'bad-request', 'stubs は真偽です');
        }

        $a = ($this->open)($from);
        $b = ($this->open)($to);
        if (is_string($a) || is_string($b)) {
            $problems[] = ['reason' => 'edition-unserved', 'message' => is_string($a) ? 'edition ' . $from['id'] . ': ' . $a : 'edition ' . $to['id'] . ': ' . $b];
            return [200, ['report' => ['ok' => true, 'ready' => false, 'from' => $from['id'], 'to' => $to['id'], 'problems' => $problems]]];
        }
        if (!$a['api']->isSite() || !$b['api']->isSite()) {
            $problems[] = ['reason' => 'not-a-site', 'message' => '入れ替えられるのは、ページのサイト（サイトの名前があるもの）どうしだけです'];
        }
        $aLedger = $this->ledger($a['db']);
        $bLedger = $this->ledger($b['db']);
        $firsts = $this->editions->archiveFirsts();

        // The past edition's folder: free in the site, and not where the new live one writes.
        if ($archiveOk) {
            $first = explode('/', $archive)[0];
            if (in_array($first, $firsts, true)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $first . '/ はほかの過去のエディションの場所です'];
            } elseif (!$this->linkFree($archive)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $archive . '/ の道の途中にリンクがあります（サイトの外に書くことになるため）'];
            } elseif ($this->blocked($archive)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $archive . '/ はサイトの中にもうあります（空でないフォルダかファイル）'];
            }
            foreach (array_keys($bLedger) as $path) {
                if (explode('/', $path)[0] === $first) {
                    $problems[] = ['reason' => 'path-reserved', 'path' => $path, 'message' => '新しく公開するページの場所が、今のサイトを残すフォルダと重なります'];
                }
            }
        }
        // What is taken off the root with the live one (retire): as copy, else nothing is looked at further.
        $retire = [];
        foreach ($lists['retire'] as $path) {
            $path = trim($path, '/');
            $why = $this->copyProblem($path, $aLedger, $firsts);
            if ($why !== null) {
                return [422, ['report' => ['ok' => false, 'ready' => false, 'reason' => 'retire-path', 'path' => $path, 'message' => $why]]];
            }
            $retire[] = $path;
        }
        $retire = self::outermost($retire);
        // The new live one's files at the root: free, or the live one's own (taken away first), or
        // what is retired (taken off first too).
        // A private live one's files are in its data: the root's files at its paths are counted too.
        $aAtRoot = !Editions::isPrivate($from);
        foreach (array_keys($bLedger) as $path) {
            if (($aAtRoot && isset($aLedger[$path])) || self::under($path, $retire)) {
                continue;
            }
            if (in_array(explode('/', $path)[0], $firsts, true)) {
                $problems[] = ['reason' => 'path-reserved', 'path' => $path, 'message' => '新しく公開するページの場所が、過去のエディションのフォルダと重なります'];
            } elseif ($this->occupied($path)) {
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'サイトの根に、WGE が書いていないファイルがあります'];
            }
        }

        // What the past edition's pages point to outside what it wrote, and what to copy there.
        $outside = $this->outside($aLedger, $this->editions->siteUrlOf($from), array_merge(['blog'], $firsts), $a['siteDir']);
        $copy = [];
        foreach ($lists['copy'] as $path) {
            $path = trim($path, '/');
            $why = $this->copyProblem($path, $aLedger, $firsts);
            if ($why !== null) {
                $problems[] = ['reason' => 'copy-path', 'path' => $path, 'message' => $why];
            } else {
                $copy[] = $path;
            }
        }

        // The blog's posts: the live one's go with the live site; the prepared one's are chosen one by one.
        $aPosts = $a['api']->postIds();
        $bPosts = $b['api']->postIds();
        if ($aPosts !== [] && !$b['api']->hasSiteBlog()) {
            $problems[] = ['reason' => 'blog-needed', 'message' => '今のサイトのブログの記事を移す先にブログがありません（site.json の blogTitle）'];
        }
        $bDeleted = $this->deletedIds($b['db']);
        $keep = $lists['keepPosts'];
        $drop = $lists['dropPosts'];
        foreach (array_merge($keep, $drop) as $post) {
            if (!in_array($post, $bPosts, true)) {
                $problems[] = ['reason' => 'post-unknown', 'id' => $post, 'message' => '準備中のエディションにその記事はありません'];
            }
        }
        foreach (array_intersect($keep, $drop) as $post) {
            $problems[] = ['reason' => 'post-decision', 'id' => $post, 'message' => '残すと消すの両方に挙がっています'];
        }
        $undecided = [];
        foreach ($bPosts as $post) {
            if (!in_array($post, $bDeleted, true) && !in_array($post, $keep, true) && !in_array($post, $drop, true)) {
                $undecided[] = $post;
            }
        }
        if ($undecided !== []) {
            $problems[] = ['reason' => 'post-decision', 'ids' => $undecided, 'message' => '準備中のエディションの記事を、1 件ずつ残す（keepPosts）か消す（dropPosts）か選んでください'];
        }
        // Deleted posts of the prepared one go too: never put back on the live site by a switch.
        $dropped = array_values(array_unique(array_merge(array_intersect($drop, $bPosts), array_values(array_diff(array_intersect($bDeleted, $bPosts), $keep)))));
        $remaining = array_diff($this->pageIds($b['db']), $dropped);
        foreach (array_intersect($aPosts, $remaining) as $post) {
            $problems[] = ['reason' => 'post-conflict', 'id' => $post, 'message' => '移す記事と同じ id のページが新しく公開するエディションにあります'];
        }

        // Where a page leaves the root and the new live one writes nothing (§9.2).
        $retired = [];
        foreach ($retire as $item) {
            array_push($retired, ...$this->filesUnder($item));
        }
        $stubPaths = $stubs && $this->moved !== null ? self::stubPaths(array_keys($aLedger), $retired, $bLedger) : [];

        $report = [
            'ok' => true,
            'ready' => $problems === [],
            'from' => Editions::said($from),
            'to' => Editions::said($to),
            'archive' => $archiveOk ? ['path' => $archive, 'url' => $this->editions->siteUrlOf(Editions::placed($from, 'past', $archive))] : null,
            'problems' => $problems,
            'outside' => $outside,
            'copy' => $copy,
            'retire' => $retire,
            'stubs' => ['count' => count($stubPaths), 'sample' => array_slice($stubPaths, 0, 20)],
            'posts' => [
                'move' => $this->postRows($a['db'], $aPosts),
                'prepared' => $this->postRows($b['db'], $bPosts, $keep, $dropped),
            ],
            'pending' => ['from' => $this->pending($a['db']), 'to' => $this->pending($b['db'])],
            'files' => ['live' => count($aLedger), 'prepared' => count($bLedger)],
        ];
        // How each is shown, when either is not as its state's own (§5.1): what the switch makes of it.
        $seen = $this->visibilityReport($from, $to, $archiveOk ? $archive : null);
        if ($seen !== null) {
            $report['visibility'] = $seen;
        }
        // Everything at the root that may be named to copy or retire, pointed to or not (§9).
        [$report['rootOther'], $report['rootOtherTruncated']] = $this->rootOther($aLedger, array_merge(Editions::ARCHIVE_RESERVED, $firsts, $archiveOk ? [explode('/', $archive)[0]] : []), array_column($outside, 'path'));
        return [200, ['report' => $report, 'from' => $from, 'to' => $to, 'archive' => $archive, 'a' => $a, 'b' => $b, 'copy' => $copy, 'retire' => $retire, 'retired' => $retired, 'stubPaths' => $stubPaths, 'moved' => $aPosts, 'kept' => array_values(array_intersect($keep, $bPosts)), 'dropped' => $dropped]];
    }

    /**
     * What the switch makes of how the two are shown (editions.md §5.1), when either is not shown as
     * its state's own: the live one keeps its way as a past one (a private one stays private: written
     * in its data, not in the past folder); the one being prepared is made public. Null otherwise.
     *
     * @return array{from: array{now: string, after: string}, to: array{now: string, after: string}, notes: list<string>}|null
     */
    private function visibilityReport(array $from, array $to, ?string $archive): ?array
    {
        $fromNow = Editions::visibilityOf($from);
        $toNow = Editions::visibilityOf($to);
        if ($fromNow === Editions::DEFAULT_VISIBILITY['live'] && $toNow === Editions::DEFAULT_VISIBILITY['preparing']) {
            return null;
        }
        $fromAfter = Editions::visibilityOf(Editions::placed($from, 'past', $archive));
        $notes = [];
        if ($fromAfter === 'private') {
            $notes[] = '今のサイト「' . $from['label'] . '」は非公開（公開の停止）のまま過去になります。過去のフォルダ（' . ($archive ?? '…') . '/）には書かず、見せる道でだけ見られます。根の「公開を停止しています」のページは、新しく公開するサイトに置き換わります。過去のフォルダで見せるには、入れ替えのあとで見せ方を変えてください';
        } elseif ($fromAfter === 'noindex') {
            $notes[] = '今のサイト「' . $from['label'] . '」は検索避けのまま過去になります（過去のフォルダのページに noindex）';
        }
        if ($toNow !== 'public') {
            $notes[] = '「' . $to['label'] . '」は入れ替えで公開になります（準備中のときの見せ方「' . $toNow . '」は外れます。取り消すと戻ります）';
        }
        if ($fromAfter === 'private' || $toNow === 'private') {
            $notes[] = '非公開のエディションがかかわる入れ替えは、取り消せません（取り消す前に、見せ方を公開か検索避けに戻すことになります）';
        }
        return ['from' => ['now' => $fromNow, 'after' => $fromAfter], 'to' => ['now' => $toNow, 'after' => 'public'], 'notes' => $notes];
    }

    // ------------------------------------------------------------ the switch

    /** @return array{0: int, 1: array<string, mixed>} */
    private function switchNow(array $plan): array
    {
        $from = $plan['from'];
        $to = $plan['to'];
        $archive = $plan['archive'];
        $a = $plan['a'];
        $b = $plan['b'];
        $root = $this->siteDir;
        $archiveDir = $root . '/' . $archive;
        $previewDir = $b['siteDir'];
        // A private (stopped) live one stays private as a past one, in its data (§5.1); the root has
        // the pages that say it is stopped. One being prepared is made public, wherever it was.
        $aPrivate = Editions::isPrivate($from);
        $involved = $aPrivate || Editions::isPrivate($to);
        $plan['aPrivate'] = $aPrivate;
        $plan['involved'] = $involved;
        $plan['stoppedBefore'] = $aPrivate ? $this->stopped?->snapshot($root) : null;
        // The ledgers as they are: writing an edition in another place changes the rows of the files
        // it shares (a prepared one has no sitemap), so what was where is taken from these.
        $plan['ledgers'] = [$this->ledger($a['db']), $this->ledger($b['db'])];
        // Its number, known before it is recorded (under the lock): what is retired is kept under it.
        $n = $this->editions->nextSwitch();
        $plan['store'] = $this->editions->dataDir() . '/switch-retired/' . $n;

        // 1. A backup of both, before anything changes (as an admin's, kept with theirs).
        $backups = $this->backupBoth([$from['id'] => $a['backups'], $to['id'] => $b['backups']]);
        if (is_array($backups) && isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        // The pages put at the root before, as they are: a failure puts them back (§9.2).
        $plan['movedBefore'] = $this->moved?->snapshot($root);
        $record = ['moved' => $plan['moved'], 'kept' => $plan['kept'], 'dropped' => $plan['dropped'], 'copied' => [], 'retired' => [], 'stubs' => [], 'stubsReplaced' => [], 'backups' => $backups];
        // The ways the two were shown before (§5.1), for its undo: the one made live was made public.
        if ($to['visibility_set'] !== null) {
            $record['visibilityTo'] = $to['visibility_set'];
        }
        if ($from['visibility_set'] !== null) {
            $record['visibilityFrom'] = $from['visibility_set'];
        }
        $hidden = [];
        $done = ['rootMedia' => []];
        try {
            // 2. The posts into the edition made live; the prepared ones not kept are deleted there (as
            // "削除" does: listed as deleted, never published). The live one keeps its own until the
            // end, so a failure before leaves it whole.
            $done['dropped'] = $this->dropPosts($b['db'], $plan['dropped'], $plan['moved']);
            $record['removed'] = $done['dropped']['removed'];
            $this->copyPosts($a['db'], $b['db'], $plan['moved']);
            $done['posts'] = true;
            $this->failAt('posts');

            // 3. The live one written again in its folder, as a past one: its pictures and the files
            // its pages point to that the operator named (to copy, or to take off the root) go with it.
            $done['archive'] = true;
            // A private one's pictures are in its data already, where it stays.
            if (!$aPrivate) {
                $this->copyMedia($root, $archiveDir);
            }
            foreach (self::outermost(array_merge($plan['copy'], $plan['retire'])) as $path) {
                $record['copied'] += $this->copyTree($root . '/' . $path, $archiveDir . '/' . $path, $path);
            }
            $past = ($this->open)(Editions::placed($from, 'past', $archive));
            if (is_string($past)) {
                throw new \RuntimeException('cannot open ' . $from['id'] . ' as a past edition: ' . $past);
            }
            $past['api']->rebuildSite();
            if ($aPrivate) {
                // Written where it was (its data), as a past one: without its blog, which goes with the live site.
                self::removeTree($past['siteDir'] . '/blog');
            }
            $this->failAt('archive');

            // 4. Its files taken off the root (only those its ledger lists), and the files retired:
            // their bytes kept first, so taking the switch back puts them back.
            $done['root'] = true;
            if ($aPrivate) {
                // Its files are not at the root: the pages that said it was stopped are, and go.
                $this->stopped?->takeAway($root);
            } else {
                $this->removeFiles($root, array_keys($plan['ledgers'][0]));
            }
            if ($plan['retired'] !== []) {
                $this->setAside($plan['store']);
                foreach ($plan['retired'] as $path) {
                    $sha = $this->keep($root . '/' . $path, $plan['store'] . '/' . $path, $path);
                    $this->removeFile($root, $path);
                    $done['retired'][$path] = $sha;
                    $record['retired'][$path] = $sha;
                }
            }
            $this->failAt('root');

            // 5. The new live one at the root: its pictures, its pages, the blog with every post. The
            // pages put before where it writes are written over (kept in the record, for its undo).
            $done['rootMedia'] = $this->copyMedia($previewDir, $root);
            foreach ($plan['movedBefore']['rows'] ?? [] as $path => $row) {
                if (isset($plan['ledgers'][1][$path]) && isset($plan['movedBefore']['bytes'][$path])) {
                    $record['stubsReplaced'][] = $row + ['html' => $plan['movedBefore']['bytes'][$path]];
                }
            }
            // Made live, it is public (how it was shown while prepared goes, §5.1).
            $live = ($this->open)(['visibility_set' => null] + Editions::placed($to, 'live'));
            if (is_string($live)) {
                throw new \RuntimeException('cannot open ' . $to['id'] . ' as the live edition: ' . $live);
            }
            $live['api']->rebuildSite();
            $this->pruneBlog($root, $live['api'], $live['db']);
            if ($aPrivate) {
                // The posts' pictures go with them, from a private live one's data: only those the
                // posts moved (any version) and the pages now at the root use; the others stay private.
                $used = $this->mediaUsed($root, array_keys($this->ledger($live['db'])), $live['db'], $plan['moved']);
                array_push($done['rootMedia'], ...$this->copyMedia($a['siteDir'], $root, $used));
            }
            // Where a page left the root and none is written now: a page that sends on to the past folder.
            $siteUrl = $this->editions->siteUrlOf(['visibility_set' => null] + Editions::placed($from, 'live'));
            foreach ($plan['stubPaths'] as $path) {
                if (file_exists($root . '/' . $path) || is_link($root . '/' . $path) || !$this->linkFree($path)) {
                    continue;
                }
                $html = MovedPages::page($path, $archive, $from['label'], $siteUrl);
                if ($aPrivate) {
                    // It leads to a private past edition: kept apart, put when it is shown (§5.1).
                    $hidden[] = ['path' => (string) $path, 'archive_path' => $archive, 'switch_n' => $n, 'sha256' => hash('sha256', $html), 'html' => $html];
                    continue;
                }
                MovedPages::write($root . '/' . $path, $html);
                $done['stubs'][$path] = hash('sha256', $html);
                $record['stubs'][$path] = $done['stubs'][$path];
            }
            $this->failAt('live');

            // 6. Its files taken off the place it was prepared in (its pictures stay: copies, never moved).
            $done['preview'] = true;
            $this->removeFiles($previewDir, array_keys($plan['ledgers'][1]));
            self::removeTree($previewDir . '/blog');
            $this->failAt('preview');

            // 7. The posts out of the past one, then the ledger and the pages put, in one transaction.
            $this->deletePosts($a['db'], $plan['moved']);
            $done['postsOut'] = true;
            $this->failAt('ledger');
            $rows = [];
            foreach ($record['stubs'] as $path => $sha) {
                $rows[] = ['path' => (string) $path, 'archive_path' => $archive, 'switch_n' => $n, 'sha256' => $sha];
            }
            $also = [];
            if ($rows !== []) {
                $also[] = fn () => $this->moved?->record($rows);
            }
            if ($hidden !== []) {
                $record['stubsHidden'] = array_column($hidden, 'sha256', 'path');
                $also[] = fn () => $this->moved?->recordHidden($hidden);
            }
            if ($to['visibility_set'] !== null) {
                $also[] = fn () => $this->editions->setVisibility($to['id'], null);
            }
            $this->editions->recordSwitch($from['id'], $to['id'], $archive, $record, $n, $also === [] ? null : static function () use ($also): void {
                foreach ($also as $do) {
                    $do();
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: the switch to ' . $to['id'] . ' failed: ' . $e->getMessage());
            $errors = $this->putBack($done, $plan);
            return [500, [
                'ok' => false,
                'reason' => 'switch-failed',
                'message' => $e->getMessage(),
                'recovered' => $errors === [],
                'errors' => $errors,
                'backups' => $backups,
            ]];
        }
        $left = $this->leftIn($previewDir);
        $stubPaths = array_keys($record['stubs']);
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'n' => $n,
            'from' => $from['id'],
            'to' => $to['id'],
            'archive' => ['path' => $archive, 'url' => $this->editions->siteUrlOf(Editions::placed($from, 'past', $archive))],
            'moved' => $plan['moved'],
            'kept' => $plan['kept'],
            'dropped' => $plan['dropped'],
            'removed' => $record['removed'],
            'copied' => array_keys($record['copied']),
            'retired' => array_keys($record['retired']),
            'stubs' => ['count' => count($stubPaths), 'sample' => array_slice($stubPaths, 0, 20)],
            'backups' => $backups,
        ] + ($left === [] ? [] : ['leftInPreview' => $left]) + ($hidden === [] ? [] : ['stubsHidden' => count($hidden)])];
    }

    /**
     * After a failed switch: the posts back, the past one's folder taken away, the pages put taken
     * off, the live one written again at the root, the pages put before and the files retired back,
     * and the prepared one where it was. Returns what could not be put back.
     *
     * @return list<string>
     */
    private function putBack(array $done, array $plan): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): void {
            try {
                $do();
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
            }
        };
        ['from' => $from, 'to' => $to, 'a' => $a, 'b' => $b] = $plan;
        if ($done['postsOut'] ?? false) {
            $try('the posts back into ' . $from['id'], fn () => $this->copyPosts($b['db'], $a['db'], $plan['moved']));
        }
        if ($done['posts'] ?? false) {
            $try('the posts out of ' . $to['id'], fn () => $this->deletePosts($b['db'], $plan['moved']));
        }
        if (isset($done['dropped']) && $done['dropped']['rows'] !== []) {
            $try('the prepared posts removed', fn () => $this->putRows($b['db'], $done['dropped']['rows']));
        }
        if (isset($done['dropped']) && $done['dropped']['marked'] !== []) {
            $try('the prepared posts deleted', function () use ($b, $done): void {
                $q = $b['db']->prepare('DELETE FROM deleted_pages WHERE id = ?');
                foreach ($done['dropped']['marked'] as $id) {
                    $q->execute([$id]);
                }
            });
        }
        [$aLedger, $bLedger] = $plan['ledgers'];
        if ($done['archive'] ?? false) {
            $try('the past folder', fn () => self::removeTree($this->siteDir . '/' . $plan['archive']));
        }
        if (($done['stubs'] ?? []) !== []) {
            $try('the pages put', function () use ($done): void {
                foreach ($done['stubs'] as $path => $sha) {
                    if (is_file($this->siteDir . '/' . $path) && hash_file('sha256', $this->siteDir . '/' . $path) === $sha) {
                        $this->removeFile($this->siteDir, (string) $path);
                    }
                }
            });
        }
        if ($done['root'] ?? false) {
            $try('the live site', function () use ($from, $a, $b, $aLedger, $plan): void {
                // What the new one wrote at the root, then the live one written again as it was.
                $this->removeFiles($this->siteDir, array_keys($this->ledger($b['db'])));
                if ($plan['aPrivate'] ?? false) {
                    // A private one's blog was not at the root: the new one's goes.
                    self::removeTree($this->siteDir . '/blog');
                }
                $this->setLedger($a['db'], $aLedger);
                $live = ($this->open)($from);
                if (is_string($live)) {
                    throw new \RuntimeException($live);
                }
                $live['api']->rebuildSite();
                $this->pruneBlog($live['siteDir'], $live['api'], $live['db']);
            });
            if ($plan['movedBefore'] !== null) {
                $try('the pages put before', fn () => $this->moved->restore($plan['movedBefore'], $this->siteDir));
            }
            if (($plan['aPrivate'] ?? false) && $plan['stoppedBefore'] !== null) {
                $try('the pages that said it was stopped', fn () => $this->stopped->restore($plan['stoppedBefore'], $this->siteDir));
            }
        } elseif ($done['archive'] ?? false) {
            $try("the live one's ledger", fn () => $this->setLedger($a['db'], $aLedger));
            if ($plan['aPrivate'] ?? false) {
                // Written as a past one where it is (its data): written again as the live one it is.
                $try('the live one where it is', function () use ($from): void {
                    $live = ($this->open)($from);
                    if (is_string($live)) {
                        throw new \RuntimeException($live);
                    }
                    $live['api']->rebuildSite();
                });
            }
        }
        if (($plan['involved'] ?? false) && ($done['rootMedia'] ?? []) !== []) {
            // A private one's pictures copied to the root go again (they were not served there).
            $try('the pictures copied to the root', function () use ($done): void {
                foreach ($done['rootMedia'] as $name) {
                    $this->removeFile($this->siteDir, 'media/' . $name);
                }
            });
        }
        if (($done['retired'] ?? []) !== []) {
            $try('the files retired', function () use ($done, $plan): void {
                foreach ($done['retired'] as $path => $sha) {
                    $file = $this->siteDir . '/' . $path;
                    if (!file_exists($file) && !is_link($file)) {
                        $this->keep($plan['store'] . '/' . $path, $file, (string) $path);
                    }
                    if (!is_file($file) || hash_file('sha256', $file) !== $sha) {
                        throw new \RuntimeException($path . ' is not back at the root; its bytes are kept in switch-retired/');
                    }
                }
                // All back where they were: the copies are not needed.
                self::removeTree($plan['store']);
            });
        }
        if ($done['root'] ?? false) {
            $try('the prepared one', function () use ($to, $b, $bLedger, $done): void {
                $this->setLedger($b['db'], $bLedger);
                if ($done['preview'] ?? false) {
                    $prepared = ($this->open)($to);
                    if (is_string($prepared)) {
                        throw new \RuntimeException($prepared);
                    }
                    $prepared['api']->rebuildSite();
                    $this->pruneBlog($prepared['siteDir'], $prepared['api'], $prepared['db']);
                }
            });
        }
        return $errors;
    }

    // ------------------------------------------------------------ taking the last switch back

    /**
     * Takes the last switch back (editions.md §9): the past one live again at the root, the one
     * made live prepared again, the posts back (those that came from the prepared one stay there),
     * the past one's folder taken away (only what the switch wrote and copied). $dryRun only says
     * what it would do.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function undo(bool $dryRun): array
    {
        $lock = $dryRun ? null : $this->editions->lock();
        if (!$dryRun && $lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => 'ほかの入れ替えが動いています']];
        }
        try {
            $last = $this->editions->lastSwitch();
            if ($last === null || $last['undone_at'] !== null) {
                return [409, ['ok' => false, 'reason' => 'nothing-to-undo', 'message' => '取り消せる入れ替えがありません']];
            }
            $from = $this->editions->find($last['from']);
            $to = $this->editions->find($last['to']);
            if ($from === null || $to === null || $from['state'] !== 'past' || $from['archive_path'] !== $last['archive_path'] || $to['state'] !== 'live') {
                return [409, ['ok' => false, 'reason' => 'switch-changed', 'message' => 'エディションの状態が入れ替えのときと違います']];
            }
            $b = ($this->open)($to);
            $a = ($this->open)($from);
            if (is_string($a) || is_string($b)) {
                return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => is_string($a) ? $a : $b]];
            }
            $record = $last['record'];
            $problems = [];
            // A private one on either side is not taken back (§5.1): its files are in its data. Nor a
            // switch from a stopped live one: taking it back would make it live, not stopped (§9.3).
            foreach ([$from, $to] as $row) {
                if (Editions::isPrivate($row)) {
                    $problems[] = ['reason' => 'edition-private', 'id' => $row['id'], 'message' => '「' . $row['label'] . '」は非公開です。取り消す前に、見せ方を公開か検索避けに戻してください'];
                }
            }
            if (($record['visibilityFrom'] ?? null) === 'private' && !Editions::isPrivate($from)) {
                $problems[] = ['reason' => 'edition-private', 'id' => $from['id'], 'message' => '「' . $from['label'] . '」はこの入れ替えの前、公開を停止していました（非公開）。取り消すと停止中でなく公開中に戻るため、取り消しません'];
            }
            // Back: the posts that came from the past one, and those written after the switch; those
            // that came from the prepared one (kept) and those deleted at the switch stay.
            $kept = array_values(array_filter($record['kept'] ?? [], 'is_string'));
            // Those removed for a moved post's id are gone: the post with that id now is the moved one.
            $dropped = array_values(array_diff(array_filter($record['dropped'] ?? [], 'is_string'), $record['removed'] ?? []));
            $back = array_values(array_diff($b['api']->postIds(), $kept, $dropped));
            foreach (array_intersect($back, $this->pageIds($a['db'])) as $post) {
                $problems[] = ['reason' => 'post-conflict', 'id' => $post, 'message' => '戻す記事と同じ id のページが過去のエディションにあります'];
            }
            $aLedger = $this->ledger($a['db']);
            $bLedger = $this->ledger($b['db']);
            foreach (array_keys($aLedger) as $path) {
                if (!isset($bLedger[$path]) && $this->occupied($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'サイトの根に、WGE が書いていないファイルがあります'];
                }
            }
            // The files retired go back to the root (§9): kept, and where nothing else is.
            $store = $this->editions->dataDir() . '/switch-retired/' . $last['n'];
            $retired = array_filter($record['retired'] ?? [], 'is_string');
            foreach (array_keys($retired) as $path) {
                $path = (string) $path;
                if (!is_file($store . '/' . $path)) {
                    $problems[] = ['reason' => 'retired-missing', 'path' => $path, 'message' => '根から外したファイルの控え（switch-retired/' . $last['n'] . '/）がありません'];
                } elseif (!$this->linkFree($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => '根から外したファイルを戻す道の途中にリンクがあります'];
                } elseif (!isset($bLedger[$path]) && !isset($aLedger[$path]) && $this->occupied($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => '根から外したファイルを戻す場所に、ほかのファイルがあります'];
                }
            }
            $stubs = $this->stubsOf($last);
            $report = [
                'ok' => true,
                'ready' => $problems === [],
                'switch' => ['n' => $last['n'], 'at' => $last['at'], 'from' => $last['from'], 'to' => $last['to'], 'archivePath' => $last['archive_path']],
                'problems' => $problems,
                'postsBack' => $back,
                'postsStay' => array_values(array_intersect($kept, $b['api']->postIds())),
                'stubs' => ['count' => count($stubs), 'sample' => array_slice($stubs, 0, 20)],
                'retired' => array_map('strval', array_keys($retired)),
            ];
            if ($dryRun) {
                return [200, $report];
            }
            if ($problems !== []) {
                return [409, ['ok' => false, 'reason' => 'not-ready'] + $report];
            }
            return $this->undoNow($last, $from, $to, $a, $b, $back);
        } finally {
            if ($lock !== null) {
                $this->editions->unlock($lock);
            }
        }
    }

    /** The pages switch $last put that are still as they were put (its rows, its files). @return list<string> */
    private function stubsOf(array $last): array
    {
        if ($this->moved === null) {
            return [];
        }
        $out = [];
        foreach ($this->moved->all() as $path => $row) {
            if ($row['switch_n'] === $last['n'] && $this->isStubAt($path)) {
                $out[] = $path;
            }
        }
        return $out;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function undoNow(array $last, array $from, array $to, array $a, array $b, array $back): array
    {
        $root = $this->siteDir;
        $archiveDir = $root . '/' . $last['archive_path'];
        $backups = $this->backupBoth([$to['id'] => $b['backups'], $from['id'] => $a['backups']]);
        if (is_array($backups) && isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        // Prepared again as it was shown before the switch (§5.1).
        $prepared = ['visibility_set' => is_string($last['record']['visibilityTo'] ?? null) ? $last['record']['visibilityTo'] : null] + Editions::placed($to, 'preparing');
        $fromWay = is_string($last['record']['visibilityFrom'] ?? null) ? $last['record']['visibilityFrom'] : null;
        $previewDir = $this->editions->siteDirOf($prepared);
        // The ledgers as they are (see switchNow): the past one's in its folder, the live one's at the root.
        $ledgers = [$this->ledger($a['db']), $this->ledger($b['db'])];
        // The pages put at the root, as they are now: a failure puts them back (§9.2).
        $movedBefore = $this->moved?->snapshot($root);
        $record = $last['record'];
        $store = $this->editions->dataDir() . '/switch-retired/' . $last['n'];
        $done = [];
        $left = [];
        $stubsRemoved = 0;
        try {
            // The posts back first (out of the one made live too), so neither is written with the other's.
            $this->copyPosts($b['db'], $a['db'], $back);
            $done['posts'] = true;
            $this->deletePosts($b['db'], $back);
            $done['postsOut'] = true;
            $this->failAt('posts');

            // The one made live, written again where it was prepared.
            $done['preview'] = true;
            $this->copyMedia($root, $previewDir);
            $p = ($this->open)($prepared);
            if (is_string($p)) {
                throw new \RuntimeException('cannot open ' . $to['id'] . ' as prepared: ' . $p);
            }
            $p['api']->rebuildSite();
            $this->pruneBlog($previewDir, $p['api'], $p['db']);
            $this->failAt('preview');

            // The pages the switch put taken off (those changed by hand are left, no longer kept), its
            // files off the root; the pages put before that it wrote over back where nothing is; the
            // past one at the root again, with the posts; the files retired back.
            $done['root'] = true;
            if ($this->moved !== null) {
                $mine = [];
                foreach ($this->moved->all() as $path => $row) {
                    if ($row['switch_n'] === $last['n']) {
                        $mine[] = (string) $path;
                        if ($this->isStubAt($path)) {
                            $this->removeFile($root, (string) $path);
                            $stubsRemoved++;
                        }
                    }
                }
                $this->moved->forget($mine);
            }
            $this->removeFiles($root, array_keys($ledgers[1]));
            foreach ($record['stubsReplaced'] ?? [] as $row) {
                if (!is_array($row) || !is_string($row['path'] ?? null) || !is_string($row['html'] ?? null) || $this->moved === null) {
                    continue;
                }
                $file = $root . '/' . $row['path'];
                if (!file_exists($file) && !is_link($file)) {
                    MovedPages::write($file, $row['html']);
                    $this->moved->record([['path' => $row['path'], 'archive_path' => (string) $row['archive_path'], 'switch_n' => (int) $row['switch_n'], 'sha256' => hash('sha256', $row['html'])]]);
                }
            }
            $this->copyMedia($archiveDir, $root);
            // Live again as it was shown before the switch (§5.1): what was chosen for it as a past one goes.
            $live = ($this->open)(['visibility_set' => $fromWay] + Editions::placed($from, 'live'));
            if (is_string($live)) {
                throw new \RuntimeException('cannot open ' . $from['id'] . ' as live: ' . $live);
            }
            $live['api']->rebuildSite();
            $this->pruneBlog($root, $live['api'], $live['db']);
            foreach (array_filter($record['retired'] ?? [], 'is_string') as $path => $sha) {
                $this->keep($store . '/' . $path, $root . '/' . $path, (string) $path);
                $done['retiredBack'][(string) $path] = $sha;
            }
            $this->failAt('live');

            // The past folder: what the switch wrote and copied there, nothing else.
            $done['archive'] = true;
            $this->removeFiles($archiveDir, array_keys($ledgers[0]));
            foreach ($record['copied'] ?? [] as $path => $sha) {
                if (is_string($path) && is_file($archiveDir . '/' . $path) && hash_file('sha256', $archiveDir . '/' . $path) === $sha) {
                    $this->removeFile($archiveDir, $path);
                }
            }
            foreach (is_dir($archiveDir . '/media') ? (scandir($archiveDir . '/media') ?: []) : [] as $name) {
                if (preg_match(self::MEDIA_NAME, $name) === 1 && is_file($root . '/media/' . $name)) {
                    $this->removeFile($archiveDir, 'media/' . $name);
                }
            }
            self::removeEmpty($archiveDir);
            $left = $this->leftIn($archiveDir);
            $this->failAt('archive');
            $this->failAt('ledger');
            $this->editions->recordUndo($last['n'], $from['id'], $to['id'], $prepared['visibility_set'], $fromWay);
        } catch (\Throwable $e) {
            error_log('wge: taking the switch back failed: ' . $e->getMessage());
            $errors = $this->putForward($done, $last, $from, $to, $a, $b, $back, $previewDir, $ledgers, $movedBefore);
            return [500, ['ok' => false, 'reason' => 'undo-failed', 'message' => $e->getMessage(), 'recovered' => $errors === [], 'errors' => $errors, 'backups' => $backups]];
        }
        // Taken back: the pages put before that came back may lead to a past edition made private
        // since; they are kept apart (§5.1). The undo stands whatever this does.
        try {
            foreach ($this->editions->all() as $row) {
                if ($row['state'] === 'past' && Editions::isPrivate($row) && $this->moved !== null) {
                    $this->moved->hide((string) $row['archive_path'], $root);
                }
            }
        } catch (\Throwable $e) {
            error_log('wge: after taking the switch back, the pages leading to a private past edition are at the root: ' . $e->getMessage());
        }
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'live' => $from['id'],
            'prepared' => $to['id'],
            'postsBack' => $back,
            'stubsRemoved' => $stubsRemoved,
            'retiredBack' => array_map('strval', array_keys($done['retiredBack'] ?? [])),
            'backups' => $backups,
        ] + ($left === [] ? [] : ['leftInArchive' => $left])];
    }

    /**
     * After a failed undo: everything as the switch had left it.
     *
     * @return list<string>
     */
    private function putForward(array $done, array $last, array $from, array $to, array $a, array $b, array $back, string $previewDir, array $ledgers, ?array $movedBefore): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): void {
            try {
                $do();
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
            }
        };
        if ($done['postsOut'] ?? false) {
            $try('the posts back into ' . $to['id'], fn () => $this->copyPosts($a['db'], $b['db'], $back));
        }
        if ($done['posts'] ?? false) {
            $try('the posts out of ' . $from['id'], fn () => $this->deletePosts($a['db'], $back));
        }
        [$aLedger, $bLedger] = $ledgers;
        // Where it was prepared: what was written there (as its ledger says now), taken away.
        if ($done['preview'] ?? false) {
            $try('the prepared place', function () use ($b, $previewDir): void {
                $this->removeFiles($previewDir, array_keys($this->ledger($b['db'])));
                self::removeTree($previewDir . '/blog');
            });
        }
        // The files retired, off the root again (their bytes stay kept).
        if (($done['retiredBack'] ?? []) !== []) {
            $try('the files retired', function () use ($done): void {
                foreach ($done['retiredBack'] as $path => $sha) {
                    if (is_file($this->siteDir . '/' . $path) && hash_file('sha256', $this->siteDir . '/' . $path) === $sha) {
                        $this->removeFile($this->siteDir, (string) $path);
                    }
                }
            });
        }
        if ($done['root'] ?? false) {
            $try('the live site', function () use ($to, $a, $b, $bLedger): void {
                // What the past one wrote at the root, then the live one written again as it was.
                $this->removeFiles($this->siteDir, array_keys($this->ledger($a['db'])));
                $this->setLedger($b['db'], $bLedger);
                $live = ($this->open)($to);
                if (is_string($live)) {
                    throw new \RuntimeException($live);
                }
                $live['api']->rebuildSite();
                $this->pruneBlog($this->siteDir, $live['api'], $live['db']);
            });
            if ($movedBefore !== null) {
                $try('the pages put', function () use ($movedBefore): void {
                    // The pages put before it wrote back (they are where the live one writes now) go.
                    foreach ($this->moved->all() as $path => $row) {
                        if (!isset($movedBefore['rows'][$path]) && $this->isStubAt($path)) {
                            $this->removeFile($this->siteDir, (string) $path);
                        }
                    }
                    $this->moved->restore($movedBefore, $this->siteDir);
                });
            }
        } elseif ($done['preview'] ?? false) {
            $try("the live one's ledger", fn () => $this->setLedger($b['db'], $bLedger));
        }
        if (($done['root'] ?? false) || ($done['archive'] ?? false)) {
            $try('the past folder', function () use ($from, $last, $a, $aLedger): void {
                $this->setLedger($a['db'], $aLedger);
                $past = ($this->open)(Editions::placed($from, 'past', $last['archive_path']));
                if (is_string($past)) {
                    throw new \RuntimeException($past);
                }
                $this->copyMedia($this->siteDir, $past['siteDir']);
                // The files the switch copied there, copied again from the root where they are, or
                // from the copies kept of the files retired.
                $store = $this->editions->dataDir() . '/switch-retired/' . $last['n'];
                foreach (array_keys($last['record']['copied'] ?? []) as $path) {
                    if (!is_string($path) || file_exists($past['siteDir'] . '/' . $path)) {
                        continue;
                    }
                    if (is_file($this->siteDir . '/' . $path)) {
                        $this->copyTree($this->siteDir . '/' . $path, $past['siteDir'] . '/' . $path, $path);
                    } elseif (is_file($store . '/' . $path)) {
                        $this->keep($store . '/' . $path, $past['siteDir'] . '/' . $path, $path);
                    }
                }
                $past['api']->rebuildSite();
            });
        }
        return $errors;
    }

    // ------------------------------------------------------------ the posts (editions.md §9.1)

    /**
     * The prepared posts not kept: deleted as "削除" deletes (listed as deleted, restorable, never
     * published), but those whose id a moved post takes, which are removed (they are in the backup;
     * their rows are kept here too, so a failed switch puts them back).
     *
     * @return array{marked: list<string>, removed: list<string>, rows: array<string, array<string, list<array<string, mixed>>>>}
     */
    private function dropPosts(PDO $db, array $drop, array $moved): array
    {
        $out = ['marked' => [], 'removed' => [], 'rows' => []];
        if ($drop === []) {
            return $out;
        }
        $deleted = $this->deletedIds($db);
        $db->beginTransaction();
        try {
            $mark = $db->prepare('INSERT INTO deleted_pages (id, at) VALUES (?, ?)');
            foreach ($drop as $id) {
                $id = (string) $id;
                if (in_array($id, $moved, true)) {
                    $out['rows'][$id] = $this->rowsOf($db, $id);
                    $this->deleteRows($db, $id);
                    $out['removed'][] = $id;
                } elseif (!in_array($id, $deleted, true)) {
                    $mark->execute([$id, (int) floor(microtime(true) * 1000)]);
                    $out['marked'][] = $id;
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $out;
    }

    /** A page's rows, by table (with every column), as they are now. @return array<string, list<array<string, mixed>>> */
    private function rowsOf(PDO $db, string $id): array
    {
        $out = [];
        foreach (self::POST_TABLES as $table) {
            if (self::hasTable($db, $table)) {
                $q = $db->prepare("SELECT * FROM \"{$table}\" WHERE \"" . self::POST_KEY[$table] . '" = ?');
                $q->execute([$id]);
                $out[$table] = $q->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        return $out;
    }

    /** Puts rows rowsOf() kept back, as they were (pages first); one transaction. */
    private function putRows(PDO $db, array $byPage): void
    {
        $db->beginTransaction();
        try {
            foreach ($byPage as $tables) {
                foreach (self::POST_TABLES as $table) {
                    foreach ($tables[$table] ?? [] as $row) {
                        $columns = array_keys($row);
                        $db->prepare("INSERT INTO \"{$table}\" (" . implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $columns)) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                            ->execute(array_values($row));
                    }
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Copies the posts $ids, with their history, from one edition's database to another's; one transaction. */
    private function copyPosts(PDO $from, PDO $to, array $ids): void
    {
        $to->beginTransaction();
        try {
            foreach (self::POST_TABLES as $table) {
                if ($ids === [] || !self::hasTable($from, $table)) {
                    continue;
                }
                self::ensureTable($from, $to, $table);
                $columns = array_values(array_intersect(self::columns($from, $table), self::columns($to, $table)));
                if ($table === 'review_requests') {
                    // Numbered by the database it is in: a new number there.
                    $columns = array_values(array_diff($columns, ['id']));
                }
                $list = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $columns));
                $read = $from->prepare("SELECT {$list} FROM \"{$table}\" WHERE \"" . self::POST_KEY[$table] . '" = ?' . ($table === 'review_requests' ? ' ORDER BY id' : ''));
                $write = $to->prepare("INSERT INTO \"{$table}\" ({$list}) VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ')');
                foreach ($ids as $id) {
                    $read->execute([(string) $id]);
                    foreach ($read->fetchAll(PDO::FETCH_NUM) as $row) {
                        $write->execute($row);
                    }
                }
            }
            $to->commit();
        } catch (\Throwable $e) {
            if ($to->inTransaction()) {
                $to->rollBack();
            }
            throw $e;
        }
    }

    private function deletePosts(PDO $db, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $this->deleteRows($db, (string) $id);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private function deleteRows(PDO $db, string $id): void
    {
        foreach (array_reverse(self::POST_TABLES) as $table) {
            if (self::hasTable($db, $table)) {
                $db->prepare("DELETE FROM \"{$table}\" WHERE \"" . self::POST_KEY[$table] . '" = ?')->execute([$id]);
            }
        }
    }

    // ------------------------------------------------------------ files

    /** The files an edition's ledger lists (site.md §4), by path: where it is, they are its. */
    private function ledger(PDO $db): array
    {
        $out = [];
        foreach ($db->query('SELECT path, page FROM site_files')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['path']] = (string) $row['page'];
        }
        return $out;
    }

    /**
     * The pictures used by the posts $posts (their drafts and every version, in $db) and by the
     * pages at $paths of $dir and the blog's pages there. @return list<string>
     */
    private function mediaUsed(string $dir, array $paths, PDO $db, array $posts): array
    {
        $texts = [];
        foreach ($paths as $path) {
            if (str_ends_with((string) $path, '.html') && is_file($dir . '/' . $path)) {
                $texts[] = (string) file_get_contents($dir . '/' . $path);
            }
        }
        foreach (glob($dir . '/blog/*/index.html') ?: [] as $file) {
            $texts[] = (string) file_get_contents($file);
        }
        if ($posts !== []) {
            $marks = implode(',', array_fill(0, count($posts), '?'));
            $q = $db->prepare("SELECT draft_source FROM pages WHERE id IN ({$marks})");
            $q->execute(array_values($posts));
            array_push($texts, ...array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
            $q = $db->prepare("SELECT source FROM versions WHERE page IN ({$marks})");
            $q->execute(array_values($posts));
            array_push($texts, ...array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
        }
        preg_match_all('#media/([0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf))#', implode(PHP_EOL, $texts), $m);
        return array_values(array_unique($m[1]));
    }

    /** Takes the files at $paths (an edition's ledger's) off $dir; the ledger stays: the same paths, written elsewhere. */
    private function removeFiles(string $dir, array $paths): void
    {
        foreach ($paths as $path) {
            $this->removeFile($dir, (string) $path);
        }
    }

    /** Puts an edition's ledger back as it was (before it was written in another place); one transaction. */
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

    /** Removes $dir/$path when it is a file, then the folders it leaves empty, up to $dir. */
    private function removeFile(string $dir, string $path): void
    {
        if (is_file($dir . '/' . $path) || is_link($dir . '/' . $path)) {
            unlink($dir . '/' . $path);
        }
        for ($sub = dirname($path); $sub !== '.' && $sub !== ''; $sub = dirname($sub)) {
            $full = $dir . '/' . $sub;
            if (!is_dir($full) || (scandir($full) ?: []) !== ['.', '..']) {
                break;
            }
            rmdir($full);
        }
    }

    /**
     * Copies the pictures of $from/media into $to/media that are not there yet (named by their
     * content); with $only, those named there only. @return list<string> those copied
     *
     * @param list<string>|null $only
     */
    private function copyMedia(string $from, string $to, ?array $only = null): array
    {
        $copied = [];
        if (!is_dir($from . '/media') || realpath($from) === realpath($to)) {
            return [];
        }
        foreach (scandir($from . '/media') ?: [] as $name) {
            if (preg_match(self::MEDIA_NAME, $name) !== 1 || is_file($to . '/media/' . $name) || ($only !== null && !in_array($name, $only, true))) {
                continue;
            }
            if (!is_dir($to . '/media')) {
                mkdir($to . '/media', 0775, true);
            }
            if (!copy($from . '/media/' . $name, $to . '/media/' . $name)) {
                throw new \RuntimeException('cannot copy the picture ' . $name);
            }
            $copied[] = $name;
        }
        return $copied;
    }

    /**
     * Copies a file or a folder of the site's root into the past edition's folder: never over one
     * there. Returns what it copied, by path from that folder, with its SHA-256.
     *
     * @return array<string, string>
     */
    private function copyTree(string $from, string $to, string $path): array
    {
        // Never a link, nor a page a switch put at the root (§9.2): it stays the root's.
        if (is_link($from) || ($from === $this->siteDir . '/' . $path && $this->isStubAt($path))) {
            return [];
        }
        if (is_file($from)) {
            if (file_exists($to)) {
                throw new \RuntimeException($path . ' is there already');
            }
            if (!is_dir(dirname($to))) {
                mkdir(dirname($to), 0775, true);
            }
            if (!copy($from, $to)) {
                throw new \RuntimeException('cannot copy ' . $path);
            }
            return [$path => (string) hash_file('sha256', $to)];
        }
        $out = [];
        foreach (scandir($from) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $out += $this->copyTree($from . '/' . $name, $to . '/' . $name, $path . '/' . $name);
            }
        }
        return $out;
    }

    /** The blog's posts' folders in $dir/blog that the edition does not publish (now elsewhere), taken away. */
    private function pruneBlog(string $dir, Api $api, PDO $db, array $also = []): void
    {
        if (!is_dir($dir . '/blog')) {
            return;
        }
        if (!$api->hasSiteBlog()) {
            self::removeTree($dir . '/blog');
            return;
        }
        $published = $this->publishedOf($db, $api->postIds());
        foreach (scandir($dir . '/blog') ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_dir($dir . '/blog/' . $name)) {
                continue;
            }
            if (!in_array($name, $published, true) || in_array($name, $also, true)) {
                self::removeTree($dir . '/blog/' . $name);
            }
        }
    }

    /**
     * Whether something not WGE's is at $path from the site's root (a file, or a file where one of its
     * folders goes). A page a switch put there, as it was put, is WGE's (§9.2): written over.
     */
    private function occupied(string $path): bool
    {
        if (file_exists($this->siteDir . '/' . $path) || is_link($this->siteDir . '/' . $path)) {
            return !$this->isStubAt($path);
        }
        for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
            if (file_exists($this->siteDir . '/' . $dir) && !is_dir($this->siteDir . '/' . $dir)) {
                return true;
            }
        }
        return false;
    }

    /** Whether the past folder cannot be made: something is there (but an empty folder), or a file is where a folder of it goes. */
    private function blocked(string $archive): bool
    {
        $full = $this->siteDir . '/' . $archive;
        if (is_link($full) || is_file($full) || (is_dir($full) && (scandir($full) ?: []) !== ['.', '..'])) {
            return true;
        }
        $first = explode('/', $archive)[0];
        return $first !== $archive && file_exists($this->siteDir . '/' . $first) && !is_dir($this->siteDir . '/' . $first);
    }

    private function copyProblem(string $path, array $ledger, array $firsts): ?string
    {
        if (preg_match(self::COPY_PATH, $path) !== 1 || in_array('..', explode('/', $path), true)) {
            return '写すものは、サイトの根からの道で書きます（例: img/icon.png、map）';
        }
        $first = explode('/', $path)[0];
        if (in_array($first, Editions::ARCHIVE_RESERVED, true) || in_array($first, $firsts, true)) {
            return $first . '/ は写せません（画像は自動で写す・ブログと過去のエディションはサイトの根のまま）';
        }
        if (!$this->linkFree($path)) {
            return 'リンク（またはリンクを通る道）は写せません（サイトの外を指しうるため）';
        }
        if (!file_exists($this->siteDir . '/' . $path)) {
            return 'サイトの根にありません';
        }
        if ($this->isStubAt($path)) {
            return '前の入れ替えで WGE が置いた案内ページです（写さず、根に残ります）';
        }
        foreach (array_keys($ledger) as $written) {
            if ($written === $path || str_starts_with($written, $path . '/')) {
                return 'WGE が書いたファイル（またはそれを含むフォルダ）です。過去のエディションには自動で書かれます';
            }
        }
        return null;
    }

    /**
     * What the live edition's pages point to, at the root, outside what it wrote (editions.md §9):
     * written in its folder, they would point there. The blog and other past editions stay at the
     * root (Site::withOuter); pictures go with it.
     *
     * @param list<string> $outer
     * @return list<array{path: string, exists: bool, pages: list<string>}>
     */
    private function outside(array $ledger, ?string $siteUrl, array $outer, ?string $dir = null): array
    {
        // Its pages where it is written: the root, or its data while it is private (§5.1).
        $dir ??= $this->siteDir;
        $found = [];
        foreach (array_keys($ledger) as $page) {
            if (!str_ends_with($page, '.html') || !is_file($dir . '/' . $page)) {
                continue;
            }
            $html = (string) file_get_contents($dir . '/' . $page);
            preg_match_all('#\s(href|src|content)="([^"]*)"#', $html, $m, PREG_SET_ORDER);
            foreach ($m as [, $attr, $ref]) {
                $ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($siteUrl !== null && str_starts_with($ref, $siteUrl)) {
                    $path = substr($ref, strlen($siteUrl));
                } elseif ($attr === 'content' || $ref === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#|/)#i', $ref) === 1) {
                    // Other sites, places in the page, and addresses from the root (they stay the root's).
                    continue;
                } else {
                    $path = self::resolve(dirname($page) === '.' ? '' : dirname($page), $ref);
                    if ($path === null) {
                        continue;
                    }
                }
                $path = (string) preg_replace('/[?#].*$/s', '', $path);
                if ($path === '' || str_ends_with($path, '/')) {
                    $path .= 'index.html';
                }
                $first = explode('/', $path)[0];
                if (isset($ledger[$path]) || $first === 'media' || $first === '_wge' || in_array($first, $outer, true) || isset($ledger[rtrim($path, '/') . '/index.html']) || $this->isStubAt($path)) {
                    continue;
                }
                if (!in_array($page, $found[$path] ?? [], true)) {
                    $found[$path][] = $page;
                }
            }
        }
        ksort($found);
        $out = [];
        foreach ($found as $path => $pages) {
            $out[] = ['path' => (string) $path, 'exists' => file_exists($this->siteDir . '/' . $path), 'pages' => array_slice($pages, 0, 5)];
        }
        return $out;
    }

    /**
     * What may be named to copy or retire (§9, rootOther): the files and folders of the root that are
     * not WGE's, as copyProblem lets them be named. A folder with nothing of WGE's in it is one; one
     * with files of the live one's ledger (or pages a switch put) is looked into (en/old.html). Not
     * media/, blog/, _wge/, the past folders (and the one asked for), nor names a path cannot have
     * (.htaccess). Each says whether a page of the live one points to it (or into it), as outside
     * does. At most ROOT_OTHER_MAX, in the order of their paths; the second is true when more were.
     *
     * @param array<string, string> $ledger the live one's
     * @param list<string> $skip first folders left out
     * @param list<string> $pointed the paths outside lists
     * @return array{0: list<array{path: string, kind: string, referenced: bool}>, 1: bool}
     */
    private function rootOther(array $ledger, array $skip, array $pointed): array
    {
        $stubs = array_merge(array_keys($this->moved?->all() ?? []), array_keys($this->stopped?->all() ?? []));
        $out = [];
        $more = false;
        $walk = function (string $dir) use (&$walk, &$out, &$more, $ledger, $skip, $pointed, $stubs): void {
            $names = scandir($dir === '' ? $this->siteDir : $this->siteDir . '/' . $dir) ?: [];
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $path = $dir === '' ? $name : $dir . '/' . $name;
                $full = $this->siteDir . '/' . $path;
                if ($more || $name === '.' || $name === '..' || preg_match(self::COPY_PATH, $path) !== 1 || ($dir === '' && in_array($name, $skip, true))
                    || is_link($full) || isset($ledger[$path]) || $this->isStubAt($path)) {
                    continue;
                }
                $isDir = is_dir($full);
                if (!$isDir && !is_file($full)) {
                    continue;
                }
                $inside = static fn (string $p): bool => str_starts_with($p, $path . '/');
                if ($isDir && (array_filter(array_keys($ledger), $inside) !== [] || array_filter($stubs, $inside) !== [])) {
                    $walk($path);
                    continue;
                }
                if (count($out) === self::ROOT_OTHER_MAX) {
                    $more = true;
                    return;
                }
                $out[] = ['path' => $path, 'kind' => $isDir ? 'dir' : 'file', 'referenced' => array_filter($pointed, static fn (string $p): bool => $p === $path || str_starts_with($p, $path . '/')) !== []];
            }
        };
        $walk('');
        return [$out, $more];
    }

    /**
     * Whether $path, from the site's root, goes through no link (none of its folders, nor itself, is
     * one) and so stays in the site: what is copied, taken off, or written there never leaves it.
     */
    private function linkFree(string $path): bool
    {
        $at = $this->siteDir;
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
            $at .= '/' . $part;
            if (is_link($at)) {
                return false;
            }
            if (!file_exists($at)) {
                return true;
            }
        }
        return true;
    }

    /**
     * Whether the file at $path from the site's root is a page a switch put there, as it was put (§9.2),
     * or one put while the live edition is private (§5.2): WGE's, never the operator's.
     */
    private function isStubAt(string $path): bool
    {
        return ($this->moved !== null && $this->moved->isStub($path, $this->siteDir . '/' . $path))
            || ($this->stopped !== null && $this->stopped->isStopped($path, $this->siteDir . '/' . $path));
    }

    /** Of paths from the root, those not in another one of them (a folder's file goes with the folder). @return list<string> */
    private static function outermost(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        return array_values(array_filter($paths, static fn (string $p): bool => !self::under($p, array_diff($paths, [$p]))));
    }

    /** Whether $path is one of $items or in one of them (a folder). */
    private static function under(string $path, array $items): bool
    {
        foreach ($items as $item) {
            if ($path === $item || str_starts_with($path, $item . '/')) {
                return true;
            }
        }
        return false;
    }

    /** The files at $path from the root (itself, or those in the folder), but links and the pages switches put. @return list<string> */
    private function filesUnder(string $path): array
    {
        $full = $this->siteDir . '/' . $path;
        if (is_link($full) || $this->isStubAt($path)) {
            return [];
        }
        if (is_file($full)) {
            return [$path];
        }
        $out = [];
        $names = is_dir($full) ? (scandir($full) ?: []) : [];
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..') {
                array_push($out, ...$this->filesUnder($path . '/' . $name));
            }
        }
        return $out;
    }

    /**
     * Where pages are put for those that leave the root (§9.2): the live one's pages (its ledger's
     * .html) and the .html retired, where the new live one writes nothing.
     *
     * @param list<string> $written the live one's ledger's paths
     * @param list<string> $retired
     * @param array<string, string> $newLedger
     * @return list<string>
     */
    private static function stubPaths(array $written, array $retired, array $newLedger): array
    {
        $out = [];
        foreach (array_merge($written, $retired) as $path) {
            if (str_ends_with($path, '.html') && !isset($newLedger[$path])) {
                $out[$path] = true;
            }
        }
        $out = array_map('strval', array_keys($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /** Copies one file to $to (never over one there), checked by its SHA-256, which it returns. */
    private function keep(string $from, string $to, string $path): string
    {
        if (!is_file($from) || is_link($from)) {
            throw new \RuntimeException($path . ' is not there to copy');
        }
        if (file_exists($to) || is_link($to)) {
            throw new \RuntimeException($path . ' is there already');
        }
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0775, true);
        }
        $sha = (string) hash_file('sha256', $from);
        if (!copy($from, $to) || hash_file('sha256', $to) !== $sha) {
            throw new \RuntimeException('cannot copy ' . $path);
        }
        return $sha;
    }

    /** A folder left by a switch that failed and could not put everything back: renamed, never removed. */
    private function setAside(string $store): void
    {
        if (!file_exists($store)) {
            return;
        }
        $aside = $store . '-old-' . gmdate('Ymd-His');
        for ($i = 2; file_exists($aside); $i++) {
            $aside = $store . '-old-' . gmdate('Ymd-His') . '-' . $i;
        }
        if (!rename($store, $aside)) {
            throw new \RuntimeException('cannot set aside ' . basename($store));
        }
    }

    /** $ref, relative to the folder $dir of the site, as a path from the site's root; null when it leaves the site. */
    private static function resolve(string $dir, string $ref): ?string
    {
        $parts = $dir === '' ? [] : explode('/', $dir);
        $ref = (string) preg_replace('/[?#].*$/s', '', $ref);
        $tail = str_ends_with($ref, '/');
        foreach (explode('/', $ref) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts) . ($tail && $parts !== [] ? '/' : '');
    }

    /** Files left in $dir (what the operator put there, or what could not be taken away), by path. @return list<string> */
    private function leftIn(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = substr($file->getPathname(), strlen($dir) + 1);
            if (!str_starts_with(str_replace('\\', '/', $rel), 'media/')) {
                $out[] = str_replace('\\', '/', $rel);
            }
        }
        sort($out);
        return $out;
    }

    // ------------------------------------------------------------ the databases

    /**
     * A backup of each edition, taken by hand as an admin would (operations.md §3), each under its
     * lock. A reason when one cannot be taken.
     *
     * @param array<string, Backups> $all by edition
     * @return array<string, string>|array{reason: string, message: string}
     */
    private function backupBoth(array $all): array
    {
        $ids = [];
        foreach ($all as $id => $backups) {
            $lock = $backups->lock();
            if ($lock === null) {
                return ['reason' => 'busy', 'message' => 'エディション ' . $id . ' のバックアップが取られている最中です。少し待ってから'];
            }
            try {
                $ids[$id] = $backups->take('manual')['id'];
            } catch (\Throwable $e) {
                return ['reason' => 'backup-failed', 'message' => 'エディション ' . $id . ' のバックアップを取れませんでした: ' . $e->getMessage()];
            } finally {
                $backups->unlock($lock);
            }
        }
        return $ids;
    }

    /** @return list<string> */
    private function pageIds(PDO $db): array
    {
        return array_map('strval', $db->query('SELECT id FROM pages')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function deletedIds(PDO $db): array
    {
        return array_map('strval', $db->query('SELECT id FROM deleted_pages')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Of $ids, those published and not deleted. @return list<string> */
    private function publishedOf(PDO $db, array $ids): array
    {
        $deleted = $this->deletedIds($db);
        $out = [];
        $q = $db->prepare('SELECT published FROM pages WHERE id = ?');
        foreach ($ids as $id) {
            $q->execute([$id]);
            $published = $q->fetchColumn();
            if ($published !== false && $published !== null && !in_array($id, $deleted, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** @return list<array{id: string, title: string, published: bool, deleted: bool, decision?: string}> */
    private function postRows(PDO $db, array $ids, ?array $keep = null, array $dropped = []): array
    {
        $deleted = $this->deletedIds($db);
        $q = $db->prepare('SELECT p.published, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id WHERE p.id = ?');
        $out = [];
        foreach ($ids as $id) {
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            $item = ['id' => $id, 'title' => (string) ($row['title'] ?? $id), 'published' => ($row['published'] ?? null) !== null, 'deleted' => in_array($id, $deleted, true)];
            if ($keep !== null) {
                $item['decision'] = in_array($id, $dropped, true) ? 'drop' : (in_array($id, $keep, true) ? 'keep' : 'undecided');
            }
            $out[] = $item;
        }
        return $out;
    }

    /** What is waiting in an edition: times set to publish, requests open, drafts not published. */
    private function pending(PDO $db): array
    {
        $deleted = "id NOT IN (SELECT id FROM deleted_pages)";
        return [
            'schedules' => self::hasTable($db, 'schedules') ? (int) $db->query('SELECT COUNT(*) FROM schedules')->fetchColumn() : 0,
            'requests' => self::hasTable($db, 'review_requests') ? (int) $db->query("SELECT COUNT(*) FROM review_requests WHERE state = 'open'")->fetchColumn() : 0,
            'unpublished' => (int) $db->query("SELECT COUNT(*) FROM pages WHERE published IS NULL AND {$deleted}")->fetchColumn(),
            'changed' => (int) $db->query("SELECT COUNT(*) FROM pages p WHERE p.published IS NOT NULL AND {$deleted} AND p.draft_source != (SELECT v.source FROM versions v WHERE v.page = p.id AND v.id = p.published)")->fetchColumn(),
        ];
    }

    private static function hasTable(PDO $db, string $table): bool
    {
        $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }

    /** Makes $table in $to as it is in $from (with its indexes), when $to has none yet. */
    private static function ensureTable(PDO $from, PDO $to, string $table): void
    {
        if (self::hasTable($to, $table)) {
            return;
        }
        $q = $from->prepare("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type = 'index'");
        $q->execute([$table]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $sql) {
            $to->exec((string) $sql);
        }
    }

    /** @return list<string> */
    private static function columns(PDO $db, string $table): array
    {
        return array_map(static fn (array $r): string => (string) $r['name'], $db->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC));
    }

    private function failAt(string $step): void
    {
        if ($this->failAt === $step) {
            throw new \RuntimeException('made to fail at ' . $step . ' (WGE_TEST_SWITCH_FAIL)');
        }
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
            if ($name !== '.' && $name !== '..' && is_dir($dir . '/' . $name)) {
                self::removeEmpty($dir . '/' . $name);
            }
        }
        if ((scandir($dir) ?: []) === ['.', '..']) {
            @rmdir($dir);
        }
    }
}
