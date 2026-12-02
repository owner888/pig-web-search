<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use PigWebSearch\DomainFilter;

/** upstream's `perplexity.ts` search: Perplexity's Search API with `perplexityApiKey` / `PERPLEXITY_API_KEY`. */
final class Perplexity extends Provider
{
    private const string API_URL = 'https://api.perplexity.ai/search';

    public function name(): string
    {
        return 'perplexity';
    }

    public function label(): string
    {
        return 'Perplexity';
    }

    public function available(): bool
    {
        return $this->config->key('perplexityApiKey') !== null;
    }

    protected function run(string $query, array $options): array
    {
        $key = $this->config->key('perplexityApiKey') ?? throw new \RuntimeException('Perplexity needs perplexityApiKey in ' . \PigWebSearch\Config::path() . ' or PERPLEXITY_API_KEY. Get a key at https://perplexity.ai/settings/api');
        $limit = self::count($options['numResults'] ?? null);
        $filter = DomainFilter::from($options['domainFilter'] ?? null);
        $domains = [...$filter->allowed, ...array_map(static fn (string $d): string => "-{$d}", $filter->blocked)];
        $body = [
            'query' => $query,
            'max_results' => $limit,
            'search_type' => 'fast',
            'search_context_size' => 'medium',
            ...(is_string($options['recencyFilter'] ?? null) ? ['search_recency_filter' => $options['recencyFilter']] : []),
            ...($domains === [] ? [] : ['search_domain_filter' => $domains]),
        ];
        $data = $this->json($this->send('POST', self::API_URL, [
            'Authorization' => "Bearer {$key}",
            'Content-Type' => 'application/json',
        ], (string) json_encode($body), $options['signal'] ?? null), $key);
        $results = [];

        foreach (is_array($data['results'] ?? null) ? $data['results'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['url'] ?? null) || $entry['url'] === '') {
                continue;
            }

            $results[] = [
                'title' => is_string($entry['title'] ?? null) && trim($entry['title']) !== '' ? trim($entry['title']) : 'Source ' . (count($results) + 1),
                'url' => $entry['url'],
                'snippet' => trim(is_string($entry['snippet'] ?? null) ? $entry['snippet'] : ''),
            ];

            if (count($results) >= $limit) {
                break;
            }
        }

        return ['answer' => self::answerFrom($results), 'results' => $results];
    }
}
