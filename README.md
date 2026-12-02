# pig-web-search

Web search for the pig coding agent — a PHP port of [pi-web-access](https://github.com/nicobailon/pi-web-access): search several queries at once with a progress bar, read pages as Markdown, page and find through what was stored, and watch every request in an activity widget. It works with no API key (Exa's free endpoint and DuckDuckGo) and uses Brave, Tavily, Jina or Perplexity when you give it a key. `browse_web_page` renders pages built by JavaScript in a headless Chrome.

In step with pi-web-access 0.48.0 for the parts this port has (see [What is not ported](#what-is-not-ported)).

[中文](README.zh-CN.md)

## Installation

```bash
pig install git:github.com/owner888/pig-web-search
```

No Composer dependencies and no API key needed. Reading a PDF needs `pdftotext` (poppler); `browse_web_page` needs Chrome or Chromium.

## Tools

| Tool | What it does |
| --- | --- |
| `web_search` | Searches the web. `query`, or `queries` (2–4 varied angles, up to three at a time); `numResults` (default 5, at most 20), `recencyFilter` (`day`, `week`, `month`, `year`), `domainFilter` (`-example.com` to exclude), `includeContent` (fetch the pages too), `category` (Exa), `provider`. Shows `[███░░░░░░░] the query` while it runs. Full results are stored by `responseId` |
| `fetch_content` | Reads `url`, or `urls` in parallel: a page as Markdown, text and JSON as they are, a PDF as its text. A long page is cut at 30,000 characters with the `get_search_content` call that reads on |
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

### Activity widget and command

`Ctrl+Shift+W` shows or hides the last ten requests above the prompt — search or page, target, HTTP status, time, ✓ or ✗.

`/search <query>` searches and shows the results.

### What is not ported

The browser curator and summaries, `source_check`, the other search services, Gemini and OpenAI search, GitHub cloning, video and YouTube, images, authenticated fetches, the hosted page readers and the MCP server. Stored results last as long as pig's process, where upstream also keeps them in the session.

## Development

The tests run against a pig checkout:

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` defaults to a `pig` directory next to this package. The page reader in `src/Reader/` is pig-antigravity's `WebFetch` reader, copied; the test that renders a page needs Chrome and is skipped without it.

## License

MIT — see [LICENSE](LICENSE).
