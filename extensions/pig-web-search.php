<?php

declare(strict_types=1);

use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\CustomEntry;
use PigWebSearch\Activity;
use PigWebSearch\Config;
use PigWebSearch\HeadlessBrowser;
use PigWebSearch\Render;
use PigWebSearch\Search\Searcher;
use PigWebSearch\Storage;
use PigWebSearch\WebTools;
use Pig\Tui\Components\Text;

/*
 * pig-web-search — a PHP port of pi-web-access (github.com/nicobailon/pi-web-access): `web_search`
 * (Exa's free endpoint, DuckDuckGo, and Brave, Tavily, Jina and Perplexity with a key — several
 * queries at once, with upstream's progress bar), `fetch_content` (pages as Markdown, PDFs through
 * pdftotext), `get_search_content` (paging and finding through what those two stored), the activity
 * widget (`ctrl+shift+w`), and pig's own `browse_web_page` (the live DOM from a headless Chrome)
 * and `/search <query>`.
 *
 * The file is named after the extension because pig names an extension by its file: settings
 * that say `"disabledExtensions": ["pig-web-search"]` from the days it was bundled with pig still
 * reach it.
 *
 * A package installed from git is not run through Composer, so nothing autoloads its classes;
 * this registers the loader for the package's own namespace, once.
 */
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PigWebSearch\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 13)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

