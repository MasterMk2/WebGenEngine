<?php
// Taking a plugin's zip into the site (nocode-plugins.md §4.1, §4.4, §4.9; v1's A5): its parts, data
// types and rules become the site's own, to be changed on the screens, the way back of R1 ("taken out
// as a source, changed by hand, put back into the GUI"). No plugin is added. Each thing is judged as
// the site's source zip judges a page (site-export.md §4.2), with the export's record (manifest.json:
// what each part and type was when exported): the same, taken in already, changed on the site since
// it was exported (never written over), or to change. Each goes in by its own screen's way, with that
// screen's own guard (a part's draft by its revision, types.json and rules.json by their hash), so one
// changed meanwhile is refused alone: a part as a draft (published by the admin: the pages it is on
// are written then), a type into types.json (the site's references to it as the plugin's lose their
// "plugin"), a rule into rules.json turned off. Admins only (Standalone::ROUTES).

declare(strict_types=1);

namespace WebGenEngine\Server;

final class PluginAdopt
{
    /** What a request may bring: as an adding from the screen (PluginFiles). */
    private const KEYS = ['zip', 'plan'];

    public function __construct(
        private readonly PluginFiles $files,
        private readonly Api $api,
        private readonly Plugins $plugins,
        private readonly SiteAdmin $siteAdmin,
        /** The site's forms' rules; null: the site takes no forms, and no rule is taken in. */
        private readonly ?FormRules $rules = null,
        /**
         * The forms the site publishes (Forms::publishedForms), as the rules' screen is given them.
         *
         * @var (\Closure(): array<string, mixed>)|null
         */
        private readonly ?\Closure $forms = null,
    ) {
    }

