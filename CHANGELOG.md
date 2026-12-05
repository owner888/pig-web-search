# Changelog

What changed, newest first, in pig's format: `## [x.y.z] - YYYY-MM-DD`, then only the sections that
have entries (`### New Features`, `### Added`, `### Changed`, `### Fixed`). Notes under
`## Unreleased` belong to no version yet; the version itself lives in the git tag.

## [0.3.2] - 2026-12-06

Requires pig 2.0.68 or newer.

### Changed

- Use upstream's `ToolRenderResultOptions.isPartial` and the separate `ToolRenderContext` for result error state. Keep native partial progress and fallback display; requires the matching pig checkout after 2.0.67.
- Use the current upstream tool callback order (`id, params, signal, onUpdate, ctx`); tool behavior is unchanged.
- Use upstream-compatible command and shortcut registration options; requires the matching pig checkout after 2.0.67.

## [0.3.1] - 2026-12-04

Requires pig 2.0.65 or newer.

### Changed

- Restore saved search results from the read-only session manager's current branch instead of the former writable context store.
- Separate the real Chrome integration test from the default unit suite. Its local JavaScript fixture uses a disposable profile and a dedicated integration configuration, without removing other browser profiles.

## [0.3.0] - 2026-12-02

### New Features

- `fetch_content` reads a GitHub URL as the repository, as upstream does: cloned into the temp folder (`gh`, else `git`) and returned as its path, tree and README, or the file or folder the URL names; over 350MB, or at a full commit SHA, it is the GitHub API's view unless `forceClone: true`. With `gh`, an issue or pull request is its body and comments.
- `fetch_content` returns a direct image URL as an image the model sees.
- Stored results are written to the session as upstream's `web-search-results` entries and read back on `session_start` and `session_tree`, so a `responseId` survives a restart, a resume or a `/tree` move.

### Changed

- The progress bar is drawn by pig from the updates' `details.progress`, in the terminal and now in `pig web` too, which never ran this package's `renderResult` and showed only the text. A pig older than 2.0.56 shows the update's text without a bar.

## [0.2.0] - 2026-12-02

### New Features

- A port of pi-web-access 0.48.0's core — `web_search` takes `queries` (up to three searched at a time), `numResults`, `recencyFilter`, `domainFilter`, `includeContent`, `category` and `provider`, and shows upstream's progress bar while it runs; `fetch_content` reads one or several URLs as Markdown (PDFs through `pdftotext`); `get_search_content` pages and finds (`findText`, `exact`/`case-insensitive`/`fuzzy`) through what both stored by `responseId`; `Ctrl+Shift+W` toggles the activity widget of the last ten requests. Searches go to Exa's free endpoint with no key, then Brave, Tavily, Jina and Perplexity where `~/.pig/agent/web-search.json` or the environment has a key, and DuckDuckGo last.

### Changed

- Changed `fetch_web_page` to upstream's `fetch_content`, and `web_search`'s `maxResults` to `numResults`. Pages are read as Markdown by pig-antigravity's reader (`src/Reader/`) instead of stripped to text; private and local addresses are refused. `browse_web_page` and `/search` stay.

## [0.1.0] - 2026-11-02

### New Features

- Web search as its own package — The extension that was bundled with pig as `extensions/pig-web-search` is now this package, installed with `pig install git:github.com/owner888/pig-web-search`. Tools and command are the ones pig shipped; `HeadlessBrowser` stays `PigWebSearch\HeadlessBrowser`, now under `src/`, and the extension is still named `pig-web-search`, so `disabledExtensions` keeps working.
