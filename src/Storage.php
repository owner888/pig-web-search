<?php

declare(strict_types=1);

namespace PigWebSearch;

/**
 * upstream's `storage.ts`, for this process: what `web_search` and `fetch_content` stored by
 * `responseId`, for `get_search_content` to page through. The fifty newest are kept.
 *
 * Narrower than upstream on purpose: upstream also writes each result into the session so a
 * resumed conversation can still read it; here a result lives as long as the process does, and a
 * resumed conversation searches again.
 *
 * @phpstan-type StoredSearch array{id: string, type: 'search', timestamp: int, queries: list<array{query: string, answer: string, results: list<array{title: string, url: string, snippet: string}>, error: ?string, provider: ?string}>}
 * @phpstan-type StoredFetch array{id: string, type: 'fetch', timestamp: int, urls: list<array{url: string, title: string, content: string, error: ?string}>}
 */
final class Storage
{
    private const int MAX_ENTRIES = 50;

    /** @var array<string, StoredSearch|StoredFetch> */
    private static array $results = [];

    public static function id(): string
    {
        return bin2hex(random_bytes(6));
    }

    /** @param StoredSearch|StoredFetch $data */
    public static function store(array $data): void
    {
        self::$results[$data['id']] = $data;

        while (count(self::$results) > self::MAX_ENTRIES) {
            array_shift(self::$results);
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
}
