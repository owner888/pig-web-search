<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use PigWebSearch\DomainFilter;

/** upstream's `tavily.ts`: Tavily's search with `tavilyApiKey` / `TAVILY_API_KEY`, with its basic answer. */
final class Tavily extends Provider
{
    private const string API_URL = 'https://api.tavily.com/search';

    public function name(): string
    {
        return 'tavily';
    }

    public function label(): string
    {
        return 'Tavily';
    }

    public function available(): bool
    {
        return $this->config->key('tavilyApiKey') !== null;
    }

    protected function run(string $query, array $options): array
    {
        $key = $this->config->key('tavilyApiKey') ?? throw new \RuntimeException('Tavily needs tavilyApiKey in ' . \PigWebSearch\Config::path() . ' or TAVILY_API_KEY. Get a key at https://app.tavily.com/');
        $limit = self::count($options['numResults'] ?? null);
        $include = (bool) ($options['includeContent'] ?? false);
        $filter = DomainFilter::from($options['domainFilter'] ?? null);
        $body = [
            'query' => $query,
            'search_depth' => 'basic',
            'max_results' => $limit,
            'include_answer' => 'basic',
            'include_raw_content' => $include ? 'markdown' : false,
            ...(is_string($options['recencyFilter'] ?? null) ? ['time_range' => $options['recencyFilter']] : []),
            ...($filter->allowed === [] ? [] : ['include_domains' => $filter->allowed]),
            ...($filter->blocked === [] ? [] : ['exclude_domains' => $filter->blocked]),
        ];
        $data = $this->json($this->send('POST', self::API_URL, [
            'Authorization' => "Bearer {$key}",
            'Content-Type' => 'application/json',
        ], (string) json_encode($body), $options['signal'] ?? null), $key);
        $results = [];
        $inline = [];

        foreach (is_array($data['results'] ?? null) ? $data['results'] : [] as $index => $item) {
            if (!is_array($item) || !is_string($item['url'] ?? null) || $item['url'] === '') {
                continue;
            }

            $title = is_string($item['title'] ?? null) && trim($item['title']) !== '' ? trim($item['title']) : 'Source ' . ($index + 1);
            $results[] = ['title' => $title, 'url' => $item['url'], 'snippet' => trim(is_string($item['content'] ?? null) ? $item['content'] : '')];

            if ($include && is_string($item['raw_content'] ?? null) && trim($item['raw_content']) !== '') {
                $inline[] = ['url' => $item['url'], 'title' => $title, 'content' => trim($item['raw_content']), 'error' => null];
            }

            if (count($results) >= $limit) {
                break;
            }
        }

        return [
            'answer' => is_string($data['answer'] ?? null) ? $data['answer'] : '',
            'results' => $results,
            ...($inline === [] ? [] : ['inlineContent' => $inline]),
        ];
    }
}
