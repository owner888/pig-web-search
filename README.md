# pig-web-search

Web search for the pig coding agent — a PHP port of [pi-web-access](https://github.com/nicobailon/pi-web-access): search several queries at once with a progress bar, read pages as Markdown, page and find through what was stored, and watch every request in an activity widget. It works with no API key (Exa's free endpoint and DuckDuckGo) and uses Brave, Tavily, Jina or Perplexity when you give it a key. `browse_web_page` renders pages built by JavaScript in a headless Chrome.

In step with pi-web-access 0.48.0 for the parts this port has (see [What is not ported](#what-is-not-ported)).

[中文](README.zh-CN.md)

## Installation

```bash
pig install git:github.com/owner888/pig-web-search
```

No Composer dependencies and no API key needed. This checkout requires pig's upstream registration-options, tool callback and renderer context APIs (after 2.0.67). Reading a PDF needs `pdftotext` (poppler); `browse_web_page` needs Chrome or Chromium.

## Tools

| Tool | What it does |
| --- | --- |
| `web_search` | Searches the web. `query`, or `queries` (2–4 varied angles, up to three at a time); `numResults` (default 5, at most 20), `recencyFilter` (`day`, `week`, `month`, `year`), `domainFilter` (`-example.com` to exclude), `includeContent` (fetch the pages too), `category` (Exa), `provider`. Shows `[███░░░░░░░] the query` while it runs. Full results are stored by `responseId` |
| `fetch_content` | Reads `url`, or `urls` in parallel: a page as Markdown, text and JSON as they are, a PDF as its text, a direct image as the image itself, a GitHub URL as the repository (below). A long page is cut at 30,000 characters with the `get_search_content` call that reads on |
| `get_search_content` | Pages through what `web_search` and `fetch_content` stored: `responseId`, then `queryIndex`/`query` or `urlIndex`/`url`, `offset`, `limit`; or `findText` (one string or up to ten) with `findMode` `exact`, `case-insensitive` (default) or `fuzzy` for the passages that hold it |
| `browse_web_page` | pig's own: renders the page in a headless Chrome and returns the text of the live DOM after its JavaScript has run — for single-page apps and docs sites that `fetch_content` returns empty |

### Providers

`provider` is `auto` unless said otherwise (or `searchProvider` in the config). Auto tries, in order, the ones it can use, and the first that answers wins:

| Provider | Needs |
| --- | --- |
| `exa` | nothing — Exa's free hosted endpoint; `exaApiKey` for Exa's API without its rate limit |
| `brave` | `braveApiKey` |
| `tavily` | `tavilyApiKey` |
| `jina` | `jinaApiKey` |
| `perplexity` | `perplexityApiKey` |
| `duckduckgo` | nothing; pauses for ten minutes after a bot check |

DuckDuckGo last is pig's: upstream asks it only when named.

### Configuration

`~/.pig/agent/web-search.json` (in `PIG_CODING_AGENT_DIR` when that is set), read on every call:

```json
{
  "searchProvider": "auto",
  "braveApiKey": "…",
  "maxInlineContentChars": 30000,
  "shortcuts": { "activity": "ctrl+shift+w" }
}
```

Each key can be an environment variable instead: `EXA_API_KEY`, `BRAVE_API_KEY`, `TAVILY_API_KEY`, `JINA_API_KEY`, `PERPLEXITY_API_KEY`.

### GitHub repositories

A `github.com` URL is read as a repository: it is cloned (with `gh` when it is installed, `git` otherwise) into the system temp folder under `pig-github-repos/`, and the result is its path, the tree, and the README — or the file or folder the URL points to — so the model goes on with `read` and `bash` there. A repository over 350MB, or a URL at a full commit SHA, is shown through the GitHub API instead; `forceClone: true` clones it anyway. With `gh`, an issue or pull request URL is its body and comments.

### Stored results

What `web_search` and `fetch_content` store goes into the session as upstream's `web-search-results` entries, so a `responseId` still reads after pig restarts or the session is resumed, and `/tree` brings back the results of the branch it moves to.

### Activity widget and command

`Ctrl+Shift+W` shows or hides the last ten requests above the prompt — search or page, target, HTTP status, time, ✓ or ✗.

`/search <query>` searches and shows the results.

### What is not ported

The browser curator and summaries, `source_check`, the other search services, Gemini and OpenAI search, video and YouTube, authenticated fetches, the hosted page readers and the MCP server.

## Development

The tests run against a pig checkout:

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` defaults to a `pig` directory next to this package. The page reader in `src/Reader/` is pig-antigravity's `WebFetch` reader, copied. The default suite contains deterministic unit tests only.

The real-browser integration test is separate and optional:

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.integration.xml
```

It renders a synthetic loopback JavaScript page, needs Chrome or Chromium (skipped if unavailable), and uses a disposable browser profile. On macOS Chrome needs the normal OS HOME for local navigation; pig's state directories remain isolated. No external website or real account is used.

## License

MIT — see [LICENSE](LICENSE).
