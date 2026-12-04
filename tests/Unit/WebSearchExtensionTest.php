<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use PigWebSearch\HeadlessBrowser;

final class WebSearchExtensionTest extends TestCase
{
    public function testExtensionLoadsAndRegistersToolsAndCommands(): void
    {
        $root = dirname(__DIR__, 2);
        $extPath = $root . '/extensions/pig-web-search.php';
        $this->assertFileExists($extPath);

        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$extPath]);
        $this->assertSame([], $errors);

        $searchExt = null;
        foreach ($loaded as $ext) {
            if ($ext->name === 'pig-web-search') {
                $searchExt = $ext;
                break;
            }
        }

        $this->assertNotNull($searchExt);
        $this->assertSame('pig-web-search', $searchExt->name);

        // Check registered custom tools
        $toolNames = array_map(static fn ($t) => $t->name, $searchExt->api->tools());
        $this->assertContains('web_search', $toolNames);
        $this->assertContains('fetch_content', $toolNames);
        $this->assertContains('get_search_content', $toolNames);
        $this->assertContains('browse_web_page', $toolNames);

        // Check registered command
        $this->assertArrayHasKey('search', $searchExt->api->commands());
    }

    public function testTheExtensionRestoresOnlyTheCurrentSessionBranch(): void
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-web-search.php']);
        $this->assertSame([], $errors);
        $extension = array_values(array_filter($loaded, static fn ($item): bool => $item->name === 'pig-web-search'))[0];
        $store = \Pig\CodingAgent\Session\SessionManager::previewOf($root, [new \Pig\Ai\UserMessage('question')]);
        $first = $store->leaf();
        $store->appendCustomEntry(\PigWebSearch\Storage::ENTRY_TYPE, ['id' => 'old', 'type' => 'fetch', 'timestamp' => 1, 'urls' => []]);
        $runner = new \Pig\CodingAgent\Extensions\ExtensionRunner([$extension], $root, $store);
        $runner->initialize(static fn () => null);
        ($extension->api->handlers('session_start')[0])(null, $runner->context());
        $this->assertNotNull(\PigWebSearch\Storage::get('old'));

        $store->goTo($first);
        $store->appendCustomEntry(\PigWebSearch\Storage::ENTRY_TYPE, ['id' => 'new', 'type' => 'fetch', 'timestamp' => 2, 'urls' => []]);
        ($extension->api->handlers('session_tree')[0])(null, $runner->context());
        $this->assertNull(\PigWebSearch\Storage::get('old'));
        $this->assertNotNull(\PigWebSearch\Storage::get('new'));
        \PigWebSearch\Storage::clear();
        \PigWebSearch\Storage::persistWith(null);
    }

    public function testAClientFrameIsMaskedAndTheSameBytesComeBackOut(): void
    {
        foreach (['hi', str_repeat('x', 200), str_repeat('y', 70_000)] as $payload) {
            $frame = HeadlessBrowser::clientFrame($payload);

            $this->assertSame(0x81, ord($frame[0]), 'FIN + text');
            $this->assertSame(0x80, ord($frame[1]) & 0x80, 'a client frame is masked, which RFC 6455 requires');

            // Unmask it the way a server would, and the payload is back.
            $size = ord($frame[1]) & 0x7F;
            $offset = $size === 126 ? 4 : ($size === 127 ? 10 : 2);
            $mask = substr($frame, $offset, 4);
            $masked = substr($frame, $offset + 4);
            $this->assertSame(strlen($payload), strlen($masked));
            $out = '';
            for ($i = 0, $n = strlen($masked); $i < $n; $i++) {
                $out .= $masked[$i] ^ $mask[$i % 4];
            }
            $this->assertSame($payload, $out);
        }
    }

}
