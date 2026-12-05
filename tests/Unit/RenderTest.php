<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\ToolRenderContext;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Theme\Themes;
use PigWebSearch\Activity;
use PigWebSearch\Render;

/** upstream's result lines and activity widget. */
final class RenderTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Themes::initTheme('dark');
    }

    /** pig draws the bar from `details.progress` (and `pig web` too), so while it runs there is nothing to draw here. */
    public function testWhileItRunsTheBarIsLeftToPig(): void
    {
        $theme = Themes::theme();
        $partial = new AgentToolResult([new TextContent('Searching "q" (0/1 complete)...')], ['phase' => 'search', 'progress' => 0.5, 'currentQuery' => 'q']);

        $context = new ToolRenderContext([], 'fixture', static fn () => null, null, new \stdClass(), sys_get_temp_dir(), true, true, true, false, false, false, null, 1, null);
        $this->assertNull(Render::searchResult($partial, new ToolRenderResultOptions(isPartial: true), $theme, $context));
        $this->assertNull(Render::fetchResult($partial, new ToolRenderResultOptions(isPartial: true), $theme, $context));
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
