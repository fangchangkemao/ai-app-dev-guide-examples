# 第 9 章 AI 应用工程化

> 小节标题来自课程后台的文章目录（转述，未公开）。目录名 `ch09-production` 沿用旧名。文章未发布，代码先行。

代码在 `laravel/app/Ai/`，测试在 `laravel/tests/Feature/Ch09/`、`laravel/tests/Unit/Ch09/`，全部用假接口（`Http::fake()`、假的流式上游），不需要 API Key。只有 Laravel，没有 Python / Node 对照：第 2～7 章的 Python、Node 示例里没有重试、缓存、队列这些部分，没有可以对照的起点。

| 小节 | 类 / 文件（`laravel/` 下） | 测试 | 复用 |
|---|---|---|---|
| 9-1 应用架构 | `app/Ai/ModelGateway.php`、`AiTask.php`、`AiResult.php`、`AiUnavailable.php` | `Feature/Ch09/RetryAndDeadlineTest.php`（`test_task_parameters_become_the_request`）以及下面各节 | 第 4 章起的 `OpenAiResponses`（加了一个超时参数） |
| 9-2 异步处理 | `app/Jobs/RunSummaryTask.php`、`app/Models/SummaryTask.php`、`app/Http/Controllers/SummaryTaskController.php` | `Feature/Ch09/SummaryTaskTest.php` | 3-5 `buildSummaryPrompt()`、3-2 `fitsCard()`、第 7 章「任务只带 ID」的写法 |
| 9-3 Timeout 与 Retry | `app/Ai/RetryPolicy.php`、`RetryingCaller.php`、`Deadline.php`、`UpstreamFailed.php` | `Unit/Ch09/RetryPolicyTest.php`、`Feature/Ch09/RetryAndDeadlineTest.php` | 2-5 的重试条件 |
| 9-4 Cache | `app/Ai/ResultCache.php` | `Feature/Ch09/CacheAndFallbackTest.php` | 3-5 的 Prompt 版本 |
| 9-5 Observability | `app/Models/AiCall.php`、`ai_calls` 表、`ModelGateway::record()` | `Feature/Ch09/CallRecordTest.php` | 2-6 `UsageCost` |
| 9-6 Evaluation | `app/Console/Commands/AiEval.php`（`php artisan ai:eval`） | `Feature/Ch09/EvalCommandTest.php` | 3-6 `testset.json`、第 6 章 `RetrievalEval` 与 `evalset.json` |
| 9-7 Production Safety | `app/Ai/Redactor.php`、`OutputGuard.php`、`ch09-production/injection-cases.json` | `Unit/Ch09/RedactorTest.php`、`Feature/Ch09/SafetyTest.php` | 3-5 的模板（材料以 JSON 放在 `input`） |
| 9-8 权限与审计 | `app/Models/AiAuditLog.php`、`ai_audit_logs` 表、`app/Http/Controllers/AiAuditController.php` | `Feature/Ch09/AuditTest.php` | 9-5 的调用记录 |
| 9-9 Fallback | `ModelGateway::run()` 里的模型循环与 `unavailable()` | `Feature/Ch09/CacheAndFallbackTest.php` | 9-3 |
| 9-10 成本管理 | `app/Ai/DailyQuota.php`、`app/Console/Commands/AiUsage.php`（`php artisan ai:usage`） | `Feature/Ch09/QuotaAndUsageTest.php` | 9-5 的调用记录、2-6 |
| 流式接口改造 | `app/Ai/StreamTransport.php`、`CurlStreamTransport.php`，`StreamSummaryController` 改为依赖接口 | `Feature/Ch09/StreamTransportTest.php`、`tests/Support/FakeStreamTransport.php` | 2-4 |

路由（都要登录）：`POST /ai/summary-tasks`、`GET /ai/summary-tasks/{id}`、`GET /ai/audit`。

## 9-1 一次调用经过哪些步骤

