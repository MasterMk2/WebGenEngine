<?php
// Renaming an edition, stage A (docs/design/edition-rename.md §3): its name tag and its id, the address
// name of its editor (/e/<id>/) and of its private view (/view/<id>/), on a server on its own. Nothing
// of the published site moves: its data folder stays, and the site's addresses are the folders'
// (archive_path, edition_folders.folder), which a rename does not touch (stage B, §4). The old id may go
// on sending to the new one (edition_renames) or be let go at once (its addresses then lead nowhere).
// Under the server's lock, held alone, as a switch's; its look first (dryRun) takes no lock.
//
// Stage B (§4): with folder, the public folder of a past one at the root's way (its archive path) or of
// one in its own folder is renamed too, its published files written again there as a switch writes
// them (EditionSwitch::renameFolderNow): who one is confirmed again and the time limit are Standalone's,
// its name tag typed (confirm) the screen's; the old folder's pages may send on to the new one
// (folderRedirect, by default) until 転送を削除 (dropFolderRedirect).

declare(strict_types=1);

namespace WebGenEngine\Server;

// Its refusals and notes, in the language of the request (admin-english.md §33).
require_once __DIR__ . '/Words.php';

final class EditionRename
{
    /** The keys of the body (§3.1). */
    private const KEYS = ['label', 'id', 'redirect', 'dryRun', 'dropRedirect'];
    /** Stage B's (§4.1), where public folders may be renamed (a switch is given). */
    private const FOLDER_KEYS = ['folder', 'folderRedirect', 'confirm', 'dropFolderRedirect'];

    public function __construct(
        private readonly Editions $editions,
        /**
         * Where the editor is (its origin and folder, https://cms.example/cms), for the addresses said
         * to change; null where it is not known (the command line without WGE_ORIGIN): then paths.
         */
        private readonly ?string $editorBase = null,
        /**
         * Writes a private edition's pages again once its id changed, under the server's lock: they name
         * its way of viewing (/view/<id>/: their canonical address, og:url), as a change of how it is shown
         * writes them (the review of #367). Given its row now: how many pages were written, or why not.
         * Null: none written (the files keep the old way of viewing until written again).
         *
         * @var (\Closure(array): (int|string))|null
         */
        private readonly ?\Closure $rewrite = null,
        /** What writes the public folders (stage B, §4.2); null: none renamed here (its keys refused, as before). */
        private readonly ?EditionSwitch $folders = null,
    ) {
    }

