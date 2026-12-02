<?php

declare(strict_types=1);

namespace PigWebSearch;

/**
 * upstream's `findContent()` (`content-find.ts`): the passages of a stored text that hold what was
 * asked for, each with 400 characters on either side, overlapping ones merged and whitespace run
 * together — `exact`, `case-insensitive` (the default), or `fuzzy` (each word within an edit or
 * two, in a paragraph holding most of them).
 *
 * Simpler than upstream where the output is long: past 20,000 characters the remaining passages
 * are counted rather than drawn, where upstream switches to `Q1`-style labels to fit more.
 */
final class ContentFind
{
    public const array MODES = ['exact', 'case-insensitive', 'fuzzy'];
    private const int CONTEXT_CHARS = 400;
    private const int MAX_OUTPUT_CHARS = 20_000;

    /**
     * @param list<string> $queries
     * @return array{text: string, matchCount: int, returnedMatches: int, queryResults: list<array{query: string, matchCount: int}>}
     */
    public static function find(string $text, array $queries, string $mode): array
    {
        $queries = array_values(array_unique(array_filter(array_map('trim', $queries), static fn (string $q): bool => $q !== '')));
        $matches = [];
        $queryResults = [];

        foreach ($queries as $query) {
            $found = $mode === 'fuzzy' ? self::fuzzy($text, $query) : self::literal($text, $query, $mode === 'case-insensitive');
            $queryResults[] = ['query' => $query, 'matchCount' => count($found)];
            array_push($matches, ...$found);
        }

        $heading = $matches === [] ? "Text matches ({$mode}): no matches" : "Text matches ({$mode})";
        $sections = [$heading];
        $length = mb_strlen($heading);
        $returned = 0;
        $textLength = mb_strlen($text);

        foreach (self::ranges($textLength, $matches) as $number => $range) {
            $contained = [];

            foreach ($matches as $match) {
                if ($match['start'] >= $range[0] && $match['end'] <= $range[1]) {
                    $contained[$match['query']] = ($contained[$match['query']] ?? 0) + 1;
                }
            }

            $snippet = ($range[0] > 0 ? '…' : '') . trim((string) preg_replace('/\s+/u', ' ', mb_substr($text, $range[0], $range[1] - $range[0]))) . ($range[1] < $textLength ? '…' : '');
            $labels = implode(', ', array_map(static fn (string $q, int $n): string => "\"{$q}\" ×{$n}", array_keys($contained), $contained));
            $section = ($number + 1) . ". {$labels}\n{$snippet}";

            if ($length + mb_strlen($section) + 2 > self::MAX_OUTPUT_CHARS) {
                break;
            }

            $sections[] = $section;
            $length += mb_strlen($section) + 2;
            $returned += array_sum($contained);
        }

        $missing = array_map(static fn (array $r): string => "\"{$r['query']}\"", array_filter($queryResults, static fn (array $r): bool => $r['matchCount'] === 0));

        if ($missing !== []) {
            $sections[] = 'No matches: ' . implode(', ', $missing);
        }

        if ($returned < count($matches)) {
            $sections[] = "Showing {$returned} of " . count($matches) . ' matches.';
        }

        return ['text' => implode("\n\n", $sections), 'matchCount' => count($matches), 'returnedMatches' => $returned, 'queryResults' => $queryResults];
    }

    /** @return list<array{query: string, start: int, end: int}> in characters */
    private static function literal(string $text, string $query, bool $caseInsensitive): array
    {
        $haystack = $caseInsensitive ? mb_strtolower($text) : $text;
        $needle = $caseInsensitive ? mb_strtolower($query) : $query;
        $length = mb_strlen($needle);
        $matches = [];

        for ($at = mb_strpos($haystack, $needle); $at !== false; $at = mb_strpos($haystack, $needle, $at + max($length, 1))) {
            $matches[] = ['query' => $query, 'start' => $at, 'end' => $at + mb_strlen($query)];
        }

        return $matches;
    }

    /** @return list<array{query: string, start: int, end: int}> */
    private static function fuzzy(string $text, string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', self::normalize($query), $tokens);
        $wanted = $tokens[0];

        if ($wanted === []) {
            return [];
        }

        $required = count($wanted) === 1 ? 1 : (int) ceil(count($wanted) * 0.6);
        $matches = [];
        preg_match_all('/[^\n]+(?:\n(?!\n)[^\n]+)*/u', $text, $paragraphs, PREG_OFFSET_CAPTURE);

        foreach ($paragraphs[0] as [$paragraph, $byteOffset]) {
            preg_match_all('/[\p{L}\p{N}]+/u', $paragraph, $words, PREG_OFFSET_CAPTURE);
            $first = null;
            $hits = 0;

            foreach ($wanted as $token) {
                $limit = mb_strlen($token) >= 9 ? 2 : (mb_strlen($token) >= 5 ? 1 : 0);

                foreach ($words[0] as [$word, $wordOffset]) {
                    if (self::within($token, self::normalize($word), $limit)) {
                        $hits++;
                        $first = $first === null ? [$word, $wordOffset] : ($wordOffset < $first[1] ? [$word, $wordOffset] : $first);

                        break;
                    }
                }
            }

            if ($hits >= $required && $first !== null) {
                $start = mb_strlen(substr($text, 0, $byteOffset + $first[1]));
                $matches[] = ['query' => $query, 'start' => $start, 'end' => $start + mb_strlen($first[0])];
            }
        }

        return $matches;
    }

    private static function normalize(string $value): string
    {
        $decomposed = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($value, \Normalizer::FORM_D) : $value;

        return mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $decomposed));
    }

    private static function within(string $left, string $right, int $maximum): bool
    {
        if (abs(mb_strlen($left) - mb_strlen($right)) > $maximum) {
            return false;
        }

        return $maximum === 0 ? $left === $right : levenshtein($left, $right) <= $maximum;
    }

    /**
     * @param list<array{query: string, start: int, end: int}> $matches
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(int $length, array $matches): array
    {
        $ranges = array_map(static fn (array $m): array => [max(0, $m['start'] - self::CONTEXT_CHARS), min($length, $m['end'] + self::CONTEXT_CHARS)], $matches);
        usort($ranges, static fn (array $a, array $b): int => $a <=> $b);
        $merged = [];

        foreach ($ranges as $range) {
            $last = count($merged) - 1;

            if ($last >= 0 && $range[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $range[1]);
            } else {
                $merged[] = $range;
            }
        }

        return $merged;
    }
}
