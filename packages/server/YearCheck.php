<?php

declare(strict_types=1);

namespace WebGenEngine\Server;

/**
 * Finding last year in a page's words (editor-ux.md §3.18): the year written out (2026, ２０２６,
 * '26年), its 令和 year (令和8年, 令和８年, R8), and every 第N回 (which one is last year's is not
 * known here, so all are named). Only finds; nothing is changed.
 */
final class YearCheck
{
    /** The most places named for one page. */
    public const MAX = 5;

    /** @return array{count: int, hits: list<array{what: string, text: string}>} */
    public static function find(string $text, int $year): array
    {
        $wide = strtr((string) $year, ['0' => '０', '1' => '１', '2' => '２', '3' => '３', '4' => '４', '5' => '５', '6' => '６', '7' => '７', '8' => '８', '9' => '９']);
        $short = substr((string) $year, 2);
        $era = $year - 2018;
        $eraWide = strtr((string) $era, ['0' => '０', '1' => '１', '2' => '２', '3' => '３', '4' => '４', '5' => '５', '6' => '６', '7' => '７', '8' => '８', '9' => '９']);
        $patterns = [
            'year' => '/(?<![0-9０-９])(?:' . $year . '|' . $wide . ')(?![0-9０-９])|[\'’]' . $short . '(?=\s*年)/u',
            'era' => $era > 0 ? '/令和\s*(?:' . $era . '|' . $eraWide . ')(?![0-9０-９])|(?<![A-Za-z])R' . $era . '(?![0-9])/u' : null,
            'count' => '/第\s*[0-9０-９]+\s*回/u',
        ];
        $hits = [];
        $count = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
            if ($line === '') {
                continue;
            }
            foreach ($patterns as $what => $pattern) {
                if ($pattern === null || preg_match_all($pattern, $line, $m, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }
                foreach ($m[0] as [$match, $at]) {
                    $count++;
                    if (count($hits) < self::MAX) {
                        $hits[] = ['what' => $what, 'text' => self::around($line, $at, $match)];
                    }
                }
            }
        }
        return ['count' => $count, 'hits' => $hits];
    }

    // The match with up to 20 characters either side, "…" where the line goes on.
    private static function around(string $line, int $byte, string $match): string
    {
        $start = mb_strlen(substr($line, 0, $byte), 'UTF-8');
        $len = mb_strlen($match, 'UTF-8');
        $from = max(0, $start - 20);
        $to = min(mb_strlen($line, 'UTF-8'), $start + $len + 20);
        return ($from > 0 ? '…' : '') . mb_substr($line, $from, $to - $from, 'UTF-8') . ($to < mb_strlen($line, 'UTF-8') ? '…' : '');
    }
}
