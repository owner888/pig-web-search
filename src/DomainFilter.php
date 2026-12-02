<?php

declare(strict_types=1);

namespace PigWebSearch;

/**
 * upstream's `domainFilter` handling (`domain-filter-normalization.ts` and each provider's copy):
 * `example.com` keeps only that site's results, `-example.com` drops them; a scheme, a path, a
 * port and a leading `www.` or `*.` are not part of the domain.
 */
final class DomainFilter
{
    /**
     * @param list<string> $allowed
     * @param list<string> $blocked
     */
    private function __construct(public readonly array $allowed, public readonly array $blocked)
    {
    }

    /** @param list<string>|null $filter */
    public static function from(?array $filter): self
    {
        $allowed = [];
        $blocked = [];

        foreach ($filter ?? [] as $raw) {
            if (!is_string($raw)) {
                continue;
            }

            $domain = self::normalize($raw);

            if ($domain === null) {
                continue;
            }

            if (str_starts_with(trim($raw), '-')) {
                $blocked[] = $domain;
            } else {
                $allowed[] = $domain;
            }
        }

        return new self(array_values(array_unique($allowed)), array_values(array_unique($blocked)));
    }

    public static function normalize(string $raw): ?string
    {
        $value = strtolower(trim(ltrim(trim($raw), '-')));
        $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = (string) preg_replace('#[/?\#].*$#', '', $value);
        $value = (string) preg_replace('#:\d+$#', '', $value);
        $value = (string) preg_replace('#^(\*\.|www\.)#', '', $value);
        $value = trim($value, '.');

        return $value === '' || !str_contains($value, '.') ? null : $value;
    }

    public function isEmpty(): bool
    {
        return $this->allowed === [] && $this->blocked === [];
    }

    public function matches(string $url): bool
    {
        if ($this->isEmpty()) {
            return true;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $hostMatches = static fn (string $domain): bool => $host === $domain || str_ends_with($host, ".{$domain}");

        if ($this->allowed !== [] && array_filter($this->allowed, $hostMatches) === []) {
            return false;
        }

        return array_filter($this->blocked, $hostMatches) === [];
    }
}
