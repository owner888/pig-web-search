<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Theme\Themes;
use PigWebSearch\Activity;
use PigWebSearch\Render;

/** upstream's progress bar and activity lines. */
final class RenderTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Themes::initTheme('dark');
    }

    public function testTheBarFillsInTenths(): void
    {
        $this->assertSame('░░░░░░░░░░', Render::bar(0.0));
        $this->assertSame('█████░░░░░', Render::bar(0.5));
        $this->assertSame('██████████', Render::bar(1.0));
    }

    public function testASearchInProgressIsTheBarAndTheQuery(): void
    {
        $theme = Themes::theme();
        $partial = new AgentToolResult([new TextContent('')], ['phase' => 'search', 'progress' => 0.5, 'currentQuery' => str_repeat('q', 50)]);
        $line = Render::searchResult($partial, new ToolRenderResultOptions(partial: true), $theme)?->render(120)[0] ?? '';

        $this->assertStringContainsString('[█████░░░░░] ' . str_repeat('q', 37) . '...', preg_replace('/\e\[[0-9;]*m/', '', $line));
    }

    public function testTheActivityWidgetListsEachRequest(): void
    {
        Activity::clear();
        Activity::complete(Activity::start(['type' => 'api', 'query' => 'php fibers']), 200);
        Activity::error(Activity::start(['type' => 'fetch', 'url' => 'https://example.com/page']), 'timeout');
        $lines = array_map(static fn (string $line): string => (string) preg_replace('/\e\[[0-9;]*m/', '', $line), Render::activity(Themes::theme()));

        $this->assertStringStartsWith('─── Web Search Activity', $lines[0]);
        $this->assertMatchesRegularExpression('/^  API  "php fibers" +200 +\d\.\ds ✓$/u', $lines[1]);
        $this->assertMatchesRegularExpression('/^  GET  example\.com\/page +err +\d\.\ds ✗$/u', $lines[2]);
    }
}
