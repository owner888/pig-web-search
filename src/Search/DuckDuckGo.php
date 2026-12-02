<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use PigWebSearch\DomainFilter;
use PigWebSearch\Reader\Document;

/**
 * upstream's `duckduckgo.ts`: DuckDuckGo's HTML endpoint, no key. Ads are skipped, links come
 * back through `uddg`, and a bot check (a 202, or the challenge page) is an error and a pause:
 * nothing is sent to DuckDuckGo for ten minutes after one, so the block can clear.
 */
final class DuckDuckGo extends Provider
{
    private const string SEARCH_URL = 'https://html.duckduckgo.com/html/';
    private const float COOLDOWN_SECONDS = 600.0;

    private static float $pausedUntil = 0.0;

    public function name(): string
    {
        return 'duckduckgo';
    }

    public function label(): string
    {
        return 'DuckDuckGo';
    }

    public function available(): bool
    {
        return true;
    }

    /** For tests: forget a bot check. */
    public static function resetCooldown(): void
    {
        self::$pausedUntil = 0.0;
    }

    protected function run(string $query, array $options): array
    {
        $remaining = self::$pausedUntil - microtime(true);

        if ($remaining > 0) {
            throw new \RuntimeException(sprintf('DuckDuckGo showed a bot check recently; not retrying for %d min so the block can clear (rate limited); use another search provider', (int) ceil($remaining / 60)));
        }

        $response = $this->send('GET', self::SEARCH_URL . '?q=' . rawurlencode($query), [
            'Accept' => 'text/html',
            'User-Agent' => 'Mozilla/5.0 (compatible; pig-web-search/1.0; +https://github.com/owner888/pig-web-search)',
        ], null, $options['signal'] ?? null);

        $html = $response->body->all();

        if ($response->status !== 200 && $response->status !== 202) {
            throw new \RuntimeException("DuckDuckGo search error {$response->status}: " . mb_substr($html, 0, 300));
        }

        $document = Document::parse($html);

        if ($response->status === 202 || Document::first($document, '//*[' . Document::hasClass('anomaly-modal__box') . '] | //*[@id="challenge-form"]') !== null) {
            self::$pausedUntil = microtime(true) + self::COOLDOWN_SECONDS;

            throw new \RuntimeException("DuckDuckGo answered with a bot check ({$response->status}); use another search provider");
        }

        $filter = DomainFilter::from($options['domainFilter'] ?? null);
        $limit = self::count($options['numResults'] ?? null);
        $results = [];
        $parseable = 0;

        foreach (Document::select($document, '//*[' . Document::hasClass('result') . ']') as $container) {
            if (str_contains(' ' . ($container->getAttribute('class')) . ' ', ' result--ad ')) {
                continue;
            }

            $anchor = Document::first($container, './/a[' . Document::hasClass('result__a') . ']');
            $title = trim($anchor?->textContent ?? '');
            $url = self::decode(trim($anchor?->getAttribute('href') ?? ''));

            if ($title === '' || $url === null) {
                continue;
            }

            $parseable++;

            if (!$filter->matches($url)) {
                continue;
            }

            $snippet = trim(Document::first($container, './/*[' . Document::hasClass('result__snippet') . ']')?->textContent ?? '');
            $results[] = ['title' => $title, 'url' => $url, 'snippet' => (string) preg_replace('/\s+/u', ' ', $snippet)];

            if (count($results) >= $limit) {
                break;
            }
        }

        if ($parseable === 0 && Document::first($document, '//*[' . Document::hasClass('no-results__message') . ']') === null) {
            throw new \RuntimeException('DuckDuckGo returned no parseable results (invalid response)');
        }

        return ['answer' => self::answerFrom($results), 'results' => $results];
    }

    /** upstream's `decodeResultUrl()`: the `uddg` destination, an http(s) URL or nothing. */
    private static function decode(string $href): ?string
    {
        if ($href === '') {
            return null;
        }

        if (str_starts_with($href, '//')) {
            $href = 'https:' . $href;
        } elseif (str_starts_with($href, '/')) {
            $href = 'https://duckduckgo.com' . $href;
        }

        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $destination = is_string($query['uddg'] ?? null) ? $query['uddg'] : $href;
        $scheme = strtolower((string) parse_url($destination, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $destination : null;
    }
}
