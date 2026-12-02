<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Async\AbortSignal;
use PigWebSearch\Activity;
use PigWebSearch\Config;

/**
 * One search service — upstream's `searchWith<Provider>()` modules, each its own subclass here.
 *
 * What a search answers is upstream's `SearchResponse`: `answer` (the provider's prose, or the
 * results written out as `snippet\nSource: title (url)`), `results` (`title`, `url`, `snippet`),
 * and `inlineContent` when the provider sent the pages along (`includeContent`).
 *
 * @phpstan-type SearchOptions array{numResults?: int|null, recencyFilter?: string|null, domainFilter?: list<string>|null, includeContent?: bool, category?: string|null, objective?: string|null, signal?: AbortSignal|null}
 * @phpstan-type SearchResponse array{answer: string, results: list<array{title: string, url: string, snippet: string}>, inlineContent?: list<array{url: string, title: string, content: string, error: ?string}>}
 */
abstract class Provider
{
    /** upstream's per-provider `SEARCH_TIMEOUT_MS`. */
    protected const float TIMEOUT_SECONDS = 30.0;

    public function __construct(protected readonly Config $config, protected readonly ?HttpTransport $http = null)
    {
    }

    /** The name `provider` and `searchProvider` take. */
    abstract public function name(): string;

    /** upstream's `providerLabel()`, for errors and the result's `**Provider:**` line. */
    abstract public function label(): string;

    /** Whether it can be asked at all — a key where it needs one. */
    abstract public function available(): bool;

    /**
     * @param SearchOptions $options
     * @return SearchResponse
     */
    abstract protected function run(string $query, array $options): array;

    /**
     * The search, logged in the activity widget as upstream's providers log it: the start, then
     * the status, or the error; a stopped one as status 0.
     *
     * @param SearchOptions $options
     * @return SearchResponse
     */
    public function search(string $query, array $options = []): array
    {
        $activity = Activity::start(['type' => 'api', 'query' => $query]);

        try {
            $response = $this->run($query, $options);
            Activity::complete($activity, 200);

            return $response;
        } catch (\Throwable $error) {
            if (($options['signal'] ?? null)?->aborted() === true) {
                Activity::complete($activity, 0);
            } else {
                Activity::error($activity, $error->getMessage());
            }

            throw $error;
        }
    }

    /** upstream's `normalizeSearchResultCount()`: 5 unless asked, at most 20. */
    public static function count(mixed $value): int
    {
        return is_int($value) || (is_float($value) && is_finite($value)) ? max(1, min(20, (int) $value)) : 5;
    }

    /**
     * The results written out as upstream's providers do for an answer of their own.
     *
     * @param list<array{title: string, url: string, snippet: string}> $results
     */
    public static function answerFrom(array $results): string
    {
        return implode("\n\n", array_map(
            static fn (array $result): string => $result['snippet'] !== ''
                ? "{$result['snippet']}\nSource: {$result['title']} ({$result['url']})"
                : "Source: {$result['title']} ({$result['url']})",
            $results,
        ));
    }

    /**
     * A request with the service's timeout, cut short by the turn's signal.
     *
     * @param array<string, string> $headers
     */
    protected function send(string $method, string $url, array $headers, ?string $body, ?AbortSignal $signal): Response
    {
        $request = new Request($method, $url, $headers, $body);

        // A transport handed in (a test's) answers as it is; pig's client follows redirects.
        return $this->http !== null ? $this->http->send($request, $signal) : (new HttpClient(static::TIMEOUT_SECONDS))->follow($request, $signal);
    }

    /**
     * A JSON answer, or the service's own words for why not — `<Label> API error <status>: …`,
     * as upstream words them, with the key taken out of anything quoted back.
     *
     * @return array<string, mixed>
     */
    protected function json(Response $response, ?string $secret = null): array
    {
        $text = $response->body->all();

        if ($response->status < 200 || $response->status >= 300) {
            $quoted = mb_substr($secret === null ? $text : str_replace($secret, '[redacted]', $text), 0, 300);

            throw new \RuntimeException("{$this->label()} API error {$response->status}: {$quoted}");
        }

        $data = json_decode($text, true);

        if (!is_array($data)) {
            throw new \RuntimeException("{$this->label()} API returned invalid JSON");
        }

        return $data;
    }

    protected static function stripHtml(string $text): string
    {
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
