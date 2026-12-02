<?php

declare(strict_types=1);

namespace PigWebSearch;

/**
 * upstream's `ActivityMonitor` (`activity.ts`): the last ten requests the tools made — a search
 * API call or a page fetch — with their status and timing, for the activity widget
 * (`ctrl+shift+w`). One per process, as upstream's module-level `activityMonitor`.
 */
final class Activity
{
    private const int MAX_ENTRIES = 10;

    /** @var list<array{id: string, type: 'api'|'fetch', startTime: float, endTime?: float, query?: string, url?: string, status: ?int, error?: string}> */
    private static array $entries = [];

    /** @var array<int, \Closure(): void> */
    private static array $listeners = [];

    private static int $nextId = 1;
    private static int $nextListener = 1;

    /** @param array{type: 'api'|'fetch', query?: string, url?: string} $partial */
    public static function start(array $partial): string
    {
        $id = 'act-' . self::$nextId++;
        self::$entries[] = [...$partial, 'id' => $id, 'startTime' => microtime(true), 'status' => null];

        if (count(self::$entries) > self::MAX_ENTRIES) {
            array_shift(self::$entries);
        }

        self::notify();

        return $id;
    }

    /** A request that answered: its HTTP status, 0 for one that was stopped. */
    public static function complete(string $id, int $status): void
    {
        self::finish($id, ['status' => $status]);
    }

    public static function error(string $id, string $error): void
    {
        self::finish($id, ['error' => $error]);
    }

    /** @return list<array{id: string, type: 'api'|'fetch', startTime: float, endTime?: float, query?: string, url?: string, status: ?int, error?: string}> */
    public static function entries(): array
    {
        return self::$entries;
    }

    /**
     * @param \Closure(): void $listener
     * @return \Closure(): void the unsubscribe
     */
    public static function onUpdate(\Closure $listener): \Closure
    {
        $key = self::$nextListener++;
        self::$listeners[$key] = $listener;

        return static function () use ($key): void {
            unset(self::$listeners[$key]);
        };
    }

    public static function clear(): void
    {
        self::$entries = [];
        self::notify();
    }

    /** @param array<string, mixed> $fields */
    private static function finish(string $id, array $fields): void
    {
        foreach (self::$entries as $index => $entry) {
            if ($entry['id'] === $id) {
                self::$entries[$index] = [...$entry, ...$fields, 'endTime' => microtime(true)];
                self::notify();

                return;
            }
        }
    }

    private static function notify(): void
    {
        foreach (self::$listeners as $listener) {
            $listener();
        }
    }
}
