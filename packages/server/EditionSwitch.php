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
// a private one on either side is not taken back (it says so). The live one at the root may also be
// moved to its own folder, a page at the site's top sending the reader on to it, and that move taken
// back (2026-12-12, §14.4); where that page sends is then chosen (§14.6), and a switch then writes
// the new live one in a folder of its own, leaving the one that was live in its folder as it is
// (§14.7). Spec: docs/design/editions.md §9, §14.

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
    /**
     * Where a step may be made to fail (WGE_TEST_SWITCH_FAIL), for the tests only; the rename of a public
     * folder's own, rename-* (edition-rename.md §4.2).
     */
    public const STEPS = ['posts', 'archive', 'root', 'live', 'preview', 'media', 'ledger', 'rename-folder', 'rename-stubs', 'rename-top', 'rename-old', 'rename-ledger', 'rename-drop'];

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
        /** The page put at the site's top while the editions are each in their own folder (editions.md §14.6) */
        private readonly ?TopPage $top = null,
        /** The environment, by name: the first edition's settings (for the page at the top, §14.6) */
        private readonly ?\Closure $env = null,
        /**
         * For the tests only (WGE_TEST_SWITCH_IO): the moves and copies of files made to fail, as a disk
         * that is full or another file system would, by a list of "link" (every hard link refused) and
         * "copy:<k>" (the k-th copy writes half the file, then fails).
         */
        private readonly ?string $failIo = null,
        /**
         * What a private edition left where it was served, given its row: [WGE's, others']
         * (EditionVisibility::leftPublic). Its public folder is not renamed while WGE's are there
         * (edition-rename.md §9.8). Null (a front, which renames none): none looked for.
         *
         * @var (\Closure(array): array{0: list<string>, 1: list<string>})|null
         */
        private readonly ?\Closure $leftPublic = null,
    ) {
    }

    /** How many times each of the tests' failures of failIo was come to, by its name. */
    private array $ioCount = [];

    // ------------------------------------------------------------ the look first

    /**
     * What a switch to $id would do, changing nothing (editions.md §9): 200 with the report
     * ("ready" when it can be done as asked), 404 for an edition that is not there. $key: what the
     * screen was given with the edition it showed (edition-rename.md §3.4): another edition with the id
     * now is refused (409 edition-changed); null (a front, the command line): as before.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function preview(string $id, mixed $input, ?string $key = null): array
    {
        if (($row = $this->editions->find($id)) !== null && Editions::changed($key, $row)) {
            return Editions::changedRefusal();
        }
        [$status, $plan] = $this->plan($id, $input);
        return [$status, $plan['report']];
    }

    /**
     * The switch (editions.md §9): 200 when done, 409 when it is not ready (with the report) or
     * another switch runs, 404 for an edition that is not there, 500 when it failed (the files were
     * put back and the ledger left as it was; the backups are named). $key as preview()'s, checked
     * under the server's lock. $beforeFiles: called under that lock once nothing refuses it, just
     * before its first file (edition-rename.md §9.8: the entry takes WebGenEngine's block out of every
     * folder then); never for one refused. Null (a front): nothing.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function run(string $id, mixed $input, ?string $key = null, ?\Closure $beforeFiles = null): array
    {
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
        }
        try {
            if (($row = $this->editions->find($id)) !== null && Editions::changed($key, $row)) {
                return Editions::changedRefusal();
            }
            [$status, $plan] = $this->plan($id, $input);
            if ($status !== 200) {
                return [$status, $plan['report']];
            }
            if (!$plan['report']['ready']) {
                return [409, ['ok' => false, 'reason' => 'not-ready'] + $plan['report']];
            }
            if ($beforeFiles !== null) {
                $beforeFiles();
            }
            if (($plan['kind'] ?? null) === 'folder-switch') {
                return $this->folderSwitchNow($plan);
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
        // The live one in its own folder (editions.md §14.7): the new one goes to a folder of its own,
        // the live one left where it is. One at the root never names a folder (moved to folders first).
        if ($from['folder'] !== null) {
            return $this->folderPlan($from, $to, $input);
        }
        if (($input['folder'] ?? null) !== null) {
            return $fail(422, 'folder-switch', '公開中のエディションはサイトのトップにあります。フォルダを指定して切り替えるには、先に公開中のエディションをフォルダへ移してください');
        }
        $problems = [];
        if ($to['state'] !== 'preparing') {
            $problems[] = ['reason' => 'not-preparing', 'message' => '公開に切り替えられるのは準備中のエディションだけです'];
        }
        $archive = $input['archivePath'] ?? null;
        $archiveOk = Editions::validArchivePath($archive);
        if (!$archiveOk) {
            $problems[] = ['reason' => 'archive-path', 'message' => '現在のサイトを残すフォルダ（archivePath）は、英小文字・数字・ハイフンの名前 1 つか 2 つにしてください（例: 2026）。media・blog・_wge は使えません'];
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
            $problems[] = ['reason' => 'not-a-site', 'message' => '公開を切り替えられるのは、サイト名を設定したサイトどうしだけです'];
        }
        $aLedger = $this->ledger($a['db']);
        $bLedger = $this->ledger($b['db']);
        $firsts = $this->editions->archiveFirsts();

        // The past edition's folder: free in the site, and not where the new live one writes.
        if ($archiveOk) {
            $first = explode('/', $archive)[0];
            if (in_array($first, $firsts, true)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $first . '/ はほかの過去のエディションが使っています'];
            } elseif (!$this->linkFree($archive)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $archive . '/ までの途中にリンクがあります（サイトの外に書き込むことになるため）'];
            } elseif ($this->blocked($archive)) {
                $problems[] = ['reason' => 'archive-taken', 'message' => $archive . '/ はサイトの中にすでにあります（空でないフォルダかファイル）'];
            }
            foreach (array_keys($bLedger) as $path) {
                if (explode('/', $path)[0] === $first) {
                    $problems[] = ['reason' => 'path-reserved', 'path' => $path, 'message' => '新しく公開するページの場所が、現在のサイトを残すフォルダと重なります'];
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
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'サイトのトップに、WebGenEngine 以外で置かれたファイルがあります'];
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
            $problems[] = ['reason' => 'blog-needed', 'message' => '現在のサイトのブログ記事の移動先にブログがありません。公開するエディションの設定で、ブログ名を設定してください'];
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
            $problems[] = ['reason' => 'post-decision', 'id' => $post, 'message' => '残す記事と削除する記事の両方に指定されています'];
        }
        $undecided = [];
        foreach ($bPosts as $post) {
            if (!in_array($post, $bDeleted, true) && !in_array($post, $keep, true) && !in_array($post, $drop, true)) {
                $undecided[] = $post;
            }
        }
        if ($undecided !== []) {
            $problems[] = ['reason' => 'post-decision', 'ids' => $undecided, 'message' => '準備中のエディションの記事を、1 件ずつ残す（keepPosts）か削除する（dropPosts）か選んでください'];
        }
        // Deleted posts of the prepared one go too: never put back on the live site by a switch.
        $dropped = array_values(array_unique(array_merge(array_intersect($drop, $bPosts), array_values(array_diff(array_intersect($bDeleted, $bPosts), $keep)))));
        $remaining = array_diff($this->pageIds($b['db']), $dropped);
        foreach (array_intersect($aPosts, $remaining) as $post) {
            $problems[] = ['reason' => 'post-conflict', 'id' => $post, 'message' => '移動する記事と同じ ID のページが、新しく公開するエディションにあります'];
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
            $notes[] = '現在のサイト「' . $from['label'] . '」は非公開（公開の停止）のまま過去のエディションになります。過去のフォルダ（' . ($archive ?? '…') . '/）には書き込まず、関係者に見せるリンクからだけ見られます。サイトのトップの「公開を停止しています」のページは、新しく公開するサイトに置き換わります。過去のフォルダで公開するには、切り替えのあとで公開範囲を変更してください';
        } elseif ($fromAfter === 'noindex') {
            $notes[] = '現在のサイト「' . $from['label'] . '」は、公開範囲が「検索エンジンに表示しない」のまま過去のエディションになります';
        }
        if ($toNow !== 'public') {
            $notes[] = '「' . $to['label'] . '」は切り替えで公開になります（準備中のときの公開範囲は解除されます。切り替えを取り消すと元に戻ります）';
        }
        if ($fromAfter === 'private' || $toNow === 'private') {
            $notes[] = '非公開のエディションが関わる切り替えは、そのままでは取り消せません（取り消す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更する必要があります）';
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
                // pages written at the root use (the posts published, the blog's contents, the new
                // live one's pages); the others, a draft's among them, stay private (§9.3).
                $used = $this->mediaUsed($root, array_keys($this->ledger($live['db'])));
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
     * what it would do. $beforeFiles as run()'s.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function undo(bool $dryRun, ?\Closure $beforeFiles = null): array
    {
        $lock = $dryRun ? null : $this->editions->lock(Editions::LOCK_WAIT_MS);
        if (!$dryRun && $lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
        }
        try {
            $last = $this->editions->lastSwitch();
            if ($last === null || $last['undone_at'] !== null) {
                return [409, ['ok' => false, 'reason' => 'nothing-to-undo', 'message' => '取り消せる切り替えがありません']];
            }
            // What it was (editions.md §14.14): a move to folders is taken back its own way; a kind this
            // version does not know is never taken back as a switch.
            $kind = is_array($last['record']) ? ($last['record']['kind'] ?? null) : null;
            if ($kind === 'folders') {
                return $this->undoFolders($last, $dryRun, $beforeFiles);
            }
            if ($kind === 'folder-switch') {
                return $this->undoFolderSwitch($last, $dryRun, $beforeFiles);
            }
            if ($kind !== null) {
                return [409, ['ok' => false, 'reason' => 'switch-unknown', 'message' => 'この操作は、この版の WebGenEngine では取り消せません']];
            }
            $from = $this->editions->find($last['from']);
            $to = $this->editions->find($last['to']);
            if ($from === null || $to === null || $from['state'] !== 'past' || $from['archive_path'] !== $last['archive_path'] || $to['state'] !== 'live') {
                return [409, ['ok' => false, 'reason' => 'switch-changed', 'message' => 'エディションの状態が、切り替えたときから変わっています']];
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
                    $problems[] = ['reason' => 'edition-private', 'id' => $row['id'], 'message' => '「' . $row['label'] . '」は非公開です。取り消す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更してください'];
                }
            }
            if (($record['visibilityFrom'] ?? null) === 'private' && !Editions::isPrivate($from)) {
                $problems[] = ['reason' => 'edition-private', 'id' => $from['id'], 'message' => '「' . $from['label'] . '」はこの切り替えの前、公開を停止していました（非公開）。取り消すと停止中ではなく公開中に戻るため、取り消せません'];
            }
            // Its folder goes: never while old folders of a rename still send to it (edition-rename.md §9.2).
            if (($renamed = $this->renamedInto($from, $last['archive_path'])) !== null) {
                $problems[] = $renamed;
            }
            // The pages it wrote over, put back: never sending to a public folder renamed since (§9.8).
            array_push($problems, ...$this->replacedAway($record));
            // Back: the posts that came from the past one, and those written after the switch; those
            // that came from the prepared one (kept) and those deleted at the switch stay.
            $kept = array_values(array_filter($record['kept'] ?? [], 'is_string'));
            // Those removed for a moved post's id are gone: the post with that id now is the moved one.
            $dropped = array_values(array_diff(array_filter($record['dropped'] ?? [], 'is_string'), $record['removed'] ?? []));
            $back = array_values(array_diff($b['api']->postIds(), $kept, $dropped));
            foreach (array_intersect($back, $this->pageIds($a['db'])) as $post) {
                $problems[] = ['reason' => 'post-conflict', 'id' => $post, 'message' => '戻す記事と同じ ID のページが、過去のエディションにあります'];
            }
            $aLedger = $this->ledger($a['db']);
            $bLedger = $this->ledger($b['db']);
            foreach (array_keys($aLedger) as $path) {
                if (!isset($bLedger[$path]) && $this->occupied($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'サイトのトップに、WebGenEngine 以外で置かれたファイルがあります'];
                }
            }
            // The files retired go back to the root (§9): kept, and where nothing else is.
            $store = $this->editions->dataDir() . '/switch-retired/' . $last['n'];
            $retired = array_filter($record['retired'] ?? [], 'is_string');
            foreach (array_keys($retired) as $path) {
                $path = (string) $path;
                if (!is_file($store . '/' . $path)) {
                    $problems[] = ['reason' => 'retired-missing', 'path' => $path, 'message' => '過去のフォルダへ移動したファイルの控え（switch-retired/' . $last['n'] . '/）がありません'];
                } elseif (!$this->linkFree($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => '過去のフォルダへ移動したファイルの元の場所までの途中にリンクがあります'];
                } elseif (!isset($bLedger[$path]) && !isset($aLedger[$path]) && $this->occupied($path)) {
                    $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => '過去のフォルダへ移動したファイルの元の場所に、ほかのファイルがあります'];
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
            if ($beforeFiles !== null) {
                $beforeFiles();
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
            // Those of an edition in its own folder by its folder, as a past one's by its path (§14.14).
            foreach ($this->editions->all() as $row) {
                $key = Editions::stubKeyOf($row);
                if ($key !== null && Editions::isPrivate($row) && $this->moved !== null) {
                    $this->moved->hide($key, $root);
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

    // ------------------------------------------------------------ each in its own folder (editions.md §14.4)

    /**
     * The move to folders (POST /api/editions/folders, --edition-folders; editions.md §14.4): the live
     * edition, at the site's root, written again in its own folder there and then, its files taken off
     * the root, small pages put where its pages were (§14.5) and a page at the site's top that sends the
     * reader on to the folder (§14.6). With dryRun only the look (200 with the report). Else, under the
     * server's lock: 200 when done, 409 when it is not ready (with the report) or busy, 422 without the
     * live one's name tag in confirm (the site's top changes; the operator on the command line is not
     * asked: $byOperator), 500 when it failed (put back as it was; the backup is named). $beforeFiles
     * as run()'s.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function folders(mixed $input, bool $byOperator = false, ?\Closure $beforeFiles = null): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        if (($input['dryRun'] ?? false) === true) {
            [$status, $plan] = $this->foldersPlan($input);
            return [$status, $plan['report']];
        }
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
        }
        try {
            [$status, $plan] = $this->foldersPlan($input);
            if ($status !== 200) {
                return [$status, $plan['report']];
            }
            if (!$plan['report']['ready']) {
                return [409, ['ok' => false, 'reason' => 'not-ready'] + $plan['report']];
            }
            if (!$byOperator && ($input['confirm'] ?? null) !== $plan['live']['label']) {
                return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => 'サイトのトップが転送に変わります。確認のため、confirm に公開中のエディションの表示名（' . $plan['live']['label'] . '）を入力してください']];
            }
            if ($beforeFiles !== null) {
                $beforeFiles();
            }
            return $this->foldersNow($plan);
        } finally {
            $this->editions->unlock($lock);
        }
    }

    /**
     * What the move to folders would do, changing nothing (editions.md §14.4).
     *
     * @return array{0: int, 1: array{report: array<string, mixed>}&array<string, mixed>}
     */
    private function foldersPlan(array $input): array
    {
        $fail = static fn (int $status, string $reason, string $message = ''): array => [$status, ['report' => ['ok' => false, 'ready' => false, 'reason' => $reason] + ($message === '' ? [] : ['message' => $message])]];
        $folder = $input['folder'] ?? null;
        if (!is_string($folder)) {
            return $fail(400, 'bad-request', 'folder は文字列です');
        }
        $lists = [];
        foreach (['copy', 'retire'] as $key) {
            $value = $input[$key] ?? [];
            if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn (mixed $v): bool => !is_string($v)) !== []) {
                return $fail(400, 'bad-request', $key . ' は文字列の並びです');
            }
            $lists[$key] = array_values(array_unique($value));
        }
        $live = $this->editions->live();
        if ($live === null) {
            return $fail(404, 'edition-unknown');
        }
        $report = ['ok' => true, 'ready' => false, 'edition' => Editions::said($live)];
        // Only one at the root's way, shown, that is a site, is moved: the rest is not looked at further.
        if ($live['folder'] !== null) {
            return [200, ['report' => $report + ['problems' => [['reason' => 'already-folders', 'message' => '公開中のエディションは、すでにフォルダにあります']]]]];
        }
        if (Editions::isPrivate($live)) {
            return [200, ['report' => $report + ['problems' => [['reason' => 'folder-private', 'message' => '公開中のエディションは非公開（公開の停止中）です。フォルダへ移す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更してください']]]]];
        }
        $a = ($this->open)($live);
        if (is_string($a)) {
            return [200, ['report' => $report + ['problems' => [['reason' => 'edition-unserved', 'message' => 'edition ' . $live['id'] . ': ' . $a]]]]];
        }
        $problems = [];
        if (!$a['api']->isSite()) {
            $problems[] = ['reason' => 'not-a-site', 'message' => 'フォルダへ移せるのは、サイト名を設定したサイトだけです'];
        }
        $firsts = $this->editions->archiveFirsts();
        $folderOk = Editions::validFolder($folder);
        $aLedger = $this->ledger($a['db']);
        if (!$folderOk) {
            $problems[] = ['reason' => 'folder-name', 'message' => 'フォルダ名は、英小文字・数字・ハイフンの名前 1 つにしてください（例: 2026。端にハイフンは使えません）。media・blog と xn-- で始まる名前は使えません'];
        } else {
            $by = $this->editions->folderTaken($folder, $live['id']);
            if ($by !== null || !$this->linkFree($folder)) {
                $problems[] = ['reason' => 'folder-taken', 'by' => $by ?? 'root', 'message' => match ($by) {
                    'edition' => $folder . '/ はほかのエディションが使っています',
                    'stub' => $folder . '/ は、サイトのトップに置いた案内ページの場所に使われています',
                    default => $folder . '/ と同じ名前のファイルかフォルダが、サイトのトップにすでにあります',
                }];
            } elseif (($hostProblem = $this->folderHostProblem($folder)) !== null) {
                $problems[] = $hostProblem;
            } elseif (($page = $this->pageTaken($folder, $live['id'], $aLedger)) !== null) {
                $problems[] = self::pageTakenProblem($folder, $page);
            }
        }
        // The root's index.html becomes the page at the top: never over the operator's (§14.4).
        $index = $this->siteDir . '/' . TopPage::PATH;
        if ((file_exists($index) || is_link($index)) && !isset($aLedger[TopPage::PATH]) && !$this->isStubAt(TopPage::PATH) && !($this->top?->isRecorded($this->siteDir) ?? false)) {
            $problems[] = ['reason' => 'top-occupied', 'path' => TopPage::PATH, 'message' => 'サイトのトップの index.html は、WebGenEngine 以外で置かれたファイルです（上書きしないため、フォルダへ移せません）'];
        }
        // What goes into the folder with it and off the root (retire), as a switch has them.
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
        // Its blog goes with it into the folder: what it points to there is not outside.
        $outside = $this->outside($aLedger, $this->editions->siteUrlOf($live), array_merge(['blog'], $firsts));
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
        $retired = [];
        foreach ($retire as $item) {
            array_push($retired, ...$this->filesUnder($item));
        }
        $blogPaths = $this->blogPaths($a['api'], $a['db']);
        // What it writes no more is not written in the folder: left at the root, no page put there (§14.14).
        $notWritten = $a['api']->filesNotWritten();
        $stubPaths = $this->moved === null ? [] : self::folderStubPaths(array_diff(array_map('strval', array_keys($aLedger)), $notWritten), $blogPaths, $retired);
        $leftAtRoot = array_values(array_filter($notWritten, fn (string $p): bool => is_file($this->siteDir . '/' . $p) && !is_link($this->siteDir . '/' . $p) && !$this->isStubAt($p)));
        $get = $this->env === null ? null : $this->editions->settingsOf($live, $this->env);
        $checked = $get instanceof \Closure ? Editions::checkSettings($get, static fn (string $k): string => $k) : null;
        $checked = is_array($checked) ? $checked : null;
        $rootUrl = $this->editions->siteUrlOf(['folder' => null] + $live);
        $notes = [];
        // At its address of its own where the server says one (§14.11.4): the pages put send there.
        $own = $folderOk ? $this->editions->hostUrlOf($folder) : null;
        if ($folderOk) {
            $notes[] = 'sitemap.xml' . ($a['api']->hasSiteBlog() ? ' と blog/feed.xml' : '') . ' はサイトのトップから無くなります。' . ($own === null
                ? 'Search Console に送ったサイトマップは ' . $folder . '/sitemap.xml に送り直してください'
                : 'Search Console に送ったサイトマップは ' . $own . 'sitemap.xml に送り直してください（' . $own . ' は Search Console に新しいプロパティとして追加します）');
            if ($stubPaths !== []) {
                $notes[] = '案内ページを置くアドレスは ' . ($own ?? $folder . '/') . ' のページへ案内します（以後の切り替えでも変わりません）';
            }
            if ($leftAtRoot !== []) {
                $notes[] = 'エディションになる前に書いた、ブログのカテゴリー・タグのページと一覧の 2 ページ目以降（' . count($leftAtRoot) . ' 件: ' . implode('、', array_slice($leftAtRoot, 0, 5)) . (count($leftAtRoot) > 5 ? ' ほか' : '') . '）は、エディションでは書き直さないため、フォルダへ移さずサイトのトップにそのまま残します';
            }
            if (!$this->linkFree('media')) {
                $notes[] = 'サイトのトップの media/ はリンクのため、画像は ' . $folder . '/media/ にコピーし、リンク先からは削除しません';
            }
        }
        $report = ['ok' => true, 'ready' => $problems === [], 'edition' => $report['edition'],
            'problems' => $problems,
            'folder' => ['name' => $folder, 'url' => $folderOk ? $this->editions->siteUrlOf(['folder' => $folder] + $live) : null],
            'top' => ['url' => $rootUrl, 'target' => $live['id']],
            'stubs' => ['count' => count($stubPaths), 'sample' => array_map(static fn (string $p): array => ['path' => $p, 'to' => ($own ?? $folder . '/') . Site::addressOf($p)], array_slice($stubPaths, 0, 20))],
            'outside' => $outside,
            'copy' => $copy,
            'retire' => $retire,
            'notes' => $notes,
        ];
        [$report['rootOther'], $report['rootOtherTruncated']] = $this->rootOther($aLedger, array_merge(Editions::ARCHIVE_RESERVED, $firsts, $folderOk ? [$folder] : []), array_column($outside, 'path'));
        return [200, ['report' => $report, 'live' => $live, 'a' => $a, 'folder' => $folder, 'copy' => $copy, 'retire' => $retire, 'retired' => $retired, 'stubPaths' => $stubPaths, 'blogPaths' => $blogPaths, 'checked' => $checked, 'name' => ($checked['siteName'] ?? '') !== '' ? $checked['siteName'] : $live['label'], 'rootUrl' => $rootUrl]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function foldersNow(array $plan): array
    {
        ['live' => $live, 'a' => $a, 'folder' => $folder] = $plan;
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $n = $this->editions->nextSwitch();
        $plan['store'] = $this->editions->dataDir() . '/switch-retired/' . $n;
        // The bytes of its files taken off the root, kept on disk until it is done (never all in memory).
        $plan['removedStore'] = $this->editions->dataDir() . '/switch-removed/' . $n;
        // As they are under the lock: a failure puts them back (the ledger changes when it is written
        // in its folder, §14.14).
        $plan['ledger'] = $this->ledger($a['db']);
        $plan['movedBefore'] = $this->moved?->snapshot($root);
        $plan['topBefore'] = $this->top?->snapshot($root);

        // 1. A backup of it, before anything changes (as an admin's).
        $backups = $this->backupBoth([$live['id'] => $a['backups']]);
        if (isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        $topBefore = $plan['topBefore'];
        $record = ['moved' => [], 'kept' => [], 'dropped' => [], 'removed' => [], 'copied' => [], 'retired' => [], 'stubs' => [], 'stubsReplaced' => [], 'backups' => $backups,
            'top' => $topBefore !== null && $topBefore['row'] !== null ? ['row' => $topBefore['row'], 'html' => $topBefore['bytes']] : null, 'rootMedia' => []];
        $done = [];
        try {
            // 2. Written again in its folder: its pictures first (checked byte for byte), what the
            // operator named, then every page, its blog, its sitemap and feed.
            $done['folder'] = true;
            $this->copyMedia($root, $dir);
            foreach ($this->mediaNames($root) as $name) {
                if (!is_file($dir . '/media/' . $name) || hash_file('sha256', $dir . '/media/' . $name) !== hash_file('sha256', $root . '/media/' . $name)) {
                    throw new \RuntimeException('the picture ' . $name . ' was not copied whole');
                }
            }
            foreach (self::outermost(array_merge($plan['copy'], $plan['retire'])) as $path) {
                $record['copied'] += $this->copyTree($root . '/' . $path, $dir . '/' . $path, $path);
            }
            $there = ($this->open)(['folder' => $folder] + $live);
            if (is_string($there)) {
                throw new \RuntimeException('cannot open ' . $live['id'] . ' in its folder: ' . $there);
            }
            self::rebuildWhole($there['api'], 'in ' . $folder . '/');
            // What was not written in the folder (§14.14: the pages of its blog's categories and tags
            // and of the lists after their first, written before it was an edition, which it writes no
            // more) is left at the root as it is, no page put there; its rows off the ledger, so that
            // the folder's sitemap says none of them (the ledger is put back on a failure; the undo
            // puts the rows back of those still as they were).
            $left = [];
            foreach (array_merge(array_keys($plan['ledger']), $plan['blogPaths']) as $path) {
                $path = (string) $path;
                if (isset($left[$path]) || is_file($dir . '/' . $path) || is_link($dir . '/' . $path)) {
                    continue;
                }
                $file = $root . '/' . $path;
                $left[$path] = ['page' => isset($plan['ledger'][$path]) ? (string) $plan['ledger'][$path] : null,
                    'sha256' => is_file($file) && !is_link($file) && !$this->isStubAt($path) ? (string) hash_file('sha256', $file) : null];
            }
            $offLedger = array_keys(array_filter($left, static fn (array $row): bool => $row['page'] !== null));
            if ($offLedger !== []) {
                $drop = $a['db']->prepare('DELETE FROM site_files WHERE path = ?');
                foreach ($offLedger as $path) {
                    $drop->execute([(string) $path]);
                }
                $r = $there['api']->rebuildUnit('@sitemap');
                if ($r['failed'] !== [] || $r['unsaved'] !== []) {
                    throw new \RuntimeException('not written whole in ' . $folder . '/: ' . implode(', ', array_merge($r['failed'], $r['unsaved'])));
                }
            }
            $record['left'] = $left;
            $this->failAt('archive');

            // 3. Its files off the root (their bytes kept in switch-removed/<n>/, to be put back), its
            // blog's, and the files retired: each moved there (no room needed where WGE_DATA is on the
            // site's file system; copied and checked where it is not, §14.14).
            $done['root'] = true;
            $done['removed'] = [];
            $this->setAside($plan['removedStore']);
            $done['removedStore'] = true;
            foreach (array_merge(array_keys($plan['ledger']), $plan['blogPaths']) as $path) {
                $path = (string) $path;
                $file = $root . '/' . $path;
                if (isset($left[$path]) || !is_file($file) || is_link($file) || isset($done['removed'][$path]) || $this->isStubAt($path)) {
                    continue;
                }
                $done['removed'][$path] = $this->move($file, $plan['removedStore'] . '/' . $path, $path);
                $this->removeFile($root, $path);
            }
            if ($plan['retired'] !== []) {
                $this->setAside($plan['store']);
                foreach ($plan['retired'] as $path) {
                    $sha = $this->move($root . '/' . $path, $plan['store'] . '/' . $path, $path);
                    $this->removeFile($root, $path);
                    $done['retired'][$path] = $sha;
                    $record['retired'][$path] = $sha;
                }
            }
            $this->failAt('root');

            // 4. The pages that send the reader on to the folder (§14.5), where nothing is now; the page
            // at the top (§14.6), over a page a switch put there only (kept in the record).
            foreach ($plan['stubPaths'] as $path) {
                $file = $root . '/' . $path;
                if (isset($left[$path]) || file_exists($file) || is_link($file) || !$this->linkFree($path)) {
                    continue;
                }
                $html = MovedPages::page($path, $folder, $plan['name'], $plan['rootUrl'], $this->editions->hostUrlOf($folder));
                MovedPages::write($file, $html);
                $done['stubs'][$path] = hash('sha256', $html);
                $record['stubs'][$path] = $done['stubs'][$path];
            }
            if ($this->top !== null) {
                $index = $root . '/' . TopPage::PATH;
                if (file_exists($index) || is_link($index)) {
                    $stub = $this->moved?->all()[TopPage::PATH] ?? null;
                    if ($stub !== null && $this->isStubAt(TopPage::PATH)) {
                        $record['stubsReplaced'][] = $stub + ['html' => (string) file_get_contents($index)];
                    } elseif (!$this->top->isRecorded($root)) {
                        throw new \RuntimeException('the root\'s index.html is not WGE\'s');
                    }
                }
                $done['top'] = $this->top->put($root, TopPage::pageFor('redirect', $folder, $plan['checked'], Editions::visibilityOf($live) === 'public', $this->editions->hostUrlOf($folder)));
            }
            $this->failAt('live');

            // 5. Last, the root's pictures that are in the folder byte for byte (§14.14); none through a
            // link (media/ elsewhere, shared, say: what it leads to is never taken away).
            foreach ($this->linkFree('media') ? $this->mediaNames($root) : [] as $name) {
                $sha = (string) hash_file('sha256', $root . '/media/' . $name);
                if (is_file($dir . '/media/' . $name) && hash_file('sha256', $dir . '/media/' . $name) === $sha) {
                    $done['rootMedia'][$name] = $sha;
                    $this->removeFile($root, 'media/' . $name);
                }
            }
            $record['rootMedia'] = $done['rootMedia'] ?? [];
            $this->failAt('media');

            // 6. The folder, the page at the top and the pages put, with the record, in one transaction.
            $this->failAt('ledger');
            $rows = [];
            foreach ($record['stubs'] as $path => $sha) {
                $rows[] = ['path' => (string) $path, 'archive_path' => $folder, 'switch_n' => $n, 'sha256' => $sha];
            }
            $topSha = $done['top'] ?? null;
            $replaced = array_column($record['stubsReplaced'], 'path');
            $this->editions->recordFolders($live['id'], $folder, $record, $n, function () use ($rows, $replaced, $topSha, $live): void {
                $this->moved?->forget($replaced);
                if ($rows !== []) {
                    $this->moved?->record($rows);
                }
                if ($topSha !== null) {
                    $this->top?->record($live['id'], 'redirect', $topSha);
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: the move of ' . $live['id'] . ' to its folder failed: ' . $e->getMessage());
            $errors = $this->putBackFolders($done, $plan);
            return [500, [
                'ok' => false,
                'reason' => 'folders-failed',
                'message' => $e->getMessage(),
                'recovered' => $errors === [],
                'errors' => $errors,
                'backups' => $backups,
            ]];
        }
        self::removeTree($plan['removedStore']);
        $stubPaths = array_map('strval', array_keys($record['stubs']));
        $leftAtRoot = array_map('strval', array_keys(array_filter($record['left'], static fn (array $row): bool => $row['sha256'] !== null)));
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'n' => $n,
            'edition' => $live['id'],
            'folder' => ['name' => $folder, 'url' => $this->editions->siteUrlOf(['folder' => $folder] + $live)],
            'top' => ['url' => $plan['rootUrl'], 'target' => $live['id']],
            'copied' => array_keys($record['copied']),
            'retired' => array_keys($record['retired']),
            'stubs' => ['count' => count($stubPaths), 'sample' => array_slice($stubPaths, 0, 20)],
            'backups' => $backups,
        ] + ($leftAtRoot === [] ? [] : ['leftAtRoot' => $leftAtRoot])];
    }

    /**
     * After a failed move to folders (editions.md §14.14): the root's pictures back from the folder
     * before the folder goes (it was made by the move), the page at the top and the pages put taken
     * off and those before put back, the live one's files back at the root byte for byte, the files
     * retired back, and its ledger as it was. Each file is moved back (no room needed on one file
     * system); one that cannot be does not stop the others, and those that could not be are tried
     * again once the folder is gone (the room it held: a disk that was full). The tables are written
     * only at the end: not touched. Returns what could not be put back.
     *
     * @return list<string>
     */
    private function putBackFolders(array $done, array $plan): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): bool {
            try {
                $do();
                return true;
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
                return false;
            }
        };
        // The files of $files (each one's SHA-256 by its path) moved back from $from to $to, where
        // nothing is there; one that fails does not stop the others. Returns why each not back is not.
        $back = function (string $from, string $to, array $files): array {
            $failed = [];
            foreach ($files as $path => $sha) {
                $path = (string) $path;
                $file = $to . '/' . $path;
                try {
                    if (!file_exists($file) && !is_link($file)) {
                        $this->move($from . '/' . $path, $file, $path);
                    }
                    if (!is_file($file) || hash_file('sha256', $file) !== $sha) {
                        throw new \RuntimeException('another file is there');
                    }
                } catch (\Throwable $e) {
                    $failed[$path] = $e->getMessage();
                }
            }
            return $failed;
        };
        $root = $this->siteDir;
        $dir = $root . '/' . $plan['folder'];
        // The pictures first: the folder has the only copy of those taken off the root.
        $notBack = $back($dir . '/media', $root . '/media', $done['rootMedia'] ?? []);
        foreach ($notBack as $name => $why) {
            $errors[] = 'the pictures back at the root: media/' . $name . ' is not back at the root (' . $why . ')';
        }
        $pictures = $notBack === [];
        if (isset($done['top']) && $this->top !== null) {
            $try('the page at the top', function () use ($done, $plan, $root): void {
                $index = $root . '/' . TopPage::PATH;
                if (is_file($index) && !is_link($index) && hash_file('sha256', $index) === $done['top']) {
                    StoppedPages::removeFile($root, TopPage::PATH);
                }
                $this->top->restore($plan['topBefore'], $root, [$done['top']]);
            });
        }
        if (($done['stubs'] ?? []) !== []) {
            $try('the pages put', function () use ($done, $root): void {
                foreach ($done['stubs'] as $path => $sha) {
                    if (is_file($root . '/' . $path) && hash_file('sha256', $root . '/' . $path) === $sha) {
                        $this->removeFile($root, (string) $path);
                    }
                }
            });
        }
        $removed = ($done['root'] ?? false) ? ($done['removed'] ?? []) : [];
        $retired = $done['retired'] ?? [];
        $removedNot = $back($plan['removedStore'], $root, $removed);
        if (($done['root'] ?? false) && $plan['movedBefore'] !== null) {
            $try('the pages put before', fn () => $this->moved->restore($plan['movedBefore'], $root));
        }
        $retiredNot = $back($plan['store'], $root, $retired);
        if ($done['folder'] ?? false) {
            $try("the live one's ledger", fn () => $this->setLedger($plan['a']['db'], $plan['ledger']));
            if ($pictures) {
                $try('the folder', fn () => self::removeTree($dir));
                // Room for those not put back (all WGE wrote in the folder, written again the next time).
                if ($removedNot !== [] || $retiredNot !== []) {
                    $removedNot = $back($plan['removedStore'], $root, array_intersect_key($removed, $removedNot));
                    $retiredNot = $back($plan['store'], $root, array_intersect_key($retired, $retiredNot));
                }
            } else {
                $errors[] = 'the folder ' . $plan['folder'] . '/ is left: the pictures are not all back at the root';
            }
        }
        foreach ($removedNot as $path => $why) {
            $errors[] = 'the live site: ' . $path . ' is not back at the root (' . $why . '); its bytes are kept in switch-removed/';
        }
        if (($done['removedStore'] ?? false) && $removedNot === []) {
            $try('the live site', fn () => self::removeTree($plan['removedStore']));
        }
        foreach ($retiredNot as $path => $why) {
            $errors[] = 'the files retired: ' . $path . ' is not back at the root (' . $why . '); its bytes are kept in switch-retired/';
        }
        if ($retired !== [] && $retiredNot === []) {
            $try('the files retired', fn () => self::removeTree($plan['store']));
        }
        return $errors;
    }

    /**
     * Takes the move to folders $last back (editions.md §14.4): the root's pictures back from the
     * folder, the pages put and the page at the top taken off, the live one written at the root again,
     * the files retired back, and what the move wrote and copied in the folder taken away (the folder
     * with it when nothing else is left). $dryRun only says what it would do. Under the caller's lock;
     * $beforeFiles as run()'s.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function undoFolders(array $last, bool $dryRun, ?\Closure $beforeFiles = null): array
    {
        $record = $last['record'];
        $folder = is_string($record['folder'] ?? null) ? $record['folder'] : $last['archive_path'];
        $live = $this->editions->find($last['from']);
        if ($live === null || $last['from'] !== $last['to'] || $live['state'] !== 'live' || $live['folder'] !== $folder || $folder !== $last['archive_path'] || !Editions::validFolder($folder)) {
            return [409, ['ok' => false, 'reason' => 'switch-changed', 'message' => 'エディションの状態が、フォルダへ移したときから変わっています']];
        }
        $a = ($this->open)($live);
        if (is_string($a)) {
            return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => $a]];
        }
        $root = $this->siteDir;
        $problems = [];
        if (Editions::isPrivate($live)) {
            $problems[] = ['reason' => 'edition-private', 'id' => $live['id'], 'message' => '「' . $live['label'] . '」は非公開です。取り消す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更してください'];
        }
        if (($renamed = $this->renamedInto($live, $folder)) !== null) {
            $problems[] = $renamed;
        }
        // A page a switch had put at the top, put back: never sending to a public folder renamed since (§9.8).
        array_push($problems, ...$this->replacedAway($record));
        $topRow = $this->top?->row();
        if ($this->top === null || $topRow === null || $topRow['id'] !== $live['id'] || !$this->top->isRecorded($root)) {
            $problems[] = ['reason' => 'top-changed', 'path' => TopPage::PATH, 'message' => 'サイトのトップの転送のページが、フォルダへ移したときから変わっています（WebGenEngine 以外で書き換えられたファイルは上書きしません）'];
        }
        // Where it is written back at the root: free, or WGE's (the pages put, the page at the top).
        $ledger = $this->ledger($a['db']);
        $blogPaths = $this->blogPaths($a['api'], $a['db']);
        foreach (array_merge(array_keys($ledger), $blogPaths) as $path) {
            $path = (string) $path;
            if ($path === TopPage::PATH && ($this->top?->isRecorded($root) ?? false)) {
                continue;
            }
            if ($this->occupied($path)) {
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'サイトのトップに、WebGenEngine 以外で置かれたファイルがあります'];
            }
        }
        $store = $this->editions->dataDir() . '/switch-retired/' . $last['n'];
        $retired = array_filter(is_array($record['retired'] ?? null) ? $record['retired'] : [], 'is_string');
        foreach (array_keys($retired) as $path) {
            $path = (string) $path;
            if (!is_file($store . '/' . $path)) {
                $problems[] = ['reason' => 'retired-missing', 'path' => $path, 'message' => 'フォルダへ移動したファイルの控え（switch-retired/' . $last['n'] . '/）がありません'];
            } elseif (!$this->linkFree($path)) {
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'フォルダへ移動したファイルの元の場所までの途中にリンクがあります'];
            } elseif (!isset($ledger[$path]) && $this->occupied($path)) {
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => 'フォルダへ移動したファイルの元の場所に、ほかのファイルがあります'];
            }
        }
        $stubs = $this->stubsOf($last);
        $report = [
            'ok' => true,
            'ready' => $problems === [],
            'switch' => ['n' => $last['n'], 'at' => $last['at'], 'from' => $last['from'], 'to' => $last['to'], 'archivePath' => $last['archive_path'], 'kind' => 'folders', 'folder' => $folder],
            'problems' => $problems,
            'postsBack' => [],
            'postsStay' => [],
            'stubs' => ['count' => count($stubs), 'sample' => array_slice($stubs, 0, 20)],
            'retired' => array_map('strval', array_keys($retired)),
        ];
        if ($dryRun) {
            return [200, $report];
        }
        if ($problems !== []) {
            return [409, ['ok' => false, 'reason' => 'not-ready'] + $report];
        }
        if ($beforeFiles !== null) {
            $beforeFiles();
        }
        return $this->undoFoldersNow($last, $live, $a, $folder, $ledger, $blogPaths, $store);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function undoFoldersNow(array $last, array $live, array $a, string $folder, array $ledger, array $blogPaths, string $store): array
    {
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $record = $last['record'];
        $backups = $this->backupBoth([$live['id'] => $a['backups']]);
        if (isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        $before = ['ledger' => $ledger, 'moved' => $this->moved?->snapshot($root), 'top' => $this->top?->snapshot($root)];
        $done = [];
        $left = [];
        $stubsRemoved = 0;
        $mine = [];
        try {
            // The pictures to the root first (checked byte for byte): the folder's go last.
            $done['rootMedia'] = $this->copyMedia($dir, $root);
            foreach ($done['rootMedia'] as $name) {
                if (hash_file('sha256', $root . '/media/' . $name) !== hash_file('sha256', $dir . '/media/' . $name)) {
                    throw new \RuntimeException('the picture ' . $name . ' was not copied whole');
                }
            }
            $this->failAt('media');

            // The pages the move put and the page at the top taken off (those changed by hand stay);
            // a page a switch had put at the top back where nothing is; the live one at the root.
            $done['root'] = true;
            foreach ($this->moved?->all() ?? [] as $path => $row) {
                if ($row['switch_n'] === $last['n']) {
                    $mine[] = (string) $path;
                    if ($this->isStubAt((string) $path)) {
                        $this->removeFile($root, (string) $path);
                        $stubsRemoved++;
                    }
                }
            }
            if ($this->top !== null && $this->top->isRecorded($root)) {
                StoppedPages::removeFile($root, TopPage::PATH);
            }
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
            $atRoot = ($this->open)(['folder' => null] + $live);
            if (is_string($atRoot)) {
                throw new \RuntimeException('cannot open ' . $live['id'] . ' at the root: ' . $atRoot);
            }
            // The rows of what the move left at the root (§14.14) back in its ledger, of those still as
            // they were (one changed since is the operator's now), so that the root's sitemap says them.
            $back = $a['db']->prepare('INSERT OR IGNORE INTO site_files (path, page) VALUES (?, ?)');
            foreach (is_array($record['left'] ?? null) ? $record['left'] : [] as $path => $row) {
                if (!is_string($path) || !is_array($row) || !is_string($row['page'] ?? null)) {
                    continue;
                }
                $file = $root . '/' . $path;
                $sha = $row['sha256'] ?? null;
                if (is_string($sha) ? is_file($file) && !is_link($file) && hash_file('sha256', $file) === $sha : !file_exists($file) && !is_link($file)) {
                    $back->execute([$path, $row['page']]);
                }
            }
            // Not pruneBlog: the root's blog/ is no more the live one's, what is left there is not WGE's
            // (the pages the move put are taken off above, their folders with them).
            self::rebuildWhole($atRoot['api'], 'at the root');
            foreach (array_filter(is_array($record['retired'] ?? null) ? $record['retired'] : [], 'is_string') as $path => $sha) {
                $this->keep($store . '/' . $path, $root . '/' . $path, (string) $path);
                $done['retiredBack'][(string) $path] = $sha;
            }
            $this->failAt('live');

            // The folder: what the move wrote and copied there, and the pictures now at the root.
            $done['archive'] = true;
            $this->removeFiles($dir, array_merge(array_keys($ledger), $blogPaths));
            foreach (is_array($record['copied'] ?? null) ? $record['copied'] : [] as $path => $sha) {
                if (is_string($path) && is_file($dir . '/' . $path) && hash_file('sha256', $dir . '/' . $path) === $sha) {
                    $this->removeFile($dir, $path);
                }
            }
            foreach ($this->mediaNames($dir) as $name) {
                if (is_file($root . '/media/' . $name) && hash_file('sha256', $root . '/media/' . $name) === hash_file('sha256', $dir . '/media/' . $name)) {
                    $this->removeFile($dir, 'media/' . $name);
                }
            }
            self::removeEmpty($dir);
            $left = $this->leftIn($dir);
            $this->failAt('archive');
            $this->failAt('ledger');
            $this->editions->recordFoldersUndo($last['n'], $live['id'], function () use ($mine): void {
                $this->moved?->forget($mine);
                $this->top?->forget();
            });
        } catch (\Throwable $e) {
            error_log('wge: taking the move to folders back failed: ' . $e->getMessage());
            $errors = $this->putForwardFolders($done, $last, $live, $a, $folder, $before, $blogPaths, $store);
            return [500, ['ok' => false, 'reason' => 'undo-failed', 'message' => $e->getMessage(), 'recovered' => $errors === [], 'errors' => $errors, 'backups' => $backups]];
        }
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'live' => $live['id'],
            'folder' => $folder,
            'postsBack' => [],
            'stubsRemoved' => $stubsRemoved,
            'retiredBack' => array_map('strval', array_keys($done['retiredBack'] ?? [])),
            'backups' => $backups,
        ] + ($left === [] ? [] : ['leftInFolder' => $left])];
    }

    /**
     * After a failed undo of the move to folders: everything as the move had left it. The folder is
     * written again first (its pictures from the root), so the pictures copied to the root go only
     * where the folder has them.
     *
     * @return list<string>
     */
    private function putForwardFolders(array $done, array $last, array $live, array $a, string $folder, array $before, array $blogPaths, string $store): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): bool {
            try {
                $do();
                return true;
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
                return false;
            }
        };
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $folderBack = true;
        $folderAgain = null;
        if ($done['archive'] ?? false) {
            $writeFolder = function () use ($a, $live, $folder, $before, $last, $root, $dir, $store): void {
                $this->copyMedia($root, $dir);
                foreach (array_keys(is_array($last['record']['copied'] ?? null) ? $last['record']['copied'] : []) as $path) {
                    if (!is_string($path) || file_exists($dir . '/' . $path)) {
                        continue;
                    }
                    if (is_file($root . '/' . $path)) {
                        $this->copyTree($root . '/' . $path, $dir . '/' . $path, $path);
                    } elseif (is_file($store . '/' . $path)) {
                        $this->keep($store . '/' . $path, $dir . '/' . $path, $path);
                    }
                }
                $this->setLedger($a['db'], $before['ledger']);
                $there = ($this->open)(['folder' => $folder] + $live);
                if (is_string($there)) {
                    throw new \RuntimeException($there);
                }
                $there['api']->rebuildSite();
            };
            try {
                $writeFolder();
            } catch (\Throwable $e) {
                // Tried again once the root's files are off it (the room they held: a disk that was full).
                error_log('wge: the folder ' . $folder . '/ not written again, to be tried again: ' . $e->getMessage());
                $folderBack = false;
                $folderAgain = $writeFolder;
            }
        }
        if ($done['root'] ?? false) {
            $try('the root', function () use ($a, $before, $blogPaths, $root, $last): void {
                // What the live one wrote at the root goes (the paths were free or WGE's, §14.14), but
                // what the move left there (its rows put back in the ledger above): it stays.
                $left = array_map('strval', array_keys(is_array($last['record']['left'] ?? null) ? $last['record']['left'] : []));
                $this->removeFiles($root, array_diff(array_unique(array_merge(array_map('strval', array_keys($this->ledger($a['db']))), array_map('strval', array_keys($before['ledger'])), $blogPaths)), $left));
                $this->setLedger($a['db'], $before['ledger']);
            });
            if (($done['retiredBack'] ?? []) !== []) {
                $try('the files retired', function () use ($done, $root): void {
                    foreach ($done['retiredBack'] as $path => $sha) {
                        if (is_file($root . '/' . $path) && hash_file('sha256', $root . '/' . $path) === $sha) {
                            $this->removeFile($root, (string) $path);
                        }
                    }
                });
            }
            if ($before['moved'] !== null) {
                $try('the pages put', function () use ($before, $root): void {
                    foreach ($this->moved->all() as $path => $row) {
                        if (!isset($before['moved']['rows'][$path]) && $this->isStubAt((string) $path)) {
                            $this->removeFile($root, (string) $path);
                        }
                    }
                    $this->moved->restore($before['moved'], $root);
                });
            }
            if ($before['top'] !== null) {
                $try('the page at the top', fn () => $this->top->restore($before['top'], $root));
            }
        }
        if ($folderAgain !== null) {
            $folderBack = $try('the folder', function () use ($folderAgain, $a, $before): void {
                $folderAgain();
                $this->setLedger($a['db'], $before['ledger']);
            });
        }
        // The pictures copied to the root go, where the folder has them byte for byte.
        if ($folderBack && ($done['rootMedia'] ?? []) !== []) {
            $try('the pictures copied to the root', function () use ($done, $root, $dir): void {
                foreach ($done['rootMedia'] as $name) {
                    if (is_file($dir . '/media/' . $name) && is_file($root . '/media/' . $name) && hash_file('sha256', $dir . '/media/' . $name) === hash_file('sha256', $root . '/media/' . $name)) {
                        $this->removeFile($root, 'media/' . $name);
                    }
                }
            });
        }
        return $errors;
    }

    // ------------------------------------------------------------ switching between folders (editions.md §14.7)

    /**
     * What a switch to $to would do while the live one $from is in its own folder (editions.md §14.7),
     * changing nothing: $to written live in a folder of its own ($input['folder']), $from left past in
     * its folder as it is (its files neither moved nor written again), no post moved (each edition has
     * its own blog): only the prepared one's posts are chosen one by one. The root's way's archivePath,
     * copy, retire and stubs are not for it (422 folder-switch).
     *
     * @return array{0: int, 1: array{report: array<string, mixed>}&array<string, mixed>}
     */
    private function folderPlan(array $from, array $to, array $input): array
    {
        $fail = static fn (int $status, string $reason, string $message = ''): array => [$status, ['report' => ['ok' => false, 'ready' => false, 'reason' => $reason] + ($message === '' ? [] : ['message' => $message])]];
        // Their defaults (none, an empty list, pages put) are no choice of the root's way (§14.14).
        $archive = $input['archivePath'] ?? null;
        if (($archive !== null && $archive !== '') || ($input['copy'] ?? []) !== [] || ($input['retire'] ?? []) !== [] || ($input['stubs'] ?? true) !== true) {
            return $fail(422, 'folder-switch', '公開中のエディションはフォルダにあります。この切り替えでは archivePath・copy・retire・stubs は使いません（今の公開中のエディションのフォルダは、そのまま残ります）');
        }
        $lists = [];
        foreach (['keepPosts', 'dropPosts'] as $key) {
            $value = $input[$key] ?? [];
            if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn (mixed $v): bool => !is_string($v)) !== []) {
                return $fail(400, 'bad-request', $key . ' は文字列の並びです');
            }
            $lists[$key] = array_values(array_unique($value));
        }
        $folder = $input['folder'] ?? null;
        if ($folder !== null && !is_string($folder)) {
            return $fail(400, 'bad-request', 'folder は文字列です');
        }
        $folder = $folder === '' ? null : $folder;
        $problems = [];
        if ($folder === null) {
            $problems[] = ['reason' => 'folder-needed', 'message' => '公開中のエディションはフォルダにあります。切り替えには、公開するフォルダ名（folder）が要ります'];
        }
        if ($to['state'] !== 'preparing') {
            $problems[] = ['reason' => 'not-preparing', 'message' => '公開に切り替えられるのは準備中のエディションだけです'];
        }
        $a = ($this->open)($from);
        $b = ($this->open)($to);
        if (is_string($a) || is_string($b)) {
            $problems[] = ['reason' => 'edition-unserved', 'message' => is_string($a) ? 'edition ' . $from['id'] . ': ' . $a : 'edition ' . $to['id'] . ': ' . $b];
            return [200, ['report' => ['ok' => true, 'ready' => false, 'kind' => 'folder-switch', 'from' => $from['id'], 'to' => $to['id'], 'problems' => $problems]]];
        }
        if (!$a['api']->isSite() || !$b['api']->isSite()) {
            $problems[] = ['reason' => 'not-a-site', 'message' => '公開を切り替えられるのは、サイト名を設定したサイトどうしだけです'];
        }
        // Its folder: of the right form, and free (§14.2).
        $folderOk = $folder !== null && Editions::validFolder($folder);
        if ($folder !== null && !$folderOk) {
            $problems[] = ['reason' => 'folder-name', 'message' => 'フォルダ名は、英小文字・数字・ハイフンの名前 1 つにしてください（例: 2027。端にハイフンは使えません）。media・blog と xn-- で始まる名前は使えません'];
        } elseif ($folderOk) {
            $by = $this->editions->folderTaken($folder, $to['id']);
            if ($by !== null || !$this->linkFree($folder)) {
                $problems[] = ['reason' => 'folder-taken', 'by' => $by ?? 'root', 'message' => match ($by) {
                    'edition' => $folder . '/ はほかのエディションが使っています',
                    'stub' => $folder . '/ は、サイトのトップに置いた案内ページの場所に使われています',
                    default => $folder . '/ と同じ名前のファイルかフォルダが、サイトのトップにすでにあります',
                }];
            } elseif (($hostProblem = $this->folderHostProblem($folder)) !== null) {
                $problems[] = $hostProblem;
            } elseif (($page = $this->pageTaken($folder, $to['id'], [])) !== null) {
                // Its own pages in its folder are its own (written one folder down): only the others'.
                $problems[] = self::pageTakenProblem($folder, $page);
            }
        }
        // Its pages never take another edition's folder's name (written in its folder, they would be
        // shadowed by the links to that edition).
        $bLedger = $this->ledger($b['db']);
        $firsts = $this->editions->archiveFirsts($to['id']);
        foreach (array_keys($bLedger) as $path) {
            if (in_array(explode('/', (string) $path)[0], $firsts, true)) {
                $problems[] = ['reason' => 'path-reserved', 'path' => (string) $path, 'message' => '新しく公開するページの場所が、ほかのエディションのフォルダと重なります'];
            }
        }

        // The prepared one's posts, chosen one by one as a switch has them (§9.1); none moves.
        $bPosts = $b['api']->postIds();
        $bDeleted = $this->deletedIds($b['db']);
        $keep = $lists['keepPosts'];
        $drop = $lists['dropPosts'];
        foreach (array_merge($keep, $drop) as $post) {
            if (!in_array($post, $bPosts, true)) {
                $problems[] = ['reason' => 'post-unknown', 'id' => $post, 'message' => '準備中のエディションにその記事はありません'];
            }
        }
        foreach (array_intersect($keep, $drop) as $post) {
            $problems[] = ['reason' => 'post-decision', 'id' => $post, 'message' => '残す記事と削除する記事の両方に指定されています'];
        }
        $undecided = [];
        foreach ($bPosts as $post) {
            if (!in_array($post, $bDeleted, true) && !in_array($post, $keep, true) && !in_array($post, $drop, true)) {
                $undecided[] = $post;
            }
        }
        if ($undecided !== []) {
            $problems[] = ['reason' => 'post-decision', 'ids' => $undecided, 'message' => '準備中のエディションの記事を、1 件ずつ残す（keepPosts）か削除する（dropPosts）か選んでください'];
        }
        $dropped = array_values(array_unique(array_merge(array_intersect($drop, $bPosts), array_values(array_diff(array_intersect($bDeleted, $bPosts), $keep)))));

        // The page at the site's top: sent on to the new live one, where it is as it was put (§14.6).
        $live = ['folder' => $folderOk ? $folder : null, 'visibility_set' => null] + Editions::placed($to, 'live');
        $topRow = $this->top?->row();
        $topNow = null;
        if ($topRow !== null) {
            $target = $this->editions->find($topRow['id']);
            $topNow = ['id' => $topRow['id'], 'url' => $target === null || Editions::isPrivate($target) ? null : $this->editions->siteUrlOf($target)];
        }
        $notes = [];
        if ($topRow !== null && $this->top?->state($this->siteDir) === 'missing') {
            // Taken away by hand: nothing to write over, and "転送先を変更" puts it again (§14.14).
            $notes[] = 'サイトのトップの index.html がありません。切り替えてもトップの転送のページは置きません（「転送先を変更」で置き直せます）';
        } elseif ($this->top !== null && !$this->top->mayRewrite($this->siteDir)) {
            $notes[] = 'トップの転送は書き換えられています。切り替えてもトップの転送先は変わりません';
        } elseif ($topRow !== null && $topRow['kind'] === 'stopped') {
            $notes[] = 'サイトのトップは今、停止中の表示です。切り替えると「' . $to['label'] . '」へ転送します';
        } elseif ($topRow !== null && $topRow['id'] !== $from['id']) {
            $notes[] = 'サイトのトップは今「' . ($target['label'] ?? $topRow['id']) . '」へ転送しています。切り替えると、転送先を「' . $to['label'] . '」に変更します';
        }
        $report = [
            'ok' => true,
            'ready' => $problems === [],
            'kind' => 'folder-switch',
            'from' => Editions::said($from),
            'to' => Editions::said($to),
            'folder' => ['name' => $folder, 'url' => $folderOk ? $this->editions->siteUrlOf($live) : null],
            'top' => ['now' => $topNow, 'after' => ['id' => $to['id'], 'url' => $folderOk ? $this->editions->siteUrlOf($live) : null]],
            'problems' => $problems,
            'posts' => ['move' => [], 'prepared' => $this->postRows($b['db'], $bPosts, $keep, $dropped)],
            'pending' => ['from' => $this->pending($a['db']), 'to' => $this->pending($b['db'])],
            'files' => ['live' => count($this->ledger($a['db'])), 'prepared' => count($bLedger)],
            'notes' => $notes,
        ];
        // How each is shown (§5.1): the live one keeps its way as a past one, where it is; the new one is made public.
        $fromNow = Editions::visibilityOf($from);
        $toNow = Editions::visibilityOf($to);
        if ($fromNow !== Editions::DEFAULT_VISIBILITY['live'] || $toNow !== Editions::DEFAULT_VISIBILITY['preparing']) {
            $seen = [];
            if ($fromNow === 'private') {
                $seen[] = '現在のサイト「' . $from['label'] . '」は非公開（公開の停止）のまま過去のエディションになります（' . $from['folder'] . '/ は表示されないままです）';
            } elseif ($fromNow === 'noindex') {
                $seen[] = '現在のサイト「' . $from['label'] . '」は、公開範囲が「検索エンジンに表示しない」のまま過去のエディションになります';
            }
            if ($toNow !== 'public') {
                $seen[] = '「' . $to['label'] . '」は切り替えで公開になります（準備中のときの公開範囲は解除されます。切り替えを取り消すと元に戻ります）';
            }
            $report['visibility'] = ['from' => ['now' => $fromNow, 'after' => $fromNow], 'to' => ['now' => $toNow, 'after' => 'public'], 'notes' => $seen];
        }
        return [200, ['report' => $report, 'kind' => 'folder-switch', 'from' => $from, 'to' => $to, 'a' => $a, 'b' => $b, 'folder' => $folder, 'live' => $live, 'kept' => array_values(array_intersect($keep, $bPosts)), 'dropped' => $dropped]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function folderSwitchNow(array $plan): array
    {
        ['from' => $from, 'to' => $to, 'a' => $a, 'b' => $b, 'folder' => $folder, 'live' => $live] = $plan;
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $previewDir = $b['siteDir'];
        // As they are under the lock: a failure puts them back (writing it in its folder changes its ledger).
        $plan['ledger'] = $this->ledger($b['db']);
        $plan['topBefore'] = $this->top?->snapshot($root);
        $n = $this->editions->nextSwitch();

        // 1. A backup of both, before anything changes (as an admin's).
        $backups = $this->backupBoth([$from['id'] => $a['backups'], $to['id'] => $b['backups']]);
        if (isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        $topBefore = $plan['topBefore'];
        $record = ['moved' => [], 'kept' => $plan['kept'], 'dropped' => $plan['dropped'], 'removed' => [], 'copied' => [], 'retired' => [], 'stubs' => [], 'stubsReplaced' => [], 'backups' => $backups,
            'top' => $topBefore !== null && $topBefore['row'] !== null ? ['row' => $topBefore['row'], 'html' => $topBefore['bytes']] : null];
        // The ways the two were shown before (§5.1), for its undo: the one made live is made public.
        if ($to['visibility_set'] !== null) {
            $record['visibilityTo'] = $to['visibility_set'];
        }
        if ($from['visibility_set'] !== null) {
            $record['visibilityFrom'] = $from['visibility_set'];
        }
        $done = [];
        try {
            // 2. The prepared posts not kept, deleted as "削除" does (a switch's own way, §9.1).
            $done['dropped'] = $this->dropPosts($b['db'], $plan['dropped'], []);
            $record['removed'] = $done['dropped']['removed'];
            $this->failAt('posts');

            // 3. The new live one in its own folder: its pictures from where it was prepared (its data's
            // private-site/ when private), then every page, its blog, its sitemap and feed.
            $done['folder'] = true;
            $this->copyMedia($previewDir, $dir);
            $there = ($this->open)($live);
            if (is_string($there)) {
                throw new \RuntimeException('cannot open ' . $to['id'] . ' as the live edition in its folder: ' . $there);
            }
            self::rebuildWhole($there['api'], 'in ' . $folder . '/');
            $this->failAt('live');

            // 4. Its files taken off the place it was prepared in (its pictures stay: copies, never moved).
            $done['preview'] = true;
            $this->removeFiles($previewDir, array_keys($plan['ledger']));
            self::removeTree($previewDir . '/blog');
            $this->failAt('preview');

            // 5. The page at the top sent on to it, where it is as it was put (§14.6).
            if ($this->top !== null && $this->top->mayRewrite($root)) {
                $done['top'] = $this->top->put($root, $this->topBytes($live, 'redirect'));
            }
            $this->failAt('root');

            // 6. The states, its folder, the page at the top and the record, in one transaction. The
            // live one's files are not touched: past, it stays in its folder as it is.
            $this->failAt('ledger');
            $topSha = $done['top'] ?? null;
            $this->editions->recordFolderSwitch($from['id'], $to['id'], (string) $from['folder'], $folder, $record, $n, function () use ($topSha, $to): void {
                if ($topSha !== null) {
                    $this->top?->record($to['id'], 'redirect', $topSha);
                }
                if ($to['visibility_set'] !== null) {
                    $this->editions->setVisibility($to['id'], null);
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: the switch to ' . $to['id'] . ' in its folder failed: ' . $e->getMessage());
            $errors = $this->putBackFolderSwitch($done, $plan);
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
        $top = $this->top?->said($this->editions, $root);
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'n' => $n,
            'kind' => 'folder-switch',
            'from' => $from['id'],
            'to' => $to['id'],
            'folder' => ['name' => $folder, 'url' => $this->editions->siteUrlOf($live)],
            'moved' => [],
            'kept' => $plan['kept'],
            'dropped' => $plan['dropped'],
            'removed' => $record['removed'],
            'backups' => $backups,
        ] + ($top === null ? [] : ['top' => $top]) + ($left === [] ? [] : ['leftInPreview' => $left])];
    }

    /**
     * After a failed switch between folders: the prepared posts' marks taken off, the page at the top
     * as it was, the prepared one's ledger as it was (and its place written again when its files were
     * taken off there), and the new folder taken away (the switch made it). The tables are written
     * only at the end: not touched. Returns what could not be put back.
     *
     * @return list<string>
     */
    private function putBackFolderSwitch(array $done, array $plan): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): void {
            try {
                $do();
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
            }
        };
        ['to' => $to, 'b' => $b] = $plan;
        $root = $this->siteDir;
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
        if (isset($done['top']) && $this->top !== null) {
            $try('the page at the top', fn () => $this->top->restore($plan['topBefore'], $root, [$done['top']]));
        }
        if ($done['folder'] ?? false) {
            $prepare = function () use ($to, $b, $plan, $done): void {
                $this->setLedger($b['db'], $plan['ledger']);
                if ($done['preview'] ?? false) {
                    $prepared = ($this->open)($to);
                    if (is_string($prepared)) {
                        throw new \RuntimeException($prepared);
                    }
                    $prepared['api']->rebuildSite();
                    $this->pruneBlog($prepared['siteDir'], $prepared['api'], $prepared['db']);
                }
            };
            $again = false;
            try {
                $prepare();
            } catch (\Throwable $e) {
                // Tried again once the new folder is gone (the room it held: a disk that was full).
                error_log('wge: ' . $to['id'] . ' not prepared again, to be tried again: ' . $e->getMessage());
                $again = true;
            }
            $try('the new folder', fn () => self::removeTree($root . '/' . $plan['folder']));
            if ($again) {
                $try('the prepared one', $prepare);
            }
        }
        return $errors;
    }

    /**
     * Takes the switch between folders $last back (editions.md §14.7): the one made live prepared
     * again where it was (its pictures copied there first, from its folder), the page at the top sent
     * back where it sent before (only while it sends to the one made live, as it was put; to the words
     * of a stopped site when that one is private now), its folder taken away, the states back. No post
     * moves; those deleted at the switch stay deleted. The one that was live is not touched: its folder
     * is as it is, and so is how it is shown. $dryRun only says what it would do. Under the caller's lock;
     * $beforeFiles as run()'s.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function undoFolderSwitch(array $last, bool $dryRun, ?\Closure $beforeFiles = null): array
    {
        $record = $last['record'];
        $folder = $record['folder'] ?? null;
        $from = $this->editions->find($last['from']);
        $to = $this->editions->find($last['to']);
        if ($from === null || $to === null || !is_string($folder) || !Editions::validFolder($folder)
            || $from['state'] !== 'past' || $from['archive_path'] !== $last['archive_path'] || $from['folder'] !== $last['archive_path']
            || $to['state'] !== 'live' || $to['folder'] !== $folder) {
            return [409, ['ok' => false, 'reason' => 'switch-changed', 'message' => 'エディションの状態が、切り替えたときから変わっています']];
        }
        $a = ($this->open)($from);
        $b = ($this->open)($to);
        if (is_string($a) || is_string($b)) {
            return [409, ['ok' => false, 'reason' => 'edition-unserved', 'message' => is_string($a) ? $a : $b]];
        }
        $root = $this->siteDir;
        $problems = [];
        // A private one made live is in its data, not in its folder (§5.1): shown again first.
        if (Editions::isPrivate($to)) {
            $problems[] = ['reason' => 'edition-private', 'id' => $to['id'], 'message' => '「' . $to['label'] . '」は非公開です。取り消す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更してください'];
        }
        if (($renamed = $this->renamedInto($to, $folder)) !== null) {
            $problems[] = $renamed;
        }
        // The page at the top sent back only as it was put: one changed by hand is never written over.
        $topRow = $this->top?->row();
        if ($topRow !== null && $topRow['id'] === $to['id'] && !$this->top->isRecorded($root)) {
            $problems[] = ['reason' => 'top-changed', 'path' => TopPage::PATH, 'message' => 'サイトのトップの転送のページが、切り替えたときから変わっています（WebGenEngine 以外で書き換えられたファイルは上書きしません）'];
        }
        // Where it is prepared again: free (what the switch took off there is not there).
        $prepared = ['folder' => null, 'visibility_set' => is_string($record['visibilityTo'] ?? null) ? $record['visibilityTo'] : null] + Editions::placed($to, 'preparing');
        $previewDir = $this->editions->siteDirOf($prepared);
        $ledger = $this->ledger($b['db']);
        $blogPaths = $this->blogPaths($b['api'], $b['db']);
        foreach (array_unique(array_merge(array_map('strval', array_keys($ledger)), $blogPaths)) as $path) {
            if (self::occupiedIn($previewDir, $path)) {
                $problems[] = ['reason' => 'path-occupied', 'path' => $path, 'message' => '準備中に戻す場所に、WebGenEngine 以外で置かれたファイルがあります'];
            }
        }
        $report = [
            'ok' => true,
            'ready' => $problems === [],
            'switch' => ['n' => $last['n'], 'at' => $last['at'], 'from' => $last['from'], 'to' => $last['to'], 'archivePath' => $last['archive_path'], 'kind' => 'folder-switch', 'folder' => $folder],
            'problems' => $problems,
            'postsBack' => [],
            'postsStay' => array_values(array_intersect(array_filter($record['kept'] ?? [], 'is_string'), $b['api']->postIds())),
            'stubs' => ['count' => 0, 'sample' => []],
            'retired' => [],
        ];
        if ($dryRun) {
            return [200, $report];
        }
        if ($problems !== []) {
            return [409, ['ok' => false, 'reason' => 'not-ready'] + $report];
        }
        if ($beforeFiles !== null) {
            $beforeFiles();
        }
        return $this->undoFolderSwitchNow($last, $from, $to, $a, $b, $folder, $prepared, $previewDir, $ledger, $blogPaths);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function undoFolderSwitchNow(array $last, array $from, array $to, array $a, array $b, string $folder, array $prepared, string $previewDir, array $ledger, array $blogPaths): array
    {
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $record = $last['record'];
        $backups = $this->backupBoth([$to['id'] => $b['backups'], $from['id'] => $a['backups']]);
        if (isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        $before = ['ledger' => $ledger, 'top' => $this->top?->snapshot($root)];
        $done = [];
        $left = [];
        try {
            // 1. Its pictures to where it is prepared (checked byte for byte): its folder has the only
            // copy of those put in after the switch.
            $done['media'] = $this->copyMedia($dir, $previewDir);
            foreach ($done['media'] as $name) {
                if (hash_file('sha256', $previewDir . '/media/' . $name) !== hash_file('sha256', $dir . '/media/' . $name)) {
                    throw new \RuntimeException('the picture ' . $name . ' was not copied whole');
                }
            }
            $this->failAt('media');

            // 2. Written again where it was prepared, shown as it was before the switch (§5.1).
            $done['preview'] = true;
            $p = ($this->open)($prepared);
            if (is_string($p)) {
                throw new \RuntimeException('cannot open ' . $to['id'] . ' as prepared: ' . $p);
            }
            self::rebuildWhole($p['api'], 'where it is prepared');
            $this->pruneBlog($previewDir, $p['api'], $p['db']);
            $done['previewLedger'] = $this->ledger($b['db']);
            $this->failAt('preview');

            // 3. The page at the top, while it sends to the one made live as it was put: sent back where
            // it sent before (the one that was live when that one is no longer in a folder), from that
            // one's settings as they are now; the words of a stopped site when it is private now.
            $topRow = $this->top?->row();
            if ($topRow !== null && $topRow['id'] === $to['id'] && $this->top->mayRewrite($root)) {
                $was = is_array($record['top']['row'] ?? null) && is_string($record['top']['row']['id'] ?? null) ? $this->editions->find($record['top']['row']['id']) : null;
                $target = $was !== null && $was['folder'] !== null && $was['id'] !== $to['id'] ? $was : $from;
                $kind = Editions::isPrivate($target) ? 'stopped' : 'redirect';
                $done['top'] = ['id' => $target['id'], 'kind' => $kind, 'sha' => $this->top->put($root, $this->topBytes($target, $kind))];
            }
            $this->failAt('root');

            // 4. Its folder (the switch made it): what it wrote there, and the pictures now where it is
            // prepared; the folder with them when nothing else is left.
            $done['folder'] = true;
            $this->removeFiles($dir, array_merge(array_keys($ledger), $blogPaths));
            foreach ($this->mediaNames($dir) as $name) {
                if (is_file($previewDir . '/media/' . $name) && hash_file('sha256', $previewDir . '/media/' . $name) === hash_file('sha256', $dir . '/media/' . $name)) {
                    $this->removeFile($dir, 'media/' . $name);
                }
            }
            self::removeEmpty($dir);
            $left = $this->leftIn($dir);
            $this->failAt('archive');

            // 5. The states, its folder's row and the page at the top, in one transaction.
            $this->failAt('ledger');
            $topDone = $done['top'] ?? null;
            $this->editions->recordFolderSwitchUndo($last['n'], $from['id'], $to['id'], $prepared['visibility_set'], function () use ($topDone): void {
                if ($topDone !== null) {
                    $this->top?->record($topDone['id'], $topDone['kind'], $topDone['sha']);
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: taking the switch between folders back failed: ' . $e->getMessage());
            $errors = $this->putForwardFolderSwitch($done, $to, $b, $folder, $previewDir, $before);
            return [500, ['ok' => false, 'reason' => 'undo-failed', 'message' => $e->getMessage(), 'recovered' => $errors === [], 'errors' => $errors, 'backups' => $backups]];
        }
        return [200, [
            'ok' => true,
            'editions' => $this->editions->described(),
            'live' => $from['id'],
            'prepared' => $to['id'],
            'folder' => $folder,
            'postsBack' => [],
            'stubsRemoved' => 0,
            'retiredBack' => [],
            'backups' => $backups,
        ] + ($left === [] ? [] : ['leftInFolder' => $left])];
    }

    /**
     * After a failed undo of a switch between folders: everything as the switch had left it. The
     * folder is written again first (its pictures from where they were copied), so the pictures
     * copied there go only where the folder has them.
     *
     * @return list<string>
     */
    private function putForwardFolderSwitch(array $done, array $to, array $b, string $folder, string $previewDir, array $before): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): bool {
            try {
                $do();
                return true;
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
                return false;
            }
        };
        $root = $this->siteDir;
        $dir = $root . '/' . $folder;
        $folderBack = true;
        if ($done['preview'] ?? false) {
            $try('the prepared place', function () use ($done, $b, $previewDir, $before): void {
                $written = $done['previewLedger'] ?? array_merge($this->ledger($b['db']), $before['ledger']);
                $this->removeFiles($previewDir, array_keys($written));
                self::removeTree($previewDir . '/blog');
                $this->setLedger($b['db'], $before['ledger']);
            });
        }
        if ($done['folder'] ?? false) {
            $folderBack = $try('the folder', function () use ($to, $b, $dir, $previewDir, $before): void {
                $this->copyMedia($previewDir, $dir);
                $this->setLedger($b['db'], $before['ledger']);
                $there = ($this->open)($to);
                if (is_string($there)) {
                    throw new \RuntimeException($there);
                }
                $there['api']->rebuildSite();
            });
        }
        if (isset($done['top']) && $before['top'] !== null) {
            $try('the page at the top', fn () => $this->top->restore($before['top'], $root, [$done['top']['sha']]));
        }
        // The pictures copied to where it is prepared go, where the folder has them byte for byte.
        if ($folderBack && ($done['media'] ?? []) !== []) {
            $try('the pictures copied', function () use ($done, $dir, $previewDir): void {
                foreach ($done['media'] as $name) {
                    if (is_file($dir . '/media/' . $name) && is_file($previewDir . '/media/' . $name) && hash_file('sha256', $dir . '/media/' . $name) === hash_file('sha256', $previewDir . '/media/' . $name)) {
                        $this->removeFile($previewDir, 'media/' . $name);
                    }
                }
            });
        }
        return $errors;
    }

    /**
     * The page at the site's top for the edition $row, kept in its own folder, as $kind says (§14.6):
     * from its settings as they are now (its folder's name alone without the environment).
     */
    private function topBytes(array $row, string $kind): string
    {
        if ($this->env !== null) {
            return TopPage::pageOf($this->editions, $this->env, $row, $kind);
        }
        $folder = (string) $this->editions->folderOf($row);
        return TopPage::pageFor($kind, $folder, null, Editions::visibilityOf($row) === 'public', $this->editions->hostUrlOf($folder));
    }

    /** Whether something is at $path in $dir (a file, or a file where one of its folders goes). */
    private static function occupiedIn(string $dir, string $path): bool
    {
        if (file_exists($dir . '/' . $path) || is_link($dir . '/' . $path)) {
            return true;
        }
        for ($sub = dirname($path); $sub !== '.' && $sub !== ''; $sub = dirname($sub)) {
            if (file_exists($dir . '/' . $sub) && !is_dir($dir . '/' . $sub)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------ where the site's top sends (editions.md §14.6)

    /**
     * POST /api/editions/top and --edition-top <id> (editions.md §14.6): the page at the site's top
     * made to send the reader on to the edition $input['id'], one kept in its own folder and not
     * private (a past one too). Under the server's lock, exclusive (as a switch): 200 with changed
     * (false when it already sends there), 409 not-folders (the live one is at the root), top-target
     * (not such an edition), top-changed (the page at the top was changed by hand: never written
     * over) or busy, 404 for an edition that is not there, 500 when it failed (the page as it was).
     * Where nothing is at the root's index.html (taken away by hand), the page is put again. $key: what
     * the screen was given with the edition chosen (edition-rename.md §3.4), checked under the lock;
     * null (a front, the command line, --rebuild): as before.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function changeTop(mixed $input, ?string $key = null): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input)) || !Editions::validId($input['id'] ?? null)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'id はエディションの ID です']];
        }
        $id = (string) $input['id'];
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
        }
        try {
            $root = $this->siteDir;
            $live = $this->editions->live();
            if ($this->top === null || $this->env === null || $live === null || $live['folder'] === null) {
                return [409, ['ok' => false, 'reason' => 'not-folders', 'message' => 'サイトのトップの転送先を選べるのは、公開中のエディションをフォルダに移したあとだけです']];
            }
            $target = $this->editions->find($id);
            if ($target === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            // Chosen on a screen opened for another edition with that id (edition-rename.md §3.4, $key).
            if (Editions::changed($key, $target)) {
                return Editions::changedRefusal();
            }
            if ($target['folder'] === null || Editions::isPrivate($target)) {
                return [409, ['ok' => false, 'reason' => 'top-target', 'message' => '転送先にできるのは、フォルダにある、公開範囲が非公開でないエディションだけです']];
            }
            // Another file there (the operator's, or one changed by hand) is never written over.
            $index = $root . '/' . TopPage::PATH;
            $state = $this->top->isRecorded($root) ? 'ok' : (file_exists($index) || is_link($index) ? 'changed' : 'missing');
            if ($state === 'changed') {
                return [409, ['ok' => false, 'reason' => 'top-changed', 'path' => TopPage::PATH, 'message' => 'サイトのトップの index.html が、WebGenEngine 以外で書き換えられています（上書きしないため、転送先を変更できません）']];
            }
            $row = $this->top->row();
            // The same one, as it was put: written again only where it sends elsewhere than the
            // server says now (each edition's address changed since, §14.11.1 6); never for its words
            // alone (a name changed, settings not read for a moment), as before.
            if ($state === 'ok' && $row !== null && $row['id'] === $id && $row['kind'] === 'redirect'
                && TopPage::sendsTo((string) file_get_contents($index)) === TopPage::destination((string) $this->editions->folderOf($target), $this->editions->hostUrlOf((string) $this->editions->folderOf($target)))) {
                return [200, ['ok' => true, 'changed' => false, 'top' => $this->top->said($this->editions, $root)]];
            }
            $before = $this->top->snapshot($root);
            $wrote = null;
            try {
                $bytes = TopPage::pageOf($this->editions, $this->env, $target, 'redirect');
                $wrote = hash('sha256', $bytes);
                $this->top->put($root, $bytes);
                $this->top->record($id, 'redirect', $wrote);
            } catch (\Throwable $e) {
                error_log('wge: the page at the site\'s top could not be made to send to ' . $id . ': ' . $e->getMessage());
                $errors = [];
                try {
                    $this->top->restore($before, $root, $wrote === null ? [] : [$wrote]);
                } catch (\Throwable $back) {
                    $errors[] = $back->getMessage();
                }
                return [500, ['ok' => false, 'reason' => 'storage', 'message' => $e->getMessage(), 'restored' => $errors === [], 'errors' => $errors]];
            }
            return [200, ['ok' => true, 'changed' => true, 'top' => $this->top->said($this->editions, $root)]];
        } finally {
            $this->editions->unlock($lock);
        }
    }

    // ------------------------------------------------------------ renaming a public folder (edition-rename.md §4)

    /**
     * What renaming the public folder of $row to $to would do, changing nothing (edition-rename.md §4.1,
     * §4.3): [status, plan], plan['report'] said as the rename's look says it (folder). Its public folder:
     * its own (edition_folders; a past one's archive path is the same), else a past one's archive path
     * at the root's way; none (422 folder-none) for the live one at the root and one being prepared.
     * $to's form as the switch's (validFolder, validArchivePath), and free: no other edition's first
     * folder, nothing at the site's root, no first folder of a page put there (shown or kept apart) nor
     * of an old folder still sending on (but its own old folder: back to it, its own pages put there go),
     * no page of another edition there, no link on the way (to it, nor to the folder it leaves), and its
     * address of its own not another's (WGE_EDITION_URL). One private moves no file: its names only.
     *
     * @return array{0: int, 1: array{report: array<string, mixed>}&array<string, mixed>}
     */
    public function renameFolderPlan(array $row, string $to, bool $redirect): array
    {
        $own = is_string($row['folder'] ?? null);
        $old = $own ? (string) $row['folder'] : (Editions::pastAtRoot($row) && is_string($row['archive_path'] ?? null) ? (string) $row['archive_path'] : null);
        if ($old === null) {
            return [422, ['report' => ['ok' => false, 'ready' => false, 'reason' => 'folder-none', 'message' => $row['state'] === 'live'
                ? '「' . $row['label'] . '」はサイトのトップにあるため、公開フォルダがありません'
                : '「' . $row['label'] . '」は準備中のため、公開フォルダがありません']]];
        }
        $private = Editions::isPrivate($row);
        $sendOn = $redirect && !$private;
        $at = static fn (string $folder): array => $own ? ['folder' => $folder] + ($row['state'] === 'past' ? ['archive_path' => $folder] : []) + $row : ['archive_path' => $folder] + $row;
        // Where it is seen, as its public addresses (a private one's are those it has once shown again).
        $urlOf = fn (string $folder): string => $this->editions->siteUrlOf(['visibility_set' => null] + $at($folder)) ?? $folder . '/';
        $report = ['kind' => $own ? 'folder' : 'archive', 'from' => $old, 'to' => $to, 'private' => $private, 'redirect' => $sendOn, 'same' => $to === $old,
            'url' => ['from' => $urlOf($old), 'to' => null], 'problems' => [], 'stubs' => ['count' => 0, 'sample' => []], 'moved' => 0, 'top' => false, 'notes' => [], 'left' => []];
        $problems = [];
        $valid = $own ? Editions::validFolder($to) : Editions::validArchivePath($to);
        $renames = $this->editions->folderRenames();
        $mine = [];
        if (!$valid) {
            $problems[] = ['reason' => 'folder-name', 'message' => $own
                ? '公開フォルダ名は、英小文字・数字・ハイフンの名前 1 つにしてください（例: 2026。端にハイフンは使えません）。media・blog と xn-- で始まる名前は使えません'
                : '公開フォルダ名は、英小文字・数字・ハイフンの名前 1 つか 2 つにしてください（例: 2026、archive/2026）。media・blog・_wge は使えません'];
        } elseif ($to !== $old) {
            $report['url']['to'] = $urlOf($to);
            $problems = $this->renameFolderProblems($row, $own, $old, $to, $renames, $mine);
        }
        $report['problems'] = $problems;
        if (!$valid || $to === $old) {
            $report['ready'] = false;
            return [200, ['report' => ['ok' => true] + $report]];
        }
        $a = ($this->open)($row);
        if (is_string($a)) {
            $report['problems'][] = ['reason' => 'edition-unserved', 'message' => 'edition ' . $row['id'] . ': ' . $a];
            $report['ready'] = false;
            return [200, ['report' => ['ok' => true] + $report]];
        }
        $root = $this->siteDir;
        $oldDir = $root . '/' . $old;
        $ledger = $private ? [] : $this->ledger($a['db']);
        $blogPaths = $own && !$private ? $this->blogPaths($a['api'], $a['db']) : [];
        // What switches and moves to folders copied into its folder (the operator's files named then),
        // still there as copied: they go with it.
        $copied = [];
        foreach ($private ? [] : $this->editions->switchRecordsOf($row['id']) as $record) {
            foreach (is_array($record['copied'] ?? null) ? $record['copied'] : [] as $path => $sha) {
                $path = (string) $path;
                $file = $oldDir . '/' . $path;
                if (is_string($sha) && !isset($ledger[$path]) && preg_match(self::COPY_PATH, $path) === 1 && is_file($file) && !is_link($file) && $this->linkFree($old . '/' . $path) && hash_file('sha256', $file) === $sha) {
                    $copied[$path] = $sha;
                }
            }
        }
        $stubPaths = $sendOn ? self::renameStubPaths(array_map('strval', array_keys($ledger)), $blogPaths) : [];
        // The pages put at the site's root that send to it (as put: WGE's), and those kept apart.
        $moved = 0;
        foreach ($this->moved?->all() ?? [] as $path => $r) {
            if ($r['archive_path'] === $old && !isset($mine[(string) $path]) && $this->isStubAt((string) $path)) {
                $moved++;
            }
        }
        $hidden = count(array_filter($this->moved?->hidden() ?? [], static fn (array $r): bool => $r['archive_path'] === $old));
        $topRow = $this->top?->row();
        $top = $own && !$private && $topRow !== null && $topRow['id'] === $row['id'] && $topRow['kind'] === 'redirect' && $this->top->mayRewrite($root);
        // A private one's files are in its data. What it had written where it was served and left there
        // (EditionVisibility::leftPublic: the bytes recorded as it was made private, its pictures as in its
        // data) is swept from where it is served only, its public folder as named now: renamed, it would stay
        // in the old folder for good. Swept first (§9.8).
        $swept = $private && $this->leftPublic !== null ? array_values(array_map('strval', ($this->leftPublic)($row)[0])) : [];
        if ($swept !== []) {
            $problems[] = ['reason' => 'private-left', 'path' => $old . '/' . $swept[0], 'message' => '「' . $row['label'] . '」を非公開にする前に公開していたフォルダ（' . $old . '/）に、WebGenEngine が作成したファイルが ' . count($swept) . ' 個残っています（'
                . implode('、', array_slice($swept, 0, 5)) . (count($swept) > 5 ? ' ほか' : '') . '）。公開フォルダ名を変更すると削除できなくなるため、先に「公開範囲」の「残ったファイルを削除」で削除してください'];
            $report['problems'] = $problems;
        }
        // What is left in the old folder: what is there but WGE's (the operator's, by hand).
        $wge = array_flip(array_merge(array_map('strval', array_keys($ledger)), $blogPaths, array_keys($copied), $swept));
        $left = array_values(array_filter($this->leftIn($oldDir), static fn (string $p): bool => !isset($wge[$p]) && $p !== '.htaccess'));
        $base = $own ? $this->editions->hostUrlOf($to) : null;
        $name = $this->stubName($row, $own);
        $notes = [];
        if ($private) {
            $notes[] = '「' . $row['label'] . '」は非公開のため、ファイルは移動しません。公開範囲を戻すと、新しいフォルダ（' . $to . '/）に書き出します。古いアドレスの案内ページは置きません';
        } elseif (!$redirect) {
            $notes[] = '古いアドレス（' . $urlOf($old) . '…）はリンク切れになります。検索エンジンや外のサイト、ほかのエディションのページに書いた古いアドレスへのリンクも開けなくなります';
        }
        if (!$private) {
            $notes[] = 'Search Console に送ったサイトマップは ' . $urlOf($to) . 'sitemap.xml に送り直してください';
        }
        $notes[] = '外のサイトや印刷物に載せたアドレスは、新しいアドレスに直してください';
        if ($base !== null && !$private) {
            $notes[] = '新しいアドレス（' . $base . '）で見られるようにするには、ウェブサーバーの設定で、サイトのフォルダの ' . $to . '/ をそのアドレスのドキュメントルートにしてください';
            if ($sendOn && ($was = $this->editions->hostUrlOf($old)) !== null) {
                $notes[] = '古いアドレス（' . $was . '）のウェブサーバーの設定を残すと、古いフォルダの案内ページが新しいアドレスへ案内します';
            }
        }
        if ($top) {
            $notes[] = 'サイトのトップの転送先を ' . ($base ?? $to . '/') . ' に変更します';
        }
        // The last switch taken back no more: it named it, or a page it wrote over (put back by its undo)
        // sends to its folder (§9.8).
        $last = $this->editions->lastSwitch();
        $replaced = $last === null || !is_array($last['record']) || !is_array($last['record']['stubsReplaced'] ?? null) ? [] : array_column(array_filter($last['record']['stubsReplaced'], 'is_array'), 'archive_path');
        // (Named by it, back to its old name it is still refused while a redirect from the name now is
        // there, as one going back makes by default: only a page it wrote over is said to be undone again.)
        if ($last !== null && $last['undone_at'] === null && in_array($row['id'], [$last['from'], $last['to']], true)) {
            $notes[] = '名前を変えると、直前の切り替えは取り消せなくなります';
        } elseif ($last !== null && $last['undone_at'] === null && in_array($old, $replaced, true)) {
            $notes[] = '名前を変えると、直前の切り替えは取り消せなくなります（元の名前に戻せば、また取り消せます）';
        }
        if ($left !== []) {
            $notes[] = '古いフォルダにある、WebGenEngine 以外で置かれたファイル（' . count($left) . ' 件: ' . implode('、', array_slice($left, 0, 5)) . (count($left) > 5 ? ' ほか' : '') . '）は、古いフォルダに残ります';
        }
        $report = ['ok' => true, 'ready' => $problems === []] + $report;
        $report['stubs'] = ['count' => count($stubPaths), 'sample' => array_map(static fn (string $p): array => ['path' => $old . '/' . $p, 'to' => ($base ?? $to . '/') . Site::addressOf($p)], array_slice($stubPaths, 0, 20))];
        $report['moved'] = $moved + $hidden;
        $report['top'] = $top;
        $report['notes'] = $notes;
        $report['left'] = $left;
        return [200, ['report' => $report, 'row' => $row, 'own' => $own, 'old' => $old, 'to' => $to, 'private' => $private, 'sendOn' => $sendOn, 'a' => $a,
            'ledger' => $ledger, 'blogPaths' => $blogPaths, 'copied' => $copied, 'stubPaths' => $stubPaths, 'mine' => $mine, 'top' => $top, 'name' => $name, 'base' => $base,
            'renamedFrom' => $this->editions->folderRenamedFrom($old),
            // The first folder of a new place of two names (archive/26) not there yet, another than the
            // old one's: the rename makes it, and a failure takes it away again (the review of stage B).
            'newFirst' => str_contains($to, '/') && explode('/', $to)[0] !== explode('/', $old)[0] && !file_exists($root . '/' . explode('/', $to)[0]) && !is_link($root . '/' . explode('/', $to)[0]) ? explode('/', $to)[0] : null]];
    }

    /**
     * What stands in the way of $to as the public folder of $row (in $old now). $mine is set to its own
     * pages put at $to (back to an old folder of its own, still sending on to it), which go.
     *
     * @param array<string, string> $renames
     * @return list<array<string, string>>
     */
    private function renameFolderProblems(array $row, bool $own, string $old, string $to, array $renames, array &$mine): array
    {
        $problems = [];
        $taken = static fn (string $by, string $message): array => ['reason' => 'folder-taken', 'by' => $by, 'message' => $message];
        $overlap = static fn (string $x, string $y): bool => str_starts_with($x . '/', $y . '/') || str_starts_with($y . '/', $x . '/');
        if ($overlap($to, $old)) {
            return [['reason' => 'folder-name', 'message' => '今の公開フォルダ（' . $old . '/）の中や、それを含むフォルダには変更できません']];
        }
        $first = explode('/', $to)[0];
        $sameFirst = $first === explode('/', $old)[0];
        // Back to an old folder of its own (§4.2: the way back is another rename): its own pages put there go.
        $back = ($renames[$to] ?? null) === $old;
        if ($back) {
            foreach ($this->moved?->all() ?? [] as $path => $r) {
                if (str_starts_with((string) $path, $to . '/') && $r['switch_n'] === 0 && $r['archive_path'] === $old) {
                    $mine[(string) $path] = $r;
                }
            }
        }
        if (!$this->linkFree($to) || !$this->linkFree($old)) {
            return [['reason' => 'folder-link', 'message' => $to . '/ か ' . $old . '/ までの途中にリンクがあります（サイトの外に書き込むことになるため、変更できません）']];
        }
        // Its pictures are copied from the old folder: never through a link (what it leads to would be
        // copied), the folder nor a picture in it (the operator's: refused and named, never passed over,
        // which would leave a page naming a picture not there; edition-rename.md §9.7).
        if (!$this->linkFree($old . '/media')) {
            return [['reason' => 'folder-link', 'message' => $old . '/media/ はリンクです（リンク先の画像を写すことになるため、変更できません）']];
        }
        $linked = array_values(array_filter(is_dir($this->siteDir . '/' . $old . '/media') ? (scandir($this->siteDir . '/' . $old . '/media') ?: []) : [], fn (string $name): bool => $name !== '.' && $name !== '..' && is_link($this->siteDir . '/' . $old . '/media/' . $name)));
        if ($linked !== []) {
            sort($linked, SORT_STRING);
            return [['reason' => 'folder-link', 'path' => $old . '/media/' . $linked[0], 'message' => $old . '/media/ の ' . implode('、', array_slice($linked, 0, 5)) . (count($linked) > 5 ? ' ほか' : '') . ' はリンクです（リンク先を写すことになるため、変更できません。実際のファイルに置き換えてから、もう一度お試しください）']];
        }
        if (!$sameFirst && in_array($first, $this->editions->editionFirsts($row['id']), true)) {
            $problems[] = $taken('edition', $first . '/ はほかのエディションが使っています');
        }
        foreach ($renames as $from => $sendsTo) {
            $from = (string) $from;
            if ($sendsTo === $old ? $from !== $to && $overlap($from, $to) : explode('/', $from)[0] === $first) {
                $problems[] = $taken('stub', $first . '/ は、名前を変更したエディションの古いアドレスから転送するために使っています。使うには、そのエディションの「名前を変更」で、古いアドレスからの転送を削除してください');
                break;
            }
        }
        // A page put at the site's root (shown, or kept apart) where it would be written: in the first
        // folder, a new one; in the folder itself, one in a first folder of its own (archive/…). Its own
        // pages put at an old folder of its own it goes back to are not in the way.
        $ownAt = static fn (string $path, array $r): bool => $back && $r['switch_n'] === 0 && $r['archive_path'] === $old && str_starts_with($path, $to . '/');
        foreach ([$this->moved?->all() ?? [], $this->moved?->hidden() ?? []] as $rows) {
            foreach ($rows as $path => $r) {
                $path = (string) $path;
                if (($sameFirst ? str_starts_with($path, $to . '/') : explode('/', $path)[0] === $first) && !$ownAt($path, $r)) {
                    $problems[] = $taken('stub', ($sameFirst ? $to : $first) . '/ は、サイトのトップに置いた案内ページの場所に使われています');
                    break 2;
                }
            }
        }
        // Nothing at the site's root by that name (but its own pages put there, as put), else the
        // folder it is in: its own already.
        $place = $sameFirst ? $to : $first;
        if (!$this->onlyStubs($place, $mine)) {
            $problems[] = $taken('root', $place . '/ と同じ名前のファイルかフォルダが、サイトのトップにすでにあります');
        }
        if (!$sameFirst && ($page = $this->pageTaken($first, $row['id'], [])) !== null) {
            $problems[] = self::pageTakenProblem($first, $page);
        }
        if ($own && ($hostProblem = $this->folderHostProblem($to)) !== null) {
            $problems[] = $hostProblem;
        }
        return $problems;
    }

    /**
     * Whether nothing is at $path from the site's root but empty folders and the pages of $mine as they
     * were put (and so may be written there once they go).
     *
     * @param array<string, mixed> $mine
     */
    private function onlyStubs(string $path, array $mine): bool
    {
        $full = $this->siteDir . '/' . $path;
        if (is_link($full)) {
            return false;
        }
        if (!file_exists($full)) {
            return true;
        }
        if (!is_dir($full)) {
            return isset($mine[$path]) && $this->isStubAt($path);
        }
        foreach (scandir($full) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && !$this->onlyStubs($path . '/' . $name, $mine)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The problem folder-renamed (edition-rename.md §9.2): old folders of a rename still send to
     * $folder, which taking a switch back takes away from $row (back to the site's top, or prepared
     * again): their pages would send nowhere, and their names would stay taken by an edition with no
     * folder. 転送を削除 first. Null where none does (always where no folder was ever renamed).
     */
    private function renamedInto(array $row, ?string $folder): ?array
    {
        $olds = $folder === null ? [] : $this->editions->folderRenamedFrom($folder);
        return $olds === [] ? null : ['reason' => 'folder-renamed', 'id' => $row['id'], 'path' => $folder,
            'message' => '「' . $row['label'] . '」の公開フォルダ（' . $folder . '/）へ、古いアドレス（' . implode('/、', $olds) . '/）から転送しています。取り消すとこのフォルダが無くなるため、先に「名前を変更」で古いアドレスからの転送を削除してください'];
    }

    /**
     * The problems folder-renamed of the pages a switch (or the move to folders) wrote over, which taking
     * it back puts back as they were (its record's stubsReplaced, edition-rename.md §9.8): those sending to
     * a public folder no edition has now, its name changed since (sending on or not). Put back, each would
     * send to that old folder (or nowhere), its row naming a folder no edition has, which no later rename,
     * hiding nor showing follows. The record is never written again (§9.4): the name is given back first.
     * One per folder, path the first page; none where no public folder was renamed.
     *
     * @return list<array<string, string>>
     */
    private function replacedAway(mixed $record): array
    {
        $rows = array_filter(is_array($record) && is_array($record['stubsReplaced'] ?? null) ? $record['stubsReplaced'] : [], static fn (mixed $r): bool => is_array($r) && is_string($r['path'] ?? null) && is_string($r['archive_path'] ?? null));
        if ($rows === []) {
            return [];
        }
        $all = $this->editions->all();
        $keys = array_values(array_filter(array_map(static fn (array $row): ?string => Editions::stubKeyOf($row), $all)));
        $away = [];
        foreach ($rows as $r) {
            if (!in_array($r['archive_path'], $keys, true)) {
                $away[$r['archive_path']][] = $r['path'];
            }
        }
        $renames = $this->editions->folderRenames();
        $out = [];
        foreach ($away as $folder => $paths) {
            $folder = (string) $folder;
            // Still sending on to the folder it has now: that edition named.
            $now = $renames[$folder] ?? null;
            $by = $now === null ? [] : array_values(array_filter($all, static fn (array $row): bool => Editions::stubKeyOf($row) === $now));
            $out[] = ['reason' => 'folder-renamed', 'path' => $paths[0],
                'message' => '取り消すと元に戻る案内ページ（' . implode('、', array_slice($paths, 0, 3)) . (count($paths) > 3 ? ' ほか' : '') . '）は、公開フォルダ ' . $folder . '/ へ案内するものです。' . $folder . '/ は名前の変更で、今はどのエディションの公開フォルダでもありません'
                    . ($by === [] ? '' : '（「' . $by[0]['label'] . '」の今の公開フォルダは ' . $now . '/）') . '。取り消すには、先に「名前を変更」で、' . ($by === [] ? 'そのエディション' : '「' . $by[0]['label'] . '」') . 'の公開フォルダ名を ' . $folder . ' に戻してください'];
        }
        return $out;
    }

    /** The empty folders under $path from the site's root taken away, $path too, and its first folder when it is left empty (a past one's of two names). */
    private function removeEmptyFolder(string $path): void
    {
        if (!$this->linkFree($path)) {
            return;
        }
        self::removeEmpty($this->siteDir . '/' . $path);
        $first = $this->siteDir . '/' . explode('/', $path)[0];
        if (str_contains($path, '/') && is_dir($first) && !is_link($first) && (scandir($first) ?: []) === ['.', '..']) {
            @rmdir($first);
        }
    }

    /** What the pages put say the edition is (as the switch and the move to folders said it): a folder's, its site's name; a past one's, its name tag. */
    private function stubName(array $row, bool $own): string
    {
        if (!$own || $this->env === null) {
            return $row['label'];
        }
        $get = $this->editions->settingsOf($row, $this->env);
        $checked = $get instanceof \Closure ? Editions::checkSettings($get, static fn (string $k): string => $k) : null;
        return is_array($checked) && ($checked['siteName'] ?? '') !== '' ? $checked['siteName'] : $row['label'];
    }

    /**
     * The pages put in the old folder where the renamed edition wrote its pages (§4.3): every .html of
     * its ledger and its blog's but the page for addresses not found (a web server may send every
     * address there); its top page too (the folder's index.html sends to the new folder).
     *
     * @param list<string> $written
     * @param list<string> $blog
     * @return list<string>
     */
    private static function renameStubPaths(array $written, array $blog): array
    {
        $out = [];
        foreach (array_merge($written, $blog) as $path) {
            if (str_ends_with($path, '.html') && $path !== Site::NOT_FOUND_PATH) {
                $out[$path] = true;
            }
        }
        $out = array_map('strval', array_keys($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * The page put at $path from the site's root (a row of moved_pages, put by the switch $n) sending on
     * to $to now: one a rename put in an old folder ($n 0, under one of $renamedFrom) is put that many
     * folders down (§4.3); any other as the switch or the move to folders put it.
     *
     * @param list<string> $renamedFrom
     */
    private static function stubAgain(string $path, int $n, string $to, string $name, ?string $rootUrl, ?string $base, array $renamedFrom): string
    {
        if ($n === 0) {
            foreach ($renamedFrom as $from) {
                if (str_starts_with($path, $from . '/')) {
                    return MovedPages::page(substr($path, strlen($from) + 1), $to, $name, $rootUrl, $base, substr_count($from, '/') + 1);
                }
            }
        }
        return MovedPages::page($path, $to, $name, $rootUrl, $base);
    }

    /**
     * The rename of the public folder renameFolderPlan() made ready (edition-rename.md §4.2), under the
     * caller's lock: a backup of it; written again in the new folder (its pictures and the files copied
     * into it with it, checked byte for byte; the files of its ledger not written there now as they
     * were); the pages at the site's root that send to it, and the page at the top, sent to the new
     * folder; WGE's files of the old folder moved aside (kept until it is done), and there, sending on
     * (§4.3), a page at each place of its pages that sends to the same page in the new folder; then
     * $commit, given what to write in its transaction ($also, given the edition's id then): its folder,
     * the pages put, the page at the top. A private one moves no file: its names only (and where the
     * pages kept apart send to). 200 when done; 500 rename-failed (put back as it was: recovered,
     * errors, backups); 409 when no backup could be taken.
     *
     * @param \Closure(\Closure(string): void): void $commit
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function renameFolderNow(array $plan, \Closure $commit): array
    {
        ['row' => $row, 'own' => $own, 'old' => $old, 'to' => $to, 'a' => $a, 'private' => $private, 'sendOn' => $sendOn] = $plan;
        $root = $this->siteDir;
        $oldDir = $root . '/' . $old;
        $newDir = $root . '/' . $to;
        $rootUrl = $this->editions->rootUrl();
        $backups = $this->backupBoth([$row['id'] => $a['backups']]);
        if (isset($backups['reason'])) {
            return [409, ['ok' => false] + $backups];
        }
        // What is set aside until it is done (as the move to folders keeps the root's files, §14.14).
        $plan['store'] = $this->editions->dataDir() . '/switch-removed/rename-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $plan['movedBefore'] = $this->moved?->snapshot($root);
        $plan['topBefore'] = $this->top?->snapshot($root);
        $done = [];
        try {
            if (!$private) {
                // 1. Back to an old folder of its own: its pages put there go first (kept, to be put back).
                if ($plan['mine'] !== []) {
                    $done['store'] = true;
                    $this->setAside($plan['store']);
                    foreach (array_keys($plan['mine']) as $path) {
                        if ($this->isStubAt($path)) {
                            $done['mine'][$path] = $this->move($root . '/' . $path, $plan['store'] . '/mine/' . $path, $path);
                            $this->removeFile($root, $path);
                        }
                    }
                }

                // 2. Written again in the new folder: its pictures first (checked byte for byte), the
                // files copied into it with it, then every page, its blog, its sitemap and feed.
                $done['folder'] = true;
                $this->copyMedia($oldDir, $newDir);
                foreach ($this->linkFree($old . '/media') ? $this->mediaNames($oldDir) : [] as $name) {
                    if (!is_file($newDir . '/media/' . $name) || hash_file('sha256', $newDir . '/media/' . $name) !== hash_file('sha256', $oldDir . '/media/' . $name)) {
                        throw new \RuntimeException('the picture ' . $name . ' was not copied whole');
                    }
                }
                foreach ($plan['copied'] as $path => $sha) {
                    if ($this->keep($oldDir . '/' . $path, $newDir . '/' . $path, (string) $path) !== $sha) {
                        throw new \RuntimeException((string) $path . ' was not copied whole');
                    }
                }
                $there = ($this->open)($own ? ['folder' => $to] + ($row['state'] === 'past' ? ['archive_path' => $to] : []) + $row : ['archive_path' => $to] + $row);
                if (is_string($there)) {
                    throw new \RuntimeException('cannot open ' . $row['id'] . ' in ' . $to . '/: ' . $there);
                }
                self::rebuildWhole($there['api'], 'in ' . $to . '/');
                // What of its ledger (and blog) is not written there now (the pages of its blog's
                // categories and tags written before it was an edition, a form's pages): as it was.
                $back = $a['db']->prepare('INSERT OR IGNORE INTO site_files (path, page) VALUES (?, ?)');
                foreach (array_merge(array_map('strval', array_keys($plan['ledger'])), $plan['blogPaths']) as $path) {
                    $file = $oldDir . '/' . $path;
                    if (file_exists($newDir . '/' . $path) || is_link($newDir . '/' . $path) || !is_file($file) || is_link($file) || !$this->linkFree($old . '/' . $path)) {
                        continue;
                    }
                    $this->keep($file, $newDir . '/' . $path, $path);
                    if (isset($plan['ledger'][$path])) {
                        $back->execute([$path, (string) $plan['ledger'][$path]]);
                    }
                }
                $this->failAt('rename-folder');

                // 3. The pages at the site's root that send to it (as put: WGE's), and the page at the
                // top (as put), sent to the new folder.
                foreach ($this->moved?->all() ?? [] as $path => $r) {
                    $path = (string) $path;
                    if ($r['archive_path'] !== $old || isset($plan['mine'][$path]) || !$this->isStubAt($path) || !$this->linkFree($path)) {
                        continue;
                    }
                    $html = self::stubAgain($path, $r['switch_n'], $to, $plan['name'], $rootUrl, $plan['base'], $plan['renamedFrom']);
                    $before = (string) file_get_contents($root . '/' . $path);
                    MovedPages::write($root . '/' . $path, $html);
                    $done['restubbed'][$path] = ['before' => $before, 'sha' => hash('sha256', $html)];
                }
                $this->failAt('rename-stubs');
                if ($plan['top'] && $this->top !== null && $this->top->mayRewrite($root)) {
                    $done['top'] = $this->top->put($root, $this->topBytes(['folder' => $to] + $row, 'redirect'));
                }
                $this->failAt('rename-top');

                // 4. The old folder: what WGE wrote and copied there, and its pictures now in the new
                // folder byte for byte, moved aside; sending on, a page put at each place of its pages.
                $done['old'] = true;
                if (!($done['store'] ?? false)) {
                    $done['store'] = true;
                    $this->setAside($plan['store']);
                }
                foreach (array_unique(array_merge(array_map('strval', array_keys($plan['ledger'])), $plan['blogPaths'], array_map('strval', array_keys($plan['copied'])))) as $path) {
                    $file = $oldDir . '/' . $path;
                    if (!is_file($file) || is_link($file) || !$this->linkFree($old . '/' . $path)) {
                        continue;
                    }
                    $done['removed'][$path] = $this->move($file, $plan['store'] . '/old/' . $path, $path);
                    $this->removeFile($oldDir, $path);
                }
                foreach ($this->linkFree($old . '/media') ? $this->mediaNames($oldDir) : [] as $name) {
                    $sha = (string) hash_file('sha256', $oldDir . '/media/' . $name);
                    if (is_file($newDir . '/media/' . $name) && hash_file('sha256', $newDir . '/media/' . $name) === $sha) {
                        $done['media'][$name] = $this->move($oldDir . '/media/' . $name, $plan['store'] . '/media/' . $name, 'media/' . $name);
                        $this->removeFile($oldDir, 'media/' . $name);
                    }
                }
                if ($sendOn) {
                    $up = substr_count($old, '/') + 1;
                    foreach ($plan['stubPaths'] as $path) {
                        $file = $oldDir . '/' . $path;
                        if (file_exists($file) || is_link($file) || !$this->linkFree($old . '/' . $path)) {
                            continue;
                        }
                        $html = MovedPages::page($path, $to, $plan['name'], $rootUrl, $plan['base'], $up);
                        MovedPages::write($file, $html);
                        $done['stubs'][$old . '/' . $path] = hash('sha256', $html);
                    }
                } else {
                    $this->removeEmptyFolder($old);
                }
                $this->failAt('rename-old');
            }

            // 5. Its folder, the pages put and the page at the top, in one transaction.
            $this->failAt('rename-ledger');
            $commit(function (string $id) use ($plan, $done, $old, $to, $own, $sendOn, $rootUrl): void {
                $this->editions->moveFolder($id, $old, $to, $own, $sendOn);
                if ($this->moved !== null) {
                    $rows = [];
                    foreach ($plan['movedBefore']['rows'] ?? [] as $path => $r) {
                        if ($r['archive_path'] === $old && !isset($plan['mine'][(string) $path])) {
                            $rows[] = ['path' => (string) $path, 'archive_path' => $to, 'switch_n' => $r['switch_n'], 'sha256' => $done['restubbed'][(string) $path]['sha'] ?? $r['sha256']];
                        }
                    }
                    foreach ($done['stubs'] ?? [] as $path => $sha) {
                        $rows[] = ['path' => (string) $path, 'archive_path' => $to, 'switch_n' => 0, 'sha256' => $sha];
                    }
                    $this->moved->forget(array_map('strval', array_keys($plan['mine'])));
                    if ($rows !== []) {
                        $this->moved->record($rows);
                    }
                    // Those kept apart (a private one's): where they send, rewritten; its own at $to go.
                    $hidden = [];
                    $gone = [];
                    foreach ($this->moved->hidden() as $path => $r) {
                        $path = (string) $path;
                        if ($r['archive_path'] !== $old) {
                            continue;
                        }
                        if ($r['switch_n'] === 0 && str_starts_with($path, $to . '/')) {
                            $gone[] = $path;
                            continue;
                        }
                        $html = self::stubAgain($path, $r['switch_n'], $to, $plan['name'], $rootUrl, $plan['base'], $plan['renamedFrom']);
                        $hidden[] = ['path' => $path, 'archive_path' => $to, 'switch_n' => $r['switch_n'], 'sha256' => hash('sha256', $html), 'html' => $html];
                    }
                    if ($hidden !== []) {
                        $this->moved->recordHidden($hidden);
                    }
                    $this->moved->forgetHidden($gone);
                }
                if (isset($done['top'])) {
                    $this->top?->record($id, 'redirect', $done['top']);
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: renaming the folder ' . $old . '/ of ' . $row['id'] . ' to ' . $to . '/ failed: ' . $e->getMessage());
            $errors = $this->putBackRename($done, $plan);
            return [500, ['ok' => false, 'reason' => 'rename-failed', 'message' => $e->getMessage(), 'recovered' => $errors === [], 'errors' => $errors, 'backups' => $backups]];
        }
        if ($done['store'] ?? false) {
            self::removeTree($plan['store']);
        }
        $stubs = array_map('strval', array_keys($done['stubs'] ?? []));
        $left = $private ? [] : array_values(array_filter($this->leftIn($oldDir), static fn (string $p): bool => !in_array($old . '/' . $p, $stubs, true)));
        return [200, [
            'folder' => ['kind' => $own ? 'folder' : 'archive', 'from' => $old, 'to' => $to, 'url' => $plan['report']['url']['to'] ?? null],
            'stubs' => ['count' => count($stubs), 'sample' => array_slice($stubs, 0, 20)],
            'backups' => $backups,
        ] + ($left === [] ? [] : ['leftInFolder' => $left])];
    }

    /**
     * After a failed rename of a public folder: the old folder as it was (the pages put there taken
     * away, WGE's files and its pictures moved back), the page at the top and the pages at the root that
     * send to it as they were (only those it wrote: another file is never written over), its ledger as
     * it was, then the new folder taken away (the rename made it; never while the old folder's pictures
     * are not all back), and its own pages put at the new place before put back. The tables are written
     * only at the end: not touched. Returns what could not be put back.
     *
     * @return list<string>
     */
    private function putBackRename(array $done, array $plan): array
    {
        $errors = [];
        $try = static function (string $what, \Closure $do) use (&$errors): bool {
            try {
                $do();
                return true;
            } catch (\Throwable $e) {
                $errors[] = $what . ': ' . $e->getMessage();
                return false;
            }
        };
        // Each of $files (its SHA-256 by its path) moved back from $from to $to where nothing is there.
        $back = function (string $from, string $to, array $files): array {
            $failed = [];
            foreach ($files as $path => $sha) {
                $path = (string) $path;
                $file = $to . '/' . $path;
                try {
                    if (!file_exists($file) && !is_link($file)) {
                        $this->move($from . '/' . $path, $file, $path);
                    }
                    if (!is_file($file) || hash_file('sha256', $file) !== $sha) {
                        throw new \RuntimeException('another file is there');
                    }
                } catch (\Throwable $e) {
                    $failed[$path] = $e->getMessage();
                }
            }
            return $failed;
        };
        $root = $this->siteDir;
        $oldDir = $root . '/' . $plan['old'];
        $newDir = $root . '/' . $plan['to'];
        if (($done['stubs'] ?? []) !== []) {
            $try('the pages put in ' . $plan['old'] . '/', function () use ($done, $root): void {
                foreach ($done['stubs'] as $path => $sha) {
                    if (is_file($root . '/' . $path) && !is_link($root . '/' . $path) && hash_file('sha256', $root . '/' . $path) === $sha) {
                        $this->removeFile($root, (string) $path);
                        if (file_exists($root . '/' . $path) || is_link($root . '/' . $path)) {
                            throw new \RuntimeException($path . ' could not be taken away');
                        }
                    }
                }
            });
        }
        $notBack = [];
        foreach ($back($plan['store'] . '/old', $oldDir, $done['removed'] ?? []) as $path => $why) {
            $notBack[] = $path;
            $errors[] = 'the old folder: ' . $plan['old'] . '/' . $path . ' is not back (' . $why . '); its bytes are kept in switch-removed/';
        }
        foreach ($back($plan['store'] . '/media', $oldDir . '/media', $done['media'] ?? []) as $name => $why) {
            $notBack[] = 'media/' . $name;
            $errors[] = 'the old folder: ' . $plan['old'] . '/media/' . $name . ' is not back (' . $why . '); its bytes are kept in switch-removed/';
        }
        if (isset($done['top']) && $this->top !== null && $plan['topBefore'] !== null) {
            $try('the page at the top', fn () => $this->top->restore($plan['topBefore'], $root, [$done['top']]));
        }
        if (($done['restubbed'] ?? []) !== []) {
            // MovedPages::restore writes where nothing is: these are written back here, only where the page is as this wrote it.
            $try('the pages at the root', function () use ($done, $root): void {
                foreach ($done['restubbed'] as $path => $was) {
                    $file = $root . '/' . $path;
                    if (is_file($file) && !is_link($file) && hash_file('sha256', $file) === $was['sha']) {
                        MovedPages::write($file, $was['before']);
                    }
                }
            });
        }
        if ($done['folder'] ?? false) {
            $try('its ledger', fn () => $this->setLedger($plan['a']['db'], $plan['ledger']));
            if ($notBack === []) {
                $try('the new folder', function () use ($newDir, $root, $plan): void {
                    self::removeTree($newDir);
                    if (file_exists($newDir) || is_link($newDir)) {
                        throw new \RuntimeException($plan['to'] . '/ could not be taken away');
                    }
                    // Its first folder too, where the rename made it (archive/ of archive/26).
                    $first = $plan['newFirst'] ?? null;
                    if (is_string($first)) {
                        if (is_dir($root . '/' . $first) && !is_link($root . '/' . $first) && (scandir($root . '/' . $first) ?: []) === ['.', '..']) {
                            @rmdir($root . '/' . $first);
                        }
                        if (file_exists($root . '/' . $first) || is_link($root . '/' . $first)) {
                            throw new \RuntimeException($first . '/ (made by the rename) could not be taken away');
                        }
                    }
                });
            } else {
                $errors[] = 'the new folder ' . $plan['to'] . '/ is left: the old folder\'s files are not all back';
            }
        }
        foreach ($back($plan['store'] . '/mine', $root, $done['mine'] ?? []) as $path => $why) {
            $notBack[] = $path;
            $errors[] = 'the page put at ' . $path . ' is not back (' . $why . '); its bytes are kept in switch-removed/';
        }
        if (($done['store'] ?? false) && $notBack === []) {
            $try('what was set aside', fn () => self::removeTree($plan['store']));
        }
        return $errors;
    }

    /**
     * 転送を削除 of an old folder (edition-rename.md §4.3): the pages a rename put in $old that send to
     * the folder of $row now taken away (those as they were put: one changed by hand is no longer
     * WGE's, and stays), and those kept apart; the folders they leave empty with them; $old no longer
     * sent on, its name free (folder-taken no more once nothing is left there). Under the caller's lock.
     * 404 redirect-unknown when $old is not sent on to it; 500 rename-failed when it could not be done
     * (the pages taken away put back: recovered, errors; the tables are written last, not touched).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function dropFolderRedirect(array $row, string $old): array
    {
        $key = Editions::stubKeyOf($row);
        if ($key === null || ($this->editions->folderRenames()[$old] ?? null) !== $key) {
            return [404, ['ok' => false, 'reason' => 'redirect-unknown', 'message' => '「' . $old . '/」から「' . $row['label'] . '」への転送はありません']];
        }
        $root = $this->siteDir;
        $paths = [];
        // The bytes of each page taken away, until the ledger says so: a failure puts them back.
        $removed = [];
        try {
            foreach ($this->moved?->all() ?? [] as $path => $r) {
                $path = (string) $path;
                if ($r['switch_n'] !== 0 || $r['archive_path'] !== $key || !str_starts_with($path, $old . '/')) {
                    continue;
                }
                $paths[] = $path;
                if ($this->isStubAt($path) && $this->linkFree($path)) {
                    $removed[$path] = (string) file_get_contents($root . '/' . $path);
                    $this->removeFile($root, $path);
                    if (file_exists($root . '/' . $path) || is_link($root . '/' . $path)) {
                        throw new \RuntimeException($path . ' could not be taken away');
                    }
                }
            }
            $hidden = [];
            foreach ($this->moved?->hidden() ?? [] as $path => $r) {
                if ($r['switch_n'] === 0 && $r['archive_path'] === $key && str_starts_with((string) $path, $old . '/')) {
                    $hidden[] = (string) $path;
                }
            }
            $this->removeEmptyFolder($old);
            $this->editions->inTransaction(function () use ($paths, $hidden, $old, $key): void {
                $this->moved?->forget($paths);
                $this->moved?->forgetHidden($hidden);
                $this->failAt('rename-drop');
                if (!$this->editions->dropFolderRename($old, $key)) {
                    throw new \RuntimeException('the old folder ' . $old . ' is not sent on');
                }
            });
        } catch (\Throwable $e) {
            error_log('wge: taking away the pages sending ' . $old . '/ on to ' . $key . '/ failed: ' . $e->getMessage());
            // The pages taken away, back where nothing is (the rows were not changed: the transaction is the last).
            $errors = [];
            foreach ($removed as $path => $bytes) {
                $file = $root . '/' . $path;
                try {
                    if (!file_exists($file) && !is_link($file)) {
                        MovedPages::write($file, $bytes);
                    }
                    if (!is_file($file) || hash_file('sha256', $file) !== hash('sha256', $bytes)) {
                        throw new \RuntimeException('another file is there');
                    }
                } catch (\Throwable $back) {
                    $errors[] = $path . ' is not back: ' . $back->getMessage();
                }
            }
            return [500, ['ok' => false, 'reason' => 'rename-failed', 'message' => '転送を削除できませんでした: ' . $e->getMessage(), 'recovered' => $errors === [], 'errors' => $errors]];
        }
        $left = $this->linkFree($old) ? $this->leftIn($root . '/' . $old) : [];
        return [200, ['ok' => true, 'dropped' => $old, 'removed' => count($removed)] + ($left === [] ? [] : ['leftInFolder' => $left])];
    }

    /**
     * The problem folder-host (§14.11.1 5): the host WGE_EDITION_URL makes of $folder is the site's,
     * the place editions are prepared at, the way of viewing's or the front's (or too long). Null when
     * it is free, and always without WGE_EDITION_URL.
     *
     * @return array{reason: string, host: string|null, message: string}|null
     */
    private function folderHostProblem(string $folder): ?array
    {
        if ($this->editions->folderHostTaken($folder) === null) {
            return null;
        }
        $host = $this->editions->hostFor($folder);
        return ['reason' => 'folder-host', 'host' => $host, 'message' => 'このフォルダ名から作るアドレス（' . ($host ?? $folder) . '）は、サイトのトップ・確認用サイト・管理画面のどれかと同じになるか、長すぎるため使えません'];
    }

    /** The names of the pictures in $dir/media, as Api names them. @return list<string> */
    private function mediaNames(string $dir): array
    {
        return array_values(array_filter(is_dir($dir . '/media') ? (scandir($dir . '/media') ?: []) : [], static fn (string $name): bool => preg_match(self::MEDIA_NAME, $name) === 1 && is_file($dir . '/media/' . $name)));
    }

    /**
     * The files of the edition's blog its ledger does not list (its contents page, its feed, its style
     * and each post published; the categories' and tags' pages are in the ledger). @return list<string>
     */
    private function blogPaths(Api $api, PDO $db): array
    {
        if (!$api->hasSiteBlog()) {
            return [];
        }
        $out = ['blog/index.html', 'blog/feed.xml', 'blog/style.css'];
        foreach ($this->publishedOf($db, $api->postIds()) as $id) {
            $out[] = 'blog/' . $id . '/index.html';
        }
        return $out;
    }

    /**
     * Where pages are put when the live one moves to its folder (editions.md §14.5): its pages (its
     * ledger's .html), its blog's and the .html retired, but the site's top (the page at the top is
     * there) and the page for addresses not found (a web server may send every address there).
     *
     * @param list<string> $written
     * @param list<string> $blog
     * @param list<string> $retired
     * @return list<string>
     */
    private static function folderStubPaths(array $written, array $blog, array $retired): array
    {
        $out = [];
        foreach (array_merge($written, $blog, $retired) as $path) {
            $path = (string) $path;
            if (str_ends_with($path, '.html') && $path !== TopPage::PATH && $path !== Site::NOT_FOUND_PATH) {
                $out[$path] = true;
            }
        }
        $out = array_map('strval', array_keys($out));
        sort($out, SORT_STRING);
        return $out;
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
        // The write lock first: a read before a write here fails at once on another's lock (operations.md §8.2.1).
        $db->exec('BEGIN IMMEDIATE');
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
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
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
        // Nothing to put back: no lock is taken for it (as before, when the transaction wrote nothing).
        if ($byPage === []) {
            return;
        }
        $db->exec('BEGIN IMMEDIATE');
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
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Copies the posts $ids, with their history, from one edition's database to another's; one transaction. */
    private function copyPosts(PDO $from, PDO $to, array $ids): void
    {
        // Nothing to copy: no lock is taken for it (as before, when the transaction wrote nothing).
        if ($ids === []) {
            return;
        }
        // The write lock first: $to's tables are read before it is written (operations.md §8.2.1).
        $to->exec('BEGIN IMMEDIATE');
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
            $to->exec('COMMIT');
        } catch (\Throwable $e) {
            // Where the engine has taken it back already (a full disk, MySQL's deadlock), there is
            // nothing to take back, and the error to tell is the first one.
            try {
                $to->exec('ROLLBACK');
            } catch (\PDOException) {
            }
            throw $e;
        }
    }

    private function deletePosts(PDO $db, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        // The write lock first: each table is looked for before it is written (operations.md §8.2.1).
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($ids as $id) {
                $this->deleteRows($db, (string) $id);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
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
     * The pictures used by the pages at $paths of $dir and by the blog's pages there (its contents and
     * each post published). @return list<string>
     */
    private function mediaUsed(string $dir, array $paths): array
    {
        $texts = [];
        foreach ($paths as $path) {
            if (str_ends_with((string) $path, '.html') && is_file($dir . '/' . $path)) {
                $texts[] = (string) file_get_contents($dir . '/' . $path);
            }
        }
        foreach (array_merge(glob($dir . '/blog/index.html') ?: [], glob($dir . '/blog/*/index.html') ?: []) as $file) {
            $texts[] = (string) file_get_contents($file);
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

    /**
     * Writes every published page of $api's edition again where it is opened (as rebuildSite, unit by
     * unit), for the ways of editions in folders (§14.14): a page that cannot be made (by its id) or a
     * file not written whole (the folder full, by its path) throws, so that the files elsewhere are
     * never taken away for it: the caller puts everything back.
     */
    private static function rebuildWhole(Api $api, string $where): void
    {
        $failed = [];
        $unsaved = [];
        foreach ($api->rebuildUnits() as $unit) {
            $r = $api->rebuildUnit($unit);
            array_push($failed, ...$r['failed']);
            array_push($unsaved, ...$r['unsaved']);
        }
        $failed = array_values(array_unique($failed));
        $unsaved = array_values(array_unique($unsaved));
        if ($failed !== [] || $unsaved !== []) {
            throw new \RuntimeException('not written whole ' . $where . ':'
                . ($failed === [] ? '' : ' pages that cannot be made: ' . implode(', ', array_slice($failed, 0, 20)))
                . ($unsaved === [] ? '' : ' files not written: ' . implode(', ', array_slice($unsaved, 0, 20))));
        }
    }

    /**
     * The first page of an edition written again (§14.2: the live one, one past in its folder, one
     * prepared; not a past one at the root's way, read only) whose place begins with $folder: once
     * the folder is an edition's, that page's place would be taken (reserved) and the links to it
     * sent to the folder. $ownLedger is the ledger of $id, the edition the folder is for, as read
     * already ([]: not looked at); the others are opened here, one that cannot be is passed over
     * (nothing of it is written while it cannot be opened).
     *
     * @return array{id: string, label: string, path: string}|null
     */
    private function pageTaken(string $folder, string $id, array $ownLedger): ?array
    {
        $first = static function (array $ledger) use ($folder): ?string {
            foreach (array_keys($ledger) as $path) {
                if (explode('/', (string) $path)[0] === $folder) {
                    return (string) $path;
                }
            }
            return null;
        };
        $rows = $this->editions->all();
        foreach ($rows as $row) {
            if ($row['id'] === $id && ($path = $first($ownLedger)) !== null) {
                return ['id' => $row['id'], 'label' => $row['label'], 'path' => $path];
            }
        }
        foreach ($rows as $row) {
            if ($row['id'] === $id || Editions::pastAtRoot($row)) {
                continue;
            }
            $opened = ($this->open)($row);
            if (!is_string($opened) && ($path = $first($this->ledger($opened['db']))) !== null) {
                return ['id' => $row['id'], 'label' => $row['label'], 'path' => $path];
            }
        }
        return null;
    }

    /** @param array{id: string, label: string, path: string} $page @return array<string, string> */
    private static function pageTakenProblem(string $folder, array $page): array
    {
        return ['reason' => 'folder-taken', 'by' => 'page', 'id' => $page['id'], 'path' => $page['path'],
            'message' => $folder . '/ は、「' . $page['label'] . '」のページの場所（' . $page['path'] . '）と重なります'];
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
            return 'コピーするものは、サイト内の場所で指定してください（例: img/icon.png、map）';
        }
        $first = explode('/', $path)[0];
        if (in_array($first, Editions::ARCHIVE_RESERVED, true) || in_array($first, $firsts, true)) {
            return $first . '/ はコピーできません（画像は自動でコピーします。ブログと過去のエディションはサイトのトップに残ります）';
        }
        if (!$this->linkFree($path)) {
            return 'リンク（またはリンクを経由する場所）はコピーできません（サイトの外を指すことがあるため）';
        }
        if (!file_exists($this->siteDir . '/' . $path)) {
            return 'サイトのトップにありません';
        }
        if ($this->isStubAt($path)) {
            return '前回の切り替えで WebGenEngine が置いた案内ページです（コピーせず、サイトのトップに残ります）';
        }
        foreach (array_keys($ledger) as $written) {
            if ($written === $path || str_starts_with($written, $path . '/')) {
                return 'WebGenEngine が作成したファイル（またはそれを含むフォルダ）です。過去のエディションには自動で書き込まれます';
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
            // The site's folder is not there before anything is published: nothing in it, and no warning
            // (shown, it broke the front's answer to the look).
            $at = $dir === '' ? $this->siteDir : $this->siteDir . '/' . $dir;
            $names = is_dir($at) ? (scandir($at) ?: []) : [];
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
        if (!$this->copyFile($from, $to) || hash_file('sha256', $to) !== $sha) {
            // What was written of it (a disk that is full, say) is never left: neither kept nor shown.
            if (is_file($to) || is_link($to)) {
                @unlink($to);
            }
            throw new \RuntimeException('cannot copy ' . $path);
        }
        return $sha;
    }

    /**
     * Moves one file to $to (never over one there), its SHA-256 returned (§14.14): a hard link and the
     * old name taken off where both are on one file system (no room needed, no byte copied), else
     * copied and checked (keep) and then taken off. Not PHP's rename(), which copies between file
     * systems unchecked.
     */
    private function move(string $from, string $to, string $path): string
    {
        if (!is_file($from) || is_link($from)) {
            throw new \RuntimeException($path . ' is not there to move');
        }
        if (file_exists($to) || is_link($to)) {
            throw new \RuntimeException($path . ' is there already');
        }
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0775, true);
        }
        $sha = (string) hash_file('sha256', $from);
        if ($this->ioFails('link') || !@link($from, $to)) {
            $sha = $this->keep($from, $to, $path);
        }
        if (!@unlink($from)) {
            @unlink($to);
            throw new \RuntimeException('cannot take ' . $path . ' off where it was');
        }
        return $sha;
    }

    /** copy(); for the tests, made to fail as a full disk does (half of it written) where failIo says. */
    private function copyFile(string $from, string $to): bool
    {
        if ($this->ioFails('copy')) {
            $bytes = (string) file_get_contents($from);
            file_put_contents($to, substr($bytes, 0, intdiv(strlen($bytes), 2)));
            return false;
        }
        return copy($from, $to);
    }

    /** For the tests only: whether failIo makes this one of $what fail (counted from 1, by $what). */
    private function ioFails(string $what): bool
    {
        if ($this->failIo === null) {
            return false;
        }
        $k = $this->ioCount[$what] = ($this->ioCount[$what] ?? 0) + 1;
        $list = array_map('trim', explode(',', $this->failIo));
        return in_array($what, $list, true) || in_array($what . ':' . $k, $list, true);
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
                return ['reason' => 'busy', 'message' => 'エディション ' . $id . ' のバックアップを作成中です。少し待ってから、もう一度お試しください'];
            }
            try {
                $ids[$id] = $backups->take('manual')['id'];
            } catch (\Throwable $e) {
                return ['reason' => 'backup-failed', 'message' => 'エディション ' . $id . ' のバックアップを作成できませんでした: ' . $e->getMessage()];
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
