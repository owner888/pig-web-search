<?php

declare(strict_types=1);

namespace PigWebSearch;

use Closure;

/**
 * upstream's `storage.ts`: what `web_search` and `fetch_content` stored by `responseId`, for
 * `get_search_content` to page through — the fifty newest in memory, and each one also written to
 * the session as a `web-search-results` entry (`persistWith()`), so a resumed conversation, or the
 * branch `/tree` moves to, reads back what it had (`restore()`).
 *
 * As upstream's, the session holds what was fetched in full, so it grows by each page read.
 *
 * @phpstan-type StoredSearch array{id: string, type: 'search', timestamp: int, queries: list<array{query: string, answer: string, results: list<array{title: string, url: string, snippet: string}>, error: ?string, provider: ?string}>}
 * @phpstan-type StoredFetch array{id: string, type: 'fetch', timestamp: int, urls: list<array{url: string, title: string, content: string, error: ?string}>}
 */
final class Storage
{
    /** upstream's custom entry type, so a session pi wrote reads here and the other way round. */
    public const string ENTRY_TYPE = 'web-search-results';

    private const int MAX_ENTRIES = 50;

    /** @var array<string, StoredSearch|StoredFetch> */
    private static array $results = [];

    /** @var (Closure(array<string, mixed>): void)|null */
    private static ?Closure $persist = null;

    public static function id(): string
    {
        return bin2hex(random_bytes(6));
    }

    /** @param (Closure(array<string, mixed>): void)|null $persist what writes a result into the session */
    public static function persistWith(?Closure $persist): void
    {
        self::$persist = $persist;
    }

    /**
     * Kept, and written to the session. A run with no session to write to (`--no-session`, a
     * script) keeps it in memory only.
     *
     * @param StoredSearch|StoredFetch $data
     */
    public static function store(array $data): void
    {
        self::keep($data);

        if (self::$persist !== null) {
            try {
                (self::$persist)($data);
            } catch (\InvalidArgumentException) {
                // No session to note it in: memory only, as the docblock says.
            }
        }
    }

    /**
     * upstream's `restoreFromSession()`: what the session's branch holds, in place of what was
     * kept — on `session_start` and `session_tree`, so another conversation's results are not read
     * as this one's.
     *
     * @param iterable<mixed> $entries the `web-search-results` entries' data, oldest first
     */
    public static function restore(iterable $entries): void
    {
        self::$results = [];

        foreach ($entries as $data) {
            if (is_array($data) && is_string($data['id'] ?? null) && in_array($data['type'] ?? null, ['search', 'fetch'], true)) {
                self::keep($data);
            }
        }
    }

    /** @return StoredSearch|StoredFetch|null */
    public static function get(string $id): ?array
    {
        return self::$results[$id] ?? null;
    }

    public static function clear(): void
    {
        self::$results = [];
    }

    /** @param array<string, mixed> $data */
    private static function keep(array $data): void
    {
        unset(self::$results[$data['id']]);
        self::$results[$data['id']] = $data;

        while (count(self::$results) > self::MAX_ENTRIES) {
            array_shift(self::$results);
        }
    }
}
