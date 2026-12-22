<?php
// Taking a WordPress export in (docs/design/wp-import.md): its posts become the blog's drafts and
// its pages the site's, never published. A check first says what would be made and what not, and
// changes nothing; the import itself decides everything first, then writes it all in one
// transaction (nothing is left half done), and keeps its report. What was taken in is remembered by
// WordPress's guid, so the same file taken in twice makes nothing twice. Pictures are never fetched
// (WpContent). The blog's categories and tags are made from the file's and given to its posts
// (Taxonomy, §8). The forms of Contact Form 7, when the browser sends what it made of them, are put
// where the pages show them (ImportForms; wp-plugin-data.md §2.5). Answers the ways in of the site
// on its own (Standalone, admins only) and the command line.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\Node;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;

require_once __DIR__ . '/Words.php';

final class ImportRefused extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}

/** A request of an import in steps whose time is up: what it converted is kept, the next goes on (ImportSteps). */
final class ImportPaused extends \RuntimeException
{
}

/**
 * An import done in steps where a request's time is short (docs/design/wp-import.md §13): the
 * installer found the server's time limit (Limits), and an export of many pages may take longer to
 * read and convert than one request may run. Each request goes through the request sent first again
 * (kept as it was sent, every check again), reads the file, plans it, and converts the pages its time
 * allows (two thirds of the limit), after those the requests before converted (kept, as they were
 * made); the last writes everything in one transaction, as an import at once does. Nothing of the
 * site is written before it: given up halfway, nothing is left but this folder, cleared.
 *
 * Kept in a folder of the data folder (WpImport's $steps, import-steps/; no backup nor export copies
 * it), one folder an import, named by its mark (16 random bytes as hex): the request (request.json),
 * what is known of it (step.json: whose it is, when it last went on, what decides how its pages are
 * made, how many are done of how many, the converter's counters; the first request's memory_limit and
 * time, which the requests after take as theirs; the run being written, while it is), and the pages each request converted
 * (part-N.bin, JSON: no unserialize() in WGE, test-php-serialized.php). The owner's alone (0700, 0600). One import
 * goes on at a time: one lock over the folder for each request (another request meanwhile is refused,
 * never waited for), and a new import refused while another admin's goes on (the same admin's is
 * given up: the screen opened again). Its mark is its admin's alone: another's, one given up or gone
 * are the same "unknown". One not gone on for STALE_MS is cleared when the import's screen is opened
 * or another import starts.
 */
final class ImportSteps
{
    /** A mark, as the ways in read it. */
    public const ID = '[0-9a-f]{32}';
    /** An import not gone on for so long (a browser closed) is cleared. */
    public const STALE_MS = 900_000;
    /** A request's time where the record of the limits is gone meanwhile (Limits::seconds). */
    public const SECONDS = 20.0;
    /**
     * A request's time at most (the review of #319, M2): a CDN or a front may stop a request at 100
     * seconds whatever the server's limit is; two thirds of 300 would be past it.
     */
    public const MAX_SECONDS = 25.0;
    /** What the refusals of an import in steps say, by their keys. */
    public const UNKNOWN = 'import.steps.unknown';
    private const RUNNING = 'import.steps.running';
    /** Under the lock another request holds, whose it is not known here: the same admin's sent again, or another's at this moment (between requests, clear() tells another's import apart). */
    private const AT_WORK = 'import.steps.at-work';
    private const BUSY = 'import.steps.changed';
    public const MEMORY = 'import.steps.memory';
    private const LOCK = '.lock';
    private const REQUEST = 'request.json';
    private const META = 'step.json';
    private const PART = 'part-%d.bin';

    /** @var array<int, array{id: string, key: string, outcome: array}>|null the pages converted, by their place in the plan (begin) */
    private ?array $records = null;
    /** @var array<int, array{id: string, key: string, outcome: array}> those this request converted */
    private array $fresh = [];
    private int $converted = 0;
    private bool $resumed = false;
    /** The converter's counters after this request's last page (WpContent::fileState). */
    private ?array $state = null;
    private readonly float $started;

    /**
     * @param resource $lock
     * @param array{v: int, actor: string, touched: int, fingerprint: ?string, done: int, total: int, parts: int, state: ?array, memory: string, at: int, writing: ?array{0: int, 1: int}} $meta
     */
    private function __construct(
        private readonly string $dir,
        private readonly string $id,
        private $lock,
        private array $meta,
        private readonly \Closure $now,
        private readonly float $seconds,
        private readonly ?int $pages,
    ) {
        $this->started = microtime(true);
        // What is kept between the requests is written whole even when the browser goes.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
    }

    public function __destruct()
    {
        $this->unlock();
    }

