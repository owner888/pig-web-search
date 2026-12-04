<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Integration;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use PigWebSearch\HeadlessBrowser;
use ReflectionProperty;

/** The real browser renders a synthetic loopback page; no external website or account is used. */
final class HeadlessBrowserTest extends TestCase
{
    public function testAPageBuiltByJavascriptIsReadAfterItHasRun(): void
    {
        if (HeadlessBrowser::locate() === null) {
            $this->markTestSkipped('no Chrome or Chromium on this machine');
        }

        $dir = sys_get_temp_dir() . '/pig-spa-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o755, true);
        file_put_contents($dir . '/index.html', <<<'HTML'
            <!doctype html><html><head><title>shell</title><script>
            addEventListener('DOMContentLoaded', () => setTimeout(() => {
              document.getElementById('app').innerHTML = '<h1>Rendered by JavaScript</h1><p>forty-two</p>';
              document.title = 'loaded';
            }, 150));
            </script></head><body><noscript>enable JavaScript</noscript>
            <nav>menu noise</nav><div id="app">Loading…</div><footer>footer noise</footer></body></html>
            HTML);

        $server = null;
        try {
            $listener = stream_socket_server('tcp://127.0.0.1:0');
            $this->assertIsResource($listener);
            $address = stream_socket_get_name($listener, false);
            fclose($listener);
            $server = proc_open([PHP_BINARY, '-S', $address, '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $this->assertIsResource($server);
            usleep(400_000);
            $this->assertTrue(proc_get_status($server)['running'], 'the local fixture server started');
            Loop::reset();

            [$page, $profile] = Async::run(static function () use ($address): array {
                $browser = HeadlessBrowser::launch();
                // Only inspect this test's disposable profile; other processes may have their own.
                $profile = (new ReflectionProperty(HeadlessBrowser::class, 'profile'))->getValue($browser);
                try {
                    return [$browser->read("http://{$address}/", 20.0), $profile];
                } finally {
                    $browser->close();
                }
            });

            $this->assertSame('loaded', $page['title'], 'the title the script set, not the one the server sent');
            $this->assertStringContainsString('Rendered by JavaScript', $page['text']);
            $this->assertStringContainsString('forty-two', $page['text']);
            $this->assertStringNotContainsString('Loading', $page['text']);
            $this->assertStringNotContainsString('enable JavaScript', $page['text']);
            $this->assertStringNotContainsString('menu noise', $page['text']);
            $this->assertStringNotContainsString('footer noise', $page['text']);
            $this->assertDirectoryDoesNotExist($profile, 'this browser\'s throwaway profile is gone');
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }
            unlink($dir . '/index.html');
            rmdir($dir);
        }
    }
}
