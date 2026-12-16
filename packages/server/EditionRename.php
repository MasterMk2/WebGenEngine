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
    ) {
    }

    /**
     * POST /api/editions/{id}/rename and --edition-rename (§3.1): body {label?, id?, redirect?, dryRun?}
     * or {dropRedirect}. [status, body] as the API answers.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function rename(string $id, mixed $input): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        foreach (array_keys($input) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => $key . ' は使えない項目です（使えるのは label・id・redirect・dryRun・dropRedirect）']];
            }
        }
        foreach (['redirect', 'dryRun'] as $flag) {
            if (!is_bool($input[$flag] ?? false)) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => $flag . ' は true か false です']];
            }
        }
        if ($this->editions->find($id) === null) {
            return [404, ['ok' => false, 'reason' => 'edition-unknown']];
        }
        // 転送をやめる (§3.3): that old id alone, never with a rename.
        if (array_key_exists('dropRedirect', $input)) {
            if (count($input) !== 1 || !Editions::validId($input['dropRedirect'])) {
                return [400, ['ok' => false, 'reason' => 'bad-request', 'message' => 'dropRedirect は、転送をやめる古いアドレスに使う名前だけを送ります']];
            }
            return $this->locked($id, fn (array $row): array => $this->drop($row, $input['dropRedirect']));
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
            $row = $this->editions->find($id);
            $to ??= $row['id'];
            return [200, ['ok' => true, 'dryRun' => true, 'changes' => $this->changes($row, $to), 'problems' => $this->problems($row, $to), 'redirect' => $redirect]];
        }
        return $this->locked($id, fn (array $row): array => $this->renameLocked($row, $label === null ? $row['label'] : trim($label), $to ?? $row['id'], $redirect));
    }

    /**
     * Runs $do with the edition's row read again under the server's lock, held alone (editions.md §6):
     * no switch, change of how one is shown, taking one off, nor save runs meanwhile.
     *
     * @param \Closure(array): array{0: int, 1: array<string, mixed>} $do
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function locked(string $id, \Closure $do): array
    {
        $lock = $this->editions->lock(Editions::LOCK_WAIT_MS);
        if ($lock === null) {
            return [409, ['ok' => false, 'reason' => 'busy', 'message' => Editions::BUSY]];
        }
        try {
            $row = $this->editions->find($id);
            return $row === null ? [404, ['ok' => false, 'reason' => 'edition-unknown']] : $do($row);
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
        return [200, ['ok' => true, 'changed' => true, 'changes' => $changes, 'redirect' => $to !== $row['id'] && $redirect, 'edition' => $this->editions->describedOne($now), 'editions' => $this->editions->described(), 'renamedFrom' => $this->editions->renamedFrom($to)]];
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