    /**
     * A new import in steps: $body kept for the requests after, with this request's memory_limit
     * ($memory) and time, which decide how its pages are made (memory(), at()). Refused while another
     * admin's goes on (or a request of one runs: the lock); the same admin's before is given up.
     */
    public static function start(string $dir, string $body, string $actor, \Closure $now, float $seconds, ?int $pages, string $memory): self
    {
        $lock = self::lock($dir);
        try {
            self::clear($dir, $now, $actor);
            $id = bin2hex(random_bytes(16));
            $folder = $dir . '/' . $id;
            if (!@mkdir($folder, 0700)) {
                throw new \RuntimeException('the folder of an import in steps could not be made');
            }
            @chmod($folder, 0700);
            self::write($folder . '/' . self::REQUEST, $body);
            $at = $now();
            $meta = ['v' => 2, 'actor' => $actor, 'touched' => $at, 'fingerprint' => null, 'done' => 0, 'total' => 0, 'parts' => 0, 'state' => null, 'memory' => $memory, 'at' => $at, 'writing' => null];
            self::write($folder . '/' . self::META, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            if (isset($folder) && is_dir($folder)) {
                self::remove($folder);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            throw $e;
        }
        return new self($dir, $id, $lock, $meta, $now, $seconds, $pages);
    }

    /** The import of $mark, $actor's and not left too long; null: none such (one too old is cleared). */
    public static function resume(string $dir, string $mark, string $actor, \Closure $now, float $seconds, ?int $pages): ?self
    {
        if (preg_match('/^' . self::ID . '$/D', $mark) !== 1 || !is_dir($dir) || is_link($dir)) {
            return null;
        }
        $lock = self::lock($dir);
        $folder = $dir . '/' . $mark;
        $meta = is_dir($folder) && !is_link($folder) ? self::meta($folder) : null;
        if ($meta !== null && self::stale($meta, $now)) {
            self::remove($folder);
            $meta = null;
        }
        if ($meta === null || !hash_equals($meta['actor'], $actor)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return null;
        }
        return new self($dir, $mark, $lock, $meta, $now, $seconds, $pages);
    }

    /** Clears the imports left longer than STALE_MS, unless a request of one runs (it is left to the next time). */
    public static function sweep(string $dir, \Closure $now): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        try {
            $lock = self::lock($dir);
        } catch (\Throwable) {
            return;
        }
        self::clear($dir, $now, null);
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function id(): string
    {
        return $this->id;
    }

    /** The first request's memory_limit, which the requests after take as theirs (what it decides). */
    public function memory(): string
    {
        return $this->meta['memory'];
    }

    /** The first request's time (ms): "today" for a post of no date, in every request. */
    public function at(): int
    {
        return $this->meta['at'];
    }

    /** The run being written and its time, kept before its COMMIT (writing), or null. @return array{0: int, 1: int}|null */
    public function writing(): ?array
    {
        return $this->meta['writing'];
    }

    /**
     * Before the transaction that writes it all is committed: its run and time kept, so that the same
     * request sent again (one stopped at its time limit after COMMIT) answers what was written, not
     * writing it twice nor saying nothing was made (WpImport::resume).
     */
    public function toWrite(int $run, int $at): void
    {
        $this->meta['writing'] = [$run, $at];
        self::write($this->folder() . '/' . self::META, json_encode($this->meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** The run kept was not committed (taken back): written again as before. */
    public function notWritten(): void
    {
        $this->meta['writing'] = null;
    }

    /** The request sent first, as it was kept (a link in its place is not read through). */
    public function body(): string
    {
        $file = $this->folder() . '/' . self::REQUEST;
        $body = is_link($file) ? false : @file_get_contents($file);
        if (!is_string($body)) {
            throw new \RuntimeException('the request of an import in steps could not be read');
        }
        return $body;
    }

    /**
     * Where the conversion starts: what decides how the pages are made ($fingerprint) must be what it
     * was at the first request, or what was kept is not used (refused, to be started again). $total:
     * the pages to convert.
     */
    public function begin(string $fingerprint, int $total): void
    {
        if ($this->meta['fingerprint'] === null) {
            $this->meta['fingerprint'] = $fingerprint;
            $this->meta['total'] = $total;
        } elseif (!hash_equals($this->meta['fingerprint'], $fingerprint)) {
            throw new ImportRefused(409, 'import-busy', Words::say(self::BUSY));
        }
        $this->records = $this->parts();
    }

    /** The outcome of the page at $n of the plan converted by a request before, or null. */
    public function taken(int $n, string $id, string $key): ?array
    {
        $r = $this->records[$n] ?? null;
        if ($r === null) {
            return null;
        }
        if ($r['id'] !== $id || $r['key'] !== $key) {
            throw new ImportRefused(409, 'import-busy', Words::say(self::BUSY));
        }
        return $r['outcome'];
    }

    /**
     * Before a page is converted here: the request's time up (after one page at least, so that each
     * request goes on), it stops (ImportPaused); the first, the converter given the counters the
     * request before left.
     */
    public function next(WpContent $content): void
    {
        if ($this->converted > 0 && $this->due(1.0)) {
            throw new ImportPaused('the time of this request is up');
        }
        if (!$this->resumed) {
            $this->resumed = true;
            if (is_array($this->meta['state'])) {
                $content->resumeFile($this->meta['state']);
            }
        }
        $this->converted++;
    }

    /** A page converted here, kept. */
    public function keep(int $n, string $id, string $key, array $outcome, WpContent $content): void
    {
        $this->records[$n] = $this->fresh[$n] = ['id' => $id, 'key' => $key, 'outcome' => $outcome];
        $this->state = $content->fileState();
    }

    /**
     * Before everything is written: a request that converted pages for half its time and more leaves
     * the writing to the next one (it reads what is kept, converts nothing, and writes).
     */
    public function beforeWrite(): void
    {
        if ($this->converted > 0 && $this->due(0.5)) {
            throw new ImportPaused('the writing is left to the next request');
        }
    }

    /**
     * What this request converted, kept (a part of its own, then what is known of the import, each
     * written whole); the answer that says there is more.
     *
     * @return array{more: true, step: string, done: int, total: int}
     */
    public function pause(): array
    {
        $folder = $this->folder();
        if ($this->fresh !== []) {
            self::write($folder . '/' . sprintf(self::PART, $this->meta['parts']), json_encode($this->fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->meta['parts']++;
            $this->meta['state'] = $this->state;
        }
        $this->meta['done'] = count($this->records ?? []);
        $this->meta['touched'] = ($this->now)();
        self::write($folder . '/' . self::META, json_encode($this->meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->fresh = [];
        $answer = ['more' => true, 'step' => $this->id, 'done' => $this->meta['done'], 'total' => $this->meta['total']];
        $this->unlock();
        return $answer;
    }

    /** Taken in, refused, failed or cancelled: what was kept is gone. */
    public function end(): void
    {
        if (is_dir($this->folder())) {
            self::remove($this->folder());
        }
        $this->unlock();
    }

    private function due(float $share): bool
    {
        return ($this->pages !== null && $this->converted >= $this->pages) || microtime(true) - $this->started >= $this->seconds * $share;
    }

    private function folder(): string
    {
        return $this->dir . '/' . $this->id;
    }

    private function unlock(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
        $this->lock = null;
    }

    /**
     * The pages the requests before converted, as kept: each part read back as JSON (its records' numbers, keys of the
     * object or list it writes, come back as integers), every
     * record of the shape this writes, within the plan; else it failed (said as an import that failed).
     *
     * @return array<int, array{id: string, key: string, outcome: array}>
     */
    private function parts(): array
    {
        $records = [];
        $sentences = [];
        for ($i = 0; $i < $this->meta['parts']; $i++) {
            $file = $this->folder() . '/' . sprintf(self::PART, $i);
            $bytes = is_link($file) ? false : @file_get_contents($file);
            $part = is_string($bytes) ? json_decode($bytes, true, 64) : null;
            if (!is_array($part)) {
                throw new \RuntimeException('a part of an import in steps could not be read');
            }
            unset($bytes);
            // Each let go of as it is taken: a part may hold nearly all the pages, and is not in memory twice.
            foreach (array_keys($part) as $n) {
                $r = $part[$n];
                unset($part[$n]);
                if (!is_int($n) || $n < 0 || isset($records[$n]) || !self::record($r)) {
                    throw new \RuntimeException('a part of an import in steps is not as written');
                }
                // A note's sentence with nothing of the old site's in it: one array for all that say it, as
                // the converter makes them (WpContent::note(); a site has thousands).
                foreach ($r['outcome']['made']['notes'] ?? [] as $at => $note) {
                    $kept = $note['message'] ?? null;
                    if (is_array($kept) && is_string($kept['word'] ?? null) && ($kept['with'] ?? null) === [] && $kept === ($sentences[$kept['word']] ??= $kept)) {
                        $r['outcome']['made']['notes'][$at]['message'] = $sentences[$kept['word']];
                    }
                }
                $records[$n] = $r;
            }
        }
        if (count($records) !== $this->meta['done'] || count($records) > $this->meta['total']) {
            throw new \RuntimeException('an import in steps has not the pages it says');
        }
        return $records;
    }

    private static function record(mixed $r): bool
    {
        if (!is_array($r) || !is_string($r['id'] ?? null) || !is_string($r['key'] ?? null) || !is_array($r['outcome'] ?? null)) {
            return false;
        }
        $o = $r['outcome'];
        if (isset($o['skip'])) {
            return is_string($o['skip']) && count($o) === 1;
        }
        $made = $o['made'] ?? null;
        return is_bool($o['tableLeft'] ?? null) && is_array($made) && is_string($made['source'] ?? null) && is_array($made['notes'] ?? null) && is_array($made['images'] ?? null)
            && (!array_key_exists('forms', $made) || self::formRefs($made['forms']));
    }

    /** The forms a page made shows, as WpContent keeps them (its formRefs). */
    private static function formRefs(mixed $refs): bool
    {
        if (!is_array($refs) || !array_is_list($refs)) {
            return false;
        }
        foreach ($refs as $r) {
            if (!is_array($r) || count($r) !== 4 || !is_bool($r['placed'] ?? null) || !array_key_exists('id', $r) || !array_key_exists('name', $r) || !array_key_exists('kind', $r)
                || ($r['placed'] ? !is_int($r['id']) || !is_string($r['name']) || $r['kind'] !== null : ($r['id'] !== null && !is_int($r['id'])) || $r['name'] !== null || !is_string($r['kind']))) {
                return false;
            }
        }
        return true;
    }

    /** The lock over the folder (made if need be), taken at once or refused. @return resource */
    private static function lock(string $dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('the folder of the imports in steps could not be made');
        }
        if (is_link($dir) || is_link($dir . '/' . self::LOCK)) {
            throw new \RuntimeException('the folder of the imports in steps is a link');
        }
        $lock = @fopen($dir . '/' . self::LOCK, 'c');
        if ($lock === false) {
            throw new \RuntimeException('the lock of the imports in steps could not be opened');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new ImportRefused(409, 'import-running', Words::say(self::AT_WORK));
        }
        return $lock;
    }

    /**
     * Under the lock: the imports left too long (and folders not as written) cleared; with $actor (a
     * new import), that admin's own given up, and another admin's still going refuses it.
     */
    private static function clear(string $dir, \Closure $now, ?string $actor): void
    {
        $other = false;
        foreach (scandir($dir) ?: [] as $name) {
            $folder = $dir . '/' . $name;
            if (preg_match('/^' . self::ID . '$/D', $name) !== 1 || is_link($folder) || !is_dir($folder)) {
                continue;
            }
            $meta = self::meta($folder);
            if ($meta === null || self::stale($meta, $now) || ($actor !== null && hash_equals($meta['actor'], $actor))) {
                self::remove($folder);
            } else {
                $other = true;
            }
        }
        if ($actor !== null && $other) {
            throw new ImportRefused(409, 'import-running', Words::say(self::RUNNING));
        }
    }

    private static function stale(array $meta, \Closure $now): bool
    {
        return abs($now() - $meta['touched']) > self::STALE_MS;
    }

    /** What is known of an import (step.json), or null when it is not as written. */
    private static function meta(string $folder): ?array
    {
        $file = $folder . '/' . self::META;
        $text = is_link($file) ? false : @file_get_contents($file, false, null, 0, 65536);
        $m = is_string($text) ? json_decode($text, true) : null;
        $ok = is_array($m) && ($m['v'] ?? null) === 2 && is_string($m['actor'] ?? null) && is_int($m['touched'] ?? null) && (($m['fingerprint'] ?? null) === null || is_string($m['fingerprint']))
            && is_int($m['done'] ?? null) && is_int($m['total'] ?? null) && is_int($m['parts'] ?? null) && $m['parts'] >= 0 && $m['parts'] <= Wxr::MAX_ITEMS + 1
            && (($m['state'] ?? null) === null || (is_array($m['state']) && count($m['state']) === 3 && array_filter($m['state'], 'is_int') === $m['state']))
            && is_string($m['memory'] ?? null) && strlen($m['memory']) <= 32 && is_int($m['at'] ?? null)
            && (($m['writing'] ?? null) === null || (is_array($m['writing']) && array_is_list($m['writing']) && count($m['writing']) === 2 && is_int($m['writing'][0]) && is_int($m['writing'][1])));
        return $ok ? $m : null;
    }

    /** Written whole (beside it, then renamed over it), the owner's alone. */
    private static function write(string $file, string $bytes): void
    {
        $part = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        try {
            if (@file_put_contents($part, $bytes) !== strlen($bytes)) {
                @unlink($part);
                throw new \RuntimeException('a file of an import in steps could not be written');
            }
        } finally {
            umask($old);
        }
        @chmod($part, 0600);
        if (!@rename($part, $file)) {
            @unlink($part);
            throw new \RuntimeException('a file of an import in steps could not be written');
        }
    }

    /** One import's folder and its files (none of them a folder; a link removed as itself). */
    private static function remove(string $folder): void
    {
        foreach (scandir($folder) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($folder . '/' . $name);
            }
        }
        @rmdir($folder);
    }
}

/**
 * The forms of Contact Form 7 an import is sent with ("forms"; docs/design/wp-plugin-data.md §2.5,
 * §2.10): what the browser's core (cf7-core.mjs, toImport) made of the migration plugin's
 * plugins/cf7.json, one Form each, checked again here as the sender's. A form is found as Contact
 * Form 7 finds one for its shortcode (a hash, an id, a title), and named so that it never takes the
 * name of a form on the site already, and keeps its name over the export's files and a second import
 * (wp_import_forms: by the old site, the form's id and its hash). Nothing else of Contact Form 7 comes
 * here: its addresses and the mail's settings stay in the browser (§2.1), and a form sent with anything
 * more is refused. A form is kept as its words (a JSON string of its tree) until it is put: a tree is
 * some 670 bytes a component in PHP, and every form's tree kept whole ran 128M out (§2.11).
 */
final class ImportForms
{
    /** Forms sent at once at most, one's source in bytes, its title in characters (§5; the title as P0 takes it). */
    public const MAX_FORMS = 200;
    public const MAX_SOURCE = 65_536;
    public const MAX_TITLE = 1_000;
    /** Fields of one form at most (as publishing takes them, Forms::MAX_FIELDS). */
    public const MAX_FIELDS = 30;
    /**
     * Components of one form at most, the Form included (text not counted, as the format counts its
     * nodes): as many as the core makes (cf7-core.mjs LIMITS.parts). Five on a page are then far within
     * what a page may have (schema.json's limits.nodes), and a form's tree, made when it is put, small.
     */
    public const MAX_PARTS = 1_000;
    /**
     * Components of the forms one import puts, together, at most (wp-plugin-data.md §2.12): past it, a
     * form's shortcode stays words (cf7-total). Each form put is made, checked and written with its
     * page: some 10 µs a component here (the check of 1.5 million took 13.7 s, and the check keeps the
     * server's time limit). A form of the core's is some 15 components: 5,000 posts each with one are
     * within it.
     */
    public const MAX_PLACED = 100_000;
    /** What one is, and no more. */
    private const KEYS = ['hash', 'id', 'name', 'source', 'title'];
    /** The fields a form has been put with, remembered at most (the newest first; record()). */
    private const FIELDS_KEPT = 20;
    /** The pages listed for a form in the report at most (all are counted). */
    private const LISTED = 20;
    /** A form's title in the report, in characters at most. */
    private const SHOWN_TITLE = 200;

    /** @var array<int, string> each form's name here, by its id, in the order sent */
    private array $names = [];
    /** @var array<int, true> the forms whose names were remembered from an import before, and kept */
    private array $known = [];
    /** @var array<int, string> the names remembered that could not be kept (another page has a form of that name now) */
    private array $before = [];
    /** @var array<string, true> the names no new one may take: the site's forms', those remembered, the rules', these forms' */
    private array $taken;
    /** @var array<int, int> each form's place in the list, by its id */
    private array $byId = [];

    /**
     * @param list<array{id: int, hash: ?string, title: string, name: string, tree: string, parts: int, fields: string}> $forms as read() gives them
     * @param array<int, array{name: string, pages: list<string>, fields: list<string>}> $recorded what was remembered of this old site's forms (by their ids, of the same hash): the name, the pages it was put in under it, and the fields it was put with (fieldsOf; each the export's form has had, [] when not remembered)
     * @param array<string, array<string, list<string>>> $onPages the names of the forms on the site's pages (drafts, published and scheduled versions, the bin's), each with the pages that have it and the fields of each form so named there
     * @param array<string, true> $taken more names a new one may not take: every name remembered, those the site's rules name
     */
    public function __construct(private readonly array $forms, private readonly array $recorded, array $onPages, array $taken)
    {
        // A remembered name stays while no page but those it was put in has a form of that name (an
        // admin may have renamed the form put, then named another so), and the forms so named there
        // have fields it was put with (another form put in its place, on the same page: §2.12; the
        // export's own form may have changed its fields between exports, so each it has had counts). A
        // new form keeps the core's name unless the site has it, and then takes the first free one past
        // every name here and every new form's own: a form whose name is free keeps it, whichever forms
        // are renamed before it.
        $this->taken = $taken;
        foreach ($onPages as $name => $pages) {
            $this->taken[(string) $name] = true;
        }
        $own = [];
        $kept = [];
        foreach ($forms as $i => $f) {
            $this->byId[$f['id']] = $i;
            $was = $recorded[$f['id']] ?? null;
            $same = $was !== null && array_diff_key($onPages[$was['name']] ?? [], array_flip($was['pages'])) === [];
            foreach ($same && $was['fields'] !== [] ? $onPages[$was['name']] ?? [] : [] as $fieldsThere) {
                $same = $same && array_diff($fieldsThere, $was['fields']) === [];
            }
            if ($same) {
                $kept[$f['id']] = $was['name'];
                $this->known[$f['id']] = true;
                $this->taken[$was['name']] = true;
            } else {
                if ($was !== null) {
                    $this->before[$f['id']] = $was['name'];
                    $this->taken[$was['name']] = true;
                }
                $own[$f['name']] = true;
            }
        }
        foreach ($forms as $f) {
            $name = $kept[$f['id']] ?? (isset($this->taken[$f['name']]) ? self::nameAmong($f['name'], $this->taken + $own) : $f['name']);
            $this->names[$f['id']] = $name;
            $this->taken[$name] = true;
        }
    }

    /**
     * The forms sent ("forms" of POST /api/import, or the file of --forms), checked: a list of
     * MAX_FORMS at most, each {id, hash, title, name, source} and nothing more: an id of 1 or more, once;
     * a hash of 7 to 40 hex digits, or null (the core sends none it cannot trust, and such a form is
     * never found by a hash: §2.10); a name of the format's own, once; a source of MAX_SOURCE bytes at
     * most, written as the format writes it, of one Form named so, of Field, Submit and Text only (no
     * slot: a part's, refused in a page), with a Submit, MAX_FIELDS fields at most of names of their own
     * and MAX_PARTS components at most. Null when none was sent. Refused (422, code "forms"), saying
     * where. Each kept as its tree's JSON (a string), not its tree.
     *
     * @return list<array{id: int, hash: ?string, title: string, name: string, tree: string, parts: int, fields: string}>|null
     */
    public static function read(mixed $forms, SourceFormat $format): ?array
    {
        if ($forms === null) {
            return null;
        }
        $wrong = static function (string $where): never {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.forms', ['detail' => $where]), ['code' => 'forms']);
        };
        if (!is_array($forms) || !array_is_list($forms)) {
            $wrong('forms');
        }
        if (count($forms) > self::MAX_FORMS) {
            $wrong(Words::say('import.detail.too-many-forms', ['where' => 'forms', 'max' => self::MAX_FORMS]));
        }
        $ids = [];
        $names = [];
        $out = [];
        foreach ($forms as $i => $f) {
            $at = 'forms[' . $i . ']';
            if (!is_array($f) || count($f) !== count(self::KEYS) || array_diff(self::KEYS, array_map('strval', array_keys($f))) !== []) {
                $wrong($at);
            }
            if (!is_int($f['id']) || $f['id'] < 1 || isset($ids[$f['id']])) {
                $wrong($at . '.id');
            }
            $ids[$f['id']] = true;
            if ($f['hash'] !== null && (!is_string($f['hash']) || preg_match('/^[0-9a-f]{7,40}$/D', $f['hash']) !== 1)) {
                $wrong($at . '.hash');
            }
            if (!is_string($f['title']) || !mb_check_encoding($f['title'], 'UTF-8') || mb_strlen($f['title']) > self::MAX_TITLE) {
                $wrong($at . '.title');
            }
            if (!is_string($f['name']) || strlen($f['name']) > SourceFormat::MAX_IDENT || preg_match(SourceFormat::IDENT, $f['name']) !== 1 || isset($names[$f['name']])) {
                $wrong($at . '.name');
            }
            $names[$f['name']] = true;
            $made = is_string($f['source']) && strlen($f['source']) <= self::MAX_SOURCE && mb_check_encoding($f['source'], 'UTF-8') ? self::treeOf($format, $f['source'], $f['name']) : null;
            if ($made === null) {
                $wrong($at . '.source');
            }
            $out[] = ['id' => $f['id'], 'hash' => $f['hash'], 'title' => $f['title'], 'name' => $f['name']] + $made;
        }
        return $out;
    }

    /**
     * The Form of a source as the core writes one (read()): its tree's JSON (a string: the tree is made
     * only when the form is put, form()), its components and its fields (fieldsOf); null for anything
     * else. The source is parsed once here, its document let go before the next.
     *
     * @return array{tree: string, parts: int, fields: string}|null
     */
    private static function treeOf(SourceFormat $format, string $source, string $name): ?array
    {
        // Past MAX_PARTS before it is parsed: a component is written with "<" at least once.
        if (substr_count($source, '<') > 2 * self::MAX_PARTS + 2) {
            return null;
        }
        try {
            $doc = $format->parse($source);
        } catch (SourceError) {
            return null;
        }
        $form = $doc->children[0] ?? null;
        if (count($doc->children) !== 1 || $form->type !== 'Form' || ($form->props['name'] ?? null) !== $name || $format->serializeCanonical($doc) !== $source) {
            return null;
        }
        $fields = [];
        $submit = false;
        foreach ($form->children ?? [] as $c) {
            if ($c->type === 'Field') {
                if (isset($fields[$c->props['name']])) {
                    return null;
                }
                $fields[$c->props['name']] = true;
            } elseif ($c->type === 'Submit') {
                $submit = true;
            } elseif ($c->type !== 'Text' || isset($c->props['slot'])) {
                // A comment, or words with a slot (a part's: publishing refuses it in a page, part-slot).
                return null;
            }
        }
        $parts = self::parts($form);
        if (!$submit || count($fields) > self::MAX_FIELDS || $parts > self::MAX_PARTS) {
            return null;
        }
        return ['tree' => json_encode($format->toJSON($form), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'parts' => $parts, 'fields' => self::fieldsOf(array_map('strval', array_keys($fields)))];
    }

    /**
     * What tells forms of one name apart (§2.12): their fields' names, in any order, as 16 hex digits.
     * A form edited (its labels, its words) keeps them; another put in its place has its own.
     *
     * @param list<string> $names
     */
    public static function fieldsOf(array $names): string
    {
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        return substr(hash('sha256', implode("\n", $names)), 0, 16);
    }

    /** A form's components (MAX_PLACED counts them). */
    public function partsOf(int $id): int
    {
        return $this->forms[$this->byId[$id]]['parts'];
    }

    /** The components of a tree, itself included (text and comments not counted). */
    private static function parts(Node $node): int
    {
        if ($node->type === 'text' || $node->type === 'comment') {
            return 0;
        }
        $n = 1;
        foreach ($node->children ?? [] as $child) {
            $n += self::parts($child);
        }
        return $n;
    }

    /** A form's tree as SourceFormat::insert takes it (its props as arrays, not objects), made now. */
    public function form(int $id): array
    {
        return json_decode($this->forms[$this->byId[$id]]['tree'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The form a shortcode of Contact Form 7 shows, as Contact Form 7 finds it (its
     * wpcf7_contact_form_tag_func, §2.5): an id of 7 or more hex digits by the start of a hash (in
     * either case, as its LIKE in MySQL); then a number by the id; then the title, as it is. Null
     * when none is.
     *
     * @param array<string, string> $atts the shortcode's attributes
     * @return array{id: int, title: string, name: string}|null (its tree: form())
     */
    public function find(array $atts): ?array
    {
        $id = trim((string) ($atts['id'] ?? ''));
        $title = trim((string) ($atts['title'] ?? ''));
        $found = null;
        if (strlen($id) >= 7 && ctype_xdigit($id)) {
            $start = strtolower($id);
            foreach ($this->forms as $i => $f) {
                if ($f['hash'] !== null && str_starts_with($f['hash'], $start)) {
                    $found = $i;
                    break;
                }
            }
        }
        if ($found === null && strlen($id) <= 18 && ctype_digit($id) && (int) $id >= 1) {
            $found = $this->byId[(int) $id] ?? null;
        }
        if ($found === null && $title !== '') {
            foreach ($this->forms as $i => $f) {
                if ($f['title'] === $title) {
                    $found = $i;
                    break;
                }
            }
        }
        if ($found === null) {
            return null;
        }
        $f = $this->forms[$found];
        return ['id' => $f['id'], 'title' => $f['title'], 'name' => $this->names[$f['id']]];
    }

    /** A name for a form put on a page a second time ($name's): one no form here has, nor one on that page. */
    public function another(string $name, array $onPage): string
    {
        return self::nameAmong($name, $this->taken + $onPage);
    }

    /** @return array<int, string> each form's name here, by its id, in the order sent */
    public function names(): array
    {
        return $this->names;
    }

    /**
     * What is remembered of the forms put (wp_import_forms), by their ids: the hash ('' for none), the
     * name, the pages put in under it (those remembered before added, while the name is kept) and the
     * fields it has been put with (fieldsOf: what tells it from another of the same name put in its
     * place, §2.12; those remembered before kept too, FIELDS_KEPT of them, as the export's form may have
     * changed its fields between exports and its pages put before still have the old ones).
     *
     * @param list<array{page: string, title: string, refs: list<array{id: ?int, name: ?string, placed: bool, kind: ?string}>}> $uses
     * @return array<int, array{hash: string, name: string, pages: list<string>, fields: list<string>}>
     */
    public function record(array $uses): array
    {
        $pages = [];
        foreach ($uses as $u) {
            foreach ($u['refs'] as $r) {
                // Under its own name (a second on a page, renamed, is not this name's).
                if ($r['placed'] && $r['name'] === ($this->names[$r['id']] ?? null)) {
                    $pages[$r['id']][$u['page']] = true;
                }
            }
        }
        $out = [];
        foreach ($this->forms as $f) {
            if (!isset($pages[$f['id']])) {
                continue;
            }
            $known = isset($this->known[$f['id']]);
            $before = $known ? array_fill_keys($this->recorded[$f['id']]['pages'], true) : [];
            $fields = array_slice(array_values(array_unique([$f['fields'], ...($known ? $this->recorded[$f['id']]['fields'] : [])])), 0, self::FIELDS_KEPT);
            $out[$f['id']] = ['hash' => $f['hash'] ?? '', 'name' => $this->names[$f['id']], 'pages' => array_map('strval', array_keys($before + $pages[$f['id']])), 'fields' => $fields];
        }
        return $out;
    }

    /**
     * What the report says of the forms (§2.5): how many were sent, put, left as words where found,
     * and not found; and by form, its name (remembered from before, or new; "before": the name
     * remembered that another page has now), the pages it was put in and those it was left as words in
     * (LISTED of each; all counted).
     *
     * @param list<array{page: string, title: string, refs: list<array{id: ?int, name: ?string, placed: bool, kind: ?string}>}> $uses the pages made, and the forms each shows
     */
    public function report(array $uses): array
    {
        $items = [];
        foreach ($this->forms as $f) {
            $items[$f['id']] = ['id' => $f['id'], 'title' => mb_substr($f['title'], 0, self::SHOWN_TITLE), 'name' => $this->names[$f['id']], 'known' => isset($this->known[$f['id']])]
                + (isset($this->before[$f['id']]) ? ['before' => $this->before[$f['id']]] : [])
                + ['placed' => 0, 'pages' => [], 'notPlaced' => 0, 'notPlacedPages' => []];
        }
        $counts = ['placed' => 0, 'notPlaced' => 0, 'missing' => 0];
        foreach ($uses as $u) {
            foreach ($u['refs'] as $r) {
                if ($r['id'] === null || !isset($items[$r['id']])) {
                    $counts['missing']++;
                    continue;
                }
                $one = &$items[$r['id']];
                if ($r['placed']) {
                    $counts['placed']++;
                    $one['placed']++;
                    if (count($one['pages']) < self::LISTED) {
                        $one['pages'][] = ['id' => $u['page'], 'title' => $u['title'], 'name' => $r['name']];
                    }
                } else {
                    $counts['notPlaced']++;
                    $one['notPlaced']++;
                    if (count($one['notPlacedPages']) < self::LISTED) {
                        $one['notPlacedPages'][] = ['id' => $u['page'], 'title' => $u['title'], 'kind' => $r['kind']];
                    }
                }
                unset($one);
            }
        }
        return ['sent' => count($this->forms)] + $counts + ['items' => array_values($items)];
    }

    /**
     * The first of $base, base-2, base-3… not in $taken, cut to the format's names (32 characters, no
     * hyphen before the number): as the editor's nameAmong (forms-core.mjs; fixtures/cf7/names.json).
     *
     * @param array<string, mixed> $taken
     */
    public static function nameAmong(string $base, array $taken): string
    {
        for ($n = 1; ; $n++) {
            $tail = '-' . $n;
            $name = $n === 1 ? $base : rtrim(substr($base, 0, SourceFormat::MAX_IDENT - strlen($tail)), '-') . $tail;
            if (!isset($taken[$name])) {
                return $name;
            }
        }
    }

    /** Whether no form here, on the site, remembered or named by a rule has $name (a second on a page, checked again under the import's lock). */
    public function free(string $name): bool
    {
        return !isset($this->taken[$name]);
    }

    /**
     * The names of the forms in a page's source, added to $names (each with the fields of each form so
     * named: fieldsOf), read without parsing it (a page may be 2 MB, and the import reads them all
     * under its lock: §2.11). The format writes a tag's attributes as name="value" only (a value may
     * hold a raw "<", even "<!--"), its text's "<" escaped. So the source is read forward once, as the
     * parser reads it: a comment, an Html box (what it holds is not the format's), a form's end or a
     * whole tag, its quoted values with it; a name read as the parser reads it (entities decoded). A
     * "<!--" in a value is the value's, never a comment that hides a form. False when the reading gave up
     * (PCRE's limits: an Html box, a comment or a value of a million characters, §2.12): then what was
     * read is no part of the page's names, and the page is to be read otherwise.
     *
     * @param array<string, list<string>> $names
     */
    public static function namesInSource(string $source, array &$names): bool
    {
        if (!str_contains($source, '<Form')) {
            return true;
        }
        $attrs = '(?:\s++[A-Za-z][A-Za-z0-9-]*+="[^"]*+")*+';
        if (preg_match_all('#<!--.*?-->|<Html\b' . $attrs . '\s*+>.*?</Html>|(</Form\s*+>)|<([A-Z][A-Za-z0-9]*+)(' . $attrs . ')\s*+(/?)>#s', $source, $all, PREG_SET_ORDER) === false) {
            return false;
        }
        $form = null;
        $fields = [];
        $close = static function () use (&$form, &$fields, &$names): void {
            if ($form !== null) {
                $names[$form][] = self::fieldsOf($fields);
            }
            [$form, $fields] = [null, []];
        };
        foreach ($all as $m) {
            if (($m[1] ?? '') !== '') {
                $close();
                continue;
            }
            $tag = $m[2] ?? '';
            if ($tag !== 'Form' && $tag !== 'Field') {
                continue;
            }
            // Its attributes one after the other (a value ending in ' name=' is no name).
            preg_match_all('#\s++([A-Za-z][A-Za-z0-9-]*+)="([^"]*+)"#', $m[3], $pairs, PREG_SET_ORDER);
            $name = null;
            foreach ($pairs as [, $key, $value]) {
                if ($key === 'name') {
                    $name = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }
            if ($tag === 'Field') {
                if ($form !== null && $name !== null) {
                    $fields[] = $name;
                }
                continue;
            }
            $close();
            if ($name !== null) {
                $form = $name;
                if ($m[4] === '/') {
                    $close();
                }
            }
        }
        $close();
        return true;
    }

    /**
     * The names of the forms in a page's tree, added to $names, each with the fields of each form so
     * named (fieldsOf), as namesInSource gives them.
     *
     * @param array<string, list<string>> $names
     */
    public static function namesIn(Node $node, array &$names): void
    {
        if ($node->type === 'Form' && is_string($node->props['name'] ?? null)) {
            $fields = [];
            foreach ($node->children ?? [] as $child) {
                if ($child->type === 'Field' && is_string($child->props['name'] ?? null)) {
                    $fields[] = $child->props['name'];
                }
            }
            $names[$node->props['name']][] = self::fieldsOf($fields);
        }
        foreach ($node->children ?? [] as $child) {
            self::namesIn($child, $names);
        }
    }
}

final class WpImport
{
    /** A file sent from the screen at most (base64 in JSON: about 11 MB on the way). */
    public const MAX_BYTES = 8 * 1024 * 1024;
    /** A file named on the command line at most. */
    public const MAX_BYTES_CLI = 64 * 1024 * 1024;
    /**
     * memory_limit over this is the largest file taken in: an export of 7.8 MiB (1,706 posts) peaked at
     * 116 MiB sent as the screen sends it (PHP 8.3; 2026-12-10, wp-import.md §10), about 15 times, and
     * ran out under 128M. A file past it would stop PHP in the middle (nothing written, but no answer).
     */
    private const MEMORY_FACTOR = 20;
    /**
     * The form a report is kept in: 2, its sentences as Words::keep makes them (1: as text, before
     * 2026-12-22). An import in steps begun under another is not gone on with (ImportSteps::begin), so
     * that no report holds the two: changed with the form.
     */
    private const KEPT_FORM = 2;
    /** What was taken in: WordPress's item → the page made (put back with the pages by a restore). */
    public const ITEMS = 'wp_import_items';
    /** Each import and its report (kept by a restore, as the record of what was done). */
    public const RUNS = 'wp_imports';
    /**
     * The forms of Contact Form 7 put in pages: the old site and the form's id → its name here, so the
     * same form keeps it over the export's files and another import (wp-plugin-data.md §2.5; put back
     * with the pages by a restore, as ITEMS).
     */
    public const FORMS = 'wp_import_forms';
    /** As Api's checks of a page's title, description and source. */
    private const MAX_TITLE = 120;
    private const MAX_DESCRIPTION = 300;
    private const MAX_SOURCE = 2_000_000;
    /** Statuses never taken in (counted). */
    private const LEFT = ['trash', 'auto-draft', 'inherit'];
    /** A theme's and WordPress's own data: counted together. */
    private const THEME = ['wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'revision'];
    /** Past imports listed at most. */
    private const RUNS_LISTED = 20;
    /** Imports whose records (and reports) are kept: older ones go when a new one is taken in. */
    public const RUNS_KEPT = 20;
    /** A page's pictures listed in the report at most (all are counted: imageCount). */
    private const IMAGES_LISTED = 50;
    /** A report as JSON at most, in bytes: past it, the pages' notes and pictures are listed in part. */
    private const MAX_REPORT = 2_000_000;

    /**
     * What a page's line in the report says, by kind, by its key (WpContent's kinds are its own). The
     * report is kept, and shown long after to whoever opens it: it holds its sentences as Words::keep
     * makes them, and said() reads them for an answer.
     */
    public const MESSAGES = [
        'title-empty' => 'import.note.title-empty',
        'title-long' => 'import.note.title-long',
        'description-long' => 'import.note.description-long',
        'yoast-variables' => 'import.note.yoast-variables',
        // Yoast SEO's title for search results (§12.2): put in the page's own since B11 (§12.9).
        'yoast-title' => 'import.note.yoast-title',
        'yoast-title-variables' => 'import.note.yoast-title-variables',
        // SEO SIMPLE PACK's (§12.6): the same as Yoast SEO's; its snippet tags are %_page_title_% and the like.
        'ssp-variables' => 'import.note.ssp-variables',
        'ssp-title' => 'import.note.ssp-title',
        'ssp-title-variables' => 'import.note.ssp-title-variables',
        // All in One SEO's title for search results (§12.7), as it wrote it out: the same as Yoast SEO's.
        'aioseo-title' => 'import.note.aioseo-title',
        // Two SEO plugins with a title of the page (§12.9): the one not used, said.
        'seo-title-other' => 'import.note.seo-title-other',
        'seo-title-long' => 'import.note.seo-title-long',
        // A page the SEO plugin kept out of the search results (§12.9).
        'seo-noindex' => 'import.note.seo-noindex',
        // Two SEO plugins with a description of the page (§12.6): the one not used, said.
        'seo-other' => 'import.note.seo-other',
        'date-missing' => 'import.note.date-missing',
        'was-private' => 'import.note.was-private',
        'was-protected' => 'import.note.was-protected',
        'was-future' => 'import.note.was-future',
        // A page builder's page (wp-import.md §4.4): found by its marks, never guessed from how it looks.
        'page-builder' => 'import.note.page-builder',
        'path-changed' => 'import.note.path-changed',
        'path-taken' => 'import.note.path-taken',
        'front-page' => 'import.note.front-page',
        'became-top' => 'import.note.became-top',
        'terms-kept' => 'import.note.terms-kept',
        'terms-cut' => 'import.note.terms-cut',
    ];
    /** The title a page without one is given: the page's own (what the site shows), so not in the words of who imports. */
    private const UNTITLED = '（タイトルなし）';
    /** WordPress's default category, never made (a blog here has none, taxonomy.md §2.3) while it keeps its own slug and name. */
    private const DEFAULT_CATEGORY = ['uncategorized', ['Uncategorized', '未分類']];
    /** Categories and tags left out, said by name in the report at most (all are counted). */
    private const TERMS_LISTED = 50;
    /** The file's categories and tags listed in a report too large (fitReport) at most, of each kind. */
    private const TERMS_KEPT = 200;
    /** Why one is not made, by its key (skipped()). */
    private const SKIPS = [
        'no-blog' => 'import.skip.no-blog',
        'no-pages' => 'import.skip.no-pages',
        'too-long' => 'import.skip.too-long',
        'too-big' => 'import.skip.too-big',
        // The elements one page may have at this memory_limit (WpContent::elementsFor), then the parts
        // and comments the format reads (schema.json's limits): whichever stopped the page, both said.
        'too-many' => 'import.skip.too-many',
        'too-big-file' => 'import.skip.too-big-file',
        'duplicate' => 'import.skip.duplicate',
        'unconvertible' => 'import.skip.unconvertible',
        'exists' => 'import.skip.exists',
        'exists-trash' => 'import.skip.exists-trash',
    ];
    /** The sources one import keeps at most, of memory_limit (sourceBudget); without a limit, SOURCES_CEILING. */
    private const SOURCES_SHARE = 8;
    private const SOURCES_CEILING = 256 * 1024 * 1024;
    /** Categories (or tags) one import makes at most, and the levels of categories it makes. */
    private const MAX_MADE = 500;
    private const MAX_LEVELS = 10;
    /**
     * Items of the export's table of addresses (content/links.json, classic-theme-import.md §1.4.5)
     * one request reads at most: the migration plugin splits a site into WXR files, and this says
     * where the posts and pages of the other files are (wp-import.md §12.1).
     */
    public const MAX_LINKS = 20_000;
    /** Its fields' lengths at most (as wp-export-core.mjs checks them in the browser). */
    private const LINK_FIELDS = ['status' => 20, 'guid' => 2048, 'link' => 2048, 'date' => 19, 'name' => 400];
    /**
     * Yoast SEO's separators (its option titles.separator) as the characters its %%sep%% writes; "-"
     * for one not here, as Yoast's default (sc-dash). From Yoast's list as remembered, not checked
     * against its code (wp-import.md §12.2).
     */
    private const SEPARATORS = ['sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·', 'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '<', 'sc-gt' => '>'];
    /** Pieces of block markup converted at once at most (/api/import/blocks, §12.3: a site's block widgets, its front page). */
    public const MAX_BLOCKS = 100;
    /** Why a piece of block markup is not converted (/api/import/blocks), by its key, as the import says why a page is not made. */
    private const BLOCK_REFUSALS = [
        'too-long' => 'import.blocks.too-long',
        'too-big' => 'import.blocks.too-big',
        'too-many' => 'import.blocks.too-many',
        'too-big-file' => 'import.blocks.too-big-file',
        'unconvertible' => 'import.blocks.unconvertible',
    ];

    /** @var \Closure(): int */
    private \Closure $now;
    /** The elements one page may have at this memory_limit (set by plan, said in "too-many"). */
    private int $elements = WpContent::MAX_ELEMENTS;
    /**
     * In steps (§13), while a request of one runs: its first request's memory_limit and time, taken as
     * this request's in all they decide (the screen's limit, the sources kept, a page's elements, the
     * day of a post of no date), so that each request plans the import as the first did. Null: this
     * PHP's own, and now.
     */
    private ?string $stepMemory = null;
    private ?int $stepAt = null;
    /** The categories and tags the import made or found, and how (giveTerms), for their old addresses. */
    private ?array $termsGiven = null;

    public function __construct(
        private readonly PDO $db,
        private readonly Api $api,
        private readonly SourceFormat $format,
        private readonly string $timeZone = 'Asia/Tokyo',
        ?\Closure $now = null,
        /** For the tests only: called at a point of the import ("planned": before the lock; "write": all written, before COMMIT); it may throw */
        private readonly ?\Closure $testHook = null,
        /**
         * The names of the forms the site's rules name (rules.json's on.form, FormRules; rules.md), read
         * when the forms of Contact Form 7 are named: a rule left for a form no page has now would run for
         * a form put under its name (wp-plugin-data.md §2.11). Null: no rules here.
         *
         * @var (\Closure(): list<string>)|null
         */
        private readonly ?\Closure $ruleForms = null,
        /**
         * The installer's record of the time limit (Limits; installer.md §16.1): where it could not be
         * extended and is short, the screen is told first that a large import may stop halfway (the
         * import is one transaction, not split). Its memory.raise (2026-12-13): where 256M could be had,
         * the import asks for it first (raiseMemory); where it could not and memory_limit is small, that
         * is said first too (memoryLow). Null: nothing said, nothing asked.
         */
        private readonly ?Limits $limits = null,
        /**
         * The folder an import in steps keeps what it has read and converted in between its requests
         * (ImportSteps; the data folder's import-steps/, which no backup or export copies; wp-import.md
         * §13). Used where the record of the limits says the time of a request (Limits::seconds); null:
         * every import at once, as before.
         */
        private readonly ?string $steps = null,
        /** For the tests only: the pages a request of an import in steps converts at most (null: as its time allows). */
        private readonly ?int $stepPages = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the ways in

    /**
     * GET /api/import (whether one can be made here, and the past ones), GET /api/import/runs/{n}
     * (one's report), POST /api/import ({name, data: base64, dryRun}).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $target, string $body, string $actor): array
    {
        // The memory the record says can be had, asked for before the limit of the screen is worked out
        // from memory_limit: the state says what the import is then given. By every way of the import,
        // the next requests of one in steps too (§13.1, the review of #319: M1).
        if ($target === '/api/import' || str_starts_with($target, '/api/import/')) {
            $this->limits?->raiseMemory();
        }
        if ($target === '/api/import' && $method === 'GET') {
            return [200, $this->state()];
        }
        if (preg_match('#^/api/import/runs/([0-9]{1,9})$#D', $target, $m) === 1) {
            return $method === 'GET' ? $this->runReport((int) $m[1]) : [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($target === '/api/import/blocks') {
            return $method === 'POST' ? $this->blocks($body) : [405, ['ok' => false, 'reason' => 'method']];
        }
        // The next request of an import in steps, or its cancel (§13): by its mark alone.
        if (preg_match('#^/api/import/steps/(' . ImportSteps::ID . ')(/cancel)?$#D', $target, $m) === 1) {
            return $method === 'POST' ? $this->resume($m[1], ($m[2] ?? '') !== '', $actor) : [405, ['ok' => false, 'reason' => 'method']];
        }
        if ($target !== '/api/import') {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        return $this->post($body, $actor);
    }

    /**
     * The seconds a request of an import in steps reads and converts, at most (§13): two thirds of the
     * time limit the installer found, ImportSteps::MAX_SECONDS at most (§13.1: a front may stop a
     * request at 100 seconds), where it found one and there is a folder for the steps; null: at once,
     * as before (no limit found, or none: 0).
     */
    private function stepSeconds(): ?float
    {
        $seconds = $this->steps === null ? null : $this->limits?->seconds();
        return $seconds === null ? null : min($seconds * 2 / 3, ImportSteps::MAX_SECONDS);
    }

    /**
     * POST /api/import/steps/{mark} (the next request of an import in steps) and …/cancel (§13): only
     * its admin's (another's mark, one given up or never given are the same 404). The request sent
     * first, as it was kept, is gone through again (every check of the file and what comes with it).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function resume(string $mark, bool $cancel, string $actor): array
    {
        try {
            $steps = $this->steps === null ? null : ImportSteps::resume($this->steps, $mark, $actor, $this->now, $this->stepSeconds() ?? ImportSteps::SECONDS, $this->stepPages);
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage())];
        }
        if ($steps === null) {
            return [404, self::refusal('import-step-unknown', Words::say(ImportSteps::UNKNOWN))];
        }
        if ($cancel) {
            $steps->end();
            return [200, ['ok' => true]];
        }
        // The request that writes it all, sent again (stopped at its time limit, §13.1): committed, what
        // was written is the answer (and what follows the COMMIT done again); taken back, written as before.
        $writing = $steps->writing();
        if ($writing !== null) {
            try {
                $written = $this->written($writing[0], $writing[1], $actor);
                if ($written !== null) {
                    $steps->end();
                    return [200, ['ok' => true] + $this->afterWrite($written, $writing[0])];
                }
                $steps->notWritten();
            } catch (\Throwable $e) {
                $steps->end();
                return self::failed($e);
            }
        }
        try {
            $body = $steps->body();
        } catch (\Throwable $e) {
            $steps->end();
            return self::failed($e);
        }
        return $this->post($body, $actor, $steps);
    }

    /** The report of run $run if it was committed at $at by $actor, or null. */
    private function written(int $run, int $at, string $actor): ?array
    {
        if (!$this->hasTable(self::RUNS)) {
            return null;
        }
        $q = $this->db->prepare('SELECT report FROM ' . self::RUNS . ' WHERE id = ? AND at = ? AND actor = ?');
        $q->execute([$run, $at, $actor]);
        $report = $q->fetchColumn();
        if ($report === false) {
            return null;
        }
        $report = json_decode((string) $report, true);
        if (!is_array($report) || ($report['run'] ?? null) !== $run) {
            throw new \RuntimeException('the report of an import written could not be read');
        }
        return $report;
    }

    /**
     * POST /api/import, or its next request in steps ($steps). What is kept for the steps is gone once
     * an answer says nothing more is to come (taken in, checked, refused, failed).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function post(string $body, string $actor, ?ImportSteps $steps = null): array
    {
        try {
            $answer = $this->posted($body, $actor, $steps);
        } finally {
            $this->stepMemory = $this->stepAt = null;
        }
        if (($answer[1]['more'] ?? false) !== true) {
            $steps?->end();
        }
        return $answer;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function posted(string $body, string $actor, ?ImportSteps &$steps): array
    {
        if (!Wxr::available()) {
            return [503, self::refusal('import-unavailable', Words::say('import.refused.unavailable'))];
        }
        // The next request of one in steps: the first's memory_limit, asked for where this PHP's is less
        // (another PHP of the server), and taken in all it decides (§13.1); refused where it cannot be had.
        if ($steps !== null) {
            if (!self::memoryAtLeast($steps->memory())) {
                return [409, self::refusal('import-memory', Words::say(ImportSteps::MEMORY))];
            }
            [$this->stepMemory, $this->stepAt] = [$steps->memory(), $steps->at()];
        }
        $memory = $this->stepMemory ?? (string) ini_get('memory_limit');
        $limit = self::screenLimit((string) ini_get('post_max_size'), $memory);
        // A body over the server's post_max_size arrives empty.
        if ($body === '') {
            return [413, self::refusal('import-too-large', self::tooLarge($limit))];
        }
        // What decoding it takes, counted before it is decoded: within the limit in bytes, what comes
        // with the file may decode to some 60 times them (Api::jsonFits).
        if (!Api::jsonFits($body)) {
            return [413, self::refusal('import-too-large', ImportData::tooLarge(self::megabytes($limit)))];
        }
        $input = json_decode($body, true);
        if (!is_array($input) || !is_string($input['data'] ?? null) || !is_bool($input['dryRun'] ?? false)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        if (strlen($input['data']) > intdiv($limit + 2, 3) * 4) {
            return [413, self::refusal('import-too-large', self::tooLarge($limit))];
        }
        $bytes = base64_decode($input['data'], true);
        if (!is_string($bytes) || strlen($bytes) > $limit) {
            return is_string($bytes) ? [413, self::refusal('import-too-large', self::tooLarge($limit))] : [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        // ACF's choices, read some 20 times their JSON: their pairs counted before what comes with the
        // file is measured as JSON again (ImportData::MAX_MAPS, wp-plugin-data.md §9.11).
        try {
            ImportData::countMaps($input['acf'] ?? null);
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        }
        // What the file comes with (§12.1, §12.2; the forms of Contact Form 7, wp-plugin-data.md §2.5)
        // is held beside it: counted with it, as JSON.
        if (strlen($bytes) + self::extraBytes($input) > $limit) {
            return [413, self::refusal('import-too-large', isset($input['acf']) ? ImportData::tooLarge(self::megabytes($limit)) : self::tooLargeWith($limit, isset($input['forms'])))];
        }
        unset($input['data']);
        $file = ['name' => self::fileName($input['name'] ?? ''), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        try {
            // The export's table of addresses, Yoast SEO's and All in One SEO's data and the forms its
            // core made of Contact Form 7's, when the screen has them (the migration plugin's zip, §12.1,
            // §12.2, §12.7).
            $extras = ['links' => self::readLinks($input['links'] ?? null), 'yoast' => self::readYoast($input['yoast'] ?? null), 'aioseo' => self::readAioseo($input['aioseo'] ?? null), 'forms' => ImportForms::read($input['forms'] ?? null, $this->format)];
            // ACF's values, as the browser's core planned them (wp-plugin-data.md §9.11): the file is
            // then read with the field keys it names.
            $extras += ['acf' => ImportData::read($input['acf'] ?? null)];
            // The fixed pages' sections' width the theme's measured pages say (B14): the zip's screen sends it.
            $extras += ['pageWidth' => self::readPageWidth($input['pageWidth'] ?? null)];
            // Whether the site let search engines in (site.json's blogPublic, the review of #253 I1).
            $extras += ['blogPublic' => self::readBlogPublic($input['blogPublic'] ?? null)];
            unset($input['links'], $input['yoast'], $input['aioseo'], $input['forms'], $input['acf'], $input['pageWidth'], $input['blogPublic']);
            $fields = ImportData::wanted($extras['acf']);
            $read = static fn (): array => Wxr::fromString($bytes, $fields);
            // Where a request's time is short (§13): read and converted in steps, the request kept as
            // it was sent (checked above, and again by each next request).
            $seconds = $this->stepSeconds();
            if ($steps === null && $seconds !== null) {
                $steps = ImportSteps::start((string) $this->steps, $body, $actor, $this->now, $seconds, $this->stepPages, $memory);
                [$this->stepMemory, $this->stepAt] = [$steps->memory(), $steps->at()];
            }
            $extras['steps'] = $steps;
            return [200, ['ok' => true] + (($input['dryRun'] ?? false) ? ['dryRun' => true, 'report' => $this->check($read, $file, $extras)] : $this->import($read, $file, $actor, $extras))];
        } catch (ImportPaused) {
            try {
                return [200, ['ok' => true] + $steps->pause()];
            } catch (\Throwable $e) {
                return self::failed($e);
            }
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        } catch (\Throwable $e) {
            return self::failed($e);
        }
    }

    /**
     * The command line (--import-wxr): the file read as it goes. The answer as handle's POST gives it.
     * $linksPath: the export's table of addresses (content/links.json of the migration plugin's zip, --links);
     * $yoastPath: its Yoast SEO's data (plugins/yoast.json, --yoast); $formsPath: the forms the
     * browser's core made of its plugins/cf7.json (toImport's output as JSON, --forms; not in the zip);
     * $aioseoPath: its All in One SEO's data (plugins/aioseo.json, --aioseo, §12.7).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function fromFile(string $path, bool $dryRun, string $actor, ?string $linksPath = null, ?string $yoastPath = null, ?string $formsPath = null, ?string $aioseoPath = null): array
    {
        if (!Wxr::available()) {
            return [503, self::refusal('import-unavailable', 'this PHP has no XMLReader or DOM')];
        }
        if (!is_file($path) || !is_readable($path)) {
            return [404, self::refusal('import-invalid', Words::say('import.refused.no-file', ['path' => $path]))];
        }
        $size = (int) filesize($path);
        $this->limits?->raiseMemory();
        $limit = self::commandLineLimit((string) ini_get('memory_limit'));
        if ($size > $limit) {
            return [413, self::refusal('import-too-large', Words::say('import.refused.too-large-command', ['limit' => self::megabytes($limit), 'share' => self::MEMORY_FACTOR, 'most' => self::megabytes(self::MAX_BYTES_CLI)]))];
        }
        $file = ['name' => self::fileName(basename($path)), 'bytes' => $size, 'sha256' => (string) hash_file('sha256', $path)];
        try {
            // The files beside it are held with it: within the same limit together.
            $room = $limit - $size;
            $links = self::sideFile($linksPath, $room);
            $yoast = self::sideFile($yoastPath, $room);
            $forms = self::sideFile($formsPath, $room);
            $aioseo = self::sideFile($aioseoPath, $room);
            $extras = ['links' => self::readLinks($links), 'yoast' => self::readYoast($yoast), 'aioseo' => self::readAioseo($aioseo), 'forms' => ImportForms::read($forms, $this->format)];
            $read = static fn (): array => Wxr::fromFile($path);
            return [200, ['ok' => true] + ($dryRun ? ['dryRun' => true, 'report' => $this->check($read, $file, $extras)] : $this->import($read, $file, $actor, $extras))];
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        } catch (\Throwable $e) {
            return self::failed($e);
        }
    }

    /**
     * POST /api/import/blocks ({base, items: [{key, markup}], links?}; classic-theme-import.md §7 T5,
     * wp-import.md §12.3): block markup the migration plugin's export carries outside its WXR files (a
     * block widget's content, the front page's content within its section mark), made the components
     * an import makes of a post's content (WpContent::markup), for the screen to place them (a
     * sidebar's part, the front page). Writes nothing, as the check before an import. $base is the old
     * site's address (its links and pictures are read as the export's); with the export's table of
     * addresses, links to its posts and pages go where they are or will be (§12.1). Within an import's
     * limits: each piece as one post's content (Wxr::MAX_CONTENT, the elements of a page at this
     * memory_limit, the parts and comments the format reads), all of them as a file sent from the
     * screen (screenLimit) and the sources an import keeps (sourceBudget).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function blocks(string $body): array
    {
        if (!Wxr::available()) {
            return [503, self::refusal('import-unavailable', Words::say('import.refused.unavailable'))];
        }
        $memory = (string) ini_get('memory_limit');
        $limit = self::screenLimit((string) ini_get('post_max_size'), $memory);
        $tooLarge = Words::say('import.blocks.too-large', ['limit' => self::megabytes($limit)]);
        // A body over the server's post_max_size arrives empty.
        if ($body === '' || !Api::jsonFits($body)) {
            return [413, self::refusal('import-too-large', $tooLarge)];
        }
        $input = json_decode($body, true, 16);
        $base = is_array($input) && is_string($input['base'] ?? null) ? rtrim($input['base'], '/') : '';
        if (!is_array($input) || !is_array($input['items'] ?? null) || !array_is_list($input['items']) || strlen($base) > 2048 || preg_match('#^https?://[^\s/?\#]+(?:/[^\s?\#]*)?$#iD', $base) !== 1) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        $total = 0;
        foreach ($input['items'] as $it) {
            if (!is_array($it) || !is_string($it['key'] ?? null) || $it['key'] === '' || mb_strlen($it['key']) > 100 || !mb_check_encoding($it['key'], 'UTF-8') || !is_string($it['markup'] ?? null)) {
                return [400, ['ok' => false, 'reason' => 'bad-request']];
            }
            $total += strlen($it['markup']);
        }
        // The table of addresses sent with them is held beside them: counted with them, as JSON.
        $total += self::extraBytes(['links' => $input['links'] ?? null]);
        try {
            if ($input['items'] === [] || count($input['items']) > self::MAX_BLOCKS) {
                throw new ImportRefused(422, 'import-invalid', Words::say('import.blocks.amount', ['max' => self::MAX_BLOCKS]));
            }
            if ($total > $limit) {
                throw new ImportRefused(413, 'import-too-large', $tooLarge);
            }
            $site = $this->api->forImport();
            $usable = $this->usable($site);
            if ($usable !== null) {
                throw new ImportRefused(409, 'import-site', $usable);
            }
            $links = self::readLinks($input['links'] ?? null);
            $hosts = [self::host($base)];
            if ($links !== null && self::host($links['base']) !== $hosts[0]) {
                throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.links-site'), ['code' => 'links-site']);
            }
            // Where the export's posts and pages are, or will be when their files are taken in (§12.1).
            [$known, $knownKind] = $this->knownItems();
            $ids = array_fill_keys($site['ids'], true);
            $linked = $links === null ? [] : $this->linked($links['items'], [], $known, $knownKind, $site, $ids, $site['paths'], array_flip($site['paths']), [], $base, rtrim((string) parse_url($base, PHP_URL_PATH), '/'), $hosts);
            [$map, $via] = $this->mapOf([], $linked, $base, $site);
            $usage = ['used' => 0, 'planned' => 0, 'files' => []];
            $this->elements = WpContent::elementsFor($memory);
            $content = new WpContent($this->format, WpContent::sanitizerFor($this->format), [], [], self::linkToOf($map, $via, $hosts, $usage), $hosts, $base, $this->elements);
            $budget = self::sourceBudget($memory);
            $kept = 0;
            $full = false;
            $items = [];
            $counts = ['items' => count($input['items']), 'made' => 0, 'refused' => 0, 'notes' => 0, 'images' => 0];
            foreach ($input['items'] as $it) {
                $reason = match (true) {
                    $full => 'too-big-file',
                    strlen($it['markup']) > Wxr::MAX_CONTENT => 'too-long',
                    !mb_check_encoding($it['markup'], 'UTF-8') => 'unconvertible',
                    default => null,
                };
                $made = null;
                if ($reason === null) {
                    try {
                        $made = $content->markup($it['markup']);
                    } catch (ContentTooBig $tooBig) {
                        $reason = $tooBig->reason;
                    } catch (\Throwable $e) {
                        error_log('wge: block markup was not converted: ' . get_class($e) . ': ' . $e->getMessage());
                        $reason = 'unconvertible';
                    }
                }
                if ($made !== null && $kept + strlen($made['source']) > $budget) {
                    $reason = 'too-big-file';
                }
                $full = $full || $reason === 'too-big-file';
                if ($reason !== null) {
                    $items[] = ['key' => $it['key'], 'ok' => false, 'reason' => $reason, 'message' => Words::say(self::BLOCK_REFUSALS[$reason], $this->limitsSaid($reason))];
                    $counts['refused']++;
                    continue;
                }
                $kept += strlen($made['source']);
                $items[] = ['key' => $it['key'], 'ok' => true, 'source' => $made['source'], 'notes' => WpContent::said($made['notes']), 'images' => array_slice($made['images'], 0, self::IMAGES_LISTED), 'imageCount' => count($made['images'])];
                $counts['made']++;
                $counts['notes'] += count($made['notes']);
                $counts['images'] += count($made['images']);
            }
            return [200, self::utf8Deep(['ok' => true, 'items' => $items, 'counts' => $counts] + ($links === null ? [] : ['links' => self::linksReport($linked, count($links['items']), $usage)]))];
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        } catch (\Throwable $e) {
            error_log('wge: converting block markup failed: ' . get_class($e) . ': ' . $e->getMessage());
            return [500, self::refusal('import-failed', Words::say('import.blocks.failed'))];
        }
    }

    /** What the screen is told first: whether this site can take one in, and the past imports. */
    public function state(): array
    {
        // What imports in steps left longer than ImportSteps::STALE_MS (a browser closed) is cleared.
        if ($this->steps !== null) {
            ImportSteps::sweep($this->steps, $this->now);
        }
        $site = $this->api->forImport();
        $usable = $this->usable($site);
        $runs = [];
        if ($this->hasTable(self::RUNS)) {
            $q = $this->db->query('SELECT id, at, actor, file, created, already FROM ' . self::RUNS . ' ORDER BY id DESC LIMIT ' . self::RUNS_LISTED);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $runs[] = ['run' => (int) $r['id'], 'at' => (int) $r['at'], 'by' => (string) $r['actor'], 'file' => self::named((string) $r['file']), 'created' => (int) $r['created'], 'already' => (int) $r['already']];
            }
        }
        return ['ok' => true, 'available' => Wxr::available(), 'site' => ['pages' => $site['site'], 'blog' => $site['blog']]]
            + ($usable === null ? [] : ['refused' => $usable])
            + ['limits' => ['bytes' => self::screenLimit((string) ini_get('post_max_size'), (string) ini_get('memory_limit')), 'items' => Wxr::MAX_ITEMS, 'links' => self::MAX_LINKS], 'runs' => $runs]
            + (($seconds = $this->limits?->cutShort()) === null ? [] : ['timeLimit' => ['seconds' => $seconds, 'note' => Words::say('import.limit.time', ['count' => $seconds])]])
            + (($memory = $this->limits?->memoryLow()) === null ? [] : ['memoryLimit' => ['bytes' => $memory, 'note' => Words::say('import.limit.memory', ['limit' => self::megabytes($memory)])]]);
    }

    /** One import's report, each page said to be here or not (a restore may have taken it away). */
    private function runReport(int $run): array
    {
        if (!$this->hasTable(self::RUNS)) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $q = $this->db->prepare('SELECT report FROM ' . self::RUNS . ' WHERE id = ?');
        $q->execute([$run]);
        $report = json_decode((string) $q->fetchColumn(), true);
        if (!is_array($report) || !is_array($report['items'] ?? null)) {
            return [404, ['ok' => false, 'reason' => 'not-found']];
        }
        $here = array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM pages')->fetchAll(PDO::FETCH_COLUMN)), true);
        $trash = array_fill_keys(array_map('strval', $this->db->query('SELECT id FROM deleted_pages')->fetchAll(PDO::FETCH_COLUMN)), true);
        foreach ($report['items'] as &$item) {
            if (isset($item['id'])) {
                $item['here'] = isset($here[$item['id']]);
                $item['trash'] = isset($trash[$item['id']]);
            }
        }
        unset($item);
        return [200, ['ok' => true, 'run' => $run, 'report' => self::said($report)]];
    }

    // ------------------------------------------------------------ the check and the import

    /** What taking it in would make: the report, nothing written. */
    private function check(\Closure $read, array $file, array $extras = []): array
    {
        $plan = $this->plan($read, $file, ['check' => true] + $extras);
        $report = $plan['report'];
        [$posts, $kept] = $this->termPosts($plan, $file['sha256']);
        foreach ($kept as $pageId) {
            $report = self::noteOn($report, $pageId, self::note('terms-kept'));
        }
        $report['terms']['result'] = $this->estimateTerms($plan['termLists'], $posts);
        // The redirects the import would keep, as it chooses the categories and tags (redirects.md §2).
        if ($this->api->redirects() !== null) {
            $tax = $this->api->taxonomy();
            $lists = $plan['termLists'];
            $terms = $tax === null || $posts === [] || ($lists['category'] === [] && $lists['tag'] === []) ? [] : $this->termRedirects($lists, $this->usedLists($lists, $posts, $tax), null, $plan['termBases']);
            $report['redirects'] = $this->redirectCounts(array_column($plan['redirects'], null, 'from') + $terms, $plan['noRedirect'], null);
        }
        return self::said($report);
    }

    /**
     * Takes it in: everything decided first (plan), then written in one transaction, in which the
     * addresses and ids are counted again. Anything failing takes it all back.
     */
    private function import(\Closure $read, array $file, string $actor, array $extras = []): array
    {
        $plan = $this->plan($read, $file, $extras);
        // In steps (§13): written by a request of its own when this one converted pages for long.
        ($extras['steps'] ?? null)?->beforeWrite();
        $report = $plan['report'];
        // Written out (not self::ITEMS): test-operations.php reads every CREATE TABLE for Backups' lists.
        $this->db->exec('CREATE TABLE IF NOT EXISTS wp_import_items (
            source TEXT PRIMARY KEY,
            page TEXT NOT NULL,
            run INTEGER NOT NULL,
            wp_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            terms TEXT NOT NULL DEFAULT \'[]\',
            sha256 TEXT NOT NULL DEFAULT \'\'
        )');
        // The file each was taken in from (2026-12-10): a table made before has the column added.
        if (!in_array('sha256', array_column($this->db->query('PRAGMA table_info(wp_import_items)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
            $this->db->exec("ALTER TABLE wp_import_items ADD COLUMN sha256 TEXT NOT NULL DEFAULT ''");
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS wp_imports (
            id INTEGER PRIMARY KEY,
            at INTEGER NOT NULL,
            actor TEXT NOT NULL,
            file TEXT NOT NULL,
            sha256 TEXT NOT NULL,
            created INTEGER NOT NULL,
            already INTEGER NOT NULL,
            report TEXT NOT NULL
        )');
        $at = ($this->now)();
        if ($this->testHook !== null) {
            ($this->testHook)('planned');
        }
        // Writing many pages may take longer than the server lets a request run, and should not stop
        // when the browser goes; the check before it keeps the server's limit (it writes nothing).
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Counted again under the write lock: another screen may have made a page meanwhile. The top
            // page as it was made, which the plan takes as none, only while it still is (topAsMade).
            $site = $this->api->forImport();
            $ids = array_fill_keys($site['ids'], true);
            $asMade = ($plan['topAsMade'] ?? false) && $this->topAsMade();
            if ($asMade) {
                unset($ids['top']);
                if (($site['paths']['index.html'] ?? null) === 'top') {
                    unset($site['paths']['index.html']);
                }
            }
            $taken = $this->db->prepare('SELECT 1 FROM ' . self::ITEMS . ' i JOIN pages p ON p.id = i.page WHERE i.source = ?');
            // The names of the forms put (wp-plugin-data.md §2.5), decided again: another screen may
            // have put a form of that name meanwhile, or another import remembered one. A second on a
            // page (cf7-twice) too: its name still no one's (§2.11).
            $again = $plan['formNames'] === [] ? null : $this->importForms($plan['forms'], $plan['base']);
            $renamed = $again !== null && (array_intersect_key($again->names(), $plan['formNames']) !== $plan['formNames']
                || array_filter($plan['formCopies'], static fn (string $name): bool => !$again->free($name)) !== []);
            // The things of ACF's values and their lists' pages (wp-plugin-data.md §9.11), counted again too.
            $busy = $renamed || ($plan['data'] !== null && ImportData::busy($plan['data'], $ids, $site['paths'], $taken));
            foreach ($plan['writes'] as $w) {
                $taken->execute([$w['key']]);
                $busy = $busy || isset($ids[$w['id']]) || ($w['meta']['path'] !== null && isset($site['paths'][$w['meta']['path']])) || $taken->fetchColumn() !== false;
            }
            if ($busy) {
                throw new ImportRefused(409, 'import-busy', Words::say('import.refused.busy'));
            }
            // The posts to give their terms, read here, under the lock (termPosts).
            [$posts, $kept] = $this->termPosts($plan, $file['sha256']);
            foreach ($kept as $pageId) {
                $report = self::noteOn($report, $pageId, self::note('terms-kept'));
            }
            $this->db->prepare('INSERT INTO ' . self::RUNS . ' (at, actor, file, sha256, created, already, report) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$at, $actor, $file['name'], $file['sha256'], count($plan['writes']), $report['counts']['exists'], '{}']);
            $run = (int) $this->db->lastInsertId();
            // The records of the latest RUNS_KEPT imports are kept (each holds its report).
            $this->db->exec('DELETE FROM ' . self::RUNS . ' WHERE id NOT IN (SELECT id FROM (SELECT id FROM ' . self::RUNS . ' ORDER BY id DESC LIMIT ' . self::RUNS_KEPT . ') AS keep)');
            $meta = $this->db->prepare('INSERT INTO page_meta (id, title, date, description, path, seo_title, noindex) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $item = $this->db->prepare('INSERT OR REPLACE INTO ' . self::ITEMS . ' (source, page, run, wp_id, kind, terms, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($plan['writes'] as $w) {
                if ($asMade && $w['id'] === 'top') {
                    // The top page as it was made (classic-theme-import.md §3.11): its draft replaced, the
                    // one it had kept as the version before the import; its title and path WordPress's
                    // (it had no names of its own: topAsMade, read again under this lock).
                    (new PageStore($this->db, 'top', $this->now))->importDraft($w['source']);
                } else {
                    // As a page is made from the editor: revision 0, no versions, not published.
                    (new PageStore($this->db, $w['id']))->load($w['source']);
                }
                $meta->execute([$w['id'], $w['meta']['title'], $w['meta']['date'], $w['meta']['description'], $w['meta']['path'], $w['meta']['seoTitle'] ?? '', ($w['meta']['noindex'] ?? false) ? 1 : 0]);
                $item->execute([$w['key'], $w['id'], $run, $w['wp'], $w['kind'], json_encode($w['terms'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $file['sha256']]);
            }
            // The forms of Contact Form 7 put, under their names (§2.5): the table made when one is first
            // put, in the transaction (a failure takes it back too). A form is the old site's, its id and
            // its hash ('' for none): another export saying it is the same site, with a form of the same id
            // and another hash, is another form (§2.11); and its fields, which tell it from another form of
            // its name put in its place (§2.12). The columns added after the first have defaults: a backup
            // of before them is put back (Backups copies the columns both have), and one made before
            // "fields" has it added here. Written out: test-operations.php reads every CREATE TABLE for
            // Backups' lists.
            if ($again !== null) {
                $this->db->exec('CREATE TABLE IF NOT EXISTS wp_import_forms (
                    site TEXT NOT NULL,
                    cf7 INTEGER NOT NULL,
                    hash TEXT NOT NULL DEFAULT \'\',
                    name TEXT NOT NULL,
                    pages TEXT NOT NULL DEFAULT \'[]\',
                    run INTEGER NOT NULL,
                    fields TEXT NOT NULL DEFAULT \'\',
                    PRIMARY KEY (site, cf7, hash)
                )');
                if (!in_array('fields', array_column($this->db->query('PRAGMA table_info(wp_import_forms)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
                    $this->db->exec("ALTER TABLE wp_import_forms ADD COLUMN fields TEXT NOT NULL DEFAULT ''");
                }
                $form = $this->db->prepare('INSERT OR REPLACE INTO ' . self::FORMS . ' (site, cf7, hash, name, pages, run, fields) VALUES (?, ?, ?, ?, ?, ?, ?)');
                foreach ($again->record($plan['formUses']) as $cf7 => $r) {
                    $form->execute([$plan['base'], $cf7, $r['hash'], $r['name'], json_encode($r['pages'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $run, json_encode($r['fields'], JSON_THROW_ON_ERROR)]);
                }
            }
            // The things of ACF's values and their lists' pages, as drafts, remembered as the pages are.
            if ($plan['data'] !== null) {
                ImportData::write($this->db, $plan['data'], $run, $file['sha256']);
            }
            $this->termsGiven = null;
            $report['terms']['result'] = $this->giveTerms($plan['termLists'], $posts);
            // The old addresses kept, to go on to what they were (redirects.md §2), with the pages.
            $redirects = $this->api->redirects();
            if ($redirects !== null) {
                $rows = array_column($plan['redirects'], null, 'from') + ($this->termsGiven === null ? [] : $this->termRedirects($plan['termLists'], $this->termsGiven['used'], $this->termsGiven['map'], $plan['termBases']));
                $report['redirects'] = $this->redirectCounts($rows, $plan['noRedirect'], $redirects->add(array_values($rows), 'import', $run, $at));
            }
            if ($this->testHook !== null) {
                ($this->testHook)('write');
            }
            // Read back as the site tells its pages apart: each one is the kind it was made as.
            $kinds = $this->api->forCopy()['pages'];
            foreach ([...$plan['writes'], ...($plan['data'] ?? [])] as $w) {
                if (($kinds[$w['id']]['kind'] ?? null) !== $w['kind']) {
                    throw new \RuntimeException('the page ' . $w['id'] . ' is not read back as a ' . $w['kind']);
                }
            }
            $report['run'] = $run;
            $report['at'] = $at;
            $report['by'] = $actor;
            $this->db->prepare('UPDATE ' . self::RUNS . ' SET report = ? WHERE id = ?')->execute([json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $run]);
            // In steps: the run kept before COMMIT, for this request sent again (§13.1).
            ($extras['steps'] ?? null)?->toWrite($run, $at);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if ($this->testHook !== null) {
            ($this->testHook)('committed');
        }
        return $this->afterWrite($report, $run);
    }

    /**
     * What follows the COMMIT of an import (and of one in steps sent again after it, §13.1): the site
     * written again for the posts given terms, or the pages of the old addresses. Taken in already,
     * whatever happens here: said in the report.
     *
     * @return array{run: int, report: array}
     */
    private function afterWrite(array $report, int $run): array
    {
        // A published post given terms: its page, the lists of its categories and tags and the blog's
        // contents are written again, once (taxonomy.md §7). Drafts alone change nothing published, and
        // nothing is written. Taken in already, whatever happens here: said in the report.
        if ($report['terms']['result']['published'] > 0) {
            try {
                $this->api->rebuildSite();
                $report['terms']['result']['rebuilt'] = true;
            } catch (\Throwable $e) {
                error_log('wge: writing the site again after a WordPress import failed: ' . $e->getMessage());
                $report['terms']['result']['rebuilt'] = false;
            }
            $this->db->prepare('UPDATE ' . self::RUNS . ' SET report = ? WHERE id = ?')->execute([json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $run]);
        } elseif (($report['redirects']['made'] ?? 0) > 0) {
            // Those that lead to a page published already (one taken in before) go out now; rebuildSite
            // above does it too. Taken in already, whatever happens here.
            try {
                $this->api->syncRedirects();
            } catch (\Throwable $e) {
                error_log('wge: writing the pages of old addresses after a WordPress import failed: ' . $e->getMessage());
            }
        }
        return ['run' => $run, 'report' => self::said($report)];
    }

    // ------------------------------------------------------------ categories and tags (taxonomy.md §7)

    /**
     * The file's categories and tags as Taxonomy::import takes them, keyed by their slugs: names of
     * one line (cut to Taxonomy::MAX_NAME, as WordPress has 200 characters), WordPress's default
     * category left out while it has its own slug and name (one renamed is a category of the site's).
     *
     * @return array{category: list<array{name: string, slug: string, parent: string, description: string}>, tag: list<array{name: string, slug: string, description: string}>, shortened: int, default: ?string, cut: int}
     */
    private static function termLists(array $terms): array
    {
        $out = ['category' => [], 'tag' => [], 'shortened' => 0, 'default' => null, 'cut' => 0];
        foreach (['category' => 'category', 'post_tag' => 'tag'] as $taxonomy => $kind) {
            foreach ($terms[$taxonomy] ?? [] as $t) {
                $slug = trim((string) $t['slug']);
                $name = self::line((string) $t['name']);
                if ($kind === 'category' && $slug === self::DEFAULT_CATEGORY[0] && in_array($name, self::DEFAULT_CATEGORY[1], true)) {
                    $out['default'] = $slug;
                    continue;
                }
                $short = mb_strlen($name) > Taxonomy::MAX_NAME;
                if ($short) {
                    $name = mb_substr($name, 0, Taxonomy::MAX_NAME - 1) . '…';
                    $out['shortened']++;
                }
                $out[$kind][] = ['name' => $name, 'slug' => $slug, 'description' => self::line((string) $t['description']), 'short' => $short] + ($kind === 'category' ? ['parent' => trim((string) $t['parent'])] : []);
            }
        }
        return $out;
    }

    /**
     * A post's categories and tags, as termLists' keys (slugs, each once; the default category left
     * out), and whether it has more than a post may have (the rest are not given).
     *
     * @param list<array{taxonomy: string, slug: string}> $terms
     * @return array{0: array{category: list<string>, tag: list<string>}, 1: bool}
     */
    private static function giveOf(array $terms, array $lists): array
    {
        $give = ['category' => [], 'tag' => []];
        foreach ($terms as $t) {
            $kind = ['category' => 'category', 'post_tag' => 'tag'][$t['taxonomy']] ?? null;
            $slug = trim((string) $t['slug']);
            if ($kind !== null && $slug !== '' && !($kind === 'category' && $slug === $lists['default']) && !in_array($slug, $give[$kind], true)) {
                $give[$kind][] = $slug;
            }
        }
        $cut = count($give['category']) > Taxonomy::MAX_ON_POST['category'] || count($give['tag']) > Taxonomy::MAX_ON_POST['tag'];
        foreach (Taxonomy::MAX_ON_POST as $kind => $max) {
            $give[$kind] = array_slice($give[$kind], 0, $max);
        }
        return [$give, $cut];
    }

    /** Whether an item named more terms than were read (Wxr::MAX_ITEM_TERMS). */
    private static function moreTerms(array $it): bool
    {
        return ($it['moreTerms'] ?? 0) > 0;
    }

    /**
     * The posts to give their terms: each made now that has some in the file, and each taken in
     * before that has none now, if it came from this same file or is a draft (not published nor
     * scheduled). A guid is easy to guess (?p=12): another file must not change the categories of
     * what is, or will be, published (review 2026-12-10). One with terms keeps them (they may have
     * been changed here since). Also the ids of those left as they are for being published.
     *
     * @return array{0: list<array{0: string, 1: array{category: list<string>, tag: list<string>}}>, 1: list<string>}
     */
    private function termPosts(array $plan, string $sha256): array
    {
        $some = static fn (array $give): bool => $give['category'] !== [] || $give['tag'] !== [];
        $posts = array_values(array_filter($plan['posts'], static fn (array $p): bool => $some($p[1])));
        $existing = array_filter($plan['existing'], static fn (array $p): bool => $some($p[2]));
        $kept = [];
        if ($existing === []) {
            return [$posts, $kept];
        }
        $tables = array_flip($this->db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        // Taken in before 2026-12-10, a record has no file: none is the same.
        $file = in_array('sha256', array_column($this->db->query('PRAGMA table_info(' . self::ITEMS . ')')->fetchAll(PDO::FETCH_ASSOC), 'name'), true) ? 'i.sha256' : "''";
        // A post only, as it was taken in and as it is (a page has a path): never a page another file names a post.
        $before = $this->db->prepare('SELECT ' . $file . ' AS sha256, p.published FROM ' . self::ITEMS . ' i JOIN pages p ON p.id = i.page JOIN page_meta m ON m.id = i.page WHERE i.source = ? AND i.page = ? AND i.kind = \'post\' AND m.path IS NULL');
        $scheduled = isset($tables['schedules']) ? $this->db->prepare('SELECT 1 FROM schedules WHERE page = ? AND failed IS NULL') : null;
        $has = isset($tables['terms'], $tables['post_terms']) ? $this->db->prepare('SELECT 1 FROM post_terms pt JOIN terms t ON t.id = pt.term WHERE pt.page = ? LIMIT 1') : null;
        foreach ($existing as [$pageId, $key, $give]) {
            $before->execute([$key, $pageId]);
            $row = $before->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                continue;
            }
            $draft = $row['published'] === null;
            if ($draft && $scheduled !== null) {
                $scheduled->execute([$pageId]);
                $draft = $scheduled->fetchColumn() === false;
            }
            if ((string) $row['sha256'] !== $sha256 && !$draft) {
                $kept[] = $pageId;
                continue;
            }
            if ($has !== null) {
                $has->execute([$pageId]);
                if ($has->fetchColumn() !== false) {
                    continue;
                }
            }
            $posts[] = [$pageId, $give];
        }
        return [$posts, $kept];
    }

    /** The report's terms.result before anything is made. */
    private static function termResult(array $lists, bool $usable): array
    {
        return [
            'usable' => $usable,
            'category' => ['count' => count($lists['category']), 'made' => 0, 'found' => 0],
            'tag' => ['count' => count($lists['tag']), 'made' => 0, 'found' => 0],
            'skipped' => [],
            'skippedCount' => 0,
            'unused' => 0,
            'deepCut' => 0,
            'shortened' => 0,
            'default' => $lists['default'] !== null,
            'cut' => $lists['cut'],
            'posts' => 0,
            'published' => 0,
        ];
    }

    /**
     * Of the file's categories and tags, those to make (review 2026-12-10: a file of 2,000 of each,
     * one of them given, made them all, kept the write lock 8.5 s and left no room for another; a
     * chain of 1,999 categories wrote 2,000 pages when its last was published): those the posts are
     * given, with their parents in the file, MAX_LEVELS levels at most counting those already here
     * (one deeper is put at the top), MAX_MADE new ones of a kind at most (the rest are said as
     * "too-many-at-once", in the order Taxonomy::import makes them). The import and the check make
     * the same choice. "unused": how many of the file's the posts do not use.
     *
     * @return array{category: list<array>, tag: list<array>, unused: int, deepCut: int, shortened: int, atOnce: list<array{kind: string, key: string, reason: string}>}
     */
    private function usedLists(array $lists, array $posts, Taxonomy $tax): array
    {
        $keyOf = static fn (array $t): string => $t['slug'] !== '' ? $t['slug'] : $t['name'];
        $byKey = ['category' => [], 'tag' => []];
        foreach (['category', 'tag'] as $kind) {
            foreach ($lists[$kind] as $t) {
                $byKey[$kind][$keyOf($t)] ??= $t;
            }
        }
        $used = ['category' => [], 'tag' => []];
        foreach ($posts as [, $give]) {
            foreach ($give as $kind => $keys) {
                foreach ($keys as $key) {
                    if (isset($byKey[$kind][$key])) {
                        $used[$kind][$key] = true;
                    }
                }
            }
        }
        foreach (array_keys($used['category']) as $key) {
            $t = $byKey['category'][(string) $key];
            $seen = [(string) $key => true];
            for ($n = 1; $n < self::MAX_LEVELS; $n++) {
                $parent = $t['parent'];
                if ($parent === '' || !isset($byKey['category'][$parent]) || isset($seen[$parent])) {
                    break;
                }
                $seen[$parent] = true;
                $used['category'][$parent] = true;
                $t = $byKey['category'][$parent];
            }
        }
        $here = ['category' => [], 'tag' => []];
        $depth = [];
        if ($tax->exists()) {
            foreach (['category', 'tag'] as $kind) {
                foreach ($tax->all($kind) as $r) {
                    $here[$kind][$r['slug']] = true;
                    $depth[$r['slug']] = $r['depth'];
                }
            }
        }
        $out = ['unused' => 0, 'deepCut' => 0, 'shortened' => 0, 'atOnce' => []];
        $kept = ['category' => [], 'tag' => []];
        $levels = [];
        foreach (['category', 'tag'] as $kind) {
            $new = 0;
            $chosen = array_values(array_filter($lists[$kind], static fn (array $t): bool => isset($used[$kind][$keyOf($t)])));
            $out['unused'] += count($lists[$kind]) - count($chosen);
            foreach (self::inOrder($kind, $chosen) as [$t, $top]) {
                $key = $keyOf($t);
                $slug = Taxonomy::slugFor($t['slug'], $t['name']);
                if (isset($here[$kind][$slug])) {
                    $levels[$key] = $depth[$slug] ?? 0;
                    $kept[$kind][$key] = $t;
                    continue;
                }
                if ($new >= self::MAX_MADE) {
                    $out['atOnce'][] = ['kind' => $kind, 'key' => $key, 'reason' => 'too-many-at-once'];
                    continue;
                }
                if ($kind === 'category') {
                    $parent = $top ? '' : $t['parent'];
                    $parentSlug = Taxonomy::slugFor($parent, '');
                    $level = $parent === '' ? 0 : (isset($levels[$parent]) ? $levels[$parent] + 1 : (isset($depth[$parentSlug]) ? $depth[$parentSlug] + 1 : 0));
                    if ($level >= self::MAX_LEVELS) {
                        $t['parent'] = '';
                        $level = 0;
                        $out['deepCut']++;
                    }
                    $levels[$key] = $level;
                }
                $new++;
                $kept[$kind][$key] = $t;
            }
            $out[$kind] = [];
            foreach ($chosen as $t) {
                if (isset($kept[$kind][$keyOf($t)])) {
                    $out[$kind][] = $kept[$kind][$keyOf($t)];
                    $out['shortened'] += $t['short'] ?? false ? 1 : 0;
                }
            }
        }
        return $out;
    }

    /**
     * Makes the file's categories and tags and gives each post its own (taxonomy.md §7), inside the
     * import's transaction (Taxonomy works in a savepoint of it). Nothing is made when no post is
     * given any: a blog without categories and tags keeps no tables of them (§2.1).
     */
    private function giveTerms(array $lists, array $posts): array
    {
        $tax = $this->api->taxonomy();
        $result = self::termResult($lists, $tax !== null);
        if ($tax === null || $posts === [] || ($lists['category'] === [] && $lists['tag'] === [])) {
            return $result;
        }
        $used = $this->usedLists($lists, $posts, $tax);
        $result = ['unused' => $used['unused'], 'deepCut' => $used['deepCut'], 'shortened' => $used['shortened']] + $result;
        if ($used['category'] === [] && $used['tag'] === []) {
            return self::skippedTerms($result, $lists, $used['atOnce']);
        }
        $had = $tax->exists();
        $this->db->exec('SAVEPOINT wp_terms');
        $map = $tax->import($used['category'], $used['tag']);
        // Their old addresses go on to them (termRedirects).
        $this->termsGiven = ['used' => $used, 'map' => $map];
        foreach (['categories' => 'category', 'tags' => 'tag'] as $list => $kind) {
            foreach ($map[$list] as $made) {
                $result[$kind][$made['created'] ? 'made' : 'found']++;
            }
        }
        $result = self::skippedTerms($result, $lists, [...$used['atOnce'], ...$map['skipped']]);
        if (!$had && $map['categories'] === [] && $map['tags'] === []) {
            // None could be made: no tables either.
            $this->db->exec('ROLLBACK TO wp_terms');
            $this->db->exec('RELEASE SAVEPOINT wp_terms');
            return $result;
        }
        $published = $this->db->prepare('SELECT published IS NOT NULL FROM pages WHERE id = ?');
        foreach ($posts as [$pageId, $give]) {
            $ids = self::idsOf($give, ['category' => $map['categories'], 'tag' => $map['tags']]);
            if ($ids['category'] === [] && $ids['tag'] === []) {
                continue;
            }
            $given = $tax->assign($pageId, $ids['category'], $ids['tag']);
            if (!($given['ok'] ?? false)) {
                throw new \RuntimeException('the terms of ' . $pageId . ' were refused: ' . ($given['reason'] ?? ''));
            }
            $result['posts']++;
            $published->execute([$pageId]);
            $result['published'] += (int) $published->fetchColumn();
        }
        $this->db->exec('RELEASE SAVEPOINT wp_terms');
        return $result;
    }

    /**
     * What giveTerms would do, read and never written (the check): each one found as Taxonomy::import
     * finds it (its slug, else its name under the same parent; parents first) or made while there is
     * room. The import says the same numbers (test-wp-import.php part 16).
     */
    private function estimateTerms(array $lists, array $posts): array
    {
        $tax = $this->api->taxonomy();
        $result = self::termResult($lists, $tax !== null);
        if ($tax === null || $posts === [] || ($lists['category'] === [] && $lists['tag'] === [])) {
            return $result;
        }
        $used = $this->usedLists($lists, $posts, $tax);
        $result = ['unused' => $used['unused'], 'deepCut' => $used['deepCut'], 'shortened' => $used['shortened']] + $result;
        $nameKey = static fn (string $name, ?int $parent): string => mb_strtolower($name) . "\0" . ($parent ?? '');
        $maps = ['category' => [], 'tag' => []];
        $skipped = $used['atOnce'];
        $new = 0;
        foreach (['category', 'tag'] as $kind) {
            $bySlug = [];
            $byName = [];
            $rows = $tax->all($kind);
            foreach ($rows as $r) {
                $bySlug[$r['slug']] = $r['id'];
                $byName[$nameKey($r['name'], $kind === 'tag' ? null : $r['parent'])] ??= $r['id'];
            }
            $count = count($rows);
            foreach (self::inOrder($kind, $used[$kind]) as [$t, $top]) {
                $key = $t['slug'] !== '' ? $t['slug'] : $t['name'];
                $parent = null;
                if ($kind === 'category' && !$top && $t['parent'] !== '') {
                    $parent = $maps['category'][$t['parent']]['id'] ?? $bySlug[Taxonomy::slugFor($t['parent'], '')] ?? null;
                }
                $name = Taxonomy::cleanName($t['name']);
                if ($name === null) {
                    $skipped[] = ['kind' => $kind, 'key' => $key, 'reason' => 'invalid-name'];
                    continue;
                }
                $slug = Taxonomy::slugFor($t['slug'], $name);
                $found = $bySlug[$slug] ?? $byName[$nameKey($name, $kind === 'tag' ? null : $parent)] ?? null;
                if ($found !== null) {
                    $maps[$kind][$key] = ['id' => $found, 'created' => false];
                    $result[$kind]['found']++;
                    continue;
                }
                if ($count >= Taxonomy::MAX_TERMS) {
                    $skipped[] = ['kind' => $kind, 'key' => $key, 'reason' => 'too-many'];
                    continue;
                }
                $id = -(++$new);
                $bySlug[$slug] ??= $id;
                $byName[$nameKey($name, $kind === 'tag' ? null : $parent)] ??= $id;
                $maps[$kind][$key] = ['id' => $id, 'created' => true];
                $result[$kind]['made']++;
                $count++;
            }
        }
        $result = self::skippedTerms($result, $lists, $skipped);
        if (!$tax->exists() && $maps['category'] === [] && $maps['tag'] === []) {
            return $result;
        }
        $published = $this->db->prepare('SELECT published IS NOT NULL FROM pages WHERE id = ?');
        foreach ($posts as [$pageId, $give]) {
            $ids = self::idsOf($give, $maps);
            if ($ids['category'] !== [] || $ids['tag'] !== []) {
                $result['posts']++;
                $published->execute([$pageId]);
                $result['published'] += (int) $published->fetchColumn();
            }
        }
        return $result;
    }

    /**
     * A kind's list in the order Taxonomy::import makes it: each key once (the first), a category
     * after its parent; one of a loop of parents at the top ($top).
     *
     * @return list<array{0: array, 1: bool}>
     */
    private static function inOrder(string $kind, array $list): array
    {
        $waiting = [];
        foreach ($list as $t) {
            $key = $t['slug'] !== '' ? $t['slug'] : $t['name'];
            if ($key !== '' && !isset($waiting[$key])) {
                $waiting[$key] = $t;
            }
        }
        if ($kind === 'tag') {
            return array_map(static fn (array $t): array => [$t, false], array_values($waiting));
        }
        $out = [];
        while ($waiting !== []) {
            $progress = false;
            foreach ($waiting as $key => $t) {
                if ($t['parent'] !== '' && $t['parent'] !== (string) $key && isset($waiting[$t['parent']])) {
                    continue;
                }
                $out[] = [$t, false];
                unset($waiting[$key]);
                $progress = true;
            }
            if (!$progress) {
                $key = array_key_first($waiting);
                $out[] = [$waiting[$key], true];
                unset($waiting[$key]);
            }
        }
        return $out;
    }

    /**
     * A post's keys as the ids they were made or found as, each once, as many as a post may have.
     *
     * @return array{category: list<int>, tag: list<int>}
     */
    private static function idsOf(array $give, array $maps): array
    {
        $ids = ['category' => [], 'tag' => []];
        foreach ($give as $kind => $keys) {
            foreach ($keys as $key) {
                $id = $maps[$kind][$key]['id'] ?? null;
                if ($id !== null && !in_array($id, $ids[$kind], true)) {
                    $ids[$kind][] = $id;
                }
            }
            $ids[$kind] = array_slice($ids[$kind], 0, Taxonomy::MAX_ON_POST[$kind]);
        }
        return $ids;
    }

    /** The terms left out, by name (TERMS_LISTED of them) with why, and counted. */
    private static function skippedTerms(array $result, array $lists, array $skipped): array
    {
        $names = [];
        foreach (['category', 'tag'] as $kind) {
            foreach ($lists[$kind] as $t) {
                $names[$kind][$t['slug'] !== '' ? $t['slug'] : $t['name']] ??= $t['name'];
            }
        }
        foreach ($skipped as $s) {
            if (count($result['skipped']) < self::TERMS_LISTED) {
                $result['skipped'][] = ['kind' => $s['kind'], 'name' => (string) ($names[$s['kind']][$s['key']] ?? $s['key']), 'reason' => $s['reason']];
            }
            $result['skippedCount']++;
        }
        return $result;
    }

    /**
     * Everything an import would do, decided from the file and the site as it is now: the report, the
     * pages to write and the posts to give their terms. $extras: the export's table of addresses
     * ("links", readLinks), when the file is one of several (§12.1), its Yoast SEO's data
     * ("yoast", readYoast, §12.2), its All in One SEO's ("aioseo", readAioseo, §12.7), and the forms
     * of Contact Form 7 ("forms", ImportForms::read,
     * wp-plugin-data.md §2.5): sent back with the old site's address, the names of those put
     * ("formNames", by id) and where each page made shows a form ("formUses"), for the import to decide
     * them again under its lock and remember them.
     *
     * @return array{report: array, writes: list<array>, posts: list<array{0: string, 1: array}>, existing: list<array{0: string, 1: string, 2: array}>, termLists: array, forms: ?list<array>, base: string, formNames: array<int, string>, formUses: list<array>}
     */
    private function plan(\Closure $read, array $file, array $extras = []): array
    {
        $site = $this->api->forImport();
        $usable = $this->usable($site);
        if ($usable !== null) {
            throw new ImportRefused(409, 'import-site', $usable);
        }
        try {
            $wxr = $read();
        } catch (WxrError $e) {
            throw new ImportRefused(422, 'import-invalid', $e->getMessage(), ['code' => $e->errorCode]);
        }

        $source = $wxr['site'];
        $base = rtrim($source['baseBlogUrl'] !== '' ? $source['baseBlogUrl'] : ($source['link'] !== '' ? $source['link'] : $source['baseSiteUrl']), '/');
        $basePath = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
        $hosts = [];
        foreach ([$source['baseBlogUrl'], $source['baseSiteUrl'], $source['link']] as $url) {
            $host = self::host($url);
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }
        $hosts = array_keys($hosts);
        $links = $extras['links'] ?? null;
        if ($links !== null && !in_array(self::host($links['base']), $hosts, true)) {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.links-site'), ['code' => 'links-site']);
        }

        // The export's pictures, reusable blocks and pages, by WordPress's id.
        $attachments = [];
        $reusable = [];
        $byId = [];
        foreach ($wxr['items'] as $it) {
            if ($it['type'] === 'attachment') {
                $attachments[$it['id']] = ['url' => $it['attachmentUrl'] !== '' ? $it['attachmentUrl'] : $it['guid'], 'alt' => (string) ($it['meta']['_wp_attachment_image_alt'] ?? ''), 'parent' => $it['parent']];
            } elseif ($it['type'] === 'wp_block') {
                $reusable[$it['id']] = $it['content'];
            } elseif ($it['type'] === 'page') {
                $byId[$it['id']] = $it;
            }
        }

        // What was taken in before, and as what: a page stays a page whatever another file names it.
        [$known, $knownKind] = $this->knownItems();
        $ids = array_fill_keys($site['ids'], true);
        $trash = array_fill_keys($site['deleted'], true);
        $paths = $site['paths'];
        // The top page as it was made, which nobody wrote in (classic-theme-import.md §3.11): taken as
        // none, so that WordPress's front page becomes it (write() replaces its draft, keeping it).
        $topAsMade = $this->topAsMade();
        if ($topAsMade) {
            unset($ids['top']);
            if (($paths['index.html'] ?? null) === 'top') {
                unset($paths['index.html']);
            }
        }
        $pathOf = array_flip($paths);

        $others = ['comments' => 0, 'attachments' => 0, 'reusable' => 0, 'menus' => 0, 'theme' => 0, 'forms' => [], 'customFields' => [], 'types' => [], 'statuses' => []];
        $entries = [];
        $seen = [];
        // First the addresses (pages need theirs to say where links go), then the contents.
        foreach ($wxr['items'] as $index => $it) {
            $type = $it['type'];
            if ($type !== 'post' && $type !== 'page') {
                match (true) {
                    $type === 'attachment' => $others['attachments']++,
                    $type === 'nav_menu_item' => $others['menus']++,
                    $type === 'wp_block' => $others['reusable']++,
                    $type === 'wpcf7_contact_form' => $others['forms'][] = mb_substr(self::line($it['title']), 0, 200),
                    in_array($type, self::THEME, true) => $others['theme']++,
                    default => $others['types'][mb_substr($type, 0, 200)] = ($others['types'][mb_substr($type, 0, 200)] ?? 0) + 1,
                };
                continue;
            }
            if (in_array($it['status'], self::LEFT, true)) {
                $others['statuses'][mb_substr($it['status'], 0, 50)] = ($others['statuses'][mb_substr($it['status'], 0, 50)] ?? 0) + 1;
                continue;
            }
            $others['comments'] += $it['comments'];
            foreach ($it['customFields'] as $field) {
                $field = mb_substr((string) $field, 0, 200);
                $others['customFields'][$field] = ($others['customFields'][$field] ?? 0) + 1;
            }
            $key = $it['guid'] !== '' ? $it['guid'] : $base . '/?p=' . $it['id'];
            $entry = [
                'wp' => $it['id'],
                'type' => $type,
                'status' => $it['status'],
                'title' => self::line($it['title']),
                'author' => $wxr['authors'][$it['creator']] ?? $it['creator'],
                'date' => preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}/', $it['date'], $d) === 1 ? $d[0] : '',
                'oldUrl' => $it['link'],
                'action' => 'skip',
                'notes' => [],
                'images' => [],
                'terms' => array_map(static fn (array $t): array => ['taxonomy' => $t['taxonomy'], 'slug' => $t['slug']], $it['terms']),
            ];
            // A guid of a list's page's form (ImportData::LIST_SOURCE) is that page's record alone (wp-plugin-data.md §9.11).
            if (isset($seen[$key]) || str_starts_with($key, ImportData::LIST_SOURCE)) {
                $entries[] = $entry + ['reason' => 'duplicate', 'message' => $this->skipped('duplicate')];
                continue;
            }
            $seen[$key] = true;
            // One record a guid: an item of a guid taken in as a thing of a data type (wp-plugin-data.md §9.11) is not made again as a post or a page.
            if (isset($known[$key]) && isset($ids[$known[$key]]) && ($knownKind[$key] ?? null) === 'entry') {
                $entries[] = $entry + ['reason' => 'duplicate', 'message' => $this->skipped('duplicate')];
                continue;
            }
            if (isset($known[$key]) && isset($ids[$known[$key]])) {
                $id = $known[$key];
                $reason = isset($trash[$id]) ? 'exists-trash' : 'exists';
                $kind = $knownKind[$key] ?? $type;
                $entries[] = ['action' => 'exists', 'reason' => $reason, 'message' => $this->skipped($reason), 'id' => $id, 'kind' => $kind, 'key' => $key, 'address' => $kind === 'post' ? $this->postHref($id, $site) : self::pageHref($pathOf[$id] ?? Site::defaultPath($id))] + $entry;
                continue;
            }
            $skip = match (true) {
                $type === 'post' && !$site['blog'] => 'no-blog',
                $type === 'page' && !$site['site'] => 'no-pages',
                $it['tooLong'] => 'too-long',
                default => null,
            };
            if ($skip !== null) {
                $entries[] = $entry + ['reason' => $skip, 'message' => $this->skipped($skip)];
                continue;
            }
            $notes = [];
            if ($type === 'page') {
                [$path, $notes] = $this->pagePath($it, $byId, $basePath, $hosts, $ids, $paths);
                // "top" is the page at index.html only (top.html would otherwise take it).
                $id = self::pageIdFor($path, $path === 'index.html' ? $ids : $ids + ['top' => true]);
                $paths[$path] = $id;
                $entry += ['path' => $path, 'address' => self::pageHref($path)];
            } else {
                $date = $this->dateOf($it['date'], $notes);
                $id = self::postIdFor($date, $key, $ids);
                $entry['date'] = $date;
                $entry += ['address' => $this->postHref($id, $site)];
            }
            $ids[$id] = true;
            $entry['notes'] = $notes;
            // (The top page as it was made, replaced: said, so that a screen can say what became of it.)
            if ($id === 'top' && $topAsMade) {
                $entry['replaces'] = 'top-as-made';
            }
            $entries[] = ['action' => 'create', 'id' => $id, 'kind' => $type, 'key' => $key, 'index' => $index] + $entry;
        }

        // The posts and pages of the export's other files (content/links.json, §12.1): where those
        // taken in before are, and where the others will be when their files are taken in.
        $linked = $links === null ? [] : $this->linked($links['items'], $seen, $known, $knownKind, $site, $ids, $paths, $pathOf, $byId, $base, $basePath, $hosts);

        // Where an old address goes now: the pages and posts made, and those taken in before.
        [$map, $via] = $this->mapOf($entries, $linked, $base, $site);
        $usage = ['used' => 0, 'planned' => 0, 'files' => []];
        $linkTo = self::linkToOf($map, $via, $hosts, $usage);

        // The forms of Contact Form 7 sent with the file (wp-plugin-data.md §2.5): named here, put where
        // the pages show them.
        $forms = $extras['forms'] ?? null;
        $importForms = $forms === null ? null : $this->importForms($forms, $base);
        $formUses = [];
        // ACF's values sent with the file (wp-plugin-data.md §9.11): the posts' and pages' tables made
        // with them, then the things of the data types.
        $acf = $extras['acf'] ?? null;
        $data = $acf === null ? null : new ImportData($this->db, $this->format, $acf, $wxr, $site, $this->api->dataTypes(), $base, $known, $knownKind, ($extras['check'] ?? false) === true, elsewhere: $links['all'] ?? [], linkTo: $linkTo, hosts: $hosts);
        // The lists' pages its values may point to, before the posts' and pages' tables are made (their ids and paths are planned).
        $data?->planLists($ids, $paths);

        $memory = $this->stepMemory ?? (string) ini_get('memory_limit');
        $this->elements = WpContent::elementsFor($memory);
        $content = new WpContent($this->format, WpContent::sanitizerFor($this->format), $attachments, $reusable, $linkTo, $hosts, $base, $this->elements, $importForms);
        // With the posts' layout published, a post's title is its PostTitle: no heading 1 of it is
        // written in its text (classic-theme-import.md §8.3 の 2, §3.7.8). Without one, as before (the
        // blog's own frame shows the text's heading 1). The pages keep theirs. Asked once (it reads the layout).
        $postsInLayout = $this->api->postsInLayout();
        // The sources of the pages to write, kept until the transaction: past sourceBudget (or the
        // converter's budget for the file's expanding), the rest wait for another import, not converted.
        $budget = self::sourceBudget($memory);
        $kept = 0;
        $full = false;
        $termsRead = $this->terms($wxr);
        $lists = self::termLists($termsRead);
        $yoast = $extras['yoast'] ?? null;
        $yoastUsed = 0;
        $aioseo = $extras['aioseo'] ?? null;
        $aioseoUsed = 0;
        $sspUsed = 0;
        $writes = [];
        $posts = [];
        $existing = [];
        // In steps (§13): the pages converted by the requests before are taken as they were made, while
        // all that decides how they are made is as it was then (the site's pages, addresses and ids,
        // what was taken in before, the layout, the data types, the file and what came with it, as
        // planned above, and the form its report is kept in: KEPT_FORM); else the import is refused, to be started again. Not memory_limit nor the
        // day: the first request's are every request's (stepMemory, stepAt; §13.1).
        $steps = $extras['steps'] ?? null;
        $steps?->begin(hash('sha256', serialize([self::KEPT_FORM, $site, $known, $knownKind, $topAsMade, $postsInLayout, $this->api->dataTypes(), $entries, $map, $via, $ids, $paths, $linked, array_diff_key($extras, ['steps' => true])])),
            count(array_filter($entries, static fn (array $e): bool => $e['action'] === 'create')));
        foreach ($entries as $n => $e) {
            if ($e['action'] === 'exists' && $e['kind'] === 'post') {
                $existing[] = [$e['id'], $e['key'], self::giveOf($e['terms'], $lists)[0]];
            }
            if ($e['action'] !== 'create') {
                continue;
            }
            $it = $wxr['items'][$e['index']];
            $notes = $e['notes'];
            [$give, $cut] = $e['kind'] === 'post' ? self::giveOf($e['terms'], $lists) : [[], false];
            $cut = $cut || ($e['kind'] === 'post' && self::moreTerms($it));
            if ($cut) {
                $notes[] = self::note('terms-cut', Words::keep('import.detail.terms', ['categories' => count($give['category']), 'tags' => count($give['tag'])]));
            }
            $title = self::title($it['title'], $notes);
            // The SEO plugins' description, and their titles for search results said (§12.2, §12.6,
            // §12.7): the exports first (written by the plugins active then), then the post meta.
            $seo = self::yoast($it, $e['kind'], $yoast, $source['title'], $notes);
            $yoastUsed += $seo['used'] ? 1 : 0;
            $aio = self::aioseo($it, $e['kind'], $aioseo, $notes);
            $sspOf = self::ssp($it, $source['title'], $notes);
            $ssp = $sspOf['description'];
            [$metadesc, $from] = self::firstDescription([['yoast', $seo['data']], ['aioseo', $aio['description']], ['yoast', $seo['meta']], ['ssp', $ssp]], $notes);
            $aioseoUsed += $from === 'aioseo' || $aio['title'] !== '' ? 1 : 0;
            // Their title for search results and noindex put in (B11, §12.9), in the same order. The
            // exports' noindex is the plugin's decision for the page as it was then, which for one not
            // published may be "not public" rather than the operator's: taken for published ones only.
            // Nor where the site discouraged search engines (blogPublic 0, the review of #253 I1): All
            // in One SEO's head (its robots) may say only that of every post; each post's own (its post
            // meta) is still taken. Said once in the report.
            $live = $it['status'] === 'publish' && ($extras['blogPublic'] ?? null) !== 0;
            [$seoTitle, $noindex] = self::seoOf([
                ['yoast', $seo['titleData'] ? $seo['title'] : '', $live ? $seo['noindexData'] : null],
                ['aioseo', $aio['title'], $live ? $aio['noindex'] : null],
                ['yoast', $seo['titleData'] ? '' : $seo['title'], $seo['noindexMeta']],
                ['ssp', $sspOf['title'], $sspOf['noindex']],
            ], $notes);
            $sspUsed += $from === 'ssp' ? 1 : 0;
            $description = self::description($metadesc, $from, $it['excerpt'], $notes);
            if ($it['status'] === 'private') {
                $notes[] = self::note('was-private');
            }
            if ($it['protected']) {
                $notes[] = self::note('was-protected');
            }
            if ($it['status'] === 'future') {
                $notes[] = self::note('was-future', $it['date']);
            }
            $builder = self::builderOf($it);
            if ($builder !== null) {
                $notes[] = self::note('page-builder', $builder);
            }
            $thumb = (int) ($it['meta']['_thumbnail_id'] ?? 0);
            $featured = isset($attachments[$thumb]) ? ['url' => $attachments[$thumb]['url'], 'alt' => $attachments[$thumb]['alt']] : null;
            unset($entries[$n]['index']);
            if ($full) {
                $entries[$n] = ['action' => 'skip', 'reason' => 'too-big-file', 'message' => $this->skipped('too-big-file')] + array_diff_key($e, array_flip(['id', 'kind', 'address', 'path', 'index']));
                continue;
            }
            // Its ACF values' table, at the end (§3.6): one that makes the page too large is left out, said.
            $table = $data?->table($it, $e['kind'], $this->elements);
            $heading = !($postsInLayout && $e['kind'] === 'post');
            // Converted here, or by a request before (in steps): the page made and whether its ACF table
            // was left out, or why none was made.
            $outcome = $steps?->taken($n, $e['id'], $e['key']);
            // A page converted by a request before, read back from the data folder: its source checked
            // as the converter checked it (WpContent::readsBack) before it is written (§13.1).
            if (isset($outcome['made']) && !$content->readsBack($outcome['made']['source'])) {
                throw new \RuntimeException('a page kept by an import in steps does not read back as it was written');
            }
            if ($outcome === null) {
                $steps?->next($content);
                try {
                    try {
                        $outcome = ['made' => $content->page($title, $it['content'], $e['kind'] === 'page' ? ($extras['pageWidth'] ?? 'normal') : 'narrow', $featured, $it['link'], $it['id'], $table['nodes'] ?? [], $heading), 'tableLeft' => false];
                    } catch (ContentTooBig $tooBig) {
                        if (($table['nodes'] ?? []) === [] || $tooBig->reason === 'too-big-file') {
                            throw $tooBig;
                        }
                        $outcome = ['made' => $content->page($title, $it['content'], $e['kind'] === 'page' ? ($extras['pageWidth'] ?? 'normal') : 'narrow', $featured, $it['link'], $it['id'], [], $heading), 'tableLeft' => true];
                    }
                } catch (ContentTooBig $tooBig) {
                    $outcome = ['skip' => $tooBig->reason];
                } catch (\Throwable) {
                    $outcome = ['skip' => 'unconvertible'];
                }
                $steps?->keep($n, $e['id'], $e['key'], $outcome, $content);
            }
            if (isset($outcome['skip'])) {
                $reason = $outcome['skip'];
                $full = $reason === 'too-big-file';
                $entries[$n] = ['action' => 'skip', 'reason' => $reason, 'message' => $this->skipped($reason)] + array_diff_key($e, array_flip(['id', 'kind', 'address', 'path', 'index']));
                continue;
            }
            $made = $outcome['made'];
            if ($outcome['tableLeft']) {
                $table = ['nodes' => [], 'notes' => [ImportData::tableLeft()], 'images' => $table['images'] ?? []];
            }
            if (strlen($made['source']) > self::MAX_SOURCE) {
                $entries[$n] = ['action' => 'skip', 'reason' => 'too-long', 'message' => $this->skipped('too-long')] + array_diff_key($e, array_flip(['id', 'kind', 'address', 'path', 'index']));
                continue;
            }
            if ($kept + strlen($made['source']) > $budget) {
                $full = true;
                $entries[$n] = ['action' => 'skip', 'reason' => 'too-big-file', 'message' => $this->skipped('too-big-file')] + array_diff_key($e, array_flip(['id', 'kind', 'address', 'path', 'index']));
                continue;
            }
            $kept += strlen($made['source']);
            $entries[$n]['title'] = $title;
            $entries[$n]['notes'] = [...$notes, ...$made['notes'], ...($table['notes'] ?? [])];
            // The pictures listed are the first IMAGES_LISTED; all are counted (those of ACF's values too).
            $pictures = [...$made['images'], ...($table['images'] ?? [])];
            $entries[$n]['images'] = array_slice($pictures, 0, self::IMAGES_LISTED);
            $entries[$n]['imageCount'] = count($pictures);
            $writes[] = [
                'id' => $e['id'],
                'kind' => $e['kind'],
                'key' => $e['key'],
                'wp' => $e['wp'],
                'terms' => $e['kind'] === 'post' ? $e['terms'] : [],
                'source' => $made['source'],
                'meta' => ['title' => $title, 'date' => $e['kind'] === 'post' ? $e['date'] : '', 'description' => $description, 'path' => $e['kind'] === 'page' ? $e['path'] : null, 'seoTitle' => $seoTitle, 'noindex' => $noindex],
            ];
            if ($e['kind'] === 'post') {
                $posts[] = [$e['id'], $give];
                $lists['cut'] += $cut ? 1 : 0;
            }
            if ($importForms !== null) {
                $formUses[] = ['page' => $e['id'], 'title' => $title, 'refs' => $made['forms'] ?? []];
            }
        }
        // The things of ACF's values and their lists' pages (§9.11), after the posts and pages: their
        // ids and paths taken, within what is left of the sources' budget.
        $dataWrites = $data?->things($ids, $paths, $budget - $kept, $seen);
        // The forms put in the pages made, by their ids: their names are remembered when written.
        $placed = [];
        foreach ($formUses as $u) {
            foreach ($u['refs'] as $r) {
                if ($r['placed']) {
                    $placed[$r['id']] = true;
                }
            }
        }
        $formNames = $importForms === null ? [] : array_intersect_key($importForms->names(), $placed);
        // The names given to a form's second on a page (cf7-twice): checked again under the lock too.
        $formCopies = [];
        foreach ($formUses as $u) {
            foreach ($u['refs'] as $r) {
                if ($r['placed'] && $r['name'] !== ($formNames[$r['id']] ?? null)) {
                    $formCopies[$r['name']] = true;
                }
            }
        }

        // The old addresses of the posts and pages made or taken in before, each kept to go on to its
        // page where the site keeps redirects (redirects.md §2); none where it is the new one already.
        $redirects = [];
        $noRedirect = 0;
        if ($this->api->redirects() !== null) {
            foreach ($entries as $e) {
                if (!in_array($e['action'], ['create', 'exists'], true) || !isset($e['address'])) {
                    continue;
                }
                [$from, $why] = self::redirectFrom($e['oldUrl'], $basePath, $hosts);
                if ($from === null ? $why === 'root' && $e['address'] === '/' : $from === Redirects::fromPath($e['address'])[0]) {
                    continue;
                }
                if ($from === null) {
                    $noRedirect++;
                    continue;
                }
                $redirects[$from] ??= ['from' => $from, 'kind' => 'page', 'id' => (string) $e['id']];
            }
        }

        $items = [];
        $kinds = [];
        $images = 0;
        foreach ($entries as $e) {
            unset($e['index'], $e['key'], $e['terms']);
            if ($e['type'] === 'page' && isset($e['address'])) {
                $e['same'] = self::oldPath($e['oldUrl'], $basePath) === $e['address'];
            }
            if (isset($e['address'])) {
                $e['oldPath'] = self::oldPath($e['oldUrl'], $basePath);
            }
            foreach ($e['notes'] as $note) {
                $kinds[$note['kind']] = ($kinds[$note['kind']] ?? 0) + 1;
            }
            $images += $e['imageCount'] ?? count($e['images']);
            $items[] = $e;
        }
        arsort($kinds);
        $customFields = [];
        foreach ($others['customFields'] as $key => $count) {
            $customFields[] = ['key' => (string) $key, 'count' => $count];
        }
        $types = [];
        foreach ($others['types'] as $type => $count) {
            $types[] = ['type' => (string) $type, 'count' => $count];
        }
        $others['customFields'] = $customFields;
        $others['types'] = $types;
        $report = [
            'file' => $file,
            'source' => ['title' => self::line($source['title']), 'url' => $base, 'version' => $source['version'], 'language' => $source['language']],
            'site' => ['pages' => $site['site'], 'blog' => $site['blog']],
            'counts' => [
                'posts' => count(array_filter($items, static fn (array $i): bool => $i['type'] === 'post')),
                'pages' => count(array_filter($items, static fn (array $i): bool => $i['type'] === 'page')),
                'create' => count($writes),
                // What is made, by kind: the screen says it from these (a report too large lists some
                // pages, or none: fitReport).
                'createPosts' => count(array_filter($writes, static fn (array $w): bool => $w['kind'] === 'post')),
                'createPages' => count(array_filter($writes, static fn (array $w): bool => $w['kind'] === 'page')),
                'exists' => count(array_filter($items, static fn (array $i): bool => $i['action'] === 'exists')),
                'skip' => count(array_filter($items, static fn (array $i): bool => $i['action'] === 'skip')),
                'images' => $images,
                'notes' => array_sum($kinds),
            ],
            'noteKinds' => $kinds,
            'items' => $items,
            'others' => $others,
            'terms' => $termsRead,
        ];
        if ($links !== null) {
            $report['links'] = self::linksReport($linked, count($links['items']), $usage);
        }
        if ($yoast !== null) {
            // Its posts, and the pages made whose description or title for search results came from them.
            $report['yoast'] = ['posts' => count($yoast['posts']), 'used' => $yoastUsed];
        }
        if ($aioseo !== null) {
            // The same of All in One SEO's, and how many posts and pages of the export it could not read (§12.7).
            $report['aioseo'] = ['posts' => count($aioseo['posts']), 'used' => $aioseoUsed, 'unread' => $aioseo['unread']];
        }
        // The old site discouraged search engines, and the plugins' noindex written out was not taken
        // (the review of #253, I1): said once, here, where there was a plugin's data to leave it out of.
        if (($extras['blogPublic'] ?? null) === 0 && ($yoast !== null || $aioseo !== null)) {
            $report['blogPublic'] = 0;
        }
        if ($sspUsed > 0) {
            // The pages made whose description came from SEO SIMPLE PACK's post meta (§12.6).
            $report['ssp'] = ['used' => $sspUsed];
        }
        if ($importForms !== null) {
            // Each form's name, where it was put and where not (§2.5): the screen's rules and the forms
            // in no page are said from it (D2c).
            $report['forms'] = $importForms->report($formUses);
        }
        if ($data !== null) {
            // The types, their things and lists' pages, the tables; at the check, the summary of the
            // file's post types for the screen's plan (§9.5).
            $report['acf'] = $data->report();
        }
        return ['report' => self::fitReport(self::utf8Deep($report)), 'writes' => $writes, 'posts' => $posts, 'existing' => $existing, 'termLists' => $lists, 'termBases' => $links['terms'] ?? null, 'redirects' => array_values($redirects), 'noRedirect' => $noRedirect, 'forms' => $forms, 'base' => $base, 'formNames' => $formNames, 'formCopies' => array_map('strval', array_keys($formCopies)), 'formUses' => $formUses, 'data' => $dataWrites, 'topAsMade' => $topAsMade];
    }

    // ------------------------------------------------------------ the forms of Contact Form 7 (wp-plugin-data.md §2.5)

    /**
     * The forms sent, named for this site. What was remembered of this old site's forms (wp_import_forms),
     * each by its id and hash: the export says which site it is, and another one may say the same
     * (§2.11). The names of the forms on the site's pages, by page, with each form's fields: drafts,
     * published versions and versions scheduled (the bin's too). Every name remembered, and those the
     * site's rules name. The record is read whatever columns it has (its "fields", §2.12, are added
     * when an import next writes it).
     *
     * @param list<array{id: int, hash: ?string, title: string, name: string, tree: string, parts: int, fields: string}> $forms
     */
    private function importForms(array $forms, string $base): ImportForms
    {
        $rows = [];
        $taken = [];
        if ($this->hasTable(self::FORMS)) {
            foreach ($this->db->query('SELECT * FROM ' . self::FORMS)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $taken[(string) $r['name']] = true;
                if ((string) $r['site'] === $base) {
                    $pages = json_decode((string) ($r['pages'] ?? '[]'), true);
                    // Its fields: the groups it has been put with (a JSON list); none known for a row made
                    // before they were remembered ('').
                    $fields = json_decode((string) ($r['fields'] ?? ''), true);
                    $rows[(int) $r['cf7']][(string) ($r['hash'] ?? '')] = ['name' => (string) $r['name'], 'pages' => is_array($pages) ? array_map('strval', $pages) : [], 'fields' => is_array($fields) ? array_values(array_filter($fields, 'is_string')) : []];
                }
            }
        }
        $recorded = [];
        foreach ($forms as $f) {
            if (isset($rows[$f['id']][$f['hash'] ?? ''])) {
                $recorded[$f['id']] = $rows[$f['id']][$f['hash'] ?? ''];
            }
        }
        $onPages = [];
        $sql = "SELECT id, draft_source FROM pages WHERE instr(draft_source, '<Form') > 0
            UNION ALL SELECT p.id, v.source FROM pages p JOIN versions v ON v.page = p.id AND v.id = p.published WHERE instr(v.source, '<Form') > 0";
        if ($this->hasTable('schedules')) {
            $sql .= " UNION ALL SELECT page, source FROM schedules WHERE instr(source, '<Form') > 0";
        }
        // One page's source at a time (a page may be 2 MB), its forms' names read without parsing it:
        // this runs under the import's lock too, and parsing them all held it for seconds (§2.11). A page
        // the reading gives up on is parsed (§2.12); one the parser refuses (none is saved so) has its
        // "<Form" tags' names read one by one, as of forms of no known fields: never given, never kept.
        $sources = $this->db->query($sql);
        while (($row = $sources->fetch(PDO::FETCH_NUM)) !== false) {
            $here = [];
            if (!ImportForms::namesInSource((string) $row[1], $here)) {
                $here = [];
                try {
                    ImportForms::namesIn($this->format->parse((string) $row[1]), $here);
                } catch (SourceError) {
                    $here = self::formTags((string) $row[1]);
                }
            }
            foreach ($here as $name => $fields) {
                foreach ($fields as $one) {
                    $onPages[(string) $name][(string) $row[0]][] = $one;
                }
            }
        }
        foreach ($this->ruleForms === null ? [] : ($this->ruleForms)() as $name) {
            if (is_string($name)) {
                $taken[$name] = true;
            }
        }
        return new ImportForms($forms, $recorded, $onPages, $taken);
    }

    /**
     * The names after each "<Form" of a source neither the reading nor the parser takes (§2.12), each
     * with fields of no form ('?'): more names than there are forms, never fewer. Each tag read within
     * a few kilobytes, so nothing here goes far.
     *
     * @return array<string, list<string>>
     */
    private static function formTags(string $source): array
    {
        $out = [];
        for ($at = strpos($source, '<Form'); $at !== false; $at = strpos($source, '<Form', $at + 5)) {
            if (preg_match('#^<Form\b[^>]{0,4096}?\sname="([^"]{1,200})"#', substr($source, $at, 4400), $m) === 1) {
                $out[html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8')][] = '?';
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ the export's other files (§12.1)

    /**
     * Whether the site's top page is as the editor made it (classic-theme-import.md §3.11, the owner's
     * call pending, its recommendation): there, never saved since it was made (revision 0, no time
     * saved), never published, no version of it, not in the bin, not taken in from an export before, not
     * set for a time, and no names of its own (no page_meta row). The editor opens a page with its source
     * alone (http-store's load sends no meta), so a top page it made has none; one given a title or a
     * description (POST …/meta), or made with its names (the zip of a site's source, SiteSource, loads a
     * new page with its title and path) is someone's (the review of 5d8f228, low-1 and low-2). Nobody
     * wrote in one as the editor made it, so an import of WordPress's front page may take its place (its
     * draft kept as the version before the import).
     */
    private function topAsMade(): bool
    {
        $q = $this->db->query("SELECT 1 FROM pages p WHERE p.id = 'top' AND p.draft_revision = 0 AND p.draft_saved_at IS NULL AND p.published IS NULL
            AND NOT EXISTS (SELECT 1 FROM versions v WHERE v.page = 'top') AND NOT EXISTS (SELECT 1 FROM deleted_pages d WHERE d.id = 'top')
            AND NOT EXISTS (SELECT 1 FROM page_meta m WHERE m.id = 'top')");
        if ($q->fetchColumn() === false) {
            return false;
        }
        if ($this->hasTable(self::ITEMS) && $this->db->query('SELECT 1 FROM ' . self::ITEMS . " WHERE page = 'top'")->fetchColumn() !== false) {
            return false;
        }
        return !$this->hasTable('schedules') || $this->db->query("SELECT 1 FROM schedules WHERE page = 'top'")->fetchColumn() === false;
    }

    /**
     * What was taken in before, by WordPress's item (its guid, or the site's address and ?p=): the
     * page made, and its kind.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function knownItems(): array
    {
        $known = [];
        $knownKind = [];
        if ($this->hasTable(self::ITEMS)) {
            foreach ($this->db->query('SELECT source, page, kind FROM ' . self::ITEMS)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $known[(string) $r['source']] = (string) $r['page'];
                $knownKind[(string) $r['source']] = (string) $r['kind'];
            }
        }
        return [$known, $knownKind];
    }

    /**
     * The posts and pages of the table of addresses (readLinks) not in this file: those taken in before
     * at their pages' addresses (as the records say what they are, as plan does); the others where an
     * import of their file will make them, by the same rules (pagePath, pageIdFor, postIdFor) in the
     * table's order after this file's. Only where that is sure now: an address or an id taken already
     * (it would be moved aside, -2 or the next id, as another import may then find otherwise) leaves
     * the item without one ("address" null), its links at the old site's address (reported, and a
     * redirect there when its file is taken in). Posts where the site has no blog, pages where it has
     * no pages: none, as they will never be made. $ids and $paths are this file's as plan made them.
     *
     * @param list<array{id: int, type: string, status: string, guid: string, link: string, date: string, name: string, parent: int, file: ?int}> $items
     * @return list<array{wp: int, type: string, kind: string, oldUrl: string, key: string, file: ?int, address: ?string, planned: bool}>
     */
    private function linked(array $items, array $seen, array $known, array $knownKind, array $site, array $ids, array $paths, array $pathOf, array $byId, string $base, string $basePath, array $hosts): array
    {
        foreach ($items as $l) {
            if ($l['type'] === 'page') {
                $byId[$l['id']] ??= $l;
            }
        }
        $out = [];
        foreach ($items as $l) {
            $key = $l['guid'] !== '' ? $l['guid'] : $base . '/?p=' . $l['id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $entry = ['wp' => $l['id'], 'type' => $l['type'], 'kind' => $l['type'], 'oldUrl' => $l['link'], 'key' => $key, 'file' => $l['file'], 'address' => null, 'planned' => false];
            // A guid taken in as a thing of a data type, or of a list's page's form (wp-plugin-data.md §9.11): no page's address, nor one to be.
            if (str_starts_with($key, ImportData::LIST_SOURCE) || (isset($known[$key]) && isset($ids[$known[$key]]) && ($knownKind[$key] ?? null) === 'entry')) {
                $out[] = $entry;
                continue;
            }
            if (isset($known[$key]) && isset($ids[$known[$key]])) {
                $id = $known[$key];
                $kind = $knownKind[$key] ?? $l['type'];
                $out[] = ['kind' => $kind, 'address' => $kind === 'post' ? $this->postHref($id, $site) : self::pageHref($pathOf[$id] ?? Site::defaultPath($id))] + $entry;
                continue;
            }
            $id = null;
            $address = null;
            if ($l['type'] === 'page' && $site['site']) {
                [$path] = $this->pagePath($l, $byId, $basePath, $hosts, $ids, $paths, false);
                // The id as pageIdFor gives it with nothing taken but "top" (kept for index.html).
                $natural = $path === null ? null : self::pageIdFor($path, $path === 'index.html' ? [] : ['top' => true]);
                if ($natural !== null && !isset($ids[$natural])) {
                    [$id, $address] = [$natural, self::pageHref($path)];
                    $paths[$path] = $id;
                }
            } elseif ($l['type'] === 'post' && $site['blog']) {
                $notes = [];
                $natural = self::postIdFor($this->dateOf($l['date'], $notes), $key, []);
                if (!isset($ids[$natural])) {
                    [$id, $address] = [$natural, $this->postHref($natural, $site)];
                }
            }
            if ($id !== null) {
                $ids[$id] = true;
            }
            $out[] = ['address' => $address, 'planned' => $address !== null] + $entry;
        }
        return $out;
    }

    /**
     * Where each old address goes now (a key of urlKey → the address here, written from the site's
     * root), from this file's entries made or taken in before, then the other files' ($linked) where
     * this file says nothing of them; and for those of the other files, whether each is yet to be made
     * and in which file ($via).
     *
     * @return array{0: array<string, string>, 1: array<string, array{0: bool, 1: ?int}>}
     */
    private function mapOf(array $entries, array $linked, string $base, array $site): array
    {
        $map = [];
        $via = [];
        foreach ([...$entries, ...$linked] as $n => $e) {
            $fromLinks = $n >= count($entries);
            if (($e['action'] ?? null) === 'skip' || ($e['address'] ?? null) === null) {
                continue;
            }
            // From a post of a blog on its own (one deep, never rewritten: blog.md §8), another is one up.
            $kind = $e['kind'] ?? $e['type'];
            $to = $kind === 'post' && !$site['site'] ? '..' . $e['address'] : $e['address'];
            foreach ([$e['oldUrl'], $e['key'] ?? '', $base . '/?p=' . $e['wp'], ...($e['type'] === 'page' || $kind === 'page' ? [$base . '/?page_id=' . $e['wp']] : [])] as $url) {
                $k = self::urlKey($url);
                if ($k === null || ($fromLinks && isset($map[$k]))) {
                    continue;
                }
                $map[$k] = $to;
                if ($fromLinks) {
                    $via[$k] = [$e['planned'], $e['file']];
                }
            }
        }
        return [$map, $via];
    }

    /**
     * The converter's links (WpContent's linkTo): an old address of the site to its new one, the part
     * of the page after "#" kept; null where nothing taken in is there. Counts in $usage the links to
     * the other files' posts and pages, those yet to be made, and their files.
     */
    private static function linkToOf(array $map, array $via, array $hosts, array &$usage): \Closure
    {
        return static function (string $abs) use ($map, $via, $hosts, &$usage): ?string {
            if (!in_array(self::host($abs), $hosts, true)) {
                return null;
            }
            $k = self::urlKey($abs);
            if ($k === null || !isset($map[$k])) {
                return null;
            }
            if (isset($via[$k])) {
                $usage['used']++;
                if ($via[$k][0]) {
                    $usage['planned']++;
                    if ($via[$k][1] !== null) {
                        $usage['files'][$via[$k][1]] = true;
                    }
                }
            }
            $fragment = (string) parse_url($abs, PHP_URL_FRAGMENT);
            return $map[$k] . ($fragment !== '' && preg_match('/^[A-Za-z0-9._~%-]+$/D', $fragment) === 1 ? '#' . $fragment : '');
        };
    }

    /**
     * What the report says of the table of addresses: its posts and pages read, those of the other
     * files, of them taken in before ("known"), yet to be made ("planned") and left at the old site's
     * address ("none"); the links rewritten to them ("used"), of them to ones yet to be made, and the
     * files those are in ("laterFiles", their numbers in the export).
     */
    private static function linksReport(array $linked, int $read, array $usage): array
    {
        $files = array_keys($usage['files']);
        sort($files);
        return [
            'read' => $read,
            'other' => count($linked),
            'known' => count(array_filter($linked, static fn (array $l): bool => $l['address'] !== null && !$l['planned'])),
            'planned' => count(array_filter($linked, static fn (array $l): bool => $l['planned'])),
            'none' => count(array_filter($linked, static fn (array $l): bool => $l['address'] === null)),
            'used' => $usage['used'],
            'usedPlanned' => $usage['planned'],
            'laterFiles' => $files,
        ];
    }

    /**
     * The export's table of addresses (content/links.json, as wp-export-core.mjs checks it), sent with
     * a file: checked again here (it is the sender's), its posts and pages kept (the rest, and those
     * never taken in, as WordPress's trash, are not links to anything made). Null when none was sent.
     *
     * @return array{base: string, items: list<array{id: int, type: string, status: string, guid: string, link: string, date: string, name: string, parent: int, file: ?int}>, all: array<string, string>, terms: array{category: ?string, tag: ?string}}|null
     */
    public static function readLinks(mixed $links): ?array
    {
        if ($links === null) {
            return null;
        }
        $wrong = static function (string $where): never {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.links', ['detail' => $where]), ['code' => 'links']);
        };
        if (!is_array($links) || ($links['version'] ?? null) !== 1) {
            $wrong('version');
        }
        if (!is_string($links['base'] ?? null) || strlen($links['base']) > 2048 || preg_match('~^https?://[^\s/?#]+~i', $links['base']) !== 1) {
            $wrong('base');
        }
        // Where the categories' and the tags' addresses start on the old site (redirects.md §2.2): a path
        // from its home address as wp-export-core.mjs checks it (homePath), or null where it has none. An
        // older export has none: WordPress's default bases. Other keys are not read.
        $terms = ['category' => '/category/', 'tag' => '/tag/'];
        if (array_key_exists('terms', $links) && $links['terms'] !== null) {
            if (!is_array($links['terms']) || array_is_list($links['terms']) && $links['terms'] !== []) {
                $wrong('terms');
            }
            foreach (array_keys($terms) as $kind) {
                if (!array_key_exists($kind, $links['terms'])) {
                    continue;
                }
                $base = $links['terms'][$kind];
                if ($base !== null && !self::homePath($base)) {
                    $wrong('terms.' . $kind);
                }
                $terms[$kind] = $base;
            }
        }
        if (!is_array($links['items'] ?? null) || !array_is_list($links['items'])) {
            $wrong('items');
        }
        if (count($links['items']) > self::MAX_LINKS) {
            $wrong(Words::say('import.detail.too-many-items', ['where' => 'items', 'max' => self::MAX_LINKS]));
        }
        $ids = [];
        $out = [];
        $all = [];
        foreach ($links['items'] as $i => $it) {
            $at = 'items[' . $i . ']';
            if (!is_array($it)) {
                $wrong($at);
            }
            if (!is_int($it['id'] ?? null) || $it['id'] < 1 || isset($ids[$it['id']])) {
                $wrong($at . '.id');
            }
            $ids[$it['id']] = true;
            if (!is_string($it['type'] ?? null) || preg_match('/^[a-z0-9_-]{1,20}$/D', $it['type']) !== 1) {
                $wrong($at . '.type');
            }
            foreach (self::LINK_FIELDS as $field => $max) {
                if (!is_string($it[$field] ?? null) || mb_strlen($it[$field]) > $max) {
                    $wrong($at . '.' . $field);
                }
            }
            if ($it['link'] !== '' && preg_match('#^https?://\S+$#iD', $it['link']) !== 1) {
                $wrong($at . '.link');
            }
            if (!is_int($it['parent'] ?? null) || $it['parent'] < 0) {
                $wrong($at . '.parent');
            }
            $file = $it['file'] ?? null;
            if ($file !== null && (!is_int($file) || $file < 1 || $file > 999)) {
                $wrong($at . '.file');
            }
            if (($it['type'] === 'post' || $it['type'] === 'page') && !in_array($it['status'], self::LEFT, true)) {
                $out[] = ['id' => $it['id'], 'type' => $it['type'], 'status' => $it['status'], 'guid' => $it['guid'], 'link' => $it['link'], 'date' => $it['date'], 'name' => $it['name'], 'parent' => $it['parent'], 'file' => $file];
            }
            if ($file !== null) {
                $all[(string) $it['id']] = $it['type'];
            }
        }
        // Every item's id and type too, of those the table puts in a file: what a value of ACF may point
        // to in another of the export's files (ImportData; one of no file is not said to be in one).
        return ['base' => $links['base'], 'items' => $out, 'all' => $all, 'terms' => $terms];
    }

    /**
     * A path from the old site's home address as wp-export-core.mjs's homePath reads it: segments of
     * letters, digits and "_%.-" (not "." nor ".."), each ending with "/", at most 201 bytes; each segment
     * decoded UTF-8, not starting with ".", without "/", "\", "%", "?", "#", a space or a control character.
     */
    private static function homePath(mixed $v): bool
    {
        if (!is_string($v) || strlen($v) > 201 || preg_match('#^/(?:(?!\.\.?/)[A-Za-z0-9_%.-]+/)+$#D', $v) !== 1) {
            return false;
        }
        foreach (array_slice(explode('/', $v), 1, -1) as $segment) {
            $name = rawurldecode($segment);
            if ($name === '' || str_starts_with($name, '.') || !mb_check_encoding($name, 'UTF-8') || preg_match('#[\x00-\x20\x7f/\\\\%?\#]#', $name) === 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * A JSON file named on the command line beside the export (--links, --yoast), read within $room
     * (what the export's limit leaves; less by its size after): null when none is named, false when it
     * is not JSON (refused as its contents are).
     */
    private static function sideFile(?string $path, int &$room): mixed
    {
        if ($path === null) {
            return null;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportRefused(404, 'import-invalid', Words::say('import.refused.no-file', ['path' => $path]));
        }
        $room -= (int) filesize($path);
        if ($room < 0) {
            throw new ImportRefused(413, 'import-too-large', Words::say('import.refused.too-large-beside', ['file' => self::named(self::fileName(basename($path))), 'limit' => self::megabytes(self::commandLineLimit((string) ini_get('memory_limit')))]));
        }
        return json_decode((string) file_get_contents($path), true, 32) ?? false;
    }

    /**
     * What a file sent from the screen comes with (its table of addresses, Yoast SEO's data, the forms
     * of Contact Form 7), in bytes as JSON: held beside the file while it is taken in, so within the
     * same limit with it.
     */
    private static function extraBytes(array $input): int
    {
        $bytes = 0;
        foreach (['links', 'yoast', 'aioseo', 'forms', 'acf', 'pageWidth'] as $key) {
            if (($input[$key] ?? null) !== null) {
                $bytes += strlen((string) json_encode($input[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }
        return $bytes;
    }

    /**
     * An old address as a redirect keeps it (Redirects::fromPath): its path from the old site's folder,
     * read from the site's root here, as a page's path is (§2.2). Or null and why: "query" (?p=12),
     * "elsewhere" (not the old site's host or folder), and fromPath's own.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function redirectFrom(string $url, string $basePath, array $hosts): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(self::host($url), $hosts, true)) {
            return [null, 'elsewhere'];
        }
        if (($parts['query'] ?? '') !== '') {
            return [null, 'query'];
        }
        $path = (string) ($parts['path'] ?? '/');
        if ($basePath !== '') {
            if ($path !== $basePath && !str_starts_with($path, $basePath . '/')) {
                return [null, 'elsewhere'];
            }
            $path = substr($path, strlen($basePath));
        }
        return Redirects::fromPath($path === '' ? '/' : $path);
    }

    /**
     * The old addresses of the categories and tags the import makes or finds, each to the one here
     * (redirects.md §2). WordPress's are <base><its parents>/<slug>/ and <base><slug>/; the bases are
     * the export's table of addresses' (links.json's terms, as the site's permalink settings made them),
     * else WordPress's defaults, /category/ and /tag/. A base of null (a site without pretty addresses,
     * whose terms are at "?cat=12") keeps none of that kind. With $map (Taxonomy::import's, the import)
     * each one's id; without it (the check) the id is "" and the address here as Taxonomy::slugFor makes
     * it, to be counted only.
     *
     * @param array{category: list<array>, tag: list<array>} $used usedLists()
     * @param array{category: ?string, tag: ?string}|null $bases readLinks()'s terms; null: the defaults
     * @return array<string, array{from: string, kind: string, id: string}>
     */
    private function termRedirects(array $lists, array $used, ?array $map, ?array $bases = null): array
    {
        $bases ??= ['category' => '/category/', 'tag' => '/tag/'];
        $base = $this->api->hasSiteBlog() ? '/blog/' : '/';
        $parentOf = [];
        foreach ($lists['category'] as $t) {
            $parentOf[$t['slug']] = $t['parent'];
        }
        $out = [];
        foreach (['category' => 'categories', 'tag' => 'tags'] as $kind => $list) {
            $prefix = $bases[$kind] ?? null;
            if ($prefix === null) {
                continue;
            }
            foreach ($used[$kind] as $t) {
                if ($t['slug'] === '') {
                    continue;
                }
                $chain = [$t['slug']];
                for ($up = $kind === 'category' ? ($parentOf[$t['slug']] ?? '') : '', $n = 0; $up !== '' && $n < 16 && !in_array($up, $chain, true); $up = $parentOf[$up] ?? '', $n++) {
                    array_unshift($chain, $up);
                }
                [$from] = Redirects::fromPath($prefix . implode('/', $chain) . '/');
                $made = $map[$list][$t['slug']] ?? null;
                if ($from === null || ($map !== null && $made === null)) {
                    continue;
                }
                $to = $base . Taxonomy::FOLDERS[$kind] . '/' . ($made['slug'] ?? Taxonomy::slugFor($t['slug'], $t['name'])) . '/';
                if ($from !== $to) {
                    $out[$from] ??= ['from' => $from, 'kind' => 'term', 'id' => $made === null ? '' : (string) $made['id']];
                }
            }
        }
        return $out;
    }

    /**
     * What the report says of the redirects (redirects.md §2): those kept now ("made"; the check: to
     * keep), those kept before, those whose old address has letters a 301 line cannot have (sent on by
     * a page only), those that cannot be kept (an address with "?" or not the site's), and those past
     * Redirects::MAX_ROWS.
     *
     * @param array<string, array{from: string, kind: string, id: string}> $rows
     * @param array{added: int, existing: int, full: int}|null $added Redirects::add's; null in the check
     */
    private function redirectCounts(array $rows, int $none, ?array $added): array
    {
        $kept = $this->api->redirects()?->all() ?? [];
        $existing = count(array_filter(array_keys($rows), static fn (string $from): bool => isset($kept[$from])));
        $new = count($rows) - $existing;
        $room = max(0, Redirects::MAX_ROWS - count($kept));
        return [
            'made' => $added['added'] ?? min($new, $room),
            'kept' => $added['existing'] ?? $existing,
            'pageOnly' => count(array_filter(array_keys($rows), static fn (string $from): bool => !Redirects::lineable($from))),
            'none' => $none,
            'full' => $added['full'] ?? max(0, $new - $room),
        ];
    }

    // ------------------------------------------------------------ addresses and ids

    /**
     * A page's path: its old address's (so it stays the same on the same domain), else its slug and
     * its parents'. Changed where WGE cannot have it (§2.2), and moved aside from one taken; or, with
     * $bump false (where a page of another file will be, §12.1), null for one taken.
     *
     * @return array{0: ?string, 1: list<array>}
     */
    private function pagePath(array $it, array $byId, string $basePath, array $hosts, array $ids, array $paths, bool $bump = true): array
    {
        $notes = [];
        $parts = parse_url($it['link']);
        $segments = null;
        if (is_array($parts) && in_array(self::host($it['link']), $hosts, true) && ($parts['query'] ?? '') === '') {
            $path = (string) ($parts['path'] ?? '/');
            if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
                $path = substr($path, strlen($basePath));
            }
            $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
            if ($segments === []) {
                // WordPress gives its front page the site's own address.
                if (!isset($ids['top']) && !isset($paths['index.html'])) {
                    $notes[] = self::note('became-top');
                    return ['index.html', $notes];
                }
                $notes[] = self::note('front-page');
                $segments = null;
            }
        }
        if ($segments === null) {
            $segments = [];
            for ($p = $it, $guard = 0; $p !== null && $guard < 16; $guard++) {
                array_unshift($segments, $p['name'] !== '' ? $p['name'] : (string) $p['id']);
                $p = $p['parent'] !== 0 && $p['parent'] !== $p['id'] ? ($byId[$p['parent']] ?? null) : null;
            }
        }
        $file = null;
        $last = end($segments);
        if (is_string($last) && str_ends_with(strtolower($last), '.html')) {
            $file = substr(array_pop($segments), 0, -5);
        }
        $changed = false;
        $ok = true;
        $clean = [];
        foreach ([...$segments, ...($file !== null ? [$file] : [])] as $s) {
            $name = strtolower(rawurldecode($s));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $name) !== 1) {
                $fixed = trim(str_replace('_', '-', $name), '-');
                if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $fixed) !== 1) {
                    $ok = false;
                    break;
                }
                $changed = true;
                $name = $fixed;
            }
            $clean[] = $name;
        }
        $path = $file !== null ? implode('/', $clean) . '.html' : implode('/', $clean) . '/index.html';
        if (!$ok || $clean === [] || !Site::validPath($path)) {
            $path = 'page-' . $it['id'] . '/index.html';
            $changed = true;
        }
        // The two paths the site gives a meaning of its own: the top page's (/index.html in WordPress
        // is its front page) and the page for addresses not found (site.md §11).
        if ($path === 'index.html') {
            if (!isset($ids['top']) && !isset($paths['index.html'])) {
                $notes[] = self::note('became-top');
                return ['index.html', $notes];
            }
            $notes[] = self::note('front-page');
            $path = 'page-' . $it['id'] . '/index.html';
        } elseif ($path === Site::NOT_FOUND_PATH) {
            $path = 'page-' . $it['id'] . '/index.html';
            $changed = true;
        }
        if ($changed) {
            $notes[] = self::note('path-changed', WpContent::decoded('/' . ltrim(self::oldPath($it['link'], $basePath), '/')));
        }
        if (isset($paths[$path])) {
            if (!$bump) {
                return [null, $notes];
            }
            for ($n = 2; isset($paths[self::bump($path, $n)]); $n++) {
            }
            $path = self::bump($path, $n);
            $notes[] = self::note('path-taken', self::pageHref($path));
        }
        return [$path, $notes];
    }

    /** The path with -n after its last name ("about/index.html" → "about-2/index.html", "x.html" → "x-2.html"). */
    private static function bump(string $path, int $n): string
    {
        $index = str_ends_with($path, '/index.html');
        $stem = $index ? substr($path, 0, -11) : substr($path, 0, -5);
        $slash = strrpos($stem, '/');
        $head = $slash === false ? '' : substr($stem, 0, $slash + 1);
        $name = substr($slash === false ? $stem : substr($stem, $slash + 1), 0, 64 - strlen('-' . $n));
        return $head . rtrim($name, '-') . '-' . $n . ($index ? '/index.html' : '.html');
    }

    /** A page's id from its path, as the editor's pageIdFor (posts-core.mjs). */
    public static function pageIdFor(string $path, array $taken): string
    {
        $base = rtrim(substr(str_replace('/', '-', (string) preg_replace('/\.html$/D', '', $path)), 0, 56), '-');
        if ($base === 'index') {
            $base = 'top';
        }
        if (str_starts_with($base, 'part-') || str_starts_with($base, 'data-')) {
            $base = substr('page-' . $base, 0, 56);
        }
        $id = $base;
        for ($n = 2; isset($taken[$id]); $n++) {
            $id = $base . '-' . $n;
        }
        return $id;
    }

    /** A post's id: its date and four hexadecimal digits from what it is in WordPress, the next ones where taken. */
    private static function postIdFor(string $date, string $key, array $taken): string
    {
        $day = str_replace('-', '', $date);
        $n = crc32($key) & 0xffff;
        for ($i = 0; $i < 0x10000; $i++) {
            $id = $day . '-' . sprintf('%04x', ($n + $i) & 0xffff);
            if (!isset($taken[$id])) {
                return $id;
            }
        }
        throw new \RuntimeException('no post id is left for ' . $date);
    }

    /** A post's date: WordPress's (the site's time), else today here (said). */
    private function dateOf(string $wpDate, array &$notes): string
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})/', $wpDate, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 1) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        $notes[] = self::note('date-missing');
        return (new \DateTimeImmutable('@' . intdiv($this->stepAt ?? ($this->now)(), 1000)))->setTimezone(new \DateTimeZone($this->timeZone))->format('Y-m-d');
    }

    /** Where a post is, from the site's root: the blog in the site's /blog/, else a blog on its own. */
    private function postHref(string $id, array $site): string
    {
        return $site['site'] ? '/blog/' . $id . '/' : '/' . $id . '/';
    }

    /** Where a page is, written from the site's root (Site::relink makes it relative when published). */
    public static function pageHref(string $path): string
    {
        if ($path === 'index.html') {
            return '/';
        }
        return str_ends_with($path, '/index.html') ? '/' . substr($path, 0, -10) : '/' . $path;
    }

    /** The old address's path from the old site's folder (with its last "/"), or the address when it is not the site's. */
    private static function oldPath(string $url, string $basePath): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
            $path = substr($path, strlen($basePath));
        }
        return ($path === '' ? '/' : $path) . ($query !== '' ? '?' . $query : '');
    }

    /**
     * An old address as a key that finds it however it is written: host without "www.", path
     * decoded without its last "/", and only WordPress's own ids of the query (?p=, ?page_id=).
     */
    private static function urlKey(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $path = rtrim(strtolower(rawurldecode($parts['path'] ?? '')), '/');
        parse_str($parts['query'] ?? '', $query);
        $keep = [];
        foreach (['p', 'page_id'] as $k) {
            if (is_string($query[$k] ?? null) && ctype_digit($query[$k])) {
                $keep[] = $k . '=' . (int) $query[$k];
            }
        }
        return self::host($url) . $path . ($keep === [] ? '' : '?' . implode('&', $keep));
    }

    private static function host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    // ------------------------------------------------------------ words

    /** The title as WGE keeps it: one line, 1–120 characters (Api's check). */
    private static function title(string $raw, array &$notes): string
    {
        $title = self::line($raw);
        if ($title === '') {
            $notes[] = self::note('title-empty');
            return self::UNTITLED;
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            $notes[] = self::note('title-long', $title);
            return mb_substr($title, 0, self::MAX_TITLE - 1) . '…';
        }
        return $title;
    }

    /**
     * Yoast SEO's of a page to make (§12.2): its descriptions, as its data ($yoast, readYoast) gives
     * the post (Yoast's own as it writes it out: "data") and as WordPress kept it (its variables
     * filled when the data was sent: "meta"); firstDescription takes one, the excerpt is
     * description()'s. "used": whether Yoast's data gave the description or the title. Its title for
     * search results (_yoast_wpseo_title, the post's own: Yoast's template is the rest's) has no place
     * here, WGE writing the page's title: said in a note, as Yoast writes it out where its data has
     * the post (same id and kind), else with its variables filled as the data says (its separator, its
     * template), else as it is; said only when it is not the title nor the template's, and as variables
     * when some are left.
     *
     * Since B11 (§12.9) its title for search results goes in when it is the post's own ("title", from
     * its data or its post meta: "titleData"), and its noindex: as its data says it for the post
     * ("noindexData"), else as the post meta _yoast_wpseo_meta-robots-noindex says it (1 hidden, 2
     * shown, from memory: "noindexMeta"); null where it says nothing.
     *
     * @return array{data: string, meta: string, used: bool, title: string, titleData: bool, noindexData: ?bool, noindexMeta: ?bool}
     */
    private static function yoast(array $it, string $kind, ?array $yoast, string $siteName, array &$notes): array
    {
        $post = $yoast['posts'][$it['id']] ?? null;
        if ($post !== null && $post['type'] !== '' && $post['type'] !== $kind) {
            $post = null;
        }
        $vars = $yoast === null ? null : self::yoastVars($it, $siteName, $yoast['separator']);
        $data = $post === null ? '' : $post['description'];
        $used = self::line($data) !== '';
        $meta = (string) ($it['meta']['_yoast_wpseo_metadesc'] ?? '');
        if ($vars !== null && $meta !== '') {
            $meta = self::fill($meta, $vars);
        }
        $robots = (string) ($it['meta']['_yoast_wpseo_meta-robots-noindex'] ?? '');
        $out = ['data' => $data, 'meta' => $meta, 'used' => $used, 'title' => '', 'titleData' => false,
            'noindexData' => $post === null ? null : $post['noindex'], 'noindexMeta' => $robots === '1' ? true : ($robots === '2' ? false : null)];
        $raw = self::line((string) ($it['meta']['_yoast_wpseo_title'] ?? ''));
        if ($raw === '') {
            return $out;
        }
        $given = $post === null ? '' : self::line($post['title']);
        $seo = $given !== '' ? $given : ($vars === null ? $raw : self::fill($raw, $vars));
        $out['used'] = $used || $given !== '';
        if (preg_match('/%%[A-Za-z0-9_]+%%/', $seo) === 1) {
            $notes[] = self::note('yoast-title-variables', $seo);
        } elseif ($seo !== self::line($it['title']) && ($vars === null || $seo !== self::fill($yoast['templates'][$kind] ?? '', $vars))) {
            $out['title'] = $seo;
            $out['titleData'] = $given !== '';
        }
        return $out;
    }

    /**
     * All in One SEO's of a page to make (§12.7), as its data ($aioseo, readAioseo) gives the post
     * (same id and kind): its description as it wrote it out, and whether its title for search results
     * (there only when the post has one of its own) was said (when it is not the page's title).
     *
     * Since B11 (§12.9) that title goes in ("title", '' for none), and its noindex as it wrote it out for
     * the post ("noindex"; null without the post).
     *
     * @return array{description: string, title: string, noindex: ?bool}
     */
    private static function aioseo(array $it, string $kind, ?array $aioseo, array &$notes): array
    {
        $post = $aioseo['posts'][$it['id']] ?? null;
        if ($post === null || ($post['type'] !== '' && $post['type'] !== $kind)) {
            return ['description' => '', 'title' => '', 'noindex' => null];
        }
        $title = self::line($post['title']);
        return ['description' => $post['description'], 'title' => $title !== '' && $title !== self::line($it['title']) ? $title : '', 'noindex' => $post['noindex']];
    }

    /** SEO SIMPLE PACK's snippet tags (%_page_title_%), as its documents list them (§12.6). */
    private const SSP_TAG = '/%_([a-z][a-z_]*?)_%/';

    /**
     * SEO SIMPLE PACK's of a page to make (§12.6): its description (ssp_meta_description, the post's
     * own: SSP's settings make the rest's, and those are not in the WXR), its snippet tags filled as
     * this import knows them (sspFill). Its title for search results (ssp_meta_title) as Yoast SEO's
     * is: said as variables when tags are left, else, when it is not the page's title, the one to put in
     * (B11, §12.9: "title"). Its robots (ssp_meta_robots): hidden when the word noindex is in it, shown
     * for another value, nothing said when empty ("noindex"; the values' form not checked).
     *
     * @return array{description: string, title: string, noindex: ?bool}
     */
    private static function ssp(array $it, string $siteName, array &$notes): array
    {
        $vars = ['page_title' => self::line($it['title']), 'site_title' => self::line($siteName)];
        $description = (string) ($it['meta']['ssp_meta_description'] ?? '');
        $description = $description === '' ? '' : self::sspFill($description, $vars);
        $title = '';
        $raw = self::line((string) ($it['meta']['ssp_meta_title'] ?? ''));
        if ($raw !== '') {
            $seo = self::sspFill($raw, $vars);
            if (preg_match(self::SSP_TAG, $seo) === 1) {
                $notes[] = self::note('ssp-title-variables', $seo);
            } elseif ($seo !== self::line($it['title'])) {
                $title = $seo;
            }
        }
        $robots = trim((string) ($it['meta']['ssp_meta_robots'] ?? ''));
        return ['description' => $description, 'title' => $title, 'noindex' => $robots === '' ? null : preg_match('/\bnoindex\b/i', $robots) === 1];
    }

    /** The SEO plugins' names, in the notes (§12.6, §12.9). */
    private const SEO_NAMES = ['yoast' => 'Yoast SEO', 'aioseo' => 'All in One SEO', 'ssp' => 'SEO SIMPLE PACK'];

    /**
     * The title for search results and the noindex of a page to make (B11, §12.9), from the SEO plugins'
     * ($candidates: [plugin, title, noindex] in the order taken, §12.6: their exports first, then the
     * post meta). The title: the first that is not '' (one line as line() made it, the characters that
     * turn the writing's direction taken off, 120 characters at most: cut as a page's title, said), said
     * as its plugin's (yoast-title, aioseo-title, ssp-title); another plugin's not the same, said as not
     * used (seo-title-other). The noindex: the first that says one (null says nothing); hidden, said
     * with its plugin's name (seo-noindex).
     *
     * @param list<array{0: string, 1: string, 2: ?bool}> $candidates
     * @return array{0: string, 1: bool}
     */
    private static function seoOf(array $candidates, array &$notes): array
    {
        $title = '';
        foreach ($candidates as [$plugin, $text]) {
            $text = self::unturned($text);
            if ($text === '') {
                continue;
            }
            if ($title === '') {
                $notes[] = self::note($plugin . '-title', $text);
                $title = $text;
            } elseif ($text !== $title) {
                $notes[] = self::note('seo-title-other', Words::keep('import.detail.plugin', ['plugin' => self::SEO_NAMES[$plugin], 'text' => $text]));
            }
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            $notes[] = self::note('seo-title-long', $title);
            $title = mb_substr($title, 0, self::MAX_TITLE - 1) . '…';
        }
        foreach ($candidates as [$plugin, , $noindex]) {
            if ($noindex !== null) {
                if ($noindex) {
                    $notes[] = self::note('seo-noindex', self::SEO_NAMES[$plugin]);
                }
                return [$title, $noindex];
            }
        }
        return [$title, false];
    }

    /**
     * SEO SIMPLE PACK's snippet tags filled: the page's title (%_page_title_%) and the site's name
     * (%_site_title_%, the WXR's); the rest (its separator, the tagline: SSP's settings) left as they
     * are, the spaces put together.
     */
    private static function sspFill(string $text, array $vars): string
    {
        $filled = preg_replace_callback(self::SSP_TAG, static fn (array $m): string => $vars[$m[1]] ?? $m[0], $text);
        return trim((string) preg_replace('/\s+/u', ' ', (string) $filled));
    }

    /**
     * Of the SEO plugins' descriptions of a page, in the order taken (§12.6: [plugin, text], the plugin
     * "yoast", "aioseo" or "ssp"), the first that is not empty, and its plugin ('' when none is: description()
     * takes the excerpt). Another plugin's that is not empty and not the same is said (seo-other), with
     * its plugin's name.
     *
     * @param list<array{0: string, 1: string}> $taken
     * @return array{0: string, 1: string}
     */
    private static function firstDescription(array $taken, array &$notes): array
    {
        $names = ['yoast' => 'Yoast SEO', 'aioseo' => 'All in One SEO', 'ssp' => 'SEO SIMPLE PACK'];
        [$text, $from] = ['', ''];
        foreach ($taken as [$plugin, $candidate]) {
            // As description() reads it: a description of nothing but turning characters is none.
            $line = self::unturned(self::line($candidate));
            if ($line === '') {
                continue;
            }
            if ($from === '') {
                [$text, $from] = [$candidate, $plugin];
            } elseif ($plugin !== $from && $line !== self::unturned(self::line($text))) {
                $notes[] = self::note('seo-other', Words::keep('import.detail.plugin', ['plugin' => $names[$plugin], 'text' => $line]));
            }
        }
        return [$text, $from];
    }

    /**
     * Yoast's variables as this import knows them for a page: its title, the site's name, the
     * separator, no page number; its excerpt and categories where it has them. The rest are left as
     * they are (said).
     *
     * @return array<string, string>
     */
    private static function yoastVars(array $it, string $siteName, string $separator): array
    {
        $vars = ['title' => self::line($it['title']), 'sitename' => self::line($siteName), 'sep' => $separator, 'page' => '', 'pagenumber' => '', 'pagetotal' => ''];
        if (self::line($it['excerpt']) !== '') {
            $vars['excerpt'] = self::line($it['excerpt']);
        }
        $categories = array_values(array_filter(array_map(static fn (array $t): string => $t['taxonomy'] === 'category' ? self::line($t['name']) : '', $it['terms'])));
        if ($categories !== []) {
            $vars['category'] = implode(', ', $categories);
        }
        return $vars;
    }

    /** Yoast's variables (%%title%%) filled, the spaces of those empty put together. */
    private static function fill(string $text, array $vars): string
    {
        $filled = preg_replace_callback('/%%([A-Za-z0-9_]+)%%/', static fn (array $m): string => $vars[strtolower($m[1])] ?? $m[0], $text);
        return trim((string) preg_replace('/\s+/u', ' ', (string) $filled));
    }

    /**
     * Yoast SEO's data of the migration plugin's export (plugins/yoast.json, as wp-export-core.mjs
     * checks it), sent with a file: checked again here (it is the sender's). Its posts by id (their
     * kind, title and description as Yoast writes them out), its separator and title templates. Null
     * when none was sent.
     *
     * @return array{separator: string, templates: array{post: string, page: string}, posts: array<int, array{type: string, title: string, description: string, noindex: ?bool}>}|null
     */
    /**
     * The width of the fixed pages' sections the screen sends with a migration plugin's zip (B14,
     * classic-theme-import.md §3.7.7): "narrow" or "normal" (as wp-import.md §2.4 has them, never wide);
     * null when none is sent, which is normal, as before.
     */
    /**
     * Whether the old site let search engines in, as the migration plugin's site.json says it (its
     * blogPublic; the review of #253, I1): 0 or 1, sent from the outside, so nothing else is taken;
     * null when none is sent (an older export, the command line), which is as before.
     */
    public static function readBlogPublic(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value !== 0 && $value !== 1) {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.blog-public'), ['code' => 'blogPublic']);
        }
        return $value;
    }

    public static function readPageWidth(mixed $width): ?string
    {
        if ($width === null) {
            return null;
        }
        if ($width !== 'narrow' && $width !== 'normal') {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.page-width'), ['code' => 'pageWidth']);
        }
        return $width;
    }

    public static function readYoast(mixed $yoast): ?array
    {
        if ($yoast === null) {
            return null;
        }
        $wrong = static function (string $where): never {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.yoast', ['detail' => $where]), ['code' => 'yoast']);
        };
        if (!is_array($yoast) || ($yoast['version'] ?? null) !== 1) {
            $wrong('version');
        }
        $titles = $yoast['titles'] ?? null;
        if (!is_array($titles) || count($titles) > 10_000) {
            $wrong('titles');
        }
        if (!is_array($yoast['posts'] ?? null) || !array_is_list($yoast['posts'])) {
            $wrong('posts');
        }
        if (count($yoast['posts']) > self::MAX_LINKS) {
            $wrong(Words::say('import.detail.too-many-items', ['where' => 'posts', 'max' => self::MAX_LINKS]));
        }
        $posts = [];
        foreach ($yoast['posts'] as $i => $p) {
            $at = 'posts[' . $i . ']';
            if (!is_array($p)) {
                $wrong($at);
            }
            if (!is_int($p['id'] ?? null) || $p['id'] < 1 || isset($posts[$p['id']])) {
                $wrong($at . '.id');
            }
            foreach (['title', 'description'] as $field) {
                if (!is_string($p[$field] ?? null) || mb_strlen($p[$field]) > 10_000) {
                    $wrong($at . '.' . $field);
                }
            }
            $type = $p['type'] ?? '';
            if (!is_string($type) || ($type !== '' && preg_match('/^[a-z0-9_-]{1,20}$/D', $type) !== 1)) {
                $wrong($at . '.type');
            }
            if (!is_bool($p['noindex'] ?? false)) {
                $wrong($at . '.noindex');
            }
            // Its noindex as Yoast decides it for the post (§12.9); null where the file leaves it out.
            $posts[$p['id']] = ['type' => $type, 'title' => $p['title'], 'description' => $p['description'], 'noindex' => $p['noindex'] ?? null];
        }
        $text = static fn (string $k): string => is_string($titles[$k] ?? null) && mb_strlen($titles[$k]) <= 10_000 ? $titles[$k] : '';
        return ['separator' => self::SEPARATORS[$text('separator')] ?? '-', 'templates' => ['post' => $text('title-post'), 'page' => $text('title-page')], 'posts' => $posts];
    }

    /**
     * All in One SEO's data of the migration plugin's export (plugins/aioseo.json, §12.7, as
     * wp-export-core.mjs checks it), sent with a file: checked again here (it is the sender's: a
     * migration source taken over can write anything). As readYoast checks Yoast's, and each post's
     * canonical address too ('' or an http(s) address of 2,048 bytes at most, no space nor control
     * character, as Renderer::safeUrl writes a link). Its posts by id (their kind, title and
     * description, and noindex since B11, §12.9; the canonical address is checked, not used), and how many of the
     * export's posts and pages the plugin could not read. Null when none was sent.
     *
     * @return array{posts: array<int, array{type: string, title: string, description: string, noindex: bool}>, unread: int}|null
     */
    public static function readAioseo(mixed $aioseo): ?array
    {
        if ($aioseo === null) {
            return null;
        }
        $wrong = static function (string $where): never {
            throw new ImportRefused(422, 'import-invalid', Words::say('import.refused.aioseo', ['detail' => $where]), ['code' => 'aioseo']);
        };
        if (!is_array($aioseo) || ($aioseo['version'] ?? null) !== 1) {
            $wrong('version');
        }
        if (!is_string($aioseo['plugin'] ?? null) || strlen($aioseo['plugin']) > 50) {
            $wrong('plugin');
        }
        $unread = $aioseo['unread'] ?? null;
        if (!is_int($unread) || $unread < 0 || $unread > 10_000_000) {
            $wrong('unread');
        }
        if (!is_array($aioseo['posts'] ?? null) || !array_is_list($aioseo['posts'])) {
            $wrong('posts');
        }
        if (count($aioseo['posts']) > self::MAX_LINKS) {
            $wrong(Words::say('import.detail.too-many-items', ['where' => 'posts', 'max' => self::MAX_LINKS]));
        }
        $posts = [];
        foreach ($aioseo['posts'] as $i => $p) {
            $at = 'posts[' . $i . ']';
            if (!is_array($p)) {
                $wrong($at);
            }
            if (!is_int($p['id'] ?? null) || $p['id'] < 1 || isset($posts[$p['id']])) {
                $wrong($at . '.id');
            }
            foreach (['title', 'description'] as $field) {
                if (!is_string($p[$field] ?? null) || mb_strlen($p[$field]) > 10_000) {
                    $wrong($at . '.' . $field);
                }
            }
            $type = $p['type'] ?? null;
            if (!is_string($type) || ($type !== '' && preg_match('/^[a-z0-9_-]{1,20}$/D', $type) !== 1)) {
                $wrong($at . '.type');
            }
            if (!is_bool($p['noindex'] ?? null)) {
                $wrong($at . '.noindex');
            }
            $canonical = $p['canonical'] ?? null;
            if (!is_string($canonical) || ($canonical !== '' && (strlen($canonical) > 2048 || preg_match('#^https?://[^\x00-\x20\x7f]+$#iD', $canonical) !== 1 || !\WebGenEngine\Source\Renderer::safeUrl($canonical, 'href')))) {
                $wrong($at . '.canonical');
            }
            // Its noindex goes in since B11 (§12.9); the canonical address is still only checked.
            $posts[$p['id']] = ['type' => $type, 'title' => $p['title'], 'description' => $p['description'], 'noindex' => $p['noindex']];
        }
        return ['posts' => $posts, 'unread' => $unread];
    }

    /**
     * The description: an SEO plugin's ($from: firstDescription's), else the excerpt; one line, 300
     * characters at most. Variables left are said: SEO SIMPLE PACK's snippet tags in its description,
     * none in All in One SEO's (it wrote its tags out), else Yoast SEO's (in the excerpt too, as before).
     * A line of metadata: without the characters that turn the direction (unturned, §12.8).
     */
    private static function description(string $seo, string $from, string $excerpt, array &$notes): string
    {
        $text = self::unturned(self::line($seo !== '' ? $seo : $excerpt));
        $left = match ($from) {
            'aioseo' => null,
            'ssp' => preg_match(self::SSP_TAG, $text) === 1 ? 'ssp-variables' : null,
            default => str_contains($text, '%%') ? 'yoast-variables' : null,
        };
        if ($left !== null) {
            $notes[] = self::note($left, $text);
        }
        if (mb_strlen($text) > self::MAX_DESCRIPTION) {
            $notes[] = self::note('description-long');
            return mb_substr($text, 0, self::MAX_DESCRIPTION - 1) . '…';
        }
        return $text;
    }

    /**
     * A line of metadata (an SEO description, a note's detail) without the characters that turn the
     * direction of what follows (U+202A–202E, U+2066–2069): on one line, in the admin's screen and a
     * page's head, they can make it read otherwise than it is (the review of #207). The marks RLM and
     * LRM (U+200F, U+200E), which right-to-left words need, stay; a page's title and text keep them all,
     * as the old site's words (wp-import.md §12.8).
     */
    private static function unturned(string $text): string
    {
        return (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    /**
     * Words as one line: tags off, character references read, every space and control character one
     * space; a line end next to a wide character (Japanese) none, as the source format reads one
     * (source-format.md §6).
     */
    private static function line(string $raw): string
    {
        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = (string) preg_replace('/(?<=[^\x00-\x7F])[ \t]*[\r\n][\s]*|[\s]*[\r\n][ \t]*(?=[^\x00-\x7F])/u', '', $text);
        return trim((string) preg_replace('/[\s\x{00A0}\x00-\x1f\x7f]+/u', ' ', $text));
    }

    /** The report with a note added to the item of page $pageId (and counted). */
    private static function noteOn(array $report, string $pageId, array $note): array
    {
        foreach ($report['items'] as &$item) {
            if (($item['id'] ?? null) === $pageId) {
                $item['notes'][] = $note;
                $report['counts']['notes']++;
                $report['noteKinds'][$note['kind']] = ($report['noteKinds'][$note['kind']] ?? 0) + 1;
            }
        }
        unset($item);
        return $report;
    }

    /**
     * The report within MAX_REPORT as JSON ("trimmed" when cut; the counts stay whole): past it, each
     * page lists 20 notes and pictures, then none (and each thing of ACF's data types, as the pages);
     * then the file's categories and tags are listed without their descriptions, TERMS_KEPT of each,
     * and its custom fields and other types 100 of each, and the forms of Contact Form 7 list no pages
     * (their numbers stay); at last, the pages listed (and the things) are halved until it fits. A
     * heading copied into every note made one of 24 MB; a file naming thousands of terms, one past
     * 2 MB; a picture's address of 60 KB named by 2,000 fields of things, one of 18 MB.
     */
    private static function fitReport(array $report): array
    {
        $fits = static fn (array $r): bool => self::jsonBytes($r) + max(0, self::moreWhenSaid($r)) <= self::MAX_REPORT - 100_000;
        foreach ([20, 0] as $keep) {
            if ($fits($report)) {
                return $report;
            }
            foreach ($report['items'] as &$item) {
                $item['notes'] = array_slice($item['notes'], 0, $keep);
                $item['images'] = array_slice($item['images'], 0, $keep);
            }
            unset($item);
            if (isset($report['acf']['entries'])) {
                foreach ($report['acf']['entries'] as &$entry) {
                    $entry['notes'] = array_slice($entry['notes'], 0, $keep);
                    $entry['images'] = array_slice($entry['images'], 0, $keep);
                }
                unset($entry);
            }
            $report['trimmed'] = true;
        }
        if ($fits($report)) {
            return $report;
        }
        foreach (['category', 'post_tag'] as $taxonomy) {
            $report['terms'][$taxonomy] = array_map(static fn (array $t): array => ['description' => ''] + $t, array_slice($report['terms'][$taxonomy], 0, self::TERMS_KEPT));
        }
        $report['others']['customFields'] = array_slice($report['others']['customFields'], 0, 100);
        $report['others']['types'] = array_slice($report['others']['types'], 0, 100);
        // The pages each form of Contact Form 7 was put in, or not (their numbers stay): before the pages.
        foreach (array_keys($report['forms']['items'] ?? []) as $n) {
            $report['forms']['items'][$n]['pages'] = [];
            $report['forms']['items'][$n]['notPlacedPages'] = [];
        }
        while (!$fits($report) && ($report['items'] !== [] || ($report['acf']['entries'] ?? []) !== [])) {
            if ($report['items'] !== []) {
                $report['items'] = array_slice($report['items'], 0, intdiv(count($report['items']), 2));
                $report['itemsTrimmed'] = true;
            }
            if (($report['acf']['entries'] ?? []) !== []) {
                $report['acf']['entries'] = array_slice($report['acf']['entries'], 0, intdiv(count($report['acf']['entries']), 2));
                $report['acf']['entriesTrimmed'] = true;
            }
        }
        if (!$fits($report)) {
            // Still: the lists of names go (each was cut where it was read, yet thousands of them add
            // up); their numbers stay in the counts and in terms.result.
            $report['terms']['category'] = [];
            $report['terms']['post_tag'] = [];
            $report['terms']['other'] = [];
            foreach (['forms', 'customFields', 'types', 'statuses'] as $list) {
                $report['others'][$list] = [];
            }
            $report['listsDropped'] = true;
        }
        return $report;
    }

    private static function jsonBytes(mixed $value): int
    {
        return strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * How many bytes more a report's sentences take said than kept (a key is shorter than its sentence,
     * and a short word of the old site's with its key longer than the two said): the report is within
     * MAX_REPORT as it is kept and as it is answered. In Japanese whatever the request's language, so that
     * what an import keeps does not go with who imports (the English is about as long: admin-english.md §34).
     */
    private static function moreWhenSaid(array $report): int
    {
        $words = Words::in('ja');
        $known = [];
        $more = static function (mixed $kept, int $most) use ($words, &$known): int {
            if (!is_array($kept)) {
                return 0;
            }
            if (isset($kept['word']) && $kept['with'] === []) {
                return $known[$kept['word']] ??= self::jsonBytes($words->read($kept)) - self::jsonBytes($kept);
            }
            return self::jsonBytes(mb_substr(WpContent::read($kept, $words), 0, $most)) - self::jsonBytes($kept);
        };
        $bytes = $more($report['acf']['refused']['message'] ?? '', PHP_INT_MAX);
        foreach ([$report['items'], $report['acf']['types'] ?? [], $report['acf']['entries'] ?? []] as $lines) {
            foreach ($lines as $line) {
                $bytes += $more($line['message'] ?? '', PHP_INT_MAX);
                foreach ($line['notes'] ?? [] as $note) {
                    $bytes += $more($note['message'], PHP_INT_MAX) + $more($note['detail'] ?? '', 200);
                }
            }
        }
        return $bytes;
    }

    /**
     * A report in the language of now, for an answer: its sentences, kept as Words::keep makes them, said
     * (each post's and page's, each thing's and type's of ACF's, and their notes'). One kept before
     * 2026-12-22 has them as text, in Japanese, and is answered as it is.
     */
    private static function said(array $report): array
    {
        $words = Words::now();
        // (A line not of the form it is written in is answered as it is.)
        $line = static function (mixed $line) use ($words): mixed {
            if (!is_array($line)) {
                return $line;
            }
            if (is_array($line['message'] ?? null)) {
                $line['message'] = $words->read($line['message']);
            }
            if (is_array($line['notes'] ?? null)) {
                $line['notes'] = WpContent::said($line['notes']);
            }
            return $line;
        };
        if (isset($report['file']['name'])) {
            $report['file']['name'] = self::named((string) $report['file']['name']);
        }
        $report['items'] = array_map($line, $report['items']);
        foreach (['types', 'entries'] as $list) {
            if (is_array($report['acf'][$list] ?? null)) {
                $report['acf'][$list] = array_map($line, $report['acf'][$list]);
            }
        }
        if (isset($report['acf']['refused'])) {
            $report['acf']['refused'] = $line($report['acf']['refused']);
        }
        return $report;
    }

    /** Every string in it as UTF-8 (a stray byte replaced). */
    private static function utf8Deep(mixed $value): mixed
    {
        // (A sentence kept with nothing of the old site's in it: one array for all the notes that say it.)
        if (is_array($value) && isset($value['word']) && ($value['with'] ?? null) === []) {
            return $value;
        }
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[is_string($k) ? self::utf8Deep($k) : $k] = self::utf8Deep($v);
            }
            return $out;
        }
        return $value;
    }

    /**
     * The page builders an item was made with (wp-import.md §4.4), as a note's detail, or null: by the
     * post meta they keep a page's design in (Wxr's "builderMeta"), the shortcodes they write its content
     * as ("[[vc_row]]" is the words of one, not one) or the blocks that hold a builder's layout (Divi 5's,
     * SiteOrigin's layout block: a page of blocks may have no meta; a library of blocks, Kadence's and the
     * like, is no builder: WpContent's 'plugin-block', block by block). Never guessed from how the page
     * looks. The names of the meta, the shortcodes and the blocks are from memory, not checked against the
     * builders.
     */
    private static function builderOf(array $it): string|array|null
    {
        $meta = is_array($it['builderMeta'] ?? null) ? $it['builderMeta'] : [];
        $content = (string) ($it['content'] ?? '');
        $has = static fn (string $pattern): bool => preg_match($pattern, $content) === 1;
        $found = [];
        if (($meta['_elementor_edit_mode'] ?? '') === 'builder' || (trim($meta['_elementor_data'] ?? '') !== '' && trim($meta['_elementor_data'] ?? '') !== '[]' && str_contains($content, 'elementor'))) {
            $found[] = 'Elementor';
        }
        if (($meta['_wpb_vc_js_status'] ?? '') === 'true' || $has('/(?<!\[)\[vc_(?:row|column|section)\b/')) {
            $found[] = 'WPBakery Page Builder';
        }
        if (($meta['_et_pb_use_builder'] ?? '') === 'on' || $has('/(?<!\[)\[et_pb_section\b/') || $has('/<!--\s+wp:divi\//')) {
            $found[] = 'Divi Builder';
        }
        if (($meta['_fl_builder_enabled'] ?? '') === '1') {
            $found[] = 'Beaver Builder';
        }
        if ($has('/(?<!\[)\[fusion_builder_container\b/')) {
            $found[] = Words::keep('import.detail.avada');
        }
        if (isset($meta['_bricks_page_content_2'])) {
            $found[] = 'Bricks';
        }
        if (isset($meta['ct_builder_shortcodes']) || $has('/(?<!\[)\[ct_section\b/')) {
            $found[] = 'Oxygen';
        }
        if (isset($meta['panels_data']) || $has('/<!--\s+wp:siteorigin-panels\//')) {
            $found[] = 'SiteOrigin Page Builder';
        }
        if (isset($meta['tve_updated_post'])) {
            $found[] = 'Thrive Architect';
        }
        if (isset($meta['_cornerstone_data']) || $has('/(?<!\[)\[cs_(?:section|content)\b/')) {
            $found[] = 'Cornerstone';
        }
        return $found === [] ? null : WpContent::listed($found, 'import.detail.separator');
    }

    /** A note of a page's line in the report: its detail one line of metadata (unturned), 200 characters at most. */
    private static function note(string $kind, string|array $detail = ''): array
    {
        return ['kind' => $kind, 'message' => Words::keep(self::MESSAGES[$kind], $kind === 'title-empty' ? ['title' => self::UNTITLED] : []), 'detail' => WpContent::cut($detail, self::unturned(...)), 'near' => ''];
    }

    /**
     * The export's categories, tags and other terms, as read (the intermediate form, §8): each with its
     * name, slug, parent's slug and description; terms only named on a post are added as they are.
     */
    private function terms(array $wxr): array
    {
        $terms = $wxr['terms'];
        foreach ($wxr['items'] as $it) {
            foreach ($it['terms'] as $t) {
                if ($t['slug'] !== '' && !isset($terms[$t['taxonomy']][$t['slug']]) && count($terms[$t['taxonomy']] ?? []) < Wxr::MAX_TERMS) {
                    $terms[$t['taxonomy']][$t['slug']] = ['name' => self::line($t['name']), 'slug' => $t['slug'], 'parent' => '', 'description' => ''];
                }
            }
        }
        $out = ['category' => array_values($terms['category'] ?? []), 'post_tag' => array_values($terms['post_tag'] ?? []), 'other' => []];
        foreach ($terms as $taxonomy => $list) {
            if ($taxonomy !== 'category' && $taxonomy !== 'post_tag') {
                $out['other'][] = ['taxonomy' => mb_substr((string) $taxonomy, 0, 200), 'count' => count($list)];
            }
        }
        return $out;
    }

    /** Why one is not made, as the report keeps it. */
    private function skipped(string $reason): array
    {
        return Words::keep(self::SKIPS[$reason], $this->limitsSaid($reason));
    }

    /** What fills the sentence of why something is not made: the limit it is past, where the sentence says it. */
    private function limitsSaid(string $reason): array
    {
        return match ($reason) {
            'too-long' => ['bytes' => Wxr::MAX_CONTENT],
            'too-many' => ['elements' => number_format($this->elements), 'parts' => number_format((int) $this->format->schema()['limits']['nodes'])],
            default => [],
        };
    }

    /** Why this site cannot take one in, or null. */
    private function usable(array $site): ?string
    {
        if ($site['edition']) {
            return Words::say('import.refused.edition');
        }
        if (!$site['site'] && !$site['blog']) {
            return Words::say('import.refused.no-site-kind');
        }
        return null;
    }

    /**
     * A file the screen may send at most: MAX_BYTES, or less where the server's post_max_size takes
     * less (the file goes as base64 in JSON, a third bigger), or where its memory_limit would run out
     * (MEMORY_FACTOR). No limit ("0", "-1") and what cannot be read leave the other ones.
     */
    public static function screenLimit(string $postMaxSize, string $memoryLimit = '-1'): int
    {
        $limit = self::MAX_BYTES;
        $post = self::iniBytes($postMaxSize);
        if ($post !== null) {
            // Room for the JSON around it (the name, the keys).
            $limit = min($limit, intdiv(max(0, $post - 4096) * 3, 4));
        }
        $memory = self::iniBytes($memoryLimit);
        return $memory === null ? $limit : min($limit, intdiv($memory, self::MEMORY_FACTOR));
    }

    /** A file the command line takes at most: MAX_BYTES_CLI, or less where memory_limit would run out. */
    public static function commandLineLimit(string $memoryLimit): int
    {
        $memory = self::iniBytes($memoryLimit);
        return $memory === null ? self::MAX_BYTES_CLI : min(self::MAX_BYTES_CLI, intdiv($memory, self::MEMORY_FACTOR));
    }

    /**
     * The sources one import keeps (all the pages it writes, made before the transaction): an eighth of
     * memory_limit, SOURCES_CEILING at most. Ordinary posts make sources of about 0.9 times the file
     * (measured 2026-12-10), and a file is a twentieth of memory_limit at most: this is past them only
     * for pages that grow (reusable blocks, galleries). Past it, the rest wait for another import.
     */
    public static function sourceBudget(string $memoryLimit): int
    {
        $memory = self::iniBytes($memoryLimit);
        return $memory === null ? self::SOURCES_CEILING : min(self::SOURCES_CEILING, intdiv($memory, self::SOURCES_SHARE));
    }

    /**
     * Whether this PHP's memory_limit is $memory at least (null: none), asking for $memory where it is
     * less (the next request of an import in steps in another PHP of the server, §13.1).
     */
    private static function memoryAtLeast(string $memory): bool
    {
        $enough = static function () use ($memory): bool {
            $want = self::iniBytes($memory);
            $have = self::iniBytes((string) ini_get('memory_limit'));
            return $have === null || ($want !== null && $have >= $want);
        };
        if ($enough()) {
            return true;
        }
        if (function_exists('ini_set') && preg_match('/^\s*(-1|[0-9]+\s*[KMG]?)\s*$/iD', $memory) === 1) {
            @ini_set('memory_limit', trim($memory));
        }
        return $enough();
    }

    /** A setting of php.ini in bytes ("8M", "512K", "1G", "1048576"); null for none ("0", "-1") or one not read. */
    public static function iniBytes(string $value): ?int
    {
        if (preg_match('/^\s*([0-9]+)\s*([KMG]?)\s*$/i', $value, $m) !== 1 || (int) $m[1] === 0) {
            return null;
        }
        return (int) $m[1] * match (strtoupper($m[2])) { 'K' => 1024, 'M' => 1024 * 1024, 'G' => 1024 * 1024 * 1024, default => 1 };
    }

    /** Bytes as the screen says them (「6.3 MB」). */
    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1, '.', ''), '0'), '.') . ' MB';
    }

    /**
     * A file within the limit, too large with what it comes with (§12.1, §12.2; with $forms, the forms
     * of Contact Form 7 too, wp-plugin-data.md §2.5: without them the words are as they were).
     */
    private static function tooLargeWith(int $limit, bool $forms = false): string
    {
        return Words::say($forms ? 'import.refused.too-large-with-forms' : 'import.refused.too-large-with', ['limit' => self::megabytes($limit)]);
    }

    private static function tooLarge(int $limit): string
    {
        return Words::say('import.refused.too-large', ['limit' => self::megabytes($limit)]);
    }

    /**
     * Anything else that failed (the disk, the database): nothing was made (the transaction went
     * back), said so; what happened goes to the server's log, never into the answer.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function failed(\Throwable $e): array
    {
        error_log('wge: WordPress import failed: ' . get_class($e) . ': ' . $e->getMessage());
        return [500, self::refusal('import-failed', Words::say('import.refused.failed'))];
    }

    private static function refusal(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }

    /** The file's name as kept in the report: one line, 200 characters at most; '' for none (named()). */
    private static function fileName(mixed $name): string
    {
        return is_string($name) ? mb_substr(self::line($name), 0, 200) : '';
    }

    /** A file's name as an answer says it: one without a name, in the words of whoever reads it. */
    private static function named(string $name): string
    {
        return $name === '' ? Words::say('import.file.no-name') : $name;
    }

    private function hasTable(string $table): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }
}
