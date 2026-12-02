<?php

declare(strict_types=1);

namespace PigWebSearch\Test;

use Generator;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\Http\ResponseBody;
use Pig\Async\AbortSignal;

/**
 * The web for a test: each request answered by the first route whose URL prefix it starts with —
 * `[status, body]` or `[status, body, headers]` — and kept, for what was asked.
 */
final class FakeTransport implements HttpTransport
{
    /** @var list<Request> */
    public array $asked = [];

    /** @param array<string, array{0: int, 1: string, 2?: array<string, string>}> $routes */
    public function __construct(private readonly array $routes)
    {
    }

    #[\Override]
    public function send(Request $request, ?AbortSignal $signal = null): Response
    {
        $this->asked[] = $request;

        foreach ($this->routes as $prefix => $answer) {
            if (str_starts_with($request->url, $prefix)) {
                return new Response($answer[0], 'Status', array_change_key_case($answer[2] ?? [], CASE_LOWER), new class ($answer[1]) extends ResponseBody {
                    public function __construct(private readonly string $text)
                    {
                    }

                    #[\Override]
                    public function getIterator(): Generator
                    {
                        yield $this->text;
                    }

                    #[\Override]
                    public function close(): void
                    {
                    }
                });
            }
        }

        throw new \RuntimeException("No route for {$request->url}");
    }

    /** @return list<string> */
    public function urls(): array
    {
        return array_map(static fn (Request $request): string => $request->url, $this->asked);
    }
}
