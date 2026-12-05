<?php
// A site's design (docs/design/design.md): the fonts admins choose on the screen, kept in SQLite and
// laid over the operator's theme (WGE_DATA/theme.json, or the default one). There is one draft, and
// the versions published; the newest one not taken back is live. The tables are made by the first
// save, so a site whose design was never touched keeps the database, the answers and the pages it
// had. Who may do what is decided in front of Api (Standalone::ROUTES: admins; a front's relay).

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\Fonts;
use WebGenEngine\Source\RenderError;
use WebGenEngine\Source\Renderer;

final class Design
{
    /** The draft: one row. */
    private const DRAFT = 'design_draft';
    /** The versions published, numbered from 1; one taken back keeps its row, with when. */
    private const VERSIONS = 'design_versions';
    /** How many versions the screen is given, the newest first. */
    private const HISTORY = 20;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        /** The operator's theme (theme.json, or the default one), checked by the entry */
        private readonly array $theme,
        private readonly Fonts $fonts,
        /** schema.json, to check a theme with a design on it as the renderer does */
        private readonly array $schema,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** As the entries make it: over the operator's theme (null: the default one), from the source package's files. */
    public static function open(PDO $db, string $source, ?array $theme): self
    {
        $read = static fn (string $file): array => json_decode((string) file_get_contents($source . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        return new self($db, $theme ?? $read('theme.default.json'), Fonts::fromFile($source), $read('schema.json'));
    }

    /**
     * The theme pages are written with: the operator's with the live design on it. Read from the
     * database each time, so a restore or another request's publish is seen at once. A design that
     * makes no theme with the operator's (a theme.json changed since) is passed over, never an error.
     */
    public function theme(): array
    {
        $live = $this->live();
        if ($live === null) {
            return $this->theme;
        }
        $theme = $this->fonts->apply($this->theme, $live['design']);
        if ($this->themeProblem($theme) !== null) {
            error_log('wge: the published design does not go with theme.json; the theme is used as it is');
            return $this->theme;
        }
        return $theme;
    }

    /** @return array{key: string, message: string}|null the first problem of a theme, as the renderer finds it */
    private function themeProblem(array $theme): ?array
    {
        try {
            Renderer::validateTheme($this->schema, $theme);
            return null;
        } catch (RenderError $e) {
            return ['key' => $e->key, 'message' => $e->getMessage()];
        }
    }

    /** @return array{n: int, design: array, at: int, actor: string}|null */
    public function live(): ?array
    {
        if (!$this->made()) {
            return null;
        }
        $row = $this->db->query('SELECT n, design, published_at, actor FROM ' . self::VERSIONS . ' WHERE undone_at IS NULL ORDER BY n DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['n' => (int) $row['n'], 'design' => self::decode((string) $row['design']), 'at' => (int) $row['published_at'], 'actor' => (string) $row['actor']];
    }

    /**
     * What the admins' screen shows: the operator's theme (the fonts before any design), the draft,
     * the live version and the newest versions. A design comes as {"fonts": {slot: id}}.
     */
    public function state(): array
    {
        $live = $this->live();
        $history = [];
        if ($this->made()) {
            $q = $this->db->query('SELECT n, design, published_at, actor, undone_at FROM ' . self::VERSIONS . ' ORDER BY n DESC LIMIT ' . self::HISTORY);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $history[] = ['n' => (int) $row['n'], 'design' => self::out(self::decode((string) $row['design'])), 'at' => (int) $row['published_at'], 'actor' => (string) $row['actor'], 'undoneAt' => $row['undone_at'] === null ? null : (int) $row['undone_at']];
            }
        }
        return [
            'theme' => $this->theme,
            'draft' => $this->draftOut($this->draft($live)),
            'live' => $this->liveOut($live),
            'history' => $history,
        ];
    }

    /**
     * Saves the draft over the one of revision $base. Answers as PageStore does: "conflict" with the
     * draft there is now, "invalid" with the first problem (Fonts::check).
     */
    public function saveDraft(mixed $design, mixed $base, string $actor): array
    {
        if (!is_int($base)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        $problem = $this->fonts->check($design);
        if ($problem !== null) {
            return ['ok' => false, 'reason' => 'invalid', 'problem' => $problem];
        }
        return $this->locked(function () use ($design, $base, $actor): array {
            $draft = $this->draft($this->live());
            if ($draft['revision'] !== $base) {
                return ['ok' => false, 'reason' => 'conflict', 'draft' => $this->draftOut($draft)];
            }
            $this->make();
            $kept =['design' => $this->normal($design), 'revision' => $base + 1, 'savedAt' => ($this->now)(), 'actor' => $actor];
            $this->db->prepare('INSERT OR REPLACE INTO ' . self::DRAFT . ' (id, design, revision, saved_at, actor) VALUES (1, ?, ?, ?, ?)')
                ->execute([self::encode($kept['design']), $kept['revision'], $kept['savedAt'], $actor]);
            return ['ok' => true, 'draft' => $this->draftOut($kept)];
        });
    }

    /**
     * Makes the draft of revision $revision live. "stale" when the draft moved on since, "same" when
     * it is what is live already (nothing would change), "theme" when it makes no theme with the
     * operator's. The caller writes the site again.
     */
    public function publish(mixed $revision, string $actor): array
    {
        if (!is_int($revision)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        return $this->locked(function () use ($revision, $actor): array {
            $live = $this->live();
            $draft = $this->draft($live);
            if ($draft['revision'] !== $revision) {
                return ['ok' => false, 'reason' => 'stale', 'draft' => $this->draftOut($draft)];
            }
            if ($draft['design'] === ($live === null ? $this->normal([]) : $live['design'])) {
                return ['ok' => false, 'reason' => 'same'];
            }
            // With the operator's theme it must still be a theme (four stylesheets there leave no room for Google's).
            $problem = $this->themeProblem($this->fonts->apply($this->theme, $draft['design']));
            if ($problem !== null) {
                return ['ok' => false, 'reason' => 'theme', 'problem' => $problem];
            }
            $n = (int) $this->db->query('SELECT COALESCE(MAX(n), 0) + 1 FROM ' . self::VERSIONS)->fetchColumn();
            $this->db->prepare('INSERT INTO ' . self::VERSIONS . ' (n, design, published_at, actor) VALUES (?, ?, ?, ?)')
                ->execute([$n, self::encode($draft['design']), ($this->now)(), $actor]);
            return ['ok' => true, 'live' => $this->liveOut($this->live())];
        });
    }

    /**
     * Takes the live version $n back: the version before it is live again, or none (the operator's
     * theme as it is). "not-live" when $n is not the live one (another admin moved it meanwhile).
     * The draft stays, so it can be published again. The caller writes the site again.
     */
    public function undo(mixed $n): array
    {
        if (!is_int($n)) {
            return ['ok' => false, 'reason' => 'bad-request'];
        }
        if (!$this->made()) {
            return ['ok' => false, 'reason' => 'not-live'];
        }
        return $this->locked(function () use ($n): array {
            if (($this->live()['n'] ?? null) !== $n) {
                return ['ok' => false, 'reason' => 'not-live'];
            }
            $this->db->prepare('UPDATE ' . self::VERSIONS . ' SET undone_at = ? WHERE n = ?')->execute([($this->now)(), $n]);
            return ['ok' => true, 'live' => $this->liveOut($this->live())];
        });
    }

    // ------------------------------------------------------------ a copy of an edition (editions.md §8)

    /**
     * What a copy of an edition takes of its design: the live one, or where none is live the draft,
     * as kept (JSON); null where it has neither. Read only: the tables are not made for it.
     *
     * @return array{live: bool, design: string}|null
     */
    public static function forCopy(PDO $db): ?array
    {
        $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([self::VERSIONS]);
        if ($q->fetchColumn() === false) {
            return null;
        }
        $live = $db->query('SELECT design FROM ' . self::VERSIONS . ' WHERE undone_at IS NULL ORDER BY n DESC LIMIT 1')->fetchColumn();
        if ($live !== false) {
            return ['live' => true, 'design' => (string) $live];
        }
        $draft = $db->query('SELECT design FROM ' . self::DRAFT . ' WHERE id = 1')->fetchColumn();
        return $draft === false ? null : ['live' => false, 'design' => (string) $draft];
    }

    /**
     * A new edition's design, copied (forCopy): a live one is its version 1, live; a draft is its
     * draft. Who published or saved it is not said: no one did, there.
     *
     * @param array{live: bool, design: string} $copied
     */
    public static function startWith(PDO $db, array $copied, int $now): void
    {
        self::makeTables($db);
        $design = self::encode(self::decode($copied['design']));
        if ($copied['live']) {
            $db->prepare('INSERT INTO ' . self::VERSIONS . " (n, design, published_at, actor) VALUES (1, ?, ?, '')")->execute([$design, $now]);
            return;
        }
        $db->prepare('INSERT INTO ' . self::DRAFT . " (id, design, revision, saved_at, actor) VALUES (1, ?, 1, ?, '')")->execute([$design, $now]);
    }

    // ------------------------------------------------------------ inside

    private function made(): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([self::VERSIONS]);
        return $q->fetchColumn() !== false;
    }

    private function make(): void
    {
        self::makeTables($this->db);
    }

    private static function makeTables(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS design_draft (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            design TEXT NOT NULL,
            revision INTEGER NOT NULL,
            saved_at INTEGER NOT NULL,
            actor TEXT NOT NULL DEFAULT \'\'
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS design_versions (
            n INTEGER PRIMARY KEY,
            design TEXT NOT NULL,
            published_at INTEGER NOT NULL,
            actor TEXT NOT NULL DEFAULT \'\',
            undone_at INTEGER
        )');
    }

    /** Decided and written under SQLite's write lock, so two admins never both pass the same check. */
    private function locked(\Closure $work): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The draft, or the live design as revision 0 while none was saved.
     *
     * @return array{design: array, revision: int, savedAt: int|null, actor: string}
     */
    private function draft(?array $live): array
    {
        $row = $this->made() ? $this->db->query('SELECT design, revision, saved_at, actor FROM ' . self::DRAFT . ' WHERE id = 1')->fetch(PDO::FETCH_ASSOC) : false;
        if ($row === false) {
            return ['design' => $live === null ? $this->normal([]) : $live['design'], 'revision' => 0, 'savedAt' => null, 'actor' => ''];
        }
        return ['design' => self::decode((string) $row['design']), 'revision' => (int) $row['revision'], 'savedAt' => (int) $row['saved_at'], 'actor' => (string) $row['actor']];
    }

    /** A checked design with its slots in their order: {"fonts": {slot: id}}. */
    private function normal(mixed $design): array
    {
        $fonts = [];
        foreach ($this->fonts->slots() as $slot) {
            if (is_array($design) && is_array($design['fonts'] ?? null) && is_string($design['fonts'][$slot] ?? null)) {
                $fonts[$slot] = $design['fonts'][$slot];
            }
        }
        return ['fonts' => $fonts];
    }

    private static function encode(array $design): string
    {
        return json_encode(self::out($design), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** A design as kept; one that cannot be read is none (the theme as it is), never an error. */
    private static function decode(string $json): array
    {
        $d = json_decode($json, true);
        return ['fonts' => is_array($d) && is_array($d['fonts'] ?? null) ? $d['fonts'] : []];
    }

    /** As JSON gives it: the fonts an object even when empty. */
    private static function out(array $design): array
    {
        return ['fonts' => (object) $design['fonts']];
    }

    private function draftOut(array $draft): array
    {
        return ['design' => self::out($draft['design'])] + $draft;
    }

    private function liveOut(?array $live): ?array
    {
        return $live === null ? null : ['design' => self::out($live['design'])] + $live;
    }
}
