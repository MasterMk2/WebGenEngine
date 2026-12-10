<?php
// Differential test, step 2: replay gen.mjs cases in PHP and report differences from JS.
// Usage: php check.php <cases.json>

declare(strict_types=1);

require dirname(__DIR__) . '/php/SourceFormat.php';
require dirname(__DIR__) . '/php/Renderer.php';

use WebGenEngine\Source\Document;
use WebGenEngine\Source\EditError;
use WebGenEngine\Source\PartError;
use WebGenEngine\Source\Parts;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceError;
use WebGenEngine\Source\SourceFormat;
use WebGenEngine\Source\TemplateError;
use WebGenEngine\Source\Templates;

// The cases come with the limits gen.mjs used (lowered in its "small" mode; source-format.md §12) and
// the parts: one line of JSON, then one line for each case, read one at a time.
$in = fopen($argv[1], 'rb');
$file = json_decode((string) fgets($in), false, 512, JSON_THROW_ON_ERROR);
$schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$schema['limits'] = (array) $file->limits;
$fmt = new SourceFormat($schema);
// With the same limits: a page's expansion counts against them (source-format.md §13).
$renderer = new Renderer($schema, json_decode((string) file_get_contents(dirname(__DIR__) . '/theme.default.json'), true, 512, JSON_THROW_ON_ERROR), (string) file_get_contents(dirname(__DIR__) . '/render/base.css'));
// Where the server says a form sends, as gen.mjs gives it (rendering.md §7.15).
$live = $renderer->withFormAction(static fn (array $props): string => 'https://cms.example.com/api/forms/p/' . $props['name']);
// The site's parts, as gen.mjs gives them with the cases.
$parts = new Parts($fmt);
$defs = [];
foreach (get_object_vars($file->parts) as $name => $src) {
    $defs[(string) $name] = $fmt->parse($src);
}
$withParts = $renderer->withParts($defs);
// The site's layouts and the links to the blog, as gen.mjs gives them with the cases (rendering.md §7.21).
$layouts = (object) ['api' => new Templates($fmt), 'kinds' => [null, ...$schema['layouts']], 'docs' => [], 'linked' => $renderer->withBlogLinks($file->hrefs->blogHref, $file->hrefs->feedHref)];
$layouts->withParts = $withParts->withBlogLinks($file->hrefs->blogHref, $file->hrefs->feedHref);
foreach (get_object_vars($file->templates) as $name => $src) {
    $layouts->docs[(string) $name] = $fmt->parse($src);
}

