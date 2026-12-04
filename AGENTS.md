# pig-web-search — notes for agents

Web search for pig, as a pig package: a PHP port of the core of
[pi-web-access](https://github.com/nicobailon/pi-web-access), plus pig's own `browse_web_page`.
`README.md` says what it does; this says how it is worked on. Keep this file under 60 lines.

## What follows what

- **Upstream is pi-web-access, file by file**: `WebTools` is `web-tool-core.ts` (the texts the model
  reads are upstream's, word for word), `Search\Searcher` is `search()` in `gemini-search.ts`,
  each `Search\*` provider is its `<provider>.ts`, `Activity` is `activity.ts`, `ContentFind` is
  `content-find.ts`, `Storage` is `storage.ts` (and the session entries of `index.ts`), `GitHub` is
  `github-extract.ts`, `github-api.ts` and `github-issue-pr.ts`, `Render` is the tools' `renderCall`/`renderResult`
  and `updateWidget()` in `index.ts`, `Fetcher` is the part of `extract.ts` this port has. The
  README names the release this is in step with; when upstream releases, read its CHANGELOG and
  the diff since then, port it, and move that name.
- **Where this is pig's on purpose**: DuckDuckGo is the last provider of `auto` (upstream asks it
  only when named); `includeContent` waits for the pages instead of fetching them in the
  background; the progress bar is pig's to draw (`details.progress`), so `renderResult` answers
  null while a tool runs; `browse_web_page` and `/search` are pig's.
- **The page reader is pig-antigravity's** `WebFetch` reader, copied to `src/Reader/` with its
  namespace changed. A fix to it is made in pig-antigravity first and copied here.

## Rules

- No composer dependencies. A git-installed package is not run through Composer, so
  `extensions/pig-web-search.php` registers the autoloader itself, and keeps that file name: pig
  names an extension by its file.
- A key never appears in an error: `Provider::json()` redacts it from anything quoted back.
- Every request is logged in `Activity`: a provider through `Provider::search()`, a page in `Fetcher`.
- One class per file, `declare(strict_types=1)`, no `@` suppression.
- The developer's name does not appear in this repository; write "the developer".
- Git (commit, tag, push) is the developer's; report which files changed.

## Tests

```bash
PIG_DIR=~/Development/owner/pig ~/Development/owner/pig/vendor/bin/phpunit -c phpunit.xml
```

`tests/FakeTransport.php` is the canned web the unit tests run against; nothing in the default
suite reaches the network. The optional real-browser integration suite uses `-c phpunit.integration.xml`
and a synthetic loopback page with a disposable profile; it keeps pig state isolated while Chrome
uses the normal OS HOME. It never removes profiles belonging to other browser processes.
