<?php

declare(strict_types=1);

namespace PigWebSearch;

use Closure;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Async\AbortSignal;
use Pig\Tui\Process;

/**
 * upstream's `github-extract.ts`, `github-api.ts` and the issue/PR half of `github-issue-pr.ts`: a
 * GitHub URL is read as a repository rather than as a web page.
 *
 * - A repository, a `tree/` or a `blob/` URL is cloned — shallow, one branch, with `gh` when it is
 *   installed (private repositories too) and `git` otherwise — into the temporary directory, and
 *   answered with the tree and the README, the folder's listing, or the file, plus the clone's path
 *   for the `read` and `bash` tools. A clone is reused while it is there.
 * - A repository over `maxRepoSizeMB` (350 by default) is not cloned unless `forceClone` says so:
 *   the API's tree and README come back with a note saying how to ask for the clone. So does a URL
 *   naming a commit by its full SHA, which a shallow clone cannot check out.
 * - An issue or a pull request is `gh issue view` / `gh pr view` with the comments, where `gh` is
 *   installed; otherwise the page is fetched as any other.
 *
 * Simpler than upstream on purpose: no per-process clone directories and no sweeping of the ones
 * a dead process left; clones live in one folder, `pig-github-repos`, and the system's temporary
 * directory is what clears them.
 */
final class GitHub
{
    private const int MAX_INLINE_FILE_CHARS = 100_000;
    private const int MAX_TREE_ENTRIES = 200;
    private const float CLONE_TIMEOUT_SECONDS = 30.0;
    private const int MAX_REPO_SIZE_MB = 350;

    /** upstream's `NOISE_DIRS`: listed, not walked. */
    private const array NOISE_DIRS = ['node_modules', 'vendor', '.next', 'dist', 'build', '__pycache__', '.venv', 'venv', '.tox', '.mypy_cache', '.pytest_cache', 'target', '.gradle', '.idea', '.vscode'];

    /** upstream's `NON_CODE_SEGMENTS`: pages of a repository that are not its code. */
    private const array NON_CODE_SEGMENTS = ['issues', 'pull', 'pulls', 'discussions', 'releases', 'wiki', 'actions', 'settings', 'security', 'projects', 'graphs', 'compare', 'commits', 'tags', 'branches', 'stargazers', 'watchers', 'network', 'forks', 'milestone', 'labels', 'packages', 'codespaces', 'contribute', 'community', 'sponsors', 'invitations', 'notifications', 'insights'];