    /**
     * POST /api/editions/{id}/rename and --edition-rename (§3.1): body {label?, id?, redirect?, dryRun?}
     * or {dropRedirect}; with a switch (§4.1), folder?, folderRedirect? and confirm? too, or
     * {dropFolderRedirect}. [status, body] as the API answers. $key: what the screen was given with the
     * edition it showed (the list's row, X-WGE-Edition-Key; edition-rename.md §3.4, §8.2): another
     * edition with the id now is refused (409 edition-changed), checked under the lock (its look: as it
     * reads), its public folder's rename and 転送を削除 too (§9.5). Null (the command line): as before.
     * $byOperator: the command line's (no name tag to type). $beforeFiles: called under the lock once
     * nothing refuses its public folder's rename, just before its files are written (§9.8: the entry
     * takes WebGenEngine's block out of every folder then); never for one refused, nor without folder.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function rename(string $id, mixed $input, ?string $key = null, bool $byOperator = false, ?\Closure $beforeFiles = null): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $names = $this->folders === null ? self::KEYS : array_merge(self::KEYS, self::FOLDER_KEYS);
        foreach (array_keys($input) as $name) {
            if (!in_array($name, $names, true)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.unknown-of', ['name' => $name, 'names' => implode(Words::say('editions.input.names-separator'), $names)])]];
            }
        }
        foreach (['redirect', 'dryRun', 'folderRedirect'] as $flag) {
            if (!is_bool($input[$flag] ?? false)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.boolean', ['name' => $flag])]];
            }
        }
        if (($first = $this->editions->find($id)) === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        if (Editions::changed($key, $first)) {
            return Editions::changedRefusal();
        }
        // 転送をやめる (§3.3): that old id alone, never with a rename.
        if (array_key_exists('dropRedirect', $input)) {
            if (count($input) !== 1 || !Editions::validId($input['dropRedirect'])) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.rename.drop-alone')]];
            }
            return $this->locked($id, $key, fn (array $row): array => $this->drop($row, $input['dropRedirect']));
        }
        // 転送を削除 of an old public folder (§4.3): that one alone, never with a rename.
        if (array_key_exists('dropFolderRedirect', $input)) {
            if (count($input) !== 1 || !Editions::validArchivePath($input['dropFolderRedirect'])) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.rename.drop-folder-alone')]];
            }
            return $this->locked($id, $key, fn (array $row): array => $this->dropFolder($row, $input['dropFolderRedirect']));
        }
        if (!array_key_exists('label', $input) && !array_key_exists('id', $input) && !array_key_exists('folder', $input)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => $this->folders === null
                ? Words::say('editions.rename.nothing')
                : Words::say('editions.rename.nothing-folders')]];
        }
        $folder = $input['folder'] ?? null;
        if (array_key_exists('folder', $input) && !is_string($folder)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.string', ['name' => 'folder'])]];
        }
        if (!is_string($input['confirm'] ?? '')) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => Words::say('editions.input.string', ['name' => 'confirm'])]];
        }
        $folderRedirect = $input['folderRedirect'] ?? true;
        $label = $input['label'] ?? null;
        if ($label !== null && !Editions::validLabel($label)) {
            return [422, ['ok' => false, 'reason' => 'edition-label', 'message' => Words::say('editions.label-form', ['max' => Editions::MAX_LABEL])]];
        }
        $to = $input['id'] ?? null;
        if ($to !== null && !Editions::validId($to)) {
            return [422, ['ok' => false, 'reason' => 'edition-id', 'message' => Words::say('editions.rename.id-form')]];
        }
        $redirect = $input['redirect'] ?? true;
        // Its look: what would change, and what stands in the way. It changes nothing, so it waits for no lock.
        if (($input['dryRun'] ?? false) === true) {
            // (Taken off, or renamed, since it was read above: as an edition not there, or another.)
            $row = $this->editions->find($id);
            if ($row === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            if (Editions::changed($key, $row)) {
                return Editions::changedRefusal();
            }
            $to ??= $row['id'];
            $look = ['ok' => true, 'dryRun' => true, 'changes' => $this->changes($row, $to), 'problems' => $this->problems($row, $to), 'redirect' => $redirect];
            if ($folder === null) {
                return [200, $look];
            }
            // Its public folder too (§4.4): what changes, the pages put, what to do after, what stands in the way.
            [$status, $plan] = $this->folders->renameFolderPlan($row, $folder, $folderRedirect);
            if ($status !== 200) {
                return [$status, $plan['report']];
            }
            $report = $plan['report'];
            unset($report['ok']);
            $look['changes'] = array_merge($look['changes'], self::siteChange($report));
            $look['problems'] = array_merge($look['problems'], $report['problems']);
            return [200, $look + ['folderRedirect' => $folderRedirect, 'folder' => $report, 'ready' => $look['problems'] === [] && ($report['ready'] || $report['same'])]];
        }
        return $this->locked($id, $key, fn (array $row): array => $this->renameLocked($row, $label === null ? $row['label'] : trim($label), $to ?? $row['id'], $redirect, $folder, $folderRedirect, $input['confirm'] ?? null, $byOperator, $beforeFiles));
    }

    /** The address of the site a public folder's look says changes (§4.4), as changes says the others: kind site. @return list<array{kind: string, from: string, to: string}> */
    private static function siteChange(array $report): array
    {
        return ($report['same'] ?? true) || !is_string($report['url']['to'] ?? null) ? [] : [['kind' => 'site', 'from' => (string) $report['url']['from'], 'to' => (string) $report['url']['to']]];
    }

