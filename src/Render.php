<?php

declare(strict_types=1);

namespace PigWebSearch;

use Pig\Agent\AgentToolResult;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Theme\Theme;
use Pig\Tui\Components\Text;

/**
 * How the tools look in the transcript and the activity widget — upstream's `renderCall` and
 * `renderResult` (`index.ts`), its progress bar included: `[███░░░░░░░] the query` while it runs.
 */
final class Render
{
    /** upstream's `"█".repeat(...) + "░".repeat(...)`, ten cells. */
    public static function bar(float $progress): string
    {
        $filled = max(0, min(10, (int) floor($progress * 10)));

        return str_repeat('█', $filled) . str_repeat('░', 10 - $filled);
    }

    /** @param array<string, mixed> $args */
    public static function searchCall(array $args, Theme $theme): Text
    {
        $queries = WebTools::queries($args);
        $title = $theme->fg('toolTitle', $theme->bold('search '));

        if ($queries === []) {
            return new Text($title . $theme->fg('error', '(no query)'), 0, 0);
        }

        if (count($queries) === 1) {
            return new Text($title . $theme->fg('accent', "\"{$queries[0]}\""), 0, 0);
        }

        $lines = [$title . $theme->fg('accent', count($queries) . ' queries')];

        foreach (array_slice($queries, 0, 5) as $query) {
            $lines[] = $theme->fg('muted', "  \"{$query}\"");
        }

        if (count($queries) > 5) {
            $lines[] = $theme->fg('muted', '  ... and ' . (count($queries) - 5) . ' more');
        }

        return new Text(implode("\n", $lines), 0, 0);
    }

    public static function searchResult(AgentToolResult $result, ToolRenderResultOptions $options, Theme $theme): ?Text
    {
        $details = is_array($result->details) ? $result->details : [];

        if ($options->partial) {
            $query = is_string($details['currentQuery'] ?? null) ? $details['currentQuery'] : '';
            $label = $query !== '' ? (mb_strlen($query) > 40 ? mb_substr($query, 0, 37) . '...' : $query) : (is_string($details['phase'] ?? null) ? $details['phase'] : 'searching');

            return new Text($theme->fg('accent', '[' . self::bar((float) ($details['progress'] ?? 0)) . "] {$label}"), 0, 0);
        }

        if ($options->isError || !isset($details['totalResults'])) {
            return null;
        }

        $queryInfo = ($details['queryCount'] ?? 1) === 1 ? '' : "{$details['successfulQueries']}/{$details['queryCount']} queries, ";
        $status = $theme->fg('success', "{$queryInfo}{$details['totalResults']} sources");

        if (($details['fetchId'] ?? null) !== null) {
            $status .= $theme->fg('muted', ' (content ready)');
        }

        $lines = [$status];
        $results = is_array($details['results'] ?? null) ? $details['results'] : [];

        foreach ($results as $query) {
            if (count($results) > 1) {
                $lines[] = $theme->fg('accent', "  \"{$query['query']}\"") . ($query['provider'] !== null ? $theme->fg('dim', " · {$query['provider']}") : '');
            }

            if ($query['error'] !== null) {
                $lines[] = $theme->fg('error', "    {$query['error']}");

                continue;
            }

            $shown = $options->expanded ? $query['results'] : array_slice($query['results'], 0, 3);

            foreach ($shown as $item) {
                $lines[] = $theme->fg('muted', "    {$item['title']}") . $theme->fg('dim', " — {$item['url']}");
            }

            if (!$options->expanded && count($query['results']) > 3) {
                $lines[] = $theme->fg('dim', '    … ' . (count($query['results']) - 3) . ' more');
            }
        }

        return new Text(implode("\n", $lines), 0, 0);
    }

    /** @param array<string, mixed> $args */
    public static function fetchCall(array $args, Theme $theme): Text
    {
        $urls = [...(is_array($args['urls'] ?? null) ? array_filter($args['urls'], 'is_string') : []), ...(is_string($args['url'] ?? null) ? [$args['url']] : [])];
        $title = $theme->fg('toolTitle', $theme->bold('fetch '));

        if ($urls === []) {
            return new Text($title . $theme->fg('error', '(no URL)'), 0, 0);
        }

        $first = (string) reset($urls);
        $first = mb_strlen($first) > 60 ? mb_substr($first, 0, 57) . '...' : $first;

        return new Text($title . $theme->fg('accent', $first) . (count($urls) > 1 ? $theme->fg('muted', ' +' . (count($urls) - 1) . ' more') : ''), 0, 0);
    }

    public static function fetchResult(AgentToolResult $result, ToolRenderResultOptions $options, Theme $theme): ?Text
    {
        $details = is_array($result->details) ? $result->details : [];

        if ($options->partial) {
            return new Text($theme->fg('accent', '[' . self::bar((float) ($details['progress'] ?? 0)) . '] fetching'), 0, 0);
        }

        if ($options->isError || !isset($details['successful'])) {
            return null;
        }

        if (($details['urlCount'] ?? 1) === 1) {
            $title = is_string($details['title'] ?? null) && $details['title'] !== '' ? $details['title'] : 'page';

            return new Text($theme->fg('success', $title) . $theme->fg('muted', ' (' . number_format((int) ($details['totalChars'] ?? 0)) . ' chars' . (($details['truncated'] ?? false) ? ', truncated' : '') . ')'), 0, 0);
        }

        return new Text($theme->fg('success', "{$details['successful']}/{$details['urlCount']} URLs fetched"), 0, 0);
    }

    /**
     * upstream's `updateWidget()` lines: the last ten requests, then a rule.
     *
     * @return list<string>
     */
    public static function activity(Theme $theme): array
    {
        $lines = [$theme->fg('accent', '─── Web Search Activity ' . str_repeat('─', 36))];
        $entries = Activity::entries();

        if ($entries === []) {
            $lines[] = $theme->fg('muted', '  No activity yet');
        }

        foreach ($entries as $entry) {
            $lines[] = '  ' . self::entry($entry, $theme);
        }

        $lines[] = $theme->fg('accent', str_repeat('─', 60));

        return $lines;
    }

    /** upstream's `formatEntryLine()`. @param array<string, mixed> $entry */
    private static function entry(array $entry, Theme $theme): string
    {
        $type = $entry['type'] === 'api' ? 'API' : 'GET';
        $target = $entry['type'] === 'api'
            ? '"' . mb_substr((string) ($entry['query'] ?? ''), 0, 28) . '"'
            : mb_substr((string) preg_replace('#^https?://#', '', (string) ($entry['url'] ?? '')), 0, 30);
        $duration = sprintf('%.1fs', ($entry['endTime'] ?? microtime(true)) - $entry['startTime']);

        [$status, $indicator] = match (true) {
            isset($entry['error']) => ['err', $theme->fg('error', '✗')],
            $entry['status'] === null => ['...', $theme->fg('warning', '⋯')],
            $entry['status'] === 0 => ['abort', $theme->fg('muted', '○')],
            default => [(string) $entry['status'], $entry['status'] >= 200 && $entry['status'] < 300 ? $theme->fg('success', '✓') : $theme->fg('error', '✗')],
        };

        return str_pad($type, 4) . ' ' . self::pad($target, 32) . ' ' . str_pad($status, 5, ' ', STR_PAD_LEFT) . ' ' . str_pad($duration, 5, ' ', STR_PAD_LEFT) . " {$indicator}";
    }

    private static function pad(string $text, int $width): string
    {
        return $text . str_repeat(' ', max(0, $width - mb_strwidth($text)));
    }
}
