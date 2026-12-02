<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

/**
 * upstream's `exa.ts`. With `exaApiKey` (or `EXA_API_KEY`) it is Exa's search API; without one,
 * Exa's free hosted MCP endpoint — `web_search_exa` for a plain search, `web_search_advanced_exa`
 * when a filter, a category or the pages are asked for, the basic tool again (with the filters
 * written into the query) when the advanced one is refused. The free endpoint answers a rate limit
 * with a 200 and a flag; both are errors that name the key.
 */
final class Exa extends Provider
{
    private const string MCP_URL = 'https://mcp.exa.ai/mcp';
    private const string API_URL = 'https://api.exa.ai/search';
    private const string BASIC_TOOL = 'web_search_exa';
    private const string ADVANCED_TOOL = 'web_search_advanced_exa';

    public function name(): string
    {
        return 'exa';
    }

    public function label(): string
    {
        return 'Exa';
    }

    /** Always: without a key there is the free MCP endpoint. */
    public function available(): bool
    {
        return true;
    }

    protected function run(string $query, array $options): array
    {
        $key = $this->config->key('exaApiKey');

        return $key !== null ? $this->api($query, $options, $key) : $this->mcp($query, $options);
    }

    /** @param array<string, mixed> $options */
    private function api(string $query, array $options, string $key): array
    {
        $body = [
            'query' => $query,
            'numResults' => self::count($options['numResults'] ?? null),
            'type' => 'auto',
            'contents' => ['text' => ['maxCharacters' => ($options['includeContent'] ?? false) ? 50_000 : 3_000]],
            ...self::filters($options),
        ];

        if (is_string($options['category'] ?? null) && $options['category'] !== '') {
            $body['category'] = $options['category'];
        }

        $data = $this->json($this->send('POST', self::API_URL, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-api-key' => $key,
        ], (string) json_encode($body), $options['signal'] ?? null), $key);

