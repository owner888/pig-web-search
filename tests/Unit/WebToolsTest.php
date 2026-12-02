<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Async\Async;
use PigWebSearch\Activity;
use PigWebSearch\Config;
use PigWebSearch\Search\DuckDuckGo;
use PigWebSearch\Storage;
use PigWebSearch\Test\FakeTransport;
use PigWebSearch\WebTools;

/** The three tools against a canned web: the texts the model reads are upstream's. */
final class WebToolsTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Storage::clear();
        Activity::clear();
        DuckDuckGo::resetCooldown();
    }

    private static function duckDuckGo(string ...$titles): string
    {
        $rows = '<div class="result result--ad"><a class="result__a" href="https://ads.example/x">Ad</a></div>';

        foreach ($titles as $i => $title) {
            $target = rawurlencode("https://site{$i}.example/{$title}");
            $rows .= "<div class=\"result\"><h2><a class=\"result__a\" href=\"//duckduckgo.com/l/?uddg={$target}&amp;rut=x\">{$title}</a></h2><a class=\"result__snippet\">About {$title}.</a></div>";
        }

        return "<html><body>{$rows}</body></html>";
    }

    public function testSeveralQueriesAreSearchedReportedWithProgressAndStored(): void
    {
        $web = new FakeTransport(['https://html.duckduckgo.com/html/?q=alpha' => [200, self::duckDuckGo('alpha-one', 'alpha-two')], 'https://html.duckduckgo.com/html/?q=beta' => [200, self::duckDuckGo('beta-one')]]);
        $updates = [];

        $result = Async::run(static function () use ($web, &$updates): AgentToolResult {
            return (new WebTools(new Config(), $web))->webSearch(
                ['queries' => ['alpha', 'beta', 'alpha'], 'provider' => 'duckduckgo'],
                null,
                static function (AgentToolResult $update) use (&$updates): void {
                    $updates[] = $update->details['progress'];
                },
            );
        });
        $text = $result->content[0]->text;

        $this->assertStringStartsWith('**Providers used:** Query 1: duckduckgo; Query 2: duckduckgo', $text);
        $this->assertStringContainsString("## Query: \"alpha\"\n\nAbout alpha-one.\nSource: alpha-one (https://site0.example/alpha-one)", $text);
        $this->assertStringContainsString("**Sources:**\n1. alpha-one\n   https://site0.example/alpha-one", $text);
        $this->assertStringNotContainsString('Ad', $text, 'an ad is not a result');
        $this->assertSame(2, $result->details['queryCount'], 'a query asked twice is searched once');
        $this->assertSame(3, $result->details['totalResults']);
        $this->assertSame(1.0, max($updates), 'the bar fills');

        $id = $result->details['searchId'];
        $this->assertStringContainsString("get_search_content({ responseId: \"{$id}\", queryIndex: 0, offset: 0, limit: 30000 }) to retrieve the first bounded page; repeat with queryIndex 1 through 1.", $text);
        $stored = (new WebTools(new Config(), $web))->getSearchContent(['responseId' => $id, 'queryIndex' => 1])->content[0]->text;
        $this->assertStringStartsWith("## Results for: \"beta\"\n\n**Provider:** duckduckgo", $stored);
        $this->assertStringContainsString("### beta-one\nhttps://site0.example/beta-one\n\nAbout beta-one.", $stored);

        $this->assertSame(['api', 'api'], array_column(Activity::entries(), 'type'), 'each search is in the activity widget');
        $this->assertSame([200, 200], array_column(Activity::entries(), 'status'));
    }

    public function testAutoGoesPastAProviderThatFailsToDuckDuckGo(): void
    {
        $web = new FakeTransport(['https://mcp.exa.ai/' => [500, 'down'], 'https://html.duckduckgo.com/' => [200, self::duckDuckGo('found')]]);

        $result = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(), $web))->webSearch(['query' => 'thing']));

        $this->assertStringStartsWith('**Provider:** duckduckgo', $result->content[0]->text);
        $this->assertSame(['https://mcp.exa.ai/mcp?tools=web_search_exa', 'https://html.duckduckgo.com/html/?q=thing'], $web->urls(), 'Exa first, as upstream; DuckDuckGo is pig\'s last resort');
    }

    public function testExasFreeEndpointIsReadFromItsEventStream(): void
    {
        $block = "Title: Exa result\nURL: https://exa.example/a\nPublished: 2026-01-01\nText: Body of the page about the thing.\n---";
        $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => $block]]]]);
        $web = new FakeTransport(['https://mcp.exa.ai/' => [200, "event: message\ndata: {$payload}\n\n"]]);

        $result = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(), $web))->webSearch(['query' => 'thing', 'provider' => 'exa']));

        $this->assertStringContainsString("Body of the page about the thing.\nSource: Exa result (https://exa.example/a)", $result->content[0]->text);
        $this->assertSame('tools/call', json_decode((string) $web->asked[0]->body, true)['method']);
    }

    public function testAKeyedProviderSendsItsKeyAndNeverQuotesItBack(): void
    {
        $web = new FakeTransport(['https://api.search.brave.com/' => [401, 'bad token sk-brave-secret']]);

        $error = null;

        try {
            Async::run(static fn (): AgentToolResult => (new WebTools(new Config(['braveApiKey' => 'sk-brave-secret']), $web))->webSearch(['query' => 'x', 'provider' => 'brave']));
        } catch (\Throwable $error) {
        }

        $this->assertNull($error, 'a failed query is reported in the text, not thrown');
        $this->assertSame('sk-brave-secret', $web->asked[0]->headers['X-Subscription-Token']);
        $text = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(['braveApiKey' => 'sk-brave-secret']), $web))->webSearch(['query' => 'x', 'provider' => 'brave']))->content[0]->text;
        $this->assertStringContainsString('Error: Brave Search API error 401: bad token [redacted]', $text);
    }

    public function testAPageIsFetchedAsMarkdownPagedAndFound(): void
    {
        $paragraphs = implode('', array_map(static fn (int $i): string => "<p>Paragraph {$i} says something long enough to fill the page with words.</p>", range(1, 60)));
        $web = new FakeTransport(['https://docs.example/' => [200, "<html><head><title>The Docs</title></head><body><nav>menu</nav><article><h1>Guide</h1>{$paragraphs}<p>The needle is here.</p></article></body></html>", ['Content-Type' => 'text/html; charset=utf-8']]]);
        $tools = new WebTools(new Config(['maxInlineContentChars' => 1000]), $web);

        $result = Async::run(static fn (): AgentToolResult => $tools->fetchContent(['url' => 'https://docs.example/guide']));
        $text = $result->content[0]->text;
        $id = $result->details['responseId'];

        $this->assertStringStartsWith("# Guide\n\nParagraph 1 says", $text);
        $this->assertTrue($result->details['truncated']);
        $this->assertSame('The Docs', $result->details['title']);
        $this->assertMatchesRegularExpression('/Use get_search_content\(\{ responseId: "' . $id . '", urlIndex: 0, offset: (\d+) \}\) for the next slice\.$/', $text);

        $next = $tools->getSearchContent(['responseId' => $id, 'offset' => 900, 'limit' => 200])->content[0]->text;
        $this->assertStringContainsString('Showing chars 900-1100 of', $next);

        $found = $tools->getSearchContent(['responseId' => $id, 'findText' => 'NEEDLE'])->content[0]->text;
        $this->assertStringStartsWith('Text matches (case-insensitive)', $found);
        $this->assertStringContainsString('The needle is here.', $found);
        $this->assertStringContainsString('"NEEDLE" ×1', $found);
    }

    public function testSeveralPagesAreListedAndAPrivateAddressIsRefused(): void
    {
        $web = new FakeTransport(['https://a.example/' => [200, 'plain text body', ['Content-Type' => 'text/plain']]]);

        $result = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(), $web))->fetchContent(['urls' => ['https://a.example/notes.txt', 'http://127.0.0.1:8080/admin']]));
        $text = $result->content[0]->text;

        $this->assertStringStartsWith("## Fetched URLs\n\n- notes.txt (15 chars)\n- http://127.0.0.1:8080/admin: Error - That URL is a private or local address", $text);
        $this->assertSame(['https://a.example/notes.txt'], $web->urls(), 'nothing is sent to a local address');
        $this->assertSame(1, $result->details['successful']);
    }

    /** upstream's image fetch: a picture the model sees, with a line saying what it is; the text is what is stored. */
    public function testADirectImageIsShownToTheModel(): void
    {
        $web = new FakeTransport(['https://img.example/' => [200, "\x89PNG\r\n\x1a\npixels", ['Content-Type' => 'image/png']]]);

        $result = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(), $web))->fetchContent(['url' => 'https://img.example/chart.png']));

        $this->assertInstanceOf(\Pig\Ai\ImageContent::class, $result->content[0]);
        $this->assertSame(['image/png', base64_encode("\x89PNG\r\n\x1a\npixels")], [$result->content[0]->mimeType, $result->content[0]->data]);
        $this->assertStringStartsWith('Image (image/png, 14 bytes)', $result->content[1]->text);
        $this->assertTrue($result->details['hasImage']);
        $this->assertArrayNotHasKey('image', \PigWebSearch\Storage::get($result->details['responseId'])['urls'][0]);
    }

    /**
     * upstream's session storage: each result is written as a `web-search-results` entry, and a
     * session's entries are what `get_search_content` reads after a restore — another's are gone.
     */
    public function testResultsAreWrittenToTheSessionAndReadBack(): void
    {
        $written = [];
        Storage::persistWith(static function (array $data) use (&$written): void {
            $written[] = $data;
        });

        try {
            $web = new FakeTransport(['https://a.example/' => [200, 'kept text', ['Content-Type' => 'text/plain']]]);
            $id = Async::run(static fn (): AgentToolResult => (new WebTools(new Config(), $web))->fetchContent(['url' => 'https://a.example/x.txt']))->details['responseId'];

            $this->assertSame([[$id, 'fetch']], array_map(static fn (array $d): array => [$d['id'], $d['type']], $written));

            Storage::restore([]);
            $this->assertNull(Storage::get($id), 'another conversation does not see it');

            Storage::restore(json_decode((string) json_encode($written), true));
            $this->assertSame('kept text', (new WebTools(new Config()))->getSearchContent(['responseId' => $id])->content[0]->text);
        } finally {
            Storage::persistWith(null);
        }
    }

    public function testAStoredResultThatIsNotThereSaysSo(): void
    {
        $this->expectExceptionMessage('No stored results for responseId "nope"');
        (new WebTools(new Config()))->getSearchContent(['responseId' => 'nope']);
    }
}
