<?php

declare(strict_types=1);

namespace PigWebSearch\Search;

use Pig\Ai\Http\HttpTransport;
use PigWebSearch\Config;

/**
 * upstream's `search()` (`gemini-search.ts`): a named provider, or `auto` — the configured
 * `searchProvider`, else each provider in turn until one answers with something.
 *
 * pig's auto order is upstream's for the providers this port has — Exa (its free MCP endpoint
 * without a key), then Brave, Tavily, Jina and Perplexity where there is a key — and then
 * DuckDuckGo, **pig's own last resort**: upstream asks DuckDuckGo only when named, but this
 * package searched DuckDuckGo before it followed pi-web-access, and a search that fails while a
 * keyless service is left untried is a worse answer than its results.
 */
final class Searcher
{
    /** @var array<string, Provider> by name, in the auto order */
    private array $providers;

    public function __construct(private readonly Config $config, ?HttpTransport $http = null)
    {
        $this->providers = [];

        foreach ([new Exa($config, $http), new Brave($config, $http), new Tavily($config, $http), new Jina($config, $http), new Perplexity($config, $http), new DuckDuckGo($config, $http)] as $provider) {
            $this->providers[$provider->name()] = $provider;
        }
    }

    /** @return list<string> the names `provider` takes, `auto` first */
    public function names(): array
    {
        return ['auto', ...array_keys($this->providers)];
    }

    /**
     * The search, and the provider that answered it.
     *
     * @param array<string, mixed> $options see `Provider`
     * @return array{answer: string, results: list<array{title: string, url: string, snippet: string}>, inlineContent?: list<array{url: string, title: string, content: string, error: ?string}>, provider: string}
     */
    public function search(string $query, ?string $requested, array $options): array
    {
        $name = strtolower(trim((string) $requested));
        $name = $name === '' || $name === 'auto' ? $this->config->searchProvider() : $name;

        if ($name !== 'auto') {
            $provider = $this->providers[$name] ?? throw new \InvalidArgumentException("Unknown search provider \"{$name}\". Use auto or one of: " . implode(', ', array_keys($this->providers)));

            return [...$provider->search($query, $options), 'provider' => $name];
        }

        $errors = [];
        $firstEmpty = null;

        foreach ($this->providers as $provider) {
            if (!$provider->available()) {
                continue;
            }

            try {
                $response = [...$provider->search($query, $options), 'provider' => $provider->name()];
            } catch (\Throwable $error) {
                if (($options['signal'] ?? null)?->aborted() === true) {
                    throw $error;
                }

                $errors[] = "{$provider->label()}: {$error->getMessage()}";

                continue;
            }

            if ($response['results'] !== [] || trim($response['answer']) !== '') {
                return $response;
            }

            $firstEmpty ??= $response;
        }

        if ($firstEmpty !== null) {
            return $firstEmpty;
        }

        throw new \RuntimeException("Auto provider search failed:\n  - " . implode("\n  - ", $errors));
    }
}
