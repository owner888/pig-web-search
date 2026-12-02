<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use PigWebSearch\DomainFilter;

/**
 * upstream's `brave.ts`: Brave's web search API with `braveApiKey` / `BRAVE_API_KEY`. A domain
 * filter goes into the query as `site:` words and asks for twenty, kept to the filter here; a 429
 * is retried once after the wait Brave names.
 */
final class Brave extends Provider
{
    private const string API_URL = 'https://api.search.brave.com/res/v1/web/search';

    public function name(): string
    {
        return 'brave';
    }

    public function label(): string
    {
        return 'Brave Search';
    }

    public function available(): bool
    {
        return $this->config->key('braveApiKey') !== null;
    }

    protected function run(string $query, array $options): array
    {
        $key = $this->config->key('braveApiKey') ?? throw new \RuntimeException('Brave Search needs braveApiKey in ' . \PigWebSearch\Config::path() . ' or BRAVE_API_KEY. Get a key at https://brave.com/search/api/');
        $limit = self::count($options['numResults'] ?? null);
        $filter = DomainFilter::from($options['domainFilter'] ?? null);
        $words = [$query, ...array_map(static fn (string $d): string => "site:{$d}", $filter->allowed), ...array_map(static fn (string $d): string => "-site:{$d}", $filter->blocked)];
        $params = ['q' => implode(' ', $words), 'count' => (string) ($filter->isEmpty() ? $limit : 20)];
        $freshness = ['day' => 'pd', 'week' => 'pw', 'month' => 'pm', 'year' => 'py'][$options['recencyFilter'] ?? ''] ?? null;

        if ($freshness !== null) {
            $params['freshness'] = $freshness;
        }

        $headers = ['X-Subscription-Token' => $key, 'Accept' => 'application/json'];
        $url = self::API_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $response = $this->send('GET', $url, $headers, null, $options['signal'] ?? null);

        if ($response->status === 429) {
            $wait = (float) ($response->header('retry-after') ?? '1');
            \Pig\Async\Async::delay(max(0.5, min(10.0, $wait)));
            $response = $this->send('GET', $url, $headers, null, $options['signal'] ?? null);
        }

        $data = $this->json($response, $key);
        $results = [];

        foreach (is_array($data['web']['results'] ?? null) ? $data['web']['results'] : [] as $item) {
            if (!is_array($item) || !is_string($item['url'] ?? null) || $item['url'] === '' || !$filter->matches($item['url'])) {
                continue;
            }

            $title = self::stripHtml(is_string($item['title'] ?? null) ? $item['title'] : '');
            $results[] = ['title' => $title !== '' ? $title : $item['url'], 'url' => $item['url'], 'snippet' => self::stripHtml(is_string($item['description'] ?? null) ? $item['description'] : '')];

            if (count($results) >= $limit) {
                break;
            }
        }

        return ['answer' => self::answerFrom($results), 'results' => $results];
    }
}