function canon(mixed $v): string
{
    if ($v instanceof stdClass) {
        $v = get_object_vars($v);
        if ($v === []) {
            return '{}';
        }
    }
    if (is_array($v)) {
        if (array_is_list($v)) {
            return '[' . implode(',', array_map('canon', $v)) . ']';
        }
        ksort($v, SORT_STRING);
        $parts = [];
        foreach ($v as $k => $x) {
            $parts[] = json_encode((string) $k, JSON_UNESCAPED_UNICODE) . ':' . canon($x);
        }
        return '{' . implode(',', $parts) . '}';
    }
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function toArrays(mixed $v): mixed
{
    if ($v instanceof stdClass) {
        $v = get_object_vars($v);
    }
    return is_array($v) ? array_map('toArrays', $v) : $v;
}

function apply(SourceFormat $fmt, $doc, array $op): void
{
    match ($op['op']) {
        'setProp' => $fmt->setProp($doc, $op['path'], $op['name'], $op['value']),
        'insert' => $fmt->insert($doc, $op['parent'], $op['index'], $op['node']),
        'remove' => $fmt->remove($doc, $op['path']),
        'move' => $fmt->move($doc, $op['from'], $op['parent'], $op['index']),
        'setInline' => $fmt->setInline($doc, $op['path'], $op['children']),
        default => $fmt->setRaw($doc, $op['path'], $op['raw']),
    };
}

function noticeList(array $list): array
{
    return array_map(static fn (array $n): array => [$n['code'], $n['slot'], $n['line'], $n['column']], $list);
}

// What both implementations must say of a page's parts (source-format.md §13), as gen.mjs's partsResult.
function partsResult(SourceFormat $fmt, Parts $parts, Renderer $withParts, array $defs, Document $doc): ?array
{
    $out = [];
    $slot = $parts->pageProblem($doc);
    if ($slot !== null) {
        $out['slot'] = [$slot['code'], $slot['line'], $slot['column']];
    }
    $names = $parts->partNames($doc);
    if ($names === []) {
        return $slot !== null ? $out : null;
    }
    $out['names'] = $names;
    $notices = [];
    try {
        $x = $parts->expandParts($doc, $defs, false, $notices);
        $out['expanded'] = $fmt->serializeCanonical($x);
        $out['count'] = $x->nodeCount;
        $out['html'] = $withParts->renderFragment($doc);
    } catch (PartError $e) {
        $out['error'] = [$e->errorCode, $e->part, $e->slot, $e->sourceLine, $e->sourceColumn];
    }
    $out['notices'] = noticeList($notices);
    $lenientNotices = [];
    try {
        $out['lenient'] = $fmt->serializeCanonical($parts->expandParts($doc, $defs, true, $lenientNotices));
    } catch (PartError $e) {
        $out['lenient'] = [$e->errorCode, $e->sourceLine, $e->sourceColumn];
    }
    $out['lenientNotices'] = noticeList($lenientNotices);
    return $out;
}

// What both implementations must say of a page and the layouts (rendering.md §7.21), as gen.mjs's templatesResult.
function templatesResult(SourceFormat $fmt, \stdClass $layouts, Document $doc): array
{
    $out = ['problems' => array_map(static function (?string $kind) use ($layouts, $doc): ?array {
        $p = $layouts->api->templateProblem($doc, $kind);
        return $p === null ? null : [$p['code'], $p['line'], $p['column'], $p['message']];
    }, $layouts->kinds)];
    $out['htmlBlog'] = $layouts->linked->renderFragment($doc);
    $in = [];
    foreach ($layouts->docs as $name => $tpl) {
        $r = [];
        try {
            $x = $layouts->api->expandTemplate($tpl, $doc);
            $r['expanded'] = $fmt->serializeCanonical($x);
            $r['count'] = $x->nodeCount;
        } catch (TemplateError $e) {
            $r['error'] = [$e->errorCode, $e->sourceLine, $e->sourceColumn];
            $in[$name] = $r;
            continue;
        }
        try {
            $r['html'] = $layouts->withParts->withTemplate($tpl)->renderFragment($doc);
        } catch (PartError $e) {
            $r['htmlError'] = [$e->errorCode, $e->part, $e->slot];
        }
        $in[$name] = $r;
    }
    $out['in'] = $in;
    return $out;
}

function result(SourceFormat $fmt, Renderer $renderer, Renderer $live, Parts $parts, Renderer $withParts, array $defs, \stdClass $layouts, string $source, ?array $ops): array
{
    try {
        $doc = $fmt->parse($source);
    } catch (SourceError $e) {
        return ['error' => [$e->errorCode, $e->sourceLine, $e->sourceColumn]];
    }
    $res = ['tree' => $fmt->toJSON($doc), 'canonical' => $fmt->serializeCanonical($doc), 'html' => $renderer->renderFragment($doc), 'htmlLive' => $live->renderFragment($doc)];
    $partsBefore = partsResult($fmt, $parts, $withParts, $defs, $doc);
    if ($partsBefore !== null) {
        $res['parts'] = $partsBefore;
    }
    $res['layouts'] = templatesResult($fmt, $layouts, $doc);
    if ($ops !== null) {
        $res['editErrors'] = array_map(static function (array $op) use ($fmt, $doc): ?string {
            try {
                apply($fmt, $doc, $op);
                return null;
            } catch (EditError $e) {
                return $e->errorCode;
            }
        }, $ops);
        $res['output'] = $fmt->serialize($doc);
        // The elements and comments the page holds after the edits, as each side keeps it.
        $res['count'] = $doc->nodeCount;
        $res['htmlAfter'] = $renderer->renderFragment($doc);
        $res['htmlLiveAfter'] = $live->renderFragment($doc);
        $partsAfter = partsResult($fmt, $parts, $withParts, $defs, $doc);
        if ($partsAfter !== null) {
            $res['partsAfter'] = $partsAfter;
        }
        $res['layoutsAfter'] = templatesResult($fmt, $layouts, $doc);
    }
    return $res;
}

$diffs = 0;
$count = 0;
while (($line = fgets($in)) !== false) {
    if (trim($line) === '') {
        continue;
    }
    $i = $count++;
    $c = json_decode($line, false, 512, JSON_THROW_ON_ERROR);
    $ops = $c->ops === null ? null : toArrays($c->ops);
    $php = result($fmt, $renderer, $live, $parts, $withParts, $defs, $layouts, $c->source, $ops);
    if (canon($php) !== canon($c->js)) {
        if (++$diffs <= 5) {
            echo "DIFF case {$i}\n  source: " . json_encode($c->source, JSON_UNESCAPED_UNICODE) . "\n";
            if ($ops !== null) {
                echo '  ops:    ' . json_encode($ops, JSON_UNESCAPED_UNICODE) . "\n";
            }
            echo '  js:     ' . canon($c->js) . "\n  php:    " . canon($php) . "\n";
        }
    }
}
echo 'php ' . PHP_VERSION . ': ' . $count . ' cases (limits ' . json_encode($file->limits) . "), {$diffs} differences\n";
exit($diffs === 0 ? 0 : 1);