    /**
     * Runs $do with the edition's row read again under the server's lock, held alone (editions.md §6):
     * no switch, change of how one is shown, taking one off, nor save runs meanwhile. The row must still
     * be the one the screen showed ($key, Editions::changed): renamed between the check above and the
     * lock, another edition with the id is refused here.
     *
     * @param \Closure(array): array{0: int, 1: array<string, mixed>} $do
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(string $id, ?string $key, \Closure $do): array
    {
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::busy()]];
        }
        try {
            $row = $this->editions->find($id);
            if ($row === null) {
                return [404, ['ok' => false, 'reason' => 'edition-unknown']];
            }
            return Editions::changed($key, $row) ? Editions::changedRefusal() : $do($row);
        } finally {
            $this->editions->unlock($lock);
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function renameLocked(array $row, string $label, string $to, bool $redirect, ?string $folder = null, bool $folderRedirect = true, ?string $confirm = null, bool $byOperator = false, ?\Closure $beforeFiles = null): array
    {
        $problems = $this->problems($row, $to);
        if ($problems !== []) {
            $first = $problems[0];
            return [409, ['ok' => false] + $first];
        }
        if ($folder !== null) {
            // Its public folder (§4.2), looked at again under the lock: nothing is done unless it is ready.
            [$status, $plan] = $this->folders->renameFolderPlan($row, $folder, $folderRedirect);
            if ($status !== 200) {
                return [$status, $plan['report']];
            }
            if (!$plan['report']['same']) {
                return $this->folderLocked($row, $label, $to, $redirect, $plan, $confirm, $byOperator, $beforeFiles);
            }
        }
        $changes = $this->changes($row, $to);
        if ($label === $row['label'] && $to === $row['id']) {
            return [200, ['ok' => true, 'changed' => false, 'changes' => [], 'edition' => $this->editions->describedOne($row), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($row['id'])]];
        }
        try {
            $this->editions->recordRename($row['id'], $to, $label, $redirect);
        } catch (\Throwable $e) {
            error_log('wge: renaming the edition ' . $row['id'] . ' failed: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => Words::say('editions.rename.failed', ['detail' => Db::errorShown($e)])]];
        }
        $now = $this->editions->find($to);
        $written = $this->rewritePrivate($row, $now);
        return [200, ['ok' => true, 'changed' => true, 'changes' => $changes, 'redirect' => $to !== $row['id'] && $redirect, 'edition' => $this->editions->describedOne($now), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($to)] + $written];
    }

    /**
     * A private one's pages name its way of viewing: written again with its new id, still under the lock
     * (as a change of how it is shown writes them), after the rename and its public folder's (stage B's,
     * which moves no file of a private one). The rename stands whatever becomes of it: what to say of it.
     *
     * @return array<string, mixed>
     */
    private function rewritePrivate(array $row, array $now): array
    {
        if ($now['id'] === $row['id'] || !Editions::isPrivate($now) || $this->rewrite === null) {
            return [];
        }
        try {
            $done = ($this->rewrite)($now);
        } catch (\Throwable $e) {
            $done = Db::errorShown($e);
        }
        if (!is_int($done)) {
            error_log('wge: the private edition ' . $now['id'] . ' was renamed, its pages not written again: ' . $done);
        }
        return is_int($done) ? ['rewrote' => $done] : ['notRewritten' => $done, 'message' => Words::say('editions.rename.not-rewritten', ['detail' => $done])];
    }