业务代码构造一个 `AiTask`（任务名、Prompt 版本、指令、材料、超时、总截止时间、缓存范围、结果检查、降级结果、材料来源；第 10 章又加了可选的结构化输出格式 `format`），交给 `ModelGateway::run($task, $userId)`，拿回 `AiResult`（文字、来源是 `model` / `cache` / `degraded`、实际模型、检查结果、调用记录 ID）。`run()` 里的顺序：

1. 脱敏（9-7）。之后发给模型的、算哈希的、做缓存键的都是脱敏后的输入。
2. 查缓存（9-4）。命中就返回，不占额度。
3. 查额度（9-10）。超了不发请求。
4. 主模型；失败且换模型有意义时试备用模型（9-9）。每个模型上按 9-3 重试，两个模型共用一个总截止时间。
5. 输出检查（9-7），再做任务自带的检查。
6. 写一行调用记录（9-5）、一行审计记录（9-8）、一条日志。

第 2～7 章的类没有改接到这个调用层上，仍是各章文章里的写法；用上它的是 9-2 的摘要任务和 9-6 的评估命令。

## 9-2 异步处理

`POST /ai/summary-tasks` 建一行 `summary_tasks`（状态 `queued`）、投递 `RunSummaryTask`，返回 202 和任务 ID；`GET /ai/summary-tasks/{id}` 查状态，只有提交人能查。任务里只带 ID。

- 并发上限：同一个用户 `queued` / `running` 的任务达到 `services.ai.max_active_tasks`（2）时返回 429。创建超过 `task_stale_minutes`（15）分钟还没结束的任务不再占名额。
- 同一个任务被投递两次只请求一次模型（状态不是 `queued` 就直接返回）。
- 队列层 `$tries = 1`，对上游的重试在调用层里。
- 上限是先数后建，没有加锁；同一个用户同时提交的请求可能一起通过。测试没有覆盖并发。

## 9-3 Timeout 与 Retry

依据（2026-12-17 查阅）：

- 错误码：<https://developers.openai.com/api/docs/guides/error-codes>。500 的处理建议是稍等后重试；503 是有 `Retry-After` 时照它等待后重试；429 的表里有 7 行：其中 5 行给了 `error.code`，处理办法是加余额或调上限（`credit_balance_exhausted`、`organization_spend_limit_exceeded`、`project_spend_limit_exceeded`、`api_key_spend_limit_exceeded`、`organization_usage_limit_exceeded`）；另两行（Rate limit reached for requests、Slow down）是放慢并遵守 `Retry-After`。页面另写明账单类错误的 `error.type` 仍可能是 `insufficient_quota`。
- 限流：<https://developers.openai.com/api/docs/guides/rate-limits>。`Retry-After` 是「重试前至少等待的秒数」；重试间隔指数增长并加随机抖动；失败的请求也可能计入每分钟的限额。

仓库里的做法（`RetryPolicyTest`、`RetryAndDeadlineTest`）：

| 情况 | 做法 |
|---|---|
| 429（不属于下一行）、500、503 | 重试，一个模型上最多 `services.ai.max_attempts`（3）次请求 |
| 429 且 `error.type` 是 `insufficient_quota`，或 `error.code` 是上面那 5 个之一；其余状态码 | 不重试，也不换模型 |
| 连接失败、读取超时 | 同一个模型上不重试（与 2-5 相同），换备用模型 |
| 等待时间 | `[0, 500 × 2^n]` 毫秒内取随机数；响应带 `Retry-After`（秒）时不少于它 |
| 总截止时间 | `AiTask::$deadlineSeconds`。每次请求的超时取「任务超时」和「剩余时间」里小的；要等的时间不短于剩余时间就停 |

错误码页里没有出现 502，这里不重试它。2-5 的 `RetryingPostSummary` 已改成同一组重试条件（原来重试 502、只看 `error.code` 的 `insufficient_quota`），与 2-5 的差别只剩 `Retry-After` 和总截止时间。`Retry-After` 只认整数秒，日期写法忽略。

