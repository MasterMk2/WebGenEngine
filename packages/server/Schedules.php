<?php
// Pages published at a set time (docs/design/operations.md §2): one schedule per page, holding the
// draft as it was when it was scheduled, so what goes out is what the person saw. Cron (Cron.php)
// publishes those whose time has come, through Api, as "公開" does. Times are milliseconds, as
// elsewhere; people give them as the site's local time ("2026-12-03T10:00" in Asia/Tokyo).
// The table is made only when the first page is scheduled, so a site that never schedules keeps
// its database as it was.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class Schedules
{
    public const TABLE = 'schedules';
    /** The site's time zone when none is set. */
    public const DEFAULT_TIME_ZONE = 'Asia/Tokyo';
    /** How far ahead a page may be scheduled. */
    private const MAX_AHEAD_MS = 5 * 366 * 86_400_000;

    private readonly \DateTimeZone $zone;
    private bool $made = false;

    public function __construct(
        private readonly PDO $db,
        string $timeZone = self::DEFAULT_TIME_ZONE,
    ) {
        if (!self::validTimeZone($timeZone)) {
            throw new \InvalidArgumentException('not a time zone: ' . $timeZone);
        }
        $this->zone = new \DateTimeZone($timeZone);
    }

    /**
     * Whether PHP knows the zone by this name (such as Asia/Tokyo or UTC): its names now, and those
     * kept for older ones (ALL_WITH_BC), so that a zone chosen before is still one after the time zone
     * database renames it (site-settings.md §12).
     */
    public static function validTimeZone(string $name): bool
    {
        return in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    public function timeZone(): string
    {
        return $this->zone->getName();
    }

    /**
     * A local time written YYYY-MM-DDTHH:MM (as an input of type datetime-local gives it; ":SS" may
     * follow), in the site's zone, as milliseconds. Null when it is not a time that exists there
     * (31 February, or an hour skipped when clocks go forward).
     */
    public function parseLocal(string $local): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/D', $local, $m) !== 1) {
            return null;
        }
        $text = "{$m[1]}-{$m[2]}-{$m[3]}T{$m[4]}:{$m[5]}:" . ($m[6] ?? '00');
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $text, $this->zone);
        if ($at === false || $at->format('Y-m-d\TH:i:s') !== $text) {
            return null;
        }
        return $at->getTimestamp() * 1000;
    }

    /** Milliseconds as the site's local time, YYYY-MM-DDTHH:MM. */
    public function local(int $ms): string
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($this->zone)->format('Y-m-d\TH:i');
    }

    /** The site's local date of a time, YYYY-MM-DD (the day a daily backup belongs to). */
    public function localDate(int $ms): string
    {
        return substr($this->local($ms), 0, 10);
    }

    /**
     * Why $at cannot be the time of a schedule made at $now: "past" (not after now) or "too-far"
     * (more than five years ahead). Null when it can.
     */
    public static function problemWith(int $at, int $now): ?string
    {
        if ($at <= $now) {
            return 'past';
        }
        return $at - $now > self::MAX_AHEAD_MS ? 'too-far' : null;
    }

    /** Schedules $page (again, when it was): $source is its draft at $revision. */
    public function set(string $page, int $at, int $revision, string $source, int $now): void
    {
        $this->make();
        $this->db->prepare('INSERT INTO schedules (page, at, revision, source, made_at, failed) VALUES (?, ?, ?, ?, ?, NULL)
            ON CONFLICT(page) DO UPDATE SET at = excluded.at, revision = excluded.revision, source = excluded.source, made_at = excluded.made_at, failed = NULL')
            ->execute([$page, $at, $revision, $source, $now]);
    }

    /** Takes the schedule of $page away; false when it had none. */
    public function remove(string $page): bool
    {
        if (!$this->exists()) {
            return false;
        }
        $q = $this->db->prepare('DELETE FROM schedules WHERE page = ?');
        $q->execute([$page]);
        return $q->rowCount() > 0;
    }

    /**
     * Takes the schedule of $page away if it is still the one for $at and has not failed: run inside
     * the write lock of the publish, so a cancel and the publish never both happen.
     */
    public function claim(string $page, int $at): bool
    {
        $q = $this->db->prepare('DELETE FROM schedules WHERE page = ? AND at = ? AND failed IS NULL');
        $q->execute([$page, $at]);
        return $q->rowCount() === 1;
    }

    /** Keeps the schedule of $page, marked with why it could not be published; it is not tried again. */
    public function fail(string $page, string $reason): void
    {
        if ($this->exists()) {
            $this->db->prepare('UPDATE schedules SET failed = ? WHERE page = ?')->execute([$reason, $page]);
        }
    }

    /**
     * Whether any has its time come and has not failed (due() without reading them): what a ping asks
     * before it leaves the publishing for after its answer (Api::catchUp, operations.md §1.2.1).
     */
    public function hasDue(int $now): bool
    {
        if (!$this->exists()) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM schedules WHERE failed IS NULL AND at <= ? LIMIT 1');
        $q->execute([$now]);
        return $q->fetchColumn() !== false;
    }

    /**
     * Those whose time has come and that have not failed, the earliest first, at most $limit.
     *
     * @return list<array{page: string, at: int, revision: int, source: string, madeAt: int}>
     */
    public function due(int $now, int $limit): array
    {
        if (!$this->exists()) {
            return [];
        }
        // A number in the text: a bound one is quoted, and MySQL takes no quoted LIMIT (docs/design/mysql.md §1.3).
        $q = $this->db->prepare('SELECT page, at, revision, source, made_at FROM schedules WHERE failed IS NULL AND at <= ? ORDER BY at, page LIMIT ' . $limit);
        $q->execute([$now]);
        return array_map(static fn (array $r): array => ['page' => (string) $r['page'], 'at' => (int) $r['at'], 'revision' => (int) $r['revision'], 'source' => (string) $r['source'], 'madeAt' => (int) $r['made_at']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Every schedule, the earliest first, without the sources.
     *
     * @return list<array{page: string, at: int, revision: int, madeAt: int, failed: string|null}>
     */
    public function all(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $rows = $this->db->query('SELECT page, at, revision, made_at, failed FROM schedules ORDER BY at, page')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => [
            'page' => (string) $r['page'],
            'at' => (int) $r['at'],
            'revision' => (int) $r['revision'],
            'madeAt' => (int) $r['made_at'],
            'failed' => $r['failed'] === null ? null : (string) $r['failed'],
        ], $rows);
    }

    /** Whether $page has a schedule (failed ones too). */
    public static function has(PDO $db, string $page): bool
    {
        if (!self::tableIn($db)) {
            return false;
        }
        $q = $db->prepare('SELECT 1 FROM schedules WHERE page = ?');
        $q->execute([$page]);
        return $q->fetchColumn() !== false;
    }

    private function exists(): bool
    {
        return $this->made || ($this->made = self::tableIn($this->db));
    }

    private static function tableIn(PDO $db): bool
    {
        $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([self::TABLE]);
        return $q->fetchColumn() !== false;
    }

    // "page": the page's id. "at": when, in ms. "revision" and "source": the draft that was scheduled.
    // "failed": why it could not be published at its time (null while it waits).
    private function make(): void
    {
        if ($this->exists()) {
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS schedules (
            page TEXT PRIMARY KEY REFERENCES pages(id),
            at INTEGER NOT NULL,
            revision INTEGER NOT NULL,
            source TEXT NOT NULL,
            made_at INTEGER NOT NULL,
            failed TEXT
        )');
        $this->made = true;
    }
}
