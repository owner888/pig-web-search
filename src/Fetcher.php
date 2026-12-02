<?php

declare(strict_types=1);

namespace PigWebSearch;

use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use PigWebSearch\Reader\Inspect;
use PigWebSearch\Reader\PublicUrl;

/**
 * upstream's `extractContent()` / `fetchAllContent()` (`extract.ts`), for what this port reads: a
 * web page as Markdown (the reader pig-antigravity carries, `Reader\`), text and JSON as they are,
 * a PDF through `pdftotext` when the machine has it. Up to three pages at a time, as upstream's
 * `pLimit(3)`. A private or local address is refused before any request, as upstream's
 * `ssrf-protection.ts` refuses it.
 *
 * A GitHub repository, file, folder, issue or pull request is read as GitHub (`GitHub`), and a
 * direct image comes back as the picture itself (`image`), which the model sees, as upstream's
 * `thumbnail`; pig resizes it on the way in, as it does any tool's picture.
 *
 * Not ported: video, the hosted readers (Jina Reader, Firecrawl…) and the fallback chain between
 * them — `browse_web_page` is this package's answer to a page built by JavaScript.
 *
 * @phpstan-type Extracted array{url: string, title: string, content: string, error: ?string, mimeType?: string, status?: int, duration?: int, image?: array{data: string, mimeType: string}}
 */
final class Fetcher
{
    private const float TIMEOUT_SECONDS = 30.0;
    private const int MAX_BYTES = 10 * 1024 * 1024;
    private const int CONCURRENCY = 3;

    /** upstream's `SUPPORTED_IMAGE_TYPES`: what a model is shown as a picture. */
    private const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public function __construct(private readonly ?HttpTransport $http = null, private readonly ?GitHub $github = null)
    {
    }

    /**
     * Every URL, in order, each its content or its error.
     *
     * @param list<string> $urls
     * @param (\Closure(int, int): void)|null $progress called with how many are done and how many there are
     * @return list<Extracted>
     */
    public function fetchAll(array $urls, ?AbortSignal $signal = null, ?\Closure $progress = null, bool $forceClone = false): array
    {
        $results = [];
        $done = 0;

        foreach (array_chunk($urls, self::CONCURRENCY, true) as $batch) {
            $futures = [];

            foreach ($batch as $index => $url) {
                $futures[$index] = Async::spawn(fn (): array => $this->fetch($url, $signal, $forceClone));
            }

            foreach ($futures as $index => $future) {
                $results[$index] = $future->await();
                $done++;

                if ($progress !== null) {
                    $progress($done, count($urls));
                }
            }
        }

        ksort($results);

        return array_values($results);
    }

    /** @return Extracted */
    public function fetch(string $url, ?AbortSignal $signal = null, bool $forceClone = false): array
    {
        $checked = PublicUrl::check($url);

        if (!$checked['ok']) {
            return ['url' => $url, 'title' => '', 'content' => '', 'error' => PublicUrl::MESSAGES[$checked['reason']]];
        }

        $url = $checked['url'];
        $github = ($this->github ?? new GitHub($this->http))->extract($url, $signal, $forceClone);

        if ($github !== null) {
            return $github;
        }

        $activity = Activity::start(['type' => 'fetch', 'url' => $url]);
        $started = microtime(true);

        try {
            $request = new Request('GET', $url, [
                'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,text/plain;q=0.8,application/pdf;q=0.8,*/*;q=0.5',
                'Accept-Language' => 'en-US,en;q=0.9',
            ]);
            $response = $this->http !== null ? $this->http->send($request, $signal) : (new HttpClient(self::TIMEOUT_SECONDS))->follow($request, $signal);
            $body = $response->body->all();
        } catch (\Throwable $error) {
            if ($signal?->aborted() === true) {
                Activity::complete($activity, 0);

                throw $error;
            }

            Activity::error($activity, $error->getMessage());

            return ['url' => $url, 'title' => '', 'content' => '', 'error' => $error->getMessage()];
        }

        $duration = (int) round((microtime(true) - $started) * 1000);
        Activity::complete($activity, $response->status);
        $type = strtolower(trim(explode(';', (string) $response->header('content-type'))[0]));
        $meta = ['mimeType' => $type, 'status' => $response->status, 'duration' => $duration];

        if ($response->status >= 400) {
            return ['url' => $url, 'title' => '', 'content' => '', 'error' => "HTTP {$response->status}", ...$meta];
        }

        if (strlen($body) > self::MAX_BYTES) {
            return ['url' => $url, 'title' => '', 'content' => '', 'error' => 'Response exceeds ' . (self::MAX_BYTES >> 20) . ' MB', ...$meta];
        }

        if (in_array($type, self::IMAGE_TYPES, true)) {
            $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: $url;

            return ['url' => $url, 'title' => $name, 'content' => "Image ({$type}, " . number_format(strlen($body)) . ' bytes)', 'error' => null, ...$meta, 'image' => ['data' => base64_encode($body), 'mimeType' => $type]];
        }

        try {
            [$title, $content] = $this->read($url, $type, $body);
        } catch (\Throwable $error) {
            return ['url' => $url, 'title' => '', 'content' => '', 'error' => $error->getMessage(), ...$meta];
        }

        if (trim($content) === '') {
            return ['url' => $url, 'title' => $title, 'content' => '', 'error' => 'No readable content (the page may be built by JavaScript; try browse_web_page)', ...$meta];
        }

        return ['url' => $url, 'title' => $title, 'content' => $content, 'error' => null, ...$meta];
    }

    /** @return array{0: string, 1: string} the title and the content */
    private function read(string $url, string $type, string $body): array
    {
        $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: $url;

        if ($type === 'application/pdf' || str_starts_with($body, '%PDF-')) {
            return [$name, self::pdfText($body)];
        }

        if (str_starts_with($type, 'image/') || str_starts_with($type, 'video/') || str_starts_with($type, 'audio/') || $type === 'application/octet-stream' || $type === 'application/zip') {
            throw new \RuntimeException("Unsupported content type: {$type}");
        }

        $page = Inspect::page($body, $url, $type === '' ? null : $type);
        $title = $page['metadata']['title'] ?? null;

        return [is_string($title) && $title !== '' ? $title : $name, $page['rendered']];
    }

    /** A PDF's text through poppler's `pdftotext`, which upstream's `unpdf` is in place of here. */
    private static function pdfText(string $pdf): string
    {
        $binary = trim((string) shell_exec('command -v pdftotext 2>/dev/null'));

        if ($binary === '') {
            throw new \RuntimeException('Reading a PDF needs pdftotext (poppler): brew install poppler, or apt install poppler-utils');
        }

        $in = tempnam(sys_get_temp_dir(), 'pig-pdf-');

        if ($in === false) {
            throw new \RuntimeException('Could not create a temporary file for the PDF');
        }

        try {
            file_put_contents($in, $pdf);
            $out = [];
            $code = 0;
            exec(escapeshellarg($binary) . ' -layout -enc UTF-8 ' . escapeshellarg($in) . ' - 2>&1', $out, $code);

            if ($code !== 0) {
                throw new \RuntimeException('pdftotext failed: ' . implode(' ', array_slice($out, 0, 3)));
            }

            return trim(implode("\n", $out));
        } finally {
            unlink($in);
        }
    }
}