    /**
     * POST /api/plugin-files/adopt: {zip} answers what taking it into the site would do; {zip, plan}
     * does it when nothing changed since that answer (else 409 plan-changed with the new one).
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $body, array $headers): array
    {
        if (($body === '' && (int) ($headers['content-length'] ?? 0) > 0) || !Api::jsonFits($body)) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->files->limit()]];
        }
        $input = json_decode($body, true);
        if (!is_array($input) || array_diff(array_keys($input), self::KEYS) !== [] || !is_string($input['zip'] ?? null)
            || (array_key_exists('plan', $input) && (!is_string($input['plan']) || preg_match('/^[0-9a-f]{64}$/D', $input['plan']) !== 1))) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        if (strlen($input['zip']) > intdiv($this->files->limit() * 4, 3) + 8) {
            return [413, ['ok' => false, 'reason' => 'too-large', 'limit' => $this->files->limit()]];
        }
        $bytes = base64_decode($input['zip'], true);
        if ($bytes === false) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        [$refused, $c] = $this->files->contents($bytes);
        if ($refused !== null) {
            return $refused;
        }
        $judged = $this->judge($c);
        if (!array_key_exists('plan', $input)) {
            return [200, ['ok' => true] + self::said($judged)];
        }
        if (!hash_equals($judged['plan'], $input['plan'])) {
            return [409, ['ok' => false, 'reason' => 'plan-changed'] + self::said($judged)];
        }
        // The site's API is asked as this request (its host): what it checks of one, it checks here.
        return $this->take($bytes, $c, $judged, ['host' => (string) ($headers['host'] ?? '')] + self::JSON);
    }

    // ------------------------------------------------------------ judging

    /**
     * Each part, type and rule of the zip with what taking it in does ("state": new, change, same,
     * already, conflict, refused; "why" for the refused), the site's references to its types that lose
     * their "plugin", and a fingerprint of all that and of what it was judged by (plan).
     *
     * @param array<string, mixed> $c PluginFiles::contents
     * @return array<string, mixed>
     */
    private function judge(array $c): array
    {
        $resolved = $this->plugins->resolve();
        $ownParts = [];
        foreach ($resolved['parts'] as $name => $p) {
            $ownParts[(string) $name] = (string) $p['plugin'];
        }
        $ownTypes = [];
        $names = [];
        foreach ($resolved['list'] as $row) {
            $names[$row['id']] = (string) ($row['name'] ?? $row['id']);
            if (($row['state'] ?? null) === 'on') {
                foreach ($row['types'] ?? [] as $t) {
                    $ownTypes[(string) $t['id']] = (string) $row['id'];
                }
            }
        }
        $exported = $c['exported'];
        $by = []; // what each was judged by, for the fingerprint

        // Parts: as drafts of the site's parts of the same names.
        $parts = [];
        foreach ($c['parts'] as $name => $part) {
            $name = (string) $name;
            $row = ['name' => $name, 'label' => $part['label']];
            $site = $this->api->partDraft($name);
            $was = $this->exported($exported, 'parts', $name);
            $by['parts'][$name] = $site;
            if ($site === null) {
                $parts[] = $row + ['state' => 'refused', 'why' => 'no-parts'];
            } elseif (isset($ownParts[$name])) {
                $parts[] = $row + ['state' => 'refused', 'why' => 'plugin', 'plugin' => ['id' => $ownParts[$name], 'name' => $names[$ownParts[$name]] ?? $ownParts[$name]]];
            } elseif ($site['deleted']) {
                $parts[] = $row + ['state' => 'refused', 'why' => 'deleted'];
            } elseif (!$site['loaded']) {
                $parts[] = $row + ['state' => 'new'];
            } elseif ($site['source'] === $part['source']) {
                $parts[] = $row + ['state' => 'already'];
            } elseif ($was !== null && hash('sha256', $part['source']) === $was) {
                $parts[] = $row + ['state' => 'same'];
            } elseif ($was === null || hash('sha256', (string) $site['source']) !== $was) {
                $parts[] = $row + ['state' => 'conflict'];
            } else {
                $parts[] = $row + ['state' => 'change', 'revision' => $site['revision']];
            }
        }

        // Types: into types.json, judged against the site's declaration of the same id.
        [, $siteTypes] = $this->siteAdmin->handle('GET', 'types', '');
        // (Read as the screen reads it, its objects as arrays: the declaration is lists and plain values.)
        $declaration = isset($siteTypes['types']) ? json_decode(json_encode($siteTypes['types'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true) : null;
        $declaration = is_array($declaration) ? $declaration : null;
        $by['typesHash'] = $siteTypes['hash'] ?? null;
        $have = [];
        foreach ($declaration['types'] ?? [] as $t) {
            if (is_array($t) && is_string($t['id'] ?? null)) {
                $have[$t['id']] = $t;
            }
        }
        $types = [];
        // As the zip's plugin.json writes them (checked as it was read), compared and written as such.
        $raw = json_decode($c['text'], true);
        foreach (is_array($raw['types'] ?? null) ? $raw['types'] : [] as $t) {
            $id = (string) $t['id'];
            $row = ['id' => $id, 'label' => (string) $t['label']];
            $was = $this->exported($exported, 'types', $id);
            if (isset($ownTypes[$id])) {
                $types[] = $row + ['state' => 'refused', 'why' => 'plugin', 'plugin' => ['id' => $ownTypes[$id], 'name' => $names[$ownTypes[$id]] ?? $ownTypes[$id]]];
            } elseif (!isset($have[$id])) {
                $types[] = $row + ['state' => 'new'];
            } elseif (PluginFiles::typeHash($have[$id]) === PluginFiles::typeHash($t)) {
                $types[] = $row + ['state' => 'already'];
            } elseif ($was !== null && PluginFiles::typeHash($t) === $was) {
                $types[] = $row + ['state' => 'same'];
            } elseif ($was === null || PluginFiles::typeHash($have[$id]) !== $was) {
                $types[] = $row + ['state' => 'conflict'];
            } else {
                $types[] = $row + ['state' => 'change'];
            }
        }
        // The site's references to these as the plugin's (data.md §9.15): the same file's once taken in.
        $taking = array_column(array_filter($types, static fn (array $t): bool => in_array($t['state'], ['new', 'change'], true)), 'id');
        $refs = [];
        foreach ($declaration['types'] ?? [] as $t) {
            foreach (is_array($t['fields'] ?? null) ? $t['fields'] : [] as $f) {
                if (($f['type'] ?? null) === 'ref' && ($f['plugin'] ?? null) === $c['id'] && in_array($f['to'] ?? null, $taking, true)) {
                    $refs[] = ['type' => (string) $t['id'], 'typeLabel' => (string) ($t['label'] ?? $t['id']), 'field' => (string) ($f['name'] ?? ''), 'to' => (string) $f['to']];
                }
            }
        }

        // Rules: into rules.json, turned off; one of the same id judged against the site's.
        $rules = [];
        $siteRules = null;
        $zipRules = is_array($raw['rules'] ?? null) ? $raw['rules'] : [];
        if ($zipRules !== []) {
            if ($this->rules === null) {
                foreach ($zipRules as $r) {
                    $rules[] = ['id' => (string) $r['id'], 'label' => (string) $r['label'], 'state' => 'refused', 'why' => 'no-forms'];
                }
            } else {
                [, $siteRules] = $this->rules->manage('GET', '/api/rules', '', $this->forms !== null ? ($this->forms)() : []);
                // (The rules as the screen reads them, its objects as arrays, as the types are: the review of #233, low 1.)
                $siteRules = json_decode(json_encode($siteRules, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true);
                $by['rulesHash'] = $siteRules['hash'] ?? null;
                $haveRules = array_column(is_array($siteRules['rules']['rules'] ?? null) ? $siteRules['rules']['rules'] : [], null, 'id');
                $count = count($haveRules);
                foreach ($zipRules as $r) {
                    $id = (string) $r['id'];
                    $row = ['id' => $id, 'label' => (string) $r['label']];
                    $off = ['enabled' => false] + $r;
                    if (!isset($haveRules[$id])) {
                        $rules[] = $row + (++$count > FormRules::MAX_RULES ? ['state' => 'refused', 'why' => 'too-many'] : ['state' => 'new']);
                    } elseif (self::same($haveRules[$id], $r) || self::same($haveRules[$id], $off)) {
                        $rules[] = $row + ['state' => 'already'];
                    } else {
                        // No record of a rule as exported (rules are not exported): never written over.
                        $rules[] = $row + ['state' => 'conflict'];
                    }
                }
            }
        }
        $judged = ['plugin' => ['id' => $c['id'], 'name' => (string) $c['manifest']['name'], 'version' => (string) ($c['manifest']['pluginVersion'] ?? '')], 'exported' => $exported !== null, 'parts' => $parts, 'types' => $types, 'rules' => $rules, 'refs' => $refs];
        // A plugin that has a name already by its id there: one of WGE's own is named in the reader's language (admin-english.md §38.3).
        $byId = static fn (array $rows): array => array_map(static fn (array $r): array => isset($r['plugin']) ? array_replace($r, ['plugin' => $r['plugin']['id']]) : $r, $rows);
        $judged['plan'] = hash('sha256', json_encode([hash('sha256', $c['text']), $c['write'], array_replace($judged, ['parts' => $byId($parts), 'types' => $byId($types)]), $by], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        // What the writing starts from (not shown): the site's declaration and its hash, the zip's types and rules as written, the site's rules.
        $judged['declaration'] = $declaration;
        $judged['typesHash'] = $siteTypes['hash'] ?? null;
        $judged['zipTypes'] = array_column(is_array($raw['types'] ?? null) ? $raw['types'] : [], null, 'id');
        $judged['zipRules'] = $zipRules;
        $judged['siteRules'] = $siteRules;
        return $judged;
    }

    /**
     * What the zip's record says a part or type was when exported, taken only when this site exported
     * that very one (Plugins::exportedHere; the review of #233, low 2): a record naming anything else
     * (forged, or another site's) is as none, so nothing the site has is written over by it.
     */
    private function exported(?array $record, string $what, string $name): ?string
    {
        $hash = $record[$what][$name] ?? null;
        return is_string($hash) && $this->plugins->exportedHere($what === 'parts' ? 'part' : 'type', $name, $hash) ? $hash : null;
    }

    private static function same(array $a, array $b): bool
    {
        return json_encode($a, JSON_UNESCAPED_UNICODE) === json_encode($b, JSON_UNESCAPED_UNICODE);
    }

    /** What the admin is shown of a judgement. */
    private static function said(array $judged): array
    {
        return array_intersect_key($judged, array_flip(['plan', 'plugin', 'exported', 'parts', 'types', 'rules', 'refs']));
    }

    // ------------------------------------------------------------ taking in

    /**
     * Writes what the judgement says, each by its own way: types.json first (with the site's
     * references that lose "plugin"), then rules.json, then the parts' pictures and drafts. One refused
     * by its guard (changed meanwhile) is said as such; the others go on.
     *
     * @param array<string, mixed> $c
     * @param array<string, mixed> $judged
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function take(string $bytes, array $c, array $judged, array $asked): array
    {
        $done = ['types' => null, 'rules' => null, 'parts' => []];
        $taking = array_column(array_filter($judged['types'], static fn (array $t): bool => in_array($t['state'], ['new', 'change'], true)), 'id');
        if ($taking !== []) {
            $done['types'] = $this->takeTypes($c, $judged, $taking);
        }
        $newRules = array_column(array_filter($judged['rules'], static fn (array $r): bool => $r['state'] === 'new'), 'id');
        if ($newRules !== [] && $this->rules !== null) {
            $done['rules'] = $this->takeRules($c, $judged, $newRules);
        }
        foreach ($judged['parts'] as $p) {
            if ($p['state'] === 'new' || $p['state'] === 'change') {
                $done['parts'][$p['name']] = $this->takePart($bytes, $c, $p, $asked);
            }
        }
        $failed = array_filter([$done['types'], $done['rules'], ...array_values($done['parts'])], static fn (?array $r): bool => $r !== null && $r['ok'] !== true);
        // What went in, by name, for the audit (the review of #233): the way alone does not say it.
        $went = [
            'parts' => array_keys(array_filter($done['parts'], static fn (array $r): bool => $r['ok'] === true)),
            'types' => ($done['types']['ok'] ?? false) === true ? $taking : [],
            'rules' => ($done['rules']['ok'] ?? false) === true ? $newRules : [],
        ];
        return [200, ['ok' => true, 'taken' => $done, 'went' => $went, 'complete' => $failed === []] + self::said($judged)];
    }

    /** types.json with the zip's new and changed types, and the site's references to them as the plugin's made the same file's. */
    private function takeTypes(array $c, array $judged, array $taking): array
    {
        $declaration = $judged['declaration'] ?? ['version' => 1, 'types' => []];
        $zipTypes = $judged['zipTypes'];
        $list = [];
        $seen = [];
        foreach ($declaration['types'] ?? [] as $t) {
            $id = (string) $t['id'];
            if (in_array($id, $taking, true)) {
                $t = $zipTypes[$id];
                $seen[$id] = true;
            }
            $t['fields'] = array_map(static function (array $f) use ($c, $taking): array {
                if (($f['type'] ?? null) === 'ref' && ($f['plugin'] ?? null) === $c['id'] && in_array($f['to'] ?? null, $taking, true)) {
                    unset($f['plugin']);
                }
                return $f;
            }, is_array($t['fields'] ?? null) ? $t['fields'] : []);
            $list[] = $t;
        }
        foreach ($taking as $id) {
            if (!isset($seen[$id])) {
                $list[] = $zipTypes[$id];
            }
        }
        // The rest of the declaration as it is (its version, anything beside the types); the hash it was judged by.
        $declaration['types'] = $list;
        $body = json_encode(['types' => $declaration, 'expectedHash' => $judged['typesHash']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        [$status, $reply] = $this->siteAdmin->handle('POST', 'types', $body);
        return ['ok' => $status === 200, 'status' => $status] + array_intersect_key(is_array($reply) ? $reply : [], array_flip(['reason', 'message', 'key', 'rewrote']));
    }

    /** rules.json with the zip's new rules, each turned off. */
    private function takeRules(array $c, array $judged, array $newRules): array
    {
        $now = $judged['siteRules'];
        $list = is_array($now['rules']['rules'] ?? null) ? $now['rules']['rules'] : [];
        foreach ($judged['zipRules'] as $r) {
            if (in_array((string) $r['id'], $newRules, true)) {
                $list[] = ['enabled' => false] + $r;
            }
        }
        $body = json_encode(['rules' => ['version' => 1, 'rules' => $list], 'expectedHash' => $now['hash'] ?? null], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        [$status, $reply] = $this->rules->manage('POST', '/api/rules', $body, $this->forms !== null ? ($this->forms)() : []);
        return ['ok' => $status === 200, 'status' => $status] + array_intersect_key($reply, array_flip(['reason', 'message']));
    }

    /** A part as a draft of the site's part (new: made; change: its draft from the revision judged), its pictures first. */
    private function takePart(string $bytes, array $c, array $p, array $asked): array
    {
        $part = $c['parts'][$p['name']];
        foreach (array_keys($part['media']) as $name) {
            $entry = $c['files']['media/' . $name] ?? null;
            if ($entry === null) {
                continue;
            }
            $media = Zip::extract($bytes, $entry);
            [$status] = $this->api->handle('POST', '/api/media', json_encode(['data' => base64_encode($media), 'kind' => str_ends_with((string) $name, '.pdf') ? 'document' : 'image']), $asked);
            if ($status !== 200) {
                return ['ok' => false, 'status' => $status, 'reason' => 'media'];
            }
        }
        $id = Site::PART_PREFIX . $p['name'];
        if ($p['state'] === 'new') {
            [$status, $reply] = $this->api->handle('POST', "/api/pages/{$id}/load", json_encode(['initialSource' => $part['source'], 'meta' => ['label' => $part['label'], 'slots' => $part['slots']]], JSON_UNESCAPED_UNICODE), $asked);
            // One made meanwhile answers with its own draft: never written over.
            if ($status === 200 && (($reply['draft']['revision'] ?? null) !== 0 || ($reply['draft']['source'] ?? null) !== $part['source'])) {
                return ['ok' => false, 'status' => 409, 'reason' => 'part-exists'];
            }
        } else {
            [$status, $reply] = $this->api->handle('POST', "/api/pages/{$id}/draft", json_encode(['source' => $part['source'], 'baseRevision' => $p['revision']], JSON_UNESCAPED_UNICODE), $asked);
        }
        return ['ok' => $status === 200, 'status' => $status] + array_intersect_key(is_array($reply) ? $reply : [], array_flip(['reason', 'message', 'line', 'column']));
    }

    private const JSON = ['content-type' => 'application/json', 'x-wge-request' => '1'];
}
