# 第 2 章 模型与 API

Laravel 代码在 `../laravel/`，文章里展示的片段在 `snippets/`（文件名前缀是小节号）。

| 文章 | 代码 | 测试 |
|---|---|---|
| 2-2 模型 API 基础 | `snippets/2-2.request-body.example.json` | `SnippetsMatchSourceTest`（字段与真实 payload 一致） |
| 2-3 第一个 AI API 应用 | `laravel/app/Services/PostSummary.php`、`app/Support/ResponseText.php`、`app/Http/Controllers/PostSummaryController.php`；`python/summary.py`、`node/summary.mjs` | `tests/Feature/Ch02/PostSummaryTest.php`、`tests/Unit/Ch02/ResponseTextTest.php`；`python/test_summary.py`、`node/summary.test.mjs` |
| 2-4 Streaming | `laravel/app/Support/SseDecoder.php`、`app/Http/Controllers/StreamSummaryController.php`、`resources/views/ai-summary.blade.php` | `tests/Unit/Ch02/SseDecoderTest.php`、`tests/Feature/Ch02/StreamSummaryTest.php`（发出流之前的部分）、`tests/Feature/Ch09/StreamTransportTest.php`（流内的事件转换，用假上游；cURL 调用在第 9 章移到了 `app/Ai/CurlStreamTransport.php`，控制器与 2-4 文章里的写法不再逐字相同） |
| 2-5 API 错误处理 | `laravel/app/Services/RetryingPostSummary.php`（`PostSummaryController` 注入的就是它） | `tests/Feature/Ch02/RetryingPostSummaryTest.php` |
| 2-6 成本控制 | `laravel/app/Support/UsageCost.php` | `tests/Unit/Ch02/UsageCostTest.php` |

2-1 如何选择模型没有代码。

## Python / Node

`python/summary.py` 和 `node/summary.mjs` 来自 2-3 文末的代码，instructions 已改成与 PHP 版相同的一句（文章待同步，见 COURSE.md 的 B3）。配置环境变量后直接运行会发出真实调用：

```bash
python3 python/summary.py
```

```bash
node node/summary.mjs
```

测试不发请求（替换 `urlopen` / `fetch` 后原样执行脚本）：

```bash
cd python && python3 -m unittest -v
```

```bash
node --test node/summary.test.mjs
```
