<?php

declare(strict_types=1);

namespace PigWebSearch;

/**
 * upstream's `web-search.json`: `~/.pig/agent/web-search.json` (in the agent directory pig uses,
 * `PIG_CODING_AGENT_DIR` included), each key also readable from the environment.
 *
 * ```json
 * {
 *   "searchProvider": "auto",
 *   "exaApiKey": "…", "braveApiKey": "…", "tavilyApiKey": "…", "jinaApiKey": "…", "perplexityApiKey": "…",
 *   "maxInlineContentChars": 30000,
 *   "shortcuts": {"activity": "ctrl+shift+w"}
 * }
 * ```
 */
final class Config
{
    /** upstream's `DEFAULT_MAX_INLINE_CONTENT_CHARS`, and the bounds it clamps a setting to. */
    public const int DEFAULT_MAX_INLINE_CONTENT_CHARS = 30_000;
    private const int MIN_INLINE_CONTENT_CHARS = 1_000;
    private const int MAX_INLINE_CONTENT_CHARS = 200_000;

    /** The environment variable each key falls back to, as upstream reads them. */
    private const array ENV = [
        'exaApiKey' => 'EXA_API_KEY',
        'braveApiKey' => 'BRAVE_API_KEY',
        'tavilyApiKey' => 'TAVILY_API_KEY',
        'jinaApiKey' => 'JINA_API_KEY',
        'perplexityApiKey' => 'PERPLEXITY_API_KEY',
    ];

    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values = [])
    {
    }

    public static function path(): string
    {
        return \Pig\CodingAgent\Config::home() . '/web-search.json';
    }

    /**
     * The file as it is now. A file that is not JSON is a mistake to say, not a reason to search
     * with nothing configured: it throws, and the tool reports it.
     */
    public static function load(?string $path = null): self
    {
        $path ??= self::path();

        if (!is_file($path)) {
            return new self();
        }

        $raw = (string) file_get_contents($path);
        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            throw new \RuntimeException("{$path} is not a JSON object: " . json_last_error_msg());
        }

        return new self($decoded);
    }

    /** A key's value — the file's, then its environment variable's — or null when neither has one. */
    public function key(string $name): ?string
    {
        $value = $this->values[$name] ?? null;

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        $env = self::ENV[$name] ?? null;
        $fromEnv = $env === null ? false : getenv($env);

        return is_string($fromEnv) && trim($fromEnv) !== '' ? trim($fromEnv) : null;
    }

    /** `searchProvider`, the provider an omitted or `auto` one means; `auto` by default. */
    public function searchProvider(): string
    {
        $value = $this->values['searchProvider'] ?? null;

        return is_string($value) && trim($value) !== '' ? strtolower(trim($value)) : 'auto';
    }

    public function maxInlineContentChars(): int
    {
        $value = $this->values['maxInlineContentChars'] ?? null;

        if (!is_int($value) || $value < self::MIN_INLINE_CONTENT_CHARS) {
            return self::DEFAULT_MAX_INLINE_CONTENT_CHARS;
        }

        return min($value, self::MAX_INLINE_CONTENT_CHARS);
    }

    /** upstream's `shortcuts.activity`, `ctrl+shift+w` by default. */
    public function activityShortcut(): string
    {
        $value = $this->values['shortcuts']['activity'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : 'ctrl+shift+w';
    }
}
