<?php
// Renaming an edition, stage A (docs/design/edition-rename.md §3): its name tag and its id, the address
// name of its editor (/e/<id>/) and of its private view (/view/<id>/), on a server on its own. Nothing
// of the published site moves: its data folder stays, and the site's addresses are the folders'
// (archive_path, edition_folders.folder), which a rename does not touch (stage B, §4). The old id may go
// on sending to the new one (edition_renames) or be let go at once (its addresses then lead nowhere).
// Under the server's lock, held alone, as a switch's; its look first (dryRun) takes no lock.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class EditionRename
{
    /** The keys of the body (§3.1); stage B's folder is not one of them yet. */
    private const KEYS = ['label', 'id', 'redirect', 'dryRun', 'dropRedirect'];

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
    ) {
    }

    /**
     * POST /api/editions/{id}/rename and --edition-rename (§3.1): body {label?, id?, redirect?, dryRun?}
     * or {dropRedirect}. [status, body] as the API answers. $key: what the screen was given with the
     * edition it showed (the list's row, X-WGE-Edition-Key; edition-rename.md §3.4, §8.2): another
     * edition with the id now is refused (409 edition-changed), checked under the lock (its look: as it
     * reads). Null (the command line): as before.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function rename(string $id, mixed $input, ?string $key = null): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        foreach (array_keys($input) as $name) {
            if (!in_array($name, self::KEYS, true)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => $name . ' は使えない項目です（使えるのは label・id・redirect・dryRun・dropRedirect）']];
            }
        }
        foreach (['redirect', 'dryRun'] as $flag) {
            if (!is_bool($input[$flag] ?? false)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => $flag . ' は true か false です']];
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
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'dropRedirect は、転送をやめる古いアドレスに使う名前だけを送ります']];
            }
            return $this->locked($id, $key, fn (array $row): array => $this->drop($row, $input['dropRedirect']));
        }
        if (!array_key_exists('label', $input) && !array_key_exists('id', $input)) {
            return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => '変更する表示名（label）かアドレスに使う名前（id）を送ります']];
        }
        $label = $input['label'] ?? null;
        if ($label !== null && !Editions::validLabel($label)) {
            return [422, ['ok' => false, 'reason' => 'edition-label', 'message' => '表示名は 1 行で、' . Editions::MAX_LABEL . ' 文字までにしてください']];
        }
        $to = $input['id'] ?? null;
        if ($to !== null && !Editions::validId($to)) {
            return [422, ['ok' => false, 'reason' => 'edition-id', 'message' => 'アドレスに使う名前は英小文字・数字・ハイフンで、32 文字までにしてください（例: 2027）']];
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
            return [200, ['ok' => true, 'dryRun' => true, 'changes' => $this->changes($row, $to), 'problems' => $this->problems($row, $to), 'redirect' => $redirect]];
        }
        return $this->locked($id, $key, fn (array $row): array => $this->renameLocked($row, $label === null ? $row['label'] : trim($label), $to ?? $row['id'], $redirect));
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
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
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
    private function renameLocked(array $row, string $label, string $to, bool $redirect): array
    {
        $problems = $this->problems($row, $to);
        if ($problems !== []) {
            $first = $problems[0];
            return [409, ['ok' => false] + $first];
        }
        $changes = $this->changes($row, $to);
        if ($label === $row['label'] && $to === $row['id']) {
            return [200, ['ok' => true, 'changed' => false, 'changes' => [], 'edition' => $this->editions->describedOne($row), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($row['id'])]];
        }
        try {
            $this->editions->recordRename($row['id'], $to, $label, $redirect);
        } catch (\Throwable $e) {
            error_log('wge: renaming the edition ' . $row['id'] . ' failed: ' . $e->getMessage());
            return [500, ['ok' => false, 'reason' => 'storage', 'message' => '名前を変更できませんでした（何も変更していません）: ' . Db::errorShown($e)]];
        }
        $now = $this->editions->find($to);
        // A private one's pages name its way of viewing: written again with the new id, still under the
        // lock (as a change of how it is shown writes them). The rename stands whatever becomes of it.
        $written = [];
        if ($to !== $row['id'] && Editions::isPrivate($now) && $this->rewrite !== null) {
            try {
                $done = ($this->rewrite)($now);
            } catch (\Throwable $e) {
                $done = Db::errorShown($e);
            }
            $written = is_int($done) ? ['rewrote' => $done] : ['notRewritten' => $done, 'message' => '名前は変更しましたが、非公開のページを書き直せませんでした（ページの中の「関係者に見せる」のアドレスが古いままです）。もう一度公開するか、サーバー管理者に連絡してください: ' . $done];
            if (!is_int($done)) {
                error_log('wge: the private edition ' . $to . ' was renamed, its pages not written again: ' . $done);
            }
        }
        return [200, ['ok' => true, 'changed' => true, 'changes' => $changes, 'redirect' => $to !== $row['id'] && $redirect, 'edition' => $this->editions->describedOne($now), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($to)] + $written];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function drop(array $row, string $old): array
    {
        if (!$this->editions->dropRename($old, $row['id'])) {
            return [404, ['ok' => false, 'reason' => 'redirect-unknown', 'message' => '「' . $old . '」から「' . $row['label'] . '」への転送はありません']];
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
            return [['reason' => 'edition-exists', 'message' => '「' . $to . '」は、エディション「' . $other['label'] . '」がアドレスに使っています。別の名前にしてください']];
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