    /**
     * The rename with its public folder (§4.2): the folder's look ready, the name tag typed (but on the
     * command line), then the files written in the new folder and the ledger in one transaction, its id
     * and name tag with them.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function folderLocked(array $row, string $label, string $to, bool $redirect, array $plan, ?string $confirm, bool $byOperator, ?\Closure $beforeFiles = null): array
    {
        $report = $plan['report'];
        if (!$report['ready']) {
            unset($report['ok']);
            return [409, ['ok' => false, 'reason' => 'not-ready'] + $report];
        }
        if (!$byOperator && $confirm !== $row['label']) {
            return [422, ['ok' => false, 'reason' => 'confirm-needed', 'message' => Words::say('editions.rename.confirm', ['label' => $row['label']])]];
        }
        if ($beforeFiles !== null) {
            $beforeFiles();
        }
        $changes = array_merge($this->changes($row, $to), self::siteChange($report));
        [$status, $done] = $this->folders->renameFolderNow($plan, fn (\Closure $also) => $this->editions->recordRename($row['id'], $to, $label, $redirect, static fn () => $also($to)));
        if ($status !== 200) {
            return [$status, $done];
        }
        $now = $this->editions->find($to);
        // Its id changed with it, a private one's pages are written again as a rename alone writes them,
        // still under the same lock, once its folder is renamed (it moved none of a private one's files).
        $written = $this->rewritePrivate($row, $now);
        return [200, ['ok' => true, 'changed' => true, 'changes' => $changes, 'redirect' => $to !== $row['id'] && $redirect, 'folderRedirect' => $report['redirect'],
            'edition' => $this->editions->describedOne($now), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($to),
            'folderRenamedFrom' => $this->editions->folderRenamedFrom(Editions::stubKeyOf($now))] + $done + $written];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function dropFolder(array $row, string $old): array
    {
        [$status, $reply] = $this->folders->dropFolderRedirect($row, $old);
        if ($status !== 200) {
            return [$status, $reply];
        }
        $now = $this->editions->find($row['id']);
        return [200, $reply + ['edition' => $this->editions->describedOne($now), 'editions' => $this->editions->described(), 'folderRenamedFrom' => $this->editions->folderRenamedFrom(Editions::stubKeyOf($now))]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function drop(array $row, string $old): array
    {
        if (!$this->editions->dropRename($old, $row['id'])) {
            return [404, ['ok' => false, 'reason' => 'redirect-unknown', 'message' => Words::say('editions.redirect.none', ['from' => $old, 'label' => $row['label']])]];
        }
        return [200, ['ok' => true, 'dropped' => $old, 'edition' => $this->editions->describedOne($this->editions->find($row['id'])), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($row['id'])]];
    }

    /**
     * What stands in the way of renaming $row to $to (§3.1): another edition's id, or an old id sent on
     * to another edition (its own old ids it may take back: §3.3, c → a). Each {reason, message}; a
     * rename refused for one answers 409.
     *
     * @return list<array{reason: string, message: string, id?: string}>
     */
    private function problems(array $row, string $to): array
    {
        if ($to === $row['id']) {
            return [];
        }
        $other = $this->editions->find($to);
        if ($other !== null) {
            return [['reason' => 'edition-exists', 'message' => Words::say('editions.rename.id-taken', ['id' => $to, 'label' => $other['label']])]];
        }
        $by = $this->editions->renamedTo($to);
        if ($by !== null && $by !== $row['id']) {
            return [['reason' => 'edition-id-renamed', 'id' => $by, 'message' => Editions::renamedRefusal($to, $this->editions->find($by)['label'] ?? $by)]];
        }
        return [];
    }

    /**
     * The addresses that change (§3.5), each {kind, from, to}: its editor's (/e/<id>/editor/), and a
     * private one's view (/view/<id>/). None when the id stays. The site's own addresses never change
     * here (the root's stay; a folder's are stage B's).
     *
     * @return list<array{kind: string, from: string, to: string}>
     */
    private function changes(array $row, string $to): array
    {
        if ($to === $row['id']) {
            return [];
        }
        $editor = static fn (string $id): string => '/e/' . $id . '/editor/';
        $out = [['kind' => 'editor', 'from' => ($this->editorBase ?? '') . $editor($row['id']), 'to' => ($this->editorBase ?? '') . $editor($to)]];
        if (Editions::isPrivate($row)) {
            $from = $this->editions->viewUrlOf($row);
            $now = $this->editions->viewUrlOf(['id' => $to] + $row);
            if ($from !== null && $now !== null) {
                $out[] = ['kind' => 'view', 'from' => $from, 'to' => $now];
            }
        }
        return $out;
    }
}
