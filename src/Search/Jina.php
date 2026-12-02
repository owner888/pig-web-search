<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use PigWebSearch\DomainFilter;

/**
 * upstream's `jina-search.ts`: `s.jina.ai` with `jinaApiKey` / `JINA_API_KEY`. Kept domains go as
 * `site` parameters, dropped ones and the recency into the query, as upstream sends them.
 */
final class Jina extends Provider
{
    private const string API_URL = 'https://s.jina.ai/';

    public function name(): string
    {
        return 'jina';
    }

    public function label(): string
    {
        return 'Jina Search';
    }

    public function available(): bool
    {
        return $this->config->key('jinaApiKey') !== null;
    }

    protected function run(string $query, array $options): array
    {
        $key = $this->config->key('jinaApiKey') ?? throw new \RuntimeException('Jina Search needs jinaApiKey in ' . \PigWebSearch\Config::path() . ' or JINA_API_KEY. Get a key at https://jina.ai/api-dashboard');
        $limit = self::count($options['numResults'] ?? null);
        $filter = DomainFilter::from($options['domainFilter'] ?? null);
        $recency = is_string($options['recencyFilter'] ?? null) ? " published in the past {$options['recencyFilter']}" : '';
        $constrained = trim(trim($query) . implode('', array_map(static fn (string $d): string => " -site:{$d}", $filter->blocked)) . $recency);
        $url = self::API_URL . rawurlencode($constrained) . '?count=' . $limit . implode('', array_map(static fn (string $d): string => '&site=' . rawurlencode($d), $filter->allowed));
        $data = $this->json($this->send('GET', $url, ['Accept' => 'application/json', 'Authorization' => "Bearer {$key}"], null, $options['signal'] ?? null), $key);
        $results = [];
        $inline = [];
        $seen = [];

        foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $item) {
            $link = is_array($item) && is_string($item['url'] ?? null) ? trim($item['url']) : '';

            if ($link === '' || isset($seen[$link]) || !$filter->matches($link)) {
                continue;
            }

            $seen[$link] = true;
            $title = is_string($item['title'] ?? null) && trim($item['title']) !== '' ? trim($item['title']) : 'Source ' . (count($results) + 1);
            $results[] = ['title' => $title, 'url' => $link, 'snippet' => trim((string) preg_replace('/\s+/u', ' ', is_string($item['description'] ?? null) ? $item['description'] : ''))];

            if (($options['includeContent'] ?? false) && is_string($item['content'] ?? null) && trim($item['content']) !== '') {
                $inline[] = ['url' => $link, 'title' => $title, 'content' => trim($item['content']), 'error' => null];
            }

            if (count($results) >= $limit) {
                break;
            }
        }

        return ['answer' => self::answerFrom($results), 'results' => $results, ...($inline === [] ? [] : ['inlineContent' => $inline])];
    }
}