        return self::fromResults(is_array($data['results'] ?? null) ? $data['results'] : [], (bool) ($options['includeContent'] ?? false));
    }

    /** @param array<string, mixed> $options */
    private function mcp(string $query, array $options): array
    {
        $signal = $options['signal'] ?? null;
        $basic = ['query' => self::mcpQuery($query, $options), 'numResults' => self::count($options['numResults'] ?? null)];
        $filtered = ($options['includeContent'] ?? false) || ($options['recencyFilter'] ?? null) !== null
            || ($options['domainFilter'] ?? []) !== [] || ($options['category'] ?? null) !== null;

        if (!$filtered) {
            return $this->parse($this->call(self::BASIC_TOOL, $basic, $signal), $options);
        }

        try {
            $text = $this->call(self::ADVANCED_TOOL, [
                'query' => $query,
                'numResults' => self::count($options['numResults'] ?? null),
                ...self::filters($options),
                ...(is_string($options['category'] ?? null) ? ['category' => $options['category']] : []),
                'enableHighlights' => true,
                'textMaxCharacters' => ($options['includeContent'] ?? false) ? 50_000 : 3_000,
            ], $signal);
        } catch (\Throwable $error) {
            if ($signal?->aborted() === true) {
                throw $error;
            }

            // "The basic tool ignores every argument except query/numResults, so the filters
            // degrade into the query text."
            return $this->parse($this->call(self::BASIC_TOOL, $basic, $signal), $options);
        }

        return $this->parse($text, $options);
    }

    /**
     * upstream's `callExaMcp()`: one `tools/call`, the answer read from the event stream's `data:`
     * lines or as plain JSON.
     *
     * @param array<string, mixed> $arguments
     */
    private function call(string $tool, array $arguments, ?\Pig\Async\AbortSignal $signal): string
    {
        $response = $this->send('POST', self::MCP_URL . '?tools=' . $tool, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'x-exa-source' => 'pig-web-search',
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]), $signal);
        $body = $response->body->all();
        $where = \PigWebSearch\Config::path();

        if ($response->status === 429) {
            throw new \RuntimeException("Exa MCP rate limit reached (429). Add \"exaApiKey\" to {$where} for unthrottled Exa search: " . mb_substr($body, 0, 200));
        }

        if ($response->status < 200 || $response->status >= 300) {
            throw new \RuntimeException("Exa MCP error {$response->status}: " . mb_substr($body, 0, 300));
        }

        $parsed = null;

        foreach (explode("\n", $body) as $line) {
            if (str_starts_with($line, 'data:')) {
                $candidate = json_decode(trim(substr($line, 5)), true);

                if (is_array($candidate) && (isset($candidate['result']) || isset($candidate['error']))) {
                    $parsed = $candidate;

                    break;
                }
            }
        }

        if ($parsed === null) {
            $candidate = json_decode($body, true);
            $parsed = is_array($candidate) && (isset($candidate['result']) || isset($candidate['error'])) ? $candidate : null;
        }

        if ($parsed === null) {
            throw new \RuntimeException('Exa MCP returned an empty response');
        }

        if (is_array($parsed['error'] ?? null)) {
            $code = is_int($parsed['error']['code'] ?? null) ? " {$parsed['error']['code']}" : '';

            throw new \RuntimeException("Exa MCP error{$code}: " . (is_string($parsed['error']['message'] ?? null) ? $parsed['error']['message'] : 'Unknown error'));
        }

        $result = is_array($parsed['result'] ?? null) ? $parsed['result'] : [];

        if (($result['_meta']['ai.exa/rateLimited'] ?? false) === true) {
            throw new \RuntimeException("Exa's free MCP search hit its rate limit. Add \"exaApiKey\" to {$where} or set EXA_API_KEY for unthrottled Exa search.");
        }

        $text = null;

        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $item) {
            if (($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null) && trim($item['text']) !== '') {
                $text = $item['text'];

                break;
            }
        }

        if (($result['isError'] ?? false) === true) {
            throw new \RuntimeException(trim((string) $text) !== '' ? trim((string) $text) : 'Exa MCP returned an error');
        }

        if ($text === null) {
            throw new \RuntimeException('Exa MCP returned empty content');
        }

        return $text;
    }

    /**
     * upstream's `toMcpSearchResponse()`: the advanced tool answers Exa's JSON, the basic one a
     * text block of `Title:` / `URL:` / `Text:` (or `Highlights:`) records.
     *
     * @param array<string, mixed> $options
     */
    private function parse(string $text, array $options): array
    {
        $json = json_decode($text, true);

        if (is_array($json) && is_array($json['results'] ?? null)) {
            return self::fromResults($json['results'], (bool) ($options['includeContent'] ?? false));
        }

        $records = [];

        foreach (preg_split('/(?=^Title: )/m', $text) ?: [] as $block) {
            if (trim($block) === '') {
                continue;
            }

            $title = preg_match('/^Title: (.+)/m', $block, $m) === 1 ? trim($m[1]) : '';
            $url = preg_match('/^URL: (.+)/m', $block, $m) === 1 ? trim($m[1]) : '';
            $content = '';
            $textAt = strpos($block, "\nText: ");

            if ($textAt !== false) {
                $content = trim(substr($block, $textAt + 7));
            } elseif (preg_match('/\nHighlights:\s*\n/', $block, $m, PREG_OFFSET_CAPTURE) === 1) {
                $content = trim(substr($block, $m[0][1] + strlen($m[0][0])));
            }

            if ($url !== '') {
                $records[] = ['title' => $title, 'url' => $url, 'text' => trim((string) preg_replace('/\n---\s*$/', '', $content))];
            }
        }

        if ($records === []) {
            throw new \RuntimeException('Exa MCP returned no parseable results: ' . mb_substr(trim($text), 0, 200));
        }

        return self::fromResults($records, (bool) ($options['includeContent'] ?? false));
    }

    /**
     * @param list<mixed> $records Exa's results: `title`, `url`, `text` and/or `highlights`
     */
    private static function fromResults(array $records, bool $includeContent): array
    {
        $results = [];
        $inline = [];
        $answer = [];

        foreach ($records as $index => $record) {
            if (!is_array($record) || !is_string($record['url'] ?? null) || $record['url'] === '') {
                continue;
            }

            $title = is_string($record['title'] ?? null) && trim($record['title']) !== '' ? trim($record['title']) : 'Source ' . ($index + 1);
            $text = is_string($record['text'] ?? null) ? $record['text'] : (is_array($record['highlights'] ?? null) ? implode(' ', array_filter($record['highlights'], 'is_string')) : '');
            $snippet = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 500);
            $results[] = ['title' => $title, 'url' => $record['url'], 'snippet' => mb_substr($snippet, 0, 300)];

            if ($snippet !== '') {
                $answer[] = "{$snippet}\nSource: {$title} ({$record['url']})";
            }

            if ($includeContent && trim($text) !== '') {
                $inline[] = ['url' => $record['url'], 'title' => $title, 'content' => trim($text), 'error' => null];
            }
        }

        return ['answer' => implode("\n\n", $answer), 'results' => $results, ...($inline === [] ? [] : ['inlineContent' => $inline])];
    }

    /**
     * Exa's own filters: `includeDomains`/`excludeDomains` and `startPublishedDate`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function filters(array $options): array
    {
        $filter = \PigWebSearch\DomainFilter::from($options['domainFilter'] ?? null);
        $since = match ($options['recencyFilter'] ?? null) {
            'day' => '-1 day',
            'week' => '-1 week',
            'month' => '-1 month',
            'year' => '-1 year',
            default => null,
        };

        return [
            ...($filter->allowed === [] ? [] : ['includeDomains' => $filter->allowed]),
            ...($filter->blocked === [] ? [] : ['excludeDomains' => $filter->blocked]),
            ...($since === null ? [] : ['startPublishedDate' => gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime($since))]),
        ];
    }

    /**
     * upstream's `buildMcpQuery()`: for the basic tool, the filters as words of the query.
     *
     * @param array<string, mixed> $options
     */
    private static function mcpQuery(string $query, array $options): string
    {
        $parts = [$query];

        foreach ($options['domainFilter'] ?? [] as $domain) {
            if (is_string($domain) && $domain !== '') {
                $parts[] = str_starts_with($domain, '-') ? '-site:' . substr($domain, 1) : "site:{$domain}";
            }
        }

        $parts[] = match ($options['recencyFilter'] ?? null) {
            'day' => 'past 24 hours',
            'week' => 'past week',
            'month' => date('F Y'),
            'year' => date('Y'),
            default => '',
        };

        if (is_string($options['category'] ?? null)) {
            $parts[] = $options['category'];
        }

        return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