没有出处的取值：最多 3 次、基数 500 毫秒、默认单次超时 30 秒、默认总截止时间 60 秒，都是示例应用自己定的数。OpenAI 文档没有给出接口的默认超时。

## 9-4 Cache

键 = 主模型标识 + Prompt 版本 + 脱敏后输入的 SHA-256 + `AiTask::$cacheScope`。

- `cacheScope` 为 `null` 不缓存（默认）。
- 值相同的调用共用结果。材料里有只给某个人或某类人看的内容时，范围里要带上那个人或那类人的标识；`test_scoped_content_is_not_shared_between_users` 里两个用户输入一字不差、范围不同，各请求一次。
- 不进缓存的：没通过任务自带检查的、被输出检查拦下的、备用模型给出的、降级结果。
- 保留时间 `services.ai.cache_seconds`（一天，示例取值）。

范围填什么由业务代码决定，调用层不检查它填得对不对。

## 9-5 Observability

`ai_calls` 每次 `run()` 一行：用户、任务、状态（`ok` / `cache` / `failed` / `blocked` / `over_quota`）、是否降级、模型、Prompt 版本、输入哈希、请求次数、Token 用量、估算费用、耗时、检查结果、响应 ID、失败类型。日志 `ai.call` 内容相同。表和日志都没有输入、输出、指令的原文（`test_neither_the_table_nor_the_log_holds_input_or_output_text`）。

费用按 2-6 的 `UsageCost` 估算，三种情况记为未知（空值，不是 0）：没配单价；响应里没有用量；这次任务有过失败的尝试（那几次的用量拿不到）。单价只有一组，备用模型的价格不同时对它估不准。

## 9-6 Evaluation

`php artisan ai:eval --user=<ID>` 跑两部分并与基线文件对比，任何一项低于基线就以非 0 退出；`--update` 把这次结果写成基线：

- 3-6 的 `testset.json`：材料是否原样进模板（`prompt.template_ok`）、输出是否通过 `fitsCard()`（`prompt.format_ok`）、带 `expect_exact` 的用例是否逐字相等（`prompt.exact_ok`）。`pass_when`（事实对不对）命令判断不了，只把输出和要核对的内容列出来。
- 第 6 章的 `evalset.json`：`RetrievalEval` 的命中率（`retrieval.hit_rate`）。

真实运行会请求生成模型和 Embeddings 接口、产生费用，调用记在 `--user` 名下并受每日额度限制，知识库要先建好。

「接进 CI」指的是 `EvalCommandTest` 随 `php artisan test` 在 CI 里运行：模型和向量都是假的，验证的是命令的流程和「下降就失败」，数值不代表真实模型的效果。仓库不放真实 API Key，CI 里没有用真实模型跑评估的作业；仓库里也没有提交基线文件。

## 9-7 Production Safety

- 发送前：`Redactor` 把形如 `sk-…` 的 Key、`Bearer …`、`password=…` 这类写法、邮箱、中国大陆手机号换成占位符，换了几处写进审计。它按正则匹配，姓名、地址、没有固定写法的随机串认不出来（`test_it_does_not_recognise_what_has_no_fixed_shape`）。
- 展示前：`OutputGuard` 查输出里有没有上面那几种内容、有没有原样出现指令里的某一行（8 个字符以上的行）。查到就不展示、不缓存，调用记录的状态是 `blocked`。
- 注入回归：`injection-cases.json` 五个用例，每个写明材料、假定模型被带偏后会说的话（`model_says`）、应用应该怎么处理。`SafetyTest::test_injection_regression` 逐个跑，并检查指令始终是模板原样、材料只出现在 `input` 的 JSON 里。

这组回归验证的是「模型被带偏之后应用拦不拦得住」。模型是假的，验证不了真实模型会不会被带偏。用例 I1（模型回「已解决」）应用侧拦不住，样例里如实标成 `pass_through`。

