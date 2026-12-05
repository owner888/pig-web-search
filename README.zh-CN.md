# pig-web-search

pig 编程助手的网络搜索——[pi-web-access](https://github.com/nicobailon/pi-web-access) 的 PHP 移植：一次搜多个关键词并显示进度条，把网页读成 Markdown，按 responseId 翻页、查找已存下的内容，用活动面板查看每个请求。不需要 API key 也能用（Exa 的免费接口和 DuckDuckGo），填了 key 会用 Brave、Tavily、Jina 或 Perplexity。`browse_web_page` 用无头 Chrome 渲染 JavaScript 生成的页面。

已移植部分与 pi-web-access 0.48.0 一致（未移植的见[没有移植的部分](#没有移植的部分)）。

[English](README.md)

## 安装

```bash
pig install git:github.com/owner888/pig-web-search
```

没有 Composer 依赖，也不需要 API key。本工作区需要 pig 2.0.67 之后的上游注册选项、工具回调和渲染上下文 API。读 PDF 需要 `pdftotext`（poppler）；`browse_web_page` 需要 Chrome 或 Chromium。

## 工具

| 工具 | 作用 |
| --- | --- |
| `web_search` | 搜索网页。`query`，或 `queries`（2–4 个不同角度，最多同时三个）；`numResults`（默认 5，最多 20）、`recencyFilter`（`day`、`week`、`month`、`year`）、`domainFilter`（`-example.com` 表示排除）、`includeContent`（顺便抓取网页内容）、`category`（Exa）、`provider`。运行时显示 `[███░░░░░░░] 关键词` 进度条。完整结果按 `responseId` 存下 |
| `fetch_content` | 读取 `url`，或并发读取 `urls`：网页转成 Markdown，纯文本和 JSON 原样返回，PDF 取出文字，图片直链作为图片本身交给模型，GitHub 链接按仓库读取（见下）。超过 30000 字符的页面会截断，并给出接着读的 `get_search_content` 调用 |
| `get_search_content` | 翻阅 `web_search` 和 `fetch_content` 存下的内容：`responseId`，再加 `queryIndex`/`query` 或 `urlIndex`/`url`、`offset`、`limit`；或者用 `findText`（一个字符串或最多十个）加 `findMode`（`exact`、`case-insensitive`（默认）或 `fuzzy`）找出包含它的段落 |
| `browse_web_page` | pig 自己的工具：用无头 Chrome 渲染页面，等 JavaScript 跑完后返回页面文字——适合 `fetch_content` 读出来是空的单页应用和文档站 |

### 搜索服务

`provider` 默认是 `auto`（也可以在配置里用 `searchProvider` 指定）。auto 会按下面的顺序依次尝试能用的服务，第一个给出结果的胜出：

| 服务 | 需要 |
| --- | --- |
| `exa` | 无——Exa 的免费托管接口；填 `exaApiKey` 可走 Exa 的 API，没有频率限制 |
| `brave` | `braveApiKey` |
| `tavily` | `tavilyApiKey` |
| `jina` | `jinaApiKey` |
| `perplexity` | `perplexityApiKey` |
| `duckduckgo` | 无；遇到人机验证后暂停十分钟 |

DuckDuckGo 排在最后是 pig 自己加的：上游只有点名时才用它。

### 配置

`~/.pig/agent/web-search.json`（设置了 `PIG_CODING_AGENT_DIR` 时在那个目录下），每次调用都重新读取：

```json
{
  "searchProvider": "auto",
  "braveApiKey": "…",
  "maxInlineContentChars": 30000,
  "shortcuts": { "activity": "ctrl+shift+w" }
}
```

每个 key 也可以用环境变量：`EXA_API_KEY`、`BRAVE_API_KEY`、`TAVILY_API_KEY`、`JINA_API_KEY`、`PERPLEXITY_API_KEY`。

### GitHub 仓库

`github.com` 链接按仓库读取：克隆（装了 `gh` 用 `gh`，否则用 `git`）到系统临时目录的 `pig-github-repos/` 下，返回本地路径、目录树和 README——或者链接指向的那个文件、目录——模型接着在那里用 `read` 和 `bash`。超过 350MB 的仓库、或指向完整 commit SHA 的链接，改用 GitHub API 查看；`forceClone: true` 强制克隆。装了 `gh` 时，issue 和 pull request 链接返回正文和评论。

### 存下的结果

`web_search` 和 `fetch_content` 存下的内容会以上游的 `web-search-results` 条目写进会话，所以 pig 重启或恢复会话后 `responseId` 仍然能读，`/tree` 切到哪个分支就恢复哪个分支的结果。

### 活动面板和命令

`Ctrl+Shift+W` 在输入框上方显示或隐藏最近十个请求——搜索还是网页、目标、HTTP 状态、耗时、✓ 或 ✗。

`/search <关键词>` 搜索并显示结果。

### 没有移植的部分

浏览器整理页和摘要、`source_check`、其他搜索服务、Gemini 和 OpenAI 搜索、视频和 YouTube、带登录的抓取、托管的网页阅读服务和 MCP 服务器。

## 开发

测试依赖一份 pig 源码：

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` 默认是本包旁边的 `pig` 目录。`src/Reader/` 里的网页阅读器复制自 pig-antigravity 的 `WebFetch`。默认测试集合只包含确定性的单元测试。

真实浏览器集成测试独立运行：

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.integration.xml
```

该测试渲染本地回环 JavaScript 测试页面，需要 Chrome 或 Chromium（未安装时跳过），使用一次性浏览器配置目录。macOS 上 Chrome 的本地导航需要正常的系统 HOME，pig 的状态目录仍然隔离。不访问外部网站或真实账号。

## 许可证

MIT，见 [LICENSE](LICENSE)。
