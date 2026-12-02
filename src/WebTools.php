<?php

declare(strict_types=1);

namespace PigWebSearch;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use PigWebSearch\Search\Searcher;

/**
 * upstream's `WebToolCore` (`web-tool-core.ts`) for the three tools this port has: `web_search`,
 * `fetch_content` and `get_search_content`. The texts the model reads are upstream's.
 *
 * What upstream answers with `isError: true` is a thrown exception here, pig's way of saying a
 * tool failed; its message is the text upstream returns.
 */
final class WebTools
{
    public const string WEB_SEARCH = 'web_search';
    public const string FETCH_CONTENT = 'fetch_content';
    public const string GET_SEARCH_CONTENT = 'get_search_content';

    /** upstream's `runSearchQueries()`: "up to three at a time". */
    private const int SEARCH_CONCURRENCY = 3;

    private readonly Config $config;

    public function __construct(
        ?Config $config = null,
        private readonly ?HttpTransport $http = null,
        private readonly ?GitHub $github = null,
    ) {
        $this->config = $config ?? Config::load();
    }

    public function maxChars(): int
    {
        return $this->config->maxInlineContentChars();
    }

    /**
     * @param array<string, mixed> $params
     * @param (Closure(AgentToolResult): void)|null $onUpdate the progress: `phase: search`, `progress`, `currentQuery`
     */
    public function webSearch(array $params, ?AbortSignal $signal = null, ?Closure $onUpdate = null): AgentToolResult
    {
        $queries = self::queries($params);

        if ($queries === []) {
            throw new \InvalidArgumentException("Error: No query provided. Use 'query' or 'queries' parameter.");
        }

        $recency = in_array($params['recencyFilter'] ?? null, ['day', 'week', 'month', 'year'], true) ? $params['recencyFilter'] : null;
        $options = [
            'numResults' => $params['numResults'] ?? null,
            'recencyFilter' => $recency,
            'domainFilter' => is_array($params['domainFilter'] ?? null) ? array_values(array_filter($params['domainFilter'], 'is_string')) : null,
            'includeContent' => (bool) ($params['includeContent'] ?? false),
            'category' => is_string($params['category'] ?? null) ? $params['category'] : null,
            'signal' => $signal,
        ];
        $provider = is_string($params['provider'] ?? null) ? $params['provider'] : null;
        $searcher = new Searcher($this->config, $this->http);
        $completed = 0;
        $total = count($queries);
        $update = static function (string $text, string $query) use (&$completed, $total, $onUpdate): void {
            $onUpdate?->__invoke(new AgentToolResult([new TextContent($text)], ['phase' => 'search', 'progress' => (float) ($completed / $total), 'currentQuery' => $query]));
        };
        $results = [];
        $inline = [];

        foreach (array_chunk($queries, self::SEARCH_CONCURRENCY, true) as $batch) {
            $futures = [];

            foreach ($batch as $index => $query) {
                $futures[$index] = Async::spawn(static function () use ($query, $searcher, $provider, $options, $signal, &$completed, $total, $update): array {
                    $signal?->throwIfAborted();
                    $update("Searching \"{$query}\" ({$completed}/{$total} complete)...", $query);

                    try {
                        $response = $searcher->search($query, $provider, $options);

                        return [
                            'result' => ['query' => $query, 'answer' => $response['answer'], 'results' => $response['results'], 'error' => null, 'provider' => $response['provider']],
                            'inline' => $response['inlineContent'] ?? [],
                        ];
                    } catch (\Throwable $error) {
                        if ($signal?->aborted() === true) {
                            throw $error;
                        }

                        return ['result' => ['query' => $query, 'answer' => '', 'results' => [], 'error' => $error->getMessage(), 'provider' => null], 'inline' => []];
                    } finally {
                        $completed++;

                        if ($signal?->aborted() !== true) {
                            $update("Completed {$completed}/{$total} searches.", $query);
                        }
                    }
                });
            }

            foreach ($futures as $index => $future) {
                $answered = $future->await();
                $results[$index] = $answered['result'];
                array_push($inline, ...$answered['inline']);
            }
        }

        ksort($results);
        $results = array_values($results);
        $urls = [];

        foreach ($results as $result) {
            foreach ($result['results'] as $item) {
                if (!in_array($item['url'], $urls, true)) {
                    $urls[] = $item['url'];
                }
            }
        }

        // upstream fetches the pages in the background and says when they are ready; pig's tools
        // have no later message to say it in, so the call waits for them (upstream's `awaitContent`).
        $fetchId = null;

        if (($params['includeContent'] ?? false) === true && $urls !== []) {
            $covered = array_column($inline, null, 'url');
            $missing = array_values(array_filter($urls, static fn (string $url): bool => !isset($covered[$url])));
            $fetched = $missing === [] ? [] : (new Fetcher($this->http, $this->github))->fetchAll($missing, $signal);
            $byUrl = [...$covered, ...array_column($fetched, null, 'url')];
            $fetchId = Storage::id();
            Storage::store(['id' => $fetchId, 'type' => 'fetch', 'timestamp' => time(), 'urls' => array_values(array_map(static fn (string $url): array => $byUrl[$url] ?? ['url' => $url, 'title' => '', 'content' => '', 'error' => 'Not fetched'], $urls))]);
        }

        $searchId = Storage::id();
        Storage::store(['id' => $searchId, 'type' => 'search', 'timestamp' => time(), 'queries' => $results]);

        return new AgentToolResult(
            [new TextContent($this->searchText($results, $searchId, $fetchId, count($urls)))],
            [
                'queries' => $queries,
                'queryCount' => count($queries),
                'successfulQueries' => count(array_filter($results, static fn (array $r): bool => $r['error'] === null)),
                'totalResults' => array_sum(array_map(static fn (array $r): int => count($r['results']), $results)),
                'includeContent' => (bool) ($params['includeContent'] ?? false),
                'fetchId' => $fetchId,
                'searchId' => $searchId,
                'queryProviders' => array_map(static fn (array $r): array => ['query' => $r['query'], 'providers' => $r['provider'] === null ? [] : [$r['provider']]], $results),
                'results' => $results,
            ],
            structuredContent: [
                'responseId' => $searchId,
                'fetchId' => $fetchId,
                'queries' => $results,
            ],
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param (Closure(AgentToolResult): void)|null $onUpdate
     */
    public function fetchContent(array $params, ?AbortSignal $signal = null, ?Closure $onUpdate = null): AgentToolResult
    {
        $urls = [];

        foreach ([...(is_array($params['urls'] ?? null) ? $params['urls'] : []), ...(is_string($params['url'] ?? null) ? [$params['url']] : [])] as $url) {
            if (is_string($url) && trim($url) !== '' && !in_array(trim($url), $urls, true)) {
                $urls[] = trim($url);
            }
        }

        if ($urls === []) {
            throw new \InvalidArgumentException("Error: No URL provided. Use the 'url' parameter, or 'urls' for parallel fetches.");
        }

        $onUpdate?->__invoke(new AgentToolResult([new TextContent('Fetching ' . count($urls) . ' URL(s)...')], ['phase' => 'fetch', 'progress' => 0]));
        $fetched = (new Fetcher($this->http, $this->github))->fetchAll($urls, $signal, static function (int $done, int $total) use ($onUpdate): void {
            $onUpdate?->__invoke(new AgentToolResult([new TextContent("Fetched {$done}/{$total} URL(s)...")], ['phase' => 'fetch', 'progress' => (float) ($done / $total)]));
        }, ($params['forceClone'] ?? false) === true);
        $images = array_map(static fn (array $r): ?array => $r['image'] ?? null, $fetched);
        // upstream's `stripThumbnails()`: what is stored and handed to scripts is the text.
        $fetched = array_map(static function (array $r): array {
            unset($r['image']);

            return $r;
        }, $fetched);
        $responseId = Storage::id();
        Storage::store(['id' => $responseId, 'type' => 'fetch', 'timestamp' => time(), 'urls' => $fetched]);
        $successful = count(array_filter($fetched, static fn (array $r): bool => $r['error'] === null));
        $structured = ['responseId' => $responseId, 'urls' => $fetched];
        $tool = self::GET_SEARCH_CONTENT;

        if (count($urls) === 1) {
            $result = $fetched[0];

            if ($result['error'] !== null) {
                throw new \RuntimeException("Error: {$result['error']}");
            }

            $full = mb_strlen($result['content']);
            $end = self::firstSliceEnd($result['content'], $this->maxChars());
            $output = mb_substr($result['content'], 0, $end);
            $truncated = $end < $full;
            $shown = mb_substr($result['content'], 0, $end);

            if ($truncated) {
                $output .= sprintf(
                    "\n\n---\nShowing %d of %d chars, %d of %d bytes, and %d of %d lines. Use %s({ responseId: \"%s\", urlIndex: 0, offset: %d }) for the next slice.",
                    $end, $full, strlen($shown), strlen($result['content']), substr_count($shown, "\n") + 1, substr_count($result['content'], "\n") + 1, $tool, $responseId, $end,
                );
            }

            // A picture is shown to the model before its text, as upstream puts the thumbnail first.
            $content = $images[0] !== null ? [new ImageContent($images[0]['data'], $images[0]['mimeType']), new TextContent($output)] : [new TextContent($output)];

            if (!$truncated) {
                $content[] = new TextContent("\n---\nFull content is stored as responseId \"{$responseId}\". Use {$tool}({ responseId: \"{$responseId}\", urlIndex: 0, offset: 0 }) to retrieve it.");
            }

            return new AgentToolResult($content, [
                'urls' => $urls, 'urlCount' => 1, 'successful' => 1, 'totalChars' => $full, 'title' => $result['title'],
                'responseId' => $responseId, 'truncated' => $truncated, 'mimeType' => $result['mimeType'] ?? null,
                'status' => $result['status'] ?? null, 'duration' => $result['duration'] ?? null, 'hasImage' => $images[0] !== null,
            ], structuredContent: $structured);
        }

        $output = "## Fetched URLs\n\n";

        foreach ($fetched as $result) {
            $output .= $result['error'] !== null
                ? "- {$result['url']}: Error - {$result['error']}\n"
                : '- ' . ($result['title'] !== '' ? $result['title'] : $result['url']) . ' (' . mb_strlen($result['content']) . " chars)\n";
        }

        $output .= "\n---\nUse {$tool}({ responseId: \"{$responseId}\", urlIndex: 0 }) to retrieve bounded content slices.";

        if ($successful === 0) {
            throw new \RuntimeException($output);
        }

        return new AgentToolResult([new TextContent($output)], [
            'urls' => $urls, 'urlCount' => count($urls), 'successful' => $successful,
            'totalChars' => array_sum(array_map(static fn (array $r): int => mb_strlen($r['content']), $fetched)), 'responseId' => $responseId,
        ], structuredContent: $structured);
    }

    /** @param array<string, mixed> $params */
    public function getSearchContent(array $params): AgentToolResult
    {
        $id = is_string($params['responseId'] ?? null) ? $params['responseId'] : '';
        $max = $this->maxChars();
        $data = Storage::get($id) ?? throw new \RuntimeException('Error: No stored results for responseId ' . json_encode($id) . ' . Use a responseId returned by ' . self::WEB_SEARCH . ' or ' . self::FETCH_CONTENT . '.');
        $find = $params['findText'] ?? null;
        $mode = is_string($params['findMode'] ?? null) ? $params['findMode'] : null;

        if ($mode !== null && $find === null) {
            throw new \InvalidArgumentException("findMode \"{$mode}\" requires findText; provide findText or omit findMode.");
        }

        if ($mode !== null && !in_array($mode, ContentFind::MODES, true)) {
            throw new \InvalidArgumentException("Unknown findMode \"{$mode}\"; use exact, case-insensitive or fuzzy.");
        }

        if ($data['type'] === 'search') {
            $entries = array_map(static fn (array $q): array => ['label' => "\"{$q['query']}\"", 'key' => $q['query'], 'content' => $q['error'] === null ? self::fullResults($q) : null, 'error' => $q['error']], $data['queries']);
            [$indexKey, $nameKey, $noun] = ['queryIndex', 'query', 'queries'];
        } else {
            $entries = array_map(static fn (array $u): array => ['label' => $u['url'], 'key' => $u['url'], 'content' => $u['error'] === null ? $u['content'] : null, 'error' => $u['error']], $data['urls']);
            [$indexKey, $nameKey, $noun] = ['urlIndex', 'url', 'URLs'];
        }

        $index = null;

        if (is_string($params[$nameKey] ?? null)) {
            $index = array_search($params[$nameKey], array_column($entries, 'key'), true);

            if ($index === false) {
                throw new \InvalidArgumentException(ucfirst($nameKey) . ' ' . json_encode($params[$nameKey]) . " was not found for responseId \"{$id}\". Available {$noun}: " . implode(', ', array_column($entries, 'label')) . ". Use one of them or {$indexKey}.");
            }
        } elseif (isset($params[$indexKey])) {
            $index = (int) $params[$indexKey];

            if (!isset($entries[$index])) {
                throw new \InvalidArgumentException("Index {$index} is out of range for responseId \"{$id}\"; valid indexes are 0-" . (count($entries) - 1) . '.');
            }
        } elseif (count($entries) === 1) {
            $index = 0;
        }

        if ($index === null) {
            // upstream's `readAllStoredEntries()`: several entries and no index — find over all
            // of them, or list them.
            if ($find !== null) {
                $sections = [];

                foreach ($entries as $i => $entry) {
                    $sections[] = "## {$indexKey} {$i}: {$entry['label']}\n" . ($entry['content'] === null ? "Error: {$entry['error']}" : ContentFind::find($entry['content'], self::findQueries($find), $mode ?? 'case-insensitive')['text']);
                }

                return new AgentToolResult([new TextContent(mb_substr(implode("\n\n", $sections), 0, $max))], ['responseId' => $id, 'type' => $data['type']]);
            }

            $list = implode("\n", array_map(static fn (int $i, array $e): string => "{$i}: {$e['label']}" . ($e['error'] !== null ? " (error: {$e['error']})" : ' (' . mb_strlen((string) $e['content']) . ' chars)'), array_keys($entries), $entries));

            return new AgentToolResult([new TextContent("responseId \"{$id}\" holds " . count($entries) . " {$noun}:\n{$list}\n\nUse " . self::GET_SEARCH_CONTENT . "({ responseId: \"{$id}\", {$indexKey}: 0 }) to read one, or findText to search them all.")], ['responseId' => $id, 'type' => $data['type'], 'count' => count($entries)]);
        }

        $entry = $entries[$index];

        if ($entry['content'] === null) {
            throw new \RuntimeException("Error: {$entry['label']} failed: {$entry['error']}");
        }

        $content = $entry['content'];

        if ($find !== null) {
            $found = ContentFind::find($content, self::findQueries($find), $mode ?? 'case-insensitive');

            return new AgentToolResult([new TextContent($found['text'])], ['responseId' => $id, 'type' => $data['type'], $indexKey => $index, 'contentLength' => mb_strlen($content), 'matchCount' => $found['matchCount']]);
        }

        $offset = $params['offset'] ?? 0;
        $limit = $params['limit'] ?? $max;
        $length = mb_strlen($content);

        if (!is_int($offset) || $offset < 0) {
            throw new \InvalidArgumentException('Invalid offset: offset must be a non-negative integer.');
        }

        if (!is_int($limit) || $limit < 1 || $limit > $max) {
            throw new \InvalidArgumentException("Invalid limit: limit must be an integer from 1 to {$max}.");
        }

        if ($offset > $length) {
            throw new \InvalidArgumentException("Offset {$offset} is out of range for responseId \"{$id}\"; valid range is 0-{$length}.");
        }

        $end = min($length, $offset + $limit);
        $text = mb_substr($content, $offset, $end - $offset);

        if ($end < $length) {
            $text .= "\n\n---\nShowing chars {$offset}-{$end} of {$length}. Use " . self::GET_SEARCH_CONTENT . "({ responseId: \"{$id}\", {$indexKey}: {$index}, offset: {$end}, limit: {$limit} }) for the next slice.";
        }

        return new AgentToolResult([new TextContent($text)], [
            'responseId' => $id, 'type' => $data['type'], $indexKey => $index, 'contentLength' => $length,
            'offset' => $offset, 'limit' => $limit, 'nextOffset' => $end < $length ? $end : null, 'truncated' => $end < $length,
        ]);
    }

    /**
     * upstream's `normalizeQueryList()` over `queries`, or `expandQueryString()` over `query`: a
     * query that is itself a JSON list of queries is read as the list.
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    public static function queries(array $params): array
    {
        $raw = is_array($params['queries'] ?? null) ? $params['queries'] : [];

        if ($raw === [] && is_string($params['query'] ?? null)) {
            $decoded = json_decode($params['query'], true);
            $raw = is_array($decoded) && array_is_list($decoded) ? $decoded : [$params['query']];
        }

        $queries = [];

        foreach ($raw as $query) {
            if (is_string($query) && trim($query) !== '' && !in_array(trim($query), $queries, true)) {
                $queries[] = trim($query);
            }
        }

        return $queries;
    }

    /**
     * upstream's `buildSearchReturn()` text, bounded as `boundSearchPresentation()` bounds it.
     *
     * @param list<array{query: string, answer: string, results: list<array{title: string, url: string, snippet: string}>, error: ?string, provider: ?string}> $results
     */
    private function searchText(array $results, string $searchId, ?string $fetchId, int $urlCount): string
    {
        $tool = self::GET_SEARCH_CONTENT;
        $max = $this->maxChars();
        $providers = array_map(static fn (array $r): string => $r['provider'] ?? 'unknown', $results);
        $output = count($results) === 1
            ? "**Provider:** {$providers[0]}\n\n"
            : '**Providers used:** ' . implode('; ', array_map(static fn (int $i, string $p): string => 'Query ' . ($i + 1) . ": {$p}", array_keys($providers), $providers)) . "\n\n";

        foreach ($results as $result) {
            if (count($results) > 1) {
                $output .= "## Query: \"{$result['query']}\"\n\n";
            }

            $output .= ($result['error'] !== null ? "Error: {$result['error']}" : self::summary($result['results'], $result['answer'])) . "\n\n";
        }

        $guidance = '';

        if ($fetchId !== null) {
            $guidance .= "\n---\nFull content for {$urlCount} sources is ready as responseId \"{$fetchId}\". Use {$tool}({ responseId: \"{$fetchId}\", urlIndex: 0, offset: 0, limit: {$max} }) to retrieve the first bounded page.";
        }

        $guidance .= "\n---\nFull search results are stored as responseId \"{$searchId}\". Use {$tool}({ responseId: \"{$searchId}\", queryIndex: 0, offset: 0, limit: {$max} }) to retrieve the first bounded page"
            . (count($results) > 1 ? '; repeat with queryIndex 1 through ' . (count($results) - 1) : '') . '.';
        $body = trim($output);
        $room = $max - mb_strlen($guidance);

        if (mb_strlen($body) > $room) {
            $body = mb_substr($body, 0, max(0, $room - 40)) . "\n\n[Search results truncated.]";
        }

        return $body . $guidance;
    }

    /**
     * upstream's `formatSearchSummary()`.
     *
     * @param list<array{title: string, url: string, snippet: string}> $results
     */
    private static function summary(array $results, string $answer): string
    {
        if ($results === []) {
            return $answer !== '' ? "{$answer}\n\n---\n\n**Sources:**\nNo sources returned." : 'No results found.';
        }

        $sources = implode("\n\n", array_map(static fn (int $i, array $r): string => ($i + 1) . ". {$r['title']}\n   {$r['url']}", array_keys($results), $results));

        return $answer !== '' ? "{$answer}\n\n---\n\n**Sources:**\n{$sources}" : $sources;
    }

    /**
     * upstream's `formatFullResults()`.
     *
     * @param array{query: string, answer: string, results: list<array{title: string, url: string, snippet: string}>, provider: ?string} $query
     */
    private static function fullResults(array $query): string
    {
        $output = "## Results for: \"{$query['query']}\"\n\n";

        if ($query['provider'] !== null) {
            $output .= "**Provider:** {$query['provider']}\n\n";
        }

        if ($query['answer'] !== '') {
            $output .= "{$query['answer']}\n\n---\n\n";
        }

        foreach ($query['results'] as $result) {
            $output .= "### {$result['title']}\n{$result['url']}" . ($result['snippet'] !== '' ? "\n\n{$result['snippet']}" : '') . "\n\n";
        }

        return $output;
    }

    /** upstream's `initialContentSlice()` end: the limit, or the line break before it when one is in the last fifth. */
    private static function firstSliceEnd(string $content, int $max): int
    {
        $length = mb_strlen($content);

        if ($length <= $max) {
            return $length;
        }

        $break = mb_strrpos(mb_substr($content, 0, $max), "\n");

        return $break !== false && $break >= (int) floor($max * 0.8) ? $break + 1 : $max;
    }

    /** @return list<string> */
    private static function findQueries(mixed $find): array
    {
        return array_values(array_filter(is_array($find) ? $find : [$find], static fn (mixed $q): bool => is_string($q) && trim($q) !== ''));
    }
}