return function (ExtensionApi $pig): void {
    // The configuration is read on each call, so a key added to web-search.json is used at once.
    $tools = static fn (): WebTools => new WebTools(Config::load());
    $providers = implode(', ', (new Searcher(new Config()))->names());

    // Tool: web_search — upstream's description, parameters and progress
    $pig->registerTool(new ToolDefinition(
        name: WebTools::WEB_SEARCH,
        label: 'Web Search',
        description: 'Search the web for sources or answers. Full results are stored for ' . WebTools::GET_SEARCH_CONTENT . ' by responseId. Prefer 2-4 varied queries.',
        parameters: [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string'],
                'queries' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Run concurrently (up to three at a time); vary the angle'],
                'numResults' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Default 5'],
                'includeContent' => ['type' => 'boolean', 'description' => 'Also fetch full page content'],
                'recencyFilter' => ['type' => 'string', 'enum' => ['day', 'week', 'month', 'year']],
                'domainFilter' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Prefix - to exclude'],
                'category' => ['type' => 'string', 'description' => 'Exa only, e.g. news'],
                'provider' => ['type' => 'string', 'description' => "Default auto; one of {$providers}"],
            ],
        ],
        execute: static function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx) use ($tools): AgentToolResult {
            return $tools()->webSearch($params, $signal, $onUpdate);
        },
        renderCall: static fn (array $args, $theme): ?Text => Render::searchCall($args, $theme),
        renderResult: static fn (AgentToolResult $result, $options, $theme, $context): ?Text => Render::searchResult($result, $options, $theme, $context),
        promptSnippet: 'Web research. Prefer {queries:[...]} with 2-4 varied angles; omit provider unless overriding the default.',
    ));

    // Tool: fetch_content
    $pig->registerTool(new ToolDefinition(
        name: WebTools::FETCH_CONTENT,
        label: 'Fetch Content',
        description: 'Fetch web pages, PDFs, GitHub repos and direct images. Content is stored for ' . WebTools::GET_SEARCH_CONTENT
            . ' by responseId. For a page built by JavaScript that comes back empty, use browse_web_page.',
        parameters: [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string'],
                'urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                'forceClone' => ['type' => 'boolean', 'description' => 'Clone GitHub repos over the size limit'],
            ],
        ],
        execute: static function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx) use ($tools): AgentToolResult {
            return $tools()->fetchContent($params, $signal, $onUpdate);
        },
        renderCall: static fn (array $args, $theme): ?Text => Render::fetchCall($args, $theme),
        renderResult: static fn (AgentToolResult $result, $options, $theme, $context): ?Text => Render::fetchResult($result, $options, $theme, $context),
        promptSnippet: 'Use to fetch URL content, direct images, and GitHub repos.',
    ));

    // Tool: get_search_content
    $pig->registerTool(new ToolDefinition(
        name: WebTools::GET_SEARCH_CONTENT,
        label: 'Get Search Content',
        description: 'Page through or search stored content from ' . WebTools::WEB_SEARCH . ' and ' . WebTools::FETCH_CONTENT . ' by responseId.',
        parameters: [
            'type' => 'object',
            'properties' => [
                'responseId' => ['type' => 'string'],
                'query' => ['type' => 'string'],
                'queryIndex' => ['type' => 'integer', 'minimum' => 0],
                'url' => ['type' => 'string'],
                'urlIndex' => ['type' => 'integer', 'minimum' => 0],
                'offset' => ['type' => 'integer', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Characters, default the maximum'],
                'findText' => [
                    'anyOf' => [
                        ['type' => 'string', 'minLength' => 1, 'maxLength' => 500],
                        ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500], 'minItems' => 1, 'maxItems' => 10],
                    ],
                    'description' => 'Find passages instead of paging',
                ],
                'findMode' => ['type' => 'string', 'enum' => ['exact', 'case-insensitive', 'fuzzy']],
            ],
            'required' => ['responseId'],
        ],
        execute: static function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx) use ($tools): AgentToolResult {
            return $tools()->getSearchContent($params);
        },
        promptSnippet: 'Use after ' . WebTools::WEB_SEARCH . ' and ' . WebTools::FETCH_CONTENT . ' to read stored content; findText finds passages without paging.',
    ));

    // Tool: browse_web_page — the same page, rendered by the Chrome on this machine
    $pig->registerTool(new ToolDefinition(
        name: 'browse_web_page',
        label: 'Browse Web Page',
        description: 'Render a web page in a headless Chrome and return the text of the live DOM after its JavaScript has run. '
            . 'For single-page apps, dashboards and docs sites that fetch_content returns empty or as a loading shell. '
            . 'Slower than fetch_content (a few seconds) and needs Chrome installed; prefer fetch_content for plain pages.',
        parameters: [
            'type' => 'object',
            'properties' => [
                'url' => [
                    'type' => 'string',
                    'description' => 'The full HTTP or HTTPS URL of the page to render',
                ],
                'maxLength' => [
                    'type' => 'integer',
                    'description' => 'Maximum characters of text to return (default 30000, max 60000)',
                ],
                'waitSeconds' => [
                    'type' => 'number',
                    'description' => 'How long to wait for the page to load before reading it (default 25, max 60)',
                ],
            ],
            'required' => ['url'],
        ],
        execute: static function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx): AgentToolResult {
            $signal?->throwIfAborted();

            $url = trim((string) ($params['url'] ?? ''));
            if ($url === '' || (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://'))) {
                throw new \InvalidArgumentException("Invalid web page URL '{$url}'. URL must start with http:// or https://");
            }

            $maxLength = max(1000, min(60000, (int) ($params['maxLength'] ?? 30000)));
            $wait = max(1.0, min(60.0, (float) ($params['waitSeconds'] ?? 25.0)));

            if ($onUpdate !== null) {
                $onUpdate(new AgentToolResult([new TextContent("Starting Chrome and loading {$url}…")]));
            }

            $browser = HeadlessBrowser::launch($signal);

            try {
                $page = $browser->read($url, $wait, $signal);
            } finally {
                $browser->close();
            }

            $text = $page['text'];
            $truncated = false;

            if (mb_strlen($text) > $maxLength) {
                $text = mb_substr($text, 0, $maxLength) . "\n\n... [Content truncated at {$maxLength} characters]";
                $truncated = true;
            }

            $title = $page['title'] !== '' ? $page['title'] : 'Web Page';
            $output = "# {$title}\nSource: {$page['url']}\nRendered by: headless Chrome\n\n" . ($text !== '' ? $text : '(the page rendered no visible text)');

            return new AgentToolResult(
                [new TextContent($output)],
                ['url' => $page['url'], 'title' => $title, 'truncated' => $truncated, 'rendered' => true],
            );
        },
    ));

    // Stored results go into the session as upstream's `web-search-results` entries, and come back
    // from the branch being talked on when a session starts or `/tree` moves.
    Storage::persistWith(static function (array $data) use ($pig): void {
        $pig->appendEntry(Storage::ENTRY_TYPE, $data);
    });
    $restore = static function (mixed $event, ExtensionContext $ctx): void {
        $notes = [];
        foreach ($ctx->sessionManager?->getBranch() ?? [] as $entry) {
            if ($entry->message instanceof CustomEntry && $entry->message->customType === Storage::ENTRY_TYPE) {
                $notes[] = $entry->message->data;
            }
        }
        Storage::restore($notes);
    };
    $pig->on('session_start', $restore);
    $pig->on('session_tree', $restore);

    // The activity widget — upstream's `ctrl+shift+w`, the last ten requests while it is shown.
    $widget = ['visible' => false, 'unsubscribe' => null];
    $pig->registerShortcut(Config::load()->activityShortcut(), [
        'handler' => static function (ExtensionContext $ctx) use (&$widget): void {
            $widget['visible'] = !$widget['visible'];

            if ($widget['visible']) {
                $draw = static fn () => $ctx->ui->setWidget('web-activity', Render::activity($ctx->ui->theme()));
                $widget['unsubscribe'] = Activity::onUpdate($draw);
                $draw();
            } else {
                ($widget['unsubscribe'] ?? static fn () => null)();
                $widget['unsubscribe'] = null;
                $ctx->ui->setWidget('web-activity', null);
            }
        },
        'description' => 'Toggle web search activity',
    ]);

    // Command: /search <query>
    $pig->registerCommand('search', ['handler' => static function (string $query, ExtensionContext $ctx) use ($tools): void {
            $query = trim($query);

            if ($query === '') {
                $ctx->hasUi ? $ctx->ui->notify('Usage: /search <query>', 'warning') : print("Usage: /search <query>\n");

                return;
            }

            if ($ctx->hasUi) {
                $ctx->ui->notify("Searching web for \"{$query}\"…", 'info');
            }

            $text = $tools()->webSearch(['query' => $query], $ctx->signal)->content[0]->text ?? 'No results.';
            $ctx->hasUi ? $ctx->ui->notify($text, 'info') : print($text . "\n");
        }, 'description' => 'Search the web: /search <query>']);
};