OpenAI 的安全建议页（<https://developers.openai.com/api/docs/guides/safety-best-practices>）列出的 Moderation 接口、`safety_identifier` 参数，本仓库没有接。

## 9-8 权限与审计

`ai_audit_logs` 每次 `run()` 一行，关联到调用记录：谁、什么任务、结果、模型、Prompt 版本、输入哈希、让模型看了哪些内容的标识（`AiTask::$sources`，由业务代码填）、脱敏换掉了什么、输出检查没通过的原因。存的是标识和哈希，不是原文。

- 只在 `ModelGateway::record()` 里写。`AiAuditLog` 模型拒绝修改和删除；工具和 Agent 的源码里没有引用审计表（`test_nothing_the_model_can_trigger_writes_audit_rows`）。
- `GET /ai/audit`：默认只返回自己的记录；带 `user_id` 查别人的，要在 `services.ai.auditor_user_ids` 名单里，否则 403。可按 `task`、`date` 过滤，最多 100 条。没有写入的路由。

模型类拦的是经过 Eloquent 模型的修改和删除；直接写 SQL、数据库账号的权限不在它能管的范围，本仓库没有做数据库层面的限制。`sources` 填得全不全，调用层也检查不了。

## 9-9 Fallback

- 配了 `OPENAI_FALLBACK_MODEL` 时，主模型在重试用完后仍是 429 / 500 / 503，或连接失败、超时，就用备用模型再走一遍 9-3，共用剩下的时间。
- 不换的：其余状态码（包括 400、401 和 502）、余额与花费 / 用量上限类 429、总截止时间已到。
- 都没有结果时：任务提供了 `degrade` 就返回它的结果（来源 `degraded`），否则抛 `AiUnavailable`。被输出检查拦下、超出额度、响应不可用（未完成、拒答、空文本）也走这一步。

OpenAI 文档里没有查到关于备用模型的建议，这一节的做法是本仓库自己的设计。

## 9-10 成本管理

`DailyQuota` 按 `ai_calls` 现算，两道上限：每个用户每个任务一天请求模型的次数（`services.ai.daily_calls`，默认 50）；每个用户一天的估算费用（`services.ai.daily_cost_usd`，默认不限）。缓存命中和被额度拦下的不计次数。超额时不发请求，调用记录状态 `over_quota`，之后同 9-9 的最后一步。

`php artisan ai:usage --date=2026-12-17 [--json]` 按用户、任务汇总一天的请求次数、缓存命中、超额次数、Token、估算费用，以及费用未知的调用数。

限制：费用未知的调用不在费用合计里，所以费用上限只对配了单价、且没有重试过的调用有效；先查后发没有加锁；「一天」按应用时区的自然日。

## 流式接口的改造

2-4 的 `StreamSummaryController` 原来直接调 cURL，`Http::fake()` 拦不到。现在 cURL 调用在 `CurlStreamTransport`（选项与原来相同），控制器依赖 `StreamTransport` 接口，回调里处理事件的那一段没有改。测试换上 `FakeStreamTransport` 后覆盖了：增量转发、事件被切在两块之间、缺少完成事件、上游失败事件、非 2xx 状态、拒答、完成之后的多余事件。事件名见 <https://developers.openai.com/api/docs/guides/streaming-responses>。

`CurlStreamTransport` 本身（真实连接、超时、客户端断开时中止）没有测试。控制器与 2-4 文章里展示的写法不再逐字相同。

## 没有核对过的

- Responses 接口请求体的字段（`model`、`instructions`、`input`、`max_output_tokens`、`store`）和用量字段 `input_tokens`、`output_tokens` 沿用前面章节的写法；这次只从 <https://developers.openai.com/api/docs/guides/prompt-caching> 核对到 `usage.input_tokens_details.cached_tokens`，接口参考页没有读全。
- 全部代码没有对真实接口运行过。