    private const array BINARY_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'pdf', 'zip', 'gz', 'tgz', 'tar', 'jar', 'so', 'dylib', 'dll', 'exe', 'bin', 'woff', 'woff2', 'ttf', 'otf', 'mp3', 'mp4', 'mov', 'wasm', 'class', 'pyc'];

    /** @var array<string, string> clones made in this process, by owner/repo@ref */
    private static array $clones = [];

    /**
     * @param (Closure(string, string): string)|null $cloneUrl where a repository is cloned from; a test's local one
     * @param bool|null $gh whether `gh` is used; null asks the PATH
     */
    public function __construct(
        private readonly ?HttpTransport $http = null,
        private readonly ?Closure $cloneUrl = null,
        private readonly ?bool $gh = null,
        private readonly ?string $root = null,
    ) {
    }

    /**
     * upstream's `parseGitHubUrl()`: `{owner, repo, type, ref?, path?}` for a repository's root, a
     * `tree/` or a `blob/` URL; null for anything else.
     *
     * @return array{owner: string, repo: string, type: 'root'|'tree'|'blob', ref?: string, path?: string, fullSha: bool}|null
     */
    public static function parse(string $url): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== 'github.com' && $host !== 'www.github.com') {
            return null;
        }

        $segments = array_values(array_map('rawurldecode', array_filter(explode('/', (string) parse_url($url, PHP_URL_PATH)), static fn (string $s): bool => $s !== '')));

        if (count($segments) < 2) {
            return null;
        }

        $owner = $segments[0];
        $repo = (string) preg_replace('/\.git$/', '', $segments[1]);

        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner) !== 1 || str_contains($owner, '--')
            || preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo) !== 1 || $repo === '.' || $repo === '..'
            || in_array(strtolower($segments[2] ?? ''), self::NON_CODE_SEGMENTS, true)) {
            return null;
        }

        if (count($segments) === 2) {
            return ['owner' => $owner, 'repo' => $repo, 'type' => 'root', 'fullSha' => false];
        }

        if (!in_array($segments[2], ['blob', 'tree'], true) || count($segments) < 4 || preg_match('/[\x00-\x1f\x7f]/', $segments[3]) === 1) {
            return null;
        }

        return [
            'owner' => $owner,
            'repo' => $repo,
            'type' => $segments[2],
            'ref' => $segments[3],
            'path' => implode('/', array_slice($segments, 4)),
            'fullSha' => preg_match('/^[0-9a-f]{40}$/', $segments[3]) === 1,
        ];
    }

    /**
     * upstream's `parseGitHubIssuePrUrl()`: `{owner, repo, kind, number}` for an issue or a pull request.
     *
     * @return array{owner: string, repo: string, kind: 'issue'|'pr', number: int}|null
     */
    public static function parseIssue(string $url): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (($host === 'github.com' || $host === 'www.github.com')
            && preg_match('#^/([A-Za-z0-9-]{1,39})/([A-Za-z0-9._-]{1,100})/(issues|pull)/(\d+)(?:/.*)?$#', (string) parse_url($url, PHP_URL_PATH), $m) === 1) {
            return ['owner' => $m[1], 'repo' => $m[2], 'kind' => $m[3] === 'pull' ? 'pr' : 'issue', 'number' => (int) $m[4]];
        }

        return null;
    }

    /**
     * The URL read as GitHub, or null for one that is not a repository's (the caller fetches it as
     * a page).
     *
     * @return array{url: string, title: string, content: string, error: ?string}|null
     */
    public function extract(string $url, ?AbortSignal $signal = null, bool $forceClone = false): ?array
    {
        $issue = self::parseIssue($url);

        if ($issue !== null) {
            return $this->hasGh() ? $this->issue($url, $issue, $signal) : null;
        }

        $info = self::parse($url);

        if ($info === null) {
            return null;
        }

        $name = "{$info['owner']}/{$info['repo']}";
        $title = ($info['path'] ?? '') !== '' ? "{$name} - {$info['path']}" : $name;
        $activity = Activity::start(['type' => 'fetch', 'url' => "github.com/{$name}"]);

        try {
            if ($info['fullSha']) {
                $content = $this->apiView($info, 'Note: Commit SHA URLs use the GitHub API instead of cloning.', $signal);
            } elseif (!$forceClone && ($size = $this->sizeMb($info, $signal)) !== null && $size > self::MAX_REPO_SIZE_MB) {
                $content = $this->apiView($info, sprintf(
                    'Note: Repository is %dMB (threshold: %dMB). Showing API-fetched content instead of full clone. Ask the user if they\'d like to clone the full repo -- if yes, call fetch_content again with the same URL and add forceClone: true to the params.',
                    (int) round($size), self::MAX_REPO_SIZE_MB,
                ), $signal);
            } else {
                $path = $this->clone($info, $signal);
                $content = $path !== null ? self::describe($path, $info) : $this->apiView($info, 'Note: The repository could not be cloned; this is the GitHub API\'s view.', $signal);
            }
        } catch (\Throwable $error) {
            if ($signal?->aborted() === true) {
                Activity::complete($activity, 0);

                throw $error;
            }

            Activity::error($activity, $error->getMessage());

            return ['url' => $url, 'title' => $title, 'content' => '', 'error' => $error->getMessage()];
        }

        Activity::complete($activity, 200);

        return ['url' => $url, 'title' => $title, 'content' => $content, 'error' => null];
    }

    /** @param array{owner: string, repo: string, kind: 'issue'|'pr', number: int} $issue */
    private function issue(string $url, array $issue, ?AbortSignal $signal): array
    {
        $activity = Activity::start(['type' => 'fetch', 'url' => substr($url, (int) strpos($url, 'github.com'))]);
        [$code, $out, $err] = Process::runAsync(['gh', $issue['kind'], 'view', (string) $issue['number'], '-R', "{$issue['owner']}/{$issue['repo']}", '--comments'], 30.0, signal: $signal);
        $title = "{$issue['owner']}/{$issue['repo']}#{$issue['number']}";

        if ($code !== 0) {
            Activity::error($activity, trim($err) !== '' ? trim($err) : "gh exited {$code}");

            return ['url' => $url, 'title' => $title, 'content' => '', 'error' => 'gh ' . $issue['kind'] . ' view failed: ' . trim($err !== '' ? $err : $out)];
        }

        Activity::complete($activity, 200);

        return ['url' => $url, 'title' => $title, 'content' => trim($out), 'error' => null];
    }

    /** @param array{owner: string, repo: string, ref?: string} $info */
    private function clone(array $info, ?AbortSignal $signal): ?string
    {
        $key = "{$info['owner']}/{$info['repo']}@" . ($info['ref'] ?? '');
        $destination = $this->root() . "/{$info['owner']}/{$info['repo']}" . (isset($info['ref']) ? '@' . preg_replace('/[^A-Za-z0-9._-]/', '_', $info['ref']) : '');

        if ((self::$clones[$key] ?? null) === $destination && is_dir("{$destination}/.git")) {
            return $destination;
        }

        if (is_dir($destination)) {
            self::remove($destination);
        }

        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0o755, true) && !is_dir(dirname($destination))) {
            throw new \RuntimeException("Could not create {$this->root()}");
        }

        $command = $this->hasGh() && $this->cloneUrl === null
            ? ['gh', 'repo', 'clone', "{$info['owner']}/{$info['repo']}", $destination, '--', '--depth', '1', '--single-branch', ...(isset($info['ref']) ? ['--branch', $info['ref']] : [])]
            : ['git', 'clone', '--depth', '1', '--single-branch', ...(isset($info['ref']) ? ['--branch', $info['ref']] : []), $this->cloneUrl !== null ? ($this->cloneUrl)($info['owner'], $info['repo']) : "https://github.com/{$info['owner']}/{$info['repo']}.git", $destination];
        [$code] = Process::runAsync($command, self::CLONE_TIMEOUT_SECONDS, signal: $signal);

        if ($code !== 0) {
            if (is_dir($destination)) {
                self::remove($destination);
            }

            return null;
        }

        return self::$clones[$key] = $destination;
    }

    private function root(): string
    {
        return $this->root ?? sys_get_temp_dir() . '/pig-github-repos';
    }

    private function hasGh(): bool
    {
        return $this->gh ?? trim((string) shell_exec('command -v gh 2>/dev/null')) !== '';
    }

    /** upstream's `checkRepoSize()`, through the API rather than `gh`: the size in MB, or null when the API does not say. */
    private function sizeMb(array $info, ?AbortSignal $signal): ?float
    {
        $data = $this->api("repos/{$info['owner']}/{$info['repo']}", $signal);

        return is_int($data['size'] ?? null) ? $data['size'] / 1024 : null;
    }

    /**
     * upstream's `fetchViaApi()`: the tree and the README of the ref (the default branch's when
     * none is named), or the file itself for a `blob/`.
     *
     * @param array{owner: string, repo: string, type: string, ref?: string, path?: string} $info
     */
    private function apiView(array $info, string $note, ?AbortSignal $signal): string
    {
        $name = "{$info['owner']}/{$info['repo']}";
        $ref = $info['ref'] ?? (string) ($this->api("repos/{$name}", $signal)['default_branch'] ?? 'HEAD');
        $path = $info['path'] ?? '';

        if ($info['type'] === 'blob' && $path !== '') {
            $file = $this->raw($name, $ref, $path, $signal);

            if ($file !== null) {
                return "{$note}\n\n## {$path}\n" . mb_substr($file, 0, self::MAX_INLINE_FILE_CHARS);
            }
        }

        $tree = $this->api("repos/{$name}/git/trees/" . rawurlencode($ref) . '?recursive=1', $signal);
        $entries = [];

        foreach (is_array($tree['tree'] ?? null) ? $tree['tree'] : [] as $item) {
            if (!is_array($item) || !is_string($item['path'] ?? null) || ($path !== '' && !str_starts_with($item['path'], rtrim($path, '/') . '/'))) {
                continue;
            }

            $entries[] = $item['path'] . (($item['type'] ?? '') === 'tree' ? '/' : '');

            if (count($entries) >= self::MAX_TREE_ENTRIES) {
                $entries[] = '... (truncated at ' . self::MAX_TREE_ENTRIES . ' entries)';

                break;
            }
        }

        $lines = [$note, '', '## Structure', $entries === [] ? '(tree not available)' : implode("\n", $entries)];
        $readme = $path === '' ? ($this->raw($name, $ref, 'README.md', $signal) ?? $this->raw($name, $ref, 'readme.md', $signal)) : null;

        if ($readme !== null) {
            array_push($lines, '', '## README.md', mb_substr($readme, 0, self::MAX_INLINE_FILE_CHARS));
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function api(string $path, ?AbortSignal $signal): array
    {
        $response = $this->send("https://api.github.com/{$path}", ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'pig-web-search'], $signal);
        $data = $response->status === 200 ? json_decode($response->body->all(), true) : null;

        return is_array($data) ? $data : [];
    }

    private function raw(string $name, string $ref, string $path, ?AbortSignal $signal): ?string
    {
        $response = $this->send("https://raw.githubusercontent.com/{$name}/" . rawurlencode($ref) . '/' . implode('/', array_map('rawurlencode', explode('/', $path))), ['User-Agent' => 'pig-web-search'], $signal);

        return $response->status === 200 ? $response->body->all() : null;
    }

    /** @param array<string, string> $headers */
    private function send(string $url, array $headers, ?AbortSignal $signal): \Pig\Ai\Http\Response
    {
        $request = new Request('GET', $url, $headers);

        return $this->http !== null ? $this->http->send($request, $signal) : (new HttpClient(15.0))->follow($request, $signal);
    }

    /**
     * upstream's `generateContent()`: what the clone is, by what the URL named.
     *
     * @param array{type: string, path?: string} $info
     */
    public static function describe(string $root, array $info): string
    {
        $explore = 'Use `read` and `bash` tools at the path above to explore further.';
        $lines = ["Repository cloned to: {$root}", ''];
        $path = $info['path'] ?? '';
        $target = $path === '' ? $root : self::within($root, $path);

        if ($info['type'] === 'root' || $target === null || !file_exists($target)) {
            if ($info['type'] !== 'root') {
                array_push($lines, "Path `{$path}` not found in clone. Showing repository root instead.", '');
            }

            array_push($lines, '## Structure', self::tree($root), '');
            $readme = self::readme($root);

            if ($info['type'] === 'root' && $readme !== null) {
                array_push($lines, '## README.md', $readme, '');
            }

            $lines[] = $explore;

            return implode("\n", $lines);
        }

        if (is_dir($target)) {
            array_push($lines, '## ' . ($path !== '' ? $path : '/'), self::listing($target), '', $explore);

            return implode("\n", $lines);
        }

        $extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($target, false, null, 0, 512);

        if (in_array($extension, self::BINARY_EXTENSIONS, true) || str_contains($head, "\0")) {
            array_push($lines, "## {$path}", "Binary file ({$extension}, " . self::size((int) filesize($target)) . '). Use `read` or `bash` tools at the path above to inspect.');

            return implode("\n", $lines);
        }

        $content = (string) file_get_contents($target);

        if (!mb_check_encoding($content, 'UTF-8')) {
            array_push($lines, "Could not read `{$path}` as UTF-8 text.", '', $explore);

            return implode("\n", $lines);
        }

        $lines[] = "## {$path}";
        $lines[] = mb_strlen($content) > self::MAX_INLINE_FILE_CHARS
            ? mb_substr($content, 0, self::MAX_INLINE_FILE_CHARS) . "\n\n[File truncated at 100K chars. Full file: {$target}]"
            : $content;
        array_push($lines, '', $explore);

        return implode("\n", $lines);
    }

    /** upstream's `resolveWithinRepo()`: the path, or null when it leaves the clone. */
    private static function within(string $root, string $relative): ?string
    {
        $real = realpath("{$root}/{$relative}");
        $base = realpath($root);

        return $real !== false && $base !== false && ($real === $base || str_starts_with($real, $base . '/')) ? $real : null;
    }

    /** upstream's `buildTree()`: two hundred entries, `.git` left out, noise folders not walked. */
    private static function tree(string $root): string
    {
        $entries = [];
        $walk = static function (string $dir, string $rel) use (&$walk, &$entries, $root): void {
            $items = scandir($dir) ?: [];
            sort($items);

            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || $item === '.git') {
                    continue;
                }

                if (count($entries) >= self::MAX_TREE_ENTRIES) {
                    return;
                }

                $path = $rel === '' ? $item : "{$rel}/{$item}";
                $full = self::within($root, $path);

                if ($full === null) {
                    $entries[] = "{$path}  [outside repo skipped]";
                } elseif (is_dir($full)) {
                    $entries[] = in_array($item, self::NOISE_DIRS, true) ? "{$path}/  [skipped]" : "{$path}/";

                    if (!in_array($item, self::NOISE_DIRS, true)) {
                        $walk($full, $path);
                    }
                } else {
                    $entries[] = $path;
                }
            }
        };
        $walk($root, '');

        if (count($entries) >= self::MAX_TREE_ENTRIES) {
            $entries[] = '... (truncated at ' . self::MAX_TREE_ENTRIES . ' entries)';
        }

        return implode("\n", $entries);
    }

    private static function listing(string $dir): string
    {
        $items = scandir($dir) ?: [];
        sort($items);
        $lines = [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '.git') {
                continue;
            }

            $lines[] = is_dir("{$dir}/{$item}") ? "  {$item}/" : "  {$item}  (" . self::size((int) filesize("{$dir}/{$item}")) . ')';
        }

        return implode("\n", $lines);
    }

    private static function readme(string $root): ?string
    {
        foreach (['README.md', 'readme.md', 'README', 'README.txt', 'README.rst'] as $name) {
            if (is_file("{$root}/{$name}")) {
                $content = (string) file_get_contents("{$root}/{$name}");

                return mb_strlen($content) > self::MAX_INLINE_FILE_CHARS
                    ? mb_substr($content, 0, self::MAX_INLINE_FILE_CHARS) . "\n\n[README truncated at 100K chars. Full file: {$root}/{$name}]"
                    : $content;
            }
        }

        return null;
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes < 1024 => "{$bytes} B",
            $bytes < 1024 * 1024 => sprintf('%.1f KB', $bytes / 1024),
            default => sprintf('%.1f MB', $bytes / 1024 / 1024),
        };
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::remove("{$path}/{$item}");
            }
        }

        rmdir($path);
    }
}
