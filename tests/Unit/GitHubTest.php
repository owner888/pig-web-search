<?php

declare(strict_types=1);

namespace PigWebSearch\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use PigWebSearch\GitHub;
use PigWebSearch\Test\FakeTransport;

/** upstream's `github-extract.ts`: a GitHub URL read as a repository. */
final class GitHubTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pig-github-test-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/source/src", 0o755, true);
        mkdir("{$this->dir}/source/node_modules/dep", 0o755, true);
        file_put_contents("{$this->dir}/source/README.md", "# Tool\n\nWhat it does.\n");
        file_put_contents("{$this->dir}/source/src/main.php", "<?php echo 'hi';\n");
        file_put_contents("{$this->dir}/source/node_modules/dep/index.js", '');
        file_put_contents("{$this->dir}/source/logo.png", "\x89PNG\0\0");
        $git = static fn (string ...$args): string => (string) shell_exec(implode(' ', array_map('escapeshellarg', ['git', ...$args])) . ' 2>&1');
        $git('-C', "{$this->dir}/source", 'init', '-q', '-b', 'main');
        $git('-C', "{$this->dir}/source", '-c', 'user.name=t', '-c', 'user.email=t@t', 'add', '-A');
        $git('-C', "{$this->dir}/source", '-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'one');
    }

    #[\Override]
    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function github(FakeTransport $web): GitHub
    {
        return new GitHub($web, fn (string $owner, string $repo): string => "file://{$this->dir}/source", gh: false, root: "{$this->dir}/clones");
    }

    public function testUrlsAreReadAsUpstreamReadsThem(): void
    {
        $this->assertSame(['owner' => 'acme', 'repo' => 'tool', 'type' => 'root', 'fullSha' => false], GitHub::parse('https://github.com/acme/tool.git'));
        $this->assertSame(['owner' => 'acme', 'repo' => 'tool', 'type' => 'blob', 'ref' => 'main', 'path' => 'src/a b.php', 'fullSha' => false], GitHub::parse('https://github.com/acme/tool/blob/main/src/a%20b.php'));
        $this->assertTrue(GitHub::parse('https://github.com/acme/tool/tree/' . str_repeat('a', 40))['fullSha']);
        $this->assertNull(GitHub::parse('https://github.com/acme/tool/releases'), 'not the code');
        $this->assertNull(GitHub::parse('https://gitlab.com/acme/tool'));
        $this->assertSame(['owner' => 'acme', 'repo' => 'tool', 'kind' => 'pr', 'number' => 12], GitHub::parseIssue('https://github.com/acme/tool/pull/12/files'));
        $this->assertNull(GitHub::parseIssue('https://github.com/acme/tool/blob/main/x'));
    }

    public function testARepositoryIsClonedAndShownWithItsTreeAndReadme(): void
    {
        $web = new FakeTransport(['https://api.github.com/repos/acme/tool' => [200, '{"size": 10}']]);

        $root = Async::run(fn (): ?array => $this->github($web)->extract('https://github.com/acme/tool'));

        $this->assertSame('acme/tool', $root['title']);
        $this->assertStringStartsWith("Repository cloned to: {$this->dir}/clones/acme/tool\n\n## Structure\n", $root['content']);
        $this->assertStringContainsString("node_modules/  [skipped]\nsrc/\nsrc/main.php", $root['content']);
        $this->assertStringNotContainsString('dep/index.js', $root['content'], 'a noise folder is not walked');
        $this->assertStringContainsString("## README.md\n# Tool\n\nWhat it does.", $root['content']);
        $this->assertStringEndsWith('Use `read` and `bash` tools at the path above to explore further.', $root['content']);

        $file = Async::run(fn (): ?array => $this->github($web)->extract('https://github.com/acme/tool/blob/main/src/main.php'));
        $this->assertSame('acme/tool - src/main.php', $file['title']);
        $this->assertStringContainsString("## src/main.php\n<?php echo 'hi';", $file['content']);

        $binary = Async::run(fn (): ?array => $this->github($web)->extract('https://github.com/acme/tool/blob/main/logo.png'));
        $this->assertStringContainsString('Binary file (png, 6 B).', $binary['content']);
    }

    public function testARepositoryOverTheLimitIsTheApisViewWithHowToCloneIt(): void
    {
        $web = new FakeTransport([
            'https://api.github.com/repos/acme/huge/git/trees/' => [200, '{"tree": [{"path": "src", "type": "tree"}, {"path": "src/a.c", "type": "blob"}]}'],
            'https://api.github.com/repos/acme/huge' => [200, '{"size": 512000, "default_branch": "trunk"}'],
            'https://raw.githubusercontent.com/acme/huge/trunk/README.md' => [200, 'Huge readme'],
        ]);

        $view = Async::run(fn (): ?array => $this->github($web)->extract('https://github.com/acme/huge'));

        $this->assertStringStartsWith('Note: Repository is 500MB (threshold: 350MB).', $view['content']);
        $this->assertStringContainsString('add forceClone: true to the params.', $view['content']);
        $this->assertStringContainsString("## Structure\nsrc/\nsrc/a.c", $view['content']);
        $this->assertStringContainsString("## README.md\nHuge readme", $view['content']);
        $this->assertFalse(is_dir("{$this->dir}/clones/acme/huge"), 'nothing was cloned');
    }

    public function testAnIssueWithoutGhIsLeftToThePageFetch(): void
    {
        $this->assertNull($this->github(new FakeTransport([]))->extract('https://github.com/acme/tool/issues/3'));
    }
}
